<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement\Support;

use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RuntimeException;
use RAN\Deployment\DeploymentPolicy;

final class ProspectiveReleaseFacadeDouble extends NativeProspectiveReleaseFacade {
	/** @var list<list<mixed>> */
	public array $calls = array();

	/** @var list<string> */
	public array $supported_providers = array( 'gh' );

	/** @var list<string> */
	public array $one_shot_providers = array();

	/** @var array<string, ProspectiveReleaseResult> */
	public array $results = array();

	public string $nonce_failure = '';

	public function __construct() {
	}

	public function nonce_action( string $operation, string $type, ?string $expected_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL, bool $connect = false ): string {
		if ( 'throw' === $this->nonce_failure ) {
			throw new RuntimeException( 'nonce-failure' );
		}
		if ( 'empty' === $this->nonce_failure ) {
			return '';
		}

		unset( $expected_identifier, $initial_policy, $connect );
		return 'prospective-release-' . $operation . '-' . $type;
	}

	public function supported_provider_codes( string $type ): array {
		unset( $type );

		return $this->supported_providers;
	}

	public function one_shot_provider_codes( string $type ): array {
		unset( $type );

		return $this->one_shot_providers;
	}

	/**
	 * @param array<string, mixed> $repository_request
	 */
	public function read_candidates( string $type, array $repository_request, string $channel ): ProspectiveReleaseResult {
		$this->calls[] = array( 'list_candidates', $type, $repository_request, $channel );

		return $this->result( 'list_candidates' );
	}

	public function inspect( string $type, array $repository_request, string $release_id, string $tag, string $channel, ?string $connect_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL ): ProspectiveReleaseResult {
		unset( $connect_identifier, $initial_policy );
		$this->calls[] = array( 'inspect', $type, $repository_request, $release_id, $tag, $channel );

		return $this->result( 'inspect' );
	}

	public function install( string $type, array $repository_request, string $release_id, string $tag, string $expected_fingerprint, string $channel, ?string $expected_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL, bool $connect = false, bool $confirm_older = false, bool $confirm_replace = false ): ProspectiveReleaseResult {
		unset( $expected_identifier, $initial_policy, $connect, $confirm_older, $confirm_replace );
		$this->calls[] = array( 'install', $type, $repository_request, $release_id, $tag, $expected_fingerprint, $channel );

		return $this->result( 'install' );
	}

	private function result( string $operation ): ProspectiveReleaseResult {
		return $this->results[ $operation ] ?? ProspectiveReleaseResult::failure( 'operation_failed' );
	}
}
