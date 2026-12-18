<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

defined( 'ABSPATH' ) || exit;

/**
 * Real-time WC customer → Zoho CRM Contacts sync.
 *
 *   sync_user(user_id)          create-or-update from a WP_User
 *   sync_guest_from_order(...)  create-or-fetch from a guest checkout
 *   delete_user(user_id)        remove from Zoho when the WP user is deleted
 *   bulk_sync_all()             paginated walk for the manual button
 *
 * Identity resolution for registered users:
 *   - `zoho_user_id` user_meta is authoritative.
 *   - Missing? Search Zoho by Email before creating.
 *
 * Guest checkout path:
 *   - No WP user exists. The checkout flow calls sync_guest_from_order with
 *     the WC_Order; we either resolve an existing Zoho contact via the
 *     Zoho Function (theme parity) or via direct CRM email search, then
 *     store the resulting contact id on the ORDER's meta (`zoho_user_id`)
 *     so the order sync can attach the lookup.
 *
 * Triggers (registered in register()):
 *   - user_register                          → create
 *   - profile_update                         → update
 *   - woocommerce_customer_save_address      → update (billing/shipping change)
 *   - delete_user                            → delete
 */
final class ZohoContactSync {

    const META_USER_ZOHO_ID  = 'zoho_user_id';     // user meta
    const META_ORDER_GUEST_ZOHO_ID = 'zoho_user_id'; // order meta (theme parity)

    /** @var ZohoApi */
    private $api;

    public function __construct( ?ZohoApi $api = null ) {
        $this->api = $api ?: new ZohoApi();
    }

    public function register() {
        add_action( 'user_register',                       [ $this, 'on_user_save' ], 20, 1 );
        add_action( 'profile_update',                      [ $this, 'on_user_save' ], 20, 1 );
        add_action( 'woocommerce_customer_save_address',   [ $this, 'on_address_save' ], 20, 2 );
        add_action( 'delete_user',                         [ $this, 'on_user_delete' ], 10, 1 );
    }

    // ── hook handlers ─────────────────────────────────────────────────

    public function on_user_save( $user_id ) {
        if ( ! self::enabled() ) {
            return;
        }
        $this->sync_user( (int) $user_id );
    }

    public function on_address_save( $user_id, $load_address ) {
        if ( ! self::enabled() ) {
            return;
        }
        // load_address tells WC whether billing or shipping changed —
        // either way, push the whole contact again.
        $this->sync_user( (int) $user_id );
    }

    public function on_user_delete( $user_id ) {
        if ( ! self::enabled() ) {
            return;
        }
        $this->delete_user( (int) $user_id );
    }

    // ── core operations ────────────────────────────────────────────────

    public function sync_user( $user_id ) {
        $user = get_userdata( (int) $user_id );
        if ( ! $user instanceof \WP_User ) {
            return [ 'ok' => false, 'action' => '', 'zoho_id' => '', 'error' => 'WP user not found' ];
        }
        $payload = ZohoFieldMap::contact_payload_from_user( $user );
        $zoho_id = (string) get_user_meta( $user_id, self::META_USER_ZOHO_ID, true );

        if ( $zoho_id === '' ) {
            $zoho_id = $this->search_by_email( (string) $user->user_email );
            if ( $zoho_id !== '' ) {
                update_user_meta( $user_id, self::META_USER_ZOHO_ID, $zoho_id );
            }
        }

        if ( $zoho_id !== '' ) {
            $response = $this->api->put( 'Contacts/' . rawurlencode( $zoho_id ), [ 'data' => [ $payload ] ] );
            ZohoLogger::log( [
                'entity_type'       => ZohoLogger::ENTITY_CONTACT,
                'wc_id'             => (int) $user_id,
                'zoho_id'           => $zoho_id,
                'action'            => ZohoLogger::ACTION_UPDATE,
                'status'            => $response['success'] ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
                'request_payload'   => [ 'data' => [ $payload ] ],
                'response_payload'  => $response['body'],
                'error_message'     => $response['error'],
                'duration_ms'       => $response['duration_ms'],
            ] );
            return [ 'ok' => (bool) $response['success'], 'action' => ZohoLogger::ACTION_UPDATE, 'zoho_id' => $zoho_id, 'error' => $response['error'] ];
        }

        $response = $this->api->post( 'Contacts', [ 'data' => [ $payload ] ] );
        $new_id   = ZohoProductSync::extract_record_id( $response['body'] );
        if ( $response['success'] && $new_id !== '' ) {
            update_user_meta( $user_id, self::META_USER_ZOHO_ID, $new_id );
        }
        ZohoLogger::log( [
            'entity_type'       => ZohoLogger::ENTITY_CONTACT,
            'wc_id'             => (int) $user_id,
            'zoho_id'           => $new_id,
            'action'            => ZohoLogger::ACTION_CREATE,
            'status'            => $response['success'] && $new_id !== '' ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
            'request_payload'   => [ 'data' => [ $payload ] ],
            'response_payload'  => $response['body'],
            'error_message'     => $response['error'],
            'duration_ms'       => $response['duration_ms'],
        ] );
        return [ 'ok' => $response['success'] && $new_id !== '', 'action' => ZohoLogger::ACTION_CREATE, 'zoho_id' => $new_id, 'error' => $response['error'] ];
    }

