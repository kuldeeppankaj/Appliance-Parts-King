<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Pricing\PricingEngine;
use SupplierHub\Suppliers\SupplierRegistry;
use SupplierHub\Suppliers\EncompassAdapter;

/**
 * AJAX endpoint that returns live price + stock for a batch of model-detail parts.
 *
 * The model parts-list API returns only part number / description / image — no
 * price or stock. Fetching those for every part on page load would mean 50–100+
 * blocking API calls, so the model-details view renders the cards immediately and
 * this endpoint fills price/stock lazily, in small batches, for the parts the
 * customer is actually viewing.
 *
 * Request (admin-ajax, action=shub_model_part_status):
 *   nonce : wp nonce (SHUB_MODEL_PARTS_NONCE)
 *   parts : JSON array of { partNumber, basePN, mfgCode }
 *
 * Response: { ok:true, parts: { "<partNumber>": { price:"12.34", in_stock:bool } } }
 */
final class ModelPartsStatus {

	public const ACTION = 'shub_model_part_status';
	public const NONCE  = 'shub_model_parts';

	/** Cap per request so a huge page can't fan out unbounded API calls. */
	private const MAX_PER_BATCH = 12;

	public function __construct(
		private readonly SupplierRegistry $registry,
		private readonly PricingEngine $pricing,
	) {}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( ! function_exists( 'check_ajax_referer' ) || ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Invalid request.' ), 403 );
		}

		$raw = isset( $_POST['parts'] ) ? wp_unslash( (string) $_POST['parts'] ) : '';
		$req = json_decode( $raw, true );
		if ( ! is_array( $req ) ) {
			wp_send_json_error( array( 'message' => 'Bad payload.' ), 400 );
		}

		$adapter = $this->registry->get( SupplierKey::ENCOMPASS );
		if ( ! $adapter instanceof EncompassAdapter || ! $adapter->isAvailable() ) {
			wp_send_json_success( array( 'parts' => array() ) );
		}

		$out   = array();
		$count = 0;
		foreach ( $req as $row ) {
			if ( $count >= self::MAX_PER_BATCH ) {
				break;
			}
			if ( ! is_array( $row ) ) {
				continue;
			}
			$partNumber = (string) ( $row['partNumber'] ?? '' );
			$basePN     = (string) ( $row['basePN'] ?? '' );
			$mfgCode    = (string) ( $row['mfgCode'] ?? '' );
			if ( '' === $partNumber || '' === $mfgCode ) {
				continue;
			}
			++$count;

			$ref = ProductRef::forEncompass( $basePN, $mfgCode, $partNumber );

			try {
				$product = $adapter->getProduct( $ref );
			} catch ( \Throwable $e ) {
				$product = null;
			}

			$price   = '';
			$inStock = false;
			if ( $product instanceof UnifiedProduct ) {
				$quote = $this->pricing->priceForProduct( $product );
				if ( $quote->ok && $quote->price > 0 ) {
					$price = number_format( $quote->price, 2, '.', '' );
				}
				$avail   = $product->availability;
				$inStock = ( null === $avail ) ? true : ( $avail > 0 );
			}

			$out[ $partNumber ] = array(
				'price'    => $price,
				'in_stock' => $inStock,
			);
		}

		wp_send_json_success( array( 'parts' => $out ) );
	}
}
