<?php
/**
 * The merchant's typed values kept for one redirect after a refused action.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\RandomSource;
use DhyanSoftware\Returns\Access\SystemRandom;

defined( 'ABSPATH' ) || exit;

/**
 * When a merchant action on the request screen is refused (a field error, an
 * unticked confirmation, a refused refund) the handler redirects back to the
 * screen (POST → redirect → GET). The fields the merchant typed are kept on
 * the server for ten minutes so the form is filled in again once (M18; the
 * admin counterpart of `Portal\FormRefill`).
 *
 * - Kept: the message, reason or note of approve / reject / mark received /
 *   complete; the refund's quantities, amounts, taxes, restock boxes,
 *   shipping and "refund through the gateway" box; the store credit amount.
 * - Never kept: the nonce, the confirmation box (it must be ticked again),
 *   the label file, anything of another step.
 * - The URL carries only a random 128-bit key (32 hex characters). The entry
 *   is bound to the user and the request; it is read once and deleted, and
 *   is ignored for any other user or request.
 * - Not kept when the action changed something (a refund or credit whose
 *   own record failed): the screen then shows what happened instead.
 *
 * values(), apply() and should_keep() are pure (no WordPress calls).
 */
final class ActionRefill {

	public const QUERY_ARG = 'dhyan_returns_refill';

	public const PREFIX = 'dhyan_returns_admin_refill_';

	public const TTL = 600;

	/** Longest text kept (the services accept 2000 characters; a longer text is refused and kept for editing). */
	public const MAX_TEXT = 4000;

	/** Longest amount or quantity kept. */
	public const MAX_NUMBER = 40;

	/** Most refund lines, and taxes per line, kept. */
	public const MAX_LINES = 200;

