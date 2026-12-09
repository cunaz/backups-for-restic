<?php
/**
 * Records what a database server's SHOW CREATE TABLE and SHOW CREATE VIEW write, byte for byte,
 * under the settings that the dump's Catalog::show_create() sets (sql_quote_show_create = 1,
 * sql_mode = 'NO_AUTO_VALUE_ON_ZERO', utf8mb4), for the cases of issue #88: line breaks and tabs
 * inside strings, names and comments, a definer that holds a space or a backtick or is a role, and
 * an option that MySQL writes before ENGINE=; and for those of issue #89: every type of column
 * that a server has, the table options of each engine, the executable comments of MySQL's
 * invisible key, unenforced check, SRID and AUTOEXTEND_SIZE and of MariaDB's compressed column,
 * MariaDB's ignored key, its types and engine options, and defaults that are expressions, those
 * that the plugin's restore refuses among them. Each answer goes to <directory>/<case>.sql, the
 * server's version to <directory>/VERSION; a case that the server refuses goes to
 * <directory>/<case>.refused with the server's error.
 *
 * The answers in this directory were recorded on MySQL 8.0.46 and 8.4.11 and MariaDB 10.6.28,
 * 10.11.20 and 11.4.13, each a fresh server with its default settings. The account needs
 * CREATE USER for the definer cases.
 *
 * Usage: php record.php <host:port> <user> <password> <directory> [<sql_mode for SHOW CREATE>]
 */

declare( strict_types=1 );

mysqli_report( MYSQLI_REPORT_OFF );
if ( $argc < 5 ) {
	fwrite( STDERR, "Usage: php record.php <host:port> <user> <password> <directory> [<sql_mode>]\n" );
	exit( 2 );
}
[ , $address, $user, $password, $out ] = $argv;
$mode            = $argv[5] ?? 'NO_AUTO_VALUE_ON_ZERO';
[ $host, $port ] = explode( ':', $address );
$db              = new mysqli( $host, $user, $password, '', (int) $port );
if ( 0 !== $db->connect_errno ) {
	fwrite( STDERR, "connect: {$db->connect_error}\n" );
	exit( 1 );
}
$db->set_charset( 'utf8mb4' );

function run( mysqli $db, string $sql ): mysqli_result|bool {
	$result = $db->query( $sql );
	if ( false === $result ) {
		throw new RuntimeException( $db->errno . ' ' . $db->error . ' in: ' . $sql );
	}
	return $result;
}

function visible( string $bytes ): string {
	return strtr( $bytes, [ "\r\n" => "<CRLF>\n", "\n" => "<LF>\n", "\r" => "<CR>\n", "\t" => '<TAB>', "\0" => '<NUL>', "\x1a" => '<SUB>' ] );
}

