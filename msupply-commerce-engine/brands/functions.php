<?php
/**
 * Procedural API for the Brand module.
 *
 * Thin wrappers around the MSCE\Brands\* classes so themes/snippets can call
 * the operations without knowing the namespace. PSR-4 autoloads classes only;
 * this file is explicitly required by Plugin::boot().
 *
 * @package MSCE
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'msce_extract_unique_brands' ) ) {
    /** @return string[] */
    function msce_extract_unique_brands() {
        return \MSCE\Brands\BrandImporter::all_unique_makes();
    }
}

if ( ! function_exists( 'msce_normalize_brand_name' ) ) {
    function msce_normalize_brand_name( $make ) {
        return \MSCE\Brands\BrandAliasManager::normalize( $make );
    }
}
