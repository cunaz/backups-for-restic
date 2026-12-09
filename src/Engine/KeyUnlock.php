<?php
/**
 * Resumable unlocking.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Engine;

use BackupsForRestic\Backend\Backend;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Crypto\MasterKey;
use BackupsForRestic\Crypto\RandomSource;
use BackupsForRestic\Crypto\Scrypt;
use BackupsForRestic\Exception\StorageFailed;
use BackupsForRestic\Exception\WrongPassword;
use BackupsForRestic\Secrets\Secret;
use BackupsForRestic\Storage\Files;
use BackupsForRestic\Support\Decoded;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the master key across ticks (ADR 0020). Tries the key files one after another, the
 * first KeySearch::MAX_KEYS that the server lists, and skips and counts one that it cannot use
 * (KeySearch, #95); the scrypt state of the current one, and its file-backed table, live in a
 * directory under kdf/ with owner-only permissions. A try keeps the table in that file; in
 * memory it holds scrypt's p blocks and what it derives from them, whatever N is: a peak of
 * 286,608 bytes on PHP 8.3 with the largest r and p that the plugin computes (32 and 16).
 * clear() removes them once the job ends either way.
 */
final class KeyUnlock {

	/**
	 * Prepares the unlock.
	 *
	 * @param Backend      $backend   Repository storage.
	 * @param Secret       $password  Repository password.
	 * @param string       $directory Private working directory for this unlock.
	 * @param RandomSource $random    Randomness for opening key files.
	 */
	public function __construct(
		private readonly Backend $backend,
		private readonly Secret $password,
		private readonly string $directory,
		private readonly RandomSource $random
	) {
	}

	/**
	 * Works until the master key is found or the deadline passes. The state is saved after
	 * each key file, so each key file is tried and counted once: a derivation that the deadline
	 * stops goes on from its checkpoint in the next tick, which loads its key file again.
	 *
	 * @param float $deadline Unix time (microtime(true)) at which to stop.
	 * @return MasterKey|null The master key, or null if another tick is needed.
	 * @throws WrongPassword If no key file accepts the password (KeySearch::refuse()).
	 */
	public function run( float $deadline ): ?MasterKey {
		$this->ensure_directory();
		$state  = $this->load_state() ?? self::first_state( array_keys( $this->backend->list( ObjectType::Keys ) ) );
		$search = new KeySearch( $state['listed'], $state['wrong'], $state['beyond'], $state['damaged'] );
		$keys   = count( $state['keys'] );
		while ( $state['index'] < $keys ) {
			$read = $search->read( $this->backend->load( ObjectType::Keys, $state['keys'][ $state['index'] ] ) );
			if ( null !== $read ) {
				[ $key, $parameters ] = $read;
				$scrypt               = new Scrypt( $this->password->reveal(), $key->salt, $parameters, MasterKey::KDF_OUTPUT_LENGTH, $this->directory . '/table.bin', $state['checkpoint'] );
				if ( ! $scrypt->run( $deadline ) ) {
					$state['checkpoint'] = $scrypt->checkpoint();
					$state['progress']   = $scrypt->progress();
					$this->save_state( $state );
					return null;
				}
				try {
					$master = $key->open( MasterKey::from_kdf_output( $scrypt->result() ), $this->random );
					$this->clear();
					return $master;
				} catch ( WrongPassword ) {
					++$search->wrong;
				}
			}
			++$state['index'];
			$state['checkpoint'] = [];
			$state['progress']   = 0.0;
			$state['wrong']      = $search->wrong;
			$state['beyond']     = $search->beyond;
			$state['damaged']    = $search->damaged;
			$this->save_state( $state );
		}
		$this->clear();
		$search->refuse();
	}

	/**
	 * Share of the work done, across all key files that may have to be tried: the first
	 * KeySearch::MAX_KEYS that the server lists.
	 *
	 * @return float Between 0 and 1.
	 */
	public function progress(): float {
		$state = $this->load_state();
		if ( null === $state || [] === $state['keys'] ) {
			return 0.0;
		}
		return min( 1.0, ( $state['index'] + $state['progress'] ) / count( $state['keys'] ) );
	}

	/**
	 * Deletes the scrypt table and checkpoint.
	 */
	public function clear(): void {
		Files::remove_tree( $this->directory );
	}

	/**
	 * The state of a search that has not begun.
	 *
	 * @param list<string> $listed Names of the key files, as the server lists them.
	 * @return array{keys: list<string>, listed: int, index: int, checkpoint: array<string, mixed>, progress: float, wrong: int, beyond: int, damaged: int} State.
	 */
	private static function first_state( array $listed ): array {
		return [
			'keys'       => KeySearch::names( $listed ),
			'listed'     => count( $listed ),
			'index'      => 0,
			'checkpoint' => [],
			'progress'   => 0.0,
			'wrong'      => 0,
			'beyond'     => 0,
			'damaged'    => 0,
		];
	}

	/**
	 * Loads the saved state. A state saved before the search had its bound and its counts
	 * (#95) holds the names of every key file that the server listed: it continues as the
	 * search of their first KeySearch::MAX_KEYS, in which every key file before its index was
	 * tried with the password, as that unlock stopped at the first key file that it could not
	 * use. The checkpoint of the key file at the index keeps its meaning; where the index has
	 * passed the bound, the search is over.
	 *
	 * @return array{keys: list<string>, listed: int, index: int, checkpoint: array<string, mixed>, progress: float, wrong: int, beyond: int, damaged: int}|null State.
	 */
	private function load_state(): ?array {
		$json   = is_file( $this->directory . '/state.json' ) ? file_get_contents( $this->directory . '/state.json' ) : false;
		$fields = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $fields ) ) {
			return null;
		}
		$checkpoint = [];
		foreach ( is_array( $fields['checkpoint'] ?? null ) ? $fields['checkpoint'] : [] as $field => $value ) {
			$checkpoint[ (string) $field ] = $value;
		}
		$names = Decoded::strings( $fields['keys'] ?? [] );
		$keys  = KeySearch::names( $names );
		$index = min( Decoded::count( $fields['index'] ?? 0 ), count( $keys ) );
		$old   = ! array_key_exists( 'listed', $fields );
		return [
			'keys'       => $keys,
			'listed'     => $old ? count( $names ) : Decoded::count( $fields['listed'] ),
			'index'      => $index,
			'checkpoint' => $checkpoint,
			'progress'   => Decoded::number( $fields['progress'] ?? null ),
			'wrong'      => $old ? $index : Decoded::count( $fields['wrong'] ?? null ),
			'beyond'     => Decoded::count( $fields['beyond'] ?? null ),
			'damaged'    => Decoded::count( $fields['damaged'] ?? null ),
		];
	}

	/**
	 * Saves the state with owner-only permissions.
	 *
	 * @param array<string, mixed> $state State.
	 * @throws StorageFailed If the directory cannot be written.
	 */
	private function save_state( array $state ): void {
		$this->ensure_directory();
		Files::write_atomic( $this->directory . '/state.json', (string) json_encode( $state ) );
	}

	/**
	 * Creates the working directory with owner-only permissions.
	 *
	 * @throws StorageFailed If it cannot be created.
	 */
	private function ensure_directory(): void {
		if ( ! is_dir( $this->directory ) && ! mkdir( $this->directory, 0700, true ) && ! is_dir( $this->directory ) ) {
			StorageFailed::raise( 'The unlock directory could not be created.' );
		}
	}
}
