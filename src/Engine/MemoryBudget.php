<?php
/**
 * The memory a job may use.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Exception\IndexTooLarge;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Pack\PackEntry;
use BackupsForRestic\Support\PageSpace;

defined( 'ABSPATH' ) || exit;

/**
 * PHP's memory limit, and what follows from it for a job (ADR 0031).
 *
 * The index of a repository is held in memory, at 50 to 80 bytes per blob, and a backup
 * needs room besides it: about 20 MiB for the file being read and three times the size of a
 * pack, because a pack exists as its blobs, as the finished pack and as the request that
 * uploads it. Running into the limit ends a request without a message that anyone could
 * act on. So the index stops loading, with an error that says why, once the smallest packs
 * the plugin writes would no longer fit beside it; and a backup makes its packs smaller
 * when the configured size does not fit, down to that smallest size.
 *
 * PHP holds against its limit the memory it has reserved from the system, not the memory
 * in use. It reserves blocks of 2 MiB and keeps a block as long as anything in it is in
 * use, so in a process that has run for a while the two figures differ. The records of an
 * index are small and fit into the free parts of such blocks; a pack of several megabytes
 * does not and needs memory of its own. While an index loads, the budget therefore looks
 * at the memory in use, which costs nothing to read. Once the index has loaded, and when a
 * pack size is chosen, it looks at the reserved memory, after PHP has given back the blocks
 * that are free altogether, as PHP itself does before it gives up.
 *
 * A restore and a check read stored blobs from a private file into which their range of a
 * pack was downloaded (Backend::load_to_file(), ADR 0036): no range is ever a PHP string. What
 * memory decides is whether one blob can be opened (blob()): its count, with one block kept free
 * beside it (MARGIN), bounds what PHP reserves for it, the two together. The count takes each
 * string at most at what PHP asks its memory manager for (string_size()), in the pages of a block
 * (pages()) or, when too large for a block, as memory of its own rounded up to the system's page
 * (own()); the strings that go into blocks in new blocks, which stay counted while the blob is
 * opened, since PHP keeps a block that it emptied counted in its reserved memory; Poly1305's
 * pages as kept until the plaintext is made; and in each new block BIN_PAGES left to small
 * allocations. A reader measures before each blob, so the blocks that earlier blobs left are in
 * what it measures, and a block that PHP keeps free of them takes the next blob's strings that go
 * into blocks (kept()). Small allocations, which PHP serves from the slots of its bins of up to
 * 3 KiB, are not counted: the nonce and tag of a blob, Poly1305's key, objects, and the small
 * allocation in which PHP lists each allocation with memory of its own. A bin without a free
 * slot takes a run of up to seven pages, in a new block of the count within its BIN_PAGES; that
 * in other blocks, the engine's code compiled while it reads with opcache off, and other code are
 * what the block kept free is for.
 */
final class MemoryBudget {

	/** The smallest pack size a backup falls back to: the lower end of advanced.pack_size_mib. */
	public const int SMALLEST_PACK = 4194304;

	/** What a backup needs besides the index and its packs. */
	public const int WORKING_BYTES = 20971520;

	/** How many times its size a pack takes while it is uploaded. */
	public const int PACK_COPIES = 3;

	/**
	 * How many copies of an answer's body WordPress' HTTP API holds at once while it receives the
	 * answer into memory: the body that the Requests library collected, the raw response with the
	 * headers in front of it, and the body cut out of that (tests/Support/WordPressResponses.php).
	 * The last is what the caller gets.
	 */
	public const int DOWNLOAD_COPIES = 3;

	/** A block of PHP's memory manager: what it reserves at once for its smaller allocations. */
	public const int BLOCK = PageSpace::BLOCK;

	/**
	 * A page of a block: a string smaller than a block takes whole pages of one, of which a block
	 * has 512 and the first holds the block's own header.
	 */
	public const int BLOCK_PAGE = PageSpace::PAGE;

	/** The pages of a block that allocations can use. */
	public const int BLOCK_PAGES = PageSpace::PAGES;

	/**
	 * The pages that Poly1305 takes while it authenticates a blob, beside the blob's stored bytes
	 * and ciphertext: a slice of 4 KiB (two pages) and two arrays of its 1,024 words, nine pages
	 * each, as the loop makes the next one before it lets the last one go (Crypto\Poly1305::mac();
	 * 82,440 bytes beside the message on PHP 8.3 and 8.4).
	 */
	public const int POLY1305_PAGES = 20;

	/**
	 * The pages of each new block that the count leaves to the small allocations of a read (PageSpace):
	 * a bin without a free slot takes a run of up to seven pages, and that run can land in the block
	 * between a blob's strings, where it cuts the run that the next string needs.
	 */
	public const int BIN_PAGES = PageSpace::BIN_PAGES;

