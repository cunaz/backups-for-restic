<?php
/**
 * Repository check.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine\Check;

use BackupsForRestic\Backend\ListingFile;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\RandomSource;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\Locking;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\Restore\BlobBatch;
use BackupsForRestic\Engine\Prune\PackTable;
use BackupsForRestic\Engine\RangePlan;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Exception\PluginException;
use BackupsForRestic\Exception\RepositoryChanged;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Chunker\RabinChunker;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Support\Clock;
use BackupsForRestic\Support\Decoded;
use BackupsForRestic\Support\Throttle;
use BackupsForRestic\Support\WorkFile;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a repository the way `restic check --read-data-subset` does, in resumable ticks
 * (ADR 0022):
 *
 * 1. index: every index file decrypts and parses; each pack gets its expected size.
 * 2. packs, parse_packs, compare_packs, unindexed_packs: the listing streams to disk;
 *    bounded batches compare every indexed pack's presence and size and find unindexed ones.
 * 3. trees: every snapshot decrypts, and every tree and data blob its trees reference is
 *    indexed; every tree decrypts and parses.
 * 4. read: a random sample of packs is downloaded and verified completely: the file name is
 *    the hash of the content, the header matches the index, and every blob decrypts to the
 *    content its ID names. A pack streams in pieces of READ_PIECE bytes (a blob that is
 *    opened is never split), so memory stays bounded by the piece and the largest blob, not
 *    by the pack. Memory that is short keeps a blob from being opened, never the pack from
 *    being read: its hash and its header are always checked (verify_pack()).
 *
 * Damage becomes a finding and the check goes on; nothing is ever repaired. Errors are what
 * restic check reports as errors; warnings are its hints, such as packs that no index lists.
 * Transport errors end the tick, and the job retries. The check holds a shared lock, so
 * backups may run meanwhile, as with restic.
 *
 * A check that was paused for longer than its lock lasts takes the lock again and looks
 * whether the index files and snapshots it listed are all still there. If one is gone,
 * another client pruned or forgot in the meantime, and what the check had found may describe
 * a repository that no longer exists: it starts over, at most MAX_RESTARTS times (ADR 0030).
 * It looks once more before it ends, so that a lock lost in the last call is noticed too.
 * As in a backup, the lock comes before the index in every call, and start() only writes the
 * checkpoint with the run's number.
 */
final class CheckRun {

	public const int STATE_VERSION = 3;

	/** How often the check starts over because the repository changed while its lock did not hold. */
	public const int MAX_RESTARTS = 3;

	/** How often a run downloads the pack listing again because the stored answer was invalid. */
	public const int MAX_LISTING_RETRIES = 3;

	/** The phases in their order. */
	private const array PHASES = [ 'index', 'packs', 'parse_packs', 'compare_packs', 'unindexed_packs', 'list_snapshots', 'snapshots', 'trees', 'read', 'done' ];

	/** At most this many findings are kept with details, errors rather than warnings; all are counted. */
	public const int MAX_FINDINGS = 50;

	/** Bytes of a pack header entry without and with an uncompressed length. */
	private const int ENTRY_SIZE            = 37;
	private const int COMPRESSED_ENTRY_SIZE = 41;

	/** Bytes read from a pack at once by default; a piece holds whole blobs, so one large blob may exceed it. */
	public const int READ_PIECE = 8388608;

	/**
	 * Requests that may end while reading the same pack before the check reports the pack as
	 * unverified and goes on. A request that hits the host's time limit cannot record anything,
	 * so only a marker written before the read tells the next request what happened.
	 */
	public const int READ_ATTEMPTS = 3;

	/**
	 * The smallest size to which a piece without a blob to open is halved when the memory left
	 * takes no larger one: 32 pieces of it cover a pack of 16 MiB. A piece is shorter only where
	 * the next blob to open or the end of the pack comes first, and the two reads of the header
	 * come before all of them. PHP takes one block for the three copies of its response, as for
	 * those of any smaller piece, so a smaller piece fits nowhere that this one does not.
	 */
	public const int SMALLEST_PIECE = 524288;

	/**
	 * What the finding pack_memory says of one blob not verified, with the blobs in the header,
	 * of several, and of the only blob of a pack.
	 */
	private const array PACK_MEMORY = [
		'one'  => '1 of the %2$d blobs of the pack could not be opened in the memory that PHP has left and was not verified; the pack matches its name, and its header matches the index. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.',
		'more' => '%1$d of the %2$d blobs of the pack could not be opened in the memory that PHP has left and were not verified; the pack matches its name, and its header matches the index. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify them.',
		'only' => 'The only blob of the pack could not be opened in the memory that PHP has left and was not verified; the pack matches its name, and its header matches the index. Raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.',
	];

	/** What the finding pack_unread says when not even the smallest piece of the pack fits. */
	private const string PACK_UNREAD = 'Beyond its header, the pack could not be read at all in the memory that PHP has left: not even its smallest piece fits. It was not verified; raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.';

	/** What the finding pack_unread says when memory ran short while the pack was read. */
	private const string PACK_UNREAD_PART = 'The pack could not be read to its end in the memory that PHP has left, so it was not verified as a whole; raise PHP\'s memory limit and check again, or run restic check --read-data on another computer to verify it.';

	/** Within a call, the checkpoint is written again once it is this many seconds old. */
	private const int CHECKPOINT_SECONDS = 5;

	/**
	 * Unix time of the last checkpoint written by this object.
	 *
	 * @var int
	 */
	private int $persisted_at;

	/**
	 * Lock handling.
	 *
	 * @var Locking
	 */
	private Locking $locking;

	/**
	 * The index, loaded when a phase first needs it and never before the lock holds.
	 *
	 * @var IndexSet|null
	 */
	private ?IndexSet $index = null;

	/**
	 * Pauses for the gentle CPU mode during the current call, if any.
	 *
	 * @var Throttle|null
	 */
	private ?Throttle $throttle = null;

	/**
	 * Checkpoint fields; see persist() for the shape.
	 *
	 * @var array{pid: int, lock: string, locked_at: int, begun: bool, restarts: int, listing_retries: int, phase: string, position: int, percent: int, piece: int, seed: string, index_files: list<string>, packs: array<string, array{int, int}>, missing: array<string, true>, snapshot_names: list<string>, roots: array<string, true>, frontier: list<string>, seen: array<string, true>, sample: list<string>, findings: list<array{severity: string, code: string, object: string, message: string}>, counts: array<string, int>, stats: array<string, int>}
	 */
	private array $state;

