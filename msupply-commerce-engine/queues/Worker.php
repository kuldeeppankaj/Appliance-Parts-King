<?php
/**
 * @package MSCE
 */

namespace MSCE\Queues;

use MSCE\Helpers\Helper;
use MSCE\Imports\ImportManager;

defined( 'ABSPATH' ) || exit;

final class Worker {

    const HOOK = 'msce_queue_dispatch';

    public static function register() {
        add_action( self::HOOK, [ __CLASS__, 'tick' ] );
    }

    /**
     * Drain available tasks until the time/memory budget is hit.
     *
     * @return int Number of tasks processed.
     */
    public static function tick( $budget_seconds = 25 ) {
        $started   = microtime( true );
        $worker_id = substr( wp_hash( php_uname( 'n' ) . '|' . getmypid() . '|' . $started ), 0, 32 );
        $processed = 0;
        $mem_cap   = self::memory_cap_bytes();

        while ( ( microtime( true ) - $started ) < (float) $budget_seconds ) {
            $task = Queue::claim_next( $worker_id );
            if ( ! $task ) {
                break;
            }
            try {
                self::dispatch( $task );
                Queue::complete( (int) $task['id'] );
            } catch ( \Throwable $e ) {
                Helper::log( 'Queue task failed', [
                    'task_type' => $task['task_type'],
                    'task_id'   => $task['id'],
                    'error'     => $e->getMessage(),
                ] );
                Queue::fail( (int) $task['id'], $e->getMessage() );
            }
            $processed++;

            if ( memory_get_usage( true ) > $mem_cap ) {
                break;
            }
        }
        return $processed;
    }

    private static function dispatch( array $task ) {
        $payload = json_decode( $task['payload'] ?? '', true );
        if ( ! is_array( $payload ) ) {
            $payload = [];
        }
        switch ( $task['task_type'] ) {
            case 'import.process':
                ImportManager::process_batch( $payload );
                return;
            case 'wc.sync_batch':
            case 'brands.sync_batch':
                // Retired task types: the WooCommerce product / brand-term sync was
                // removed. Tasks already sitting in the queue are completed quietly
                // so the worker never throws "Unknown task type" on old rows.
                Helper::log( 'Skipped retired queue task', [ 'task_type' => $task['task_type'] ] );
                return;
            default:
                /**
                 * Allow other modules to handle task types added in later phases.
                 *
                 * @param bool   $handled Whether the task was handled.
                 * @param array  $task    The full task row.
                 * @param array  $payload The decoded payload.
                 */
                $handled = apply_filters( 'msce_queue_dispatch', false, $task, $payload );
                if ( ! $handled ) {
                    throw new \RuntimeException( 'Unknown task type: ' . $task['task_type'] );
                }
        }
    }

    private static function memory_cap_bytes() {
        $cfg = get_option( 'msce_settings_performance', [] );
        $mb  = isset( $cfg['memory_cap_mb'] ) ? (int) $cfg['memory_cap_mb'] : 512;
        return (int) ( $mb * 1024 * 1024 * 0.85 );
    }
}
