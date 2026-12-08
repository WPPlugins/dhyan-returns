<?php
/**
 * One return request on WooCommerce → Returns.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Files\LabelDownload;
use DhyanSoftware\Returns\Files\LabelRules;
use DhyanSoftware\Returns\Files\LabelService;
use DhyanSoftware\Returns\Integrations\WithdrawalRules;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Portal\Labels;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\RequestService;
use DhyanSoftware\Returns\Requests\TransitionRules;
use DhyanSoftware\Returns\Requests\ValidationException;
use DhyanSoftware\Returns\Resolution\RefundProposal;
use DhyanSoftware\Returns\Resolution\RefundService;
use DhyanSoftware\Returns\Resolution\StoreCreditService;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the values of the request screen and prints the plugin's own
 * template `templates/admin/request.php` (not overridable by themes).
 *
 * The forms shown follow the state machine and the recorded settlement
 * (`Domain\Status`, `TransitionRules`, `RequestService::is_settled()`); the
 * services decide again when a form is posted. The coupon code is never
 * read here: store credit is linked by coupon ID.
 */
final class RequestScreen {

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Item storage.
	 *
	 * @var ItemRepository
	 */
	private ItemRepository $items;

	/**
	 * Event storage.
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Request service (is_settled()).
	 *
	 * @var RequestService
	 */
	private RequestService $service;

	/**
	 * Refunds (proposal and limits).
	 *
	 * @var RefundService
	 */
	private RefundService $refunds;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests Request storage.
	 * @param ItemRepository|null    $items    Item storage.
	 * @param EventRepository|null   $events   Event storage.
	 * @param SettingsStore|null     $settings Settings.
	 */
	public function __construct( ?RequestRepository $requests = null, ?ItemRepository $items = null, ?EventRepository $events = null, ?SettingsStore $settings = null ) {
		$this->requests = $requests ?? new RequestRepository();
		$this->items    = $items ?? new ItemRepository();
		$this->events   = $events ?? new EventRepository();
		$this->settings = $settings ?? new SettingsStore();
		$this->service  = new RequestService( null, $this->settings, $this->requests, $this->items, $this->events );
		$this->refunds  = new RefundService( $this->service, $this->requests, $this->items, $this->events );
	}

	/**
	 * Print the screen of one request.
	 *
	 * @param int $request_id Request ID.
	 */
	public function render( int $request_id ): void {
		$view = $this->view( $request_id, ReturnsPage::get_string( Notices::QUERY_ARG ), ReturnsPage::get_string( Notices::ERRORS_QUERY_ARG ), ReturnsPage::get_string( ActionRefill::QUERY_ARG ) );

		self::include_template( $view );
	}

