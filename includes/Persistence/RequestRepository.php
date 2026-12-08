<?php
/**
 * Storage for return requests.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Persistence;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\PublicId;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `{prefix}dhyan_returns_requests`.
 *
 * Single-row reads are cached in the `dhyan_returns` object-cache group and
 * invalidated on every write. Lists are not cached (the status counts of
 * the menu bubble are cached by StatusCounts).
 */
final class RequestRepository {

	public const CACHE_GROUP = 'dhyan_returns';

	public const MAX_PER_PAGE = 100;

	/** Most order IDs in one orders-list count query (WordPress list tables allow up to 999 rows). */
	public const MAX_ORDER_IDS = 1000;

	/**
	 * Insert a new request, then assign its number (R-000123) from the row ID.
	 *
	 * @param ReturnRequest $request Request with ID 0.
	 * @throws \InvalidArgumentException When the request was already stored.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function insert( ReturnRequest $request ): ReturnRequest {
		global $wpdb;

		if ( 0 !== $request->get_id() ) {
			throw new \InvalidArgumentException( 'Request is already stored.' );
		}

		$row = $request->to_row();
		unset( $row['id'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin's own table; $wpdb->insert() prepares the statement.
		$inserted = $wpdb->insert( Schema::table( Schema::REQUESTS ), $row, Formats::for_row( $row ) );
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Could not insert the request.' );
		}

		$request->assign_id( (int) $wpdb->insert_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; $wpdb->update() prepares the statement; a write, the request cache is cleared below.
		$numbered = $wpdb->update(
			Schema::table( Schema::REQUESTS ),
			array( 'number' => $request->get_number() ),
			array( 'id' => $request->get_id() ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $numbered ) {
			throw new \RuntimeException( 'Could not number the request.' );
		}

		$this->invalidate( $request );

		return $request;
	}

	/**
	 * Save the mutable columns of a stored request and set updated_at to now.
	 *
	 * @param ReturnRequest $request Stored request.
	 * @throws \InvalidArgumentException When the request was never stored.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function update( ReturnRequest $request ): bool {
		global $wpdb;

		if ( $request->get_id() < 1 ) {
			throw new \InvalidArgumentException( 'Request is not stored.' );
		}

		$request->touch( RowFormat::now() );
		$row = $request->to_row();

		// Identity, order link and creation time never change after insert.
		unset( $row['id'], $row['public_id'], $row['number'], $row['order_id'], $row['created_at'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; $wpdb->update() prepares the statement; a write, the request cache is cleared below.
		$updated = $wpdb->update(
			Schema::table( Schema::REQUESTS ),
			$row,
			array( 'id' => $request->get_id() ),
			Formats::for_row( $row ),
			array( '%d' )
		);

		$this->invalidate( $request );

		if ( false === $updated ) {
			throw new \RuntimeException( 'Could not update the request.' );
		}

		return $updated > 0;
	}

	/**
	 * Compare-and-set: change some columns of a request only if others still
	 * hold the expected values (`UPDATE … WHERE id = %d AND status = %s …`),
	 * and set updated_at to now. Used by the transitions under the order
	 * lock, so a change made in the meantime by anything else is never
	 * overwritten.
	 *
	 * @param int                   $id       Row ID.
	 * @param array<string, string> $expected Expected values (keys: status, resolution).
	 * @param array<string, string> $changes  New values (keys: status, resolution, closed_at).
	 * @return bool True when exactly the row was changed; false when the expected values no longer hold.
	 * @throws \InvalidArgumentException When a key is not allowed or a value is invalid.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function update_if( int $id, array $expected, array $changes ): bool {
		global $wpdb;

		if ( $id < 1 || array() === $expected || array() === $changes ) {
			throw new \InvalidArgumentException( 'Row ID, expected values and changes are required.' );
		}

		foreach ( array_keys( $expected ) as $column ) {
			if ( ! in_array( $column, array( 'status', 'resolution' ), true ) ) {
				throw new \InvalidArgumentException( 'Column cannot be compared.' );
			}
		}
		foreach ( array_keys( $changes ) as $column ) {
			if ( ! in_array( $column, array( 'status', 'resolution', 'closed_at' ), true ) ) {
				throw new \InvalidArgumentException( 'Column cannot be changed.' );
			}
		}
		if ( isset( $changes['status'] ) && ! Status::is_valid( $changes['status'] ) ) {
			throw new \InvalidArgumentException( 'Invalid request status.' );
		}
		if ( isset( $changes['resolution'] ) && ! Resolution::is_valid( $changes['resolution'] ) ) {
			throw new \InvalidArgumentException( 'Invalid resolution.' );
		}

		$data               = $changes;
		$data['updated_at'] = (string) RowFormat::format_datetime( RowFormat::now() );
		$where              = array_merge( array( 'id' => $id ), $expected );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin's own table; $wpdb->update() prepares the statement; the cached row is deleted below.
		$updated = $wpdb->update(
			Schema::table( Schema::REQUESTS ),
			$data,
			$where,
			Formats::for_row( $data ),
			Formats::for_row( $where )
		);

		wp_cache_delete( self::id_cache_key( $id ), self::CACHE_GROUP );

		if ( false === $updated ) {
			throw new \RuntimeException( 'Could not update the request.' );
		}

		return 1 === (int) $updated;
	}

	/**
	 * Find a request by row ID, reading the database (never the object cache).
	 *
	 * @param int $id Row ID.
	 */
	public function find_by_id_fresh( int $id ): ?ReturnRequest {
		if ( $id < 1 ) {
			return null;
		}

		wp_cache_delete( self::id_cache_key( $id ), self::CACHE_GROUP );

		return $this->find_by_id( $id );
	}

