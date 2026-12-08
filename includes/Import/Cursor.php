<?php
/**
 * Where an import stopped reading, and how the next batch finds its place.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

defined( 'ABSPATH' ) || exit;

/**
 * The read position of a run (M17): the stream (meta key) being read, the
 * number of orders read from it (`offset`), and the last order ID read
 * (`last_id`). Plain PHP, unit-tested.
 *
 * Every stream is a list of order IDs, oldest first. An offset alone breaks
 * when the list changes between two batches: an order read before that is
 * trashed, deleted or loses its data moves every later order one place up,
 * and the next batch would skip one; an older order that gains data moves
 * them one place down, and one order would be read twice. So each batch
 * reads again from `offset - limit` and drops every ID up to `last_id`:
 * up to `limit` removals between two batches cost nothing, and orders added
 * later have higher IDs and are never read twice. (`wc_get_orders()` has no
 * ID range argument, which would make the rewind unnecessary.)
 *
 * A cursor stored before `last_id` existed has `last_id` 0: it is read as
 * a plain offset, without the rewind.
 */
final class Cursor {

	/**
	 * The start of a run.
	 *
	 * @return array{stream: int, offset: int, last_id: int}
	 */
	public static function start(): array {
		return array(
			'stream'  => 0,
			'offset'  => 0,
			'last_id' => 0,
		);
	}

	/**
	 * A stored cursor with every value checked (missing or invalid values are 0).
	 *
	 * @param mixed $value Stored value.
	 * @return array{stream: int, offset: int, last_id: int}
	 */
	public static function normalise( $value ): array {
		$value = is_array( $value ) ? $value : array();

		return array(
			'stream'  => is_int( $value['stream'] ?? null ) ? max( 0, $value['stream'] ) : 0,
			'offset'  => is_int( $value['offset'] ?? null ) ? max( 0, $value['offset'] ) : 0,
			'last_id' => is_int( $value['last_id'] ?? null ) ? max( 0, $value['last_id'] ) : 0,
		);
	}

	/**
	 * The next order IDs: up to `$limit`, stream by stream (a stream read to
	 * the end hands over to the next one in the same call).
	 *
	 * @param callable             $fetch   Order IDs of a stream, oldest first: fn( stream, offset, limit ): int[].
	 * @param int                  $streams Number of streams.
	 * @param array<string, mixed> $cursor  Where the previous batch stopped.
	 * @param int                  $limit   Orders per batch (1 to 200).
	 * @phpstan-param callable(int, int, int): array<int, int> $fetch
	 * @return array{ids: array<int, array{stream: int, id: int}>, cursor: array{stream: int, offset: int, last_id: int}, done: bool}
	 */
	public static function next( callable $fetch, int $streams, array $cursor, int $limit ): array {
		$cursor    = self::normalise( $cursor );
		$stream    = $cursor['stream'];
		$offset    = $cursor['offset'];
		$last_id   = $cursor['last_id'];
		$limit     = max( 1, min( 200, $limit ) );
		$remaining = $limit;
		$ids       = array();

		while ( $remaining > 0 && $stream < $streams ) {
			// Read again from up to $limit places back (none for a cursor without last_id).
			$start = $last_id > 0 ? max( 0, $offset - $limit ) : $offset;
			$size  = ( $offset - $start ) + $remaining;
			$found = array_values( $fetch( $stream, $start, $size ) );

			$taken    = 0;
			$position = $start;
			$stopped  = false;
			foreach ( $found as $index => $id ) {
				if ( $taken >= $remaining ) {
					$stopped = true;
					break;
				}
				$position = $start + $index + 1;
				$id       = (int) $id;
				if ( $id <= $last_id ) {
					continue;
				}
				$ids[]   = array(
					'stream' => $stream,
					'id'     => $id,
				);
				$last_id = $id;
				++$taken;
			}
			$remaining -= $taken;

			if ( ! $stopped && count( $found ) < $size ) {
				// This stream is read to the end: go on with the next one in the same batch.
				++$stream;
				$offset  = 0;
				$last_id = 0;
				continue;
			}

			$offset = $position;
		}

		return array(
			'ids'    => $ids,
			'cursor' => array(
				'stream'  => $stream,
				'offset'  => $offset,
				'last_id' => $last_id,
			),
			'done'   => $stream >= $streams,
		);
	}
}
