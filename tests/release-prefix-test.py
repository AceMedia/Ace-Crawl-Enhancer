#!/usr/bin/env python3
"""Check the actual upload archive, including namespace and packaging regressions."""
import re
import sys
from pathlib import PurePosixPath
from zipfile import ZipFile

archive = sys.argv[1] if len(sys.argv) > 1 else None
if not archive:
    raise SystemExit('Usage: python3 tests/release-prefix-test.py dist/ace-crawl-enhancer-VERSION.zip')
errors = []
with ZipFile(archive) as release:
    entries = {str(PurePosixPath(name).relative_to('ace-crawl-enhancer')): release.read(name) for name in release.namelist()}
    for name, content in entries.items():
        if name.startswith(('compat/', 'tests/', 'docs/')):
            errors.append(f'{name}: source-only file in release')
        if not name.endswith('.php'):
            continue
        text = content.decode()
        if 'acecrawl-source-only' in text or 'compat/legacy-names.php' in text or 'AceCrawlLegacyNames' in text:
            errors.append(f'{name}: source-only compatibility code in release')
        for match in re.finditer(r'''\b(?:class|interface|trait)\s+((?:ACE_|AceSeo|AceSEO)[A-Za-z0-9_]*)''', text):
            errors.append(f'{name}: old class declaration {match[1]}')
        for match in re.finditer(r'''\bfunction\s+(ace_[A-Za-z0-9_]+)\s*\(''', text):
            errors.append(f'{name}: old function declaration {match[1]}')
        for match in re.finditer(r'''\b(?:define|get_option|add_option|update_option|delete_option|get_site_option|add_site_option|update_site_option|register_setting|add_settings_section|add_settings_field)\s*\(\s*['"]((?:ace_|ACE_)[^'"]*)['"]''', text):
            errors.append(f'{name}: non-distinct registry name {match[1]}')
        for match in re.finditer(r'''\b(?:wp_(?:enqueue|dequeue|deregister|register|localize|add_inline)_(?:script|style)|wp_(?:script|style)_is|(?:AceCrawlAssets|\\AceCrawlAssets)::(?:script|style|inline_script|inline_style))\s*\(\s*['"](ace-[^'"]+)['"]''', text):
            errors.append(f'{name}: old asset handle {match[1]}')
        for match in re.finditer(r'''\b(?:wp_create_nonce|wp_verify_nonce|wp_nonce_field|check_ajax_referer|check_admin_referer)\s*\([^;\n]*?['"](ace_(?:seo|sitemap)_[^'"]+)['"]''', text):
            errors.append(f'{name}: old nonce identifier {match[1]}')
        for match in re.finditer(r'''\b(?:add_meta_box|wp_add_dashboard_widget|wp_nonce_field|wp_create_nonce|check_ajax_referer|check_admin_referer|WP_Error)\s*\(\s*['"]((?:ace_|ace-)[^'"]*)['"]''', text):
            errors.append(f'{name}: short plugin or shared-library identifier {match[1]}')
        for match in re.finditer(r'''\b(?:add_options_page|add_submenu_page)\s*\([^;]*?['"](ace-ai-[^'"]*)['"]''', text):
            errors.append(f'{name}: short shared admin page slug {match[1]}')
        for match in re.finditer(r'''['"]((?:assets|includes)/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+\.(?:php|js|css))['"]''', text):
            if match[1] not in entries:
                errors.append(f'{name}: missing packaged asset {match[1]}')
        for legacy in ('ace_sitemap', 'ace_sitemap_meta', 'ace_sitemap_locks', 'ace_sitemap_stats'):
            if re.search(r'''['"]''' + legacy + r'''['"]''', text):
                errors.append(f'{name}: old cache group {legacy}')
    # Stored data takes the acecrawl prefix too; the old names live only in source-only code.
    runtime = entries['includes/plugin-runtime.php'].decode()
    names = entries['includes/acecrawl-names.php'].decode()
    if "'meta'      => '_acecrawl_'" not in names or "'plan'      => 'acecrawl_plan'" not in names:
        errors.append('Stored data names are not the acecrawl ones')
    bootstrap = entries['includes/shared-ai/bootstrap.php'].decode()
    if re.search(r'''\bfunction\s+ace_ai_|\$GLOBALS\[['"]ace_ai_bundles['"]\]\[''', bootstrap):
        errors.append('A plugin-owned short global accessor or unconditional legacy bundle registration was introduced')
    old_data = re.compile(r'''_ace_seo_|(?<![A-Za-z0-9_$-])ace_seo_|(?<![A-Za-z0-9_$-])ace_retention_|ace-seo/|page=ace-seo|(?<![A-Za-z0-9_$-])ace_ai_bundles|aceSeo[A-Z]|aceSEO''')
    for name, content in entries.items():
        if name.endswith(('.php', '.js', '.json')) and not name.endswith('.asset.php'):
            checked_text = content.decode()
            if name == 'includes/acecrawl-legacy-warning.php':
                # The warning only reads these exact legacy identifiers to detect unmigrated data.
                for literal in (
                    "'ace_seo_options'",
                    "'ace_seo_settings'",
                    "'_ace_seo_'",
                    "'ace_seo_redirects'",
                    "'ace_seo_analytics'",
                    "'ace_seo_crawl_errors'",
                    "'ace_seo_post_hits'",
                    "'ace_seo_post_referrers'",
                    "'ace_seo_daily_views'",
                    "'ace_retention_jobs'",
                    "'ace_retention_queue_schema'",
                    "'ace_seo_activation_date'",
                    "'ace_seo_advanced_settings'",
                    "'ace_seo_db_optimization_pending'",
                    "'ace_seo_db_optimization_results'",
                    "'ace_seo_db_optimization_scheduled'",
                    "'ace_seo_db_optimized'",
                    "'ace_seo_digest_latest'",
                    "'ace_seo_optimization_progress'",
                    "'ace_seo_orphan_scan_progress'",
                    "'ace_seo_retention_actions_log'",
                    "'ace_seo_retention_options'",
                    "'ace_seo_retention_progress'",
                    "'ace_seo_social_settings'",
                    "'ace_seo_timing_suggestions'",
                    "'ace_seo_tracking_alerts'",
                    "'ace_seo_trending_latest'",
                    "'ace_retention_events'",
                    "'ace_seo_cleanup_analytics'",
                    "'ace_seo_daily_performance_check'",
                    "'ace_seo_digest'",
                    "'ace_seo_generate_sitemap'",
                    "'ace_seo_optimize_database'",
                    "'ace_seo_orphan_daily'",
                    "'ace_seo_orphan_scan'",
                    "'ace_seo_tracking_check'",
                    "'ace_seo_trending_weekly'",
                ):
                    checked_text = checked_text.replace(literal, "'legacy-detection-identifier'")
            if name == 'includes/acecrawl-noindex-safety.php':
                # These exact stored keys preserve historic noindex instructions.
                for literal in ("'_ace_seo_meta-robots-noindex'", "'_ace_seo_meta-robots-adv'", "'_ace_seo_meta-robots-nofollow'", "'_ace_seo_noindex'"):
                    checked_text = checked_text.replace(literal, "'legacy-noindex-key'")
            if name == 'includes/acecrawl-legacy-restore.php':
                # Exact pre-rename metadata keys, inspected only by the reviewed offline command.
                for literal in ("'_ace_seo_title'", "'_ace_seo_metadesc'", "'_ace_seo_desc'", "'_ace_seo_canonical'", "'_ace_seo_meta-robots-nofollow'", "'_ace_seo_redirect'", "'_ace_seo_meta-robots-adv'", "'_ace_seo_focuskw'", "'_ace_seo_is_cornerstone'", "'_ace_seo_bctitle'", "'_ace_seo_faq-schema'", "'_ace_seo_unavailable_after'", "'_ace_seo_opengraph-title'", "'_ace_seo_opengraph-description'", "'_ace_seo_opengraph-image'", "'_ace_seo_twitter-title'", "'_ace_seo_twitter-description'", "'_ace_seo_twitter-image'", "'_ace_seo_redirect_to'", "'_ace_seo_redirect_settings'"):
                    checked_text = checked_text.replace(literal, "'legacy-restore-key'")
            if name == 'includes/acecrawl-legacy-general-settings.php':
                # Read this exact old option for automatic, old-only general settings recovery.
                checked_text = checked_text.replace("'ace_seo_options'", "'legacy-general-option'")
            if name == 'includes/plugin-runtime.php':
                # Preserve the exact historical saved block name and guard its registration.
                checked_text = checked_text.replace("'ace-seo/breadcrumbs'", "'legacy-breadcrumb-block'")
            if name == 'includes/acecrawl-legacy-restore-option.php':
                # Exact legacy settings keys inspected by the optional offline command.
                for literal in ("'ace_seo_options'", "'ace_seo_settings'", "'ace_seo_social_settings'", "'ace_seo_advanced_settings'", "'ace_seo_retention_options'"):
                    checked_text = checked_text.replace(literal, "'legacy-setting-key'")
            if name in ('includes/acecrawl-legacy-restore-table.php', 'includes/acecrawl-legacy-restore-table-command.php', 'includes/acecrawl-legacy-restore-daily-command.php', 'includes/acecrawl-legacy-restore-tracker-command.php'):
                # Historic analytics table suffix, used only for explicitly reviewed recovery.
                checked_text = checked_text.replace("'ace_seo_analytics'", "'legacy-analytics-table'")
                checked_text = checked_text.replace("'ace_seo_daily_views'", "'legacy-daily-views-table'")
                checked_text = checked_text.replace("'ace_seo_post_hits'", "'legacy-hits-table'")
                checked_text = checked_text.replace("'ace_seo_post_referrers'", "'legacy-referrers-table'")
            if name == 'includes/acecrawl-legacy-batch.php':
                # Exact keys enumerated for explicitly reviewed, bounded batches.
                for literal in ("'_ace_seo_title'", "'_ace_seo_metadesc'", "'_ace_seo_desc'", "'_ace_seo_'"):
                    checked_text = checked_text.replace(literal, "'legacy-batch-key'")
            if name in ('includes/acecrawl-legacy-title-auto.php', 'includes/acecrawl-legacy-title-worker.php', 'includes/acecrawl-legacy-title-scheduler.php'):
                # Only this exact historic title key is used for automatic title recovery.
                checked_text = checked_text.replace("'_ace_seo_title'", "'legacy-title-key'")
            if name in ('includes/acecrawl-legacy-redirect-auto.php', 'includes/acecrawl-legacy-redirect-materialize.php', 'includes/acecrawl-legacy-redirect-worker.php', 'includes/acecrawl-legacy-redirect-scheduler.php'):
                # Only these exact historic metadata keys are used for redirect recovery.
                for literal in ("'_ace_seo_redirect_to'", "'_ace_seo_redirect_settings'"):
                    checked_text = checked_text.replace(literal, "'legacy-redirect-key'")
            if name == 'includes/frontend/class-ace-seo-term-redirect.php':
                # Historical key is used only to withhold unresolved legacy redirects.
                checked_text = checked_text.replace("'_ace_seo_redirect'", "'legacy-term-redirect-key'")
            if name == 'includes/acecrawl-legacy-scalar-auto.php':
                # Only these exact historic metadata keys are used for scalar recovery.
                for literal in ("'_ace_seo_title'", "'_ace_seo_metadesc'", "'_ace_seo_desc'", "'_ace_seo_redirect'", "'_ace_seo_canonical'", "'_ace_seo_opengraph-title'", "'_ace_seo_opengraph-description'", "'_ace_seo_opengraph-image'", "'_ace_seo_twitter-title'", "'_ace_seo_twitter-description'", "'_ace_seo_twitter-image'"):
                    checked_text = checked_text.replace(literal, "'legacy-scalar-key'")
            if name == 'includes/class-ace-seo-activator.php':
                # Detect the exact historic analytics table before preparing an empty destination.
                checked_text = checked_text.replace("'ace_seo_analytics'", "'legacy-analytics-table'")
            for match in old_data.finditer(checked_text):
                if name == 'includes/shared-ai/bootstrap.php' and match[0] == 'ace_ai_bundles':
                    continue  # The already-loaded external library owns this registry.
                errors.append(f'{name}: old stored-data or interface name {match[0]}')
    settings_view = entries['includes/admin/views/settings.php'].decode()
    if 'window.aceYoastRefresh' in settings_view or settings_view.count('window.acecrawlYoastRefresh') != 3:
        errors.append('Yoast refresh must use the distinct Crawl-owned window global in both registrations and listeners')
    if 'ACE_SEO_Performance' in runtime:
        errors.append('Frontend cached metadata still calls the old class')
if errors:
    raise SystemExit('\n'.join(errors))
print(f'PASS release namespace, nonce, asset reference, compatibility exclusion and persisted data contracts ({len(entries)} files).')
