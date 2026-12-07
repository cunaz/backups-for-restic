<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Jobs;

use BackupsForRestic\Jobs\SelfRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The request that the plugin sends to the site itself, as the cron_request filter leaves it: it
 * has to reach this site's wp-cron.php with the request's own key, and it never waits.
 */
final class SelfRequestsTest extends TestCase {

	private const string CRON = 'https://example.com/blog/wp-cron.php';

	private const string KEY = '1795979648.5361869335174560546875';

	/**
	 * What WordPress gives the filter for its own spawn, for this plugin's request.
	 *
	 * @return array{url:string,key:string,args:array<string,mixed>}
	 */
	private static function unfiltered(): array {
		return [
			'url'  => self::CRON . '?doing_wp_cron=' . self::KEY,
			'key'  => self::KEY,
			'args' => [
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
			],
		];
	}

	public function test_the_request_that_no_filter_changed_is_sent_as_wordpress_sends_its_spawn(): void {
		self::assertSame(
			[
				'url'  => self::CRON . '?doing_wp_cron=' . self::KEY,
				'args' => [
					'timeout'     => 0.01,
					'sslverify'   => false,
					'blocking'    => false,
					'redirection' => 0,
				],
			],
			SelfRequests::accepted( self::unfiltered(), self::KEY, self::CRON )
		);
	}

	public function test_what_a_filter_adds_for_the_spawn_to_arrive_is_sent_with_it(): void {
		// The credentials of HTTP authentication, a parameter of the host, a longer timeout and
		// the server's own address with the site's name, as snippets for these hosts do it.
		$filtered                        = self::unfiltered();
		$filtered['url']                 = 'http://127.0.0.1:8080/blog/wp-cron.php?doing_wp_cron=' . self::KEY . '&bfr_route=1';
		$filtered['args']['timeout']     = 2;
		$filtered['args']['sslverify']   = true;
		$filtered['args']['headers']     = [
			'Authorization' => 'Basic ' . base64_encode( 'staging:secret' ),
			'Host'          => 'example.com',
		];
		$filtered['args']['cookies']     = [ 'gate' => 'open' ];
		$filtered['args']['user-agent']  = 'WordPress/7.1.5';
		$filtered['args']['httpversion'] = '1.1';
		$accepted                        = SelfRequests::accepted( $filtered, self::KEY, self::CRON );
		self::assertNotNull( $accepted );
		self::assertSame( $filtered['url'], $accepted['url'] );
		self::assertSame( 2.0, $accepted['args']['timeout'] );
		self::assertTrue( $accepted['args']['sslverify'] );
		self::assertSame( $filtered['args']['headers'], $accepted['args']['headers'] );
		self::assertSame( [ 'gate' => 'open' ], $accepted['args']['cookies'] );
		self::assertSame( 'WordPress/7.1.5', $accepted['args']['user-agent'] );
		self::assertArrayNotHasKey( 'httpversion', $accepted['args'], 'WordPress does not pass it on to the transport.' );
		self::assertFalse( $accepted['args']['blocking'] );
		self::assertSame( 0, $accepted['args']['redirection'] );
	}

	public function test_the_request_never_waits_follows_no_redirect_and_takes_no_other_argument_of_the_filter(): void {
		// A redirect of the site's answer would take the request to an address that was never
		// checked; the plugin's own requests follow none. Before, WordPress's default of five
		// redirects applied.
		$filtered         = self::unfiltered();
		$filtered['args'] = [
			'blocking'    => true,
			'timeout'     => 60,
			'stream'      => true,
			'filename'    => '/tmp/answer',
			'method'      => 'GET',
			'body'        => 'x',
			'redirection' => 5,
		];
		self::assertSame(
			[
				'url'  => $filtered['url'],
				'args' => [
					'timeout'     => SelfRequests::TIMEOUT,
					'blocking'    => false,
					'redirection' => 0,
				],
			],
			SelfRequests::accepted( $filtered, self::KEY, self::CRON )
		);
		$filtered['args'] = [ 'timeout' => 'soon' ];
		self::assertSame( 0.01, SelfRequests::accepted( $filtered, self::KEY, self::CRON )['args']['timeout'] ?? null );
		unset( $filtered['args'] );
		self::assertSame(
			[
				'timeout'     => 0.01,
				'blocking'    => false,
				'redirection' => 0,
			],
			SelfRequests::accepted( $filtered, self::KEY, self::CRON )['args'] ?? null
		);
	}

