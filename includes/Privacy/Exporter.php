<?php
/**
 * Personal data exporter for WordPress's privacy tools.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Admin\Texts;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Portal\Labels;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * "Dhyan Returns — return requests" in Tools → Export Personal Data.
 *
 * WordPress calls export( $email, $page ) for page 1, 2, … until `done`.
 * Each page holds at most 50 of the subject's requests (Subject), ordered by
 * ID, read with one query on the customer_email / customer_id indexes;
 * anonymised requests hold no personal data and are not exported. Orders
 * are read through WooCommerce CRUD for the order number and product names.
 */
final class Exporter {

	/** Requests per page. */
	public const PER_PAGE = 50;

	/** Key in WordPress's list of exporters. */
	public const KEY = 'dhyan-returns';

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
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests Request storage.
	 * @param ItemRepository|null    $items    Item storage.
	 * @param EventRepository|null   $events   Event storage.
	 */
	public function __construct( ?RequestRepository $requests = null, ?ItemRepository $items = null, ?EventRepository $events = null ) {
		$this->requests = $requests ?? new RequestRepository();
		$this->items    = $items ?? new ItemRepository();
		$this->events   = $events ?? new EventRepository();
	}

	/**
	 * Hooked to `wp_privacy_personal_data_exporters`.
	 *
	 * @param mixed $exporters Exporters registered so far.
	 * @return array<int|string, mixed>
	 */
	public static function register( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Dhyan Returns — return requests', 'dhyan-returns' ),
			'callback'               => array( self::class, 'callback' ),
		);

		return $exporters;
	}

	/**
	 * The exporter callback WordPress calls.
	 *
	 * @param mixed $email_address Email address of the request.
	 * @param mixed $page          Page, 1-based.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function callback( $email_address, $page = 1 ): array {
		return ( new self() )->export( $email_address, $page );
	}

	/**
	 * One page of the export.
	 *
	 * @param mixed $email_address Email address of the request.
	 * @param mixed $page          Page, 1-based.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export( $email_address, $page = 1 ): array {
		$subject = Subject::from_email( $email_address );
		if ( null === $subject ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page     = is_numeric( $page ) ? max( 1, (int) $page ) : 1;
		$requests = $this->requests->find_for_subject( $subject->get_email(), $subject->get_user_id(), self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$reasons  = $this->reason_labels();
		$data     = array();

		foreach ( $requests as $request ) {
			if ( $subject->matches( $request ) ) {
				$data[] = $this->item( $request, $reasons );
			}
		}

		return array(
			'data' => $data,
			'done' => count( $requests ) < self::PER_PAGE,
		);
	}

	/**
	 * The export item of one request.
	 *
	 * @param ReturnRequest         $request Request.
	 * @param array<string, string> $reasons Reason code => label.
	 * @return array<string, mixed>
	 */
	private function item( ReturnRequest $request, array $reasons ): array {
		$order     = wc_get_order( $request->get_order_id() );
		$order     = $order instanceof \WC_Order ? $order : null;
		$closed_at = $request->get_closed_at();

		$fields = array(
			self::field( __( 'Return request', 'dhyan-returns' ), $request->get_number() ),
			self::field( __( 'Order', 'dhyan-returns' ), null !== $order ? $order->get_order_number() : (string) $request->get_order_id() ),
			self::field( __( 'Type', 'dhyan-returns' ), Texts::type( $request->get_type() ) ),
			self::field( __( 'Status', 'dhyan-returns' ), Labels::status( $request->get_status() ) ),
			self::field( __( 'Outcome', 'dhyan-returns' ), Labels::resolution( $request->get_resolution() ) ),
			self::field( __( 'Requested on', 'dhyan-returns' ), Texts::date_time( $request->get_created_at() ) ),
			self::field( __( 'Closed on', 'dhyan-returns' ), null !== $closed_at ? Texts::date_time( $closed_at ) : '' ),
			self::field( __( 'Email address', 'dhyan-returns' ), $request->get_customer_email() ),
		);

		// The return label / instructions file the store attached (M15): mentioned, not included.
		$label = \DhyanSoftware\Returns\Files\LabelRules::from_data( $request->get_data() );
		if ( null !== $label ) {
			$fields[] = self::field(
				__( 'Return label or instructions file', 'dhyan-returns' ),
				sprintf(
					/* translators: %s: file type, for example PDF. */
					__( 'A %s file attached by the store (not included in this export; download it from your return request page while the request is approved or received).', 'dhyan-returns' ),
					strtoupper( \DhyanSoftware\Returns\Files\LabelRules::EXTENSIONS[ $label['type'] ] ?? '' )
				)
			);
		}

		$lines = array();
		foreach ( $this->items->find_by_request( $request->get_id() ) as $item ) {
			$name = '';
			if ( null !== $order ) {
				$order_item = $order->get_item( $item->get_order_item_id() );
				$name       = $order_item instanceof \WC_Order_Item ? (string) $order_item->get_name() : '';
			}
			if ( '' === $name ) {
				/* translators: %d: WooCommerce order item ID. */
				$name = sprintf( __( 'Order item %d', 'dhyan-returns' ), $item->get_order_item_id() );
			}

			$code    = $item->get_reason_code();
			$reason  = '' === $code ? __( 'No reason given', 'dhyan-returns' ) : ( $reasons[ $code ] ?? $code );
			$lines[] = self::field(
				__( 'Item', 'dhyan-returns' ),
				/* translators: 1: product name, 2: quantity, 3: return reason. */
				sprintf( __( '%1$s — quantity %2$d — reason: %3$s', 'dhyan-returns' ), $name, $item->get_qty(), $reason )
			);
			$lines[] = self::field( __( 'Your comment', 'dhyan-returns' ), $item->get_comment() );
		}

		$history = array();
		foreach ( ExportItem::customer_events( $this->events->find_by_request( $request->get_id() ) ) as $event ) {
			$text = self::event_text( $event );
			if ( '' !== $text ) {
				/* translators: %s: date and time of the update. */
				$history[] = self::field( sprintf( __( 'Update, %s', 'dhyan-returns' ), Texts::date_time( $event->get_created_at() ) ), $text );
			}
		}

		return ExportItem::build( $request->get_id(), __( 'Return requests', 'dhyan-returns' ), $fields, $lines, $history );
	}

	/**
	 * The text of a customer-visible event.
	 *
	 * @param RequestEvent $event Event.
	 */
	private static function event_text( RequestEvent $event ): string {
		if ( RequestEvent::TYPE_STATUS === $event->get_type() ) {
			$to = $event->get_data()['to'] ?? '';

			/* translators: %s: request status, for example Approved. */
			return is_string( $to ) && '' !== $to ? sprintf( __( 'Status: %s', 'dhyan-returns' ), Labels::status( $to ) ) : '';
		}

		return $event->get_body();
	}

	/**
	 * Reason code => label from the settings.
	 *
	 * @return array<string, string>
	 */
	private function reason_labels(): array {
		$labels = array();
		foreach ( ( new SettingsStore() )->get()->get_reasons() as $reason ) {
			$labels[ $reason['code'] ] = $reason['label'];
		}

		return $labels;
	}

	/**
	 * One name/value pair.
	 *
	 * @param string $name  Name.
	 * @param string $value Plain text value.
	 * @return array{name: string, value: string}
	 */
	private static function field( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
