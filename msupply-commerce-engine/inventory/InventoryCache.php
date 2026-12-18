<?php
/**
 * @package MSCE
 */

namespace MSCE\Inventory;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Database-backed cache of mSupply /parts/lookup responses, keyed by
 * (part_number, make).
 *
 * Why a real table and not transients:
 *   - Transients live in wp_options and slow that table down at scale.
 *   - We need to query "all expired rows" for the purge cron.
 *   - We need to scan "all discontinued" rows for admin reports.
 *   - We need to upsert by part_number — transients can't UPDATE-or-INSERT.
 *
 * Lifecycle:
 *   - On PDP view → get_or_fetch() returns the cached row OR makes an API
 *     call and upserts. Cache miss = one row inserted.
 *   - Same part on next PDP view (within TTL) = zero API calls.
 *   - After TTL → next view re-hydrates the same row (UPDATE, not INSERT).
 *   - Checkout NEVER reads this cache — it always calls bulk_lookup() for
 *     fresh inventory. But it DOES call refresh_from_response() after the
 *     call so the cache stays warm.
 */
final class InventoryCache {

    /** Default cache lifetime (12 hours per the spec). */
    const DEFAULT_TTL_SECONDS = 43200;

    /** Rows older than this with expired TTL get pruned by the cron. */
    const PURGE_AFTER_DAYS = 7;

    /** Object-cache group for the runtime failure guard + throttled logging. */
    const RT_GROUP = 'msce_rt';

    /** A failed part is not looked up again for this long (seconds). */
    const NEG_TTL = 120;

    /** Breaker: this many failed lookups within the window open it for OPEN_FOR seconds. */
    const BREAKER_THRESHOLD = 5;
    const BREAKER_WINDOW    = 60;
    const BREAKER_OPEN_FOR  = 45;

    /** @var InventoryApi */
    private $api;

    public function __construct( ?InventoryApi $api = null ) {
        $this->api = $api ?: new InventoryApi();
    }

    /**
     * Read-or-fetch entry point used by the PDP display and any other place
     * that wants an inventory snapshot for a single part.
     *
     * @param string $part_number  Required.
     * @param string $make         Optional supplier brand code.
     * @param bool   $force_refresh  When true, bypass cache and always call API.
     * @return array|null  Cache row (normalized) or null on hard failure.
     */
    public function get_or_fetch( $part_number, $make = '', $force_refresh = false ) {
        $part_number = (string) $part_number;
        $make        = (string) $make;
        if ( $part_number === '' ) {
            return null;
        }

        if ( ! $force_refresh ) {
            $row = self::read_row( $part_number, $make );
            if ( $row !== null && ! self::is_expired( $row ) ) {
                // Cache hit — still keep WC in sync. The sync helpers are
                // idempotent (no write when value matches), so the extra cost
                // is a handful of postmeta reads. Without this, a cache row
                // created before sync existed (or written while a different
                // SKU/product mapping was broken) would never be applied.
                self::sync_row_to_wc( $row );
                return $row;
            }
        }

        // Failure guard (APK_PERF_FAILURE_CACHE, ON by default, needs a persistent
        // object cache): a part whose lookup just failed, or a supplier API that is
        // failing right now, is not called again for a short while. The caller gets
        // exactly what it already got on a failure: the stale row, or null.
        $guard = self::guard_enabled();
        if ( $guard && ! $force_refresh && self::lookup_suppressed( $part_number, $make ) ) {
            $stale = self::read_row( $part_number, $make );
            if ( $stale !== null ) {
                self::sync_row_to_wc( $stale );
            }
            return $stale;
        }

        $response = $this->api->lookup( $part_number, $make );
        if ( ! $response['success'] ) {
            if ( $guard ) {
                self::note_lookup_failure( $part_number, $make );
            }
            // API failed — return the stale row if we have one, so the PDP
            // still shows *something*. The cron will retry later.
            $stale = self::read_row( $part_number, $make );
            if ( $stale !== null ) {
                self::sync_row_to_wc( $stale );
            }
            return $stale !== null ? $stale : null;
        }
        if ( $guard ) {
            self::note_lookup_success();
        }

        $matched = self::pick_part_response( $response['parts'], $part_number );
        if ( $matched === null ) {
            // Supplier reached but had nothing for this part — store an empty
            // cache row so we don't hammer the API on every PDP view.
            self::upsert_empty( $part_number, $make );
            return self::read_row( $part_number, $make );
        }

        self::upsert_from_part( $part_number, $make, $matched );
        return self::read_row( $part_number, $make );
    }

