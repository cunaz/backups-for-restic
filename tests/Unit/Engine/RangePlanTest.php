<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Engine\MemoryBudget;
use BackupsForRestic\Engine\RangePlan;
use BackupsForRestic\Format\BlobType;
use BackupsForRestic\Format\Compression;
use BackupsForRestic\Format\Id;
use BackupsForRestic\Format\Pack\PackEntry;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * What reading a range of stored blobs takes (ADR 0036): its response while it arrives, every
 * blob before the last opened beside the whole range, and the last one by itself.
 */
final class RangePlanTest extends TestCase {

	private const int MIB = 1048576;

	/**
	 * Blobs back to back from offset 0.
	 *
	 * @param list<array{int, int}> $blobs Stored length and content length of each; 0 content for a blob stored uncompressed.
	 * @return list<PackEntry>
	 */
	private static function entries( array $blobs ): array {
		$entries = [];
		$offset  = 0;
		foreach ( $blobs as $number => [ $stored, $content ] ) {
			$entries[] = new PackEntry( BlobType::Data, Id::of( 'blob ' . $number ), $offset, $stored, $content );
			$offset   += $stored;
		}
		return $entries;
	}

	/**
	 * What the model says that reading the blobs as one range takes when every blob before the
	 * last is counted beside the whole range.
	 *
	 * @param list<PackEntry> $entries The blobs of the range, the last one last.
	 * @return int Bytes.
	 */
	private static function every_blob( array $entries ): int {
		$range = array_sum( array_map( static fn ( PackEntry $entry ): int => $entry->length, $entries ) );
		$last  = array_pop( $entries );
		self::assertNotNull( $last );
		$need = max( MemoryBudget::response( $range ), MemoryBudget::opening( $last, 0 ) );
		foreach ( $entries as $entry ) {
			$need = max( $need, MemoryBudget::opening( $entry, $range ) );
		}
		return $need;
	}

	/**
	 * What the plan says, with every blob but the last added and the last one asked for.
	 *
	 * @param list<PackEntry> $entries The blobs of the range, the last one last.
	 * @return int Bytes.
	 */
	private static function planned( array $entries ): int {
		$plan = new RangePlan();
		$last = array_pop( $entries );
		self::assertNotNull( $last );
		foreach ( $entries as $entry ) {
			$plan->add( $entry );
		}
		return $plan->with( $last );
	}

	/**
	 * The middle one of three blobs: its opening by itself takes no more than the first's, both
	 * one block, but beside the whole range of 600 KiB its three copies need a second block.
	 * Counted only beside the blob whose opening by itself takes the most, the first, the range
	 * fit into 2 MiB and ran into PHP's limit there.
	 */
	public function test_a_blob_before_the_last_that_takes_no_more_by_itself_is_counted_beside_the_whole_range(): void {
		$entries = self::entries( [ [ 51200, 0 ], [ 512000, 0 ], [ 51200, 0 ] ] );
		$range   = 614400;
		self::assertSame( MemoryBudget::opening( $entries[0], 0 ), MemoryBudget::opening( $entries[1], 0 ), 'By itself, each takes a block.' );
		self::assertSame( MemoryBudget::BLOCK, MemoryBudget::opening( $entries[0], $range ) );
		self::assertSame( 2 * MemoryBudget::BLOCK, MemoryBudget::opening( $entries[1], $range ) );
		self::assertSame( 4 * self::MIB, self::planned( $entries ) );
		self::assertSame( self::every_blob( $entries ), self::planned( $entries ) );
	}

	/**
	 * The automated review's group: a compressed blob whose decoding takes the most by itself,
	 * then two raw ones. Beside the range of 1.4 MB, the first raw one takes the most: 8 MiB,
	 * where the decoding of the compressed one beside it takes 6.1 MiB.
	 */
	public function test_a_raw_blob_before_the_last_is_counted_beside_the_range_although_a_compressed_one_takes_more_by_itself(): void {
		$entries = self::entries( [ [ 40032, 1100000 ], [ 1153432, 0 ], [ 274536, 0 ] ] );
		$range   = 40032 + 1153432 + 274536;
		self::assertGreaterThan( MemoryBudget::opening( $entries[1], 0 ), MemoryBudget::opening( $entries[0], 0 ) );
		self::assertGreaterThan( MemoryBudget::opening( $entries[0], $range ), MemoryBudget::opening( $entries[1], $range ) );
		self::assertSame( 4 * MemoryBudget::BLOCK, self::planned( $entries ) );
		self::assertSame( self::every_blob( $entries ), self::planned( $entries ) );
	}

