<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Restore\FileMaintenance;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\WordPress\FileMaintenanceGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileMaintenanceTest extends TestCase {

	private const string ID = '20261120T000000Z-123456';

	private const string PLUGIN = 'backups-for-restic/backups-for-restic.php';

	private const string API = 'https://example.com/wp-json/backups-for-restic/v1';

	private const string ADMIN = 'https://example.com/wp-admin/admin.php';

	/** What the site's database holds while the job runs. */
	private const array ACTIVE = [ 'another/another.php', self::PLUGIN ];

	/** A due event as WordPress stores it. */
	private const array EVENT = [
		'schedule' => false,
		'args'     => [],
	];

	public function test_scoped_control_request_works_with_pretty_and_plain_rest_urls(): void {
		$token = bin2hex( random_bytes( 32 ) );
		$grant = hash( 'sha256', $token );
		$admin = 'https://example.test/news/wp-admin/admin.php';
		$job   = '/jobs/' . self::ID;
		foreach ( [ '/news/wp-json/backups-for-restic/v1', '/news/?rest_route=/backups-for-restic/v1' ] as $api ) {
			$plain = str_contains( $api, '?' );
			$check = static function ( string $path, string $method, ?string $secret ) use ( $api, $admin, $plain, $grant ): bool {
				return FileMaintenanceGate::admitted(
					self::ID,
					$grant,
					'https://example.test' . $api,
					$admin,
					[
						'REQUEST_URI'    => $plain ? '/news/' : $api . $path,
						'REQUEST_METHOD' => $method,
					],
					$plain ? [ 'rest_route' => '/backups-for-restic/v1' . $path ] : [],
					[],
					null === $secret ? [] : [ 'bfr_file_control' => $secret ]
				);
			};
			self::assertTrue( $check( $job, 'GET', $token ) );
			self::assertTrue( $check( $job . '/cancel', 'POST', $token ) );
			self::assertFalse( $check( '/settings', 'PUT', $token ) );
			self::assertFalse( $check( $job, 'GET', null ) );
			self::assertFalse( $check( '/jobs/20261120T000000Z-ffffff', 'GET', $token ) );
			self::assertFalse( $check( $job . '/cancel', 'GET', $token ) );
		}
	}

	public function test_a_form_body_cannot_send_an_admitted_request_to_another_route(): void {
		$token  = bin2hex( random_bytes( 32 ) );
		$grant  = hash( 'sha256', $token );
		$cancel = '/backups-for-restic/v1/jobs/' . self::ID . '/cancel';
		// WP::parse_request() takes rest_route from $_POST before the permalink and $_GET.
		$requests = [
			'pretty cancel' => [ self::API, '/wp-json' . $cancel, 'POST', [] ],
			'plain cancel'  => [ 'https://example.com/?rest_route=/backups-for-restic/v1', '/', 'POST', [ 'rest_route' => $cancel ] ],
			'admin page'    => [ self::API, '/wp-admin/admin.php', 'GET', [ 'page' => 'backups-for-restic' ] ],
		];
		foreach ( $requests as $name => [ $api, $uri, $method, $query ] ) {
			$admitted = static fn ( array $body ): bool => FileMaintenanceGate::admitted(
				self::ID,
				$grant,
				$api,
				self::ADMIN,
				[
					'REQUEST_URI'    => $uri,
					'REQUEST_METHOD' => $method,
				],
				$query,
				$body,
				[ 'bfr_file_control' => $token ]
			);
			self::assertTrue( $admitted( [] ), $name );
			self::assertTrue( $admitted( [ 'status' => 'inactive' ] ), $name );
			self::assertFalse( $admitted( [ 'rest_route' => '/wp/v2/plugins/backups-for-restic/backups-for-restic' ] ), $name );
			self::assertFalse( $admitted( [ 'rest_route' => [ '/wp/v2/plugins' ] ] ), $name );
			self::assertFalse( $admitted( [ 'rest_route' => '' ] ), $name );
		}
		self::assertFalse(
			FileMaintenanceGate::admitted(
				self::ID,
				$grant,
				'https://example.com/?rest_route=/backups-for-restic/v1',
				self::ADMIN,
				[
					'REQUEST_URI'    => '/',
					'REQUEST_METHOD' => 'POST',
				],
				[ 'rest_route' => $cancel ],
				[ 'rest_route' => $cancel ],
				[ 'bfr_file_control' => $token ]
			),
			'A plain-permalink route belongs in the address only.'
		);
	}

	/**
	 * Command lines and whether WP-CLI runs one of the plugin's commands with them.
	 *
	 * @return iterable<string, array{mixed, bool}>
	 */
	public static function command_lines(): iterable {
		yield 'plugin command' => [ [ 'wp', 'backups-for-restic', 'tick', '--until-idle' ], true ];
		yield 'documented recovery' => [ [ '/usr/local/bin/wp', '--skip-plugins=affected-plugin', '--skip-themes', 'backups-for-restic', 'undo', self::ID ], true ];
		yield 'global parameters around the command' => [ [ 'wp-cli.phar', '--path=/var/www/html', '--url=https://example.com/', '--user=admin', '--allow-root', 'backups-for-restic', 'undo', self::ID, '--yes', '--skip-plugins=a,b' ], true ];
		yield 'flags and negations' => [ [ 'wp', '--no-color', '--skip-plugins', '--quiet', 'backups-for-restic', 'status' ], true ];
		yield 'alias' => [ [ 'wp', '@staging', 'backups-for-restic', 'status' ], true ];
		yield 'value with spaces and equals signs' => [ [ 'wp', '--exec=$a = 1;', 'backups-for-restic', 'doctor' ], true ];
		yield 'cron of the system' => [ [ 'wp', 'cron', 'event', 'run', '--due-now' ], false ];
		yield 'plugin management' => [ [ 'wp', 'plugin', 'deactivate', 'backups-for-restic' ], false ];
		yield 'plugin activation' => [ [ 'wp', '--path=/var/www/html', 'plugin', 'activate', 'another' ], false ];
		yield 'help about the command' => [ [ 'wp', 'help', 'backups-for-restic' ], false ];
		yield 'code that runs the tick' => [ [ 'wp', 'eval', 'do_action( "backups_for_restic_tick" );' ], false ];
		yield 'similar name' => [ [ 'wp', 'backups-for-restic-extra', 'status' ], false ];
		yield 'other case' => [ [ 'wp', 'Backups-For-Restic', 'status' ], false ];
		yield 'double dash is positional for WP-CLI' => [ [ 'wp', '--', 'backups-for-restic', 'status' ], false ];
		yield 'parameter without a name is positional' => [ [ 'wp', '--=x', 'backups-for-restic', 'status' ], false ];
		yield 'alias after a parameter' => [ [ 'wp', '--path=/var/www/html', '@staging', 'backups-for-restic' ], false ];
		yield 'no command' => [ [ 'wp', '--path=/var/www/html' ], false ];
		yield 'only the script' => [ [ 'wp' ], false ];
		yield 'empty' => [ [], false ];
		yield 'not a list' => [ [ 'a' => 'wp' ], false ];
		yield 'not an array' => [ 'wp backups-for-restic', false ];
		yield 'not a string' => [ [ 'wp', 7, 'backups-for-restic' ], false ];
	}

	#[DataProvider( 'command_lines' )]
	public function test_only_the_plugins_own_wp_cli_command_is_recognised( mixed $argv, bool $own ): void {
		self::assertSame( $own, FileMaintenanceGate::own_command( $argv ) );
	}

	public function test_other_wp_cli_commands_boot_as_during_core_maintenance(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$this->enter( $root );
			foreach ( [ [ 'wp', 'cron', 'event', 'run', '--due-now' ], [ 'wp', 'plugin', 'activate', 'another' ], [ 'wp', 'plugin', 'deactivate', 'backups-for-restic' ] ] as $argv ) {
				foreach ( [ false, true ] as $doing_cron ) {
					$boot = self::boot(
						$root,
						[
							'cli'        => true,
							'doing_cron' => $doing_cron,
							'argv'       => $argv,
						]
					);
					$name = implode( ' ', $argv ) . ( $doing_cron ? ' with DOING_CRON' : '' );
					// WP-CLI's enable_maintenance_mode filter then lets the command run normally.
					self::assertSame( (float) filemtime( $root . '/.maintenance' ), $boot['upgrading'], $name );
					self::assertSame( [], $boot['hooks'], $name );
					self::assertSame( self::ACTIVE, $boot['plugins'], $name );
					self::assertNull( $boot['ready'], $name );
					self::assertNull( $boot['admitted'], $name );
				}
			}
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_admitted_requests_release_only_this_plugins_events_and_never_store_the_plugin_list(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$token = bin2hex( random_bytes( 32 ) );
			$this->enter( $root, hash( 'sha256', $token ) );
			$control  = [
				'server'  => [
					'REQUEST_URI'    => '/wp-json/backups-for-restic/v1/jobs/' . self::ID,
					'REQUEST_METHOD' => 'GET',
				],
				'cookies' => [ 'bfr_file_control' => $token ],
			];
			$requests = [
				'plugin command'      => [
					'cli'  => true,
					'argv' => [ 'wp', 'backups-for-restic', 'tick' ],
				],
				'documented recovery' => [
					'cli'  => true,
					'argv' => [ 'wp', '--skip-plugins=affected-plugin', '--skip-themes', 'backups-for-restic', 'undo', self::ID ],
				],
				'wp-cron.php'         => [ 'doing_cron' => true ],
				// With ALTERNATE_WP_CRON a control request runs wp-cron.php itself after boot.
				'control request'     => $control,
				'cancellation'        => [
					'server' => [
						'REQUEST_URI'    => '/wp-json/backups-for-restic/v1/jobs/' . self::ID . '/cancel',
						'REQUEST_METHOD' => 'POST',
					],
				] + $control,
			];
			foreach ( $requests as $name => $request ) {
				$boot = self::boot( $root, $request );
				self::assertSame( 0.0, $boot['upgrading'], $name );
				self::assertSame( self::ID, $boot['admitted'], $name . ': the request knows that the job admitted it.' );
				self::assertSame( [ self::PLUGIN ], $boot['plugins'], $name );
				self::assertSame( dirname( __DIR__, 3 ) . '/src/WordPress', $boot['theme'], $name );
				self::assertSame(
					[
						100 => [ 'backups_for_restic_tick' => [ 'a' => self::EVENT ] ],
						200 => [ 'backups_for_restic_heartbeat' => [ 'b' => self::EVENT ] ],
					],
					$boot['ready'],
					$name
				);
				self::assertSame(
					[
						'activate_plugin'    => false,
						'deactivate_plugins' => false,
						'update_option'      => false,
					],
					$boot['stores'],
					$name
				);
			}
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_refused_requests_add_no_hooks_and_store_normally(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$token    = bin2hex( random_bytes( 32 ) );
			$cancel   = '/wp-json/backups-for-restic/v1/jobs/' . self::ID . '/cancel';
			$requests = [
				'visitor'            => [
					'server' => [
						'REQUEST_URI'    => '/',
						'REQUEST_METHOD' => 'GET',
					],
				],
				'form body route'    => [
					'server'  => [
						'REQUEST_URI'    => $cancel,
						'REQUEST_METHOD' => 'POST',
					],
					'post'    => [ 'rest_route' => '/wp/v2/plugins/backups-for-restic/backups-for-restic' ],
					'cookies' => [ 'bfr_file_control' => $token ],
				],
				'command of another' => [
					'cli'  => true,
					'argv' => [ 'wp', 'option', 'update', 'active_plugins', '[]', '--format=json' ],
				],
			];
			$this->enter( $root, hash( 'sha256', $token ) );
			foreach ( $requests as $name => $request ) {
				$boot = self::boot( $root, $request );
				self::assertSame( (float) filemtime( $root . '/.maintenance' ), $boot['upgrading'], $name );
				self::assertSame( [], $boot['hooks'], $name );
				self::assertNull( $boot['admitted'], $name );
				self::assertSame( self::ACTIVE, $boot['plugins'], $name );
				self::assertSame( '/themes/site', $boot['theme'], $name );
				self::assertTrue( $boot['stores']['update_option'], $name );
			}
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_a_marker_that_expires_sooner_admits_until_then_and_hands_core_a_time_ten_minutes_old(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$this->enter( $root, '', 120 );
			$marker = $root . '/.maintenance';
			self::assertStringContainsString( ',(int) $upgrading,120);', (string) file_get_contents( $marker ) );
			$boot = self::boot( $root, [ 'doing_cron' => true ] );
			self::assertSame( 0.0, $boot['upgrading'] );
			self::assertSame( self::ID, $boot['admitted'] );
			self::assertTrue( touch( $marker, time() - 120 ) );
			foreach ( [
				[ 'doing_cron' => true ],
				[ 'server' => [ 'REQUEST_URI' => '/' ] ],
				[
					'cli'  => true,
					'argv' => [ 'wp', 'backups-for-restic', 'tick' ],
				],
			] as $request ) {
				$boot = self::boot( $root, $request );
				// Core's own check, ten minutes after this time, ends maintenance for every request.
				self::assertLessThanOrEqual( time() - 600, $boot['upgrading'] );
				self::assertSame( [], $boot['hooks'] );
				self::assertNull( $boot['admitted'] );
				self::assertSame( self::ACTIVE, $boot['plugins'] );
			}
			// A marker of core's ten minutes, and one rendered by an earlier version, keep them.
			$dir = $root . '/jobs/' . self::ID;
			( new FileMaintenance( $root ) )->release( self::ID, $dir );
			$this->enter( $root . '/again' );
			self::assertStringContainsString( ',(int) $upgrading);', (string) file_get_contents( $root . '/again/.maintenance' ) );
			self::assertTrue( touch( $root . '/again/.maintenance', time() - 120 ) );
			self::assertSame( 0.0, self::boot( $root . '/again', [ 'doing_cron' => true ] )['upgrading'] );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_the_gate_decides_once_when_wordpress_boots_the_request(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$token = bin2hex( random_bytes( 32 ) );
			$this->enter( $root, hash( 'sha256', $token ), 60 );
			$page = [
				'server'  => [
					'REQUEST_URI'    => '/wp-json/backups-for-restic/v1/jobs/' . self::ID,
					'REQUEST_METHOD' => 'GET',
				],
				'cookies' => [ 'bfr_file_control' => $token ],
			];
			// A request that booted before the marker existed, with every plugin, meets it when
			// WordPress's fatal error handler requires it at the end. Before, the gate admitted
			// it then and filtered the plugin list and the cron events of its shutdown hooks.
			foreach ( [ [ 'doing_cron' => true ], $page ] as $request ) {
				$late = self::boot(
					$root,
					$request + [
						'booted' => false,
						'again'  => true,
					]
				);
				self::assertNull( $late['admitted'] );
				self::assertSame( [], $late['hooks'] );
				self::assertSame( self::ACTIVE, $late['plugins'] );
				self::assertIsFloat( $late['again'] );
				self::assertGreaterThan( 0.0, $late['again'], 'Core sees the marker that holds the site.' );
			}
			// A request that the gate admitted at its boot keeps that answer, and no filter is
			// added twice.
			$admitted = self::boot(
				$root,
				[
					'doing_cron' => true,
					'again'      => true,
				]
			);
			self::assertSame( 0.0, $admitted['upgrading'] );
			self::assertSame( 0.0, $admitted['again'] );
			self::assertSame( self::ID, $admitted['admitted'] );
			self::assertSame( [ self::PLUGIN ], $admitted['plugins'] );
			self::assertSame( 1, $admitted['filters']['pre_option_active_plugins'] );
			self::assertSame( 1, $admitted['filters']['pre_get_ready_cron_jobs'] );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_a_marker_holds_the_site_until_it_expires_and_another_in_its_place_is_refused(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir     = $this->enter( $root, '', 60 );
			$marker  = $root . '/.maintenance';
			$service = new FileMaintenance( $root );
			self::assertTrue( $service->holds( self::ID, $dir, 60 ) );
			// As the gate finds it for a request that boots now: shortly before the expiry it still
			// holds, at the expiry it holds no more.
			self::assertTrue( touch( $marker, time() - 55 ) );
			self::assertTrue( $service->holds( self::ID, $dir, 60 ) );
			self::assertSame( 0.0, self::boot( $root, [ 'doing_cron' => true ] )['upgrading'] );
			self::assertTrue( touch( $marker, time() - 60 ) );
			self::assertFalse( $service->holds( self::ID, $dir, 60 ) );
			self::assertNull( self::boot( $root, [ 'doing_cron' => true ] )['admitted'] );
			// Another marker in its place is not this job's maintenance, and not an expired one.
			self::assertTrue( unlink( $marker ) );
			self::assertFalse( $service->holds( self::ID, $dir, 60 ), 'Without a marker the site is not in maintenance.' );
			self::assertNotFalse( file_put_contents( $marker, '<?php $upgrading = ' . time() . ';' ) );
			try {
				$service->holds( self::ID, $dir, 60 );
				self::fail( 'Another updater\'s marker was taken for this job\'s.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'maintenance_failed', $refused->context()['code'] ?? null );
			}
			self::assertTrue( unlink( $marker ) );
			$service->release( self::ID, $dir );
			self::assertFalse( $service->holds( self::ID, $dir, 60 ), 'A released marker holds nothing.' );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_a_renewal_holds_only_where_the_marker_held_until_it_and_never_renews_a_lapsed_one(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir    = $this->enter( $root, '', 60 );
			$marker = $root . '/.maintenance';
			$offset = new \ArrayObject( [ 'readings' => 0 ] );
			// The clock of a process that is held up between its look at the marker and the renewal:
			// the reading that the test names comes at the time it says.
			$clock   = static function () use ( $offset ): int {
				$offset['readings'] = $offset['readings'] + 1;
				return $offset['readings'] === ( $offset['late'] ?? 0 ) ? (int) $offset['then'] : time();
			};
			$service = new FileMaintenance( $root, clock: $clock );
			self::assertTrue( touch( $marker, time() - 55 ) );
			self::assertTrue( $service->renews( self::ID, $dir, 60 ), 'The marker held until the renewal.' );
			clearstatcache( true );
			self::assertGreaterThanOrEqual( time() - 1, filemtime( $marker ), 'And it is renewed.' );
			// Held up between the look and the renewal for longer than the expiry: renewed, but the
			// renewal came too late, and the call says so.
			$offset['late'] = $offset['readings'] + 2;
			$offset['then'] = time() + 70;
			self::assertFalse( $service->renews( self::ID, $dir, 60 ) );
			// Renewed exactly as the window ends: a request that boots then found the marker lapsed.
			self::assertTrue( touch( $marker, time() - 55 ) );
			clearstatcache( true );
			$offset['late'] = $offset['readings'] + 2;
			$offset['then'] = (int) filemtime( $marker ) + 60;
			self::assertFalse( $service->renews( self::ID, $dir, 60 ) );
			clearstatcache( true );
			$offset['then'] = (int) filemtime( $marker ) + 59;
			$offset['late'] = $offset['readings'] + 2;
			self::assertTrue( $service->renews( self::ID, $dir, 60 ), 'A second before, it held.' );
			unset( $offset['late'] );
			// A marker that has lapsed already is not renewed.
			self::assertTrue( touch( $marker, time() - 60 ) );
			self::assertFalse( $service->renews( self::ID, $dir, 60 ) );
			clearstatcache( true );
			self::assertLessThanOrEqual( time() - 60, filemtime( $marker ), 'The lapsed marker was not renewed.' );
			self::assertFalse( $service->holds( self::ID, $dir, 60 ) );
			// Another marker in its place is refused, and without a marker nothing is renewed.
			self::assertTrue( unlink( $marker ) );
			self::assertFalse( $service->renews( self::ID, $dir, 60 ) );
			self::assertNotFalse( file_put_contents( $marker, '<?php $upgrading = ' . time() . ';' ) );
			try {
				$service->renews( self::ID, $dir, 60 );
				self::fail( 'Another updater\'s marker was renewed for this job.' );
			} catch ( StorageFailed $refused ) {
				self::assertSame( 'maintenance_failed', $refused->context()['code'] ?? null );
			}
			self::assertTrue( unlink( $marker ) );
			$service->release( self::ID, $dir );
		} finally {
			TempDir::remove( $root );
		}
	}

	/**
	 * Changes to the job's marker, or to its proof, that keep its inode, the time of a fresh
	 * renewal, and the name.
	 *
	 * @return array<string, array{string}>
	 */
	public static function changed_in_place(): array {
		return [
			'edited in place, as `echo > .maintenance` edits it' => [ 'edited' ],
			'edited in place to the same length'       => [ 'same length' ],
			'without its proof'                        => [ 'proof gone' ],
			'with a byte after its proof'              => [ 'proof longer' ],
			'as long as the bound, with a proof of it' => [ 'bound' ],
		];
	}

	#[DataProvider( 'changed_in_place' )]
	public function test_a_marker_changed_in_place_is_not_the_jobs_maintenance_however_fresh_its_time( string $change ): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir     = $this->enter( $root, '', 60 );
			$marker  = $root . '/.maintenance';
			$proof   = $dir . '/maintenance.sha256';
			$service = new FileMaintenance( $root );
			self::assertTrue( $service->holds( self::ID, $dir, 60 ) );
			$inode    = fileinode( $marker );
			$rendered = (string) file_get_contents( $marker );
			match ( $change ) {
				'edited'       => file_put_contents( $marker, '<?php $upgrading = 0;' ),
				'same length'  => file_put_contents( $marker, str_replace( '(float) filemtime', '(float) filectime', $rendered ) ),
				'proof gone'   => unlink( $proof ),
				'proof longer' => file_put_contents( $proof, "\n", FILE_APPEND ),
				'bound'        => file_put_contents( $marker, str_repeat( ' ', 8192 ) ) && file_put_contents( $proof, hash( 'sha256', str_repeat( ' ', 8192 ) ) ),
			};
			clearstatcache( true );
			self::assertSame( $inode, fileinode( $marker ), 'The marker is the same file as the job\'s.' );
			self::assertSame( $inode, fileinode( $dir . '/maintenance.php' ) );
			self::assertGreaterThanOrEqual( time() - 1, filemtime( $marker ), 'Its time is that of a fresh renewal.' );
			if ( 'edited' === $change ) {
				// WordPress runs what was written into it: the site is up.
				$upgrading = null;
				require $marker;
				self::assertSame( 0, $upgrading );
			}
			if ( 'same length' === $change ) {
				self::assertSame( strlen( $rendered ), (int) filesize( $marker ) );
			}
			foreach ( [ 'holds', 'renews' ] as $look ) {
				try {
					$service->$look( self::ID, $dir, 60 );
					self::fail( 'The marker changed in place was taken for the job\'s maintenance by ' . $look . '().' );
				} catch ( StorageFailed $refused ) {
					self::assertSame( 'maintenance_failed', $refused->context()['code'] ?? null );
					self::assertSame( 'The active WordPress maintenance marker has changed.', $refused->getMessage() );
				}
			}
			$service->release( self::ID, $dir );
			self::assertFileExists( $marker, 'A marker that is not the job\'s, as rendered, stays.' );
		} finally {
			TempDir::remove( $root );
		}
	}

	/**
	 * What happens to the public marker between a renewal's look at it and its renewal of the
	 * private name, at the first reading of the renewal's clock, and what the renewal answers:
	 * true, false, or a refusal.
	 *
	 * @return array<string, array{string, bool|null}>
	 */
	public static function after_the_look(): array {
		return [
			'nothing'             => [ 'nothing', true ],
			'removed'             => [ 'removed', false ],
			'replaced by another' => [ 'replaced', null ],
			'changed in place'    => [ 'edited', null ],
		];
	}

	#[DataProvider( 'after_the_look' )]
	public function test_a_renewal_looks_again_after_it_and_holds_only_where_the_marker_is_still_the_jobs( string $change, ?bool $holds ): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir    = $this->enter( $root, '', 60 );
			$marker = $root . '/.maintenance';
			self::assertTrue( touch( $marker, time() - 30 ) );
			$changes = new \ArrayObject( [ 'readings' => 0 ] );
			// The clock reads first right after the look at the marker, before the renewal.
			$clock   = static function () use ( $changes, $change, $marker ): int {
				$changes['readings'] = $changes['readings'] + 1;
				if ( 1 === $changes['readings'] ) {
					match ( $change ) {
						'nothing'  => true,
						'removed'  => unlink( $marker ),
						'replaced' => unlink( $marker ) && false !== file_put_contents( $marker, '<?php $upgrading = time();' ),
						'edited'   => false !== file_put_contents( $marker, '<?php $upgrading = 0;' ),
					};
				}
				return time();
			};
			$service = new FileMaintenance( $root, clock: $clock );
			try {
				$renewed = $service->renews( self::ID, $dir, 60 );
				self::assertNotNull( $holds, 'A marker in place of the job\'s was renewed for it.' );
				self::assertSame( $holds, $renewed );
			} catch ( StorageFailed $refused ) {
				self::assertNull( $holds, $refused->getMessage() );
				self::assertSame( 'maintenance_failed', $refused->context()['code'] ?? null );
				self::assertSame( 'The active WordPress maintenance marker has changed.', $refused->getMessage() );
			}
			clearstatcache( true );
			self::assertGreaterThanOrEqual( time() - 1, filemtime( $dir . '/maintenance.php' ), 'The private name was renewed.' );
			if ( 'removed' === $change ) {
				self::assertFileDoesNotExist( $marker );
				self::assertFalse( $service->holds( self::ID, $dir, 60 ) );
			}
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_marker_remains_the_same_inode_between_ticks_and_expires_after_interruption(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir = $root . '/jobs/' . self::ID;
			mkdir( $dir, 0700, true );
			$marker  = $root . '/.maintenance';
			$service = new FileMaintenance( $root );
			$service->enter( self::ID, $dir, '' );
			$inode = fileinode( $marker );
			self::assertSame( fileinode( $dir . '/maintenance.php' ), $inode );
			touch( $marker, time() - 610 );
			clearstatcache( true );
			$upgrading = null;
			require $marker;
			self::assertIsFloat( $upgrading );
			self::assertLessThan( time() - 600, $upgrading );
			$service->enter( self::ID, $dir, '' );
			clearstatcache( true );
			self::assertSame( $inode, fileinode( $marker ) );
			require $marker;
			self::assertGreaterThan( time() - 600, $upgrading );
			$service->release( self::ID, $dir );
			self::assertFileDoesNotExist( $marker );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_the_marker_of_another_update_ends_the_job_with_a_code_of_its_own(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir = $root . '/jobs/' . self::ID;
			mkdir( $dir, 0700, true );
			$service = new FileMaintenance( $root );
			// Another update is running: the job does not start.
			file_put_contents( $root . '/.maintenance', '<?php $upgrading = time();' );
			$refusal = null;
			try {
				$service->enter( self::ID, $dir, '' );
			} catch ( StorageFailed $refused ) {
				$refusal = $refused->context()['code'] ?? null;
			}
			self::assertSame( 'maintenance_busy', $refusal );
			self::assertSame( '<?php $upgrading = time();', file_get_contents( $root . '/.maintenance' ) );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_a_marker_that_cannot_be_published_ends_the_job_with_a_code_of_its_own(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir = $root . '/jobs/' . self::ID;
			mkdir( $dir, 0700, true );
			$service = new FileMaintenance( $root );
			// The WordPress directory refuses the link. PHP warns about the refusal, which the
			// job reports with its code.
			chmod( $root, 0500 );
			$refusal = null;
			set_error_handler( static fn (): bool => true, E_WARNING );
			try {
				if ( is_writable( $root ) ) {
					self::markTestSkipped( 'This user bypasses directory permissions.' );
				}
				$service->enter( self::ID, $dir, '' );
			} catch ( StorageFailed $refused ) {
				$refusal = $refused->context()['code'] ?? null;
			} finally {
				restore_error_handler();
				chmod( $root, 0700 );
			}
			self::assertSame( 'maintenance_failed', $refusal );
			self::assertFileDoesNotExist( $root . '/.maintenance' );
		} finally {
			chmod( $root, 0700 );
			TempDir::remove( $root );
		}
	}

	public function test_a_marker_that_cannot_be_removed_ends_the_job_with_a_code_of_its_own_and_can_be_released_later(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir = $root . '/jobs/' . self::ID;
			mkdir( $dir, 0700, true );
			$service = new FileMaintenance( $root );
			// The marker is published, and then cannot be removed: the site stays in maintenance.
			$service->enter( self::ID, $dir, '' );
			self::assertFileExists( $root . '/.maintenance' );
			chmod( $root, 0500 );
			$refusal = null;
			set_error_handler( static fn (): bool => true, E_WARNING );
			try {
				if ( is_writable( $root ) ) {
					self::markTestSkipped( 'This user bypasses directory permissions.' );
				}
				$service->release( self::ID, $dir );
			} catch ( StorageFailed $refused ) {
				$refusal = $refused->context()['code'] ?? null;
			} finally {
				restore_error_handler();
				chmod( $root, 0700 );
			}
			self::assertSame( 'maintenance_stuck', $refusal );
			self::assertFileExists( $root . '/.maintenance' );
			$service->release( self::ID, $dir );
			self::assertFileDoesNotExist( $root . '/.maintenance' );
		} finally {
			chmod( $root, 0700 );
			TempDir::remove( $root );
		}
	}

	public function test_later_ticks_keep_the_marker_that_the_first_tick_rendered(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$token  = bin2hex( random_bytes( 32 ) );
			$grant  = hash( 'sha256', $token );
			$dir    = $this->enter( $root, $grant );
			$marker = $root . '/.maintenance';
			$script = (string) file_get_contents( $marker );
			$inode  = fileinode( $marker );
			// Under the marker a tick boots without the theme and ordinary plugins, whose
			// rest_url_prefix, home_url or admin_url filters set the URLs of the first tick.
			$unfiltered = new FileMaintenance( $root, self::PLUGIN, 'https://example.com/?rest_route=/backups-for-restic/v1', 'https://example.com/other/wp-admin/admin.php' );
			$unfiltered->enter( self::ID, $dir, $grant );
			clearstatcache( true );
			self::assertSame( $script, file_get_contents( $marker ) );
			self::assertSame( $inode, fileinode( $marker ) );
			$boot = self::boot(
				$root,
				[
					'server'  => [
						'REQUEST_URI'    => '/wp-json/backups-for-restic/v1/jobs/' . self::ID,
						'REQUEST_METHOD' => 'GET',
					],
					'cookies' => [ 'bfr_file_control' => $token ],
				]
			);
			self::assertSame( 0.0, $boot['upgrading'] );

			// The proof still protects the private copy, which is the live marker as well.
			file_put_contents( $dir . '/maintenance.php', '<?php $upgrading = 0.0;' . "\n" );
			$this->assert_unavailable( $unfiltered, $dir, $grant );
			file_put_contents( $dir . '/maintenance.php', $script );
			file_put_contents( $dir . '/maintenance.sha256', 'not a proof' );
			$this->assert_unavailable( $unfiltered, $dir, $grant );
			unlink( $dir . '/maintenance.sha256' );
			$this->assert_unavailable( $unfiltered, $dir, $grant );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_marker_is_readable_like_cores_own_marker(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir = $this->enter( $root );
			clearstatcache( true );
			self::assertSame( 0644, fileperms( $root . '/.maintenance' ) & 0777 );
			self::assertSame( fileinode( $dir . '/maintenance.php' ), fileinode( $root . '/.maintenance' ) );
			self::assertSame( 0700, fileperms( $dir ) & 0777 );
			self::assertSame( 0600, fileperms( $dir . '/maintenance.sha256' ) & 0777 );
			// A later tick restores the mode before it renews the lease.
			chmod( $dir . '/maintenance.php', 0600 );
			( new FileMaintenance( $root ) )->enter( self::ID, $dir, '' );
			clearstatcache( true );
			self::assertSame( 0644, fileperms( $root . '/.maintenance' ) & 0777 );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_opcache_without_timestamp_checks_runs_the_current_marker(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$result = self::opcache( $root, [ 'opcache.validate_timestamps' => '0' ] );
			self::assertTrue( $result['cached'], 'The first marker must be in the cache for this test to mean anything.' );
			self::assertIsFloat( $result['first'] );
			self::assertGreaterThan( 0.0, $result['first'], 'The first job does not admit the second job\'s controller.' );
			self::assertSame( 0.0, $result['second'], 'The second job\'s marker must run, not the first job\'s compiled one.' );
			self::assertSame( 1763600000, $result['core'], 'Core\'s next marker must run, not the second job\'s compiled one.' );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_a_refused_invalidation_stops_the_job_unless_timestamp_checks_end_the_stale_window(): void {
		// opcache.restrict_api lets only scripts below its path call the OPcache functions.
		$restricted = [ 'opcache.restrict_api' => '/nonexistent-' . bin2hex( random_bytes( 6 ) ) . '/' ];
		$runs       = [
			'without timestamp checks'   => $restricted + [ 'opcache.validate_timestamps' => '0' ],
			'with a short interval'      => $restricted + [
				'opcache.validate_timestamps' => '1',
				'opcache.revalidate_freq'     => '1',
			],
			'with a long interval'       => $restricted + [
				'opcache.validate_timestamps' => '1',
				'opcache.revalidate_freq'     => '60',
			],
			// opcache_invalidate() also fails where the command line has no cache at all.
			'without a cache in the CLI' => $restricted + [
				'opcache.enable_cli'          => '0',
				'opcache.validate_timestamps' => '0',
			],
		];
		foreach ( $runs as $name => $settings ) {
			$root = TempDir::create( 'maintenance' );
			try {
				$result            = self::opcache( $root, $settings, 'refused' );
				[ $first, $again ] = [ $result['first'], $result['again'] ];
				if ( 'with a short interval' === $name ) {
					// The publishing tick waits until OPcache compares the file's time again.
					self::assertNull( $first['code'], $name );
					self::assertGreaterThanOrEqual( 2.0, $first['seconds'], $name );
					self::assertNull( $again['code'], $name );
					self::assertLessThan( 1.0, $again['seconds'], 'A later tick has nothing to wait for.' );
				} elseif ( 'without a cache in the CLI' === $name ) {
					self::assertNull( $first['code'], $name );
					self::assertLessThan( 1.0, $first['seconds'], $name );
					self::assertNull( $again['code'], $name );
				} else {
					self::assertSame( 'maintenance_opcache', $first['code'], $name );
					self::assertLessThan( 1.0, $first['seconds'], $name );
					self::assertSame( 'maintenance_opcache', $again['code'], $name );
				}
				self::assertTrue( $result['released'], 'Cleanup removes the marker despite the refusal: ' . $name );
				self::assertFalse( $result['left'], $name );
			} finally {
				TempDir::remove( $root );
			}
		}
	}

	public function test_unrelated_updater_can_replace_marker_in_place_without_losing_it_at_cleanup(): void {
		$root = TempDir::create( 'maintenance' );
		try {
			$dir = $root . '/jobs/' . self::ID;
			mkdir( $dir, 0700, true );
			$service = new FileMaintenance( $root );
			$service->enter( self::ID, $dir, '' );
			file_put_contents( $root . '/.maintenance', 'unrelated marker' );
			$service->release( self::ID, $dir );
			self::assertSame( 'unrelated marker', file_get_contents( $root . '/.maintenance' ) );
		} finally {
			TempDir::remove( $root );
		}
	}

	/**
	 * Publishes the job's marker with this installation's URLs.
	 *
	 * @param string $root WordPress root.
	 * @param string $grant Control grant, empty for a job from the command line.
	 * @return string Private job directory.
	 */
	private function enter( string $root, string $grant = '', int $expiry = FileMaintenanceGate::CORE_EXPIRY ): string {
		$dir = $root . '/jobs/' . self::ID;
		mkdir( $dir, 0700, true );
		( new FileMaintenance( $root, self::PLUGIN, self::API, self::ADMIN ) )->enter( self::ID, $dir, $grant, $expiry );
		return $dir;
	}

	private function assert_unavailable( FileMaintenance $service, string $dir, string $grant ): void {
		try {
			$service->enter( self::ID, $dir, $grant );
			self::fail( 'A private marker without a matching proof must not be renewed.' );
		} catch ( StorageFailed $refused ) {
			self::assertSame( 'The private maintenance marker is unavailable.', $refused->getMessage() );
		}
	}

	/**
	 * Runs the OPcache fixture in a PHP process with OPcache on and the given settings.
	 *
	 * @param string                $root WordPress root.
	 * @param array<string, string> $settings More OPcache settings.
	 * @param string                $scenario Fixture scenario; empty for the cache sequence.
	 * @return array<string, mixed> Outcome.
	 */
	private static function opcache( string $root, array $settings, string $scenario = '' ): array {
		$command  = [ PHP_BINARY, '-d', 'display_errors=stderr' ];
		$settings = $settings + [
			'opcache.enable'                 => '1',
			'opcache.enable_cli'             => '1',
			'opcache.file_update_protection' => '0',
			'opcache.jit'                    => 'disable',
		];
		foreach ( $settings as $setting => $value ) {
			array_push( $command, '-d', $setting . '=' . $value );
		}
		array_push( $command, dirname( __DIR__, 2 ) . '/Fixtures/maintenance/opcache.php', $root );
		if ( '' !== $scenario ) {
			$command[] = $scenario;
		}
		$process = proc_open(
			$command,
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		$errors = (string) stream_get_contents( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), $output . $errors );
		$result = json_decode( $output, true, 8, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );
		if ( false === $result['opcache'] ) {
			self::markTestSkipped( 'OPcache is not available to the PHP command line.' );
		}
		return $result;
	}

	/**
	 * Boots a separate PHP process the way WordPress boots up to its maintenance check:
	 * without the plugin's autoloader and with only the functions core has loaded by then.
	 *
	 * @param string               $root WordPress root with the marker.
	 * @param array<string, mixed> $request What the process sees: cli, doing_cron, argv, server, post, cookies.
	 * @return array<string, mixed> The marker's decision and what the hooks it added do later.
	 */
	private static function boot( string $root, array $request ): array {
		$file = $root . '/request.json';
		file_put_contents(
			$file,
			json_encode(
				$request + [
					'root'           => $root,
					'cli'            => false,
					'doing_cron'     => false,
					'argv'           => [ 'index.php' ],
					'server'         => [],
					'get'            => [],
					'post'           => [],
					'cookies'        => [],
					'active_plugins' => self::ACTIVE,
					'cron'           => [
						100           => [
							'backups_for_restic_tick' => [ 'a' => self::EVENT ],
							'another_plugin_event'    => [ 'c' => self::EVENT ],
						],
						200           => [ 'backups_for_restic_heartbeat' => [ 'b' => self::EVENT ] ],
						time() + 3600 => [ 'backups_for_restic_tick' => [ 'd' => self::EVENT ] ],
					],
				],
				JSON_THROW_ON_ERROR
			)
		);
		$process = proc_open(
			[ PHP_BINARY, '-d', 'display_errors=stderr', dirname( __DIR__, 2 ) . '/Fixtures/maintenance/boot.php', $file ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		$errors = (string) stream_get_contents( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), $output . $errors );
		$result = json_decode( $output, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );
		return $result;
	}
}
