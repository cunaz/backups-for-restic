<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Database;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Connection\RepositoryAccess;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\MysqliConnection as RestoreConnection;
use BackupsForRestic\Database\Restore\ServerFloor;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Exception\DatabaseFailed;
use BackupsForRestic\Jobs\Apply\DatabaseReview;
use BackupsForRestic\Jobs\Apply\ExchangeSite;
use BackupsForRestic\Jobs\Backup\BackupServices;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Jobs\JobState;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\JobType;
use BackupsForRestic\Jobs\Restore\DatabasePreview;
use BackupsForRestic\Jobs\Restore\RestoreRequest;
use BackupsForRestic\Jobs\Restore\RestoreServices;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Secrets\EncryptedOptionStore;
use BackupsForRestic\Secrets\Secret;
use BackupsForRestic\Settings\SettingsStore;
use BackupsForRestic\Storage\PrivateDirectory;
use BackupsForRestic\Storage\SiteState;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\InMemoryOptions;
use BackupsForRestic\Tests\Support\InMemoryRestServer;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\ReportsOlderVersion;
use BackupsForRestic\Tests\Support\StagedDump;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * A database rehearsal and the review of a table exchange on a server older than the oldest
 * releases that they run on (ServerFloor) are refused before they write anything, with the
 * code database_server_unsupported and the version that the server reports. CI's servers are
 * all supported: there the site's connection reports MySQL 5.7.44 in place of their own version
 * (ReportsOlderVersion); on a server below the floor, such as a local MySQL 5.7.37, the
 * rehearsal's test runs against the server's own version. A real server, because what must not
 * change is real.
 */
final class ServerFloorRefusalTest extends TestCase {

	/** Where the staged dump lies in the snapshot; its manifest is one level above. */
	private const string SPOOL = '/site/spool';

	private static ?MysqliConnection $admin = null;

	private MysqliConnection $db;

	private string $database = '';

	private string $directory = '';

	private InMemoryOptions $options;

	private JobStore $jobs;

	private FrozenClock $clock;

	public static function setUpBeforeClass(): void {
		self::$admin = MysqliConnection::connect();
		if ( null === self::$admin ) {
			self::markTestSkipped( 'No MySQL or MariaDB server is reachable.' );
		}
	}

