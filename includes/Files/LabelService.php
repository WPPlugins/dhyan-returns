<?php
/**
 * Attaching, replacing and removing a request's return label / instructions file.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Files;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Domain\Actor;
use DhyanSoftware\Returns\Domain\RequestEvent;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Persistence\EventRepository;
use DhyanSoftware\Returns\Persistence\OrderLock;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\Transaction;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\AuthorizationException;
use DhyanSoftware\Returns\Requests\ValidationException;

defined( 'ABSPATH' ) || exit;

/**
 * Merchant only (`Capability`, checked here; the admin handler checks it
 * too). One file per request, in `data.label` (LabelRules::record()).
 *
 * Attaching: the upload is checked before anything is stored: no error, a
 * size above 0 and at most max_size(), and a type that WordPress's check
 * (`wp_check_filetype_and_ext()`), fileinfo and the file's first bytes all
 * agree is PDF, PNG or JPEG (images must also pass `getimagesize()`). Then,
 * under the per-order lock and on a fresh read (status requested, approved
 * or received), the file is moved into LabelStorage under a random name, the
 * request's data and a private `system` event (`label: attached|replaced`)
 * are written in one transaction, and only after the commit is the replaced
 * file deleted. When the write fails, the new file is deleted again.
 *
 * Removing: any status; the data, the event (`label: removed`) and then the file.
 */
final class LabelService {

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Event storage.
	 *
	 * @var EventRepository
	 */
	private EventRepository $events;

	/**
	 * Per-order lock.
	 *
	 * @var OrderLock
	 */
	private OrderLock $lock;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests Request storage.
	 * @param EventRepository|null   $events   Event storage.
	 * @param OrderLock|null         $lock     Per-order lock.
	 */
	public function __construct( ?RequestRepository $requests = null, ?EventRepository $events = null, ?OrderLock $lock = null ) {
		$this->requests = $requests ?? new RequestRepository();
		$this->events   = $events ?? new EventRepository();
		$this->lock     = $lock ?? new OrderLock();
	}

	/**
	 * The size limit in bytes: 5 MB, or less when the server accepts less
	 * (`wp_max_upload_size()`), filtered by `dhyan_returns_label_max_size`
	 * and never above the server's limit.
	 */
	public static function max_size(): int {
		$server = (int) wp_max_upload_size();

		/**
		 * Filters the largest return label / instructions file the merchant may attach, in bytes.
		 *
		 * The default is 5 MB, or less when the server accepts less. A value
		 * that is not a positive integer is ignored; the server's own upload
		 * limit (`wp_max_upload_size()`) always applies.
		 *
		 * @since 1.1.0
		 *
		 * @param int $bytes Limit in bytes.
		 */
		return LabelRules::max_size( $server, apply_filters( 'dhyan_returns_label_max_size', LabelRules::max_size( $server, null ) ) );
	}

	/**
	 * Attach a file to a request, or replace its file.
	 *
	 * @param int                  $request_id Request ID.
	 * @param array<string, mixed> $file       Upload: `name`, `tmp_name`, `error`, `size` (a `$_FILES` entry).
	 * @param bool                 $is_upload  True for a file of this HTTP request (the admin form); false for a local file (PHP callers).
	 * @return bool Whether a file was replaced (false: attached).
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When the file or the request's state is refused; nothing was stored.
	 * @throws \RuntimeException When the request could not be updated (the new file was deleted again).
	 */
	public function attach( int $request_id, array $file, bool $is_upload = true ): bool {
		self::require_merchant();

		$request = $this->requests->find_by_id( $request_id );
		if ( null === $request ) {
			$invalid = self::invalid( ActionError::NOT_FOUND );
			throw $invalid;
		}

		$type = self::checked_type( $file );

		$order_id = $request->get_order_id();
		if ( ! $this->lock->acquire( $order_id ) ) {
			$invalid = self::invalid( ActionError::BUSY );
			throw $invalid;
		}

		$old = null;
		try {
			$fresh = $this->requests->find_by_id_fresh( $request_id );
			if ( null === $fresh ) {
				$invalid = self::invalid( ActionError::NOT_FOUND );
				throw $invalid;
			}
			if ( ! LabelRules::may_attach( $fresh->get_status() ) ) {
				$invalid = self::invalid( ActionError::LABEL_STATUS_INVALID );
				throw $invalid;
			}

			$name = LabelRules::stored_name( bin2hex( random_bytes( 16 ) ), $type );
			if ( ! LabelStorage::store( $file, $name, $is_upload ) ) {
				$invalid = self::invalid( ActionError::LABEL_STORE_FAILED );
				throw $invalid;
			}

			$old     = LabelRules::from_data( $fresh->get_data() );
			$record  = LabelRules::record( $name, $type, (int) filesize( LabelStorage::path( $name ) ), (string) RowFormat::format_datetime( RowFormat::now() ) );
			$written = false;
			try {
				$this->write( $fresh, $record, null === $old ? 'attached' : 'replaced' );
				$written = true;
			} finally {
				// The write failed (rolled back): the new file must not stay behind.
				if ( ! $written ) {
					LabelStorage::delete( $name );
				}
			}
		} finally {
			$this->lock->release( $order_id );
		}

		if ( null !== $old ) {
			LabelStorage::delete( $old['file'] );
		}

		return null !== $old;
	}

