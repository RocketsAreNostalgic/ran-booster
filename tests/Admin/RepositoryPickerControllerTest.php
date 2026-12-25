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
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\RepositoryPickerController;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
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
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RuntimeException;
use Throwable;

/**
 * Verifies RepositoryPickerController request routing, credential enforcement, failure redaction, and HTMX rendering.
 *
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
final class RepositoryPickerControllerTest extends TestCase {

	use CapturesBoosterLog;

	private InMemoryPublicRepositoryLookupProfileStore $public_lookup_profiles;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$this->start_log_capture();
		$_POST                        = array();
		$this->public_lookup_profiles = new InMemoryPublicRepositoryLookupProfileStore();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_repository_admin_translations'] );
		$this->stop_log_capture();

		parent::tearDown();
	}

	public function test_accessible_browse_routes_to_the_selected_provider_and_credential(): void {
		$provider = $this->browser_provider(
			'bb',
			array( $this->descriptor( 'bb', 'workspace/repository', id: 'provider-id-42', is_private: true, branch: 'trunk', credential_id: 'bitbucket-deploy' ) )
		);
		$result   = $this->post_handle(
			$this->controller( $provider, array( 'bitbucket-deploy' ) ),
			'bb',
			'accessible',
			array( 'credential_id' => 'bitbucket-deploy' )
		);

		self::assertTrue( $result['success'] );
		self::assertSame( 'bb', $result['data']['repositories'][0]['provider'] );
		self::assertSame( 'workspace/repository', $result['data']['repositories'][0]['locator'] );
		self::assertSame( 'repository', $result['data']['repositories'][0]['package_slug'] );
		self::assertCount( 1, $provider->requests );
		self::assertSame( 'bitbucket-deploy', $provider->requests[0]->get_credential_id() );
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

	public function test_accessible_browse_requires_one_selected_credential(): void {
		$provider   = $this->browser_provider( 'bb' );
		$controller = $this->controller( $provider, array( 'all' ) );

		$this->post_handle( $controller, 'bb', 'accessible', array( 'credential_id' => 'all' ) );
		self::assertCount( 1, $provider->requests );
		self::assertSame( 'all', $provider->requests[0]->get_credential_id() );

		$missing = $this->post_handle( $controller, 'bb', 'accessible' );
		self::assertFalse( $missing['success'] );
		self::assertSame( 400, $missing['status'] );
		self::assertCount( 1, $provider->requests );
		self::assertSame( 'all', $provider->requests[0]->get_credential_id() );
	}

	/**
	 * @return array<string, array{?bool, ?string, list<string>, array<string, string>, ?string}>
	 */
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

	public function test_credentialed_browsing_needs_secret_authority_while_anonymous_browsing_does_not(): void {
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$this->public_lookup_profiles->set( 'gh', 'Public_Profile' );
		try {
			$provider = $this->browser_provider( 'gh' );
			$result   = $this->post_handle(
				$this->controller( $provider, array( 'Public_Profile' ) ),
				'gh',
				'accessible',
				array( 'credential_id' => 'Public_Profile' )
			);
			self::assertSame(
				array( false, 403, 'You are not allowed to browse with saved credentials.' ),
				array( $result['success'], $result['status'], $result['data']['message'] )
			);
			self::assertSame( array(), $provider->requests );
			self::assertSame(
				array( '[ran-booster] Repository browse refused. {"operation":"repository_browse","provider":"gh","outcome_code":"credential_authority_missing"}' ),
				$this->captured_log_lines()
			);

			// Without secret authority, public browse does not apply the site Lookup credential and stays anonymous.
			$anonymous = $this->browser_provider( 'gh', array(), true );
			$public    = $this->post_handle(
				$this->controller( $anonymous, array( 'Public_Profile' ) ),
				'gh',
				'public',
				array( 'owner' => 'RocketsAreNostalgic' )
			);
			self::assertTrue( $public['success'] );
			self::assertCount( 1, $anonymous->requests );
			self::assertNull( $anonymous->requests[0]->get_credential_id() );
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		}
	}

	public function test_unreadable_sidecar_blocks_credentialed_browsing_before_the_provider_request(): void {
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

			self::assertFalse( $result['success'] );
			self::assertSame( 409, $result['status'] );
			self::assertStringContainsString( 'Restore the matching sidecar and site key', $result['data']['message'] );
			self::assertStringNotContainsString( '/private/path-canary', $result['data']['message'] );
			self::assertSame( array(), $provider->requests );
		}
	}

	public function test_public_browse_rejects_private_or_credential_bearing_descriptors(): void {
		$this->public_lookup_profiles->set( 'gh', 'public-lookup' );
		foreach ( array( 'private', 'credential' ) as $case ) {
			$provider = $this->browser_provider(
				'gh',
				array(
					$this->descriptor(
						'gh',
						'owner/repository',
						is_private: 'private' === $case,
						credential_id: 'credential' === $case ? 'public-lookup' : null
					),
				),
				true
			);
			$result   = $this->post_handle( $this->controller( $provider, array( 'public-lookup' ) ), 'gh', 'public', array( 'owner' => 'owner' ) );

			self::assertFalse( $result['success'], $case );
			self::assertSame( 502, $result['status'], $case );
			self::assertArrayNotHasKey( 'repositories', $result['data'], $case );
		}
	}

	public function test_provider_without_browsing_capability_fails_closed(): void {
		$provider = new class() implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}
		};
		$result   = $this->post_handle( $this->controller( $provider ), 'gh', 'accessible' );

		self::assertFalse( $result['success'] );
		self::assertSame( 501, $result['status'] );
		self::assertSame( 'The selected Git provider does not support repository browsing.', $result['data']['message'] );
	}

	public function test_unavailable_provider_never_falls_back_and_same_provider_reactivation_restores_browsing(): void {
		$github      = $this->browser_provider( 'gh' );
		$unavailable = $this->post_handle( $this->controller( $github ), 'temporarily-offline', 'accessible', array( 'credential_id' => 'fixture-profile' ) );

		self::assertFalse( $unavailable['success'] );
		self::assertSame( 400, $unavailable['status'] );
		self::assertSame( 'The selected Git provider is not available.', $unavailable['data']['message'] );
		self::assertSame( array(), $github->requests );

		$reactivated = $this->browser_provider(
			'temporarily-offline',
			array( $this->descriptor( 'temporarily-offline', 'owner/repository', id: 'stable-repository-id' ) )
		);
		$restored    = $this->post_handle(
			$this->controller( $reactivated, array( 'fixture-profile' ) ),
			'temporarily-offline',
			'accessible',
			array( 'credential_id' => 'fixture-profile' )
		);

		self::assertTrue( $restored['success'] );
		self::assertSame( 'temporarily-offline', $restored['data']['repositories'][0]['provider'] );
		self::assertSame( 'stable-repository-id', $restored['data']['repositories'][0]['provider_repository_id'] );
	}

	public function test_mismatched_provider_response_is_rejected_without_returning_repository_data(): void {
		$provider = $this->browser_provider( 'bb', array( $this->descriptor( 'gh', 'owner/repository', id: '1001' ) ) );
		$result   = $this->post_handle(
			$this->controller( $provider, array( 'fixture-profile' ) ),
			'bb',
			'accessible',
			array( 'credential_id' => 'fixture-profile' )
		);

		self::assertFalse( $result['success'] );
		self::assertSame( 502, $result['status'] );
		self::assertArrayNotHasKey( 'repositories', $result['data'] );
		self::assertSame( 'Repository browsing failed. Please try again.', $result['data']['message'] );
	}

	public function test_a_rate_limit_reported_only_by_status_names_the_provider_without_upstream_details(): void {
		$provider = $this->browser_provider(
			'gh',
			static fn (): RepositoryBrowseResult => throw new RuntimeException(
				'upstream-response-canary; Retry-After: header-canary; token-canary',
				429
			)
		);
		$result   = $this->post_handle(
			$this->controller( $provider, array( 'fixture-profile' ) ),
			'gh',
			'accessible',
			array( 'credential_id' => 'fixture-profile' )
		);

		self::assertFalse( $result['success'] );
		self::assertSame( 429, $result['status'] );
		self::assertSame( 'GitHub is limiting lookups from this site. Try again later.', $result['data']['message'] );
		self::assertSame(
			array(
				'provider' => 'GitHub',
				'retry_at' => null,
			),
			$result['data']['rate_limit']
		);
		foreach ( array( 'upstream-response-canary', 'header-canary', 'token-canary' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $result['data']['message'] );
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

			// The next anonymous browse is not sent and reports the same limit.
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

			// A credentialed browse is never paused and never records a cooldown.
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
		$result   = $this->post_handle(
			$this->controller( $provider, array( 'fixture-profile' ) ),
			'gh',
			'accessible',
			array( 'credential_id' => 'fixture-profile' )
		);

		self::assertFalse( $result['success'] );
		self::assertSame( $status, $result['status'] );
		self::assertSame( $message, $result['data']['message'] );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"' . $failure->reason . '"', $lines[0] );
		self::assertStringContainsString( '"operation":"repository_browse","provider":"gh"', $lines[0] );
		self::assertStringContainsString( '"exception_class":"RAN\\\\RepositoryProvider\\\\ProviderRequestFailed"', $lines[0] );
	}

	public function test_an_old_provider_exception_keeps_the_status_copy_and_a_message_with_secrets_is_never_shown(): void {
		$provider = $this->browser_provider(
			'gh',
			static fn (): RepositoryBrowseResult => throw new RuntimeException( 'sentinel-provider-message ghp_abcdefghijklmnop1234', 404 )
		);
		$result   = $this->post_handle(
			$this->controller( $provider, array( 'fixture-profile' ) ),
			'gh',
			'accessible',
			array( 'credential_id' => 'fixture-profile' )
		);

		self::assertSame( 404, $result['status'] );
		self::assertSame( 'The requested repository owner could not be found.', $result['data']['message'] );
		self::assertStringNotContainsString( 'sentinel-provider-message', implode( ' ', array_map( 'strval', $result['data'] ) ) );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"repository_not_found_or_no_access","http_status":404', $lines[0] );
		self::assertStringNotContainsString( 'sentinel-provider-message', $lines[0] );
		self::assertStringNotContainsString( 'ghp_', $lines[0] );
	}

	public function test_partial_results_use_only_the_controllers_fixed_safe_message(): void {
		$provider = $this->browser_provider(
			'gh',
			new RepositoryBrowseResult( array( $this->descriptor( 'gh', 'owner/repository' ) ), RepositoryBrowseResult::RATE_LIMIT )
		);
		$result   = $this->post_handle(
			$this->controller( $provider, array( 'profile' ) ),
			'gh',
			'accessible',
			array( 'credential_id' => 'profile' )
		);

		self::assertTrue( $result['success'], isset( $result['data']['message'] ) ? (string) $result['data']['message'] : 'Expected successful partial results.' );
		self::assertTrue( $result['data']['partial'] );
		self::assertSame(
			'Some repositories are shown. GitHub is limiting lookups from this site. Try again later for a complete list.',
			$result['data']['message']
		);
	}

	public function test_partial_result_display_copy_uses_the_plugin_translation_domain(): void {
		$source = 'Some repositories are shown. %s is limiting lookups from this site. Try again later for a complete list.';
		$GLOBALS['ran_booster_repository_admin_translations'] = array(
			'ran-booster' => array( $source => 'Les dépôts affichés sont incomplets.' ),
		);
		$provider = $this->browser_provider( 'gh', new RepositoryBrowseResult( array(), RepositoryBrowseResult::RATE_LIMIT ) );
		$result   = $this->post_handle(
			$this->controller( $provider, array( 'profile' ) ),
			'gh',
			'accessible',
			array( 'credential_id' => 'profile' )
		);

		self::assertTrue( $result['success'] );
		self::assertSame( 'Les dépôts affichés sont incomplets.', $result['data']['message'] );
	}

	public function test_lookup_uses_chosen_credential_then_site_lookup_then_anonymous_and_returns_exact_found_message(): void {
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

		// 1. Chosen credential wins over site Lookup credential.
		$with_chosen = $controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'chosen_cred' );
		self::assertTrue( $with_chosen['success'] );
		self::assertSame( 'lookup', $with_chosen['data']['mode'] );
		self::assertSame( 'Repository found.', $with_chosen['data']['message'] );
		self::assertSame( 'chosen_cred', $provider->lookups[0]->credential_id );
		self::assertFalse( $provider->lookups[0]->public_only );
		self::assertSame( 'repo-99', $with_chosen['data']['repository']['provider_repository_id'] );

		// 2. No chosen credential uses site Lookup credential with public_only=true.
		$with_site_lookup = $controller->dispatch( 'gh', 'lookup', '', 'acme/public-plugin', '' );
		self::assertTrue( $with_site_lookup['success'] );
		self::assertSame( 'Repository found.', $with_site_lookup['data']['message'] );
		self::assertSame( 'site_lookup', $provider->lookups[1]->credential_id );
		self::assertTrue( $provider->lookups[1]->public_only );

		// 3. No chosen credential and no site Lookup credential runs anonymously.
		$this->public_lookup_profiles->set( 'gh', null );
		$anonymous = $controller->dispatch( 'gh', 'lookup', '', 'acme/public-plugin', '' );
		self::assertTrue( $anonymous['success'] );
		self::assertSame( 'Repository found.', $anonymous['data']['message'] );
		self::assertNull( $provider->lookups[2]->credential_id );
		self::assertFalse( $provider->lookups[2]->public_only );
	}

	public function test_lookup_404_with_chosen_credential_never_falls_back_to_anonymous(): void {
		$provider = $this->lookup_provider(
			'gh',
			static fn (): RepositoryDescriptor => throw new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access', 404 ) ),
			true
		);
		$result   = $this->controller( $provider, array( 'chosen_cred' ) )->dispatch( 'gh', 'lookup', '', 'acme/secret-repo', 'chosen_cred' );

		self::assertFalse( $result['success'] );
		self::assertSame( 404, $result['status'] );
		self::assertSame( 'repository', $result['data']['field'] );
		self::assertSame( 'repository_not_found_or_no_access', $result['data']['reason'] );
		self::assertSame( 'chosen_cred', $result['data']['credential_id'] );
		self::assertCount( 1, $provider->lookups, '404 with a chosen credential must never fall back to anonymous.' );
	}

	public function test_lookup_rejects_private_repository_seen_by_site_lookup_credential_as_404(): void {
		$provider = $this->lookup_provider(
			'gh',
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor(
				'gh',
				$request->locator,
				'private-plugin',
				'repo-7',
				true,
				credential_id: 'site_lookup'
			),
			true
		);
		$this->public_lookup_profiles->set( 'gh', 'site_lookup' );

		$result = $this->controller( $provider, array( 'site_lookup' ) )->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', '' );

		self::assertFalse( $result['success'] );
		self::assertSame( 404, $result['status'] );
		self::assertSame( 'repository', $result['data']['field'] );
		self::assertSame( 'repository_not_found_or_no_access', $result['data']['reason'] );
		self::assertArrayNotHasKey( 'repository', $result['data'] );
	}

	public function test_ajax_handle_resolves_public_and_credentialed_private_owner_repo_lookups(): void {
		$provider   = $this->lookup_provider(
			'gh',
			function ( RepositoryLookupRequest $request ): RepositoryDescriptor {
				$is_private = 'acme/private-plugin' === $request->locator;
				if ( $is_private && null === $request->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access', 404 ) );
				}

				return $this->descriptor( 'gh', $request->locator, id: $is_private ? 'priv-1' : 'pub-1', is_private: $is_private, credential_id: $request->credential_id );
			},
			true
		);
		$controller = $this->controller( $provider, array( 'team_cred' ) );

		// 1. Public org/repo resolves cleanly with Default / public repository.
		$public = $this->post_handle(
			$controller,
			'gh',
			'lookup',
			array(
				'repository'    => 'acme/public-plugin',
				'credential_id' => '',
			)
		);
		self::assertTrue( $public['success'] );
		self::assertSame( 'acme/public-plugin', $public['data']['repository']['locator'] );
		self::assertFalse( $public['data']['repository']['private'] );

		// 2. Private org/repo with an explicit credential resolves cleanly.
		$private = $this->post_handle(
			$controller,
			'gh',
			'lookup',
			array(
				'repository'    => 'acme/private-plugin',
				'credential_id' => 'team_cred',
			)
		);
		self::assertTrue( $private['success'] );
		self::assertSame( 'acme/private-plugin', $private['data']['repository']['locator'] );
		self::assertTrue( $private['data']['repository']['private'] );
		self::assertSame( 'team_cred', $private['data']['repository']['credential_id'] );

		// 3. Private org/repo under Default / public repository fails closed with 404.
		$anonymous = $this->post_handle(
			$controller,
			'gh',
			'lookup',
			array(
				'repository'    => 'acme/private-plugin',
				'credential_id' => '',
			)
		);
		self::assertFalse( $anonymous['success'] );
		self::assertSame( 404, $anonymous['status'] );
		self::assertSame( 'repository_not_found_or_no_access', $anonymous['data']['reason'] );
	}

	public function test_lookup_401_and_expired_credentials_bind_to_credential_field_with_label_and_expiry(): void {
		// 1. Local known-expired credential stops before any provider call.
		$provider       = $this->lookup_provider(
			'gh',
			static fn (): RepositoryDescriptor => throw new RuntimeException( 'Provider must not be called for a locally expired credential.' ),
			true
		);
		$expired_result = $this->expired_controller( $provider )->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'expired_cred' );
		self::assertFalse( $expired_result['success'] );
		self::assertSame( 401, $expired_result['status'] );
		self::assertSame( 'credential', $expired_result['data']['field'] );
		self::assertSame( 'credential_expired', $expired_result['data']['reason'] );
		self::assertSame( 'expired_cred', $expired_result['data']['credential_id'] );
		self::assertSame( 'Release token', $expired_result['data']['credential_label'] );
		self::assertTrue( $expired_result['data']['credential_editable'] );
		self::assertSame( '2025-01-15', $expired_result['data']['expired_on'] );
		self::assertCount( 0, $provider->lookups );

		// 2. Provider 401 rejected credential maps to field='credential' with label.
		$rejected_provider = $this->lookup_provider(
			'gh',
			static fn (): RepositoryDescriptor => throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) ),
			true
		);
		$rejected_result   = $this->controller( $rejected_provider, array( 'bad_cred' ) )->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'bad_cred' );
		self::assertFalse( $rejected_result['success'] );
		self::assertSame( 401, $rejected_result['status'] );
		self::assertSame( 'credential', $rejected_result['data']['field'] );
		self::assertSame( 'credential_rejected', $rejected_result['data']['reason'] );
		self::assertSame( 'bad_cred', $rejected_result['data']['credential_id'] );
		self::assertSame( 'Fixture credential', $rejected_result['data']['credential_label'] );
		self::assertTrue( $rejected_result['data']['credential_editable'] );
	}

	public function test_date_only_expiry_boundary_allows_same_day_utc_and_rejects_next_day_utc(): void {
		$provider   = $this->lookup_provider(
			'gh',
			fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => $this->descriptor( 'gh', $request->locator, 'private-plugin', '101', true, credential_id: $request->credential_id ),
			true
		);
		$now        = new DateTimeImmutable( '2026-07-23T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$controller = $this->controller(
			$provider,
			array( 'same_day_cred' => $this->credential_profile( 'gh', 'same_day_cred', 'Release token', true, '2026-07-23' ) ),
			observations: new InMemoryCredentialExpiryObservationStore(),
			clock: static function () use ( &$now ): DateTimeImmutable {
				return $now;
			}
		);

		self::assertTrue( $controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'same_day_cred' )['success'] );
		$now = new DateTimeImmutable( '2026-07-23T23:59:59Z', new DateTimeZone( 'UTC' ) );
		self::assertTrue( $controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'same_day_cred' )['success'] );
		self::assertCount( 2, $provider->lookups );

		$now      = new DateTimeImmutable( '2026-07-24T00:00:00Z', new DateTimeZone( 'UTC' ) );
		$next_day = $controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'same_day_cred' );
		self::assertSame(
			array( false, 401, 'credential_expired', '2026-07-23' ),
			array( $next_day['success'], $next_day['status'], $next_day['data']['reason'], $next_day['data']['expired_on'] )
		);
		self::assertCount( 2, $provider->lookups );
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

		// Invalid format stops before calling the provider.
		foreach ( array( 'owner-only', 'a//b', '../repo', 'owner/bad space' ) as $invalid ) {
			$result = $controller->dispatch( 'bb', 'lookup', '', $invalid, '' );
			self::assertFalse( $result['success'], $invalid );
			self::assertSame( 400, $result['status'], $invalid );
			self::assertSame( 'repository', $result['data']['field'], $invalid );
			self::assertSame( 'invalid_repository_format', $result['data']['reason'], $invalid );
		}
		self::assertCount( 0, $provider->lookups );

		// Bitbucket 403 permission_denied stays 403 (not rate-limited, not 404).
		$forbidden = $controller->dispatch( 'bb', 'lookup', '', 'ws/forbidden', 'bb_cred' );
		self::assertFalse( $forbidden['success'] );
		self::assertSame( 403, $forbidden['status'] );
		self::assertSame( 'permission_denied', $forbidden['data']['reason'] );
		self::assertArrayNotHasKey( 'field', $forbidden['data'] );

		// Rate limit stays 429 with rate_limit metadata and zero fallthrough.
		$limited = $controller->dispatch( 'bb', 'lookup', '', 'ws/limited', 'bb_cred' );
		self::assertFalse( $limited['success'] );
		self::assertSame( 429, $limited['status'] );
		self::assertSame( 'rate_limited', $limited['data']['reason'] );
		self::assertArrayHasKey( 'rate_limit', $limited['data'] );

		// Timeout stays 504 with zero fallthrough.
		$timeout = $controller->dispatch( 'bb', 'lookup', '', 'ws/unreachable', 'bb_cred' );
		self::assertFalse( $timeout['success'] );
		self::assertSame( 504, $timeout['status'] );
		self::assertSame( 'http_timeout', $timeout['data']['reason'] );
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
		self::assertCount( 1, $provider->requests );
		self::assertSame( RepositoryBrowseMode::PUBLIC_OWNER, $provider->requests[0]->get_mode() );
		self::assertSame( $owner, $provider->requests[0]->get_owner() );
		self::assertSame( $expected_credential_id, $provider->requests[0]->get_credential_id() );
		self::assertSame( $owner . '/' . $slug, $result['data']['repositories'][0]['locator'] );
	}

	public function test_accessible_owner_lookup_returns_private_and_public_repos_deduplicated_and_sorted(): void {
		$provider = $this->browser_provider(
			'gh',
			fn ( RepositoryBrowseRequest $request ): RepositoryBrowseResult => RepositoryBrowseMode::ACCESSIBLE === $request->get_mode()
				? new RepositoryBrowseResult(
					array(
						$this->descriptor( 'gh', 'Acme/private-plugin', id: 'id-private', is_private: true, credential_id: 'team_cred' ),
						$this->descriptor( 'gh', 'acme/shared-repo', id: 'id-shared', credential_id: 'team_cred' ),
						$this->descriptor( 'gh', 'acme/renamed-private', id: 'id-renamed', is_private: true, branch: 'trunk', credential_id: 'team_cred' ),
						$this->descriptor( 'gh', 'other-org/secret-theme', id: 'id-other', is_private: true, credential_id: 'team_cred' ),
					)
				)
				: new RepositoryBrowseResult(
					array(
						$this->descriptor( 'gh', 'acme/alpha-public', id: 'id-alpha' ),
						$this->descriptor( 'gh', 'ACME/Shared-Repo', 'shared-repo', 'id-shared-alt', branch: 'develop' ),
						$this->descriptor( 'gh', 'acme/old-locator-name', id: 'id-renamed' ),
						$this->descriptor( 'gh', 'acme/zebra-public', id: 'id-zebra' ),
					)
				),
			true
		);

		$result = $this->controller( $provider, array( 'team_cred' ) )->dispatch( 'gh', 'accessible', 'ACME', '', 'team_cred' );

		self::assertTrue( $result['success'] );
		self::assertSame( 200, $result['status'] );
		self::assertFalse( $result['data']['partial'] );
		self::assertCount( 2, $provider->requests );
		self::assertSame( RepositoryBrowseMode::ACCESSIBLE, $provider->requests[0]->get_mode() );
		self::assertSame( 'team_cred', $provider->requests[0]->get_credential_id() );
		self::assertSame( RepositoryBrowseMode::PUBLIC_OWNER, $provider->requests[1]->get_mode() );
		self::assertSame( 'ACME', $provider->requests[1]->get_owner() );
		self::assertSame( 'team_cred', $provider->requests[1]->get_credential_id() );

		$repos = $result['data']['repositories'];
		self::assertSame(
			array(
				'acme/alpha-public',
				'Acme/private-plugin',
				'acme/renamed-private',
				'acme/shared-repo',
				'acme/zebra-public',
			),
			array_column( $repos, 'locator' )
		);

		// Accessible descriptors always win deduplication over public_owner duplicates (by locator and by provider_repository_id).
		self::assertTrue( $repos[1]['private'] );
		self::assertSame( 'team_cred', $repos[1]['credential_id'] );
		self::assertTrue( $repos[2]['private'] );
		self::assertSame( 'team_cred', $repos[2]['credential_id'] );
		self::assertSame( 'id-shared', $repos[3]['provider_repository_id'] );
		self::assertSame( 'team_cred', $repos[3]['credential_id'] );
		self::assertFalse( $repos[0]['private'] );
		self::assertNull( $repos[0]['credential_id'] );
	}

	public function test_accessible_owner_lookup_returns_external_public_owner_repos_via_public_owner(): void {
		$provider = $this->browser_provider(
			'gh',
			fn ( RepositoryBrowseRequest $request ): RepositoryBrowseResult => RepositoryBrowseMode::ACCESSIBLE === $request->get_mode()
				? new RepositoryBrowseResult( array( $this->descriptor( 'gh', 'my-org/private-plugin', id: '10', is_private: true, credential_id: 'team_cred' ) ) )
				: new RepositoryBrowseResult( array( $this->descriptor( 'gh', 'WordPress/gutenberg', id: '20', branch: 'trunk' ) ) ),
			true
		);

		$result = $this->controller( $provider, array( 'team_cred' ) )->dispatch( 'gh', 'accessible', 'WordPress', '', 'team_cred' );

		self::assertTrue( $result['success'] );
		self::assertSame( 200, $result['status'] );
		self::assertCount( 2, $provider->requests );
		self::assertSame( array( 'WordPress/gutenberg' ), array_column( $result['data']['repositories'], 'locator' ) );
		self::assertFalse( $result['data']['repositories'][0]['private'] );
	}

	public function test_accessible_owner_lookup_fails_closed_for_expired_rejected_or_missing_credential(): void {
		// 1. Missing credential fails before any provider call.
		$unused_provider = $this->browser_provider(
			'gh',
			static fn (): RepositoryBrowseResult => throw new RuntimeException( 'Provider must not be called for a missing credential.' ),
			true
		);
		$missing         = $this->controller( $unused_provider )->dispatch( 'gh', 'accessible', 'acme', '', 'deleted_cred' );
		self::assertFalse( $missing['success'] );
		self::assertSame( 400, $missing['status'] );
		self::assertSame( 'credential', $missing['data']['field'] );
		self::assertSame( 'credential_missing', $missing['data']['reason'] );
		self::assertCount( 0, $unused_provider->requests );

		// 2. Locally expired credential fails before any provider call.
		$expired = $this->expired_controller( $unused_provider )->dispatch( 'gh', 'accessible', 'acme', '', 'expired_cred' );
		self::assertFalse( $expired['success'] );
		self::assertSame( 401, $expired['status'] );
		self::assertSame( 'credential', $expired['data']['field'] );
		self::assertSame( 'credential_expired', $expired['data']['reason'] );
		self::assertCount( 0, $unused_provider->requests );

		// 3. Rejected credential on accessible stops before public_owner and never falls back to anonymous.
		$rejected_provider = $this->browser_provider(
			'gh',
			static fn (): RepositoryBrowseResult => throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) ),
			true
		);
		$rejected          = $this->controller( $rejected_provider, array( 'revoked_cred' ) )->dispatch( 'gh', 'accessible', 'acme', '', 'revoked_cred' );
		self::assertFalse( $rejected['success'] );
		self::assertSame( 401, $rejected['status'] );
		self::assertSame( 'credential', $rejected['data']['field'] );
		self::assertSame( 'credential_rejected', $rejected['data']['reason'] );
		self::assertCount( 1, $rejected_provider->requests );
		self::assertSame( RepositoryBrowseMode::ACCESSIBLE, $rejected_provider->requests[0]->get_mode() );
	}

	public function test_accessible_owner_lookup_handles_missing_owner_private_only_owner_and_public_owner_errors(): void {
		$dispatch_with_public_failure = function ( string $accessible_locator, string $id, string $owner, ProviderFailure $public_failure ): array {
			$provider = $this->browser_provider(
				'gh',
				fn ( RepositoryBrowseRequest $request ): RepositoryBrowseResult => RepositoryBrowseMode::ACCESSIBLE === $request->get_mode()
					? new RepositoryBrowseResult( array( $this->descriptor( 'gh', $accessible_locator, id: $id, is_private: true, credential_id: 'team_cred' ) ) )
					: throw new ProviderRequestFailed( $public_failure ),
				true
			);

			return $this->controller( $provider, array( 'team_cred' ) )->dispatch( 'gh', 'accessible', $owner, '', 'team_cred' );
		};

		// 1. Non-existent owner (0 accessible matches + 404 from public_owner) returns 404.
		$not_found = $dispatch_with_public_failure( 'other/repo', '1', 'missing-owner', new ProviderFailure( 'owner_not_found', 404 ) );
		self::assertFalse( $not_found['success'] );
		self::assertSame( 404, $not_found['status'] );
		self::assertSame( 'owner_not_found', $not_found['data']['reason'] );

		// 2. Private-only owner (non-empty accessible matches + 404 from public_owner) keeps accessible matches cleanly.
		$private_only = $dispatch_with_public_failure( 'private-org/secret', '2', 'private-org', new ProviderFailure( 'owner_not_found', 404 ) );
		self::assertTrue( $private_only['success'] );
		self::assertFalse( $private_only['data']['partial'] );
		self::assertSame( array( 'private-org/secret' ), array_column( $private_only['data']['repositories'], 'locator' ) );

		// 3. Rate-limited public_owner with non-empty accessible matches marks partial instead of discarding accessible matches.
		$partial = $dispatch_with_public_failure( 'acme/private-plugin', '3', 'acme', new ProviderFailure( 'rate_limited', 429, retry_after: 120 ) );
		self::assertTrue( $partial['success'] );
		self::assertTrue( $partial['data']['partial'] );
		self::assertStringContainsString( 'limiting lookups from this site', (string) $partial['data']['message'] );
		self::assertSame( array( 'acme/private-plugin' ), array_column( $partial['data']['repositories'], 'locator' ) );

		// 4. Auth failure on public_owner rethrows even when accessible returned matches.
		$revoked_midway = $dispatch_with_public_failure( 'acme/private-plugin', '4', 'acme', new ProviderFailure( 'credential_rejected', 401 ) );
		self::assertFalse( $revoked_midway['success'] );
		self::assertSame( 401, $revoked_midway['status'] );
		self::assertSame( 'credential', $revoked_midway['data']['field'] );
		self::assertSame( 'credential_rejected', $revoked_midway['data']['reason'] );
	}

	public function test_accessible_owner_lookup_rejects_non_public_descriptor_returned_by_public_owner(): void {
		foreach ( array( 'private', 'credential' ) as $case ) {
			$provider = $this->browser_provider(
				'gh',
				fn ( RepositoryBrowseRequest $request ): RepositoryBrowseResult => RepositoryBrowseMode::ACCESSIBLE === $request->get_mode()
					? new RepositoryBrowseResult( array( $this->descriptor( 'gh', 'acme/private-plugin', id: '1', is_private: true, credential_id: 'team_cred' ) ) )
					: new RepositoryBrowseResult(
						array(
							$this->descriptor(
								'gh',
								'acme/leaked-repo',
								id: '2',
								is_private: 'private' === $case,
								credential_id: 'credential' === $case ? 'team_cred' : null
							),
						)
					),
				true
			);

			$result = $this->controller( $provider, array( 'team_cred' ) )->dispatch( 'gh', 'accessible', 'acme', '', 'team_cred' );

			self::assertFalse( $result['success'], $case );
			self::assertSame( 502, $result['status'], $case );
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
			$this->assert_throws(
				static fn () => $controller->handle(),
				RuntimeException::class,
				'ran_booster_test_wp_die'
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

	public function test_render_htmx_response_renders_add_and_replace_credential_links_against_real_provider_registry(): void {
		$controller = $this->controller( new ExternalFixtureProvider( 'fixture' ) );
		$context    = array(
			'provider'          => 'fixture',
			'repository'        => 'acme/private-plugin',
			'return_page'       => 'ran-booster-plugins-create',
			'return_relink'     => 'private-plugin/private-plugin.php',
			'update_uri_locked' => false,
		);
		$cases      = array(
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
				array(
					'data-ran-booster-credential-return-link="add"',
					'>add a credential</a>',
					'add_credential=1',
					'tab=fixture',
					'view=credentials',
					'return_page=ran-booster-plugins-create',
					'return_relink=private-plugin%2Fprivate-plugin.php',
				),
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
				array(
					'data-ran-booster-credential-return-link="replace"',
					'>Replace it</a>',
					'replace_credential=cred-prod',
					'require_secret=1',
					'return_relink=private-plugin%2Fprivate-plugin.php',
				),
			),
		);

		foreach ( $cases as [ $result, $expected_fragments ] ) {
			$html = $controller->render_htmx_response( $result, 'lookup', $context );
			foreach ( $expected_fragments as $fragment ) {
				self::assertStringContainsString( $fragment, $html );
			}
		}
	}

	public function test_repository_list_filter_text_matches_repository_identity_not_branch_or_credential(): void {
		$html = RepositoryPickerController::render_repository_list_items_html(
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

		self::assertStringContainsString( 'data-ran-booster-repo-filter-text="acme/widget-plugin widget-slug"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repo-filter-text="acme/widget-plugin main', $html );
		self::assertStringNotContainsString( 'work token', $html );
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
		self::assertSame( 200, $custom_result['status'] );
		self::assertSame( $locator, $custom_result['data']['repository']['locator'] ?? null );
		self::assertCount( 1, $custom_provider->lookups );

		// Providers requiring two segments (like GitHub) still map a 400 or InvalidArgumentException to invalid_repository_format.
		foreach ( array(
			new RuntimeException( 'Enter a valid GitHub repository in owner/repository form.', 400 ),
			new InvalidArgumentException( 'Expected owner/repo.' ),
		) as $rejection ) {
			$strict_provider = $this->lookup_provider( 'gh', static fn (): RepositoryDescriptor => throw $rejection, false );
			$rejected        = $this->controller( $strict_provider )->dispatch( 'gh', 'lookup', '', $locator, '' );
			self::assertFalse( $rejected['success'] );
			self::assertSame( 400, $rejected['status'] );
			self::assertSame( 'repository', $rejected['data']['field'] ?? null );
			self::assertSame( 'invalid_repository_format', $rejected['data']['reason'] ?? null );
			self::assertSame( 'Enter a repository in owner/repo format.', $rejected['data']['message'] ?? null );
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
		return new class( ProviderCode::parse( $code ), $browse, $supports_public_default, $resolver ) implements RepositoryProvider, RepositoryBrowser {

			use SuppliesProviderDiagnostics;

			/** @var list<RepositoryBrowseRequest> */
			public array $requests = array();

			/** @var list<RepositoryLookupRequest> */
			public array $lookups = array();

			/**
			 * @param list<RepositoryDescriptor>|RepositoryBrowseResult|Closure(RepositoryBrowseRequest): RepositoryBrowseResult $browse
			 * @param ?Closure(RepositoryLookupRequest): RepositoryDescriptor                                                      $resolver
			 */
			public function __construct(
				private ProviderCode $code,
				private array|RepositoryBrowseResult|Closure $browse,
				private ?bool $supports_public_default,
				private ?Closure $resolver
			) {
			}

			public function get_metadata(): ProviderMetadata {
				$label = match ( $this->code->value ) {
					'gh'    => 'GitHub',
					'bb'    => 'Bitbucket',
					default => 'Fixture',
				};

				return new ProviderMetadata( $this->code, $label, 'https://example.test/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): ?PublicRepositoryBrowseMetadata {
				return null === $this->supports_public_default
					? null
					: new PublicRepositoryBrowseMetadata( $this->supports_public_default );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				$this->requests[] = $request;
				if ( $this->browse instanceof Closure ) {
					return ( $this->browse )( $request );
				}

				return $this->browse instanceof RepositoryBrowseResult
					? $this->browse
					: new RepositoryBrowseResult( $this->browse );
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
	private function lookup_provider(
		string $code,
		Closure $resolver,
		bool $supports_default
	): RepositoryProvider&RepositoryBrowser {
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
			if ( is_string( $profile ) ) {
				$profile_map[ $profile ] = $this->credential_profile( $provider_code, $profile );
			} else {
				$profile_map[ (string) $profile_id ] = $profile;
			}
		}

		return new RepositoryPickerController(
			new ProviderRegistry( array( $provider ) ),
			new RepositoryPickerSecretsFile( array( $provider_code => $profile_map ), $storage_unavailable ),
			$this->public_lookup_profiles,
			$observations,
			$clock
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

	/** @param array<string, mixed> $fields */
	private function post_handle( RepositoryPickerController $controller, string $provider, string $mode, array $fields = array() ): mixed {
		$_POST = array_merge(
			array(
				'provider' => $provider,
				'mode'     => $mode,
			),
			$fields
		);

		return $controller->handle();
	}

	/**
	 * @template TException of Throwable
	 * @param callable(): mixed        $action
	 * @param class-string<TException> $expected_class
	 */
	private function assert_throws( callable $action, string $expected_class, string $expected_message ): void {
		$caught = null;
		try {
			$action();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught );
		self::assertSame( $expected_message, $caught->getMessage() );
	}
}


/**
 * In-memory SecretsFile double returning controlled profiles or simulating storage unavailability.
 *
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused display-safe secrets fixture.
final class RepositoryPickerSecretsFile extends SecretsFile {

	/** @param array<string, array<string, CredentialProfile>> $profiles */
	public function __construct( private array $profiles, private bool $storage_unavailable = false ) {
	}

	public function credential_profiles( ProviderCode|string $provider ): array {
		if ( $this->storage_unavailable ) {
			throw new SecretsStorageUnavailable( 'Unreadable sidecar at /private/path-canary.' );
		}
		$code = $provider instanceof ProviderCode ? $provider->value : $provider;

		return $this->profiles[ $code ] ?? array();
	}
}
