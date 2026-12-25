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

## What Yoast stores

One option, `wpseo_taxonomy_meta`, keyed by taxonomy and then term ID. Each term holds `wpseo_title`,
`wpseo_desc`, `wpseo_canonical`, `wpseo_noindex` (`noindex`) and `wpseo_opengraph-title` in this fixture.
Yoast writes it through `WPSEO_Taxonomy_Meta::set_values()`. Ace stores the same fields as term meta under
`_acecrawl_`: `title`, `desc`, `canonical`, `noindex`, `opengraph_title`. The import copies them and leaves the
Yoast option in place, so rollback still has Yoast's own values.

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

## Result on 11 December 2026

WordPress 7.2, PHP 8.4, Yoast SEO Free 28.9. The pinned public 1.0.92 ZIP and the 1.0.118 candidate ran
against the same WordPress source and the same Yoast ZIP, hashed in each output folder.

| Check | pinned 1.0.92 | candidate 1.0.118 |
| --- | --- | --- |
| Explicit title, description, social title and noindex saved and printed | pass | pass |
| Custom canonical on the indexable category | fail: stored, but the page links to itself | pass: `https://example.org/chosen-indexable-term/` |
| Custom social title as `og:title` and `twitter:title` | fail: stored, but a generated title is printed | pass: the stored title is printed on both |
| Canonical on the noindex category stays the term's own address | pass | pass |
| Existing Ace title and description kept, Yoast value not copied over it | pass | pass |
| Second import copies nothing and changes nothing | pass | pass |
| Warm requests, after a rebuild, match the first | pass | pass |
| Rollback restores Yoast's page output and sitemap | pass | pass |
| noindex category left out of `categories.xml` | fail: listed, cold and warm | pass: left out, cold and warm |
| noindex category left out of the core category sitemap | fail: listed, cold and warm | pass: left out, cold and warm |

Field by field, the candidate keeps what Yoast printed once Ace is the only source: the indexable category's
canonical is the chosen address, the noindex category keeps its own canonical plus noindex, its social title
carries over, an unset category keeps generated values, and the category with Ace values keeps them. The
explicit category stores title, description, canonical, noindex and social title exactly as Yoast held them.

The page also carries two robots tags on the noindex category (`max-image-preview:large` from WordPress and
`noindex` from the plugin). Crawlers combine them, so the result is noindex, but a parity check has to read
every tag.

Crawl reads Yoast's stored term values on the page before any import, so step 2 equals step 3. Step 2's
page reads also migrate those values, which is why the candidate's first import only had the canonical left
to copy while 1.0.92 copied three fields.

The candidate also passes the release consistency check from #66 (`python3 scripts/check-release.py --zip`)
and the prefix check (`python3 tests/release-prefix-test.py`), so this ZIP is the release candidate that the
stable release gate in #66 can use.

Not compared: per-term social description and image, focus keyword and cornerstone flag. The import copies
them, but none of them has front-end output on an archive here, so this fixture does not call that equivalent
to Yoast's rendered page. Yoast also prints no `twitter:title` when an Open Graph title is set, so the
rollback row has no twitter title while the candidate prints the stored one on both tags.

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
