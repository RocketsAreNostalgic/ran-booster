<?php
/**
 * Isolation tests for Create/Edit canonical form actions and POST-time PRG release notice suppression (#2706).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once dirname( __DIR__, 2 ) . '/Support/WPError.php';
require_once dirname( __DIR__, 2 ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\{After, Before, DataProvider};
use PHPUnit\Framework\TestCase;
use RAN\{AdoptionIdentity, ManagedRepository, PackageSource, Plugin, Theme};
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Admin\{PackageAdminController, PackagePagePresenter};
use RAN\Deployment\DeploymentPolicy;
use RAN\Tests\Admin\ReleaseManagement\Support\{PackageProjection, ProspectiveReleaseFacadeDouble, ReleaseManagementFixture, ReleaseTrackingFacadeDouble};
use RAN\Tests\Support\DomXPathTrait;

/** Verifies clean canonical form actions on create/edit views and POST suppression of stale release PRG notices. */
final class CreatePostSourceAndNoticeIsolationTest extends TestCase {
	use DomXPathTrait;

	/** @var array<string, mixed> */
	private array $saved_server = array();

	#[Before]
	public function set_up_state(): void {
		$this->saved_server = array_combine( array( 'REQUEST_METHOD', 'REQUEST_URI' ), array( $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['REQUEST_URI'] ?? null ) );
		$this->reset_state();
	}

	#[After]
	public function tear_down_state(): void {
		$this->reset_state();
		foreach ( $this->saved_server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
	}

	private function reset_state(): void {
		ReleaseManagementFixture::reset_word_press();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			PackagePagePresenter::record_install_subdirectory_error( $type, null );
			PackagePagePresenter::record_install_lookup_result( $type, null );
			PackageAdminController::record_branch_field_result( 'create:' . $type, null );
			PackageAdminController::record_branch_field_result( 'edit:' . $type, null );
			PackageAdminController::record_form_field_errors( 'create:' . $type, array() );
			PackageAdminController::record_form_field_errors( 'edit:' . $type, array() );
		}
		unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_nonce_valid'], $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] );
	}

	/** @return iterable<string, array{'plugin'|'theme'}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
	}

	#[DataProvider( 'package_types' )]
	public function test_create_and_edit_forms_render_canonical_actions_excluding_stale_release_query_params( string $type ): void {
		$edit_slug   = 'plugin' === $type ? 'ran-booster-plugins' : 'ran-booster-themes';
		$create_slug = $edit_slug . '-create';
		$connect_id  = 'plugin' === $type ? 'acme-plugin/acme-plugin.php' : 'acme-theme';
		$pkg_id      = 'plugin' === $type ? 'example-plugin/example-plugin.php' : 'example-theme';
		$return_args = array_combine( array( 'return_type', 'return_s' ), array( $type, 'alpha beta' ) );

		foreach ( array(
			array( $create_slug, '', 'create', '', null, 'ran-booster-package-create-form', array( $create_slug, null, null ) ),
			array( $create_slug, '', 'create', $connect_id, $return_args, 'ran-booster-package-create-form', array( $create_slug, $connect_id, 'alpha beta' ) ),
			array( $edit_slug, $pkg_id, 'edit', '', $return_args, 'ran-booster-package-edit-form', array( $edit_slug, $pkg_id, 'alpha beta' ) ),
		) as [$page, $stale_pkg, $mode, $connect, $ret, $form_id, $expected] ) {
			$query                  = array_combine( array( 'page', 'ran_booster_release_result', 'ran_booster_release_success', 'ran_booster_release_type', 'ran_booster_release_package', 'ran_booster_release_channel', 'ran_booster_release_result_nonce' ), array( $page, 'package_asset_missing', '0', $type, $stale_pkg, 'stable', 'stale-nonce' ) ) + ( '' !== $stale_pkg ? array( 'package' => $stale_pkg ) : array() );
			$_GET                   = $query;
			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $query );
			$nodes                  = self::dom_xpath( $this->render_view( $mode, $type, $connect, $ret ) )->query( sprintf( '//form[@id="%s"]', $form_id ) );
			self::assertInstanceOf( \DOMNodeList::class, $nodes );
			$form = $nodes->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $form );
			$action = $form->getAttribute( 'action' );
			$parsed = $this->query_params( $action );
			self::assertStringNotContainsString( 'ran_booster_release_', $action );
			self::assertSame( $expected, array( $parsed['page'] ?? null, $parsed[ 'create' === $mode ? 'connect' : 'package' ] ?? null, $parsed['return_s'] ?? null ) );
		}
	}

	public function test_requested_result_suppresses_stale_release_notice_on_post_while_preserving_get_reload(): void {
		$prospective                     = new ProspectiveReleaseFacadeDouble();
		$prospective->results['install'] = ProspectiveReleaseResult::failure( 'package_asset_missing', array() );
		$controls                        = ReleaseManagementFixture::controls( prospective: $prospective );
		$install_req                     = array_combine( array( 'expected_type', 'ran_booster', 'release_id', 'release_tag', 'release_fingerprint', 'release_channel', 'ran_booster_release_install_nonce' ), array( 'plugin', array_combine( array( 'action', 'provider', 'repository', 'deployment_policy' ), array( 'install-plugin', 'gh', 'owner/example', 'manual' ) ), 'rel-1', 'v1.0.0', 'v2:' . str_repeat( 'a', 64 ), 'stable', 'nonce-for-' . $prospective->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ) ) );
		$_GET                            = $this->query_params( $controls->process_prospective_install_redirect( $install_req ) );
		self::assertSame( 'package_asset_missing', $_GET['ran_booster_release_result'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Asserting test fixture query.

		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertStringContainsString( 'package_asset_missing', self::capture( static fn () => $controls->render_operation_notice() ) );
		foreach ( array( 'POST', 'post', ' POST ' ) as $method ) {
			$_SERVER['REQUEST_METHOD'] = $method;
			self::assertSame( '', self::capture( static fn () => $controls->render_operation_notice() ), $method );
		}

		// Verify Edit advanced source section also suppresses stale GET PRG results on POST.
		$status        = ReleaseManagementFixture::status( 'release_asset', 'plugin' );
		$edit_controls = ReleaseManagementFixture::controls( new ReleaseTrackingFacadeDouble( $status ) );
		$package       = new PackageProjection( 'release_asset', 'plugin' );
		$_POST         = array_combine( array( 'expected_type', 'expected_identifier', 'expected_source_revision', '_wpnonce' ), array( 'plugin', $status->identifier(), (string) $status->source_revision(), 'invalid-nonce' ) );
		try {
			$edit_controls->handle_refresh();
			self::fail( 'Expected redirect exception.' );
		} catch ( \RuntimeException ) {
			$_GET = $this->query_params( (string) ( $GLOBALS['ran_booster_release_management_test_redirect'] ?? '' ) );
		}
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		self::assertStringContainsString( 'data-feedback-key="invalid_request"', self::capture( static fn () => $edit_controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() ) ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		self::assertStringNotContainsString( 'data-feedback-key="invalid_request"', self::capture( static fn () => $edit_controls->render_advanced_source_section( 'edit', 'plugin', 'release_asset', $package, $package->settings_url() ) ) );
	}

	/** @return array<int|string, mixed> */
	private function query_params( string $url ): array {
		$parsed = wp_parse_url( $url );
		parse_str( is_array( $parsed ) && is_string( $parsed['query'] ?? null ) ? $parsed['query'] : '', $query );
		return $query;
	}

