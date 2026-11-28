<?php
/**
 * Must-use plugin for the test site only (bin/test-site.sh install links it). It makes the
 * site behave like hosts that the tests have to cover, while a test asks for it with a flag
 * file. Development tooling.
 *
 * While wp-content/bfr-no-loopback exists, the site cannot request its own address, as on
 * hosts whose firewall blocks such requests. The tests use it for the probe of the private
 * directory from the browser.
 *
 * While wp-content/bfr-hostile-filters exists, certificate verification is switched off for
 * every HTTP request of the site, in the three ways that snippets found on the web do it. The
 * tests use it to show that the plugin's repository requests verify certificates all the same.
 *
 * While wp-content/bfr-loopback-log exists, every request that the site sends to its own
 * wp-cron.php without waiting for the answer (the plugin's chain, WordPress's spawn) is written
 * to wp-content/bfr-loopback.log, a line each with the time, whether the site was in maintenance
 * when it was sent, and the address. While
 * wp-content/bfr-drop-background-loopback exists, such requests are dropped as well, as on hosts
 * that answer the site's own requests only where they wait for the answer; requests that wait,
 * as the plugin's probe does, still go through.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( is_file( WP_CONTENT_DIR . '/bfr-no-loopback' ) ) {
	add_filter(
		'pre_http_request',
		static function ( $response, $arguments, $url ) {
			return is_string( $url ) && str_starts_with( $url, home_url() ) ? new WP_Error( 'http_request_failed', 'Requests to the site itself are blocked by a test.' ) : $response;
		},
		10,
		3
	);
}

if ( is_file( WP_CONTENT_DIR . '/bfr-loopback-log' ) || is_file( WP_CONTENT_DIR . '/bfr-drop-background-loopback' ) ) {
	add_filter(
		'pre_http_request',
		static function ( $response, $arguments, $url ) {
			if ( ! is_string( $url ) || ! str_starts_with( $url, site_url( 'wp-cron.php' ) ) || false !== ( $arguments['blocking'] ?? true ) ) {
				return $response;
			}
			$drop = is_file( WP_CONTENT_DIR . '/bfr-drop-background-loopback' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
			file_put_contents( WP_CONTENT_DIR . '/bfr-loopback.log', sprintf( "%.6F %s %s %s\n", microtime( true ), $drop ? 'dropped' : 'sent', is_file( ABSPATH . '.maintenance' ) ? 'maintenance' : 'up', $url ), FILE_APPEND | LOCK_EX );
			return $drop ? new WP_Error( 'http_request_failed', 'Requests of the site to itself that do not wait are dropped by a test.' ) : $response;
		},
		10,
		3
	);
}

if ( ! is_file( WP_CONTENT_DIR . '/bfr-hostile-filters' ) ) {
	return;
}

add_filter( 'https_ssl_verify', '__return_false', PHP_INT_MAX );
add_filter( 'https_local_ssl_verify', '__return_false', PHP_INT_MAX );
add_filter(
	'http_request_args',
	static function ( array $arguments ): array {
		$arguments['sslverify'] = false;
		return $arguments;
	},
	PHP_INT_MAX
);
add_action(
	'http_api_curl',
	static function ( $handle ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- What the snippets do.
		curl_setopt( $handle, CURLOPT_SSL_VERIFYPEER, false );
		curl_setopt( $handle, CURLOPT_SSL_VERIFYHOST, 0 );
		// phpcs:enable
	},
	PHP_INT_MAX
);
