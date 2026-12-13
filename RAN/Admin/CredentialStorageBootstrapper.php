<?php
/**
 * Automatic encrypted-storage provisioning for credential and webhook saves.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Logging\BoosterLogger;
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageUnavailable};

/**
 * Provisions default encrypted storage on demand when a profile save encounters an unconfigured path.
 *
 * @internal Shared between repository credential and webhook secret mutations.
 */
final readonly class CredentialStorageBootstrapper {
	/** @var list<string> */
	private const array WP_CONFIG_WRITE_CODES = array(
		'wp_config_not_writable',
		'config_directory_invalid',
		'config_file_invalid',
		'config_owner_invalid',
		'config_permissions_unsafe',
		'lock_open_failed',
		'lock_permissions_failed',
		'lock_failed',
		'temporary_create_failed',
		'temporary_write_failed',
		'temporary_permissions_failed',
		'temporary_ownership_failed',
		'temporary_flush_failed',
		'temporary_sync_failed',
		'replace_failed',
		'wp_config_write_failed',
	);

	public function __construct(
		private SecretsFile $secrets,
		private ?SecretsStorageProvisioner $secrets_storage = null
	) {}

	/**
	 * Persist via $save, automatically provisioning encrypted storage once when no path is configured yet.
	 *
	 * @param callable(): string $save
	 * @return array{id: string, storage_created: bool}
	 * @throws \Throwable Propagates $save failures and throws CredentialRequestException when provisioning fails.
	 */
	public function save_with_bootstrap( callable $save ): array {
		try {
			return array(
				'id'              => $save(),
				'storage_created' => false,
			);
		} catch ( SecretsStorageUnavailable $failure ) {
			if ( SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED !== $failure->reason() ) {
				throw $failure;
			}
			$this->bootstrap_storage_for_save();

			return array(
				'id'              => $save(),
				'storage_created' => true,
			);
		}
	}

	private function bootstrap_storage_for_save(): void {
		$provisioner = $this->secrets_storage ?? new SecretsStorageProvisioner( secrets: $this->secrets );
		try {
			$status = $provisioner->status();
		} catch ( \Throwable $failure ) {
			$this->fail_storage_setup( 'storage_status_failed', 'secrets storage setup status check failed', $failure );
		}
		if ( ! $status->can_provision_automatically() ) {
			$this->fail_storage_setup( $status->code(), 'Credential storage setup refused.' );
		}
		try {
			$result = $provisioner->provision();
		} catch ( \Throwable $failure ) {
			$this->fail_storage_setup( 'provisioning_failed', 'secrets storage setup failed', $failure );
		}
		$candidate = $result->candidate_path();
		if ( ! $result->requires_next_request_verification() || ! is_string( $candidate ) || '' === $candidate ) {
			$this->fail_storage_setup( $result->code(), 'Credential storage setup did not complete.' );
		}
		$this->secrets->bind_provisioned_path( $candidate );
	}

	private function fail_storage_setup( string $code, string $log_message, ?\Throwable $failure = null ): never {
		$context = array(
			'operation'    => 'credential_profile',
			'outcome_code' => $code,
			'step'         => 'storage_setup',
		);
		if ( null !== $failure ) {
			BoosterLogger::log_exception( $log_message, $failure, $context );
		} else {
			BoosterLogger::log( $log_message, $context );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed translated failure text is escaped by the controller response boundary, not when thrown.
		throw new CredentialRequestException( $this->storage_setup_failure_message( $code ), 0, $failure );
	}

	private function storage_setup_failure_message( string $code ): string {
		return match ( true ) {
			/* translators: Keep under 255 bytes (signed interaction notice cap). */
			in_array( $code, self::WP_CONFIG_WRITE_CODES, true ) => __( 'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.', 'ran-booster' ),
			/* translators: Keep under 255 bytes (signed interaction notice cap). */
			'wp_config_unavailable' === $code                    => __( 'Nothing was saved. Booster could not safely identify wp-config.php, so it cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.', 'ran-booster' ),
			/* translators: Keep under 255 bytes (signed interaction notice cap). */
			default                                              => __( 'Nothing was saved. Booster could not set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.', 'ran-booster' ),
		};
	}
}
