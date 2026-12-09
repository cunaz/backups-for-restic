<?php
declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A browser of the test site, as the admin page's requests reach the plugin: logged in through
 * wp-login.php, with the cookies that the site sets and the REST nonce of that login session. It
 * keeps the cookies of every answer that it reads. An answer that it drops, as one that a proxy
 * lost, changes nothing that it holds: neither its headers nor its body are read. An answer that
 * arrives late sets its cookies only when the test delivers it.
 */
final class BrowserSession {

	/**
	 * Cookies by name, as the site set them.
	 *
	 * @var array<string, string>
	 */
	private array $cookies = [];

	private string $nonce = '';

	/**
	 * Names of the cookies that the last answer that the browser read set, in their order.
	 *
	 * @var list<string>
	 */
	private array $answered = [];

	/**
	 * The Set-Cookie lines of the answer that is being read, while its cookies are held back
	 * (api_answered_late()); null while every answer sets its cookies as it arrives.
	 *
	 * @var list<string>|null
	 */
	private ?array $held = null;

	/**
	 * What authenticates the REST requests in place of the login session's nonce: an application
	 * password as "user:password", headers, or both; null while the nonce does.
	 *
	 * @var array{string|null, list<string>}|null
	 */
	private ?array $otherwise = null;

	private function __construct() {}

	/**
	 * Logs a WordPress user in with their password, as the login form does, and fetches the REST
	 * nonce of that session as the admin page gets it.
	 *
	 * @param string $login    User login.
	 * @param string $password WordPress password.
	 * @return self The logged-in browser.
	 */
	public static function login( string $login = 'admin', string $password = TestSite::ADMIN_PASSWORD ): self {
		$browser = new self();
		// wp-login.php refuses a login without the cookie it sets to see that cookies work.
		$browser->cookies['wordpress_test_cookie'] = 'WP%20Cookie%20check';
		[ $status, $body ]                         = $browser->send(
			'POST',
			'/wp-login.php',
			http_build_query(
				[
					'log'        => $login,
					'pwd'        => $password,
					'wp-submit'  => 'Log In',
					'testcookie' => '1',
				]
			),
			[ 'Content-Type: application/x-www-form-urlencoded' ]
		);
		Assert::assertSame( 302, $status, 'The login form redirects after a login: ' . substr( $body, 0, 500 ) );
		[ $status, $nonce ] = $browser->send( 'GET', '/wp-admin/admin-ajax.php?action=rest-nonce' );
		Assert::assertSame( 200, $status, $nonce );
		Assert::assertMatchesRegularExpression( '/\A[0-9a-f]{10}\z/', $nonce );
		$browser->nonce = $nonce;
		return $browser;
	}

	/**
	 * Calls the plugin's REST API as the admin page does, with the session's cookies and nonce,
	 * and keeps the cookies of the answer.
	 *
	 * @param array<string, mixed>|null $data JSON body.
	 * @return array{int, array<mixed>, string} Status, decoded body, raw body.
	 */
	public function api( string $method, string $route, ?array $data = null ): array {
		[ $status, $body ] = $this->send( $method, self::route( $route ), null === $data ? null : (string) json_encode( $data ), [ 'Content-Type: application/json', ...( null === $this->otherwise ? [ 'X-WP-Nonce: ' . $this->nonce ] : $this->otherwise[1] ) ], $this->otherwise[0] ?? null );
		$decoded           = json_decode( $body, true );
		return [ $status, is_array( $decoded ) ? $decoded : [], $body ];
	}

	/**
	 * Calls the plugin's REST API as api() does and reads the answer, but holds back the cookies
	 * that it sets, as of an answer that reaches the browser late: the requests that the browser
	 * sends meanwhile go without them, until deliver() takes them in.
	 *
	 * @param array<string, mixed>|null $data JSON body.
	 * @return array{int, array<mixed>, string, list<string>} Status, decoded body, raw body, and the
	 *                                                        Set-Cookie lines of the answer.
	 */
	public function api_answered_late( string $method, string $route, ?array $data = null ): array {
		$this->held = [];
		try {
			[ $status, $decoded, $raw ] = $this->api( $method, $route, $data );
			return [ $status, $decoded, $raw, $this->held ];
		} finally {
			$this->held = null;
		}
	}

	/**
	 * Takes in the cookies of an answer that api_answered_late() read, as the browser does when
	 * the answer arrives at last.
	 *
	 * @param list<string> $set_cookies The answer's Set-Cookie lines.
	 */
	public function deliver( array $set_cookies ): void {
		$this->answered = [];
		foreach ( $set_cookies as $line ) {
			$this->take( $line );
		}
	}

	/**
	 * Sends a request to a page of the site with the browser's cookies, as a form or a script of
	 * another plugin's page does, and keeps the cookies of the answer.
	 *
	 * @param list<string> $headers Further request headers.
	 * @return array{int, string} Status and body.
	 */
	public function page( string $method, string $path, ?string $body = null, array $headers = [] ): array {
		return $this->send( $method, $path, $body, $headers );
	}

