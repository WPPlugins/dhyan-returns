<?php
/**
 * "At a glance" summary on WooCommerce → Returns.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Admin;

use DateTimeImmutable;
use DateTimeZone;
use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * A text-only summary above the status views of the Returns list: requests
 * that need action, requests opened in the chosen period and how often each
 * reason was given in that period.
 *
 * The merchant chooses the period above the summary: the last 7, 30, 90 or
 * 365 days, or all requests (ListQuery::PERIODS; 30 days until another is
 * chosen). The choice is a `period` query argument of this screen, checked
 * against that list, and is kept on the status views, sort, page and search
 * links of the list.
 *
 * "Needs action" comes from the status counts the list already read (no
 * query of its own); the period values are computed on this page only (two
 * prepared queries on the plugin's tables; not cached, so they are always
 * current). No customer data.
 */
final class Summary {

	/**
	 * The summary's values.
	 *
	 * @param array<string, int>     $status_counts Count per status (all requests).
	 * @param string                 $period        One of ListQuery::PERIODS (anything else is the default).
	 * @param RequestRepository|null $requests      Request storage (for tests).
	 * @param DateTimeImmutable|null $now           Current time, UTC (for tests).
	 * @return array{needs_action: int, recent: int, period: string, reasons: array<int, array{code: string, label: string, total: int}>}
	 */
	public static function view( array $status_counts, string $period = ListQuery::DEFAULT_PERIOD, ?RequestRepository $requests = null, ?DateTimeImmutable $now = null ): array {
		$period   = self::period( $period );
		$requests = $requests ?? new RequestRepository();
		$since    = self::since( $period, $now ?? RowFormat::now() );

		$labels = array();
		foreach ( ( new SettingsStore() )->get()->get_reasons() as $reason ) {
			$labels[ $reason['code'] ] = $reason['label'];
		}

		return array(
			'needs_action' => Counts::needs_action( $status_counts ),
			'recent'       => $requests->count_created_since( $since ),
			'period'       => $period,
			'reasons'      => Counts::top_reasons(
				$requests->top_reasons_since( $since ),
				$labels,
				__( 'No reason given', 'dhyan-returns' )
			),
		);
	}

	/**
	 * A valid period: the value when it is one of ListQuery::PERIODS,
	 * otherwise ListQuery::DEFAULT_PERIOD.
	 *
	 * @param string $period Candidate.
	 */
	public static function period( string $period ): string {
		return in_array( $period, ListQuery::PERIODS, true ) ? $period : ListQuery::DEFAULT_PERIOD;
	}

	/**
	 * The earliest creation time (UTC) counted for a period: `$now` minus the
	 * period's days, or the Unix epoch for `all` (every request).
	 *
	 * @param string            $period One of ListQuery::PERIODS.
	 * @param DateTimeImmutable $now    Current time, UTC.
	 */
	public static function since( string $period, DateTimeImmutable $now ): DateTimeImmutable {
		$period = self::period( $period );
		if ( 'all' === $period ) {
			return new DateTimeImmutable( '@0', new DateTimeZone( 'UTC' ) );
		}

		return $now->modify( '-' . (int) $period . ' days' );
	}

	/**
	 * The period's name in the period menu.
	 *
	 * @param string $period One of ListQuery::PERIODS.
	 */
	public static function period_label( string $period ): string {
		$period = self::period( $period );
		if ( 'all' === $period ) {
			return __( 'All time', 'dhyan-returns' );
		}

		$days = (int) $period;

		/* translators: %s: number of days. */
		return sprintf( _n( 'Last %s day', 'Last %s days', $days, 'dhyan-returns' ), number_format_i18n( $days ) );
	}

	/**
	 * Print the summary.
	 *
	 * @param array{needs_action: int, recent: int, period: string, reasons: array<int, array{code: string, label: string, total: int}>} $view Values from view().
	 * @param array<string, string>                                                                                                      $keep The list's canonical query arguments, kept when another period is chosen (the page number is not).
	 */
	public static function render( array $view, array $keep = array() ): void {
		$period = self::period( $view['period'] );
		$all    = 'all' === $period;
		unset( $keep['period'], $keep['paged'], $keep['page'] );
		?>
		<section class="dhyan-returns-glance" aria-labelledby="dhyan-returns-glance-title">
			<h2 id="dhyan-returns-glance-title" class="dhyan-returns-glance__title"><?php esc_html_e( 'At a glance', 'dhyan-returns' ); ?></h2>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="dhyan-returns-glance__period">
				<input type="hidden" name="page" value="<?php echo esc_attr( ReturnsPage::SLUG ); ?>">
				<?php foreach ( $keep as $key => $value ) : ?>
					<input type="hidden" name="<?php echo esc_attr( (string) $key ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
				<?php endforeach; ?>
				<label for="dhyan-returns-glance-period"><?php esc_html_e( 'Period', 'dhyan-returns' ); ?></label>
				<select id="dhyan-returns-glance-period" name="period">
					<?php foreach ( ListQuery::PERIODS as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>"<?php selected( $period, $option ); ?>><?php echo esc_html( self::period_label( $option ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'dhyan-returns' ); ?></button>
			</form>
			<ul class="dhyan-returns-glance__counts">
				<li>
					<?php
					printf(
						/* translators: %s: number of return requests that are requested, approved or received. */
						esc_html( _n( '%s request needs action (requested, approved or received)', '%s requests need action (requested, approved or received)', $view['needs_action'], 'dhyan-returns' ) ),
						'<strong>' . esc_html( number_format_i18n( $view['needs_action'] ) ) . '</strong>'
					);
					?>
				</li>
				<li>
					<?php
					if ( $all ) {
						printf(
							/* translators: %s: number of return requests. */
							esc_html( _n( '%s request opened in total', '%s requests opened in total', $view['recent'], 'dhyan-returns' ) ),
							'<strong>' . esc_html( number_format_i18n( $view['recent'] ) ) . '</strong>'
						);
					} else {
						printf(
							/* translators: 1: number of return requests, 2: number of days. */
							esc_html( _n( '%1$s request opened in the last %2$s days', '%1$s requests opened in the last %2$s days', $view['recent'], 'dhyan-returns' ) ),
							'<strong>' . esc_html( number_format_i18n( $view['recent'] ) ) . '</strong>',
							esc_html( number_format_i18n( (int) $period ) )
						);
					}
					?>
				</li>
			</ul>
			<h3 class="dhyan-returns-glance__subtitle">
				<?php
				if ( $all ) {
					esc_html_e( 'Reasons, all time', 'dhyan-returns' );
				} else {
					/* translators: %s: number of days. */
					echo esc_html( sprintf( __( 'Reasons, last %s days', 'dhyan-returns' ), number_format_i18n( (int) $period ) ) );
				}
				?>
			</h3>
			<?php if ( array() === $view['reasons'] ) : ?>
				<p class="dhyan-returns-glance__empty"><?php esc_html_e( 'No return requests in this period.', 'dhyan-returns' ); ?></p>
			<?php else : ?>
				<ol class="dhyan-returns-glance__reasons">
					<?php foreach ( $view['reasons'] as $reason ) : ?>
						<li>
							<?php
							printf(
								/* translators: 1: return reason, 2: number of returned lines with that reason. */
								esc_html__( '%1$s: %2$s', 'dhyan-returns' ),
								esc_html( $reason['label'] ),
								esc_html( number_format_i18n( $reason['total'] ) )
							);
							?>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
		<?php
	}
}
