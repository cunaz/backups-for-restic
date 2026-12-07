<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs\Apply;

use BackupsForRestic\Tests\Support\EquatingHost;
use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The review of an apply into a live folder that takes several spellings for one name
 * (EquatingApplyTestCase) on any file system, with the rule of ext4's casefolding in PHP
 * (EquatingHost). Each test runs in a process of its own, which stands in for the functions by
 * which the review finds an entry.
 */
#[RunTestsInSeparateProcesses]
final class EquatingHostApplyTest extends EquatingApplyTestCase {

	private string $host;

	protected function folders(): array {
		[ $equating, $apart, $this->host ] = EquatingHost::create( 'apply', EquatingHost::casefold() );
		return [ $equating, $apart ];
	}

	protected function remove_folders(): void {
		TempDir::remove( $this->host );
	}
}
