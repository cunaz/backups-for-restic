<?php
/**
 * Optional zstd support.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Format;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Support\PageSpace;

defined( 'ABSPATH' ) || exit;

/**
 * Decompresses zstd data when the PECL zstd extension is installed. Without it, repositories
 * that contain compressed data cannot be read (ADR 0019).
 *
 * Before a frame is decoded, the memory its decoding takes must fit into what PHP's memory
 * limit leaves. ext-zstd decodes a frame that declares its size into an output buffer of that
 * size and appends the buffer to the string it returns: 0.16 to 0.18 hold two copies of the
 * content at once, 0.15 three, as it copies its result once more (buffers(), copies(); measured
 * with ext-zstd 0.15.2 and 0.18.0, ADR 0019). In a heap whose blocks have no free page left, the
 * buffers that go into a block take new blocks of 2 MiB, which near 1 MiB of content is more
 * than the copies (frame()). A frame without a declared size goes through a small buffer into a
 * string that grows by reallocation, and libzstd allocates its window outside PHP's limit; such a
 * frame keeps a bound of four times the larger of its window and the output its blocks allow.
 *
 * A frame that does not fit is refused with InsufficientDecodingMemory: a capacity limit, which
 * its callers keep apart from damage. Data that exceeds the absolute limit, or a frame that
 * declares more, is a FormatException. Both carry the code decompression_limit.
 */
final class Compression {

	/** Largest decompressed object accepted from the server (restic blobs are at most 8 MiB). */
	public const int MAX_DECOMPRESSED_SIZE = 134217728;

	/** Memory that stays free beside a decoder, for allocation rounding and reporting a refusal. */
	public const int RESERVE = 2097152;

	/**
	 * The first output buffer of the zstd extension (ZSTD_DStreamOutSize()), which it grows to the
	 * content a frame declares.
	 */
	public const int DECODER_BUFFER = 131072;

	/**
	 * What decoding takes for content of less than 256 bytes, which restic writes without a declared
	 * size and with a window of 1 KiB: four times the window (needed()).
	 */
	private const int SMALL_FRAME = 4096;

	/**
	 * Whether compressed repositories can be read on this server.
	 *
	 * @return bool True if the zstd extension is loaded.
	 */
	public static function available(): bool {
		return function_exists( 'zstd_uncompress' );
	}

	/**
	 * The largest frame an encoder writes for content of the given size: libzstd's
	 * ZSTD_COMPRESSBOUND. Content that does not compress is stored in raw blocks, each with a
	 * header of its own, so its frame is larger than the content itself.
	 *
	 * @param int $size Content size in bytes.
	 * @return int Frame size in bytes.
	 */
	public static function bound( int $size ): int {
		return $size + ( $size >> 8 ) + ( $size < 131072 ? ( 131072 - $size ) >> 11 : 0 );
	}

	/**
	 * Decompresses zstd data.
	 *
	 * @param string                     $data     Compressed bytes.
	 * @param int|null                   $expected Content length supplied by the pack entry, if present.
	 * @param (\Closure(int): void)|null $reserve  Told, before each frame is decoded, how many bytes its decoding takes beside the memory in use; may refuse.
	 * @return string Decompressed bytes.
	 * @throws UnsupportedRepository If zstd is unavailable.
	 * @throws InsufficientDecodingMemory If decoding does not fit into the memory that PHP's limit leaves.
	 * @throws FormatException If the data is not valid zstd or too large.
	 */
	public static function decompress( string $data, ?int $expected = null, ?\Closure $reserve = null ): string {
		if ( ! self::available() ) {
			throw new UnsupportedRepository( 'The repository contains compressed data and PHP lacks the zstd extension.' );
		}
		if ( null !== $expected && $expected > self::MAX_DECOMPRESSED_SIZE ) {
			FormatException::raise( 'The uncompressed blob exceeds the decompression limit.', [ 'code' => 'decompression_limit' ] );
		}
		if ( null !== $expected && self::frame( $expected ) > self::free_memory() ) {
			InsufficientDecodingMemory::raise( 'The uncompressed blob exceeds the decompression limit.', [ 'code' => 'decompression_limit' ] );
		}
		$output = '';
		$start  = 0;
		$length = strlen( $data );
		do {
			$frame = ZstdFrame::read( $data, $start, self::MAX_DECOMPRESSED_SIZE - strlen( $output ) );
			if ( ! $frame->skip ) {
				if ( null !== $expected && null !== $frame->size && $frame->size > $expected - strlen( $output ) ) {
					throw new FormatException( 'Decompressed blob has an unexpected length.' );
				}
				$whole  = 0 === $start && $frame->end === $length;
				$needed = self::needed( $frame, $whole ? 0 : $frame->end - $start, strlen( $output ) );
				if ( null !== $reserve ) {
					$reserve( $needed );
				}
				if ( $needed > self::free_memory() ) {
					InsufficientDecodingMemory::raise( 'The compressed frame exceeds the available decoding memory.', [ 'code' => 'decompression_limit' ] );
				}
				$bytes = $whole ? $data : substr( $data, $start, $frame->end - $start );
				$part  = self::decode_frame( $bytes );
				if ( ( null !== $frame->size && $frame->size !== strlen( $part ) ) || strlen( $part ) > $frame->bound ) {
					throw new FormatException( 'The zstd frame has an unexpected content length.' );
				}
				$output .= $part;
				unset( $part, $bytes );
			}
			$start = $frame->end;
		} while ( $start < $length );
		if ( null !== $expected && $expected !== strlen( $output ) ) {
			throw new FormatException( 'Decompressed blob has an unexpected length.' );
		}
		return $output;
	}

