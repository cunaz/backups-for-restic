<?php
/**
 * The functions by which the review of an apply and the staging of a restore look up an entry,
 * as a file system that takes several spellings for one name answers them, for the tests that
 * tests/Support/EquatingHost.php serves: below a folder that EquatingHost::create() made, a name
 * that the folder does not list finds the entry whose name its rule takes for it, whether the
 * classes ask if it exists, what it is, its canonical path, its size, or open it. They read the
 * names of a folder with readdir(), which lists each entry by its own name, as such a file
 * system does; opendir() counts how often each folder is opened (EquatingHost::$readings), and
 * lstat() finds nothing at a path that a test names in EquatingHost::$gone, as if the entry went
 * between two looks of the class under test. The staging also reads the worker's clock here
 * (EquatingHost::$microtime). Renaming, removing and creating folders are not emulated: no
 * test lets the classes change an entry through another spelling.
 *
 * Namespaced code that calls a function without a leading backslash gets the function of its own
 * namespace when one exists, and PHP keeps the function that it found for each call once the call
 * ran. So only a test that PHPUnit runs in a process of its own loads this file, before any class
 * of these namespaces has called these functions; the class under test is then the one that
 * process loaded, a mutated one under Infection too.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Restore {

	use BackupsForRestic\Tests\Support\EquatingHost;

	/**
	 * Whether an entry exists, following a link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return bool Whether it exists.
	 */
	function file_exists( string $filename ): bool {
		return \file_exists( EquatingHost::path( $filename ) );
	}

	/**
	 * Whether an entry is a symbolic link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return bool Whether it is one.
	 */
	function is_link( string $filename ): bool {
		return \is_link( EquatingHost::path( $filename ) );
	}

	/**
	 * Reads an entry without following a link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return array<int|string, int>|false Its status, or false.
	 */
	function lstat( string $filename ): array|false {
		return EquatingHost::lstat( $filename );
	}

	/**
	 * Opens a folder for reading, as the file system finds it.
	 *
	 * @param string $directory Path.
	 * @return resource|false Handle, or false.
	 */
	function opendir( string $directory ) {
		return EquatingHost::opendir( $directory );
	}

	/**
	 * Whether an entry is a folder, following a link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return bool Whether it is one.
	 */
	function is_dir( string $filename ): bool {
		return \is_dir( EquatingHost::path( $filename ) );
	}

	/**
	 * The canonical path of an entry as PHP finds it on such a file system: its own lookup of each
	 * name keeps the spelling that was asked.
	 *
	 * @param string $path Path.
	 * @return string|false Canonical path, or false.
	 */
	function realpath( string $path ): string|false {
		return EquatingHost::realpath( $path );
	}

	/**
	 * The size of a file, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return int|false Size in bytes, or false.
	 */
	function filesize( string $filename ): int|false {
		return \filesize( EquatingHost::path( $filename ) );
	}

	/**
	 * Opens a file as the file system finds it: through another spelling, the entry that it
	 * stands for, which a mode that creates finds there already.
	 *
	 * @param string $filename Path.
	 * @param string $mode     Mode.
	 * @return resource|false Stream, or false.
	 */
	function fopen( string $filename, string $mode ) {
		return \fopen( EquatingHost::path( $filename ), $mode );
	}
}

namespace BackupsForRestic\Engine\Restore {

	use BackupsForRestic\Tests\Support\EquatingHost;

	/**
	 * Whether an entry exists, following a link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return bool Whether it exists.
	 */
	function file_exists( string $filename ): bool {
		return \file_exists( EquatingHost::path( $filename ) );
	}

	/**
	 * Whether an entry is a symbolic link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return bool Whether it is one.
	 */
	function is_link( string $filename ): bool {
		return \is_link( EquatingHost::path( $filename ) );
	}

	/**
	 * Reads an entry without following a link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return array<int|string, int>|false Its status, or false.
	 */
	function lstat( string $filename ): array|false {
		return EquatingHost::lstat( $filename );
	}

	/**
	 * Opens a folder for reading, as the file system finds it.
	 *
	 * @param string $directory Path.
	 * @return resource|false Handle, or false.
	 */
	function opendir( string $directory ) {
		return EquatingHost::opendir( $directory );
	}

	/**
	 * Whether an entry is a folder, following a link, as the file system finds it.
	 *
	 * @param string $filename Path.
	 * @return bool Whether it is one.
	 */
	function is_dir( string $filename ): bool {
		return \is_dir( EquatingHost::path( $filename ) );
	}

	/**
	 * The canonical path of an entry as PHP finds it on such a file system: its own lookup of each
	 * name keeps the spelling that was asked.
	 *
	 * @param string $path Path.
	 * @return string|false Canonical path, or false.
	 */
	function realpath( string $path ): string|false {
		return EquatingHost::realpath( $path );
	}

	/**
	 * The time as the worker's clock shows it to the staging, which reads a folder for another
	 * spelling only until the deadline of its tick: the time that a test set in
	 * EquatingHost::$microtime, or the system's.
	 *
	 * @param bool $as_float Whether to answer the seconds as a float.
	 * @return string|float Time.
	 */
	function microtime( bool $as_float = false ): string|float {
		return $as_float && null !== EquatingHost::$microtime ? EquatingHost::$microtime : \microtime( $as_float );
	}
}
