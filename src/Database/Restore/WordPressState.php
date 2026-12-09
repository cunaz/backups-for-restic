<?php
/**
 * Preserves the running WordPress site's identity and the confirmed administrator.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Restore;

use BackupsForRestic\Database\Dump\SqlFormatter;
use BackupsForRestic\Exception\DatabaseFailed;

defined( 'ABSPATH' ) || exit;

/**
 * Copies table rows inside SQL. No session token or password hash enters PHP or a job
 * document. Three serialized values are read into PHP, bounded and by SerializedValue, never
 * by unserialize(): a generation's role map and list of active plugins, and the approving
 * administrator's own roles and capabilities. The caller holds the write barrier throughout
 * validation, the copy and RENAME, and always copies into its verified private targets.
 */
final readonly class WordPressState {

	public const array TABLES = [ 'options', 'users', 'usermeta' ];

	/**
	 * Options of the running installation that the other generation receives: the site address,
	 * the WordPress database version that both generations already share, and the lock of a
	 * WP-Cron request, which may be the one that runs the exchange. Roles, active plugins and
	 * scheduled events stay those of the generation that becomes live (ADR 0043, decision 5).
	 */
	public const array OPTIONS = [ 'home', 'siteurl', 'db_version', '_transient_doing_cron', '_transient_timeout_doing_cron' ];

	/** Prefixes of this plugin's own options and transients, which the other generation receives. */
	public const array PLUGIN_OPTIONS = [ 'backups_for_restic_', '_transient_backups_for_restic_', '_transient_timeout_backups_for_restic_' ];

	/**
	 * MariaDB's warning for a character that a character set lacks, which it gives where it
	 * converts a value into that set (ER_CANNOT_CONVERT_CHARACTER); MySQL gives the question mark
	 * without one.
	 */
	private const int LOSSY = 1977;

	private const array COLUMNS = [
		'options'  => [ 'option_id', 'option_name', 'option_value', 'autoload' ],
		'users'    => [ 'ID', 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name' ],
		'usermeta' => [ 'umeta_id', 'user_id', 'meta_key', 'meta_value' ],
	];

	/**
	 * Creates a state preserver on the exchange connection.
	 *
	 * @param Connection  $connection Non-reconnecting SQL session.
	 * @param string|null $charset The character set in which WordPress receives results on this
	 *                             site (charset(), read before a Session sets its own), in which
	 *                             the serialized values are read and written; null for what this
	 *                             session receives now, which is the same outside a Session.
	 */
	public function __construct( private Connection $connection, private ?string $charset = null ) {
	}

	/**
	 * The character set in which WordPress receives the results of its own connection, which
	 * wpdb sets from DB_CHARSET. A Session reads in utf8mb4: on a site in latin1 the server would
	 * turn each byte above 0x7F of a stored value into two, and the lengths that serialize()
	 * wrote would no longer match. Call it on the site's connection outside a Session. Results
	 * that the server does not convert are the stored bytes (binary). The server's utf8 and
	 * utf8mb3 are named utf8mb3: they are read through utf8mb4, which encodes every character of
	 * utf8mb3 alike and whose name raises no deprecation warning, and a value with a character
	 * of four bytes, which the server sends such a connection as a question mark, is one that
	 * WordPress does not read as stored (option()). The one row is asked for with a limit of its
	 * own, which a row limit left on the session does not cut.
	 *
	 * @param Connection $connection The site's connection, outside a Session.
	 * @return string A character set name, utf8mb3 for both of its names, or binary for the stored bytes.
	 * @throws DatabaseFailed If the server reports no row, or a name that is not one.
	 */
	public static function charset( Connection $connection ): string {
		$rows = $connection->rows( 'SELECT @@SESSION.character_set_results AS results LIMIT 1' );
		if ( ! isset( $rows[0] ) || ! array_key_exists( 'results', $rows[0] ) ) {
			throw new DatabaseFailed( 'The database connection of the site did not say in which character set it receives results.' );
		}
		$name = $rows[0]['results'];
		if ( null === $name ) {
			return 'binary';
		}
		if ( 1 !== preg_match( '/\A[a-z0-9_]{1,32}\z/', $name ) ) {
			throw new DatabaseFailed( 'The database connection of the site uses a character set that the restore cannot name.' );
		}
		return 'utf8' === $name ? 'utf8mb3' : $name;
	}

	/**
	 * The character set in which the server converts a value for this site: utf8mb4 for utf8mb3.
	 *
	 * @return string Character set name.
	 */
	private function converted(): string {
		return 'utf8mb3' === $this->charset ? 'utf8mb4' : (string) $this->charset;
	}

	/**
	 * A column's value in the bytes that WordPress receives on this site; binary converts
	 * nothing.
	 *
	 * @param string $column Quoted or plain column name.
	 * @return string SQL expression.
	 */
	private function read( string $column ): string {
		return null === $this->charset ? $column : 'CAST(CONVERT(' . $column . ' USING ' . $this->converted() . ') AS BINARY)';
	}

	/**
	 * A value for a column, given in the bytes that WordPress sends on this site, so that the
	 * server stores it as it stores what WordPress writes.
	 *
	 * @param string $value Bytes.
	 * @return string SQL expression.
	 */
	private function written( string $value ): string {
		return null === $this->charset ? Session::literal( $value ) : 'CONVERT(' . Session::literal( $value ) . ' USING ' . $this->converted() . ')';
	}

	/**
	 * The question marks that the conversion of a column's value into the site's character set
	 * adds, as a column of the read itself (stored_lost): the server gives one in place of each
	 * character that the set lacks, MySQL without a warning, so a value converted with a question
	 * mark more than it has as stored lost a character. In a character set of one byte for each
	 * character the lengths stay as serialize() wrote them, and the readers would take the
	 * changed value; the one statement that reads the value tells. None where the read converts
	 * nothing.
	 *
	 * @param string $column Column name.
	 * @return string SQL of a column for the read's select list, with its leading comma; empty where nothing is converted.
	 */
	private function lost( string $column ): string {
		if ( null === $this->charset ) {
			return '';
		}
		$converted = 'CONVERT(' . $column . ' USING ' . $this->converted() . ')';
		return ',CHAR_LENGTH(' . $converted . ')-CHAR_LENGTH(REPLACE(' . $converted . ",'?',''))-(CHAR_LENGTH(" . $column . ')-CHAR_LENGTH(REPLACE(' . $column . ",'?',''))) AS stored_lost";
	}

	/**
	 * One stored value, as bounded() gives it, in the bytes that WordPress receives on this site,
	 * or false where this site's connection cannot carry it as stored: WordPress receives it with
	 * a question mark for each character that the site's character set lacks, and an exchange
	 * that wrote it back would store the question marks. Such a value holds a character of four
	 * bytes for a connection in utf8mb3, which the read through utf8mb4 shows in its bytes, or one
	 * that MariaDB does not convert into the site's character set and warns about, or one whose
	 * conversion added a question mark (lost()), which MySQL gives without a warning. Until
	 * 2026-12-07 such a value was given as an empty one, which the readers refused with the code
	 * of the value, and MySQL's question marks were read as the value where its lengths still
	 * matched.
	 *
	 * @param string $sql Query of stored_bytes, stored_value and, where the read converts, stored_lost.
	 * @return string|int|false|null Value, its length if too long, false if the site's connection cannot carry it, or null.
	 * @throws DatabaseFailed If the query fails otherwise.
	 */
	private function received( string $sql ): string|int|false|null {
		try {
			$rows = $this->connection->rows( $sql );
		} catch ( DatabaseFailed $refused ) {
			if ( null !== $this->charset && self::LOSSY === ( $refused->context()['warning'] ?? null ) ) {
				return false;
			}
			throw $refused;
		}
		$value = self::bounded( $rows );
		if ( is_string( $value ) && ( '0' !== ( $rows[0]['stored_lost'] ?? '0' ) || ( 'utf8mb3' === $this->charset && 1 === preg_match( '/[\xF0-\xF7]/', $value ) ) ) ) {
			return false;
		}
		return $value;
	}

	/**
	 * A value that a read gave, where the site's connection can carry it.
	 *
	 * @param string|int|false|null $value What option() or capabilities() gave.
	 * @return string|int|null The value, its length if too long, or null.
	 * @throws DatabaseFailed With the code database_charset_lossy if the site's connection cannot carry it (false).
	 */
	public static function carried( string|int|false|null $value ): string|int|null {
		if ( false === $value ) {
			DatabaseFailed::raise( 'A stored WordPress value holds a character that the character set of the site\'s database connection lacks.', [ 'code' => 'database_charset_lossy' ] );
		}
		return $value;
	}

	/**
	 * Binds the approving credential, its database-backed authority and the live list of
	 * active plugins, which the review compared with the other generation, without reading any
	 * password hash or serialized value into PHP. Recheck this under the write barrier in case
	 * another request changed the user or the site after WordPress checked user_can().
	 *
	 * @param string $prefix Validated target prefix.
	 * @param int    $admin Confirmed administrator.
	 * @return string SHA-256 of the SQL-generated row fingerprints.
	 * @throws DatabaseFailed If the administrative identity cannot be verified.
	 */
	public function authority( string $prefix, int $admin ): string {
		if ( $admin < 1 || 1 !== preg_match( '/\A[A-Za-z0-9_]{1,64}\z/', $prefix ) ) {
			throw new DatabaseFailed( 'The current database administrator cannot be identified.' );
		}
		$users   = SqlFormatter::identifier( $prefix . 'users' );
		$options = SqlFormatter::identifier( $prefix . 'options' );
		$meta    = SqlFormatter::identifier( $prefix . 'usermeta' );
		$user    = $this->connection->rows( 'SELECT SHA2(JSON_ARRAY(user_login,user_pass,user_email),256) AS f FROM ' . $users . ' WHERE ID=' . $admin )[0]['f'] ?? null;
		$caps    = $this->connection->rows( 'SELECT SHA2(meta_value,256) AS f FROM ' . $meta . ' WHERE user_id=' . $admin . ' AND meta_key=' . Session::literal( $prefix . 'capabilities' ) . ' ORDER BY umeta_id LIMIT 2' );
		$roles   = $this->connection->rows( 'SELECT SHA2(option_value,256) AS f FROM ' . $options . ' WHERE option_name=' . Session::literal( $prefix . 'user_roles' ) )[0]['f'] ?? '';
		$plugins = $this->connection->rows( 'SELECT SHA2(option_value,256) AS f FROM ' . $options . ' WHERE option_name=' . Session::literal( 'active_plugins' ) )[0]['f'] ?? '';
		if ( ! is_string( $user ) ) {
			DatabaseFailed::raise( 'The approving administrator has no local identity.', [ 'code' => 'database_admin_collision' ] );
		}
		if ( 1 !== count( $caps ) || ! is_string( $caps[0]['f'] ?? null ) ) {
			DatabaseFailed::raise( 'The approving administrator\'s own roles and capabilities are absent or stored more than once.', [ 'code' => 'database_admin_capabilities_unreadable' ] );
		}
		return self::bound( $user, $caps[0]['f'], $roles, $plugins );
	}

	/**
	 * The authority from its parts. Versioned: an authority from before the live list of active
	 * plugins was bound, the SHA-256 of the user's, the roles' and the capabilities' fingerprints
	 * alone, never matches, so an exchange confirmed before that stops.
	 *
	 * @param string $user Fingerprint of the user row.
	 * @param string $capabilities Fingerprint of the account's own roles and capabilities.
	 * @param string $roles Fingerprint of the live role map, empty if it is absent.
	 * @param string $plugins Fingerprint of the live list of active plugins, empty if it is absent.
	 * @return string SHA-256.
	 */
	private static function bound( string $user, string $capabilities, string $roles, string $plugins ): string {
		return hash( 'sha256', 'backups-for-restic-authority/2:' . $user . $roles . $capabilities . $plugins );
	}

	/**
	 * Requires ordinary WordPress layouts in both generations and checks the administrator
	 * has an unambiguous identity. Safe to call before confirmation and under the barrier.
	 *
	 * @param string               $prefix Current site prefix.
	 * @param array<string,string> $targets Logical site table names to verified private tables.
	 * @param int                  $admin Confirmed WordPress user ID.
	 * @throws DatabaseFailed If the site cannot safely preserve its current state.
	 */
	public function check( string $prefix, array $targets, int $admin ): void {
		if ( $admin < 1 || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $prefix ) ) {
			throw new DatabaseFailed( 'Database restore needs an identified site administrator and table prefix.' );
		}
		foreach ( self::TABLES as $suffix ) {
			$source = $prefix . $suffix;
			$target = $targets[ $source ] ?? '';
			if ( 1 !== preg_match( '/\A_?bfr_r_[0-9a-f]{32}_[bt][0-9]+\z/', $target ) || str_starts_with( $target, $prefix ) ) {
				throw new DatabaseFailed( 'The database exchange lacks an owned WordPress state table.' );
			}
			if ( $this->layout( $source, $suffix ) !== $this->layout( $target, $suffix ) ) {
				throw new DatabaseFailed( 'The two WordPress state tables have incompatible columns, collations or keys.' );
			}
		}
		$live = SqlFormatter::identifier( $prefix . 'users' );
		$user = SqlFormatter::identifier( $targets[ $prefix . 'users' ] );
		if ( [] === $this->connection->rows( 'SELECT 1 AS present FROM ' . $live . ' WHERE ID=' . $admin . " AND user_login<>'' AND user_email<>'' AND user_pass<>'' LIMIT 1" ) ) {
			throw new DatabaseFailed( 'The administrator who confirmed this database restore is no longer available.' );
		}
		// Qualify by the actual locked identifiers. Aliases require separately named
		// locks and would undermine the barrier holding these exact table names.
		$collision = $this->connection->rows( 'SELECT 1 AS collision FROM ' . $live . ' JOIN ' . $user . ' ON (' . $user . '.ID=' . $live . '.ID OR ' . $user . '.user_login=' . $live . '.user_login OR ' . $user . '.user_email=' . $live . '.user_email) WHERE ' . $live . '.ID=' . $admin . ' AND (' . $user . '.ID<>' . $live . '.ID OR CAST(' . $user . '.user_login AS BINARY)<>CAST(' . $live . '.user_login AS BINARY) OR CAST(' . $user . '.user_email AS BINARY)<>CAST(' . $live . '.user_email AS BINARY)) LIMIT 1' );
		if ( [] !== $collision ) {
			DatabaseFailed::raise( 'The restored users contain a conflicting ID, login or email for the confirming administrator.', [ 'code' => 'database_admin_collision' ] );
		}
		$options = SqlFormatter::identifier( $prefix . 'options' );
		$meta    = SqlFormatter::identifier( $prefix . 'usermeta' );
		// The running site's role map does not matter here: the exchange discards it.
		$caps = $this->connection->rows( 'SELECT 1 AS present FROM ' . $meta . ' WHERE user_id=' . $admin . ' AND meta_key=' . Session::literal( $prefix . 'capabilities' ) . " AND meta_value<>'' LIMIT 1" );
		if ( [] === $caps ) {
			DatabaseFailed::raise( 'The confirming administrator has no record of their own roles and capabilities to keep.', [ 'code' => 'database_admin_capabilities_unreadable' ] );
		}
		// Never carry state into an incompatible WordPress database schema.
		$target_options = SqlFormatter::identifier( $targets[ $prefix . 'options' ] );
		$matches        = $this->connection->rows( 'SELECT 1 AS same_version FROM ' . $options . ' JOIN ' . $target_options . ' ON ' . $target_options . '.option_name=' . $options . '.option_name AND CAST(' . $target_options . '.option_value AS BINARY)=CAST(' . $options . '.option_value AS BINARY) WHERE ' . $options . ".option_name='db_version' LIMIT 1" );
		if ( [] === $matches ) {
			DatabaseFailed::raise( 'The snapshot and running WordPress database schema versions differ.', [ 'code' => 'database_wordpress_version' ] );
		}
	}

	/**
	 * Compares the effective schema. MySQL SHOW CREATE may spell a column's implicit
	 * CHARACTER SET explicitly after importing the same definition and collation.
	 *
	 * @param string $table Existing permanent table.
	 * @param string $suffix Known WordPress table role.
	 * @return array{columns:list<array<string,string|null>>,indexes:list<array<string,string|null>>} Stable metadata.
	 * @throws DatabaseFailed If a protected table cannot be copied without losing values.
	 */
	private function layout( string $table, string $suffix ): array {
		$name    = SqlFormatter::identifier( $table );
		$columns = $this->connection->rows( 'SHOW FULL COLUMNS FROM ' . $name );
		if ( array_column( $columns, 'Field' ) !== self::COLUMNS[ $suffix ] ) {
			throw new DatabaseFailed( 'The database exchange requires the standard WordPress options and user table columns.' );
		}
		$fields = array_fill_keys( [ 'Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra' ], true );
		foreach ( $columns as &$column ) {
			if ( 1 === preg_match( '/(?:VIRTUAL|STORED|PERSISTENT) GENERATED/', strtoupper( $column['Extra'] ?? '' ) ) ) {
				throw new DatabaseFailed( 'Generated WordPress state columns cannot be preserved safely.' );
			}
			$column = array_intersect_key( $column, $fields );
		}
		unset( $column );
		$fields = array_fill_keys( [ 'Non_unique', 'Key_name', 'Seq_in_index', 'Column_name', 'Collation', 'Sub_part', 'Index_type', 'Visible', 'Expression' ], true );
		$keys   = [];
		foreach ( $this->connection->rows( 'SHOW INDEX FROM ' . $name ) as $index ) {
			$keys[ $index['Key_name'] . ':' . $index['Seq_in_index'] ] = array_intersect_key( $index, $fields );
		}
		ksort( $keys, SORT_STRING );
		return [
			'columns' => $columns,
			'indexes' => array_values( $keys ),
		];
	}

	/**
	 * Reads one option of a generation's options table. A value longer than the limit is not
	 * transferred; its length is returned instead.
	 *
	 * @param string $table Live or verified private options table.
	 * @param string $name Option name.
	 * @param int    $limit Longest value read, in bytes.
	 * @return string|int|false|null Stored value; its length in bytes if longer than the limit; false if the site's connection cannot carry it (received()); null if the table holds no such option or more than one.
	 */
	public function option( string $table, string $name, int $limit ): string|int|false|null {
		$value = $this->read( 'option_value' );
		return $this->received( 'SELECT LENGTH(' . $value . ') AS stored_bytes,IF(LENGTH(' . $value . ')<=' . $limit . ',' . $value . ',NULL) AS stored_value' . $this->lost( 'option_value' ) . ' FROM ' . SqlFormatter::identifier( $table ) . ' WHERE option_name=' . Session::literal( $name ) . ' LIMIT 2' );
	}

	/**
	 * Reads the approving administrator's own roles and capabilities from the live user meta,
	 * which the exchange keeps.
	 *
	 * @param string $prefix Current WordPress table prefix.
	 * @param int    $admin Confirmed WordPress user ID.
	 * @return string|int|false|null Stored value; its length in bytes if longer than RoleMap reads; false if the site's connection cannot carry it (received()); null if absent or stored more than once.
	 */
	public function capabilities( string $prefix, int $admin ): string|int|false|null {
		$value = $this->read( 'meta_value' );
		return $this->received( 'SELECT LENGTH(' . $value . ') AS stored_bytes,IF(LENGTH(' . $value . ')<=' . RoleMap::MAX_OWN_BYTES . ',' . $value . ',NULL) AS stored_value' . $this->lost( 'meta_value' ) . ' FROM ' . SqlFormatter::identifier( $prefix . 'usermeta' ) . ' WHERE user_id=' . $admin . ' AND meta_key=' . Session::literal( $prefix . 'capabilities' ) . ' LIMIT 2' );
	}

	/**
	 * The value of exactly one row, or its length when it was too long to transfer.
	 *
	 * @param list<array<string,string|null>> $rows Rows with stored_bytes and stored_value.
	 * @return string|int|null Value, length, or null for no row, several rows or a NULL value.
	 */
	private static function bounded( array $rows ): string|int|null {
		if ( 1 !== count( $rows ) ) {
			return null;
		}
		$bytes = $rows[0]['stored_bytes'] ?? null;
		return $rows[0]['stored_value'] ?? ( null === $bytes ? null : (int) $bytes );
	}

	/**
	 * The capabilities that the approving administrator would lack once a generation is live:
	 * their own roles and capabilities, which the exchange keeps, under that generation's roles.
	 *
	 * @param string       $prefix Current WordPress table prefix.
	 * @param string       $options Options table of the generation that becomes live.
	 * @param int          $admin Confirmed WordPress user ID.
	 * @param list<string> $required Capabilities that a database restore needs.
	 * @return list<string> Missing capabilities.
	 * @throws DatabaseFailed With the code database_roles_invalid or database_admin_capabilities if a stored value is not one that WordPress writes, database_charset_lossy if the site's connection cannot carry one.
	 */
	public function missing( string $prefix, string $options, int $admin, array $required ): array {
		$roles = RoleMap::parse( self::carried( $this->option( $options, $prefix . 'user_roles', RoleMap::MAX_BYTES ) ) );
		return $roles->missing( RoleMap::own( self::carried( $this->capabilities( $prefix, $admin ) ) ), $required );
	}

	/**
	 * Adds this plugin at the end of the list of active plugins in a private options table, if
	 * the list lacks it, leaves out the other copies of this plugin that the review found in it,
	 * and commits. The caller holds a write lock on that one private table and has verified its
	 * identity; the live tables stay unlocked. A list that the entry would take beyond what
	 * PluginList reads is left as it is, so that nothing is written that the exchange could not
	 * read back. So is a list that names a copy that the review did not find: one whose file
	 * appeared since, or whose header changed, was not reviewed. A reviewed copy that the list
	 * no longer names, as after an earlier activation of the same job, is no change.
	 *
	 * @param string                              $table Verified private options table.
	 * @param Continuity                          $continuity This plugin's path, null where WordPress loads it otherwise, and the reviewed copies.
	 * @param \Closure(list<string>):list<string> $copies The entries of a list that name another copy of this plugin now.
	 * @return bool Whether the list was written.
	 * @throws DatabaseFailed With the code database_plugins_invalid if the list is not one that WordPress writes, database_plugins_too_large if it is or would become longer than PluginList reads, database_charset_lossy if the site's connection cannot carry it, database_exchange_changed if it names a copy that the review did not find; without one if the write fails.
	 */
	public function activate( string $table, Continuity $continuity, \Closure $copies ): bool {
		$list = PluginList::parse( self::carried( $this->option( $table, 'active_plugins', PluginList::MAX_BYTES ) ) );
		// Each reviewed copy may be listed or not: an earlier activation of the same job left them
		// out already, and a retry of the exchange activates again.
		if ( [] !== array_diff( $copies( $list->entries ), $continuity->copies ) ) {
			DatabaseFailed::raise( 'The list of active plugins of the generation that the exchange brings live names a copy of this plugin that the review did not find.', [ 'code' => 'database_exchange_changed' ] );
		}
		$target = $list->except( $continuity->copies );
		$target = null === $continuity->plugin ? $target : $target->with( $continuity->plugin );
		if ( $target->entries === $list->entries ) {
			return false;
		}
		$changed = $this->connection->execute( 'UPDATE ' . SqlFormatter::identifier( $table ) . ' SET option_value=' . $this->written( $target->stored() ) . ' WHERE option_name=' . Session::literal( 'active_plugins' ) );
		if ( 1 !== $changed ) {
			throw new DatabaseFailed( 'This plugin could not be added to the active plugins of the private generation.' );
		}
		$this->connection->execute( 'COMMIT' );
		return true;
	}

	/**
	 * Refreshes state inside the caller's transaction. Copy named fields verbatim, allocate
	 * fresh option/meta row IDs, and preserve the administrator's primary user ID. The roles,
	 * the active plugins and the scheduled events of the generation that becomes live stay.
	 * Under its roles the approving administrator must keep every capability that a database
	 * restore needs, and its list of active plugins must hold this plugin and no other copy of
	 * it: neither one that the review found nor one that the list names now, as where the
	 * folder of an entry received this plugin's header after the review.
	 *
	 * @param string                              $prefix Current WordPress table prefix.
	 * @param array<string,string>                $targets Logical names mapped to private destination tables.
	 * @param int                                 $admin Confirmed WordPress user ID.
	 * @param Continuity                          $continuity Capabilities the administrator keeps and this plugin's path.
	 * @param \Closure(list<string>):list<string> $copies The entries of a list that name another copy of this plugin now.
	 * @throws DatabaseFailed If a required source row is missing, the generation would leave the administrator or this plugin without what they need, or the whole copy fails.
	 */
	public function copy( string $prefix, array $targets, int $admin, Continuity $continuity, \Closure $copies ): void {
		$this->check( $prefix, $targets, $admin );
		$target = $targets[ $prefix . 'options' ];
		if ( [] !== $this->missing( $prefix, $target, $admin, $continuity->capabilities ) ) {
			DatabaseFailed::raise( 'Under the roles of the generation that the exchange brings live, the approving administrator would lack a capability that a database restore needs.', [ 'code' => 'database_admin_capabilities' ] );
		}
		$plugins = PluginList::parse( self::carried( $this->option( $target, 'active_plugins', PluginList::MAX_BYTES ) ) );
		if ( null !== $continuity->plugin && ! $plugins->has( $continuity->plugin ) ) {
			DatabaseFailed::raise( 'The active plugins of the generation that the exchange brings live lack this plugin.', [ 'code' => 'database_plugins_invalid' ] );
		}
		if ( [] !== array_filter( $continuity->copies, $plugins->has( ... ) ) || [] !== $copies( $plugins->entries ) ) {
			DatabaseFailed::raise( 'The active plugins of the generation that the exchange brings live name another copy of this plugin.', [ 'code' => 'database_plugins_invalid' ] );
		}
		$names   = array_map( Session::literal( ... ), self::OPTIONS );
		$options = 'option_name IN (' . implode( ',', $names ) . ')';
		foreach ( self::PLUGIN_OPTIONS as $namespace ) {
			$options .= ' OR CAST(LEFT(option_name,' . strlen( $namespace ) . ') AS BINARY)=' . Session::literal( $namespace );
		}
		$this->replace( $prefix . 'options', $target, [ 'option_name', 'option_value', 'autoload' ], $options );
		$this->replace( $prefix . 'users', $targets[ $prefix . 'users' ], self::COLUMNS['users'], 'ID=' . $admin );
		$this->replace( $prefix . 'usermeta', $targets[ $prefix . 'usermeta' ], [ 'user_id', 'meta_key', 'meta_value' ], 'user_id=' . $admin );
	}

	/**
	 * Replaces a bounded set of protected rows without serializing them in application code.
	 *
	 * @param string       $source Live table.
	 * @param string       $target Verified private table.
	 * @param list<string> $columns Explicit ordinary columns.
	 * @param string       $where Generated selector.
	 * @throws DatabaseFailed If a protected row set exceeds the budget or did not copy fully.
	 */
	private function replace( string $source, string $target, array $columns, string $where ): void {
		$source = SqlFormatter::identifier( $source );
		$target = SqlFormatter::identifier( $target );
		$fields = implode( ',', array_map( SqlFormatter::identifier( ... ), $columns ) );
		$count  = 0;
		foreach ( [ $target, $source ] as $table ) {
			$found = $this->connection->rows( 'SELECT COUNT(*) AS n FROM (SELECT 1 FROM ' . $table . ' WHERE ' . $where . ' LIMIT 4097) protected_rows' )[0]['n'] ?? '';
			if ( ! ctype_digit( $found ) || (int) $found > 4096 ) {
				throw new DatabaseFailed( 'The protected WordPress rows exceed the database exchange budget.' );
			}
			$count = (int) $found;
		}
		$this->connection->execute( 'DELETE FROM ' . $target . ' WHERE ' . $where );
		$inserted = $this->connection->execute( 'INSERT INTO ' . $target . ' (' . $fields . ') SELECT ' . $fields . ' FROM ' . $source . ' WHERE ' . $where );
		if ( $inserted !== $count ) {
			throw new DatabaseFailed( 'The protected WordPress state was not copied completely.' );
		}
	}
}