	/**
	 * Creates the run from a state.
	 *
	 * @param Repository           $repository Repository.
	 * @param IndexCache|null      $cache      Local index cache; the index files are read from the server without one.
	 * @param string               $work_dir   Directory for the checkpoint.
	 * @param Identity             $identity   Written into lock files.
	 * @param Clock                $clock      Time source.
	 * @param array<string, mixed> $fields     Decoded checkpoint.
	 */
	private function __construct(
		private readonly Repository $repository,
		private readonly ?IndexCache $cache,
		private readonly string $work_dir,
		Identity $identity,
		private readonly Clock $clock,
		array $fields
	) {
		$packs = [];
		foreach ( is_array( $fields['packs'] ?? null ) ? $fields['packs'] : [] as $pack => $values ) {
			$values                  = is_array( $values ) ? array_values( $values ) : [];
			$packs[ (string) $pack ] = [ Decoded::int( $values[0] ?? null ), Decoded::count( $values[1] ?? null ) ];
		}
		$findings = [];
		foreach ( Decoded::arrays( $fields['findings'] ?? [] ) as $finding ) {
			$findings[] = [
				'severity' => Decoded::string( $finding['severity'] ?? null ),
				'code'     => Decoded::string( $finding['code'] ?? null ),
				'object'   => Decoded::string( $finding['object'] ?? null ),
				'message'  => Decoded::string( $finding['message'] ?? null ),
			];
		}
		$this->state = [
			'pid'             => Decoded::int( $fields['pid'] ?? null, random_int( 100000, 2147483647 ) ),
			'lock'            => Decoded::string( $fields['lock'] ?? null ),
			'locked_at'       => Decoded::int( $fields['locked_at'] ?? null ),
			'begun'           => true === ( $fields['begun'] ?? null ),
			'restarts'        => Decoded::count( $fields['restarts'] ?? null ),
			'listing_retries' => Decoded::count( $fields['listing_retries'] ?? null ),
			'phase'           => Decoded::string( $fields['phase'] ?? null, 'index' ),
			'position'        => Decoded::count( $fields['position'] ?? null ),
			'percent'         => Decoded::count( $fields['percent'] ?? null ),
			'piece'           => max( 1, Decoded::int( $fields['piece'] ?? null, self::READ_PIECE ) ),
			'seed'            => Decoded::string( $fields['seed'] ?? null ),
			'index_files'     => Decoded::strings( $fields['index_files'] ?? [] ),
			'packs'           => $packs,
			'missing'         => array_fill_keys( Decoded::strings( $fields['missing'] ?? [] ), true ),
			'snapshot_names'  => Decoded::strings( $fields['snapshot_names'] ?? [] ),
			'roots'           => array_fill_keys( Decoded::strings( $fields['roots'] ?? [] ), true ),
			'frontier'        => Decoded::strings( $fields['frontier'] ?? [] ),
			'seen'            => array_fill_keys( Decoded::strings( $fields['seen'] ?? [] ), true ),
			'sample'          => Decoded::strings( $fields['sample'] ?? [] ),
			'findings'        => $findings,
			'counts'          => self::int_map( $fields['counts'] ?? [] ),
			'stats'           => self::int_map( $fields['stats'] ?? [] ),
		];
		if ( ! in_array( $this->state['phase'], self::PHASES, true ) ) {
			FormatException::raise( 'The check checkpoint names an unknown phase.', [ 'phase' => $this->state['phase'] ] );
		}
		$this->locking      = new Locking( $repository, $identity, $clock, $this->state['pid'] );
		$this->persisted_at = $clock->now()[0];
	}

	/**
	 * Starts a check: writes the checkpoint with the run's number. Nothing is sent to the
	 * server yet; the first advance() takes the shared lock and lists the index files.
	 *
	 * @param Repository      $repository              Repository.
	 * @param string          $work_dir                Empty directory for the checkpoint.
	 * @param Identity        $identity                Written into lock files.
	 * @param Clock           $clock                   Time source.
	 * @param RandomSource    $random                  Chooses the packs to read.
	 * @param int             $read_data_subset_percent Share of packs to download and verify, 0 to 100.
	 * @param IndexCache|null $cache                   Local index cache; the index files are read from the server without one.
	 * @param int             $read_piece              Bytes to read from a pack at once (blobs are never split).
	 * @return self Run.
	 * @throws InvalidArgument If the directory already holds a check, the share is out of range or the piece is empty.
	 */
	public static function start( Repository $repository, string $work_dir, Identity $identity, Clock $clock, RandomSource $random, int $read_data_subset_percent, ?IndexCache $cache = null, int $read_piece = self::READ_PIECE ): self {
		if ( $read_data_subset_percent < 0 || $read_data_subset_percent > 100 ) {
			InvalidArgument::raise( 'The share of packs to read must be between 0 and 100.' );
		}
		if ( $read_piece < 1 ) {
			InvalidArgument::raise( 'The pieces to read must hold at least one byte.' );
		}
		if ( ! is_dir( $work_dir ) && ! mkdir( $work_dir, 0700, true ) && ! is_dir( $work_dir ) ) {
			InvalidArgument::raise( 'The working directory cannot be created.' );
		}
		if ( is_file( $work_dir . '/state.json' ) ) {
			InvalidArgument::raise( 'The working directory already holds a check.' );
		}
		$run = new self(
			$repository,
			$cache,
			$work_dir,
			$identity,
			$clock,
			[
				'percent' => $read_data_subset_percent,
				'seed'    => bin2hex( $random->bytes( 16 ) ),
				'piece'   => $read_piece,
			]
		);
		$run->persist();
		return $run;
	}

