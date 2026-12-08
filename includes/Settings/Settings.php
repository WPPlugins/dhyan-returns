<?php
/**
 * The plugin's settings: defaults, sanitizing and typed getters.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Settings;

use DhyanSoftware\Returns\Domain\Resolution;
use DhyanSoftware\Returns\Privacy\RetentionRules;

defined( 'ABSPATH' ) || exit;

/**
 * All settings, stored as ONE array in the option `dhyan_returns_settings`
 * (the only autoloaded settings option, so it stays small: every list and text
 * has an upper bound).
 *
 * Plain PHP: WordPress is reached only through `Environment`, so the rules
 * below are covered by unit tests. `sanitize()` is the single gate for data
 * from the settings page and for data read back from the database: unknown
 * keys are dropped and an invalid or missing value becomes its default.
 *
 * @api Stable within extension API 1 (returned by Api\Api since 1.1.0).
 */
final class Settings {

	public const OPTION = 'dhyan_returns_settings';

	public const WINDOW_START_COMPLETED = 'completed';
	public const WINDOW_START_CREATED   = 'created';

	public const MAX_WINDOW_DAYS      = 365;
	public const MAX_REASONS          = 20;
	public const MAX_IDS              = 500;
	public const MAX_LABEL_LENGTH     = 100;
	public const MAX_INSTRUCTIONS     = 5000;
	public const MAX_ADDRESS          = 500;
	public const MAX_CODE_LENGTH      = 40;
	public const MAX_CREDIT_EXPIRY    = 3650;
	public const MAX_NOTICE_LENGTH    = 200;
	public const DEFAULT_WINDOW_DAYS  = 30;
	public const DEFAULT_STATUS       = 'wc-completed';
	public const DEFAULT_REASON_CODES = array(
		'wrong_size',
		'not_as_described',
		'damaged_or_defective',
		'changed_my_mind',
		'arrived_too_late',
		'other',
	);

	/**
	 * English labels of the default reasons (fallback when no translation is supplied).
	 */
	private const DEFAULT_REASON_LABELS = array(
		'wrong_size'           => 'Wrong size',
		'not_as_described'     => 'Not as described',
		'damaged_or_defective' => 'Damaged or defective',
		'changed_my_mind'      => 'Changed my mind',
		'arrived_too_late'     => 'Arrived too late',
		'other'                => 'Other',
	);

	/**
	 * WordPress lookups.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * Sanitized values.
	 *
	 * @var array<string, mixed>
	 */
	private array $values;

	/**
	 * Build from stored (or posted) values; anything invalid becomes its default.
	 *
	 * @param Environment          $environment WordPress lookups.
	 * @param array<string, mixed> $stored      Raw array, for example the option value.
	 */
	public function __construct( Environment $environment, array $stored = array() ) {
		$this->environment = $environment;
		$this->values      = $this->sanitize( $stored );
	}

