<?php
/**
 * Emails a guest access link.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Access\AccessGrant;
use DhyanSoftware\Returns\Email\CustomerAccessLink;
use DhyanSoftware\Returns\Email\Dispatcher;
use DhyanSoftware\Returns\Email\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the one-time access link of a guest lookup to the order's billing
 * email, and only there, through the `CustomerAccessLink` WooCommerce email
 * (M7; M5 sent a wrapped message).
 *
 * Timing: the lookup answers the same message for a match and a non-match.
 * To keep the response time from telling them apart, the email is queued on
 * an `Email\Dispatcher` and sent on `shutdown` (priority 20), after the
 * lookup's response has ended (`EarlyResponse`, priority 19, for every
 * lookup): `fastcgi_finish_request()` / `litespeed_finish_request()` when the
 * server offers one of them, otherwise (for example Apache mod_php) a
 * `Content-Length: 0` + `Connection: close` redirect, ended output buffers
 * and `flush()`. Where the response cannot be ended early (headers already
 * sent, output compression, a buffer that holds output), the email is sent
 * before the connection closes.
 *
 * The grant (raw token) is held in memory only, never stored, logged, cached
 * or passed to one of this plugin's hooks. The token is in the email body by
 * necessity, so WordPress mail filters and mail-logging plugins can see it.
 */
final class AccessLinkMailer {

	/**
	 * This mailer's queue (its own: `send_queued()` sends only access links).
	 *
	 * @var Dispatcher
	 */
	private Dispatcher $dispatcher;

	/**
	 * Links queued so far (makes each queue key unique).
	 *
	 * @var int
	 */
	private int $queued = 0;

	/**
	 * Constructor.
	 *
	 * @param Dispatcher|null $dispatcher Queue; default: a queue sent from this mailer's `shutdown` callback.
	 */
	public function __construct( ?Dispatcher $dispatcher = null ) {
		$this->dispatcher = $dispatcher ?? new Dispatcher(
			function (): void {
				add_action( 'shutdown', array( $this, 'finish_and_send' ), 20 );
			}
		);
	}

	/**
	 * Queue a link for sending at shutdown.
	 *
	 * @param AccessGrant $grant    Issued access token.
	 * @param string      $base_url Guest portal page URL (built on the server).
	 */
	public function queue( AccessGrant $grant, string $base_url ): void {
		$this->dispatcher->queue(
			'access_link:' . ( ++$this->queued ), // Each matched lookup sends its own link.
			static function () use ( $grant, $base_url ): bool {
				$email = Emails::email( 'Dhyan_Returns_Customer_Access_Link' );

				return $email instanceof CustomerAccessLink && $email->trigger_link( $grant, $base_url );
			}
		);
	}

	/**
	 * Hooked to `shutdown`: let the visitor go, then send.
	 */
	public function finish_and_send(): void {
		$this->dispatcher->finish_and_send();
	}

	/**
	 * Send every queued link now.
	 *
	 * @return int Emails WordPress accepted.
	 */
	public function send_queued(): int {
		return $this->dispatcher->flush();
	}

	/**
	 * Number of queued links (tests).
	 */
	public function count_queued(): int {
		return $this->dispatcher->count();
	}
}
