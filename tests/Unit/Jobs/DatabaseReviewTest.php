<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs;

use BackupsForRestic\Database\Restore\Connection;
use BackupsForRestic\Database\Restore\PluginList;
use BackupsForRestic\Database\Restore\RoleMap;
use BackupsForRestic\Jobs\Apply\DatabaseReview;
use BackupsForRestic\Jobs\Apply\ExchangeSite;
use BackupsForRestic\Jobs\Job;
use BackupsForRestic\Jobs\JobStore;
use BackupsForRestic\Restore\Staging;
use BackupsForRestic\Support\Redactor;
use BackupsForRestic\Tests\Support\FixedRandom;
use BackupsForRestic\Tests\Support\ActivePlugins;
use BackupsForRestic\Tests\Support\FrozenClock;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\Tests\Support\WordPressRoles;
use PHPUnit\Framework\TestCase;

/**
 * What a database review tells the administrator before they confirm: what the exchange keeps
 * from the running site, that roles, active plugins and scheduled events come from the other
 * generation, how the two differ, and whether the administrator keeps what a restore needs.
 */
final class DatabaseReviewTest extends TestCase {

	private const string OWN = 'backups-for-restic/backups-for-restic.php';

	/** The default backup capability and the four that a database restore adds, as WordPress names them. */
	private const array ASKED = [ 'manage_options', ...WordPressRoles::DATABASE ];

	/** The same, each once: manage_options is the default backup capability as well. */
	private const array REQUIRED = WordPressRoles::DATABASE;

	private string $directory;

	/** @var list<string> Plugin paths whose file the review looked for. */
	private array $looked = [];

	protected function setUp(): void {
		$this->directory = TempDir::create( 'database-review' );
	}

	protected function tearDown(): void {
		TempDir::remove( $this->directory );
	}

	/**
	 * A reviewer whose site has the given files of plugins.
	 *
	 * @param list<string> $files Plugin paths whose file exists.
	 * @param list<string> $capabilities Capabilities that a restore needs.
	 */
	private function reviewer( array $files = [], array $capabilities = self::ASKED, ?string $plugin = self::OWN, ?\Closure $copy = null ): DatabaseReview {
		$jobs = new JobStore( $this->directory . '/jobs', new Redactor(), new FixedRandom() );
		return new DatabaseReview(
			$jobs,
			new Staging( $this->directory . '/restores', $jobs, new FrozenClock() ),
			24,
			'wp_',
			new ExchangeSite(
				$plugin,
				static fn (): array => $capabilities,
				function ( string $path ) use ( $files ): bool {
					$this->looked[] = $path;
					return in_array( $path, $files, true );
				},
				$copy ?? static fn ( string $path ): bool => false,
				static fn ( string $job ): bool => false,
				static fn ( Job $job ): ?bool => null,
				static fn ( Job $job, bool $requests ): ?string => null,
				static fn ( Job $job, string $key ): bool => false,
				static fn ( ?string $key, float $since ): bool => true
			)
		);
	}

