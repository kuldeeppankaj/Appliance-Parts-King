<?php
/**
 * Bestseller Products and Featured Products - Elementor widgets (child theme, independent of the plugins).
 *
 * The widget code and styling live here. The product details and the "most purchased" ranking are read from the
 * database (the catalogue tables and the orders); no plugin file is changed or required.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/bestsellers/class-data.php';
require_once __DIR__ . '/bestsellers/class-block.php';
require_once __DIR__ . '/bestsellers/class-featured-block.php';
require_once __DIR__ . '/bestsellers/class-module.php';

\TechOneChildUnified\Bestsellers\Module::register();
