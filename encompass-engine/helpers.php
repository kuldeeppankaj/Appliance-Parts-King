<?php
/**
 * Theme-facing helper API.
 *
 * A small, namespace-free contract that theme templates use to pull Encompass
 * data, so presentation code never has to touch the plugin's DI container or
 * class names. Each helper returns a typed DTO (or null/array) and degrades
 * safely to null/empty if the plugin isn't booted.
 *
 * Templates stay pure presentation:
 *
 *   $part = encompass_final_part( $basePN, $mfgCode, $partNumber );
 *   if ( $part ) { echo esc_html( $part->description() ); }
 *
 * @package EncompassEngine
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'encompass_search' ) ) {
	/**
	 * @param string $term Search term.
	 * @return \EncompassEngine\Model\SearchResult|null
	 */
	function encompass_search( $term ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return null;
		}
		return encompass_engine()->service( \EncompassEngine\Repository\SearchRepository::class )->search( $term );
	}
}

if ( ! function_exists( 'encompass_part' ) ) {
	/**
	 * First matching part for the identifiers.
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number.
	 * @return \EncompassEngine\Model\Part|null
	 */
	function encompass_part( $base_pn, $mfg_code, $part_number ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return null;
		}
		return encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class )->find( $base_pn, $mfg_code, $part_number );
	}
}

if ( ! function_exists( 'encompass_final_part' ) ) {
	/**
	 * Resolved part (follows the out-of-stock subPart chain).
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number.
	 * @return \EncompassEngine\Model\Part|null
	 */
	function encompass_final_part( $base_pn, $mfg_code, $part_number ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return null;
		}
		return encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class )->final_part( $base_pn, $mfg_code, $part_number );
	}
}

if ( ! function_exists( 'encompass_parts' ) ) {
	/**
	 * All parts returned for the identifiers (an info lookup can return several).
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number / SKU.
	 * @return \EncompassEngine\Model\Part[]
	 */
	function encompass_parts( $base_pn, $mfg_code, $part_number ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return array();
		}
		return encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class )->parts( $base_pn, $mfg_code, $part_number );
	}
}

if ( ! function_exists( 'encompass_frequently_purchased' ) ) {
	/**
	 * Frequently-purchased-together parts for a base part number (JSON.FBT).
	 *
	 * @param string $base_pn Base part number of the current part.
	 * @return array<int, array<string,mixed>> Raw FBT part rows.
	 */
	function encompass_frequently_purchased( $base_pn ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return array();
		}
		return encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class )->frequentlyPurchased( $base_pn );
	}
}

if ( ! function_exists( 'encompass_live_stock' ) ) {
	/**
	 * Real-time stock (never cached).
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number.
	 * @return int
	 */
	function encompass_live_stock( $base_pn, $mfg_code, $part_number ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return 0;
		}
		return encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class )->live_stock( $base_pn, $mfg_code, $part_number );
	}
}

if ( ! function_exists( 'encompass_model' ) ) {
	/**
	 * @param string $model_id  Model id.
	 * @param string $variation Optional variation.
	 * @return \EncompassEngine\Model\ModelDetail|null
	 */
	function encompass_model( $model_id, $variation = '' ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return null;
		}
		return encompass_engine()->service( \EncompassEngine\Repository\ModelRepository::class )->find( $model_id, $variation );
	}
}

if ( ! function_exists( 'encompass_model_exploded_reference' ) ) {
	/**
	 * @param string $model_id Model id.
	 * @return array{brandCode:string, explodedViewID:string}|null
	 */
	function encompass_model_exploded_reference( $model_id ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return null;
		}
		return encompass_engine()->service( \EncompassEngine\Repository\ModelRepository::class )->exploded_reference( $model_id );
	}
}

if ( ! function_exists( 'encompass_assemblies' ) ) {
	/**
	 * Assembly list for a model's exploded view.
	 *
	 * @param string $brand_code       Manufacturer code.
	 * @param string $exploded_view_id Exploded view id.
	 * @return array
	 */
	function encompass_assemblies( $brand_code, $exploded_view_id ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return array();
		}
		return encompass_engine()->service( \EncompassEngine\Repository\AssemblyRepository::class )->list_for( $brand_code, $exploded_view_id );
	}
}

if ( ! function_exists( 'encompass_assembly_view' ) ) {
	/**
	 * @param string $brand_code       Manufacturer code.
	 * @param string $exploded_view_id Exploded view id.
	 * @param string $assembly_id      Assembly id.
	 * @return \EncompassEngine\Model\AssemblyView|null
	 */
	function encompass_assembly_view( $brand_code, $exploded_view_id, $assembly_id ) {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return null;
		}
		return encompass_engine()->service( \EncompassEngine\Repository\AssemblyRepository::class )->view( $brand_code, $exploded_view_id, $assembly_id );
	}
}

if ( ! function_exists( 'encompass_brands' ) ) {
	/**
	 * @return \EncompassEngine\Model\Brand[]
	 */
	function encompass_brands() {
		if ( ! function_exists( 'encompass_engine' ) ) {
			return array();
		}
		return encompass_engine()->service( \EncompassEngine\Repository\BrandRepository::class )->all();
	}
}
