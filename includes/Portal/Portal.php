<?php
/**
 * Storefront wiring of the customer portal.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the My Account endpoint, menu item and order actions, the
 * `[dhyan_returns_portal]` shortcode, the admin-post handlers, the portal
 * stylesheet and the no-cache headers.
 *
 * Cost on other pages: the callbacks below only compare query vars and the
 * already loaded post; they run no query (planning doc 09 §10). Order lookups
 * happen only on the returns endpoint, the guest portal page, the My Account
 * orders list and the view-order page.
 */
final class Portal {

	/**
	 * Temporary autoloaded flag: rewrite rules must be flushed on the next request.
	 * It exists only between activation and that request, and is read through
	 * the already loaded autoloaded options (no query).
	 */
	public const FLUSH_FLAG = 'dhyan_returns_flush_rewrite';

	/**
	 * Non-autoloaded marker: the plugin version whose missing endpoint rule was
	 * already repaired once (stops a repeated flush when another plugin keeps
	 * removing the rule).
	 */
	public const REPAIR_MARKER = 'dhyan_returns_rewrite_repaired';

	public const STYLE_HANDLE = 'dhyan-returns-portal';

	/**
	 * Views of this request (one instance, so per-order results are shared).
	 *
	 * @var Views|null
	 */
	private static ?Views $views = null;

	/**
	 * Memo of Views::is_offered() per order ID for this request.
	 *
	 * @var array<int, bool>
	 */
	private static array $offered = array();

	/**
	 * Whether the guest portal (shortcode or block) was rendered in this request.
	 *
	 * @var bool
	 */
	private static bool $rendered = false;

	/**
	 * Hooked from Plugin::boot() after the requirements check.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_get_query_vars', array( self::class, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( self::class, 'add_menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . Pages::ENDPOINT . '_title', array( self::class, 'endpoint_title' ) );
		add_action( 'woocommerce_account_' . Pages::ENDPOINT . '_endpoint', array( self::class, 'render_endpoint' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( self::class, 'add_order_action' ), 10, 2 );
		add_action( 'woocommerce_view_order', array( self::class, 'render_view_order_link' ), 20 );
		add_shortcode( Pages::SHORTCODE, array( self::class, 'render_shortcode' ) );
		add_action( 'template_redirect', array( self::class, 'send_headers' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'init', array( self::class, 'maybe_flush_rewrite_rules' ), 99 );
		add_action( 'admin_init', array( self::class, 'maybe_repair_rewrite_rules' ) );

		Handlers::register();
		// The portal block (M16): the same render path as the shortcode.
		add_action( 'init', array( PortalBlock::class, 'register' ) );
		// Each content pass may show the portal once (before blocks at 9 and shortcodes at 11).
		add_filter( 'the_content', array( self::class, 'start_content_pass' ), 0 );
		// The customer's download of a return label / instructions file (M15; POST, logged in and guests).
		\DhyanSoftware\Returns\Files\LabelDownload::register_portal();
		// The final-sale notice before buying (M15; off unless the merchant turns it on).
		FinalSaleNotice::register();
	}

	/**
	 * Called on activation: flush the rewrite rules on the next request, once
	 * the endpoint is registered (it is not during the activation request).
	 */
	public static function schedule_flush(): void {
		update_option( self::FLUSH_FLAG, 1, true );
	}

	/**
	 * Filter `woocommerce_get_query_vars`: add the `returns` endpoint.
	 *
	 * @param mixed $vars Query vars (key => slug).
	 * @return array<string, string>
	 */
	public static function add_query_var( $vars ): array {
		$vars = is_array( $vars ) ? $vars : array();

		$vars[ Pages::ENDPOINT ] = Pages::ENDPOINT;

		return $vars;
	}

