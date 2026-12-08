<?php
/**
 * Copies the plugin package with every annotation of PHP_CodeSniffer switched off, so that Plugin
 * Check reports on the copy what the annotations hide in the package (docs/04 §5.8).
 *
 * Usage: php bin/copy-without-annotations.php PACKAGE COPY
 *        php bin/copy-without-annotations.php --check PACKAGE COPY
 *
 * PHP_CodeSniffer 3.13.6, the version in Plugin Check 2.2.0, reads annotations from comments
 * only: from each line of a comment, and in a doc comment from a tag at the start of a line and
 * from the text after it (Tokenizer::createPositionMap(), File::process()). A piece that starts
 * with "phpcs:" or "@phpcs:" in any case is one (ignore, disable, enable, ignoreFile, set), and so
 * is a piece that holds "@codingStandards" anywhere (IgnoreLine, IgnoreStart, IgnoreEnd,
 * IgnoreFile, ChangeSetting). Before it reads a file, it leaves out every file whose first two
 * lines hold "phpcs:ignorefile" in any case or "@codingStandardsIgnoreFile", in a comment or not
 * (LocalFile). It reads text in strings, in heredocs and outside the PHP tags as code or HTML.
 *
 * The first form writes COPY, which must not exist yet: the files of PACKAGE, with every
 * "phpcs:" in a comment turned into "phpcs-" and every "@codingStandards" into
 * "-codingStandards". That changes one byte each, so every line keeps its length and every
 * finding its line and column. It lists the annotations that it switched off by form, and fails
 * when there is none. The second form checks a copy without trusting the first: the same files
 * and folders, each file of the same size and with as many lines, the same PHP tokens and the
 * same code, comments that differ only in those bytes, no comment of the copy that still holds a
 * marker, and no file of the copy whose first two lines still hold a marker of an ignored file.
 *
 * Exit code 0 on success; 1 when the package holds no annotation, or when the copy is not the
 * package with its annotations switched off; 2 when the arguments are wrong or a file cannot be
 * read or written.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

const USAGE = "Usage: php bin/copy-without-annotations.php [--check] PACKAGE COPY\n";

/** The forms of annotation that PHP_CodeSniffer 3.13.6 honours, in the order that it tests them. */
const FORMS = [
	'phpcs:set',
	'phpcs:ignoreFile',
	'phpcs:disable',
	'phpcs:enable',
	'phpcs:ignore',
	'@codingStandardsIgnoreFile',
	'@codingStandardsChangeSetting',
	'@codingStandardsIgnoreStart',
	'@codingStandardsIgnoreEnd',
	'@codingStandardsIgnoreLine',
];

/** A marker of an annotation in a comment: "phpcs:" in any case, "@codingStandards" as written. */
const MARKER = '/phpcs:|@(?-i:codingStandards)/i';

/**
 * Stops with a message on standard error.
 *
 * @param string $message The message.
 * @param int    $status  The exit code.
 */
function stop( string $message, int $status ): never {
	fwrite( STDERR, $message . "\n" );
	exit( $status );
}

/**
 * The files and folders under a folder, by path relative to it, sorted.
 *
 * @param string $root The folder.
 * @return array<string, string> 'file' or 'folder' for each path.
 */
function entries( string $root ): array {
	$entries = [];
	$items   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
	foreach ( $items as $path => $item ) {
		$name = substr( (string) $path, strlen( $root ) + 1 );
		if ( $item->isLink() || ( ! $item->isFile() && ! $item->isDir() ) ) {
			stop( "$root holds $name, which is neither a file nor a folder.", 2 );
		}
		$entries[ $name ] = $item->isDir() ? 'folder' : 'file';
	}
	ksort( $entries, SORT_STRING );
	return $entries;
}

/**
 * The content of a file.
 *
 * @param string $path The file.
 */
function read( string $path ): string {
	$content = file_get_contents( $path );
	if ( false === $content ) {
		stop( "Cannot read $path.", 2 );
	}
	return $content;
}

/**
 * The tokens of PHP code, each as its token id (null for a single character) and its text.
 *
 * @param string $code The code.
 * @param string $name The file, for the message when the tokens are not the code.
 * @return list<array{?int, string}>
 */
function tokens( string $code, string $name ): array {
	$tokens = array_map( static fn ( $token ): array => is_array( $token ) ? [ $token[0], $token[1] ] : [ null, $token ], token_get_all( $code ) );
	if ( implode( '', array_column( $tokens, 1 ) ) !== $code ) {
		stop( "The tokens of $name are not its code.", 2 );
	}
	return $tokens;
}

/**
 * Whether a token is a comment, the only place where PHP_CodeSniffer reads annotations.
 *
 * @param ?int $id The token id.
 */