    /**
     * Failure guard on? ON by default; define APK_PERF_FAILURE_CACHE as false in
     * wp-config.php to restore the previous behaviour. It only works with a
     * persistent object cache (it never writes to the database).
     */
    private static function guard_enabled() {
        return ( ! defined( 'APK_PERF_FAILURE_CACHE' ) || (bool) APK_PERF_FAILURE_CACHE )
            && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
    }

    private static function lookup_suppressed( $part_number, $make ) {
        return (bool) wp_cache_get( 'breaker_open', self::RT_GROUP )
            || (bool) wp_cache_get( 'neg:' . md5( $part_number . '|' . $make ), self::RT_GROUP );
    }

    private static function note_lookup_failure( $part_number, $make ) {
        wp_cache_set( 'neg:' . md5( $part_number . '|' . $make ), 1, self::RT_GROUP, self::NEG_TTL );
        wp_cache_add( 'fails', 0, self::RT_GROUP, self::BREAKER_WINDOW );
        $n = wp_cache_incr( 'fails', 1, self::RT_GROUP );
        if ( false !== $n && (int) $n >= self::BREAKER_THRESHOLD ) {
            wp_cache_set( 'breaker_open', 1, self::RT_GROUP, self::BREAKER_OPEN_FOR );
        }
    }

    private static function note_lookup_success() {
        wp_cache_delete( 'fails', self::RT_GROUP );
    }

    /** Verbose sync logging only when MSCE_DEBUG is defined true (was: on every view). */
    private static function debug_on() {
        return defined( 'MSCE_DEBUG' ) && MSCE_DEBUG;
    }

    /**
     * Failure log, at most once per hour per key (with a persistent object cache;
     * otherwise once per request) so a SKU with no product doesn't log on every view.
     */
    private static function log_once( $key, $message ) {
        if ( wp_cache_add( 'log:' . md5( $key ), 1, self::RT_GROUP, HOUR_IN_SECONDS ) ) {
            error_log( $message );
        }
    }

    /**
     * Push the read_row()-shaped values into WC. Called both on cache-miss
     * (after a fresh upsert) and on cache-hit (so existing rows reconcile
     * with WC over time without forcing a refresh). Idempotent — sync_*_to_wc
     * only writes when the value actually changed.
     */
    private static function sync_row_to_wc( array $row ) {
        if ( empty( $row['part_number'] ) ) {
            return null;
        }
        // The catalogue storefront has no WooCommerce products to sync into (it turns this off).
        if ( ! apply_filters( 'msce_inventory_sync_to_wc', true ) ) {
            return null;
        }
        self::sync_dimensions_to_wc( (string) $row['part_number'], [
            'length' => $row['length'] ?? null,
            'width'  => $row['width']  ?? null,
            'height' => $row['height'] ?? null,
            'weight' => $row['weight'] ?? null,
        ] );
        $stock_result = self::sync_stock_to_wc(
            (string) $row['part_number'],
            (int) ( $row['total_warehouse_qty'] ?? 0 ),
            ! empty( $row['is_discontinued'] )
        );
        // Stash the latest sync diagnostic so ProductPageDisplay can render
        // an admin-only "was → now" line without re-querying.
        if ( is_array( $stock_result ) ) {
            self::$last_sync[ (string) $row['part_number'] ] = $stock_result;
        }
        return $stock_result;
    }

    /** Per-request memo so the PDP can render an admin diagnostic. */
    private static $last_sync = [];

    /** Last sync result for this part on this request, or null. */
    public static function last_sync_for( $part_number ) {
        $key = (string) $part_number;
        return self::$last_sync[ $key ] ?? null;
    }

