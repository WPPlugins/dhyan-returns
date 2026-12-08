<?php
/**
 * Reads and writes the settings option.
 *
 * @package DhyanSoftware\Returns
 */

declare( strict_types=1 );

namespace DhyanSoftware\Returns\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The only code that touches the `dhyan_returns_settings` option.
 */
final class SettingsStore {

	/**
	 * WordPress lookups used by the settings it builds.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * Constructor.
	 *
	 * @param Environment|null $environment Lookups; the WordPress one by default.
	 */
	public function __construct( ?Environment $environment = null ) {
		$this->environment = $environment ?? new WordPressEnvironment();
	}

	/**
	 * Current settings. Anything missing or invalid in the database is replaced by defaults.
	 */
	public function get(): Settings {
		$stored = get_option( Settings::OPTION, array() );

		return new Settings( $this->environment, is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Clean the posted values and store them.
	 *
	 * The caller has already checked the capability and the nonce.
	 *
	 * @param array<string|int, mixed> $input Raw values (already unslashed).
	 * @return array<string, mixed> What was stored.
	 */
	public function save( array $input ): array {
		$clean = ( new Settings( $this->environment ) )->sanitize( $input );

		// Autoloaded on purpose: this is the one small settings array (docs/planning/09 §10).
		update_option( Settings::OPTION, $clean, true );

		return $clean;
	}
}
