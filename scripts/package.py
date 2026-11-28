#!/usr/bin/env python3
"""Build a BookStack-installable archive from the module sources."""
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile

root = Path(__file__).resolve().parents[1]
output = root / 'dist' / 'bookstack-export-docx.zip'
output.parent.mkdir(exist_ok=True)
files = [root / name for name in ('bookstack-module.json', 'functions.php', 'README.md', 'README.ru.md', 'LICENSE')]
for directory in ('src', 'views', 'lang', 'examples', 'tests'):
    files.extend(path for path in (root / directory).rglob('*') if path.is_file())
with ZipFile(output, 'w', compression=ZIP_DEFLATED) as archive:
    for path in sorted(files):
        archive.write(path, path.relative_to(root).as_posix())
print(output)
