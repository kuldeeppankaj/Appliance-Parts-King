<?php
/**
 * @package MSCE
 */

namespace MSCE\Database;

defined( 'ABSPATH' ) || exit;

final class Installer {

    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        foreach ( Schema::definitions() as $sql ) {
            dbDelta( $sql );
        }

        // Drop any tables that have been removed in later versions.
        foreach ( Schema::DEPRECATED_TABLES as $key ) {
            $table = $wpdb->prefix . MSCE_TABLE_PREFIX . $key;
            $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
        }

        update_option( 'msce_db_version', MSCE_DB_VERSION );

        if ( ! get_option( 'msce_installed_at' ) ) {
            update_option( 'msce_installed_at', current_time( 'mysql', true ) );
        }
    }

    public static function maybe_upgrade() {
        $installed = get_option( 'msce_db_version' );
        if ( $installed !== MSCE_DB_VERSION ) {
            self::install();
        }
    }

    /**
     * Quick verifier — returns the list of expected tables that are missing.
     *
     * @return string[] Logical keys of missing tables.
     */
    public static function missing_tables() {
        global $wpdb;
        $missing = [];
        foreach ( Schema::TABLES as $key ) {
            $name  = Schema::table_name( $key );
            $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) );
            if ( $found !== $name ) {
                $missing[] = $key;
            }
        }
        return $missing;
    }
}
