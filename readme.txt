=== Ace Crawl Enhancer ===
Contributors: shanerounce
Tags: seo, sitemap, schema, yoast, meta
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.114
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Manage SEO metadata, social previews, crawl settings, XML sitemaps and content retention, with optional reporting connections.

== Description ==

I built Ace Crawl Enhancer to bring SEO metadata, social previews, crawl settings and sitemap workflows together. It supports titles, descriptions, canonicals, robots directives, structured-data providers, breadcrumb navigation, retention reviews and supported Yoast metadata imports.

The plugin follows WordPress visibility settings. Test migrations and indexing changes on staging, including rendered pages, sitemaps and any physical robots.txt or external cache. Optional integrations do not replace a site's own privacy and consent decisions.

= External services =

Core local SEO output does not need an external account. The optional connections below send requests only when their relevant features are configured and used, including enabled scheduled jobs. Requests also reveal the server's IP address to the receiving service. Review selected content, URLs and report fields before enabling a connection.

* WordPress AI Client: the recommended text connection uses the provider and model configured in WordPress, on versions supporting that API. After saving this connection and enabling text, writing requests send the selected prompt, title, excerpt, content and instructions to that provider. White hat classification also requires selecting this connection in its own settings. The provider's own terms and privacy policy apply; review the provider plugin and WordPress connection settings before enabling it. Existing explicit API keys and ChatGPT connections are retained until changed. Missing providers and failed requests do not fall back to a different account.
* OpenAI (api.openai.com and auth.openai.com): explicit OpenAI connections send selected prompts, content, model identifiers and authorisation credentials for writing, connection checks, model listing and optional image generation. Requested images are downloaded from the URL returned by OpenAI. White hat checks send a headline and short excerpt when OpenAI is selected. Account sign-in refreshes tokens with OpenAI; a host-supplied Codex runner may handle sign-in and text generation when configured by the operator. No runner or account is supplied by this plugin. API terms: https://openai.com/policies/services-agreement/ Account terms: https://openai.com/policies/terms-of-use/ Privacy: https://openai.com/policies/privacy-policy/
* Google PageSpeed Insights (www.googleapis.com): requested performance tests send the chosen page URL and test parameters, with a configured API key if present; otherwise the request is anonymous. Google fetches the page to measure it. Google Search Console (www.googleapis.com and searchconsole.googleapis.com) and Analytics (analyticsdata.googleapis.com): configured reports send property identifiers, date ranges, filters and authorisation tokens; requested sitemap submission and URL inspection also send the sitemap or page URL. Google Sheets (sheets.googleapis.com and oauth2.googleapis.com): configured imports and exports send spreadsheet identifiers, ranges, selected SEO/report rows and authorisation credentials; scheduled exports run only when enabled. Site Kit can supply Google authorisation; Sheets also supports a configured service account. Terms: https://policies.google.com/terms Privacy: https://policies.google.com/privacy
* Anthropic (api.anthropic.com): when White hat classification is enabled with Anthropic selected, manual and scheduled checks send the post headline, short excerpt, classification instructions, model identifier and configured API key. Terms: https://www.anthropic.com/legal/commercial-terms Privacy: https://www.anthropic.com/legal/privacy
* Wikipedia and Wikimedia (en.wikipedia.org and wikimedia.org): the optional Trending topics report sends the English Wikipedia article titles configured by the operator, a date range and a descriptive user agent containing the site's URL to the summary and pageviews APIs. Configured topics are refreshed by the weekly job and when a refresh is requested. Terms: https://foundation.wikimedia.org/wiki/Policy:Terms_of_Use Privacy: https://foundation.wikimedia.org/wiki/Policy:Privacy_policy
* Microsoft Clarity (www.clarity.ms): configured reporting requests send the saved project API credential and reporting period to retrieve project insights when the report refreshes. The plugin does not install the Clarity visitor tracking script. Terms: https://clarity.microsoft.com/terms Privacy: https://privacy.microsoft.com/privacystatement

The tracking report recognises scripts already present on your pages, such as analytics, advertising pixels and consent tools. Recognising a script does not install it or send data to that vendor. Schema.org identifiers and social profile links in SEO output are references, not server-side service requests. Local page and robots.txt checks request your own site's URLs. The operator chooses which connections and schedules to enable and remains responsible for account permissions, costs and visitor-facing disclosures.

= Source code =

