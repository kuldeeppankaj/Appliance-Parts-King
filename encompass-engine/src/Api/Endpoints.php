<?php
/**
 * Canonical Encompass operation registry.
 *
 * Maps each logical operation to its REST path and `programName`. This is the
 * single place these strings live — ending the copy-paste drift in the theme
 * (e.g. brand list was called both JSON.MFG.LIST and JSON.BRAND.LIST; order
 * create was JSON.ORDER.CREATE in one file and JSON.CREATE.ORDER in another).
 *
 * Values below were verified against the theme's actual API calls.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Api;

defined( 'ABSPATH' ) || exit;

class Endpoints {

	// Catalogue / discovery.
	const BRAND_LIST        = 'brand_list';
	const SEARCH            = 'search';
	const MODEL_PART_LIST   = 'model_part_list';
	const LIST_ASSEMBLIES   = 'list_assemblies';
	const VIEW_ASSEMBLY     = 'view_assembly';
	const PARTS_INFORMATION = 'parts_information';
	const FREQUENTLY_PURCHASED = 'frequently_purchased';

	// Order lifecycle.
	const CREATE_ORDER   = 'create_order';
	const ORDER_STATUS   = 'order_status';
	const CANCEL_ORDER   = 'cancel_order';
	const RETURN_REQUEST = 'return_request';
	const SHIP_TO        = 'ship_to';

	/**
	 * operation => [ 'path' => REST path, 'program' => programName ].
	 *
	 * @var array<string, array{path:string, program:string}>
	 */
	const MAP = array(
		self::BRAND_LIST        => array( 'path' => '/restfulservice/brandList', 'program' => 'JSON.MFG.LIST' ),
		self::SEARCH            => array( 'path' => '/restfulservice/search', 'program' => 'JSON.SEARCH' ),
		self::MODEL_PART_LIST   => array( 'path' => '/restfulservice/modelPartList', 'program' => 'JSON.MODEL.INFORMATION' ),
		self::LIST_ASSEMBLIES   => array( 'path' => '/restfulservice/explodedView/listAssemblies', 'program' => 'JSON.MODEL.INFORMATION' ),
		self::VIEW_ASSEMBLY     => array( 'path' => '/restfulservice/explodedView/viewAssembly', 'program' => 'JSON.MODEL.INFORMATION' ),
		self::PARTS_INFORMATION => array( 'path' => '/restfulservice/partsInformation', 'program' => 'JSON.ITEM.INFORMATION' ),
		self::FREQUENTLY_PURCHASED => array( 'path' => '/restfulservice/frequentlyPurchasedParts', 'program' => 'JSON.FBT' ),

		self::CREATE_ORDER   => array( 'path' => '/restfulservice/createOrder', 'program' => 'JSON.ORDER.CREATE' ),
		self::ORDER_STATUS   => array( 'path' => '/restfulservice/orderStatus', 'program' => 'JSON.ORDER.STATUS' ),
		self::CANCEL_ORDER   => array( 'path' => '/restfulservice/cancelOrder', 'program' => 'JSON.ORDER.CANCEL' ),
		self::RETURN_REQUEST => array( 'path' => '/restfulservice/returnRequest', 'program' => 'JSON.RETURN.REQUEST' ),
		self::SHIP_TO        => array( 'path' => '/restfulservice/shipto', 'program' => 'JSONShipTo' ),
	);

	/**
	 * Whether an operation is registered.
	 *
	 * @param string $operation Operation key.
	 * @return bool
	 */
	public static function exists( $operation ) {
		return isset( self::MAP[ $operation ] );
	}

	/**
	 * REST path for an operation.
	 *
	 * @param string $operation Operation key.
	 * @return string
	 */
	public static function path( $operation ) {
		return isset( self::MAP[ $operation ] ) ? self::MAP[ $operation ]['path'] : '';
	}

	/**
	 * programName for an operation.
	 *
	 * @param string $operation Operation key.
	 * @return string
	 */
	public static function program( $operation ) {
		return isset( self::MAP[ $operation ] ) ? self::MAP[ $operation ]['program'] : '';
	}
}
