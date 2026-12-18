<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

use MSCE\Api\ApiManager;
use MSCE\Inventory\InventoryApi;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper for mSupply's /orders/getshippingmethods endpoint.
 *
 * Request shape (mSupply spec):
 *   POST /orders/getshippingmethods
 *   { custNo: int, warehouseNumber: string }
 *
 * Response shape is normalised in normalize_methods() — different mSupply
 * deployments return slightly different field names, so we keep both the
 * raw JSON (stored on the cache row) and a flattened set of fields callers
 * actually use (method_id, carrier, service_name, service_code).
 */
final class ShippingMethodsApi {

    const PATH = '/orders/getshippingmethods';

    /** @var ApiManager */
    private $client;

    public function __construct( ?ApiManager $client = null ) {
        $this->client = $client ?: new ApiManager();
    }

    /**
     * Fetch the full shipping-method list. `warehouseNumber` may be left blank
     * to ask for "all carriers regardless of warehouse"; pass a specific
     * number when checking out from one warehouse.
     *
     * @return array{
     *   success:bool,
     *   code:int,
     *   duration_ms:int,
     *   error:string,
     *   methods:array<int,array{
     *      method_id:int,
     *      carrier:string,
     *      service_name:string,
     *      service_code:string,
     *      raw:array
     *   }>
     * }
     */
    public function fetch( $warehouse_number = '' ) {
        $body = [
            'custNo'          => InventoryApi::cust_no_int(),
            'warehouseNumber' => (string) $warehouse_number,
        ];

        $response = $this->client->request( 'POST', self::PATH, $body );

        return [
            'success'     => (bool) $response['success'],
            'code'        => (int) $response['code'],
            'duration_ms' => (int) $response['duration_ms'],
            'error'       => self::format_error( $response ),
            'methods'     => self::normalize_methods( $response['body'] ?? null ),
        ];
    }

    /**
     * Flatten mSupply's response into a stable shape no matter which field
     * name variants come back. Falls through these key candidates:
     *
     *   method_id      → shippingMethodId, id, methodId
     *   carrier        → carrier, carrierName, carrierCode, scac
     *   service_name   → shippingMethod, methodName, serviceName, description, name
     *   service_code   → shippingMethodCode, code, methodCode, serviceCode
     */
    private static function normalize_methods( $body ) {
        if ( ! is_array( $body ) ) {
            return [];
        }
        $rows = [];
        foreach ( [ 'shippingMethods', 'methods', 'results', 'data' ] as $k ) {
            if ( isset( $body[ $k ] ) && is_array( $body[ $k ] ) ) {
                $rows = $body[ $k ];
                break;
            }
        }
        if ( empty( $rows ) && isset( $body[0] ) && is_array( $body[0] ) ) {
            $rows = $body;
        }

        $out = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $method_id = self::pick_int( $row, [ 'shippingMethodId', 'methodId', 'id' ] );
            if ( $method_id <= 0 ) {
                continue;
            }
            $out[] = [
                'method_id'    => $method_id,
                'carrier'      => self::pick_str( $row, [ 'carrier', 'carrierName', 'carrierCode', 'scac' ] ),
                'service_name' => self::pick_str( $row, [ 'shippingMethod', 'methodName', 'serviceName', 'description', 'name' ] ),
                'service_code' => self::pick_str( $row, [ 'shippingMethodCode', 'methodCode', 'serviceCode', 'code' ] ),
                'raw'          => $row,
            ];
        }
        return $out;
    }

    private static function pick_int( array $row, array $keys ) {
        foreach ( $keys as $k ) {
            if ( isset( $row[ $k ] ) && is_numeric( $row[ $k ] ) ) {
                return (int) $row[ $k ];
            }
        }
        return 0;
    }

    private static function pick_str( array $row, array $keys ) {
        foreach ( $keys as $k ) {
            if ( isset( $row[ $k ] ) && is_string( $row[ $k ] ) && trim( $row[ $k ] ) !== '' ) {
                return trim( $row[ $k ] );
            }
        }
        return '';
    }

    private static function format_error( array $response ) {
        if ( ! empty( $response['success'] ) ) {
            return '';
        }
        $code   = (int) ( $response['code'] ?? 0 );
        $error  = isset( $response['error'] ) ? (string) $response['error'] : '';
        $raw    = isset( $response['raw'] )   ? (string) $response['raw']   : '';
        $detail = trim( preg_replace( '/\s+/', ' ', $error !== '' ? $error : $raw ) );
        if ( $detail === '' ) {
            $detail = '(empty response)';
        }
        if ( strlen( $detail ) > 500 ) {
            $detail = substr( $detail, 0, 497 ) . '...';
        }
        return sprintf( 'HTTP %d POST %s — %s', $code, self::PATH, $detail );
    }
}