The compiled block editor files in `build/` are built from the readable source in the `src/` folder of the public repository: https://github.com/AceMedia/Ace-Crawl-Enhancer. Run `npm install` and `npm run build` there to rebuild them.

= Local data =

Settings and SEO metadata are stored in WordPress. Optional aggregate view tracking and reporting create local data; review the controls and retention policy before enabling them. Sitemaps are generated for each request to reflect current visibility settings. This can increase server work on larger sites. Existing sitemap cache files in uploads/ace-crawl-enhancer are removed on uninstall. Uninstall retains metadata, settings and analytics so that removal does not silently erase SEO work. Export and remove retained data separately if required.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New.
2. Activate it through the Plugins screen.
3. Review the Ace SEO settings, visibility options and any optional connections.
4. Check rendered SEO output and sitemap URLs on staging before switching from another SEO plugin.

== Frequently Asked Questions ==

= Where do I report a bug or ask for a feature? =

Open an issue at https://github.com/AceMedia/Ace-Crawl-Enhancer/issues using a fictional reproduction. Code contributions are by invitation. GPL rights to use, modify and redistribute still apply.

= What happens to older post titles? =

On supported databases, old-only post SEO titles are copied on access and in small background batches. Existing current titles are retained, and a later deletion does not restore the old value again. Old-only data can include a title deliberately deleted before this version first sees it. Older plugins that continue writing the old title field do not update the copied title; update those plugins and review affected titles. Direct database changes and nonstandard metadata filters can bypass these protections. If the current settings option is absent, a small selection of legacy general presentation settings is also copied on supported databases. Existing current settings are retained. Automatic recovery does not enable AI or PageSpeed services and does not copy credentials or retention settings. An option deleted before this version first sees it may be recovered. Later changes to the old setting are not synced, and unsupported legacy values are left for manual review. Other legacy data, except the supported SEO fields and redirects described below, is not automatically migrated.

= What happens to older SEO descriptions and social fields? =

On supported databases, old-only post descriptions, canonical URLs and Open Graph and Twitter title, description and image fields, plus taxonomy titles, descriptions and redirects, are copied on access and in small background batches. Existing current values are retained, and later deletions do not restore older values again. A value deleted before this version first sees it may be recovered. Older plugins that continue writing legacy fields do not update copied values; direct database changes and nonstandard metadata filters can bypass these protections. Duplicate, serialized or orphaned source values are left for review and reported to administrators. Bulk deletion of a current field is blocked while matching legacy data exists. Recovery can occur independently before another plugin vetoes a requested edit. Copies do not fire WordPress metadata actions. Recovery requests cache invalidation; clear site and CDN caches after recovery as needed because cache plugins do not report purge success. Recovery database queries bypass WordPress query filters to preserve their transaction; other queries continue through those filters. During those queries, code that directly type-checks the global query hook as a WP_Hook object may observe a temporary wrapper instead. Legacy sites may see additional database queries while fields are checked.

= What happens to older redirects? =

On supported databases, supported old-only post redirects are copied on access and in small background batches. This includes unscheduled rules, target-only redirects using the default 301, paused or expired non-Trash rules, and active future non-Trash rules with their original expiry event and creation timestamp. Existing current redirects are retained. A later deletion does not restore the older value again, though an old-only redirect deleted before this version first sees it can be recovered. The original rows remain. Redirects with conflicts, malformed settings, unsupported expiry, missing expiry events or Trash actions require review; an administrator notice reports records the background scan could not recover. A bulk deletion of current redirect metadata is blocked while legacy redirect data exists and an administrator notice explains this. Older plugins that continue to write the legacy redirect fields do not update restored redirects. Direct database changes and metadata filters can bypass these protections. Recovery may occur independently before another plugin vetoes a requested edit. Another process can remove an expiry event after recovery; redirects stop at their expiry, but other caches may not honour no-store headers. Successful recovery clears WordPress post caches and requests a URL purge from supported Ace Redis Cache versions; clear other page caches as needed. Legacy sites may see additional database queries while redirect metadata is checked.

= How can I review legacy SEO metadata or redirects? =

