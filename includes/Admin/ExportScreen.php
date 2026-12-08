<?php
/**
 * WooCommerce → Returns → Export to CSV.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DhyanSoftware\Returns\Domain\RequestType;
use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Domain\Status;
use DhyanSoftware\Returns\Portal\Labels;

defined( 'ABSPATH' ) || exit;

/**
 * The export form (M16), `&view=export` of the returns page. It starts with
 * the list's current status, type and outcome filters (passed on the
 * "Export to CSV" link) and posts to CsvExport. ReturnsPage checks the
 * capability before this renders.
 */
final class ExportScreen {

	public const VIEW = 'export';

	/**
	 * Whether the export view is requested.
	 */
	public static function requested(): bool {
		return self::VIEW === ReturnsPage::get_string( 'view' );
	}

	/**
	 * URL of the export view, with list filters to start from.
	 *
	 * @param array<string, string> $filters Status, type and resolution of the list.
	 */
	public static function url( array $filters = array() ): string {
		$args = array( 'view' => self::VIEW );
		foreach ( array( 'status', 'type', 'resolution' ) as $key ) {
			if ( isset( $filters[ $key ] ) && '' !== $filters[ $key ] ) {
				$args[ $key ] = $filters[ $key ];
			}
		}

		return ReturnsPage::url( $args );
	}

	/**
	 * Print the form.
	 */
	public function render(): void {
		$query  = ExportQuery::from_input(
			array(
				'status'     => sanitize_key( ReturnsPage::get_string( 'status' ) ),
				'type'       => sanitize_key( ReturnsPage::get_string( 'type' ) ),
				'resolution' => sanitize_key( ReturnsPage::get_string( 'resolution' ) ),
			),
			wp_timezone(),
			false
		);
		$values = $query->form_values();

		$statuses = array( '' => __( 'All statuses', 'dhyan-returns' ) );
		foreach ( Status::all() as $status ) {
			$statuses[ $status ] = Labels::status( $status );
		}
		$types = array( '' => __( 'All types', 'dhyan-returns' ) );
		foreach ( RequestType::all() as $type ) {
			$types[ $type ] = Texts::type( $type );
		}
		$resolutions = array( '' => __( 'All outcomes', 'dhyan-returns' ) );
		foreach ( Resolution::all() as $resolution ) {
			$resolutions[ $resolution ] = Labels::resolution( $resolution );
		}
		?>
		<div class="wrap dhyan-returns-admin dhyan-returns-export">
			<h1><?php esc_html_e( 'Export return requests', 'dhyan-returns' ); ?></h1>
			<p><a href="<?php echo esc_url( ReturnsPage::url() ); ?>">&larr; <?php esc_html_e( 'Back to returns', 'dhyan-returns' ); ?></a></p>

			<div class="notice notice-info inline dhyan-returns-export__privacy">
				<p>
					<strong><?php esc_html_e( 'Privacy:', 'dhyan-returns' ); ?></strong>
					<?php esc_html_e( 'The file holds your customers\' return and order data. Store it safely and delete it when you no longer need it. Guest links, IP addresses, notes, messages and customer comments are never exported; email addresses only if you tick the box below.', 'dhyan-returns' ); ?>
				</p>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dhyan-returns-export__form">
				<input type="hidden" name="action" value="<?php echo esc_attr( CsvExport::ACTION ); ?>">
				<?php wp_nonce_field( CsvExport::NONCE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dhyan-returns-export-status"><?php esc_html_e( 'Status', 'dhyan-returns' ); ?></label></th>
						<td><?php self::select( 'status', $statuses, $values['status'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="dhyan-returns-export-type"><?php esc_html_e( 'Type', 'dhyan-returns' ); ?></label></th>
						<td><?php self::select( 'type', $types, $values['type'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="dhyan-returns-export-resolution"><?php esc_html_e( 'Outcome', 'dhyan-returns' ); ?></label></th>
						<td><?php self::select( 'resolution', $resolutions, $values['resolution'] ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Requested between', 'dhyan-returns' ); ?></th>
						<td>
							<label for="dhyan-returns-export-from" class="screen-reader-text"><?php esc_html_e( 'From', 'dhyan-returns' ); ?></label>
							<input type="date" id="dhyan-returns-export-from" name="from" value="<?php echo esc_attr( $values['from'] ); ?>" min="2000-01-01" max="2099-12-31">
							<span aria-hidden="true">–</span>
							<label for="dhyan-returns-export-to" class="screen-reader-text"><?php esc_html_e( 'To', 'dhyan-returns' ); ?></label>
							<input type="date" id="dhyan-returns-export-to" name="to" value="<?php echo esc_attr( $values['to'] ); ?>" min="2000-01-01" max="2099-12-31">
							<p class="description"><?php esc_html_e( 'Both days included, in the site\'s time zone. Leave empty for all dates.', 'dhyan-returns' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'File', 'dhyan-returns' ); ?></th>
						<td>
							<fieldset>
								<label><input type="checkbox" name="bom" value="1" <?php checked( $values['bom'] ); ?>> <?php esc_html_e( 'Add a byte order mark (lets Excel show accented letters correctly)', 'dhyan-returns' ); ?></label><br>
								<label><input type="checkbox" name="email" value="1" <?php checked( $values['email'] ); ?>> <?php esc_html_e( 'Include customer email addresses', 'dhyan-returns' ); ?></label>
								<p class="description"><?php esc_html_e( 'Only tick this when you need to contact customers from another tool: the file then holds personal data.', 'dhyan-returns' ); ?></p>
							</fieldset>
						</td>
					</tr>
				</table>
				<p class="description"><?php esc_html_e( 'Newest requests first. Dates in the file are in UTC; amounts are refunds and store credit recorded for each request.', 'dhyan-returns' ); ?></p>
				<?php submit_button( __( 'Download CSV', 'dhyan-returns' ), 'primary', 'submit', true ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * A select field.
	 *
	 * @param string                $name     Field name.
	 * @param array<string, string> $options  Value => label.
	 * @param string                $selected Selected value.
	 */
	private static function select( string $name, array $options, string $selected ): void {
		echo '<select id="' . esc_attr( 'dhyan-returns-export-' . $name ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $selected, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}
}