	/**
	 * The live site's options and the approving administrator's own capabilities, read as
	 * WordPressState reads them on a site whose connection receives its results in utf8mb4: a
	 * value longer than the bound as its length, and a value named in $lossy with a question
	 * mark that the conversion into the site's character set added.
	 *
	 * @param array<string,string>     $options Stored option values by name.
	 * @param string|list<string>|null $own The administrator's record of capabilities; a list for several records.
	 * @param list<string>             $lossy Names of options, or wp_capabilities for the record, whose value the site's connection cannot carry.
	 */
	private static function site( array $options, string|array|null $own, array $lossy = [] ): Connection {
		return new class( $options, $own, $lossy ) implements Connection {
			/**
			 * @param array<string,string>     $options
			 * @param string|list<string>|null $own
			 * @param list<string>             $lossy
			 */
			public function __construct( private array $options, private string|array|null $own, private array $lossy ) {}

			public function rows( string $sql ): array {
				if ( 'SELECT @@SESSION.character_set_results AS results LIMIT 1' === $sql ) {
					return [ [ 'results' => 'utf8mb4' ] ];
				}
				if ( 1 === preg_match( self::read( 'option_value', '`wp_options` WHERE option_name' ), $sql, $match ) ) {
					$name = (string) hex2bin( $match[2] );
					return array_key_exists( $name, $this->options ) ? [ $this->bounded( $name, $this->options[ $name ], (int) $match[1] ) ] : [];
				}
				if ( 1 === preg_match( self::read( 'meta_value', '`wp_usermeta` WHERE user_id=1 AND meta_key' ), $sql, $match ) ) {
					TestCase::assertSame( 'wp_capabilities', hex2bin( $match[2] ) );
					$records = is_array( $this->own ) ? $this->own : ( null === $this->own ? [] : [ $this->own ] );
					return array_map( fn ( string $value ): array => $this->bounded( 'wp_capabilities', $value, (int) $match[1] ), array_slice( $records, 0, 2 ) );
				}
				throw new \LogicException( 'Unexpected query: ' . $sql );
			}

			/**
			 * The read of one stored value, as WordPressState asks for it where the site receives
			 * its results in utf8mb4: the bytes of the value as converted, bounded, and the
			 * question marks that the conversion added. The first group is the bound, the second
			 * the name.
			 */
			private static function read( string $column, string $where ): string {
				$converted = 'CONVERT(' . $column . ' USING utf8mb4)';
				$value     = 'CAST(' . $converted . ' AS BINARY)';
				$lost      = 'CHAR_LENGTH(' . $converted . ')-CHAR_LENGTH(REPLACE(' . $converted . ",'?',''))-(CHAR_LENGTH(" . $column . ')-CHAR_LENGTH(REPLACE(' . $column . ",'?','')))";
				return '/\A' . preg_quote( 'SELECT LENGTH(' . $value . ') AS stored_bytes,IF(LENGTH(' . $value . ')<=', '/' ) . '(\d+)' . preg_quote( ',' . $value . ',NULL) AS stored_value,' . $lost . ' AS stored_lost FROM ' . $where . '=0x', '/' ) . '([0-9a-f]+) LIMIT 2\z/';
			}

			/** @return array{stored_bytes:string,stored_value:string|null,stored_lost:string} */
			private function bounded( string $name, string $value, int $limit ): array {
				return [
					'stored_bytes' => (string) strlen( $value ),
					'stored_value' => strlen( $value ) <= $limit ? $value : null,
					'stored_lost'  => in_array( $name, $this->lossy, true ) ? '1' : '0',
				];
			}

			public function execute( string $sql ): int {
				throw new \LogicException( 'A review changes nothing: ' . $sql );
			}
		};
	}

	/**
	 * A live site with the given roles and plugins and an administrator account.
	 *
	 * @param array<array-key,mixed> $roles Role map.
	 * @param list<string>           $plugins Active plugins.
	 * @param array<array-key,mixed> $own The administrator's own roles and capabilities.
	 */
	private static function live( array $roles, array $plugins, array $own = [ 'administrator' => true ] ): Connection {
		return self::site(
			[
				'wp_user_roles'  => serialize( $roles ),
				'active_plugins' => serialize( $plugins ),
			],
			serialize( $own )
		);
	}

	public function test_names_what_the_exchange_keeps_and_what_comes_with_the_other_generation(): void {
		$facts = $this->reviewer()->state( self::live( WordPressRoles::defaults(), [ self::OWN ] ), 1, serialize( WordPressRoles::defaults() ), serialize( [ self::OWN ] ) );
		self::assertSame( [], $facts['blockers'] );
		self::assertSame( self::REQUIRED, $facts['capabilities'] );
		self::assertSame( DatabaseReview::blank( self::OWN ), $facts['state'] );
		self::assertSame( [ 'site_address', 'database_version', 'cron_lock', 'plugin_data', 'administrator' ], $facts['state']['kept'] );
		self::assertSame( [ 'roles', 'active_plugins', 'scheduled_events' ], $facts['state']['restored'] );
		self::assertSame( [], $this->looked );
	}

