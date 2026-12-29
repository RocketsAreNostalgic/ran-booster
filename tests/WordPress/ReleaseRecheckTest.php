<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once __DIR__ . '/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\CredentialSelfDestructPurger;
use RAN\Admin\PastReleaseObservation;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\PackageSource;
use RAN\Secrets\SecretsFile;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\ReleaseRecheck;

/** Covers targeted update-transient eviction, conditional ETag invalidation, and past release observations. */
final class ReleaseRecheckTest extends TestCase {

	#[Before]
	#[After]
	protected function reset_recheck_globals(): void {
		$GLOBALS['ran_booster_recheck_deleted']    = array();
		$GLOBALS['ran_booster_recheck_set']        = array();
		$GLOBALS['ran_booster_recheck_transients'] = array();
		unset(
			$GLOBALS['ran_booster_recheck_failure'],
			$GLOBALS['ran_booster_recheck_read_failure'],
			$GLOBALS['ran_booster_recheck_read_filter'],
			$GLOBALS['ran_booster_recheck_write_failure'],
			$GLOBALS['ran_booster_recheck_write_result']
		);
	}

	/** @param array<string, mixed> $overrides */
	private static function update_transient( string $type, string $target, string $other, array $overrides = array() ): \stdClass {
		return (object) array_merge(
			array(
				'last_checked'                           => 1700000000,
				'checked'                                => array(
					$target => '1.0.0',
					$other  => '2.0.0',
				),
				'response'                               => array(
					$target => (object) array( 'new_version' => '1.1.0' ),
					$other  => (object) array( 'new_version' => '2.1.0' ),
				),
				'no_update'                              => array(
					$target => (object) array( 'new_version' => '1.0.0' ),
					$other  => (object) array( 'new_version' => '2.0.0' ),
				),
				'ran_wp_release_updater_metadata_offers' => array(
					$target => array( 'checked' => '1.0.0' ),
					$other  => array( 'checked' => '2.0.0' ),
				),
				'ran_wp_release_updater_conditional'     => array(
					$target => array( 'etag' => '"target-etag"' ),
					$other  => array( 'etag' => '"other-etag"' ),
				),
				'translations'                           => array(
					array(
						'type' => $type,
						'slug' => 'other',
					),
				),
			),
			$overrides
		);
	}

	/** @param list<array{type: string, slug: string}> $translations */
	private static function assert_target_evicted_others_preserved( \stdClass $updated, string $target, string $other, array $translations ): void {
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		self::assertCount( 1, $GLOBALS['ran_booster_recheck_set'] );
		self::assertSame(
			array(
				$target => '1.0.0',
				$other  => '2.0.0',
			),
			$updated->checked
		);
		foreach ( array( 'response', 'ran_wp_release_updater_metadata_offers', 'ran_wp_release_updater_conditional' ) as $map ) {
			self::assertArrayNotHasKey( $target, $updated->{$map} );
			self::assertArrayHasKey( $other, $updated->{$map} );
		}
		self::assertArrayHasKey( $other, $updated->no_update );
		self::assertSame( $translations, $updated->translations );
	}

