<?php
/**
 * Deferred email queue.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Holds the emails a page load wants to send and sends them after the
 * response.
 *
 * Hook callbacks only queue a key and a closure that holds IDs (never an
 * email address, a token or a coupon code). The queue is sent on `shutdown`,
 * after `fastcgi_finish_request()` / `litespeed_finish_request()` has let the
 * visitor go when the server offers one of them; without them (for example
 * Apache mod_php) the emails are sent before the connection closes.
 *
 * - One email per key per page load: a key that was queued (or sent) before
 *   is ignored, so a hook that fires twice sends one email.
 * - Each email runs in its own try/catch: a failing email never stops the
 *   others and never shows an error to the visitor; the error handler gets
 *   the key and the exception (it logs fixed text only).
 * - `flush()` sends the queue now (tests, and the shutdown callback).
 *
 * Plain PHP: the shutdown registration and the error handler are injected,
 * so the queue rules are unit-tested.
 */
final class Dispatcher {

	/**
	 * Queued senders by key.
	 *
	 * @var array<string, callable(): bool>
	 */
	private array $queue = array();

	/**
	 * Every key queued during this page load.
	 *
	 * @var array<string, true>
	 */
	private array $seen = array();

	/**
	 * Whether the scheduler ran.
	 *
	 * @var bool
	 */
	private bool $scheduled = false;

	/**
	 * Called once, with the flush callback, when the first email is queued.
	 *
	 * @var callable(callable): void
	 */
	private $scheduler;

	/**
	 * Called with the key and the exception of a failing email.
	 *
	 * @var callable(string, \Throwable): void
	 */
	private $on_error;

	/**
	 * Constructor.
	 *
	 * @param callable|null $scheduler Receives the shutdown callback once; default: WordPress `shutdown` action, priority 20.
	 * @param callable|null $on_error  Receives ( key, exception ); default: one fixed warning in the WooCommerce log.
	 */
	public function __construct( ?callable $scheduler = null, ?callable $on_error = null ) {
		$this->scheduler = $scheduler ?? static function ( callable $callback ): void {
			add_action( 'shutdown', $callback, 20 );
		};
		$this->on_error  = $on_error ?? static function ( string $key, \Throwable $error ): void {
			unset( $error ); // Never logged: an exception message may hold an address.
			Emails::log( 'A Dhyan Returns email (' . Dispatcher::type_of( $key ) . ') failed while sending and was skipped.' );
		};
	}

	/**
	 * Queue an email.
	 *
	 * @param string   $key  Type and subject, for example "received:12".
	 * @param callable $send Sends the email; returns whether it was sent.
	 * @return bool Whether it was queued (false when the key was queued before in this page load).
	 */
	public function queue( string $key, callable $send ): bool {
		if ( '' === $key || isset( $this->seen[ $key ] ) ) {
			return false;
		}

		$this->seen[ $key ]  = true;
		$this->queue[ $key ] = $send;

		if ( ! $this->scheduled ) {
			$this->scheduled = true;
			( $this->scheduler )( array( $this, 'finish_and_send' ) );
		}

		return true;
	}

	/**
	 * Whether a key is waiting to be sent.
	 *
	 * @param string $key Key.
	 */
	public function has( string $key ): bool {
		return isset( $this->queue[ $key ] );
	}

	/**
	 * Number of emails waiting.
	 */
	public function count(): int {
		return count( $this->queue );
	}

	/**
	 * Keys waiting, in queue order.
	 *
	 * @return string[]
	 */
	public function keys(): array {
		return array_keys( $this->queue );
	}

	/**
	 * Shutdown callback: let the visitor go, then send.
	 */
	public function finish_and_send(): void {
		if ( array() === $this->queue ) {
			return;
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		$this->flush();
	}

	/**
	 * Send every queued email now, each on its own.
	 *
	 * Emails queued while sending (a hook fired by another email) are sent in
	 * the same flush.
	 *
	 * @return int Emails sent.
	 */
	public function flush(): int {
		$sent = 0;

		while ( array() !== $this->queue ) {
			$queue       = $this->queue;
			$this->queue = array();

			foreach ( $queue as $key => $send ) {
				try {
					if ( true === $send() ) {
						++$sent;
					}
				} catch ( \Throwable $error ) {
					( $this->on_error )( (string) $key, $error );
				}
			}
		}

		return $sent;
	}

	/**
	 * The type part of a key ("received:12" → "received"), for log texts.
	 *
	 * @param string $key Key.
	 */
	public static function type_of( string $key ): string {
		$type = strstr( $key, ':', true );
		$type = false === $type ? $key : $type;

		return (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $type ) );
	}
}
