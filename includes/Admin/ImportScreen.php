<?php
/**
 * WooCommerce → Returns → Import.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Import\ImportRunner;
use DhyanSoftware\Returns\Import\ImportState;
use DhyanSoftware\Returns\Import\Mapper;
use DhyanSoftware\Returns\Import\SourceInterface;
use DhyanSoftware\Returns\Portal\Labels;

defined( 'ABSPATH' ) || exit;

/**
 * The import screen (M17), `&view=import` of the returns page: each source
 * with the number of orders holding its data, the Preview and Import
 * buttons (or Continue and Cancel while a run goes on), and the results of
 * the last run with every skip reason and up to 50 order links per reason.
 * ReturnsPage checks the capability before this renders; every button posts
 * to ImportHandler with its own nonce.
 */
final class ImportScreen {

	public const VIEW = 'import';

	/** Notice codes the handler may send back, and whether each is an error. */
	public const NOTICES = array(
		'preview_started' => false,
		'import_started'  => false,
		'queued'          => false,
		'continued'       => false,
		'cancelled'       => false,
		'reset'           => false,
		'busy'            => true,
		'failed'          => true,
	);

	/**
	 * Whether the import view is requested.
	 */
	public static function requested(): bool {
		return self::VIEW === ReturnsPage::get_string( 'view' );
	}

