<?php
/**
 * What a database review and exchange need to know about the WordPress installation.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Jobs\Apply;

use BackupsForRestic\Database\Restore\Continuity;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Jobs\Job;

defined( 'ABSPATH' ) || exit;

/**
 * What the database cannot tell: this plugin's path in the list of active plugins, the
 * capabilities that a database restore needs of its administrator, whether WordPress finds
 * the file of a plugin path, whether a path names another copy of this plugin, whether this
 * request is one that WordPress booted in the maintenance of a job and that the maintenance
 * gate admitted, whether the plugin's requests to the site itself arrive, which request comes at
 * once to run an exchange if this one puts the site into maintenance for it, the request that the
 * site sends to itself for it, and what is known when that request did not come. WordPress
 * supplies all nine (Container::database_changes()).
 */
final readonly class ExchangeSite {

	/**
	 * Holds the answers of this installation.
	 *
	 * @param string|null                  $plugin This plugin's path in active_plugins, or null if WordPress loads it otherwise.
	 * @param \Closure():list<string>      $capabilities The configured backup capability and the four that a database restore adds.
	 * @param \Closure(string):bool        $installed Whether WordPress would load a path of active_plugins: valid, a PHP file, present.
	 * @param \Closure(string):bool        $copy Whether a path of active_plugins other than this plugin's names a copy of this plugin: by the plugin header of its file on the site, or by the name of its main file where it has none.
	 * @param \Closure(string):bool        $admitted Whether the maintenance of this job admitted this request when WordPress booted it, so that it loads only this plugin (FileMaintenanceGate::admitted_for()).
	 * @param \Closure(Job):?bool          $requests Whether a request that the plugin sent to the site itself arrived since the job was confirmed, and none went missing since: true, false where one went missing or chaining is off, null where neither is known (Cron::requests_itself()). The tick that may put the site into maintenance for the job's exchange asks once, and its driver and the request that it sends rest on that answer.
	 * @param \Closure(Job,bool):?string   $driver Which request the plugin starts at once, in the maintenance that this request would enter for the job's exchange, to run it there: page (this request is a tick of the admin page with the job's control token, whose next tick follows at once), command (this plugin's WP-CLI command at a terminal, whose operator runs it again), loopback (the site requests itself, as the answer of $requests given says, and the entry sends the request: $chain), or null for none.
	 * @param \Closure(Job):?string        $chain Sends the request that the site sends to itself to run the next tick (Cron::chain()), and answers with its key, or null if none was sent. The tick that puts the site into maintenance for the job's exchange calls it once, whatever its driver, where the site requests itself.
	 * @param \Closure(?string,float):void $missed Records that a request that the plugin sent to the site itself did not come where that is so: the one with the given key, or without a key every one since the given time; the job ended without a request that could run its exchange (database_exchange_unadmitted). Until one arrives again, no entry counts on such a request (Cron::requests_itself()).
	 */
	public function __construct( public ?string $plugin, public \Closure $capabilities, public \Closure $installed, public \Closure $copy, public \Closure $admitted, public \Closure $requests, public \Closure $driver, public \Closure $chain, public \Closure $missed ) {
	}

	/**
	 * The entries of a list of active plugins that name another copy of this plugin, in the
	 * list's order. This plugin's own path is never one.
	 *
	 * @param list<string> $entries Paths of a list of active plugins.
	 * @return list<string> Copies.
	 */
	public function copies( array $entries ): array {
		return array_values( array_filter( $entries, fn ( string $path ): bool => $path !== $this->plugin && true === ( $this->copy )( $path ) ) );
	}

	/**
	 * The capabilities and the path, checked.
	 *
	 * @return Continuity What an exchange has to leave working.
	 * @throws InvalidArgument If a capability name or the path is not one that the review reads.
	 */
	public function continuity(): Continuity {
		return Continuity::of( ( $this->capabilities )(), $this->plugin );
	}
}
