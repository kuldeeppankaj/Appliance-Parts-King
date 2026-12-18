<?php
/**
 * Model information (JSON.MODEL.INFORMATION).
 *
 * Wraps the full { status, data } response. `data` carries the model's parts
 * list, the `explodedViewID` used to drive the exploded-view/assembly screens,
 * and assorted model metadata. Uncommon fields remain reachable via get().
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Model;

defined( 'ABSPATH' ) || exit;

class ModelDetail extends DataObject {

	const CODE_SUCCESS    = 100;
	const CODE_VARIATIONS = -206; // Model has multiple variations to choose from.

	public function error_code() {
		return (int) $this->get( 'status.errorCode', 0 );
	}

	public function is_success() {
		return self::CODE_SUCCESS === $this->error_code();
	}

	/**
	 * Model resolved to multiple variations the user must pick from.
	 *
	 * @return bool
	 */
	public function has_variations() {
		return self::CODE_VARIATIONS === $this->error_code();
	}

	/**
	 * Variation identifiers (when has_variations()).
	 *
	 * @return array
	 */
	public function variations() {
		$v = $this->get( 'data.variations', array() );
		return is_array( $v ) ? $v : array();
	}

	public function variation_image() {
		return (string) $this->get( 'data.variationImage', '' );
	}

	public function small_image_url() {
		return (string) $this->get( 'data.smallImageURL', '' );
	}

	/**
	 * The `data` block.
	 *
	 * @return array
	 */
	public function data() {
		$d = $this->get( 'data', array() );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Exploded-view id for this model (drives assembly lookups).
	 *
	 * @return string
	 */
	public function exploded_view_id() {
		return (string) $this->get( 'data.explodedViewID', '' );
	}

	/**
	 * Parts belonging to the model.
	 *
	 * @return array<int, array>
	 */
	public function parts() {
		$parts = $this->get( 'data.parts', array() );
		return is_array( $parts ) ? $parts : array();
	}
}