	public function test_shows_the_capabilities_and_plugins_that_the_backup_takes_away_and_brings(): void {
		// The finding: after the backup, the subscriber role gained two capabilities and a plugin was activated.
		$live  = self::live( WordPressRoles::with( 'subscriber', [ 'manage_options', 'edit_users' ] ), [ self::OWN, 'activated-later/plugin.php' ] );
		$facts = $this->reviewer( [ 'activated-later/plugin.php' ] )->state( $live, 1, serialize( WordPressRoles::defaults() ), serialize( [ 'akismet/akismet.php', self::OWN ] ) );
		self::assertSame( [], $facts['blockers'] );
		self::assertSame(
			[
				'entries'  => [
					[
						'role'            => 'subscriber',
						'change'          => 'changed',
						'added'           => [
							'entries' => [],
							'more'    => 0,
						],
						'removed'         => [
							'entries' => [ 'edit_users', 'manage_options' ],
							'more'    => 0,
						],
						'denials_added'   => [
							'entries' => [],
							'more'    => 0,
						],
						'denials_removed' => [
							'entries' => [],
							'more'    => 0,
						],
					],
				],
				'more'     => 0,
				'readable' => true,
			],
			$facts['state']['roles']
		);
		self::assertSame(
			[
				'deactivated' => [
					'entries' => [
						[
							'plugin' => 'activated-later/plugin.php',
							'file'   => true,
						],
					],
					'more'    => 0,
				],
				'activated'   => [
					'entries' => [
						[
							'plugin' => 'akismet/akismet.php',
							'file'   => false,
						],
					],
					'more'    => 0,
				],
				'copies'      => [
					'entries' => [],
					'more'    => 0,
				],
				'readable'    => true,
			],
			$facts['state']['plugins']
		);
		self::assertSame(
			[
				'entry' => self::OWN,
				'added' => false,
			],
			$facts['state']['plugin']
		);
	}

	public function test_this_plugin_is_added_when_the_backup_lacks_it_and_is_not_listed_as_a_change(): void {
		$facts = $this->reviewer()->state( self::live( WordPressRoles::defaults(), [ self::OWN ] ), 1, serialize( WordPressRoles::defaults() ), serialize( [] ) );
		self::assertSame( [], $facts['blockers'] );
		self::assertTrue( $facts['state']['plugin']['added'] );
		self::assertSame( [], $facts['state']['plugins']['deactivated']['entries'] );
		self::assertSame( [], $facts['state']['plugins']['activated']['entries'] );
		// Loaded by other means: nothing is added, and the backup's list is taken as it is.
		$other = $this->reviewer( plugin: null )->state( self::live( WordPressRoles::defaults(), [ self::OWN ] ), 1, serialize( WordPressRoles::defaults() ), serialize( [] ) );
		self::assertSame(
			[
				'entry' => null,
				'added' => false,
			],
			$other['state']['plugin']
		);
		self::assertSame( self::OWN, $other['state']['plugins']['deactivated']['entries'][0]['plugin'] );
	}

	public function test_a_list_that_this_plugin_would_take_beyond_the_bound_is_refused_as_too_large(): void {
		// Just below the bound: the exchange could not read the list back with this plugin's entry.
		$list  = serialize( ActivePlugins::of_length( PluginList::MAX_BYTES - 8 ) );
		$facts = $this->reviewer()->state( self::live( WordPressRoles::defaults(), [ self::OWN ] ), 1, serialize( WordPressRoles::defaults() ), $list );
		self::assertSame( [ 'database_plugins_too_large' ], $facts['blockers'] );
		self::assertTrue( $facts['state']['plugin']['added'] );
		self::assertSame( DatabaseReview::blank( self::OWN )['plugins'], $facts['state']['plugins'] );
		self::assertSame( [], $this->looked );
	}

