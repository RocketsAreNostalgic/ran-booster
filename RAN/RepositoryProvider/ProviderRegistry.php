<?php
/**
 * Request-local repository provider registry, claim isolation, and policy publication.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use LogicException;
use RAN\Logging\BoosterLogger;
use RAN\PackageArtifactLimit;
use RAN\Provider\ProviderCapability as ProviderCapabilityContract;
use RAN\RepositoryProvider\Admin\ProviderNavigationOrderer;

/**
 * One-request registry for repository providers, their secret policies, and conflict isolation.
 *
 * Host-owned registries defer non-`gh` credential-store claims and `gh` superseding until
 * seal() so conflicting claimants invoke zero factories and receive zero credential stores.
 */
final class ProviderRegistry {
	public const int API_VERSION                  = 17;
	public const string GITHUB_BUNDLED            = 'bundled';
	public const string GITHUB_SUPERSEDE_FAILED   = 'supersede_failed';
	public const string GITHUB_SUPERSEDE_CONFLICT = 'supersede_conflict';
	public const string PROVIDER_CONFLICT         = 'provider_conflict';

	/**
	 * @var array<string, RepositoryProvider>
	 */
	private array $providers = array();

	/**
	 * @var array<string, ProviderMetadata>
	 */
	private array $provider_metadata       = array();
	private bool $sealed                   = false;
	private bool $registration_in_progress = false;
	private ?object $seal_guard            = null;
	private ProviderSecretPolicyCatalog $secret_policies;
	private ?\Closure $credential_store_factory;
	private ?\Closure $delivery_evidence_reader_factory;
	private ProviderRegistrationContext $registration_context;
	/** @var \Closure(ProviderCode): \RAN\Activity\ActivityReporter|null */
	private ?\Closure $activity_reporter_factory;
	private ?\Closure $bundled_github_factory;
	private bool $github_registering = false;
	private ?string $github_supplier = null;
	/** @var list<array{plugin: ?string, factory: ?\Closure}> */
	private array $github_claims = array();
	/** @var array<string, list<string>> */
	private array $provider_claimants = array();
	/** @var array<string, string> */
	private array $verified_wp_plugin_suppliers = array();
	/** @var array<string, true> */
	private array $conflicted_providers = array();
	/** @var array<string, list<array{plugin: ?string, factory: \Closure}>> */
	private array $pending_provider_claims = array();

	/**
	 * @param iterable<RepositoryProvider> $providers Initial providers.
	 * @param callable(ProviderCode): \RAN\Activity\ActivityReporter|null $activity_reporter_factory Bound optional reporting service.
	 * @param callable|null $bundled_github_factory Deferred host factory; never supplied through the public action.
	 */
	public function __construct(
		iterable $providers = array(),
		?ProviderSecretPolicyCatalog $secret_policies = null,
		?callable $credential_store_factory = null,
		?callable $delivery_evidence_reader_factory = null,
		?ProviderRegistrationContext $registration_context = null,
		?callable $activity_reporter_factory = null,
		?callable $bundled_github_factory = null
	) {
		$this->bundled_github_factory           = null === $bundled_github_factory ? null : \Closure::fromCallable( $bundled_github_factory );
		$this->activity_reporter_factory        = null === $activity_reporter_factory ? null : \Closure::fromCallable( $activity_reporter_factory );
		$this->secret_policies                  = $secret_policies ?? new ProviderSecretPolicyCatalog();
		$this->credential_store_factory         = null === $credential_store_factory
			? null
			: \Closure::fromCallable( $credential_store_factory );
		$this->delivery_evidence_reader_factory = null === $delivery_evidence_reader_factory
			? null
			: \Closure::fromCallable( $delivery_evidence_reader_factory );
		$this->registration_context             = $registration_context ?? new ProviderRegistrationContext(
			static fn (): int => PackageArtifactLimit::resolve()
		);

		foreach ( $providers as $provider ) {
			$this->register( $provider );
		}
	}

	/** Return a reporter bound to an accepted registration, including after sealing. */
	public function activity_reporter( ProviderCode|string $code ): \RAN\Activity\ActivityReporter {
		$this->assert_not_registering();
		$code = $this->normalize_code( $code );
		$this->get( $code );
		if ( null !== $this->activity_reporter_factory ) {
			return ( $this->activity_reporter_factory )( $code );
		}
		return new \RAN\Activity\BoundActivityReporter( new \RAN\Activity\ActivityStore(), (string) $code, static fn (): ?array => null );
	}

