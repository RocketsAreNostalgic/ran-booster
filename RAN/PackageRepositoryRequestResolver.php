<?php
/**
 * Server-side resolver for package repository lookups, branches, and public lookup fallbacks.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use InvalidArgumentException;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RuntimeException;

/**
 * Replaces browser-supplied repository metadata with provider-verified values.
 *
 * @phpstan-type DecodedRepositoryRequest array{
 *     provider: string,
 *     repository: string,
 *     credential_id: ?string,
 *     expected_repository_id: ?string,
 *     public_picker: bool
 * }
 */
final readonly class PackageRepositoryRequestResolver {
	public const CODE_REPOSITORY_IDENTITY_MISMATCH = 1;

	public function __construct( private ProviderRegistry $providers ) {
	}

	/**
	 * Whether resolve() would look the repository up with no chosen credential, so the
	 * provider sees an anonymous request unless a trusted site-wide lookup profile is passed.
	 *
	 * @param array<string, mixed> $request Package form request.
	 */
	public static function anonymous_lookup( array $request ): bool {
		return '' === self::request_id( $request['credential_id'] ?? null );
	}

	/**
	 * Whether the request chooses a saved credential the package does not already use: any
	 * credential other than its own for its own repository. Its own counts only with the
	 * provider, repository and expected credential it holds, so the locked save still finds
	 * that credential and no other repository is looked up with it. Going anonymous chooses none.
	 *
	 * @param array<string, mixed> $request Package form request.
	 */
	public static function chooses_credential( array $request, ?Package $own ): bool {
		$credential_id = self::request_id( $request['credential_id'] ?? null );

		return '' !== $credential_id && ( ! $own instanceof Package
			|| trim( $own->get_credential_id() ) !== $credential_id
			|| ! is_string( $request['provider'] ?? null ) || wp_unslash( $request['provider'] ) !== $own->get_provider_code()
			|| ! is_string( $request['repository'] ?? null ) || wp_unslash( $request['repository'] ) !== (string) $own->get_repository()
			|| ! is_scalar( $request['expected_credential_id'] ?? null ) || trim( (string) $request['expected_credential_id'] ) !== $credential_id );
	}

	/** A credential ID from a request, normalized as resolution reads it. */
	private static function request_id( mixed $value ): string {
		return is_string( $value ) ? trim( wp_unslash( $value ) ) : '';
	}

	/**
	 * Decode browser-slashed form input into normalized repository resolution arguments.
	 *
	 * @internal
	 * @param array<string, mixed> $request
	 * @return DecodedRepositoryRequest
	 */
	public static function decode_request( array $request ): array {
		$provider = $request['provider'] ?? null;
		if ( ! is_string( $provider ) ) {
			throw new InvalidArgumentException( 'Choose a repository provider.' );
		}
		$repository = $request['repository'] ?? null;
		if ( ! is_string( $repository ) ) {
			throw new InvalidArgumentException( 'Enter a repository account and name.' );
		}
		$credential_id         = self::request_id( $request['credential_id'] ?? null );
		$identity_source_input = $request['provider_repository_identity_source'] ?? '';
		$identity_source       = is_string( $identity_source_input ) ? sanitize_key( wp_unslash( $identity_source_input ) ) : '';
		$expected_id           = $request['provider_repository_id'] ?? null;
		if ( array_key_exists( 'provider_repository_id', $request ) && ! is_string( $expected_id ) ) {
			throw new InvalidArgumentException( 'Choose a valid repository identity expectation.' );
		}
		$expected_repository_id = is_string( $expected_id ) ? wp_unslash( $expected_id ) : '';

		return array(
			'provider'               => wp_unslash( $provider ),
			'repository'             => wp_unslash( $repository ),
			'credential_id'          => '' === $credential_id ? null : $credential_id,
			'expected_repository_id' => '' === $expected_repository_id ? null : $expected_repository_id,
			'public_picker'          => 'picker' === $identity_source && '' === $credential_id,
		);
	}

	/**
	 * Resolve normalized repository arguments against the registered provider without request unslashing.
	 *
	 * @internal
	 * @param array{profile_id:?string}|null $trusted_public_lookup
	 */
	public function resolve_repository(
		string $provider_code,
		string $repository,
		?string $credential_id = null,
		?string $expected_repository_id = null,
		DeploymentPolicy $deployment_policy = DeploymentPolicy::MANUAL,
		bool $public_picker = false,
		?array $trusted_public_lookup = null
	): RepositoryDescriptor {
		return $this->resolve_descriptor(
			array(
				'provider'               => $provider_code,
				'repository'             => $repository,
				'credential_id'          => $credential_id,
				'expected_repository_id' => $expected_repository_id,
				'public_picker'          => $public_picker,
			),
			$deployment_policy,
			$trusted_public_lookup['profile_id'] ?? null,
			null !== $trusted_public_lookup
		)['effective'];
	}

	/**
	 * @param array<string, mixed>           $request Package form request.
	 * @param array{profile_id:?string}|null $trusted_public_lookup
	 * @return array<string, mixed>
	 */
	public function resolve( array $request, ?array $trusted_public_lookup = null ): array {
		return $this->resolve_request( $request, $trusted_public_lookup['profile_id'] ?? null, null !== $trusted_public_lookup );
	}

	/**
	 * @param array<string,mixed>            $request
	 * @param array{profile_id:?string}|null $trusted_public_lookup
	 * @return array<string,mixed>
	 */
	public function resolve_branch( array $request, ?array $trusted_public_lookup = null ): array {
		return $this->resolve_request( $request, $trusted_public_lookup['profile_id'] ?? null, null !== $trusted_public_lookup, true );
	}

	/**
	 * List bounded branch names for a verified repository identity through an optional provider capability (#1505).
	 *
	 * @param array<string, mixed>           $request Package form request.
	 * @param array{profile_id:?string}|null $trusted_public_lookup
	 * @return array{
	 *     provider: string,
	 *     repository: string,
	 *     provider_repository_id: string,
	 *     branches: list<string>,
	 *     default_branch: ?string,
	 *     partial: bool,
	 *     partial_reason: ?string
	 * }
	 */
	public function list_branches( array $request, ?array $trusted_public_lookup = null ): array {
		$decoded  = self::decode_request( $request );
		$provider = ProviderCode::parse( $decoded['provider'] );
		$lister   = $this->providers->require_capability( $provider, RepositoryBranchLister::class );
		$resolved = $this->resolve_descriptor(
			$decoded,
			DeploymentPolicy::MANUAL,
			$trusted_public_lookup['profile_id'] ?? null,
			null !== $trusted_public_lookup
		);
		$result   = $lister->list_branches(
			new RepositoryBranchListRequest( RepositoryReference::from_descriptor( $resolved['raw'] ) )
		);
		$default  = $result->default_branch;
		if ( null === $default && GitReferenceSyntax::is_valid_named_reference( $resolved['effective']->default_branch ) ) {
			$default = $resolved['effective']->default_branch;
		}

		return array(
			'provider'               => $resolved['effective']->provider->value,
			'repository'             => $resolved['effective']->locator,
			'provider_repository_id' => $resolved['effective']->provider_repository_id,
			'branches'               => $result->branches,
			'default_branch'         => $default,
			'partial'                => $result->is_partial(),
			'partial_reason'         => $result->partial_reason,
		);
	}

	/**
	 * Complete an edit request from the stored package when no provider-dependent field changed.
	 *
	 * Used only as a fallback when the provider lookup is rate-limited or unavailable: a save
	 * that keeps the same provider, repository, credential, subdirectory and branch can then
	 * proceed on the stored identity. Returns null when any of those fields differs, the branch field
	 * is empty or the stored identity is incomplete, so a changed repository is never accepted unverified.
	 *
	 * @param array<string, mixed> $request Package form request.
	 * @return array<string, mixed>|null
	 */
	public function resolve_unchanged( array $request, Package $stored ): ?array {
		$provider_input   = $request['provider'] ?? null;
		$repository_input = $request['repository'] ?? null;
		$stored_id        = $stored->get_provider_repository_id();
		$stored_repo      = $stored->find_repository();
		$stored_privacy   = $stored->is_private();
		if ( ! is_string( $provider_input ) || ! is_string( $repository_input ) || null === $stored_id || '' === $stored_id || null === $stored_repo || null === $stored_privacy ) {
			return null;
		}

		$provider = ProviderCode::parse( wp_unslash( $provider_input ) );
		if ( $stored->get_provider_code() !== $provider->value || wp_unslash( $repository_input ) !== (string) $stored_repo ) {
			return null;
		}

		$subdirectory_input = $request['subdirectory'] ?? null;
		try {
			$subdirectory = PackageDirectory::normalize( is_string( $subdirectory_input ) ? wp_unslash( $subdirectory_input ) : $subdirectory_input );
		} catch ( InvalidArgumentException ) {
			throw new InvalidPackageSubdirectory( 'The package subdirectory must be a normalized relative path.' );
		}
		$credential_input = $request['credential_id'] ?? null;
		$credential_id    = self::request_id( $credential_input );
		$identity_source  = is_string( $request['provider_repository_identity_source'] ?? null ) ? sanitize_key( wp_unslash( $request['provider_repository_identity_source'] ) ) : '';
		$expected_id      = is_string( $request['provider_repository_id'] ?? null ) ? wp_unslash( $request['provider_repository_id'] ) : '';
		if ( ( $subdirectory ?? '' ) !== (string) $stored->get_subdirectory()
			|| $credential_id !== $stored->get_credential_id()
			|| 'picker' === $identity_source
			|| ( '' !== $expected_id && ! hash_equals( $stored_id, $expected_id ) ) ) {
			return null;
		}

		$deployment_policy_input = $request['deployment_policy'] ?? DeploymentPolicy::MANUAL->value;
		if ( ! is_string( $deployment_policy_input ) ) {
			throw new InvalidArgumentException( 'Choose a valid deployment policy.' );
		}
		try {
			$deployment_policy = DeploymentPolicy::from_database( $deployment_policy_input );
		} catch ( InvalidArgumentException ) {
			throw new InvalidArgumentException( 'Choose a valid deployment policy.' );
		}
		if ( DeploymentPolicy::DISABLED !== $deployment_policy ) {
			$this->providers->get( $provider );
		}
		if ( DeploymentPolicy::AUTOMATIC === $deployment_policy ) {
			$this->providers->require_capability( $provider, WebhookNormalizer::class );
		}

		$branch_input  = $request['branch'] ?? '';
		$branch        = is_string( $branch_input ) ? trim( sanitize_text_field( wp_unslash( $branch_input ) ) ) : '';
		$stored_branch = (string) $stored->get_branch();
		// An empty field asks for the repository's default branch, which only the provider knows; a different branch needs it too.
		// A stored branch is never empty, so the comparison covers both.
		if ( $branch !== $stored_branch ) {
			return null;
		}

		$request['provider']               = $provider->value;
		$request['repository']             = (string) $stored_repo;
		$request['subdirectory']           = $subdirectory ?? '';
		$request['provider_repository_id'] = $stored_id;
		// The values come from the stored, previously verified package, never from the browser, so
		// they take the 'resolved' source. Any other source would make a credentialed public
		// repository private (see PackageOperation::from_input), which a fresh lookup would not.
		$request['provider_repository_identity_source'] = 'resolved';
		$request['private']                             = $stored_privacy ? '1' : '0';
		$request['credential_id']                       = $stored->get_credential_id();
		$request['branch']                              = (string) $stored->get_branch();
		$request['deployment_policy']                   = $deployment_policy->value;

		return $request;
	}

	/**
	 * @param array<string, mixed> $request Package form request.
	 * @return array<string, mixed>
	 */
	private function resolve_request( array $request, ?string $trusted_public_lookup_id = null, bool $trusted_public_lookup = false, bool $verify_branch = false ): array {
		$deployment_policy_input = $request['deployment_policy'] ?? DeploymentPolicy::MANUAL->value;
		if ( ! is_string( $deployment_policy_input ) ) {
			throw new InvalidArgumentException( 'Choose a valid deployment policy.' );
		}
		try {
			$deployment_policy = DeploymentPolicy::from_database( $deployment_policy_input );
		} catch ( InvalidArgumentException ) {
			throw new InvalidArgumentException( 'Choose a valid deployment policy.' );
		}

		$decoded            = self::decode_request( $request );
		$subdirectory_input = $request['subdirectory'] ?? null;
		try {
			$subdirectory = PackageDirectory::normalize( is_string( $subdirectory_input ) ? wp_unslash( $subdirectory_input ) : $subdirectory_input );
		} catch ( InvalidArgumentException ) {
			throw new InvalidPackageSubdirectory( 'The package subdirectory must be a normalized relative path.' );
		}

		$resolved   = $this->resolve_descriptor( $decoded, $deployment_policy, $trusted_public_lookup_id, $trusted_public_lookup );
		$repository = $resolved['effective'];

		$branch_input = $request['branch'] ?? '';
		$branch       = is_string( $branch_input ) ? trim( sanitize_text_field( wp_unslash( $branch_input ) ) ) : '';

		$request['provider']                            = $repository->provider->value;
		$request['repository']                          = $repository->locator;
		$request['package_slug']                        = PackageDirectory::installation_slug( $repository->package_slug, $subdirectory );
		$request['subdirectory']                        = $subdirectory ?? '';
		$request['provider_repository_id']              = $repository->provider_repository_id;
		$request['provider_repository_identity_source'] = 'resolved';
		$request['repository_default_branch']           = $repository->default_branch;
		$request['private']                             = $repository->private ? '1' : '0';
		$request['credential_id']                       = $repository->credential_id ?? '';
		$request['branch']                              = '' === $branch ? $repository->default_branch : $branch;
		$request['deployment_policy']                   = $deployment_policy->value;
		unset( $request['public_lookup_profile_id'] );

		if ( $verify_branch ) {
			$archive = $resolved['provider']->prepare_archive( new ArchiveRequest( RepositoryReference::from_descriptor( $resolved['raw'] ), $request['branch'] ) );
			try {
				$revision = $archive->get_resolved_ref();
				if ( '' === trim( $revision ) || strlen( $revision ) > 191 || preg_match( '/[\x00-\x1F\x7F]/', $revision ) ) {
					throw new RuntimeException( 'The repository branch could not be verified.' );
				}
				$request['resolved_ref'] = trim( $revision );
			} finally {
				$archive->cleanup();
			}
		}

		return $request;
	}

	/**
	 * @param DecodedRepositoryRequest $target
	 * @return array{provider: RepositoryProvider, raw: RepositoryDescriptor, effective: RepositoryDescriptor}
	 */
	private function resolve_descriptor( array $target, DeploymentPolicy $deployment_policy, ?string $trusted_public_lookup_id, bool $trusted_public_lookup ): array {
		if ( $trusted_public_lookup && null !== $trusted_public_lookup_id && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $trusted_public_lookup_id ) ) {
			throw new InvalidArgumentException( 'Choose a valid public repository lookup profile.' );
		}

		$provider  = ProviderCode::parse( $target['provider'] );
		$aggregate = $this->providers->get( $provider );

		if ( DeploymentPolicy::AUTOMATIC === $deployment_policy ) {
			$this->providers->require_capability( $provider, WebhookNormalizer::class );
		}

		$credential_id = null === $target['credential_id'] ? '' : trim( $target['credential_id'] );
		if ( '' !== $credential_id && 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $credential_id ) ) {
			throw new InvalidArgumentException( 'Choose a valid repository credential.' );
		}

		$use_trusted_public_lookup = $trusted_public_lookup && '' === $credential_id;
		$public_picker             = '' === $credential_id && $target['public_picker'];
		if ( $use_trusted_public_lookup ) {
			$browser = $this->providers->require_capability( $provider, RepositoryBrowser::class );
			if ( true !== $browser->get_public_repository_browse_metadata()?->supports_provider_default_profile ) {
				throw new InvalidArgumentException( 'A default public repository lookup profile is unavailable for this provider.' );
			}
			$public_picker = true;
		}

		$verification_credential_id = $use_trusted_public_lookup
			? $trusted_public_lookup_id
			: $credential_id;
		$repository                 = $aggregate->resolve_repository(
			new RepositoryLookupRequest(
				$target['repository'],
				'' === $verification_credential_id ? null : $verification_credential_id,
				$public_picker
			)
		);

		if ( ! $repository->provider->equals( $provider )
			|| ( '' === $verification_credential_id ? null : $verification_credential_id ) !== $repository->credential_id
			|| ( $public_picker && $repository->private ) ) {
			throw new RuntimeException( 'Repository provider returned mismatched repository identity.' );
		}

		// A supplied ID is an expectation; the fresh provider descriptor stays authoritative.
		if ( null !== $target['expected_repository_id'] && '' !== $target['expected_repository_id']
			&& ! hash_equals( $target['expected_repository_id'], $repository->provider_repository_id ) ) {
			throw new RuntimeException(
				'Repository identity no longer matches the provider resolution.',
				(int) self::CODE_REPOSITORY_IDENTITY_MISMATCH
			);
		}

		$effective_credential_id = $use_trusted_public_lookup
			? null
			: ( $public_picker ? null : $repository->credential_id );
		$effective               = $effective_credential_id === $repository->credential_id
			? $repository
			: new RepositoryDescriptor(
				$repository->provider,
				$repository->locator,
				$repository->package_slug,
				$repository->provider_repository_id,
				$repository->private,
				$repository->default_branch,
				$effective_credential_id
			);

		return array(
			'provider'  => $aggregate,
			'raw'       => $repository,
			'effective' => $effective,
		);
	}
}