function is_comment( ?int $id ): bool {
	return T_COMMENT === $id || T_DOC_COMMENT === $id;
}

/**
 * The annotations in a comment as PHP_CodeSniffer reads them: the form of each.
 *
 * @param int    $id      T_COMMENT or T_DOC_COMMENT.
 * @param string $comment The comment.
 * @return list<string>
 */
function annotations( int $id, string $comment ): array {
	$found = [];
	foreach ( explode( "\n", $comment ) as $line ) {
		$text   = ltrim( $line, " \t/*#" );
		$pieces = [ $text ];
		// A doc comment line that starts with a tag (not "@phpcs:") is two pieces: the tag and the rest.
		if ( T_DOC_COMMENT === $id && 1 === preg_match( '/^(?!@phpcs:)(@\S+)\s+(.*)$/is', $text, $tag ) ) {
			$pieces = [ $tag[1], $tag[2] ];
		}
		foreach ( $pieces as $piece ) {
			if ( str_contains( $piece, '@codingStandards' ) ) {
				$forms   = array_filter( FORMS, static fn ( string $form ): bool => str_starts_with( $form, '@' ) && str_contains( $piece, $form ) );
				$found[] = [] === $forms ? '@codingStandards' : reset( $forms );
			} elseif ( 1 === preg_match( '/^@?phpcs:(\S*)/i', $piece, $match ) ) {
				$forms   = array_filter( FORMS, static fn ( string $form ): bool => str_starts_with( strtolower( $match[1] ), strtolower( substr( $form, 6 ) ) ) && str_starts_with( $form, 'phpcs:' ) );
				$found[] = [] === $forms ? 'phpcs:' . $match[1] : reset( $forms );
			}
		}
	}
	return $found;
}

/**
 * A comment with every marker switched off: one byte of each changed into "-".
 *
 * @param string $comment The comment.
 */
function switch_off( string $comment ): string {
	return (string) preg_replace( [ '/(?<=phpcs):/i', '/@(?=codingStandards)/' ], '-', $comment );
}

/**
 * Whether two comments differ in nothing but switched-off markers.
 *
 * @param string $original The comment in the package.
 * @param string $copy     The comment in the copy.
 */
