<?php
/**
 * Result of a guest access request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Access;

defined( 'ABSPATH' ) || exit;

/**
 * `sent`, `no_match` or `rate_limited`.
 *
 * The portal shows the SAME message for `sent` and `no_match` ("If the details
 * match, we have emailed you a link"), so a visitor cannot tell whether an
 * order exists. `no_match` covers an unknown order, a wrong email, an order
 * that is not eligible and a match whose email already had 3 links this hour
 * alike. `rate_limited` depends only on attempts, never on a match.
 */
final class AccessOutcome {

	public const SENT         = 'sent';
	public const NO_MATCH     = 'no_match';
	public const RATE_LIMITED = 'rate_limited';

	/**
	 * One of the constants.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * The issued access token (only for `sent`).
	 *
	 * @var AccessGrant|null
	 */
	private ?AccessGrant $grant;

	/**
	 * Constructor.
	 *
	 * @param string           $status Status.
	 * @param AccessGrant|null $grant  Grant (only for `sent`).
	 */
	private function __construct( string $status, ?AccessGrant $grant ) {
		$this->status = $status;
		$this->grant  = $grant;
	}

	/**
	 * Details matched; a link should be emailed.
	 *
	 * @param AccessGrant $grant Issued token.
	 */
	public static function sent( AccessGrant $grant ): self {
		return new self( self::SENT, $grant );
	}

	/**
	 * Unknown order, wrong email or nothing to return.
	 */
	public static function no_match(): self {
		return new self( self::NO_MATCH, null );
	}

	/**
	 * Too many attempts.
	 */
	public static function rate_limited(): self {
		return new self( self::RATE_LIMITED, null );
	}

	/**
	 * One of the constants.
	 */
	public function get_status(): string {
		return $this->status;
	}

	/**
	 * Whether a token was issued.
	 */
	public function is_sent(): bool {
		return self::SENT === $this->status;
	}

	/**
	 * Whether the attempt was refused because of a rate limit.
	 */
	public function is_rate_limited(): bool {
		return self::RATE_LIMITED === $this->status;
	}

	/**
	 * The issued token, only for `sent`.
	 */
	public function get_grant(): ?AccessGrant {
		return $this->grant;
	}
}
