<?php
/**
 * A part / item from Encompass (parts-information payload, single part row).
 *
 * Field names mirror the live API exactly (verified against the theme PDP):
 * partDescription, detailedPartDescription, partPrice, availability,
 * availabilityByLocation[].{city,state,available}, smallImageURL, weight,
 * length/width/height (thousandths of an inch), mfgName, mfgCode, basePN,
 * partNumber, compatibleModels[].{id,model}, symptoms[].{id,description},
 * subPart (a "{3-char mfgCode}{partNumber}" replacement reference).
 *
 * This object is data-only. Presentation concerns (price markup, dimension
 * formatting, image fallback URL) stay in the view layer — exactly where the
 * theme did them — so the DTO stays reusable.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Model;

defined( 'ABSPATH' ) || exit;

class Part extends DataObject {

	public function basePN() {
		return $this->str( 'basePN' );
	}

	public function partNumber() {
		return $this->str( 'partNumber' );
	}

	public function mfgCode() {
		return $this->str( 'mfgCode' );
	}

	public function mfgName() {
		return $this->str( 'mfgName' );
	}

	public function description() {
		return $this->str( 'partDescription' );
	}

	public function detailedDescription() {
		return $this->str( 'detailedPartDescription' );
	}

	/**
	 * Raw catalogue price (pre-markup). Markup is applied in the view.
	 *
	 * @return float
	 */
	public function price() {
		return $this->float( 'partPrice' );
	}

	public function availability() {
		return $this->int( 'availability' );
	}

	public function isInStock() {
		return $this->availability() > 0;
	}

	/** Estimated availability date (ISO "Y-m-d"), or '' when not provided. */
	public function eta() {
		return $this->str( 'eta' );
	}

	/** Estimated delivery date (ISO "Y-m-d"), or '' when not provided. */
	public function estimatedDeliveryDate() {
		return $this->str( 'estimatedDeliveryDate' );
	}

	/**
	 * @return array<int, array{city?:string, state?:string, available?:int}>
	 */
	public function availabilityByLocation() {
		return $this->arr( 'availabilityByLocation' );
	}

	public function imageUrl() {
		return $this->str( 'smallImageURL' );
	}

	public function weight() {
		return $this->str( 'weight' );
	}

	public function length() {
		return $this->float( 'length' );
	}

	public function width() {
		return $this->float( 'width' );
	}

	public function height() {
		return $this->float( 'height' );
	}

	/**
	 * @return array<int, array{id?:string, model?:string}>
	 */
	public function compatibleModels() {
		return $this->arr( 'compatibleModels' );
	}

	/**
	 * @return array<int, array{id?:string, description?:string}>
	 */
	public function symptoms() {
		return $this->arr( 'symptoms' );
	}

	/**
	 * Replacement reference when out of stock: first 3 chars are the mfgCode,
	 * the remainder is the part number.
	 *
	 * @return string
	 */
	public function subPart() {
		return $this->str( 'subPart' );
	}

	public function hasSubPart() {
		return '' !== $this->subPart();
	}

	/**
	 * Whether this object actually holds a part (vs an empty placeholder).
	 *
	 * @return bool
	 */
	public function exists() {
		return ! empty( $this->data );
	}
}
