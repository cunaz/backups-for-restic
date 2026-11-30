<?php
/**
 * Counts how often a memory budget asks PHP to give back what it keeps.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use BackupsForRestic\Engine\MemoryBudget;

/**
 * Makes budgets that ask PHP to give back the memory it keeps for reuse, as a job's budget
 * does (MemoryBudget::measure()), and counts the asks: a test sees when the engine asked,
 * whatever PHP had to give back then.
 */
final class GiveBacks {

	/** How often the budgets asked. */
	public int $asked = 0;

	/**
	 * A budget of the given limit whose asks are counted.
	 *
	 * @param int $limit PHP's memory limit as the budget takes it.
	 */
	public function budget( int $limit ): MemoryBudget {
		return new MemoryBudget(
			$limit,
			function (): void {
				++$this->asked;
				gc_mem_caches();
			}
		);
	}
}
