<?php
/**
 * Storage for request events.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

use DhyanSoftware\Returns\Domain\RequestEvent;

defined( 'ABSPATH' ) || exit;

/**
 * Appends to and reads `{prefix}dhyan_returns_events`. Events are never
 * updated, except that privacy anonymisation (M11) replaces the text of
 * events the customer wrote (replace_bodies()).
 */
final class EventRepository {

	/**
	 * Append an event.
	 *
	 * @param RequestEvent $event Event with ID 0.
	 * @throws \InvalidArgumentException When the event was already stored.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function append( RequestEvent $event ): RequestEvent {
		global $wpdb;

		if ( 0 !== $event->get_id() ) {
			throw new \InvalidArgumentException( 'Event is already stored.' );
		}

		$row = $event->to_row();
		unset( $row['id'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin's own table; $wpdb->insert() prepares the statement.
		$inserted = $wpdb->insert( Schema::table( Schema::EVENTS ), $row, Formats::for_row( $row ) );
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Could not append the event.' );
		}

		$event->assign_id( (int) $wpdb->insert_id );

		return $event;
	}

	/**
	 * Events of a request, oldest first.
	 *
	 * @param int $request_id Request row ID.
	 * @return RequestEvent[]
	 */
	public function find_by_request( int $request_id ): array {
		global $wpdb;

		if ( $request_id < 1 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; list reads are not cached so they never go stale.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE request_id = %d ORDER BY created_at ASC, id ASC',
				Schema::table( Schema::EVENTS ),
				$request_id
			),
			ARRAY_A
		);

		$events = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$events[] = RequestEvent::from_row( $row );
			}
		}

		return $events;
	}

	/**
	 * Events of one type of a request, oldest first (for example the refund
	 * or credit event that makes a retry idempotent).
	 *
	 * @param int    $request_id Request row ID.
	 * @param string $type       One of the RequestEvent::TYPE_* constants.
	 * @return RequestEvent[]
	 */
	public function find_by_request_and_type( int $request_id, string $type ): array {
		return $this->find_by_requests_and_types( array( $request_id ), array( $type ) )[ $request_id ] ?? array();
	}

	/**
	 * Events of some types of several requests with one query (also the CSV
	 * export's refund and credit amounts, M16), each request's oldest first.
	 *
	 * @param int[]    $request_ids Request row IDs (at most 500 are read).
	 * @param string[] $types       RequestEvent::TYPE_* values (unknown ones are ignored).
	 * @return array<int, RequestEvent[]> Request ID => events (requests without such events are left out).
	 */
	public function find_by_requests_and_types( array $request_ids, array $types ): array {
		global $wpdb;

		$ids = array();
		foreach ( $request_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		$ids   = array_slice( array_values( $ids ), 0, 500 );
		$types = array_values( array_unique( array_intersect( array_map( 'strval', $types ), RequestEvent::types() ) ) );
		if ( array() === $ids || array() === $types ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; read under the order lock, so it must never be stale.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE request_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) ORDER BY request_id ASC, created_at ASC, id ASC',
				array_merge( array( Schema::table( Schema::EVENTS ) ), $ids, $types )
			),
			ARRAY_A
		);

		$events = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$event = RequestEvent::from_row( $row );

				$events[ $event->get_request_id() ][] = $event;
			}
		}

		return $events;
	}

	/**
	 * Replace the text of some events of a request (privacy anonymisation
	 * of customer-written texts, M11). Only events of that request change;
	 * type, visibility, actor, data and date stay.
	 *
	 * @param int    $request_id Request row ID.
	 * @param int[]  $event_ids  Event row IDs (at most 1000 are used).
	 * @param string $body       New text.
	 * @return int Number of events changed.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function replace_bodies( int $request_id, array $event_ids, string $body ): int {
		global $wpdb;

		$ids = array();
		foreach ( $event_ids as $event_id ) {
			$event_id = (int) $event_id;
			if ( $event_id > 0 ) {
				$ids[ $event_id ] = $event_id;
			}
		}
		$ids = array_slice( array_values( $ids ), 0, 1000 );
		if ( $request_id < 1 || array() === $ids ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; events are not cached.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET body = %s WHERE request_id = %d AND id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				array_merge( array( Schema::table( Schema::EVENTS ), $body, $request_id ), $ids )
			)
		);
		if ( false === $updated ) {
			throw new \RuntimeException( 'Could not anonymise the request events.' );
		}

		return (int) $updated;
	}
}
