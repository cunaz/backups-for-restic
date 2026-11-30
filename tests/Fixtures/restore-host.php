<?php
/**
 * PHP functions as a host shows them to the classes of BackupsForRestic\Restore, for
 * tests/Unit/Restore/PlannerHostTest.php: a host whose disable_functions leaves some of them
 * undefined, a PHP that runs as root, and an intl extension that lacks a constant.
 *
 * Namespaced code that calls a function without a leading backslash gets the function of its own
 * namespace when one exists, and PHP keeps the function that it found for each call once the call
 * ran. So only a test that PHPUnit runs in a process of its own loads this file, before any class
 * of that namespace has called these functions; the class under test is then the one that process
 * loaded, a mutated one under Infection too. $GLOBALS['backups_for_restic_test_host'] describes the
 * host: 'disabled' lists the functions it leaves undefined, 'euid' is the effective user that
 * posix_geteuid() reports, and 'undefined' lists the constants that it does not define.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Restore;

/**
 * Whether the host defines a function, as function_exists() answers where some are disabled.
 *
 * @param string $name Function.
 * @return bool Whether it is defined.
 */
function function_exists( string $name ): bool {
	$disabled = $GLOBALS['backups_for_restic_test_host']['disabled'] ?? [];
	return ! in_array( $name, $disabled, true ) && \function_exists( $name );
}

/**
 * Whether the host defines a constant.
 *
 * @param string $name Constant, or a class constant as Class::NAME.
 * @return bool Whether it is defined.
 */
function defined( string $name ): bool {
	$undefined = $GLOBALS['backups_for_restic_test_host']['undefined'] ?? [];
	return ! in_array( $name, $undefined, true ) && \defined( $name );
}

/**
 * The effective user of this process, as the host reports it.
 *
 * @return int User ID.
 */
function posix_geteuid(): int {
	return $GLOBALS['backups_for_restic_test_host']['euid'] ?? \posix_geteuid();
}
