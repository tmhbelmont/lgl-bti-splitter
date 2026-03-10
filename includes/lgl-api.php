<?php
/**
 * LGL API Wrapper + BTI Gift Processing Logic
 *
 * Contains:
 *   lgl_bti_api_request()      — WP HTTP wrapper for all LGL calls
 *   lgl_bti_get_gift_type_id() — Resolves "Gift" type ID (cached 7 days)
 *   lgl_bti_process_one()      — Create/update/skip one BTI split gift
 *   append_bti_audit()         — Appends audit line to a gift note
 *   lgl_bti_timestamp()        — Formatted timestamp for audit trails
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// =============================================================
// API WRAPPER
// =============================================================

/**
 * WP HTTP wrapper for LGL REST calls.
 *
 * Returns decoded JSON array on success, null on 204/empty body,
 * or ['error' => ..., 'status_code' => ..., 'body' => ...] on failure.
 *
 * @param  string      $url
 * @param  string      $method   GET|POST|PUT|PATCH|DELETE
 * @param  array|null  $data     Body data for POST/PATCH/PUT
 * @return array|null
 */
function lgl_bti_api_request( $url, $method = 'GET', $data = null ) {
    $settings = LGL_BTI_Settings::get_instance();

    $args = array(
        'method'  => $method,
        'headers' => array(
            'Authorization' => $settings->get_auth_header(),
            'Content-Type'  => 'application/json',
        ),
        'timeout' => 30,
    );

    if ( $data && in_array( $method, array( 'POST', 'PUT', 'PATCH' ) ) ) {
        $args['body'] = json_encode( $data );
    }

    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log( 'LGL BTI API ' . $method . ' ' . $url . ( $data ? ' ' . json_encode( $data ) : '' ) );
    }

    // Retry up to 3 times on 429 with exponential backoff
    $max_retries = 3;
    $attempt     = 0;

    do {
        $response = wp_remote_request( $url, $args );

        if ( is_wp_error( $response ) ) {
            error_log( 'LGL BTI WP_Error: ' . $response->get_error_message() );
            return array( 'error' => $response->get_error_message(), 'status_code' => 0 );
        }

        $status = wp_remote_retrieve_response_code( $response );
        $body   = wp_remote_retrieve_body( $response );

        if ( $status === 429 ) {
            $attempt++;
            $wait = 2 ** $attempt; // 2s, 4s, 8s
            error_log( 'LGL BTI API 429 rate limit — waiting ' . $wait . 's before retry ' . $attempt . '/' . $max_retries );
            sleep( $wait );
        }

    } while ( $status === 429 && $attempt < $max_retries );

    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log( 'LGL BTI API response ' . $status );
    }

    if ( $status >= 400 ) {
        error_log( 'LGL BTI API error ' . $status . ': ' . $body );
        return array( 'error' => 'HTTP ' . $status, 'status_code' => $status, 'body' => $body );
    }

    if ( $status === 204 || $body === '' ) return null;

    return json_decode( $body, true );
}

// =============================================================
// GIFT TYPE LOOKUP
// =============================================================

/**
 * Returns the LGL gift_type_id for the "Gift" type. Cached 7 days.
 *
 * @return int|null
 */
function lgl_bti_get_gift_type_id() {
    $cached = get_transient( 'lgl_bti_gift_type_id' );
    if ( $cached !== false ) return intval( $cached );

    $settings = LGL_BTI_Settings::get_instance();
    $resp     = lgl_bti_api_request( $settings->get_account_url() . '/api/v1/gift_types' );

    if ( ! $resp || isset( $resp['error'] ) ) {
        error_log( 'LGL BTI: Could not fetch gift types' );
        return null;
    }

    foreach ( $resp['items'] ?? array() as $type ) {
        if ( strtolower( $type['name'] ?? '' ) === 'gift' ) {
            $id = intval( $type['id'] );
            set_transient( 'lgl_bti_gift_type_id', $id, 7 * DAY_IN_SECONDS );
            return $id;
        }
    }

    error_log( 'LGL BTI: "Gift" type not found in API response' );
    return null;
}

// =============================================================
// CORE: PROCESS ONE GIFT
// =============================================================

/**
 * Create, update, or skip the BTI split gift for one master gift.
 *
 * Logic:
 *   - No existing BTI gift → create
 *   - Existing gift, BTI% unchanged → skip
 *   - Existing gift, BTI% changed → update amount + BTI field
 *
 * Idempotency key: external_id = "bti_only_{$master_gift_id}"
 *
 * @param  int    $master_gift_id  LGL ID of the master (CAF Unrestricted) gift
 * @param  array  $meta           Shared gift metadata (constituent_id, dates, etc.)
 * @param  float  $master_amount  Total gift amount
 * @param  int    $bti_pct        BTI allocation percentage (1-100)
 * @param  float  $bti_amount     Computed split amount (master_amount × bti_pct / 100)
 * @param  string $external_id    Idempotency key for the BTI gift
 * @param  bool   $dry_run        If true, no writes — records intent in $plan
 * @param  array  &$plan          Accumulated dry-run plan (passed by reference)
 * @param  string $master_note    Current note on the master gift (unused directly — audit written by caller)
 *
 * @return array {
 *   string $status           'success' | 'skipped' | 'dry_run' | 'error'
 *   string $action           Human description of what happened
 *   string $message          Detail line shown in the UI
 *   string|null $master_audit_line  Audit text caller should append to master gift note
 * }
 */
