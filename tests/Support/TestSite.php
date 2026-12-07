<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use PHPUnit\Framework\Assert;
use BackupsForRestic\Storage\PrivateDirectory;

/**
 * The disposable WordPress of bin/test-site.sh, as the integration tests reach it: over HTTP
 * like a browser and a cron service do, on disk for what only the files show, and with PHP
 * inside WordPress for what an administrator does outside the plugin's own interface
 * (deactivating it, creating users).
 */
final class TestSite {

	/** The administrator's WordPress password, as bin/test-site.sh install sets it. */
	public const string ADMIN_PASSWORD = 'admin-password-test-only';

	public const string PLUGIN = 'backups-for-restic/backups-for-restic.php';

	/** Password of the repository that the setup test created; the later tests need it for restic. */
	public static string $repository_password = '';

	private static ?RestServer $server = null;

	/**
	 * The rest-server that holds the site's repository, started on first use and stopped when
	 * the tests end. One server for all test classes: the site is set up once.
	 */
	public static function server(): RestServer {
		if ( null === self::$server ) {
			$server       = new RestServer();
			self::$server = $server;
			register_shutdown_function( $server->stop( ... ) );
		}
		return self::$server;
	}

	/**
	 * restic on the site's repository.
	 */
	public static function restic(): ResticCli {
		return new ResticCli( self::server(), 'site', self::$repository_password );
	}

	/**
	 * What the wizard sends to test and save the site's repository server.
	 *
	 * @return array{server: string, url: string, username: string, password: string}
	 */
	public static function connection(): array {
		return [
			'server'   => 'rest-server',
			'url'      => self::server()->url( 'site' ),
			'username' => RestServer::USER,
			'password' => RestServer::PASSWORD,
		];
	}

	/** The local URL used by bin/test-site.sh. */
	public static function url(): string {
		$port = getenv( 'BFR_SITE_PORT' );
		if ( false === $port || '' === $port ) {
			$port = '8890';
		}
		if ( strlen( $port ) > 5 || ! ctype_digit( $port ) || (int) $port < 1 || (int) $port > 65535 ) {
			throw new \RuntimeException( 'BFR_SITE_PORT must be a valid loopback port.' );
		}
		return 'http://127.0.0.1:' . (int) $port;
	}

	/** Directory containing the selected WordPress installations, credentials and diagnostics. */
	public static function tools_dir(): string {
		$path = getenv( 'BFR_SITE_TOOLS_DIR' );
		return false === $path || '' === $path ? dirname( __DIR__, 2 ) . '/.tools' : $path;
	}

	/**
	 * The site's directory.
	 */
	public static function root(): string {
		return self::tools_dir() . '/site';
	}

	/**
	 * The plugin's private directory.
	 */
	public static function private_dir(): string {
		return self::root() . '/wp-content/' . PrivateDirectory::NAME;
	}

	/**
	 * The administrator's application password as "user:password", or '' before
	 * bin/test-site.sh install.
	 */
	public static function administrator(): string {
		$file        = self::tools_dir() . '/site-app-password';
		$credentials = is_file( $file ) ? file_get_contents( $file ) : false;
		return false === $credentials ? '' : trim( $credentials );
	}

