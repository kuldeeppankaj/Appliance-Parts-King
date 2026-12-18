<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports\Processors;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

abstract class AbstractProcessor {

    /**
     * Process a single batch of decoded rows.
     *
     * @param array<int,array<string,mixed>> $rows
     * @param array{import_uid?:string,supplier_id?:string,source_file?:string} $context
     * @return array{created:int,updated:int,failed:int,skipped:int}
     */
    abstract public function process_batch( array $rows, array $context = [] );

    protected function record_failure( $import_uid, $record_type, $source_id, array $row, $error, $code = 'VALIDATION' ) {
        global $wpdb;
        $wpdb->insert( Schema::table_name( 'failed_records' ), [
            'import_uid'        => $import_uid,
            'record_type'       => $record_type,
            'source_identifier' => $source_id,
            'record_data'       => wp_json_encode( $row ),
            'error_code'        => $code,
            'error_message'     => substr( (string) $error, 0, 500 ),
            'created_at'        => current_time( 'mysql', true ),
        ] );
    }

    protected function to_decimal( $v ) {
        if ( $v === null ) {
            return null;
        }
        $v = trim( (string) $v );
        if ( $v === '' ) {
            return null;
        }
        // Strip currency symbols and thousands separators.
        $v = preg_replace( '/[^\d\.\-]/', '', str_replace( ',', '', $v ) );
        if ( ! is_numeric( $v ) ) {
            return null;
        }
        return (float) $v;
    }

    /**
     * Estimate created vs updated from MySQL's affected-rows convention with ON DUPLICATE KEY UPDATE.
     * INSERT returns 1 per new row, 2 per updated row, 0 per unchanged row. With N rows submitted,
     * affected = inserts + 2*updates  =>  updates = affected - N (when no unchanged rows).
     * This is a best-effort estimate; exact accounting would need per-row checks.
     */
    protected function estimate_split( $affected, $submitted ) {
        $affected  = max( 0, (int) $affected );
        $submitted = max( 0, (int) $submitted );
        $updated   = max( 0, $affected - $submitted );
        $updated   = min( $updated, $submitted );
        return [
            'created' => $submitted - $updated,
            'updated' => $updated,
        ];
    }
}
