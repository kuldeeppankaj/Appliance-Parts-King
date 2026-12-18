<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Helpers\CliRunner;
use MSCE\Imports\FileValidator;
use MSCE\Imports\ImportManager;
use MSCE\Imports\UploadHandler;

defined( 'ABSPATH' ) || exit;

final class ImportTab extends AbstractTab {

    public function slug() { return 'import'; }
    public function label() { return __( 'Imports', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_import'; }

    public function defaults() {
        return [
            'batch_size'    => 500,
            'max_file_size' => 256,
            'import_path'   => trailingslashit( wp_upload_dir()['basedir'] ?? '' ) . 'msce-imports/',
            'allowed_types' => 'csv,txt,tsv,psv',
            'cli_enabled'   => 0,
            'cli_wp_path'   => '',
        ];
    }

    public function sanitize( array $input ) {
        return [
            'batch_size'    => max( 50, min( 10000, (int) ( $input['batch_size'] ?? 500 ) ) ),
            'max_file_size' => max( 1, min( 4096, (int) ( $input['max_file_size'] ?? 256 ) ) ),
            'import_path'   => sanitize_text_field( $input['import_path'] ?? '' ),
            'allowed_types' => sanitize_text_field( $input['allowed_types'] ?? 'csv,txt,tsv,psv' ),
            'cli_enabled'   => empty( $input['cli_enabled'] ) ? 0 : 1,
            'cli_wp_path'   => sanitize_text_field( $input['cli_wp_path'] ?? '' ),
        ];
    }

    public function render( array $values ) {
        ?>
        <h2><?php esc_html_e( 'Import settings', 'msupply-commerce-engine' ); ?></h2>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="msce-batch-size"><?php esc_html_e( 'Batch size', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-batch-size" type="number" min="50" max="10000" step="50" name="msce[batch_size]" value="<?php echo esc_attr( $values['batch_size'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Rows processed per worker tick. Higher = faster but more memory.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-max-file"><?php esc_html_e( 'Max file size (MB)', 'msupply-commerce-engine' ); ?></label></th>
                <td><input id="msce-max-file" type="number" min="1" max="4096" name="msce[max_file_size]" value="<?php echo esc_attr( $values['max_file_size'] ); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-import-path"><?php esc_html_e( 'Import directory', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-import-path" type="text" class="large-text code" name="msce[import_path]" value="<?php echo esc_attr( $values['import_path'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Absolute path watched by the import engine.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-allowed-types"><?php esc_html_e( 'Allowed file types', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-allowed-types" type="text" class="regular-text" name="msce[allowed_types]" value="<?php echo esc_attr( $values['allowed_types'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Comma-separated extensions. Supplier feeds are pipe-separated .txt files.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e( 'Fast import (WP-CLI worker)', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle"><?php esc_html_e( 'When enabled, clicking "Submit Import" spawns a `wp msce import` worker in the background. The browser keeps polling and shows live progress, but the heavy work runs in CLI — 5–10× faster than the AJAX path on large feeds. Falls back silently to AJAX if CLI is unavailable.', 'msupply-commerce-engine' ); ?></p>
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Use CLI worker', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[cli_enabled]" value="1" <?php checked( $values['cli_enabled'], 1 ); ?>>
                        <?php esc_html_e( 'Background-spawn `wp msce import --uid=<id>` on submit.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-cli-wp-path"><?php esc_html_e( 'WP-CLI binary path', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-cli-wp-path" type="text" class="large-text code" name="msce[cli_wp_path]" value="<?php echo esc_attr( $values['cli_wp_path'] ); ?>" placeholder="wp">
                    <p class="description">
                        <?php esc_html_e( 'Absolute path to the `wp` (or wp.bat on Windows) binary. Leave empty to use whatever resolves on the web server user\'s PATH.', 'msupply-commerce-engine' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Status', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <?php
                    $probe = CliRunner::probe();
                    if ( $probe['ok'] ) :
                        ?>
                        <span class="msce-status msce-status-pass"><?php esc_html_e( 'READY', 'msupply-commerce-engine' ); ?></span>
                        <code><?php echo esc_html( $probe['version'] ); ?></code>
                    <?php else : ?>
                        <span class="msce-status msce-status-fail"><?php esc_html_e( 'NOT AVAILABLE', 'msupply-commerce-engine' ); ?></span>
                        <?php if ( $probe['error'] !== '' ) : ?>
                            <code><?php echo esc_html( $probe['error'] ); ?></code>
                        <?php endif; ?>
                        <p class="description"><?php esc_html_e( 'The toggle above is ignored when CLI is unavailable — uploads fall back to the AJAX path automatically.', 'msupply-commerce-engine' ); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
        <?php
    }

    public function render_after_form( array $values ) {
        $upload_nonce = wp_create_nonce( UploadHandler::NONCE_ACTION );
        $extensions   = FileValidator::allowed_extensions();
        $max_mb       = FileValidator::file_size_limit_mb();
        $batch_size   = ImportManager::batch_size();
        $recent       = ImportManager::recent( 10 );
        $accept       = '.' . implode( ',.', $extensions );
        ?>

        <div class="msce-card msce-import-card" data-upload-nonce="<?php echo esc_attr( $upload_nonce ); ?>">
            <h2><?php esc_html_e( 'Upload price file', 'msupply-commerce-engine' ); ?></h2>
            <p class="msce-subtitle">
                <?php printf(
                    /* translators: 1: extensions list, 2: max MB, 3: batch size */
                    esc_html__( 'Accepted: %1$s · Max size: %2$d MB · Batch size: %3$s rows/tick. All 19 supplier columns are stored in msce_parts, which feeds the storefront catalogue directly.', 'msupply-commerce-engine' ),
                    esc_html( implode( ', ', $extensions ) ),
                    (int) $max_mb,
                    esc_html( number_format_i18n( $batch_size ) )
                ); ?>
            </p>

            <table class="form-table">
                <tr>
                    <th scope="row"><label for="msce-supplier-id"><?php esc_html_e( 'Supplier ID (optional)', 'msupply-commerce-engine' ); ?></label></th>
                    <td><input id="msce-supplier-id" type="text" class="regular-text"></td>
                </tr>
            </table>

            <div id="msce-dropzone" class="msce-dropzone" tabindex="0">
                <p class="msce-dropzone-hint">
                    <strong><?php esc_html_e( 'Drop a file here', 'msupply-commerce-engine' ); ?></strong>
                    <?php esc_html_e( 'or', 'msupply-commerce-engine' ); ?>
                    <button type="button" class="button button-primary" id="msce-pick-file"><?php esc_html_e( 'Choose file', 'msupply-commerce-engine' ); ?></button>
                </p>
                <input id="msce-file-input" type="file" accept="<?php echo esc_attr( $accept ); ?>" style="display:none">
            </div>

            <div id="msce-progress" class="msce-progress" hidden>
                <div class="msce-progress-label">
                    <span id="msce-progress-stage"><?php esc_html_e( 'Preparing…', 'msupply-commerce-engine' ); ?></span>
                    <span id="msce-progress-percent">0%</span>
                </div>
                <div class="msce-progress-bar"><div class="msce-progress-fill" id="msce-progress-fill" style="width:0%"></div></div>
                <table class="msce-progress-table">
                    <tr>
                        <th><?php esc_html_e( 'File', 'msupply-commerce-engine' ); ?></th>
                        <td id="msce-progress-file">—</td>
                        <th><?php esc_html_e( 'Speed', 'msupply-commerce-engine' ); ?></th>
                        <td id="msce-progress-speed">—</td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Processed', 'msupply-commerce-engine' ); ?></th>
                        <td id="msce-progress-processed">0 / 0</td>
                        <th><?php esc_html_e( 'ETA', 'msupply-commerce-engine' ); ?></th>
                        <td id="msce-progress-eta">—</td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Created / Updated', 'msupply-commerce-engine' ); ?></th>
                        <td id="msce-progress-cu">0 / 0</td>
                        <th><?php esc_html_e( 'Skipped / Failed', 'msupply-commerce-engine' ); ?></th>
                        <td id="msce-progress-sf">0 / 0</td>
                    </tr>
                </table>

                <p class="msce-action-row">
                    <button type="button" class="button button-primary button-large" id="msce-submit-import" hidden>
                        <?php esc_html_e( 'Submit Import', 'msupply-commerce-engine' ); ?>
                    </button>
                    <button type="button" class="button" id="msce-discard-upload" hidden><?php esc_html_e( 'Discard', 'msupply-commerce-engine' ); ?></button>
                    <button type="button" class="button" id="msce-cancel-import" hidden><?php esc_html_e( 'Cancel import', 'msupply-commerce-engine' ); ?></button>
                    <button type="button" class="button" id="msce-new-import" hidden><?php esc_html_e( 'Start another', 'msupply-commerce-engine' ); ?></button>
                </p>

                <div class="msce-log-wrap">
                    <div class="msce-log-header">
                        <span><?php esc_html_e( 'Console', 'msupply-commerce-engine' ); ?></span>
                        <button type="button" class="button-link" id="msce-log-clear"><?php esc_html_e( 'Clear', 'msupply-commerce-engine' ); ?></button>
                    </div>
                    <div id="msce-upload-log" class="msce-log" role="log" aria-live="polite"></div>
                </div>

                <div id="msce-cli-console-wrap" class="msce-log-wrap" hidden>
                    <div class="msce-log-header">
                        <span><?php esc_html_e( 'CLI worker output (live)', 'msupply-commerce-engine' ); ?></span>
                        <span id="msce-cli-console-status" class="msce-muted"></span>
                    </div>
                    <pre id="msce-cli-console" class="msce-log" role="log" aria-live="polite" style="white-space:pre;"></pre>
                </div>

                <div id="msce-import-error" class="msce-error" hidden></div>
            </div>
        </div>

        <h2 class="msce-section-title"><?php esc_html_e( 'Recent imports', 'msupply-commerce-engine' ); ?></h2>
        <table class="widefat striped msce-recent-imports">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Started', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Type', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'File / Source', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Processed', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Failed', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Completed', 'msupply-commerce-engine' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $recent ) ) : ?>
                    <tr><td colspan="7"><?php esc_html_e( 'No imports yet.', 'msupply-commerce-engine' ); ?></td></tr>
                <?php else : foreach ( $recent as $r ) :
                    $status_class = $r['status'] === 'completed' ? 'pass' : ( in_array( $r['status'], [ 'failed', 'cancelled' ], true ) ? 'fail' : 'warn' );
                    ?>
                    <tr>
                        <td><?php echo esc_html( $r['started_at'] ); ?></td>
                        <td><?php echo esc_html( $r['import_type'] ); ?></td>
                        <td><code><?php echo esc_html( $r['file_name'] ); ?></code></td>
                        <td><?php echo esc_html( number_format_i18n( (int) $r['processed_records'] ) . ' / ' . number_format_i18n( (int) $r['total_records'] ) ); ?></td>
                        <td><?php echo esc_html( number_format_i18n( (int) $r['failed_records'] ) ); ?></td>
                        <td><span class="msce-status msce-status-<?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( strtoupper( $r['status'] ) ); ?></span></td>
                        <td><?php echo esc_html( $r['completed_at'] ?: '—' ); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
        <?php
    }
}
