"""Static inventory of the project's explicit Laravel route declarations.

A deliberately limited parser for this repository's literal syntax. Unsupported
Route:: or require constructs fail closed rather than disappearing from checks.
This does not execute Laravel or prove permission enforcement in controllers.
"""
from __future__ import annotations

import pathlib
import re

METHODS = "get|post|put|patch|delete"
PREFIX = re.compile(r"Route::prefix\('([^']+)'\)->group\(function \(\): void \{")
MIDDLEWARE = re.compile(r"Route::middleware\(\[(.+)\]\)->group\(function \(\): void \{")
INCLUDE = re.compile(r"require __DIR__\s*\.\s*'/(\w[\w/.-]*\.php)';")
DECLARATION = re.compile(
    rf"Route::({METHODS})\(\s*'([^']+)',\s*\[(\w+)::class,\s*'([^']+)'\]\)(.*);"
)
IMPORT = re.compile(r"use ([\w\\]+);")


def compact(value: str) -> str:
    # Only normalize whitespace between tokens; preserve literal values.
    parts = re.split(r"('(?:\\.|[^'\\])*')", value)
    return "".join(part if i % 2 else re.sub(r"\s+", "", part) for i, part in enumerate(parts))


def inventory(path: pathlib.Path) -> list[dict]:
    base = path.parent.resolve()
    routes = []
    active = set()

    def visit(file: pathlib.Path, inherited: list[tuple[str, str]]) -> None:
        file = file.resolve()
        if not file.is_relative_to(base) or file in active:
            raise ValueError(f"Invalid or recursive route include: {file}")
        active.add(file)
        scope = list(inherited)
        text = file.read_text(encoding="utf-8")
        imports = {match.rsplit("\\", 1)[-1]: match for match in IMPORT.findall(text)}
        lines = iter(enumerate(text.splitlines(), 1))
        for number, line in lines:
            line = line.strip()
            if not line or line.startswith(("//", "<?php", "declare(", "use ")):
                continue
            if match := PREFIX.fullmatch(line):
                scope.append(("prefix", match[1]))
            elif match := MIDDLEWARE.fullmatch(line):
                # Resolve the class references at the declaration site.
                guard = re.sub(r"(\w+)::class", lambda m: imports[m[1]], match[1])
                scope.append(("middleware", compact(guard)))
            elif line == "});":
                if len(scope) <= len(inherited):
                    raise ValueError(f"{file}:{number}: unmatched group")
                scope.pop()
            elif match := INCLUDE.fullmatch(line):
                visit(file.parent / match[1], scope)
            elif re.match(rf"Route::(?:{METHODS})\(", line):
                statement = line
                while not statement.endswith(";"):
                    _, following = next(lines)
                    statement += " " + following.strip()
                match = DECLARATION.fullmatch(statement)
                if not match:
                    raise ValueError(f"{file}:{number}: unsupported route declaration")
                method, uri, controller, action, modifiers = match.groups()
                prefix = "/".join(value.strip("/") for kind, value in scope if kind == "prefix")
                routes.append({
                    "method": method.upper(),
                    "path": "/api/" + "/".join(part for part in (prefix, uri.strip("/")) if part),
                    "controller": imports[controller],
                    "action": action,
                    "middleware_groups": [value for kind, value in scope if kind == "middleware"],
                    "modifiers": compact(modifiers),
                })
            else:
                raise ValueError(f"{file}:{number}: unsupported route syntax: {line}")
        if scope != inherited:
            raise ValueError(f"{file}: unclosed route group")
        active.remove(file)

    visit(path, [])
    keys = [(route["method"], route["path"]) for route in routes]
    if len(keys) != len(set(keys)):
        raise ValueError("Duplicate route method/path")
    return routes
