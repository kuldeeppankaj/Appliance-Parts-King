<?php
/**
 * Bestseller Products - markup of the section (header with yellow tab + "View all" link, then product cards).
 * Plain PHP so it can be tested without Elementor; the Elementor widget only passes its settings in.
 *
 * @package TechOneChildUnified
 */

namespace TechOneChildUnified\Bestsellers;

defined( 'ABSPATH' ) || exit;

final class Block {

	const HEADING_TAGS = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' );

	/** Defaults for every setting the block reads (the widget uses the same values). */
	public static function defaults() {
		return array(
			// data.
			'source'         => 'dynamic',
			'manual_ids'     => '',
			'period_days'    => 0,
			'statuses'       => Data::DEFAULT_STATUSES,
			'limit'          => 4,
			'metric'         => 'qty',
			'in_stock_only'  => 'yes',
			'exclude_ids'    => '',
			'fill'           => 'yes',
			'cache_hours'    => 6,
			// header.
			'show_header'    => 'yes',
			'title'          => 'Bestseller Products',
			'title_tag'      => 'h2',
			'show_link'      => 'yes',
			'link_text'      => 'View All Bestsellers',
			'link'           => array( 'url' => '', 'is_external' => '', 'nofollow' => '' ),
			'show_arrow'     => 'yes',
			// cards.
			'show_image'     => 'yes',
			'show_brand'     => '',
			'show_title'     => 'yes',
			'show_part'      => '',
			'show_price'     => 'yes',
			'show_stock'     => '',
			'show_button'    => 'yes',
			'button_text'    => 'View Product',
			'new_tab'        => '',
			'card_title_tag' => 'h3',
		);
	}

	private static function on( $v ) {
		return 'yes' === $v || true === $v || 1 === $v || '1' === $v;
	}

	/**
	 * Settings -> options for Data::ids().
	 *
	 * @param array<string,mixed> $s
	 * @return array<string,mixed>
	 */
	public static function query_options( array $s ) {
		return array(
			'source'        => isset( $s['source'] ) ? $s['source'] : 'dynamic',
			'manual'        => isset( $s['manual_ids'] ) ? $s['manual_ids'] : '',
			'limit'         => isset( $s['limit'] ) ? $s['limit'] : 4,
			'period_days'   => isset( $s['period_days'] ) ? $s['period_days'] : 0,
			'statuses'      => isset( $s['statuses'] ) ? $s['statuses'] : Data::DEFAULT_STATUSES,
			'metric'        => isset( $s['metric'] ) ? $s['metric'] : 'qty',
			'in_stock_only' => self::on( isset( $s['in_stock_only'] ) ? $s['in_stock_only'] : '' ),
			'exclude'       => isset( $s['exclude_ids'] ) ? $s['exclude_ids'] : '',
			'fill'          => self::on( isset( $s['fill'] ) ? $s['fill'] : '' ),
			'cache_hours'   => isset( $s['cache_hours'] ) ? $s['cache_hours'] : 6,
		);
	}

	/**
	 * Full section for the current settings (loads the cards).
	 *
	 * @param array<string,mixed> $settings
	 * @param bool                $editor   true in the Elementor editor: shows a hint when there is nothing to show
	 */
	public static function render_settings( array $settings, $editor = false ) {
		$s     = array_merge( self::defaults(), $settings );
		$cards = Data::cards( self::query_options( $s ) );
		return self::html( $s, $cards, $editor );
	}

