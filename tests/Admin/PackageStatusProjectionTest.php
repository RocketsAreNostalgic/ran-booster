<?php
/**
 * Unified PackageStatusProjection readiness, vocabulary parity, credential screening, immutability, and UTC time tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\{BulkPackageAction, BulkPackageActionFailure, BulkPackageActionService, PackagePagePresenter, PackageStatusProjection, ProviderRepositoryRowsNormalizer};
use RAN\Deployment\{DeploymentCoordinator, DeploymentPolicy, RepositoryBranchCheckEvidenceStore};
use RAN\{AdoptionIdentity, Package, PackageSource, Plugin, Theme};
use RAN\RepositoryProvider\{ProviderCode, ProviderRegistry, ProviderSecretPolicyCatalog};
use RAN\Secrets\{EncryptedSecretsEnvelopeCodec, SecretsFile};
use RAN\Storage\{PluginNotFound, PluginRepository, ThemeNotFound, ThemeRepository};
use RAN\Tests\Admin\Support\PackageStatusProjectionTestCase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\WordPress\WordPressUpdaterLock;

final class PackageStatusProjectionTest extends PackageStatusProjectionTestCase {

	public function test_credential_and_provider_readiness_matches_across_list_reinstall_and_bulk(): void {
		$provider        = $this->provider_row( true, true, true, array( $this->cred_profile( 'cred-ok', 'Valid credential' ) ) );
		$anon_public     = $this->make_package( 'plugin', 'anon/anon.php', 'Anonymous Public', is_private: false );
		$public_missing  = $this->make_package( 'plugin', 'pub-cred/pub-cred.php', 'Public Missing Cred', is_private: false, credential_id: 'cred-missing' );
		$private_missing = $this->make_package( 'plugin', 'priv/priv.php', 'Private Missing Cred', is_private: true );
		$unknown_privacy = $this->make_package( 'plugin', 'unk/unk.php', 'Unknown Privacy', is_private: null );
		$missing_prov    = $this->make_package( 'plugin', 'off/off.php', 'Offline Provider', provider_code: 'missing', is_private: false );

		self::assertFalse( PackageStatusProjection::requires_credential( $anon_public ) );
		self::assertTrue( PackageStatusProjection::readiness( $anon_public, $provider )['credential_available'] );
		self::assertNull( PackageStatusProjection::readiness( $anon_public, $provider )['blocking_reason'] );
		self::assertTrue( PackagePagePresenter::reinstall_eligibility( $anon_public, $provider, null )['can_run'] );

		foreach ( array( $public_missing, $private_missing, $unknown_privacy ) as $blocked ) {
			self::assertTrue( PackageStatusProjection::requires_credential( $blocked ) );
			$readiness = PackageStatusProjection::readiness( $blocked, $provider );
			self::assertFalse( $readiness['credential_available'] );
			self::assertSame( 'credential_unavailable', $readiness['blocking_reason'] );
			self::assertFalse( PackagePagePresenter::reinstall_eligibility( $blocked, $provider, null )['can_run'] );
		}

		$pub_row = PackageStatusProjection::list_row( $public_missing, PackagePagePresenter::plugin(), $provider, array(), array(), array(), array(), false, false, false, null, null, array(), true );
		self::assertArrayHasKey( 'prominent_status', $pub_row );
		self::assertIsArray( $pub_row['prominent_status'] );
		self::assertSame(
			array( 'Credential unavailable', 'error', false, 'Public; credential missing' ),
			array( $pub_row['prominent_status']['label'], $pub_row['prominent_status']['tone'], $pub_row['reinstall_can_run'], $pub_row['access_label'] )
		);

		// BulkPackageActionService enforces exact readiness parity and #1176 policy-disabled exception.
		$service = $this->bulk_service( array( $anon_public, $public_missing, $private_missing, $unknown_privacy, $missing_prov ) );
		self::assertSame( 1, $service->execute( $this->bulk_action( 'policy-manual', $anon_public ) )->changed );
		foreach ( array( $public_missing, $private_missing, $unknown_privacy ) as $blocked ) {
			$id = (string) $blocked->get_identifier();
			try {
				$service->execute( $this->bulk_action( 'policy-manual', $blocked ) );
				self::fail( 'Expected BulkPackageActionFailure for ' . $id );
			} catch ( BulkPackageActionFailure $failure ) {
				self::assertSame( 'credential_unavailable', $failure->reason, $id );
			}
			$queued = $service->execute( $this->bulk_action( 'queue-update', $blocked ) );
			self::assertSame( array( 0, array( 'credential_unavailable' => 1 ) ), array( $queued->queued, $queued->skipped_by_reason ), $id );
		}
		$disabled_missing = $service->execute( $this->bulk_action( 'policy-disabled', $missing_prov ) );
		self::assertSame( array( 1, array() ), array( $disabled_missing->changed, $disabled_missing->skipped_by_reason ) );
		self::assertSame( 1, $service->execute( $this->bulk_action( 'policy-disabled', $public_missing ) )->changed );
		foreach ( array( 'policy-manual', 'policy-automatic', 'queue-update' ) as $op ) {
			$result = $service->execute( $this->bulk_action( $op, $missing_prov ) );
			self::assertSame( array( 0, 0, array( 'provider_unavailable' => 1 ) ), array( $result->changed, $result->queued, $result->skipped_by_reason ), $op );
		}
	}

	public function test_shared_vocabulary_matches_provider_repository_rows_normalizer(): void {
		$projected = ( new ProviderRepositoryRowsNormalizer() )->project(
			array(
				array_combine( array( 'repository_id', 'target', 'url', 'source', 'sources', 'deployment_policies', 'package_references' ), array( '101', 'owner/example', 'https://github.com/owner/example', 'release_asset', array( 'release_asset' ), array_combine( array( 'automatic', 'manual', 'disabled' ), array( 1, 0, 0 ) ), array( 'example/example.php' ) ) ),
				array_combine( array( 'repository_id', 'target', 'url', 'source', 'sources', 'deployment_policies', 'package_references' ), array( '102', 'owner/branch-repo', 'https://github.com/owner/branch-repo', 'branch', array( 'branch' ), array_combine( array( 'automatic', 'manual', 'disabled' ), array( 0, 1, 0 ) ), array( 'branch/branch.php' ) ) ),
			),
			'gh',
			'GitHub',
			'GitHub webhooks',
			'GitHub secret',
			'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			true,
			array_combine( array( 'by_id', 'by_repository' ), array( array(), array() ) ),
			null,
			'',
			static fn (): string => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories',
			null
		);
		$rows      = array_values( $projected['rows'] );
		self::assertSame( PackageStatusProjection::source_label( PackageSource::RELEASE_ASSET ), $rows[0]['source_label'] );
		self::assertSame( PackageStatusProjection::source_label( PackageSource::RELEASE_ASSET ), $rows[0]['management_label'] );
		self::assertSame( array( PackageStatusProjection::policy_label( DeploymentPolicy::AUTOMATIC ), PackageStatusProjection::policy_tone( DeploymentPolicy::AUTOMATIC ) ), array( $rows[0]['policies'][0]['label'], $rows[0]['policies'][0]['tone'] ) );
		self::assertSame( PackageStatusProjection::source_label( PackageSource::BRANCH ), $rows[1]['source_label'] );
		self::assertSame( array( PackageStatusProjection::policy_label( DeploymentPolicy::MANUAL ), PackageStatusProjection::policy_tone( DeploymentPolicy::MANUAL ) ), array( $rows[1]['policies'][0]['label'], $rows[1]['policies'][0]['tone'] ) );
	}

	public function test_unowned_credential_screening_status_lines_and_immutability_warnings_on_list_and_edit(): void {
		$provider = $this->provider_row( true, true, true, array( $this->cred_profile( 'default-cred', 'Shared Org Secret' ) ), 'default-cred' );
		$priv     = $this->make_package( 'plugin', 'priv/priv.php', 'Priv', is_private: true );
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$screened = PackageStatusProjection::list_row( $priv, PackagePagePresenter::plugin(), $provider, array(), array(), array(), array(), false, false, false, array_combine( array( 'outcome', 'checked_at' ), array( 'credential_rejected', '2026-07-20T12:30:00Z' ) ), null, array(), false );
		self::assertStringNotContainsString( 'Shared Org Secret', (string) $screened['branch_check']['message'] );
		self::assertStringContainsString( 'The Git provider rejected the selected credential.', (string) $screened['branch_check']['message'] );
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;

		// Policy status lines & release immutability warning on list_row and edit().
		$dis_p = $this->make_package( 'plugin', 'off/off.php', 'Off P' );
		$dis_p->set_deployment_policy( DeploymentPolicy::DISABLED );
		$dis_t = $this->make_package( 'theme', 'off-t', 'Off T' );
		$dis_t->set_deployment_policy( DeploymentPolicy::DISABLED );
		$man = $this->make_package( 'plugin', 'm/m.php', 'Man' );
		$rel = $this->make_package( 'plugin', 'r/r.php', 'Rel', source: PackageSource::RELEASE_ASSET, source_revision: 2 );
		$rel->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$row_for = static fn ( Package $p, PackagePagePresenter $pr, array $ext = array(), bool $wc = false ): array => PackageStatusProjection::list_row( $p, $pr, $provider, array(), array(), $ext, array(), false, false, $wc, null, null, array(), true );
		self::assertSame( 'Updates are off for this plugin.', $row_for( $dis_p, PackagePagePresenter::plugin() )['status_line'] );
		self::assertSame( 'Updates are off for this theme.', $row_for( $dis_t, PackagePagePresenter::theme() )['status_line'] );
		self::assertSame( 'Working copy: Booster never overwrites these files. Updates are off.', $row_for( $man, PackagePagePresenter::plugin(), array(), true )['status_line'] );

		$ext_bad     = array_combine( array( 'channel', 'status', 'badges', 'latest_version', 'publication_immutable', 'provenance_verified' ), array( 'stable', 'Update 1.2.0 available.', array(), '1.2.0', false, false ) );
		$list_result = $row_for( $rel, PackagePagePresenter::plugin(), $ext_bad );
		self::assertIsArray( $list_result['release_not_immutable_warning'] );
		self::assertArrayHasKey( 'message', $list_result['release_not_immutable_warning'] );
		self::assertSame( 'Automatic won\'t install 1.2.0: the release isn\'t immutable.', $list_result['release_not_immutable_warning']['message'] );
		self::assertNull( $row_for( $rel, PackagePagePresenter::plugin(), array_replace( $ext_bad, array( 'publication_immutable' => null, 'provenance_verified' => null ) ) )['release_not_immutable_warning'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact override.

		$prov_cfg = array_combine( array( 'default_provider', 'providers' ), array( 'gh', array( $provider ) ) );
		$src      = static fn ( ?bool $imm ): array => array_combine( array( 'current', 'selected', 'unavailable', 'release_summary' ), array( 'release_asset', 'release_asset', false, array_combine( array( 'installed_version', 'latest_version', 'channel', 'update_available', 'publication_immutable', 'provenance_verified' ), array( '1.0.0', '1.4.0', 'stable', true, $imm, $imm ) ) ) );
		$edit_bad = PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov_cfg, null, $src( false ), false );
		self::assertIsArray( $edit_bad['release_not_immutable_warning'] );
		self::assertArrayHasKey( 'message', $edit_bad['release_not_immutable_warning'] );
		self::assertSame( 'Automatic won\'t install 1.4.0: the release isn\'t immutable.', $edit_bad['release_not_immutable_warning']['message'] );
		self::assertNull( PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov_cfg, null, $src( null ), false )['release_not_immutable_warning'] );
		self::assertNull( PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov_cfg, null, $src( false ), false, array(), array( 'deployment_policy' => 'manual' ) )['release_not_immutable_warning'] );
	}

	public function test_site_time_html_utc_parsing_validation_and_escaping(): void {
		$prev_tz   = $GLOBALS['ran_booster_test_timezone'] ?? null;
		$prev_opts = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		try {
			$GLOBALS['ran_booster_test_timezone']        = new \DateTimeZone( 'America/New_York' );
			$GLOBALS['ran_booster_storage_test_options'] = array_combine( array( 'date_format', 'time_format' ), array( 'M j, Y', 'H:i' ) );

			self::assertSame( '<time datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>', PackageStatusProjection::site_time_html( '2026-11-21T16:33:07Z' ) );
			self::assertSame( '<time class="ran-time" datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>', PackageStatusProjection::site_time_html( '2026-11-21 16:33:07', 'ran-time' ) );
			self::assertSame( '<time datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>', PackageStatusProjection::site_time_html( ( new \DateTimeImmutable( '2026-11-21T16:33:07Z' ) )->getTimestamp() ) );
			self::assertSame( 'raw &lt;text&gt;', PackageStatusProjection::site_time_html( 'raw <text>' ) );

			foreach ( array( '2026-02-30T12:00:00Z', '2026-02-30T12:00:00+02:00', '2026-02-30 12:00:00', "2026-11-21T16:33:07Z\0", "2026-11-21\0T16:33:07Z", '2026-11-21T16:33:07+15:00', '2026-11-21T16:33:07+14:30', '2026-11-21T16:33:07+02:60', '9999-12-31T23:30:00-02:00', '0001-01-01T00:30:00+02:00' ) as $invalid ) {
				self::assertNull( RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( $invalid ), $invalid );
				self::assertStringNotContainsString( '<time', PackageStatusProjection::site_time_html( $invalid ) );
			}
			self::assertNull( RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( 253402300800 ) );
			self::assertNull( RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( -62135596801 ) );
			self::assertSame( '<span class="ran-time">2026-02-30T12:00:00+02:00</span>', PackageStatusProjection::site_time_html( '2026-02-30T12:00:00+02:00', 'ran-time' ) );
		} finally {
			if ( null === $prev_tz ) {
				unset( $GLOBALS['ran_booster_test_timezone'] );
			} else {
				$GLOBALS['ran_booster_test_timezone'] = $prev_tz;
			}
			if ( null === $prev_opts ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $prev_opts;
			}
		}
	}

	/**
	 * @param array<string, mixed>|null $release_update
	 * @param array{label:string,tone:string}|null $expected_badge
	 */
	#[DataProvider( 'provide_release_list_row_outcomes' )]
	public function test_release_list_row_projects_decisive_update_outcomes_and_excludes_refusals(
		?array $release_update,
		bool $settings_linked,
		bool $working_copy,
		bool $paused,
		?array $expected_badge,
		string $expected_line_fragment,
		bool $expect_activity_link
	): void {
		$provider = $this->provider_row( true, true, true, array( $this->cred_profile( 'cred-ok', 'Valid' ) ) );
		$release  = $this->make_package( 'plugin', 'rel/rel.php', 'Rel', source: PackageSource::RELEASE_ASSET, source_revision: 2 );
		$summary  = null === $release_update ? array() : array( 'release_update' => $release_update );
		$ext_row  = array(
			'channel' => 'stable',
			'status'  => 'You have version 1.0.0. An update to 2.4.0 is available.',
			'badges'  => array(
				array(
					'label' => 'Update available',
					'tone'  => 'pending',
				),
			),
		);
		$row      = PackageStatusProjection::list_row( $release, PackagePagePresenter::plugin(), $provider, array(), $summary, $ext_row, array(), $paused, false, $working_copy, null, null, array(), $settings_linked );

		self::assertSame( $expected_badge, $row['prominent_status'] );
		self::assertStringContainsString( $expected_line_fragment, (string) $row['status_line'] );
		self::assertStringNotContainsString( 'intact', (string) $row['status_line'] );
		if ( $expect_activity_link ) {
			self::assertTrue( $row['status_line_html'] );
			self::assertStringContainsString( '<a href="', (string) $row['status_line'] );
		} else {
			self::assertStringNotContainsString( '<a ', (string) $row['status_line'] );
		}
	}

	/** @return iterable<string, array{?array<string, mixed>, bool, bool, bool, ?array{label:string,tone:string}, string, bool}> */
	public static function provide_release_list_row_outcomes(): iterable {
		yield 'failed with version' => array( array( 'state' => 'failed', 'record' => array( 'facts' => '{"offered_version":"2.4.0"}' ) ), true, false, false, array( 'label' => 'Update failed', 'tone' => 'error' ), 'Update to 2.4.0 failed. Open <a ', true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'failed without version' => array( array( 'state' => 'failed', 'record' => array( 'facts' => null ) ), true, false, false, array( 'label' => 'Update failed', 'tone' => 'error' ), 'The latest release update failed. Open <a ', true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'needs_review with version' => array( array( 'state' => 'needs_review', 'record' => array( 'facts' => '{"offered_version":"2.4.0"}' ) ), true, false, false, array( 'label' => 'Needs review', 'tone' => 'error' ), 'Update to 2.4.0 may not have finished. Check the installed version. Open <a ', true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'needs_review without version' => array( array( 'state' => 'needs_review', 'record' => array( 'facts' => null ) ), true, false, false, array( 'label' => 'Needs review', 'tone' => 'error' ), 'The latest release update may not have finished. Check the installed version. Open <a ', true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'failed keeps priority over working copy and paused without link for non-admin' => array( array( 'state' => 'failed', 'record' => array( 'facts' => '{"offered_version":"2.4.0"}' ) ), false, true, true, array( 'label' => 'Update failed', 'tone' => 'error' ), 'Update to 2.4.0 failed. Open activity for details.', false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
		yield 'refused never projects as Update failed' => array( array( 'state' => 'refused', 'record' => array( 'facts' => '{"offered_version":"2.4.0"}' ) ), true, false, false, array( 'label' => 'Update available', 'tone' => 'pending' ), 'You have version 1.0.0.', false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact provider row.
	}

	private function bulk_action( string $operation, Package $package ): BulkPackageAction {
		$id = (string) $package->get_identifier();
		return BulkPackageAction::from_input( 'plugin', array_combine( array( 'bulk_action', 'identifiers', 'adoption_tokens' ), array( $operation, array( $id ), array( hash( 'sha256', $id ) => (string) AdoptionIdentity::of( $package ) ) ) ) );
	}

	/** @param list<Package> $packages */
	private function bulk_service( array $packages ): BulkPackageActionService {
		$by_id = array();
		foreach ( $packages as $package ) {
			$by_id[ (string) $package->get_identifier() ] = $package;
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( static fn ( string $f ): Plugin => ( $by_id[ $f ] ?? null ) instanceof Plugin ? $by_id[ $f ] : throw new PluginNotFound( $f ) );
		$plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback( static fn ( array $s ): array => array_combine( array( 'selected', 'changed', 'unchanged' ), array( count( $s ), count( $s ), 0 ) ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( static fn ( string $s ): Theme => ( $by_id[ $s ] ?? null ) instanceof Theme ? $by_id[ $s ] : throw new ThemeNotFound( $s ) );
		$provider  = new ExternalFixtureProvider( 'gh' );
		$providers = new ProviderRegistry( array( $provider ) );
		$policies  = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( 'gh' ), $provider->get_credential_policy(), null );
		$temp_dir = $this->make_temp_dir( 'ran-booster-projection-test-' );
		$secrets  = new SecretsFile( $temp_dir . '/secrets.json', array(), $policies, new InMemorySiteKeyStore( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ), new EncryptedSecretsEnvelopeCodec() );
		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->method( 'release' )->willReturn( true );
		return new BulkPackageActionService( $plugins, $themes, $providers, $secrets, $this->createStub( DeploymentCoordinator::class ), $lock );
	}
}
