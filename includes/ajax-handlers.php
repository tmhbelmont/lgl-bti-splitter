<?php
/**
 * LGL BTI AJAX Handlers
 *
 * Handles all wp_ajax_* actions:
 *   lgl_bti_split_gifts     — chunk-by-chunk gift processing (dry run + live)
 *   lgl_bti_check_running   — returns current session state
 *   lgl_bti_kill_session    — force-clears a stuck/zombie session
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// =============================================================
// SESSION: CHECK
// =============================================================

add_action( 'wp_ajax_lgl_bti_check_running', 'lgl_bti_check_running_handler' );

function lgl_bti_check_running_handler() {
    check_ajax_referer( 'lgl_bti_split', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Insufficient permissions' );

    $r = get_transient( 'lgl_bti_running' );
    if ( $r ) {
        wp_send_json_success( array(
            'running'          => true,
            'session_id'       => $r['session_id'],
            'started_at'       => date( 'Y-m-d H:i:s', $r['started_at'] ),
            'elapsed_seconds'  => time() - $r['started_at'],
            'dry_run'          => $r['dry_run'],
            'start_date'       => $r['start_date'],
        ) );
    } else {
        wp_send_json_success( array( 'running' => false ) );
    }
}

// =============================================================
// SESSION: KILL
// =============================================================

add_action( 'wp_ajax_lgl_bti_kill_session', 'lgl_bti_kill_session_handler' );

function lgl_bti_kill_session_handler() {
    check_ajax_referer( 'lgl_bti_split', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Insufficient permissions' );

    $r = get_transient( 'lgl_bti_running' );
    delete_transient( 'lgl_bti_running' );

    if ( ! empty( $r['session_id'] ) ) {
        delete_transient( 'lgl_bti_gifts_' . $r['session_id'] );
        delete_transient( 'lgl_bti_plan_'  . $r['session_id'] );
        error_log( 'LGL BTI: session ' . $r['session_id'] . ' force-killed by user ' . get_current_user_id() );
    }

    wp_send_json_success( array( 'killed' => true ) );
}

// =============================================================
// MAIN: PROCESS CHUNK
// =============================================================

add_action( 'wp_ajax_lgl_bti_split_gifts', 'lgl_bti_split_gifts_handler' );

function lgl_bti_split_gifts_handler() {
    check_ajax_referer( 'lgl_bti_split', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Insufficient permissions' );

    @ini_set( 'log_errors', 1 );

    $settings = LGL_BTI_Settings::get_instance();

    $dry_run     = isset( $_POST['dry_run'] ) && $_POST['dry_run'] === '1';
    $use_plan    = isset( $_POST['use_plan'] ) && $_POST['use_plan'] === '1';
    $query_mode  = sanitize_text_field( $_POST['query_mode']  ?? 'received' );
    $start_date  = sanitize_text_field( $_POST['start_date']  ?? $settings->get_split_start_date() );
    $chunk_index = intval( $_POST['chunk_index'] ?? 0 );
    $session_id  = sanitize_text_field( $_POST['session_id']  ?? uniqid( 'bti_', true ) );

    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ) {
        $start_date = $settings->get_split_start_date();
    }

    $transient_key = 'lgl_bti_gifts_' . $session_id;
    $plan_key      = 'lgl_bti_plan_'  . $session_id;
    $running_key   = 'lgl_bti_running';
    $account_url   = $settings->get_account_url();
    $chunk_size    = $settings->get_chunk_size();
    $delay_us      = $settings->get_gift_delay_microseconds();
    $field_name    = $settings->get_bti_field_name();

    error_log( '=== LGL BTI Chunk ' . $chunk_index . ' | ' . ( $dry_run ? 'DRY' : ( $use_plan ? 'LIVE/PLAN' : 'LIVE' ) ) . ' | session=' . $session_id . ' ===' );

    // ── Use-plan mode: execute cached plan directly, no reads ─────────────────

    if ( $use_plan ) {
        $plan = get_transient( $plan_key );
        if ( ! $plan ) {
            wp_send_json_error( 'Cached plan expired or not found — please run a dry run first.' );
        }

        $total     = count( $plan );
        $start_idx = $chunk_index * $chunk_size;
        $chunk     = array_slice( $plan, $start_idx, $chunk_size );

        if ( empty( $chunk ) ) {
            delete_transient( $plan_key );
            delete_transient( $running_key );
            wp_send_json_success( array(
                'total_found' => $total, 'processed' => 0, 'skipped' => 0,
                'results' => array(), 'errors' => array(), 'is_complete' => true,
            ) );
        }

        $out = array(
            'total_found' => $total, 'processed' => 0, 'skipped' => 0,
            'results' => array(), 'errors' => array(), 'is_complete' => false,
        );

        foreach ( $chunk as $item ) {
            $action            = $item['action'];
            $r                 = null;
            $master_audit_line = null;

            if ( $action === 'create' ) {
                $ts       = lgl_bti_timestamp();
                $bti_note = append_bti_audit( '', "\n[{$ts}] BTI SPLIT: \${$item['bti_amount']} ({$item['bti_pct']}%) split from master gift {$item['gift_id']} (\${$item['master_amount']})" );
                $master_audit_line = "\n[{$ts}] BTI SPLIT: BTI gift created for \${$item['bti_amount']} ({$item['bti_pct']}% of \${$item['master_amount']})";

                $payload = array_filter( array(
                    'received_amount'   => number_format( $item['bti_amount'], 2, '.', '' ),
                    'deductible_amount' => number_format( $item['meta']['deductible_amount'] > 0 ? round( $item['meta']['deductible_amount'] * ( $item['bti_pct'] / 100 ), 2 ) : 0, 2, '.', '' ),
                    'received_date'     => $item['meta']['received_date'],
                    'fund_id'           => $settings->get_bti_fund_id(),
                    'gift_type_id'      => $item['meta']['gift_type_id'],
                    'gift_category_id'  => $item['meta']['gift_category_id'],
                    'payment_type_name' => $item['meta']['payment_type_name'],
                    'check_number'      => $item['meta']['check_number'],
                    'campaign_id'       => $item['meta']['campaign_id'],
                    'appeal_id'         => $item['meta']['appeal_id'],
                    'external_id'       => $item['external_id'],
                    'note'              => $bti_note,
                ), fn( $v ) => ! is_null( $v ) );

                $payload['custom_fields'] = array( array(
                    'name'                   => $field_name,
                    'remove_previous_values' => true,
                    'values'                 => array( array( 'name' => (string) $item['bti_pct'] ) ),
                ) );

                $create_url = $account_url . '/api/v1/constituents/' . $item['meta']['constituent_id'] . '/gifts';
                $resp       = lgl_bti_api_request( $create_url, 'POST', $payload );

                if ( ! $resp || isset( $resp['error'] ) ) {
                    $out['errors'][] = 'Create failed for ' . $item['gift_id'] . ': ' . ( $resp['error'] ?? 'no response' );
                    $out['skipped']++;
                    $r                 = array( 'status' => 'error', 'action' => 'create failed', 'message' => $resp['error'] ?? 'no response' );
                    $master_audit_line = null;
                } else {
                    $out['processed']++;
                    $r = array( 'status' => 'success', 'action' => 'created', 'message' => 'BTI gift ID: ' . $resp['id'] );
                    usleep( $delay_us );
                }

            } else { // update
                $ts = lgl_bti_timestamp();
                $existing_full     = lgl_bti_api_request( $account_url . '/api/v1/gifts/' . $item['existing_gift_id'] );
                $existing_bti_note = ( $existing_full && ! isset( $existing_full['error'] ) ) ? ( $existing_full['note'] ?? '' ) : '';
                $bti_audit         = "\n[{$ts}] BTI RE-SPLIT ({$item['stored_pct']}% → {$item['bti_pct']}%): \${$item['bti_amount']} split from master gift {$item['gift_id']}";
                $master_audit_line = "\n[{$ts}] BTI RE-SPLIT ({$item['stored_pct']}% → {$item['bti_pct']}%): BTI gift {$item['existing_gift_id']} updated to \${$item['bti_amount']}";

                $payload = array(
                    'received_amount'   => number_format( $item['bti_amount'], 2, '.', '' ),
                    'deductible_amount' => number_format( round( $item['meta']['deductible_amount'] * ( $item['bti_pct'] / 100 ), 2 ), 2, '.', '' ),
                    'note'              => append_bti_audit( $existing_bti_note, $bti_audit ),
                    'custom_fields'     => array( array(
                        'name'                   => $field_name,
                        'remove_previous_values' => true,
                        'values'                 => array( array( 'name' => (string) $item['bti_pct'] ) ),
                    ) ),
                );

                $resp = lgl_bti_api_request( $account_url . '/api/v1/gifts/' . $item['existing_gift_id'], 'PATCH', $payload );

                if ( ! $resp || isset( $resp['error'] ) ) {
                    $out['errors'][] = 'Update failed for ' . $item['gift_id'] . ': ' . ( $resp['error'] ?? 'no response' );
                    $out['skipped']++;
                    $r                 = array( 'status' => 'error', 'action' => 'update failed', 'message' => $resp['error'] ?? 'no response' );
                    $master_audit_line = null;
                } else {
                    $out['processed']++;
                    $r = array( 'status' => 'success', 'action' => 'updated', 'message' => $item['stored_pct'] . '% → ' . $item['bti_pct'] . '% | BTI gift ID: ' . $item['existing_gift_id'] );
                    usleep( $delay_us );
                }
            }

            // Write audit trail to master gift
            if ( $master_audit_line ) {
                lgl_bti_write_master_audit( $item['gift_id'], $master_audit_line, $account_url, $out );
            }

            $out['results'][] = array_merge( array(
                'gift_id'    => $item['gift_id'],
                'amount'     => number_format( $item['master_amount'], 2 ),
                'bti_pct'    => $item['bti_pct'],
                'bti_amount' => number_format( $item['bti_amount'], 2 ),
            ), $r );
        }

        if ( ( $start_idx + $chunk_size ) >= $total ) {
            delete_transient( $plan_key );
            delete_transient( $running_key );
            $out['is_complete'] = true;
            error_log( 'LGL BTI (plan) complete — processed=' . $out['processed'] . ' skipped=' . $out['skipped'] );
        }

        wp_send_json_success( $out );
    }

    // ── Chunk 0: fetch all gifts from LGL ─────────────────────────────────────

    if ( $chunk_index === 0 ) {
        set_transient( $running_key, array(
            'session_id' => $session_id,
            'started_at' => time(),
            'dry_run'    => $dry_run,
            'start_date' => $start_date,
        ), 30 * MINUTE_IN_SECONDS );

        $gift_type_id = lgl_bti_get_gift_type_id();
        $all_gifts    = array();
        $offset       = 0;
        $req_count    = 0;
        $max_requests = $settings->get_max_api_requests();
        $master_fund  = $settings->get_master_fund_id();

        do {
            $req_count++;
            $qparts = array( 'funds=in|' . $master_fund );
            if ( $gift_type_id ) $qparts[] = 'gift_types=in|' . $gift_type_id;

            if ( $query_mode === 'received' )     $qparts[] = 'date_from='    . $start_date;
            elseif ( $query_mode === 'updated' )  $qparts[] = 'updated_from=' . $start_date . 'T00:00:00Z';
            else                                  $qparts[] = 'created_from=' . $start_date . 'T00:00:00Z';

            $url  = $account_url . '/api/v1/gifts/search'
                  . '?q[]='    . urlencode( implode( ';', $qparts ) )
                  . '&limit=25&offset=' . $offset;

            $resp = lgl_bti_api_request( $url );

            if ( ! $resp || isset( $resp['error'] ) ) {
                delete_transient( $running_key );
                $detail = ( $resp['error'] ?? 'no response' ) . ' | body: ' . ( $resp['body'] ?? 'none' ) . ' | url: ' . $url;
                wp_send_json_error( 'Gift search failed at offset ' . $offset . ': ' . $detail );
            }

            $items     = $resp['items'] ?? array();
            $all_gifts = array_merge( $all_gifts, $items );
            error_log( 'LGL BTI fetch req ' . $req_count . ': offset=' . $offset . ' returned ' . count( $items ) . ' gifts' );

            $next = $resp['next_item'] ?? null;
            $more = ! is_null( $next ) && count( $items ) > 0;
            if ( $more ) $offset = $next;

        } while ( $more && $req_count < $max_requests );

        if ( $req_count >= $max_requests ) {
            error_log( 'LGL BTI WARNING: Hit max API requests cap. Results may be incomplete — check start date.' );
        }

        // Client-side type filter fallback (in case server-side filter is lossy)
        if ( $gift_type_id ) {
            $all_gifts = array_values( array_filter(
                $all_gifts,
                fn( $g ) => isset( $g['gift_type_id'] ) && $g['gift_type_id'] == $gift_type_id
            ) );
        }

        if ( empty( $all_gifts ) ) {
            delete_transient( $running_key );
            wp_send_json_success( array(
                'total_found' => 0, 'processed' => 0, 'skipped' => 0,
                'results' => array(), 'errors' => array(), 'is_complete' => true,
            ) );
        }

        set_transient( $transient_key, $all_gifts, 30 * MINUTE_IN_SECONDS );
        error_log( 'LGL BTI: stored ' . count( $all_gifts ) . ' gifts for processing' );
    }

    // ── Load cached gifts ─────────────────────────────────────────────────────

    $all_gifts = get_transient( $transient_key );
    if ( ! $all_gifts ) {
        delete_transient( $running_key );
        wp_send_json_error( 'Session expired or not found — please start again.' );
    }

    $total     = count( $all_gifts );
    $start_idx = $chunk_index * $chunk_size;
    $chunk     = array_slice( $all_gifts, $start_idx, $chunk_size );

    if ( empty( $chunk ) ) {
        delete_transient( $transient_key );
        delete_transient( $running_key );
        wp_send_json_success( array(
            'total_found' => $total, 'processed' => 0, 'skipped' => 0,
            'results' => array(), 'errors' => array(), 'is_complete' => true,
        ) );
    }

    $out  = array( 'total_found' => $total, 'processed' => 0, 'skipped' => 0, 'results' => array(), 'errors' => array(), 'is_complete' => false );
    $plan = $dry_run ? ( get_transient( $plan_key ) ?: array() ) : array();

    // ── Process each gift in chunk ────────────────────────────────────────────

    foreach ( $chunk as $gift ) {
        $gift_id = $gift['id'];
        $amount  = floatval( $gift['received_amount'] );

        // Read BTI% from custom_fields
        $bti_value = null;
        foreach ( $gift['custom_fields'] ?? array() as $field ) {
            if ( ( $field['name'] ?? '' ) === $field_name ) {
                $bti_value = trim( $field['values'][0]['name'] ?? '' );
                break;
            }
        }

        if ( $bti_value === null || $bti_value === '' || intval( $bti_value ) <= 0 ) {
            $out['skipped']++;
            continue;
        }

        $bti_pct    = intval( $bti_value );
        $bti_amount = round( $amount * ( $bti_pct / 100 ), 2 );

        $meta = array(
            'constituent_id'    => $gift['constituent_id'],
            'deductible_amount' => floatval( $gift['deductible_amount'] ?? 0 ),
            'received_date'     => $gift['received_date'],
            'gift_type_id'      => $gift['gift_type_id']      ?? null,
            'gift_category_id'  => $gift['gift_category_id']  ?? null,
            'payment_type_name' => $gift['payment_type_name'] ?? null,
            'check_number'      => $gift['check_number']      ?? null,
            'campaign_id'       => $gift['campaign_id']       ?? null,
            'appeal_id'         => $gift['appeal_id']         ?? null,
        );

        $r = lgl_bti_process_one(
            $gift_id, $meta, $amount, $bti_pct, $bti_amount,
            'bti_only_' . $gift_id, $dry_run, $plan
        );

        $out['results'][] = array_merge( array(
            'gift_id'    => $gift_id,
            'amount'     => number_format( $amount, 2 ),
            'bti_pct'    => $bti_pct,
            'bti_amount' => number_format( $bti_amount, 2 ),
        ), $r );

        // Write audit trail to master gift on success (live runs only)
        if ( ! $dry_run && $r['status'] === 'success' && ! empty( $r['master_audit_line'] ) ) {
            lgl_bti_write_master_audit( $gift_id, $r['master_audit_line'], $account_url, $out );
        }

        if ( $r['status'] === 'error' ) {
            $out['errors'][] = 'Gift ' . $gift_id . ': ' . $r['message'];
            $out['skipped']++;
        } elseif ( $r['status'] === 'skipped' ) {
            $out['skipped']++;
        } else {
            $out['processed']++;
        }

        if ( ! $dry_run ) usleep( $delay_us );
    }

    // Persist growing plan after each dry-run chunk
    if ( $dry_run && ! empty( $plan ) ) {
        set_transient( $plan_key, $plan, 2 * HOUR_IN_SECONDS );
    }

    // ── Done? ─────────────────────────────────────────────────────────────────

    if ( ( $start_idx + $chunk_size ) >= $total ) {
        delete_transient( $transient_key );
        delete_transient( $running_key );
        $out['is_complete'] = true;
        if ( $dry_run && ! empty( $plan ) ) {
            $out['plan_session_id'] = $session_id;
        }
        error_log( 'LGL BTI complete — processed=' . $out['processed'] . ' skipped=' . $out['skipped'] . ( $dry_run ? ' plan_items=' . count( $plan ) : '' ) );
    }

    wp_send_json_success( $out );
}

// =============================================================
// SHARED HELPER: WRITE MASTER GIFT AUDIT NOTE
// =============================================================

/**
 * Fetches the master gift's current note and appends an audit line to it.
 * Errors are non-fatal — they're added to $out['errors'] but don't abort processing.
 *
 * @param int    $gift_id         LGL master gift ID
 * @param string $audit_line      Text to append
 * @param string $account_url     LGL account base URL
 * @param array  &$out            Output array (errors added here)
 */
function lgl_bti_write_master_audit( $gift_id, $audit_line, $account_url, &$out ) {
    $master_resp = lgl_bti_api_request( $account_url . '/api/v1/gifts/' . $gift_id );
    if ( $master_resp && ! isset( $master_resp['error'] ) ) {
        $current_note = $master_resp['note'] ?? '';
        $updated_note = append_bti_audit( $current_note, $audit_line );
        $note_resp    = lgl_bti_api_request( $account_url . '/api/v1/gifts/' . $gift_id, 'PATCH', array( 'note' => $updated_note ) );
        if ( ! $note_resp || isset( $note_resp['error'] ) ) {
            $out['errors'][] = 'Gift ' . $gift_id . ': master note write failed — ' . ( $note_resp['error'] ?? 'no response' );
        }
    } else {
        $out['errors'][] = 'Gift ' . $gift_id . ': could not fetch master gift to write audit note';
    }
}
