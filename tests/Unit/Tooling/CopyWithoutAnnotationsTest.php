<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Tooling;

use BackupsForRestic\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/copy-without-annotations.php copies the package with every annotation of PHP_CodeSniffer
 * switched off, so that Plugin Check reports on the copy what the annotations hide, and it checks
 * such a copy (docs/04 §5.8). The tests run the PHP_CodeSniffer of the repository, 3.13.6 as in
 * Plugin Check 2.2.0, on a package with every form of annotation and on its copy.
 */
final class CopyWithoutAnnotationsTest extends TestCase {

	/**
	 * Every form of annotation that PHP_CodeSniffer 3.13.6 honours, in each kind of comment. Each
	 * one hides a call of sizeof(), which Generic.PHP.ForbiddenFunctions reports, or turns its
	 * report into a warning; the calls on lines 17 and 31 are reported as errors.
	 */
	private const string FORMS = <<<'PHP'
		<?php
		$a = [];
		sizeof( $a ); // phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- A trailing annotation.
		// phpcs:ignore Generic.PHP.ForbiddenFunctions -- An annotation on the line before.
		sizeof( $a );
		# PHPCS:IGNORE
		sizeof( $a );
		/* @phpcs:ignore */
		sizeof( $a );
		/*
		 * The last line of a block comment.
		 * phpcs:ignore */
		sizeof( $a );
		// phpcs:disable Generic.PHP.ForbiddenFunctions.FoundWithAlternative
		sizeof( $a );
		// phpcs:enable
		sizeof( $a );
		/**
		 * @phpcs:disable
		 */
		sizeof( $a );
		/** @see phpcs:enable */
		// @codingStandardsIgnoreLine
		sizeof( $a );
		// @codingStandardsIgnoreStart
		sizeof( $a );
		// @codingStandardsIgnoreEnd
		// phpcs:set Generic.PHP.ForbiddenFunctions error false
		sizeof( $a );
		// @codingStandardsChangeSetting Generic.PHP.ForbiddenFunctions error true
		sizeof( $a );

		PHP;

	/**
	 * Markers outside comments, which PHP_CodeSniffer does not read, and one in a comment that it
	 * does not read as an annotation. Both calls are reported in the package and in the copy.
	 */
	private const string NOT_ANNOTATIONS = <<<'PHP'
		<?php
		$text = '// phpcs:disable';
		$more = "@codingStandardsIgnoreStart";
		$here = <<<TEXT
		phpcs:disable
		TEXT;
		$now  = <<<'TEXT'
		// @codingStandardsIgnoreStart
		TEXT;
		sizeof( $text ); // This comment mentions phpcs:ignore and is no annotation.
		?>
		// phpcs:ignore
		<?php sizeof( $more );

		PHP;

	/** The package: path => content, or null for a folder. */
	private const array PACKAGE = [
		'forms.php'                => self::FORMS,
		'not-annotations.php'      => self::NOT_ANNOTATIONS,
		'ignored-file.php'         => "<?php // phpcs:ignoreFile\nsizeof( [] );\n",
		'ignored-file-old.php'     => "<?php\n/* @codingStandardsIgnoreFile */\nsizeof( [] );\n",
		'late-ignore-file.php'     => "<?php\nsizeof( [] );\nsizeof( [] );\n// phpcs:ignoreFile\n",
		'readme.txt'               => "// phpcs:ignore stays in a file that is not PHP.\n",
		'assets'                   => null,
		'assets/empty'             => null,
		'src'                      => null,
		'src/Inner'                => null,
		'src/Inner/InnerClass.php' => "<?php\nsizeof( [] ); // phpcs:ignore Generic.PHP.ForbiddenFunctions.FoundWithAlternative -- In a folder.\n",
	];

	private string $scratch;

	protected function setUp(): void {
		$this->scratch = TempDir::create( 'copy-without-annotations' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->scratch );
	}

	public function test_php_codesniffer_reports_on_the_copy_every_finding_that_an_annotation_hides_in_the_package(): void {
		$package = $this->package();
		self::assertSame(
			[
				'forms.php 17 ERROR',
				'forms.php 29 WARNING',
				'forms.php 31 ERROR',
				'not-annotations.php 10 ERROR',
				'not-annotations.php 13 ERROR',
			],
			$this->phpcs( $package )
		);

		[ $status, $output ] = $this->run_script( [ $package, $this->scratch . '/copy' ] );
		self::assertSame( 0, $status, $output );
		self::assertSame(
			[
				'forms.php 3 ERROR',
				'forms.php 5 ERROR',
				'forms.php 7 ERROR',
				'forms.php 9 ERROR',
				'forms.php 13 ERROR',
				'forms.php 15 ERROR',
				'forms.php 17 ERROR',
				'forms.php 21 ERROR',
				'forms.php 24 ERROR',
				'forms.php 26 ERROR',
				'forms.php 29 ERROR',
				'forms.php 31 ERROR',
				'ignored-file-old.php 3 ERROR',
				'ignored-file.php 2 ERROR',
				'late-ignore-file.php 2 ERROR',
				'late-ignore-file.php 3 ERROR',
				'not-annotations.php 10 ERROR',
				'not-annotations.php 13 ERROR',
				'src/Inner/InnerClass.php 2 ERROR',
			],
			$this->phpcs( $this->scratch . '/copy' )
		);
	}

