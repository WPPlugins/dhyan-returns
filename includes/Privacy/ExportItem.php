<?php
/**
 * Builds one item of the personal data export.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Domain\RequestEvent;

defined( 'ABSPATH' ) || exit;

/**
 * Plain PHP (no WordPress), unit-tested. The exporter resolves every label
 * and date first and passes plain text; WordPress's export renderer escapes
 * the names (esc_html) and values (wp_kses).
 *
 * Exported: the request's own fields, its lines (product name, quantity,
 * reason, the customer's comment) and the history the customer can see
 * (status changes and messages). Not exported: private merchant notes and
 * the private refund / credit / system events (decision M11-2, flagged for
 * the legal review O-10), and tokens (only hashes are stored, never the
 * links themselves).
 */
final class ExportItem {

	/** Group ID in the export. */
	public const GROUP_ID = 'dhyan-returns-requests';

	/**
	 * The events that are exported: only those visible to the customer.
	 *
	 * @param RequestEvent[] $events Events of a request.
	 * @return RequestEvent[]
	 */
	public static function customer_events( array $events ): array {
		return array_values(
			array_filter(
				$events,
				static function ( RequestEvent $event ): bool {
					return RequestEvent::VISIBILITY_CUSTOMER === $event->get_visibility();
				}
			)
		);
	}

	/**
	 * One export item.
	 *
	 * @param int                                            $request_id Request row ID (item ID request-<id>).
	 * @param string                                         $group      Group label ("Return requests").
	 * @param array<int, array{name: string, value: string}> $fields     Request fields (name => plain value; empty values are left out).
	 * @param array<int, array{name: string, value: string}> $lines      Line fields.
	 * @param array<int, array{name: string, value: string}> $history    History fields.
	 * @return array{group_id: string, group_label: string, item_id: string, data: array<int, array{name: string, value: string}>}
	 */
	public static function build( int $request_id, string $group, array $fields, array $lines, array $history ): array {
		$data = array();
		foreach ( array_merge( $fields, $lines, $history ) as $field ) {
			$name  = trim( $field['name'] );
			$value = trim( $field['value'] );
			if ( '' === $name || '' === $value ) {
				continue;
			}
			$data[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}

		return array(
			'group_id'    => self::GROUP_ID,
			'group_label' => $group,
			'item_id'     => 'request-' . max( 0, $request_id ),
			'data'        => $data,
		);
	}
}
