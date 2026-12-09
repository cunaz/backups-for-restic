<?php
/**
 * The search for the key file that a password opens.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

use BackupsForRestic\Crypto\ScryptParameters;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\UnsupportedRepository;
use BackupsForRestic\Exception\WrongPassword;
use BackupsForRestic\Format\KeyFile;

defined( 'ABSPATH' ) || exit;

/**
 * Which key files a password is tried on, and what the search met where none opened (#95).
 *
 * The restic 0.20.0 client tries at most 20 key files, in the order in which the server lists
 * them, and stops at the first one that it cannot read or derive a key for (maxKeys in
 * internal/global/global.go, searchKey() in internal/repository/key.go). The plugin tries the
 * same key files, but skips one that it cannot use and counts it: one whose scrypt parameters
 * are beyond what it computes (ScryptParameters), and a damaged one, which is not a key file of
 * restic's form. So a repository opens with the password if one of these key files that the
 * plugin can use accepts it, and where none does, the refusal says what the search met. The
 * counts come from the key files, which anyone who may read the repository reads without the
 * password, and from whether a key opened, which restic tells as well. KeyUnlock keeps them
 * across ticks, Repository::unlock() within one call.
 */
final class KeySearch {

	/** Key files tried at most, as many as restic tries (maxKeys). */
	public const int MAX_KEYS = 20;

	/**
	 * Starts a search, or continues one with what it met so far.
	 *
	 * @param int $listed  Key files that the server listed.
	 * @param int $wrong   Key files whose key, derived from the password, did not open them.
	 * @param int $beyond  Key files whose scrypt parameters are beyond what the plugin computes.
	 * @param int $damaged Key files that are not of restic's form.
	 */
	public function __construct(
		public readonly int $listed,
		public int $wrong = 0,
		public int $beyond = 0,
		public int $damaged = 0
	) {
	}

	/**
	 * The key files to try: the first MAX_KEYS that the server listed, in its order.
	 *
	 * @param list<string> $listed Names as listed.
	 * @return list<string> Names.
	 */
	public static function names( array $listed ): array {
		return array_slice( $listed, 0, self::MAX_KEYS );
	}

	/**
	 * Reads a key file for a try, or counts why it cannot be tried.
	 *
	 * @param string $json The key file.
	 * @return array{KeyFile, ScryptParameters}|null The key file and its parameters, or null where it cannot be tried.
	 */
	public function read( string $json ): ?array {
		try {
			$key = KeyFile::from_json( $json );
		} catch ( FormatException | UnsupportedRepository ) {
			// Not JSON, a field missing or of another type, a salt that is not 64 bytes long,
			// sealed data too short for a key, or another key derivation than scrypt.
			++$this->damaged;
			return null;
		}
		if ( ! ScryptParameters::valid( $key->n, $key->r, $key->p ) ) {
			++$this->damaged;
			return null;
		}
		try {
			return [ $key, $key->scrypt_parameters() ];
		} catch ( UnsupportedRepository ) {
			++$this->beyond;
			return null;
		}
	}

	/**
	 * Ends a search in which no key file opened. The message counts the key files: those that
	 * the server listed, those tried with the password, those skipped for their parameters or as
	 * damaged, and those listed beyond the first MAX_KEYS, which were not read.
	 *
	 * @throws WrongPassword Always: with the code too_many_keys where the server listed more key files than were read, keys_untried where a key file that was read could not be tried, and as a wrong password otherwise.
	 */
	public function refuse(): never {
		$context = [
			'listed'  => $this->listed,
			'wrong'   => $this->wrong,
			'beyond'  => $this->beyond,
			'damaged' => $this->damaged,
		];
		$met     = [ $this->listed . ' listed', $this->wrong . ' tried' ];
		if ( $this->beyond > 0 ) {
			$met[] = $this->beyond . ' with scrypt parameters beyond what the plugin computes';
		}
		if ( $this->damaged > 0 ) {
			$met[] = $this->damaged . ' damaged';
		}
		if ( $this->listed > self::MAX_KEYS ) {
			$met[] = ( $this->listed - self::MAX_KEYS ) . ' not read';
		}
		$met = 0 === $this->listed ? ' (the server lists no key files).' : ' (key files: ' . implode( ', ', $met ) . ').';
		if ( $this->listed > self::MAX_KEYS ) {
			WrongPassword::raise( 'None of the first ' . self::MAX_KEYS . ' key files that the server lists accepts the password' . $met, [ 'code' => 'too_many_keys' ] + $context );
		}
		if ( $this->beyond + $this->damaged > 0 ) {
			WrongPassword::raise( 'No key file that the plugin can use accepts the password' . $met, [ 'code' => 'keys_untried' ] + $context );
		}
		WrongPassword::raise( 'No key in the repository accepts the password' . $met, $context );
	}
}
