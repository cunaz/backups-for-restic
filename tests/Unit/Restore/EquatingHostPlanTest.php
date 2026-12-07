<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Tests\Support\EquatingHost;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The review of a live folder that takes several spellings for one name (EquatingPlanTestCase)
 * on any file system, with the rule of ext4's casefolding in PHP (EquatingHost). Each test runs
 * in a process of its own, which stands in for the functions by which the review finds an entry.
 */
#[RunTestsInSeparateProcesses]
final class EquatingHostPlanTest extends EquatingPlanTestCase {

	private string $host;

	protected function equating_folder(): string {
		[ $live, , $this->host ] = EquatingHost::create( 'plan', EquatingHost::casefold() );
		return $live;
	}

	protected function remove_equating_folder(): void {
		TempDir::remove( $this->host );
	}
}
