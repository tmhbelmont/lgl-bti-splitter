<?php
/**
 * Plugin Name: LGL BTI Gift Splitter
 * Plugin URI:  https://carlmontacademicfoundation.org
 * Description: For each CAF Unrestricted gift with a BTI allocation percentage, creates or updates a corresponding split gift in the CAF BTI Split Fund. Idempotent — safe to run repeatedly.
 * Version:     1.0.1
 * Author:      Carlmont Academic Foundation
 * License:     GPL-2.0+
 * Text Domain: lgl-bti-splitter
 *
 * ARCHITECTURE:
 *   Reads gifts from LGL CAF Unrestricted fund that carry a BTI% custom field.
 *   For each such gift, creates/updates a mirrored gift in the BTI Split Fund
 *   for (amount × BTI%). Idempotency via LGL external_id = "bti_only_{gift_id}".
 *
 * FILE STRUCTURE:
 *   lgl-bti-splitter.php      - Bootstrap: constants, requires, hooks
 *   includes/settings.php     - Settings class (singleton)
 *   includes/admin.php        - Admin menu, settings page, main splitter UI
 *   includes/ajax-handlers.php - AJAX: chunk processing, session management
 *   includes/lgl-api.php      - LGL API wrapper and gift processing logic
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// =============================================================
// CONSTANTS
// =============================================================

define( 'LGL_BTI_VERSION',    '1.0.0' );
define( 'LGL_BTI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LGL_BTI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LGL_BTI_OPTION_NAME', 'lgl_bti_settings' );

// =============================================================
// LOAD FILES
// =============================================================

require_once LGL_BTI_PLUGIN_DIR . 'includes/settings.php';
require_once LGL_BTI_PLUGIN_DIR . 'includes/lgl-api.php';
require_once LGL_BTI_PLUGIN_DIR . 'includes/ajax-handlers.php';

if ( is_admin() ) {
    require_once LGL_BTI_PLUGIN_DIR . 'includes/admin.php';
}

// =============================================================
// ACTIVATION
// =============================================================

register_activation_hook( __FILE__, 'lgl_bti_activate' );
function lgl_bti_activate() {
    if ( ! get_option( LGL_BTI_OPTION_NAME ) ) {
        update_option( LGL_BTI_OPTION_NAME, array(
            'lgl_api_key'            => '',
            'lgl_account_url'        => 'https://carlmontcaf.littlegreenlight.com',
            'master_fund_id'         => '2436',
            'bti_fund_id'            => '2552',
            'bti_field_name'         => 'BTI',
            'split_start_date'       => '2024-07-01',
            'gift_delay_ms'          => '500',
            'chunk_size'             => '25',
        ) );
    }
}
