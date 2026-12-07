<?php
/**
 * A site of many small files, for PackEntriesMemoryTest: what the plugin's writer makes of them
 * has to be read by the plugin's own jobs under the lowest memory limit that it supports.
 *
 * php entries.php <request.json>, where the request's mode is make, load, check or prune.
 *
 * make: writes a repository of format 1 on files: the given number of different files of 100
 * bytes in folders of 1,000, written by the plugin's writer (BlobStore) as a backup writes them,
 * with their trees and two snapshots, the first of every folder and the second of all folders but
 * the first few (left_out). Those are the first blobs that the writer stores, so that once the first
 * snapshot is forgotten, prune deletes the packs that hold only them and writes the index file that
 * lists them again with the rest. Prints the directory, the key file, the snapshots, the entries of
 * every pack and the blobs of every index file as JSON.
 *
 * load, check and prune: fills the memory with small strings up to a number of MiB reserved, as
 * WordPress holds it before a tick starts the job, then loads the index (Repository::load_index()),
 * checks the repository reading every pack, or forgets the first snapshot and prunes, with the
 * budget that a job gets from PHP's memory limit (MemoryBudget::from_ini()). Prints the outcome,
 * what the job found or did and the peak as JSON; a fatal error prints the outcome "fatal: …".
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
use BackupsForRestic\Engine\BlobStore;
use BackupsForRestic\Engine\Check\CheckRun;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Prune\PruneRun;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Jobs\JobError;
use BackupsForRestic\Tests\Support\FileBackend;
use BackupsForRestic\Tests\Support\FrozenClock;

set_time_limit( 120 );

if ( 'make' === $mode ) {
	$backend    = new FileBackend( $request['directory'] );
	$repository = Repository::initialize( $backend, 'entries password', new Identity( 'example.test' ), new SystemRandom(), new ScryptParameters( 1024, 8, 1 ) );
	$store      = new BlobStore( $repository, new IndexSet() );
	$folders    = [];
	for ( $folder = 0; $folder < intdiv( $request['files'], 1000 ); ++$folder ) {
		$nodes = [];
		for ( $file = $folder * 1000; $file < ( $folder + 1 ) * 1000; ++$file ) {
			$id      = $store->save( BlobType::Data, str_pad( 'File ' . $file . ' of the site. ', 100, '.' ) );
			$nodes[] = new Node( sprintf( 'file-%05d.txt', $file ), NodeType::File, 0644, size: 100, content: [ $id ] );
		}
		$folders[] = new Node( sprintf( 'folder-%02d', $folder ), NodeType::Dir, 0755, subtree: $store->save( BlobType::Tree, TreeCodec::encode( $nodes ) ) );
	}
	$first  = $store->save( BlobType::Tree, TreeCodec::encode( $folders ) );
	$second = $store->save( BlobType::Tree, TreeCodec::encode( array_slice( $folders, $request['left_out'] ) ) );
	$store->flush();
	$store->write_index();
	$snapshots = [
		'first'  => $repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-01-01T00:00:00Z', $first, [ '/' ] ) )->to_json() )->hex(),
		'second' => $repository->save_unpacked( ObjectType::Snapshots, ( new Snapshot( '2026-01-02T00:00:00Z', $second, [ '/' ] ) )->to_json() )->hex(),
	];
	file_put_contents( $request['directory'] . '-key.json', $repository->master_key()->to_json() );
	$packs = [];
	foreach ( $repository->names( ObjectType::Data ) as $name ) {
		$size    = (int) $backend->size( ObjectType::Data, $name );
		$length  = PackReader::header_length( $backend->load( ObjectType::Data, $name, $size - 4, 4 ), $size );
		$packs[] = count( PackReader::read_header( $repository->cipher(), $backend->load( ObjectType::Data, $name, $size - 4 - $length, $length ), $size ) );
	}
	$files = [];
	foreach ( $repository->names( ObjectType::Index ) as $name ) {
		$blobs = 0;
		foreach ( IndexFile::packs( $repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ) ) as $entries ) {
			$blobs += count( $entries );
		}
		$files[] = $blobs;
	}
	rsort( $packs );
	rsort( $files );
	echo json_encode(
		[
			'directory'   => $request['directory'],
			'key'         => $request['directory'] . '-key.json',
			'snapshots'   => $snapshots,
			'packs'       => $packs,
			'index_files' => $files,
		]
	), "\n";
	exit( 0 );
}

$result = [
	'outcome' => 'complete',
	'peak'    => null,
];
// A fatal error ends the process with the status 255 and this line.
register_shutdown_function(
	static function () use ( &$result ): void {
		$error = error_get_last();
		if ( null !== $error && E_ERROR === $error['type'] ) {
			$result['outcome'] = 'fatal: ' . $error['message'] . ' in ' . basename( $error['file'] ) . ':' . $error['line'];
			$result['peak']    = memory_get_peak_usage( true );
			echo json_encode( $result ), "\n";
		}
	}
);
$backend = new FileBackend( $request['directory'] );
if ( 'prune' === $mode ) {
	$backend->delete( ObjectType::Snapshots, $request['snapshots']['first'] );
}
// What WordPress holds before a tick starts the job: small strings, from what PHP holds now.
$ballast = [];
while ( memory_get_usage( true ) < $request['before'] * 1048576 ) {
	$ballast[] = str_repeat( 'w', 200 ) . count( $ballast );
}
gc_mem_caches();
$result['reserved'] = memory_get_usage( true );
memory_reset_peak_usage();
try {
	$repository = Repository::open( $backend, MasterKey::from_json( (string) file_get_contents( $request['key'] ) ), new SystemRandom() );
	$repository->limit_memory( MemoryBudget::from_ini( (string) ini_get( 'memory_limit' ) ) );
	if ( 'load' === $mode ) {
		$result['blobs'] = $repository->load_index()->count();
	} elseif ( 'check' === $mode ) {
		$run = CheckRun::start( $repository, $request['work'], new Identity( 'example.test' ), new FrozenClock(), new SystemRandom(), 100 );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		$result['findings'] = array_map( static fn ( array $finding ): string => $finding['severity'] . ':' . $finding['code'], $run->result()['findings'] );
		$result['verified'] = $run->result()['stats']['blobs_verified'] ?? 0;
	} else {
		$run = PruneRun::start( $repository, $request['work'], new Identity( 'example.test' ), new FrozenClock(), new SystemRandom() );
		while ( ! $run->advance( INF ) ) {
			continue;
		}
		$result['packs_deleted']       = $run->result()['packs_deleted'];
		$result['index_files_written'] = $run->result()['index_files_written'];
	}
} catch ( PluginException $error ) {
	$result['outcome'] = JobError::from_throwable( $error )->code;
}
$result['peak'] = memory_get_peak_usage( true );
echo json_encode( $result ), "\n";
