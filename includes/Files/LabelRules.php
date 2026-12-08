<?php
/**
 * Rules of the return label / instructions file, as pure functions.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Files;

use DhyanSoftware\Returns\Domain\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Plain PHP (no WordPress calls), unit-tested:
 *
 * - which file types are accepted (PDF, PNG, JPEG) and how the three
 *   independent checks must agree (WordPress's check of name and content,
 *   the content's MIME type from fileinfo, and the file's first bytes);
 * - the size limit;
 * - the stored name (random, never the uploaded one) and the download name;
 * - the `data.label` record of a request;
 * - when the customer may download it.
 */
final class LabelRules {

	/** Data key on the request. */
	public const DATA_KEY = 'label';

	/** Default size limit: 5 MB (planning 10 §5). */
	public const DEFAULT_MAX_SIZE = 5242880;

	/** Accepted types: extension => MIME type (the WordPress `mimes` format). */
	public const MIMES = array(
		'pdf'      => 'application/pdf',
		'png'      => 'image/png',
		'jpg|jpeg' => 'image/jpeg',
	);

	/** Stored extension per MIME type. */
	public const EXTENSIONS = array(
		'application/pdf' => 'pdf',
		'image/png'       => 'png',
		'image/jpeg'      => 'jpg',
	);

	/** Statuses in which the merchant may attach or replace a file. */
	public const ATTACH_STATUSES = array( Status::REQUESTED, Status::APPROVED, Status::RECEIVED );

	/** Statuses in which the customer may download it (the items are on their way back). */
	public const DOWNLOAD_STATUSES = array( Status::APPROVED, Status::RECEIVED );

	/**
	 * The size limit in bytes: the filtered value when it is a positive
	 * integer, else the default; never above what the server accepts.
	 *
	 * @param int   $server_max Largest upload the server accepts (`wp_max_upload_size()`).
	 * @param mixed $filtered   Value of `dhyan_returns_label_max_size`.
	 */
	public static function max_size( int $server_max, $filtered ): int {
		$limit = is_int( $filtered ) && $filtered > 0 ? $filtered : min( self::DEFAULT_MAX_SIZE, max( 1, $server_max ) );

		return $server_max > 0 ? min( $limit, $server_max ) : $limit;
	}

	/**
	 * The accepted MIME type of an uploaded file, or '' when it is refused.
	 * All three checks must agree on one accepted type:
	 *
	 * @param string $wp_type    Type from `wp_check_filetype_and_ext()` (name and content; '' when refused).
	 * @param string $finfo_type Type from fileinfo (`finfo_file()`, MIME only; '' when unavailable).
	 * @param string $head       The first bytes of the file (at least 8).
	 */
	public static function accepted_type( string $wp_type, string $finfo_type, string $head ): string {
		if ( ! isset( self::EXTENSIONS[ $wp_type ] ) || $finfo_type !== $wp_type ) {
			return '';
		}

		return self::magic_matches( $wp_type, $head ) ? $wp_type : '';
	}

	/**
	 * Whether the first bytes are those of the type (PDF `%PDF-`, PNG
	 * signature, JPEG SOI marker).
	 *
	 * @param string $type MIME type.
	 * @param string $head First bytes.
	 */
	public static function magic_matches( string $type, string $head ): bool {
		switch ( $type ) {
			case 'application/pdf':
				return 0 === strpos( $head, '%PDF-' );
			case 'image/png':
				return 0 === strpos( $head, "\x89PNG\r\n\x1a\n" );
			case 'image/jpeg':
				return 0 === strpos( $head, "\xFF\xD8\xFF" );
			default:
				return false;
		}
	}

	/**
	 * The stored file name: 32 random hex characters and the type's extension.
	 *
	 * @param string $random_hex 32 lower-case hex characters.
	 * @param string $type       Accepted MIME type.
	 * @throws \InvalidArgumentException When the random part or the type is invalid.
	 */
	public static function stored_name( string $random_hex, string $type ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}\z/', $random_hex ) || ! isset( self::EXTENSIONS[ $type ] ) ) {
			throw new \InvalidArgumentException( 'Invalid stored file name.' );
		}

		return $random_hex . '.' . self::EXTENSIONS[ $type ];
	}

	/**
	 * Whether a name is a stored name (the only names ever read or deleted).
	 *
	 * @param string $name File name.
	 */
	public static function is_stored_name( string $name ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}\.(?:pdf|png|jpg)\z/', $name );
	}

	/**
	 * The file name the browser saves: `return-label-R-000123.pdf`.
	 *
	 * @param string $number Request number.
	 * @param string $type   MIME type.
	 */
	public static function download_name( string $number, string $type ): string {
		$number = 1 === preg_match( '/^R-\d{6,}\z/', $number ) ? $number : 'request';

		return 'return-label-' . $number . '.' . ( self::EXTENSIONS[ $type ] ?? 'bin' );
	}

	/**
	 * The record kept in the request's data.
	 *
	 * @param string $file     Stored name.
	 * @param string $type     MIME type.
	 * @param int    $size     Size in bytes.
	 * @param string $added_at UTC time, Y-m-d H:i:s.
	 * @return array{file: string, type: string, size: int, added_at: string}
	 */
	public static function record( string $file, string $type, int $size, string $added_at ): array {
		return array(
			'file'     => $file,
			'type'     => $type,
			'size'     => $size,
			'added_at' => $added_at,
		);
	}

	/**
	 * The label record of a request's data, or null when there is none or
	 * it is not valid (a tampered name is never used as a path).
	 *
	 * @param array<string, mixed> $data Request data.
	 * @return array{file: string, type: string, size: int, added_at: string}|null
	 */
	public static function from_data( array $data ): ?array {
		$label = $data[ self::DATA_KEY ] ?? null;
		if ( ! is_array( $label ) ) {
			return null;
		}

		$file = $label['file'] ?? null;
		$type = $label['type'] ?? null;
		if ( ! is_string( $file ) || ! self::is_stored_name( $file ) || ! is_string( $type ) || ! isset( self::EXTENSIONS[ $type ] ) ) {
			return null;
		}
		if ( substr( $file, 33 ) !== self::EXTENSIONS[ $type ] ) {
			return null;
		}

		return self::record( $file, $type, max( 0, (int) ( $label['size'] ?? 0 ) ), is_string( $label['added_at'] ?? null ) ? $label['added_at'] : '' );
	}

	/**
	 * Whether the merchant may attach or replace a file in this status.
	 *
	 * @param string $status Request status.
	 */
	public static function may_attach( string $status ): bool {
		return in_array( $status, self::ATTACH_STATUSES, true );
	}

	/**
	 * Whether the customer may download the file in this status.
	 *
	 * @param string $status Request status.
	 */
	public static function customer_may_download( string $status ): bool {
		return in_array( $status, self::DOWNLOAD_STATUSES, true );
	}
}