	/**
	 * The second review's group in format 2: four compressed blobs, each decoded beside the range.
	 * Counted only beside the one whose opening by itself takes the most, the group fit into
	 * 6 MiB, and the decoder refused a blob once the group was downloaded.
	 */
	public function test_every_compressed_blob_before_the_last_is_decoded_beside_the_whole_range(): void {
		$entries = self::entries( [ [ 476520, 635428 ], [ 347520, 681502 ], [ 292820, 542422 ], [ 554720, 668410 ] ] );
		self::assertSame( self::every_blob( $entries ), self::planned( $entries ) );
		self::assertGreaterThan( 6 * self::MIB, self::planned( $entries ) );
	}

	/**
	 * Four blobs before the last, beside a range of 1.9 MB: the compressed blob whose opening by
	 * itself takes the most has a frame of a few pages, the longest is raw, and two more are
	 * compressed, with frames of the same pages that no longer fit into the range's block beside
	 * it. Decoding the one of them with more content takes the most beside the range.
	 */
	public function test_a_compressed_blob_whose_frame_does_not_share_the_ranges_block_is_counted_with_its_decoding(): void {
		$entries = self::entries( [ [ 40032, 1000000 ], [ 620032, 0 ], [ 600032, 990000 ], [ 600000, 500000 ], [ 100032, 0 ] ] );
		$range   = 40032 + 620032 + 600032 + 600000 + 100032;
		self::assertGreaterThan( MemoryBudget::opening( $entries[2], 0 ), MemoryBudget::opening( $entries[0], 0 ) );
		self::assertGreaterThan( $entries[2]->length, $entries[1]->length );
		$decoding = 2 * MemoryBudget::BLOCK + MemoryBudget::decoding( 990000 );
		self::assertSame( $decoding, MemoryBudget::opening( $entries[2], $range ) );
		self::assertGreaterThan( max( MemoryBudget::opening( $entries[0], $range ), MemoryBudget::opening( $entries[1], $range ), MemoryBudget::opening( $entries[3], $range ), MemoryBudget::response( $range ) ), $decoding );
		self::assertSame( $decoding, self::planned( $entries ) );
		self::assertSame( self::every_blob( $entries ), self::planned( $entries ) );
	}

	/**
	 * A compressed blob that claims more content than Compression decodes is refused before its
	 * frame is decoded, so only its decryption counts; it does not stand in for a blob whose frame
	 * takes as many pages and that is decoded.
	 */
	public function test_a_blob_that_is_not_decoded_does_not_hide_one_that_is(): void {
		$entries = self::entries( [ [ 4652, 1000000 ], [ 600032, 990000 ], [ 600032, Compression::MAX_DECOMPRESSED_SIZE + 1 ], [ 620032, 0 ], [ 100032, 0 ] ] );
		self::assertSame( 2 * MemoryBudget::BLOCK + MemoryBudget::decoding( 990000 ), self::planned( $entries ) );
		self::assertSame( self::every_blob( $entries ), self::planned( $entries ) );
	}

	/**
	 * Beside a range of 473 pages, a frame of exactly 38 pages still shares the range's block, and
	 * one of 8 bytes more, which takes 39 pages, does not: decoding the second takes a block more,
	 * and that is more than the first one's larger content takes. The plan tells frames apart by
	 * the pages they take.
	 */
	public function test_frames_a_page_apart_are_counted_apart(): void {
		$entries = self::entries( [ [ 40032, 1100000 ], [ 1000032, 0 ], [ 155648, 1000000 ], [ 155656, 990000 ], [ 584000, 0 ] ] );
		$range   = 1935368;
		self::assertSame( 473, intdiv( MemoryBudget::string_size( $range ) + MemoryBudget::BLOCK_PAGE - 1, MemoryBudget::BLOCK_PAGE ) );
		self::assertSame( MemoryBudget::BLOCK + MemoryBudget::decoding( 1000000 ), MemoryBudget::opening( $entries[2], $range ) );
		self::assertSame( 2 * MemoryBudget::BLOCK + MemoryBudget::decoding( 990000 ), MemoryBudget::opening( $entries[3], $range ) );
		self::assertSame( MemoryBudget::opening( $entries[3], $range ), self::planned( $entries ) );
		self::assertSame( self::every_blob( $entries ), self::planned( $entries ) );
	}

