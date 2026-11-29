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
 * string goes into the first new block that has its pages left, otherwise into a new one. In a
 * block the strings lie back to back; a string given back is always the one made last there.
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
		$this->left[] = MemoryBudget::BLOCK_PAGES - $pages;
		return count( $this->left ) - 1;
	}

	/**
	 * Gives back the string made last in a block.
	 *
	 * @param int $block What put() returned for it.
	 * @param int $pages Its pages.
	 */
	public function give_back( int $block, int $pages ): void {
		if ( isset( $this->left[ $block ] ) ) {
			$this->left[ $block ] += $pages;
		}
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
