<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseSupport;

final class RuntimeReleaseProvider implements RepositoryProvider, RepositoryReleaseSupport {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	private \Closure $list_releases;
	private \Closure $inspect;
	/** @var \Closure(mixed ...): mixed */
	private \Closure $target_factory;

	public function __construct(
		private string $code = 'gh',
		private string $base_url = 'https://github.com/',
		?callable $list_releases = null,
		?callable $inspect = null,
		?callable $target_factory = null,
		private bool|\Throwable $collision = false
	) {
		$this->list_releases = null === $list_releases
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			? static fn ( string $type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( '101', 'v2.0.0', '2.0.0', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) ) )
			)
			: \Closure::fromCallable( $list_releases );
		$this->inspect = null === $inspect
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			? static fn ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ): RepositoryReleaseInspection => new RepositoryReleaseInspection(
				$release_id,
				$tag,
				'2.0.0',
				str_repeat( 'a', 40 ),
				'plugin' === $type ? 'example' : 'example-theme',
				'plugin' === $type ? 'example.php' : 'style.css',
				'v2:' . str_repeat( 'b', 64 )
			)
			: \Closure::fromCallable( $inspect );
		$this->target_factory = null === $target_factory
			? static fn ( mixed ...$options ): RepositoryReleaseNativeTarget => new RuntimeUpdaterFacade( $options )
			: \Closure::fromCallable( $target_factory );
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( $this->code ), 'Release fixture', $this->base_url, 'Owner' );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return $this->base_url . $repository->locator;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return '' === $tag ? '' : $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $tag );
	}

	public function list_release_candidates( string $package_type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList {
		return ( $this->list_releases )( $package_type, $repository, $channel );
	}

	public function inspect_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection {
		return ( $this->inspect )( $package_type, $repository, $provider_release_id, $tag, $channel );
	}

	public function acquire_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel
	): RepositoryReleaseArtifact {
		unset( $package_type, $repository, $provider_release_id, $tag, $expected_fingerprint, $channel );

		throw new \RuntimeException( 'Archive acquisition is outside this runtime release fixture.' );
	}

	public function acquire_release_one_shot(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseOneShotAcquisition {
		unset( $package_type, $repository, $provider_release_id, $tag, $channel );

		throw new \RuntimeException( 'One-shot acquisition is outside this runtime release fixture.' );
	}

	public function has_registered_native_target( string $package_type, string $installed_identifier ): bool {
		unset( $package_type, $installed_identifier );
		if ( $this->collision instanceof \Throwable ) {
			throw $this->collision;
		}

		return $this->collision;
	}

	public function create_native_target(
		string $package_type,
		RepositoryReference $repository,
		string $metadata_file,
		string $package_root,
		string $installed_identifier,
		string $channel,
		string $deployment_policy
	): RepositoryReleaseNativeTarget {
		$options = array(
			'targetType'        => $package_type,
			'repository'        => $repository,
			'plugin_file'       => $metadata_file,
			'pluginSlug'        => $package_root,
			'installedIdentity' => $installed_identifier,
			'channel'           => $channel,
			'autoUpdatePolicy'  => $deployment_policy,
		);
		if ( 'theme' === $package_type ) {
			$options['stylesheet'] = $installed_identifier;
		}
		$target = ( $this->target_factory )( ...$options );
		if ( ! $target instanceof RepositoryReleaseNativeTarget ) {
			throw new \RuntimeException( 'The fixture native target is invalid.' );
		}

		return $target;
	}
}
