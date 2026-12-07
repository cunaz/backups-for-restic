<?php
/**
 * Resumable selected-file restore into private staging.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine\Restore;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\Locking;
use BackupsForRestic\Engine\RangeFile;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\RepositoryChanged;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Chunker\RabinChunker;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Support\Clock;
use BackupsForRestic\Support\GoJson;
use BackupsForRestic\Support\GoQuote;
use BackupsForRestic\Support\Rfc3339;
use BackupsForRestic\Support\SystemClock;
use BackupsForRestic\Support\Throttle;

defined( 'ABSPATH' ) || exit;

/**
 * Plans before writing, preserves selected paths, and records links instead of creating them.
 * A private caller-owned target and work directory are required (ADR 0036).
 */
final class RestoreRun {

	/**
	 * The cause in the context of a RepositoryChanged for a snapshot that the repository does
	 * not hold. A caller that retries after a lost lock need not retry this.
	 */
	public const string SNAPSHOT_MISSING = 'snapshot_missing';

	/**
	 * The bytes that the free-space check keeps beyond the files for the report and the
	 * checkpoints, besides a rounding of every entry.
	 */
	private const int RESERVE = 16777216;

	/**
	 * The private file in the working directory into which a group's range of a pack is
	 * downloaded (Engine\RangeFile); it holds sealed bytes only and is removed when a request of
	 * the run ends.
	 */
	public const string RANGE_FILE = 'pack-range';

	/**
	 * Code of a restore that stopped because the file system of the staging directory takes two
	 * names of one snapshot folder for one.
	 */
	public const string NAMES_EQUATED = 'staging_names_equated';

	/**
	 * Code of a restore that stopped at an entry that a destination found before the run created
	 * it, where the folder could not be read to its end before the deadline of the tick to find
	 * whether the file system takes that name for another entry of the snapshot.
	 */
	public const string FOLDER_UNREAD = 'staging_folder_unread';

	/**
	 * Index loaded under the current lease.
	 *
	 * @var IndexSet|null
	 */
	private ?IndexSet $index = null;
	/**
	 * ID of the one cached directory.
	 *
	 * @var string|null
	 */
	private ?string $tree_id = null;

	/**
	 * Path for which the cached directory was validated.
	 *
	 * @var string|null
	 */
	private ?string $tree_dir = null;

	/**
	 * Only one decoded directory is retained.
	 *
	 * @var list<Node>
	 */
	private array $nodes = [];

	/**
	 * Repository lock owner for this run.
	 *
	 * @var Locking
	 */
	private readonly Locking $locking;

	/**
	 * Reports available space without allocating a payload-sized buffer.
	 *
	 * @var \Closure(string): (float|false)
	 */
	private readonly \Closure $free_space;

	/**
	 * The private file for the ranges this request downloads, once one is needed.
	 *
	 * @var RangeFile|null
	 */
	private ?RangeFile $range = null;

	/**
	 * The deadline of the tick that advance() runs, which bounds a reading of a staging folder
	 * for another spelling (equated()).
	 *
	 * @var float
	 */
	private float $deadline = INF;

	/**
	 * Creates an instance without contacting the repository.
	 *
	 * @param Repository                             $repository Opened repository.
	 * @param State                                  $state Checkpoint.
	 * @param Clock                                  $clock Lease clock.
	 * @param Throttle|null                          $throttle Optional CPU pacing.
	 * @param (\Closure(string): (float|false))|null $free_space Disk-space probe; disk_free_space() by default, unknown where a host disables it.
	 * @param IndexCache|null                        $cache Local index cache; the index files are read from the server without one.
	 */
	private function __construct(
		private readonly Repository $repository,
		private State $state,
		private readonly Clock $clock,
		private readonly ?Throttle $throttle,
		?\Closure $free_space,
		private readonly ?IndexCache $cache
	) {
		$this->locking = new Locking( $repository, new Identity( $state->hostname ), $clock, $state->pid );
		// PHP treats a function in disable_functions as undefined: it is looked for when the
		// space is checked, not taken as a callable here, which would end every restore.
		$this->free_space = $free_space ?? static fn ( string $path ): float|false => function_exists( 'disk_free_space' ) ? disk_free_space( $path ) : false;
		$this->verify_state();
	}