The optional WP-CLI command `wp acecrawl legacy-restore --post=123 --kind=title` (or `--kind=redirect`) shows old and current values and a review hash. For post descriptions, canonical URLs, nofollow or social metadata use `--kind=description`, `--kind=canonical`, `--kind=nofollow`, `--kind=opengraph-title`, `--kind=opengraph-description`, `--kind=opengraph-image`, `--kind=twitter-title`, `--kind=twitter-description` or `--kind=twitter-image`; for taxonomy metadata use `--term=123` with `--kind=term-title`, `--kind=term-description`, `--kind=term-nofollow` or `--kind=term-redirect`. Other supported post kinds are `advanced-robots`, `focus-keyword`, `cornerstone`, `breadcrumb-title`, `faq-schema` and `unavailable-after`. The command does not run automatically; post titles, supported SEO fields or redirects may already have been copied as described above. Back up the database first. An absent current value may be a deliberate deletion, so restore only after reviewing the record. On multisite, use the same `--url` for inspection and application.

For an intended restore, stop and drain all site readers and writers, disable the persistent object-cache drop-in, and enable standard WordPress maintenance mode. Then rerun the command with `--apply-hash=<review-hash> --offline-confirmed`. Maintenance mode does not stop already-running workers, other CLI processes, direct database access or custom bypasses; the operator must ensure these are stopped. The command refuses changed or conflicting records, prior restores, unsupported database conditions and redirects with expiry or Trash settings. Original legacy rows remain. Clear external page and object caches before resuming traffic; restoration does not fire WordPress metadata hooks. This tool handles individual post and term titles and descriptions, post canonical URLs, selected robots and scalar SEO fields, social metadata, term redirects, and unscheduled post redirects only. Serialized and multivalue fields are refused. Other legacy settings, metadata, tables and scheduled data still need separate review.

= Can I review a bounded batch of legacy titles or descriptions? =

On Unix with the PHP POSIX extension, `wp acecrawl legacy-batch --kind=title --after=0 --limit=50 --output=/absolute/path/to/new-plan.json` creates a new owner-only plan containing at most 100 records. Supported kinds are `title`, `description`, `term-title` and `term-description`. The path must be new, local and inside an owner-only directory outside WordPress and all web-served paths. The command checks the WordPress and known document roots, but cannot discover every web-server alias; you must choose a trusted private directory. The file contains sensitive base64-encoded values; protect both it and any terminal output. The command refuses existing, insecure, non-owner or changed/symlinked plan files, and refuses to run where owner-only permissions cannot be checked.

Review its contents with `wp acecrawl legacy-batch --plan-file=/absolute/path/to/new-plan.json`. An absent current value may be an intentional deletion. Under the same fully drained offline maintenance procedure above, apply only an approved plan using `--plan-file=/absolute/path/to/new-plan.json --approved-hash=<digest> --offline-confirmed`. Each record is rechecked and conflicts or changed data are not overwritten. If interrupted, rerunning the same plan skips previously marked records; check every reported result and clear external caches before resuming traffic. Use the last reviewed ID as `--after` for the next bounded plan. This does not resolve other metadata, tables or scheduled jobs.

= How can I review a legacy setting? =

The optional `wp acecrawl legacy-restore-option --option=ace_seo_settings` command inspects one supported Crawl setting and prints a review hash. Supported old keys are `ace_seo_options`, `ace_seo_settings`, `ace_seo_social_settings`, `ace_seo_advanced_settings`, `ace_seo_retention_options` and `ace_sitemap_powertools_options`. Shared AI settings are not included. The output can contain secrets; protect your terminal output and logs.

Use the same offline procedure described above. Apply the reviewed hash with `--apply-hash=<review-hash> --offline-confirmed`. If a current setting exists, the command refuses to replace it unless you also provide `--replace-current`. Review both values carefully; replacing a setting can change site behaviour. The old setting remains, and the exact previous current value and autoload state are retained in a non-autoloaded restoration marker. The command does not fire WordPress option hooks, so clear external caches before resuming traffic. Other legacy data still requires separate review.

= How can I review legacy analytics? =

The optional `wp acecrawl legacy-restore-analytics` command inspects up to 100,000 rows of the old analytics table and prints a review hash, schema and a small sample. The output may contain sensitive data. Inspect the data and verify a database backup before proceeding. This reads the full table and may take time on larger sites.

Use the same offline procedure described above. Apply the reviewed hash with `--apply-hash=<review-hash> --offline-confirmed`. The command copies only to an empty, compatible analytics table, rechecks the reviewed snapshot under table locks and retains the original table. A changed source, nonempty destination, unsupported schema, trigger, constraint, lost lock, previous restore or oversized table is refused. Table locks can block other database work, and the operator must ensure readers and writers are drained. If a failure occurs after the ownership marker is recorded, inspect both tables and backups before taking any further action. Other legacy tables and scheduled jobs are not migrated by this command. To review the separate daily-view table, use `wp acecrawl legacy-restore-daily-views` with the same procedure. This copies data only and does not enable tracking. For per-post tracking tables, use `wp acecrawl legacy-restore-tracker --table=hits` or `--table=referrers`; review and restore each table separately. The destination tables must already exist. These commands do not enable tracking or create feature tables.