	/**
	 * The plan keeps a few blobs instead of all of them (RangePlan); for any range, as a restore
	 * and a check build it blob by blob, it says what counting every blob says: blobs from 32
	 * bytes to 8 MiB, stored uncompressed or compressed, with content from about their frame to
	 * many times it, in ranges smaller and larger than a block.
	 */
	public function test_for_any_range_the_plan_says_what_counting_every_blob_says(): void {
		$random = new Randomizer( new Xoshiro256StarStar( 20261128 ) );
		$ranges = 0;
		for ( $group = 0; $group < 600; ++$group ) {
			$count   = $random->getInt( 2, 16 );
			$total   = [ 600000, 1900000, 2200000, 6000000, 16000000 ][ $group % 5 ];
			$largest = max( Cipher::OVERHEAD, intdiv( 2 * $total, $count ) );
			$blobs   = [];
			for ( $i = 0; $i < $count; ++$i ) {
				$stored  = $random->getInt( Cipher::OVERHEAD, $largest );
				$content = 0;
				if ( 1 === $group % 3 || ( 2 === $group % 3 && 0 === $random->getInt( 0, 1 ) ) ) {
					$content = match ( $random->getInt( 0, 9 ) ) {
						0       => Compression::MAX_DECOMPRESSED_SIZE + 1,
						1, 2, 3 => $random->getInt( 1, 8 * self::MIB ),
						4, 5, 6 => $random->getInt( max( 1, intdiv( $stored, 2 ) ), 2 * $stored ),
						default => $random->getInt( 1, 8 * $stored ),
					};
				}
				$blobs[] = [ $stored, $content ];
			}
			$entries = self::entries( $blobs );
			$plan    = new RangePlan();
			foreach ( $entries as $number => $entry ) {
				if ( $number > 0 ) {
					self::assertSame( self::every_blob( array_slice( $entries, 0, $number + 1 ) ), $plan->with( $entry ), sprintf( 'Group %d, blob %d: %s', $group, $number, json_encode( $blobs, JSON_THROW_ON_ERROR ) ) );
					++$ranges;
				}
				$plan->add( $entry );
			}
			self::assertSame( array_sum( array_column( $blobs, 0 ) ), $plan->length() );
		}
		self::assertGreaterThan( 4000, $ranges );
	}

	/**
	 * What the plan relies on for a range smaller than a block: decrypting a blob beside it, its
	 * stored bytes, the ciphertext and the plaintext, never takes less for a longer blob, in the
	 * model of MemoryBudget::reserves(). Every length of a range in a block, by its pages, and
	 * every length of a blob, by the pages of its copies, are counted.
	 */
	public function test_decrypting_a_longer_blob_beside_a_range_smaller_than_a_block_never_takes_less(): void {
		$lengths = [];
		for ( $pages = 1; $pages <= 511; ++$pages ) {
			// The two lengths of a blob whose ciphertext takes that many pages: the stored bytes take
			// as many, or one more.
			$lengths[] = max( Cipher::OVERHEAD, ( $pages - 1 ) * MemoryBudget::BLOCK_PAGE + 8 );
			$lengths[] = $pages * MemoryBudget::BLOCK_PAGE;
		}
		$less = [];
		for ( $pages = 1; $pages <= 511; ++$pages ) {
			$range = $pages * MemoryBudget::BLOCK_PAGE - 32;
			$last  = 0;
			foreach ( $lengths as $length ) {
				if ( $length > $range ) {
					break;
				}
				$frame      = $length - Cipher::OVERHEAD;
				$decrypting = MemoryBudget::reserves( [ $range, $length, $frame, $frame ] );
				if ( $decrypting < $last ) {
					$less[] = $range . ':' . $length;
				}
				$last = $decrypting;
			}
		}
		self::assertSame( [], $less );
	}

	public function test_reading_a_range_takes_its_response_then_each_blob_beside_the_range_and_the_last_alone(): void {
		$chunk = new PackEntry( BlobType::Data, Id::of( 'chunk' ), 0, 8388640, 0 );
		$text  = new PackEntry( BlobType::Data, Id::of( 'text' ), 0, 2654000, 8388608 );
		$plan  = new RangePlan();
		self::assertSame( 0, $plan->length() );
		self::assertSame( MemoryBudget::opening( $text, 0 ), $plan->with( $text ), 'The last blob is opened by itself.' );
		$plan->add( $chunk );
		self::assertSame( 8388640, $plan->length() );
		self::assertSame( MemoryBudget::response( 2 * 8388640 ), $plan->with( $chunk ), 'Two full chunks: the response is held three times while it arrives.' );
		$plan = new RangePlan();
		$plan->add( $text );
		self::assertSame( MemoryBudget::reserves( [ 2 * 2654000 ] ) + MemoryBudget::opening( $text, 0 ), $plan->with( $text ), 'A blob before the last is opened beside the whole range.' );
	}
}
