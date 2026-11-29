<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement\Support;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingFacade;
use RAN\Admin\ReleaseManagement\ManagedReleaseBrowser;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RuntimeException;

final class ReleaseTrackingFacadeDouble implements ReleaseTrackingFacade, ManagedReleaseBrowser {
	public string $adoption_scope = '';

	public int $status_reads = 0;

	public int $status_list_reads = 0;

	public int $nonce_action_reads = 0;

	/** @var list<list<mixed>> */
	public array $calls = array();

	/** @var list<string> */
	public array $last_identifiers = array();

	public bool $throw_on_status = false;

	public bool $throw_on_nonce = false;

	public ?RepositoryReleaseCandidateList $candidate_list = null;
	public bool $lookup_rate_limited                       = false;

	public ?string $anonymous_rate_limit_provider = null;
	/** @var array{provider:string,retry_at:int|null} */
	public array $lookup_rate_limit = array(
		'provider' => 'GitHub',
		'retry_at' => null,
	);

	public ?ReleaseTrackingPreflight $candidate_inspection = null;

	public ?ReleaseTrackingPreflight $preflight = null;

	public ?ReleaseTrackingResult $enable_result = null;

	public ?ReleaseTrackingResult $refresh_result = null;

	/** @var list<array{id:int,status:string,reason:string,checked_at:int}> Stored release checks, newest last, as the registrar reads Activity. */
	public array $stored_checks = array();

	public bool $stored_checks_unreadable = false;

	/** @var list<array{id:int,status:string,reason:string,checked_at:int}|false|null> Answers the next reads return first, in order. */
	public array $last_check_answers = array();

	/** @var array{status:string,reason:string}|null|false What a refresh stores: null derives a success from the status, false stores nothing. */
	public array|false|null $refresh_stores = null;

	/** @var null|callable():void */
	public $after_candidate_list = null;

	/** @var null|callable():void */
	public $after_candidate_inspection = null;

	/** @param array<string,ReleaseTrackingStatus> $release_statuses */
	public function __construct(
		private ReleaseTrackingStatus $release_status,
		private array $release_statuses = array()
	) {
	}

	public function status( string $type, string $identifier ): ReleaseTrackingStatus {
		++$this->status_reads;
		if ( $this->throw_on_status ) {
			throw new RuntimeException( 'status-failure' );
		}

		return $this->release_statuses[ $type . '|' . $identifier ] ?? $this->release_status;
	}

	public function statuses( string $type, array $identifiers ): array {
		unset( $type );
		++$this->status_list_reads;
		$this->last_identifiers = $identifiers;
		if ( $this->throw_on_status ) {
			throw new RuntimeException( 'status-list-failure' );
		}

		return array( $this->release_status->identifier() => $this->release_status );
	}

	public function nonce_action(
		string $operation,
		string $type,
		string $identifier,
		int $source_revision,
		string $channel = ''
	): string {
		++$this->nonce_action_reads;
		if ( $this->throw_on_nonce ) {
			throw new RuntimeException( 'nonce-failure' );
		}

		return 'release-tracking-' . $operation . '-' . $type . '-' . $identifier . '-' . $source_revision
			. $this->adoption_scope . ( '' === $channel ? '' : '-' . $channel );
	}

	public function preflight( string $type, string $identifier, int $expected_source_revision, string $channel, string $nonce ): ?ReleaseTrackingPreflight {
		$this->calls[] = array( 'preflight', $type, $identifier, $expected_source_revision, $channel, $nonce );

		return $this->preflight ?? $this->release_status->preflight();
	}

	public function assessment_preflight( string $type, string $identifier, int $expected_source_revision, string $channel, string $nonce ): ?ReleaseTrackingPreflight {
		$this->calls[] = array( 'assessment_preflight', $type, $identifier, $expected_source_revision, $channel, $nonce );

		return $this->release_status->preflight();
	}

	public function list_candidates( string $type, string $identifier, int $expected_source_revision, string $channel, string $nonce ): ?RepositoryReleaseCandidateList {
		$this->calls[] = array( 'list_candidates', $type, $identifier, $expected_source_revision, $channel, $nonce );
		if ( is_callable( $this->after_candidate_list ) ) {
			( $this->after_candidate_list )();
		}

		return $this->candidate_list;
	}

