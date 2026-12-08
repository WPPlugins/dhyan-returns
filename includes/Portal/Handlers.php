<?php
/**
 * The portal's form handlers (admin-post.php).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Access\GuestAccess;
use DhyanSoftware\Returns\Access\GuestSession;
use DhyanSoftware\Returns\Access\Ownership;
use DhyanSoftware\Returns\Access\SessionCookie;
use DhyanSoftware\Returns\Access\Token;
use DhyanSoftware\Returns\Access\WordPressSessionCookie;
use DhyanSoftware\Returns\Domain\PublicId;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\TokenRepository;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\AuthorizationException;
use DhyanSoftware\Returns\Requests\RequestService;
use DhyanSoftware\Returns\Requests\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * POST → redirect → GET for the four portal forms, for logged-in and
 * logged-out visitors (`admin_post_` and `admin_post_nopriv_`).
 *
 * The hooked callback, dispatch(), reads `$_POST` once, unslashed and sanitized
 * (`sanitize_textarea_field()` on every value), and checks the form's nonce
 * first: with an invalid nonce only `page_id` and `context` reach the handler,
 * which then answers "expired". Each handler checks its own nonce again
 * (CSRF only), allow-lists every field by type and then authorizes through `Ownership`
 * or `GuestAccess` — the nonce is never the authorization. The methods return
 * the redirect target, built on the server; only the hooked callbacks call
 * `wp_safe_redirect()` and exit.
 */
final class Handlers {

	public const ACTION_LOOKUP      = 'dhyan_returns_lookup';
	public const ACTION_REDEEM      = 'dhyan_returns_redeem';
	public const ACTION_SUBMIT      = 'dhyan_returns_submit';
	public const ACTION_END_SESSION = 'dhyan_returns_end_session';
	public const ACTION_CANCEL      = 'dhyan_returns_cancel';

	public const CONTEXT_ACCOUNT = 'account';
	public const CONTEXT_GUEST   = 'guest';

	/** Shutdown priority that ends a lookup's response: before the access link is sent (`AccessLinkMailer`, 20). */
	public const LOOKUP_FINISH_PRIORITY = 19;

	/**
	 * Guest access.
	 *
	 * @var GuestAccess
	 */
	private GuestAccess $access;

	/**
	 * Ownership.
	 *
	 * @var Ownership
	 */
	private Ownership $ownership;

	/**
	 * Session cookie.
	 *
	 * @var SessionCookie
	 */
	private SessionCookie $cookie;

	/**
	 * Request creation.
	 *
	 * @var RequestService
	 */
	private RequestService $requests;

	/**
	 * Access link emails.
	 *
	 * @var AccessLinkMailer
	 */
	private AccessLinkMailer $mailer;

	/**
	 * Line parser.
	 *
	 * @var LineParser
	 */
	private LineParser $parser;

	/**
	 * Token storage.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Posted values kept for one redirect after a validation error.
	 *
	 * @var FormRefill
	 */
	private FormRefill $refill;

	/**
	 * Constructor.
	 *
	 * @param GuestAccess|null      $access    Guest access.
	 * @param Ownership|null        $ownership Ownership.
	 * @param SessionCookie|null    $cookie    Session cookie.
	 * @param RequestService|null   $requests  Request creation.
	 * @param AccessLinkMailer|null $mailer    Access link emails.
	 * @param LineParser|null       $parser    Line parser.
	 * @param TokenRepository|null  $tokens    Token storage.
	 * @param FormRefill|null       $refill    Posted values kept for one redirect.
	 */
	public function __construct(
		?GuestAccess $access = null,
		?Ownership $ownership = null,
		?SessionCookie $cookie = null,
		?RequestService $requests = null,
		?AccessLinkMailer $mailer = null,
		?LineParser $parser = null,
		?TokenRepository $tokens = null,
		?FormRefill $refill = null
	) {
		$this->tokens    = $tokens ?? new TokenRepository();
		$this->access    = $access ?? new GuestAccess( $this->tokens );
		$this->ownership = $ownership ?? new Ownership();
		$this->cookie    = $cookie ?? new WordPressSessionCookie( $this->tokens );
		$this->requests  = $requests ?? new RequestService();
		$this->mailer    = $mailer ?? new AccessLinkMailer();
		$this->parser    = $parser ?? new LineParser();
		$this->refill    = $refill ?? new FormRefill();
	}

	/**
	 * Register the ten admin-post actions.
	 */
	public static function register(): void {
		foreach ( array( self::ACTION_LOOKUP, self::ACTION_REDEEM, self::ACTION_SUBMIT, self::ACTION_END_SESSION, self::ACTION_CANCEL ) as $action ) {
			add_action( 'admin_post_' . $action, array( self::class, 'dispatch' ) );
			add_action( 'admin_post_nopriv_' . $action, array( self::class, 'dispatch' ) );
		}
	}

