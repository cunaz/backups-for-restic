<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\ValidationFailed;
use BackupsForRestic\Settings\Schema;
use BackupsForRestic\Settings\Settings;
use BackupsForRestic\Settings\SettingsStore;
use BackupsForRestic\Storage\FileLock;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\InMemoryOptions;

final class SettingsTest extends TestCase {

	public function test_defaults_match_the_documented_model(): void {
		$settings = ( new SettingsStore( new InMemoryOptions() ) )->load();
		self::assertSame( 'rest-server', $settings->string( 'repository.server' ), 'An own server is the first choice; BorgBase is a preset.' );
		self::assertSame( 'daily', $settings->string( 'schedule.backup.frequency' ) );
		self::assertSame( 3, $settings->int( 'schedule.backup.hour' ) );
		self::assertSame( 17, $settings->int( 'schedule.backup.minute' ) );
		self::assertSame( '2d', $settings->string( 'retention.keep.within' ) );
		self::assertSame( 20, $settings->int( 'advanced.tick_budget_seconds' ) );
		self::assertSame( 16, $settings->int( 'advanced.pack_size_mib' ) );
		self::assertSame( 24, $settings->int( 'restore.staging_expiry_hours' ), 'Staged plaintext is kept for a day unless an administrator decides otherwise.' );
		self::assertTrue( $settings->bool( 'backup.database.enabled' ) );
		self::assertFalse( $settings->bool( 'setup.completed' ) );
		self::assertSame( [], $settings->list( 'backup.excludes' ) );
		self::assertCount( count( Schema::fields() ), $settings->to_array() );
	}

	public function test_only_what_an_administrator_decides_can_be_changed_after_the_setup(): void {
		foreach ( [ 'schedule.backup.hour', 'retention.mode', 'backup.extra_roots', 'restore.staging_expiry_hours', 'notifications.email.recipients', 'advanced.cpu_throttle' ] as $path ) {
			self::assertTrue( Schema::editable( $path ), $path );
		}
		// What the setup and the jobs write: an edit would point the backups elsewhere or pass the wizard by.
		foreach ( [ 'repository.url', 'repository.rest_username', 'repository.id', 'repository.format_version', 'repository.append_only', 'setup.completed', 'retention', 'unknown.setting' ] as $path ) {
			self::assertFalse( Schema::editable( $path ), $path );
		}
		foreach ( array_keys( Schema::fields() ) as $path ) {
			self::assertSame( ! str_starts_with( $path, 'repository.' ) && ! str_starts_with( $path, 'setup.' ), Schema::editable( $path ), $path );
		}
	}

	public function test_updates_are_normalized_and_saved_in_an_autoloaded_option(): void {
		$options = new InMemoryOptions();
		$store   = new SettingsStore( $options );
		$saved   = $store->update(
			[
				'advanced.tick_budget_seconds' => '25',
				'backup.excludes'              => "*.log\n\n/tmp/cache\n*.log",
				'backup.exclude_caches'        => 'off',
				'repository.server'            => 'borgbase',
			]
		);
		self::assertSame( 25, $saved->int( 'advanced.tick_budget_seconds' ) );
		self::assertSame( [ '*.log', '/tmp/cache' ], $saved->list( 'backup.excludes' ) );
		self::assertFalse( $saved->bool( 'backup.exclude_caches' ) );
		self::assertTrue( $options->autoload[ SettingsStore::OPTION ] );
		self::assertEquals( $saved, $store->load() );
	}

	public function test_reading_an_option_leaves_the_directory_unclaimed_and_writing_claims_it_first(): void {
		$root      = TempDir::create( 'settings-lock' );
		$directory = new PrivateDirectory( $root );
		$lock      = new FileLock(
			static function () use ( $directory ): string {
				$directory->ensure();
				return $directory->path . '/state.lock';
			}
		);
		$options   = new InMemoryOptions();
		$store     = new SettingsStore( $options, [], $lock );
		try {
			$store->load();
			self::assertSame( [ '.', '..' ], scandir( $root ) );
			file_put_contents( $root . '/unrelated', 'keep' );
			try {
				$store->update( [ 'advanced.tick_budget_seconds' => 25 ] );
				self::fail( 'A change without an exclusive lock must be refused.' );
			} catch ( StorageFailed ) {
				self::assertSame( [ '.', '..', 'unrelated' ], scandir( $root ) );
				self::assertNull( $options->get( SettingsStore::OPTION ) );
			}
			unlink( $root . '/unrelated' );
			$store->update( [ 'advanced.tick_budget_seconds' => 25 ] );
			self::assertFileExists( $root . '/state.lock' );
			$directory->ensure();
			self::assertSame( 25, $store->load()->int( 'advanced.tick_budget_seconds' ) );
		} finally {
			TempDir::remove( $root );
		}
	}

