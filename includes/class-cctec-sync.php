<?php
/**
 * CCTEC_Sync
 *
 * The sync engine. Three modes via cctec_sync_source:
 *
 *   registrations_only  Pull signups from the Registrations API. Only signups the
 *                       church chose (one by one, or by category) appear on the
 *                       site: the API doesn't say which ones are hidden.
 *
 *   calendar_all        Pull every future event instance from the Calendar API.
 *                       Registration data is attached where a signup name matches.
 *
 *   both                Same as calendar_all; registration data is always
 *                       attempted for every event.
 *
 * Recurring events: PCO returns one event_instance per occurrence sharing the
 * same parent event_id. Instances are grouped, sorted chronologically, then
 * each gets a 0-based _pco_series_index. A hidden cctec_series taxonomy term
 * groups them in the admin.
 *
 * Meta keys written to TEC tribe_events posts
 * ──────────────────────────────────────────────
 *  _pco_event_id          string   PCO Calendar event ID
 *  _pco_instance_id       string   PCO event_instance ID (unique per occurrence)
 *  _pco_registration_id   string   PCO signup ID (registrations mode)
 *  _pco_signup_id         string   "signup_{id}" key for stale-delete lookup
 *  _pco_registration_url  string   Church Center event page (or the church's own link)
 *  _pco_min_price         float|null
 *  _pco_max_price         float|null
 *  _pco_ticket_types      string   JSON [{name, price, capacity}]
 *  _pco_updated_at        string   ISO8601 from PCO (informational)
 *  _pco_fingerprint       string   md5 of every PCO field we write — change detection
 *  _pco_synced            int      Unix timestamp of last sync write
 *  _pco_is_recurring      int      1 if part of a series
 *  _pco_series_index      int      0-based position in series
 *  _pco_held              string   Fingerprint of a newer Planning Center version that
 *                                  "Manual wins" kept off an event edited here
 *  _pco_image_url         string   (written by CCTEC_Images)
 *  _pco_image_attachment_id int    (written by CCTEC_Images)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CCTEC_Sync {

    private CCTEC_API $api;
    private int $copies_trashed = 0;

    const LOG_OPTION      = 'cctec_sync_log';
    const LOG_MAX_LINES   = 200;
    const TEC_CPT         = 'tribe_events';
    const SERIES_TAXONOMY = 'cctec_series';
    const EMPTY_LIMIT     = 5; // see delete_stale()

    public function __construct() {
        $this->api = new CCTEC_API();

        add_action( 'cctec_scheduled_sync',          [ $this, 'run' ] );
        add_action( 'update_option_cctec_sync_frequency', [ $this, 'reschedule_cron' ], 10, 2 );
        add_action( 'init',                          [ $this, 'register_series_taxonomy' ] );
    }

    // ── Taxonomy ──────────────────────────────────────────────────────────────

    public function register_series_taxonomy(): void {
        register_taxonomy( self::SERIES_TAXONOMY, self::TEC_CPT, [
            'label'             => __( 'PCO Series', 'comms-church-pco-tec' ),
            'public'            => false,
            'show_ui'           => false,
            'show_admin_column' => false,
            'hierarchical'      => false,
            'rewrite'           => false,
        ] );
    }

    // ── Public entry point ────────────────────────────────────────────────────

    /**
     * Run a full sync. Safe to call from WP-Cron or admin.
     *
     * @param bool $force  Skip change detection; rewrite every field.
     * @return array { created, updated, deleted, errors }
     */
    public function run( bool $force = false ): array {
        if ( ! $this->api->is_configured() ) {
            $this->log( 'error', 'Sync skipped — API credentials not configured.' );
            return [ 'created' => 0, 'updated' => 0, 'deleted' => 0, 'errors' => 1 ];
        }

        // A first sync (or the first after an upgrade adds a new fingerprint field)
        // writes every event and can run well past a host's 30s default.
        if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 0 );

        $source = get_option( 'cctec_sync_source', 'registrations_only' );
        $this->copies_trashed = 0;
        $this->log( 'info', "Sync started (mode: {$source}, force: " . ( $force ? 'yes' : 'no' ) . ').' );
        $stats = [ 'created' => 0, 'updated' => 0, 'deleted' => 0, 'errors' => 0 ];

        if ( $source === 'registrations_only' ) {
            $this->run_registrations( $stats, $force );
        } else {
            $this->run_calendar( $stats, $force, $source );
        }

        CCTEC_Cache::flush_all();
        update_option( 'cctec_last_sync', current_time( 'mysql' ) );

        $this->log( 'info', sprintf(
            'Sync complete — created %d, updated %d, deleted %d, errors %d.',
            $stats['created'], $stats['updated'], $stats['deleted'], $stats['errors']
        ) );

        return $stats;
    }

    // ── Which signups are public ──────────────────────────────────────────────

    /**
     * What the church chose to publish. Planning Center starts signups off as "direct link
     * only" and its API doesn't say which still are, so nothing is public until chosen.
     *
     * On the first run after updating, the signups already on the site are chosen, so no
     * event disappears; cctec_review_signups asks the church to look the list over.
     *
     * @return array{ids:string[],categories:string[]}
     */
    public static function public_signups(): array {
        $ids = get_option( 'cctec_public_signups' );
        if ( ! is_array( $ids ) ) {
            global $wpdb;
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
                  WHERE m.meta_key = '_pco_signup_id' AND p.post_type = %s AND p.post_status = 'publish'",
                self::TEC_CPT
            ) );
            $ids = self::clean_ids( array_map( fn( $v ) => str_replace( 'signup_', '', $v ), $ids ) );
            update_option( 'cctec_public_signups', $ids );
            if ( $ids ) update_option( 'cctec_review_signups', 1 );
        }
        return [ 'ids' => $ids, 'categories' => self::clean_ids( get_option( 'cctec_public_categories', [] ) ) ];
    }

    /** @return string[] Planning Center IDs, which are numbers */
    public static function clean_ids( $ids ): array {
        return array_values( array_unique( array_filter( array_map( 'strval', (array) $ids ), 'ctype_digit' ) ) );
    }

    public static function is_public( array $signup, array $public ): bool {
        return in_array( (string) ( $signup['id'] ?? '' ), $public['ids'], true )
            || (bool) array_intersect( array_map( 'strval', array_keys( $signup['_categories'] ?? [] ) ), $public['categories'] );
    }

    // ── Registrations mode ────────────────────────────────────────────────────

    private function run_registrations( array &$stats, bool $force ): void {
        $signups = CCTEC_Cache::remember( 'all_registration_instances', function() {
            return $this->api->get_all_registration_instances();
        }, 60 );

        if ( is_wp_error( $signups ) ) {
            $this->log( 'error', 'Failed to fetch signups: ' . $signups->get_error_message() );
            $stats['errors']++;
            return;
        }

        $public      = self::public_signups();
        $synced_keys = [];
        $waiting     = 0;
        foreach ( $signups as $signup ) {
            if ( ! self::is_public( $signup, $public ) ) {
                $waiting++;
                $synced_keys[] = 'signup_' . ( $signup['id'] ?? '' ); // still in Planning Center, so not stale
                $stats['deleted'] += $this->trash_unchosen( (string) ( $signup['id'] ?? '' ) );
                continue;
            }
            $result = $this->upsert_from_signup( $signup, $force );
            $this->tally( $result, $stats );
            $stats['deleted'] += $this->trash_copies( '_pco_registration_id', (string) ( $signup['id'] ?? '' ) );
            $synced_keys[] = 'signup_' . ( $signup['id'] ?? '' );
        }
        if ( $waiting ) {
            $this->log( 'info', "{$waiting} signup(s) not published: not chosen under Public Signups." );
        }

        $this->delete_stale( $synced_keys, '_pco_signup_id', ! $signups, $stats );
    }

    // ── Calendar mode ─────────────────────────────────────────────────────────

    private function run_calendar( array &$stats, bool $force, string $source ): void {
        $instances = CCTEC_Cache::remember( 'all_instances', function() {
            return $this->api->get_all_event_instances();
        }, 60 );

        if ( is_wp_error( $instances ) ) {
            $this->log( 'error', 'Failed to fetch event instances: ' . $instances->get_error_message() );
            $stats['errors']++;
            return;
        }

        // Build signup map once, cached, only when needed.
        $signup_map = [];
        if ( $source === 'both' || get_option( 'cctec_pull_registrations', '0' ) === '1' ) {
            $signup_map = CCTEC_Cache::remember( 'signups_by_name', function() {
                return $this->api->get_signups_by_name();
            }, 300 );
            if ( is_wp_error( $signup_map ) ) $signup_map = [];
        }

        // Group by parent event_id to detect recurring series.
        $by_event = [];
        foreach ( $instances as $instance ) {
            $eid = $instance['relationships']['event']['data']['id'] ?? 'unknown';
            $by_event[ $eid ][] = $instance;
        }

        // Only what the church lists in Church Center comes to the public website,
        // unless it opted in to everything. Staff meetings, private events and
        // direct-link-only events stay private.
        $hidden_ids = [];
        if ( get_option( 'cctec_include_hidden', '0' ) !== '1' ) {
            $known = false;
            foreach ( $by_event as $eid => $event_instances ) {
                $event = $this->event_attributes( $event_instances[0] );
                if ( array_key_exists( 'visible_in_church_center', $event ) ) $known = true;
                $listed = true === ( $event['visible_in_church_center'] ?? null ) && true !== ( $event['link_only'] ?? false );
                if ( ! $listed ) {
                    foreach ( $event_instances as $instance ) $hidden_ids[] = (string) ( $instance['id'] ?? '' );
                    unset( $by_event[ $eid ] );
                }
            }
            // If Planning Center stops saying what's listed, stop rather than remove every event.
            if ( $hidden_ids && ! $known ) {
                $this->log( 'error', 'Sync stopped — Planning Center didn\'t say which events are listed in Church Center. Nothing was changed.' );
                $stats['errors']++;
                return;
            }
            if ( $hidden_ids ) {
                $stats['deleted'] += $this->trash_hidden( $hidden_ids );
            }
        }

        $synced_ids = [];
        foreach ( $by_event as $event_instances ) {
            $is_recurring = count( $event_instances ) > 1;

            // Sort chronologically so series index is stable across syncs.
            usort( $event_instances, fn( $a, $b ) =>
                strcmp( $a['attributes']['starts_at'] ?? '', $b['attributes']['starts_at'] ?? '' )
            );

            foreach ( $event_instances as $idx => $instance ) {
                $result = $this->upsert_instance( $instance, $signup_map, $force, $is_recurring, $idx );
                $this->tally( $result, $stats );
                $stats['deleted'] += $this->trash_copies( '_pco_instance_id', (string) ( $instance['id'] ?? '' ) );
                $synced_ids[] = $instance['id'] ?? '';
            }
        }

        $this->delete_stale( $synced_ids, '_pco_instance_id', ! $instances, $stats );
    }

    // ── Registrations upsert ──────────────────────────────────────────────────

    /**
     * Create or update a TEC event from a PCO Signup.
     * Dates and location come from the linked SignupTime and SignupLocation
     * resources attached by get_all_registration_instances().
     *
     * @return 'created'|'updated'|'noop'|WP_Error
     */
    private function upsert_from_signup( array $signup, bool $force ) {
        $signup_id  = (string) ( $signup['id'] ?? '' );
        $attrs      = $signup['attributes'] ?? [];
        $time_attrs = $signup['_next_time']['attributes'] ?? [];
        $loc_attrs  = $signup['_location']['attributes']  ?? [];

        $name        = sanitize_text_field( $attrs['name'] ?? '' );
        $description = wp_kses_post( $attrs['description'] ?? '' );
        $starts_at   = $time_attrs['starts_at'] ?? '';
        $ends_at     = $time_attrs['ends_at']   ?? '';
        $all_day     = (bool) ( $time_attrs['all_day'] ?? false );
        $reg_url     = $this->signup_url( $attrs );
        $updated_at  = $attrs['updated_at'] ?? '';

        if ( ! $name ) {
            return new WP_Error( 'cctec_missing_fields', "Signup {$signup_id} skipped — no name." );
        }

        $start_date = $starts_at ? $this->iso_to_local( $starts_at ) : '';
        $end_date   = $ends_at   ? $this->iso_to_local( $ends_at )   : $start_date;

        // Lookup existing post.
        $existing_id = $this->find_post_by_meta( '_pco_registration_id', $signup_id );

        // Dates live on a separate SignupTime resource, so the signup's own
        // updated_at doesn't move when only the date changes.
        $fingerprint = $this->fingerprint( [
            $updated_at, $name, $description, $starts_at, $ends_at, $all_day, $reg_url,
            $signup['_location']['id'] ?? '', $loc_attrs,
        ] );

        // Change detection — skip early before any extra API calls.
        if ( $existing_id && ! $force ) {
            if ( get_post_meta( $existing_id, '_pco_fingerprint', true ) === $fingerprint
                 && ! $this->timezone_changed( $existing_id ) ) {
                return 'noop';
            }
            if ( $this->keep_edits( $existing_id, $fingerprint ) ) return 'noop';
        }

        // Venue — only attempt if we have a location name.
        $venue_id = 0;
        if ( ! empty( $loc_attrs['name'] ) ) {
            $venue_id = $this->get_or_create_venue_from_attrs(
                $signup['_location']['id'] ?? '',
                $loc_attrs
            );
        }

        $event_args = array_merge( [
            'post_title'   => $name,
            'post_content' => $description,
            'post_status'  => 'publish',
            'post_type'    => self::TEC_CPT,
            'EventAllDay'  => $all_day ? 'yes' : '',
            'EventURL'     => esc_url_raw( $reg_url ),
        ], $this->date_args( $start_date, $end_date ) );

        if ( $venue_id ) $event_args['EventVenueID'] = $venue_id;

        [ $post_id, $action ] = $this->write_tec_event( $existing_id, $event_args, $signup_id );
        if ( is_wp_error( $post_id ) ) return $post_id;

        // Fetch ticket / price data only on actual writes (not noops).
        $ticket_data = $this->fetch_ticket_data( (int) $signup_id );

        update_post_meta( $post_id, '_pco_registration_id',  $signup_id );
        update_post_meta( $post_id, '_pco_signup_id',        'signup_' . $signup_id );
        update_post_meta( $post_id, '_pco_registration_url', esc_url_raw( $reg_url ) );
        update_post_meta( $post_id, '_pco_min_price',        $ticket_data['min_price'] );
        update_post_meta( $post_id, '_pco_max_price',        $ticket_data['max_price'] );
        update_post_meta( $post_id, '_pco_ticket_types',     wp_json_encode( $ticket_data['types'] ) );
        update_post_meta( $post_id, '_pco_updated_at',       $updated_at );
        update_post_meta( $post_id, '_pco_fingerprint',      $fingerprint );
        update_post_meta( $post_id, '_pco_synced',           time() );
        delete_post_meta( $post_id, '_pco_held' );

        $this->maybe_sideload_image( $post_id, $name,
            CCTEC_Images::url_from_signup( $attrs )
        );

        $this->log( 'info', "{$action} post {$post_id} ← signup {$signup_id} ({$name})." );
        return $action;
    }

    // ── Calendar instance upsert ──────────────────────────────────────────────

    /**
     * Create or update a TEC event from a PCO event_instance.
     *
     * @return 'created'|'updated'|'noop'|WP_Error
     */
    private function upsert_instance(
        array $instance,
        array $signup_map,
        bool  $force,
        bool  $is_recurring = false,
        int   $series_index = 0
    ) {
        $attrs       = $instance['attributes'] ?? [];
        $included    = $instance['_included']  ?? [];
        $instance_id = (string) ( $instance['id'] ?? '' );

        // Resolve parent Event resource (from included data or a fallback API call).
        $event_id  = $instance['relationships']['event']['data']['id'] ?? '';
        $event_res = $included['Event'][ $event_id ] ?? null;
        if ( ! $event_res && $event_id ) {
            $body      = $this->api->get_event( $event_id );
            $event_res = is_wp_error( $body ) ? null : ( $body['data'] ?? null );
        }
        $event_attrs = $event_res['attributes'] ?? [];

        $name        = sanitize_text_field( $event_attrs['name'] ?? $attrs['name'] ?? '' );
        $description = wp_kses_post( $event_attrs['description'] ?? '' );
        $starts_at   = $attrs['starts_at']       ?? $attrs['all_day_start'] ?? '';
        $ends_at     = $attrs['ends_at']         ?? $attrs['all_day_end']   ?? '';
        $all_day     = (bool) ( $attrs['all_day'] ?? false );
        $pco_url     = $this->event_page_url( $event_attrs['registration_url'] ?? $event_attrs['public_url'] ?? '' );
        $updated_at  = $attrs['updated_at'] ?? '';

        if ( ! $name || ! $starts_at ) {
            return new WP_Error( 'cctec_missing_fields',
                "Instance {$instance_id} skipped — missing name or start date." );
        }

        $start_date = $this->iso_to_local( $starts_at );
        $end_date   = $ends_at ? $this->iso_to_local( $ends_at ) : $start_date;

        $loc_id = $instance['relationships']['location']['data']['id']
               ?? $event_res['relationships']['location']['data']['id']
               ?? '';

        $matched_signup = $signup_map[ strtolower( trim( $name ) ) ] ?? null;

        // Lookup existing post.
        $existing_id = $this->find_post_by_meta( '_pco_instance_id', $instance_id );

        // Name and description live on the parent Event, so the instance's own
        // updated_at doesn't move when only those change.
        $fingerprint_parts = [
            $updated_at, $name, $description, $starts_at, $ends_at, $all_day, $pco_url,
            $loc_id, $included['Location'][ $loc_id ]['attributes'] ?? [],
            $matched_signup['id'] ?? '', $matched_signup['attributes']['updated_at'] ?? '',
        ];
        // The signup link moved from the form to the event page in 1.4.2;
        // including it rewrites matched events once so they pick that up.
        if ( $matched_signup ) {
            $fingerprint_parts[] = $this->signup_url( $matched_signup['attributes'] ?? [] );
        }
        $fingerprint = $this->fingerprint( $fingerprint_parts );

        // Change detection.
        if ( $existing_id && ! $force ) {
            if ( get_post_meta( $existing_id, '_pco_fingerprint', true ) === $fingerprint
                 && ! $this->timezone_changed( $existing_id ) ) {
                return 'noop';
            }
            if ( $this->keep_edits( $existing_id, $fingerprint ) ) return 'noop';
        }

        // Venue.
        $venue_id = 0;
        if ( $loc_id && isset( $included['Location'][ $loc_id ] ) ) {
            $venue_id = $this->get_or_create_venue( $included['Location'][ $loc_id ] );
        }

        // Registration match by event name.
        $reg_url   = esc_url_raw( $pco_url );
        $min_price = null;
        $max_price = null;
        $ticket_types = [];
        if ( $matched_signup ) {
            $sig_reg_url = $this->signup_url( $matched_signup['attributes'] ?? [] );
            if ( $sig_reg_url ) $reg_url = esc_url_raw( $sig_reg_url );

            $td = $this->fetch_ticket_data( (int) $matched_signup['id'] );
            $min_price    = $td['min_price'];
            $max_price    = $td['max_price'];
            $ticket_types = $td['types'];
        }

        $event_args = array_merge( [
            'post_title'   => $name,
            'post_content' => $description,
            'post_status'  => 'publish',
            'post_type'    => self::TEC_CPT,
            'EventAllDay'  => $all_day ? 'yes' : '',
            'EventURL'     => $reg_url,
        ], $this->date_args( $start_date, $end_date ) );

        if ( $venue_id ) $event_args['EventVenueID'] = $venue_id;

        [ $post_id, $action ] = $this->write_tec_event( $existing_id, $event_args, $instance_id );
        if ( is_wp_error( $post_id ) ) return $post_id;

        update_post_meta( $post_id, '_pco_event_id',          $event_id );
        update_post_meta( $post_id, '_pco_instance_id',       $instance_id );
        update_post_meta( $post_id, '_pco_updated_at',        $updated_at );
        update_post_meta( $post_id, '_pco_fingerprint',       $fingerprint );
        update_post_meta( $post_id, '_pco_synced',            time() );
        delete_post_meta( $post_id, '_pco_held' );
        update_post_meta( $post_id, '_pco_is_recurring',      $is_recurring ? 1 : 0 );
        update_post_meta( $post_id, '_pco_series_index',      $series_index );
        update_post_meta( $post_id, '_pco_registration_url',  $reg_url );
        update_post_meta( $post_id, '_pco_min_price',         $min_price );
        update_post_meta( $post_id, '_pco_max_price',         $max_price );
        update_post_meta( $post_id, '_pco_ticket_types',      wp_json_encode( $ticket_types ) );

        // Tag recurring instances with a shared hidden taxonomy term.
        if ( $is_recurring && $event_id ) {
            $this->tag_series( $post_id, $event_id, $name );
        }

        $this->maybe_sideload_image( $post_id, $name,
            CCTEC_Images::url_from_calendar_event( $event_attrs )
        );

        $note = $is_recurring ? " [series #{$series_index}]" : '';
        $this->log( 'info', "{$action} post {$post_id} ← instance {$instance_id} ({$name}){$note}." );
        return $action;
    }

    // ── Staff edits ───────────────────────────────────────────────────────────

    /**
     * Has anyone saved this event since a sync last wrote it? A sync stamps _pco_synced
     * after its own save, so any later save was made here.
     */
    public static function edited_here( int $post_id ): bool {
        $synced = (int) get_post_meta( $post_id, '_pco_synced', true );
        return $synced && (int) get_post_modified_time( 'U', true, $post_id ) > $synced;
    }

    /**
     * "Manual wins": leave an event alone once it has been edited here. Logged once for each
     * new Planning Center version, not at every sync.
     */
    private function keep_edits( int $post_id, string $fingerprint ): bool {
        if ( get_option( 'cctec_conflict_strategy', 'pco_wins' ) !== 'manual_wins' || ! self::edited_here( $post_id ) ) return false;
        if ( get_post_meta( $post_id, '_pco_held', true ) !== $fingerprint ) {
            update_post_meta( $post_id, '_pco_held', $fingerprint );
            $this->log( 'info', "Post {$post_id} was edited here, so Planning Center's newer version was not used (Manual wins)." );
        }
        return true;
    }

    /**
     * Replace one event with Planning Center's version, whatever was edited here: forget what
     * the last sync wrote, then sync. If Planning Center doesn't send the event, nothing changes
     * and it stays protected.
     */
    public function repull( int $post_id ): bool {
        $was = [];
        foreach ( [ '_pco_synced' => time(), '_pco_fingerprint' => '', '_pco_image_url' => '' ] as $key => $value ) {
            $was[ $key ] = get_post_meta( $post_id, $key, true );
            update_post_meta( $post_id, $key, $value );
        }
        CCTEC_Cache::flush_all();
        $this->run();
        if ( get_post_meta( $post_id, '_pco_fingerprint', true ) ) return true;
        foreach ( $was as $key => $value ) update_post_meta( $post_id, $key, $value );
        return false;
    }

    // ── Shared helpers ────────────────────────────────────────────────────────

    /**
     * Call tribe_create_event or tribe_update_event and return [post_id, action].
     * Returns [WP_Error, ''] on failure.
     */
    private function write_tec_event( int $existing_id, array $event_args, string $ref_id ): array {
        if ( $existing_id ) {
            $event_args['ID'] = $existing_id;
            $post_id = tribe_update_event( $existing_id, $event_args );
            $action  = 'updated';
        } else {
            $post_id = tribe_create_event( $event_args );
            $action  = 'created';
        }

        if ( is_wp_error( $post_id ) || ! $post_id ) {
            $verb = $existing_id ? 'update' : 'create';
            return [ new WP_Error( 'cctec_tec_write_fail', sprintf(
                'Failed to %s TEC event for PCO ref %s (%s, %s %s:%s %s).',
                $verb, $ref_id, $event_args['post_title'] ?? '',
                $event_args['EventStartDate'] ?? '', $event_args['EventStartHour'] ?? '',
                $event_args['EventStartMinute'] ?? '', $event_args['EventStartMeridian'] ?? ''
            ) ), '' ];
        }

        return [ (int) $post_id, $action ];
    }

    /**
     * Where a signup's Register button should go. PCO's new_registration_url
     * (correct field per the Registrations OpenAPI spec) is the form itself.
     */
    private function signup_url( array $attrs ): string {
        return $this->event_page_url(
            $attrs['new_registration_url'] ?? $attrs['registration_url'] ?? $attrs['public_url'] ?? ''
        );
    }

    /**
     * Church Center's form (…/registrations/events/123/reservations/new) sends
     * anyone signed out to a login screen; the event page shows the details
     * and its own Register button. Other URLs pass through unchanged.
     */
    private function event_page_url( string $url ): string {
        return (string) preg_replace( '#^(https://[^/]+/registrations/events/\d+)/reservations/new/?(?=$|[?\#])#', '$1', $url );
    }

    private function fingerprint( array $parts ): string {
        return md5( (string) wp_json_encode( $parts ) );
    }

    /**
     * Fetch selection_types for a signup and return normalised ticket data.
     * Always returns an array even on API error.
     */
    private function fetch_ticket_data( int $signup_id ): array {
        $types     = [];
        $min_price = null;
        $max_price = null;

        $body = $this->api->get_selection_types( $signup_id );
        if ( ! is_wp_error( $body ) ) {
            foreach ( $body['data'] ?? [] as $type ) {
                $ta  = $type['attributes'] ?? [];
                // Correct field per PCO Registrations OpenAPI spec: price_cents.
                $amt = isset( $ta['price_cents'] ) ? ( (float) $ta['price_cents'] ) / 100 : null;

                $types[] = [
                    'name'     => sanitize_text_field( $ta['name'] ?? '' ),
                    'price'    => $amt,
                    'capacity' => $ta['maximum_selection_count'] ?? null,
                ];

                if ( $amt !== null ) {
                    $min_price = $min_price === null ? $amt : min( $min_price, $amt );
                    $max_price = $max_price === null ? $amt : max( $max_price, $amt );
                }
            }
        }

        return [ 'types' => $types, 'min_price' => $min_price, 'max_price' => $max_price ];
    }

    /**
     * This plugin's event posts with a meta key (and value, when given), published ones
     * first and oldest first.
     *
     * Read straight from the database: The Events Calendar quietly narrows every event
     * query, get_posts() included, to dated events that haven't ended. A sync that asked
     * that way couldn't see its own past or undated events, and made new copies each time.
     *
     * @return int[]
     */
    private function event_ids( string $meta_key, ?string $value = null, bool $published_only = false ): array {
        global $wpdb;
        $statuses = $published_only ? "'publish'" : "'publish','draft','private','pending'";
        $sql      = $wpdb->prepare(
            "SELECT DISTINCT p.ID, p.post_status = 'publish' AS live FROM {$wpdb->posts} p
              INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
              WHERE p.post_type = %s AND p.post_status IN ( {$statuses} )",
            $meta_key,
            self::TEC_CPT
        );
        if ( null !== $value ) $sql .= $wpdb->prepare( ' AND m.meta_value = %s', $value );
        return array_map( 'intval', $wpdb->get_col( $sql . ' ORDER BY live DESC, p.ID ASC' ) );
    }

    /**
     * Find the WP post ID for a TEC event by a meta key/value pair.
     * Returns 0 if not found.
     */
    private function find_post_by_meta( string $meta_key, string $value ): int {
        return $value ? ( $this->event_ids( $meta_key, $value )[0] ?? 0 ) : 0;
    }

    /**
     * The parent Event's attributes for an instance: from the included data, or one API call.
     */
    private function event_attributes( array $instance ): array {
        $event_id = $instance['relationships']['event']['data']['id'] ?? '';
        $event    = $instance['_included']['Event'][ $event_id ] ?? null;
        if ( ! $event && $event_id ) {
            $body  = $this->api->get_event( $event_id );
            $event = is_wp_error( $body ) ? null : ( $body['data'] ?? null );
        }
        return $event['attributes'] ?? [];
    }

    /**
     * Trash events already on the site that Planning Center no longer lists in Church
     * Center. Runs even when "Delete Removed Events" is off: hiding is the church's choice.
     */
    private function trash_hidden( array $hidden_ids ): int {
        $trashed = 0;
        foreach ( array_unique( array_filter( $hidden_ids ) ) as $instance_id ) {
            foreach ( $this->event_ids( '_pco_instance_id', $instance_id ) as $post_id ) {
                wp_trash_post( $post_id );
                $this->log( 'info', "Trashed post {$post_id}: not listed in Church Center." );
                $trashed++;
            }
        }
        return $trashed;
    }

    /**
     * Versions up to 1.6.0 published another copy of an undated or past event at every sync.
     * Keep the original, which later syncs update, and move identical copies to the Trash.
     * One with a different title may be someone's own, so it stays. A site can have thousands:
     * a sync clears a few hundred, and the next one carries on.
     */
    private function trash_copies( string $meta_key, string $value ): int {
        if ( '' === $value || $this->copies_trashed >= 300 ) return 0;
        $ids     = $this->event_ids( $meta_key, $value, true );
        $title   = fn( int $id ) => html_entity_decode( (string) get_post_field( 'post_title', $id ), ENT_QUOTES );
        $keep    = array_shift( $ids );
        $trashed = 0;
        foreach ( $ids as $post_id ) {
            if ( $this->copies_trashed >= 300 ) break;
            if ( $title( $post_id ) !== $title( $keep ) ) continue;
            wp_trash_post( $post_id );
            $this->copies_trashed++;
            $trashed++;
        }
        if ( $trashed ) $this->log( 'info', "Trashed {$trashed} extra copies of post {$keep}." );
        return $trashed;
    }

    private function has_ended( int $post_id ): bool {
        $end = (string) get_post_meta( $post_id, '_EventEndDateUTC', true );
        return '' !== $end && $end < gmdate( 'Y-m-d H:i:s' );
    }

    /**
     * Take a signup's event off the site when the church hasn't chosen it, and every extra copy
     * of it (versions up to 1.6.0 could make many). Drafts stay put.
     */
    private function trash_unchosen( string $signup_id ): int {
        if ( '' === $signup_id ) return 0;
        $ids = $this->event_ids( '_pco_signup_id', 'signup_' . $signup_id, true );
        foreach ( $ids as $post_id ) {
            wp_trash_post( $post_id );
            $this->log( 'info', "Trashed post {$post_id}: signup {$signup_id} isn't chosen under Public Signups." );
        }
        return count( $ids );
    }

    /**
     * "Delete Removed Events": trash this plugin's events whose $meta_key value is no longer
     * in $live_ids. Past events stay as the church's archive.
     *
     * An empty reply is more likely a mistake (lost access, say) than a church clearing its
     * whole calendar, so it never removes EMPTY_LIMIT events or more: a notice asks instead.
     */
    private function delete_stale( array $live_ids, string $meta_key, bool $empty_reply, array &$stats ): void {
        $stale = [];
        if ( get_option( 'cctec_delete_removed', '1' ) === '1' ) {
            foreach ( $this->event_ids( $meta_key ) as $post_id ) {
                $stored = get_post_meta( $post_id, $meta_key, true );
                if ( $stored && ! in_array( $stored, $live_ids, true ) && ! $this->has_ended( $post_id ) ) $stale[ $post_id ] = $stored;
            }
        }

        if ( $empty_reply && count( $stale ) >= self::EMPTY_LIMIT ) {
            update_option( 'cctec_empty_reply', count( $stale ) );
            $this->log( 'error', sprintf( 'Planning Center sent back nothing, so %d upcoming events were left alone.', count( $stale ) ) );
            $stats['errors']++;
            return;
        }
        delete_option( 'cctec_empty_reply' );

        foreach ( $stale as $post_id => $stored ) {
            wp_trash_post( $post_id );
            $this->log( 'info', "Trashed post {$post_id} ({$meta_key}={$stored} no longer in PCO feed)." );
            $stats['deleted']++;
        }
    }

    /**
     * Conditionally sideload image; respects the sideload_images setting.
     */
    private function maybe_sideload_image( int $post_id, string $title, string $image_url ): void {
        if ( get_option( 'cctec_sideload_images', '1' ) !== '1' ) return;
        if ( ! $image_url ) return;
        CCTEC_Images::maybe_sideload( $post_id, $image_url, $title );
    }

    /**
     * Tag an event post with a shared hidden series term.
     */
    private function tag_series( int $post_id, string $event_id, string $name ): void {
        $slug = 'pco-series-' . $event_id;
        $term = get_term_by( 'slug', $slug, self::SERIES_TAXONOMY );
        if ( ! $term ) {
            $ins = wp_insert_term( $name . ' (Series)', self::SERIES_TAXONOMY, [ 'slug' => $slug ] );
            $term_id = is_wp_error( $ins ) ? 0 : $ins['term_id'];
        } else {
            $term_id = $term->term_id;
        }
        if ( $term_id ) {
            wp_set_object_terms( $post_id, $term_id, self::SERIES_TAXONOMY );
        }
    }

    // ── Venue ─────────────────────────────────────────────────────────────────

    private function get_or_create_venue( array $location_resource ): int {
        return $this->get_or_create_venue_from_attrs(
            $location_resource['id'] ?? '',
            $location_resource['attributes'] ?? []
        );
    }

    private function get_or_create_venue_from_attrs( string $loc_id, array $attrs ): int {
        $name = sanitize_text_field( $attrs['name'] ?? '' );
        if ( ! $name ) return 0;

        if ( $loc_id ) {
            $existing = get_posts( [
                'post_type'     => 'tribe_venue',
                'numberposts'   => 1,
                'fields'        => 'ids',
                'no_found_rows' => true,
                'meta_query'    => [ [ 'key' => '_pco_location_id', 'value' => $loc_id ] ],
            ] );
            if ( $existing ) return (int) $existing[0];
        }

        $venue_id = tribe_create_venue( [
            'Venue'   => $name,
            'Address' => sanitize_text_field( $attrs['address'] ?? $attrs['street']  ?? '' ),
            'City'    => sanitize_text_field( $attrs['city']    ?? '' ),
            'State'   => sanitize_text_field( $attrs['state']   ?? '' ),
            'Zip'     => sanitize_text_field( $attrs['zip']     ?? '' ),
            'Country' => sanitize_text_field( $attrs['country'] ?? '' ),
        ] );

        if ( $venue_id && ! is_wp_error( $venue_id ) ) {
            if ( $loc_id ) update_post_meta( $venue_id, '_pco_location_id', $loc_id );
            $this->log( 'info', "Created venue {$venue_id} — {$name}." );
            return (int) $venue_id;
        }

        return 0;
    }

    // ── Date helpers ──────────────────────────────────────────────────────────

    /**
     * Convert a PCO ISO8601 UTC datetime to Y-m-d H:i:s in the site timezone.
     */
    private function iso_to_local( string $iso ): string {
        if ( ! $iso ) return '';
        try {
            $dt = new DateTimeImmutable( $iso, new DateTimeZone( 'UTC' ) );
            return $dt->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
        } catch ( Exception ) {
            return '';
        }
    }

    /**
     * Build the complete set of date/time args that tribe_create_event() needs.
     * Without the split Hour/Minute/Meridian fields, TEC silently drops the time.
     * Hours must be 12-hour ('g') because a Meridian is sent: TEC rejects
     * hour 0 + 'am', which is how every PCO all-day event starts.
     */
    private function date_args( string $start, string $end ): array {
        if ( ! $start ) return [];
        $end = $end ?: $start;
        try {
            $tz  = wp_timezone();
            $s   = new DateTimeImmutable( $start, $tz );
            $e   = new DateTimeImmutable( $end,   $tz );
        } catch ( Exception ) {
            return [];
        }
        return [
            'EventStartDate'     => $s->format( 'Y-m-d' ),
            'EventStartHour'     => $s->format( 'g' ),
            'EventStartMinute'   => $s->format( 'i' ),
            'EventStartMeridian' => $s->format( 'a' ),
            'EventEndDate'       => $e->format( 'Y-m-d' ),
            'EventEndHour'       => $e->format( 'g' ),
            'EventEndMinute'     => $e->format( 'i' ),
            'EventEndMeridian'   => $e->format( 'a' ),
            'EventTimezone'      => $this->site_timezone(),
        ];
    }

    /**
     * The site timezone as TEC stores it on an event: 'America/New_York', or
     * 'UTC+0' when Settings → General is set to an offset rather than a city.
     */
    private function site_timezone(): string {
        return class_exists( 'Tribe__Events__Timezones' )
            ? Tribe__Events__Timezones::wp_timezone_string()
            : wp_timezone_string();
    }

    /**
     * Times are written as site-local wall-clock, so correcting the site
     * timezone must rewrite synced events even though nothing changed in PCO.
     */
    private function timezone_changed( int $post_id ): bool {
        $stored = get_post_meta( $post_id, '_EventTimezone', true );
        return $stored && $stored !== $this->site_timezone();
    }

    // ── Cron ──────────────────────────────────────────────────────────────────

    public function reschedule_cron( $old, $new ): void {
        $ts = wp_next_scheduled( 'cctec_scheduled_sync' );
        if ( $ts ) wp_unschedule_event( $ts, 'cctec_scheduled_sync' );
        if ( $new ) wp_schedule_event( time() + 60, $new, 'cctec_scheduled_sync' );
    }

    // ── Stats tally ───────────────────────────────────────────────────────────

    private function tally( $result, array &$stats ): void {
        if ( is_wp_error( $result ) ) {
            $stats['errors']++;
            $this->log( 'error', $result->get_error_message() );
        } elseif ( $result === 'created' ) {
            $stats['created']++;
        } elseif ( $result === 'updated' ) {
            $stats['updated']++;
        }
        // 'noop' — skip silently
    }

    // ── Log ───────────────────────────────────────────────────────────────────

    public function log( string $level, string $msg ): void {
        $log   = json_decode( (string) get_option( self::LOG_OPTION, '[]' ), true ) ?: [];
        $log[] = [ 'ts' => current_time( 'mysql' ), 'level' => $level, 'msg' => $msg ];
        if ( count( $log ) > self::LOG_MAX_LINES ) {
            $log = array_slice( $log, -self::LOG_MAX_LINES );
        }
        update_option( self::LOG_OPTION, wp_json_encode( $log ), false );
    }

    public static function get_log(): array {
        return json_decode( (string) get_option( self::LOG_OPTION, '[]' ), true ) ?: [];
    }

    public static function clear_log(): void {
        update_option( self::LOG_OPTION, '[]', false );
    }
}
