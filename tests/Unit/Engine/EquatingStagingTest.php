<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Engine;

use BackupsForRestic\Tests\Support\EquatingFolder;

/**
 * Staging into a folder that takes several spellings for one name (EquatingStagingTestCase) on a
 * real file system: ext4 with casefold, which BFR_TEST_EQUATING_DIR names (EquatingFolder).
 */
final class EquatingStagingTest extends EquatingStagingTestCase {

	/** @var array{string, string} */
	private array $folders;

	protected function folders(): array {
		$this->folders = EquatingFolder::create( 'equating-staging' );
		return $this->folders;
	}

	protected function remove_folders(): void {
		EquatingFolder::remove( ...$this->folders );
	}
}
