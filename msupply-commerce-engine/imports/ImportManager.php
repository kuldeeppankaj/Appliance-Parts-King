<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports;

use MSCE\Database\Schema;
use MSCE\Helpers\Helper;
use MSCE\Helpers\Lock;
use MSCE\Imports\Processors\ProcessorFactory;
use MSCE\Queues\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * High-level orchestrator for file-based imports.
 *
 * Lifecycle:
 *   create_import()    → validates file, creates import_logs row, enqueues first batch.
 *   process_batch()    → reads N rows from fseek offset, upserts to staging, advances offset,
 *                        enqueues next batch or marks completed. Per-import MySQL lock prevents
 *                        concurrent batches from racing.
 *   status() / cancel() → admin UI inspection / abort.
 *
 * Memory: streams the file with fseek + fgetcsv — never loads more than batch_size rows.
 * No WooCommerce writes; all data lands in msce_products / msce_prices / msce_inventory.
 */
final class ImportManager {

    const ALLOWED_TYPES = [ 'price' ];

    public static function create_import( array $args ) {
        global $wpdb;

        foreach ( [ 'file_path', 'import_type', 'file_name' ] as $required ) {
            if ( empty( $args[ $required ] ) ) {
                throw new \RuntimeException( sprintf( __( 'Missing required argument: %s', 'msupply-commerce-engine' ), $required ) );
            }
        }
        if ( ! in_array( $args['import_type'], self::ALLOWED_TYPES, true ) ) {
            throw new \RuntimeException( __( 'Invalid import type.', 'msupply-commerce-engine' ) );
        }

        $file_path = $args['file_path'];
        if ( ! is_readable( $file_path ) ) {
            throw new \RuntimeException( __( 'Source file not readable.', 'msupply-commerce-engine' ) );
        }

        $checksum   = FileValidator::checksum( $file_path );
        $logs_table = Schema::table_name( 'import_logs' );

        // We used to block re-imports of the same file via checksum match. That
        // assumed each price file was "import once, walk away" — but admins
        // genuinely want to re-upload daily and have the system pick up
        // whatever changed. msce_parts has ON DUPLICATE KEY UPDATE on `part`,
        // so re-uploading an identical file is a no-op (rows just refresh
        // updated_at); re-uploading a changed file applies the diffs cleanly.
        // We log the duplicate as an info-level note for audit purposes but
        // never block.
        $duplicate_uid = $wpdb->get_var( $wpdb->prepare(
            "SELECT import_uid FROM {$logs_table}
             WHERE meta LIKE %s
               AND status = 'completed'
             ORDER BY id DESC LIMIT 1",
            '%' . $wpdb->esc_like( '"checksum":"' . $checksum . '"' ) . '%'
        ) );
        if ( $duplicate_uid ) {
            Helper::log( 'Re-importing previously-seen file (same checksum)', [
                'previous_uid' => $duplicate_uid,
                'checksum'     => $checksum,
            ] );
        }

        $reader            = new CsvReader( $file_path );
        $headers           = $reader->read_headers();
        FileValidator::validate_headers( $headers, $args['import_type'] );
        $header_byte_offset = (int) $reader->tell();
        $delimiter         = $reader->delimiter();
        unset( $reader );

        $total_records = self::count_data_rows( $file_path );

        $import_uid = Helper::uuid();
        $meta       = [
            'checksum'    => $checksum,
            'delimiter'   => $delimiter,
            'headers'     => $headers,
            'byte_offset' => $header_byte_offset,
            'supplier_id' => isset( $args['supplier_id'] ) ? (string) $args['supplier_id'] : '',
        ];

        $wpdb->insert( $logs_table, [
            'import_uid'    => $import_uid,
            'import_type'   => $args['import_type'],
            'source'        => isset( $args['source'] ) ? (string) $args['source'] : 'upload',
            'file_name'     => $args['file_name'],
            'file_size'     => (int) ( filesize( $file_path ) ?: 0 ),
            'total_records' => $total_records,
            'status'        => 'queued',
            'started_by'    => get_current_user_id(),
            'started_at'    => current_time( 'mysql', true ),
            'meta'          => wp_json_encode( $meta ),
        ] );

        Queue::enqueue( 'import.process', [ 'import_uid' => $import_uid ], [
            'group'     => 'imports',
            'reference' => $import_uid,
            'priority'  => 20,
        ] );

        return $import_uid;
    }

