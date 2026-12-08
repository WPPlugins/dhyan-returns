<?php
/**
 * Base of the emails about one return request.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Email;

use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Portal\Labels;
use DhyanSoftware\Returns\Portal\Pages;
use DhyanSoftware\Returns\Settings\Settings;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * An email about one return request: `trigger( $request_id, $related_id )`
 * reads the request and its order fresh (the IDs come from the plugin's
 * actions, never an address), builds the view and sends.
 *
 * Customer emails go to `$order->get_billing_email()` as it is now.
 */
abstract class RequestEmail extends AbstractEmail {

	/**
	 * The request being sent about.
	 *
	 * @var ReturnRequest|null
	 */
	protected ?ReturnRequest $request = null;

	/**
	 * Build the email-specific view, or null to send nothing.
	 *
	 * @param ReturnRequest $request    Request (fresh).
	 * @param \WC_Order     $order      Its order.
	 * @param int           $related_id Refund or coupon ID from the action (0 when none).
	 * @return array<string, mixed>|null
	 */
	abstract protected function build( ReturnRequest $request, \WC_Order $order, int $related_id ): ?array;

	/**
	 * Send the email about a request.
	 *
	 * @param int $request_id Request ID.
	 * @param int $related_id Refund or coupon ID (refund and store credit emails), else 0.
	 * @return bool Whether WordPress accepted the email.
	 */
	public function trigger( int $request_id, int $related_id = 0 ): bool {
		$this->reset(); // Nothing from a preview or an earlier email carries over.
		$this->setup_locale();

		try {
			$request = ( new RequestRepository() )->find_by_id_fresh( $request_id );
			if ( null === $request ) {
				Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: its return request no longer exists.' );
				return false;
			}

			$order = wc_get_order( $request->get_order_id() );
			if ( ! $order instanceof \WC_Order ) {
				Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the order of its return request no longer exists.' );
				return false;
			}

			$this->request = $request;
			$this->object  = $order;

			if ( $this->for_customer() ) {
				$this->billing_email = self::billing_email_of( $order );
				if ( '' === $this->billing_email ) {
					Emails::log( 'A Dhyan Returns email (' . $this->id . ') was not sent: the order has no valid billing email.' );
					return false;
				}
				$this->recipient = $this->billing_email;
			}

			$date               = $order->get_date_created();
			$this->placeholders = array_merge(
				$this->placeholders,
				Triggers::placeholders( (string) $order->get_order_number(), null !== $date ? (string) wc_format_datetime( $date ) : '', $request->get_number() )
			);

			$view = $this->build( $request, $order, $related_id );
			if ( null === $view ) {
				return false;
			}

			$this->view = array_merge( $this->common_view( $request, $order ), $view );

			return $this->deliver();
		} finally {
			$this->restore_locale();
			$this->reset();
		}
	}

	/**
	 * The request being sent about (null outside a send).
	 */
	public function get_request(): ?ReturnRequest {
		return $this->request;
	}

	/**
	 * Forget the last request too.
	 */
	protected function reset(): void {
		parent::reset();
		$this->request = null;
	}

	/**
	 * Whether this send uses the withdrawal wording (`Wording`): one of the six
	 * emails, about a `withdrawal` request. Never in a preview.
	 */
	public function uses_withdrawal_wording(): bool {
		return null !== $this->request && Wording::uses_withdrawal_wording( static::SLUG, $this->request->get_type() );
	}

	/**
	 * WooCommerce's option read. While a withdrawal is being sent, the subject
	 * and heading are chosen by `Wording::pick()`: the withdrawal field, else
	 * the merchant's own saved subject / heading, else the withdrawal default.
	 * `WC_Email::get_subject()` / `get_heading()` and their
	 * `woocommerce_email_subject_*` / `woocommerce_email_heading_*` filters
	 * work as for any email; WooCommerce's `woocommerce_email_get_option`
	 * filter sees the keys `subject_withdrawal` / `heading_withdrawal` and
	 * `subject` / `heading` for that send. Everything else is WooCommerce's own read.
	 *
	 * @param string $key         Option key.
	 * @param mixed  $empty_value Value used when the saved one is empty.
	 * @return mixed
	 */
	public function get_option( $key, $empty_value = null ) {
		if ( ( 'subject' === $key || 'heading' === $key ) && $this->uses_withdrawal_wording() ) {
			$subject = 'subject' === $key;

			return Wording::pick(
				(string) parent::get_option( $subject ? Wording::SUBJECT_FIELD : Wording::HEADING_FIELD, '' ),
				(string) parent::get_option( $key, '' ),
				$subject ? Wording::withdrawal_subject( static::SLUG ) : Wording::withdrawal_heading( static::SLUG )
			);
		}

		return parent::get_option( $key, $empty_value );
	}