	/**
	 * Records the identity locally before taking a repository lock on the first advance().
	 *
	 * @param Repository                             $repository Opened repository.
	 * @param Id                                     $snapshot Snapshot to restore.
	 * @param string                                 $target Existing empty, private staging directory.
	 * @param string                                 $work_dir Separate private directory for checkpoints and the report.
	 * @param string|list<string>                    $selection Absolute snapshot paths, or one path for compatibility.
	 * @param Identity|null                          $identity Site identity for repository locks.
	 * @param Clock|null                             $clock Lease clock.
	 * @param Throttle|null                          $throttle Optional CPU pacing.
	 * @param (\Closure(string): (float|false))|null $free_space Disk-space probe.
	 * @param IndexCache|null                        $cache Local index cache; the index files are read from the server without one.
	 * @return self New run; no file has been restored yet.
	 * @throws InvalidArgument If restore inputs or directories are unsuitable.
	 * @throws StorageFailed With the code staging_write if the working directory cannot be created.
	 */
	public static function start( Repository $repository, Id $snapshot, string $target, string $work_dir, string|array $selection = '/', ?Identity $identity = null, ?Clock $clock = null, ?Throttle $throttle = null, ?\Closure $free_space = null, ?IndexCache $cache = null ): self {
		$selected    = new Selection( is_string( $selection ) ? [ $selection ] : $selection );
		$destination = Files::bind( $target );
		if ( ! Files::exists( $work_dir ) && ! mkdir( $work_dir, 0700, true ) ) {
			StorageFailed::raise( 'The restore working directory cannot be created.', [ 'code' => Files::WRITE_FAILED ] );
		}
		$work       = Files::bind( $work_dir );
		$target_key = Names::key( '\\' === DIRECTORY_SEPARATOR ? str_replace( '\\', '/', $destination['path'] ) : $destination['path'] );
		$work_key   = Names::key( '\\' === DIRECTORY_SEPARATOR ? str_replace( '\\', '/', $work['path'] ) : $work['path'] );
		if ( $target_key === $work_key || str_starts_with( $target_key . '/', $work_key . '/' ) || str_starts_with( $work_key . '/', $target_key . '/' ) ) {
			throw new InvalidArgument( 'Restore staging and working directories must be separate.' );
		}
		$handle = Files::lock( $work['path'] );
		try {
			Files::empty_directory( $destination['path'] );
			// A start killed while it published its first checkpoint left no run behind.
			Files::discard_unpublished( $work['path'] );
			Files::empty_directory( $work['path'], true );
			$state = new State( $repository->config()->id, $snapshot, $selected, $destination, $work, ( $identity ?? new Identity( 'backups-for-restic-restore' ) )->hostname, random_int( 1, 2147483647 ) );
			$run   = new self( $repository, $state, $clock ?? new SystemClock(), $throttle, $free_space, $cache );
			Files::persist( $state );
			return $run;
		} finally {
			Files::close( $handle );
		}
	}

	/**
	 * Reads only local state; repository data is read under the next tick's shared lock.
	 *
	 * @param Repository                             $repository Opened repository.
	 * @param string                                 $work_dir Private working directory.
	 * @param Clock|null                             $clock Lease clock.
	 * @param Throttle|null                          $throttle Optional CPU pacing.
	 * @param (\Closure(string): (float|false))|null $free_space Disk-space probe.
	 * @param IndexCache|null                        $cache Local index cache; the index files are read from the server without one.
	 * @return self Resumed run.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	public static function resume( Repository $repository, string $work_dir, ?Clock $clock = null, ?Throttle $throttle = null, ?\Closure $free_space = null, ?IndexCache $cache = null ): self {
		$work  = Files::bind( $work_dir );
		$state = Files::read( $work['path'] );
		if ( $work !== $state->work ) {
			throw new FormatException( 'The restore checkpoint belongs to another working directory.' );
		}
		return new self( $repository, $state, $clock ?? new SystemClock(), $throttle, $free_space, $cache );
	}

	/**
	 * Performs at least one resumable unit, then stops at the next boundary after the deadline.
	 *
	 * @param float $deadline Unix time (microtime(true)) at which to stop.
	 * @return bool Whether the complete selected payload has been staged.
	 * @throws InvalidArgument If restore inputs or directories are unsuitable.
	 * @throws \Throwable Preserves the original failure after releasing owned resources.
	 */
	public function advance( float $deadline ): bool {
		$this->deadline = $deadline;
		Files::verify( $this->state->work );
		$handle = Files::lock( $this->state->work['path'] );
		try {
			$this->reload();
			Files::verify( $this->state->target );
			if ( 'aborted' === $this->state->phase ) {
				throw new InvalidArgument( 'An aborted restore cannot continue.' );
			}
			if ( 'complete' === $this->state->phase ) {
				$this->release();
				$this->remove_range();
				return true;
			}
			$this->keep_lock( true );
			$this->prepare();
			$this->rewind_report();
			do {
				$this->keep_lock();
				$this->step();
				Files::persist( $this->state );
				$this->throttle?->pause();
			} while ( 'complete' !== $this->state->phase && microtime( true ) < $deadline );
			if ( 'complete' === $this->state->phase ) {
				$this->release();
			}
			$this->remove_range();
			return 'complete' === $this->state->phase;
		} catch ( \Throwable $error ) {
			try {
				$this->remove_range();
			} catch ( \Throwable ) {
				// The failure that ended the request is the one to report; the next request removes the file.
				$this->range = null;
			}
			// Keep the last committed cursors. A failed cleanup can still be retried by pid.
			try {
				$this->locking->release( null === $this->state->lock ? null : Id::from_hex( $this->state->lock ) );
			} catch ( \Throwable ) {
				// The checkpoint retains ownership; abort() retries even an unrecorded lock.
				$this->index = null;
				throw $error;
			}
			$this->index = null;
			throw $error;
		} finally {
			Files::close( $handle );
		}
	}

