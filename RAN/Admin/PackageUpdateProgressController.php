<?php
/**
 * Read-only AJAX progress polling controller for managed package updates.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\PackageSource;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use Throwable;

/** Returns safe, read-only state for attempts already visible on a managed-package page. */
final readonly class PackageUpdateProgressController {

	public const AJAX_ACTION   = 'ran_booster_package_update_progress';
	public const NONCE_ACTION  = 'ran-booster-package-update-progress';
	private const MAX_ATTEMPTS = 20;

	public function __construct(
		private DeploymentAttemptRepository $attempts,
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ProviderSettingsPresenter $provider_settings
	) {
	}

	public function handle(): mixed {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $this->error( __( 'You are not allowed to view package update progress.', 'ran-booster' ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			return $this->error( __( 'The progress request expired. Reload the page and try again.', 'ran-booster' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
		$package_type = isset( $_POST['package_type'] ) && is_string( $_POST['package_type'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
			? wp_unslash( $_POST['package_type'] )
			: '';
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			return $this->error( __( 'The package type is invalid.', 'ran-booster' ), 400 );
		}
		$capability = 'plugin' === $package_type ? 'update_plugins' : 'update_themes';
		if ( ! current_user_can( $capability ) ) {
			return $this->error( __( 'You are not allowed to update these packages.', 'ran-booster' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The dedicated AJAX nonce is checked above.
		$input = $_POST['attempts'] ?? null;
		if ( ! is_array( $input ) || array() === $input || count( $input ) > self::MAX_ATTEMPTS ) {
			return $this->error( __( 'The progress request is invalid.', 'ran-booster' ), 400 );
		}

		$references = array();
		foreach ( $input as $attempt_id => $reference ) {
			$canonical = is_int( $attempt_id ) ? (string) $attempt_id : $attempt_id;
			$id        = ctype_digit( $canonical ) ? filter_var( $canonical, FILTER_VALIDATE_INT ) : false;
			if ( false === $id || $id < 1 || ! is_string( $reference ) ) {
				return $this->error( __( 'The progress request is invalid.', 'ran-booster' ), 400 );
			}
			$reference = wp_unslash( $reference );
			if ( preg_match( '/^[a-f0-9]{32}$/D', $reference ) !== 1 || isset( $references[ $id ] ) ) {
				return $this->error( __( 'The progress request is invalid.', 'ran-booster' ), 400 );
			}
			$references[ $id ] = $reference;
		}

		try {
			$found = $this->attempts->find_exact_batch( array_keys( $references ) );
		} catch ( Throwable ) {
			return $this->error( __( 'Package update progress is temporarily unavailable.', 'ran-booster' ), 503 );
		}

		$items     = array();
		$providers = null;
		foreach ( $found as $id => $attempt ) {
			if ( ! hash_equals( $references[ $id ], $attempt->get_correlation_id() ) || $attempt->safe_data()['package_type'] !== $package_type ) {
				continue;
			}
			$item = array(
				'attempt_id' => $id,
				'reference'  => $attempt->get_correlation_id(),
				'state'      => DeploymentOutcome::display_state( $attempt->get_state()->value, $attempt->get_outcome()?->get_code() ),
			);
			// A settled row needs today's eligibility, which may have changed since the page loaded.
			if ( ! in_array( $item['state'], array( 'queued', 'running' ), true ) ) {
				try {
					$item += $this->row_eligibility( $attempt, $package_type, $providers );
				} catch ( Throwable $failure ) {
					// The run state is still true, but a row nobody could check is not offered Reinstall.
					$item += array(
						'can_run'        => false,
						'settled_reason' => __( 'Could not confirm package status. Reload the page before reinstalling.', 'ran-booster' ),
					);
					BoosterLogger::log_exception(
						'package reinstall eligibility unavailable',
						$failure,
						array(
							'source' => 'admin',
							'step'   => 'package_update_progress',
						)
					);
				}
			}
			$items[ (string) $id ] = $item;
		}

		return wp_send_json_success( array( 'items' => $items ) );
	}

	/**
	 * What the list would now offer on the row this attempt ran against, judged on the newest attempt.
	 *
	 * @param array<array-key, array<string, mixed>>|null $providers The provider list, read once per request when first needed.
	 * @return array{can_run?: bool, settled_reason?: string, expected?: array<string, string>, reload_reason?: string} Empty when the attempt names no row.
	 * @throws Throwable When the package, its activity or the providers cannot be read.
	 */
	private function row_eligibility( DeploymentAttempt $attempt, string $package_type, ?array &$providers ): array {
		$request = $attempt->get_request();
		if ( null === $request->installed_identifier || $attempt->safe_data()['package_type'] !== $package_type ) {
			return array();
		}
		$reload  = __( 'This package changed. Reload the page before reinstalling.', 'ran-booster' );
		$changed = array(
			'can_run'        => false,
			'settled_reason' => $reload,
		);
		try {
			$package = 'plugin' === $package_type
				? $this->plugins->booster_plugin_from_file( $request->installed_identifier )
				: $this->themes->booster_theme_from_stylesheet( $request->installed_identifier );
		} catch ( PluginNotFound | ThemeNotFound ) {
			return $changed;
		}
		// Switching to Releases keeps the adoption token, but that row has no branch Reinstall.
		if ( AdoptionIdentity::of( $package ) !== $request->adoption_token || PackageSource::BRANCH !== $package->get_source() ) {
			return $changed;
		}
		$providers ??= array_column( $this->provider_settings->build_package_list(), null, 'code' );
		$latest      = $this->attempts->package_activity_summary( $package_type, (string) $package->get_slug(), $request->adoption_token )['latest'];
		$current     = PackagePagePresenter::reinstall_eligibility(
			$package,
			$providers[ (string) $package->get_provider_code() ] ?? null,
			$latest,
			PackageMutationGuard::is_working_copy_identifier( $package_type, (string) $package->get_identifier() )
		);

		return array(
			'can_run'        => '' === $current['disabled_reason'],
			'settled_reason' => $current['disabled_reason'],
			'expected'       => PackagePagePresenter::expected_package_fields( $package ),
			'reload_reason'  => $reload,
		);
	}

	/** @return mixed */
	private function error( string $message, int $status ): mixed {
		return wp_send_json_error( array( 'message' => $message ), $status );
	}
}
