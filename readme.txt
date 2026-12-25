=== Ace Crawl Enhancer ===
Contributors: shanerounce
Tags: seo, sitemap, schema, yoast, meta
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.124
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

== Changelog ==

= 1.0.124 =
* Automatic descriptions no longer start with a web address. An address that is the whole body of a page-builder element (an image or video source), or that sits alone on its own line as an embed, is left out of the description; an address inside a sentence stays.
* Category, tag and custom taxonomy archives print a stored canonical instead of always linking to themselves. A term marked noindex keeps its own address, as Yoast did.
* Archives print a term's stored Open Graph and Twitter titles. Values migrated from Yoast are used before any import, and Twitter falls back to the Open Graph title when only that one is set.
* Expand Yoast replacement variables such as %%title%% in a term's stored social title and description before printing them.
* Add a disposable WordPress test for term canonical, social output, import order and categories sitemap visibility, and rerun the Yoast category migration fixture against this build.

= 1.0.123 =
* Every value the plugin reads from a form, a link, an upload or a REST request is now cleaned by a WordPress function on the line that reads it, then checked against what that field may hold: fixed choices against their list, numbers against their range, addresses limited to http and https, and lists against the entries the form offered.
* The ChatGPT credential import keeps only the fields the connection uses. Descriptive fields are sanitised, the tokens are checked for shape and kept unchanged, and anything else in the file is dropped. Each part of the upload is read and validated on its own. Shared AI library 1.5.1.
* The Person profile addresses, the legacy settings groups, sitemap options, per-post and per-term fields, redirect forms, retention forms and the list filters each have their own allowlist. A list sent where a single value belongs is refused instead of being read.
* PageSpeed reports and AI suggestions are reduced to the fields the screens show before they are cached, and text coming back from Google or an AI provider is sanitised before it is stored or returned.
* Output on the settings and dashboard screens is escaped for where it lands, including titles shown in the migration log and messages returned to the screen by the tools.
* The posts list bulk action checks that you can edit each post, and the redirect manager ignores a post you cannot edit.
* Fixed: title and description templates keep their `%%` markers when saved. `%%category%%` and `%%date%%` were being shortened on save.
* Fixed: the daily PageSpeed check now runs on schedule. A failed test is no longer stored or reported as a score of zero, and the schedule is removed when monitoring is turned off.
* The view counter only accepts a hit sent by a page on this site, cleans the referrer it is given, and never counts a password-protected post.
* Fixed: a PageSpeed report is kept when only one of the mobile and desktop tests succeeds.
* Fixed: sitemap locks, the dashboard post batches, the retention overlap report and the ChatGPT token refresh lock now work on SQLite as well as MySQL and MariaDB.

= 1.0.122 =
* Fixed: on hosts that deploy by release folder, a long WP-CLI job could lose the sitemap store when a later deploy removed the folder it started on, and stop recording sitemap changes. The store is now held by its real location.

= 1.0.121 =
* Activation is now instant. The database index build used to run twice during activation, with a half-second pause after each index; it now runs only in the background shortly after activation, as it was already scheduled to.

= 1.0.120 =
* Sitemaps now work on sites that use the SQLite database (WordPress Playground, for one). The sitemap page count used a MySQL-only function, so the first sitemap request after activation answered 503 there. MySQL and MariaDB sites run the same query as before.
* The Google Site Kit access token is no longer stored. It is read for the current request only, and a user who cannot manage the site only ever uses their own Site Kit connection. A token saved by an earlier version is no longer read and expires within five minutes.

= 1.0.119 =
* Share image fields keep percent-encoded characters in their address. They were being deleted on save, which left the image tag pointing at a missing file.

