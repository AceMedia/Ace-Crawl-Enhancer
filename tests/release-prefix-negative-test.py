#!/usr/bin/env python3
"""Ensure an old stored-data name in any shipped file fails the release scan."""
import copy
import subprocess
import sys
import tempfile
from pathlib import Path
from zipfile import ZipFile

archive = Path(sys.argv[1])
scanner = Path(__file__).with_name('release-prefix-test.py')
cases = [
    ('includes/acecrawl-noindex-safety.php', "\n$fixture = '_ace_seo_title';\n", '_ace_seo_'),
    ('includes/plugin-runtime.php', "\n$fixture = 'ace-seo/breadcrumbs';\n", 'ace-seo/'),
    ('includes/frontend/class-ace-seo-term-redirect.php', "\n$fixture = '_ace_seo_redirect';\n", '_ace_seo_'),
    ('includes/class-ace-seo-activator.php', "\n$fixture = 'ace_seo_analytics';\n", 'ace_seo_'),
]
with ZipFile(archive) as source, tempfile.TemporaryDirectory() as tmp:
    for index, (name, injection, expected) in enumerate(cases):
        target = Path(tmp) / f'negative-{index}.zip'
        with ZipFile(target, 'w') as output:
            for entry in source.infolist():
                data = source.read(entry.filename)
                if entry.filename == 'ace-crawl-enhancer/' + name:
                    data += injection.encode()
                output.writestr(copy.copy(entry), data)
        result = subprocess.run([sys.executable, str(scanner), str(target)], capture_output=True, text=True)
        if result.returncode == 0 or name not in result.stderr or expected not in result.stderr:
            raise SystemExit(f'Negative case unexpectedly accepted: {name}: {result.stdout} {result.stderr}')
print('PASS old stored-data names are rejected in shipped files.')