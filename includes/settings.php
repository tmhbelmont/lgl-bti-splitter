<?php
/**
 * LGL BTI Settings Helper
 *
 * Singleton providing typed access to all plugin settings.
 * All other files use this class rather than reading options directly.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class LGL_BTI_Settings {

    private static $instance = null;
    private $options = array();

    public static function get_instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->options = get_option( LGL_BTI_OPTION_NAME, array() );
    }

    public function reload() {
        $this->options = get_option( LGL_BTI_OPTION_NAME, array() );
    }

    private function get( $key, $default = '' ) {
        return isset( $this->options[ $key ] ) ? $this->options[ $key ] : $default;
    }

    // =========================================================
    // API
    // =========================================================

    public function get_api_key() {
        return trim( $this->get( 'lgl_api_key' ) );
    }

    public function get_auth_header() {
        return 'Basic ' . base64_encode( $this->get_api_key() . ':' );
    }

    public function get_account_url() {
        return rtrim( trim( $this->get( 'lgl_account_url', 'https://carlmontcaf.littlegreenlight.com' ) ), '/' );
    }

    public function is_configured() {
        return ! empty( $this->get_api_key() );
    }

    // =========================================================
    // FUND / FIELD CONFIG
    // =========================================================

    public function get_master_fund_id() {
        return intval( $this->get( 'master_fund_id', 2436 ) );
    }

    public function get_bti_fund_id() {
        return intval( $this->get( 'bti_fund_id', 2552 ) );
    }

    public function get_bti_field_name() {
        return trim( $this->get( 'bti_field_name', 'BTI' ) );
    }

    public function get_split_start_date() {
        $date = trim( $this->get( 'split_start_date', '2024-07-01' ) );
        return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '2024-07-01';
    }

    // =========================================================
    // PROCESSING CONFIG
    // =========================================================

    /**
     * Delay between API writes in microseconds.
     * Stored as milliseconds in settings for readability.
     */
    public function get_gift_delay_microseconds() {
        $ms = intval( $this->get( 'gift_delay_ms', 500 ) );
        return $ms * 1000;
    }

    public function get_chunk_size() {
        return max( 1, intval( $this->get( 'chunk_size', 25 ) ) );
    }

    public function get_max_api_requests() {
        return 200;
    }
}
