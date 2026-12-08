<?php
/**
 * Kind of request: kept distinct in data, wording, emails and reports.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Request types.
 *
 * A statutory withdrawal, a commercial return under the store's own policy and
 * a refund-only request are different legal and operational things, so they are
 * never conflated (docs/planning/10-security-and-compliance-strategy.md §10).
 * Exchange and store credit are resolutions (see Resolution), not types.
 */
final class RequestType {

	/** A return under the store's own return policy. */
	public const POLICY_RETURN = 'return';

	/** A statutory withdrawal, typically converted from a WooCommerce core withdrawal request. */
	public const WITHDRAWAL = 'withdrawal';

	/** A refund request where no item is sent back (for example a missing or damaged item). */
	public const REFUND_ONLY = 'refund_only';

	/**
	 * All request types.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::POLICY_RETURN, self::WITHDRAWAL, self::REFUND_ONLY );
	}

	/**
	 * Whether a string is a known type.
	 *
	 * @param string $type Type to check.
	 */
	public static function is_valid( string $type ): bool {
		return in_array( $type, self::all(), true );
	}

	/**
	 * Whether this type normally involves sending items back.
	 *
	 * A withdrawal may or may not involve a physical return (services and
	 * digital goods do not), so the merchant decides per request; it is treated
	 * as "may need a return" here.
	 *
	 * @param string $type Request type.
	 */
	public static function expects_physical_return( string $type ): bool {
		return self::REFUND_ONLY !== $type;
	}

	/**
	 * Whether store-policy rules (fees, credit-only offers, shorter windows) may
	 * be applied automatically to this type. Never for statutory withdrawals.
	 *
	 * @param string $type Request type.
	 */
	public static function allows_policy_rules( string $type ): bool {
		return self::WITHDRAWAL !== $type;
	}
}