	/**
	 * All values of the screen (null `request` when it does not exist).
	 *
	 * @param int    $request_id Request ID.
	 * @param string $raw_notice Notice code from the URL (allow-listed here).
	 * @param string $raw_errors Field errors from the URL (allow-listed here).
	 * @param string $raw_refill Key of the values kept after a refused action (format-checked by ActionRefill; M18).
	 * @return array<string, mixed>
	 */
	public function view( int $request_id, string $raw_notice = '', string $raw_errors = '', string $raw_refill = '' ): array {
		$request = $this->requests->find_by_id_fresh( $request_id );

		$view = array(
			'list_url' => ReturnsPage::url(),
			'notice'   => Notices::parse( $raw_notice ),
			'request'  => null,
		);

		if ( null === $request ) {
			return $view;
		}

		$order    = wc_get_order( $request->get_order_id() );
		$order    = $order instanceof \WC_Order ? $order : null;
		$settings = $this->settings->get();

		$reason_labels = array();
		foreach ( $settings->get_reasons() as $reason ) {
			$reason_labels[ $reason['code'] ] = $reason['label'];
		}

		$items = array();
		foreach ( $this->items->find_by_request( $request->get_id() ) as $item ) {
			$order_item = null !== $order ? $order->get_item( $item->get_order_item_id() ) : false;
			$items[]    = array(
				'name'    => $order_item instanceof \WC_Order_Item ? (string) $order_item->get_name() : __( 'Item no longer in the order', 'dhyan-returns' ),
				'qty'     => $item->get_qty(),
				'reason'  => Texts::reason( $item->get_reason_code(), $reason_labels ),
				'comment' => $item->get_comment(),
			);
		}

		$settled = $this->service->is_settled( $request->get_id() );
		$forms   = $this->forms( $request, $order, $settled );

		$item_ids = array();
		foreach ( is_array( $forms['refund'] ?? null ) ? $forms['refund']['lines'] : array() as $line ) {
			$item_ids[] = (int) $line['item_id'];
		}
		$errors = self::error_list( Notices::decode_errors( $raw_errors, $item_ids ), $forms );

		$forms = self::apply_field_errors( $forms, $errors['fields'] );

		// The values typed before a refused action, once, for this user and request only (M18).
		$kept = '' !== $raw_refill ? ( new ActionRefill() )->take( $raw_refill, get_current_user_id(), $request->get_id() ) : null;
		if ( null !== $kept ) {
			$forms = ActionRefill::apply( $forms, $kept['step'], $kept['values'] );
		}

		$view['request']  = array(
			'id'          => $request->get_id(),
			'number'      => $request->get_number(),
			'status'      => $request->get_status(),
			'status_text' => Labels::status( $request->get_status() ),
			'type_text'   => Texts::type( $request->get_type() ),
			'resolution'  => Labels::resolution( $request->get_resolution() ),
			'source_text' => Texts::source( $request->get_source() ),
			'created'     => RequestsListTable::date_time( $request->get_created_at() ),
			'updated'     => RequestsListTable::date_time( $request->get_updated_at() ),
			'closed'      => null === $request->get_closed_at() ? '' : RequestsListTable::date_time( $request->get_closed_at() ),
			'settled'     => $settled,
			'imported'    => self::imported_text( $request ),
		) + self::withdrawal_dates( $request );
		$view['order']    = array(
			'exists' => null !== $order,
			'number' => null !== $order ? (string) $order->get_order_number() : '',
			'url'    => null !== $order ? (string) $order->get_edit_order_url() : '',
		);
		$view['customer'] = self::customer( $request );
		$view['items']    = $items;
		$view['history']  = $this->history( $request, $order );
		$view['forms']    = $forms;
		$view['summary']  = $errors['summary'];

		return $view;
	}

	/**
	 * The forms the current status, resolution and settlement allow.
	 *
	 * @param ReturnRequest  $request Request.
	 * @param \WC_Order|null $order   Order.
	 * @param bool           $settled Whether a refund or credit is recorded.
	 * @return array<string, mixed>
	 */
	private function forms( ReturnRequest $request, ?\WC_Order $order, bool $settled ): array {
		$status     = $request->get_status();
		$resolution = $request->get_resolution();
		$forms      = array();

		// The return label / instructions file (M15): while it can be attached, or while one is attached (to download or remove it).
		$label = LabelService::label( $request );
		if ( null !== $label || LabelRules::may_attach( $status ) ) {
			$forms['label'] = self::label_form( $request, $label );
		}

		// `text`: the message, reason or note, '' unless refilled after a refused action (M18).
		if ( Status::can_transition( $status, Status::APPROVED, Actor::MERCHANT ) ) {
			$forms['approve'] = self::form( ActionHandlers::STEP_APPROVE, $request ) + array( 'text' => '' );
		}
		if ( Status::can_transition( $status, Status::REJECTED, Actor::MERCHANT ) ) {
			$forms['reject'] = self::form( ActionHandlers::STEP_REJECT, $request ) + array(
				'reason_error' => '',
				'text'         => '',
			);
		}
		if ( Status::can_transition( $status, Status::RECEIVED, Actor::MERCHANT ) ) {
			$forms['receive'] = self::form( ActionHandlers::STEP_RECEIVE, $request ) + array( 'text' => '' );
		}

		$can_complete = Status::can_transition( $status, Status::COMPLETED, Actor::MERCHANT );
		if ( $can_complete && TransitionRules::may_complete( $resolution, $settled ) ) {
			// An exchange (fulfilled by hand), or a request whose refund or credit is recorded but which is still open.
			$forms['complete'] = self::form( ActionHandlers::STEP_COMPLETE, $request ) + array(
				'exchange' => ! $settled && Resolution::EXCHANGE === $resolution,
				'text'     => '',
			);
		}

		if ( null !== $order && array() === TransitionRules::check_settlement( $status, $resolution, Resolution::REFUND, $settled ) ) {
			$forms['refund'] = $this->refund_form( $request, $order );
		}
		if ( null !== $order && array() === TransitionRules::check_settlement( $status, $resolution, Resolution::STORE_CREDIT, $settled ) ) {
			$forms['credit'] = $this->credit_form( $request, $order );
		}

		$options = array();
		foreach ( Resolution::all() as $candidate ) {
			if ( array() === TransitionRules::check_resolution_change( $status, $resolution, $candidate, $settled ) ) {
				$options[ $candidate ] = Labels::resolution( $candidate );
			}
		}
		if ( array() !== $options ) {
			$forms['resolution'] = self::form( ActionHandlers::STEP_RESOLUTION, $request ) + array( 'options' => $options );
		}

		return $forms;
	}