	/**
	 * Whether the site is installed and answers.
	 */
	public static function available(): bool {
		if ( '' === self::administrator() || ! RestServer::available() ) {
			return false;
		}
		$handle = curl_init( self::url() . '/wp-login.php' );
		curl_setopt_array(
			$handle,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 5,
			]
		);
		curl_exec( $handle );
		return 200 === curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
	}

	/**
	 * Calls the plugin's REST API.
	 *
	 * @param array<string, mixed>|null $data        JSON body.
	 * @param string|null               $credentials "user:password" of an application password; the administrator's by default, '' for none.
	 * @return array{int, array<mixed>, string} Status, decoded body, raw body.
	 */
	public static function api( string $method, string $route, ?array $data = null, ?string $credentials = null ): array {
		$credentials ??= self::administrator();
		$handle        = curl_init( self::url() . '/?rest_route=/backups-for-restic/v1' . $route );
		$options       = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_TIMEOUT        => 120,
			CURLOPT_HTTPHEADER     => [ 'Content-Type: application/json' ],
		];
		if ( '' !== $credentials ) {
			$options[ CURLOPT_USERPWD ] = $credentials;
		}
		if ( null !== $data ) {
			$options[ CURLOPT_POSTFIELDS ] = (string) json_encode( $data );
		}
		curl_setopt_array( $handle, $options );
		$body = curl_exec( $handle );
		if ( ! is_string( $body ) ) {
			// No HTTP response at all: report why, so a failing assertion shows the cause.
			return [ 0, [], $method . ' ' . $route . ': ' . curl_error( $handle ) ];
		}
		$decoded = json_decode( $body, true );
		return [ (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ), is_array( $decoded ) ? $decoded : [], $body ];
	}

	/**
	 * Requests wp-cron.php like an external cron service does.
	 *
	 * @param int $timeout Seconds to wait for the answer; the request goes on without the client.
	 */
	public static function cron( int $timeout = 60 ): void {
		$handle = curl_init( self::url() . '/wp-cron.php?doing_wp_cron' );
		curl_setopt_array(
			$handle,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => $timeout,
			]
		);
		curl_exec( $handle );
	}

	/**
	 * A job as GET /jobs lists it. Unlike GET /jobs/{id}, the list never advances the job.
	 *
	 * @return array<mixed>|null Job, or null if the list does not have it.
	 */
	public static function job( string $id ): ?array {
		[ $status, $list, $raw ] = self::api( 'GET', '/jobs' );
		Assert::assertSame( 200, $status, $raw );
		foreach ( $list['jobs'] ?? [] as $job ) {
			if ( is_array( $job ) && $id === ( $job['id'] ?? null ) ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Starts a job and returns its ID.
	 *
	 * @param string $type backup, forget, prune or check.
	 */
	public static function start( string $type = 'backup' ): string {
		[ $status, $started, $raw ] = self::api( 'POST', '/jobs', [ 'type' => $type ] );
		Assert::assertSame( 201, $status, $raw );
		return (string) $started['job']['id'];
	}

	/**
	 * Drives a job with cron requests only and returns it once it ended.
	 *
	 * @return array<mixed> Job.
	 */
	public static function wait_for( string $id, int $timeout ): array {
		$deadline   = time() + $timeout;
		$unanswered = 0;
		do {
			self::cron();
			[ $status, $list ] = self::api( 'GET', '/jobs' );
			foreach ( $list['jobs'] ?? [] as $job ) {
				if ( is_array( $job ) && $id === $job['id'] && ! in_array( $job['state'], [ 'queued', 'running' ], true ) ) {
					return $job;
				}
			}
			// A server that is gone never finishes the job: say so now instead of at the deadline.
			$unanswered = 0 === $status ? $unanswered + 1 : 0;
			if ( $unanswered >= 30 ) {
				Assert::fail( 'The site stopped answering; see ' . self::tools_dir() . '/site-server.log.' );
			}
			sleep( 1 );
		} while ( time() < $deadline );
		Assert::fail( 'The job did not finish in time.' );
	}

	/**
	 * Waits, without driving anything, until a tick is in the middle of a backup: the job is
	 * running, a tick holds its lease, the engine has written its checkpoint and no snapshot
	 * is saved yet. The job document itself is only written when a tick starts and ends, so
	 * the step it names is the one the tick started with.
	 *
	 * @return array<mixed> The job document as the tick saved it when it took the lease.
	 */
	public static function wait_for_backup_tick( string $id, int $timeout ): array {
		$deadline = microtime( true ) + $timeout;
		do {
			$document = self::job_document( $id );
			$log      = self::job_log( $id );
			if ( in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) || str_contains( $log, 'Snapshot saved.' ) ) {
				Assert::fail( 'The backup was over before a tick was caught in it: ' . (string) json_encode( $document ) );
			}
			if ( 'running' === ( $document['state'] ?? null ) && '' !== ( $document['lease_owner'] ?? '' ) && is_file( self::private_dir() . '/jobs/' . $id . '/backup/state.json' ) ) {
				return $document;
			}
			usleep( 50_000 );
		} while ( microtime( true ) < $deadline );
		Assert::fail( 'No tick was caught in the backup; the job document says: ' . (string) json_encode( self::job_document( $id ) ) );
	}

	/**
	 * Waits, without driving anything, until a job has ended, and returns its document.
	 *
	 * @return array<mixed> Job document.
	 */
	public static function wait_for_end( string $id, int $timeout ): array {
		$deadline = microtime( true ) + $timeout;
		do {
			$document = self::job_document( $id );
			if ( in_array( $document['state'] ?? null, [ 'succeeded', 'failed', 'cancelled' ], true ) ) {
				return $document;
			}
			usleep( 200_000 );
		} while ( microtime( true ) < $deadline );
		Assert::fail( 'The job did not end by itself: ' . (string) json_encode( self::job_document( $id ) ) );
	}

	/**
	 * Drives cron until no job is queued or running. After a backup the heartbeat may start a
	 * forget job, which holds an exclusive lock; restic and new jobs wait for it.
	 */
	public static function idle( int $timeout ): void {
		$deadline = time() + $timeout;
		do {
			self::cron();
			[ $status, $list, $raw ] = self::api( 'GET', '/jobs' );
			Assert::assertSame( 200, $status, $raw );
			$active = array_filter( $list['jobs'] ?? [], static fn ( mixed $job ): bool => is_array( $job ) && in_array( $job['state'] ?? '', [ 'queued', 'running' ], true ) );
			if ( [] === $active ) {
				return;
			}
			sleep( 1 );
		} while ( time() < $deadline );
		Assert::fail( 'Jobs were still active.' );
	}

	/**
	 * The job document on disk, which also has what the REST API leaves out: the lease.
	 *
	 * @return array<mixed> Document; empty if there is none (yet).
	 */
	public static function job_document( string $id ): array {
		$file     = self::private_dir() . '/jobs/' . $id . '/job.json';
		$document = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		return is_array( $document ) ? $document : [];
	}

	/**
	 * The job's event log as it is on disk.
	 */
	public static function job_log( string $id ): string {
		$file = self::private_dir() . '/jobs/' . $id . '/events.log';
		return is_file( $file ) ? (string) file_get_contents( $file ) : '';
	}

	/**
	 * Writes a file of random bytes into the uploads fixture, so that the next backup has that
	 * much to chunk, encrypt and upload.
	 */
	public static function add_upload( string $name, int $megabytes ): void {
		$directory = self::root() . '/wp-content/uploads/fixture';
		if ( ! is_dir( $directory ) ) {
			mkdir( $directory, 0755, true );
		}
		$handle = fopen( $directory . '/' . $name, 'w' );
		Assert::assertNotFalse( $handle );
		for ( $part = 0; $part < $megabytes; $part += 8 ) {
			fwrite( $handle, random_bytes( 8 * 1048576 ) );
		}
		fclose( $handle );
	}

	/**
	 * Removes a file that add_upload() wrote, so that later backups do not carry it.
	 */
	public static function remove_upload( string $name ): void {
		$file = self::root() . '/wp-content/uploads/fixture/' . $name;
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}

	/**
	 * Stops the web server and waits until none of its processes is left, so that whatever a
	 * request was doing is over, finished or not.
	 */
	public static function kill_server(): void {
		exec( escapeshellarg( dirname( __DIR__, 2 ) . '/bin/test-site.sh' ) . ' stop 2>&1', $output, $status );
		Assert::assertSame( 0, $status, implode( "\n", $output ) );
		// Written so that the shell that runs pgrep does not match its own command line.
		$pattern = '[-]S 127[.]0[.]0[.]1:' . (string) parse_url( self::url(), PHP_URL_PORT ) . '([[:space:]]|$)';
		for ( $attempt = 0; $attempt < 100; $attempt++ ) {
			$left = [];
			exec( 'pgrep -f -- ' . escapeshellarg( $pattern ), $left );
			if ( [] === $left ) {
				return;
			}
			usleep( 100_000 );
		}
		Assert::fail( 'Processes of the web server outlived its stop: ' . implode( ' ', $left ) );
	}

	/**
	 * Switches certificate verification off for every HTTP request of the site, as snippets
	 * from the web do it (bin/test-site-hostile-filters.php), or stops doing so.
	 */
	public static function hostile_filters( bool $active ): void {
		$flag = self::root() . '/wp-content/bfr-hostile-filters';
		if ( $active ) {
			file_put_contents( $flag, '' );
		} elseif ( is_file( $flag ) ) {
			unlink( $flag );
		}
	}

	/**
	 * Blocks the site's requests to its own address, as the firewall of many shared hosts
	 * does (bin/test-site-hostile-filters.php), or stops doing so.
	 */
	public static function no_loopback( bool $active ): void {
		$flag = self::root() . '/wp-content/bfr-no-loopback';
		if ( $active ) {
			file_put_contents( $flag, '' );
		} elseif ( is_file( $flag ) ) {
			unlink( $flag );
		}
	}

	/**
	 * Records every request that the site sends to its own wp-cron.php without waiting for the
	 * answer (bin/test-site-hostile-filters.php), from an empty record on, or stops doing so.
	 */
	public static function record_background_loopback( bool $active ): void {
		$flag = self::root() . '/wp-content/bfr-loopback-log';
		if ( $active ) {
			@unlink( self::root() . '/wp-content/bfr-loopback.log' );
			file_put_contents( $flag, '' );
		} elseif ( is_file( $flag ) ) {
			unlink( $flag );
		}
	}

	/**
	 * Drops every request that the site sends to its own wp-cron.php without waiting for the
	 * answer, as hosts do that answer the site's own requests only where they wait, and records
	 * it; requests that wait go through. Or stops doing so.
	 */
	public static function drop_background_loopback( bool $active ): void {
		$flag = self::root() . '/wp-content/bfr-drop-background-loopback';
		if ( $active ) {
			file_put_contents( $flag, '' );
		} elseif ( is_file( $flag ) ) {
			unlink( $flag );
		}
	}

	/**
	 * Lets only the requests to the site's own wp-cron.php that take the route of WordPress's
	 * spawn arrive, which a cron_request filter of the test site marks, as the credentials of HTTP
	 * authentication would; the others are dropped on their way. Or stops doing so.
	 */
	public static function spawn_route_only( bool $active ): void {
		self::flag( 'bfr-spawn-route-only', $active );
	}

	/**
	 * Drops every request to the site's own wp-cron.php that does not wait and that WordPress's
	 * spawn did not send, as a host does that lets the spawn through and not the plugin's
	 * requests. Or stops doing so.
	 */
	public static function drop_plugin_loopback( bool $active ): void {
		self::flag( 'bfr-drop-plugin-loopback', $active );
	}

	/**
	 * Lets the plugin's record of the arrival of its last request to the site itself read as gone
	 * after its first reading in each request, as a transient that an object cache evicted. Or
	 * stops doing so.
	 */
	public static function arrival_read_once( bool $active ): void {
		self::flag( 'bfr-arrival-read-once', $active );
	}

	/**
	 * Lets the plugin's notifier take seven seconds, once, in a WP-Cron request that the maintenance
	 * of a database exchange did not admit while the site is in it, as a notifier with slow mail.
	 * Or stops doing so. Returns when that happened, if it did, from the record of the test site.
	 *
	 * @return list<float> Times at which the notifier was slow.
	 */
	public static function slow_notifier( bool $active ): array {
		$log = self::root() . '/wp-content/bfr-slow-notifier.log';
		if ( $active && is_file( $log ) ) {
			unlink( $log );
		}
		self::flag( 'bfr-slow-notifier', $active );
		$lines = @file( $log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		return array_map( static fn ( string $line ): float => (float) $line, false === $lines ? [] : $lines );
	}

	/**
	 * Lets the test site hold a WP-CLI process that starts while the site is in maintenance right
	 * after its first listing of the other sessions of the site's account that finds none, the look
	 * with which the wait of an exchange's attempt begins its quiet interval
	 * (bin/test-site-hostile-filters.php): once in the process, until this is switched off, and at
	 * most 120 seconds, after which the process goes on. Or stops doing so. Switching it on starts
	 * an empty record of the holds (quiet_listing_holds()).
	 */
	public static function hold_after_quiet_listing( bool $active ): void {
		$log = self::root() . '/wp-content/bfr-hold.log';
		if ( $active && is_file( $log ) ) {
			unlink( $log );
		}
		self::flag( 'bfr-hold-after-quiet-listing', $active );
	}

	/**
	 * What the test site recorded of the holds of hold_after_quiet_listing(): for each, when the
	 * process was held and when it went on, with its ID.
	 *
	 * @return list<array{0:float,1:string,2:int}> Time; held or released; the process's ID.
	 */
	public static function quiet_listing_holds(): array {
		return self::holds( 'bfr-hold.log' );
	}

	/**
	 * Lets the test site hold a WP-CLI process that starts while the site is up right before the
	 * plugin's first statement that takes a restore's named lock: in a tick of a job that waits at
	 * its database exchange with the site up, the first of the read that tells whether the exchange
	 * ran, which comes right before the tick enters maintenance (bin/test-site-hostile-filters.php).
	 * Once in the process, until this is switched off, and at most 120 seconds, after which the
	 * process goes on. Or stops doing so. Switching it on starts an empty record of the holds
	 * (witness_read_holds()).
	 */
	public static function hold_before_witness_read( bool $active ): void {
		$log = self::root() . '/wp-content/bfr-witness-hold.log';
		if ( $active && is_file( $log ) ) {
			unlink( $log );
		}
		self::flag( 'bfr-hold-before-witness-read', $active );
	}

	/**
	 * What the test site recorded of the holds of hold_before_witness_read(): for each, when the
	 * process was held and when it went on, with its ID.
	 *
	 * @return list<array{0:float,1:string,2:int}> Time; held or released; the process's ID.
	 */
	public static function witness_read_holds(): array {
		return self::holds( 'bfr-witness-hold.log' );
	}

	/**
	 * The holds that the test site recorded in a log of wp-content: for each, when the process was
	 * held and when it went on, with its ID.
	 *
	 * @return list<array{0:float,1:string,2:int}> Time; held or released; the process's ID.
	 */
	private static function holds( string $name ): array {
		$lines = @file( self::root() . '/wp-content/' . $name, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$seen  = [];
		foreach ( false === $lines ? [] : $lines as $line ) {
			[ $at, $what, $pid ] = array_pad( explode( ' ', $line, 3 ), 3, '' );
			$seen[]              = [ (float) $at, $what, (int) $pid ];
		}
		return $seen;
	}

	/**
	 * Lets the test site kill the next WP-CLI process that sends the plugin's request to its own
	 * wp-cron.php while the site is in maintenance, right after a sending that went out, once
	 * (bin/test-site-hostile-filters.php).
	 */
	public static function die_after_sending( bool $active ): void {
		self::flag( 'bfr-die-after-sending', $active );
	}

	/**
	 * Lets the test site drop the session of the next request that the maintenance of a database
	 * exchange admitted, right before the plugin's first statement that takes a restore's named
	 * lock, the first of the read that tells whether the exchange ran, once
	 * (bin/test-site-hostile-filters.php). Or stops doing so. Switching it on starts an empty
	 * record of the drops (witness_drops()).
	 */
	public static function drop_witness_session( bool $active ): void {
		$log = self::root() . '/wp-content/bfr-witness.log';
		if ( $active && is_file( $log ) ) {
			unlink( $log );
		}
		self::flag( 'bfr-drop-witness-session', $active );
	}

	/**
	 * Whether the flag of drop_witness_session() is still there, as before the request that it
	 * waits for came.
	 */
	public static function witness_session_awaited(): bool {
		clearstatcache( true );
		return is_file( self::root() . '/wp-content/bfr-drop-witness-session' );
	}

	/**
	 * How often the test site dropped a session for drop_witness_session() since it was switched on.
	 */
	public static function witness_drops(): int {
		$lines = @file( self::root() . '/wp-content/bfr-witness.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		return false === $lines ? 0 : count( $lines );
	}

	/** Creates or removes a flag file of the test site's must-use plugin. */
	private static function flag( string $name, bool $active ): void {
		$flag = self::root() . '/wp-content/' . $name;
		if ( $active ) {
			file_put_contents( $flag, '' );
		} elseif ( is_file( $flag ) ) {
			unlink( $flag );
		}
	}

	/**
	 * Lets the test site run WP-Cron as a site with DISABLE_WP_CRON in its wp-config.php does, where
	 * WordPress never spawns and only requests to wp-cron.php, as a cron service's, run events; or
	 * stops doing so (bin/test-site-hostile-filters.php).
	 */
	public static function disable_wp_cron( bool $active ): void {
		self::flag( 'bfr-disable-wp-cron', $active );
	}

	/**
	 * What the record of the site's requests to its own wp-cron.php holds since it began: each
	 * that the site sent without waiting, with whether it went or was dropped on its way, and
	 * whether WordPress's spawn or the plugin sent it; and each that arrived with a key, as it
	 * arrived and as it ended, with whether that key was the plugin's last one, a review's probe's
	 * or another. For each also whether the site was in maintenance then.
	 *
	 * @return list<array{0:float,1:string,2:string,3:string,4:string}> Time; sent, dropped, arrived or ended; maintenance or up; spawn, plugin, probe or other; the address.
	 */
	public static function background_loopback(): array {
		$lines = @file( self::root() . '/wp-content/bfr-loopback.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$seen  = [];
		foreach ( false === $lines ? [] : $lines as $line ) {
			[ $at, $what, $site, $who, $url ] = array_pad( explode( ' ', $line, 5 ), 5, '' );
			$seen[]                           = [ (float) $at, $what, $site, $who, $url ];
		}
		return $seen;
	}

	/**
	 * Requests a URL of the site as a visitor's browser does: without credentials.
	 *
	 * @return array{int, string} Status and body.
	 */
	public static function visit( string $url ): array {
		$handle = curl_init( $url );
		curl_setopt_array(
			$handle,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 30,
			]
		);
		$body = curl_exec( $handle );
		return [ (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ), is_string( $body ) ? $body : '' ];
	}

	/**
	 * Starts the web server again.
	 */
	public static function start_server(): void {
		exec( escapeshellarg( dirname( __DIR__, 2 ) . '/bin/test-site.sh' ) . ' start 2>&1', $output, $status );
		Assert::assertSame( 0, $status, implode( "\n", $output ) );
	}

	/**
	 * Runs PHP inside the site's WordPress on the command line, with the plugin loaded as in
	 * every request, and returns what it printed. The code gets its arguments as $arguments.
	 *
	 * @param string       $code      PHP statements.
	 * @param list<string> $arguments Arguments for the code.
	 */
	public static function php( string $code, array $arguments = [] ): string {
		$program = '$_SERVER["HTTP_HOST"] = "127.0.0.1"; require $argv[1] . "/wp-load.php"; $arguments = array_slice( $argv, 2 ); ' . $code;
		$command = 'php -d display_errors=stderr -d opcache.jit=disable -r ' . escapeshellarg( $program ) . ' ' . escapeshellarg( self::root() );
		foreach ( $arguments as $argument ) {
			$command .= ' ' . escapeshellarg( $argument );
		}
		exec( $command . ' 2>&1', $output, $status );
		Assert::assertSame( 0, $status, implode( "\n", $output ) );
		return implode( "\n", $output );
	}

	/**
	 * Creates a user with a role and returns an application password for them as
	 * "user:password". A user of that name from an earlier run is replaced.
	 */
	public static function user( string $login, string $role ): string {
		$printed = self::php(
			'
			require_once ABSPATH . "wp-admin/includes/user.php";
			$existing = get_user_by( "login", $arguments[0] );
			if ( $existing instanceof WP_User ) {
				wp_delete_user( $existing->ID );
			}
			$id = wp_insert_user( [ "user_login" => $arguments[0], "user_pass" => bin2hex( random_bytes( 16 ) ), "user_email" => $arguments[0] . "@example.com", "role" => $arguments[1] ] );
			if ( is_wp_error( $id ) ) {
				fwrite( STDERR, $id->get_error_message() );
				exit( 1 );
			}
			$created = WP_Application_Passwords::create_new_application_password( $id, [ "name" => "integration tests" ] );
			if ( is_wp_error( $created ) ) {
				fwrite( STDERR, $created->get_error_message() );
				exit( 1 );
			}
			echo "\n", $arguments[0], ":", $created[0];
			',
			[ $login, $role ]
		);
		return self::last_line( $printed );
	}

	/**
	 * The directory of the multisite network (bin/test-site.sh install-multisite).
	 */
	public static function network_root(): string {
		return self::tools_dir() . '/site-ms';
	}

	/**
	 * The WP-CLI that runs commands on the site. An individual fixture may supply its own;
	 * the installer normally shares the pinned PHAR between all sites in a checkout. A test
	 * that starts WP-CLI in a process of its own finds it here too, as wp() does.
	 */
	public static function wp_cli(): string {
		$fixture = self::tools_dir() . '/bin/wp';
		return is_file( $fixture ) && is_readable( $fixture ) ? $fixture : dirname( __DIR__, 2 ) . '/.tools/bin/wp';
	}

	/**
	 * Whether WP-CLI is installed (bin/install-test-tools.sh wp-cli).
	 */
	public static function has_wp_cli(): bool {
		$wp_cli = self::wp_cli();
		return is_file( $wp_cli ) && is_readable( $wp_cli );
	}

	/**
	 * Runs a WP-CLI command on a WordPress, as an administrator with shell access does.
	 *
	 * @param list<string> $arguments Command and arguments, such as [ 'backups-for-restic', 'status' ].
	 * @param string|null  $path      WordPress directory; the test site by default.
	 * @param string|null  $input     What a script pipes into the command, such as "y\n"; by default its input is the test's.
	 * @return array{int, string} Exit status and everything the command printed.
	 */
	public static function wp( array $arguments, ?string $path = null, ?string $input = null ): array {
		$command = 'php -d opcache.jit=disable -d memory_limit=512M ' . escapeshellarg( self::wp_cli() ) . ' --no-color --path=' . escapeshellarg( $path ?? self::root() );
		foreach ( $arguments as $argument ) {
			$command .= ' ' . escapeshellarg( $argument );
		}
		if ( null !== $input ) {
			$command = 'printf %s ' . escapeshellarg( $input ) . ' | ' . $command;
		}
		exec( $command . ' 2>&1', $output, $status );
		return [ $status, implode( "\n", $output ) ];
	}

	/**
	 * Lets the plugin's heartbeat run now instead of at its next five minutes: makes its cron
	 * event due and requests wp-cron.php. A cron run that is under way keeps the lock of
	 * WordPress for a moment and this request then does nothing, so callers repeat it until
	 * they see what the heartbeat was to do.
	 */
	public static function heartbeat(): void {
		self::php( 'wp_clear_scheduled_hook( "backups_for_restic_heartbeat" ); wp_schedule_event( time() - 1, "backups_for_restic_five_minutes", "backups_for_restic_heartbeat" );' );
		self::cron();
	}

	/**
	 * Reads one entry of the plugin's state option after writing the given fields into it. A
	 * field given as null is removed.
	 *
	 * @param string               $entry   Entry, such as schedule or append_only.
	 * @param array<string, mixed> $changes Fields to write.
	 * @return array<string, mixed> The entry afterwards.
	 */
	public static function state( string $entry, array $changes = [] ): array {
		$printed = self::php(
			'
			$state   = get_option( "backups_for_restic_state" );
			$state   = is_array( $state ) ? $state : [];
			$fields  = is_array( $state[ $arguments[0] ] ?? null ) ? $state[ $arguments[0] ] : [];
			$changes = json_decode( $arguments[1], true );
			foreach ( $changes as $name => $value ) {
				if ( null === $value ) {
					unset( $fields[ $name ] );
				} else {
					$fields[ $name ] = $value;
				}
			}
			if ( [] !== $changes ) {
				$state[ $arguments[0] ] = $fields;
				update_option( "backups_for_restic_state", $state, false );
			}
			echo "\n", json_encode( (object) $fields );
			',
			[ $entry, (string) json_encode( (object) $changes ) ]
		);
		$fields  = json_decode( self::last_line( $printed ), true );
		Assert::assertIsArray( $fields, $printed );
		return $fields;
	}

	/**
	 * The schedule slots that the heartbeat has handled, after writing the given ones.
	 *
	 * @param array<string, int|string|null> $changes Slots to write; null removes one.
	 * @return array<string, mixed> The slots afterwards.
	 */
	public static function schedule_state( array $changes = [] ): array {
		return self::state( 'schedule', $changes );
	}

	/**
	 * Writes the document of a file undo that has ended, with its sealed list of kept entries,
	 * as the worker leaves them. Its apply and restore need not exist: the list is read from
	 * the undo alone. No kept entries with a result that counts some is an undo whose list could
	 * not be sealed.
	 *
	 * @param string                    $id     Job ID.
	 * @param string                    $state  succeeded, failed or cancelled.
	 * @param array<string, int|string> $result Result of the undo.
	 * @param list<array{string, string}> $kept Kept entries as live path and reason.
	 * @param string|null               $error  Error code of a failed undo.
	 */
	public static function ended_undo( string $id, string $state, array $result, array $kept, ?string $error = null ): void {
		self::php(
			'
			$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" );
			$container->private_dir()->ensure();
			$jobs  = $container->jobs();
			$spec  = json_decode( $arguments[2], true );
			$undo  = new BackupsForRestic\Jobs\Job( $arguments[0], BackupsForRestic\Jobs\JobType::Undo, "cli", time() - 60 );
			$apply = "20261120T000000Z-0a0b01";
			$undo->data = [ "apply" => $apply, "restore" => "20261120T000000Z-0a0b02" ];
			if ( [] !== $spec["kept"] ) {
				$directory = $jobs->directory( $undo ) . "/kept";
				BackupsForRestic\Jobs\Apply\ApplyJournal::directory( $directory );
				$list   = new BackupsForRestic\Restore\KeptList( $directory );
				$digest = null;
				foreach ( $spec["kept"] as $count => [ $path, $reason ] ) {
					$digest = $list->append( $count, $digest, BackupsForRestic\Restore\ApplyManifest::row( BackupsForRestic\Support\Bytes::base64url_encode( $path ), $path, "keep", $reason ) );
				}
				$undo->data["kept_page_digest"] = $digest;
				$undo->data["kept_digest"]      = $list->seal( $apply, $undo->data["restore"], count( $spec["kept"] ), $digest );
			}
			$undo->state       = BackupsForRestic\Jobs\JobState::from( $arguments[1] );
			$undo->finished_at = time();
			$undo->result      = $spec["result"];
			if ( null !== $spec["error"] ) {
				$undo->error = new BackupsForRestic\Jobs\JobError( $spec["error"], "The undo stopped.", false );
			}
			$jobs->save( $undo );
			',
			[
				$id,
				$state,
				(string) json_encode(
					[
						'result' => $result,
						'kept'   => $kept,
						'error'  => $error,
					]
				),
			]
		);
	}

	/**
	 * Writes a finished file apply that attempted the given entries and recorded no journal
	 * for any of them, with the staged restore it came from: what an undo review reads. The
	 * test site cannot apply files itself, because it lies in the plugin's own directory.
	 *
	 * @param string                               $id   Job ID of the apply; the restore's ends in 1 instead.
	 * @param list<array{string, string, string}>   $rows Snapshot path, live destination and action of each entry.
	 * @param int                                  $age  Seconds since the apply ended; from 86400 on its undo window has ended.
	 */
	public static function undoable_apply( string $id, array $rows, int $age = 0 ): void {
		self::php(
			'
			$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" );
			$container->private_dir()->ensure();
			$jobs    = $container->jobs();
			$restore = new BackupsForRestic\Jobs\Job( substr( $arguments[0], 0, -1 ) . "1", BackupsForRestic\Jobs\JobType::Restore, "cli", time() - 120 );
			$restore->state       = BackupsForRestic\Jobs\JobState::Succeeded;
			$restore->finished_at = time() - 60 - (int) $arguments[2];
			$jobs->save( $restore );
			$files = $container->private_dir()->subdirectory( "restores" ) . "/" . $restore->id . "/files";
			if ( ! is_dir( $files ) ) {
				mkdir( $files, 0700, true );
			}
			$manifest = [];
			foreach ( json_decode( $arguments[1], true ) as [ $source, $destination, $action ] ) {
				$row         = BackupsForRestic\Restore\ApplyManifest::row( BackupsForRestic\Support\Bytes::base64url_encode( $source ), $destination, $action, "missing" );
				$row["mode"] = 0644;
				$manifest[]  = $row;
			}
			$json  = json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
			$apply = new BackupsForRestic\Jobs\Job( $arguments[0], BackupsForRestic\Jobs\JobType::Apply, "cli", time() - 60 );
			$apply->data        = [ "restore" => $restore->id, "include_config" => false, "digest" => str_repeat( "0", 64 ), "manifest_hash" => hash( "sha256", $json ), "plan_job" => null ];
			$apply->state       = BackupsForRestic\Jobs\JobState::Succeeded;
			$apply->finished_at = time() - (int) $arguments[2];
			$apply->result      = [ "restore" => $restore->id, "files_changed" => count( $manifest ) ];
			$workspace          = $jobs->directory( $apply ) . "/undo";
			BackupsForRestic\Jobs\Apply\ApplyJournal::directory( $workspace );
			file_put_contents( $workspace . "/manifest.json", $json );
			file_put_contents( $workspace . "/attempted", (string) count( $manifest ) );
			$jobs->save( $apply );
			',
			[ $id, (string) json_encode( $rows ), (string) $age ]
		);
	}

	/**
	 * Stages one new file as a finished restore and applies it as the command line does: the
	 * plugin's own service reviews and starts the apply, and a WP-CLI tick runs it to its end,
	 * journal included. Needs a site whose plugin is a copy of the package, as in CI: with the
	 * plugin linked from the checkout, the site lies in the plugin's own directory, which no
	 * apply changes.
	 *
	 * @param string $restore Job ID of the restore.
	 * @param string $file    Absolute path of the new live file.
	 * @param string $content Its content.
	 * @return string Job ID of the apply.
	 */
	public static function applied_file( string $restore, string $file, string $content ): string {
		$printed = self::php(
			'
			$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" );
			$container->private_dir()->ensure();
			[ $id, $file, $content ] = $arguments;
			$restore              = new BackupsForRestic\Jobs\Job( $id, BackupsForRestic\Jobs\JobType::Restore, "cli", time() - 120 );
			$restore->state       = BackupsForRestic\Jobs\JobState::Succeeded;
			$restore->finished_at = time() - 60;
			$container->jobs()->save( $restore );
			$root = $container->private_dir()->subdirectory( "restores" ) . "/" . $id;
			mkdir( dirname( $root . "/files" . $file ), 0700, true );
			file_put_contents( $root . "/files" . $file, $content );
			$lines = [];
			$path  = "";
			foreach ( array_slice( explode( "/", dirname( $file ) ), 1 ) as $name ) {
				$path   .= "/" . $name;
				$lines[] = json_encode( [ "path" => $path, "type" => "dir", "mode" => 0755 ] );
			}
			$lines[] = json_encode( [ "path" => $file, "type" => "file", "mode" => 0644 ] );
			file_put_contents( $root . "/entries.jsonl", implode( "\n", $lines ) . "\n" );
			$changes = $container->file_changes();
			$review  = $changes->preview( $id );
			if ( true !== $review["applicable"] ) {
				fwrite( STDERR, (string) json_encode( $review ) );
				exit( 1 );
			}
			echo "\n", $changes->start_apply( $id, false, $review["digest"] )->id;
			',
			[ $restore, $file, $content ]
		);
		$apply   = self::last_line( $printed );
		\PHPUnit\Framework\Assert::assertMatchesRegularExpression( '/\A\d{8}T\d{6}Z-[0-9a-f]{6}\z/', $apply, $printed );
		[ $status, $output ] = self::wp( [ 'backups-for-restic', 'tick', '--until-idle' ] );
		\PHPUnit\Framework\Assert::assertSame( 0, $status, $output );
		\PHPUnit\Framework\Assert::assertSame( 'succeeded', self::job_document( $apply )['state'] ?? null, $output );
		return $apply;
	}

	/**
	 * The last line of what a PHP program printed: whatever WordPress printed before it is
	 * not part of the answer.
	 */
	public static function last_line( string $printed ): string {
		return trim( (string) substr( $printed, (int) strrpos( "\n" . $printed, "\n" ) ) );
	}

	/**
	 * Deactivates or activates the plugin as the Plugins screen does, hooks included.
	 */
	public static function plugin( bool $active ): void {
		self::php(
			'
			require_once ABSPATH . "wp-admin/includes/plugin.php";
			if ( "1" === $arguments[1] ) {
				$result = activate_plugin( $arguments[0] );
				if ( is_wp_error( $result ) ) {
					fwrite( STDERR, $result->get_error_message() );
					exit( 1 );
				}
			} else {
				deactivate_plugins( $arguments[0] );
			}
			',
			[ self::PLUGIN, $active ? '1' : '0' ]
		);
	}

	/**
	 * Writes a finished database apply that holds a binding to private tables, as a database
	 * restore leaves it: with `$foreign` the binding names another MySQL server than the site's,
	 * as after a migration or a failover, otherwise the site's own server and database. The
	 * review of a discard reads only this document and the server's identity, so no exchange
	 * has to run on the test site.
	 *
	 * @param string              $id      Job ID.
	 * @param bool                $foreign Whether the binding names another server.
	 * @param array<string,mixed> $data    Job data that replaces the defaults, such as database_generation.
	 * @param string              $state   State of the job: failed, succeeded, running or another.
	 */
	public static function database_binding( string $id, bool $foreign, array $data = [], string $state = 'failed' ): void {
		self::php(
			'
			$container = new BackupsForRestic\WordPress\Container( WP_PLUGIN_DIR . "/backups-for-restic/backups-for-restic.php" );
			$container->private_dir()->ensure();
			global $wpdb;
			$job              = new BackupsForRestic\Jobs\Job( $arguments[0], BackupsForRestic\Jobs\JobType::DatabaseApply, "manual", time() - 120 );
			$job->state       = BackupsForRestic\Jobs\JobState::from( $arguments[3] );
			$job->finished_at = time() - 60;
			$job->data        = array_replace(
				[
					"restore"        => "20261120T000000Z-0d0e01",
					"user"           => 1,
					"digest"         => str_repeat( "d", 64 ),
					"database_owner" => [
						"version"     => 1,
						"prefix"      => $wpdb->prefix,
						"fingerprint" => str_repeat( "f", 64 ),
						"count"       => 2,
						"token"       => str_repeat( "c", 32 ),
						"database"    => $wpdb->get_var( "SELECT DATABASE()" ),
						"uuid"        => "1" === $arguments[1] ? "7c4dd2a2-d1b4-11f1-9b6f-0242ac120002" : $wpdb->get_row( "SHOW VARIABLES LIKE \'server_uuid\'", ARRAY_N )[1],
					],
				],
				json_decode( $arguments[2], true )
			);
			$container->jobs()->save( $job );
			',
			[ $id, $foreign ? '1' : '0', (string) json_encode( (object) $data ), $state ]
		);
	}

	/**
	 * Runs a WP-CLI command with its standard input on a terminal of its own, as wp_terminal()
	 * does, and its standard output redirected into a file, as `wp … > file` typed on a terminal
	 * does: what the command prints goes into the file, what it writes to standard error, such as
	 * its errors, to the terminal, and what is typed reaches it. Skipped as wp_terminal() is where
	 * no script(1) of util-linux is on the PATH.
	 *
	 * @param list<string> $arguments Command and arguments.
	 * @param string       $input     What is typed.
	 * @return array{int, string, string} Exit status, what the terminal showed with "\n" line ends, and what the file holds.
	 */
	public static function wp_redirected_on_terminal( array $arguments, string $input ): array {
		$missing = self::no_terminal();
		if ( null !== $missing ) {
			Assert::markTestSkipped( $missing );
		}
		$file = tempnam( sys_get_temp_dir(), 'bfr-cli-output-' );
		Assert::assertIsString( $file );
		$command = 'php -d opcache.jit=disable -d memory_limit=512M ' . escapeshellarg( self::wp_cli() ) . ' --no-color --path=' . escapeshellarg( self::root() );
		foreach ( $arguments as $argument ) {
			$command .= ' ' . escapeshellarg( $argument );
		}
		$process = proc_open(
			[ 'script', '--quiet', '--return', '--command', $command . ' > ' . escapeshellarg( $file ), '/dev/null' ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes
		);
		Assert::assertIsResource( $process );
		fwrite( $pipes[0], $input );
		fclose( $pipes[0] );
		$shown = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$status  = proc_close( $process );
		$written = (string) file_get_contents( $file );
		unlink( $file );
		return [ $status, rtrim( str_replace( "\r\n", "\n", $shown ), "\n" ), $written ];
	}

	/**
	 * Runs a WP-CLI command as wp() does, with what an administrator types as its standard input;
	 * the input ends after it, as a closed terminal does.
	 *
	 * @param list<string> $arguments Command and arguments.
	 * @param string       $input     Standard input.
	 * @return array{int, string} Exit status and everything the command printed.
	 */
	public static function wp_input( array $arguments, string $input ): array {
		$command = [ 'php', '-d', 'opcache.jit=disable', '-d', 'memory_limit=512M', self::wp_cli(), '--no-color', '--path=' . self::root(), ...$arguments ];
		$process = proc_open(
			$command,
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes
		);
		Assert::assertIsResource( $process );
		fwrite( $pipes[0], $input );
		fclose( $pipes[0] );
		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		return [ proc_close( $process ), rtrim( $output, "\n" ) ];
	}

	/**
	 * Runs a WP-CLI command as wp_input() does, but on a terminal of its own: script(1) of
	 * util-linux gives it a pseudo-terminal, which forwards what an administrator types and
	 * ends with the input. The output has the terminal's line ends and the echo of the input.
	 * Where no script is on the PATH, or another one whose options differ, such as BSD's, the
	 * test is skipped with a text that says so: the integration suite fails a run in which a
	 * test skips (failOnSkipped, and CI's check against tests/Skips/integration.txt), so no run
	 * passes without it. Before, such a run failed with an error that did not name it.
	 *
	 * @param list<string> $arguments Command and arguments.
	 * @param string       $input     What is typed.
	 * @return array{int, string} Exit status and everything the command printed, with "\n" line ends.
	 */
	public static function wp_terminal( array $arguments, string $input ): array {
		$missing = self::no_terminal();
		if ( null !== $missing ) {
			Assert::markTestSkipped( $missing );
		}
		$command = 'php -d opcache.jit=disable -d memory_limit=512M ' . escapeshellarg( self::wp_cli() ) . ' --no-color --path=' . escapeshellarg( self::root() );
		foreach ( $arguments as $argument ) {
			$command .= ' ' . escapeshellarg( $argument );
		}
		$process = proc_open(
			[ 'script', '--quiet', '--return', '--command', $command, '/dev/null' ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes
		);
		Assert::assertIsResource( $process );
		fwrite( $pipes[0], $input );
		fclose( $pipes[0] );
		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		return [ proc_close( $process ), rtrim( str_replace( "\r\n", "\n", $output ), "\n" ) ];
	}

	/**
	 * What keeps wp_terminal() from running here, or null: the script(1) that the PATH names
	 * first, as proc_open() finds it, must be the one of util-linux, whose options it uses.
	 */
	private static function no_terminal(): ?string {
		$program = null;
		foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $directory ) {
			if ( '' !== $directory && is_file( $directory . '/script' ) && is_executable( $directory . '/script' ) ) {
				$program = $directory . '/script';
				break;
			}
		}
		if ( null === $program ) {
			return 'This test needs script(1) of util-linux for a terminal of its own, and the PATH names no program script.';
		}
		$process = proc_open(
			[ $program, '--version' ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes
		);
		Assert::assertIsResource( $process );
		fclose( $pipes[0] );
		$version = trim( (string) stream_get_contents( $pipes[1] ) );
		fclose( $pipes[1] );
		proc_close( $process );
		if ( str_contains( $version, 'util-linux' ) ) {
			return null;
		}
		return 'This test needs script(1) of util-linux for a terminal of its own, and ' . $program . ' is another one, whose options differ: it answers --version with "' . strtok( $version . "\n", "\n" ) . '".';
	}

	/**
	 * Runs work while a database whose name has a letter that is not ASCII exists beside the
	 * site's own, as the review found it: a connection in latin1 to it reports the name as bytes
	 * that are not UTF-8. Its WordPress tables are views of the site's own, so that WordPress
	 * keeps working there, and the site's account may read and write them. The work gets the
	 * name in UTF-8. Needs BFR_TEST_MYSQL_* for an account that may create databases and grant.
	 *
	 * The database has a name of its own and is created without IF NOT EXISTS, so that a schema
	 * that was there before is never used, and afterwards exactly what was created goes: the
	 * grants, then the database with its views. The account gets its privileges on each view, not
	 * on the database: in a grant on name.* each _ of the name is a wildcard, on MariaDB and on
	 * MySQL, so that such a grant reaches other schemas as well, while a grant on a table names
	 * that table and nothing else. Before, the fixture used a schema of its name that was there
	 * before and dropped it, and its grant on name.* let the account read a schema whose name has
	 * another character in place of an _.
	 *
	 * @template T
	 * @param \Closure(string): T $work Work.
	 * @return T What the work returns.
	 */
	public static function in_latin1_database( \Closure $work ): mixed {
		$admin = MysqliConnection::connect();
		Assert::assertNotNull( $admin, 'This test needs BFR_TEST_MYSQL_* for an account that may create databases.' );
		$account = MysqliConnection::environment( 'BFR_DB_USER', 'bfr_site' );
		$site    = MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' );
		$name    = $site . '_möbel_' . bin2hex( random_bytes( 4 ) );
		$admin->execute( 'CREATE DATABASE `' . $name . '`' );
		$granted = [];
		try {
			foreach ( $admin->rows( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $admin->mysqli->real_escape_string( $site ) . "' AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE 'wp\\_%'" ) as $row ) {
				$view = '`' . $name . '`.`' . $row['TABLE_NAME'] . '`';
				$admin->execute( 'CREATE VIEW ' . $view . ' AS SELECT * FROM `' . $site . '`.`' . $row['TABLE_NAME'] . '`' );
				foreach ( [ 'localhost', '%' ] as $host ) {
					$grantee = "'" . $account . "'@'" . $host . "'";
					$admin->execute( 'GRANT SELECT, INSERT, UPDATE, DELETE ON ' . $view . ' TO ' . $grantee );
					$granted[] = $view . ' FROM ' . $grantee;
				}
			}
			return $work( $name );
		} finally {
			foreach ( $granted as $grant ) {
				$admin->execute( 'REVOKE SELECT, INSERT, UPDATE, DELETE ON ' . $grant );
			}
			$admin->execute( 'DROP DATABASE `' . $name . '`' );
		}
	}

	/**
	 * Runs work while the site's database account holds PROCESS, which an applicable review of
	 * a database restore needs on MySQL: without it the dictionary of InnoDB stays hidden, the
	 * review has the blocker dictionary_privilege and no review token. CI's integration jobs
	 * install the site as most shared hosts give one, without PROCESS, and keep it so; a test
	 * that is about what comes after an applicable review gives itself the privilege here.
	 *
	 * It grants PROCESS to each account of bin/test-site.sh (the site's user at localhost and at
	 * %) that does not hold it, and afterwards takes back exactly what it granted, so that a site
	 * that was given the grant keeps it. A run that is killed meanwhile cannot take it back; the
	 * next `bin/test-site.sh install` does, as it takes PROCESS from the site's accounts, which a
	 * reset keeps, unless it is asked to give it (BFR_SITE_PROCESS=1, as CI's browser job asks
	 * for every installation it makes). A global privilege reaches only the connections that open after the grant, and
	 * every request of api() and php() opens its own. Needs BFR_TEST_MYSQL_* for an account that
	 * may grant.
	 *
	 * @template T
	 * @param \Closure(): T $work Work.
	 * @return T What the work returns.
	 */
	public static function with_process_privilege( \Closure $work ): mixed {
		$admin = MysqliConnection::connect();
		Assert::assertNotNull( $admin, 'This test needs BFR_TEST_MYSQL_* for an account that may grant PROCESS to the site.' );
		$account = MysqliConnection::environment( 'BFR_DB_USER', 'bfr_site' );
		$granted = [];
		try {
			foreach ( [ 'localhost', '%' ] as $host ) {
				$holds = $admin->rows( "SELECT Process_priv FROM mysql.user WHERE User = '" . $admin->mysqli->real_escape_string( $account ) . "' AND Host = '" . $host . "'" );
				if ( [] !== $holds && 'Y' !== $holds[0]['Process_priv'] ) {
					$grantee = "'" . $admin->mysqli->real_escape_string( $account ) . "'@'" . $host . "'";
					$admin->execute( 'GRANT PROCESS ON *.* TO ' . $grantee );
					$granted[] = $grantee;
				}
			}
			return $work();
		} finally {
			foreach ( $granted as $grantee ) {
				$admin->execute( 'REVOKE PROCESS ON *.* FROM ' . $grantee );
			}
		}
	}
}