	/**
	 * Filter `woocommerce_account_menu_items`: "Returns" before "Log out".
	 *
	 * @param mixed $items Menu items (endpoint => label).
	 * @return array<string, string>
	 */
	public static function add_menu_item( $items ): array {
		$items = is_array( $items ) ? $items : array();
		$label = __( 'Returns', 'dhyan-returns' );
		$menu  = array();

		foreach ( $items as $endpoint => $item_label ) {
			if ( 'customer-logout' === $endpoint ) {
				$menu[ Pages::ENDPOINT ] = $label;
			}
			$menu[ (string) $endpoint ] = (string) $item_label;
		}

		if ( ! isset( $menu[ Pages::ENDPOINT ] ) ) {
			$menu[ Pages::ENDPOINT ] = $label;
		}

		return $menu;
	}

	/**
	 * Filter `woocommerce_endpoint_returns_title`.
	 *
	 * The title is replaced, whatever it was.
	 */
	public static function endpoint_title(): string {
		return __( 'Returns', 'dhyan-returns' );
	}

	/**
	 * Action `woocommerce_account_returns_endpoint`.
	 *
	 * @param mixed $value Endpoint value.
	 */
	public static function render_endpoint( $value = '' ): void {
		self::mark_uncacheable();
		self::views()->account( is_string( $value ) ? $value : '' );
	}

	/**
	 * Shortcode `[dhyan_returns_portal]` (no attributes).
	 */
	public static function render_shortcode(): string {
		return self::render_portal();
	}

	/**
	 * The guest portal: the shortcode and the `dhyan-returns/portal` block
	 * (M16) both render through here, so their output is the same.
	 *
	 * - Once per content: when a page's content holds the block and the
	 *   shortcode (or either twice), the first one in the content shows the
	 *   portal and the others render nothing (two portals would repeat form
	 *   IDs and nonces). Every `the_content` pass starts afresh
	 *   (start_content_pass()), because plugins often run the content once
	 *   for a description before the visible pass, which must still show it.
	 * - The page is marked uncacheable (the `NoCache` constants), the stylesheet is
	 *   enqueued, and when no output was sent yet (a block in a block-theme
	 *   template renders before the page starts) the no-cache and
	 *   `Referrer-Policy: no-referrer` headers are sent here too. Pages whose
	 *   content holds the portal already got them at `template_redirect`.
	 */
	public static function render_portal(): string {
		if ( self::$rendered ) {
			return '';
		}
		self::$rendered = true;

		self::mark_uncacheable();
		self::send_portal_headers();
		self::enqueue_style();

		return self::views()->shortcode();
	}

	/**
	 * Filter `woocommerce_my_account_my_orders_actions`: "Return items".
	 *
	 * @param mixed $actions Actions.
	 * @param mixed $order   Order.
	 * @return array<string, mixed>
	 */
	public static function add_order_action( $actions, $order ): array {
		$actions = is_array( $actions ) ? $actions : array();

		if ( $order instanceof \WC_Order && self::is_offered( $order ) ) {
			$actions['dhyan-returns'] = array(
				'url'        => Pages::account_url( (string) $order->get_id() ),
				'name'       => __( 'Return items', 'dhyan-returns' ),
				/* translators: %s: order number. */
				'aria-label' => sprintf( __( 'Return items from order %s', 'dhyan-returns' ), $order->get_order_number() ),
			);
		}

		return $actions;
	}

	/**
	 * Action `woocommerce_view_order`: link on the view-order page.
	 *
	 * @param mixed $order_id Order ID.
	 */
	public static function render_view_order_link( $order_id ): void {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order || ! self::is_offered( $order ) ) {
			return;
		}

