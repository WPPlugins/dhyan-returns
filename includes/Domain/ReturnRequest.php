<?php
/**
 * A return, withdrawal or refund-only request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One row of `{prefix}dhyan_returns_requests`.
 *
 * Plain PHP: no WordPress calls, so it is unit-tested without WordPress.
 * Status values are validated here; whether a change of status is allowed
 * (Status::assert_transition()) is decided by the request service, which knows
 * the actor.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class ReturnRequest {

	public const SOURCE_ACCOUNT    = 'account';
	public const SOURCE_GUEST      = 'guest';
	public const SOURCE_ADMIN      = 'admin';
	public const SOURCE_WITHDRAWAL = 'withdrawal';

	/** Copied from another returns plugin's data by the importer (M17, since 1.1.0). */
	public const SOURCE_IMPORT = 'import';

	public const NUMBER_PREFIX = 'R-';

	private const EMAIL_MAX_LENGTH = 190;

	/**
	 * Row ID; 0 until inserted.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * Random identifier used in URLs.
	 *
	 * @var string
	 */
	private string $public_id;

	/**
	 * Human request number (R-000123); empty until inserted.
	 *
	 * @var string
	 */
	private string $number;

	/**
	 * One of the RequestType constants.
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * WooCommerce order ID.
	 *
	 * @var int
	 */
	private int $order_id;

	/**
	 * WordPress user ID; 0 for a guest.
	 *
	 * @var int
	 */
	private int $customer_id;

	/**
	 * Customer email at the time of the request.
	 *
	 * @var string
	 */
	private string $customer_email;

	/**
	 * One of the Status constants.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * One of the Resolution constants.
	 *
	 * @var string
	 */
	private string $resolution;

	/**
	 * One of the SOURCE_* constants.
	 *
	 * @var string
	 */
	private string $source;

	/**
	 * Order currency (ISO 4217) or empty.
	 *
	 * @var string
	 */
	private string $currency;

	/**
	 * Date by which the merchant should act, if any (UTC).
	 *
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $due_by;

	/**
	 * Creation time (UTC).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * Last update time (UTC).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $updated_at;

	/**
	 * Time the request reached a final status (UTC).
	 *
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $closed_at;

	/**
	 * Small extra data, stored as JSON.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Use create() or from_row().
	 *
	 * @param array<string, mixed> $row Row values (already typed).
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	private function __construct( array $row ) {
		$this->id             = RowFormat::int( $row, 'id' );
		$this->public_id      = RowFormat::string( $row, 'public_id' );
		$this->number         = RowFormat::string( $row, 'number' );
		$this->type           = RowFormat::string( $row, 'type' );
		$this->order_id       = RowFormat::int( $row, 'order_id' );
		$this->customer_id    = RowFormat::int( $row, 'customer_id' );
		$this->customer_email = RowFormat::string( $row, 'customer_email' );
		$this->status         = RowFormat::string( $row, 'status' );
		$this->resolution     = RowFormat::string( $row, 'resolution' );
		$this->source         = RowFormat::string( $row, 'source' );
		$this->currency       = RowFormat::string( $row, 'currency' );
		$this->due_by         = RowFormat::datetime_or_null( $row, 'due_by' );
		$this->created_at     = RowFormat::datetime( $row, 'created_at' );
		$this->updated_at     = RowFormat::datetime( $row, 'updated_at' );
		$this->closed_at      = RowFormat::datetime_or_null( $row, 'closed_at' );
		$this->data           = RowFormat::data( $row, 'data' );

		$this->validate();
	}

	/**
	 * A new, not yet stored request in status `requested`.
	 *
	 * @param string               $type           One of the RequestType constants.
	 * @param int                  $order_id       WooCommerce order ID.
	 * @param int                  $customer_id    WordPress user ID, 0 for a guest.
	 * @param string               $customer_email Customer email.
	 * @param string               $resolution     One of the Resolution constants.
	 * @param string               $source         One of the SOURCE_* constants.
	 * @param string               $currency       Order currency.
	 * @param array<string, mixed> $data           Extra data.
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	public static function create(
		string $type,
		int $order_id,
		int $customer_id,
		string $customer_email,
		string $resolution,
		string $source,
		string $currency = '',
		array $data = array()
	): self {
		$now = RowFormat::now();

		return new self(
			array(
				'id'             => 0,
				'public_id'      => PublicId::generate(),
				'number'         => '',
				'type'           => $type,
				'order_id'       => $order_id,
				'customer_id'    => $customer_id,
				'customer_email' => $customer_email,
				'status'         => Status::REQUESTED,
				'resolution'     => $resolution,
				'source'         => $source,
				'currency'       => $currency,
				'due_by'         => null,
				'created_at'     => $now,
				'updated_at'     => $now,
				'closed_at'      => null,
				'data'           => $data,
			)
		);
	}

	/**
	 * Build from a database row.
	 *
	 * @param array<string, mixed> $row Row as returned by $wpdb (ARRAY_A).
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	public static function from_row( array $row ): self {
		return new self( $row );
	}

	/**
	 * Column values for the database.
	 *
	 * @return array{id: int, public_id: string, number: string|null, type: string, order_id: int, customer_id: int, customer_email: string, status: string, resolution: string, source: string, currency: string, due_by: string|null, created_at: string, updated_at: string, closed_at: string|null, data: string|null}
	 */
	public function to_row(): array {
		return array(
			'id'             => $this->id,
			'public_id'      => $this->public_id,
			'number'         => '' === $this->number ? null : $this->number,
			'type'           => $this->type,
			'order_id'       => $this->order_id,
			'customer_id'    => $this->customer_id,
			'customer_email' => $this->customer_email,
			'status'         => $this->status,
			'resolution'     => $this->resolution,
			'source'         => $this->source,
			'currency'       => $this->currency,
			'due_by'         => RowFormat::format_datetime( $this->due_by ),
			'created_at'     => (string) RowFormat::format_datetime( $this->created_at ),
			'updated_at'     => (string) RowFormat::format_datetime( $this->updated_at ),
			'closed_at'      => RowFormat::format_datetime( $this->closed_at ),
			'data'           => RowFormat::encode_data( $this->data ),
		);
	}

	/**
	 * All request sources (`import` since 1.1.0).
	 *
	 * @return string[]
	 */
	public static function sources(): array {
		return array( self::SOURCE_ACCOUNT, self::SOURCE_GUEST, self::SOURCE_ADMIN, self::SOURCE_WITHDRAWAL, self::SOURCE_IMPORT );
	}

	/**
	 * Human request number for a row ID, for example R-000123.
	 *
	 * @param int $id Row ID.
	 * @throws InvalidArgumentException When the ID is not positive.
	 */
	public static function format_number( int $id ): string {
		if ( $id < 1 ) {
			throw new InvalidArgumentException( 'Request ID must be positive.' );
		}

		return self::NUMBER_PREFIX . str_pad( (string) $id, 6, '0', STR_PAD_LEFT );
	}

	/**
	 * Record the row ID after insert and derive the request number from it.
	 *
	 * @param int $id Row ID.
	 * @throws InvalidArgumentException When the request already has an ID.
	 */
	public function assign_id( int $id ): void {
		if ( 0 !== $this->id ) {
			throw new InvalidArgumentException( 'Request already has an ID.' );
		}

		$this->number = self::format_number( $id );
		$this->id     = $id;
	}

	/**
	 * Change the status value. Closes the request when the status is final.
	 *
	 * @param string $status One of the Status constants.
	 * @throws InvalidArgumentException When the status is unknown.
	 */
	public function set_status( string $status ): void {
		if ( ! Status::is_valid( $status ) ) {
			throw new InvalidArgumentException( 'Invalid request status.' );
		}

		$this->status = $status;
		if ( Status::is_final( $status ) && null === $this->closed_at ) {
			$this->closed_at = RowFormat::now();
		}
	}

	/**
	 * Change the resolution.
	 *
	 * @param string $resolution One of the Resolution constants.
	 * @throws InvalidArgumentException When the resolution is unknown.
	 */
	public function set_resolution( string $resolution ): void {
		if ( ! Resolution::is_valid( $resolution ) ) {
			throw new InvalidArgumentException( 'Invalid resolution.' );
		}

		$this->resolution = $resolution;
	}

	/**
	 * Set or clear the due date.
	 *
	 * @param DateTimeImmutable|null $due_by Due date.
	 */
	public function set_due_by( ?DateTimeImmutable $due_by ): void {
		$this->due_by = $due_by;
	}

	/**
	 * Replace the extra data.
	 *
	 * @param array<string, mixed> $data Data.
	 */
	public function set_data( array $data ): void {
		$this->data = $data;
	}

	/**
	 * Record the time of the last write.
	 *
	 * @param DateTimeImmutable $updated_at Update time.
	 */
	public function touch( DateTimeImmutable $updated_at ): void {
		$this->updated_at = $updated_at;
	}

	/**
	 * Row ID (0 until inserted).
	 */
	public function get_id(): int {
		return $this->id;
	}

	/**
	 * Random public identifier.
	 */
	public function get_public_id(): string {
		return $this->public_id;
	}

	/**
	 * Request number (empty until inserted).
	 */
	public function get_number(): string {
		return $this->number;
	}

	/**
	 * Request type.
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * WooCommerce order ID.
	 */
	public function get_order_id(): int {
		return $this->order_id;
	}

	/**
	 * WordPress user ID, 0 for a guest.
	 */
	public function get_customer_id(): int {
		return $this->customer_id;
	}

	/**
	 * Whether the request belongs to a customer account: a customer ID and a
	 * source other than the guest page (account requests, and withdrawals
	 * recorded for an order placed with an account).
	 */
	public function has_account(): bool {
		return $this->customer_id > 0 && self::SOURCE_GUEST !== $this->source;
	}

	/**
	 * Customer email.
	 */
	public function get_customer_email(): string {
		return $this->customer_email;
	}

	/**
	 * Status.
	 */
	public function get_status(): string {
		return $this->status;
	}

	/**
	 * Resolution.
	 */
	public function get_resolution(): string {
		return $this->resolution;
	}

	/**
	 * Source.
	 */
	public function get_source(): string {
		return $this->source;
	}

	/**
	 * Currency.
	 */
	public function get_currency(): string {
		return $this->currency;
	}

	/**
	 * Due date (UTC) or null.
	 */
	public function get_due_by(): ?DateTimeImmutable {
		return $this->due_by;
	}

	/**
	 * Creation time (UTC).
	 */
	public function get_created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Last update time (UTC).
	 */
	public function get_updated_at(): DateTimeImmutable {
		return $this->updated_at;
	}

	/**
	 * Closing time (UTC) or null.
	 */
	public function get_closed_at(): ?DateTimeImmutable {
		return $this->closed_at;
	}

	/**
	 * Extra data.
	 *
	 * @return array<string, mixed>
	 */
	public function get_data(): array {
		return $this->data;
	}

	/**
	 * Check every value against its allow-list or format.
	 *
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	private function validate(): void {
		if ( $this->id < 0 ) {
			throw new InvalidArgumentException( 'Request ID must not be negative.' );
		}
		if ( ! PublicId::is_valid( $this->public_id ) ) {
			throw new InvalidArgumentException( 'Invalid public ID.' );
		}
		if ( '' !== $this->number && ( 0 === $this->id || self::format_number( $this->id ) !== $this->number ) ) {
			throw new InvalidArgumentException( 'Request number does not match the ID.' );
		}
		if ( ! RequestType::is_valid( $this->type ) ) {
			throw new InvalidArgumentException( 'Invalid request type.' );
		}
		if ( $this->order_id < 1 ) {
			throw new InvalidArgumentException( 'Order ID must be positive.' );
		}
		if ( $this->customer_id < 0 ) {
			throw new InvalidArgumentException( 'Customer ID must not be negative.' );
		}
		if ( strlen( $this->customer_email ) > self::EMAIL_MAX_LENGTH ) {
			throw new InvalidArgumentException( 'Customer email is too long.' );
		}
		if ( ! Status::is_valid( $this->status ) ) {
			throw new InvalidArgumentException( 'Invalid request status.' );
		}
		if ( ! Resolution::is_valid( $this->resolution ) ) {
			throw new InvalidArgumentException( 'Invalid resolution.' );
		}
		if ( ! in_array( $this->source, self::sources(), true ) ) {
			throw new InvalidArgumentException( 'Invalid request source.' );
		}
		if ( '' !== $this->currency && 1 !== preg_match( '/^[A-Z]{3}\z/', $this->currency ) ) {
			throw new InvalidArgumentException( 'Invalid currency code.' );
		}
	}
}