    /**
     * Drop this part's cache row. Use after admin "force refresh" or when
     * we know the row is stale (e.g. supplier returned a 401 mid-flight).
     */
    public static function invalidate( $part_number, $make = '' ) {
        global $wpdb;
        $table = Schema::table_name( 'inventory_cache' );
        $wpdb->delete( $table, [
            'part_number' => (string) $part_number,
            'make'        => (string) $make,
        ], [ '%s', '%s' ] );
    }

    /**
     * Cron-driven cleanup. Deletes rows whose TTL expired more than
     * PURGE_AFTER_DAYS ago — they're for products no one viewed recently.
     * Returns the number of rows deleted.
     */
    public static function prune_expired() {
        global $wpdb;
        $table   = Schema::table_name( 'inventory_cache' );
        $cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( self::PURGE_AFTER_DAYS * DAY_IN_SECONDS ) );
        return (int) $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$table} WHERE expires_at < %s",
            $cutoff
        ) );
    }

    /** TTL pulled from settings, with sane bounds. */
    public static function ttl_seconds() {
        $cfg = get_option( 'msce_settings_inventory', [] );
        $val = is_array( $cfg ) && isset( $cfg['pdp_cache_ttl_seconds'] )
            ? (int) $cfg['pdp_cache_ttl_seconds']
            : self::DEFAULT_TTL_SECONDS;
        // 5 min minimum (rapid changes hurt customers), 7 days maximum.
        return max( 300, min( 7 * DAY_IN_SECONDS, $val ) );
    }

    /**
     * Public hook for the checkout flow: when the bulk-lookup call comes
     * back fresh, refresh the cache for each part touched. This keeps PDP
     * data warm without spending extra API calls.
     *
     * @param array $bulk_parts  The normalized `parts` map from
     *                           InventoryApi::bulk_lookup().
     * @param array $make_map    sku => make supplied at checkout time.
     */
    public static function refresh_from_bulk( array $bulk_parts, array $make_map = [] ) {
        foreach ( $bulk_parts as $sku => $entry ) {
            $make = isset( $make_map[ $sku ] ) ? (string) $make_map[ $sku ] : '';
            self::upsert_from_part( (string) $sku, $make, $entry );
        }
    }

    /**
     * Read one row by (part_number, make). Returns the decoded shape:
     *   [
     *     part_number, make, description,
     *     total_warehouse_qty, is_discontinued, is_drop_ship_only,
     *     is_hazmat, is_oversize, is_refrigerant, is_ltl_only,
     *     price, dealer_price, list_price, retail_price, core_cost,
     *     warehouses[]  → [{warehouseNumber, warehouseName, quantityAvailable, timeInTransitDays}, ...]
     *     api_response  → full decoded API row,
     *     last_synced, expires_at
     *   ]
     */
    public static function read_row( $part_number, $make = '' ) {
        global $wpdb;
        $table = Schema::table_name( 'inventory_cache' );
        $row   = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE part_number = %s AND make = %s LIMIT 1",
            (string) $part_number,
            (string) $make
        ), ARRAY_A );

        if ( ! $row ) {
            return null;
        }

        $raw         = isset( $row['api_response_json'] ) ? (string) $row['api_response_json'] : '';
        $decoded     = $raw !== '' ? json_decode( $raw, true ) : null;
        $warehouses  = is_array( $decoded ) && isset( $decoded['inventory'] ) && is_array( $decoded['inventory'] )
            ? array_values( $decoded['inventory'] )
            : [];

        return [
            'part_number'         => (string) $row['part_number'],
            'make'                => (string) $row['make'],
            'description'         => (string) ( $row['description'] ?? '' ),
            'total_warehouse_qty' => (int) $row['total_warehouse_qty'],
            'is_discontinued'     => ! empty( $row['is_discontinued'] ),
            'is_drop_ship_only'   => ! empty( $row['is_drop_ship_only'] ),
            'is_hazmat'           => ! empty( $row['is_hazmat'] ),
            'is_oversize'         => ! empty( $row['is_oversize'] ),
            'is_refrigerant'      => ! empty( $row['is_refrigerant'] ),
            'is_ltl_only'         => ! empty( $row['is_ltl_only'] ),
            'price'               => isset( $row['price'] )         ? (float) $row['price']         : null,
            'dealer_price'        => isset( $row['dealer_price'] )  ? (float) $row['dealer_price']  : null,
            'list_price'          => isset( $row['list_price'] )    ? (float) $row['list_price']    : null,
            'retail_price'        => isset( $row['retail_price'] )  ? (float) $row['retail_price']  : null,
            'core_cost'           => isset( $row['core_cost'] )     ? (float) $row['core_cost']     : null,
            'length'              => isset( $row['length'] )        ? (float) $row['length']        : null,
            'width'               => isset( $row['width'] )         ? (float) $row['width']         : null,
            'height'              => isset( $row['height'] )        ? (float) $row['height']        : null,
            'weight'              => isset( $row['weight'] )        ? (float) $row['weight']        : null,
            'warehouses'          => $warehouses,
            'api_response'        => is_array( $decoded ) ? $decoded : null,
            'last_synced'         => (string) $row['last_synced'],
            'expires_at'          => (string) $row['expires_at'],
        ];
    }

    /**
     * Upsert a row from an API "part" entry. The entry is the raw decoded
     * mSupply row (the SAME shape /parts/lookup returns under partResults[i],
     * which we attach as `raw` on the normalized map).
     */
    public static function upsert_from_part( $part_number, $make, array $entry ) {
        global $wpdb;
        $table = Schema::table_name( 'inventory_cache' );
        $raw   = is_array( $entry['raw'] ?? null ) ? $entry['raw'] : $entry;

        $now    = time();
        $ttl    = self::ttl_seconds();
        $synced = gmdate( 'Y-m-d H:i:s', $now );
        $expiry = gmdate( 'Y-m-d H:i:s', $now + $ttl );

        $existing = self::read_row( $part_number, $make );

        $data = [
            'part_number'         => (string) $part_number,
            'make'                => (string) $make,
            'description'         => isset( $raw['description'] ) ? (string) $raw['description'] : null,
            'total_warehouse_qty' => isset( $raw['totalWarehouseQty'] ) ? (int) $raw['totalWarehouseQty'] : 0,
            'is_discontinued'     => self::flag( $raw, 'isDiscontinued' ),
            'is_drop_ship_only'   => self::flag( $raw, 'isDropShipOnly' ),
            'is_hazmat'           => self::flag( $raw, 'isHazMat' ),
            'is_oversize'         => self::flag( $raw, 'isOversize' ),
            'is_refrigerant'      => self::flag( $raw, 'isRefrigerant' ),
            'is_ltl_only'         => self::flag( $raw, 'isLTLOnly' ),
            'price'               => self::nullable_num( $raw, 'price' ),
            'dealer_price'        => self::nullable_num( $raw, 'dealer' ),
            'list_price'          => self::nullable_num( $raw, 'list' ),
            'retail_price'        => self::nullable_num( $raw, 'retail' ),
            'core_cost'           => self::nullable_num( $raw, 'coreCost' ),
            'length'              => self::nullable_num( $raw, 'length' ),
            'width'               => self::nullable_num( $raw, 'width' ),
            'height'              => self::nullable_num( $raw, 'height' ),
            'weight'              => self::nullable_num( $raw, 'weight' ),
            'api_response_json'   => wp_json_encode( $raw ),
            'last_synced'         => $synced,
            'expires_at'          => $expiry,
        ];

        $formats = [
            '%s', '%s', '%s',
            '%d',
            '%d', '%d', '%d', '%d', '%d', '%d',
            '%f', '%f', '%f', '%f', '%f',
            '%f', '%f', '%f', '%f',
            '%s', '%s', '%s',
        ];

        if ( $existing !== null ) {
            $wpdb->update( $table, $data, [
                'part_number' => (string) $part_number,
                'make'        => (string) $make,
            ], $formats, [ '%s', '%s' ] );
        } else {
            $wpdb->insert( $table, $data, $formats );
        }

        // Side-effect: push dimensions onto the WC product so the native
        // "Additional information" tab + shipping calculators work without us.
        // Zero/null values from the API are skipped — existing WC values stay.
        self::sync_dimensions_to_wc( (string) $part_number, [
            'length' => $data['length'],
            'width'  => $data['width'],
            'height' => $data['height'],
            'weight' => $data['weight'],
        ] );

        // Sync stock so the customer sees ONE number (API as source of truth).
        // WC's _stock / _stock_status get the totalWarehouseQty; manage_stock
        // is turned ON so add-to-cart qty validation works against this value.
        // We still validate fresh at checkout via /parts/productlistlookup, so
        // brief drift between sync windows can't cause overselling.
        self::sync_stock_to_wc(
            (string) $part_number,
            (int) $data['total_warehouse_qty'],
            (int) $data['is_discontinued'] === 1
        );
    }

    /**
     * Update the WC product's _weight / _length / _width / _height postmeta
     * from a fresh API response. Skip any value the API gave us as zero, null,
     * or empty — we never overwrite WC's existing dimensions with empty data.
     *
     * Matched by SKU (which equals part_number for this catalog). When the
     * WC product doesn't exist (legacy products only; catalogue parts have none, and
     * the storefront switch turns this sync off), we silently no-op.
     */
    public static function sync_dimensions_to_wc( $part_number, array $dims ) {
        $part_number = trim( (string) $part_number );
        $diag = [ 'product_id' => 0, 'fields' => [], 'reason' => '' ];

        if ( $part_number === '' || ! function_exists( 'wc_get_product_id_by_sku' ) ) {
            $diag['reason'] = 'no_sku_or_wc';
            self::stash_dim_diag( $part_number, $diag );
            return $diag;
        }
        // Same robust lookup the stock sync uses — without this, a SKU with
        // trailing whitespace or case drift makes stock sync succeed (it uses
        // the fallback) while dimension sync silently fails. That's the
        // "sometimes dimensions don't save" bug.
        $product_id = self::resolve_product_id_by_sku( $part_number );
        if ( $product_id <= 0 ) {
            $diag['reason'] = 'no_product_for_sku';
            self::log_once( 'dim:' . $part_number, '[MSCE] sync_dimensions_to_wc: no WC product for SKU "' . $part_number . '"' );
            self::stash_dim_diag( $part_number, $diag );
            return $diag;
        }
        $diag['product_id'] = $product_id;

        // WC stores these as postmeta with the underscore-prefix keys; we
        // bypass WC_Product to avoid loading the full product object on every
        // PDP view.
        $map = [
            '_weight' => $dims['weight'] ?? null,
            '_length' => $dims['length'] ?? null,
            '_width'  => $dims['width']  ?? null,
            '_height' => $dims['height'] ?? null,
        ];

        $changed = false;
        foreach ( $map as $meta_key => $value ) {
            $existing = get_post_meta( $product_id, $meta_key, true );

            if ( $value === null || $value === '' || (float) $value <= 0 ) {
                $diag['fields'][ $meta_key ] = [
                    'before' => (string) $existing,
                    'after'  => (string) $existing,
                    'action' => 'skipped_empty_api',
                ];
                continue; // never overwrite with empty
            }

            $formatted = self::format_dimension( (float) $value );
            if ( (string) $existing !== $formatted ) {
                update_post_meta( $product_id, $meta_key, $formatted );
                $diag['fields'][ $meta_key ] = [
                    'before' => (string) $existing,
                    'after'  => $formatted,
                    'action' => 'updated',
                ];
                $changed = true;
            } else {
                $diag['fields'][ $meta_key ] = [
                    'before' => (string) $existing,
                    'after'  => $formatted,
                    'action' => 'already_in_sync',
                ];
            }
        }

        if ( $changed ) {
            // Paranoid cache invalidation — matches stock sync. Without this
            // WC's product object cache and the additional-info tab can render
            // stale values until the next page load.
            clean_post_cache( $product_id );
            if ( function_exists( 'wc_delete_product_transients' ) ) {
                wc_delete_product_transients( $product_id );
            }
            wp_cache_delete( $product_id, 'products' );
            wp_cache_delete( 'wc_product_' . $product_id, 'products' );
        }

        $diag['reason'] = $changed ? 'updated' : 'all_skipped_or_in_sync';

        if ( self::debug_on() ) {
            error_log( sprintf(
                '[MSCE] sync_dimensions_to_wc sku=%s product_id=%d L=%s W=%s H=%s wt=%s changed=%s',
                $part_number,
                $product_id,
                (string) ( $dims['length'] ?? '' ),
                (string) ( $dims['width']  ?? '' ),
                (string) ( $dims['height'] ?? '' ),
                (string) ( $dims['weight'] ?? '' ),
                $changed ? 'yes' : 'no'
            ) );
        }

        self::stash_dim_diag( $part_number, $diag );
        return $diag;
    }

    /** Per-request memo for the dimensions admin diagnostic. */
    private static $last_dim_sync = [];

    private static function stash_dim_diag( $part_number, array $diag ) {
        self::$last_dim_sync[ (string) $part_number ] = $diag;
    }

    /** Last dimension-sync result for this part on this request, or null. */
    public static function last_dim_sync_for( $part_number ) {
        return self::$last_dim_sync[ (string) $part_number ] ?? null;
    }

    /**
     * Mirror supplier qty onto the WC product so:
     *   - shop archive, related products, cart, REST API all show the same count
     *   - WC's add-to-cart qty cap honours supplier availability
     *   - "Out of stock" badges fire automatically when totalWarehouseQty hits 0
     *   - Discontinued parts are forced to outofstock regardless of qty
     *
     * We always upsert all four meta keys (_manage_stock, _stock, _stock_status,
     * _backorders) so a previously un-tracked product becomes managed on first
     * sync without an admin intervention.
     *
     * Skips entirely when:
     *   - no WC product exists for the SKU (the case for every catalogue part)
     *   - the values we'd write already match — avoids needless transient busts
     */
    public static function sync_stock_to_wc( $part_number, $qty, $is_discontinued ) {
        $part_number = trim( (string) $part_number );
        if ( $part_number === '' || ! function_exists( 'wc_get_product_id_by_sku' ) ) {
            return [ 'product_id' => 0, 'changed' => false, 'before' => null, 'after' => null, 'reason' => 'no_sku_or_wc' ];
        }
        $product_id = self::resolve_product_id_by_sku( $part_number );
        if ( $product_id <= 0 ) {
            self::log_once( 'stock:' . $part_number, '[MSCE] sync_stock_to_wc: no WC product found for SKU "' . $part_number . '" (tried exact + case-insensitive + trimmed)' );
            return [ 'product_id' => 0, 'changed' => false, 'before' => null, 'after' => null, 'reason' => 'no_product_for_sku' ];
        }

        $qty           = max( 0, (int) $qty );
        $stock_status  = ( $is_discontinued || $qty <= 0 ) ? 'outofstock' : 'instock';

        $current_manage = get_post_meta( $product_id, '_manage_stock', true );
        $current_stock  = get_post_meta( $product_id, '_stock',        true );
        $current_status = get_post_meta( $product_id, '_stock_status', true );

        $changed = false;

        if ( $current_manage !== 'yes' ) {
            update_post_meta( $product_id, '_manage_stock', 'yes' );
            $changed = true;
        }
        // WC stores _stock as a string; cast both sides to avoid "10" !== 10 traps.
        if ( (string) $current_stock !== (string) $qty ) {
            update_post_meta( $product_id, '_stock', (string) $qty );
            $changed = true;
        }
        if ( (string) $current_status !== $stock_status ) {
            update_post_meta( $product_id, '_stock_status', $stock_status );
            $changed = true;
        }
        // Backorders off — customers can't buy what the supplier doesn't have;
        // /parts/productlistlookup at checkout is the gate, not WC's queue.
        if ( get_post_meta( $product_id, '_backorders', true ) !== 'no' ) {
            update_post_meta( $product_id, '_backorders', 'no' );
            $changed = true;
        }

        if ( $changed ) {
            // Paranoid cache invalidation. Without this, WC's WC_Product
            // object cache, the WP post cache, and the postmeta cache can
            // all serve the pre-sync values until the next request.
            clean_post_cache( $product_id );
            if ( function_exists( 'wc_delete_product_transients' ) ) {
                wc_delete_product_transients( $product_id );
            }
            wp_cache_delete( $product_id, 'products' );
            wp_cache_delete( 'wc_product_' . $product_id, 'products' );
        }

        if ( self::debug_on() ) {
            error_log( sprintf(
                '[MSCE] sync_stock_to_wc sku=%s product_id=%d before_stock=%s api_qty=%d after_status=%s changed=%s',
                $part_number,
                $product_id,
                (string) $current_stock,
                $qty,
                $stock_status,
                $changed ? 'yes' : 'no'
            ) );
        }

        return [
            'product_id' => $product_id,
            'changed'    => $changed,
            'before'     => [ 'manage_stock' => $current_manage, 'stock' => $current_stock, 'status' => $current_status ],
            'after'      => [ 'manage_stock' => 'yes',           'stock' => (string) $qty,  'status' => $stock_status   ],
            'reason'     => $changed ? 'updated' : 'already_in_sync',
        ];
    }

    /**
     * Find a WooCommerce product by SKU with three fallback strategies.
     *
     *   1. Exact match via wc_get_product_id_by_sku() (uses _sku postmeta).
     *   2. Trimmed lookup — covers SKUs imported with trailing whitespace
     *      from CSV columns.
     *   3. Case-insensitive raw SQL — covers stores where the import
     *      normalized SKUs to upper/lower but the API returns the other case.
     *
     * Returns 0 when no match found.
     */
    private static function resolve_product_id_by_sku( $sku ) {
        global $wpdb;

        $direct = (int) wc_get_product_id_by_sku( $sku );
        if ( $direct > 0 ) {
            return $direct;
        }

        $trimmed = trim( $sku );
        if ( $trimmed !== $sku ) {
            $alt = (int) wc_get_product_id_by_sku( $trimmed );
            if ( $alt > 0 ) {
                return $alt;
            }
        }

        // Case-insensitive last-resort scan. _sku index in postmeta is on
        // meta_key, so the LIKE here is on a small filtered set.
        $row = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = '_sku' AND LOWER(meta_value) = LOWER(%s)
             LIMIT 1",
            $sku
        ) );
        return $row ? (int) $row : 0;
    }

    /** Strip trailing zeros / decimal point so "10.5" not "10.5000". */
    private static function format_dimension( $value ) {
        $formatted = rtrim( rtrim( number_format( (float) $value, 4, '.', '' ), '0' ), '.' );
        return $formatted === '' ? '0' : $formatted;
    }

    /** Cache an "empty" row so we don't re-hammer the API for unknown parts. */
    private static function upsert_empty( $part_number, $make ) {
        self::upsert_from_part( $part_number, $make, [
            'raw' => [
                'partNumber'        => $part_number,
                'make'              => $make,
                'totalWarehouseQty' => 0,
                'isDiscontinued'    => false,
                'inventory'         => [],
            ],
        ] );
    }

    private static function is_expired( array $row ) {
        $expires_at = isset( $row['expires_at'] ) ? strtotime( (string) $row['expires_at'] . ' UTC' ) : 0;
        return $expires_at <= 0 || $expires_at < time();
    }

    /** Convert assorted truthy values to a TINYINT-friendly 0/1. */
    private static function flag( array $row, $key ) {
        if ( ! array_key_exists( $key, $row ) ) {
            return 0;
        }
        $v = $row[ $key ];
        if ( is_bool( $v ) ) {
            return $v ? 1 : 0;
        }
        if ( is_numeric( $v ) ) {
            return (int) $v > 0 ? 1 : 0;
        }
        if ( is_string( $v ) ) {
            return in_array( strtolower( $v ), [ '1', 'y', 'yes', 'true', 't' ], true ) ? 1 : 0;
        }
        return 0;
    }

    private static function nullable_num( array $row, $key ) {
        if ( ! array_key_exists( $key, $row ) ) {
            return null;
        }
        $v = $row[ $key ];
        return is_numeric( $v ) ? (float) $v : null;
    }

    /** Match the part either by exact key, case-insensitive, or first entry. */
    private static function pick_part_response( array $parts, $part_number ) {
        $part_number = (string) $part_number;
        if ( isset( $parts[ $part_number ] ) ) {
            return $parts[ $part_number ];
        }
        foreach ( $parts as $k => $v ) {
            if ( strcasecmp( (string) $k, $part_number ) === 0 ) {
                return $v;
            }
        }
        // Fall back to the first entry if the API returned exactly one row
        // but keyed it under a slightly different spelling.
        if ( count( $parts ) === 1 ) {
            return reset( $parts );
        }
        return null;
    }
}
