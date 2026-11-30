<?php
// The WordPress functions that WpHttpClient::request() calls, for a unit test in a process of its
// own: hooks are taken and dropped, and every request fails before an answer arrives, as one to
// a server that cannot be reached. Each request notes what the file it streams into held then.
declare( strict_types=1 );

/**
 * A request that failed, as WordPress reports one.
 */
final class WP_Error {

	/**
	 * The code of the failure.
	 */
	public function get_error_code(): string {
		return 'http_request_failed';
	}

	/**
	 * What the transport said.
	 */
	public function get_error_message(): string {
		return 'cURL error 6: Could not resolve host: repo.example.com';
	}
}

/**
 * Takes a filter.
 *
 * @param mixed ...$arguments Hook, callback, priority, arguments.
 */
function add_filter( mixed ...$arguments ): bool {
	return true;
}

/**
 * Takes an action.
 *
 * @param mixed ...$arguments Hook, callback, priority, arguments.
 */
function add_action( mixed ...$arguments ): bool {
	return true;
}

/**
 * Drops a filter.
 *
 * @param mixed ...$arguments Hook, callback, priority.
 */
function remove_filter( mixed ...$arguments ): bool {
	return true;
}

/**
 * Drops an action.
 *
 * @param mixed ...$arguments Hook, callback, priority.
 */
function remove_action( mixed ...$arguments ): bool {
	return true;
}

/**
 * Fails, and notes what the file of a streamed answer held when it was asked.
 *
 * @param string               $url       URL.
 * @param array<string, mixed> $arguments Arguments of the request.
 */
function wp_remote_request( string $url, array $arguments ): WP_Error {
	$file                                = $arguments['filename'] ?? null;
	$GLOBALS['bfr_http_requests_file'][] = is_string( $file ) ? (string) file_get_contents( $file ) : null;
	return new WP_Error();
}

/**
 * Whether a request failed.
 *
 * @param mixed $thing What a request returned.
 */
function is_wp_error( mixed $thing ): bool {
	return $thing instanceof WP_Error;
}