	/**
	 * The text field of each text step (the form's `name`).
	 *
	 * @var array<string, string>
	 */
	public const TEXT_FIELDS = array(
		ActionHandlers::STEP_APPROVE  => 'message',
		ActionHandlers::STEP_REJECT   => 'reason',
		ActionHandlers::STEP_RECEIVE  => 'note',
		ActionHandlers::STEP_COMPLETE => 'note',
	);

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
	 * Whether a string has the key format.
	 *
	 * @param string $key Key.
	 */
	public static function is_key( string $key ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}\z/', $key );
	}

	/**
	 * Whether the values of a step are kept after this outcome: only for a
	 * step with typed fields, and only when the action was refused and
	 * nothing was changed.
	 *
	 * @param string $step   ActionHandlers::STEP_*.
	 * @param string $notice Notices code of the redirect.
	 */
	public static function should_keep( string $step, string $notice ): bool {
		if ( ! isset( self::TEXT_FIELDS[ $step ] ) && ActionHandlers::STEP_REFUND !== $step && ActionHandlers::STEP_CREDIT !== $step ) {
			return false;
		}

		// WooCommerce refunded or the coupon was saved, only our record failed: something changed.
		if ( Notices::REFUND_RECORD_FAILED === $notice || Notices::CREDIT_RECORD_FAILED === $notice ) {
			return false;
		}

		return Notices::is_error( $notice );
	}

	/**
	 * The fields of one step from the posted values, in the form's own shape
	 * (so the result can be passed through again). Empty when there is
	 * nothing to keep.
	 *
	 * @param string                   $step  ActionHandlers::STEP_*.
	 * @param array<string|int, mixed> $post  Posted (or stored) values.
	 * @param callable|null            $clean Sanitizer for each kept string (null = keep as given).
	 * @return array<string, mixed>
	 */
	public static function values( string $step, array $post, ?callable $clean = null ): array {
		$clean = $clean ?? static function ( string $value ): string {
			return $value;
		};

		if ( isset( self::TEXT_FIELDS[ $step ] ) ) {
			$field = self::TEXT_FIELDS[ $step ];
			$text  = self::text( $post[ $field ] ?? null, self::MAX_TEXT, $clean );

			return '' === trim( $text ) ? array() : array( $field => $text );
		}

		if ( ActionHandlers::STEP_CREDIT === $step ) {
			$amount = self::text( $post['amount'] ?? null, self::MAX_NUMBER, $clean );

			return '' === $amount ? array() : array( 'amount' => $amount );
		}

		if ( ActionHandlers::STEP_REFUND !== $step ) {
			return array();
		}

		$lines = array();
		foreach ( is_array( $post['lines'] ?? null ) ? array_slice( $post['lines'], 0, self::MAX_LINES, true ) : array() as $item_id => $line ) {
			$item_id = is_int( $item_id ) || 1 === preg_match( '/^\d+\z/', (string) $item_id ) ? (int) $item_id : 0;
			if ( $item_id < 1 || ! is_array( $line ) ) {
				continue;
			}

			$kept = array(
				'qty'   => self::text( $line['qty'] ?? null, self::MAX_NUMBER, $clean ),
				'total' => self::text( $line['total'] ?? null, self::MAX_NUMBER, $clean ),
				'tax'   => array(),
			);
			foreach ( is_array( $line['tax'] ?? null ) ? array_slice( $line['tax'], 0, self::MAX_LINES, true ) : array() as $rate_id => $tax ) {
				$rate_id = is_int( $rate_id ) || 1 === preg_match( '/^\d+\z/', (string) $rate_id ) ? (int) $rate_id : 0;
				if ( $rate_id > 0 ) {
					$kept['tax'][ $rate_id ] = self::text( $tax, self::MAX_NUMBER, $clean );
				}
			}
			if ( '1' === ( $line['restock'] ?? null ) ) {
				$kept['restock'] = '1';
			}

			$lines[ $item_id ] = $kept;
		}

		$values = array(
			'lines'    => $lines,
			'shipping' => self::text( $post['shipping'] ?? null, self::MAX_NUMBER, $clean ),
		);
		if ( '1' === ( $post['refund_payment'] ?? null ) ) {
			$values['refund_payment'] = '1';
		}

		return $values;
	}

	/**
	 * Put kept values into the screen's forms (only into a form of that step
	 * that is still shown, and only into its own fields).
	 *
	 * @param array<string, mixed> $forms  RequestScreen forms.
	 * @param string               $step   ActionHandlers::STEP_* the values belong to.
	 * @param array<string, mixed> $values values() of that step.
	 * @return array<string, mixed>
	 */
	public static function apply( array $forms, string $step, array $values ): array {
		if ( array() === $values || ! isset( $forms[ $step ] ) || ! is_array( $forms[ $step ] ) || ! empty( $forms[ $step ]['unavailable'] ) ) {
			return $forms;
		}

		if ( isset( self::TEXT_FIELDS[ $step ] ) ) {
			$text = $values[ self::TEXT_FIELDS[ $step ] ] ?? null;
			if ( is_string( $text ) ) {
				$forms[ $step ]['text'] = $text;
			}
			return $forms;
		}

		if ( ActionHandlers::STEP_CREDIT === $step ) {
			if ( is_string( $values['amount'] ?? null ) ) {
				$forms[ $step ]['amount'] = $values['amount'];
			}
			return $forms;
		}

		if ( ActionHandlers::STEP_REFUND !== $step || ! is_array( $forms[ $step ]['lines'] ?? null ) ) {
			return $forms;
		}

		$kept = is_array( $values['lines'] ?? null ) ? $values['lines'] : array();
		foreach ( $forms[ $step ]['lines'] as $index => $line ) {
			$item_id = (int) ( $line['item_id'] ?? 0 );
			if ( ! isset( $kept[ $item_id ] ) || ! is_array( $kept[ $item_id ] ) ) {
				continue;
			}
			$value = $kept[ $item_id ];

			$forms[ $step ]['lines'][ $index ]['qty']     = is_string( $value['qty'] ?? null ) ? $value['qty'] : $line['qty'];
			$forms[ $step ]['lines'][ $index ]['total']   = is_string( $value['total'] ?? null ) ? $value['total'] : $line['total'];
			$forms[ $step ]['lines'][ $index ]['restock'] = '1' === ( $value['restock'] ?? null );
			foreach ( is_array( $line['taxes'] ?? null ) ? $line['taxes'] : array() as $tax_index => $tax ) {
				$rate_id = (int) ( $tax['rate_id'] ?? 0 );
				if ( is_array( $value['tax'] ?? null ) && is_string( $value['tax'][ $rate_id ] ?? null ) ) {
					$forms[ $step ]['lines'][ $index ]['taxes'][ $tax_index ]['value'] = $value['tax'][ $rate_id ];
				}
			}
		}

		if ( is_string( $values['shipping'] ?? null ) && '' !== $values['shipping'] ) {
			$forms[ $step ]['shipping_value'] = $values['shipping'];
		}
		$forms[ $step ]['refund_payment'] = '1' === ( $values['refund_payment'] ?? null );

		return $forms;
	}

	/**
	 * Keep the values of a refused action; returns the key for the redirect
	 * URL ('' when nothing was kept).
	 *
	 * @param int                      $user_id    Current user ID.
	 * @param int                      $request_id Request ID.
	 * @param string                   $step       ActionHandlers::STEP_*.
	 * @param array<string|int, mixed> $post       Unslashed POST.
	 */
	public function store( int $user_id, int $request_id, string $step, array $post ): string {
		if ( $user_id < 1 || $request_id < 1 ) {
			return '';
		}

		$values = self::values( $step, $post, 'sanitize_textarea_field' );
		if ( array() === $values ) {
			return '';
		}

		$key    = bin2hex( $this->random->bytes( 16 ) );
		$stored = set_transient(
			self::PREFIX . $key,
			array(
				'user_id'    => $user_id,
				'request_id' => $request_id,
				'step'       => $step,
				'values'     => $values,
			),
			self::TTL
		);

		return $stored ? $key : '';
	}

	/**
	 * Read the values once (and delete them) when the key, user and request match.
	 *
	 * @param string $key        Key from the URL.
	 * @param int    $user_id    Current user ID.
	 * @param int    $request_id Request shown.
	 * @return array{step: string, values: array<string, mixed>}|null
	 */
	public function take( string $key, int $user_id, int $request_id ): ?array {
		if ( ! self::is_key( $key ) || $user_id < 1 || $request_id < 1 ) {
			return null;
		}

		$entry = get_transient( self::PREFIX . $key );
		if ( ! is_array( $entry ) || (int) ( $entry['user_id'] ?? 0 ) !== $user_id || (int) ( $entry['request_id'] ?? 0 ) !== $request_id ) {
			return null;
		}

		delete_transient( self::PREFIX . $key );

		$step = is_string( $entry['step'] ?? null ) && in_array( $entry['step'], ActionHandlers::steps(), true ) ? $entry['step'] : '';
		if ( '' === $step || ! is_array( $entry['values'] ?? null ) ) {
			return null;
		}

		return array(
			'step'   => $step,
			'values' => self::values( $step, $entry['values'] ),
		);
	}

	/**
	 * A kept string ('' for anything else), cut to a length.
	 *
	 * @param mixed    $value  Value.
	 * @param int      $length Longest length (characters).
	 * @param callable $clean  Sanitizer.
	 */
	private static function text( $value, int $length, callable $clean ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return '';
		}

		$text = (string) $clean( (string) $value );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
	}
}
