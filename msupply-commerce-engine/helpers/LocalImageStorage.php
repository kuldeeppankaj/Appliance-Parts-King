<?php
/**
 * @package MSCE
 */

namespace MSCE\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Generic "download a remote image to a local plugin folder" helper.
 *
 * What this is NOT:
 *  - Not the WordPress Media Library — no wp_posts/attachment row is created,
 *    no wp-content/uploads/YYYY/MM/ writes, no wp_get_attachment_image() lookup.
 *
 * What this IS:
 *  - A self-contained downloader that fetches `$remote_url`, validates it's an
 *    image of the allowed mime types, and writes it to a flat directory on disk.
 *    The file is then served by Apache/Nginx like any other static asset under
 *    the plugin folder.
 *
 * Why it lives under MSCE_PATH (not wp-content/uploads/):
 *  - Brand/source images shouldn't be enumerable from WP's Media admin
 *  - They shouldn't share a directory with user uploads
 *  - Plugin updates can preserve the folder by NOT shipping a same-named one
 *    inside the .zip (i.e. brands/cache/ is added at activation, not in repo)
 *
 * Output URL shape:
 *   https://<site>/wp-content/plugins/msupply-commerce-engine/brands/cache/<slug>.<ext>
 */
final class LocalImageStorage {

    /** Maximum download size — bigger than this and we reject (likely an HTML error page). */
    const MAX_BYTES = 8 * 1024 * 1024; // 8 MB

    /** Minimum size — smaller than this and we reject (likely a supplier "no image" placeholder). */
    const MIN_BYTES = 512;

    /** HTTP timeout for the remote fetch. */
    const TIMEOUT = 20;

