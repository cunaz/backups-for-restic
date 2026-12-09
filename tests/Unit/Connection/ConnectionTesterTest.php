<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Connection;

use BackupsForRestic\Backend\Http\HttpResponse;
use BackupsForRestic\Connection\ConnectionTester;
use BackupsForRestic\Crypto\SystemRandom;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Secrets\Secret;
use BackupsForRestic\Tests\Support\InMemoryRestServer;
use PHPUnit\Framework\TestCase;

/**
 * The connection test's probe of a ranged read, the first byte of a key file: it passes only
 * where the answer shows that it holds the range, as restores and checks require (#95). The
 * conformance suite runs the whole test against rest-server.
 */
final class ConnectionTesterTest extends TestCase {

	private const string KEY = '/site/keys/abababababababababababababababababababababababababababababababab';

	public function test_a_server_that_names_the_part_that_it_returns_passes(): void {
		$server = self::server();
		$report = ( new ConnectionTester( $server, new SystemRandom(), 'tests' ) )->test( 'rest-server', 'https://repo.example.com/site/', 'user', new Secret( 'rest password' ) );
		self::assertTrue( $report->exists );
		self::assertSame( 1, $report->keys );
		self::assertContains( 'GET ' . self::KEY, $server->requests );
	}

	public function test_a_server_whose_answer_does_not_show_the_range_is_refused(): void {
		$answers = [
			'the whole key file'              => new HttpResponse( 200, [], '{"kdf":"scrypt"}' ),
			'a part that it does not name'    => new HttpResponse( 206, [], '{' ),
			'a part named in no form of HTTP' => new HttpResponse( 206, [ 'content-range' => 'bytes=0-0' ], '{' ),
			'another success with the byte'   => new HttpResponse( 203, [ 'content-range' => 'bytes 0-0/16' ], '{' ),
		];
		foreach ( $answers as $case => $answer ) {
			$server        = self::server();
			$server->after = static fn ( string $method, string $path ): ?HttpResponse => 'GET' === $method && self::KEY === $path ? $answer : null;
			try {
				( new ConnectionTester( $server, new SystemRandom(), 'tests' ) )->test( 'rest-server', 'https://repo.example.com/site/', 'user', new Secret( 'rest password' ) );
				self::fail( 'The connection test passed ' . $case . '.' );
			} catch ( InvalidArgument $refused ) {
				self::assertSame( 'server_incompatible', $refused->context()['code'] ?? null, $case );
			}
		}
	}

	/**
	 * A server, answering as rest-server does, with a repository of one key file.
	 */
	private static function server(): InMemoryRestServer {
		$server                          = new InMemoryRestServer();
		$server->objects['/site/config'] = 'config';
		$server->objects[ self::KEY ]    = '{"kdf":"scrypt"}';
		return $server;
	}
}
