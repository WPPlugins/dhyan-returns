<?php
/**
 * Registers the plugin's WooCommerce emails and queues them from the plugin's actions.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Wiring of the `Email\` namespace (09 §3, §5):
 *
 * - `woocommerce_email_classes`: adds the nine `WC_Email` classes (keys
 *   `Dhyan_Returns_…`, IDs `dhyan_returns_…`). The class files load only in
 *   that callback or later, when `WC_Email` exists.
 * - The plugin's actions only queue IDs on the shared `Dispatcher`; the
 *   emails are sent after the response (`shutdown`):
 *   `dhyan_returns_request_created` → received (customer) + new request
 *   (merchant); `dhyan_returns_status_changed` → approved / rejected /
 *   cancelled / completed; `dhyan_returns_refund_created` → refund issued;
 *   `dhyan_returns_credit_issued` → store credit (the code is read from the
 *   coupon inside the email).
 * - `woocommerce_locate_core_template`: WooCommerce's email settings screen
 *   shows and copies the real override path
 *   `yourtheme/woocommerce/dhyan-returns/emails/…`.
 * - `woocommerce_prepare_email_for_preview` (WooCommerce 9.6+): fills the
 *   previews with fake data. On 9.5 the filter never runs.
 * - The "Return items" link in WooCommerce's Completed-order email
 *   (`CompletedOrderLink`).
 */
final class Emails {

	/**
	 * The email being rendered (null outside AbstractEmail::render()).
	 *
	 * @var AbstractEmail|null
	 */
	private static ?AbstractEmail $rendering = null;

	/**
	 * Theme override directory (same as the portal templates).
	 */
	public const TEMPLATE_PATH = 'woocommerce/dhyan-returns/';

	/**
	 * Prefix of the template names WooCommerce holds for these emails.
	 */
	public const TEMPLATE_PREFIX = 'dhyan-returns/';

	/**
	 * Email group on WooCommerce → Settings → Emails (WooCommerce 10.3+).
	 */
	public const GROUP = 'dhyan-returns';

	/**
	 * Mailer keys => classes (the `::class` constants load nothing).
	 */
	public const CLASSES = array(
		'Dhyan_Returns_Customer_Request_Received'  => CustomerRequestReceived::class,
		'Dhyan_Returns_Customer_Request_Approved'  => CustomerRequestApproved::class,
		'Dhyan_Returns_Customer_Request_Rejected'  => CustomerRequestRejected::class,
		'Dhyan_Returns_Customer_Refund_Issued'     => CustomerRefundIssued::class,
		'Dhyan_Returns_Customer_Store_Credit'      => CustomerStoreCredit::class,
		'Dhyan_Returns_Customer_Request_Completed' => CustomerRequestCompleted::class,
		'Dhyan_Returns_Customer_Request_Cancelled' => CustomerRequestCancelled::class,
		'Dhyan_Returns_Customer_Access_Link'       => CustomerAccessLink::class,
		'Dhyan_Returns_New_Request'                => AdminNewRequest::class,
	);

	/**
	 * Email IDs (their settings live in `woocommerce_<id>_settings`).
	 */
	public const IDS = array(
		'dhyan_returns_customer_request_received',
		'dhyan_returns_customer_request_approved',
		'dhyan_returns_customer_request_rejected',
		'dhyan_returns_customer_refund_issued',
		'dhyan_returns_customer_store_credit',
		'dhyan_returns_customer_request_completed',
		'dhyan_returns_customer_request_cancelled',
		'dhyan_returns_customer_access_link',
		'dhyan_returns_new_request',
	);

	/**
	 * Email type (Triggers) => mailer key.
	 */
	private const BY_TYPE = array(
		Triggers::RECEIVED    => 'Dhyan_Returns_Customer_Request_Received',
		Triggers::NEW_REQUEST => 'Dhyan_Returns_New_Request',
		Triggers::APPROVED    => 'Dhyan_Returns_Customer_Request_Approved',
		Triggers::REJECTED    => 'Dhyan_Returns_Customer_Request_Rejected',
		Triggers::CANCELLED   => 'Dhyan_Returns_Customer_Request_Cancelled',
		Triggers::COMPLETED   => 'Dhyan_Returns_Customer_Request_Completed',
		Triggers::REFUND      => 'Dhyan_Returns_Customer_Refund_Issued',
		Triggers::CREDIT      => 'Dhyan_Returns_Customer_Store_Credit',
	);

	/**
	 * Whether init() ran.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * The page load's email queue.
	 *
	 * @var Dispatcher|null
	 */
	private static ?Dispatcher $dispatcher = null;

