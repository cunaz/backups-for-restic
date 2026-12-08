<?php
/**
 * The control of a login session over the jobs that it confirms.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * The value with which the browser of one WordPress login session passes the maintenance of each
 * live change that the session confirms (GitHub issue #93, docs/03-security-and-threat-model.md
 * §9): derived, neither drawn nor stored, so that every answer of the session sets the same
 * value and a late answer of the session cannot replace the control of a running job with
 * another.
 *
 * It is an HMAC-SHA256 over a label of its own, the user ID and the login session's token, keyed
 * with the key material of the plugin's secret store (the salt constants of wp-config.php, as
 * they are, empty where none is defined). Its secrecy rests on the session token, which only the
 * browser's HttpOnly login cookies hold; WordPress keeps the token's SHA-256 alone, from which
 * the value cannot be computed. The key material is a second factor where it exists. The label in
 * the message keeps the value apart from every other use of the key material and from anything
 * that WordPress stores or sends for the session.
 */
final class SessionControl {

	/** The label of this derivation. */
	public const string LABEL = 'backups-for-restic/control-of-a-login-session/v1';

	/** Static only. */
	private function __construct() {}

	/**
	 * Derives the control of a login session. Each part of the message goes with its length in
	 * bytes, so that no two different inputs give the same message.
	 *
	 * @param Secret $key     Key material, possibly empty.
	 * @param string $label   Label of the derivation (LABEL).
	 * @param int    $user    WordPress user ID.
	 * @param string $session The login session's token (wp_get_session_token()).
	 * @return string 64 lower-case hexadecimal digits.
	 */
	public static function derive( Secret $key, string $label, int $user, #[\SensitiveParameter] string $session ): string {
		$message = '';
		foreach ( [ $label, (string) $user, $session ] as $part ) {
			$message .= strlen( $part ) . ':' . $part . ',';
		}
		return hash_hmac( 'sha256', $message, $key->reveal() );
	}
}