	public function test_settings_that_the_options_table_refused_do_not_pass_for_saved(): void {
		$options = new InMemoryOptions();
		$store   = new SettingsStore( $options );
		$store->update( [ 'advanced.tick_budget_seconds' => 20 ] );
		// As WordPress answers when the database refuses the write: false, and nothing else.
		$options->refuses         = static fn ( string $name ): bool => SettingsStore::OPTION === $name;
		$options->refuses_quietly = true;

		try {
			$store->update( [ 'advanced.tick_budget_seconds' => 25 ] );
			self::fail( 'Whoever saves settings goes on as if they were stored.' );
		} catch ( StorageFailed ) {
			self::assertSame( 20, $store->load()->int( 'advanced.tick_budget_seconds' ) );
		}
	}

	public function test_a_settings_write_keeps_a_concurrent_change_to_retention(): void {
		$options                = new InMemoryOptions();
		$options->request_cache = true;
		$store                  = new SettingsStore( $options );
		$store->load();

		$options->values[ SettingsStore::OPTION ] = [ 'retention.mode' => 'external' ];

		$saved = $store->update( [ 'schedule.backup.hour' => 3 ] );

		self::assertSame( 'external', $saved->string( 'retention.mode' ) );
		self::assertSame( 'external', $options->values[ SettingsStore::OPTION ]['retention.mode'] );
		self::assertSame( 3, $saved->int( 'schedule.backup.hour' ) );
	}

	/**
	 * The check of a change that needs more than the schema, such as the exclude patterns
	 * against the site's directories (issue #92), sees the stored settings with the change,
	 * and a refusal saves nothing.
	 */
	public function test_a_check_sees_the_settings_with_the_change_and_its_refusal_saves_nothing(): void {
		$options = new InMemoryOptions();
		$store   = new SettingsStore( $options );
		$store->update( [ 'schedule.backup.hour' => 4 ] );

		$seen  = [];
		$saved = $store->update(
			[ 'backup.excludes' => "cache\n*.log" ],
			static function ( Settings $settings ) use ( &$seen ): void {
				$seen[] = $settings;
			}
		);
		self::assertCount( 1, $seen );
		self::assertSame( [ 'cache', '*.log' ], $seen[0]->list( 'backup.excludes' ) );
		self::assertSame( 4, $seen[0]->int( 'schedule.backup.hour' ), 'The stored settings, with the change.' );
		self::assertEquals( $saved, $seen[0] );

		try {
			$store->update(
				[ 'backup.excludes' => '/*' ],
				static function ( Settings $settings ): never {
					ValidationFailed::raise_for(
						[
							'backup.excludes' => [
								'code'    => 'exclude_too_broad',
								'pattern' => $settings->list( 'backup.excludes' )[0] ?? '',
								'folder'  => '/srv/site',
							],
						]
					);
				}
			);
			self::fail( 'The refused change was saved.' );
		} catch ( ValidationFailed $error ) {
			self::assertSame( '/*', $error->errors()['backup.excludes']['pattern'] ?? null );
		}
		self::assertSame( [ 'cache', '*.log' ], $store->load( true )->list( 'backup.excludes' ) );
		self::assertSame( [ 'cache', '*.log' ], $options->values[ SettingsStore::OPTION ]['backup.excludes'] ?? null );
	}

	public function test_durations_and_e_mail_addresses_are_normalized(): void {
		$saved = ( new SettingsStore( new InMemoryOptions() ) )->update(
			[
				'retention.keep.within'          => ' 1y6m ',
				'notifications.email.recipients' => "ops@example.com\r\n\r\nops@example.com\nbackup+site@example.org",
			]
		);
		self::assertSame( '1y6m', $saved->string( 'retention.keep.within' ) );
		self::assertSame( [ 'ops@example.com', 'backup+site@example.org' ], $saved->list( 'notifications.email.recipients' ) );
		self::assertSame( '0d12h', $saved->with( [ 'retention.keep.within' => '0d12h' ] )->string( 'retention.keep.within' ) );
	}