	/**
	 * Default values for every key.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		return array(
			'enabled'                  => true,
			'return_window_days'       => self::DEFAULT_WINDOW_DAYS,
			'window_start'             => self::WINDOW_START_COMPLETED,
			'eligible_statuses'        => array( self::DEFAULT_STATUS ),
			'final_sale_product_ids'   => array(),
			'final_sale_category_ids'  => array(),
			'final_sale_tag_ids'       => array(),
			'final_sale_notice'        => false,
			'final_sale_notice_text'   => '',
			'allowed_resolutions'      => Resolution::all(),
			'reasons'                  => $this->default_reasons(),
			'policy_page_id'           => 0,
			'portal_page_id'           => 0,
			'return_instructions'      => '',
			'return_address'           => '',
			'store_credit_expiry_days' => 0,
			'completed_email_link'     => true,
			'anonymise_after_days'     => 0,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * Clean an array of settings.
	 *
	 * Returns exactly the known keys. Unknown keys are dropped; a missing or
	 * invalid value falls back to its default (a number outside its range is
	 * invalid, not clamped — except the store credit expiry, which is clamped
	 * to 0–3650 days, and the anonymisation days: 0 = off, 1–29 become 30,
	 * above 3650 become 3650). A checkbox that is not ticked is not sent by the
	 * browser, so the settings page turns it into `false` before calling this.
	 *
	 * @param array<string|int, mixed> $input Raw values.
	 * @return array<string, mixed>
	 */
	public function sanitize( array $input ): array {
		return array(
			'enabled'                  => self::to_bool( $input['enabled'] ?? null, true ),
			'return_window_days'       => self::to_int( $input['return_window_days'] ?? null, self::DEFAULT_WINDOW_DAYS, 0, self::MAX_WINDOW_DAYS ),
			'window_start'             => $this->to_choice( $input['window_start'] ?? null, array( self::WINDOW_START_COMPLETED, self::WINDOW_START_CREATED ), self::WINDOW_START_COMPLETED ),
			'eligible_statuses'        => $this->sanitize_statuses( $input['eligible_statuses'] ?? null ),
			'final_sale_product_ids'   => self::to_id_list( $input['final_sale_product_ids'] ?? null ),
			'final_sale_category_ids'  => self::to_id_list( $input['final_sale_category_ids'] ?? null ),
			'final_sale_tag_ids'       => self::to_id_list( $input['final_sale_tag_ids'] ?? null ),
			'final_sale_notice'        => self::to_bool( $input['final_sale_notice'] ?? null, false ),
			'final_sale_notice_text'   => $this->to_text( $input['final_sale_notice_text'] ?? null, self::MAX_NOTICE_LENGTH ),
			'allowed_resolutions'      => $this->sanitize_resolutions( $input['allowed_resolutions'] ?? null ),
			'reasons'                  => $this->sanitize_reasons( $input['reasons'] ?? null ),
			'policy_page_id'           => $this->sanitize_page_id( $input['policy_page_id'] ?? null ),
			'portal_page_id'           => $this->sanitize_page_id( $input['portal_page_id'] ?? null ),
			'return_instructions'      => $this->to_html( $input['return_instructions'] ?? null, self::MAX_INSTRUCTIONS ),
			'return_address'           => $this->to_textarea( $input['return_address'] ?? null, self::MAX_ADDRESS ),
			'store_credit_expiry_days' => self::clamp_int( $input['store_credit_expiry_days'] ?? null, 0, 0, self::MAX_CREDIT_EXPIRY ),
			'completed_email_link'     => self::to_bool( $input['completed_email_link'] ?? null, true ),
			'anonymise_after_days'     => RetentionRules::sanitize_days( $input['anonymise_after_days'] ?? null ),
			'delete_data_on_uninstall' => self::to_bool( $input['delete_data_on_uninstall'] ?? null, false ),
		);
	}

	/**
	 * Every value, in the stored shape.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->values;
	}

	/**
	 * Whether customers may request returns at all.
	 */
	public function is_enabled(): bool {
		return (bool) $this->values['enabled'];
	}

	/**
	 * Days customers have to request a return; 0 means no limit.
	 */
	public function get_return_window_days(): int {
		return (int) $this->values['return_window_days'];
	}

	/**
	 * Which date the window counts from: `completed` or `created`.
	 */
	public function get_window_start(): string {
		return (string) $this->values['window_start'];
	}

	/**
	 * Order statuses (with `wc-` prefix) whose orders may be returned.
	 *
	 * @return string[]
	 */
	public function get_eligible_statuses(): array {
		return $this->string_list( 'eligible_statuses' );
	}

	/**
	 * Product IDs that cannot be returned.
	 *
	 * @return int[]
	 */
	public function get_final_sale_product_ids(): array {
		return $this->int_list( 'final_sale_product_ids' );
	}

	/**
	 * Product category IDs whose products cannot be returned.
	 *
	 * @return int[]
	 */
	public function get_final_sale_category_ids(): array {
		return $this->int_list( 'final_sale_category_ids' );
	}

	/**
	 * Product tag IDs whose products cannot be returned.
	 *
	 * @return int[]
	 */
	public function get_final_sale_tag_ids(): array {
		return $this->int_list( 'final_sale_tag_ids' );
	}

	/**
	 * Resolutions a customer may choose from (at least one).
	 *
	 * @return string[]
	 */
	public function get_allowed_resolutions(): array {
		return $this->string_list( 'allowed_resolutions' );
	}

	/**
	 * Return reasons, in display order (at least one).
	 *
	 * @return array<int, array{code: string, label: string}>
	 */
	public function get_reasons(): array {
		$reasons = array();
		$stored  = $this->values['reasons'];

		foreach ( is_array( $stored ) ? $stored : array() as $reason ) {
			if ( is_array( $reason ) && is_string( $reason['code'] ?? null ) && is_string( $reason['label'] ?? null ) ) {
				$reasons[] = array(
					'code'  => $reason['code'],
					'label' => $reason['label'],
				);
			}
		}

		return $reasons;
	}

