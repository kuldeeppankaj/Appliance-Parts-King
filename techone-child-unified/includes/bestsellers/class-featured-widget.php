<?php
/**
 * Elementor widget "Featured Products": a slider of parts taken from chosen categories (with category tabs) or from a
 * list of part IDs / part numbers, with a yellow title tab, arrows, autoplay and full styling / responsive controls.
 *
 * Lives in the child theme and is independent of the mSupply Commerce Engine plugin: it only READS the catalogue
 * tables (see class-data.php). Loaded only when Elementor is active.
 *
 * @package TechOneChildUnified
 */

namespace TechOneChildUnified\Bestsellers;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Background;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Typography;
use Elementor\Widget_Base;

defined( 'ABSPATH' ) || exit;

class Featured_Widget extends Widget_Base {

	const STYLE_HANDLE  = 'apk-featured';
	const SCRIPT_HANDLE = 'apk-featured';

	public function get_name() {
		return 'apk_featured';
	}

	public function get_title() {
		return __( 'Featured Products', 'techone' );
	}

	public function get_icon() {
		return 'eicon-slider-push';
	}

	public function get_categories() {
		return array( 'apk', 'general' );
	}

	public function get_keywords() {
		return array( 'featured', 'products', 'slider', 'carousel', 'parts', 'categories', 'shop' );
	}

	public function get_style_depends() {
		return array( self::STYLE_HANDLE );
	}

	public function get_script_depends() {
		return array( self::SCRIPT_HANDLE );
	}

