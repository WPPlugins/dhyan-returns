<?php
/**
 * Arguments of the admin list (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the query string of WooCommerce → Returns into allow-listed list
 * filters. The caller unslashes and sanitizes (`sanitize_key()`, `absint()`)
 * first; this class keeps only known values and drops everything else, so
 * nothing unknown reaches the SQL or the page.
 *
 * Search: `R-000123` (or `r-123`) is an exact request number; digits (with
 * an optional leading `#`) are a WooCommerce order ID. WooCommerce core's
 * order number is the order ID; with a sequential order number plugin the
 * number shown to customers differs and is not searched (no meta query).
 * Anything else is no search at all and is reported as `search_invalid`,
 * never echoed.
 *
 * Plain PHP (no WordPress calls), so it is unit-tested without WordPress.
 */
final class ListQuery {

	public const DEFAULT_PER_PAGE = 20;

	public const MAX_PER_PAGE = 100;

	/** Query keys the list understands (everything else is dropped). */
	public const KEYS = array( 'status', 'type', 'resolution', 's', 'orderby', 'order', 'paged', 'search_invalid', 'period' );

	/** Periods of the "At a glance" summary: days, or `all` for every request (Summary). */
	public const PERIODS = array( '7', '30', '90', '365', 'all' );

	/** Summary period when none is chosen. */
	public const DEFAULT_PERIOD = '30';

	/**
	 * Status filter ('' = all).
	 *
	 * @var string
	 */
	private string $status = '';

	/**
	 * Type filter ('' = all).
	 *
	 * @var string
	 */
	private string $type = '';

	/**
	 * Resolution filter ('' = all).
	 *
	 * @var string
	 */
	private string $resolution = '';

	/**
	 * Exact request number ('' = none).
	 *
	 * @var string
	 */
	private string $number = '';

	/**
	 * Exact order ID (0 = none).
	 *
	 * @var int
	 */
	private int $order_id = 0;

	/**
	 * Whether a search term was given that is neither a request number nor an order ID.
	 *
	 * @var bool
	 */
	private bool $search_invalid = false;

	/**
	 * `asc` or `desc` (by date).
	 *
	 * @var string
	 */
	private string $order = 'desc';

	/**
	 * Whether `orderby=date` was asked for explicitly.
	 *
	 * @var bool
	 */
	private bool $orderby_date = false;

	/**
	 * Chosen summary period (one of PERIODS, '' = not chosen: DEFAULT_PERIOD).
	 *
	 * @var string
	 */
	private string $period = '';

	/**
	 * Page (1-based).
	 *
	 * @var int
	 */
	private int $page = 1;

	/**
	 * Rows per page (1 to 100).
	 *
	 * @var int
	 */
	private int $per_page = self::DEFAULT_PER_PAGE;

	/**
	 * Parse query values.
	 *
	 * @param array<string, mixed> $query    Query values (unslashed, sanitized by type).
	 * @param int                  $per_page Rows per page from the screen option.
	 */
	public static function from_query( array $query, int $per_page = self::DEFAULT_PER_PAGE ): self {
		$list = new self();

		$list->status     = self::allowed( $query['status'] ?? null, Status::all() );
		$list->type       = self::allowed( $query['type'] ?? null, RequestType::all() );
		$list->resolution = self::allowed( $query['resolution'] ?? null, Resolution::all() );
		$list->per_page   = self::clamp_per_page( $per_page );
		$list->period     = self::allowed( $query['period'] ?? null, self::PERIODS );

		$page       = $query['paged'] ?? 1;
		$list->page = is_int( $page ) || ( is_string( $page ) && 1 === preg_match( '/^\d{1,9}\z/', $page ) ) ? max( 1, (int) $page ) : 1;

		// Only the date is sortable; any other orderby value falls back to date descending.
		$orderby            = $query['orderby'] ?? '';
		$list->orderby_date = 'date' === $orderby || 'created_at' === $orderby;
		$list->order        = $list->orderby_date && 'asc' === ( $query['order'] ?? '' ) ? 'asc' : 'desc';

		$search = $query['s'] ?? '';
		$search = is_string( $search ) ? trim( $search ) : '';
		if ( '' !== $search ) {
			if ( 1 === preg_match( '/^r-?0*(\d{1,18})\z/i', $search, $match ) && (int) $match[1] > 0 ) {
				$list->number = ReturnRequest::format_number( (int) $match[1] );
			} elseif ( 1 === preg_match( '/^#?0*(\d{1,18})\z/', $search, $match ) && (int) $match[1] > 0 ) {
				$list->order_id = (int) $match[1];
			} else {
				$list->search_invalid = true;
			}
		} elseif ( '1' === ( $query['search_invalid'] ?? '' ) ) {
			$list->search_invalid = true;
		}

		return $list;
	}

