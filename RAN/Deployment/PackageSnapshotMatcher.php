<?php

declare(strict_types=1);

namespace RAN\Deployment;

use RAN\AdoptionIdentity;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageSource;

/** @internal Shared 12-field package snapshot matcher across operation, attempt and storage checks. */
final class PackageSnapshotMatcher {

	public static function matches_operation( PackageOperation $operation, Package $package ): bool {
		return $operation->has_expected_package() && self::matches_package( $package, $operation->expected_package );
	}

	/** @param array<string, bool|int|string|null> $data */
	public static function matches_attempt( Package $package, array $data, DeploymentRequest $request ): bool {
		return null !== $request->adoption_token && null !== $request->installed_identifier
			&& $package->get_identifier() === $request->installed_identifier
			&& is_string( $data['provider'] ?? null ) && is_string( $data['provider_repository_id'] ?? null )
			&& is_string( $data['package_source'] ?? null ) && is_int( $data['package_source_revision'] ?? null )
			&& self::matches_package( $package, self::request_fields( $data['provider'], $data['provider_repository_id'], $request, $data['package_source'], $data['package_source_revision'] ) + array( 'package_slug' => $request->package_slug ) );
	}

	public static function matches_database_row( object $row, string $provider, string $repository_id, DeploymentRequest $request, string $source, int $revision ): bool {
		if ( null === $request->adoption_token || null === $request->installed_identifier ) {
			return false;
		}
		foreach ( self::request_fields( $provider, $repository_id, $request, $source, $revision ) as $column => $value ) {
			if ( ! property_exists( $row, $column ) || ( null === $value ? null !== $row->{$column} : ! is_scalar( $row->{$column} ) || ! hash_equals( (string) $value, (string) $row->{$column} ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return array<string, int|string|null> */
	private static function request_fields( string $provider, string $repository_id, DeploymentRequest $request, string $source, int $revision ): array {
		return array(
			'package'                => $request->installed_identifier,
			'adoption_token'         => $request->adoption_token,
			'provider'               => $provider,
			'provider_repository_id' => $repository_id,
			'repository'             => $request->repository,
			'branch'                 => $request->configured_branch,
			'private'                => (int) $request->is_private,
			'credential_id'          => $request->credential_id,
			'subdirectory'           => $request->subdirectory,
			'deployment_policy'      => $request->deployment_policy->value,
			'source'                 => $source,
			'source_revision'        => $revision,
		);
	}

	/** @param array<string, mixed> $expected */
	private static function matches_package( Package $package, array $expected ): bool {
		$actual_token = AdoptionIdentity::of( $package );
		$repository   = $package->find_repository();
		$is_private   = $package->get_private();
		$policy       = ( $expected['deployment_policy'] ?? null ) instanceof DeploymentPolicy ? $expected['deployment_policy']->value : ( $expected['deployment_policy'] ?? null );
		$source       = ( $expected['source'] ?? null ) instanceof PackageSource ? $expected['source']->value : ( $expected['source'] ?? null );
		$credential   = $expected['credential_id'] ?? null;
		$subdirectory = $expected['subdirectory'] ?? null;

		return null !== $actual_token
			&& null !== $repository
			&& null !== $is_private
			&& is_string( $expected['adoption_token'] ?? null ) && hash_equals( $expected['adoption_token'], $actual_token )
			&& is_string( $expected['provider'] ?? null ) && $package->get_provider_code() === $expected['provider']
			&& is_string( $expected['provider_repository_id'] ?? null ) && hash_equals( (string) $package->get_provider_repository_id(), $expected['provider_repository_id'] )
			&& is_string( $expected['repository'] ?? null ) && hash_equals( (string) $repository, $expected['repository'] )
			&& is_string( $expected['branch'] ?? null ) && hash_equals( (string) $package->get_branch(), $expected['branch'] )
			&& ( null === $credential || is_string( $credential ) ) && hash_equals( $package->get_credential_id(), (string) $credential )
			&& ( null === $subdirectory || is_string( $subdirectory ) ) && hash_equals( (string) $package->get_subdirectory(), (string) $subdirectory )
			&& ( is_bool( $expected['private'] ?? null ) || is_int( $expected['private'] ?? null ) ) && $is_private === (bool) $expected['private']
			&& is_string( $expected['package_slug'] ?? null ) && hash_equals( $package->get_slug(), $expected['package_slug'] )
			&& is_string( $policy ) && $package->get_deployment_policy()->value === $policy
			&& is_string( $source ) && $package->get_source()->value === $source
			&& is_int( $expected['source_revision'] ?? null ) && $package->get_source_revision() === $expected['source_revision'];
	}
}
