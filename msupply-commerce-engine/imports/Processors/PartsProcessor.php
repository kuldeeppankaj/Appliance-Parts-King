<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports\Processors;

use MSCE\Database\Schema;
use MSCE\Imports\FieldMap;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the full supplier feed row — every column — into msce_parts.
 *
 * Mapping from the mSupply price file (pipe-separated) → msce_parts columns
 * is resolved through FieldMap, so the supplier can rename columns over time
 * and the import keeps working.
 *
 * Numeric columns (`list`, `price`, `onhand`) use NULL literals when the
 * source value is empty, so MySQL doesn't coerce "missing" into 0.
 */
final class PartsProcessor extends AbstractProcessor {

    /**
     * Column → wpdb placeholder used in the multi-value INSERT.
     * Order matters: it must match the INSERT column list below.
     */
    const COLUMN_SPECS = [
        'part'           => '%s',
        'make'           => '%s',
        'alternate_make' => '%s',
        'alternate_part' => '%s',
        'onhand'         => '%d',
        'description'    => '%s',
        'list'           => '%s', // DECIMAL — wpdb has no native decimal placeholder, use %s.
        'price'          => '%s',
        'uom'            => '%s',
        'uom_qty'        => '%s',
        'url'            => '%s',
        'in_stock'       => '%s',
        'vertical'       => '%s',
        'category'       => '%s',
        'subcategory'    => '%s',
        'shipmode'       => '%s',
        'returnable'     => '%s',
        'hazmat'         => '%s',
        'oversize'       => '%s',
        'supplier_id'    => '%s',
        'source_file'    => '%s',
    ];

    public function process_batch( array $rows, array $context = [] ) {
        global $wpdb;
        $table = Schema::table_name( 'parts' );
        $stats = [ 'created' => 0, 'updated' => 0, 'failed' => 0, 'skipped' => 0 ];

        $valid = [];
        foreach ( $rows as $row ) {
            $part = trim( FieldMap::get( 'sku', $row ) );
            if ( $part === '' ) {
                $stats['skipped']++;
                continue;
            }

            // Brand/category/vertical labels go through clean_label() which drops
            // obvious garbage: URL fragments, file names, Y/N flags, single
            // characters, pure numbers/punctuation. These were the values
            // leaking into MAKE/CATEGORY when CSV parsing was off (e.g.
            // "7-18601C/default.jpg", "N", "ASSEMBLY\"").
            $valid[] = [
                'part'           => $part,
                'make'           => $this->clean_label( FieldMap::get( 'brand', $row ), 150 ),
                'alternate_make' => $this->clean_label( FieldMap::get( 'alternate_brand', $row ), 150 ),
                'alternate_part' => $this->str( FieldMap::get( 'supplier_sku', $row ), 100 ),
                'onhand'         => $this->to_int( FieldMap::get( 'quantity', $row ) ),
                'description'    => $this->str( FieldMap::get( 'description', $row ), 65000 ),
                'list'           => $this->to_decimal( FieldMap::get( 'regular_price', $row ) ),
                'price'          => $this->to_decimal( FieldMap::get( 'cost_price', $row ) ),
                'uom'            => $this->str( FieldMap::get( 'uom', $row ), 50 ),
                'uom_qty'        => $this->str( FieldMap::get( 'uom_qty', $row ), 50 ),
                'url'            => $this->str( FieldMap::get( 'url', $row ), 500 ),
                'in_stock'       => $this->str( FieldMap::get( 'in_stock', $row ), 10 ),
                'vertical'       => $this->clean_label( FieldMap::get( 'vertical', $row ), 150 ),
                'category'       => $this->clean_label( FieldMap::get( 'category', $row ), 150 ),
                'subcategory'    => $this->clean_label( FieldMap::get( 'subcategory', $row ), 150 ),
                'shipmode'       => $this->str( FieldMap::get( 'shipmode', $row ), 50 ),
                'returnable'     => $this->str( FieldMap::get( 'returnable', $row ), 10 ),
                'hazmat'         => $this->str( FieldMap::get( 'hazmat', $row ), 10 ),
                'oversize'       => $this->str( FieldMap::get( 'oversize', $row ), 10 ),
                'supplier_id'    => $this->str( FieldMap::get( 'supplier_id', $row, (string) ( $context['supplier_id'] ?? '' ) ), 64 ),
                'source_file'    => $this->str( (string) ( $context['source_file'] ?? '' ), 255 ),
            ];
        }

        if ( empty( $valid ) ) {
            return $stats;
        }

        // Build multi-value INSERT with NULL literal for empty/null cells (preserves
        // "no data" vs "zero" for the DECIMAL/INT columns).
        $placeholders = [];
        $values       = [];
        foreach ( $valid as $r ) {
            $row_parts = [];
            foreach ( self::COLUMN_SPECS as $col => $type ) {
                $v = $r[ $col ];
                if ( $v === null || $v === '' ) {
                    $row_parts[] = 'NULL';
                } else {
                    $row_parts[] = $type;
                    $values[]    = $v;
                }
            }
            $placeholders[] = '(' . implode( ', ', $row_parts ) . ', NOW(), NOW(), NULL)';
        }

        $columns = '`' . implode( '`, `', array_keys( self::COLUMN_SPECS ) ) . '`';
        $sql     = "INSERT INTO {$table} ({$columns}, created_at, updated_at, last_synced_at)
                    VALUES " . implode( ',', $placeholders ) . "
                    ON DUPLICATE KEY UPDATE
                        `make`           = VALUES(`make`),
                        `alternate_make` = VALUES(`alternate_make`),
                        `alternate_part` = VALUES(`alternate_part`),
                        `onhand`         = VALUES(`onhand`),
                        `description`    = VALUES(`description`),
                        `list`           = VALUES(`list`),
                        `price`          = VALUES(`price`),
                        `uom`            = VALUES(`uom`),
                        `uom_qty`        = VALUES(`uom_qty`),
                        `url`            = VALUES(`url`),
                        `in_stock`       = VALUES(`in_stock`),
                        `vertical`       = VALUES(`vertical`),
                        `category`       = VALUES(`category`),
                        `subcategory`    = VALUES(`subcategory`),
                        `shipmode`       = VALUES(`shipmode`),
                        `returnable`     = VALUES(`returnable`),
                        `hazmat`         = VALUES(`hazmat`),
                        `oversize`       = VALUES(`oversize`),
                        supplier_id      = VALUES(supplier_id),
                        source_file      = VALUES(source_file),
                        updated_at       = NOW()";

        $prepared = $wpdb->prepare( $sql, $values );
        $affected = $wpdb->query( $prepared );
        if ( $affected === false ) {
            throw new \RuntimeException( 'DB write failed: ' . $wpdb->last_error );
        }

        $split            = $this->estimate_split( $affected, count( $valid ) );
        $stats['created'] = $split['created'];
        $stats['updated'] = $split['updated'];

        return $stats;
    }