	protected function setUp(): void {
		$this->database = 'bfr_floor_' . bin2hex( random_bytes( 6 ) );
		self::$admin?->execute( 'CREATE DATABASE `' . $this->database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
		$db = MysqliConnection::connect( $this->database );
		self::assertNotNull( $db );
		$this->db        = $db;
		$this->directory = (string) realpath( TempDir::create( 'server-floor' ) );
		$this->options   = new InMemoryOptions();
		$this->clock     = new FrozenClock();
		( new PrivateDirectory( $this->directory . '/private' ) )->ensure();
		$this->jobs = new JobStore( $this->directory . '/private/jobs', new Redactor(), new SystemRandom() );
		( new SettingsStore( $this->options ) )->update(
			[
				'repository.url'  => 'https://backup.example.net:8000/site/',
				'setup.completed' => true,
			]
		);
	}

	protected function tearDown(): void {
		self::$admin?->execute( 'DROP DATABASE IF EXISTS `' . $this->database . '`' );
		TempDir::remove( $this->directory );
	}

	/**
	 * The services of a restore whose rehearsal uses the given connection.
	 *
	 * @param Connection $connection The site's connection.
	 */
	private function services( Connection $connection ): RestoreServices {
		$secrets = new EncryptedOptionStore( $this->options, new Secret( 'salts' ), new SystemRandom() );
		$access  = new RepositoryAccess( ( new SettingsStore( $this->options ) )->load(), $secrets, new InMemoryRestServer(), new SystemRandom(), 'backups-for-restic-tests' );
		return new RestoreServices(
			new BackupServices(
				( new SettingsStore( $this->options ) )->load(),
				$access,
				new PrivateDirectory( $this->directory . '/private' ),
				$this->jobs,
				new SiteState( $this->options ),
				$this->clock,
				new SystemRandom(),
				new Identity( 'example.com', 'www-data' ),
				static fn ( Job $job ): BackupPlan => new BackupPlan( [] )
			),
			static fn (): DatabasePreview => new DatabasePreview( $connection, 'wp_' )
		);
	}

	/**
	 * A restore with the rehearsal whose files are staged, as the step restoring leaves it
	 * before it binds the rehearsal.
	 */
	private function staged(): Job {
		$request = RestoreRequest::from_input( str_repeat( 'ab', 32 ), [ '/site' ], false, true );
		$job     = $this->jobs->create( JobType::Restore, 'manual', $this->clock->seconds, $request->to_data() );
		$dump    = $this->directory . '/private/restores/' . $job->id . '/files' . self::SPOOL . '/database';
		mkdir( $dump, 0700, true );
		StagedDump::write( $dump );
		file_put_contents( dirname( $dump ) . '/manifest.json', '{}' );
		$job->state = JobState::Running;
		$job->step  = 'restoring';
		return $job;
	}

	/**
	 * @return list<string> The tables of the test's database, with their engine and comment.
	 */
	private function tables(): array {
		return array_map( static fn ( array $row ): string => implode( ' ', $row ), $this->db->rows( 'SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_COMMENT AS comment FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME' ) );
	}

	/**
	 * Asserts the refusal of the floor with the version that the connection reported.
	 *
	 * @param \Closure(): mixed  $operation What is refused.
	 * @param ReportsOlderVersion $site      The connection.
	 */
	private static function refused( \Closure $operation, ReportsOlderVersion $site ): void {
		try {
			$operation();
			self::fail( 'The server below the floor was not refused.' );
		} catch ( DatabaseFailed $refused ) {
			self::assertSame( ServerFloor::UNSUPPORTED, JobError::from_throwable( $refused )->code, $refused->getMessage() );
			self::assertSame( $site->reported(), $refused->context()['server'] ?? null );
		}
		self::assertSame( [ 'SELECT VERSION() AS version LIMIT 1' ], $site->asked, 'Nothing more was asked after the version.' );
		self::assertSame( [], $site->executed, 'Nothing was carried out, not even a setting of the session.' );
	}

	public function test_a_rehearsal_below_the_floor_is_refused_before_it_binds_or_writes_anything(): void {
		$job      = $this->staged();
		$site     = new ReportsOlderVersion( new RestoreConnection( $this->db->mysqli ) );
		$services = $this->services( $site );
		$before   = $this->tables();

		self::refused( static fn () => ( $services->preview ?? self::fail( 'No preview.' ) )()->bind( $services, $job, self::SPOOL . '/manifest.json', 'https://example.com', null ), $site );

		self::assertSame( $site->reported(), $job->data['database_server'] ?? null, 'The job keeps the version for its texts.' );
		self::assertArrayNotHasKey( 'database_binding', $job->data, 'No binding that a cleanup would have to remove.' );
		self::assertSame( $before, $this->tables(), 'No table was made.' );
	}

	public function test_the_review_of_a_table_exchange_below_the_floor_is_refused_before_it_asks_anything_else(): void {
		$real = new RestoreConnection( $this->db->mysqli );
		if ( ServerFloor::read( $real )->below() ) {
			self::markTestSkipped( 'The rehearsal that the review reads needs a server at or above the floor.' );
		}
		// The rehearsal ran on a supported server; the site's connection now reports an older one.
		$job      = $this->staged();
		$services = $this->services( $real );
		$preview  = ( $services->preview ?? self::fail( 'No preview.' ) )();
		$preview->bind( $services, $job, self::SPOOL . '/manifest.json', 'https://example.com', null );
		$ticks = 0;
		while ( ! $preview->advance( $services, $job, microtime( true ) + 5 ) ) {
			self::assertLessThan( 40, ++$ticks, 'The rehearsal did not end.' );
		}
		while ( ! $preview->clean( $job, microtime( true ) + 5 ) ) {
			self::assertLessThan( 80, ++$ticks, 'The cleanup did not end.' );
		}
		$job->state       = JobState::Succeeded;
		$job->step        = 'done';
		$job->finished_at = $this->clock->seconds;
		$this->jobs->save( $job );
		$review = new DatabaseReview(
			$this->jobs,
			new Staging( $this->directory . '/private/restores', $this->jobs, $this->clock ),
			24,
			'wp_',
			new ExchangeSite(
				'backups-for-restic/backups-for-restic.php',
				static fn (): array => [ 'manage_options' ],
				static fn ( string $path ): bool => true,
				static fn ( string $path ): bool => false,
				static fn ( string $job ): bool => true,
				static fn ( Job $job ): ?bool => true,
				static fn ( Job $job, bool $requests ): ?string => 'loopback',
				static fn ( Job $job, string $key ): bool => true,
				static fn ( ?string $key, float $since ): bool => true
			)
		);
		$site   = new ReportsOlderVersion( $real );
		$before = $this->tables();

		self::refused( static fn () => $review->read( $site, $job->id, 1, [], false ), $site );

		self::assertSame( $before, $this->tables() );
	}
}
