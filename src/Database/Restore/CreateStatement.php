<?php
/**
 * Constrained table definitions for transactional shadow imports.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Restore;

use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Exception\FormatException;

defined( 'ABSPATH' ) || exit;

/**
 * Permits table-local definitions, indexes and expressions using explicitly named builtins.
 * No server-selected engine, external table, file location, SELECT or executable comment
 * is passed through; the clause of one of the exact executable comments that SHOW CREATE
 * writes is read as SQL (SqlLexer). Shadows use InnoDB so row batches and their progress can
 * commit together.
 */
final readonly class CreateStatement {

	public const int MAX_BYTES = 262144;

	private const array TYPES     = [ 'TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'INTEGER', 'BIGINT', 'DECIMAL', 'DEC', 'NUMERIC', 'FIXED', 'FLOAT', 'DOUBLE', 'REAL', 'BOOL', 'BOOLEAN', 'BIT', 'DATE', 'DATETIME', 'TIMESTAMP', 'TIME', 'YEAR', 'CHAR', 'VARCHAR', 'TINYTEXT', 'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'BINARY', 'VARBINARY', 'TINYBLOB', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB', 'ENUM', 'SET', 'JSON', 'GEOMETRY', 'POINT', 'LINESTRING', 'POLYGON', 'MULTIPOINT', 'MULTILINESTRING', 'MULTIPOLYGON', 'GEOMETRYCOLLECTION', 'GEOMCOLLECTION', 'UUID', 'INET4', 'INET6' ];
	private const array WORDS     = [ 'UNSIGNED', 'SIGNED', 'ZEROFILL', 'NOT', 'NULL', 'DEFAULT', 'AUTO_INCREMENT', 'PRIMARY', 'KEY', 'UNIQUE', 'INDEX', 'USING', 'BTREE', 'HASH', 'FULLTEXT', 'SPATIAL', 'VISIBLE', 'INVISIBLE', 'COMMENT', 'COLLATE', 'CHARACTER', 'GENERATED', 'ALWAYS', 'AS', 'VIRTUAL', 'STORED', 'PERSISTENT', 'ON', 'UPDATE', 'CHECK', 'ENFORCED', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END', 'AND', 'OR', 'XOR', 'IS', 'TRUE', 'FALSE', 'BETWEEN', 'IN', 'LIKE', 'ESCAPE', 'REGEXP', 'DIV', 'MOD', 'ASC', 'DESC', 'PRECISION', 'IGNORED', 'SRID', 'COMPRESSED' ];
	private const array FUNCTIONS = [ 'ABS', 'CEIL', 'CEILING', 'FLOOR', 'ROUND', 'TRUNCATE', 'SIGN', 'MOD', 'IF', 'IFNULL', 'NULLIF', 'COALESCE', 'GREATEST', 'LEAST', 'CONCAT', 'CONCAT_WS', 'LOWER', 'LCASE', 'UPPER', 'UCASE', 'LENGTH', 'CHAR_LENGTH', 'CHARACTER_LENGTH', 'OCTET_LENGTH', 'TRIM', 'LTRIM', 'RTRIM', 'SUBSTRING', 'SUBSTR', 'LEFT', 'RIGHT', 'REPLACE', 'REVERSE', 'LOCATE', 'INSTR', 'HEX', 'UNHEX', 'ASCII', 'ORD', 'CAST', 'CONVERT', 'JSON_VALID', 'JSON_EXTRACT', 'JSON_UNQUOTE', 'JSON_TYPE', 'JSON_LENGTH', 'JSON_CONTAINS', 'CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME', 'LOCALTIME', 'LOCALTIMESTAMP' ];
	private const array ENGINES   = [ 'INNODB', 'MYISAM', 'ARIA', 'MEMORY' ];

	/**
	 * What the expression of a column's default may hold besides FUNCTIONS and WORDS: functions
	 * of the clock, of chance and of their arguments, and the words of an interval. Such a default
	 * reads nothing of the session that inserts a row but its time zone, writes nothing and waits
	 * for nothing; the restore's own INSERTs name every column, and the exchange inserts the rows
	 * that it carries over with their columns named, so that it can run in the restore's session
	 * only for a column that those rows leave out. What reads the session's account, database,
	 * connection or variables, or takes a sequence's next value, is refused (refuse_default()).
	 */
	private const array DEFAULTS = [ 'NOW', 'CURDATE', 'CURTIME', 'SYSDATE', 'UTC_DATE', 'UTC_TIME', 'UTC_TIMESTAMP', 'UNIX_TIMESTAMP', 'RAND', 'UUID', 'UUID_SHORT', 'UUID_TO_BIN', 'BIN_TO_UUID', 'JSON_ARRAY', 'JSON_OBJECT', 'JSON_QUOTE', 'INTERVAL', 'MICROSECOND', 'SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'SECOND_MICROSECOND', 'MINUTE_MICROSECOND', 'MINUTE_SECOND', 'HOUR_MICROSECOND', 'HOUR_SECOND', 'HOUR_MINUTE', 'DAY_MICROSECOND', 'DAY_SECOND', 'DAY_MINUTE', 'DAY_HOUR', 'YEAR_MONTH' ];

	/**
	 * The readings of a table's definition whose digests a saved exchange plan can hold, by the
	 * plan's version (ExchangePlan::VERSION): the table options that each leaves out of the digest
	 * beside the counter of AUTO_INCREMENT, which is data. Until 2026-12-07 the parser read
	 * MyISAM's CHECKSUM and DELAY_KEY_WRITE and kept neither, in the shadow's CREATE or in the
	 * digest: version 1. Since then it keeps both (options()): version 2, the current reading,
	 * whose digest is structure. One parse gives every reading.
	 */
	public const array READINGS = [
		1 => [ 'CHECKSUM', 'DELAY_KEY_WRITE' ],
		2 => [],
	];

	/**
	 * Keeps a safe CREATE and the original local-engine/comment options for later finalization.
	 *
	 * @param string            $sql CREATE for the shadow table, with its ownership marker.
	 * @param string            $engine Original local storage engine.
	 * @param string            $comment Original table comment as a validated SQL literal.
	 * @param list<string>      $columns Non-generated columns, in declaration order.
	 * @param string            $structure Stable schema digest in the current reading, excluding the current auto-increment counter and table comment.
	 * @param array<int,string> $readings The same digest in every reading of READINGS, by version.
	 */
	private function __construct( public string $sql, public string $engine, public string $comment, public array $columns, public string $structure, public array $readings ) {
	}

	/**
	 * Parses a SHOW CREATE line and redirects its one table to a generated private name.
	 *
	 * @param string $sql Original table definition.
	 * @param string $source Expected source table.
	 * @param string $shadow Importer's generated destination.
	 * @param string $owner Ownership marker supplied by the importer.
	 * @return self Checked table-local definition.
	 * @throws FormatException If the statement uses syntax outside the supported safe subset.
	 */
	public static function parse( string $sql, string $source, string $shadow, string $owner ): self {
		if ( strlen( $sql ) > self::MAX_BYTES || 1 !== preg_match( '/\A[A-Za-z0-9_]{1,48}\z/', $shadow ) ) {
			throw new FormatException( 'The database table definition is too large or its shadow name is invalid.' );
		}
		$lexer = new SqlLexer( $sql, true );
		$lexer->expect( 'CREATE' );
		$lexer->expect( 'TABLE' );
		if ( $lexer->identifier()->value !== $source ) {
			throw new FormatException( 'The database CREATE names an unexpected table.' );
		}
		$lexer->expect( '(' );
		$definitions = [];
		$columns     = [];
		$seen        = [];
		do {
			[ $tokens, $more, $expression ] = self::definition_tokens( $lexer, $source );
			if ( count( $definitions ) >= 4096 ) {
				throw new FormatException( 'The database table has too many definitions.' );
			}
			[ $clause, $column, $generated ] = self::definition( $tokens, $expression, $source, $shadow, count( $definitions ) );
			if ( null !== $column ) {
				$key = strtolower( $column );
				if ( isset( $seen[ $key ] ) ) {
					throw new FormatException( 'The database table repeats a column name.' );
				}
				$seen[ $key ] = true;
				if ( ! $generated ) {
					$columns[] = $column;
				}
			}
			$definitions[] = $clause;
		} while ( $more );
		if ( [] === $seen ) {
			throw new FormatException( 'The database table has no columns.' );
		}
		[ $options, $engine, $comment ] = self::options( $lexer );
		$lexer->end();
		$structure = $options;
		unset( $structure['AUTO_INCREMENT'] );
		ksort( $structure, SORT_STRING );
		$readings = [];
		foreach ( self::READINGS as $version => $omitted ) {
			// The spread takes the options' values in their sorted order; their names are keys.
			$readings[ $version ] = hash( 'sha256', implode( "\0", [ $engine, ...$definitions, ...array_diff_key( $structure, array_flip( $omitted ) ) ] ) );
		}
		return new self(
			'CREATE TABLE ' . SqlFormatter::identifier( $shadow ) . ' (' . implode( ', ', $definitions ) . ') ENGINE=InnoDB ' . implode( ' ', $options ) . ' COMMENT=' . SqlFormatter::value( $owner, SqlFormatter::TEXT ) . ';',
			$engine,
			$comment,
			$columns,
			$readings[2],
			$readings
		);
	}

	/**
	 * Reads one definition, preserving nested expressions without allowing a second statement.
	 * In a column's definition it marks the expression of the column's DEFAULT: the token after
	 * the word, and the parentheses that this token opens or that follow it as a call's.
	 *
	 * @param SqlLexer $lexer  Statement.
	 * @param string   $source The table, which a refused default names.
	 * @return array{list<SqlToken>, bool, array<int, true>} Tokens, whether a comma introduces another definition, and the positions of the default's expression.
	 * @throws FormatException If a definition is empty, unfinished or too deeply nested, or the lexer refuses its default.
	 */
	private static function definition_tokens( SqlLexer $lexer, string $source ): array {
		$tokens      = [];
		$parentheses = '';
		$expression  = [];
		$open        = null;
		for ( $token = self::next( $lexer, $source, $tokens, $open, $parentheses ); null !== $token; $token = self::next( $lexer, $source, $tokens, $open, $parentheses ) ) {
			if ( '' === $parentheses && ( $token->is( ',' ) || $token->is( ')' ) ) ) {
				if ( [] === $tokens ) {
					throw new FormatException( 'The database CREATE contains an empty definition.' );
				}
				return [ $tokens, $token->is( ',' ), $expression ];
			}
			$position = count( $tokens );
			if ( '' === $parentheses ) {
				$open = match ( true ) {
					$token->is( 'DEFAULT' ) && null !== self::column( $tokens ) => $position,
					null !== $open && ( $position === $open + 1 || ( $position === $open + 2 && $token->is( '(' ) ) ) => $open,
					default => null,
				};
			}
			if ( null !== $open && $position > $open ) {
				$expression[ $position ] = true;
			}
			if ( $token->is( '(' ) ) {
				$parentheses .= '(';
			} elseif ( $token->is( ')' ) ) {
				$parentheses = substr( $parentheses, 0, -1 );
			}
			if ( $token->is( ';' ) || strlen( $parentheses ) > 64 || count( $tokens ) >= 16384 ) {
				throw new FormatException( 'The database table definition exceeds its grammar limits.' );
			}
			$tokens[] = $token;
		}
		throw new FormatException( 'The database table definition is unfinished.' );
	}

	/**
	 * The next token of a definition. One that the lexer refuses right after a column's DEFAULT,
	 * or inside the parentheses of its expression, is refused as that column's default.
	 *
	 * @param SqlLexer       $lexer       Statement.
	 * @param string         $source      Table.
	 * @param list<SqlToken> $tokens      The definition as far as it was read.
	 * @param int|null       $open        Position of the column's DEFAULT while its expression goes on.
	 * @param string         $parentheses The parentheses that are open.
	 * @return SqlToken|null Token, or null at the end.
	 * @throws FormatException If the lexer refuses the token.
	 */
	private static function next( SqlLexer $lexer, string $source, array $tokens, ?int $open, string $parentheses ): ?SqlToken {
		try {
			return $lexer->next();
		} catch ( FormatException $refused ) {
			if ( null !== $open && ( '' !== $parentheses || count( $tokens ) === $open + 1 ) ) {
				self::refuse_default( $source, (string) self::column( $tokens ), $refused );
			}
			throw $refused;
		}
	}

	/**
	 * The column that a definition defines: a quoted name, then a type.
	 *
	 * @param list<SqlToken> $tokens Definition.
	 * @return string|null Column, or null for a key or a constraint.
	 */
	private static function column( array $tokens ): ?string {
		return isset( $tokens[1] ) && SqlToken::IDENTIFIER === $tokens[0]->kind && SqlToken::WORD === $tokens[1]->kind && in_array( $tokens[1]->value, self::TYPES, true ) ? $tokens[0]->value : null;
	}

	/**
	 * Refuses a definition, as the default of a column where the refused token is in its expression.
	 *
	 * @param string      $message Refusal.
	 * @param string      $source  Table.
	 * @param string|null $column  The column whose default holds the token, or null.
	 * @throws FormatException Always.
	 */
	private static function refuse( string $message, string $source, ?string $column ): never {
		if ( null !== $column ) {
			self::refuse_default( $source, $column, new FormatException( $message ) );
		}
		FormatException::raise( $message );
	}

	/**
	 * Refuses the default of a column with a code of its own, naming the table and the column.
	 *
	 * @param string          $source  Table.
	 * @param string          $column  Column.
	 * @param FormatException $refused What the lexer or the parser refused in the expression.
	 * @throws FormatException Always.
	 */
	private static function refuse_default( string $source, string $column, FormatException $refused ): never {
		FormatException::raise(
			sprintf( 'The default of column %s of a table of the dump is an expression that the plugin\'s restore does not read.', Manifest::quoted( $column ) ),
			[
				'code'  => 'database_restore_default',
				'table' => $source,
			],
			$refused
		);
	}

	/**
	 * Allows table-local column, index and check definitions only. What it refuses in the
	 * expression of a column's default, it refuses as that default (refuse_default()).
	 *
	 * @param list<SqlToken>   $tokens     Definition tokens.
	 * @param array<int, true> $expression Positions of the expression of a column's default (definition_tokens()).
	 * @param string           $source     Table.
	 * @param string           $shadow     Generated table name.
	 * @param int              $number     Definition ordinal, for unique check names.
	 * @return array{string, string|null, bool} Rendered definition, column name and generated flag.
	 * @throws FormatException If a definition could refer to external objects or execute unknown functions.
	 */
	private static function definition( array $tokens, array $expression, string $source, string $shadow, int $number ): array {
		$first     = $tokens[0];
		$column    = null;
		$generated = false;
		$index     = false;
		if ( SqlToken::IDENTIFIER === $first->kind && isset( $tokens[1] ) && SqlToken::WORD === $tokens[1]->kind && in_array( $tokens[1]->value, self::TYPES, true ) ) {
			$column = $first->value;
		} elseif ( SqlToken::WORD === $first->kind && in_array( $first->value, [ 'PRIMARY', 'UNIQUE', 'KEY', 'INDEX', 'FULLTEXT', 'SPATIAL' ], true ) ) {
			$index = true;
		} elseif ( $first->is( 'CONSTRAINT' ) && isset( $tokens[1], $tokens[2] ) && SqlToken::IDENTIFIER === $tokens[1]->kind && $tokens[2]->is( 'CHECK' ) ) {
			// Constraint symbols must not collide with a live table's symbols.
			$name      = $shadow . '_c' . $number;
			$tokens[1] = new SqlToken( SqlToken::IDENTIFIER, SqlFormatter::identifier( $name ), $name, 0, 0 );
		} elseif ( ! $first->is( 'CHECK' ) ) {
			throw new FormatException( 'The database table uses an unsupported definition; foreign keys require a separate mapped restore step.' );
		}
		$depth = 0;
		foreach ( $tokens as $position => $token ) {
			$previous = $tokens[ $position - 1 ] ?? null;
			$next     = $tokens[ $position + 1 ] ?? null;
			// In the expression of a column's default: what it refuses names the column; what a default may hold is read.
			$named = isset( $expression[ $position ] ) ? $column : null;
			$extra = null === $named ? [] : self::DEFAULTS;
			if ( SqlToken::WORD === $token->kind ) {
				$charset    = ( $previous?->is( 'COLLATE' ) ?? false ) || ( $previous?->is( 'USING' ) ?? false ) || ( ( $previous?->is( 'SET' ) ?? false ) && ( ( $tokens[ $position - 2 ] ?? null )?->is( 'CHARACTER' ) ?? false ) );
				$introducer = SqlToken::STRING === $next?->kind && ( in_array( $token->value, [ 'B', 'X' ], true ) || 1 === preg_match( '/\A_[A-Z0-9_]+\z/', $token->value ) );
				if ( ! $charset && ! $introducer && ! in_array( $token->value, [ ...self::TYPES, ...self::WORDS, ...self::FUNCTIONS, ...$extra, 'CONSTRAINT' ], true ) ) {
					self::refuse( 'The database table uses an unsupported keyword or function.', $source, $named );
				}
				// The column's DEFAULT before the parenthesis of its expression, which MySQL always writes, is no call.
				if ( ( $next?->is( '(' ) ?? false ) && ! in_array( $token->value, [ ...self::TYPES, ...self::FUNCTIONS, ...$extra, 'AS', 'CHECK', 'KEY', 'INDEX', 'IN', 'AND', 'OR', 'XOR', 'NOT', 'WHEN', 'THEN', 'ELSE' ], true ) && ! ( $token->is( 'DEFAULT' ) && null === $named && isset( $expression[ $position + 1 ] ) ) ) {
					self::refuse( 'The database table calls an unsupported function.', $source, $named );
				}
				$generated = $generated || ( null !== $column && 0 === $depth && $token->is( 'AS' ) );
			}
			if ( SqlToken::IDENTIFIER === $token->kind && ( $next?->is( '(' ) ?? false ) ) {
				$prefix = 1 === $depth && isset( $tokens[ $position + 2 ], $tokens[ $position + 3 ] ) && SqlToken::NUMBER === $tokens[ $position + 2 ]->kind && ctype_digit( $tokens[ $position + 2 ]->text ) && $tokens[ $position + 3 ]->is( ')' );
				if ( ! $index || ( 0 !== $depth && ! $prefix ) ) {
					self::refuse( 'Quoted function calls are not supported in database table definitions.', $source, $named );
				}
			}
			if ( $token->is( '(' ) ) {
				++$depth;
			} elseif ( $token->is( ')' ) ) {
				--$depth;
			}
		}
		return [ self::render( $tokens ), $column, $generated ];
	}

	/**
	 * Allows options that describe local storage, never file paths, table unions or plugins. It
	 * keeps those that InnoDB stores without using them, such as MyISAM's CHECKSUM and MIN_ROWS or
	 * Aria's PAGE_CHECKSUM, so that an InnoDB table comes back with its own definition; the shadow
	 * of another engine's table, which the exchange never applies (RehearsalReport, snapshot_engine),
	 * keeps them as well. It leaves out only what would change an InnoDB shadow's storage.
	 *
	 * @param SqlLexer $lexer Remainder after the closing definition parenthesis.
	 * @return array{array<string,string>, string, string} Safe options, original engine and original comment literal.
	 * @throws FormatException If an option is duplicated, missing or unsupported.
	 */
	private static function options( SqlLexer $lexer ): array {
		$options = [];
		$seen    = [];
		$engine  = null;
		$comment = "''";
		while ( ! ( $lexer->peek()?->is( ';' ) ?? false ) ) {
			$token = $lexer->next();
			if ( $token?->is( 'DEFAULT' ) ?? false ) {
				$token = $lexer->next();
			}
			if ( $token?->is( 'CHARACTER' ) ?? false ) {
				$lexer->expect( 'SET' );
				$name = 'CHARSET';
			} else {
				$name = SqlToken::WORD === $token?->kind ? $token->value : '';
			}
			if ( isset( $seen[ $name ] ) || ! in_array( $name, [ 'ENGINE', 'AUTO_INCREMENT', 'CHARSET', 'COLLATE', 'COMMENT', 'ROW_FORMAT', 'KEY_BLOCK_SIZE', 'STATS_PERSISTENT', 'STATS_AUTO_RECALC', 'STATS_SAMPLE_PAGES', 'CHECKSUM', 'DELAY_KEY_WRITE', 'MIN_ROWS', 'MAX_ROWS', 'AVG_ROW_LENGTH', 'PACK_KEYS', 'PAGE_CHECKSUM', 'TRANSACTIONAL', 'AUTOEXTEND_SIZE', 'COMPRESSION' ], true ) ) {
				throw new FormatException( 'The database table uses a repeated or unsupported table option.' );
			}
			$seen[ $name ] = true;
			if ( $lexer->peek()?->is( '=' ) ?? false ) {
				$lexer->next();
			}
			$value = $lexer->next();
			if ( null === $value ) {
				throw new FormatException( 'The database table option has no value.' );
			}
			if ( 'ENGINE' === $name ) {
				if ( SqlToken::WORD !== $value->kind || ! in_array( $value->value, self::ENGINES, true ) ) {
					throw new FormatException( 'The database table uses an unsupported storage engine.' );
				}
				$engine = $value->value;
			} elseif ( 'COMMENT' === $name ) {
				if ( SqlToken::STRING !== $value->kind ) {
					throw new FormatException( 'The database table comment is not a literal.' );
				}
				$comment = $value->text;
			} elseif ( 'COMPRESSION' === $name ) {
				// MySQL's page compression of an InnoDB table, written as it was given.
				if ( SqlToken::STRING !== $value->kind || 1 !== preg_match( "/\\A'(?:zlib|lz4|none)'\\z/i", $value->text ) ) {
					throw new FormatException( 'The database table option has an unsupported value.' );
				}
				$options[ $name ] = $name . '=' . $value->text;
			} else {
				$word = in_array( $name, [ 'CHARSET', 'COLLATE', 'ROW_FORMAT' ], true );
				if ( $word ? SqlToken::WORD !== $value->kind : ( ! ( SqlToken::NUMBER === $value->kind && ctype_digit( $value->text ) ) && ! $value->is( 'DEFAULT' ) ) ) {
					throw new FormatException( 'The database table option has an unsupported value.' );
				}
				// These physical layouts cannot describe an InnoDB shadow. The original
				// engine is retained separately for the later, confirmed finalization.
				if ( 'ROW_FORMAT' === $name && in_array( $value->value, [ 'FIXED', 'PAGE' ], true ) ) {
					continue;
				}
				$options[ $name ] = $name . '=' . $value->text;
			}
		}
		if ( null === $engine ) {
			throw new FormatException( 'The database table does not name its original storage engine.' );
		}
		if ( 'INNODB' !== $engine ) {
			unset( $options['KEY_BLOCK_SIZE'] );
		}
		return [ $options, $engine, $comment ];
	}

	/**
	 * Emits checked tokens and puts builtin names directly next to their opening parenthesis.
	 *
	 * @param list<SqlToken> $tokens Definition.
	 * @return string Normalized SQL, with literal contents untouched.
	 */
	private static function render( array $tokens ): string {
		$sql      = '';
		$previous = null;
		foreach ( $tokens as $token ) {
			$joined   = null !== $previous && SqlToken::WORD === $previous->kind && ( $token->is( '(' ) || SqlToken::STRING === $token->kind );
			$sql     .= ( '' === $sql || $joined ? '' : ' ' ) . $token->text;
			$previous = $token;
		}
		return $sql;
	}
}
