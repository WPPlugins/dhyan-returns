<?php
/**
 * CSV cells and lines (pure).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One CSV line of the return requests export (M16), RFC 4180 style: every
 * field in double quotes, inner quotes doubled, CRLF line end.
 *
 * Formula-injection guard: a spreadsheet treats a cell that starts with `=`,
 * `+`, `-` or `@` as a formula (and a tab, line break or leading spaces can
 * hide one), so such a value gets a leading apostrophe and is shown as text. The full-width
 * forms `＝ ＋ － ＠` are guarded too, because some spreadsheet apps normalise
 * them. The export writes no negative numbers, so no amount is changed.
 *
 * Plain PHP (no WordPress calls), so it is unit-tested without WordPress.
 */
final class CsvCell {

	/** UTF-8 byte order mark (lets Excel on Windows read UTF-8 text correctly). */
	public const BOM = "\xEF\xBB\xBF";

	/** Characters that make a spreadsheet read a cell as a formula, when they come first. */
	private const TRIGGERS = array( '=', '+', '-', '@', "\t", "\r", "\n", '＝', '＋', '－', '＠' );

	/**
	 * A value safe to open in a spreadsheet: guarded when it starts with a
	 * trigger, also behind leading white space (spaces, line breaks, no-break
	 * and ideographic spaces), because some importers trim it before reading
	 * the cell.
	 *
	 * @param string $value Cell value.
	 */
	public static function safe( string $value ): string {
		$trimmed = preg_replace( '/^[\s\x{00A0}\x{3000}]+/u', '', $value );
		$start   = is_string( $trimmed ) ? $trimmed : ltrim( $value );

		foreach ( self::TRIGGERS as $trigger ) {
			if ( str_starts_with( $value, $trigger ) || str_starts_with( $start, $trigger ) ) {
				return "'" . $value;
			}
		}

		return $value;
	}

	/**
	 * One CSV line: guarded, quoted fields, CRLF at the end.
	 *
	 * @param array<int, string|int> $cells Cells.
	 */
	public static function line( array $cells ): string {
		$fields = array();
		foreach ( $cells as $cell ) {
			$fields[] = '"' . str_replace( '"', '""', self::safe( (string) $cell ) ) . '"';
		}

		return implode( ',', $fields ) . "\r\n";
	}
}
