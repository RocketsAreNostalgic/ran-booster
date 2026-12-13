<?php
/**
 * Domain mutations for Git provider webhook signing secrets.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\RepositoryProvider\{Admin\ProviderAdminMetadata, InvalidWebhookInput, ProviderCode, ProviderRegistry, WebhookNormalizer};
use RAN\Secrets\SecretsFile;

/**
 * Validates, persists, and removes provider webhook signing secrets independent of HTTP transport.
 *
 * @internal Headless webhook-secret domain service owned by Core.
 */
final readonly class WebhookProfileService {
	public function __construct(
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		private ManagedPackageWebhookAuthorityResolver $webhook_authorities,
		private CredentialStorageBootstrapper $storage_bootstrapper
	) {}

	/**
	 * Validate, persist, and read-back verify a manual webhook signing-secret profile.
	 *
	 * @return array{message: string, rotated_webhook: ?string}
	 * @throws CredentialRequestException When scope, target, secret, capacity, or read-back checks fail.
	 */
	public function save( ProviderCode $provider, ?string $id, string $label, string $scope, string $target, string $secret ): array {
		$admin          = $this->provider_admin( $provider );
		$normalizer     = $this->providers->require_capability( $provider, WebhookNormalizer::class );
		$scope_metadata = $admin->get_webhook_scope( $scope );
		if ( null === $scope_metadata ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a supported webhook secret scope.', 'ran-booster' ), field: 'scope' );
		}
		if ( $scope_metadata->requires_target && '' === trim( $target ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Enter the target for this webhook secret scope.', 'ran-booster' ), field: 'target' );
		}
		if ( null === $id && '' === $secret ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Enter the webhook secret.', 'ran-booster' ), field: 'secret' );
		}
		if ( '' !== $secret && ( strlen( $secret ) < 32 || strlen( $secret ) > 512 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Enter a webhook secret containing 32 to 512 bytes without control characters.', 'ran-booster' ), field: 'secret' );
		}
		$authority_id = '';
		try {
			if ( 'repository' === $scope ) {
				$authority_id = $this->webhook_authorities->resolve( $provider, $normalizer->get_webhook_policy(), $target );
			} elseif ( 'owner' === $scope && $scope_metadata->requires_managed_target ) {
				$target = $this->webhook_authorities->resolve_owner( $provider, $target );
			}
		} catch ( CredentialRequestException $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $failure->getMessage(), $failure->getCode(), $failure, $failure->field ?? 'target' );
		}
		$value_changed = false;
		try {
			$saved           = $this->storage_bootstrapper->save_with_bootstrap(
				function () use ( $provider, $id, $label, $scope, $target, $authority_id, $secret, &$value_changed ): string {
					return $this->secrets->save_webhook(
						$provider,
						$id,
						array(
							'label'        => $label,
							'scope'        => $scope,
							'target'       => $target,
							'authority_id' => $authority_id,
							'origin'       => 'manual',
						),
						$secret,
						$value_changed
					);
				}
			);
			$saved_id        = $saved['id'];
			$storage_created = $saved['storage_created'];
		} catch ( InvalidWebhookInput $failure ) {
			if ( InvalidWebhookInput::CAPACITY !== $failure->reason ) {
				throw $failure;
			}
			$advice = null === $admin->get_webhook_scope( 'owner' )
				? __( 'Remove a secret before adding another.', 'ran-booster' )
				: __( 'Use one shared owner secret for several repositories, or remove a secret before adding another.', 'ran-booster' );
			/* translators: %d: the Git provider's webhook-secret limit. */
			$message = sprintf( __( 'This Git provider already has its limit of %d webhook secrets.', 'ran-booster' ), $failure->limit ?? SecretsFile::webhook_profile_limit() ) . ' ' . $advice;
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $message, 0, $failure );
		}
		$saved_profile = $this->secrets->webhook_profiles( $provider )[ $saved_id ] ?? null;
		if ( ! is_array( $saved_profile )
			|| ( $saved_profile['label'] ?? null ) !== $label
			|| ( $saved_profile['scope'] ?? null ) !== $scope
			|| ( $saved_profile['target'] ?? null ) !== $target
			|| ( $saved_profile['authority_id'] ?? null ) !== $authority_id
			|| 'manual' !== ( $saved_profile['origin'] ?? null )
			|| empty( $saved_profile['configured'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Booster could not verify that the webhook secret was saved.', 'ran-booster' ) );
		}

		return array(
			'message'         => $storage_created
				? __( 'Encrypted storage created.', 'ran-booster' ) . ' ' . __( 'Webhook secret saved.', 'ran-booster' )
				: __( 'Webhook secret saved.', 'ran-booster' ),
			'rotated_webhook' => $value_changed ? $saved_id : null,
		);
	}

	/**
	 * Verify that $id names an existing mutable file-backed webhook secret for $provider.
	 *
	 * @throws CredentialRequestException When the webhook secret ID is missing or not removable.
	 */
	public function assert_removable( ProviderCode $provider, ?string $id ): string {
		if ( null === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a webhook secret to remove.', 'ran-booster' ) );
		}
		$profile = $this->secrets->webhook_profiles( $provider )[ $id ] ?? null;
		if ( ! is_array( $profile ) || ! empty( $profile['immutable'] ) || 'file' !== ( $profile['source'] ?? null ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a saved webhook secret to remove.', 'ran-booster' ) );
		}

		return $id;
	}

	/**
	 * Remove a file-backed webhook secret and verify its absence on read-back.
	 *
	 * @throws CredentialRequestException When the webhook secret cannot be removed or verified.
	 */
	public function delete( ProviderCode $provider, ?string $id ): string {
		$validated_id = $this->assert_removable( $provider, $id );
		if ( ! $this->secrets->delete_webhook( $provider, $validated_id ) || isset( $this->secrets->webhook_profiles( $provider )[ $validated_id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Booster could not verify that the webhook secret was removed.', 'ran-booster' ) );
		}

		return __( 'Webhook secret removed.', 'ran-booster' );
	}

	private function provider_admin( ProviderCode $provider ): ProviderAdminMetadata {
		try {
			$admin = $this->providers->get( $provider )->get_metadata()->admin;
		} catch ( \Throwable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Choose a supported Git provider.', 'ran-booster' ) );
		}
		if ( null === $admin ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( __( 'Git provider settings are unavailable.', 'ran-booster' ) );
		}

		return $admin;
	}
}
