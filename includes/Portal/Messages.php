<?php
/**
 * The store's messages shown on the customer's request page.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestEvent;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the events a customer may read on their request page (M18, the
 * M5/M13-lite leftover "the portal does not show the customer-visible
 * messages"): the store's `message` events with customer visibility — the
 * approval message, the rejection reason and the exchange completion note,
 * which the emails already carry.
 *
 * Never shown: private notes, refund, credit and system events, status
 * events (the page shows the current status), and any text the customer
 * wrote. Pure: no WordPress calls.
 */
final class Messages {

	/** Most messages shown (the newest ones). */
	public const MAX = 50;

	/**
	 * The messages to show, oldest first.
	 *
	 * @param array<int, mixed> $events Events of one request, oldest first (EventRepository order).
	 * @return RequestEvent[]
	 */
	public static function for_customer( array $events ): array {
		$messages = array();
		foreach ( $events as $event ) {
			if ( $event instanceof RequestEvent && self::is_shown( $event ) ) {
				$messages[] = $event;
			}
		}

		return array_slice( $messages, -self::MAX );
	}

	/**
	 * Whether one event is a store message the customer may read.
	 *
	 * @param RequestEvent $event Event.
	 */
	public static function is_shown( RequestEvent $event ): bool {
		return RequestEvent::TYPE_MESSAGE === $event->get_type()
			&& RequestEvent::VISIBILITY_CUSTOMER === $event->get_visibility()
			&& Actor::CUSTOMER !== $event->get_actor_type()
			&& '' !== trim( $event->get_body() );
	}
}
