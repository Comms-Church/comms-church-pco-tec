<?php
/**
 * Deleting the plugin removes its connection to Planning Center. Synced events stay.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) exit;

delete_option( 'cctec_oauth' );