	public function test_each_list_shows_fifty_entries_and_counts_the_rest(): void {
		$live    = array_map( static fn ( int $i ): string => sprintf( 'live-%03d/plugin.php', $i ), range( 1, 120 ) );
		$backup  = array_map( static fn ( int $i ): string => sprintf( 'backup-%03d/plugin.php', $i ), range( 1, 51 ) );
		$roles   = WordPressRoles::defaults();
		$changed = $roles;
		foreach ( range( 1, 55 ) as $i ) {
			$changed[ sprintf( 'role-%02d', $i ) ] = [
				'name'         => 'Role',
				'capabilities' => array_fill_keys( array_map( static fn ( int $c ): string => sprintf( 'cap-%02d', $c ), range( 1, 60 ) ), true ),
			];
		}
		$facts = $this->reviewer()->state( self::live( $roles, [ self::OWN, ...$live ] ), 1, serialize( $changed ), serialize( [ self::OWN, ...$backup ] ) );
		self::assertSame( DatabaseReview::LIST_LIMIT, count( $facts['state']['plugins']['deactivated']['entries'] ) );
		self::assertSame( 70, $facts['state']['plugins']['deactivated']['more'] );
		self::assertSame( 'live-001/plugin.php', $facts['state']['plugins']['deactivated']['entries'][0]['plugin'] );
		self::assertSame( 'live-050/plugin.php', $facts['state']['plugins']['deactivated']['entries'][49]['plugin'] );
		self::assertSame( 1, $facts['state']['plugins']['activated']['more'] );
		self::assertCount( 50, $facts['state']['roles']['entries'] );
		self::assertSame( 5, $facts['state']['roles']['more'] );
		$first = $facts['state']['roles']['entries'][0];
		self::assertSame( [ 'role-01', 'added' ], [ $first['role'], $first['change'] ] );
		self::assertSame( 50, count( $first['added']['entries'] ) );
		self::assertSame( 10, $first['added']['more'] );
		// Only the plugins that the review shows are looked for on the site.
		self::assertCount( 100, $this->looked );
	}

	public function test_an_administrator_whom_the_backup_roles_leave_without_a_needed_capability_is_refused(): void {
		$roles = WordPressRoles::defaults() + [
			'site_owner' => [
				'name'         => 'Site owner',
				'capabilities' => array_fill_keys( self::REQUIRED, true ),
			],
		];
		$facts = $this->reviewer()->state( self::live( $roles, [ self::OWN ], [ 'site_owner' => true ] ), 1, serialize( WordPressRoles::defaults() ), serialize( [ self::OWN ] ) );
		self::assertSame( [ 'database_admin_capabilities' ], $facts['blockers'] );
		self::assertSame( [ 'manage_options', 'edit_users', 'promote_users', 'update_core' ], $facts['state']['missing_capabilities'] );
		self::assertSame( 'site_owner', $facts['state']['roles']['entries'][0]['role'] );
		self::assertSame( 'removed', $facts['state']['roles']['entries'][0]['change'] );
		// An editor whose own list grants the rest is enough; one capability short is not.
		$editor = $this->reviewer()->state(
			self::live(
				$roles,
				[ self::OWN ],
				[
					'editor'         => true,
					'manage_options' => true,
					'edit_users'     => true,
					'promote_users'  => true,
				]
			),
			1,
			serialize( WordPressRoles::defaults() ),
			serialize( [ self::OWN ] )
		);
		self::assertSame( [ 'update_core' ], $editor['state']['missing_capabilities'] );
		$backup = $this->reviewer( capabilities: [ 'backups' ] )->state( self::live( $roles, [ self::OWN ] ), 1, serialize( WordPressRoles::defaults() ), serialize( [ self::OWN ] ) );
		self::assertSame( [ 'backups' ], $backup['state']['missing_capabilities'] );
	}

	public function test_values_of_the_generation_that_becomes_live_are_refused_with_codes_that_name_them(): void {
		$live  = self::live( WordPressRoles::defaults(), [ self::OWN ] );
		$roles = serialize( WordPressRoles::defaults() );
		$list  = serialize( [ self::OWN ] );
		$cases = [
			'roles not as WordPress writes them' => [ 'O:8:"stdClass":0:{}', $list, [ 'database_roles_invalid' ] ],
			'roles longer than the bound'        => [ RoleMap::MAX_BYTES + 1, $list, [ 'database_roles_too_large' ] ],
			'plugins not as WordPress writes'    => [ $roles, serialize( [ 'k' => self::OWN ] ), [ 'database_plugins_invalid' ] ],
			'plugins longer than the bound'      => [ $roles, PluginList::MAX_BYTES + 1, [ 'database_plugins_too_large' ] ],
			'both absent'                        => [ null, null, [ 'database_roles_invalid', 'database_plugins_invalid' ] ],
		];
		foreach ( $cases as $case => [ $next_roles, $next_plugins, $blockers ] ) {
			$facts = $this->reviewer()->state( $live, 1, $next_roles, $next_plugins );
			self::assertSame( $blockers, $facts['blockers'], $case );
			self::assertSame( [], $facts['state']['missing_capabilities'], $case );
			self::assertTrue( $facts['state']['roles']['readable'], $case );
			self::assertTrue( $facts['state']['plugins']['readable'], $case );
		}
	}

