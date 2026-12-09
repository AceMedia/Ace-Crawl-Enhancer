#!/usr/bin/env python3
"""Stop a release whose version, stable tag, package or advertised download disagree (issue #66).

    scripts/check-release.py                       check the working tree
    scripts/check-release.py --zip build.zip       also check a built ZIP against the tree
    scripts/check-release.py --public              also compare the latest GitHub release and the product site

Exit status is 1 if anything that must agree does not. --public needs the network and never changes anything."""
import argparse, hashlib, json, pathlib, re, sys, urllib.request, zipfile

ROOT = pathlib.Path(__file__).resolve().parent.parent
MAIN = 'accelerated-crawl-enhancer.php'
PRODUCT_URL = 'https://crawl.acemedia.ninja/'
REPO = 'AceMedia/Ace-Crawl-Enhancer'
problems, notes = [], []


def versions(main, readme, package=None):
    found = {
        'plugin header': re.search(r'^\s*\*\s*Version:\s*(\S+)', main, re.M),
        'version constant': re.search(r"define\(\s*'ACE(?:CRAWL|_SEO)_VERSION'\s*,\s*'([^']+)'", main),
        'readme stable tag': re.search(r'^Stable tag:\s*(\S+)', readme, re.M),
        'readme changelog top entry': re.search(r'==\s*Changelog\s*==\s*=\s*([\d.]+)\s*=', readme),
    }
    out = {k: (m.group(1) if m else None) for k, m in found.items()}
    if package is not None:
        out['package.json'] = json.loads(package).get('version')
    uri = re.search(r'^\s*\*\s*Plugin URI:\s*(\S+)', main, re.M)
    return out, uri.group(1) if uri else None


def check(label, main, readme, package=None):
    found, uri = versions(main, readme, package)
    if len(set(found.values())) != 1 or None in found.values():
        problems.append('%s: versions disagree: %s' % (label, found))
    if not uri or 'acemedia.com' in uri:
        problems.append('%s: Plugin URI %s is not a confirmed AceMedia address' % (label, uri))
    elif uri.rstrip('/') != PRODUCT_URL.rstrip('/'):
        notes.append('%s: Plugin URI is %s, the product page is %s' % (label, uri, PRODUCT_URL))
    return found['plugin header']


def fetch(url):
    request = urllib.request.Request(url, headers={'User-Agent': 'ace-crawl-release-check', 'Accept': 'application/vnd.github+json'})
    return urllib.request.urlopen(request, timeout=30).read()


args = argparse.ArgumentParser()
args.add_argument('--zip')
args.add_argument('--public', action='store_true')
args = args.parse_args()

tree = check('working tree', (ROOT / MAIN).read_text(), (ROOT / 'readme.txt').read_text(), (ROOT / 'package.json').read_text())
print('working tree:', tree)

if args.zip:
    data = pathlib.Path(args.zip).read_bytes()
    with zipfile.ZipFile(args.zip) as z:
        tops = {n.split('/')[0] for n in z.namelist()}
        if tops != {'ace-crawl-enhancer'}:
            problems.append('zip: expected one top folder named ace-crawl-enhancer, found %s' % sorted(tops))
        built = check('zip', z.read('ace-crawl-enhancer/' + MAIN).decode(), z.read('ace-crawl-enhancer/readme.txt').decode())
    print('zip:', built, 'sha256', hashlib.sha256(data).hexdigest())
    if built != tree:
        problems.append('zip is %s but the working tree is %s' % (built, tree))

if args.public:
    release = json.loads(fetch('https://api.github.com/repos/%s/releases/latest' % REPO))
    asset = next((a for a in release.get('assets', []) if a['name'].endswith('.zip')), None)
    tag = release['tag_name'].lstrip('v')
    print('public release:', release['tag_name'], asset and asset['name'], asset and asset.get('digest'))
    if not asset or tag not in asset['name']:
        problems.append('latest release %s has no ZIP named for its tag' % release['tag_name'])
    else:
        blob = fetch(asset['browser_download_url'])
        digest = 'sha256:' + hashlib.sha256(blob).hexdigest()
        if asset.get('digest') and asset['digest'] != digest:
            problems.append('downloaded ZIP is %s, GitHub lists %s' % (digest, asset['digest']))
        import io
        with zipfile.ZipFile(io.BytesIO(blob)) as z:
            inside = check('public zip', z.read('ace-crawl-enhancer/' + MAIN).decode(), z.read('ace-crawl-enhancer/readme.txt').decode())
        if inside != tag:
            problems.append('release tag %s holds a ZIP whose header says %s' % (release['tag_name'], inside))
    page = fetch(PRODUCT_URL).decode('utf-8', 'replace')
    advertised = re.search(r'"softwareVersion":\s*"([^"]+)"', page)
    advertised = advertised.group(1) if advertised else None
    print('product site advertises:', advertised)
    if advertised != tag:
        problems.append('product site advertises %s but the public download is %s' % (advertised, tag))
    if tree != tag:
        notes.append('working tree %s is ahead of the public release %s: publish, or keep saying so on the site' % (tree, tag))

for line in notes:
    print('note:', line)
for line in problems:
    print('FAIL:', line)
sys.exit(1 if problems else 0)
