<?php
/**
 * The merchant's form handlers (admin-post.php).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Files\LabelService;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\AuthorizationException;
use DhyanSoftware\Returns\Requests\RequestService;
use DhyanSoftware\Returns\Requests\ValidationException;
use DhyanSoftware\Returns\Resolution\CreditOutcome;
use DhyanSoftware\Returns\Resolution\RefundService;
use DhyanSoftware\Returns\Resolution\StoreCreditService;

defined( 'ABSPATH' ) || exit;

/**
 * One `admin_post_dhyan_returns_admin_<step>` action per merchant step (no
 * `nopriv` variants). Every handler:
 *
 * 1. checks the capability itself (`Capability::current_user_can_manage()`,
 *    403 otherwise) — the nonce is CSRF protection only;
 * 2. verifies the nonce of that step and that request
 *    (`check_admin_referer( 'dhyan_returns_admin_<step>_<request ID>' )`, 403 otherwise);
 * 3. reads the POST once, unslashed and sanitized when read
 *    (`sanitize_textarea_field()` on every value), then allow-lists and
 *    sanitizes each field again by type;
 * 4. calls the M6 service (the only code that changes a request, an order,
 *    a refund or a coupon; it checks the capability, the lock and the state
 *    machine again);
 * 5. returns the redirect target with an allow-listed notice code. Only
 *    dispatch() redirects (303) and exits. When the action was refused and
 *    changed nothing, the typed values are kept for one view of the screen
 *    (`ActionRefill`, M18) and the target carries only their random key.
 *
 * dispatch() checks the capability and the nonce (steps 1 and 2) before it
 * reads any other field; handle() checks both again, so a direct call
 * (tests) is held to the same rules.
 *
 * Emails queued by the services are sent on `shutdown` (M7), which still
 * runs after the redirect's exit.
 */
final class ActionHandlers {

	public const PREFIX = 'dhyan_returns_admin_';

	public const STEP_APPROVE    = 'approve';
	public const STEP_REJECT     = 'reject';
	public const STEP_RECEIVE    = 'receive';
	public const STEP_COMPLETE   = 'complete';
	public const STEP_RESOLUTION = 'resolution';
	public const STEP_REFUND     = 'refund';
	public const STEP_CREDIT     = 'credit';

	/** Attach or replace the return label / instructions file (M15). */
	public const STEP_LABEL = 'label';

	/** Remove the return label / instructions file (M15). */
	public const STEP_LABEL_REMOVE = 'label_remove';

	/**
	 * Request transitions.
	 *
	 * @var RequestService
	 */
	private RequestService $service;

	/**
	 * Refunds.
	 *
	 * @var RefundService
	 */
	private RefundService $refunds;

	/**
	 * Store credit.
	 *
	 * @var StoreCreditService
	 */
	private StoreCreditService $credits;

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Return label / instructions files.
	 *
	 * @var LabelService
	 */
	private LabelService $labels;

	/**
	 * Typed values kept after a refused action (M18).
	 *
	 * @var ActionRefill
	 */
	private ActionRefill $refill;

	/**
	 * Constructor.
	 *
	 * @param RequestService|null     $service  Request transitions.
	 * @param RefundService|null      $refunds  Refunds.
	 * @param StoreCreditService|null $credits  Store credit.
	 * @param RequestRepository|null  $requests Request storage.
	 * @param LabelService|null       $labels   Return label / instructions files.
	 * @param ActionRefill|null       $refill   Typed values kept after a refused action.
	 */
	public function __construct(
		?RequestService $service = null,
		?RefundService $refunds = null,
		?StoreCreditService $credits = null,
		?RequestRepository $requests = null,
		?LabelService $labels = null,
		?ActionRefill $refill = null
	) {
		$this->refill   = $refill ?? new ActionRefill();
		$this->labels   = $labels ?? new LabelService( $requests );
		$this->requests = $requests ?? new RequestRepository();
		$this->service  = $service ?? new RequestService( null, null, $this->requests );
		$this->refunds  = $refunds ?? new RefundService( $this->service, $this->requests );
		$this->credits  = $credits ?? new StoreCreditService( $this->service, $this->requests, null, null, null, null, $this->refunds );
	}

	/**
	 * All steps.
	 *
	 * @return string[]
	 */
	public static function steps(): array {
		return array(
			self::STEP_APPROVE,
			self::STEP_REJECT,
			self::STEP_RECEIVE,
			self::STEP_COMPLETE,
			self::STEP_RESOLUTION,
			self::STEP_REFUND,
			self::STEP_CREDIT,
			self::STEP_LABEL,
			self::STEP_LABEL_REMOVE,
		);
	}

	/**
	 * The admin-post action of a step.
	 *
	 * @param string $step Step.
	 */
	public static function action( string $step ): string {
		return self::PREFIX . $step;
	}