	private static function capture( callable $callback ): string {
		ob_start();
		$callback();
		return (string) ob_get_clean();
	}

	/** @param array<string, string>|null $package_return_args */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Included view reads $package_return_args.
	private function render_view( string $mode, string $type, string $connect_identifier = '', ?array $package_return_args = null ): string {
		$package_view              = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$provider                  = array_fill_keys( array( 'available', 'browse', 'list_branches', 'deploy', 'webhooks' ), true ) + array_fill_keys( array( 'credentialed_public_browse', 'provider_default_public_lookup_profile' ), false ) + array_combine( array( 'code', 'label', 'owner_label', 'repository_url_base', 'credentials_url', 'default_credential_id', 'public_lookup', 'credential_profiles' ), array( 'gh', 'GitHub', 'Owner', 'https://github.com/', 'admin.php?page=ran-booster&tab=gh&view=credentials', '', null, array() ) );
		$package_provider_settings = array_combine( array( 'default_provider', 'providers' ), array( 'gh', array( $provider ) ) );
		if ( 'create' === $mode ) {
			$choice          = array_fill_keys( array( 'repository', 'suggest_provider', 'suggest_repository', 'working_copy' ), '' ) + array_combine( array( 'identifier', 'name', 'provider', 'eligible' ), array( $connect_identifier, 'Acme', 'gh', true ) );
			$connect_choices = '' === $connect_identifier ? null : array_combine( array( 'managed', 'choices' ), array( array(), array( $choice ) ) );
			ob_start();
			require dirname( __DIR__, 3 ) . '/views/packages/create.php';
			return (string) ob_get_clean();
		}
		$package = 'plugin' === $type
			? Plugin::from_wp_array( 'example-plugin/example-plugin.php', array_combine( array( 'Name', 'Version' ), array( 'Example', '1.0.0' ) ) )
			: new class( 'example-theme' ) extends Theme {
				public function __construct( string $s = '' ) {
					$this->stylesheet = $s;
					$this->name       = 'Example';
					$this->version    = '1.0.0';
				}
			};
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( PackageSource::BRANCH, 1 );
		$package->set_adoption_token( AdoptionIdentity::create( 'gh', '42' ) );
		$package_source         = array_combine( array( 'choices', 'advanced_sections', 'deployed_commit' ), array( array(), array(), 'abcdef1' ) );
		$package_working_copy   = false;
		$package_confirm_action = null;
		ob_start();
		require dirname( __DIR__, 3 ) . '/views/packages/edit.php';
		return (string) ob_get_clean();
	}
}
