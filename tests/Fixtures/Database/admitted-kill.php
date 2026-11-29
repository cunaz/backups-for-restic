<?php
// The admitted request of a database exchange, which the parent kills while it waits for a
// request from before maintenance. It runs one tick of the job that the parent put into
// maintenance, with the same stores and the same job clock, and says "reached waiting" at the
// first pause of its wait, which the parent's open session keeps going until it is killed.
declare( strict_types=1 );

require dirname( __DIR__, 2 ) . '/bootstrap.php';

use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Database\Restore\MysqliConnection;
use BackupsForRestic\Database\Restore\SessionDrain;
use BackupsForRestic\Jobs\Apply\DatabaseChanges;
use BackupsForRestic\Jobs\Apply\ExchangeSite;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Jobs\Runner;
use BackupsForRestic\Jobs\RunnerLock;
use BackupsForRestic\Restore\FileMaintenance;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\MysqliConnection as TestConnection;
use BackupsForRestic\Tests\Support\WordPressRoles;

[ , $database, $directory, $seconds ] = $argv;
if ( 1 !== preg_match( '/\Abfr_exchange_[a-f0-9]{12}\z/', $database ) || 1 !== preg_match( '/\A[0-9]+\z/', $seconds ) ) {
	throw new RuntimeException( 'Invalid disposable exchange fixture.' );
}
$db = TestConnection::connect( $database );
if ( null === $db ) {
	throw new RuntimeException( 'The worker database is unavailable.' );
}
$direct  = new MysqliConnection( $db->mysqli );
$clock   = new FrozenClock( (int) $seconds );
$random  = new SystemRandom();
$jobs    = new JobStore( $directory . '/jobs', new Redactor(), $random );
$said    = false;
$changes = new DatabaseChanges(
	$jobs,
	new Staging( $directory . '/restores', $jobs, $clock ),
	$clock,
	$random,
	1,
	'wp_',
	static fn (): MysqliConnection => $direct,
	static fn ( int $id ): array => 1 === $id ? [] : [ 'database_account' ],
	new FileMaintenance( $directory . '/site' ),
	static function (): void {},
	new ExchangeSite(
		'backups-for-restic/backups-for-restic.php',
		static fn (): array => [ 'manage_options', ...WordPressRoles::DATABASE ],
		static fn ( string $plugin ): bool => 'activated-later/activated-later.php' === $plugin,
		static fn ( string $path ): bool => false,
		static fn ( string $job ): bool => true,
		static fn ( Job $job ): ?bool => true,
		static fn ( Job $job, bool $requests ): ?string => 'loopback',
		static fn ( Job $job ): ?string => '1795979648.5361869335174560546875',
		static function ( ?string $key, float $since ): void {}
	),
	new SessionDrain(
		0.05,
		30.0,
		5.0,
		0.05,
		0.1,
		sleep: static function ( float $seconds ) use ( &$said ): void {
			if ( ! $said ) {
				$said = true;
				fwrite( STDOUT, "reached waiting\n" );
				fflush( STDOUT );
			}
			usleep( (int) ( $seconds * 1e6 ) );
		}
	)
);
( new Runner( $jobs, new RunnerLock( $directory . '/runner.lock' ), $changes, $clock, $random ) )->tick( 30.0 );
fwrite( STDOUT, "ended\n" );