    /**
     * Guest checkout: no WP user. Try the Zoho Function path first (theme
     * parity), fall back to direct CRM POST. Stores the resolved contact id
     * on the ORDER meta so ZohoOrderSync can attach it.
     */
    public function sync_guest_from_order( \WC_Order $order ) {
        $order_id = (int) $order->get_id();
        $existing = (string) $order->get_meta( self::META_ORDER_GUEST_ZOHO_ID );
        if ( $existing !== '' ) {
            return [ 'ok' => true, 'action' => 'skipped', 'zoho_id' => $existing, 'error' => '' ];
        }

        $payload = ZohoFieldMap::contact_payload_from_order( $order );

        // Path 1: deployed Zoho Function for "contact creation based on site".
        // Falls through to direct CRM if function key not configured or call fails.
        $cred = ZohoAuth::credentials();
        if ( $cred['functions_api_key'] !== '' ) {
            $resp = $this->api->functions_get(
                'https://www.zohoapis.com/crm/v7/functions/contact_creation_based_on_site/actions/execute',
                $payload
            );
            $zoho_id = self::extract_function_contact_id( $resp['body'] );
            if ( $zoho_id !== '' ) {
                $order->update_meta_data( self::META_ORDER_GUEST_ZOHO_ID, $zoho_id );
                $order->save();
                ZohoLogger::log( [
                    'entity_type'       => ZohoLogger::ENTITY_CONTACT,
                    'wc_id'             => $order_id,
                    'zoho_id'           => $zoho_id,
                    'action'            => 'guest_function',
                    'status'            => ZohoLogger::STATUS_SUCCESS,
                    'request_payload'   => $payload,
                    'response_payload'  => $resp['body'],
                    'duration_ms'       => $resp['duration_ms'],
                ] );
                return [ 'ok' => true, 'action' => 'guest_function', 'zoho_id' => $zoho_id, 'error' => '' ];
            }
            // Function call didn't return an id — log the body for debugging and
            // fall through to direct CRM POST so the order still syncs.
            ZohoLogger::log( [
                'entity_type'       => ZohoLogger::ENTITY_CONTACT,
                'wc_id'             => $order_id,
                'action'            => 'guest_function',
                'status'            => ZohoLogger::STATUS_FAILED,
                'request_payload'   => $payload,
                'response_payload'  => $resp['body'],
                'error_message'     => $resp['error'] ?: 'no contact id in function response',
                'duration_ms'       => $resp['duration_ms'],
            ] );
        }

        // Path 2: direct CRM. Search by email first, create if not found.
        $email  = (string) $payload['Email'];
        $zoho_id= $email !== '' ? $this->search_by_email( $email ) : '';
        if ( $zoho_id !== '' ) {
            $order->update_meta_data( self::META_ORDER_GUEST_ZOHO_ID, $zoho_id );
            $order->save();
            return [ 'ok' => true, 'action' => 'guest_match', 'zoho_id' => $zoho_id, 'error' => '' ];
        }
        $response = $this->api->post( 'Contacts', [ 'data' => [ $payload ] ] );
        $new_id   = ZohoProductSync::extract_record_id( $response['body'] );
        if ( $response['success'] && $new_id !== '' ) {
            $order->update_meta_data( self::META_ORDER_GUEST_ZOHO_ID, $new_id );
            $order->save();
        }
        ZohoLogger::log( [
            'entity_type'       => ZohoLogger::ENTITY_CONTACT,
            'wc_id'             => $order_id,
            'zoho_id'           => $new_id,
            'action'            => 'guest_create',
            'status'            => $response['success'] && $new_id !== '' ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
            'request_payload'   => [ 'data' => [ $payload ] ],
            'response_payload'  => $response['body'],
            'error_message'     => $response['error'],
            'duration_ms'       => $response['duration_ms'],
        ] );
        return [ 'ok' => $response['success'] && $new_id !== '', 'action' => 'guest_create', 'zoho_id' => $new_id, 'error' => $response['error'] ];
    }

