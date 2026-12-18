<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WC_Product_Simple' ) ) {
    return;
}

/**
 * A catalogue part presented to WooCommerce / the other plugins as a product object, WITHOUT a
 * WooCommerce product post behind it.
 *
 * Cart lines and order lines of catalogue parts ride ONE shared placeholder WooCommerce product
 * (like Encompass lines do). This object is what `$cart_item['data']` and
 * `$order_item->get_product()` return for such a line, so everything that asks the product for its
 * SKU, name, price, tax settings or `_msce_*` meta (checkout validation, mSupply order submission,
 * Zoho, backorder, order screens...) gets the real part's data and keeps working unchanged.
 *
 *  - get_id() is the placeholder product's id (WooCommerce keeps using it for the cart line).
 *  - price = the raw LIST price; the markup plugin's price filter marks it up exactly as it did for the
 *    old products (the cart additionally pins the already marked-up price, see CartLineRenderer).
 *  - it is NEVER saved: save()/delete() do nothing, so the placeholder post can not be changed.
 *
 * The snapshot (array) is the single source of truth, also stored on the order line, so old orders
 * keep their part data even if the part later changes or disappears from the catalogue.
 */
class CatalogProduct extends \WC_Product_Simple {

    /** Snapshot keys (all strings except id / weight / dims). */
    const KEYS = [ 'id', 'sku', 'make', 'base_pn', 'slug', 'title', 'image', 'list', 'weight', 'length', 'width', 'height', 'returnable', 'hazmat', 'oversize', 'shipmode', 'uom', 'uom_qty', 'description' ];

    /** @var array<string,mixed> */
    private $part = [];

    /**
     * @param array<string,mixed> $part        snapshot (see KEYS)
     * @param int                 $placeholder id of the shared placeholder product (0 = none)
     * @return static
     */
    public static function from_snapshot( array $part, $placeholder = 0 ) {
        $p = new static( (int) $placeholder );
        $p->apply( $part, (int) $placeholder );
        return $p;
    }

    /**
     * Snapshot of a catalogue part (cat_products row + msce_parts extras + live inventory row).
     *
     * @param array<string,mixed>      $row   cat_products row (from ProductData)
     * @param array<string,mixed>      $extra msce_parts extras (ProductData::part)
     * @param array<string,mixed>|null $inv   live inventory row (weight / dimensions), optional
     * @return array<string,mixed>
     */
    public static function snapshot( array $row, array $extra = [], $inv = null ) {
        $inv = is_array( $inv ) ? $inv : [];
        $pos = static function ( $v ) {
            return is_numeric( $v ) && (float) $v > 0 ? (string) (float) $v : '';
        };
        return [
            'id'         => (int) $row['id'],
            'sku'        => (string) $row['sku'],
            'make'       => (string) ( $row['make'] ?? '' ),
            'base_pn'    => '',
            'slug'       => (string) ( $row['slug'] ?? '' ),
            'title'      => (string) ( $row['title'] ?? $row['sku'] ),
            'image'      => (string) ( $row['image_url'] ?? '' ),
            'list'       => isset( $row['regular_price'] ) && $row['regular_price'] !== null ? (string) $row['regular_price'] : '',
            'weight'     => $pos( $inv['weight'] ?? null ),
            'length'     => $pos( $inv['length'] ?? null ),
            'width'      => $pos( $inv['width'] ?? null ),
            'height'     => $pos( $inv['height'] ?? null ),
            'returnable' => (string) ( $extra['returnable'] ?? '' ),
            'hazmat'     => (string) ( $extra['hazmat'] ?? '' ),
            'oversize'   => (string) ( $extra['oversize'] ?? '' ),
            'shipmode'   => (string) ( $extra['shipmode'] ?? '' ),
            'uom'        => (string) ( $extra['uom'] ?? '' ),
            'uom_qty'    => (string) ( $extra['uom_qty'] ?? '' ),
            // Long description (kept short: it travels with the cart session and the order line).
            'description' => function_exists( 'mb_substr' ) ? mb_substr( trim( (string) ( $extra['description'] ?? '' ) ), 0, 1000 ) : substr( trim( (string) ( $extra['description'] ?? '' ) ), 0, 1000 ),
        ];
    }

