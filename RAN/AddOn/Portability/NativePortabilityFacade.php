<?php
/**
 * Core-owned authorization facade over the canonical Portability application service.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\Portability;

use Override;
use RAN\Activity\ActivityStore;
use RAN\Extension\ExtensionMetadata;
use RAN\Logging\BoosterLogger;
use RAN\PackageConnectionEligibility;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Runtime\RuntimeSupport;
use RAN\Secrets\CredentialAuthority;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use Throwable;

/** Core-owned authorization adapter over the canonical Portability service. */
final class NativePortabilityFacade extends PortabilityFacade {

	/** @var \Closure(string, bool): bool */
	private \Closure $can_manage;

	/** @var \Closure(string, string): bool */
	private \Closure $verify_nonce;

	/**
	 * @param callable(string, bool): bool|null           $can_manage
	 * @param callable(string, string): bool|null         $verify_nonce
	 * @param (\Closure(?ExtensionMetadata): string)|null $mode_icon_renderer
	 */
	public function __construct(
		private PortabilityApplicationService $application,
		?callable $can_manage = null,
		?callable $verify_nonce = null,
		private ?ActivityStore $activity = null,
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null,
		private ?ProviderRegistry $providers = null,
		private ?SecretsFile $secrets = null,
		private ?\Closure $mode_icon_renderer = null
	) {
		$this->can_manage   = null === $can_manage
			? static fn ( string $type, bool $apply ): bool => current_user_can( 'manage_options' )
				&& ( ! $apply
					|| ( current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' )
						&& current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) )
			: \Closure::fromCallable( $can_manage );
		$this->verify_nonce = null === $verify_nonce
			? static fn ( string $nonce, string $action ): bool => false !== wp_verify_nonce( $nonce, $action )
			: \Closure::fromCallable( $verify_nonce );
	}

