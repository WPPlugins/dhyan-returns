<?php
/**
 * WooCommerce → Returns.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Access\Capability;
use DhyanSoftware\Returns\Integrations\CoreWithdrawal;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\StatusCounts;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * The merchant's returns screen: a submenu of WooCommerce (no top-level
 * menu, no icon) with one page — the list by default, one request with
 * `&request=<id>`.
 *
 * WordPress checks the menu capability before the page loads; `load()` and
 * `render()` check `Capability::current_user_can_manage()` again themselves.
 * The stylesheet is enqueued only on this page (and, by OrderPanel, on the
 * order edit screen). The list view starts with the "At a glance" summary
 * (M9, Summary); the menu title carries the needs-action count bubble.
 * `&view=withdrawals` shows the WooCommerce order withdrawal companion
 * (M10, WithdrawalsScreen) when WooCommerce has that feature; `&view=export`
 * the CSV export form (M16, ExportScreen); `&view=import` the importer
 * (M17, ImportScreen).
 */
final class ReturnsPage {

	public const SLUG = 'dhyan-returns';

	public const STYLE_HANDLE = 'dhyan-returns-admin';

	public const PER_PAGE_OPTION = 'dhyan_returns_per_page';

	public const SETTINGS_TAB = 'dhyan_returns';

	/**
	 * Hook suffix of the page ('' until the menu is registered).
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * The list table of this page load (list view only).
	 *
	 * @var RequestsListTable|null
	 */
	private static ?RequestsListTable $table = null;

