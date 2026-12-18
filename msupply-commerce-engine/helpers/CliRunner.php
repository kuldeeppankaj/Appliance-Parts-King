<?php
/**
 * @package MSCE
 */

namespace MSCE\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Spawn `wp msce` commands in the background from web/admin context.
 *
 * Lets the admin "Submit Import" button fire a CLI worker that drains the
 * import at full speed while the browser keeps polling status. The user gets
 * CLI throughput without ever touching a terminal.
 *
 * Safe-by-default:
 *  - Only fires when admins enable the setting AND `exec()` is callable.
 *  - Passes `--path=ABSPATH` so wp-cli targets THIS WordPress install (not
 *    whatever cwd PHP-FPM happens to inherit).
 *  - Quotes every argument through escapeshellarg so SQL/shell injection via
 *    import_uid is impossible.
 *  - Detaches cleanly on both POSIX (`&`) and Windows (`start /B` via popen).
 */
final class CliRunner {

    /**
     * Should we attempt to shell out? Returns false on any of:
     *  - exec() disabled in php.ini
     *  - "Use CLI worker for imports" setting unchecked
     *  - WP-CLI binary lookup returns nothing
     */
    public static function is_enabled() {
        if ( ! self::exec_available() ) {
            return false;
        }
        $cfg = get_option( 'msce_settings_import', [] );
        if ( empty( $cfg['cli_enabled'] ) ) {
            return false;
        }
        return self::wp_binary() !== '';
    }

    /** Read the configured wp binary, or fall back to 'wp' on PATH. */
    public static function wp_binary() {
        $cfg  = get_option( 'msce_settings_import', [] );
        $path = isset( $cfg['cli_wp_path'] ) ? trim( (string) $cfg['cli_wp_path'] ) : '';
        return $path !== '' ? $path : 'wp';
    }

    /**
     * Quick check: is the wp binary callable from this PHP process? Used by
     * the settings page to render a green/red indicator.
     *
     * @return array{ok:bool, version:string, error:string}
     */
    public static function probe() {
        if ( ! self::exec_available() ) {
            return [ 'ok' => false, 'version' => '', 'error' => 'PHP exec() is disabled or unavailable.' ];
        }
        $wp     = self::wp_binary();
        $cmd    = escapeshellarg( $wp ) . ' --version 2>&1';
        $output = [];
        $code   = 1;
        @exec( $cmd, $output, $code );
        $joined = trim( implode( "\n", $output ) );
        if ( $code !== 0 || $joined === '' ) {
            return [
                'ok'      => false,
                'version' => '',
                'error'   => $joined !== '' ? $joined : 'wp binary not found or returned non-zero.',
            ];
        }
        if ( stripos( $joined, 'wp-cli' ) === false ) {
            return [ 'ok' => false, 'version' => $joined, 'error' => 'Binary responded but does not look like WP-CLI.' ];
        }
        return [ 'ok' => true, 'version' => $joined, 'error' => '' ];
    }

    /**
     * Spawn `wp msce import --uid=<uid>` in the background.
     *
     * Returns true if the command was dispatched. The CLI process then drains
     * the import + chains brand/category/product sync. Its stdout/stderr are
     * tee'd to a per-run log file so the admin can tail it through the
     * live-console widget — same UX as watching an SSH terminal, without SSH.
     *
     * @return bool
     */
    public static function spawn_msce_import( $import_uid ) {
        if ( ! self::is_enabled() ) {
            return false;
        }
        $import_uid = (string) $import_uid;
        if ( $import_uid === '' ) {
            return false;
        }
        $log_path = self::log_path_for( $import_uid );
        return self::dispatch( [
            '--path=' . untrailingslashit( ABSPATH ),
            'msce',
            'import',
            '--uid=' . $import_uid,
        ], $log_path );
    }

    /**
     * Absolute path to the per-run CLI log. Lives inside the import directory
     * because we already enforce a `.htaccess` deny there in
     * ImportManager::import_dir() — log contents aren't web-readable.
     */
    public static function log_path_for( $import_uid ) {
        $uid = preg_replace( '/[^a-z0-9\-]/i', '', (string) $import_uid );
        if ( $uid === '' ) {
            return '';
        }
        $dir = self::log_dir();
        return $dir === '' ? '' : $dir . 'cli-' . $uid . '.log';
    }

    /**
     * Where the CLI logs live. Same directory as uploaded files so we don't
     * have to invent a second protected location.
     */
    public static function log_dir() {
        if ( ! class_exists( '\MSCE\Imports\ImportManager' ) ) {
            require_once MSCE_PATH . 'imports/ImportManager.php';
        }
        return \MSCE\Imports\ImportManager::import_dir();
    }

    /**
     * Low-level: assemble the command line and fire-and-forget.
     * If $log_path is provided, stdout+stderr are appended to that file so the
     * admin can tail it in the live-console widget. If empty, output goes to
     * /dev/null (NUL on Windows).
     *
     * @param string[] $args
     * @param string   $log_path Optional absolute path to write CLI output.
     */
    private static function dispatch( array $args, $log_path = '' ) {
        $wp  = self::wp_binary();
        $cmd = escapeshellarg( $wp ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $args ) );

        $is_windows = self::is_windows();

        // Pre-create the log file so the tail endpoint can open it before the
        // CLI process actually writes its first line.
        if ( $log_path !== '' ) {
            $log_dir = dirname( $log_path );
            if ( ! is_dir( $log_dir ) ) {
                @mkdir( $log_dir, 0755, true );
            }
            @file_put_contents( $log_path, '' );
        }

        $null = $is_windows ? 'NUL' : '/dev/null';
        $sink = $log_path !== '' ? escapeshellarg( $log_path ) : $null;

        try {
            if ( $is_windows ) {
                // `start /B` detaches; popen+pclose returns immediately even
                // though the child keeps running. The first "" is start's
                // window-title placeholder (required when the command is quoted).
                $full = 'start /B "" ' . $cmd . ' > ' . $sink . ' 2>&1';
                $proc = @popen( $full, 'r' );
                if ( $proc === false ) {
                    Helper::log( 'CliRunner popen failed (Windows)', [ 'cmd' => $full ] );
                    return false;
                }
                pclose( $proc );
                return true;
            }
            // POSIX: trailing `&` so PHP returns to the request immediately;
            // the child survives the SAPI exit. Redirect stdout AND stderr to
            // the same sink so the console widget sees errors too.
            @exec( $cmd . ' > ' . $sink . ' 2>&1 &' );
            return true;
        } catch ( \Throwable $e ) {
            Helper::log( 'CliRunner dispatch threw', [ 'error' => $e->getMessage() ] );
            return false;
        }
    }

    private static function exec_available() {
        if ( ! function_exists( 'exec' ) ) {
            return false;
        }
        $disabled = ini_get( 'disable_functions' );
        if ( $disabled === '' || $disabled === false ) {
            return true;
        }
        $list = array_map( 'trim', explode( ',', $disabled ) );
        return ! in_array( 'exec', $list, true ) && ! in_array( 'popen', $list, true );
    }

    private static function is_windows() {
        return DIRECTORY_SEPARATOR === '\\';
    }
}
