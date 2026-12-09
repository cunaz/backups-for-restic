<?php
/**
 * Read-only snapshot browsing under a repository lock.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine\Snapshot;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Engine\Identity;
use BackupsForRestic\Engine\IndexCache;
use BackupsForRestic\Engine\Locking;
use BackupsForRestic\Engine\Repository;
use BackupsForRestic\Engine\TreeCache;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\LockConflict;
use BackupsForRestic\Exception\ManifestNotLocated;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Exception\UnreadableManifest;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\NodeType;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Support\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * Every public read takes a fresh shared lock before metadata, index or tree access and
 * releases it even on failure. An index is loaded lazily and discarded when the lock ends.
 */
final class Reader {

	/** Maximum directories inspected when an old snapshot has no manifest locator. */
	private const int MANIFEST_SEARCH_LIMIT = 4096;

	/**
	 * Default time one request may spend on that search. Each directory can cost a request to
	 * the server, and a request the web server ends cannot release its lock. Loading the index
	 * is not counted: every call loads it again, so a load as long as this time would let each
	 * call read one directory only.
	 */
	public const int MANIFEST_SEARCH_SECONDS = 5;

	/**
	 * Index valid only during the current locked operation.
	 *
	 * @var IndexSet|null
	 */
	private ?IndexSet $index = null;

	/**
	 * Checks continuity and refreshes the current shared lock.
	 *
	 * @var (\Closure(): void)|null
	 */
	private ?\Closure $keep_lock = null;

	/**
	 * Seconds the current locked operation spent loading the index.
	 *
	 * @var float
	 */
	private float $index_seconds = 0.0;

	/**
	 * Opens a reader. Cache directories must belong to this repository's private directory.
	 *
	 * @param Repository      $repository Open repository.
	 * @param Identity        $identity   Identity for the short-lived shared lock.
	 * @param Clock           $clock      Lock time source.
	 * @param IndexCache|null $index_cache Optional encrypted index cache.
	 * @param TreeCache|null  $tree_cache  Optional encrypted tree cache.
	 * @param int             $search_seconds Time the search for a manifest without a locator may
	 *                                        take in one call. The tree cache keeps what a refused
	 *                                        search read, so the next call gets further.
	 */
	public function __construct(
		private readonly Repository $repository,
		private readonly Identity $identity,
		private readonly Clock $clock,
		private readonly ?IndexCache $index_cache = null,
		private readonly ?TreeCache $tree_cache = null,
		private readonly int $search_seconds = self::MANIFEST_SEARCH_SECONDS
	) {
	}

	/**
	 * Lists all snapshots or those matching a host and every required tag, newest first.
	 *
	 * @param string|null  $hostname Host filter, or null for all hosts.
	 * @param list<string> $tags    Required tags; callers pass the plugin and site tags.
	 * @return array<string, Snapshot> Snapshots keyed by full ID.
	 */
	public function snapshots( ?string $hostname = null, array $tags = [] ): array {
		return $this->locked(
			function () use ( $hostname, $tags ): array {
				return $this->repository->snapshots(
					$this->keep_lock,
					static fn ( Snapshot $snapshot ): bool => ( null === $hostname || $snapshot->hostname === $hostname ) && $snapshot->has_tags( $tags )
				);
			}
		);
	}

	/**
	 * Loads one snapshot without using a stale list or a shortened ID.
	 *
	 * @param Id $id Full snapshot ID.
	 * @return Snapshot Snapshot metadata.
	 */
	public function snapshot( Id $id ): Snapshot {
		return $this->locked( fn (): Snapshot => $this->load_snapshot( $id ) );
	}

	/**
	 * Reads one directory. A symlink is an entry to display, never a path to follow.
	 *
	 * @param Id     $snapshot Snapshot ID.
	 * @param string $path     Absolute path inside the snapshot, defaulting to its root.
	 * @return list<Node> Directory entries in their stored order.
	 * @throws InvalidArgument If the path is absent or not a directory.
	 * @throws FormatException If a directory was recorded with a read error.
	 */
	public function directory( Id $snapshot, string $path = '/' ): array {
		$parts = Path::parts( $path );
		return $this->locked(
			function () use ( $snapshot, $parts ): array {
				$tree = $this->load_snapshot( $snapshot )->tree;
				foreach ( $parts as $part ) {
					$node = $this->find( $tree, $part );
					if ( null === $node || NodeType::Dir !== $node->type || null === $node->subtree ) {
						throw new InvalidArgument( 'The path is not a directory in this snapshot; links are not followed.' );
					}
					if ( '' !== $node->error ) {
						throw new FormatException( 'This snapshot directory was recorded with a read error.' );
					}
					$tree = $node->subtree;
				}
				return $this->tree( $tree );
			}
		);
	}

