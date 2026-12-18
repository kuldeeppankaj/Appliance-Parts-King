<?php
/**
 * @package MSCE
 */

namespace MSCE\Inventory;

use MSCE\Api\ApiManager;
use MSCE\Helpers\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * Typed wrapper for mSupply inventory endpoints.
 *
 *   POST /parts/lookup              single-product real-time lookup
 *   POST /parts/productlistlookup   bulk lookup (preferred for cart validation)
 *
 * Why a thin wrapper around ApiManager:
 *   - Centralizes the request shape (cust_no setting, parts payload).
 *   - Centralizes the response shape — the actual mSupply field name for
 *     "available quantity" varies (`onhand` / `available` / `qty` / `stock`)
 *     so we normalize once here. Filter `msce_inventory_qty_fields` to
 *     extend the list.
 *   - Returns a stable `[sku => ['available'=>int, 'in_stock'=>bool, 'active'=>bool, 'raw'=>...]]`
 *     map regardless of which endpoint was called.
 */
final class InventoryApi {

    const PATH_SINGLE = '/parts/lookup';
    const PATH_BULK   = '/parts/productlistlookup';

    /**
     * Field names that may carry the "available quantity" on a response row,
     * checked in priority order. `totalWarehouseQty` is mSupply's actual
     * field name (already summed across warehouses); the rest are fallbacks
     * for sites that hit different endpoints or wrap mSupply.
     */
    const QTY_FIELDS = [ 'totalWarehouseQty', 'onhand', 'qtyAvailable', 'available', 'qty', 'quantity', 'stock', 'availableQty' ];

    /** Field names that may indicate the part is active. (Not used when the row carries isDiscontinued.) */
    const ACTIVE_FIELDS = [ 'active', 'isActive', 'inStock', 'partActive' ];

    /** Field names that may indicate the part is DISCONTINUED — value is inverted to determine "active". */
    const DISCONTINUED_FIELDS = [ 'isDiscontinued', 'discontinued' ];

    /** @var ApiManager */
    private $client;

    public function __construct( ?ApiManager $client = null ) {
        $this->client = $client ?: new ApiManager();
    }

    /**
     * Single-product lookup against /parts/lookup.
     *
     * Request shape matches mSupply's exact field names:
     *   { partNumber, lookupType, custNo, make, branchNumber, showDoorDashOnly }
     */
    public function lookup( $part, $make = '' ) {
        $body = [
            'partNumber'       => (string) $part,
            'lookupType'       => self::lookup_type(),
            'custNo'           => self::cust_no_int(),
            'make'             => (string) $make,
            'branchNumber'     => self::branch_number(),
            'showDoorDashOnly' => false,
        ];

        $response = $this->client->request( 'GET', self::PATH_SINGLE, $body );
        $error    = self::format_error( 'GET', self::PATH_SINGLE, $response );
        return [
            // If format_error found a business error in a 200 body, demote
            // success so the validator routes through the api_error branch.
            'success'     => (bool) $response['success'] && $error === '',
            'code'        => (int) $response['code'],
            'duration_ms' => (int) $response['duration_ms'],
            'error'       => $error,
            'parts'       => self::normalize_parts( $response['body'] ),
        ];
    }

    /**
     * Bulk lookup against /parts/productlistlookup — preferred for cart/
     * checkout validation. One round-trip for the entire cart.
     *
     * Request shape matches mSupply's exact field names:
     *   {
     *     custNo, subAccoountId (sic), lookupType, branchNumber, tntShipToZip,
     *     items: [ { make, itemId, quantity, skuType }, ... ],
     *     businessUnit
     *   }
     *
     * Note `subAccoountId` — the actual API field carries that double-o
     * spelling. We match it verbatim. If mSupply ever corrects the typo, this
     * is the one place to change.
     *
     * @param array<int,array{part:string,make:string,qty:int,sku_type?:string}> $items_in
     */
    public function bulk_lookup( array $items_in ) {
        $items = [];
        foreach ( $items_in as $row ) {
            $item_id = isset( $row['part'] ) ? (string) $row['part'] : '';
            if ( $item_id === '' ) {
                continue;
            }
            $items[] = [
                'make'     => isset( $row['make'] ) ? (string) $row['make'] : '',
                'itemId'   => $item_id,
                // mSupply's spec ships quantity as a string in the example payload.
                'quantity' => (string) ( isset( $row['qty'] ) ? max( 1, (int) $row['qty'] ) : 1 ),
                'skuType'  => isset( $row['sku_type'] ) ? (string) $row['sku_type'] : '',
            ];
        }

        if ( empty( $items ) ) {
            return [
                'success'     => false,
                'code'        => 0,
                'duration_ms' => 0,
                'error'       => 'No parts to look up',
                'parts'       => [],
            ];
        }

        $body = [
            'custNo'        => self::cust_no_int(),
            'subAccoountId' => self::sub_account_id(),
            'lookupType'    => self::lookup_type(),
            'branchNumber'  => self::branch_number(),
            'tntShipToZip'  => self::ship_to_zip(),
            'items'         => $items,
            'businessUnit'  => self::business_unit(),
        ];

        /**
         * Filter the full bulk-lookup request body before send. Sites that need
         * to override e.g. branchNumber per-request (B2B with multiple ship-to
         * addresses) can hook here.
         */
        $body = (array) apply_filters( 'msce_inventory_bulk_request', $body, $items_in );

        $response = $this->client->request( 'POST', self::PATH_BULK, $body );
        $error    = self::format_error( 'POST', self::PATH_BULK, $response );
        return [
            // If format_error found a business error in a 200 body, demote
            // success so the validator routes through the api_error branch.
            'success'     => (bool) $response['success'] && $error === '',
            'code'        => (int) $response['code'],
            'duration_ms' => (int) $response['duration_ms'],
            'error'       => $error,
            'parts'       => self::normalize_parts( $response['body'] ),
        ];
    }

