<?php
/**
 * Unit tests for PackageSourceGate environment classification, overrides, mutation rechecks, and host boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageSourceGate;
use RAN\Package;
use RAN\PackageSource;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\CapturesBoosterLog;

require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';

/** Verifies Branch source pause gating, address-bound overrides, constant bypasses, and local-host boundaries. */
final class PackageSourceGateTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_site_classification_overrides_mutation_recheck_package_gating_and_logging(): void {
		// Only a development site gates nothing; published releases are never paused.
		$sites = array(
			'explicit local'                             => array( 'local', 'https://example.com', true ),
			'explicit development'                       => array( 'development', 'https://example.com', true ),
			'explicit production overrides a .test host' => array( 'production', 'https://site.test', false ),
			'explicit staging overrides localhost'       => array( 'staging', 'http://localhost', false ),
			'an unknown explicit value reads as production' => array( 'qa', 'https://site.local', false ),
			'unset with a .test host'                    => array( null, 'https://site.test', true ),
			'unset with localhost'                       => array( null, 'http://localhost:8080', true ),
			'unset with IPv4 loopback'                   => array( null, 'http://127.0.0.1', true ),
			'unset with IPv6 loopback'                   => array( null, 'http://[::1]/wp', true ),
			'unset with a .localhost host'               => array( null, 'https://site.localhost', true ),
			'unset with a .local host'                   => array( null, 'https://Site.Local/', true ),
			'unset with a public host'                   => array( null, 'https://example.com', false ),
			'unset with a loopback-looking name'         => array( null, 'https://127.example.com', false ),
			'unset with a test subdomain'                => array( null, 'https://test.example.com', false ),
			'unset with local in the path only'          => array( null, 'https://example.com/site.local', false ),
		);
		foreach ( $sites as $label => list( $environment, $home, $development ) ) {
			$this->reset_site( $environment, $home );
			self::assertSame( $development, PackageSourceGate::is_development_site(), $label );
			self::assertSame( ! $development, PackageSourceGate::pauses( PackageSource::BRANCH ), $label );
			self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ), $label . ': published releases are never paused.' );
		}

		// Saved branch override allows only at its address (including www.) and arrives paused on a copied host.
		$overrides = array(
			'none'           => array( false, true ),
			'branch allowed' => array( true, false ),
		);
		foreach ( $overrides as $label => list( $saved, $branch_paused ) ) {
			$this->reset_site( 'production', 'https://example.com/' );
			$document                                      = $saved
				? array(
					'branch_sources'         => true,
					'branch_sources_address' => 'example.com',
				)
				: array();
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( $document );
			self::assertSame( $branch_paused, PackageSourceGate::pauses( PackageSource::BRANCH ), $label );
			self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ), $label );

			$GLOBALS['ran_booster_test_home_url'] = 'https://www.example.com/';
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			self::assertSame( $branch_paused, PackageSourceGate::pauses( PackageSource::BRANCH ), $label . ': adding or dropping leading www. keeps the override.' );

			$GLOBALS['ran_booster_test_home_url'] = 'https://copy.example.com';
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH ), $label . ': a copied database arrives paused.' );
			self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ), $label . ': published releases never pause on a copied database.' );
			$failure = self::assert_throws(
				DeploymentCheckFailure::class,
				static fn () => PackageSourceGate::assert_allowed( PackageSource::BRANCH ),
				$label . ': a paused Branch source must be refused.'
			);
			self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $failure->outcome_code, $label );
		}

		// A pause committed after admission is seen by the fresh mutation recheck and fails closed when unreadable.
		$this->reset_site( 'production', 'https://example.com' );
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

		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH ) );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, true ) );
		PackageSourceGate::assert_allowed( PackageSource::BRANCH );
		$fresh_failure = self::assert_throws(
			DeploymentCheckFailure::class,
			static fn () => PackageSourceGate::assert_allowed( PackageSource::BRANCH, fresh: true ),
			'Fresh assert_allowed must refuse when the database is paused.'
		);
		self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $fresh_failure->outcome_code );

		unset( $GLOBALS['wpdb'] );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ), 'A fence that cannot read the setting stays paused.' );

		// Only non-disabled branch packages are paused, without logging.
		$this->reset_site( 'local', 'https://example.com' );
		$branch          = $this->package( PackageSource::BRANCH );
		$disabled_branch = $this->package( PackageSource::BRANCH, DeploymentPolicy::DISABLED );
		$release         = $this->package( PackageSource::RELEASE_ASSET );
		$this->start_log_capture();
		try {
			self::assertSame( array( false, false ), array( PackageSourceGate::pauses_package( $branch ), PackageSourceGate::pauses_package( $release ) ), 'A development site pauses nothing.' );

			$this->reset_site( 'production', 'https://example.com' );
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
			self::assertTrue( PackageSourceGate::pauses_package( $branch ) );
			self::assertFalse( PackageSourceGate::pauses_package( $disabled_branch ), 'A Disabled package never counts.' );
			self::assertFalse( PackageSourceGate::pauses_package( $release ), 'Release packages are never paused and never read ManagedReleaseStore.' );
			self::assertSame( array(), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}

		// An unreadable setting is logged once per source until reset.
		$this->reset_site( 'production', 'https://example.com' );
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

		// Host classification preserves caller mode boundaries.
		$dev_tlds     = array( '.local', '.test' );
		$ext_tlds     = array( '.local', '.internal', '.invalid' );
		$webhook_tlds = array( '.local', '.test', '.internal', '.invalid' );
		$boundaries   = array(
			'loopback-only: localhost trailing dot' => array( 'localhost.', array(), false, true ),
			'loopback-only: 127.0.0.2'              => array( '127.0.0.2', array(), false, true ),
			'loopback-only: ipv4-mapped loopback'   => array( '[::ffff:127.0.0.1]', array(), false, true ),
			'loopback-only: .local stays false'     => array( 'site.local', array(), false, false ),
			'loopback-only: .test stays false'      => array( 'site.test', array(), false, false ),
			'loopback-only: rfc1918 stays false'    => array( '192.168.1.50', array(), false, false ),
			'dev-site: .local trailing dot'         => array( 'Site.Local.', $dev_tlds, false, true ),
			'dev-site: .internal stays false'       => array( 'service.internal', $dev_tlds, false, false ),
			'dev-site: cgnat stays false'           => array( '100.64.0.1', $dev_tlds, false, false ),
			'extension: .test stays false'          => array( 'example.test', $ext_tlds, false, false ),
			'extension: .internal is local'         => array( 'service.internal', $ext_tlds, false, true ),
			'extension: .invalid is local'          => array( 'site.invalid', $ext_tlds, false, true ),
			'webhook: unspecified 0.0.0.0'          => array( '0.0.0.0', $webhook_tlds, true, true ),
			'webhook: cgnat start 100.64.0.1'       => array( '100.64.0.1', $webhook_tlds, true, true ),
			'webhook: cgnat end 100.127.255.254'    => array( '100.127.255.254', $webhook_tlds, true, true ),
			'webhook: below cgnat 100.63.255.255'   => array( '100.63.255.255', $webhook_tlds, true, false ),
			'webhook: above cgnat 100.128.0.0'      => array( '100.128.0.0', $webhook_tlds, true, false ),
			'webhook: link-local 169.254.169.254'   => array( '169.254.169.254', $webhook_tlds, true, true ),
			'webhook: ipv4-mapped private ipv6'     => array( '[::ffff:10.0.0.1]', $webhook_tlds, true, true ),
			'webhook: public ipv4 203.0.113.10'     => array( '203.0.113.10', $webhook_tlds, true, false ),
			'webhook: public ipv6'                  => array( '[2606:4700:4700::1111]', $webhook_tlds, true, false ),
			'webhook: public hostname'              => array( 'example.com', $webhook_tlds, true, false ),
		);
		foreach ( $boundaries as $label => list( $host, $local_tlds, $include_non_public_ips, $expected ) ) {
			self::assertSame( $expected, PackageSourceGate::is_local_host( $host, $local_tlds, $include_non_public_ips ), $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_branch_constant_allows_branch_sources_on_any_site(): void {
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
		$this->reset_site( 'production', 'https://example.com' );

		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: false ) );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ), 'A fence reads its own constant before the database.' );
	}

	private function reset_site( ?string $environment, string $home ): void {
		unset(
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_general_preference_reads'],
			$GLOBALS['ran_booster_general_preference_cache'],
			$GLOBALS['wpdb']
		);
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
		if ( null !== $environment ) {
			$GLOBALS['ran_booster_test_environment_type'] = $environment;
		}
		$GLOBALS['ran_booster_test_home_url'] = $home;
	}

	private function package( PackageSource $source, DeploymentPolicy $policy = DeploymentPolicy::MANUAL, string $identifier = 'example/example.php' ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_identifier' )->willReturn( $identifier );

		return $package;
	}
}
