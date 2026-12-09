<?php
/**
 * An opened repository.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

use BackupsForRestic\Backend\Backend;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Crypto\MasterKey;
use BackupsForRestic\Crypto\RandomSource;
use BackupsForRestic\Crypto\Scrypt;
use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Exception\AlreadyExists;
use BackupsForRestic\Exception\AuthenticationFailed;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\CryptoException;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Exception\WrongPassword;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Config;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Index\IndexFile;
use BackupsForRestic\Format\Index\IndexSet;
use BackupsForRestic\Format\KeyFile;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Format\Pack\PackReader;
use BackupsForRestic\Format\Snapshot;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\TreeCodec;
use BackupsForRestic\Format\Unpacked;
use BackupsForRestic\Support\Rfc3339;

defined( 'ABSPATH' ) || exit;

/**
 * A repository whose master key is known: loads and stores encrypted objects.
 */
final class Repository {

	/**
	 * Cipher with the master key.
	 *
	 * @var Cipher
	 */
	private Cipher $cipher;

	/**
	 * The memory the job that uses this repository may take, if PHP limits it.
	 *
	 * @var MemoryBudget|null
	 */
	private ?MemoryBudget $memory = null;

	/**
	 * Creates the handle.
	 *
	 * @param Backend      $backend    Storage.
	 * @param Config       $config     Repository configuration.
	 * @param MasterKey    $master_key Master key.
	 * @param RandomSource $random     Randomness for nonces and IDs.
	 */
	private function __construct(
		private readonly Backend $backend,
		private readonly Config $config,
		private readonly MasterKey $master_key,
		private readonly RandomSource $random
	) {
		$this->cipher = new Cipher( $master_key, $random );
	}

	/**
	 * Creates a new repository (format version 1, ADR 0019).
	 *
	 * @param Backend               $backend    Empty storage.
	 * @param string                $password   Repository password.
	 * @param Identity              $identity   Recorded in the key file.
	 * @param RandomSource          $random     Randomness.
	 * @param ScryptParameters|null $parameters Key derivation cost; restic's defaults if null.
	 * @return self Opened repository.
	 * @throws AlreadyExists If the server already holds a repository.
	 */
	public static function initialize( Backend $backend, #[\SensitiveParameter] string $password, Identity $identity, RandomSource $random, ?ScryptParameters $parameters = null ): self {
		if ( null !== $backend->size( ObjectType::Config, 'config' ) ) {
			AlreadyExists::raise( 'A repository already exists at this location.' );
		}

		$backend->create();
		$parameters ??= ScryptParameters::for_new_keys();
		$config       = Config::create( $random );
		$master       = MasterKey::generate( $random );
		$salt         = $random->bytes( KeyFile::SALT_LENGTH );
		$user_key     = MasterKey::from_kdf_output( Scrypt::derive( $password, $salt, $parameters ) );
		$key          = KeyFile::create( $master, $user_key, $salt, $parameters, $random, Rfc3339::format( time() ), $identity->username, $identity->hostname );
		$key_json     = $key->to_json();

		// Same order as restic: the key first, then the config that marks the repository as initialized.
		$backend->save( ObjectType::Keys, Id::of( $key_json )->hex(), $key_json );
		$repository = new self( $backend, $config, $master, $random );
		$backend->save( ObjectType::Config, 'config', $repository->cipher->seal( $config->to_json() ) );
		return $repository;
	}

	/**
	 * Opens a repository with a known master key, for example one cached after unlocking.
	 *
	 * @param Backend      $backend    Storage.
	 * @param MasterKey    $master_key Master key.
	 * @param RandomSource $random     Randomness.
	 * @return self Opened repository.
	 */
	public static function open( Backend $backend, MasterKey $master_key, RandomSource $random ): self {
		$cipher = new Cipher( $master_key, $random );
		$config = Config::from_json( $cipher->open( $backend->load( ObjectType::Config, 'config' ) ) );
		return new self( $backend, $config, $master_key, $random );
	}

