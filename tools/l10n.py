#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 ZEDD
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Translations of the app.

    python3 -I tools/l10n.py check     every string of src/ and lib/ is in l10n/fr.json, with the same {placeholders};
                                       no translation is left over; l10n/fr.js matches fr.json
    python3 -I tools/l10n.py js        writes l10n/fr.js from l10n/fr.json (Nextcloud loads the .js in the browser)
    python3 -I tools/l10n.py list      the source strings, one per line

Source strings are English, in t('…') (src/, single quotes) and $l10n->t('…') (lib/).
"""
import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
APP = 'zeddfigcraft'
PLURAL_FORM = 'nplurals=2; plural=(n > 1);'
JS_CALL = re.compile(r"\bt\(\s*'((?:[^'\\]|\\.)*)'")
PHP_CALL = re.compile(r"->t\(\s*'((?:[^'\\]|\\.)*)'")
PLACEHOLDER = re.compile(r'\{(\w+)\}')


def unescape(text):
    return re.sub(r"\\(.)", r'\1', text)


def source_strings():
    found = {}
    for path in sorted((ROOT / 'src').rglob('*')):
        if path.suffix in ('.ts', '.vue'):
            for match in JS_CALL.finditer(path.read_text(encoding='utf-8')):
                found.setdefault(unescape(match.group(1)), str(path.relative_to(ROOT)))
    for path in sorted((ROOT / 'lib').rglob('*.php')):
        for match in PHP_CALL.finditer(path.read_text(encoding='utf-8')):
            found.setdefault(unescape(match.group(1)), str(path.relative_to(ROOT)))
    return found


def load(language):
    data = json.loads((ROOT / 'l10n' / f'{language}.json').read_text(encoding='utf-8'))
    return data['translations']


def js_text(translations):
    body = json.dumps(translations, ensure_ascii=False, indent=4)
    return f'OC.L10N.register(\n    "{APP}",\n    {body},\n"{PLURAL_FORM}");\n'


def check():
    sources = source_strings()
    translations = load('fr')
    problems = []
    for text, where in sources.items():
        if text not in translations:
            problems.append(f'missing: {text!r} ({where})')
        elif set(PLACEHOLDER.findall(text)) != set(PLACEHOLDER.findall(translations[text])):
            problems.append(f'placeholders differ: {text!r}')
    for text in translations:
        if text not in sources:
            problems.append(f'unused: {text!r}')
    js = (ROOT / 'l10n' / 'fr.js')
    if not js.exists() or js.read_text(encoding='utf-8') != js_text(translations):
        problems.append('l10n/fr.js is out of date: run python3 -I tools/l10n.py js')
    for problem in problems:
        print(problem)
    print(f'{len(sources)} strings, {len(problems)} problems')
    return 1 if problems else 0


def main():
    command = sys.argv[1] if len(sys.argv) > 1 else 'check'
    if command == 'list':
        for text in source_strings():
            print(text)
        return 0
    if command == 'js':
        (ROOT / 'l10n' / 'fr.js').write_text(js_text(load('fr')), encoding='utf-8')
        return 0
    return check()


if __name__ == '__main__':
    sys.exit(main())
