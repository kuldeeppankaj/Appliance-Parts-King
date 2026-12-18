<?php
/**
 * Thrown for hard transport/protocol failures (network error, non-2xx HTTP,
 * unparseable body). Encompass *business* errors (errorCode !== 100) are NOT
 * exceptions — they are inspected via Response, mirroring how the theme checks
 * the errorCode (100 / -204 / -206) without throwing.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Api\Exceptions;

defined( 'ABSPATH' ) || exit;

class ApiException extends \RuntimeException {

	/** @var string */
	private $operation;

	/**
	 * @param string          $message   Message.
	 * @param string          $operation Operation key that failed.
	 * @param int             $code      Code (e.g. HTTP status).
	 * @param \Throwable|null $previous  Previous throwable.
	 */
	public function __construct( $message, $operation = '', $code = 0, $previous = null ) {
		parent::__construct( $message, (int) $code, $previous );
		$this->operation = (string) $operation;
	}

	public function operation() {
		return $this->operation;
	}
}
