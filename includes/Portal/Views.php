<?php
/**
 * Builds the portal pages from templates.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Access\GuestSession;
use DhyanSoftware\Returns\Access\Ownership;
use DhyanSoftware\Returns\Access\SessionCookie;
use DhyanSoftware\Returns\Access\Token;
use DhyanSoftware\Returns\Access\WordPressSessionCookie;
use DhyanSoftware\Returns\Domain\PublicId;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Eligibility\EligibilityService;
use DhyanSoftware\Returns\Files\LabelDownload;
use DhyanSoftware\Returns\Files\LabelRules;
use DhyanSoftware\Returns\Files\LabelService;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\TokenRepository;
use DhyanSoftware\Returns\Requests\RequestService;
use DhyanSoftware\Returns\Requests\RequestValidator;
use DhyanSoftware\Returns\Requests\ReturnInstructions;
use DhyanSoftware\Returns\Settings\Settings;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares plain values (strings, ints, lists) for the templates and renders
 * them with `wc_get_template()`, so themes can override every template at
 * `yourtheme/woocommerce/dhyan-returns/…`. All lookups and all ownership
 * checks happen here; templates only escape and print.
 *
 * Every order and request view is behind `Ownership`: anything the visitor
 * may not see gets the same "not found" notice as something that does not
 * exist.
 */
final class Views {

	public const TEMPLATE_PATH = 'woocommerce/dhyan-returns/';

	/** Most recent orders whose requests are listed in My Account. */
	public const MAX_ORDERS_FOR_REQUESTS = 100;

	/** Most recent eligible-status orders checked for returnable items in My Account. */
	public const MAX_ORDERS_TO_OFFER = 20;

	/**
	 * Ownership.
	 *
	 * @var Ownership
	 */
	private Ownership $ownership;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Item storage (one instance per page view, so its read-ahead never goes stale).
	 *
	 * @var ItemRepository
	 */
	private ItemRepository $items;

	/**
	 * Eligibility (uses $items).
	 *
	 * @var EligibilityService
	 */
	private EligibilityService $eligibility;

	/**
	 * Session cookie.
	 *
	 * @var SessionCookie
	 */
	private SessionCookie $cookie;

	/**
	 * Token storage.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Posted values kept for one redirect after a validation error.
	 *
	 * @var FormRefill
	 */
	private FormRefill $refill;

	/**
	 * Event storage (the store's messages on the request page, M18).
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Constructor.
	 *
	 * @param Ownership|null         $ownership Ownership.
	 * @param SettingsStore|null     $settings  Settings.
	 * @param RequestRepository|null $requests  Request storage.
	 * @param ItemRepository|null    $items     Item storage.
	 * @param SessionCookie|null     $cookie    Session cookie.
	 * @param TokenRepository|null   $tokens    Token storage.
	 * @param EventRepository|null   $events    Event storage.
	 */
	public function __construct(
		?Ownership $ownership = null,
		?SettingsStore $settings = null,
		?RequestRepository $requests = null,
		?ItemRepository $items = null,
		?SessionCookie $cookie = null,
		?TokenRepository $tokens = null,
		?EventRepository $events = null
	) {
		$this->ownership   = $ownership ?? new Ownership();
		$this->settings    = $settings ?? new SettingsStore();
		$this->requests    = $requests ?? new RequestRepository();
		$this->items       = $items ?? new ItemRepository();
		$this->events      = $events ?? new EventRepository();
		$this->tokens      = $tokens ?? new TokenRepository();
		$this->cookie      = $cookie ?? new WordPressSessionCookie( $this->tokens );
		$this->eligibility = new EligibilityService( $this->settings, $this->items );
		$this->refill      = new FormRefill();
	}

