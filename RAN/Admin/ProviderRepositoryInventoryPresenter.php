<?php
/**
 * Projects managed repository inventory, webhook readiness, retention, and identity conflicts for a provider.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use Throwable;

/**
 * Read-only presenter for provider repository groupings, package branch/webhook readiness, and identity conflicts.
 *
 * @internal Owned by ProviderSettingsPresenter; performs no mutations or remote requests.
 */
final readonly class ProviderRepositoryInventoryPresenter {
	private const int MAX_REPOSITORY_PACKAGE_SUMMARIES = 20;

	public function __construct(
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null,
		private ?WebhookReadiness $webhook_assistance = null
	) {}

	/** @return array<string, mixed>|null */
	public function webhook_assistance_readiness( string $provider_code, RepositoryProvider $provider ): ?array {
		if ( null === $this->webhook_assistance || ! $provider instanceof WebhookNormalizer ) {
			return null;
		}

		try {
			$endpoint = rest_url( 'ran-booster/v1/webhooks/' . rawurlencode( $provider_code ) );

			return $this->webhook_assistance->evaluate( $provider_code, $endpoint );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Build display-only branch readiness for one managed package.
	 *
	 * @return array{
	 *     provider_code: string,
	 *     retained: bool,
	 *     site: array{status: string, reason_codes: list<string>, callback_url: string},
	 *     repository: array<string, mixed>|null,
	 *     webhook_settings_url: string,
	 *     identity_conflicts?: list<array{display_name: string, settings_url: string}>
	 * }|null
	 */
	public function build_package_branch_readiness( Package $package ): ?array {
		if ( ! in_array( $package->get_source(), array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ), true ) || null === $this->webhook_assistance ) {
			return null;
		}

		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		if ( '' === $provider_code ) {
			return null;
		}

		try {
			$provider = $this->providers->get( $provider_code );
			if ( ! $provider instanceof WebhookNormalizer ) {
				return null;
			}
			$readiness = $this->webhook_assistance_readiness( $provider_code, $provider );
			if ( null === $readiness ) {
				return null;
			}
			if ( PackageSource::RELEASE_ASSET === $package->get_source() ) {
				$retention = $this->build_package_webhook_retention( $package );
				if ( null === $retention ) {
					return null;
				}
				$repo_key           = WebhookReadiness::repository_key( (string) $package->get_repository() );
				$has_conflict       = '' !== $repo_key && in_array( $repo_key, $readiness['conflicting_repository_keys'] ?? array(), true );
				$identity_conflicts = $has_conflict ? $this->identity_conflict_packages( $provider_code, $package ) : array();

				return array(
					'provider_code'        => $provider_code,
					'retained'             => true,
					'site'                 => $readiness['site'],
					'repository'           => array(
						'repository_id'         => $has_conflict ? null : $retention['repository_id'],
						'repository'            => $retention['repository'],
						'reason_codes'          => $has_conflict ? array( 'repository_identity_conflict' ) : array(),
						'local_secret_coverage' => $retention['local_secret_coverage'],
					),
					'webhook_settings_url' => $retention['provider_webhooks_url'],
					'identity_conflicts'   => $identity_conflicts,
				);
			}

			$repository_id = $package->get_provider_repository_id();
			$repository    = WebhookReadiness::repository_key( (string) $package->get_repository() );
			$match         = null;
			foreach ( $readiness['repositories'] as $candidate ) {
				if ( ! is_array( $candidate ) ) {
					continue;
				}
				$candidate_id = $candidate['repository_id'] ?? null;
				if ( is_string( $repository_id ) && '' !== $repository_id && $repository_id === $candidate_id ) {
					$match = $candidate;
					break;
				}
				if ( WebhookReadiness::repository_key( (string) ( $candidate['repository'] ?? '' ) ) === $repository ) {
					$match = $candidate;
				}
			}

			$package_credential_id = $this->effective_package_credential_id( $provider_code, $package );

			return array(
				'provider_code'        => $provider_code,
				'retained'             => false,
				'site'                 => $readiness['site'],
				'repository'           => $match,
				'webhook_settings_url' => (string) ( $this->repository_webhook_settings_url(
					$provider,
					(string) $package->get_repository(),
					(string) ( $repository_id ?? '' ),
					$package_credential_id
				) ?? '' ),
				'identity_conflicts'   => $this->identity_conflict_packages( $provider_code, $package ),
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Whether another managed package on the same provider disagrees with this package's saved repository identity.
	 */
	public function has_repository_identity_conflict( Package $package ): bool {
		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		if ( '' === $provider_code ) {
			return false;
		}

		try {
			return array() !== $this->identity_conflict_packages( $provider_code, $package );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Build display-only evidence for webhook setup retained by a release package.
	 *
	 * @return array{
	 *   available: bool,
	 *   provider_code: string,
	 *   repository_id: string,
	 *   repository: string,
	 *   local_secret_coverage: string,
	 *   provider_webhooks_url: string
	 * }|null
	 */
	public function build_package_webhook_retention( Package $package ): ?array {
		if ( PackageSource::RELEASE_ASSET !== $package->get_source() ) {
			return null;
		}

		$provider_code = (string) ( $package->get_provider_code() ?? '' );
		$repository_id = AdminRoutes::repository_id( $package->get_provider_repository_id() );
		$repository    = trim( (string) $package->get_repository() );
		if ( '' === $provider_code || '' === $repository_id || '' === $repository ) {
			return null;
		}

		$provider_webhooks_url = '';
		$package_credential_id = $this->effective_package_credential_id( $provider_code, $package );
		try {
			$provider              = $this->providers->get( $provider_code );
			$provider_webhooks_url = (string) ( $this->repository_webhook_settings_url(
				$provider,
				$repository,
				$repository_id,
				$package_credential_id
			) ?? '' );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Retained local evidence remains useful while a provider is unavailable.
		} catch ( Throwable ) {
			// The retained local evidence remains useful while a provider is unavailable.
		}

		try {
			$profiles  = $this->secrets->webhook_profiles( $provider_code );
			$coverage  = WebhookReadiness::local_secret_coverage( $repository, $repository_id, $profiles );
			$available = true;
		} catch ( Throwable ) {
			$coverage  = 'unknown';
			$available = false;
		}

		return array(
			'available'             => $available,
			'provider_code'         => $provider_code,
			'repository_id'         => $repository_id,
			'repository'            => $repository,
			'local_secret_coverage' => $coverage,
			'provider_webhooks_url' => $provider_webhooks_url,
		);
	}

	/**
	 * Fetch one provider's managed plugins and themes once for reuse across inventory projections.
	 *
	 * @return list<array{package: Package, type: 'plugin'|'theme'}>|null Null when repositories are unconfigured or unreadable.
	 */
	public function try_provider_packages( string $provider ): ?array {
		if ( null === $this->plugins || null === $this->themes ) {
			return null;
		}

		try {
			return $this->provider_packages( $provider );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * List repository targets already managed by Booster without mutating package rows.
	 *
	 * @param list<array{package: Package, type: 'plugin'|'theme'}>|null $packages Optional preloaded provider packages.
	 * @return array{available: bool, owners: list<string>, repositories: list<array<string, mixed>&array{target: string, repository_id: string, package_count: int, package_references: list<string>}>}
	 */
	public function managed_repositories( string $provider, RepositoryProvider $repository_provider, bool $branch_only, ?array $packages = null ): array {
		if ( null === $packages ) {
			$packages = $this->try_provider_packages( $provider );
		}
		if ( null === $packages ) {
			return array(
				'available'    => false,
				'owners'       => array(),
				'repositories' => array(),
			);
		}

		$owners         = array();
		$repositories   = array();
		$row_cred_lists = array();
		$conflicts      = WebhookReadiness::identity_conflicts( array_column( $packages, 'package' ) );
		foreach ( $packages as $index => $entry ) {
			$package = $entry['package'];
			$source  = $package->get_source();
			if ( $branch_only && PackageSource::BRANCH !== $source ) {
				continue;
			}

			$target        = trim( (string) $package->get_repository() );
			$repository_id = AdminRoutes::repository_id( $package->get_provider_repository_id() );
			if ( '' === $target ) {
				continue;
			}
			$identity_conflict = isset( $conflicts[ $index ] );

			// Provider IDs, not mutable locators or package source, are the live-row
			// authority. An absent ID stays visible for review but is never operable.
			$key   = '' === $repository_id
				? 'historical:' . hash( 'sha256', WebhookReadiness::repository_key( $target ) . '|' . $source->value )
				: $repository_id;
			$parts = explode( '/', trim( $target, '/' ), 2 );
			if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) ) {
				$owners[ strtolower( $parts[0] ) ] = $parts[0];
			}
			$package_credential_id = $this->effective_package_credential_id( $provider, $package );
			if ( null !== $package_credential_id ) {
				$row_cred_lists[ $key ][ $package_credential_id ] = true;
			}
			if ( ! isset( $repositories[ $key ] ) ) {
				$repositories[ $key ] = array(
					'target'                        => $target,
					'repository_id'                 => $repository_id,
					'sources'                       => array( $source->value => true ),
					'historical'                    => '' === $repository_id || $identity_conflict,
					'identity_conflict'             => $identity_conflict,
					'package_count'                 => 0,
					'automatic_count'               => 0,
					'has_automatic_branch_consumer' => false,
					'package_references'            => array(),
					'branch_package_references'     => array(),
					'package_summaries'             => array(),
					'identity_packages'             => array(),
					'deployment_policies'           => array(
						'automatic' => 0,
						'manual'    => 0,
						'disabled'  => 0,
					),
					'repository_url'                => null,
					'webhook_settings_url'          => null,
				);
			}
			if ( $identity_conflict ) {
				$repositories[ $key ]['historical']           = true;
				$repositories[ $key ]['identity_conflict']    = true;
				$repositories[ $key ]['repository_url']       = null;
				$repositories[ $key ]['webhook_settings_url'] = null;
			}

			$repositories[ $key ]['sources'][ $source->value ] = true;
			++$repositories[ $key ]['package_count'];
			$repositories[ $key ]['package_references'][] = (string) $package->get_identifier();
			if ( PackageSource::BRANCH === $source ) {
				$repositories[ $key ]['branch_package_references'][] = (string) $package->get_identifier();
				if ( 'automatic' === $package->get_deployment_policy()->value ) {
					$repositories[ $key ]['has_automatic_branch_consumer'] = true;
				}
			}
			if ( self::MAX_REPOSITORY_PACKAGE_SUMMARIES > count( $repositories[ $key ]['package_summaries'] ) ) {
				$repositories[ $key ]['package_summaries'][] = $this->package_summary( $package, $source, $entry['type'] );
			}
			// A review-only row links every package behind its identity problem, including those in other rows.
			if ( '' === $repository_id || $identity_conflict ) {
				foreach ( array_merge( array( $index ), $conflicts[ $index ] ?? array() ) as $affected ) {
					$repositories[ $key ]['identity_packages'][ $packages[ $affected ]['type'] . ':' . $packages[ $affected ]['package']->get_identifier() ] = $affected;
				}
			}
			$policy = $package->get_deployment_policy()->value;
			++$repositories[ $key ]['deployment_policies'][ $policy ];
			if ( 'automatic' === $policy ) {
				++$repositories[ $key ]['automatic_count'];
			}
		}

		foreach ( $repositories as $key => &$repository ) {
			if ( ! $repository['identity_conflict'] ) {
				$row_creds                    = array_keys( $row_cred_lists[ $key ] ?? array() );
				$row_credential_id            = 1 === count( $row_creds ) ? (string) $row_creds[0] : null;
				$repository['repository_url'] = $this->repository_url(
					$repository_provider,
					$repository['target'],
					$repository['repository_id'],
					$row_credential_id
				);
				if ( isset( $repository['sources'][ PackageSource::BRANCH->value ] ) ) {
					$repository['webhook_settings_url'] = $this->repository_webhook_settings_url(
						$repository_provider,
						$repository['target'],
						$repository['repository_id'],
						$row_credential_id
					);
				}
			}
			sort( $repository['package_references'], SORT_STRING );
			sort( $repository['branch_package_references'], SORT_STRING );
			usort( $repository['package_summaries'], static fn ( array $left, array $right ): int => strcmp( $left['identifier'], $right['identifier'] ) );
			$repository['package_summaries_omitted'] = max( 0, $repository['package_count'] - count( $repository['package_summaries'] ) );
			ksort( $repository['identity_packages'], SORT_STRING );
			$repository['identity_packages_omitted'] = max( 0, count( $repository['identity_packages'] ) - self::MAX_REPOSITORY_PACKAGE_SUMMARIES );
			$repository['identity_packages']         = array_map(
				fn ( int $affected ): array => $this->package_summary( $packages[ $affected ]['package'], $packages[ $affected ]['package']->get_source(), $packages[ $affected ]['type'] ),
				array_values( array_slice( $repository['identity_packages'], 0, self::MAX_REPOSITORY_PACKAGE_SUMMARIES ) )
			);
			$source_keys                             = array_keys( $repository['sources'] );
			sort( $source_keys, SORT_STRING );
			$repository['source'] = 2 === count( $source_keys ) ? 'mixed' : ( $source_keys[0] ?? PackageSource::BRANCH->value );
			unset( $repository['sources'] );
		}
		unset( $repository );

		ksort( $repositories, SORT_NATURAL | SORT_FLAG_CASE );
		ksort( $owners, SORT_NATURAL | SORT_FLAG_CASE );

		return array(
			'available'    => true,
			'owners'       => array_values( $owners ),
			'repositories' => array_values( $repositories ),
		);
	}

	/**
	 * The packages that disagree with this one about its repository's identity.
	 *
	 * @return list<array{display_name: string, settings_url: string}>
	 */
	public function identity_conflict_packages( string $provider, Package $package ): array {
		$packages = $this->provider_packages( $provider );
		$self     = null;
		foreach ( $packages as $index => $entry ) {
			if ( $entry['package']->get_identifier() === $package->get_identifier() && ( $entry['package'] instanceof Theme ) === ( $package instanceof Theme ) ) {
				$self = $index;
			}
		}
		$others = null === $self ? array() : WebhookReadiness::identity_conflicts( array_column( $packages, 'package' ) )[ $self ] ?? array();

		return array_map(
			fn ( int $other ): array => array_intersect_key(
				$this->package_summary( $packages[ $other ]['package'], $packages[ $other ]['package']->get_source(), $packages[ $other ]['type'] ),
				array_flip( array( 'display_name', 'settings_url' ) )
			),
			array_slice( $others, 0, self::MAX_REPOSITORY_PACKAGE_SUMMARIES )
		);
	}

	/**
	 * Build a display-name lookup map for a provider's managed packages.
	 *
	 * @param list<array{package: Package, type: 'plugin'|'theme'}>|null $packages Optional preloaded provider packages.
	 * @return array<string, string>
	 */
	public function package_display_names( string $provider, ?array $packages = null ): array {
		$names = array();
		try {
			$entries = $packages ?? $this->provider_packages( $provider );
			foreach ( $entries as $entry ) {
				$package    = $entry['package'];
				$identifier = (string) $package->get_identifier();
				$name       = trim( $package->get_display_name() );
				if ( '' !== $identifier && '' !== $name ) {
					$names[ $entry['type'] . "\0" . $identifier ] = $name;
				}
			}
		} catch ( Throwable ) {
			return array();
		}

		return $names;
	}

	/**
	 * Attach retained local webhook coverage evidence to Releases-only repository rows.
	 *
	 * @param array<string, mixed> $provider_repositories
	 * @param array<string, mixed> $branch_repositories
	 * @return array<string, mixed>
	 */
	public function with_retained_webhook_evidence(
		array $provider_repositories,
		array $branch_repositories,
		string $provider_code
	): array {
		try {
			$profiles           = $this->secrets->webhook_profiles( $provider_code );
			$evidence_available = true;
		} catch ( Throwable ) {
			$profiles           = array();
			$evidence_available = false;
		}

		$branches = is_array( $branch_repositories['repositories'] ?? null )
			? $branch_repositories['repositories']
			: array();
		if ( ! is_array( $provider_repositories['repositories'] ?? null ) ) {
			return $provider_repositories;
		}
		foreach ( $provider_repositories['repositories'] as &$repository ) {
			if ( ! is_array( $repository ) || PackageSource::RELEASE_ASSET->value !== ( $repository['source'] ?? null ) ) {
				continue;
			}

			$locator       = (string) ( $repository['target'] ?? '' );
			$repository_id = (string) ( $repository['repository_id'] ?? '' );
			$references    = array();
			foreach ( $branches as $branch ) {
				if ( ! is_array( $branch ) ) {
					continue;
				}
				$branch_id      = (string) ( $branch['repository_id'] ?? '' );
				$branch_locator = (string) ( $branch['target'] ?? '' );
				if ( ( '' !== $repository_id && '' !== $branch_id && hash_equals( $repository_id, $branch_id ) )
					|| WebhookReadiness::repository_key( $locator ) === WebhookReadiness::repository_key( $branch_locator )
				) {
					$references = array_merge(
						$references,
						array_values( array_filter( $branch['package_references'] ?? array(), 'is_string' ) )
					);
				}
			}
			$references = array_values( array_unique( $references ) );
			sort( $references, SORT_STRING );

			$repository['retained_webhook'] = array(
				'evidence_available'        => $evidence_available,
				'local_secret_coverage'     => $evidence_available
					? WebhookReadiness::local_secret_coverage( $locator, '' !== $repository_id ? $repository_id : null, $profiles )
					: 'unknown',
				'branch_evidence_available' => ! empty( $branch_repositories['available'] ),
				'branch_package_references' => $references,
			);
		}
		unset( $repository );

		return $provider_repositories;
	}

	/**
	 * Enrich one credential-usage package row with its resolved display name and edit link.
	 *
	 * @param array{type: string, identifier: string, installed: bool} $package Managed package identity.
	 * @param array<string, string>                                    $display_names Known display names keyed by "type\0identifier".
	 * @return array{type: string, identifier: string, display_name: string, installed: bool, edit_url: ?string}
	 */
	public function package_usage_link( array $package, array $display_names = array() ): array {
		$key  = $package['type'] . "\0" . $package['identifier'];
		$name = trim( $display_names[ $key ] ?? '' );

		return $package + array(
			'display_name' => '' !== $name ? $name : $package['identifier'],
			'edit_url'     => $package['installed'] && $this->can_open_package( $package['type'] )
				? $this->package_edit_url( $package['type'], $package['identifier'] )
				: null,
		);
	}

	/**
	 * One provider's managed plugins and themes.
	 *
	 * @return list<array{package: Package, type: 'plugin'|'theme'}>
	 */
	private function provider_packages( string $provider ): array {
		$packages = array();
		foreach ( array(
			'plugin' => $this->plugins?->all_deployment_plugins() ?? array(),
			'theme'  => $this->themes?->all_deployment_themes() ?? array(),
		) as $type => $typed ) {
			foreach ( $typed as $package ) {
				if ( $package->get_provider_code() === $provider ) {
					$packages[] = array(
						'package' => $package,
						'type'    => $type,
					);
				}
			}
		}

		return $packages;
	}

	/** @return array{type:string,identifier:string,display_name:string,settings_url:string,source:string,source_revision:int,branch:string,subdirectory:string,deployment_policy:string} */
	public function package_summary( Package $package, PackageSource $source, string $type ): array {
		$identifier = (string) $package->get_identifier();

		return array(
			'type'              => $type,
			'identifier'        => $identifier,
			'display_name'      => $package->get_display_name(),
			'settings_url'      => $this->can_open_package( $type ) ? $this->package_edit_url( $type, $identifier ) : '',
			'source'            => $source->value,
			'source_revision'   => $package->get_source_revision(),
			'branch'            => (string) $package->get_branch(),
			'subdirectory'      => (string) $package->get_subdirectory(),
			'deployment_policy' => $package->get_deployment_policy()->value,
		);
	}

	private function package_edit_url( string $type, string $identifier ): string {
		$page = 'theme' === $type ? 'ran-booster-themes' : 'ran-booster-plugins';

		return ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) )
			. '?page=' . $page . '&package=' . rawurlencode( $identifier );
	}

	private function can_open_package( string $type ): bool {
		return current_user_can( 'manage_options' )
			&& current_user_can( 'theme' === $type ? 'update_themes' : 'update_plugins' );
	}

	private function repository_url(
		RepositoryProvider $provider,
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string {
		return $this->providers->resolve_repository_web_url(
			$provider->get_metadata()->code,
			$locator,
			$provider_repository_id,
			$credential_id
		);
	}

	private function effective_package_credential_id( string $provider_code, Package $package ): ?string {
		$credential_id = trim( $package->get_credential_id() );
		if ( '' !== $credential_id ) {
			return $credential_id;
		}
		if ( ! $package->is_private() ) {
			return null;
		}
		try {
			$profiles = $this->secrets->credential_profiles( $provider_code );
			if ( isset( $profiles[ SecretsFile::CONSTANT_PROFILE ] ) && true === ( $profiles[ SecretsFile::CONSTANT_PROFILE ]['configured'] ?? false ) ) {
				return SecretsFile::CONSTANT_PROFILE;
			}
			$configured = array();
			foreach ( $profiles as $id => $profile ) {
				if ( is_array( $profile ) && true === ( $profile['configured'] ?? false ) ) {
					$profile_id = is_string( $profile['id'] ?? null ) && '' !== trim( $profile['id'] )
						? trim( $profile['id'] )
						: ( is_string( $id ) ? trim( $id ) : '' );
					if ( '' !== $profile_id ) {
						$configured[] = $profile_id;
					}
				}
			}
			if ( 1 === count( $configured ) ) {
				return $configured[0];
			}
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fallback to null leaves unresolvable private hosts omitted rather than failing inventory display.
		} catch ( Throwable ) {
			// Unavailable secret storage leaves default credential unresolved.
		}

		return null;
	}

	private function repository_webhook_settings_url(
		RepositoryProvider $provider,
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string {
		return $this->providers->resolve_repository_webhook_settings_url(
			$provider->get_metadata()->code,
			$locator,
			$provider_repository_id,
			$credential_id
		);
	}
}
