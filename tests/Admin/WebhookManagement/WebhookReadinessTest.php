<?php
/**
 * Unit tests for local webhook readiness evaluation and credential-gated choices.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Package;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\TempDirectoryTrait;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/**
 * Verifies local webhook readiness evaluation, SSRF URL rejection, credential preselection, and storage-state gating.
 *
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
final class WebhookReadinessTest extends TestCase {
	use TempDirectoryTrait;
	use WebhookManagementFixtures;

	private const string STORE_PATH = '/private/.ran-booster/site/ran-booster-store.json';

	#[DataProvider( 'callback_url_cases' )]
	public function test_is_structurally_public_https_validates_public_and_hostile_callback_urls( string $url, string $provider, bool $expected ): void {
		self::assertSame( $expected, $this->readiness()->is_structurally_public_https( $url, $provider ), $url );
	}

	/** @return array<string, array{string, string, bool}> */
	public static function callback_url_cases(): array {
		return array(
			'pretty permalink'                 => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', 'gh', true ),
			'plain permalink raw slashes'      => array( 'https://example.com/?rest_route=/ran-booster/v1/webhooks/gh', 'gh', true ),
			'plain permalink encoded slashes'  => array( 'https://example.com/?rest_route=%2Fran-booster%2Fv1%2Fwebhooks%2Fgh', 'gh', true ),
			'plain permalink on index.php'     => array( 'https://example.com/index.php?rest_route=%2Fran-booster%2Fv1%2Fwebhooks%2Fgh', 'gh', true ),
			'plain permalink on subdirectory'  => array( 'https://example.com/subsite/?rest_route=/ran-booster/v1/webhooks/bb', 'bb', true ),
			'explicit non-default port pretty' => array( 'https://example.com:8443/wp-json/ran-booster/v1/webhooks/gh', 'gh', true ),
			'explicit non-default port plain'  => array( 'https://example.com:8443/?rest_route=/ran-booster/v1/webhooks/gh', 'gh', true ),
			'public ipv4 address'              => array( 'https://203.0.113.10/wp-json/ran-booster/v1/webhooks/gh', 'gh', true ),
			'plain http'                       => array( 'http://example.com/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'localhost'                        => array( 'https://localhost/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'localhost trailing dot'           => array( 'https://localhost./wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'dot local'                        => array( 'https://site.local/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'dot test'                         => array( 'https://site.test/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'dot localhost'                    => array( 'https://app.localhost/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'dot internal'                     => array( 'https://service.internal/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'dot invalid'                      => array( 'https://site.invalid/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'loopback ipv4'                    => array( 'https://127.0.0.1/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'unspecified ipv4'                 => array( 'https://0.0.0.0/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'cgnat ipv4'                       => array( 'https://100.64.0.1/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'private ipv4'                     => array( 'https://192.168.1.50/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'loopback ipv6'                    => array( 'https://[::1]/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'ipv4-mapped loopback ipv6'        => array( 'https://[::ffff:127.0.0.1]/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'userinfo'                         => array( 'https://user:pass@example.com/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
			'fragment'                         => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh#frag', 'gh', false ),
			'arbitrary query'                  => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh?foo=bar', 'gh', false ),
			'extra param with rest_route'      => array( 'https://example.com/?rest_route=/ran-booster/v1/webhooks/gh&extra=1', 'gh', false ),
			'wrong provider in query'          => array( 'https://example.com/?rest_route=/ran-booster/v1/webhooks/bb', 'gh', false ),
			'wrong route in query'             => array( 'https://example.com/?rest_route=/wp/v2/posts', 'gh', false ),
			'array rest_route'                 => array( 'https://example.com/?rest_route[]=/ran-booster/v1/webhooks/gh', 'gh', false ),
			'port zero'                        => array( 'https://example.com:0/wp-json/ran-booster/v1/webhooks/gh', 'gh', false ),
		);
	}

	/** @return array<string, array{0: list<array{0: string, 1: string, 2?: PackageSource}>, 1: list<string>, 2: bool, 3: ?string}> */
	public static function preselection_cases(): array {
		return array(
			'multi eligible single package'        => array( array( array( 'owner/one.php', 'cred_file_one' ) ), array( 'cred_file_one', 'cred_config', 'cred_file_two' ), false, null ),
			'multi eligible shared packages'       => array( array( array( 'owner/one.php', 'cred_file_one' ), array( 'owner/two.php', 'cred_file_one' ) ), array( 'cred_file_one', 'cred_config', 'cred_file_two' ), false, null ),
			'multi eligible release-only package'  => array( array( array( 'owner/one.php', 'cred_file_one', PackageSource::RELEASE_ASSET ) ), array( 'cred_file_one', 'cred_config', 'cred_file_two' ), true, null ),
			'single eligible single package'       => array( array( array( 'owner/one.php', 'cred_file_one' ) ), array( 'cred_file_one', 'cred_config' ), false, 'cred_file_one' ),
			'single eligible shared packages'      => array( array( array( 'owner/one.php', 'cred_file_one' ), array( 'owner/two.php', 'cred_file_one' ) ), array( 'cred_file_one', 'cred_config' ), false, 'cred_file_one' ),
			'public repository'                    => array( array( array( 'owner/one.php', '' ) ), array( 'cred_file_one', 'cred_config' ), false, null ),
			'conflicting package credentials'      => array( array( array( 'owner/one.php', 'cred_file_one' ), array( 'owner/two.php', 'cred_file_two' ) ), array( 'cred_file_one', 'cred_config', 'cred_file_two' ), false, null ),
			'immutable config credential'          => array( array( array( 'owner/one.php', 'cred_config' ) ), array( 'cred_file_one', 'cred_config' ), false, null ),
			'deleted missing credential'           => array( array( array( 'owner/one.php', 'cred_deleted' ) ), array( 'cred_file_one', 'cred_config' ), false, null ),
			'zero eligible empty store'            => array( array( array( 'owner/one.php', 'cred_file_one' ) ), array(), false, null ),
			'zero eligible only config credential' => array( array( array( 'owner/one.php', 'cred_config' ) ), array( 'cred_config' ), false, null ),
		);
	}

	/**
	 * @param list<array{0: string, 1: string, 2?: PackageSource}> $package_specs
	 * @param list<string>                                         $credential_keys
	 */
	#[DataProvider( 'preselection_cases' )]
	public function test_target_preselects_credential_only_when_provider_has_one_eligible_matching_credential(
		array $package_specs,
		array $credential_keys,
		bool $include_release_only,
		?string $expected_credential_id
	): void {
		$catalog     = array(
			'cred_file_one' => self::credential_profile( 'cred_file_one', 'Primary token' ),
			'cred_config'   => self::credential_profile( 'cred_config', 'Config token', 'constant', true ),
			'cred_file_two' => self::credential_profile( 'cred_file_two', 'Webhooks token' ),
		);
		$credentials = array_intersect_key( $catalog, array_flip( $credential_keys ) );
		$packages    = array_map(
			fn ( array $spec ): Package => $this->package_stub( $spec[0], 'owner/repo', '101', $spec[1], $spec[2] ?? PackageSource::BRANCH ),
			$package_specs
		);

		$target = $this->readiness( $packages, credentials: $credentials )->target( 'gh', '101', $include_release_only );
		self::assertIsArray( $target );
		self::assertSame( $expected_credential_id, $target['preselected_credential_id'] );
	}

	public function test_evaluate_reports_site_and_repository_readiness_with_plain_permalink_callback(): void {
		$projection = $this->readiness(
			array(
				$this->package_stub( 'owner/one.php', 'owner/repo', '101', 'cred_1' ),
				$this->package_stub( 'owner/noid.php', 'owner/no-id', '', '' ),
			),
			callback_url: 'https://example.com/?rest_route=/ran-booster/v1/webhooks/gh'
		)->evaluate( 'gh' );

		self::assertSame( array( WebhookReadiness::READY, array() ), array( $projection['site']['status'], $projection['site']['reason_codes'] ) );
		self::assertCount( 2, $projection['repositories'] );
		self::assertTrue( $projection['repositories'][1]['eligible'] );
		self::assertFalse( $projection['repositories'][0]['eligible'] );
		self::assertSame( array( 'repository_identity_unavailable' ), $projection['repositories'][0]['reason_codes'] );
	}

	public function test_owner_secrets_cover_every_branch_repository_under_the_owner(): void {
		$owner        = self::webhook_profile_entry( 'Owner', 'owner', 'Owner', null );
		$repository   = self::webhook_profile_entry( 'Beta', 'repository', 'owner/beta', '102' );
		$by_locator   = self::webhook_profile_entry( 'No ID', 'repository', 'OWNER/no-id', '999' );
		$repositories = $this->readiness(
			array(
				$this->package_stub( 'owner/zeta.php', 'owner/zeta', '106', '' ),
				$this->package_stub( 'owner/alpha.php', 'owner/alpha', '101', '' ),
				$this->package_stub( 'owner/alpha-two.php', 'owner/alpha', '101', '' ),
				$this->package_stub( 'owner/beta.php', 'owner/beta', '102', '' ),
				$this->package_stub( 'owner/gamma.php', 'owner/gamma', '103', '', PackageSource::RELEASE_ASSET ),
				$this->package_stub( 'owner/no-id.php', 'owner/no-id', '', '' ),
				$this->package_stub( 'owner/split-one.php', 'owner/split', '107', '' ),
				$this->package_stub( 'owner/split-two.php', 'owner/split', '108', '' ),
				$this->package_stub( 'other/delta.php', 'other/delta', '201', '' ),
			),
			webhook_profiles: array(
				'wh_owner' => $owner,
				'wh_beta'  => $repository,
			)
		)->evaluate( 'gh' )['repositories'];
		$covered      = static fn ( array $profile ): array => array_map(
			static fn ( array $entry ): string => $entry['repository'] . '=' . ( $entry['repository_id'] ?? 'none' ),
			WebhookReadiness::covered_repositories( $repositories, $profile )
		);

		self::assertSame( array( 'owner/alpha=101', 'owner/beta=102', 'owner/no-id=none', 'owner/split=none', 'owner/zeta=106' ), $covered( $owner ) );
		self::assertSame( array( 'owner/beta=102' ), $covered( $repository ) );
		self::assertSame( array( 'owner/no-id=none' ), $covered( $by_locator ) );
		self::assertSame( array(), $covered( array( 'configured' => false ) + $owner ) );
	}

	public function test_identity_conflicts_compare_exact_strings_and_include_release_packages(): void {
		// Exact string IDs ('01' !== '1') conflict rather than collapsing numerically.
		$string_id_readiness = $this->readiness(
			array(
				$this->package_stub( 'owner/padded.php', ' /Owner/Repo/ ', '01', '' ),
				$this->package_stub( 'owner/plain.php', 'owner/repo', '1', '' ),
			)
		);
		$projection          = $string_id_readiness->evaluate( 'gh' )['repositories'];
		self::assertCount( 1, $projection );
		self::assertNull( $projection[0]['repository_id'] );
		self::assertSame( array( 'repository_identity_conflict' ), $projection[0]['reason_codes'] );
		self::assertNull( $string_id_readiness->target( 'gh', '01' ) );
		self::assertNull( $string_id_readiness->target( 'gh', '1' ) );

		// identity_conflicts() pairs each disagreeing package cleanly.
		self::assertSame(
			array(
				'two-ids-a' => array( 'two-ids-b' ),
				'two-ids-b' => array( 'two-ids-a' ),
				'renamed-a' => array( 'renamed-b' ),
				'renamed-b' => array( 'renamed-a' ),
			),
			WebhookReadiness::identity_conflicts(
				array(
					'two-ids-a'  => $this->package_stub( 'a.php', ' /Owner/Split/ ', '01', '' ),
					'two-ids-b'  => $this->package_stub( 'b.php', 'owner/split', '1', '', PackageSource::RELEASE_ASSET ),
					'renamed-a'  => $this->package_stub( 'c.php', 'owner/old-name', '7', '' ),
					'renamed-b'  => $this->package_stub( 'd.php', 'owner/new-name', '7', '' ),
					'agreeing-a' => $this->package_stub( 'e.php', 'owner/fine', '9', '' ),
					'agreeing-b' => $this->package_stub( 'f.php', 'OWNER/fine/', '9', '' ),
					'no-id'      => $this->package_stub( 'g.php', 'owner/split', '', '' ),
				)
			)
		);

		// Published-release packages participate in identity checks (disagreeing ID, reused ID, and agreeing ID).
		$conflict  = $this->readiness(
			array(
				$this->package_stub( 'owner/branch.php', '/Owner/Repo/', '101', '' ),
				$this->package_stub( 'owner/release.php', 'owner/repo', '202', '', PackageSource::RELEASE_ASSET ),
			)
		);
		$reused_id = $this->readiness(
			array(
				$this->package_stub( 'owner/branch.php', '/Owner/Repo/', '101', '' ),
				$this->package_stub( 'owner/release.php', 'owner/other', '101', '', PackageSource::RELEASE_ASSET ),
			)
		);
		$agreed    = $this->readiness(
			array(
				$this->package_stub( 'owner/branch.php', '/Owner/Repo/', '101', '' ),
				$this->package_stub( 'owner/release.php', 'owner/repo', '101', '', PackageSource::RELEASE_ASSET ),
			)
		);

		$blocked = $conflict->evaluate( 'gh' )['repositories'];
		self::assertCount( 1, $blocked );
		self::assertSame( array( 'owner/branch.php' ), $blocked[0]['package_references'] );
		self::assertSame( array( 'repository_identity_conflict' ), $blocked[0]['reason_codes'] );
		self::assertNull( $conflict->target( 'gh', '101' ) );
		self::assertSame( array( 'repository_identity_conflict' ), $reused_id->evaluate( 'gh' )['repositories'][0]['reason_codes'] );
		self::assertNull( $reused_id->target( 'gh', '101' ) );
		self::assertSame( '101', $agreed->evaluate( 'gh' )['repositories'][0]['repository_id'] );
		self::assertNotNull( $agreed->target( 'gh', '101' ) );
	}

	public function test_package_order_invariance_and_slash_only_locator_never_matches_blank_target(): void {
		$profile_id = 'wh_' . str_repeat( 'b', 24 );
		$profiles   = array( $profile_id => self::webhook_profile_entry( 'Owner secret', 'owner', 'Owner', '' ) );
		$padded     = $this->package_stub( 'owner/padded.php', ' /Owner/Repo/ ', '101', '' );
		$plain      = $this->package_stub( 'owner/plain.php', 'owner/repo', '101', '' );
		$results    = array();
		foreach ( array( array( $padded, $plain ), array( $plain, $padded ), array( $padded ) ) as $packages ) {
			$locator      = 1 === count( $packages ) ? ' /Owner/Repo/ ' : 'owner/repo';
			$readiness    = $this->readiness( $packages, webhook_profiles: $profiles );
			$repositories = $readiness->evaluate( 'gh' )['repositories'];
			self::assertCount( 1, $repositories );
			self::assertSame( WebhookReadiness::SECRET_SHARED, $repositories[0]['local_secret_coverage'] );
			$choices = $readiness->webhook_profile_choices( 'gh', '101' );
			self::assertSame( array( $profile_id ), array_column( $choices, 'id' ) );
			$covered = WebhookReadiness::covered_repositories( $repositories, $profiles[ $profile_id ] );
			self::assertSame(
				array(
					array(
						'repository'    => $locator,
						'repository_id' => '101',
					),
				),
				$covered
			);
			$results[] = array( $repositories, $choices, $covered );
		}
		self::assertSame( $results[0], $results[1] );

		// Slash-only locator never matches blank or slash-only profile targets.
		$blank_profiles = array(
			'wh_' . str_repeat( '0', 24 ) => self::webhook_profile_entry( 'Blank 0', 'owner', '', '' ),
			'wh_' . str_repeat( '1', 24 ) => self::webhook_profile_entry( 'Blank 1', 'owner', '/', '' ),
			'wh_' . str_repeat( '2', 24 ) => self::webhook_profile_entry( 'Blank 2', 'owner', ' / ', '' ),
			'wh_' . str_repeat( 'f', 24 ) => self::webhook_profile_entry( 'Blank repo', 'repository', '', '301' ),
		);
		$slash          = $this->readiness( array( $this->package_stub( 'owner/slash.php', '/', '301', '' ) ), webhook_profiles: $blank_profiles );
		$slash_repos    = $slash->evaluate( 'gh' )['repositories'];
		self::assertSame( WebhookReadiness::SECRET_NONE, $slash_repos[0]['local_secret_coverage'] );
		self::assertSame( array(), $slash->webhook_profile_choices( 'gh', '301' ) );
		foreach ( $blank_profiles as $profile ) {
			self::assertSame( array(), WebhookReadiness::covered_repositories( $slash_repos, $profile ) );
		}
	}

	public function test_applicable_webhook_profiles_and_profile_choices_enforce_authority_id_ranking_and_mutability(): void {
		$owner_profile         = self::applicable_profile_fixture( 'wh_owner_1', 'Workspace secret', 'owner', 'Owner' );
		$global_profile        = self::applicable_profile_fixture( 'wh_global_1', 'Invented global secret', 'global', '' );
		$stale_repo_profile    = self::applicable_profile_fixture( 'wh_stale_repo', 'Recreated repo old secret', 'repository', 'owner/repo', '999' );
		$assisted_repo_profile = self::applicable_profile_fixture( 'wh_assisted_1', 'Booster secret', 'repository', 'owner/repo', '101', 'assisted' );
		$manual_repo_profile   = self::applicable_profile_fixture( 'wh_manual_1', 'Manual repo secret', 'repository', 'Owner/Repo', '101' );
		$scope_labels          = array(
			'repository' => 'Repository',
			'owner'      => 'Workspace',
		);

		$rejected = WebhookReadiness::applicable_webhook_profiles( '101', 'owner/repo', array( $stale_repo_profile, $global_profile ), $scope_labels );
		self::assertSame( array(), $rejected['profiles'] );
		self::assertNull( $rejected['replaceable_repository_profile'] );

		$assisted_only = WebhookReadiness::applicable_webhook_profiles( '101', 'owner/repo', array( $owner_profile, $assisted_repo_profile, $stale_repo_profile, $global_profile ), $scope_labels );
		self::assertSame( array( 'wh_assisted_1', 'wh_owner_1' ), array_column( $assisted_only['profiles'], 'id' ) );
		self::assertSame( array( 'Repository', 'Workspace' ), array_column( $assisted_only['profiles'], 'scope_label' ) );
		self::assertNull( $assisted_only['replaceable_repository_profile'] );

		$with_manual = WebhookReadiness::applicable_webhook_profiles( '101', 'owner/repo', array( $owner_profile, $assisted_repo_profile, $manual_repo_profile ), $scope_labels );
		self::assertSame( array( 'wh_assisted_1', 'wh_manual_1', 'wh_owner_1' ), array_column( $with_manual['profiles'], 'id' ) );
		self::assertSame(
			array(
				'id'     => 'wh_manual_1',
				'label'  => 'Manual repo secret',
				'target' => 'Owner/Repo',
			),
			$with_manual['replaceable_repository_profile']
		);

		// webhook_profile_choices() filters to mutable file profiles applicable to the repository.
		$matching_repo_id  = 'wh_' . str_repeat( 'a', 24 );
		$matching_owner_id = 'wh_' . str_repeat( 'b', 24 );
		$choices           = $this->readiness(
			array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			webhook_profiles: array(
				$matching_repo_id             => self::webhook_profile_entry( 'Repo secret', 'repository', 'owner/repo', '101' ),
				$matching_owner_id            => self::webhook_profile_entry( 'Owner secret', 'owner', 'owner', '' ),
				'wh_' . str_repeat( 'c', 24 ) => self::webhook_profile_entry( 'Other repo secret', 'repository', 'owner/other', '202' ),
				'wh_' . str_repeat( 'd', 24 ) => self::webhook_profile_entry( 'Config secret', 'repository', 'owner/repo', '101', 'config', true ),
			)
		)->webhook_profile_choices( 'gh', '101' );
		self::assertSame(
			array(
				array(
					'id'    => $matching_repo_id,
					'label' => 'Repo secret',
					'scope' => 'repository',
				),
				array(
					'id'    => $matching_owner_id,
					'label' => 'Owner secret',
					'scope' => 'owner',
				),
			),
			$choices
		);
	}

	public function test_resolve_webhook_secret_reads_a_saved_profile_above_a_lowered_limit(): void {
		$path = $this->make_temp_dir( 'ran-booster-readiness-limit-' ) . '/ran-booster-store.json';
		try {
			$raised = SecretsFileTestFactory::create( $path, array( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' => 20 ), ShippedSecretPolicyCatalog::create() );
			$ids    = array();
			foreach ( range( 1, 20 ) as $index ) {
				$ids[] = $raised->save_webhook(
					'gh',
					null,
					array(
						'label'        => 'Owner ' . $index,
						'scope'        => 'owner',
						'target'       => 'owner' . $index,
						'authority_id' => '',
						'origin'       => 'manual',
					),
					str_repeat( chr( 64 + $index ), 32 )
				);
			}

			$lowered   = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );
			$repos     = $this->package_repositories();
			$readiness = new WebhookReadiness( $repos['plugin_repo'], $repos['theme_repo'], $lowered, $this->createStub( Database::class ), static fn (): bool => true, static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh' );

			$resolved = $readiness->resolve_webhook_secret( 'gh', 'R_20', 'owner20/example', $ids[19] );
			self::assertNotNull( $resolved );
			self::assertSame( array( $ids[19], str_repeat( 'T', 32 ) ), array( $resolved['id'], $resolved['secret'] ) );
		} finally {
			InMemorySiteKeyStore::reset( $path );
		}
	}

	public function test_manage_options_only_user_keeps_read_only_readiness_without_leaking_credential_or_secret_choices(): void {
		$secret_id = 'wh_' . str_repeat( 'c', 24 );
		$readiness = $this->readiness(
			array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ) ),
			credentials: array( 'cred_file_one' => self::credential_profile( 'cred_file_one', 'Primary token' ) ),
			webhook_profiles: array( $secret_id => self::webhook_profile_entry( 'Repository secret', 'repository', 'owner/repo', '101' ) ),
			use_default_can_manage: true
		);
		self::with_globals(
			array(
				'ran_booster_test_capabilities' => self::CAPS_READ_ONLY,
				'ran_booster_repository_webhook_management_capabilities' => self::CAPS_READ_ONLY,
			),
			static function () use ( $readiness ): void {
				$projection = $readiness->evaluate( 'gh' );
				self::assertSame( WebhookReadiness::READY, $projection['site']['status'] );
				self::assertSame( WebhookReadiness::SECRET_REPOSITORY, $projection['repositories'][0]['local_secret_coverage'] );
				self::assertSame( array(), $projection['repositories'][0]['credential_ids'] );
				self::assertNull( $projection['repositories'][0]['last_verified_secret_id'] );
				self::assertNull( $projection['repositories'][0]['created_secret_id'] );
				self::assertSame( WebhookReadiness::SECRET_REPOSITORY, $readiness->repository_secret_coverage( 'gh', 'owner/repo', '101' ) );
				self::assertSame( array(), $readiness->credential_choices( 'gh' ) );
				self::assertSame( array(), $readiness->webhook_profile_choices( 'gh', '101' ) );
				$target = $readiness->target( 'gh', '101' );
				self::assertIsArray( $target );
				self::assertNull( $target['preselected_credential_id'] );

				$GLOBALS['ran_booster_test_capabilities']                          = self::CAPS_FULL;
				$GLOBALS['ran_booster_repository_webhook_management_capabilities'] = self::CAPS_FULL;
				self::assertCount( 1, $readiness->credential_choices( 'gh' ) );
				self::assertCount( 1, $readiness->webhook_profile_choices( 'gh', '101' ) );
				self::assertSame( 'cred_file_one', $readiness->target( 'gh', '101' )['preselected_credential_id'] ?? null );
			}
		);
	}

	public function test_storage_readiness_distinguishes_setup_available_not_configured_and_broken_states(): void {
		$path_not_configured = new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
		$setup_available     = SecretsStorageProvisioningResult::setup_available( self::STORE_PATH );

		self::with_globals(
			array(
				'ran_booster_package_mutation_guard_file_mods' => true,
				'ran_booster_diagnostic_policy_allowed' => true,
				'ran_booster_test_capabilities'         => self::CAPS_FULL,
			),
			function () use ( $path_not_configured, $setup_available ): void {
				// State 1 without constant credentials: ready for onboarding, empty choices.
				$no_creds = $this->readiness( array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', '' ) ), storage_failure: $path_not_configured, provisioning_status: $setup_available );
				self::assert_site_projection( $no_creds->evaluate( 'gh' ), WebhookReadiness::READY, array(), WebhookReadiness::STORAGE_SETUP_AVAILABLE, WebhookReadiness::SECRET_NONE, true );
				self::assertSame( array(), $no_creds->credential_choices( 'gh' ) );
				self::assertSame( array(), $no_creds->webhook_profile_choices( 'gh', '101' ) );

				// State 1 with constant credential: exposes constant profile when authorized, hides when unauthorized.
				$with_constant = $this->readiness(
					array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
					credentials: array( SecretsFile::CONSTANT_PROFILE => self::credential_profile( SecretsFile::CONSTANT_PROFILE, 'Config token', 'constant', true ) ),
					storage_failure: $path_not_configured,
					provisioning_status: $setup_available
				);
				self::assertSame( array( SecretsFile::CONSTANT_PROFILE ), array_column( $with_constant->credential_choices( 'gh' ), 'id' ) );
				self::assertTrue( $with_constant->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
				self::assertSame( SecretsFile::CONSTANT_PROFILE, $with_constant->target( 'gh', '101' )['preselected_credential_id'] ?? null );

				$GLOBALS['ran_booster_test_capabilities'] = self::CAPS_READ_ONLY;
				self::assertSame( array(), $with_constant->credential_choices( 'gh' ) );
				$GLOBALS['ran_booster_test_capabilities'] = self::CAPS_FULL;

				// State 2a: manual-only host layout blocks as not_configured.
				$custom_host = $this->readiness(
					array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', '' ) ),
					storage_failure: $path_not_configured,
					provisioning_status: SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual required.' )
				);
				self::assert_site_projection( $custom_host->evaluate( 'gh' ), WebhookReadiness::BLOCKED, array( 'secrets_storage_not_configured' ), WebhookReadiness::STORAGE_NOT_CONFIGURED, WebhookReadiness::SECRET_NONE, false );
				self::assertNull( $custom_host->target( 'gh', '101' ) );
				self::assertSame( array(), $custom_host->credential_choices( 'gh' ) );

				// State 2b: file mods disabled blocks even when auto-provisioning is available.
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
				$GLOBALS['ran_booster_diagnostic_policy_allowed']        = false;
				$file_mods_blocked                                       = $this->readiness( array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', '' ) ), storage_failure: $path_not_configured, provisioning_status: $setup_available );
				self::assert_site_projection( $file_mods_blocked->evaluate( 'gh' ), WebhookReadiness::BLOCKED, array( 'secrets_storage_not_configured' ), WebhookReadiness::STORAGE_NOT_CONFIGURED, WebhookReadiness::SECRET_NONE );
				self::assertNull( $file_mods_blocked->target( 'gh', '101' ) );
			}
		);

		// State 3: configured-but-broken reasons and orphaned site key stay unavailable.
		foreach ( array(
			SecretsStorageUnavailable::REASON_KEY_MISSING,
			SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED,
			SecretsStorageUnavailable::REASON_FILE_UNUSABLE,
			SecretsStorageUnavailable::REASON_GENERIC,
		) as $reason ) {
			$broken = $this->readiness(
				array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', '' ) ),
				storage_failure: new SecretsStorageUnavailable( 'Storage broken.', $reason ),
				provisioning_status: $setup_available
			);
			self::assert_site_projection( $broken->evaluate( 'gh' ), WebhookReadiness::BLOCKED, array( 'secrets_storage_unavailable' ), WebhookReadiness::STORAGE_UNAVAILABLE, WebhookReadiness::SECRET_UNKNOWN, message: $reason );
		}

		$orphaned_key = $this->readiness(
			array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', '' ) ),
			storage_failure: $path_not_configured,
			provisioning_status: $setup_available,
			webhook_profiles_throw: true
		);
		self::assert_site_projection( $orphaned_key->evaluate( 'gh' ), WebhookReadiness::BLOCKED, array( 'secrets_storage_unavailable' ), WebhookReadiness::STORAGE_UNAVAILABLE, WebhookReadiness::SECRET_UNKNOWN );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_relative_configured_secrets_dir_with_no_key_stays_state_three_unavailable(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'relative/secrets-dir' );
		$key_scope = sys_get_temp_dir() . '/ran-booster-relative-dir-' . bin2hex( random_bytes( 8 ) );
		try {
			$repos     = $this->package_repositories( array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', '' ) ) );
			$readiness = new WebhookReadiness(
				$repos['plugin_repo'],
				$repos['theme_repo'],
				new SecretsFile( null, array(), null, new InMemorySiteKeyStore( $key_scope ) ),
				$this->createStub( Database::class ),
				static fn (): bool => true,
				static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
			);

			foreach ( array(
				'file_mods_allowed'  => true,
				'file_mods_disabled' => false,
			) as $state => $file_mods_allowed ) {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;
				$GLOBALS['ran_booster_diagnostic_policy_allowed']        = $file_mods_allowed;
				self::assert_site_projection( $readiness->evaluate( 'gh' ), WebhookReadiness::BLOCKED, array( 'secrets_storage_unavailable' ), WebhookReadiness::STORAGE_UNAVAILABLE, WebhookReadiness::SECRET_UNKNOWN, message: $state );
			}
		} finally {
			InMemorySiteKeyStore::reset( $key_scope );
		}
	}

	public function test_constant_backed_credential_remains_eligible_when_storage_is_ready(): void {
		$credentials = array(
			SecretsFile::CONSTANT_PROFILE => self::credential_profile( SecretsFile::CONSTANT_PROFILE, 'Config token', 'constant', true ),
			'cred_file_one'               => self::credential_profile( 'cred_file_one', 'Saved token' ),
			'cred_config'                 => self::credential_profile( 'cred_config', 'Non-constant immutable token', 'constant', true ),
		);
		self::with_globals(
			array( 'ran_booster_test_capabilities' => self::CAPS_FULL ),
			function () use ( $credentials ): void {
				$ready = $this->readiness( array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ), credentials: $credentials );
				self::assertSame( WebhookReadiness::STORAGE_READY, $ready->storage_state( 'gh' ) );
				self::assertSame( array( SecretsFile::CONSTANT_PROFILE, 'cred_file_one' ), array_column( $ready->credential_choices( 'gh' ), 'id' ) );
				self::assertTrue( $ready->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
				self::assertTrue( $ready->credential_profile_available( 'gh', 'cred_file_one' ) );
				self::assertFalse( $ready->credential_profile_available( 'gh', 'cred_config' ) );
				$target = $ready->target( 'gh', '101' );
				self::assertIsArray( $target );
				self::assertNull( $target['preselected_credential_id'] );

				$constant_only = $this->readiness(
					array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
					credentials: array(
						SecretsFile::CONSTANT_PROFILE => $credentials[ SecretsFile::CONSTANT_PROFILE ],
						'cred_config'                 => $credentials['cred_config'],
					)
				)->target( 'gh', '101' );
				self::assertSame( SecretsFile::CONSTANT_PROFILE, $constant_only['preselected_credential_id'] ?? null );

				$GLOBALS['ran_booster_test_capabilities'] = self::CAPS_READ_ONLY;
				self::assertSame( array(), $ready->credential_choices( 'gh' ) );
				$target = $ready->target( 'gh', '101' );
				self::assertIsArray( $target );
				self::assertNull( $target['preselected_credential_id'] );

				$GLOBALS['ran_booster_test_capabilities'] = self::CAPS_FULL;
				foreach ( array(
					array( new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED ), SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' ) ),
					array( new SecretsStorageUnavailable( 'Key missing.', SecretsStorageUnavailable::REASON_KEY_MISSING ), null ),
				) as [$failure, $provisioning] ) {
					$blocked = $this->readiness(
						array( $this->package_stub( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
						credentials: $credentials,
						storage_failure: $failure,
						provisioning_status: $provisioning
					);
					self::assertFalse( $blocked->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
					self::assertSame( array(), $blocked->credential_choices( 'gh' ) );
				}
			}
		);
	}

	/**
	 * @param list<Package>                       $plugins
	 * @param list<Package>                       $themes
	 * @param array<string, CredentialProfile>    $credentials
	 * @param array<string, array<string, mixed>> $webhook_profiles
	 */
	private function readiness(
		array $plugins = array(),
		array $themes = array(),
		array $credentials = array(),
		array $webhook_profiles = array(),
		string $callback_url = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
		bool $use_default_can_manage = false,
		?SecretsStorageUnavailable $storage_failure = null,
		?SecretsStorageProvisioningResult $provisioning_status = null,
		bool $webhook_profiles_throw = false
	): WebhookReadiness {
		$repos   = $this->package_repositories( $plugins, $themes );
		$secrets = $this->secrets_file_stub( $credentials, $webhook_profiles, $storage_failure, $webhook_profiles_throw );

		return new WebhookReadiness(
			$repos['plugin_repo'],
			$repos['theme_repo'],
			$secrets,
			$this->createStub( Database::class ),
			$use_default_can_manage ? null : static fn (): bool => true,
			static fn (): string => $callback_url,
			secrets_storage: $this->provisioner_stub( $provisioning_status )
		);
	}

	/**
	 * @param array{site: array{status: string, reason_codes: list<string>, callback_url: string, storage_state?: string}, repositories: list<array<string, mixed>>} $projection
	 * @param list<string>                                                                                                                                           $reasons
	 */
	private static function assert_site_projection(
		array $projection,
		string $status,
		array $reasons,
		string $storage_state,
		string $coverage,
		?bool $eligible = null,
		string $message = ''
	): void {
		self::assertSame( array( $status, $reasons, $storage_state, $coverage ), array( $projection['site']['status'], $projection['site']['reason_codes'], $projection['site']['storage_state'] ?? null, $projection['repositories'][0]['local_secret_coverage'] ), $message );
		if ( null !== $eligible ) {
			self::assertSame( $eligible, $projection['repositories'][0]['eligible'], $message );
		}
	}

	/** @return array{id: string, label: string, scope: string, target: string, authority_id: string, origin: string, source: string, immutable: bool, configured: bool, editable: bool, retired: bool} */
	private static function applicable_profile_fixture(
		string $id,
		string $label,
		string $scope,
		string $target,
		string $authority_id = '',
		string $origin = 'manual'
	): array {
		return array(
			'id'           => $id,
			'label'        => $label,
			'scope'        => $scope,
			'target'       => $target,
			'authority_id' => $authority_id,
			'origin'       => $origin,
			'source'       => 'file',
			'immutable'    => false,
			'configured'   => true,
			'editable'     => true,
			'retired'      => false,
		);
	}
}
