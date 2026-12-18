<?php

declare( strict_types=1 );

namespace SupplierHub\Suppliers;

use SupplierHub\Contracts\SupplierInterface;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Support\Settings;

/**
 * Holds the set of supplier adapters and answers "who is active right now?".
 *
 * "Active" = the adapter's underlying plugin is available AND the supplier is
 * enabled in Hub settings. The rest of the Hub asks the registry for the
 * enabled adapters and never instantiates a supplier directly.
 */
final class SupplierRegistry {

	/** @var array<string, SupplierInterface> keyed by SupplierKey value. */
	private array $suppliers = array();

	public function __construct( private readonly Settings $settings ) {}

	public function add( SupplierInterface $supplier ): void {
		$this->suppliers[ $supplier->key()->value ] = $supplier;
	}

	public function get( SupplierKey $key ): ?SupplierInterface {
		return $this->suppliers[ $key->value ] ?? null;
	}

	/**
	 * All registered adapters, regardless of state.
	 *
	 * @return SupplierInterface[]
	 */
	public function all(): array {
		return array_values( $this->suppliers );
	}

	/**
	 * Adapters that are both plugin-available and enabled in settings.
	 *
	 * @return SupplierInterface[]
	 */
	public function enabled(): array {
		return array_values(
			array_filter(
				$this->suppliers,
				fn ( SupplierInterface $s ): bool =>
					$this->settings->is_supplier_enabled( $s->key()->value ) && $s->isAvailable()
			)
		);
	}

	/**
	 * Diagnostic snapshot used by the spike / admin health view.
	 *
	 * @return array<string, array{label: string, available: bool, enabled: bool}>
	 */
	public function status(): array {
		$out = array();
		foreach ( $this->suppliers as $key => $supplier ) {
			$out[ $key ] = array(
				'label'     => $supplier->key()->label(),
				'available' => $supplier->isAvailable(),
				'enabled'   => $this->settings->is_supplier_enabled( $key ),
			);
		}

		return $out;
	}
}
