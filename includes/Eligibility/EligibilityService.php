<?php
/**
 * Eligibility of a WooCommerce order: the WordPress side.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Eligibility;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Settings\SettingsStore;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Builds an `OrderSnapshot` from a `WC_Order` (WooCommerce CRUD only: no
 * direct reads of order tables or meta, so it works with HPOS on or off),
 * runs `EligibilityRules` and lets extensions adjust the result.
 */
final class EligibilityService {

	/**
	 * Settings storage.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Request items (for quantities in existing requests).
	 *
	 * @var ItemRepository
	 */
	private ItemRepository $items;

	/**
	 * The rules.
	 *
	 * @var EligibilityRules
	 */
	private EligibilityRules $rules;

	/**
	 * Constructor.
	 *
	 * @param SettingsStore|null    $settings Settings storage.
	 * @param ItemRepository|null   $items    Request items.
	 * @param EligibilityRules|null $rules    Rules.
	 */
	public function __construct( ?SettingsStore $settings = null, ?ItemRepository $items = null, ?EligibilityRules $rules = null ) {
		$this->settings = $settings ?? new SettingsStore();
		$this->items    = $items ?? new ItemRepository();
		$this->rules    = $rules ?? new EligibilityRules();
	}

	/**
	 * Whether and how much of an order can be returned.
	 *
	 * @param \WC_Order              $order Order.
	 * @param string                 $type  One of the RequestType constants.
	 * @param DateTimeImmutable|null $now   Moment to judge against (UTC); the current time by default.
	 * @throws InvalidArgumentException When the request type is unknown.
	 */
	public function evaluate( \WC_Order $order, string $type = RequestType::POLICY_RETURN, ?DateTimeImmutable $now = null ): EligibilityResult {
		$now    = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$result = $this->rules->evaluate( $this->snapshot( $order, $now ), $this->settings->get(), $type );

		/**
		 * Filters the eligibility result of an order.
		 *
		 * Return an `EligibilityResult`; anything else is ignored and the
		 * original result is used. Extensions must not add store-policy limits
		 * (window, status, final sale) to `RequestType::WITHDRAWAL`: a statutory
		 * withdrawal is not limited by store policy.
		 *
		 * @since 1.0.0
		 *
		 * @param EligibilityResult $result Result built from the settings.
		 * @param \WC_Order         $order  The order.
		 * @param string            $type   Request type (a `RequestType` constant).
		 */
		return self::result_or( apply_filters( 'dhyan_returns_eligibility', $result, $order, $type ), $result );
	}

	/**
	 * Copy an order into plain data.
	 *
	 * @param \WC_Order         $order Order.
	 * @param DateTimeImmutable $now   Moment to judge against (UTC).
	 */
	public function snapshot( \WC_Order $order, DateTimeImmutable $now ): OrderSnapshot {
		$requested = $this->items->quantities_requested( $order->get_id() );
		$terms     = array();
		$lines     = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$item_id = (int) $item->get_id();
			if ( $item_id < 1 ) {
				continue;
			}

			if ( ! $item instanceof \WC_Order_Item_Product ) {
				$lines[] = new ItemSnapshot( $item_id, 0, 0, array(), array(), 0, 0, 0, false );
				continue;
			}

			$variation_id = (int) $item->get_variation_id();
			$parent_id    = (int) $item->get_product_id();

			// Categories and tags belong to the parent product, also for a variation.
			if ( ! isset( $terms[ $parent_id ] ) ) {
				$terms[ $parent_id ] = self::product_terms( $parent_id );
			}

			$lines[] = new ItemSnapshot(
				$item_id,
				$variation_id > 0 ? $variation_id : $parent_id,
				$variation_id > 0 ? $parent_id : 0,
				$terms[ $parent_id ]['categories'],
				$terms[ $parent_id ]['tags'],
				abs( (int) $item->get_quantity() ),
				// WooCommerce reports refunded quantities as negative numbers.
				abs( (int) $order->get_qty_refunded_for_item( $item_id ) ),
				$requested[ $item_id ] ?? 0,
				true
			);
		}

		return new OrderSnapshot(
			$order->get_status(),
			self::to_utc( $order->get_date_completed() ),
			self::to_utc( $order->get_date_created() ),
			$now,
			$lines
		);
	}

	/**
	 * What a filter returned, if it is still an EligibilityResult; otherwise the original.
	 *
	 * @param mixed             $filtered Value returned by the filter (a callback may return anything).
	 * @param EligibilityResult $original Result built from the settings.
	 */
	private static function result_or( $filtered, EligibilityResult $original ): EligibilityResult {
		return $filtered instanceof EligibilityResult ? $filtered : $original;
	}

	/**
	 * Category IDs (with parent categories, as WooCommerce coupons do) and tag IDs of a product.
	 *
	 * Read with the term API on the product ID, not from a WC_Product object:
	 * with WooCommerce's product instance caching on, an object loaded earlier
	 * in the request keeps its old term IDs, while `wp_set_object_terms()`
	 * clears the term cache that `wc_get_product_term_ids()` reads (M5 review).
	 *
	 * @param int $product_id Product ID (the parent for a variation).
	 * @return array{categories: int[], tags: int[]}
	 */
	public static function product_terms( int $product_id ): array {
		$categories = array();
		$tags       = array();

		if ( $product_id > 0 ) {
			foreach ( wc_get_product_term_ids( $product_id, 'product_cat' ) as $category_id ) {
				$categories[] = (int) $category_id;
				foreach ( get_ancestors( (int) $category_id, 'product_cat', 'taxonomy' ) as $ancestor_id ) {
					$categories[] = (int) $ancestor_id;
				}
			}

			$tags = array_map( 'intval', wc_get_product_term_ids( $product_id, 'product_tag' ) );
		}

		return array(
			'categories' => array_values( array_unique( $categories ) ),
			'tags'       => array_values( array_unique( $tags ) ),
		);
	}

	/**
	 * A WooCommerce date as an immutable UTC datetime.
	 *
	 * @param DateTimeInterface|null $date Date from WC_Order (site timezone), or null.
	 */
	private static function to_utc( ?DateTimeInterface $date ): ?DateTimeImmutable {
		if ( null === $date ) {
			return null;
		}

		return DateTimeImmutable::createFromInterface( $date )->setTimezone( new DateTimeZone( 'UTC' ) );
	}
}
