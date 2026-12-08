<?php
/**
 * Anonymises one closed return request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Files\LabelRules;
use DhyanSoftware\Returns\Files\LabelStorage;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\OrderLock;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * The one code path of the eraser and the retention job.
 *
 * Under the per-order lock (the same one the request workflow takes, so a
 * merchant action and an anonymisation never interleave), the request is
 * read fresh; an open or already anonymised request is left alone; otherwise
 * the request row, its lines' comments and the customer-written event texts
 * are changed in ONE transaction (Anonymisation decides what changes).
 * Idempotent: the `anonymised_at` marker makes a second call a no-op.
 *
 * Nothing here changes WooCommerce orders, refunds, order notes, customers
 * or coupons. Nothing is logged: the caller reports request numbers only.
 */
final class Anonymiser {

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Item storage.
	 *
	 * @var ItemRepository
	 */
	private ItemRepository $items;

	/**
	 * Event storage.
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Per-order lock.
	 *
	 * @var OrderLock
	 */
	private OrderLock $lock;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests Request storage.
	 * @param ItemRepository|null    $items    Item storage.
	 * @param EventRepository|null   $events   Event storage.
	 * @param OrderLock|null         $lock     Per-order lock.
	 */
	public function __construct( ?RequestRepository $requests = null, ?ItemRepository $items = null, ?EventRepository $events = null, ?OrderLock $lock = null ) {
		$this->requests = $requests ?? new RequestRepository();
		$this->items    = $items ?? new ItemRepository();
		$this->events   = $events ?? new EventRepository();
		$this->lock     = $lock ?? new OrderLock();
	}

	/**
	 * Anonymise a closed request.
	 *
	 * @param int $request_id Request row ID.
	 */
	public function anonymise( int $request_id ): AnonymiseResult {
		$request = $this->requests->find_by_id_fresh( $request_id );
		if ( null === $request ) {
			return new AnonymiseResult( AnonymiseResult::MISSING );
		}

		$order_id = $request->get_order_id();
		if ( ! $this->lock->acquire( $order_id ) ) {
			return new AnonymiseResult( AnonymiseResult::BUSY, $request->get_number(), $order_id );
		}

		$label = null;
		try {
			$fresh = $this->requests->find_by_id_fresh( $request_id );
			if ( null === $fresh ) {
				return new AnonymiseResult( AnonymiseResult::MISSING );
			}

			$number = $fresh->get_number();
			if ( Anonymisation::is_anonymised( $fresh->get_data() ) ) {
				return new AnonymiseResult( AnonymiseResult::ALREADY, $number, $order_id );
			}
			if ( ! Anonymisation::can_anonymise( $fresh->get_status() ) ) {
				return new AnonymiseResult( AnonymiseResult::OPEN, $number, $order_id );
			}

			$refund = array() !== $this->events->find_by_request_and_type( $request_id, RequestEvent::TYPE_REFUND );
			$credit = array() !== $this->events->find_by_request_and_type( $request_id, RequestEvent::TYPE_CREDIT );

			// Placeholders from WordPress (filterable): no personal data is passed to the filter.
			$email   = Anonymisation::placeholder_email( wp_privacy_anonymize_data( 'email' ) );
			$text    = (string) wp_privacy_anonymize_data( 'longtext' );
			$changes = Anonymisation::request_changes( $fresh->get_data(), $email, RowFormat::now() );

			$comment_ids = array();
			foreach ( $this->items->find_by_request( $request_id ) as $item ) {
				if ( Anonymisation::comment( $item->get_comment(), $text ) !== $item->get_comment() ) {
					$comment_ids[] = $item->get_id();
				}
			}

			$event_ids = array();
			foreach ( $this->events->find_by_request( $request_id ) as $event ) {
				if ( Anonymisation::changes_event( $event ) ) {
					$event_ids[] = $event->get_id();
				}
			}

			try {
				Transaction::run(
					function () use ( $request_id, $changes, $comment_ids, $event_ids, $text ): void {
						if ( ! $this->requests->anonymise( $request_id, $changes['customer_email'], $changes['data'] ) ) {
							throw new \RuntimeException( 'The request changed during anonymisation.' );
						}
						$this->items->replace_comments( $request_id, $comment_ids, $text );
						$this->events->replace_bodies( $request_id, $event_ids, $text );
					}
				);
			} catch ( \RuntimeException $e ) {
				// The request row's cache may hold the rolled-back values.
				$this->requests->find_by_id_fresh( $request_id );
				return new AnonymiseResult( AnonymiseResult::FAILED, $number, $order_id );
			}

			$done  = new AnonymiseResult( AnonymiseResult::ANONYMISED, $number, $order_id, $refund, $credit );
			$label = LabelRules::from_data( $fresh->get_data() );
		} finally {
			$this->lock->release( $order_id );
		}

		// The return label / instructions file (M15), after the commit: its record is already gone from the request.
		if ( null !== $label ) {
			LabelStorage::delete( $label['file'] );
		}

		/**
		 * Fires after a closed return request was anonymised (after the
		 * commit and the release of the order lock), by the privacy eraser or
		 * the retention job. Remove or anonymise any personal data an
		 * extension keeps for this request.
		 *
		 * @since 1.1.0
		 *
		 * @param int $request_id Request ID.
		 */
		do_action( 'dhyan_returns_request_anonymised', $request_id );

		return $done;
	}
}