	/**
	 * Ends the run and releases even a lock left by a killed acquire/refresh. No index needed.
	 * The private file of the ranges goes before the lock, so that a release that fails leaves
	 * no range of sealed bytes behind.
	 *
	 * @throws \Throwable A failed abort checkpoint first, even if lock cleanup fails too; then a
	 *                    release that fails; then a removal of the private file that fails.
	 */
	public function abort(): void {
		Files::verify( $this->state->work );
		$handle = Files::lock( $this->state->work['path'] );
		try {
			$this->reload();
			$checkpoint = null;
			try {
				if ( 'complete' !== $this->state->phase ) {
					$this->state->phase = 'aborted';
					Files::persist( $this->state );
				}
			} catch ( \Throwable $error ) {
				// Preserve the failed abort checkpoint; ownership cleanup can be retried.
				$checkpoint = $error;
			}
			$removal = null;
			try {
				RangeFile::discard( $this->state->work['path'] . '/' . self::RANGE_FILE );
			} catch ( \Throwable $error ) {
				$removal = $error;
			}
			try {
				$this->release();
			} catch ( \Throwable $error ) {
				throw $checkpoint ?? $error;
			}
			if ( null !== $checkpoint ) {
				throw $checkpoint;
			}
			if ( null !== $removal ) {
				throw $removal;
			}
		} finally {
			Files::close( $handle );
		}
	}

	/**
	 * Removes the private file of the ranges this request downloaded, and a file that a killed
	 * request left in its place.
	 *
	 * @throws StorageFailed With the code RangeFile::WRITE_FAILED if it cannot be removed.
	 */
	private function remove_range(): void {
		if ( null !== $this->range ) {
			$this->range->remove();
			$this->range = null;
			return;
		}
		RangeFile::discard( $this->state->work['path'] . '/' . self::RANGE_FILE );
	}

	/**
	 * Returns committed progress and totals once planning has finished.
	 *
	 * @return array{phase: string, files: int, bytes: int, total_files: int, total_bytes: int, skipped: int} Progress.
	 */
	public function progress(): array {
		return [
			'phase'       => $this->state->phase,
			'files'       => $this->state->files,
			'bytes'       => $this->state->bytes,
			'total_files' => $this->state->planned_files,
			'total_bytes' => $this->state->planned_bytes,
			'skipped'     => $this->state->skipped,
		];
	}

	/**
	 * Whether the host did not report the free space when the plan was checked against it.
	 * The run went on then, and only its checked writes stop it if the disk is full.
	 *
	 * @return bool True if the free space was unknown.
	 */
	public function space_unknown(): bool {
		return $this->state->space_unknown;
	}

