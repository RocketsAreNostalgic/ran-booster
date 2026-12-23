<?php
/**
 * Unified PackageStatusProjection readiness, vocabulary parity, list/edit row rendering, and UTC site-time tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\{BulkPackageAction, BulkPackageActionFailure, BulkPackageActionService, PackagePagePresenter, PackageStatusProjection, ProviderRepositoryRowsNormalizer};
use RAN\Deployment\{DeploymentAttempt, DeploymentCoordinator, DeploymentPolicy, RepositoryBranchCheckEvidenceStore};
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
		self::assertSame( array( 'Credential unavailable', 'error', false, 'Public; credential missing' ), array( $pub_row['prominent_status']['label'] ?? null, $pub_row['prominent_status']['tone'] ?? null, $pub_row['reinstall_can_run'], $pub_row['access_label'] ) );
		self::assertStringContainsString( 'this repository cannot be updated.', (string) $pub_row['status_line'] );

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
			$q = $service->execute( $this->bulk_action( 'queue-update', $blocked ) );
			self::assertSame( array( 0, array( 'credential_unavailable' => 1 ) ), array( $q->queued, $q->skipped_by_reason ), $id );
		}
		self::assertSame( array( 1, array() ), array( $service->execute( $this->bulk_action( 'policy-disabled', $missing_prov ) )->changed, $service->execute( $this->bulk_action( 'policy-disabled', $missing_prov ) )->skipped_by_reason ) );
		self::assertSame( 1, $service->execute( $this->bulk_action( 'policy-disabled', $public_missing ) )->changed );
		foreach ( array( 'policy-manual', 'policy-automatic', 'queue-update' ) as $op ) {
			$r = $service->execute( $this->bulk_action( $op, $missing_prov ) );
			self::assertSame( array( 0, 0, array( 'provider_unavailable' => 1 ) ), array( $r->changed, $r->queued, $r->skipped_by_reason ), $op );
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

	#[DataProvider( 'package_types' )]
	public function test_list_rows_render_subfolder_release_tracks_version_without_commit_and_last_checks( string $type ): void {
		$presenter   = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$provider    = $this->provider_row( true, true, true, array( $this->cred_profile( 'cred-1', 'Deploy Token' ) ) );
		$branch_sub  = $this->make_package( $type, 'plugin' === $type ? 'sub/sub.php' : 'sub-theme', 'Branch Sub', branch: 'main', subdirectory: 'packages/' . $type, version: '2.4.1', credential_id: 'cred-1' );
		$branch_root = $this->make_package( $type, 'plugin' === $type ? 'root/root.php' : 'root-theme', 'Branch Root', branch: 'develop', version: '1.3.0' );
		$rel_stable  = $this->make_package( $type, 'plugin' === $type ? 'rs/rs.php' : 'rs-theme', 'Rel Stable', source: PackageSource::RELEASE_ASSET, version: '3.0.0' );
		$rel_preview = $this->make_package( $type, 'plugin' === $type ? 'rp/rp.php' : 'rp-theme', 'Rel Preview', source: PackageSource::RELEASE_ASSET, version: '3.1.0-beta.1' );
		$succeeded   = DeploymentAttempt::from_database( array_combine( array( 'id', 'correlation_id', 'source', 'operation', 'package_type', 'package_slug', 'package_source', 'package_source_revision', 'release_identity', 'provider', 'provider_repository_id', 'requested_ref', 'resolved_ref', 'delivery_id', 'delivery_digest', 'state', 'mutation_started_at', 'outcome_code', 'request_json', 'created_at', 'finished_at', 'resolved_at', 'resolved_by' ), array( 9, str_repeat( 'a', 32 ), 'manual', 'update', $type, 'sub', 'branch', 1, null, 'gh', 'repo-1', 'main', 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2', null, null, 'succeeded', '2026-07-19 00:00:00', 'deployed', '{"repository":"owner/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"sub","subdirectory":"packages/' . $type . '","deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}', '2026-07-19 00:00:00', '2026-07-19 00:00:05', null, null ) ) );
		$sub_id      = (string) $branch_sub->get_identifier();
		$stable_id   = (string) $rel_stable->get_identifier();
		$html        = $this->render_index(
			$presenter,
			array( $branch_sub, $branch_root, $rel_stable, $rel_preview ),
			array( $provider ),
			array_combine(
				array( 'items', 'unavailable' ),
				array(
					array(
						$sub_id    => array_combine( array( 'latest', 'last_successful', 'check' ), array( $succeeded, $succeeded, null ) ),
						$stable_id => array_combine( array( 'latest', 'last_successful', 'check' ), array( null, null, array_combine( array( 'available', 'latest', 'observation', 'earlier', 'earlier_observation' ), array( true, array_combine( array( 'id', 'sort_at', 'status', 'reason', 'message' ), array( 42, '2026-07-24 20:00:00', 'ok', 'current', 'Release check passed.' ) ), null, null, null ) ) ) ),
					),
					false,
				)
			),
			array(
				$stable_id                              => array_combine( array( 'channel', 'status', 'badges' ), array( 'stable', 'Version 3.0.0 is installed. No newer eligible release was found.', array() ) ),
				(string) $rel_preview->get_identifier() => array_combine( array( 'channel', 'status', 'badges' ), array( 'prerelease', 'Version 3.1.0-beta.1 is installed. No newer eligible release was found.', array() ) ),
			),
			array(
				$sub_id                                 => array_combine( array( 'outcome', 'checked_at' ), array( 'credential_rejected', '2026-07-20T12:30:00Z' ) ),
				(string) $branch_root->get_identifier() => null,
			)
		);

		self::assertMatchesRegularExpression( '/<span>Branch · main<\/span><\/span>\s*<span [^>]*data-ran-booster-badge-intent="none">packages\/' . preg_quote( $type, '/' ) . '<\/span>\s*<\/p>/s', $html );
		self::assertMatchesRegularExpression( '/<span>Branch · develop<\/span><\/span>\s*<\/p>/s', $html );
		self::assertStringContainsString( '<span>Releases · Stable track</span>', $html );
		self::assertStringContainsString( '<span>Releases · Preview track</span>', $html );
		self::assertStringContainsString( '<dd>2.4.1</dd>', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-context="Installed: main @ a1b2c3d"', $html );
		self::assertStringNotContainsString( 'a1b2c3d', (string) preg_replace( '/data-reinstall-confirm-context="[^"]*"/', '', $html ) );
		self::assertStringContainsString( '<time datetime="2026-07-20T12:30:00Z">July 20, 2026 12:30 pm</time> — The Git provider rejected the credential &quot;Deploy Token&quot;. Replace or update it.', $html );
		self::assertDoesNotMatchRegularExpression( '/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/', (string) preg_replace( '/<[^>]+>/', '', $html ) );
		self::assertStringContainsString( 'No check recorded', $html );
		self::assertStringContainsString( '<time datetime="2026-07-19T00:00:05Z">July 19, 2026 12:00 am</time>', $html );
		self::assertStringContainsString( '<time datetime="2026-07-24T20:00:00Z">July 24, 2026 8:00 pm</time>', $html );
	}

	public function test_unowned_credential_screening_status_lines_and_immutability_warnings_on_list_and_edit(): void {
		$provider = $this->provider_row( true, true, true, array( $this->cred_profile( 'default-cred', 'Shared Org Secret' ) ), 'default-cred' );
		$priv     = $this->make_package( 'plugin', 'priv/priv.php', 'Priv', is_private: true );
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$screened = PackageStatusProjection::list_row( $priv, PackagePagePresenter::plugin(), $provider, array(), array(), array(), array(), false, false, false, array_combine( array( 'outcome', 'checked_at' ), array( 'credential_rejected', '2026-07-20T12:30:00Z' ) ), null, array(), false );
		self::assertStringNotContainsString( 'Shared Org Secret', (string) $screened['branch_check']['message'] );
		self::assertStringContainsString( 'The Git provider rejected the selected credential.', (string) $screened['branch_check']['message'] );
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;

		// Decision 5 status lines & release immutability warning on list_row, rendered index, and edit().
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
		self::assertSame( 'Manual: use Reinstall when you\'re ready.', $row_for( $man, PackagePagePresenter::plugin() )['status_line'] );
		self::assertSame( 'Working copy: Booster never overwrites these files. Updates are off.', $row_for( $man, PackagePagePresenter::plugin(), array(), true )['status_line'] );

		$ext_bad = array_combine( array( 'channel', 'status', 'badges', 'latest_version', 'publication_immutable', 'provenance_verified' ), array( 'stable', 'Update 1.2.0 available.', array(), '1.2.0', false, false ) );
		self::assertSame( 'Automatic won\'t install 1.2.0: the release isn\'t immutable.', $row_for( $rel, PackagePagePresenter::plugin(), $ext_bad )['release_not_immutable_warning']['message'] ?? null );
		self::assertNull( $row_for( $rel, PackagePagePresenter::plugin(), array_replace( $ext_bad, array( 'publication_immutable' => null, 'provenance_verified' => null ) ) )['release_not_immutable_warning'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact override.
		$html = $this->render_index( PackagePagePresenter::plugin(), array( $rel ), array( $provider ), array_combine( array( 'items', 'unavailable' ), array( array(), false ) ), array( 'r/r.php' => $ext_bad ), array() );
		self::assertStringContainsString( 'data-ran-booster-release-not-immutable-warning', $html );
		self::assertStringContainsString( PackageStatusProjection::IMMUTABLE_RELEASES_DOCS_URL, $html );

		$prov_cfg = array_combine( array( 'default_provider', 'providers' ), array( 'gh', array( $provider ) ) );
		$src      = static fn ( ?bool $imm ): array => array_combine( array( 'current', 'selected', 'unavailable', 'release_summary' ), array( 'release_asset', 'release_asset', false, array_combine( array( 'installed_version', 'latest_version', 'channel', 'update_available', 'publication_immutable', 'provenance_verified' ), array( '1.0.0', '1.4.0', 'stable', true, $imm, $imm ) ) ) );
		self::assertSame( 'Automatic won\'t install 1.4.0: the release isn\'t immutable.', PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov_cfg, null, $src( false ), false )['release_not_immutable_warning']['message'] ?? null );
		self::assertNull( PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov_cfg, null, $src( null ), false )['release_not_immutable_warning'] );
		self::assertNull( PackageStatusProjection::edit( $rel, PackagePagePresenter::plugin(), $prov_cfg, null, $src( false ), false, array(), array( 'deployment_policy' => 'manual' ) )['release_not_immutable_warning'] );
	}

	public function test_site_time_html_utc_parsing_validation_and_activity_overview_rendering(): void {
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

			// Overview and Activity views render site-formatted timestamps with UTC datetime attributes.
			$overview_dashboard_section = 'activity';
			$onboarding                 = array_combine( array( 'activity_url', 'activity' ), array( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity', array_combine( array( 'available', 'records' ), array( true, array( array_combine( array( 'status', 'sort_at', 'operation' ), array( 'succeeded', '2026-11-21 16:33:07', 'branch.check' ) ) ) ) ) ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/overview-dashboard.php';
			self::assertStringContainsString( '<time class="ran-booster-overview-activity__time" datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>', (string) ob_get_clean() );

			$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
			$deployment_activity  = array_combine( array( 'unavailable', 'items', 'package_settings_urls', 'package_names' ), array( false, array( array_combine( array( 'id', 'activity_record_id', 'record_source', 'state', 'operation', 'package_type', 'package_slug', 'provider', 'provider_label', 'source', 'correlation_id', 'requested_ref', 'resolved_ref', 'created_at', 'mutation_started_at', 'finished_at', 'resolved_at', 'resolved_by' ), array( 11, 11, 'deployment', 'succeeded', 'deploy', 'plugin', 'acme/acme.php', 'gh', 'GitHub', 'manual', 'corr-11', 'main', 'abcdef1', '2026-11-21 16:33:07', '2026-11-21 16:33:10', '2026-11-21 16:34:07', '2026-11-21 17:00:00', 7 ) ) ), array(), array() ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$attempts_html = (string) ob_get_clean();
			self::assertStringContainsString( '<time datetime="2026-11-21T16:33:07Z">Nov 21, 2026 11:33</time>', $attempts_html );
			self::assertStringContainsString( 'Resolved <time datetime="2026-11-21T17:00:00Z">Nov 21, 2026 12:00</time> by user #7', $attempts_html );
			unset( $overview_dashboard_section, $onboarding, $troubleshooting_base, $deployment_activity );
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
		mkdir( $this->temp_dir, 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Temp fixture.
		chmod( $this->temp_dir, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Temp fixture.
		$secrets = new SecretsFile( $this->temp_dir . '/secrets.json', array(), $policies, new InMemorySiteKeyStore( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ), new EncryptedSecretsEnvelopeCodec() );
		$lock    = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'bulk-lock' );
		$lock->method( 'release' )->willReturn( true );
		return new BulkPackageActionService( $plugins, $themes, $providers, $secrets, $this->createStub( DeploymentCoordinator::class ), $lock );
	}
}