    public function delete_user( $user_id ) {
        $zoho_id = (string) get_user_meta( (int) $user_id, self::META_USER_ZOHO_ID, true );
        if ( $zoho_id === '' ) {
            return [ 'ok' => true, 'action' => '', 'zoho_id' => '', 'error' => 'no zoho id on meta' ];
        }
        $response = $this->api->delete( 'Contacts?ids=' . rawurlencode( $zoho_id ) );
        ZohoLogger::log( [
            'entity_type'       => ZohoLogger::ENTITY_CONTACT,
            'wc_id'             => (int) $user_id,
            'zoho_id'           => $zoho_id,
            'action'            => ZohoLogger::ACTION_DELETE,
            'status'            => $response['success'] ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
            'response_payload'  => $response['body'],
            'error_message'     => $response['error'],
            'duration_ms'       => $response['duration_ms'],
        ] );
        if ( $response['success'] ) {
            delete_user_meta( (int) $user_id, self::META_USER_ZOHO_ID );
        }
        return [ 'ok' => (bool) $response['success'], 'action' => ZohoLogger::ACTION_DELETE, 'zoho_id' => $zoho_id, 'error' => $response['error'] ];
    }

    /**
     * Walk every WP user (paginated) and sync. Used by the manual
     * "Sync all customers" button.
     *
     * @return array{scanned:int, synced:int, failed:int}
     */
    public function bulk_sync_all( $limit = 0 ) {
        $stats  = [ 'scanned' => 0, 'synced' => 0, 'failed' => 0 ];
        $paged  = 1;
        $per    = 50;
        while ( true ) {
            $users = get_users( [
                'number' => $per,
                'paged'  => $paged,
                'fields' => 'ID',
                'role__in' => [ 'customer', 'subscriber' ], // skip admin/editor roles
            ] );
            if ( empty( $users ) ) {
                break;
            }
            foreach ( $users as $uid ) {
                $stats['scanned']++;
                $r = $this->sync_user( (int) $uid );
                if ( $r['ok'] ) { $stats['synced']++; }
                else            { $stats['failed']++; }
                if ( $limit > 0 && $stats['scanned'] >= $limit ) {
                    return $stats;
                }
            }
            $paged++;
        }
        return $stats;
    }

    // ── helpers ────────────────────────────────────────────────────────

    private function search_by_email( $email ) {
        $email = trim( (string) $email );
        if ( $email === '' ) {
            return '';
        }
        $criteria = '(Email:equals:' . $email . ')';
        $response = $this->api->get( 'Contacts/search', [ 'criteria' => $criteria ] );
        if ( ! $response['success'] || empty( $response['body']['data'][0]['id'] ) ) {
            return '';
        }
        return (string) $response['body']['data'][0]['id'];
    }

    /** Theme-parity parser for the Zoho Function output (nested userMessage). */
    private static function extract_function_contact_id( $body ) {
        if ( ! is_array( $body ) ) {
            return '';
        }
        if ( isset( $body['details']['output'] ) ) {
            return (string) $body['details']['output'];
        }
        if ( isset( $body['response']['output'] ) ) {
            return (string) $body['response']['output'];
        }
        return '';
    }

    public static function enabled() {
        $cfg = get_option( ZohoAuth::OPTION_KEY, [] );
        if ( ! ZohoAuth::is_configured() ) {
            return false;
        }
        return ! isset( $cfg['sync_contacts'] ) ? true : ! empty( $cfg['sync_contacts'] );
    }
}