	/** @return array<string, array{0:mixed}> What a filter may return that names no request to this site's wp-cron.php with the key. */
	public static function elsewhere(): array {
		$key = '?doing_wp_cron=' . self::KEY;
		return [
			'another host'                 => [ [ 'url' => 'https://cron.example.net/blog/wp-cron.php' . $key ] ],
			'another host on the loopback' => [ [ 'url' => 'https://128.0.0.1/blog/wp-cron.php' . $key ] ],
			'a host that only begins so'   => [ [ 'url' => 'https://example.com.example.net/blog/wp-cron.php' . $key ] ],
			'another path'                 => [ [ 'url' => 'https://example.com/wp-cron.php' . $key ] ],
			'another script'               => [ [ 'url' => 'https://example.com/blog/index.php' . $key ] ],
			'another key'                  => [ [ 'url' => self::CRON . '?doing_wp_cron=1795979648.1' ] ],
			'no key'                       => [ [ 'url' => self::CRON ] ],
			'another scheme'               => [ [ 'url' => 'ftp://example.com/blog/wp-cron.php' . $key ] ],
			'no address'                   => [ [ 'args' => [] ] ],
			'an address that is no string' => [ [ 'url' => [ self::CRON . $key ] ] ],
			'arguments that are no list'   => [
				[
					'url'  => self::CRON . $key,
					'args' => 'blocking=0',
				],
			],
			'no request'                   => [ false ],
			'an address alone'             => [ self::CRON . $key ],
		];
	}

	#[DataProvider( 'elsewhere' )]
	public function test_a_request_that_the_filter_points_away_from_this_sites_wp_cron_or_its_key_is_not_sent( mixed $filtered ): void {
		self::assertNull( SelfRequests::accepted( $filtered, self::KEY, self::CRON ) );
	}

	public function test_the_loopback_addresses_and_the_sites_host_in_any_case_and_port_reach_the_site(): void {
		foreach ( [ 'http://localhost/blog/wp-cron.php', 'http://127.0.0.1/blog/wp-cron.php', 'http://127.1.2.3:8443/blog/wp-cron.php', 'http://[::1]:8080/blog/wp-cron.php', 'https://EXAMPLE.com:8443/blog/wp-cron.php' ] as $cron ) {
			self::assertNotNull( SelfRequests::accepted( [ 'url' => $cron . '?doing_wp_cron=' . self::KEY ], self::KEY, self::CRON ), $cron );
		}
	}

	/**
	 * A record over an array, as the site's transients keep it.
	 *
	 * @param \ArrayObject<string,string> $store Values.
	 */
	private static function record( \ArrayObject $store ): SelfRequests {
		return new SelfRequests(
			static fn ( string $name ): mixed => $store[ $name ] ?? false,
			self::writer( $store )
		);
	}

	/**
	 * The write of a record over an array, which answers for a removal whether it took a value
	 * away, as delete_transient() does.
	 *
	 * @param \ArrayObject<string,string> $store Values.
	 * @return \Closure(string,?string):bool Write.
	 */
	private static function writer( \ArrayObject $store ): \Closure {
		return static function ( string $name, ?string $value ) use ( $store ): bool {
			if ( null === $value ) {
				$had = isset( $store[ $name ] );
				unset( $store[ $name ] );
				return $had;
			}
			$store[ $name ] = $value;
			return true;
		};
	}

