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

defined( 'ABSPATH' ) || exit;

/**
 * What the database cannot tell: this plugin's path in the list of active plugins, the
 * capabilities that a database restore needs of its administrator, whether WordPress finds
 * the file of a plugin path, whether a path names another copy of this plugin, and whether
 * this request is one that WordPress booted in the maintenance of a job and that the
 * maintenance gate admitted. WordPress supplies all five (Container::database_changes()).
 */
final readonly class ExchangeSite {

	/**
	 * Holds the answers of this installation.
	 *
	 * @param string|null             $plugin This plugin's path in active_plugins, or null if WordPress loads it otherwise.
	 * @param \Closure():list<string> $capabilities The configured backup capability and the four that a database restore adds.
	 * @param \Closure(string):bool   $installed Whether WordPress would load a path of active_plugins: valid, a PHP file, present.
	 * @param \Closure(string):bool   $copy Whether a path of active_plugins other than this plugin's names a copy of this plugin: by the plugin header of its file on the site, or by the name of its main file where it has none.
	 * @param \Closure(string):bool   $admitted Whether the maintenance of this job admitted this request when WordPress booted it, so that it loads only this plugin (FileMaintenanceGate::admitted_for()).
	 */
	public function __construct( public ?string $plugin, public \Closure $capabilities, public \Closure $installed, public \Closure $copy, public \Closure $admitted ) {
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
