<?php
/**
 * Featured Products - markup of the slider section (yellow title tab, category tabs, arrows, product slides).
 * Plain PHP so it can be tested without Elementor; the Elementor widget only passes its settings in.
 *
 * @package TechOneChildUnified
 */

namespace TechOneChildUnified\Bestsellers;

defined( 'ABSPATH' ) || exit;

final class Featured_Block {

	/** Defaults for every setting the block reads (the widget uses the same values). */
	public static function defaults() {
		return array(
			// data.
			'source'         => 'categories',
			'categories'     => array(),
			'category_text'  => '',
			'manual_ids'     => '',
			'limit'          => 10,
			'order'          => 'default',
			'in_stock_only'  => '',
			'exclude_ids'    => '',
			'cache_hours'    => 3,
			// header.
			'show_header'    => 'yes',
			'title'          => 'Featured Products',
			'title_tag'      => 'h2',
			'show_tabs'      => 'yes',
			'all_label'      => 'All',
			'show_nav'       => 'yes',
			// slider.
			'autoplay'       => '',
			'autoplay_speed' => 4000,
			'pause_hover'    => 'yes',
			'loop'           => '',
			'scroll_by'      => 1,
			// cards.
			'show_image'     => 'yes',
			'show_brand'     => '',
			'show_title'     => 'yes',
			'show_part'      => '',
			'show_stock'     => '',
			'show_price'     => 'yes',
			'price_suffix'   => 'USD',
			'show_button'    => '',
			'button_text'    => 'View Product',
			'new_tab'        => '',
			'card_title_tag' => 'h3',
		);
	}

	private static function on( $v ) {
		return 'yes' === $v || true === $v || 1 === $v || '1' === $v;
	}

	/**
	 * Settings -> options for Data::featured().
	 *
	 * @param array<string,mixed> $s
	 * @return array<string,mixed>
	 */
	public static function query_options( array $s ) {
		return array(
			'source'        => isset( $s['source'] ) ? $s['source'] : 'categories',
			'manual'        => isset( $s['manual_ids'] ) ? $s['manual_ids'] : '',
			'categories'    => isset( $s['categories'] ) ? (array) $s['categories'] : array(),
			'category_text' => isset( $s['category_text'] ) ? $s['category_text'] : '',
			'limit'         => isset( $s['limit'] ) ? $s['limit'] : 10,
			'order'         => isset( $s['order'] ) ? $s['order'] : 'default',
			'in_stock_only' => self::on( isset( $s['in_stock_only'] ) ? $s['in_stock_only'] : '' ),
			'exclude'       => isset( $s['exclude_ids'] ) ? $s['exclude_ids'] : '',
			'cache_hours'   => isset( $s['cache_hours'] ) ? $s['cache_hours'] : 3,
		);
	}

	/**
	 * Full section for the current settings (loads the data).
	 *
	 * @param array<string,mixed> $settings
	 * @param bool                $editor   true in the Elementor editor: shows a hint when there is nothing to show
	 */
	public static function render_settings( array $settings, $editor = false ) {
		$s    = array_merge( self::defaults(), $settings );
		$data = Data::featured( self::query_options( $s ) );
		$ids  = $data['all'];
		foreach ( $data['groups'] as $g ) {
			$ids = array_merge( $ids, $g['ids'] );
		}
		$data['cards'] = Data::cards_by_id( $ids );
		return self::html( $s, $data, $editor );
	}

