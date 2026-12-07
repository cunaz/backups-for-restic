<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Database;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Database\Restore\CreateStatement;
use BackupsForRestic\Exception\FormatException;

final class CreateStatementTest extends TestCase {

	public function test_common_wordpress_columns_indexes_and_generated_values_use_an_owned_shadow(): void {
		$sql  = "CREATE TABLE `wp_posts` (`id` bigint unsigned NOT NULL AUTO_INCREMENT, `title` varchar(255) NOT NULL, `body` longtext, `price` decimal(10,2) DEFAULT NULL, `flag` bit(1) NOT NULL DEFAULT b'0', `doubled` decimal(12,2) GENERATED ALWAYS AS (`price` * 2) VIRTUAL, `created` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6), PRIMARY KEY (`id`), KEY `title` (`title`(191)), CONSTRAINT `price_positive` CHECK (`price` >= 0)) ENGINE=MyISAM AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='a ; harmless comment';";
		$read = CreateStatement::parse( $sql, 'wp_posts', 'bfr_restore_test_t0', 'owner:123' );
		self::assertSame( 'MYISAM', $read->engine );
		self::assertSame( "'a ; harmless comment'", $read->comment );
		self::assertSame( [ 'id', 'title', 'body', 'price', 'flag', 'created' ], $read->columns );
		self::assertStringStartsWith( 'CREATE TABLE `bfr_restore_test_t0` (', $read->sql );
		self::assertStringContainsString( 'ENGINE=InnoDB', $read->sql );
		self::assertStringContainsString( "COMMENT='owner:123'", $read->sql );
		self::assertStringContainsString( 'AUTO_INCREMENT=42', $read->sql );
		self::assertStringContainsString( "b'0'", $read->sql );
		self::assertStringContainsString( 'CURRENT_TIMESTAMP( 6 )', $read->sql );
		self::assertStringContainsString( 'CONSTRAINT `bfr_restore_test_t0_c9` CHECK(', $read->sql );
		self::assertStringNotContainsString( '`wp_posts`', $read->sql );
	}

	public function test_delimiters_inside_schema_literals_remain_data(): void {
		$value = SqlFormatter::value( "'; DROP TABLE `wp_users`; -- \\ and\nnewline", SqlFormatter::TEXT );
		$sql   = 'CREATE TABLE `wp_posts` (`text` varchar(255) COMMENT ' . $value . ', `enum` enum(\'a,b\',\'x)y\',\'z;\') DEFAULT \'a,b\') ENGINE=InnoDB COMMENT=' . $value . ';';
		$read  = CreateStatement::parse( $sql, 'wp_posts', 'shadow', 'owner' );
		self::assertSame( $value, $read->comment );
		self::assertStringContainsString( $value, $read->sql );
		self::assertSame( [ 'text', 'enum' ], $read->columns );
	}

	public function test_engine_specific_row_formats_are_not_copied_to_transactional_shadows(): void {
		$fixed = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=MyISAM ROW_FORMAT=FIXED DEFAULT CHARSET=utf8mb4;', 'wp_posts', 'shadow', 'owner' );
		self::assertStringNotContainsString( 'ROW_FORMAT', $fixed->sql );
		self::assertStringContainsString( 'CHARSET=utf8mb4', $fixed->sql );
		self::assertSame( 'MYISAM', $fixed->engine );
		$dynamic = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB ROW_FORMAT=DYNAMIC;', 'wp_posts', 'shadow', 'owner' );
		self::assertStringContainsString( 'ROW_FORMAT=DYNAMIC', $dynamic->sql );
	}

