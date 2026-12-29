#!/usr/bin/env python3
"""Inventory and sanitize owner-supplied Stitch HTML variants; never import images or execute scripts.

Output is design reference source, not a runtime route or executable prototype.
Uses Python stdlib and rejects duplicate/unsafe archive names.
"""
from __future__ import annotations

import argparse
import csv
from hashlib import sha256
from html import escape, unescape
from html.parser import HTMLParser
from pathlib import Path, PurePosixPath
import re
from zipfile import ZipFile

ALLOWED_TAGS = set("""html head title body header main footer aside nav section article div span p
h1 h2 h3 h4 h5 h6 ol ul li dl dt dd table thead tbody tfoot tr th td caption colgroup col
a i label button input select option textarea fieldset legend form strong em b small code pre
hr br time details summary address""".split())
VOID_TAGS = {'input', 'hr', 'br', 'col'}
BLOCK = {'script', 'style', 'svg', 'img', 'picture', 'source', 'link', 'meta', 'iframe',
         'object', 'embed', 'video', 'audio', 'canvas', 'noscript', 'base'}
BLOCK_VOID = {'img', 'source', 'link', 'meta', 'embed', 'base'}
SAFE_ATTRS = {'class', 'id', 'lang', 'dir', 'role', 'title', 'type', 'placeholder', 'for',
              'scope', 'colspan', 'rowspan', 'tabindex', 'disabled', 'checked', 'selected',
              'readonly', 'required', 'hidden', 'multiple', 'autocomplete', 'maxlength',
              'minlength', 'min', 'max', 'step'}
SAFE_DATA = {'data-lucide', 'data-design-text-token', 'data-stitch-vh'}
UNSAFE_VALUE = re.compile(r'(?:data\s*:|javascript\s*:|vbscript\s*:|url\s*\(|https?://|//[^/])', re.I)

