<?php
/** Ensure repository source checkouts do not run the release-only conversion. */
require dirname(__DIR__).'/compat/recovery/acecrawl-legacy-general-settings.php';
if (acecrawl_auto_general_settings() !== 'source_install') throw new RuntimeException('Source checkout unexpectedly ran release settings recovery');
echo "source checkout untouched
";
