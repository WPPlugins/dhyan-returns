<?php
/**
 * Portal notices and the error summary.
 *
 * Override: yourtheme/woocommerce/dhyan-returns/portal/notices.php
 *
 * @package DhyanSoftware\Returns
 * @version 1.0.0
 *
 * @var array<int, array{type: string, text: string}> $notices Notices (type: success, info or error).
 * @var array<int, array{text: string, href: string}>  $errors  Form errors; href is '' or "#field-id".
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$dhyan_returns_classes = array(
	'success' => 'woocommerce-message',
	'info'    => 'woocommerce-info',
	'error'   => 'woocommerce-error',
);
?>
<?php foreach ( $notices as $dhyan_returns_notice ) : ?>
	<div class="dhyan-returns-notice dhyan-returns-notice--<?php echo esc_attr( $dhyan_returns_notice['type'] ); ?> <?php echo esc_attr( $dhyan_returns_classes[ $dhyan_returns_notice['type'] ] ?? 'woocommerce-info' ); ?>" role="<?php echo 'error' === $dhyan_returns_notice['type'] ? 'alert' : 'status'; ?>">
		<?php echo esc_html( $dhyan_returns_notice['text'] ); ?>
	</div>
<?php endforeach; ?>
<?php if ( array() !== $errors ) : ?>
	<div class="dhyan-returns-error-summary woocommerce-error" role="alert" id="dhyan-returns-error-summary" tabindex="-1">
		<p class="dhyan-returns-error-summary__title"><?php esc_html_e( 'Please correct the following:', 'dhyan-returns' ); ?></p>
		<ul>
			<?php foreach ( $errors as $dhyan_returns_error ) : ?>
				<li>
					<?php if ( '' !== $dhyan_returns_error['href'] ) : ?>
						<a href="<?php echo esc_attr( $dhyan_returns_error['href'] ); ?>"><?php echo esc_html( $dhyan_returns_error['text'] ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $dhyan_returns_error['text'] ); ?>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
<?php endif; ?>