	/**
	 * Rereads state under the local lock, so an older object cannot overwrite a newer tick.
	 *
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function reload(): void {
		$latest = Files::read( $this->state->work['path'] );
		if ( $latest->pid !== $this->state->pid || $latest->hostname !== $this->state->hostname || $latest->work !== $this->state->work || $latest->target !== $this->state->target || ! $latest->snapshot->equals( $this->state->snapshot ) || $latest->selection->paths !== $this->state->selection->paths ) {
			throw new FormatException( 'The restore checkpoint identity has changed.' );
		}
		if ( $latest->lock !== $this->state->lock ) {
			$this->index   = null;
			$this->tree_id = null;
		}
		$this->state = $latest;
		$this->verify_state();
	}

	/**
	 * Rejects a checkpoint supplied to a different repository.
	 *
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function verify_state(): void {
		if ( $this->state->repository !== $this->repository->config()->id ) {
			throw new FormatException( 'The restore checkpoint belongs to another repository.' );
		}
		Files::verify( $this->state->work );
	}

	/**
	 * Keeps the lease as backups keep theirs: the server is asked once per advance() call, at
	 * its start, and before and after a refresh. In between only the clock is compared with the
	 * time the lock was taken, which costs no request per entry, blob or index file.
	 *
	 * @param bool $boundary Whether advance() starts here: the lock is probed, and a lost one may be taken again.
	 * @throws RepositoryChanged If the selected snapshot or trusted lease has been lost.
	 */
	private function keep_lock( bool $boundary = false ): void {
		$lock = $this->state->lock;
		if ( $boundary && ( null === $lock || $this->locking->lapsed( $this->state->locked_at ) || ! $this->probe( $lock ) ) ) {
			$taken = $this->clock->now()[0];
			$fresh = $this->locking->acquire( false )->hex();
			// Another client may have repacked or forgotten during the gap.
			$this->index   = null;
			$this->tree_id = null;
			$this->nodes   = [];
			// The new lock is recorded only after the snapshot was seen under it. A call that
			// ends before that leaves the old name in the checkpoint, so the next call takes a
			// lock and looks again; the unrecorded lock carries this run's number and goes
			// with the next lock taken or released.
			if ( null === $this->repository->backend()->size( ObjectType::Snapshots, $this->state->snapshot->hex() ) ) {
				RepositoryChanged::raise( 'The selected snapshot no longer exists.', [ 'cause' => self::SNAPSHOT_MISSING ] );
			}
			$found = null !== $this->repository->backend()->size( ObjectType::Locks, $fresh );
			if ( $this->locking->lapsed( $taken ) ) {
				throw new RepositoryChanged( 'A restore lock check exceeded the trusted lease.' );
			}
			$this->state->lock      = $fresh;
			$this->state->locked_at = $taken;
			Files::persist( $this->state );
			$lock = $found ? $fresh : null;
		}
		if ( null === $lock || $this->locking->lapsed( $this->state->locked_at ) ) {
			throw new RepositoryChanged( 'The restore repository lock was lost during a read; resume the run to revalidate it.' );
		}
		if ( $this->locking->due( $this->state->locked_at ) ) {
			// A refresh writes a new lock and tolerates a missing old one. If another client
			// removed the old lock, the new one would hide the gap from this call and from
			// every later one, so the snapshot and the index would never be checked again.
			// At the start of a call the lock was asked for just above.
			if ( ! $boundary && ! $this->probe( $lock ) ) {
				throw new RepositoryChanged( 'The restore repository lock was lost during a read; resume the run to revalidate it.' );
			}
			$taken                  = $this->clock->now()[0];
			$lock                   = $this->locking->refresh( Id::from_hex( $lock ), false )->hex();
			$this->state->lock      = $lock;
			$this->state->locked_at = $taken;
			Files::persist( $this->state );
			if ( $this->locking->lapsed( $taken ) ) {
				throw new RepositoryChanged( 'Refreshing the restore lock exceeded the trusted lease.' );
			}
			if ( ! $this->probe( $lock ) ) {
				throw new RepositoryChanged( 'The refreshed restore lock is missing; resume the run to revalidate it.' );
			}
		}
	}

	/**
	 * Asks the server for the lock with one request. A slow answer cannot extend the lease.
	 *
	 * @param string $lock Recorded lock name.
	 * @return bool Whether the lock file exists.
	 * @throws RepositoryChanged If the answer arrived after the trusted lease ended.
	 */
	private function probe( string $lock ): bool {
		$found = null !== $this->repository->backend()->size( ObjectType::Locks, $lock );
		if ( $found && $this->locking->lapsed( $this->state->locked_at ) ) {
			throw new RepositoryChanged( 'A restore lock check exceeded the trusted lease.' );
		}
		return $found;
	}

	/**
	 * Loads the index and root tree only after taking a lock. With a cache, only the index
	 * files that the cache does not cover are downloaded. After a lock gap keep_lock() has
	 * dropped the index, and the cache answers with what the server lists now: a cache that
	 * covers an index file that is gone, as after a prune elsewhere, is not used.
	 */
	private function prepare(): void {
		$this->index ??= null === $this->cache ? $this->repository->load_index( keep_lock: $this->keep_lock( ... ) ) : $this->cache->load( $this->repository, keep_lock: $this->keep_lock( ... ) );
		$this->keep_lock();
		if ( null === $this->state->tree ) {
			$snapshot = Snapshot::from_json( $this->repository->load_unpacked( ObjectType::Snapshots, $this->state->snapshot ) );
			$this->keep_lock();
			$this->state->tree = $snapshot->tree->hex();
			$this->reset_stack();
			if ( in_array( '/', $this->state->selection->paths, true ) ) {
				$this->state->found = [ '/' ];
			}
			Files::persist( $this->state );
		}
	}

	/** Releases ownership before clearing the checkpoint's lock reference. */
	private function release(): void {
		$this->locking->release( null === $this->state->lock ? null : Id::from_hex( $this->state->lock ) );
		$this->state->lock = null;
		$this->index       = null;
		$this->tree_id     = null;
		$this->nodes       = [];
		Files::persist( $this->state );
	}

