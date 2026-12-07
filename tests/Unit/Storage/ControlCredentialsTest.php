<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Storage;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Storage\ControlCredentials;
use BackupsForRestic\Tests\Support\FixedRandom;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\TempDir;

/**
 * The control credential that a review gives the browser before it confirms a live change
 * (GitHub issue #93): bound to its holder and to the reviews that presented it, one per holder,
 * never stored itself.
 */
final class ControlCredentialsTest extends TestCase {

	private const string ADMIN = '1|session-of-the-admin';

	private const string REVIEW = 'backups_for_restic_live|https://example.com|files|apply|20261207T230000Z-0a9300|default|ab|';

	private string $directory;

	private FrozenClock $clock;

	protected function setUp(): void {
		$this->directory = TempDir::create( 'controls' );
		$this->clock     = new FrozenClock();
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	public function test_a_credential_holds_for_its_holder_and_its_review_until_the_review_is_unbound(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $credential );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
		self::assertTrue( $this->controls()->holds( $credential, self::ADMIN, self::REVIEW ), 'It uses nothing up, and another request reads the same store.' );
		$controls->unbind( $credential, self::ADMIN, self::REVIEW );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
		self::assertSame( [ [] ], array_column( $this->stored(), 'reviews' ), 'The credential stays, bound to no review.' );
		self::assertTrue( $controls->bind( $credential, self::ADMIN, self::REVIEW ), 'A later review binds itself to it again.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
	}

	public function test_a_review_that_presents_the_credential_of_its_holder_binds_itself_to_it(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$files      = self::REVIEW . 'files-of-another-restore';
		$database   = self::REVIEW . 'database';

		self::assertTrue( $controls->bind( $credential, self::ADMIN, $files ) );
		self::assertTrue( $this->controls()->bind( $credential, self::ADMIN, $database ), 'Another request binds to the same store.' );
		foreach ( [ self::REVIEW, $files, $database ] as $review ) {
			self::assertTrue( $controls->holds( $credential, self::ADMIN, $review ), $review );
		}
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'never-bound' ) );
		self::assertSame( [ array_map( static fn ( string $review ): string => hash( 'sha256', $review ), [ self::REVIEW, $files, $database ] ) ], array_column( $this->stored(), 'reviews' ), 'One record, the reviews in their order.' );

