<?php
/**
 * Downloading a request's return label / instructions file.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Files;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Access\GuestSession;
use DhyanSoftware\Returns\Access\Ownership;
use DhyanSoftware\Returns\Domain\PublicId;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\RequestRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to a stored file (LabelStorage is never linked):
 *
 * - **merchant**: `admin-post.php?action=dhyan_returns_admin_label_download&request_id=N&_wpnonce=…`
 *   (GET; no `nopriv` variant): capability, then the nonce of that request;
 * - **customer**: a POST form on the request page to `dhyan_returns_label`
 *   (logged-in and `nopriv`): the nonce of that request (CSRF only), then
 *   ownership (`Ownership::can_access_request()`: the order's customer, or a
 *   guest session cookie bound to the order and its current billing email),
 *   and only while the request is approved or received.
 *
 * A wrong nonce answers 403. A request that does not exist, is not the
 * visitor's, is in another status or has no file answers the same 404, so
 * nothing tells a stranger whether a file exists. The file is sent as
 * `Content-Disposition: attachment` with its checked type,
 * `X-Content-Type-Options: nosniff` and no-cache headers, under the name
 * `return-label-R-000123.<ext>`.
 */
final class LabelDownload {

	public const ADMIN_ACTION = 'dhyan_returns_admin_label_download';

	public const ACTION = 'dhyan_returns_label';

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Ownership.
	 *
	 * @var Ownership
	 */
	private Ownership $ownership;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests  Request storage.
	 * @param Ownership|null         $ownership Ownership.
	 */
	public function __construct( ?RequestRepository $requests = null, ?Ownership $ownership = null ) {
		$this->requests  = $requests ?? new RequestRepository();
		$this->ownership = $ownership ?? new Ownership();
	}

	/**
	 * Register the merchant download (admin requests only).
	 */
	public static function register_admin(): void {
		add_action( 'admin_post_' . self::ADMIN_ACTION, array( self::class, 'dispatch_admin' ) );
	}

