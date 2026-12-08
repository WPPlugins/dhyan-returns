<?php
/**
 * Stores one import plan.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\PublicId;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RequestItem;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\OrderLock;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\StatusCounts;
use DhyanSoftware\Returns\Persistence\Transaction;

defined( 'ABSPATH' ) || exit;

/**
 * Writes one plan (M17): under the order's lock (the same lock every change
 * of a request takes), looks for a request with the same import key, keeps
 * an open request within what the order's other requests left
 * (Mapper::limit_to_unclaimed()), then stores the request, its lines, a
 * status event and the private note in one transaction.
 *
 * Not the customer's request path: no time window or product rule (the
 * request is history), no email, no `dhyan_returns_request_created` (an
 * import is not a new request; extensions must not react to it as one).
 * The source's data and the order are not written. A failed write is
 * rolled back and logged (WooCommerce logs, source `dhyan-returns`) with
 * the order ID and the error type only.
 */
final class Importer {

	public const IMPORTED = 'imported';
	public const ALREADY  = 'already';
	public const BUSY     = 'busy';
	public const FAILED   = 'failed';

	/** An open request with nothing left to request on the order (Mapper::SKIP_ALREADY_REQUESTED). */
	public const CLAIMED = 'already_requested';

	/**
	 * Request repository.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Item repository.
	 *
	 * @var ItemRepository
	 */
	private ItemRepository $items;

	/**
	 * Event repository.
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Order lock.
	 *
	 * @var OrderLock
	 */
	private OrderLock $lock;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests Request repository.
	 * @param ItemRepository|null    $items    Item repository.
	 * @param EventRepository|null   $events   Event repository.
	 * @param OrderLock|null         $lock     Order lock.
	 */
	public function __construct( ?RequestRepository $requests = null, ?ItemRepository $items = null, ?EventRepository $events = null, ?OrderLock $lock = null ) {
		$this->requests = $requests ?? new RequestRepository();
		$this->items    = $items ?? new ItemRepository();
		$this->events   = $events ?? new EventRepository();
		$this->lock     = $lock ?? new OrderLock();
	}

	/**
	 * Whether a request with the plan's import key is stored already (no lock; the preview).
	 *
	 * @param ImportPlan $plan Plan.
	 */
	public function exists( ImportPlan $plan ): bool {
		foreach ( $this->requests->find_by_order_id( $plan->order_id ) as $request ) {
			if ( self::key_of( $request ) === $plan->key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What import() would do, without a lock and without writing (the preview).
	 * Reduces the plan's lines like import() does.
	 *
	 * @param ImportPlan $plan Plan that imports.
	 * @return string IMPORTED (would be), ALREADY or CLAIMED.
	 */
	public function preview( ImportPlan $plan ): string {
		if ( $this->exists( $plan ) ) {
			return self::ALREADY;
		}

		return $this->limit( $plan ) ? self::IMPORTED : self::CLAIMED;
	}

	/**
	 * Store the plan.
	 *
	 * @param ImportPlan $plan  Plan that imports.
	 * @param string     $label Name of the source plugin.
	 * @param int        $now   Unix time of the import.
	 * @return string IMPORTED, ALREADY, CLAIMED, BUSY or FAILED.
	 */
	public function import( ImportPlan $plan, string $label, int $now ): string {
		if ( ! $plan->imports() || null === $plan->created_at || null === $plan->updated_at ) {
			return self::FAILED;
		}
		if ( ! $this->lock->acquire( $plan->order_id ) ) {
			return self::BUSY;
		}

		try {
			if ( $this->exists( $plan ) ) {
				return self::ALREADY;
			}
			// Under the order lock: no request of the portal can claim the same items meanwhile.
			if ( ! $this->limit( $plan ) ) {
				return self::CLAIMED;
			}

			$request = ReturnRequest::from_row(
				array(
					'id'             => 0,
					'public_id'      => PublicId::generate(),
					'number'         => '',
					'type'           => $plan->type,
					'order_id'       => $plan->order_id,
					'customer_id'    => $plan->customer_id,
					'customer_email' => $plan->customer_email,
					'status'         => $plan->status,
					'resolution'     => $plan->resolution,
					'source'         => ReturnRequest::SOURCE_IMPORT,
					'currency'       => $plan->currency,
					'due_by'         => null,
					'created_at'     => $plan->created_at,
					'updated_at'     => $plan->updated_at,
					'closed_at'      => $plan->closed_at,
					'data'           => array(
						'import' => array(
							'source'      => $plan->source,
							'key'         => $plan->key,
							'imported_at' => gmdate( 'Y-m-d H:i:s', $now ),
						),
					),
				)
			);

			$lines = array();
			foreach ( $plan->items as $line ) {
				$lines[] = RequestItem::create( $line['order_item_id'], $line['product_id'], $line['variation_id'], $line['qty'], $line['reason_code'], $line['comment'] );
			}

			$note = ImportNote::text( $plan, $label );

			Transaction::run(
				function () use ( $request, $lines, $note, $plan ): void {
					$this->requests->insert( $request );
					$this->items->insert_many( $request->get_id(), $lines );
					$this->events->append(
						RequestEvent::create(
							$request->get_id(),
							RequestEvent::TYPE_STATUS,
							RequestEvent::VISIBILITY_PRIVATE,
							Actor::SYSTEM,
							0,
							'',
							array(
								'to'     => $plan->status,
								'import' => true,
							)
						)
					);
					$this->events->append( RequestEvent::create( $request->get_id(), RequestEvent::TYPE_NOTE, RequestEvent::VISIBILITY_PRIVATE, Actor::SYSTEM, 0, $note ) );
				}
			);
		} catch ( \Throwable $e ) {
			self::log_failure( $plan->order_id, $e );

			return self::FAILED;
		} finally {
			$this->lock->release( $plan->order_id );
		}

		StatusCounts::invalidate();

		return self::IMPORTED;
	}

	/**
	 * Reduce an open plan to what the order's stored requests left.
	 *
	 * @param ImportPlan $plan Plan (changed in place).
	 * @return bool False when nothing is left to import.
	 */
	private function limit( ImportPlan $plan ): bool {
		Mapper::limit_to_unclaimed( $plan, $this->items->quantities_requested( $plan->order_id ) );

		return $plan->imports();
	}

	/**
	 * Log a failed write: the order ID and the error type, never the message
	 * (a database error can quote the values, such as the customer's email).
	 *
	 * @param int        $order_id Order ID.
	 * @param \Throwable $error    Error.
	 */
	private static function log_failure( int $order_id, \Throwable $error ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->error(
			sprintf( 'Import: the request of order #%d could not be stored and was rolled back (%s).', $order_id, get_class( $error ) ),
			array( 'source' => 'dhyan-returns' )
		);
	}

	/**
	 * The import key stored on a request ('' for a request not imported).
	 *
	 * @param ReturnRequest $request Request.
	 */
	public static function key_of( ReturnRequest $request ): string {
		$data = $request->get_data();

		return is_array( $data['import'] ?? null ) && is_string( $data['import']['key'] ?? null ) ? $data['import']['key'] : '';
	}
}