	/**
	 * Register a credential-bearing provider with a read-only store restricted
	 * to the requested provider code.
	 *
	 * The factory must construct its aggregate locally without network or other
	 * side effects. Registration remains atomic after the aggregate is returned.
	 *
	 * Provider API 17 factories must declare a non-variadic, by-value third
	 * parameter typed exactly ProviderRegistrationContext. The registry validates
	 * that callable contract before invoking the factory.
	 *
	 * @param callable $factory Provider factory.
	 * @throws LogicException When registration is closed, re-entrant, or targets `gh` outside Core.
	 * @throws InvalidProviderCode When the provider code is invalid.
	 * @throws InvalidProviderPolicy When the factory contract or provider policy is invalid.
	 */
	public function register_with_credential_store( ProviderCode|string $code, callable $factory ): void {
		if ( null !== $this->bundled_github_factory && ! $this->github_registering ) {
			$this->assert_not_registering();
			$this->assert_not_sealed();
			$code = $this->normalize_code( $code );
			if ( 'gh' === $code->value ) {
				throw new LogicException( 'GitHub is registered by Core.' );
			}
			$this->record_deferred_provider_claim( $code, \Closure::fromCallable( $factory ) );
			return;
		}

		$this->materialize_with_credential_store( $this->normalize_code( $code ), $factory );
	}

	private function materialize_with_credential_store( ProviderCode $code, callable $factory, ?string $claimant = null ): void {
		$this->begin_registration();

		try {
			$closure           = \Closure::fromCallable( $factory );
			$resolved_claimant = $claimant ?? self::claimant( $closure );
			if ( ! $this->can_register_code( $code, $resolved_claimant ) ) {
				return;
			}

			$this->assert_provider_factory_signature( $factory );

			if ( null === $this->credential_store_factory ) {
				throw InvalidProviderPolicy::credential_store_unavailable();
			}
			if ( null === $this->delivery_evidence_reader_factory ) {
				throw InvalidProviderPolicy::delivery_evidence_reader_unavailable();
			}

			try {
				$credentials = ( $this->credential_store_factory )( $code );
			} catch ( \Throwable $exception ) {
				BoosterLogger::log_exception( 'provider registration credential store factory failed', $exception, array( 'step' => 'provider_credential_store_factory' ) );
				throw InvalidProviderPolicy::invalid_credential_store_factory();
			}

			if ( ! $credentials instanceof ProviderCredentialStore ) {
				throw InvalidProviderPolicy::invalid_credential_store_factory();
			}
			try {
				$delivery_evidence = ( $this->delivery_evidence_reader_factory )( $code );
			} catch ( \Throwable $exception ) {
				BoosterLogger::log_exception( 'provider registration delivery evidence factory failed', $exception, array( 'step' => 'provider_delivery_evidence_factory' ) );
				throw InvalidProviderPolicy::invalid_delivery_evidence_reader_factory();
			}

			if ( ! $delivery_evidence instanceof AuthenticatedWebhookDeliveryEvidenceReader ) {
				throw InvalidProviderPolicy::invalid_delivery_evidence_reader_factory();
			}

			try {
				$provider = $factory( $credentials, $delivery_evidence, $this->registration_context );
			} catch ( \Throwable $exception ) {
				BoosterLogger::log_exception(
					'provider registration provider factory failed',
					$exception,
					array(
						'step'            => 'provider_factory',
						'provider'        => $code->value,
						'provider_source' => $this->github_registering && self::GITHUB_BUNDLED === $this->github_supplier ? 'bundled' : 'addon',
					)
				);
				throw InvalidProviderPolicy::invalid_provider_factory( true );
			}

			if ( ! $provider instanceof RepositoryProvider ) {
				throw InvalidProviderPolicy::invalid_provider_factory();
			}

			if ( $this->github_registering
				&& self::GITHUB_BUNDLED !== $this->github_supplier
				&& self::uses_bundled_github_namespace( $provider::class ) ) {
				throw InvalidProviderPolicy::mismatched_factory_provider();
			}

			$metadata = $this->read_metadata( $provider );

			if ( $code->value !== $metadata->code->value
				|| ( $this->github_registering && self::GITHUB_BUNDLED !== $this->github_supplier && 'https://github.com/' !== $metadata->repository_url_base ) ) {
				throw InvalidProviderPolicy::mismatched_factory_provider();
			}

			$this->register_provider( $provider, $metadata, $resolved_claimant, self::claimant( $closure, self::wp_plugin_dir_roots() ) );
		} finally {
			$this->registration_in_progress = false;
		}
	}

	public function register( RepositoryProvider $provider ): void {
		$this->begin_registration();

		try {
			$this->assert_not_sealed();
			$this->register_provider(
				$provider,
				$this->read_metadata( $provider ),
				self::claimant_from_object( $provider ),
				self::claimant_from_object( $provider, self::wp_plugin_dir_roots() )
			);
		} finally {
			$this->registration_in_progress = false;
		}
	}

