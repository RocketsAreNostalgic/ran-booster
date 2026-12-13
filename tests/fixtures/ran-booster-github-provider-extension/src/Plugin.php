<?php
/**
 * External-plugin composition root for the prefixed GitHub provider fixture.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN_Booster_GitHubProviderExtensionFixture;

use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RuntimeException;

/**
 * External-plugin composition root for the released GitHub provider package under its own namespace.
 */
final class Plugin {
	public static function boot(): void {
		add_action( 'ran_booster_register_providers', array( new self(), 'register_provider' ) );
	}

	public function register_provider( object $registry ): void {
		if ( ! self::has_compatible_core() || ! $registry instanceof ProviderRegistry ) {
			return;
		}

		require_once dirname( __DIR__ ) . '/vendor/autoload.php';
		$inner_registrar = require dirname( __DIR__ ) . '/vendor/ran/wp-release-updater/bootstrap.php';
		$registrar       = new ReleaseUpdaterRegistrar( $inner_registrar );
		$provider_class  = __NAMESPACE__ . '\\PrefixedGitHubProvider\\V1\\GitHubProvider';

		$factory = static function (
			ProviderCredentialStore $credentials,
			AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
			ProviderRegistrationContext $registration_context
		) use (
			$provider_class,
			$registrar
		): RepositoryProvider {
			$create = array( $provider_class, 'create' );
			if ( ! is_callable( $create ) ) {
				throw new RuntimeException( 'Prefixed external GitHub provider could not be loaded.' );
			}
			$provider = $create(
				$credentials,
				$delivery_evidence,
				$registrar,
				static fn (): int => $registration_context->maximum_artifact_bytes()
			);
			if ( ! $provider instanceof RepositoryProvider ) {
				throw new RuntimeException( 'Prefixed external GitHub provider returned an invalid instance.' );
			}

			return $provider;
		};

		$registry->supersede_github( $factory );
	}

	private static function has_compatible_core(): bool {
		return ( ! defined( 'RAN_BOOSTER_RUNTIME_MODE' ) || 'single_site_supported' === RAN_BOOSTER_RUNTIME_MODE )
			&& defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' )
			&& 16 === RAN_BOOSTER_PROVIDER_API_VERSION;
	}
}
