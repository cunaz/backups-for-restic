<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Secrets;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Secrets\Secret;
use BackupsForRestic\Secrets\SessionControl;

/**
 * The control of a login session (GitHub issue #93): one value per session, derived from the key
 * material, the user and the session token.
 */
final class SessionControlTest extends TestCase {

	/** A session token as WordPress makes it: wp_generate_password( 43, false, false ). */
	private const string SESSION = 'Qx7pLrT2vWm9sKdN4hYcBzA8eFgJ3uXo6iR1tE5wVnM';

	private const string MATERIAL = 'auth key of the tests|secure auth key|logged in key|nonce key|salts';

	public function test_the_same_input_gives_the_same_value_of_64_lower_case_hexadecimal_digits(): void {
		$value = SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL, 1, self::SESSION );
		self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $value );
		self::assertSame( $value, SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL, 1, self::SESSION ), 'Every answer of the session sets the same value.' );
	}

	public function test_another_user_session_label_or_key_gives_another_value(): void {
		$values = [
			'the value'       => SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL, 1, self::SESSION ),
			'another user'    => SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL, 2, self::SESSION ),
			'another session' => SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL, 1, strrev( self::SESSION ) ),
			'another label'   => SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL . '/another', 1, self::SESSION ),
			'another key'     => SessionControl::derive( new Secret( self::MATERIAL . 'x' ), SessionControl::LABEL, 1, self::SESSION ),
			'no key material' => SessionControl::derive( new Secret( '' ), SessionControl::LABEL, 1, self::SESSION ),
			// Without the length of each part, "…1" + "2" and "…" + "12" would be one message.
			'the parts moved' => SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL . '1', 2, self::SESSION ),
			'user 12'         => SessionControl::derive( new Secret( self::MATERIAL ), SessionControl::LABEL, 12, self::SESSION ),
		];
		self::assertCount( count( $values ), array_unique( $values ), (string) json_encode( $values ) );
	}

	/**
	 * Where wp-config.php defines no salt, the key material is empty: the value still differs
	 * between sessions and users and has its form, as its secrecy rests on the session token.
	 */
	public function test_empty_key_material_still_gives_a_value_of_its_own_per_session_and_user(): void {
		$none   = new Secret( '' );
		$values = [
			SessionControl::derive( $none, SessionControl::LABEL, 1, self::SESSION ),
			SessionControl::derive( $none, SessionControl::LABEL, 2, self::SESSION ),
			SessionControl::derive( $none, SessionControl::LABEL, 1, strrev( self::SESSION ) ),
		];
		foreach ( $values as $value ) {
			self::assertMatchesRegularExpression( '/\A[0-9a-f]{64}\z/', $value );
		}
		self::assertCount( 3, array_unique( $values ) );
	}

	/**
	 * WordPress keeps the SHA-256 of the session token in the user's metadata (WP_Session_Tokens):
	 * the value is not that, with or without key material, and holds no part of the token.
	 */
	public function test_the_value_is_not_what_wordpress_stores_for_the_session(): void {
		foreach ( [ new Secret( self::MATERIAL ), new Secret( '' ) ] as $key ) {
			$value = SessionControl::derive( $key, SessionControl::LABEL, 1, self::SESSION );
			self::assertNotSame( hash( 'sha256', self::SESSION ), $value );
			self::assertStringNotContainsString( self::SESSION, $value );
		}
	}

	/** The message as the derivation forms it, so that a change of the form shows. */
	public function test_the_message_gives_each_part_with_its_length(): void {
		self::assertSame(
			hash_hmac( 'sha256', '5:label,2:12,7:session,', 'key' ),
			SessionControl::derive( new Secret( 'key' ), 'label', 12, 'session' )
		);
	}
}