	/**
	 * Reason labels as the settings page edits them: one per line.
	 */
	public function get_reasons_text(): string {
		return implode( "\n", array_column( $this->get_reasons(), 'label' ) );
	}

	/**
	 * Turn the settings page's one-label-per-line text into reason entries.
	 *
	 * A line equal to the label of a current reason keeps that reason's code, so
	 * saving the page again never changes codes already stored on requests
	 * (also for translated default labels, whose code is a fixed English slug).
	 * The result still goes through `sanitize()`.
	 *
	 * @param string $text One label per line.
	 * @return array<int, array{label: string, code?: string}>
	 */
	public function reasons_from_text( string $text ): array {
		$codes = array();
		foreach ( $this->get_reasons() as $reason ) {
			$codes[ $reason['label'] ] = $reason['code'];
		}

		$entries = array();
		foreach ( self::split_lines( $text ) as $line ) {
			$label = $this->environment->sanitize_text( $line );
			if ( '' === $label ) {
				continue;
			}

			$entry = array( 'label' => $label );
			if ( isset( $codes[ $label ] ) ) {
				$entry['code'] = $codes[ $label ];
			}
			$entries[] = $entry;
		}

		return $entries;
	}

	/**
	 * Page the policy text links to (0 = none).
	 */
	public function get_policy_page_id(): int {
		return (int) $this->values['policy_page_id'];
	}

	/**
	 * Page with the [dhyan_returns_portal] shortcode; guest links point here (0 = none).
	 */
	public function get_portal_page_id(): int {
		return (int) $this->values['portal_page_id'];
	}

	/**
	 * Merchant-authored instructions shown to customers (limited HTML).
	 */
	public function get_return_instructions(): string {
		return (string) $this->values['return_instructions'];
	}

	/**
	 * Address customers send items to (plain text, may have several lines).
	 */
	public function get_return_address(): string {
		return (string) $this->values['return_address'];
	}

	/**
	 * Days a store credit coupon stays valid (0 = no expiry).
	 */
	public function get_store_credit_expiry_days(): int {
		return (int) $this->values['store_credit_expiry_days'];
	}

	/**
	 * Whether WooCommerce's Completed order email gets a "Return items" link.
	 */
	public function adds_completed_email_link(): bool {
		return (bool) $this->values['completed_email_link'];
	}

	/**
	 * Days after which closed requests are anonymised (0 = off; at least
	 * 30 when on, see Privacy\RetentionRules).
	 */
	public function get_anonymise_after_days(): int {
		return (int) $this->values['anonymise_after_days'];
	}

	/**
	 * Whether customers see a final-sale notice before buying (product page, cart, checkout; M15). Off by default.
	 */
	public function shows_final_sale_notice(): bool {
		return (bool) $this->values['final_sale_notice'];
	}

	/**
	 * The merchant's final-sale notice text ('' = the plugin's default text; M15).
	 */
	public function get_final_sale_notice_text(): string {
		return (string) $this->values['final_sale_notice_text'];
	}

	/**
	 * Whether uninstalling the plugin deletes its data.
	 */
	public function should_delete_data_on_uninstall(): bool {
		return (bool) $this->values['delete_data_on_uninstall'];
	}

	/**
	 * A reason code derived from a label.
	 *
	 * Same character rules as sanitize_key() (lowercase letters, digits, `_`
	 * and `-`), but whitespace becomes `_` first so "Wrong size" gives
	 * `wrong_size` instead of `wrongsize`. A label with no usable character
	 * (for example one written only in a non-Latin script) gets a stable code
	 * from its checksum.
	 *
	 * @param string $label Reason label.
	 */
	public static function code_from_label( string $label ): string {
		$code = strtolower( $label );
		$code = (string) preg_replace( '/\s+/', '_', $code );
		$code = (string) preg_replace( '/[^a-z0-9_-]/', '', $code );
		$code = (string) preg_replace( '/_{2,}/', '_', $code );
		$code = trim( $code, '_-' );

		if ( '' === $code ) {
			$code = 'reason_' . dechex( crc32( $label ) );
		}

		return substr( $code, 0, self::MAX_CODE_LENGTH );
	}

	/**
	 * Default reasons with their fixed codes and (translated) labels.
	 *
	 * @return array<int, array{code: string, label: string}>
	 */
	private function default_reasons(): array {
		$labels  = $this->environment->default_reason_labels();
		$reasons = array();

		foreach ( self::DEFAULT_REASON_CODES as $code ) {
			$label = $labels[ $code ] ?? '';
			if ( '' === trim( $label ) ) {
				$label = self::DEFAULT_REASON_LABELS[ $code ];
			}

			$reasons[] = array(
				'code'  => $code,
				'label' => $label,
			);
		}

		return $reasons;
	}

