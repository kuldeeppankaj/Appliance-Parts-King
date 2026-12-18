<?php
/**
 * @package MSCE
 */

namespace MSCE\Inventory;

defined( 'ABSPATH' ) || exit;

/**
 * Core real-time inventory validator.
 *
 *   Inputs  : cart items in WooCommerce shape
 *   Outputs : per-item pass/fail verdict + aggregate summary
 *   Side    : writes audit rows via InventoryLogger
 *
 * Cache strategy:
 *   - Each (sku, make) tuple gets a short transient with the available qty.
 *   - The checkout context ALWAYS bypasses the cache (fresh data, since the
 *     customer is about to pay).
 *   - Cart and product-page contexts MAY use the cache (configurable TTL).
 *
 * Fail-mode strategy (when mSupply is unreachable):
 *   - 'fail_open' (default) → allow checkout when the API is down. Better UX
 *     during outages; the merchant absorbs a small overselling risk.
 *   - 'fail_closed'         → treat API errors as blocking validation
 *     failures. Customer sees the configured "unable to verify" notice.
 *
 * Token-refresh failures (OAuth invalid_client, expired manual token, network
 * down talking to /AccessToken) ALWAYS fail open regardless of this setting.
 * The customer never sees a backend authentication error — those land in
 * msce_inventory_logs and the admin-only checkout debug notice.
 *
 * The CheckoutValidator hooks call this class — the validator itself never
 * touches WooCommerce notices or the cart object directly, which keeps it
 * unit-testable.
 */
final class InventoryValidator {

    const CACHE_PREFIX  = 'msce_inv_';
    const FAIL_CLOSED   = 'fail_closed';
    const FAIL_OPEN     = 'fail_open';

    /** @var InventoryApi */
    private $api;

    public function __construct( ?InventoryApi $api = null ) {
        $this->api = $api ?: new InventoryApi();
    }

    /** Merge admin settings with sensible defaults. */
    public static function settings() {
        return wp_parse_args( get_option( 'msce_settings_inventory', [] ), self::default_settings() );
    }

    public static function default_settings() {
        return [
            'enabled'               => 1,
            'cache_ttl_seconds'     => 180,                                  // 3 min, used by cart/product-page transient cache
            'pdp_cache_ttl_seconds' => InventoryCache::DEFAULT_TTL_SECONDS,  // 12 h DB-backed PDP cache
            // Default to fail_open: when the supplier API can't be reached, we
            // let the order through silently and log it for the merchant. The
            // customer experience stays clean — they only ever see real stock
            // verdicts ("out of stock", "only N available"), never a backend
            // diagnostic. Merchants who want to enforce blocking can switch
            // to fail_closed in the Inventory settings tab.
            'fail_mode'             => self::FAIL_OPEN,
            'message_out_of_stock'  => __( 'Sorry, one or more items in your cart are currently out of stock. Please update your cart and try again.', 'msupply-commerce-engine' ),
            'message_quantity'      => __( 'Only %1$d unit(s) of %2$s are currently available. Please reduce your quantity before proceeding.', 'msupply-commerce-engine' ),
            'message_api_error'     => __( 'We are unable to verify product inventory at this moment. Please try again in a few minutes.', 'msupply-commerce-engine' ),
        ];
    }

    public static function is_enabled() {
        $s = self::settings();
        return ! empty( $s['enabled'] );
    }

