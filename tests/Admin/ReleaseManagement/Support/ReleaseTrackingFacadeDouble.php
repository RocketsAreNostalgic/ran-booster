<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement\Support;

use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RuntimeException;

final class ReleaseTrackingFacadeDouble extends NativeReleaseTrackingFacade {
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
	public ?string $lookup_provider_failure       = null;
	/** @var array{provider:string,retry_at:int|null} */
	public array $lookup_rate_limit = array(
		'provider' => 'GitHub',
		'retry_at' => null,
	);

	public ?ReleaseTrackingPreflight $candidate_inspection = null;

	public ?ReleaseTrackingPreflight $preflight = null;

	public ?ReleaseTrackingResult $enable_result = null;

	public ?ReleaseTrackingResult $change_channel_result = null;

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

	/** @var null|callable():void Runs as the refresh ends, where the real facade announces what it stored. */
	public $after_refresh = null;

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

	public function preflight( string $type, string $identifier, int $expected_source_revision, string $channel ): ?ReleaseTrackingPreflight {
		$this->calls[] = array( 'preflight', $type, $identifier, $expected_source_revision, $channel );

		return $this->preflight ?? $this->release_status->preflight();
	}

	public function list_candidates( string $type, string $identifier, int $expected_source_revision, string $channel ): ?RepositoryReleaseCandidateList {
		$this->calls[] = array( 'list_candidates', $type, $identifier, $expected_source_revision, $channel );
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

	public function lookup_provider_failure(): ?string {
		return $this->lookup_provider_failure;
	}

	/** @var list<array{0:string,1:string,2:int,3:string}> */
	public array $manual_policy_calls = array();

	/** @var (\Closure(string,string,int,string):string)|null */
	public ?\Closure $set_manual_policy_handler = null;

	public function set_deployment_policy_manual( string $type, string $identifier, int $revision, string $channel ): string {
		$this->manual_policy_calls[] = array( $type, $identifier, $revision, $channel );
		if ( null !== $this->set_manual_policy_handler ) {
			return ( $this->set_manual_policy_handler )( $type, $identifier, $revision, $channel );
		}
		if ( 'manual' === $this->release_status->deployment_policy() ) {
			return 'unchanged';
		}
		$current              = $this->release_status;
		$this->release_status = new ReleaseTrackingStatus(
			$current->type(),
			$current->identifier(),
			$current->source(),
			$current->source_revision(),
			$current->provider_repository_id(),
			'manual',
			$current->eligibility(),
			$current->preflight(),
			$current->package_root(),
			$current->installed_version(),
			$current->latest_version(),
			$current->update_available(),
			$current->last_checked_at(),
			$current->cooldown_until(),
			$current->failure_code(),
			$current->channel(),
			$current->native_offer_release_id()
		);

		return 'changed';
	}

	public function set_status( ReleaseTrackingStatus $status ): void {
		$this->release_status = $status;
	}

	public function inspect_candidate( string $type, string $identifier, int $expected_source_revision, string $release_id, string $tag, string $channel, bool $on_branch = false ): ?ReleaseTrackingPreflight {
		unset( $on_branch );
		$this->calls[] = array( 'inspect_candidate', $type, $identifier, $expected_source_revision, $release_id, $tag, $channel );
		if ( is_callable( $this->after_candidate_inspection ) ) {
			( $this->after_candidate_inspection )();
		}

		return $this->candidate_inspection;
	}

	/** @param array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}|null $confirmed_release Confirmed release tuple, when present. */
	public function enable( string $type, string $identifier, int $expected_source_revision, string $channel, string $confirmed_older_release_identity = '', string $confirmed_older_release_tag = '', ?array $confirmed_release = null ): ReleaseTrackingResult {
		$this->calls[] = array( 'enable', $type, $identifier, $expected_source_revision, $channel, $confirmed_older_release_identity, $confirmed_older_release_tag, $confirmed_release );

		return $this->enable_result ?? ReleaseTrackingResult::succeeded( 'release_enabled', 'Release tracking enabled.' );
	}

	public function change_channel( string $type, string $identifier, int $expected_source_revision, string $channel ): ReleaseTrackingResult {
		$this->calls[] = array( 'change_channel', $type, $identifier, $expected_source_revision, $channel );

		return $this->change_channel_result ?? ReleaseTrackingResult::succeeded( 'release_channel_changed', 'Release track changed.' );
	}

	public function refresh_after_save( string $type, string $identifier, int $expected_source_revision ): ReleaseTrackingResult {
		return $this->refresh( $type, $identifier, $expected_source_revision );
	}

	public function refresh( string $type, string $identifier, int $expected_source_revision ): ReleaseTrackingResult {
		$this->calls[] = array( 'refresh', $type, $identifier, $expected_source_revision );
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
		if ( null !== $this->after_refresh ) {
			( $this->after_refresh )();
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

	/** @var array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}|null */
	public ?array $return_preview_result = null;

	public bool $return_provider_available = true;

	public bool $unresolved_attempt = false;

	public bool $throw_on_unresolved_attempt = false;

	/** @var array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}|null */
	public ?array $return_lookup_result = null;

	/** @var array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null */
	public ?array $last_confirmed_return = null;

	public function return_provider_available( string $type, string $identifier ): bool {
		unset( $type, $identifier );
		return $this->return_provider_available;
	}

	public function has_unresolved_attempt( string $type, string $identifier ): bool {
		unset( $type, $identifier );
		if ( $this->throw_on_unresolved_attempt ) {
			throw new RuntimeException( 'attempt-check-failure' );
		}

		return $this->unresolved_attempt;
	}

	/**
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function preview_return_to_branch( string $type, string $identifier, int $expected_source_revision, string $target_branch ): array {
		$this->calls[] = array( 'preview_return_to_branch', $type, $identifier, $expected_source_revision, $target_branch );

		return $this->return_preview_result ?? array(
			'successful'        => true,
			'code'              => 'ready',
			'branch'            => '' === $target_branch ? 'main' : $target_branch,
			'commit'            => 'abcdef1234567890abcdef1234567890abcdef12',
			'branch_version'    => '1.2.0',
			'installed_version' => '1.0.0',
			'relationship'      => 'newer',
		);
	}

	/**
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function lookup_return_branch( string $type, string $identifier, int $expected_source_revision, string $target_branch ): array {
		$this->calls[] = array( 'lookup_return_branch', $type, $identifier, $expected_source_revision, $target_branch );

		return $this->return_lookup_result ?? array(
			'successful'   => true,
			'code'         => 'ready',
			'branch'       => '' === $target_branch ? 'main' : $target_branch,
			'commit'       => 'abcdef1234567890abcdef1234567890abcdef12',
			'short_commit' => 'abcdef1',
			'is_default'   => '' === $target_branch,
		);
	}

	/** @var array{checked_at:int,channel:'stable'|'prerelease',release_tag:string,release_version:string,passed_count:int,total_count:int,is_ready:bool,gates:list<array{key:string,label:string,state:'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',passed:bool,message:string,fix_url:?string,fix_label:?string}>}|null */
	public ?array $kept_switch_check = null;

	/** @var array<string, mixed>|null */
	public ?array $switch_check_result = null;

	/** @return array{checked_at:int,channel:'stable'|'prerelease',release_tag:string,release_version:string,passed_count:int,total_count:int,is_ready:bool,gates:list<array{key:string,label:string,state:'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',passed:bool,message:string,fix_url:?string,fix_label:?string}>}|null */
	public function read_switch_readiness_check( string $type, string $identifier ): ?array {
		unset( $type, $identifier );

		return $this->kept_switch_check;
	}

	/**
	 * @param array<string, mixed>                        $record
	 * @param array{target: string, profile: string}|null $expected_context
	 */
	public function save_switch_readiness_check(
		string $type,
		string $identifier,
		array $record,
		?int $expected_source_revision = null,
		?array $expected_context = null
	): void {
		$this->calls[]           = array( 'save_switch_check', $type, $identifier, $expected_source_revision, $expected_context );
		$normalized              = \RAN\WordPress\SwitchToReleasesCheckStore::normalize_record( $record );
		$this->kept_switch_check = $normalized;
	}

	/** @return array<string, mixed> */
	public function check_switch_readiness( string $type, string $identifier, int $expected_source_revision, string $channel ): array {
		$this->calls[] = array( 'check_switch_readiness', $type, $identifier, $expected_source_revision, $channel );

		return $this->switch_check_result ?? array(
			'successful'      => true,
			'code'            => 'ready',
			'cooldown_active' => false,
			'record'          => $this->kept_switch_check,
		);
	}

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null $confirmed_return
	 */
	public function return_to_branch( string $type, string $identifier, int $expected_source_revision, ?array $confirmed_return = null ): ReleaseTrackingResult {
		$this->calls[]               = array( 'return_to_branch', $type, $identifier, $expected_source_revision );
		$this->last_confirmed_return = $confirmed_return;

		return ReleaseTrackingResult::succeeded( 'branch_restored', 'Branch management restored.' );
	}
}
