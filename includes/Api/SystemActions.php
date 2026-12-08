<?php
/**
 * Request actions as the store itself.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Api;

use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\RequestService;
use DhyanSoftware\Returns\Requests\TransitionRules;
use DhyanSoftware\Returns\Requests\ValidationException;
use DhyanSoftware\Returns\Resolution\CreditOutcome;
use DhyanSoftware\Returns\Resolution\StoreCreditService;

defined( 'ABSPATH' ) || exit;

/**
 * Request actions for code that acts for the store without a merchant
 * present (scheduled jobs, rules): recorded with `Actor::SYSTEM` and actor
 * ID 0, and **without a capability check**. Reached through
 * `Api::system()`. PHP only: no form, admin-post action or REST route calls
 * these, so a visitor can never reach them; the calling extension decides
 * when they run.
 *
 * Everything else is the merchant's code path: the per-order lock, the
 * fresh read, the state machine (`Domain\Status`, `TransitionRules`), the
 * compare-and-set update, the events, the order note and the plugin's
 * actions (`dhyan_returns_status_changed` with actor `system`, the store
 * credit actions) and emails.
 *
 * @api
 * @since 1.1.0
 */
final class SystemActions {

	/**
	 * Request transitions.
	 *
	 * @var RequestService
	 */
	private RequestService $service;

	/**
	 * Store credit.
	 *
	 * @var StoreCreditService
	 */
	private StoreCreditService $credits;

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Event storage.
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Constructor.
	 *
	 * @param RequestService|null     $service  Request transitions.
	 * @param StoreCreditService|null $credits  Store credit.
	 * @param RequestRepository|null  $requests Request storage.
	 * @param EventRepository|null    $events   Event storage.
	 */
	public function __construct( ?RequestService $service = null, ?StoreCreditService $credits = null, ?RequestRepository $requests = null, ?EventRepository $events = null ) {
		$this->requests = $requests ?? new RequestRepository();
		$this->events   = $events ?? new EventRepository();
		$this->service  = $service ?? new RequestService( null, null, $this->requests, new ItemRepository(), $this->events );
		$this->credits  = $credits ?? new StoreCreditService( $this->service, $this->requests, $this->events );
	}

	/**
	 * Approve a request (requested → approved). The message, when given, is
	 * a customer-visible message and goes into the approved email.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $message    Message to the customer (optional, at most 2000 characters).
	 * @throws ValidationException When the transition is refused or the order is busy; nothing was written.
	 */
	public function approve( int $request_id, string $message = '' ): ReturnRequest {
		return $this->service->system_approve( $request_id, $message );
	}

	/**
	 * Complete a request (approved or received → completed): an exchange,
	 * or a request whose refund or store credit is recorded.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $note       Note (optional; a customer-visible message for an exchange, otherwise private).
	 * @throws ValidationException When the transition is refused (`resolution_pending` before a refund or credit) or the order is busy.
	 */
	public function complete( int $request_id, string $note = '' ): ReturnRequest {
		return $this->service->system_complete( $request_id, $note );
	}

	/**
	 * Issue the store credit of an approved or received store-credit request
	 * and complete it (as the store). The same rules as the merchant's form:
	 * one credit per request, the amount above 0 and at most the limit
	 * (`dhyan_returns_store_credit_limit`), a billing email.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $amount     Amount (decimal string, for example "25.00").
	 * @throws ValidationException When a rule is broken or the order is busy; nothing was issued.
	 * @throws \RuntimeException When the credit was made but its event could not be stored (a retry records it).
	 */
	public function issue_store_credit( int $request_id, string $amount ): CreditOutcome {
		return $this->credits->system_issue( $request_id, $amount );
	}

	/**
	 * Add a note to a request's history: private (`note`), or a message the
	 * customer sees on the request page and in the data export (`message`).
	 * Plain text (`sanitize_textarea_field()`, line breaks kept), 1 to 2000
	 * characters. Sends no email and changes no status.
	 *
	 * @param int    $request_id       Request ID.
	 * @param string $body             Text.
	 * @param bool   $customer_visible Whether the customer sees it.
	 * @throws ValidationException When the request does not exist (`request_not_found`), the text is empty (`reason_required`) or longer than 2000 characters (`text_too_long`).
	 */
	public function add_note( int $request_id, string $body, bool $customer_visible = false ): void {
		$request = $this->requests->find_by_id( $request_id );
		if ( null === $request ) {
			$missing = new ValidationException( ActionError::errors( ActionError::NOT_FOUND ) );
			throw $missing;
		}

		$text  = trim( sanitize_textarea_field( $body ) );
		$codes = TransitionRules::check_text( $text, true );
		if ( array() !== $codes ) {
			$invalid = new ValidationException( ActionError::errors( $codes[0] ) );
			throw $invalid;
		}

		$this->events->append(
			RequestEvent::create(
				$request->get_id(),
				$customer_visible ? RequestEvent::TYPE_MESSAGE : RequestEvent::TYPE_NOTE,
				$customer_visible ? RequestEvent::VISIBILITY_CUSTOMER : RequestEvent::VISIBILITY_PRIVATE,
				Actor::SYSTEM,
				0,
				$text
			)
		);
	}
}