	private function register_provider( RepositoryProvider $provider, ProviderMetadata $metadata, ?string $claimant = null, ?string $wp_plugin_claimant = null ): void {
		$code = $metadata->code;
		if ( ! $this->can_register_code( $code, $claimant ?? self::claimant_from_object( $provider ) ) ) {
			return;
		}

		try {
			$provider->get_provider_diagnostics();
		} catch ( \Throwable $exception ) {
			BoosterLogger::log_exception( 'provider registration diagnostics unavailable', $exception, array( 'step' => 'provider_diagnostics' ) );
			throw new LogicException( 'Repository provider diagnostics could not be supplied.' );
		}

		$admin             = $metadata->admin;
		$credential_policy = null;
		$webhook_policy    = null;
		if ( null !== $admin && array() !== $admin->credential_kinds && ! $provider instanceof ProviderCredentialPolicySupplier ) {
			throw InvalidProviderPolicy::missing_credential_policy();
		}
		if ( null !== $admin && array() !== $admin->webhook_scopes && ! $provider instanceof WebhookNormalizer ) {
			throw InvalidProviderPolicy::missing_webhook_policy();
		}

		if ( $provider instanceof ProviderCredentialPolicySupplier ) {
			try {
				$credential_policy = $provider->get_credential_policy();
			} catch ( \Throwable $exception ) {
				BoosterLogger::log_exception( 'provider registration credential policy unavailable', $exception, array( 'step' => 'provider_credential_policy' ) );
				throw InvalidProviderPolicy::unavailable_credential_policy();
			}
		}

		if ( $provider instanceof WebhookNormalizer ) {
			try {
				$webhook_policy = $provider->get_webhook_policy();
			} catch ( \Throwable $exception ) {
				BoosterLogger::log_exception( 'provider registration webhook policy unavailable', $exception, array( 'step' => 'provider_webhook_policy' ) );
				throw InvalidProviderPolicy::unavailable_webhook_policy();
			}
		}

		$host_determining_fields = array();
		if ( null !== $admin ) {
			foreach ( $admin->credential_kinds as $kind ) {
				$keys = array();
				foreach ( $kind->fields as $field ) {
					if ( $field->host_determining ) {
						$keys[] = $field->key;
					}
				}
				$host_determining_fields[ $kind->code ] = $keys;
			}
		}

		// Policy registration performs every provider callback before publishing
		// its validated record. No registry state changes before it succeeds.
		$this->secret_policies->register(
			$code,
			$credential_policy,
			$webhook_policy,
			$host_determining_fields
		);

		$this->providers[ $code->value ]         = $provider;
		$this->provider_metadata[ $code->value ] = $metadata;
		if ( 'gh' !== $code->value ) {
			$initial_claimant = $claimant ?? self::claimant_from_object( $provider );
			if ( null !== $initial_claimant ) {
				$this->provider_claimants[ $code->value ] = array( $initial_claimant );
			}
			$provider_wp_plugin = self::claimant_from_object( $provider, self::wp_plugin_dir_roots() );
			if ( null !== $wp_plugin_claimant && $wp_plugin_claimant === $provider_wp_plugin ) {
				$this->verified_wp_plugin_suppliers[ $code->value ] = $provider_wp_plugin;
			}
		}
	}

	/**
	 * Issue a one-request guard that prevents external registration listeners from
	 * sealing this registry prematurely. Returns a closure that releases the guard
	 * so Core can seal after `ran_booster_register_providers` finishes.
	 *
	 * @return \Closure(): void
	 * @throws LogicException When registration is in progress, sealed, or already guarded.
	 */
	public function guard_registration_seal(): \Closure {
		$this->assert_not_registering();
		$this->assert_not_sealed();
		if ( null !== $this->seal_guard ) {
			throw new LogicException( 'Repository provider seal guard is already active.' );
		}
		$guard            = new \stdClass();
		$this->seal_guard = $guard;

		return function () use ( $guard ): void {
			if ( $this->seal_guard === $guard ) {
				$this->seal_guard = null;
			}
		};
	}

	/**
	 * Finalise provider claims and close the registry for the remainder of the request.
	 *
	 * Refuses (leaves the registry unsealed) while a registration guard from guard_registration_seal() is held.
	 */
	public function seal(): void {
		$this->assert_not_registering();
		if ( null !== $this->seal_guard ) {
			BoosterLogger::log(
				'Repository provider premature seal refused.',
				array(
					'step'         => 'provider_registration',
					'outcome_code' => 'premature_seal_refused',
				)
			);
			return;
		}
		if ( $this->sealed ) {
			return;
		}
		try {
			$this->resolve_pending_provider_claims();
			$this->finalize_provider_conflicts();
			$this->register_github();
		} finally {
			$this->sealed = true;
		}
	}

