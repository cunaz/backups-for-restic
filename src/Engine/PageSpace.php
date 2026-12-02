<?php
/**
 * The new blocks that strings take.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * The new blocks of PHP's memory manager that strings made one after the other take, when the
 * blocks PHP already holds are taken to have no free page for them (MemoryBudget::blob()): a
 * string goes into the first new block that has its pages left, otherwise into a new one. Each
 * new block leaves MemoryBudget::BIN_PAGES of its pages to the small allocations that land in it
 * between the strings, unless one string takes more of it. Pages that need not be one run, such
 * as many small allocations of one caller, take what the new blocks have left (fill()).
 */
final class PageSpace {

	/**
	 * Pages left in each new block.
	 *
	 * @var list<int>
	 */
	private array $left = [];

	/**
	 * Places a string.
	 *
	 * @param int $pages Pages the string takes (MemoryBudget::pages()), at most a block's.
	 * @return int The block it went into.
	 */
	public function put( int $pages ): int {
		foreach ( $this->left as $number => $left ) {
			if ( $pages <= $left ) {
				$this->left[ $number ] = $left - $pages;
				return $number;
			}
		}
		$this->left[] = max( 0, MemoryBudget::BLOCK_PAGES - MemoryBudget::BIN_PAGES - $pages );
		return count( $this->left ) - 1;
	}

	/**
	 * Places pages that need not be one run, such as the small allocations of a pack header's
	 * entries (MemoryBudget::blob()), in the pages that the new blocks have left, and gives the
	 * pages that do not fit there.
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