$version = run( $db, 'SELECT VERSION() AS v' )->fetch_assoc()['v'];
$mariadb = str_contains( strtolower( $version ), 'mariadb' );
$name    = 'bfr_record_show_create';
run( $db, "DROP DATABASE IF EXISTS `$name`" );
run( $db, "CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
run( $db, "USE `$name`" );
// The objects are created under the server's default mode; the strings hold the raw bytes.
$text = "lf\n|crlf\r\n|cr\r|tab\t|end";

$cases = [
	'column-default'     => [ 'TABLE', 't_default', [ "CREATE TABLE t_default (id INT NOT NULL PRIMARY KEY, a VARCHAR(64) DEFAULT '$text', b TEXT) ENGINE=InnoDB" ] ],
	'enum-member'        => [ 'TABLE', 't_enum', [ "CREATE TABLE t_enum (id INT NOT NULL PRIMARY KEY, e ENUM('$text','plain') DEFAULT 'plain', s SET('$text','x') DEFAULT 'x') ENGINE=InnoDB" ] ],
	'column-comment'     => [ 'TABLE', 't_ccomment', [ "CREATE TABLE t_ccomment (id INT NOT NULL PRIMARY KEY COMMENT '$text', b INT) ENGINE=InnoDB" ] ],
	'table-comment'      => [ 'TABLE', 't_tcomment', [ "CREATE TABLE t_tcomment (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB COMMENT='$text'" ] ],
	'index-comment'      => [ 'TABLE', 't_icomment', [ "CREATE TABLE t_icomment (id INT NOT NULL PRIMARY KEY, a INT, KEY k (a) COMMENT '$text') ENGINE=InnoDB" ] ],
	'check-string'       => [ 'TABLE', 't_check', [ "CREATE TABLE t_check (id INT NOT NULL PRIMARY KEY, c VARCHAR(64), CONSTRAINT c_text CHECK (c <> '$text')) ENGINE=InnoDB" ] ],
	'generated-string'   => [ 'TABLE', 't_generated', [ "CREATE TABLE t_generated (id INT NOT NULL PRIMARY KEY, c VARCHAR(64), g VARCHAR(128) AS (CONCAT(c, '$text')) VIRTUAL, s VARCHAR(128) AS (CONCAT('$text', c)) STORED) ENGINE=InnoDB" ] ],
	'engine-in-comment'  => [ 'TABLE', 't_engine', [ "CREATE TABLE t_engine (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT 'x\n) ENGINE=MyISAM AUTO_INCREMENT=7 DEFAULT CHARSET=latin1', b INT) ENGINE=InnoDB AUTO_INCREMENT=5", 'INSERT INTO t_engine (b) VALUES (1)' ] ],
	'quote-backslash'    => [ 'TABLE', 't_quote', [ "CREATE TABLE t_quote (id INT NOT NULL PRIMARY KEY, a VARCHAR(64) DEFAULT 'it''s a \\\\ back\\\\slash \\0 nul \\Z sub' COMMENT 'it''s \\\\', e ENUM('it''s','b\\\\s') DEFAULT 'it''s', g VARCHAR(80) AS (CONCAT(a, 'it''s \\\\')) VIRTUAL, CONSTRAINT q_chk CHECK (a <> 'it''s \\\\')) ENGINE=InnoDB COMMENT='it''s \\\\'" ] ],
	'view-string'        => [ 'VIEW', 'v_string', [ "CREATE VIEW v_string AS SELECT '$text' AS s, 'it''s \\\\' AS q" ] ],
	'expression-comments' => [ 'TABLE', 't_exprcomment', [ "CREATE TABLE t_exprcomment (id INT NOT NULL PRIMARY KEY, c INT, g INT AS (c + 1 -- dash comment\n + 2) VIRTUAL, s INT AS (c # hash comment\n * 2) STORED, CONSTRAINT e_chk CHECK (c > 0 /* block\n comment */ AND c < 100 -- trailing\n)) ENGINE=InnoDB" ] ],
	'view-comments'      => [ 'VIEW', 'v_comments', [ "CREATE VIEW v_comments AS SELECT 1 -- dash comment\n AS a, 2 # hash comment\n AS b, 3 /* block\n comment */ AS c, /*!50001 4 */ AS d FROM t_default\nWHERE id > 0 -- trailing" ] ],
	'view-definer'       => [ 'VIEW', 'v_definer', [ "CREATE USER IF NOT EXISTS 'app user'@'local host' IDENTIFIED BY 'x'", "CREATE DEFINER='app user'@'local host' SQL SECURITY DEFINER VIEW v_definer AS SELECT 1 AS one" ] ],
	'view-definer-tick'  => [ 'VIEW', 'v_tick', [ "CREATE USER IF NOT EXISTS 'a`b'@'localhost' IDENTIFIED BY 'x'", "CREATE ALGORITHM=MERGE DEFINER='a`b'@'localhost' SQL SECURITY INVOKER VIEW v_tick AS SELECT 1 AS one" ] ],
	'names-with-breaks'  => [ 'TABLE', 't_names', [ "CREATE TABLE t_names (`id` INT NOT NULL PRIMARY KEY, `a\n) ENGINE=MyISAM` INT, `b\r\nc` INT, `d\re` INT, `t\tab` INT, KEY `k\nx` (`b\r\nc`), CONSTRAINT `c\ny` CHECK (`d\re` > 0)) ENGINE=InnoDB" ] ],
	'table-name-break'   => [ 'TABLE', "t\n-- x", [ "CREATE TABLE `t\n-- x` (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB" ] ],
	'view-alias-break'   => [ 'VIEW', 'v_alias', [ "CREATE VIEW v_alias AS SELECT 1 AS `a\n-- b`, `a\n) ENGINE=MyISAM` AS `c\r\nd` FROM t_names" ] ],
	'partition-comment'  => [ 'TABLE', 't_part', [ "CREATE TABLE t_part (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10) COMMENT '$text', PARTITION p1 VALUES LESS THAN MAXVALUE)" ] ],
	'default-expression' => [ 'TABLE', 't_dexpr', [ "CREATE TABLE t_dexpr (id INT NOT NULL PRIMARY KEY, a VARCHAR(64) DEFAULT (CONCAT('$text', 'x')), j JSON DEFAULT (JSON_OBJECT('k', '$text'))) ENGINE=InnoDB" ] ],
	'introducers'        => [ 'TABLE', 't_intro', [ "CREATE TABLE t_intro (id INT NOT NULL PRIMARY KEY, c VARCHAR(64) CHARACTER SET latin1, b VARBINARY(64), g VARBINARY(128) AS (CONCAT(b, _binary'$text')) VIRTUAL, CONSTRAINT i_chk CHECK (c <> _latin1'$text\xe9')) ENGINE=InnoDB" ] ],
	'view-introducers'   => [ 'VIEW', 'v_intro', [ "CREATE VIEW v_intro AS SELECT _binary'$text' AS b, _latin1'$text\xe9' AS l, X'0A0D09' AS h, 'é\n' AS u" ] ],
];
// Issue #89: what the restore reads of the dump's tables. Every type a server has, the table
// options of each engine, and the columns' defaults that are expressions, in the server's syntax.
$types = 'id INT NOT NULL PRIMARY KEY, c_tinyint TINYINT, c_smallint SMALLINT, c_mediumint MEDIUMINT, c_int INT, c_bigint BIGINT UNSIGNED, c_decimal DECIMAL(10,2), c_float FLOAT, c_double DOUBLE, c_real REAL, c_bit BIT(3), c_bool BOOL, c_date DATE, c_datetime DATETIME(3), c_timestamp TIMESTAMP(6) NULL DEFAULT NULL, c_time TIME(2), c_year YEAR, c_char CHAR(3), c_national NATIONAL CHAR(2), c_varchar VARCHAR(10), c_binary BINARY(2), c_varbinary VARBINARY(4), c_tinyblob TINYBLOB, c_blob BLOB, c_mediumblob MEDIUMBLOB, c_longblob LONGBLOB, c_tinytext TINYTEXT, c_text TEXT, c_mediumtext MEDIUMTEXT, c_longtext LONGTEXT, c_long LONG VARCHAR, c_enum ENUM(\'a\',\'b\'), c_set SET(\'a\',\'b\'), c_json JSON, c_geometry GEOMETRY, c_point POINT, c_linestring LINESTRING, c_polygon POLYGON, c_multipoint MULTIPOINT, c_multilinestring MULTILINESTRING, c_multipolygon MULTIPOLYGON, c_geometrycollection GEOMETRYCOLLECTION';
$cases['types']          = [ 'TABLE', 't_types', [ "CREATE TABLE t_types ($types) ENGINE=InnoDB" ] ];
$cases['options-innodb'] = [ 'TABLE', 't_innodb', [ 'CREATE TABLE t_innodb (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB PACK_KEYS=0 MIN_ROWS=1 MAX_ROWS=5000 AVG_ROW_LENGTH=200 CHECKSUM=1 DELAY_KEY_WRITE=1 STATS_PERSISTENT=0 STATS_AUTO_RECALC=1 STATS_SAMPLE_PAGES=25' . ( $mariadb ? ' PAGE_CHECKSUM=1 TRANSACTIONAL=1' : '' ) ] ];
$cases['options-myisam'] = [ 'TABLE', 't_myisam', [ 'CREATE TABLE t_myisam (id INT NOT NULL PRIMARY KEY) ENGINE=MyISAM PACK_KEYS=1 MIN_ROWS=10 MAX_ROWS=1000 AVG_ROW_LENGTH=100 CHECKSUM=1 DELAY_KEY_WRITE=1 ROW_FORMAT=FIXED' ] ];
$cases['options-memory'] = [ 'TABLE', 't_memory', [ 'CREATE TABLE t_memory (id INT NOT NULL PRIMARY KEY) ENGINE=MEMORY MAX_ROWS=100' ] ];
if ( $mariadb ) {
	// A role as the definer, which MariaDB writes without a host.
	$cases['view-definer-role'] = [ 'VIEW', 'v_role', [ "CREATE ROLE IF NOT EXISTS 'app role'", "CREATE DEFINER='app role' SQL SECURITY DEFINER VIEW v_role AS SELECT 1 AS one" ] ];
	$cases                     += [
		'invisible-index'   => [ 'TABLE', 't_ignored', [ 'CREATE TABLE t_ignored (id INT NOT NULL PRIMARY KEY, a INT, KEY k (a) IGNORED) ENGINE=InnoDB' ] ],
		'type-uuid'         => [ 'TABLE', 't_uuid', [ 'CREATE TABLE t_uuid (id UUID NOT NULL PRIMARY KEY, u UUID DEFAULT uuid()) ENGINE=InnoDB' ] ],
		'type-inet4'        => [ 'TABLE', 't_inet4', [ "CREATE TABLE t_inet4 (id INET4 NOT NULL PRIMARY KEY, a INET4 DEFAULT '192.0.2.1') ENGINE=InnoDB" ] ],
		'type-inet6'        => [ 'TABLE', 't_inet6', [ "CREATE TABLE t_inet6 (id INET6 NOT NULL PRIMARY KEY, a INET6 DEFAULT '::1') ENGINE=InnoDB" ] ],
		'default-uuid'      => [ 'TABLE', 't_duuid', [ 'CREATE TABLE t_duuid (id INT NOT NULL PRIMARY KEY, u CHAR(36) DEFAULT uuid(), s BIGINT UNSIGNED DEFAULT uuid_short(), b BINARY(16) DEFAULT unhex(replace(uuid(), \'-\', \'\'))) ENGINE=InnoDB' ] ],
		'default-json'      => [ 'TABLE', 't_djson', [ "CREATE TABLE t_djson (id INT NOT NULL PRIMARY KEY, ja JSON DEFAULT json_array(), jo JSON DEFAULT json_object(), jk JSON DEFAULT json_object('k', 1, 'a', json_array(1, 'x', NULL)), jq VARCHAR(20) DEFAULT json_quote('x')) ENGINE=InnoDB" ] ],
		'default-time'      => [ 'TABLE', 't_dtime', [ "CREATE TABLE t_dtime (id INT NOT NULL PRIMARY KEY, d DATE DEFAULT curdate(), t TIME DEFAULT curtime(), n DATETIME(6) DEFAULT now(6), s DATETIME DEFAULT sysdate(), ud DATE DEFAULT utc_date(), ut TIME DEFAULT utc_time(), us DATETIME DEFAULT utc_timestamp(), ux BIGINT DEFAULT unix_timestamp(), later DATETIME DEFAULT date_add(now(), INTERVAL '1:30' HOUR_MINUTE)) ENGINE=InnoDB" ] ],
		'default-other'     => [ 'TABLE', 't_dother', [ "CREATE TABLE t_dother (id INT NOT NULL PRIMARY KEY, r DOUBLE DEFAULT rand(), f BIGINT DEFAULT floor(rand() * 1000), n INT DEFAULT (1 + 2), m INT DEFAULT -1, t TEXT DEFAULT 'x', c VARCHAR(10) DEFAULT concat('a', 'b'), i VARCHAR(5) DEFAULT if(rand() > 0.5, 'a', 'b'), b BIT(4) DEFAULT b'101') ENGINE=InnoDB" ] ],
		'default-session'   => [ 'TABLE', 't_dsession', [ 'CREATE TABLE t_dsession (id INT NOT NULL PRIMARY KEY, u VARCHAR(300) DEFAULT current_user()) ENGINE=InnoDB' ] ],
		'default-variable'  => [ 'TABLE', 't_dvariable', [ 'CREATE TABLE t_dvariable (id INT NOT NULL PRIMARY KEY, v VARCHAR(300) DEFAULT @x) ENGINE=InnoDB' ] ],
		'default-sequence'  => [ 'TABLE', 't_dsequence', [ 'CREATE SEQUENCE s_next', 'CREATE TABLE t_dsequence (id INT NOT NULL PRIMARY KEY, n BIGINT DEFAULT nextval(s_next)) ENGINE=InnoDB' ] ],
		'options-aria'      => [ 'TABLE', 't_aria', [ 'CREATE TABLE t_aria (id INT NOT NULL PRIMARY KEY) ENGINE=Aria' ] ],
		'options-aria-all'  => [ 'TABLE', 't_aria_all', [ 'CREATE TABLE t_aria_all (id INT NOT NULL PRIMARY KEY) ENGINE=Aria TRANSACTIONAL=0 PAGE_CHECKSUM=0 ROW_FORMAT=FIXED' ] ],
		'page-compressed'   => [ 'TABLE', 't_pagec', [ 'CREATE TABLE t_pagec (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB PAGE_COMPRESSED=1' ] ],
		'compressed-column' => [ 'TABLE', 't_ccol', [ 'CREATE TABLE t_ccol (id INT NOT NULL PRIMARY KEY, a TEXT COMPRESSED, b VARCHAR(100) COMPRESSED) ENGINE=InnoDB' ] ],
		'system-versioning' => [ 'TABLE', 't_versioned', [ 'CREATE TABLE t_versioned (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB WITH SYSTEM VERSIONING' ] ],
	];
} else {
	$cases['view-hint'] = [ 'VIEW', 'v_hint', [ 'CREATE VIEW v_hint AS SELECT /*+ NO_INDEX_MERGE(t_default) */ id FROM t_default' ] ];
	// MySQL writes AUTOEXTEND_SIZE in an executable comment before ENGINE=.
	$cases['options-compression'] = [ 'TABLE', 't_compression', [ "CREATE TABLE t_compression (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB COMPRESSION='zlib' ENCRYPTION='N' AUTOEXTEND_SIZE=4M" ] ];
	$cases                       += [
		'invisible-index'   => [ 'TABLE', 't_invisible_index', [ 'CREATE TABLE t_invisible_index (id INT NOT NULL PRIMARY KEY, a INT, KEY k (a) INVISIBLE) ENGINE=InnoDB' ] ],
		'not-enforced'      => [ 'TABLE', 't_not_enforced', [ 'CREATE TABLE t_not_enforced (id INT NOT NULL PRIMARY KEY, a INT, CONSTRAINT c_not_enforced CHECK (a > 0) NOT ENFORCED) ENGINE=InnoDB' ] ],
		'srid'              => [ 'TABLE', 't_srid', [ 'CREATE TABLE t_srid (id INT NOT NULL PRIMARY KEY, g POINT NOT NULL SRID 4326, SPATIAL KEY s (g)) ENGINE=InnoDB' ] ],
		'default-uuid'      => [ 'TABLE', 't_duuid', [ 'CREATE TABLE t_duuid (id INT NOT NULL PRIMARY KEY, u CHAR(36) DEFAULT (uuid()), s BIGINT UNSIGNED DEFAULT (uuid_short()), b BINARY(16) DEFAULT (uuid_to_bin(uuid())), t CHAR(36) DEFAULT (bin_to_uuid(uuid_to_bin(uuid(), 1), 1))) ENGINE=InnoDB' ] ],
		'default-json'      => [ 'TABLE', 't_djson', [ "CREATE TABLE t_djson (id INT NOT NULL PRIMARY KEY, ja JSON DEFAULT (json_array()), jo JSON DEFAULT (json_object()), jk JSON DEFAULT (json_object('k', 1, 'a', json_array(1, 'x', NULL))), jq VARCHAR(20) DEFAULT (json_quote('x'))) ENGINE=InnoDB" ] ],
		'default-time'      => [ 'TABLE', 't_dtime', [ "CREATE TABLE t_dtime (id INT NOT NULL PRIMARY KEY, d DATE DEFAULT (curdate()), t TIME DEFAULT (curtime()), n DATETIME(6) DEFAULT (now(6)), s DATETIME DEFAULT (sysdate()), ud DATE DEFAULT (utc_date()), ut TIME DEFAULT (utc_time()), us DATETIME DEFAULT (utc_timestamp()), ux BIGINT DEFAULT (unix_timestamp()), later DATETIME DEFAULT (now() + INTERVAL 90 MINUTE), hm DATETIME DEFAULT (date_add(now(), INTERVAL '1:30' HOUR_MINUTE))) ENGINE=InnoDB" ] ],
		'default-other'     => [ 'TABLE', 't_dother', [ "CREATE TABLE t_dother (id INT NOT NULL PRIMARY KEY, r DOUBLE DEFAULT (rand()), f BIGINT DEFAULT (floor(rand() * 1000)), n INT DEFAULT (1 + 2), m INT DEFAULT (-1), p INT DEFAULT (id + 1), t TEXT DEFAULT ('x'), c VARCHAR(10) DEFAULT (concat('a', 'b')), i VARCHAR(5) DEFAULT (if(rand() > 0.5, 'a', 'b')), k VARCHAR(5) DEFAULT ('a' COLLATE utf8mb4_bin), h VARBINARY(4) DEFAULT (x'00ff'), b BIT(4) DEFAULT (b'101')) ENGINE=InnoDB" ] ],
		'default-session'   => [ 'TABLE', 't_dsession', [ 'CREATE TABLE t_dsession (id INT NOT NULL PRIMARY KEY, u VARCHAR(300) DEFAULT (current_user())) ENGINE=InnoDB' ] ],
		'secondary-engine'  => [ 'TABLE', 't_secondary', [ "CREATE TABLE t_secondary (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB SECONDARY_ENGINE_ATTRIBUTE='{}'" ] ],
	];
}

@mkdir( $out, 0777, true );
file_put_contents( $out . '/VERSION', $version . "\n" );
echo "== $version, SHOW CREATE under sql_mode '$mode'\n";
foreach ( $cases as $case => [ $type, $object, $statements ] ) {
	try {
		foreach ( $statements as $statement ) {
			run( $db, $statement );
		}
	} catch ( RuntimeException $error ) {
		echo "-- $case: not created: {$error->getMessage()}\n";
		file_put_contents( $out . '/' . $case . '.refused', $error->getMessage() . "\n" );
		continue;
	}
	$saved = run( $db, 'SELECT @@SESSION.sql_mode AS m, @@SESSION.sql_quote_show_create AS q' )->fetch_assoc();
	run( $db, "SET SESSION sql_quote_show_create = 1, sql_mode = '$mode'" );
	$row = run( $db, 'SHOW CREATE ' . $type . ' `' . str_replace( '`', '``', $object ) . '`' )->fetch_row();
	run( $db, "SET SESSION sql_quote_show_create = {$saved['q']}, sql_mode = '{$saved['m']}'" );
	file_put_contents( $out . '/' . $case . '.sql', $row[1] );
	echo "-- $case:\n" . visible( $row[1] ) . "\n";
}
run( $db, "DROP DATABASE `$name`" );
run( $db, "DROP USER IF EXISTS 'app user'@'local host', 'a`b'@'localhost'" );
if ( $mariadb ) {
	run( $db, "DROP ROLE IF EXISTS 'app role'" );
}
