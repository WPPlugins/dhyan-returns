<?php
/**
 * Admin notice and "Try again" action when the tables could not be created.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Core;

use DhyanSoftware\Returns\Persistence\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Shown to users who can activate plugins while the schema is incomplete:
 * an error while a table or column is missing (plugin off), a warning while
 * only an index is missing (plugin on, "degraded").
 * Uses WordPress's own notice markup and button classes: no stylesheet and
 * no script of its own.
 */
final class InstallNotice {

	/** Admin-post action and nonce action of "Try again". */
	public const ACTION = 'dhyan_returns_retry_install';

	/** Capability needed to see the notice and use "Try again". */
	public const CAPABILITY = 'activate_plugins';

	/**
	 * Hook the notice (only while the schema is incomplete) and the
	 * "Try again" handler (always, so a click after another request
	 * completed the installation still lands somewhere sensible).
	 *
	 * @param bool $ready Whether the schema is complete.
	 */
	public static function register( bool $ready ): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_retry' ) );

		if ( ! $ready ) {
			add_action( 'admin_notices', array( self::class, 'render' ) );
		}
	}

	/**
	 * Action `admin_notices`. Nothing while no attempt has failed (an
	 * install may be running in another request).
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) || Schema::is_ready() ) {
			return;
		}

		$failure = Installer::last_failure();
		if ( null === $failure ) {
			return;
		}

		$missing = $failure['missing'];
		$error   = $failure['error'];
		// A record of an older schema version (an update since) keeps the features off: shown as an error.
		$blocking = ! Installer::tables_usable();

		if ( $blocking ) {
			echo '<div class="notice notice-error is-dismissible"><p><strong>';
			esc_html_e( 'Dhyan Returns & Exchanges could not create its database tables.', 'dhyan-returns' );
			echo '</strong> ';
			esc_html_e( 'The plugin stays switched off until they exist: no returns portal, screens, emails or background tasks. It tries again automatically every few minutes.', 'dhyan-returns' );
			echo '</p><p>';
			esc_html_e( 'Please check that the database user in wp-config.php has the CREATE and ALTER privileges on the WordPress database and that the database is not full or read-only, then click "Try again". Your hosting provider can check this for you.', 'dhyan-returns' );
		} else {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>';
			esc_html_e( 'Dhyan Returns & Exchanges could not add a database index.', 'dhyan-returns' );
			echo '</strong> ';
			esc_html_e( 'The plugin keeps working, but some lookups (such as deleting a customer\'s access links) are slower until the index exists. It tries again automatically every few minutes.', 'dhyan-returns' );
			echo '</p><p>';
			esc_html_e( 'Please ask your hosting provider to allow the database user in wp-config.php the ALTER and INDEX privileges on the WordPress database, then click "Try again".', 'dhyan-returns' );
		}
		echo '</p>';

		if ( array() !== $missing ) {
			echo '<p>';
			printf(
				/* translators: %s: comma-separated list of missing database tables, columns or indexes. */
				esc_html__( 'Missing: %s', 'dhyan-returns' ),
				'<code>' . esc_html( implode( ', ', $missing ) ) . '</code>'
			);
			echo '</p>';
		}
		if ( '' !== $error ) {
			echo '<p>';
			printf(
				/* translators: %s: error message reported by the database. */
				esc_html__( 'Database error: %s', 'dhyan-returns' ),
				'<code>' . esc_html( $error ) . '</code>'
			);
			echo '</p>';
		}

		echo '<p>';
		esc_html_e( 'Details are also in WooCommerce → Status → Logs (source "dhyan-returns").', 'dhyan-returns' );
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Try again', 'dhyan-returns' ) . '</button>';
		echo '</p></form></div>';
	}

	/**
	 * Action `admin_post_dhyan_returns_retry_install`: capability, then
	 * nonce, then one installation attempt; back to the page the button was
	 * on. Success removes the notice (the schema is complete); failure
	 * shows it again with the new details.
	 */
	public static function handle_retry(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		if ( ! Schema::is_ready() ) {
			Installer::retry();
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}
}