	public function test_the_copy_lists_the_annotations_by_form_and_changes_one_byte_of_each_marker_in_comments_only(): void {
		[ $status, $output ] = $this->run_script( [ $this->package(), $this->scratch . '/copy' ] );
		self::assertSame( 0, $status, $output );
		self::assertStringContainsString(
			"     1 phpcs:set\n     2 phpcs:ignoreFile\n     2 phpcs:disable\n     2 phpcs:enable\n     6 phpcs:ignore\n"
			. "     1 @codingStandardsIgnoreFile\n     1 @codingStandardsChangeSetting\n     1 @codingStandardsIgnoreStart\n"
			. "     1 @codingStandardsIgnoreEnd\n     1 @codingStandardsIgnoreLine\n"
			. "18 annotations in 5 files. Other markers in comments, switched off as well: 1.\n",
			$output
		);
		$expected = self::PACKAGE;
		foreach ( $expected as $name => $content ) {
			if ( null !== $content && str_ends_with( $name, '.php' ) ) {
				$expected[ $name ] = str_replace( [ 'phpcs:', 'PHPCS:', '@codingStandards' ], [ 'phpcs-', 'PHPCS-', '-codingStandards' ], $content );
			}
		}
		$expected['not-annotations.php'] = str_replace( 'mentions phpcs:ignore', 'mentions phpcs-ignore', self::NOT_ANNOTATIONS );
		self::assertSame( $expected, $this->tree( $this->scratch . '/copy' ) );

		[ $status, $output ] = $this->run_script( [ '--check', $this->scratch . '/package', $this->scratch . '/copy' ] );
		self::assertSame( 0, $status, $output );
		self::assertSame( "The copy differs from the package in 19 comments in 6 files and in nothing else: the same files and folders, each of the same size and with as many lines, and the same code.\n", $output );
	}

	public function test_a_package_without_annotations_fails_with_its_copy(): void {
		$package = $this->package(
			[
				'not-annotations.php' => self::NOT_ANNOTATIONS,
				'readme.txt'          => self::PACKAGE['readme.txt'],
			]
		);

		[ $status, $output ] = $this->run_script( [ $package, $this->scratch . '/copy' ] );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( "0 annotations in 0 files. Other markers in comments, switched off as well: 1.\n", $output );
		self::assertStringContainsString( '::error::The package holds no annotation to switch off, so the scan without annotations shows nothing.', $output );
	}

