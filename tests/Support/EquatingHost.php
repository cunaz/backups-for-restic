<?php
/**
 * Folders of a file system that takes several spellings for one name, as the classes under test
 * see them on any file system.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Stands in for the rule by which a file system compares names, where the test machine has no
 * such file system (EquatingFolder names a real one): the functions of tests/Fixtures/equating-host.php,
 * which the review of an apply and the staging of a restore ask whether an entry exists, find
 * below a folder of create() the entry whose name the rule takes for the name asked, as the file
 * system's lookup does, while readdir() lists every entry by its own name, as such a file
 * system does, and realpath() keeps the spelling asked, as PHP's own lookup does there. Only a
 * test that runs in a process of its own may use it. The rules approximate
 * the file systems that they are named after, for the names the tests use:
 *
 * - casefold(): ext4 and f2fs with casefold, which compare names after canonical decomposition
 *   and full case folding, and leave out characters that Unicode ignores by default;
 * - ntfs(): NTFS, which compares names by the simple uppercase of each character (its upcase
 *   table) and also finds an entry by its short name of eight and three characters, which
 *   create() takes as a list;
 * - apfs(): APFS as macOS formats it, case-insensitive, which compares names after canonical
 *   decomposition and simple case folding.
 */
final class EquatingHost {

	/**
	 * The equating folders of this process, by their path: the key of their rule, and the short
	 * names that they answer for, by the name of their entry.
	 *
	 * @var array<string, array{\Closure(string): string, array<string, string>}>
	 */
	private static array $folders = [];

	/**
	 * Paths, as the class under test asks them, at which lstat() finds nothing: an entry that
	 * went between two looks of the class under test.
	 *
	 * @var array<string, true>
	 */
	public static array $gone = [];

	/**
	 * How often the class under test opened each folder for reading, by the path it asked.
	 *
	 * @var array<string, int>
	 */
	public static array $readings = [];

	/**
	 * The time that the worker's clock shows to the staging of a restore, in the seconds of
	 * microtime( true ), or null for the system's clock.
	 */
	public static ?float $microtime = null;

	/**
	 * Makes a temporary folder whose names compare by a rule, and one beside it that keeps every
	 * spelling apart, and loads the functions that answer for them.
	 *
	 * @param string                 $prefix Name of the test's folders.
	 * @param \Closure(string):string $rule  Key of a name under the rule.
	 * @param array<string, string>  $short  Short names that the folder also answers for: the
	 *                                       short name => the name of the entry.
	 * @return array{string, string, string} The equating folder, the one that keeps spellings
	 *                                       apart, and their temporary root for TempDir::remove().
	 */
	public static function create( string $prefix, \Closure $rule, array $short = [] ): array {
		require_once dirname( __DIR__ ) . '/Fixtures/equating-host.php';
		// Infection ends a mutant's PHPUnit process at its timeout, but not this process of the
		// test's own: a loop that a mutant makes endless ends here after 30 s of CPU time.
		set_time_limit( 30 );
		$root = TempDir::create( 'equating-' . $prefix );
		Assert::assertTrue( mkdir( $root . '/folded' ) && mkdir( $root . '/apart' ) );
		self::$folders[ $root . '/folded' ] = [ $rule, $short ];
		return [ $root . '/folded', $root . '/apart', $root ];
	}

	/**
	 * The path at which the file system finds what a path names: below an equating folder, a name
	 * that its folder does not list stands for the entry whose name the rule takes for it, or
	 * whose short name it is.
	 *
	 * @param string $path Path as the code asks it.
	 * @return string The path of the entry found, or the path itself.
	 */
	public static function path( string $path ): string {
		foreach ( self::$folders as $folder => [ $rule, $short ] ) {
			if ( ! str_starts_with( $path, $folder . '/' ) ) {
				continue;
			}
			$found = $folder;
			foreach ( explode( '/', substr( $path, strlen( $folder ) + 1 ) ) as $name ) {
				$next = $found . '/' . $name;
				if ( ! \file_exists( $next ) && ! \is_link( $next ) ) {
					$entry = self::entry( $found, $name, $rule, $short );
					if ( null === $entry ) {
						return $path;
					}
					$next = $found . '/' . $entry;
				}
				$found = $next;
			}
			return $found;
		}
		return $path;
	}