	/**
	 * The return label / instructions form: the attached file (type, size,
	 * date, a download link through LabelDownload), the upload field when a
	 * file can be attached or replaced, and the remove form.
	 *
	 * @param ReturnRequest                                                       $request Request.
	 * @param array{file: string, type: string, size: int, added_at: string}|null $label   Attached file.
	 * @return array<string, mixed>
	 */
	private static function label_form( ReturnRequest $request, ?array $label ): array {
		$added = null === $label ? null : RowFormat::datetime_or_null( array( 'at' => $label['added_at'] ), 'at' );

		return self::form( ActionHandlers::STEP_LABEL, $request ) + array(
			'can_attach'    => LabelRules::may_attach( $request->get_status() ),
			'has_file'      => null !== $label,
			'file_type'     => null === $label ? '' : strtoupper( LabelRules::EXTENSIONS[ $label['type'] ] ?? '' ),
			'file_size'     => null === $label ? '' : (string) size_format( $label['size'] ),
			'file_added'    => null === $added ? '' : RequestsListTable::date_time( $added ),
			'download_url'  => null === $label ? '' : LabelDownload::admin_url( $request->get_id() ),
			'max_size'      => (string) size_format( LabelService::max_size() ),
			'accept'        => '.pdf,.png,.jpg,.jpeg,application/pdf,image/png,image/jpeg',
			'remove_action' => ActionHandlers::action( ActionHandlers::STEP_LABEL_REMOVE ),
			'remove_nonce'  => ActionHandlers::nonce_action( ActionHandlers::STEP_LABEL_REMOVE, $request->get_id() ),
			'approved'      => Status::REQUESTED !== $request->get_status(),
		);
	}

	/**
	 * Values common to every form.
	 *
	 * @param string        $step    Step.
	 * @param ReturnRequest $request Request.
	 * @return array{action_url: string, action: string, nonce_action: string, request_id: int}
	 */
	private static function form( string $step, ReturnRequest $request ): array {
		return array(
			'action_url'   => admin_url( 'admin-post.php' ),
			'action'       => ActionHandlers::action( $step ),
			'nonce_action' => ActionHandlers::nonce_action( $step, $request->get_id() ),
			'request_id'   => $request->get_id(),
		);
	}

