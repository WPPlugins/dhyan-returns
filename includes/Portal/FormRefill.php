<?php
/**
 * Posted request form values kept for one redirect.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Portal;

use DhyanSoftware\Returns\Access\GuestSession;
use DhyanSoftware\Returns\Access\RandomSource;
use DhyanSoftware\Returns\Access\SystemRandom;

defined( 'ABSPATH' ) || exit;

/**
 * When the request form comes back with errors, the customer's quantities,
 * reasons, comments and chosen outcome are kept on the server for ten
 * minutes, so the form is refilled once (M5 review, "not blocking" 1).
 *
 * The URL carries only a random 128-bit key (32 hex characters), never the
 * values or the email. The stored entry is bound to the visitor (user ID and
 * guest session row ID) and the order; it is read once and deleted, and is
 * ignored for any other visitor, session or order.
 */
final class FormRefill {

	public const QUERY_ARG = 'dhyan_returns_form';

	public const PREFIX = 'dhyan_returns_refill_';

	public const TTL = 600;

	/**
	 * Random bytes.
	 *
	 * @var RandomSource
	 */
	private RandomSource $random;

	/**
	 * Constructor.
	 *
	 * @param RandomSource|null $random Random bytes.
	 */
	public function __construct( ?RandomSource $random = null ) {
		$this->random = $random ?? new SystemRandom();
	}

	/**
	 * Who the values belong to: the user ID and the guest session row ID
	 * ('' for a visitor with neither, whose values are never stored).
	 *
	 * @param int               $user_id Current user ID (0 when logged out).
	 * @param GuestSession|null $session Guest session, if any.
	 */
	public static function owner( int $user_id, ?GuestSession $session ): string {
		$session_id = null !== $session ? $session->get_token_id() : 0;
		if ( $user_id < 1 && $session_id < 1 ) {
			return '';
		}

		return 'u' . max( 0, $user_id ) . ':s' . max( 0, $session_id );
	}

	/**
	 * Whether a string has the key format.
	 *
	 * @param string $key Key.
	 */
	public static function is_key( string $key ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}\z/', $key );
	}

	/**
	 * Keep the posted values; returns the key for the redirect URL ('' when nothing was stored).
	 *
	 * @param int                                                                                   $order_id   Order ID.
	 * @param string                                                                                $owner      FormRefill::owner().
	 * @param array<int, array{order_item_id: int, qty: int, reason_code: string, comment: string}> $lines      Parsed lines (sanitized).
	 * @param string                                                                                $resolution Posted outcome (sanitized).
	 */
	public function store( int $order_id, string $owner, array $lines, string $resolution ): string {
		if ( $order_id < 1 || '' === $owner ) {
			return '';
		}

		$values = array();
		foreach ( array_slice( $lines, 0, 200 ) as $line ) {
			$item_id = (int) $line['order_item_id'];
			if ( $item_id < 1 ) {
				continue;
			}
			$values[ $item_id ] = array(
				'qty'     => max( 0, (int) $line['qty'] ),
				'reason'  => substr( (string) $line['reason_code'], 0, 40 ),
				'comment' => substr( (string) $line['comment'], 0, 4000 ),
			);
		}

		$key = bin2hex( $this->random->bytes( 16 ) );

		$stored = set_transient(
			self::PREFIX . $key,
			array(
				'owner'      => $owner,
				'order_id'   => $order_id,
				'lines'      => $values,
				'resolution' => substr( $resolution, 0, 40 ),
			),
			self::TTL
		);

		return $stored ? $key : '';
	}

	/**
	 * Read the values once (and delete them) when the key, visitor and order match.
	 *
	 * @param string $key      Key from the URL.
	 * @param int    $order_id Order of the form shown.
	 * @param string $owner    FormRefill::owner() of the current visitor.
	 * @return array{lines: array<int, array{qty: int, reason: string, comment: string}>, resolution: string}|null
	 */
	public function take( string $key, int $order_id, string $owner ): ?array {
		if ( ! self::is_key( $key ) || '' === $owner || $order_id < 1 ) {
			return null;
		}

		$entry = get_transient( self::PREFIX . $key );
		if ( ! is_array( $entry ) || ! is_string( $entry['owner'] ?? null ) || ! hash_equals( $entry['owner'], $owner ) || (int) ( $entry['order_id'] ?? 0 ) !== $order_id ) {
			return null;
		}

		delete_transient( self::PREFIX . $key );

		$lines = array();
		foreach ( is_array( $entry['lines'] ?? null ) ? $entry['lines'] : array() as $item_id => $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$lines[ (int) $item_id ] = array(
				'qty'     => max( 0, (int) ( $line['qty'] ?? 0 ) ),
				'reason'  => is_string( $line['reason'] ?? null ) ? $line['reason'] : '',
				'comment' => is_string( $line['comment'] ?? null ) ? $line['comment'] : '',
			);
		}

		return array(
			'lines'      => $lines,
			'resolution' => is_string( $entry['resolution'] ?? null ) ? $entry['resolution'] : '',
		);
	}
}