	/**
	 * The canonical path of an entry as PHP's realpath() answers on such a file system: it looks
	 * up each name of the path as asked, so that a path through another spelling keeps the
	 * spelling that was asked where no link resolves.
	 *
	 * @param string $path Path as the code asks it.
	 * @return string|false Canonical path, or false.
	 */
	public static function realpath( string $path ): string|false {
		$found = self::path( $path );
		$real  = \realpath( $found );
		return $found !== $path && $real === $found ? $path : $real;
	}

	/**
	 * Reads an entry without following a link as the file system finds it, or nothing where a
	 * test said that the entry went.
	 *
	 * @param string $path Path as the code asks it.
	 * @return array<int|string, int>|false Its status, or false.
	 */
	public static function lstat( string $path ): array|false {
		return isset( self::$gone[ $path ] ) ? false : \lstat( self::path( $path ) );
	}

	/**
	 * Opens a folder for reading as the file system finds it, and counts the reading.
	 *
	 * @param string $path Path as the code asks it.
	 * @return resource|false Handle, or false.
	 */
	public static function opendir( string $path ) {
		self::$readings[ $path ] = ( self::$readings[ $path ] ?? 0 ) + 1;
		return \opendir( self::path( $path ) );
	}

	/**
	 * The rule of ext4 and f2fs with casefold: canonical decomposition, full case folding, and
	 * no characters that Unicode ignores by default. Decomposition needs the intl extension; a
	 * test that asks for the rule where PHP has none is skipped, as the planner's tests of
	 * comparisons with intl are.
	 */
	public static function casefold(): \Closure {
		self::require_intl();
		return static fn ( string $name ): string => mb_convert_case( (string) preg_replace( '/[\x{AD}\x{200B}-\x{200F}\x{2060}-\x{206F}\x{FEFF}]/u', '', self::decomposed( $name ) ), MB_CASE_FOLD, 'UTF-8' );
	}

	/**
	 * The rule of NTFS: the simple uppercase of each character.
	 */
	public static function ntfs(): \Closure {
		return static fn ( string $name ): string => mb_check_encoding( $name, 'UTF-8' ) ? mb_convert_case( $name, MB_CASE_UPPER_SIMPLE, 'UTF-8' ) : $name;
	}

	/**
	 * The rule of a case-insensitive APFS: canonical decomposition and simple case folding.
	 * Without the intl extension, a test that asks for it is skipped, as for casefold().
	 */
	public static function apfs(): \Closure {
		self::require_intl();
		return static fn ( string $name ): string => mb_convert_case( self::decomposed( $name ), MB_CASE_FOLD_SIMPLE, 'UTF-8' );
	}

	/**
	 * Skips the test where PHP has no intl extension, which canonical decomposition needs.
	 */
	private static function require_intl(): void {
		if ( ! class_exists( \Normalizer::class ) ) {
			Assert::markTestSkipped( 'The intl extension is not loaded.' );
		}
	}

	/**
	 * The entry of a folder that a name stands for.
	 *
	 * @param string                  $folder Folder.
	 * @param string                  $name   A name that the folder does not list.
	 * @param \Closure(string):string $rule   Key of a name.
	 * @param array<string, string>   $short  Short names of the equating folder's entries.
	 * @return string|null The entry's name, or null.
	 */
	private static function entry( string $folder, string $name, \Closure $rule, array $short ): ?string {
		$listed = array_diff( (array) scandir( $folder ), [ '.', '..' ] );
		if ( isset( $short[ $name ] ) && in_array( $short[ $name ], $listed, true ) ) {
			return $short[ $name ];
		}
		$key = $rule( $name );
		foreach ( $listed as $entry ) {
			if ( $rule( (string) $entry ) === $key ) {
				return (string) $entry;
			}
		}
		return null;
	}

	/**
	 * The canonical decomposition of a name in valid UTF-8, or the name itself. Only the rules
	 * call it, which a test without the intl extension does not get (require_intl()).
	 */
	private static function decomposed( string $name ): string {
		if ( ! mb_check_encoding( $name, 'UTF-8' ) ) {
			return $name;
		}
		$normal = \Normalizer::normalize( $name, \Normalizer::FORM_D );
		return is_string( $normal ) ? $normal : $name;
	}
}