	/**
	 * Authenticates the REST requests from now on otherwise than with the login session's nonce,
	 * as a client that keeps the cookies of a login from before in its jar: with an application
	 * password, or with headers that a plugin of the site takes.
	 *
	 * @param string|null  $application_password "user:password", or null for none.
	 * @param list<string> $headers              Header lines.
	 */
	public function authenticate_otherwise( ?string $application_password, array $headers = [] ): void {
		$this->otherwise = [ $application_password, $headers ];
	}

	/**
	 * The names of the cookies that the last answer that the browser read set, in their order.
	 *
	 * @return list<string> Names.
	 */
	public function answer_cookies(): array {
		return $this->answered;
	}

	/**
	 * The cookies that the browser holds, by name, as the site set them.
	 *
	 * @return array<string, string> Values by name.
	 */
	public function cookies(): array {
		return $this->cookies;
	}

	/**
	 * Sends a request to the plugin's REST API and drops the answer, as a proxy that timed out
	 * does: the server handles the request, and the browser gets neither the headers nor the
	 * body of its answer.
	 *
	 * @param array<string, mixed>|null $data JSON body.
	 */
	public function api_losing_the_answer( string $method, string $route, ?array $data = null ): void {
		$handle = curl_init( TestSite::url() . self::route( $route ) );
		curl_setopt_array(
			$handle,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_TIMEOUT        => 120,
				CURLOPT_HTTPHEADER     => [ 'Content-Type: application/json', 'X-WP-Nonce: ' . $this->nonce, ...$this->cookie_header() ],
				CURLOPT_POSTFIELDS     => null === $data ? '' : (string) json_encode( $data ),
			]
		);
		curl_exec( $handle );
	}

	/**
	 * The value of a cookie that the browser holds, as the site set it.
	 *
	 * @return string|null Value, or null for a cookie that it does not hold.
	 */
	public function cookie( string $name ): ?string {
		return $this->cookies[ $name ] ?? null;
	}

	/**
	 * Holds a cookie with this value from now on, as one that another browser held; null drops it.
	 */
	public function set_cookie( string $name, ?string $value ): void {
		if ( null === $value ) {
			unset( $this->cookies[ $name ] );
			return;
		}
		$this->cookies[ $name ] = $value;
	}

	/** The plugin's REST route under the site's plain permalinks, as TestSite::api() asks for it. */
	private static function route( string $route ): string {
		return '/?rest_route=/backups-for-restic/v1' . $route;
	}

	/**
	 * The Cookie header of the cookies that the browser holds; none while it holds none.
	 *
	 * @return list<string> Header lines.
	 */
	private function cookie_header(): array {
		$pairs = [];
		foreach ( $this->cookies as $name => $value ) {
			$pairs[] = $name . '=' . $value;
		}
		return [] === $pairs ? [] : [ 'Cookie: ' . implode( '; ', $pairs ) ];
	}

	/**
	 * Keeps the cookie of a Set-Cookie line of an answer, and drops one set to expire, as at a
	 * logout; any other line changes nothing.
	 */
	private function take( string $line ): void {
		if ( 1 !== preg_match( '/\ASet-Cookie:\s*([^=;\s]+)=([^;\r\n]*)(.*)\z/is', $line, $match ) ) {
			return;
		}
		$this->answered[] = $match[1];
		if ( 1 === preg_match( '/;\s*(Max-Age=0|Max-Age=-|expires=[^;]*1970)/i', $match[3] ) || 'deleted' === $match[2] ) {
			unset( $this->cookies[ $match[1] ] );
		} else {
			$this->cookies[ $match[1] ] = $match[2];
		}
	}

	/**
	 * Sends a request with the browser's cookies and keeps the cookies that its answer sets: a
	 * cookie set to expire, as at a logout, is dropped.
	 *
	 * @param list<string> $headers  Further request headers.
	 * @param string|null  $password "user:password" of an application password, or null for none.
	 * @return array{int, string} Status and body.
	 */
	private function send( string $method, string $path, ?string $body = null, array $headers = [], ?string $password = null ): array {
		$handle  = curl_init( TestSite::url() . $path );
		$options = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_TIMEOUT        => 120,
			CURLOPT_HTTPHEADER     => [ ...$headers, ...$this->cookie_header() ],
			CURLOPT_HEADERFUNCTION => function ( $curl, string $line ): int {
				if ( null !== $this->held && 1 === preg_match( '/\ASet-Cookie:/i', $line ) ) {
					$this->held[] = $line;
				} else {
					$this->take( $line );
				}
				return strlen( $line );
			},
		];
		if ( null !== $body ) {
			$options[ CURLOPT_POSTFIELDS ] = $body;
		}
		if ( null !== $password ) {
			$options[ CURLOPT_USERPWD ] = $password;
		}
		curl_setopt_array( $handle, $options );
		$this->answered = [];
		$answer         = curl_exec( $handle );
		return [ (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ), is_string( $answer ) ? $answer : '' ];
	}
}
