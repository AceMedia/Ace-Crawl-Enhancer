# AGENTS.md

Instructions for AI coding agents (Codex, Claude Code, Copilot, Cursor and others) working in this repository. Human contributors should read [CONTRIBUTING.md](CONTRIBUTING.md) and the [developer guide](docs/wiki/Development.md) first; this file only adds what an agent needs to work safely here.

## Project

Ace Crawl Enhancer is a WordPress SEO plugin (metadata, social previews, sitemaps, breadcrumbs, structured data, retention and redirects). It requires WordPress 6.0+ and PHP 7.4+, so runtime PHP must still parse on PHP 7.4.

- `accelerated-crawl-enhancer.php`: main plugin file. The `Version:` header is the single source of the version.
- `includes/`: runtime PHP. `includes/admin/`, `includes/frontend/`, `includes/shared-ai/`, `includes/integrations/`, `includes/database/`.
- `includes/acecrawl-names.php`: the names data is stored under (metadata keys, tables, post type, REST namespace).
- `compat/`: legacy-name support for old installs. Source repository only, never shipped.
- `src/` and `styles/`: block and admin sources. `build/` and `assets/css/admin-redis.css` are generated and committed.
- `assets/js/`: most admin scripts, plain readable files (not built).
- `bin/`: developer and site tools. `scripts/`: release build and checks.
- `tests/`: standalone test scripts (see below). `docs/`: wiki, hook guide, schema API.

## Commands

Run from the repository root.

```sh
npm install                      # Node.js dev dependencies (@wordpress/scripts, sass)
npm run build                    # rebuild build/ and assets/css/admin-redis.css
python3 scripts/check-release.py # version, stable tag and package must agree
python3 scripts/build-release.py # dist/ace-crawl-enhancer-<version>.zip and .sha256
python3 tests/release-prefix-test.py dist/ace-crawl-enhancer-<version>.zip
```

Lint every PHP file you touch with `php -l`.

## Tests

There is no PHPUnit, Composer or wp-env. Each file in `tests/` is a self-contained script that stubs the WordPress functions it needs (see `tests/wp-stubs.php`), prints a summary and exits non-zero on failure.

```sh
php tests/<name>-test.php
node tests/aggregate-views-test.js
node tests/shared-ai-login-test.mjs
```

Read the header comment of a test before you run it. Some tests need a real WordPress and say so:

- `wp eval-file` tests (for example `assets-native-test.php`, `sitemap-generations-test.php`, `protected-metadata-native.php`) create and delete data. Run them only on a disposable install.
- Some take a path argument or environment variable (WordPress core path, `ACE_SEO_REDIRECT_TESTS=1`, `ACECRAWL_TEST_DB_SOCKET`). Without it they print a notice and exit 0, or exit 1. That is not a pass.

For a behaviour change, add or extend a test in the same style: plain PHP, local stubs, a counter of checks, a non-zero exit on failure, no network, no real accounts and fictional data only.

## Rules

- Keep existing option names, metadata keys, REST routes and public hooks compatible. New names use the `acecrawl` prefix from `includes/acecrawl-names.php`. Do not add `ace_seo` names.
- Code that must exist only in the source repository goes between `// acecrawl-source-only:start` and `// acecrawl-source-only:end`. The release build strips it.
- New or renamed runtime files must be added to `scripts/release-files.json`. The release ZIP is built from that list only.
- A version bump touches the plugin header, the `ACECRAWL_VERSION` constant, `readme.txt` (stable tag and top changelog entry) and `package.json`. `scripts/check-release.py` fails if they disagree.
- Follow WordPress security practice: sanitise input, escape output, check capabilities and nonces, and use `$wpdb->prepare()` for SQL. Metadata keys and table names go to prepared queries as values, not interpolated text.
- Use British English in documentation and interface strings, with the `ace-crawl-enhancer` text domain.
- Keep changes focused. Do not reformat unrelated code or regenerate `build/` unless `src/` or `styles/` changed.

## Never commit

- Credentials, tokens, API keys, OAuth data or `.env` files.
- Client content, real site data, private URLs or deployment details.
- Personal agent notes. Keep them in `CLAUDE.local.md`, `AGENTS.local.md` or `.codex/`, which `.gitignore` already covers.
- `node_modules/`, `package-lock.json` or `dist/` archives.

## Pull requests

Code contributions are by invitation (see [CONTRIBUTING.md](CONTRIBUTING.md)). Link the issue, explain what changed and why, list the tests you ran and the WordPress, PHP, multisite and WooCommerce combinations you actually checked. Do not claim support for combinations you did not test. Report security issues through [SECURITY.md](SECURITY.md), not in a public issue or PR.
