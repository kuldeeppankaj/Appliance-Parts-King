<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Title, meta description, canonical, Open Graph and JSON-LD for the catalogue pages.
 *
 * Product / category / brand / shop pages are no longer posts or terms, so Yoast has nothing to
 * build its head output from. These pages therefore print the same tags themselves, using the
 * title and description TEMPLATES saved in Yoast's settings (wpseo_titles) when they exist, so
 * the wording follows what was configured; Yoast's own output is switched off on these pages
 * (see StorefrontModule) to avoid duplicates.
 */
final class Seo {

    /** Yoast separator keys => character. */
    const SEPARATORS = [
        'sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':', 'sc-middot' => '·', 'sc-bull' => '•',
        'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|', 'sc-tilde' => '~', 'sc-laquo' => '«', 'sc-raquo' => '»',
        'sc-lt' => '<', 'sc-gt' => '>',
    ];

    /** Yoast template option keys per page kind. */
    const KEYS = [
        'product'  => [ 'title-product', 'metadesc-product' ],
        'category' => [ 'title-tax-product_cat', 'metadesc-tax-product_cat' ],
        'brand'    => [ 'title-tax-product_brand', 'metadesc-tax-product_brand' ],
        'shop'     => [ 'title-ptarchive-product', 'metadesc-ptarchive-product' ],
    ];

    const DEFAULT_TITLE = '%%title%% %%page%% %%sep%% %%sitename%%';

    public static function separator( array $titles ) {
        $k = (string) ( $titles['separator'] ?? 'sc-dash' );
        return self::SEPARATORS[ $k ] ?? '-';
    }

    /** Replace %%variables%%, drop unknown ones, tidy spaces and doubled separators. */
    public static function render_template( $tpl, array $vars, $sep ) {
        $out = preg_replace_callback( '/%%([a-z_0-9]+)%%/i', static function ( $m ) use ( $vars ) {
            $k = strtolower( $m[1] );
            return isset( $vars[ $k ] ) ? (string) $vars[ $k ] : '';
        }, (string) $tpl );
        $out = preg_replace( '/\s+/u', ' ', (string) $out );
        $q   = preg_quote( $sep, '/' );
        $out = preg_replace( '/(?:\s*' . $q . '\s*){2,}/u', ' ' . $sep . ' ', $out );
        $out = preg_replace( '/^\s*' . $q . '\s*|\s*' . $q . '\s*$/u', '', $out );
        return trim( (string) $out );
    }

    /** @return array<string,string> */
    public static function variables( array $view, $sitename, $sitedesc, $sep ) {
        $page    = (int) ( $view['page'] ?? 1 );
        $pages   = (int) ( $view['pages'] ?? 1 );
        $primary = '';
        foreach ( (array) ( $view['categories'] ?? [] ) as $c ) {
            if ( ! empty( $c['primary'] ) ) {
                $primary = (string) $c['name'];
                break;
            }
        }
        $excerpt = self::excerpt( (string) ( $view['description'] ?? '' ), 155 );
        return [
            'title'            => (string) $view['title'],
            'term_title'       => (string) $view['title'],
            'pt_plural'        => 'Products',
            'pt_single'        => 'Product',
            'sitename'         => (string) $sitename,
            'sitedesc'         => (string) $sitedesc,
            'sep'              => (string) $sep,
            'page'             => $page > 1 ? sprintf( 'Page %d of %d', $page, max( 1, $pages ) ) : '',
            'primary_category' => $primary,
            'excerpt'          => $excerpt,
            'excerpt_only'     => $excerpt,
        ];
    }

    public static function title( array $view, array $titles, $sitename, $sitedesc = '' ) {
        $sep = self::separator( $titles );
        $key = self::KEYS[ $view['kind'] ][0] ?? '';
        $tpl = $key !== '' && ! empty( $titles[ $key ] ) ? $titles[ $key ] : self::DEFAULT_TITLE;
        $t   = self::render_template( $tpl, self::variables( $view, $sitename, $sitedesc, $sep ), $sep );
        return $t !== '' ? $t : (string) $view['title'];
    }

    public static function description( array $view, array $titles, $sitename = '', $sitedesc = '' ) {
        $sep = self::separator( $titles );
        $key = self::KEYS[ $view['kind'] ][1] ?? '';
        $tpl = $key !== '' && ! empty( $titles[ $key ] ) ? $titles[ $key ] : '';
        if ( $tpl !== '' ) {
            $d = self::render_template( $tpl, self::variables( $view, $sitename, $sitedesc, $sep ), $sep );
            if ( $d !== '' ) {
                return $d;
            }
        }
        // No template: products fall back to the start of their description; listings to a short line.
        if ( $view['kind'] === 'product' ) {
            return self::excerpt( (string) $view['description'], 155 );
        }
        return '';
    }