	/**
	 * The refund form: the proposal per line within the unfiltered limits.
	 *
	 * @param ReturnRequest $request Request.
	 * @param \WC_Order     $order   Order.
	 * @return array<string, mixed>
	 */
	private function refund_form( ReturnRequest $request, \WC_Order $order ): array {
		try {
			$maximum  = $this->refunds->maximum( $request );
			$proposal = $this->refunds->propose( $request );
		} catch ( ValidationException $e ) {
			return self::form( ActionHandlers::STEP_REFUND, $request ) + array( 'unavailable' => true );
		}

		$currency = $maximum->get_currency();
		$lines    = array();
		foreach ( $maximum->get_lines() as $item_id => $limit ) {
			$suggested  = $proposal->get_line( $item_id ) ?? $limit;
			$order_item = $order->get_item( $item_id );

			$taxes = array();
			foreach ( $limit->get_refund_tax() as $rate_id => $max_tax ) {
				$label   = (string) \WC_Tax::get_rate_label( $rate_id );
				$taxes[] = array(
					'rate_id' => $rate_id,
					'label'   => '' !== $label ? $label : __( 'Tax', 'dhyan-returns' ),
					'value'   => self::not_above( $suggested->get_refund_tax()[ $rate_id ] ?? '0', $max_tax ),
					'max'     => $max_tax,
					'max_txt' => self::money( $max_tax, $currency ),
					'id'      => 'dhyan-returns-refund-tax-' . $item_id . '-' . $rate_id,
					'error'   => '',
				);
			}

			$lines[] = array(
				'item_id'   => $item_id,
				'name'      => $order_item instanceof \WC_Order_Item ? (string) $order_item->get_name() : __( 'Item', 'dhyan-returns' ),
				'max_qty'   => $limit->get_qty(),
				'qty'       => min( $suggested->get_qty(), $limit->get_qty() ),
				'total'     => self::not_above( $suggested->get_refund_total(), $limit->get_refund_total() ),
				'max_total' => self::money( $limit->get_refund_total(), $currency ),
				'taxes'     => $taxes,
				'restock'   => $suggested->get_restock(),
				'qty_id'    => 'dhyan-returns-refund-qty-' . $item_id,
				'total_id'  => 'dhyan-returns-refund-total-' . $item_id,
				'qty_error' => '',
				'tot_error' => '',
			);
		}

		$gateway = RefundService::refund_gateway( $order );

		return self::form( ActionHandlers::STEP_REFUND, $request ) + array(
			'unavailable'    => false,
			'lines'          => $lines,
			'currency'       => $currency,
			'proposed'       => self::money( self::total( $proposal ), $currency ),
			'remaining'      => self::money( (string) wc_format_decimal( $order->get_remaining_refund_amount(), wc_get_price_decimals() ), $currency ),
			'shipping_max'   => $maximum->get_shipping_available(),
			'shipping_txt'   => self::money( $maximum->get_shipping_available(), $currency ),
			'shipping_show'  => (float) $maximum->get_shipping_available() > 0.0,
			'shipping_err'   => '',
			// The shipping field and the gateway box as typed before a refused action (M18); else 0 and ticked.
			'shipping_value' => '0',
			'refund_payment' => true,
			'gateway_title'  => null !== $gateway ? wp_strip_all_tags( (string) $gateway->get_title() ) : '',
		);
	}

	/**
	 * The store credit form.
	 *
	 * @param ReturnRequest $request Request.
	 * @param \WC_Order     $order   Order.
	 * @return array<string, mixed>
	 */
	private function credit_form( ReturnRequest $request, \WC_Order $order ): array {
		try {
			$maximum  = $this->refunds->maximum( $request );
			$proposal = $this->refunds->propose( $request );
		} catch ( ValidationException $e ) {
			return self::form( ActionHandlers::STEP_CREDIT, $request ) + array( 'unavailable' => true );
		}

		$decimals = (int) wc_get_price_decimals();
		// The limit and the pre-filled amount as extensions filter them (since 1.1.0); the issue step checks the same limit.
		$max     = StoreCreditService::credit_limit( (string) wc_format_decimal( $maximum->get_lines_total(), $decimals ), $request->get_id() );
		$default = StoreCreditService::credit_suggestion( (string) wc_format_decimal( min( $proposal->get_lines_total(), $maximum->get_lines_total() ), $decimals ), $max, $request->get_id() );
		$days    = $this->settings->get()->get_store_credit_expiry_days();

		return self::form( ActionHandlers::STEP_CREDIT, $request ) + array(
			'unavailable' => false,
			'amount'      => $default,
			'max'         => $max,
			'max_txt'     => self::money( $max, (string) get_woocommerce_currency() ),
			'expiry'      => $days > 0
				/* translators: %d: number of days. */
				? sprintf( _n( 'The coupon expires %d day after it is issued.', 'The coupon expires %d days after it is issued.', $days, 'dhyan-returns' ), $days )
				: __( 'The coupon does not expire.', 'dhyan-returns' ),
			'has_email'   => '' !== trim( (string) $order->get_billing_email() ),
			'error'       => '',
		);
	}

