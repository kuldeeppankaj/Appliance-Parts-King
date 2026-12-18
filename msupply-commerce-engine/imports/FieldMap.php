<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports;

defined( 'ABSPATH' ) || exit;

/**
 * Logical-field → column-alias dictionary.
 *
 * Suppliers ship files with widely varying header conventions (PART vs SKU,
 * LIST vs MSRP, ONHAND vs QTY, etc.). All processors and the file validator
 * resolve column names through this map so a new supplier format only needs
 * to extend the alias list here.
 */
final class FieldMap {

    const FIELDS = [
        'sku'            => [ 'sku', 'part', 'part_number', 'item_number', 'item' ],
        'supplier_sku'   => [ 'supplier_sku', 'alternate_part', 'alt_part' ],
        'supplier_id'    => [ 'supplier_id', 'supplier' ],
        'brand'          => [ 'brand', 'make', 'manufacturer' ],
        'alternate_brand'=> [ 'alternate_make', 'alt_make' ],
        'name'           => [ 'name', 'title', 'product_name' ],
        'description'    => [ 'description', 'long_description', 'product_description' ],
        'category'       => [ 'category' ],
        'vertical'       => [ 'vertical' ],
        'subcategory'    => [ 'subcategory', 'sub_category' ],
        'regular_price'  => [ 'regular_price', 'list', 'list_price', 'msrp', 'rrp' ],
        'cost_price'     => [ 'cost_price', 'price', 'net_price', 'dealer_price', 'cost' ],
        'sale_price'     => [ 'sale_price', 'sale' ],
        'map_price'      => [ 'map_price', 'map' ],
        'currency'       => [ 'currency' ],
        'quantity'       => [ 'quantity', 'qty', 'stock', 'onhand', 'on_hand', 'inventory' ],
        'warehouse_code' => [ 'warehouse_code', 'warehouse', 'location', 'whse' ],
        'in_stock'       => [ 'in_stock', 'instock', 'available' ],
        'url'            => [ 'url', 'product_url', 'image_url' ],
        'weight'         => [ 'weight' ],
        'uom'            => [ 'uom', 'unit', 'unit_of_measure' ],
        'uom_qty'        => [ 'uom_qty', 'unit_qty' ],
        'shipmode'       => [ 'shipmode', 'shipping_mode', 'ship_mode' ],
        'returnable'     => [ 'returnable' ],
        'hazmat'         => [ 'hazmat', 'hazardous' ],
        'oversize'       => [ 'oversize', 'oversized' ],
    ];

    public static function get( $field, array $row, $default = '' ) {
        $aliases = isset( self::FIELDS[ $field ] ) ? self::FIELDS[ $field ] : [ $field ];
        foreach ( $aliases as $alias ) {
            if ( array_key_exists( $alias, $row ) && trim( (string) $row[ $alias ] ) !== '' ) {
                return (string) $row[ $alias ];
            }
        }
        return $default;
    }

    public static function has( array $headers, $field ) {
        $aliases = isset( self::FIELDS[ $field ] ) ? self::FIELDS[ $field ] : [ $field ];
        return ! empty( array_intersect( $aliases, $headers ) );
    }

    /** Truthy parser for Y/N, 1/0, true/false flags from supplier files. */
    public static function to_bool( $value, $default = null ) {
        if ( $value === null || $value === '' ) {
            return $default;
        }
        $v = strtolower( trim( (string) $value ) );
        if ( in_array( $v, [ '1', 'y', 'yes', 'true', 't' ], true ) ) {
            return true;
        }
        if ( in_array( $v, [ '0', 'n', 'no', 'false', 'f' ], true ) ) {
            return false;
        }
        return $default;
    }
}
