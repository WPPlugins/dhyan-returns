<?php
/**
 * The extension API facade.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Api;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Access\GuestSession;
use DhyanSoftware\Returns\Access\Ownership;
use DhyanSoftware\Returns\Domain\RequestItem;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Persistence\ItemRepository;
use DhyanSoftware\Returns\Persistence\OrderLock;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\Schema;
use DhyanSoftware\Returns\Requests\ActionError;
use DhyanSoftware\Returns\Requests\ValidationException;
use DhyanSoftware\Returns\Resolution\RefundProposal;
use DhyanSoftware\Returns\Resolution\RefundService;
use DhyanSoftware\Returns\Settings\Settings;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * The extension API facade.
 *
 * Passed as the second argument of `dhyan_returns_loaded` (since 1.1.0):
 *
 *     add_action( 'dhyan_returns_loaded', function ( $api_version, $api = null ) {
 *         if ( 1 === (int) $api_version && $api instanceof \DhyanSoftware\Returns\Api\Api
 *             && version_compare( $api->version(), '1.1', '>=' ) ) {
 *             // Register the extension.
 *         }
 *     }, 10, 2 );
 *
 * Reads go to the database fresh; nothing here bypasses the plugin's rules
 * except SystemActions, which acts as the store itself (see there). Every
 * dependency is created on first use, so building the facade on every page
 * load costs nothing.
 *
 * The values it returns (ReturnRequest, RequestItem, RefundProposal,
 * RefundLine, Settings, CreditOutcome, EligibilityResult, ItemEligibility,
 * ValidationException) are part of extension API 1: their public methods stay
 * stable within it. Documented in docs/HOOKS.md.
 *
 * @api
 * @since 1.1.0
 */
final class Api {

	/** Extension API version (major 1 = DHYAN_RETURNS_API). */
	public const VERSION = '1.1';

	/** Table names table() accepts. */
	private const TABLES = array(
		'requests'      => Schema::REQUESTS,
		'request_items' => Schema::REQUEST_ITEMS,
		'events'        => Schema::EVENTS,
	);

	/**
	 * Request storage.
	 *
	 * @var RequestRepository|null
	 */
	private ?RequestRepository $requests = null;

	/**
	 * Item storage.
	 *
	 * @var ItemRepository|null
	 */
	private ?ItemRepository $items = null;

	/**
	 * Actions as the store itself.
	 *
	 * @var SystemActions|null
	 */
	private ?SystemActions $system = null;

	/**
	 * The extension API version, `'1.1'`.
	 */
	public function version(): string {
		return self::VERSION;
	}

	/**
	 * A request read fresh from the database, or null.
	 *
	 * @param int $request_id Request ID.
	 */
	public function find_request( int $request_id ): ?ReturnRequest {
		return $this->requests()->find_by_id_fresh( $request_id );
	}

	/**
	 * The items of a request (empty when there is none).
	 *
	 * @param int $request_id Request ID.
	 * @return RequestItem[]
	 */
	public function request_items( int $request_id ): array {
		return $request_id > 0 ? $this->items()->find_by_request( $request_id ) : array();
	}

	/**
	 * What can still be refunded for a request (the unfiltered maximum per
	 * line), or null when the request or its order is gone.
	 *
	 * @param int $request_id Request ID.
	 */
	public function refund_maximum( int $request_id ): ?RefundProposal {
		$request = $this->find_request( $request_id );
		if ( null === $request ) {
			return null;
		}

		try {
			return ( new RefundService( null, $this->requests(), $this->items() ) )->maximum( $request );
		} catch ( ValidationException $e ) {
			return null;
		}
	}

	/**
	 * The plugin's settings (a read-only value object).
	 */
	public function settings(): Settings {
		return ( new SettingsStore() )->get();
	}

	/**
	 * Whether the current user may manage returns (`manage_woocommerce`,
	 * mapped by `dhyan_returns_capability`).
	 */
	public function current_user_can_manage(): bool {
		return Capability::current_user_can_manage();
	}

	/**
	 * Whether the current visitor owns a request: the logged-in customer of
	 * its order, or a guest whose session cookie is bound to the order and
	 * its billing email.
	 *
	 * @param int $request_id Request ID.
	 */
	public function visitor_can_access_request( int $request_id ): bool {
		$request = $this->find_request( $request_id );

		return null !== $request && ( new Ownership() )->can_access_request( $request, GuestSession::current() );
	}

	/**
	 * Run a callback while holding the per-order lock the plugin uses for
	 * every change of a request of that order (re-entrant within one
	 * database connection). The lock is released when the callback returns
	 * or throws.
	 *
	 * @param int      $order_id WooCommerce order ID.
	 * @param callable $callback Callback; its return value is returned.
	 * @return mixed
	 * @throws \InvalidArgumentException When the order ID is not positive.
	 * @throws ValidationException When the lock is not granted in time (`busy`); the callback did not run.
	 */
	public function with_order_lock( int $order_id, callable $callback ) {
		if ( $order_id < 1 ) {
			$invalid = new \InvalidArgumentException( 'The order ID must be positive.' );
			throw $invalid;
		}

		$lock = new OrderLock();
		if ( ! $lock->acquire( $order_id ) ) {
			$busy = new ValidationException( ActionError::errors( ActionError::BUSY ) );
			throw $busy;
		}

		try {
			return $callback();
		} finally {
			$lock->release( $order_id );
		}
	}

	/**
	 * Full name of one of the plugin's tables for read queries:
	 * `requests`, `request_items` or `events`.
	 *
	 * @param string $name Table.
	 * @throws \InvalidArgumentException For any other name.
	 */
	public function table( string $name ): string {
		if ( ! isset( self::TABLES[ $name ] ) ) {
			$unknown = new \InvalidArgumentException( 'Unknown table.' );
			throw $unknown;
		}

		return Schema::table( self::TABLES[ $name ] );
	}

	/**
	 * The installed database schema version.
	 */
	public function schema_version(): int {
		return Schema::installed_version();
	}

	/**
	 * Actions as the store itself (no capability check; see SystemActions).
	 */
	public function system(): SystemActions {
		if ( null === $this->system ) {
			$this->system = new SystemActions();
		}

		return $this->system;
	}

	/**
	 * Request storage, created on first use.
	 */
	private function requests(): RequestRepository {
		if ( null === $this->requests ) {
			$this->requests = new RequestRepository();
		}

		return $this->requests;
	}

	/**
	 * Item storage, created on first use.
	 */
	private function items(): ItemRepository {
		if ( null === $this->items ) {
			$this->items = new ItemRepository();
		}

		return $this->items;
	}
}
