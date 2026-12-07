<?php
/**
 * What a database exchange has to leave working on the site.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Database\Restore;

use BackupsForRestic\Exception\InvalidArgument;

defined( 'ABSPATH' ) || exit;

/**
 * The generation that an exchange brings live keeps its own roles and its own list of active
 * plugins (ADR 0043, decision 5). Three things must hold in it all the same, or nobody could
 * finish, report or undo the exchange: the approving administrator, whose account the exchange
 * keeps, has every capability that a database restore needs under that generation's roles,
 * this plugin is in that generation's list of active plugins, and no other copy of this plugin
 * is: two copies would load each other's code.
 */
final readonly class Continuity {

	/**
	 * Holds checked names.
	 *
	 * @param list<string> $capabilities Capabilities that the approving administrator keeps.
	 * @param string|null  $plugin This plugin's path in active_plugins, null if WordPress loads it otherwise.
	 * @param list<string> $copies Paths of other copies of this plugin that the list names and the exchange leaves out of it.
	 */
	private function __construct( public array $capabilities, public ?string $plugin, public array $copies ) {
	}

	/**
	 * Checks the names before an exchange relies on them.
	 *
	 * @param mixed       $capabilities Capability names, from WordPress or from a job document.
	 * @param string|null $plugin This plugin's path in active_plugins, null if WordPress loads it otherwise.
	 * @param mixed       $copies Paths of other copies of this plugin, from the review or from a job document.
	 * @return self Requirements.
	 * @throws InvalidArgument If no capability is named, or a name or a path is not one that the review reads.
	 */
	public static function of( mixed $capabilities, ?string $plugin, mixed $copies = [] ): self {
		if ( ! is_array( $capabilities ) || [] === $capabilities || ! array_is_list( $capabilities ) || ( null !== $plugin && ! PluginList::entry( $plugin ) ) ) {
			throw new InvalidArgument( 'A database exchange needs the capabilities of its administrator and a valid plugin path.' );
		}
		if ( ! is_array( $copies ) || ! array_is_list( $copies ) ) {
			throw new InvalidArgument( 'A database exchange needs a list of the other copies of this plugin.' );
		}
		foreach ( $copies as $copy ) {
			if ( ! is_string( $copy ) || ! PluginList::entry( $copy ) || $copy === $plugin ) {
				throw new InvalidArgument( 'A copy of this plugin that a database exchange leaves out has an invalid path.' );
			}
		}
		$names = [];
		foreach ( $capabilities as $name ) {
			if ( ! is_string( $name ) || ! RoleMap::name( $name ) ) {
				throw new InvalidArgument( 'A capability that a database exchange checks has an invalid name.' );
			}
			$names[ $name ] = $name;
		}
		return new self( array_values( $names ), $plugin, array_values( array_unique( $copies ) ) );
	}
}
