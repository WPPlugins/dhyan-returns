<?php
/**
 * WooCommerce's own order withdrawal feature (read only).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what WooCommerce's order withdrawal form (WooCommerce 11.1+, feature
 * `order_withdrawal`, off by default) leaves on an order. It never writes to
 * WooCommerce and never adds a second withdrawal form.
 *
 * Facts (read in the WooCommerce 11.2.1 and 11.3.1 sources, 2026-11-29): for
 * a matched order the form processor stores the order meta
 * `_order_withdrawal_requested` = `yes` through the order CRUD (HPOS-safe),
 * adds an order note and a WooCommerce Admin inbox note. The customer's free
 * text ("additional details") is only emailed, never stored. There is no
 * hook of its own, and every class is in `Automattic\WooCommerce\Internal\`,
 * so this is an internal API that may change:
 *
 * - `state()` checks that both classes exist and that the processor's private
 *   meta key and value constants still hold the values above (read with
 *   reflection). When the classes are missing (WooCommerce 9.5–11.0) the
 *   companion is hidden. When they exist but the constants differ, it is
 *   hidden too and a warning is logged once per WooCommerce version.
 * - The feature switch is read through `FeaturesUtil::feature_is_enabled()`,
 *   only after the controller class was found.
 *
 * The class names are constructor arguments so the integration tests can
 * point the detection at missing or different classes.
 */
final class CoreWithdrawal {

	public const CONTROLLER_CLASS = 'Automattic\\WooCommerce\\Internal\\OrderWithdrawal\\OrderWithdrawalController';

	public const PROCESSOR_CLASS = 'Automattic\\WooCommerce\\Internal\\OrderWithdrawal\\OrderWithdrawalFormProcessor';

	public const FEATURE_ID = 'order_withdrawal';

	public const META_KEY = '_order_withdrawal_requested';

	public const META_VALUE = 'yes';

	/** Private constants of the processor that hold the meta key and value. */
	public const META_KEY_CONSTANT = 'ORDER_WITHDRAWAL_REQUESTED_META_KEY';

	public const META_VALUE_CONSTANT = 'ORDER_WITHDRAWAL_REQUESTED_VALUE';

	/** Option (not autoloaded) holding the WooCommerce version the "changed" warning was logged for. */
	public const WARNED_OPTION = 'dhyan_returns_withdrawal_api_warned';

	/** Orders listed per page. */
	public const PER_PAGE = 20;

	/**
	 * Controller class name.
	 *
	 * @var string
	 */
	private string $controller_class;

	/**
	 * Processor class name.
	 *
	 * @var string
	 */
	private string $processor_class;

	/**
	 * State of this instance, once computed.
	 *
	 * @var string|null
	 */
	private ?string $state = null;

	/**
	 * Constructor.
	 *
	 * @param string $controller_class WooCommerce's withdrawal controller class.
	 * @param string $processor_class  WooCommerce's withdrawal form processor class.
	 */
	public function __construct( string $controller_class = self::CONTROLLER_CLASS, string $processor_class = self::PROCESSOR_CLASS ) {
		$this->controller_class = $controller_class;
		$this->processor_class  = $processor_class;
	}

