<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Unit\Backend;

use PHPUnit\Framework\TestCase;
use BackupsForRestic\Backend\Http\HttpClient;
use BackupsForRestic\Backend\Http\HttpResponse;
use BackupsForRestic\Backend\ObjectType;
use BackupsForRestic\Backend\RestBackend;
use BackupsForRestic\Exception\AlreadyExists;
use BackupsForRestic\Exception\AppendOnlyRefused;
use BackupsForRestic\Exception\BackendException;
use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Exception\NotFound;
use BackupsForRestic\Exception\QuotaExceeded;
use BackupsForRestic\Exception\Unauthorized;
use BackupsForRestic\Exception\UploadRejected;
use BackupsForRestic\Jobs\JobError;

/**
 * Request shapes, status mapping and retry policy of the REST client.
 */
final class RestBackendTest extends TestCase {

	private const string NAME = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/** The refusals of an answer to a range that does not show that it holds the range (#95). */
	private const string WHOLE = 'The server answered a range with the whole object.';

	private const string UNNAMED = 'The server did not name the part of the object that it returned.';

	private const string STATUS = 'The server answered a range with an unexpected status.';

	/**
	 * @param list<HttpResponse|\Throwable> $responses
	 * @param (\Closure(string): void)|null $after_write Observes a streamed attempt before its response returns.
	 * @param (\Closure(int): void)|null    $sleep       Observes the delay between requests.
	 * @return array{RestBackend, \ArrayObject<int, array{string, string, array<string, string>, string, int}>}
	 */
	private function backend( array $responses, ?string $username = 'user', ?\Closure $after_write = null, ?\Closure $sleep = null ): array {
		$log    = new \ArrayObject();
		$client = new class( $responses, $log, $after_write ) implements HttpClient {
			/**
			 * @param list<HttpResponse|\Throwable> $responses
			 * @param \ArrayObject<int, array{string, string, array<string, string>, string, int}> $log
			 * @param (\Closure(string): void)|null $after_write Stream observation.
			 */
			public function __construct( private array $responses, private \ArrayObject $log, private ?\Closure $after_write ) {
			}

			public function request( string $method, string $url, array $headers = [], string $body = '', int $limit = 0, ?string $file = null ): HttpResponse {
				$this->log->append( [ $method, $url, $headers, $body, $limit ] );
				$next = array_shift( $this->responses ) ?? new HttpResponse( 500, [], '' );
				if ( $next instanceof \Throwable ) {
					throw $next;
				}
				if ( null !== $file ) {
					TestCase::assertSame( 0600, fileperms( $file ) & 0777, 'Private before response bytes are written.' );
					file_put_contents( $file, $next->body );
					if ( null !== $this->after_write ) {
						( $this->after_write )( $file );
					}
					return new HttpResponse( $next->status, $next->headers, '' );
				}
				return $next;
			}
		};
		return [ new RestBackend( $client, 'https://repo.example.com/site/', $username, 'secret', 'test-agent', sleep: $sleep ?? static function ( int $ms ): void {} ), $log ];
	}