    public static function process_batch( array $payload ) {
        $import_uid = isset( $payload['import_uid'] ) ? (string) $payload['import_uid'] : '';
        if ( $import_uid === '' ) {
            throw new \RuntimeException( 'Missing import_uid in payload.' );
        }

        // Per-import lock prevents a queue worker and an inline-status-poll trigger from
        // double-processing the same offset.
        if ( ! Lock::acquire( 'import_' . $import_uid, 0 ) ) {
            return;
        }

        try {
            global $wpdb;
            $logs_table = Schema::table_name( 'import_logs' );

            $row = $wpdb->get_row(
                $wpdb->prepare( "SELECT * FROM {$logs_table} WHERE import_uid = %s", $import_uid ),
                ARRAY_A
            );
            if ( ! $row ) {
                throw new \RuntimeException( 'Import not found: ' . $import_uid );
            }
            if ( in_array( $row['status'], [ 'completed', 'failed', 'cancelled' ], true ) ) {
                return;
            }

            $meta = json_decode( $row['meta'] ?? '', true );
            if ( ! is_array( $meta ) ) {
                $meta = [];
            }

            $file_path = self::resolve_path( $row['file_name'] );
            if ( ! is_readable( $file_path ) ) {
                self::mark_failed( $import_uid, 'Source file missing on disk.' );
                return;
            }

            $batch_size = self::batch_size();
            $reader     = new CsvReader( $file_path, isset( $meta['delimiter'] ) ? $meta['delimiter'] : null );
            $reader->set_headers( isset( $meta['headers'] ) ? (array) $meta['headers'] : [] );
            $reader->seek( isset( $meta['byte_offset'] ) ? (int) $meta['byte_offset'] : 0 );

            $batch = [];
            while ( count( $batch ) < $batch_size ) {
                $r = $reader->next_row();
                if ( $r === null ) {
                    break;
                }
                $batch[] = $r;
            }
            $new_offset = (int) $reader->tell();
            unset( $reader );

            $batch_count = count( $batch );

            if ( $row['status'] !== 'processing' && $batch_count > 0 ) {
                $wpdb->update( $logs_table, [ 'status' => 'processing' ], [ 'id' => $row['id'] ] );
            }

            if ( $batch_count === 0 ) {
                self::mark_completed( $import_uid );
                return;
            }

            $processor = ProcessorFactory::for_type( $row['import_type'] );
            $context   = [
                'import_uid'  => $import_uid,
                'supplier_id' => isset( $meta['supplier_id'] ) ? (string) $meta['supplier_id'] : '',
                'source_file' => (string) $row['file_name'],
            ];
            $stats     = $processor->process_batch( $batch, $context );

            $meta['byte_offset'] = $new_offset;

            $wpdb->update( $logs_table, [
                'processed_records' => (int) $row['processed_records'] + $batch_count,
                'created_records'   => (int) $row['created_records']   + (int) ( $stats['created'] ?? 0 ),
                'updated_records'   => (int) $row['updated_records']   + (int) ( $stats['updated'] ?? 0 ),
                'skipped_records'   => (int) $row['skipped_records']   + (int) ( $stats['skipped'] ?? 0 ),
                'failed_records'    => (int) $row['failed_records']    + (int) ( $stats['failed']  ?? 0 ),
                'meta'              => wp_json_encode( $meta ),
            ], [ 'id' => $row['id'] ] );

            if ( $batch_count < $batch_size ) {
                self::mark_completed( $import_uid );
            } else {
                Queue::enqueue( 'import.process', [ 'import_uid' => $import_uid ], [
                    'group'     => 'imports',
                    'reference' => $import_uid,
                    'priority'  => 20,
                ] );
            }
        } finally {
            Lock::release( 'import_' . $import_uid );
        }
    }