	/**
	 * Keep statuses that exist; an empty result means the default.
	 *
	 * @param mixed $raw Raw value.
	 * @return string[]
	 */
	private function sanitize_statuses( $raw ): array {
		$existing = $this->environment->order_statuses();
		$statuses = array();

		foreach ( is_array( $raw ) ? $raw : array() as $status ) {
			if ( is_string( $status ) && in_array( $status, $existing, true ) && ! in_array( $status, $statuses, true ) ) {
				$statuses[] = $status;
			}
		}

		return array() === $statuses ? array( self::DEFAULT_STATUS ) : $statuses;
	}

	/**
	 * Keep known resolutions in their canonical order; an empty result means all.
	 *
	 * @param mixed $raw Raw value.
	 * @return string[]
	 */
	private function sanitize_resolutions( $raw ): array {
		$chosen = array();

		foreach ( is_array( $raw ) ? $raw : array() as $resolution ) {
			if ( is_string( $resolution ) ) {
				$chosen[] = $resolution;
			}
		}

		$allowed = array_values( array_intersect( Resolution::all(), $chosen ) );

		return array() === $allowed ? Resolution::all() : $allowed;
	}

	/**
	 * Clean the reasons list.
	 *
	 * Accepts the stored list of `{code, label}` entries, a list of label
	 * strings, or one label per line as text. Codes are kept when valid and
	 * derived from the label otherwise; a repeated code is dropped; at most
	 * MAX_REASONS are kept; an empty result means the defaults.
	 *
	 * @param mixed $raw Raw value.
	 * @return array<int, array{code: string, label: string}>
	 */
	private function sanitize_reasons( $raw ): array {
		if ( is_string( $raw ) ) {
			$entries = self::split_lines( $raw );
		} elseif ( is_array( $raw ) ) {
			$entries = array_values( $raw );
		} else {
			$entries = array();
		}

		$reasons = array();
		$seen    = array();

		foreach ( $entries as $entry ) {
			$label = '';
			$code  = '';

			if ( is_string( $entry ) ) {
				$label = $entry;
			} elseif ( is_array( $entry ) ) {
				$label = is_string( $entry['label'] ?? null ) ? $entry['label'] : '';
				$code  = is_string( $entry['code'] ?? null ) ? $entry['code'] : '';
			}

			$label = trim( self::truncate( $this->environment->sanitize_text( $label ), self::MAX_LABEL_LENGTH ) );
			if ( '' === $label ) {
				continue;
			}

			if ( 1 !== preg_match( '/^[a-z0-9_-]{1,40}\z/', $code ) ) {
				$code = self::code_from_label( $label );
			}

			if ( isset( $seen[ $code ] ) ) {
				continue;
			}

			$seen[ $code ] = true;
			$reasons[]     = array(
				'code'  => $code,
				'label' => $label,
			);

			if ( count( $reasons ) >= self::MAX_REASONS ) {
				break;
			}
		}

		return array() === $reasons ? $this->default_reasons() : $reasons;
	}

	/**
	 * Policy page: a published page, otherwise 0.
	 *
	 * @param mixed $raw Raw value.
	 */
	private function sanitize_page_id( $raw ): int {
		$page_id = self::to_int( $raw, 0, 0, PHP_INT_MAX );

		return $page_id > 0 && $this->environment->is_published_page( $page_id ) ? $page_id : 0;
	}

	/**
	 * Limited HTML, capped before sanitizing so a cut tag cannot survive.
	 *
	 * @param mixed $raw        Raw value.
	 * @param int   $max_length Maximum characters.
	 */
	private function to_html( $raw, int $max_length ): string {
		return is_string( $raw ) ? $this->environment->sanitize_html( self::truncate( $raw, $max_length ) ) : '';
	}

	/**
	 * One line of plain text.
	 *
	 * @param mixed $raw        Raw value.
	 * @param int   $max_length Maximum characters.
	 */
	private function to_text( $raw, int $max_length ): string {
		return is_string( $raw ) ? trim( $this->environment->sanitize_text( self::truncate( $raw, $max_length ) ) ) : '';
	}

	/**
	 * Multi-line plain text.
	 *
	 * @param mixed $raw        Raw value.
	 * @param int   $max_length Maximum characters.
	 */
	private function to_textarea( $raw, int $max_length ): string {
		return is_string( $raw ) ? $this->environment->sanitize_textarea( self::truncate( $raw, $max_length ) ) : '';
	}

