<?php
/**
 * The eligibility rules, as pure functions of a snapshot.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Eligibility;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Settings\Settings;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether an order and its lines can be returned. No WordPress calls.
 *
 * Order level (policy requests only; first match wins):
 * 1. returns turned off          → `disabled`
 * 2. status not in the allow-list → `status`
 * 3. window closed                → `window_expired`
 * Then, for every type: no product line at all → `no_items`.
 *
 * The window counts whole days from the completion date (or the order date
 * when `window_start` is `created`, or when the order was never completed).
 * The day itself is day 0 and the last day ends at 23:59:59 UTC, so an order
 * completed on 1 Nov with 30 days is open until 1 Dec 23:59:59 UTC. 0 days
 * means no limit. With no usable date at all the window is treated as closed.
 *
 * Line level: not a product line → `not_a_product`; nothing left to return →
 * `fully_returned`; (policy requests only) listed as final sale by product,
 * parent product, category or tag → `final_sale`. The quantity left is
 * ordered − refunded − in requests that are not rejected or cancelled, never
 * below 0.
 *
 * A statutory withdrawal (`RequestType::allows_policy_rules()` is false) is
 * never limited by store policy: no disabled switch, status list, window or
 * final-sale rule. Only the quantities and the "no product line" check apply.
 * Refund-only requests follow the same rules as policy returns.
 */
final class EligibilityRules {

	/**
	 * Evaluate an order.
	 *
	 * @param OrderSnapshot $order    Order as plain data.
	 * @param Settings      $settings Store settings.
	 * @param string        $type     One of the RequestType constants.
	 * @throws InvalidArgumentException When the request type is unknown.
	 */
	public function evaluate( OrderSnapshot $order, Settings $settings, string $type ): EligibilityResult {
		if ( ! RequestType::is_valid( $type ) ) {
			throw new InvalidArgumentException( 'Unknown request type.' );
		}

		$policy         = RequestType::allows_policy_rules( $type );
		$window_ends_at = $policy ? $this->window_ends_at( $order, $settings ) : null;

		$reason = EligibilityResult::ORDER_OK;
		if ( $policy ) {
			if ( ! $settings->is_enabled() ) {
				$reason = EligibilityResult::ORDER_DISABLED;
			} elseif ( ! $this->status_allowed( $order->get_status(), $settings->get_eligible_statuses() ) ) {
				$reason = EligibilityResult::ORDER_STATUS;
			} elseif ( $settings->get_return_window_days() > 0 && ( null === $window_ends_at || $order->get_now()->getTimestamp() > $window_ends_at->getTimestamp() ) ) {
				$reason = EligibilityResult::ORDER_WINDOW_EXPIRED;
			}
		}

		$items        = array();
		$product_line = false;
		foreach ( $order->get_items() as $item ) {
			$items[ $item->get_item_id() ] = $this->evaluate_item( $item, $settings, $policy );
			$product_line                  = $product_line || $item->is_product_line();
		}

		if ( EligibilityResult::ORDER_OK === $reason && ! $product_line ) {
			$reason = EligibilityResult::ORDER_NO_ITEMS;
		}

		return new EligibilityResult( EligibilityResult::ORDER_OK === $reason, $reason, $window_ends_at, $items );
	}

	/**
	 * Last moment of the window in UTC, null when unlimited or when there is no date to count from.
	 *
	 * @param OrderSnapshot $order    Order.
	 * @param Settings      $settings Settings.
	 */
	private function window_ends_at( OrderSnapshot $order, Settings $settings ): ?DateTimeImmutable {
		$days = $settings->get_return_window_days();
		if ( $days < 1 ) {
			return null;
		}

		if ( Settings::WINDOW_START_CREATED === $settings->get_window_start() ) {
			$start = $order->get_created_at() ?? $order->get_completed_at();
		} else {
			$start = $order->get_completed_at() ?? $order->get_created_at();
		}

		if ( null === $start ) {
			return null;
		}

		return $start
			->setTimezone( new DateTimeZone( 'UTC' ) )
			->setTime( 0, 0, 0 )
			->add( new DateInterval( 'P' . $days . 'D' ) )
			->setTime( 23, 59, 59 );
	}

	/**
	 * Whether the order status is in the allow-list (`wc-` prefix optional on both sides).
	 *
	 * @param string   $status  Order status.
	 * @param string[] $allowed Allowed statuses.
	 */
	private function status_allowed( string $status, array $allowed ): bool {
		$status = self::status_slug( $status );

		foreach ( $allowed as $candidate ) {
			if ( self::status_slug( $candidate ) === $status ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Status without the `wc-` prefix.
	 *
	 * @param string $status Status.
	 */
	private static function status_slug( string $status ): string {
		return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	/**
	 * Evaluate one line.
	 *
	 * @param ItemSnapshot $item     Line.
	 * @param Settings     $settings Settings.
	 * @param bool         $policy   Whether store-policy rules apply.
	 */
	private function evaluate_item( ItemSnapshot $item, Settings $settings, bool $policy ): ItemEligibility {
		$max_qty = max( 0, $item->get_qty() - $item->get_qty_refunded() - $item->get_qty_in_open_requests() );

		if ( ! $item->is_product_line() ) {
			return new ItemEligibility( false, 0, ItemEligibility::REASON_NOT_A_PRODUCT );
		}

		if ( 0 === $max_qty ) {
			return new ItemEligibility( false, 0, ItemEligibility::REASON_FULLY_RETURNED );
		}

		if ( $policy && $this->is_final_sale( $item, $settings ) ) {
			return new ItemEligibility( false, $max_qty, ItemEligibility::REASON_FINAL_SALE );
		}

		return new ItemEligibility( true, $max_qty );
	}

	/**
	 * Whether a line is listed as final sale: product, parent product, any category or any tag.
	 *
	 * @param ItemSnapshot $item     Line.
	 * @param Settings     $settings Settings.
	 */
	private function is_final_sale( ItemSnapshot $item, Settings $settings ): bool {
		return self::matches_final_sale( $item->get_product_id(), $item->get_parent_id(), $item->get_category_ids(), $item->get_tag_ids(), $settings );
	}

	/**
	 * Whether a product is listed as final sale: by itself, its parent
	 * product, one of its categories (with their parent categories) or one of
	 * its tags. The one rule behind both the eligibility of order lines and the
	 * final-sale notice before buying (M15), so they never disagree.
	 *
	 * @param int      $product_id   Product or variation ID.
	 * @param int      $parent_id    Parent product ID (0 when none).
	 * @param int[]    $category_ids Category IDs, ancestors included.
	 * @param int[]    $tag_ids      Tag IDs.
	 * @param Settings $settings     Settings.
	 */
	public static function matches_final_sale( int $product_id, int $parent_id, array $category_ids, array $tag_ids, Settings $settings ): bool {
		$products = $settings->get_final_sale_product_ids();

		if ( $product_id > 0 && in_array( $product_id, $products, true ) ) {
			return true;
		}
		if ( $parent_id > 0 && in_array( $parent_id, $products, true ) ) {
			return true;
		}

		return array() !== array_intersect( $category_ids, $settings->get_final_sale_category_ids() )
			|| array() !== array_intersect( $tag_ids, $settings->get_final_sale_tag_ids() );
	}
}
