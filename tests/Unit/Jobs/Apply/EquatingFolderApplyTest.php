<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs\Apply;

use BackupsForRestic\Tests\Support\EquatingFolder;

/**
 * The review of an apply into a live folder that takes several spellings for one name
 * (EquatingApplyTestCase) on a real file system: ext4 with casefold, which BFR_TEST_EQUATING_DIR
 * names (EquatingFolder).
 */
final class EquatingFolderApplyTest extends EquatingApplyTestCase {

	/** @var array{string, string} */
	private array $folders;

	protected function folders(): array {
		$this->folders = EquatingFolder::create( 'equating-apply' );
		return $this->folders;
	}

	protected function remove_folders(): void {
		EquatingFolder::remove( ...$this->folders );
	}
}