== Changelog ==

= 1.0.114 =

* Improve automatic legacy recovery compatibility with MySQL and empty database prefixes.
* Preserve recovery transaction isolation, with explicit notices and cache limitations.

= 1.0.113 =
* Automatically recover supported old-only post descriptions, canonical and social fields and taxonomy titles/descriptions in bounded batches without replacing current values.
* Automatically recover supported old-only post redirects in bounded batches, including target-only 301 and eligible non-Trash expiry rules; leave conflicts and unsupported rules for review.
* Protect legacy noindex instructions in page output and sitemaps, and nofollow instructions in page output. Older noindex, nofollow and recognised restrictive advanced robots directives remain effective until that metadata is reviewed. Other legacy directives still need separate review. Generate sitemaps on request so a failed cache write cannot leave newly noindexed URLs in a stale sitemap; this may increase server load on larger sites.
* Offer optional, explicitly reviewed offline recovery commands for selected legacy metadata, settings, analytics and tracking tables, including bounded title and description batches. These commands do not automatically migrate the other legacy data. Retention jobs, retention events and legacy cron require separate review.
* Check renamed tracking and retention queue tables even when an older installation has already set the shared schema marker. Correct term redirect routing for plain and pretty permalinks.

= 1.0.112 =
* Retain SEO settings, metadata, redirects, analytics and retention history when WordPress deletes the plugin. Remove disposable sitemap leases, cached files, transients and scheduled jobs.
* Give the editor meta boxes and shared AI admin identifiers distinct prefixes. Existing shared connection settings keep their stored names. Older companion libraries use one elected bundle in either plugin load order.
* Limit legacy sitemap cache cleanup to recognised cache hashes and validate malformed editor and export inputs before use.

= 1.0.111 =
* Pass the metadata key names in the queries corrected in 1.0.110 as prepared values.

= 1.0.110 =
* Fix database queries that named a metadata key incorrectly since 1.0.108: sitemaps once again leave out posts marked noindex and list every content type, and the dashboard counts and the Yoast import checks work again.

= 1.0.109 =
* Work with Ace Redis Cache 0.10.0 and later, which answers to its own aceredis prefix: page purges after a redirect or sitemap change, sitemap priming, the light page cache lifetime and the cached retention report counts.

= 1.0.108 =
* Store everything under the plugin's own acecrawl prefix: metadata keys, database tables and indexes, the retention plan post type, the REST namespace (acecrawl/v1), admin page addresses and the breadcrumbs block (acecrawl/breadcrumbs).
* Save both default share image settings as URLs.
* Clear scheduled events and cached Site Kit tokens under their current names on uninstall and disconnect.

= 1.0.107 =
* Keep cached sitemap generations in an unguessable, access-denied folder under uploads/ace-crawl-enhancer, move an existing cache across, and remove it on uninstall.
* Use the address WordPress core gives for its sitemap index, so robots.txt and cache purges are right without pretty permalinks.
* Tighten input handling: the default share image is saved as a URL, service account token addresses must be Google's, and query loop page arguments are matched exactly.
* Find a hand-made robots.txt correctly on Windows installs with WordPress in a subdirectory.

= 1.0.106 =
* Use PHP 8.6 operation-local stream error codes to explain failed sitemap writes, without logging paths or native messages. Older PHP keeps the generic fallback.
* Preserve atomic publication and check write failures distinctly from successful empty writes.

= 1.0.105 =
* Keep sitemap generation state, deferred work and request caches separate when switching multisite blogs.
* Keep publisher, taxonomy and retention reporting caches with their own site.
* Report safe JSON parser codes and PHP 8.6 locations without retaining response bodies or credentials.
* Reject incomplete PageSpeed reports before caching them. PHP 7.4 support is retained.

= 1.0.104 =
* Keep the last valid sitemap metadata when a write, lock or replacement fails.
* Publish complete files atomically and ensure both protective files exist independently.
* Record bounded storage failure reasons without exposing raw metadata or file paths.

