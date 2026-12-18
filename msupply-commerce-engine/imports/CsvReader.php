<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports;

defined( 'ABSPATH' ) || exit;

/**
 * Streaming pipe / CSV / TSV / PSV reader.
 *
 * Uses fgets() + explode() instead of fgetcsv() on purpose. Supplier price
 * files routinely contain literal double-quotes inside fields (inch marks like
 * `5" CABLE`, brand fragments like `1/2" ASSEMBLY`) and fgetcsv() interprets
 * those as enclosure characters, swallowing everything until the next " — which
 * collapses N rows into one row with shifted columns. Manual line-splitting
 * gives us deterministic field boundaries on every supported delimiter.
 *
 * - Strips UTF-8 BOM.
 * - Auto-detects delimiter from the first non-empty line.
 * - Normalizes header keys to snake_case.
 * - Coerces non-UTF-8 rows to UTF-8.
 * - Optionally strips a single pair of surrounding quotes from each cell (the
 *   only quote handling supplier feeds normally need).
 * - fseek-based for resumable batch processing.
 */
final class CsvReader {

    const DELIMITERS = [ '|', "\t", ';', ',' ];

    /** @var resource|null */
    private $handle;

    /** @var string */
    private $delimiter;

    /** @var string[] */
    private $headers = [];

    public function __construct( $path, $delimiter = null ) {
        if ( ! is_readable( $path ) ) {
            throw new \RuntimeException( sprintf( __( 'File not readable: %s', 'msupply-commerce-engine' ), $path ) );
        }
        $this->handle = fopen( $path, 'rb' );
        if ( ! $this->handle ) {
            throw new \RuntimeException( sprintf( __( 'Could not open file: %s', 'msupply-commerce-engine' ), $path ) );
        }
        $this->strip_bom();
        $this->delimiter = $delimiter ?: $this->detect_delimiter();
    }

    public function __destruct() {
        if ( is_resource( $this->handle ) ) {
            fclose( $this->handle );
        }
    }

    public function read_headers() {
        $line = $this->next_non_empty_line();
        if ( $line === null ) {
            throw new \RuntimeException( __( 'Could not read header row.', 'msupply-commerce-engine' ) );
        }
        $cells = explode( $this->delimiter, $line );
        $this->headers = array_map( [ $this, 'normalize_header' ], $cells );
        return $this->headers;
    }

    public function set_headers( array $headers ) {
        $this->headers = $headers;
    }

    public function next_row() {
        $line = $this->next_non_empty_line();
        if ( $line === null ) {
            return null;
        }

        // Defend against embedded newlines inside fields. The supplier price
        // file occasionally contains description strings with a literal \n,
        // \r, or \r\n in the middle — fgets stops at the first newline byte,
        // so one logical record arrives across two physical lines and every
        // column after the break appears shifted (URL ends up in `name`,
        // list-price ends up in `sku`, etc. — the exact bug seen in WC
        // admin after a large import).
        //
        // Strategy: if the line has fewer cells than the header row promised,
        // peek the next line and stitch them together until either the count
        // matches (rejoined record is whole) or we exhaust a safety budget
        // (badly truncated row at EOF / mid-file corruption).
        $expected      = max( 1, count( $this->headers ) );
        $cells         = explode( $this->delimiter, $line );
        $max_lookahead = 16;
        while ( count( $cells ) < $expected && $max_lookahead-- > 0 ) {
            $next = $this->peek_line();
            if ( $next === null ) {
                break;
            }
            // Consume the peeked line and append.
            $this->next_non_empty_line();
            $line .= "\n" . $next;
            $cells = explode( $this->delimiter, $line );
        }

        $assoc = [];
        foreach ( $this->headers as $i => $h ) {
            $val = isset( $cells[ $i ] ) ? $cells[ $i ] : '';
            $assoc[ $h ] = $this->normalize_value( $val );
        }
        return $assoc;
    }

    /**
     * Read the next non-empty line WITHOUT consuming it. Used by next_row()
     * to look ahead and detect mid-record line breaks.
     */
    private function peek_line() {
        $pos = ftell( $this->handle );
        while ( ! feof( $this->handle ) ) {
            $line = fgets( $this->handle );
            if ( $line === false ) {
                fseek( $this->handle, $pos );
                return null;
            }
            if ( trim( $line ) === '' ) {
                continue;
            }
            // Rewind to where we were so the caller can consume via the
            // normal next_non_empty_line() path if it decides to keep it.
            fseek( $this->handle, $pos );
            return rtrim( $line, "\r\n" );
        }
        fseek( $this->handle, $pos );
        return null;
    }

    public function seek( $byte_offset ) {
        fseek( $this->handle, max( 0, (int) $byte_offset ) );
    }

    public function tell() {
        return ftell( $this->handle );
    }

    public function delimiter() {
        return $this->delimiter;
    }

    /**
     * Read the next non-empty line, stripping the trailing CR/LF.
     * Returns null at EOF so callers can use a simple `while ( ... )` loop.
     */
    private function next_non_empty_line() {
        while ( ! feof( $this->handle ) ) {
            $line = fgets( $this->handle );
            if ( $line === false ) {
                return null;
            }
            $line = rtrim( $line, "\r\n" );
            if ( trim( $line ) === '' ) {
                continue;
            }
            return $line;
        }
        return null;
    }

    private function strip_bom() {
        $bom = fread( $this->handle, 3 );
        if ( $bom !== "\xEF\xBB\xBF" ) {
            rewind( $this->handle );
        }
    }

    private function detect_delimiter() {
        $pos  = ftell( $this->handle );
        $line = fgets( $this->handle );
        fseek( $this->handle, $pos );
        if ( ! $line ) {
            return ',';
        }
        $counts = [];
        foreach ( self::DELIMITERS as $d ) {
            $counts[ $d ] = substr_count( $line, $d );
        }
        arsort( $counts );
        $best = key( $counts );
        return $counts[ $best ] > 0 ? $best : ',';
    }

    private function normalize_header( $h ) {
        $h = trim( (string) $h );
        // Strip a single pair of surrounding quotes if the supplier wrapped headers.
        if ( strlen( $h ) >= 2 && $h[0] === '"' && substr( $h, -1 ) === '"' ) {
            $h = substr( $h, 1, -1 );
        }
        $h = strtolower( $h );
        $h = preg_replace( '/[^a-z0-9]+/', '_', $h );
        return trim( $h, '_' );
    }

    private function normalize_value( $v ) {
        $v = trim( (string) $v );
        // Strip a single pair of surrounding double quotes — common when
        // suppliers quote string fields. We do NOT try to parse RFC-4180
        // quote escaping because the file isn't CSV in the strict sense.
        if ( strlen( $v ) >= 2 && $v[0] === '"' && substr( $v, -1 ) === '"' ) {
            $v = substr( $v, 1, -1 );
        }
        if ( $v !== '' && ! mb_check_encoding( $v, 'UTF-8' ) ) {
            $v = mb_convert_encoding( $v, 'UTF-8', 'auto' );
        }
        return $v;
    }
}