	/**
	 * The first output buffer of the zstd extension (ZSTD_DStreamOutSize()), which it grows to the
	 * content a frame declares (Format\Compression::buffers()).
	 */
	public const int DECODER_BUFFER = Compression::DECODER_BUFFER;

	/** The largest allocation that PHP puts into a block; a larger one gets memory of its own. */
	private const int LARGEST_IN_BLOCK = PageSpace::LARGEST;

	/**
	 * What a read keeps free beyond what it counts (measure()): one block, as the index budget
	 * and Compression::RESERVE keep 2 MiB. It is room for what the count leaves out, not for
	 * errors of the count: the engine's own code compiled while it reads with opcache off, the
	 * small allocations of a blob and the runs PHP takes for them, and other code. Without it,
	 * any of them at the boundary ends the request with PHP's fatal error, without a message; the
	 * job is retried, and a check reports the pack as unverified with no cause. With it, a blob
	 * that would have fitted into the last block is refused, or not verified, with a text that
	 * says what to do (ADR 0036). Where PHP is asked with less than a block of room (blob(), where
	 * kept() finds a block that PHP holds free), the asking may take this block itself, and the
	 * small allocations of the count beside it have only the free pages and the blocks that PHP
	 * holds: in a heap with neither, where growth that was no block of the read's own was taken
	 * for one (kept(): the pages that PHP keeps after other code let small strings go), one of
	 * them needs a second block. Such a heap was built (2026-12: no free slot in the bins of the
	 * count's small allocations, no free page, four blocks of other code's strings let go, less
	 * than a block of room), and the asking ended in PHP's fatal error. So a reader gives back
	 * before it asks with less than a block of room (BlobBatch::still_fits(), CheckRun::fits()):
	 * that lets go of such pages, and what kept() then finds are blocks that PHP holds.
	 */
	public const int MARGIN = self::BLOCK;

	/**
	 * The page that PHP rounds memory of its own up to, once it is known (page()); 0 before.
	 *
	 * @var int
	 */
	private static int $page = 0;

	/**
	 * What asks PHP to give back the memory it keeps for reuse (measure()).
	 *
	 * @var \Closure(): mixed
	 */
	private readonly \Closure $give_back;

	/**
	 * Creates the budget, early in a request: if the page must be measured (page()), it is
	 * measured now, while memory is not short.
	 *
	 * @param int                      $limit     PHP's memory limit in bytes.
	 * @param (\Closure(): mixed)|null $give_back What asks PHP to give back the memory it keeps for reuse: gc_mem_caches(), unless a test watches when it is asked.
	 */
	public function __construct( public readonly int $limit, ?\Closure $give_back = null ) {
		$this->give_back = $give_back ?? gc_mem_caches( ... );
		self::page();
	}