	public function review( PortabilityCandidate $candidate, string $nonce ): PortabilityReviewResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return $this->blocked_review(
				$candidate,
				'unsupported_runtime',
				__( 'Portability is unavailable on WordPress Multisite.', 'ran-booster' )
			);
		}
		if ( ! $this->authorized( 'review', $candidate, null, $nonce, false ) ) {
			return $this->blocked_review(
				$candidate,
				'forbidden',
				__( 'The package could not be reviewed.', 'ran-booster' )
			);
		}

		try {
			return $this->application->review_candidate( $candidate );
		} catch ( Throwable $failure ) {
			$this->log_failure( 'review', $failure );

			return $this->blocked_review(
				$candidate,
				'unexpected_failure',
				__( 'The package could not be reviewed safely.', 'ran-booster' )
			);
		}
	}

	/** Authorizes and applies one reviewed package adoption with zero mutation on refusal. */
	public function apply(
		PortabilityCandidate $candidate,
		string $expected_fingerprint,
		string $nonce
	): PortabilityApplyResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return new PortabilityApplyResult(
				PortabilityApplyResult::FAILED,
				'unsupported_runtime',
				__( 'Portability is unavailable on WordPress Multisite.', 'ran-booster' ),
				false
			);
		}
		if ( ! $this->authorized( 'apply', $candidate, $expected_fingerprint, $nonce, true ) ) {
			return new PortabilityApplyResult(
				PortabilityApplyResult::FAILED,
				'forbidden',
				__( 'You do not have permission to connect or update this package.', 'ran-booster' ),
				false
			);
		}

		// A ran_booster_activity_recorded listener runs after the adoption result is settled, outside its catch.
		return ActivityStore::announce_after(
			function () use ( $candidate, $expected_fingerprint ): PortabilityApplyResult {
				try {
					return $this->application->apply_candidate( $candidate, $expected_fingerprint );
				} catch ( Throwable $failure ) {
					$this->log_failure( 'apply', $failure );

					return new PortabilityApplyResult(
						PortabilityApplyResult::FAILED,
						'unexpected_failure',
						__( 'The package could not be connected safely.', 'ran-booster' ),
						false
					);
				}
			}
		);
	}

	/**
	 * Local-only read checking whether Booster already manages one plugin or theme.
	 *
	 * @param string $type
	 */
	public function is_package_managed( string $type, string $identifier ): ?bool {
		if ( ! PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ) {
			return null;
		}
		try {
			if ( ! RuntimeSupport::current()->allows_managed_operations() || ! ( $this->can_manage )( $type, false ) ) {
				return null;
			}

			$repository = 'plugin' === $type
				? ( $this->plugins ??= new PluginRepository() )
				: ( $this->themes ??= new ThemeRepository() );

			return $repository->has_management_record( $identifier );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * List display-safe saved credential choices for one registered provider.
	 *
	 * @return list<array{id: string, label: string}>
	 */
	public function available_credentials( string $provider_code ): array {
		$providers = $this->providers;
		$secrets   = $this->secrets;
		if ( null === $providers || null === $secrets ) {
			return array();
		}

		try {
			if ( ! RuntimeSupport::current()->allows_managed_operations()
				|| ! ( $this->can_manage )( 'plugin', false )
				|| ! CredentialAuthority::held() ) {
				return array();
			}

			$code = ProviderCode::parse( $provider_code );
			if ( ! $providers->get( $code ) instanceof ProviderCredentialPolicySupplier ) {
				return array();
			}

			try {
				$raw_profiles = $secrets->credential_profiles( $code );
			} catch ( SecretsStorageUnavailable ) {
				$constant     = $secrets->constant_credential_profile( $code );
				$raw_profiles = null === $constant ? array() : array( SecretsFile::CONSTANT_PROFILE => $constant );
			}

			$choices = array();
			foreach ( $raw_profiles as $profile ) {
				$id    = trim( $profile['id'] );
				$label = trim( $profile['label'] );
				if ( '' === $label
					|| 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $id )
					|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $label ) ) {
					continue;
				}
				$choices[] = array(
					'id'    => $id,
					'label' => $label,
				);
			}

			return $choices;
		} catch ( Throwable ) {
			return array();
		}
	}

	public function report_failure( string $addon_slug, string $reason, mixed $error_code = null ): bool {
		try {
			if ( ! RuntimeSupport::current()->allows_managed_operations() || ! ( $this->can_manage )( 'plugin', false ) ) {
				return false;
			}
		} catch ( Throwable ) {
			return false;
		}
		$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		return ( $this->activity ?? new ActivityStore() )->record_addon_failure( $addon_slug, $reason, $error_code, $actor );
	}

	/**
	 * Return decorative SVG icon HTML for a migration mode choice card via the injected UI renderer.
	 */
	#[Override]
	public function mode_icon_html( ?ExtensionMetadata $extension = null ): string {
		return null !== $this->mode_icon_renderer ? ( $this->mode_icon_renderer )( $extension ) : '';
	}

	private function authorized(
		string $operation,
		PortabilityCandidate $candidate,
		?string $expected_fingerprint,
		string $nonce,
		bool $apply
	): bool {
		try {
			// Verifying with a saved credential needs secret authority (#1329).
			return ( $this->can_manage )( $candidate->type, $apply )
				&& ( null === $candidate->credential_id || CredentialAuthority::held() )
				&& ( $this->verify_nonce )(
					$nonce,
					$this->nonce_action( $operation, $candidate, $expected_fingerprint )
				);
		} catch ( Throwable ) {
			return false;
		}
	}

	private function blocked_review(
		PortabilityCandidate $candidate,
		string $reason,
		string $message
	): PortabilityReviewResult {
		return PortabilityReviewResult::from_resolved(
			$candidate,
			PortabilityReviewResult::BLOCKED,
			$reason,
			$message,
			null,
			null
		);
	}

	private function log_failure( string $operation, Throwable $failure ): void {
		BoosterLogger::log_exception(
			'portability facade failed',
			$failure,
			array(
				'operation' => 'portability_' . $operation,
				'step'      => $operation,
			)
		);
	}
}
