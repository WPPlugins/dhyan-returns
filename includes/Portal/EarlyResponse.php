<?php
/**
 * Ends the guest lookup's response before the access link email is sent.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

defined( 'ABSPATH' ) || exit;

/**
 * The guest lookup answers the same redirect and notice whether or not the
 * order number and email match; only a match sends an email. So the visitor
 * cannot tell the two apart by the response time, the response is finished
 * before the email is sent:
 *
 * - with `fastcgi_finish_request()` (PHP-FPM) or `litespeed_finish_request()`
 *   (LiteSpeed) when the server offers one;
 * - otherwise (for example Apache with mod_php) by closing the response
 *   ourselves: `Content-Length: 0` and `Connection: close` on the redirect,
 *   `ignore_user_abort( true )`, end the output buffers, `flush()`.
 *
 * `prepare()` runs before the lookup and decides from the server only,
 * never from the result, so a match and a miss get the same headers.
 * `finish()` runs on `shutdown` for every lookup, match or not, so both end
 * the response at the same point; on a match the email is sent after it.
 *
 * It degrades to the simple behaviour (the email is sent before the response
 * ends, nothing else changes) when headers were already sent, when output
 * compression is on, or when an output buffer is not empty, cannot be
 * removed or compresses. Nothing is stored: the raw token stays in memory
 * (`AccessLinkMailer`).
 *
 * The PHP functions are injectable, so the decisions are unit-tested.
 */
final class EarlyResponse {

	/** `finish()` did nothing (not prepared, or already finished). */
	public const NONE = 'none';

	/** `finish()` used `fastcgi_finish_request()`. */
	public const FASTCGI = 'fastcgi';

	/** `finish()` used `litespeed_finish_request()`. */
	public const LITESPEED = 'litespeed';

	/** `finish()` closed the response itself. */
	public const CLOSE = 'close';

	/** Output handlers that compress (a `Content-Length: 0` would be wrong after them). */
	private const COMPRESSING_HANDLERS = array( 'ob_gzhandler', 'zlib output compression' );

	/**
	 * The instance of this page load.
	 *
	 * @var self|null
	 */
	private static ?self $shared = null;

	/**
	 * PHP functions by name.
	 *
	 * @var array<string, callable>
	 */
	private array $php;

	/**
	 * Whether `prepare()` sent the closing headers.
	 *
	 * @var bool
	 */
	private bool $prepared = false;

	/**
	 * Whether `finish()` ran.
	 *
	 * @var bool
	 */
	private bool $finished = false;

	/**
	 * How `finish()` ended the response.
	 *
	 * @var string
	 */
	private string $method = self::NONE;

	/**
	 * Constructor.
	 *
	 * @param array<string, callable> $php Replacements for the PHP functions used (tests): function_exists, headers_sent,
	 *                                     ini_get, ob_get_status, ob_get_level, ob_end_flush, header,
	 *                                     ignore_user_abort, flush, fastcgi_finish_request, litespeed_finish_request.
	 */
	public function __construct( array $php = array() ) {
		$this->php = $php + array(
			'function_exists'          => 'function_exists',
			'headers_sent'             => static function (): bool {
				return headers_sent();
			},
			'ini_get'                  => 'ini_get',
			'ob_get_status'            => 'ob_get_status',
			'ob_get_level'             => 'ob_get_level',
			'ob_end_flush'             => 'ob_end_flush',
			'header'                   => 'header',
			'ignore_user_abort'        => 'ignore_user_abort',
			'flush'                    => 'flush',
			'fastcgi_finish_request'   => 'fastcgi_finish_request',
			'litespeed_finish_request' => 'litespeed_finish_request',
		);
	}

	/**
	 * The instance of this page load (prepared by the lookup, finished on `shutdown`).
	 */
	public static function shared(): self {
		if ( null === self::$shared ) {
			self::$shared = new self();
		}

		return self::$shared;
	}