	/**
	 * Handles one entry or finishes one directory, without an unbounded in-memory plan.
	 *
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function step(): void {
		$depth = count( $this->state->stack ) - 1;
		if ( $depth < 0 ) {
			$this->finish_pass();
			return;
		}
		$frame = $this->state->stack[ $depth ];
		$nodes = $this->tree( $frame['tree'], $frame['dir'] );
		$next  = $frame['next'];
		$count = count( $nodes );
		if ( $next > $count ) {
			throw new FormatException( 'The restore directory cursor is outside its tree.' );
		}
		// Unselected siblings need no request, so they do not get a checkpointed step each.
		while ( $next < $count && ! $this->state->selection->visits( '/' . ( '' === $frame['dir'] ? '' : $frame['dir'] . '/' ) . $nodes[ $next ]->name ) ) {
			++$next;
		}
		$this->state->stack[ $depth ]['next'] = $next;
		if ( $next === $count ) {
			if ( 'restore' === $this->state->phase && '' !== $frame['dir'] ) {
				$path = Files::destination( $this->state, $frame['dir'] );
				$this->metadata( $path, $frame['mtime'], true );
			}
			array_pop( $this->state->stack );
			return;
		}
		$node     = $nodes[ $next ];
		$relative = '' === $frame['dir'] ? $node->name : $frame['dir'] . '/' . $node->name;
		if ( 'plan' === $this->state->phase ) {
			if ( ! $this->plan_node( $node, $relative ) ) {
				return;
			}
		} else {
			if ( NodeType::File === $node->type ) {
				$this->restore_file( $node, $relative, $depth );
				return;
			}
			if ( NodeType::Dir === $node->type ) {
				$this->create_directory( $relative );
			} else {
				++$this->state->skipped;
			}
			$this->report( $relative, $node );
		}
		++$this->state->stack[ $depth ]['next'];
		if ( NodeType::Dir === $node->type ) {
			if ( null === $node->subtree || count( $this->state->stack ) >= 257 ) {
				throw new FormatException( 'A selected directory lacks a tree or exceeds the restore depth limit.' );
			}
			$this->state->stack[] = [
				'tree'  => $node->subtree->hex(),
				'dir'   => $relative,
				'next'  => 0,
				'mode'  => $node->mode,
				'mtime' => $node->mtime,
			];
		}
	}

	/**
	 * Counts a selected node and checks indexed file sizes before any payload is written.
	 *
	 * @param Node   $node Selected node.
	 * @param string $relative Original relative path.
	 * @return bool Whether this entry has been completely counted.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function plan_node( Node $node, string $relative ): bool {
		if ( '' !== $node->error ) {
			throw new FormatException( 'A selected snapshot entry records a backup error.' );
		}
		Rfc3339::parse( $node->mtime );
		$cursor  = $this->state->planning ?? [
			'path'  => $relative,
			'blob'  => 0,
			'bytes' => 0,
		];
		$content = NodeType::File === $node->type ? ( $node->content ?? [] ) : [];
		if ( $cursor['path'] !== $relative || $cursor['blob'] > count( $content ) || $cursor['bytes'] > $node->size || ( null !== $this->state->planning && NodeType::File !== $node->type ) ) {
			throw new FormatException( 'The restore planning cursor does not match its snapshot entry.' );
		}
		$end = min( count( $content ), $cursor['blob'] + BlobBatch::MAX_BLOBS );
		for ( $number = $cursor['blob']; $number < $end; ++$number ) {
			$entry = $this->current_index()->find( $content[ $number ], BlobType::Data )?->entry;
			if ( null === $entry || $entry->length < Cipher::OVERHEAD || $entry->length > BlobBatch::max_length( $entry ) || $entry->uncompressed_length > RabinChunker::MAX_SIZE ) {
				throw new FormatException( 'A selected file references an absent or oversized blob.' );
			}
			$cursor['bytes'] = self::add( $cursor['bytes'], 0 === $entry->uncompressed_length ? $entry->length - Cipher::OVERHEAD : $entry->uncompressed_length );
			$cursor['blob']  = $number + 1;
			$this->throttle?->pause();
			if ( 0 === $number % BlobBatch::MAX_BLOBS ) {
				$this->keep_lock();
			}
		}
		$this->keep_lock();
		if ( $cursor['blob'] < count( $content ) ) {
			$this->state->planning = $cursor;
			return false;
		}
		if ( NodeType::File === $node->type && $cursor['bytes'] !== $node->size ) {
			throw new FormatException( 'A selected file size does not match its indexed content.' );
		}
		// No lease callback may publish partially counted entries above this boundary.
		$this->state->planning = null;
		if ( in_array( '/' . $relative, $this->state->selection->paths, true ) ) {
			$this->state->found[] = '/' . $relative;
		}
		$this->state->planned_entries = self::add( $this->state->planned_entries, 1 );
		if ( NodeType::File === $node->type ) {
			$this->state->planned_files = self::add( $this->state->planned_files, 1 );
			$this->state->planned_bytes = self::add( $this->state->planned_bytes, $cursor['bytes'] );
		}
		return true;
	}

	/**
	 * Finishes preflight before writing; completion checks actual bytes against the plan.
	 *
	 * @throws InvalidArgument With the code restore_path_missing if a selected path is not in the snapshot.
	 * @throws StorageFailed With the code staging_space if the files are known not to fit.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function finish_pass(): void {
		if ( null !== $this->state->planning ) {
			throw new FormatException( 'The restore traversal ended with an incomplete planning cursor.' );
		}
		if ( 'plan' === $this->state->phase ) {
			if ( [] !== array_diff( $this->state->selection->paths, $this->state->found ) ) {
				InvalidArgument::raise( 'A selected path does not exist in the snapshot.', [ 'code' => 'restore_path_missing' ] );
			}
			Files::empty_directory( $this->state->target['path'] );
			// Round each entry up generously and reserve room for the report/checkpoint.
			$reserve = (float) $this->state->planned_entries * 8192 + self::RESERVE;
			$this->require_space( $this->state->target['path'], $this->state->planned_bytes + $reserve, 'The staging filesystem has too little free space for this restore.' );
			$this->require_space( $this->state->work['path'], $reserve, 'The working filesystem has too little free space for the restore report.' );
			$this->state->phase = 'restore';
			$this->reset_stack();
			return;
		}
		if ( $this->state->files !== $this->state->planned_files || $this->state->bytes !== $this->state->planned_bytes || null !== $this->state->file || null !== $this->state->creating ) {
			throw new FormatException( 'The restored payload does not match its planned totals.' );
		}
		$this->state->phase = 'complete';
	}

	/**
	 * Refuses a restore that is known not to fit. Free space that the host does not report,
	 * or reports as no number, is unknown, not too little: the run notes it and goes on, as
	 * the rest of the plugin does, and every write it makes is checked all the same.
	 *
	 * @param string $path    Directory on the filesystem in question.
	 * @param float  $needed  Bytes the restore needs there.
	 * @param string $refusal Constant message of the refusal.
	 * @throws StorageFailed With the code staging_space if less is free.
	 */
	private function require_space( string $path, float $needed, string $refusal ): void {
		$free = ( $this->free_space )( $path );
		if ( false === $free || ! is_finite( $free ) || $free < 0 ) {
			$this->state->space_unknown = true;
			return;
		}
		if ( $free < $needed ) {
			StorageFailed::raise(
				$refusal,
				[
					'code'   => 'staging_space',
					'needed' => $needed,
					'free'   => $free,
				]
			);
		}
	}