    public static function status( $import_uid ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table_name( 'import_logs' ) . " WHERE import_uid = %s",
            $import_uid
        ), ARRAY_A );
        if ( ! $row ) {
            return null;
        }

        $total     = (int) $row['total_records'];
        $processed = (int) $row['processed_records'];
        $percent   = $total > 0 ? round( $processed / $total * 100, 1 ) : 0.0;

        $speed = null;
        $eta   = null;
        if ( ! empty( $row['started_at'] ) && $processed > 0 ) {
            $started = strtotime( $row['started_at'] . ' UTC' );
            $elapsed = max( 1, time() - $started );
            $speed   = round( $processed / $elapsed, 1 );
            if ( $speed > 0 && $total > $processed ) {
                $eta = (int) round( ( $total - $processed ) / $speed );
            }
        }

        // Expose `last_batch` metadata so the UI console can show per-batch timing.
        $last_batch = null;
        if ( ! empty( $row['meta'] ) ) {
            $meta = json_decode( $row['meta'], true );
            if ( is_array( $meta ) && isset( $meta['last_batch'] ) && is_array( $meta['last_batch'] ) ) {
                $last_batch = $meta['last_batch'];
            }
        }

        return [
            'import_uid'   => $import_uid,
            'status'       => $row['status'],
            'file_name'    => $row['file_name'],
            'import_type'  => $row['import_type'],
            'total'        => $total,
            'processed'    => $processed,
            'created'      => (int) $row['created_records'],
            'updated'      => (int) $row['updated_records'],
            'skipped'      => (int) $row['skipped_records'],
            'failed'       => (int) $row['failed_records'],
            'percent'      => (float) $percent,
            'speed_rps'    => $speed,
            'eta_seconds'  => $eta,
            'started_at'   => $row['started_at'],
            'completed_at' => $row['completed_at'],
            'duration_ms'  => isset( $row['duration_ms'] ) ? (int) $row['duration_ms'] : null,
            'error'        => $row['error_summary'],
            'last_batch'   => $last_batch,
        ];
    }

    public static function cancel( $import_uid ) {
        global $wpdb;
        $wpdb->update( Schema::table_name( 'import_logs' ), [
            'status'       => 'cancelled',
            'completed_at' => current_time( 'mysql', true ),
        ], [ 'import_uid' => $import_uid ] );
    }

    public static function recent( $limit = 20 ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT import_uid, import_type, file_name, total_records, processed_records,
                    failed_records, status, started_at, completed_at
             FROM " . Schema::table_name( 'import_logs' ) . "
             ORDER BY id DESC LIMIT %d",
            max( 1, (int) $limit )
        ), ARRAY_A ) ?: [];
    }

    public static function import_dir() {
        $cfg  = get_option( 'msce_settings_import', [] );
        $path = isset( $cfg['import_path'] ) ? (string) $cfg['import_path'] : '';
        if ( $path === '' ) {
            $upload = wp_upload_dir();
            $path   = trailingslashit( $upload['basedir'] ) . 'msce-imports/';
        }
        $path = trailingslashit( $path );

        if ( ! file_exists( $path ) ) {
            wp_mkdir_p( $path );
            // Best-effort hardening so the import directory isn't web-listable.
            @file_put_contents( $path . '.htaccess', "Require all denied\nDeny from all\n" );
            @file_put_contents( $path . 'index.php', '<?php // Silence is golden.' );
        }
        return $path;
    }

    public static function resolve_path( $file_name ) {
        $file_name = wp_basename( $file_name );
        return self::import_dir() . $file_name;
    }

    public static function batch_size() {
        $cfg = get_option( 'msce_settings_import', [] );
        return max( 50, min( 10000, isset( $cfg['batch_size'] ) ? (int) $cfg['batch_size'] : 1000 ) );
    }

    private static function count_data_rows( $path ) {
        $h = fopen( $path, 'rb' );
        if ( ! $h ) {
            return 0;
        }
        $count = 0;
        $first = true;
        while ( ! feof( $h ) ) {
            $line = fgets( $h );
            if ( $line === false ) {
                break;
            }
            if ( $first ) {
                $first = false;
                continue;
            }
            if ( trim( $line ) !== '' ) {
                $count++;
            }
        }
        fclose( $h );
        return $count;
    }

    private static function mark_completed( $import_uid ) {
        global $wpdb;
        $table = Schema::table_name( 'import_logs' );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, import_type, started_at FROM {$table} WHERE import_uid = %s", $import_uid ), ARRAY_A );
        if ( ! $row ) {
            return;
        }
        $started     = ! empty( $row['started_at'] ) ? strtotime( $row['started_at'] . ' UTC' ) : time();
        $duration_ms = max( 0, ( time() - $started ) * 1000 );
        $wpdb->update( $table, [
            'status'       => 'completed',
            'completed_at' => current_time( 'mysql', true ),
            'duration_ms'  => $duration_ms,
        ], [ 'id' => $row['id'] ] );

        /**
         * Fires when any import finishes successfully. Brand sync uses this
         * to optionally auto-queue itself after a price import.
         */
        do_action( 'msce_import_completed', $import_uid, (string) $row['import_type'] );
    }

    private static function mark_failed( $import_uid, $error ) {
        global $wpdb;
        $wpdb->update( Schema::table_name( 'import_logs' ), [
            'status'        => 'failed',
            'completed_at'  => current_time( 'mysql', true ),
            'error_summary' => substr( (string) $error, 0, 500 ),
        ], [ 'import_uid' => $import_uid ] );
    }
}
