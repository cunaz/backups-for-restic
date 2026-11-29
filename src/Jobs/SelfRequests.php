<?php
/**
 * The requests that the plugin sends to the site itself.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * The request that the plugin sends to the site's own wp-cron.php to run the next tick at once
 * (Cron::chain()), built as WordPress builds its own spawn (spawn_cron()): through the
 * cron_request filter, so that what makes WordPress's spawn arrive on a site makes this one
 * arrive too, such as the credentials of HTTP authentication that a filter adds, an address of
 * the server that the host lets the site reach, or a longer timeout.
 */
final class SelfRequests {

	/** Longest timeout of the request, in seconds, that the plugin takes from the filter. */
	public const float TIMEOUT = 5.0;

	/**
	 * The request to send, from what the cron_request filter returned for the plugin's request,
	 * as WordPress gives it its own: an address of this site's wp-cron.php that still carries the
	 * request's key, and arguments. The plugin takes an address with http or https, the host of
	 * the site's address or a loopback address (localhost, 127.0.0.0/8, ::1) with any port, the
	 * path of the site's wp-cron.php and the key as doing_wp_cron, beside any other parameter;
	 * and of the arguments the headers, the cookies, sslverify, user-agent, httpversion and a
	 * timeout of at most TIMEOUT seconds. It never waits for the answer, whatever the filter
	 * says, and takes no other argument. Where the filter points the request anywhere else or
	 * changes its key, nothing is sent: such a request would not run this site's next tick.
	 *
	 * @param mixed  $filtered What the cron_request filter returned.
	 * @param string $key The request's key, the lock that WordPress keeps for the run it starts.
	 * @param string $cron The address of the site's wp-cron.php (site_url( 'wp-cron.php' )).
	 * @return array{url:string,args:array{timeout:float,headers?:array<mixed>|string,cookies?:array<mixed>,sslverify?:bool,user-agent?:string,httpversion?:string,blocking:false}}|null The address and the arguments, or null if nothing is to be sent.
	 */
	public static function accepted( mixed $filtered, string $key, string $cron ): ?array {
		$url  = is_array( $filtered ) ? ( $filtered['url'] ?? null ) : null;
		$args = is_array( $filtered ) ? ( $filtered['args'] ?? [] ) : null;
		if ( ! is_string( $url ) || ! is_array( $args ) ) {
			return null;
		}
		$parts = parse_url( $url );
		$site  = parse_url( $cron );
		if ( ! is_array( $parts ) || ! is_array( $site ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] ?? '' );
		if ( '' === $host || ( strtolower( $site['host'] ?? '' ) !== $host && ! self::loopback( $host ) ) ) {
			return null;
		}
		parse_str( $parts['query'] ?? '', $query );
		if ( ( $parts['path'] ?? '' ) !== ( $site['path'] ?? '' ) || ( $query['doing_wp_cron'] ?? null ) !== $key ) {
			return null;
		}
		$timeout = $args['timeout'] ?? null;
		$taken   = [ 'timeout' => is_int( $timeout ) || is_float( $timeout ) ? max( 0.01, min( self::TIMEOUT, (float) $timeout ) ) : 0.01 ];
		if ( isset( $args['headers'] ) && ( is_array( $args['headers'] ) || is_string( $args['headers'] ) ) ) {
			$taken['headers'] = $args['headers'];
		}
		if ( isset( $args['cookies'] ) && is_array( $args['cookies'] ) ) {
			$taken['cookies'] = $args['cookies'];
		}
		if ( isset( $args['sslverify'] ) && is_bool( $args['sslverify'] ) ) {
			$taken['sslverify'] = $args['sslverify'];
		}
		if ( isset( $args['user-agent'] ) && is_string( $args['user-agent'] ) ) {
			$taken['user-agent'] = $args['user-agent'];
		}
		if ( isset( $args['httpversion'] ) && is_string( $args['httpversion'] ) ) {
			$taken['httpversion'] = $args['httpversion'];
		}
		$taken['blocking'] = false;
		return [
			'url'  => $url,
			'args' => $taken,
		];
	}

	/**
	 * Whether a host names this server's loopback interface.
	 *
	 * @param string $host Host of an address, in lower case; an IPv6 address in brackets.
	 * @return bool Whether it does.
	 */
	private static function loopback( string $host ): bool {
		if ( 'localhost' === $host || '[::1]' === $host ) {
			return true;
		}
		return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && str_starts_with( $host, '127.' );
	}
}