	/**
	 * Remove a request's file.
	 *
	 * @param int $request_id Request ID.
	 * @throws AuthorizationException When the current user may not manage returns.
	 * @throws ValidationException When the request or its file does not exist, or the order is busy.
	 * @throws \RuntimeException When the request could not be updated (the file is kept).
	 */
	public function remove( int $request_id ): void {
		self::require_merchant();

		$request = $this->requests->find_by_id( $request_id );
		if ( null === $request ) {
			$invalid = self::invalid( ActionError::NOT_FOUND );
			throw $invalid;
		}

		$order_id = $request->get_order_id();
		if ( ! $this->lock->acquire( $order_id ) ) {
			$invalid = self::invalid( ActionError::BUSY );
			throw $invalid;
		}

		try {
			$fresh = $this->requests->find_by_id_fresh( $request_id );
			$old   = null === $fresh ? null : LabelRules::from_data( $fresh->get_data() );
			if ( null === $fresh || null === $old ) {
				$invalid = self::invalid( ActionError::LABEL_NOT_FOUND );
				throw $invalid;
			}
			$this->write( $fresh, null, 'removed' );
		} finally {
			$this->lock->release( $order_id );
		}

		LabelStorage::delete( $old['file'] );
	}

	/**
	 * The file record of a request (null when there is none).
	 *
	 * @param ReturnRequest $request Request.
	 * @return array{file: string, type: string, size: int, added_at: string}|null
	 */
	public static function label( ReturnRequest $request ): ?array {
		$label = LabelRules::from_data( $request->get_data() );

		return null !== $label && LabelStorage::exists( $label['file'] ) ? $label : null;
	}

	/**
	 * The accepted MIME type of an upload.
	 *
	 * @param array<string, mixed> $file Upload.
	 * @throws ValidationException When it is missing, too large or not an accepted type.
	 */
	private static function checked_type( array $file ): string {
		$error = isset( $file['error'] ) && is_int( $file['error'] ) ? $file['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			$invalid = self::invalid( ActionError::LABEL_TOO_LARGE );
			throw $invalid;
		}

		$tmp  = is_string( $file['tmp_name'] ?? null ) ? $file['tmp_name'] : '';
		$name = is_string( $file['name'] ?? null ) ? $file['name'] : '';
		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || '' === $name || ! is_file( $tmp ) ) {
			$invalid = self::invalid( ActionError::LABEL_MISSING );
			throw $invalid;
		}

		$size = (int) filesize( $tmp );
		if ( $size < 1 ) {
			$invalid = self::invalid( ActionError::LABEL_MISSING );
			throw $invalid;
		}
		if ( $size > self::max_size() ) {
			$invalid = self::invalid( ActionError::LABEL_TOO_LARGE );
			throw $invalid;
		}

		$checked = wp_check_filetype_and_ext( $tmp, $name, LabelRules::MIMES );
		$wp_type = is_string( $checked['type'] ) ? $checked['type'] : '';

		// The content check needs PHP's fileinfo extension: without it no file is accepted, with a message saying why.
		if ( ! function_exists( 'finfo_open' ) ) {
			$invalid = self::invalid( ActionError::LABEL_CHECK_UNAVAILABLE );
			throw $invalid;
		}

		$finfo_type = '';
		$finfo      = finfo_open( FILEINFO_MIME_TYPE );
		if ( false !== $finfo ) {
			$detected   = finfo_file( $finfo, $tmp );
			$finfo_type = is_string( $detected ) ? $detected : '';
			unset( $finfo ); // Freed when unset (finfo_close() is deprecated as of PHP 8.5).
		}

		$head = (string) substr( (string) self::read( $tmp ), 0, 16 );
		$type = LabelRules::accepted_type( $wp_type, $finfo_type, $head );
		if ( '' === $type || ( 'application/pdf' !== $type && false === getimagesize( $tmp ) ) ) {
			$invalid = self::invalid( ActionError::LABEL_TYPE_INVALID );
			throw $invalid;
		}

		return $type;
	}

	/**
	 * A local file's contents (the upload's temporary file).
	 *
	 * @param string $path Path.
	 */
	private static function read( string $path ): ?string {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$contents = ( new \WP_Filesystem_Direct( null ) )->get_contents( $path );

		return is_string( $contents ) ? $contents : null;
	}

	/**
	 * Write the new label record (or none) and its event in one transaction.
	 *
	 * @param ReturnRequest                                                       $request Request (fresh, under the lock).
	 * @param array{file: string, type: string, size: int, added_at: string}|null $record New record, null to remove.
	 * @param string                                                              $action  attached, replaced or removed.
	 * @throws \RuntimeException When the write fails (rolled back).
	 */
	private function write( ReturnRequest $request, ?array $record, string $action ): void {
		$data = $request->get_data();
		if ( null === $record ) {
			unset( $data[ LabelRules::DATA_KEY ] );
		} else {
			$data[ LabelRules::DATA_KEY ] = $record;
		}
		$request->set_data( $data );

		$event = array( 'label' => $action );
		if ( null !== $record ) {
			$event['type'] = $record['type'];
			$event['size'] = $record['size'];
		}

		Transaction::run(
			function () use ( $request, $event ): void {
				$this->requests->update( $request );
				$this->events->append(
					RequestEvent::create(
						$request->get_id(),
						RequestEvent::TYPE_SYSTEM,
						RequestEvent::VISIBILITY_PRIVATE,
						Actor::MERCHANT,
						get_current_user_id(),
						'',
						$event
					)
				);
			}
		);
	}

	/**
	 * Stop unless the current user may manage returns.
	 *
	 * @throws AuthorizationException When not.
	 */
	private static function require_merchant(): void {
		if ( ! Capability::current_user_can_manage() ) {
			$denied = new AuthorizationException();
			throw $denied;
		}
	}

	/**
	 * A validation error with one code.
	 *
	 * @param string $code ActionError code.
	 */
	private static function invalid( string $code ): ValidationException {
		return new ValidationException( ActionError::errors( $code ) );
	}
}