	/**
	 * Reads a memory_limit setting such as 128M.
	 *
	 * @param string $value Value of memory_limit.
	 * @return self|null Budget, or null if PHP does not limit memory.
	 */
	public static function from_ini( string $value ): ?self {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^(\d+)\s*([kmg]?)$/i', $value, $match ) ) {
			// -1, or something PHP itself would not take as a limit.
			return null;
		}
		$bytes = (int) $match[1] * match ( strtolower( $match[2] ) ) {
			'g'     => 1073741824,
			'm'     => 1048576,
			'k'     => 1024,
			default => 1,
		};
		return $bytes > 0 ? new self( $bytes ) : null;
	}

	/**
	 * Stops the loading of an index that leaves no room for a backup with the smallest packs.
	 * Called for every pack while an index loads.
	 *
	 * @throws IndexTooLarge If the memory in use is beyond what the index may take.
	 */
	public function check_index(): void {
		$this->refuse_beyond( memory_get_usage(), 'in_use' );
	}

	/**
	 * Makes sure that a backup with the smallest packs fits beside an index that has loaded.
	 *
	 * @throws IndexTooLarge If PHP has reserved more memory than the index may take.
	 */
	public function check_loaded_index(): void {
		$this->refuse_beyond( self::reserved(), 'reserved' );
	}

	/**
	 * Reserves room before reading an encrypted index file or cache piece. Decryption keeps
	 * the response, ciphertext and plaintext at once; the transport may retain another copy.
	 * Two MiB remain for allocation rounding and reporting the refusal.
	 *
	 * @param int $bytes Encrypted input size.
	 * @throws IndexTooLarge If reading and opening the input could exhaust PHP's limit.
	 */
	public function check_index_input( int $bytes ): void {
		$reserved  = self::reserved();
		$available = max( 0, $this->limit - $reserved - 2097152 );
		if ( $bytes < 0 || $bytes > intdiv( $available, 4 ) ) {
			IndexTooLarge::raise(
				'The next index file does not fit beside the memory already in use.',
				[
					'memory_limit' => $this->limit,
					'reserved'     => $reserved,
					'input_bytes'  => $bytes,
				]
			);
		}
	}

	/**
	 * Reserves room before a frame of a compressed index file is decoded. The decoder says what
	 * it takes beside the memory in use (Format\Compression); two MiB remain for allocation
	 * rounding and reporting the refusal, as for the encrypted input. A file that does not fit
	 * is refused here as an index too large for this host, before the decoder would refuse it as
	 * an object too large to decompress.
	 *
	 * @param int $bytes What decoding the next frame takes.
	 * @throws IndexTooLarge If decoding could exhaust PHP's limit.
	 */
	public function check_index_decoding( int $bytes ): void {
		$reserved  = self::reserved();
		$available = max( 0, $this->limit - $reserved - 2097152 );
		if ( $bytes > $available ) {
			IndexTooLarge::raise(
				'The next index file does not fit beside the memory already in use.',
				[
					'memory_limit'   => $this->limit,
					'reserved'       => $reserved,
					'decoding_bytes' => $bytes,
				]
			);
		}
	}

	/**
	 * The page that PHP rounds memory of its own up to: the system's page, which PHP reads at
	 * startup (sysconf), as posix_sysconf() reports it; without the POSIX extension it is
	 * measured once (measure_page()). On Windows PHP rounds to a whole block.
	 *
	 * @return int Bytes.
	 */
	public static function page(): int {
		if ( 0 === self::$page ) {
			$system     = function_exists( 'posix_sysconf' ) && defined( 'POSIX_SC_PAGESIZE' ) ? posix_sysconf( POSIX_SC_PAGESIZE ) : 0;
			self::$page = match ( true ) {
				'Windows' === PHP_OS_FAMILY => self::BLOCK,
				$system > 0 && 0 === ( $system & ( $system - 1 ) ) => $system,
				default => self::measure_page(),
			};
		}
		return self::$page;
	}

	/**
	 * At most what PHP asks its memory manager for when it makes a string of the given length,
	 * in PHP 8.3 to 8.6: a header of 24 bytes, the bytes and a closing byte, and no more than 32
	 * bytes beside the bytes. The strings of opening a blob are made in these ways:
	 * - fread() of the file, through zend_string_alloc(), asks for the length and 25 bytes,
	 *   aligned to eight: a blob's stored bytes (the file is read without PHP's read buffer);
	 * - substr(), through zend_string_init_fast() and zend_string_safe_alloc(), asks for the
	 *   length and 32 bytes: the ciphertext without nonce and tag, and the slices that Poly1305
	 *   takes of it (Crypto\Cipher, Crypto\Poly1305);
	 * - openssl_decrypt() makes its output with zend_string_alloc(), one byte longer than the
	 *   ciphertext (the block size of AES-CTR), so a plaintext counts as a string of its length
	 *   and one byte;
	 * - the zstd extension makes its buffers with emalloc(), without a header
	 *   (Format\Compression::buffers()).
	 *
	 * @param int $bytes Length of the string.
	 * @return int Bytes.
	 */
	public static function string_size( int $bytes ): int {
		return $bytes + 32;
	}

	/**
	 * Whether a string of the given length takes pages of a block; a larger one gets memory of
	 * its own.
	 *
	 * @param int $bytes Length of the string.
	 * @return bool Whether it goes into a block.
	 */
	public static function in_block( int $bytes ): bool {
		return self::string_size( $bytes ) <= self::LARGEST_IN_BLOCK;
	}

	/**
	 * The memory of its own of a string too large for a block, rounded up to the system's page;
	 * 0 for a string that goes into a block.
	 *
	 * @param int $bytes Length of the string.
	 * @return int Bytes.
	 */
	public static function own( int $bytes ): int {
		return self::in_block( $bytes ) ? 0 : self::rounded( self::string_size( $bytes ) );
	}

	/**
	 * The pages of a block that a string takes: whole pages, also for a string of a few bytes,
	 * which PHP puts into a slot of one of its bins instead (see the class).
	 *
	 * @param int $bytes Length of the string, small enough for a block.
	 * @return int Pages.
	 */
	public static function pages( int $bytes ): int {
		return intdiv( self::string_size( $bytes ) + self::BLOCK_PAGE - 1, self::BLOCK_PAGE );
	}

	/**
	 * What decoding a compressed blob takes beside the memory in use: what the decoder requires
	 * free before it decodes (Format\Compression::requires(): the copies of the content that the
	 * loaded zstd extension holds at once, and the reserve it keeps), or what the extension's
	 * buffers take (Format\Compression::buffers()), whichever is more. The buffers that go into
	 * blocks count as new blocks, together where they fit; the others as memory of their own.
	 *
	 * @param int         $content Uncompressed length of the blob.
	 * @param string|null $version Version of the zstd extension; the one PHP has loaded if null.
	 * @param bool        $blocks  Whether the buffers that go into blocks take new ones; not when PHP's free pages take them (blob()).
	 * @return int Bytes.
	 */
	public static function decoding( int $content, ?string $version = null, bool $blocks = true ): int {
		return self::decoder( $content, $version, $blocks ? 0 : PHP_INT_MAX, [] );
	}

	/**
	 * Whether opening a stored blob decodes it: it is compressed, and claims no more content than
	 * Compression decodes at all; a blob that claims more is refused before its frame is decoded.
	 *
	 * @param PackEntry $entry Index or header entry of the blob.
	 * @return bool Whether it is decoded.
	 */
	private static function decoded( PackEntry $entry ): bool {
		return 0 !== $entry->uncompressed_length && $entry->uncompressed_length <= Compression::MAX_DECOMPRESSED_SIZE;
	}

	/**
	 * What opening one stored blob from the private file takes beside the memory in use, at
	 * most: while it is decrypted, its stored bytes read from the file, its ciphertext without
	 * nonce and tag, Poly1305's pages and its plaintext (Crypto\Cipher::open()); for a compressed
	 * blob then, while it is decoded, its frame beside what decoding takes (decoding()). The
	 * stored bytes and the ciphertext are let go before the frame is decoded
	 * (Format\Pack\PackReader::open_blob()). The strings that go into blocks count in new
	 * blocks, which stay counted while the blob is decoded; a buffer of the decoder that goes into
	 * a block takes the pages that the stored bytes or the ciphertext left where they are as many,
	 * since PHP then has a free run of them. With less room than that but at least a block, or
	 * less where PHP holds whole blocks free that it reserved while the read went on (kept()),
	 * PHP is asked whether the free pages of its blocks take the blob's strings: they are made in
	 * the order opening makes them and at least as long, Poly1305's three as one run of their
	 * pages, and let go again, and the asking stops at the first block PHP takes, which the room
	 * or, with less room, the block kept free has (MARGIN); the strings made before that take no
	 * new block, the others count as before. A string with memory of its own is never taken to
	 * fit: PHP's free pages do not hold it. What the caller makes beside the strings in small
	 * allocations, such as the entries of a pack's header (Check\CheckRun), counts in pages that
	 * need not be one run: those that the strings leave in their new blocks take them first
	 * (PageSpace::fill()), and the others count page by page, the blocks that they take beyond
	 * being, as for other small allocations, what PHP's free pages and the block kept free are
	 * for. PHP is not asked about them.
	 *
	 * @param PackEntry $entry  Index or header entry of the blob.
	 * @param int       $room   What may be taken (measure()).
	 * @param int       $kept   Whole blocks that PHP holds free since the read began (kept()).
	 * @param int       $beside Bytes that the caller makes beside the strings in small allocations.
	 * @return int Bytes.
	 */
	public static function blob( PackEntry $entry, int $room = PHP_INT_MAX, int $kept = 0, int $beside = 0 ): int {
		$need = self::blob_with( $entry, 0, $beside );
		if ( $need > $room && ( $room >= self::BLOCK || $kept >= self::BLOCK ) ) {
			$free = self::placed( $entry, memory_get_usage( true ) );
			if ( $free > 0 ) {
				$need = self::blob_with( $entry, $free, $beside );
			}
		}
		return $need;
	}

	/**
	 * Whether the room holds a plain bound of what opening a blob takes, so that neither its count
	 * nor asking PHP is needed (blob()): four times the memory of its stored bytes, at least a
	 * block each, for the stored bytes, the ciphertext, the plaintext and Poly1305's pages; and for
	 * a compressed blob four times the memory of its content and a page, at least a block each,
	 * for the decoder's buffers (at most four, of 0.15), beside the reserve that the decoder keeps
	 * free. Each string and buffer that the count counts is at most one of these, so the count is
	 * never more. With memory enough a read of thousands of small blobs counts none of them.
	 *
	 * @param PackEntry $entry Index or header entry of the blob.
	 * @param int       $room  What may be taken (measure()).
	 * @return bool Whether it plainly fits.
	 */
	public static function plainly_fits( PackEntry $entry, int $room ): bool {
		return self::plain( $entry ) <= $room;
	}

	/**
	 * The plain bound of plainly_fits().
	 *
	 * @param PackEntry $entry Index or header entry of the blob.
	 * @return int Bytes.
	 */
	private static function plain( PackEntry $entry ): int {
		$bound = 4 * max( self::rounded( self::string_size( $entry->length ) ), self::BLOCK );
		if ( self::decoded( $entry ) ) {
			$bound += 4 * max( self::rounded( self::string_size( $entry->uncompressed_length ) + self::BLOCK_PAGE ), self::BLOCK ) + Compression::RESERVE;
		}
		return $bound;
	}

	/**
	 * The bytes that reading blobs may take now: what the limit leaves beside the reserved
	 * memory and the block that a read keeps free (MARGIN). With $give_back PHP first gives back
	 * the pages that freed strings keep for reuse and the blocks that are free altogether, as it
	 * does itself before it refuses an allocation; that costs time in a heap of many small
	 * strings, so a reader asks for it only when a blob would not fit otherwise.
	 *
	 * @param bool $give_back Whether PHP gives back what it keeps first.
	 * @return int Bytes, at least 0.
	 */
	public function measure( bool $give_back = false ): int {
		if ( $give_back ) {
			( $this->give_back )();
		}
		return max( 0, $this->limit - memory_get_usage( true ) - self::MARGIN );
	}

	/**
	 * The memory now, as a read begins (kept()).
	 *
	 * @return array{reserved: int, used: int} What PHP has reserved, and what of it is in use.
	 */
	public static function mark(): array {
		return [
			'reserved' => memory_get_usage( true ),
			'used'     => memory_get_usage(),
		];
	}

	/**
	 * The mark of a read (mark()) once PHP has given memory back (measure( true )): what PHP has
	 * reserved now, where that is less. Where the giving back lowered the reserved memory below the
	 * mark, a block that one of the read's own blobs takes and empties, and that PHP then keeps in
	 * its cache, brings it back only to the mark, and would not be seen as kept (kept()); a block
	 * that PHP keeps through the giving back stays above the mark and is seen as before.
	 *
	 * @param array{reserved: int, used: int} $since The mark.
	 * @return array{reserved: int, used: int} The mark, lowered to what PHP reserves now.
	 */
	public static function lowered( array $since ): array {
		$since['reserved'] = min( $since['reserved'], memory_get_usage( true ) );
		return $since;
	}

	/**
	 * The whole blocks that PHP has reserved since a read began and holds free: its reserved
	 * memory grew by them, and the memory in use by less than a block. That is what a block looks
	 * like that one of the read's own blobs emptied and that PHP keeps in its cache, counted in its
	 * reserved memory, where it takes the next blob's strings that go into blocks (blob() asks PHP
	 * about them); memory that other code took and keeps is in use. Pages that PHP keeps after
	 * other code made small strings and let them go raise the reserved memory in the same way and
	 * are taken for such a block, as at each later piece of a check once a giving back lowered the
	 * mark: the asking that follows is PHP's own answer about them, and finds too few where they
	 * are no run. With less than a block of room the readers give back first (MARGIN), which lets
	 * go of such pages. 0 where less than a block is left below PHP's limit beside them, as asking
	 * PHP can take a block where it has none free.
	 *
	 * @param array{reserved: int, used: int} $since The memory when the read began (mark()), lowered where PHP gave memory back since (lowered()).
	 * @return int Bytes.
	 */
	public function kept( array $since ): int {
		$reserved = memory_get_usage( true );
		$grown    = $reserved - $since['reserved'];
		if ( $grown < self::BLOCK || memory_get_usage() - $since['used'] >= self::BLOCK || $this->limit - $reserved < self::BLOCK ) {
			return 0;
		}
		return intdiv( $grown, self::BLOCK ) * self::BLOCK;
	}

	/**
	 * Refuses the next blob of a restore: it does not fit beside the memory in use. Raised before
	 * the range is downloaded for its first blob, or before a blob is opened, or when the decoder
	 * found its decoding more than the memory left, as a frame without a declared size and with a
	 * large window can be; the context's moment says which (before_download, after_download or
	 * decoding), and the job's log shows it.
	 *
	 * @param array<string, int|string> $context  What was measured, and when.
	 * @param \Throwable|null           $previous The decoder's refusal, if it refused.
	 * @throws IndexTooLarge With the code restore_blob_memory, always.
	 */
	public static function refuse_blob( array $context, ?\Throwable $previous = null ): never {
		IndexTooLarge::raise( 'The next blob of the restore does not fit beside the memory already in use.', $context + [ 'code' => 'restore_blob_memory' ], $previous );
	}

	/**
	 * Refuses a tree, the listing of a folder of a snapshot: downloading, opening or parsing it
	 * does not fit beside the memory in use. Raised before the tree is downloaded, when the decoder
	 * found its decoding more than the memory left, or while its entries are parsed; the context's
	 * moment says which (before_download, decoding or parsing), and its tree the tree's ID, which
	 * the job's log shows.
	 *
	 * @param array<string, int|string> $context  The tree, what was measured, and when.
	 * @param \Throwable|null           $previous The decoder's refusal, if it refused.
	 * @throws IndexTooLarge With the code tree_memory, always.
	 */
	public static function refuse_tree( array $context, ?\Throwable $previous = null ): never {
		IndexTooLarge::raise( 'A folder listing of the snapshot does not fit beside the memory already in use.', $context + [ 'code' => 'tree_memory' ], $previous );
	}

	/**
	 * What downloading a stored blob into memory takes beside the memory in use, at most: the
	 * copies of the answer's body that WordPress' HTTP API holds at once (DOWNLOAD_COPIES), each
	 * with a page for the headers in front of it. Those that go into blocks count in new blocks,
	 * as blob() counts the strings of opening a blob; the others as memory of their own.
	 *
	 * @param int $bytes Stored length of the blob.
	 * @return int Bytes.
	 */
	public static function download( int $bytes ): int {
		$bytes += self::BLOCK_PAGE;
		if ( ! self::in_block( $bytes ) ) {
			return self::DOWNLOAD_COPIES * self::own( $bytes );
		}
		$space = new PageSpace();
		for ( $copy = 0; $copy < self::DOWNLOAD_COPIES; ++$copy ) {
			$space->put( self::pages( $bytes ) );
		}
		return $space->blocks() * self::BLOCK;
	}

	/**
	 * What loading a stored blob into memory and opening it takes beside the memory in use, at
	 * most (Engine\Repository::load_blob()): its download (download()), whose copies but the one
	 * that is opened are let go before it is opened, or opening it (blob()), whichever is more.
	 * The plain bound of plainly_fits() holds both: four times the memory of the stored bytes, at
	 * least a block each, is no less than the download's copies.
	 *
	 * @param PackEntry $entry Index entry of the blob.
	 * @param int       $room  What may be taken (measure()).
	 * @return int Bytes.
	 */
	public static function loaded_blob( PackEntry $entry, int $room = PHP_INT_MAX ): int {
		return max( self::download( $entry->length ), self::blob( $entry, $room ) );
	}

	/**
	 * What a backup's writing the listing of a folder (a tree) takes beside the memory in use, at
	 * most (Engine\Backup\BackupRun): what sealing the listing holds at once (Crypto\Cipher::seal()),
	 * the listing, its ciphertext, one byte longer as openssl_encrypt() makes it, the ciphertext
	 * behind the nonce, and that with the tag, which can be a copy as it grows, beside Poly1305's
	 * pages. The other moments of the write take no more: before, the folder's entries as saved,
	 * a line each, and the listing made of them, two strings no longer than the listing; after,
	 * where the sealed listing fills a pack by itself and is uploaded at once, the listing and
	 * PACK_COPIES copies of the pack (the pack's blobs, the finished pack and the transport's
	 * copy), each 73 bytes longer than the sealed listing, which Poly1305's pages outweigh. A pack
	 * that the listing joins grows by it as by any blob, which the pack size leaves room for
	 * (pack_size()); an open pack that it would not join is uploaded before the listing is made
	 * (Engine\BlobStore::make_room()). The strings that go into blocks count in new blocks, as
	 * download() counts them, the others as memory of their own.
	 *
	 * @param int $length Length of the listing: its entries' lines, and 12 bytes.
	 * @return int Bytes.
	 */
	public static function tree_write( int $length ): int {
		$space = new PageSpace();
		$own   = 0;
		foreach ( [ $length, $length + 1, $length + 16, $length + Cipher::OVERHEAD ] as $bytes ) {
			if ( self::in_block( $bytes ) ) {
				$space->put( self::pages( $bytes ) );
			} else {
				$own += self::own( $bytes );
			}
		}
		$space->put( self::POLY1305_PAGES );
		return $own + $space->blocks() * self::BLOCK;
	}

	/**
	 * Makes sure that a backup's writing the listing of a folder fits beside the memory in use
	 * (measure()), once more after PHP gave back what it keeps; otherwise the folder is refused as
	 * one whose listing does not fit into the memory left, with its path, before the listing is
	 * read (Engine\Backup\BackupRun). The job's log names the folder.
	 *
	 * @param string $folder Path of the folder.
	 * @param int    $bytes  What writing its listing takes (tree_write()).
	 * @throws IndexTooLarge With the code backup_folder_memory if it does not fit.
	 */
	public function fit_folder( string $folder, int $bytes ): void {
		$room = $this->measure();
		if ( $bytes > $room ) {
			$room = $this->measure( true );
		}
		if ( $bytes > $room ) {
			IndexTooLarge::raise(
				'The listing of a folder does not fit beside the memory already in use.',
				[
					'folder'       => $folder,
					'memory_limit' => $this->limit,
					'available'    => $room,
					'tree_bytes'   => $bytes,
					'moment'       => 'writing',
					'code'         => 'backup_folder_memory',
				]
			);
		}
	}

	/**
	 * The pack size a backup can afford with the memory that is free now.
	 *
	 * @param int $wanted Configured pack size in bytes.
	 * @return int The configured size, or a smaller one that fits; never below the smallest pack.
	 */
	public function pack_size( int $wanted ): int {
		$affordable = intdiv( $this->limit - self::reserved() - self::WORKING_BYTES, self::PACK_COPIES );
		return min( $wanted, max( self::SMALLEST_PACK, $affordable ) );
	}

	/**
	 * What opening a blob takes (blob()), with the first strings that go into blocks, in the
	 * order opening makes them, in pages that PHP has free, and the others in new blocks, beside
	 * the caller's small allocations in the pages that they leave and page by page beyond.
	 *
	 * @param PackEntry $entry  The blob.
	 * @param int       $free   How many of its strings that go into blocks PHP's free pages take.
	 * @param int       $beside Bytes that the caller makes beside the strings in small allocations.
	 * @return int Bytes.
	 */
	private static function blob_with( PackEntry $entry, int $free, int $beside = 0 ): int {
		$frame = $entry->length - Cipher::OVERHEAD;
		$space = new PageSpace();
		$made  = 0;
		$own   = 0;
		$freed = [];
		foreach ( [ $entry->length, $frame ] as $bytes ) {
			if ( ! self::in_block( $bytes ) ) {
				$own += self::own( $bytes );
				continue;
			}
			// Let go before the frame is decoded: a run of free pages of its length.
			$freed[] = self::pages( $bytes );
			if ( $made++ >= $free ) {
				$space->put( self::pages( $bytes ) );
			}
		}
		// Counted as kept until the plaintext is made: PHP lets them go before, but a small
		// allocation in between can cut the run that they leave.
		if ( $made++ >= $free ) {
			$space->put( self::POLY1305_PAGES );
		}
		$plain = 0;
		if ( ! self::in_block( $frame + 1 ) ) {
			$plain = self::own( $frame + 1 );
		} elseif ( $made++ >= $free ) {
			$space->put( self::pages( $frame + 1 ) );
		}
		$over  = $space->fill( intdiv( $beside + self::BLOCK_PAGE - 1, self::BLOCK_PAGE ) );
		$taken = $space->blocks() * self::BLOCK + $over * self::BLOCK_PAGE;
		$need  = $taken + $own + $plain;
		if ( self::decoded( $entry ) ) {
			$need = max( $need, $taken + $plain + self::decoder( $entry->uncompressed_length, null, max( 0, $free - $made ), $freed ) );
		}
		return $need;
	}

	/**
	 * What decoding takes (decoding()): a buffer that goes into a block takes a run that the
	 * stored bytes or the ciphertext left where one is as long, the shortest such run first, as
	 * PHP itself chooses; of the others, the first ones in pages that PHP has free, and the rest
	 * in new blocks. A buffer that PHP's free pages take is taken to use up such a run where one
	 * fits, so that the runs left for the later buffers are never more than PHP has left.
	 *
	 * @param int         $content Uncompressed length of the blob.
	 * @param string|null $version Version of the zstd extension; the one PHP has loaded if null.
	 * @param int         $free    How many of the buffers that go into blocks PHP's free pages take.
	 * @param list<int>   $freed   Pages of the runs that the blob's strings left.
	 * @return int Bytes.
	 */
	private static function decoder( int $content, ?string $version, int $free, array $freed ): int {
		$space = new PageSpace();
		$own   = 0;
		$made  = 0;
		sort( $freed, SORT_NUMERIC );
		foreach ( Compression::buffers( $content, $version ) as $bytes ) {
			if ( $bytes > self::LARGEST_IN_BLOCK ) {
				$own += self::rounded( $bytes );
				continue;
			}
			$pages  = PageSpace::pages( $bytes );
			$placed = $made++ < $free;
			foreach ( $freed as $run => $left ) {
				if ( $pages <= $left ) {
					unset( $freed[ $run ] );
					$placed = true;
					break;
				}
			}
			if ( ! $placed ) {
				$space->put( $pages );
			}
		}
		return max( Compression::requires( $content, $version ) + Compression::RESERVE, $space->blocks() * self::BLOCK + $own );
	}

	/**
	 * How many of the strings of opening a blob that go into blocks PHP's free pages take
	 * (blob()): they are made in the order opening makes them and at least as long, and let go
	 * again; the asking stops at the first one for which PHP has reserved more than the given
	 * figure.
	 *
	 * @param PackEntry $entry    The blob.
	 * @param int       $baseline What PHP may have reserved.
	 * @return int The strings that PHP placed without reserving more.
	 */
	private static function placed( PackEntry $entry, int $baseline ): int {
		$grew   = static fn (): bool => memory_get_usage( true ) > $baseline;
		$frame  = $entry->length - Cipher::OVERHEAD;
		$placed = 0;
		$stored = '';
		if ( self::in_block( $entry->length ) ) {
			$stored = str_repeat( "\0", $entry->length );
			if ( $grew() ) {
				return $placed;
			}
			++$placed;
		}
		$cipher = '';
		if ( self::in_block( $frame ) ) {
			$cipher = str_repeat( "\0", $frame );
			if ( $grew() ) {
				return $placed;
			}
			++$placed;
		}
		// Poly1305's slice and the two arrays of its words, as one run of their pages: wherever it
		// fits, the three of them fit. Kept until the plaintext is made, as the count keeps them.
		$poly = str_repeat( "\0", self::POLY1305_PAGES * self::BLOCK_PAGE - 32 );
		if ( $grew() ) {
			return $placed;
		}
		++$placed;
		$plain = '';
		if ( self::in_block( $frame + 1 ) ) {
			$plain = str_repeat( "\0", $frame + 1 );
			if ( $grew() ) {
				return $placed;
			}
			++$placed;
		}
		unset( $poly, $cipher, $stored );
		$buffers = [];
		if ( self::decoded( $entry ) ) {
			foreach ( Compression::buffers( $entry->uncompressed_length ) as $bytes ) {
				if ( $bytes <= self::LARGEST_IN_BLOCK ) {
					$buffers[] = str_repeat( "\0", max( 1, $bytes - 32 ) );
					if ( $grew() ) {
						return $placed;
					}
					++$placed;
				}
			}
		}
		unset( $buffers, $plain );
		return $placed;
	}

	/**
	 * Rounds memory of its own up to the page PHP rounds it to (page()).
	 *
	 * @param int $bytes Bytes PHP asks for.
	 * @return int Bytes.
	 */
	private static function rounded( int $bytes ): int {
		$page = self::page();
		return intdiv( $bytes + $page - 1, $page ) * $page;
	}

	/**
	 * Raises the error if a measure of memory is beyond what the index may take.
	 *
	 * @param int    $bytes   Memory in use, or memory reserved.
	 * @param string $measure Name of the measure in the error's context: in_use or reserved.
	 * @throws IndexTooLarge If it is.
	 */
	private function refuse_beyond( int $bytes, string $measure ): void {
		$room = $this->limit - self::WORKING_BYTES - self::PACK_COPIES * self::SMALLEST_PACK;
		if ( $bytes > $room ) {
			IndexTooLarge::raise(
				'The index of the repository does not fit into the memory this host allows.',
				[
					'memory_limit' => $this->limit,
					$measure       => $bytes,
					'room'         => $room,
				]
			);
		}
	}

	/**
	 * The memory PHP has reserved once it has given back the blocks that are free altogether.
	 *
	 * @return int Bytes.
	 */
	private static function reserved(): int {
		gc_mem_caches();
		return memory_get_usage( true );
	}

	/**
	 * Measures the page that PHP rounds memory of its own up to: by how much the reserved
	 * memory grows for a string of a block's size, which is too large for a block. Where that
	 * string would not fit beside the memory in use, or the measure is disturbed, the largest
	 * page that Linux uses is assumed.
	 *
	 * @return int Bytes.
	 */
	private static function measure_page(): int {
		$limit = ini_parse_quantity( ini_get( 'memory_limit' ) );
		if ( $limit > 0 && $limit - memory_get_usage( true ) < 2 * self::BLOCK ) {
			return 65536;
		}
		$before = memory_get_usage( true );
		$probe  = str_repeat( "\0", self::BLOCK );
		$grown  = memory_get_usage( true ) - $before;
		unset( $probe );
		$size = self::string_size( self::BLOCK );
		foreach ( [ 4096, 16384, 65536 ] as $page ) {
			if ( intdiv( $size + $page - 1, $page ) * $page === $grown ) {
				return $page;
			}
		}
		return 65536;
	}
}