	public function anonymous_rate_limit_provider(): ?string {
		return $this->anonymous_rate_limit_provider;
	}

	/** @return array{provider:string,retry_at:int|null}|null */
	public function lookup_rate_limit(): ?array {
		return $this->lookup_rate_limited ? $this->lookup_rate_limit : null;
	}

	public function set_status( ReleaseTrackingStatus $status ): void {
		$this->release_status = $status;
	}

	public function inspect_candidate( string $type, string $identifier, int $expected_source_revision, string $release_id, string $tag, string $channel, string $nonce ): ?ReleaseTrackingPreflight {
		$this->calls[] = array( 'inspect_candidate', $type, $identifier, $expected_source_revision, $release_id, $tag, $channel, $nonce );
		if ( is_callable( $this->after_candidate_inspection ) ) {
			( $this->after_candidate_inspection )();
		}

		return $this->candidate_inspection;
	}

	/** @param array{identity:string,tag:string,version:string}|null $confirmed_release Confirmed release tuple, when present. */
	public function enable( string $type, string $identifier, int $expected_source_revision, string $channel, string $nonce, string $confirmed_older_release_identity = '', string $confirmed_older_release_tag = '', ?array $confirmed_release = null ): ReleaseTrackingResult {
		$this->calls[] = array( 'enable', $type, $identifier, $expected_source_revision, $channel, $nonce, $confirmed_older_release_identity, $confirmed_older_release_tag, $confirmed_release );

		return $this->enable_result ?? ReleaseTrackingResult::succeeded( 'release_enabled', 'Release tracking enabled.' );
	}

	public function change_channel( string $type, string $identifier, int $expected_source_revision, string $channel, string $nonce ): ReleaseTrackingResult {
		$this->calls[] = array( 'change_channel', $type, $identifier, $expected_source_revision, $channel, $nonce );

		return ReleaseTrackingResult::succeeded( 'release_channel_changed', 'Release track changed.' );
	}

	public function refresh( string $type, string $identifier, int $expected_source_revision, string $nonce ): ReleaseTrackingResult {
		$this->calls[] = array( 'refresh', $type, $identifier, $expected_source_revision, $nonce );
		$result        = $this->refresh_result ?? ReleaseTrackingResult::succeeded( 'release_refreshed', 'Release status refreshed.' );
		// By default a successful check whose status carries a check time stores its row, as the updater's observation does.
		$stored = $this->refresh_stores ?? ( $result->successful() && '' !== $this->release_status->last_checked_at()
			? array(
				'status' => 'succeeded',
				'reason' => $this->release_status->update_available() ? 'update_available' : 'no_newer_candidate',
			)
			: false );
		if ( false !== $stored ) {
			$this->store_check( $stored['status'], $stored['reason'] );
		}

		return $result;
	}

	public function store_check( string $status, string $reason, int $checked_at = 1795000000 ): void {
		$this->stored_checks[] = array(
			'id'         => count( $this->stored_checks ) + 1,
			'status'     => $status,
			'reason'     => $reason,
			'checked_at' => $checked_at,
		);
	}

	/** @return array{id:int,status:string,reason:string,checked_at:int}|false|null */
	public function last_check( string $type, string $identifier ): array|false|null {
		unset( $type, $identifier );
		if ( array() !== $this->last_check_answers ) {
			return array_shift( $this->last_check_answers );
		}
		if ( $this->stored_checks_unreadable ) {
			return false;
		}

		return array() === $this->stored_checks ? null : $this->stored_checks[ count( $this->stored_checks ) - 1 ];
	}

	public function return_to_branch( string $type, string $identifier, int $expected_source_revision, string $nonce ): ReleaseTrackingResult {
		$this->calls[] = array( 'return_to_branch', $type, $identifier, $expected_source_revision, $nonce );

		return ReleaseTrackingResult::succeeded( 'branch_restored', 'Branch management restored.' );
	}
}