	/**
	 * What decoding content of the given length takes beside the memory in use and the reserve, in
	 * a frame as restic writes it: what the decoder requires (requires()), or where more, what its
	 * buffers take where PHP's blocks have no free page for them (frame()). A frame of another writer
	 * can take more; decompress() measures it before it decodes.
	 *
	 * @param int         $content Uncompressed length.
	 * @param string|null $version Version of the zstd extension; the one PHP has loaded if null.
	 * @return int Bytes.
	 */
	public static function decoding( int $content, ?string $version = null ): int {
		return max( self::frame( $content, $version ), self::SMALL_FRAME );
	}

	/**
	 * What the decoder requires free beside the memory in use and the reserve to decode content of
	 * the given length in a frame as restic writes it, apart from the blocks of PHP's memory that its
	 * buffers take: the copies of the content that the zstd extension holds at once (copies()).
	 * restic writes content of less than 256 bytes without a declared size and with a window of
	 * 1 KiB, which counts four times (needed()). The engine's count of a blob adds the blocks itself,
	 * where PHP's free pages can take them (Engine\MemoryBudget::blob()); the decoder's guard counts
	 * them as new ones (frame()).
	 *
	 * @param int         $content Uncompressed length.
	 * @param string|null $version Version of the zstd extension; the one PHP has loaded if null.
	 * @return int Bytes.
	 */
	public static function requires( int $content, ?string $version = null ): int {
		return max( self::copies( $version ) * $content, self::SMALL_FRAME );
	}

	/**
	 * How many copies of the content the zstd extension holds at once while it decodes a frame that
	 * declares it: 0.16 to 0.18 two, the output buffer and the string they return; 0.15 three, as it
	 * copies that string once more (buffers()). Earlier versions decode into one string of the
	 * content, which two cover.
	 *
	 * @param string|null $version Version of the zstd extension; the one PHP has loaded if null.
	 * @return int Copies.
	 */
	public static function copies( ?string $version = null ): int {
		return self::copies_out( $version ?? self::version() ) ? 3 : 2;
	}

	/**
	 * The buffers that the zstd extension makes to decode a frame that declares its content,
	 * counted as if they existed at once: its first output buffer (DECODER_BUFFER), which it grows
	 * to the content, so that a block the first one took can stay reserved beside the grown one;
	 * and the smart_str it appends the output to and returns, of whole pages of the content and 25
	 * bytes (0.16 to 0.18; earlier versions decode into one string of the content, which these
	 * cover). 0.15 appends to a smart_string instead, of whole pages of the content and a byte, and
	 * copies the result out of it into a string of its own: three times the content where the others
	 * take twice. The version is what PHP reports for the loaded extension (phpversion( 'zstd' ));
	 * without one, as on a host without the extension, the later versions count. This is the one
	 * place that knows the versions: the decoder's guard (decompress()), the index budget's check of
	 * a compressed index file, which the guard tells what decoding takes, and the engine's count of
	 * a blob read it.
	 *
	 * @param int         $content Content length the frame declares.
	 * @param string|null $version Version of the zstd extension; the one PHP has loaded if null.
	 * @return list<int> Bytes of each buffer.
	 */
	public static function buffers( int $content, ?string $version = null ): array {
		$buffers = [ self::DECODER_BUFFER ];
		if ( $content > self::DECODER_BUFFER ) {
			$buffers[] = $content;
		}
		if ( self::copies_out( $version ?? self::version() ) ) {
			$buffers[] = self::whole_pages( $content + 1 );
			$buffers[] = ( $content + 25 + 7 ) & ~7;
		} else {
			$buffers[] = self::whole_pages( $content + 25 );
		}
		return $buffers;
	}

