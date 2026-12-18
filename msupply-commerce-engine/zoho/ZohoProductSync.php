<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

defined( 'ABSPATH' ) || exit;

/**
 * Real-time WC product → Zoho CRM Products sync.
 *
 *   sync_one(product_id)   create-or-update with SKU-based dedupe
 *   delete_one(product_id) remove from Zoho when the WC product is trashed
 *   bulk_sync_all()        paginated walk for the manual "sync everything" button
 *
 * Identity resolution:
 *   - `zoho_product_id` postmeta is the authoritative link to a Zoho record.
 *   - When that meta is missing, we search Zoho by `Product_Code` (the SKU)
 *     before creating — handles the case where someone created a product in
 *     Zoho first or where the meta got lost.
 *
 * Triggers (registered in register()):
 *   - woocommerce_new_product     → create
 *   - woocommerce_update_product  → update (the fast path)
 *   - save_post_product           → safety net for code-level edits
 *   - wp_trash_post / before_delete_post → delete (only when zoho_product_id is set)
 *
 * All hook callbacks check ZohoSyncToggles::products_enabled() so admin can
 * pause syncing without uninstalling.
 */
final class ZohoProductSync {

    const META_ZOHO_ID = 'zoho_product_id';

    /** @var ZohoApi */
    private $api;

    public function __construct( ?ZohoApi $api = null ) {
        $this->api = $api ?: new ZohoApi();
    }

    public function register() {
        // Real-time triggers
        add_action( 'woocommerce_new_product',    [ $this, 'on_save' ], 20, 1 );
        add_action( 'woocommerce_update_product', [ $this, 'on_save' ], 20, 1 );

        // Save fallback — catches edits made via wp_update_post / REST without
        // going through the WC product class. Gated on post_type=product.
        add_action( 'save_post_product', [ $this, 'on_save_post' ], 20, 1 );

        // Deletion: trash + permanent delete both flow through Zoho deletion.
        add_action( 'wp_trash_post',       [ $this, 'on_trash_or_delete' ], 10, 1 );
        add_action( 'before_delete_post',  [ $this, 'on_trash_or_delete' ], 10, 1 );
    }

    // ── hook handlers ─────────────────────────────────────────────────

    public function on_save( $product_id ) {
        if ( ! self::enabled() ) {
            return;
        }
        $this->sync_one( (int) $product_id );
    }