	public function test_the_running_sites_roles_and_plugins_that_cannot_be_read_are_not_compared_and_do_not_block(): void {
		// Forms that WordPress reads and honours, but the strict reader refuses: the exchange discards
		// these values, so they are only not compared. The values of the backup are all listed.
		$extra                = WordPressRoles::with( 'subscriber', [ 'manage_options' ] );
		$extra['subscriber'] += [ 'note' => 'x' ];
		$float                = WordPressRoles::defaults();
		$float['subscriber']['capabilities']['manage_options'] = 1.0;
		$control = WordPressRoles::with( 'subscriber', [ "promote_users\t" ] );
		$plugins = serialize( [ self::OWN, 'later/later.php' ] );
		$roles   = [
			'an extra field in a role' => serialize( $extra ),
			'a float grant'            => serialize( $float ),
			'a control character'      => serialize( $control ),
			'a role map over 1 MiB'    => serialize( WordPressRoles::defaults() ) . str_repeat( ' ', RoleMap::MAX_BYTES ),
		];
		$backup  = [
			'reader' => [
				'name'         => 'Reader',
				'capabilities' => [
					'read'       => true,
					'edit_posts' => false,
				],
			],
		] + WordPressRoles::defaults();
		foreach ( $roles as $case => $stored ) {
			$site  = self::site(
				[
					'wp_user_roles'  => $stored,
					'active_plugins' => $plugins,
				],
				serialize( [ 'administrator' => true ] )
			);
			$facts = $this->reviewer()->state( $site, 1, serialize( $backup ), serialize( [ self::OWN ] ) );
			self::assertSame( [], $facts['blockers'], $case );
			self::assertFalse( $facts['state']['roles']['readable'], $case );
			self::assertTrue( $facts['state']['plugins']['readable'], $case );
			self::assertSame( [ 'administrator', 'author', 'contributor', 'editor', 'reader', 'subscriber' ], array_column( $facts['state']['roles']['entries'], 'role' ), $case );
			self::assertSame( [ 'added' ], array_values( array_unique( array_column( $facts['state']['roles']['entries'], 'change' ) ) ), $case );
			self::assertSame( [ 'edit_posts' ], $facts['state']['roles']['entries'][4]['denials_added']['entries'], $case );
		}
		$site  = self::site( [ 'active_plugins' => $plugins ], serialize( [ 'administrator' => true ] ) );
		$facts = $this->reviewer()->state( $site, 1, serialize( $backup ), serialize( [ self::OWN ] ) );
		self::assertSame( [], $facts['blockers'], 'A running site without a role map.' );
		self::assertFalse( $facts['state']['roles']['readable'] );
		$lists = [
			'a named entry'       => serialize( [ 'k' => self::OWN ] ),
			'a repeated entry'    => serialize( [ self::OWN, 'later/later.php', self::OWN ] ),
			'a list over 256 KiB' => serialize( [ self::OWN ] ) . str_repeat( ' ', PluginList::MAX_BYTES ),
			'no list at all'      => null,
		];
		foreach ( $lists as $case => $stored ) {
			$options = [ 'wp_user_roles' => serialize( WordPressRoles::defaults() ) ] + ( null === $stored ? [] : [ 'active_plugins' => $stored ] );
			$facts   = $this->reviewer( [ 'b/b.php' ] )->state( self::site( $options, serialize( [ 'administrator' => true ] ) ), 1, serialize( WordPressRoles::defaults() ), serialize( [ 'b/b.php', 'a/a.php' ] ) );
			self::assertSame( [], $facts['blockers'], $case );
			self::assertFalse( $facts['state']['plugins']['readable'], $case );
			self::assertTrue( $facts['state']['roles']['readable'], $case );
			self::assertSame( [], $facts['state']['plugins']['deactivated']['entries'], $case );
			self::assertSame(
				[
					[
						'plugin' => 'b/b.php',
						'file'   => true,
					],
					[
						'plugin' => 'a/a.php',
						'file'   => false,
					],
				],
				$facts['state']['plugins']['activated']['entries'],
				$case
			);
			self::assertTrue( $facts['state']['plugin']['added'], $case );
		}
	}

