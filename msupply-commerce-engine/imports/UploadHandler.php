<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports;

use MSCE\Admin\Admin;
use MSCE\Helpers\CliRunner;
use MSCE\Helpers\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX-based chunked upload + import control surface.
 *
 *   POST msce_upload_chunk      receives one chunk, appends to {upload_uid}.part
 *   POST msce_upload_finalize   renames temp → final, runs validator, creates import row, enqueues
 *   GET  msce_import_status     returns progress JSON (also drives one batch inline)
 *   POST msce_import_cancel     aborts an in-flight import
 */
final class UploadHandler {

    const ACTION_CHUNK       = 'msce_upload_chunk';
    const ACTION_FINALIZE    = 'msce_upload_finalize';
    const ACTION_STATUS      = 'msce_import_status';
    const ACTION_RUN_BATCH   = 'msce_run_batch';
    const ACTION_CANCEL      = 'msce_import_cancel';
    const ACTION_TAIL_CLI    = 'msce_tail_cli';
    const NONCE_ACTION       = 'msce_upload';

    public function register() {
        add_action( 'wp_ajax_' . self::ACTION_CHUNK,       [ $this, 'handle_chunk' ] );
        add_action( 'wp_ajax_' . self::ACTION_FINALIZE,    [ $this, 'handle_finalize' ] );
        add_action( 'wp_ajax_' . self::ACTION_STATUS,      [ $this, 'handle_status' ] );
        add_action( 'wp_ajax_' . self::ACTION_RUN_BATCH,   [ $this, 'handle_run_batch' ] );
        add_action( 'wp_ajax_' . self::ACTION_CANCEL,      [ $this, 'handle_cancel' ] );
        add_action( 'wp_ajax_' . self::ACTION_TAIL_CLI,    [ $this, 'handle_tail_cli' ] );
    }

