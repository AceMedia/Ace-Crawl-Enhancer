<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
$page = max( 1, absint( wp_unslash( $_GET['preview_page'] ?? 1 ) ) );
$plans = new WP_Query( array( 'post_type' => AceCrawlRetentionPrototype::TYPE, 'post_status' => 'private', 'posts_per_page' => 21,
    'offset' => ( $page - 1 ) * 20, 'orderby' => 'ID', 'order' => 'DESC', 'no_found_rows' => true ) );
?>
<section class="ace-redirect-card ace-redirect-tab-panel">
    <h2>Review a retention redirect</h2>
    <?php $notices = array(
        'saved' => 'Dry-run snapshot saved. No redirect was applied.',
        'kept' => 'Manual keep exclusion saved. Previous previews must be reassessed.',
        'cleared' => 'Manual keep exclusion removed. Previous previews must be reassessed.',
        'dates' => 'Use a finished observation period of at most 367 days.',
        'target' => 'Choose the canonical URL of an editable post or page on this site, without query parameters or fragments.',
        'permission' => 'Administrator permission required.',
    );
    $notice = isset( $_GET['preview_notice'] ) && is_string( $_GET['preview_notice'] ) ? sanitize_key( wp_unslash( $_GET['preview_notice'] ) ) : '';
    if ( $notice ) : ?>
        <p role="status"><strong><?php echo esc_html( $notices[ $notice ] ?? 'Assessment could not be saved. No redirect was applied; try a new preview.' ); ?></strong></p>
    <?php endif; ?>
    <p><strong>Automatic processing is off by default and requires approval for each pair.</strong> Review a replacement, then save an assessment. Missing data is shown as unknown; verified zero traffic is assessed using the site's retention rules. Each assessment preserves its evidence.</p>
    <p>Choose a replacement post or page on this site. Use Existing redirects for manual archive or external destinations. Saving an assessment does not change a redirect.</p>
    <p>Traffic comes from this site's connected Analytics, Search Console or own tracking for the selected dates. <a href="<?php echo esc_url( admin_url( 'admin.php?page=acecrawl-retention' ) ); ?>">Review data coverage and rebuild the retention report</a>.</p>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <?php wp_nonce_field( 'acecrawl_retention_preview' ); ?>
        <input type="hidden" name="action" value="acecrawl_retention_preview">
        <p><label for="retention-source">Source article ID</label><br><input id="retention-source" name="source" type="number" min="1" required></p>
        <details class="ace-destination-search" data-target="retention-destination" data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'acecrawl_redirect_destinations' ) ); ?>">
            <summary>Find a replacement post or page</summary>
            <fieldset class="ace-destination-types"><legend>Search these types</legend>
                <label><input type="checkbox" value="post:post" checked> Posts</label>
                <label><input type="checkbox" value="post:page" checked> Pages</label>
            </fieldset>
            <p><label for="retention-query">Replacement title</label><br><input id="retention-query" type="search" class="ace-destination-query" maxlength="100"> <button type="button" class="button ace-destination-find">Search destinations</button></p>
            <p class="ace-destination-status" role="status" aria-live="polite"></p><ul class="ace-destination-results"></ul>
        </details>
        <p><label for="retention-destination">Replacement URL</label><br><input type="url" class="large-text" id="retention-destination" name="target"></p>
        <p><label for="retention-start">Traffic period starts</label> <input type="date" id="retention-start" name="start" value="<?php echo esc_attr( wp_date( 'Y-m-d', strtotime( '-90 days' ) ) ); ?>">
            <label for="retention-end">Ends</label> <input type="date" id="retention-end" name="end" value="<?php echo esc_attr( wp_date( 'Y-m-d', strtotime( '-1 day' ) ) ); ?>"></p>
        <p><label><input type="checkbox" name="confirmed" value="1"> I have compared both articles: the replacement preserves the subject, reader intent and relevant event edition or historical information.</label></p>
        <p><label for="retention-reason">Why this is a suitable replacement (at least 30 characters)</label><br><textarea class="large-text" rows="3" id="retention-reason" name="reason" maxlength="2000"></textarea></p>
        <details><summary>Link review when no link-data provider is connected</summary>
            <p>Check external backlinks and internal links to the source. Complete this only if both checks confirm zero links. Existing positive link counts cannot be overridden here. This recorded review is valid for 24 hours.</p>
            <p><label><input type="checkbox" name="links_confirmed" value="1"> I checked both external backlinks and internal links and confirmed zero links to this source.</label></p>
            <p><label for="retention-links-source">Where and how you checked the links</label><br><textarea class="large-text" id="retention-links-source" name="links_source" rows="2" maxlength="1000"></textarea></p>
        </details>
        <p><button class="button button-primary" name="operation" value="preview">Save assessment</button></p>
        <p>Protect this source from future automation. These controls only change its manual keep exclusion; they never change a redirect.</p>
        <p><button class="button" name="operation" value="keep" formnovalidate>Pin source: keep</button> <button class="button" name="operation" value="clear-keep" formnovalidate>Remove keep exclusion</button></p>
    </form>
    <h3>Frozen assessments</h3>
    <p>“Passes evidence checks” is a dry-run result, not approval to apply. A changed article, rule or report invalidates a snapshot. No 301 is removed just because a later recommendation changes.</p>
    <?php foreach ( array_slice( $plans->posts, 0, 20 ) as $plan ) : $s = AceCrawlRetentionPrototype::read( $plan ); ?>
        <details class="ace-redirect-card">
        <summary><?php echo esc_html( '#' . $plan->ID . ' — ' . ( $s ? $s['source']['title'] . ' → ' . $s['target']['title'] : 'Snapshot integrity check failed' ) ); ?></summary>
        <?php if ( $s ) :
            $stale = $s['fingerprint'] !== AceCrawlRetentionPrototype::fingerprint( $s['source']['id'], $s['target']['id'] );
            $old = empty( $s['context']['collected_at'] ) || time() - $s['context']['collected_at'] > DAY_IN_SECONDS; ?>
            <p><strong><?php echo $stale ? 'Changed since capture — reassess' : ( $old ? 'Traffic freshness needs reassessment' : ( $s['holds'] ? 'On hold' : 'Ready for approval' ) ); ?></strong><br>
                Captured <?php echo esc_html( wp_date( 'j M Y, H:i T', $s['created'] ) ); ?> by user #<?php echo (int) $s['by']; ?> · Rule <?php echo esc_html( $s['version'] ); ?></p>
            <p><a href="<?php echo esc_url( get_edit_post_link( $s['source']['id'] ) ); ?>">Review source</a> · <a href="<?php echo esc_url( get_edit_post_link( $s['target']['id'] ) ); ?>">Review replacement</a></p>
            <p><?php echo esc_html( $s['review']['reason'] ?: 'No editorial reason supplied.' ); ?></p>
            <?php if ( ! empty( $s['review']['links']['confirmed'] ) ) : ?><p>Link review by user #<?php echo (int) $s['review']['links']['by']; ?> on <?php echo esc_html( wp_date( 'j M Y H:i T', $s['review']['links']['checked_at'] ) ); ?>: <?php echo esc_html( $s['review']['links']['source'] ); ?></p><?php endif; ?>
            <p>Traffic period: <?php echo esc_html( $s['context']['period']['start'] . ' to ' . $s['context']['period']['end'] ); ?>.<br>
                Views: <?php echo esc_html( isset( $s['context']['metrics']['views'] ) ? $s['context']['metrics']['views'] : 'unknown' ); ?> · Search clicks: <?php echo esc_html( isset( $s['context']['metrics']['clicks'] ) ? $s['context']['metrics']['clicks'] : 'unknown' ); ?> · Backlinks: <?php echo esc_html( isset( $s['row']['backlinks'] ) ? $s['row']['backlinks'] : 'unknown' ); ?></p>
            <p>Sources: <?php echo esc_html( implode( ', ', $s['context']['sources'] ?? array() ) ?: 'None confirmed' ); ?>.<br>
                <?php echo empty( $s['assessment']['ready'] ) ? 'Coverage or timing is incomplete. Zero counts do not establish inactivity.' : 'Relevant coverage established; the additional action safeguards still apply.'; ?></p>
            <ul><?php foreach ( $s['holds'] as $hold ) : ?><li><?php echo esc_html( $hold ); ?></li><?php endforeach; ?></ul>
            <?php if ( ! $stale && ! $old && ! $s['holds'] ) : ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'acecrawl_retention_queue' ); ?><input type="hidden" name="action" value="acecrawl_retention_queue"><input type="hidden" name="plan" value="<?php echo (int) $plan->ID; ?>">
                    <button class="button" name="operation" value="approve">Approve this pair for 24 hours</button>
                </form>
            <?php else : ?><p>Approval is unavailable until a new assessment passes every hold.</p><?php endif; ?>
        <?php endif; ?></details>
    <?php endforeach; ?>
    <?php if ( ! $plans->posts ) : ?><p>No dry-run assessments saved yet.</p><?php endif; ?>
    <p><?php foreach ( array( -1 => 'Previous previews', 1 => 'Next previews' ) as $step => $label ) :
        if ( ( -1 === $step && 1 === $page ) || ( 1 === $step && count( $plans->posts ) <= 20 ) ) { continue; } ?>
        <a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'acecrawl-redirects', 'tab' => 'auto', 'preview_page' => $page + $step ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
    <?php endforeach; ?></p>
</section>
<?php include __DIR__ . '/retention-queue.php'; ?>
