<?php
// The admitted request of a database exchange, which the parent kills while it waits for a
// request from before maintenance. It runs one tick of the job that the parent put into
// maintenance, with the same stores and the same job clock, and says "reached waiting" at the
// first pause of its wait, which the parent's open session keeps going until it is killed.
//
// With "renewal" as its last argument it stops in its first renewal of the marker instead: it
// says "reached look" when that renewal looks at the clock, waits for a line from the parent,
// which lets the marker lapse meanwhile, then touches the marker late and says "reached touched"
// before its second reading of the clock, where it waits until it is killed.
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
$stop                                 = $argv[4] ?? 'waiting';
if ( 1 !== preg_match( '/\Abfr_exchange_[a-f0-9]{12}\z/', $database ) || 1 !== preg_match( '/\A[0-9]+\z/', $seconds ) || ! in_array( $stop, [ 'waiting', 'renewal' ], true ) ) {
	throw new RuntimeException( 'Invalid disposable exchange fixture.' );
}
$readings = 0;
$marker   = 'renewal' === $stop ? static function () use ( &$readings ): int {
	$now = time();
	++$readings;
	if ( $readings <= 2 ) {
		fwrite( STDOUT, 1 === $readings ? "reached look\n" : "reached touched\n" );
		fflush( STDOUT );
		fgets( STDIN );
	}
	return $now;
} : null;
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
	new FileMaintenance( $directory . '/site', clock: $marker ),
	static function (): void {},
	new ExchangeSite(
		'backups-for-restic/backups-for-restic.php',
		static fn (): array => [ 'manage_options', ...WordPressRoles::DATABASE ],
		static fn ( string $plugin ): bool => 'activated-later/activated-later.php' === $plugin,
		static fn ( string $path ): bool => false,
		static fn ( string $job ): bool => true,
		static fn ( Job $job ): ?bool => true,
		static fn ( Job $job, bool $requests ): ?string => 'loopback',
		static fn ( Job $job, string $key ): bool => true,
		static fn ( ?string $key, float $since ): bool => true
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