	/**
	 * History lines from the events, oldest first, every value as text.
	 *
	 * @param ReturnRequest  $request Request.
	 * @param \WC_Order|null $order   Order.
	 * @return array<int, array{date: string, datetime: string, actor: string, title: string, body: string, visibility: string, link_url: string, link_text: string}>
	 */
	private function history( ReturnRequest $request, ?\WC_Order $order ): array {
		$history = array();
		foreach ( $this->events->find_by_request( $request->get_id() ) as $event ) {
			$data      = $event->get_data();
			$title     = '';
			$body      = '';
			$link_url  = '';
			$link_text = '';

			switch ( $event->get_type() ) {
				case RequestEvent::TYPE_STATUS:
					$from = is_string( $data['from'] ?? null ) ? $data['from'] : '';
					$to   = is_string( $data['to'] ?? null ) ? $data['to'] : '';
					if ( '' === $from && ReturnRequest::SOURCE_WITHDRAWAL === $request->get_source() ) {
						/* translators: %s: status, for example "Requested". */
						$title = sprintf( __( 'Recorded from a WooCommerce order withdrawal request (%s).', 'dhyan-returns' ), Labels::status( $to ) );
						break;
					}
					if ( '' === $from && ReturnRequest::SOURCE_IMPORT === $request->get_source() ) {
						/* translators: %s: status, for example "Completed". */
						$title = sprintf( __( 'Imported with the status %s.', 'dhyan-returns' ), Labels::status( $to ) );
						break;
					}
					$title = '' === $from
						/* translators: %s: status, for example "Requested". */
						? sprintf( __( 'Request submitted (%s).', 'dhyan-returns' ), Labels::status( $to ) )
						/* translators: 1: previous status, 2: new status. */
						: sprintf( __( 'Status changed from %1$s to %2$s.', 'dhyan-returns' ), Labels::status( $from ), Labels::status( $to ) );
					break;
				case RequestEvent::TYPE_MESSAGE:
					$title = __( 'Message to the customer', 'dhyan-returns' );
					$body  = $event->get_body();
					break;
				case RequestEvent::TYPE_NOTE:
					$title = __( 'Private note', 'dhyan-returns' );
					$body  = $event->get_body();
					break;
				case RequestEvent::TYPE_REFUND:
					$amount = is_string( $data['amount'] ?? null ) ? $data['amount'] : '0';
					$money  = self::money( $amount, is_string( $data['currency'] ?? null ) ? $data['currency'] : $request->get_currency() );
					$title  = true === ( $data['gateway'] ?? false )
						/* translators: %s: amount with currency. */
						? sprintf( __( 'Refund of %s sent to the payment gateway.', 'dhyan-returns' ), $money )
						/* translators: %s: amount with currency. */
						: sprintf( __( 'Manual refund of %s recorded. The customer is paid back outside WooCommerce.', 'dhyan-returns' ), $money );
					if ( null !== $order ) {
						$link_url = (string) $order->get_edit_order_url();
						/* translators: %d: WooCommerce refund ID. */
						$link_text = sprintf( __( 'Refund #%d in the order', 'dhyan-returns' ), (int) ( $data['refund_id'] ?? 0 ) );
					}
					break;
				case RequestEvent::TYPE_CREDIT:
					$amount  = is_string( $data['amount'] ?? null ) ? $data['amount'] : '0';
					$money   = self::money( $amount, is_string( $data['currency'] ?? null ) ? $data['currency'] : '' );
					$expires = is_string( $data['expires_at'] ?? null ) ? self::date( $data['expires_at'] ) : '';
					$title   = '' === $expires
						/* translators: %s: amount with currency. */
						? sprintf( __( 'Store credit of %s issued (no expiry).', 'dhyan-returns' ), $money )
						/* translators: 1: amount with currency, 2: expiry date. */
						: sprintf( __( 'Store credit of %1$s issued, valid until %2$s.', 'dhyan-returns' ), $money, $expires );
					$coupon_id = (int) ( $data['coupon_id'] ?? 0 );
					$edit      = $coupon_id > 0 ? get_edit_post_link( $coupon_id, 'raw' ) : null;
					/* translators: %d: WooCommerce coupon ID. */
					$link_text = $coupon_id > 0 ? sprintf( __( 'Coupon #%d', 'dhyan-returns' ), $coupon_id ) : '';
					$link_url  = is_string( $edit ) ? $edit : '';
					if ( 0 === $coupon_id && is_string( $data['destination'] ?? null ) ) {
						// Recorded by an extension instead of a coupon (since 1.1.0): destination key and reference, as text.
						$link_text = sprintf(
							/* translators: 1: destination key of the store credit, 2: reference number. */
							__( 'Recorded in %1$s, reference #%2$d', 'dhyan-returns' ),
							$data['destination'],
							(int) ( $data['reference_id'] ?? 0 )
						);
					}
					break;
				default:
					$title = self::system_title( $data );
					break;
			}

			$history[] = array(
				'date'       => RequestsListTable::date_time( $event->get_created_at() ),
				'datetime'   => $event->get_created_at()->format( DATE_ATOM ),
				'actor'      => self::actor( $event ),
				'title'      => $title,
				'body'       => $body,
				'visibility' => RequestEvent::VISIBILITY_CUSTOMER === $event->get_visibility() ? __( 'Visible to the customer', 'dhyan-returns' ) : __( 'Private', 'dhyan-returns' ),
				'link_url'   => $link_url,
				'link_text'  => $link_text,
			);
		}

		return $history;
	}

