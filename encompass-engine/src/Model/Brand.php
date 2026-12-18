<?php
/**
 * A manufacturer/brand entry.
 *
 * Encompass brand records are simply { "id": "WHI", "name": "Whirlpool" }.
 * Note: a single id can map to several display names (e.g. WHI → Whirlpool,
 * Amana, Maytag, KitchenAid…), so the list legitimately contains duplicate ids.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Model;

defined( 'ABSPATH' ) || exit;

class Brand extends DataObject {

	/**
	 * Manufacturer code (e.g. "WHI").
	 *
	 * @return string
	 */
	public function id() {
		return $this->str( 'id' );
	}

	/**
	 * Display name (e.g. "Whirlpool").
	 *
	 * @return string
	 */
	public function name() {
		return $this->str( 'name' );
	}
}