	/**
	 * Starts the next traversal from the immutable root tree.
	 *
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function reset_stack(): void {
		if ( null === $this->state->tree ) {
			throw new FormatException( 'The restore has no snapshot tree.' );
		}
		$this->state->stack = [
			[
				'tree'  => $this->state->tree,
				'dir'   => '',
				'next'  => 0,
				'mode'  => 0,
				'mtime' => Node::ZERO_TIME,
			],
		];
	}

	/**
	 * Loads and validates one directory; a different tree evicts the previous one.
	 *
	 * @param string $hex Tree ID.
	 * @param string $dir Raw parent path.
	 * @return list<Node> Validated nodes.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function tree( string $hex, string $dir ): array {
		if ( $this->tree_id === $hex && $this->tree_dir === $dir ) {
			return $this->nodes;
		}
		if ( $this->tree_id !== $hex ) {
			$this->nodes    = [];
			$this->tree_id  = null;
			$this->tree_dir = null;
			$this->nodes    = $this->repository->load_tree( $this->current_index(), Id::from_hex( $hex ) );
			$this->keep_lock();
			$this->tree_id = $hex;
		}
		$keys = [];
		foreach ( $this->nodes as $node ) {
			Names::structure( $node->name );
			$relative = '' === $dir ? $node->name : $dir . '/' . $node->name;
			if ( ! $this->state->selection->visits( '/' . $relative ) ) {
				continue;
			}
			Names::validate( $node->name );
			if ( strlen( $relative ) > 4095 || substr_count( $relative, '/' ) >= 256 ) {
				throw new FormatException( 'A selected snapshot path exceeds the restore path limit.' );
			}
			$key = Names::key( $node->name );
			if ( isset( $keys[ $key ] ) ) {
				throw new FormatException( 'Selected snapshot names collide on the destination filesystem.' );
			}
			$keys[ $key ] = true;
		}
		$this->tree_dir = $dir;
		return $this->nodes;
	}

	/**
	 * Records intent before creating a directory, allowing only that intent to be replayed.
	 *
	 * @param string $relative Raw relative destination.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 * @throws StorageFailed With the code staging_write if the directory cannot be created.
	 */
	private function create_directory( string $relative ): void {
		$path = Files::destination( $this->state, $relative );
		if ( null === $this->state->creating ) {
			if ( Files::exists( $path ) ) {
				$this->equated( $path, $relative );
				throw new FormatException( 'An unexpected entry exists at a restore destination.' );
			}
			$this->state->creating = $relative;
			Files::persist( $this->state );
		} elseif ( $this->state->creating !== $relative ) {
			throw new FormatException( 'The restore directory intent does not match its traversal.' );
		}
		if ( ! Files::exists( $path ) && ! mkdir( $path, 0700 ) ) {
			StorageFailed::raise( 'A staging directory cannot be created.', [ 'code' => Files::WRITE_FAILED ] );
		}
		if ( ( Files::stat( $path )['mode'] & 0170000 ) !== 0040000 ) {
			throw new FormatException( 'A staging directory was replaced with a link or file.' );
		}
		$this->state->creating = null;
	}

