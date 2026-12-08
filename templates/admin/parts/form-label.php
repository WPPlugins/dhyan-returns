<?php
/**
 * Admin action form: the return label or instructions file of a request.
 *
 * The file is never linked directly: the download link goes through the
 * plugin's handler, which checks the capability and the link's nonce.
 *
 * @package DhyanSoftware\Returns
 *
 * @var array<string, mixed> $dhyan_returns_form Form values (see Admin\RequestScreen::label_form()).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<div class="dhyan-returns-action dhyan-returns-action--label">
	<h3><?php esc_html_e( 'Return label or instructions', 'dhyan-returns' ); ?></h3>
	<?php if ( ! empty( $dhyan_returns_form['has_file'] ) ) : ?>
		<p class="dhyan-returns-label-file">
			<a href="<?php echo esc_url( (string) $dhyan_returns_form['download_url'] ); ?>">
				<?php
				/* translators: 1: file type (PDF, PNG or JPG), 2: file size, for example 120 KB. */
				echo esc_html( sprintf( __( 'Download the attached file (%1$s, %2$s)', 'dhyan-returns' ), (string) $dhyan_returns_form['file_type'], (string) $dhyan_returns_form['file_size'] ) );
				?>
			</a>
			<?php if ( '' !== $dhyan_returns_form['file_added'] ) : ?>
				<br><span class="dhyan-returns-muted">
					<?php
					/* translators: %s: date and time. */
					echo esc_html( sprintf( __( 'Attached %s', 'dhyan-returns' ), (string) $dhyan_returns_form['file_added'] ) );
					?>
				</span>
			<?php endif; ?>
		</p>
	<?php endif; ?>

	<?php if ( ! empty( $dhyan_returns_form['can_attach'] ) ) : ?>
		<form method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['action'] ); ?>">
			<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['nonce_action'] ) ); ?>">
			<p>
				<label for="dhyan-returns-label-file">
					<?php
					echo esc_html( empty( $dhyan_returns_form['has_file'] ) ? __( 'Attach a file', 'dhyan-returns' ) : __( 'Replace it with another file', 'dhyan-returns' ) );
					?>
				</label>
				<input type="file" id="dhyan-returns-label-file" name="label" accept="<?php echo esc_attr( (string) $dhyan_returns_form['accept'] ); ?>" required aria-describedby="dhyan-returns-label-file-help">
				<span class="description" id="dhyan-returns-label-file-help">
					<?php
					/* translators: %s: largest file size, for example 5 MB. */
					echo esc_html( sprintf( __( 'PDF, PNG or JPEG, up to %s. The customer downloads it from the request page while the request is approved or received; the file is never public.', 'dhyan-returns' ), (string) $dhyan_returns_form['max_size'] ) );
					?>
				</span>
				<?php if ( empty( $dhyan_returns_form['approved'] ) ) : ?>
					<span class="description"><?php esc_html_e( 'Attach it before you approve the request: the approval email then tells the customer it is ready.', 'dhyan-returns' ); ?></span>
				<?php endif; ?>
			</p>
			<p><button type="submit" class="button"><?php echo esc_html( empty( $dhyan_returns_form['has_file'] ) ? __( 'Attach file', 'dhyan-returns' ) : __( 'Replace file', 'dhyan-returns' ) ); ?></button></p>
		</form>
	<?php endif; ?>

	<?php if ( ! empty( $dhyan_returns_form['has_file'] ) ) : ?>
		<form method="post" action="<?php echo esc_url( (string) $dhyan_returns_form['action_url'] ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( (string) $dhyan_returns_form['remove_action'] ); ?>">
			<input type="hidden" name="request_id" value="<?php echo esc_attr( (string) $dhyan_returns_form['request_id'] ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( (string) $dhyan_returns_form['remove_nonce'] ) ); ?>">
			<p><button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Remove the file', 'dhyan-returns' ); ?></button></p>
		</form>
	<?php endif; ?>
</div>
