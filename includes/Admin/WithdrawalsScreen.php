<?php
/**
 * WooCommerce → Returns → Withdrawal requests (M10).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Eligibility\EligibilityService;
use DhyanSoftware\Returns\Integrations\CoreWithdrawal;
use DhyanSoftware\Returns\Integrations\WithdrawalRules;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Portal\Labels;
use DhyanSoftware\Returns\Requests\ActionError;

defined( 'ABSPATH' ) || exit;

/**
 * The withdrawal companion's two views on the Returns page, server-rendered
 * like the rest of the admin (no JavaScript):
 *
 * - `&view=withdrawals`: the orders where the customer used WooCommerce's
 *   own order withdrawal form, newest first, each with the request it was
 *   recorded as or a "Record" link;
 * - `&view=withdrawals&order=<id>`: the form that records one as a
 *   `withdrawal` request (items, outcome, the date the merchant was
 *   informed). It posts to WithdrawalHandler.
 *
 * Both are shown only while `CoreWithdrawal::is_shown()` (WooCommerce has
 * the feature as expected, turned on or off); otherwise the view redirects
 * to the returns list. ReturnsPage checks the capability before either view
 * loads or prints. GET values are read through ReturnsPage::get_string()
 * (the page's one `$_GET` reader) and allow-listed here; a query string with
 * anything else redirects to the canonical URL.
 */
final class WithdrawalsScreen {

	public const VIEW = 'withdrawals';

	/**
	 * WooCommerce's withdrawal feature.
	 *
	 * @var CoreWithdrawal
	 */
	private CoreWithdrawal $core;

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Eligibility (quantities still left in the order).
	 *
	 * @var EligibilityService
	 */
	private EligibilityService $eligibility;

	/**
	 * Constructor.
	 *
	 * @param CoreWithdrawal|null     $core        WooCommerce's withdrawal feature.
	 * @param RequestRepository|null  $requests    Request storage.
	 * @param EligibilityService|null $eligibility Eligibility.
	 */
	public function __construct( ?CoreWithdrawal $core = null, ?RequestRepository $requests = null, ?EligibilityService $eligibility = null ) {
		$this->core        = $core ?? new CoreWithdrawal();
		$this->requests    = $requests ?? new RequestRepository();
		$this->eligibility = $eligibility ?? new EligibilityService();
	}

	/**
	 * Whether the current page load asks for this view.
	 */
	public static function requested(): bool {
		return self::VIEW === ReturnsPage::get_string( 'view' );
	}

	/**
	 * The list URL.
	 *
	 * @param array<string, string> $args More query arguments.
	 */
	public static function list_url( array $args = array() ): string {
		return ReturnsPage::url( array_merge( array( 'view' => self::VIEW ), $args ) );
	}

	/**
	 * The URL of the form that records an order's withdrawal request.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function form_url( int $order_id ): string {
		return self::list_url( array( 'order' => (string) $order_id ) );
	}

	/**
	 * The canonical query of this view for the sent values, or null when the
	 * companion is not shown. Only allow-listed values survive: `view`, an
	 * `order` ID, `paged` above 1 (list only), a notice code, and field error
	 * codes (form only).
	 *
	 * @param array<string, string> $sent Sent values (sanitized strings).
	 * @return array<string, string>|null
	 */
	public function canonical( array $sent ): ?array {
		if ( ! $this->core->is_shown() ) {
			return null;
		}

		$canonical = array( 'view' => self::VIEW );
		$order_id  = self::positive_int( $sent['order'] ?? '' );
		if ( $order_id > 0 ) {
			$canonical['order'] = (string) $order_id;
		} else {
			$page = self::positive_int( $sent['paged'] ?? '' );
			if ( $page > 1 ) {
				$canonical['paged'] = (string) $page;
			}
		}

		$notice = Notices::parse( $sent[ Notices::QUERY_ARG ] ?? '' );
		if ( '' !== $notice ) {
			$canonical[ Notices::QUERY_ARG ] = $notice;
		}

		$errors = (string) ( $sent[ Notices::ERRORS_QUERY_ARG ] ?? '' );
		if ( $order_id > 0 && '' !== $errors && 1 === preg_match( '/^[a-z0-9_.,]{1,2000}\z/', $errors ) ) {
			$canonical[ Notices::ERRORS_QUERY_ARG ] = $errors;
		}

		return $canonical;
	}

