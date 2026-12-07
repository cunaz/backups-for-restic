<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use PHPUnit\Framework\Attributes\DependsExternal;
use PHPUnit\Framework\TestCase;
use BackupsForRestic\Tests\Support\TestSite;

/**
 * Whether the administrator who confirmed a live change still may, as a job's every tick and a
 * database exchange right before its RENAME ask (GitHub issue #94): the answer is what the
 * database holds now, also in a process that read the account before, as a worker that runs many
 * ticks (`wp backups-for-restic tick --until-idle`) does at its first.
 */
final class StoredUserCheckTest extends TestCase {

	private const string SETUP = 'test_setup_and_backup_through_wp_cron_restore_with_restic';

	/** What another connection changes after the process read it, one case after the other. */
	private const array CASES = [
		'the role taken from the account',
		'the account deleted',
		'update_core taken from the role',
		'update_core taken from a role map that is not autoloaded',
	];

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'Run bin/install-test-tools.sh, bin/test-site.sh install and bin/test-site.sh start first.' );
		}
	}

	#[DependsExternal( WordPressSiteTest::class, self::SETUP )]
	public function test_a_check_of_a_stored_user_sees_what_another_connection_took_away_since_the_process_read_it(): void {
		$printed = TestSite::php(
			'
			require_once ABSPATH . "wp-admin/includes/user.php";
			global $wpdb;
			$role         = "bfr_stored_user_check";
			$capabilities = [ "manage_options", "edit_users", "promote_users", "update_core" ];
			$check        = static fn ( int $id ): array => [ BackupsForRestic\WordPress\RestRoutes::database_user_allowed( $id ), BackupsForRestic\WordPress\RestRoutes::live_user_allowed( $id ) ];
			[ $host, $port ] = array_pad( explode( ":", DB_HOST ), 2, "3306" );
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
					// This process reads the account and the roles, as a worker does at its first tick.
					$before = $check( $id );
					// Another connection changes them, as another request or WP-CLI does meanwhile.
					$other = new mysqli( $host, DB_USER, DB_PASSWORD, DB_NAME, (int) $port );
					if ( "the role taken from the account" === $case ) {
						$other->query( "UPDATE " . $wpdb->usermeta . " SET meta_value = \'" . $other->real_escape_string( serialize( [ "subscriber" => true ] ) ) . "\' WHERE user_id = " . $id . " AND meta_key = \'" . $wpdb->prefix . "capabilities\'" );
					} elseif ( "the account deleted" === $case ) {
						$other->query( "DELETE FROM " . $wpdb->usermeta . " WHERE user_id = " . $id );
						$other->query( "DELETE FROM " . $wpdb->users . " WHERE ID = " . $id );
					} else {
						$stored = $other->query( "SELECT option_value FROM " . $wpdb->options . " WHERE option_name = \'" . $wpdb->prefix . "user_roles\'" )->fetch_row()[0];
						$roles  = unserialize( $stored );
						unset( $roles[ $role ]["capabilities"]["update_core"] );
						$other->query( "UPDATE " . $wpdb->options . " SET option_value = \'" . $other->real_escape_string( serialize( $roles ) ) . "\' WHERE option_name = \'" . $wpdb->prefix . "user_roles\'" );
					}
					$other->close();
					$results[ $case ] = [ $before, $check( $id ) ];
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
			self::CASES
		);
		$results = json_decode( TestSite::last_line( $printed ), true );
		self::assertIsArray( $results, $printed );
		// For each case: the database exchange's check and the live file change's, before and after.
		self::assertSame( array_fill_keys( self::CASES, [ [ true, true ], [ false, false ] ] ), $results );
	}
}