    public static function excerpt( $text, $max ) {
        $text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags_safe( (string) $text ) ) );
        if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $max ) {
            return rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
        }
        return $text;
    }

    public static function canonical( array $view ) {
        if ( $view['kind'] === 'product' ) {
            return (string) $view['canonical'];
        }
        return Urls::paged( (string) $view['base_url'], (int) ( $view['page'] ?? 1 ) );
    }

    /**
     * Structured data: Product (+ Offer) for a product page, CollectionPage for listings,
     * plus a BreadcrumbList.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function jsonld( array $view, $currency = 'USD' ) {
        $graphs = [];
        $url    = self::canonical( $view );
        if ( $view['kind'] === 'product' ) {
            $g = [
                '@context'    => 'https://schema.org',
                '@type'       => 'Product',
                'name'        => (string) $view['title'],
                'sku'         => (string) $view['sku'],
                'mpn'         => (string) $view['sku'],
                'url'         => $url,
                'description' => self::excerpt( (string) $view['description'], 300 ),
            ];
            if ( ! empty( $view['brand'] ) ) {
                $g['brand'] = [ '@type' => 'Brand', 'name' => (string) $view['brand']['name'] ];
            }
            if ( ! empty( $view['image'] ) ) {
                $g['image'] = [ (string) $view['image'] ];
            }
            if ( $view['price'] !== null ) {
                $g['offers'] = [
                    '@type'         => 'Offer',
                    'url'           => $url,
                    'priceCurrency' => (string) $currency,
                    'price'         => number_format( (float) $view['price'], 2, '.', '' ),
                    'availability'  => $view['in_stock'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                    'itemCondition' => 'https://schema.org/NewCondition',
                ];
            }
            $graphs[] = $g;
        } else {
            $graphs[] = [ '@context' => 'https://schema.org', '@type' => 'CollectionPage', 'name' => (string) $view['title'], 'url' => $url ];
        }

        $items = [];
        $pos   = 1;
        foreach ( (array) $view['breadcrumbs'] as $c ) {
            $items[] = [ '@type' => 'ListItem', 'position' => $pos++, 'name' => (string) $c[0], 'item' => (string) $c[1] ];
        }
        $items[] = [ '@type' => 'ListItem', 'position' => $pos, 'name' => (string) $view['title'], 'item' => $url ];
        $graphs[] = [ '@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items ];
        return $graphs;
    }

    /**
     * The <head> block for a catalogue page.
     *
     * @return string HTML
     */
    public static function head( array $view, array $titles, $sitename, $currency = 'USD', $sitedesc = '' ) {
        $e     = static function ( $s ) {
            return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
        };
        $title = self::title( $view, $titles, $sitename, $sitedesc );
        $desc  = self::description( $view, $titles, $sitename, $sitedesc );
        $url   = self::canonical( $view );
        $out   = '';
        if ( $desc !== '' ) {
            $out .= '<meta name="description" content="' . $e( $desc ) . '">' . "\n";
        }
        $out .= '<link rel="canonical" href="' . $e( $url ) . '">' . "\n";
        $out .= '<meta name="robots" content="index, follow, max-image-preview:large">' . "\n";
        $out .= '<meta property="og:locale" content="en_US">' . "\n";
        $out .= '<meta property="og:type" content="' . ( $view['kind'] === 'product' ? 'product' : 'website' ) . '">' . "\n";
        $out .= '<meta property="og:title" content="' . $e( $title ) . '">' . "\n";
        if ( $desc !== '' ) {
            $out .= '<meta property="og:description" content="' . $e( $desc ) . '">' . "\n";
        }
        $out .= '<meta property="og:url" content="' . $e( $url ) . '">' . "\n";
        $out .= '<meta property="og:site_name" content="' . $e( $sitename ) . '">' . "\n";
        $img  = $view['kind'] === 'product' ? (string) ( $view['image'] ?? '' ) : (string) ( $view['logo'] ?? '' );
        if ( $img !== '' ) {
            $out .= '<meta property="og:image" content="' . $e( $img ) . '">' . "\n";
        }
        $out .= '<meta name="twitter:card" content="summary_large_image">' . "\n";
        if ( $view['kind'] === 'product' && $img !== '' ) {
            $out .= '<link rel="preload" as="image" href="' . $e( $img ) . '" fetchpriority="high">' . "\n";
        }
        foreach ( self::jsonld( $view, $currency ) as $g ) {
            $out .= '<script type="application/ld+json">' . json_encode( $g, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>' . "\n";
        }
        return $out;
    }
}

/** wp_strip_all_tags() when WordPress is loaded, a simple equivalent otherwise (tests). */
function wp_strip_all_tags_safe( $s ) {
    return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $s ) : strip_tags( $s );
}
