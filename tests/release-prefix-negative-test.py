#!/usr/bin/env python3
"""Ensure title-recovery namespace exceptions cannot admit unrelated legacy keys."""
import copy
import subprocess
import sys
import tempfile
from pathlib import Path
from zipfile import ZipFile

archive = Path(sys.argv[1])
scanner = Path(__file__).with_name('release-prefix-test.py')
cases = [
    ('includes/acecrawl-legacy-title-auto.php', "\n$fixture = '_ace_seo_unrelated';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-title-worker.php', "\n$fixture = '_ace_seo_unrelated';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-title-scheduler.php', "\n$fixture = '_ace_seo_unrelated';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-title-scheduler.php', "\n$fixture = '_ace_seo_title_extra';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-redirect-auto.php', "\n$fixture = '_ace_seo_unrelated';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-redirect-materialize.php', "\n$fixture = '_ace_seo_redirect_to_extra';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-redirect-worker.php', "\n$fixture = '_ace_seo_redirect_settings_extra';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-redirect-scheduler.php', "\n$fixture = '_ace_seo_unrelated';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-scalar-auto.php', "\n$fixture = '_ace_seo_unrelated';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-scalar-auto.php', "\n$fixture = '_ace_seo_title_extra';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-scalar-auto.php', "\n$fixture = '_ace_seo_metadesc_extra';\n", '_ace_seo_'),
    ('includes/acecrawl-legacy-scalar-auto.php', "\n$fixture = '_ace_seo_opengraph-image_extra';\n", '_ace_seo_'),
    ('includes/acecrawl-noindex-safety.php', "\n$fixture = '_ace_seo_title';\n", '_ace_seo_'),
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
print('PASS legacy title, redirect and scalar exceptions reject unrelated keys and other files.')