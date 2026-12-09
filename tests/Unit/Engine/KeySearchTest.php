<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\MasterKey;
use BackupsForRestic\Crypto\Scrypt;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\KeyUnlock;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\WrongPassword;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\KeyFile;
use BackupsForRestic\Secrets\Secret;
use BackupsForRestic\Tests\Support\CountingBackend;
use BackupsForRestic\Tests\Support\HookedBackend;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Which key files a password is tried on, in both unlocks, KeyUnlock across ticks and
 * Repository::unlock() in one call (#95): the first 20 that the server lists, in its order, as
 * restic tries them; a key file that the plugin cannot use is skipped and counted, and where
 * none opens, the refusal says what the search met. Most key files here are as cheap as scrypt
 * allows (N = 16, r = 1, p = 1), so that twenty of them take no time, and a derivation of
 * them ends before the first look at the deadline, which comes after 64 steps.
 */
final class KeySearchTest extends TestCase {

	private const string PASSWORD = 'key search password';

	/** @var list<string> */
	private array $cleanup = [];

	protected function tearDown(): void {
		foreach ( $this->cleanup as $path ) {
			TempDir::remove( $path );
		}
	}

	/**
	 * Key files that the plugin cannot use.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function unusable(): iterable {
		foreach ( [ 'n beyond', 'r beyond', 'p beyond', 'table beyond', 'not json', 'no salt', 'short salt', 'invalid n', 'another kdf' ] as $kind ) {
			yield $kind => [ $kind ];
		}
	}

	#[DataProvider( 'unusable' )]
	public function test_a_key_file_that_the_plugin_cannot_use_is_skipped_for_the_next_one( string $kind ): void {
		[ $backend, $repository ] = self::repository( [ $kind, 'open' ] );
		foreach ( $this->both_ways( $backend ) as $way => $end ) {
			self::assertInstanceOf( MasterKey::class, $end, $way . ': ' . ( $end instanceof \Throwable ? $end->getMessage() : '' ) );
			self::assertSame( $repository->master_key()->to_json(), $end->to_json() );
		}
		self::assertSame( [ 'keys' => 4 ], $backend->loads, 'Each way read each key file once.' );
	}

	public function test_where_no_key_file_opens_the_refusal_counts_what_the_search_met(): void {
		[ $backend ] = self::repository( [ 'other', 'n beyond', 'not json', 'other', 'table beyond', 'another kdf' ] );
		foreach ( $this->both_ways( $backend ) as $end ) {
			self::assertInstanceOf( WrongPassword::class, $end );
			self::assertSame( 'No key file that the plugin can use accepts the password (key files: 6 listed, 2 tried, 2 with scrypt parameters beyond what the plugin computes, 2 damaged).', $end->getMessage() );
			self::assertSame(
				[
					'code'    => 'keys_untried',
					'listed'  => 6,
					'wrong'   => 2,
					'beyond'  => 2,
					'damaged' => 2,
				],
				$end->context()
			);
		}

		// A single key file of a kind is counted, and makes the refusal one of key files untried.
		$single = [
			'n beyond' => 'No key file that the plugin can use accepts the password (key files: 2 listed, 1 tried, 1 with scrypt parameters beyond what the plugin computes).',
			'not json' => 'No key file that the plugin can use accepts the password (key files: 2 listed, 1 tried, 1 damaged).',
		];
		foreach ( $single as $kind => $message ) {
			[ $backend ] = self::repository( [ 'other', $kind ] );
			foreach ( $this->both_ways( $backend ) as $way => $end ) {
				self::assertInstanceOf( WrongPassword::class, $end, $way );
				self::assertSame( $message, $end->getMessage(), $way );
				self::assertSame( 'keys_untried', $end->context()['code'] ?? null, $way );
			}
		}
	}

	public function test_a_password_that_opens_no_key_file_is_wrong_and_the_refusal_counts_the_key_files(): void {
		[ $backend ] = self::repository( [ 'other', 'other', 'other' ] );
		foreach ( $this->both_ways( $backend ) as $end ) {
			self::assertInstanceOf( WrongPassword::class, $end );
			self::assertSame( 'No key in the repository accepts the password (key files: 3 listed, 3 tried).', $end->getMessage() );
			self::assertSame(
				[
					'listed'  => 3,
					'wrong'   => 3,
					'beyond'  => 0,
					'damaged' => 0,
				],
				$end->context()
			);
		}
		// The repository of one key, as most are.
		[ $single ] = self::repository( [ 'other' ] );
		foreach ( $this->both_ways( $single ) as $end ) {
			self::assertInstanceOf( WrongPassword::class, $end );
			self::assertSame( 'No key in the repository accepts the password (key files: 1 listed, 1 tried).', $end->getMessage() );
		}
		[ $empty ] = self::repository( [] );
		foreach ( $this->both_ways( $empty ) as $end ) {
			self::assertInstanceOf( WrongPassword::class, $end );
			self::assertSame( 'No key in the repository accepts the password (the server lists no key files).', $end->getMessage() );
		}
	}

	public function test_the_first_20_key_files_that_the_server_lists_are_tried_and_no_more(): void {
		[ $backend, $repository ] = self::repository( [ ...array_fill( 0, 19, 'other' ), 'open' ] );
		foreach ( $this->both_ways( $backend ) as $end ) {
			self::assertInstanceOf( MasterKey::class, $end );
			self::assertSame( $repository->master_key()->to_json(), $end->to_json() );
		}

		// Twenty key files are all tried; where none opens, the password is wrong and none is unread.
		[ $backend ] = self::repository( array_fill( 0, 20, 'other' ) );
		foreach ( $this->both_ways( $backend ) as $end ) {
			self::assertInstanceOf( WrongPassword::class, $end );
			self::assertSame( 'No key in the repository accepts the password (key files: 20 listed, 20 tried).', $end->getMessage() );
			self::assertArrayNotHasKey( 'code', $end->context() );
		}

		[ $backend ] = self::repository( [ ...array_fill( 0, 20, 'other' ), 'open' ] );
		foreach ( $this->both_ways( $backend ) as $end ) {
			self::assertInstanceOf( WrongPassword::class, $end );
			self::assertSame( 'None of the first 20 key files that the server lists accepts the password (key files: 21 listed, 20 tried, 1 not read).', $end->getMessage() );
			self::assertSame( 'too_many_keys', $end->context()['code'] ?? null );
		}
		self::assertSame( [ 'keys' => 40 ], $backend->loads, 'Each way read the first 20 key files, and not the 21st.' );

		// A key file that is skipped counts toward the 20, as every key file that restic lists does.
		[ $backend ] = self::repository( [ ...array_fill( 0, 20, 'not json' ), 'open' ] );
		foreach ( $this->both_ways( $backend ) as $end ) {
			self::assertInstanceOf( WrongPassword::class, $end );
			self::assertSame( 'None of the first 20 key files that the server lists accepts the password (key files: 21 listed, 0 tried, 20 damaged, 1 not read).', $end->getMessage() );
		}
	}

	/**
	 * The state is saved after each key file: where the request for a key file fails, the next
	 * run goes on at that key file with what the search met before it, and reads no key file
	 * before it again.
	 */
	public function test_a_search_that_a_failed_request_ended_goes_on_with_what_it_met(): void {
		[ $backend ] = self::repository( [ 'not json', 'other', 'other' ] );
		$names       = array_keys( $backend->list( ObjectType::Keys ) );
		$failed      = false;
		$hooked      = new HookedBackend(
			$backend,
			static function ( string $method, ?ObjectType $type, string $name ) use ( $names, &$failed ): void {
				if ( 'load' === $method && $names[2] === $name && ! $failed ) {
					$failed = true;
					throw new BackendException( 'The server answered 503.' );
				}
			}
		);
		$directory   = $this->directory();
		try {
			( new KeyUnlock( $hooked, new Secret( self::PASSWORD ), $directory, new SystemRandom() ) )->run( INF );
			self::fail( 'The failed request did not end the run.' );
		} catch ( BackendException $error ) {
			// A job's tick ends here, and the job tries again.
			self::assertSame( 'The server answered 503.', $error->getMessage() );
		}
		self::assertTrue( $failed );
		self::assertSame( 2 / 3, $this->unlock( $backend, $directory )->progress(), 'Two of the three key files are done.' );
		$backend->loads = [];
		try {
			$this->unlock( $backend, $directory )->run( INF );
			self::fail( 'A wrong password opened a key file.' );
		} catch ( WrongPassword $refusal ) {
			self::assertSame( 'No key file that the plugin can use accepts the password (key files: 3 listed, 2 tried, 1 damaged).', $refusal->getMessage() );
		}
		self::assertSame( [ 'keys' => 1 ], $backend->loads, 'Only the key file whose request failed was read again.' );
		self::assertDirectoryDoesNotExist( $directory );
	}

	public function test_a_state_saved_before_the_bound_goes_on_from_its_checkpoint(): void {
		[ $backend, $repository ] = self::repository( [ 'other', 'other', 'slow' ] );
		$directory                = $this->directory();
		self::assertNull( $this->unlock( $backend, $directory )->run( 0.0 ) );
		$state = self::old_state( $directory );
		self::assertSame( 2, $state['index'] );
		$saved = $this->unlock( $backend, $directory )->progress();
		self::assertGreaterThan( 2 / 3, $saved );

		// The derivation goes on where the checkpoint left it, and only its key file is read again.
		$backend->loads = [];
		self::assertNull( $this->unlock( $backend, $directory )->run( 0.0 ) );
		self::assertGreaterThan( $saved, $this->unlock( $backend, $directory )->progress() );
		$master = $this->unlock( $backend, $directory )->run( INF );
		self::assertSame( $repository->master_key()->to_json(), $master?->to_json() );
		self::assertSame( [ 'keys' => 2 ], $backend->loads );
		self::assertDirectoryDoesNotExist( $directory );
	}

	public function test_a_state_saved_before_the_bound_counts_the_key_files_before_its_index_as_tried(): void {
		[ $backend ] = self::repository( [ 'other', 'slow', 'other' ] );
		$directory   = $this->directory();
		self::assertNull( $this->unlock( $backend, $directory, 'wrong' )->run( 0.0 ) );
		self::assertSame( 1, self::old_state( $directory )['index'] );
		try {
			$this->unlock( $backend, $directory, 'wrong' )->run( INF );
			self::fail( 'A wrong password opened a key file.' );
		} catch ( WrongPassword $refusal ) {
			self::assertSame( 'No key in the repository accepts the password (key files: 3 listed, 3 tried).', $refusal->getMessage() );
		}
		self::assertDirectoryDoesNotExist( $directory );
	}

	public function test_a_state_saved_before_the_bound_is_searched_within_it(): void {
		$kinds        = array_fill( 0, 25, 'other' );
		$kinds[22]    = 'open';
		[ $backend ]  = self::repository( $kinds );
		$names        = array_keys( $backend->list( ObjectType::Keys ) );
		$unread       = 'None of the first 20 key files that the server lists accepts the password (key files: 25 listed, 20 tried, 5 not read).';
		$loads_by_end = [];
		foreach ( [ 22, 3 ] as $index ) {
			// As an unlock saved it before the bound: every name listed, and the index of the next key file.
			$directory = $this->directory();
			mkdir( $directory, 0700, true );
			file_put_contents(
				$directory . '/state.json',
				(string) json_encode(
					[
						'keys'       => $names,
						'index'      => $index,
						'checkpoint' => [],
						'progress'   => 0.0,
					]
				)
			);
			$backend->loads = [];
			try {
				$this->unlock( $backend, $directory )->run( INF );
				self::fail( 'The search went on past the first 20 key files.' );
			} catch ( WrongPassword $refusal ) {
				self::assertSame( $unread, $refusal->getMessage(), (string) $index );
			}
			$loads_by_end[ $index ] = $backend->loads['keys'] ?? 0;
			self::assertDirectoryDoesNotExist( $directory );
		}
		self::assertSame(
			[
				22 => 0,
				3  => 17,
			],
			$loads_by_end
		);
	}

	/**
	 * A state that names its key files and holds no index, which no version writes, goes on
	 * from the first key file that it names.
	 */
	public function test_a_state_without_an_index_starts_at_its_first_key_file(): void {
		[ $backend, $repository ] = self::repository( [ 'open', 'other' ] );
		$directory                = $this->directory();
		mkdir( $directory, 0700, true );
		file_put_contents( $directory . '/state.json', (string) json_encode( [ 'keys' => array_keys( $backend->list( ObjectType::Keys ) ) ] ) );
		$master = $this->unlock( $backend, $directory )->run( INF );
		self::assertSame( $repository->master_key()->to_json(), $master?->to_json() );
		self::assertSame( [ 'keys' => 1 ], $backend->loads );
	}

	public function test_progress_counts_the_key_files_that_are_tried(): void {
		$kinds       = array_fill( 0, 25, 'other' );
		$kinds[5]    = 'slow';
		[ $backend ] = self::repository( $kinds );
		$directory   = $this->directory();
		self::assertNull( $this->unlock( $backend, $directory )->run( 0.0 ) );
		$progress = $this->unlock( $backend, $directory )->progress();
		self::assertGreaterThan( 5 / 20, $progress );
		self::assertLessThan( 6 / 20, $progress );
	}

	/**
	 * A try keeps the table of its key file in a file, and in memory only scrypt's blocks: three
	 * tries of key files whose tables are 1 MiB each stay far below one table (18,480 bytes on
	 * PHP 8.3). Its own process, so that what earlier tests left does not count, and measured in
	 * a second unlock, so that loading the classes does not count either.
	 */
	#[RunInSeparateProcess]
	public function test_a_try_keeps_the_table_of_its_key_file_out_of_memory(): void {
		[ $backend, $repository ] = self::repository( [] );
		$parameters               = new ScryptParameters( 1024, 8, 1 );
		foreach ( [ 'another password 1', 'another password 2', self::PASSWORD ] as $password ) {
			$json = self::key( $repository, $password, $parameters );
			$backend->save( ObjectType::Keys, Id::of( $json )->hex(), $json );
		}
		$directory = $this->directory();
		self::assertNotNull( $this->unlock( $backend, $directory )->run( INF ) );
		$unlock = $this->unlock( $backend, $directory );
		gc_collect_cycles();
		memory_reset_peak_usage();
		$before = memory_get_usage();
		$master = $unlock->run( INF );
		$peak   = memory_get_peak_usage() - $before;
		self::assertSame( $repository->master_key()->to_json(), $master?->to_json() );
		self::assertSame( [ 'keys' => 6 ], $backend->loads );
		self::assertLessThan( intdiv( $parameters->table_bytes(), 16 ), $peak );
	}

	/**
	 * A repository whose server lists the given key files in the given order.
	 *
	 * @param list<string> $keys Per key file: 'open' (the password opens it), 'slow' (the
	 *                           password opens it, with N = 1024, so that a deadline that has
	 *                           passed stops its derivation), 'other' (another password), and
	 *                           key files that cannot be tried: 'n beyond', 'r beyond',
	 *                           'p beyond', 'table beyond' (parameters beyond what the plugin
	 *                           computes), 'not json', 'no salt', 'short salt', 'invalid n',
	 *                           'another kdf' (damaged).
	 * @return array{CountingBackend, Repository} The backend and the repository.
	 */
	private static function repository( array $keys ): array {
		$backend    = new CountingBackend();
		$repository = Repository::initialize( $backend, 'initial password', new Identity( 'example.com' ), new SystemRandom(), new ScryptParameters( 16, 1, 1 ) );
		foreach ( array_keys( $backend->list( ObjectType::Keys ) ) as $name ) {
			$backend->delete( ObjectType::Keys, $name );
		}
		foreach ( $keys as $i => $kind ) {
			$opens = in_array( $kind, [ 'open', 'slow' ], true );
			$made  = self::key( $repository, $opens ? self::PASSWORD : 'another password ' . $i, new ScryptParameters( 'slow' === $kind ? 1024 : 16, 1, 1 ) );
			$json  = $made;
			$json  = match ( $kind ) {
				'open', 'slow', 'other' => $json,
				'n beyond'              => str_replace( '"N":16,', '"N":2097152,', $json ),
				'r beyond'              => str_replace( '"r":1,', '"r":33,', $json ),
				'p beyond'              => str_replace( '"p":1,', '"p":17,', $json ),
				// 2^20 · 128 · 9 bytes, above the largest table, each parameter within its own limit.
				'table beyond'          => str_replace( [ '"N":16,', '"r":1,' ], [ '"N":1048576,', '"r":9,' ], $json ),
				'not json'              => substr( $json, 0, -1 ),
				'no salt'               => (string) preg_replace( '/"salt":"[^"]*",/', '', $json ),
				'short salt'            => (string) preg_replace( '/"salt":"[^"]*"/', '"salt":"' . base64_encode( str_repeat( 's', 32 ) ) . '"', $json ),
				'invalid n'             => str_replace( '"N":16,', '"N":24,', $json ),
				'another kdf'           => str_replace( '"kdf":"scrypt"', '"kdf":"argon2id"', $json ),
			};
			self::assertSame( in_array( $kind, [ 'open', 'slow', 'other' ], true ), $made === $json, $kind );
			$backend->save( ObjectType::Keys, Id::of( $json )->hex(), $json );
		}
		self::assertCount( count( $keys ), $backend->list( ObjectType::Keys ), 'Every key file is listed once.' );
		$backend->loads = [];
		return [ $backend, $repository ];
	}

	/**
	 * A key file for a password.
	 *
	 * @param Repository       $repository Repository whose master key the key file holds.
	 * @param string           $password   Password.
	 * @param ScryptParameters $parameters Parameters of the derivation.
	 * @return string The key file.
	 */
	private static function key( Repository $repository, string $password, ScryptParameters $parameters ): string {
		$random = new SystemRandom();
		$salt   = $random->bytes( KeyFile::SALT_LENGTH );
		$user   = MasterKey::from_kdf_output( Scrypt::derive( $password, $salt, $parameters ) );
		return KeyFile::create( $repository->master_key(), $user, $salt, $parameters, $random, '2026-12-07T12:00:00Z', 'test', 'example.com' )->to_json();
	}

	/**
	 * Unlocks with a password both ways, in one call and across ticks, each until it ends.
	 *
	 * @return array<string, MasterKey|WrongPassword> What each way ended with.
	 */
	private function both_ways( CountingBackend $backend ): array {
		$ends = [];
		try {
			$ends['in one call'] = Repository::unlock( $backend, self::PASSWORD, new SystemRandom() );
		} catch ( WrongPassword $refusal ) {
			$ends['in one call'] = $refusal;
		}
		$directory = $this->directory();
		try {
			$ends['across ticks'] = $this->unlock( $backend, $directory )->run( INF );
		} catch ( WrongPassword $refusal ) {
			$ends['across ticks'] = $refusal;
		}
		self::assertDirectoryDoesNotExist( $directory );
		return $ends;
	}

	/**
	 * A resumable unlock in a directory.
	 */
	private function unlock( CountingBackend $backend, string $directory, string $password = self::PASSWORD ): KeyUnlock {
		return new KeyUnlock( $backend, new Secret( $password ), $directory, new SystemRandom() );
	}

	/**
	 * A directory for an unlock, which the unlock creates.
	 */
	private function directory(): string {
		return ( $this->cleanup[] = TempDir::create( 'key-search' ) ) . '/unlock';
	}

	/**
	 * Rewrites the saved state as an unlock saved it before the search had its bound and its
	 * counts: the names of the key files listed, the index of the one being derived, its
	 * checkpoint and its progress.
	 *
	 * @return array<string, mixed> The state.
	 */
	private static function old_state( string $directory ): array {
		$state = json_decode( (string) file_get_contents( $directory . '/state.json' ), true );
		self::assertIsArray( $state );
		unset( $state['listed'], $state['wrong'], $state['beyond'], $state['damaged'] );
		self::assertSame( [ 'keys', 'index', 'checkpoint', 'progress' ], array_keys( $state ) );
		self::assertNotSame( [], $state['checkpoint'] );
		file_put_contents( $directory . '/state.json', (string) json_encode( $state ) );
		return $state;
	}
}