	/**
	 * Title of a system event.
	 *
	 * @param array<string, mixed> $data Event data.
	 */
	private static function system_title( array $data ): string {
		if ( is_string( $data['resolution_from'] ?? null ) && is_string( $data['resolution_to'] ?? null ) ) {
			/* translators: 1: previous outcome, 2: new outcome. */
			return sprintf( __( 'Outcome changed from %1$s to %2$s.', 'dhyan-returns' ), Labels::resolution( $data['resolution_from'] ), Labels::resolution( $data['resolution_to'] ) );
		}
		if ( Resolution::EXCHANGE === ( $data['resolution'] ?? null ) ) {
			return __( 'Exchange recorded.', 'dhyan-returns' );
		}
		switch ( $data['label'] ?? null ) {
			case 'attached':
				return __( 'Return label or instructions file attached.', 'dhyan-returns' );
			case 'replaced':
				return __( 'Return label or instructions file replaced.', 'dhyan-returns' );
			case 'removed':
				return __( 'Return label or instructions file removed.', 'dhyan-returns' );
		}

		return __( 'System event.', 'dhyan-returns' );
	}

	/**
	 * Who acted: Customer, Store (display name of the user) or System.
	 *
	 * @param RequestEvent $event Event.
	 */
	private static function actor( RequestEvent $event ): string {
		$label = Texts::actor( $event->get_actor_type() );
		if ( Actor::MERCHANT !== $event->get_actor_type() || $event->get_actor_id() < 1 ) {
			return $label;
		}

		$user = get_userdata( $event->get_actor_id() );

		/* translators: 1: "Store", 2: user display name. */
		return $user instanceof \WP_User ? sprintf( __( '%1$s (%2$s)', 'dhyan-returns' ), $label, (string) $user->display_name ) : $label;
	}

	/**
	 * Customer label, profile link and the billing email of the request.
	 *
	 * The billing email (stored on the request when it was made) is shown to
	 * the merchant as text, like WooCommerce's order screen; it is never put
	 * into a URL.
	 *
	 * @param ReturnRequest $request Request.
	 * @return array{label: string, profile_url: string, email: string}
	 */
	private static function customer( ReturnRequest $request ): array {
		$profile = '';
		if ( $request->has_account() && get_userdata( $request->get_customer_id() ) instanceof \WP_User ) {
			$profile = (string) get_edit_user_link( $request->get_customer_id() );
		}

		return array(
			'label'       => RequestsListTable::customer_label( $request ),
			'profile_url' => $profile,
			'email'       => $request->get_customer_email(),
		);
	}