	/**
	 * Before output: redirect away when the companion is hidden, to the
	 * canonical URL when the query holds anything else, and to the last page
	 * when `paged` is past it.
	 */
	public function load(): void {
		$sent = array();
		foreach ( array( 'view', 'order', 'paged', Notices::QUERY_ARG, Notices::ERRORS_QUERY_ARG ) as $key ) {
			$sent[ $key ] = ReturnsPage::get_string( $key );
		}

		$canonical = $this->canonical( $sent );
		if ( null === $canonical ) {
			wp_safe_redirect( ReturnsPage::url() );
			exit;
		}
		if ( ! ReturnsPage::same_query( ReturnsPage::raw_query(), $canonical ) ) {
			wp_safe_redirect( ReturnsPage::url( $canonical ) );
			exit;
		}

		if ( ! isset( $canonical['order'] ) && isset( $canonical['paged'] ) ) {
			$result = $this->core->orders( (int) $canonical['paged'] );
			if ( array() === $result['orders'] && (int) $canonical['paged'] > max( 1, $result['pages'] ) ) {
				wp_safe_redirect( self::list_url( $result['pages'] > 1 ? array( 'paged' => (string) $result['pages'] ) : array() ) );
				exit;
			}
		}
	}

	/**
	 * Print the list or the form.
	 */
	public function render(): void {
		$notice   = ReturnsPage::get_string( Notices::QUERY_ARG );
		$order_id = self::positive_int( ReturnsPage::get_string( 'order' ) );
		if ( $order_id > 0 ) {
			RequestScreen::include_template( $this->form_view( $order_id, $notice, ReturnsPage::get_string( Notices::ERRORS_QUERY_ARG ) ), 'withdrawal' );
			return;
		}

		RequestScreen::include_template( $this->list_view( max( 1, self::positive_int( ReturnsPage::get_string( 'paged' ) ) ), $notice ), 'withdrawals' );
	}

	/**
	 * Values of the list view (text only; no customer email).
	 *
	 * @param int    $page       Page (1-based).
	 * @param string $raw_notice Notice code from the URL (allow-listed here).
	 * @return array<string, mixed>
	 */
	public function list_view( int $page, string $raw_notice = '' ): array {
		$result    = $this->core->orders( $page );
		$order_ids = array();
		foreach ( $result['orders'] as $order ) {
			$order_ids[] = (int) $order->get_id();
		}
		$recorded = $this->requests->find_withdrawals_by_order_ids( $order_ids );

		$rows = array();
		foreach ( $result['orders'] as $order ) {
			$request = $recorded[ (int) $order->get_id() ] ?? null;
			$rows[]  = self::order_values( $order ) + array(
				'record_url' => null === $request ? self::form_url( (int) $order->get_id() ) : '',
				'request'    => null === $request ? null : self::request_values( $request ),
			);
		}

		return array(
			'shown'        => $this->core->is_shown(),
			'enabled'      => WithdrawalRules::STATE_ENABLED === $this->core->state(),
			'features_url' => CoreWithdrawal::features_url(),
			'returns_url'  => ReturnsPage::url(),
			'notice'       => Notices::parse( $raw_notice ),
			'rows'         => $rows,
			'total'        => $result['total'],
			'page'         => max( 1, $page ),
			'pages'        => $result['pages'],
			'page_url'     => self::list_url() . '&paged=%#%',
		);
	}

	/**
	 * Values of the form that records one order's withdrawal request.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $raw_notice Notice code from the URL (allow-listed here).
	 * @param string $raw_errors Field errors from the URL (allow-listed here).
	 * @return array<string, mixed>
	 */
	public function form_view( int $order_id, string $raw_notice = '', string $raw_errors = '' ): array {
		$view = array(
			'list_url' => self::list_url(),
			'notice'   => Notices::parse( $raw_notice ),
			'order'    => null,
			'missing'  => false,
			'request'  => null,
			'form'     => null,
			'summary'  => array(),
		);

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			$view['missing'] = true;
			return $view;
		}

		$view['order'] = self::order_values( $order ) + array(
			'email' => (string) $order->get_billing_email(),
		);

		if ( ! $this->core->is_requested( $order ) ) {
			$view['missing'] = true;
			return $view;
		}

		$recorded = $this->requests->find_withdrawals_by_order_ids( array( $order_id ) );
		if ( isset( $recorded[ $order_id ] ) ) {
			$view['request'] = self::request_values( $recorded[ $order_id ] );
			return $view;
		}

