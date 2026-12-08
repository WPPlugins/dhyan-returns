<?php
/**
 * Filters of the CSV export (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * The export form's values (M16), allow-listed: status, type and outcome
 * as in the list, a date range of the request's creation date (days in the
 * site's time zone, both inclusive), the byte order mark and the customer
 * email switches. The caller unslashes and sanitizes first; anything unknown
 * becomes "all" or "off".
 *
 * Plain PHP (no WordPress calls), so it is unit-tested without WordPress.
 */
final class ExportQuery {

	/** Requests per batch (RequestRepository::list() reads at most 100). */
	public const BATCH = 100;

	/** Form and query keys. */
	public const KEYS = array( 'status', 'type', 'resolution', 'from', 'to', 'bom', 'email' );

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
	 * Outcome filter ('' = all).
	 *
	 * @var string
	 */
	private string $resolution = '';

	/**
	 * First day, `Y-m-d` ('' = open).
	 *
	 * @var string
	 */
	private string $from = '';

	/**
	 * Last day, `Y-m-d` ('' = open).
	 *
	 * @var string
	 */
	private string $to = '';

	/**
	 * Whether to start the file with a byte order mark.
	 *
	 * @var bool
	 */
	private bool $bom = true;

	/**
	 * Whether to add the customer email column.
	 *
	 * @var bool
	 */
	private bool $email = false;

	/**
	 * The site's time zone (days of the date range).
	 *
	 * @var DateTimeZone
	 */
	private DateTimeZone $timezone;

	/**
	 * Constructor.
	 *
	 * @param DateTimeZone $timezone The site's time zone.
	 */
	private function __construct( DateTimeZone $timezone ) {
		$this->timezone = $timezone;
	}

	/**
	 * Parse the posted form (or the list's query for the form's defaults).
	 *
	 * @param array<string, mixed> $input    Values (unslashed, sanitized by type).
	 * @param DateTimeZone         $timezone The site's time zone.
	 * @param bool                 $posted   Whether the form was posted (unchecked boxes are then off).
	 */
	public static function from_input( array $input, DateTimeZone $timezone, bool $posted = true ): self {
		$query = new self( $timezone );

		$query->status     = self::allowed( $input['status'] ?? null, Status::all() );
		$query->type       = self::allowed( $input['type'] ?? null, RequestType::all() );
		$query->resolution = self::allowed( $input['resolution'] ?? null, Resolution::all() );
		$query->from       = self::day( $input['from'] ?? null );
		$query->to         = self::day( $input['to'] ?? null );
		$query->bom        = $posted ? '1' === ( $input['bom'] ?? '' ) : true;
		$query->email      = $posted && '1' === ( $input['email'] ?? '' );

		if ( '' !== $query->from && '' !== $query->to && $query->from > $query->to ) {
			$from        = $query->from;
			$query->from = $query->to;
			$query->to   = $from;
		}

		return $query;
	}

	/**
	 * Filters of one batch for RequestRepository::list(): newest first, after
	 * the cursor of the previous batch (none for the first).
	 *
	 * @param string $before_created Created date (UTC `Y-m-d H:i:s`) of the last row of the previous batch, or ''.
	 * @param int    $before_id      ID of that row, or 0.
	 * @return array{status: string, type: string, resolution: string, created_from: string, created_to: string, before_created: string, before_id: int, order: string, page: int, per_page: int, with_total: bool}
	 */
	public function batch_filters( string $before_created = '', int $before_id = 0 ): array {
		return array(
			'status'         => $this->status,
			'type'           => $this->type,
			'resolution'     => $this->resolution,
			'created_from'   => $this->utc_start_of( $this->from, 0 ),
			'created_to'     => $this->utc_start_of( $this->to, 1 ),
			'before_created' => $before_created,
			'before_id'      => $before_id,
			'order'          => 'desc',
			'page'           => 1,
			'per_page'       => self::BATCH,
			'with_total'     => false,
		);
	}

	/**
	 * The form's values to show again.
	 *
	 * @return array{status: string, type: string, resolution: string, from: string, to: string, bom: bool, email: bool}
	 */
	public function form_values(): array {
		return array(
			'status'     => $this->status,
			'type'       => $this->type,
			'resolution' => $this->resolution,
			'from'       => $this->from,
			'to'         => $this->to,
			'bom'        => $this->bom,
			'email'      => $this->email,
		);
	}

	/**
	 * Whether the file starts with a byte order mark.
	 */
	public function with_bom(): bool {
		return $this->bom;
	}

	/**
	 * Whether the customer email column is included.
	 */
	public function with_email(): bool {
		return $this->email;
	}

	/**
	 * Midnight (site time) of a day plus some days, as UTC `Y-m-d H:i:s`; '' for no day.
	 *
	 * @param string $day        `Y-m-d` or ''.
	 * @param int    $add_days   Days to add (1 = the exclusive end of that day).
	 */
	private function utc_start_of( string $day, int $add_days ): string {
		if ( '' === $day ) {
			return '';
		}

		$start = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, $this->timezone );
		if ( false === $start ) {
			return '';
		}
		if ( $add_days > 0 ) {
			$start = $start->modify( '+' . $add_days . ' day' );
		}

		return $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A real calendar day `Y-m-d` (years 2000–2099), else ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function day( $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(20\d{2})-(\d{2})-(\d{2})\z/', $value, $match ) ) {
			return '';
		}

		return checkdate( (int) $match[2], (int) $match[3], (int) $match[1] ) ? $value : '';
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
