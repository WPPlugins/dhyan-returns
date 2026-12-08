<?php
/**
 * Records a WooCommerce order withdrawal request (admin-post.php, M10).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Integrations\WithdrawalRules;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\AuthorizationException;
use DhyanSoftware\Returns\Requests\RequestService;
use DhyanSoftware\Returns\Requests\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * The form of WithdrawalsScreen posts to `admin_post_dhyan_returns_admin_withdrawal`
 * (no `nopriv` variant). Like ActionHandlers:
 *
 * 1. POST only (405 otherwise); the capability first (403);
 * 2. the nonce of this order (`dhyan_returns_admin_withdrawal_<order ID>`,
 *    CSRF only; 403 on a wrong one) before any other field is read;
 * 3. the POST is read once, unslashed and sanitized when read, then each
 *    field is allow-listed by type (quantities: digits; outcome: a known
 *    resolution; date: `YYYY-MM-DD`);
 * 4. RequestService::create_withdrawal() checks the capability, the order's
 *    WooCommerce mark, the lock, the date and the quantities again;
 * 5. the redirect (303) carries only allow-listed codes: to the new request
 *    on success, back to the form on an error.
 */
final class WithdrawalHandler {

	public const ACTION = 'dhyan_returns_admin_withdrawal';

	/**
	 * Request service.
	 *
	 * @var RequestService
	 */
	private RequestService $service;

	/**
	 * Constructor.
	 *
	 * @param RequestService|null $service Request service.
	 */
	public function __construct( ?RequestService $service = null ) {
		$this->service = $service ?? new RequestService();
	}

	/**
	 * Register the logged-in admin-post action.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'dispatch' ) );
	}

	/**
	 * The nonce action of the form for one order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function nonce_action( int $order_id ): string {
		return self::ACTION . '_' . $order_id;
	}

	/**
	 * Hooked callback: read the POST once, handle it, redirect (303), exit.
	 */
	public static function dispatch(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs a form submission.', 'dhyan-returns' ), '', array( 'response' => 405 ) );
		}

		// Capability first, then the nonce of this order (CSRF), before any other field is read.
		if ( ! Capability::current_user_can_manage() ) {
			self::forbidden();
		}
		$order_id = isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		check_admin_referer( self::nonce_action( $order_id ) );

		$post = map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' );
		$post = is_array( $post ) ? $post : array();

		$target = ( new self() )->handle( $post );

		nocache_headers();
		wp_safe_redirect( $target, 303 );
		exit;
	}

	/**
	 * Handle the form and return the redirect target. Stops with a 403 when
	 * the user lacks the capability or the nonce does not match the order.
	 *
	 * @param array<string|int, mixed> $post Unslashed, sanitized POST.
	 */
	public function handle( array $post ): string {
		if ( ! Capability::current_user_can_manage() ) {
			self::forbidden();
		}

		$order_id = isset( $post['order_id'] ) && is_scalar( $post['order_id'] ) ? absint( $post['order_id'] ) : 0;

		// CSRF only: dies with 403 on a missing or wrong nonce; another order's nonce never matches.
		check_admin_referer( self::nonce_action( $order_id ) );

		if ( $order_id < 1 ) {
			return ActionHandlers::notice( WithdrawalsScreen::list_url(), ActionError::WITHDRAWAL_MISSING );
		}

		$form   = WithdrawalsScreen::form_url( $order_id );
		$parsed = WithdrawalRules::parse_lines( $post['qty'] ?? null );
		$errors = $parsed['errors'];

		$informed = WithdrawalRules::parse_date( is_string( $post['informed_on'] ?? null ) ? trim( $post['informed_on'] ) : '', wp_timezone() );
		if ( null === $informed ) {
			$errors[] = array(
				'code'    => ActionError::INFORMED_DATE_INVALID,
				'item_id' => 0,
			);
		}

		if ( array() !== $errors || null === $informed ) {
			return ActionHandlers::errors( $form, $errors );
		}

		$resolution = is_string( $post['resolution'] ?? null ) ? sanitize_key( $post['resolution'] ) : '';

		try {
			$request = $this->service->create_withdrawal( $order_id, $parsed['lines'], $resolution, $informed );
		} catch ( AuthorizationException $e ) {
			self::forbidden();
		} catch ( ValidationException $e ) {
			return ActionHandlers::errors( $form, $e->get_errors() );
		} catch ( \RuntimeException $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'Recording a WooCommerce order withdrawal request failed; nothing was stored.', array( 'source' => 'dhyan-returns' ) );
			}
			return ActionHandlers::notice( $form, Notices::FAILED );
		}

		return ActionHandlers::notice( ReturnsPage::url( array( 'request' => (string) $request->get_id() ) ), Notices::WITHDRAWAL_RECORDED );
	}

	/**
	 * Stop with 403.
	 *
	 * @return never
	 */
	private static function forbidden(): void {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage returns.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
	}
}
