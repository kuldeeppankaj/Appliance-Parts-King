<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports;

defined( 'ABSPATH' ) || exit;

final class FileValidator {

    const ALLOWED_EXTENSIONS = [ 'csv', 'txt', 'tsv', 'psv' ];

    public static function validate_headers( array $headers, $import_type ) {
        if ( ! FieldMap::has( $headers, 'sku' ) ) {
            throw new \RuntimeException( __( 'File must contain a SKU column (e.g. SKU, PART, or ITEM_NUMBER).', 'msupply-commerce-engine' ) );
        }
        // All other columns are optional and stored opportunistically into msce_parts.
        return true;
    }

    public static function validate_extension( $filename, ?array $allowed = null ) {
        if ( $allowed === null ) {
            $allowed = self::allowed_extensions();
        }
        $ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        if ( ! in_array( $ext, $allowed, true ) ) {
            throw new \RuntimeException( sprintf(
                /* translators: 1: extension, 2: comma list of allowed extensions. */
                __( 'Unsupported file type ".%1$s". Allowed: %2$s', 'msupply-commerce-engine' ),
                $ext,
                implode( ', ', $allowed )
            ) );
        }
        return $ext;
    }

    public static function allowed_extensions() {
        $cfg  = get_option( 'msce_settings_import', [] );
        $raw  = isset( $cfg['allowed_types'] ) ? $cfg['allowed_types'] : '';
        $list = array_filter( array_map( 'trim', explode( ',', strtolower( $raw ) ) ) );
        return empty( $list ) ? self::ALLOWED_EXTENSIONS : $list;
    }

    public static function file_size_limit_mb() {
        $cfg = get_option( 'msce_settings_import', [] );
        return isset( $cfg['max_file_size'] ) ? (int) $cfg['max_file_size'] : 256;
    }

    public static function checksum( $path ) {
        return hash_file( 'sha256', $path );
    }
}
