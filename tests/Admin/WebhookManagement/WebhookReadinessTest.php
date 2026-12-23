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
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

final class WebhookReadinessTest extends TestCase {
	#[DataProvider( 'accepted_callback_urls' )]
	public function test_is_structurally_public_https_accepts_pretty_plain_and_non_default_port_urls( string $url, string $provider ): void {
		$readiness = $this->readiness();

		self::assertTrue( $readiness->is_structurally_public_https( $url, $provider ), $url );
	}

	/** @return array<string, array{string, string}> */
	public static function accepted_callback_urls(): array {
		return array(
			'pretty permalink'                 => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'plain permalink raw slashes'      => array( 'https://example.com/?rest_route=/ran-booster/v1/webhooks/gh', 'gh' ),
			'plain permalink encoded slashes'  => array( 'https://example.com/?rest_route=%2Fran-booster%2Fv1%2Fwebhooks%2Fgh', 'gh' ),
			'plain permalink on index.php'     => array( 'https://example.com/index.php?rest_route=%2Fran-booster%2Fv1%2Fwebhooks%2Fgh', 'gh' ),
			'plain permalink on subdirectory'  => array( 'https://example.com/subsite/?rest_route=/ran-booster/v1/webhooks/bb', 'bb' ),
			'explicit non-default port pretty' => array( 'https://example.com:8443/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'explicit non-default port plain'  => array( 'https://example.com:8443/?rest_route=/ran-booster/v1/webhooks/gh', 'gh' ),
			'public ipv4 address'              => array( 'https://203.0.113.10/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
		);
	}

	#[DataProvider( 'rejected_callback_urls' )]
	public function test_is_structurally_public_https_rejects_non_public_or_hostile_urls( string $url, string $provider ): void {
		$readiness = $this->readiness();

		self::assertFalse( $readiness->is_structurally_public_https( $url, $provider ), $url );
	}

	/** @return array<string, array{string, string}> */
	public static function rejected_callback_urls(): array {
		return array(
			'plain http'                  => array( 'http://example.com/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'localhost'                   => array( 'https://localhost/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'localhost trailing dot'      => array( 'https://localhost./wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'dot local'                   => array( 'https://site.local/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'dot test'                    => array( 'https://site.test/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'dot localhost'               => array( 'https://app.localhost/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'dot internal'                => array( 'https://service.internal/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'dot invalid'                 => array( 'https://site.invalid/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'loopback ipv4'               => array( 'https://127.0.0.1/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'unspecified ipv4'            => array( 'https://0.0.0.0/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'cgnat ipv4'                  => array( 'https://100.64.0.1/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'private ipv4'                => array( 'https://192.168.1.50/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'loopback ipv6'               => array( 'https://[::1]/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'ipv4-mapped loopback ipv6'   => array( 'https://[::ffff:127.0.0.1]/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'userinfo'                    => array( 'https://user:pass@example.com/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
			'fragment'                    => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh#frag', 'gh' ),
			'arbitrary query'             => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh?foo=bar', 'gh' ),
			'extra param with rest_route' => array( 'https://example.com/?rest_route=/ran-booster/v1/webhooks/gh&extra=1', 'gh' ),
			'wrong provider in query'     => array( 'https://example.com/?rest_route=/ran-booster/v1/webhooks/bb', 'gh' ),
			'wrong route in query'        => array( 'https://example.com/?rest_route=/wp/v2/posts', 'gh' ),
			'array rest_route'            => array( 'https://example.com/?rest_route[]=/ran-booster/v1/webhooks/gh', 'gh' ),
			'port zero'                   => array( 'https://example.com:0/wp-json/ran-booster/v1/webhooks/gh', 'gh' ),
		);
	}

	public function test_target_preselects_credential_only_when_provider_has_one_eligible_matching_credential(): void {
		$single_eligible = array(
			'cred_file_one' => array(
				'label'     => 'Primary token',
				'kind'      => 'fine_grained',
				'source'    => 'file',
				'immutable' => false,
			),
			'cred_config'   => array(
				'label'     => 'Config token',
				'kind'      => 'fine_grained',
				'source'    => 'config',
				'immutable' => true,
			),
		);
		$multi_eligible  = $single_eligible + array(
			'cred_file_two' => array(
				'label'     => 'Webhooks token',
				'kind'      => 'fine_grained',
				'source'    => 'file',
				'immutable' => false,
			),
		);

		// Multiple eligible credentials on provider -> never preselect the package's download credential (#2122).
		$multi_single_pkg = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ) ),
			array(),
			$multi_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $multi_single_pkg );
		self::assertNull( $multi_single_pkg['preselected_credential_id'] );

		$multi_shared_pkg = $this->readiness(
			array(
				$this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ),
				$this->branch_package( 'owner/two.php', 'owner/repo', '101', 'cred_file_one' ),
			),
			array(),
			$multi_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $multi_shared_pkg );
		self::assertNull( $multi_shared_pkg['preselected_credential_id'] );