	/**
	 * Reads the site's manifest. Older snapshots are searched with a directory walk bounded in
	 * directories and in time; a search refused for its time gets further when it is repeated.
	 * An explicit path lets the browser select it when that search is too large or ambiguous.
	 *
	 * @param Id          $id   Snapshot ID.
	 * @param string|null $path Explicit manifest file, or null to use the locator/search.
	 * @return array{path: string, data: array<string, mixed>}|null Manifest, or null when none exists.
	 */
	public function manifest( Id $id, ?string $path = null ): ?array {
		if ( null !== $path ) {
			Path::parts( $path );
		}
		return $this->locked( fn (): ?array => $this->read_manifest( $this->load_snapshot( $id ), $path ) );
	}

	/**
	 * Loads one snapshot and, under the same shared lock, attempts to read its site manifest.
	 * Returns null when the snapshot itself does not exist so the caller can distinguish a
	 * missing snapshot from a damaged repository tree encountered while reading the manifest.
	 * A manifest that cannot be located or parsed does not discard the snapshot.
	 *
	 * @param Id $id Full snapshot ID.
	 * @return array{snapshot: Snapshot, manifest: array{path: string, data: array<string, mixed>}|null, unreadable: bool}|null Snapshot and manifest state, or null if the snapshot does not exist.
	 */
	public function snapshot_with_manifest( Id $id ): ?array {
		return $this->locked(
			function () use ( $id ): ?array {
				try {
					$snapshot = $this->load_snapshot( $id );
				} catch ( NotFound ) {
					return null;
				}
				try {
					return [
						'snapshot'   => $snapshot,
						'manifest'   => $this->read_manifest( $snapshot, null ),
						'unreadable' => false,
					];
				} catch ( ManifestNotLocated | UnreadableManifest ) {
					return [
						'snapshot'   => $snapshot,
						'manifest'   => null,
						'unreadable' => true,
					];
				}
			}
		);
	}

	/**
	 * Reads the site's manifest for an already-loaded snapshot under the active shared lock.
	 *
	 * @param Snapshot    $snapshot Loaded snapshot metadata.
	 * @param string|null $path     Explicit manifest path, or null to use the locator/search.
	 * @return array{path: string, data: array<string, mixed>}|null Manifest, or null when none exists.
	 */
	private function read_manifest( Snapshot $snapshot, ?string $path ): ?array {
		try {
			$path ??= Manifest::path( $snapshot->tags );
		} catch ( FormatException $error ) {
			UnreadableManifest::raise( 'The site manifest locator is invalid.', [], $error );
		}
		if ( null === $path ) {
			$path = $this->find_manifest( $snapshot->tree );
		}
		if ( null === $path ) {
			return null;
		}
		$bytes = $this->file( $snapshot->tree, $path );
		try {
			$data = Manifest::decode( $bytes );
		} catch ( FormatException $error ) {
			UnreadableManifest::raise( 'The site manifest content is invalid.', $error->context(), $error );
		}
		return [
			'path' => $path,
			'data' => $data,
		];
	}