	/**
	 * Error summary and field errors from decoded codes.
	 *
	 * @param array<int, array{code: string, item_id: int}> $errors Errors.
	 * @param array<string, mixed>                          $forms  Forms.
	 * @return array{summary: array<int, array{text: string, href: string}>, fields: array<string, string>}
	 */
	private static function error_list( array $errors, array $forms ): array {
		$summary = array();
		$fields  = array();
		foreach ( $errors as $error ) {
			$field = self::error_field( $error['code'], $error['item_id'], $forms );
			$text  = Texts::error( $error['code'] );
			if ( '' !== $field && ! isset( $fields[ $field ] ) ) {
				$fields[ $field ] = $text;
			}
			$summary[] = array(
				'text' => $text,
				'href' => '' === $field ? '' : '#' . $field,
			);
		}

		return array(
			'summary' => $summary,
			'fields'  => $fields,
		);
	}

	/**
	 * The field an error belongs to ('' = the whole form).
	 *
	 * @param string               $code    Code.
	 * @param int                  $item_id Order item ID.
	 * @param array<string, mixed> $forms   Forms.
	 */
	private static function error_field( string $code, int $item_id, array $forms ): string {
		$refund = is_array( $forms['refund'] ?? null ) && ! empty( $forms['refund']['lines'] ) ? $forms['refund'] : null;

		switch ( $code ) {
			case ActionError::REASON_REQUIRED:
				return isset( $forms['reject'] ) ? 'dhyan-returns-reject-reason' : '';
			case ActionError::CREDIT_AMOUNT_INVALID:
				return isset( $forms['credit'] ) ? 'dhyan-returns-credit-amount' : '';
			case ActionError::SHIPPING_INVALID:
				return null !== $refund && $refund['shipping_show'] ? 'dhyan-returns-refund-shipping' : '';
			case ActionError::QTY_INVALID:
				return null !== $refund && $item_id > 0 ? 'dhyan-returns-refund-qty-' . $item_id : '';
			case ActionError::AMOUNT_INVALID:
				return null !== $refund && $item_id > 0 ? 'dhyan-returns-refund-total-' . $item_id : '';
			case ActionError::TAX_INVALID:
				if ( null !== $refund && $item_id > 0 ) {
					foreach ( $refund['lines'] as $line ) {
						if ( (int) $line['item_id'] === $item_id ) {
							return isset( $line['taxes'][0] ) ? (string) $line['taxes'][0]['id'] : (string) $line['total_id'];
						}
					}
				}
				return '';
			case ActionError::NO_LINES:
				return null !== $refund ? (string) $refund['lines'][0]['qty_id'] : '';
			default:
				return '';
		}
	}

	/**
	 * Put field errors on the form fields.
	 *
	 * @param array<string, mixed>  $forms  Forms.
	 * @param array<string, string> $fields Field ID => error text.
	 * @return array<string, mixed>
	 */
	private static function apply_field_errors( array $forms, array $fields ): array {
		if ( array() === $fields ) {
			return $forms;
		}

		if ( isset( $forms['reject'] ) && is_array( $forms['reject'] ) ) {
			$forms['reject']['reason_error'] = $fields['dhyan-returns-reject-reason'] ?? '';
		}
		if ( isset( $forms['credit'] ) && is_array( $forms['credit'] ) ) {
			$forms['credit']['error'] = $fields['dhyan-returns-credit-amount'] ?? '';
		}
		if ( isset( $forms['refund'] ) && is_array( $forms['refund'] ) && ! empty( $forms['refund']['lines'] ) ) {
			$forms['refund']['shipping_err'] = $fields['dhyan-returns-refund-shipping'] ?? '';
			foreach ( $forms['refund']['lines'] as $index => $line ) {
				$forms['refund']['lines'][ $index ]['qty_error'] = $fields[ $line['qty_id'] ] ?? '';
				$forms['refund']['lines'][ $index ]['tot_error'] = $fields[ $line['total_id'] ] ?? '';
				foreach ( $line['taxes'] as $tax_index => $tax ) {
					$forms['refund']['lines'][ $index ]['taxes'][ $tax_index ]['error'] = $fields[ $tax['id'] ] ?? '';
				}
			}
		}

		return $forms;
	}

	/**
	 * The proposal total (lines and their taxes), as a decimal string.
	 *
	 * @param RefundProposal $proposal Proposal.
	 */
	private static function total( RefundProposal $proposal ): string {
		return (string) wc_format_decimal( $proposal->get_lines_total(), wc_get_price_decimals() );
	}

