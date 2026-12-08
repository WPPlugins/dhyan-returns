<?php
/**
 * The plugin's Action Scheduler actions.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * One recurring daily action and, when a retention batch was full, one
 * async follow-up (planning doc 09 §10: no cron every N minutes, only Action
 * Scheduler daily jobs).
 *
 * Action Scheduler ships with WooCommerce (9.5 included); every function used
 * here is feature-detected, and nothing is called before its data store is
 * initialised (`init`), because Action Scheduler reports that as "doing it
 * wrong". Scheduling is checked on activation, after a schema install, on
 * WooCommerce → Returns and on the Returns settings tab only, so ordinary
 * pages run no Action Scheduler query for this plugin.
 */
final class Scheduler {

	/** Daily action: retention batch + token clean-up. */
	public const DAILY = 'dhyan_returns_daily';

	/** Follow-up retention batch (args: after_id). */
	public const FOLLOW_UP = 'dhyan_returns_retention_batch';

	/** Action Scheduler group. */
	public const GROUP = 'dhyan-returns';

	/**
	 * Whether Action Scheduler can be used now.
	 */
	public static function available(): bool {
		return function_exists( 'as_has_scheduled_action' )
			&& function_exists( 'as_schedule_recurring_action' )
			&& function_exists( 'as_enqueue_async_action' )
			&& function_exists( 'as_get_scheduled_actions' )
			&& function_exists( 'as_unschedule_all_actions' )
			&& class_exists( 'ActionScheduler', false )
			&& \ActionScheduler::is_initialized();
	}

	/**
	 * Make sure the daily action is scheduled (one query when it is).
	 *
	 * @return bool Whether it is scheduled after the call.
	 */
	public static function ensure_daily(): bool {
		if ( ! self::available() ) {
			return false;
		}

		if ( false !== as_has_scheduled_action( self::DAILY, array(), self::GROUP ) ) {
			return true;
		}

		return 0 < (int) as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::DAILY, array(), self::GROUP, true );
	}

	/**
	 * Hook callback of ensure_daily() (the Returns settings tab, `init`).
	 */
	public static function check(): void {
		self::ensure_daily();
	}

	/**
	 * Schedule the daily action once Action Scheduler is ready (after a
	 * schema install on `plugins_loaded`, which runs before `init`).
	 */
	public static function ensure_daily_on_init(): void {
		if ( did_action( 'init' ) ) {
			self::ensure_daily();
			return;
		}

		add_action( 'init', array( self::class, 'check' ), 20, 0 );
	}

	/**
	 * Queue one follow-up retention batch that starts after a request ID.
	 * A second call while a follow-up is PENDING adds nothing.
	 *
	 * Action Scheduler's own `unique` flag is not used: in 3.5–3.8 (the
	 * versions WooCommerce 9.5 ships) it ignores the arguments and also
	 * counts the RUNNING action, so a follow-up batch that is running could
	 * never queue the next one (M11 review). Two processes checking at the
	 * same moment can still queue two follow-ups; that is harmless (keyset
	 * by ID, the Anonymiser is idempotent under the order lock).
	 *
	 * @param int $after_id Last request ID handled.
	 */
	public static function enqueue_follow_up( int $after_id ): bool {
		if ( $after_id < 1 || ! self::available() ) {
			return false;
		}

		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::FOLLOW_UP,
				'group'    => self::GROUP,
				'status'   => 'pending', // ActionScheduler_Store::STATUS_PENDING.
				'per_page' => 1,
			),
			'ids'
		);
		if ( array() !== $pending ) {
			return false;
		}

		return 0 < (int) as_enqueue_async_action( self::FOLLOW_UP, array( 'after_id' => $after_id ), self::GROUP );
	}

	/**
	 * Cancel every pending action of the plugin (deactivation and uninstall).
	 * By hook, so follow-ups with any argument are included.
	 */
	public static function unschedule_all(): void {
		if ( ! self::available() ) {
			return;
		}

		as_unschedule_all_actions( self::DAILY );
		as_unschedule_all_actions( self::FOLLOW_UP );
		as_unschedule_all_actions( \DhyanSoftware\Returns\Import\ImportRunner::ACTION );
	}
}
