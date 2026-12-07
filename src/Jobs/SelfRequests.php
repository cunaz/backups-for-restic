<?php
/**
 * The requests that the plugin sends to the site itself.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * The request that the plugin sends to the site's own wp-cron.php to run the next tick at once
 * (Cron::chain()), built as WordPress builds its own spawn (spawn_cron()): through the
 * cron_request filter, so that what makes WordPress's spawn arrive on a site makes this one
 * arrive too, such as the credentials of HTTP authentication that a filter adds, an address of
 * the server that the host lets the site reach, or a longer timeout.
 *
 * And what is known of their arrival, which only the plugin's own requests show: the key of the
 * last one that it sent, when that one, or an earlier one, arrived (a tick or heartbeat of a
 * request to wp-cron.php that carries the key, which WordPress runs only while its lock holds that
 * key, or, in the first request with the key of the entry's request that the maintenance admitted,
 * whatever the lock holds: Cron::entry_request()), and when one that it sent for a database
 * exchange went missing; the key of the request that the last entry into a database exchange's
 * maintenance sent, and when it arrived, in a record of its own; and the key of a review's probe,
 * which runs nothing, and when it was sent. WordPress's own spawn, whose route a filter can give
 * credentials or an address that the plugin's request would lack, carries a key of WordPress's and
 * shows nothing of the plugin's; a cron service's request carries none.
 */
