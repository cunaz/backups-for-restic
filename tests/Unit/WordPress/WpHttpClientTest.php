<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\WordPress;

use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Tests\Support\TempDir;
use BackupsForRestic\WordPress\WpHttpClient;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * WordPress' HTTP client as the backend uses it (Backend\Http\HttpClient), with WordPress'
 * functions stood in for (tests/Fixtures/WordPress/http-unreachable.php). Its transports are
 * tested on a site (tests/Integration/HttpStreamingTest.php).
 */
final class WpHttpClientTest extends TestCase {

	/**
	 * In a process of its own: the file that an answer is streamed into is emptied before
	 * WordPress is asked, as HttpClient::request() promises, so that bytes of an earlier attempt
	 * are never read as part of an answer, also where the request then fails before any answer
	 * arrives and no transport opens the file.
	 */
	#[RunInSeparateProcess]
	public function test_the_file_of_a_streamed_answer_is_emptied_before_wordpress_is_asked(): void {
		require_once dirname( __DIR__, 2 ) . '/Fixtures/WordPress/http-unreachable.php';
		$directory = TempDir::create( 'wp-http-client' );
		try {
			$file = $directory . '/range';
			file_put_contents( $file, 'bytes of an earlier attempt' );
			try {
				( new WpHttpClient( 15 ) )->request( 'GET', 'https://repo.example.com/site/data/' . str_repeat( 'a', 64 ), [ 'Range' => 'bytes=0-99' ], '', 100, $file );
				self::fail( 'The server cannot be reached.' );
			} catch ( BackendException $error ) {
				self::assertSame( 'The repository server could not be reached.', $error->getMessage() );
			}
			self::assertSame( [ '' ], $GLOBALS['bfr_http_requests_file'] ?? null, 'Empty when WordPress was asked.' );
			self::assertSame( '', file_get_contents( $file ) );
		} finally {
			TempDir::remove( $directory );
		}
	}
}
