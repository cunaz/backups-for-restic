<?php
/**
 * The new blocks that strings take.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The new blocks of PHP's memory manager that strings made one after the other take, when the
 * blocks PHP already holds are taken to have no free page for them: a string goes into the first
 * new block that has its pages left, otherwise into a new one. Each new block leaves BIN_PAGES of
 * its pages to the small allocations that land in it between the strings, unless one string takes
 * more of it. Pages that need not be one run, such as many small allocations of one caller, take
 * what the new blocks have left (fill()). The engine's count of a blob
 * (Engine\MemoryBudget::blob()) and the decoder's own guard (Format\Compression) place their
 * strings and buffers here, so that both follow one rule.
 */
final class PageSpace {

	/** A block of PHP's memory manager: what it reserves at once for its smaller allocations. */
	public const int BLOCK = 2097152;

	/**
	 * A page of a block: a string smaller than a block takes whole pages of one, of which a block
	 * has 512 and the first holds the block's own header.
	 */
	public const int PAGE = 4096;

	/** The pages of a block that allocations can use. */
	public const int PAGES = 511;

	/**
	 * The pages of each new block that are left to the small allocations of a read: a bin without a
	 * free slot takes a run of up to seven pages, and that run can land in the block between the
	 * strings, where it cuts the run that the next string needs.
	 */
	public const int BIN_PAGES = 8;

	/** The largest allocation that PHP puts into a block; a larger one gets memory of its own. */
	public const int LARGEST = self::BLOCK - self::PAGE;

	/**
	 * Pages left in each new block.
	 *
	 * @var list<int>
	 */
	private array $left = [];

	/**
	 * The whole pages of a block that an allocation of the given bytes takes.
	 *
	 * @param int $bytes Bytes PHP asks for, at most LARGEST.
	 * @return int Pages.
	 */
	public static function pages( int $bytes ): int {
		return intdiv( $bytes + self::PAGE - 1, self::PAGE );
	}

	/**
	 * Places a string.
	 *
	 * @param int $pages Pages the string takes (pages()), at most a block's.
	 * @return int The block it went into.
	 */
	public function put( int $pages ): int {
		foreach ( $this->left as $number => $left ) {
			if ( $pages <= $left ) {
				$this->left[ $number ] = $left - $pages;
				return $number;
			}
		}
		$this->left[] = max( 0, self::PAGES - self::BIN_PAGES - $pages );
		return count( $this->left ) - 1;
	}

	/**
	 * Places pages that need not be one run, such as the small allocations of a pack header's
	 * entries (Engine\MemoryBudget::blob()), in the pages that the new blocks have left, and gives
	 * the pages that do not fit there.
	 *
	 * @param int $pages Pages.
	 * @return int Pages left over.
	 */
	public function fill( int $pages ): int {
		foreach ( $this->left as $number => $left ) {
			$taken                 = min( $left, $pages );
			$this->left[ $number ] = $left - $taken;
			$pages                -= $taken;
		}
		return $pages;
	}

	/**
	 * The new blocks taken.
	 *
	 * @return int Blocks.
	 */
	public function blocks(): int {
		return count( $this->left );
	}
}