		$wrong = substr( $credential, 0, 63 ) . ( 'a' === $credential[63] ? 'b' : 'a' );
		foreach (
			[
				'another holder'           => [ $credential, '2|session-of-an-editor' ],
				'another session'          => [ $credential, '1|another-session' ],
				'another credential'       => [ $wrong, self::ADMIN ],
				'a credential of no form'  => [ strtoupper( $credential ), self::ADMIN ],
				'a credential of no store' => [ str_repeat( 'a', 64 ), self::ADMIN ],
			] as $case => [ $presented, $holder ]
		) {
			self::assertFalse( $controls->bind( $presented, $holder, $case ), $case );
			self::assertFalse( $controls->holds( $credential, self::ADMIN, $case ), $case . ': nothing was bound to the credential.' );
		}
		self::assertCount( 1, $this->stored(), 'A refused binding issues nothing.' );
	}

	public function test_the_confirmation_of_one_review_unbinds_that_review_alone(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW . 'first' );
		$controls->bind( $credential, self::ADMIN, self::REVIEW . 'second' );
		$controls->bind( $credential, self::ADMIN, self::REVIEW . 'third' );
		$file = $this->directory . '/control-credentials.json';

		$controls->unbind( $credential, self::ADMIN, self::REVIEW . 'second' );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'second' ) );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'first' ), 'The reviews still open stay bound.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'third' ) );

		$before = (string) file_get_contents( $file );
		$controls->unbind( $credential, self::ADMIN, self::REVIEW . 'second' );
		$controls->unbind( $credential, '2|session-of-an-editor', self::REVIEW . 'first' );
		$controls->unbind( str_repeat( 'a', 64 ), self::ADMIN, self::REVIEW . 'first' );
		$controls->unbind( 'no credential', self::ADMIN, self::REVIEW . 'first' );
		self::assertSame( $before, (string) file_get_contents( $file ), 'Another holder, another credential or a review that is not bound changes nothing.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'first' ) );

		$controls->unbind( $credential, self::ADMIN, self::REVIEW . 'first' );
		$controls->unbind( $credential, self::ADMIN, self::REVIEW . 'third' );
		self::assertSame( [ [] ], array_column( $this->stored(), 'reviews' ) );
		self::assertTrue( $controls->bind( $credential, self::ADMIN, self::REVIEW . 'later' ), 'The credential stays for later reviews of its holder.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'later' ) );
	}

	public function test_unbinding_a_review_keeps_the_credentials_of_other_holders(): void {
		$controls = $this->controls();
		$another  = $controls->issue( '2|session-of-an-editor', self::REVIEW );
		$this->clock->advance( 1 );
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$controls->bind( $credential, self::ADMIN, self::REVIEW . 'second' );

		$controls->unbind( $credential, self::ADMIN, self::REVIEW );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'second' ) );
		self::assertTrue( $controls->holds( $another, '2|session-of-an-editor', self::REVIEW ), 'The credential of another holder stays, with its review.' );
		self::assertCount( 2, $this->stored() );
	}

	public function test_each_review_that_binds_itself_gives_the_credential_a_lifetime_from_then(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$issued     = $this->clock->seconds;

		$this->clock->advance( ControlCredentials::LIFETIME - 10 );
		self::assertTrue( $controls->bind( $credential, self::ADMIN, self::REVIEW . 'later' ) );
		self::assertSame( [ $issued + 2 * ControlCredentials::LIFETIME - 10 ], array_column( $this->stored(), 'expires' ) );
		$this->clock->advance( ControlCredentials::LIFETIME - 1 );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'later' ), 'Valid until a lifetime after its last review.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'Also for the reviews bound before; their tokens have checks of their own.' );
		$this->clock->advance( 1 );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'later' ) );
		self::assertFalse( $controls->bind( $credential, self::ADMIN, self::REVIEW . 'too-late' ), 'An expired credential binds no review.' );
	}

	public function test_a_credential_serves_sixteen_reviews_and_the_oldest_gives_way(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW . '0' );
		for ( $number = 1; $number <= 16; $number++ ) {
			self::assertTrue( $controls->bind( $credential, self::ADMIN, self::REVIEW . $number ) );
		}

		self::assertSame( 16, ControlCredentials::REVIEWS );
		self::assertCount( 16, $this->stored()[0]['reviews'] ?? [] );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW . '0' ), 'The oldest review gave way.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . '1' ) );
		// A review that is bound already moves to the end instead of taking a second place.
		$controls->bind( $credential, self::ADMIN, self::REVIEW . '1' );
		self::assertCount( 16, $this->stored()[0]['reviews'] ?? [] );
		$controls->bind( $credential, self::ADMIN, self::REVIEW . '17' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . '1' ) );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW . '2' ), 'Then the next oldest gave way.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW . '17' ) );
	}

	public function test_a_credential_is_256_random_bits_as_hexadecimal_digits(): void {
		$credential = ( new ControlCredentials( $this->directory, new FixedRandom( 'controls', str_repeat( "\xff", 32 ) ), $this->clock ) )->issue( self::ADMIN, self::REVIEW );

		self::assertSame( str_repeat( 'f', 64 ), $credential );
		self::assertNotSame( $this->controls()->issue( self::ADMIN, self::REVIEW ), $this->controls()->issue( self::ADMIN, self::REVIEW ) );
	}

	public function test_a_credential_of_another_review_another_user_or_another_session_holds_nothing(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW . 'other-plan-job' ), 'another review' );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, str_replace( '|ab|', '|cd|', self::REVIEW ) ), 'another digest' );
		self::assertFalse( $controls->holds( $credential, '2|session-of-the-admin', self::REVIEW ), 'another user' );
		self::assertFalse( $controls->holds( $credential, '1|another-session', self::REVIEW ), 'another session' );
		self::assertFalse( $controls->holds( $credential, '', self::REVIEW ), 'no holder' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'It stays valid for its own.' );
	}

	public function test_a_wrong_credential_holds_nothing(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$other      = substr( $credential, 0, 63 ) . ( 'a' === $credential[63] ? 'b' : 'a' );

		foreach ( [ $other, '', 'short', $credential . 'a', strtoupper( $credential ), substr( $credential, 0, 63 ) . "\n", substr( $credential, 0, 63 ) . 'g', str_repeat( 'a', 100000 ) ] as $number => $wrong ) {
			self::assertFalse( $controls->holds( $wrong, self::ADMIN, self::REVIEW ), 'wrong ' . $number );
		}
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
	}

	public function test_a_value_of_another_form_is_no_credential_even_where_the_store_holds_its_hash(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$record     = $this->stored()[0];
		$file       = $this->directory . '/control-credentials.json';
		// Beside the credential, records of values that no review issues, as only whoever writes
		// the file could add them: a cookie of such a value is refused before any comparison.
		$values = [ 'short', strtoupper( $credential ), $credential . 'g' ];
		file_put_contents(
			$file,
			(string) json_encode(
				[
					'version'     => 1,
					'credentials' => [ $record, ...array_map( static fn ( string $value ): array => [ 'hash' => hash( 'sha256', $value ) ] + $record, $values ) ],
				]
			)
		);
		$before = (string) file_get_contents( $file );

		foreach ( $values as $value ) {
			self::assertFalse( $controls->holds( $value, self::ADMIN, self::REVIEW ), $value );
			self::assertFalse( $controls->bind( $value, self::ADMIN, self::REVIEW . 'later' ), $value );
			$controls->unbind( $value, self::ADMIN, self::REVIEW );
		}
		self::assertSame( $before, (string) file_get_contents( $file ), 'Nothing was bound or unbound.' );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'The store was read: the credential of the form holds.' );
	}

	public function test_a_new_credential_replaces_the_holders_earlier_one_with_its_reviews_and_no_other(): void {
		$controls = $this->controls();
		$first    = $controls->issue( self::ADMIN, self::REVIEW );
		$controls->bind( $first, self::ADMIN, self::REVIEW . 'of-another-restore' );
		$this->clock->advance( 1 );
		$another = $controls->issue( '2|session-of-an-editor', self::REVIEW );
		$this->clock->advance( 1 );
		$last   = $controls->issue( '3|third', self::REVIEW );
		$second = $controls->issue( self::ADMIN, self::REVIEW );

		self::assertFalse( $controls->holds( $first, self::ADMIN, self::REVIEW ), 'A new credential of the same review does not revive the first one.' );
		self::assertFalse( $controls->holds( $first, self::ADMIN, self::REVIEW . 'of-another-restore' ), 'Nor the reviews bound to it.' );
		self::assertFalse( $controls->holds( $second, self::ADMIN, self::REVIEW . 'of-another-restore' ), 'The new credential is bound to its own review only.' );
		self::assertFalse( $controls->bind( $first, self::ADMIN, self::REVIEW ), 'A review that presents the earlier one binds itself to nothing.' );
		self::assertTrue( $controls->holds( $second, self::ADMIN, self::REVIEW ) );
		self::assertTrue( $controls->holds( $another, '2|session-of-an-editor', self::REVIEW ), 'The credentials of other holders stay.' );
		self::assertTrue( $controls->holds( $last, '3|third', self::REVIEW ) );
		self::assertCount( 3, $this->stored() );
		self::assertStringContainsString( '"credentials":[{', (string) file_get_contents( $this->directory . '/control-credentials.json' ), 'The store stays a list where the first record goes.' );
	}

	public function test_a_credential_expires_with_its_review(): void {
		$controls = $this->controls();
		$early    = $controls->issue( self::ADMIN, self::REVIEW );
		$late     = $controls->issue( '2|another', self::REVIEW );

		$this->clock->advance( ControlCredentials::LIFETIME - 1 );
		self::assertTrue( $controls->holds( $early, self::ADMIN, self::REVIEW ) );
		$this->clock->advance( 1 );
		self::assertFalse( $controls->holds( $late, '2|another', self::REVIEW ) );
		$controls->issue( '3|third', self::REVIEW );
		self::assertSame( [ hash( 'sha256', '3|third' ) ], array_column( $this->stored(), 'holder' ), 'Expired credentials leave the store when one is issued.' );
	}

	public function test_a_credential_survives_a_clock_that_is_set_back_a_little(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		$this->clock->advance( -300 );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'Five minutes back, the most that the store allows.' );
		$this->clock->advance( -1 );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'A record that expires further ahead than a lifetime and the tolerance is none of this class.' );
	}

	public function test_the_store_is_private_and_holds_no_credential_no_holder_and_no_review(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );

		$file    = $this->directory . '/control-credentials.json';
		$content = (string) file_get_contents( $file );
		self::assertSame( 0600, fileperms( $file ) & 0777 );
		self::assertStringNotContainsString( $credential, $content );
		self::assertStringNotContainsString( 'session', $content );
		self::assertStringNotContainsString( 'example.com', $content );
		self::assertSame(
			[
				[
					'hash'    => hash( 'sha256', $credential ),
					'holder'  => hash( 'sha256', self::ADMIN ),
					'reviews' => [ hash( 'sha256', self::REVIEW ) ],
					'expires' => $this->clock->seconds + 86400,
				],
			],
			$this->stored()
		);
		self::assertSame( [], glob( $this->directory . '/*.tmp' ) );
	}

	public function test_the_credential_that_expires_first_gives_way_when_the_store_is_full(): void {
		$controls = new ControlCredentials( $this->directory, new SystemRandom(), $this->clock, 3 );
		$issued   = [];
		for ( $number = 0; $number < 5; $number++ ) {
			$issued[] = $controls->issue( 'holder-' . $number, self::REVIEW );
			$this->clock->advance( 1 );
		}

		self::assertCount( 3, $this->stored() );
		self::assertFalse( $controls->holds( $issued[0], 'holder-0', self::REVIEW ) );
		self::assertFalse( $controls->holds( $issued[1], 'holder-1', self::REVIEW ) );
		self::assertTrue( $controls->holds( $issued[2], 'holder-2', self::REVIEW ) );
		self::assertTrue( $controls->holds( $issued[4], 'holder-4', self::REVIEW ) );
	}

	public function test_a_damaged_store_is_treated_as_empty(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$file       = $this->directory . '/control-credentials.json';
		$sound      = (string) file_get_contents( $file );
		$record     = $this->stored()[0];

		$damaged = [
			'',
			'not json',
			substr( $sound, 0, -5 ),
			'[]',
			'{"version":2,"credentials":' . json_encode( [ $record ] ) . '}',
			'{"version":1,"credentials":"none"}',
			'{"version":1,"credentials":[' . str_repeat( '[', 600 ) . str_repeat( ']', 600 ) . ']}',
			json_encode(
				[
					'version'     => 1,
					'credentials' => [ [ 'expires' => PHP_INT_MAX ] + $record, [ 'hash' => strtoupper( $record['hash'] ) ] + $record, [ 'holder' => 7 ] + $record, [ 'reviews' => null ] + $record, [ 'reviews' => $record['reviews'][0] ] + $record, [ 'reviews' => [ 'first' => $record['reviews'][0] ] ] + $record, [ 'reviews' => [ ...$record['reviews'], 'not a hash' ] ] + $record, [ 'reviews' => array_fill( 0, 17, $record['reviews'][0] ) ] + $record, array_diff_key( $record, [ 'reviews' => true ] ) + [ 'review' => $record['reviews'][0] ], 'text', null ],
				]
			),
			str_repeat( ' ', 1 << 20 ) . $sound,
		];
		foreach ( $damaged as $number => $content ) {
			file_put_contents( $file, $content );
			self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'damage ' . $number );
		}

		$again = $controls->issue( self::ADMIN, self::REVIEW );
		self::assertCount( 1, $this->stored(), 'Issuing replaces what could not be read.' );
		self::assertTrue( $controls->holds( $again, self::ADMIN, self::REVIEW ) );
	}

	public function test_no_credential_is_issued_where_it_cannot_be_stored(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$moved      = $this->directory . '-moved';
		rename( $this->directory, $moved );
		try {
			self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'Without its store, no credential is known.' );
			self::assertFalse( $controls->bind( $credential, self::ADMIN, self::REVIEW . 'later' ), 'Nor is a review bound to it.' );
			try {
				$controls->issue( self::ADMIN, self::REVIEW );
				self::fail( 'A credential that is stored nowhere must not be handed out.' );
			} catch ( StorageFailed $failed ) {
				self::assertSame( [], $failed->context() );
			}
		} finally {
			rename( $moved, $this->directory );
		}
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
	}

	public function test_a_credential_is_issued_bound_and_unbound_only_with_exclusive_access(): void {
		$controls   = $this->controls();
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$lock       = $this->directory . '/control-credentials.lock';
		unlink( $lock );
		mkdir( $lock );
		try {
			foreach ( [ fn () => $controls->issue( '2|another', self::REVIEW ), fn () => $controls->bind( $credential, self::ADMIN, self::REVIEW . 'later' ), fn () => $controls->unbind( $credential, self::ADMIN, self::REVIEW ) ] as $number => $change ) {
				try {
					$change();
					self::fail( 'A change of the store must stop when the lock is unavailable: ' . $number );
				} catch ( StorageFailed ) {
					self::assertCount( 1, $this->stored() );
				}
			}
			self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'A reading of the store, which is replaced at once, needs no lock.' );
		} finally {
			rmdir( $lock );
		}
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ) );
	}

	public function test_the_store_keeps_64_credentials_and_one_at_least(): void {
		$controls = $this->controls();
		$issued   = [];
		for ( $number = 0; $number < 65; $number++ ) {
			$issued[] = $controls->issue( 'holder-' . $number, self::REVIEW );
			$this->clock->advance( 1 );
		}
		self::assertCount( 64, $this->stored() );
		self::assertFalse( $controls->holds( $issued[0], 'holder-0', self::REVIEW ) );
		self::assertTrue( $controls->holds( $issued[1], 'holder-1', self::REVIEW ) );

		TempDir::remove( $this->directory );
		$this->directory = TempDir::create( 'controls' );
		$single          = new ControlCredentials( $this->directory, new SystemRandom(), $this->clock, 1 );
		$first           = $single->issue( 'holder-a', self::REVIEW );
		$this->clock->advance( 1 );
		$second = $single->issue( 'holder-b', self::REVIEW );
		self::assertCount( 1, $this->stored() );
		self::assertFalse( $single->holds( $first, 'holder-a', self::REVIEW ) );
		self::assertTrue( $single->holds( $second, 'holder-b', self::REVIEW ) );
	}

	public function test_the_credential_that_expires_first_gives_way_also_where_it_came_later(): void {
		$controls = new ControlCredentials( $this->directory, new SystemRandom(), $this->clock, 2 );
		$early    = $controls->issue( 'holder-a', self::REVIEW );
		// A clock set back a little between two reviews: the later one expires first.
		$this->clock->advance( -100 );
		$sooner = $controls->issue( 'holder-b', self::REVIEW );
		$this->clock->advance( 100 );
		$latest = $controls->issue( 'holder-c', self::REVIEW );

		self::assertTrue( $controls->holds( $early, 'holder-a', self::REVIEW ) );
		self::assertFalse( $controls->holds( $sooner, 'holder-b', self::REVIEW ) );
		self::assertTrue( $controls->holds( $latest, 'holder-c', self::REVIEW ) );
	}

	public function test_a_store_larger_than_its_records_can_be_and_records_beyond_the_bound_are_not_read(): void {
		$controls   = new ControlCredentials( $this->directory, new SystemRandom(), $this->clock, 2 );
		$credential = $controls->issue( self::ADMIN, self::REVIEW );
		$file       = $this->directory . '/control-credentials.json';
		$sound      = (string) file_get_contents( $file );
		// 1024 bytes and 1,288 for each record that the bound allows: 200 and 68 for each of its 16 reviews.
		$largest = 1024 + 1288 * 2;
		file_put_contents( $file, str_pad( $sound, $largest ) );
		self::assertTrue( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'A store of the largest size is read.' );
		file_put_contents( $file, str_pad( $sound, $largest + 1 ) );
		self::assertFalse( $controls->holds( $credential, self::ADMIN, self::REVIEW ), 'One byte more, and it is not a store of this class.' );
		$single = new ControlCredentials( $this->directory, new SystemRandom(), $this->clock, 1 );
		file_put_contents( $file, str_pad( $sound, 1024 + 1288 + 1 ) );
		self::assertFalse( $single->holds( $credential, self::ADMIN, self::REVIEW ), 'The size follows the bound of one record.' );
		file_put_contents( $file, str_pad( $sound, 1024 + 1288 ) );
		self::assertTrue( $single->holds( $credential, self::ADMIN, self::REVIEW ) );

		$records = [];
		$tokens  = [];
		foreach ( [ 'holder-a', 'holder-b', 'holder-c' ] as $number => $holder ) {
			$tokens[ $holder ] = str_repeat( (string) $number, 64 );
			$records[]         = [
				'hash'    => hash( 'sha256', $tokens[ $holder ] ),
				'holder'  => hash( 'sha256', $holder ),
				'reviews' => [ hash( 'sha256', self::REVIEW ) ],
				'expires' => $this->clock->seconds + 1000 + $number,
			];
		}
		file_put_contents(
			$file,
			(string) json_encode(
				[
					'version'     => 1,
					'credentials' => $records,
				]
			)
		);
		self::assertTrue( $controls->holds( $tokens['holder-b'], 'holder-b', self::REVIEW ) );
		self::assertFalse( $controls->holds( $tokens['holder-c'], 'holder-c', self::REVIEW ), 'A record beyond the bound is not read.' );
	}

	public function test_the_largest_store_that_the_class_writes_is_read_again(): void {
		$controls = $this->controls();
		// Clocks far ahead write expiry times of eleven digits.
		$this->clock->seconds = 99999999999 - ControlCredentials::LIFETIME;
		$issued               = [];
		for ( $number = 0; $number < 64; $number++ ) {
			$holder            = 'holder-' . $number;
			$issued[ $holder ] = $controls->issue( $holder, self::REVIEW . '0' );
			for ( $review = 1; $review < 16; $review++ ) {
				$controls->bind( $issued[ $holder ], $holder, self::REVIEW . $review );
			}
		}

		self::assertCount( 64, $this->stored() );
		self::assertSame( array_fill( 0, 64, 16 ), array_map( 'count', array_column( $this->stored(), 'reviews' ) ) );
		self::assertLessThanOrEqual( 1024 + 1288 * 64, filesize( $this->directory . '/control-credentials.json' ) );
		foreach ( $issued as $holder => $credential ) {
			self::assertTrue( $controls->holds( $credential, $holder, self::REVIEW . '15' ), $holder );
		}
	}

	private function controls(): ControlCredentials {
		return new ControlCredentials( $this->directory, new SystemRandom(), $this->clock );
	}

	/**
	 * The records of the store as the file holds them.
	 *
	 * @return list<array<string, mixed>> Records.
	 */
	private function stored(): array {
		$data = json_decode( (string) file_get_contents( $this->directory . '/control-credentials.json' ), true );
		return is_array( $data ) && is_array( $data['credentials'] ?? null ) ? $data['credentials'] : [];
	}
}