	/**
	 * Finds the master key for a password by trying the key files as KeyUnlock does, the first
	 * KeySearch::MAX_KEYS that the server lists, skipping and counting those that it cannot
	 * use (synchronous, with each table in memory; the plugin's jobs use the resumable
	 * KeyUnlock instead).
	 *
	 * @param Backend      $backend  Storage.
	 * @param string       $password Password.
	 * @param RandomSource $random   Randomness.
	 * @return MasterKey Master key.
	 * @throws WrongPassword If no key file accepts the password (KeySearch::refuse()).
	 */
	public static function unlock( Backend $backend, #[\SensitiveParameter] string $password, RandomSource $random ): MasterKey {
		$listed = array_keys( $backend->list( ObjectType::Keys ) );
		$search = new KeySearch( count( $listed ) );
		foreach ( KeySearch::names( $listed ) as $name ) {
			$read = $search->read( $backend->load( ObjectType::Keys, $name ) );
			if ( null === $read ) {
				continue;
			}
			[ $key, $parameters ] = $read;
			try {
				return $key->open( MasterKey::from_kdf_output( Scrypt::derive( $password, $key->salt, $parameters ) ), $random );
			} catch ( WrongPassword ) {
				++$search->wrong;
			}
		}
		$search->refuse();
	}

	/**
	 * Returns the configuration.
	 *
	 * @return Config Configuration.
	 */
	public function config(): Config {
		return $this->config;
	}

	/**
	 * Returns the storage.
	 *
	 * @return Backend Backend.
	 */
	public function backend(): Backend {
		return $this->backend;
	}

	/**
	 * Returns the cipher with the master key.
	 *
	 * @return Cipher Cipher.
	 */
	public function cipher(): Cipher {
		return $this->cipher;
	}

	/**
	 * Returns the randomness source.
	 *
	 * @return RandomSource Randomness.
	 */
	public function random(): RandomSource {
		return $this->random;
	}

	/**
	 * Tells the repository how much memory the job may take. The index then stops loading
	 * with an error instead of running into PHP's limit, and backups choose a pack size that
	 * fits (ADR 0031).
	 *
	 * @param MemoryBudget|null $memory Budget, or null if memory is not limited.
	 */
	public function limit_memory( ?MemoryBudget $memory ): void {
		$this->memory = $memory;
	}

	/**
	 * Returns the memory budget, if one was set.
	 *
	 * @return MemoryBudget|null Budget.
	 */
	public function memory(): ?MemoryBudget {
		return $this->memory;
	}

	/**
	 * Returns the master key, for caching it encrypted (ADR 0020).
	 *
	 * @return MasterKey Master key.
	 */
	public function master_key(): MasterKey {
		return $this->master_key;
	}

	/**
	 * Encrypts and stores a JSON document; its name is the hash of the stored bytes.
	 *
	 * @param ObjectType $type Index, snapshot or lock.
	 * @param string     $json JSON.
	 * @return Id Name of the stored file.
	 */
	public function save_unpacked( ObjectType $type, string $json ): Id {
		$sealed = $this->cipher->seal( $json );
		$id     = Id::of( $sealed );
		$this->backend->save( $type, $id->hex(), $sealed );
		return $id;
	}

	/**
	 * Loads, verifies and decrypts a JSON document.
	 *
	 * @param ObjectType $type Index, snapshot or lock.
	 * @param Id         $id   Name.
	 * @return string JSON.
	 * @throws NotFound If the file does not exist.
	 * @throws BackendException If the request fails.
	 * @throws FormatException If the content does not match its name.
	 * @throws UnsupportedRepository If the file is compressed and PHP lacks the zstd extension.
	 * @throws IndexTooLarge If an index file cannot fit beside the current process state.
	 */
	public function load_unpacked( ObjectType $type, Id $id ): string {
		$length  = null;
		$reserve = null;
		if ( ObjectType::Index === $type && null !== $this->memory ) {
			// A per-pack check alone is too late: the next encrypted file can exhaust the
			// limit before the decoder yields its first pack. Bound the response as well.
			$this->memory->check_loaded_index();
			$length = $this->backend->size( $type, $id->hex() );
			if ( null === $length ) {
				NotFound::raise( 'The index file disappeared from the server.' );
			}
			if ( 0 === $length ) {
				FormatException::raise( 'The index file is empty.', [ 'type' => $type->value ] );
			}
			$this->memory->check_index_input( $length );
			// A compressed index file that cannot be decoded beside the memory in use is an
			// index that does not fit, and the budget says so before the decoder would refuse.
			$reserve = $this->memory->check_index_decoding( ... );
		}
		// Each copy is let go once the next one exists: the sealed bytes when they are
		// decrypted, the plaintext when the compressed bytes are taken out of it. A compressed
		// file is then decoded beside one copy of itself (ADR 0019).
		return Unpacked::decode( $this->cipher->open( $this->load_named( $type, $id, $length ) ), $this->config->version, $reserve );
	}