	/**
	 * WooCommerce's fields, plus a subject and a heading for withdrawals on the
	 * six emails with withdrawal wording (right after the heading field).
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		if ( ! Wording::is_type_aware( static::SLUG ) ) {
			return;
		}

		/* translators: %s: list of placeholders, for example {request_number}. */
		$placeholders = sprintf( __( 'Available placeholders: %s', 'dhyan-returns' ), '<code>' . implode( '</code>, <code>', array_map( 'esc_html', array_keys( $this->placeholders ) ) ) . '</code>' );
		$added        = array(
			Wording::SUBJECT_FIELD => array(
				'title'       => __( 'Subject for a withdrawal', 'dhyan-returns' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => __( 'Used instead of the subject above when the request is a withdrawal recorded from WooCommerce\'s order withdrawal. Leave empty to use your own subject above, or the default shown here if you never changed it. The email preview shows the normal (return) wording only.', 'dhyan-returns' ) . ' ' . $placeholders,
				'placeholder' => Wording::withdrawal_subject( static::SLUG ),
				'default'     => '',
			),
			Wording::HEADING_FIELD => array(
				'title'       => __( 'Email heading for a withdrawal', 'dhyan-returns' ),
				'type'        => 'text',
				'desc_tip'    => true,
				'description' => __( 'Used instead of the heading above when the request is a withdrawal recorded from WooCommerce\'s order withdrawal. Leave empty to use your own heading above, or the default shown here if you never changed it. The email preview shows the normal (return) wording only.', 'dhyan-returns' ) . ' ' . $placeholders,
				'placeholder' => Wording::withdrawal_heading( static::SLUG ),
				'default'     => '',
			),
		);

		$fields = array();
		foreach ( $this->form_fields as $name => $field ) {
			$fields[ $name ] = $field;
			if ( 'heading' === $name ) {
				$fields += $added;
			}
		}

		$this->form_fields = $fields + $added;
	}

	/**
	 * Values every request email has.
	 *
	 * @param ReturnRequest $request Request.
	 * @param \WC_Order     $order   Order.
	 * @return array<string, mixed>
	 */
	protected function common_view( ReturnRequest $request, \WC_Order $order ): array {
		return array(
			'request_number' => $request->get_number(),
			'order_number'   => (string) $order->get_order_number(),
			'resolution'     => Labels::resolution( $request->get_resolution() ),
			'status'         => Labels::status( $request->get_status() ),
			'link'           => $this->for_customer() ? self::customer_link( $request ) : '',
			// Since 1.1.0: the request type, for the first sentence (`Wording::intro()`).
			'type'           => $request->get_type(),
		);
	}

	/**
	 * Where the customer sees the request: My Account for an account request,
	 * otherwise the guest portal page (no token: the guest asks for a fresh
	 * link there), or '' when no portal page is set.
	 *
	 * @param ReturnRequest $request Request.
	 */
	protected static function customer_link( ReturnRequest $request ): string {
		if ( $request->has_account() ) {
			return Pages::account_url( $request->get_public_id() );
		}

		$page_id = Pages::guest_page_id();
		$url     = $page_id > 0 ? get_permalink( $page_id ) : false;

		return is_string( $url ) ? $url : '';
	}