class Sanitizer(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=False)
        self.output = ['<!DOCTYPE html>\n<!-- DESIGN REFERENCE ONLY: controls inert; samples are not runtime data. -->\n']
        self.suppressed: list[str] = []
        self.removed_images = 0
        self.removed_scripts = 0

    def handle_starttag(self, tag, attrs):
        if self.suppressed:
            if tag == self.suppressed[-1] and tag not in BLOCK_VOID:
                self.suppressed.append(tag)
            return
        if tag in BLOCK:
            if tag in {'img','picture','svg','canvas'}:
                self.removed_images += 1
            if tag == 'script':
                self.removed_scripts += 1
            if tag not in BLOCK_VOID:
                self.suppressed.append(tag)
            return
        if tag not in ALLOWED_TAGS:
            return
        values = []
        for key, value in attrs:
            if key == 'href' and tag == 'a' and value and re.fullmatch(r'#[\w.:-]*', value):
                values.append(('data-stitch-href', value))
            elif (
                key in SAFE_ATTRS or key in SAFE_DATA or re.fullmatch(r'aria-[a-z-]+', key)
            ) and (value is None or not UNSAFE_VALUE.search(value)):
                if key == 'tabindex':
                    continue
                values.append((key, value))
        if tag in {'button','input','select','textarea','fieldset'} and not any(k == 'disabled' for k,_ in values):
            values.append(('disabled', None))
        if tag == 'form':
            values.append(('data-stitch-element', 'form'))
        if tag == 'a':
            values.append(('aria-disabled','true'))
        final_tag = 'div' if tag == 'form' else tag
        attr_text = ''.join(f' {key}' if value is None else f' {key}="{escape(value, quote=True)}"' for key,value in values)
        self.output.append(f'<{final_tag}{attr_text}>')
        if tag == 'head':
            self.output.append('\n<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">\n'
                               '<link rel="stylesheet" href="../../reference.css">\n')

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in VOID_TAGS and tag not in BLOCK_VOID:
            self.handle_endtag(tag)

    def handle_endtag(self, tag):
        if self.suppressed:
            if tag == self.suppressed[-1]:
                self.suppressed.pop()
            return
        if tag in ALLOWED_TAGS and tag not in VOID_TAGS:
            self.output.append('</div>' if tag == 'form' else f'</{tag}>')

    def handle_data(self, data):
        if not self.suppressed:
            self.output.append(escape(data, quote=False))

    def handle_charref(self, name):
        if not self.suppressed:
            self.output.append(f'&#{name};')

    def handle_entityref(self, name):
        if not self.suppressed:
            self.output.append(f'&{name};')

    def handle_comment(self, data):
        if not self.suppressed and not UNSAFE_VALUE.search(data) and '--' not in data:
            self.output.append(f'<!--{data}-->')

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('archive', type=Path)
    parser.add_argument('--output', type=Path, default=Path('docs/stitch-source'))
    args = parser.parse_args()
    root = args.output
    root.mkdir(parents=True, exist_ok=True)
    index = []
    destination_names: set[str] = set()
    with ZipFile(args.archive) as archive:
        members = archive.infolist()
        if len({m.filename for m in members}) != len(members):
            raise SystemExit('Duplicate archive entries; refusing import')
        for item in members:
            path = PurePosixPath(item.filename)
            if path.is_absolute() or '..' in path.parts or '\\' in item.filename:
                raise SystemExit('Unsafe archive path')
            if item.is_dir():
                continue
            if path.name == 'wi_fi_roam_design_system.md':
                (root / 'DESIGN_SYSTEM.md').write_bytes(archive.read(item))
            if path.name != 'code.html':
                continue
            if item.file_size > 5_000_000:
                raise SystemExit(f'Oversized HTML: {item.filename}')
            data = archive.read(item)
            source = data.decode('utf-8')
            folder = path.parent.name
            safe_name = re.sub(r'[^A-Za-z0-9_.-]+', '_', folder).strip('.')
            if not safe_name or safe_name in destination_names:
                raise SystemExit(f'Unsafe or duplicate folder: {folder}')
            destination_names.add(safe_name)
            dst = root / 'screens' / safe_name / 'code.html'
            dst.parent.mkdir(parents=True, exist_ok=True)
            sanitizer = Sanitizer()
            sanitizer.feed(source)
            sanitizer.close()
            if sanitizer.suppressed:
                raise SystemExit(f'Unclosed suppressed content: {item.filename}')
            sanitized = ''.join(sanitizer.output).encode('utf-8')
            dst.write_bytes(sanitized)
            title_match = re.search(r'<title[^>]*>(.*?)</title>', source, re.I | re.S)
            title = unescape(title_match.group(1)).strip() if title_match else ''
            title = ' '.join(title.split())
            ident = re.search(r'\bui[_-](\d{3})(?:\b|_)', folder + ' ' + title, re.I)
            language = re.search(r'<html\b[^>]*\blang=["\']([^"\']+)', source, re.I)
            direction = re.search(r'<html\b[^>]*\bdir=["\']([^"\']+)', source, re.I)
            variant = 'states' if 'states' in folder.lower() or re.search(r'حالات|حالة|استثناء', title) else 'mobile' if 'mobile' in folder.lower() or re.search(r'\b(?:جوال|الجوال|Mobile)\b', title, re.I) else 'desktop'
            index.append((item.filename, str(dst.relative_to(root)), title, ident.group(1) if ident else '',
                          language.group(1) if language else '', direction.group(1) if direction else '',
                          variant, sha256(data).hexdigest(), sha256(sanitized).hexdigest(),
                          sanitizer.removed_images, sanitizer.removed_scripts))
    with (root / 'SCREEN_INVENTORY.tsv').open('w', encoding='utf-8', newline='') as f:
        writer = csv.writer(f, delimiter='\t', lineterminator='\n')
        writer.writerow(['source_zip_entry','reference_file','title','explicit_ui_id','lang','dir','variant',
                         'original_sha256','sanitized_sha256','removed_image_elements','removed_scripts'])
        writer.writerows(sorted(index))
    print(f'STITCH_IMPORT_PASS: {len(index)} code variants; {sum(i[-2] for i in index)} image/SVG elements removed; {sum(i[-1] for i in index)} scripts removed.')
    print('No binary assets extracted. All reference controls inert.')

if __name__ == '__main__':
    main()