	/**
	 * Hook the menu, the screen option filter and the assets.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 60 );
		add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, array( self::class, 'save_per_page' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ) );
	}

	/**
	 * Add WooCommerce → Returns, with a count bubble of the requests that
	 * need action (M9; cached, see Persistence\StatusCounts).
	 */
	public static function register_menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Returns', 'dhyan-returns' ),
			__( 'Returns', 'dhyan-returns' ) . self::bubble(),
			Capability::manage(),
			self::SLUG,
			array( self::class, 'render' )
		);

		if ( is_string( $hook ) && '' !== $hook ) {
			self::$hook = $hook;
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * The menu count bubble ('' when nothing needs action or the user may
	 * not manage returns: then nothing is read either). WordPress prints
	 * menu titles as HTML; Counts::bubble() escapes what it builds.
	 */
	public static function bubble(): string {
		if ( ! Capability::current_user_can_manage() ) {
			return '';
		}

		$count = Counts::needs_action( StatusCounts::get() );

		return Counts::bubble(
			$count,
			sprintf(
				/* translators: %s: number of return requests that are requested, approved or received. */
				_n( '%s return request needs action', '%s return requests need action', $count, 'dhyan-returns' ),
				number_format_i18n( $count )
			)
		);
	}

	/**
	 * The page's hook suffix ('' when not registered).
	 */
	public static function hook_suffix(): string {
		return self::$hook;
	}

	/**
	 * The URL of this page with query arguments.
	 *
	 * @param array<string, string> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Before output (`load-<hook>`): capability, screen option, list query,
	 * and a redirect to the canonical URL when the query string holds
	 * anything unknown (so nothing unknown is ever echoed back).
	 */
	public static function load(): void {
		if ( ! Capability::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage returns.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}

		// Re-check the daily privacy / clean-up action on this page only (M11; 1 Action Scheduler query).
		\DhyanSoftware\Returns\Privacy\Scheduler::ensure_daily();

		if ( WithdrawalsScreen::requested() ) {
			( new WithdrawalsScreen() )->load();
			return;
		}

		// The export form reads only allow-listed values (ExportQuery) and changes nothing.
		if ( ExportScreen::requested() ) {
			return;
		}

		// The import screen reads only its allow-listed notice code; its buttons post to ImportHandler.
		if ( ImportScreen::requested() ) {
			return;
		}

		if ( self::detail_id() > 0 ) {
			return;
		}

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Return requests per page', 'dhyan-returns' ),
				'default' => ListQuery::DEFAULT_PER_PAGE,
				'option'  => self::PER_PAGE_OPTION,
			)
		);

		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

		$table = new RequestsListTable( new RequestRepository() );
		$list  = ListQuery::from_query( self::query(), $table->per_page() );

		$canonical = self::canonical_query( $list );
		if ( ! self::same_query( self::raw_query(), $canonical ) ) {
			wp_safe_redirect( self::url( $canonical ) );
			exit;
		}

		$last = $table->load( $list );
		if ( $last > 0 && $list->get_page() > $last ) {
			wp_safe_redirect( self::url( $list->with_page( $last )->canonical() ) );
			exit;
		}

		self::$table = $table;
		self::strip_notice_from_request_uri();
	}

	/**
	 * Remove the notice arguments from REQUEST_URI once the notice has been
	 * read from $_GET (as wp-admin/edit.php does for its messages):
	 * WP_List_Table builds its sortable column links from REQUEST_URI without
	 * `wp_removable_query_args()`, so a sort click would show the notice again.
	 */
	public static function strip_notice_from_request_uri(): void {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$_SERVER['REQUEST_URI'] = remove_query_arg( array( Notices::QUERY_ARG, Notices::ERRORS_QUERY_ARG ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
	}

	/**
	 * The canonical query of the list: the list's own values plus an
	 * allow-listed notice code (a handler sends `request_not_found` to the
	 * list; without it the redirect would drop the notice). Unknown codes are
	 * dropped like any other unknown value.
	 *
	 * @param ListQuery $query List query.
	 * @return array<string, string>
	 */
	public static function canonical_query( ListQuery $query ): array {
		$canonical = $query->canonical();
		$notice    = Notices::parse( self::get_string( Notices::QUERY_ARG ) );
		if ( '' !== $notice ) {
			$canonical[ Notices::QUERY_ARG ] = $notice;
		}

		return $canonical;
	}

	/**
	 * Notice arguments WordPress removes from the address bar and from the
	 * list table's pagination and sort links (`wp_removable_query_args()`),
	 * so a notice is shown once and never carried to the next page.
	 *
	 * @param mixed $args Removable query arguments.
	 * @return mixed
	 */
	public static function removable_query_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$args[] = Notices::QUERY_ARG;
		$args[] = Notices::ERRORS_QUERY_ARG;

		return $args;
	}

	/**
	 * Print the page.
	 */
	public static function render(): void {
		if ( ! Capability::current_user_can_manage() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage returns.', 'dhyan-returns' ), '', array( 'response' => 403 ) );
		}

		if ( WithdrawalsScreen::requested() ) {
			( new WithdrawalsScreen() )->render();
			return;
		}

		if ( ExportScreen::requested() ) {
			( new ExportScreen() )->render();
			return;
		}

		if ( ImportScreen::requested() ) {
			( new ImportScreen() )->render();
			return;
		}

		$request_id = self::detail_id();
		if ( $request_id > 0 ) {
			( new RequestScreen() )->render( $request_id );
			return;
		}

		self::render_list();
	}

	/**
	 * The list view.
	 */
	private static function render_list(): void {
		$table = self::$table;
		if ( null === $table ) {
			// load() did not run (for example the page was called directly): prepare now.
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
			$table = new RequestsListTable( new RequestRepository() );
			$table->load( ListQuery::from_query( self::query(), $table->per_page() ) );
		}

		$notice      = Notices::parse( self::get_string( Notices::QUERY_ARG ) );
		$portal_page = ( new SettingsStore() )->get()->get_portal_page_id();
		?>
		<div class="wrap dhyan-returns-admin">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Returns', 'dhyan-returns' ); ?></h1>
			<a href="<?php echo esc_url( ExportScreen::url( $table->get_query()->canonical() ) ); ?>" class="page-title-action"><?php esc_html_e( 'Export to CSV', 'dhyan-returns' ); ?></a>
			<a href="<?php echo esc_url( ImportScreen::url() ); ?>" class="page-title-action"><?php esc_html_e( 'Import', 'dhyan-returns' ); ?></a>
			<?php if ( ( new CoreWithdrawal() )->is_shown() ) : ?>
				<a href="<?php echo esc_url( WithdrawalsScreen::list_url() ); ?>" class="page-title-action"><?php esc_html_e( 'WooCommerce withdrawal requests', 'dhyan-returns' ); ?></a>
			<?php endif; ?>
			<?php if ( '' !== $table->get_query()->search_term() ) : ?>
				<span class="subtitle">
					<?php
					/* translators: %s: search term (a request number or an order number). */
					echo esc_html( sprintf( __( 'Search results for: %s', 'dhyan-returns' ), $table->get_query()->search_term() ) );
					?>
				</span>
			<?php endif; ?>
			<hr class="wp-header-end">

			<?php if ( '' !== $notice ) : ?>
				<?php self::print_notice( $notice ); ?>
			<?php endif; ?>

			<?php if ( $table->get_query()->is_search_invalid() ) : ?>
				<div class="notice notice-warning" role="status"><p><?php esc_html_e( 'Search by request number (for example R-000123) or order number (digits only).', 'dhyan-returns' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $portal_page < 1 ) : ?>
				<div class="notice notice-info" role="status">
					<p>
						<?php esc_html_e( 'Guests cannot start a return until you choose a Returns portal page.', 'dhyan-returns' ); ?>
						<a href="<?php echo esc_url( self::settings_url() ); ?>"><?php esc_html_e( 'Choose it in WooCommerce → Settings → Returns', 'dhyan-returns' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<?php Summary::render( Summary::view( $table->get_counts(), $table->get_query()->get_period() ), $table->get_query()->canonical() ); ?>

			<?php $table->views(); ?>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="dhyan-returns-list-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php foreach ( $table->get_query()->period_args() as $dhyan_returns_key => $dhyan_returns_value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $dhyan_returns_key ); ?>" value="<?php echo esc_attr( $dhyan_returns_value ); ?>">
				<?php endforeach; ?>
				<?php $table->search_box( __( 'Search returns', 'dhyan-returns' ), 'dhyan-returns-search' ); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Print one notice (code already allow-listed).
	 *
	 * @param string $code Notice code.
	 */
	public static function print_notice( string $code ): void {
		$error = Notices::is_error( $code );
		printf(
			'<div class="notice %1$s" role="%2$s"><p>%3$s</p></div>',
			esc_attr( $error ? 'notice-error' : 'notice-success' ),
			esc_attr( $error ? 'alert' : 'status' ),
			esc_html( Texts::notice( $code ) )
		);
	}

	/**
	 * WooCommerce → Settings → Returns.
	 */
	public static function settings_url(): string {
		// The tab ID of SettingsPage (not referenced: that class extends a WooCommerce class loaded only on the settings screens).
		return admin_url( 'admin.php?page=wc-settings&tab=' . self::SETTINGS_TAB );
	}

	/**
	 * Enqueue the stylesheet on this page only.
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( self::STYLE_HANDLE, DHYAN_RETURNS_URL . 'assets/css/admin.css', array(), DHYAN_RETURNS_VERSION );
	}

	/**
	 * Save the "per page" screen option (1 to 100; anything else is not saved).
	 *
	 * @param mixed  $status Value to save (false = do not save).
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return int|false
	 */
	public static function save_per_page( $status, $option, $value ) {
		unset( $status, $option );
		$value = is_scalar( $value ) ? (string) $value : '';

		return 1 === preg_match( '/^\d{1,3}\z/', $value ) && (int) $value >= 1 && (int) $value <= ListQuery::MAX_PER_PAGE ? (int) $value : false;
	}

	/**
	 * The requested request ID of the detail view (0 = the list).
	 */
	public static function detail_id(): int {
		$value = self::get_string( 'request' );

		return 1 === preg_match( '/^[1-9]\d{0,18}\z/', $value ) ? (int) $value : 0;
	}

	/**
	 * The list's query values, unslashed and sanitized by type.
	 *
	 * @return array<string, string>
	 */
	public static function query(): array {
		return array(
			'status'         => sanitize_key( self::get_string( 'status' ) ),
			'type'           => sanitize_key( self::get_string( 'type' ) ),
			'resolution'     => sanitize_key( self::get_string( 'resolution' ) ),
			's'              => sanitize_text_field( self::get_string( 's' ) ),
			'orderby'        => sanitize_key( self::get_string( 'orderby' ) ),
			'order'          => sanitize_key( self::get_string( 'order' ) ),
			'paged'          => (string) absint( self::get_string( 'paged' ) ),
			'search_invalid' => '1' === self::get_string( 'search_invalid' ) ? '1' : '',
			'period'         => sanitize_key( self::get_string( 'period' ) ),
		);
	}

	/**
	 * The query string as sent (without `page`), for the canonical check.
	 *
	 * @return array<string, mixed>
	 */
	public static function raw_query(): array {
		$query = self::get_query_args();
		unset( $query['page'] );

		return $query;
	}

	/**
	 * Whether the sent query equals the canonical one (same keys, same string values).
	 *
	 * @param array<string, mixed>  $sent      Sent values.
	 * @param array<string, string> $canonical Canonical values.
	 */
	public static function same_query( array $sent, array $canonical ): bool {
		if ( count( $sent ) !== count( $canonical ) ) {
			return false;
		}
		foreach ( $canonical as $key => $value ) {
			if ( ! isset( $sent[ $key ] ) || ! is_string( $sent[ $key ] ) || $sent[ $key ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A GET value as a sanitized string ('' when missing or not a string);
	 * callers allow-list or format-check it as well.
	 *
	 * @param string $key Key.
	 */
	public static function get_string( string $key ): string {
		$query = self::get_query_args();

		return isset( $query[ $key ] ) && is_string( $query[ $key ] ) ? $query[ $key ] : '';
	}

	/**
	 * The query string of this screen, unslashed and sanitized when read
	 * (`sanitize_text_field()` on every value). The only place the screen
	 * reads `$_GET`.
	 *
	 * No nonce: this is a read-only view, like WordPress's own list screens.
	 * The values only choose which requests are listed (status, type,
	 * outcome, search, sort, page, summary period) and which allow-listed
	 * notice is shown; nothing is changed (a refill key only reads, once,
	 * the current user's own kept form values, M18). Every merchant action is a POST
	 * to admin-post.php with its own nonce and capability check
	 * (ActionHandlers), and this page itself checks the capability first
	 * (load() and render()).
	 *
	 * @return array<string|int, mixed>
	 */
	private static function get_query_args(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list view (filters, sort, page, summary period, allow-listed notice); changes nothing. Values sanitized here and allow-listed by the callers.
		$query = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );

		return is_array( $query ) ? $query : array();
	}
}
