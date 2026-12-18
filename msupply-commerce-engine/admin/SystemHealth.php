<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin;

use MSCE\Database\Installer;
use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class SystemHealth {

    const MIN_MYSQL_VERSION  = '5.7';
    const MIN_MEMORY_MB      = 256;
    const MIN_EXECUTION_TIME = 120;

    const REQUIRED_EXTENSIONS = [
        'mbstring',
        'json',
        'curl',
        'mysqli',
        'zip',
        'fileinfo',
        'gd',
        'openssl',
        'xml',
        'intl',
    ];

    public static function render() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'msupply-commerce-engine' ) );
        }

        $checks = self::run();
        include MSCE_PATH . 'templates/admin/system-health.php';
    }

    /**
     * Run every health check and return a flat array.
     *
     * @return array<string,array{status:string,label:string,current:mixed,required:mixed,details:string}>
     */
    public static function run() {
        return [
            'php_version'    => self::check_php(),
            'mysql_version'  => self::check_mysql(),
            'wp_version'     => self::check_wordpress(),
            'woocommerce'    => self::check_woocommerce(),
            'hpos'           => self::check_hpos(),
            'memory'         => self::check_memory(),
            'execution_time' => self::check_execution_time(),
            'extensions'     => self::check_extensions(),
            'rest_api'       => self::check_rest_api(),
            'uploads'        => self::check_uploads(),
            'db_health'      => self::db_health(),
            'catalogue'      => self::check_catalogue(),
        ];
    }

    public static function check_php() {
        $current = PHP_VERSION;
        $ok      = version_compare( $current, MSCE_MIN_PHP, '>=' );
        return self::result(
            $ok ? 'pass' : 'fail',
            __( 'PHP version', 'msupply-commerce-engine' ),
            $current,
            '>= ' . MSCE_MIN_PHP,
            $ok ? '' : __( 'Upgrade PHP to a supported version.', 'msupply-commerce-engine' )
        );
    }

    public static function check_mysql() {
        global $wpdb;
        $current = $wpdb->db_version();
        $ok      = version_compare( $current, self::MIN_MYSQL_VERSION, '>=' );
        return self::result(
            $ok ? 'pass' : 'fail',
            __( 'MySQL version', 'msupply-commerce-engine' ),
            $current,
            '>= ' . self::MIN_MYSQL_VERSION
        );
    }

    public static function check_wordpress() {
        global $wp_version;
        $ok = version_compare( $wp_version, MSCE_MIN_WP, '>=' );
        return self::result(
            $ok ? 'pass' : 'fail',
            __( 'WordPress version', 'msupply-commerce-engine' ),
            $wp_version,
            '>= ' . MSCE_MIN_WP
        );
    }

    public static function check_woocommerce() {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return self::result(
                'fail',
                __( 'WooCommerce', 'msupply-commerce-engine' ),
                __( 'Not installed', 'msupply-commerce-engine' ),
                '>= ' . MSCE_MIN_WC,
                __( 'Install and activate WooCommerce.', 'msupply-commerce-engine' )
            );
        }
        $current = WC()->version;
        $ok      = version_compare( $current, MSCE_MIN_WC, '>=' );
        return self::result(
            $ok ? 'pass' : 'fail',
            __( 'WooCommerce', 'msupply-commerce-engine' ),
            $current,
            '>= ' . MSCE_MIN_WC
        );
    }

    public static function check_hpos() {
        if ( ! class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
            return self::result(
                'warn',
                __( 'HPOS (Custom Order Tables)', 'msupply-commerce-engine' ),
                __( 'Unavailable', 'msupply-commerce-engine' ),
                __( 'Enabled', 'msupply-commerce-engine' ),
                __( 'WooCommerce too old to expose HPOS.', 'msupply-commerce-engine' )
            );
        }
        $enabled = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        return self::result(
            $enabled ? 'pass' : 'warn',
            __( 'HPOS (Custom Order Tables)', 'msupply-commerce-engine' ),
            $enabled ? __( 'Enabled', 'msupply-commerce-engine' ) : __( 'Disabled', 'msupply-commerce-engine' ),
            __( 'Enabled', 'msupply-commerce-engine' ),
            $enabled ? '' : __( 'Enable HPOS for better performance on large order volume.', 'msupply-commerce-engine' )
        );
    }

    public static function check_memory() {
        $raw   = ini_get( 'memory_limit' );
        $bytes = wp_convert_hr_to_bytes( $raw );
        $mb    = $bytes / 1024 / 1024;
        if ( $bytes === -1 || $mb >= self::MIN_MEMORY_MB ) {
            return self::result(
                'pass',
                __( 'PHP memory limit', 'msupply-commerce-engine' ),
                $raw,
                '>= ' . self::MIN_MEMORY_MB . 'M'
            );
        }
        return self::result(
            'fail',
            __( 'PHP memory limit', 'msupply-commerce-engine' ),
            $raw,
            '>= ' . self::MIN_MEMORY_MB . 'M',
            __( 'Increase memory_limit in php.ini or wp-config.php.', 'msupply-commerce-engine' )
        );
    }

    public static function check_execution_time() {
        $t = (int) ini_get( 'max_execution_time' );
        if ( $t === 0 || $t >= self::MIN_EXECUTION_TIME ) {
            return self::result(
                'pass',
                __( 'PHP max_execution_time', 'msupply-commerce-engine' ),
                $t === 0 ? __( 'unlimited', 'msupply-commerce-engine' ) : $t . 's',
                '>= ' . self::MIN_EXECUTION_TIME . 's'
            );
        }
        return self::result(
            'warn',
            __( 'PHP max_execution_time', 'msupply-commerce-engine' ),
            $t . 's',
            '>= ' . self::MIN_EXECUTION_TIME . 's',
            __( 'Large imports may time out — increase the limit or rely on CLI/queue processing.', 'msupply-commerce-engine' )
        );
    }

    public static function check_extensions() {
        $missing = [];
        foreach ( self::REQUIRED_EXTENSIONS as $ext ) {
            if ( ! extension_loaded( $ext ) ) {
                $missing[] = $ext;
            }
        }
        if ( empty( $missing ) ) {
            return self::result(
                'pass',
                __( 'PHP extensions', 'msupply-commerce-engine' ),
                implode( ', ', self::REQUIRED_EXTENSIONS ),
                implode( ', ', self::REQUIRED_EXTENSIONS )
            );
        }
        return self::result(
            'fail',
            __( 'PHP extensions', 'msupply-commerce-engine' ),
            __( 'Missing: ', 'msupply-commerce-engine' ) . implode( ', ', $missing ),
            implode( ', ', self::REQUIRED_EXTENSIONS ),
            __( 'Install the missing PHP extensions.', 'msupply-commerce-engine' )
        );
    }

    public static function check_rest_api() {
        $url      = rest_url();
        $response = wp_remote_get( $url, [ 'timeout' => 8, 'sslverify' => false ] );

        if ( is_wp_error( $response ) ) {
            return self::result(
                'fail',
                __( 'WP REST API', 'msupply-commerce-engine' ),
                $response->get_error_message(),
                __( 'Reachable', 'msupply-commerce-engine' )
            );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code >= 200 && $code < 400 ) {
            return self::result(
                'pass',
                __( 'WP REST API', 'msupply-commerce-engine' ),
                'HTTP ' . $code,
                __( 'Reachable', 'msupply-commerce-engine' )
            );
        }
        return self::result(
            'warn',
            __( 'WP REST API', 'msupply-commerce-engine' ),
            'HTTP ' . $code,
            __( 'Reachable', 'msupply-commerce-engine' )
        );
    }

    public static function check_uploads() {
        $dir = wp_upload_dir();
        if ( ! empty( $dir['error'] ) ) {
            return self::result(
                'fail',
                __( 'Uploads directory', 'msupply-commerce-engine' ),
                $dir['error'],
                __( 'Writable', 'msupply-commerce-engine' )
            );
        }
        if ( ! wp_is_writable( $dir['basedir'] ) ) {
            return self::result(
                'fail',
                __( 'Uploads directory', 'msupply-commerce-engine' ),
                __( 'Not writable', 'msupply-commerce-engine' ),
                __( 'Writable', 'msupply-commerce-engine' ),
                $dir['basedir']
            );
        }
        return self::result(
            'pass',
            __( 'Uploads directory', 'msupply-commerce-engine' ),
            __( 'Writable', 'msupply-commerce-engine' ),
            __( 'Writable', 'msupply-commerce-engine' ),
            $dir['basedir']
        );
    }

    public static function db_health() {
        $missing = Installer::missing_tables();
        $total   = count( Schema::TABLES );
        if ( empty( $missing ) ) {
            return self::result(
                'pass',
                __( 'Plugin tables', 'msupply-commerce-engine' ),
                $total . ' / ' . $total,
                $total . ' tables'
            );
        }
        return self::result(
            'fail',
            __( 'Plugin tables', 'msupply-commerce-engine' ),
            __( 'Missing: ', 'msupply-commerce-engine' ) . implode( ', ', $missing ),
            $total . ' tables',
            __( 'Re-activate the plugin to install missing tables.', 'msupply-commerce-engine' )
        );
    }

    /** Catalogue shop at a glance (cheap: no heavy queries; `wp msce catalog verify` does the deep check). */
    public static function check_catalogue() {
        $label = __( 'Catalogue shop', 'msupply-commerce-engine' );
        $st    = \MSCE\Catalog\CatalogBuilder::state();
        $set   = \MSCE\Catalog\CatalogBuilder::settings();
        $on    = ! empty( $set['storefront_enabled'] );
        $cur   = strtoupper( $st['status'] ) . ' / ' . ( $on ? 'storefront ON' : 'storefront OFF' );
        if ( $st['status'] === 'failed' ) {
            return self::result( 'fail', $label, $cur, 'completed', (string) $st['error'] . ' - ' . __( 'Rebuild: Settings → Catalogue, or wp msce catalog build.', 'msupply-commerce-engine' ) );
        }
        if ( $st['status'] !== 'completed' ) {
            return self::result( 'warn', $label, $cur, 'completed', __( 'The catalogue is not built (or a build is still running). Settings → Catalogue → Rebuild.', 'msupply-commerce-engine' ) );
        }
        if ( ! $on ) {
            return self::result( 'warn', $label, $cur, 'storefront ON', __( 'Built, but the shop is still served by WooCommerce. Turn on "Storefront" in Settings → Catalogue.', 'msupply-commerce-engine' ) );
        }
        $tot = get_option( \MSCE\Catalog\CatalogBuilder::TOTALS_OPTION, [] );
        return self::result( 'pass', $label, $cur, 'completed', number_format_i18n( is_array( $tot ) ? (int) ( $tot['products'] ?? 0 ) : 0 ) . ' ' . __( 'products; last build', 'msupply-commerce-engine' ) . ' ' . $st['finished_at'] . ' UTC' );
    }

    private static function result( $status, $label, $current, $required, $details = '' ) {
        return [
            'status'   => $status,
            'label'    => $label,
            'current'  => $current,
            'required' => $required,
            'details'  => $details,
        ];
    }
}
