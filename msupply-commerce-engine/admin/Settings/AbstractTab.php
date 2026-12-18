<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings;

defined( 'ABSPATH' ) || exit;

abstract class AbstractTab {

    /** Unique tab slug used in the URL ?tab= and POST body. */
    abstract public function slug();

    /** Human-readable label rendered in the nav tab. */
    abstract public function label();

    /** WP option key this tab persists into. */
    abstract public function option_key();

    /** Render form fields inside the open <form> tag. */
    abstract public function render( array $values );

    /** Default values merged in when the option is empty. */
    public function defaults() {
        return [];
    }

    /** Sanitize/transform raw POST input before persistence. */
    public function sanitize( array $input ) {
        return $input;
    }

    /**
     * Render content AFTER the settings <form> closes. Use this for actions
     * that own their own AJAX flow (file uploads, sync buttons) and shouldn't
     * be submitted with the settings form.
     */
    public function render_after_form( array $values ) {
        // Optional override.
    }

    public function get_values() {
        $stored = get_option( $this->option_key(), [] );
        if ( ! is_array( $stored ) ) {
            $stored = [];
        }
        return wp_parse_args( $stored, $this->defaults() );
    }
}
