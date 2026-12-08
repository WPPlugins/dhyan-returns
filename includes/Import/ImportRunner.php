<?php
/**
 * Runs an import in batches.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Import;

use DhyanSoftware\Returns\Persistence\ImportLock;
use DhyanSoftware\Returns\Privacy\Scheduler;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Batches of BATCH orders (M17). The merchant's start runs the first batch
 * in the request; Action Scheduler (group `dhyan-returns`, which ships with
 * WooCommerce) runs the next ones, and the screen's "Continue" button runs
 * one more when the queue is slow or unavailable.
 *
 * One batch at a time per site: ImportLock, a database lock that is
 * released when the connection closes, so a batch that dies never blocks
 * the next one.
 *
 * Crash safety: before a batch reads anything, a follow-up action is queued
 * for LOCK_TTL seconds later (the watchdog). A batch that finishes replaces
 * it with the next batch at once (or removes it when the run is over); a
 * batch that dies (a fatal error, a killed process) leaves it in the queue,
 * and the run goes on from the last saved cursor when it fires. The records
 * of the dead batch are read again; the import key makes a request imported
 * twice impossible. A batch that finds the lock taken queues a retry RETRY
 * seconds later when its run has nothing queued (for example the first
 * batch of a new run while the last batch of a cancelled run finishes).
 *
 * Compare-and-set: the state is read again just before a batch saves it,
 * and the batch saves only while its run is still the stored, running one.
 * A run cancelled, cleared or replaced while a batch ran stays as the
 * merchant left it.
 *
 * A preview runs the same pipeline without the writer: it only counts and
 * keeps the first planned requests. Only the state option is written.
 */
final class ImportRunner {

	/** Action Scheduler hook of the follow-up batches. */
	public const ACTION = 'dhyan_returns_import_batch';

	/** Orders per batch. */
	public const BATCH = 50;

	/** Seconds after which a batch that has not finished is presumed dead: its watchdog runs the run on. */
	public const LOCK_TTL = 600;

	/** Seconds before a batch that found the lock taken is tried again. */
	public const RETRY = 60;

	/**
	 * Hook the follow-up batches (every request: Action Scheduler runs them
	 * from WP-Cron and its async runner). Adds no query.
	 */
	public static function register(): void {
		add_action( self::ACTION, array( self::class, 'run_scheduled' ), 10, 1 );
	}

	/**
	 * The sources, in display order.
	 *
	 * @return array<string, SourceInterface>
	 */
	public static function sources(): array {
		$source = new WpsRmaSource();

		return array( $source->id() => $source );
	}

	/**
	 * The stored state, or null.
	 */
	public static function state(): ?ImportState {
		return ImportState::from_array( get_option( ImportState::OPTION, null ) );
	}

	/**
	 * Start a preview or an import (the caller checked capability and nonce)
	 * and run its first batch.
	 *
	 * @param string $source_id Source ID.
	 * @param string $mode      ImportState::MODE_PREVIEW or MODE_IMPORT.
	 * @return bool False when the source is unknown or a run is going on, and
	 *              when the first batch could not take the run lock (the run
	 *              is stored then and its first batch is queued).
	 */
	public static function start( string $source_id, string $mode ): bool {
		$sources = self::sources();
		if ( ! isset( $sources[ $source_id ] ) || ! in_array( $mode, array( ImportState::MODE_PREVIEW, ImportState::MODE_IMPORT ), true ) ) {
			return false;
		}

		$current = self::fresh_state();
		if ( null !== $current && $current->is_running() ) {
			return false;
		}

		$state = ImportState::start( wp_generate_password( 20, false, false ), $source_id, $mode, time() );
		self::save( $state );

		// When the lock is taken, step() queues the first batch (retry_later()).
		return self::step( $state->run() );
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $run Run ID.
	 */
	public static function run_scheduled( $run ): void {
		self::step( is_string( $run ) ? $run : '' );
	}

	/**
	 * Run one batch of the given run, if it is still the current, running one.
	 *
	 * @param string $run Run ID ('' = the current run).
	 * @return bool Whether a batch ran and its result was saved.
	 */
	public static function step( string $run = '' ): bool {
		$lock = new ImportLock();
		if ( ! $lock->acquire() ) {
			self::retry_later( $run );
			return false;
		}

		try {
			$state = self::fresh_state();
			if ( null === $state || ! $state->is_running() || ( '' !== $run && $run !== $state->run() ) ) {
				return false;
			}

			$sources = self::sources();
			$source  = $sources[ $state->source() ] ?? null;
			if ( null === $source ) {
				$state->cancel( time() );
				self::save( $state );
				self::unschedule( $state->run() );
				return false;
			}

			// The watchdog, queued before anything is read: it carries the run on if this batch dies.
			self::queue( $state->run(), time() + self::LOCK_TTL );

			self::process( $state, $source );

			if ( ! ImportState::may_save( self::fresh_state(), $state->run() ) ) {
				// Cancelled, cleared or replaced while the batch ran: keep what is stored.
				self::unschedule( $state->run() );
				return false;
			}
			self::save( $state );

			if ( $state->is_running() ) {
				self::queue( $state->run(), 0 );
			} else {
				self::unschedule( $state->run() );
			}

			return true;
		} finally {
			$lock->release();
		}
	}

	/**
	 * Stop a run (the caller checked capability and nonce).
	 */
	public static function cancel(): void {
		$state = self::fresh_state();
		if ( null !== $state ) {
			$state->cancel( time() );
			self::save( $state );
		}
		self::unschedule();
	}

	/**
	 * Forget the last run's results (not while one is going on).
	 *
	 * @return bool False while a run is going on.
	 */
	public static function reset(): bool {
		$state = self::fresh_state();
		if ( null !== $state && $state->is_running() ) {
			return false;
		}
		delete_option( ImportState::OPTION );
		self::unschedule();

		return true;
	}

	/**
	 * Cancel the pending follow-up batches of one run, or of every run.
	 *
	 * @param string $run Run ID ('' = every run).
	 */
	public static function unschedule( string $run = '' ): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		if ( '' === $run ) {
			as_unschedule_all_actions( self::ACTION );
			return;
		}
		as_unschedule_all_actions( self::ACTION, array( $run ), Scheduler::GROUP );
	}