	protected function register_controls() {
		// Each group on its own: a problem in one is logged and skipped instead of ending in an HTTP 500 that leaves
		// the Elementor panel loading forever.
		foreach ( array( 'controls_source', 'controls_header', 'controls_slider', 'controls_cards', 'style_container', 'style_header', 'style_tabs', 'style_nav', 'style_cards', 'style_image', 'style_text', 'style_button' ) as $group ) {
			try {
				$this->$group();
			} catch ( \Throwable $e ) {
				error_log( '[apk-widgets] featured controls "' . $group . '" failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/** The picker list comes from the database: if that fails the widget still loads (with an empty list). */
	private function safe_category_options() {
		try {
			return Data::category_options();
		} catch ( \Throwable $e ) {
			error_log( '[apk-widgets] category list failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return array();
		}
	}

	// =================================================================== CONTENT

	private function controls_source() {
		$d = Featured_Block::defaults();
		$this->start_controls_section( 'section_source', array(
			'label' => __( 'Products', 'techone' ),
			'tab'   => Controls_Manager::TAB_CONTENT,
		) );

		$this->add_control( 'source', array(
			'label'   => __( 'Show parts from', 'techone' ),
			'type'    => Controls_Manager::SELECT,
			'default' => $d['source'],
			'options' => array(
				'categories' => __( 'Categories', 'techone' ),
				'parts'      => __( 'Part IDs / part numbers', 'techone' ),
			),
		) );

		$this->add_control( 'categories', array(
			'label'       => __( 'Categories', 'techone' ),
			'type'        => Controls_Manager::SELECT2,
			'multiple'    => true,
			'options'     => $this->safe_category_options(),
			'label_block' => true,
			'description' => __( 'Pick one or more. Each one becomes a tab (and the "All" tab mixes them).', 'techone' ),
			'condition'   => array( 'source' => 'categories' ),
		) );

		$this->add_control( 'category_text', array(
			'label'       => __( 'Or type categories', 'techone' ),
			'type'        => Controls_Manager::TEXTAREA,
			'rows'        => 2,
			'placeholder' => 'appliance-parts, Refrigeration, 12',
			'description' => __( 'Category slug, name or ID, comma separated. Added after the ones picked above.', 'techone' ),
			'condition'   => array( 'source' => 'categories' ),
		) );

		$this->add_control( 'manual_ids', array(
			'label'       => __( 'Part IDs or part numbers', 'techone' ),
			'type'        => Controls_Manager::TEXTAREA,
			'rows'        => 4,
			'placeholder' => '1520, W10300, sku:12345',
			'description' => __( 'Comma or line separated. A number is a part ID (see mSupply Engine → Parts); anything else is a part number. Prefix "sku:" to force a part number that is only digits. The order you type is the order shown.', 'techone' ),
			'condition'   => array( 'source' => 'parts' ),
		) );

		$this->add_control( 'limit', array(
			'label'       => __( 'Number of parts', 'techone' ),
			'type'        => Controls_Manager::NUMBER,
			'min'         => 1,
			'max'         => 60,
			'default'     => $d['limit'],
			'description' => __( 'Per category (and in the "All" tab) when showing categories; in total for a part list.', 'techone' ),
		) );

		$this->add_control( 'order', array(
			'label'     => __( 'Order', 'techone' ),
			'type'      => Controls_Manager::SELECT,
			'default'   => $d['order'],
			'options'   => array(
				'default'    => __( 'Shop order (in stock first, A-Z)', 'techone' ),
				'price_asc'  => __( 'Price: low to high', 'techone' ),
				'price_desc' => __( 'Price: high to low', 'techone' ),
				'newest'     => __( 'Newest first', 'techone' ),
			),
			'condition' => array( 'source' => 'categories' ),
		) );

		$this->add_control( 'in_stock_only', array(
			'label'        => __( 'Only parts in stock', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => $d['in_stock_only'],
			'condition'    => array( 'source' => 'categories' ),
		) );

		$this->add_control( 'exclude_ids', array(
			'label'       => __( 'Never show (IDs / part numbers)', 'techone' ),
			'type'        => Controls_Manager::TEXTAREA,
			'rows'        => 2,
			'description' => __( 'Comma separated.', 'techone' ),
		) );

		$this->add_control( 'cache_hours', array(
			'label'       => __( 'Refresh the lists every (hours)', 'techone' ),
			'type'        => Controls_Manager::NUMBER,
			'min'         => 0,
			'max'         => 48,
			'default'     => $d['cache_hours'],
			'description' => __( '0 = on every page view (slower).', 'techone' ),
			'condition'   => array( 'source' => 'categories' ),
		) );

		$this->end_controls_section();
	}

	private function controls_header() {
		$d = Featured_Block::defaults();
		$this->start_controls_section( 'section_header', array(
			'label' => __( 'Header', 'techone' ),
			'tab'   => Controls_Manager::TAB_CONTENT,
		) );

		$this->add_control( 'show_header', array(
			'label'        => __( 'Show title tab', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => $d['show_header'],
		) );
		$this->add_control( 'title', array(
			'label'       => __( 'Title', 'techone' ),
			'type'        => Controls_Manager::TEXT,
			'default'     => __( 'Featured Products', 'techone' ),
			'label_block' => true,
			'condition'   => array( 'show_header' => 'yes' ),
		) );
		$this->add_control( 'title_tag', array(
			'label'     => __( 'Title HTML tag', 'techone' ),
			'type'      => Controls_Manager::SELECT,
			'default'   => $d['title_tag'],
			'options'   => array( 'h1' => 'H1', 'h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4', 'h5' => 'H5', 'h6' => 'H6', 'div' => 'div', 'span' => 'span', 'p' => 'p' ),
			'condition' => array( 'show_header' => 'yes' ),
		) );
		$this->add_control( 'show_tabs', array(
			'label'        => __( 'Show category tabs', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => $d['show_tabs'],
			'condition'    => array( 'source' => 'categories' ),
		) );
		$this->add_control( 'all_label', array(
			'label'     => __( '"All" tab text', 'techone' ),
			'type'      => Controls_Manager::TEXT,
			'default'   => __( 'All', 'techone' ),
			'condition' => array( 'source' => 'categories', 'show_tabs' => 'yes' ),
		) );
		$this->add_control( 'show_nav', array(
			'label'        => __( 'Show arrows', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => $d['show_nav'],
		) );

		$this->end_controls_section();
	}

	private function controls_slider() {
		$d = Featured_Block::defaults();
		$this->start_controls_section( 'section_slider', array(
			'label' => __( 'Slider', 'techone' ),
			'tab'   => Controls_Manager::TAB_CONTENT,
		) );

		$this->add_responsive_control( 'slides', array(
			'label'          => __( 'Slides per view', 'techone' ),
			'type'           => Controls_Manager::SELECT,
			'default'        => '5',
			'tablet_default' => '3',
			'mobile_default' => '1',
			'options'        => array( '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6', '7' => '7', '8' => '8' ),
			'selectors'      => array( '{{WRAPPER}} .apk-fp' => '--apk-fp-per-view: {{VALUE}};' ),
		) );
		$this->add_control( 'scroll_by', array(
			'label'       => __( 'Slides to move per click', 'techone' ),
			'type'        => Controls_Manager::NUMBER,
			'min'         => 1,
			'max'         => 6,
			'default'     => $d['scroll_by'],
		) );
		$this->add_control( 'loop', array(
			'label'        => __( 'Loop (go round at the ends)', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => $d['loop'],
		) );
		$this->add_control( 'autoplay', array(
			'label'        => __( 'Autoplay', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => $d['autoplay'],
		) );
		$this->add_control( 'autoplay_speed', array(
			'label'     => __( 'Autoplay speed (ms)', 'techone' ),
			'type'      => Controls_Manager::NUMBER,
			'min'       => 1000,
			'max'       => 30000,
			'step'      => 500,
			'default'   => $d['autoplay_speed'],
			'condition' => array( 'autoplay' => 'yes' ),
		) );
		$this->add_control( 'pause_hover', array(
			'label'        => __( 'Pause on hover', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => $d['pause_hover'],
			'condition'    => array( 'autoplay' => 'yes' ),
		) );

		$this->end_controls_section();
	}

	private function controls_cards() {
		$d = Featured_Block::defaults();
		$this->start_controls_section( 'section_cards', array(
			'label' => __( 'Cards', 'techone' ),
			'tab'   => Controls_Manager::TAB_CONTENT,
		) );

		foreach ( array(
			'show_image'  => __( 'Image', 'techone' ),
			'show_brand'  => __( 'Brand', 'techone' ),
			'show_title'  => __( 'Title', 'techone' ),
			'show_part'   => __( 'Part number', 'techone' ),
			'show_stock'  => __( 'Stock label', 'techone' ),
			'show_price'  => __( 'Price', 'techone' ),
			'show_button' => __( 'Button', 'techone' ),
		) as $key => $label ) {
			$this->add_control( $key, array(
				/* translators: %s: element name */
				'label'        => sprintf( __( 'Show %s', 'techone' ), strtolower( $label ) ),
				'type'         => Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => $d[ $key ],
			) );
		}

		$this->add_control( 'price_suffix', array(
			'label'     => __( 'Text after the price', 'techone' ),
			'type'      => Controls_Manager::TEXT,
			'default'   => $d['price_suffix'],
			'condition' => array( 'show_price' => 'yes' ),
		) );
		$this->add_control( 'card_title_tag', array(
			'label'     => __( 'Card title HTML tag', 'techone' ),
			'type'      => Controls_Manager::SELECT,
			'default'   => $d['card_title_tag'],
			'options'   => array( 'h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4', 'h5' => 'H5', 'h6' => 'H6', 'div' => 'div', 'p' => 'p' ),
			'condition' => array( 'show_title' => 'yes' ),
		) );
		$this->add_control( 'button_text', array(
			'label'       => __( 'Button text', 'techone' ),
			'type'        => Controls_Manager::TEXT,
			'default'     => __( 'View Product', 'techone' ),
			'label_block' => true,
			'condition'   => array( 'show_button' => 'yes' ),
		) );
		$this->add_control( 'new_tab', array(
			'label'        => __( 'Open product in a new tab', 'techone' ),
			'type'         => Controls_Manager::SWITCHER,
			'return_value' => 'yes',
			'default'      => '',
		) );

		$this->end_controls_section();
	}

	// ===================================================================== STYLE

	private function dims( $id, $label, $selector, $css, $units = array( 'px', 'em', '%' ) ) {
		$this->add_responsive_control( $id, array(
			'label'      => $label,
			'type'       => Controls_Manager::DIMENSIONS,
			'size_units' => $units,
			'selectors'  => array( $selector => $css . ': {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ),
		) );
	}

	private function color( $id, $label, $selector, $css = 'color', $extra = array() ) {
		$this->add_control( $id, array_merge( array(
			'label'     => $label,
			'type'      => Controls_Manager::COLOR,
			'selectors' => array( $selector => $css . ': {{VALUE}};' ),
		), $extra ) );
	}

	private function style_container() {
		$this->start_controls_section( 'style_container', array(
			'label' => __( 'Section', 'techone' ),
			'tab'   => Controls_Manager::TAB_STYLE,
		) );
		$this->color( 'accent', __( 'Accent colour (tab, line, button)', 'techone' ), '{{WRAPPER}} .apk-fp', '--apk-fp-accent' );
		$this->add_group_control( Group_Control_Background::get_type(), array(
			'name'     => 'container_bg',
			'types'    => array( 'classic', 'gradient' ),
			'selector' => '{{WRAPPER}} .apk-fp',
		) );
		$this->add_group_control( Group_Control_Border::get_type(), array( 'name' => 'container_border', 'selector' => '{{WRAPPER}} .apk-fp' ) );
		$this->dims( 'container_radius', __( 'Border radius', 'techone' ), '{{WRAPPER}} .apk-fp', 'border-radius', array( 'px', '%' ) );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), array( 'name' => 'container_shadow', 'selector' => '{{WRAPPER}} .apk-fp' ) );
		$this->add_control( 'item_line_color', array(
			'label'     => __( 'Line between slides', 'techone' ),
			'type'      => Controls_Manager::COLOR,
			'selectors' => array( '{{WRAPPER}} .apk-fp__item' => 'border-right-color: {{VALUE}};' ),
		) );
		$this->end_controls_section();
	}

	private function style_header() {
		$this->start_controls_section( 'style_header', array(
			'label' => __( 'Header and title tab', 'techone' ),
			'tab'   => Controls_Manager::TAB_STYLE,
		) );
		$this->color( 'head_bg', __( 'Bar background', 'techone' ), '{{WRAPPER}} .apk-fp__head', 'background-color' );
		$this->color( 'head_line_color', __( 'Line colour', 'techone' ), '{{WRAPPER}} .apk-fp__head', 'border-bottom-color' );
		$this->add_control( 'head_line_width', array(
			'label'      => __( 'Line thickness', 'techone' ),
			'type'       => Controls_Manager::SLIDER,
			'range'      => array( 'px' => array( 'min' => 0, 'max' => 10 ) ),
			'size_units' => array( 'px' ),
			'selectors'  => array( '{{WRAPPER}} .apk-fp__head' => 'border-bottom-width: {{SIZE}}{{UNIT}};' ),
		) );
		$this->add_control( 'heading_tab', array( 'label' => __( 'Title tab', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before' ) );
		$this->color( 'tab_bg', __( 'Tab background', 'techone' ), '{{WRAPPER}} .apk-fp__tab', 'background-color' );
		$this->color( 'tab_color', __( 'Title colour', 'techone' ), '{{WRAPPER}} .apk-fp__tab' );
		$this->add_group_control( Group_Control_Typography::get_type(), array( 'name' => 'tab_typo', 'selector' => '{{WRAPPER}} .apk-fp__tab' ) );
		$this->add_responsive_control( 'tab_width', array(
			'label'      => __( 'Tab minimum width', 'techone' ),
			'type'       => Controls_Manager::SLIDER,
			'size_units' => array( 'px', '%' ),
			'range'      => array( 'px' => array( 'min' => 0, 'max' => 600 ), '%' => array( 'min' => 0, 'max' => 100 ) ),
			'selectors'  => array( '{{WRAPPER}} .apk-fp__tab' => 'min-width: {{SIZE}}{{UNIT}};' ),
		) );
		$this->dims( 'tab_padding', __( 'Tab padding', 'techone' ), '{{WRAPPER}} .apk-fp__tab', 'padding', array( 'px', 'em' ) );
		$this->color( 'tab_corner', __( 'Corner mark colour', 'techone' ), '{{WRAPPER}} .apk-fp__tab::after', 'background', array(
			'selectors' => array( '{{WRAPPER}} .apk-fp__tab::after' => 'background: linear-gradient(225deg, {{VALUE}} 50%, transparent 50%);' ),
		) );
		$this->end_controls_section();
	}

	private function style_tabs() {
		$this->start_controls_section( 'style_tabs', array(
			'label' => __( 'Category tabs', 'techone' ),
			'tab'   => Controls_Manager::TAB_STYLE,
		) );
		$this->add_group_control( Group_Control_Typography::get_type(), array( 'name' => 'ctab_typo', 'selector' => '{{WRAPPER}} .apk-fp__t' ) );
		$this->start_controls_tabs( 'ctab_state' );
		$this->start_controls_tab( 'ctab_normal', array( 'label' => __( 'Normal', 'techone' ) ) );
		$this->color( 'ctab_color', __( 'Text colour', 'techone' ), '{{WRAPPER}} .apk-fp__t' );
		$this->color( 'ctab_bg', __( 'Background', 'techone' ), '{{WRAPPER}} .apk-fp__t', 'background-color' );
		$this->end_controls_tab();
		$this->start_controls_tab( 'ctab_hover_tab', array( 'label' => __( 'Hover', 'techone' ) ) );
		$this->color( 'ctab_color_hover', __( 'Text colour', 'techone' ), '{{WRAPPER}} .apk-fp__t:hover' );
		$this->color( 'ctab_bg_hover', __( 'Background', 'techone' ), '{{WRAPPER}} .apk-fp__t:hover', 'background-color' );
		$this->end_controls_tab();
		$this->start_controls_tab( 'ctab_active_tab', array( 'label' => __( 'Active', 'techone' ) ) );
		$this->color( 'ctab_color_active', __( 'Text colour', 'techone' ), '{{WRAPPER}} .apk-fp__t.is-active' );
		$this->color( 'ctab_bg_active', __( 'Background', 'techone' ), '{{WRAPPER}} .apk-fp__t.is-active', 'background-color' );
		$this->end_controls_tab();
		$this->end_controls_tabs();
		$this->dims( 'ctab_padding', __( 'Padding', 'techone' ), '{{WRAPPER}} .apk-fp__t', 'padding', array( 'px', 'em' ) );
		$this->dims( 'ctab_radius', __( 'Border radius', 'techone' ), '{{WRAPPER}} .apk-fp__t', 'border-radius', array( 'px', '%' ) );
		$this->end_controls_section();
	}

	private function style_nav() {
		$this->start_controls_section( 'style_nav', array(
			'label'     => __( 'Arrows', 'techone' ),
			'tab'       => Controls_Manager::TAB_STYLE,
			'condition' => array( 'show_nav' => 'yes' ),
		) );
		$this->color( 'nav_color', __( 'Colour', 'techone' ), '{{WRAPPER}} .apk-fp__prev, {{WRAPPER}} .apk-fp__next' );
		$this->color( 'nav_hover', __( 'Hover colour', 'techone' ), '{{WRAPPER}} .apk-fp__prev:hover, {{WRAPPER}} .apk-fp__next:hover' );
		$this->color( 'nav_bg', __( 'Background', 'techone' ), '{{WRAPPER}} .apk-fp__prev, {{WRAPPER}} .apk-fp__next', 'background-color' );
		$this->add_responsive_control( 'nav_size', array(
			'label'      => __( 'Size', 'techone' ),
			'type'       => Controls_Manager::SLIDER,
			'size_units' => array( 'px' ),
			'range'      => array( 'px' => array( 'min' => 16, 'max' => 60 ) ),
			'selectors'  => array( '{{WRAPPER}} .apk-fp__prev, {{WRAPPER}} .apk-fp__next' => 'width: {{SIZE}}{{UNIT}}; height: {{SIZE}}{{UNIT}};' ),
		) );
		$this->dims( 'nav_radius', __( 'Border radius', 'techone' ), '{{WRAPPER}} .apk-fp__prev, {{WRAPPER}} .apk-fp__next', 'border-radius', array( 'px', '%' ) );
		$this->end_controls_section();
	}

	private function style_cards() {
		$this->start_controls_section( 'style_cards', array(
			'label' => __( 'Cards', 'techone' ),
			'tab'   => Controls_Manager::TAB_STYLE,
		) );
		$this->color( 'card_bg', __( 'Background', 'techone' ), '{{WRAPPER}} .apk-fp__card', 'background-color' );
		$this->dims( 'card_padding', __( 'Padding', 'techone' ), '{{WRAPPER}} .apk-fp__card', 'padding', array( 'px', 'em' ) );
		$this->dims( 'card_radius', __( 'Border radius', 'techone' ), '{{WRAPPER}} .apk-fp__card', 'border-radius', array( 'px', '%' ) );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), array( 'name' => 'card_shadow_hover', 'label' => __( 'Hover shadow', 'techone' ), 'selector' => '{{WRAPPER}} .apk-fp__card:hover' ) );
		$this->end_controls_section();
	}

	private function style_image() {
		$this->start_controls_section( 'style_image', array(
			'label'     => __( 'Image', 'techone' ),
			'tab'       => Controls_Manager::TAB_STYLE,
			'condition' => array( 'show_image' => 'yes' ),
		) );
		$this->add_responsive_control( 'image_height', array(
			'label'      => __( 'Height', 'techone' ),
			'type'       => Controls_Manager::SLIDER,
			'size_units' => array( 'px', 'vh' ),
			'range'      => array( 'px' => array( 'min' => 80, 'max' => 600 ), 'vh' => array( 'min' => 5, 'max' => 70 ) ),
			'default'    => array( 'size' => 290, 'unit' => 'px' ),
			'selectors'  => array( '{{WRAPPER}} .apk-fp__img' => 'height: {{SIZE}}{{UNIT}};' ),
		) );
		$this->add_control( 'image_fit', array(
			'label'     => __( 'Image fit', 'techone' ),
			'type'      => Controls_Manager::SELECT,
			'default'   => 'cover',
			'options'   => array( 'cover' => __( 'Cover (fill)', 'techone' ), 'contain' => __( 'Contain (whole picture)', 'techone' ), 'fill' => __( 'Stretch', 'techone' ) ),
			'selectors' => array( '{{WRAPPER}} .apk-fp__img img' => 'object-fit: {{VALUE}};' ),
		) );
		$this->color( 'image_bg', __( 'Image background', 'techone' ), '{{WRAPPER}} .apk-fp__img', 'background-color' );
		$this->dims( 'image_radius', __( 'Border radius', 'techone' ), '{{WRAPPER}} .apk-fp__img, {{WRAPPER}} .apk-fp__img img', 'border-radius', array( 'px', '%' ) );
		$this->add_responsive_control( 'image_gap', array(
			'label'      => __( 'Space below the image', 'techone' ),
			'type'       => Controls_Manager::SLIDER,
			'size_units' => array( 'px' ),
			'range'      => array( 'px' => array( 'min' => 0, 'max' => 60 ) ),
			'selectors'  => array( '{{WRAPPER}} .apk-fp__img' => 'margin-bottom: {{SIZE}}{{UNIT}};' ),
		) );
		$this->end_controls_section();
	}

	private function style_text() {
		$this->start_controls_section( 'style_text', array(
			'label' => __( 'Title, price, brand and part', 'techone' ),
			'tab'   => Controls_Manager::TAB_STYLE,
		) );
		$this->add_control( 'heading_title', array( 'label' => __( 'Product title', 'techone' ), 'type' => Controls_Manager::HEADING ) );
		$this->add_group_control( Group_Control_Typography::get_type(), array( 'name' => 'title_typo', 'selector' => '{{WRAPPER}} .apk-fp__title' ) );
		$this->color( 'title_color', __( 'Colour', 'techone' ), '{{WRAPPER}} .apk-fp__title a' );
		$this->color( 'title_hover', __( 'Hover colour', 'techone' ), '{{WRAPPER}} .apk-fp__title a:hover' );
		$this->add_control( 'text_align', array(
			'label'     => __( 'Alignment', 'techone' ),
			'type'      => Controls_Manager::CHOOSE,
			'options'   => array(
				'left'   => array( 'title' => __( 'Left', 'techone' ), 'icon' => 'eicon-text-align-left' ),
				'center' => array( 'title' => __( 'Center', 'techone' ), 'icon' => 'eicon-text-align-center' ),
				'right'  => array( 'title' => __( 'Right', 'techone' ), 'icon' => 'eicon-text-align-right' ),
			),
			'selectors' => array( '{{WRAPPER}} .apk-fp__body' => 'text-align: {{VALUE}};' ),
		) );
		$this->add_control( 'heading_price', array( 'label' => __( 'Price', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before' ) );
		$this->add_group_control( Group_Control_Typography::get_type(), array( 'name' => 'price_typo', 'selector' => '{{WRAPPER}} .apk-fp__price, {{WRAPPER}} .apk-fp__price .amount, {{WRAPPER}} .apk-fp__price bdi, {{WRAPPER}} .apk-fp__suffix' ) );
		$this->color( 'price_color', __( 'Colour', 'techone' ), '{{WRAPPER}} .apk-fp__price, {{WRAPPER}} .apk-fp__price .amount, {{WRAPPER}} .apk-fp__price bdi, {{WRAPPER}} .apk-fp__suffix' );
		$this->add_control( 'heading_meta', array( 'label' => __( 'Brand and part number', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before' ) );
		$this->add_group_control( Group_Control_Typography::get_type(), array( 'name' => 'meta_typo', 'selector' => '{{WRAPPER}} .apk-fp__brand, {{WRAPPER}} .apk-fp__part' ) );
		$this->color( 'meta_color', __( 'Colour', 'techone' ), '{{WRAPPER}} .apk-fp__brand, {{WRAPPER}} .apk-fp__part' );
		$this->color( 'stock_in_color', __( 'In stock colour', 'techone' ), '{{WRAPPER}} .apk-fp__stock.is-in', 'color', array( 'condition' => array( 'show_stock' => 'yes' ) ) );
		$this->color( 'stock_out_color', __( 'Out of stock colour', 'techone' ), '{{WRAPPER}} .apk-fp__stock.is-out', 'color', array( 'condition' => array( 'show_stock' => 'yes' ) ) );
		$this->end_controls_section();
	}

	private function style_button() {
		$this->start_controls_section( 'style_button', array(
			'label'     => __( 'Button', 'techone' ),
			'tab'       => Controls_Manager::TAB_STYLE,
			'condition' => array( 'show_button' => 'yes' ),
		) );
		$this->add_group_control( Group_Control_Typography::get_type(), array( 'name' => 'btn_typo', 'selector' => '{{WRAPPER}} .apk-fp__btn' ) );
		$this->start_controls_tabs( 'btn_tabs' );
		$this->start_controls_tab( 'btn_normal', array( 'label' => __( 'Normal', 'techone' ) ) );
		$this->color( 'btn_bg', __( 'Background', 'techone' ), '{{WRAPPER}} .apk-fp__btn', 'background-color' );
		$this->color( 'btn_color', __( 'Text colour', 'techone' ), '{{WRAPPER}} .apk-fp__btn' );
		$this->end_controls_tab();
		$this->start_controls_tab( 'btn_hover_tab', array( 'label' => __( 'Hover', 'techone' ) ) );
		$this->color( 'btn_bg_hover', __( 'Background', 'techone' ), '{{WRAPPER}} .apk-fp__btn:hover', 'background-color' );
		$this->color( 'btn_color_hover', __( 'Text colour', 'techone' ), '{{WRAPPER}} .apk-fp__btn:hover' );
		$this->end_controls_tab();
		$this->end_controls_tabs();
		$this->add_group_control( Group_Control_Border::get_type(), array( 'name' => 'btn_border', 'selector' => '{{WRAPPER}} .apk-fp__btn', 'separator' => 'before' ) );
		$this->dims( 'btn_radius', __( 'Border radius', 'techone' ), '{{WRAPPER}} .apk-fp__btn', 'border-radius', array( 'px', '%' ) );
		$this->dims( 'btn_padding', __( 'Padding', 'techone' ), '{{WRAPPER}} .apk-fp__btn', 'padding', array( 'px', 'em' ) );
		$this->end_controls_section();
	}

	// ==================================================================== RENDER

	protected function render() {
		$settings = $this->get_settings_for_display();
		$editor   = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->editor ) && \Elementor\Plugin::$instance->editor->is_edit_mode();
		try {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside Featured_Block::html()
			echo Featured_Block::render_settings( is_array( $settings ) ? $settings : array(), $editor );
		} catch ( \Throwable $e ) {
			// A database problem must never break the page or the Elementor preview.
			error_log( '[apk-widgets] featured render failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			if ( $editor ) {
				echo '<div class="apk-fp apk-fp--empty"><p class="apk-fp__empty">' . esc_html__( 'Featured Products could not load its data (see the PHP error log).', 'techone' ) . '</p></div>';
			}
		}
	}
}