	/**
	 * Hooked callback: read the POST once, handle it, redirect, exit.
	 */
	public static function dispatch(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		$action = (string) current_action();

		// Sanitized when read; each handler allow-lists and checks every field again by type.
		$post = array();
		if ( 'POST' === $method ) {
			$post = map_deep( wp_unslash( $_POST ), 'sanitize_textarea_field' );
			$post = is_array( $post ) ? $post : array();
		}

		// CSRF first: with an invalid nonce only what the "expired" redirect needs is kept, so no handler acts on the fields.
		$nonce = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] ) ? $post['_wpnonce'] : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::nonce_action_for( $action, $post ) ) ) {
			$post = array_intersect_key( $post, array_flip( array( 'page_id', 'context' ) ) );
		}

		$handlers = new self();

		switch ( $action ) {
			case 'admin_post_' . self::ACTION_LOOKUP:
			case 'admin_post_nopriv_' . self::ACTION_LOOKUP:
				self::finish_lookup_early();
				$target = $handlers->lookup( $post );
				break;
			case 'admin_post_' . self::ACTION_REDEEM:
			case 'admin_post_nopriv_' . self::ACTION_REDEEM:
				$target = $handlers->redeem( $post );
				break;
			case 'admin_post_' . self::ACTION_SUBMIT:
			case 'admin_post_nopriv_' . self::ACTION_SUBMIT:
				$target = $handlers->submit( $post );
				break;
			case 'admin_post_' . self::ACTION_CANCEL:
			case 'admin_post_nopriv_' . self::ACTION_CANCEL:
				$target = $handlers->cancel( $post );
				break;
			default:
				$target = $handlers->end_session( $post );
				break;
		}

		// The answer to one visitor's form: never stored (`no-store, private` also for guests on WordPress 6.6).
		NoCache::apply();
		wp_safe_redirect( $target, 303 );
		exit;
	}

	/**
	 * Before every guest lookup, matching or not: prepare the response to end
	 * early and end it on `shutdown` before a matching lookup's access link is
	 * sent, so the response time does not depend on the match (`EarlyResponse`;
	 * it changes nothing where the response cannot be ended early).
	 *
	 * @param EarlyResponse|null $response Default: the page load's shared one.
	 */
	public static function finish_lookup_early( ?EarlyResponse $response = null ): EarlyResponse {
		$response = $response ?? EarlyResponse::shared();
		$response->prepare();
		add_action( 'shutdown', array( $response, 'finish' ), self::LOOKUP_FINISH_PRIORITY );

		return $response;
	}

	/**
	 * Guest lookup: order number + billing email.
	 *
	 * Answers the same notice for `sent` and `no_match`; a matching order's
	 * link is emailed only to its billing address, after the response.
	 *
	 * @param array<string|int, mixed> $post Unslashed POST.
	 */
	public function lookup( array $post ): string {
		$page_id = self::page_id( $post );
		$back    = Pages::guest_url( $page_id );

		if ( ! self::nonce_ok( $post, self::ACTION_LOOKUP ) ) {
			return self::with_notice( $back, Notices::EXPIRED );
		}

		$order_number = is_string( $post['order_number'] ?? null ) ? $post['order_number'] : '';
		$email        = is_string( $post['email'] ?? null ) ? $post['email'] : '';

		try {
			$outcome = $this->access->request_access( $order_number, $email );
		} catch ( \RuntimeException $e ) {
			self::log( 'Guest lookup failed: the access token could not be stored.' );
			return self::with_notice( $back, Notices::LINK_SENT );
		}

		if ( $outcome->is_rate_limited() ) {
			return self::with_notice( $back, Notices::RATE_LIMITED );
		}

		$grant = $outcome->get_grant();
		if ( null !== $grant ) {
			// The link points at the guest page; without one it cannot work, so nothing is sent.
			$guest_page = Pages::guest_page_id( $page_id );
			$base       = $guest_page > 0 ? get_permalink( $guest_page ) : false;
			if ( is_string( $base ) && '' !== $base ) {
				$this->mailer->queue( $grant, $base );
			} else {
				self::log( 'Guest lookup matched, but no portal page is set, so no link was emailed.' );
			}
		}

		return self::with_notice( $back, Notices::LINK_SENT );
	}

	/**
	 * Redeem an access link or a start-a-return link (POST only).
	 *
	 * @param array<string|int, mixed> $post Unslashed POST.
	 */
	public function redeem( array $post ): string {
		$back = Pages::guest_url( self::page_id( $post ) );

		if ( ! self::nonce_ok( $post, self::ACTION_REDEEM ) ) {
			return self::with_notice( $back, Notices::EXPIRED );
		}

		// Sanitized when read (dispatch()); accepted only in the token format.
		$raw = is_string( $post['token'] ?? null ) && Token::is_valid( $post['token'] ) ? $post['token'] : '';

		try {
			$grant = $this->access->redeem_access_token( $raw ) ?? $this->access->redeem_start_link( $raw );
		} catch ( \RuntimeException $e ) {
			self::log( 'Guest link redeem failed: the session could not be stored.' );
			return self::with_notice( $back, Notices::FAILED );
		}

		if ( null === $grant ) {
			return self::with_notice( $back, Notices::LINK_INVALID );
		}

		if ( ! $this->cookie->set( $grant ) ) {
			return self::with_notice( $back, Notices::FAILED );
		}

		return $back;
	}

	/**
	 * Submit the request form.
	 *
	 * @param array<string|int, mixed> $post Unslashed POST.
	 */
	public function submit( array $post ): string {
		$context  = self::CONTEXT_GUEST === ( $post['context'] ?? '' ) ? self::CONTEXT_GUEST : self::CONTEXT_ACCOUNT;
		$page_id  = self::page_id( $post );
		$order_id = isset( $post['order_id'] ) && is_scalar( $post['order_id'] ) ? absint( $post['order_id'] ) : 0;

		$list_url = self::CONTEXT_GUEST === $context || ! is_user_logged_in() ? Pages::guest_url( $page_id ) : Pages::account_url();

		if ( $order_id < 1 || ! self::nonce_ok( $post, self::submit_nonce_action( $order_id ) ) ) {
			return self::with_notice( $list_url, Notices::EXPIRED );
		}

		$order   = wc_get_order( $order_id );
		$session = GuestSession::current( $this->cookie, $this->tokens );
		if ( ! $order instanceof \WC_Order || ! $this->ownership->can_access_order( $order, $session ) ) {
			return self::with_notice( $list_url, Notices::NOT_FOUND );
		}

		$is_customer = Ownership::is_customer( get_current_user_id(), (int) $order->get_customer_id() );
		$source      = $is_customer ? ReturnRequest::SOURCE_ACCOUNT : ReturnRequest::SOURCE_GUEST;
		$customer_id = $is_customer ? get_current_user_id() : 0;
		$guest       = ! $is_customer || self::CONTEXT_GUEST === $context;

		$form_url = $guest ? Pages::guest_url( $page_id ) : Pages::account_url( (string) $order_id );

		$lines      = $this->parser->parse( $post['lines'] ?? null, count( $order->get_items( 'line_item' ) ) );
		$resolution = is_string( $post['resolution'] ?? null ) ? sanitize_key( $post['resolution'] ) : '';

		// The submitted form for extensions (`dhyan_returns_submission_errors`): sanitized when read, without the nonce.
		$context = $post;
		unset( $context['_wpnonce'], $context['_wp_http_referer'] );

		try {
			$request = $this->requests->create( $order, $lines, $resolution, $source, $customer_id, $context );
		} catch ( ValidationException $e ) {
			$target = add_query_arg( Notices::ERRORS_QUERY_ARG, Notices::encode_errors( $e->get_errors(), array_keys( Labels::extension_messages() ) ), $form_url );
			// Keep what was typed for one redirect: a random key in the URL, the values on the server.
			$key = $this->refill->store( $order_id, FormRefill::owner( get_current_user_id(), $session ), $lines, $resolution );

			$target = '' === $key ? $target : add_query_arg( FormRefill::QUERY_ARG, $key, $target );

			return $target . '#' . Notices::SUMMARY_ID;
		} catch ( \RuntimeException $e ) {
			self::log( 'Return request could not be stored; the transaction was rolled back.' );
			return self::with_notice( $form_url, Notices::FAILED );
		}

		$detail = $guest
			? add_query_arg( Pages::REQUEST_ARG, $request->get_public_id(), Pages::guest_url( $page_id ) )
			: Pages::account_url( $request->get_public_id() );

		return self::with_notice( $detail, Notices::SUBMITTED );
	}

	/**
	 * Cancel a request the visitor owns, while it is still `requested`.
	 *
	 * The nonce (per request) is CSRF protection only; `cancel_by_customer()`
	 * authorizes by ownership. A request that does not exist and one that is
	 * not the visitor's answer the same `not_found` notice.
	 *
	 * @param array<string|int, mixed> $post Unslashed POST.
	 */
	public function cancel( array $post ): string {
		$context   = self::CONTEXT_GUEST === ( $post['context'] ?? '' ) ? self::CONTEXT_GUEST : self::CONTEXT_ACCOUNT;
		$page_id   = self::page_id( $post );
		$public_id = is_string( $post['request'] ?? null ) && PublicId::is_valid( $post['request'] ) ? $post['request'] : '';
		$guest     = self::CONTEXT_GUEST === $context || ! is_user_logged_in();
		$list_url  = $guest ? Pages::guest_url( $page_id ) : Pages::account_url();

		if ( '' === $public_id || ! self::nonce_ok( $post, self::cancel_nonce_action( $public_id ) ) ) {
			return self::with_notice( $list_url, Notices::EXPIRED );
		}

		$request = ( new RequestRepository() )->find_by_public_id( $public_id );
		if ( null === $request ) {
			return self::with_notice( $list_url, Notices::NOT_FOUND );
		}

		$detail = $guest
			? add_query_arg( Pages::REQUEST_ARG, $request->get_public_id(), Pages::guest_url( $page_id ) )
			: Pages::account_url( $request->get_public_id() );

		try {
			$this->requests->cancel_by_customer( $request->get_id(), GuestSession::current( $this->cookie, $this->tokens ) );
		} catch ( AuthorizationException $e ) {
			return self::with_notice( $list_url, Notices::NOT_FOUND );
		} catch ( ValidationException $e ) {
			if ( in_array( ActionError::INVALID_TRANSITION, $e->get_codes(), true ) ) {
				return self::with_notice( $detail, Notices::NOT_CANCELLABLE );
			}
			return self::with_notice( $detail, Notices::FAILED );
		} catch ( \RuntimeException $e ) {
			self::log( 'A return request could not be cancelled; the transaction was rolled back.' );
			return self::with_notice( $detail, Notices::FAILED );
		}

		return self::with_notice( $detail, Notices::CANCELLED );
	}

	/**
	 * Nonce action of the cancel form of one request.
	 *
	 * @param string $public_id Request public ID.
	 */
	public static function cancel_nonce_action( string $public_id ): string {
		return self::ACTION_CANCEL . '_' . $public_id;
	}

	/**
	 * End the guest session.
	 *
	 * @param array<string|int, mixed> $post Unslashed POST.
	 */
	public function end_session( array $post ): string {
		$back = Pages::guest_url( self::page_id( $post ) );

		if ( ! self::nonce_ok( $post, self::ACTION_END_SESSION ) ) {
			return self::with_notice( $back, Notices::EXPIRED );
		}

		$this->cookie->clear();

		return self::with_notice( $back, Notices::SESSION_ENDED );
	}

	/**
	 * The nonce action of the form posted to an admin-post hook.
	 *
	 * @param string                   $hook Current admin-post hook.
	 * @param array<string|int, mixed> $post Sanitized POST.
	 */
	private static function nonce_action_for( string $hook, array $post ): string {
		$action = (string) preg_replace( '/^admin_post_(?:nopriv_)?/', '', $hook );
		switch ( $action ) {
			case self::ACTION_SUBMIT:
				return self::submit_nonce_action( isset( $post['order_id'] ) && is_scalar( $post['order_id'] ) ? absint( $post['order_id'] ) : 0 );
			case self::ACTION_CANCEL:
				return self::cancel_nonce_action( is_string( $post['request'] ?? null ) && PublicId::is_valid( $post['request'] ) ? $post['request'] : '' );
			default:
				return $action; // Lookup, redeem and end session use the action name as the nonce action.
		}
	}

	/**
	 * Nonce action of the request form of one order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function submit_nonce_action( int $order_id ): string {
		return self::ACTION_SUBMIT . '_' . $order_id;
	}

	/**
	 * Whether the posted `_wpnonce` is valid for an action.
	 *
	 * @param array<string|int, mixed> $post   Unslashed POST.
	 * @param string                   $action Nonce action.
	 */
	private static function nonce_ok( array $post, string $action ): bool {
		$nonce = is_string( $post['_wpnonce'] ?? null ) ? sanitize_text_field( $post['_wpnonce'] ) : '';

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
	}

	/**
	 * Posted page ID (checked by Pages::guest_page_id() before any use).
	 *
	 * @param array<string|int, mixed> $post Unslashed POST.
	 */
	private static function page_id( array $post ): int {
		return isset( $post['page_id'] ) && is_scalar( $post['page_id'] ) ? absint( $post['page_id'] ) : 0;
	}

	/**
	 * Add a notice code to a URL.
	 *
	 * @param string $url  URL.
	 * @param string $code Notices code.
	 */
	private static function with_notice( string $url, string $code ): string {
		return add_query_arg( Notices::QUERY_ARG, $code, $url );
	}

	/**
	 * Log a failure without personal data or tokens.
	 *
	 * @param string $message Fixed message.
	 */
	private static function log( string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'dhyan-returns' ) );
		}
	}
}