	/** @return iterable<string, array{PackageSource, DeploymentPolicy, DeploymentPolicy, bool}> */
	public static function policy_matrix(): iterable {
		foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC ) as $after ) {
			yield 'release disabled to ' . $after->value => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, $after, true );
			yield 'release ' . $after->value . ' to disabled' => array( PackageSource::RELEASE_ASSET, $after, DeploymentPolicy::DISABLED, true );
			yield 'branch ' . $after->value . ' to disabled' => array( PackageSource::BRANCH, $after, DeploymentPolicy::DISABLED, false );
			yield 'branch disabled to ' . $after->value => array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, $after, false );
		}
		yield 'release manual to automatic' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC, false );
		yield 'release disabled unchanged' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, DeploymentPolicy::DISABLED, false );
	}

	#[DataProvider( 'policy_matrix' )]
	public function test_only_turning_updates_on_or_off_for_a_release_package_clears_the_cache( PackageSource $source, DeploymentPolicy $before, DeploymentPolicy $after, bool $expected ): void {
		self::assertSame( $expected, ReleaseRecheck::would_reset( $source, $before, $after ) );
	}

	public function test_request_clears_only_the_package_type_update_cache(): void {
		ReleaseRecheck::request( 'plugin' );
		ReleaseRecheck::request( 'theme' );

		self::assertSame( array( 'update_plugins', 'update_themes' ), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	public function test_a_cache_failure_never_escapes_the_policy_change(): void {
		$GLOBALS['ran_booster_recheck_failure'] = true;

		ReleaseRecheck::request( 'plugin' );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function single_target_types(): iterable {
		yield 'plugin' => array( 'plugin', 'update_plugins', 'target/target.php', 'other/other.php' );
		yield 'theme' => array( 'theme', 'update_themes', 'target-theme', 'other-theme' );
	}

	#[DataProvider( 'single_target_types' )]
	public function test_single_target_removal_removes_only_target_offers_and_preserves_checked_and_unrelated_offers( string $type, string $transient_name, string $target, string $other ): void {
		$transient = self::update_transient( $type, $target, $other );
		$GLOBALS['ran_booster_recheck_transients'][ $transient_name ] = $transient;

		ReleaseRecheck::evict( $type, $target );

		$updated = $GLOBALS['ran_booster_recheck_transients'][ $transient_name ];
		self::assertSame( 1700000000, $updated->last_checked );
		self::assertArrayNotHasKey( $target, $updated->no_update );
		self::assert_target_evicted_others_preserved( $updated, $target, $other, $transient->translations );
	}

	#[DataProvider( 'single_target_types' )]
	public function test_request_marks_transient_stale_for_fresh_check_while_preserving_checked_and_unrelated_offers( string $type, string $transient_name, string $target, string $other ): void {
		$transient = self::update_transient( $type, $target, $other, array( 'no_update' => array( $other => (object) array( 'new_version' => '2.0.0' ) ) ) );
		$GLOBALS['ran_booster_recheck_transients'][ $transient_name ] = $transient;

		ReleaseRecheck::request( $type, $target );

		$updated = $GLOBALS['ran_booster_recheck_transients'][ $transient_name ];
		self::assertFalse( isset( $updated->last_checked ) );
		self::assert_target_evicted_others_preserved( $updated, $target, $other, $transient->translations );
	}

	public function test_evict_skips_writing_when_target_has_no_cached_offer_while_request_still_marks_stale(): void {
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'last_checked' => 1700000000,
			'checked'      => array( 'target/target.php' => '1.0.0' ),
			'response'     => array( 'other/other.php' => (object) array( 'new_version' => '2.1.0' ) ),
		);

		ReleaseRecheck::evict( 'plugin', 'target/target.php' );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_set'] );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );

		ReleaseRecheck::request( 'plugin', 'target/target.php' );

		self::assertCount( 1, $GLOBALS['ran_booster_recheck_set'] );
		self::assertFalse( isset( $GLOBALS['ran_booster_recheck_transients']['update_plugins']->last_checked ) );
		self::assertArrayHasKey( 'other/other.php', $GLOBALS['ran_booster_recheck_transients']['update_plugins']->response );
	}

	public function test_eviction_reads_unfiltered_storage_when_read_filter_hides_branch_offers(): void {
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'last_checked' => 1700000000,
			'checked'      => array(
				'target/target.php'         => '1.0.0',
				'other-branch/branch.php'   => '1.0.0',
				'other-release/release.php' => '2.0.0',
			),
			'response'     => array(
				'target/target.php'         => (object) array( 'new_version' => '1.1.0' ),
				'other-branch/branch.php'   => (object) array( 'new_version' => '1.2.0' ),
				'other-release/release.php' => (object) array( 'new_version' => '2.1.0' ),
			),
		);
		// Simulate ManagedReleaseTargetRegistrar::suppress_unauthorized_plugin_offers() stripping Branch targets on read.
		$GLOBALS['ran_booster_recheck_read_filter'] = static function ( mixed $value ): mixed {
			if ( ! $value instanceof \stdClass || ! is_array( $value->response ?? null ) ) {
				return $value;
			}
			$filtered = clone $value;
			unset( $filtered->response['target/target.php'], $filtered->response['other-branch/branch.php'] );

			return $filtered;
		};

		ReleaseRecheck::evict( 'plugin', 'target/target.php' );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		self::assertCount( 1, $GLOBALS['ran_booster_recheck_set'] );
		$stored = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertArrayNotHasKey( 'target/target.php', $stored->response );
		self::assertArrayHasKey( 'other-branch/branch.php', $stored->response );
		self::assertArrayHasKey( 'other-release/release.php', $stored->response );
		self::assertSame( 1700000000, $stored->last_checked );
	}

	public function test_single_target_removal_falls_back_to_delete_when_write_fails_and_never_escapes(): void {
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = self::update_transient( 'plugin', 'target/target.php', 'other/other.php' );
		$GLOBALS['ran_booster_recheck_write_result']                 = false;

		ReleaseRecheck::request( 'plugin', 'target/target.php' );

		self::assertSame( array( 'update_plugins' ), $GLOBALS['ran_booster_recheck_deleted'] );

		// Even when both write and fallback delete throw, nothing escapes.
		$GLOBALS['ran_booster_recheck_deleted']                      = array();
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array( 'response' => array( 'target/target.php' => (object) array( 'new_version' => '1.1.0' ) ) );
		$GLOBALS['ran_booster_recheck_write_failure']                = true;
		$GLOBALS['ran_booster_recheck_failure']                      = true;

		ReleaseRecheck::request( 'plugin', 'target/target.php' );

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
	}

	public function test_clear_conditional_etags_removes_only_conditional_maps_without_deleting_transients(): void {
		$plugins_fixture = self::update_transient( 'plugin', 'target/target.php', 'other/other.php' );
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = $plugins_fixture;
		$GLOBALS['ran_booster_recheck_transients']['update_themes']  = (object) array(
			'last_checked'                       => 1700000000,
			'checked'                            => array( 'target-theme' => '1.0.0' ),
			'response'                           => array( 'target-theme' => array( 'new_version' => '1.2.0' ) ),
			'ran_wp_release_updater_conditional' => array( 'target-theme' => array( 'etag' => '"t-etag"' ) ),
		);

		ReleaseRecheck::clear_conditional_etags( 'plugin', 'target/target.php' );
		self::assertArrayNotHasKey( 'target/target.php', $GLOBALS['ran_booster_recheck_transients']['update_plugins']->ran_wp_release_updater_conditional );
		self::assertArrayHasKey( 'other/other.php', $GLOBALS['ran_booster_recheck_transients']['update_plugins']->ran_wp_release_updater_conditional );
		self::assertArrayHasKey( 'target-theme', $GLOBALS['ran_booster_recheck_transients']['update_themes']->ran_wp_release_updater_conditional );

		$GLOBALS['ran_booster_recheck_set'] = array();
		ReleaseRecheck::clear_conditional_etags();

		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		self::assertCount( 2, $GLOBALS['ran_booster_recheck_set'] );
		$plugins = $GLOBALS['ran_booster_recheck_transients']['update_plugins'];
		self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $plugins );
		self::assertSame( 1700000000, $plugins->last_checked );
		self::assertArrayHasKey( 'target/target.php', $plugins->response );
		self::assertArrayHasKey( 'other/other.php', $plugins->no_update );
		self::assertArrayHasKey( 'target/target.php', $plugins->ran_wp_release_updater_metadata_offers );
		self::assertSame( $plugins_fixture->translations, $plugins->translations );
		self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_themes'] );
		self::assertArrayHasKey( 'target-theme', $GLOBALS['ran_booster_recheck_transients']['update_themes']->response );

		// A second call when conditional maps are already absent performs no writes, and failures never escape.
		$GLOBALS['ran_booster_recheck_set'] = array();
		ReleaseRecheck::clear_conditional_etags();
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_set'] );

		$GLOBALS['ran_booster_recheck_read_failure'] = true;
		ReleaseRecheck::clear_conditional_etags();
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		unset( $GLOBALS['ran_booster_recheck_read_failure'] );

		// A failed first write triggers one bounded re-read/retry without ever deleting the transient.
		$GLOBALS['ran_booster_recheck_set']                          = array();
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = self::update_transient( 'plugin', 'target/target.php', 'other/other.php' );
		$attempts                                    = 0;
		$GLOBALS['ran_booster_recheck_write_result'] = static function () use ( &$attempts ): bool {
			++$attempts;
			return 2 === $attempts;
		};
		ReleaseRecheck::clear_conditional_etags( 'plugin', 'target/target.php' );
		self::assertSame( 2, $attempts );
		self::assertSame( array(), $GLOBALS['ran_booster_recheck_deleted'] );
		self::assertArrayNotHasKey( 'target/target.php', $GLOBALS['ran_booster_recheck_transients']['update_plugins']->ran_wp_release_updater_conditional );
		self::assertArrayHasKey( 'other/other.php', $GLOBALS['ran_booster_recheck_transients']['update_plugins']->ran_wp_release_updater_conditional );
		self::assertArrayHasKey( 'target/target.php', $GLOBALS['ran_booster_recheck_transients']['update_plugins']->response );
	}

	public function test_purging_an_expired_credential_clears_conditional_etags(): void {
		$GLOBALS['ran_booster_recheck_transients']['update_plugins'] = (object) array(
			'ran_wp_release_updater_conditional' => array( 'target/target.php' => array( 'etag' => '"p-etag"' ) ),
		);
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'purge_expired_credentials' )->willReturn( array( 'gh' => array( 'expired-id' ) ) );
		$observations = $this->createStub( CredentialExpiryObservationStore::class );
		$observations->method( 'clear' )->willThrowException( new \RuntimeException( 'CAS contention' ) );
		$profiles           = new InMemoryPublicRepositoryLookupProfileStore();
		$profiles->profiles = array( 'gh' => 'expired-id' );
		$evidence           = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::once() )->method( 'bump_profile_generation' )->with( 'gh', 'expired-id' );
		$evidence->expects( self::once() )->method( 'bump_provider_generation' )->with( 'gh' );
		( new CredentialSelfDestructPurger( $secrets, $observations, $profiles, $evidence ) )->purge();

		self::assertNull( $profiles->get( 'gh' ) );
		self::assertObjectNotHasProperty( 'ran_wp_release_updater_conditional', $GLOBALS['ran_booster_recheck_transients']['update_plugins'] );
	}

	/** @return iterable<string, array{array<string, mixed>, array{version: string, at: string}|null, 2?: string}> */
	public static function observations(): iterable {
		$at    = '2026-11-13 10:00:00';
		$cases = array(
			'newer release'                           => array( '{"relationship":"newer","candidate_version":"1.2.0"}', '1.2.0' ),
			'updater newer prerelease than installed' => array( '{"relationship":"newer","candidate_version":"1.2.0-dev"}', '1.2.0-dev', '1.2.0-alpha' ),
			'updater older prerelease than installed' => array( '{"relationship":"newer","candidate_version":"1.2.0-alpha"}', null, '1.2.0-dev' ),
			'normalized same version as installed'    => array( '{"relationship":"newer","candidate_version":"1.0.0"}', null, '1.0' ),
			'unsupported build metadata'              => array( '{"relationship":"newer","candidate_version":"1.2.0+build.1"}', null, '1.0.0' ),
			'unsupported build metadata without installed version' => array( '{"relationship":"newer","candidate_version":"1.2.0+build.1"}', null ),
			'invalid installed version'               => array( '{"relationship":"newer","candidate_version":"1.2.0"}', null, '1.0.0+local' ),
			'same release'                            => array( '{"relationship":"same","candidate_version":"1.0.0"}', null ),
			'no version'                              => array( '{"relationship":"newer"}', null ),
			'unsafe version'                          => array( '{"relationship":"newer","candidate_version":"<b>1</b>"}', null ),
			'malformed facts'                         => array( 'not json', null ),
		);
		foreach ( $cases as $label => $case ) {
			$expected = null !== $case[1] ? array(
				'version' => $case[1],
				'at'      => $at,
			) : null;
			$args     = array(
				array(
					'sort_at' => $at,
					'facts'   => $case[0],
				),
				$expected,
			);
			if ( array_key_exists( 2, $case ) ) {
				$args[] = $case[2];
			}
			yield $label => $args;
		}
	}

	/**
	 * @param array<string, mixed> $record
	 * @param array{version: string, at: string}|null $expected
	 */
	#[DataProvider( 'observations' )]
	public function test_past_observation_reads_only_a_newer_release_from_activity_facts( array $record, ?array $expected, ?string $installed_version = null ): void {
		$actual = null === $installed_version
			? PastReleaseObservation::from_record( $record )
			: PastReleaseObservation::from_record( $record, $installed_version );
		self::assertSame( $expected, $actual );
	}
}
