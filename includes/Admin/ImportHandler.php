<?php
/**
 * Actions of the import screen.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Import\ImportRunner;
use DhyanSoftware\Returns\Import\ImportState;

defined( 'ABSPATH' ) || exit;

/**
 * `admin-post.php?action=dhyan_returns_import` (M17), logged-in users only.
 * The form field `do` names the step: preview, import, continue, cancel or
 * reset. Order of checks: capability (403), POST (405), the nonce of that
 * step (403), then the step; then a redirect back to the import screen with
 * an allow-listed notice code.
 */
final class ImportHandler {

	public const ACTION = 'dhyan_returns_import';

	/** Steps, each with its own nonce action `dhyan_returns_import_<step>`. */
	public const STEPS = array( 'preview', 'import', 'continue', 'cancel', 'reset' );

	/**
	 * Add the admin-post handler (no `nopriv` handler).
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'dispatch' ) );
	}

	/**
	 * Nonce action of a step.
	 *
	 * @param string $step Step.
	 */
	public static function nonce_action( string $step ): string {
		return self::ACTION . '_' . $step;
	}

	/**
	 * `admin_post_dhyan_returns_import`.
	 */
	public static function dispatch(): void {
		if ( ! Capability::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to import return requests.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs a form submission.', 'dhyan-returns' ), '', array( 'response' => 405 ) );
		}

		// The step is allow-listed before its nonce is checked; an unknown step checks a nonce no form has.
		$step = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$step = in_array( $step, self::STEPS, true ) ? $step : 'unknown';

		// Dies with 403 ("The link you followed has expired") on a missing or wrong nonce.
		check_admin_referer( self::nonce_action( $step ) );

		$source = isset( $_POST['source'] ) && is_string( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';

		wp_safe_redirect( ImportScreen::url( self::run( $step, $source ) ) );
		exit;
	}

	/**
	 * Run a step (capability and nonce already checked).
	 *
	 * @param string $step   Step.
	 * @param string $source Source ID.
	 * @return string Notice code (ImportScreen::NOTICES).
	 */
	public static function run( string $step, string $source ): string {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 'failed';
		}

		switch ( $step ) {
			case 'preview':
			case 'import':
				if ( function_exists( 'wc_set_time_limit' ) ) {
					wc_set_time_limit( 120 );
				}
				$mode   = 'import' === $step ? ImportState::MODE_IMPORT : ImportState::MODE_PREVIEW;
				$before = ImportRunner::state();
				if ( ImportRunner::start( $source, $mode ) ) {
					return 'import' === $step ? 'import_started' : 'preview_started';
				}
				$after = ImportRunner::state();

				// Started, but the first batch waits for a batch of an earlier run to finish.
				return null !== $after && $after->is_running() && ( null === $before || $before->run() !== $after->run() ) ? 'queued' : 'busy';
			case 'continue':
				if ( function_exists( 'wc_set_time_limit' ) ) {
					wc_set_time_limit( 120 );
				}

				return ImportRunner::step() ? 'continued' : 'busy';
			case 'cancel':
				ImportRunner::cancel();

				return 'cancelled';
			case 'reset':
				return ImportRunner::reset() ? 'reset' : 'busy';
			default:
				return 'failed';
		}
	}
}