	/**
	 * @return iterable<string, array{string, mixed, string}>
	 */
	public static function invalid_input(): iterable {
		yield 'number too small' => [ 'advanced.tick_budget_seconds', 1, 'out_of_range' ];
		yield 'number as words' => [ 'advanced.pack_size_mib', 'sixteen', 'out_of_range' ];
		yield 'staging that expires at once' => [ 'restore.staging_expiry_hours', 0, 'out_of_range' ];
		yield 'staging kept longer than a week' => [ 'restore.staging_expiry_hours', 169, 'out_of_range' ];
		yield 'unknown choice' => [ 'repository.server', 's3', 'not_a_choice' ];
		yield 'not a boolean' => [ 'backup.exclude_caches', 'maybe', 'not_a_boolean' ];
		yield 'control characters' => [ 'repository.url', "https://a.example/\n", 'invalid_characters' ];
		yield 'invalid UTF-8' => [ 'repository.rest_username', "\xff", 'invalid_characters' ];
		yield 'unknown setting' => [ 'repository.secret', 'x', 'unknown_setting' ];
		yield 'zero duration' => [ 'retention.keep.within', '0d0h', 'invalid_duration' ];
		yield 'duration in weeks' => [ 'retention.keep.within', '2w', 'invalid_duration' ];
		yield 'empty duration' => [ 'retention.keep.within', '', 'invalid_duration' ];
		yield 'repeated unit' => [ 'retention.keep.within', '5d0d', 'invalid_duration' ];
		yield 'not an e-mail address' => [ 'notifications.email.recipients', "admin@example.com\nadmin", 'invalid_email' ];
	}

	#[DataProvider( 'invalid_input' )]
	public function test_invalid_input_is_rejected_with_a_code_and_nothing_is_saved( string $path, mixed $value, string $code ): void {
		$options = new InMemoryOptions();
		try {
			( new SettingsStore( $options ) )->update(
				[
					'advanced.keep_jobs' => 50,
					$path                => $value,
				]
			);
			self::fail( 'Expected a validation error.' );
		} catch ( ValidationFailed $e ) {
			self::assertSame( $code, $e->errors()[ $path ]['code'] );
		}
		self::assertSame( [], $options->values );
	}

	/**
	 * Stored keep-within and keep-last, their new values (null: unchanged), and the field that
	 * reports the error (null: the change is fine).
	 *
	 * @return iterable<string, array{string, int, string|null, int|null, string|null}>
	 */
	public static function retention(): iterable {
		yield 'the defaults without keep-last' => [ '2d', 2, null, 0, null ];
		yield 'an hour, but always the newest snapshot' => [ '2d', 2, '1h', null, null ];
		yield 'exactly one day in hours' => [ '2d', 2, '24h', 0, null ];
		yield 'a month' => [ '2d', 2, '1m', 0, null ];
		yield 'a day written with a zero hour' => [ '2d', 2, '1d0h', 0, null ];
		yield 'less than a day and no newest snapshot' => [ '2d', 2, '23h', 0, 'retention.keep.within' ];
		yield 'zero days and some hours' => [ '2d', 2, '0d12h', 0, 'retention.keep.within' ];
		yield 'keep-within shortened later' => [ '2d', 0, '1h', null, 'retention.keep.within' ];
		yield 'keep-last removed later' => [ '1h', 2, null, 0, 'retention.keep.last' ];
	}

	#[DataProvider( 'retention' )]
	public function test_retention_keeps_a_day_of_snapshots_or_the_newest_one( string $stored_within, int $stored_last, ?string $within, ?int $last, ?string $refused ): void {
		$options = new InMemoryOptions();
		$store   = new SettingsStore( $options );
		$store->update(
			[
				'retention.keep.within' => $stored_within,
				'retention.keep.last'   => $stored_last,
			]
		);
		$before  = $options->values;
		$changes = [];
		if ( null !== $within ) {
			$changes['retention.keep.within'] = $within;
		}
		if ( null !== $last ) {
			$changes['retention.keep.last'] = $last;
		}
		try {
			$store->update( $changes );
			self::assertNull( $refused, 'Expected a validation error.' );
		} catch ( ValidationFailed $e ) {
			self::assertSame( [ $refused => [ 'code' => 'retention_floor' ] ], $e->errors() );
			self::assertSame( $before, $options->values, 'Nothing is saved.' );
		}
	}