	/**
	 * @param array<string,mixed>            $s     settings (merged with defaults)
	 * @param array<int,array<string,mixed>> $cards cards from Data::card()
	 */
	public static function html( array $s, array $cards, $editor = false ) {
		$s = array_merge( self::defaults(), $s );
		if ( ! $cards ) {
			return $editor
				? '<div class="apk-bs apk-bs--empty"><p class="apk-bs__empty">' . esc_html__( 'Bestseller Products: nothing to show yet. Check the source settings, and that the shop catalogue is built (mSupply Engine → Settings → Catalogue).', 'techone' ) . '</p></div>'
				: '';
		}

		$tag  = in_array( strtolower( (string) $s['title_tag'] ), self::HEADING_TAGS, true ) ? strtolower( (string) $s['title_tag'] ) : 'h2';
		$ctag = in_array( strtolower( (string) $s['card_title_tag'] ), self::HEADING_TAGS, true ) ? strtolower( (string) $s['card_title_tag'] ) : 'h3';
		$out  = '<section class="apk-bs">';

		if ( self::on( $s['show_header'] ) ) {
			$out .= '<header class="apk-bs__head">';
			$out .= '<' . $tag . ' class="apk-bs__tab"><span class="apk-bs__tab-text">' . esc_html( (string) $s['title'] ) . '</span></' . $tag . '>';
			if ( self::on( $s['show_link'] ) && '' !== trim( (string) $s['link_text'] ) ) {
				$link = is_array( $s['link'] ) ? $s['link'] : array();
				$url  = isset( $link['url'] ) ? (string) $link['url'] : '';
				if ( '' === $url ) {
					$url = Data::shop_url();
				}
				$attr = '';
				if ( ! empty( $link['is_external'] ) ) {
					$attr = ' target="_blank" rel="noopener' . ( ! empty( $link['nofollow'] ) ? ' nofollow' : '' ) . '"';
				} elseif ( ! empty( $link['nofollow'] ) ) {
					$attr = ' rel="nofollow"';
				}
				$out .= '<a class="apk-bs__all" href="' . esc_url( $url ) . '"' . $attr . '><span>' . esc_html( (string) $s['link_text'] ) . '</span>';
				if ( self::on( $s['show_arrow'] ) ) {
					$out .= '<svg class="apk-bs__arrow" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path d="M9 5l7 7-7 7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
				}
				$out .= '</a>';
			}
			$out .= '</header>';
		}

		$target = self::on( $s['new_tab'] ) ? ' target="_blank" rel="noopener"' : '';
		$out   .= '<div class="apk-bs__grid">';
		foreach ( $cards as $c ) {
			$url   = esc_url( (string) $c['url'] );
			$name  = (string) $c['title'];
			$brand = '' !== (string) $c['make'] ? (string) $c['make'] : (string) $c['brand'];
			$out  .= '<article class="apk-bs__card' . ( empty( $c['in_stock'] ) ? ' is-out' : '' ) . '">';
			if ( self::on( $s['show_image'] ) ) {
				$out .= '<a class="apk-bs__img" href="' . $url . '"' . $target . ' tabindex="-1" aria-hidden="true">';
				if ( '' !== (string) $c['image'] ) {
					$out .= '<img src="' . esc_url( (string) $c['image'] ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" decoding="async">';
				}
				$out .= '</a>';
			}
			$out .= '<div class="apk-bs__body">';
			if ( self::on( $s['show_brand'] ) && '' !== $brand ) {
				$out .= '<div class="apk-bs__brand">' . esc_html( $brand ) . '</div>';
			}
			if ( self::on( $s['show_title'] ) ) {
				$out .= '<' . $ctag . ' class="apk-bs__title"><a href="' . $url . '"' . $target . '>' . esc_html( $name ) . '</a></' . $ctag . '>';
			}
			if ( self::on( $s['show_part'] ) && '' !== (string) $c['sku'] ) {
				$out .= '<div class="apk-bs__part">' . esc_html__( 'Part #', 'techone' ) . ' ' . esc_html( (string) $c['sku'] ) . '</div>';
			}
			if ( self::on( $s['show_stock'] ) ) {
				$out .= '<div class="apk-bs__stock ' . ( empty( $c['in_stock'] ) ? 'is-out' : 'is-in' ) . '">' . ( empty( $c['in_stock'] ) ? esc_html__( 'Not In Stock', 'techone' ) : esc_html__( 'In Stock', 'techone' ) ) . '</div>';
			}
			if ( self::on( $s['show_price'] ) && '' !== (string) $c['price_html'] ) {
				$out .= '<div class="apk-bs__price">' . wp_kses_post( (string) $c['price_html'] ) . '</div>';
			}
			$out .= '</div>';
			if ( self::on( $s['show_button'] ) && '' !== trim( (string) $s['button_text'] ) ) {
				$out .= '<a class="apk-bs__btn" href="' . $url . '"' . $target . '>' . esc_html( (string) $s['button_text'] ) . '</a>';
			}
			$out .= '</article>';
		}
		$out .= '</div></section>';
		return $out;
	}
}