	public function test_streamed_listing_retries_truncate_partial_responses(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'listing-download' );
		try {
			file_put_contents( $directory . '/list', 'previous' );
			$json              = '["' . self::NAME . '"]';
			[ $backend, $log ] = $this->backend( [ new HttpResponse( 503, [], str_repeat( 'failed', 100 ) ), new HttpResponse( 200, [], $json ) ] );
			$backend->list_to_file( ObjectType::Data, $directory . '/list' );
			self::assertSame( $json, file_get_contents( $directory . '/list' ) );
			self::assertSame( [ [ self::NAME, -1 ] ], \BackupsForRestic\Backend\ListingFile::batch( $directory . '/list', 0 )['entries'] );
			self::assertSame( [ 134217728, 134217728 ], array_column( $log->getArrayCopy(), 4 ) );
			self::assertSame( [], glob( $directory . '/*.tmp' ) );
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	public function test_streamed_listing_is_published_only_after_a_successful_attempt(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'listing-publication' );
		try {
			$file = $directory . '/list';
			file_put_contents( $file, 'previous' );
			$attempts    = 0;
			[ $backend ] = $this->backend(
				[ new HttpResponse( 503, [], 'failed' ), new HttpResponse( 200, [], '[]' ) ],
				'user',
				static function ( string $temporary ) use ( $file, &$attempts ): void {
					++$attempts;
					self::assertNotSame( $file, $temporary );
					self::assertSame( 'previous', file_get_contents( $file ), 'Neither the failed response nor the next attempt may replace the published listing before success.' );
				}
			);
			$backend->list_to_file( ObjectType::Data, $file );
			self::assertSame( 2, $attempts );
			self::assertSame( '[]', file_get_contents( $file ) );
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	public function test_failed_streamed_listing_keeps_the_previous_file_and_removes_its_temporary(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'listing-download' );
		try {
			file_put_contents( $directory . '/list', 'previous' );
			[ $backend ] = $this->backend( [ new HttpResponse( 401, [], 'no' ) ] );
			try {
				$backend->list_to_file( ObjectType::Data, $directory . '/list' );
				self::fail( 'An unsuccessful download must not replace a working listing.' );
			} catch ( Unauthorized ) {
				self::assertSame( 'previous', file_get_contents( $directory . '/list' ) );
				self::assertSame( [], glob( $directory . '/*.tmp' ) );
			}
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	public function test_streamed_response_cap_is_checked_without_loading_the_file(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'listing-download' );
		$client    = new class() implements HttpClient {
			public function request( string $method, string $url, array $headers = [], string $body = '', int $limit = 0, ?string $file = null ): HttpResponse {
				TestCase::assertNotNull( $file );
				TestCase::assertSame( 134217728, $limit );
				$output = new \BackupsForRestic\Support\WorkFile( $file );
				$output->truncate( $limit + 1 );
				$output->close();
				return new HttpResponse( 200, [], '' );
			}
		};
		try {
			file_put_contents( $directory . '/list', 'previous' );
			$backend = new RestBackend( $client, 'https://example.com/' );
			try {
				$backend->list_to_file( ObjectType::Data, $directory . '/list' );
				self::fail( 'The oversized stream must be refused before parsing.' );
			} catch ( BackendException $error ) {
				self::assertStringContainsString( 'listing is larger', $error->getMessage() );
				self::assertSame( 'previous', file_get_contents( $directory . '/list' ) );
				self::assertSame( [], glob( $directory . '/*.tmp' ) );
			}
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	public function test_a_whole_file_is_read_up_to_what_its_kind_can_hold(): void {
		$kinds = [
			[ ObjectType::Config, 65536 ],
			[ ObjectType::Keys, 65536 ],
			[ ObjectType::Locks, 1048576 ],
			[ ObjectType::Snapshots, 16777216 ],
			[ ObjectType::Index, 134217728 ],
		];
		foreach ( $kinds as [ $type, $limit ] ) {
			[ $backend, $log ] = $this->backend( [ new HttpResponse( 200, [], 'content' ) ] );
			self::assertSame( 'content', $backend->load( $type, self::NAME ) );
			self::assertSame( $limit, $log[0][4], 'The client is told where to stop reading a file of the kind ' . $type->value . '.' );
		}

		// A file of exactly that size is one; a longer answer is not a repository file, whatever it holds.
		[ $backend ] = $this->backend( [ new HttpResponse( 200, [], str_repeat( 'x', 65536 ) ) ] );
		self::assertSame( 65536, strlen( $backend->load( ObjectType::Keys, self::NAME ) ) );
		[ $backend ] = $this->backend( [ new HttpResponse( 200, [], str_repeat( 'x', 65537 ) ) ] );
		try {
			$backend->load( ObjectType::Keys, self::NAME );
			self::fail( 'A key file of restic has a few hundred bytes.' );
		} catch ( FormatException $e ) {
			self::assertSame(
				[
					'type'  => 'keys',
					'limit' => 65536,
				],
				$e->context()
			);
		}
	}

	public function test_a_range_is_read_no_further_than_it_was_asked_for(): void {
		[ $backend, $log ] = $this->backend( [ new HttpResponse( 206, [ 'content-range' => 'bytes 4096-4195/20000' ], str_repeat( 'x', 100 ) ) ] );
		self::assertSame( 100, strlen( $backend->load( ObjectType::Data, self::NAME, 4096, 100 ) ) );
		self::assertSame( 'bytes=4096-4195', $log[0][2]['Range'] );
		self::assertSame( 100, $log[0][4] );

		// A server that ignores the range and sends the whole pack.
		[ $backend ] = $this->backend( [ new HttpResponse( 200, [], str_repeat( 'x', 101 ) ) ] );
		$this->expectException( BackendException::class );
		$backend->load( ObjectType::Data, self::NAME, 4096, 100 );
	}

	/**
	 * A caller's length does not widen the limit of the kind: a blob's length comes from the
	 * index, and a range of a pack is held in memory as a whole file is. A range as long as the
	 * limit is asked for; a longer one is refused before any request, whoever asks.
	 */
	public function test_a_range_is_never_longer_than_a_file_of_its_kind(): void {
		$kinds = [
			[ ObjectType::Data, 134217728 ],
			[ ObjectType::Index, 134217728 ],
			[ ObjectType::Snapshots, 16777216 ],
			[ ObjectType::Locks, 1048576 ],
			[ ObjectType::Keys, 65536 ],
			[ ObjectType::Config, 65536 ],
		];
		foreach ( $kinds as [ $type, $limit ] ) {
			foreach ( [ $limit + 1, 4294967295 ] as $length ) {
				[ $backend, $log ] = $this->backend( [ new HttpResponse( 206, [], 'x' ) ] );
				try {
					$backend->load( $type, self::NAME, 4096, $length );
					self::fail( 'A range of ' . $length . ' bytes of a file of the kind ' . $type->value . ' was asked for.' );
				} catch ( FormatException $error ) {
					self::assertSame( 'A range longer than a repository file of this kind can hold was asked for.', $error->getMessage() );
					self::assertSame(
						[
							'type'   => $type->value,
							'limit'  => $limit,
							'length' => $length,
						],
						$error->context()
					);
				}
				self::assertCount( 0, $log, 'No request was sent for ' . $type->value . '.' );
			}

			// As long as the limit, the range is asked for, and the client stops reading there.
			[ $backend, $log ] = $this->backend( [ new HttpResponse( 206, [], 'x' ) ] );
			try {
				$backend->load( $type, self::NAME, 0, $limit );
				self::fail( 'An answer of one byte is not the range.' );
			} catch ( BackendException ) {
				self::assertSame( 'bytes=0-' . ( $limit - 1 ), $log[0][2]['Range'] );
				self::assertSame( $limit, $log[0][4] );
			}
		}
	}

	/**
	 * A private file as RangeFile makes it before a range is downloaded into it.
	 */
	private static function range_file( string $directory ): string {
		$file = $directory . '/pack-range';
		touch( $file );
		chmod( $file, 0600 );
		return $file;
	}

	public function test_a_range_downloaded_into_a_file_holds_exactly_the_bytes_asked_for(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'range-download' );
		try {
			$file              = self::range_file( $directory );
			$bytes             = random_bytes( 100 );
			[ $backend, $log ] = $this->backend( [ new HttpResponse( 206, [ 'content-range' => 'bytes 4096-4195/20000' ], $bytes ) ] );
			$backend->load_to_file( ObjectType::Data, self::NAME, 4096, 100, $file );
			self::assertSame( $bytes, file_get_contents( $file ) );
			self::assertSame( 'GET', $log[0][0] );
			self::assertSame( 'https://repo.example.com/site/data/' . self::NAME, $log[0][1] );
			self::assertSame( 'bytes=4096-4195', $log[0][2]['Range'] );
			self::assertSame( 100, $log[0][4], 'The client is given the range as its limit.' );
			// From the first byte as well.
			[ $backend, $log ] = $this->backend( [ new HttpResponse( 206, [ 'content-range' => 'bytes 0-2/20000' ], 'abc' ) ] );
			$backend->load_to_file( ObjectType::Data, self::NAME, 0, 3, $file );
			self::assertSame( 'abc', file_get_contents( $file ) );
			self::assertSame( 'bytes=0-2', $log[0][2]['Range'] );
			// And a range of one byte.
			[ $backend, $log ] = $this->backend( [ new HttpResponse( 206, [ 'content-range' => 'bytes 7-7/20000' ], 'z' ) ] );
			$backend->load_to_file( ObjectType::Data, self::NAME, 7, 1, $file );
			self::assertSame( 'z', file_get_contents( $file ) );
			self::assertSame( 'bytes=7-7', $log[0][2]['Range'] );
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	/**
	 * A partial answer that names the range and holds fewer bytes, one byte more (cut there by the
	 * client) or none: none is accepted as the range. The whole object of a server that ignores
	 * the range is refused before its bytes are counted
	 * (test_a_whole_object_for_a_range_from_an_offset_is_refused_as_the_transport()).
	 *
	 * @return iterable<string, array{HttpResponse, int}>
	 */
	public static function wrong_ranges(): iterable {
		$named = [ 'content-range' => 'bytes 4096-4195/20000' ];
		yield 'short' => [ new HttpResponse( 206, $named, str_repeat( 's', 99 ) ), 99 ];
		yield 'one byte more' => [ new HttpResponse( 206, $named, str_repeat( 'l', 101 ) ), 101 ];
		yield 'nothing' => [ new HttpResponse( 206, $named, '' ), 0 ];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'wrong_ranges' )]
	public function test_an_answer_that_is_not_exactly_the_range_is_refused( HttpResponse $answer, int $received ): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'range-download' );
		try {
			[ $backend ] = $this->backend( [ $answer ] );
			try {
				$backend->load_to_file( ObjectType::Data, self::NAME, 4096, 100, self::range_file( $directory ) );
				self::fail( 'Only the bytes of the range are accepted.' );
			} catch ( BackendException $error ) {
				self::assertSame( 'The server did not return the number of bytes that were requested.', $error->getMessage() );
				self::assertSame(
					[
						'expected' => 100,
						'received' => $received,
					],
					$error->context()
				);
			}
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	/**
	 * Loads a range of the object, bytes 4096 to 4195 unless given, through each way, into a
	 * file and into memory, from a backend that answers each with the given answer, and gives
	 * what each way read, or the refusal's message and context.
	 *
	 * @return array<string, string|array{string, array<string, mixed>}> By way.
	 */
	private function both_ways( HttpResponse $answer, int $offset = 4096, int $length = 100 ): array {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'range-download' );
		try {
			[ $backend ] = $this->backend( [ $answer, $answer ] );
			$read        = [];
			foreach ( [ 'into a file', 'into memory' ] as $way ) {
				try {
					if ( 'into a file' === $way ) {
						$file = self::range_file( $directory );
						$backend->load_to_file( ObjectType::Data, self::NAME, $offset, $length, $file );
						$read[ $way ] = (string) file_get_contents( $file );
					} else {
						$read[ $way ] = $backend->load( ObjectType::Data, self::NAME, $offset, $length );
					}
				} catch ( BackendException $error ) {
					$read[ $way ] = [ $error->getMessage(), $error->context() ];
				}
			}
			return $read;
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	/**
	 * A server or a proxy that answers a range with another part of the object and says so in
	 * Content-Range is refused as a fault of the answer, before a blob of it could be taken for
	 * damage in the repository: also where one of the values of a header sent twice says so.
	 */
	public function test_an_answer_that_names_another_part_of_the_object_is_refused(): void {
		$bytes = random_bytes( 100 );
		// The unit in any case, as RFC 9110 has it; a value in no form of it does not end the reading.
		foreach ( [ 'bytes 8192-8291/20000', 'BYTES 8192-8291/20000', 'bytes 4096-4196/20000', 'bytes 4095-4194/20000', 'bytes 4096-4195/20000, bytes 0-0/20000', 'bytes 0-0/20000,bytes 4096-4195/20000', 'bytes=4096-4195/20000, bytes 8192-8291/20000' ] as $named ) {
			$refused = [
				'The server returned another part of the object than was requested.',
				[
					'expected' => 'bytes 4096-4195',
					'received' => $named,
				],
			];
			self::assertSame(
				[
					'into a file' => $refused,
					'into memory' => $refused,
				],
				$this->both_ways( new HttpResponse( 206, [ 'content-range' => $named ], $bytes ) ),
				$named
			);
		}
		// What a long header names is kept in the context, printable and cut to 80 characters.
		$long = "bytes 1-2/5000,\x01" . str_repeat( ', bytes 4096-4195/5000', 4 );
		$read = $this->both_ways( new HttpResponse( 206, [ 'content-range' => $long ], $bytes ) );
		self::assertSame( substr( 'bytes 1-2/5000,' . str_repeat( ', bytes 4096-4195/5000', 4 ), 0, 80 ), $read['into memory'][1]['received'] ?? null );
	}

	/**
	 * A value that names the last byte asked for and another first byte names another part, also
	 * where the answer holds as many bytes as were asked for: they may be shifted. Only the first
	 * byte tells it; the cases above name another last byte as well.
	 */
	public function test_a_value_with_another_first_byte_is_refused(): void {
		$refused = [
			'The server returned another part of the object than was requested.',
			[
				'expected' => 'bytes 4096-4195',
				'received' => 'bytes 4095-4195/20000',
			],
		];
		self::assertSame(
			[
				'into a file' => $refused,
				'into memory' => $refused,
			],
			$this->both_ways( new HttpResponse( 206, [ 'content-range' => 'bytes 4095-4195/20000' ], random_bytes( 100 ) ) )
		);
	}

	/**
	 * The value names the range asked for: in any case of its unit, with space around it, with or
	 * without the object's length, and twice where the header was sent twice. A length of the
	 * object that cannot be says nothing about the bytes, which are judged by their number.
	 */
	public function test_an_answer_that_names_the_range_asked_for_is_read(): void {
		$bytes = random_bytes( 100 );
		foreach ( [ 'bytes 4096-4195/20000', ' Bytes 4096-4195/20000 ', 'BYTES 4096-4195/*', 'bytes 4096-4195/20000, bytes 4096-4195/20000', 'bytes 4096-4195/4195' ] as $named ) {
			self::assertSame(
				[
					'into a file' => $bytes,
					'into memory' => $bytes,
				],
				$this->both_ways( new HttpResponse( 206, [ 'content-range' => $named ], $bytes ) ),
				$named
			);
		}
	}

	/**
	 * A value in no form of RFC 9110 tells nothing about the bytes. Alone it leaves a partial
	 * answer that names no part, which is refused however many bytes it holds (#95); beside a
	 * value that names the range it changes nothing, and the answer is judged by its length.
	 */
	public function test_a_value_in_no_form_of_the_rfc_tells_nothing(): void {
		$bytes = random_bytes( 100 );
		$short = [
			'The server did not return the number of bytes that were requested.',
			[
				'expected' => 100,
				'received' => 99,
			],
		];
		foreach ( [ 'bytes=4096-4195/20000', '4096-4195/20000', 'bytes  4096-4195/20000', 'bytes */20000', 'pages 4096-4195/20000', 'bytes 4096-4195' ] as $named ) {
			foreach ( [ $bytes, substr( $bytes, 1 ) ] as $held ) {
				self::assertSame(
					self::unverified( self::UNNAMED, 206, $named ),
					$this->both_ways( new HttpResponse( 206, [ 'content-range' => $named ], $held ) ),
					$named . ', ' . strlen( $held ) . ' bytes'
				);
			}
			$beside = $named . ', bytes 4096-4195/20000';
			self::assertSame(
				[
					'into a file' => $bytes,
					'into memory' => $bytes,
				],
				$this->both_ways( new HttpResponse( 206, [ 'content-range' => $beside ], $bytes ) ),
				$beside
			);
			self::assertSame(
				[
					'into a file' => $short,
					'into memory' => $short,
				],
				$this->both_ways( new HttpResponse( 206, [ 'content-range' => $beside ], substr( $bytes, 1 ) ) ),
				$beside . ', a byte short'
			);
		}
	}

	/**
	 * The refusal of an answer that does not show that it holds the range, by both ways.
	 *
	 * @param string $message  Refusal.
	 * @param int    $status   Status of the answer.
	 * @param string $named    Its Content-Range, as kept in the context.
	 * @param string $expected The range asked for.
	 * @return array<string, array{string, array<string, mixed>}> By way.
	 */
	private static function unverified( string $message, int $status, string $named = '', string $expected = 'bytes 4096-4195' ): array {
		$refused = [
			$message,
			[
				'code'     => 'range_unverified',
				'status'   => $status,
				'expected' => $expected,
				'received' => $named,
			],
		];
		return [
			'into a file' => $refused,
			'into memory' => $refused,
		];
	}

	/**
	 * A server may ignore a range and answer with the whole object (RFC 9110, §14.2). From an
	 * offset other than 0 that answer holds the first bytes of the object, not the range, also
	 * where the object is as long as the range, and also where it names the range in
	 * Content-Range, which means nothing in a 200 (§14.4). Before #95 it was read where it held as
	 * many bytes as were asked for, and a restore reported the blobs in it as damaged. It is
	 * refused as a fault of the transport now, before its bytes are counted.
	 */
	public function test_a_whole_object_for_a_range_from_an_offset_is_refused_as_the_transport(): void {
		foreach ( [ 100, 99, 101 ] as $size ) {
			foreach ( [ '', 'bytes 4096-4195/20000' ] as $named ) {
				self::assertSame(
					self::unverified( self::WHOLE, 200, $named ),
					$this->both_ways( new HttpResponse( 200, '' === $named ? [] : [ 'content-range' => $named ], str_repeat( 'w', $size ) ) ),
					$size . ' bytes, header "' . $named . '"'
				);
			}
		}
		// The example of the issue: an object of four bytes, asked for from byte 4096 on.
		self::assertSame( self::unverified( self::WHOLE, 200, '', 'bytes 4096-4099' ), $this->both_ways( new HttpResponse( 200, [], 'wwww' ), 4096, 4 ) );
	}

	/**
	 * A partial answer names its part in Content-Range (RFC 9110, §15.3.7.1). One without the
	 * header, or with no value in a form of the RFC, does not show which bytes it holds, and is
	 * refused from any offset, however many bytes it holds (#95). So is a multipart answer, which
	 * a server must not send to a request for one range (§15.3.7.2) and which names its parts in
	 * its body.
	 */
	public function test_a_partial_answer_that_does_not_name_its_part_is_refused(): void {
		$bytes = random_bytes( 100 );
		foreach ( [ 4096, 0 ] as $offset ) {
			$asked = 'bytes ' . $offset . '-' . ( $offset + 99 );
			foreach ( [ [], [ 'content-range' => 'bytes=' . $offset . '-' . ( $offset + 99 ) ], [ 'content-type' => 'multipart/byteranges; boundary=parts' ] ] as $headers ) {
				self::assertSame(
					self::unverified( self::UNNAMED, 206, $headers['content-range'] ?? '', $asked ),
					$this->both_ways( new HttpResponse( 206, $headers, $bytes ), $offset ),
					$offset . ': ' . (string) json_encode( $headers )
				);
			}
		}
	}

	/**
	 * Another status of success is no answer to a range: a 203 holds what a proxy made of the
	 * object, a 204 nothing, whatever the header names. Refused from any offset (#95).
	 */
	public function test_another_success_for_a_range_is_refused(): void {
		$bytes = random_bytes( 100 );
		foreach ( [ 201, 203, 204, 299 ] as $status ) {
			self::assertSame(
				self::unverified( self::STATUS, $status, 'bytes 4096-4195/20000' ),
				$this->both_ways( new HttpResponse( $status, [ 'content-range' => 'bytes 4096-4195/20000' ], $bytes ) ),
				(string) $status
			);
		}
		self::assertSame( self::unverified( self::STATUS, 203, '', 'bytes 0-99' ), $this->both_ways( new HttpResponse( 203, [], $bytes ), 0 ) );
	}

	/**
	 * From offset 0 the whole object holds the range where it is exactly as long: read, also with
	 * a header, which means nothing in a 200, that names the range or is in no form of the RFC. A
	 * longer or a shorter object is refused by its length, as before, and a header that names
	 * another part refuses the answer whatever its status.
	 */
	public function test_a_whole_object_for_a_range_from_offset_0_is_read_where_it_is_the_range(): void {
		$bytes = random_bytes( 100 );
		foreach ( [ [], [ 'content-range' => 'bytes 0-99/100' ], [ 'content-range' => 'bytes=0-99' ] ] as $headers ) {
			self::assertSame(
				[
					'into a file' => $bytes,
					'into memory' => $bytes,
				],
				$this->both_ways( new HttpResponse( 200, $headers, $bytes ), 0 ),
				(string) json_encode( $headers )
			);
		}
		foreach ( [ 101, 99 ] as $size ) {
			$counted = [
				'The server did not return the number of bytes that were requested.',
				[
					'expected' => 100,
					'received' => $size,
				],
			];
			self::assertSame(
				[
					'into a file' => $counted,
					'into memory' => $counted,
				],
				$this->both_ways( new HttpResponse( 200, [], str_repeat( 'w', $size ) ), 0 ),
				$size . ' bytes'
			);
		}
		$other = [
			'The server returned another part of the object than was requested.',
			[
				'expected' => 'bytes 0-99',
				'received' => 'bytes 100-199/200',
			],
		];
		self::assertSame(
			[
				'into a file' => $other,
				'into memory' => $other,
			],
			$this->both_ways( new HttpResponse( 200, [ 'content-range' => 'bytes 100-199/200' ], $bytes ), 0 )
		);
	}

	/**
	 * Such an answer is a fault of the transport, never one of the repository's data: the job
	 * ends with a code of its own, which the runner tries again as it does a network error, and
	 * not as damage (repository_damaged) or a failed MAC (authentication_failed).
	 */
	public function test_an_answer_that_does_not_show_the_range_ends_a_job_as_the_transport(): void {
		foreach ( [ new HttpResponse( 200, [], 'wwww' ), new HttpResponse( 206, [], 'wwww' ), new HttpResponse( 203, [], 'wwww' ) ] as $answer ) {
			[ $backend ] = $this->backend( [ $answer ] );
			try {
				$backend->load( ObjectType::Data, self::NAME, 4096, 4 );
				self::fail( 'The answer does not show the range.' );
			} catch ( BackendException $error ) {
				$job = JobError::from_throwable( $error );
				self::assertSame( [ BackendException::class, 'range_unverified', true ], [ $error::class, $job->code, $job->retryable ], (string) $answer->status );
			}
		}
	}

	/**
	 * The rows of the fifth review's table that the cases above do not name, for a range with a
	 * length: a range that goes past the object's end, which the server answers with the bytes up
	 * to the end and says so, is refused as another part; and an answer that names the range but
	 * holds other bytes is read: the header cannot tell it, a restore tells it when it opens the
	 * blobs and a check by the pack's hash. Two rows were read until #95 and are refused now: a
	 * partial answer without the header, which does not show which part it holds, and a 200 that
	 * names the range, which holds the whole object.
	 */
	public function test_the_rows_of_the_review_table_for_a_range_with_a_length(): void {
		$bytes = random_bytes( 100 );
		self::assertSame( self::unverified( self::UNNAMED, 206 ), $this->both_ways( new HttpResponse( 206, [], $bytes ) ), 'A partial answer without the header.' );
		self::assertSame( self::unverified( self::WHOLE, 200, 'bytes 4096-4195/20000' ), $this->both_ways( new HttpResponse( 200, [ 'content-range' => 'bytes 4096-4195/20000' ], $bytes ) ), 'A 200 that names the range.' );
		$other = random_bytes( 100 );
		self::assertSame(
			[
				'into a file' => $other,
				'into memory' => $other,
			],
			$this->both_ways( new HttpResponse( 206, [ 'content-range' => 'bytes 4096-4195/20000' ], $other ) ),
			'The range named, other bytes: read here, told when the blobs are opened.'
		);
		$refused = [
			'The server returned another part of the object than was requested.',
			[
				'expected' => 'bytes 4096-4195',
				'received' => 'bytes 4096-4149/4150',
			],
		];
		self::assertSame(
			[
				'into a file' => $refused,
				'into memory' => $refused,
			],
			$this->both_ways( new HttpResponse( 206, [ 'content-range' => 'bytes 4096-4149/4150' ], substr( $bytes, 0, 54 ) ) ),
			'A range beyond the end of the object, cut there by the server.'
		);
	}

	/**
	 * The rest of an object from an offset other than 0 is refused before any request: no length
	 * would tell whether an answer holds all of it, and an answer with no Content-Range, with a
	 * value in no form of RFC 9110 or with * for the object's length took a short rest for whole
	 * (Backend::load()). The whole object, from offset 0 without a length, is loaded as before,
	 * without a Range header.
	 */
	public function test_the_rest_of_an_object_from_an_offset_is_refused_before_any_request(): void {
		$whole             = str_repeat( 'w', 20000 );
		[ $backend, $log ] = $this->backend( [ new HttpResponse( 200, [], $whole ) ] );
		foreach ( [ 4096, 1, -1 ] as $offset ) {
			try {
				$backend->load( ObjectType::Data, self::NAME, $offset );
				self::fail( 'The rest from ' . $offset . ' was asked for.' );
			} catch ( InvalidArgument $error ) {
				self::assertSame( 'A range that does not start at the first byte of the object must give its length.', $error->getMessage() );
			}
		}
		self::assertCount( 0, $log, 'No request was sent.' );
		self::assertSame( $whole, $backend->load( ObjectType::Data, self::NAME ) );
		self::assertArrayNotHasKey( 'Range', $log[0][2] );
	}

	/**
	 * A range of one byte, whose first and last byte are the same, is read through both ways
	 * when its Content-Range names it.
	 */
	public function test_a_range_of_one_byte_that_names_itself_is_read(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'range-download' );
		try {
			$answer      = new HttpResponse( 206, [ 'content-range' => 'bytes 4096-4096/20000' ], 'x' );
			[ $backend ] = $this->backend( [ $answer, $answer ] );
			$file        = self::range_file( $directory );
			$backend->load_to_file( ObjectType::Data, self::NAME, 4096, 1, $file );
			self::assertSame( 'x', file_get_contents( $file ) );
			self::assertSame( 'x', $backend->load( ObjectType::Data, self::NAME, 4096, 1 ) );
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	/**
	 * A download that is tried again goes to the client with the same private file each time: an
	 * attempt that the server answered with an error, and one that wrote part of an answer before
	 * the connection broke, are each followed by another, and the file holds the last answer
	 * alone. Emptying the file before an attempt is the client's part (HttpClient::request(),
	 * WpHttpClientTest); the client here empties it as a client must, then writes.
	 */
	public function test_a_retried_range_download_holds_only_the_bytes_of_the_last_attempt(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'range-download' );
		try {
			$file    = self::range_file( $directory );
			$client  = new class() implements HttpClient {
				/** @var list<array{string|null, string}> The file of each attempt, and what it held when the attempt ended. */
				public array $attempts = [];

				public function request( string $method, string $url, array $headers = [], string $body = '', int $limit = 0, ?string $file = null ): HttpResponse {
					TestCase::assertNotNull( $file );
					// As a client must: the file emptied before the answer is written into it.
					$handle = fopen( $file, 'r+b' );
					TestCase::assertNotFalse( $handle );
					TestCase::assertTrue( ftruncate( $handle, 0 ) );
					$attempt = count( $this->attempts );
					$written = match ( $attempt ) {
						0       => str_repeat( 'failed', 100 ),
						1       => 'ran',
						default => 'range',
					};
					fwrite( $handle, $written );
					fclose( $handle );
					$this->attempts[] = [ $file, (string) file_get_contents( $file ) ];
					return match ( $attempt ) {
						0       => new HttpResponse( 503, [], '' ),
						1       => throw new BackendException( 'Connection reset.' ),
						default => new HttpResponse( 206, [ 'content-range' => 'bytes 10-14/20' ], '' ),
					};
				}
			};
			$backend = new RestBackend( $client, 'https://repo.example.com/site/', 'user', 'secret', 'test-agent', sleep: static function ( int $ms ): void {} );
			$backend->load_to_file( ObjectType::Data, self::NAME, 10, 5, $file );
			self::assertSame( 'range', file_get_contents( $file ) );
			self::assertSame(
				[
					[ $file, str_repeat( 'failed', 100 ) ],
					[ $file, 'ran' ],
					[ $file, 'range' ],
				],
				$client->attempts,
				'Three attempts with the same file: an error answer, part of an answer, the answer.'
			);
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	public function test_a_range_of_an_object_that_is_gone_or_refused_is_an_error_of_its_status(): void {
		$directory = \BackupsForRestic\Tests\Support\TempDir::create( 'range-download' );
		try {
			$file        = self::range_file( $directory );
			[ $backend ] = $this->backend( [ new HttpResponse( 404, [], 'not found' ) ] );
			try {
				$backend->load_to_file( ObjectType::Data, self::NAME, 0, 10, $file );
				self::fail( 'A missing pack is not a range.' );
			} catch ( NotFound $error ) {
				self::assertSame( 'load', $error->context()['operation'] ?? null );
			}
			[ $backend ] = $this->backend( [ new HttpResponse( 401, [], '' ) ] );
			$this->expectException( Unauthorized::class );
			$backend->load_to_file( ObjectType::Data, self::NAME, 0, 10, $file );
		} finally {
			\BackupsForRestic\Tests\Support\TempDir::remove( $directory );
		}
	}

	public function test_an_empty_range_or_one_before_the_object_is_not_asked_for(): void {
		[ $backend, $log ] = $this->backend( [] );
		foreach ( [ [ 0, 0 ], [ -1, 10 ] ] as [ $offset, $length ] ) {
			try {
				$backend->load_to_file( ObjectType::Data, self::NAME, $offset, $length, '/nonexistent' );
				self::fail( 'An empty range is refused.' );
			} catch ( InvalidArgument $error ) {
				self::assertSame( 'A range to download must start in the object and hold at least one byte.', $error->getMessage() );
			}
		}
		self::assertCount( 0, $log );
	}

	public function test_answers_whose_body_nothing_uses_are_cut_short_and_listings_have_a_limit_too(): void {
		[ $backend, $log ] = $this->backend(
			[
				new HttpResponse( 200, [ 'content-length' => '7' ], '' ),
				new HttpResponse( 200, [], '' ),
				new HttpResponse( 200, [], '' ),
				new HttpResponse( 200, [], '[]' ),
			]
		);
		$backend->size( ObjectType::Snapshots, self::NAME );
		$backend->save( ObjectType::Snapshots, self::NAME, 'content' );
		$backend->delete( ObjectType::Snapshots, self::NAME );
		$backend->list( ObjectType::Data );

		self::assertSame( [ 'HEAD', 'POST', 'DELETE', 'GET' ], array_column( $log->getArrayCopy(), 0 ) );
		self::assertSame( [ 65536, 65536, 65536, 134217728 ], array_column( $log->getArrayCopy(), 4 ) );
	}

	public function test_requests_carry_basic_auth_and_never_put_credentials_into_urls(): void {
		[ $backend, $log ] = $this->backend( [ new HttpResponse( 200, [], 'data' ) ] );
		self::assertSame( 'data', $backend->load( ObjectType::Snapshots, self::NAME ) );
		[ $method, $url, $headers ] = $log[0];
		self::assertSame( 'GET', $method );
		self::assertSame( 'https://repo.example.com/site/snapshots/' . self::NAME, $url );
		self::assertSame( 'Basic ' . base64_encode( 'user:secret' ), $headers['Authorization'] );
		self::assertSame( 'test-agent', $headers['User-Agent'] );
		self::assertStringNotContainsString( 'secret', $url );
	}

	public function test_ranged_reads_and_v2_listing(): void {
		[ $backend, $log ] = $this->backend(
			[
				new HttpResponse( 206, [ 'content-range' => 'bytes 10-12/20' ], 'abc' ),
				new HttpResponse( 200, [ 'content-type' => 'application/vnd.x.restic.rest.v2' ], '[{"name":"' . self::NAME . '","size":42}]' ),
				new HttpResponse( 200, [], '["' . self::NAME . '"]' ),
			]
		);
		self::assertSame( 'abc', $backend->load( ObjectType::Data, self::NAME, 10, 3 ) );
		self::assertSame( 'bytes=10-12', $log[0][2]['Range'] );
		self::assertSame( [ self::NAME => 42 ], $backend->list( ObjectType::Index ) );
		self::assertSame( 'application/vnd.x.restic.rest.v2', $log[1][2]['Accept'] );
		self::assertSame( [ self::NAME => -1 ], $backend->list( ObjectType::Index ), 'v1 listings are accepted.' );
	}

	public function test_listing_skips_names_that_are_not_object_ids(): void {
		[ $backend ] = $this->backend(
			[
				new HttpResponse( 200, [], '[{"name":"12","size":1},{"name":".DS_Store","size":2},{"name":"' . strtoupper( self::NAME ) . '","size":3},{"name":"' . self::NAME . '","size":4}]' ),
				new HttpResponse( 200, [], '["12","' . self::NAME . '"]' ),
			]
		);
		self::assertSame( [ self::NAME => 4 ], $backend->list( ObjectType::Snapshots ) );
		self::assertSame( [ self::NAME => -1 ], $backend->list( ObjectType::Snapshots ) );
	}

	public function test_listing_rejects_negative_sizes(): void {
		[ $backend ] = $this->backend( [ new HttpResponse( 200, [], '[{"name":"' . self::NAME . '","size":-1}]' ) ] );
		$this->expectException( BackendException::class );
		$backend->list( ObjectType::Snapshots );
	}

	public function test_transient_failures_are_retried(): void {
		[ $backend, $log ] = $this->backend( [ new BackendException( 'reset' ), new HttpResponse( 503, [], '' ), new HttpResponse( 200, [], 'ok' ) ] );
		self::assertSame( 'ok', $backend->load( ObjectType::Snapshots, self::NAME ) );
		self::assertCount( 3, $log );
	}

	public function test_upload_retries_the_same_bytes_and_stops_after_five_server_refusals(): void {
		$delays    = [];
		$responses = [
			new HttpResponse( 429, [], '' ),
			...array_fill( 0, 4, new HttpResponse( 503, [], '' ) ),
			new HttpResponse( 200, [], '' ),
		];

		[ $backend, $log ] = $this->backend(
			$responses,
			sleep: static function ( int $ms ) use ( &$delays ): void {
				$delays[] = $ms;
			}
		);
		try {
			$backend->save( ObjectType::Data, self::NAME, 'same bytes' );
			self::fail( 'A sixth POST must not be sent.' );
		} catch ( BackendException $error ) {
			self::assertSame( 503, $error->context()['status'] );
		}
		self::assertSame( [ 500, 1000, 2000, 4000 ], $delays );
		self::assertSame( 'POST', $log[0][0] );
		self::assertSame( 'same bytes', $log[0][3] );
		self::assertSame( array_fill( 0, 5, $log[0] ), $log->getArrayCopy() );
	}

	/** @return iterable<string, array{ObjectType, string, HttpResponse|BackendException}> */
	public static function uploads_without_a_retry(): iterable {
		yield 'lost response' => [ ObjectType::Data, self::NAME, new BackendException( 'Connection reset' ) ];
		yield 'repository config' => [ ObjectType::Config, 'config', new HttpResponse( 503, [], '' ) ];
		yield 'storage quota' => [ ObjectType::Data, self::NAME, new HttpResponse( 507, [], '' ) ];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'uploads_without_a_retry' )]
	public function test_a_single_attempt_upload_is_never_sent_twice( ObjectType $type, string $name, HttpResponse|BackendException $first ): void {
		[ $backend, $log ] = $this->backend( [ $first, new HttpResponse( 200, [], '' ) ] );
		$this->expectException( BackendException::class );
		try {
			$backend->save( $type, $name, 'body' );
		} finally {
			self::assertCount( 1, $log );
		}
	}

	public function test_existing_upload_of_the_same_size_counts_as_success(): void {
		[ $backend ] = $this->backend( [ new HttpResponse( 403, [], '' ), new HttpResponse( 200, [ 'content-length' => '4' ], '' ) ] );
		$backend->save( ObjectType::Data, self::NAME, 'body' );
		$this->expectNotToPerformAssertions();
	}

	public function test_existing_config_is_an_error(): void {
		[ $backend ] = $this->backend( [ new HttpResponse( 403, [], '' ) ] );
		$this->expectException( AlreadyExists::class );
		$backend->save( ObjectType::Config, 'config', 'body' );
	}

	/**
	 * @return iterable<string, array{int, class-string<\Throwable>}>
	 */
	public static function failures(): iterable {
		yield '404' => [ 404, NotFound::class ];
		yield '401' => [ 401, Unauthorized::class ];
		yield '403' => [ 403, Unauthorized::class ];
		yield '507' => [ 507, QuotaExceeded::class ];
		yield '418' => [ 418, BackendException::class ];
	}

	/**
	 * @param class-string<\Throwable> $exception
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'failures' )]
	public function test_status_codes_map_to_typed_exceptions( int $status, string $exception ): void {
		[ $backend ] = $this->backend( [ new HttpResponse( $status, [], '' ) ] );
		$this->expectException( $exception );
		$backend->load( ObjectType::Snapshots, self::NAME );
	}

	public function test_hash_mismatch_on_upload(): void {
		[ $backend ] = $this->backend( [ new HttpResponse( 400, [], '' ) ] );
		$this->expectException( UploadRejected::class );
		$backend->save( ObjectType::Data, self::NAME, 'body' );
	}

	public function test_append_only_refusal_and_idempotent_deletes(): void {
		[ $backend ] = $this->backend( [ new HttpResponse( 404, [], '' ), new HttpResponse( 403, [], '' ) ] );
		$backend->delete( ObjectType::Snapshots, self::NAME );
		$this->expectException( AppendOnlyRefused::class );
		$backend->delete( ObjectType::Snapshots, self::NAME );
	}

	public function test_only_https_urls_without_credentials_are_accepted(): void {
		$client = $this->createStub( HttpClient::class );
		foreach ( [ 'http://repo.example.com/', 'https://user:pass@repo.example.com/', 'https://repo.example.com/?x=1', 'repo.example.com' ] as $url ) {
			try {
				new RestBackend( $client, $url );
				self::fail( 'Accepted ' . $url );
			} catch ( InvalidArgument ) {
				self::assertTrue( true );
			}
		}
	}

	public function test_object_names_are_validated(): void {
		[ $backend ] = $this->backend( [] );
		$this->expectException( InvalidArgument::class );
		$backend->load( ObjectType::Snapshots, '../config' );
	}
}
