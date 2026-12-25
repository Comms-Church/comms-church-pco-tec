<?php
/**
 * CCTEC_OAuth
 *
 * "Connect to Planning Center". Planning Center's developer terms require OAuth,
 * not Personal Access Tokens, for anything used by more than one church.
 *
 * Planning Center only sends approvals to addresses registered in advance, so they
 * go to a relay page on comms.church, which hands them to this site. The connection
 * itself is made and renewed from here: this is a "public" OAuth app with PKCE, so
 * there is no shared secret, and tokens never leave this site.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CCTEC_OAuth {

    const OPTION = 'cctec_oauth';
    const CHURCH = 'cctec_church'; // Whose events are on this site: [ id, name ]. Kept after disconnecting.
    const BASE   = 'https://api.planningcenteronline.com/oauth';
    const SCOPE  = 'openid registrations calendar'; // openid: who connected, and for which church

    public function __construct() {
        add_action( 'admin_post_cctec_oauth_start',      [ $this, 'start' ] );
        add_action( 'admin_post_cctec_oauth_return',     [ $this, 'finish' ] );
        add_action( 'admin_post_cctec_oauth_disconnect', [ $this, 'disconnect' ] );
        add_action( 'admin_notices',                     [ $this, 'lost_notice' ] );
    }

    // ── State ─────────────────────────────────────────────────────────────────

    public static function client_id(): string {
        return (string) apply_filters( 'cctec_oauth_client_id', CCTEC_OAUTH_CLIENT_ID );
    }

    private static function redirect_uri(): string {
        return (string) apply_filters( 'cctec_oauth_redirect_uri', CCTEC_OAUTH_REDIRECT_URI );
    }

    /** 'none' (never connected), 'connected', or 'lost' (needs someone to reconnect). */
    public static function status(): string {
        if ( ! get_option( self::OPTION ) ) return 'none';
        $c = self::load();
        return $c && empty( $c['lost'] ) && ! self::moved( $c ) ? 'connected' : 'lost';
    }

    /** This site's address, ignoring http or https and www. */
    private static function site(): string {
        $u = wp_parse_url( (string) get_option( 'home' ) );
        return preg_replace( '/^www\./', '', strtolower( $u['host'] ?? '' ) ) . ( isset( $u['port'] ) ? ':' . $u['port'] : '' ) . rtrim( $u['path'] ?? '', '/' );
    }

    /**
     * Was this connection made at another address? Then this site is probably a copy (staging,
     * say), and using, renewing or canceling the connection could cut off the original.
     */
    private static function moved( array $c ): bool {
        return ! empty( $c['site'] ) && $c['site'] !== self::site();
    }

    /** Who connected, and which church: [ 'name' => …, 'org' => … ], either possibly ''. */
    public static function identity(): array {
        $c = self::load() ?? [];
        return [ 'name' => $c['name'] ?? '', 'org' => $c['org'] ?? '' ];
    }

    public static function action_url( string $action, array $args = [] ): string {
        $args += [ 'action' => 'cctec_oauth_' . $action ];
        return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'cctec_oauth_' . $action );
    }

    // ── Storage, encrypted at rest as the developer terms require ─────────────

    private static function key(): string {
        return hash( 'sha256', self::OPTION . wp_salt( 'auth' ), true );
    }

    private static function load(): ?array {
        $raw = base64_decode( (string) get_option( self::OPTION, '' ), true );
        $len = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ( ! $raw || strlen( $raw ) <= $len ) return null;
        $json = sodium_crypto_secretbox_open( substr( $raw, $len ), substr( $raw, 0, $len ), self::key() );
        $data = $json === false ? null : json_decode( $json, true );
        return is_array( $data ) ? $data : null;
    }

    private static function save( array $data ): void {
        $data['site'] = self::site();
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        $box   = sodium_crypto_secretbox( wp_json_encode( $data ), $nonce, self::key() );
        update_option( self::OPTION, base64_encode( $nonce . $box ), false );
    }

    // ── Using the connection ──────────────────────────────────────────────────

    /**
     * A working access token, renewed first if it's about to expire.
     *
     * @param bool $renew  Renew even if it hasn't expired (Planning Center refused it).
     * @return string|WP_Error
     */
    public static function access_token( bool $renew = false ) {
        $c = self::load();
        if ( ! $c || ! empty( $c['lost'] ) || self::moved( $c ) ) return self::lost_error();
        if ( ! $renew && $c['expires'] > time() + 5 * MINUTE_IN_SECONDS ) return $c['access'];

        $new = self::request_token( [ 'grant_type' => 'refresh_token', 'refresh_token' => $c['refresh'] ] );
        if ( ! is_wp_error( $new ) ) {
            self::save( array_merge( $c, $new ) );
            return $new['access'];
        }

        // Anything but a flat refusal (an outage, a rate limit) may work next time.
        if ( ( $new->get_error_data()['error'] ?? '' ) !== 'invalid_grant' ) return $new;

        // Another request may be renewing it this moment, retiring ours. Let it finish.
        sleep( 2 );
        wp_cache_delete( self::OPTION, 'options' );
        $now = self::load();
        if ( $now && empty( $now['lost'] ) && $now['refresh'] !== $c['refresh'] ) return $now['access'];

        self::save( [ 'lost' => true, 'name' => $c['name'] ?? '', 'org' => $c['org'] ?? '' ] );
        return self::lost_error();
    }

    private static function lost_error(): WP_Error {
        return new WP_Error( 'cctec_oauth_lost', __( 'Planning Center is disconnected. Reconnect it under Settings → PCO Events Sync.', 'comms-church-pco-tec' ) );
    }

    /** @return array{access:string,refresh:string,expires:int}|WP_Error */
    private static function request_token( array $params ) {
        $response = wp_remote_post( self::BASE . '/token', [
            'headers' => [ 'Accept' => 'application/json' ],
            'body'    => $params + [ 'client_id' => self::client_id() ],
            'timeout' => 20,
        ] );
        if ( is_wp_error( $response ) ) return $response;

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $body['access_token'] ) || empty( $body['refresh_token'] ) ) {
            return new WP_Error(
                'cctec_oauth_failed',
                sprintf( __( 'Planning Center didn\'t complete the connection (%s). Please try again.', 'comms-church-pco-tec' ), $body['error'] ?? 'HTTP ' . wp_remote_retrieve_response_code( $response ) ),
                [ 'error' => $body['error'] ?? '' ]
            );
        }
        return [
            'access'  => $body['access_token'],
            'refresh' => $body['refresh_token'],
            'expires' => time() + (int) ( $body['expires_in'] ?? 0 ),
        ];
    }

    // ── Connecting ────────────────────────────────────────────────────────────

    private static function b64url( string $bytes ): string {
        return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
    }

    // Not prefixed cctec_: CCTEC_Cache::flush_all() deletes those after every sync,
    // which could land while someone is over at Planning Center approving.
    private static function pending_key(): string {
        return 'pcooauth_cctec_' . get_current_user_id();
    }

    private function authorize_request( string $action ): void {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'You can\'t manage this connection.', 'comms-church-pco-tec' ), 403 );
        if ( $action ) check_admin_referer( 'cctec_oauth_' . $action );
    }

    private function done( string $type, string $msg, array $button = [] ): void {
        set_transient( 'cctec_admin_notice', [ 'type' => $type, 'msg' => $msg, 'button' => $button ], 60 );
        wp_safe_redirect( admin_url( 'options-general.php?page=' . CCTEC_Admin::PAGE_SLUG ) );
        exit;
    }

    public function start(): void {
        $this->authorize_request( 'start' );

        $verifier = self::b64url( random_bytes( 48 ) );
        $nonce    = self::b64url( random_bytes( 24 ) );
        // "switch" is the one church the admin agreed to move this site to.
        $switch = is_string( $_GET['switch'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['switch'] ) ) : '';
        set_transient( self::pending_key(), [ 'verifier' => $verifier, 'nonce' => $nonce, 'switch' => $switch ], 15 * MINUTE_IN_SECONDS );

        wp_redirect( self::BASE . '/authorize?' . http_build_query( [
            'client_id'             => self::client_id(),
            'redirect_uri'          => self::redirect_uri(),
            'response_type'         => 'code',
            'scope'                 => self::SCOPE,
            'code_challenge'        => self::b64url( hash( 'sha256', $verifier, true ) ),
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
            // The relay reads this to know which site to hand the approval to.
            'state'                 => self::b64url( wp_json_encode( [
                'r' => admin_url( 'admin-post.php?action=cctec_oauth_return' ),
                'n' => $nonce,
            ], JSON_UNESCAPED_SLASHES ) ),
        ] ) );
        exit;
    }

    public function finish(): void {
        $this->authorize_request( '' ); // Arrives from the relay, so the nonce below stands in for WordPress's.

        $pending = get_transient( self::pending_key() );
        $nonce   = is_string( $_GET['n'] ?? null ) ? $_GET['n'] : '';
        if ( ! is_array( $pending ) || ! hash_equals( $pending['nonce'], $nonce ) ) {
            $this->done( 'warning', __( 'That connection attempt expired. Click Connect to Planning Center to try again.', 'comms-church-pco-tec' ) );
        }
        delete_transient( self::pending_key() );

        $code = is_string( $_GET['code'] ?? null ) ? wp_unslash( $_GET['code'] ) : '';
        if ( $code === '' ) {
            $this->done( 'warning', __( 'Planning Center wasn\'t connected.', 'comms-church-pco-tec' ) );
        }

        $token = self::request_token( [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'code_verifier' => $pending['verifier'],
            'redirect_uri'  => self::redirect_uri(),
        ] );
        if ( is_wp_error( $token ) ) $this->done( 'warning', $token->get_error_message() );

        // Whatever already works stays in place unless this person can read the events.
        $api    = new CCTEC_API( $token['access'] );
        $access = $api->check_access();
        $church = is_wp_error( $access ) ? $access : $api->church();
        if ( is_wp_error( $church ) ) {
            self::revoke( $token['refresh'] );
            $this->done( 'warning', __( 'Not connected.', 'comms-church-pco-tec' ) . ' ' . $church->get_error_message() );
        }
        if ( $pending['switch'] !== $church['id'] ) $this->refuse_other_church( $church, $token );

        self::save( $token + [ 'org' => $church['name'], 'name' => self::fetch_name( $token['access'] ) ] );
        update_option( self::CHURCH, $church, false );
        delete_option( 'cctec_app_id' );
        delete_option( 'cctec_secret' );
        CCTEC_Cache::flush_all(); // It may be another church's data.
        delete_option( 'cctec_last_signups' );
        $this->done( 'success', __( 'Planning Center is connected.', 'comms-church-pco-tec' ) );
    }

    /**
     * Syncing from another church would trash this church's events, as if Planning
     * Center had deleted them. Stops here unless it's safe to carry on.
     */
    private function refuse_other_church( array $church, array $token ): void {
        $home = get_option( self::CHURCH );
        if ( empty( $home['id'] ) ) {
            // Never connected, so ask the pasted token.
            $api  = new CCTEC_API();
            $home = $api->is_configured() ? $api->church() : null;
        }
        $known = is_array( $home ) && ! empty( $home['id'] );
        if ( $known ? $home['id'] === $church['id'] : ! self::has_synced_events() ) return;

        self::revoke( $token['refresh'] );
        if ( $known ) {
            /* translators: 1: church signed in to, 2: church the site's events come from */
            $msg   = sprintf( __( 'Not connected. You signed in to %1$s, but this site\'s events come from %2$s. Connect again and choose %2$s. Only switch if this site has moved to %1$s: the next sync would trash the events from %2$s.', 'comms-church-pco-tec' ), $church['name'], $home['name'] );
            /* translators: %s: church name */
            $label = sprintf( __( 'Switch this site to %s', 'comms-church-pco-tec' ), $church['name'] );
        } else {
            /* translators: %s: church name */
            $msg   = sprintf( __( 'Not connected yet. You signed in to %s, but we couldn\'t tell which church the events already on this site came from. If it isn\'t %s, the next sync would trash them.', 'comms-church-pco-tec' ), $church['name'], $church['name'] );
            /* translators: %s: church name */
            $label = sprintf( __( 'Yes, connect %s', 'comms-church-pco-tec' ), $church['name'] );
        }
        $this->done( 'warning', $msg, [ 'label' => $label, 'url' => self::action_url( 'start', [ 'switch' => $church['id'] ] ) ] );
    }

    private static function has_synced_events(): bool {
        global $wpdb;
        return (bool) $wpdb->get_var(
            "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
             WHERE m.meta_key IN ( '_pco_instance_id', '_pco_signup_id' )
               AND p.post_status NOT IN ( 'trash', 'auto-draft' ) LIMIT 1"
        );
    }

    private static function fetch_name( string $access ): string {
        $response = wp_remote_get( self::BASE . '/userinfo', [ 'headers' => [ 'Authorization' => 'Bearer ' . $access ], 'timeout' => 20 ] );
        $body     = is_wp_error( $response ) ? [] : json_decode( wp_remote_retrieve_body( $response ), true );
        return sanitize_text_field( $body['name'] ?? '' );
    }

    private static function revoke( string $refresh ): void {
        wp_remote_post( self::BASE . '/revoke', [
            'body' => [ 'token' => $refresh, 'token_type_hint' => 'refresh_token', 'client_id' => self::client_id() ],
        ] );
    }

    /** Cancel this site's access at Planning Center and forget it. A copy only forgets. For uninstall.php too. */
    public static function remove(): void {
        $c = self::load();
        if ( ! empty( $c['refresh'] ) && ! self::moved( $c ) ) self::revoke( $c['refresh'] );
        delete_option( self::OPTION );
    }

    public function disconnect(): void {
        $this->authorize_request( 'disconnect' );
        self::remove();
        CCTEC_Cache::flush_all();
        $this->done( 'success', __( 'Planning Center is disconnected. Events already on your site stay put, but new ones won\'t sync.', 'comms-church-pco-tec' ) );
    }

    // ── Warning ───────────────────────────────────────────────────────────────

    public function lost_notice(): void {
        if ( ! current_user_can( 'manage_options' ) || self::status() !== 'lost' ) return;
        printf(
            '<div class="notice notice-error cctec-oauth-lost"><p>%s <a href="%s">%s</a></p></div>',
            self::moved( self::load() ?? [] )
                ? esc_html__( 'This site has a new address or is a copy of another one, so it isn\'t using the Planning Center connection it came with. The original site isn\'t affected.', 'comms-church-pco-tec' )
                : esc_html__( 'Planning Center is disconnected, so events have stopped syncing to your calendar.', 'comms-church-pco-tec' ),
            esc_url( self::action_url( 'start' ) ),
            esc_html__( 'Reconnect', 'comms-church-pco-tec' )
        );
    }
}
