<?php
/**
 * The person a privacy export or erasure is for.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Access\EmailHasher;
use DhyanSoftware\Returns\Domain\ReturnRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Requests belong to the subject when their stored email equals the
 * subject's email (case-insensitive, surrounding spaces ignored) OR their
 * customer ID is the WordPress user who has that email. The database query
 * pre-selects on the indexed columns (whose collation may also treat
 * accented letters as equal); matches() is the strict check every row has
 * to pass, so another customer's request is never exported or erased.
 */
final class Subject {

	/**
	 * Normalised email.
	 *
	 * @var string
	 */
	private string $email;

	/**
	 * WordPress user ID with that email, 0 if none.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Constructor.
	 *
	 * @param string $email   Email address.
	 * @param int    $user_id WordPress user ID with that email, 0 if none.
	 */
	public function __construct( string $email, int $user_id = 0 ) {
		$this->email   = EmailHasher::normalise( $email );
		$this->user_id = max( 0, $user_id );
	}

	/**
	 * The subject of the email WordPress's privacy tools pass, or null when
	 * it is not a usable address.
	 *
	 * @param mixed $email Email address from WordPress.
	 */
	public static function from_email( $email ): ?self {
		if ( ! is_string( $email ) ) {
			return null;
		}

		$email = trim( $email );
		if ( '' === $email || strlen( $email ) > 254 || 1 !== substr_count( $email, '@' ) ) {
			return null;
		}

		$user = get_user_by( 'email', $email );

		return new self( $email, $user instanceof \WP_User ? (int) $user->ID : 0 );
	}

	/**
	 * Normalised email.
	 */
	public function get_email(): string {
		return $this->email;
	}

	/**
	 * WordPress user ID, 0 if none.
	 */
	public function get_user_id(): int {
		return $this->user_id;
	}

	/**
	 * Whether a request belongs to the subject.
	 *
	 * @param ReturnRequest $request Request.
	 */
	public function matches( ReturnRequest $request ): bool {
		if ( $this->user_id > 0 && $request->get_customer_id() === $this->user_id ) {
			return true;
		}

		return '' !== $this->email && EmailHasher::normalise( $request->get_customer_email() ) === $this->email;
	}
}
