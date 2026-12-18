<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Storage + business-logic layer for shipping methods.
 *
 *   sync()           Pulls the full method list from mSupply, upserts every
 *                    row into msce_shipping_methods. On first sync, IDs in
 *                    DEFAULT_ENABLED are marked enabled=1; everything else is
 *                    inserted enabled=0. Subsequent syncs preserve the
 *                    admin's enabled flag.
 *
 *   get_all()        Every method, ordered by display_order then method_id.
 *   get_enabled()    Only the methods admin has flipped on. Customer-facing.
 *   set_enabled()    Toggle one method on/off.
 *
 * Customer-facing UI never sees `service_code` — only `service_name` is
 * rendered. The code travels with the order under postmeta so the order
 * submitter can ship to the right carrier.
 */
final class ShippingMethodsManager {

    /**
     * Method IDs enabled by default after a fresh sync.
     *
     * Per the spec: only UPS (15) and FedEx (20) are turned on for customer
     * selection initially. Admin can flip more on later in Settings →
     * Shipping. Filterable so site-specific deployments can override without
     * forking the plugin.
     */
    const DEFAULT_ENABLED = [ 15, 20 ];

    /**
     * Run a fresh sync. Returns stats so the admin UI can report.
     *
     * @return array{
     *   success:bool,
     *   error:string,
     *   inserted:int,
     *   updated:int,
     *   total:int,
     *   methods:array,
     * }
     */
    public function sync( $warehouse_number = '' ) {
        $api      = new ShippingMethodsApi();
        $response = $api->fetch( $warehouse_number );

        if ( ! $response['success'] ) {
            return [
                'success'  => false,
                'error'    => $response['error'],
                'inserted' => 0,
                'updated'  => 0,
                'total'    => 0,
                'methods'  => [],
            ];
        }

        $defaults = (array) apply_filters( 'msce_shipping_default_enabled', self::DEFAULT_ENABLED );
        $defaults = array_map( 'intval', $defaults );

        $inserted = 0;
        $updated  = 0;
        global $wpdb;
        $table = Schema::table_name( 'shipping_methods' );

        foreach ( $response['methods'] as $i => $method ) {
            $existing = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, enabled FROM {$table} WHERE method_id = %d LIMIT 1",
                (int) $method['method_id']
            ), ARRAY_A );

            $row_data = [
                'method_id'         => (int) $method['method_id'],
                'carrier'           => substr( (string) $method['carrier'], 0, 64 ),
                'service_name'      => substr( (string) $method['service_name'], 0, 255 ),
                'service_code'      => substr( (string) $method['service_code'], 0, 64 ),
                'display_order'     => $i,
                'raw_response_json' => wp_json_encode( $method['raw'] ),
                'last_synced'       => gmdate( 'Y-m-d H:i:s' ),
            ];
            $formats = [ '%d', '%s', '%s', '%s', '%d', '%s', '%s' ];

            if ( $existing ) {
                $wpdb->update( $table, $row_data, [ 'id' => (int) $existing['id'] ], $formats, [ '%d' ] );
                $updated++;
            } else {
                // First-time row — apply default-enabled list.
                $row_data['enabled'] = in_array( (int) $method['method_id'], $defaults, true ) ? 1 : 0;
                $formats[] = '%d';
                $wpdb->insert( $table, $row_data, $formats );
                $inserted++;
            }
        }

        return [
            'success'  => true,
            'error'    => '',
            'inserted' => $inserted,
            'updated'  => $updated,
            'total'    => count( $response['methods'] ),
            'methods'  => self::get_all(),
        ];
    }

    /** All rows from the table, in display order. */
    public static function get_all() {
        global $wpdb;
        $table = Schema::table_name( 'shipping_methods' );
        $rows  = $wpdb->get_results(
            "SELECT * FROM {$table} ORDER BY display_order ASC, method_id ASC",
            ARRAY_A
        );
        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Customer-facing list — only enabled methods, in display order.
     * Returned rows include `service_code` for the order-submit step but
     * the rendering layer must only show `service_name`.
     */
    public static function get_enabled() {
        global $wpdb;
        $table = Schema::table_name( 'shipping_methods' );
        $rows  = $wpdb->get_results(
            "SELECT * FROM {$table} WHERE enabled = 1 ORDER BY display_order ASC, method_id ASC",
            ARRAY_A
        );
        return is_array( $rows ) ? $rows : [];
    }

    /** Look up one row by method_id. */
    public static function get_by_method_id( $method_id ) {
        global $wpdb;
        $table = Schema::table_name( 'shipping_methods' );
        $row   = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE method_id = %d LIMIT 1",
            (int) $method_id
        ), ARRAY_A );
        return is_array( $row ) ? $row : null;
    }

    /** Admin toggle — returns true when the row exists and the flag changed. */
    public static function set_enabled( $method_id, $enabled ) {
        global $wpdb;
        $table = Schema::table_name( 'shipping_methods' );
        $rows  = $wpdb->update(
            $table,
            [ 'enabled' => $enabled ? 1 : 0 ],
            [ 'method_id' => (int) $method_id ],
            [ '%d' ],
            [ '%d' ]
        );
        return $rows !== false && $rows > 0;
    }

    /** Distinct list of carriers across enabled methods — used by PDP badges. */
    public static function enabled_carriers() {
        $out  = [];
        $seen = [];
        foreach ( self::get_enabled() as $row ) {
            $carrier = strtoupper( trim( (string) $row['carrier'] ) );
            if ( $carrier === '' || isset( $seen[ $carrier ] ) ) {
                continue;
            }
            $seen[ $carrier ] = true;
            $out[]            = $carrier;
        }
        return $out;
    }
}
