<?php
/**
 * A returns plugin whose data can be imported.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

defined( 'ABSPATH' ) || exit;

/**
 * One source of the importer (M17). A source only reads: it never writes,
 * changes or deletes the other plugin's data or files (a unit test checks
 * the source classes for write calls). Every string it hands on is
 * sanitized already; the Mapper decides what becomes a request.
 *
 * A record is one entry found in the source, as a plain array:
 *
 * - `kind`: `request` (a return request), or a kind the importer does not
 *   take over (`exchange`, `cancel_order`), which is counted under that name;
 * - `order_id`, and `order` (null when the order no longer loads; the
 *   record keeps its stream's kind): currency, customer ID, billing email,
 *   line items (with the quantity ordered and refunded) and the order's
 *   refunds;
 * - `key` (the source's own key of the entry), `entry` (its values),
 *   `keep_item`, `refund_done` and `attachments` (file names).
 */
interface SourceInterface {

	/**
	 * Stable ID of the source (used in the import key and the state).
	 */
	public function id(): string;

	/**
	 * Name of the other plugin, for the screen and the request.
	 */
	public function label(): string;

	/**
	 * Number of orders that hold data of this source (0 = nothing to import).
	 */
	public function count(): int;

	/**
	 * The next records (Cursor: orders trashed or added during a run are neither skipped nor read twice).
	 *
	 * @param array<string, mixed> $cursor Where the previous batch stopped (Cursor::normalise() shape).
	 * @param int                  $limit  Orders per batch.
	 * @return array{records: array<int, array<string, mixed>>, cursor: array{stream: int, offset: int, last_id: int}, done: bool}
	 */
	public function batch( array $cursor, int $limit ): array;
}
