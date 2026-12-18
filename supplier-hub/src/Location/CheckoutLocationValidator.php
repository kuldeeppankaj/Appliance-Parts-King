<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Inventory\InventoryAggregator;
use SupplierHub\Pricing\PricingEngine;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Module 5D — checkout enforcement by billing address.
 *
 * The final safety gate. When the customer reaches checkout we re-verify each
 * cart line's stock (and price) against the warehouse nearest to their BILLING
 * address — the authoritative delivery location — regardless of whatever
 * browsing location they had. Per confirmed business rules:
 *
 *   - In stock near billing            -> pass.
 *   - OOS at the line's supplier       -> try the OTHER supplier; if it has the
 *                                          same part in stock nearby, auto-switch
 *                                          and revalidate price.
 *   - OOS at BOTH suppliers            -> BLOCK the order; tell the customer the
 *                                          nearest location that does have it.
 *   - Price changed vs cart            -> surface the new price (informational).
 *
 * Self-gates: does nothing unless location inventory is enabled. Fail-open on
 * transient supplier/geocode errors so a glitch never blocks a legitimate sale.
 */
final class CheckoutLocationValidator {

	public function __construct(
		private readonly LocationStore $store,
		private readonly GeocoderInterface $geocoder,
		private readonly WarehouseLocator $locator,
		private readonly InventoryAggregator $inventory,
		private readonly PricingEngine $pricing,
		private readonly Settings $settings,
		private readonly Logger $logger,
	) {}

	public function register(): void {
		if ( ! $this->settings->location_inventory_enabled() ) {
			return;
		}
		// Runs during WooCommerce checkout validation. $data holds posted billing
		// fields; add errors to $errors to block the order.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validateCheckout' ), 20, 2 );
	}

	/**
	 * @param array    $data   Posted checkout fields.
	 * @param \WP_Error $errors Error bag; adding to it blocks the order.
	 */
	public function validateCheckout( $data, $errors ): void {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
			return;
		}

		// 1. Resolve billing address -> coordinates. If we can't geocode it, fail
		// open (don't block) — WooCommerce still has its own stock checks.
		$coords = $this->billingCoordinates( is_array( $data ) ? $data : array() );
		if ( null === $coords ) {
			return;
		}

		$outcomes = $this->evaluateCart( $coords );

