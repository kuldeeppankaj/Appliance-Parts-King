<?php
/**
 * @package MSCE
 */

namespace MSCE\Imports\Processors;

defined( 'ABSPATH' ) || exit;

final class ProcessorFactory {

    public static function for_type( $type ) {
        if ( $type === 'price' ) {
            return new PartsProcessor();
        }
        throw new \RuntimeException( sprintf( 'Unknown import type: %s', $type ) );
    }
}