	/**
	 * Searches only directory nodes, never links, and does not assume the current site layout.
	 *
	 * @param Id $root Root tree.
	 * @return string|null Unique spool/manifest.json path, or null.
	 * @throws ManifestNotLocated If discovery is too large, takes too long or is ambiguous.
	 */
	private function find_manifest( Id $root ): ?string {
		$pending = [ [ $root, '' ] ];
		$visited = 0;
		$found   = null;
		$started = $this->clock->now();
		$loading = $this->index_seconds;
		while ( [] !== $pending ) {
			// Checked before each directory, where its read also checks the lock: the refusal
			// leaves through the caller's finally, which a request ended from outside would not.
			// The time of an index load during the search is taken off: the first directory that
			// misses the tree cache pays it in every call, whatever the search has read so far.
			if ( self::elapsed( $started, $this->clock->now() ) - ( $this->index_seconds - $loading ) >= $this->search_seconds ) {
				self::refuse_search();
			}
			[ $tree, $path ] = array_pop( $pending );
			++$visited;
			foreach ( $this->tree( $tree ) as $node ) {
				$child = $path . '/' . $node->name;
				if ( NodeType::File === $node->type && 'manifest.json' === $node->name && str_ends_with( $path, '/spool' ) ) {
					if ( null !== $found ) {
						throw new ManifestNotLocated( 'The snapshot contains several spool manifests; select the site manifest explicitly.' );
					}
					$found = $child;
				}
				if ( NodeType::Dir === $node->type ) {
					if ( '' !== $node->error || null === $node->subtree ) {
						throw new UnreadableManifest( 'An incomplete snapshot directory prevents a complete manifest search.' );
					}
					try {
						Path::parts( $child );
					} catch ( InvalidArgument $error ) {
						ManifestNotLocated::raise( 'The manifest search exceeds the snapshot path limits.', [], $error );
					}
					if ( $visited + count( $pending ) >= self::MANIFEST_SEARCH_LIMIT ) {
						self::refuse_search();
					}
					$pending[] = [ $node->subtree, $child ];
				}
			}
		}
		return $found;
	}

	/**
	 * Ends a search that cannot finish in this request, by its size or by its time. It is
	 * never reported as an absent manifest.
	 *
	 * @throws ManifestNotLocated Always.
	 */
	private static function refuse_search(): never {
		throw new ManifestNotLocated( 'The snapshot is too large to locate its manifest in one request; select the manifest explicitly.' );
	}

	/**
	 * Reads only a bounded regular file and checks both declared and actual lengths.
	 *
	 * @param Id     $tree Root tree.
	 * @param string $path Manifest path.
	 * @return string Verified file bytes.
	 * @throws ManifestNotLocated If the path does not name a regular file.
	 * @throws UnreadableManifest If its content is incomplete or exceeds the manifest limit.
	 * @throws FormatException If a referenced blob is absent from the index.
	 */
	private function file( Id $tree, string $path ): string {
		try {
			$parts = Path::parts( $path );
		} catch ( InvalidArgument $error ) {
			ManifestNotLocated::raise( 'The manifest path exceeds the snapshot path limits.', [], $error );
		}
		$name = array_pop( $parts );
		if ( null === $name || str_ends_with( $path, '/' ) ) {
			throw new ManifestNotLocated( 'The site manifest path must name a regular file.' );
		}
		foreach ( $parts as $part ) {
			$node = $this->find( $tree, $part );
			if ( null === $node || NodeType::Dir !== $node->type || null === $node->subtree ) {
				throw new ManifestNotLocated( 'The site manifest path is absent or passes through a link.' );
			}
			if ( '' !== $node->error ) {
				throw new UnreadableManifest( 'A directory containing the site manifest was recorded with a read error.' );
			}
			$tree = $node->subtree;
		}
		$node = $this->find( $tree, $name );
		if ( null === $node || NodeType::File !== $node->type ) {
			throw new ManifestNotLocated( 'The site manifest path must name a regular file.' );
		}
		if ( '' !== $node->error || $node->size > Manifest::MAX_BYTES || null === $node->content || count( $node->content ) > Manifest::MAX_BLOBS ) {
			throw new UnreadableManifest( 'The site manifest file is incomplete or exceeds its one MiB or 128-blob limit.' );
		}
		$plain = '';
		$index = $this->index();
		foreach ( $node->content as $blob ) {
			$this->keep_lock?->__invoke();
			$location = $index->find( $blob, BlobType::Data );
			if ( null === $location ) {
				throw new FormatException( 'A site manifest blob is absent from the index.' );
			}
			if ( $location->entry->length > Manifest::MAX_BYTES + Cipher::OVERHEAD || $location->entry->uncompressed_length > Manifest::MAX_BYTES ) {
				throw new UnreadableManifest( 'A site manifest blob exceeds its one MiB limit.' );
			}
			$part = $this->repository->load_blob( $index, BlobType::Data, $blob );
			if ( strlen( $part ) > Manifest::MAX_BYTES - strlen( $plain ) ) {
				throw new UnreadableManifest( 'The site manifest file exceeds its one MiB limit.' );
			}
			$plain .= $part;
		}
		if ( strlen( $plain ) !== $node->size ) {
			throw new UnreadableManifest( 'The site manifest length does not match its tree entry.' );
		}
		return $plain;
	}