	public function test_a_retention_stored_below_the_floor_does_not_block_other_settings(): void {
		$options                                  = new InMemoryOptions();
		$options->values[ SettingsStore::OPTION ] = [
			'retention.keep.within' => '1h',
			'retention.keep.last'   => 0,
		];
		$saved                                    = ( new SettingsStore( $options ) )->update( [ 'schedule.backup.hour' => 4 ] );
		self::assertSame( 4, $saved->int( 'schedule.backup.hour' ) );
		self::assertFalse( Schema::retention_floor( $saved->string( 'retention.keep.within' ), $saved->int( 'retention.keep.last' ) ), 'Forget jobs refuse this policy; see MaintenanceJobTest.' );
	}

	public function test_invalid_stored_values_fall_back_to_defaults(): void {
		$settings = Settings::from_stored(
			[
				'advanced.tick_budget_seconds' => 9999,
				'repository.server'            => 'ftp',
				'schedule.backup.hour'         => 5,
			]
		);
		self::assertSame( 20, $settings->int( 'advanced.tick_budget_seconds' ) );
		self::assertSame( 'rest-server', $settings->string( 'repository.server' ) );
		self::assertSame( 5, $settings->int( 'schedule.backup.hour' ) );
	}

	public function test_constants_override_and_are_read_only(): void {
		$options = new InMemoryOptions();
		$store   = new SettingsStore( $options, [ 'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => 'https://abc123.repo.borgbase.com/' ] );
		$loaded  = $store->load();
		self::assertSame( 'https://abc123.repo.borgbase.com/', $loaded->string( 'repository.url' ) );
		self::assertTrue( $loaded->is_overridden( 'repository.url' ) );
		self::assertFalse( $loaded->is_overridden( 'repository.rest_username' ) );

		$store->update( [ 'repository.rest_username' => 'abc123' ] );
		self::assertArrayNotHasKey( 'repository.url', $options->values[ SettingsStore::OPTION ], 'Overridden values are not stored.' );

		try {
			$store->update( [ 'repository.url' => 'https://other.example/' ] );
			self::fail( 'Expected a validation error.' );
		} catch ( ValidationFailed $e ) {
			self::assertSame( 'defined_in_wp_config', $e->errors()['repository.url']['code'] );
		}
	}

	/**
	 * A constant, its value and the code of the check of its setting that refuses it.
	 *
	 * @return iterable<string, array{string, mixed, string}>
	 */
	public static function invalid_constants(): iterable {
		yield 'an address with a line break' => [ 'BACKUPS_FOR_RESTIC_REPOSITORY_URL', "https://backup.example.net/\nX-Other: 1", 'invalid_characters' ];
		yield 'an address with a NUL byte' => [ 'BACKUPS_FOR_RESTIC_REPOSITORY_URL', "https://backup.example.net/\0", 'invalid_characters' ];
		yield 'an address one byte too long' => [ 'BACKUPS_FOR_RESTIC_REPOSITORY_URL', str_pad( 'https://backup.example.net/', 2049, 'a' ), 'too_long' ];
		yield 'a user name with a tab' => [ 'BACKUPS_FOR_RESTIC_REST_USERNAME', "backup\tuser", 'invalid_characters' ];
		yield 'a user name that is no UTF-8' => [ 'BACKUPS_FOR_RESTIC_REST_USERNAME', "caf\xe9", 'invalid_characters' ];
		yield 'a user name one byte too long' => [ 'BACKUPS_FOR_RESTIC_REST_USERNAME', str_repeat( 'u', 256 ), 'too_long' ];
		yield 'a user name given as a list' => [ 'BACKUPS_FOR_RESTIC_REST_USERNAME', [ 'backup' ], 'not_text' ];
	}

	#[DataProvider( 'invalid_constants' )]
	public function test_a_constant_that_fails_the_checks_of_its_setting_still_wins_leaves_it_empty_and_is_named( string $constant, mixed $value, string $code ): void {
		$stored   = [
			'repository.url'           => 'https://stored.example.org/',
			'repository.rest_username' => 'stored',
		];
		$settings = Settings::from_stored( $stored, [ $constant => $value ] );
		$path     = (string) array_search( $constant, Schema::CONSTANTS, true );
		$other    = 'repository.url' === $path ? 'repository.rest_username' : 'repository.url';

		self::assertSame( '', $settings->string( $path ), 'Neither the constant nor the stored value.' );
		self::assertTrue( $settings->is_overridden( $path ), 'The constant still wins: the settings page cannot set it.' );
		self::assertSame( [ $constant => $code ], $settings->invalid_constants );
		self::assertSame( $stored[ $other ], $settings->string( $other ), 'The other setting is not touched.' );
		self::assertSame( [ $constant => $code ], $settings->with( [ 'schedule.backup.hour' => 4 ] )->invalid_constants, 'A change of other settings keeps the finding.' );

		try {
			$settings->refuse_invalid_constants();
			self::fail( 'Expected a refusal.' );
		} catch ( InvalidArgument $e ) {
			self::assertSame(
				[
					'code'      => 'constant_invalid',
					'constants' => $constant,
				],
				$e->context()
			);
			if ( is_string( $value ) ) {
				self::assertStringNotContainsString( $value, $e->getMessage(), 'The value may hold a password in the address.' );
			}
		}
	}

	public function test_valid_empty_and_null_constants_are_not_named(): void {
		$at_the_limits = Settings::from_stored(
			[ 'repository.rest_username' => 'stored' ],
			[
				'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => str_pad( 'https://backup.example.net/', 2048, 'a' ),
				'BACKUPS_FOR_RESTIC_REST_USERNAME'  => str_repeat( 'u', 255 ),
			]
		);
		self::assertSame( [], $at_the_limits->invalid_constants );
		self::assertSame( str_repeat( 'u', 255 ), $at_the_limits->string( 'repository.rest_username' ) );
		self::assertSame( 2048, strlen( $at_the_limits->string( 'repository.url' ) ) );
		$at_the_limits->refuse_invalid_constants();

		foreach ( [ '', null ] as $unset ) {
			$settings = Settings::from_stored(
				[ 'repository.rest_username' => 'stored' ],
				[
					'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => $unset,
					'BACKUPS_FOR_RESTIC_REST_USERNAME'  => $unset,
				]
			);
			self::assertSame( [], $settings->invalid_constants, var_export( $unset, true ) . ' counts as not defined.' );
			self::assertSame( [], $settings->overridden );
			self::assertSame( 'stored', $settings->string( 'repository.rest_username' ) );
			$settings->refuse_invalid_constants();
		}
	}

	public function test_every_constant_that_fails_its_checks_is_named(): void {
		$settings = Settings::from_stored(
			[],
			[
				'BACKUPS_FOR_RESTIC_REST_USERNAME'  => [],
				'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => "https://backup.example.net/\r",
			]
		);
		self::assertSame(
			[
				'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => 'invalid_characters',
				'BACKUPS_FOR_RESTIC_REST_USERNAME'  => 'not_text',
			],
			$settings->invalid_constants
		);
		try {
			$settings->refuse_invalid_constants();
			self::fail( 'Expected a refusal.' );
		} catch ( InvalidArgument $e ) {
			self::assertSame( 'BACKUPS_FOR_RESTIC_REPOSITORY_URL, BACKUPS_FOR_RESTIC_REST_USERNAME', $e->context()['constants'] );
		}
	}

	public function test_an_invalid_constant_still_wins_over_the_settings_page_and_is_not_stored(): void {
		$options                                  = new InMemoryOptions();
		$options->values[ SettingsStore::OPTION ] = [ 'repository.url' => 'https://stored.example.org/' ];
		$store                                    = new SettingsStore( $options, [ 'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => "https://backup.example.net/\n" ] );

		$saved = $store->update( [ 'schedule.backup.hour' => 4 ] );
		self::assertSame( [ 'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => 'invalid_characters' ], $saved->invalid_constants );
		self::assertSame( '', $saved->string( 'repository.url' ) );
		self::assertArrayNotHasKey( 'repository.url', $options->values[ SettingsStore::OPTION ], 'Neither the empty value nor the constant is stored.' );
		self::assertSame( [ 'BACKUPS_FOR_RESTIC_REPOSITORY_URL' => 'invalid_characters' ], $store->load()->invalid_constants );

		try {
			$store->update( [ 'repository.url' => 'https://other.example/' ] );
			self::fail( 'Expected a validation error.' );
		} catch ( ValidationFailed $e ) {
			self::assertSame( 'defined_in_wp_config', $e->errors()['repository.url']['code'] );
		}
	}
}