	/**
	 * A copy that is not the package with its annotations switched off, and what the check says.
	 *
	 * @return iterable<string, array{callable(string): void, string}>
	 */
	public static function wrong_copies(): iterable {
		yield 'a file missing' => [ static fn ( string $copy ) => unlink( "$copy/src/Inner/InnerClass.php" ), 'The copy has no file src/Inner/InnerClass.php.' ];
		yield 'a folder missing' => [ static fn ( string $copy ) => rmdir( "$copy/assets/empty" ), 'The copy has no folder assets/empty.' ];
		yield 'a file more' => [ static fn ( string $copy ) => touch( "$copy/assets/more.php" ), 'The copy has a file assets/more.php, which the package does not have.' ];
		yield 'a file for a folder' => [
			static function ( string $copy ): void {
				rmdir( "$copy/assets/empty" );
				touch( "$copy/assets/empty" );
			},
			'The copy has no folder assets/empty.',
		];
		yield 'a longer file' => [ static fn ( string $copy ) => file_put_contents( "$copy/forms.php", ' ', FILE_APPEND ), 'forms.php has another size or another number of lines in the copy.' ];
		yield 'a line more' => [ static fn ( string $copy ) => self::edit( "$copy/forms.php", "\$a = [];\n", "\$a=\n[];\n" ), 'forms.php has another size or another number of lines in the copy.' ];
		yield 'a file that is not PHP' => [ static fn ( string $copy ) => self::edit( "$copy/readme.txt", 'phpcs:ignore', 'phpcs-ignore' ), 'readme.txt differs in the copy.' ];
		yield 'other code' => [ static fn ( string $copy ) => self::edit( "$copy/forms.php", "\$a = [];\n", "\$b = [];\n" ), 'forms.php line 2: the copy differs outside a comment.' ];
		yield 'a marker switched off in a string' => [ static fn ( string $copy ) => self::edit( "$copy/not-annotations.php", "'// phpcs:disable'", "'// phpcs-disable'" ), 'not-annotations.php line 2: the copy differs outside a comment.' ];
		yield 'another token' => [ static fn ( string $copy ) => self::edit( "$copy/forms.php", "\$a = [];\n", "\$a =-[];\n" ), 'forms.php line 2: the copy has another token.' ];
		yield 'other tokens' => [ static fn ( string $copy ) => self::edit( "$copy/forms.php", "\$a = [];\n", "\$a  =[];\n" ), 'forms.php has other tokens in the copy.' ];
		yield 'a comment changed beyond its marker' => [ static fn ( string $copy ) => self::edit( "$copy/forms.php", 'A trailing annotation.', 'A trailing annotation!' ), 'forms.php line 3: a comment differs in more than the markers of annotations.' ];
		yield 'a marker changed into another character' => [ static fn ( string $copy ) => self::edit( "$copy/forms.php", '# PHPCS-IGNORE', '# PHPCS_IGNORE' ), 'forms.php line 6: a comment differs in more than the markers of annotations.' ];
		yield 'an annotation left on' => [ static fn ( string $copy ) => self::edit( "$copy/forms.php", '// phpcs-enable', '// phpcs:enable' ), 'forms.php line 16: a comment of the copy still holds the marker of an annotation.' ];
		yield 'an old annotation left on' => [ static fn ( string $copy ) => self::edit( "$copy/ignored-file-old.php", '/* -codingStandardsIgnoreFile */', '/* @codingStandardsIgnoreFile */' ), 'ignored-file-old.php line 2: a comment of the copy still holds the marker of an annotation.' ];
	}

	/**
	 * @param callable(string): void $change  Changes the copy.
	 * @param string                 $problem What the check says.
	 */
	#[DataProvider( 'wrong_copies' )]
	public function test_a_copy_that_differs_in_more_than_the_annotations_or_keeps_one_fails_the_check( callable $change, string $problem ): void {
		$package = $this->package();
		$copy    = $this->scratch . '/copy';

		[ $status, $output ] = $this->run_script( [ $package, $copy ] );
		self::assertSame( 0, $status, $output );
		$change( $copy );

		[ $status, $output ] = $this->run_script( [ '--check', $package, $copy ] );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error::' . $problem, $output );
	}

	public function test_a_copy_that_is_the_package_fails_the_check(): void {
		$package = $this->package();

		[ $status, $output ] = $this->run_script( [ '--check', $package, $package ] );
		self::assertSame( 1, $status, $output );
		self::assertStringContainsString( '::error::forms.php line 3: a comment of the copy still holds the marker of an annotation.', $output );

		$plain = $this->package( [ 'plain.php' => "<?php\n// A comment.\nsizeof( [] );\n" ], 'plain' );

		[ $status, $output ] = $this->run_script( [ '--check', $plain, $plain ] );
		self::assertSame( 1, $status, $output );
		self::assertSame( "::error::The copy is the package: it switches no annotation off.\n", $output );
	}

	public function test_a_file_that_php_codesniffer_leaves_out_by_a_marker_outside_a_comment_fails_the_check(): void {
		$package = $this->package(
			[
				'string.php' => "<?php\n\$marker = 'phpcs:ignoreFile';\nsizeof( [] );\n",
				'other.php'  => "<?php\nsizeof( [] ); // phpcs:ignore\n",
			]
		);
		self::assertSame( [], $this->phpcs( $package ) );

		[ $status, $output ] = $this->run_script( [ $package, $this->scratch . '/copy' ] );
		self::assertSame( 0, $status, $output );
		[ $status, $output ] = $this->run_script( [ '--check', $package, $this->scratch . '/copy' ] );
		self::assertSame( 1, $status, $output );
		self::assertSame( "::error::string.php: the first two lines of the copy still hold the marker of an ignored file, which PHP_CodeSniffer reads even outside a comment.\n", $output );
		self::assertSame( [ 'other.php 2 ERROR' ], $this->phpcs( $this->scratch . '/copy' ) );
	}