	/**
	 * One of the allowed strings, otherwise the default.
	 *
	 * @param mixed    $raw     Raw value.
	 * @param string[] $allowed Allowed values.
	 * @param string   $fallback Fallback.
	 */
	private function to_choice( $raw, array $allowed, string $fallback ): string {
		return is_string( $raw ) && in_array( $raw, $allowed, true ) ? $raw : $fallback;
	}

	/**
	 * Boolean from a bool, 0/1 or one of "1", "0", "yes", "no", "true", "false", "on", "off".
	 *
	 * @param mixed $raw     Raw value.
	 * @param bool  $fallback Fallback.
	 */
	private static function to_bool( $raw, bool $fallback ): bool {
		if ( is_bool( $raw ) ) {
			return $raw;
		}

		if ( is_int( $raw ) && ( 0 === $raw || 1 === $raw ) ) {
			return 1 === $raw;
		}

		if ( is_string( $raw ) ) {
			$value = strtolower( trim( $raw ) );
			if ( in_array( $value, array( '1', 'yes', 'true', 'on' ), true ) ) {
				return true;
			}
			if ( in_array( $value, array( '0', 'no', 'false', 'off' ), true ) ) {
				return false;
			}
		}

		return $fallback;
	}

	/**
	 * Integer within a range from an int or a string of digits; anything else is the default.
	 *
	 * @param mixed $raw     Raw value.
	 * @param int   $fallback Fallback.
	 * @param int   $min     Smallest valid value.
	 * @param int   $max     Largest valid value.
	 */
	private static function to_int( $raw, int $fallback, int $min, int $max ): int {
		if ( is_string( $raw ) && 1 === preg_match( '/^\s*-?\d{1,18}\s*\z/', $raw ) ) {
			$raw = (int) trim( $raw );
		}

		if ( ! is_int( $raw ) || $raw < $min || $raw > $max ) {
			return $fallback;
		}

		return $raw;
	}

	/**
	 * Integer clamped into a range from an int or a string of digits; anything else is the default.
	 *
	 * @param mixed $raw      Raw value.
	 * @param int   $fallback Fallback for a value that is not a whole number.
	 * @param int   $min      Smallest value.
	 * @param int   $max      Largest value.
	 */
	private static function clamp_int( $raw, int $fallback, int $min, int $max ): int {
		if ( is_string( $raw ) && 1 === preg_match( '/^\s*-?\d{1,18}\s*\z/', $raw ) ) {
			$raw = (int) trim( $raw );
		}

		if ( ! is_int( $raw ) ) {
			return $fallback;
		}

		return max( $min, min( $max, $raw ) );
	}

	/**
	 * Unique positive IDs in ascending order, at most MAX_IDS; anything else is dropped.
	 *
	 * @param mixed $raw Raw value.
	 * @return int[]
	 */
	private static function to_id_list( $raw ): array {
		$ids = array();

		foreach ( is_array( $raw ) ? $raw : array() as $value ) {
			$id = self::to_int( $value, 0, 0, PHP_INT_MAX );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		$ids = array_values( $ids );
		sort( $ids );

		return array_slice( $ids, 0, self::MAX_IDS );
	}

	/**
	 * Lines of a text (any line ending), without the empty ones.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function split_lines( string $text ): array {
		$lines = preg_split( '/\r\n|\r|\n/', $text );

		return array_values(
			array_filter(
				false === $lines ? array() : $lines,
				static function ( string $line ): bool {
					return '' !== $line;
				}
			)
		);
	}

	/**
	 * First characters of a string (multibyte safe).
	 *
	 * @param string $value      Text.
	 * @param int    $max_length Maximum characters.
	 */
	private static function truncate( string $value, int $max_length ): string {
		return mb_substr( $value, 0, $max_length, 'UTF-8' );
	}

	/**
	 * A stored string list.
	 *
	 * @param string $key Key.
	 * @return string[]
	 */
	private function string_list( string $key ): array {
		$values = $this->values[ $key ];

		return is_array( $values ) ? array_values( array_filter( $values, 'is_string' ) ) : array();
	}

	/**
	 * A stored integer list.
	 *
	 * @param string $key Key.
	 * @return int[]
	 */
	private function int_list( string $key ): array {
		$values = $this->values[ $key ];

		return is_array( $values ) ? array_values( array_filter( $values, 'is_int' ) ) : array();
	}
}