    /**
     * Validate a list of cart items in a single supplier call.
     *
     * Each input item must carry at least:
     *   - sku  (string) — the WC product SKU, also sent as part_number
     *   - make (string) — supplier brand code; pulled from _msce_make postmeta
     *   - qty  (int)    — requested cart quantity
     *
     * @param array<int,array{sku:string,make:string,qty:int,name?:string,product_id?:int}> $items
     * @param string                                                                          $context
     * @param array{order_id?:int,customer_id?:int,session_id?:string}                       $context_ids
     * @return array{
     *   ok:bool,
     *   blocking_error:string,
     *   results: array<int,array{sku:string,name:string,requested:int,available:int,verdict:string,message:string}>
     * }
     */
    public function validate_cart( array $items, $context = InventoryLogger::CONTEXT_CHECKOUT, array $context_ids = [] ) {
        $settings = self::settings();
        if ( empty( $items ) ) {
            return [ 'ok' => true, 'blocking_error' => '', 'results' => [], 'api_error' => '' ];
        }

        // No token preflight here. ApiManager already:
        //   1. Reads the cached token (manual override or OAuth cache).
        //   2. Refreshes on demand via OAuthHandler under a MySQL named lock.
        //   3. Force-refreshes + retries once on 401.
        //   4. Disables the manual-paste token for 5 min if it 401s.
        //   5. Logs every attempt to msce_api_logs.
        //
        // A separate preflight here just doubles the work and — worse — runs
        // OAuth refresh SYNCHRONOUSLY ahead of the real call, which means a
        // slow/unreachable token endpoint hangs every cart load for 30s. By
        // letting ApiManager do its job in one shot, we get the same auth
        // guarantees with a single round-trip's worth of timeout exposure.
        //
        // Token-refresh failures still never reach customers — they surface
        // as $api_error below, which the fail_open default routes to PASS
        // verdicts (and the admin-only checkout notice + inventory log).

        // Checkout context always bypasses cache. Cart/product-page may use it.
        $use_cache = ( $context !== InventoryLogger::CONTEXT_CHECKOUT ) && (int) $settings['cache_ttl_seconds'] > 0;

        // Partition: what we can serve from cache vs. what we need to ask the API.
        $cache_hits  = [];
        $api_payload = [];
        foreach ( $items as $i => $item ) {
            $key = self::cache_key( $item );
            if ( $use_cache ) {
                $cached = get_transient( $key );
                if ( is_array( $cached ) ) {
                    $cache_hits[ $i ] = $cached;
                    continue;
                }
            }
            $api_payload[ $i ] = [
                'part' => $item['sku'],
                'make' => isset( $item['make'] ) ? (string) $item['make'] : '',
                'qty'  => isset( $item['qty'] ) ? (int) $item['qty'] : 1,
            ];
        }

        // Endpoint routing:
        //   • single item   → POST /parts/lookup            (lighter call, no items[] array)
        //   • 2+ items      → POST /parts/productlistlookup (one round-trip for the cart)
        //
        // Both paths normalize into the same `parts` map so the verdict logic
        // below doesn't care which endpoint was hit.
        $api_results = [];
        $api_error   = '';
        $api_ms      = 0;
        if ( ! empty( $api_payload ) ) {
            // Sanity check: mSupply requires a non-zero custNo. If it's blank
            // or zero the supplier responds with "Credential not authorized
            // for customer" — surface that as a config error, not a backend
            // failure, so the admin knows where to fix it.
            if ( InventoryApi::cust_no_int() <= 0 ) {
                $api_error = sprintf(
                    '[config @ %s] Customer number (custNo) is not set on the API settings tab. mSupply will reject the call with "Credential not authorized for customer".',
                    self::source_location( __FUNCTION__ )
                );
                // Fall through to verdict-building. With fail_open default,
                // customers still get through; admin sees the precise reason.
            } else {
                $payload_values = array_values( $api_payload );
                $is_single      = count( $payload_values ) === 1;

                if ( $is_single ) {
                    $only     = $payload_values[0];
                    $response = $this->api->lookup( $only['part'], $only['make'] );
                    $endpoint_label = 'lookup';
                } else {
                    $response       = $this->api->bulk_lookup( $payload_values );
                    $endpoint_label = 'bulk_lookup';
                }

                $api_ms = (int) $response['duration_ms'];
                if ( ! $response['success'] ) {
                    $raw       = $response['error'] !== '' ? $response['error'] : 'HTTP ' . $response['code'];
                    $api_error = sprintf(
                        '[%s @ %s] %s',
                        $endpoint_label,
                        self::source_location( __FUNCTION__ ),
                        $raw
                    );
                } else {
                    $api_results = $response['parts'];
                    if ( $use_cache ) {
                        foreach ( $api_payload as $i => $payload_row ) {
                            $matched = self::pick_part( $api_results, $payload_row['part'] );
                            if ( $matched !== null ) {
                                set_transient(
                                    self::cache_key( $items[ $i ] ),
                                    $matched,
                                    max( 30, (int) $settings['cache_ttl_seconds'] )
                                );
                            }
                        }
                    }
                }
            }
        }

        // Now build per-item verdicts.
        $verdicts        = [];
        $any_blocking    = false;
        $blocking_error  = '';
        foreach ( $items as $i => $item ) {
            $sku       = (string) $item['sku'];
            $name      = isset( $item['name'] ) ? (string) $item['name'] : $sku;
            $requested = isset( $item['qty'] ) ? (int) $item['qty'] : 1;

            // Was this one a cache hit?
            $matched   = $cache_hits[ $i ] ?? null;
            $cache_hit = isset( $cache_hits[ $i ] );

            // If we had to call the API and it errored, decide pass/fail by
            // the fail_mode setting.
            if ( $matched === null && $api_error !== '' ) {
                $verdict = $settings['fail_mode'] === self::FAIL_OPEN
                    ? InventoryLogger::RESULT_PASS
                    : InventoryLogger::RESULT_API_ERROR;
                $verdicts[] = [
                    'sku'       => $sku,
                    'name'      => $name,
                    'requested' => $requested,
                    'available' => 0,
                    'verdict'   => $verdict,
                    'message'   => $verdict === InventoryLogger::RESULT_API_ERROR ? $settings['message_api_error'] : '',
                ];
                InventoryLogger::log( array_merge( $context_ids, [
                    'context'           => $context,
                    'product_sku'       => $sku,
                    'product_part'      => $sku,
                    'product_make'      => $item['make'] ?? '',
                    'requested_qty'     => $requested,
                    'supplier_qty'      => null,
                    'validation_result' => $verdict,
                    'api_response_ms'   => $api_ms,
                    'cache_hit'         => false,
                    'error_message'     => $api_error,
                ] ) );
                if ( $verdict === InventoryLogger::RESULT_API_ERROR ) {
                    $any_blocking   = true;
                    $blocking_error = $settings['message_api_error'];
                }
                continue;
            }

            // No cache hit, no API error → look it up in the bulk response.
            if ( $matched === null ) {
                $matched = self::pick_part( $api_results, $sku );
            }

            if ( $matched === null ) {
                // Part wasn't in the supplier's response at all.
                $verdicts[] = [
                    'sku'       => $sku,
                    'name'      => $name,
                    'requested' => $requested,
                    'available' => 0,
                    'verdict'   => InventoryLogger::RESULT_MISSING,
                    'message'   => sprintf( __( '%s is not available and cannot be sold right now.', 'msupply-commerce-engine' ), $name ),
                ];
                InventoryLogger::log( array_merge( $context_ids, [
                    'context'           => $context,
                    'product_sku'       => $sku,
                    'product_part'      => $sku,
                    'product_make'      => $item['make'] ?? '',
                    'requested_qty'     => $requested,
                    'supplier_qty'      => null,
                    'validation_result' => InventoryLogger::RESULT_MISSING,
                    'api_response_ms'   => $api_ms,
                    'cache_hit'         => $cache_hit,
                ] ) );
                $any_blocking = true;
                $blocking_error = $settings['message_out_of_stock'];
                continue;
            }

            $available = (int) $matched['available'];
            $active    = ! empty( $matched['active'] );

            if ( ! $active ) {
                $verdicts[] = [
                    'sku'       => $sku,
                    'name'      => $name,
                    'requested' => $requested,
                    'available' => $available,
                    'verdict'   => InventoryLogger::RESULT_INACTIVE,
                    'message'   => sprintf( __( '%s is no longer offered.', 'msupply-commerce-engine' ), $name ),
                ];
                InventoryLogger::log( array_merge( $context_ids, [
                    'context'           => $context,
                    'product_sku'       => $sku,
                    'product_part'      => $sku,
                    'product_make'      => $item['make'] ?? '',
                    'requested_qty'     => $requested,
                    'supplier_qty'      => $available,
                    'validation_result' => InventoryLogger::RESULT_INACTIVE,
                    'api_response_ms'   => $api_ms,
                    'cache_hit'         => $cache_hit,
                ] ) );
                $any_blocking   = true;
                $blocking_error = $settings['message_out_of_stock'];
                continue;
            }

            if ( $available <= 0 ) {
                $verdicts[] = [
                    'sku'       => $sku,
                    'name'      => $name,
                    'requested' => $requested,
                    'available' => 0,
                    'verdict'   => InventoryLogger::RESULT_FAIL,
                    'message'   => sprintf( __( '%s is out of stock.', 'msupply-commerce-engine' ), $name ),
                ];
                InventoryLogger::log( array_merge( $context_ids, [
                    'context'           => $context,
                    'product_sku'       => $sku,
                    'product_part'      => $sku,
                    'product_make'      => $item['make'] ?? '',
                    'requested_qty'     => $requested,
                    'supplier_qty'      => 0,
                    'validation_result' => InventoryLogger::RESULT_FAIL,
                    'api_response_ms'   => $api_ms,
                    'cache_hit'         => $cache_hit,
                ] ) );
                $any_blocking   = true;
                $blocking_error = $settings['message_out_of_stock'];
                continue;
            }

            if ( $available < $requested ) {
                $verdicts[] = [
                    'sku'       => $sku,
                    'name'      => $name,
                    'requested' => $requested,
                    'available' => $available,
                    'verdict'   => InventoryLogger::RESULT_FAIL,
                    'message'   => sprintf( $settings['message_quantity'], $available, $name ),
                ];
                InventoryLogger::log( array_merge( $context_ids, [
                    'context'           => $context,
                    'product_sku'       => $sku,
                    'product_part'      => $sku,
                    'product_make'      => $item['make'] ?? '',
                    'requested_qty'     => $requested,
                    'supplier_qty'      => $available,
                    'validation_result' => InventoryLogger::RESULT_FAIL,
                    'api_response_ms'   => $api_ms,
                    'cache_hit'         => $cache_hit,
                ] ) );
                $any_blocking   = true;
                $blocking_error = $settings['message_out_of_stock'];
                continue;
            }

            // PASS — pick the warehouse for the order line item. First warehouse
            // with quantityAvailable >= requested wins. If none has the full qty
            // but cumulative qty is enough, we still pass (warehouse splitting
            // would need a different order flow; for v1 we record the largest
            // single warehouse so the order POST has a value).
            $warehouse = self::pick_warehouse( $matched, $requested );

            $verdicts[] = [
                'sku'              => $sku,
                'name'              => $name,
                'requested'         => $requested,
                'available'         => $available,
                'verdict'           => InventoryLogger::RESULT_PASS,
                'message'           => '',
                'warehouse_number'  => $warehouse['warehouseNumber'] ?? '',
                'warehouse_name'    => $warehouse['warehouseName']   ?? '',
                'warehouses'        => isset( $matched['raw']['inventory'] ) && is_array( $matched['raw']['inventory'] )
                                       ? $matched['raw']['inventory'] : [],
            ];
            InventoryLogger::log( array_merge( $context_ids, [
                'context'           => $context,
                'product_sku'       => $sku,
                'product_part'      => $sku,
                'product_make'      => $item['make'] ?? '',
                'requested_qty'     => $requested,
                'supplier_qty'      => $available,
                'validation_result' => InventoryLogger::RESULT_PASS,
                'api_response_ms'   => $api_ms,
                'cache_hit'         => $cache_hit,
            ] ) );
        }

        // After a checkout-context call we refresh the PDP cache so the part's
        // product page reflects what the customer just saw at checkout. No
        // extra API call — we reuse the response we already got.
        if ( ! empty( $api_results ) && $context === InventoryLogger::CONTEXT_CHECKOUT ) {
            $make_map = [];
            foreach ( $items as $item ) {
                $sku = (string) ( $item['sku'] ?? '' );
                if ( $sku !== '' ) {
                    $make_map[ $sku ] = isset( $item['make'] ) ? (string) $item['make'] : '';
                }
            }
            InventoryCache::refresh_from_bulk( $api_results, $make_map );
        }

        return [
            'ok'             => ! $any_blocking,
            'blocking_error' => $blocking_error,
            'results'        => $verdicts,
            // Raw upstream error (HTTP code + message). Surfaced to the admin
            // in CheckoutValidator::emit_notices when a privileged user is
            // checking out — lets the demo flow show the real reason instead
            // of just "We are unable to verify…".
            'api_error'      => $api_error,
        ];
    }