	/**
	 * My Account → Returns. Empty value: the list; an order ID: the request
	 * form; a public ID: one request.
	 *
	 * @param string $value Endpoint value.
	 */
	public function account( string $value ): void {
		$value = trim( $value, '/' );

		echo '<div class="dhyan-returns dhyan-returns--account">';

		if ( '' === $value ) {
			$this->notices();
			$this->account_list();
		} elseif ( PublicId::is_valid( $value ) ) {
			$request = $this->requests->find_by_public_id( $value );
			$owned   = null !== $request && $this->ownership->can_access_request( $request, null );
			if ( null !== $request && $owned ) {
				$this->notices();
				$this->request_detail( $request, Handlers::CONTEXT_ACCOUNT, 0 );
			} else {
				$this->not_found( Pages::account_url() );
			}
		} elseif ( 1 === preg_match( '/^[1-9]\d{0,18}\z/', $value ) ) {
			$order = wc_get_order( (int) $value );
			if ( $order instanceof \WC_Order && $this->ownership->can_access_order( $order, null ) ) {
				$this->request_form( $order, Handlers::CONTEXT_ACCOUNT, 0 );
			} else {
				$this->not_found( Pages::account_url() );
			}
		} else {
			$this->not_found( Pages::account_url() );
		}

		echo '</div>';
	}

	/**
	 * The `[dhyan_returns_portal]` shortcode: lookup, "Continue", or the
	 * guest's order and requests.
	 */
	public function shortcode(): string {
		$page_id = is_singular() ? (int) get_queried_object_id() : 0;
		$token   = self::query_token();

		ob_start();
		echo '<div class="dhyan-returns dhyan-returns--guest">';

		if ( null !== $token ) {
			$this->notices();
			if ( '' !== $token ) {
				$this->render(
					'portal/continue.php',
					array(
						'action_url' => Pages::handler_url(),
						'action'     => Handlers::ACTION_REDEEM,
						'nonce'      => wp_create_nonce( Handlers::ACTION_REDEEM ),
						'page_id'    => $page_id,
						'token'      => $token,
					)
				);
			} else {
				$this->notice_list( array( (array) Labels::notice( Notices::LINK_INVALID ) ) );
				$this->lookup( $page_id );
			}
		} else {
			$this->guest( $page_id );
		}

		echo '</div>';

		return (string) ob_get_clean();
	}

	/**
	 * Whether the "Return items" action is offered for an order on the My
	 * Account orders list and the view-order page.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function is_offered( \WC_Order $order ): bool {
		if ( ! $this->ownership->can_access_order( $order, null ) || RequestService::is_excluded_order( $order ) ) {
			return false;
		}

		return $this->eligibility->evaluate( $order, RequestType::POLICY_RETURN, self::now() )->has_returnable_items();
	}

	/**
	 * Guest page without a token.
	 *
	 * @param int $page_id Current page ID.
	 */
	private function guest( int $page_id ): void {
		$session = GuestSession::current( $this->cookie, $this->tokens );
		$order   = null !== $session ? wc_get_order( $session->get_order_id() ) : false;

		if ( null === $session || ! $order instanceof \WC_Order || ! $this->ownership->can_access_order( $order, $session ) ) {
			$this->notices();
			$this->lookup( $page_id );
			return;
		}

		$public_id = self::query_arg( Pages::REQUEST_ARG );
		if ( '' === $public_id ) {
			$this->request_form( $order, Handlers::CONTEXT_GUEST, $page_id );
			return;
		}

		$request = PublicId::is_valid( $public_id ) ? $this->requests->find_by_public_id( $public_id ) : null;
		if ( null !== $request && $request->get_order_id() === $order->get_id() && $this->ownership->can_access_request( $request, $session ) ) {
			$this->notices();
			$this->request_detail( $request, Handlers::CONTEXT_GUEST, $page_id );
			return;
		}

		$this->not_found( Pages::guest_url( $page_id ) );
	}

	/**
	 * The lookup form.
	 *
	 * @param int $page_id Current page ID.
	 */
	private function lookup( int $page_id ): void {
		$this->render(
			'portal/lookup.php',
			array(
				'action_url'  => Pages::handler_url(),
				'action'      => Handlers::ACTION_LOOKUP,
				'nonce'       => wp_create_nonce( Handlers::ACTION_LOOKUP ),
				'page_id'     => $page_id,
				'account_url' => is_user_logged_in() ? Pages::account_url() : '',
			)
		);
	}