= 1.0.118 =
* Automatic meta descriptions, og:description and twitter:description no longer carry page-builder shortcodes such as Avada's `[fusion_builder_container]`, including on a static front page. Registered shortcode tags are removed, and so are leftover builder tags when the builder plugin is inactive; the words they wrap are kept. Thanks to totaalben for the report.
* A post or page with no social image and no featured image now shares the first image in its content (using the attachment's size and alt text where it can find one, including Avada image frames) before falling back to the Default Social Image. Thanks to totaalben for the report.

= 1.0.117 =
* Save every Ace settings form through the one shared save bar: White Hat, Tracking, the Sheets schedule, view counting, Clarity and the AI connection settings. Autosave stays off on these forms, a no-JavaScript save still works, and Clarity's Disconnect now sits in its own form so a save can never trigger it. Thanks to [Faisal Ahammad](https://github.com/faisalahammad) for the contribution.
* The shared AI connection page joins a host plugin's save bar only when that plugin opts in, so other plugins carrying the same library keep their own Save button.
* Auto-save in the settings save bar is now off until you turn it on, and the switch only appears on pages where a form can auto-save. Turning it on is remembered in that browser, as before.
* Shared AI library 1.5.0, identical in every Ace plugin that offers AI: Claude Code joins Codex CLI as a text connection through a runner you set up on your own server (the connection screen explains how), every provider stops when WordPress's own AI switch is off, the screen recommends WordPress AI when a provider is set up under Settings > Connectors, and a read-only Abilities API ability reports the connection without any keys.

= 1.0.116 =
* Add a publication window for the news sitemap (Settings, News publication window): posts older than the chosen number of months leave the news sitemap unless they are in a selected term. Zero keeps every post.
* Keep every value of a multiple select when the settings save bar checks for changes.

= 1.0.115 =
* Write spreadsheet-safe CSV exports: a retention report or tracking cell that starts with =, +, -, @, a tab or a carriage return is saved as text, so it never runs as a formula.
* Keep the retention report counts for an hour without a persistent object cache too, and read the stored report rows in pages of 1,000, so large sites no longer load every report row on each admin page.
* Clear the plugin's scheduled jobs when it is deactivated.
* Let sites add stored noindex and nofollow keys through the `acecrawl_noindex_post_keys`, `acecrawl_noindex_post_advanced_keys`, `acecrawl_noindex_term_keys` and `acecrawl_nofollow_keys` filters, and extra robots directives through `acecrawl_restrictive_robots`.
* Keep tracking totals when a rollup query fails, report sitemap query failures, and check the tracking and retention queue tables before enabling them. Correct term redirect routing for plain and pretty permalinks.

= 1.0.114 =
* Remove duplicate share tags whenever the page is being buffered anyway, for example by a page cache. This restores the tidy-up for themes and site plugins that print their own `og:title` or `og:description`, without bringing back a buffer on sites that do not have one.

= 1.0.113 =
* Support WordPress 7.2, which no longer builds XSL stylesheets for sitemaps. The plugin stops using the stylesheet filters that 7.2 deprecates, and the readable sitemap view carries its own base styles so it looks the same as before.

= 1.0.112 =
* Retain SEO settings, metadata, redirects, analytics and retention history when WordPress deletes the plugin. Remove disposable sitemap leases, cached files, transients and scheduled jobs.
* Give the editor meta boxes and shared AI admin identifiers distinct prefixes. Existing shared connection settings keep their stored names. Older companion libraries use one elected bundle in either plugin load order.
* Limit legacy sitemap cache cleanup to recognised cache hashes and validate malformed editor and export inputs before use.
* Stop holding every page in a buffer. Share tags now print early in the head, and the page is buffered to remove duplicate share tags only when another SEO plugin is active or the `acecrawl_clean_head_output` filter asks for it. Thanks to [Faisal Ahammad](https://github.com/faisalahammad) for the proposal.
* Explain Search Console failures (sign-in not accepted, no access to the property, address outside the property, quota spent), pause requests for ten minutes once Google reports the quota is spent, and add a "Check index status" button to the editor for administrators. Thanks to [Faisal Ahammad](https://github.com/faisalahammad) for the proposal.
* Show the Ace Crawl breadcrumb trail in the WordPress 7.0 Breadcrumbs block, so the visible trail matches the structured data. Thanks to [Faisal Ahammad](https://github.com/faisalahammad) for the contribution.
* Register three read-only abilities with the WordPress Abilities API (6.9 and later): post analysis, image alt coverage and the orphan page report. Thanks to [Faisal Ahammad](https://github.com/faisalahammad) for the contribution.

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

On database connection failure in debug mode, custom PHP error handlers may receive the native WordPress database connection warning.