	/**
	 * A suggested amount, never above its limit.
	 *
	 * @param string $value Suggested.
	 * @param string $limit Limit.
	 */
	private static function not_above( string $value, string $limit ): string {
		return (float) $value > (float) $limit ? $limit : $value;
	}

	/**
	 * An amount with its currency as plain text.
	 *
	 * @param string $amount   Amount.
	 * @param string $currency Currency ('' = the store currency).
	 */
	private static function money( string $amount, string $currency ): string {
		$args = '' !== $currency ? array( 'currency' => $currency ) : array();

		return trim( html_entity_decode( wp_strip_all_tags( (string) wc_price( (float) $amount, $args ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * A stored UTC date-time (Y-m-d H:i:s) in the site's date format ('' when malformed).
	 *
	 * @param string $value Stored value.
	 */
	private static function date( string $value ): string {
		try {
			$date = RowFormat::parse_datetime( $value );
		} catch ( \InvalidArgumentException $e ) {
			return '';
		}

		return (string) wp_date( (string) get_option( 'date_format' ), $date->getTimestamp() );
	}

	/**
	 * "Imported from <plugin> on <date>" for an imported request (M17), from
	 * its `data.import`; '' for other requests. Escaped by the template.
	 *
	 * @param ReturnRequest $request Request.
	 */
	private static function imported_text( ReturnRequest $request ): string {
		if ( ReturnRequest::SOURCE_IMPORT !== $request->get_source() ) {
			return '';
		}

		$data   = $request->get_data();
		$import = is_array( $data['import'] ?? null ) ? $data['import'] : array();
		$label  = \DhyanSoftware\Returns\Import\WpsRmaSource::ID === ( $import['source'] ?? '' ) ? ( new \DhyanSoftware\Returns\Import\WpsRmaSource() )->label() : __( 'another returns plugin', 'dhyan-returns' );
		$time   = is_string( $import['imported_at'] ?? null ) ? strtotime( $import['imported_at'] . ' UTC' ) : false;
		$date   = false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );

		return '' === $date
			/* translators: %s: name of the other returns plugin. */
			? sprintf( __( 'Imported from %s', 'dhyan-returns' ), $label )
			/* translators: 1: name of the other returns plugin, 2: date of the import. */
			: sprintf( __( 'Imported from %1$s on %2$s', 'dhyan-returns' ), $label, $date );
	}

	/**
	 * The dates of a recorded WooCommerce withdrawal request (M10), as text in
	 * the site's date format: the date the merchant was informed and the
	 * "reimburse by" date ('' for other requests).
	 *
	 * @param ReturnRequest $request Request.
	 * @return array{informed_on: string, reimburse_by: string}
	 */
	private static function withdrawal_dates( ReturnRequest $request ): array {
		$dates = array(
			'informed_on'  => '',
			'reimburse_by' => '',
		);
		if ( RequestType::WITHDRAWAL !== $request->get_type() ) {
			return $dates;
		}

		$format   = (string) get_option( 'date_format' );
		$data     = $request->get_data();
		$informed = WithdrawalRules::parse_date( is_string( $data['informed_on'] ?? null ) ? $data['informed_on'] : '', wp_timezone() );
		if ( null !== $informed ) {
			$dates['informed_on'] = (string) wp_date( $format, $informed->getTimestamp() );
		}
		$due = $request->get_due_by();
		if ( null !== $due ) {
			$dates['reimburse_by'] = (string) wp_date( $format, $due->getTimestamp() );
		}

		return $dates;
	}

	/**
	 * Print an admin template with the view values (the plugin's own files in
	 * `templates/admin/`; themes cannot override them). Also used by
	 * WithdrawalsScreen (M10).
	 *
	 * @param array<string, mixed> $view     View values.
	 * @param string               $template Template: `request`, `withdrawals` or `withdrawal`.
	 */
	public static function include_template( array $view, string $template = 'request' ): void {
		$template = in_array( $template, array( 'request', 'withdrawals', 'withdrawal' ), true ) ? $template : 'request';
		$file     = dirname( __DIR__, 2 ) . '/templates/admin/' . $template . '.php';
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $view is read by the included template.
		( static function ( array $view ) use ( $file ): void {
			include $file;
		} )( $view );
	}
}