	/**
	 * Hook everything (from Plugin::boot(), after the requirements gate).
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		add_filter( 'woocommerce_email_classes', array( self::class, 'register' ) );
		add_filter( 'woocommerce_locate_core_template', array( self::class, 'locate_core_template' ), 10, 4 );
		add_filter( 'woocommerce_email_groups', array( self::class, 'groups' ) );
		add_filter( 'woocommerce_prepare_email_for_preview', array( self::class, 'prepare_preview' ) );

		add_action( 'dhyan_returns_request_created', array( self::class, 'on_request_created' ), 10, 2 );
		add_action( 'dhyan_returns_status_changed', array( self::class, 'on_status_changed' ), 10, 4 );
		add_action( 'dhyan_returns_refund_created', array( self::class, 'on_refund_created' ), 10, 2 );
		add_action( 'dhyan_returns_credit_issued', array( self::class, 'on_credit_issued' ), 10, 2 );

		CompletedOrderLink::init();
	}

	/**
	 * The shared queue.
	 */
	public static function dispatcher(): Dispatcher {
		if ( null === self::$dispatcher ) {
			self::$dispatcher = new Dispatcher();
		}

		return self::$dispatcher;
	}

	/**
	 * Add the email classes to WooCommerce's mailer.
	 *
	 * @param mixed $emails Emails by key.
	 * @return array<string, mixed>
	 */
	public static function register( $emails ): array {
		$emails = is_array( $emails ) ? $emails : array();

		/*
		 * WooCommerce builds every email object on every wp-admin page
		 * (`WooCommerce::register_wp_admin_settings()` on `admin_init`), and each
		 * object reads its `woocommerce_<id>_settings` option, which is not
		 * autoloaded and usually not saved. Read the nine in one query, as
		 * WooCommerce 10+ does for its own emails (M13-lite: 9 → 1 query per
		 * admin page; WordPress 6.4+).
		 */
		wp_prime_option_caches( self::option_names() );

		foreach ( self::CLASSES as $key => $class ) {
			if ( ! isset( $emails[ $key ] ) ) {
				$emails[ $key ] = new $class();
			}
		}

		return $emails;
	}

	/**
	 * Names of the options WooCommerce stores these emails' settings in.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array_map(
			static function ( string $id ): string {
				return 'woocommerce_' . $id . '_settings';
			},
			self::IDS
		);
	}

	/**
	 * The plugin's file for a template name WooCommerce holds for one of
	 * these emails ("dhyan-returns/emails/x.php" → templates/emails/x.php), so
	 * the email settings screen can show and copy it.
	 *
	 * @param mixed $core_file     Located file.
	 * @param mixed $template      Template name.
	 * @param mixed $template_base Template base.
	 * @param mixed $email_id      Email ID.
	 * @return mixed
	 */
	public static function locate_core_template( $core_file, $template = '', $template_base = '', $email_id = '' ) {
		if ( ! is_string( $template ) || ! in_array( $email_id, self::IDS, true ) || 0 !== strpos( $template, self::TEMPLATE_PREFIX ) ) {
			return $core_file;
		}

		return DHYAN_RETURNS_PATH . 'templates/' . self::template_name( $template );
	}

	/**
	 * Template name relative to the plugin's templates directory.
	 *
	 * @param string $template Name held by WooCommerce ("dhyan-returns/emails/x.php").
	 */
	public static function template_name( string $template ): string {
		return 0 === strpos( $template, self::TEMPLATE_PREFIX ) ? substr( $template, strlen( self::TEMPLATE_PREFIX ) ) : $template;
	}

	/**
	 * Print an email template part (`templates/emails/<name>`, overridable at
	 * `yourtheme/woocommerce/dhyan-returns/emails/<name>`). Never pass a
	 * token, a coupon code or an email address: the arguments reach
	 * WooCommerce's template hooks.
	 *
	 * The item parts (`parts/request-items.php`, HTML and plain) also get
	 * `request_id`, `email_id` and `plain_text` of the email being rendered
	 * (since 1.1.0, for `dhyan_returns_email_request_details`; request ID 0 in
	 * previews), so theme overrides of the email templates need no change.
	 *
	 * @param string               $name Part, for example "parts/greeting.php" or "plain/parts/greeting.php".
	 * @param array<string, mixed> $args Prepared values.
	 */
	public static function part( string $name, array $args ): void {
		if ( 'parts/request-items.php' === $name || 'plain/parts/request-items.php' === $name ) {
			$email   = self::$rendering;
			$request = $email instanceof RequestEmail && ! $email->is_preview() ? $email->get_request() : null;
			$args   += array(
				'request_id' => null === $request ? 0 : $request->get_id(),
				'email_id'   => $email instanceof AbstractEmail ? (string) $email->id : '',
				'plain_text' => 'plain/parts/request-items.php' === $name,
			);
		}

		wc_get_template( 'emails/' . $name, $args, self::TEMPLATE_PATH, DHYAN_RETURNS_PATH . 'templates/' );
	}

