<?php
/**
 * Shared base implementation for installed WordPress plugins and themes.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Deployment\DeploymentPolicy;
use RAN\UpdaterSupport\V1\PackageDirectory;

/**
 * Shared base implementation for installed WordPress plugins and themes, with optional managed repository state.
 *
 * @phpstan-consistent-constructor
 */
abstract class AbstractPackage implements Package {

	protected ?ManagedRepository $repository      = null;
	protected DeploymentPolicy $deployment_policy = DeploymentPolicy::MANUAL;
	protected PackageSource $source               = PackageSource::BRANCH;
	protected int $source_revision                = 1;
	private ?string $adoption_token               = null;
	protected ?string $subdirectory               = null;

	public function get_adoption_token(): ?string {
		return $this->adoption_token;
	}

	public function set_adoption_token( string $token ): void {
		AdoptionIdentity::parse( $token );
		if ( null !== $this->adoption_token && $this->adoption_token !== $token ) {
			throw new \InvalidArgumentException( 'An adoption identity cannot be replaced.' );
		}
		$this->adoption_token = $token;
	}

	public function get_version(): string {
		$properties = get_object_vars( $this );
		$version    = $properties['version'] ?? null;

		return is_scalar( $version ) ? (string) $version : '';
	}

	public function get_display_name(): string {
		$properties = get_object_vars( $this );
		$raw_name   = $properties['name'] ?? null;
		$name       = is_scalar( $raw_name ) ? trim( (string) $raw_name ) : '';

		return '' === $name ? $this->get_identifier() : $name;
	}

	/**
	 * Return the installed package folder slug derived from its WordPress identifier.
	 *
	 * @throws \InvalidArgumentException When the installed identifier is empty or uses an unsupported nested theme stylesheet (tracked under #1258).
	 */
	public function get_slug(): string {
		return PackageDirectory::installation_slug(
			$this->runtime_slug(),
			null
		);
	}

	public function get_subdirectory(): ?string {
		return $this->subdirectory;
	}

	public function set_subdirectory( mixed $subdirectory ): void {
		$this->subdirectory = PackageDirectory::normalize( $subdirectory );
	}

	public function get_deployment_policy(): DeploymentPolicy {
		return $this->deployment_policy;
	}

	public function set_deployment_policy( DeploymentPolicy $deployment_policy ): void {
		$this->deployment_policy = $deployment_policy;
	}

	public function get_source(): PackageSource {
		return $this->source;
	}

	public function get_source_revision(): int {
		return $this->source_revision;
	}

	public function set_source( PackageSource $source, int $revision ): void {
		if ( $revision < 1 ) {
			throw new \InvalidArgumentException( 'The managed package source revision is invalid.' );
		}

		$this->source          = $source;
		$this->source_revision = $revision;
	}

	public function set_repository( ManagedRepository $repository ): void {
		$this->repository = $repository;
	}

	public function find_repository(): ?ManagedRepository {
		return $this->repository;
	}

	/**
	 * Require hydration here; use find_repository() for installed-only packages.
	 *
	 * @throws \TypeError When no managed repository has been attached.
	 */
	public function get_repository(): ManagedRepository {
		return $this->repository ?? throw new \TypeError( 'The package repository has not been hydrated.' );
	}

	public function get_branch(): ?string {
		return $this->repository?->branch;
	}

	public function get_credential_id(): string {
		return $this->repository->reference->credential_id ?? '';
	}

	public function get_provider_code(): ?string {
		return $this->repository?->provider->value;
	}

	public function get_provider_repository_id(): ?string {
		return $this->repository?->reference->provider_repository_id;
	}

	public function is_private(): ?bool {
		return $this->repository?->reference->private;
	}

	public function get_private(): ?bool {
		return $this->is_private();
	}

	protected function runtime_slug(): string {
		throw new \LogicException( 'The package type does not define an installed package slug.' );
	}
}
