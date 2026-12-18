<?php
/**
 * Result of a catalogue search (JSON.SEARCH).
 *
 * Wraps the full { status, data } response. `data` carries `parts` and
 * `models` lists plus `numberOfParts` / `numberOfModels`. Search part rows are
 * lightweight (enough to build a PDP URL: basePN, partNumber, mfgCode, mfgName);
 * price/stock are fetched per-part separately via PartRepository.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Model;

defined( 'ABSPATH' ) || exit;

class SearchResult extends DataObject {

	const CODE_SUCCESS    = 100;
	const CODE_NO_RESULTS = -204;

	public function error_code() {
		return (int) $this->get( 'status.errorCode', 0 );
	}

	public function is_success() {
		return self::CODE_SUCCESS === $this->error_code();
	}

	public function has_no_results() {
		return self::CODE_NO_RESULTS === $this->error_code();
	}

	/**
	 * Part rows, each wrapped as a Part DTO.
	 *
	 * @return Part[]
	 */
	public function parts() {
		$rows = $this->get( 'data.parts', array() );
		return is_array( $rows ) ? array_map( static function ( $row ) {
			return new Part( is_array( $row ) ? $row : array() );
		}, $rows ) : array();
	}

	/**
	 * Model rows (raw): each has at least { id, model, numberOfParts }.
	 *
	 * @return array<int, array>
	 */
	public function models() {
		$rows = $this->get( 'data.models', array() );
		return is_array( $rows ) ? $rows : array();
	}

	public function number_of_parts() {
		return (int) $this->get( 'data.numberOfParts', count( $this->get( 'data.parts', array() ) ) );
	}

	public function number_of_models() {
		return (int) $this->get( 'data.numberOfModels', count( $this->get( 'data.models', array() ) ) );
	}
}