function lgl_bti_process_one( $master_gift_id, $meta, $master_amount, $bti_pct, $bti_amount, $external_id, $dry_run, &$plan = array(), $master_note = '' ) {

    $settings    = LGL_BTI_Settings::get_instance();
    $account_url = $settings->get_account_url();
    $field_name  = $settings->get_bti_field_name();

    // ── Look up existing BTI gift by external_id ──────────────────────────────

    $search   = lgl_bti_api_request(
        $account_url . '/api/v1/gifts/search?q[]=' . urlencode( 'external_gift_ids=' . $external_id )
    );
    $existing = ( $search['items'] ?? array() )[0] ?? null;

    // ── Existing gift found ───────────────────────────────────────────────────

    if ( $existing ) {
        // Read stored BTI% from the existing BTI gift's custom fields
        $stored_pct = null;
        foreach ( $existing['custom_fields'] ?? array() as $field ) {
            if ( ( $field['name'] ?? '' ) === $field_name ) {
                $stored_pct = intval( $field['values'][0]['name'] ?? 0 );
                break;
            }
        }

        // No change — skip
        if ( $stored_pct === $bti_pct ) {
            return array(
                'status'            => 'skipped',
                'action'            => 'no change',
                'message'           => 'Already correct at ' . $bti_pct . '%',
                'master_audit_line' => null,
            );
        }

        // BTI% changed — need to update
        $ts           = lgl_bti_timestamp();
        $bti_audit    = "\n[{$ts}] BTI RE-SPLIT ({$stored_pct}% → {$bti_pct}%): \${$bti_amount} split from master gift {$master_gift_id}";
        $master_audit = "\n[{$ts}] BTI RE-SPLIT ({$stored_pct}% → {$bti_pct}%): BTI gift {$existing['id']} updated to \${$bti_amount}";

        if ( $dry_run ) {
            $plan[] = array(
                'action'           => 'update',
                'gift_id'          => $master_gift_id,
                'master_amount'    => $master_amount,
                'existing_gift_id' => $existing['id'],
                'external_id'      => $external_id,
                'meta'             => $meta,
                'bti_pct'          => $bti_pct,
                'bti_amount'       => $bti_amount,
                'stored_pct'       => $stored_pct,
            );
            return array(
                'status'            => 'dry_run',
                'action'            => 'would update',
                'message'           => $stored_pct . '% → ' . $bti_pct . '%, $' . number_format( floatval( $existing['received_amount'] ), 2 ) . ' → $' . number_format( $bti_amount, 2 ),
                'master_audit_line' => null,
            );
        }

        // Fetch full BTI gift to get its current note
        $existing_bti_note = '';
        $existing_full     = lgl_bti_api_request( $account_url . '/api/v1/gifts/' . $existing['id'] );
        if ( $existing_full && ! isset( $existing_full['error'] ) ) {
            $existing_bti_note = $existing_full['note'] ?? '';
        }

        $payload = array(
            'received_amount'   => number_format( $bti_amount, 2, '.', '' ),
            'deductible_amount' => number_format( round( $meta['deductible_amount'] * ( $bti_pct / 100 ), 2 ), 2, '.', '' ),
            'note'              => append_bti_audit( $existing_bti_note, $bti_audit ),
            'custom_fields'     => array( array(
                'name'                  => $field_name,
                'remove_previous_values' => true,
                'values'                => array( array( 'name' => (string) $bti_pct ) ),
            ) ),
        );

        $resp = lgl_bti_api_request( $account_url . '/api/v1/gifts/' . $existing['id'], 'PATCH', $payload );

        if ( ! $resp || isset( $resp['error'] ) ) {
            error_log( 'LGL BTI: update failed for BTI gift ' . $existing['id'] . ': ' . print_r( $resp, true ) );
            return array(
                'status'            => 'error',
                'action'            => 'update failed',
                'message'           => $resp['error'] ?? 'no response',
                'master_audit_line' => null,
            );
        }

        error_log( 'LGL BTI: updated BTI gift ' . $existing['id'] . ' ' . $stored_pct . '% → ' . $bti_pct . '%' );
        return array(
            'status'            => 'success',
            'action'            => 'updated',
            'message'           => $stored_pct . '% → ' . $bti_pct . '% | BTI gift ID: ' . $existing['id'],
            'master_audit_line' => $master_audit,
        );
    }

    // ── No existing gift — create ─────────────────────────────────────────────

    $ts           = lgl_bti_timestamp();
    $bti_note     = append_bti_audit( '', "\n[{$ts}] BTI SPLIT: \${$bti_amount} ({$bti_pct}%) split from master gift {$master_gift_id} (\${$master_amount})" );
    $master_audit = "\n[{$ts}] BTI SPLIT: BTI gift created for \${$bti_amount} ({$bti_pct}% of \${$master_amount})";

    if ( $dry_run ) {
        $plan[] = array(
            'action'        => 'create',
            'gift_id'       => $master_gift_id,
            'master_amount' => $master_amount,
            'external_id'   => $external_id,
            'meta'          => $meta,
            'bti_pct'       => $bti_pct,
            'bti_amount'    => $bti_amount,
            'stored_pct'    => null,
        );
        return array(
            'status'            => 'dry_run',
            'action'            => 'would create',
            'message'           => 'New BTI gift $' . number_format( $bti_amount, 2 ) . ' at ' . $bti_pct . '%',
            'master_audit_line' => null,
        );
    }

    $payload = array_filter( array(
        'received_amount'   => number_format( $bti_amount, 2, '.', '' ),
        'deductible_amount' => number_format( $meta['deductible_amount'] > 0 ? round( $meta['deductible_amount'] * ( $bti_pct / 100 ), 2 ) : 0, 2, '.', '' ),
        'received_date'     => $meta['received_date'],
        'fund_id'           => $settings->get_bti_fund_id(),
        'gift_type_id'      => $meta['gift_type_id'],
        'gift_category_id'  => $meta['gift_category_id'],
        'payment_type_name' => $meta['payment_type_name'],
        'check_number'      => $meta['check_number'],
        'campaign_id'       => $meta['campaign_id'],
        'appeal_id'         => $meta['appeal_id'],
        'external_id'       => $external_id,
        'note'              => $bti_note,
    ), fn( $v ) => ! is_null( $v ) );

    $payload['custom_fields'] = array( array(
        'name'                   => $field_name,
        'remove_previous_values' => true,
        'values'                 => array( array( 'name' => (string) $bti_pct ) ),
    ) );

    $create_url = $account_url . '/api/v1/constituents/' . $meta['constituent_id'] . '/gifts';
    $resp       = lgl_bti_api_request( $create_url, 'POST', $payload );

    if ( ! $resp || isset( $resp['error'] ) ) {
        // 422 = duplicate external_id — orphan cleanup then retry once
        $is_dupe = ( ( $resp['status_code'] ?? 0 ) == 422 )
                || ( strpos( $resp['body'] ?? '', 'already exists' ) !== false );

        if ( $is_dupe ) {
            error_log( 'LGL BTI: duplicate external_id ' . $external_id . ' — attempting orphan cleanup' );
            $orphan_resp = lgl_bti_api_request(
                $account_url . '/api/v1/gifts/search?q[]=' . urlencode( 'external_gift_ids=' . $external_id )
            );
            $orphan = ( $orphan_resp['items'] ?? array() )[0] ?? null;
            if ( $orphan ) {
                $del    = lgl_bti_api_request( $account_url . '/api/v1/gifts/' . $orphan['id'], 'DELETE' );
                $del_ok = $del === null || ( is_array( $del ) && ! isset( $del['error'] ) );
                if ( $del_ok ) {
                    $resp = lgl_bti_api_request( $create_url, 'POST', $payload );
                    if ( $resp && ! isset( $resp['error'] ) ) {
                        error_log( 'LGL BTI: created BTI gift ' . $resp['id'] . ' after orphan cleanup' );
                        return array(
                            'status'            => 'success',
                            'action'            => 'created (after cleanup)',
                            'message'           => 'BTI gift ID: ' . $resp['id'],
                            'master_audit_line' => $master_audit,
                        );
                    }
                }
            }
        }

        error_log( 'LGL BTI: create failed for master ' . $master_gift_id . ': ' . print_r( $resp, true ) );
        return array(
            'status'            => 'error',
            'action'            => 'create failed',
            'message'           => $resp['error'] ?? 'no response',
            'master_audit_line' => null,
        );
    }

    error_log( 'LGL BTI: created BTI gift ' . $resp['id'] . ' for master ' . $master_gift_id . ' $' . $bti_amount . ' at ' . $bti_pct . '%' );
    return array(
        'status'            => 'success',
        'action'            => 'created',
        'message'           => 'BTI gift ID: ' . $resp['id'],
        'master_audit_line' => $master_audit,
    );
}

// =============================================================
// HELPERS
// =============================================================

/**
 * Appends an audit line to a gift note, creating the BTI audit
 * section header if it doesn't yet exist.
 *
 * @param  string $existing_note  Current note text (may be empty)
 * @param  string $audit_line     Line to append
 * @return string
 */
function append_bti_audit( $existing_note, $audit_line ) {
    $separator     = "\n--- BTI Split Audit Trail ---";
    $existing_note = trim( $existing_note ?? '' );

    if ( empty( $existing_note ) ) {
        return trim( $separator . $audit_line );
    }
    if ( strpos( $existing_note, '--- BTI Split Audit Trail ---' ) !== false ) {
        return trim( $existing_note . $audit_line );
    }
    return trim( $existing_note . $separator . $audit_line );
}

/**
 * Returns a formatted timestamp for audit trail entries.
 *
 * @return string  e.g. "2025-08-14 09:32"
 */
function lgl_bti_timestamp() {
    return date( 'Y-m-d H:i' );
}