		foreach ( $outcomes as $o ) {
			if ( 'switched' === $o['status'] ) {
				wc_add_notice(
					sprintf(
						/* translators: 1: product name, 2: supplier */
						esc_html__( '%1$s will now ship from our %2$s supplier (nearest stock to your address).', 'supplier-hub' ),
						esc_html( $o['name'] ),
						esc_html( $o['to_supplier_label'] )
					),
					'notice'
				);
			}

			if ( 'price_changed' === $o['status'] || ( isset( $o['price_changed'] ) && $o['price_changed'] ) ) {
				wc_add_notice(
					sprintf(
						/* translators: 1: product, 2: new price */
						esc_html__( 'The price of %1$s has updated to %2$s for your area.', 'supplier-hub' ),
						esc_html( $o['name'] ),
						wc_price( (float) $o['new_price'] )
					),
					'notice'
				);
			}

			if ( 'blocked' === $o['status'] ) {
				$msg = sprintf(
					/* translators: %s: product name */
					esc_html__( '%s is out of stock for your delivery address.', 'supplier-hub' ),
					esc_html( $o['name'] )
				);
				if ( ! empty( $o['nearest_available'] ) ) {
					$msg .= ' ' . sprintf(
						/* translators: %s: location */
						esc_html__( 'Nearest availability: %s. Please remove it or choose a different address.', 'supplier-hub' ),
						esc_html( $o['nearest_available'] )
					);
				} else {
					$msg .= ' ' . esc_html__( 'Please remove it to continue.', 'supplier-hub' );
				}
				$errors->add( 'shub_oos_' . sanitize_key( $o['sku'] ), $msg );
			}
		}
	}

	/**
	 * Evaluate every cart line against the billing coordinates.
	 *
	 * Returns a list of outcomes (one per affected line). Kept public + framework
	 * -light so it can be unit-tested with a stubbed cart.
	 *
	 * @param array<int, array<string,mixed>>|null $cartItems Optional injected
	 *        cart (for tests); defaults to WC()->cart items.
	 * @return array<int, array<string,mixed>>
	 */
	public function evaluateCart( Coordinates $coords, ?array $cartItems = null ): array {
		$items = null !== $cartItems ? $cartItems : ( WC()->cart ? WC()->cart->get_cart() : array() );

		$outcomes = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$outcome = $this->evaluateLine( $item, $coords );
			if ( null !== $outcome ) {
				$outcomes[] = $outcome;
			}
		}

		return $outcomes;
	}

	/**
	 * Evaluate a single cart line. Returns null when the line is fine (in stock
	 * near billing, price unchanged), else an outcome describing what happened.
	 *
	 * @param array<string,mixed> $item
	 * @return array<string,mixed>|null
	 */
	public function evaluateLine( array $item, Coordinates $coords ): ?array {
		$ref = $this->refFromCartItem( $item );
		if ( null === $ref ) {
			return null; // not a supplier-tracked line.
		}

		$name = $this->lineName( $item, $ref );
		$sku  = (string) ( $ref->sku ?? $ref->partNumber ?? $name );
		$qty  = (int) ( $item['quantity'] ?? 1 );

		// Sources to aggregate: the line's own ref, plus (for auto-switch) the
		// same part looked up at the OTHER supplier by part number.
		$sources = $this->sourcesFor( $ref );
		$inv     = $this->inventory->forRefs( $sources );

		// Fail open on a total supplier outage.
		if ( $inv->allFailed() ) {
			return null;
		}

		$shown        = (float) ( $item['shub_price'] ?? 0.0 );
		$lineSupplier = $this->lineSupplier( $item );

		// Nearest warehouse (any supplier) that actually has stock for the billing
		// address. This already spans both suppliers, so if the alternate supplier
		// is the closest in-stock option it surfaces here.
		$nearestInStock = $this->locator->nearestInStock( $inv->warehouses, $coords );

		if ( null !== $nearestInStock ) {
			$winner = $nearestInStock->supplier();

			// If the nearest in-stock warehouse belongs to a DIFFERENT supplier
			// than the cart line, that's an auto-switch: the item is still
			// available, just from the other supplier — revalidate price too.
			if ( '' !== $winner && '' !== $lineSupplier && $winner !== $lineSupplier ) {
				$out = $this->priceOutcome( $sources, $name, $sku, $shown, $qty ) ?? array( 'sku' => $sku, 'name' => $name );
				$out['status']            = 'switched';
				$out['to_supplier']       = $winner;
				$out['to_supplier_label'] = self::supplierLabel( $winner );
				return $out;
			}

			// Same supplier, in stock nearby — only flag a price change if any.
			return $this->priceOutcome( $sources, $name, $sku, $shown, $qty );
		}

		// Out of stock near billing at EVERY supplier -> BLOCK. Offer the nearest
		// location that does have it (even if far).
		$anyNearest = $this->locator->nearest( $inv->warehouses, $coords );
		return array(
			'status'            => 'blocked',
			'sku'               => $sku,
			'name'              => $name,
			'requested'         => $qty,
			'nearest_available' => ( $anyNearest && $anyNearest->available() > 0 ) ? $anyNearest->label() : '',
		);
	}

	/**
	 * Price-drift outcome for a line: compares the current Hub price to the price
	 * carried on the cart line. Returns null when unchanged (line is fine), else
	 * a 'price_changed' outcome carrying the new price.
	 *
	 * @param ProductRef[] $sources
	 * @return array<string,mixed>|null
	 */
	private function priceOutcome( array $sources, string $name, string $sku, float $shown, int $qty ): ?array {
		if ( $shown <= 0 ) {
			return null; // nothing to compare against.
		}

		$rv = $this->pricing->revalidate( $sources, $shown, max( 1, $qty ) );
		if ( empty( $rv['changed'] ) ) {
			return null;
		}

		$fresh = $rv['price'];
		return array(
			'status'        => 'price_changed',
			'sku'           => $sku,
			'name'          => $name,
			'price_changed' => true,
			'new_price'     => is_object( $fresh ) ? (float) $fresh->price : 0.0,
			'old_price'     => $shown,
		);
	}

	// -----------------------------------------------------------------------
	// Cart-line -> ProductRef
	// -----------------------------------------------------------------------

	/**
	 * Rebuild the supplier ProductRef from a cart line.
	 *
	 * @param array<string,mixed> $item
	 */
	private function refFromCartItem( array $item ): ?ProductRef {
		$supplier = $this->lineSupplier( $item );

		if ( SupplierKey::ENCOMPASS->value === $supplier ) {
			$meta = is_array( $item['custom_meta'] ?? null ) ? $item['custom_meta'] : array();
			$part = (string) ( $meta['product_id'] ?? $meta['partNumber'] ?? '' );
			$mfg  = (string) ( $meta['mfgCode'] ?? '' );
			$base = (string) ( $meta['basePN'] ?? '' );
			if ( '' === $part || '' === $mfg ) {
				return null;
			}
			return ProductRef::forEncompass( $base, $mfg, $part );
		}

		if ( SupplierKey::MSUPPLY->value === $supplier ) {
			// Catalogue part (no WC product behind the line): identity is on the cart line.
			if ( \SupplierHub\Cart\CatalogLine::isCatalogLine( $item ) ) {
				$snap = $item[ \SupplierHub\Cart\CatalogLine::KEY ];
				return ProductRef::forMSupply( (string) $snap['sku'], (string) ( $snap['make'] ?? '' ) );
			}

			$product_id = (int) ( $item['product_id'] ?? 0 );
			if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
				return null;
			}
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				return null;
			}
			$sku  = (string) $product->get_sku();
			$make = (string) get_post_meta( $product_id, '_msce_make', true );
			if ( '' === $sku ) {
				return null;
			}
			return ProductRef::forMSupply( $sku, $make );
		}

		return null;
	}

	/**
	 * Build the set of supplier refs to check for a line: the line's own ref,
	 * plus the same part number looked up at the OTHER supplier (so auto-switch
	 * can find alternate stock). Cross-supplier match is by part number / SKU.
	 *
	 * @return ProductRef[]
	 */
	private function sourcesFor( ProductRef $ref ): array {
		$sources = array( $ref );

		$part = (string) ( $ref->partNumber ?? $ref->sku ?? '' );
		if ( '' === $part ) {
			return $sources;
		}

		if ( SupplierKey::ENCOMPASS === $ref->supplier ) {
			// Alternate: mSupply by SKU (same part number).
			$sources[] = ProductRef::forMSupply( $part, (string) ( $ref->mfgCode ?? '' ) );
		} elseif ( SupplierKey::MSUPPLY === $ref->supplier ) {
			// Alternate: Encompass by part number (mfg code from make when present).
			$sources[] = ProductRef::forEncompass( '', (string) ( $ref->make ?? '' ), $part );
		}

		return $sources;
	}

	private function lineSupplier( array $item ): string {
		return (string) ( $item[ SupplierFlag::META_LINE ] ?? '' );
	}

	private function lineName( array $item, ProductRef $ref ): string {
		if ( ! empty( $item['shub_name'] ) ) {
			return (string) $item['shub_name'];
		}
		if ( isset( $item['data'] ) && is_object( $item['data'] ) && method_exists( $item['data'], 'get_name' ) ) {
			return (string) $item['data']->get_name();
		}
		return (string) ( $ref->partNumber ?? $ref->sku ?? 'This item' );
	}

	/**
	 * Geocode the posted billing address to coordinates. Prefers ZIP (cheap +
	 * cached), then city/state. Null when unresolvable.
	 *
	 * @param array<string,mixed> $data
	 */
	private function billingCoordinates( array $data ): ?Coordinates {
		$zip   = trim( (string) ( $data['billing_postcode'] ?? '' ) );
		$city  = trim( (string) ( $data['billing_city'] ?? '' ) );
		$state = trim( (string) ( $data['billing_state'] ?? '' ) );

		$queries = array();
		if ( '' !== $zip ) {
			$queries[] = substr( preg_replace( '/\D/', '', $zip ), 0, 5 );
		}
		if ( '' !== $city && '' !== $state ) {
			$queries[] = $city . ', ' . $state;
		} elseif ( '' !== $city ) {
			$queries[] = $city;
		}

		foreach ( $queries as $q ) {
			if ( '' === $q ) {
				continue;
			}
			$coords = $this->geocoder->geocode( $q );
			if ( null !== $coords ) {
				return $coords;
			}
		}

		// Fall back to the browsing location if billing couldn't be geocoded.
		$stored = $this->store->get();
		return $stored->hasCoordinates() ? $stored->coordinates : null;
	}

	public static function supplierLabel( string $key ): string {
		return SupplierKey::ENCOMPASS->value === $key ? 'Encompass' : ( SupplierKey::MSUPPLY->value === $key ? 'mSupply' : $key );
	}
}
