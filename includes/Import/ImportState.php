<?php
/**
 * Progress and results of the current import.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

defined( 'ABSPATH' ) || exit;

/**
 * One import run (M17): source, mode (preview or import), progress, the
 * count per outcome, every skip reason with up to SAMPLES order IDs, and the
 * first PREVIEW_ROWS planned requests. Stored in one option that is not
 * autoloaded (`dhyan_returns_import_state`; removed with the plugin's other
 * options on uninstall). The counting is plain PHP and unit-tested.
 *
 * `read = imported + already + skipped` holds after every record.
 */
final class ImportState {

	public const OPTION = 'dhyan_returns_import_state';

	public const MODE_PREVIEW = 'preview';
	public const MODE_IMPORT  = 'import';

	public const RUNNING   = 'running';
	public const DONE      = 'done';
	public const CANCELLED = 'cancelled';

	/** The order was busy (another change held its lock); a new run imports it. */
	public const SKIP_BUSY = 'busy';

	/** Storing failed and was rolled back; a new run tries again. */
	public const SKIP_FAILED = 'failed';

	/** Order IDs kept per skip reason. */
	public const SAMPLES = 50;

	/** Planned requests kept for the preview table. */
	public const PREVIEW_ROWS = 20;

	/**
	 * Values.
	 *
	 * @var array{run: string, source: string, mode: string, status: string, cursor: array{stream: int, offset: int, last_id: int}, read: int, imported: int, already: int, skipped: array<string, int>, samples: array<string, int[]>, rows: array<int, array{order_id: int, type: string, status: string, resolution: string, items: int}>, started: int, finished: int}
	 */
	private array $values;

	/**
	 * Use start() or from_array().
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function __construct( array $values ) {
		$this->values = self::normalise( $values );
	}

	/**
	 * A new run.
	 *
	 * @param string $run    Random run ID.
	 * @param string $source Source ID.
	 * @param string $mode   MODE_PREVIEW or MODE_IMPORT.
	 * @param int    $now    Unix time.
	 */
	public static function start( string $run, string $source, string $mode, int $now ): self {
		return new self(
			array(
				'run'     => $run,
				'source'  => $source,
				'mode'    => $mode,
				'status'  => self::RUNNING,
				'started' => $now,
			)
		);
	}

	/**
	 * From the stored option (an empty state for anything unusable).
	 *
	 * @param mixed $value Stored value.
	 */
	public static function from_array( $value ): ?self {
		if ( ! is_array( $value ) || ! is_string( $value['run'] ?? null ) || '' === $value['run'] ) {
			return null;
		}

		return new self( $value );
	}

	/**
	 * Stored values.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->values;
	}

	/**
	 * Count an imported record (or, in a preview, one that would be).
	 *
	 * @param ImportPlan $plan Plan.
	 */
	public function count_imported( ImportPlan $plan ): void {
		++$this->values['read'];
		++$this->values['imported'];
		if ( count( $this->values['rows'] ) < self::PREVIEW_ROWS ) {
			$this->values['rows'][] = array(
				'order_id'   => $plan->order_id,
				'type'       => $plan->type,
				'status'     => $plan->status,
				'resolution' => $plan->resolution,
				'items'      => count( $plan->items ),
			);
		}
	}

	/**
	 * Count a record imported by an earlier run.
	 */
	public function count_already(): void {
		++$this->values['read'];
		++$this->values['already'];
	}

	/**
	 * Count a skipped record.
	 *
	 * @param string $reason   Skip reason.
	 * @param int    $order_id Order ID.
	 */
	public function count_skipped( string $reason, int $order_id ): void {
		++$this->values['read'];
		$this->values['skipped'][ $reason ] = ( $this->values['skipped'][ $reason ] ?? 0 ) + 1;

		$samples = $this->values['samples'][ $reason ] ?? array();
		if ( $order_id > 0 && count( $samples ) < self::SAMPLES && ! in_array( $order_id, $samples, true ) ) {
			$samples[] = $order_id;
		}
		$this->values['samples'][ $reason ] = $samples;
	}

	/**
	 * Move on.
	 *
	 * @param array<string, mixed> $cursor Cursor (Cursor::normalise() shape).
	 * @param bool                 $done   Whether the source is read to the end.
	 * @param int                  $now    Unix time.
	 */
	public function advance( array $cursor, bool $done, int $now ): void {
		$this->values['cursor'] = Cursor::normalise( $cursor );
		if ( $done ) {
			$this->values['status']   = self::DONE;
			$this->values['finished'] = $now;
		}
	}

	/**
	 * Stop scheduling.
	 *
	 * @param int $now Unix time.
	 */
	public function cancel( int $now ): void {
		if ( self::RUNNING === $this->values['status'] ) {
			$this->values['status']   = self::CANCELLED;
			$this->values['finished'] = $now;
		}
	}

	/**
	 * Run ID.
	 */
	public function run(): string {
		return $this->values['run'];
	}

	/**
	 * Source ID.
	 */
	public function source(): string {
		return $this->values['source'];
	}

	/**
	 * MODE_PREVIEW or MODE_IMPORT.
	 */
	public function mode(): string {
		return $this->values['mode'];
	}

	/**
	 * Whether this is a dry run.
	 */
	public function is_preview(): bool {
		return self::MODE_PREVIEW === $this->values['mode'];
	}

