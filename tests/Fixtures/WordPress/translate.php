<?php
// The WordPress functions that Messages calls, for a unit test in a process of its own.
declare( strict_types=1 );

/**
 * Returns the text untranslated.
 *
 * @param string $text Text.
 * @param string $domain Text domain.
 */
function __( string $text, string $domain = 'default' ): string {
	return $text;
}

/**
 * Returns the singular or the plural untranslated, as WordPress does for English.
 *
 * @param string $single Singular.
 * @param string $plural Plural.
 * @param int    $number Number that decides.
 * @param string $domain Text domain.
 */
function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	return 1 === $number ? $single : $plural;
}
