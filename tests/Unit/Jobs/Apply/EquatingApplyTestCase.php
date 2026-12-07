<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs\Apply;

use BackupsForRestic\Support\GoQuote;
use BackupsForRestic\Tests\Support\ApplySite;
use PHPUnit\Framework\TestCase;

/**
 * The review of an apply into a live folder that takes several spellings for one name as ext4
 * and f2fs with casefold do, whose private files lie in a folder that keeps spellings apart, as
 * a site's private directory can while its uploads are casefolded. What the folder cannot tell
 * apart the review refuses, with a reason of its own and the other spelling, so that no apply
 * starts that would change a live file the plan did not name with its bytes.
 * EquatingFolderApplyTest runs these tests on a real file system, EquatingHostApplyTest on any
 * with the rule in PHP (EquatingHost).
 */
abstract class EquatingApplyTestCase extends TestCase {

	private ApplySite $site;

	/**
	 * Makes the folder that takes several spellings for one name and one beside it that keeps
	 * them apart.
	 *
	 * @return array{string, string} The equating folder, and the other.
	 */
	abstract protected function folders(): array;

	/** Removes what folders() made. */
	abstract protected function remove_folders(): void;

	protected function setUp(): void {
		[ $equating, $apart ] = $this->folders();
		$this->site           = new ApplySite( 'equating-apply', $apart, $equating . '/live' );
	}

	protected function tearDown(): void {
		// A test without an equating folder was skipped before it had a site.
		if ( isset( $this->site ) ) {
			$this->site->remove();
			unset( $this->site );
			$this->remove_folders();
		}
	}

	public function test_a_live_file_that_the_folder_holds_under_another_spelling_is_refused_and_named(): void {
		file_put_contents( $this->site->live . '/strasse.jpg', 'live' );
		file_put_contents( $this->site->files . $this->site->live . '/straße.jpg', 'snapshot' );
		$this->site->write_report( null );
		$plan = $this->site->changes->preview( $this->site->restore );
		$row  = $this->row( $plan['entries'], '/straße.jpg' );
		self::assertSame( [ 'refuse', 'equated_destination' ], [ $row['action'], $row['reason'] ], 'The review planned to change strasse.jpg through the name straße.jpg.' );
		self::assertSame( [ $this->spelled( '/strasse.jpg' ), $this->spelled( '/straße.jpg' ) ], [ $row['spelling'] ?? null, $row['spelled'] ?? null ] );
		self::assertFalse( $plan['applicable'] );
		self::assertSame( 'live', file_get_contents( $this->site->live . '/strasse.jpg' ) );
	}

	/**
	 * A live path below the site's live folder as the review shows a spelling: quoted, and every
	 * character outside ASCII escaped, so that two spellings that look alike differ on screen.
	 */
	private function spelled( string $path ): string {
		return GoQuote::quote( $this->site->live . $path, GoQuote::OUTSIDE_ASCII );
	}

	/**
	 * The entry of a preview whose destination is the live path below the site's live folder.
	 *
	 * @param list<array<string, mixed>> $entries Entries as the preview shows them.
	 * @return array<string, mixed>
	 */
	private function row( array $entries, string $path ): array {
		foreach ( $entries as $entry ) {
			if ( GoQuote::quote( $this->site->live . $path ) === $entry['destination'] ) {
				return $entry;
			}
		}
		self::fail( 'The preview has no entry for ' . json_encode( $path ) . '.' );
	}
}
