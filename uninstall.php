<?php
/**
 * Deleting the plugin cancels its access to Planning Center and removes its keys and
 * everything it saved from there. Synced events and the sync settings stay, so
 * reinstalling carries on where it left off.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

require_once __DIR__ . '/includes/oauth-app.php';
require_once __DIR__ . '/includes/class-cctec-oauth.php';
CCTEC_OAuth::remove();

delete_option( 'cctec_app_id' );
delete_option( 'cctec_secret' );
delete_option( 'cctec_empty_reply' );
delete_option( 'cctec_last_signups' );

global $wpdb;
$wpdb->query(
    "DELETE FROM {$wpdb->options}
     WHERE option_name LIKE '\_transient\_cctec%'
        OR option_name LIKE '\_transient\_timeout\_cctec%'"
);