	/**
	 * The companion's state (a WithdrawalRules::STATE_* value), computed once
	 * per instance. Logs the "changed" warning once per WooCommerce version.
	 */
	public function state(): string {
		if ( null !== $this->state ) {
			return $this->state;
		}

		$controller = class_exists( $this->controller_class );
		$processor  = class_exists( $this->processor_class );
		$enabled    = false;
		if ( $controller && $processor && class_exists( 'Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			$enabled = (bool) \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( self::FEATURE_ID );
		}

		$this->state = WithdrawalRules::state(
			$controller,
			$processor,
			$processor ? self::constant( $this->processor_class, self::META_KEY_CONSTANT ) : null,
			$processor ? self::constant( $this->processor_class, self::META_VALUE_CONSTANT ) : null,
			$enabled
		);

		if ( WithdrawalRules::STATE_CHANGED === $this->state ) {
			self::warn_once();
		}

		return $this->state;
	}

	/**
	 * Whether the companion is shown (the feature exists as expected, on or off).
	 */
	public function is_shown(): bool {
		return WithdrawalRules::is_shown( $this->state() );
	}

	/**
	 * Whether WooCommerce marked the order as having a withdrawal request
	 * (always false when the companion is not shown).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function is_requested( \WC_Order $order ): bool {
		return $this->is_shown() && self::META_VALUE === $order->get_meta( self::META_KEY, true, 'edit' );
	}

	/**
	 * One page of orders with a WooCommerce withdrawal request, newest first.
	 *
	 * `wc_get_orders()` with `meta_key` / `meta_value`, which both order
	 * storages support: HPOS turns them into its meta query on its meta
	 * table, and the posts storage passes them to WP_Query. A `meta_query`
	 * argument would not do: the posts storage ignores it (WooCommerce 9.2+
	 * only reports "not supported") and would list every order.
	 *
	 * This is a meta query on purpose: WooCommerce keeps the withdrawal mark
	 * only as order meta, and the meta key is indexed in both storages
	 * (`meta_key` on the posts meta table, `meta_key_value` on HPOS's). It
	 * runs only on the merchant's withdrawal list, 20 orders per page, so the
	 * generic "slow query" coding-standard warning for meta arguments is
	 * expected here. Refunds are a separate order type and never returned.
	 *
	 * @param int $page     Page (1-based).
	 * @param int $per_page Orders per page.
	 * @return array{orders: \WC_Order[], total: int, pages: int}
	 */
	public function orders( int $page, int $per_page = self::PER_PAGE ): array {
		$empty = array(
			'orders' => array(),
			'total'  => 0,
			'pages'  => 0,
		);
		if ( ! $this->is_shown() ) {
			return $empty;
		}

		$result = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_keys( wc_get_order_statuses() ),
				'meta_key'     => self::META_KEY,
				'meta_value'   => self::META_VALUE,
				'meta_compare' => '=',
				'orderby'      => 'date',
				'order'        => 'DESC',
				'limit'        => max( 1, min( 100, $per_page ) ),
				'page'         => max( 1, $page ),
				'paginate'     => true,
				'return'       => 'objects',
			)
		);

		if ( ! is_object( $result ) || ! isset( $result->orders, $result->total, $result->max_num_pages ) || ! is_array( $result->orders ) ) {
			return $empty;
		}

		$orders = array();
		foreach ( $result->orders as $order ) {
			if ( $order instanceof \WC_Order ) {
				$orders[] = $order;
			}
		}

		return array(
			'orders' => $orders,
			'total'  => (int) $result->total,
			'pages'  => (int) $result->max_num_pages,
		);
	}

	/**
	 * WooCommerce → Settings → Advanced → Features, where the merchant turns
	 * the order withdrawal form on.
	 */
	public static function features_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features' );
	}

	/**
	 * A class constant's string value, private ones included (null when the
	 * constant does not exist or is not a string).
	 *
	 * @param string $class_name Class.
	 * @param string $name       Constant.
	 */
	private static function constant( string $class_name, string $name ): ?string {
		if ( ! class_exists( $class_name ) ) {
			return null;
		}

		try {
			$constant = new \ReflectionClassConstant( $class_name, $name );
		} catch ( \ReflectionException $e ) {
			return null;
		}

		$value = $constant->getValue();

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Log, once per WooCommerce version, that the withdrawal feature changed
	 * in a way the companion does not know (fixed text, no personal data).
	 */
	private static function warn_once(): void {
		$version = defined( 'WC_VERSION' ) ? (string) WC_VERSION : 'unknown';
		if ( get_option( self::WARNED_OPTION ) === $version ) {
			return;
		}

		update_option( self::WARNED_OPTION, $version, false );
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				'WooCommerce\'s order withdrawal feature changed in this WooCommerce version, so the withdrawal requests list is hidden until Dhyan Returns supports it.',
				array( 'source' => 'dhyan-returns' )
			);
		}
	}
}