	public function test_a_table_of_generated_columns_has_no_inserted_values(): void {
		$read = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`g` int GENERATED ALWAYS AS (42) STORED) ENGINE=InnoDB;', 'wp_posts', 'shadow', 'owner' );
		self::assertSame( [], $read->columns );
		self::assertStringContainsString( 'AS( 42 ) STORED', $read->sql );
	}

	public function test_nested_expressions_beyond_the_limit_are_refused(): void {
		$this->expectException( FormatException::class );
		CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int, CHECK (' . str_repeat( '(', 64 ) . '`id`' . str_repeat( ')', 64 ) . ' > 0)) ENGINE=InnoDB;', 'wp_posts', 'shadow', 'owner' );
	}

	public function test_mysql_invisible_marker_is_rendered_as_a_keyword_without_executing_a_comment(): void {
		$read = CreateStatement::parse( "CREATE TABLE `wp_posts` (`id` int, `hidden` int /*!80023 INVISIBLE */ COMMENT '/*!80023 INVISIBLE */') ENGINE=InnoDB;", 'wp_posts', 'shadow', 'owner' );
		self::assertStringContainsString( "`hidden` int INVISIBLE COMMENT'/*!80023 INVISIBLE */'", $read->sql );
		self::assertSame( [ 'id', 'hidden' ], $read->columns );
	}

	/**
	 * The clause of each executable comment that MySQL 8.0 and 8.4 and MariaDB 10.6 to 11.4 write
	 * in SHOW CREATE TABLE (tests/Fixtures/Database/show-create) is read as SQL and written without
	 * the comment, which a server of the dump's kind runs anyway. Before, the lexer knew only the
	 * invisible column's, and refused the table.
	 */
	public function test_the_clause_of_each_executable_comment_of_the_servers_is_read_as_sql(): void {
		$read = CreateStatement::parse( "CREATE TABLE `wp_posts` (`id` int NOT NULL, `a` int DEFAULT NULL /*!80023 INVISIBLE */, `g` point NOT NULL /*!80003 SRID 4326 */, `t` text /*M!100301 COMPRESSED*/ DEFAULT NULL, PRIMARY KEY (`id`), KEY `k` (`a`) /*!80000 INVISIBLE */, SPATIAL KEY `s` (`g`), CONSTRAINT `c` CHECK ((`a` > 0)) /*!80016 NOT ENFORCED */) /*!80023 AUTOEXTEND_SIZE=4194304 */ ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='/*!80000 INVISIBLE */';", 'wp_posts', 'shadow', 'owner' );
		self::assertSame( "CREATE TABLE `shadow` (`id` int NOT NULL, `a` int DEFAULT NULL INVISIBLE, `g` point NOT NULL SRID 4326, `t` text COMPRESSED DEFAULT NULL, PRIMARY KEY( `id` ), KEY `k` ( `a` ) INVISIBLE, SPATIAL KEY `s` ( `g` ), CONSTRAINT `shadow_c7` CHECK( ( `a` > 0 ) ) NOT ENFORCED) ENGINE=InnoDB AUTOEXTEND_SIZE=4194304 CHARSET=utf8mb4 COMMENT='owner';", $read->sql );
		self::assertSame( "'/*!80000 INVISIBLE */'", $read->comment );
		self::assertSame( [ 'id', 'a', 'g', 't' ], $read->columns );
	}

	/**
	 * MySQL 8 writes a GEOMETRYCOLLECTION column as geomcollection; MariaDB has UUID, INET4 and
	 * INET6 columns and keys that the optimizer ignores. The restore refused each.
	 */
	public function test_mysqls_geometry_collection_and_mariadbs_own_types_and_ignored_keys_are_read(): void {
		$read = CreateStatement::parse( "CREATE TABLE `wp_posts` (`id` uuid NOT NULL, `a` inet4 DEFAULT '192.0.2.1', `b` inet6 DEFAULT '::1', `g` geomcollection DEFAULT NULL, PRIMARY KEY (`id`), KEY `k` (`a`) IGNORED) ENGINE=InnoDB;", 'wp_posts', 'shadow', 'owner' );
		self::assertSame( "CREATE TABLE `shadow` (`id` uuid NOT NULL, `a` inet4 DEFAULT'192.0.2.1', `b` inet6 DEFAULT'::1', `g` geomcollection DEFAULT NULL, PRIMARY KEY( `id` ), KEY `k` ( `a` ) IGNORED) ENGINE=InnoDB  COMMENT='owner';", $read->sql );
		self::assertSame( [ 'id', 'a', 'b', 'g' ], $read->columns );
	}

	/**
	 * InnoDB stores the options of MyISAM and Aria without using them, and SHOW CREATE gives them
	 * back: they are kept, so that an InnoDB table comes back with its own definition. Before,
	 * MIN_ROWS, MAX_ROWS, AVG_ROW_LENGTH, PACK_KEYS, PAGE_CHECKSUM and TRANSACTIONAL refused the
	 * table, and CHECKSUM and DELAY_KEY_WRITE were left out of it. MySQL's page compression is
	 * kept as it was written.
	 */
	public function test_the_options_that_innodb_stores_are_kept(): void {
		$read = CreateStatement::parse( "CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 MIN_ROWS=1 MAX_ROWS=5000 AVG_ROW_LENGTH=200 PACK_KEYS=0 STATS_PERSISTENT=0 CHECKSUM=1 PAGE_CHECKSUM=1 DELAY_KEY_WRITE=1 TRANSACTIONAL=0 COMPRESSION='Zlib';", 'wp_posts', 'shadow', 'owner' );
		self::assertSame( "CREATE TABLE `shadow` (`id` int) ENGINE=InnoDB CHARSET=utf8mb4 MIN_ROWS=1 MAX_ROWS=5000 AVG_ROW_LENGTH=200 PACK_KEYS=0 STATS_PERSISTENT=0 CHECKSUM=1 PAGE_CHECKSUM=1 DELAY_KEY_WRITE=1 TRANSACTIONAL=0 COMPRESSION='Zlib' COMMENT='owner';", $read->sql );
		foreach ( [ "'lz4'", "'none'", "'NONE'" ] as $compression ) {
			self::assertStringContainsString( ' COMPRESSION=' . $compression . ' ', CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB COMPRESSION=' . $compression . ';', 'wp_posts', 'shadow', 'owner' )->sql );
		}
		self::assertNotSame( CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB;', 'wp_posts', 'shadow', 'owner' )->structure, CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB CHECKSUM=1;', 'wp_posts', 'shadow', 'owner' )->structure );
	}

	/** @return iterable<string, array{string}> Options of a table that SHOW CREATE writes, with each of the two that the parser kept from 2026-12-07 on. */
	public static function options_kept_since(): iterable {
		yield 'neither' => [ '' ];
		yield 'CHECKSUM' => [ ' CHECKSUM=1' ];
		yield 'DELAY_KEY_WRITE' => [ ' DELAY_KEY_WRITE=1' ];
		yield 'both' => [ ' CHECKSUM=1 DELAY_KEY_WRITE=1' ];
	}

	/**
	 * An exchange plan saved before 2026-12-07 holds digests of the reading of that time, which
	 * left CHECKSUM and DELAY_KEY_WRITE out (version 1 of CreateStatement::READINGS). The literal
	 * is the structure that CreateStatement::parse() of the sources before the parser kept them
	 * (commit ae2bef07) computed for each of these four statements, run in a process of its own
	 * with that commit's src/ on the autoloader; it is the same for all four, as that parser left
	 * both options out. Version 2, the current reading, is structure: another digest where an
	 * option is there, the same where none is.
	 */
	#[DataProvider( 'options_kept_since' )]
	public function test_the_first_reading_is_the_digest_that_the_parser_gave_before_it_kept_checksum( string $options ): void {
		$read = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`ID` bigint unsigned NOT NULL AUTO_INCREMENT, `post_title` text NOT NULL, PRIMARY KEY (`ID`)) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci' . $options . " COMMENT='posts';", 'wp_posts', 'bfr_shadow', 'owner' );
		self::assertSame( [ 1, 2 ], array_keys( $read->readings ) );
		self::assertSame( 'd5febaf3f57cbdc31685f2e18d11d41566d6326c7eb04d1c206d3872f45a003b', $read->readings[1] );
		self::assertSame( $read->structure, $read->readings[2] );
		if ( '' === $options ) {
			self::assertSame( $read->readings[1], $read->readings[2] );
		} else {
			self::assertNotSame( $read->readings[1], $read->readings[2] );
			self::assertStringContainsString( $options . ' COMMENT=', $read->sql, 'The shadow keeps the option that the current reading digests.' );
		}
	}

	/** The options of each reading's digest are the sorted ones, so the order that the statement gives them in does not count. */
	public function test_each_reading_is_the_same_for_the_options_in_another_order(): void {
		$written   = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 CHECKSUM=1 ROW_FORMAT=DYNAMIC DELAY_KEY_WRITE=1 STATS_PERSISTENT=0;', 'wp_posts', 'shadow', 'owner' );
		$reordered = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB STATS_PERSISTENT=0 DELAY_KEY_WRITE=1 ROW_FORMAT=DYNAMIC CHECKSUM=1 DEFAULT CHARSET=utf8mb4;', 'wp_posts', 'shadow', 'owner' );
		$without   = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 ROW_FORMAT=DYNAMIC STATS_PERSISTENT=0;', 'wp_posts', 'shadow', 'owner' );
		self::assertSame( $written->readings, $reordered->readings );
		self::assertSame( $without->readings[1], $written->readings[1] );
		self::assertSame( $without->readings[2], $without->readings[1] );
		self::assertNotSame( $without->readings[2], $written->readings[2] );
	}

	/**
	 * The shadow of a table of another engine, which the exchange does not apply, keeps the same
	 * options, but not a layout that InnoDB has not, nor the key block size, which would compress it.
	 */
	public function test_the_shadow_of_an_aria_or_myisam_table_keeps_its_options_but_not_its_layout(): void {
		$aria = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=Aria DEFAULT CHARSET=utf8mb4 PAGE_CHECKSUM=1 ROW_FORMAT=PAGE TRANSACTIONAL=1 KEY_BLOCK_SIZE=8;', 'wp_posts', 'shadow', 'owner' );
		self::assertSame( "CREATE TABLE `shadow` (`id` int NOT NULL, PRIMARY KEY( `id` )) ENGINE=InnoDB CHARSET=utf8mb4 PAGE_CHECKSUM=1 TRANSACTIONAL=1 COMMENT='owner';", $aria->sql );
		self::assertSame( 'ARIA', $aria->engine );
		$myisam = CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int) ENGINE=MyISAM MIN_ROWS=10 MAX_ROWS=1000 AVG_ROW_LENGTH=100 PACK_KEYS=1 CHECKSUM=1 DELAY_KEY_WRITE=1 ROW_FORMAT=FIXED;', 'wp_posts', 'shadow', 'owner' );
		self::assertSame( "CREATE TABLE `shadow` (`id` int) ENGINE=InnoDB MIN_ROWS=10 MAX_ROWS=1000 AVG_ROW_LENGTH=100 PACK_KEYS=1 CHECKSUM=1 DELAY_KEY_WRITE=1 COMMENT='owner';", $myisam->sql );
	}

	/**
	 * A default of the clock, of chance or of a function of its arguments is read as MySQL writes
	 * it, in parentheses, and as MariaDB writes it, as a bare call (tests/Fixtures/Database/show-create),
	 * and the shadow keeps it as it was written. Before, the restore refused each: MySQL's DEFAULT
	 * before its parenthesis as a call, MariaDB's functions of the clock and of chance as unknown.
	 */
	public function test_a_default_of_the_clock_chance_or_its_arguments_is_read_as_the_servers_write_it(): void {
		$mysql = CreateStatement::parse( "CREATE TABLE `wp_posts` (`id` int NOT NULL, `b` binary(16) DEFAULT (uuid_to_bin(uuid())), `jk` json DEFAULT (json_object(_utf8mb4'k',1,_utf8mb4'a',json_array(1,_utf8mb4'x',NULL))), `hm` datetime DEFAULT ((now() + interval _utf8mb4'1:30' hour_minute)), `m` int DEFAULT (-(1)), `p` int DEFAULT ((`id` + 1)), PRIMARY KEY (`id`)) ENGINE=InnoDB;", 'wp_posts', 'shadow', 'owner' );
		self::assertSame( "CREATE TABLE `shadow` (`id` int NOT NULL, `b` binary( 16 ) DEFAULT( uuid_to_bin( uuid( ) ) ), `jk` json DEFAULT( json_object( _utf8mb4'k' , 1 , _utf8mb4'a' , json_array( 1 , _utf8mb4'x' , NULL ) ) ), `hm` datetime DEFAULT( ( now( ) + interval _utf8mb4'1:30' hour_minute ) ), `m` int DEFAULT( - ( 1 ) ), `p` int DEFAULT( ( `id` + 1 ) ), PRIMARY KEY( `id` )) ENGINE=InnoDB  COMMENT='owner';", $mysql->sql );
		$mariadb = CreateStatement::parse( "CREATE TABLE `wp_posts` (`id` int(11) NOT NULL, `u` uuid DEFAULT uuid(), `f` bigint(20) DEFAULT floor(rand() * 1000), `later` datetime DEFAULT (current_timestamp() + interval '1:30' hour_minute), `b` bit(4) DEFAULT b'101', `ja` longtext DEFAULT json_array() CHECK (json_valid(`ja`)), `ts` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(), PRIMARY KEY (`id`)) ENGINE=InnoDB;", 'wp_posts', 'shadow', 'owner' );
		self::assertSame( "CREATE TABLE `shadow` (`id` int( 11 ) NOT NULL, `u` uuid DEFAULT uuid( ), `f` bigint( 20 ) DEFAULT floor( rand( ) * 1000 ), `later` datetime DEFAULT( current_timestamp( ) + interval'1:30' hour_minute ), `b` bit( 4 ) DEFAULT b'101', `ja` longtext DEFAULT json_array( ) CHECK( json_valid( `ja` ) ), `ts` timestamp NOT NULL DEFAULT current_timestamp( ) ON UPDATE current_timestamp( ), PRIMARY KEY( `id` )) ENGINE=InnoDB  COMMENT='owner';", $mariadb->sql );
	}

	/**
	 * What a default may hold is no more than that: a column's default that reads the session's
	 * account, database, connection or variables, takes a sequence's next value or calls a function
	 * outside the lists is refused with a code of its own and the table, and its text names the
	 * column, escaped as the job's log shows names. Before, each was refused with the parser's text
	 * and no code, which the rehearsal reported as database_restore_format.
	 *
	 * @return iterable<string, array{string, string}>
	 */
	public static function refused_defaults(): iterable {
		yield 'MySQL, the account' => [ '`u` varchar(300) COLLATE utf8mb4_unicode_ci DEFAULT (current_user())', '"u"' ];
		yield 'MySQL, the database' => [ '`d` varchar(64) DEFAULT (database())', '"d"' ];
		yield 'MySQL, the connection' => [ '`c` bigint DEFAULT (connection_id())', '"c"' ];
		yield 'MariaDB, the account' => [ '`u` varchar(300) DEFAULT current_user()', '"u"' ];
		yield 'MariaDB, the role' => [ '`r` varchar(300) DEFAULT current_role()', '"r"' ];
		yield 'MariaDB, a variable' => [ '`v` varchar(300) DEFAULT @`x`', '"v"' ];
		yield 'a variable in parentheses' => [ '`v` int DEFAULT (@x)', '"v"' ];
		yield 'MariaDB, a sequence' => [ '`n` bigint(20) DEFAULT nextval(`site`.`s_next`)', '"n"' ];
		yield 'MariaDB, a function the restore does not know' => [ '`g` binary(16) DEFAULT sys_guid()', '"g"' ];
		yield 'MySQL, a function the restore does not know' => [ '`h` char(32) DEFAULT (md5(`id`))', '"h"' ];
		yield 'a quoted call' => [ '`q` int DEFAULT (`f`(1))', '"q"' ];
		yield 'the default of another column' => [ '`a` int DEFAULT (DEFAULT(`id`))', '"a"' ];
		yield 'a name that does not print as itself' => [ '`u' . mb_chr( 0x202E ) . 'x` varchar(300) DEFAULT (user())', '"u\\u202ex"' ];
	}

	#[DataProvider( 'refused_defaults' )]
	public function test_a_default_that_the_restore_does_not_read_is_refused_with_the_column_and_a_code_of_its_own( string $column, string $quoted ): void {
		try {
			CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int NOT NULL, ' . $column . ', PRIMARY KEY (`id`)) ENGINE=InnoDB;', 'wp_posts', 'shadow', 'owner' );
			self::fail( 'A default that the restore does not read was accepted.' );
		} catch ( FormatException $refused ) {
			self::assertSame( 'The default of column ' . $quoted . ' of a table of the dump is an expression that the plugin\'s restore does not read.', $refused->getMessage() );
			self::assertSame(
				[
					'code'  => 'database_restore_default',
					'table' => 'wp_posts',
				],
				$refused->context()
			);
			self::assertInstanceOf( FormatException::class, $refused->getPrevious(), 'The refusal keeps what the lexer or the parser refused.' );
		}
	}

	/**
	 * Only the expression of a column's default is refused as a default: what comes after it, the
	 * update of a column, a generated column, a check and a key keep the parser's refusal, and the
	 * functions that only a default may call stay refused there. So does a definition that is no
	 * column with a type before its DEFAULT: a key, a quoted name where the type would be, or no
	 * type at all.
	 *
	 * @return iterable<string, array{string, string}> Definitions and the parser's text.
	 */
	public static function refused_outside_defaults(): iterable {
		$tokens   = 'A database dump statement contains unsupported SQL tokens.';
		$word     = 'The database table uses an unsupported keyword or function.';
		$function = 'The database table calls an unsupported function.';
		yield 'a comment after a literal default' => [ '`a` int DEFAULT 1 /* x */', $tokens ];
		yield 'a comment after a default call' => [ '`a` datetime DEFAULT now() /* x */', $tokens ];
		yield 'a word after a literal default' => [ "`a` int DEFAULT '1' BOGUS", $word ];
		yield 'a word that the parser does not know' => [ '`a` int BOGUS', $word ];
		yield 'the update of a column' => [ '`a` timestamp NULL DEFAULT NULL ON UPDATE user()', $word ];
		yield 'a generated column' => [ '`a` double AS (rand()) VIRTUAL', $word ];
		yield 'a check' => [ '`a` int, CHECK ((`a` > unix_timestamp()))', $word ];
		yield 'a key' => [ '`a` int, KEY `k` ((rand()))', $word ];
		yield 'the default of a column in a check' => [ '`a` int, CHECK ((`a` <> DEFAULT(`a`)))', $function ];
		yield 'a default in a key' => [ '`a` int, KEY `k` (`a`) DEFAULT (now())', $function ];
		yield 'a default of a key with a type' => [ 'KEY INT DEFAULT @x', $tokens ];
		yield 'a default after a quoted name of a type' => [ '`a` `INT` DEFAULT @x', $tokens ];
		yield 'a default right after the name' => [ '`a` DEFAULT @x', $tokens ];
	}

	#[DataProvider( 'refused_outside_defaults' )]
	public function test_a_refusal_outside_a_default_keeps_the_parsers_text( string $definitions, string $message ): void {
		try {
			CreateStatement::parse( 'CREATE TABLE `wp_posts` (`id` int NOT NULL, ' . $definitions . ', PRIMARY KEY (`id`)) ENGINE=InnoDB;', 'wp_posts', 'shadow', 'owner' );
			self::fail( 'The definition was accepted.' );
		} catch ( FormatException $refused ) {
			self::assertSame( [], $refused->context(), $refused->getMessage() );
			self::assertSame( $message, $refused->getMessage() );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function rejected(): iterable {
		foreach ( [
			'wrong table'               => 'CREATE TABLE `wp_other` (`id` int) ENGINE=InnoDB;',
			'qualified table'           => 'CREATE TABLE `elsewhere`.`wp_posts` (`id` int) ENGINE=InnoDB;',
			'create select'             => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB AS SELECT * FROM wp_users;',
			'create like'               => 'CREATE TABLE `wp_posts` LIKE `wp_users`;',
			'temporary'                 => 'CREATE TEMPORARY TABLE `wp_posts` (`id` int) ENGINE=InnoDB;',
			'if exists'                 => 'CREATE TABLE IF NOT EXISTS `wp_posts` (`id` int) ENGINE=InnoDB;',
			'following command'         => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB; DROP TABLE `wp_users`;',
			'comment tail'              => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB; -- tail',
			'changed invisible marker'  => 'CREATE TABLE `wp_posts` (`id` int /*!80023 INVISIBLE, `extra` int */) ENGINE=InnoDB;',
			'marker without its space'  => 'CREATE TABLE `wp_posts` (`id` int, KEY `k` (`id`) /*!80000 INVISIBLE*/) ENGINE=InnoDB;',
			'marker of another version' => 'CREATE TABLE `wp_posts` (`id` int, KEY `k` (`id`) /*!80001 INVISIBLE */) ENGINE=InnoDB;',
			'not enforced of 80000'     => 'CREATE TABLE `wp_posts` (`id` int /*!80000 NOT ENFORCED */) ENGINE=InnoDB;',
			'srid of a name'            => 'CREATE TABLE `wp_posts` (`g` point NOT NULL /*!80003 SRID x */) ENGINE=InnoDB;',
			'srid of no number'         => 'CREATE TABLE `wp_posts` (`g` point NOT NULL /*!80003 SRID  */) ENGINE=InnoDB;',
			'growth with more'          => 'CREATE TABLE `wp_posts` (`id` int) /*!80023 AUTOEXTEND_SIZE=4194304 ENGINE=MyISAM */ ENGINE=InnoDB;',
			'growth of a word'          => 'CREATE TABLE `wp_posts` (`id` int) /*!80023 AUTOEXTEND_SIZE=DEFAULT */ ENGINE=InnoDB;',
			'compressed with a space'   => 'CREATE TABLE `wp_posts` (`t` text /*M!100301 COMPRESSED */) ENGINE=InnoDB;',
			'compressed of a version'   => 'CREATE TABLE `wp_posts` (`t` text /*M!100302 COMPRESSED*/) ENGINE=InnoDB;',
			'compressed as mysqls'      => 'CREATE TABLE `wp_posts` (`t` text /*!100301 COMPRESSED*/) ENGINE=InnoDB;',
			'secondary engine'          => "CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB /*!80021 SECONDARY_ENGINE_ATTRIBUTE='{}' */;",
			'quoted engine option'      => "CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB `PAGE_COMPRESSED`='1';",
			'system versioning'         => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB WITH SYSTEM VERSIONING;',
			'compression of a kind'     => "CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB COMPRESSION='bzip2';",
			'compression as a word'     => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB COMPRESSION=zlib;',
			'compression with more'     => "CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB COMPRESSION='zlib ';",
			'options repeated'          => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB MIN_ROWS=1 MIN_ROWS=2;',
			'row count of a word'       => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB MAX_ROWS=many;',
			'versioned engine'          => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB /*!50100 DATA DIRECTORY=\'/tmp\' */;',
			'data directory'            => "CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB DATA DIRECTORY='/tmp';",
			'index directory'           => "CREATE TABLE `wp_posts` (`id` int) ENGINE=MyISAM INDEX DIRECTORY='/tmp';",
			'tablespace'                => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB TABLESPACE hidden;',
			'federated'                 => "CREATE TABLE `wp_posts` (`id` int) ENGINE=FEDERATED CONNECTION='mysql://other';",
			'merge'                     => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=MRG_MYISAM UNION=(wp_users);',
			'unknown engine'            => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=unknown;',
			'duplicate engine'          => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB ENGINE=MyISAM;',
			'plugin option'             => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB ENGINE_ATTRIBUTE=\'{}\';',
			'partition'                 => 'CREATE TABLE `wp_posts` (`id` int) ENGINE=InnoDB PARTITION BY HASH(id) PARTITIONS 2;',
			'default stored function'   => 'CREATE TABLE `wp_posts` (`id` int DEFAULT (evil())) ENGINE=InnoDB;',
			'generated udf'             => 'CREATE TABLE `wp_posts` (`id` int, `g` int AS (evil(`id`))) ENGINE=InnoDB;',
			'quoted udf'                => 'CREATE TABLE `wp_posts` (`id` int, `g` int AS (`evil`(`id`))) ENGINE=InnoDB;',
			'qualified function'        => 'CREATE TABLE `wp_posts` (`id` int DEFAULT (other.ABS(1))) ENGINE=InnoDB;',
			'check udf'                 => 'CREATE TABLE `wp_posts` (`id` int, CHECK (evil(`id`))) ENGINE=InnoDB;',
			'index udf'                 => 'CREATE TABLE `wp_posts` (`id` int, KEY `k` ((`evil`(1)))) ENGINE=InnoDB;',
			'function with file access' => 'CREATE TABLE `wp_posts` (`id` int, `g` longtext AS (LOAD_FILE(\'/etc/passwd\'))) ENGINE=InnoDB;',
			'foreign table'             => 'CREATE TABLE `wp_posts` (`id` int, FOREIGN KEY (`id`) REFERENCES `wp_users` (`ID`)) ENGINE=InnoDB;',
			'duplicate columns'         => 'CREATE TABLE `wp_posts` (`ID` int, `id` int) ENGINE=InnoDB;',
			'unclosed definition'       => 'CREATE TABLE `wp_posts` (`id` int ENGINE=InnoDB;',
			'missing engine'            => 'CREATE TABLE `wp_posts` (`id` int);',
		] as $name => $sql ) {
			yield $name => [ $sql ];
		}
	}

	#[DataProvider( 'rejected' )]
	public function test_only_table_local_supported_definitions_reach_the_shadow( string $sql ): void {
		$this->expectException( FormatException::class );
		CreateStatement::parse( $sql, 'wp_posts', 'shadow', 'owner' );
	}
}
