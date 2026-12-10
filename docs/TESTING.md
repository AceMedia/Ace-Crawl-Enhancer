# Testing a release ZIP

Every Ace plugin release is tested as the ZIP that will be uploaded, not as the source tree. The shared
harness is `ace-plugin-test` from [AceMedia/Ace-Plugin-QA](https://github.com/AceMedia/Ace-Plugin-QA). It
wraps the [WordPress Core plugin compatibility runner](https://make.wordpress.org/core/2026/12/03/testing-popular-plugins-against-new-versions-of-wordpress/)
(`tools/plugin-compatibility/test-plugins.sh` in `wordpress-develop`, pinned to one revision) and adds the
checks this plugin needs. This plugin describes itself to the harness in [`.ace-plugin-qa.json`](../.ace-plugin-qa.json).

## Commands

```bash
python3 scripts/build-release.py
# While developing: package checks, PHP lint, source tests, install/activate/deactivate on stable WordPress.
ace-plugin-test --zip dist/ace-crawl-enhancer-<version>.zip --profile dev
# Before every release, on the exact ZIP: the full suite on stable and nightly WordPress.
ace-plugin-test --zip dist/ace-crawl-enhancer-<version>.zip
```

`ace-plugin-test` is `bin/ace-plugin-test` in the Ace-Plugin-QA checkout. It needs Python 3, PHP 8.4 with
`mysqli` and SimpleXML, WP-CLI, and MariaDB server binaries (or `--db-host` for an existing server). Each
WordPress gets its own private database server, database and PHP built-in server under a temporary folder,
removed on exit unless `--keep` is given. Only synthetic posts and options are created.

## What the release profile runs

| Check | Where |
|---|---|
| `scripts/check-release.py --zip`, `tests/release-prefix-test.py` | the ZIP |
| PHP lint on every supported PHP from `Requires PHP` to 8.5 (missing binaries are reported as skips) | the ZIP |
| `tests/standalone.txt` and the JavaScript tests | the source |
| Fresh install, activate, front end and login page, PHP errors from the plugin | stable and nightly |
| Options, cron events, REST namespace and WP-CLI command the plugin promises | stable and nightly |
| Functional `wp eval-file` tests that work against the installed ZIP | stable and nightly |
| Accessibility: axe-core WCAG 2.1 AA, new violations with the plugin active versus inactive | stable and nightly |
| Deactivate (cron cleared), reactivate, uninstall (options removed) | stable and nightly |
| Upgrade from the previous GitHub release | stable and nightly |
| Multisite: two sites, activate, deactivate | stable and nightly |
| WordPress Core plugin compatibility runner | stable and nightly |
| Plugin Check (pinned version), errors fail | stable |

The report lands in `dist/qa/<slug>-<version>/report.md` (and `report.json`). It names the plugin and
package version, ZIP sha256, WordPress and PHP versions and runner revision, and sorts failures into
regressions, nightly-only failures and infrastructure failures. Skips are listed as skips. Exit status 1
means a regression, 2 means only the environment failed.

## CI

`.github/workflows/ci.yml` stays the fast required check on every push. `.github/workflows/wp-compat.yml`
runs the release profile weekly and on demand through the reusable workflow in Ace-Plugin-QA, so upstream
WordPress changes show up before a release does.