	/**
	 * Before the lookup: when the server has no finish function and the
	 * response can be closed early, send `Content-Length: 0` and
	 * `Connection: close`. (A server filter that compresses the empty body,
	 * such as Apache mod_deflate on redirects, drops the length; the browser
	 * then waits for the end of the request.)
	 *
	 * @return bool Whether the response will be closed by `finish()` itself.
	 */
	public function prepare(): bool {
		if ( $this->prepared ) {
			return true;
		}

		if ( $this->has_finish_function() || ! $this->can_close_early() ) {
			return false;
		}

		( $this->php['header'] )( 'Content-Length: 0' );
		( $this->php['header'] )( 'Connection: close' );

		$this->prepared = true;

		return true;
	}

	/**
	 * On `shutdown`: let the visitor go. Runs once; later calls do nothing.
	 * How it ended: `finished_with()`.
	 */
	public function finish(): void {
		if ( $this->finished ) {
			return;
		}
		$this->finished = true;
		$this->method   = $this->end_response();
	}

	/**
	 * How `finish()` ended the response: one of the class constants (NONE before it ran).
	 */
	public function finished_with(): string {
		return $this->method;
	}

	/**
	 * End the response.
	 *
	 * @return string One of the class constants.
	 */
	private function end_response(): string {
		if ( $this->exists( 'fastcgi_finish_request' ) ) {
			( $this->php['fastcgi_finish_request'] )();
			return self::FASTCGI;
		}

		if ( $this->exists( 'litespeed_finish_request' ) ) {
			( $this->php['litespeed_finish_request'] )();
			return self::LITESPEED;
		}

		if ( ! $this->prepared ) {
			return self::NONE;
		}

		// Keep running after the browser has the redirect and closes the connection.
		( $this->php['ignore_user_abort'] )( true );

		// Hand everything to the server (WordPress usually ended the buffers at shutdown priority 1 already).
		while ( (int) ( $this->php['ob_get_level'] )() > 0 ) {
			$status = ( $this->php['ob_get_status'] )();
			if ( ! is_array( $status ) || ! self::is_removable( $status ) || false === ( $this->php['ob_end_flush'] )() ) {
				break;
			}
		}

		( $this->php['flush'] )();

		return self::CLOSE;
	}

	/**
	 * Whether `prepare()` sent the closing headers (tests).
	 */
	public function is_prepared(): bool {
		return $this->prepared;
	}

	/**
	 * Whether the server offers a function that ends the response.
	 */
	private function has_finish_function(): bool {
		return $this->exists( 'fastcgi_finish_request' ) || $this->exists( 'litespeed_finish_request' );
	}

	/**
	 * Whether the redirect can be closed with `Content-Length: 0` (else: the email is sent before the response ends).
	 */
	private function can_close_early(): bool {
		if ( ( $this->php['headers_sent'] )() ) {
			return false;
		}

		$compression = strtolower( trim( (string) ( $this->php['ini_get'] )( 'zlib.output_compression' ) ) );
		if ( '' !== $compression && '0' !== $compression && 'off' !== $compression ) {
			return false;
		}

		$levels = ( $this->php['ob_get_status'] )( true );
		foreach ( is_array( $levels ) ? $levels : array() as $level ) {
			if ( ! is_array( $level ) || ! self::is_removable( $level ) || 0 < (int) ( $level['buffer_used'] ?? 0 ) || in_array( (string) ( $level['name'] ?? '' ), self::COMPRESSING_HANDLERS, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an output buffer may be ended.
	 *
	 * @param array<string, mixed> $status One entry of `ob_get_status()`.
	 */
	private static function is_removable( array $status ): bool {
		return 0 !== ( (int) ( $status['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_REMOVABLE );
	}

	/**
	 * Whether a PHP function exists (and has a callable here).
	 *
	 * @param string $name Function name.
	 */
	private function exists( string $name ): bool {
		return isset( $this->php[ $name ] ) && (bool) ( $this->php['function_exists'] )( $name );
	}
}
