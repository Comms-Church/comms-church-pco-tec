<?php
// Loaded by the plugin and by uninstall.php.
if ( ! defined( 'ABSPATH' ) ) exit;

// The Comms.Church app at Planning Center. The ID isn't a secret. Both can be set in
// wp-config.php for testing; an empty ID hides "Connect to Planning Center".
if ( ! defined( 'CCTEC_OAUTH_CLIENT_ID' ) )    define( 'CCTEC_OAUTH_CLIENT_ID', '28de647b8922b3b0bc671c0935ffbe8c7e6c78a46bf2b686bfb30f4aadd91733' );
if ( ! defined( 'CCTEC_OAUTH_REDIRECT_URI' ) ) define( 'CCTEC_OAUTH_REDIRECT_URI', 'https://comms.church/pco-connect/' );
