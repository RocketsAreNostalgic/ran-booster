<?php

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Deployment\DeploymentPolicy;

/**
 * Read/write contract for an installed WordPress plugin or theme and its optional managed repository.
 *
 * Installed identity (`get_identifier()`, `get_slug()`, `get_subdirectory()`) is always typed;
 * repository-derived fields (`find_repository()`, `get_branch()`, `is_private()`, `get_private()`)
 * remain nullable until a `ManagedRepository` is attached. Unknown privacy (`null`) must never be
 * coerced to `false` (public).
 */
interface Package extends RepositoryPackageIdentity {
	public function get_identifier(): string;

	public function get_display_name(): string;

	public function get_version(): string;

	/**
	 * Return the installed package folder slug derived from its WordPress identifier.
	 *
	 * @throws \InvalidArgumentException When the installed identifier is empty or uses an unsupported nested theme stylesheet (tracked under #1258).
	 */
	public function get_slug(): string;

	public function get_subdirectory(): ?string;

	public function has_subdirectory(): bool;

	public function set_subdirectory( mixed $subdirectory ): void;

	public function get_deployment_policy(): DeploymentPolicy;

	public function set_deployment_policy( DeploymentPolicy $deployment_policy ): void;

	public function get_source(): PackageSource;

	public function set_source( PackageSource $source, int $revision ): void;

	public function set_repository( ManagedRepository $repository ): void;

	/** Return the attached managed repository, or null for an installed-only package. */
	public function find_repository(): ?ManagedRepository;

	/**
	 * Return the attached managed repository for callers that require a hydrated managed package.
	 *
	 * @throws \TypeError When no managed repository has been attached.
	 */
	public function get_repository(): ManagedRepository;

	public function get_branch(): ?string;

	public function get_deployment_ref(): ?string;

	public function set_deployment_ref( ?string $deployment_ref ): void;

	public function get_credential_id(): string;

	public function is_private(): ?bool;

	public function get_private(): ?bool;
}