    /**
     * Validate a single product. Convenience wrapper used by product-page
     * widgets and ad-hoc admin diagnostics.
     */
    public function validate_single( $sku, $make, $qty = 1, $context = InventoryLogger::CONTEXT_PRODUCT_PAGE ) {
        return $this->validate_cart( [
            [ 'sku' => (string) $sku, 'make' => (string) $make, 'qty' => max( 1, (int) $qty ) ],
        ], $context );
    }

    /**
     * Pick the warehouse to fulfil this line item from.
     *
     * Strategy (v1, deterministic and simple):
     *   1. Walk the `inventory[]` array in the order mSupply returned it
     *      (mSupply's order generally reflects supplier preference / proximity).
     *   2. Return the FIRST warehouse where `quantityAvailable >= requested`.
     *   3. If none can fulfil the full quantity, return the warehouse with the
     *      LARGEST `quantityAvailable` — checkout still passes because the
     *      total across warehouses meets the requirement, and the order
     *      submission step can split-or-default later.
     *   4. If the part has no inventory[] block at all, return an empty shape.
     *
     * Returns: ['warehouseNumber' => str, 'warehouseName' => str, 'quantityAvailable' => int]
     */
    private static function pick_warehouse( array $matched, $requested ) {
        $empty       = [ 'warehouseNumber' => '', 'warehouseName' => '', 'quantityAvailable' => 0 ];
        $inventory   = isset( $matched['raw']['inventory'] ) && is_array( $matched['raw']['inventory'] )
            ? $matched['raw']['inventory']
            : [];
        if ( empty( $inventory ) ) {
            return $empty;
        }

        $best = null;
        foreach ( $inventory as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $wh_num = isset( $row['warehouseNumber'] ) ? (string) $row['warehouseNumber'] : '';
            $wh_qty = isset( $row['quantityAvailable'] ) ? (int) $row['quantityAvailable'] : 0;
            if ( $wh_num === '' || $wh_qty <= 0 ) {
                continue;
            }
            if ( $wh_qty >= (int) $requested ) {
                return [
                    'warehouseNumber'   => $wh_num,
                    'warehouseName'     => isset( $row['warehouseName'] ) ? (string) $row['warehouseName'] : '',
                    'quantityAvailable' => $wh_qty,
                ];
            }
            if ( $best === null || $wh_qty > $best['quantityAvailable'] ) {
                $best = [
                    'warehouseNumber'   => $wh_num,
                    'warehouseName'     => isset( $row['warehouseName'] ) ? (string) $row['warehouseName'] : '',
                    'quantityAvailable' => $wh_qty,
                ];
            }
        }

        return $best ?: $empty;
    }