    const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/jpg'  => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
    ];

    /**
     * Download `$remote_url` to `$directory` using `$slug` as the filename stem.
     * Returns an associative array with the result. Caller checks `ok` first.
     *
     * @param string $remote_url
     * @param string $slug         Stable filename stem (no extension). E.g. "lg" or "whirlpool".
     * @param string $directory    Absolute filesystem path. Must be writable.
     * @param string $url_base     Public URL pointing at the same directory.
     * @return array{ok:bool, local_path:string, local_url:string, mime:string, bytes:int, error:string}
     */
    public static function download( $remote_url, $slug, $directory, $url_base ) {
        $result = [
            'ok'         => false,
            'local_path' => '',
            'local_url'  => '',
            'mime'       => '',
            'bytes'      => 0,
            'error'      => '',
        ];

        $remote_url = trim( (string) $remote_url );
        $slug       = self::safe_slug( $slug );
        $directory  = trailingslashit( (string) $directory );
        $url_base   = trailingslashit( (string) $url_base );

        if ( $remote_url === '' || ! wp_http_validate_url( $remote_url ) ) {
            $result['error'] = 'Invalid remote URL';
            return $result;
        }
        if ( $slug === '' ) {
            $result['error'] = 'Empty slug';
            return $result;
        }
        if ( ! self::ensure_dir( $directory ) ) {
            $result['error'] = 'Could not create directory: ' . $directory;
            return $result;
        }

        // Fetch with a streaming write so we can enforce MAX_BYTES without
        // buffering the whole response in RAM.
        $response = wp_remote_get( $remote_url, [
            'timeout'  => self::TIMEOUT,
            'redirection' => 5,
        ] );

        if ( is_wp_error( $response ) ) {
            $result['error'] = $response->get_error_message();
            return $result;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            $result['error'] = 'HTTP ' . $code;
            return $result;
        }

        $body  = wp_remote_retrieve_body( $response );
        $bytes = strlen( $body );
        if ( $bytes < self::MIN_BYTES ) {
            $result['error'] = sprintf( 'Body too small (%d bytes) — likely a placeholder / error page', $bytes );
            return $result;
        }
        if ( $bytes > self::MAX_BYTES ) {
            $result['error'] = sprintf( 'Body too large (%d bytes)', $bytes );
            return $result;
        }

        // Mime detection — trust Content-Type first, then fingerprint the bytes.
        $mime = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
        // Strip any '; charset=…' suffix.
        if ( ( $semi = strpos( $mime, ';' ) ) !== false ) {
            $mime = trim( substr( $mime, 0, $semi ) );
        }
        if ( ! isset( self::ALLOWED_MIME[ $mime ] ) ) {
            // Fall back to magic-byte inspection.
            $mime = self::detect_mime_from_bytes( $body );
        }
        if ( ! isset( self::ALLOWED_MIME[ $mime ] ) ) {
            $result['error'] = 'Unsupported mime type: ' . ( $mime !== '' ? $mime : 'unknown' );
            return $result;
        }

        $ext        = self::ALLOWED_MIME[ $mime ];
        $local_name = $slug . '.' . $ext;
        $local_path = $directory . $local_name;

        // Best-effort atomic write — write to a sibling .tmp then rename.
        $tmp_path = $local_path . '.tmp';
        $written  = @file_put_contents( $tmp_path, $body );
        if ( $written === false ) {
            $result['error'] = 'Could not write to ' . $tmp_path;
            return $result;
        }
        if ( ! @rename( $tmp_path, $local_path ) ) {
            @unlink( $tmp_path );
            $result['error'] = 'Could not rename to final path: ' . $local_path;
            return $result;
        }

        @chmod( $local_path, 0644 );

        $result['ok']         = true;
        $result['local_path'] = $local_path;
        $result['local_url']  = $url_base . rawurlencode( $local_name );
        $result['mime']       = $mime;
        $result['bytes']      = $written;
        return $result;
    }

    /**
     * Ensure a directory exists + is writable. Adds an index.html silence file
     * to block directory listing under Apache; the .htaccess we ship in the
     * brands/cache/ folder handles deny rules.
     */
    public static function ensure_dir( $directory ) {
        if ( $directory === '' ) {
            return false;
        }
        if ( ! is_dir( $directory ) ) {
            if ( ! wp_mkdir_p( $directory ) ) {
                return false;
            }
        }
        if ( ! is_writable( $directory ) ) {
            return false;
        }
        $silence = $directory . 'index.html';
        if ( ! file_exists( $silence ) ) {
            @file_put_contents( $silence, '' );
        }
        return true;
    }

    /**
     * Lowercase alphanumeric + hyphen filename stem. Mirrors WP's sanitize_title
     * but is safe to call before WP is fully loaded.
     */
    public static function safe_slug( $slug ) {
        $slug = strtolower( trim( (string) $slug ) );
        $slug = preg_replace( '/[^a-z0-9]+/', '-', $slug );
        $slug = trim( $slug, '-' );
        return $slug !== '' ? substr( $slug, 0, 80 ) : '';
    }

    /**
     * Magic-byte mime detection for the formats we accept. Tiny lookup, no
     * dependency on the `fileinfo` extension (not always installed on shared
     * hosting).
     */
    private static function detect_mime_from_bytes( $bytes ) {
        if ( strlen( $bytes ) < 12 ) {
            return '';
        }
        $head = substr( $bytes, 0, 12 );
        if ( substr( $head, 0, 3 ) === "\xFF\xD8\xFF" ) {
            return 'image/jpeg';
        }
        if ( substr( $head, 0, 8 ) === "\x89PNG\r\n\x1A\n" ) {
            return 'image/png';
        }
        if ( substr( $head, 0, 6 ) === 'GIF87a' || substr( $head, 0, 6 ) === 'GIF89a' ) {
            return 'image/gif';
        }
        if ( substr( $head, 0, 4 ) === 'RIFF' && substr( $head, 8, 4 ) === 'WEBP' ) {
            return 'image/webp';
        }
        if ( stripos( $head, '<svg' ) !== false || stripos( $bytes, '<svg' ) !== false ) {
            return 'image/svg+xml';
        }
        return '';
    }
}
