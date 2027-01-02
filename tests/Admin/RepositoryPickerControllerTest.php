<?php
/**
 * Unit tests for RepositoryPickerController browse, lookup, credential-authority, and HTMX rendering flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\RepositoryPickerController;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseMode;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\StubRepositoryProvider;
use RuntimeException;

/**
 * Verifies RepositoryPickerController request routing, credential enforcement, failure redaction, and HTMX rendering.
 *
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
final class RepositoryPickerControllerTest extends TestCase {

	use AssertsExceptions;
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

	private InMemoryPublicRepositoryLookupProfileStore $public_lookup_profiles;

	#[Before]
	protected function set_up(): void {
		$this->start_log_capture();
		$_POST                        = array();
		$this->public_lookup_profiles = new InMemoryPublicRepositoryLookupProfileStore();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
	}

	#[After]
	protected function tear_down(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_repository_admin_translations'] );
		$this->stop_log_capture();
	}

	public function test_accessible_browse_routing_credential_requirement_and_fail_closed_provider_guards(): void {
		// 1. Routes to selected provider & credential, requires explicit credential (even if named 'all').
		$provider = $this->browser_provider(
			'bb',
			array( $this->descriptor( 'bb', 'workspace/repository', id: 'provider-id-42', is_private: true, branch: 'trunk', credential_id: 'all' ) )
		);
		$ctrl     = $this->controller( $provider, array( 'all' ) );
		$result   = $this->post_handle( $ctrl, 'bb', 'accessible', array( 'credential_id' => 'all' ) );
		self::assertTrue( $result['success'] );
		self::assertSame( 'bb', $result['data']['repositories'][0]['provider'] );
		self::assertSame( 'workspace/repository', $result['data']['repositories'][0]['locator'] );
		self::assertSame( 'repository', $result['data']['repositories'][0]['package_slug'] );
		self::assertSame( 'all', $provider->requests[0]->get_credential_id() );

		self::assert_error_response( $this->post_handle( $ctrl, 'bb', 'accessible' ), 400 );
		self::assertCount( 1, $provider->requests );

		// 2. Provider without browsing capability fails closed with 501.
		$non_browser = new StubRepositoryProvider( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		self::assert_error_response(
			$this->post_handle( $this->controller( $non_browser ), 'gh', 'accessible' ),
			501,
			error_message: 'The selected Git provider does not support repository browsing.'
		);

		// 3. Unavailable provider never falls back; reactivation restores browsing.
		$github = $this->browser_provider( 'gh' );
		self::assert_error_response(
			$this->post_handle( $this->controller( $github ), 'temporarily-offline', 'accessible', array( 'credential_id' => 'fixture-profile' ) ),
			400,
			error_message: 'The selected Git provider is not available.'
		);
		self::assertSame( array(), $github->requests );
		$restored = $this->browse_accessible(
			$this->browser_provider( 'temporarily-offline', array( $this->descriptor( 'temporarily-offline', 'owner/repository', id: 'stable-repository-id' ) ) )
		);
		self::assertTrue( $restored['success'] );
		self::assertSame( 'stable-repository-id', $restored['data']['repositories'][0]['provider_repository_id'] );

		// 4. Cross-provider descriptor mismatch fails closed with 502 and omits repositories.
		$mismatched = $this->browse_accessible( $this->browser_provider( 'bb', array( $this->descriptor( 'gh', 'owner/repository', id: '1001' ) ) ) );
		self::assert_error_response( $mismatched, 502, error_message: 'Repository browsing failed. Please try again.' );
		self::assertArrayNotHasKey( 'repositories', $mismatched['data'] );
	}

	public function test_accessible_browse_owner_filter_matches_nested_group_prefixes_on_segment_boundaries(): void {
		$provider   = $this->browser_provider(
			'gl',
			array(
				$this->descriptor( 'gl', 'group/subgroup/project-a', id: 'id-1', is_private: true, credential_id: 'gl-cred' ),
				$this->descriptor( 'gl', 'Group/Subgroup/deep/project-b', id: 'id-2', is_private: true, credential_id: 'gl-cred' ),
				$this->descriptor( 'gl', 'group/subgroup-2/project-c', id: 'id-3', is_private: true, credential_id: 'gl-cred' ),
				$this->descriptor( 'gl', 'group/other/project-d', id: 'id-4', is_private: true, credential_id: 'gl-cred' ),
			)
		);
		$controller = $this->controller( $provider, array( 'gl-cred' ) );
		$expected   = array( 'Group/Subgroup/deep/project-b', 'group/subgroup/project-a' );

		foreach ( array(
			'group/subgroup'  => $expected,
			'group/subgroup/' => $expected,
			'/'               => array(),
		) as $owner => $expected_locators ) {
			$result = $this->post_handle(
				$controller,
				'gl',
				'accessible',
				array(
					'credential_id' => 'gl-cred',
					'owner'         => $owner,
				)
			);
			self::assertTrue( $result['success'], $owner );
			self::assertSame( $expected_locators, array_column( $result['data']['repositories'], 'locator' ), $owner );
		}
	}

	/** @return array<string, array{?bool, ?string, list<string>, array<string, string>, ?string}> */
	public static function public_browse_credential_resolution_cases(): array {
		return array(
			'anonymous browser without public browse metadata' => array( null, null, array(), array(), null ),
			'configured site lookup credential' => array( true, 'Public_Profile', array( 'Public_Profile' ), array(), 'Public_Profile' ),
			'missing site lookup credential'    => array( true, null, array(), array(), null ),
			'stale site lookup credential'      => array( true, 'missing_profile', array(), array(), null ),
			'retired per-form public lookup fields ignored' => array(
				true,
				null,
				array( 'Public_Profile' ),
				array(
					'public_lookup_identity'   => 'profile',
					'public_lookup_profile_id' => 'Public_Profile',
				),
				null,
			),
		);
	}

	/**
	 * @param list<string>          $profile_ids
	 * @param array<string, string> $extra_post
	 */
	#[DataProvider( 'public_browse_credential_resolution_cases' )]
	public function test_public_browse_credential_resolution(
		?bool $supports_public_default,
		?string $configured_profile,
		array $profile_ids,
		array $extra_post,
		?string $expected_credential_id
	): void {
		$provider = $this->browser_provider( 'gh', array(), $supports_public_default );
		$this->public_lookup_profiles->set( 'gh', $configured_profile );

		$result = $this->post_handle(
			$this->controller( $provider, $profile_ids ),
			'gh',
			'public',
			array_merge( array( 'owner' => 'RocketsAreNostalgic' ), $extra_post )
		);

		self::assertTrue( $result['success'] );
		self::assertCount( 1, $provider->requests );
		self::assertSame( 'RocketsAreNostalgic', $provider->requests[0]->get_owner() );
		self::assertSame( $expected_credential_id, $provider->requests[0]->get_credential_id() );
		self::assertArrayNotHasKey( 'public_lookup_profile_id', $result['data'] );
	}

	public function test_credentialed_browsing_enforces_secret_authority_sidecar_integrity_and_public_leak_guards(): void {
		// 1. Missing activate_plugins blocks credentialed browse (403 + log) while keeping public browse anonymous.
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$this->public_lookup_profiles->set( 'gh', 'Public_Profile' );
		try {
			$provider = $this->browser_provider( 'gh' );
			self::assert_error_response(
				$this->browse_accessible( $provider, 'Public_Profile' ),
				403,
				error_message: 'You are not allowed to browse with saved credentials.'
			);
			self::assertSame( array(), $provider->requests );
			self::assertSame(
				array( '[ran-booster] Repository browse refused. {"operation":"repository_browse","provider":"gh","outcome_code":"credential_authority_missing"}' ),
				$this->captured_log_lines()
			);

			$anonymous = $this->browser_provider( 'gh', array(), true );
			$public    = $this->post_handle( $this->controller( $anonymous, array( 'Public_Profile' ) ), 'gh', 'public', array( 'owner' => 'RocketsAreNostalgic' ) );
			self::assertTrue( $public['success'] );
			self::assertNull( $anonymous->requests[0]->get_credential_id() );

			// Public browse with an explicitly chosen credential also requires activate_plugins.
			self::assert_error_response(
				$this->post_handle(
					$this->controller( $anonymous, array( 'Public_Profile' ) ),
					'gh',
					'public',
					array(
						'owner'         => 'RocketsAreNostalgic',
						'credential_id' => 'Public_Profile',
					)
				),
				403,
				error_message: 'You are not allowed to browse with saved credentials.'
			);
			self::assertCount( 1, $anonymous->requests );
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		}

		// 2. Unreadable sidecar blocks both accessible and public-with-lookup-profile before provider calls without leaking path.
		$this->public_lookup_profiles->set( 'gh', 'broken-profile' );
		foreach ( array( 'accessible', 'public' ) as $mode ) {
			$provider = $this->browser_provider( 'gh', array(), 'public' === $mode ? true : null );
			$result   = $this->post_handle(
				$this->controller( $provider, array( 'broken-profile' ), true ),
				'gh',
				$mode,
				array(
					'credential_id' => 'accessible' === $mode ? 'broken-profile' : '',
					'owner'         => 'RocketsAreNostalgic',
				)
			);
			self::assert_error_response( $result, 409, message: $mode );
			self::assertStringContainsString( 'Restore the matching sidecar and site key', $result['data']['message'] );
			self::assertStringNotContainsString( '/private/path-canary', $result['data']['message'] );
			self::assertSame( array(), $provider->requests );
		}

		// 3. Public browse rejects private or credential-bearing descriptors with 502.
		$this->public_lookup_profiles->set( 'gh', 'public-lookup' );
		foreach ( array( 'private', 'credential' ) as $case ) {
			$provider = $this->browser_provider(
				'gh',
				array( $this->descriptor( 'gh', 'owner/repository', is_private: 'private' === $case, credential_id: 'credential' === $case ? 'public-lookup' : null ) ),
				true
			);
			$result   = $this->post_handle( $this->controller( $provider, array( 'public-lookup' ) ), 'gh', 'public', array( 'owner' => 'owner' ) );
			self::assert_error_response( $result, 502, message: $case );
			self::assertArrayNotHasKey( 'repositories', $result['data'], $case );
		}
	}

	public function test_an_anonymous_public_rate_limit_pauses_anonymous_browsing_and_carries_its_facts(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$provider   = $this->browser_provider(
				'gh',
				static fn (): RepositoryBrowseResult => throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', retry_after: 3540 ) )
			);
			$controller = $this->controller( $provider, array( 'fixture-profile' ) );

			$first    = $this->post_handle( $controller, 'gh', 'public', array( 'owner' => 'RocketsAreNostalgic' ) );
			$retry_at = $first['data']['rate_limit']['retry_at'] ?? null;
			self::assertFalse( $first['success'] );
			self::assertSame( 'GitHub is limiting lookups from this site. Try again in about 59 minutes.', $first['data']['message'] );
			self::assertSame( 'GitHub', $first['data']['rate_limit']['provider'] ?? null );
			self::assertIsInt( $retry_at );
			self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

			$second = $this->post_handle( $controller, 'gh', 'public', array( 'owner' => 'RocketsAreNostalgic' ) );
			self::assertCount( 1, $provider->requests );
			self::assertSame( 429, $second['status'] );
			self::assertSame(
				array(
					'provider' => 'GitHub',
					'retry_at' => $retry_at,
				),
				$second['data']['rate_limit']
			);

			// Credentialed browse is never paused and never records a cooldown.
			$GLOBALS['ran_booster_cooldown_transients'] = array();
			$this->post_handle( $controller, 'gh', 'accessible', array( 'credential_id' => 'fixture-profile' ) );
			self::assertCount( 2, $provider->requests );
			self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'] );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	/** @return array<string, array{ProviderFailure, int, string}> */
	public static function carried_failure_provider(): array {
		return array(
			'rate limit with a retry time' => array( new ProviderFailure( 'rate_limited', retry_after: 120 ), 429, 'GitHub is limiting lookups from this site. Try again in about 2 minutes.' ),
			'expired credential'           => array( new ProviderFailure( 'credential_expired' ), 401, 'Fixture credential has expired. Replace it, or choose another.' ),
			'under-scoped credential'      => array( new ProviderFailure( 'permission_denied', 403 ), 403, 'The credential lacks permission for this request.' ),
			'dns failure'                  => array( new ProviderFailure( 'dns_failed' ), 504, 'This site could not look up the Git provider host.' ),
			'blocked by the site'          => array( new ProviderFailure( 'blocked_by_site' ), 504, 'This site blocks outbound requests to the Git provider.' ),
			'store failure'                => array( new ProviderFailure( 'credential_store_unavailable' ), 503, 'Booster could not read the saved credential.' ),
		);
	}

	#[DataProvider( 'carried_failure_provider' )]
	public function test_a_carried_provider_failure_is_worded_by_core_and_never_echoes_provider_text( ProviderFailure $failure, int $status, string $message ): void {
		$provider = $this->browser_provider( 'gh', static fn (): RepositoryBrowseResult => throw new ProviderRequestFailed( $failure ) );
		$result   = $this->browse_accessible( $provider );

		self::assert_error_response( $result, $status, error_message: $message );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assert_contains_all(
			$lines[0],
			array(
				'"reason":"' . $failure->reason . '"',
				'"operation":"repository_browse","provider":"gh"',
				'"exception_class":"RAN\\\\RepositoryProvider\\\\ProviderRequestFailed"',
			)
		);
	}

	public function test_legacy_exceptions_redact_upstream_and_secret_text_and_partial_results_use_translated_core_copy(): void {
		// 1. Legacy 429 omits upstream/header/token text and populates rate_limit metadata.
		$rate_limited = $this->browse_accessible(
			$this->browser_provider(
				'gh',
				static fn (): RepositoryBrowseResult => throw new RuntimeException( 'upstream-response-canary; Retry-After: header-canary; token-canary', 429 )
			)
		);
		self::assert_error_response(
			$rate_limited,
			429,
			error_message: 'GitHub is limiting lookups from this site. Try again later.',
			extra: array(
				'rate_limit' => array(
					'provider' => 'GitHub',
					'retry_at' => null,
				),
			)
		);
		self::assert_omits_all( $rate_limited['data']['message'], array( 'upstream-response-canary', 'header-canary', 'token-canary' ) );

		// 2. Legacy 404 with secret-bearing text strips both response and log output.
		$this->stop_log_capture();
		$this->start_log_capture();
		$not_found = $this->browse_accessible(
			$this->browser_provider(
				'gh',
				static fn (): RepositoryBrowseResult => throw new RuntimeException( 'sentinel-provider-message ghp_' . str_repeat( 'a', 20 ), 404 )
			)
		);
		self::assert_error_response( $not_found, 404, error_message: 'The requested repository owner could not be found.' );
		self::assertStringNotContainsString( 'sentinel-provider-message', implode( ' ', array_map( 'strval', $not_found['data'] ) ) );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"repository_not_found_or_no_access","http_status":404', $lines[0] );
		self::assert_omits_all( $lines[0], array( 'sentinel-provider-message', 'ghp_' ) );

		// 3. Partial browse results use fixed safe & translated Core message.
		$partial = $this->browse_accessible(
			$this->browser_provider( 'gh', new RepositoryBrowseResult( array( $this->descriptor( 'gh', 'owner/repository' ) ), RepositoryBrowseResult::RATE_LIMIT ) ),
			'profile'
		);
		self::assertTrue( $partial['success'] );
		self::assertTrue( $partial['data']['partial'] );
		self::assertSame(
			'Some repositories are shown. GitHub is limiting lookups from this site. Try again later for a complete list.',
			$partial['data']['message']
		);

		$GLOBALS['ran_booster_repository_admin_translations'] = array(
			'ran-booster' => array(
				'Some repositories are shown. %s is limiting lookups from this site. Try again later for a complete list.' => 'Les dépôts affichés sont incomplets.',
			),
		);
		$translated = $this->browse_accessible( $this->browser_provider( 'gh', new RepositoryBrowseResult( array(), RepositoryBrowseResult::RATE_LIMIT ) ), 'profile' );
		self::assertTrue( $translated['success'] );
		self::assertSame( 'Les dépôts affichés sont incomplets.', $translated['data']['message'] );
	}

	public function test_lookup_precedence_post_wiring_and_fail_closed_private_and_404_guards(): void {
		$provider = $this->lookup_provider(
			'gh',
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor(
				'gh',
				$request->locator,
				'my-plugin',
				'repo-99',
				null !== $request->credential_id && ! $request->public_only,
				credential_id: $request->credential_id
			),
			true
		);
		$this->public_lookup_profiles->set( 'gh', 'site_lookup' );
		$controller = $this->controller( $provider, array( 'site_lookup', 'chosen_cred' ) );

		// 1. Chosen credential wins over site lookup; POST handle() forwards credential & private flag.
		$with_chosen = $this->post_handle(
			$controller,
			'gh',
			'lookup',
			array(
				'repository'    => 'acme/private-plugin',
				'credential_id' => 'chosen_cred',
			)
		);
		self::assertTrue( $with_chosen['success'] );
		self::assertSame( 'lookup', $with_chosen['data']['mode'] );
		self::assertSame( 'Repository found.', $with_chosen['data']['message'] );
		self::assertTrue( $with_chosen['data']['repository']['private'] );
		self::assertSame( 'chosen_cred', $with_chosen['data']['repository']['credential_id'] );
		self::assertSame( 'chosen_cred', $provider->lookups[0]->credential_id );
		self::assertFalse( $provider->lookups[0]->public_only );

		// 2. Site lookup credential runs with public_only=true; without it runs anonymously.
		$with_site_lookup = $controller->dispatch( 'gh', 'lookup', '', 'acme/public-plugin', '' );
		self::assertTrue( $with_site_lookup['success'] );
		self::assertSame( 'site_lookup', $provider->lookups[1]->credential_id );
		self::assertTrue( $provider->lookups[1]->public_only );

		$this->public_lookup_profiles->set( 'gh', null );
		$anonymous = $this->post_handle( $controller, 'gh', 'lookup', array( 'repository' => 'acme/public-plugin' ) );
		self::assertTrue( $anonymous['success'] );
		self::assertFalse( $anonymous['data']['repository']['private'] );
		self::assertNull( $provider->lookups[2]->credential_id );
		self::assertFalse( $provider->lookups[2]->public_only );

		// 3. 404 with chosen credential never falls back to anonymous.
		$missing_provider = $this->lookup_provider(
			'gh',
			static fn (): RepositoryDescriptor => throw new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access', 404 ) ),
			true
		);
		self::assert_error_response(
			$this->controller( $missing_provider, array( 'chosen_cred' ) )->dispatch( 'gh', 'lookup', '', 'acme/secret-repo', 'chosen_cred' ),
			404,
			'repository_not_found_or_no_access',
			'repository',
			extra: array( 'credential_id' => 'chosen_cred' )
		);
		self::assertCount( 1, $missing_provider->lookups );

		// 4. Private repository seen by site lookup credential is masked as 404 without returning descriptor.
		$this->public_lookup_profiles->set( 'gh', 'site_lookup' );
		$leaking_provider = $this->lookup_provider(
			'gh',
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( 'gh', $request->locator, 'private-plugin', 'repo-7', true, credential_id: 'site_lookup' ),
			true
		);
		$masked           = $this->controller( $leaking_provider, array( 'site_lookup' ) )->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', '' );
		self::assert_error_response( $masked, 404, 'repository_not_found_or_no_access', 'repository' );
		self::assertArrayNotHasKey( 'repository', $masked['data'] );
	}

	public function test_lookup_401_and_expired_credentials_bind_to_credential_field_and_honor_utc_date_boundary(): void {
		// 1. Locally expired credential stops before calling provider.
		$unused = $this->lookup_provider(
			'gh',
			static fn (): RepositoryDescriptor => throw new RuntimeException( 'Provider must not be called for a locally expired credential.' ),
			true
		);
		self::assert_error_response(
			$this->expired_controller( $unused )->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'expired_cred' ),
			401,
			'credential_expired',
			'credential',
			extra: array(
				'credential_id'       => 'expired_cred',
				'credential_label'    => 'Release token',
				'credential_editable' => true,
				'expired_on'          => '2025-01-15',
			)
		);
		self::assertCount( 0, $unused->lookups );

		// 2. Provider 401 maps to field='credential' with label.
		$rejected = $this->lookup_provider(
			'gh',
			static fn (): RepositoryDescriptor => throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) ),
			true
		);
		self::assert_error_response(
			$this->controller( $rejected, array( 'bad_cred' ) )->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'bad_cred' ),
			401,
			'credential_rejected',
			'credential',
			extra: array(
				'credential_id'       => 'bad_cred',
				'credential_label'    => 'Fixture credential',
				'credential_editable' => true,
			)
		);

		// 3. Date-only expiry allows same day UTC and rejects next day UTC without calling provider.
		$ok_provider = $this->lookup_provider(
			'gh',
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( 'gh', $request->locator, 'private-plugin', '101', true, credential_id: $request->credential_id ),
			true
		);
		$now         = new DateTimeImmutable( '2026-07-23T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$controller  = $this->controller(
			$ok_provider,
			array( 'same_day_cred' => $this->credential_profile( 'gh', 'same_day_cred', 'Release token', true, '2026-07-23' ) ),
			observations: new InMemoryCredentialExpiryObservationStore(),
			clock: static function () use ( &$now ): DateTimeImmutable {
				return $now;
			}
		);
		self::assertTrue( $controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'same_day_cred' )['success'] );
		$now = new DateTimeImmutable( '2026-07-23T23:59:59Z', new DateTimeZone( 'UTC' ) );
		self::assertTrue( $controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'same_day_cred' )['success'] );
		self::assertCount( 2, $ok_provider->lookups );

		$now = new DateTimeImmutable( '2026-07-24T00:00:00Z', new DateTimeZone( 'UTC' ) );
		self::assert_error_response(
			$controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'same_day_cred' ),
			401,
			'credential_expired',
			extra: array( 'expired_on' => '2026-07-23' )
		);
		self::assertCount( 2, $ok_provider->lookups );
	}

	public function test_lookup_validates_repository_format_and_preserves_bitbucket_403_and_rate_limit_without_fallthrough(): void {
		$provider   = $this->lookup_provider(
			'bb',
			static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => throw new ProviderRequestFailed(
				match ( $request->locator ) {
					'ws/forbidden' => new ProviderFailure( 'permission_denied', 403 ),
					'ws/limited'   => new ProviderFailure( 'rate_limited', 429, retry_after: 120 ),
					default        => new ProviderFailure( 'http_timeout', 504 ),
				}
			),
			false
		);
		$controller = $this->controller( $provider, array( 'bb_cred' ) );

		foreach ( array( 'owner-only', 'a//b', '../repo', 'owner/bad space' ) as $invalid ) {
			self::assert_error_response( $controller->dispatch( 'bb', 'lookup', '', $invalid, '' ), 400, 'invalid_repository_format', 'repository', message: $invalid );
		}
		self::assertCount( 0, $provider->lookups );

		$forbidden = $controller->dispatch( 'bb', 'lookup', '', 'ws/forbidden', 'bb_cred' );
		self::assert_error_response( $forbidden, 403, 'permission_denied' );
		self::assertArrayNotHasKey( 'field', $forbidden['data'] );

		$limited = $controller->dispatch( 'bb', 'lookup', '', 'ws/limited', 'bb_cred' );
		self::assert_error_response( $limited, 429, 'rate_limited' );
		self::assertArrayHasKey( 'rate_limit', $limited['data'] );

		self::assert_error_response( $controller->dispatch( 'bb', 'lookup', '', 'ws/unreachable', 'bb_cred' ), 504, 'http_timeout' );
		self::assertCount( 3, $provider->lookups );
	}

	/** @return array<string, array{string, ?bool, string, string, string, string, ?string}> */
	public static function owner_query_with_chosen_credential_cases(): array {
		return array(
			'credentialed public browse supported' => array( 'gh', true, 'outside-owner', 'scoped_cred', 'public-plugin', 'pub-1', 'scoped_cred' ),
			'null public browse metadata falls back to anonymous' => array( 'bb', null, 'public-ws', 'bb_cred', 'public-theme', 'bb-pub-1', null ),
		);
	}

	#[DataProvider( 'owner_query_with_chosen_credential_cases' )]
	public function test_owner_query_with_chosen_credential_lists_that_owners_public_repositories(
		string $provider_code,
		?bool $supports_public_default,
		string $owner,
		string $credential_id,
		string $slug,
		string $repo_id,
		?string $expected_credential_id
	): void {
		$provider = $this->browser_provider(
			$provider_code,
			fn ( RepositoryBrowseRequest $request ): RepositoryBrowseResult => new RepositoryBrowseResult(
				array( $this->descriptor( $provider_code, $request->get_owner() . '/' . $slug, $slug, $repo_id ) )
			),
			$supports_public_default
		);
		$result   = $this->controller( $provider, array( $credential_id ) )->dispatch( $provider_code, 'public', $owner, '', $credential_id );

		self::assertTrue( $result['success'] );
		self::assertSame( 200, $result['status'] );
		self::assertSame( RepositoryBrowseMode::PUBLIC_OWNER, $provider->requests[0]->get_mode() );
		self::assertSame( $expected_credential_id, $provider->requests[0]->get_credential_id() );
		self::assertSame( $owner . '/' . $slug, $result['data']['repositories'][0]['locator'] );
	}

	public function test_accessible_owner_lookup_merges_deduplicates_and_handles_external_and_error_cases(): void {
		// 1. Merges accessible + public_owner, deduplicates by locator & provider_repository_id (accessible wins), sorts.
		$provider = $this->dual_mode_provider(
			array(
				$this->descriptor( 'gh', 'Acme/private-plugin', id: 'id-private', is_private: true, credential_id: 'team_cred' ),
				$this->descriptor( 'gh', 'acme/shared-repo', id: 'id-shared', credential_id: 'team_cred' ),
				$this->descriptor( 'gh', 'acme/renamed-private', id: 'id-renamed', is_private: true, branch: 'trunk', credential_id: 'team_cred' ),
				$this->descriptor( 'gh', 'other-org/secret-theme', id: 'id-other', is_private: true, credential_id: 'team_cred' ),
			),
			array(
				$this->descriptor( 'gh', 'acme/alpha-public', id: 'id-alpha' ),
				$this->descriptor( 'gh', 'ACME/Shared-Repo', 'shared-repo', 'id-shared-alt', branch: 'develop' ),
				$this->descriptor( 'gh', 'acme/old-locator-name', id: 'id-renamed' ),
				$this->descriptor( 'gh', 'acme/zebra-public', id: 'id-zebra' ),
			)
		);
		$result   = $this->controller( $provider, array( 'team_cred' ) )->dispatch( 'gh', 'accessible', 'ACME', '', 'team_cred' );
		self::assertTrue( $result['success'] );
		self::assertFalse( $result['data']['partial'] );
		self::assertSame( array( RepositoryBrowseMode::ACCESSIBLE, RepositoryBrowseMode::PUBLIC_OWNER ), array_map( static fn ( RepositoryBrowseRequest $r ): RepositoryBrowseMode => $r->get_mode(), $provider->requests ) );

		$repos = $result['data']['repositories'];
		self::assertSame(
			array( 'acme/alpha-public', 'Acme/private-plugin', 'acme/renamed-private', 'acme/shared-repo', 'acme/zebra-public' ),
			array_column( $repos, 'locator' )
		);
		self::assertTrue( $repos[1]['private'] );
		self::assertTrue( $repos[2]['private'] );
		self::assertSame( 'id-shared', $repos[3]['provider_repository_id'] );
		self::assertSame( 'team_cred', $repos[3]['credential_id'] );
		self::assertFalse( $repos[0]['private'] );
		self::assertNull( $repos[0]['credential_id'] );

		// 2. External public owner returned via public_owner when accessible has 0 matches for that owner.
		$external = $this->controller(
			$this->dual_mode_provider(
				array( $this->descriptor( 'gh', 'my-org/private-plugin', id: '10', is_private: true, credential_id: 'team_cred' ) ),
				array( $this->descriptor( 'gh', 'WordPress/gutenberg', id: '20', branch: 'trunk' ) )
			),
			array( 'team_cred' )
		)->dispatch( 'gh', 'accessible', 'WordPress', '', 'team_cred' );
		self::assertTrue( $external['success'] );
		self::assertSame( array( 'WordPress/gutenberg' ), array_column( $external['data']['repositories'], 'locator' ) );

		// 3. Public-owner failure modes: missing owner 404, private-only owner succeeds, rate-limit marks partial, auth 401 rethrows.
		$dispatch_with_public_failure = function ( string $accessible_locator, string $owner, ProviderFailure $public_failure ): array {
			$p = $this->dual_mode_provider(
				array( $this->descriptor( 'gh', $accessible_locator, id: '1', is_private: true, credential_id: 'team_cred' ) ),
				static fn (): RepositoryBrowseResult => throw new ProviderRequestFailed( $public_failure )
			);
			return $this->controller( $p, array( 'team_cred' ) )->dispatch( 'gh', 'accessible', $owner, '', 'team_cred' );
		};
		self::assert_error_response( $dispatch_with_public_failure( 'other/repo', 'missing-owner', new ProviderFailure( 'owner_not_found', 404 ) ), 404, 'owner_not_found' );

		$private_only = $dispatch_with_public_failure( 'private-org/secret', 'private-org', new ProviderFailure( 'owner_not_found', 404 ) );
		self::assertTrue( $private_only['success'] );
		self::assertFalse( $private_only['data']['partial'] );
		self::assertSame( array( 'private-org/secret' ), array_column( $private_only['data']['repositories'], 'locator' ) );

		$partial = $dispatch_with_public_failure( 'acme/private-plugin', 'acme', new ProviderFailure( 'rate_limited', 429, retry_after: 120 ) );
		self::assertTrue( $partial['success'] );
		self::assertTrue( $partial['data']['partial'] );
		self::assertSame( array( 'acme/private-plugin' ), array_column( $partial['data']['repositories'], 'locator' ) );

		self::assert_error_response( $dispatch_with_public_failure( 'acme/private-plugin', 'acme', new ProviderFailure( 'credential_rejected', 401 ) ), 401, 'credential_rejected', 'credential' );
	}

	public function test_accessible_owner_lookup_fails_closed_for_bad_credentials_and_leaked_public_descriptors(): void {
		$unused = $this->browser_provider(
			'gh',
			static fn (): RepositoryBrowseResult => throw new RuntimeException( 'Provider must not be called.' ),
			true
		);
		self::assert_error_response( $this->controller( $unused )->dispatch( 'gh', 'accessible', 'acme', '', 'deleted_cred' ), 400, 'credential_missing', 'credential' );
		self::assert_error_response( $this->expired_controller( $unused )->dispatch( 'gh', 'accessible', 'acme', '', 'expired_cred' ), 401, 'credential_expired', 'credential' );
		self::assertCount( 0, $unused->requests );

		$rejected = $this->browser_provider(
			'gh',
			static fn (): RepositoryBrowseResult => throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) ),
			true
		);
		self::assert_error_response( $this->controller( $rejected, array( 'revoked_cred' ) )->dispatch( 'gh', 'accessible', 'acme', '', 'revoked_cred' ), 401, 'credential_rejected', 'credential' );
		self::assertCount( 1, $rejected->requests );
		self::assertSame( RepositoryBrowseMode::ACCESSIBLE, $rejected->requests[0]->get_mode() );

		foreach ( array( 'private', 'credential' ) as $case ) {
			$provider = $this->dual_mode_provider(
				array( $this->descriptor( 'gh', 'acme/private-plugin', id: '1', is_private: true, credential_id: 'team_cred' ) ),
				array( $this->descriptor( 'gh', 'acme/leaked-repo', id: '2', is_private: 'private' === $case, credential_id: 'credential' === $case ? 'team_cred' : null ) )
			);
			$result   = $this->controller( $provider, array( 'team_cred' ) )->dispatch( 'gh', 'accessible', 'acme', '', 'team_cred' );
			self::assert_error_response( $result, 502, message: $case );
			self::assertArrayNotHasKey( 'repositories', $result['data'], $case );
		}
	}

	/** @return array<string, array{0: array{success: bool, status: int, data: array<string, mixed>}, 1: string, 2: string, 3: string}> */
	public static function htmx_fragment_cases(): array {
		return array(
			'lookup_success_escapes_locator' => array(
				array(
					'success' => true,
					'status'  => 200,
					'data'    => array(
						'repository' => array(
							'locator'                => 'acme/<script>alert(1)</script>',
							'provider_repository_id' => '42',
							'identity_source'        => 'picker',
							'default_branch'         => 'main',
						),
					),
				),
				'lookup',
				'data-ran-booster-picker-ok="1"',
				'<script>',
			),
			'browse_list_escapes_items'      => array(
				array(
					'success' => true,
					'status'  => 200,
					'data'    => array(
						'repositories' => array(
							array(
								'locator'        => 'acme/"onerror=alert(1)',
								'default_branch' => 'main',
								'private'        => false,
							),
						),
						'partial'      => false,
						'message'      => null,
					),
				),
				'public',
				'data-ran-booster-picker-field="list"',
				'"onerror=',
			),
			'credential_error_escapes_label' => array(
				array(
					'success' => false,
					'status'  => 401,
					'data'    => array(
						'field'               => 'credential',
						'reason'              => 'credential_rejected',
						'credential_id'       => 'cred-1',
						'credential_label'    => '<b>Prod</b>',
						'credential_editable' => false,
						'message'             => '<b>Rejected</b>',
					),
				),
				'lookup',
				'data-ran-booster-picker-field="credential"',
				'<b>Rejected</b>',
			),
		);
	}

	/** @param array{success: bool, status: int, data: array<string, mixed>} $result */
	#[DataProvider( 'htmx_fragment_cases' )]
	public function test_render_htmx_response_escapes_untrusted_payloads( array $result, string $mode, string $expected_attr, string $forbidden_raw ): void {
		$html = $this->controller( $this->browser_provider( 'gh' ) )->render_htmx_response( $result, $mode, array( 'provider' => 'gh' ) );

		self::assertStringContainsString( $expected_attr, $html );
		self::assertStringNotContainsString( $forbidden_raw, $html );
	}

	public function test_handle_htmx_checks_capability_before_nonce(): void {
		$_SERVER['HTTP_HX_REQUEST']                          = 'true';
		$GLOBALS['ran_booster_repository_admin_allowed']     = false;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = false;
		$controller = $this->controller( $this->browser_provider( 'gh' ) );

		ob_start();
		try {
			self::assert_throws(
				RuntimeException::class,
				static fn () => $controller->handle(),
				expected_message: 'ran_booster_test_wp_die'
			);
		} finally {
			$html = (string) ob_get_clean();
			unset(
				$_SERVER['HTTP_HX_REQUEST'],
				$GLOBALS['ran_booster_repository_admin_allowed'],
				$GLOBALS['ran_booster_repository_admin_nonce_valid']
			);
		}

		self::assertStringContainsString( 'You are not allowed to browse Git providers.', $html );
		self::assertStringNotContainsString( 'session expired', $html );
	}

	public function test_htmx_credential_return_links_and_filter_text_non_leakage(): void {
		$controller = $this->controller( new ExternalFixtureProvider( 'fixture' ) );
		$context    = array(
			'provider'          => 'fixture',
			'repository'        => 'acme/private-plugin',
			'return_page'       => 'ran-booster-plugins-create',
			'return_relink'     => 'private-plugin/private-plugin.php',
			'update_uri_locked' => false,
		);
		foreach ( array(
			array(
				array(
					'success' => false,
					'status'  => 404,
					'data'    => array(
						'field'   => 'repository',
						'reason'  => 'repository_not_found_or_no_access',
						'message' => 'Not found.',
					),
				),
				array( 'data-ran-booster-credential-return-link="add"', '>add a credential</a>', 'add_credential=1', 'tab=fixture', 'view=credentials', 'return_page=ran-booster-plugins-create', 'return_relink=private-plugin%2Fprivate-plugin.php' ),
			),
			array(
				array(
					'success' => false,
					'status'  => 401,
					'data'    => array(
						'field'               => 'credential',
						'reason'              => 'credential_rejected',
						'credential_id'       => 'cred-prod',
						'credential_label'    => 'Prod PAT',
						'credential_editable' => true,
						'message'             => 'Prod PAT was rejected.',
					),
				),
				array( 'data-ran-booster-credential-return-link="replace"', '>Replace it</a>', 'replace_credential=cred-prod', 'return_relink=private-plugin%2Fprivate-plugin.php' ),
			),
		) as [ $result, $expected_fragments ] ) {
			$htmx_html = $controller->render_htmx_response( $result, 'lookup', $context );
			self::assert_contains_all( $htmx_html, $expected_fragments );
			self::assertStringNotContainsString( 'require_secret=', $htmx_html );
		}

		$list_html = RepositoryPickerController::render_repository_list_items_html(
			array(
				array(
					'locator'          => 'acme/widget-plugin',
					'package_slug'     => 'widget-slug',
					'default_branch'   => 'main',
					'credential_label' => 'Work Token',
					'private'          => false,
				),
			),
			true
		);
		self::assertStringContainsString( 'data-ran-booster-repo-filter-text="acme/widget-plugin widget-slug"', $list_html );
		self::assert_omits_all( $list_html, array( 'data-ran-booster-repo-filter-text="acme/widget-plugin main', 'work token' ) );
	}

	public function test_render_htmx_response_emits_oob_fragments_for_lookup_browse_and_managed_match(): void {
		$managed_plugin = new class() extends \RAN\Plugin {
			public function __construct() {
				$this->file         = 'managed-plugin/managed-plugin.php';
				$this->name         = 'Managed Plugin';
				$this->repository   = new \RAN\ManagedRepository( 'gh', 'acme/managed', 'repo-42', 'main' );
				$this->subdirectory = 'packages/sub';
			}
		};
		$plugins        = $this->createStub( \RAN\Storage\PluginRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $managed_plugin ) );
		$controller = new RepositoryPickerController(
			new ProviderRegistry( array( $this->browser_provider( 'gh' ) ) ),
			$this->createStub( SecretsFile::class ),
			$this->public_lookup_profiles,
			plugins: $plugins
		);

		$lookup_result = array(
			'success' => true,
			'status'  => 200,
			'data'    => array(
				'repository' => array(
					'provider'               => 'gh',
					'locator'                => 'acme/managed',
					'provider_repository_id' => 'repo-42',
					'identity_source'        => 'picker',
					'default_branch'         => 'main',
				),
			),
		);

		// Matching subdirectory emits server-rendered managed match notice + OOB cleared errors/list.
		$matched_html = $controller->render_htmx_response(
			$lookup_result,
			'lookup',
			array(
				'provider'     => 'gh',
				'package_type' => 'plugin',
				'subdirectory' => '/packages/sub/',
				'connect'      => '',
			)
		);
		self::assert_contains_all(
			$matched_html,
			array(
				'data-ran-booster-match-kind="managed"',
				'data-ran-booster-match-name="Managed Plugin"',
				'data-ran-booster-match-subdirectory="packages/sub"',
				'Already managed by Booster.',
				'data-ran-booster-managed-match-subfolder',
				'id="ran-booster-repository-name-error"',
				'id="ran-booster-credential-id-error"',
				'id="ran-booster-repository-picker-list"',
				'hx-swap-oob="outerHTML"',
				'hx-swap-oob="innerHTML"',
			)
		);

		// Different subdirectory or active connect selection omits managed match notice.
		$other_sub = $controller->render_htmx_response(
			$lookup_result,
			'lookup',
			array(
				'provider'     => 'gh',
				'package_type' => 'plugin',
				'subdirectory' => 'packages/other',
				'connect'      => '',
			)
		);
		self::assertStringNotContainsString( 'data-ran-booster-match-kind="managed"', $other_sub );
		self::assertStringNotContainsString( 'Already managed by Booster.', $other_sub );

		// Browse success emits OOB picker status + OOB repository list.
		$browse_html = $controller->render_htmx_response(
			array(
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'repositories' => array(
						array(
							'locator'        => 'acme/widget',
							'default_branch' => 'main',
							'private'        => false,
						),
					),
					'partial'      => false,
					'message'      => null,
				),
			),
			'public',
			array( 'provider' => 'gh' )
		);
		self::assert_contains_all(
			$browse_html,
			array(
				'id="ran-booster-repository-picker-status"',
				'id="ran-booster-repository-picker-list"',
				'hx-swap-oob="innerHTML"',
				'1 repository',
				'data-ran-booster-repo-locator="acme/widget"',
			)
		);
	}

	public function test_render_provider_switch_response_uses_presenter_gates_trust_oob_and_preserves_403_mode(): void {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array( $this->credential_profile( 'gh', 'cred_a' ) ) );
		$credentials = $this->createStub( ProviderCredentialStore::class );
		$evidence    = $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class );
		$bundled     = new ProviderRegistry(
			credential_store_factory: static fn (): ProviderCredentialStore => $credentials,
			delivery_evidence_reader_factory: static fn (): AuthenticatedWebhookDeliveryEvidenceReader => $evidence,
			bundled_github_factory: static function ( ProviderCredentialStore $store, AuthenticatedWebhookDeliveryEvidenceReader $reader, ProviderRegistrationContext $context ): RepositoryProvider {
				unset( $store, $reader, $context );

				return new ExternalFixtureProvider( 'gh' );
			}
		);
		$bundled->seal();
		$controller = new RepositoryPickerController(
			$bundled,
			$secrets,
			$this->public_lookup_profiles,
			provider_settings: new ProviderSettingsPresenter( $bundled, $secrets, new CredentialUsageReader(), $this->public_lookup_profiles )
		);

		$ok = $controller->render_provider_switch_response( 'gh', 'cred_a' );
		self::assertSame( 200, $ok['status'] );
		self::assert_contains_all(
			$ok['html'],
			array(
				'data-ran-booster-picker-response="1"',
				'data-ran-booster-picker-mode="provider_switch"',
				'data-ran-booster-provider-code="gh"',
				'id="ran-booster-credential-field"',
				'hx-swap-oob="outerHTML"',
				'id="ran-booster-repository-name-error"',
				'id="ran-booster-repository-picker-list"',
			)
		);
		self::assertStringNotContainsString( 'id="ran-booster-provider-trust-notice"', $ok['html'] );

		// Non-bundled provider with a trust notice emits the OOB trust-notice fragment.
		$ext_controller = $this->controller( new ExternalFixtureProvider( 'fixture' ), array( 'cred_a' ) );
		$ext_ok         = $ext_controller->render_provider_switch_response( 'fixture', 'cred_a' );
		self::assertSame( 200, $ext_ok['status'] );
		self::assertStringContainsString( 'id="ran-booster-provider-trust-notice"', $ext_ok['html'] );

		$missing = $controller->render_provider_switch_response( 'unknown-provider' );
		self::assertSame( 400, $missing['status'] );
		self::assert_contains_all(
			$missing['html'],
			array(
				'data-ran-booster-picker-ok="0"',
				'data-ran-booster-picker-mode="provider_switch"',
				'The selected Git provider is not available.',
			)
		);
		self::assertStringNotContainsString( 'id="ran-booster-repository-name-error"', $missing['html'] );

		// Invalid nonce on a provider_switch HTMX POST preserves provider_switch mode on 403.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST                      = array(
			'mode'     => 'provider_switch',
			'provider' => 'gh',
			'nonce'    => 'bad',
		);
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = false;
		ob_start();
		try {
			self::assert_throws(
				RuntimeException::class,
				static fn () => $controller->handle(),
				expected_message: 'ran_booster_test_wp_die'
			);
		} finally {
			$htmx_html = (string) ob_get_clean();
			unset( $_SERVER['HTTP_HX_REQUEST'], $GLOBALS['ran_booster_repository_admin_nonce_valid'] );
		}
		self::assert_contains_all(
			$htmx_html,
			array(
				'data-ran-booster-picker-ok="0"',
				'data-ran-booster-picker-mode="provider_switch"',
				'Reload this page',
			)
		);
	}

	/** @return iterable<string, array{string}> */
	public static function nested_group_locator_provider(): iterable {
		yield 'three segments' => array( 'group/subgroup/project' );
		yield 'four segments' => array( 'org/dept/team/plugin-repo' );
	}

	#[DataProvider( 'nested_group_locator_provider' )]
	public function test_lookup_allows_nested_group_locators_for_custom_providers_while_preserving_two_segment_provider_rejection( string $locator ): void {
		$custom_provider = $this->lookup_provider(
			'gl',
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( 'gl', $request->locator, id: '9001', credential_id: $request->credential_id ),
			false
		);
		$custom_result   = $this->controller( $custom_provider )->dispatch( 'gl', 'lookup', '', $locator, '' );
		self::assertTrue( $custom_result['success'] );
		self::assertSame( $locator, $custom_result['data']['repository']['locator'] ?? null );
		self::assertCount( 1, $custom_provider->lookups );

		foreach ( array(
			new RuntimeException( 'Enter a valid GitHub repository in owner/repository form.', 400 ),
			new InvalidArgumentException( 'Expected owner/repo.' ),
		) as $rejection ) {
			$strict_provider = $this->lookup_provider( 'gh', static fn (): RepositoryDescriptor => throw $rejection, false );
			self::assert_error_response(
				$this->controller( $strict_provider )->dispatch( 'gh', 'lookup', '', $locator, '' ),
				400,
				'invalid_repository_format',
				'repository',
				'Enter a repository in owner/repo format.'
			);
		}
	}

	private function descriptor(
		string $provider,
		string $locator,
		?string $package_slug = null,
		string $id = '42',
		bool $is_private = false,
		string $branch = 'main',
		?string $credential_id = null
	): RepositoryDescriptor {
		return new RepositoryDescriptor(
			ProviderCode::parse( $provider ),
			$locator,
			$package_slug ?? basename( $locator ),
			$id,
			$is_private,
			$branch,
			$credential_id
		);
	}

	/**
	 * @param list<RepositoryDescriptor>|RepositoryBrowseResult|Closure(RepositoryBrowseRequest): RepositoryBrowseResult $browse
	 * @param ?Closure(RepositoryLookupRequest): RepositoryDescriptor                                                      $resolver
	 * @return RepositoryProvider&RepositoryBrowser&object{requests: list<RepositoryBrowseRequest>, lookups: list<RepositoryLookupRequest>}
	 */
	private function browser_provider(
		string $code,
		array|RepositoryBrowseResult|Closure $browse = array(),
		?bool $supports_public_default = null,
		?Closure $resolver = null
	): RepositoryProvider&RepositoryBrowser {
		$parsed = ProviderCode::parse( $code );
		$label  = match ( $parsed->value ) {
			'gh'    => 'GitHub',
			'bb'    => 'Bitbucket',
			default => 'Fixture',
		};
		$metadata = new ProviderMetadata( $parsed, $label, 'https://example.test/', 'Owner' );

		return new class( $metadata, $browse, $supports_public_default, $resolver ) extends StubRepositoryProvider implements RepositoryBrowser {
			/** @var list<RepositoryBrowseRequest> */
			public array $requests = array();
			/** @var list<RepositoryLookupRequest> */
			public array $lookups = array();

			/**
			 * @param list<RepositoryDescriptor>|RepositoryBrowseResult|Closure(RepositoryBrowseRequest): RepositoryBrowseResult $browse
			 * @param ?Closure(RepositoryLookupRequest): RepositoryDescriptor                                                      $resolver
			 */
			public function __construct(
				ProviderMetadata $metadata,
				private array|RepositoryBrowseResult|Closure $browse,
				private ?bool $supports_public_default,
				private ?Closure $resolver
			) {
				parent::__construct( metadata: $metadata );
			}

			public function get_public_repository_browse_metadata(): ?PublicRepositoryBrowseMetadata {
				return null === $this->supports_public_default ? null : new PublicRepositoryBrowseMetadata( $this->supports_public_default );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				$this->requests[] = $request;
				if ( $this->browse instanceof Closure ) {
					return ( $this->browse )( $request );
				}

				return $this->browse instanceof RepositoryBrowseResult ? $this->browse : new RepositoryBrowseResult( $this->browse );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				$this->lookups[] = $request;
				if ( null === $this->resolver ) {
					throw new RuntimeException( 'Unexpected resolve_repository call in test fixture.' );
				}

				return ( $this->resolver )( $request );
			}
		};
	}

	/**
	 * @param Closure(RepositoryLookupRequest): RepositoryDescriptor $resolver
	 * @return RepositoryProvider&RepositoryBrowser&object{requests: list<RepositoryBrowseRequest>, lookups: list<RepositoryLookupRequest>}
	 */
	private function lookup_provider( string $code, Closure $resolver, bool $supports_default ): RepositoryProvider&RepositoryBrowser {
		return $this->browser_provider( $code, array(), $supports_default, $resolver );
	}

	/** @return CredentialProfile */
	private function credential_profile(
		string $provider,
		string $id,
		string $label = 'Fixture credential',
		bool $self_destruct = false,
		?string $destroy_on = null
	): array {
		return array(
			'id'            => $id,
			'provider'      => $provider,
			'label'         => $label,
			'kind'          => 'fixture',
			'configuration' => array(),
			'source'        => 'file',
			'immutable'     => false,
			'configured'    => true,
			'self_destruct' => $self_destruct,
			'destroy_on'    => $destroy_on,
		);
	}

	/**
	 * @param list<string>|array<string, CredentialProfile> $profiles
	 * @param (callable(): DateTimeImmutable)|null          $clock
	 */
	private function controller(
		RepositoryProvider $provider,
		array $profiles = array(),
		bool $storage_unavailable = false,
		?InMemoryCredentialExpiryObservationStore $observations = null,
		?callable $clock = null
	): RepositoryPickerController {
		$provider_code = $provider->get_metadata()->code->value;
		$profile_map   = array();
		foreach ( $profiles as $profile_id => $profile ) {
			$profile_map[ is_string( $profile ) ? $profile : (string) $profile_id ] = is_string( $profile )
				? $this->credential_profile( $provider_code, $profile )
				: $profile;
		}
		$secrets = new class( array( $provider_code => $profile_map ), $storage_unavailable ) extends SecretsFile {
			/** @param array<string, array<string, array{id:string,provider:string,label:string,kind:string,configuration:array<array-key,mixed>,source:'constant'|'file'|'temporary',immutable:bool,configured:true,self_destruct:bool,destroy_on:string|null}>> $profiles */
			public function __construct( private array $profiles, private bool $storage_unavailable ) {
			}

			public function credential_profiles( ProviderCode|string $provider ): array {
				if ( $this->storage_unavailable ) {
					throw new SecretsStorageUnavailable( 'Unreadable sidecar at /private/path-canary.' );
				}
				$code = $provider instanceof ProviderCode ? $provider->value : $provider;

				return $this->profiles[ $code ] ?? array();
			}
		};

		$registry = new ProviderRegistry( array( $provider ) );

		return new RepositoryPickerController(
			$registry,
			$secrets,
			$this->public_lookup_profiles,
			$observations,
			$clock,
			provider_settings: new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader(), $this->public_lookup_profiles )
		);
	}

	private function expired_controller( RepositoryProvider $provider ): RepositoryPickerController {
		$observations = new InMemoryCredentialExpiryObservationStore();
		$observations->set_manual_expiry( 'gh', 'expired_cred', '2025-01-15' );

		return $this->controller(
			$provider,
			array( 'expired_cred' => $this->credential_profile( 'gh', 'expired_cred', 'Release token', destroy_on: '2025-01-15' ) ),
			observations: $observations
		);
	}

	/**
	 * @param list<RepositoryDescriptor>|Closure(RepositoryBrowseRequest): RepositoryBrowseResult $accessible
	 * @param list<RepositoryDescriptor>|Closure(RepositoryBrowseRequest): RepositoryBrowseResult $public_owner
	 * @return RepositoryProvider&RepositoryBrowser&object{requests: list<RepositoryBrowseRequest>, lookups: list<RepositoryLookupRequest>}
	 */
	private function dual_mode_provider( array|Closure $accessible, array|Closure $public_owner ): RepositoryProvider&RepositoryBrowser {
		return $this->browser_provider(
			'gh',
			static function ( RepositoryBrowseRequest $request ) use ( $accessible, $public_owner ): RepositoryBrowseResult {
				$handler = RepositoryBrowseMode::ACCESSIBLE === $request->get_mode() ? $accessible : $public_owner;

				return $handler instanceof Closure ? $handler( $request ) : new RepositoryBrowseResult( $handler );
			},
			true
		);
	}

	/**
	 * @param array<string, mixed> $result
	 * @param array<string, mixed> $extra
	 */
	private static function assert_error_response(
		array $result,
		int $status,
		?string $reason = null,
		?string $field = null,
		?string $error_message = null,
		array $extra = array(),
		string $message = ''
	): void {
		self::assertFalse( $result['success'], $message );
		self::assertSame( $status, $result['status'], $message );
		$expected = array_filter(
			array(
				'reason'  => $reason,
				'field'   => $field,
				'message' => $error_message,
			),
			static fn ( ?string $value ): bool => null !== $value
		) + $extra;
		foreach ( $expected as $key => $expected_value ) {
			$label = '' !== $message ? $message . ' [' . $key . ']' : $key;
			self::assertSame( $expected_value, $result['data'][ $key ] ?? null, $label );
		}
	}

	/** @return array<string, mixed> */
	private function browse_accessible( RepositoryProvider $provider, string $credential_id = 'fixture-profile' ): array {
		return $this->post_handle(
			$this->controller( $provider, array( $credential_id ) ),
			$provider->get_metadata()->code->value,
			'accessible',
			array( 'credential_id' => $credential_id )
		);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function post_handle( RepositoryPickerController $controller, string $provider, string $mode, array $fields = array() ): array {
		$_POST  = array_merge(
			array(
				'provider' => $provider,
				'mode'     => $mode,
			),
			$fields
		);
		$result = $controller->handle();
		self::assertIsArray( $result );

		return $result;
	}
}