	/**
	 * Writes one bounded group and checkpoints only fully flushed, authenticated bytes.
	 *
	 * @param Node   $node File node.
	 * @param string $relative Raw relative destination.
	 * @param int    $depth Traversal frame.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function restore_file( Node $node, string $relative, int $depth ): void {
		$path   = Files::destination( $this->state, $relative );
		$cursor = $this->state->file;
		if ( null === $cursor ) {
			if ( Files::exists( $path ) ) {
				$this->equated( $path, $relative );
				throw new FormatException( 'An unexpected entry exists at a restore file destination.' );
			}
			$cursor            = [
				'path'    => $relative,
				'blob'    => 0,
				'written' => 0,
				'dev'     => null,
				'ino'     => null,
			];
			$this->state->file = $cursor;
			Files::persist( $this->state );
		}
		$committed = $cursor['written'];
		$content   = $node->content ?? [];
		if ( $cursor['path'] !== $relative || $cursor['blob'] > count( $content ) || $cursor['written'] > $node->size ) {
			throw new FormatException( 'The restore file cursor does not match its snapshot entry.' );
		}
		$handle = Files::open( $path, ! Files::exists( $path ) && null === $cursor['dev'] );
		try {
			$stat = Files::regular( $path );
			if ( null === $cursor['dev'] ) {
				if ( 0 !== $stat['size'] || 0 !== $cursor['written'] || 0 !== $cursor['blob'] ) {
					throw new FormatException( 'A new staging file has unexpected content.' );
				}
				$cursor['dev']     = $stat['dev'];
				$cursor['ino']     = $stat['ino'];
				$this->state->file = $cursor;
				Files::persist( $this->state );
			} elseif ( $stat['dev'] !== $cursor['dev'] || $stat['ino'] !== $cursor['ino'] ) {
				throw new FormatException( 'The partial restore file was replaced.' );
			}
			Files::rewind( $handle, $cursor['written'] );
			if ( $cursor['blob'] < count( $content ) ) {
				// Each blob is let go once it is written, before the next one is opened.
				BlobBatch::read(
					$this->repository,
					$this->current_index(),
					$content,
					$cursor['blob'],
					function ( int $number, string $plain ) use ( $handle, $node, &$cursor ): void {
						$this->keep_lock();
						if ( strlen( $plain ) > $node->size - $cursor['written'] ) {
							throw new FormatException( 'Restored bytes exceed the snapshot file size.' );
						}
						Files::write( $handle, $plain );
						$cursor['written'] += strlen( $plain );
						$cursor['blob']     = $number + 1;
						$this->throttle?->pause();
					},
					$this->range ??= new RangeFile( $this->state->work['path'] . '/' . self::RANGE_FILE, $this->free_space )
				);
			}
			Files::flush( $handle );
		} finally {
			Files::close( $handle );
		}
		$this->state->bytes = self::add( $this->state->bytes, $cursor['written'] - $committed );
		$this->state->file  = $cursor;
		Files::persist( $this->state );
		if ( $cursor['blob'] === count( $content ) ) {
			if ( $cursor['written'] !== $node->size ) {
				throw new FormatException( 'The restored file size differs from its snapshot entry.' );
			}
			$this->metadata( $path, $node->mtime, false );
			$this->report( $relative, $node );
			$this->state->file = null;
			++$this->state->files;
			++$this->state->stack[ $depth ]['next'];
		}
	}

	/**
	 * Stops the restore when the entry that a destination finds before the run created it is
	 * another entry of its folder, one that the run restored under a name that the file system
	 * takes for this one, as casefolding and Unicode normalization do. Names that the snapshot
	 * keeps apart are never compared in PHP: only the file system knows its rule, and its
	 * folder lists that entry under its own name (Files::alias()). The folder is read until the
	 * deadline of the tick at most: a reading that the deadline ends stops the restore with a
	 * code of its own, which neither reads on nor writes over the entry.
	 *
	 * @param string $path     Destination that exists.
	 * @param string $relative Raw relative destination.
	 * @throws StorageFailed With the code NAMES_EQUATED if the file system takes the name for
	 *                       another, or FOLDER_UNREAD if the folder could not be read to its end
	 *                       before the deadline.
	 */
	private function equated( string $path, string $relative ): void {
		$other = Files::alias( $path, $this->deadline );
		if ( false === $other ) {
			StorageFailed::raise(
				'An entry exists at the snapshot path "' . GoQuote::quote( '/' . $relative, GoQuote::OUTSIDE_ASCII ) . '" in the staging directory before the restore wrote it, and its folder could not be read to its end in this tick to find whether the file system takes that path for another of the snapshot.',
				[ 'code' => self::FOLDER_UNREAD ]
			);
		}
		if ( null === $other ) {
			return;
		}
		$slash = strrpos( $relative, '/' );
		$other = '/' . ( false === $slash ? '' : substr( $relative, 0, $slash + 1 ) ) . $other;
		StorageFailed::raise(
			'The file system of the staging directory takes the snapshot paths "' . GoQuote::quote( $other, GoQuote::OUTSIDE_ASCII ) . '" and "' . GoQuote::quote( '/' . $relative, GoQuote::OUTSIDE_ASCII ) . '" for one name.',
			[ 'code' => self::NAMES_EQUATED ]
		);
	}

