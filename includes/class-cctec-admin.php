<?php
/**
 * CCTEC_Admin
 *
 * Registers the Settings → PCO Events Sync admin page with five sections:
 *   1. API Credentials
 *   2. Sync Settings (frequency, conflict strategy, delete stale)
 *   3. Registrations (optional signup link pull)
 *   4. Cache
 *   5. Sync Log + manual trigger
 *
 * Also hooks into the TEC event edit screen to show a read-only meta box
 * with the PCO source data, and a "manually edited" checkbox for manual_wins
 * conflict resolution.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CCTEC_Admin {

    const PAGE_SLUG    = 'cctec-settings';
    const OPTION_GROUP = 'cctec_settings_group';
    /** Its own form: WordPress blanks every setting in a group that the form leaves out. */
    const SIGNUPS_GROUP = 'cctec_signups_group';

    public function __construct() {
        add_action( 'admin_menu',    [ $this, 'add_menu' ] );
        add_action( 'admin_init',    [ $this, 'register_settings' ] );
        add_action( 'admin_init',    [ $this, 'handle_actions' ] );
        add_action( 'admin_notices', [ $this, 'show_notices' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );

        // TEC event meta box
        add_action( 'add_meta_boxes_tribe_events', [ $this, 'add_event_box' ] );
        add_action( 'admin_post_cctec_repull',     [ $this, 'handle_repull' ] );
    }

    // ── Menu ──────────────────────────────────────────────────────────────────

    public function add_menu(): void {
        add_options_page(
            __( 'PCO Events Sync', 'comms-church-pco-tec' ),
            __( 'PCO Events Sync', 'comms-church-pco-tec' ),
            'manage_options',
            self::PAGE_SLUG,
            [ $this, 'render_page' ]
        );
    }

    // ── Settings registration ─────────────────────────────────────────────────

    /**
     * The saved secret is never printed into the page, so a blank field means "no change",
     * unless the Application ID was cleared too.
     */
    public function sanitize_secret( $v ): string {
        $v = sanitize_text_field( (string) $v );
        if ( '' !== $v ) return $v;
        $cleared = isset( $_POST['cctec_app_id'] ) && '' === trim( (string) $_POST['cctec_app_id'] );
        return $cleared ? '' : (string) get_option( 'cctec_secret', '' );
    }

    public function register_settings(): void {
        register_setting( self::SIGNUPS_GROUP, 'cctec_public_signups',    [ 'sanitize_callback' => [ 'CCTEC_Sync', 'clean_ids' ] ] );
        register_setting( self::SIGNUPS_GROUP, 'cctec_public_categories', [ 'sanitize_callback' => [ 'CCTEC_Sync', 'clean_ids' ] ] );
        // Saving the list, changed or not, is the review the upgrade notice asks for.
        register_setting( self::SIGNUPS_GROUP, 'cctec_review_signups',    [ 'sanitize_callback' => 'absint' ] );

        // ── API credentials ──────────────────────────────────────────────
        register_setting( self::OPTION_GROUP, 'cctec_app_id',  [ 'sanitize_callback' => 'sanitize_text_field' ] );
        register_setting( self::OPTION_GROUP, 'cctec_secret',  [ 'sanitize_callback' => [ $this, 'sanitize_secret' ] ] );

        // ── Sync settings ────────────────────────────────────────────────
        register_setting( self::OPTION_GROUP, 'cctec_sync_frequency',   [ 'sanitize_callback' => [ $this, 'sanitize_frequency' ] ] );
        register_setting( self::OPTION_GROUP, 'cctec_conflict_strategy',[ 'sanitize_callback' => [ $this, 'sanitize_strategy' ] ] );
        register_setting( self::OPTION_GROUP, 'cctec_delete_removed',   [ 'sanitize_callback' => 'sanitize_text_field' ] );
        register_setting( self::OPTION_GROUP, 'cctec_include_hidden',   [ 'sanitize_callback' => fn( $v ) => '1' === $v ? '1' : '0' ] );

        // ── Sync source ──────────────────────────────────────────────────
        register_setting( self::OPTION_GROUP, 'cctec_sync_source', [ 'sanitize_callback' => [ $this, 'sanitize_sync_source' ] ] );

        // ── Registrations ────────────────────────────────────────────────
        register_setting( self::OPTION_GROUP, 'cctec_pull_registrations', [ 'sanitize_callback' => 'sanitize_text_field' ] );

        // ── Cache ────────────────────────────────────────────────────────
        register_setting( self::OPTION_GROUP, 'cctec_cache_ttl', [
            'sanitize_callback' => function( $v ) { return max( 60, intval( $v ) ); },
        ] );

        // ── Display / branding ───────────────────────────────────────────
        register_setting( self::OPTION_GROUP, 'cctec_brand_color', [
            'sanitize_callback' => 'sanitize_hex_color',
        ] );
        register_setting( self::OPTION_GROUP, 'cctec_sideload_images', [
            'sanitize_callback' => 'sanitize_text_field',
        ] );
        register_setting( self::OPTION_GROUP, 'cctec_register_label', [
            'sanitize_callback' => 'sanitize_text_field',
        ] );
    }

    public function sanitize_sync_source( $v ): string {
        return in_array( $v, [ 'registrations_only', 'calendar_all', 'both' ], true ) ? $v : 'registrations_only';
    }

    public function sanitize_frequency( $v ): string {
        return in_array( $v, [ 'hourly', 'twicedaily', 'daily', 'cctec_every_6_hours' ], true ) ? $v : 'hourly';
    }

    public function sanitize_strategy( $v ): string {
        return in_array( $v, [ 'pco_wins', 'manual_wins' ], true ) ? $v : 'pco_wins';
    }

    // ── Action handler (manual sync / clear cache / clear log) ────────────────

    public function handle_actions(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        if ( empty( $_POST['cctec_action'] ) ) return;
        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( $_POST['_wpnonce'], 'cctec_action' ) ) return;

        $action = sanitize_text_field( $_POST['cctec_action'] );

        if ( $action === 'sync_now' ) {
            $sync  = new CCTEC_Sync();
            $stats = $sync->run( isset( $_POST['cctec_force'] ) );
            $msg   = ! empty( $stats['busy'] ) ? __( 'Another sync is still running. Give it a few minutes, then check the log below.', 'comms-church-pco-tec' ) : sprintf(
                __( 'Sync complete — %d created, %d updated, %d deleted, %d errors.', 'comms-church-pco-tec' ),
                $stats['created'], $stats['updated'], $stats['deleted'], $stats['errors']
            );
            set_transient( 'cctec_admin_notice', [ 'type' => $stats['errors'] || ! empty( $stats['busy'] ) ? 'warning' : 'success', 'msg' => $msg ], 60 );
        }

        if ( $action === 'clear_cache' ) {
            CCTEC_Cache::flush_all();
            set_transient( 'cctec_admin_notice', [ 'type' => 'success', 'msg' => __( 'Cache cleared.', 'comms-church-pco-tec' ) ], 60 );
        }

        if ( $action === 'clear_log' ) {
            CCTEC_Sync::clear_log();
            set_transient( 'cctec_admin_notice', [ 'type' => 'success', 'msg' => __( 'Sync log cleared.', 'comms-church-pco-tec' ) ], 60 );
        }

        wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) );
        exit;
    }

    // ── Admin notices ─────────────────────────────────────────────────────────

    public function show_notices(): void {
        if ( current_user_can( 'manage_options' ) && get_option( 'cctec_sync_source', 'registrations_only' ) === 'registrations_only' ) {
            CCTEC_Sync::public_signups();
            if ( get_option( 'cctec_review_signups' ) ) {
                echo '<div class="notice notice-warning cctec-review-signups"><p><strong>' . esc_html__( 'Check which Planning Center signups are public.', 'comms-church-pco-tec' ) . '</strong> '
                    . esc_html__( 'Planning Center doesn\'t tell this plugin which signups you hid from Church Center, so some may be on your calendar. The ones already on your site are still there. New ones now wait until you choose them.', 'comms-church-pco-tec' )
                    . ' <a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE_SLUG . '#cctec-public-signups' ) ) . '">' . esc_html__( 'Review the list', 'comms-church-pco-tec' ) . '</a></p></div>';
            }
        }

        $kept = (int) get_option( 'cctec_empty_reply' );
        if ( $kept && current_user_can( 'manage_options' ) ) {
            echo '<div class="notice notice-warning cctec-empty-reply"><p><strong>' . esc_html__( 'Planning Center sent back no events.', 'comms-church-pco-tec' ) . '</strong> '
                . esc_html( sprintf(
                    /* translators: %d: number of events */
                    __( 'In case that\'s a mistake, the %d upcoming events on your site were left alone. Check that whoever connected this site can still see your events in Planning Center. If you really did clear them all, move the ones here to the Trash yourself.', 'comms-church-pco-tec' ), $kept
                ) )
                . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=tribe_events' ) ) . '">' . esc_html__( 'See the events', 'comms-church-pco-tec' ) . '</a></p></div>';
        }

        $notice = get_transient( 'cctec_admin_notice' );
        if ( ! $notice ) return;
        delete_transient( 'cctec_admin_notice' );
        $class = $notice['type'] === 'success' ? 'notice-success' : 'notice-warning';
        echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . '</p>';
        if ( ! empty( $notice['button'] ) ) {
            echo '<p><a class="button" href="' . esc_url( $notice['button']['url'] ) . '">' . esc_html( $notice['button']['label'] ) . '</a></p>';
        }
        echo '</div>';
    }

    // ── Assets ────────────────────────────────────────────────────────────────

    public function enqueue_assets( string $hook ): void {
        if ( strpos( $hook, self::PAGE_SLUG ) === false ) return;
        wp_enqueue_style( 'cctec-admin', CCTEC_PLUGIN_URL . 'assets/admin.css', [], CCTEC_VERSION );
        wp_enqueue_script( 'cctec-admin', CCTEC_PLUGIN_URL . 'assets/admin.js', [ 'jquery' ], CCTEC_VERSION, true );
    }

    // ── Public signups ────────────────────────────────────────────────────────

    private function render_public_signups( CCTEC_API $api ): void {
        if ( ! $api->is_configured() || get_option( 'cctec_sync_source', 'registrations_only' ) !== 'registrations_only' ) return;

        $signups    = CCTEC_Cache::remember( 'all_registration_instances', fn() => $api->get_all_registration_instances(), 60 );
        $public     = CCTEC_Sync::public_signups();
        $categories = [];
        ?>
        <div class="cctec-card" id="cctec-public-signups">
            <h2><?php esc_html_e( 'Public Signups', 'comms-church-pco-tec' ); ?></h2>
            <p><?php esc_html_e( 'Choose which signups appear on your website. Planning Center doesn\'t tell this plugin which ones you hid from Church Center, so leave those unticked. New signups stay off your site until you tick them or put them in a ticked category.', 'comms-church-pco-tec' ); ?></p>
            <?php if ( is_wp_error( $signups ) ) : ?>
                <p><?php echo esc_html( sprintf(
                    /* translators: %s: error message */
                    __( 'The list couldn\'t be loaded from Planning Center: %s Your choices are unchanged.', 'comms-church-pco-tec' ), $signups->get_error_message()
                ) ); ?></p>
            <?php elseif ( ! $signups ) : ?>
                <p><?php esc_html_e( 'Planning Center has no active signups yet.', 'comms-church-pco-tec' ); ?></p>
            <?php else : ?>
            <form method="post" action="options.php">
                <?php settings_fields( self::SIGNUPS_GROUP ); ?>
                <input type="hidden" name="cctec_review_signups" value="0">
                <fieldset>
                    <legend><strong><?php esc_html_e( 'Signups', 'comms-church-pco-tec' ); ?></strong></legend>
                    <?php foreach ( $signups as $signup ) :
                        $categories += $signup['_categories'] ?? [];
                        $id    = (string) $signup['id'];
                        $start = $signup['_next_time']['attributes']['starts_at'] ?? '';
                        ?>
                        <label style="display:block;margin:4px 0">
                            <input type="checkbox" name="cctec_public_signups[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $public['ids'], true ) ); ?>>
                            <?php echo esc_html( $signup['attributes']['name'] ?? $id ); ?>
                            <span class="description"><?php echo esc_html( implode( ' · ', array_filter( [
                                $start ? wp_date( get_option( 'date_format' ), strtotime( $start ) ) : '',
                                implode( ', ', array_filter( $signup['_categories'] ?? [] ) ),
                            ] ) ) ); ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <?php // A ticked category with no active signups right now stays ticked.
                foreach ( array_diff( $public['categories'], array_map( 'strval', array_keys( $categories ) ) ) as $id ) : ?>
                    <input type="hidden" name="cctec_public_categories[]" value="<?php echo esc_attr( $id ); ?>">
                <?php endforeach; ?>
                <?php if ( $categories ) : ?>
                <fieldset style="margin-top:12px">
                    <legend><strong><?php esc_html_e( 'Always publish these categories', 'comms-church-pco-tec' ); ?></strong></legend>
                    <?php foreach ( $categories as $id => $name ) : ?>
                        <label style="display:block;margin:4px 0">
                            <input type="checkbox" name="cctec_public_categories[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( (string) $id, $public['categories'], true ) ); ?>>
                            <?php echo esc_html( $name ?: $id ); ?>
                        </label>
                    <?php endforeach; ?>
                    <p class="description"><?php esc_html_e( 'Every signup in a ticked category goes on your site, even one you hid from Church Center.', 'comms-church-pco-tec' ); ?></p>
                </fieldset>
                <?php endif; ?>
                <?php submit_button( __( 'Save Public Signups', 'comms-church-pco-tec' ), 'primary', 'cctec_save_signups' ); ?>
                <p class="description"><?php esc_html_e( 'Changes reach your calendar at the next sync, or press Sync Now below. Events you untick go to the Trash.', 'comms-church-pco-tec' ); ?></p>
            </form>
            <?php endif; ?>
        </div>
        <?php
    }

    // ── Settings page render ──────────────────────────────────────────────────

    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $api          = new CCTEC_API();
        $oauth        = CCTEC_OAuth::status();
        $can_connect  = CCTEC_OAuth::client_id() !== '';
        // Pasted tokens: the only way in until Connect is available, then just for sites still on one.
        $show_token   = $oauth === 'none' && ( ! $can_connect || $api->is_configured() );
        $last_sync    = get_option( 'cctec_last_sync', __( 'Never', 'comms-church-pco-tec' ) );
        $next_ts      = wp_next_scheduled( 'cctec_scheduled_sync' );
        $next_sync    = $next_ts ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next_ts ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : __( 'Not scheduled', 'comms-church-pco-tec' );
        $log_entries  = array_reverse( CCTEC_Sync::get_log() );
        ?>
        <div class="wrap cctec-wrap">
            <h1><?php esc_html_e( 'PCO Events → The Events Calendar', 'comms-church-pco-tec' ); ?></h1>
            <p class="description"><?php esc_html_e( 'Syncs Planning Center Events into The Events Calendar. Events are created/updated automatically; registration links are optionally attached when a matching PCO Signup is found.', 'comms-church-pco-tec' ); ?></p>

            <?php /* PCO times are converted to the site timezone; WordPress defaults to UTC+0. */ ?>
            <?php if ( ! get_option( 'timezone_string' ) ) : ?>
            <div class="notice notice-warning inline cctec-timezone-warning"><p>
                <?php printf(
                    /* translators: 1: UTC offset such as "UTC+0", 2: link to Settings → General */
                    esc_html__( 'Your site timezone is %1$s, not a city, so synced events can show at the wrong time. Choose your church\'s city under %2$s — the next sync moves existing events to the right time.', 'comms-church-pco-tec' ),
                    esc_html( 'UTC' . ( (float) get_option( 'gmt_offset' ) >= 0 ? '+' : '' ) . (float) get_option( 'gmt_offset' ) ),
                    '<a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Settings → General → Timezone', 'comms-church-pco-tec' ) . '</a>'
                ); ?>
            </p></div>
            <?php endif; ?>

            <?php /* ── Status bar ── */ ?>
            <div class="cctec-status-bar">
                <span><?php echo esc_html__( 'Last sync:', 'comms-church-pco-tec' ) . ' ' . esc_html( $last_sync ); ?></span>
                <span><?php echo esc_html__( 'Next sync:', 'comms-church-pco-tec' ) . ' ' . esc_html( $next_sync ); ?></span>
                <span class="cctec-api-status <?php echo $api->is_configured() && $oauth !== 'lost' ? 'ok' : 'err'; ?>">
                    <?php if ( $oauth === 'lost' ) esc_html_e( 'Planning Center disconnected', 'comms-church-pco-tec' );
                    elseif ( $oauth === 'connected' ) esc_html_e( 'Planning Center connected', 'comms-church-pco-tec' );
                    else echo $api->is_configured()
                        ? esc_html__( 'API configured', 'comms-church-pco-tec' )
                        : esc_html__( 'API not configured', 'comms-church-pco-tec' ); ?>
                </span>
            </div>

            <form method="post" action="options.php">
                <?php settings_fields( self::OPTION_GROUP ); ?>

                <?php /* ── 1. Planning Center connection ── */ ?>
                <?php if ( $can_connect || $oauth !== 'none' ) : $who = CCTEC_OAuth::identity(); ?>
                <div class="cctec-card cctec-connection">
                    <h2><?php esc_html_e( 'Planning Center', 'comms-church-pco-tec' ); ?></h2>
                    <?php if ( $oauth === 'connected' ) : ?>
                        <p><?php
                        if ( $who['org'] && $who['name'] ) {
                            /* translators: 1: church name, 2: person's name */
                            printf( esc_html__( 'Connected to %1$s by %2$s.', 'comms-church-pco-tec' ), '<strong>' . esc_html( $who['org'] ) . '</strong>', esc_html( $who['name'] ) );
                        } else {
                            esc_html_e( 'Connected.', 'comms-church-pco-tec' );
                        }
                        ?></p>
                        <p class="description"><?php esc_html_e( 'Syncing uses this person\'s access. If they leave or lose access in Planning Center, someone else will need to connect.', 'comms-church-pco-tec' ); ?></p>
                        <p><a class="button" href="<?php echo esc_url( CCTEC_OAuth::action_url( 'disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect', 'comms-church-pco-tec' ); ?></a></p>
                    <?php else : ?>
                        <p><?php $show_token
                            ? esc_html_e( 'This site still uses the Personal Access Token below. Planning Center now asks plugins to connect this way instead. Connecting replaces and removes the token.', 'comms-church-pco-tec' )
                            : esc_html_e( 'Sign in as someone who can see your church\'s Registrations, and Calendar if you sync calendar events.', 'comms-church-pco-tec' ); ?></p>
                        <p><a class="button button-primary" href="<?php echo esc_url( CCTEC_OAuth::action_url( 'start' ) ); ?>"><?php
                            $oauth === 'lost' ? esc_html_e( 'Reconnect to Planning Center', 'comms-church-pco-tec' ) : esc_html_e( 'Connect to Planning Center', 'comms-church-pco-tec' ); ?></a></p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ( $show_token ) : ?>
                <div class="cctec-card">
                    <h2><?php esc_html_e( 'API Credentials', 'comms-church-pco-tec' ); ?></h2>
                    <p><?php printf(
                        /* translators: %s: PCO API link */
                        esc_html__( 'Create a Personal Access Token at %s. Both the Registrations and Calendar APIs use the same App ID / Secret.', 'comms-church-pco-tec' ),
                        '<a href="https://api.planningcenteronline.com/oauth/applications" target="_blank" rel="noopener">api.planningcenteronline.com</a>'
                    ); ?></p>
                    <table class="form-table">
                        <tr>
                            <th><label for="cctec_app_id"><?php esc_html_e( 'Application ID', 'comms-church-pco-tec' ); ?></label></th>
                            <td><input type="text" id="cctec_app_id" name="cctec_app_id" value="<?php echo esc_attr( get_option( 'cctec_app_id', '' ) ); ?>" class="regular-text" autocomplete="off"></td>
                        </tr>
                        <tr>
                            <th><label for="cctec_secret"><?php esc_html_e( 'Secret', 'comms-church-pco-tec' ); ?></label></th>
                            <td><input type="password" id="cctec_secret" name="cctec_secret" value="" placeholder="<?php echo get_option( 'cctec_secret' ) ? esc_attr__( 'Saved. Leave blank to keep it.', 'comms-church-pco-tec' ) : ''; ?>" class="regular-text" autocomplete="new-password"></td>
                        </tr>
                    </table>
                </div>
                <?php endif; ?>

                <?php /* ── 2. Sync Settings ── */ ?>
                <div class="cctec-card">
                    <h2><?php esc_html_e( 'Sync Settings', 'comms-church-pco-tec' ); ?></h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="cctec_sync_frequency"><?php esc_html_e( 'Sync Frequency', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <select id="cctec_sync_frequency" name="cctec_sync_frequency">
                                    <?php foreach ( [
                                        'hourly'             => __( 'Hourly', 'comms-church-pco-tec' ),
                                        'cctec_every_6_hours'=> __( 'Every 6 hours', 'comms-church-pco-tec' ),
                                        'twicedaily'         => __( 'Twice daily', 'comms-church-pco-tec' ),
                                        'daily'              => __( 'Daily', 'comms-church-pco-tec' ),
                                    ] as $val => $lbl ) : ?>
                                    <option value="<?php echo esc_attr( $val ); ?>" <?php selected( get_option( 'cctec_sync_frequency', 'hourly' ), $val ); ?>><?php echo esc_html( $lbl ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e( 'How often WP-Cron checks PCO for changes. Hourly is fine for most churches.', 'comms-church-pco-tec' ); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="cctec_conflict_strategy"><?php esc_html_e( 'Conflict Strategy', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <select id="cctec_conflict_strategy" name="cctec_conflict_strategy">
                                    <option value="pco_wins"    <?php selected( get_option( 'cctec_conflict_strategy', 'pco_wins' ), 'pco_wins' ); ?>><?php esc_html_e( 'PCO wins — always overwrite local edits', 'comms-church-pco-tec' ); ?></option>
                                    <option value="manual_wins" <?php selected( get_option( 'cctec_conflict_strategy', 'pco_wins' ), 'manual_wins' ); ?>><?php esc_html_e( 'Manual wins — keep events edited in WordPress', 'comms-church-pco-tec' ); ?></option>
                                </select>
                                <p class="description"><?php esc_html_e( 'When PCO changes an event that was also edited in WordPress, which version wins? With Manual wins, an event you\'ve edited stops following Planning Center. To go back, open it and press Use Planning Center\'s Version.', 'comms-church-pco-tec' ); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="cctec_delete_removed"><?php esc_html_e( 'Delete Removed Events', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <label>
                                    <input type="checkbox" id="cctec_delete_removed" name="cctec_delete_removed" value="1" <?php checked( get_option( 'cctec_delete_removed', '1' ), '1' ); ?>>
                                    <?php esc_html_e( 'Trash TEC events when they are removed from PCO', 'comms-church-pco-tec' ); ?>
                                </label>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="cctec_include_hidden"><?php esc_html_e( 'Hidden Events', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <label>
                                    <input type="checkbox" id="cctec_include_hidden" name="cctec_include_hidden" value="1" <?php checked( get_option( 'cctec_include_hidden', '0' ), '1' ); ?>>
                                    <?php esc_html_e( 'Also publish events that aren\'t listed in Church Center', 'comms-church-pco-tec' ); ?>
                                </label>
                                <p class="description"><?php esc_html_e( 'Off: only events listed on your Church Center calendar come to your website, so staff meetings, private events and direct-link-only events stay private. Turn this on only if everything on your Planning Center calendar is fine to show publicly.', 'comms-church-pco-tec' ); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php /* ── 3. Sync Source ── */ ?>
                <div class="cctec-card">
                    <h2><?php esc_html_e( 'What to Sync', 'comms-church-pco-tec' ); ?></h2>
                    <p><?php esc_html_e( 'Choose which Planning Center data drives the sync. Most churches should use All Calendar Events: it follows what you show or hide in Church Center.', 'comms-church-pco-tec' ); ?></p>
                    <table class="form-table">
                        <tr>
                            <th><label for="cctec_sync_source"><?php esc_html_e( 'Sync Source', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <?php $source = get_option( 'cctec_sync_source', 'registrations_only' ); ?>
                                <label style="display:block;margin-bottom:8px">
                                    <input type="radio" name="cctec_sync_source" value="registrations_only" <?php checked( $source, 'registrations_only' ); ?>>
                                    <strong><?php esc_html_e( 'Registrations Only', 'comms-church-pco-tec' ); ?></strong>
                                    — <?php esc_html_e( 'Only sync signups you choose. After saving, tick them under Public Signups below. Registration URLs and ticket prices are always attached.', 'comms-church-pco-tec' ); ?>
                                </label>
                                <label style="display:block;margin-bottom:8px">
                                    <input type="radio" name="cctec_sync_source" value="calendar_all" <?php checked( $source, 'calendar_all' ); ?>>
                                    <strong><?php esc_html_e( 'All Calendar Events', 'comms-church-pco-tec' ); ?></strong>
                                    — <?php esc_html_e( 'Sync future events listed on your Church Center calendar, including recurring series. Registration data can be attached where a matching Signup name is found. Recommended for most churches.', 'comms-church-pco-tec' ); ?>
                                </label>
                                <label style="display:block">
                                    <input type="radio" name="cctec_sync_source" value="both" <?php checked( $source, 'both' ); ?>>
                                    <strong><?php esc_html_e( 'Both', 'comms-church-pco-tec' ); ?></strong>
                                    — <?php esc_html_e( 'All calendar events synced, and registration data is always attempted for every event regardless of name match.', 'comms-church-pco-tec' ); ?>
                                </label>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php /* ── 4. Display & Branding ── */ ?>
                <div class="cctec-card">
                    <h2><?php esc_html_e( 'Display &amp; Branding', 'comms-church-pco-tec' ); ?></h2>
                    <p><?php esc_html_e( 'Controls how events look when displayed via the [pco_register] and [pco_event_card] shortcodes.', 'comms-church-pco-tec' ); ?></p>
                    <table class="form-table">
                        <tr>
                            <th><label for="cctec_brand_color"><?php esc_html_e( 'Brand Color', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <input type="color" id="cctec_brand_color" name="cctec_brand_color"
                                       value="<?php echo esc_attr( get_option( 'cctec_brand_color', '#1a4a8a' ) ); ?>">
                                <input type="text"  id="cctec_brand_color_hex" style="width:90px;margin-left:8px"
                                       value="<?php echo esc_attr( get_option( 'cctec_brand_color', '#1a4a8a' ) ); ?>"
                                       pattern="^#[0-9a-fA-F]{6}$" placeholder="#1a4a8a">
                                <p class="description"><?php esc_html_e( 'Used for Register Now buttons and card accents. Can be overridden per-shortcode with the color="" attribute.', 'comms-church-pco-tec' ); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><?php esc_html_e( 'Event Images', 'comms-church-pco-tec' ); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="cctec_sideload_images" value="1"
                                           <?php checked( get_option( 'cctec_sideload_images', '1' ), '1' ); ?>>
                                    <?php esc_html_e( 'Pull event images from PCO and save as WordPress featured images', 'comms-church-pco-tec' ); ?>
                                </label>
                                <p class="description"><?php esc_html_e( 'Images are only downloaded when a new or changed image URL is detected — not on every sync. Old images are cleaned from the media library automatically.', 'comms-church-pco-tec' ); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="cctec_register_label"><?php esc_html_e( 'Register Button Label', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <input type="text" id="cctec_register_label" name="cctec_register_label"
                                       value="<?php echo esc_attr( get_option( 'cctec_register_label', __( 'Register Now', 'comms-church-pco-tec' ) ) ); ?>"
                                       class="regular-text" placeholder="Register Now">
                                <p class="description"><?php esc_html_e( 'Text shown on the auto-injected button on TEC event pages and the [pco_register] shortcode default.', 'comms-church-pco-tec' ); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php /* ── 5. Cache ── */ ?>
                <div class="cctec-card">
                    <h2><?php esc_html_e( 'Cache', 'comms-church-pco-tec' ); ?></h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="cctec_cache_ttl"><?php esc_html_e( 'API Cache TTL', 'comms-church-pco-tec' ); ?></label></th>
                            <td>
                                <input type="number" id="cctec_cache_ttl" name="cctec_cache_ttl" value="<?php echo esc_attr( get_option( 'cctec_cache_ttl', 300 ) ); ?>" min="60" style="width:80px"> <?php esc_html_e( 'seconds', 'comms-church-pco-tec' ); ?>
                                <p class="description"><?php esc_html_e( 'How long raw PCO API responses are cached between sync passes. Does not affect how often events are written to TEC.', 'comms-church-pco-tec' ); ?></p>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php submit_button( __( 'Save Settings', 'comms-church-pco-tec' ) ); ?>
            </form>

            <?php $this->render_public_signups( $api ); ?>

            <?php /* ── 5. Manual Sync Controls ── */ ?>
            <div class="cctec-card">
                <h2><?php esc_html_e( 'Manual Sync', 'comms-church-pco-tec' ); ?></h2>
                <form method="post" style="display:inline-block;margin-right:12px">
                    <?php wp_nonce_field( 'cctec_action' ); ?>
                    <input type="hidden" name="cctec_action" value="sync_now">
                    <button type="submit" class="button button-primary"><?php esc_html_e( 'Sync Now', 'comms-church-pco-tec' ); ?></button>
                </form>
                <form method="post" style="display:inline-block;margin-right:12px">
                    <?php wp_nonce_field( 'cctec_action' ); ?>
                    <input type="hidden" name="cctec_action" value="clear_cache">
                    <button type="submit" class="button"><?php esc_html_e( 'Clear API Cache', 'comms-church-pco-tec' ); ?></button>
                </form>
                <?php /* Destructive: set apart from the routine buttons and styled as such. */ ?>
                <form method="post" class="cctec-danger-zone">
                    <?php wp_nonce_field( 'cctec_action' ); ?>
                    <input type="hidden" name="cctec_action" value="sync_now">
                    <input type="hidden" name="cctec_force"  value="1">
                    <button type="submit" class="button cctec-btn-danger"><?php esc_html_e( 'Force Full Re-sync', 'comms-church-pco-tec' ); ?></button>
                    <span class="description"><?php esc_html_e( 'Overwrites every synced event from PCO, including manual edits.', 'comms-church-pco-tec' ); ?></span>
                </form>
            </div>

            <?php /* ── 6. Sync Log ── */ ?>
            <div class="cctec-card">
                <h2>
                    <?php esc_html_e( 'Sync Log', 'comms-church-pco-tec' ); ?>
                    <form method="post" style="display:inline;margin-left:12px">
                        <?php wp_nonce_field( 'cctec_action' ); ?>
                        <input type="hidden" name="cctec_action" value="clear_log">
                        <button type="submit" class="button button-small"><?php esc_html_e( 'Clear Log', 'comms-church-pco-tec' ); ?></button>
                    </form>
                </h2>
                <div class="cctec-log" id="cctec-log">
                    <?php if ( empty( $log_entries ) ) : ?>
                        <p class="description"><?php esc_html_e( 'No sync log entries yet. Run a sync to populate this log.', 'comms-church-pco-tec' ); ?></p>
                    <?php else : ?>
                        <table class="widefat striped cctec-log-table">
                            <thead><tr>
                                <th><?php esc_html_e( 'Time', 'comms-church-pco-tec' ); ?></th>
                                <th><?php esc_html_e( 'Level', 'comms-church-pco-tec' ); ?></th>
                                <th><?php esc_html_e( 'Message', 'comms-church-pco-tec' ); ?></th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ( $log_entries as $entry ) : ?>
                                <tr class="cctec-log-<?php echo esc_attr( $entry['level'] ?? 'info' ); ?>">
                                    <td><?php echo esc_html( $entry['ts'] ?? '' ); ?></td>
                                    <td><?php echo esc_html( strtoupper( $entry['level'] ?? 'info' ) ); ?></td>
                                    <td><?php echo esc_html( $entry['msg'] ?? '' ); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            <p style="margin-top:32px;padding-top:16px;border-top:1px solid #dcdcde;color:#646970;max-width:820px;">
                <?php
                printf(
                    /* translators: %s: "pay what's fair" link */
                    esc_html__( 'This plugin is free so churches can spend less on their websites. Using it in paid client work? Please %s. It\'s the honor system: no license keys, no checks.', 'comms-church-pco-tec' ),
                    '<a href="https://buy.stripe.com/00w5kD8BF21R6SigP62B201" target="_blank" rel="noopener">' . esc_html__( 'pay what\'s fair', 'comms-church-pco-tec' ) . '</a>'
                );
                ?>
            </p>
        </div><!-- .cctec-wrap -->
        <?php
    }

    // ── Box on the event's edit screen ────────────────────────────────────────

    public function add_event_box( \WP_Post $post ): void {
        if ( ! get_post_meta( $post->ID, '_pco_synced', true ) ) return;
        add_meta_box( 'cctec-event', __( 'Planning Center', 'comms-church-pco-tec' ), [ $this, 'render_event_box' ], 'tribe_events', 'side', 'high' );
    }

    public function render_event_box( \WP_Post $post ): void {
        $edited = CCTEC_Sync::edited_here( $post->ID );
        $keeps  = get_option( 'cctec_conflict_strategy', 'pco_wins' ) === 'manual_wins';
        $say    = fn( string $text ) => print( '<p>' . esc_html( $text ) . '</p>' );

        if ( ! $edited ) {
            $say( $keeps
                ? __( 'This event follows Planning Center. If you edit it here, your version stays and later Planning Center changes won\'t reach it.', 'comms-church-pco-tec' )
                : __( 'This event follows Planning Center. Edits made here are replaced when it changes there.', 'comms-church-pco-tec' ) );
        } elseif ( ! $keeps ) {
            $say( __( 'This event was edited here. Your edits are replaced when it next changes in Planning Center.', 'comms-church-pco-tec' ) );
        } else {
            $say( __( 'This event was edited here, so syncs leave it alone.', 'comms-church-pco-tec' ) );
            if ( get_post_meta( $post->ID, '_pco_held', true ) ) $say( __( 'It has changed in Planning Center since.', 'comms-church-pco-tec' ) );
        }

        $synced = (int) get_post_meta( $post->ID, '_pco_synced', true );
        /* translators: %s: date and time */
        $say( sprintf( __( 'Last updated from Planning Center: %s', 'comms-church-pco-tec' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $synced ) ) );

        // A link, because this box sits inside the editor's own form.
        if ( $edited ) {
            $url = wp_nonce_url( admin_url( 'admin-post.php?action=cctec_repull&post=' . $post->ID ), 'cctec_repull_' . $post->ID );
            echo '<p><a class="button cctec-repull" href="' . esc_url( $url ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( __( 'Replace the title, description, dates, location and image here with Planning Center\'s version?', 'comms-church-pco-tec' ) ) ) . ')">'
                . esc_html__( 'Use Planning Center\'s Version', 'comms-church-pco-tec' ) . '</a></p>';
        }
    }

    public function handle_repull(): void {
        $post_id = absint( $_GET['post'] ?? 0 );
        check_admin_referer( 'cctec_repull_' . $post_id );
        if ( get_post_type( $post_id ) !== 'tribe_events' || ! current_user_can( 'edit_post', $post_id ) ) {
            wp_die( esc_html__( 'You can\'t edit this event.', 'comms-church-pco-tec' ), 403 );
        }

        $done = ( new CCTEC_Sync() )->repull( $post_id );
        set_transient( 'cctec_admin_notice', $done
            ? [ 'type' => 'success', 'msg' => __( 'This event now matches Planning Center.', 'comms-church-pco-tec' ) ]
            : [ 'type' => 'warning', 'msg' => __( 'Planning Center didn\'t send this event, so your version is unchanged. The event may be over or no longer listed there, Planning Center may be unreachable, or another sync may be running.', 'comms-church-pco-tec' ) ], 60 );
        wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) ?: admin_url( 'edit.php?post_type=tribe_events' ) );
        exit;
    }
}
