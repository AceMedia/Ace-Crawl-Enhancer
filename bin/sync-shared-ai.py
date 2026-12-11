#!/usr/bin/env python3
"""Keep the shared Ace AI library identical in every plugin that carries it.

    python3 bin/sync-shared-ai.py --manifest                 rewrite includes/shared-ai/MANIFEST.json from this copy
    python3 bin/sync-shared-ai.py --to ../Other-Plugin       copy this library (and its manifest) into another plugin

This checkout is the canonical source. Each plugin's tests/shared-ai-manifest-test.php fails when its copy
differs from MANIFEST.json, so a copy edited in place is caught instead of drifting.
"""
import argparse, hashlib, json, re, shutil, sys
from pathlib import Path

SRC = Path(__file__).resolve().parent.parent / 'includes' / 'shared-ai'

def manifest():
    files = sorted(p for p in SRC.glob('*.php'))
    boot = (SRC / 'bootstrap.php').read_text()
    m = re.search(r"\$GLOBALS\['acemedia_ai_bundles'\]\['([0-9.]+)'\]", boot)
    if not m:
        sys.exit('bootstrap.php does not register a version in acemedia_ai_bundles')
    return {'library': 'acemedia-shared-ai', 'version': m.group(1),
            'files': {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in files}}

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--manifest', action='store_true')
    ap.add_argument('--to')
    a = ap.parse_args()
    data = manifest()
    (SRC / 'MANIFEST.json').write_text(json.dumps(data, indent=2) + '\n')
    print(f"manifest: library {data['version']}, {len(data['files'])} files")
    if a.to:
        dest = Path(a.to).resolve() / 'includes' / 'shared-ai'
        if not dest.parent.is_dir():
            sys.exit(f'{dest.parent} does not exist')
        dest.mkdir(exist_ok=True)
        for old in dest.glob('*.php'):
            if old.name not in data['files']:
                old.unlink()
                print(f'removed {old.name}')
        for name in list(data['files']) + ['MANIFEST.json']:
            shutil.copy2(SRC / name, dest / name)
        # Library-wide tests travel with the library so every carrier checks the same contract.
        tests = Path(__file__).resolve().parent.parent / 'tests'
        for name in ('shared-ai-manifest-test.php', 'shared-ai-cli-test.php', 'shared-ai-election-test.php', 'shared-ai-bundle-election.php'):
            shutil.copy2(tests / name, Path(a.to).resolve() / 'tests' / name)
        print(f'copied library {data["version"]} and its test into {Path(a.to).resolve().name}')

if __name__ == '__main__':
    main()