	/**
	 * Register the customer download (logged in and guests).
	 */
	public static function register_portal(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'dispatch_portal' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'dispatch_portal' ) );
	}

	/**
	 * Nonce action of the merchant link of one request.
	 *
	 * @param int $request_id Request ID.
	 */
	public static function admin_nonce_action( int $request_id ): string {
		return self::ADMIN_ACTION . '_' . $request_id;
	}

	/**
	 * Nonce action of the customer form of one request.
	 *
	 * @param string $public_id Request public ID.
	 */
	public static function nonce_action( string $public_id ): string {
		return self::ACTION . '_' . $public_id;
	}

	/**
	 * The merchant's download link of a request.
	 *
	 * @param int $request_id Request ID.
	 */
	public static function admin_url( int $request_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'     => self::ADMIN_ACTION,
					'request_id' => (string) $request_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::admin_nonce_action( $request_id )
		);
	}

	/**
	 * Hooked: the merchant's download (GET).
	 */
	public static function dispatch_admin(): void {
		if ( ! Capability::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage returns.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}

		$request_id = isset( $_GET['request_id'] ) && is_scalar( $_GET['request_id'] ) ? absint( wp_unslash( $_GET['request_id'] ) ) : 0;
		check_admin_referer( self::admin_nonce_action( $request_id ) );

		$found = ( new self() )->for_merchant( $request_id );
		if ( null === $found ) {
			self::not_found();
		}

		self::send( $found['request'], $found['label'] );
	}

	/**
	 * Hooked: the customer's download (POST).
	 */
	public static function dispatch_portal(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs a form submission.', 'dhyan-returns' ), '', array( 'response' => 405 ) );
		}

		// The two values of the form, sanitized when read; CSRF first: a wrong nonce stops here (for_customer() checks it again).
		$post = array(
			'request'  => isset( $_POST['request'] ) && is_string( $_POST['request'] ) ? sanitize_text_field( wp_unslash( $_POST['request'] ) ) : '',
			'_wpnonce' => isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '',
		);
		if ( '' === $post['_wpnonce'] || false === wp_verify_nonce( $post['_wpnonce'], self::nonce_action( $post['request'] ) ) ) {
			wp_die( esc_html__( 'This link has expired. Open your return request again.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}

		$result = ( new self() )->for_customer( $post, GuestSession::current() );
		if ( 403 === $result['status'] ) {
			wp_die( esc_html__( 'This link has expired. Open your return request again.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}
		if ( 200 !== $result['status'] || ! isset( $result['request'], $result['label'] ) ) {
			self::not_found();
		}

		self::send( $result['request'], $result['label'] );
	}

	/**
	 * The request and file a merchant may download (the caller checked the capability and the nonce).
	 *
	 * @param int $request_id Request ID.
	 * @return array{request: ReturnRequest, label: array{file: string, type: string, size: int, added_at: string}}|null
	 */
	public function for_merchant( int $request_id ): ?array {
		if ( ! Capability::current_user_can_manage() ) {
			return null;
		}

		$request = $this->requests->find_by_id_fresh( $request_id );
		$label   = null === $request ? null : LabelService::label( $request );

		return null === $request || null === $label ? null : array(
			'request' => $request,
			'label'   => $label,
		);
	}

	/**
	 * Decide a customer's download: 403 for a wrong nonce, 404 for anything
	 * else that is not allowed, 200 with the request and file.
	 *
	 * @param array<string, string> $post    `request` (public ID) and `_wpnonce`.
	 * @param GuestSession|null     $session The visitor's guest session, if any.
	 * @return array{status: int, request?: ReturnRequest, label?: array{file: string, type: string, size: int, added_at: string}}
	 */
	public function for_customer( array $post, ?GuestSession $session ): array {
		$public_id = $post['request'] ?? '';
		$nonce     = $post['_wpnonce'] ?? '';
		if ( ! PublicId::is_valid( $public_id ) || '' === $nonce || false === wp_verify_nonce( $nonce, self::nonce_action( $public_id ) ) ) {
			return array( 'status' => 403 );
		}

		$request = $this->requests->find_by_public_id( $public_id );
		if ( null === $request || ! $this->ownership->can_access_request( $request, $session ) ) {
			return array( 'status' => 404 );
		}

		$request = $this->requests->find_by_id_fresh( $request->get_id() );
		$label   = null === $request ? null : LabelService::label( $request );
		if ( null === $request || null === $label || ! LabelRules::customer_may_download( $request->get_status() ) ) {
			return array( 'status' => 404 );
		}

		return array(
			'status'  => 200,
			'request' => $request,
			'label'   => $label,
		);
	}

	/**
	 * The response headers of a download.
	 *
	 * @param ReturnRequest                                                  $request Request.
	 * @param array{file: string, type: string, size: int, added_at: string} $label   File.
	 * @param int                                                            $length  Content length.
	 * @return array<string, string>
	 */
	public static function headers( ReturnRequest $request, array $label, int $length ): array {
		return array(
			'Content-Type'           => $label['type'],
			'Content-Disposition'    => 'attachment; filename="' . LabelRules::download_name( $request->get_number(), $label['type'] ) . '"',
			'Content-Length'         => (string) $length,
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control'          => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'Referrer-Policy'        => 'no-referrer',
		);
	}

	/**
	 * Send the file and stop.
	 *
	 * @param ReturnRequest                                                  $request Request.
	 * @param array{file: string, type: string, size: int, added_at: string} $label   File.
	 * @return never
	 */
	private static function send( ReturnRequest $request, array $label ): void {
		$contents = LabelStorage::contents( $label['file'] );
		if ( null === $contents ) {
			self::not_found();
		}

		nocache_headers();
		foreach ( self::headers( $request, $label, strlen( $contents ) ) as $name => $value ) {
			header( $name . ': ' . $value );
		}
		file_put_contents( 'php://output', $contents );
		exit;
	}

	/**
	 * Stop with the one "not found" answer.
	 *
	 * @return never
	 */
	private static function not_found(): void {
		wp_die( esc_html__( 'This file is not available.', 'dhyan-returns' ), '', array( 'response' => 404 ) );
	}
}
