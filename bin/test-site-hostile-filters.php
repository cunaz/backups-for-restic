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
 * wp-cron.php without waiting for the answer (the plugin's chain and its review's probe,
 * WordPress's spawn) is written to wp-content/bfr-loopback.log, a line each with the time,
 * whether it was sent or dropped, whether the site was in maintenance then, whether WordPress's
 * spawn sent it, and the address; so is every request to wp-cron.php that arrives with a key, as
 * it arrives and as it ends, with whether that key is the one of the plugin's last request, of a
 * review's probe, or another. Requests are dropped on their way, as hosts drop them, without a
 * word to the site that sent them:
 * - every one while wp-content/bfr-drop-background-loopback exists, as on hosts that answer the
 *   site's own requests only where they wait for the answer; requests that wait, as the plugin's
 *   probe does, still go through;
 * - every one that did not take the route that the cron_request filter gives WordPress's spawn
 *   while wp-content/bfr-spawn-route-only exists: a filter of this file marks that route, as the
 *   credentials of HTTP authentication would, or an address that the host lets the site reach;
 * - every one that WordPress's spawn did not send while wp-content/bfr-drop-plugin-loopback
 *   exists, as on a host that lets the spawn through and not the plugin's requests.
 *
 * While wp-content/bfr-arrival-read-once exists, the plugin's record of the arrival of its last
 * request to the site itself reads as gone after its first reading in a request, as a transient
 * that an object cache evicted would.
 *
 * While wp-content/bfr-slow-notifier exists, the plugin's notifier takes seven seconds to read
 * its option in a WP-Cron request that the maintenance of a database exchange did not admit, while
 * the site is in that maintenance, as a notifier with slow mail would: once, in the request that
 * removes the flag.
 *
 * While wp-content/bfr-die-after-sending exists, a WP-CLI process that sends the plugin's request
 * to the site's own wp-cron.php while the site is in maintenance is killed right after the
 * sending, as a host's watchdog or a recycled worker ends a tick that the transport still holds
 * there: once, in the process that removes the flag. A sending that WordPress answers with an
 * error is left alone, and so is one that cURL carried without issuing the request's bytes, which
 * WordPress does not answer with an error where it does not wait.
 *
 * While wp-content/bfr-disable-wp-cron exists, the site runs WP-Cron as one with DISABLE_WP_CRON
 * in its wp-config.php does: WordPress never spawns, and only requests to wp-cron.php run events.
 *
 * While wp-content/bfr-hold-after-quiet-listing exists, a WP-CLI process that starts while the site
 * is in maintenance runs on a connection of its own, which holds it right after its first listing
 * of the other sessions of the site's account that finds none, the look with which the wait of an
 * exchange's attempt begins its quiet interval: once in the process, until the flag is gone, and at
 * most 120 seconds, after which the process goes on. The hold and its end are written to
 * wp-content/bfr-hold.log, each with the time and the process's ID. A test holds the process there
 * so that it can stop it within the quiet interval without a race.
 *
 * While wp-content/bfr-drop-witness-session exists, a request that WordPress boots while the site
 * is in maintenance runs on a connection of its own, which the server drops right before the
 * plugin's first statement that takes a restore's named lock: in a request that the maintenance
 * of a database exchange admitted, that is the first statement of the read that tells whether
 * the exchange ran, so that the read fails as a lost connection does (MySQL's 2006). Once, in
 * the request that removes the flag; the drop is written to wp-content/bfr-witness.log, with the
 * time and the process's ID.
 *
 * While wp-content/bfr-hold-before-witness-read exists, a WP-CLI process that starts while the site
 * is up runs on a connection of its own, which holds it right before the plugin's first statement
 * that takes a restore's named lock: in a tick of a job that waits at its database exchange with the
 * site up, that is the first statement of the read that tells whether the exchange ran, which comes
 * right before the tick takes the site into maintenance. Once in the process, until the flag is gone,
 * and at most 120 seconds, after which the process goes on. The hold and its end are written to
 * wp-content/bfr-witness-hold.log, each with the time and the process's ID. A test holds the tick
 * there so that a request of the chain can run and end in the moment of the entry, after the tick
 * loaded WordPress's options.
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

if ( is_file( WP_CONTENT_DIR . '/bfr-spawn-route-only' ) ) {
	add_filter(
		'cron_request',
		static function ( $request ) {
			if ( is_array( $request ) && is_string( $request['url'] ?? null ) ) {
				$request['url'] = add_query_arg( 'bfr_route', '1', $request['url'] );
			}
			return $request;
		}
	);
}

if ( is_file( WP_CONTENT_DIR . '/bfr-disable-wp-cron' ) && ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

if ( is_file( WP_CONTENT_DIR . '/bfr-loopback-log' ) && defined( 'DOING_CRON' ) && isset( $_GET['doing_wp_cron'] ) && is_string( $_GET['doing_wp_cron'] ) && '' !== $_GET['doing_wp_cron'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Development tooling of the test site.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Development tooling of the test site.
	$bfr_key   = $_GET['doing_wp_cron'];
	$bfr_probe = get_transient( 'backups_for_restic_probe' );
	$bfr_who   = get_transient( 'backups_for_restic_chain' ) === $bfr_key ? 'plugin' : ( is_string( $bfr_probe ) && str_ends_with( $bfr_probe, ' ' . $bfr_key ) ? 'probe' : 'other' );
	$bfr_line  = static function ( string $what ) use ( $bfr_who ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.Security.ValidatedSanitizedInput -- Development tooling of the test site.
		file_put_contents( WP_CONTENT_DIR . '/bfr-loopback.log', sprintf( "%.6F %s %s %s %s\n", microtime( true ), $what, is_file( ABSPATH . '.maintenance' ) ? 'maintenance' : 'up', $bfr_who, $_SERVER['REQUEST_URI'] ?? '' ), FILE_APPEND | LOCK_EX );
	};
	$bfr_line( 'arrived' );
	// Its end, also where wp-cron.php returns at WordPress's lock or a tick waits for the runner.
	register_shutdown_function( $bfr_line, 'ended' );
}

if ( array_filter( [ 'bfr-loopback-log', 'bfr-drop-background-loopback', 'bfr-spawn-route-only', 'bfr-drop-plugin-loopback' ], static fn ( string $flag ): bool => is_file( WP_CONTENT_DIR . '/' . $flag ) ) ) {
	add_filter(
		'pre_http_request',
		static function ( $response, $arguments, $url ) {
			if ( ! is_string( $url ) || ! str_starts_with( $url, site_url( 'wp-cron.php' ) ) || false !== ( $arguments['blocking'] ?? true ) ) {
				return $response;
			}
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Development tooling of the test site.
			$spawn = in_array( 'spawn_cron', array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' ), true );
			$drop  = is_file( WP_CONTENT_DIR . '/bfr-drop-background-loopback' ) || ( is_file( WP_CONTENT_DIR . '/bfr-spawn-route-only' ) && ! str_contains( $url, 'bfr_route=1' ) ) || ( is_file( WP_CONTENT_DIR . '/bfr-drop-plugin-loopback' ) && ! $spawn );
			if ( is_file( WP_CONTENT_DIR . '/bfr-loopback-log' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
				file_put_contents( WP_CONTENT_DIR . '/bfr-loopback.log', sprintf( "%.6F %s %s %s %s\n", microtime( true ), $drop ? 'dropped' : 'sent', is_file( ABSPATH . '.maintenance' ) ? 'maintenance' : 'up', $spawn ? 'spawn' : 'plugin', $url ), FILE_APPEND | LOCK_EX );
			}
			// WordPress's answer to a request that does not wait: the site that sent it learns nothing.
			return $drop ? [
				'headers'       => [],
				'body'          => '',
				'response'      => [
					'code'    => false,
					'message' => false,
				],
				'cookies'       => [],
				'http_response' => null,
			] : $response;
		},
		10,
		3
	);
}

if ( is_file( WP_CONTENT_DIR . '/bfr-arrival-read-once' ) ) {
	add_filter(
		'transient_backups_for_restic_chained',
		static function ( $value ) {
			static $reads = 0;
			return 1 === ++$reads ? $value : false;
		}
	);
}

if ( is_file( WP_CONTENT_DIR . '/bfr-slow-notifier' ) ) {
	$bfr_slow_notifier = static function ( $value ) {
		// Only the request that removed the flag is slow: another that found it in the same moment
		// fails to remove it, and goes on.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Development tooling of the test site; the loser of the race gets no warning.
		if ( is_file( WP_CONTENT_DIR . '/bfr-slow-notifier' ) && wp_doing_cron() && is_file( ABSPATH . '.maintenance' ) && class_exists( BackupsForRestic\WordPress\FileMaintenanceGate::class ) && null === BackupsForRestic\WordPress\FileMaintenanceGate::admitted_for() && @unlink( WP_CONTENT_DIR . '/bfr-slow-notifier' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
			file_put_contents( WP_CONTENT_DIR . '/bfr-slow-notifier.log', sprintf( "%.6F slow\n", microtime( true ) ), FILE_APPEND | LOCK_EX );
			sleep( 7 );
		}
		return $value;
	};
	add_filter( 'option_backups_for_restic_notifications', $bfr_slow_notifier );
	add_filter( 'default_option_backups_for_restic_notifications', $bfr_slow_notifier );
}

if ( is_file( WP_CONTENT_DIR . '/bfr-die-after-sending' ) && 'cli' === PHP_SAPI ) {
	// The cURL handle of the last request to the site's own wp-cron.php, where cURL carried it.
	$bfr_curl = new ArrayObject();
	add_action(
		'http_api_curl',
		static function ( $handle, $arguments, $url ) use ( $bfr_curl ): void {
			$bfr_curl['handle'] = is_string( $url ) && str_starts_with( $url, site_url( 'wp-cron.php' ) ) ? $handle : null;
		},
		10,
		3
	);
	add_action(
		'http_api_debug',
		static function ( $response, $context, $transport, $arguments, $url ) use ( $bfr_curl ): void {
			$handle             = $bfr_curl['handle'] ?? null;
			$bfr_curl['handle'] = null;
			$query              = is_string( $url ) ? (string) wp_parse_url( $url, PHP_URL_QUERY ) : '';
			parse_str( $query, $parameters );
			// A sending that failed is left to the plugin: WordPress calls this hook for an error too.
			// Its cURL transport answers a request that does not wait without looking whether it went
			// (WpOrg\Requests\Transport\Curl::process_response()), so there the handle tells by the
			// bytes of the request that cURL issued, none where the connection failed; the transport
			// of streams connects and writes before it answers, or answers with an error.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Development tooling of the test site.
			$went = ! is_wp_error( $response ) && ( ! $handle instanceof CurlHandle || curl_getinfo( $handle, CURLINFO_REQUEST_SIZE ) > 0 );
			// Only the process that removed the flag dies: another that found it in the same moment
			// fails to remove it, and goes on.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Development tooling of the test site; the loser of the race gets no warning.
			if ( $went && is_string( $url ) && str_starts_with( $url, site_url( 'wp-cron.php' ) ) && false === ( $arguments['blocking'] ?? true ) && is_file( ABSPATH . '.maintenance' ) && ( $parameters['doing_wp_cron'] ?? null ) === get_transient( 'backups_for_restic_chain' ) && is_file( WP_CONTENT_DIR . '/bfr-die-after-sending' ) && @unlink( WP_CONTENT_DIR . '/bfr-die-after-sending' ) ) {
				posix_kill( getmypid(), SIGKILL );
			}
		},
		10,
		5
	);
}

if ( is_file( WP_CONTENT_DIR . '/bfr-hold-after-quiet-listing' ) && 'cli' === PHP_SAPI && is_file( ABSPATH . '.maintenance' ) && isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb']->dbh instanceof mysqli ) {
	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__mysqli -- Development tooling of the test site: WordPress's own connection, of a class that holds.
	/**
	 * The process's connection to the site's database, which holds it after its first listing of
	 * the site account's other sessions that finds none.
	 */
	final class Bfr_Quiet_Listing_Hold extends mysqli {
		// phpcs:enable

		/**
		 * Whether this process was held.
		 *
		 * @var bool
		 */
		private bool $held = false;

		/**
		 * Runs a statement; after the first listing of the other sessions that finds none, it holds
		 * the process while the flag exists, for at most 120 seconds.
		 *
		 * @param string $query       Statement.
		 * @param int    $result_mode Result mode.
		 * @return mysqli_result|bool The statement's result.
		 */
		public function query( string $query, int $result_mode = MYSQLI_STORE_RESULT ): mysqli_result|bool {
			$result = parent::query( $query, $result_mode );
			if ( ! $this->held && $result instanceof mysqli_result && 0 === $result->num_rows && str_starts_with( $query, 'SELECT ID FROM performance_schema.processlist WHERE USER=' ) ) {
				$this->held = true;
				$flag       = WP_CONTENT_DIR . '/bfr-hold-after-quiet-listing';
				$log        = WP_CONTENT_DIR . '/bfr-hold.log';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
				file_put_contents( $log, sprintf( "%.6F held %d\n", microtime( true ), getmypid() ), FILE_APPEND | LOCK_EX );
				$until = microtime( true ) + 120;
				do {
					usleep( 20000 );
					clearstatcache( true, $flag );
				} while ( is_file( $flag ) && microtime( true ) < $until );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
				file_put_contents( $log, sprintf( "%.6F released %d\n", microtime( true ), getmypid() ), FILE_APPEND | LOCK_EX );
			}
			return $result;
		}
	}

	$bfr_wpdb                                        = $GLOBALS['wpdb'];
	$bfr_previous                                    = $bfr_wpdb->dbh;
	$bfr_parsed                                      = $bfr_wpdb->parse_db_host( DB_HOST );
	[ $bfr_host, $bfr_port, $bfr_socket, $bfr_ipv6 ] = false === $bfr_parsed ? [ DB_HOST, null, null, false ] : $bfr_parsed;
	$bfr_handle                                      = new Bfr_Quiet_Listing_Hold();
	if ( $bfr_handle->real_connect( $bfr_ipv6 ? '[' . $bfr_host . ']' : $bfr_host, DB_USER, DB_PASSWORD, DB_NAME, null === $bfr_port ? null : (int) $bfr_port, $bfr_socket, defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0 ) ) {
		$bfr_wpdb->dbh = $bfr_handle;
		$bfr_wpdb->set_charset( $bfr_handle );
		$bfr_wpdb->set_sql_mode();
		// WordPress's first connection of the process would count as another session of the site's
		// account, which the wait of the exchange waits for.
		$bfr_previous->close();
	}
}

if ( is_file( WP_CONTENT_DIR . '/bfr-drop-witness-session' ) && is_file( ABSPATH . '.maintenance' ) && isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb']->dbh instanceof mysqli ) {
	$bfr_wpdb                                        = $GLOBALS['wpdb'];
	$bfr_previous                                    = $bfr_wpdb->dbh;
	$bfr_parsed                                      = $bfr_wpdb->parse_db_host( DB_HOST );
	[ $bfr_host, $bfr_port, $bfr_socket, $bfr_ipv6 ] = false === $bfr_parsed ? [ DB_HOST, null, null, false ] : $bfr_parsed;
	// The connection of a request that WordPress booted in maintenance, which the server drops right
	// before the plugin's first statement that takes a restore's named lock.
	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__mysqli -- Development tooling of the test site: WordPress's own connection, of a class that the server drops once.
	$bfr_handle         = new class() extends mysqli {
		// phpcs:enable

		/**
		 * Where to connect for the session that ends this one: host, port and socket.
		 *
		 * @var array{0:string,1:int|null,2:string|null}
		 */
		public array $server = [ '', null, null ];

		/**
		 * Runs a statement; the first of the plugin's that takes a restore's named lock, in a request
		 * that the maintenance admitted, while the flag exists, finds this session ended by the
		 * server, as another session of the site's account ends it.
		 *
		 * @param string $query       Statement.
		 * @param int    $result_mode Result mode.
		 * @return mysqli_result|bool The statement's result.
		 */
		public function query( string $query, int $result_mode = MYSQLI_STORE_RESULT ): mysqli_result|bool {
			// The lock's name is a literal in hex (BackupsForRestic\Database\Restore\Session::literal()).
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- Development tooling of the test site; the loser of the race gets no warning.
			if ( str_starts_with( $query, 'SELECT GET_LOCK(0x' . bin2hex( 'bfr-restore-' ) ) && class_exists( BackupsForRestic\WordPress\FileMaintenanceGate::class ) && null !== BackupsForRestic\WordPress\FileMaintenanceGate::admitted_for() && @unlink( WP_CONTENT_DIR . '/bfr-drop-witness-session' ) ) {
				$session = (int) $this->thread_id;
				// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Development tooling of the test site.
				$other = new mysqli( $this->server[0], DB_USER, DB_PASSWORD, DB_NAME, $this->server[1], $this->server[2] );
				$other->query( 'KILL CONNECTION ' . $session );
				// The statement goes only once the server let the session go.
				$until = microtime( true ) + 5;
				do {
					$left = $other->query( 'SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE ID=' . $session );
					$gone = $left instanceof mysqli_result && '0' === (string) ( $left->fetch_assoc()['n'] ?? '' );
					usleep( 10000 );
				} while ( ! $gone && microtime( true ) < $until );
				$other->close();
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
				file_put_contents( WP_CONTENT_DIR . '/bfr-witness.log', sprintf( "%.6F dropped %d\n", microtime( true ), getmypid() ), FILE_APPEND | LOCK_EX );
			}
			return parent::query( $query, $result_mode );
		}
	};
	$bfr_handle->server = [ $bfr_ipv6 ? '[' . $bfr_host . ']' : $bfr_host, null === $bfr_port ? null : (int) $bfr_port, $bfr_socket ];
	if ( $bfr_handle->real_connect( $bfr_handle->server[0], DB_USER, DB_PASSWORD, DB_NAME, $bfr_handle->server[1], $bfr_handle->server[2], defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0 ) ) {
		$bfr_wpdb->dbh = $bfr_handle;
		$bfr_wpdb->set_charset( $bfr_handle );
		$bfr_wpdb->set_sql_mode();
		$bfr_previous->close();
	}
}

if ( is_file( WP_CONTENT_DIR . '/bfr-hold-before-witness-read' ) && 'cli' === PHP_SAPI && ! is_file( ABSPATH . '.maintenance' ) && isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb']->dbh instanceof mysqli ) {
	$bfr_wpdb                                        = $GLOBALS['wpdb'];
	$bfr_previous                                    = $bfr_wpdb->dbh;
	$bfr_parsed                                      = $bfr_wpdb->parse_db_host( DB_HOST );
	[ $bfr_host, $bfr_port, $bfr_socket, $bfr_ipv6 ] = false === $bfr_parsed ? [ DB_HOST, null, null, false ] : $bfr_parsed;
	// The connection of a WP-CLI process that started with the site up, which holds it right before
	// the plugin's first statement that takes a restore's named lock.
	// phpcs:disable WordPress.DB.RestrictedClasses.mysql__mysqli -- Development tooling of the test site: WordPress's own connection, of a class that holds once.
	$bfr_handle = new class() extends mysqli {
		// phpcs:enable

		/**
		 * Whether this process was held.
		 *
		 * @var bool
		 */
		private bool $held = false;

		/**
		 * Runs a statement; before the first of the plugin's that takes a restore's named lock, it
		 * holds the process while the flag exists, for at most 120 seconds.
		 *
		 * @param string $query       Statement.
		 * @param int    $result_mode Result mode.
		 * @return mysqli_result|bool The statement's result.
		 */
		public function query( string $query, int $result_mode = MYSQLI_STORE_RESULT ): mysqli_result|bool {
			// The lock's name is a literal in hex (BackupsForRestic\Database\Restore\Session::literal()).
			if ( ! $this->held && str_starts_with( $query, 'SELECT GET_LOCK(0x' . bin2hex( 'bfr-restore-' ) ) ) {
				$this->held = true;
				$flag       = WP_CONTENT_DIR . '/bfr-hold-before-witness-read';
				$log        = WP_CONTENT_DIR . '/bfr-witness-hold.log';
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
				file_put_contents( $log, sprintf( "%.6F held %d\n", microtime( true ), getmypid() ), FILE_APPEND | LOCK_EX );
				$until = microtime( true ) + 120;
				do {
					usleep( 20000 );
					clearstatcache( true, $flag );
				} while ( is_file( $flag ) && microtime( true ) < $until );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Development tooling of the test site.
				file_put_contents( $log, sprintf( "%.6F released %d\n", microtime( true ), getmypid() ), FILE_APPEND | LOCK_EX );
			}
			return parent::query( $query, $result_mode );
		}
	};
	if ( $bfr_handle->real_connect( $bfr_ipv6 ? '[' . $bfr_host . ']' : $bfr_host, DB_USER, DB_PASSWORD, DB_NAME, null === $bfr_port ? null : (int) $bfr_port, $bfr_socket, defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0 ) ) {
		$bfr_wpdb->dbh = $bfr_handle;
		$bfr_wpdb->set_charset( $bfr_handle );
		$bfr_wpdb->set_sql_mode();
		// WordPress's first connection of the process would count as another session of the site's
		// account, which the wait of the exchange waits for.
		$bfr_previous->close();
	}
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