function differs_in_markers_only( string $original, string $copy ): bool {
	if ( strlen( $original ) !== strlen( $copy ) ) {
		return false;
	}
	for ( $at = 0, $length = strlen( $original ); $at < $length; $at++ ) {
		if ( $original[ $at ] === $copy[ $at ] ) {
			continue;
		}
		$colon   = ':' === $original[ $at ] && $at >= 5 && 0 === strcasecmp( substr( $original, $at - 5, 5 ), 'phpcs' );
		$at_sign = '@' === $original[ $at ] && 'codingStandards' === substr( $original, $at + 1, 15 );
		if ( '-' !== $copy[ $at ] || ! ( $colon || $at_sign ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Writes the copy and lists the annotations that it switched off.
 *
 * @param string $package The package.
 * @param string $copy    The copy, which must not exist.
 */
function copy_without_annotations( string $package, string $copy ): int {
	if ( file_exists( $copy ) || ! is_dir( dirname( $copy ) ) || ! mkdir( $copy ) ) {
		stop( "Cannot create $copy: it exists, or its folder does not.", 2 );
	}
	$forms    = array_fill_keys( FORMS, 0 );
	$files    = [];
	$mentions = 0;
	foreach ( entries( $package ) as $name => $kind ) {
		if ( 'folder' === $kind ) {
			if ( ! mkdir( "$copy/$name" ) ) {
				stop( "Cannot create $copy/$name.", 2 );
			}
			continue;
		}
		$content = read( "$package/$name" );
		if ( str_ends_with( $name, '.php' ) ) {
			$parts = [];
			foreach ( tokens( $content, $name ) as [ $id, $text ] ) {
				if ( null !== $id && is_comment( $id ) && 1 === preg_match( MARKER, $text ) ) {
					$found     = annotations( $id, $text );
					// Every piece that PHP_CodeSniffer reads as an annotation holds a marker of its own.
					$mentions += preg_match_all( MARKER, $text ) - count( $found );
					foreach ( $found as $form ) {
						$forms[ $form ]   = ( $forms[ $form ] ?? 0 ) + 1;
						$files[ $name ][] = $form;
					}
					$text = switch_off( $text );
				}
				$parts[] = $text;
			}
			$content = implode( '', $parts );
		}
		if ( strlen( $content ) !== file_put_contents( "$copy/$name", $content ) ) {
			stop( "Cannot write $copy/$name.", 2 );
		}
	}
	$count = array_sum( $forms );
	printf( "The annotations of PHP_CodeSniffer in %s, switched off in %s:\n", $package, $copy );
	foreach ( $forms as $form => $number ) {
		printf( "  %4d %s\n", $number, $form );
	}
	printf( "%d annotations in %d files. Other markers in comments, switched off as well: %d.\n", $count, count( $files ), $mentions );
	if ( 0 === $count ) {
		echo "::error::The package holds no annotation to switch off, so the scan without annotations shows nothing.\n";
		return 1;
	}
	return 0;
}

/**
 * Checks that a copy is the package with its annotations switched off, and nothing else changed.
 *
 * @param string $package The package.
 * @param string $copy    The copy.
 */
function check_copy( string $package, string $copy ): int {
	if ( ! is_dir( $package ) || ! is_dir( $copy ) ) {
		stop( "$package and $copy must be folders.", 2 );
	}
	$problems = [];
	$changed  = [];
	$entries  = entries( $package );
	$copies   = entries( $copy );
	foreach ( array_diff_assoc( $entries, $copies ) as $name => $kind ) {
		$problems[] = "The copy has no $kind $name.";
	}
	foreach ( array_diff_assoc( $copies, $entries ) as $name => $kind ) {
		$problems[] = "The copy has a $kind $name, which the package does not have.";
	}
	foreach ( array_intersect_assoc( $entries, $copies ) as $name => $kind ) {
		if ( 'folder' === $kind ) {
			continue;
		}
		$original = read( "$package/$name" );
		$content  = read( "$copy/$name" );
		if ( strlen( $original ) !== strlen( $content ) || substr_count( $original, "\n" ) !== substr_count( $content, "\n" ) ) {
			$problems[] = "$name has another size or another number of lines in the copy.";
			continue;
		}
		if ( ! str_ends_with( $name, '.php' ) ) {
			if ( $original !== $content ) {
				$problems[] = "$name differs in the copy.";
			}
			continue;
		}
		$first_lines = implode( "\n", array_slice( explode( "\n", $content, 3 ), 0, 2 ) );
		if ( str_contains( $first_lines, '@codingStandardsIgnoreFile' ) || false !== stripos( $first_lines, 'phpcs:ignorefile' ) ) {
			$problems[] = "$name: the first two lines of the copy still hold the marker of an ignored file, which PHP_CodeSniffer reads even outside a comment.";
		}
		$tokens      = tokens( $original, $name );
		$copy_tokens = tokens( $content, $name );
		if ( count( $tokens ) !== count( $copy_tokens ) ) {
			$problems[] = "$name has other tokens in the copy.";
			continue;
		}
		$line = 1;
		foreach ( $tokens as $index => [ $id, $text ] ) {
			[ $copy_id, $copy_text ] = $copy_tokens[ $index ];
			if ( $id !== $copy_id ) {
				$problems[] = "$name line $line: the copy has another token.";
			} elseif ( null !== $id && is_comment( $id ) ) {
				if ( ! differs_in_markers_only( $text, $copy_text ) ) {
					$problems[] = "$name line $line: a comment differs in more than the markers of annotations.";
				} elseif ( 1 === preg_match( MARKER, $copy_text ) ) {
					$problems[] = "$name line $line: a comment of the copy still holds the marker of an annotation.";
				} elseif ( $text !== $copy_text ) {
					$changed[ $name ] = ( $changed[ $name ] ?? 0 ) + 1;
				}
			} elseif ( $text !== $copy_text ) {
				$problems[] = "$name line $line: the copy differs outside a comment.";
			}
			$line += substr_count( $text, "\n" );
		}
	}
	if ( [] === $problems && [] === $changed ) {
		$problems[] = 'The copy is the package: it switches no annotation off.';
	}
	foreach ( $problems as $problem ) {
		echo '::error::', $problem, "\n";
	}
	if ( [] !== $problems ) {
		return 1;
	}
	printf( "The copy differs from the package in %d comments in %d files and in nothing else: the same files and folders, each of the same size and with as many lines, and the same code.\n", array_sum( $changed ), count( $changed ) );
	return 0;
}

$arguments = array_slice( $argv, 1 );
$check     = '--check' === ( $arguments[0] ?? '' );
if ( $check ) {
	array_shift( $arguments );
}
if ( 2 !== count( $arguments ) || str_starts_with( $arguments[0], '-' ) ) {
	stop( rtrim( USAGE ), 2 );
}
[ $package, $copy ] = array_map( static fn ( string $path ): string => rtrim( $path, '/' ), $arguments );
if ( ! is_dir( $package ) ) {
	stop( "$package is not a folder.", 2 );
}
exit( $check ? check_copy( $package, $copy ) : copy_without_annotations( $package, $copy ) );
