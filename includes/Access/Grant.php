<?php
/**
 * A raw token handed to the caller once.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Order ID, raw token and expiry of something just issued.
 *
 * The raw token exists only in this object: the database holds its SHA-256.
 * To keep it out of logs and caches, the object hides the token from
 * var_dump()/print_r() and refuses to be serialized.
 */
abstract class Grant {

	/**
	 * Order the token is bound to.
	 *
	 * @var int
	 */
	private int $order_id;

	/**
	 * Raw token (43 characters).
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Expiry (UTC).
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $expires_at;

	/**
	 * Constructor.
	 *
	 * @param int               $order_id   Order ID (at least 1).
	 * @param string            $token      Raw token.
	 * @param DateTimeImmutable $expires_at Expiry.
	 * @throws \InvalidArgumentException When a value is invalid.
	 */
	public function __construct( int $order_id, string $token, DateTimeImmutable $expires_at ) {
		if ( $order_id < 1 ) {
			throw new \InvalidArgumentException( 'Order ID must be positive.' );
		}
		if ( ! Token::is_valid( $token ) ) {
			throw new \InvalidArgumentException( 'Invalid token.' );
		}

		$this->order_id   = $order_id;
		$this->token      = $token;
		$this->expires_at = $expires_at->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Order the token is bound to.
	 */
	public function get_order_id(): int {
		return $this->order_id;
	}

	/**
	 * The raw token. Put it in a link or cookie; never store, log or pass it to a hook.
	 */
	public function get_token(): string {
		return $this->token;
	}

	/**
	 * Expiry (UTC).
	 */
	public function get_expires_at(): DateTimeImmutable {
		return $this->expires_at;
	}

	/**
	 * What var_dump() and print_r() show: everything but the token.
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		return array(
			'order_id'   => $this->order_id,
			'token'      => '[hidden]',
			'expires_at' => $this->expires_at->format( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * Grants must not be serialized (into a cache, transient or log).
	 *
	 * @return never
	 * @throws \LogicException Always.
	 */
	public function __serialize(): array {
		throw new \LogicException( 'A grant holds a raw token and cannot be serialized.' );
	}

	/**
	 * Grants cannot be restored from serialized data.
	 *
	 * @param array<string, mixed> $data Data.
	 * @throws \LogicException Always.
	 */
	public function __unserialize( array $data ): void {
		throw new \LogicException( 'A grant cannot be unserialized.' );
	}
}
