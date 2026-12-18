<?php
/**
 * @package MSCE
 */

namespace MSCE;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

    /** @var array<string,string> */
    private static $prefixes = [];

    public static function register() {
        self::$prefixes = [
            'MSCE\\Admin\\'      => MSCE_PATH . 'admin/',
            'MSCE\\Api\\'        => MSCE_PATH . 'api/',
            'MSCE\\Brands\\'     => MSCE_PATH . 'brands/',
            'MSCE\\Catalog\\'    => MSCE_PATH . 'catalog/',
            'MSCE\\Categories\\' => MSCE_PATH . 'categories/',
            'MSCE\\Cli\\'        => MSCE_PATH . 'cli/',
            'MSCE\\Database\\'   => MSCE_PATH . 'database/',
            'MSCE\\Helpers\\'    => MSCE_PATH . 'helpers/',
            'MSCE\\Imports\\'    => MSCE_PATH . 'imports/',
            'MSCE\\Inventory\\'  => MSCE_PATH . 'inventory/',
            'MSCE\\Orders\\'     => MSCE_PATH . 'orders/',
            'MSCE\\Products\\'   => MSCE_PATH . 'products/',
            'MSCE\\Queues\\'     => MSCE_PATH . 'queues/',
            'MSCE\\Storefront\\' => MSCE_PATH . 'storefront/',
            'MSCE\\Zoho\\'       => MSCE_PATH . 'zoho/',
            'MSCE\\'             => MSCE_PATH . 'includes/',
        ];

        spl_autoload_register( [ __CLASS__, 'load' ] );
    }

    public static function load( $class ) {
        foreach ( self::$prefixes as $prefix => $base_dir ) {
            $len = strlen( $prefix );
            if ( strncmp( $prefix, $class, $len ) !== 0 ) {
                continue;
            }
            $relative = substr( $class, $len );
            $file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';
            if ( is_readable( $file ) ) {
                require_once $file;
                return;
            }
        }
    }
}