		$multi_release_only = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one', PackageSource::RELEASE_ASSET ) ),
			array(),
			$multi_eligible
		)->target( 'gh', '101', true );
		self::assertIsArray( $multi_release_only );
		self::assertNull( $multi_release_only['preselected_credential_id'] );

		// Single eligible stored mutable credential matching package(s) -> preselected.
		$single = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ) ),
			array(),
			$single_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $single );
		self::assertSame( 'cred_file_one', $single['preselected_credential_id'] );

		$shared = $this->readiness(
			array(
				$this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ),
				$this->branch_package( 'owner/two.php', 'owner/repo', '101', 'cred_file_one' ),
			),
			array(),
			$single_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $shared );
		self::assertSame( 'cred_file_one', $shared['preselected_credential_id'] );

		// Public repository (no package credential) -> null even with one eligible provider credential.
		$public = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) ),
			array(),
			$single_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $public );
		self::assertNull( $public['preselected_credential_id'] );

		// Two packages referencing different credentials -> null.
		$conflict = $this->readiness(
			array(
				$this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ),
				$this->branch_package( 'owner/two.php', 'owner/repo', '101', 'cred_file_two' ),
			),
			array(),
			$multi_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $conflict );
		self::assertNull( $conflict['preselected_credential_id'] );

		// wp-config / immutable credential -> null.
		$config = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_config' ) ),
			array(),
			$single_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $config );
		self::assertNull( $config['preselected_credential_id'] );

		// Deleted / missing credential -> null.
		$missing = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_deleted' ) ),
			array(),
			$single_eligible
		)->target( 'gh', '101' );
		self::assertIsArray( $missing );
		self::assertNull( $missing['preselected_credential_id'] );

		// Zero eligible credentials on provider -> null.
		$zero_empty = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ) ),
			array(),
			array()
		)->target( 'gh', '101' );
		self::assertIsArray( $zero_empty );
		self::assertNull( $zero_empty['preselected_credential_id'] );

		$zero_ineligible = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_config' ) ),
			array(),
			array( 'cred_config' => $single_eligible['cred_config'] )
		)->target( 'gh', '101' );
		self::assertIsArray( $zero_ineligible );
		self::assertNull( $zero_ineligible['preselected_credential_id'] );
	}

	public function test_evaluate_reports_site_and_repository_readiness_with_plain_permalink_callback(): void {
		$readiness  = $this->readiness(
			array(
				$this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ),
				$this->branch_package( 'owner/noid.php', 'owner/no-id', '', '' ),
			),
			array(),
			array(),
			array(),
			'https://example.com/?rest_route=/ran-booster/v1/webhooks/gh'
		);
		$projection = $readiness->evaluate( 'gh' );

		self::assertSame( WebhookReadiness::READY, $projection['site']['status'] );
		self::assertSame( array(), $projection['site']['reason_codes'] );
		self::assertCount( 2, $projection['repositories'] );
		self::assertTrue( $projection['repositories'][1]['eligible'] );
		self::assertFalse( $projection['repositories'][0]['eligible'] );
		self::assertSame( array( 'repository_identity_unavailable' ), $projection['repositories'][0]['reason_codes'] );
	}

	public function test_owner_secrets_cover_every_branch_repository_under_the_owner(): void {
		$owner        = array(
			'scope'      => 'owner',
			'target'     => 'Owner',
			'configured' => true,
		);
		$repository   = array(
			'scope'        => 'repository',
			'target'       => 'owner/beta',
			'authority_id' => '102',
			'configured'   => true,
		);
		$by_locator   = array(
			'scope'        => 'repository',
			'target'       => 'OWNER/no-id',
			'authority_id' => '999',
			'configured'   => true,
		);
		$readiness    = $this->readiness(
			array(
				$this->branch_package( 'owner/zeta.php', 'owner/zeta', '106', '' ),
				$this->branch_package( 'owner/alpha.php', 'owner/alpha', '101', '' ),
				$this->branch_package( 'owner/alpha-two.php', 'owner/alpha', '101', '' ),
				$this->branch_package( 'owner/beta.php', 'owner/beta', '102', '' ),
				$this->branch_package( 'owner/gamma.php', 'owner/gamma', '103', '', PackageSource::RELEASE_ASSET ),
				$this->branch_package( 'owner/no-id.php', 'owner/no-id', '', '' ),
				$this->branch_package( 'owner/split-one.php', 'owner/split', '107', '' ),
				$this->branch_package( 'owner/split-two.php', 'owner/split', '108', '' ),
				$this->branch_package( 'other/delta.php', 'other/delta', '201', '' ),
			),
			array(),
			array(),
			array(
				'wh_owner' => $owner,
				'wh_beta'  => $repository,
			)
		);
		$repositories = $readiness->evaluate( 'gh' )['repositories'];
		$covered      = static fn ( array $profile ): array => array_map(
			static fn ( array $entry ): string => $entry['repository'] . '=' . ( $entry['repository_id'] ?? 'none' ),
			WebhookReadiness::covered_repositories( $repositories, $profile )
		);

		// Intake accepts the owner signature even where a repository secret exists, so owner/beta stays listed.
		self::assertSame( array( 'owner/alpha=101', 'owner/beta=102', 'owner/no-id=none', 'owner/split=none', 'owner/zeta=106' ), $covered( $owner ) );
		self::assertSame( array( 'owner/beta=102' ), $covered( $repository ) );
		self::assertSame( array( 'owner/no-id=none' ), $covered( $by_locator ) );
		self::assertSame( array(), $covered( array( 'configured' => false ) + $owner ) );
	}

	public function test_provider_ids_compare_as_exact_strings(): void {
		$readiness  = $this->readiness(
			array(
				$this->branch_package( 'owner/padded.php', ' /Owner/Repo/ ', '01', '' ),
				$this->branch_package( 'owner/plain.php', 'owner/repo', '1', '' ),
			)
		);
		$projection = $readiness->evaluate( 'gh' )['repositories'];

		self::assertCount( 1, $projection );
		self::assertNull( $projection[0]['repository_id'] );
		self::assertSame( array( 'repository_identity_conflict' ), $projection[0]['reason_codes'] );
		self::assertNull( $readiness->target( 'gh', '01' ) );
		self::assertNull( $readiness->target( 'gh', '1' ) );
	}

	public function test_identity_conflicts_pair_each_package_with_the_packages_it_disagrees_with(): void {
		$packages = array(
			'two-ids-a'  => $this->branch_package( 'a.php', ' /Owner/Split/ ', '01', '' ),
			'two-ids-b'  => $this->branch_package( 'b.php', 'owner/split', '1', '', PackageSource::RELEASE_ASSET ),
			'renamed-a'  => $this->branch_package( 'c.php', 'owner/old-name', '7', '' ),
			'renamed-b'  => $this->branch_package( 'd.php', 'owner/new-name', '7', '' ),
			'agreeing-a' => $this->branch_package( 'e.php', 'owner/fine', '9', '' ),
			'agreeing-b' => $this->branch_package( 'f.php', 'OWNER/fine/', '9', '' ),
			'no-id'      => $this->branch_package( 'g.php', 'owner/split', '', '' ),
		);

		self::assertSame(
			array(
				'two-ids-a' => array( 'two-ids-b' ),
				'two-ids-b' => array( 'two-ids-a' ),
				'renamed-a' => array( 'renamed-b' ),
				'renamed-b' => array( 'renamed-a' ),
			),
			WebhookReadiness::identity_conflicts( $packages )
		);
	}

	public function test_a_published_release_package_takes_part_in_the_identity_check(): void {
		$conflict  = $this->readiness(
			array(
				$this->branch_package( 'owner/branch.php', '/Owner/Repo/', '101', '' ),
				$this->branch_package( 'owner/release.php', 'owner/repo', '202', '', PackageSource::RELEASE_ASSET ),
			)
		);
		$reused_id = $this->readiness(
			array(
				$this->branch_package( 'owner/branch.php', '/Owner/Repo/', '101', '' ),
				$this->branch_package( 'owner/release.php', 'owner/other', '101', '', PackageSource::RELEASE_ASSET ),
			)
		);
		$agreed    = $this->readiness(
			array(
				$this->branch_package( 'owner/branch.php', '/Owner/Repo/', '101', '' ),
				$this->branch_package( 'owner/release.php', 'owner/repo', '101', '', PackageSource::RELEASE_ASSET ),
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

	public function test_package_order_does_not_change_the_repository_or_its_owner_secret(): void {
		$profile_id = 'wh_' . str_repeat( 'b', 24 );
		$profiles   = array(
			$profile_id => array(
				'label'      => 'Owner secret',
				'scope'      => 'owner',
				'target'     => 'Owner',
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			),
		);
		$padded     = $this->branch_package( 'owner/padded.php', ' /Owner/Repo/ ', '101', '' );
		$plain      = $this->branch_package( 'owner/plain.php', 'owner/repo', '101', '' );
		$results    = array();
		foreach ( array( array( $padded, $plain ), array( $plain, $padded ), array( $padded ) ) as $packages ) {
			$locator      = 1 === count( $packages ) ? ' /Owner/Repo/ ' : 'owner/repo';
			$readiness    = $this->readiness( $packages, array(), array(), $profiles );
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
			$results[] = array(
				'repositories' => $repositories,
				'choices'      => $choices,
				'covered'      => $covered,
			);
		}

		self::assertSame( $results[0], $results[1] );
	}

	public function test_a_slash_only_locator_never_matches_a_blank_profile_target(): void {
		$profiles = array();
		foreach ( array( '', '/', ' / ' ) as $index => $target ) {
			$profiles[ 'wh_' . str_repeat( (string) $index, 24 ) ] = array(
				'label'      => 'Blank owner ' . $index,
				'scope'      => 'owner',
				'target'     => $target,
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			);
		}
		$profiles[ 'wh_' . str_repeat( 'f', 24 ) ] = array(
			'label'        => 'Blank repository',
			'scope'        => 'repository',
			'target'       => '',
			'authority_id' => '301',
			'source'       => 'file',
			'immutable'    => false,
			'configured'   => true,
		);

		$readiness    = $this->readiness( array( $this->branch_package( 'owner/slash.php', '/', '301', '' ) ), array(), array(), $profiles );
		$repositories = $readiness->evaluate( 'gh' )['repositories'];

		self::assertSame( WebhookReadiness::SECRET_NONE, $repositories[0]['local_secret_coverage'] );
		self::assertSame( array(), $readiness->webhook_profile_choices( 'gh', '301' ) );
		foreach ( $profiles as $profile ) {
			self::assertSame( array(), WebhookReadiness::covered_repositories( $repositories, $profile ) );
		}
	}

	public function test_applicable_webhook_profiles_enforces_authority_id_manual_only_replace_and_scope_ranking(): void {
		$owner_profile         = array(
			'id'           => 'wh_owner_1',
			'label'        => 'Workspace secret',
			'scope'        => 'owner',
			'target'       => 'Owner',
			'authority_id' => '',
			'origin'       => 'manual',
			'source'       => 'file',
			'immutable'    => false,
			'configured'   => true,
			'editable'     => true,
			'retired'      => false,
		);
		$global_profile        = array(
			'id'           => 'wh_global_1',
			'label'        => 'Invented global secret',
			'scope'        => 'global',
			'target'       => '',
			'authority_id' => '',
			'origin'       => 'manual',
			'source'       => 'file',
			'immutable'    => false,
			'configured'   => true,
			'editable'     => true,
			'retired'      => false,
		);
		$stale_repo_profile    = array(
			'id'           => 'wh_stale_repo',
			'label'        => 'Recreated repo old secret',
			'scope'        => 'repository',
			'target'       => 'owner/repo',
			'authority_id' => '999',
			'origin'       => 'manual',
			'source'       => 'file',
			'immutable'    => false,
			'configured'   => true,
			'editable'     => true,
			'retired'      => false,
		);
		$assisted_repo_profile = array(
			'id'           => 'wh_assisted_1',
			'label'        => 'Booster secret',
			'scope'        => 'repository',
			'target'       => 'owner/repo',
			'authority_id' => '101',
			'origin'       => 'assisted',
			'source'       => 'file',
			'immutable'    => false,
			'configured'   => true,
			'editable'     => true,
			'retired'      => false,
		);
		$manual_repo_profile   = array(
			'id'           => 'wh_manual_1',
			'label'        => 'Manual repo secret',
			'scope'        => 'repository',
			'target'       => 'Owner/Repo',
			'authority_id' => '101',
			'origin'       => 'manual',
			'source'       => 'file',
			'immutable'    => false,
			'configured'   => true,
			'editable'     => true,
			'retired'      => false,
		);

		$scope_labels = array(
			'repository' => 'Repository',
			'owner'      => 'Workspace',
		);

		// 1. Conflicting authority_id at the same locator and non-canonical "global" scope are rejected.
		$rejected = WebhookReadiness::applicable_webhook_profiles(
			'101',
			'owner/repo',
			array( $stale_repo_profile, $global_profile ),
			$scope_labels
		);
		self::assertSame( array(), $rejected['profiles'] );
		self::assertNull( $rejected['replaceable_repository_profile'] );

		// 2. Booster-created (assisted) repository secret is listed & ranked ahead of owner secret, but never replaceable.
		$assisted_only = WebhookReadiness::applicable_webhook_profiles(
			'101',
			'owner/repo',
			array( $owner_profile, $assisted_repo_profile, $stale_repo_profile, $global_profile ),
			$scope_labels
		);
		self::assertSame(
			array( 'wh_assisted_1', 'wh_owner_1' ),
			array_column( $assisted_only['profiles'], 'id' )
		);
		self::assertSame( array( 'Repository', 'Workspace' ), array_column( $assisted_only['profiles'], 'scope_label' ) );
		self::assertNull( $assisted_only['replaceable_repository_profile'] );

		// 3. Manual repository secret is replaceable and preserves its stored target casing verbatim.
		$with_manual = WebhookReadiness::applicable_webhook_profiles(
			'101',
			'owner/repo',
			array( $owner_profile, $assisted_repo_profile, $manual_repo_profile ),
			$scope_labels
		);
		self::assertSame(
			array( 'wh_assisted_1', 'wh_manual_1', 'wh_owner_1' ),
			array_column( $with_manual['profiles'], 'id' )
		);
		self::assertSame(
			array(
				'id'     => 'wh_manual_1',
				'label'  => 'Manual repo secret',
				'target' => 'Owner/Repo',
			),
			$with_manual['replaceable_repository_profile']
		);
	}

	public function test_webhook_profile_choices_filters_to_mutable_file_profiles_applicable_to_repository(): void {
		$matching_repo_id  = 'wh_' . str_repeat( 'a', 24 );
		$matching_owner_id = 'wh_' . str_repeat( 'b', 24 );
		$other_repo_id     = 'wh_' . str_repeat( 'c', 24 );
		$config_id         = 'wh_' . str_repeat( 'd', 24 );
		$readiness         = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(),
			array(),
			array(
				$matching_repo_id  => array(
					'label'        => 'Repo secret',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
				$matching_owner_id => array(
					'label'        => 'Owner secret',
					'scope'        => 'owner',
					'target'       => 'owner',
					'authority_id' => '',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
				$other_repo_id     => array(
					'label'        => 'Other repo secret',
					'scope'        => 'repository',
					'target'       => 'owner/other',
					'authority_id' => '202',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
				$config_id         => array(
					'label'        => 'Config secret',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'source'       => 'config',
					'immutable'    => true,
					'configured'   => true,
				),
			)
		);

		$choices = $readiness->webhook_profile_choices( 'gh', '101' );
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
		$directory = sys_get_temp_dir() . '/ran-booster-readiness-limit-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory used by the encrypted sidecar fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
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

			// The constant is removed: the limit falls back to 16 with 20 profiles saved.
			$lowered   = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );
			$readiness = new WebhookReadiness(
				$this->createMock( PluginRepository::class ),
				$this->createMock( ThemeRepository::class ),
				$lowered,
				$this->createMock( Database::class ),
				static fn (): bool => true,
				static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
			);

			$resolved = $readiness->resolve_webhook_secret( 'gh', 'R_20', 'owner20/example', $ids[19] );

			self::assertNotNull( $resolved, 'Management upserts still resolve an existing profile above a lowered limit.' );
			self::assertSame( $ids[19], $resolved['id'] );
			self::assertSame( str_repeat( 'T', 32 ), $resolved['secret'] );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
					unlink( $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
			rmdir( $directory );
		}
	}

	public function test_manage_options_only_user_keeps_read_only_readiness_without_leaking_credential_or_secret_choices(): void {
		$secret_id = 'wh_' . str_repeat( 'c', 24 );
		$readiness = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_file_one' ) ),
			array(),
			array(
				'cred_file_one' => array(
					'id'        => 'cred_file_one',
					'label'     => 'Primary token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			),
			array(
				$secret_id => array(
					'label'        => 'Repository secret',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			),
			use_default_can_manage: true
		);

		$previous_caps         = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$previous_webhook_caps = $GLOBALS['ran_booster_repository_webhook_management_capabilities'] ?? null;
		try {
			$GLOBALS['ran_booster_test_capabilities']                          = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			$GLOBALS['ran_booster_repository_webhook_management_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);

			$projection = $readiness->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::READY, $projection['site']['status'] );
			self::assertCount( 1, $projection['repositories'] );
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

			$GLOBALS['ran_booster_test_capabilities']                          = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);
			$GLOBALS['ran_booster_repository_webhook_management_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);
			self::assertCount( 1, $readiness->credential_choices( 'gh' ) );
			self::assertCount( 1, $readiness->webhook_profile_choices( 'gh', '101' ) );
			$authorized_target = $readiness->target( 'gh', '101' );
			self::assertIsArray( $authorized_target );
			self::assertSame( 'cred_file_one', $authorized_target['preselected_credential_id'] );
		} finally {
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
			if ( null === $previous_webhook_caps ) {
				unset( $GLOBALS['ran_booster_repository_webhook_management_capabilities'] );
			} else {
				$GLOBALS['ran_booster_repository_webhook_management_capabilities'] = $previous_webhook_caps;
			}
		}
	}

	public function test_fresh_storage_with_auto_provisioning_available_is_ready_and_only_exposes_constant_credentials(): void {
		$path_not_configured = new SecretsStorageUnavailable(
			'The encrypted Booster secrets path is not configured.',
			SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED
		);
		$setup_available     = SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' );

		$previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		$previous_caps      = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
			$GLOBALS['ran_booster_test_capabilities']                = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);

			// State 1 without constant credentials: site is ready for onboarding, no credential choices yet.
			$no_creds   = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) ),
				storage_failure: $path_not_configured,
				provisioning_status: $setup_available
			);
			$projection = $no_creds->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::READY, $projection['site']['status'] );
			self::assertSame( array(), $projection['site']['reason_codes'] );
			self::assertSame( WebhookReadiness::STORAGE_SETUP_AVAILABLE, $projection['site']['storage_state'] ?? null );
			self::assertCount( 1, $projection['repositories'] );
			self::assertTrue( $projection['repositories'][0]['eligible'] );
			self::assertSame( WebhookReadiness::SECRET_NONE, $projection['repositories'][0]['local_secret_coverage'] );
			self::assertSame( array(), $no_creds->credential_choices( 'gh' ) );
			self::assertSame( array(), $no_creds->webhook_profile_choices( 'gh', '101' ) );

			// State 1 with constant-backed credential: exposes constant profile for Set up.
			$with_constant = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: array(
					SecretsFile::CONSTANT_PROFILE => array(
						'id'        => SecretsFile::CONSTANT_PROFILE,
						'label'     => 'Config token',
						'kind'      => 'fine_grained',
						'source'    => 'constant',
						'immutable' => true,
					),
				),
				storage_failure: $path_not_configured,
				provisioning_status: $setup_available
			);
			$choices       = $with_constant->credential_choices( 'gh' );
			self::assertCount( 1, $choices );
			self::assertSame( SecretsFile::CONSTANT_PROFILE, $choices[0]['id'] );
			self::assertTrue( $with_constant->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
			$target = $with_constant->target( 'gh', '101' );
			self::assertIsArray( $target );
			self::assertSame( SecretsFile::CONSTANT_PROFILE, $target['preselected_credential_id'] );

			// Without CredentialAuthority::held(), constant credentials are still hidden.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			self::assertSame( array(), $with_constant->credential_choices( 'gh' ) );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
	}

	public function test_fresh_storage_without_auto_provisioning_or_with_file_mods_disabled_blocks_as_not_configured(): void {
		$path_not_configured = new SecretsStorageUnavailable(
			'The encrypted Booster secrets path is not configured.',
			SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED
		);

		$previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		try {
			// State 2a: custom/container layout where automatic provisioning is unavailable.
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;

			$custom_host       = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) ),
				storage_failure: $path_not_configured,
				provisioning_status: SecretsStorageProvisioningResult::manual_required(
					'location_unavailable',
					'Booster could not determine a safe private storage location.'
				)
			);
			$custom_projection = $custom_host->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::BLOCKED, $custom_projection['site']['status'] );
			self::assertSame( array( 'secrets_storage_not_configured' ), $custom_projection['site']['reason_codes'] );
			self::assertSame( WebhookReadiness::STORAGE_NOT_CONFIGURED, $custom_projection['site']['storage_state'] ?? null );
			self::assertFalse( $custom_projection['repositories'][0]['eligible'] );
			self::assertSame( WebhookReadiness::SECRET_NONE, $custom_projection['repositories'][0]['local_secret_coverage'] );
			self::assertNull( $custom_host->target( 'gh', '101' ) );
			self::assertSame( array(), $custom_host->credential_choices( 'gh' ) );

			// State 2b: file mods disabled blocks even when host layout supports automatic provisioning.
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = false;

			$file_mods_blocked    = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) ),
				storage_failure: $path_not_configured,
				provisioning_status: SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' )
			);
			$file_mods_projection = $file_mods_blocked->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::BLOCKED, $file_mods_projection['site']['status'] );
			self::assertSame( array( 'secrets_storage_not_configured' ), $file_mods_projection['site']['reason_codes'] );
			self::assertSame( WebhookReadiness::STORAGE_NOT_CONFIGURED, $file_mods_projection['site']['storage_state'] ?? null );
			self::assertNull( $file_mods_blocked->target( 'gh', '101' ) );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
		}
	}

	public function test_configured_but_broken_or_orphaned_key_storage_blocks_as_unavailable(): void {
		$reasons = array(
			SecretsStorageUnavailable::REASON_KEY_MISSING,
			SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED,
			SecretsStorageUnavailable::REASON_FILE_UNUSABLE,
			SecretsStorageUnavailable::REASON_GENERIC,
		);
		foreach ( $reasons as $reason ) {
			$readiness  = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) ),
				storage_failure: new SecretsStorageUnavailable( 'Storage broken.', $reason ),
				provisioning_status: SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' )
			);
			$projection = $readiness->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::BLOCKED, $projection['site']['status'], $reason );
			self::assertSame( array( 'secrets_storage_unavailable' ), $projection['site']['reason_codes'], $reason );
			self::assertSame( WebhookReadiness::STORAGE_UNAVAILABLE, $projection['site']['storage_state'] ?? null, $reason );
			self::assertSame( WebhookReadiness::SECRET_UNKNOWN, $projection['repositories'][0]['local_secret_coverage'], $reason );
		}

		// Unconfigured path paired with an orphaned database key (webhook_profiles throws) stays unavailable.
		$orphaned_key = $this->readiness(
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) ),
			storage_failure: new SecretsStorageUnavailable(
				'The encrypted Booster secrets path is not configured.',
				SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED
			),
			provisioning_status: SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' ),
			webhook_profiles_throw: true
		);
		$orphaned     = $orphaned_key->evaluate( 'gh' );
		self::assertSame( WebhookReadiness::BLOCKED, $orphaned['site']['status'] );
		self::assertSame( array( 'secrets_storage_unavailable' ), $orphaned['site']['reason_codes'] );
		self::assertSame( WebhookReadiness::STORAGE_UNAVAILABLE, $orphaned['site']['storage_state'] ?? null );
		self::assertSame( WebhookReadiness::SECRET_UNKNOWN, $orphaned['repositories'][0]['local_secret_coverage'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_relative_configured_secrets_dir_with_no_key_stays_state_three_unavailable(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'relative/secrets-dir' );
		$key_scope = sys_get_temp_dir() . '/ran-booster-relative-dir-' . bin2hex( random_bytes( 8 ) );
		try {
			$plugin_repo = $this->createMock( PluginRepository::class );
			$plugin_repo->method( 'all_deployment_plugins' )->willReturn(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', '' ) )
			);
			$theme_repo = $this->createMock( ThemeRepository::class );
			$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
			$database = $this->createMock( Database::class );

			// Real SecretsFile (null path -> reads RAN_BOOSTER_ENCRYPTED_SECRETS_DIR) + empty key store + real SecretsStorageProvisioner.
			$secrets   = new SecretsFile( null, array(), null, new InMemorySiteKeyStore( $key_scope ) );
			$readiness = new WebhookReadiness(
				$plugin_repo,
				$theme_repo,
				$secrets,
				$database,
				static fn (): bool => true,
				static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
			);

			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
			$projection_allowed                                      = $readiness->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::BLOCKED, $projection_allowed['site']['status'] );
			self::assertSame( array( 'secrets_storage_unavailable' ), $projection_allowed['site']['reason_codes'] );
			self::assertSame( WebhookReadiness::STORAGE_UNAVAILABLE, $projection_allowed['site']['storage_state'] ?? null );
			self::assertSame( WebhookReadiness::SECRET_UNKNOWN, $projection_allowed['repositories'][0]['local_secret_coverage'] );

			// Remains State 3 even when DISALLOW_FILE_MODS is active.
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = false;
			$projection_disallowed                                   = $readiness->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::BLOCKED, $projection_disallowed['site']['status'] );
			self::assertSame( array( 'secrets_storage_unavailable' ), $projection_disallowed['site']['reason_codes'] );
			self::assertSame( WebhookReadiness::STORAGE_UNAVAILABLE, $projection_disallowed['site']['storage_state'] ?? null );
			self::assertSame( WebhookReadiness::SECRET_UNKNOWN, $projection_disallowed['repositories'][0]['local_secret_coverage'] );
		} finally {
			InMemorySiteKeyStore::reset( $key_scope );
		}
	}

	public function test_constant_backed_credential_remains_eligible_when_storage_is_ready(): void {
		$previous_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$credentials   = array(
			SecretsFile::CONSTANT_PROFILE => array(
				'id'        => SecretsFile::CONSTANT_PROFILE,
				'label'     => 'Config token',
				'kind'      => 'fine_grained',
				'source'    => 'constant',
				'immutable' => true,
			),
			'cred_file_one'               => array(
				'id'        => 'cred_file_one',
				'label'     => 'Saved token',
				'kind'      => 'fine_grained',
				'source'    => 'file',
				'immutable' => false,
			),
			'cred_config'                 => array(
				'id'        => 'cred_config',
				'label'     => 'Non-constant immutable token',
				'kind'      => 'fine_grained',
				'source'    => 'config',
				'immutable' => true,
			),
		);
		try {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);

			$ready = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: $credentials
			);
			self::assertSame( WebhookReadiness::STORAGE_READY, $ready->storage_state( 'gh' ) );
			self::assertSame(
				array( SecretsFile::CONSTANT_PROFILE, 'cred_file_one' ),
				array_column( $ready->credential_choices( 'gh' ), 'id' )
			);
			self::assertTrue( $ready->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
			self::assertTrue( $ready->credential_profile_available( 'gh', 'cred_file_one' ) );
			self::assertFalse( $ready->credential_profile_available( 'gh', 'cred_config' ) );

			$target = $ready->target( 'gh', '101' );
			self::assertIsArray( $target );
			// Multiple eligible credentials exist (constant + file), so preselection stays null (#2122).
			self::assertNull( $target['preselected_credential_id'] );

			// When constant is the sole eligible credential under STORAGE_READY, it still preselects.
			$constant_only = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: array(
					SecretsFile::CONSTANT_PROFILE => $credentials[ SecretsFile::CONSTANT_PROFILE ],
					'cred_config'                 => $credentials['cred_config'],
				)
			)->target( 'gh', '101' );
			self::assertIsArray( $constant_only );
			self::assertSame( SecretsFile::CONSTANT_PROFILE, $constant_only['preselected_credential_id'] );

			// Without CredentialAuthority::held(), constant and file credentials remain hidden.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			self::assertSame( array(), $ready->credential_choices( 'gh' ) );
			$unauthorized_target = $ready->target( 'gh', '101' );
			self::assertIsArray( $unauthorized_target );
			self::assertNull( $unauthorized_target['preselected_credential_id'] );

			// State 2 and State 3 still reject the constant-backed credential.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);
			$not_configured                           = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: $credentials,
				storage_failure: new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED ),
				provisioning_status: SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' )
			);
			self::assertFalse( $not_configured->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
			self::assertSame( array(), $not_configured->credential_choices( 'gh' ) );

			$unavailable = $this->readiness(
				array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', SecretsFile::CONSTANT_PROFILE ) ),
				credentials: $credentials,
				storage_failure: new SecretsStorageUnavailable( 'Key missing.', SecretsStorageUnavailable::REASON_KEY_MISSING )
			);
			self::assertFalse( $unavailable->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
			self::assertSame( array(), $unavailable->credential_choices( 'gh' ) );
		} finally {
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
	}

	/**
	 * @param list<Package>                       $plugins
	 * @param list<Package>                       $themes
	 * @param array<string, array<string, mixed>> $credentials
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
		$plugin_repo = $this->createMock( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( $plugins );
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( $themes );
		$database = $this->createMock( Database::class );

		$secrets = new class( $credentials, $webhook_profiles, $storage_failure, $webhook_profiles_throw ) extends SecretsFile {
			/**
			 * @param array<string, array<string, mixed>> $credentials
			 * @param array<string, array<string, mixed>> $webhook_profiles
			 */
			public function __construct(
				private readonly array $credentials,
				private readonly array $webhook_profiles,
				private readonly ?SecretsStorageUnavailable $storage_failure,
				private readonly bool $webhook_profiles_throw
			) {
				parent::__construct( '/unused/readiness-secrets.php', array() );
			}

			public function assert_managed_storage_ready(): void {
				if ( null !== $this->storage_failure ) {
					throw $this->storage_failure;
				}
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed credential profiles.
			public function credential_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				$profiles = array();
				foreach ( $this->credentials as $id => $entry ) {
					$profiles[ $id ] = array(
						'id'            => is_string( $entry['id'] ?? null ) ? $entry['id'] : $id,
						'provider'      => 'gh',
						'label'         => is_string( $entry['label'] ?? null ) ? $entry['label'] : $id,
						'kind'          => is_string( $entry['kind'] ?? null ) ? $entry['kind'] : 'fine_grained',
						'configuration' => array(),
						'source'        => 'constant' === ( $entry['source'] ?? null ) ? 'constant' : ( 'file' === ( $entry['source'] ?? null ) ? 'file' : 'constant' ),
						'immutable'     => (bool) ( $entry['immutable'] ?? false ),
						'configured'    => true,
						'self_destruct' => false,
						'destroy_on'    => null,
					);
				}

				return $profiles;
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook profiles.
			public function webhook_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				if ( $this->webhook_profiles_throw ) {
					throw new SecretsStorageUnavailable( 'Orphaned site key.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
				}

				return $this->webhook_profiles;
			}
		};

		$provisioner = null !== $provisioning_status
			? new class( $provisioning_status ) extends SecretsStorageProvisioner {
				public function __construct( private readonly SecretsStorageProvisioningResult $fixed_status ) {
					parent::__construct();
				}

				public function status(): SecretsStorageProvisioningResult {
					return $this->fixed_status;
				}
			}
			: null;

		return new WebhookReadiness(
			$plugin_repo,
			$theme_repo,
			$secrets,
			$database,
			$use_default_can_manage ? null : static fn (): bool => true,
			static fn (): string => $callback_url,
			secrets_storage: $provisioner
		);
	}

	private function branch_package( string $identifier, string $repository, string $repository_id, string $credential_id, PackageSource $source = PackageSource::BRANCH ): Package {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', $repository, '' === $repository_id ? 'placeholder-id' : $repository_id, 'main', '' !== $credential_id, '' === $credential_id ? null : $credential_id ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '' === $repository_id ? null : $repository_id );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		return $package;
	}
}
