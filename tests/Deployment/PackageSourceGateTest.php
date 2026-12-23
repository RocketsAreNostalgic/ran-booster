<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageSourceGate;
use RAN\Package;
use RAN\PackageSource;
use RAN\Tests\Support\CapturesBoosterLog;

require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PackageSourceGateTest extends TestCase {

	use CapturesBoosterLog;

	/** @return iterable<string, array{?string, string, bool}> A null environment type is one not set explicitly. */
	public static function sites(): iterable {
		yield 'explicit local' => array( 'local', 'https://example.com', true );
		yield 'explicit development' => array( 'development', 'https://example.com', true );
		yield 'explicit production overrides a .test host' => array( 'production', 'https://site.test', false );
		yield 'explicit staging overrides localhost' => array( 'staging', 'http://localhost', false );
		yield 'an unknown explicit value reads as production' => array( 'qa', 'https://site.local', false );
		yield 'unset with a .test host' => array( null, 'https://site.test', true );
		yield 'unset with localhost' => array( null, 'http://localhost:8080', true );
		yield 'unset with IPv4 loopback' => array( null, 'http://127.0.0.1', true );
		yield 'unset with IPv6 loopback' => array( null, 'http://[::1]/wp', true );
		yield 'unset with a .localhost host' => array( null, 'https://site.localhost', true );
		yield 'unset with a .local host' => array( null, 'https://Site.Local/', true );
		yield 'unset with a public host' => array( null, 'https://example.com', false );
		yield 'unset with a loopback-looking name' => array( null, 'https://127.example.com', false );
		yield 'unset with a test subdomain' => array( null, 'https://test.example.com', false );
		yield 'unset with local in the path only' => array( null, 'https://example.com/site.local', false );
	}

	#[DataProvider( 'sites' )]
	public function test_only_a_development_site_gates_nothing( ?string $environment, string $home, bool $development ): void {
		$this->site( $environment, $home );

		self::assertSame( $development, PackageSourceGate::is_development_site() );
		self::assertSame( ! $development, PackageSourceGate::pauses( PackageSource::BRANCH ) );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ), 'Published releases are never paused.' );
	}

	/** @return iterable<string, array{bool, bool}> Whether branch_sources is saved on, then whether branch is paused. */
	public static function saved_overrides(): iterable {
		yield 'none' => array( false, true );
		yield 'branch allowed' => array( true, false );
	}

	#[DataProvider( 'saved_overrides' )]
	public function test_saved_branch_override_allows_only_at_its_address( bool $saved, bool $branch_paused ): void {
		$this->site( 'production', 'https://example.com/' );
		$document                                      = $saved
			? array(
				'branch_sources'         => true,
				'branch_sources_address' => 'example.com',
			)
			: array();
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( $document );
		self::assertSame( $branch_paused, PackageSourceGate::pauses( PackageSource::BRANCH ) );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ) );

		$GLOBALS['ran_booster_test_home_url'] = 'https://www.example.com/';
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		self::assertSame( $branch_paused, PackageSourceGate::pauses( PackageSource::BRANCH ), 'Adding or dropping leading www. keeps the override.' );

		$GLOBALS['ran_booster_test_home_url'] = 'https://copy.example.com';
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH ), 'A copied database arrives paused.' );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ), 'Published releases never pause on a copied database.' );
		try {
			PackageSourceGate::assert_allowed( PackageSource::BRANCH );
			self::fail( 'A paused Branch source must be refused.' );
		} catch ( DeploymentCheckFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $failure->outcome_code );
		}
	}

	public function test_a_pause_committed_after_admission_is_seen_by_the_mutation_recheck(): void {
		$this->site( 'production', 'https://example.com' );
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
			array(
				'branch_sources'         => true,
				'branch_sources_address' => 'example.com',
			)
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled test-only database boundary.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			public function prepare( string $query ): string {
				return $query;
			}
			public function get_var(): ?string {
				return $GLOBALS['ran_booster_general_preference_raw'];
			}
		};
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH ), 'Admission reads the cached option.' );

		// Another request turns it off; this request's option cache still holds the old value.
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH ) );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, true ) );
		PackageSourceGate::assert_allowed( PackageSource::BRANCH );
		try {
			PackageSourceGate::assert_allowed( PackageSource::BRANCH, fresh: true );
			self::fail( 'Fresh assert_allowed must refuse when the database is paused.' );
		} catch ( DeploymentCheckFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $failure->outcome_code );
		}

		unset( $GLOBALS['wpdb'] );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ), 'A fence that cannot read the setting stays paused.' );
	}

	public function test_branch_constant_allows_branch_sources_on_any_site(): void {
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
		$this->site( 'production', 'https://example.com' );

		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: false ) );
		unset( $GLOBALS['wpdb'] );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ), 'A fence reads its own constant before the database.' );
	}

	public function test_only_non_disabled_branch_packages_are_paused(): void {
		unset( $GLOBALS['wpdb'] );
		$branch          = $this->package( PackageSource::BRANCH );
		$disabled_branch = $this->package( PackageSource::BRANCH, DeploymentPolicy::DISABLED );
		$release         = $this->package( PackageSource::RELEASE_ASSET );
		$this->start_log_capture();
		try {
			$this->site( 'local', 'https://example.com' );
			self::assertSame( array( false, false ), array( PackageSourceGate::pauses_package( $branch ), PackageSourceGate::pauses_package( $release ) ), 'A development site pauses nothing.' );

			$this->site( 'production', 'https://example.com' );
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			self::assertTrue( PackageSourceGate::pauses_package( $branch ) );
			self::assertFalse( PackageSourceGate::pauses_package( $disabled_branch ), 'A Disabled package never counts.' );
			self::assertFalse( PackageSourceGate::pauses_package( $release ), 'Release packages are never paused and never read ManagedReleaseStore.' );
			self::assertSame( array(), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}
	}

	public function test_an_unreadable_setting_is_logged_once_per_source(): void {
		$this->site( 'production', 'https://example.com' );
		unset( $GLOBALS['wpdb'] );
		$this->start_log_capture();
		try {
			self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) );
			self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) );
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines );
			self::assertStringContainsString( 'Package source setting unreadable; paused. {"source":"branch_sources","state":"paused","exception_class":"RuntimeException"', $lines[0] );

			( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
			PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true );
			self::assertCount( 2, $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}
	}

	/** @return iterable<string, array{string, list<string>, bool, bool}> */
	public static function host_classification_boundaries(): iterable {
		$dev_tlds     = array( '.local', '.test' );
		$ext_tlds     = array( '.local', '.internal', '.invalid' );
		$webhook_tlds = array( '.local', '.test', '.internal', '.invalid' );

		yield 'loopback-only: localhost trailing dot' => array( 'localhost.', array(), false, true );
		yield 'loopback-only: 127.0.0.2' => array( '127.0.0.2', array(), false, true );
		yield 'loopback-only: ipv4-mapped loopback ipv6' => array( '[::ffff:127.0.0.1]', array(), false, true );
		yield 'loopback-only: .local stays false' => array( 'site.local', array(), false, false );
		yield 'loopback-only: .test stays false' => array( 'site.test', array(), false, false );
		yield 'loopback-only: rfc1918 stays false' => array( '192.168.1.50', array(), false, false );
		yield 'dev-site: .local trailing dot' => array( 'Site.Local.', $dev_tlds, false, true );
		yield 'dev-site: .internal stays false' => array( 'service.internal', $dev_tlds, false, false );
		yield 'dev-site: cgnat stays false' => array( '100.64.0.1', $dev_tlds, false, false );
		yield 'extension: .test stays false' => array( 'example.test', $ext_tlds, false, false );
		yield 'extension: .internal is local' => array( 'service.internal', $ext_tlds, false, true );
		yield 'extension: .invalid is local' => array( 'site.invalid', $ext_tlds, false, true );
		yield 'webhook: unspecified 0.0.0.0' => array( '0.0.0.0', $webhook_tlds, true, true );
		yield 'webhook: cgnat start 100.64.0.1' => array( '100.64.0.1', $webhook_tlds, true, true );
		yield 'webhook: cgnat end 100.127.255.254' => array( '100.127.255.254', $webhook_tlds, true, true );
		yield 'webhook: below cgnat 100.63.255.255' => array( '100.63.255.255', $webhook_tlds, true, false );
		yield 'webhook: above cgnat 100.128.0.0' => array( '100.128.0.0', $webhook_tlds, true, false );
		yield 'webhook: link-local 169.254.169.254' => array( '169.254.169.254', $webhook_tlds, true, true );
		yield 'webhook: ipv4-mapped private ipv6' => array( '[::ffff:10.0.0.1]', $webhook_tlds, true, true );
		yield 'webhook: public ipv4 203.0.113.10' => array( '203.0.113.10', $webhook_tlds, true, false );
		yield 'webhook: public ipv6' => array( '[2606:4700:4700::1111]', $webhook_tlds, true, false );
		yield 'webhook: public hostname' => array( 'example.com', $webhook_tlds, true, false );
	}

	/** @param list<string> $local_tlds */
	#[DataProvider( 'host_classification_boundaries' )]
	public function test_is_local_host_preserves_caller_mode_boundaries( string $host, array $local_tlds, bool $include_non_public_ips, bool $expected ): void {
		self::assertSame( $expected, PackageSourceGate::is_local_host( $host, $local_tlds, $include_non_public_ips ) );
	}

	private function package( PackageSource $source, DeploymentPolicy $policy = DeploymentPolicy::MANUAL, string $identifier = 'example/example.php' ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_identifier' )->willReturn( $identifier );

		return $package;
	}

	private function site( ?string $environment, string $home ): void {
		unset( $GLOBALS['ran_booster_test_environment_type'] );
		if ( null !== $environment ) {
			$GLOBALS['ran_booster_test_environment_type'] = $environment;
		}
		$GLOBALS['ran_booster_test_home_url'] = $home;
	}
}
