<?php
/**
 * The daily clean-up job.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Privacy;

use DhyanSoftware\Returns\Domain\RowFormat;
use DhyanSoftware\Returns\Persistence\RequestRepository;
use DhyanSoftware\Returns\Persistence\StatusCounts;
use DhyanSoftware\Returns\Persistence\TokenRepository;
use DhyanSoftware\Returns\Settings\SettingsStore;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on the daily Action Scheduler action:
 *
 * 1. Retention (opt-in, "Anonymise closed requests after … days"): at most
 *    50 closed requests per run through the Anonymiser; a full batch queues
 *    ONE async follow-up that starts after the last ID (never a loop inside
 *    one request).
 * 2. Token clean-up: expired tokens and tokens used more than a day ago.
 *
 * Transients need nothing here: WordPress's own daily
 * `delete_expired_transients` event (scheduled by wp-admin since WP 4.9)
 * deletes expired `dhyan_returns_rl_*`, `dhyan_returns_refill_*` and
 * `dhyan_returns_admin_refill_*` rows,
 * and with a persistent object cache they expire in the cache.
 */
final class Retention {

	/**
	 * Request storage.
	 *
	 * @var RequestRepository
	 */
	private RequestRepository $requests;

	/**
	 * Token storage.
	 *
	 * @var TokenRepository
	 */
	private TokenRepository $tokens;

	/**
	 * Anonymiser.
	 *
	 * @var Anonymiser
	 */
	private Anonymiser $anonymiser;

	/**
	 * Settings storage.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Constructor.
	 *
	 * @param RequestRepository|null $requests   Request storage.
	 * @param TokenRepository|null   $tokens     Token storage.
	 * @param Anonymiser|null        $anonymiser Anonymiser.
	 * @param SettingsStore|null     $settings   Settings storage.
	 */
	public function __construct( ?RequestRepository $requests = null, ?TokenRepository $tokens = null, ?Anonymiser $anonymiser = null, ?SettingsStore $settings = null ) {
		$this->requests   = $requests ?? new RequestRepository();
		$this->tokens     = $tokens ?? new TokenRepository();
		$this->anonymiser = $anonymiser ?? new Anonymiser( $this->requests );
		$this->settings   = $settings ?? new SettingsStore();
	}

	/**
	 * Action Scheduler callback of the daily action.
	 */
	public static function run_daily(): void {
		$job = new self();
		$job->retention_batch( 0 );
		$job->clean_tokens();
	}

	/**
	 * Action Scheduler callback of a follow-up batch.
	 *
	 * @param mixed $after_id Last request ID of the previous batch (passed by Action Scheduler).
	 */
	public static function run_follow_up( $after_id = 0 ): void {
		( new self() )->retention_batch( is_numeric( $after_id ) ? max( 0, (int) $after_id ) : 0 );
	}

	/**
	 * Anonymise one batch of closed requests that are due.
	 *
	 * @param int $after_id Only requests with a higher ID.
	 * @return array{enabled: bool, selected: int, anonymised: int, follow_up: int} What happened (no personal data).
	 */
	public function retention_batch( int $after_id = 0 ): array {
		$report = array(
			'enabled'    => false,
			'selected'   => 0,
			'anonymised' => 0,
			'follow_up'  => 0,
		);

		$days = $this->settings->get()->get_anonymise_after_days();
		if ( ! RetentionRules::is_enabled( $days ) ) {
			return $report;
		}

		$report['enabled']  = true;
		$ids                = $this->requests->find_ids_closed_before( RetentionRules::cutoff( RowFormat::now(), $days ), $after_id, RetentionRules::BATCH_SIZE );
		$report['selected'] = count( $ids );

		foreach ( $ids as $id ) {
			if ( $this->anonymiser->anonymise( $id )->is_anonymised() ) {
				++$report['anonymised'];
			}
		}

		if ( $report['anonymised'] > 0 ) {
			StatusCounts::invalidate();
		}

		$next = RetentionRules::follow_up_after( $ids );
		if ( $next > 0 && Scheduler::enqueue_follow_up( $next ) ) {
			$report['follow_up'] = $next;
		}

		return $report;
	}

	/**
	 * Delete expired tokens and tokens used more than a day ago.
	 *
	 * @return array{expired: int, used: int} Rows deleted.
	 */
	public function clean_tokens(): array {
		return array(
			'expired' => $this->tokens->delete_expired(),
			'used'    => $this->tokens->delete_used_before( RetentionRules::used_token_cutoff( RowFormat::now() ) ),
		);
	}
}