		echo '<p class="dhyan-returns-order-link"><a class="woocommerce-button button wp-element-button" href="' . esc_url( Pages::account_url( (string) $order->get_id() ) ) . '">' . esc_html__( 'Return items', 'dhyan-returns' ) . '</a></p>';
	}

	/**
	 * Action `template_redirect`: no caching on portal pages, and no Referer
	 * leak of a token in the URL (`Referrer-Policy: no-referrer` on every
	 * portal page, so it never depends on reading the query string).
	 */
	public static function send_headers(): void {
		if ( ! Pages::is_portal_request() ) {
			return;
		}

		self::mark_uncacheable();
		self::send_portal_headers();
	}

	/**
	 * The no-cache and no-referrer headers, unless output has started
	 * (`NoCache`: WordPress's no-cache headers plus `no-store, private`).
	 */
	private static function send_portal_headers(): void {
		if ( headers_sent() ) {
			return;
		}

		NoCache::send_headers();
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Action `wp_enqueue_scripts`: the stylesheet, only on portal pages.
	 */
	public static function enqueue_assets(): void {
		if ( Pages::is_portal_request() ) {
			self::enqueue_style();
		}
	}

	/**
	 * Action `init` (late): flush once after activation.
	 */
	public static function maybe_flush_rewrite_rules(): void {
		$options = wp_load_alloptions();
		if ( ! isset( $options[ self::FLUSH_FLAG ] ) ) {
			return;
		}

		delete_option( self::FLUSH_FLAG );
		flush_rewrite_rules( false );
	}

	/**
	 * Action `admin_init`: after an update that adds the endpoint (no
	 * activation hook runs on updates), flush once if its rule is missing.
	 */
	public static function maybe_repair_rewrite_rules(): void {
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || array() === $rules || self::has_endpoint_rule( $rules ) ) {
			return;
		}

		if ( DHYAN_RETURNS_VERSION === get_option( self::REPAIR_MARKER ) ) {
			return;
		}

		update_option( self::REPAIR_MARKER, DHYAN_RETURNS_VERSION, false );
		flush_rewrite_rules( false );
	}

	/**
	 * Whether the rewrite rules contain the endpoint.
	 *
	 * @param array<int|string, mixed> $rules Rewrite rules.
	 */
	public static function has_endpoint_rule( array $rules ): bool {
		$needle = '/' . Pages::ENDPOINT . '(/(.*))?/?$';

		foreach ( array_keys( $rules ) as $pattern ) {
			if ( false !== strpos( (string) $pattern, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether "Return items" is offered for an order (memoised per request).
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function is_offered( \WC_Order $order ): bool {
		$id = (int) $order->get_id();
		if ( ! isset( self::$offered[ $id ] ) ) {
			self::$offered[ $id ] = self::views()->is_offered( $order );
		}

		return self::$offered[ $id ];
	}

	/**
	 * Forget memoised results (tests, or after a request was created).
	 */
	public static function reset(): void {
		self::$views    = null;
		self::$offered  = array();
		self::$rendered = false;
	}

	/**
	 * Filter `the_content` (priority 0): the portal may show once in this pass.
	 *
	 * @param mixed $content Content.
	 * @return mixed The content, unchanged.
	 */
	public static function start_content_pass( $content ) {
		self::$rendered = false;

		return $content;
	}

	/**
	 * Enqueue the stylesheet.
	 */
	private static function enqueue_style(): void {
		wp_enqueue_style( self::STYLE_HANDLE, self::style_url(), array(), DHYAN_RETURNS_VERSION );
	}

	/**
	 * URL of the portal stylesheet (also the block's editor style).
	 */
	public static function style_url(): string {
		return DHYAN_RETURNS_URL . 'assets/css/portal.css';
	}

	/**
	 * Tell page caches not to store this page (it contains nonces and order
	 * data): `DONOTCACHEPAGE`, `DONOTCACHEOBJECT` and `DONOTCACHEDB` (`NoCache`).
	 */
	private static function mark_uncacheable(): void {
		NoCache::define_constants();
	}

	/**
	 * Shared views.
	 */
	private static function views(): Views {
		if ( null === self::$views ) {
			self::$views = new Views();
		}

		return self::$views;
	}
}