	/**
	 * Staging is plaintext and owner-only: files get 0600 and directories 0700, whatever the
	 * snapshot recorded. The original mode stays in the report for the later apply step.
	 *
	 * @param string $path Verified destination.
	 * @param string $mtime Snapshot timestamp.
	 * @param bool   $directory Whether this is a directory.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 * @throws StorageFailed With the code staging_write if the mode or time cannot be set.
	 */
	private function metadata( string $path, string $mtime, bool $directory ): void {
		$stat = Files::stat( $path );
		if ( ( $stat['mode'] & 0170000 ) !== ( $directory ? 0040000 : 0100000 ) || ( ! $directory && 1 !== $stat['nlink'] ) ) {
			throw new FormatException( 'A restored entry was replaced before its metadata was applied.' );
		}
		if ( ! chmod( $path, $directory ? 0700 : 0600 ) || ! touch( $path, Rfc3339::parse( $mtime )[0] ) ) {
			StorageFailed::raise( 'Restored entry metadata cannot be applied.', [ 'code' => Files::WRITE_FAILED ] );
		}
	}

	/**
	 * Removes an uncommitted report suffix once at the beginning of a tick.
	 *
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function rewind_report(): void {
		$path = $this->state->work['path'] . '/entries.jsonl';
		if ( ! Files::exists( $path ) && 0 !== $this->state->report_bytes ) {
			throw new FormatException( 'The committed restore entry report is missing.' );
		}
		$handle = Files::open( $path, ! Files::exists( $path ) );
		try {
			Files::rewind( $handle, $this->state->report_bytes );
		} finally {
			Files::close( $handle );
		}
	}

	/**
	 * Appends bounded metadata outside the payload, with a checkpointed byte offset.
	 *
	 * @param string $relative Original path below the snapshot root.
	 * @param Node   $node Original node, including skipped link/special-file metadata.
	 */
	private function report( string $relative, Node $node ): void {
		$line   = GoJson::encode(
			[
				'path'        => GoQuote::quote( '/' . $relative ),
				'type'        => $node->type->value,
				'mode'        => $node->mode,
				'mtime'       => $node->mtime,
				'size'        => $node->size,
				'link_target' => GoQuote::quote( $node->link_target ),
			]
		) . "\n";
		$handle = Files::open( $this->state->work['path'] . '/entries.jsonl' );
		try {
			Files::rewind( $handle, $this->state->report_bytes );
			Files::write( $handle, $line );
			Files::flush( $handle );
		} finally {
			Files::close( $handle );
		}
		$this->state->report_bytes = self::add( $this->state->report_bytes, strlen( $line ) );
	}

	/**
	 * Returns the index only after prepare() acquired and checked the lease.
	 *
	 * @return IndexSet Current index.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private function current_index(): IndexSet {
		if ( null === $this->index ) {
			throw new FormatException( 'The restore has no index under its current lock.' );
		}
		return $this->index;
	}

	/**
	 * Prevents an untrusted total from overflowing into a float.
	 *
	 * @param int $left Current nonnegative total.
	 * @param int $right Nonnegative addition.
	 * @return int Sum.
	 * @throws FormatException If checkpoint data or local restore I/O is invalid.
	 */
	private static function add( int $left, int $right ): int {
		if ( $right < 0 || $left > PHP_INT_MAX - $right ) {
			throw new FormatException( 'The restore exceeds the supported counter range.' );
		}
		return $left + $right;
	}
}