    private function str( $value, $max_length ) {
        $value = (string) $value;
        if ( $value === '' ) {
            return '';
        }
        return mb_substr( trim( $value ), 0, $max_length );
    }

    /**
     * Stricter sanitizer for taxonomy-bound labels (brand, category, subcategory).
     * Drops obvious garbage that would otherwise create nonsense terms:
     *   - URL fragments and file paths (`/`, `\`, `.jpg`, `.png`, etc.)
     *   - Single-character flag values like "Y" / "N" / "-"
     *   - Pure punctuation / number strings ("0", "1", "189", "#")
     *   - Common placeholder words ("NA", "N/A", "None", "Null", "TBD", "Unknown")
     * Returns an empty string for garbage so downstream brand and category
     * syncs naturally skip it (their importers filter by `TRIM(...) <> ''`).
     */
    private function clean_label( $value, $max_length ) {
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return '';
        }
        if ( self::looks_like_garbage_label( $value ) ) {
            return '';
        }
        return mb_substr( $value, 0, $max_length );
    }

    public static function looks_like_garbage_label( $value ) {
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return true;
        }
        // Path-like or filename-like values.
        if ( strpos( $value, '/' ) !== false || strpos( $value, '\\' ) !== false ) {
            return true;
        }
        if ( preg_match( '/\.(jpe?g|png|gif|webp|svg|pdf|html?|csv|txt|xml|json|zip)$/i', $value ) ) {
            return true;
        }
        // Single-character codes (mostly Y/N flags or stray punctuation).
        if ( mb_strlen( $value ) === 1 ) {
            return true;
        }
        // Pure punctuation / digits — e.g. "0", "1", "189", "#\"", "----".
        if ( preg_match( '/^[\d\s\-_.,#"\'\\\\]+$/', $value ) ) {
            return true;
        }
        // Common placeholder words.
        $lower = strtolower( $value );
        if ( in_array( $lower, [ 'na', 'n/a', 'none', 'null', 'tbd', 'unknown', 'undefined', '--', '---' ], true ) ) {
            return true;
        }

        // Embedded quote characters are a strong signal the value is a
        // description fragment that leaked across column boundaries during a
        // CSV row-split (e.g. `BOX;HP,-,",""`, `CABLE"`, `N""Sam"`). A real
        // brand or category name doesn't carry literal quotation marks.
        if ( strpos( $value, '"' ) !== false ) {
            return true;
        }

        // Embedded semicolons are how supplier descriptions delimit subparts
        // (e.g. `PCB DISPLAY;RW13ECBB,-,-,-,#`). A real category label
        // doesn't carry semicolons.
        if ( strpos( $value, ';' ) !== false ) {
            return true;
        }

        // Looks like a part number — supplier-style alphanumeric code, no
        // spaces, mostly digits with a short letter prefix or interior
        // hyphens (`W10490327`, `Wb27T10861`, `DB97-30183U`, `DA41-00263B`).
        // Real brand and category names contain spaces or are short letter
        // words; they never look like SKUs. Threshold: at least 6 chars,
        // no whitespace, mix of letters + digits, at least 3 digits total.
        if ( mb_strlen( $value ) >= 6
             && ! preg_match( '/\s/', $value )
             && preg_match( '/[A-Za-z]/', $value )
             && preg_match( '/\d/', $value )
             && preg_match_all( '/\d/', $value ) >= 3
        ) {
            return true;
        }

        // Anything longer than 64 chars is almost certainly a description
        // fragment, not a brand or category name. Real brand names ("General
        // Electric", "Whirlpool Corporation") top out around 40 chars.
        if ( mb_strlen( $value ) > 64 ) {
            return true;
        }

        return false;
    }

    private function to_int( $value ) {
        if ( $value === null ) {
            return null;
        }
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return null;
        }
        // Strip thousands separators so "1,234" parses cleanly.
        $value = str_replace( ',', '', $value );
        if ( ! is_numeric( $value ) ) {
            return null;
        }
        return (int) $value;
    }
}
