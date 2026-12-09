<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Tests\Support\MysqliConnection;
use BackupsForRestic\Tests\Support\TestSite;

/**
 * Whether the administrator who confirmed a live change still may, as a job's every tick and a
 * database exchange right before its RENAME ask (GitHub issue #94): the answer is what the
 * database holds now, also in a process that read the account before, as a worker that runs many
 * ticks (`wp backups-for-restic tick --until-idle`) does at its first. A role map that another
 * connection emptied, deleted or damaged grants nothing; roles that the site's code defines in
 * the global $wp_user_roles count as WordPress counts them, whatever the stored map holds.
 */
final class StoredUserCheckTest extends TestCase {

	private const string SETUP = 'test_setup_and_backup_through_wp_cron_restore_with_restic';

	/**
	 * What another connection changes after the process read it, one case after the other, and
	 * whether the checks still say yes afterwards.
	 */
	private const array CASES = [
		'the role taken from the account' => false,
		'the account deleted'             => false,
		'update_core taken from the role' => false,
		'update_core taken from a role map that is not autoloaded' => false,
		'the role map emptied'            => false,
		'the role map deleted'            => false,
		'the role map damaged'            => false,
		'the role map deleted where the site defines the roles in the global wp_user_roles' => true,
	];

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_check_of_a_stored_user_sees_what_another_connection_took_away_since_the_process_read_it(): void {
		// The site's role map as stored, written back whatever happens: on a site left with an
		// empty or a missing map no account has a role, and on a damaged one WordPress does not
		// start, for every test after this one.
		$database = MysqliConnection::connect( MysqliConnection::environment( 'BFR_DB_NAME', 'bfr_site' ) );
		self::assertNotNull( $database, 'This test needs BFR_TEST_MYSQL_* for an account that may write the options of the site.' );
		$stored = $database->rows( "SELECT option_value, autoload FROM wp_options WHERE option_name = 'wp_user_roles'" );
		self::assertCount( 1, $stored );
		$value    = "'" . $database->mysqli->real_escape_string( (string) $stored[0]['option_value'] ) . "'";
		$autoload = "'" . $database->mysqli->real_escape_string( (string) $stored[0]['autoload'] ) . "'";
		try {
			$printed = TestSite::php(
				'
				require_once ABSPATH . "wp-admin/includes/user.php";
				global $wpdb;
				$role         = "bfr_stored_user_check";
				$capabilities = [ "manage_options", "edit_users", "promote_users", "update_core" ];
				$check        = static fn ( int $id ): array => [ BackupsForRestic\WordPress\RestRoutes::database_user_allowed( $id ), BackupsForRestic\WordPress\RestRoutes::live_user_allowed( $id ) ];
				[ $host, $port ] = array_pad( explode( ":", DB_HOST ), 2, "3306" );
				$map             = " WHERE option_name = \'" . $wpdb->prefix . "user_roles\'";
				$results         = [];
				try {
					foreach ( $arguments as $case ) {
						remove_role( $role );
						add_role( $role, "Stored user check of the tests", array_fill_keys( $capabilities, true ) );
						$existing = get_user_by( "login", "bfr-stored-user-check" );
						if ( $existing ) {
							wp_delete_user( $existing->ID );
						}
						$id = wp_insert_user( [ "user_login" => "bfr-stored-user-check", "user_pass" => wp_generate_password(), "user_email" => "bfr-stored-user-check@example.com", "role" => $role ] );
						if ( "update_core taken from a role map that is not autoloaded" === $case ) {
							// As where a tool or an administrator switched autoload off for a large role map
							// (add_role() stored it autoloaded): WordPress then keeps the option under its own
							// name in the group options, which the process fills at its first reading.
							wp_set_option_autoload( $wpdb->prefix . "user_roles", false );
						}
						$of_the_map  = str_starts_with( $case, "the role map" );
						$of_the_code = str_ends_with( $case, "wp_user_roles" );
						if ( $of_the_code ) {
							// As where wp-config.php or a must-use plugin defines the roles in this global
							// before WordPress builds WP_Roles: WP_Roles takes them from there and never reads
							// the stored map.
							$roles_of_the_site        = $GLOBALS["wp_roles"];
							$GLOBALS["wp_user_roles"] = wp_roles()->roles;
							$GLOBALS["wp_roles"]      = new WP_Roles();
						}
						// This process reads the account and the roles, as a worker does at its first tick.
						$before = $check( $id );
						// Another connection changes them, as another request or WP-CLI does meanwhile.
						$other  = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
						$stored = $other->query( "SELECT option_value, autoload FROM " . $wpdb->options . $map )->fetch_row();
						if ( "the role taken from the account" === $case ) {
							$other->query( "UPDATE " . $wpdb->usermeta . " SET meta_value = \'" . $other->real_escape_string( serialize( [ "subscriber" => true ] ) ) . "\' WHERE user_id = " . $id . " AND meta_key = \'" . $wpdb->prefix . "capabilities\'" );
						} elseif ( "the account deleted" === $case ) {
							$other->query( "DELETE FROM " . $wpdb->usermeta . " WHERE user_id = " . $id );
							$other->query( "DELETE FROM " . $wpdb->users . " WHERE ID = " . $id );
						} elseif ( "the role map emptied" === $case ) {
							$other->query( "UPDATE " . $wpdb->options . " SET option_value = \'" . serialize( [] ) . "\'" . $map );
						} elseif ( "the role map damaged" === $case ) {
							// No array and not empty: get_option() hands it over as it is.
							$other->query( "UPDATE " . $wpdb->options . " SET option_value = \'damaged\'" . $map );
						} elseif ( $of_the_map ) {
							$other->query( "DELETE FROM " . $wpdb->options . $map );
						} else {
							$roles = unserialize( $stored[0] );
							unset( $roles[ $role ]["capabilities"]["update_core"] );
							$other->query( "UPDATE " . $wpdb->options . " SET option_value = \'" . $other->real_escape_string( serialize( $roles ) ) . "\'" . $map );
						}
						try {
							if ( $of_the_map && 1 !== $other->affected_rows ) {
								throw new RuntimeException( "The other connection did not change the role map: " . $other->error );
							}
							$results[ $case ] = [ $before, $check( $id ) ];
						} catch ( Throwable $failure ) {
							$results[ $case ] = [ $before, get_class( $failure ) . ": " . $failure->getMessage() ];
						} finally {
							if ( $of_the_map ) {
								// The stored map back at once: a site without roles must not last, and on a
								// damaged map WordPress does not even start.
								$restored = "\'" . $other->real_escape_string( $stored[0] ) . "\'";
								$autoload = "\'" . $other->real_escape_string( $stored[1] ) . "\'";
								if ( true !== $other->query( "INSERT INTO " . $wpdb->options . " ( option_name, option_value, autoload ) VALUES ( \'" . $wpdb->prefix . "user_roles\', " . $restored . ", " . $autoload . " ) ON DUPLICATE KEY UPDATE option_value = " . $restored . ", autoload = " . $autoload ) ) {
									throw new RuntimeException( "The role map could not be written back: " . $other->error );
								}
								if ( $of_the_code ) {
									$GLOBALS["wp_roles"] = $roles_of_the_site;
									unset( $GLOBALS["wp_user_roles"] );
								}
								wp_cache_flush();
								wp_roles()->for_site();
							}
							$other->close();
						}
					}
				} finally {
					// The cleanup loads the role map with the other options again, as add_role() stores it,
					// and reads again what the other connection wrote.
					wp_set_option_autoload( $wpdb->prefix . "user_roles", true );
					wp_cache_flush();
					$existing = get_user_by( "login", "bfr-stored-user-check" );
					if ( $existing ) {
						wp_delete_user( $existing->ID );
					}
					wp_roles()->for_site();
					remove_role( $role );
				}
				echo "\n", wp_json_encode( $results );
				',
				array_keys( self::CASES )
			);
		} finally {
			$database->execute( "INSERT INTO wp_options ( option_name, option_value, autoload ) VALUES ( 'wp_user_roles', " . $value . ', ' . $autoload . ' ) ON DUPLICATE KEY UPDATE option_value = ' . $value . ', autoload = ' . $autoload );
		}
		$results = json_decode( TestSite::last_line( $printed ), true );
		self::assertIsArray( $results, $printed );
		// For each case: the database exchange's check and the live file change's, before the change
		// and after it.
		self::assertSame( array_map( static fn ( bool $after ): array => [ [ true, true ], [ $after, $after ] ], self::CASES ), $results );
	}
}
