<?php
/**
 * The posted refund and store credit forms (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Resolution\RefundLine;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the posted refund form into RefundLine objects, refusing anything
 * malformed before the refund service sees it. The service still checks
 * every line against a fresh, unfiltered maximum under the order lock;
 * this parser only makes sure what it passes on is well-formed and names
 * the field of each problem.
 *
 * Form shape: `lines[<order item ID>][qty|total|restock]` and
 * `lines[<order item ID>][tax][<tax rate ID>]`; `shipping`. A line with
 * quantity 0 or no quantity is not refunded. Amounts accept digits with at
 * most one decimal separator (a dot, or the store's separator); no signs,
 * exponents, spaces inside or thousand separators. The normalized value is
 * passed through the given formatter (WooCommerce's `wc_format_decimal()`
 * with the price decimals) and must then still be a plain amount.
 *
 * Plain PHP (no WordPress calls): the formatter is injected, so the parser is
 * unit-tested without WordPress.
 */
final class RefundForm {

	/** Largest quantity accepted in one field. */
	public const MAX_QTY = 999999;

	/** Most posted lines read (a form has one per request item). */
	public const MAX_LINES = 200;

	/** Most tax rates read per line. */
	public const MAX_TAX_RATES = 20;

	/**
	 * Formats a normalized decimal string (for example wc_format_decimal()).
	 *
	 * @var callable
	 */
	private $format;

	/**
	 * The store's decimal separator (a dot is always accepted too).
	 *
	 * @var string
	 */
	private string $separator;

	/**
	 * Constructor.
	 *
	 * @param callable $format    Formats a normalized decimal string: fn( string ): string.
	 * @param string   $separator Store decimal separator.
	 */
	public function __construct( callable $format, string $separator = '.' ) {
		$this->format    = $format;
		$this->separator = 1 === strlen( $separator ) && 1 !== preg_match( '/[\d\s+\-eE]/', $separator ) ? $separator : '.';
	}

	/**
	 * Parse the posted lines and shipping.
	 *
	 * @param mixed           $raw_lines    Posted `lines` (unslashed).
	 * @param mixed           $raw_shipping Posted `shipping` (unslashed).
	 * @param array<int, int> $limits       Order item ID => most units that may be refunded (the lines on the form).
	 * @return array{lines: RefundLine[], shipping: string, errors: array<int, array{code: string, item_id: int}>}
	 */
	public function parse( $raw_lines, $raw_shipping, array $limits ): array {
		$lines  = array();
		$errors = array();

		$raw_lines = is_array( $raw_lines ) ? $raw_lines : array();
		if ( count( $raw_lines ) > self::MAX_LINES ) {
			return array(
				'lines'    => array(),
				'shipping' => '0',
				'errors'   => array( self::error( ActionError::LINE_INVALID ) ),
			);
		}

		foreach ( $raw_lines as $key => $raw ) {
			$item_id = self::id( $key );
			if ( $item_id < 1 || ! isset( $limits[ $item_id ] ) ) {
				$errors[] = self::error( ActionError::LINE_INVALID );
				continue;
			}
			if ( ! is_array( $raw ) ) {
				$errors[] = self::error( ActionError::LINE_INVALID, $item_id );
				continue;
			}

			$qty = self::quantity( $raw['qty'] ?? '' );
			if ( null === $qty || $qty > $limits[ $item_id ] ) {
				$errors[] = self::error( ActionError::QTY_INVALID, $item_id );
				continue;
			}
			if ( 0 === $qty ) {
				continue; // Not refunded.
			}

			$total = $this->amount( $raw['total'] ?? '', true );
			if ( null === $total ) {
				$errors[] = self::error( ActionError::AMOUNT_INVALID, $item_id );
			}

			$taxes     = array();
			$raw_taxes = $raw['tax'] ?? array();
			$tax_valid = is_array( $raw_taxes ) && count( $raw_taxes ) <= self::MAX_TAX_RATES;
			foreach ( $tax_valid ? $raw_taxes : array() as $rate_key => $raw_tax ) {
				$rate_id = self::id( $rate_key );
				$tax     = $this->amount( $raw_tax, true );
				if ( $rate_id < 1 || null === $tax ) {
					$tax_valid = false;
					break;
				}
				$taxes[ $rate_id ] = $tax;
			}
			if ( ! $tax_valid ) {
				$errors[] = self::error( ActionError::TAX_INVALID, $item_id );
			}

			if ( null !== $total && $tax_valid ) {
				$restock           = isset( $raw['restock'] ) && '1' === $raw['restock'];
				$lines[ $item_id ] = new RefundLine( $item_id, $qty, $total, $taxes, $restock );
			}
		}

		$shipping = $this->amount( $raw_shipping, true );
		if ( null === $shipping ) {
			$errors[] = self::error( ActionError::SHIPPING_INVALID );
			$shipping = '0';
		}

		if ( array() === $errors && array() === $lines ) {
			$errors[] = self::error( ActionError::NO_LINES );
		}

		return array(
			'lines'    => array_values( $lines ),
			'shipping' => $shipping,
			'errors'   => $errors,
		);
	}

	/**
	 * A posted amount as a plain decimal string, or null when malformed.
	 *
	 * @param mixed $raw        Posted value (unslashed).
	 * @param bool  $empty_zero Whether an empty value means 0 (otherwise it is malformed).
	 */
	public function amount( $raw, bool $empty_zero = false ): ?string {
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return null;
		}

		$value = trim( (string) $raw );
		if ( '' === $value ) {
			if ( ! $empty_zero ) {
				return null;
			}
			$value = '0';
		}

		$separators = '.' === $this->separator ? '\.' : '[.' . preg_quote( $this->separator, '/' ) . ']';
		if ( strlen( $value ) > 30 || 1 !== preg_match( '/^\d{1,15}(?:' . $separators . '\d{1,8})?\z/', $value ) ) {
			return null;
		}

		$normalized = str_replace( $this->separator, '.', $value );
		$formatted  = (string) ( $this->format )( $normalized );

		return RefundLine::is_amount( $formatted ) ? $formatted : null;
	}

	/**
	 * A posted quantity, or null when malformed. Empty means 0.
	 *
	 * @param mixed $raw Posted value (unslashed).
	 */
	public static function quantity( $raw ): ?int {
		if ( is_int( $raw ) ) {
			return $raw >= 0 && $raw <= self::MAX_QTY ? $raw : null;
		}
		if ( ! is_string( $raw ) ) {
			return null;
		}

		$value = trim( $raw );
		if ( '' === $value ) {
			return 0;
		}

		return 1 === preg_match( '/^\d{1,6}\z/', $value ) ? (int) $value : null;
	}

	/**
	 * A positive ID from an array key (0 when it is not one).
	 *
	 * @param int|string $key Array key.
	 */
	private static function id( $key ): int {
		if ( is_int( $key ) ) {
			return max( 0, $key );
		}

		return 1 === preg_match( '/^[1-9]\d{0,18}\z/', $key ) ? (int) $key : 0;
	}

	/**
	 * An error entry.
	 *
	 * @param string $code    ActionError code.
	 * @param int    $item_id Order item ID (0 = the whole form).
	 * @return array{code: string, item_id: int}
	 */
	private static function error( string $code, int $item_id = 0 ): array {
		return array(
			'code'    => $code,
			'item_id' => $item_id,
		);
	}
}
