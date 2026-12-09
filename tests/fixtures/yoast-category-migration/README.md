# Yoast category migration fixture

Records what a signed-out visitor receives for category archives before and after moving from Yoast SEO to Ace Crawl
Enhancer, and whether the category sitemap agrees with the page. It builds a throwaway WordPress on a private MariaDB
socket and removes it afterwards. It never touches a real site.

```sh
WP_SRC=/path/to/wordpress YOAST_ZIP=/path/to/wordpress-seo.zip \
  tests/fixtures/yoast-category-migration/run.sh stable-1.0.92 /path/to/ace-crawl-enhancer-1.0.92.zip /tmp/out
python3 tests/fixtures/yoast-category-migration/summarise.py /tmp/out
```

Run it once for the pinned public ZIP and once for the candidate, into the same output folder. Needs PHP, WP-CLI,
MariaDB server binaries, rsync, unzip and Python 3.

## Categories

| Key | Yoast values | Ace values before import |
| --- | --- | --- |
| explicit | title, description, canonical, social title, noindex | none |
| default | none | none |
| existing | title, description | title, description |
| canonical | canonical only, so the term stays indexable | none |

Yoast prints no canonical on a noindex term, which is why the canonical has a category of its own.

## Steps recorded

1. Yoast active alone.
2. Crawl active alone, before the import.
3. After the import, with sitemaps marked out of date and rebuilt.
4. The same requests again (warm).
5. After a second import.
6. Yoast active alone again (rollback).

## Intended result once Ace is the only source

| Field | explicit | default | existing | canonical |
| --- | --- | --- | --- | --- |
| Title and description | Yoast value | generated | Ace value kept | generated |
| Canonical | self, with noindex | self | self | the chosen address |
| Robots | noindex | indexable | indexable | indexable |
| Social title | Yoast value | generated | generated | generated |
| Category sitemap | left out | listed | listed | listed |
| Second import | copies nothing, stored values unchanged | | | |

## Result on 9 December 2026

WordPress 7.1.5, PHP 8.4, Yoast SEO Free 28.9. The public 1.0.92 ZIP, the 1.0.111 build and the 1.0.112 build gave the
same output at every Crawl step.

| Check | Result |
| --- | --- |
| Explicit title, description and noindex on the page | pass |
| Existing Ace title kept, Yoast value not copied over it | pass |
| Second import copies nothing and changes nothing | pass |
| Warm requests match the first | pass |
| Rollback restores Yoast's page output and sitemap | pass |
| Custom canonical on an indexable category | fail: stored, but the page links to itself |
| Custom social title | fail: stored, but a generated title is printed |
| noindex category left out of `categories.xml` | fail: listed, cold and warm |

The page also carries two robots tags on the noindex category (`max-image-preview:large` from WordPress and `noindex`
from the plugin). Crawlers combine them, so the result is noindex, but a parity check has to read every tag.

Crawl already reads Yoast's stored term values before any import, so step 2 equals step 3.