	/**
	 * Finds one child without interpreting its raw bytes as a local path.
	 *
	 * @param Id     $tree Tree ID.
	 * @param string $name Raw child name.
	 * @return Node|null Matching child.
	 */
	private function find( Id $tree, string $name ): ?Node {
		foreach ( $this->tree( $tree ) as $node ) {
			if ( $node->name === $name ) {
				return $node;
			}
		}
		return null;
	}

	/**
	 * Loads a verified tree and validates path components before exposing them to a browser.
	 * With the repository's budget, its nodes are decoded only where they fit, as a job's are
	 * (Repository::tree_guard()).
	 *
	 * @param Id $id Tree ID.
	 * @return list<Node> Entries.
	 * @throws FormatException If a name cannot be used as a snapshot path component.
	 * @throws IndexTooLarge With the code tree_memory, if the tree or one of its nodes does not fit into the memory left.
	 */
	private function tree( Id $id ): array {
		$this->keep_lock?->__invoke();
		$plain   = $this->tree_cache?->read( $this->repository, $id );
		$cached  = null !== $plain;
		$plain ??= $this->repository->load_blob( $this->index(), BlobType::Tree, $id );
		$this->keep_lock?->__invoke();
		$nodes = TreeCodec::decode( $plain, $this->repository->tree_guard( $id ) );
		foreach ( $nodes as $node ) {
			if ( '' === $node->name || '.' === $node->name || '..' === $node->name || str_contains( $node->name, '/' ) || str_contains( $node->name, "\0" ) ) {
				throw new FormatException( 'A snapshot tree contains an invalid path component.' );
			}
		}
		if ( ! $cached ) {
			$this->tree_cache?->write( $this->repository, $id, $plain );
		}
		return $nodes;
	}

	/**
	 * Loads the index only when a tree or file misses the cache, and measures the load so that
	 * the manifest search can leave it out of its time budget.
	 *
	 * @return IndexSet Index valid under the current lock.
	 */
	private function index(): IndexSet {
		if ( null === $this->index ) {
			$started             = $this->clock->now();
			$this->index         = $this->index_cache?->load( $this->repository ) ?? $this->repository->load_index();
			$this->index_seconds = self::elapsed( $started, $this->clock->now() );
		}
		return $this->index;
	}

	/**
	 * The time between two readings of the clock.
	 *
	 * @param array{int, int} $from Earlier reading: seconds and nanoseconds.
	 * @param array{int, int} $to   Later reading.
	 * @return float Seconds.
	 */
	private static function elapsed( array $from, array $to ): float {
		return $to[0] - $from[0] + ( $to[1] - $from[1] ) / 1000000000;
	}

	/**
	 * Loads metadata while the caller holds its shared lock.
	 *
	 * @param Id $id Snapshot ID.
	 * @return Snapshot Authenticated metadata.
	 */
	private function load_snapshot( Id $id ): Snapshot {
		return Snapshot::from_json( $this->repository->load_unpacked( ObjectType::Snapshots, $id ) );
	}

	/**
	 * Keeps repository metadata and content stable for one read operation.
	 *
	 * @template T
	 * @param \Closure(): T $read Read operation.
	 * @param-immediately-invoked-callable $read
	 * @return T Result.
	 */
	private function locked( \Closure $read ): mixed {
		$pid     = 1 + ( hexdec( bin2hex( $this->repository->random()->bytes( 4 ) ) ) % 2147483646 );
		$locking = new Locking( $this->repository, $this->identity, $this->clock, $pid );
		$lock    = null;
		try {
			// Inside the try: acquire() can fail after it wrote its lock, for example when the
			// second look at the other locks does not get an answer. Releasing without a name
			// removes every lock with this call's number.
			$locked_at       = $this->clock->now()[0];
			$lock            = $locking->acquire( false );
			$keep_lock       = function () use ( $locking, &$lock, &$locked_at ): void {
				if ( $locking->lapsed( $locked_at ) ) {
					throw new LockConflict( 'The snapshot read outlasted its repository lock; retry the read.' );
				}
				if ( $locking->due( $locked_at ) ) {
					$locked_at = $this->clock->now()[0];
					$lock      = $locking->refresh( $lock, false );
				}
			};
			$this->keep_lock = $keep_lock;
			$keep_lock();
			$result = $read();
			$keep_lock();
			return $result;
		} finally {
			$this->index         = null;
			$this->index_seconds = 0.0;
			$this->keep_lock     = null;
			$locking->release( $lock );
		}
	}
}