	/**
	 * Claim the `gh` code for this request with a Provider API 17 factory, from a
	 * `ran_booster_register_providers` callback. Core registers it at seal(), in
	 * place of the bundled module. A claim is never replaced by the bundled module:
	 * if its factory fails, or a second plugin also claims `gh`, GitHub is
	 * unavailable for the request. The supplier is the plugin that defines the factory.
	 */
	public function supersede_github( callable $factory ): void {
		$this->assert_not_registering();
		$this->assert_not_sealed();
		$factory = \Closure::fromCallable( $factory );
		$plugin  = self::claimant( $factory );
		try {
			$this->assert_provider_factory_signature( $factory );
		} catch ( InvalidProviderPolicy ) {
			$factory = null;
		}
		$this->github_claims[] = array(
			'plugin'  => $plugin,
			'factory' => $factory,
		);
	}

	/**
	 * The directory name of the plugin that defines the factory, or null outside the allowed plugin directories.
	 *
	 * @param list<string>|null $roots Explicit plugin root directories, or null to inspect WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, and plugin_basename().
	 */
	private static function claimant( \Closure $factory, ?array $roots = null ): ?string {
		$reflection = new \ReflectionFunction( $factory );
		$plugin     = self::plugin_from_file( $reflection->getFileName(), $roots );
		if ( null !== $plugin ) {
			return $plugin;
		}
		$bound = $reflection->getClosureThis();
		if ( is_object( $bound ) ) {
			$plugin = self::claimant_from_object( $bound, $roots );
			if ( null !== $plugin ) {
				return $plugin;
			}
		}
		$scope = $reflection->getClosureScopeClass();
		return null === $scope ? null : self::plugin_from_file( $scope->getFileName(), $roots );
	}

	/** @param list<string>|null $roots */
	private static function claimant_from_object( object $subject, ?array $roots = null ): ?string {
		return self::plugin_from_file( ( new \ReflectionObject( $subject ) )->getFileName(), $roots );
	}

	/** @param list<string>|null $roots */
	private static function plugin_from_file( string|false $file, ?array $roots = null ): ?string {
		if ( ! is_string( $file ) || '' === $file ) {
			return null;
		}
		$normalized = self::normalize_path( $file );
		$real_file  = realpath( $file );
		$real_file  = is_string( $real_file ) ? self::normalize_path( $real_file ) : $normalized;

		$wp_match = self::match_wp_plugin_paths( $normalized, $real_file, $roots );
		if ( null !== $wp_match['plugin'] ) {
			return $wp_match['plugin'];
		}
		if ( null === $roots && ! $wp_match['prefix_bleed'] && function_exists( 'plugin_basename' ) ) {
			// Outside the plugin directories, plugin_basename() only normalises and trims the path.
			$relative = plugin_basename( $file );
			if ( trim( $normalized, '/' ) !== $relative ) {
				return self::validated_plugin_directory( strstr( $relative, '/', true ) );
			}
		}
		foreach ( $roots ?? self::plugin_roots() as $root ) {
			$plugin = self::plugin_from_root( $real_file, $root );
			if ( null !== $plugin ) {
				return $plugin;
			}
		}
		return null;
	}

	/**
	 * Match WordPress's $wp_plugin_paths map with a strict directory boundary so sibling directories cannot bleed across.
	 *
	 * @param list<string>|null $roots
	 * @return array{plugin: ?string, prefix_bleed: bool}
	 */
	private static function match_wp_plugin_paths( string $normalized, string $real_file, ?array $roots = null ): array {
		$paths = $GLOBALS['wp_plugin_paths'] ?? null;
		if ( ! is_array( $paths ) || array() === $paths ) {
			return array(
				'plugin'       => null,
				'prefix_bleed' => false,
			);
		}
		$entries = array();
		foreach ( $paths as $dir => $real_target ) {
			if ( ! is_string( $dir ) || '' === $dir || ! is_string( $real_target ) || '' === $real_target ) {
				continue;
			}
			$entries[] = array(
				'dir'         => rtrim( self::normalize_path( $dir ), '/' ),
				'real_target' => rtrim( self::normalize_path( $real_target ), '/' ),
			);
		}
		usort(
			$entries,
			static fn ( array $left, array $right ): int => strlen( $right['real_target'] ) <=> strlen( $left['real_target'] )
		);
		$prefix_bleed = false;
		foreach ( $entries as $entry ) {
			$target = $entry['real_target'];
			if ( '' === $target ) {
				continue;
			}
			foreach ( array( $real_file, $normalized ) as $candidate ) {
				if ( $candidate === $target || str_starts_with( $candidate, $target . '/' ) ) {
					$mapped = $entry['dir'] . substr( $candidate, strlen( $target ) );
					$plugin = self::plugin_from_mapped_path( $mapped, $roots );
					if ( null !== $plugin ) {
						return array(
							'plugin'       => $plugin,
							'prefix_bleed' => false,
						);
					}
				} elseif ( str_starts_with( $candidate, $target ) ) {
					$prefix_bleed = true;
				}
			}
		}
		return array(
			'plugin'       => null,
			'prefix_bleed' => $prefix_bleed,
		);
	}

