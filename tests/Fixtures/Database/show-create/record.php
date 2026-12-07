<?php
/**
 * Records what a database server's SHOW CREATE TABLE and SHOW CREATE VIEW write, byte for byte,
 * under the settings that the dump's Catalog::show_create() sets (sql_quote_show_create = 1,
 * sql_mode = 'NO_AUTO_VALUE_ON_ZERO', utf8mb4), for the cases of issue #88: line breaks and tabs
 * inside strings, names and comments, a definer that holds a space or a backtick or is a role, and
 * an option that MySQL writes before ENGINE=. Each answer goes to <directory>/<case>.sql, the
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
if ( $mariadb ) {
	// A role as the definer, which MariaDB writes without a host.
	$cases['view-definer-role'] = [ 'VIEW', 'v_role', [ "CREATE ROLE IF NOT EXISTS 'app role'", "CREATE DEFINER='app role' SQL SECURITY DEFINER VIEW v_role AS SELECT 1 AS one" ] ];
} else {
	$cases['view-hint'] = [ 'VIEW', 'v_hint', [ 'CREATE VIEW v_hint AS SELECT /*+ NO_INDEX_MERGE(t_default) */ id FROM t_default' ] ];
	// MySQL writes AUTOEXTEND_SIZE in an executable comment before ENGINE=.
	$cases['options-compression'] = [ 'TABLE', 't_compression', [ "CREATE TABLE t_compression (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB COMPRESSION='zlib' ENCRYPTION='N' AUTOEXTEND_SIZE=4M" ] ];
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