    private static function pick_part( array $parts, $sku ) {
        $sku = (string) $sku;
        if ( isset( $parts[ $sku ] ) ) {
            return $parts[ $sku ];
        }
        // Case-insensitive fallback.
        foreach ( $parts as $k => $v ) {
            if ( strcasecmp( (string) $k, $sku ) === 0 ) {
                return $v;
            }
        }
        return null;
    }

    /**
     * Build a short source-location stamp for inventory log error messages.
     *
     * Format: `InventoryValidator.php:<line>:<function>()`
     *
     * Returns the caller's file basename + line + the function name passed in
     * (intentionally passed by __FUNCTION__ rather than introspected, since
     * debug_backtrace inside a static helper picks up the helper itself).
     */
    private static function source_location( $function ) {
        $trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 );
        $frame = $trace[1] ?? $trace[0] ?? [];
        $file  = isset( $frame['file'] ) ? basename( (string) $frame['file'] ) : 'InventoryValidator.php';
        $line  = isset( $frame['line'] ) ? (int) $frame['line'] : 0;
        return $file . ':' . $line . ':' . (string) $function . '()';
    }

    private static function cache_key( $item ) {
        $sku  = isset( $item['sku'] )  ? (string) $item['sku']  : '';
        $make = isset( $item['make'] ) ? (string) $item['make'] : '';
        return self::CACHE_PREFIX . md5( $sku . '|' . $make );
    }
}
