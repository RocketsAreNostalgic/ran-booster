<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Support/ProviderFailureWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\RepositoryPickerController;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RuntimeException;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;

final class RepositoryPickerControllerTest extends TestCase {

	use \RAN\Tests\Support\CapturesBoosterLog;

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
			ProviderCode::parse( 'bb' ),
			array(
				new RepositoryDescriptor(
					ProviderCode::parse( 'bb' ),
					'workspace/repository',
					'repository',
					'provider-id-42',
					true,
					'trunk',
					'bitbucket-deploy'
				),
			)
		);
		$_POST    = array(
			'provider'      => 'bb',
			'mode'          => 'accessible',
			'credential_id' => 'bitbucket-deploy',
		);

		$result = $this->controller( $provider )->handle();

		self::assertTrue( $result['success'] );
		self::assertSame( 'bb', $result['data']['repositories'][0]['provider'] );
		self::assertSame( 'workspace/repository', $result['data']['repositories'][0]['locator'] );
		self::assertSame( 'repository', $result['data']['repositories'][0]['package_slug'] );
		self::assertInstanceOf( RepositoryBrowseRequest::class, $provider->request );
		self::assertSame( 'bitbucket-deploy', $provider->request->get_credential_id() );
	}

	public function test_accessible_browse_requires_one_selected_credential(): void {
		$provider = $this->browser_provider( ProviderCode::parse( 'bb' ), array() );
		$_POST    = array(
			'provider'      => 'bb',
			'mode'          => 'accessible',
			'credential_id' => 'all',
		);

		$this->controller( $provider )->handle();

		self::assertInstanceOf( RepositoryBrowseRequest::class, $provider->request );
		self::assertSame( 'all', $provider->request->get_credential_id() );

		$_POST = array(
			'provider' => 'bb',
			'mode'     => 'accessible',
		);

		$missing = $this->controller( $provider )->handle();

		self::assertFalse( $missing['success'] );
		self::assertSame( 400, $missing['status'] );
		self::assertSame( 'all', $provider->request->get_credential_id() );
	}

	public function test_anonymous_public_browse_keeps_using_the_existing_browser_capability(): void {
		$provider = $this->browser_provider( ProviderCode::parse( 'gh' ), array() );
		$_POST    = array(
			'provider' => 'gh',
			'mode'     => 'public',
			'owner'    => 'RocketsAreNostalgic',
		);

		$result = $this->controller( $provider )->handle();

		self::assertTrue( $result['success'] );
		self::assertInstanceOf( RepositoryBrowseRequest::class, $provider->request );
		self::assertSame( 'RocketsAreNostalgic', $provider->request->get_owner() );
		self::assertNotNull( $provider->request );
		self::assertNull( $provider->request->get_credential_id() );
	}

	public function test_credentialed_browsing_needs_secret_authority_while_anonymous_browsing_does_not(): void {
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array( 'activate_plugins' => false );
		$this->public_lookup_profiles->set( 'gh', 'Public_Profile' );
		try {
			$provider = $this->browser_provider( ProviderCode::parse( 'gh' ), array() );
			$_POST    = array(
				'provider'      => 'gh',
				'mode'          => 'accessible',
				'credential_id' => 'Public_Profile',
			);
			$result   = $this->controller( $provider, array( 'Public_Profile' ) )->handle();
			self::assertSame( array( false, 403, 'You are not allowed to browse with saved credentials.' ), array( $result['success'], $result['status'], $result['data']['message'] ) );
			self::assertNull( $provider->request );
			self::assertSame( array( '[ran-booster] Repository browse refused. {"operation":"repository_browse","provider":"gh","outcome_code":"credential_authority_missing"}' ), $this->captured_log_lines() );

			// Without secret authority, public browse does not apply the site Lookup credential and stays anonymous.
			$anonymous = $this->credentialed_public_browser_provider( ProviderCode::parse( 'gh' ), array() );
			$_POST     = array(
				'provider' => 'gh',
				'mode'     => 'public',
				'owner'    => 'RocketsAreNostalgic',
			);
			self::assertTrue( $this->controller( $anonymous, array( 'Public_Profile' ) )->handle()['success'] );
			self::assertNull( $anonymous->request?->get_credential_id() );
		} finally {
			unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
		}
	}

	public function test_unreadable_sidecar_blocks_credentialed_browsing_before_the_provider_request(): void {
		$this->public_lookup_profiles->set( 'gh', 'broken-profile' );
		foreach ( array( 'accessible', 'public' ) as $mode ) {
			$provider = 'accessible' === $mode
				? $this->browser_provider( ProviderCode::parse( 'gh' ), array() )
				: $this->credentialed_public_browser_provider_with_default_support( ProviderCode::parse( 'gh' ), array(), true );
			$_POST    = array(
				'provider'      => 'gh',
				'mode'          => $mode,
				'credential_id' => 'accessible' === $mode ? 'broken-profile' : '',
				'owner'         => 'RocketsAreNostalgic',
			);

			$result = $this->controller( $provider, array( 'broken-profile' ), true )->handle();

			self::assertFalse( $result['success'] );
			self::assertSame( 409, $result['status'] );
			self::assertStringContainsString( 'Restore the matching sidecar and site key', $result['data']['message'] );
			self::assertStringNotContainsString( '/private/path-canary', $result['data']['message'] );
			self::assertNull( $provider->request );
		}
	}

	public function test_configured_site_lookup_credential_is_used_automatically_without_returning_public_lookup_profile_id(): void {
		$provider = $this->credentialed_public_browser_provider( ProviderCode::parse( 'gh' ), array() );
		$this->public_lookup_profiles->set( 'gh', 'Public_Profile' );
		$_POST = array(
			'provider' => 'gh',
			'mode'     => 'public',
			'owner'    => 'RocketsAreNostalgic',
		);

		$result = $this->controller( $provider, array( 'Public_Profile' ) )->handle();

		self::assertTrue( $result['success'] );
		self::assertNotNull( $provider->request );
		self::assertSame( 'Public_Profile', $provider->request->get_credential_id() );
		self::assertArrayNotHasKey( 'public_lookup_profile_id', $result['data'] );
	}

	public function test_missing_or_stale_site_lookup_credential_falls_back_to_anonymous_public_browse(): void {
		foreach ( array( null, 'missing_profile' ) as $configured_id ) {
			$provider = $this->credentialed_public_browser_provider( ProviderCode::parse( 'gh' ), array() );
			$this->public_lookup_profiles->set( 'gh', $configured_id );
			$_POST = array(
				'provider' => 'gh',
				'mode'     => 'public',
				'owner'    => 'RocketsAreNostalgic',
			);

			$result = $this->controller( $provider )->handle();

			self::assertTrue( $result['success'] );
			self::assertNotNull( $provider->request );
			self::assertNull( $provider->request->get_credential_id() );
		}
	}

	public function test_public_browse_ignores_retired_per_form_public_lookup_fields(): void {
		$provider = $this->credentialed_public_browser_provider( ProviderCode::parse( 'gh' ), array() );
		$_POST    = array(
			'provider'                 => 'gh',
			'mode'                     => 'public',
			'owner'                    => 'RocketsAreNostalgic',
			'public_lookup_identity'   => 'profile',
			'public_lookup_profile_id' => 'Public_Profile',
		);

		$result = $this->controller( $provider, array( 'Public_Profile' ) )->handle();

		self::assertTrue( $result['success'] );
		self::assertNotNull( $provider->request );
		self::assertNull( $provider->request->get_credential_id() );
		self::assertArrayNotHasKey( 'public_lookup_profile_id', $result['data'] );
	}

	public function test_public_browse_rejects_private_or_credential_bearing_descriptors(): void {
		$this->public_lookup_profiles->set( 'gh', 'public-lookup' );
		foreach ( array( 'private', 'credential' ) as $case ) {
			$provider = $this->credentialed_public_browser_provider_with_default_support(
				ProviderCode::parse( 'gh' ),
				array(
					new RepositoryDescriptor(
						ProviderCode::parse( 'gh' ),
						'owner/repository',
						'repository',
						'42',
						'private' === $case,
						'main',
						'credential' === $case ? 'public-lookup' : null
					),
				),
				true
			);
			$_POST    = array(
				'provider' => 'gh',
				'mode'     => 'public',
				'owner'    => 'owner',
			);

			$result = $this->controller( $provider, array( 'public-lookup' ) )->handle();

			self::assertFalse( $result['success'] );
			self::assertSame( 502, $result['status'] );
			self::assertArrayNotHasKey( 'repositories', $result['data'] );
		}
	}

	public function test_provider_without_browsing_capability_fails_closed(): void {
		$provider = new class() implements RepositoryProvider {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}
		};
		$_POST    = array(
			'provider' => 'gh',
			'mode'     => 'accessible',
		);

		$result = $this->controller( $provider )->handle();

		self::assertFalse( $result['success'] );
		self::assertSame( 501, $result['status'] );
		self::assertSame(
			'The selected Git provider does not support repository browsing.',
			$result['data']['message']
		);
	}

	public function test_unavailable_provider_never_falls_back_and_same_provider_reactivation_restores_browsing(): void {
		$github = $this->browser_provider( ProviderCode::parse( 'gh' ), array() );
		$_POST  = array(
			'provider'      => 'temporarily-offline',
			'mode'          => 'accessible',
			'credential_id' => 'fixture-profile',
		);

		$unavailable = $this->controller( $github )->handle();

		self::assertFalse( $unavailable['success'] );
		self::assertSame( 400, $unavailable['status'] );
		self::assertSame( 'The selected Git provider is not available.', $unavailable['data']['message'] );
		self::assertNull( $github->request );

		$code        = ProviderCode::parse( 'temporarily-offline' );
		$reactivated = $this->browser_provider(
			$code,
			array(
				new RepositoryDescriptor(
					$code,
					'owner/repository',
					'repository',
					'stable-repository-id',
					false,
					'main',
					null
				),
			)
		);

		$restored = $this->controller( $reactivated )->handle();

		self::assertTrue( $restored['success'] );
		self::assertSame( 'temporarily-offline', $restored['data']['repositories'][0]['provider'] );
		self::assertSame( 'stable-repository-id', $restored['data']['repositories'][0]['provider_repository_id'] );
	}

	public function test_mismatched_provider_response_is_rejected_without_returning_repository_data(): void {
		$provider = $this->browser_provider(
			ProviderCode::parse( 'bb' ),
			array(
				new RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					'owner/repository',
					'repository',
					'1001',
					false,
					'main',
					null
				),
			)
		);
		$_POST    = array(
			'provider'      => 'bb',
			'mode'          => 'accessible',
			'credential_id' => 'fixture-profile',
		);

		$result = $this->controller( $provider )->handle();

		self::assertFalse( $result['success'] );
		self::assertSame( 502, $result['status'] );
		self::assertArrayNotHasKey( 'repositories', $result['data'] );
		self::assertSame( 'Repository browsing failed. Please try again.', $result['data']['message'] );
	}

	public function test_a_rate_limit_reported_only_by_status_names_the_provider_without_upstream_details(): void {
		$provider = new class() implements RepositoryProvider, RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract; these inputs do not affect this controlled result.
			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				throw new RuntimeException(
					'upstream-response-canary; Retry-After: header-canary; token-canary',
					429
				);
			}
		};
		$_POST    = array(
			'provider'      => 'gh',
			'mode'          => 'accessible',
			'credential_id' => 'fixture-profile',
		);

		$result = $this->controller( $provider )->handle();

		self::assertFalse( $result['success'] );
		self::assertSame( 429, $result['status'] );
		self::assertSame(
			'GitHub is limiting lookups from this site. Try again later.',
			$result['data']['message']
		);
		self::assertSame(
			array(
				'provider' => 'GitHub',
				'retry_at' => null,
			),
			$result['data']['rate_limit']
		);
		self::assertStringNotContainsString( 'upstream-response-canary', $result['data']['message'] );
		self::assertStringNotContainsString( 'header-canary', $result['data']['message'] );
		self::assertStringNotContainsString( 'token-canary', $result['data']['message'] );
	}

	public function test_an_anonymous_public_rate_limit_pauses_anonymous_browsing_and_carries_its_facts(): void {
		require_once __DIR__ . '/../Internal/AnonymousLookupCooldownWordPressFunctions.php';
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$provider   = new class() implements RepositoryProvider, RepositoryBrowser {

				use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

				public int $calls = 0;

				public function get_metadata(): ProviderMetadata {
					return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract.
				public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
					++$this->calls;
					throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', retry_after: 3540 ) );
				}
			};
			$_POST      = array(
				'provider' => 'gh',
				'mode'     => 'public',
				'owner'    => 'RocketsAreNostalgic',
			);
			$controller = $this->controller( $provider );

			$first    = $controller->handle();
			$retry_at = $first['data']['rate_limit']['retry_at'] ?? null;
			self::assertFalse( $first['success'] );
			self::assertSame( 'GitHub is limiting lookups from this site. Try again in about 59 minutes.', $first['data']['message'] );
			self::assertSame( 'GitHub', $first['data']['rate_limit']['provider'] ?? null );
			self::assertIsInt( $retry_at );
			self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

			// The next anonymous browse is not sent and reports the same limit.
			$second = $controller->handle();
			self::assertSame( 1, $provider->calls );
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
			$_POST                                      = array(
				'provider'      => 'gh',
				'mode'          => 'accessible',
				'credential_id' => 'fixture-profile',
			);
			$controller->handle();
			self::assertSame( 2, $provider->calls );
			self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'] );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	/** @return array<string, array{ProviderFailure, int, string}> */
	public static function carried_failure_provider(): array {
		return array(
			'rate limit with a retry time' => array( new ProviderFailure( 'rate_limited', retry_after: 120 ), 429, 'GitHub is limiting lookups from this site. Try again in about 2 minutes.' ),
			'expired credential'           => array( new ProviderFailure( 'credential_expired' ), 401, 'The credential has expired.' ),
			'under-scoped credential'      => array( new ProviderFailure( 'permission_denied', 403 ), 403, 'The credential lacks permission for this request.' ),
			'dns failure'                  => array( new ProviderFailure( 'dns_failed' ), 504, 'This site could not look up the Git provider host.' ),
			'blocked by the site'          => array( new ProviderFailure( 'blocked_by_site' ), 504, 'This site blocks outbound requests to the Git provider.' ),
			'store failure'                => array( new ProviderFailure( 'credential_store_unavailable' ), 503, 'Booster could not read the saved credential.' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'carried_failure_provider' )]
	public function test_a_carried_provider_failure_is_worded_by_core_and_never_echoes_provider_text( ProviderFailure $failure, int $status, string $message ): void {
		$provider = new class( $failure ) implements RepositoryProvider, RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private ProviderFailure $failure ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract.
			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				throw new ProviderRequestFailed( $this->failure );
			}
		};
		$_POST    = array(
			'provider'      => 'gh',
			'mode'          => 'accessible',
			'credential_id' => 'fixture-profile',
		);

		$result = $this->controller( $provider )->handle();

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
		$provider = new class() implements RepositoryProvider, RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract.
			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				throw new RuntimeException( 'sentinel-provider-message ghp_abcdefghijklmnop1234', 404 );
			}
		};
		$_POST    = array(
			'provider'      => 'gh',
			'mode'          => 'accessible',
			'credential_id' => 'fixture-profile',
		);

		$result = $this->controller( $provider )->handle();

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
		$provider = new class() implements RepositoryProvider, RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract; these inputs do not affect this controlled result.
			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				return new \RAN\RepositoryProvider\RepositoryBrowseResult(
					array(
						new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repository', 'repository', '42', false, 'main', null ),
					),
					\RAN\RepositoryProvider\RepositoryBrowseResult::RATE_LIMIT
				);
			}
		};
		$_POST    = array(
			'provider'      => 'gh',
			'mode'          => 'accessible',
			'credential_id' => 'profile',
		);

		$result = $this->controller( $provider )->handle();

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
		$provider = new class() implements RepositoryProvider, RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of browse_repositories retains the production method contract; these inputs do not affect this controlled result.
			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				return new \RAN\RepositoryProvider\RepositoryBrowseResult( array(), \RAN\RepositoryProvider\RepositoryBrowseResult::RATE_LIMIT );
			}
		};
		$_POST    = array(
			'provider'      => 'gh',
			'mode'          => 'accessible',
			'credential_id' => 'profile',
		);

		$result = $this->controller( $provider )->handle();

		self::assertTrue( $result['success'] );
		self::assertSame( 'Les dépôts affichés sont incomplets.', $result['data']['message'] );
	}

	public function test_lookup_uses_chosen_credential_then_site_lookup_then_anonymous_and_returns_exact_found_message(): void {
		$provider = $this->lookup_provider(
			ProviderCode::parse( 'gh' ),
			static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$request->locator,
				'my-plugin',
				'repo-99',
				null !== $request->credential_id && ! $request->public_only,
				'main',
				$request->credential_id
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
			ProviderCode::parse( 'gh' ),
			static function ( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access', 404 ) );
			},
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
			ProviderCode::parse( 'gh' ),
			static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$request->locator,
				'private-plugin',
				'repo-7',
				true,
				'main',
				'site_lookup'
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

	public function test_lookup_401_and_expired_credentials_bind_to_credential_field_with_label_and_expiry(): void {
		// 1. Local known-expired credential stops before any provider call.
		$provider         = $this->lookup_provider(
			ProviderCode::parse( 'gh' ),
			static function (): RepositoryDescriptor {
				throw new RuntimeException( 'Provider must not be called for a locally expired credential.' );
			},
			true
		);
		$expired_profiles = array(
			'expired_cred' => array(
				'id'            => 'expired_cred',
				'provider'      => 'gh',
				'label'         => 'Release token',
				'kind'          => 'fixture',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'self_destruct' => false,
				'destroy_on'    => '2025-01-15',
			),
		);
		$observations     = new InMemoryCredentialExpiryObservationStore();
		$observations->set_manual_expiry( 'gh', 'expired_cred', '2025-01-15' );
		$controller = new RepositoryPickerController(
			new ProviderRegistry( array( $provider ) ),
			new RepositoryPickerSecretsFile( array( 'gh' => $expired_profiles ) ),
			$this->public_lookup_profiles,
			$observations
		);

		$expired_result = $controller->dispatch( 'gh', 'lookup', '', 'acme/private-plugin', 'expired_cred' );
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
			ProviderCode::parse( 'gh' ),
			static function (): RepositoryDescriptor {
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			},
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

	public function test_lookup_validates_repository_format_and_preserves_bitbucket_403_and_rate_limit_without_fallthrough(): void {
		$provider   = $this->lookup_provider(
			ProviderCode::parse( 'bb' ),
			static function ( RepositoryLookupRequest $request ): RepositoryDescriptor {
				if ( 'ws/forbidden' === $request->locator ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
				}
				if ( 'ws/limited' === $request->locator ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, retry_after: 120 ) );
				}
				throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout', 504 ) );
			},
			false
		);
		$controller = $this->controller( $provider, array( 'bb_cred' ) );

		// Invalid format stops before calling the provider.
		foreach ( array( 'owner-only', 'a/b/c', '../repo', 'owner/bad space' ) as $invalid ) {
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

	public function test_owner_query_with_chosen_credential_lists_that_owners_public_repositories(): void {
		$provider   = new class() implements RepositoryProvider, CredentialedPublicRepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			/** @var list<RepositoryBrowseRequest> */
			public array $requests = array();

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				$this->requests[] = $request;

				return new \RAN\RepositoryProvider\RepositoryBrowseResult(
					array(
						new RepositoryDescriptor(
							ProviderCode::parse( 'gh' ),
							$request->get_owner() . '/public-plugin',
							'public-plugin',
							'pub-1',
							false,
							'main',
							null
						),
					)
				);
			}
		};
		$controller = $this->controller( $provider, array( 'scoped_cred' ) );
		$result     = $controller->dispatch( 'gh', 'public', 'outside-owner', '', 'scoped_cred' );

		self::assertTrue( $result['success'] );
		self::assertSame( 200, $result['status'] );
		self::assertCount( 1, $provider->requests );
		self::assertSame( \RAN\RepositoryProvider\RepositoryBrowseMode::PUBLIC_OWNER, $provider->requests[0]->get_mode() );
		self::assertSame( 'outside-owner', $provider->requests[0]->get_owner() );
		self::assertSame( 'scoped_cred', $provider->requests[0]->get_credential_id() );
		self::assertSame( 'outside-owner/public-plugin', $result['data']['repositories'][0]['locator'] );

		// Provider without CredentialedPublicRepositoryBrowser falls back to anonymous public owner browse.
		$basic_provider   = new class() implements RepositoryProvider, RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			/** @var list<RepositoryBrowseRequest> */
			public array $requests = array();

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Workspace' );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				$this->requests[] = $request;

				return new \RAN\RepositoryProvider\RepositoryBrowseResult(
					array(
						new RepositoryDescriptor(
							ProviderCode::parse( 'bb' ),
							$request->get_owner() . '/public-theme',
							'public-theme',
							'bb-pub-1',
							false,
							'main',
							null
						),
					)
				);
			}
		};
		$basic_controller = $this->controller( $basic_provider, array( 'bb_cred' ) );
		$basic_result     = $basic_controller->dispatch( 'bb', 'public', 'public-ws', '', 'bb_cred' );

		self::assertTrue( $basic_result['success'] );
		self::assertCount( 1, $basic_provider->requests );
		self::assertSame( \RAN\RepositoryProvider\RepositoryBrowseMode::PUBLIC_OWNER, $basic_provider->requests[0]->get_mode() );
		self::assertSame( 'public-ws', $basic_provider->requests[0]->get_owner() );
		self::assertNull( $basic_provider->requests[0]->get_credential_id() );
		self::assertSame( 'public-ws/public-theme', $basic_result['data']['repositories'][0]['locator'] );
	}

	/**
	 * @param \Closure(RepositoryLookupRequest): RepositoryDescriptor $resolver
	 * @return RepositoryProvider&CredentialedPublicRepositoryBrowser&object{lookups: list<RepositoryLookupRequest>}
	 */
	private function lookup_provider(
		ProviderCode $code,
		\Closure $resolver,
		bool $supports_default
	): RepositoryProvider&CredentialedPublicRepositoryBrowser {
		return new class( $code, $resolver, $supports_default ) implements RepositoryProvider, CredentialedPublicRepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			/** @var list<RepositoryLookupRequest> */
			public array $lookups = array();

			/** @param \Closure(RepositoryLookupRequest): RepositoryDescriptor $resolver */
			public function __construct(
				private ProviderCode $code,
				private \Closure $resolver,
				private bool $supports_default
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'bb' === $this->code->value ? 'Bitbucket' : 'GitHub', 'https://example.test/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( $this->supports_default );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Fixture contract stub.
			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				return new \RAN\RepositoryProvider\RepositoryBrowseResult( array() );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				$this->lookups[] = $request;

				return ( $this->resolver )( $request );
			}
		};
	}

	/**
	 * @param list<RepositoryDescriptor> $repositories
	 * @return RepositoryProvider&RepositoryBrowser&object{request: ?RepositoryBrowseRequest}
	 */
	private function browser_provider( ProviderCode $code, array $repositories ): RepositoryProvider&RepositoryBrowser {
		return new class( $code, $repositories ) implements RepositoryProvider, RepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public ?RepositoryBrowseRequest $request;

			/**
			 * @param list<RepositoryDescriptor> $repositories
			 */
			public function __construct(
				private ProviderCode $code,
				private array $repositories
			) {
				$this->request = null;
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'Fixture', 'https://example.test/', 'Owner' );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				$this->request = $request;

				return new \RAN\RepositoryProvider\RepositoryBrowseResult( $this->repositories );
			}
		};
	}

	/**
	 * @param list<RepositoryDescriptor> $repositories
	 * @return RepositoryProvider&CredentialedPublicRepositoryBrowser&object{request: ?RepositoryBrowseRequest}
	 */
	private function credentialed_public_browser_provider( ProviderCode $code, array $repositories ): RepositoryProvider&CredentialedPublicRepositoryBrowser {
		return $this->credentialed_public_browser_provider_with_default_support( $code, $repositories, true );
	}

	/**
	 * @param list<RepositoryDescriptor> $repositories
	 * @return RepositoryProvider&CredentialedPublicRepositoryBrowser&object{request: ?RepositoryBrowseRequest}
	 */
	private function credentialed_public_browser_provider_with_default_support(
		ProviderCode $code,
		array $repositories,
		bool $supports_default
	): RepositoryProvider&CredentialedPublicRepositoryBrowser {
		return new class( $code, $repositories, $supports_default ) implements RepositoryProvider, CredentialedPublicRepositoryBrowser {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public ?RepositoryBrowseRequest $request = null;

			/**
			 * @param list<RepositoryDescriptor> $repositories
			 */
			public function __construct(
				private ProviderCode $code,
				private array $repositories,
				private bool $supports_default
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'Fixture', 'https://example.test/', 'Owner' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( $this->supports_default );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				$this->request = $request;

				return new \RAN\RepositoryProvider\RepositoryBrowseResult( $this->repositories );
			}
		};
	}

	/**
	 * @param list<string> $profile_ids
	 */
	private function controller(
		RepositoryProvider $provider,
		array $profile_ids = array(),
		bool $storage_unavailable = false
	): RepositoryPickerController {
		$provider_code = $provider->get_metadata()->code->value;
		$profiles      = array();
		foreach ( $profile_ids as $profile_id ) {
			$profiles[ $profile_id ] = array(
				'id'            => $profile_id,
				'provider'      => $provider_code,
				'label'         => 'Fixture credential',
				'kind'          => 'fixture',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'self_destruct' => false,
				'destroy_on'    => null,
			);
		}

		return new RepositoryPickerController(
			new ProviderRegistry( array( $provider ) ),
			new RepositoryPickerSecretsFile( array( $provider_code => $profiles ), $storage_unavailable ),
			$this->public_lookup_profiles
		);
	}
}


/** @phpstan-import-type CredentialProfile from SecretsFile */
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
