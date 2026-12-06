#!/usr/bin/env python3
"""Validate a version, build the existing installation package and prepare release assets."""
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import re
import subprocess
import sys
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
VERSION = re.compile(r"v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)")


def release_info(tag):
    if not VERSION.fullmatch(tag):
        raise ValueError(f"Expected a stable version tag vX.Y.Z, got {tag!r}")
    version = tag[1:]
    manifest = json.loads((ROOT / 'bookstack-module.json').read_text(encoding='utf-8'))
    if manifest.get('version') != version:
        raise ValueError(f"Tag {tag} does not match manifest version {manifest.get('version')!r}")
    name = manifest.get('name')
    if not isinstance(name, str) or not name.strip() or any(ord(c) < 32 for c in name):
        raise ValueError('Manifest must contain a non-empty single-line module name')
    changelog = (ROOT / 'CHANGELOG.md').read_text(encoding='utf-8')
    headings = list(re.finditer(r'^##[ \t]+([^\n]+)$', changelog, re.MULTILINE))
    indices = [i for i, h in enumerate(headings) if h.group(1).strip() == version]
    if len(indices) != 1:
        raise ValueError(f"CHANGELOG.md must contain exactly one '## {version}' section")
    i = indices[0]
    end = headings[i + 1].start() if i + 1 < len(headings) else len(changelog)
    notes = changelog[headings[i].end():end].strip()
    # The optional summary is separate from the notes and is never shell-evaluated.
    first, _, rest = notes.partition('\n')
    title = f'{name.strip()} {tag}'
    if first.startswith('Release title:'):
        summary = first.removeprefix('Release title:').strip()
        if not summary or any(ord(c) < 32 for c in summary):
            raise ValueError(f'Invalid release title in CHANGELOG.md section {version}')
        title += f' - {summary}'
        notes = rest.strip()
    if len(title) > 200:
        raise ValueError('Release title exceeds 200 characters')
    if not notes:
        raise ValueError(f"CHANGELOG.md section {version} is empty")
    return title, notes + '\n'


def validate_archive(path):
    # The package script is the sole source of truth for the inclusion list.
    # These are safety checks, not a second file-selection mechanism.
    with ZipFile(path) as archive:
        entries = archive.infolist()
        names = [entry.filename for entry in entries]
        if len(set(names)) != len(names):
            raise ValueError('Duplicate ZIP entries')
        required = {'functions.php', 'bookstack-module.json', 'LICENSE', 'README.md', 'README.ru.md'}
        if (ROOT / 'config.defaults.json').is_file():
            required.add('config.defaults.json')
        missing = required - set(names)
        if missing:
            raise ValueError(f'Missing required ZIP files: {sorted(missing)}')
        for entry in entries:
            name = entry.filename
            parts = PurePosixPath(name).parts
            if not parts or name.startswith('/') or '\\' in name or '..' in parts:
                raise ValueError(f'Unsafe archive path: {name}')
            if any(part.startswith('.') or part == '__pycache__' for part in parts):
                raise ValueError(f'Unexpected hidden/cache file: {name}')
            if parts[0] in {'tests', 'scripts', 'examples', 'screenshots', 'dist', 'config'}:
                raise ValueError(f'Development or local configuration file in ZIP: {name}')
            if name in {'config.json', 'CHANGELOG.md', 'RELEASING.md'}:
                raise ValueError(f'Unexpected local/development file: {name}')
            if not entry.is_dir() and entry.file_size == 0:
                raise ValueError(f'Empty file may fail BookStack module extraction: {name}')
        if archive.testzip() is not None:
            raise ValueError('ZIP CRC verification failed')
        if archive.read('bookstack-module.json') != (ROOT / 'bookstack-module.json').read_bytes():
            raise ValueError('Packaged module manifest differs from the source')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('tag')
    parser.add_argument('archive', help='Expected installation ZIP filename in dist/')
    parser.add_argument('--check-only', action='store_true')
    args = parser.parse_args()
    if not re.fullmatch(r'bookstack-[a-z0-9-]+\.zip', args.archive):
        parser.error('Invalid archive filename')
    title, notes = release_info(args.tag)
    print(f'Validated version and changelog: {args.tag}')
    print(f'Release title: {title}')
    if args.check_only:
        return
    dist = ROOT / 'dist'
    archive = dist / args.archive
    # Remove stale output before building so a successful but incorrect packager
    # cannot accidentally cause a previous archive to be published.
    archive.unlink(missing_ok=True)
    (dist / (args.archive + '.sha256')).unlink(missing_ok=True)
    (dist / 'release-notes.md').unlink(missing_ok=True)
    (dist / 'release-title.txt').unlink(missing_ok=True)
    subprocess.run([sys.executable, str(ROOT / 'scripts/package.py')], cwd=ROOT, check=True)
    validate_archive(archive)
    digest = hashlib.sha256(archive.read_bytes()).hexdigest()
    (dist / (args.archive + '.sha256')).write_text(f'{digest}  {archive.name}\n', encoding='utf-8')
    (dist / 'release-notes.md').write_text(notes, encoding='utf-8')
    (dist / 'release-title.txt').write_text(title + '\n', encoding='utf-8')
    print(f'{digest}  {archive.name}')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        sys.exit(f'Release preparation failed: {error}')
