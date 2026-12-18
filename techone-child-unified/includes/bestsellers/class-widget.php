<?php
/**
 * Elementor widget "Bestseller Products": the most purchased parts (read from the orders) or a hand-picked list,
 * in the shop's card design, with a header, a "View all" link and full styling / responsive controls.
 *
 * Lives in the child theme and is independent of the mSupply Commerce Engine plugin: it only READS the catalogue
 * tables and the orders (see class-data.php). Loaded only when Elementor is active.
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

class Widget extends Widget_Base {

    const STYLE_HANDLE = 'apk-bestsellers';

    public function get_name() {
        return 'apk_bestsellers';
    }

    public function get_title() {
        return __( 'Bestseller Products', 'techone' );
    }

    public function get_icon() {
        return 'eicon-products';
    }

    public function get_categories() {
        return [ 'apk', 'general' ];
    }

    public function get_keywords() {
        return [ 'bestseller', 'best seller', 'popular', 'products', 'parts', 'msupply', 'shop', 'most purchased' ];
    }

    public function get_style_depends() {
        return [ self::STYLE_HANDLE ];
    }

    protected function register_controls() {
        // Each group on its own: a problem in one is logged and skipped instead of ending in an HTTP 500 that leaves
        // the Elementor panel loading forever.
        foreach ( array( 'controls_source', 'controls_header', 'controls_cards', 'style_container', 'style_header', 'style_cards', 'style_image', 'style_text', 'style_button' ) as $group ) {
            try {
                $this->$group();
            } catch ( \Throwable $e ) {
                error_log( '[apk-widgets] bestseller controls "' . $group . '" failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
        }
    }

    // =================================================================== CONTENT

    private function status_options() {
        if ( function_exists( 'wc_get_order_statuses' ) ) {
            return (array) wc_get_order_statuses();
        }
        return [
            'wc-completed'  => __( 'Completed', 'techone' ),
            'wc-processing' => __( 'Processing', 'techone' ),
            'wc-on-hold'    => __( 'On hold', 'techone' ),
        ];
    }

    private function controls_source() {
        $d = Block::defaults();
        $this->start_controls_section( 'section_source', [
            'label' => __( 'Products', 'techone' ),
            'tab'   => Controls_Manager::TAB_CONTENT,
        ] );

        $this->add_control( 'source', [
            'label'       => __( 'Source', 'techone' ),
            'type'        => Controls_Manager::SELECT,
            'default'     => $d['source'],
            'options'     => [
                'dynamic' => __( 'Most purchased (automatic)', 'techone' ),
                'manual'  => __( 'Choose parts by ID / part number', 'techone' ),
            ],
            'description' => __( 'Automatic reads the orders and ranks the mSupply parts that were bought most.', 'techone' ),
        ] );

        $this->add_control( 'manual_ids', [
            'label'       => __( 'Part IDs or part numbers', 'techone' ),
            'type'        => Controls_Manager::TEXTAREA,
            'rows'        => 4,
            'placeholder' => '1520, W10300, sku:12345',
            'description' => __( 'Comma or line separated. A number is a part ID (see TechOne → Parts); anything else is a part number. Prefix "sku:" to force a part number that is only digits. The order you type is the order shown.', 'techone' ),
            'condition'   => [ 'source' => 'manual' ],
        ] );

        $this->add_control( 'limit', [
            'label'   => __( 'Number of products', 'techone' ),
            'type'    => Controls_Manager::NUMBER,
            'min'     => 1,
            'max'     => Data::MAX_LIMIT,
            'step'    => 1,
            'default' => $d['limit'],
        ] );

        $this->add_control( 'period_days', [
            'label'     => __( 'Sales period', 'techone' ),
            'type'      => Controls_Manager::SELECT,
            'default'   => (string) $d['period_days'],
            'options'   => [
                '0'   => __( 'All time', 'techone' ),
                '30'  => __( 'Last 30 days', 'techone' ),
                '90'  => __( 'Last 90 days', 'techone' ),
                '180' => __( 'Last 6 months', 'techone' ),
                '365' => __( 'Last 12 months', 'techone' ),
            ],
            'condition' => [ 'source' => 'dynamic' ],
        ] );

        $this->add_control( 'metric', [
            'label'     => __( 'Rank by', 'techone' ),
            'type'      => Controls_Manager::SELECT,
            'default'   => $d['metric'],
            'options'   => [
                'qty'    => __( 'Quantity sold', 'techone' ),
                'orders' => __( 'Number of orders', 'techone' ),
            ],
            'condition' => [ 'source' => 'dynamic' ],
        ] );

        $this->add_control( 'statuses', [
            'label'       => __( 'Count orders with status', 'techone' ),
            'type'        => Controls_Manager::SELECT2,
            'multiple'    => true,
            'default'     => $d['statuses'],
            'options'     => $this->status_options(),
            'label_block' => true,
            'condition'   => [ 'source' => 'dynamic' ],
        ] );

        $this->add_control( 'in_stock_only', [
            'label'        => __( 'Only parts in stock', 'techone' ),
            'type'         => Controls_Manager::SWITCHER,
            'label_on'     => __( 'Yes', 'techone' ),
            'label_off'    => __( 'No', 'techone' ),
            'return_value' => 'yes',
            'default'      => $d['in_stock_only'],
            'condition'    => [ 'source' => 'dynamic' ],
        ] );

        $this->add_control( 'fill', [
            'label'        => __( 'Fill up when there are fewer sales', 'techone' ),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => $d['fill'],
            'description'  => __( 'If fewer parts than the number above have been sold (a new shop), add in-stock parts from the shop so the section is never empty.', 'techone' ),
            'condition'    => [ 'source' => 'dynamic' ],
        ] );

        $this->add_control( 'exclude_ids', [
            'label'       => __( 'Never show (IDs / part numbers)', 'techone' ),
            'type'        => Controls_Manager::TEXTAREA,
            'rows'        => 2,
            'description' => __( 'Comma separated.', 'techone' ),
        ] );

        $this->add_control( 'cache_hours', [
            'label'       => __( 'Refresh the ranking every (hours)', 'techone' ),
            'type'        => Controls_Manager::NUMBER,
            'min'         => 0,
            'max'         => 48,
            'default'     => $d['cache_hours'],
            'description' => __( '0 = on every page view (slower). The ranking changes slowly, so a few hours is fine.', 'techone' ),
            'condition'   => [ 'source' => 'dynamic' ],
        ] );

        $this->end_controls_section();
    }

    private function controls_header() {
        $d = Block::defaults();
        $this->start_controls_section( 'section_header', [
            'label' => __( 'Header', 'techone' ),
            'tab'   => Controls_Manager::TAB_CONTENT,
        ] );

        $this->add_control( 'show_header', [
            'label'        => __( 'Show header', 'techone' ),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => $d['show_header'],
        ] );

        $this->add_control( 'title', [
            'label'       => __( 'Title', 'techone' ),
            'type'        => Controls_Manager::TEXT,
            'default'     => __( 'Bestseller Products', 'techone' ),
            'label_block' => true,
            'condition'   => [ 'show_header' => 'yes' ],
        ] );

        $this->add_control( 'title_tag', [
            'label'     => __( 'Title HTML tag', 'techone' ),
            'type'      => Controls_Manager::SELECT,
            'default'   => $d['title_tag'],
            'options'   => [ 'h1' => 'H1', 'h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4', 'h5' => 'H5', 'h6' => 'H6', 'div' => 'div', 'span' => 'span', 'p' => 'p' ],
            'condition' => [ 'show_header' => 'yes' ],
        ] );

        $this->add_control( 'show_link', [
            'label'        => __( 'Show "view all" link', 'techone' ),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => $d['show_link'],
            'condition'    => [ 'show_header' => 'yes' ],
        ] );

        $this->add_control( 'link_text', [
            'label'       => __( 'Link text', 'techone' ),
            'type'        => Controls_Manager::TEXT,
            'default'     => __( 'View All Bestsellers', 'techone' ),
            'label_block' => true,
            'condition'   => [ 'show_header' => 'yes', 'show_link' => 'yes' ],
        ] );

        $this->add_control( 'link', [
            'label'       => __( 'Link (empty = the shop)', 'techone' ),
            'type'        => Controls_Manager::URL,
            'placeholder' => Data::shop_url(),
            'default'     => [ 'url' => '', 'is_external' => false, 'nofollow' => false ],
            'condition'   => [ 'show_header' => 'yes', 'show_link' => 'yes' ],
        ] );

        $this->add_control( 'show_arrow', [
            'label'        => __( 'Show arrow', 'techone' ),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => $d['show_arrow'],
            'condition'    => [ 'show_header' => 'yes', 'show_link' => 'yes' ],
        ] );

        $this->end_controls_section();
    }

    private function controls_cards() {
        $d = Block::defaults();
        $this->start_controls_section( 'section_cards', [
            'label' => __( 'Cards', 'techone' ),
            'tab'   => Controls_Manager::TAB_CONTENT,
        ] );

        $this->add_responsive_control( 'columns', [
            'label'          => __( 'Columns', 'techone' ),
            'type'           => Controls_Manager::SELECT,
            'default'        => '4',
            'tablet_default' => '2',
            'mobile_default' => '1',
            'options'        => [ '1' => '1', '2' => '2', '3' => '3', '4' => '4', '5' => '5', '6' => '6' ],
            'selectors'      => [ '{{WRAPPER}} .apk-bs__grid' => '--apk-bs-cols: {{VALUE}};' ],
        ] );

        $this->add_responsive_control( 'gap', [
            'label'      => __( 'Space between cards', 'techone' ),
            'type'       => Controls_Manager::SLIDER,
            'size_units' => [ 'px', 'em' ],
            'range'      => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
            'default'    => [ 'size' => 16, 'unit' => 'px' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__grid' => 'gap: {{SIZE}}{{UNIT}};' ],
        ] );

        foreach ( [
            'show_image' => __( 'Image', 'techone' ),
            'show_brand' => __( 'Brand', 'techone' ),
            'show_title' => __( 'Title', 'techone' ),
            'show_part'  => __( 'Part number', 'techone' ),
            'show_stock' => __( 'Stock label', 'techone' ),
            'show_price' => __( 'Price', 'techone' ),
            'show_button' => __( 'Button', 'techone' ),
        ] as $key => $label ) {
            $this->add_control( $key, [
                'label'        => sprintf( /* translators: %s: element name */ __( 'Show %s', 'techone' ), strtolower( $label ) ),
                'type'         => Controls_Manager::SWITCHER,
                'return_value' => 'yes',
                'default'      => $d[ $key ],
            ] );
        }

        $this->add_control( 'card_title_tag', [
            'label'     => __( 'Card title HTML tag', 'techone' ),
            'type'      => Controls_Manager::SELECT,
            'default'   => $d['card_title_tag'],
            'options'   => [ 'h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4', 'h5' => 'H5', 'h6' => 'H6', 'div' => 'div', 'p' => 'p' ],
            'condition' => [ 'show_title' => 'yes' ],
        ] );

        $this->add_control( 'title_lines', [
            'label'      => __( 'Title lines (cut after)', 'techone' ),
            'type'       => Controls_Manager::SLIDER,
            'range'      => [ 'px' => [ 'min' => 1, 'max' => 6 ] ],
            'default'    => [ 'size' => 2 ],
            'size_units' => [ 'px' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs' => '--apk-bs-lines: {{SIZE}};' ],
            'condition'  => [ 'show_title' => 'yes' ],
        ] );

        $this->add_control( 'button_text', [
            'label'       => __( 'Button text', 'techone' ),
            'type'        => Controls_Manager::TEXT,
            'default'     => __( 'View Product', 'techone' ),
            'label_block' => true,
            'condition'   => [ 'show_button' => 'yes' ],
        ] );

        $this->add_control( 'new_tab', [
            'label'        => __( 'Open product in a new tab', 'techone' ),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => '',
        ] );

        $this->end_controls_section();
    }

    // ===================================================================== STYLE

    private function style_container() {
        $this->start_controls_section( 'style_container', [
            'label' => __( 'Section', 'techone' ),
            'tab'   => Controls_Manager::TAB_STYLE,
        ] );
        $this->add_control( 'accent', [
            'label'     => __( 'Accent colour (tab, line, button)', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs' => '--apk-bs-accent: {{VALUE}};' ],
        ] );
        $this->add_group_control( Group_Control_Background::get_type(), [
            'name'     => 'container_bg',
            'types'    => [ 'classic', 'gradient' ],
            'selector' => '{{WRAPPER}} .apk-bs',
        ] );
        $this->add_group_control( Group_Control_Border::get_type(), [
            'name'     => 'container_border',
            'selector' => '{{WRAPPER}} .apk-bs',
        ] );
        $this->add_responsive_control( 'container_radius', [
            'label'      => __( 'Border radius', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', '%' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->add_group_control( Group_Control_Box_Shadow::get_type(), [
            'name'     => 'container_shadow',
            'selector' => '{{WRAPPER}} .apk-bs',
        ] );
        $this->add_responsive_control( 'grid_padding', [
            'label'      => __( 'Padding around the cards', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', 'em', '%' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__grid' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->end_controls_section();
    }

    private function style_header() {
        $this->start_controls_section( 'style_header', [
            'label'     => __( 'Header', 'techone' ),
            'tab'       => Controls_Manager::TAB_STYLE,
            'condition' => [ 'show_header' => 'yes' ],
        ] );
        $this->add_control( 'head_bg', [
            'label'     => __( 'Bar background', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__head' => 'background-color: {{VALUE}};' ],
        ] );
        $this->add_control( 'head_line_color', [
            'label'     => __( 'Line colour', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__head' => 'border-bottom-color: {{VALUE}};' ],
        ] );
        $this->add_control( 'head_line_width', [
            'label'      => __( 'Line thickness', 'techone' ),
            'type'       => Controls_Manager::SLIDER,
            'range'      => [ 'px' => [ 'min' => 0, 'max' => 10 ] ],
            'size_units' => [ 'px' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__head' => 'border-bottom-width: {{SIZE}}{{UNIT}};' ],
        ] );
        $this->add_control( 'heading_tab', [ 'label' => __( 'Title tab', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before' ] );
        $this->add_control( 'tab_bg', [
            'label'     => __( 'Tab background', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__tab' => 'background-color: {{VALUE}};' ],
        ] );
        $this->add_control( 'tab_color', [
            'label'     => __( 'Title colour', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__tab' => 'color: {{VALUE}};' ],
        ] );
        $this->add_group_control( Group_Control_Typography::get_type(), [
            'name'     => 'tab_typo',
            'selector' => '{{WRAPPER}} .apk-bs__tab',
        ] );
        $this->add_responsive_control( 'tab_padding', [
            'label'      => __( 'Tab padding', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', 'em' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__tab' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->add_control( 'tab_slant', [
            'label'        => __( 'Slanted tab end', 'techone' ),
            'type'         => Controls_Manager::SWITCHER,
            'return_value' => 'yes',
            'default'      => 'yes',
            'selectors_dictionary' => [
                'yes' => 'polygon(0 0, 100% 0, calc(100% - 14px) 100%, 0 100%)',
                ''    => 'none',
            ],
            'selectors'    => [ '{{WRAPPER}} .apk-bs__tab' => 'clip-path: {{VALUE}};' ],
        ] );
        $this->add_control( 'heading_link', [ 'label' => __( '"View all" link', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before' ] );
        $this->add_group_control( Group_Control_Typography::get_type(), [
            'name'     => 'link_typo',
            'selector' => '{{WRAPPER}} .apk-bs__all',
        ] );
        $this->add_control( 'link_color', [
            'label'     => __( 'Link colour', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__all' => 'color: {{VALUE}};' ],
        ] );
        $this->add_control( 'link_hover', [
            'label'     => __( 'Link hover colour', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__all:hover' => 'color: {{VALUE}};' ],
        ] );
        $this->end_controls_section();
    }

    private function style_cards() {
        $this->start_controls_section( 'style_cards', [
            'label' => __( 'Cards', 'techone' ),
            'tab'   => Controls_Manager::TAB_STYLE,
        ] );
        $this->add_control( 'card_bg', [
            'label'     => __( 'Background', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__card' => 'background-color: {{VALUE}};' ],
        ] );
        $this->add_group_control( Group_Control_Border::get_type(), [
            'name'     => 'card_border',
            'selector' => '{{WRAPPER}} .apk-bs__card',
        ] );
        $this->add_responsive_control( 'card_radius', [
            'label'      => __( 'Border radius', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', '%' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__card' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->add_responsive_control( 'card_padding', [
            'label'      => __( 'Padding', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', 'em' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__card' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->add_group_control( Group_Control_Box_Shadow::get_type(), [
            'name'     => 'card_shadow',
            'selector' => '{{WRAPPER}} .apk-bs__card',
        ] );
        $this->add_group_control( Group_Control_Box_Shadow::get_type(), [
            'name'     => 'card_shadow_hover',
            'label'    => __( 'Hover shadow', 'techone' ),
            'selector' => '{{WRAPPER}} .apk-bs__card:hover',
        ] );
        $this->add_control( 'card_border_hover', [
            'label'     => __( 'Hover border colour', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__card:hover' => 'border-color: {{VALUE}};' ],
        ] );
        $this->end_controls_section();
    }

    private function style_image() {
        $this->start_controls_section( 'style_image', [
            'label'     => __( 'Image', 'techone' ),
            'tab'       => Controls_Manager::TAB_STYLE,
            'condition' => [ 'show_image' => 'yes' ],
        ] );
        $this->add_responsive_control( 'image_height', [
            'label'      => __( 'Height', 'techone' ),
            'type'       => Controls_Manager::SLIDER,
            'size_units' => [ 'px', 'vh' ],
            'range'      => [ 'px' => [ 'min' => 60, 'max' => 500 ], 'vh' => [ 'min' => 5, 'max' => 60 ] ],
            'default'    => [ 'size' => 190, 'unit' => 'px' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__img' => 'height: {{SIZE}}{{UNIT}};' ],
        ] );
        $this->add_control( 'image_fit', [
            'label'     => __( 'Image fit', 'techone' ),
            'type'      => Controls_Manager::SELECT,
            'default'   => 'contain',
            'options'   => [ 'contain' => __( 'Contain (whole picture)', 'techone' ), 'cover' => __( 'Cover (fill)', 'techone' ), 'fill' => __( 'Stretch', 'techone' ) ],
            'selectors' => [ '{{WRAPPER}} .apk-bs__img img' => 'object-fit: {{VALUE}};' ],
        ] );
        $this->add_control( 'image_bg', [
            'label'     => __( 'Image background', 'techone' ),
            'type'      => Controls_Manager::COLOR,
            'selectors' => [ '{{WRAPPER}} .apk-bs__img' => 'background-color: {{VALUE}};' ],
        ] );
        $this->add_responsive_control( 'image_radius', [
            'label'      => __( 'Border radius', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', '%' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__img, {{WRAPPER}} .apk-bs__img img' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->add_responsive_control( 'image_gap', [
            'label'      => __( 'Space below the image', 'techone' ),
            'type'       => Controls_Manager::SLIDER,
            'size_units' => [ 'px' ],
            'range'      => [ 'px' => [ 'min' => 0, 'max' => 60 ] ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__img' => 'margin-bottom: {{SIZE}}{{UNIT}};' ],
        ] );
        $this->end_controls_section();
    }

    private function style_text() {
        $this->start_controls_section( 'style_text', [
            'label' => __( 'Title, brand, part and price', 'techone' ),
            'tab'   => Controls_Manager::TAB_STYLE,
        ] );
        $this->add_control( 'heading_title', [ 'label' => __( 'Product title', 'techone' ), 'type' => Controls_Manager::HEADING ] );
        $this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'title_typo', 'selector' => '{{WRAPPER}} .apk-bs__title' ] );
        $this->add_control( 'title_color', [ 'label' => __( 'Colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__title a' => 'color: {{VALUE}};' ] ] );
        $this->add_control( 'title_hover', [ 'label' => __( 'Hover colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__title a:hover' => 'color: {{VALUE}};' ] ] );
        $this->add_control( 'title_align', [
            'label'     => __( 'Alignment', 'techone' ),
            'type'      => Controls_Manager::CHOOSE,
            'options'   => [
                'left'   => [ 'title' => __( 'Left', 'techone' ), 'icon' => 'eicon-text-align-left' ],
                'center' => [ 'title' => __( 'Center', 'techone' ), 'icon' => 'eicon-text-align-center' ],
                'right'  => [ 'title' => __( 'Right', 'techone' ), 'icon' => 'eicon-text-align-right' ],
            ],
            'selectors' => [ '{{WRAPPER}} .apk-bs__body' => 'text-align: {{VALUE}};' ],
        ] );
        $this->add_responsive_control( 'title_gap', [
            'label'      => __( 'Space below title', 'techone' ),
            'type'       => Controls_Manager::SLIDER,
            'size_units' => [ 'px' ],
            'range'      => [ 'px' => [ 'min' => 0, 'max' => 40 ] ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__title' => 'margin-bottom: {{SIZE}}{{UNIT}};' ],
        ] );

        $this->add_control( 'heading_price', [ 'label' => __( 'Price', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before' ] );
        $this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'price_typo', 'selector' => '{{WRAPPER}} .apk-bs__price, {{WRAPPER}} .apk-bs__price .amount, {{WRAPPER}} .apk-bs__price bdi' ] );
        $this->add_control( 'price_color', [ 'label' => __( 'Colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__price, {{WRAPPER}} .apk-bs__price .amount, {{WRAPPER}} .apk-bs__price bdi' => 'color: {{VALUE}};' ] ] );

        $this->add_control( 'heading_meta', [ 'label' => __( 'Brand and part number', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before' ] );
        $this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'meta_typo', 'selector' => '{{WRAPPER}} .apk-bs__brand, {{WRAPPER}} .apk-bs__part' ] );
        $this->add_control( 'meta_color', [ 'label' => __( 'Colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__brand, {{WRAPPER}} .apk-bs__part' => 'color: {{VALUE}};' ] ] );

        $this->add_control( 'heading_stock', [ 'label' => __( 'Stock label', 'techone' ), 'type' => Controls_Manager::HEADING, 'separator' => 'before', 'condition' => [ 'show_stock' => 'yes' ] ] );
        $this->add_control( 'stock_in_color', [ 'label' => __( 'In stock colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__stock.is-in' => 'color: {{VALUE}};' ], 'condition' => [ 'show_stock' => 'yes' ] ] );
        $this->add_control( 'stock_out_color', [ 'label' => __( 'Out of stock colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__stock.is-out' => 'color: {{VALUE}};' ], 'condition' => [ 'show_stock' => 'yes' ] ] );
        $this->end_controls_section();
    }

    private function style_button() {
        $this->start_controls_section( 'style_button', [
            'label'     => __( 'Button', 'techone' ),
            'tab'       => Controls_Manager::TAB_STYLE,
            'condition' => [ 'show_button' => 'yes' ],
        ] );
        $this->add_group_control( Group_Control_Typography::get_type(), [ 'name' => 'btn_typo', 'selector' => '{{WRAPPER}} .apk-bs__btn' ] );
        $this->start_controls_tabs( 'btn_tabs' );
        $this->start_controls_tab( 'btn_normal', [ 'label' => __( 'Normal', 'techone' ) ] );
        $this->add_control( 'btn_bg', [ 'label' => __( 'Background', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__btn' => 'background-color: {{VALUE}};' ] ] );
        $this->add_control( 'btn_color', [ 'label' => __( 'Text colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__btn' => 'color: {{VALUE}};' ] ] );
        $this->end_controls_tab();
        $this->start_controls_tab( 'btn_hover_tab', [ 'label' => __( 'Hover', 'techone' ) ] );
        $this->add_control( 'btn_bg_hover', [ 'label' => __( 'Background', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__btn:hover' => 'background-color: {{VALUE}};' ] ] );
        $this->add_control( 'btn_color_hover', [ 'label' => __( 'Text colour', 'techone' ), 'type' => Controls_Manager::COLOR, 'selectors' => [ '{{WRAPPER}} .apk-bs__btn:hover' => 'color: {{VALUE}};' ] ] );
        $this->end_controls_tab();
        $this->end_controls_tabs();
        $this->add_group_control( Group_Control_Border::get_type(), [ 'name' => 'btn_border', 'selector' => '{{WRAPPER}} .apk-bs__btn', 'separator' => 'before' ] );
        $this->add_responsive_control( 'btn_radius', [
            'label'      => __( 'Border radius', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', '%' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__btn' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->add_responsive_control( 'btn_padding', [
            'label'      => __( 'Padding', 'techone' ),
            'type'       => Controls_Manager::DIMENSIONS,
            'size_units' => [ 'px', 'em' ],
            'selectors'  => [ '{{WRAPPER}} .apk-bs__btn' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ],
        ] );
        $this->add_group_control( Group_Control_Box_Shadow::get_type(), [ 'name' => 'btn_shadow', 'selector' => '{{WRAPPER}} .apk-bs__btn' ] );
        $this->end_controls_section();
    }

    // ==================================================================== RENDER

    protected function render() {
        $settings = $this->get_settings_for_display();
        $editor   = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->editor ) && \Elementor\Plugin::$instance->editor->is_edit_mode();
        try {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside Block::html()
            echo Block::render_settings( is_array( $settings ) ? $settings : [], $editor );
        } catch ( \Throwable $e ) {
            // A database problem must never break the page or the Elementor preview.
            error_log( '[apk-widgets] bestseller render failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            if ( $editor ) {
                echo '<div class="apk-bs apk-bs--empty"><p class="apk-bs__empty">' . esc_html__( 'Bestseller Products could not load its data (see the PHP error log).', 'techone' ) . '</p></div>';
            }
        }
    }
}