	/**
	 * The nonce action of a step for one request.
	 *
	 * @param string $step       Step.
	 * @param int    $request_id Request ID.
	 */
	public static function nonce_action( string $step, int $request_id ): string {
		return self::PREFIX . $step . '_' . $request_id;
	}

	/**
	 * Register the logged-in admin-post actions, one per step (no nopriv variants).
	 */
	public static function register(): void {
		foreach ( self::steps() as $step ) {
			add_action( 'admin_post_' . self::action( $step ), array( self::class, 'dispatch' ) );
		}
	}

	/**
	 * Hooked callback: read the POST once, handle it, redirect (303), exit.
	 */
	public static function dispatch(): void {
		$step = substr( (string) current_action(), strlen( 'admin_post_' . self::PREFIX ) );

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs a form submission.', 'dhyan-returns' ), '', array( 'response' => 405 ) );
		}

		// Capability first, then the nonce of this step and request (CSRF), before any other field is read.
		if ( ! Capability::current_user_can_manage() ) {
			self::forbidden();
		}
		if ( ! in_array( $step, self::steps(), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'dhyan-returns' ), '', array( 'response' => 400 ) );
		}
		$request_id = isset( $_POST['request_id'] ) && is_scalar( $_POST['request_id'] ) ? absint( wp_unslash( $_POST['request_id'] ) ) : 0;
		check_admin_referer( self::nonce_action( $step, $request_id ) );

		$post = map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' );
		$post = is_array( $post ) ? $post : array();

		// The label upload (M15): its four fields, each sanitized by type; the file itself is checked by LabelService.
		// WordPress never slashes $_FILES, so no wp_unslash() here: it would strip the backslashes of a Windows temporary path.
		$file = array();
		if ( self::STEP_LABEL === $step && isset( $_FILES['label'] ) && is_array( $_FILES['label'] ) ) {
			$file = array(
				'name'     => isset( $_FILES['label']['name'] ) && is_string( $_FILES['label']['name'] ) ? sanitize_file_name( $_FILES['label']['name'] ) : '',
				'tmp_name' => isset( $_FILES['label']['tmp_name'] ) && is_string( $_FILES['label']['tmp_name'] ) ? sanitize_text_field( $_FILES['label']['tmp_name'] ) : '',
				'error'    => isset( $_FILES['label']['error'] ) && is_scalar( $_FILES['label']['error'] ) ? absint( $_FILES['label']['error'] ) : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $_FILES['label']['size'] ) && is_scalar( $_FILES['label']['size'] ) ? absint( $_FILES['label']['size'] ) : 0,
			);
		}

		$target = ( new self() )->handle( $step, $post, $file );

		nocache_headers();
		wp_safe_redirect( $target, 303 );
		exit;
	}

	/**
	 * Handle one step and return the redirect target.
	 *
	 * Stops with a 403 (`wp_die()`) when the user lacks the capability or the
	 * nonce does not match this step and request.
	 *
	 * @param string                   $step Step.
	 * @param array<string|int, mixed> $post Unslashed POST.
	 * @param array<string, mixed>     $file The label upload (name, tmp_name, error, size) of the label step.
	 * @param bool                     $is_upload Whether $file came with this HTTP request (tests pass a local file with false).
	 */
	public function handle( string $step, array $post, array $file = array(), bool $is_upload = true ): string {
		if ( ! Capability::current_user_can_manage() ) {
			self::forbidden();
		}
		if ( ! in_array( $step, self::steps(), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'dhyan-returns' ), '', array( 'response' => 400 ) );
		}

		$request_id = isset( $post['request_id'] ) && is_scalar( $post['request_id'] ) ? absint( $post['request_id'] ) : 0;

		// CSRF only: dies with 403 on a missing or wrong nonce; another request's nonce never matches.
		check_admin_referer( self::nonce_action( $step, $request_id ) );

		$request = $request_id > 0 ? $this->requests->find_by_id( $request_id ) : null;
		if ( null === $request ) {
			return add_query_arg( Notices::QUERY_ARG, ActionError::NOT_FOUND, ReturnsPage::url() );
		}

		$detail = ReturnsPage::url( array( 'request' => (string) $request->get_id() ) );
		$target = $this->outcome( $step, $request, $post, $file, $is_upload, $detail );

		// A refused action that changed nothing: keep what the merchant typed for the screen it returns to (M18).
		if ( 0 === strpos( $target, $detail ) && ActionRefill::should_keep( $step, self::notice_of( $target ) ) ) {
			$key = $this->refill->store( get_current_user_id(), $request->get_id(), $step, $post );
			if ( '' !== $key ) {
				$target = add_query_arg( ActionRefill::QUERY_ARG, $key, $target );
			}
		}

		return $target;
	}

	/**
	 * Run one step and return the redirect target with its notice.
	 *
	 * @param string                   $step      Step.
	 * @param ReturnRequest            $request   Request.
	 * @param array<string|int, mixed> $post      Unslashed POST.
	 * @param array<string, mixed>     $file      The label upload of the label step.
	 * @param bool                     $is_upload Whether $file came with this HTTP request.
	 * @param string                   $detail    Request screen URL.
	 */
	private function outcome( string $step, ReturnRequest $request, array $post, array $file, bool $is_upload, string $detail ): string {
		try {
			switch ( $step ) {
				case self::STEP_APPROVE:
					$this->service->approve( $request->get_id(), self::text( $post, 'message' ) );
					return self::notice( $detail, Notices::APPROVED );
				case self::STEP_REJECT:
					$this->service->reject( $request->get_id(), self::text( $post, 'reason' ) );
					return self::notice( $detail, Notices::REJECTED );
				case self::STEP_RECEIVE:
					$this->service->mark_received( $request->get_id(), self::text( $post, 'note' ) );
					return self::notice( $detail, Notices::RECEIVED );
				case self::STEP_COMPLETE:
					$this->service->complete( $request->get_id(), self::text( $post, 'note' ) );
					return self::notice( $detail, Notices::COMPLETED );
				case self::STEP_RESOLUTION:
					$resolution = is_string( $post['resolution'] ?? null ) ? sanitize_key( $post['resolution'] ) : '';
					if ( ! Resolution::is_valid( $resolution ) ) {
						return self::notice( $detail, ActionError::RESOLUTION_INVALID );
					}
					$this->service->change_resolution( $request->get_id(), $resolution );
					return self::notice( $detail, Notices::RESOLUTION_CHANGED );
				case self::STEP_REFUND:
					return $this->refund( $request, $post, $detail );
				case self::STEP_LABEL:
					$this->labels->attach( $request->get_id(), $file, $is_upload );
					return self::notice( $detail, Notices::LABEL_ATTACHED );
				case self::STEP_LABEL_REMOVE:
					$this->labels->remove( $request->get_id() );
					return self::notice( $detail, Notices::LABEL_REMOVED );
				default:
					return $this->credit( $request, $post, $detail );
			}
		} catch ( AuthorizationException $e ) {
			self::forbidden();
		} catch ( ValidationException $e ) {
			return self::errors( $detail, $e->get_errors() );
		} catch ( \RuntimeException $e ) {
			// The services roll back their own writes; a refund or credit whose event failed says so itself.
			if ( self::STEP_REFUND === $step ) {
				return self::notice( $detail, Notices::REFUND_RECORD_FAILED );
			}
			if ( self::STEP_CREDIT === $step ) {
				return self::notice( $detail, Notices::CREDIT_RECORD_FAILED );
			}
			self::log( 'A merchant action on a return request failed; nothing was changed.' );
			return self::notice( $detail, Notices::FAILED );
		}
	}

	/**
	 * Refund step.
	 *
	 * @param ReturnRequest            $request Request.
	 * @param array<string|int, mixed> $post    Unslashed POST.
	 * @param string                   $detail  Request screen URL.
	 * @throws AuthorizationException When the user may not manage returns (service check).
	 * @throws ValidationException When the service refuses the refund.
	 * @throws \RuntimeException When WooCommerce refunded but the request could not be updated (a retry repairs it).
	 */
	private function refund( ReturnRequest $request, array $post, string $detail ): string {
		if ( '1' !== ( $post['confirm'] ?? '' ) ) {
			return self::notice( $detail, Notices::NOT_CONFIRMED );
		}

		$maximum = $this->refunds->maximum( $request );

		$order = wc_get_order( $request->get_order_id() );
		if ( $order instanceof \WC_Order && $this->refunds->has_refund( $request, $order ) ) {
			/*
			 * A refund of this request exists already (a double submit, or the
			 * retry after a crash between WooCommerce and our event). The form's
			 * limits now exclude what was refunded, so the posted lines are not
			 * used: the service finds the refund under the lock, records what is
			 * missing and refunds nothing. The confirmed lines are empty, so if
			 * the refund vanished in the meantime nothing can be refunded either.
			 */
			$outcome = $this->refunds->refund( $request->get_id(), $maximum->with_lines( array() ), false );

			return self::notice( $detail, $outcome->is_success() && $outcome->is_existing() ? Notices::REFUND_EXISTING : Notices::REFUND_FAILED );
		}

		$limits = array();
		foreach ( $maximum->get_lines() as $item_id => $line ) {
			$limits[ $item_id ] = $line->get_qty();
		}

		$parsed = self::form()->parse( $post['lines'] ?? null, $post['shipping'] ?? '', $limits );
		if ( array() !== $parsed['errors'] ) {
			return self::errors( $detail, $parsed['errors'] );
		}

		try {
			$confirmed = $maximum->with_lines( $parsed['lines'] );
		} catch ( \InvalidArgumentException $e ) {
			return self::errors( $detail, ActionError::errors( ActionError::LINE_INVALID ) );
		}

		$payment = isset( $post['refund_payment'] ) && '1' === $post['refund_payment'];
		$outcome = $this->refunds->refund( $request->get_id(), $confirmed, $payment, $parsed['shipping'] );
		if ( ! $outcome->is_success() ) {
			return self::notice( $detail, Notices::REFUND_FAILED );
		}

		return self::notice( $detail, $outcome->is_existing() ? Notices::REFUND_EXISTING : Notices::REFUNDED );
	}

	/**
	 * Store credit step.
	 *
	 * @param ReturnRequest            $request Request.
	 * @param array<string|int, mixed> $post    Unslashed POST.
	 * @param string                   $detail  Request screen URL.
	 * @throws AuthorizationException When the user may not manage returns (service check).
	 * @throws ValidationException When the service refuses the credit.
	 * @throws \RuntimeException When the coupon was saved but the request could not be updated (a retry repairs it).
	 */
	private function credit( ReturnRequest $request, array $post, string $detail ): string {
		if ( '1' !== ( $post['confirm'] ?? '' ) ) {
			return self::notice( $detail, Notices::NOT_CONFIRMED );
		}

		$amount = self::form()->amount( $post['amount'] ?? null );
		if ( null === $amount ) {
			return self::errors( $detail, ActionError::errors( ActionError::CREDIT_AMOUNT_INVALID ) );
		}

		$outcome = $this->credits->issue( $request->get_id(), $amount );
		if ( ! $outcome->is_success() ) {
			return self::notice( $detail, Notices::CREDIT_FAILED );
		}

		if ( $outcome->is_existing() ) {
			return self::notice( $detail, Notices::CREDIT_EXISTING );
		}

		// A credit an extension recorded instead of a coupon (since 1.1.0): no coupon was issued or emailed.
		return self::notice( $detail, CreditOutcome::DESTINATION_COUPON === $outcome->get_destination() ? Notices::CREDITED : Notices::CREDIT_RECORDED );
	}

	/**
	 * The form parser with WooCommerce's decimal formatting.
	 */
	public static function form(): RefundForm {
		$decimals = (int) wc_get_price_decimals();

		return new RefundForm(
			static function ( string $value ) use ( $decimals ): string {
				return (string) wc_format_decimal( $value, $decimals );
			},
			(string) wc_get_price_decimal_separator()
		);
	}

	/**
	 * A posted text field (message, reason, note), plain text with line breaks.
	 *
	 * @param array<string|int, mixed> $post Unslashed POST.
	 * @param string                   $key  Field.
	 */
	private static function text( array $post, string $key ): string {
		return is_string( $post[ $key ] ?? null ) ? sanitize_textarea_field( $post[ $key ] ) : '';
	}

	/**
	 * The notice code of a redirect target ('' when it has none or an unknown one).
	 *
	 * @param string $url Redirect target.
	 */
	private static function notice_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );

		return Notices::parse( $args[ Notices::QUERY_ARG ] ?? '' );
	}

	/**
	 * Add a notice code to a URL.
	 *
	 * @param string $url  URL.
	 * @param string $code Notices code.
	 */
	public static function notice( string $url, string $code ): string {
		return add_query_arg( Notices::QUERY_ARG, $code, $url );
	}

	/**
	 * Add the first error code as the notice and all field errors.
	 *
	 * @param string                                        $url    URL.
	 * @param array<int, array{code: string, item_id: int}> $errors Errors.
	 */
	public static function errors( string $url, array $errors ): string {
		$first = isset( $errors[0]['code'] ) && in_array( $errors[0]['code'], Notices::codes(), true ) ? $errors[0]['code'] : Notices::FAILED;
		$url   = self::notice( $url, $first );
		$codes = Notices::encode_errors( $errors );

		// Field errors: land on the error summary (`tabindex="-1"`), so focus moves there without JavaScript (M13-lite).
		return '' === $codes ? $url : add_query_arg( Notices::ERRORS_QUERY_ARG, $codes, $url ) . '#' . \DhyanSoftware\Returns\Portal\Notices::SUMMARY_ID;
	}

	/**
	 * Stop with 403.
	 *
	 * @return never
	 */
	private static function forbidden(): void {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage returns.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
	}

	/**
	 * Log a failure without personal data.
	 *
	 * @param string $message Fixed message.
	 */
	private static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'dhyan-returns' ) );
		}
	}
}
