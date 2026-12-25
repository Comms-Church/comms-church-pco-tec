<?php
/**
 * CCTEC_Images
 *
 * Pulls event images from PCO and stores them as WordPress featured images.
 *
 * Flow
 * ─────
 * After a successful upsert, CCTEC_Sync calls CCTEC_Images::maybe_sideload().
 * That method compares the photo in the incoming URL (see source()) with the one in
 * _pco_image_url meta: a signed link changes with time while the photo doesn't.
 * If it's the same, it returns immediately — no HTTP request, no write. If it has
 * changed, it downloads the photo, sets the featured image, and records the new
 * URL. The old attachment (if we created it and no other event uses it) is deleted
 * AFTER the new one succeeds — so a failed download never wipes the existing image,
 * and the next sync tries again. Every date of a repeating event shares one copy.
 *
 * PCO image fields
 * ─────────────────
 *  Calendar events  → attributes.image_url
 *  Signup resources → attributes.logo.{original|large|medium|thumb}
 *                   → attributes.logo_url (fallback)
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CCTEC_Images {

    /** Photos that wouldn't download, so the other dates of the same event don't each try again. */
    private static array $failed = [];

    /**
     * Make $image_url the featured image of $post_id, only if changed.
     *
     * @param int     $post_id
     * @param ?string $image_url  Remote URL from PCO. '' when the event has no photo there now,
     *                            null when PCO didn't say.
     * @param string  $title      Used as attachment title + alt text.
     * @param bool    $force      Replace a photo chosen in WordPress too.
     * @return bool  True if the event has a new photo.
     */
    public static function maybe_sideload( int $post_id, ?string $image_url, string $title = '', bool $force = false ): bool {
        if ( null === $image_url ) return false;

        $old_id = (int) get_post_meta( $post_id, '_pco_image_attachment_id', true );
        if ( '' === $image_url ) {
            // Taken off in Planning Center, so take our copy off here. One chosen here stays.
            if ( $old_id && (int) get_post_thumbnail_id( $post_id ) === $old_id ) {
                delete_post_thumbnail( $post_id );
                delete_post_meta( $post_id, '_pco_image_url' );
                delete_post_meta( $post_id, '_pco_image_attachment_id' );
                self::delete_unused( $old_id );
            } elseif ( '' === get_post_meta( $post_id, '_pco_image_url', true ) ) {
                delete_post_meta( $post_id, '_pco_image_url' ); // repull()'s blank: a photo chosen here later stays
            }
            return false;
        }

        $source = self::source( $image_url );
        if ( ! $force && self::source( (string) get_post_meta( $post_id, '_pco_image_url', true ) ) === $source ) return false;

        // A photo someone chose here, on an event that never had one from Planning Center.
        if ( ! $force && has_post_thumbnail( $post_id ) && ! metadata_exists( 'post', $post_id, '_pco_image_url' ) ) return false;

        $new_id = self::find( $source ) ?: self::download( $image_url, $source, $post_id, $title );
        if ( ! $new_id ) return false;

        set_post_thumbnail( $post_id, $new_id );
        update_post_meta( $post_id, '_pco_image_url',           $image_url );
        update_post_meta( $post_id, '_pco_image_attachment_id', $new_id );

        // Now it's safe to remove the old attachment we created.
        if ( $old_id && $old_id !== $new_id ) self::delete_unused( $old_id );
        return true;
    }

    /**
     * Which photo a link is for, whatever its signature and expiry date. Planning Center serves
     * every photo from one address (/v1/transform?…&key=uploads/…), so there the key tells them apart.
     */
    private static function source( string $image_url ): string {
        wp_parse_str( (string) wp_parse_url( $image_url, PHP_URL_QUERY ), $query );
        $key = $query['key'] ?? '';
        return strtok( $image_url, '?' ) . ( is_string( $key ) && '' !== $key ? '?key=' . rawurlencode( $key ) : '' );
    }

    /** A photo already downloaded for another date or event. */
    private static function find( string $source ): int {
        return (int) ( get_posts( [
            'post_type'     => 'attachment',
            'post_status'   => 'inherit',
            'numberposts'   => 1,
            'fields'        => 'ids',
            'no_found_rows' => true,
            'meta_query'    => [ [ 'key' => '_pco_image_source', 'value' => $source ] ],
        ] )[0] ?? 0 );
    }

    /**
     * Download a photo into the media library. Not media_sideload_image(), which refuses a
     * link that doesn't end in .jpg or the like.
     */
    private static function download( string $image_url, string $source, int $post_id, string $title ): int {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        if ( isset( self::$failed[ $source ] ) ) return 0;

        $file = download_url( $image_url, 30 );
        $id   = $file;
        if ( ! is_wp_error( $file ) ) {
            $types = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp' ];
            $ext   = $types[ (string) wp_get_image_mime( $file ) ] ?? '';
            $name  = sanitize_file_name( sanitize_title( $title ) ) ?: 'event';
            $id    = $ext
                ? media_handle_sideload( [ 'name' => "{$name}.{$ext}", 'tmp_name' => $file ], $post_id, $title )
                : new WP_Error( 'cctec_not_an_image', 'not a picture WordPress can use' );
            if ( is_wp_error( $id ) ) wp_delete_file( $file );
        }

        if ( is_wp_error( $id ) ) {
            self::$failed[ $source ] = true;
            error_log( sprintf( 'CCTEC_Images: download failed for post %d (%s) — %s', $post_id, $source, $id->get_error_message() ) );
            return 0;
        }

        // Mark this attachment as plugin-owned so future syncs can share it and clean it up.
        update_post_meta( $id, '_pco_sideloaded', '1' );
        update_post_meta( $id, '_pco_image_source', $source );
        return (int) $id;
    }

    /** Delete a photo this plugin downloaded, unless something still shows it. */
    private static function delete_unused( int $attachment_id ): void {
        global $wpdb;
        if ( ! get_post_meta( $attachment_id, '_pco_sideloaded', true ) ) return;
        $used = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1", (string) $attachment_id
        ) );
        if ( ! $used ) wp_delete_attachment( $attachment_id, true );
    }

    /**
     * The photo of a PCO Calendar event.
     *
     * @param array $event_attrs  attributes from a Calendar /events resource.
     * @return ?string  URL, '' when it has none, null when PCO didn't say.
     */
    public static function url_from_calendar_event( array $event_attrs ): ?string {
        return array_key_exists( 'image_url', $event_attrs ) ? (string) $event_attrs['image_url'] : null;
    }

    /**
     * Extract the best image URL from a PCO Registrations signup attributes array.
     *
     * @param array $signup_attrs  attributes from a Registrations /signups resource.
     * @return ?string  URL, '' when it has none, null when PCO didn't say.
     */
    public static function url_from_signup( array $signup_attrs ): ?string {
        $logo = $signup_attrs['logo'] ?? null;
        if ( is_array( $logo ) ) {
            foreach ( [ 'original', 'large', 'medium', 'thumb' ] as $size ) {
                if ( ! empty( $logo[ $size ] ) ) return (string) $logo[ $size ];
            }
        }
        return array_key_exists( 'logo_url', $signup_attrs ) ? (string) $signup_attrs['logo_url'] : null;
    }
}