		$result   = $this->eligibility->evaluate( $order, RequestType::WITHDRAWAL );
		$lines    = array();
		$item_ids = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$item_id     = (int) $item_id;
			$eligibility = $result->get_item( $item_id );
			$max         = null !== $eligibility && $eligibility->is_eligible() ? $result->get_returnable_qty( $item_id ) : 0;
			$item_ids[]  = $item_id;
			$lines[]     = array(
				'item_id' => $item_id,
				'name'    => (string) $item->get_name(),
				'ordered' => (int) $item->get_quantity(),
				'max'     => $max,
				'value'   => $max,
				'error'   => '',
			);
		}

		$timezone = wp_timezone();
		$created  = $order->get_date_created();
		$today    = new DateTimeImmutable( 'now', $timezone );

		$resolutions = array();
		foreach ( Resolution::all() as $resolution ) {
			$resolutions[ $resolution ] = Labels::resolution( $resolution );
		}

		$form = array(
			'action_url'       => admin_url( 'admin-post.php' ),
			'action'           => WithdrawalHandler::ACTION,
			'nonce_action'     => WithdrawalHandler::nonce_action( $order_id ),
			'order_id'         => $order_id,
			'lines'            => $lines,
			'informed'         => $today->format( 'Y-m-d' ),
			'informed_min'     => null === $created ? '' : ( new DateTimeImmutable( '@' . $created->getTimestamp() ) )->setTimezone( $timezone )->format( 'Y-m-d' ),
			'informed_max'     => $today->format( 'Y-m-d' ),
			'informed_error'   => '',
			'resolutions'      => $resolutions,
			'resolution'       => Resolution::REFUND,
			'resolution_error' => '',
			'has_lines'        => array() !== array_filter( array_column( $lines, 'max' ) ),
		);

		$summary = array();
		foreach ( Notices::decode_errors( $raw_errors, $item_ids ) as $error ) {
			$text = Texts::error( $error['code'] );
			$href = '';
			if ( $error['item_id'] > 0 ) {
				foreach ( $form['lines'] as $index => $line ) {
					if ( $line['item_id'] === $error['item_id'] ) {
						$form['lines'][ $index ]['error'] = $text;
						$href                             = '#dhyan-returns-withdrawal-qty-' . $error['item_id'];
					}
				}
			} elseif ( ActionError::INFORMED_DATE_INVALID === $error['code'] ) {
				$form['informed_error'] = $text;
				$href                   = '#dhyan-returns-withdrawal-informed';
			} elseif ( ActionError::RESOLUTION_INVALID === $error['code'] ) {
				$form['resolution_error'] = $text;
				$href                     = '#dhyan-returns-withdrawal-resolution';
			}
			$summary[] = array(
				'text' => $text,
				'href' => $href,
			);
		}

		$view['form']    = $form;
		$view['summary'] = $summary;

		return $view;
	}

	/**
	 * An order as text values: number, edit link, date placed, status,
	 * customer (account display name or "Guest"; no email here).
	 *
	 * @param \WC_Order $order Order.
	 * @return array{id: int, number: string, url: string, date: string, datetime: string, status: string, customer: string}
	 */
	private static function order_values( \WC_Order $order ): array {
		$created  = $order->get_date_created();
		$customer = (int) $order->get_customer_id();
		$user     = $customer > 0 ? get_userdata( $customer ) : false;

		return array(
			'id'       => (int) $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'url'      => (string) $order->get_edit_order_url(),
			'date'     => null === $created ? '' : Texts::date_time( new DateTimeImmutable( '@' . $created->getTimestamp() ) ),
			'datetime' => null === $created ? '' : gmdate( DATE_ATOM, $created->getTimestamp() ),
			'status'   => (string) wc_get_order_status_name( $order->get_status() ),
			'customer' => $user instanceof \WP_User ? (string) $user->display_name : ( $customer > 0 ? __( 'Account deleted', 'dhyan-returns' ) : __( 'Guest', 'dhyan-returns' ) ),
		);
	}

	/**
	 * The request an order's withdrawal was recorded as.
	 *
	 * @param ReturnRequest $request Request.
	 * @return array{number: string, url: string, status: string, status_text: string}
	 */
	private static function request_values( ReturnRequest $request ): array {
		return array(
			'number'      => $request->get_number(),
			'url'         => ReturnsPage::url( array( 'request' => (string) $request->get_id() ) ),
			'status'      => $request->get_status(),
			'status_text' => Labels::status( $request->get_status() ),
		);
	}

	/**
	 * A positive integer from a query value (0 when it is not one).
	 *
	 * @param string $value Value.
	 */
	private static function positive_int( string $value ): int {
		return 1 === preg_match( '/^[1-9]\d{0,18}\z/', $value ) ? (int) $value : 0;
	}
}
