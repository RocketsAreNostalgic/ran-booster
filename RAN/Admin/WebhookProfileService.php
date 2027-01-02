<?php
/**
 * Domain mutations for Git provider webhook signing secrets.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Logging\BoosterLogger;
use RAN\RepositoryProvider\{InvalidWebhookInput, ProviderCode, ProviderRegistry, WebhookNormalizer};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner};
use RAN\Webhook\WebhookStateStore;

/**
 * Validates, persists, and removes provider webhook signing secrets independent of HTTP transport.
 *
 * Clears passive delivery verification in WebhookStateStore when a secret's value, scope, or target
 * changes or when a secret is removed, leaving label-only edits unchanged.
 *
 * @internal Headless webhook-secret domain service owned by Core.
 */
final readonly class WebhookProfileService {
	public function __construct(
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		private ManagedPackageWebhookAuthorityResolver $webhook_authorities,
		private ?SecretsStorageProvisioner $secrets_storage = null,
		private ?WebhookStateStore $webhook_state = null
	) {}

	/**
	 * Validate manual webhook-secret save input without persisting or echoing secrets.
	 *
	 * @return array<string, string> Map of field name to translated validation error message.
	 */
	public function validate_save_input( ProviderCode $provider, ?string $id, string $label, string $scope, string $target, #[\SensitiveParameter] string $secret, bool $manual_setup = false ): array {
		try {
			$errors = $this->validate_save_fields( $provider, $id, $label, $scope, $target, $secret )['errors'];
		} catch ( \Throwable ) {
			return array();
		}
		if ( ! $manual_setup ) {
			return $errors;
		}
		if ( '' === $secret ) {
			return array( 'secret' => __( 'Enter the webhook secret.', 'ran-booster' ) );
		}

		return isset( $errors['secret'] ) ? array( 'secret' => $errors['secret'] ) : array();
	}

	/**
	 * Single source of validation for both validate_save_input() and save().
	 *
	 * @return array{
	 *     errors: array<string, string>,
	 *     admin: \RAN\RepositoryProvider\Admin\ProviderAdminMetadata,
	 *     normalizer: WebhookNormalizer,
	 *     scope_metadata: ?\RAN\RepositoryProvider\Admin\WebhookScopeMetadata
	 * }
	 */
	private function validate_save_fields( ProviderCode $provider, ?string $id, string $label, string $scope, string $target, #[\SensitiveParameter] string $secret ): array {
		$admin          = CredentialProfileService::require_provider_admin( $this->providers, $provider );
		$normalizer     = $this->providers->require_capability( $provider, WebhookNormalizer::class );
		$errors         = array();
		$scope_metadata = $admin->get_webhook_scope( $scope );
		if ( '' === trim( $label ) ) {
			$errors['label'] = __( 'Enter a label for this credential.', 'ran-booster' );
		}
		if ( null === $scope_metadata ) {
			$errors['scope'] = __( 'Choose a supported webhook secret scope.', 'ran-booster' );
		} elseif ( $scope_metadata->requires_target && '' === trim( $target ) ) {
			$errors['target'] = __( 'Enter the target for this webhook secret scope.', 'ran-booster' );
		}
		if ( null === $id && '' === $secret ) {
			$errors['secret'] = __( 'Enter the webhook secret.', 'ran-booster' );
		} elseif ( '' !== $secret && ( strlen( $secret ) < 32 || strlen( $secret ) > 512 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $secret ) ) ) {
			$errors['secret'] = __( 'Enter a webhook secret containing 32 to 512 bytes without control characters.', 'ran-booster' );
		}

		return array(
			'errors'         => $errors,
			'admin'          => $admin,
			'normalizer'     => $normalizer,
			'scope_metadata' => $scope_metadata,
		);
	}

	/**
	 * Validate, persist, and read-back verify a manual webhook signing-secret profile.
	 *
	 * @return array{message: string, rotated_webhook: ?string}
	 * @throws CredentialRequestException When scope, target, secret, capacity, or read-back checks fail.
	 */
	public function save( ProviderCode $provider, ?string $id, string $label, string $scope, string $target, #[\SensitiveParameter] string $secret ): array {
		$validated = $this->validate_save_fields( $provider, $id, $label, $scope, $target, $secret );
		if ( array() !== $validated['errors'] ) {
			$first_field = (string) array_key_first( $validated['errors'] );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
			throw new CredentialRequestException( $validated['errors'][ $first_field ], field: $first_field );
		}
		$admin          = $validated['admin'];
		$normalizer     = $validated['normalizer'];
		$scope_metadata = $validated['scope_metadata'];
		assert( null !== $scope_metadata );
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
		$previous_profile = null !== $id ? ( $this->secrets->webhook_profiles( $provider )[ $id ] ?? null ) : null;
		$value_changed    = false;
		try {
			$saved           = SecretsStorageProvisioner::save_with_auto_provision(
				$this->secrets,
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
				},
				$this->secrets_storage,
				on_failure: CredentialRequestException::storage_setup_failed( ... )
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

		$scope_or_target_changed = is_array( $previous_profile )
			&& (
				( $previous_profile['scope'] ?? null ) !== $scope
				|| ( $previous_profile['target'] ?? null ) !== $target
				|| ( $previous_profile['authority_id'] ?? '' ) !== $authority_id
			);
		if ( $value_changed || $scope_or_target_changed ) {
			$this->clear_verified_state( $provider, $saved_id );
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
		$this->clear_verified_state( $provider, $validated_id );

		return __( 'Webhook secret removed.', 'ran-booster' );
	}

	private function clear_verified_state( ProviderCode $provider, string $secret_id ): void {
		$store = $this->webhook_state ?? ( function_exists( 'get_option' ) ? new WebhookStateStore() : null );
		if ( null === $store ) {
			return;
		}
		try {
			$write = $store->clear_verified_for_secret( $provider->value, $secret_id );
		} catch ( \Throwable ) {
			$write = WebhookStateStore::WRITE_FAILED;
		}
		if ( WebhookStateStore::WRITE_FAILED === $write ) {
			BoosterLogger::log(
				'Webhook delivery verification could not be cleared after secret change.',
				array(
					'source'    => 'admin',
					'operation' => 'webhook_profile',
					'provider'  => $provider->value,
				)
			);
		}
	}
}