    public function handle_chunk() {
        $this->guard();

        $upload_uid   = isset( $_POST['upload_uid'] )   ? sanitize_key( wp_unslash( $_POST['upload_uid'] ) ) : '';
        $chunk_index  = isset( $_POST['chunk_index'] )  ? (int) $_POST['chunk_index']  : -1;
        $total_chunks = isset( $_POST['total_chunks'] ) ? (int) $_POST['total_chunks'] : 0;
        $file_name    = isset( $_POST['file_name'] )    ? sanitize_file_name( wp_unslash( $_POST['file_name'] ) ) : '';

        if ( $upload_uid === '' || $chunk_index < 0 || $total_chunks <= 0 || $file_name === '' ) {
            wp_send_json_error( [ 'message' => __( 'Invalid chunk parameters.', 'msupply-commerce-engine' ) ], 400 );
        }
        if ( empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Chunk missing or not a POST upload.', 'msupply-commerce-engine' ) ], 400 );
        }
        try {
            FileValidator::validate_extension( $file_name );
        } catch ( \Throwable $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage() ], 400 );
        }

        $dir       = ImportManager::import_dir();
        $temp_path = $dir . $upload_uid . '.part';

        $current_size = file_exists( $temp_path ) ? (int) filesize( $temp_path ) : 0;
        $chunk_size   = (int) filesize( $_FILES['chunk']['tmp_name'] );
        $max_bytes    = FileValidator::file_size_limit_mb() * 1024 * 1024;

        // The browser sends 1 MB chunks. A much bigger "chunk" means an old/cached admin.js
        // that sends the whole rest of the file each time, which would corrupt the file.
        // Refuse it (and drop the partial file) instead of silently appending duplicates.
        if ( $chunk_size > 16 * 1024 * 1024 ) {
            @unlink( $temp_path );
            wp_send_json_error( [
                'message' => __( 'The upload script is out of date. Hard-refresh this page (Ctrl+F5) and upload again.', 'msupply-commerce-engine' ),
            ], 400 );
        }

        if ( ( $current_size + $chunk_size ) > $max_bytes ) {
            @unlink( $temp_path );
            wp_send_json_error( [
                'message' => sprintf(
                    /* translators: %d: maximum size in megabytes. */
                    __( 'File exceeds maximum size of %d MB.', 'msupply-commerce-engine' ),
                    (int) ( $max_bytes / 1024 / 1024 )
                ),
            ], 413 );
        }

        $mode = $chunk_index === 0 ? 'wb' : 'ab';
        $out  = fopen( $temp_path, $mode );
        if ( ! $out ) {
            wp_send_json_error( [ 'message' => __( 'Cannot write upload file.', 'msupply-commerce-engine' ) ], 500 );
        }
        $in = fopen( $_FILES['chunk']['tmp_name'], 'rb' );
        if ( ! $in ) {
            fclose( $out );
            wp_send_json_error( [ 'message' => __( 'Cannot read chunk.', 'msupply-commerce-engine' ) ], 500 );
        }
        while ( ! feof( $in ) ) {
            fwrite( $out, fread( $in, 1024 * 1024 ) );
        }
        fclose( $in );
        fclose( $out );

        wp_send_json_success( [
            'chunk_index'    => $chunk_index,
            'received_bytes' => (int) filesize( $temp_path ),
            'is_last'        => $chunk_index >= ( $total_chunks - 1 ),
        ] );
    }

    public function handle_finalize() {
        $this->guard();

        $upload_uid      = isset( $_POST['upload_uid'] )  ? sanitize_key( wp_unslash( $_POST['upload_uid'] ) ) : '';
        $file_name       = isset( $_POST['file_name'] )   ? sanitize_file_name( wp_unslash( $_POST['file_name'] ) ) : '';
        $supplier_id     = isset( $_POST['supplier_id'] ) ? sanitize_text_field( wp_unslash( $_POST['supplier_id'] ) ) : '';
        $allow_duplicate = ! empty( $_POST['allow_duplicate'] );
        $import_type     = 'price'; // Only price files are supported via upload.

        if ( $upload_uid === '' || $file_name === '' ) {
            wp_send_json_error( [ 'message' => __( 'Missing upload parameters.', 'msupply-commerce-engine' ) ], 400 );
        }

        $dir       = ImportManager::import_dir();
        $temp_path = $dir . $upload_uid . '.part';
        if ( ! is_readable( $temp_path ) ) {
            wp_send_json_error( [ 'message' => __( 'Upload not found — please re-upload.', 'msupply-commerce-engine' ) ], 404 );
        }

        $final_name = $upload_uid . '_' . $file_name;
        $final_path = $dir . $final_name;
        if ( ! @rename( $temp_path, $final_path ) ) {
            wp_send_json_error( [ 'message' => __( 'Cannot finalize upload.', 'msupply-commerce-engine' ) ], 500 );
        }

        try {
            $import_uid = ImportManager::create_import( [
                'file_path'       => $final_path,
                'file_name'       => $final_name,
                'import_type'     => $import_type,
                'supplier_id'     => $supplier_id,
                'allow_duplicate' => $allow_duplicate,
            ] );
        } catch ( \Throwable $e ) {
            @unlink( $final_path );
            wp_send_json_error( [ 'message' => $e->getMessage() ], 400 );
        }

        // Fast-import path: spawn `wp msce import --uid=<uid>` in the background.
        // CLI drains the import into msce_parts at full speed; the browser keeps
        // polling import_logs and shows live progress.
        // Silently no-ops if exec() is disabled or the setting is off — falls
        // back to the existing AJAX-driven path.
        $cli_dispatched = CliRunner::spawn_msce_import( $import_uid );
        if ( $cli_dispatched ) {
            Helper::log( 'Dispatched CLI worker for import', [ 'import_uid' => $import_uid ] );
        }

        wp_send_json_success( [
            'import_uid'     => $import_uid,
            'status'         => ImportManager::status( $import_uid ),
            'cli_dispatched' => (bool) $cli_dispatched,
        ] );
    }

    /**
     * Read-only status endpoint. Returns the current import_logs row as JSON.
     * Does NOT drive batches — that's handled by handle_run_batch() which the
     * JS calls concurrently. This split is what lets the UI poll at 800ms even
     * when a single batch takes 20+ seconds (image-heavy syncs).
     */
    public function handle_status() {
        $this->guard( 'GET' );

        $import_uid = isset( $_REQUEST['import_uid'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['import_uid'] ) ) : '';
        if ( $import_uid === '' ) {
            wp_send_json_error( [ 'message' => __( 'Missing import_uid.', 'msupply-commerce-engine' ) ], 400 );
        }
        $status = ImportManager::status( $import_uid );
        if ( ! $status ) {
            wp_send_json_error( [ 'message' => __( 'Import not found.', 'msupply-commerce-engine' ) ], 404 );
        }
        wp_send_json_success( $status );
    }

    /**
     * Driver endpoint. Runs exactly one batch for the import_uid and returns
     * the updated status. JS calls this in a recursive chain (next fires when
     * previous returns) so the lock is never contended and we don't pile up
     * pending requests in the browser's connection pool.
     */
    public function handle_run_batch() {
        $this->guard();

        $import_uid = isset( $_POST['import_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['import_uid'] ) ) : '';
        if ( $import_uid === '' ) {
            wp_send_json_error( [ 'message' => __( 'Missing import_uid.', 'msupply-commerce-engine' ) ], 400 );
        }
        $status = ImportManager::status( $import_uid );
        if ( ! $status ) {
            wp_send_json_error( [ 'message' => __( 'Import not found.', 'msupply-commerce-engine' ) ], 404 );
        }

        if ( in_array( $status['status'], [ 'queued', 'processing' ], true ) && $status['total'] > 0 ) {
            try {
                if ( in_array( $status['import_type'], [ 'wc_sync', 'brand_sync' ], true ) ) {
                    // Retired run types (WooCommerce product / brand-term sync):
                    // close any leftover run so it can't stay "processing" forever.
                    ImportManager::cancel( $import_uid );
                } else {
                    ImportManager::process_batch( [ 'import_uid' => $import_uid ] );
                }
                $status = ImportManager::status( $import_uid );
            } catch ( \Throwable $e ) {
                $status['runtime_error'] = $e->getMessage();
            }
        }

        wp_send_json_success( $status );
    }

    public function handle_cancel() {
        $this->guard();
        $import_uid = isset( $_POST['import_uid'] ) ? sanitize_text_field( wp_unslash( $_POST['import_uid'] ) ) : '';
        if ( $import_uid === '' ) {
            wp_send_json_error( [ 'message' => __( 'Missing import_uid.', 'msupply-commerce-engine' ) ], 400 );
        }
        ImportManager::cancel( $import_uid );
        wp_send_json_success( [ 'import_uid' => $import_uid ] );
    }

    /**
     * Stream new bytes from the CLI log file for a given import_uid.
     *
     * Read-only, admin-only, path-restricted to ImportManager::import_dir()
     * with the exact filename pattern `cli-<uid>.log`. The uid is sanitized
     * to [a-z0-9-] before constructing the path so traversal isn't possible
     * even if a caller smuggles in `..` characters.
     *
     * Caps each response at 64 KB so a runaway log can't OOM the browser.
     */
    public function handle_tail_cli() {
        $this->guard( 'GET' );

        $import_uid = isset( $_REQUEST['import_uid'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['import_uid'] ) ) : '';
        $offset     = isset( $_REQUEST['offset'] ) ? max( 0, (int) $_REQUEST['offset'] ) : 0;
        if ( $import_uid === '' ) {
            wp_send_json_error( [ 'message' => __( 'Missing import_uid.', 'msupply-commerce-engine' ) ], 400 );
        }

        $log_path = CliRunner::log_path_for( $import_uid );
        if ( $log_path === '' || ! file_exists( $log_path ) ) {
            wp_send_json_success( [
                'content'    => '',
                'size'       => 0,
                'new_offset' => 0,
                'exists'     => false,
            ] );
        }

        clearstatcache( true, $log_path );
        $size = (int) filesize( $log_path );
        if ( $offset >= $size ) {
            wp_send_json_success( [
                'content'    => '',
                'size'       => $size,
                'new_offset' => $size,
                'exists'     => true,
            ] );
        }

        $max_read = 64 * 1024; // 64 KB per poll
        $to_read  = min( $max_read, $size - $offset );

        $fp = @fopen( $log_path, 'rb' );
        if ( ! $fp ) {
            wp_send_json_error( [ 'message' => __( 'Could not open CLI log.', 'msupply-commerce-engine' ) ], 500 );
        }
        @fseek( $fp, $offset );
        $content = (string) @fread( $fp, $to_read );
        @fclose( $fp );

        wp_send_json_success( [
            'content'    => $content,
            'size'       => $size,
            'new_offset' => $offset + strlen( $content ),
            'exists'     => true,
        ] );
    }

    private function guard( $method = 'POST' ) {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION );
    }
}