	/**
	 * My Account list: the customer's requests and the orders with something to return.
	 */
	private function account_list(): void {
		$user_id = get_current_user_id();

		$order_ids = array();
		foreach ( self::query_orders(
			$user_id,
			array(
				'limit'  => self::MAX_ORDERS_FOR_REQUESTS,
				'return' => 'ids',
			)
		) as $found ) {
			if ( is_numeric( $found ) ) {
				$order_ids[] = (int) $found;
			}
		}

		$orders = array();
		$rows   = array();
		foreach ( $this->requests->find_by_order_ids( $order_ids, 50 ) as $request ) {
			$order = $this->order( $request->get_order_id(), $orders );
			if ( null === $order || ! $this->ownership->can_access_order( $order, null ) ) {
				continue;
			}
			$rows[] = array(
				'number'       => $request->get_number(),
				'date'         => self::format_date( $request->get_created_at() ),
				'order_number' => (string) $order->get_order_number(),
				'status'       => Labels::status( $request->get_status() ),
				'url'          => Pages::account_url( $request->get_public_id() ),
			);
		}

		$offered = array();
		$recent  = array();
		foreach ( self::query_orders(
			$user_id,
			array(
				'status' => $this->settings->get()->get_eligible_statuses(),
				'limit'  => self::MAX_ORDERS_TO_OFFER,
			)
		) as $found ) {
			if ( $found instanceof \WC_Order ) {
				$recent[ (int) $found->get_id() ] = $found;
			}
		}
		$this->items->prime_quantities( array_keys( $recent ) );

		foreach ( $recent as $order ) {
			if ( $this->is_offered( $order ) ) {
				$offered[] = array(
					'number' => (string) $order->get_order_number(),
					'date'   => wc_format_datetime( $order->get_date_created() ),
					'url'    => Pages::account_url( (string) $order->get_id() ),
				);
			}
		}

		$this->render(
			'myaccount/returns.php',
			array(
				'requests' => $rows,
				'orders'   => $offered,
			)
		);
	}

