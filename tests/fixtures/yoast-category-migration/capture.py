#!/usr/bin/env python3
"""Fetch each fixture category signed out and report the head tags and sitemap membership as JSON."""
import html, json, re, sys, urllib.request

base, terms = sys.argv[1].rstrip('/'), json.loads(sys.argv[2])
sitemaps = sys.argv[3].split(',')

def get(path):
    try:
        with urllib.request.urlopen(base + path, timeout=30) as r:
            return r.status, r.read().decode('utf-8', 'replace'), r.headers.get('X-Robots-Tag')
    except urllib.error.HTTPError as e:
        return e.code, '', None

def one(pattern, text):
    found = re.findall(pattern, text, re.I | re.S)
    return [html.unescape(x.strip()) for x in found]

out = {'pages': {}, 'sitemaps': {}}
for key, slug in terms.items():
    path = '/category/%s/' % slug
    status, body, header = get(path)
    head = body.split('</head>')[0]
    out['pages'][key] = {
        'status': status,
        'title': one(r'<title>(.*?)</title>', head),
        'description': one(r'<meta name="description" content="([^"]*)"', head),
        'canonical': one(r'<link rel="canonical" href="([^"]*)"', head),
        'robots': one(r'<meta name=[\'"]robots[\'"] content=[\'"]([^\'"]*)[\'"]', head),
        'x_robots_tag': header,
        'og_title': one(r'<meta property="og:title" content="([^"]*)"', head),
        'og_url': one(r'<meta property="og:url" content="([^"]*)"', head),
        'twitter_title': one(r'<meta name="twitter:title" content="([^"]*)"', head),
    }
for path in sitemaps:
    status, body, _ = get(path)
    locs = one(r'<loc>(.*?)</loc>', body)
    out['sitemaps'][path] = {'status': status, 'members': {key: any(l.rstrip('/').endswith('/category/' + slug) for l in locs) for key, slug in terms.items()}}
print(json.dumps(out, indent=1))