= 1.0.103 =
* Prevent overlapping sitemap cache rebuilds with atomic, owner-checked leases that work with or without a persistent object cache.
* Give internal asset handles, security token actions and cache identifiers a distinct plugin prefix while preserving saved settings and established data contracts.
* Restore the frontend metadata cache lookup after the earlier class rename.

= 1.0.102 =
* The basic page view counter turns away automated requests before the rest of WordPress loads.
* A same-origin request from a browser that sends no Origin header is now counted.

= 1.0.101 =
* The basic page view counter now records a visit before the rest of WordPress loads, so counting views no longer uses a full page's worth of server time.

= 1.0.100 =
* The page view counter sends nothing from crawlers and automated browsers (the same list the server already ignores). Googlebot runs page scripts while rendering, and on one site its counter calls were a fifth of all its requests, every one refused.

= 1.0.99 =
* A sitemap for a post type or taxonomy left out of the sitemaps answers 404, even when a list built before it was left out is still stored. Before, leaving the glossary out dropped it from the index but its stored glossary-1.xml and glossary-2.xml were still served.

= 1.0.98 =
* Every function, class, constant, hook, option, AJAX action and admin-post action now uses the acecrawl prefix (acemedia_ai for the shared AI connection library).
* Posted form data is sanitised as it is read, and each form accepts only the fields it sends.
* JSON-LD and inline scripts and styles cannot be closed early by their content, and generated admin markup is escaped where it is printed.
* The term edit Yoast migration uses the edit form's own term and checks the user can edit it.
* The discouraged robots.txt works out the admin path instead of assuming wp-admin.
* The homepage share card carries the site's real title: its oEmbed title uses the homepage SEO title, and the Open Graph and Twitter tags are printed straight after the title tag, each only once.
* The retention report recovers when its background worker ends without an error, and says when a Search Console period is empty.
* Pasting a Google Sheets key that is not JSON says the key was not accepted, and keeps the working key.
* Uninstalling clears only this plugin's own transients.

= 1.0.97 =
* Retention report counts are cached in Ace Redis Cache's admin query cache when it is active, and cleared whenever the report changes.
* A page of a block query loop names itself as canonical.

= 1.0.96 =
* Titles built by WordPress use the separator and site name from the settings, with an optional setting to capitalise lower-case term names.
* The homepage and archives fall back to the Default Social Image.
* Breadcrumbs no longer link to a Tags archive WordPress never serves, and a plugin's own route wins over a tag with the same slug.

= 1.0.95 =
* Keep password-protected, private and preview content out of public descriptions, social metadata and structured data.


= 1.0.94 =
* Load interface assets through WordPress and keep notices on relevant screens.
* Tighten request permissions, image imports and public recommendation visibility.
* Correct activation SQL, request sanitisation and report escaping.
* Use the core-owned response buffer and keep report buffers balanced.
* Add an optional WordPress AI Client connection and clarify external service disclosures.

= 1.0.93 =
* Add an early unsupported-PHP guard and align the candidate metadata.
* Initialise each site during network activation and when a new network site is created.
* Clear site tasks on deactivation while retaining existing SEO data and shared service settings on uninstall.
* Prepare a runtime-only release archive and contributor documentation.
* The human-readable sitemap uses the active theme's fonts and colours from theme.json instead of fixed values.
* White hat checks are fully configurable: neutral wording, empty starting lists and an editable AI instruction. Existing saved settings carry over unchanged.
* Informational robots.txt notices can be dismissed.


= 1.0.92 =
* Hide the aggregate view-count footer panel and consent-banner note by default, with an opt-in filter. Keep counting and existing privacy signals unchanged.

= 1.0.91 =
* Retention redirect review and an opt-in approved queue on every site, with expiring approvals, bounded scheduling, audit history and guarded undo.
* Explicit recorded link review when no link-data provider is connected; unknown traffic is never assumed to be zero.
* Site-bound queue configuration prevents database clones from carrying enabled processing to another site.
* Destination search uses literal titles independently of frontend full-text search filters.

= 1.0.62 =
* Initial public release.

Legacy recovery on MySQL: interrupted recovery may leave page or object caches stale. Clear site and CDN caches after recovery as needed, particularly after interruption, an uncertain result, or a surrounding transaction that changed URLs; cache purge hooks do not report success. Automatic general-settings recovery defers while an object-cache drop-in is active. Reviewed offline recovery commands may remain unavailable on MySQL and retain legacy data for review.

On database connection failure in debug mode, custom PHP error handlers may receive the native WordPress database connection warning.
