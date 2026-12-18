<?php

declare( strict_types=1 );

namespace SupplierHub\SearchIndex;

/**
 * Splits a search string into terms exactly like WP_Query does for `s`
 * (WP_Query::parse_search_terms + the "match as sentence" fallback), so the index
 * finds the same products the WooCommerce keyword search used to.
 *
 *  - tokens split on tab / space / comma / plus / double quote (quoted phrases stay whole);
 *  - quotes and edge spaces trimmed; single a-z / dash tokens and stopwords dropped;
 *  - no usable token, or more than 9 tokens  ->  the whole string is ONE term (sentence);
 *  - a term starting with "-" is an exclusion (handled by the caller).
 */
final class TermParser {

	/** WordPress' default English stopword list (same words as WP_Query::get_search_stopwords). */
	public const DEFAULT_STOPWORDS = array(
		'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'for', 'from', 'how', 'in', 'is', 'it', 'of',
		'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www',
	);

	/**
	 * @param string[]|null $stopwords Null = WordPress' list (filterable like core).
	 * @return array{terms:string[],sentence:bool}
	 */
	public static function parse( string $search, ?array $stopwords = null ): array {
		$stop = null === $stopwords ? self::stopwords() : $stopwords;

		$matches = array();
		if ( preg_match_all( '/".*?("|$)|((?<=[\t ",+])|^)[^\t ",+]+/', $search, $matches ) ) {
			$terms = self::filter( $matches[0], $stop );
			if ( empty( $terms ) || count( $terms ) > 9 ) {
				return array( 'terms' => array( $search ), 'sentence' => true );
			}

			return array( 'terms' => $terms, 'sentence' => false );
		}

		return array( 'terms' => array( $search ), 'sentence' => true );
	}

	/** @return string[] */
	public static function stopwords(): array {
		$words = self::DEFAULT_STOPWORDS;

		return function_exists( 'apply_filters' ) ? (array) apply_filters( 'wp_search_stopwords', $words ) : $words;
	}

	/**
	 * @param string[] $terms
	 * @param string[] $stopwords
	 * @return string[]
	 */
	private static function filter( array $terms, array $stopwords ): array {
		$lower   = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
		$checked = array();
		foreach ( $terms as $term ) {
			if ( preg_match( '/^".+"$/', $term ) ) {
				$term = trim( $term, "\"'" );
			} else {
				$term = trim( $term, "\"' " );
			}
			// Avoid single A-Z and single dashes (and empty / "0", as core does).
			if ( '' === $term || '0' === $term || ( 1 === strlen( $term ) && preg_match( '/^[a-z\-]$/i', $term ) ) ) {
				continue;
			}
			if ( in_array( $lower( $term ), $stopwords, true ) ) {
				continue;
			}
			$checked[] = $term;
		}

		return $checked;
	}
}
