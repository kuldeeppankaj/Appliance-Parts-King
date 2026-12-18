<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

/**
 * Encodes/decodes URL path segments for runtime product routes.
 *
 * Encompass part numbers can contain slashes (e.g. "HAF-QIN/EXP"). A raw or
 * %2F-encoded slash breaks the ([^/]+) rewrite segments (WordPress decodes
 * %2F to / before matching), producing a 404. We substitute a safe sentinel
 * token for the slash so each identifier stays a single path segment, then
 * reverse it when reading the query var.
 */
final class SlugCodec {

	/** Sentinel for a literal slash inside a single path segment. */
	private const SLASH = '-_s_-';

	/**
	 * Encode one identifier for use as a single URL path segment.
	 */
	public static function encode( string $value ): string {
		$value = str_replace( '/', self::SLASH, $value );

		return rawurlencode( $value );
	}

	/**
	 * Decode a segment captured from the URL back to its real value.
	 * (WordPress has already urldecoded the matched var, so we only need to
	 * restore the slash sentinel.)
	 */
	public static function decode( string $value ): string {
		return str_replace( self::SLASH, '/', $value );
	}
}