	/** @param list<string>|null $roots */
	private static function plugin_from_mapped_path( string $mapped, ?array $roots = null ): ?string {
		foreach ( $roots ?? self::plugin_roots() as $root ) {
			$normalized_root = rtrim( self::normalize_path( $root ), '/' );
			if ( '' !== $normalized_root && str_starts_with( $mapped, $normalized_root . '/' ) ) {
				$relative = substr( $mapped, strlen( $normalized_root ) + 1 );
				return self::validated_plugin_directory( strstr( $relative, '/', true ) );
			}
			$real_root = realpath( $root );
			if ( is_string( $real_root ) ) {
				$real_root = rtrim( self::normalize_path( $real_root ), '/' );
				if ( str_starts_with( $mapped, $real_root . '/' ) ) {
					$relative = substr( $mapped, strlen( $real_root ) + 1 );
					return self::validated_plugin_directory( strstr( $relative, '/', true ) );
				}
			}
		}
		if ( null === $roots && function_exists( 'plugin_basename' ) ) {
			$relative = plugin_basename( $mapped );
			if ( trim( $mapped, '/' ) !== $relative ) {
				return self::validated_plugin_directory( strstr( $relative, '/', true ) );
			}
		}
		return null;
	}

	private static function plugin_from_root( string $real_file, string $root ): ?string {
		$real_root = realpath( $root );
		if ( is_string( $real_root ) ) {
			$real_root = rtrim( self::normalize_path( $real_root ), '/' );
			if ( str_starts_with( $real_file, $real_root . '/' ) ) {
				$relative = substr( $real_file, strlen( $real_root ) + 1 );
				return self::validated_plugin_directory( strstr( $relative, '/', true ) );
			}
		}
		if ( ! is_dir( $root ) ) {
			return null;
		}
		$entries = scandir( $root );
		if ( ! is_array( $entries ) ) {
			return null;
		}
		$base = rtrim( $root, '/\\' );
		foreach ( $entries as $entry ) {
			if ( null === self::validated_plugin_directory( $entry ) ) {
				continue;
			}
			$candidate = $base . '/' . $entry;
			if ( ! is_link( $candidate ) ) {
				continue;
			}
			$real_entry = realpath( $candidate );
			if ( ! is_string( $real_entry ) || ! is_dir( $real_entry ) ) {
				continue;
			}
			$real_entry = rtrim( self::normalize_path( $real_entry ), '/' );
			if ( str_starts_with( $real_file, $real_entry . '/' ) ) {
				return $entry;
			}
		}
		return null;
	}

	/** @return list<string> */
	private static function wp_plugin_dir_roots(): array {
		return defined( 'WP_PLUGIN_DIR' ) && '' !== WP_PLUGIN_DIR ? array( WP_PLUGIN_DIR ) : array();
	}

	/** @return list<string> */
	private static function plugin_roots(): array {
		$roots = array();
		foreach ( array( 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ) as $constant ) {
			if ( defined( $constant ) ) {
				$value = constant( $constant );
				if ( is_string( $value ) && '' !== $value ) {
					$roots[] = $value;
				}
			}
		}
		return $roots;
	}

	private static function normalize_path( string $path ): string {
		return function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
	}