	public function test_an_unreadable_record_of_the_administrators_capabilities_is_named_not_evaluated(): void {
		$records = [
			'absent'              => null,
			'stored twice'        => [ serialize( [ 'administrator' => true ] ), serialize( [ 'administrator' => true ] ) ],
			'not serialized'      => 'administrator',
			'longer than 64 KiB'  => serialize( [ 'administrator' => true ] ) . str_repeat( ' ', RoleMap::MAX_OWN_BYTES ),
			'not a list of names' => serialize( [ 'administrator' => [ true ] ] ),
		];
		$options = [
			'wp_user_roles'  => serialize( WordPressRoles::defaults() ),
			'active_plugins' => serialize( [ self::OWN ] ),
		];
		foreach ( $records as $case => $own ) {
			$facts = $this->reviewer()->state( self::site( $options, $own ), 1, serialize( WordPressRoles::defaults() ), serialize( [ self::OWN ] ) );
			self::assertSame( [ 'database_admin_capabilities_unreadable' ], $facts['blockers'], $case );
			self::assertSame( [], $facts['state']['missing_capabilities'], $case . ': nothing was evaluated.' );
		}
	}

	public function test_values_of_the_running_site_that_its_connection_cannot_carry_refuse_the_own_record_and_are_not_compared(): void {
		// The exchange reads the administrator's own record again under the write barrier,
		// converted into the site's character set, and refuses one with a character that the
		// set lacks. The review reads it the same way and refuses it before the confirmation.
		// The running site's role map and list, which the exchange discards, are not compared.
		$options = [
			'wp_user_roles'  => serialize( WordPressRoles::defaults() ),
			'active_plugins' => serialize( [ self::OWN ] ),
		];
		$own     = serialize( [ 'administrator' => true ] );
		$roles   = serialize( WordPressRoles::defaults() );
		$plugins = serialize( [ self::OWN ] );
		$facts   = $this->reviewer()->state( self::site( $options, $own, [ 'wp_capabilities' ] ), 1, $roles, $plugins );
		self::assertSame( [ 'database_charset_lossy' ], $facts['blockers'] );
		self::assertSame( [], $facts['state']['missing_capabilities'], 'Nothing was evaluated.' );
		self::assertTrue( $facts['state']['roles']['readable'] );
		self::assertTrue( $facts['state']['plugins']['readable'] );
		$facts = $this->reviewer()->state( self::site( $options, $own, [ 'wp_user_roles' ] ), 1, $roles, $plugins );
		self::assertSame( [], $facts['blockers'] );
		self::assertFalse( $facts['state']['roles']['readable'] );
		self::assertTrue( $facts['state']['plugins']['readable'] );
		$facts = $this->reviewer()->state( self::site( $options, $own, [ 'active_plugins' ] ), 1, $roles, $plugins );
		self::assertSame( [], $facts['blockers'] );
		self::assertTrue( $facts['state']['roles']['readable'] );
		self::assertFalse( $facts['state']['plugins']['readable'] );
	}

	public function test_a_capability_without_a_valid_name_refuses_the_account(): void {
		$facts = $this->reviewer( capabilities: [ '' ] )->state( self::live( WordPressRoles::defaults(), [ self::OWN ] ), 1, serialize( WordPressRoles::defaults() ), serialize( [ self::OWN ] ) );
		self::assertSame( [ 'database_account' ], $facts['blockers'] );
		self::assertSame( [], $facts['capabilities'] );
		self::assertSame( [], $facts['copies'] );
		self::assertSame( [ 'state', 'blockers', 'capabilities', 'copies' ], array_keys( $facts ) );
	}

