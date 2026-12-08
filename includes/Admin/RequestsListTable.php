<?php
/**
 * The list of return requests (WooCommerce → Returns).
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DateTimeImmutable;
use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\ReturnRequest;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Portal\Labels;

defined( 'ABSPATH' ) || exit;

/**
 * `WP_List_Table` of return requests: status views with counts, filters by
 * status, type and resolution, search by request number or order ID,
 * sorting by date, pagination from the screen option.
 *
 * The page loads `class-wp-list-table.php` before this class is used.
 * Queries on the plugin's tables per page: the rows (with item quantities)
 * and their count, plus one GROUP BY for the status views. Orders are read
 * through WooCommerce CRUD, customers through WordPress's user cache.
 *
 * No bulk actions: every step that moves money must be confirmed per
 * request, and the other steps need a message or note per request (see the
 * M8 log entry).
 *
 * No personal data in the list beyond the account display name: guests show
 * as "Guest"; no email, address or phone.
 */
final class RequestsListTable extends \WP_List_Table {

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * The parsed query of this page.
	 *
	 * @var ListQuery
	 */
	private ListQuery $query;

	/**
	 * Count per status (all requests).
	 *
	 * @var array<string, int>
	 */
	private array $counts = array();

	/**
	 * Item quantity per request ID.
	 *
	 * @var array<int, int>
	 */
	private array $quantities = array();

	/**
	 * Orders of the page by ID (false when the order no longer exists).
	 *
	 * @var array<int, \WC_Order|false>
	 */
	private array $orders = array();

	/**
	 * Constructor.
	 *
	 * @param RequestRepository $requests Request storage.
	 */
	public function __construct( RequestRepository $requests ) {
		parent::__construct(
			array(
				'singular' => 'return_request',
				'plural'   => 'return_requests',
				'ajax'     => false,
				'screen'   => '' !== ReturnsPage::hook_suffix() ? ReturnsPage::hook_suffix() : 'woocommerce_page_' . ReturnsPage::SLUG,
			)
		);

		$this->requests = $requests;
		$this->query    = ListQuery::from_query( array() );
	}

	/**
	 * Rows per page from the screen option (1 to 100, default 20).
	 */
	public function per_page(): int {
		return ListQuery::clamp_per_page( (int) $this->get_items_per_page( ReturnsPage::PER_PAGE_OPTION, ListQuery::DEFAULT_PER_PAGE ) );
	}

