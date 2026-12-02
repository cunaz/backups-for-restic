<?php
/**
 * A check of a pack of many small blobs, for ReadMemoryTest: the header of such a pack is what a
 * check reads first, and with its entries it takes more than any of its blobs.
 *
 * php header.php <request.json>, where the request's mode is make or check.
 *
 * make: writes two repositories of format 1 on files, each with a
 * snapshot of one small file, so that a check loads the index before it reads the packs, and one
 * pack of the given number of data blobs of 100 bytes with an index file that lists it, the second
 * with that pack cut short so that its last four bytes claim a header of 6 to 10 MiB; prints their
 * directories, the key file and the header lengths as JSON.
 *
 * check: runs a check of one of them, all of its packs read, in this
 * process, with the budget that a job gets from PHP's memory limit (MemoryBudget::from_ini()). Once
 * the index is loaded and the check is about to read the packs, the memory is filled with small
 * strings up to a number of MiB reserved. Prints the outcome, the findings and the peak as JSON;
 * a fatal error prints the outcome "fatal: …".
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

$request = json_decode( (string) file_get_contents( $argv[1] ), true, 32, JSON_THROW_ON_ERROR );
$mode    = $request['mode'];
define( 'ABSPATH', $request['root'] . '/' );
require $request['root'] . '/vendor/autoload.php';

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\MasterKey;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Engine\Backup\BackupPlan;
use BackupsForRestic\Engine\Backup\BackupRun;
use BackupsForRestic\Engine\Check\CheckRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Support\Bytes;
use BackupsForRestic\Tests\Support\FileBackend;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Support\SystemClock;

set_time_limit( 60 );

if ( 'make' === $mode ) {
	$made = [];
	foreach ( [ 'sound', 'cut' ] as $kind ) {
		$directory  = $request['directory'] . '/' . $kind;
		$backend    = new FileBackend( $directory );
		$repository = Repository::initialize( $backend, 'header password', new Identity( 'example.test' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
		$site       = $request['directory'] . '/' . $kind . '-site';
		mkdir( $site . '/wp-content', 0700, true );
		file_put_contents( $site . '/wp-content/file.txt', 'A file of the snapshot.' );
		$backup = BackupRun::start( $repository, new BackupPlan( [ $site ], [] ), $request['directory'] . '/' . $kind . '-work', new Identity( 'example.test' ), new SystemClock() );
		while ( ! $backup->advance( INF ) ) {
			continue;
		}
		$cipher = $repository->cipher();
		$body       = '';
		$header     = '';
		$entries    = [];
		for ( $i = 0; $i < $request['blobs']; ++$i ) {
			$content   = random_bytes( 100 );
			$id        = Id::of( $content );
			$sealed    = $cipher->seal( $content );
			$header   .= chr( 0 ) . pack( 'V', strlen( $sealed ) ) . $id->bytes();
			$entries[] = new PackEntry( BlobType::Data, $id, strlen( $body ), strlen( $sealed ) );
			$body     .= $sealed;
		}
		$header = $cipher->seal( $header );
		$body  .= $header . pack( 'V', strlen( $header ) );
		$name   = hash( 'sha256', $body );
		$claims = strlen( $header );
		if ( 'cut' === $kind ) {
			// Cut where the last four bytes read as a header of 6 to 10 MiB, which fits the rest.
			for ( $end = strlen( $body ) - 4; $end > 4; --$end ) {
				$claims = Bytes::read_uint32_le( substr( $body, $end - 4, 4 ) );
				if ( $claims >= 6 * 1048576 && $claims <= 10 * 1048576 && $claims + 4 <= $end ) {
					break;
				}
			}
			$body = substr( $body, 0, $end );
		}
		$backend->save( ObjectType::Data, $name, $body );
		$repository->save_unpacked( ObjectType::Index, IndexFile::encode( [ $name => $entries ] ) );
		file_put_contents( $directory . '.key', $repository->master_key()->to_json() );
		$made[ $kind ] = [
			'directory' => $directory,
			'key'       => $directory . '.key',
			'pack'      => $name,
			'claims'    => $claims,
			'size'      => strlen( $body ),
		];
	}
	echo json_encode( $made ), "\n";
	exit( 0 );
}

$result = [
	'outcome'  => 'complete',
	'findings' => [],
	'verified' => 0,
	'reserved' => null,
	'peak'     => null,
];
// A fatal error ends the process with the status 255 and this line.
register_shutdown_function(
	static function () use ( &$result ): void {
		$error = error_get_last();
		if ( null !== $error && E_ERROR === $error['type'] ) {
			$result['outcome'] = 'fatal: ' . $error['message'] . ' in ' . basename( $error['file'] ) . ':' . $error['line'];
			echo json_encode( $result ), "\n";
		}
	}
);
$repository = Repository::open( new FileBackend( $request['repository'] ), MasterKey::from_json( (string) file_get_contents( $request['key'] ) ), new SystemRandom() );
$repository->limit_memory( MemoryBudget::from_ini( (string) ini_get( 'memory_limit' ) ) );
$ballast = [];
try {
	$run = CheckRun::start( $repository, $request['work'], new Identity( 'example.test' ), new FrozenClock(), new SystemRandom(), 100 );
	while ( 'read' !== $run->progress()['phase'] ) {
		$run->advance( 0.0 );
	}
	// What other code takes beside the loaded index, as WordPress and a large index do, from what
	// PHP holds once it gave back what the earlier phases left.
	gc_mem_caches();
	while ( memory_get_usage( true ) < $request['before'] * 1048576 ) {
		$ballast[] = str_repeat( 'w', 200 ) . count( $ballast );
	}
	gc_mem_caches();
	$result['reserved'] = memory_get_usage( true );
	memory_reset_peak_usage();
	while ( ! $run->advance( INF ) ) {
		// One call reads the pack; another one only finishes the check.
	}
	$result['findings'] = array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $run->result()['findings'] );
	$result['verified'] = $run->result()['stats']['blobs_verified'] ?? 0;
} catch ( PluginException $error ) {
	$result['outcome'] = JobError::from_throwable( $error )->code;
}
$result['peak'] = memory_get_peak_usage( true );
echo json_encode( $result ), "\n";