	/**
	 * @param array<string,mixed> $s    settings (merged with defaults)
	 * @param array<string,mixed> $data groups, all, cards (see Data::featured() + Data::cards_by_id())
	 */
	public static function html( array $s, array $data, $editor = false ) {
		$s      = array_merge( self::defaults(), $s );
		$cards  = isset( $data['cards'] ) ? (array) $data['cards'] : array();
		$groups = isset( $data['groups'] ) ? (array) $data['groups'] : array();
		$all    = array_values( array_filter( (array) ( $data['all'] ?? array() ), function ( $id ) use ( $cards ) { return isset( $cards[ (int) $id ] ); } ) );

		// category membership of every part (for the tabs)
		$member = array();
		foreach ( $groups as $gi => $g ) {
			$groups[ $gi ]['ids'] = array_values( array_filter( (array) $g['ids'], function ( $id ) use ( $cards ) { return isset( $cards[ (int) $id ] ); } ) );
			foreach ( $groups[ $gi ]['ids'] as $id ) {
				$member[ (int) $id ][] = (int) $g['id'];
			}
		}
		// tabs: only categories that still have parts
		$tabs = array_values( array_filter( $groups, function ( $g ) { return ! empty( $g['ids'] ); } ) );

		// the slides: the "All" parts first, then the parts only some category tab shows
		$order = $all;
		foreach ( $tabs as $g ) {
			foreach ( $g['ids'] as $id ) {
				if ( ! in_array( $id, $order, true ) ) {
					$order[] = $id;
				}
			}
		}
		if ( ! $order ) {
			return $editor
				? '<div class="apk-fp apk-fp--empty"><p class="apk-fp__empty">' . esc_html__( 'Featured Products: nothing to show yet. Choose categories or part IDs in the widget, and check that the shop catalogue is built (mSupply Engine → Settings → Catalogue).', 'techone' ) . '</p></div>'
				: '';
		}

		$tag  = in_array( strtolower( (string) $s['title_tag'] ), Block::HEADING_TAGS, true ) ? strtolower( (string) $s['title_tag'] ) : 'h2';
		$ctag = in_array( strtolower( (string) $s['card_title_tag'] ), Block::HEADING_TAGS, true ) ? strtolower( (string) $s['card_title_tag'] ) : 'h3';
		$show_tabs = self::on( $s['show_tabs'] ) && count( $tabs ) > 0 && 'categories' === $s['source'];

		$attrs = ' data-autoplay="' . ( self::on( $s['autoplay'] ) ? '1' : '0' ) . '"'
			. ' data-speed="' . max( 1000, min( 30000, (int) $s['autoplay_speed'] ) ) . '"'
			. ' data-pause="' . ( self::on( $s['pause_hover'] ) ? '1' : '0' ) . '"'
			. ' data-loop="' . ( self::on( $s['loop'] ) ? '1' : '0' ) . '"'
			. ' data-scroll="' . max( 1, min( 6, (int) $s['scroll_by'] ) ) . '"';
		$out = '<section class="apk-fp"' . $attrs . '>';

		if ( self::on( $s['show_header'] ) || $show_tabs || self::on( $s['show_nav'] ) ) {
			$out .= '<header class="apk-fp__head">';
			if ( self::on( $s['show_header'] ) ) {
				$out .= '<' . $tag . ' class="apk-fp__tab"><span class="apk-fp__tab-text">' . esc_html( (string) $s['title'] ) . '</span></' . $tag . '>';
			}
			$out .= '<div class="apk-fp__tools">';
			if ( $show_tabs ) {
				$out .= '<div class="apk-fp__tabs" role="tablist">';
				$out .= '<button type="button" class="apk-fp__t is-active" role="tab" aria-selected="true" data-cat="all">' . esc_html( (string) $s['all_label'] ) . '</button>';
				foreach ( $tabs as $g ) {
					$out .= '<button type="button" class="apk-fp__t" role="tab" aria-selected="false" data-cat="' . (int) $g['id'] . '">' . esc_html( (string) $g['name'] ) . '</button>';
				}
				$out .= '</div>';
			}
			if ( self::on( $s['show_nav'] ) ) {
				$out .= '<div class="apk-fp__nav">'
					. '<button type="button" class="apk-fp__prev" aria-label="' . esc_attr__( 'Previous', 'techone' ) . '"><svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path d="M15 5l-7 7 7 7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>'
					. '<button type="button" class="apk-fp__next" aria-label="' . esc_attr__( 'Next', 'techone' ) . '"><svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path d="M9 5l7 7-7 7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></button>'
					. '</div>';
			}
			$out .= '</div></header>';
		}

		$target = self::on( $s['new_tab'] ) ? ' target="_blank" rel="noopener"' : '';
		$out   .= '<div class="apk-fp__viewport"><ul class="apk-fp__track">';
		foreach ( $order as $id ) {
			$c     = $cards[ (int) $id ];
			$url   = esc_url( (string) $c['url'] );
			$name  = (string) $c['title'];
			$brand = '' !== (string) $c['make'] ? (string) $c['make'] : (string) $c['brand'];
			$in_all = in_array( $id, $all, true );
			$cats   = isset( $member[ (int) $id ] ) ? '|' . implode( '|', $member[ (int) $id ] ) . '|' : '';
			$out   .= '<li class="apk-fp__item' . ( empty( $c['in_stock'] ) ? ' is-out' : '' ) . '" data-cats="' . esc_attr( $cats ) . '" data-all="' . ( $in_all ? '1' : '0' ) . '"' . ( $in_all || ! $show_tabs ? '' : ' hidden' ) . '>';
			$out   .= '<article class="apk-fp__card">';
			if ( self::on( $s['show_image'] ) ) {
				$out .= '<a class="apk-fp__img" href="' . $url . '"' . $target . ' tabindex="-1" aria-hidden="true">';
				if ( '' !== (string) $c['image'] ) {
					$out .= '<img src="' . esc_url( (string) $c['image'] ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" decoding="async" draggable="false">';
				}
				$out .= '</a>';
			}
			$out .= '<div class="apk-fp__body">';
			if ( self::on( $s['show_brand'] ) && '' !== $brand ) {
				$out .= '<div class="apk-fp__brand">' . esc_html( $brand ) . '</div>';
			}
			if ( self::on( $s['show_title'] ) ) {
				$out .= '<' . $ctag . ' class="apk-fp__title"><a href="' . $url . '"' . $target . '>' . esc_html( $name ) . '</a></' . $ctag . '>';
			}
			if ( self::on( $s['show_part'] ) && '' !== (string) $c['sku'] ) {
				$out .= '<div class="apk-fp__part">' . esc_html__( 'Part #', 'techone' ) . ' ' . esc_html( (string) $c['sku'] ) . '</div>';
			}
			if ( self::on( $s['show_stock'] ) ) {
				$out .= '<div class="apk-fp__stock ' . ( empty( $c['in_stock'] ) ? 'is-out' : 'is-in' ) . '">' . ( empty( $c['in_stock'] ) ? esc_html__( 'Not In Stock', 'techone' ) : esc_html__( 'In Stock', 'techone' ) ) . '</div>';
			}
			if ( self::on( $s['show_price'] ) && '' !== (string) $c['price_html'] ) {
				$out .= '<div class="apk-fp__price">' . wp_kses_post( (string) $c['price_html'] ) . ( '' !== trim( (string) $s['price_suffix'] ) ? ' <span class="apk-fp__suffix">' . esc_html( (string) $s['price_suffix'] ) . '</span>' : '' ) . '</div>';
			}
			if ( self::on( $s['show_button'] ) && '' !== trim( (string) $s['button_text'] ) ) {
				$out .= '<a class="apk-fp__btn" href="' . $url . '"' . $target . '>' . esc_html( (string) $s['button_text'] ) . '</a>';
			}
			$out .= '</div></article></li>';
		}
		$out .= '</ul></div></section>';
		return $out;
	}
}
