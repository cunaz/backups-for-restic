<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Restore;

use BackupsForRestic\Tests\Support\EquatingFolder;

/**
 * The review of a live folder that takes several spellings for one name (EquatingPlanTestCase)
 * on a real file system: ext4 with casefold, which BFR_TEST_EQUATING_DIR names (EquatingFolder).
 */
final class EquatingFolderPlanTest extends EquatingPlanTestCase {

	private string $apart;

	protected function equating_folder(): string {
		[ $live, $this->apart ] = EquatingFolder::create( 'equating-plan' );
		return $live;
	}

	protected function remove_equating_folder(): void {
		EquatingFolder::remove( $this->live, $this->apart );
	}
}