	/**
	 * The request's lines for the template.
	 *
	 * @param ReturnRequest $request       Request.
	 * @param \WC_Order     $order         Order.
	 * @param bool          $with_comments Include the customer's comments (merchant email).
	 * @return array<int, array{name: string, qty: int, reason: string, comment: string}>
	 */
	protected function items( ReturnRequest $request, \WC_Order $order, bool $with_comments = false ): array {
		$reasons = array();
		foreach ( $this->settings()->get_reasons() as $reason ) {
			$reasons[ $reason['code'] ] = $reason['label'];
		}

		$lines = array();
		foreach ( ( new ItemRepository() )->find_by_request( $request->get_id() ) as $item ) {
			$order_item = $order->get_item( $item->get_order_item_id() );
			$lines[]    = array(
				'name'    => $order_item instanceof \WC_Order_Item ? (string) $order_item->get_name() : __( 'Item', 'dhyan-returns' ),
				'qty'     => $item->get_qty(),
				'reason'  => $reasons[ $item->get_reason_code() ] ?? $item->get_reason_code(),
				'comment' => $with_comments ? $item->get_comment() : '',
			);
		}

		return $lines;
	}

	/**
	 * The customer-visible message written with the latest change to a status
	 * (the approve message, the reject reason, an exchange completion note).
	 *
	 * @param int    $request_id Request ID.
	 * @param string $to         Status.
	 */
	protected function transition_message( int $request_id, string $to ): string {
		$inside  = false;
		$message = '';

		foreach ( $this->events()->find_by_request( $request_id ) as $event ) {
			if ( RequestEvent::TYPE_STATUS === $event->get_type() ) {
				$inside = ( $event->get_data()['to'] ?? '' ) === $to;
				if ( $inside ) {
					$message = '';
				}
				continue;
			}

			if ( $inside && '' === $message && RequestEvent::TYPE_MESSAGE === $event->get_type() && RequestEvent::VISIBILITY_CUSTOMER === $event->get_visibility() ) {
				$message = $event->get_body();
			}
		}

		return $message;
	}

	/**
	 * The request's event of a type whose data has `$field` = `$id` (the
	 * latest one when `$id` is 0), or null.
	 *
	 * @param int    $request_id Request ID.
	 * @param string $type       Event type (refund or credit).
	 * @param string $field      Data field holding the WooCommerce ID.
	 * @param int    $id         WooCommerce ID from the action.
	 */
	protected function event_for( int $request_id, string $type, string $field, int $id ): ?RequestEvent {
		$found = null;
		foreach ( $this->events()->find_by_request_and_type( $request_id, $type ) as $event ) {
			if ( 0 === $id || (int) ( $event->get_data()[ $field ] ?? 0 ) === $id ) {
				$found = $event;
			}
		}

		return $found;
	}

	/**
	 * Whether a refund or a store credit is recorded for the request.
	 *
	 * @param int $request_id Request ID.
	 */
	protected function is_settled( int $request_id ): bool {
		return array() !== $this->events()->find_by_request_and_type( $request_id, RequestEvent::TYPE_REFUND )
			|| array() !== $this->events()->find_by_request_and_type( $request_id, RequestEvent::TYPE_CREDIT );
	}

	/**
	 * Settings.
	 */
	protected function settings(): Settings {
		return ( new SettingsStore() )->get();
	}

	/**
	 * Event storage.
	 */
	protected function events(): EventRepository {
		return new EventRepository();
	}

	/**
	 * Lines for previews (fake data).
	 *
	 * @return array<int, array{name: string, qty: int, reason: string, comment: string}>
	 */
	protected static function preview_items(): array {
		return array(
			array(
				'name'    => __( 'Dummy product', 'dhyan-returns' ),
				'qty'     => 1,
				'reason'  => __( 'Wrong size', 'dhyan-returns' ),
				'comment' => __( 'Example comment from the customer.', 'dhyan-returns' ),
			),
		);
	}

	/**
	 * Values every preview has.
	 *
	 * @param string $resolution Resolution code.
	 * @param string $status     Status code.
	 * @return array<string, mixed>
	 */
	protected function preview_common( string $resolution, string $status ): array {
		return array(
			'request_number' => self::PREVIEW_NUMBER,
			'order_number'   => $this->object instanceof \WC_Order ? (string) $this->object->get_order_number() : '12345',
			'resolution'     => Labels::resolution( $resolution ),
			'status'         => Labels::status( $status ),
			'link'           => $this->for_customer() ? Pages::account_url() : '',
			'items'          => self::preview_items(),
			'type'           => RequestType::POLICY_RETURN,
		);
	}
}