	/**
	 * Run the queries for a list query.
	 *
	 * @param ListQuery $query Parsed query.
	 * @return int The last page number (0 when nothing matches).
	 */
	public function load( ListQuery $query ): int {
		$this->query  = $query;
		$this->counts = $this->requests->count_by_status();

		$result = $this->requests->list( $query->to_filters() );

		$this->items      = $result['items'];
		$this->quantities = $result['quantities'];

		$per_page = $query->get_per_page();
		$last     = (int) ceil( $result['total'] / $per_page );

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => $last,
			)
		);

		$this->prime( $result['items'] );

		return $last;
	}

	/**
	 * Count per status of this page load (all requests; read by load()).
	 *
	 * @return array<string, int>
	 */
	public function get_counts(): array {
		return $this->counts;
	}

	/**
	 * The parsed query.
	 */
	public function get_query(): ListQuery {
		return $this->query;
	}

	/**
	 * Load orders and users of the page once.
	 *
	 * @param ReturnRequest[] $items Requests.
	 */
	private function prime( array $items ): void {
		$users   = array();
		$missing = array();
		foreach ( $items as $request ) {
			$order_id = $request->get_order_id();
			if ( $order_id > 0 && ! array_key_exists( $order_id, $this->orders ) ) {
				$missing[ $order_id ] = $order_id;
			}
			if ( $request->has_account() ) {
				$users[] = $request->get_customer_id();
			}
		}

		// The page's orders in one WooCommerce query (both storages prime their caches for it), M13-lite.
		if ( count( $missing ) > 1 ) {
			$found = wc_get_orders(
				array(
					'post__in' => array_values( $missing ),
					'type'     => 'shop_order',
					'limit'    => count( $missing ),
					'orderby'  => 'none',
					'return'   => 'objects',
				)
			);
			foreach ( is_array( $found ) ? $found : array() as $order ) {
				if ( isset( $missing[ $order->get_id() ] ) ) {
					$this->orders[ $order->get_id() ] = $order;
				}
			}
		}

		// Orders the query did not return (deleted, trashed, another status) one by one.
		foreach ( $missing as $order_id ) {
			if ( ! array_key_exists( $order_id, $this->orders ) ) {
				$order                     = wc_get_order( $order_id );
				$this->orders[ $order_id ] = $order instanceof \WC_Order ? $order : false;
			}
		}

		if ( array() !== $users ) {
			cache_users( array_values( array_unique( $users ) ) );
		}
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'number'     => __( 'Request', 'dhyan-returns' ),
			'order'      => __( 'Order', 'dhyan-returns' ),
			'type'       => __( 'Type', 'dhyan-returns' ),
			'status'     => __( 'Status', 'dhyan-returns' ),
			'resolution' => __( 'Outcome', 'dhyan-returns' ),
			'items'      => __( 'Items', 'dhyan-returns' ),
			'customer'   => __( 'Customer', 'dhyan-returns' ),
			'date'       => __( 'Date', 'dhyan-returns' ),
		);
	}

	/**
	 * Only the date sorts (newest first by default).
	 *
	 * @return array<string, array<int, mixed>>
	 */
	protected function get_sortable_columns() {
		return array(
			'date' => array( 'date', true ),
		);
	}

	/**
	 * Primary column (holds the row actions on small screens).
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'number';
	}

	/**
	 * No bulk actions (see the class comment).
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return array();
	}

	/**
	 * Status views with counts: All (n) | Requested (n) | ….
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$current = $this->query->get_status();
		$views   = array();

		$keep = $this->query->period_args();

		$views['all'] = self::view_link( ReturnsPage::url( $keep ), __( 'All', 'dhyan-returns' ), array_sum( $this->counts ), '' === $current );

		foreach ( Status::all() as $status ) {
			$views[ $status ] = self::view_link( ReturnsPage::url( array( 'status' => $status ) + $keep ), Labels::status( $status ), (int) ( $this->counts[ $status ] ?? 0 ), $current === $status );
		}

		return $views;
	}

	/**
	 * One view link.
	 *
	 * @param string $url     URL.
	 * @param string $label   Label.
	 * @param int    $count   Count.
	 * @param bool   $current Whether this view is shown.
	 */
	private static function view_link( string $url, string $label, int $count, bool $current ): string {
		return sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( $url ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html( $label ),
			esc_html( number_format_i18n( $count ) )
		);
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which `top` or `bottom`.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$statuses = array();
		foreach ( Status::all() as $status ) {
			$statuses[ $status ] = Labels::status( $status );
		}
		$types = array();
		foreach ( RequestType::all() as $type ) {
			$types[ $type ] = Texts::type( $type );
		}
		$resolutions = array();
		foreach ( Resolution::all() as $resolution ) {
			$resolutions[ $resolution ] = Labels::resolution( $resolution );
		}
		?>
		<div class="alignleft actions dhyan-returns-filters">
			<?php
			self::filter_select( 'status', __( 'Filter by status', 'dhyan-returns' ), __( 'All statuses', 'dhyan-returns' ), $statuses, $this->query->get_status() );
			self::filter_select( 'type', __( 'Filter by type', 'dhyan-returns' ), __( 'All types', 'dhyan-returns' ), $types, $this->query->get_type() );
			self::filter_select( 'resolution', __( 'Filter by outcome', 'dhyan-returns' ), __( 'All outcomes', 'dhyan-returns' ), $resolutions, $this->query->get_resolution() );
			?>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'dhyan-returns' ); ?></button>
		</div>
		<?php
	}

	/**
	 * One labelled filter select.
	 *
	 * @param string                $name    Field name.
	 * @param string                $label   Screen-reader label.
	 * @param string                $all     Label of the empty option.
	 * @param array<string, string> $options Value => label.
	 * @param string                $current Selected value.
	 */
	private static function filter_select( string $name, string $label, string $all, array $options, string $current ): void {
		$id = 'dhyan-returns-filter-' . $name;
		?>
		<label for="<?php echo esc_attr( $id ); ?>" class="screen-reader-text"><?php echo esc_html( $label ); ?></label>
		<select name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $id ); ?>">
			<option value=""><?php echo esc_html( $all ); ?></option>
			<?php foreach ( $options as $value => $text ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>"<?php selected( $current, $value ); ?>><?php echo esc_html( $text ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * The search box: shows only the term as understood (request number or
	 * order ID), never other typed text.
	 *
	 * @param string $text     Button text.
	 * @param string $input_id Input ID.
	 */
	public function search_box( $text, $input_id ) {
		$input_id = (string) $input_id;
		?>
		<p class="search-box">
			<label class="screen-reader-text" for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( (string) $text ); ?></label>
			<input type="search" id="<?php echo esc_attr( $input_id ); ?>" name="s" value="<?php echo esc_attr( $this->query->search_term() ); ?>" aria-describedby="<?php echo esc_attr( $input_id . '-description' ); ?>">
			<button type="submit" class="button"><?php echo esc_html( (string) $text ); ?></button>
			<span class="description dhyan-returns-search-help" id="<?php echo esc_attr( $input_id . '-description' ); ?>"><?php esc_html_e( 'Request number (R-000123) or order number', 'dhyan-returns' ); ?></span>
		</p>
		<?php
	}

	/**
	 * Empty state.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( $this->query->is_filtered() ) {
			esc_html_e( 'No return requests match these filters.', 'dhyan-returns' );
			return;
		}

		esc_html_e( 'No return requests yet. Customers ask for returns from My Account or the returns page.', 'dhyan-returns' );
		echo ' ';
		printf(
			'<a href="%1$s">%2$s</a>',
			esc_url( ReturnsPage::settings_url() ),
			esc_html__( 'Return settings: WooCommerce → Settings → Returns', 'dhyan-returns' )
		);
	}

	/**
	 * Request number, linked to the detail screen.
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_number( $item ) {
		return sprintf(
			'<strong><a class="row-title" href="%1$s">%2$s</a></strong>',
			esc_url( self::detail_url( $item ) ),
			esc_html( $item->get_number() )
		);
	}

	/**
	 * Row actions under the request number.
	 *
	 * @param ReturnRequest $item        Request.
	 * @param string        $column_name Column.
	 * @param string        $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $column_name !== $primary ) {
			return '';
		}

		return $this->row_actions(
			array(
				'view' => sprintf(
					'<a href="%1$s" aria-label="%2$s">%3$s</a>',
					esc_url( self::detail_url( $item ) ),
					/* translators: %s: return request number. */
					esc_attr( sprintf( __( 'View return request %s', 'dhyan-returns' ), $item->get_number() ) ),
					esc_html__( 'View', 'dhyan-returns' )
				),
			)
		);
	}

	/**
	 * Order number linked to the order screen, or "Order deleted".
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_order( $item ) {
		$order = $this->orders[ $item->get_order_id() ] ?? false;
		if ( ! $order instanceof \WC_Order ) {
			return esc_html__( 'Order deleted', 'dhyan-returns' );
		}

		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( $order->get_edit_order_url() ),
			/* translators: %s: order number. */
			esc_html( sprintf( __( '#%s', 'dhyan-returns' ), $order->get_order_number() ) )
		);
	}

	/**
	 * Type.
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_type( $item ) {
		return esc_html( Texts::type( $item->get_type() ) );
	}

	/**
	 * Status as a text label (not colour alone).
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_status( $item ) {
		return sprintf(
			'<span class="dhyan-returns-status dhyan-returns-status--%1$s">%2$s</span>',
			esc_attr( $item->get_status() ),
			esc_html( Labels::status( $item->get_status() ) )
		);
	}

	/**
	 * Resolution.
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_resolution( $item ) {
		return esc_html( Labels::resolution( $item->get_resolution() ) );
	}

	/**
	 * Units requested.
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_items( $item ) {
		return esc_html( number_format_i18n( $this->quantities[ $item->get_id() ] ?? 0 ) );
	}

	/**
	 * Account display name, or "Guest".
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_customer( $item ) {
		return esc_html( self::customer_label( $item ) );
	}

	/**
	 * Created date in the site's date and time format.
	 *
	 * @param ReturnRequest $item Request.
	 * @return string
	 */
	protected function column_date( $item ) {
		$created = $item->get_created_at();

		return sprintf(
			'<time datetime="%1$s">%2$s</time>',
			esc_attr( $created->format( DATE_ATOM ) ),
			esc_html( self::date_time( $created ) )
		);
	}

	/**
	 * Fallback for unknown columns.
	 *
	 * @param ReturnRequest $item        Request.
	 * @param string        $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		unset( $item, $column_name );

		return '';
	}

	/**
	 * The detail screen URL of a request.
	 *
	 * @param ReturnRequest $request Request.
	 */
	public static function detail_url( ReturnRequest $request ): string {
		return ReturnsPage::url( array( 'request' => (string) $request->get_id() ) );
	}

	/**
	 * "Guest", the account's display name, or "Account deleted".
	 *
	 * @param ReturnRequest $request Request.
	 */
	public static function customer_label( ReturnRequest $request ): string {
		if ( ! $request->has_account() ) {
			return __( 'Guest', 'dhyan-returns' );
		}

		$user = get_userdata( $request->get_customer_id() );

		return $user instanceof \WP_User ? (string) $user->display_name : __( 'Account deleted', 'dhyan-returns' );
	}

	/**
	 * A UTC date in the site's date and time format and timezone.
	 *
	 * @param DateTimeImmutable $date Date (UTC).
	 */
	public static function date_time( DateTimeImmutable $date ): string {
		return Texts::date_time( $date );
	}
}
