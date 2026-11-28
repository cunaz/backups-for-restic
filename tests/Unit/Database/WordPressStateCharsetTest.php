<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\WordPressState;
use BackupsForRestic\Exception\DatabaseFailed;
use PHPUnit\Framework\TestCase;

/**
 * The character set in which a restore reads and writes the roles and plugins as WordPress
 * does: the one in which the site's own connection receives its results.
 */
final class WordPressStateCharsetTest extends TestCase {

	/** A connection whose session receives its results in the given character set, or unconverted. */
	private static function connection( ?string $results ): Connection {
		return new class( $results ) implements Connection {
			public function __construct( private ?string $results ) {}

			public function rows( string $sql ): array {
				if ( 'SELECT @@SESSION.character_set_results AS results' !== $sql ) {
					throw new \LogicException( 'Unexpected query: ' . $sql );
				}
				return [ [ 'results' => $this->results ] ];
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'Naming the character set changes nothing: ' . $sql );
			}
		};
	}

	public function test_the_character_set_is_the_one_in_which_the_sites_connection_receives_its_results(): void {
		self::assertSame( 'latin1', WordPressState::charset( self::connection( 'latin1' ) ) );
		self::assertSame( 'utf8mb4', WordPressState::charset( self::connection( 'utf8mb4' ) ) );
		// utf8mb3 takes only characters that utf8mb4 encodes the same way, and its names are deprecated.
		self::assertSame( 'utf8mb4', WordPressState::charset( self::connection( 'utf8mb3' ) ) );
		self::assertSame( 'utf8mb4', WordPressState::charset( self::connection( 'utf8' ) ) );
		// Results that the server does not convert are the stored bytes.
		self::assertSame( 'binary', WordPressState::charset( self::connection( null ) ) );
		self::assertSame( 'binary', WordPressState::charset( self::connection( 'binary' ) ) );
		self::assertSame( str_repeat( 'a', 32 ), WordPressState::charset( self::connection( str_repeat( 'a', 32 ) ) ) );
	}

	public function test_a_name_that_names_no_character_set_never_reaches_a_statement(): void {
		foreach ( [ '', 'latin1) AS BINARY), (SELECT 1', 'Latin1', "latin1\n", 'latin-1', str_repeat( 'a', 33 ) ] as $name ) {
			try {
				WordPressState::charset( self::connection( $name ) );
				self::fail( 'The character set ' . json_encode( $name, JSON_THROW_ON_ERROR ) . ' was accepted.' );
			} catch ( DatabaseFailed $refused ) {
				self::assertSame( 'The database connection of the site uses a character set that the restore cannot name.', $refused->getMessage() );
			}
		}
	}
}