	public function test_wrong_arguments_an_existing_copy_and_a_link_end_with_status_two(): void {
		$package = $this->package();
		foreach ( [ [], [ $package ], [ '--check', $package ], [ '--other', $package ], [ $package, $this->scratch . '/copy', 'more' ] ] as $arguments ) {
			self::assertSame( [ 2, "Usage: php bin/copy-without-annotations.php [--check] PACKAGE COPY\n" ], $this->run_script( $arguments ) );
		}
		self::assertSame( [ 2, $this->scratch . "/missing is not a folder.\n" ], $this->run_script( [ $this->scratch . '/missing', $this->scratch . '/copy' ] ) );
		self::assertSame( [ 2, "Cannot create $package: it exists, or its folder does not.\n" ], $this->run_script( [ $package, $package ] ) );
		self::assertSame( [ 2, 'Cannot create ' . $this->scratch . "/missing/copy: it exists, or its folder does not.\n" ], $this->run_script( [ $package, $this->scratch . '/missing/copy' ] ) );
		self::assertSame( [ 2, "$package and " . $this->scratch . "/missing must be folders.\n" ], $this->run_script( [ '--check', $package, $this->scratch . '/missing' ] ) );

		symlink( $package . '/forms.php', $package . '/link.php' );
		self::assertSame( [ 2, "$package holds link.php, which is neither a file nor a folder.\n" ], $this->run_script( [ $package, $this->scratch . '/copy' ] ) );
	}

	/**
	 * Writes a package.
	 *
	 * @param array<string, ?string> $entries Path => content, or null for a folder.
	 * @param string                 $name    The package's folder in the scratch folder.
	 * @return string The package's folder.
	 */
	private function package( array $entries = self::PACKAGE, string $name = 'package' ): string {
		$root = $this->scratch . '/' . $name;
		mkdir( $root );
		foreach ( $entries as $path => $content ) {
			if ( null === $content ) {
				mkdir( "$root/$path" );
			} else {
				file_put_contents( "$root/$path", $content );
			}
		}
		return $root;
	}

	/**
	 * A tree as the package's entries: path => content, or null for a folder.
	 *
	 * @param string $root The folder.
	 * @return array<string, ?string>
	 */
	private function tree( string $root ): array {
		$tree = [];
		foreach ( array_keys( self::PACKAGE ) as $path ) {
			$tree[ $path ] = is_dir( "$root/$path" ) ? null : (string) file_get_contents( "$root/$path" );
		}
		$all = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		self::assertCount( count( self::PACKAGE ), iterator_to_array( $all ) );
		return $tree;
	}

	/**
	 * Replaces a text that a file holds once.
	 *
	 * @param string $file    The file.
	 * @param string $search  The text.
	 * @param string $replace Its replacement.
	 */
	private static function edit( string $file, string $search, string $replace ): void {
		$content = (string) file_get_contents( $file );
		self::assertSame( 1, substr_count( $content, $search ), "$file holds $search once." );
		file_put_contents( $file, str_replace( $search, $replace, $content ) );
	}

	/**
	 * The findings of Generic.PHP.ForbiddenFunctions in a folder, as PHP_CodeSniffer reports them
	 * on its PHP files: "<file> <line> <type>".
	 *
	 * @param string $folder The folder.
	 * @return list<string>
	 */
	private function phpcs( string $folder ): array {
		$process = proc_open(
			[ PHP_BINARY, '-d', 'display_errors=stderr', dirname( __DIR__, 3 ) . '/vendor/bin/phpcs', '--standard=Generic', '--sniffs=Generic.PHP.ForbiddenFunctions', '--extensions=php', '--report=json', '--basepath=' . $folder, '-q', $folder ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			$this->scratch
		);
		self::assertIsResource( $process );
		$report = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );
		$found = [];
		foreach ( json_decode( $report, true, 16, JSON_THROW_ON_ERROR )['files'] as $file => $result ) {
			foreach ( $result['messages'] as $message ) {
				self::assertSame( 'ERROR' === $message['type'] ? 'Generic.PHP.ForbiddenFunctions.FoundWithAlternative' : 'Generic.PHP.ForbiddenFunctions.DiscouragedWithAlternative', $message['source'] );
				$found[] = $file . ' ' . $message['line'] . ' ' . $message['type'];
			}
		}
		sort( $found, SORT_NATURAL );
		return $found;
	}

	/**
	 * Runs the script.
	 *
	 * @param list<string> $arguments Its arguments.
	 * @return array{int, string} The exit status and what the script printed.
	 */
	private function run_script( array $arguments ): array {
		$process = proc_open(
			[ PHP_BINARY, dirname( __DIR__, 3 ) . '/bin/copy-without-annotations.php', ...$arguments ],
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'redirect', 1 ],
			],
			$pipes,
			$this->scratch
		);
		self::assertIsResource( $process );
		$printed = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		return [ proc_close( $process ), $printed ];
	}
}
