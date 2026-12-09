<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Format;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InsufficientDecodingMemory;
use BackupsForRestic\Format\Chunker\RabinChunker;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Unpacked;
use BackupsForRestic\Format\ZstdFrame;
use BackupsForRestic\Tests\Support\BuiltFrame;
use BackupsForRestic\Tests\Support\ResticFrame;
use BackupsForRestic\Tests\Support\ResticIndexFile;
use BackupsForRestic\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CompressionTest extends TestCase {

	private const int MIB = 1048576;

	/** A raw last block holding "books", in a streamed frame with a 1 KiB window. */
	private const string STREAMED = "\x28\xb5\x2f\xfd\x00\x00\x29\x00\x00books";

	/** The same block in a single-segment frame that declares its five bytes. */
	private const string SIZED = "\x28\xb5\x2f\xfd\x20\x05\x29\x00\x00books";

	/** A skippable frame with three bytes of padding. */
	private const string PADDING = "\x50\x2a\x4d\x18\x03\x00\x00\x00pad";

	/** A 1 KiB window and two RLE blocks producing 600 and 700 bytes. */
	private const string RLE_STREAM = "\x28\xb5\x2f\xfd\x00\x00\xc2\x12\x00a\xe3\x15\x00b";

	/**
	 * What WordPress 7.1.5 on PHP 8.3 had reserved once it was loaded, in every tick of the CI
	 * memory runs on acaecdc (ADR 0019).
	 */
	private const int WORDPRESS = 34 * self::MIB;

	/**
	 * PHP's memory limit when the test started.
	 *
	 * @var string
	 */
	private string $memory_limit = '';

	protected function setUp(): void {
		$this->memory_limit = (string) ini_get( 'memory_limit' );
	}

	protected function tearDown(): void {
		self::limit_memory( $this->memory_limit );
	}

	/**
	 * Sets PHP's memory limit; tearDown() restores it.
	 *
	 * @param int|string $value Bytes, or -1 for no limit.
	 */
	private static function limit_memory( int|string $value ): void {
		// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- The decoder reads PHP's own limit; this test without WordPress sets it as a host would.
		if ( false === ini_set( 'memory_limit', (string) $value ) ) {
			throw new \LogicException( 'PHP did not accept the memory limit.' );
		}
	}

	/**
	 * Sets PHP's memory limit so that exactly the given number of bytes beyond the reserve can
	 * still be allocated. Setting the limit can itself reserve memory, so it is set again until
	 * the reserved memory stays the same.
	 *
	 * @param int $bytes Bytes that are free afterwards.
	 */
	private static function leave_free( int $bytes ): void {
		do {
			$reserved = memory_get_usage( true );
			self::limit_memory( $reserved + Compression::RESERVE + $bytes );
		} while ( memory_get_usage( true ) !== $reserved );
	}

	public function test_streamed_and_concatenated_frames_include_every_byte(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$padding = "\x50\x2a\x4d\x18" . pack( 'V', 3 ) . 'pad';
		self::assertSame( 'booksbooks', Compression::decompress( self::STREAMED . $padding . self::STREAMED, 10 ) );
		self::assertSame( '', Compression::decompress( $padding ) );
	}

	public function test_frame_size_and_window_are_checked_before_decoding(): void {
		$frame = "\x28\xb5\x2f\xfd\x20\x05\x29\x00\x00books";
		self::assertSame( 5, ZstdFrame::read( $frame, 0, 5 )->size );
		foreach ( [ $frame, self::STREAMED ] as $encoded ) {
			try {
				ZstdFrame::read( $encoded, 0, 4 );
				self::fail( 'The frame exceeds the four-byte budget.' );
			} catch ( FormatException $error ) {
				self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
			}
		}
	}

	/** @return iterable<string, array{string, int}> */
	public static function streamed_frame_limits(): iterable {
		// A 2 KiB window plus one eighth, carrying just five raw bytes: the window takes memory,
		// which Compression counts for a frame without a declared size (decoding_needs()), not
		// output.
		yield 'fractional window' => [ "\x28\xb5\x2f\xfd\x00\x09\x29\x00\x00books", 5 ];
		// A 1 KiB window and two RLE blocks producing 600 and 700 bytes.
		yield 'sum across blocks' => [ "\x28\xb5\x2f\xfd\x00\x00\xc2\x12\x00a\xe3\x15\x00b", 1300 ];
	}

	#[DataProvider( 'streamed_frame_limits' )]
	public function test_streaming_preflight_accepts_the_exact_output_budget( string $data, int $budget ): void {
		$frame = ZstdFrame::read( $data, 0, $budget );
		self::assertNull( $frame->size );
		self::assertSame( strlen( $data ), $frame->end );
		try {
			ZstdFrame::read( $data, 0, $budget - 1 );
			self::fail( 'The preflight accepted one byte less than the required capacity.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
	}

	/** @return iterable<string, array{string, int, int}> */
	public static function frame_bounds(): iterable {
		yield 'raw block, single segment' => [ self::SIZED, 5, 0 ];
		yield 'raw block, 1 KiB window' => [ self::STREAMED, 5, 1024 ];
		yield 'raw block, window and one eighth of 2 KiB' => [ "\x28\xb5\x2f\xfd\x00\x09\x29\x00\x00books", 5, 2304 ];
		yield 'two RLE blocks' => [ self::RLE_STREAM, 1300, 1024 ];
		// A compressed block may regenerate 128 KiB, the limit below a 1 MiB window.
		yield 'compressed block, 1 MiB window' => [ "\x28\xb5\x2f\xfd\x00\x50\x0d\x00\x00x", 131072, 1048576 ];
	}

	#[DataProvider( 'frame_bounds' )]
	public function test_the_preflight_reports_the_output_bound_and_the_window( string $data, int $bound, int $window ): void {
		$frame = ZstdFrame::read( $data, 0, Compression::MAX_DECOMPRESSED_SIZE );
		self::assertFalse( $frame->skip );
		self::assertSame( $bound, $frame->bound );
		self::assertSame( $window, $frame->window );
	}

	/** @return iterable<string, array{string, int}> */
	public static function sized_frames(): iterable {
		$raw = "\x29\x00\x00books";
		// The optional dictionary IDs are zero. The frames need no external dictionary.
		yield 'one-byte ID and size' => [ "\x21\x00\x05" . $raw, 5 ];
		yield 'two-byte ID and four-byte size' => [ "\xa2\x00\x00" . pack( 'V', 5 ) . $raw, 5 ];
		yield 'four-byte ID and eight-byte size' => [ "\xe3\x00\x00\x00\x00" . pack( 'V2', 5, 0 ) . $raw, 5 ];
		// The two-byte content size has a bias of 256. One byte encodes the RLE payload.
		yield 'two-byte size and RLE' => [ "\x60\x2c\x00\x63\x09\x00b", 300 ];
	}

	#[DataProvider( 'sized_frames' )]
	public function test_preflight_finds_the_next_frame_after_optional_header_fields( string $body, int $size ): void {
		$padding = "\x5f\x2a\x4d\x18" . pack( 'V', 3 ) . 'pad';
		$data    = $padding . "\x28\xb5\x2f\xfd" . $body . self::STREAMED;
		$skipped = ZstdFrame::read( $data, 0, 0 );
		self::assertTrue( $skipped->skip );
		self::assertSame( 0, $skipped->size );
		self::assertSame( 0, $skipped->bound );
		self::assertSame( 0, $skipped->window );
		self::assertSame( strlen( $padding ), $skipped->end );
		$frame = ZstdFrame::read( $data, $skipped->end, $size );
		self::assertFalse( $frame->skip );
		self::assertSame( $size, $frame->size );
		self::assertSame( strlen( $data ) - strlen( self::STREAMED ), $frame->end );
	}

	public function test_the_bias_of_a_two_byte_size_counts_against_the_capacity(): void {
		// Declares 256 + 44 = 300 bytes; its only block is an RLE block of one byte.
		$frame = "\x28\xb5\x2f\xfd\x60\x2c\x00\x0b\x00\x00b";
		self::assertSame( 300, ZstdFrame::read( $frame, 0, 300 )->size );
		$this->expectException( FormatException::class );
		$this->expectExceptionMessage( 'Compressed repository data exceeds the decompression limit.' );
		ZstdFrame::read( $frame, 0, 299 );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_envelopes(): iterable {
		yield 'truncated skippable payload' => [ "\x50\x2a\x4d\x18" . pack( 'V', 3 ) . 'ab' ];
		yield 'partial skippable magic' => [ "\x40\x2a\x4d\x18" . pack( 'V', 0 ) ];
		yield 'unknown magic with an otherwise complete frame' => [ "\x25\xb5\x2f\xfd\x20\x05\x29\x00\x00books" ];
		yield 'reserved frame header bit' => [ "\x28\xb5\x2f\xfd\x28\x05\x29\x00\x00books" ];
		yield 'reserved block type' => [ "\x28\xb5\x2f\xfd\x20\x01\x0f\x00\x00x" ];
	}

	#[DataProvider( 'invalid_envelopes' )]
	public function test_preflight_refuses_incomplete_or_reserved_frames( string $data ): void {
		$this->expectException( FormatException::class );
		ZstdFrame::read( $data, 0, 1024 );
	}

	public function test_a_content_checksum_is_part_of_its_frame(): void {
		$checksummed = "\x28\xb5\x2f\xfd\x24\x05\x29\x00\x00books\x1c\x6f\x78\xfd";
		$data        = $checksummed . self::STREAMED;
		$first       = ZstdFrame::read( $data, 0, 5 );
		self::assertSame( strlen( $checksummed ), $first->end );
		self::assertSame( strlen( $data ), ZstdFrame::read( $data, $first->end, 1024 )->end );
	}

	public function test_a_truncated_frame_never_returns_partial_plaintext(): void {
		$this->expectException( FormatException::class );
		ZstdFrame::read( substr( self::STREAMED, 0, -1 ), 0, 1024 );
	}

	public function test_a_native_checksum_warning_is_reported_as_a_format_error(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$frame = "\x28\xb5\x2f\xfd\x24\x05\x29\x00\x00books";
		$this->expectException( FormatException::class );
		Compression::decompress( $frame . "\x00\x00\x00\x00" );
	}

	public function test_the_pack_length_is_checked_even_for_an_unsized_frame(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$this->expectException( FormatException::class );
		Compression::decompress( self::STREAMED, 10 );
	}

	/** @return iterable<string, array{string, int, list<int>}> */
	public static function declared_sizes_beyond_the_pack_entry(): iterable {
		yield 'one frame' => [ self::SIZED, 4, [] ];
		// The first frame of 14 bytes is copied out and decoded; the second is not.
		yield 'the second frame' => [ self::SIZED . self::SIZED, 9, [ 14 + Compression::copies() * 5 ] ];
	}

	/**
	 * @param list<int> $reserved What was reserved before the refusal.
	 */
	#[DataProvider( 'declared_sizes_beyond_the_pack_entry' )]
	public function test_a_declared_size_beyond_the_pack_entry_is_refused_before_decoding( string $data, int $expected, array $reserved ): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$told = [];
		$tell = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
		};
		try {
			Compression::decompress( $data, $expected, $tell );
			self::fail( 'The frames declare more than the pack entry.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'Decompressed blob has an unexpected length.', $error->getMessage() );
		}
		self::assertSame( $reserved, $told, 'The frame beyond the entry was neither reserved for nor decoded.' );
	}

	/** @return iterable<string, array{string, list<int>, string}> */
	public static function decoding_needs(): iterable {
		// The copies of the content that the loaded zstd extension holds at once: two, or three
		// with ext-zstd 0.15 (Compression::copies()).
		$five = Compression::copies() * 5;
		yield 'the copies of a declared size' => [ self::SIZED, [ $five ], 'books' ];
		yield 'four times the window of a stream' => [ self::STREAMED, [ 4096 ], 'books' ];
		yield 'four times the blocks of a stream' => [ self::RLE_STREAM, [ 5200 ], str_repeat( 'a', 600 ) . str_repeat( 'b', 700 ) ];
		// Each frame of 14 bytes is copied out of the input, and appending the second frame's
		// output can copy the five bytes decoded before it.
		yield 'frames after padding' => [ self::PADDING . self::SIZED . self::SIZED, [ 14 + $five, 14 + 5 + $five ], 'booksbooks' ];
		yield 'a stream after a frame' => [ self::SIZED . self::STREAMED, [ 14 + $five, 14 + 5 + 4096 ], 'booksbooks' ];
	}

	/**
	 * @param list<int> $needs Bytes each frame takes.
	 */
	#[DataProvider( 'decoding_needs' )]
	public function test_each_frame_says_what_decoding_it_takes_before_it_is_decoded( string $data, array $needs, string $content ): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$told = [];
		$tell = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
		};
		self::assertSame( $content, Compression::decompress( $data, null, $tell ) );
		self::assertSame( $needs, $told );
	}

	/**
	 * @param list<int> $needs Bytes each frame takes.
	 */
	#[DataProvider( 'decoding_needs' )]
	public function test_a_frame_decodes_with_exactly_what_it_takes_free_and_is_refused_one_byte_short( string $data, array $needs, string $content ): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$told    = [];
		$exactly = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
			self::leave_free( $bytes );
		};
		self::assertSame( $content, Compression::decompress( $data, null, $exactly ) );
		self::assertSame( $needs, $told );

		$short = static function ( int $bytes ): void {
			self::leave_free( $bytes - 1 );
		};
		try {
			Compression::decompress( $data, null, $short );
			self::fail( 'A frame was decoded with one byte less than it takes.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'The compressed frame exceeds the available decoding memory.', $error->getMessage() );
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
	}

	/**
	 * A frame of 1,100 compressed blocks of 4,000 bytes declares 4.4 MB; under its window of
	 * 512 KiB each block may regenerate 128 KiB, 137.5 MiB in all. The extension decodes it into a
	 * buffer of the declared size, as any frame that declares its size, and libzstd ends a frame
	 * whose blocks would go beyond it.
	 */
	public function test_a_frame_of_many_small_blocks_decodes_with_what_its_declared_size_takes(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$frame   = BuiltFrame::small_blocks( 4400000, 4000, true, BuiltFrame::WINDOW_512_KIB );
		$content = BuiltFrame::small_blocks_content( 4400000, 4000 );
		$told    = [];
		$exactly = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
			self::leave_free( $bytes );
		};
		self::assertSame( $content, Compression::decompress( $frame, 4400000, $exactly ) );
		self::assertSame( [ Compression::decoding( 4400000 ) ], $told );

		$short = static function ( int $bytes ): void {
			self::leave_free( $bytes - 1 );
		};
		try {
			Compression::decompress( $frame, 4400000, $short );
			self::fail( 'The frame was decoded with a byte less than its declared size takes.' );
		} catch ( InsufficientDecodingMemory $error ) {
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}

		// One byte more than the frame declares, in a block of five bytes instead of four, ends
		// the frame in libzstd.
		$longer = BuiltFrame::header( 8, null ) . BuiltFrame::literals( 'a', 4, false ) . BuiltFrame::literals( 'b', 5, true );
		self::assertSame( 8, ZstdFrame::read( $longer, 0, Compression::MAX_DECOMPRESSED_SIZE )->bound );
		$this->expectException( FormatException::class );
		$this->expectExceptionMessage( 'Compressed repository data is invalid.' );
		Compression::decompress( $longer );
	}

	/**
	 * A window takes memory for a frame without a declared size only: libzstd decodes a frame
	 * that declares its size in one pass into the extension's buffer of that size, and keeps no
	 * window of its own (measured with ext-zstd 0.18.0 and libzstd 1.5.7: decoding five bytes
	 * under a window of 128 MiB grew the process by less than 1 MiB).
	 */
	public function test_a_last_frame_whose_window_exceeds_what_is_left_of_128_mib_decodes(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$first = BuiltFrame::header( self::MIB, BuiltFrame::WINDOW_512_KIB ) . str_repeat( BuiltFrame::rle( 'x', 131072, false ), 7 ) . BuiltFrame::rle( 'x', 131072, true );
		$last  = BuiltFrame::header( 5, BuiltFrame::WINDOW_128_MIB ) . BuiltFrame::raw( 'books', true );
		$told  = [];
		$tell  = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
		};
		self::assertSame( str_repeat( 'x', self::MIB ) . 'books', Compression::decompress( $first . $last, null, $tell ) );
		self::assertSame( [ strlen( $first ) + Compression::decoding( self::MIB ), strlen( $last ) + self::MIB + Compression::copies() * 5 ], $told );
	}

	/**
	 * Without a declared size, libzstd keeps a window of its own, outside PHP's limit, which the
	 * decoder counts four times: a capacity refusal where the memory left is short, not damage.
	 */
	public function test_a_last_frame_without_a_declared_size_counts_its_window_against_the_memory_left(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$first = BuiltFrame::header( self::MIB, BuiltFrame::WINDOW_512_KIB ) . str_repeat( BuiltFrame::rle( 'x', 131072, false ), 7 ) . BuiltFrame::rle( 'x', 131072, true );
		$last  = BuiltFrame::header( null, BuiltFrame::WINDOW_128_MIB ) . BuiltFrame::raw( 'books', true );
		$told  = [];
		$tell  = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
			if ( 2 === count( $told ) ) {
				self::leave_free( $bytes - 1 );
			}
		};
		try {
			Compression::decompress( $first . $last, null, $tell );
			self::fail( 'The window of 128 MiB was decoded with a byte less than four times its size free.' );
		} catch ( InsufficientDecodingMemory $error ) {
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
		self::assertSame( strlen( $last ) + self::MIB + 4 * 128 * self::MIB, $told[1] );

		self::limit_memory( -1 );
		self::assertSame( str_repeat( 'x', self::MIB ) . 'books', Compression::decompress( $first . $last ) );
	}

	/**
	 * Up front, a pack entry needs what a frame that declares its content asks for: the copies of
	 * the content that the loaded zstd extension holds at once, two, or three with ext-zstd 0.15.
	 */
	public function test_a_pack_entry_is_refused_up_front_when_the_copies_of_its_size_are_not_free(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		self::leave_free( Compression::copies() * 5 );
		self::assertSame( 'books', Compression::decompress( self::SIZED, 5 ) );
		self::leave_free( Compression::copies() * 5 - 1 );
		try {
			Compression::decompress( self::SIZED, 5 );
			self::fail( 'Five bytes cannot be decoded with a byte less than their copies free.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'The uncompressed blob exceeds the decompression limit.', $error->getMessage() );
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
	}

	public function test_without_a_memory_limit_an_object_is_still_limited_to_128_mib(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		self::limit_memory( -1 );
		self::assertSame( 'books', Compression::decompress( self::SIZED ) );
		try {
			Compression::decompress( self::SIZED, Compression::MAX_DECOMPRESSED_SIZE + 1 );
			self::fail( 'A pack entry beyond 128 MiB was accepted.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'The uncompressed blob exceeds the decompression limit.', $error->getMessage() );
		}
		try {
			Compression::decompress( self::SIZED, Compression::MAX_DECOMPRESSED_SIZE );
			self::fail( 'The frame holds five bytes, not 128 MiB.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'Decompressed blob has an unexpected length.', $error->getMessage() );
		}
		// After five bytes, a frame that declares 128 MiB less four bytes goes beyond the limit.
		$large = "\x28\xb5\x2f\xfd\x80\x50" . pack( 'V', Compression::MAX_DECOMPRESSED_SIZE - 4 ) . "\x29\x00\x00books";
		try {
			Compression::decompress( self::SIZED . $large );
			self::fail( 'The two frames decode to more than 128 MiB.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'Compressed repository data exceeds the decompression limit.', $error->getMessage() );
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
	}

	public function test_a_frame_that_declares_more_than_php_can_allocate_is_refused_before_anything_is_allocated(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		// A content size of 64 MiB, a 1 MiB window and one raw block of five bytes: only a
		// decoder that believed the declared size would allocate it.
		$frame = "\x28\xb5\x2f\xfd\x80\x50" . pack( 'V', 64 * self::MIB ) . "\x29\x00\x00books";
		self::leave_free( 128 * self::MIB - 1 );
		memory_reset_peak_usage();
		$before = memory_get_usage();
		try {
			Compression::decompress( $frame );
			self::fail( 'Decoding the frame takes twice its declared size.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
		self::assertLessThan( self::MIB, memory_get_peak_usage() - $before, 'Nothing of the declared size was allocated.' );
	}

	/** @return iterable<string, array{bool}> */
	public static function native_decoders(): iterable {
		yield 'a frame that declares its size' => [ true ];
		yield 'a frame without a declared size' => [ false ];
	}

	/**
	 * The bound this class reserves rests on what ext-zstd allocates. If an installed version
	 * took more, this test fails before a job runs into PHP's limit. For a frame that declares its
	 * size the bound is the copies of the content that the loaded version holds at once, at their
	 * length (Compression::buffers()): the output buffer and the string that it returns, of whole
	 * pages, and with ext-zstd 0.15 the copy that it makes of that string; the first buffer of
	 * 128 KiB, which grows into the output buffer, is left to the reserve.
	 */
	#[DataProvider( 'native_decoders' )]
	public function test_the_native_decoder_takes_no_more_than_the_frame_says( bool $sized ): void {
		if ( ! Compression::available() || ! function_exists( 'zstd_compress_init' ) ) {
			self::markTestSkipped( 'Needs the zstd extension with its streaming functions.' );
		}
		// A limit of the test's own, relative to the memory in use (docs/04 §5.1). The frame
		// without a size asks for 32 MiB beside what is in use, four times its bound, and what
		// is in use is whatever the tests before left and a coverage collector holds: in the
		// initial run of a mutation gate, then under 128 MiB, that was 96 MiB once the suite had
		// grown, and the decoder refused the frame.
		self::limit_memory( memory_get_usage( true ) + 128 * self::MIB );
		// Random hex digits compress about two to one.
		$content = bin2hex( random_bytes( 4 * self::MIB ) );
		if ( $sized ) {
			$frame = (string) zstd_compress( $content, 3 );
		} else {
			// Fed in pieces, the encoder does not know the size and leaves it out of the header.
			$context = zstd_compress_init( 3 );
			self::assertNotFalse( $context );
			$frame = '';
			foreach ( str_split( $content, self::MIB ) as $piece ) {
				$frame .= (string) zstd_compress_add( $context, $piece, false );
			}
			$frame .= (string) zstd_compress_add( $context, '', true );
			unset( $context, $piece );
		}
		self::assertSame( $sized, null !== ZstdFrame::read( $frame, 0, Compression::MAX_DECOMPRESSED_SIZE )->size );
		$digest = hash( 'sha256', $content );
		unset( $content );
		$told = [];
		$tell = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
		};
		memory_reset_peak_usage();
		$before  = memory_get_usage();
		$decoded = Compression::decompress( $frame, null, $tell );
		$peak    = memory_get_peak_usage() - $before;
		self::assertSame( $digest, hash( 'sha256', $decoded ) );
		self::assertCount( 1, $told );
		if ( $sized ) {
			self::assertSame( array_sum( Compression::buffers( strlen( $decoded ) ) ) - Compression::DECODER_BUFFER, $told[0] );
			self::assertGreaterThanOrEqual( Compression::copies() * strlen( $decoded ), $told[0] );
		}
		// Within page rounding of the buffers and the bookkeeping of the call.
		self::assertLessThanOrEqual( $told[0] + 131072, $peak );
	}

	public function test_an_index_file_restic_wrote_in_one_frame_decodes_in_what_wordpress_leaves_of_128_mib(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		// Building the file needs more than the suite's limit leaves; decoding it does not.
		self::limit_memory( memory_get_usage( true ) + 128 * self::MIB );
		$json   = ResticIndexFile::json( ResticIndexFile::COMPRESSED_BLOBS );
		$frame  = (string) zstd_compress( $json, 3 );
		$size   = strlen( $json );
		$digest = hash( 'sha256', $json );
		unset( $json );
		self::assertGreaterThan( 21 * self::MIB, $size );
		self::assertSame( $size, ZstdFrame::read( $frame, 0, Compression::MAX_DECOMPRESSED_SIZE )->size );
		gc_mem_caches();
		// A request limited to 128 MiB, with WordPress loaded and the compressed file in memory.
		self::limit_memory( memory_get_usage( true ) + 128 * self::MIB - self::WORDPRESS - strlen( $frame ) );
		self::assertSame( $digest, hash( 'sha256', Compression::decompress( $frame ) ) );
	}

	/** @return iterable<string, array{int, int}> */
	public static function libzstd_bounds(): iterable {
		// ZSTD_COMPRESSBOUND: the content, a 256th of it, and below 128 KiB up to 64 bytes more.
		yield 'nothing' => [ 0, 64 ];
		yield 'one byte' => [ 1, 64 ];
		yield 'one byte less than a block' => [ 131071, 131582 ];
		yield 'one block' => [ 131072, 131584 ];
		yield 'a full chunk' => [ RabinChunker::MAX_SIZE, 8421376 ];
	}

	#[DataProvider( 'libzstd_bounds' )]
	public function test_the_largest_frame_of_some_content_is_the_bound_of_libzstd( int $size, int $bound ): void {
		self::assertSame( $bound, Compression::bound( $size ) );
	}

	public function test_frames_of_data_that_does_not_compress_stay_within_the_bound(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		foreach ( [ 1, 1000, 131071, 131072, 131073, 1048576 ] as $size ) {
			self::assertLessThanOrEqual( Compression::bound( $size ), strlen( (string) zstd_compress( random_bytes( $size ), 3 ) ) );
		}
	}

	public function test_a_full_chunk_in_the_frame_restic_writes_for_it_decodes(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$content = random_bytes( RabinChunker::MAX_SIZE );
		$frame   = ResticFrame::raw( $content );
		self::assertSame( RabinChunker::MAX_SIZE + 202, strlen( $frame ), 'The frame is 202 bytes longer than the chunk.' );
		self::assertLessThanOrEqual( Compression::bound( RabinChunker::MAX_SIZE ), strlen( $frame ) );
		$read = ZstdFrame::read( $frame, 0, Compression::MAX_DECOMPRESSED_SIZE );
		self::assertSame( [ RabinChunker::MAX_SIZE, RabinChunker::MAX_SIZE, 524288 ], [ $read->size, $read->bound, $read->window ] );
		self::assertSame( hash( 'sha256', $content ), hash( 'sha256', Compression::decompress( $frame, RabinChunker::MAX_SIZE ) ) );
	}

	/**
	 * The frames that restic 0.20.0 wrote at --compression max (bin/record-zstd-vectors.sh) are
	 * named by the SHA-256 of their content, for a blob its id, and decode to it with what each
	 * frame takes free.
	 */
	public function test_the_frames_restic_writes_at_its_highest_compression_decode_to_what_they_are_named_by(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$files = glob( Vectors::fixtures() . '/restic-0.20.0-zstd-max/*.zst' );
		self::assertNotFalse( $files );
		self::assertCount( 5, $files );
		foreach ( $files as $file ) {
			$name    = basename( $file, '.zst' );
			$exactly = static function ( int $bytes ): void {
				self::leave_free( $bytes );
			};
			$content = Compression::decompress( (string) file_get_contents( $file ), null, $exactly );
			self::assertSame( substr( $name, (int) strpos( $name, '-' ) + 1 ), hash( 'sha256', $content ), $name );
		}
	}

	public function test_an_unknown_encoding_byte_is_refused_before_anything_is_decompressed(): void {
		$this->expectException( FormatException::class );
		$this->expectExceptionMessage( 'Repository file uses an unknown encoding.' );
		Unpacked::decode( "\x05" . self::SIZED, 2 );
	}

	public function test_the_plaintext_is_let_go_before_its_compressed_bytes_are_decoded(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		// Eight MiB of random hex digits, about four MiB as zstd.
		$json   = '["' . bin2hex( random_bytes( 4 * self::MIB - 2 ) ) . '"]';
		$frame  = (string) zstd_compress( $json, 3 );
		$digest = hash( 'sha256', $json );
		unset( $json );
		memory_reset_peak_usage();
		$before = memory_get_usage();
		// Passed as a temporary value, as the repository passes the decrypted file.
		$decoded = Unpacked::decode( "\x02" . $frame, 2 );
		$peak    = memory_get_peak_usage() - $before;
		self::assertSame( $digest, hash( 'sha256', $decoded ) );
		// The decoder's copies of the JSON (two, or three with ext-zstd 0.15) beside one copy of the
		// compressed bytes; the plaintext would be another.
		self::assertLessThan( Compression::copies() * strlen( $decoded ) + 1.5 * strlen( $frame ), $peak );
	}

	/**
	 * A refusal for the memory that PHP's limit leaves is InsufficientDecodingMemory, which the
	 * restore and the check keep apart from damage. Content beyond the limit of 128 MiB, and a
	 * frame that declares more, are refused before they are decoded, whatever memory is left,
	 * as a FormatException of another kind. All carry the code decompression_limit.
	 */
	public function test_a_refusal_for_the_memory_left_is_told_apart_from_one_beyond_the_limit(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		$refusals = [
			'the pack entry up front'       => [ static fn (): string => Compression::decompress( self::SIZED, 5 ), true ],
			'the declared size'             => [ static fn (): string => Compression::decompress( self::SIZED ), true ],
			'a pack entry of 128 MiB'       => [ static fn (): string => Compression::decompress( self::SIZED, Compression::MAX_DECOMPRESSED_SIZE ), true ],
			'a pack entry beyond 128 MiB'   => [ static fn (): string => Compression::decompress( self::SIZED, Compression::MAX_DECOMPRESSED_SIZE + 1 ), false ],
			'a frame that declares 129 MiB' => [ static fn (): string => Compression::decompress( "\x28\xb5\x2f\xfd\x80\x50" . pack( 'V', 129 * self::MIB ) . "\x29\x00\x00books" ), false ],
		];
		foreach ( $refusals as $refusal => [ $decode, $memory ] ) {
			self::leave_free( 9 );
			try {
				$decode();
				self::fail( 'Refused: ' . $refusal );
			} catch ( FormatException $error ) {
				self::assertSame( $memory, $error instanceof InsufficientDecodingMemory, $refusal );
				self::assertSame( 'decompression_limit', $error->context()['code'] ?? null, $refusal );
			}
		}
	}

	/**
	 * restic declares the size of content of 256 bytes or more. ext-zstd 0.16 to 0.18 hold its
	 * output buffer of the content and the string they return, of whole pages of the content and
	 * 25 bytes; 0.15 also the copy that it makes of that string, the content and 32 bytes. Measured
	 * for 8 MiB at the reserved peak of decoding, on PHP 8.3.37 with ext-zstd 0.18.0 and on PHP
	 * 8.3.31 with 0.15.2: 16,781,312 and 25,174,016 bytes, the latter within the reserve.
	 */
	public function test_decoding_takes_the_copies_of_the_content_or_four_times_the_window_of_a_small_frame(): void {
		self::assertSame( 8388608 + 8392704, Compression::decoding( 8388608, '0.18.0' ) );
		self::assertSame( 8388608 + 8392704 + 8388640, Compression::decoding( 8388608, '0.15.2' ) );
		self::assertSame( Compression::decoding( 8388608, (string) phpversion( 'zstd' ) ), Compression::decoding( 8388608 ), 'Without a version, the one PHP has loaded.' );
		// Below 256 bytes restic writes no size and a window of 1 KiB, which the decoder counts four times.
		self::assertSame( 4096, Compression::decoding( 200, '0.18.0' ) );
		self::assertSame( 4096, Compression::decoding( 200, '0.15.2' ) );
		self::assertSame( 4096, Compression::decoding( 2048, '0.18.0' ) );
		self::assertSame( 4098, Compression::decoding( 2049, '0.18.0' ) );
		self::assertSame( 3 * 2049, Compression::decoding( 2049, '0.15.2' ), 'Three copies.' );
	}

	/**
	 * The buffers of the zstd extension for a frame that declares its content, by its version, as
	 * its zstd_uncompress() makes them (the sources of 0.13.3, 0.15.2 and 0.18.0): the first output
	 * buffer of 128 KiB, grown to the content where that is more, and the smart_str of whole pages
	 * of the content and 25 bytes (256 bytes for a few) that 0.16 to 0.18 return. 0.15 appends to a
	 * smart_string of whole pages of the content and a byte, and copies it into a string of the
	 * content and 25 bytes, aligned to eight. 0.13 decodes into one string of the content, which
	 * the later versions' buffers cover, and so counts as they do.
	 */
	public function test_the_buffers_and_copies_of_the_zstd_extension_follow_its_version(): void {
		self::assertSame( [ 131072, 8388608, 8392704 ], Compression::buffers( 8388608, '0.18.0' ) );
		self::assertSame( [ 131072, 256 ], Compression::buffers( 231, '0.17.0' ), 'A smart_str of a few bytes.' );
		self::assertSame( [ 131072, 4096 ], Compression::buffers( 232, '0.16.0' ) );
		self::assertSame( [ 131072, 135168 ], Compression::buffers( 131072, '0.18.0' ), 'Content that the first buffer holds: it is not grown.' );
		self::assertSame( [ 131072, 131073, 135168 ], Compression::buffers( 131073, '0.18.0' ) );
		self::assertSame( [ 131072, 8388608, 8392704, 8388640 ], Compression::buffers( 8388608, '0.15.2' ) );
		self::assertSame( [ 131072, 4096, 4120 ], Compression::buffers( 4095, '0.15.0' ) );
		self::assertSame( [ 131072, 8192, 4128 ], Compression::buffers( 4096, '0.15.2' ), 'One page more for the smart_string.' );
		self::assertSame( [ 131072, 256, 280 ], Compression::buffers( 255, '0.15.2' ) );
		self::assertSame( [ 131072, 131073, 135168, 131104 ], Compression::buffers( 131073, '0.15.2' ) );
		self::assertSame( Compression::buffers( 40000, '0.18.0' ), Compression::buffers( 40000, '0.13.3' ), 'An earlier version counts as the later ones.' );
		self::assertSame( Compression::buffers( 40000, '0.18.0' ), Compression::buffers( 40000, '' ), 'Without the extension, the later versions count.' );
		self::assertSame( Compression::buffers( 40000, (string) phpversion( 'zstd' ) ), Compression::buffers( 40000 ), 'Without a version, the one PHP has loaded.' );
		self::assertSame( 3, Compression::copies( '0.15.2' ) );
		self::assertSame( 3, Compression::copies( '0.15.0' ) );
		self::assertSame( 2, Compression::copies( '0.18.0' ) );
		self::assertSame( 2, Compression::copies( '0.16.0' ) );
		self::assertSame( 2, Compression::copies( '0.13.3' ) );
		self::assertSame( 2, Compression::copies( '' ) );
		self::assertSame( Compression::copies( (string) phpversion( 'zstd' ) ), Compression::copies() );
	}

	/**
	 * Where PHP's blocks have no free page, the buffers that go into a block take new blocks of
	 * 2 MiB, together where they fit, and the decoder asks for them where that is more than the
	 * copies of the content, less the reserve. In a process whose blocks had no free run of 16
	 * pages, the decoder at exactly what it asked for ended in PHP's fatal error when it asked for
	 * the copies alone: from 1,044,481 to 1,048,575 bytes of content with ext-zstd 0.18.0, and from
	 * 1,044,480 bytes with 0.15.2 (ADR 0019).
	 */
	public function test_the_decoder_asks_for_the_new_blocks_of_its_buffers_where_they_are_more_than_its_copies(): void {
		// ext-zstd 0.18: the first buffer of 32 pages and the content's 255 share a block, the
		// smart_str's 256 take a second; from 256 pages of content on, twice the content covers it.
		self::assertSame( 2 * 1044480 + 8192, Compression::decoding( 1044480, '0.18.0' ) );
		self::assertSame( 2097152, Compression::decoding( 1044481, '0.18.0' ) );
		self::assertSame( 2 * 1048575 + 2, Compression::decoding( 1048575, '0.18.0' ) );
		self::assertSame( 2 * 1048576, Compression::decoding( 1048576, '0.18.0' ) );
		// The content's 471 pages fill the 503 of a block with the first buffer; one page more and
		// the three take three blocks.
		self::assertSame( 2 * 1929216, Compression::decoding( 1929216, '0.18.0' ) );
		self::assertSame( 2 * 2097152, Compression::decoding( 1929217, '0.18.0' ) );
		// Content as long as the largest allocation in a block goes into one; the smart_str has memory
		// of its own, counted by its length; a byte more and the content has memory of its own too.
		self::assertSame( 2 * 2097152, Compression::decoding( 2093056, '0.18.0' ) );
		self::assertSame( 2093057 + 2097152, Compression::decoding( 2093057, '0.18.0' ) );
		// ext-zstd 0.15: its three buffers of 170 or 171 pages and the first take two blocks, of 256
		// pages and more three.
		self::assertSame( 2097152, Compression::decoding( 696320, '0.15.2' ) );
		self::assertSame( 3 * 699051, Compression::decoding( 699051, '0.15.2' ) );
		self::assertSame( 2 * 2097152, Compression::decoding( 1044480, '0.15.2' ) );
		self::assertSame( 2 * 2097152, Compression::decoding( 1398101, '0.15.2' ) );
		self::assertSame( 3 * 1398102, Compression::decoding( 1398102, '0.15.2' ) );
		self::assertSame( 3 * 2097152, Compression::decoding( 1929217, '0.15.2' ) );
		// The first buffer and the content take a block each, the smart_string and its copy memory
		// of their own, by their length.
		self::assertSame( 2 * 2097152 + 2097152 + 2093088 - Compression::RESERVE, Compression::decoding( 2093056, '0.15.2' ) );
	}

	/**
	 * What the decoder requires beside the blocks of its buffers, which the engine's count of a
	 * blob adds where PHP's free pages do not take them: the copies of the content, at least four
	 * times the window of 1 KiB of restic's frames below 256 bytes.
	 */
	public function test_the_decoder_requires_the_copies_of_the_content_beside_the_blocks_of_its_buffers(): void {
		self::assertSame( 2 * 1044481, Compression::requires( 1044481, '0.18.0' ) );
		self::assertSame( 3 * 1044481, Compression::requires( 1044481, '0.15.2' ) );
		self::assertSame( 2 * 8388608, Compression::requires( 8388608, '0.18.0' ) );
		self::assertSame( 3 * 8388608, Compression::requires( 8388608, '0.15.2' ) );
		self::assertSame( 4096, Compression::requires( 200, '0.15.2' ) );
		self::assertSame( 4096, Compression::requires( 2048, '0.18.0' ) );
		self::assertSame( 4098, Compression::requires( 2049, '0.18.0' ) );
		self::assertSame( Compression::requires( 40000, (string) phpversion( 'zstd' ) ), Compression::requires( 40000 ), 'Without a version, the one PHP has loaded.' );
	}

	/**
	 * In a process of its own whose blocks have no free run of 16 pages, so that the decoder's
	 * buffers take new blocks: a frame of 1,044,481 bytes of content decodes with exactly what the
	 * decoder asks for left beside the reserve, with the zstd extension that PHP has loaded, and is
	 * refused a byte short. With ext-zstd 0.18 its buffers take two blocks, with 0.15 three; until
	 * 2026-12 the decoder asked for twice the content there, and PHP ended the request at its limit.
	 */
	#[RunInSeparateProcess]
	public function test_a_frame_whose_buffers_take_new_blocks_decodes_with_what_the_decoder_asks_for(): void {
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		set_time_limit( 10 );
		self::limit_memory( -1 );
		$content = random_bytes( 348160 ) . str_repeat( 'a', 696321 );
		$frame   = (string) zstd_compress( $content, 3 );
		$digest  = hash( 'sha256', $content );
		unset( $content );
		self::assertSame( 'warm', Compression::decompress( (string) zstd_compress( 'warm', 3 ) ) );
		$hold    = self::without_free_runs();
		$told    = [];
		$exactly = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
			self::leave_free( $bytes );
		};
		$decoded = Compression::decompress( $frame, 1044481, $exactly );
		self::limit_memory( -1 );
		self::assertSame( $digest, hash( 'sha256', $decoded ) );
		self::assertSame( [ Compression::decoding( 1044481 ) ], $told );
		unset( $decoded );
		$short = static function ( int $bytes ): void {
			self::leave_free( $bytes - 1 );
		};
		try {
			Compression::decompress( $frame, null, $short );
			self::fail( 'The frame was decoded with a byte less than the decoder asks for.' );
		} catch ( InsufficientDecodingMemory $error ) {
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
		self::assertGreaterThan( 0, count( $hold ) );
	}

	/**
	 * In a process of its own, with version 0.15 of the zstd extension as the repository format
	 * sees it: the decoder asks for three copies of a declared size, up front for a pack entry and
	 * for each frame, and tells that to its caller, as the index budget's check of a compressed
	 * index file hears it. The extension that decodes is still the one PHP has loaded; what 0.15
	 * itself takes shows only on a build of PHP with it (the unit job with ext-zstd 0.15.2).
	 */
	#[RunInSeparateProcess]
	public function test_with_ext_zstd_015_the_decoder_asks_for_three_copies_of_a_declared_size(): void {
		require dirname( __DIR__, 2 ) . '/Fixtures/zstd-0.15.php';
		if ( ! Compression::available() ) {
			self::markTestSkipped( 'Needs the zstd extension.' );
		}
		set_time_limit( 10 );
		self::assertSame( 3, Compression::copies() );
		$told    = [];
		$tell    = static function ( int $bytes ) use ( &$told ): void {
			$told[] = $bytes;
		};
		$content = str_repeat( 'ab', 4194304 );
		self::assertSame( $content, Compression::decompress( (string) zstd_compress( $content, 3 ), null, $tell ) );
		self::assertSame( [ 8388608 + 8392704 + 8388640 ], $told, 'The output buffer, the smart_string and its copy.' );
		self::leave_free( 15 );
		self::assertSame( 'books', Compression::decompress( self::SIZED, 5 ) );
		self::leave_free( 14 );
		try {
			Compression::decompress( self::SIZED, 5 );
			self::fail( 'Five bytes take fifteen with ext-zstd 0.15.' );
		} catch ( InsufficientDecodingMemory $error ) {
			self::assertSame( 'The uncompressed blob exceeds the decompression limit.', $error->getMessage() );
		}
	}

	/**
	 * Takes every free run of 16 pages and more in PHP's blocks, so that an allocation of more pages
	 * than that takes a new block: strings of 16 pages until PHP reserves a new block, then in that
	 * block too, and the string that opened the next one is let go.
	 *
	 * @return list<string> The strings, to be held while it matters.
	 */
	private static function without_free_runs(): array {
		$hold = [];
		$made = 0;
		for ( $round = 0; $round < 2; ++$round ) {
			$before = memory_get_usage( true );
			while ( $made < 8192 && memory_get_usage( true ) === $before ) {
				$hold[] = str_repeat( 'f', 16 * 4096 - 32 );
				++$made;
			}
		}
		array_pop( $hold );
		gc_mem_caches();
		return $hold;
	}

	public function test_the_memory_left_for_a_decoder_is_what_the_limit_leaves_less_the_reserve(): void {
		self::leave_free( 1048576 );
		self::assertSame( 1048576, Compression::free_memory() );
		self::limit_memory( -1 );
		self::assertSame( PHP_INT_MAX, Compression::free_memory(), 'Without a limit, nothing to measure.' );
	}
}
