<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Format;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\ZstdFrame;
use BackupsForRestic\Tests\Support\BuiltFrame;
use BackupsForRestic\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the frame reader bounds before the zstd extension decodes a frame (RFC 8878). A frame that
 * declares its size decodes to that size: libzstd refuses a block that would take the output
 * beyond it, and Compression compares the output with it. A frame without one is bounded by its
 * blocks, each of which regenerates at most the smaller of its window and 128 KiB. No frame of
 * an object of at most 128 MiB needs a window beyond 128 MiB. libzstd refuses such a window by
 * default where a frame does not declare its size, and decodes it where a frame does; the
 * reader refuses it in both.
 */
final class ZstdFrameTest extends TestCase {

	/** @return iterable<string, array{string, int, int}> */
	public static function sized_frames_of_compressed_blocks(): iterable {
		// Under a window of 512 KiB each block may regenerate 128 KiB, 1,100 of them 137.5 MiB.
		yield '1,100 blocks, window of 512 KiB' => [ BuiltFrame::small_blocks( 4400000, 4000, true, BuiltFrame::WINDOW_512_KIB ), 4400000, 524288 ];
		yield '1,100 blocks, single segment' => [ BuiltFrame::small_blocks( 4400000, 4000, true, null ), 4400000, 0 ];
		// One block of five bytes, which may regenerate 1 KiB under a window of 1 KiB.
		yield 'one block, window of 1 KiB' => [ BuiltFrame::small_blocks( 5, 5, true, 0x00 ), 5, 1024 ];
		// Two blocks of four bytes, each of which may regenerate the eight of the segment.
		yield 'two blocks, single segment' => [ BuiltFrame::small_blocks( 8, 4, true, null ), 8, 0 ];
	}

	#[DataProvider( 'sized_frames_of_compressed_blocks' )]
	public function test_a_frame_that_declares_its_size_is_bounded_by_it_and_not_by_its_blocks( string $data, int $size, int $window ): void {
		foreach ( [ Compression::MAX_DECOMPRESSED_SIZE, $size ] as $capacity ) {
			$frame = ZstdFrame::read( $data, 0, $capacity );
			self::assertSame( [ $size, $size, $window, strlen( $data ) ], [ $frame->size, $frame->bound, $frame->window, $frame->end ] );
		}
		try {
			ZstdFrame::read( $data, 0, $size - 1 );
			self::fail( 'A frame was read with a byte less capacity than it declares.' );
		} catch ( FormatException $error ) {
			self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
		}
	}

	public function test_a_frame_without_a_declared_size_is_bounded_by_the_limits_of_its_blocks(): void {
		// 1,024 compressed blocks may regenerate 128 KiB each under a window of 512 KiB: 128 MiB.
		$data  = BuiltFrame::small_blocks( 1024 * 4000, 4000, false, BuiltFrame::WINDOW_512_KIB );
		$frame = ZstdFrame::read( $data, 0, Compression::MAX_DECOMPRESSED_SIZE );
		self::assertSame( [ null, Compression::MAX_DECOMPRESSED_SIZE, 524288 ], [ $frame->size, $frame->bound, $frame->window ] );
		$beyond = [
			'a byte less capacity' => [ $data, Compression::MAX_DECOMPRESSED_SIZE - 1 ],
			'one more block'       => [ BuiltFrame::small_blocks( 1025 * 4000, 4000, false, BuiltFrame::WINDOW_512_KIB ), Compression::MAX_DECOMPRESSED_SIZE ],
		];
		foreach ( $beyond as $case => [ $more, $capacity ] ) {
			try {
				ZstdFrame::read( $more, 0, $capacity );
				self::fail( 'Read with ' . $case . '.' );
			} catch ( FormatException $error ) {
				self::assertSame( 'decompression_limit', $error->context()['code'] ?? null, $case );
			}
		}
	}

	/** @return iterable<string, array{string, int|null}> */
	public static function windows_of_128_mib(): iterable {
		yield 'with a declared size' => [ BuiltFrame::header( 5, BuiltFrame::WINDOW_128_MIB ) . BuiltFrame::raw( 'books', true ), 5 ];
		yield 'without a declared size' => [ BuiltFrame::header( null, BuiltFrame::WINDOW_128_MIB ) . BuiltFrame::raw( 'books', true ), null ];
	}