	/**
	 * One batch: read, map, store (or count), move the cursor.
	 *
	 * @param ImportState     $state  State.
	 * @param SourceInterface $source Source.
	 */
	private static function process( ImportState $state, SourceInterface $source ): void {
		$batch    = $source->batch( $state->cursor(), self::BATCH );
		$reasons  = ( new SettingsStore() )->get()->get_reasons();
		$now      = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$importer = new Importer();

		foreach ( $batch['records'] as $record ) {
			$plan = Mapper::map( $record, $source->id(), $reasons, $now );
			if ( ! $plan->imports() ) {
				$state->count_skipped( $plan->skip, $plan->order_id );
				continue;
			}

			$outcome = $state->is_preview() ? $importer->preview( $plan ) : $importer->import( $plan, $source->label(), $now->getTimestamp() );
			switch ( $outcome ) {
				case Importer::IMPORTED:
					$state->count_imported( $plan );
					break;
				case Importer::ALREADY:
					$state->count_already();
					break;
				case Importer::CLAIMED:
					$state->count_skipped( Mapper::SKIP_ALREADY_REQUESTED, $plan->order_id );
					break;
				case Importer::BUSY:
					$state->count_skipped( ImportState::SKIP_BUSY, $plan->order_id );
					break;
				default:
					$state->count_skipped( ImportState::SKIP_FAILED, $plan->order_id );
			}
		}

		$state->advance( $batch['cursor'], $batch['done'], time() );
	}

	/**
	 * Make one action the only pending one of a run: the next batch at once
	 * (`$when` 0) or the watchdog at `$when`.
	 *
	 * Only pending actions are replaced: the action running this batch (if
	 * any) is in progress and stays as it is.
	 *
	 * @param string $run  Run ID.
	 * @param int    $when Unix time, 0 = as soon as possible.
	 */
	private static function queue( string $run, int $when ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		self::unschedule( $run );
		if ( 0 === $when ) {
			as_enqueue_async_action( self::ACTION, array( $run ), Scheduler::GROUP );
			return;
		}
		as_schedule_single_action( $when, self::ACTION, array( $run ), Scheduler::GROUP );
	}

	/**
	 * After the lock was found taken: queue a retry of the run in RETRY
	 * seconds, unless it has a pending action already (the batch holding the
	 * lock queued its watchdog) or is not running.
	 *
	 * @param string $run Run ID ('' = the current run).
	 */
	private static function retry_later( string $run ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$state = self::fresh_state();
		if ( null === $state || ! $state->is_running() || ( '' !== $run && $run !== $state->run() ) ) {
			return;
		}
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::ACTION,
				'args'     => array( $state->run() ),
				'group'    => Scheduler::GROUP,
				'status'   => 'pending', // ActionScheduler_Store::STATUS_PENDING.
				'per_page' => 1,
			),
			'ids'
		);
		if ( array() !== $pending ) {
			return;
		}
		as_schedule_single_action( time() + self::RETRY, self::ACTION, array( $state->run() ), Scheduler::GROUP );
	}

	/**
	 * The state as stored in the database right now, past this request's
	 * option cache (another request may have cancelled, cleared or replaced
	 * the run since it was read).
	 */
	private static function fresh_state(): ?ImportState {
		wp_cache_delete( ImportState::OPTION, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ ImportState::OPTION ] ) ) {
			unset( $missing[ ImportState::OPTION ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}

		return self::state();
	}

	/**
	 * Save the state (not autoloaded).
	 *
	 * @param ImportState $state State.
	 */
	private static function save( ImportState $state ): void {
		update_option( ImportState::OPTION, $state->to_array(), false );
	}
}
