<?php
/**
 * What reading a range of stored blobs takes, while the range grows blob by blob.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

use BackupsForRestic\Crypto\Cipher;
use BackupsForRestic\Format\Pack\PackEntry;

defined( 'ABSPATH' ) || exit;

/**
 * The plan of a range of stored blobs that a restore or a check downloads at once (ADR 0036):
 * what reading it takes beside the memory in use, while a reader adds one blob after the other.
 *
 * A range is held three times while its response arrives (MemoryBudget::response()). Then its
 * blobs are opened one by one: each but the last beside the whole range, and the last by itself,
 * because the range is let go when the last blob is taken out of it (MemoryBudget::slice()). So
 * reading the range takes the most of its response, of the opening of every blob before the last
 * beside the whole range, the first blob among them, and of the opening of the last blob alone
 * (MemoryBudget::opening()). No blob before the last can be left out: one whose opening takes
 * less by itself can take more beside a range smaller than a block, which shares its block with
 * the blob's copies.
 *
 * Counting every blob before the last again for each blob that is added would cost a range of
 * thousands of small blobs, as a check reads them, millions of steps. The plan keeps the few
 * blobs that decide the most of those openings instead, which comes out the same
 * (RangePlanTest counts every blob):
 *
 * - beside a range too large for a block, which has memory of its own, a blob takes the range's
 *   memory and what its opening takes by itself: the blob whose opening by itself takes the most
 *   decides;
 * - beside a smaller range, decrypting a blob holds its stored bytes, the ciphertext and the
 *   plaintext, which never take less for a longer blob (MemoryBudget::reserves()): the longest
 *   blob decides that part; decoding a compressed blob holds its frame, which shares the range's
 *   block or not by the pages it takes, and what the decoder requires, which grows with the
 *   content: for each number of pages of a frame, the blob with the most content decides. The
 *   frames are part of the range, so they take no more than 32 different numbers of pages.
 *
 * The blobs before the last are counted at the most that their opening can take: PHP is not
 * asked whether the free pages of its blocks would take their copies (MemoryBudget::placed()),
 * as it is for the response and the last blob. Its answer for one blob does not hold for the
 * others, and asking for each would make the strings of every blob again for each blob added.
 * That can end a range a blob earlier, but never refuses a blob: the first one of a range has
 * none before it.
 */
final class RangePlan {

	/**
	 * Bytes of the blobs added.
	 *
	 * @var int
	 */
	private int $length = 0;

	/**
	 * Of the blobs added, the one whose opening takes the most by itself.
	 *
	 * @var PackEntry|null
	 */
	private ?PackEntry $alone = null;

	/**
	 * What opening that blob takes by itself.
	 *
	 * @var int
	 */
	private int $most = 0;

	/**
	 * Of the blobs added, the longest.
	 *
	 * @var PackEntry|null
	 */
	private ?PackEntry $longest = null;

	/**
	 * Of the blobs added while the range was smaller than a block that are decoded when they are
	 * opened (MemoryBudget::decoded()), for each number of pages of a block that a frame takes,
	 * the one with the most content.
	 *
	 * @var array<int, PackEntry>
	 */
	private array $decoded = [];

	/**
	 * Bytes of the blobs added: the range so far.
	 *
	 * @return int Bytes.
	 */
	public function length(): int {
		return $this->length;
	}

	/**
	 * What reading the range takes beside the memory in use, with the given blob added as its last.
	 *
	 * @param PackEntry $last The blob that would end the range; it follows the blobs added.
	 * @param int       $room What may be taken (MemoryBudget::measure()); with less than the response or the last blob can take, PHP is asked about them.
	 * @return int Bytes.
	 */
	public function with( PackEntry $last, int $room = PHP_INT_MAX ): int {
		$range = $this->length + $last->length;
		$need  = max( MemoryBudget::response( $range, $room ), MemoryBudget::opening( $last, 0, $room ) );
		foreach ( [ $this->alone, $this->longest, ...$this->decoded ] as $before ) {
			if ( null !== $before ) {
				$need = max( $need, MemoryBudget::opening( $before, $range ) );
			}
		}
		return $need;
	}

	/**
	 * Adds a blob at the end of the range.
	 *
	 * @param PackEntry $entry The blob, which follows the blobs added before.
	 */
	public function add( PackEntry $entry ): void {
		$alone = MemoryBudget::opening( $entry, 0 );
		if ( null === $this->alone || $alone > $this->most ) {
			$this->alone = $entry;
			$this->most  = $alone;
		}
		if ( null === $this->longest || $entry->length > $this->longest->length ) {
			$this->longest = $entry;
		}
		$this->length += $entry->length;
		// Once the range is a block or more, every range that it grows into has memory of its own.
		if ( MemoryBudget::decoded( $entry ) && $this->length < MemoryBudget::BLOCK ) {
			$pages = intdiv( MemoryBudget::string_size( $entry->length - Cipher::OVERHEAD ) + MemoryBudget::BLOCK_PAGE - 1, MemoryBudget::BLOCK_PAGE );
			if ( ! isset( $this->decoded[ $pages ] ) || $entry->uncompressed_length > $this->decoded[ $pages ]->uncompressed_length ) {
				$this->decoded[ $pages ] = $entry;
			}
		}
	}
}
