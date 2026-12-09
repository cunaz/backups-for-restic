<?php
/**
 * What the dump needs to know about a table.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Dump;

defined( 'ABSPATH' ) || exit;

/**
 * Name, CREATE statement, columns with their kinds, and the key whose columns order the pages.
 */
final readonly class Table {

	/** The longest file name that the filesystems of the plugin's hosts take, in bytes. */
	private const int MAX_FILE = 255;

	/**
	 * Describes a table.
	 *
	 * @param string                    $name    Table name.
	 * @param string                    $create  CREATE TABLE statement, on one line unless a name in it holds a line break (SqlFormatter::one_line()).
	 * @param array<int|string, string> $columns Column kinds by column name, in table order; PHP makes a name of digits such as "123" an integer key.
	 * @param string|null               $key     Name of the primary or unique key whose columns order the pages, or null if the table has none that can.
	 * @param list<KeyColumn>           $order   Columns of that key, in key order; empty without a key.
	 * @param string                    $engine  Storage engine from the definition, for example InnoDB; empty if unknown.
	 * @param string                    $digest  Hash of the definition without its AUTO_INCREMENT counter, of the columns and of the key; see Catalog.
	 * @param bool                      $wide    Whether a column can hold values of any size: TEXT, BLOB, JSON or spatial.
	 * @param list<string>              $converted Text columns whose values arrive converted to utf8mb4, so that they can arrive longer than they are stored.
	 * @param int                       $bound   Without such columns, the most bytes in which a row can arrive, as its column types allow; 0 if unknown.
	 */
	public function __construct(
		public string $name,
		public string $create,
		public array $columns,
		public ?string $key,
		public array $order,
		public string $engine = '',
		public string $digest = '',
		public bool $wide = false,
		public array $converted = [],
		public int $bound = 0
	) {
	}

	/**
	 * Whether a transaction gives every read of the table the same snapshot.
	 *
	 * @return bool True for InnoDB.
	 */
	public function versioned(): bool {
		return 0 === strcasecmp( $this->engine, 'InnoDB' );
	}

	/**
	 * File name inside spool/database/, safe for every filesystem: 010-, the name with each byte
	 * outside [A-Za-z0-9_$-] percent-encoded, and .sql. Filesystems take at most 255 bytes, and a
	 * name of more than about 40 letters of a two-byte script, as Cyrillic, or 27 of CJK, is longer
	 * encoded. Such a name keeps as many of its characters, encoded, as fit before a tilde and the
	 * first 32 hex digits of the SHA-256 of the whole name: every other file name has the tilde
	 * encoded, so no two tables share a file, and every name whose file name fits keeps it.
	 *
	 * @return string File name such as 010-wp_posts.sql, at most 255 bytes.
	 */
	public function file(): string {
		$file = '010-' . self::encoded( $this->name ) . '.sql';
		if ( strlen( $file ) <= self::MAX_FILE ) {
			return $file;
		}
		$hash       = '~' . substr( hash( 'sha256', $this->name ), 0, 32 ) . '.sql';
		$room       = self::MAX_FILE - strlen( '010-' ) - strlen( $hash );
		$kept       = '';
		$characters = preg_split( '//u', $this->name, -1, PREG_SPLIT_NO_EMPTY );
		// A name that is not UTF-8, which no server gives the dump, is cut between its bytes.
		foreach ( false === $characters ? str_split( $this->name ) : $characters as $character ) {
			$piece = self::encoded( $character );
			if ( strlen( $kept ) + strlen( $piece ) > $room ) {
				break;
			}
			$kept .= $piece;
		}
		return '010-' . $kept . $hash;
	}

	/**
	 * Percent-encodes each byte outside [A-Za-z0-9_$-].
	 *
	 * @param string $text Name or a part of it.
	 * @return string Encoded text.
	 */
	private static function encoded( string $text ): string {
		return (string) preg_replace_callback( '/[^A-Za-z0-9_$-]/', static fn ( array $character ): string => sprintf( '%%%02X', ord( $character[0] ) ), $text );
	}
}
