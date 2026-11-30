<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Integration;

use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Tests\Support\RestServer;
use BackupsForRestic\Tests\Support\TestSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the real WordPress HTTP API with both of its Requests transports. */
final class HttpStreamingTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! TestSite::available() ) {
			self::markTestSkipped( 'The WordPress integration site is not running.' );
		}
	}

	#[DataProvider( 'transports' )]
	public function test_downloads_private_listings_with_both_wordpress_transports( string $transport ): void {
		$server = new RestServer( localhost_certificate: true );
		try {
			$backend = $server->backend( 'streaming' );
			$backend->create();
			for ( $i = 0; $i < 300; ++$i ) {
				$content = 'a listing entry ' . $i;
				$backend->save( ObjectType::Data, hash( 'sha256', $content ), $content );
			}
			$output = TestSite::php(
				'
				$selected = [];
				$chunked = false;
				add_action( "requests-requests.before_request", static function ( &$url, &$headers, &$data, &$method, &$options ) use ( $arguments, &$selected, &$chunked ) {
					$options["transport"] = "Curl" === $arguments[2] ? WpOrg\Requests\Transport\Curl::class : WpOrg\Requests\Transport\Fsockopen::class;
					$options["hooks"]->register( "curl.before_request", static function () use ( &$selected ) { $selected[] = "Curl"; } );
					$options["hooks"]->register( "fsockopen.before_request", static function () use ( &$selected ) { $selected[] = "Fsockopen"; } );
					$options["hooks"]->register( "fsockopen.after_request", static function ( $headers ) use ( &$chunked ) {
						$chunked = 1 === preg_match( "/^transfer-encoding:\\s*chunked\\s*$/mi", $headers );
					} );
				}, 10, 5 );
				// Exercise the socket transport on a chunked answer, not just HTTP/1.0 EOF.
				add_filter( "http_request_args", static function ( $args ) {
					$args["httpversion"] = "1.1";
					return $args;
				} );
				$http = new BackupsForRestic\WordPress\WpHttpClient( 15, $arguments[1] );
				$backend = new BackupsForRestic\Backend\RestBackend( $http, $arguments[0], "plugin", "rest password" );
				$directory = sys_get_temp_dir() . "/bfr-http-test-" . bin2hex( random_bytes( 4 ) );
				mkdir( $directory, 0700 );
				$warnings = [];
				set_error_handler( static function ( $severity, $message ) use ( &$warnings ) {
					if ( 0 !== ( error_reporting() & $severity ) ) { $warnings[] = $message; }
					return false;
				}, E_WARNING );
				try {
					$plain = $backend->list( BackupsForRestic\Backend\ObjectType::Data );
					$backend->list_to_file( BackupsForRestic\Backend\ObjectType::Data, $directory . "/listing" );
					$result = [];
					$offset = 0;
					do {
						$batch = BackupsForRestic\Backend\ListingFile::batch( $directory . "/listing", $offset, 31 );
						foreach ( $batch["entries"] as [ $name, $size ] ) { $result[$name] = $size; }
						$offset = $batch["offset"];
					} while ( ! $batch["done"] );
					ksort( $result, SORT_STRING );
					ksort( $plain, SORT_STRING );
					echo "\n", json_encode( [ "entries" => $result, "plain" => $plain, "mode" => fileperms( $directory . "/listing" ) & 0777, "transports" => $selected, "chunked" => $chunked, "warnings" => $warnings ] );
				} catch ( Throwable $error ) {
					echo "\n", json_encode( [ "error" => get_class( $error ), "message" => $error->getMessage(), "context" => $error instanceof BackupsForRestic\Exception\PluginException ? $error->context() : [], "transports" => $selected ] );
				} finally {
					restore_error_handler();
					BackupsForRestic\Storage\Files::remove_tree( $directory );
				}
				',
				// Requests' Fsockopen transport checks DNS SANs only, and its CN fallback
				// rejects the zero components of 127.0.0.1. Use the fixture's DNS SAN with
				// full peer/name verification, through the actual transport class.
				[ $server->url( 'streaming', 'localhost' ), $server->certificate, $transport ]
			);
			$result   = json_decode( TestSite::last_line( $output ), true );
			$expected = $backend->list( ObjectType::Data );
			ksort( $expected, SORT_STRING );
			self::assertIsArray( $result, $output );
			self::assertArrayNotHasKey( 'error', $result, $output );
			self::assertSame( [ $transport, $transport ], $result['transports'] ?? null, $output );
			self::assertSame( [], $result['warnings'] ?? null, $output );
			self::assertSame( 'Fsockopen' === $transport, $result['chunked'] ?? null, $output );
			self::assertSame( $expected, $result['entries'] ?? null, $output );
			self::assertSame( $expected, $result['plain'] ?? null, $output );
			self::assertSame( 0600, $result['mode'] ?? null );
		} finally {
			$server->stop();
		}
	}

	/**
	 * A range of 16 MiB, the largest group of a restore, goes from the server into the private file
	 * through either transport of WordPress without memory that grows with it: the transports hand
	 * a streamed answer to the file in pieces of 1,160 bytes, and the peak of a range of 1 MiB and
	 * one of 16 MiB differ by less than a block. Read into memory, a range takes three times its
	 * size there (tests/Support/WordPressResponses.php).
	 */
	#[DataProvider( 'transports' )]
	public function test_downloads_a_range_of_16_mib_into_a_file_with_both_wordpress_transports_without_memory_that_grows_with_it( string $transport ): void {
		$server = new RestServer( localhost_certificate: true );
		try {
			$backend = $server->backend( 'ranges' );
			$backend->create();
			$pack = random_bytes( 17 * 1048576 );
			$name = hash( 'sha256', $pack );
			$backend->save( ObjectType::Data, $name, $pack );
			$output = TestSite::php(
				'
				$selected = [];
				add_action( "requests-requests.before_request", static function ( &$url, &$headers, &$data, &$method, &$options ) use ( $arguments, &$selected ) {
					$options["transport"] = "Curl" === $arguments[2] ? WpOrg\Requests\Transport\Curl::class : WpOrg\Requests\Transport\Fsockopen::class;
					$options["hooks"]->register( "curl.before_request", static function () use ( &$selected ) { $selected[] = "Curl"; } );
					$options["hooks"]->register( "fsockopen.before_request", static function () use ( &$selected ) { $selected[] = "Fsockopen"; } );
				}, 10, 5 );
				$http = new BackupsForRestic\WordPress\WpHttpClient( 60, $arguments[1] );
				$backend = new BackupsForRestic\Backend\RestBackend( $http, $arguments[0], "plugin", "rest password" );
				$directory = sys_get_temp_dir() . "/bfr-http-range-" . bin2hex( random_bytes( 4 ) );
				mkdir( $directory, 0700 );
				try {
					$file = new BackupsForRestic\Engine\RangeFile( $directory . "/pack-range" );
					$result = [ "grown" => [], "sha256" => [], "mode" => [], "transports" => [] ];
					foreach ( [ 1048576, 16777216 ] as $length ) {
						// Once before it is measured, so that the code it runs is compiled.
						$file->load( $backend, $arguments[3], 4096, $length );
						gc_mem_caches();
						$before = memory_get_usage( true );
						memory_reset_peak_usage();
						$file->load( $backend, $arguments[3], 4096, $length );
						$result["grown"][ $length ] = memory_get_peak_usage( true ) - $before;
						$result["sha256"][ $length ] = hash_file( "sha256", $directory . "/pack-range" );
						$result["mode"][ $length ] = fileperms( $directory . "/pack-range" ) & 0777;
					}
					$file->remove();
					$result["removed"] = ! file_exists( $directory . "/pack-range" );
					$result["transports"] = array_values( array_unique( $selected ) );
					echo "\n", json_encode( $result );
				} catch ( Throwable $error ) {
					echo "\n", json_encode( [ "error" => get_class( $error ), "message" => $error->getMessage(), "context" => $error instanceof BackupsForRestic\Exception\PluginException ? $error->context() : [], "transports" => $selected ] );
				} finally {
					BackupsForRestic\Storage\Files::remove_tree( $directory );
				}
				',
				[ $server->url( 'ranges', 'localhost' ), $server->certificate, $transport, $name ]
			);
			$result = json_decode( TestSite::last_line( $output ), true );
			self::assertIsArray( $result, $output );
			self::assertArrayNotHasKey( 'error', $result, $output );
			self::assertSame( [ $transport ], $result['transports'] ?? null, $output );
			foreach ( [ 1048576, 16777216 ] as $length ) {
				self::assertSame( hash( 'sha256', substr( $pack, 4096, $length ) ), $result['sha256'][ $length ] ?? null, 'Exactly the range.' );
				self::assertSame( 0600, $result['mode'][ $length ] ?? null );
			}
			self::assertTrue( $result['removed'] ?? null );
			self::assertLessThan( 2097152, $result['grown'][16777216] - $result['grown'][1048576], $output );
			self::assertLessThan( 4194304, $result['grown'][16777216], $output );
		} finally {
			$server->stop();
		}
	}

	public static function transports(): array {
		return [ [ 'Curl' ], [ 'Fsockopen' ] ];
	}
}