    /**
     * Compose a single-line, multi-fact error string for failed inventory calls.
     *
     * Goal: when an inventory check shows API_ERROR in the admin logs, the
     * Error column should answer "what broke?" without forcing the admin to
     * dig through msce_api_logs. Includes:
     *
     *   HTTP <code> <METHOD> <path> — <transport error or body excerpt>
     *
     * Examples:
     *   HTTP 401 POST /parts/productlistlookup — {"error":"invalid_token"}
     *   HTTP 0   POST /parts/productlistlookup — cURL error 28: Operation timed out
     *   HTTP 200 POST /parts/productlistlookup — Credential not authorized for customer.
     */
    private static function format_error( $method, $path, array $response ) {
        $body_error = self::extract_body_error( $response['body'] ?? null );

        // mSupply sometimes answers 200 OK with a business error in the body
        // (e.g. `{"errorMessage": "Credential not authorized for customer."}`).
        // Treat that as a real failure even though the transport succeeded.
        if ( empty( $response['success'] ) || $body_error !== '' ) {
            $code  = (int) ( $response['code'] ?? 0 );
            $error = isset( $response['error'] ) ? (string) $response['error'] : '';
            $raw   = isset( $response['raw'] )   ? (string) $response['raw']   : '';

            // Priority: explicit body error → transport error → raw body.
            $detail = $body_error !== '' ? $body_error : ( $error !== '' ? $error : $raw );
            $detail = trim( preg_replace( '/\s+/', ' ', (string) $detail ) );
            if ( strlen( $detail ) > 500 ) {
                $detail = substr( $detail, 0, 497 ) . '...';
            }
            if ( $detail === '' ) {
                $detail = '(empty response body)';
            }
            return sprintf( 'HTTP %d %s %s — %s', $code, $method, $path, $detail );
        }
        return '';
    }

    /**
     * Pull a business-error string out of mSupply's response body, if present.
     * Returns '' when the body looks like a normal success response.
     */
    private static function extract_body_error( $body ) {
        if ( ! is_array( $body ) ) {
            return '';
        }
        foreach ( [ 'errorMessage', 'error_message', 'errorDescription', 'message', 'error' ] as $k ) {
            if ( isset( $body[ $k ] ) && is_string( $body[ $k ] ) && trim( $body[ $k ] ) !== '' ) {
                // Skip null/empty "message" fields that some endpoints set on success.
                $val = trim( (string) $body[ $k ] );
                // mSupply also returns `transactionId` alongside errorMessage on
                // failures — its presence with NO partResults/results/parts/data
                // is a strong signal this is an error envelope.
                $has_results = isset( $body['partResults'] ) || isset( $body['results'] ) || isset( $body['parts'] ) || isset( $body['data'] );
                if ( $k === 'errorMessage' || $k === 'error_message' || $k === 'errorDescription' ) {
                    return $val;
                }
                if ( ! $has_results ) {
                    return $val;
                }
            }
        }
        return '';
    }