	/**
	 * URL of the import view, with an optional notice code.
	 *
	 * @param string $notice Notice code ('' = none).
	 */
	public static function url( string $notice = '' ): string {
		$args = array( 'view' => self::VIEW );
		if ( array_key_exists( $notice, self::NOTICES ) ) {
			$args[ Notices::QUERY_ARG ] = $notice;
		}

		return ReturnsPage::url( $args );
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		$notice = ReturnsPage::get_string( Notices::QUERY_ARG );
		$state  = ImportRunner::state();
		?>
		<div class="wrap dhyan-returns-admin dhyan-returns-import">
			<h1><?php esc_html_e( 'Import return requests', 'dhyan-returns' ); ?></h1>
			<p><a href="<?php echo esc_url( ReturnsPage::url() ); ?>">&larr; <?php esc_html_e( 'Back to returns', 'dhyan-returns' ); ?></a></p>

			<?php if ( array_key_exists( $notice, self::NOTICES ) ) : ?>
				<div class="notice <?php echo esc_attr( self::NOTICES[ $notice ] ? 'notice-error' : 'notice-success' ); ?>" role="<?php echo esc_attr( self::NOTICES[ $notice ] ? 'alert' : 'status' ); ?>"><p><?php echo esc_html( self::notice_text( $notice ) ); ?></p></div>
			<?php endif; ?>

			<p><?php esc_html_e( 'Copies the return requests another returns plugin stored on your orders into this list, so their history stays in one place. The other plugin\'s data and files are only read, never changed or deleted. No emails are sent and nothing is refunded.', 'dhyan-returns' ); ?></p>
			<p class="description"><?php esc_html_e( 'Run a preview first: it counts what would be imported and changes nothing. Running the import again later only adds what is missing.', 'dhyan-returns' ); ?></p>

			<?php foreach ( ImportRunner::sources() as $source ) : ?>
				<?php $this->render_source( $source, $state ); ?>
			<?php endforeach; ?>

			<?php if ( null !== $state ) : ?>
				<?php $this->render_results( $state ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One source with its buttons.
	 *
	 * @param SourceInterface  $source Source.
	 * @param ImportState|null $state  Last run.
	 */
	private function render_source( SourceInterface $source, ?ImportState $state ): void {
		$count   = $source->count();
		$running = null !== $state && $state->is_running();
		?>
		<div class="dhyan-returns-import__source">
			<h2><?php echo esc_html( $source->label() ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of orders. */
						_n( 'Orders with return data of this plugin: %s', 'Orders with return data of this plugin: %s', $count, 'dhyan-returns' ),
						number_format_i18n( $count )
					)
				);
				?>
			</p>
			<?php if ( $running ) : ?>
				<p><?php esc_html_e( 'A run is in progress. Batches continue in the background; reload this page to see the progress, or continue now. If a batch stops on an error, the run goes on by itself within 10 minutes.', 'dhyan-returns' ); ?></p>
				<p>
					<?php self::button( 'continue', $source->id(), __( 'Continue', 'dhyan-returns' ), 'primary' ); ?>
					<?php self::button( 'cancel', $source->id(), __( 'Cancel', 'dhyan-returns' ), 'secondary' ); ?>
				</p>
			<?php elseif ( $count > 0 ) : ?>
				<p>
					<?php self::button( 'preview', $source->id(), __( 'Preview (changes nothing)', 'dhyan-returns' ), 'secondary' ); ?>
					<?php self::button( 'import', $source->id(), __( 'Import', 'dhyan-returns' ), 'primary' ); ?>
				</p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'Nothing to import: no order holds return data of this plugin.', 'dhyan-returns' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The last run's results.
	 *
	 * @param ImportState $state Last run.
	 */
	private function render_results( ImportState $state ): void {
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$preview = $state->is_preview();
		?>
		<div class="dhyan-returns-import__results">
			<h2><?php echo esc_html( $preview ? __( 'Last preview', 'dhyan-returns' ) : __( 'Last import', 'dhyan-returns' ) ); ?></h2>
			<table class="widefat striped dhyan-returns-import__counts">
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'Status', 'dhyan-returns' ); ?></th><td><?php echo esc_html( self::status_text( $state->status() ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Started', 'dhyan-returns' ); ?></th><td><?php echo esc_html( $state->started() > 0 ? (string) wp_date( $format, $state->started() ) : '' ); ?></td></tr>
					<?php if ( $state->finished() > 0 ) : ?>
						<tr><th scope="row"><?php esc_html_e( 'Finished', 'dhyan-returns' ); ?></th><td><?php echo esc_html( (string) wp_date( $format, $state->finished() ) ); ?></td></tr>
					<?php endif; ?>
					<tr><th scope="row"><?php esc_html_e( 'Entries read', 'dhyan-returns' ); ?></th><td><?php echo esc_html( number_format_i18n( $state->read() ) ); ?></td></tr>
					<tr><th scope="row"><?php echo esc_html( $preview ? __( 'Would be imported', 'dhyan-returns' ) : __( 'Imported', 'dhyan-returns' ) ); ?></th><td><?php echo esc_html( number_format_i18n( $state->imported() ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Imported before (left as they are)', 'dhyan-returns' ); ?></th><td><?php echo esc_html( number_format_i18n( $state->already() ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Not imported', 'dhyan-returns' ); ?></th><td><?php echo esc_html( number_format_i18n( $state->skipped_total() ) ); ?></td></tr>
				</tbody>
			</table>

			<?php if ( array() !== $state->skipped() ) : ?>
				<h3><?php esc_html_e( 'Not imported, by reason', 'dhyan-returns' ); ?></h3>
				<table class="widefat striped dhyan-returns-import__skipped">
					<thead><tr><th scope="col"><?php esc_html_e( 'Reason', 'dhyan-returns' ); ?></th><th scope="col"><?php esc_html_e( 'Entries', 'dhyan-returns' ); ?></th><th scope="col"><?php esc_html_e( 'Orders (up to 50)', 'dhyan-returns' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( self::ordered_reasons( $state->skipped() ) as $dhyan_returns_reason => $dhyan_returns_count ) : ?>
							<tr>
								<td><?php echo esc_html( self::reason_text( $dhyan_returns_reason ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $dhyan_returns_count ) ); ?></td>
								<td>
									<?php foreach ( $state->samples( $dhyan_returns_reason ) as $dhyan_returns_order_id ) : ?>
										<a href="<?php echo esc_url( self::order_url( $dhyan_returns_order_id ) ); ?>">#<?php echo esc_html( (string) $dhyan_returns_order_id ); ?></a>
									<?php endforeach; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( $preview && array() !== $state->rows() ) : ?>
				<h3><?php esc_html_e( 'First requests that would be imported', 'dhyan-returns' ); ?></h3>
				<table class="widefat striped dhyan-returns-import__rows">
					<thead><tr><th scope="col"><?php esc_html_e( 'Order', 'dhyan-returns' ); ?></th><th scope="col"><?php esc_html_e( 'Type', 'dhyan-returns' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'dhyan-returns' ); ?></th><th scope="col"><?php esc_html_e( 'Outcome', 'dhyan-returns' ); ?></th><th scope="col"><?php esc_html_e( 'Lines', 'dhyan-returns' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $state->rows() as $dhyan_returns_row ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( self::order_url( $dhyan_returns_row['order_id'] ) ); ?>">#<?php echo esc_html( (string) $dhyan_returns_row['order_id'] ); ?></a></td>
								<td><?php echo esc_html( Texts::type( $dhyan_returns_row['type'] ) ); ?></td>
								<td><?php echo esc_html( Labels::status( $dhyan_returns_row['status'] ) ); ?></td>
								<td><?php echo esc_html( Labels::resolution( $dhyan_returns_row['resolution'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $dhyan_returns_row['items'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php if ( ! $state->is_running() ) : ?>
				<p><?php self::button( 'reset', $state->source(), __( 'Clear these results', 'dhyan-returns' ), 'secondary' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A one-button form posting a step.
	 *
	 * @param string $step   Step.
	 * @param string $source Source ID.
	 * @param string $label  Button text.
	 * @param string $kind   `primary` or `secondary`.
	 */
	private static function button( string $step, string $source, string $label, string $kind ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dhyan-returns-import__form">
			<input type="hidden" name="action" value="<?php echo esc_attr( ImportHandler::ACTION ); ?>">
			<input type="hidden" name="do" value="<?php echo esc_attr( $step ); ?>">
			<input type="hidden" name="source" value="<?php echo esc_attr( $source ); ?>">
			<?php wp_nonce_field( ImportHandler::nonce_action( $step ) ); ?>
			<button type="submit" class="button <?php echo esc_attr( 'primary' === $kind ? 'button-primary' : 'button-secondary' ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Skip reasons in display order (known first, then any other).
	 *
	 * @param array<string, int> $skipped Count per reason.
	 * @return array<string, int>
	 */
	private static function ordered_reasons( array $skipped ): array {
		$ordered = array();
		foreach ( array_merge( Mapper::skip_reasons(), array( ImportState::SKIP_BUSY, ImportState::SKIP_FAILED ) ) as $reason ) {
			if ( isset( $skipped[ $reason ] ) ) {
				$ordered[ $reason ] = $skipped[ $reason ];
			}
		}

		return $ordered + $skipped;
	}

	/**
	 * Text of a skip reason.
	 *
	 * @param string $reason Reason code.
	 */
	public static function reason_text( string $reason ): string {
		switch ( $reason ) {
			case Mapper::SKIP_EXCHANGE:
				return __( 'Exchange requests (not imported)', 'dhyan-returns' );
			case Mapper::SKIP_CANCEL_ORDER:
				return __( 'Order cancellation requests (not imported)', 'dhyan-returns' );
			case Mapper::SKIP_ORDER_MISSING:
				return __( 'The order no longer exists', 'dhyan-returns' );
			case Mapper::SKIP_NO_ITEMS:
				return __( 'No line matches an item of the order', 'dhyan-returns' );
			case Mapper::SKIP_STATUS_UNKNOWN:
				return __( 'Unknown request status', 'dhyan-returns' );
			case Mapper::SKIP_DATE_INVALID:
				return __( 'Missing or invalid request date', 'dhyan-returns' );
			case Mapper::SKIP_ALREADY_REQUESTED:
				return __( 'Open request whose items are already in another return request or refunded', 'dhyan-returns' );
			case ImportState::SKIP_BUSY:
				return __( 'The order was being changed; run the import again', 'dhyan-returns' );
			case ImportState::SKIP_FAILED:
				return __( 'Could not be stored; run the import again', 'dhyan-returns' );
			default:
				return __( 'Other', 'dhyan-returns' );
		}
	}

	/**
	 * Text of a run status.
	 *
	 * @param string $status ImportState status.
	 */
	private static function status_text( string $status ): string {
		switch ( $status ) {
			case ImportState::RUNNING:
				return __( 'In progress', 'dhyan-returns' );
			case ImportState::CANCELLED:
				return __( 'Cancelled', 'dhyan-returns' );
			default:
				return __( 'Finished', 'dhyan-returns' );
		}
	}

	/**
	 * Text of a notice code.
	 *
	 * @param string $code Code (a key of NOTICES).
	 */
	private static function notice_text( string $code ): string {
		switch ( $code ) {
			case 'preview_started':
				return __( 'Preview started. Nothing is changed.', 'dhyan-returns' );
			case 'import_started':
				return __( 'Import started.', 'dhyan-returns' );
			case 'queued':
				return __( 'Started. The first batch waits until a batch of the previous run has finished, then runs in the background.', 'dhyan-returns' );
			case 'continued':
				return __( 'One more batch was processed.', 'dhyan-returns' );
			case 'cancelled':
				return __( 'The run was cancelled. Requests imported so far stay.', 'dhyan-returns' );
			case 'reset':
				return __( 'The results were cleared.', 'dhyan-returns' );
			case 'busy':
				return __( 'Another run or batch is in progress. Try again in a moment.', 'dhyan-returns' );
			default:
				return __( 'The step could not be run.', 'dhyan-returns' );
		}
	}

	/**
	 * Edit URL of an order (both order storages), without loading it
	 * (`OrderUtil` is part of WooCommerce 9.5).
	 *
	 * @param int $order_id Order ID.
	 */
	private static function order_url( int $order_id ): string {
		return (string) \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $order_id );
	}
}