	public function test_only_the_last_request_that_the_plugin_sent_shows_that_the_site_requests_itself(): void {
		// WordPress's own spawn carries a key of WordPress's, whose route a filter can give what
		// the plugin's request lacks; a cron service's request carries none. Before, every request
		// with the key of WordPress's lock counted, the spawn's as much as the plugin's.
		$store   = new \ArrayObject();
		$record  = self::record( $store );
		$spawn   = '1795979650.1000000000000000000000';
		$earlier = '1795979640.1000000000000000000000';
		self::assertNull( $record->requests_itself( 100.0 ) );
		$record->sent( $earlier );
		$record->sent( self::KEY );
		self::assertFalse( $record->arrived( $spawn, 200.0 ), 'WordPress\'s spawn is not the plugin\'s request.' );
		self::assertFalse( $record->arrived( '', 200.0 ), 'A cron service\'s request carries no key.' );
		self::assertFalse( $record->arrived( $earlier, 200.0 ), 'Only the last request that the plugin sent counts.' );
		self::assertArrayNotHasKey( SelfRequests::ARRIVED, $store->getArrayCopy() );
		self::assertNull( $record->requests_itself( 100.0 ) );
		self::assertTrue( $record->arrived( self::KEY, 200.5 ) );
		self::assertSame( '200.500000 ' . self::KEY, $store[ SelfRequests::ARRIVED ] );
		self::assertTrue( $record->requests_itself( 100.0 ) );
		self::assertTrue( $record->requests_itself( 200.5 ) );
		self::assertNull( $record->requests_itself( 200.6 ), 'An arrival before the given time says nothing of what came after.' );
	}

