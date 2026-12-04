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
		self::assertSame( ! $development, PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'prerelease' ) );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'stable' ), 'Stable releases are never paused.' );
		self::assertSame( $development, PackageSourceGate::allows( 'downgrades' ), 'Only a development site allows downgrades without the override.' );
	}

	/** @return iterable<string, array{list<string>, bool, bool, bool}> Saved overrides, then whether branch and Preview are paused and downgrades refused. */
	public static function saved_overrides(): iterable {
		yield 'none' => array( array(), true, true, true );
		yield 'branch only' => array( array( 'branch_sources' ), false, true, true );
		yield 'pre-release only' => array( array( 'prerelease_sources' ), true, false, true );
		yield 'downgrades only' => array( array( 'downgrades' ), true, true, false );
		yield 'all' => array( array( 'branch_sources', 'prerelease_sources', 'downgrades' ), false, false, false );
	}

	/** @param list<string> $saved */
	#[DataProvider( 'saved_overrides' )]
	public function test_each_saved_override_allows_only_its_own_source_at_its_address( array $saved, bool $branch, bool $preview, bool $downgrades_refused ): void {
		$this->site( 'production', 'https://example.com/' );
		$document = array();
		foreach ( $saved as $key ) {
			$document += array(
				$key              => true,
				$key . '_address' => 'example.com',
			);
		}
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( $document );
		self::assertSame( array( $branch, $preview, $downgrades_refused ), array( PackageSourceGate::pauses( PackageSource::BRANCH ), PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'prerelease' ), ! PackageSourceGate::allows( 'downgrades' ) ) );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'stable' ) );

		$GLOBALS['ran_booster_test_home_url'] = 'https://copy.example.com';
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		self::assertSame( array( true, true, true ), array( PackageSourceGate::pauses( PackageSource::BRANCH ), PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'prerelease' ), ! PackageSourceGate::allows( 'downgrades' ) ), 'A copied database arrives paused, with downgrades refused.' );
		try {
			PackageSourceGate::assert_allowed( PackageSource::RELEASE_ASSET, 'prerelease' );
			self::fail( 'A paused Preview track must be refused.' );
		} catch ( DeploymentCheckFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $failure->outcome_code );
		}
	}

	public function test_a_pause_committed_after_admission_is_seen_by_the_mutation_recheck(): void {
		$this->site( 'production', 'https://example.com' );
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
			array(
				'branch_sources'             => true,
				'branch_sources_address'     => 'example.com',
				'prerelease_sources'         => true,
				'prerelease_sources_address' => 'example.com',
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

		// Another request turns both off; this request's option cache still holds the old values.
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		self::assertFalse( PackageSourceGate::pauses( PackageSource::BRANCH ) );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'prerelease', true ) );

		unset( $GLOBALS['wpdb'] );
		self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ), 'A fence that cannot read the setting stays paused.' );
	}

	/** @return iterable<string, array{string, list<bool>}> The constant, then whether branch and Preview stay paused and downgrades stay refused. */
	public static function source_constants(): iterable {
		yield 'branch' => array( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', array( false, true, true ) );
		yield 'pre-release' => array( 'RAN_BOOSTER_ALLOW_PRERELEASE_SOURCES', array( true, false, true ) );
		yield 'downgrades' => array( 'RAN_BOOSTER_ALLOW_DOWNGRADES', array( true, true, false ) );
	}

	/** @param list<bool> $expected */
	#[DataProvider( 'source_constants' )]
	public function test_each_constant_allows_only_its_own_source_on_any_site( string $constant, array $expected ): void {
		match ( $constant ) {
			'RAN_BOOSTER_ALLOW_BRANCH_SOURCES' => define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true ),
			'RAN_BOOSTER_ALLOW_PRERELEASE_SOURCES' => define( 'RAN_BOOSTER_ALLOW_PRERELEASE_SOURCES', true ),
			default => define( 'RAN_BOOSTER_ALLOW_DOWNGRADES', true ),
		};
		$this->site( 'production', 'https://example.com' );

		$paused = static fn ( bool $fresh ): array => array( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: $fresh ), PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'prerelease', $fresh ), ! PackageSourceGate::allows( 'downgrades', $fresh ) );
		self::assertSame( $expected, $paused( false ) );
		unset( $GLOBALS['wpdb'] );
		self::assertSame( $expected, $paused( true ), 'A fence reads its own constant before the database.' );
	}

	public function test_a_package_reads_its_release_channel_only_where_preview_tracks_are_paused(): void {
		// No database: any channel read fails and is logged, so the log counts the reads.
		unset( $GLOBALS['wpdb'] );
		$branch   = $this->package( PackageSource::BRANCH );
		$release  = $this->package( PackageSource::RELEASE_ASSET );
		$disabled = $this->package( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED );
		$this->start_log_capture();
		try {
			$this->site( 'local', 'https://example.com' );
			self::assertSame( array( false, false ), array( PackageSourceGate::pauses_package( $branch, 'plugin' ), PackageSourceGate::pauses_package( $release, 'plugin' ) ), 'A development site pauses nothing.' );

			$this->site( 'production', 'https://example.com' );
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
				array(
					'prerelease_sources'         => true,
					'prerelease_sources_address' => 'example.com',
				)
			);
			self::assertSame( array( true, false ), array( PackageSourceGate::pauses_package( $branch, 'theme' ), PackageSourceGate::pauses_package( $release, 'theme' ) ), 'Allowed Preview tracks need no channel.' );
			self::assertSame( array(), $this->captured_log_lines() );

			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			self::assertFalse( PackageSourceGate::pauses_package( $disabled, 'plugin' ), 'A Disabled package never counts.' );
			self::assertSame( array(), $this->captured_log_lines() );
			self::assertFalse( PackageSourceGate::pauses_package( $release, 'plugin' ), 'An unreadable channel is not paused.' );
			self::assertFalse( PackageSourceGate::pauses_package( $release, 'theme' ) );
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines, 'An unreadable channel is logged once per request.' );
			self::assertStringContainsString( 'Package pause state unavailable. {"operation":"package_pause_state","outcome_code":"configuration_unavailable"', $lines[0] );
		} finally {
			$this->stop_log_capture();
		}
	}

	public function test_only_a_preview_track_release_package_is_paused_by_the_preview_setting(): void {
		$this->site( 'production', 'https://example.com' );
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
			array(
				'branch_sources'         => true,
				'branch_sources_address' => 'example.com',
			)
		);
		$store = $this->createStub( \RAN\WordPress\ManagedReleaseStore::class );
		$store->method( 'configuration' )->willReturnCallback(
			static fn ( string ...$target ): ?\RAN\WordPress\ManagedReleaseConfiguration => 'none' === $target[1] ? null : new \RAN\WordPress\ManagedReleaseConfiguration( 'example', 'example.php', $target[1] )
		);
		( new \ReflectionProperty( PackageSourceGate::class, 'releases' ) )->setValue( null, $store );

		self::assertTrue( PackageSourceGate::pauses_package( $this->package( PackageSource::RELEASE_ASSET, identifier: 'prerelease' ), 'plugin' ) );
		self::assertFalse( PackageSourceGate::pauses_package( $this->package( PackageSource::RELEASE_ASSET, identifier: 'stable' ), 'plugin' ) );
		self::assertFalse( PackageSourceGate::pauses_package( $this->package( PackageSource::RELEASE_ASSET, identifier: 'none' ), 'theme' ), 'No stored configuration is not paused.' );
		self::assertFalse( PackageSourceGate::pauses_package( $this->package( PackageSource::BRANCH ), 'plugin' ), 'Allowed branch sources pause no branch package.' );
	}

	public function test_an_unreadable_setting_is_logged_once_per_source(): void {
		$this->site( 'production', 'https://example.com' );
		unset( $GLOBALS['wpdb'] );
		$this->start_log_capture();
		try {
			self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) );
			self::assertTrue( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) );
			self::assertTrue( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, 'prerelease', true ) );
			self::assertFalse( PackageSourceGate::allows( 'downgrades', true ), 'An unreadable downgrade setting refuses the downgrade.' );
			$lines = $this->captured_log_lines();
			self::assertCount( 3, $lines );
			self::assertStringContainsString( 'Package source setting unreadable; paused. {"source":"branch_sources","state":"paused","exception_class":"RuntimeException"', $lines[0] );
			self::assertStringContainsString( '{"source":"prerelease_sources","state":"paused"', $lines[1] );
			self::assertStringContainsString( 'Downgrade setting unreadable; refused. {"source":"downgrades","state":"refused"', $lines[2], 'A downgrade refusal is not logged as a package pause.' );

			( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
			PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true );
			self::assertCount( 4, $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
		}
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