	/**
	 * Loads a file and checks that its content matches its name.
	 *
	 * @param ObjectType $type   Index, snapshot or lock.
	 * @param Id         $id     Name.
	 * @param int|null   $length Size to load, or null for the whole file.
	 * @return string Sealed content.
	 * @throws FormatException If the content does not match its name.
	 */
	private function load_named( ObjectType $type, Id $id, ?int $length ): string {
		$sealed = $this->backend->load( $type, $id->hex(), 0, $length );
		if ( ! Id::of( $sealed )->equals( $id ) ) {
			FormatException::raise( 'Repository file content does not match its name.', [ 'type' => $type->value ] );
		}
		return $sealed;
	}

	/**
	 * Lists the files of a type.
	 *
	 * @param ObjectType $type Type of the files.
	 * @return list<string> Hex names in order.
	 */
	public function names( ObjectType $type ): array {
		$names = array_map( 'strval', array_keys( $this->backend->list( $type ) ) );
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * Tells which of some files the server no longer lists.
	 *
	 * @param ObjectType   $type  Type of the files.
	 * @param list<string> $names Hex names.
	 * @return list<string> The names that are gone; nothing is requested for an empty list.
	 */
	public function missing( ObjectType $type, array $names ): array {
		if ( [] === $names ) {
			return [];
		}
		return array_values( array_diff( $names, $this->names( $type ) ) );
	}

	/**
	 * Loads index files.
	 *
	 * @param list<string>|null       $names The index files to read, for a caller that has to know
	 *                                       which they were; all that the server lists otherwise, in
	 *                                       the order of its listing.
	 * @param (\Closure(): void)|null $keep_lock Optional lease check between repository reads.
	 * @return IndexSet Merged index.
	 * @throws BackendException If an index file disappears or a server request fails.
	 * @throws AuthenticationFailed If an index file does not authenticate.
	 * @throws CryptoException If an index file cannot be decrypted.
	 * @throws FormatException If an index file is malformed or does not match its name.
	 * @throws UnsupportedRepository If an index file needs unavailable decompression.
	 * @throws IndexTooLarge If the index does not fit into the memory budget.
	 */
	public function load_index( ?array $names = null, ?\Closure $keep_lock = null ): IndexSet {
		$keep_lock?->__invoke();
		$index = new IndexSet();
		foreach ( $names ?? array_map( 'strval', array_keys( $this->backend->list( ObjectType::Index ) ) ) as $name ) {
			$keep_lock?->__invoke();
			foreach ( IndexFile::packs( $this->load_unpacked( ObjectType::Index, Id::from_hex( $name ) ) ) as $pack => $entries ) {
				$index->add_pack( Id::from_hex( $pack ), $entries );
				$this->memory?->check_index();
			}
			$keep_lock?->__invoke();
		}
		$keep_lock?->__invoke();
		$this->memory?->check_loaded_index();
		return $index;
	}

	/**
	 * Loads matching snapshots, newest first, with a callback between repository reads.
	 *
	 * @param (\Closure(): void)|null         $keep_lock Check and refresh the caller's lock.
	 * @param (\Closure(Snapshot): bool)|null $filter    Retain only matching metadata, or all.
	 * @return array<string, Snapshot> Snapshots by hex ID.
	 */
	public function snapshots( ?\Closure $keep_lock = null, ?\Closure $filter = null ): array {
		$snapshots = [];
		$keep_lock?->__invoke();
		foreach ( array_keys( $this->backend->list( ObjectType::Snapshots ) ) as $name ) {
			$keep_lock?->__invoke();
			$snapshot = Snapshot::from_json( $this->load_unpacked( ObjectType::Snapshots, Id::from_hex( $name ) ) );
			$keep_lock?->__invoke();
			if ( null === $filter || $filter( $snapshot ) ) {
				$snapshots[ $name ] = $snapshot;
			}
		}
		uasort( $snapshots, static fn ( Snapshot $a, Snapshot $b ): int => Rfc3339::parse( $b->time ) <=> Rfc3339::parse( $a->time ) );
		$keep_lock?->__invoke();
		return $snapshots;
	}

	/**
	 * Loads and verifies a blob. The numbers of its index entry come from the repository (threat
	 * T-19) and are checked before anything is asked for: a blob whose stored bytes are longer than
	 * the plugin reads for its type (PackReader::max_length()), or that claims more content than it
	 * decompresses (Compression::MAX_DECOMPRESSED_SIZE), is refused with the code blob_too_large
	 * and its ID. With a memory budget, what downloading and opening the blob take
	 * (MemoryBudget::loaded_blob()) must then fit into what the job may still take, measured right
	 * before, once more after PHP gave back what it keeps; a tree that does not fit is refused with
	 * the code tree_memory, any other blob with restore_blob_memory, as a restore's data blobs are
	 * (Restore\BlobBatch), and so is one whose decoding the decoder finds more than the memory
	 * left. The downloaded bytes are a temporary value, which opening lets go before it decodes.
	 *
	 * @param IndexSet $index Index.
	 * @param BlobType $type  Blob type.
	 * @param Id       $id    Blob ID.
	 * @return string Plaintext.
	 * @throws NotFound If the pack that holds the blob does not exist.
	 * @throws BackendException If the request fails.
	 * @throws AuthenticationFailed If the blob does not authenticate.
	 * @throws FormatException If the blob is not indexed, larger than the plugin reads, or not what its ID says.
	 * @throws UnsupportedRepository If the blob is compressed and PHP lacks the zstd extension.
	 * @throws IndexTooLarge With the code tree_memory or restore_blob_memory if the blob does not fit into the memory left.
	 */
	public function load_blob( IndexSet $index, BlobType $type, Id $id ): string {
		$location = $index->find( $id, $type );
		if ( null === $location ) {
			FormatException::raise( 'A referenced blob is missing from the index.', [ 'blob' => $id->hex() ] );
		}
		$entry = $location->entry;
		if ( $entry->length > PackReader::max_length( $type ) || $entry->uncompressed_length > Compression::MAX_DECOMPRESSED_SIZE ) {
			FormatException::raise(
				'The index names a blob larger than the plugin reads.',
				[
					'code'                => 'blob_too_large',
					'blob'                => $id->hex(),
					'length'              => $entry->length,
					'uncompressed_length' => $entry->uncompressed_length,
				]
			);
		}
		$this->fit_blob( $type, $entry );
		try {
			return PackReader::open_blob( $this->cipher, $entry, $this->backend->load( ObjectType::Data, $location->pack->hex(), $entry->offset, $entry->length ) );
		} catch ( InsufficientDecodingMemory $error ) {
			// Not damage: decoding takes more than was counted for the entry, as for a frame
			// without a declared size and with a large window, or other code took memory meanwhile.
			self::refuse_unfit(
				$type,
				$entry,
				[
					'blob_bytes' => MemoryBudget::loaded_blob( $entry ),
					'moment'     => 'decoding',
				],
				$error
			);
		}
	}

	/**
	 * Makes sure that downloading and opening a blob fit into what the job may still take
	 * (load_blob()). With memory enough a plain bound fits, and the blob is not counted.
	 *
	 * @param BlobType  $type  Blob type.
	 * @param PackEntry $entry Index entry of the blob.
	 * @throws IndexTooLarge With the code tree_memory or restore_blob_memory if it does not fit.
	 */
	private function fit_blob( BlobType $type, PackEntry $entry ): void {
		if ( null === $this->memory ) {
			return;
		}
		$room = $this->memory->measure();
		if ( MemoryBudget::plainly_fits( $entry, $room ) ) {
			return;
		}
		$need = MemoryBudget::loaded_blob( $entry, $room );
		if ( $need > $room ) {
			$room = $this->memory->measure( true );
			$need = MemoryBudget::loaded_blob( $entry, $room );
		}
		if ( $need > $room ) {
			self::refuse_unfit(
				$type,
				$entry,
				[
					'memory_limit' => $this->memory->limit,
					'available'    => $room,
					'blob_bytes'   => $need,
					'moment'       => 'before_download',
				]
			);
		}
	}

	/**
	 * Refuses a blob that does not fit into the memory left: a tree as a folder listing of the
	 * snapshot, with its ID (MemoryBudget::refuse_tree()), any other blob as the next blob of a
	 * restore (MemoryBudget::refuse_blob()).
	 *
	 * @param BlobType                  $type     Blob type.
	 * @param PackEntry                 $entry    Index entry of the blob.
	 * @param array<string, int|string> $context  What was measured, and when.
	 * @param \Throwable|null           $previous The decoder's refusal, if it refused.
	 * @throws IndexTooLarge With the code tree_memory or restore_blob_memory, always.
	 */
	private static function refuse_unfit( BlobType $type, PackEntry $entry, array $context, ?\Throwable $previous = null ): never {
		if ( BlobType::Tree === $type ) {
			MemoryBudget::refuse_tree( [ 'tree' => $entry->id->hex() ] + $context, $previous );
		}
		MemoryBudget::refuse_blob( [ 'blob' => $entry->id->hex() ] + $context, $previous );
	}

	/**
	 * Loads a tree. With a budget, the tree is downloaded and opened only where that fits
	 * (load_blob()), and each of its nodes is decoded only where what that takes fits beside the
	 * memory in use and what the caller keeps free beside the tree (tree_guard()).
	 *
	 * @param IndexSet $index  Index.
	 * @param Id       $id     Tree blob ID.
	 * @param int      $beside Bytes that the caller keeps free beside the tree's nodes, for what it does while it holds them.
	 * @return list<Node> Nodes.
	 * @throws NotFound If the pack that holds the tree does not exist.
	 * @throws BackendException If the request fails.
	 * @throws AuthenticationFailed If the tree does not authenticate.
	 * @throws FormatException If the tree is not indexed, larger than the plugin reads, not what its ID says, or no tree.
	 * @throws UnsupportedRepository If the tree is compressed and PHP lacks the zstd extension.
	 * @throws IndexTooLarge With the code tree_memory, if the tree or one of its nodes does not fit into the memory left.
	 */
	public function load_tree( IndexSet $index, Id $id, int $beside = 0 ): array {
		return TreeCodec::decode( $this->load_blob( $index, BlobType::Tree, $id ), $this->tree_guard( $id, $beside ) );
	}

	/**
	 * What TreeCodec::decode() tells before each node of a tree what decoding that node takes:
	 * where that and the bytes the caller keeps free beside the tree are more than the memory left
	 * (MemoryBudget::measure()), PHP gives back what it keeps, once for the tree, and the tree is
	 * refused as a folder listing that does not fit, with its ID (MemoryBudget::refuse_tree(),
	 * moment parsing), before anything of the node is made. The nodes already made go with the
	 * refusal. Null without a budget.
	 *
	 * @param Id  $id     Tree blob ID.
	 * @param int $beside Bytes that the caller keeps free beside the tree's nodes.
	 * @return (\Closure(int): void)|null The guard.
	 */
	public function tree_guard( Id $id, int $beside = 0 ): ?\Closure {
		$memory = $this->memory;
		if ( null === $memory ) {
			return null;
		}
		$given = false;
		return static function ( int $told ) use ( $memory, $id, $beside, &$given ): void {
			$bytes = $told + $beside;
			$room  = $memory->measure();
			if ( $bytes > $room && ! $given ) {
				$given = true;
				$room  = $memory->measure( true );
			}
			if ( $bytes > $room ) {
				MemoryBudget::refuse_tree(
					[
						'tree'          => $id->hex(),
						'memory_limit'  => $memory->limit,
						'available'     => $room,
						'parsing_bytes' => $bytes,
						'moment'        => 'parsing',
					]
				);
			}
		};
	}
}