	public function test_a_second_note_of_a_key_leaves_the_time_of_the_first(): void {
		// The arrival is the moment at which the request began; the plugin notes the request at its
		// heartbeat and again at its tick. Before, each note wrote its own time, so that a request
		// that began before a job's confirmation counted as one that arrived after it.
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 200.0 ) );
		self::assertTrue( $record->arrived( self::KEY, 250.0 ), 'It is still the plugin\'s request.' );
		self::assertSame( '200.000000 ' . self::KEY, $store[ SelfRequests::ARRIVED ] );
		self::assertNull( $record->requests_itself( 240.0 ), 'It began before a confirmation at 240.' );
		// The next request that the plugin sends is noted at its own time.
		$record->sent( '1795979700.1000000000000000000000' );
		self::assertTrue( $record->arrived( '1795979700.1000000000000000000000', 300.0 ) );
		self::assertSame( '300.000000 1795979700.1000000000000000000000', $store[ SelfRequests::ARRIVED ] );
	}

	public function test_a_review_that_asked_and_saw_nothing_come_keeps_the_next_from_asking_for_an_hour(): void {
		// On a host that drops the site's requests to itself, only the first review of the hour
		// pays for its look. Before, every review sent one and looked for it again.
		$store  = new \ArrayObject();
		$record = self::record( $store );
		self::assertTrue( $record->may_ask( 1000.0 ) );
		$record->asked( 1000.0 );
		self::assertSame( '1000.000000', $store[ SelfRequests::ASKED ] );
		self::assertArrayNotHasKey( SelfRequests::MISSED, $store->getArrayCopy(), 'No miss: the request may still come.' );
		self::assertFalse( $record->may_ask( 1000.0 ) );
		// The hour, as a number of its own: the constant could change without the test seeing it.
		self::assertFalse( $record->may_ask( 1000.0 + 3600.0 - 0.5 ) );
		self::assertTrue( $record->may_ask( 1000.0 + 3600.0 ) );
		self::assertTrue( $record->may_ask( 999.0 ), 'A clock set back asks again.' );
		// The request that the review sent comes late after all: its arrival counts, and a review
		// may ask again.
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 1010.0 ) );
		self::assertArrayNotHasKey( SelfRequests::ASKED, $store->getArrayCopy() );
		self::assertTrue( $record->may_ask( 1020.0 ) );
		self::assertTrue( $record->requests_itself( 0.0 ) );
	}

	public function test_the_request_that_the_entry_sent_goes_missing_where_its_key_did_not_arrive_whatever_else_arrived(): void {
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$entry  = '1795979660.1000000000000000000000';
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 200.0 ) );
		$record->entry_sent( $entry );
		$record->sent( $entry );
		// WordPress's spawn arrives meanwhile, through a route that the plugin's request lacks.
		self::assertFalse( $record->arrived( '1795979661.1000000000000000000000', 230.0 ) );
		self::assertTrue( $record->missed( $entry, 220.0, 290.0 ) );
		self::assertSame( '290.000000', $store[ SelfRequests::MISSED ] );
		self::assertFalse( $record->requests_itself( 100.0 ), 'The site does not request itself until one arrives again.' );
		$record->sent( '1795979700.1000000000000000000000' );
		self::assertTrue( $record->arrived( '1795979700.1000000000000000000000', 300.0 ) );
		self::assertTrue( $record->requests_itself( 100.0 ) );
	}

	public function test_the_request_that_the_entry_sent_and_that_arrived_did_not_go_missing(): void {
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$record->entry_sent( self::KEY );
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 200.0 ) );
		self::assertSame( '200.000000 ' . self::KEY, $store[ SelfRequests::ENTRY ] );
		self::assertFalse( $record->missed( self::KEY, 300.0, 310.0 ), 'It came, earlier than the time given.' );
		self::assertArrayNotHasKey( SelfRequests::MISSED, $store->getArrayCopy() );
		self::assertTrue( $record->requests_itself( 100.0 ) );
	}

	public function test_the_request_that_the_entry_sent_is_awaited_by_its_key_until_one_with_it_began(): void {
		$store  = new \ArrayObject();
		$record = self::record( $store );
		self::assertFalse( $record->entry_awaited( self::KEY ), 'No entry sent a request.' );
		$record->entry_sent( self::KEY );
		$record->sent( self::KEY );
		self::assertTrue( $record->entry_awaited( self::KEY ) );
		self::assertFalse( $record->entry_awaited( '1795979648.5361869335174560546876' ), 'Another key is not the entry\'s.' );
		self::assertFalse( $record->entry_awaited( '' ) );
		self::assertTrue( $record->arrived( self::KEY, 200.0 ) );
		self::assertFalse( $record->entry_awaited( self::KEY ), 'A second request with the key, once the first began, is not the one awaited.' );
		$store[ SelfRequests::ENTRY ] = 'x' . self::KEY;
		self::assertFalse( $record->entry_awaited( 'x' . self::KEY ), 'A record that the entry does not write awaits nothing.' );
	}

	public function test_the_entrys_request_is_known_to_have_come_whatever_the_plugin_sent_before_it_came_or_what_arrived_after(): void {
		// Two requests of the plugin's in the moment of an entry: a sender that was past its look at
		// the job when the entry saved it sends after the entry, and the key of the plugin's last
		// request is that one's when the entry's arrives; a request of another key arrives after
		// it. Before, the arrival was compared with the plugin's last key alone: the entry's was not
		// recorded, and the later arrival made it count as missing, so a request that came and
		// began nothing ended the job as one that no request had come for.
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$entry  = '1795979660.1000000000000000000000';
		$other  = '1795979660.2000000000000000000000';
		$record->entry_sent( $entry );
		$record->sent( $entry );
		self::assertSame( $entry, $store[ SelfRequests::ENTRY ], 'The entry\'s key is in its own record before its request goes.' );
		$record->sent( $other );
		self::assertTrue( $record->arrived( $entry, 200.0 ), 'The entry\'s request is the plugin\'s.' );
		self::assertSame( '200.000000 ' . $entry, $store[ SelfRequests::ENTRY ] );
		self::assertArrayNotHasKey( SelfRequests::ARRIVED, $store->getArrayCopy(), 'The record of the plugin\'s last key stays as it is.' );
		self::assertTrue( $record->arrived( $other, 210.0 ) );
		self::assertTrue( $record->arrived( $entry, 250.0 ) );
		self::assertSame( '200.000000 ' . $entry, $store[ SelfRequests::ENTRY ], 'The first record of the entry\'s key stays.' );
		self::assertFalse( $record->missed( $entry, 150.0, 300.0 ), 'It came, whatever arrived after it.' );
		self::assertArrayNotHasKey( SelfRequests::MISSED, $store->getArrayCopy() );
		// The next entry's request, which did not come, though another key arrived after it was sent.
		$next = '1795979700.1000000000000000000000';
		$record->entry_sent( $next );
		$record->sent( $next );
		$record->sent( '1795979700.2000000000000000000000' );
		self::assertTrue( $record->arrived( '1795979700.2000000000000000000000', 310.0 ) );
		self::assertTrue( $record->missed( $next, 300.0, 320.0 ) );
		self::assertSame( '320.000000', $store[ SelfRequests::MISSED ] );
		self::assertTrue( $record->missed( $entry, 150.0, 330.0 ), 'A key of an earlier entry is not the one that the record holds now.' );
	}

	public function test_a_review_notes_its_probe_before_it_goes_and_the_probe_counts_once_where_it_came_as_sent_within_a_minute(): void {
		// The probe runs nothing, so its arrival is noted as its request boots, for its own key
		// alone. A request from outside that carries that key counts as the probe would: once, and
		// only within a minute of its sending; one that carries the key padded with spaces, an
		// older key or a key of the plugin's other requests counts for nothing. Before, the review
		// sent the request of a tick under the plugin's last key, which counted as it booted
		// whatever WordPress's lock held, for as long as that key was the last one sent.
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$probe  = '1795979650.4000000000000000000000';
		$record->asked( 1000.0 );
		$record->probe( $probe, 1000.0 );
		self::assertFalse( $record->may_ask( 1000.5 ), 'A review in the same moment finds the note and sends none.' );
		self::assertSame( '1000.000000 ' . $probe, $store[ SelfRequests::PROBE ] );
		foreach ( [ ' ' . $probe . ' ', $probe . ' ', '1795979590.4000000000000000000000', '' ] as $other ) {
			self::assertFalse( $record->probed( $other, 1001.0 ), var_export( $other, true ) );
		}
		$record->sent( self::KEY );
		self::assertFalse( $record->probed( self::KEY, 1001.0 ), 'The key of the plugin\'s last request is no probe.' );
		self::assertSame( [ SelfRequests::ASKED, SelfRequests::PROBE, SelfRequests::SENT ], array_keys( $store->getArrayCopy() ), 'Nothing counted.' );
		self::assertTrue( $record->probed( $probe, 1006.0 ), 'It came six seconds late, as it was sent.' );
		self::assertSame( '1006.000000 ' . $probe, $store[ SelfRequests::ARRIVED ] );
		self::assertArrayNotHasKey( SelfRequests::PROBE, $store->getArrayCopy(), 'It counts once.' );
		self::assertArrayNotHasKey( SelfRequests::ASKED, $store->getArrayCopy(), 'A review may ask again: something arrived.' );
		self::assertTrue( $record->requests_itself( 1000.0 ) );
		// A miss recorded after it is not undone by the same key again.
		self::assertTrue( $record->missed( null, 1007.0, 1010.0 ) );
		self::assertFalse( $record->probed( $probe, 1011.0 ) );
		self::assertFalse( $record->requests_itself( 0.0 ) );
		// The next probe, which comes a minute after its sending: it counts for nothing, and its
		// record goes; one that comes within the minute counts.
		$late = '1795979900.1000000000000000000000';
		$record->asked( 2000.0 );
		$record->probe( $late, 2000.0 );
		self::assertFalse( $record->probed( $late, 2060.0 ) );
		self::assertArrayNotHasKey( SelfRequests::PROBE, $store->getArrayCopy() );
		self::assertSame( '1006.000000 ' . $probe, $store[ SelfRequests::ARRIVED ] );
		self::assertFalse( $record->requests_itself( 0.0 ) );
		$record->probe( $late, 2000.0 );
		self::assertTrue( $record->probed( $late, 2059.9 ) );
		self::assertTrue( $record->requests_itself( 2000.0 ) );
	}

	public function test_a_probes_key_never_has_the_shape_of_a_key_that_wordpress_lock_holds(): void {
		// wp-cron.php compares its lock with the request's key as strings. The plugin's chain,
		// WordPress's spawn and a cron service's request make the lock from the moment with 22
		// decimals; a probe made in the same microsecond had the same key, and where it arrived
		// while the lock held that key it ran the due events. Before, both were made so.
		foreach ( [ 1795979648.0, 1795979648.25, 1795979648.123456, 0.5 ] as $moment ) {
			$key   = SelfRequests::key( $moment );
			$probe = SelfRequests::probe_key( $moment );
			self::assertSame( sprintf( '%.22F', $moment ), $key, 'As WordPress makes the key of its lock.' );
			self::assertMatchesRegularExpression( '/\A[0-9]+\.[0-9]{21}\z/', $probe );
			self::assertNotSame( $key, $probe, (string) $moment );
		}
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$probe  = SelfRequests::probe_key( 1000.0 );
		$record->probe( $probe, 1000.0 );
		self::assertTrue( $record->probed( $probe, 1001.0 ), 'The probe\'s record takes its key.' );
	}

	public function test_of_two_requests_with_the_probes_key_in_the_same_moment_only_the_one_that_took_its_record_counts(): void {
		// Both read the probe's record before either removed it. The first one's removal took it
		// away; the second one's found nothing, so it counts nothing and writes no arrival of its
		// own, whose start could lie after a confirmation that the first began before. Before,
		// both counted, and the second wrote its start over the first's.
		$store = new \ArrayObject();
		$first = self::record( $store );
		$probe = SelfRequests::probe_key( 1000.0 );
		$first->asked( 1000.0 );
		$first->probe( $probe, 1000.0 );
		$seen   = $store[ SelfRequests::PROBE ];
		$second = new SelfRequests(
			static fn ( string $name ): mixed => SelfRequests::PROBE === $name ? $seen : ( $store[ $name ] ?? false ),
			self::writer( $store )
		);
		self::assertTrue( $first->probed( $probe, 1001.0 ) );
		self::assertFalse( $second->probed( $probe, 1002.0 ), 'Its removal took nothing away.' );
		self::assertSame( '1001.000000 ' . $probe, $store[ SelfRequests::ARRIVED ] );
		self::assertArrayNotHasKey( SelfRequests::PROBE, $store->getArrayCopy() );
	}

	public function test_the_record_of_the_last_arrival_only_moves_forward_whichever_request_is_noted_last(): void {
		// A probe whose request began at 101 and is noted after one that began at 104: it counts,
		// takes its record away and lets a review ask again, but the record keeps 104, so that a
		// confirmation at 103 still finds an arrival after it. And the other way round. Before, the
		// last note won, and requests_itself( 103.0 ) knew nothing.
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$probe  = SelfRequests::probe_key( 100.0 );
		$record->asked( 100.0 );
		$record->probe( $probe, 100.0 );
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 104.0 ) );
		self::assertTrue( $record->probed( $probe, 101.0 ), 'The probe counts.' );
		self::assertSame( '104.000000 ' . self::KEY, $store[ SelfRequests::ARRIVED ] );
		self::assertArrayNotHasKey( SelfRequests::PROBE, $store->getArrayCopy() );
		self::assertArrayNotHasKey( SelfRequests::ASKED, $store->getArrayCopy() );
		self::assertTrue( $record->requests_itself( 103.0 ) );
		$store->exchangeArray( [] );
		$probe = SelfRequests::probe_key( 100.5 );
		$record->probe( $probe, 100.5 );
		self::assertTrue( $record->probed( $probe, 104.0 ) );
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 101.0 ), 'The plugin\'s request counts.' );
		self::assertSame( '104.000000 ' . $probe, $store[ SelfRequests::ARRIVED ] );
		self::assertTrue( $record->requests_itself( 103.0 ) );
		// A request that began later moves the record forward.
		$record->sent( '1795979700.1000000000000000000000' );
		self::assertTrue( $record->arrived( '1795979700.1000000000000000000000', 105.0 ) );
		self::assertSame( '105.000000 1795979700.1000000000000000000000', $store[ SelfRequests::ARRIVED ] );
	}

	public function test_a_probe_that_was_not_sent_goes_missing_and_leaves_no_note_that_a_review_asked(): void {
		// The filter pointed the probe away from this site's wp-cron.php, or WordPress answered with
		// an error: it went missing as every request of the plugin's that could not be sent, so the
		// site counts as one that does not request itself, which keeps the next review from sending
		// a probe, until a request of the plugin's arrives again. No note that a review asked holds
		// anything back besides.
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$probe  = SelfRequests::probe_key( 1000.0 );
		$record->asked( 1000.0 );
		$record->probe( $probe, 1000.0 );
		$record->unsent( $probe, 1000.5 );
		self::assertSame( [ SelfRequests::MISSED => '1000.500000' ], $store->getArrayCopy() );
		self::assertTrue( $record->may_ask( 1001.0 ) );
		self::assertFalse( $record->requests_itself( 0.0 ), 'The site does not request itself, as far as is known.' );
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 1002.0 ) );
		self::assertTrue( $record->requests_itself( 0.0 ), 'An arrival ends it.' );
	}

	public function test_an_entrys_request_that_was_not_sent_goes_missing_and_leaves_no_record_of_its_own(): void {
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$record->entry_sent( self::KEY );
		$record->sent( self::KEY );
		$record->unsent( self::KEY, 1002.0 );
		self::assertSame( [ SelfRequests::MISSED => '1002.000000' ], $store->getArrayCopy() );
	}

	/**
	 * What PHP gives for the start of a request, and the time that counts as its arrival.
	 *
	 * @return array<string, array{array<string,mixed>, float|null}>
	 */
	public static function starts(): array {
		return [
			'the start to the microsecond' => [
				[
					'REQUEST_TIME_FLOAT' => 1795979648.25,
					'REQUEST_TIME'       => 1795979648,
				],
				1795979648.25,
			],
			'a start without a fraction'   => [ [ 'REQUEST_TIME_FLOAT' => 1795979648 ], 1795979648.0 ],
			'only the whole second'        => [ [ 'REQUEST_TIME' => 1795979648 ], 1795979648.0 ],
			'a start that is no number'    => [
				[
					'REQUEST_TIME_FLOAT' => '1795979648.25',
					'REQUEST_TIME'       => 1795979648,
				],
				1795979648.0,
			],
			'neither as a number'          => [
				[
					'REQUEST_TIME_FLOAT' => '1795979648.25',
					'REQUEST_TIME'       => '1795979648',
				],
				null,
			],
			'neither'                      => [ [], null ],
		];
	}

	/**
	 * The arrival of a request is the moment at which it began: where PHP gives no such moment,
	 * its whole second, which is never later; where it gives neither, no arrival is recorded.
	 * Before, the moment at which the plugin noted the request stood in for it.
	 *
	 * @param array<string,mixed> $server Server variables.
	 */
	#[DataProvider( 'starts' )]
	public function test_an_arrival_is_the_start_of_the_request_or_its_whole_second_and_unknown_without_either( array $server, ?float $began ): void {
		self::assertSame( $began, SelfRequests::began( $server ) );
	}

	public function test_without_a_key_the_requests_since_a_time_go_missing_where_none_arrived_since(): void {
		$store  = new \ArrayObject();
		$record = self::record( $store );
		self::assertTrue( $record->missed( null, 100.0, 150.0 ), 'None arrived at all.' );
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 200.0 ) );
		self::assertTrue( $record->requests_itself( 100.0 ) );
		self::assertFalse( $record->missed( null, 200.0, 250.0 ) );
		self::assertTrue( $record->missed( null, 200.1, 260.0 ) );
		self::assertSame( '260.000000', $store[ SelfRequests::MISSED ] );
		self::assertFalse( $record->requests_itself( 100.0 ) );
	}

	public function test_a_request_that_was_not_sent_goes_missing_and_its_key_no_longer_counts(): void {
		// The filter pointed it away from this site's wp-cron.php, or WordPress answered with an
		// error, as for a request that a filter refused or a connection that failed at once.
		$store  = new \ArrayObject();
		$record = self::record( $store );
		$record->sent( self::KEY );
		self::assertTrue( $record->arrived( self::KEY, 200.0 ) );
		$record->sent( '1795979700.1000000000000000000000' );
		$record->unsent( '1795979700.1000000000000000000000', 300.0 );
		self::assertArrayNotHasKey( SelfRequests::SENT, $store->getArrayCopy() );
		self::assertSame( '300.000000', $store[ SelfRequests::MISSED ] );
		self::assertFalse( $record->requests_itself( 100.0 ) );
		self::assertFalse( $record->arrived( '1795979700.1000000000000000000000', 301.0 ), 'A key that was not sent does not arrive.' );
		// A request that never had a key, and one whose key was replaced meanwhile.
		$record->sent( self::KEY );
		$record->unsent( null, 400.0 );
		$record->unsent( '1795979800.1000000000000000000000', 401.0 );
		self::assertSame( self::KEY, $store[ SelfRequests::SENT ] );
		self::assertSame( '401.000000', $store[ SelfRequests::MISSED ] );
	}

	public function test_values_that_the_record_does_not_write_count_for_nothing(): void {
		$store  = new \ArrayObject(
			[
				SelfRequests::SENT    => self::KEY,
				SelfRequests::ARRIVED => '200.000000',
				SelfRequests::MISSED  => 'soon',
			]
		);
		$record = self::record( $store );
		self::assertNull( $record->requests_itself( 0.0 ) );
		self::assertTrue( $record->missed( self::KEY, 0.0, 300.0 ) );
		$store[ SelfRequests::ARRIVED ] = '400.000000 ' . self::KEY;
		self::assertTrue( $record->requests_itself( 0.0 ) );
	}
}
