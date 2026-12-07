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
			'invisible key of 80023'    => 'CREATE TABLE `wp_posts` (`id` int /*!80000 NOT ENFORCED */) ENGINE=InnoDB;',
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