	/**
	 * Remember the email being rendered (AbstractEmail::render()), so part()
	 * can pass its request and ID to the item parts.
	 *
	 * @param AbstractEmail|null $email Email, or null when done.
	 * @return AbstractEmail|null The email rendered before (restore it afterwards).
	 */
	public static function rendering( ?AbstractEmail $email ): ?AbstractEmail {
		$previous        = self::$rendering;
		self::$rendering = $email;

		return $previous;
	}

	/**
	 * Group title on WooCommerce → Settings → Emails.
	 *
	 * @param mixed $groups Groups.
	 * @return mixed
	 */
	public static function groups( $groups ) {
		if ( is_array( $groups ) ) {
			$groups[ self::GROUP ] = __( 'Returns', 'dhyan-returns' );
		}

		return $groups;
	}

	/**
	 * Fill a preview of one of these emails with fake data.
	 *
	 * @param mixed $email Email being previewed.
	 * @return mixed
	 */
	public static function prepare_preview( $email ) {
		if ( $email instanceof AbstractEmail ) {
			$email->prepare_preview();
		}

		return $email;
	}

	/**
	 * A request was submitted.
	 *
	 * @param mixed $request_id Request ID.
	 * @param mixed $order_id   Order ID (unused: the email reads the request).
	 */
	public static function on_request_created( $request_id, $order_id = 0 ): void {
		unset( $order_id );
		$request = ( new \DhyanSoftware\Returns\Persistence\RequestRepository() )->find_by_id( (int) $request_id );
		foreach ( Triggers::for_created( null === $request ? '' : $request->get_source() ) as $type ) {
			self::queue( $type, (int) $request_id );
		}
	}

	/**
	 * A request changed status.
	 *
	 * @param mixed $request_id Request ID.
	 * @param mixed $from       Previous status.
	 * @param mixed $to         New status.
	 * @param mixed $actor      Actor.
	 */
	public static function on_status_changed( $request_id, $from = '', $to = '', $actor = '' ): void {
		unset( $from, $actor );
		$type = Triggers::for_status( is_string( $to ) ? $to : '' );
		if ( null !== $type ) {
			self::queue( $type, (int) $request_id );
		}
	}

	/**
	 * A refund was recorded.
	 *
	 * @param mixed $request_id Request ID.
	 * @param mixed $refund_id  WooCommerce refund ID.
	 */
	public static function on_refund_created( $request_id, $refund_id = 0 ): void {
		self::queue( Triggers::REFUND, (int) $request_id, (int) $refund_id );
	}

	/**
	 * A store credit coupon was recorded.
	 *
	 * @param mixed $request_id Request ID.
	 * @param mixed $coupon_id  WooCommerce coupon ID.
	 */
	public static function on_credit_issued( $request_id, $coupon_id = 0 ): void {
		self::queue( Triggers::CREDIT, (int) $request_id, (int) $coupon_id );
	}

	/**
	 * Queue one email about a request (IDs only).
	 *
	 * @param string $type       Email type.
	 * @param int    $request_id Request ID.
	 * @param int    $related_id Refund or coupon ID.
	 */
	public static function queue( string $type, int $request_id, int $related_id = 0 ): bool {
		if ( $request_id < 1 || ! isset( self::BY_TYPE[ $type ] ) ) {
			return false;
		}

		$key = self::BY_TYPE[ $type ];

		return self::dispatcher()->queue(
			Triggers::key( $type, $request_id ),
			static function () use ( $key, $request_id, $related_id ): bool {
				$email = self::email( $key );

				return $email instanceof RequestEmail && $email->trigger( $request_id, $related_id );
			}
		);
	}

	/**
	 * One of the plugin's emails from WooCommerce's mailer.
	 *
	 * @param string $key Mailer key (see CLASSES).
	 */
	public static function email( string $key ): ?AbstractEmail {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}

		$emails = WC()->mailer()->get_emails();
		$email  = $emails[ $key ] ?? null;

		return $email instanceof AbstractEmail ? $email : null;
	}

	/**
	 * Apostrophes for a plain-text email: every `'`, raw or as `esc_html()`
	 * writes it (`&#039;`), becomes `&#8217;`. WooCommerce builds the
	 * plain-text message with `WC_Email::$plain_search`, which turns
	 * `&#8217;` back into `'` but deletes `&#039;` as an unknown entity (so
	 * "don't" arrived as "dont"). `esc_html()` keeps `&#8217;` as it is, so
	 * this can run on text before it is escaped or on a rendered plain-text
	 * template. Nothing else changes: other characters, tags and `&#038;`
	 * in links stay as they are.
	 *
	 * @param string $text Text, or an already escaped plain-text body.
	 */
	public static function keep_apostrophes( string $text ): string {
		return (string) preg_replace( '/\'|&#0*39;/', '&#8217;', $text );
	}

	/**
	 * Fixed warning in the WooCommerce log (source dhyan-returns); never PII.
	 *
	 * @param string $message Fixed text.
	 */
	public static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'dhyan-returns' ) );
		}
	}
}
