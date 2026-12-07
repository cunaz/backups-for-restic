<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Format;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\ZstdFrame;
use BackupsForRestic\Tests\Support\BuiltFrame;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the frame reader bounds before the zstd extension decodes a frame (RFC 8878). A frame that
 * declares its size decodes to that size: libzstd refuses a block that would take the output
 * beyond it, and Compression compares the output with it. A frame without one is bounded by its
 * blocks, each of which regenerates at most the smaller of its window and 128 KiB.
 */
final class ZstdFrameTest extends TestCase {

	/** @return iterable<string, array{string, int, int}> */
	public static function sized_frames_of_compressed_blocks(): iterable {
		// Under a window of 512 KiB each block may regenerate 128 KiB, 1,100 of them 137.5 MiB.
		yield '1,100 blocks, window of 512 KiB' => [ BuiltFrame::small_blocks( 4400000, 4000, true, BuiltFrame::WINDOW_512_KIB ), 4400000, 524288 ];
		yield '1,100 blocks, single segment' => [ BuiltFrame::small_blocks( 4400000, 4000, true, null ), 4400000, 0 ];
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
}
