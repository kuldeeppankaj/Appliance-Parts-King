<?php
/**
 * Logical cache groups.
 *
 * One group per kind of Encompass payload — mirrors the subfolders the theme
 * created under /include/db/ (brands, search, model-details, assemblies,
 * assemblies-details, partsinformation). Grouping lets the admin flush, say,
 * just search results without nuking everything, and keeps TTLs per-kind.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Cache;

defined( 'ABSPATH' ) || exit;

class Groups {

	const BRANDS            = 'brands';
	const SEARCH            = 'search';
	const MODEL             = 'model';
	const ASSEMBLIES        = 'assemblies';
	const ASSEMBLY_DETAILS  = 'assembly_details';
	const PARTS             = 'parts';

	/**
	 * All groups, for admin listing/flush controls.
	 *
	 * @return string[]
	 */
	public static function all() {
		return array(
			self::BRANDS,
			self::SEARCH,
			self::MODEL,
			self::ASSEMBLIES,
			self::ASSEMBLY_DETAILS,
			self::PARTS,
		);
	}
}