final readonly class SelfRequests {

	/** Longest timeout of the request, in seconds, that the plugin takes from the filter. */
	public const float TIMEOUT = 5.0;

	/** Transient with the key of the last request that the plugin sent to the site itself. */
	public const string SENT = 'backups_for_restic_chain';

	/** Transient with the time at which a request that the plugin sent arrived last, and its key. */
	public const string ARRIVED = 'backups_for_restic_chained';

	/** Transient with the time at which one that it sent, or was to send, was last found not to come. */
	public const string MISSED = 'backups_for_restic_unchained';

	/** Transient with the time at which a review sent its probe, which it notes before the probe goes. */
	public const string ASKED = 'backups_for_restic_asked';

	/** Seconds for which a review that asked and saw nothing come keeps the next ones from asking. */
	public const float ASK_AGAIN = 3600.0;

	/** Transient with the key of the request that the last entry into maintenance sent, and the time at which it arrived. */
	public const string ENTRY = 'backups_for_restic_entry';

	/** Transient with the time at which a review sent its probe, and the probe's key. */
	public const string PROBE = 'backups_for_restic_probe';

	/** Seconds after its sending within which a probe that arrives counts. */
	public const float PROBE_SECONDS = 60.0;

	/**
	 * Keeps the record in the given store, the site's transients.
	 *
	 * @param \Closure(string):mixed        $read Reads a value, false where there is none.
	 * @param \Closure(string,?string):bool $write Keeps a value for a day, or removes it for null, and answers whether it did; for a removal, whether it took a value away.
	 */
	public function __construct( private \Closure $read, private \Closure $write ) {
	}

	/**
	 * Remembers the key of the request that the plugin sends now, before it is sent: it can
	 * arrive before the sending returns.
	 *
	 * @param string $key Its key.
	 */
	public function sent( string $key ): void {
		( $this->write )( self::SENT, $key );
	}

	/**
	 * Remembers the key of the request that the entry into a database exchange's maintenance
	 * sends now, before it is sent, in a record that no other request writes: whether that request
	 * came is known from it alone (missed()), whatever the plugin sends or what arrives after it.
	 *
	 * @param string $key Its key.
	 */
	public function entry_sent( string $key ): void {
		( $this->write )( self::ENTRY, $key );
	}

	/**
	 * Whether a request with the given key is the one that the last entry into maintenance sent,
	 * and none with that key began its tick or heartbeat yet (arrived()): the entry's record holds
	 * the key and no arrival.
	 *
	 * @param string $key The key that a request carries.
	 * @return bool Whether the entry's request is still awaited with that key.
	 */
	public function entry_awaited( string $key ): bool {
		[ $came, $entry ] = $this->entry();
		return null === $came && $entry === $key;
	}

	/**
	 * Remembers the key of the probe that a review sends now, and when, before it is sent: it can
	 * arrive before the sending returns (probed()). The probe is no request of the plugin's last
	 * key: it runs no event, and no tick or heartbeat notes it. Its key has the shape of
	 * probe_key(), which no key of WordPress's lock has, so that wp-cron.php can never find its
	 * lock holding it.
	 *
	 * @param string $key Its key.
	 * @param float  $now Unix time.
	 */
	public function probe( string $key, float $now ): void {
		( $this->write )( self::PROBE, sprintf( '%.6F', $now ) . ' ' . $key );
	}

	/**
	 * The key of a request that the plugin sends to the site itself to run its tick: the moment
	 * with 22 decimals, as WordPress makes the key of its lock for its own spawn (spawn_cron()) and
	 * wp-cron.php for a cron service's request.
	 *
	 * @param float $now Unix time.
	 * @return string Key.
	 */
	public static function key( float $now ): string {
		return sprintf( '%.22F', $now );
	}

	/**
	 * The key of a review's probe: the moment with 21 decimals, a shape that no key of WordPress's
	 * lock has (key()). wp-cron.php compares its lock and the request's key as strings, so the lock
	 * can never hold a probe's key, also where another process made a key in the same microsecond,
	 * and the probe runs nothing by construction. Until 2026-11-30 a probe's key had the shape of
	 * every other, and a probe that arrived while the lock held the same key ran the due events.
	 *
	 * @param float $now Unix time.
	 * @return string Key.
	 */
	public static function probe_key( float $now ): string {
		return sprintf( '%.21F', $now );
	}

	/**
	 * Records that the request that the plugin was to send now was not sent: the filter pointed it
	 * away from this site's wp-cron.php, or WordPress answered with an error. It will not arrive, so
	 * it is recorded as one that went missing, and its key no longer counts, in whichever record
	 * holds it. A request that the plugin could not even send is the plainest sign that the site
	 * does not reach itself now: the site counts as one that does not request itself until a request
	 * of the plugin's arrives again (a chained tick of any job, for one), and a review sends no
	 * probe meanwhile (Cron::ask()). A review's probe that was not sent is no exception, and leaves
	 * no note that the review asked, so that nothing but the record of the miss holds the next
	 * review back.
	 *
	 * @param string|null $key Its key, or null where it never had one that was remembered.
	 * @param float       $now Unix time.
	 */
	public function unsent( ?string $key, float $now ): void {
		if ( null !== $key && ( $this->read )( self::SENT ) === $key ) {
			( $this->write )( self::SENT, null );
		}
		if ( null !== $key && $this->entry()[1] === $key ) {
			( $this->write )( self::ENTRY, null );
		}
		if ( null !== $key && self::pair( ( $this->read )( self::PROBE ) )[1] === $key ) {
			( $this->write )( self::PROBE, null );
			( $this->write )( self::ASKED, null );
		}
		( $this->write )( self::MISSED, sprintf( '%.6F', $now ) );
	}

	/**
	 * Records the arrival of a request to wp-cron.php whose tick or heartbeat begins, which
	 * WordPress runs only while its lock holds the request's key, or, in the first request with the
	 * key of the entry's request that the maintenance admitted, whatever the lock holds
	 * (Cron::entry_request()), at the time at which that request began: where it carries the key of
	 * the last request that the plugin sent, as an arrival of the plugin's requests; and where it
	 * carries the key of the request that the last entry into maintenance sent, in that entry's
	 * record, whatever the plugin sent since. The first record of a key stays: a second note of it,
	 * as by the request's heartbeat and then its tick, writes nothing, so that no note that comes
	 * later in the request makes it count as one that arrived after a confirmation that it began
	 * before. Until 2026-11-30 each note wrote the moment at which it ran. And the record of the
	 * last arrival only moves forward (forward()): a request that began before the arrival that it
	 * holds counts, and changes nothing. One consequence, on the safe side: a miss that another
	 * process records while such a request boots then counts as later than its arrival, so the site
	 * counts as one that does not request itself until the next arrival.
	 *
	 * @param string $key The key that the request carries, empty for none.
	 * @param float  $began Unix time at which the request began.
	 * @return bool Whether it was a request of the plugin's.
	 */
	public function arrived( string $key, float $began ): bool {
		if ( '' === $key ) {
			return false;
		}
		[ $came, $entry ] = $this->entry();
		if ( $entry === $key && null === $came ) {
			( $this->write )( self::ENTRY, sprintf( '%.6F', $began ) . ' ' . $key );
		}
		if ( ( $this->read )( self::SENT ) !== $key ) {
			return $entry === $key;
		}
		if ( $this->arrival()[1] !== $key && $this->forward( $key, $began ) ) {
			// A review may ask again: something arrived.
			( $this->write )( self::ASKED, null );
		}
		return true;
	}

	/**
	 * Writes an arrival into the record of the last one where the request began later than the
	 * arrival that the record holds, or it holds none: the record only moves forward, so that a
	 * request noted late, as a probe whose request was held up before it booted, never takes the
	 * place of one that began after it, and requests_itself() never forgets an arrival after a
	 * given time that it knew. It looks and then writes, and a transient has no step that does
	 * both: two notes that overlap, each between its look and its write, can both find the record
	 * older than their own request, and the one that writes last stays, which can be the earlier
	 * arrival. That stretch is a moment, and as long as a request is held up in it. The cost is
	 * on the safe side: a job that needed the later arrival waits for a driver or for the next
	 * arrival; it is left so. Until 2026-11-30 the last note won.
	 *
	 * @param string $key The request's key.
	 * @param float  $began Unix time at which the request began.
	 * @return bool Whether it wrote.
	 */
	private function forward( string $key, float $began ): bool {
		$last = $this->arrival()[0];
		if ( null !== $last && $began <= $last ) {
			return false;
		}
		( $this->write )( self::ARRIVED, sprintf( '%.6F', $began ) . ' ' . $key );
		return true;
	}

	/**
	 * Records the arrival of a review's probe, as its request boots: where that request carries
	 * the key of the review's last probe exactly and began within PROBE_SECONDS of the probe's
	 * sending, as an arrival of the plugin's requests at the time at which it began, written where
	 * that is later than the arrival that the record holds (forward()); it counts either way, and a
	 * review may ask again. Once: the
	 * record of the probe goes with its first request, whether that one counted or came too late,
	 * and the removal is the claim. Two requests that carry the key in the same moment can both
	 * read the record before either removes it; only the one whose own removal took the record
	 * away counts, as the site's transients tell: delete_transient() answers so, its DELETE in the
	 * options table affects the row for one caller only, and an object cache's delete answers
	 * whether it found the key. Where a cache cannot tell and answers yes to every caller, both
	 * count, the later one with its own start, which can lie after a confirmation that the first
	 * began before; where it answers no although it took the key, the probe counts for nothing, as
	 * one that did not come within its minute. The claim does not look at the key: between two
	 * requests that both read probe A's record, a review that passed its look before the first of
	 * them counted can write probe B's, and the second request's removal then takes B's record and
	 * counts A's request again. That needs three parties whose steps overlap: the second request
	 * stands between its reading of the record and its removal, a moment, and as long as the
	 * request is held up there, while the first counts and the review writes. Two requests with a
	 * probe's key come only from a duplicate or from one who knows the key. The second counts by
	 * its own start, which the minute of probe A's sending still bounds, with a key that docs/03
	 * already lets count once within that minute for one who knows it. Probe B's record is gone,
	 * so B's own request counts for nothing, and B's review can take the arrival that the second
	 * request wrote for its answer. A record under a name per key would close it, and would leave
	 * uninstall with names that it cannot list; it is left so. The probe runs no event, so this is
	 * the only place that sees it. Until 2026-11-30 every request that read the record before it
	 * went counted.
	 *
	 * @param string $key The key that the request carries, as it was sent.
	 * @param float  $began Unix time at which the request began.
	 * @return bool Whether it counted.
	 */
	public function probed( string $key, float $began ): bool {
		[ $sent, $probe ] = self::pair( ( $this->read )( self::PROBE ) );
		if ( $probe !== $key || null === $sent ) {
			return false;
		}
		if ( ! ( $this->write )( self::PROBE, null ) || $began - $sent >= self::PROBE_SECONDS ) {
			return false;
		}
		// It counts, and a review may ask again, also where the record holds a later arrival.
		$this->forward( $key, $began );
		( $this->write )( self::ASKED, null );
		return true;
	}

	/**
	 * Records that a review sends its probe now, before the probe goes, so that a review in the
	 * same moment finds the note and sends none (may_ask()). It records no miss: the probe may
	 * still come, and its arrival then counts and removes the note. What is left is a window of
	 * milliseconds between a review's look at the note and its own note, in which a second review
	 * sends a second probe and waits for it as the first does; no lock is taken for it.
	 *
	 * @param float $now Unix time.
	 */
	public function asked( float $now ): void {
		( $this->write )( self::ASKED, sprintf( '%.6F', $now ) );
	}

	/**
	 * Whether a review may send a probe to the site itself to learn whether it requests itself:
	 * not within ASK_AGAIN seconds after one was sent (asked()), unless an arrival of a request of
	 * the plugin's came since. On a host that drops such requests, only the first review of the
	 * hour pays for the look.
	 *
	 * @param float $now Unix time.
	 * @return bool Whether it may.
	 */
	public function may_ask( float $now ): bool {
		$asked = self::moment( ( $this->read )( self::ASKED ) );
		return null === $asked || $now < $asked || $now - $asked >= self::ASK_AGAIN;
	}

	/**
	 * Whether the plugin's requests to the site itself arrive. True where one arrived at or after
	 * the given time and none went missing since; false where the last that went missing did so
	 * after the last arrival; null where neither is known.
	 *
	 * @param float $since Unix time from which on an arrival counts.
	 * @return bool|null What is known.
	 */
	public function requests_itself( float $since ): ?bool {
		[ $arrived ] = $this->arrival();
		$missed      = self::moment( ( $this->read )( self::MISSED ) );
		if ( null !== $missed && ( null === $arrived || $missed >= $arrived ) ) {
			return false;
		}
		return null !== $arrived && $arrived >= $since ? true : null;
	}

	/**
	 * Records that a request that the plugin sent did not come where that is so: the one with the
	 * given key, which the entry into maintenance sent, where the entry's record does not show its
	 * arrival, whatever else the plugin sent or arrived meanwhile; or, without a key, those that it
	 * sent since the given time, where none arrived since.
	 *
	 * @param string|null $key The key of the request that the entry sent, or null for every one since the time.
	 * @param float       $since Unix time from which on an arrival counts without a key.
	 * @param float       $now Unix time.
	 * @return bool Whether it recorded that one went missing.
	 */
	public function missed( ?string $key, float $since, float $now ): bool {
		if ( null === $key ) {
			[ $arrived ] = $this->arrival();
			$came        = null !== $arrived && $arrived >= $since;
		} else {
			[ $arrived, $entry ] = $this->entry();
			$came                = null !== $arrived && $entry === $key;
		}
		if ( $came ) {
			return false;
		}
		( $this->write )( self::MISSED, sprintf( '%.6F', $now ) );
		return true;
	}

	/**
	 * The time at which a request began, as PHP took it when the request came: REQUEST_TIME_FLOAT,
	 * or, where that is no number, REQUEST_TIME, in whole seconds, which is never later than the
	 * start. Null where neither is a number: an unknown start proves nothing, and no arrival is
	 * recorded for such a request. Until 2026-11-30 the moment of the note stood in for it, which
	 * could be later than a confirmation that the request began before.
	 *
	 * @param array<mixed> $server The request's server variables ($_SERVER).
	 * @return float|null Unix time, or null where it is not known.
	 */
	public static function began( array $server ): ?float {
		$began = $server['REQUEST_TIME_FLOAT'] ?? null;
		if ( is_float( $began ) || is_int( $began ) ) {
			return (float) $began;
		}
		$began = $server['REQUEST_TIME'] ?? null;
		return is_int( $began ) ? (float) $began : null;
	}

	/**
	 * The last arrival that arrived() or probed() recorded.
	 *
	 * @return array{0:float|null,1:string|null} Its time and key, or nulls for none.
	 */
	private function arrival(): array {
		return self::pair( ( $this->read )( self::ARRIVED ) );
	}

	/**
	 * The request that the last entry into maintenance sent (entry_sent()), and when it arrived.
	 *
	 * @return array{0:float|null,1:string|null} The time of its arrival, or null where it has not arrived, and its key, or null for none.
	 */
	private function entry(): array {
		$stored = ( $this->read )( self::ENTRY );
		if ( is_string( $stored ) && 1 === preg_match( '/\A[0-9]{1,12}\.[0-9]{1,22}\z/', $stored ) ) {
			return [ null, $stored ];
		}
		return self::pair( $stored );
	}

	/**
	 * A time and a key, as the record stores an arrival or a probe.
	 *
	 * @param mixed $stored Stored value.
	 * @return array{0:float|null,1:string|null} The time and the key, or nulls for none.
	 */
	private static function pair( mixed $stored ): array {
		if ( ! is_string( $stored ) || 1 !== preg_match( '/\A([0-9]{1,12}\.[0-9]{6}) ([0-9]{1,12}\.[0-9]{1,22})\z/', $stored, $parts ) ) {
			return [ null, null ];
		}
		return [ (float) $parts[1], $parts[2] ];
	}

	/**
	 * A time that missed() or asked() stored.
	 *
	 * @param mixed $stored Stored value.
	 * @return float|null Unix time, or null for none.
	 */
	private static function moment( mixed $stored ): ?float {
		return is_string( $stored ) && 1 === preg_match( '/\A[0-9]{1,12}\.[0-9]{6}\z/', $stored ) ? (float) $stored : null;
	}

	/**
	 * The request to send, from what the cron_request filter returned for the plugin's request,
	 * as WordPress gives it its own: an address of this site's wp-cron.php that still carries the
	 * request's key, and arguments. The plugin takes an address with http or https, the host of
	 * the site's address or a loopback address (localhost, 127.0.0.0/8, ::1) with any port, the
	 * path of the site's wp-cron.php and the key as doing_wp_cron, beside any other parameter;
	 * and of the arguments the headers, the cookies, sslverify, user-agent and a timeout of at most
	 * TIMEOUT seconds; not httpversion, which WordPress does not pass on to the transport, so that
	 * taking it would change nothing. It never reads the answer, whatever the filter says, follows
	 * no redirect, as no request of the plugin's does, so that an answer of the site cannot send it
	 * to an address that was never checked here, and takes no other argument; with cURL,
	 * WordPress's transport where PHP has the extension, the sending still holds the request that
	 * sends it until wp-cron.php ends its answer or the timeout passes (Cron::chain()). Where the
	 * filter points the request anywhere else or changes its key, nothing is sent: such a request
	 * would not run this site's next tick.
	 *
	 * @param mixed  $filtered What the cron_request filter returned.
	 * @param string $key The request's key, the lock that WordPress keeps for the run it starts.
	 * @param string $cron The address of the site's wp-cron.php (site_url( 'wp-cron.php' )).
	 * @return array{url:string,args:array{timeout:float,headers?:array<mixed>|string,cookies?:array<mixed>,sslverify?:bool,user-agent?:string,blocking:false,redirection:0}}|null The address and the arguments, or null if nothing is to be sent.
	 */
	public static function accepted( mixed $filtered, string $key, string $cron ): ?array {
		$url  = is_array( $filtered ) ? ( $filtered['url'] ?? null ) : null;
		$args = is_array( $filtered ) ? ( $filtered['args'] ?? [] ) : null;
		if ( ! is_string( $url ) || ! is_array( $args ) ) {
			return null;
		}
		$parts = parse_url( $url );
		$site  = parse_url( $cron );
		if ( ! is_array( $parts ) || ! is_array( $site ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] ?? '' );
		if ( '' === $host || ( strtolower( $site['host'] ?? '' ) !== $host && ! self::loopback( $host ) ) ) {
			return null;
		}
		parse_str( $parts['query'] ?? '', $query );
		if ( ( $parts['path'] ?? '' ) !== ( $site['path'] ?? '' ) || ( $query['doing_wp_cron'] ?? null ) !== $key ) {
			return null;
		}
		$timeout = $args['timeout'] ?? null;
		$taken   = [ 'timeout' => is_int( $timeout ) || is_float( $timeout ) ? max( 0.01, min( self::TIMEOUT, (float) $timeout ) ) : 0.01 ];
		if ( isset( $args['headers'] ) && ( is_array( $args['headers'] ) || is_string( $args['headers'] ) ) ) {
			$taken['headers'] = $args['headers'];
		}
		if ( isset( $args['cookies'] ) && is_array( $args['cookies'] ) ) {
			$taken['cookies'] = $args['cookies'];
		}
		if ( isset( $args['sslverify'] ) && is_bool( $args['sslverify'] ) ) {
			$taken['sslverify'] = $args['sslverify'];
		}
		if ( isset( $args['user-agent'] ) && is_string( $args['user-agent'] ) ) {
			$taken['user-agent'] = $args['user-agent'];
		}
		$taken['blocking']    = false;
		$taken['redirection'] = 0;
		return [
			'url'  => $url,
			'args' => $taken,
		];
	}

	/**
	 * Whether a host names this server's loopback interface.
	 *
	 * @param string $host Host of an address, in lower case; an IPv6 address in brackets.
	 * @return bool Whether it does.
	 */
	private static function loopback( string $host ): bool {
		if ( 'localhost' === $host || '[::1]' === $host ) {
			return true;
		}
		return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && str_starts_with( $host, '127.' );
	}
}