	public function test_the_digest_covers_the_facts_and_no_review_from_before_them_matches(): void {
		$state   = DatabaseReview::blank( self::OWN );
		$entries = [
			[
				'table'  => 'wp_posts',
				'action' => 'replace',
			],
		];
		$review  = DatabaseReview::summary( 'restore', 1, $entries, [], [], [ 'apply', 'binding' ], $state );
		self::assertTrue( $review['applicable'] );
		self::assertSame( $state['kept'], $review['kept'] );
		self::assertSame( $state['plugins'], $review['plugins'] );
		self::assertArrayNotHasKey( 'preserve_admin', $review );
		self::assertSame( $review['digest'], DatabaseReview::summary( 'restore', 1, $entries, [], [], [ 'apply', 'binding' ], $state )['digest'] );
		// The digest that the review had before it covered roles and plugins, and the one before it
		// covered the other copies of this plugin.
		self::assertNotSame( hash( 'sha256', json_encode( [ 1, 'restore', 1, $entries, [], [], [ 'apply', 'binding' ] ], JSON_THROW_ON_ERROR ) ), $review['digest'] );
		self::assertNotSame( DatabaseReview::digest( 2, [ 'restore', 1, $entries, [], [], [ 'apply', 'binding' ], $state ] ), $review['digest'] );
		$changed                                        = $state;
		$changed['plugins']['deactivated']['entries'][] = [
			'plugin' => 'activated-later/plugin.php',
			'file'   => true,
		];
		$file = $changed;
		$file['plugins']['deactivated']['entries'][0]['file'] = false;
		$added                           = $state;
		$added['plugin']['added']        = true;
		$more                            = $state;
		$more['roles']['more']           = 1;
		$unread                          = $state;
		$unread['roles']['readable']     = false;
		$unlisted                        = $state;
		$unlisted['plugins']['readable'] = false;
		foreach ( [ $changed, $file, $added, $more, $unread, $unlisted ] as $other ) {
			self::assertNotSame( $review['digest'], DatabaseReview::summary( 'restore', 1, $entries, [], [], [ 'apply', 'binding' ], $other )['digest'] );
		}
		// The same capability in each of the four lists of a role is another review.
		$none    = [
			'entries' => [],
			'more'    => 0,
		];
		$lists   = [ 'added', 'removed', 'denials_added', 'denials_removed' ];
		$digests = [];
		foreach ( $lists as $list ) {
			$role                       = [
				'role'   => 'editor',
				'change' => 'changed',
			] + array_fill_keys( $lists, $none );
			$role[ $list ]['entries']   = [ 'update_core' ];
			$listed                     = $state;
			$listed['roles']['entries'] = [ $role ];
			$digests[ $list ]           = DatabaseReview::summary( 'restore', 1, $entries, [], [], [ 'apply', 'binding' ], $listed )['digest'];
		}
		self::assertCount( 4, array_unique( $digests ) );
		self::assertNotContains( $review['digest'], $digests );
		$refused = DatabaseReview::summary( 'restore', 1, $entries, [ 'database_admin_capabilities' ], [], [ 'apply', 'binding' ], $state );
		self::assertFalse( $refused['applicable'] );
	}

	public function test_the_digest_that_the_review_of_a_discard_shares_keeps_the_bytes_of_the_exchange_review(): void {
		$state   = DatabaseReview::blank( self::OWN );
		$entries = [
			[
				'table'  => 'wp_posts',
				'action' => 'replace',
			],
		];
		$review  = DatabaseReview::summary( 'restore', 1, $entries, [ 'wordpress_tables', 'database_account' ], [ 'TRIGGER', 'ALTER' ], [ 'undo', 'binding' ], $state );
		// The bytes that summary() hashed before DatabaseReview::digest() existed, at version 3:
		// blockers and privileges sorted.
		$facts = [ 'restore', 1, $entries, [ 'database_account', 'wordpress_tables' ], [ 'ALTER', 'TRIGGER' ], [ 'undo', 'binding' ], $state ];
		self::assertSame( hash( 'sha256', json_encode( [ 3, ...$facts ], JSON_THROW_ON_ERROR ) ), $review['digest'] );
		self::assertSame( $review['digest'], DatabaseReview::digest( 3, $facts ) );
		self::assertNotSame( $review['digest'], DatabaseReview::digest( 2, $facts ), 'The version is part of the digest.' );
	}