	/**
	 * Rows per page within 1 to 100.
	 *
	 * @param int $per_page Requested value.
	 */
	public static function clamp_per_page( int $per_page ): int {
		return min( self::MAX_PER_PAGE, max( 1, $per_page ) );
	}

	/**
	 * Filters for RequestRepository::list().
	 *
	 * @return array{status: string, type: string, resolution: string, number: string, order_id: int, order: string, page: int, per_page: int}
	 */
	public function to_filters(): array {
		return array(
			'status'     => $this->status,
			'type'       => $this->type,
			'resolution' => $this->resolution,
			'number'     => $this->number,
			'order_id'   => $this->order_id,
			'order'      => $this->order,
			'page'       => $this->page,
			'per_page'   => $this->per_page,
		);
	}

	/**
	 * The canonical query values of this list (no defaults, nothing unknown):
	 * the screen redirects to these when the URL holds anything else.
	 *
	 * @return array<string, string>
	 */
	public function canonical(): array {
		$args    = array();
		$filters = array(
			'status'     => $this->status,
			'type'       => $this->type,
			'resolution' => $this->resolution,
		);
		foreach ( $filters as $key => $value ) {
			if ( '' !== $value ) {
				$args[ $key ] = $value;
			}
		}
		$term = $this->search_term();
		if ( '' !== $term ) {
			$args['s'] = $term;
		}
		if ( $this->search_invalid ) {
			$args['search_invalid'] = '1';
		}
		if ( $this->orderby_date ) {
			$args['orderby'] = 'date';
			$args['order']   = $this->order;
		}
		if ( $this->page > 1 ) {
			$args['paged'] = (string) $this->page;
		}
		$args += $this->period_args();

		return $args;
	}

	/**
	 * The summary period: one of PERIODS (DEFAULT_PERIOD when none was chosen).
	 */
	public function get_period(): string {
		return '' !== $this->period ? $this->period : self::DEFAULT_PERIOD;
	}

	/**
	 * The `period` query argument to keep on links of this screen (empty
	 * when none was chosen).
	 *
	 * @return array<string, string>
	 */
	public function period_args(): array {
		return '' !== $this->period ? array( 'period' => $this->period ) : array();
	}

	/**
	 * The search term as the list understood it (request number or order ID), '' when none.
	 */
	public function search_term(): string {
		if ( '' !== $this->number ) {
			return $this->number;
		}

		return $this->order_id > 0 ? (string) $this->order_id : '';
	}

	/**
	 * Whether any filter or search is active (for the empty-state text).
	 */
	public function is_filtered(): bool {
		return '' !== $this->status || '' !== $this->type || '' !== $this->resolution || '' !== $this->search_term();
	}

	/**
	 * Status filter.
	 */
	public function get_status(): string {
		return $this->status;
	}

	/**
	 * Type filter.
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * Resolution filter.
	 */
	public function get_resolution(): string {
		return $this->resolution;
	}

	/**
	 * Exact request number searched for.
	 */
	public function get_number(): string {
		return $this->number;
	}

	/**
	 * Exact order ID searched for.
	 */
	public function get_order_id(): int {
		return $this->order_id;
	}

	/**
	 * Whether the search term was not understood.
	 */
	public function is_search_invalid(): bool {
		return $this->search_invalid;
	}

	/**
	 * `asc` or `desc`.
	 */
	public function get_order(): string {
		return $this->order;
	}

	/**
	 * Page.
	 */
	public function get_page(): int {
		return $this->page;
	}

	/**
	 * Rows per page.
	 */
	public function get_per_page(): int {
		return $this->per_page;
	}

	/**
	 * A copy on another page (used when the asked page is past the last one).
	 *
	 * @param int $page Page.
	 */
	public function with_page( int $page ): self {
		$copy       = clone $this;
		$copy->page = max( 1, $page );

		return $copy;
	}

	/**
	 * The value when it is one of the allowed strings, else ''.
	 *
	 * @param mixed    $value   Value.
	 * @param string[] $allowed Allowed values.
	 */
	private static function allowed( $value, array $allowed ): string {
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : '';
	}
}