	/**
	 * What the decoder asks to be free beside the memory in use and the reserve before it decodes a
	 * frame that declares its size: the copies of the content that the zstd extension holds at once
	 * (copies()), or where more, what its buffers (buffers()) take where PHP's blocks have no free
	 * page for them, less the reserve: those that go into a block in new blocks, together where they
	 * fit (Support\PageSpace), the others in memory of their own by their length. From 1,044,481
	 * bytes of content the buffers take two new blocks, where twice the content and the reserve fall
	 * short of them by up to 8,190 bytes, and with ext-zstd 0.15 three, by up to about 1 MiB more
	 * than three copies (measured, ADR 0019). The page that memory of its own is rounded up to is
	 * left to the reserve: the first buffer takes a block of its own here, and of a frame too large
	 * for a block it leaves that block once the output has moved to memory of its own, a block that
	 * PHP gives back before it refuses an allocation.
	 *
	 * @param int         $size    Content length the frame declares.
	 * @param string|null $version Version of the zstd extension; the one PHP has loaded if null.
	 * @return int Bytes.
	 */
	private static function frame( int $size, ?string $version = null ): int {
		$version ??= self::version();
		$space     = new PageSpace();
		$own       = 0;
		foreach ( self::buffers( $size, $version ) as $bytes ) {
			if ( $bytes > PageSpace::LARGEST ) {
				$own += $bytes;
			} else {
				$space->put( PageSpace::pages( $bytes ) );
			}
		}
		return max( self::copies( $version ) * $size, $space->blocks() * PageSpace::BLOCK + $own - self::RESERVE );
	}

	/**
	 * The version of the zstd extension that PHP has loaded, as it reports it.
	 *
	 * @return string Version; empty without the extension.
	 */
	private static function version(): string {
		return (string) phpversion( 'zstd' );
	}

	/**
	 * Whether the zstd extension of the given version copies its output out of a smart_string into
	 * a string of its own: 0.15 does.
	 *
	 * @param string $version Version of the zstd extension.
	 * @return bool Whether it does.
	 */
	private static function copies_out( string $version ): bool {
		return str_starts_with( $version, '0.15.' );
	}

	/**
	 * What PHP's smart strings reserve for the given bytes: whole pages of 4 KiB, or 256 bytes for
	 * a few.
	 *
	 * @param int $bytes Bytes of the string and its header.
	 * @return int Bytes.
	 */
	private static function whole_pages( int $bytes ): int {
		return $bytes > 256 ? PageSpace::pages( $bytes ) * PageSpace::PAGE : 256;
	}

	/**
	 * The bytes that decoding a frame takes beside the memory in use. The decoder takes what a frame
	 * that declares its size asks for (frame()), or four times the larger of the window and the
	 * block bound of a frame without one. A frame that is not the whole input is copied out of it
	 * first, and appending the output of a later frame to what came before can copy that once.
	 *
	 * @param ZstdFrame $frame   A frame that is not skippable.
	 * @param int       $copy    Bytes copied out of the input to decode it; 0 for the whole input.
	 * @param int       $decoded Bytes decoded from the frames before it.
	 * @return int Bytes.
	 */
	private static function needed( ZstdFrame $frame, int $copy, int $decoded ): int {
		$decoder = null === $frame->size ? 4 * max( $frame->bound, $frame->window ) : self::frame( $frame->size );
		return $copy + $decoded + $decoder;
	}

	/**
	 * The bytes PHP can still allocate below its memory limit, less the reserve. PHP counts
	 * against its limit the memory it has reserved, so that is what is subtracted.
	 *
	 * @return int Bytes, negative when less than the reserve is left; PHP_INT_MAX if PHP does not limit memory.
	 */
	public static function free_memory(): int {
		$limit = ini_parse_quantity( ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return PHP_INT_MAX;
		}
		return $limit - memory_get_usage( true ) - self::RESERVE;
	}

	/**
	 * Converts native decoder warnings into the format error used by jobs and checks.
	 *
	 * @param string $frame A complete zstd frame.
	 * @return string Decoded bytes.
	 * @throws FormatException If the native decoder rejects the frame.
	 */
	private static function decode_frame( string $frame ): string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- The native decoder reports invalid input through E_WARNING.
		set_error_handler( static fn (): never => throw new FormatException( 'Compressed repository data is invalid.' ), E_WARNING );
		try {
			$result = call_user_func( 'zstd_uncompress', $frame );
		} finally {
			restore_error_handler();
		}
		if ( ! is_string( $result ) ) {
			throw new FormatException( 'Compressed repository data is invalid.' );
		}
		return $result;
	}
}