	public function test_facts_with_bytes_that_are_not_utf8_have_a_digest_and_encodable_facts_keep_theirs(): void {
		// A connection in latin1 reports the name of a database or a table as such bytes.
		$entry  = [
			'table'  => "wp_m\xF6bel",
			'action' => 'keep',
		];
		$latin1 = [ 'restore', 1, [ $entry ], [], [], [ 'apply', [ 'database' => "m\xF6bel" ] ], [] ];
		$digest = DatabaseReview::digest( 2, $latin1 );
		// The form that such facts are hashed in, spelled out: a change to it would change the digest of every such review.
		self::assertSame( hash( 'sha256', '["2:hex","726573746f7265",1,[{"h7461626c65":"77705f6df662656c","h616374696f6e":"6b656570"}],[],[],["6170706c79",{"h6461746162617365":"6df662656c"}],[]]' ), $digest );
		self::assertSame( $digest, DatabaseReview::digest( 2, $latin1 ) );
		$other                   = $latin1;
		$other[5][1]['database'] = "m\xF7bel";
		$replaced                = $latin1;
		$replaced[5][1]          = [ 'database' => "m\u{FFFD}bel" ];
		$replaced[2][0]['table'] = "wp_m\u{FFFD}bel";
		foreach ( [ $other, $replaced ] as $facts ) {
			self::assertNotSame( $digest, DatabaseReview::digest( 2, $facts ) );
		}
		self::assertNotSame( $digest, DatabaseReview::digest( 1, $latin1 ), 'The version is part of the digest.' );
		// A key of such bytes, and the same facts with the hexadecimal as their text, which an encodable review could show.
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', DatabaseReview::digest( 1, [ [ "m\xF6bel" => 'x' ] ] ) );
		self::assertNotSame( DatabaseReview::digest( 1, [ [ "m\xF6bel" => 'x' ] ] ), DatabaseReview::digest( 1, [ [ 'h' . bin2hex( "m\xF6bel" ) => bin2hex( 'x' ) ] ] ) );
		// Facts that JSON cannot encode for another reason cannot be encoded in the other form either.
		try {
			DatabaseReview::digest( 1, [ "m\xF6bel", NAN ] );
			self::fail( 'A digest of facts that JSON cannot encode.' );
		} catch ( \JsonException $error ) {
			self::assertSame( JSON_ERROR_INF_OR_NAN, $error->getCode() );
		}
		// Facts that can be encoded keep the bytes of the expression before.
		$encodable = [ 'discard', 7, [ 'database' => 'site' ] ];
		self::assertSame( hash( 'sha256', json_encode( [ 1, ...$encodable ], JSON_THROW_ON_ERROR ) ), DatabaseReview::digest( 1, $encodable ) );
	}

	public function test_facts_that_cannot_be_encoded_for_another_reason_end_in_the_exception_of_json_encode(): void {
		// Facts that hold themselves by reference: json_encode() says why.
		$cyclic   = [ 'a' ];
		$cyclic[] = &$cyclic;
		$code     = static function ( array $facts ): ?int {
			try {
				DatabaseReview::digest( 1, $facts );
			} catch ( \JsonException $error ) {
				return $error->getCode();
			}
			return null;
		};
		self::assertSame( JSON_ERROR_RECURSION, $code( $cyclic ) );
		// With bytes that are not UTF-8 first, the hexadecimal form stops where json_encode()
		// stops. Before, it went on until the memory of the request was exhausted.
		$mixed   = [ "m\xF6bel" ];
		$mixed[] = &$mixed;
		self::assertSame( JSON_ERROR_DEPTH, $code( $mixed ) );
		// As deep as json_encode() goes: 512 arrays with the outer one have a digest, 513 do not.
		$deep = "m\xF6bel";
		for ( $level = 1; $level < 512; ++$level ) {
			$deep = [ $deep ];
		}
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', DatabaseReview::digest( 1, [ $deep ] ) );
		self::assertSame( JSON_ERROR_DEPTH, $code( [ "m\xF6bel", [ $deep ] ] ) );
	}
}
