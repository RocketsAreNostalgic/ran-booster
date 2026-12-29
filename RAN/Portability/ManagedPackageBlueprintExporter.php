<?php
/**
 * Read-only exporter building deterministic package blueprints from managed site state.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use InvalidArgumentException;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseStore;

/**
 * Builds a deterministic package blueprint from Booster's non-cleaning readers.
 *
 * This application service is deliberately read-only. It does not validate a
 * remote provider, clean stale rows or write an artifact to disk. When
 * explicitly requested, it carries only file-backed credentials directly used
 * by an exported package, or held as the provider's public lookup profile.
 */
final readonly class ManagedPackageBlueprintExporter {

	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private SecretsFile $secrets,
		private ManagedReleaseStore $releases = new ManagedReleaseStore(),
		private BlueprintRequirements $requirements = new BlueprintRequirements(),
		private PublicRepositoryLookupProfileStore $public_lookup_profiles = new PublicRepositoryLookupProfileStore()
	) {
	}

	/**
	 * @param array<string, list<string>>                     $credential_selection
	 * @param list<array{type:string,identifier:string}>|null $package_selection
	 * @param list<array{type:string,identifier:string,issues:array<string,string>}>|null $report
	 * @param-out list<array{type:string,identifier:string,issues:array<string,string>}> $report
	 * @throws InvalidArgumentException    When the package or credential selection is invalid.
	 * @throws PackageStorageFailure       When managed package storage cannot be read safely.
	 * @throws LocalSecretStoreUnavailable When encrypted credential storage is unavailable.
	 * @throws InvalidCredentialInput      When a selected stored credential fails current-policy canonical revalidation.
	 */
	public function export( array $credential_selection = array(), ?array $package_selection = null, ?array &$report = null ): PackageBlueprint {
		$report      = array();
		$packages    = array();
		$managed     = array();
		$selected    = $this->selection( $package_selection );
		$credentials = $this->credential_selection( $credential_selection );
		foreach ( array(
			'plugin' => $this->plugins->all_deployment_plugins(),
			'theme'  => $this->themes->all_deployment_themes(),
		) as $type => $group ) {
			foreach ( $group as $package ) {
				if ( ! $package instanceof Package ) {
					throw new InvalidArgumentException( 'The managed package inventory is invalid.' );
				}
				$key = $type . "\0" . $package->get_identifier();
				if ( null !== $selected && ! isset( $selected[ $key ] ) ) {
					continue;
				}
				unset( $selected[ $key ] );
				$configuration = PackageSource::RELEASE_ASSET === $package->get_source()
					? $this->releases->configuration( $type, (string) $package->get_identifier() )
					: null;
				$blueprint     = BlueprintPackage::from_managed_package( $type, $package, $configuration );
				$observation   = $this->requirements->installed( $blueprint );
				if ( array() !== $observation['issues'] ) {
					$report[] = array(
						'type'       => $type,
						'identifier' => $blueprint->identifier,
						'issues'     => $observation['issues'],
					);
				}
				if ( null !== $observation['requirements'] ) {
					$record                 = $blueprint->to_array();
					$record['requirements'] = $observation['requirements'];
					$blueprint              = BlueprintPackage::from_array( $record );
				}
				$packages[] = $blueprint;
				$managed[]  = array(
					'package'   => $package,
					'blueprint' => $blueprint,
				);
			}
		}
		if ( null !== $selected && array() !== $selected ) {
			throw new InvalidArgumentException( 'The managed package selection is invalid.' );
		}

		return new PackageBlueprint( $packages, array() === $credentials ? array() : $this->credentials( $managed, $credentials ) );
	}

	/**
	 * @param array<string, list<string>> $selection
	 * @return array<string, true>
	 */
	private function credential_selection( array $selection ): array {
		$selected = array();
		foreach ( $selection as $provider => $ids ) {
			if ( ! is_string( $provider ) || 1 !== preg_match( '/\A[a-z][a-z0-9-]{0,31}\z/', $provider )
				|| ! is_array( $ids ) || ! array_is_list( $ids ) || array() === $ids ) {
				throw new InvalidArgumentException( 'The managed package credential selection is invalid.' );
			}
			foreach ( $ids as $id ) {
				if ( ! is_string( $id ) || SecretsFile::CONSTANT_PROFILE === $id
					|| 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', $id ) ) {
					throw new InvalidArgumentException( 'The managed package credential selection is invalid.' );
				}
				$key = $provider . "\0" . $id;
				if ( isset( $selected[ $key ] ) || count( $selected ) >= PackageBlueprint::MAX_CREDENTIALS ) {
					throw new InvalidArgumentException( 'The managed package credential selection is invalid.' );
				}
				$selected[ $key ] = true;
			}
		}

		return $selected;
	}

	/**
	 * @param list<array{type:string,identifier:string}>|null $selection
	 * @return array<string, true>|null
	 */
	private function selection( ?array $selection ): ?array {
		if ( null === $selection ) {
			return null;
		}
		if ( array() === $selection || count( $selection ) > PackageBlueprint::MAX_PACKAGES ) {
			throw new InvalidArgumentException( 'The managed package selection is invalid.' );
		}

		$selected = array();
		foreach ( $selection as $identity ) {
			if ( ! is_array( $identity ) || array_keys( $identity ) !== array( 'type', 'identifier' )
				|| ! is_string( $identity['type'] ) || ! in_array( $identity['type'], array( 'plugin', 'theme' ), true )
				|| ! is_string( $identity['identifier'] ) || '' === $identity['identifier']
				|| strlen( $identity['identifier'] ) > 255 ) {
				throw new InvalidArgumentException( 'The managed package selection is invalid.' );
			}
			$key = $identity['type'] . "\0" . $identity['identifier'];
			if ( isset( $selected[ $key ] ) ) {
				throw new InvalidArgumentException( 'The managed package selection is invalid.' );
			}
			$selected[ $key ] = true;
		}

		return $selected;
	}

	/**
	 * @param list<array{package: Package, blueprint: BlueprintPackage}> $managed
	 * @param array<string, true>                                      $selected
	 * @return list<BlueprintCredential>
	 */
	private function credentials( array $managed, array $selected ): array {
		$grouped         = array();
		$matched         = array();
		$materials       = array();
		$lookups         = array();
		$storage_checked = false;
		$uses            = array();
		foreach ( $managed as $entry ) {
			$uses[] = array(
				$entry['blueprint']->provider,
				$entry['package']->get_credential_id(),
				array(
					'type'       => $entry['blueprint']->type,
					'identifier' => $entry['blueprint']->identifier,
				),
			);
		}
		foreach ( array_keys( $selected ) as $selected_key ) {
			$parts  = explode( "\0", $selected_key, 2 );
			$uses[] = array( $parts[0], $parts[1] ?? '', null );
		}

		foreach ( $uses as list( $provider, $credential_id, $package ) ) {
			$key = $provider . "\0" . $credential_id;
			if ( ! isset( $selected[ $key ] ) ) {
				continue;
			}
			// A fresh read: a credential no selected package uses travels only as the provider's current lookup profile.
			$lookup = ( $lookups[ $provider ] ??= (string) $this->public_lookup_profiles->get_fresh( $provider ) ) === $credential_id;
			if ( null === $package && ! $lookup ) {
				continue;
			}
			$matched[ $key ] = true;

			if ( ! $storage_checked ) {
				try {
					$this->secrets->assert_managed_storage_ready();
					$storage_checked = true;
				} catch ( \Throwable $failure ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The typed exception is caught at the admin boundary.
					throw LocalSecretStoreUnavailable::for_portability( $failure );
				}
			}
			try {
				$material = $materials[ $key ] ??= $this->secrets->credential_material( $provider, $credential_id );
			} catch ( LocalSecretStoreUnavailable $failure ) {
				throw $failure;
			} catch ( SecretsStorageUnavailable $failure ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The typed exception is caught at the admin boundary.
				throw LocalSecretStoreUnavailable::for_portability( $failure );
			} catch ( \Throwable ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed administrator-safe copy verified by InvalidCredentialInput.
				throw new InvalidCredentialInput(
					InvalidCredentialInput::INVALID_CONFIGURATION,
					'A selected repository credential must be reviewed and re-saved before export.'
				);
			}
			if ( ! is_array( $material ) || 'file' !== ( $material['source'] ?? null )
				|| ( $material['provider'] ?? null ) !== $provider || true === ( $material['self_destruct'] ?? false ) ) {
				throw new InvalidArgumentException( 'The managed package credential selection is invalid.' );
			}

			$label         = $material['label'] ?? null;
			$kind          = $material['kind'] ?? null;
			$configuration = $material['configuration'] ?? null;
			$secret        = $material['secret'] ?? null;
			if ( ! is_string( $label ) || ! is_string( $kind ) || ! is_array( $configuration ) || ! is_string( $secret ) ) {
				throw new InvalidArgumentException( 'The managed package credential selection is invalid.' );
			}
			$normalized_configuration = array();
			foreach ( $configuration as $config_key => $config_value ) {
				if ( ! is_string( $config_key ) ) {
					throw new InvalidArgumentException( 'The managed package credential selection is invalid.' );
				}
				$normalized_configuration[ $config_key ] = $config_value;
			}

			$record = array(
				'provider'      => $provider,
				'label'         => $label,
				'kind'          => $kind,
				'configuration' => $normalized_configuration,
				'secret'        => $secret,
			);
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical in-memory deduplication never reaches output directly.
				$key = hash( 'sha256', json_encode( $record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			} catch ( \JsonException ) {
				throw new InvalidArgumentException( 'The managed package credentials are invalid.' );
			}
			$grouped[ $key ]['record']     = $record;
			$grouped[ $key ]['packages'] ??= array();
			$grouped[ $key ]['lookup']     = $lookup || ( $grouped[ $key ]['lookup'] ?? false );
			if ( null !== $package ) {
				$grouped[ $key ]['packages'][] = $package;
			}
		}
		if ( array_diff_key( $selected, $matched ) ) {
			throw new InvalidArgumentException( 'The managed package credential selection is invalid.' );
		}

		return array_values(
			array_map(
				static fn( array $entry ): BlueprintCredential => new BlueprintCredential(
					$entry['record']['provider'],
					$entry['record']['label'],
					$entry['record']['kind'],
					$entry['record']['configuration'],
					$entry['record']['secret'],
					$entry['packages'],
					$entry['lookup']
				),
				$grouped
			)
		);
	}
}