	/**
	 * The request form for an order the visitor owns.
	 *
	 * @param \WC_Order $order   Order (ownership already checked).
	 * @param string    $context Handlers::CONTEXT_*.
	 * @param int       $page_id Guest page ID (0 in My Account).
	 */
	private function request_form( \WC_Order $order, string $context, int $page_id ): void {
		$settings = $this->settings->get();
		$result   = $this->eligibility->evaluate( $order, RequestType::POLICY_RETURN, self::now() );
		$excluded = RequestService::is_excluded_order( $order );
		$eligible = ! $excluded && $result->is_order_eligible() && $result->has_returnable_items();

		// Lines that get input fields: errors can point only at these.
		$item_ids = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $eligible && $result->get_returnable_qty( (int) $item->get_id() ) > 0 ) {
				$item_ids[] = (int) $item->get_id();
			}
		}

		$errors = Notices::decode_errors( self::query_arg( Notices::ERRORS_QUERY_ARG ), $item_ids, array_keys( Labels::extension_messages() ) );

		// What the visitor typed before the errors, once (only theirs, only for this order).
		$refill = array() === $errors ? null : $this->refill->take(
			self::refill_key(),
			(int) $order->get_id(),
			FormRefill::owner( get_current_user_id(), GuestSession::current( $this->cookie, $this->tokens ) )
		);
		$typed  = null !== $refill ? $refill['lines'] : array();

		$field_errors = array();
		$summary      = array();
		foreach ( $errors as $error ) {
			$field = $eligible ? self::error_field( $error['code'], $error['item_id'], $item_ids, $settings ) : '';
			$text  = Labels::error( $error['code'] );

			if ( '' !== $field && ! isset( $field_errors[ $field ] ) ) {
				$field_errors[ $field ] = $text;
			}
			$summary[] = array(
				'text' => $text,
				'href' => '' === $field ? '' : '#' . $field,
			);
		}

		$this->notice_list( self::query_notices(), $summary );

		$lines   = array();
		$blocked = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$item_id = (int) $item->get_id();
			$max     = $result->get_returnable_qty( $item_id );

			if ( $max < 1 ) {
				$eligibility = $result->get_item( $item_id );
				$blocked[]   = array(
					'name'        => (string) $item->get_name(),
					'reason_text' => Labels::item_reason( null === $eligibility ? '' : $eligibility->get_reason() ),
				);
				continue;
			}

			$lines[] = array(
				'item_id'       => $item_id,
				'name'          => (string) $item->get_name(),
				'ordered'       => abs( (int) $item->get_quantity() ),
				'max_qty'       => $max,
				'qty_id'        => self::field_id( 'qty', $item_id ),
				'reason_id'     => self::field_id( 'reason', $item_id ),
				'comment_id'    => self::field_id( 'comment', $item_id ),
				'qty_error'     => $field_errors[ self::field_id( 'qty', $item_id ) ] ?? '',
				'reason_error'  => $field_errors[ self::field_id( 'reason', $item_id ) ] ?? '',
				'comment_error' => $field_errors[ self::field_id( 'comment', $item_id ) ] ?? '',
				'qty_value'     => isset( $typed[ $item_id ] ) ? min( $max, $typed[ $item_id ]['qty'] ) : 0,
				'reason_value'  => $typed[ $item_id ]['reason'] ?? '',
				'comment_value' => $typed[ $item_id ]['comment'] ?? '',
			);
		}

		$resolutions = array();
		foreach ( self::resolution_options( $settings->get_allowed_resolutions(), $order ) as $option ) {
			$resolutions[] = $option + array( 'id' => 'dhyan-returns-resolution-' . $option['code'] );
		}

		$guest = Handlers::CONTEXT_GUEST === $context;

		$this->render(
			'portal/request-form.php',
			array(
				'action_url'       => Pages::handler_url(),
				'action'           => Handlers::ACTION_SUBMIT,
				'nonce'            => wp_create_nonce( Handlers::submit_nonce_action( (int) $order->get_id() ) ),
				'order_id'         => (int) $order->get_id(),
				'order'            => $order,
				'context'          => $context,
				'page_id'          => $page_id,
				'order_number'     => (string) $order->get_order_number(),
				'order_date'       => wc_format_datetime( $order->get_date_created() ),
				'eligible'         => $eligible,
				'order_message'    => $eligible ? '' : Labels::order_reason( $excluded ? '' : $result->get_order_reason() ),
				'window_ends'      => null === $result->get_window_ends_at() ? '' : self::format_date( $result->get_window_ends_at() ),
				'lines'            => $lines,
				'blocked'          => $blocked,
				'reasons'          => $settings->get_reasons(),
				'resolutions'      => $resolutions,
				'resolution_error' => $field_errors[ self::resolution_field( $settings ) ] ?? '',
				'resolution_value' => null !== $refill ? $refill['resolution'] : '',
				'policy_url'       => self::policy_url( $settings ),
				'instructions'     => $settings->get_return_instructions(),
				'address'          => $settings->get_return_address(),
				'requests'         => $this->order_requests( $order, $context, $page_id ),
				'back_url'         => $guest ? '' : Pages::account_url(),
				'end_session'      => $guest ? $this->end_session_args( $page_id ) : array(),
			)
		);
	}

	/**
	 * The outcomes offered on the request form: the store's allowed
	 * outcomes with their labels, filtered by `dhyan_returns_portal_resolutions`.
	 * An extension may change a label or add a description; the codes, their
	 * order and their number stay the store's (an outcome is never added or
	 * removed here, so the form and the server-side check always agree).
	 *
	 * @param string[]  $allowed Allowed outcome codes, in the store's order.
	 * @param \WC_Order $order   Order.
	 * @return array<int, array{code: string, label: string, description: string}>
	 */
	private static function resolution_options( array $allowed, \WC_Order $order ): array {
		$options = array();
		foreach ( $allowed as $code ) {
			$options[] = array(
				'code'  => $code,
				'label' => Labels::resolution( $code ),
			);
		}

		/**
		 * Filters the outcomes offered on the customer's return request form.
		 *
		 * Each option is `array{ code: string, label: string, description?: string }`.
		 * Change a label or add a short plain-text description (printed
		 * escaped under the label). Codes are matched to the store's allowed
		 * outcomes: options are never added or removed, and their order stays.
		 * A value that is not an array is ignored.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array{code: string, label: string, description?: string}> $options Options.
		 * @param \WC_Order                                                             $order   Order.
		 */
		$filtered = apply_filters( 'dhyan_returns_portal_resolutions', $options, $order );

		return self::merge_resolution_options( $options, $filtered );
	}

	/**
	 * Apply a filtered option list to the store's options (pure): for each
	 * store option, the first filtered entry with the same code may replace
	 * the label (a non-empty string) and set a description (a string).
	 *
	 * @param array<int, array{code: string, label: string}> $options  The store's options.
	 * @param mixed                                          $filtered Filtered value.
	 * @return array<int, array{code: string, label: string, description: string}>
	 */
	public static function merge_resolution_options( array $options, $filtered ): array {
		$by_code = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['code'] ?? null ) && ! isset( $by_code[ $entry['code'] ] ) ) {
				$by_code[ $entry['code'] ] = $entry;
			}
		}

		$merged = array();
		foreach ( $options as $option ) {
			$entry    = $by_code[ $option['code'] ] ?? array();
			$label    = is_string( $entry['label'] ?? null ) && '' !== trim( $entry['label'] ) ? trim( $entry['label'] ) : $option['label'];
			$merged[] = array(
				'code'        => $option['code'],
				'label'       => $label,
				'description' => is_string( $entry['description'] ?? null ) ? trim( $entry['description'] ) : '',
			);
		}

		return $merged;
	}

	/**
	 * One request.
	 *
	 * @param ReturnRequest $request Request (ownership already checked).
	 * @param string        $context Handlers::CONTEXT_*.
	 * @param int           $page_id Guest page ID (0 in My Account).
	 */
	private function request_detail( ReturnRequest $request, string $context, int $page_id ): void {
		$order    = wc_get_order( $request->get_order_id() );
		$settings = $this->settings->get();
		$labels   = array();
		foreach ( $settings->get_reasons() as $reason ) {
			$labels[ $reason['code'] ] = $reason['label'];
		}

		$items = array();
		foreach ( $this->items->find_by_request( $request->get_id() ) as $item ) {
			$order_item = $order instanceof \WC_Order ? $order->get_item( $item->get_order_item_id() ) : false;
			$items[]    = array(
				'name'    => $order_item instanceof \WC_Order_Item ? (string) $order_item->get_name() : __( 'Item', 'dhyan-returns' ),
				'qty'     => $item->get_qty(),
				'reason'  => $labels[ $item->get_reason_code() ] ?? $item->get_reason_code(),
				'comment' => $item->get_comment(),
			);
		}

		// The store's messages to the customer (approval message, rejection reason, exchange note; M18), oldest first.
		$messages = array();
		foreach ( Messages::for_customer( $this->events->find_by_request_and_type( $request->get_id(), RequestEvent::TYPE_MESSAGE ) ) as $event ) {
			$messages[] = array(
				'date'     => self::format_date( $event->get_created_at() ),
				'datetime' => $event->get_created_at()->format( DATE_ATOM ),
				'text'     => $event->get_body(),
			);
		}

		$guest = Handlers::CONTEXT_GUEST === $context;

		// Same rule as the "approved" email (ReturnInstructions): instructions and address only for types whose items
		// come back, and only while the request is approved, i.e. the items still have to be sent.
		$send_back = Status::APPROVED === $request->get_status() ? ReturnInstructions::for_request( $request, $settings ) : ReturnInstructions::none();

		$this->render(
			'portal/request.php',
			array(
				'request_id'   => $request->get_id(),
				'context'      => $guest ? Handlers::CONTEXT_GUEST : Handlers::CONTEXT_ACCOUNT,
				'number'       => $request->get_number(),
				'date'         => self::format_date( $request->get_created_at() ),
				'order_number' => $order instanceof \WC_Order ? (string) $order->get_order_number() : '',
				'status'       => Labels::status( $request->get_status() ),
				'resolution'   => Labels::resolution( $request->get_resolution() ),
				'items'        => $items,
				'messages'     => $messages,
				// "Nothing to send back" replaces the empty approved line for a request whose items stay with the customer.
				'help'         => '' !== $send_back['no_return'] ? $send_back['no_return'] : self::status_help( $request->get_status() ),
				'instructions' => $send_back['instructions'],
				'address'      => $send_back['address'],
				'back_url'     => $guest ? Pages::guest_url( $page_id ) : Pages::account_url(),
				'back_label'   => $guest ? __( 'Back to your order', 'dhyan-returns' ) : __( 'All returns', 'dhyan-returns' ),
				'end_session'  => $guest ? $this->end_session_args( $page_id ) : array(),
				// Ownership was checked by the caller; only a request still waiting for review can be cancelled.
				'cancel'       => Status::REQUESTED === $request->get_status() ? $this->cancel_args( $request, $context, $page_id ) : array(),
				// The return label / instructions file (M15): a download form while the request is approved or received.
				'label'        => self::label_args( $request ),
			)
		);
	}

	/**
	 * Short "what happens next" line for the request page ('' for none).
	 *
	 * @param string $status Status::* code.
	 */
	private static function status_help( string $status ): string {
		switch ( $status ) {
			case Status::REQUESTED:
				return __( 'We will review your request and email you the next steps.', 'dhyan-returns' );
			case Status::RECEIVED:
				return __( 'We have received your items and will email you when your request is complete.', 'dhyan-returns' );
			default:
				return '';
		}
	}

	/**
	 * Values for the return label download form (M15): empty unless the
	 * request is approved or received and has a file.
	 *
	 * @param ReturnRequest $request Request.
	 * @return array<string, string>
	 */
	private static function label_args( ReturnRequest $request ): array {
		if ( ! LabelRules::customer_may_download( $request->get_status() ) || null === LabelService::label( $request ) ) {
			return array();
		}

		return array(
			'action_url' => Pages::handler_url(),
			'action'     => LabelDownload::ACTION,
			'nonce'      => wp_create_nonce( LabelDownload::nonce_action( $request->get_public_id() ) ),
			'request'    => $request->get_public_id(),
		);
	}

	/**
	 * Values for the "Cancel request" form.
	 *
	 * @param ReturnRequest $request Request.
	 * @param string        $context Handlers::CONTEXT_*.
	 * @param int           $page_id Guest page ID.
	 * @return array{action_url: string, action: string, nonce: string, request: string, context: string, page_id: int}
	 */
	private function cancel_args( ReturnRequest $request, string $context, int $page_id ): array {
		return array(
			'action_url' => Pages::handler_url(),
			'action'     => Handlers::ACTION_CANCEL,
			'nonce'      => wp_create_nonce( Handlers::cancel_nonce_action( $request->get_public_id() ) ),
			'request'    => $request->get_public_id(),
			'context'    => $context,
			'page_id'    => $page_id,
		);
	}

	/**
	 * Existing requests of an order, for the request form.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $context Handlers::CONTEXT_*.
	 * @param int       $page_id Guest page ID.
	 * @return array<int, array{number: string, date: string, status: string, url: string}>
	 */
	private function order_requests( \WC_Order $order, string $context, int $page_id ): array {
		$rows = array();
		foreach ( $this->requests->find_by_order_id( (int) $order->get_id() ) as $request ) {
			$rows[] = array(
				'number' => $request->get_number(),
				'date'   => self::format_date( $request->get_created_at() ),
				'status' => Labels::status( $request->get_status() ),
				'url'    => Handlers::CONTEXT_GUEST === $context
					? add_query_arg( Pages::REQUEST_ARG, $request->get_public_id(), Pages::guest_url( $page_id ) )
					: Pages::account_url( $request->get_public_id() ),
			);
		}

		return $rows;
	}

	/**
	 * Values for the "End session" form.
	 *
	 * @param int $page_id Guest page ID.
	 * @return array{action_url: string, action: string, nonce: string, page_id: int}
	 */
	private function end_session_args( int $page_id ): array {
		return array(
			'action_url' => Pages::handler_url(),
			'action'     => Handlers::ACTION_END_SESSION,
			'nonce'      => wp_create_nonce( Handlers::ACTION_END_SESSION ),
			'page_id'    => $page_id,
		);
	}

	/**
	 * The generic "not found" notice (same for "does not exist" and "not yours").
	 *
	 * @param string $back_url Where to go back to.
	 */
	private function not_found( string $back_url ): void {
		$this->notice_list( array( (array) Labels::notice( Notices::NOT_FOUND ) ) );
		echo '<p class="dhyan-returns-back"><a href="' . esc_url( $back_url ) . '">' . esc_html__( 'Back to returns', 'dhyan-returns' ) . '</a></p>';
	}

	/**
	 * Notices from the query string.
	 */
	private function notices(): void {
		$this->notice_list( self::query_notices() );
	}

	/**
	 * Render notices and an error summary.
	 *
	 * @param array<int, array{type?: string, text?: string}> $notices Notices.
	 * @param array<int, array{text: string, href: string}>   $errors  Error summary.
	 */
	private function notice_list( array $notices, array $errors = array() ): void {
		$clean = array();
		foreach ( $notices as $notice ) {
			if ( isset( $notice['type'], $notice['text'] ) ) {
				$clean[] = array(
					'type' => (string) $notice['type'],
					'text' => (string) $notice['text'],
				);
			}
		}

		if ( array() === $clean && array() === $errors ) {
			return;
		}

		$this->render(
			'portal/notices.php',
			array(
				'notices' => $clean,
				'errors'  => $errors,
			)
		);
	}

	/**
	 * Render a template (theme override first).
	 *
	 * @param string               $template Template name under templates/.
	 * @param array<string, mixed> $args     Values.
	 */
	private function render( string $template, array $args ): void {
		wc_get_template( $template, $args, self::TEMPLATE_PATH, DHYAN_RETURNS_PATH . 'templates/' );
	}

	/**
	 * Orders of a customer, newest first (WooCommerce CRUD; works with HPOS on and off).
	 *
	 * @param int                  $customer_id Customer ID (no query when 0).
	 * @param array<string, mixed> $args        Extra wc_get_orders() arguments.
	 * @return array<int, mixed> Orders or IDs, as wc_get_orders() returns them.
	 */
	private static function query_orders( int $customer_id, array $args ): array {
		if ( $customer_id < 1 ) {
			return array();
		}

		$found = wc_get_orders(
			array_merge(
				array(
					'customer_id' => $customer_id,
					'type'        => 'shop_order',
					'orderby'     => 'date',
					'order'       => 'DESC',
				),
				$args
			)
		);

		return is_array( $found ) ? array_values( $found ) : array();
	}

	/**
	 * A loaded order, memoised for one list.
	 *
	 * @param int                        $order_id Order ID.
	 * @param array<int, \WC_Order|null> $cache    Memo.
	 */
	private function order( int $order_id, array &$cache ): ?\WC_Order {
		if ( ! array_key_exists( $order_id, $cache ) ) {
			$order              = wc_get_order( $order_id );
			$cache[ $order_id ] = $order instanceof \WC_Order ? $order : null;
		}

		return $cache[ $order_id ];
	}

	/**
	 * The notice named in the query string.
	 *
	 * @return array<int, array{type: string, text: string}>
	 */
	private static function query_notices(): array {
		$notice = Labels::notice( Notices::parse_notice( self::query_arg( Notices::QUERY_ARG ) ) );

		return null === $notice ? array() : array( $notice );
	}

	/**
	 * Field an error points to ('' for errors about the whole form).
	 *
	 * @param string   $code     Error code.
	 * @param int      $item_id  Order item ID (0 if none).
	 * @param int[]    $item_ids Order item IDs on the form.
	 * @param Settings $settings Settings.
	 */
	private static function error_field( string $code, int $item_id, array $item_ids, Settings $settings ): string {
		switch ( $code ) {
			case RequestValidator::ERROR_RESOLUTION_INVALID:
				return self::resolution_field( $settings );
			case RequestValidator::ERROR_REASON_INVALID:
				return $item_id > 0 ? self::field_id( 'reason', $item_id ) : '';
			case RequestValidator::ERROR_COMMENT_TOO_LONG:
				return $item_id > 0 ? self::field_id( 'comment', $item_id ) : '';
			case RequestValidator::ERROR_QTY_INVALID:
			case RequestValidator::ERROR_QTY_TOO_HIGH:
			case RequestValidator::ERROR_NOT_RETURNABLE:
			case RequestValidator::ERROR_DUPLICATE_ITEM:
				return $item_id > 0 ? self::field_id( 'qty', $item_id ) : '';
			case RequestValidator::ERROR_NO_ITEMS:
				return array() === $item_ids ? '' : self::field_id( 'qty', (int) $item_ids[0] );
			default:
				return '';
		}
	}

	/**
	 * ID of the first resolution radio (the error target of the group).
	 *
	 * @param Settings $settings Settings.
	 */
	private static function resolution_field( Settings $settings ): string {
		$allowed = $settings->get_allowed_resolutions();

		return 'dhyan-returns-resolution-' . ( $allowed[0] ?? 'refund' );
	}

	/**
	 * HTML ID of a line field.
	 *
	 * @param string $field   qty, reason or comment.
	 * @param int    $item_id Order item ID.
	 */
	private static function field_id( string $field, int $item_id ): string {
		return 'dhyan-returns-' . $field . '-' . $item_id;
	}

	/**
	 * Permalink of the policy page ('' if none).
	 *
	 * @param Settings $settings Settings.
	 */
	private static function policy_url( Settings $settings ): string {
		$page_id = $settings->get_policy_page_id();
		$url     = $page_id > 0 && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : false;

		return is_string( $url ) ? $url : '';
	}

	/**
	 * A date in the site's date format and timezone.
	 *
	 * @param DateTimeImmutable $date Date (UTC).
	 */
	private static function format_date( DateTimeImmutable $date ): string {
		return (string) wp_date( (string) wc_date_format(), $date->getTimestamp() );
	}

	/**
	 * Now (UTC).
	 */
	private static function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A display-only query value, sanitized ('' when missing or not a string).
	 *
	 * @param string $key Query key.
	 */
	private static function query_arg( string $key ): string {
		$query = self::query_args();

		return isset( $query[ $key ] ) && is_string( $query[ $key ] ) ? $query[ $key ] : '';
	}

	/**
	 * The refill key from the query string ('' when missing or malformed).
	 */
	private static function refill_key(): string {
		$raw = self::query_arg( FormRefill::QUERY_ARG );

		return FormRefill::is_key( $raw ) ? $raw : '';
	}

	/**
	 * The link token from the query string: null when there is none, '' when
	 * it is malformed, otherwise the token.
	 */
	private static function query_token(): ?string {
		$query = self::query_args();
		if ( ! isset( $query[ Pages::TOKEN_ARG ] ) ) {
			return null;
		}

		return is_string( $query[ Pages::TOKEN_ARG ] ) && Token::is_valid( $query[ Pages::TOKEN_ARG ] ) ? $query[ Pages::TOKEN_ARG ] : '';
	}

	/**
	 * The portal page's query string, unslashed and sanitized when read
	 * (`sanitize_text_field()` on every value). The only place the portal
	 * reads `$_GET`.
	 *
	 * No nonce: these values only choose what is displayed (an allow-listed
	 * notice, the visitor's own form refill, a link token that is put into
	 * the "Continue" form). Nothing is changed by a GET: redeeming a token,
	 * submitting and cancelling are POSTs with their own nonces (Handlers).
	 *
	 * @return array<string|int, mixed>
	 */
	private static function query_args(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display (allow-listed notice, own form refill, link token shown in the "Continue" form); changes nothing. Values sanitized here, allow-listed by the callers.
		$query = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );

		return is_array( $query ) ? $query : array();
	}
}