    /**
     * Normalize the mSupply response to a stable shape regardless of which
     * endpoint returned it or which field name the API used for the quantity.
     *
     * Returns: [ '<partNumber>' => ['available' => int, 'in_stock' => bool, 'active' => bool, 'raw' => array] ]
     */
    private static function normalize_parts( $body ) {
        if ( ! is_array( $body ) ) {
            return [];
        }
        // mSupply returns `partResults: [...]`. Generic fallbacks below in
        // case the bulk endpoint shape ever differs.
        $rows = [];
        foreach ( [ 'partResults', 'results', 'parts', 'data' ] as $key ) {
            if ( isset( $body[ $key ] ) && is_array( $body[ $key ] ) ) {
                $rows = $body[ $key ];
                break;
            }
        }
        if ( empty( $rows ) && self::looks_like_list( $body ) ) {
            $rows = $body;
        }

        $qty_fields          = (array) apply_filters( 'msce_inventory_qty_fields',          self::QTY_FIELDS );
        $active_fields       = (array) apply_filters( 'msce_inventory_active_fields',       self::ACTIVE_FIELDS );
        $discontinued_fields = (array) apply_filters( 'msce_inventory_discontinued_fields', self::DISCONTINUED_FIELDS );

        $out = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            // mSupply /parts/lookup returns `partNumber`; bulk may return
            // `itemId`. Cover both, plus generic fallbacks.
            $part = '';
            foreach ( [ 'partNumber', 'itemId', 'part', 'sku' ] as $k ) {
                if ( isset( $row[ $k ] ) && $row[ $k ] !== '' ) {
                    $part = (string) $row[ $k ];
                    break;
                }
            }
            if ( $part === '' ) {
                continue;
            }

            // -------- AVAILABLE QUANTITY --------
            // Strategy: try direct fields (totalWarehouseQty first), then fall
            // back to summing inventory[] warehouses. The msce_inventory_per_warehouse
            // filter lets sites restrict which warehouses count toward "available"
            // — useful for SLA rules like "only count warehouses that ship in <=3 days".
            $available = null;
            foreach ( $qty_fields as $k ) {
                if ( isset( $row[ $k ] ) && is_numeric( $row[ $k ] ) ) {
                    $available = (int) $row[ $k ];
                    break;
                }
            }
            if ( $available === null && isset( $row['inventory'] ) && is_array( $row['inventory'] ) ) {
                $sum = 0;
                foreach ( $row['inventory'] as $wh ) {
                    if ( ! is_array( $wh ) ) {
                        continue;
                    }
                    // Site-specific opt-out (e.g. only count fast warehouses).
                    $include = (bool) apply_filters( 'msce_inventory_per_warehouse', true, $wh, $row );
                    if ( ! $include ) {
                        continue;
                    }
                    if ( isset( $wh['quantityAvailable'] ) && is_numeric( $wh['quantityAvailable'] ) ) {
                        $sum += (int) $wh['quantityAvailable'];
                    }
                }
                $available = $sum;
            }

            // -------- ACTIVE / DISCONTINUED --------
            // isDiscontinued is mSupply's actual field. If it's true, the part
            // shouldn't be sold even when stock > 0 (no future replenishment).
            // We check discontinued FIRST and invert it to determine "active";
            // only fall through to the positive active flags when neither
            // discontinued flag is present in the response.
            $active           = true;
            $found_disco_flag = false;
            foreach ( $discontinued_fields as $k ) {
                if ( array_key_exists( $k, $row ) ) {
                    $found_disco_flag = true;
                    $v = $row[ $k ];
                    if ( is_bool( $v ) ) {
                        $active = ! $v;
                    } elseif ( is_string( $v ) ) {
                        $active = ! in_array( strtolower( $v ), [ '1', 'y', 'yes', 'true', 't' ], true );
                    } elseif ( is_numeric( $v ) ) {
                        $active = (int) $v <= 0;
                    }
                    break;
                }
            }
            if ( ! $found_disco_flag ) {
                foreach ( $active_fields as $k ) {
                    if ( array_key_exists( $k, $row ) ) {
                        $v = $row[ $k ];
                        if ( is_bool( $v ) ) {
                            $active = $v;
                        } elseif ( is_string( $v ) ) {
                            $active = in_array( strtolower( $v ), [ '1', 'y', 'yes', 'true', 't', 'active' ], true );
                        } elseif ( is_numeric( $v ) ) {
                            $active = (int) $v > 0;
                        }
                        break;
                    }
                }
            }

            $in_stock = $available !== null ? $available > 0 : null;

            $out[ $part ] = [
                'available' => $available !== null ? $available : 0,
                'in_stock'  => $in_stock === null ? false : $in_stock,
                'active'    => $active,
                'raw'       => $row,
            ];
        }
        return $out;
    }

    private static function looks_like_list( array $body ) {
        // Numeric-keyed array with at least one inner array — i.e. the API
        // returned [{},{},...] at the root.
        $first_key = array_key_first( $body );
        return $first_key === 0 && is_array( reset( $body ) );
    }

    /** Customer number from the API settings as a STRING. */
    public static function cust_no() {
        $cfg = get_option( 'msce_settings_api', [] );
        return isset( $cfg['cust_no'] ) ? trim( (string) $cfg['cust_no'] ) : '';
    }

    /**
     * Same customer number cast to int — matches mSupply's example payload
     * (`168749`, not `"168749"`).
     */
    public static function cust_no_int() {
        $raw = self::cust_no();
        return $raw !== '' ? (int) $raw : 0;
    }

    /**
     * Optional supplementary fields mSupply expects on lookups. No UI yet —
     * filterable so integrators can wire site-specific values without forking.
     * Defaults are empty strings (or "Default" for lookupType).
     */
    public static function lookup_type()    { return (string) apply_filters( 'msce_inventory_lookup_type',    'Default' ); }
    public static function branch_number()  { return (string) apply_filters( 'msce_inventory_branch_number',  '' ); }
    public static function sub_account_id() { return (string) apply_filters( 'msce_inventory_sub_account_id', '' ); }
    public static function ship_to_zip()    { return (string) apply_filters( 'msce_inventory_ship_to_zip',    '' ); }
    public static function business_unit()  { return (string) apply_filters( 'msce_inventory_business_unit',  '' ); }
}
