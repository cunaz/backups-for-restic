<?php
/**
 * The current settings.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Settings;

use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\ValidationFailed;

defined( 'ABSPATH' ) || exit;

/**
 * An immutable, validated set of all settings, flat by dotted path. Values that are missing
 * or invalid in storage fall back to their defaults, so reading settings never fails.
 *
 * A wp-config.php constant of Schema::CONSTANTS sets its field and wins over the stored value.
 * It passes the field's own checks, as a value saved on the settings page does. One that fails
 * them still wins: the field keeps its default, which is empty, never the stored value, and the
 * constant is listed in $invalid_constants. The jobs that need the repository, its access and
 * the recovery kit then refuse with the code constant_invalid, and the Environment tab shows it
 * (Doctor), so that the plugin never runs with part of its connection taken from the constant
 * and part from somewhere else.
 */
final readonly class Settings {

	/**
	 * Creates the settings; use SettingsStore or with().
	 *
	 * @param array<string, mixed>  $values            Canonical values by dotted path, complete.
	 * @param list<string>          $overridden        Paths set by wp-config.php constants.
	 * @param array<string, string> $invalid_constants Constants that failed their field's checks, with the error code of the check, by constant name.
	 */
	private function __construct( private array $values, public array $overridden, public array $invalid_constants = [] ) {
	}

	/**
	 * Builds settings from stored values, falling back to defaults field by field.
	 *
	 * @param array<string, mixed> $stored    Stored values by dotted path.
	 * @param array<string, mixed> $constants Defined override constants by constant name: the text of a scalar value, any other value as it is. An empty text and null count as not defined.
	 * @return self Settings.
	 */
	public static function from_stored( array $stored, array $constants = [] ): self {
		$fields = Schema::fields();
		$values = [];
		foreach ( $fields as $path => $field ) {
			try {
				$values[ $path ] = array_key_exists( $path, $stored ) ? $field->normalize( $stored[ $path ] ) : $field->fallback;
			} catch ( InvalidArgument ) {
				$values[ $path ] = $field->fallback;
			}
		}
		$overridden = [];
		$invalid    = [];
		foreach ( Schema::CONSTANTS as $path => $constant ) {
			if ( ! isset( $constants[ $constant ] ) || '' === $constants[ $constant ] ) {
				continue;
			}
			$overridden[] = $path;
			try {
				$values[ $path ] = $fields[ $path ]->normalize( $constants[ $constant ] );
			} catch ( InvalidArgument $error ) {
				$values[ $path ]      = $fields[ $path ]->fallback;
				$code                 = $error->context()['code'] ?? null;
				$invalid[ $constant ] = is_string( $code ) ? $code : 'invalid';
			}
		}
		return new self( $values, $overridden, $invalid );
	}

	/**
	 * Returns new settings with validated changes. Overridden fields cannot change.
	 *
	 * @param array<string, mixed> $changes New values by dotted path.
	 * @return self Settings.
	 * @throws ValidationFailed With one error code per invalid path.
	 */
	public function with( array $changes ): self {
		$fields = Schema::fields();
		$values = $this->values;
		$errors = [];
		foreach ( $changes as $path => $value ) {
			if ( ! isset( $fields[ $path ] ) ) {
				$errors[ $path ] = [ 'code' => 'unknown_setting' ];
				continue;
			}
			if ( in_array( $path, $this->overridden, true ) ) {
				$errors[ $path ] = [ 'code' => 'defined_in_wp_config' ];
				continue;
			}
			try {
				$values[ $path ] = $fields[ $path ]->normalize( $value );
			} catch ( InvalidArgument $e ) {
				$errors[ $path ] = $e->context();
			}
		}
		// The one rule that spans two fields. It is checked when either changes, so that a pair
		// stored before the rule existed does not block every other setting; forget jobs check
		// it again before they delete anything.
		$within = $values['retention.keep.within'] ?? null;
		$last   = $values['retention.keep.last'] ?? null;
		$floor  = array_key_exists( 'retention.keep.within', $changes ) ? 'retention.keep.within' : 'retention.keep.last';
		if ( array_key_exists( $floor, $changes ) && ! isset( $errors['retention.keep.within'] ) && ! isset( $errors['retention.keep.last'] ) && is_string( $within ) && is_int( $last ) && ! Schema::retention_floor( $within, $last ) ) {
			$errors[ $floor ] = [ 'code' => 'retention_floor' ];
		}
		if ( [] !== $errors ) {
			ValidationFailed::raise_for( $errors );
		}
		return new self( $values, $this->overridden, $this->invalid_constants );
	}

	/**
	 * All values, for storage and the REST API.
	 *
	 * @return array<string, mixed> Values by dotted path.
	 */
	public function to_array(): array {
		return $this->values;
	}

	/**
	 * Values to store: everything except fields that constants override.
	 *
	 * @return array<string, mixed> Values by dotted path.
	 */
	public function to_stored(): array {
		return array_diff_key( $this->values, array_flip( $this->overridden ) );
	}

	/**
	 * Reads a text or choice setting.
	 *
	 * @param string $path Dotted path.
	 * @return string Value.
	 */
	public function string( string $path ): string {
		$value = $this->values[ $path ] ?? null;
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Reads an integer setting.
	 *
	 * @param string $path Dotted path.
	 * @return int Value.
	 */
	public function int( string $path ): int {
		$value = $this->values[ $path ] ?? null;
		return is_int( $value ) ? $value : 0;
	}

	/**
	 * Reads a boolean setting.
	 *
	 * @param string $path Dotted path.
	 * @return bool Value.
	 */
	public function bool( string $path ): bool {
		return true === ( $this->values[ $path ] ?? null );
	}

	/**
	 * Reads a list setting.
	 *
	 * @param string $path Dotted path.
	 * @return list<string> Value.
	 */
	public function list( string $path ): array {
		$value = $this->values[ $path ] ?? null;
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : [];
	}

	/**
	 * Refuses to go on with settings of which a wp-config.php constant failed the checks of its
	 * setting: the plugin would otherwise run with part of its connection unset.
	 *
	 * @throws InvalidArgument With the code constant_invalid and the names of the constants.
	 */
	public function refuse_invalid_constants(): void {
		if ( [] !== $this->invalid_constants ) {
			InvalidArgument::raise(
				'A constant in wp-config.php fails the checks of its setting.',
				[
					'code'      => 'constant_invalid',
					'constants' => implode( ', ', array_keys( $this->invalid_constants ) ),
				]
			);
		}
	}

	/**
	 * Whether a wp-config.php constant sets the field.
	 *
	 * @param string $path Dotted path.
	 * @return bool True if overridden.
	 */
	public function is_overridden( string $path ): bool {
		return in_array( $path, $this->overridden, true );
	}
}
