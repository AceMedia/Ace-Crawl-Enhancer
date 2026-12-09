#!/usr/bin/env python3
"""Print one comparison table per build from a fixture output directory."""
import glob, json, os, sys
out = sys.argv[1]
def first(v): return v[0] if isinstance(v, list) and v else (v or '-')
for seed in sorted(glob.glob(os.path.join(out, '*-ace-seed.json'))):
    label = os.path.basename(seed)[:-len('-ace-seed.json')]
    print('\n## %s (plugin reports %s, prefix %s)' % (label, json.load(open(seed))['version'], json.load(open(seed))['prefix']))
    for n in (1, 2):
        imp = json.load(open(os.path.join(out, '%s-import-%d.json' % (label, n))))
        print('import %d: bulk copied %s, direct %s' % (n, imp['bulk_copied'], imp['direct_copied']))
        if n == 1: print('stored after import 1:', json.dumps(imp['stored']))
        else: print('stored unchanged by import 2:', imp['stored'] == json.load(open(os.path.join(out, '%s-import-1.json' % label)))['stored'])
    steps = {os.path.basename(p)[len(label) + 1:-5]: json.load(open(p)) for p in sorted(glob.glob(os.path.join(out, label + '-[1-6]-*.json')))}
    ref = steps.get('3-crawl-after-import')
    for name, d in steps.items():
        if name[0] in '245' and d == ref:
            print('%s: identical to 3-crawl-after-import' % name); continue
        print(name)
        for key, p in d['pages'].items():
            print('  %-8s %s | title=%s | canonical=%s | robots=%s | og:title=%s | tw:title=%s' % (key, p['status'], first(p['title']), first(p['canonical']), ' + '.join(p['robots']) or '-', first(p['og_title']), first(p['twitter_title'])))
        for path, s in d['sitemaps'].items():
            if s['status'] == 200 and any(s['members'].values()) or name[0] in '16':
                print('  sitemap %s %s lists %s' % (path, s['status'], [k for k, v in s['members'].items() if v]))