	/**
	 * As the last frame of an object, after 128 MiB less five bytes of earlier frames.
	 */
	#[DataProvider( 'windows_of_128_mib' )]
	public function test_a_window_of_128_mib_is_read_whatever_is_left_of_the_capacity( string $data, ?int $size ): void {
		$frame = ZstdFrame::read( $data, 0, 5 );
		self::assertSame( [ $size, 5, 134217728, strlen( $data ) ], [ $frame->size, $frame->bound, $frame->window, $frame->end ] );
	}

	/** @return iterable<string, array{int}> */
	public static function windows_beyond_128_mib(): iterable {
		// 128 MiB and an eighth, the next window after 128 MiB; 256 MiB; 3.75 TB, the largest of RFC 8878.
		yield '144 MiB' => [ 0x89 ];
		yield '256 MiB' => [ 0x90 ];
		yield '3.75 TB' => [ 0xff ];
	}

	#[DataProvider( 'windows_beyond_128_mib' )]
	public function test_a_window_beyond_128_mib_is_refused_whatever_the_frame_declares( int $descriptor ): void {
		foreach ( [ 5, null ] as $size ) {
			try {
				ZstdFrame::read( BuiltFrame::header( $size, $descriptor ) . BuiltFrame::raw( 'books', true ), 0, Compression::MAX_DECOMPRESSED_SIZE );
				self::fail( 'A window beyond 128 MiB was read.' );
			} catch ( FormatException $error ) {
				self::assertSame( 'Compressed repository data exceeds the decompression limit.', $error->getMessage() );
				self::assertSame( 'decompression_limit', $error->context()['code'] ?? null );
			}
		}
	}

	/**
	 * The frames that restic 0.20.0 wrote at --compression max (bin/record-zstd-vectors.sh): one
	 * frame per object, 128 KiB in every block but the last, a single segment where the content
	 * fits the window, no declared size below 256 bytes, and for an index file a window of 1 KiB,
	 * whose one compressed block may regenerate more than the file declares.
	 *
	 * @return iterable<string, array{string, int|null, int, int}>
	 */
	public static function restic_frames(): iterable {
		$directory = Vectors::fixtures() . '/restic-0.20.0-zstd-max/';
		yield 'a chunk of 8 MiB in 64 compressed blocks' => [ $directory . 'data-970cf789cc2d835b229c727aa4e0a12c26e6267edd374f9befb4bb0083a1d95a.zst', 8388608, 8388608, 524288 ];
		yield 'a chunk of 1 MiB in 8 compressed blocks' => [ $directory . 'data-5a4c122cd958ebe21d6c5ebb6247de26255f330376d9f8d26e108fe798cb5767.zst', 1048576, 1048576, 524288 ];
		yield 'zeros in RLE blocks of a single segment' => [ $directory . 'data-07854d2fef297a06ba81685e660c332de36d5d18d546927d30daad6d7fda1541.zst', 524288, 524288, 0 ];
		yield 'a raw block without a declared size' => [ $directory . 'data-fb5a38cf6ae3f4c06efff78bf0f9422e7ae2fd300dfb7ad9632b0df9119716b0.zst', null, 45, 1024 ];
		$index = glob( $directory . 'index-*.zst' );
		self::assertNotFalse( $index );
		self::assertCount( 1, $index );
		$frame = (string) file_get_contents( $index[0] );
		// Its size takes two bytes after the window descriptor, less 256: 887 bytes as recorded.
		self::assertSame( "\x28\xb5\x2f\xfd\x40\x00", substr( $frame, 0, 6 ) );
		yield 'an index file under a window of 1 KiB' => [ $index[0], unpack( 'v', substr( $frame, 6, 2 ) )[1] + 256, unpack( 'v', substr( $frame, 6, 2 ) )[1] + 256, 1024 ];
	}

	#[DataProvider( 'restic_frames' )]
	public function test_a_frame_restic_wrote_at_its_highest_compression_is_bounded_by_what_it_declares( string $file, ?int $size, int $bound, int $window ): void {
		$data  = (string) file_get_contents( $file );
		$frame = ZstdFrame::read( $data, 0, Compression::MAX_DECOMPRESSED_SIZE );
		self::assertSame( [ $size, $bound, $window, strlen( $data ), false ], [ $frame->size, $frame->bound, $frame->window, $frame->end, $frame->skip ] );
		self::assertSame( $bound, ZstdFrame::read( $data, 0, $bound )->bound, 'Read with no more capacity than it decodes to.' );
	}
}
