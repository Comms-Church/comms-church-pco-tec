<?php
/**
 * Plugin Name: Comms.Church — PCO Events → The Events Calendar
 * Plugin URI:  https://comms.church
 * Description: Syncs Planning Center Events (and optional Registrations signup links) into The Events Calendar. Automatic scheduled sync + manual trigger. API credentials stored securely server-side.
 * Version:     1.7.1
 * Author:      Comms.Church
 * Author URI:  https://comms.church
 * License:     GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: comms-church-pco-tec
 * Requires Plugins: the-events-calendar
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CCTEC_VERSION',     '1.7.1' );
define( 'CCTEC_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'CCTEC_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'CCTEC_PLUGIN_FILE', __FILE__ );

// The Comms.Church app at Planning Center. The ID isn't a secret. Both can be set in
// wp-config.php for testing; an empty ID hides "Connect to Planning Center".
if ( ! defined( 'CCTEC_OAUTH_CLIENT_ID' ) )    define( 'CCTEC_OAUTH_CLIENT_ID', '28de647b8922b3b0bc671c0935ffbe8c7e6c78a46bf2b686bfb30f4aadd91733' );
if ( ! defined( 'CCTEC_OAUTH_REDIRECT_URI' ) ) define( 'CCTEC_OAUTH_REDIRECT_URI', 'https://comms.church/pco-connect/' );

add_action( 'plugins_loaded', [ 'CCTEC', 'boot' ], 5 );

class CCTEC {

    public static function boot(): void {
        if ( ! class_exists( 'Tribe__Events__Main' ) ) {
            add_action( 'admin_notices', [ __CLASS__, 'notice_missing_tec' ] );
            return;
        }

        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-oauth.php';
        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-api.php';
        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-cache.php';
        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-images.php';
        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-sync.php';
        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-shortcodes.php';
        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-admin.php';
        require_once CCTEC_PLUGIN_DIR . 'includes/class-cctec-updater.php';

        new CCTEC_OAuth();
        new CCTEC_Admin();
        new CCTEC_Sync();
        new CCTEC_Shortcodes();

        add_action( 'init', [ __CLASS__, 'ensure_scheduled' ] );

        // Always on: WordPress also looks for updates, and installs automatic ones, in the background, outside WP Admin.
        new CCTEC_Updater( CCTEC_PLUGIN_FILE, CCTEC_VERSION );
    }

    // ── Activation / Deactivation ─────────────────────────────────────────────

    public static function activate(): void {
        // Register custom cron interval before scheduling.
        if ( ! wp_get_schedule( 'cctec_every_6_hours' ) ) {
            add_filter( 'cron_schedules', [ __CLASS__, 'add_cron_interval' ] );
        }

        self::ensure_scheduled();

        // Seed defaults — add_option() is a no-op if the key already exists,
        // so this is safe to call on upgrades as well as fresh installs.
        // New sites start on Calendar, where Planning Center says what's hidden. A site that has
        // synced before keeps what it was doing.
        $new      = ! get_option( 'cctec_last_sync' );
        $defaults = [
            'cctec_conflict_strategy'  => 'pco_wins',
            'cctec_sync_lookback_days' => 0,
            'cctec_sync_source'        => $new ? 'calendar_all' : 'registrations_only',
            'cctec_pull_registrations' => '0',
            'cctec_delete_removed'     => '1',
            'cctec_cache_ttl'          => 300,
            'cctec_brand_color'        => '#1a4a8a',
            'cctec_sideload_images'    => '1',
            'cctec_register_label'     => 'Register Now',
            'cctec_sync_frequency'     => 'hourly',
        ];
        foreach ( $defaults as $key => $value ) {
            add_option( $key, $value );
        }
    }

    /**
     * Put the scheduled sync back if it has gone missing. Runs on every load, not
     * just activation: a site that loses its cron entry while the plugin is active
     * would otherwise never sync again.
     */
    public static function ensure_scheduled(): void {
        if ( wp_next_scheduled( 'cctec_scheduled_sync' ) ) return;

        $freq = get_option( 'cctec_sync_frequency', 'hourly' );
        if ( ! isset( wp_get_schedules()[ $freq ] ) ) $freq = 'hourly';
        wp_schedule_event( time(), $freq, 'cctec_scheduled_sync' );
    }

    public static function deactivate(): void {
        $ts = wp_next_scheduled( 'cctec_scheduled_sync' );
        if ( $ts ) wp_unschedule_event( $ts, 'cctec_scheduled_sync' );
    }

    public static function add_cron_interval( array $schedules ): array {
        $schedules['cctec_every_6_hours'] = [
            'interval' => 6 * HOUR_IN_SECONDS,
            'display'  => __( 'Every 6 hours', 'comms-church-pco-tec' ),
        ];
        return $schedules;
    }

    public static function notice_missing_tec(): void {
        echo '<div class="notice notice-error"><p>'
            . esc_html__( 'Comms.Church PCO → Events Calendar requires The Events Calendar plugin to be installed and active.', 'comms-church-pco-tec' )
            . '</p></div>';
    }
}

// Register the custom cron interval on every load (not just activation).
add_filter( 'cron_schedules', [ 'CCTEC', 'add_cron_interval' ] );

register_activation_hook(   __FILE__, [ 'CCTEC', 'activate' ] );
register_deactivation_hook( __FILE__, [ 'CCTEC', 'deactivate' ] );
