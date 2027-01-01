<?php
/**
 * Errors of the REST routes.
 *
 * @package GenReady
 */

namespace GenReady\Admin;

use GenReady\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a failure into a WP_Error with a plain message. The status is 402, 429
 * or 400 only: apiFetch treats 401 and 403 as an expired login.
 */
final class RestError {
	/** Error codes that mean the plan does not include the action. */
	const PLAN_CODES = array( 'PLAN_REQUIRED', 'DOMAIN_LIMIT_REACHED', 'CREDITS_EXHAUSTED' );

	/**
	 * A failed API call as a REST error with a plain message.
	 *
	 * @param ApiError $error The failure.
	 */
	public static function from_api( ApiError $error ): \WP_Error {
		return self::make( $error->user_message(), $error->code, self::status_for( $error->code, $error->status ) );
	}

	/**
	 * A refusal array from a unit as a REST error. SiteSetup and the file
	 * writes add 'code' (and SiteSetup 'status') so the script can show the
	 * next step.
	 *
	 * @param array $result array( 'error' => string, 'code'? => string, 'status'? => int|null ).
	 * @param array $extra  More error data for the script, for example array( 'tag_on' => bool ).
	 */
	public static function from_result( array $result, array $extra = array() ): \WP_Error {
		$code = is_string( $result['code'] ?? null ) && '' !== $result['code'] ? $result['code'] : 'GENREADY_ERROR';
		return self::make( (string) $result['error'], $code, self::status_for( $code, $result['status'] ?? null ), $extra );
	}

	/**
	 * A REST error. The status is never 401 or 403.
	 *
	 * @param string $message Plain text for the admin.
	 * @param string $code    Machine code for the script.
	 * @param int    $status  400, 402 or 429.
	 * @param array  $extra   More data for the script. It cannot replace status or genready_code.
	 */
	public static function make( string $message, string $code = 'GENREADY_ERROR', int $status = 400, array $extra = array() ): \WP_Error {
		return new \WP_Error(
			'genready_error',
			$message,
			array(
				'status'        => in_array( $status, array( 400, 402, 429 ), true ) ? $status : 400,
				'genready_code' => $code,
			) + $extra
		);
	}

	/**
	 * The REST status for an error: 402 when the plan does not include the
	 * action, 429 when GenReady is busy, else 400.
	 *
	 * @param string   $code   Error code.
	 * @param int|null $status HTTP status from GenReady, if any.
	 */
	private static function status_for( string $code, $status ): int {
		if ( in_array( $code, self::PLAN_CODES, true ) ) {
			return 402;
		}
		return 429 === $status ? 429 : 400;
	}
}