    public function on_save_post( $post_id ) {
        if ( ! self::enabled() ) {
            return;
        }
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
            return;
        }
        if ( get_post_type( $post_id ) !== 'product' ) {
            return;
        }
        $this->sync_one( (int) $post_id );
    }

    public function on_trash_or_delete( $post_id ) {
        if ( ! self::enabled() ) {
            return;
        }
        if ( get_post_type( $post_id ) !== 'product' ) {
            return;
        }
        $this->delete_one( (int) $post_id );
    }

    // ── core operations ────────────────────────────────────────────────

    /**
     * Push one product to Zoho. Decision tree:
     *   1. WC product → payload
     *   2. Look up zoho_product_id meta. Present? → PUT /Products/{id}
     *   3. Not present? Search by SKU.
     *      a. Found → reuse that id, store on meta, PUT
     *      b. Not found → POST /Products, capture new id, store on meta
     *
     * @return array{ok:bool, action:string, zoho_id:string, error:string}
     */
    public function sync_one( $product_id ) {
        $product_id = (int) $product_id;
        $product    = wc_get_product( $product_id );
        if ( ! $product instanceof \WC_Product ) {
            return [ 'ok' => false, 'action' => '', 'zoho_id' => '', 'error' => 'WC product not found' ];
        }

        $payload      = ZohoFieldMap::product_payload( $product );
        $zoho_id      = (string) get_post_meta( $product_id, self::META_ZOHO_ID, true );
        $sku          = (string) $product->get_sku();

        // Resolve Zoho id when we don't have it stored.
        if ( $zoho_id === '' && $sku !== '' ) {
            $found = $this->search_by_sku( $sku );
            if ( $found !== '' ) {
                $zoho_id = $found;
                update_post_meta( $product_id, self::META_ZOHO_ID, $zoho_id );
            }
        }

        if ( $zoho_id !== '' ) {
            $response = $this->api->put( 'Products/' . rawurlencode( $zoho_id ), [ 'data' => [ $payload ] ] );
            ZohoLogger::log( [
                'entity_type'       => ZohoLogger::ENTITY_PRODUCT,
                'wc_id'             => $product_id,
                'zoho_id'           => $zoho_id,
                'action'            => ZohoLogger::ACTION_UPDATE,
                'status'            => $response['success'] ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
                'request_payload'   => [ 'data' => [ $payload ] ],
                'response_payload'  => $response['body'],
                'error_message'     => $response['error'],
                'duration_ms'       => $response['duration_ms'],
            ] );
            return [
                'ok'      => (bool) $response['success'],
                'action'  => ZohoLogger::ACTION_UPDATE,
                'zoho_id' => $zoho_id,
                'error'   => $response['error'],
            ];
        }

        // Create path.
        $response = $this->api->post( 'Products', [ 'data' => [ $payload ] ] );
        $new_id   = self::extract_record_id( $response['body'] );
        if ( $response['success'] && $new_id !== '' ) {
            update_post_meta( $product_id, self::META_ZOHO_ID, $new_id );
        }
        ZohoLogger::log( [
            'entity_type'       => ZohoLogger::ENTITY_PRODUCT,
            'wc_id'             => $product_id,
            'zoho_id'           => $new_id,
            'action'            => ZohoLogger::ACTION_CREATE,
            'status'            => $response['success'] && $new_id !== '' ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
            'request_payload'   => [ 'data' => [ $payload ] ],
            'response_payload'  => $response['body'],
            'error_message'     => $response['error'],
            'duration_ms'       => $response['duration_ms'],
        ] );
        return [
            'ok'      => $response['success'] && $new_id !== '',
            'action'  => ZohoLogger::ACTION_CREATE,
            'zoho_id' => $new_id,
            'error'   => $response['error'],
        ];
    }

    /** Delete the linked Zoho record (when zoho_product_id is on meta). */
    public function delete_one( $product_id ) {
        $zoho_id = (string) get_post_meta( (int) $product_id, self::META_ZOHO_ID, true );
        if ( $zoho_id === '' ) {
            return [ 'ok' => true, 'action' => '', 'zoho_id' => '', 'error' => 'no zoho id on meta' ];
        }
        $response = $this->api->delete( 'Products?ids=' . rawurlencode( $zoho_id ) );
        ZohoLogger::log( [
            'entity_type'       => ZohoLogger::ENTITY_PRODUCT,
            'wc_id'             => (int) $product_id,
            'zoho_id'           => $zoho_id,
            'action'            => ZohoLogger::ACTION_DELETE,
            'status'            => $response['success'] ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
            'response_payload'  => $response['body'],
            'error_message'     => $response['error'],
            'duration_ms'       => $response['duration_ms'],
        ] );
        if ( $response['success'] ) {
            delete_post_meta( (int) $product_id, self::META_ZOHO_ID );
        }
        return [
            'ok'      => (bool) $response['success'],
            'action'  => ZohoLogger::ACTION_DELETE,
            'zoho_id' => $zoho_id,
            'error'   => $response['error'],
        ];
    }

    /**
     * Walk every published WC product and sync. Used by the manual
     * "Sync all products" button. Paginated to stay within memory bounds.
     *
     * @param int $limit Stop after N products processed (0 = no cap).
     * @return array{scanned:int, synced:int, failed:int, skipped:int}
     */
    public function bulk_sync_all( $limit = 0 ) {
        $stats   = [ 'scanned' => 0, 'synced' => 0, 'failed' => 0, 'skipped' => 0 ];
        $page    = 1;
        $per     = 50;
        while ( true ) {
            $args = [
                'limit'   => $per,
                'page'    => $page,
                'status'  => [ 'publish', 'draft', 'pending', 'private' ],
                'return'  => 'ids',
            ];
            $ids = wc_get_products( $args );
            if ( empty( $ids ) ) {
                break;
            }
            foreach ( $ids as $id ) {
                $stats['scanned']++;
                $r = $this->sync_one( (int) $id );
                if ( $r['ok'] ) {
                    $stats['synced']++;
                } else {
                    $stats['failed']++;
                }
                if ( $limit > 0 && $stats['scanned'] >= $limit ) {
                    return $stats;
                }
            }
            $page++;
        }
        return $stats;
    }

    // ── helpers ────────────────────────────────────────────────────────

    private function search_by_sku( $sku ) {
        $sku = trim( (string) $sku );
        if ( $sku === '' ) {
            return '';
        }
        $criteria = '(Product_Code:equals:' . $sku . ')';
        $response = $this->api->get( 'Products/search', [ 'criteria' => $criteria ] );
        ZohoLogger::log( [
            'entity_type'       => ZohoLogger::ENTITY_PRODUCT,
            'action'            => ZohoLogger::ACTION_SEARCH,
            'status'            => $response['success'] ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
            'request_payload'   => [ 'criteria' => $criteria ],
            'response_payload'  => $response['body'],
            'error_message'     => $response['error'],
            'duration_ms'       => $response['duration_ms'],
        ] );
        if ( ! $response['success'] || empty( $response['body']['data'][0]['id'] ) ) {
            return '';
        }
        return (string) $response['body']['data'][0]['id'];
    }

    public static function extract_record_id( $body ) {
        if ( ! is_array( $body ) ) {
            return '';
        }
        $first = isset( $body['data'][0] ) ? $body['data'][0] : null;
        if ( ! is_array( $first ) ) {
            return '';
        }
        if ( isset( $first['details']['id'] ) ) {
            return (string) $first['details']['id'];
        }
        return isset( $first['id'] ) ? (string) $first['id'] : '';
    }

    public static function enabled() {
        $cfg = get_option( ZohoAuth::OPTION_KEY, [] );
        if ( ! ZohoAuth::is_configured() ) {
            return false;
        }
        return ! isset( $cfg['sync_products'] ) ? true : ! empty( $cfg['sync_products'] );
    }
}