	/**
	 * Find a request by row ID.
	 *
	 * @param int $id Row ID.
	 */
	public function find_by_id( int $id ): ?ReturnRequest {
		global $wpdb;

		if ( $id < 1 ) {
			return null;
		}

		$key = self::id_cache_key( $id );
		$row = wp_cache_get( $key, self::CACHE_GROUP );

		if ( ! is_array( $row ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin's own table; result is cached in the dhyan_returns group.
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( Schema::REQUESTS ), $id ),
				ARRAY_A
			);
			if ( ! is_array( $row ) ) {
				return null;
			}
			wp_cache_set( $key, $row, self::CACHE_GROUP );
		}

		return ReturnRequest::from_row( $row );
	}

	/**
	 * Find a request by its public identifier.
	 *
	 * @param string $public_id 26-character public ID.
	 */
	public function find_by_public_id( string $public_id ): ?ReturnRequest {
		global $wpdb;

		if ( ! PublicId::is_valid( $public_id ) ) {
			return null;
		}

		$key = self::public_id_cache_key( $public_id );
		$id  = wp_cache_get( $key, self::CACHE_GROUP );

		if ( ! is_int( $id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin's own table; the ID is cached in the dhyan_returns group.
			$found = $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE public_id = %s', Schema::table( Schema::REQUESTS ), $public_id )
			);
			if ( null === $found ) {
				return null;
			}
			$id = (int) $found;
			wp_cache_set( $key, $id, self::CACHE_GROUP );
		}

		return $this->find_by_id( $id );
	}

	/**
	 * All requests for an order, oldest first.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return ReturnRequest[]
	 */
	public function find_by_order_id( int $order_id ): array {
		global $wpdb;

		if ( $order_id < 1 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; list reads are not cached so they never go stale.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE order_id = %d ORDER BY created_at ASC, id ASC',
				Schema::table( Schema::REQUESTS ),
				$order_id
			),
			ARRAY_A
		);

		return self::hydrate( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Requests of several orders, newest first (the customer's list in My Account).
	 *
	 * @param int[]  $order_ids WooCommerce order IDs (at most 100 are used).
	 * @param int    $limit     Most rows (1 to 100).
	 * @param string $source    Only this source (a ReturnRequest::SOURCE_* value; '' = any).
	 * @return ReturnRequest[]
	 */
	public function find_by_order_ids( array $order_ids, int $limit = 50, string $source = '' ): array {
		global $wpdb;

		$ids = array();
		foreach ( $order_ids as $order_id ) {
			$order_id = (int) $order_id;
			if ( $order_id > 0 ) {
				$ids[ $order_id ] = $order_id;
			}
		}
		$ids = array_slice( array_values( $ids ), 0, 100 );
		if ( array() === $ids ) {
			return array();
		}
		$sources = '' === $source ? ReturnRequest::sources() : array( $source );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; list reads are not cached so they never go stale.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE order_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND source IN ( ' . implode( ', ', array_fill( 0, count( $sources ), '%s' ) ) . ' ) ORDER BY created_at DESC, id DESC LIMIT %d',
				array_merge(
					array( Schema::table( Schema::REQUESTS ) ),
					$ids,
					$sources,
					array( min( self::MAX_PER_PAGE, max( 1, $limit ) ) )
				)
			),
			ARRAY_A
		);

		return self::hydrate( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The request each order's WooCommerce withdrawal request was recorded as
	 * (source `withdrawal`; the oldest when there are several), keyed by
	 * order ID. One query; orders without one are left out.
	 *
	 * @param int[] $order_ids WooCommerce order IDs (at most 100 are used).
	 * @return array<int, ReturnRequest>
	 */
	public function find_withdrawals_by_order_ids( array $order_ids ): array {
		$found = array();
		foreach ( array_reverse( $this->find_by_order_ids( $order_ids, self::MAX_PER_PAGE, ReturnRequest::SOURCE_WITHDRAWAL ) ) as $request ) {
			if ( ! isset( $found[ $request->get_order_id() ] ) ) {
				$found[ $request->get_order_id() ] = $request;
			}
		}

		return $found;
	}

	/**
	 * A page of requests with the total matching the filters.
	 *
	 * Filters (all optional): `status` (a Status value), `type` (a RequestType
	 * value), `resolution` (a Resolution value), `number` (exact request
	 * number, for example R-000123), `order_id` (exact WooCommerce order ID),
	 * `search` (an order ID, or the start of a customer email — kept for the
	 * M2 callers; the admin screen does not use it), `order` (`desc`, the
	 * default, or `asc`: by creation date), `page` (1-based) and `per_page`
	 * (1 to 100, default 20). Unknown status, type or resolution values match
	 * nothing.
	 *
	 * For the CSV export (M16): `created_from` / `created_to` (UTC
	 * `Y-m-d H:i:s`, from inclusive, to exclusive; '' = open), and with the
	 * default descending order a keyset cursor `before_created` + `before_id`
	 * (rows strictly before that row, so batches never repeat or skip a row
	 * while new requests arrive), and `with_total` false to skip the count.
	 * Any other value of the date or cursor filters matches nothing.
	 *
	 * Two queries: the rows (each with the sum of its item quantities from a
	 * correlated subquery on the items' request_id index) and the count.
	 *
	 * @param array{status?: string, type?: string, resolution?: string, number?: string, order_id?: int, search?: string, order?: string, page?: int, per_page?: int, created_from?: string, created_to?: string, before_created?: string, before_id?: int, with_total?: bool} $filters Filters.
	 * @return array{items: ReturnRequest[], total: int, quantities: array<int, int>}
	 */
	public function list( array $filters = array() ): array {
		global $wpdb;

		$status     = (string) ( $filters['status'] ?? '' );
		$type       = (string) ( $filters['type'] ?? '' );
		$resolution = (string) ( $filters['resolution'] ?? '' );
		$number     = trim( (string) ( $filters['number'] ?? '' ) );
		$order_id   = max( 0, (int) ( $filters['order_id'] ?? 0 ) );
		$search     = trim( (string) ( $filters['search'] ?? '' ) );
		$ascending  = 'asc' === ( $filters['order'] ?? 'desc' );
		$page       = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$per_page   = min( self::MAX_PER_PAGE, max( 1, (int) ( $filters['per_page'] ?? 20 ) ) );
		$from       = (string) ( $filters['created_from'] ?? '' );
		$to         = (string) ( $filters['created_to'] ?? '' );
		$before     = (string) ( $filters['before_created'] ?? '' );
		$before_id  = max( 0, (int) ( $filters['before_id'] ?? 0 ) );
		$with_total = false !== ( $filters['with_total'] ?? true );

		if ( ( '' !== $status && ! Status::is_valid( $status ) )
			|| ( '' !== $type && ! RequestType::is_valid( $type ) )
			|| ( '' !== $resolution && ! Resolution::is_valid( $resolution ) )
			|| strlen( $number ) > 32
			|| ! self::is_datetime_or_empty( $from )
			|| ! self::is_datetime_or_empty( $to )
			|| ! self::is_datetime_or_empty( $before )
			|| ( '' !== $before && ( $ascending || $before_id < 1 ) ) ) {
			return array(
				'items'      => array(),
				'total'      => 0,
				'quantities' => array(),
			);
		}

		$search_order_id = 1 === preg_match( '/^\d{1,19}\z/', $search ) ? (int) $search : 0;
		$search_email    = '' === $search ? '' : $wpdb->esc_like( $search ) . '%';

		$table = Schema::table( Schema::REQUESTS );
		$items = Schema::table( Schema::REQUEST_ITEMS );

		/*
		 * The SQL is fixed (one literal per sort direction); an empty filter
		 * compares a constant with itself, which MySQL folds away before
		 * choosing an index.
		 */
		if ( $ascending ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own tables; admin list reads are not cached so they never go stale.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.*, ( SELECT COALESCE( SUM( i.qty ), 0 ) FROM %i AS i WHERE i.request_id = r.id ) AS dhyan_returns_qty FROM %i AS r WHERE ( %s = '' OR r.status = %s ) AND ( %s = '' OR r.type = %s ) AND ( %s = '' OR r.resolution = %s ) AND ( %s = '' OR r.number = %s ) AND ( %d = 0 OR r.order_id = %d ) AND ( %s = '' OR r.order_id = %d OR r.customer_email LIKE %s ) AND ( %s = '' OR r.created_at >= %s ) AND ( %s = '' OR r.created_at < %s ) ORDER BY r.created_at ASC, r.id ASC LIMIT %d OFFSET %d",
					$items,
					$table,
					$status,
					$status,
					$type,
					$type,
					$resolution,
					$resolution,
					$number,
					$number,
					$order_id,
					$order_id,
					$search,
					$search_order_id,
					$search_email,
					$from,
					$from,
					$to,
					$to,
					$per_page,
					( $page - 1 ) * $per_page
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own tables; admin list reads are not cached so they never go stale.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.*, ( SELECT COALESCE( SUM( i.qty ), 0 ) FROM %i AS i WHERE i.request_id = r.id ) AS dhyan_returns_qty FROM %i AS r WHERE ( %s = '' OR r.status = %s ) AND ( %s = '' OR r.type = %s ) AND ( %s = '' OR r.resolution = %s ) AND ( %s = '' OR r.number = %s ) AND ( %d = 0 OR r.order_id = %d ) AND ( %s = '' OR r.order_id = %d OR r.customer_email LIKE %s ) AND ( %s = '' OR r.created_at >= %s ) AND ( %s = '' OR r.created_at < %s ) AND ( %s = '' OR r.created_at < %s OR ( r.created_at = %s AND r.id < %d ) ) ORDER BY r.created_at DESC, r.id DESC LIMIT %d OFFSET %d",
					$items,
					$table,
					$status,
					$status,
					$type,
					$type,
					$resolution,
					$resolution,
					$number,
					$number,
					$order_id,
					$order_id,
					$search,
					$search_order_id,
					$search_email,
					$from,
					$from,
					$to,
					$to,
					$before,
					$before,
					$before,
					$before_id,
					$per_page,
					( $page - 1 ) * $per_page
				),
				ARRAY_A
			);
		}

		$total = 0;
		if ( $with_total ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; the count belongs to the uncached list above.
			$total = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i AS r WHERE ( %s = '' OR r.status = %s ) AND ( %s = '' OR r.type = %s ) AND ( %s = '' OR r.resolution = %s ) AND ( %s = '' OR r.number = %s ) AND ( %d = 0 OR r.order_id = %d ) AND ( %s = '' OR r.order_id = %d OR r.customer_email LIKE %s ) AND ( %s = '' OR r.created_at >= %s ) AND ( %s = '' OR r.created_at < %s )",
					$table,
					$status,
					$status,
					$type,
					$type,
					$resolution,
					$resolution,
					$number,
					$number,
					$order_id,
					$order_id,
					$search,
					$search_order_id,
					$search_email,
					$from,
					$from,
					$to,
					$to
				)
			);
		}

		$quantities = array();
		$clean      = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$quantities[ (int) ( $row['id'] ?? 0 ) ] = max( 0, (int) ( $row['dhyan_returns_qty'] ?? 0 ) );
			unset( $row['dhyan_returns_qty'] );
			$clean[] = $row;
		}

		return array(
			'items'      => self::hydrate( $clean ),
			'total'      => (int) $total,
			'quantities' => $quantities,
		);
	}

	/**
	 * Number of requests per status over all requests (one GROUP BY query
	 * on the status index): the admin list's status views.
	 *
	 * @return array<string, int> Every Status value => count (0 when none).
	 */
	public function count_by_status(): array {
		global $wpdb;

		$counts = array_fill_keys( Status::all(), 0 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; counts must be current on the admin screen.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', Schema::table( Schema::REQUESTS ) ),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$status = is_array( $row ) ? (string) ( $row['status'] ?? '' ) : '';
			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ] = (int) $row['total'];
			}
		}

		return $counts;
	}

	/**
	 * Request counts per order and status for the orders of one list page,
	 * in one grouped query on the order_id index (the orders-list column).
	 *
	 * @param int[] $order_ids WooCommerce order IDs (at most MAX_ORDER_IDS are used).
	 * @return array<int, array{order_id: int, status: string, total: int}>
	 */
	public function count_by_order_and_status( array $order_ids ): array {
		global $wpdb;

		$ids = array();
		foreach ( $order_ids as $order_id ) {
			$order_id = (int) $order_id;
			if ( $order_id > 0 ) {
				$ids[ $order_id ] = $order_id;
			}
		}
		$ids = array_slice( array_values( $ids ), 0, self::MAX_ORDER_IDS );
		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; read once per orders-list page and kept for that request by the caller.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT order_id, status, COUNT(*) AS total FROM %i WHERE order_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) GROUP BY order_id, status',
				array_merge( array( Schema::table( Schema::REQUESTS ) ), $ids )
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$counts[] = array(
				'order_id' => (int) ( $row['order_id'] ?? 0 ),
				'status'   => (string) ( $row['status'] ?? '' ),
				'total'    => (int) ( $row['total'] ?? 0 ),
			);
		}

		return $counts;
	}

	/**
	 * Requests created at or after a time (UTC). The status list lets MySQL
	 * use the (status, created_at) index as one range per status.
	 *
	 * @param DateTimeImmutable $since Earliest creation time.
	 */
	public function count_created_since( DateTimeImmutable $since ): int {
		global $wpdb;

		$statuses = Status::all();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; the summary on the Returns list must be current.
		$total = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' ) AND created_at >= %s',
				array_merge( array( Schema::table( Schema::REQUESTS ) ), $statuses, array( (string) RowFormat::format_datetime( $since ) ) )
			)
		);

		return max( 0, (int) $total );
	}

	/**
	 * The item reasons of requests created at or after a time (UTC): one row
	 * per reason code with the number of request lines, most frequent first
	 * (ties by code). Every reason code is returned; there is one row per
	 * distinct code, so the result is as long as the store's reason list
	 * (plus codes of reasons removed since).
	 *
	 * @param DateTimeImmutable $since Earliest creation time of the request.
	 * @return array<int, array{code: string, total: int}>
	 */
	public function top_reasons_since( DateTimeImmutable $since ): array {
		global $wpdb;

		$statuses = Status::all();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own tables; the summary on the Returns list must be current.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT i.reason_code AS code, COUNT(*) AS total FROM %i AS i INNER JOIN %i AS r ON r.id = i.request_id WHERE r.status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' ) AND r.created_at >= %s GROUP BY i.reason_code ORDER BY total DESC, code ASC',
				array_merge(
					array( Schema::table( Schema::REQUEST_ITEMS ), Schema::table( Schema::REQUESTS ) ),
					$statuses,
					array( (string) RowFormat::format_datetime( $since ) )
				)
			),
			ARRAY_A
		);

		$reasons = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$reasons[] = array(
				'code'  => (string) ( $row['code'] ?? '' ),
				'total' => (int) ( $row['total'] ?? 0 ),
			);
		}

		return $reasons;
	}

	/**
	 * Requests of one person for the privacy tools (M11), ordered by ID:
	 * those whose stored email equals `$email` (the column's collation
	 * decides case; callers re-check strictly) or, when `$customer_id` is
	 * positive, whose customer ID is that user. Requests that carry the
	 * anonymised marker are never returned. One query on the customer_email
	 * and customer_id indexes.
	 *
	 * @param string   $email       Email address (empty: matched by customer ID only).
	 * @param int      $customer_id WordPress user ID with that email, 0 if none.
	 * @param int      $limit       Most rows (1 to 100).
	 * @param int      $offset      Rows to skip.
	 * @param string[] $statuses    Only these statuses (Status values); empty = all.
	 * @return ReturnRequest[]
	 */
	public function find_for_subject( string $email, int $customer_id, int $limit, int $offset = 0, array $statuses = array() ): array {
		global $wpdb;

		$email       = trim( $email );
		$customer_id = max( 0, $customer_id );
		if ( ( '' === $email && 0 === $customer_id ) || strlen( $email ) > 190 ) {
			return array();
		}

		$statuses = array_values( array_intersect( Status::all(), $statuses ) );
		if ( array() === $statuses ) {
			$statuses = Status::all();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; privacy exports and erasures must read current rows.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( ( %s <> '' AND customer_email = %s ) OR ( %d > 0 AND customer_id = %d ) ) AND status IN ( " . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' ) AND ( data IS NULL OR data NOT LIKE %s ) ORDER BY id ASC LIMIT %d OFFSET %d',
				array_merge(
					array( Schema::table( Schema::REQUESTS ), $email, $email, $customer_id, $customer_id ),
					$statuses,
					array( self::marker_like(), min( self::MAX_PER_PAGE, max( 1, $limit ) ), max( 0, $offset ) )
				)
			),
			ARRAY_A
		);

		return self::hydrate( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * IDs of closed requests (rejected, cancelled, completed) whose closed_at
	 * is before a time (UTC) and that carry no anonymised marker, ordered by
	 * ID, after a given ID (the opt-in retention job, M11).
	 *
	 * @param DateTimeImmutable $before   closed_at must be earlier than this.
	 * @param int               $after_id Only IDs above this one.
	 * @param int               $limit    Most rows (1 to 100).
	 * @return int[]
	 */
	public function find_ids_closed_before( DateTimeImmutable $before, int $after_id, int $limit ): array {
		global $wpdb;

		$closed = self::closed_statuses();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; a daily background job.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id > %d AND status IN ( ' . implode( ', ', array_fill( 0, count( $closed ), '%s' ) ) . ' ) AND closed_at IS NOT NULL AND closed_at < %s AND ( data IS NULL OR data NOT LIKE %s ) ORDER BY id ASC LIMIT %d',
				array_merge(
					array( Schema::table( Schema::REQUESTS ), max( 0, $after_id ) ),
					$closed,
					array( (string) RowFormat::format_datetime( $before ), self::marker_like(), min( self::MAX_PER_PAGE, max( 1, $limit ) ) )
				)
			)
		);

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Anonymise a closed request row (M11): the email, the customer ID and
	 * the data JSON (which carries the marker) change; everything else,
	 * updated_at included, stays. Only a closed request without the marker
	 * is changed (compare-and-set), so a request reopened or anonymised in
	 * the meantime is left alone.
	 *
	 * @param int                  $id    Row ID.
	 * @param string               $email Placeholder email.
	 * @param array<string, mixed> $data  New data (with the marker).
	 * @return bool True when the row was changed.
	 * @throws \RuntimeException When the database write fails.
	 */
	public function anonymise( int $id, string $email, array $data ): bool {
		global $wpdb;

		if ( $id < 1 ) {
			return false;
		}

		$closed = self::closed_statuses();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin's own table; the cached row is deleted below.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET customer_email = %s, customer_id = 0, data = %s WHERE id = %d AND status IN ( ' . implode( ', ', array_fill( 0, count( $closed ), '%s' ) ) . ' ) AND ( data IS NULL OR data NOT LIKE %s )',
				array_merge(
					array( Schema::table( Schema::REQUESTS ), $email, (string) RowFormat::encode_data( $data ), $id ),
					$closed,
					array( self::marker_like() )
				)
			)
		);

		wp_cache_delete( self::id_cache_key( $id ), self::CACHE_GROUP );

		if ( false === $updated ) {
			throw new \RuntimeException( 'Could not anonymise the request.' );
		}

		return 1 === (int) $updated;
	}

	/**
	 * The final statuses (rejected, cancelled, completed).
	 *
	 * @return string[]
	 */
	private static function closed_statuses(): array {
		return array_values( array_filter( Status::all(), array( Status::class, 'is_final' ) ) );
	}

	/**
	 * LIKE pattern of the anonymised marker (`"anonymised_at":`) in the data JSON.
	 */
	private static function marker_like(): string {
		global $wpdb;

		return '%' . $wpdb->esc_like( '"anonymised_at":' ) . '%';
	}

	/**
	 * Remove cached copies of a request.
	 *
	 * @param ReturnRequest $request Request.
	 */
	private function invalidate( ReturnRequest $request ): void {
		wp_cache_delete( self::id_cache_key( $request->get_id() ), self::CACHE_GROUP );
		wp_cache_delete( self::public_id_cache_key( $request->get_public_id() ), self::CACHE_GROUP );
	}

	/**
	 * Cache key for a row by ID.
	 *
	 * @param int $id Row ID.
	 */
	private static function id_cache_key( int $id ): string {
		return 'request_' . $id;
	}

	/**
	 * Cache key mapping a public ID to a row ID.
	 *
	 * @param string $public_id Public ID.
	 */
	private static function public_id_cache_key( string $public_id ): string {
		return 'request_public_' . $public_id;
	}

	/**
	 * Whether a value is '' or a `Y-m-d H:i:s` date and time (filters of list()).
	 *
	 * @param string $value Value.
	 */
	private static function is_datetime_or_empty( string $value ): bool {
		return '' === $value || 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $value );
	}

	/**
	 * Build entities from rows.
	 *
	 * @param array<int, mixed> $rows Rows (ARRAY_A).
	 * @return ReturnRequest[]
	 */
	private static function hydrate( array $rows ): array {
		$requests = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$requests[] = ReturnRequest::from_row( $row );
			}
		}

		return $requests;
	}
}
