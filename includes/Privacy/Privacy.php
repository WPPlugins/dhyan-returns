<?php
/**
 * Privacy wiring.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the exporter, the eraser, the suggested policy text and the
 * Action Scheduler callbacks. Hooks only: nothing is read or queried on page
 * loads (the exporter and eraser run only inside WordPress's privacy tools,
 * the policy text is built on `admin_init`, the scheduling check runs on the
 * Returns settings tab and on WooCommerce → Returns).
 */
final class Privacy {

	/**
	 * Hook everything. Called once from Core\Plugin::boot().
	 */
	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( Exporter::class, 'register' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( Eraser::class, 'register' ) );
		add_action( 'admin_init', array( PolicyText::class, 'register' ) );

		// Action Scheduler runs these on WP-Cron or its async request, so they are hooked everywhere (no cost).
		add_action( Scheduler::DAILY, array( Retention::class, 'run_daily' ), 10, 0 );
		add_action( Scheduler::FOLLOW_UP, array( Retention::class, 'run_follow_up' ), 10, 1 );

		// The Returns settings tab re-checks the daily action (WooCommerce → Returns does it in its load step).
		add_action( 'woocommerce_settings_dhyan_returns', array( Scheduler::class, 'check' ), 5, 0 );
	}
}
