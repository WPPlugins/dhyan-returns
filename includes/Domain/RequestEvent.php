<?php
/**
 * An entry in a request's history.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One row of `{prefix}dhyan_returns_events`. Events are append-only.
 *
 * Plain PHP: no WordPress calls. Money is never stored here; refund and
 * coupon events keep the WooCommerce object IDs in `data`.
 */
final class RequestEvent {

	public const TYPE_STATUS  = 'status';
	public const TYPE_NOTE    = 'note';
	public const TYPE_MESSAGE = 'message';
	public const TYPE_REFUND  = 'refund';
	public const TYPE_CREDIT  = 'credit';
	public const TYPE_SYSTEM  = 'system';

	/** Visible to shop staff only. */
	public const VISIBILITY_PRIVATE = 'private';

	/** Also shown to the customer. */
	public const VISIBILITY_CUSTOMER = 'customer';

	/**
	 * Row ID; 0 until inserted.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * Request row ID.
	 *
	 * @var int
	 */
	private int $request_id;

	/**
	 * One of the TYPE_* constants.
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * One of the VISIBILITY_* constants.
	 *
	 * @var string
	 */
	private string $visibility;

	/**
	 * One of the Actor constants.
	 *
	 * @var string
	 */
	private string $actor_type;

	/**
	 * WordPress user ID of the actor, 0 for a guest or the system.
	 *
	 * @var int
	 */
	private int $actor_id;

	/**
	 * Text of the event.
	 *
	 * @var string
	 */
	private string $body;

	/**
	 * Small extra data, stored as JSON.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Creation time (UTC).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $created_at;

	/**
	 * Use create() or from_row().
	 *
	 * @param array<string, mixed> $row Row values.
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	private function __construct( array $row ) {
		$this->id         = RowFormat::int( $row, 'id' );
		$this->request_id = RowFormat::int( $row, 'request_id' );
		$this->type       = RowFormat::string( $row, 'type' );
		$this->visibility = RowFormat::string( $row, 'visibility' );
		$this->actor_type = RowFormat::string( $row, 'actor_type' );
		$this->actor_id   = RowFormat::int( $row, 'actor_id' );
		$this->body       = RowFormat::string( $row, 'body' );
		$this->data       = RowFormat::data( $row, 'data' );
		$this->created_at = RowFormat::datetime( $row, 'created_at' );

		$this->validate();
	}

	/**
	 * A new, not yet stored event, timestamped now.
	 *
	 * @param int                  $request_id Request row ID.
	 * @param string               $type       One of the TYPE_* constants.
	 * @param string               $visibility One of the VISIBILITY_* constants.
	 * @param string               $actor_type One of the Actor constants.
	 * @param int                  $actor_id   WordPress user ID, 0 if none.
	 * @param string               $body       Text.
	 * @param array<string, mixed> $data       Extra data.
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	public static function create(
		int $request_id,
		string $type,
		string $visibility,
		string $actor_type,
		int $actor_id = 0,
		string $body = '',
		array $data = array()
	): self {
		return new self(
			array(
				'id'         => 0,
				'request_id' => $request_id,
				'type'       => $type,
				'visibility' => $visibility,
				'actor_type' => $actor_type,
				'actor_id'   => $actor_id,
				'body'       => $body,
				'data'       => $data,
				'created_at' => RowFormat::now(),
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
	 * @return array{id: int, request_id: int, type: string, visibility: string, actor_type: string, actor_id: int, body: string, data: string|null, created_at: string}
	 */
	public function to_row(): array {
		return array(
			'id'         => $this->id,
			'request_id' => $this->request_id,
			'type'       => $this->type,
			'visibility' => $this->visibility,
			'actor_type' => $this->actor_type,
			'actor_id'   => $this->actor_id,
			'body'       => $this->body,
			'data'       => RowFormat::encode_data( $this->data ),
			'created_at' => (string) RowFormat::format_datetime( $this->created_at ),
		);
	}

	/**
	 * All event types.
	 *
	 * @return string[]
	 */
	public static function types(): array {
		return array( self::TYPE_STATUS, self::TYPE_NOTE, self::TYPE_MESSAGE, self::TYPE_REFUND, self::TYPE_CREDIT, self::TYPE_SYSTEM );
	}

	/**
	 * All visibilities.
	 *
	 * @return string[]
	 */
	public static function visibilities(): array {
		return array( self::VISIBILITY_PRIVATE, self::VISIBILITY_CUSTOMER );
	}

	/**
	 * Record the row ID after insert.
	 *
	 * @param int $id Row ID.
	 * @throws InvalidArgumentException When the event already has an ID or the ID is not positive.
	 */
	public function assign_id( int $id ): void {
		if ( 0 !== $this->id ) {
			throw new InvalidArgumentException( 'Event already has an ID.' );
		}
		if ( $id < 1 ) {
			throw new InvalidArgumentException( 'Event ID must be positive.' );
		}

		$this->id = $id;
	}

	/**
	 * Row ID (0 until inserted).
	 */
	public function get_id(): int {
		return $this->id;
	}

	/**
	 * Request row ID.
	 */
	public function get_request_id(): int {
		return $this->request_id;
	}

	/**
	 * Event type.
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * Visibility.
	 */
	public function get_visibility(): string {
		return $this->visibility;
	}

	/**
	 * Actor type.
	 */
	public function get_actor_type(): string {
		return $this->actor_type;
	}

	/**
	 * Actor user ID.
	 */
	public function get_actor_id(): int {
		return $this->actor_id;
	}

	/**
	 * Text.
	 */
	public function get_body(): string {
		return $this->body;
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
	 * Creation time (UTC).
	 */
	public function get_created_at(): DateTimeImmutable {
		return $this->created_at;
	}

	/**
	 * Check every value against its allow-list.
	 *
	 * @throws InvalidArgumentException When a value is invalid.
	 */
	private function validate(): void {
		if ( $this->id < 0 || $this->actor_id < 0 ) {
			throw new InvalidArgumentException( 'IDs must not be negative.' );
		}
		if ( $this->request_id < 1 ) {
			throw new InvalidArgumentException( 'Request ID must be positive.' );
		}
		if ( ! in_array( $this->type, self::types(), true ) ) {
			throw new InvalidArgumentException( 'Invalid event type.' );
		}
		if ( ! in_array( $this->visibility, self::visibilities(), true ) ) {
			throw new InvalidArgumentException( 'Invalid event visibility.' );
		}
		if ( ! Actor::is_valid( $this->actor_type ) ) {
			throw new InvalidArgumentException( 'Invalid actor type.' );
		}
	}
}
