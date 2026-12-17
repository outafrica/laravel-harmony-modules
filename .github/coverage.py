#!/usr/bin/env python3
"""Joins the coverage of the unit tests and the cross-language tests, and prints a Markdown table.

    coverage.py PHP_SUMMARY GO_FOLDER RUST_FOLDER

GO_FOLDER holds Go cover profiles (*.out), and RUST_FOLDER lcov files (*.lcov). A line or block
counts as covered if any of the files ran it.
"""
import glob
import re
import sys

GO_PACKAGE = 'github.com/outafrica/laravel-harmony-modules/go/'
RUST_SOURCE = re.compile(r'/laravel-harmony-modules/(rust/(?:macros/)?src/.+)$')


def go(folder):
    blocks = {}  # "file:start,end" -> [statements, covered]
    for path in glob.glob(f'{folder}/**/*.out', recursive=True):
        for line in open(path):
            if line.startswith('mode:') or not line.startswith(GO_PACKAGE):
                continue
            place, statements, count = line.rsplit(' ', 2)
            if place.split(':')[0].endswith('_test.go'):
                continue
            block = blocks.setdefault(place, [int(statements), False])
            block[1] = block[1] or int(count) > 0
    total = sum(statements for statements, _ in blocks.values())
    return sum(statements for statements, covered in blocks.values() if covered), total


def rust(folder):
    lines = {}  # (file, line) -> covered
    for path in glob.glob(f'{folder}/**/*.lcov', recursive=True):
        source = None
        for line in open(path):
            line = line.strip()
            if line.startswith('SF:'):
                # The package's own crates, from the checkout or from an app's vendor folder.
                found = RUST_SOURCE.search(line[3:])
                source = found.group(1) if found else None
            elif line.startswith('DA:') and source:
                number, hits = line[3:].split(',')[:2]
                key = (source, int(number))
                lines[key] = lines.get(key, False) or int(hits) > 0
    return sum(lines.values()), len(lines)


def percent(covered, total):
    return f'{100 * covered / total:.1f}% ({covered}/{total})' if total else 'nothing measured'


php_summary, go_folder, rust_folder = sys.argv[1:4]
php = re.search(r'Lines:\s*([0-9.]+%\s*\(\d+/\d+\))', open(php_summary).read())
print('## Coverage\n')
print('Unit tests, plus the module tests for Go and Rust.\n')
print('| Language | Covered |')
print('| --- | --- |')
print(f'| PHP | {php.group(1) if php else "not found"} |')
print(f'| Go | {percent(*go(go_folder))} |')
print(f'| Rust | {percent(*rust(rust_folder))} |')
