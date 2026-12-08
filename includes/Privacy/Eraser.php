<?php
/**
 * Personal data eraser for WordPress's privacy tools.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Access\EmailHasher;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\StatusCounts;
use DhyanSoftware\Returns\Persistence\TokenRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "Dhyan Returns — return requests" in Tools → Erase Personal Data.
 *
 * Anonymises, never deletes, the subject's closed requests (Anonymiser):
 * the rows stay because they belong to the store's order history, refunds
 * and store credit. Open requests are kept and reported. Deletes the
 * subject's tokens (by the HMAC of the email, any purpose) and revokes the
 * remaining tokens of the orders it found (start links of an order whose
 * billing email changed since). WooCommerce orders, refunds, order notes,
 * customers and coupons are not changed: WooCommerce's own eraser and the
 * merchant decide about them.
 *
 * Paging: an anonymised request no longer matches the subject, so every
 * page reads the first 50 closed requests still matching; `done` comes when
 * a page reads fewer than 50, or when a page could not anonymise any of
 * them (lock busy, write failed — reported as "run the erasure again"), so
 * WordPress never loops. Open requests are reported on the last page.
 * Messages carry request numbers only.
 */
final class Eraser {

	/** Requests per page. */
	public const PER_PAGE = 50;

	/** Key in WordPress's list of erasers. */
	public const KEY = 'dhyan-returns';

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Token storage.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Anonymiser.
	 *
	 * @var Anonymiser
	 */
	private Anonymiser $anonymiser;

	/**
	 * Email hasher.
	 *
	 * @var EmailHasher
	 */
	private EmailHasher $hasher;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests   Request storage.
	 * @param TokenRepository|null   $tokens     Token storage.
	 * @param Anonymiser|null        $anonymiser Anonymiser.
	 * @param EmailHasher|null       $hasher     Email hasher.
	 */
	public function __construct( ?RequestRepository $requests = null, ?TokenRepository $tokens = null, ?Anonymiser $anonymiser = null, ?EmailHasher $hasher = null ) {
		$this->requests   = $requests ?? new RequestRepository();
		$this->tokens     = $tokens ?? new TokenRepository();
		$this->anonymiser = $anonymiser ?? new Anonymiser( $this->requests );
		$this->hasher     = $hasher ?? new EmailHasher();
	}

	/**
	 * Hooked to `wp_privacy_personal_data_erasers`.
	 *
	 * @param mixed $erasers Erasers registered so far.
	 * @return array<int|string, mixed>
	 */
	public static function register( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Dhyan Returns — return requests', 'dhyan-returns' ),
			'callback'             => array( self::class, 'callback' ),
		);

		return $erasers;
	}

	/**
	 * The eraser callback WordPress calls.
	 *
	 * @param mixed $email_address Email address of the request.
	 * @param mixed $page          Page, 1-based.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function callback( $email_address, $page = 1 ): array {
		return ( new self() )->erase( $email_address, $page );
	}

	/**
	 * One page of the erasure.
	 *
	 * @param mixed $email_address Email address of the request.
	 * @param mixed $page          Page, 1-based.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( $email_address, $page = 1 ): array {
		$response = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);

		$subject = Subject::from_email( $email_address );
		if ( null === $subject ) {
			return $response;
		}

		$page   = is_numeric( $page ) ? max( 1, (int) $page ) : 1;
		$orders = array();

		if ( 1 === $page && $this->tokens->delete_by_email_hash( $this->hasher->hash( $subject->get_email() ) ) > 0 ) {
			$response['items_removed'] = true;
		}

		$closed   = $this->requests->find_for_subject( $subject->get_email(), $subject->get_user_id(), self::PER_PAGE, 0, self::closed_statuses() );
		$progress = false;
		$retry    = false;

		foreach ( $closed as $request ) {
			if ( ! $subject->matches( $request ) ) {
				continue;
			}

			$result                             = $this->anonymiser->anonymise( $request->get_id() );
			$number                             = $request->get_number();
			$orders[ $request->get_order_id() ] = $request->get_order_id();

			switch ( $result->get_outcome() ) {
				case AnonymiseResult::ANONYMISED:
					$progress                  = true;
					$response['items_removed'] = true;
					$reason                    = Anonymisation::retention_reason( $result->has_refund(), $result->has_credit() );
					if ( '' !== $reason ) {
						$response['items_retained'] = true;
						$response['messages'][]     = self::linked_message( $number, $reason );
					}
					break;
				case AnonymiseResult::BUSY:
				case AnonymiseResult::FAILED:
					$retry                      = true;
					$response['items_retained'] = true;
					$response['messages'][]     = sprintf(
						/* translators: %s: return request number, for example R-000123. */
						__( 'Return request %s could not be anonymised right now; run the erasure again.', 'dhyan-returns' ),
						$number
					);
					break;
				default:
					// Already anonymised, reopened or deleted in the meantime: nothing to do.
					break;
			}
		}

		$last = count( $closed ) < self::PER_PAGE || ! $progress || $retry;

		if ( $last ) {
			foreach ( $this->requests->find_for_subject( $subject->get_email(), $subject->get_user_id(), self::PER_PAGE, 0, self::open_statuses() ) as $request ) {
				if ( ! $subject->matches( $request ) ) {
					continue;
				}
				$orders[ $request->get_order_id() ] = $request->get_order_id();
				$response['items_retained']         = true;
				$response['messages'][]             = sprintf(
					/* translators: %s: return request number, for example R-000123. */
					__( 'Return request %s is still open; complete, reject or cancel it, then run the erasure again.', 'dhyan-returns' ),
					$request->get_number()
				);
			}
		}

		foreach ( $orders as $order_id ) {
			if ( $this->tokens->revoke_for_order( $order_id ) > 0 ) {
				$response['items_removed'] = true;
			}
		}

		if ( $progress ) {
			// Statuses are kept, so the counts do not move; this keeps the single invalidation point (M9).
			StatusCounts::invalidate();
		}

		$response['done'] = $last;

		return $response;
	}

	/**
	 * The message of an anonymised request kept for the store's records.
	 *
	 * @param string $number Request number.
	 * @param string $reason Anonymisation::retention_reason() value.
	 */
	private static function linked_message( string $number, string $reason ): string {
		switch ( $reason ) {
			case 'refund_and_credit':
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s was kept, anonymised, because it is linked to a WooCommerce refund and store credit.', 'dhyan-returns' ), $number );
			case 'credit':
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s was kept, anonymised, because it is linked to store credit.', 'dhyan-returns' ), $number );
			default:
				/* translators: %s: return request number, for example R-000123. */
				return sprintf( __( 'Return request %s was kept, anonymised, because it is linked to a WooCommerce refund.', 'dhyan-returns' ), $number );
		}
	}

	/**
	 * Closed statuses (anonymised by the eraser).
	 *
	 * @return string[]
	 */
	private static function closed_statuses(): array {
		return array_values( array_filter( Status::all(), array( Status::class, 'is_final' ) ) );
	}

	/**
	 * Open statuses (kept and reported).
	 *
	 * @return string[]
	 */
	private static function open_statuses(): array {
		return array_values(
			array_filter(
				Status::all(),
				static function ( string $status ): bool {
					return ! Status::is_final( $status );
				}
			)
		);
	}
}