    /** Keep only the known keys, with safe types. @return array<string,mixed> */
    public static function clean( array $part ) {
        $out = [];
        foreach ( self::KEYS as $k ) {
            $v = $part[ $k ] ?? '';
            $out[ $k ] = $k === 'id' ? (int) $v : ( is_scalar( $v ) ? (string) $v : '' );
        }
        return $out;
    }

    private function apply( array $part, $placeholder ) {
        $this->part = self::clean( $part );
        $p          = $this->part;
        if ( $placeholder > 0 ) {
            $this->set_id( $placeholder );
        }
        $this->set_name( $p['title'] !== '' ? $p['title'] : $p['sku'] );
        // set_prop(), not set_sku(): set_sku() checks the SKU is unique among WooCommerce products and throws when an
        // old product with the same SKU still exists. This object is never saved, so there is nothing to protect.
        $this->set_prop( 'sku', $p['sku'] );
        $this->set_slug( $p['slug'] );
        $this->set_description( $p['description'] );
        $this->set_status( 'publish' );
        $this->set_catalog_visibility( 'hidden' );
        $this->set_regular_price( $p['list'] );
        $this->set_price( $p['list'] );
        $this->set_sale_price( '' );
        // Same tax / stock settings the old products carried (taxable, standard class; live stock is
        // validated by the inventory validator, not by WooCommerce's own stock counter).
        $this->set_tax_status( 'taxable' );
        $this->set_tax_class( '' );
        $this->set_virtual( false );
        $this->set_downloadable( false );
        $this->set_manage_stock( false );
        $this->set_stock_status( 'instock' );
        $this->set_backorders( 'no' );
        $this->set_sold_individually( false );
        $this->set_weight( $p['weight'] );
        $this->set_length( $p['length'] );
        $this->set_width( $p['width'] );
        $this->set_height( $p['height'] );

        // The `_msce_*` meta the old products carried; readers use $product->get_meta().
        $this->update_meta_data( '_msce_make', $p['make'] );
        $this->update_meta_data( '_msce_base_pn', $p['base_pn'] );
        $this->update_meta_data( '_msce_image_url', $p['image'] );
        $this->update_meta_data( '_msce_returnable', $p['returnable'] );
        $this->update_meta_data( '_msce_hazmat', $p['hazmat'] );
        $this->update_meta_data( '_msce_oversize', $p['oversize'] );
        $this->update_meta_data( '_msce_shipmode', $p['shipmode'] );
        $this->update_meta_data( '_msce_uom', $p['uom'] );
        $this->update_meta_data( '_msce_uom_qty', $p['uom_qty'] );
        $this->update_meta_data( '_msce_part_id', (string) $p['id'] );
    }

    // -------------------------------------------------------------- accessors

    /** @return array<string,mixed> */
    public function get_part() {
        return $this->part;
    }

    public function get_part_id() {
        return (int) ( $this->part['id'] ?? 0 );
    }

    public function is_catalog_part() {
        return true;
    }

    // ------------------------------------------------------------- WooCommerce

    /** Always buyable: availability is decided by the live inventory check, as before. */
    public function is_purchasable() {
        return (bool) apply_filters( 'woocommerce_is_purchasable', true, $this );
    }

    public function exists( $status = null ) {
        return true;
    }

    public function is_visible() {
        return true;
    }

    public function get_permalink( $cart_item = null ) {
        return ( $this->part['slug'] ?? '' ) !== '' ? Urls::product( (string) $this->part['slug'] ) : '';
    }

    public function get_image_id( $context = 'view' ) {
        return 0;
    }

    public function get_image( $size = 'woocommerce_thumbnail', $attr = [], $placeholder = true ) {
        $img = (string) ( $this->part['image'] ?? '' );
        if ( $img !== '' ) {
            return '<img src="' . esc_url( $img ) . '" alt="' . esc_attr( $this->get_name() ) . '" loading="lazy" />';
        }
        return parent::get_image( $size, $attr, $placeholder );
    }

    /** Never write the shared placeholder product (or anything else). */
    public function save() {
        return $this->get_id();
    }

    public function delete( $force_delete = false ) {
        return false;
    }
}
