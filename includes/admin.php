<?php
/**
 * LGL BTI Admin: Menu, Settings Page, and Main Splitter UI
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// =============================================================
// MENU
// =============================================================

add_action( 'admin_menu', 'lgl_bti_admin_menu' );

function lgl_bti_admin_menu() {
    add_menu_page(
        'LGL BTI Gift Splitter',
        'BTI Splitter',
        'manage_options',
        'lgl-bti-splitter',
        'lgl_bti_main_page',
        'dashicons-chart-area',
        30
    );
    add_submenu_page(
        'lgl-bti-splitter',
        'BTI Splitter Settings',
        'Settings',
        'manage_options',
        'lgl-bti-settings',
        'lgl_bti_settings_page'
    );
}

// =============================================================
// SETTINGS PAGE
// =============================================================

add_action( 'admin_init', 'lgl_bti_register_settings' );

function lgl_bti_register_settings() {
    register_setting( 'lgl_bti_settings_group', LGL_BTI_OPTION_NAME, array(
        'sanitize_callback' => 'lgl_bti_sanitize_settings',
    ) );
}

function lgl_bti_sanitize_settings( $input ) {
    $clean = array();
    $clean['lgl_api_key']      = sanitize_text_field( $input['lgl_api_key']      ?? '' );
    $clean['lgl_account_url']  = esc_url_raw( rtrim( trim( $input['lgl_account_url'] ?? '' ), '/' ) );
    $clean['master_fund_id']   = absint( $input['master_fund_id']  ?? 2436 );
    $clean['bti_fund_id']      = absint( $input['bti_fund_id']     ?? 2552 );
    $clean['bti_field_name']   = sanitize_text_field( $input['bti_field_name']   ?? 'BTI' );
    $clean['split_start_date'] = sanitize_text_field( $input['split_start_date'] ?? '2024-07-01' );
    $clean['gift_delay_ms']    = max( 0, intval( $input['gift_delay_ms']  ?? 500 ) );
    $clean['chunk_size']       = max( 1, min( 50, intval( $input['chunk_size'] ?? 25 ) ) );

    // Clear cached gift type ID when settings change — fund/field may have changed
    delete_transient( 'lgl_bti_gift_type_id' );

    return $clean;
}

function lgl_bti_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    if ( isset( $_GET['settings-updated'] ) ) {
        LGL_BTI_Settings::get_instance()->reload();
    }
    $s = LGL_BTI_Settings::get_instance();
    $opts = get_option( LGL_BTI_OPTION_NAME, array() );
    ?>
    <div class="wrap">
        <h1>BTI Splitter Settings</h1>

        <?php if ( isset( $_GET['settings-updated'] ) ) : ?>
            <div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
        <?php endif; ?>

        <form method="post" action="options.php">
            <?php settings_fields( 'lgl_bti_settings_group' ); ?>
            <table class="form-table" role="presentation">

                <tr>
                    <th scope="row"><label for="lgl_bti_lgl_api_key">LGL API Key</label></th>
                    <td>
                        <input type="password" id="lgl_bti_lgl_api_key"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[lgl_api_key]"
                               value="<?php echo esc_attr( $opts['lgl_api_key'] ?? '' ); ?>"
                               style="width:420px" autocomplete="off">
                        <p class="description">Found in LGL → Settings → Integration Settings → LGL API.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="lgl_bti_account_url">LGL Account URL</label></th>
                    <td>
                        <input type="text" id="lgl_bti_account_url"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[lgl_account_url]"
                               value="<?php echo esc_attr( $opts['lgl_account_url'] ?? 'https://carlmontcaf.littlegreenlight.com' ); ?>"
                               style="width:420px">
                        <p class="description">Your LGL account base URL — no trailing slash.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="lgl_bti_master_fund_id">Master Fund ID</label></th>
                    <td>
                        <input type="number" id="lgl_bti_master_fund_id"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[master_fund_id]"
                               value="<?php echo esc_attr( $opts['master_fund_id'] ?? 2436 ); ?>"
                               style="width:120px">
                        <p class="description">LGL Fund ID for CAF Unrestricted (the source fund). Currently: <strong><?php echo esc_html( $s->get_master_fund_id() ); ?></strong></p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="lgl_bti_bti_fund_id">BTI Split Fund ID</label></th>
                    <td>
                        <input type="number" id="lgl_bti_bti_fund_id"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[bti_fund_id]"
                               value="<?php echo esc_attr( $opts['bti_fund_id'] ?? 2552 ); ?>"
                               style="width:120px">
                        <p class="description">LGL Fund ID for the BTI Split Fund (the destination fund). Currently: <strong><?php echo esc_html( $s->get_bti_fund_id() ); ?></strong></p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="lgl_bti_bti_field_name">BTI Custom Field Name</label></th>
                    <td>
                        <input type="text" id="lgl_bti_bti_field_name"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[bti_field_name]"
                               value="<?php echo esc_attr( $opts['bti_field_name'] ?? 'BTI' ); ?>"
                               style="width:200px">
                        <p class="description">Name of the BTI percentage custom field in LGL, exactly as it appears. Currently: <strong><?php echo esc_html( $s->get_bti_field_name() ); ?></strong></p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="lgl_bti_split_start_date">Default Start Date</label></th>
                    <td>
                        <input type="date" id="lgl_bti_split_start_date"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[split_start_date]"
                               value="<?php echo esc_attr( $opts['split_start_date'] ?? '2024-07-01' ); ?>">
                        <p class="description">Default "gifts on or after" date on the splitter page. Can be overridden per-run.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="lgl_bti_gift_delay_ms">API Write Delay (ms)</label></th>
                    <td>
                        <input type="number" id="lgl_bti_gift_delay_ms"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[gift_delay_ms]"
                               value="<?php echo esc_attr( $opts['gift_delay_ms'] ?? 500 ); ?>"
                               style="width:100px" min="0" max="5000">
                        <p class="description">Milliseconds to pause between each gift write. Recommended: 500ms. Lower values risk hitting LGL rate limits.</p>
                    </td>
                </tr>

                <tr>
                    <th scope="row"><label for="lgl_bti_chunk_size">Chunk Size</label></th>
                    <td>
                        <input type="number" id="lgl_bti_chunk_size"
                               name="<?php echo LGL_BTI_OPTION_NAME; ?>[chunk_size]"
                               value="<?php echo esc_attr( $opts['chunk_size'] ?? 25 ); ?>"
                               style="width:100px" min="1" max="50">
                        <p class="description">Gifts processed per AJAX batch. Keep at 25 unless you experience timeouts.</p>
                    </td>
                </tr>

            </table>
            <?php submit_button( 'Save Settings' ); ?>
        </form>
    </div>
    <?php
}

// =============================================================
// MAIN SPLITTER PAGE
// =============================================================

function lgl_bti_main_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    $settings     = LGL_BTI_Settings::get_instance();
    $running      = get_transient( 'lgl_bti_running' );
    $gift_type_id = lgl_bti_get_gift_type_id();
    $delay_secs   = $settings->get_gift_delay_microseconds() / 1000000;
    $nonce        = wp_create_nonce( 'lgl_bti_split' );
    $account_url  = $settings->get_account_url();
    ?>
    <div class="wrap">
        <h1>LGL BTI Gift Splitter</h1>

        <style>
            @keyframes fadeIn { from { opacity:0; transform:translateY(-6px); } to { opacity:1; transform:translateY(0); } }
            #lgl-bti-live-results tr { animation: fadeIn 0.35s ease-in; }
            .lgl-bti-card { padding:15px; margin:16px 0; border-radius:4px; border:1px solid; }
            .lgl-bti-card.green  { background:#d4edda; border-color:#28a745; }
            .lgl-bti-card.blue   { background:#e7f3ff; border-color:#0073aa; }
            .lgl-bti-card.cyan   { background:#d1ecf1; border-color:#17a2b8; }
            .lgl-bti-card.yellow { background:#fff3cd; border-color:#856404; }
            .lgl-bti-card.red    { background:#f8d7da; border-color:#dc3545; }
        </style>

        <?php if ( ! $settings->is_configured() ) : ?>
            <div class="notice notice-error">
                <p>⚠️ <strong>API key not configured.</strong>
                Set it on the <a href="<?php echo admin_url( 'admin.php?page=lgl-bti-settings' ); ?>">Settings page</a>.</p>
            </div>
        <?php endif; ?>

        <?php
        // ── Zombie / running session banner ───────────────────────────────────
        if ( $running ) :
            $elapsed   = time() - ( $running['started_at'] ?? time() );
            $mins      = floor( $elapsed / 60 );
            $secs      = $elapsed % 60;
            $age       = ( $mins > 0 ? $mins . 'm ' : '' ) . $secs . 's';
            $is_zombie = $elapsed > 20 * 60;
        ?>
        <div class="lgl-bti-card <?php echo $is_zombie ? 'red' : 'yellow'; ?>">
            <strong><?php echo $is_zombie ? '🧟 Zombied Session Detected' : '⚠️ Session In Progress'; ?></strong><br>
            Session: <code><?php echo esc_html( $running['session_id'] ); ?></code> &nbsp;|&nbsp;
            Started: <?php echo esc_html( date( 'Y-m-d H:i:s', $running['started_at'] ) ); ?> (<?php echo esc_html( $age ); ?> ago)<br>
            Mode: <?php echo $running['dry_run'] ? 'Dry Run' : '<strong>LIVE RUN</strong>'; ?> &nbsp;|&nbsp;
            Date filter: <?php echo esc_html( $running['start_date'] ); ?><br><br>
            <?php if ( $is_zombie ) : ?>
                <span style="color:#dc3545">This session has been running over 20 minutes and is likely stuck.</span><br><br>
            <?php endif; ?>
            <button id="lgl-bti-kill-btn" class="button" style="background:#dc3545;color:white;border-color:#dc3545;">
                🛑 Kill This Session &amp; Clear State
            </button>
            <span id="lgl-bti-kill-status" style="margin-left:10px;font-size:12px;"></span>
        </div>
        <?php endif; ?>

        <!-- Config summary -->
        <div class="lgl-bti-card green">
            <strong>✅ Configuration</strong><br>
            Master Fund: CAF Unrestricted (ID: <?php echo esc_html( $settings->get_master_fund_id() ); ?>)<br>
            BTI Fund: CAF BTI Split Fund (ID: <?php echo esc_html( $settings->get_bti_fund_id() ); ?>)<br>
            BTI Field: <code><?php echo esc_html( $settings->get_bti_field_name() ); ?></code><br>
            Gift Type Filter: Gift (ID: <?php echo $gift_type_id ? esc_html( $gift_type_id ) : '<em>not resolved — check API key</em>'; ?>)<br>
            Rate Limit Delay:
            <?php
            if ( $delay_secs == 0 ) {
                echo '<span style="color:#dc3545">⚠️ NO DELAY — will hit rate limits!</span>';
            } elseif ( $delay_secs < 0.5 ) {
                echo '<span style="color:#856404">⚠️ ' . $delay_secs . 's per gift (may hit rate limits)</span>';
            } else {
                echo '<span style="color:#155724">✓ ' . $delay_secs . 's per gift</span>';
            }
            ?>
        </div>

        <!-- Date and query mode -->
        <div class="lgl-bti-card blue">
            <strong>🔍 Query Mode</strong><br><br>

            <label for="lgl-bti-start-date"><strong>Start Date (gifts on or after):</strong></label>
            <input type="date" id="lgl-bti-start-date"
                   value="<?php echo esc_attr( $settings->get_split_start_date() ); ?>"
                   style="margin-left:10px;padding:5px;">
            <span style="color:#666;font-size:12px;margin-left:10px;">Default: <?php echo esc_html( $settings->get_split_start_date() ); ?></span>
            <br><br>

            <select id="lgl-bti-query-mode" style="padding:5px;min-width:300px;">
                <option value="received">Gift Received Date — initial / full run</option>
                <option value="updated">Last Updated Date — catch edits &amp; corrections</option>
                <option value="created">Created Date — newly entered gifts only</option>
            </select>

            <div id="lgl-bti-query-preview"
                 style="margin-top:10px;padding:8px;background:#f0f0f0;font-family:monospace;font-size:12px;">
                funds=in|<?php echo esc_html( $settings->get_master_fund_id() ); ?>;date_from=<?php echo esc_html( $settings->get_split_start_date() ); ?>
            </div>
            <div style="margin-top:8px;font-size:12px;color:#0073aa;">
                <strong>Received:</strong> gifts received on/after date &nbsp;|&nbsp;
                <strong>Updated:</strong> gifts modified on/after date (use to catch BTI% corrections) &nbsp;|&nbsp;
                <strong>Created:</strong> gifts entered into LGL on/after date
            </div>
        </div>

        <!-- How it works -->
        <div class="lgl-bti-card cyan">
            <strong>⚙️ How It Works</strong><br>
            • Gift has BTI% &gt; 0 → create BTI Split Fund gift for <em>amount × BTI%</em> with BTI field set<br>
            • BTI gift already exists, percentage unchanged → skipped (idempotent)<br>
            • BTI gift already exists, percentage changed → amount + BTI field updated<br>
            • BTI = 0 or blank → skipped entirely<br>
            • Processes <?php echo esc_html( $settings->get_chunk_size() ); ?> gifts per batch with live progress
        </div>

        <!-- Actions -->
        <h2>Actions</h2>
        <p>
            <button id="lgl-bti-dry-run-btn" class="button button-secondary" style="margin-right:10px;">
                🔍 Dry Run (Preview Only)
            </button>
            <button id="lgl-bti-process-btn" class="button button-primary" style="margin-right:10px;">
                ▶️ Process Gifts (Live Run)
            </button>
            <button id="lgl-bti-plan-btn" class="button button-primary"
                    style="display:none;background:#28a745;border-color:#1e7e34;margin-right:10px;">
                ⚡ Run Live (from plan)
            </button>
            <button id="lgl-bti-stop-btn" class="button button-secondary" style="display:none;margin-left:10px;">
                ⏸️ Stop
            </button>
        </p>

        <div id="lgl-bti-plan-notice"
             style="display:none;background:#d4edda;border:1px solid #28a745;padding:10px 15px;margin:10px 0;border-radius:4px;">
            ✅ Dry run complete — plan cached. <strong>⚡ Run Live (from plan)</strong> will execute only the
            <span id="lgl-bti-plan-count">0</span> pending creates/updates with no re-fetching.
        </div>

        <!-- Progress bar -->
        <div id="lgl-bti-progress-section" style="display:none;margin:20px 0;padding:20px;background:#f8f9fa;border:1px solid #dee2e6;border-radius:8px;">
            <div style="background:#fff;padding:12px;border-radius:4px;border-left:4px solid #0073aa;margin-bottom:15px;">
                <strong>Status:</strong> <span id="lgl-bti-status-text">Initializing…</span>
            </div>
            <div style="width:100%;background:#e9ecef;height:35px;margin:10px 0;border-radius:17px;overflow:hidden;">
                <div id="lgl-bti-progress-bar"
                     style="width:0%;background:linear-gradient(90deg,#28a745,#20c997);height:100%;
                            transition:width 0.5s ease;display:flex;align-items:center;justify-content:center;
                            color:white;font-weight:bold;font-size:14px;">
                    <span id="lgl-bti-progress-pct">0%</span>
                </div>
            </div>
        </div>

        <div id="lgl-bti-results-section" style="margin-top:20px;"></div>

    </div><!-- .wrap -->

    <script>
    jQuery(document).ready(function($) {

        var ajaxurl = '<?php echo admin_url( 'admin-ajax.php' ); ?>';
        var nonce   = '<?php echo esc_js( $nonce ); ?>';
        var masterFundId   = <?php echo intval( $settings->get_master_fund_id() ); ?>;
        var defaultDate    = '<?php echo esc_js( $settings->get_split_start_date() ); ?>';
        var giftTypeId     = <?php echo $gift_type_id ? intval( $gift_type_id ) : 'null'; ?>;
        var accountUrl     = '<?php echo esc_js( $account_url ); ?>';

        // ── Kill session ──────────────────────────────────────────────────────
        $('#lgl-bti-kill-btn').on('click', function() {
            if (!confirm('Kill the running session and clear all state?\n\nThis will NOT undo gifts already processed.')) return;
            var $btn = $(this), $st = $('#lgl-bti-kill-status');
            $btn.prop('disabled', true).text('Killing…');
            $.post(ajaxurl, { action: 'lgl_bti_kill_session', nonce: nonce }, function(r) {
                if (r.success) {
                    $('#lgl-bti-kill-btn').closest('.lgl-bti-card').css({ background: '#d4edda', 'border-color': '#28a745' });
                    $btn.hide();
                    $st.html('<strong style="color:#155724">✅ Session killed — safe to run again.</strong>');
                } else {
                    $st.html('<span style="color:#dc3545">Error: ' + r.data + '</span>');
                    $btn.prop('disabled', false).text('🛑 Kill This Session & Clear State');
                }
            });
        });

        // ── Query preview ─────────────────────────────────────────────────────
        function updateQueryPreview() {
            var mode      = $('#lgl-bti-query-mode').val();
            var startDate = $('#lgl-bti-start-date').val() || defaultDate;
            var isoDate   = startDate + 'T00:00:00Z';
            var datePart  = mode === 'received' ? 'date_from=' + startDate
                          : mode === 'updated'  ? 'updated_from=' + isoDate
                          :                       'created_from='  + isoDate;
            var q = 'funds=in|' + masterFundId;
            if (giftTypeId) q += ';gift_types=in|' + giftTypeId;
            q += ';' + datePart;
            $('#lgl-bti-query-preview').text(q);
        }
        $('#lgl-bti-query-mode, #lgl-bti-start-date').on('change', updateQueryPreview);

        // ── Run splitter ──────────────────────────────────────────────────────
        var stopRequested        = false;
        var lastDryRunSessionId  = null;
        var lastPlanCount        = 0;

        $('#lgl-bti-stop-btn').on('click', function() {
            stopRequested = true;
            $(this).prop('disabled', true).text('Stopping…');
            $.post(ajaxurl, { action: 'lgl_bti_kill_session', nonce: nonce });
        });

        function runSplitter(dryRun, usePlan) {
            stopRequested = false;
            var sessionId  = usePlan ? lastDryRunSessionId : 'bti_' + Date.now();
            var chunkIndex = 0;
            var totalGifts = 0, totalProcessed = 0, totalSkipped = 0;
            var startTime  = Date.now();
            var timer;

            if (usePlan) { $('#lgl-bti-plan-btn').hide(); $('#lgl-bti-plan-notice').hide(); }
            $('#lgl-bti-dry-run-btn, #lgl-bti-process-btn, #lgl-bti-plan-btn').prop('disabled', true);
            $('#lgl-bti-stop-btn').show().prop('disabled', false).text('⏸️ Stop');
            $('#lgl-bti-progress-section').show();

            $('#lgl-bti-results-section').html(
                '<div id="lgl-bti-live-summary" style="background:#fff3cd;border:1px solid #856404;padding:15px;margin-bottom:10px;border-radius:4px;">' +
                '<h3 style="margin:0 0 8px">' + (dryRun ? '🔍 Dry Run in Progress…' : (usePlan ? '⚡ Executing Plan…' : '▶️ Live Run in Progress…')) + '</h3>' +
                'Found: <strong id="lgl-bti-live-found">0</strong> gifts &nbsp;|&nbsp; ' +
                'Processed: <strong id="lgl-bti-live-processed">0</strong> &nbsp;|&nbsp; ' +
                'Skipped: <strong id="lgl-bti-live-skipped">0</strong> &nbsp;|&nbsp; ' +
                'Elapsed: <strong id="lgl-bti-live-elapsed">0s</strong>' +
                '</div>' +
                '<div style="overflow-x:auto;"><table class="wp-list-table widefat fixed striped" style="font-size:12px;">' +
                '<thead><tr>' +
                '<th style="width:90px">Gift ID</th>' +
                '<th style="width:90px">Amount</th>' +
                '<th style="width:70px">BTI%</th>' +
                '<th style="width:90px">BTI Amount</th>' +
                '<th style="width:130px">Action</th>' +
                '<th>Result</th>' +
                '</tr></thead>' +
                '<tbody id="lgl-bti-live-results"></tbody>' +
                '</table></div>'
            );

            timer = setInterval(function() {
                var elapsed = Math.floor((Date.now() - startTime) / 1000);
                var m = Math.floor(elapsed / 60), s = elapsed % 60;
                $('#lgl-bti-live-elapsed').text((m > 0 ? m + 'm ' : '') + s + 's');
            }, 1000);

            function processChunk() {
                if (stopRequested) { finish(); return; }

                $('#lgl-bti-status-text').text(
                    (dryRun ? 'Dry run' : (usePlan ? 'Executing plan' : 'Processing')) +
                    ' — batch ' + (chunkIndex + 1) + '…'
                );

                $.ajax({
                    url: ajaxurl,
                    method: 'POST',
                    data: {
                        action:      'lgl_bti_split_gifts',
                        nonce:       nonce,
                        dry_run:     dryRun  ? '1' : '0',
                        use_plan:    usePlan ? '1' : '0',
                        query_mode:  $('#lgl-bti-query-mode').val(),
                        start_date:  $('#lgl-bti-start-date').val() || defaultDate,
                        chunk_index: chunkIndex,
                        session_id:  sessionId,
                    },
                    timeout: 120000,
                    success: function(response) {
                        if (!response.success) {
                            showError('Server error: ' + (response.data || 'unknown'));
                            finish();
                            return;
                        }
                        var d = response.data;

                        totalGifts     = Math.max(totalGifts, d.total_found || 0);
                        totalProcessed += (d.processed || 0);
                        totalSkipped   += (d.skipped   || 0);

                        $('#lgl-bti-live-found').text(totalGifts);
                        $('#lgl-bti-live-processed').text(totalProcessed);
                        $('#lgl-bti-live-skipped').text(totalSkipped);

                        if (totalGifts > 0) {
                            var pct = Math.min(95, (totalProcessed + totalSkipped) / totalGifts * 100);
                            $('#lgl-bti-progress-bar').css('width', pct + '%');
                            $('#lgl-bti-progress-pct').text(Math.floor(pct) + '%');
                        }

                        (d.results || []).forEach(function(r) {
                            var color = r.status === 'success' ? '#28a745'
                                      : r.status === 'dry_run' ? '#0073aa'
                                      : r.status === 'skipped' ? '#6c757d'
                                      : '#dc3545';
                            var giftUrl = accountUrl + '/gifts/' + r.gift_id;
                            $('#lgl-bti-live-results').append(
                                '<tr>' +
                                '<td><a href="' + giftUrl + '" target="_blank">' + r.gift_id + ' 🔗</a></td>' +
                                '<td>$' + r.amount + '</td>' +
                                '<td>' + r.bti_pct + '%</td>' +
                                '<td>$' + r.bti_amount + '</td>' +
                                '<td>' + r.action + '</td>' +
                                '<td style="color:' + color + '"><strong>' + r.status + '</strong>' +
                                (r.message ? '<br><small>' + r.message + '</small>' : '') +
                                '</td></tr>'
                            );
                        });

                        var last = $('#lgl-bti-live-results tr:last')[0];
                        if (last) last.scrollIntoView({ behavior: 'smooth', block: 'nearest' });

                        if (d.errors && d.errors.length) {
                            var eh = '<div class="lgl-bti-card red"><h3>⚠️ Errors in this batch</h3><ul>';
                            d.errors.forEach(function(e) { eh += '<li>' + e + '</li>'; });
                            $('#lgl-bti-results-section').append(eh + '</ul></div>');
                        }

                        if (d.is_complete || stopRequested) {
                            if (!stopRequested) {
                                $('#lgl-bti-progress-bar').css('width', '100%');
                                $('#lgl-bti-progress-pct').text('100%');
                                $('#lgl-bti-live-summary').css({ background: '#d4edda', 'border-color': '#28a745' });
                                $('#lgl-bti-live-summary h3').html(
                                    '✅ ' + (dryRun ? 'Dry Run Complete'
                                           : usePlan ? 'Processing Complete (from plan)'
                                           : 'Processing Complete')
                                );
                                if (dryRun && totalProcessed > 0 && d.plan_session_id) {
                                    lastDryRunSessionId = d.plan_session_id;
                                    lastPlanCount       = totalProcessed;
                                    $('#lgl-bti-plan-count').text(totalProcessed);
                                    $('#lgl-bti-plan-notice').show();
                                    $('#lgl-bti-plan-btn').show().prop('disabled', false);
                                }
                            }
                            finish();
                        } else {
                            chunkIndex++;
                            setTimeout(processChunk, 500);
                        }
                    },
                    error: function(xhr, status, err) {
                        showError('AJAX error: ' + status + ' — ' + err);
                        finish();
                    }
                });
            }

            function finish() {
                clearInterval(timer);
                $('#lgl-bti-dry-run-btn, #lgl-bti-process-btn').prop('disabled', false);
                if (lastDryRunSessionId) $('#lgl-bti-plan-btn').prop('disabled', false).show();
                $('#lgl-bti-stop-btn').hide();
                if (stopRequested) $('#lgl-bti-status-text').text('Stopped after batch ' + chunkIndex + '.');
            }

            function showError(msg) {
                $('#lgl-bti-results-section').append(
                    '<div class="lgl-bti-card red"><h3>❌ Error</h3><p>' + msg + '</p></div>'
                );
                $('#lgl-bti-status-text').text('Error — see details below.');
            }

            processChunk();
        }

        $('#lgl-bti-dry-run-btn').on('click', function() {
            if (confirm('Preview all changes without modifying any LGL data?')) runSplitter(true, false);
        });
        $('#lgl-bti-process-btn').on('click', function() {
            if (confirm('⚠️ This will CREATE and UPDATE gifts in LIVE LGL data.\n\nProceed?')) runSplitter(false, false);
        });
        $('#lgl-bti-plan-btn').on('click', function() {
            if (confirm('⚡ Execute ' + lastPlanCount + ' pending creates/updates using the cached dry-run plan?\n\nNo re-fetching — writes only.')) runSplitter(false, true);
        });

    });
    </script>
    <?php
}
