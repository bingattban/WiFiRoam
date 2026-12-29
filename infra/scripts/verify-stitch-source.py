#!/usr/bin/env python3
"""Validate imported code-only references are local, inert and complete."""
import csv
import hashlib
import re
from html.parser import HTMLParser
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2] / 'docs/stitch-source'
PROHIBITED = {'img', 'picture', 'svg', 'canvas', 'script', 'iframe', 'audio', 'video', 'source', 'object', 'embed', 'form'}
class Check(HTMLParser):
    def handle_starttag(self, tag, attrs):
        assert tag not in PROHIBITED, tag
        attributes = dict(attrs)
        for key, value in attrs:
            assert not key.startswith('on') and key not in {'src','srcset','action','formaction','poster','style'}, (tag, key)
            if value is not None:
                assert not re.search(r'data\s*:|javascript\s*:|https?://|url\s*\(', value, re.I), (tag, key)
        if tag == 'link':
            assert attributes.get('rel') == 'stylesheet' and attributes.get('href') == '../../reference.css'
        else:
            assert 'href' not in attributes
        if tag in {'button','input','select','textarea','fieldset'}:
            assert 'disabled' in attributes, tag
    handle_startendtag = handle_starttag

rows = list(csv.DictReader((ROOT/'SCREEN_INVENTORY.tsv').open(encoding='utf8'), delimiter='\t'))
files = {str(p.relative_to(ROOT)) for p in (ROOT/'screens').rglob('*.html') if p.is_file()}
assert len(rows) == len(files) == 446, (len(rows),len(files))
assert len({row['source_zip_entry'] for row in rows}) == 446
assert {row['reference_file'] for row in rows} == files
for row in rows:
    path = ROOT/row['reference_file']
    data = path.read_bytes()
    assert hashlib.sha256(data).hexdigest() == row['sanitized_sha256'], path
    assert not re.search(rb'data:image|base64,|<script\b', data, re.I), path
    Check().feed(data.decode('utf-8'))
assert not any(p.suffix.lower() in {'.jpg','.jpeg','.png','.webp','.gif','.svg','.avif','.ico','.bmp'} for p in ROOT.rglob('*') if p.is_file())
css = (ROOT/'reference.css').read_text()
assert not re.search(r'url\s*\(|@import|https?://', re.sub(r'/\*.*?\*/', '', css, flags=re.S), re.I)
assert len(css) > 1000
print(f'STITCH_CODE_ONLY_PASS: {len(rows)} verified local HTML references; no image binaries, embedded image payloads, active prototype controls, or external code/resources.')

# The references must also resolve to real, current runtime components. A reference
# variant is not evidence of a separate functional screen or verified user flow.
repo = ROOT.parents[1]
runtime_rows = list(csv.DictReader((ROOT/'SCREEN_RUNTIME_MAPPING.tsv').open(encoding='utf8'), delimiter='\t'))
assert len(runtime_rows) == len(rows)
assert {row['reference_file'] for row in runtime_rows} == files
for row in runtime_rows:
    for name in row['related_runtime_source'].split(' / '):
        runtime_file = (repo / name).resolve()
        assert runtime_file.is_relative_to(repo) and runtime_file.is_file(), name
print(f'STITCH_RUNTIME_MAPPING_PASS: {len(runtime_rows)} reference variants point to existing runtime files.')