	/**
	 * Continues a check from its checkpoint. Nothing is sent to the server here either.
	 *
	 * @param Repository      $repository Repository.
	 * @param string          $work_dir   Directory with the checkpoint.
	 * @param Identity        $identity   Written into lock files.
	 * @param Clock           $clock      Time source.
	 * @param IndexCache|null $cache      Local index cache; the index files are read from the server without one.
	 * @return self Run.
	 * @throws FormatException If the checkpoint is unusable.
	 */
	public static function resume( Repository $repository, string $work_dir, Identity $identity, Clock $clock, ?IndexCache $cache = null ): self {
		$json  = is_file( $work_dir . '/state.json' ) ? file_get_contents( $work_dir . '/state.json' ) : false;
		$state = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $state ) || self::STATE_VERSION !== ( $state['version'] ?? null ) ) {
			FormatException::raise( 'The check checkpoint is missing or from another version.' );
		}
		$fields = [];
		foreach ( $state as $key => $value ) {
			$fields[ (string) $key ] = $value;
		}
		return new self( $repository, $cache, $work_dir, $identity, $clock, $fields );
	}

	/**
	 * Works until the check is finished or the deadline has passed. Each call does at least one
	 * unit of work, so a slow host still makes progress.
	 *
	 * @param float         $deadline Unix time (microtime(true)) at which to stop.
	 * @param Throttle|null $throttle Pauses for the gentle CPU mode, if any.
	 * @return bool True when finished and the lock is released.
	 * @throws RepositoryChanged If the repository changed during pauses more often than
	 *                           MAX_RESTARTS allows; nothing the check found so far is reported.
	 */
	public function advance( float $deadline, ?Throttle $throttle = null ): bool {
		if ( 'done' === $this->state['phase'] ) {
			return true;
		}
		$this->throttle = $throttle;
		$this->keep_lock();
		if ( ! $this->state['begun'] ) {
			$this->begin();
		}
		do {
			$phase = $this->state['phase'];
			$this->step();
			if ( 'done' !== $this->state['phase'] && ( $phase !== $this->state['phase'] || $this->clock->now()[0] - $this->persisted_at >= self::CHECKPOINT_SECONDS ) ) {
				// A call that fails or is killed later keeps what it has checked up to here.
				// Only finished units are recorded: a unit that fails ends the call before this.
				$this->persist();
			}
			$throttle?->pause();
			// A long call, such as one without a deadline, must not outlive its lock.
			if ( 'done' !== $this->state['phase'] && $this->locking->due( $this->state['locked_at'] ) ) {
				$this->keep_lock();
			}
		} while ( 'done' !== $this->state['phase'] && microtime( true ) < $deadline );
		$this->persist();
		return 'done' === $this->state['phase'];
	}

	/**
	 * Releases the lock and deletes the checkpoint of an abandoned check.
	 */
	public function abort(): void {
		if ( 'done' !== $this->state['phase'] ) {
			// Also without a recorded lock: a request that ended between writing a lock and
			// recording it left one that only the run's number identifies.
			$this->locking->release( '' === $this->state['lock'] ? null : Id::from_hex( $this->state['lock'] ) );
			$this->state['lock'] = '';
		}
		Files::remove_tree( $this->work_dir );
	}

	/**
	 * Progress for the dashboard.
	 *
	 * @return array{phase: string, index_files: int, packs: int, trees: int, pending_trees: int, packs_to_read: int, packs_read: int, errors: int, warnings: int} Progress.
	 */
	public function progress(): array {
		return [
			'phase'         => $this->state['phase'],
			'index_files'   => count( $this->state['index_files'] ),
			'packs'         => count( $this->state['packs'] ),
			'trees'         => count( $this->state['seen'] ),
			'pending_trees' => count( $this->state['frontier'] ),
			'packs_to_read' => count( $this->state['sample'] ),
			'packs_read'    => $this->state['stats']['packs_read'] ?? 0,
			'errors'        => $this->total( 'error' ),
			'warnings'      => $this->total( 'warning' ),
		];
	}

	/**
	 * Outcome once finished.
	 *
	 * @return array{errors: int, warnings: int, counts: array<string, int>, findings: list<array{severity: string, code: string, object: string, message: string}>, stats: array<string, int>, restarts: int} Result.
	 */
	public function result(): array {
		return [
			'errors'   => $this->total( 'error' ),
			'warnings' => $this->total( 'warning' ),
			'counts'   => $this->state['counts'],
			'findings' => $this->state['findings'],
			'stats'    => $this->state['stats'],
			'restarts' => $this->state['restarts'],
		];
	}

	/**
	 * Takes the shared lock, or refreshes it when due. A lock that is gone, or older than
	 * other clients are sure to honour, is taken again; if an index file or a snapshot the
	 * check listed is gone by then, the check starts over.
	 *
	 * @throws RepositoryChanged If the check already started over MAX_RESTARTS times.
	 */
	private function keep_lock(): void {
		$lock = $this->state['lock'];
		if ( '' !== $lock && ! $this->locking->lapsed( $this->state['locked_at'] ) && null !== $this->repository->backend()->size( ObjectType::Locks, $lock ) ) {
			if ( $this->locking->due( $this->state['locked_at'] ) ) {
				$this->state['lock']      = $this->locking->refresh( Id::from_hex( $lock ), false )->hex();
				$this->state['locked_at'] = $this->clock->now()[0];
			}
			return;
		}
		if ( ! $this->state['begun'] ) {
			$this->locking->remove_own_stale();
		}
		$fresh = $this->locking->acquire( false )->hex();
		$taken = $this->clock->now()[0];
		if ( $this->state['begun'] && ( [] !== $this->repository->missing( ObjectType::Index, $this->state['index_files'] ) || [] !== $this->repository->missing( ObjectType::Snapshots, $this->state['snapshot_names'] ) ) ) {
			if ( $this->state['restarts'] >= self::MAX_RESTARTS ) {
				RepositoryChanged::raise( 'Other clients changed the repository again and again while the check ran; the check gave up.', [ 'restarts' => $this->state['restarts'] ] );
			}
			++$this->state['restarts'];
			$this->begin();
		}
		// Recorded only now. A checkpoint that names a lock says that the check looked at what
		// it had listed when that lock was taken. A request that ends before this point leaves
		// the old lock in the checkpoint: the next request takes the lock again and looks
		// again, and the lock written here is a leftover of the run, which taking the lock
		// removes.
		$this->state['lock']      = $fresh;
		$this->state['locked_at'] = $taken;
		$this->persist();
	}

	/**
	 * Lists the index files and puts the check at its beginning; whatever an earlier attempt
	 * found is dropped.
	 */
	private function begin(): void {
		$this->index                   = null;
		$this->state['index_files']    = $this->repository->names( ObjectType::Index );
		$this->state['phase']          = 'index';
		$this->state['position']       = 0;
		$this->state['packs']          = [];
		$this->state['missing']        = [];
		$this->state['snapshot_names'] = [];
		$this->state['roots']          = [];
		$this->state['frontier']       = [];
		$this->state['seen']           = [];
		$this->state['sample']         = [];
		$this->state['findings']       = [];
		$this->state['counts']         = [];
		$this->state['stats']          = [];
		$this->state['begun']          = true;
		$marker                        = $this->work_dir . '/reading.json';
		if ( is_file( $marker ) ) {
			unlink( $marker );
		}
	}

	/**
	 * Does one unit of work of the current phase.
	 */
	private function step(): void {
		match ( $this->state['phase'] ) {
			'index'     => $this->check_index_file(),
			'packs'     => $this->check_packs(),
			'parse_packs' => $this->parse_packs(),
			'compare_packs' => $this->compare_packs(),
			'unindexed_packs' => $this->unindexed_packs(),
			'list_snapshots' => $this->list_snapshots(),
			'snapshots' => $this->check_snapshot(),
			'trees'     => $this->check_tree(),
			'read'      => $this->read_pack(),
			default     => $this->finish(),
		};
	}

	/**
	 * Reads one index file and records the expected size and blob count of its packs.
	 *
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If the file cannot be decoded in the memory left, which is no damage.
	 */
	private function check_index_file(): void {
		$name = $this->state['index_files'][ $this->state['position'] ] ?? null;
		if ( null === $name ) {
			$this->state['phase']    = 'packs';
			$this->state['position'] = 0;
			return;
		}
		try {
			$packs = $this->pack_sizes( $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ) );
		} catch ( NotFound ) {
			$this->find( 'error', 'index_unreadable', $name, 'The index file disappeared from the server.' );
			$packs = [];
		} catch ( BackendException | UnsupportedRepository | IndexTooLarge | InsufficientDecodingMemory $exception ) {
			throw $exception;
		} catch ( PluginException $exception ) {
			$this->find( 'error', 'index_unreadable', $name, $exception->getMessage() );
			$packs = [];
		}
		foreach ( $packs as $pack => $size ) {
			if ( isset( $this->state['packs'][ $pack ] ) ) {
				$this->find( 'warning', 'pack_in_several_indexes', $pack, 'The pack is listed in more than one index file.' );
				continue;
			}
			$this->state['packs'][ $pack ] = $size;
		}
		++$this->state['position'];
		$this->count( 'index_files' );
	}

	/**
	 * Collects only pack sizes and counts, not decoded blobs. A pack listed twice in one
	 * file has the combined entries of both occurrences. An invalid later entry discards
	 * the entire file, including its otherwise readable packs.
	 *
	 * @param string $json Index JSON.
	 * @return array<string, array{int, int}> Expected size and blob count by pack ID.
	 */
	private function pack_sizes( string $json ): array {
		$packs = [];
		foreach ( IndexFile::packs( $json ) as $pack => $entries ) {
			$packs[ $pack ] ??= [ 4 + Cipher::OVERHEAD, 0 ];
			foreach ( $entries as $entry ) {
				$packs[ $pack ][0] += $entry->length + ( $entry->uncompressed_length > 0 ? self::COMPRESSED_ENTRY_SIZE : self::ENTRY_SIZE );
			}
			$packs[ $pack ][1] += count( $entries );
		}
		return $packs;
	}

	/**
	 * Downloads the pack listing and prepares its disk table. This phase is checkpointed
	 * before either working file changes, so a killed download restarts with fresh cursors.
	 *
	 * @throws BackendException If the server cannot be reached.
	 */
	private function check_packs(): void {
		$this->repository->backend()->list_to_file( ObjectType::Data, $this->work_dir . '/packs.json' );
		$file  = new WorkFile( $this->work_dir . '/packs.json' );
		$bytes = $file->size();
		$file->close();
		PackTable::create( $this->work_dir . '/packs.table', $bytes );
		$this->state['position'] = 0;
		$this->state['phase']    = 'parse_packs';
	}

	/**
	 * Validates bounded batches, preserving the last occurrence of duplicate pack IDs. A stored
	 * answer that is not a listing fails at the same offset in every later call, so the
	 * checkpoint goes back to the download before the error ends this one.
	 *
	 * The caller counts only failures that follow each other, and a download that ends its
	 * call normally lies between two of these. The run therefore counts the listings it
	 * discarded itself. After MAX_LISTING_RETRIES the checkpoint stays at the failing batch:
	 * every later call fails there at once, and the caller gives up.
	 *
	 * @throws BackendException If the stored listing is invalid; the next call downloads it
	 *                          again, unless the server already answered so too often.
	 */
	private function parse_packs(): void {
		try {
			$batch = ListingFile::batch( $this->work_dir . '/packs.json', $this->state['position'] );
		} catch ( BackendException $exception ) {
			if ( $this->state['listing_retries'] < self::MAX_LISTING_RETRIES ) {
				++$this->state['listing_retries'];
				$this->state['phase']    = 'packs';
				$this->state['position'] = 0;
			}
			$this->persist();
			throw $exception;
		}
		$table = new PackTable( $this->work_dir . '/packs.table' );
		try {
			foreach ( $batch['entries'] as [ $name, $size ] ) {
				$table->put( $name, $size );
			}
		} finally {
			$table->close();
		}
		$this->state['position'] = $batch['done'] ? 0 : $batch['offset'];
		if ( $batch['done'] ) {
			$this->state['phase']           = 'compare_packs';
			$this->state['listing_retries'] = 0;
		}
	}

	/** Compares a bounded number of indexed packs with the fully validated table. */
	private function compare_packs(): void {
		$packs  = array_slice( $this->state['packs'], $this->state['position'], 256, true );
		$table  = new PackTable( $this->work_dir . '/packs.table' );
		$listed = [];
		try {
			foreach ( $packs as $pack => $values ) {
				$listed[ $pack ] = $table->size( $pack );
			}
		} finally {
			$table->close();
		}
		foreach ( $packs as $pack => [ $size ] ) {
			if ( null === $listed[ $pack ] ) {
				$this->state['missing'][ $pack ] = true;
				$this->find( 'error', 'pack_missing', $pack, 'An indexed pack is missing on the server.' );
			} elseif ( -1 !== $listed[ $pack ] && $listed[ $pack ] !== $size ) {
				$this->find( 'error', 'pack_size', $pack, sprintf( 'The pack has %d bytes; the index describes %d.', $listed[ $pack ], $size ) );
			}
		}
		$this->state['position'] += count( $packs );
		if ( $this->state['position'] >= count( $this->state['packs'] ) ) {
			$this->state['phase']    = 'unindexed_packs';
			$this->state['position'] = 0;
		}
	}

	/** Finds unindexed packs once per unique server entry, without retaining their IDs. */
	private function unindexed_packs(): void {
		$table = new PackTable( $this->work_dir . '/packs.table' );
		try {
			$batch = $table->batch( $this->state['position'] );
		} finally {
			$table->close();
		}
		foreach ( $batch['entries'] as $entry ) {
			$pack = $entry['name'];
			if ( ! isset( $this->state['packs'][ $pack ] ) ) {
				$this->find( 'warning', 'pack_unindexed', $pack, 'No index file lists the pack; restic prune removes it.' );
			}
		}
		$this->state['position'] = $batch['position'];
		if ( $batch['done'] ) {
			$this->state['phase']    = 'list_snapshots';
			$this->state['position'] = 0;
			$this->stat( 'packs', count( $this->state['packs'] ) );
		}
	}

	/** Lists the snapshots separately so a transport retry cannot count pack findings twice. */
	private function list_snapshots(): void {
		$names = array_map( 'strval', array_keys( $this->repository->backend()->list( ObjectType::Snapshots ) ) );
		sort( $names );
		$this->state['snapshot_names'] = $names;
		$this->state['roots']          = [];
		$this->state['position']       = 0;
		$this->state['phase']          = 'snapshots';
	}

	/**
	 * Reads one snapshot and queues its tree; one snapshot per unit of work, so that a site with
	 * hundreds of snapshots still advances in short ticks.
	 *
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If the snapshot cannot be decoded in the memory left, which is no damage.
	 */
	private function check_snapshot(): void {
		$name = $this->state['snapshot_names'][ $this->state['position'] ] ?? null;
		if ( null === $name ) {
			$this->state['frontier'] = array_map( 'strval', array_keys( $this->state['roots'] ) );
			$this->state['position'] = 0;
			$this->state['phase']    = 'trees';
			return;
		}
		++$this->state['position'];
		$this->count( 'snapshots' );
		try {
			$this->state['roots'][ Snapshot::from_json( $this->repository->load_unpacked( ObjectType::Snapshots, Id::from_hex( $name ) ) )->tree->hex() ] = true;
		} catch ( NotFound ) {
			$this->find( 'error', 'snapshot_unreadable', $name, 'The snapshot disappeared from the server.' );
		} catch ( BackendException | UnsupportedRepository | InsufficientDecodingMemory $exception ) {
			throw $exception;
		} catch ( PluginException $exception ) {
			$this->find( 'error', 'snapshot_unreadable', $name, $exception->getMessage() );
		}
	}

	/**
	 * Walks one tree.
	 *
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If the tree cannot be decoded in the memory left, which is no damage.
	 */
	private function check_tree(): void {
		$hex = array_pop( $this->state['frontier'] );
		if ( null === $hex ) {
			$this->choose_sample();
			return;
		}
		if ( isset( $this->state['seen'][ $hex ] ) ) {
			return;
		}
		$this->state['seen'][ $hex ] = true;
		$this->count( 'trees' );

		$index = $this->index();
		$tree  = Id::from_hex( $hex );
		if ( ! $index->has( $tree, BlobType::Tree ) ) {
			$this->find( 'error', 'blob_missing', $hex, 'A tree is missing from the index.' );
			return;
		}
		try {
			$nodes = $this->repository->load_tree( $index, $tree );
		} catch ( NotFound ) {
			// Damage, not a transport error: the pack that holds the tree is gone.
			$this->find( 'error', 'tree_unreadable', $hex, 'The pack that holds the tree is missing on the server.' );
			return;
		} catch ( BackendException | UnsupportedRepository | InsufficientDecodingMemory $exception ) {
			// Too little memory to decode the tree is no damage, and the walk cannot go on without it.
			throw $exception;
		} catch ( PluginException $exception ) {
			$this->find( 'error', 'tree_unreadable', $hex, $exception->getMessage() );
			return;
		}
		foreach ( $nodes as $node ) {
			if ( null !== $node->subtree && ! isset( $this->state['seen'][ $node->subtree->hex() ] ) ) {
				$this->state['frontier'][] = $node->subtree->hex();
			}
			foreach ( $node->content ?? [] as $blob ) {
				if ( ! $index->has( $blob, BlobType::Data ) ) {
					$this->find( 'error', 'blob_missing', $blob->hex(), 'A data blob is missing from the index.' );
				}
			}
		}
	}

	/**
	 * Chooses the packs to read: a share of the indexed packs that exist, ordered by a keyed
	 * hash, so the choice is random but stable across ticks.
	 */
	private function choose_sample(): void {
		$missing    = $this->state['missing'];
		$candidates = array_values( array_filter( array_map( 'strval', array_keys( $this->state['packs'] ) ), static fn ( string $pack ): bool => ! isset( $missing[ $pack ] ) ) );
		$wanted     = (int) ceil( count( $candidates ) * $this->state['percent'] / 100 );
		$seed       = $this->state['seed'];
		usort( $candidates, static fn ( string $a, string $b ): int => hash( 'sha256', $seed . $a ) <=> hash( 'sha256', $seed . $b ) );
		$this->state['sample']   = array_slice( $candidates, 0, $wanted );
		$this->state['position'] = 0;
		$this->state['phase']    = 'read';
	}

	/**
	 * Downloads one pack of the sample and verifies it completely. A marker written before the
	 * read counts the requests that ended during it; after READ_ATTEMPTS the pack becomes a
	 * warning instead of stopping the check for good. The checkpoint is written before the
	 * marker, so that the request after a killed one starts with the pack the marker names.
	 *
	 * @throws \Throwable Whatever reading the pack throws; the next request tries it again.
	 */
	private function read_pack(): void {
		$pack = $this->state['sample'][ $this->state['position'] ] ?? null;
		if ( null === $pack ) {
			$this->finish();
			return;
		}
		$marker   = $this->work_dir . '/reading.json';
		$previous = is_file( $marker ) ? json_decode( (string) file_get_contents( $marker ), true ) : null;
		$attempts = 1 + ( is_array( $previous ) && $pack === ( $previous['pack'] ?? null ) ? Decoded::count( $previous['attempts'] ?? null ) : 0 );
		if ( $attempts > self::READ_ATTEMPTS ) {
			$this->find( 'warning', 'pack_unverified', $pack, 'Reading the pack did not finish within a request; run restic check --read-data from another computer to verify it.' );
		} else {
			// The checkpoint names this pack before the marker does. Otherwise a request that
			// ends here is followed by one that starts at an earlier pack, replaces the marker,
			// and the attempts for this pack are never counted.
			$this->persist();
			Files::write_atomic(
				$marker,
				json_encode(
					[
						'pack'     => $pack,
						'attempts' => $attempts,
					],
					JSON_THROW_ON_ERROR
				)
			);
			try {
				$this->verify_pack( $pack );
			} catch ( \Throwable $failure ) {
				// An error, unlike a request that was killed, does not count as an attempt.
				Files::remove_tree( $marker );
				throw $failure;
			}
		}
		Files::remove_tree( $marker );
		++$this->state['position'];
	}

	/**
	 * Streams a pack in pieces and verifies it: the hash of all its bytes, its header against
	 * the index, and every blob. Findings follow restic: a pack whose content does not match its
	 * name is reported as that alone, then a header that cannot be read, then what the header
	 * and the blobs show.
	 *
	 * With a memory budget a piece is no larger than the memory left can take
	 * (RangePlan), measured before each piece. Memory keeps a blob from being
	 * opened, never the pack from being read: a blob whose opening does not fit by itself, or
	 * no longer fits once its piece has arrived beside memory that other code kept meanwhile
	 * (MemoryBudget::arrived_alone()), or whose decoding the decoder finds too large
	 * for the memory left, is read with the bytes around it and hashed, not opened. Those bytes,
	 * the rest after the blobs and a pack whose header cannot be read are read in pieces that
	 * fit, down to SMALLEST_PIECE. Only a pack whose hash and header are right reports the blobs
	 * not verified, as the warning pack_memory. When not even the smallest piece fits, the read
	 * ends there and the pack is the warning pack_unread, beside the damage that its header and
	 * the blobs read before showed. PHP gives back what it keeps for reuse only when a blob or a
	 * piece would not fit otherwise, at most once for each piece: other code may have kept memory
	 * again while the piece before arrived.
	 *
	 * @param string $pack Pack ID (hex).
	 * @throws BackendException If the server cannot be reached.
	 * @throws UnsupportedRepository If a blob is compressed and PHP lacks the zstd extension.
	 */
	private function verify_pack( string $pack ): void {
		$backend = $this->repository->backend();
		$size    = $backend->size( ObjectType::Data, $pack );
		if ( null === $size ) {
			$this->pack_missing( $pack );
			return;
		}
		$memory = $this->repository->memory();
		try {
			[ $entries, $header_error ] = $this->pack_header( $pack, $size );
			$index                      = $this->index();
			$statuses                   = [];
			foreach ( $entries as $position => $entry ) {
				$statuses[ $position ] = $this->entry_status( $index, $pack, $entry );
			}
			$context  = hash_init( 'sha256' );
			$failed   = [];
			$skipped  = [];
			$verified = 0;
			$offset   = 0;
			$next     = 0;
			$room     = PHP_INT_MAX;
			$unread   = '';
			// A piece of the next blob by itself.
			$single = new RangePlan();
			while ( $offset < $size ) {
				// PHP is asked to give back what it keeps at most once for each piece.
				$given = false;
				if ( null !== $memory ) {
					$room = $memory->measure();
				}
				$open = isset( $entries[ $next ] ) && $entries[ $next ]->offset === $offset && self::opened( $statuses, $skipped, $next );
				if ( $open && null !== $memory && $single->with( $entries[ $next ], $room ) > $room ) {
					// Only now: giving back what PHP keeps costs time in a heap of many small strings.
					$room  = $memory->measure( true );
					$given = true;
					if ( $single->with( $entries[ $next ], $room ) > $room ) {
						$skipped[ $next ] = true;
						$open             = false;
					}
				}
				if ( $open ) {
					[ $end, $last ] = self::blob_piece( $entries, $statuses, $skipped, $next, $offset, $this->state['piece'], $room );
				} else {
					$piece = null === $memory ? $this->state['piece'] : self::hash_piece( $this->state['piece'], $room );
					if ( 0 === $piece && ! $given ) {
						$given = true;
						$room  = (int) $memory?->measure( true );
						$piece = self::hash_piece( $this->state['piece'], $room );
					}
					if ( 0 === $piece ) {
						// Not damage, but what the header and the blobs read so far showed still is.
						$unread = 0 === $offset ? self::PACK_UNREAD : self::PACK_UNREAD_PART;
						break;
					}
					$end  = min( $size, $offset + $piece, self::next_opened( $entries, $statuses, $skipped, $next, $size ) );
					$last = $next;
					while ( isset( $entries[ $last ] ) && $entries[ $last ]->offset + $entries[ $last ]->length <= $end && ! self::opened( $statuses, $skipped, $last ) ) {
						++$last;
					}
				}
				$reserved = memory_get_usage( true );
				$used     = memory_get_usage();
				$bytes    = $backend->load( ObjectType::Data, $pack, $offset, $end - $offset );
				hash_update( $context, $bytes );
				if ( strlen( $bytes ) !== $end - $offset ) {
					break; // The pack changed while it was read; its hash cannot match.
				}
				// When no other code kept memory while the piece arrived, the plan holds.
				$alone = null === $memory || MemoryBudget::arrived_alone( $reserved, $used, $end - $offset );
				// The piece is let go with its last blob to be opened, which is then opened alone.
				$final = -1;
				for ( $position = $next; $position < $last; $position++ ) {
					if ( self::opened( $statuses, $skipped, $position ) ) {
						$final = $position;
					}
				}
				for ( $position = $next; $position < $last; $position++ ) {
					if ( ! $open || ! self::opened( $statuses, $skipped, $position ) ) {
						continue;
					}
					$entry = $entries[ $position ];
					if ( null !== $memory && ! $alone && ! self::still_fits( $memory, $entry, $end - $offset, $position === $final ) ) {
						$skipped[ $position ] = true;
						continue;
					}
					try {
						PackReader::open_blob( $this->repository->cipher(), $entry, MemoryBudget::slice( $bytes, $entry->offset - $offset, $entry->length, $position === $final ) );
						++$verified;
					} catch ( UnsupportedRepository $exception ) {
						throw $exception;
					} catch ( InsufficientDecodingMemory ) {
						// Not damage: decoding the blob takes more than the memory left, as for a
						// frame without a declared size and with a large window.
						$skipped[ $position ] = true;
					} catch ( PluginException $exception ) {
						$failed[ $position ] = $exception->getMessage();
					}
				}
				// Also a piece without a blob to open is gone before the next one arrives.
				unset( $bytes );
				$offset = $end;
				$next   = $last;
				$this->throttle?->pause(); // A large pack is a long unit of work.
			}
		} catch ( NotFound ) {
			$this->pack_missing( $pack );
			return;
		}
		if ( '' === $unread ) {
			$this->count( 'packs_read' );
			$this->count( 'bytes_read', $size );
			if ( hash_final( $context ) !== $pack ) {
				$this->find( 'error', 'pack_hash', $pack, 'The pack content does not match its name.' );
				return;
			}
		}
		if ( '' !== $header_error ) {
			$this->find( 'error', 'pack_header', $pack, $header_error );
			return;
		}
		$header_right = count( $entries ) === ( $this->state['packs'][ $pack ][1] ?? -1 );
		if ( ! $header_right ) {
			$this->find( 'error', 'pack_header', $pack, 'The pack header and the index list different blobs.' );
		}
		foreach ( $entries as $position => $entry ) {
			if ( 'misplaced' === $statuses[ $position ] ) {
				$header_right = false;
				$this->find( 'error', 'pack_header', $pack, 'A blob in the pack header is not indexed as the header lists it: ' . $entry->id->hex() );
			} elseif ( 'oversized' === $statuses[ $position ] ) {
				$this->find( 'error', 'blob_corrupt', $entry->id->hex(), 'The pack header gives the data blob a length that restic never writes.' );
			} elseif ( 'compressed' === $statuses[ $position ] ) {
				$this->find( 'warning', 'compressed_unverified', $pack, 'Compressed blobs cannot be verified without the zstd extension.' );
			} elseif ( isset( $failed[ $position ] ) ) {
				$this->find( 'error', 'blob_corrupt', $entry->id->hex(), $failed[ $position ] );
			}
		}
		$this->count( 'blobs_verified', $verified );
		if ( '' !== $unread ) {
			$this->find( 'warning', 'pack_unread', $pack, $unread );
		} elseif ( $header_right && [] !== $skipped ) {
			$text = match ( true ) {
				1 === count( $entries ) => self::PACK_MEMORY['only'],
				1 === count( $skipped ) => self::PACK_MEMORY['one'],
				default                 => self::PACK_MEMORY['more'],
			};
			$this->find( 'warning', 'pack_memory', $pack, sprintf( $text, count( $skipped ), count( $entries ) ) );
		}
	}

	/**
	 * Whether a header entry is to be opened: verified, and not skipped for memory.
	 *
	 * @param array<int, string> $statuses What reading each entry can tell (entry_status()).
	 * @param array<int, true>   $skipped  The entries not opened for memory.
	 * @param int                $position The entry.
	 * @return bool Whether it is opened.
	 */
	private static function opened( array $statuses, array $skipped, int $position ): bool {
		return 'verify' === ( $statuses[ $position ] ?? '' ) && ! isset( $skipped[ $position ] );
	}

	/**
	 * The size of a piece that holds no blob to open: the check's piece, READ_PIECE bytes unless
	 * a test asks for another, halved while its response does not fit into the room, down to
	 * SMALLEST_PIECE; a piece smaller than that is not halved further.
	 *
	 * @param int $limit Bytes to read at once.
	 * @param int $room  What reading a piece may take.
	 * @return int Bytes; 0 if not even the smallest piece fits.
	 */
	private static function hash_piece( int $limit, int $room ): int {
		$piece = $limit;
		while ( MemoryBudget::response( $piece, $room ) > $room ) {
			if ( $piece <= self::SMALLEST_PIECE ) {
				return 0;
			}
			$piece = max( self::SMALLEST_PIECE, intdiv( $piece, 2 ) );
		}
		return $piece;
	}

	/**
	 * Measures again, once a piece has arrived, whether opening a blob of it fits into the
	 * memory left (MemoryBudget::rest()): other code may have taken memory meanwhile.
	 *
	 * @param MemoryBudget $memory The job's budget.
	 * @param PackEntry    $entry  The blob.
	 * @param int          $piece  Bytes of the piece, which is held.
	 * @param bool         $last   Whether the blob is the piece's last one to be opened.
	 * @return bool Whether it fits.
	 */
	private static function still_fits( MemoryBudget $memory, PackEntry $entry, int $piece, bool $last ): bool {
		$room = $memory->measure();
		if ( MemoryBudget::rest( $entry, $piece, $last, $room ) <= $room ) {
			return true;
		}
		$room = $memory->measure( true );
		return MemoryBudget::rest( $entry, $piece, $last, $room ) <= $room;
	}

	/**
	 * Where the next blob to open starts, from the given entry on; the end of the pack if none.
	 *
	 * @param list<PackEntry>    $entries  Header entries in pack order.
	 * @param array<int, string> $statuses What reading each entry can tell (entry_status()).
	 * @param array<int, true>   $skipped  The entries not opened for memory.
	 * @param int                $next     First entry not read yet.
	 * @param int                $size     Size of the pack.
	 * @return int Offset.
	 */
	private static function next_opened( array $entries, array $statuses, array $skipped, int $next, int $size ): int {
		for ( $position = $next; isset( $entries[ $position ] ); $position++ ) {
			if ( self::opened( $statuses, $skipped, $position ) ) {
				return $entries[ $position ]->offset;
			}
		}
		return $size;
	}

	/**
	 * Records a sampled pack that is gone from the server.
	 *
	 * @param string $pack Pack ID (hex).
	 */
	private function pack_missing( string $pack ): void {
		$this->state['missing'][ $pack ] = true;
		$this->find( 'error', 'pack_missing', $pack, 'An indexed pack is missing on the server.' );
	}

	/**
	 * Reads and decodes the header of a pack with two ranged requests.
	 *
	 * @param string $pack Pack ID (hex).
	 * @param int    $size Size of the pack on the server.
	 * @return array{list<PackEntry>, string} Entries, and why the header is unusable (empty if it is fine).
	 * @throws BackendException If the server cannot be reached or the pack is gone.
	 */
	private function pack_header( string $pack, int $size ): array {
		if ( $size < 4 ) {
			return [ [], 'The pack is too small for a header.' ];
		}
		$backend = $this->repository->backend();
		try {
			$length  = PackReader::header_length( $backend->load( ObjectType::Data, $pack, $size - 4, 4 ), $size );
			$entries = PackReader::read_header( $this->repository->cipher(), $backend->load( ObjectType::Data, $pack, $size - 4 - $length, $length ), $size );
		} catch ( BackendException | UnsupportedRepository $exception ) {
			throw $exception;
		} catch ( PluginException $exception ) {
			return [ [], $exception->getMessage() ];
		}
		return [ $entries, '' ];
	}

	/**
	 * Decides what reading a header entry can tell: misplaced (the index does not lead to it, or
	 * lists it in this pack at another place or with another stored or content length, as restic
	 * compares the whole entry), oversized (a data blob whose stored or content length restic
	 * never writes: damage, not a blob too large for the memory left), compressed (zstd is
	 * missing), or verify.
	 *
	 * @param IndexSet  $index Index.
	 * @param string    $pack  Pack ID (hex).
	 * @param PackEntry $entry Header entry.
	 * @return string misplaced, oversized, compressed or verify.
	 */
	private function entry_status( IndexSet $index, string $pack, PackEntry $entry ): string {
		$location = $index->find( $entry->id, $entry->type );
		if ( null === $location || ( $location->pack->hex() === $pack && ( $location->entry->offset !== $entry->offset || $location->entry->length !== $entry->length || $location->entry->uncompressed_length !== $entry->uncompressed_length ) ) ) {
			return 'misplaced';
		}
		if ( BlobType::Data === $entry->type && ( $entry->uncompressed_length > RabinChunker::MAX_SIZE || $entry->length > BlobBatch::max_length( $entry ) ) ) {
			return 'oversized';
		}
		if ( $entry->uncompressed_length > 0 && ! Compression::available() ) {
			return 'compressed';
		}
		return 'verify';
	}

	/**
	 * The next piece of blobs to open: whole blobs from the next entry on, all of them to be
	 * opened, together at most $limit bytes unless a single blob is larger, and no more than
	 * $room can take beside the memory in use (RangePlan). The header lists its
	 * blobs back to back from offset 0, so the pieces of blobs and the pieces between them
	 * (verify_pack()) cover the pack exactly once.
	 *
	 * @param list<PackEntry>    $entries  Header entries in pack order.
	 * @param array<int, string> $statuses What reading each entry can tell (entry_status()).
	 * @param array<int, true>   $skipped  The entries not opened for memory.
	 * @param int                $next     First entry not read yet; it is opened and fits by itself.
	 * @param int                $offset   First byte not read yet, where that entry starts.
	 * @param int                $limit    Bytes to read at once.
	 * @param int                $room     What reading a piece may take.
	 * @return array{int, int} End of the piece (exclusive) and the first entry after it.
	 */
	private static function blob_piece( array $entries, array $statuses, array $skipped, int $next, int $offset, int $limit, int $room ): array {
		$end  = $offset;
		$last = $next;
		$plan = new RangePlan();
		while ( isset( $entries[ $last ] ) && self::opened( $statuses, $skipped, $last ) ) {
			$entry  = $entries[ $last ];
			$length = $entry->offset + $entry->length - $offset;
			if ( $last !== $next && ( $length > $limit || $plan->with( $entry, $room ) > $room ) ) {
				break;
			}
			$plan->add( $entry );
			$end = $entry->offset + $entry->length;
			++$last;
		}
		return [ $end, $last ];
	}

	/**
	 * Makes sure that the lock held to the end, then releases it. What was found while another
	 * client could remove data may describe damage that is none: if the lock was lost in this
	 * very call and something the check listed is gone, the check starts over instead of ending.
	 *
	 * @throws RepositoryChanged If the check already started over MAX_RESTARTS times.
	 */
	private function finish(): void {
		$restarts = $this->state['restarts'];
		$this->keep_lock();
		if ( $restarts !== $this->state['restarts'] ) {
			return;
		}
		if ( '' !== $this->state['lock'] ) {
			$this->locking->release( Id::from_hex( $this->state['lock'] ) );
			$this->state['lock'] = '';
		}
		$this->state['phase'] = 'done';
	}

	/**
	 * Records a finding; details only for the first MAX_FINDINGS, counts for all. When the list
	 * is full, an error takes the place of the newest warning: warnings of an early phase, such
	 * as many packs that no index lists, must not hide the damage a later phase finds.
	 *
	 * @param string $severity error or warning.
	 * @param string $code     Machine-readable kind.
	 * @param string $subject  Hex ID of the object concerned.
	 * @param string $message  Explanation.
	 */
	private function find( string $severity, string $code, string $subject, string $message ): void {
		$key                           = $severity . ':' . $code;
		$this->state['counts'][ $key ] = ( $this->state['counts'][ $key ] ?? 0 ) + 1;
		$findings                      = $this->state['findings'];
		if ( count( $findings ) >= self::MAX_FINDINGS ) {
			$newest_warning = null;
			foreach ( $findings as $position => $finding ) {
				if ( 'error' !== $finding['severity'] ) {
					$newest_warning = $position;
				}
			}
			if ( 'error' !== $severity || null === $newest_warning ) {
				return;
			}
			unset( $findings[ $newest_warning ] );
		}
		$findings[]              = [
			'severity' => $severity,
			'code'     => $code,
			'object'   => $subject,
			'message'  => $message,
		];
		$this->state['findings'] = array_values( $findings );
	}

	/**
	 * Sums the findings of one severity.
	 *
	 * @param string $severity error or warning.
	 * @return int Number of findings.
	 */
	private function total( string $severity ): int {
		$total = 0;
		foreach ( $this->state['counts'] as $key => $count ) {
			if ( str_starts_with( $key, $severity . ':' ) ) {
				$total += $count;
			}
		}
		return $total;
	}

	/**
	 * Adds to a statistic.
	 *
	 * @param string $name   Statistic.
	 * @param int    $amount Amount.
	 */
	private function count( string $name, int $amount = 1 ): void {
		$this->state['stats'][ $name ] = ( $this->state['stats'][ $name ] ?? 0 ) + $amount;
	}

	/**
	 * Sets a statistic.
	 *
	 * @param string $name  Statistic.
	 * @param int    $value Value.
	 */
	private function stat( string $name, int $value ): void {
		$this->state['stats'][ $name ] = $value;
	}

	/**
	 * Returns the index, loading it on first use: through the cache if there is one, and from
	 * the index files that can be read if the cache meets a damaged one. A damaged index file
	 * is a finding of the index phase; it must not stop the check that is to find it. A file
	 * that cannot be decoded in the memory left is no damage and stops the check.
	 *
	 * @return IndexSet Index.
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If an index file cannot be decoded in the memory left.
	 */
	private function index(): IndexSet {
		if ( null === $this->index ) {
			try {
				$this->index = null === $this->cache ? $this->readable_index() : $this->cache->load( $this->repository );
			} catch ( BackendException | UnsupportedRepository | IndexTooLarge | InsufficientDecodingMemory $exception ) {
				throw $exception;
			} catch ( PluginException ) {
				$this->index = $this->readable_index();
			}
		}
		return $this->index;
	}

	/**
	 * The index from every index file that can be read. A damaged index file is a finding of
	 * the index phase; it must not stop the rest of the check. One that cannot be decoded in the
	 * memory left is not left out, which would report its blobs as missing: it stops the check.
	 *
	 * @return IndexSet Index.
	 * @throws BackendException If the server cannot be reached.
	 * @throws InsufficientDecodingMemory If an index file cannot be decoded in the memory left.
	 */
	private function readable_index(): IndexSet {
		$index = new IndexSet();
		foreach ( array_keys( $this->repository->backend()->list( ObjectType::Index ) ) as $name ) {
			try {
				$json = $this->repository->load_unpacked( ObjectType::Index, Id::from_hex( $name ) );
				// Validate before adding anything: a late parse error must discard the whole
				// file, not leave its earlier blobs available to the tree walk.
				foreach ( IndexFile::packs( $json ) as $entries ) {
					unset( $entries );
				}
			} catch ( NotFound ) {
				continue;
			} catch ( BackendException | UnsupportedRepository | IndexTooLarge | InsufficientDecodingMemory $exception ) {
				throw $exception;
			} catch ( PluginException ) {
				continue;
			}
			foreach ( IndexFile::packs( $json ) as $pack => $entries ) {
				$index->add_pack( Id::from_hex( $pack ), $entries );
				$this->repository->memory()?->check_index();
			}
		}
		$this->repository->memory()?->check_loaded_index();
		return $index;
	}

	/**
	 * Reads a map of integers from decoded JSON.
	 *
	 * @param mixed $value Decoded value.
	 * @return array<string, int> Map.
	 */
	private static function int_map( mixed $value ): array {
		$map = [];
		foreach ( is_array( $value ) ? $value : [] as $key => $number ) {
			$map[ (string) $key ] = Decoded::int( $number );
		}
		return $map;
	}

	/**
	 * Writes the checkpoint atomically.
	 */
	private function persist(): void {
		$this->persisted_at = $this->clock->now()[0];
		$state              = $this->state;
		$state['seen']      = array_keys( $state['seen'] );
		$state['roots']     = array_keys( $state['roots'] );
		$state['missing']   = array_keys( $state['missing'] );
		Files::write_atomic( $this->work_dir . '/state.json', json_encode( [ 'version' => self::STATE_VERSION ] + $state, JSON_THROW_ON_ERROR ) );
	}
}