	/**
	 * RUNNING, DONE or CANCELLED.
	 */
	public function status(): string {
		return $this->values['status'];
	}

	/**
	 * Whether more batches are due.
	 */
	public function is_running(): bool {
		return self::RUNNING === $this->values['status'];
	}

	/**
	 * Whether a batch of run `$run` may store its result over `$stored` (the
	 * state as stored right now): only while that run is still the stored one
	 * and still running. A run cancelled, cleared or replaced while the batch
	 * ran keeps what was stored.
	 *
	 * @param ImportState|null $stored State read just before saving.
	 * @param string           $run    Run ID of the batch.
	 */
	public static function may_save( ?ImportState $stored, string $run ): bool {
		return null !== $stored && '' !== $run && $run === $stored->run() && $stored->is_running();
	}

	/**
	 * Cursor.
	 *
	 * @return array{stream: int, offset: int, last_id: int}
	 */
	public function cursor(): array {
		return $this->values['cursor'];
	}

	/**
	 * Records read.
	 */
	public function read(): int {
		return $this->values['read'];
	}

	/**
	 * Records imported (preview: that would be).
	 */
	public function imported(): int {
		return $this->values['imported'];
	}

	/**
	 * Records imported earlier.
	 */
	public function already(): int {
		return $this->values['already'];
	}

	/**
	 * Count per skip reason.
	 *
	 * @return array<string, int>
	 */
	public function skipped(): array {
		return $this->values['skipped'];
	}

	/**
	 * All skipped records.
	 */
	public function skipped_total(): int {
		return array_sum( $this->values['skipped'] );
	}

	/**
	 * Sample order IDs of a skip reason.
	 *
	 * @param string $reason Reason.
	 * @return int[]
	 */
	public function samples( string $reason ): array {
		return $this->values['samples'][ $reason ] ?? array();
	}

	/**
	 * The first planned requests.
	 *
	 * @return array<int, array{order_id: int, type: string, status: string, resolution: string, items: int}>
	 */
	public function rows(): array {
		return $this->values['rows'];
	}

	/**
	 * Start time.
	 */
	public function started(): int {
		return $this->values['started'];
	}

	/**
	 * End time (0 while running).
	 */
	public function finished(): int {
		return $this->values['finished'];
	}

	/**
	 * Every value with its type, unknown keys dropped.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return array{run: string, source: string, mode: string, status: string, cursor: array{stream: int, offset: int, last_id: int}, read: int, imported: int, already: int, skipped: array<string, int>, samples: array<string, int[]>, rows: array<int, array{order_id: int, type: string, status: string, resolution: string, items: int}>, started: int, finished: int}
	 */
	private static function normalise( array $values ): array {
		$skipped = array();
		foreach ( is_array( $values['skipped'] ?? null ) ? $values['skipped'] : array() as $reason => $count ) {
			if ( is_string( $reason ) && is_int( $count ) && $count > 0 ) {
				$skipped[ $reason ] = $count;
			}
		}
		$samples = array();
		foreach ( is_array( $values['samples'] ?? null ) ? $values['samples'] : array() as $reason => $ids ) {
			if ( is_string( $reason ) && is_array( $ids ) ) {
				$samples[ $reason ] = array_slice( array_values( array_filter( $ids, static fn( $id ): bool => is_int( $id ) && $id > 0 ) ), 0, self::SAMPLES );
			}
		}
		$rows = array();
		foreach ( is_array( $values['rows'] ?? null ) ? $values['rows'] : array() as $row ) {
			if ( is_array( $row ) && count( $rows ) < self::PREVIEW_ROWS ) {
				$rows[] = array(
					'order_id'   => is_int( $row['order_id'] ?? null ) ? $row['order_id'] : 0,
					'type'       => is_string( $row['type'] ?? null ) ? $row['type'] : '',
					'status'     => is_string( $row['status'] ?? null ) ? $row['status'] : '',
					'resolution' => is_string( $row['resolution'] ?? null ) ? $row['resolution'] : '',
					'items'      => is_int( $row['items'] ?? null ) ? $row['items'] : 0,
				);
			}
		}
		$mode   = $values['mode'] ?? '';
		$status = $values['status'] ?? '';

		return array(
			'run'      => is_string( $values['run'] ?? null ) ? $values['run'] : '',
			'source'   => is_string( $values['source'] ?? null ) ? $values['source'] : '',
			'mode'     => self::MODE_IMPORT === $mode ? self::MODE_IMPORT : self::MODE_PREVIEW,
			'status'   => in_array( $status, array( self::RUNNING, self::DONE, self::CANCELLED ), true ) ? $status : self::DONE,
			// A state stored before `last_id` existed reads as last_id 0 (a plain offset).
			'cursor'   => Cursor::normalise( $values['cursor'] ?? null ),
			'read'     => is_int( $values['read'] ?? null ) ? max( 0, $values['read'] ) : 0,
			'imported' => is_int( $values['imported'] ?? null ) ? max( 0, $values['imported'] ) : 0,
			'already'  => is_int( $values['already'] ?? null ) ? max( 0, $values['already'] ) : 0,
			'skipped'  => $skipped,
			'samples'  => $samples,
			'rows'     => $rows,
			'started'  => is_int( $values['started'] ?? null ) ? $values['started'] : 0,
			'finished' => is_int( $values['finished'] ?? null ) ? $values['finished'] : 0,
		);
	}
}
