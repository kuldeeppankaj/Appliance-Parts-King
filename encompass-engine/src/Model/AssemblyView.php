<?php
/**
 * A single viewed assembly / exploded diagram (JSON.MODEL.INFORMATION,
 * action=viewAssembly).
 *
 * Wraps the `data` block. The API returns the assembly object under
 * data.assembly, holding the diagram image (ImageUrl), the HotSpots overlay
 * and a `Parts` list. Each part row is shaped { Sku, Tag, Description, ... }
 * (Sku resolves full part info via PartRepository).
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Model;

defined( 'ABSPATH' ) || exit;

class AssemblyView extends DataObject {

	/**
	 * The assembly object (the API returns it under data.assembly).
	 *
	 * @return array
	 */
	public function assembly() {
		$a = $this->get( 'assembly', array() );
		return is_array( $a ) ? $a : array();
	}

	/**
	 * Part rows on this assembly: { Sku, Tag, Description, PartId, ... }.
	 *
	 * @return array<int, array>
	 */
	public function parts() {
		$assembly = $this->assembly();
		return isset( $assembly['Parts'] ) && is_array( $assembly['Parts'] ) ? $assembly['Parts'] : array();
	}

	public function name() {
		$assembly = $this->assembly();
		return isset( $assembly['Name'] ) ? (string) $assembly['Name'] : '';
	}

	public function image_url() {
		$assembly = $this->assembly();
		return isset( $assembly['ImageUrl'] ) ? (string) $assembly['ImageUrl'] : '';
	}

	/**
	 * Hotspot definitions used to draw the interactive diagram overlay.
	 *
	 * @return array
	 */
	public function hotspots() {
		$assembly = $this->assembly();
		return isset( $assembly['HotSpots'] ) && is_array( $assembly['HotSpots'] ) ? $assembly['HotSpots'] : array();
	}

	public function exists() {
		return ! empty( $this->assembly() );
	}

	public function has_parts() {
		return ! empty( $this->parts() );
	}
}