	private static function validated_plugin_directory( string|false $plugin ): ?string {
		if ( ! is_string( $plugin ) || '' === $plugin
			|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $plugin )
			|| in_array( $plugin, array( self::GITHUB_BUNDLED, self::GITHUB_SUPERSEDE_FAILED, self::GITHUB_SUPERSEDE_CONFLICT ), true ) ) {
			return null;
		}
		return $plugin;
	}

	/**
	 * Non-GitHub provider codes excluded due to duplicate claims, mapped to identified claiming plugin directories.
	 *
	 * @return array<string, list<string>>
	 */
	public function conflicted_providers(): array {
		$conflicts = array();
		foreach ( array_keys( $this->conflicted_providers ) as $code ) {
			$conflicts[ $code ] = array_values( array_unique( $this->provider_claimants[ $code ] ?? array() ) );
		}
		return $conflicts;
	}

	/**
	 * Who supplies `gh`: the bundled module, a claiming plugin's directory name, or
	 * a supersede failure or conflict. Null when this registry does not own `gh`, or
	 * when the bundled module failed to build.
	 */
	public function github_supplier(): ?string {
		return $this->github_supplier;
	}

	/** @internal Whether Core's bundled GitHub module failed to build this request. */
	public function bundled_github_failed(): bool {
		return $this->sealed && null !== $this->bundled_github_factory && null === $this->github_supplier;
	}

	/** @internal Directory name of the single plugin supplying a registered provider, or null when unavailable. */
	public function provider_supplier( string $code ): ?string {
		if ( 'gh' === $code ) {
			return $this->github_supplier;
		}
		if ( isset( $this->conflicted_providers[ $code ] ) || ! isset( $this->providers[ $code ] ) ) {
			return null;
		}
		$claimants = array_values( array_unique( $this->provider_claimants[ $code ] ?? array() ) );

		return 1 === count( $claimants ) ? $claimants[0] : null;
	}

	/** @internal Whether both the registration claimant and concrete provider class live under WP_PLUGIN_DIR/<directory>. */
	public function is_verified_wp_plugin_supplier( string $code, string $plugin_directory ): bool {
		return isset( $this->providers[ $code ] )
			&& ! isset( $this->conflicted_providers[ $code ] )
			&& ( $this->verified_wp_plugin_suppliers[ $code ] ?? null ) === $plugin_directory;
	}

	/** @return list<string> Directory names of the plugins that claimed `gh`; an unidentified claim is omitted. */
	public function github_claimants(): array {
		return array_values( array_unique( array_filter( array_column( $this->github_claims, 'plugin' ), 'is_string' ) ) );
	}

	/** Core registers `gh` itself, after every plugin's registration callback has run. */
	private function register_github(): void {
		if ( null === $this->bundled_github_factory ) {
			return;
		}
		$claim                 = $this->github_claims[0] ?? null;
		$this->github_supplier = match ( true ) {
			null === $claim => self::GITHUB_BUNDLED,
			count( $this->github_claims ) > 1 => self::GITHUB_SUPERSEDE_CONFLICT,
			null === $claim['plugin'] || null === $claim['factory'] => self::GITHUB_SUPERSEDE_FAILED,
			default => $claim['plugin'],
		};
		$factory = null === $claim ? $this->bundled_github_factory : $claim['factory'];
		if ( null === $factory || in_array( $this->github_supplier, array( self::GITHUB_SUPERSEDE_CONFLICT, self::GITHUB_SUPERSEDE_FAILED ), true ) ) {
			BoosterLogger::log( 'GitHub provider claim refused.', array( 'outcome_code' => $this->github_supplier ) );
			return;
		}
		$this->github_registering = true;
		try {
			$this->register_with_credential_store( 'gh', $factory );
		} catch ( \Throwable ) {
			// A bundled module that fails to build supplies nothing, so it must not read as bundled.
			$this->github_supplier = null === $claim ? null : self::GITHUB_SUPERSEDE_FAILED;
			BoosterLogger::log( 'GitHub provider registration failed.', array( 'outcome_code' => null === $claim ? 'bundled_failed' : self::GITHUB_SUPERSEDE_FAILED ) );
		} finally {
			$this->github_registering = false;
		}
	}

	public function is_sealed(): bool {
		return $this->sealed;
	}

	public function get( ProviderCode|string $code ): RepositoryProvider {
		$code = $this->normalize_code( $code );

		if ( ! isset( $this->providers[ $code->value ] ) ) {
			throw UnknownProvider::for_code();
		}

		return $this->providers[ $code->value ];
	}

	/**
	 * @return array<string, RepositoryProvider>
	 */
	public function all(): array {
		return $this->providers;
	}

	/**
	 * @return array<string, ProviderMetadata>
	 */
	public function metadata(): array {
		return $this->provider_metadata;
	}

	/**
	 * Return provider metadata in the one stable order used by every
	 * administrator-facing provider surface.
	 *
	 * @return list<ProviderMetadata>
	 */

	public function administration_metadata(): array {
		return array_values(
			array_filter(
				$this->ordered_metadata(),
				static fn ( ProviderMetadata $metadata ): bool => null !== $metadata->admin
			)
		);
	}

	/** @return list<ProviderMetadata> */

	public function ordered_metadata(): array {
		return ( new ProviderNavigationOrderer() )->order_metadata( $this->provider_metadata );
	}

	/**
	 * Resolve a provider only when it implements a known optional capability.
	 *
	 * @template TCapability of object
	 * @param ProviderCode|string       $code       Provider code.
	 * @param string $capability Capability contract name, validated before resolution.
	 * @return ($capability is class-string<TCapability> ? TCapability : object)
	 */

	public function require_capability( ProviderCode|string $code, string $capability ): object {
		if ( RepositoryProvider::class === $capability
			|| ProviderCapabilityContract::class === $capability
			|| ! interface_exists( $capability )
			|| ! is_a( $capability, ProviderCapabilityContract::class, true ) ) {
			throw UnsupportedProviderCapability::unknown_contract();
		}

		$provider = $this->get( $code );

		if ( ! $provider instanceof $capability ) {
			throw UnsupportedProviderCapability::for_provider();
		}

		return $provider;
	}

	private function normalize_code( ProviderCode|string $code ): ProviderCode {
		return $code instanceof ProviderCode ? $code : ProviderCode::parse( $code );
	}

	private static function uses_bundled_github_namespace( string $class_name ): bool {
		return str_starts_with( strtolower( ltrim( $class_name, '\\' ) ), 'ran\\boostergithubprovider\\' );
	}

	private function read_metadata( RepositoryProvider $provider ): ProviderMetadata {
		try {
			return $provider->get_metadata();
		} catch ( \Throwable $exception ) {
			BoosterLogger::log_exception( 'provider registration metadata unavailable', $exception, array( 'step' => 'provider_metadata' ) );
			throw InvalidProviderPolicy::unavailable_metadata();
		}
	}

	private function assert_provider_factory_signature( callable $factory ): void {
		$parameters = ( new \ReflectionFunction( \Closure::fromCallable( $factory ) ) )->getParameters();
		$types      = array(
			ProviderCredentialStore::class,
			AuthenticatedWebhookDeliveryEvidenceReader::class,
			ProviderRegistrationContext::class,
		);

		if ( count( $types ) !== count( $parameters ) ) {
			throw InvalidProviderPolicy::invalid_provider_factory_signature();
		}

		foreach ( $parameters as $index => $parameter ) {
			$type = $parameter->getType();
			if ( $parameter->isOptional()
				|| $parameter->isVariadic()
				|| $parameter->isPassedByReference()
				|| ! $type instanceof \ReflectionNamedType
				|| $type->isBuiltin()
				|| $type->allowsNull()
				|| $types[ $index ] !== $type->getName()
			) {
				throw InvalidProviderPolicy::invalid_provider_factory_signature();
			}
		}
	}


	private function has_provider_claim( string $code_value ): bool {
		return isset( $this->providers[ $code_value ] )
			|| isset( $this->conflicted_providers[ $code_value ] )
			|| isset( $this->pending_provider_claims[ $code_value ] );
	}

	private function can_register_code( ProviderCode $code, ?string $claimant ): bool {
		$this->assert_not_sealed();
		if ( 'gh' === $code->value && null !== $this->bundled_github_factory && ! $this->github_registering ) {
			throw new LogicException( 'GitHub is registered by Core.' );
		}

		if ( $this->has_provider_claim( $code->value ) ) {
			if ( 'gh' === $code->value ) {
				throw new LogicException( 'Repository provider is already registered.' );
			}
			$this->record_provider_conflict( $code, $claimant );
			return false;
		}

		return true;
	}

	private function record_deferred_provider_claim( ProviderCode $code, \Closure $factory ): void {
		$key    = $code->value;
		$plugin = self::claimant( $factory );
		if ( $this->has_provider_claim( $key ) ) {
			$this->record_provider_conflict( $code, $plugin );
			return;
		}
		$this->pending_provider_claims[ $key ][] = array(
			'plugin'  => $plugin,
			'factory' => $factory,
		);
	}

	private function resolve_pending_provider_claims(): void {
		$pending                       = $this->pending_provider_claims;
		$this->pending_provider_claims = array();

		foreach ( $pending as $code_value => $claims ) {
			$code = ProviderCode::parse( $code_value );
			if ( $this->has_provider_claim( $code_value ) || count( $claims ) > 1 ) {
				foreach ( $claims as $claim ) {
					$this->record_provider_conflict( $code, $claim['plugin'] );
				}
				continue;
			}
			$claim = $claims[0] ?? null;
			if ( null === $claim ) {
				continue;
			}
			try {
				$this->materialize_with_credential_store( $code, $claim['factory'], $claim['plugin'] );
			} catch ( \Throwable $failure ) {
				BoosterLogger::log_exception(
					'Repository provider registration failed.',
					$failure,
					array(
						'step'         => 'provider_registration',
						'provider'     => $code_value,
						'outcome_code' => 'provider_registration_failed',
					)
				);
			}
		}
	}

	private function record_provider_conflict( ProviderCode $code, ?string $claimant ): void {
		$key                                = $code->value;
		$this->conflicted_providers[ $key ] = true;
		if ( isset( $this->pending_provider_claims[ $key ] ) ) {
			foreach ( $this->pending_provider_claims[ $key ] as $pending_claim ) {
				if ( null !== $pending_claim['plugin'] ) {
					$this->provider_claimants[ $key ][] = $pending_claim['plugin'];
				}
			}
			unset( $this->pending_provider_claims[ $key ] );
		}
		if ( null !== $claimant ) {
			$this->provider_claimants[ $key ][] = $claimant;
		}
		unset( $this->providers[ $key ], $this->provider_metadata[ $key ], $this->verified_wp_plugin_suppliers[ $key ] );
		$this->secret_policies->remove( $code );
	}

	private function finalize_provider_conflicts(): void {
		foreach ( array_keys( $this->conflicted_providers ) as $code ) {
			unset( $this->providers[ $code ], $this->provider_metadata[ $code ], $this->verified_wp_plugin_suppliers[ $code ] );
			$this->secret_policies->remove( ProviderCode::parse( $code ) );
			BoosterLogger::log(
				'Repository provider claim refused.',
				array(
					'step'         => 'provider_registration',
					'provider'     => $code,
					'outcome_code' => self::PROVIDER_CONFLICT,
				)
			);
		}
	}

	private function begin_registration(): void {
		$this->assert_not_registering();
		$this->registration_in_progress = true;
	}

	private function assert_not_registering(): void {
		if ( $this->registration_in_progress ) {
			throw new LogicException( 'Repository provider registration is already in progress.' );
		}
	}

	/**
	 * Validate and canonicalize an HTTPS web URL (allowing ports 1..65535 and subpaths; normalizing :443).
	 */
	public static function canonical_https_web_url( ?string $raw ): ?string {
		if ( null === $raw ) {
			return null;
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			return null;
		}
		$url = trim( $raw );
		if (
			'' === $url
			|| strlen( $url ) > 2048
			|| 1 === preg_match( '/[\x00-\x1F\x7F\s]/', $url )
			|| false === filter_var( $url, FILTER_VALIDATE_URL )
		) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- URL validation remains usable without WordPress runtime.
		$parts = parse_url( $url );
		if (
			! is_array( $parts )
			|| 'https' !== strtolower( $parts['scheme'] ?? '' )
			|| '' === ( $parts['host'] ?? '' )
			|| array_intersect_key( $parts, array_flip( array( 'user', 'pass', 'query', 'fragment' ) ) )
		) {
			return null;
		}

		$port_suffix = '';
		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
			if ( 1 > $port || 65535 < $port ) {
				return null;
			}
			$port_suffix = 443 === $port ? '' : ':' . $port;
		}

		$path = $parts['path'] ?? '';
		if ( str_contains( $path, '\\' ) ) {
			return null;
		}
		if ( '' !== $path ) {
			foreach ( explode( '/', $path ) as $segment ) {
				if ( '.' === $segment || '..' === $segment ) {
					return null;
				}
			}
		}

		return 'https://' . strtolower( $parts['host'] ) . $port_suffix . $path;
	}

	/**
	 * Resolve a repository's canonical HTTPS web URL without network calls.
	 *
	 * Providers implementing RepositoryWebUrlResolver own resolution completely: when they return null,
	 * an invalid URL, or throw, Core returns null and never falls back to ProviderMetadata::$repository_url_base.
	 */
	public function resolve_repository_web_url(
		ProviderCode|string $code,
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string {
		try {
			$provider = $this->get( $code );
		} catch ( \Throwable ) {
			return null;
		}

		$segments = explode( '/', trim( $locator, '/' ) );
		if ( count( $segments ) < 2 ) {
			return null;
		}
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
		}

		if ( $provider instanceof RepositoryWebUrlResolver ) {
			try {
				return self::canonical_https_web_url(
					$provider->repository_web_url( $locator, $provider_repository_id, $credential_id )
				);
			} catch ( \Throwable ) {
				return null;
			}
		}

		return self::canonical_https_web_url(
			rtrim( $provider->get_metadata()->repository_url_base, '/' )
			. '/'
			. implode( '/', array_map( 'rawurlencode', $segments ) )
		);
	}

	/**
	 * Resolve a repository's canonical HTTPS webhook settings URL without network calls.
	 *
	 * Providers implementing RepositoryWebUrlResolver own resolution completely: when they return null,
	 * an invalid URL, or throw, Core returns null and never falls back to ProviderWebhookPolicy.
	 */
	public function resolve_repository_webhook_settings_url(
		ProviderCode|string $code,
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string {
		try {
			$provider = $this->get( $code );
		} catch ( \Throwable ) {
			return null;
		}

		if ( ! $provider instanceof WebhookNormalizer ) {
			return null;
		}

		if ( $provider instanceof RepositoryWebUrlResolver ) {
			try {
				return self::canonical_https_web_url(
					$provider->repository_webhook_settings_url( $locator, $provider_repository_id, $credential_id )
				);
			} catch ( \Throwable ) {
				return null;
			}
		}

		try {
			return self::canonical_https_web_url(
				$provider->get_webhook_policy()->repository_webhook_settings_url( $locator )
			);
		} catch ( \Throwable ) {
			return null;
		}
	}

	private function assert_not_sealed(): void {
		if ( $this->sealed ) {
			throw new LogicException( 'Repository provider registration is closed.' );
		}
	}
}
