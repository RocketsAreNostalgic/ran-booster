<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\ManagedRepository;
use RAN\PackageSource;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class RepeatPackageViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_dashboard_test_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_dashboard_test_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_query_double_preserves_nested_wordpress_query_semantics(): void {
		$url = add_query_arg(
			array(
				'return_s' => 'Rock%26x%3D1',
				'more'     => array( 'deep' => 'a%2Bb' ),
			),
			'https://example.test/wp-admin/admin.php?nested%5Ba%5D=a%26b&nested%5Bdeep%5D%5Bv%5D=one+two~&source=existing#view'
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?nested%5Ba%5D=a%26b&nested%5Bdeep%5D%5Bv%5D=one+two%7E&source=existing&return_s=Rock%26x%3D1&more%5Bdeep%5D=a%2Bb#view',
			$url
		);
	}

	public function test_shell_breadcrumbs_render_for_create_and_edit_of_each_type(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			foreach ( array( 'create', 'edit' ) as $operation ) {
				$view                      = 'packages/' . $operation;
				$package                   = $this->package( $package_view );
				$package_provider_settings = $this->provider_settings( true );
				$explicit_provider         = false;
				$open_repository_picker    = false;
				$package_return_list       = array(
					's'        => 'release',
					'provider' => 'gh',
				);
				$package_return_args       = array(
					'return_type'     => $package_view->get_type(),
					'return_s'        => 'release',
					'return_provider' => 'gh',
				);
				$messages                  = array();
				$tabs                      = array();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/base.php';
				$html = (string) ob_get_clean();
				self::assertStringContainsString( 'page=' . $package_view->get_page_slug() . '&amp;s=release&amp;provider=gh', $html );
				self::assertStringContainsString( '>' . $package_view->get_plural_label() . '</a>', $html );
				// The branch check changes its intent in place: one icon template, after the shell.
				self::assertSame( 1, substr_count( $html, 'id="ran-booster-notice-icons"' ) );
				self::assertStringEndsWith( '</template>', $html );
				$current = 'create' === $operation ? 'Install ' . $package_view->get_singular_label() : $package->name;
				self::assertStringContainsString( 'aria-current="page">' . $current . '</span>', $html );
				if ( 'edit' === $operation ) {
					self::assertStringContainsString( 'return_type=' . $package_view->get_type(), $html );
				}
				$dom = new \DOMDocument();
				@$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Legacy DOM parser does not recognize HTML5 view elements.
				$xpath = new \DOMXPath( $dom );
				self::assertSame( 0.0, $xpath->evaluate( 'count(//summary//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6])' ), $operation );
				self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@hidden and (@role="alert" or @role="status")])' ), $operation );
			}
		}
	}

	public function test_reserved_characters_stay_inside_return_values_on_rendered_routes(): void {
		$search = 'Rock&provider=bb&page=other#frag+more';
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package                   = $this->package( $package_view );
			$package_provider_settings = $this->provider_settings( true );
			$package_return_list       = array(
				's'        => $search,
				'provider' => 'gh',
			);
			$package_return_args       = array(
				'return_type'     => $package_view->get_type(),
				'return_s'        => $search,
				'return_provider' => 'gh',
			);
			$messages                  = array();
			$tabs                      = array();
			$view                      = 'packages/edit';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/base.php';
			$html              = (string) ob_get_clean();
			$packages          = array( $package );
			$package_providers = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html                      .= (string) ob_get_clean();
			$managed_package_identifier = $package->get_identifier();
			$explicit_provider          = false;
			$open_repository_picker     = false;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$html .= (string) ob_get_clean();
			preg_match_all( '/(?:href|hx-post)="([^"]*(?:return_s|[&?]s)=([^"]*))"/', $html, $matches );
			self::assertNotEmpty( $matches[1] );
			foreach ( $matches[1] as $attribute ) {
				$url   = html_entity_decode( $attribute, ENT_QUOTES, 'UTF-8' );
				$parts = wp_parse_url( $url );
				self::assertIsArray( $parts );
				if ( str_ends_with( $parts['path'] ?? '', '/plugins.php' ) ) {
					continue;
				}
				$query = array();
				wp_parse_str( $parts['query'] ?? '', $query );
				self::assertContains( $query['page'] ?? '', array( $package_view->get_page_slug(), $package_view->get_create_page_slug() ) );
				self::assertSame( $search, $query['return_s'] ?? $query['s'] ?? null );
				self::assertNotSame( 'bb', $query['provider'] ?? null );
				self::assertArrayNotHasKey( 'fragment', $parts );
			}
		}
	}

	public function test_filtered_list_row_settings_link_carries_the_same_context(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$packages            = array( $this->package( $package_view ) );
			$package_providers   = array();
			$package_return_args = array(
				'return_type'     => $package_view->get_type(),
				'return_s'        => 'release',
				'return_provider' => 'gh',
			);
			$messages            = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'ran-wp-ui-badge is-high-intent" data-ran-booster-badge data-ran-booster-badge-intent="high"', $html );
			self::assertStringContainsString( '>Git provider unavailable</span>', $html );
			self::assertMatchesRegularExpression( '/href="[^"]*page=' . $package_view->get_page_slug() . '&amp;package=[^"]*&amp;return_type=' . $package_view->get_type() . '&amp;return_s=release&amp;return_provider=gh" class="ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline">Edit settings/', $html );
			$document = new \DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$document->loadHTML( $html );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			$xpath = new \DOMXPath( $document );
			$type  = $package_view->get_type();
			$host  = '//*[@id="ran-booster-' . $type . '-collection" and @data-ran-booster-card="' . $type . 's"]';
			$this->assert_xpath_count( 1, $xpath, $host . '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-package-collection__toolbar ")]' );
			$this->assert_xpath_count( 2, $xpath, $host . '//form[@method="get"]' );
			$this->assert_xpath_count( 1, $xpath, $host . '//form[@id="ran-booster-' . $type . '-bulk-form" and @method="POST"]' );
			$this->assert_xpath_count( 1, $xpath, $host . '//table[@data-package-type="' . $type . '"]//input[@form="ran-booster-' . $type . '-bulk-form" and @type="checkbox"]' );
			$this->assert_xpath_count( 0, $xpath, '//form//form' );
		}
	}

	public function test_list_row_links_have_a_unique_accessible_name_per_package(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$first        = $this->package( $package_view );
			$first->name  = 'First <b>package</b>';
			$second       = new RepeatPackageViewPackage( 'plugin' === $package_view->get_type() ? 'other/other.php' : 'other-theme' );
			$second->name = 'Second package';
			$second->set_repository( new ManagedRepository( 'gh', 'owner/other', 'provider-other', 'main' ) );
			$packages         = array( $first, $second );
			$package_activity = array( 'items' => array() );
			foreach ( $packages as $package ) {
				$package_activity['items'][ (string) $package->get_identifier() ] = array(
					'check' => array(
						'available'   => true,
						'latest'      => null,
						'observation' => null,
					),
				);
			}
			$package_providers   = array();
			$package_return_args = array( 'return_type' => $package_view->get_type() );
			$messages            = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();

			foreach ( array( 'Edit settings', 'View activity' ) as $visible ) {
				$count = preg_match_all( '/<a\b[^>]*>\s*' . preg_quote( $visible, '/' ) . '<span class="screen-reader-text">(.*?)<\/span>\s*<\/a>/s', $html, $matches );
				if ( 2 !== $count ) {
					self::fail( $visible . ' links should each carry a package name; found ' . (string) $count . '.' );
				}
				$names = array();
				foreach ( $matches[1] as $suffix ) {
					$names[] = $visible . html_entity_decode( $suffix, ENT_QUOTES );
				}
				self::assertCount( 2, array_unique( $names ), $visible . ' names repeat across rows.' );
				self::assertContains( $visible . ': Second package', $names );
				self::assertContains( $visible . ': First <b>package</b>', $names );
			}
			self::assertStringNotContainsString( 'First <b>', $html );
		}
	}

	private function assert_xpath_count( int $expected, \DOMXPath $xpath, string $expression ): void {
		$nodes = $xpath->query( $expression );
		self::assertNotFalse( $nodes );
		self::assertCount( $expected, $nodes );
	}

	public function test_edit_links_keep_return_filter_separate_from_install_provider_and_hx_routes(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package = $this->package( $package_view );
			$package->set_repository( new ManagedRepository( 'bb', 'owner/example', 'provider-id', 'main' ) );
			$package_provider_settings = $this->provider_settings( true );
			$package_return_args       = array(
				'return_type'     => $package_view->get_type(),
				'return_s'        => 'release',
				'return_provider' => 'gh',
			);
			$package_return_list       = array(
				's'        => 'release',
				'provider' => 'gh',
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'provider=bb&amp;open_picker=1&amp;return_type=' . $package_view->get_type() . '&amp;return_s=release&amp;return_provider=gh', $html );
			self::assertMatchesRegularExpression( '/hx-post="[^" ]*return_type=' . $package_view->get_type() . '&amp;return_s=release&amp;return_provider=gh"/', $html );
			// The list return context now belongs to the Shell breadcrumb parent, not to a button in this view.
			self::assertStringNotContainsString( 'page=' . $package_view->get_page_slug() . '&amp;s=release&amp;provider=gh', $html );
		}
	}

	public function test_unavailable_reinstall_is_natively_disabled_until_javascript_guards_it(): void {
		$settings_url   = 'https://example.test/wp-admin/admin.php?page=ran-booster';
		$package_paused = false;
		$cases          = array(
			'disabled policy'     => array( 'disabled', true, false ),
			'unavailable route'   => array( 'manual', false, false ),
			'available reinstall' => array( 'manual', true, true ),
		);
		foreach ( $cases as $label => $case ) {
			list( $deployment_policy, $package_mutation_available, $available ) = $case;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
			$html = (string) ob_get_clean();
			$tag  = preg_match( '/<button\b[^>]*data-ran-booster-settings-reinstall[^>]*>/s', $html, $matches ) ? $matches[0] : '';
			self::assertNotSame( '', $tag, $label );
			$native_disabled = 1 === preg_match( '/\sdisabled(\s|>)/', $tag );
			self::assertSame( ! $available, $native_disabled, $label );
			self::assertSame( ! $available, str_contains( $tag, 'title="Set Updates to Manual or Automatic before reinstalling."' ), $label );
			self::assertSame( ! $available, str_contains( $tag, 'aria-describedby="ran-booster-reinstall-reason"' ), $label );
			self::assertStringContainsString( $available ? 'aria-disabled="false"' : 'aria-disabled="true"', $tag, $label );
		}

		// A paused package keeps Reinstall enabled so clicking it refuses with the linked paused sentence (#1599, #1146).
		$package_paused      = true;
		$package_paused_text = 'Updates are paused by a <a href="/settings">site setting</a>.';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
		$html = (string) ob_get_clean();
		$tag  = preg_match( '/<button\b[^>]*data-ran-booster-settings-reinstall[^>]*>/s', $html, $matches ) ? $matches[0] : '';
		self::assertNotSame( '', $tag );
		self::assertSame( 0, preg_match( '/\sdisabled(\s|>)/', $tag ) );
		self::assertStringContainsString( 'aria-disabled="false"', $tag );
		self::assertStringContainsString( 'data-ran-booster-reinstall-capable="1"', $tag );
		self::assertStringContainsString( 'data-update-can-run="1"', $tag );
		self::assertStringNotContainsString( 'Updates are paused by a site setting.', $html );

		// An unavailable provider states that reason instead of telling the operator to change Updates.
		$package_paused             = false;
		$provider_unavailable       = true;
		$package_mutation_available = false;
		$deployment_policy          = 'manual';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'title="Restore the Git provider before reinstalling."', $html );
		self::assertStringContainsString( 'role="tooltip" hidden>Restore the Git provider before reinstalling.</span>', $html );
	}

	public function test_reinstall_confirmation_attributes_carry_branch_title_installed_context_and_action(): void {
		$settings_url               = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins';
		$package_paused             = false;
		$provider_unavailable       = false;
		$package_mutation_available = true;
		$deployment_policy          = 'manual';
		$saved_branch_value         = 'main';
		$package_deployed_commit    = 'a1b2c3d';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
		$with_commit = (string) ob_get_clean();

		self::assertStringContainsString( 'data-reinstall-confirm-title="Reinstall from main?"', $with_commit );
		self::assertStringContainsString( 'data-reinstall-confirm-context="Installed: main @ a1b2c3d"', $with_commit );
		self::assertStringContainsString( 'data-reinstall-confirm-action="Reinstall"', $with_commit );
		self::assertStringContainsString( 'data-reinstall-confirm-message="Reinstalling replaces the files with the latest commit and overwrites local changes."', $with_commit );

		$package_deployed_commit = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
		$without_commit = (string) ob_get_clean();

		self::assertStringContainsString( 'data-reinstall-confirm-title="Reinstall from main?"', $without_commit );
		self::assertStringContainsString( 'data-reinstall-confirm-context="main · not deployed by Booster yet"', $without_commit );

		$saved_branch_value = '';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
		$default_branch = (string) ob_get_clean();

		self::assertStringContainsString( 'data-reinstall-confirm-title="Reinstall from the default branch?"', $default_branch );
		self::assertStringContainsString( 'data-reinstall-confirm-context="repository default · not deployed by Booster yet"', $default_branch );
		self::assertSame(
			'repository default · not deployed by Booster yet',
			PackagePagePresenter::reinstall_confirm_context( '', null )
		);
	}

	public function test_list_row_and_bulk_reinstall_carry_alert_dialog_confirmation_attributes(): void {
		$package_view   = PackagePagePresenter::plugin();
		$deployed       = $this->package( $package_view );
		$deployed->name = 'Deployed plugin';
		$deployed->set_repository( new ManagedRepository( 'gh', 'owner/deployed', 'provider-deployed', 'main' ) );
		$unseen       = new RepeatPackageViewPackage( 'unseen/unseen.php' );
		$unseen->name = 'Unseen plugin';
		$unseen->set_repository( new ManagedRepository( 'gh', 'owner/unseen', 'provider-unseen', 'develop' ) );

		$attempt = \RAN\Deployment\DeploymentAttempt::from_database(
			array(
				'id'                      => 1,
				'correlation_id'          => str_repeat( '0', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'release_identity'        => null,
				'provider'                => 'gh',
				'provider_repository_id'  => 'provider-deployed',
				'requested_ref'           => 'main',
				'resolved_ref'            => 'a1b2c3d4e5f67890',
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'succeeded',
				'mutation_started_at'     => null,
				'outcome_code'            => 'deployed',
				'request_json'            => '{"repository":"owner/deployed","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-19 00:00:00',
				'finished_at'             => '2026-07-19 00:00:00',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);

		$packages            = array( $deployed, $unseen );
		$package_activity    = array(
			'items' => array(
				(string) $deployed->get_identifier() => array(
					'last_successful' => $attempt,
				),
				(string) $unseen->get_identifier()   => array(
					'last_successful' => null,
				),
			),
		);
		$package_providers   = array();
		$package_return_args = array( 'return_type' => 'plugin' );
		$messages            = array();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-reinstall-confirm-title="Reinstall selected branches?"', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-action="Reinstall"', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-title="Reinstall Deployed plugin?"', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-context="Installed: main @ a1b2c3d"', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-title="Reinstall Unseen plugin?"', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-context="develop · not deployed by Booster yet"', $html );
		self::assertStringContainsString( 'data-reinstall-confirm-message="Reinstalling replaces the files with the latest commit and overwrites local changes."', $html );
	}

	public function test_failed_package_submission_marks_form_for_leave_warning(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			foreach ( array( 'create', 'edit' ) as $operation ) {
				$package                   = $this->package( $package_view );
				$package_provider_settings = $this->provider_settings( true );
				$explicit_provider         = false;
				$open_repository_picker    = false;
				$submitted_package         = array( 'action' => $package_view->get_action( 'create' === $operation ? 'install' : 'edit' ) );
				$_POST['ran_booster']      = $submitted_package;
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/' . $operation . '.php';
				$html = (string) ob_get_clean();
				self::assertStringContainsString( 'data-ran-booster-attempted', $this->form_by_id( $html, 'ran-booster-package-' . $operation . '-form' ) );
			}
		}
	}

	public function test_package_views_never_render_hidden_public_lookup_profile_id(): void {
		$package_view = PackagePagePresenter::plugin();
		foreach ( array( 'create', 'edit' ) as $operation ) {
			$package                   = $this->package( $package_view );
			$package_provider_settings = $this->provider_settings( true );
			$package_provider_settings['providers'][0]['public_lookup'] = array(
				'supports_default' => true,
				'configured_id'    => 'lookup_1',
				'configured_label' => 'Lookup',
				'stale'            => false,
			);
			$explicit_provider      = false;
			$open_repository_picker = false;
			$submitted_package      = array(
				'action'                   => $package_view->get_action( 'create' === $operation ? 'install' : 'edit' ),
				'public_lookup_profile_id' => 'lookup_1',
			);
			$_POST['ran_booster']   = $submitted_package;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/' . $operation . '.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString( 'public_lookup_profile_id', $html, $operation );
			self::assertStringNotContainsString( 'ran-booster-public-lookup-profile-input', $html, $operation );
		}
	}

	public function test_incomplete_advanced_summary_projection_uses_plain_summary(): void {
		foreach ( array( null, false, 17, array() ) as $heading ) {
			$package_advanced_summary = 'Branch fallback';
			$package_source           = array(
				'advanced_summary_projection' => array(
					'heading' => $heading,
					'badges'  => array( array( 'label' => 'Release badge' ) ),
					'status'  => 'Existing status',
				),
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/advanced-source-settings.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'Branch fallback', $html );
			self::assertStringNotContainsString( 'ran-booster-advanced-source-summary__heading', $html );
			self::assertStringNotContainsString( 'Release badge', $html );
		}
	}

	/** @return list<array{PackagePagePresenter, bool, bool}> */
	public static function create_view_matrix(): array {
		return array(
			array( PackagePagePresenter::plugin(), true, true ),
			array( PackagePagePresenter::theme(), false, false ),
		);
	}

	// A separate process keeps the package-view capability and multisite doubles in charge whatever loaded first.
	#[DataProvider( 'create_view_matrix' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_create_view_warns_under_updates_when_branch_installs_are_paused( PackagePagePresenter $package_view, bool $explicit_provider, bool $open_repository_picker ): void {
		$package_provider_settings = $this->provider_settings( true );
		$notice                    = '/id="ran-booster-package-operation-heading".*id="ran-booster-deployment-policy".*<\/p>\s*<\/div>\s*<div id="ran-booster-branch-paused-warning" class="notice notice-warning inline ran-wp-ui-notice [^"]*"[^>]*data-ran-booster-policy-source="branch"[^>]*><div [^>]*><p>\s*Branch installs and connections are paused by a <a href="[^"]*page=ran-booster-settings#ran-booster-general-branch_sources">site setting<\/a>\.\s*<\/p><\/div><svg\b[^>]*>.*?<\/svg><\/div>\s*<div class="notice[^"]*"[^>]*data-ran-booster-local-development-warning[^>]*>\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Making local edits\? Choose Disabled\.<\/div>.*<div data-ran-booster-branch-install-actions>\s*<div data-ran-booster-branch-link-choice>\s*<fieldset class="ran-booster-package-link-choice"[^>]*>\s*<div class="ran-booster-settings-fields">\s*<div class="ran-booster-settings-field ran-booster-settings-field--wide">.*name="ran_booster\[confirm_replace\]".*id="ran-booster-connect-replace-help"[^<]*<\/p>\s*<\/div>\s*<\/div>\s*<\/fieldset>\s*<\/div>\s*<div class="notice notice-error inline [^"]*"[^>]*data-ran-booster-release-install-error[^>]*\bhidden\b[^>]*>.*?<\/div>\s*<span[^>]*data-ran-booster-submit-busy-status><\/span>\s*<div class="ran-booster-card-footer ran-booster-package-install-actions"/s';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$unpaused = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Branch installs are paused', $unpaused );
		self::assertStringNotContainsString( 'ran-booster-branch-paused-warning', $unpaused, 'Without a pause no button points at the warning.' );

		// Whichever capability double loads first serves the suite; the shared explicit map wins in each.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$package_branch_paused = true;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			self::assertStringContainsString( 'Branch installs and connections are paused by a site setting.', (string) ob_get_clean(), 'A user who cannot open Settings gets the sentence without a link.' );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
			$development_environment_detected         = true;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$html = (string) ob_get_clean();

			// On multisite Booster's pages live in the network admin, so the link follows them there.
			$GLOBALS['ran_booster_package_view_multisite'] = true;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			self::assertStringContainsString( 'Branch installs and connections are paused by a <a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources">', (string) ob_get_clean() );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_package_view_multisite'] );
		}
		self::assertMatchesRegularExpression( $notice, $html, 'One linked warning right under the Updates description, above the local edits notice; the Connect confirmation group holds only its checkbox.' );
		self::assertSame( 1, substr_count( $html, 'Branch installs and connections are paused' ) );
		// Each Install button names the warning, so a screen reader can tell why the script disabled it.
		self::assertSame( 2, preg_match_all( '/<button type="submit"[^>]*aria-describedby="[^"]*\bran-booster-branch-paused-warning"/', $html ) );
		self::assertMatchesRegularExpression( '/aria-describedby="ran-booster-branch-paused-warning" data-ran-booster-install-submit="primary"/', $html );
		self::assertStringContainsString( 'Install new ' . $package_view->get_type(), $html );
		self::assertStringContainsString( 'data-ran-booster-source-choice="branch"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-source-choice="branch" aria-disabled', $html, 'The cards stay as they are.' );
		unset( $explicit_provider, $open_repository_picker );
	}

	#[DataProvider( 'create_view_matrix' )]
	public function test_create_view_keeps_primary_install_and_adds_explicit_repeat_action(
		PackagePagePresenter $package_view,
		bool $explicit_provider,
		bool $open_repository_picker
	): void {
		$package_provider_settings = $this->provider_settings( true );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();
		$form = $this->form_by_id( $html, 'ran-booster-package-create-form' );
		self::assertStringNotContainsString( 'data-ran-booster-card="package-edit"', $html );

		self::assertStringContainsString( 'data-ran-booster-native-submit', $form );
		self::assertStringContainsString( 'data-ran-booster-package-create="1"', $html );
		self::assertStringContainsString(
			'data-ran-booster-explicit-provider="' . ( $explicit_provider ? '1' : '0' ) . '"',
			$html
		);
		self::assertStringContainsString(
			'data-ran-booster-open-picker="' . ( $open_repository_picker ? '1' : '0' ) . '"',
			$html
		);
		self::assertStringContainsString(
			'name="ran_booster[action]" value="' . $package_view->get_action( 'install' ) . '"',
			$html
		);
		self::assertStringNotContainsString( 'ran-booster-page-shell', $html );
		self::assertStringNotContainsString( 'ran-booster-package-settings__back', $html );
		self::assertStringContainsString(
			'<header class="ran-booster-package-settings__heading ran-booster-identity-header">',
			$html
		);
		self::assertStringContainsString(
			'<h2 id="ran-booster-package-create-heading" class="ran-booster-page-heading__title">Install new ' . $package_view->get_type() . '</h2>',
			$html
		);
		self::assertStringContainsString(
			'<p class="ran-booster-page-heading__description ran-booster-identity-header__meta">Install a plugin or theme directly from a Git repository.</p>',
			$html
		);
		self::assertStringNotContainsString( 'ran-booster-package-settings__intro', $html );
		self::assertStringNotContainsString( 'Identify the repository Booster should manage', $html );
		self::assertStringNotContainsString( 'Choose the repository and access Booster should use', $html );
		self::assertStringNotContainsString( 'Choose when Booster may update this package.', $html );
		self::assertStringContainsString( 'ran-booster-package-settings--create', $html );
		self::assertStringContainsString( 'ran-booster-settings-section', $html );
		self::assertStringContainsString( '>Repository</h3>', $html );
		self::assertStringContainsString( 'ran-booster-settings-fields', $html );
		self::assertStringNotContainsString( 'class="form-table"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $html, 'Bundled GitHub renders no provider trust notice.' );
		self::assertStringNotContainsString( 'does not authenticate a third-party publisher', $html );
		$trust_guidance                              = 'The Bitbucket Cloud plugin provides Bitbucket Cloud and can read its saved credentials. Only use Git provider plugins you trust.';
		$addon_provider_settings                     = $this->provider_settings( true );
		$addon_provider_settings['default_provider'] = 'bb';
		$addon_provider_settings['providers'][]      = array(
			'code'                  => 'bb',
			'label'                 => 'Bitbucket Cloud',
			'owner_label'           => 'Workspace',
			'repository_url_base'   => 'https://bitbucket.org/',
			'credentials_url'       => 'admin.php?page=ran-booster&tab=bb&view=credentials',
			'available'             => true,
			'browse'                => true,
			'deploy'                => true,
			'webhooks'              => true,
			'default_credential_id' => '',
			'trust_notice'          => $trust_guidance,
			'credential_profiles'   => array(),
		);
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The included production view reads these parameters as local template variables.
		$addon_html = ( static function ( PackagePagePresenter $package_view, array $package_provider_settings, bool $explicit_provider, bool $open_repository_picker ): string {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';

			return (string) ob_get_clean();
		} )( $package_view, $addon_provider_settings, $explicit_provider, $open_repository_picker );
		self::assertSame( 1, substr_count( $addon_html, $trust_guidance ), 'The trust guidance renders once for an add-on provider.' );
		self::assertStringContainsString( '<div class="notice notice-info inline ran-booster-settings-fields__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-provider-trust-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-provider-trust-notice-text>' . $trust_guidance . '</p></div>', $addon_html );
		$credential_position = strpos( $addon_html, 'id="ran-booster-credential-id"' );
		$trust_position      = strpos( $addon_html, $trust_guidance );
		$locator_position    = strpos( $addon_html, 'name="ran_booster[repository]"' );
		self::assertIsInt( $credential_position );
		self::assertIsInt( $trust_position );
		self::assertIsInt( $locator_position );
		self::assertTrue( $credential_position < $trust_position, 'The trust Notice follows the access field.' );
		self::assertTrue( $trust_position < $locator_position, 'The trust Notice precedes the repository locator.' );
		$mixed_provider_settings                     = $addon_provider_settings;
		$mixed_provider_settings['default_provider'] = 'gh';
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The included production view reads these parameters as local template variables.
		$mixed_html = ( static function ( PackagePagePresenter $package_view, array $package_provider_settings, bool $explicit_provider, bool $open_repository_picker ): string {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';

			return (string) ob_get_clean();
		} )( $package_view, $mixed_provider_settings, $explicit_provider, $open_repository_picker );
		self::assertStringContainsString( 'data-ran-booster-provider-trust-notice hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info">', $mixed_html, 'When bundled GitHub is selected alongside an add-on provider, the trust notice host stays hidden until switched.' );
		self::assertStringNotContainsString( $trust_guidance, $mixed_html );
		$repository_position = strpos( $html, 'id="ran-booster-package-configuration-heading"' );
		$advanced_position   = strpos( $html, '<section id="ran-booster-advanced-source-settings" class="ran-booster-settings-section ran-booster-package-source-section ran-booster-card"' );
		$operation_position  = strpos( $html, 'id="ran-booster-package-operation-heading"' );
		$automation_position = strpos( $html, 'name="ran_booster[deployment_policy]"' );
		$link_position       = strpos( $html, 'name="ran_booster[confirm_replace]"' );
		self::assertIsInt( $repository_position );
		self::assertIsInt( $advanced_position );
		self::assertIsInt( $operation_position );
		self::assertIsInt( $automation_position );
		self::assertIsInt( $link_position );
		self::assertTrue( $repository_position < $advanced_position );
		self::assertTrue( $advanced_position < $operation_position );
		self::assertTrue( $operation_position < $automation_position );
		self::assertTrue( $automation_position < $link_position );
		$actions_position = strpos( $html, 'aria-label="Installation actions"' );
		self::assertIsInt( $actions_position );
		self::assertTrue( $link_position < $actions_position, 'The Connect confirmation sits directly above the action group.' );
		self::assertMatchesRegularExpression( '/<fieldset class="ran-booster-package-link-choice"/', $html );
		self::assertMatchesRegularExpression( '/name="ran_booster\[confirm_replace\]" value="1" aria-describedby="ran-booster-connect-replace-help"/', $html );
		self::assertStringContainsString( 'id="ran-booster-connect-replace-help"', $html );
		// The Connect select replaces the old link checkbox (#1424).
		self::assertStringNotContainsString( 'Link an already installed ' . $package_view->get_type(), $html );
		self::assertStringNotContainsString( 'name="ran_booster[dry-run]"', $html );
		self::assertStringNotContainsString( 'Link installed ' . $package_view->get_type(), $html );
		self::assertStringNotContainsString( 'ran-booster-link-installed-folder-help', $html );
		self::assertStringNotContainsString( 'its folder name must match the repository', $html );
		self::assertStringNotContainsString( 'Let Booster manage an already installed', $html );
		self::assertStringNotContainsString( 'The installed folder name must match the repository package name.', $html );
		self::assertStringContainsString( 'Leave blank for the repository root.', $html );
		self::assertStringNotContainsString( 'lives below the repository root', $html );
		self::assertStringContainsString( 'Leave empty to use the repository&#039;s default branch.', $html );
		self::assertStringNotContainsString( 'Leave blank to use the repository', $html );
		self::assertMatchesRegularExpression( '/class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid" data-ran-booster-install-submit="primary"/', $html );
		self::assertSame(
			array( 'Repository', 'Update source', 'Updates' ),
			$this->h3_headings( $html ),
			$package_view->get_type()
		);
		self::assertStringNotContainsString(
			'<details id="ran-booster-branch-advanced-disclosure" class="ran-booster-settings-disclosure ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback data-ran-booster-package-disclosure open',
			$html
		);
		self::assertStringContainsString( 'Installs the latest commit on the default branch', $html );
		self::assertStringContainsString( 'data-ran-booster-install-summary-source hidden', $html );
		self::assertStringContainsString( 'class="ran-booster-package-source-shell" data-ran-booster-source-controls', $html );
		self::assertStringContainsString( 'class="regular-text ran-booster-repository-input"', $html );
		self::assertMatchesRegularExpression(
			'/class="regular-text ran-booster-repository-input"[^>]+required/',
			$html
		);
		self::assertStringContainsString( 'class="ran-booster-source-choices"', $html );
		self::assertStringNotContainsString( 'role="tab"', $html );
		self::assertStringContainsString( 'data-ran-booster-source-choice="branch"', $html );
		self::assertStringContainsString( 'data-ran-booster-source-pane="branch"', $html );
		self::assertStringNotContainsString( 'aria-controls=', $html );
		self::assertStringContainsString( 'ran-booster-source-choice__radio', $html );
		self::assertStringNotContainsString( 'ran-booster-source-choice--navigation', $html );
		self::assertStringContainsString( 'id="ran-booster-package-configuration-heading"', $form );
		self::assertStringContainsString( 'id="ran-booster-advanced-source-settings"', $form );
		self::assertStringContainsString( 'id="ran-booster-package-operation-heading"', $form );
		self::assertMatchesRegularExpression( '/<button[^>]*data-ran-booster-source-choice="branch"/', $form );
		self::assertStringContainsString( 'Choose a source once the repository is found.', $html );
		self::assertStringNotContainsString( 'Choose a repository first.', $html );
		self::assertStringNotContainsString( 'Selecting it does not install the package.', $html );
		self::assertStringNotContainsString( 'Check now', $html );
		self::assertStringNotContainsString( 'Check branch', $html );
		self::assertMatchesRegularExpression(
			'/name="ran_booster\\[install_another\\]" value="1"[^>]*\\bdisabled\\b[^>]*>Install and add another<\\/button>/',
			$html
		);
		self::assertLessThan(
			strpos( $html, 'name="ran_booster[install_another]"' ),
			strpos( $html, 'Install ' . $package_view->get_type() )
		);
		self::assertSame( 1, substr_count( $html, 'name="ran_booster[install_another]"' ) );
	}

	#[DataProvider( 'create_view_matrix' )]
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included production view reads these parameters as local template variables.
	public function test_create_view_installation_actions_are_the_card_footer_band(
		PackagePagePresenter $package_view,
		bool $explicit_provider,
		bool $open_repository_picker
	): void {
		$package_provider_settings = $this->provider_settings( true );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();
		$form = $this->form_by_id( $html, 'ran-booster-package-create-form' );

		// The body carries the footed modifier and the band is the last visible child of the Card body.
		self::assertStringContainsString( '<div class="ran-booster-settings-section__body ran-booster-settings-section__body--footed">', $form );
		if ( 1 !== preg_match( '/<div class="ran-booster-card-footer ran-booster-package-install-actions" role="group" aria-label="Installation actions">(.*?)<\/div>\s*<\/div>\s*<\/div>\s*<\/section>\s*<\/form>/s', $form, $band ) ) {
			self::fail( 'The installation actions must be the last child of the Package operation body.' );
		}
		self::assertStringNotContainsString( 'ran-booster-settings-actions', $form );
		self::assertSame( 2, substr_count( $band[1], '<button type="submit"' ) );
		$primary   = strpos( $band[1], 'Install ' . $package_view->get_type() . '</button>' );
		$secondary = strpos( $band[1], 'Install and add another</button>' );
		self::assertIsInt( $primary );
		self::assertIsInt( $secondary );
		self::assertLessThan( $secondary, $primary, 'The primary action comes first.' );
		self::assertStringContainsString( 'data-ran-booster-busy-label="Installing…"', $band[1] );
		self::assertStringContainsString( 'name="ran_booster[install_another]" value="1"', $band[1] );

		// The wrapper that JS hides contains the band and the status element, inside the form.
		$wrapper = strpos( $form, 'data-ran-booster-branch-install-actions' );
		$status  = strpos( $form, 'data-ran-booster-submit-busy-status' );
		$footer  = strpos( $form, 'ran-booster-card-footer ran-booster-package-install-actions' );
		self::assertIsInt( $wrapper );
		self::assertIsInt( $status );
		self::assertIsInt( $footer );
		self::assertTrue( $wrapper < $status && $status < $footer, 'The busy status precedes the band inside the hidden-state wrapper.' );
	}

	#[DataProvider( 'create_view_matrix' )]
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included production view reads these parameters as local template variables.
	public function test_create_view_updates_hint_sits_between_the_select_and_the_notice_and_follows_the_source(
		PackagePagePresenter $package_view,
		bool $explicit_provider,
		bool $open_repository_picker
	): void {
		$package_provider_settings        = $this->provider_settings( true );
		$development_environment_detected = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();

		$select  = strpos( $html, 'name="ran_booster[deployment_policy]"' );
		$branch  = strpos( $html, 'data-ran-booster-policy-source="branch"' );
		$notice  = strpos( $html, 'data-ran-booster-local-development-warning' );
		$release = strpos( $html, 'data-ran-booster-policy-source="release_asset" hidden' );
		self::assertIsInt( $select );
		self::assertIsInt( $branch );
		self::assertIsInt( $notice );
		self::assertIsInt( $release );
		self::assertTrue( $select < $branch && $branch < $release && $release < $notice, 'Select, hint, then notice.' );
		self::assertStringContainsString( 'ran-booster-deployment-policy-field--operation', $html );
		self::assertSame( 1, substr_count( $html, 'Manual waits for an administrator. Automatic deploys on push.' ) );
		self::assertSame( 1, substr_count( $html, 'Manual waits for an administrator. Automatic installs validated releases.' ) );
		self::assertDoesNotMatchRegularExpression( '/data-ran-booster-policy-source="branch"[^>]*hidden/', $html );
	}

	#[DataProvider( 'create_view_matrix' )]
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included production view reads these parameters as local template variables.
	public function test_create_view_does_not_trigger_warnings_when_promoted_to_exceptions(
		PackagePagePresenter $package_view,
		bool $explicit_provider,
		bool $open_repository_picker
	): void {
		$package_provider_settings = $this->provider_settings( true );
		$buffer_level              = ob_get_level();

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test-only handler promotes render warnings to exceptions.
		set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ): never {
				throw new \ErrorException( $message, 0, $severity, $file, $line );
			}
		);

		try {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$html = (string) ob_get_clean();
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}

			restore_error_handler();
		}

		self::assertStringContainsString( 'ran-booster-package-settings--create', $html );
		self::assertStringNotContainsString( 'Check now', $html );
		self::assertStringNotContainsString( 'Check branch', $html );
	}

	/** @return list<array{PackagePagePresenter, string, bool}> */
	public static function managed_package_context_matrix(): array {
		return array(
			array( PackagePagePresenter::plugin(), 'example/example.php', false ),
			array( PackagePagePresenter::theme(), 'example-theme', true ),
		);
	}

	#[DataProvider( 'managed_package_context_matrix' )]
	public function test_signed_repeat_context_offers_management_and_another_install(
		PackagePagePresenter $package_view,
		string $managed_package_identifier,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
		$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
		$package_provider_settings                       = $this->provider_settings( true );
		$explicit_provider                               = true;
		$open_repository_picker                          = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$html = (string) ob_get_clean();
		$form = $this->form_by_id( $html, 'ran-booster-package-create-form' );

		$base_url   = $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php';
		$manage_url = $base_url
			. '?page=' . $package_view->get_page_slug()
			. '&amp;package=' . $managed_package_identifier;

		self::assertStringContainsString(
			'<a class="ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid" href="' . $manage_url . '">Manage ' . $package_view->get_type() . '</a>',
			$form
		);
		self::assertMatchesRegularExpression(
			'/name="ran_booster\[install_another\]" value="1"[^>]*\bdisabled\b[^>]*>Install another ' . $package_view->get_type() . '<\/button>/',
			$form
		);
		self::assertStringNotContainsString( '>Install and add another</button>', $form );
		self::assertStringNotContainsString( '<button type="submit" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid"', $form );
		self::assertSame( 1, substr_count( $form, 'name="ran_booster[install_another]"' ) );
	}

	/** @return list<array{PackagePagePresenter, bool, bool}> */
	public static function edit_view_matrix(): array {
		return array(
			array( PackagePagePresenter::plugin(), true, false ),
			array( PackagePagePresenter::theme(), false, false ),
			array( PackagePagePresenter::plugin(), false, true ),
			array( PackagePagePresenter::plugin(), false, false ),
			array( PackagePagePresenter::theme(), true, true ),
		);
	}

	#[DataProvider( 'edit_view_matrix' )]
	public function test_provider_notice_wraps_original_content_only_when_unavailable(
		PackagePagePresenter $package_view,
		bool $provider_available,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
		$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
		$package                   = $this->package( $package_view );
		$package_provider_settings = $this->provider_settings( $provider_available );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();

		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath   = new \DOMXPath( $document );
		$notices = $xpath->query( '//div[contains(concat(" ", normalize-space(@class), " "), " notice-error ")][./div[contains(concat(" ", normalize-space(@class), " "), " ran-wp-ui-notice__title ") and normalize-space(.) = "Git provider unavailable."]]' );
		self::assertNotFalse( $notices );
		self::assertCount( $provider_available ? 0 : 1, $notices );
		if ( $provider_available ) {
			return;
		}
		$provider_notice = $notices->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $provider_notice );
		self::assertTrue( $provider_notice->hasAttribute( 'data-ran-booster-ui-notice' ) );
		self::assertSame( 'error', $provider_notice->getAttribute( 'data-ran-booster-ui-notice-intent' ) );
		self::assertFalse( $provider_notice->hasAttribute( 'role' ) );
		self::assertFalse( $provider_notice->hasAttribute( 'aria-live' ) );
		$content = $xpath->query( './div[@data-ran-booster-ui-notice-content]', $provider_notice );
		self::assertNotFalse( $content );
		self::assertCount( 1, $content );
		$notice_children = $xpath->query( './*', $provider_notice );
		self::assertNotFalse( $notice_children );
		// The static Notice title is followed by its description and its decorative error icon.
		self::assertCount( 3, $notice_children );
		self::assertSame( 1.0, $xpath->evaluate( 'count(./*[1][self::div and @class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title" and normalize-space(.)="Git provider unavailable."])', $provider_notice ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(./*[2][self::div and @data-ran-booster-ui-notice-content])', $provider_notice ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(./*[3][local-name()="svg" and @class="ran-wp-ui-notice__icon" and @aria-hidden="true"])', $provider_notice ) );
		$notice_content = $content->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $notice_content );
		self::assertSame( 'ran-wp-ui-text is-body-md ran-wp-ui-notice__description', $notice_content->getAttribute( 'class' ) );
		$paragraphs = $xpath->query( './p', $notice_content );
		self::assertNotFalse( $paragraphs );
		self::assertCount( 2, $paragraphs );
		$notice_text = $xpath->evaluate( 'string(.)', $notice_content );
		self::assertIsString( $notice_text );
		self::assertStringNotContainsString( 'Git provider unavailable.', $notice_text );
		self::assertStringContainsString( 'This package remains linked, but it cannot be deployed or changed except to turn updates off until its Git provider is registered again.', $notice_text );
		self::assertStringContainsString( 'owner/example', $notice_text );
		self::assertStringContainsString( 'provider-id', $notice_text );
		self::assertStringContainsString( 'id="ran-booster-package-edit-form"', $html );
		self::assertStringContainsString( 'value="unlink-' . $package_view->get_type() . '"', $html );
		self::assertStringContainsString( 'name="ran_booster[confirm_package_removal]" value="1" required', $html );
		self::assertStringContainsString( 'name="_ran_booster_reinstall_nonce"', $html );
	}

	#[DataProvider( 'edit_view_matrix' )]
	public function test_edit_view_offers_matching_install_another_route_even_when_provider_unavailable(
		PackagePagePresenter $package_view,
		bool $provider_available,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
		$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
		$package                          = $this->package( $package_view );
		$package_provider_settings        = $this->provider_settings( $provider_available );
		$development_environment_detected = true;
		// The WordPress screen link is capability-gated; grant it explicitly instead of relying on whichever capability double loaded first.
		$had_capabilities                         = array_key_exists( 'ran_booster_test_capabilities', $GLOBALS );
		$previous_capabilities                    = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'activate_plugins'       => true,
			'activate_plugin'        => true,
			'deactivate_plugin'      => true,
			'manage_network_plugins' => true,
			'switch_themes'          => true,
			'manage_network_themes'  => true,
		);

		try {
			ob_start();
			try {
				require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			} finally {
				$html = (string) ob_get_clean();
			}
			if ( $multisite && 'plugin' === $package_view->get_type() ) {
				// Activating plugins does not grant network plugin management, so the network link must not appear.
				$GLOBALS['ran_booster_test_capabilities']['manage_network_plugins'] = false;
				ob_start();
				try {
					require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
				} finally {
					$without_network_plugins = (string) ob_get_clean();
				}
				self::assertStringNotContainsString( 'Open WordPress Plugins', $without_network_plugins, 'network link without manage_network_plugins' );
			}
		} finally {
			if ( $had_capabilities ) {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			} else {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}
		}
		self::assertStringContainsString( 'class="ran-booster-settings-section ran-booster-package-operation-settings ran-booster-card" data-ran-booster-card="package-edit" aria-labelledby="ran-booster-package-operation-heading"', $html );
		self::assertMatchesRegularExpression( '/<select[^>]*name="ran_booster\[deployment_policy\]"[^>]*form="ran-booster-package-edit-form"/', $html );
		self::assertMatchesRegularExpression( '/<button[^>]*form="ran-booster-package-edit-form"[^>]*data-ran-booster-package-settings-save/', $html );
		self::assertStringContainsString( 'hx-include="#ran-booster-package-edit-form, [form=&quot;ran-booster-package-edit-form&quot;]"', $html );
		self::assertStringContainsString( 'name="_wpnonce"', $this->form_by_id( $html, 'ran-booster-package-edit-form' ) );
		self::assertStringContainsString( 'name="_ran_booster_reinstall_nonce"', $this->form_by_id( $html, 'ran-booster-package-edit-form' ) );

		$base_url             = $multisite ? 'https://example.test/wp-admin/network/admin.php' : 'https://example.test/wp-admin/admin.php';
		$expected_install_url = $base_url
			. '?page=' . $package_view->get_create_page_slug()
			. '&amp;provider=gh&amp;open_picker=1';
		$install_another_link = '<a class="ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline" href="' . $expected_install_url . '">Install another ' . $package_view->get_type() . '</a>';

		self::assertStringNotContainsString( 'ran-booster-package-settings__install-another', $html );
		self::assertStringNotContainsString( '>Cancel</a>', $html );
		self::assertStringNotContainsString( 'class="ran-booster-package-settings__intro ran-booster-page-heading__description"', $html );
		self::assertStringNotContainsString( 'WordPress disabled', $html );
		self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">.*?<span>Branch · main<\/span>.*?<\/p>/s', $html );
		if ( 1 !== preg_match( '/Current source<\/p>(.*?)<\/div>\s*<\/div>/s', $html, $current_source ) ) {
			self::fail( 'The Current source summary did not render.' );
		}
		// Heading value plus the repository line; no third source-state line.
		self::assertSame( 2, substr_count( $current_source[1], '<p ' ), $package_view->get_type() );
		self::assertStringNotContainsString( 'Included with Booster', $current_source[1] );
		$is_plugin                = 'plugin' === $package_view->get_type();
		$expected_wp_screen_base  = $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/';
		$expected_wp_screen_query = ( ! $is_plugin && ! $multisite ? 'search=' : 's=' ) . 'Example%20package';
		$expected_wp_screen_url   = $expected_wp_screen_base . ( $is_plugin ? 'plugins.php' : 'themes.php' ) . '?' . $expected_wp_screen_query;
		self::assertMatchesRegularExpression(
			'/WordPress state<\/p>.*?<a[^>]*href="' . preg_quote( $expected_wp_screen_url, '/' ) . '"[^>]*>.*?<span>Open WordPress ' . ( $is_plugin ? 'Plugins' : 'Themes' ) . '<\/span><\/a>/s',
			$html,
			$package_view->get_type()
		);
		self::assertStringNotContainsString( 'provider is unavailable', $current_source[1] );
		$save_actions = $this->action_group_by_class( $html, 'ran-booster-package-settings__save-actions' );
		if ( $is_plugin && $multisite ) {
			self::assertStringNotContainsString( '>Activate in WordPress</a>', $save_actions );
			self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $save_actions );
		} elseif ( $is_plugin ) {
			self::assertStringContainsString( '>Activate in WordPress</a>', $save_actions );
			self::assertStringNotContainsString( '>Activate plugin</a>', $save_actions );
		}
		self::assertStringContainsString( $install_another_link, $save_actions );
		// The Shell breadcrumb is the route back to the Managed list; the action bar no longer repeats it.
		self::assertStringNotContainsString( 'Back to Managed', $save_actions );
		$save_position            = strpos( $save_actions, 'data-ran-booster-package-settings-save' );
		$install_another_position = strpos( $save_actions, $install_another_link );
		self::assertIsInt( $save_position );
		self::assertIsInt( $install_another_position );
		self::assertLessThan( $install_another_position, $save_position );
		if ( ! $provider_available ) {
			self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Git provider unavailable.</div>', $html );
			self::assertStringNotContainsString( '<strong>Git provider unavailable.</strong>', $html );
			self::assertMatchesRegularExpression(
				'/<p class="ran-booster-package-summary__meta">\s*<span[^>]*>.*?<code>owner\/example<\/code>/s',
				$html,
				$package_view->get_type()
			);
		} else {
			self::assertStringContainsString(
				'<a href="https://github.com/owner/example" class="ran-booster-repository-link"',
				$html
			);
			self::assertMatchesRegularExpression(
				'~<a href="https://github.com/owner/example" class="ran-booster-repository-link"[^>]*>.*?<span>Open repository<span class="screen-reader-text"> owner/example</span> <span aria-hidden="true">↗</span><span class="screen-reader-text"> \(opens in a new tab\)</span></span></a>~s',
				$html,
				'The visible link text is Open repository; the repository name stays in the accessible name.'
			);
			$advanced_position = strpos( $html, '<div id="ran-booster-advanced-source-settings" class="ran-booster-update-source-card" data-ran-booster-ui-disclosure="package-update-source" data-ran-booster-ui-disclosure-density="prominent">' );
			self::assertIsInt( $advanced_position );
			$readiness_position = strpos( $html, 'id="ran-booster-branch-readiness"', $advanced_position );
			self::assertIsInt( $readiness_position );
			$branch_field_position = strpos( $html, 'id="ran-booster-repository-branch"', $advanced_position );
			self::assertIsInt( $branch_field_position );
			$source_footer_position = strpos( $html, 'data-ran-booster-update-source-footer', $advanced_position );
			self::assertIsInt( $source_footer_position );
			$reinstall_position = strpos( $html, 'data-ran-booster-settings-reinstall', $source_footer_position );
			self::assertIsInt( $reinstall_position );
			$automation_position = strpos( $html, 'name="ran_booster[deployment_policy]"' );
			self::assertIsInt( $automation_position );
			$operation_position = strpos( $html, 'class="ran-booster-settings-section ran-booster-package-operation-settings ran-booster-card"' );
			self::assertIsInt( $operation_position );
			$advanced_end = strrpos( substr( $html, 0, $operation_position ), '</details>' );
			self::assertIsInt( $advanced_end );
			self::assertStringNotContainsString( '<label for="ran-booster-deployment-policy">', $html );
			$select_position = strpos( $html, 'name="ran_booster[deployment_policy]"', $operation_position );
			self::assertIsInt( $select_position );
			self::assertMatchesRegularExpression( '/<select[^>]*id="ran-booster-deployment-policy"[^>]*aria-labelledby="ran-booster-package-operation-heading"[^>]*aria-describedby="ran-booster-deployment-policy-description"/', $html );
			$description_position = strpos( $html, 'id="ran-booster-deployment-policy-description"', $select_position );
			self::assertIsInt( $description_position );
			self::assertStringContainsString( 'Manual waits for an administrator. Automatic deploys on push.', $html );
			$notice_position = strpos( $html, 'data-ran-booster-local-development-warning', $description_position );
			self::assertIsInt( $notice_position );
			self::assertStringNotContainsString( 'data-ran-booster-reinstall-guidance', $html );
			self::assertStringNotContainsString( 'ran-booster-package-operation-settings__actions', $html );
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-reinstall-reason" class="ran-booster-reason-tooltip__bubble" role="tooltip"' ) );
			$operation_end = strpos( $html, '</section>', $operation_position );
			self::assertIsInt( $operation_end );
			$save_actions_position = strpos( $html, 'class="ran-booster-package-settings__save-actions"', $operation_end );
			self::assertIsInt( $save_actions_position );
			self::assertLessThan( $automation_position, $advanced_position );
			self::assertTrue( $advanced_position < $readiness_position );
			self::assertTrue( $readiness_position < $branch_field_position );
			self::assertTrue( $branch_field_position < $source_footer_position );
			self::assertTrue( $source_footer_position < $reinstall_position );
			self::assertTrue( $reinstall_position < $advanced_end );
			// Updates card holds the select (labelled by card heading), description, and notice; no inline action row.
			self::assertTrue( $operation_position < $select_position );
			self::assertTrue( $select_position < $description_position );
			self::assertTrue( $description_position < $notice_position );
			self::assertTrue( $notice_position < $operation_end );
			self::assertTrue( $operation_end < $save_actions_position );
			self::assertStringContainsString(
				'Save ' . $package_view->get_type() . ' settings',
				$html,
				$package_view->get_type()
			);
			self::assertStringNotContainsString( 'id="ran-booster-package-reinstall-heading"', $html );
			self::assertStringContainsString( 'id="ran-booster-advanced-source-settings"', $html );
			self::assertStringNotContainsString( 'id="ran-booster-source-tab-branch-heading"', $html );
			self::assertStringContainsString( 'ran-booster-branch-pane--direct', $html );
			self::assertStringContainsString(
				'id="ran-booster-package-edit-form" action="" method="POST" data-ran-booster-package-mutation',
				$html
			);
			$edit_form = $this->form_by_id( $html, 'ran-booster-package-edit-form' );
			self::assertStringContainsString( 'id="ran-booster-package-configuration-heading"', $edit_form );
			self::assertStringNotContainsString( 'id="ran-booster-advanced-source-settings"', $edit_form );
			self::assertStringNotContainsString( 'id="ran-booster-package-operation-heading"', $edit_form );
			self::assertSame(
				array( 'Repository', 'Updates' ),
				$this->h3_headings( $html ),
				$package_view->get_type()
			);
			self::assertStringContainsString(
				'id="ran-booster-package-danger-zone-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h3">Danger zone</span>',
				$html,
				$package_view->get_type()
			);
			self::assertStringContainsString(
				'data-ran-booster-ui-disclosure-heading="h3"',
				$html,
				$package_view->get_type()
			);
			self::assertStringContainsString(
				'id="ran-booster-update-source-heading" class="ran-booster-disclosure-card__title">Update source</span>',
				$html,
				$package_view->get_type()
			);
		}

		$danger_zone = $this->danger_zone( $html );
		$type        = $package_view->get_type();
		self::assertStringStartsWith( '<details id="ran-booster-package-danger-zone"', $danger_zone );
		self::assertStringNotContainsString( 'data-ran-booster-package-disclosure open', $danger_zone );
		self::assertLessThan( strpos( $danger_zone, '<form' ), strpos( $danger_zone, '<summary>' ) );
		self::assertSame( 2, substr_count( $danger_zone, 'data-ran-booster-confirmed-package-removal' ) );
		self::assertStringContainsString(
			'name="ran_booster[action]" value="' . $package_view->get_action( 'unlink' ) . '"',
			$danger_zone
		);
		self::assertStringContainsString(
			'name="ran_booster[action]" value="' . $package_view->get_action( 'unlink-delete' ) . '"',
			$danger_zone
		);
		$expected_identifier = (string) $package->get_identifier();
		self::assertStringContainsString(
			'name="_wpnonce" value="' . \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'unlink' ), $expected_identifier ) . '"',
			$danger_zone
		);
		self::assertStringContainsString(
			'name="_wpnonce" value="' . \RAN\Admin\PackageAdminController::package_nonce_action( $package_view->get_action( 'unlink-delete' ), $expected_identifier ) . '"',
			$danger_zone
		);
		self::assertSame( 2, substr_count( $danger_zone, 'name="ran_booster[expected_source_revision]" value="1"' ) );
		self::assertSame( 2, substr_count( $danger_zone, 'name="ran_booster[confirm_package_removal]" value="1" required' ) );
		self::assertSame( 2, substr_count( $danger_zone, 'data-ran-booster-package-removal-submit' ) );
		self::assertSame( 0, substr_count( $danger_zone, 'disabled data-ran-booster-package-removal-submit' ) );
		self::assertSame( 0, preg_match( '/<button\b[^>]*data-ran-booster-package-removal-submit[^>]*\bdisabled\b|<button\b[^>]*\bdisabled\b[^>]*data-ran-booster-package-removal-submit/', $danger_zone ) );
		self::assertStringContainsString(
			'name="ran_booster[' . $package_view->get_identifier_field() . ']" value="' . $package->get_identifier() . '"',
			$danger_zone
		);
		self::assertMatchesRegularExpression( '/Stop managing ' . preg_quote( $type, '/' ) . '\\s*<\\/button>/', $danger_zone );
		self::assertMatchesRegularExpression( '/Stop managing and delete ' . preg_quote( $type, '/' ) . '\\s*<\\/button>/', $danger_zone );
		self::assertStringContainsString(
			'plugin' === $type
				? 'Settings may be permanently removed, while incomplete cleanup may leave incompatible data. This is not a rollback.'
				: 'Active, parent and depended-on themes are protected.',
			$danger_zone
		);
	}

	public function test_edit_renders_only_the_saveable_credential_choices_without_a_default_preselect(): void {
		$cases = array(
			'authority, no own'     => array( true, null, array( '', 'credential_1', 'credential_2' ), 'credential_1' ),
			'package-only, no own'  => array( false, null, array( '' ), '' ),
			'package-only, own'     => array( false, 'credential_2', array( '', 'credential_2' ), 'credential_2' ),
			'package-only, own gap' => array( false, 'credential_2 ', array( '' ), '' ),
		);
		foreach ( $cases as $label => list( $authority, $own, $options, $selected ) ) {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => $authority,
			);
			$package_view                             = PackagePagePresenter::plugin();
			$package                                  = $this->package( $package_view );
			$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'provider-id', 'main', true, $own ) );
			$package_provider_settings = ProviderSettingsPresenter::package_choices(
				array(
					'default_provider' => 'gh',
					'providers'        => array(
						array(
							'code'                       => 'gh',
							'label'                      => 'GitHub',
							'owner_label'                => 'Owner',
							'repository_url_base'        => 'https://github.com/',
							'credentials_url'            => 'admin.php?page=ran-booster&tab=gh&view=credentials',
							'available'                  => true,
							'browse'                     => true,
							'credentialed_public_browse' => true,
							'provider_default_public_lookup_profile' => false,
							'deploy'                     => true,
							'webhooks'                   => true,
							'default_credential_id'      => 'credential_1',
							'credential_profiles'        => array( $this->credential_profile( 'credential_1' ), $this->credential_profile( 'credential_2' ) ),
							'public_lookup'              => null,
						),
					),
				),
				'gh',
				(string) $own
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html     = (string) ob_get_clean();
			$document = new \DOMDocument();
			$previous = libxml_use_internal_errors( true );
			$document->loadHTML( $html );
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			$xpath  = new \DOMXPath( $document );
			$values = array();
			$found  = $xpath->query( '//select[@id="ran-booster-credential-id"]/option' );
			foreach ( false === $found ? array() : $found as $option ) {
				$values[] = $option instanceof \DOMElement ? $option->getAttribute( 'value' ) : null;
			}
			$chosen = $xpath->query( '//select[@id="ran-booster-credential-id"]/option[@selected]' );

			self::assertSame( $options, $values, $label );
			self::assertSame( $selected, $chosen && $chosen->item( 0 ) instanceof \DOMElement ? $chosen->item( 0 )->getAttribute( 'value' ) : '', $label );
		}
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_source_warnings_keep_their_static_warning_envelopes(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package                   = $this->package( $package_view );
			$package_provider_settings = $this->provider_settings( true );
			$package_source            = array( 'unavailable' => true );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();
			self::assertMatchesRegularExpression( '/<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>\s*Booster will not reinterpret this package as a branch deployment\. Restore the update source <a href="https:\/\/example\.test\/wp-admin\/admin\.php\?page=ran-booster-extensions">add-on<\/a> to manage updates or stop managing the package\.\s*<\/p>\s*<\/div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>.*?<\/svg>\s*<\/div>/s', $html );
		}
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_unavailable_package_source_keeps_navigation_actions_without_save(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package                   = $this->package( $package_view );
			$package_provider_settings = $this->provider_settings( true );
			$package_source            = array( 'unavailable' => true );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();

			$base_url             = 'https://example.test/wp-admin/admin.php';
			$install_another_link = '<a class="ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline" href="' . $base_url . '?page=' . $package_view->get_create_page_slug() . '&amp;provider=gh&amp;open_picker=1">Install another ' . $package_view->get_type() . '</a>';
			$actions              = $this->action_group_by_class( $html, 'ran-booster-settings-actions' );

			self::assertStringNotContainsString( 'data-ran-booster-package-settings-save', $html, $package_view->get_type() );
			self::assertStringNotContainsString( 'data-ran-booster-card="package-edit"', $html, $package_view->get_type() );
			self::assertStringContainsString( $install_another_link, $actions, $package_view->get_type() );
			self::assertStringNotContainsString( 'Back to Managed', $actions, $package_view->get_type() );
		}
	}

	public function test_submitted_removal_actions_reopen_danger_zone_for_native_failures(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			foreach ( array( 'unlink', 'unlink-delete' ) as $action ) {
				$package                   = $this->package( $package_view );
				$package_provider_settings = $this->provider_settings( true );
				$submitted_package         = array( 'action' => $package_view->get_action( $action ) );
				$_POST['ran_booster']      = $submitted_package;

				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
				$html = (string) ob_get_clean();

				self::assertStringContainsString(
					'data-ran-booster-package-disclosure open',
					$this->danger_zone( $html ),
					$package_view->get_type() . ' ' . $action
				);
			}

			$submitted_package    = array( 'action' => $package_view->get_action( 'edit' ) );
			$_POST['ran_booster'] = $submitted_package;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString(
				'data-ran-booster-package-disclosure open',
				$this->danger_zone( $html ),
				$package_view->get_type()
			);
		}
	}

	public function test_explicit_source_view_opens_stable_advanced_disclosure_for_plugins_and_themes(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package                   = $this->package( $package_view );
			$package_provider_settings = $this->provider_settings( true );
			$package_source            = array( 'advanced_open' => true );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();

			self::assertStringContainsString(
				'<div id="ran-booster-advanced-source-settings" class="ran-booster-update-source-card" data-ran-booster-ui-disclosure="package-update-source" data-ran-booster-ui-disclosure-density="prominent">',
				$html,
				$package_view->get_type()
			);
			self::assertStringContainsString(
				'<details id="ran-booster-advanced-source-settings-disclosure" class="ran-booster-disclosure ran-booster-update-source__disclosure" data-ran-booster-ui-disclosure-fallback open>',
				$html,
				$package_view->get_type()
			);
		}
	}

	public function test_advanced_settings_anchor_is_on_the_disclosure_host_that_survives_mounting(): void {
		$package_view              = PackagePagePresenter::plugin();
		$package                   = $this->package( $package_view );
		$package_provider_settings = $this->provider_settings( true );
		$package_source            = array( 'advanced_open' => true );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit_html = (string) ob_get_clean();

		$edit_document = new \DOMDocument();
		$edit_document->loadHTML( '<?xml encoding="UTF-8">' . $edit_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$edit_xpath = new \DOMXPath( $edit_document );

		// On Edit, the public anchor sits on the collapsible Update source disclosure host (open by default).
		self::assertSame( 1.0, $edit_xpath->evaluate( 'count(//*[@id="ran-booster-advanced-source-settings"])' ) );
		self::assertSame( 1.0, $edit_xpath->evaluate( 'count(//div[@id="ran-booster-advanced-source-settings"][@data-ran-booster-ui-disclosure="package-update-source"])' ) );
		self::assertSame( 1.0, $edit_xpath->evaluate( 'count(//details[@id="ran-booster-advanced-source-settings-disclosure"][@open])' ) );

		// On Create, Update source is a top-level section carrying the public anchor, and Branch fields sit inside their closed-by-default disclosure.
		$explicit_provider      = false;
		$open_repository_picker = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$create_html = (string) ob_get_clean();

		$create_document = new \DOMDocument();
		$create_document->loadHTML( '<?xml encoding="UTF-8">' . $create_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$create_xpath = new \DOMXPath( $create_document );

		self::assertSame( 1.0, $create_xpath->evaluate( 'count(//*[@id="ran-booster-advanced-source-settings"])' ) );
		self::assertSame( 1.0, $create_xpath->evaluate( 'count(//section[@id="ran-booster-advanced-source-settings"][@aria-labelledby="ran-booster-package-source-heading"])' ) );
		self::assertSame( 1.0, $create_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="package-branch-advanced"]/details[@id="ran-booster-branch-advanced-disclosure"][@data-ran-booster-ui-disclosure-fallback][@data-ran-booster-package-disclosure])' ) );
	}

	public function test_edit_and_reinstall_snapshots_stay_authoritative_while_attempted_values_are_retained(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package                   = $this->package( $package_view );
			$package_provider_settings = $this->provider_settings( true );
			$submitted_package         = array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/attempted',
				'branch'                              => 'attempted-branch',
				'subdirectory'                        => 'attempted/path',
				'deployment_policy'                   => 'automatic',
				'provider_repository_id'              => 'attempted-id',
				'provider_repository_identity_source' => 'manual',
			);
			$_POST['ran_booster']      = $submitted_package;

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();

			$edit_form = $this->form_by_id( $html, 'ran-booster-package-edit-form' );
			self::assertStringContainsString( 'name="ran_booster[expected_provider]" value="gh"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_provider_repository_id]" value="provider-id"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_repository]" value="owner/example"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_branch]" value="main"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_credential_id]" value=""', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_subdirectory]" value=""', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_private]" value="0"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_package_slug]" value="example"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_deployment_policy]" value="manual"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_source]" value="branch"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[expected_source_revision]" value="1"', $edit_form );
			self::assertStringContainsString( 'name="_ran_booster_reinstall_nonce"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[reinstall_after_save]"', $html );
			self::assertStringContainsString( 'form="ran-booster-package-edit-form"', $html );
			self::assertStringNotContainsString( 'ran-booster-package-settings__reinstall-form', $html );
			self::assertStringContainsString( '<input type="hidden" name="ran_booster[provider]" class="ran-booster-provider-input" value="gh">', $edit_form );
			self::assertStringContainsString( '<input type="hidden" name="ran_booster[repository]" value="owner/example">', $edit_form );
			self::assertStringNotContainsString( 'owner/attempted', $html );
			self::assertMatchesRegularExpression( '/name="ran_booster\[branch\]"[^>]*value="attempted-branch"/', $html );
			self::assertMatchesRegularExpression( '/name="ran_booster\[subdirectory\]"[^>]*value="attempted\/path"/', $html );
			self::assertMatchesRegularExpression( '/<option value="automatic"[^>]*selected="selected"/', $html );
			self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">.*?<span>Branch · main<\/span>.*?<\/p>/s', $html );
			self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">.*?<span>Manual<\/span>.*?<\/p>/s', $html );
		}
	}

	public function test_installed_edit_locks_provider_and_repository_while_install_stays_editable(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package                   = $this->package( $package_view );
			$package_provider_settings = $this->provider_settings( true );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();

			$edit_form = $this->form_by_id( $html, 'ran-booster-package-edit-form' );
			self::assertStringContainsString( '<input type="hidden" name="ran_booster[provider]" class="ran-booster-provider-input" value="gh">', $edit_form );
			self::assertStringContainsString( '<input type="hidden" name="ran_booster[repository]" value="owner/example">', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[provider_repository_id]" class="ran-booster-provider-repository-id-input" value="provider-id"', $edit_form );
			self::assertStringContainsString( 'name="ran_booster[provider_repository_identity_source]" class="ran-booster-provider-repository-identity-source-input" value="stored"', $edit_form );
			if ( 1 !== preg_match( '/<select id="ran-booster-provider"([^>]*)>(.*?)<\/select>/s', $edit_form, $provider ) ) {
				self::fail( 'The Edit form must render the Git provider select.' );
			}
			self::assertStringContainsString( 'name="ran_booster[provider]"', $provider[1] );
			self::assertStringContainsString( 'aria-describedby="ran-booster-repository-fixed-description"', $provider[1] );
			self::assertStringContainsString( 'disabled="disabled"', $provider[1] );
			self::assertStringNotContainsString( 'ran-booster-provider-input', $provider[1], 'Only the hidden provider input carries the script hook.' );
			self::assertMatchesRegularExpression( '/<option value="gh"[^>]*selected="selected"[^>]*>GitHub<\/option>/', $provider[2] );
			self::assertSame( 1, substr_count( $edit_form, 'id="ran-booster-provider"' ), 'The provider id renders once.' );
			self::assertSame( 1, substr_count( $edit_form, 'ran-booster-provider-input' ), 'Exactly one control carries the provider script hook.' );
			self::assertStringNotContainsString( 'id="ran-booster-provider-name"', $edit_form );

			if ( 1 !== preg_match( '/<input id="ran-booster-repository-name"([^>]*)>/', $edit_form, $repository ) ) {
				self::fail( 'The Edit form must render the repository input.' );
			}
			self::assertStringContainsString( 'name="ran_booster[repository]"', $repository[1] );
			self::assertStringContainsString( 'value="owner/example"', $repository[1] );
			self::assertMatchesRegularExpression( '/ readonly(?:=["\']readonly["\'])?[ >]/', $repository[1] . ' ' );
			self::assertStringNotContainsString( 'disabled', $repository[1], 'The repository stays focusable and copyable.' );
			self::assertStringNotContainsString( ' required', $repository[1] );
			self::assertStringContainsString( 'aria-describedby="ran-booster-repository-fixed-description"', $repository[1] );
			self::assertSame( 1, substr_count( $edit_form, 'id="ran-booster-repository-name"' ) );
			self::assertStringContainsString( 'class="ran-booster-repository-field ran-booster-repository-field--readonly"', $edit_form );
			self::assertStringNotContainsString( 'ran-booster-open-repository-picker', $edit_form );
			self::assertStringNotContainsString( 'data-ran-booster-repository-locked', $edit_form );
			self::assertStringNotContainsString( '>Look up</button>', $edit_form );
			self::assertStringNotContainsString( 'repository-link', $edit_form );
			self::assertStringNotContainsString( 'target="_blank"', $this->fieldset_html( $edit_form ), 'The card no longer links the repository.' );

			$notice = '<div id="ran-booster-repository-fixed-description" class="notice notice-info inline ran-booster-settings-fields__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="info"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Provider and repository can&#039;t be changed after install.</p></div><svg class="ran-wp-ui-notice__icon"';
			self::assertSame( 1, substr_count( $edit_form, $notice ), 'The fixed-repository info Notice renders once.' );
			self::assertStringNotContainsString( 'can&#039;t change after install', $edit_form );
			self::assertStringNotContainsString( 'can\'t change after install', $edit_form );
			self::assertSame( 1, substr_count( $edit_form, 'id="ran-booster-repository-fixed-description"' ) );
			$fieldset = $this->fieldset_html( $edit_form );
			self::assertGreaterThan( (int) strpos( $fieldset, 'id="ran-booster-repository-name"' ), (int) strpos( $fieldset, 'id="ran-booster-repository-fixed-description"' ), 'The Notice follows the repository field.' );
			self::assertMatchesRegularExpression( '~' . preg_quote( $notice, '~' ) . '.*</div>\s*</div>\s*$~s', $fieldset, 'The Notice ends the fieldset.' );
			self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $html );
			self::assertStringNotContainsString( 'Only use Git provider plugins you trust', $html );
			self::assertStringNotContainsString( 'class="description">The Git provider', $html );

			self::assertMatchesRegularExpression( '/name="ran_booster\[credential_id\]"(?![^>]*disabled)[^>]*>/', $edit_form );
			self::assertMatchesRegularExpression( '/name="ran_booster\[branch\]"(?![^>]*disabled)[^>]*form="ran-booster-package-edit-form"/', $html );
			self::assertMatchesRegularExpression( '/name="ran_booster\[deployment_policy\]"(?![^>]*disabled)[^>]*>/', $html );

			// The Install page renders in its own scope so no Edit bindings leak into it.
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The included production view reads these parameters as local template variables.
			$create = ( static function ( PackagePagePresenter $package_view, array $package_provider_settings ): string {
				$explicit_provider      = false;
				$open_repository_picker = false;
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/create.php';

				return (string) ob_get_clean();
			} )( $package_view, $package_provider_settings );

			$create_form = $this->form_by_id( $create, 'ran-booster-package-create-form' );
			self::assertMatchesRegularExpression( '/<select id="ran-booster-provider" name="ran_booster\[provider\]" class="ran-booster-provider-input" >/', $create_form );
			self::assertStringNotContainsString( 'data-ran-booster-provider-trust-notice', $create_form );
			self::assertMatchesRegularExpression( '/<select id="ran-booster-provider"(?![^>]*disabled)[^>]*>/', $create_form );
			self::assertMatchesRegularExpression( '/ran-booster-open-repository-picker"(?![^>]*disabled)[^>]*>/', $create_form );
			self::assertStringNotContainsString( ' readonly', $create_form );
			self::assertStringNotContainsString( 'ran-booster-repository-field--readonly', $create_form );
			self::assertStringNotContainsString( 'data-ran-booster-repository-locked', $create_form );
			self::assertMatchesRegularExpression( '/<input id="ran-booster-repository-name" name="ran_booster\[repository\]"[^>]*required>/', $create_form );
			self::assertMatchesRegularExpression( '/class="[^"]*ran-booster-open-repository-picker"[^>]*>[^<]+<\/button>/', $create_form );
			self::assertStringNotContainsString( 'ran-booster-open-repository-picker" data-package-type="' . $package_view->get_type() . '"  disabled', $create_form );
			self::assertStringNotContainsString( 'ran-booster-repository-fixed-description', $create );
			self::assertStringNotContainsString( '<input type="hidden" name="ran_booster[provider]"', $create_form );
		}
	}

	public function test_edit_source_choices_use_in_place_navigation_with_anchored_fallback(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			foreach ( array( 'branch', 'release_asset' ) as $package_source_view ) {
				$identifier_value       = 'plugin' === $package_view->get_type() ? 'example/example.php' : 'example-theme';
				$package_source_mode    = 'edit';
				$package_return_args    = array(
					'return_type'     => $package_view->get_type(),
					'return_provider' => 'gh',
					'return_s'        => 'Rock&provider=bb&page=other#frag+more',
				);
				$package_current_source = 'branch' === $package_source_view ? 'release_asset' : 'branch';
				$package_source_choices = array();
				foreach (
					array(
						'branch'        => 'Branch',
						'release_asset' => 'Releases',
					) as $source_key => $heading
				) {
					$package_source_choices[ $source_key ] = array(
						'heading'           => $heading,
						'description'       => $heading . ' description',
						'url'               => 'https://example.test/wp-admin/admin.php?page=' . $package_view->get_page_slug() . '&source_view=' . $source_key,
						'disabled'          => false,
						'client_hydratable' => false,
					);
				}

				ob_start();
				require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
				$html = (string) ob_get_clean();

				self::assertSame( 1, substr_count( $html, '#ran-booster-advanced-source-settings" hx-get=' ), $package_view->get_type() );
				self::assertSame( 1, substr_count( $html, 'hx-target="#wpbody-content" hx-select="#wpbody-content" hx-swap="outerHTML show:none"' ), $package_view->get_type() );
				self::assertSame( 1, substr_count( $html, 'hx-push-url="true" hx-history="false" hx-sync="closest [data-ran-booster-source-controls]:replace"' ), $package_view->get_type() );
				self::assertSame( 1, substr_count( $html, 'data-ran-booster-enhanced-mutation data-ran-booster-error-target="#ran-booster-package-mutation-error"' ), $package_view->get_type() );
				self::assertStringNotContainsString( 'https://example.test', $html, $package_view->get_type() );
				self::assertSame( 1, substr_count( $html, 'hx-get="/wp-admin/admin.php?' ), $package_view->get_type() );
				self::assertMatchesRegularExpression( '/hx-get="[^"]*return_type=' . $package_view->get_type() . '&amp;return_provider=gh&amp;return_s=Rock%26provider%3Dbb%26page%3Dother%23frag%2Bmore"/', $html );
				self::assertStringContainsString( '>Branch</strong>', $html, $package_view->get_type() );
				self::assertStringContainsString( '>Releases</strong>', $html, $package_view->get_type() );
				self::assertStringContainsString( '<legend class="screen-reader-text">Update source</legend>', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'id="ran-booster-package-source-heading"', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'ran-booster-package-source__header', $html, $package_view->get_type() );
				self::assertStringNotContainsString( '<header', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'aria-labelledby="ran-booster-package-source-heading"', $html, $package_view->get_type() );
				self::assertStringContainsString( 'ran-booster-package-source--navigation', $html, $package_view->get_type() );
				self::assertStringContainsString( 'ran-booster-source-choices--navigation ran-booster-provider-task-tabs', $html, $package_view->get_type() );
				self::assertStringContainsString( '<ul class="filter-links ran-section-navigation ran-section-navigation--thin">', $html, $package_view->get_type() );
				self::assertSame( 2, substr_count( $html, 'ran-booster-provider-task-tab ran-section-navigation__link' ), $package_view->get_type() );
				self::assertSame( 2, substr_count( $html, '<li>' ), $package_view->get_type() );
				self::assertStringNotContainsString( 'nav-tab', $html, $package_view->get_type() );
				self::assertSame( 1, substr_count( $html, ' current"' ), $package_view->get_type() );
				self::assertStringContainsString( 'role="navigation" aria-label="Update source settings"', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'Viewing settings does not change the update source.', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'Selecting it does not install the package.', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'aria-controls=', $html, $package_view->get_type() );
				// The method in use gets the shared dot with its hidden label and no text badge.
				self::assertStringNotContainsString( 'ran-booster-source-choice__current-source', $html, $package_view->get_type() );
				self::assertStringNotContainsString( '>Active<', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'ran-wp-ui-badge', $html, $package_view->get_type() );
				self::assertSame( 1, substr_count( $html, 'ran-booster-provider-task-tab__source-indicator' ), $package_view->get_type() );
				self::assertSame( 1, substr_count( $html, '<span class="screen-reader-text">In use</span>' ), $package_view->get_type() );
				self::assertMatchesRegularExpression(
					'/data-ran-booster-source-choice="' . $package_current_source . '"[^>]*>[\\s\\S]*?<span class="ran-booster-provider-task-tab__source-indicator" title="In use" aria-hidden="true"><\\/span><span class="screen-reader-text">In use<\\/span>/',
					$html,
					$package_view->get_type()
				);
				self::assertStringContainsString( 'ran-booster-source-choice__content', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'Current source', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'Branch description', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'Releases meta', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'ran-booster-source-choice__radio', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'ran-booster-source-choice__navigation-cue', $html, $package_view->get_type() );
				self::assertMatchesRegularExpression(
					'/<span(?=[^>]*aria-current="page")(?=[^>]*tabindex="-1")(?=[^>]*data-ran-booster-source-choice="' . $package_source_view . '")[^>]*>/',
					$html,
					$package_view->get_type()
				);
			}
		}
	}

	public function test_disabled_source_choice_remains_readable_focusable_and_explains_itself(): void {
		$package_view           = PackagePagePresenter::plugin();
		$package_source_mode    = 'create';
		$package_source_view    = 'branch';
		$repository_found       = true;
		$package_source_choices = array(
			'branch'        => array(
				'heading'           => 'Branch',
				'description'       => 'Deploy the configured branch.',
				'url'               => '',
				'disabled'          => false,
				'client_hydratable' => false,
			),
			'release_asset' => array(
				'heading'           => 'Published releases',
				'description'       => 'Published releases require the repository root.',
				'url'               => '',
				'disabled'          => true,
				'client_hydratable' => false,
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression(
			'/data-ran-booster-source-choice="release_asset"[^>]*aria-disabled="true"|aria-disabled="true"[^>]*data-ran-booster-source-choice="release_asset"/',
			$html
		);
		// Source choice buttons keep only their short stable heading inside <button> and expose description via aria-describedby.
		self::assertStringContainsString( 'aria-labelledby="ran-booster-source-tab-release_asset-heading"', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-source-tab-release_asset-description"', $html );
		self::assertMatchesRegularExpression(
			'/<button\b[^>]*id="ran-booster-source-tab-release_asset"[^>]*>\s*<span class="ran-booster-inline-label">.*?<strong id="ran-booster-source-tab-release_asset-heading" data-ran-booster-source-heading>Published releases<\/strong><\/span>\s*<\/button>/s',
			$html
		);
		self::assertStringContainsString( 'id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description>Published releases require the repository root.</small>', $html );
		self::assertStringNotContainsString( ' title="', $html );
		self::assertStringNotContainsString( 'aria-controls=', $html );
		self::assertStringNotContainsString( ' disabled=', $html );
	}

	public function test_edit_source_tabs_keep_a_disabled_releases_tab_visible_with_its_reason(): void {
		$package_view           = PackagePagePresenter::plugin();
		$package_source_mode    = 'edit';
		$package_source_view    = 'branch';
		$package_current_source = 'branch';
		$package_source_choices = array(
			'branch'        => array(
				'heading'           => 'Branch',
				'description'       => 'Deploy the configured branch.',
				'url'               => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&source_view=branch',
				'disabled'          => false,
				'client_hydratable' => false,
			),
			'release_asset' => array(
				'heading'           => 'Releases',
				'description'       => 'Releases need the repository root.',
				'url'               => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&source_view=release_asset',
				'disabled'          => true,
				'client_hydratable' => false,
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
		$html = (string) ob_get_clean();

		if ( 1 !== preg_match( '/<button id="ran-booster-source-tab-release_asset"[^>]*>/', $html, $tab ) ) {
			self::fail( 'The disabled Releases tab must render as a button.' );
		}
		self::assertStringContainsString( 'aria-disabled="true"', $tab[0] );
		self::assertStringContainsString( 'title="Releases need the repository root."', $tab[0] );
		self::assertStringContainsString( 'is-disabled', $tab[0] );
		self::assertStringContainsString( 'ran-booster-provider-task-tab ran-section-navigation__link', $tab[0] );
		self::assertStringNotContainsString( ' disabled=', $tab[0] );
		self::assertStringContainsString( '>Releases</strong>', $html );
		// Only the active method carries the dot; the disabled tab does not.
		self::assertSame( 1, substr_count( $html, 'ran-booster-provider-task-tab__source-indicator' ) );
	}

	public function test_add_source_cards_markup_is_unchanged_by_the_shared_tab_strip(): void {
		$package_view           = PackagePagePresenter::plugin();
		$package_source_mode    = 'create';
		$package_source_view    = 'branch';
		$package_source_choices = array();
		foreach (
			array(
				'branch'        => 'Branch',
				'release_asset' => 'Releases',
			) as $source_key => $heading
		) {
			$package_source_choices[ $source_key ] = array(
				'heading'           => $heading,
				'description'       => $heading . ' description',
				'url'               => '',
				'disabled'          => 'release_asset' === $source_key,
				'client_hydratable' => 'branch' === $source_key,
			);
		}

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
		$html = (string) ob_get_clean();

		$expected = file_get_contents( dirname( __DIR__ ) . '/fixtures/source-choices-create.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a repository fixture in a test.
		self::assertIsString( $expected );
		// Indentation is template whitespace; every tag, attribute and text node is pinned.
		self::assertSame( preg_replace( '/\s+/', ' ', $expected ), preg_replace( '/\s+/', ' ', $html ) );
		self::assertStringNotContainsString( 'ran-section-navigation', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-task-tab', $html );
	}

	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public static function source_card_state_provider(): array {
		$states = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'create', 'edit' ) as $mode ) {
				foreach ( array( false, true ) as $fallback ) {
					$states[ $type . ' ' . $mode . ( $fallback ? ' fallback' : ' default' ) ] = array( $type, $mode, $fallback );
				}
			}
		}

		return $states;
	}

	#[DataProvider( 'source_card_state_provider' )]
	public function test_source_cards_render_no_meta_line_in_any_context( string $type, string $mode, bool $fallback ): void {
		$package_source_mode = $mode;
		$package_view        = 'plugin' === $type ? PackagePagePresenter::plugin() : PackagePagePresenter::theme();
		$page_url            = 'https://example.test/wp-admin/admin.php?page=' . $package_view->get_page_slug();

		$package_source_choices = $package_view->get_source_choice_defaults( $page_url, $fallback, $mode );
		foreach ( $package_source_choices as $choice ) {
			self::assertFalse( array_key_exists( 'meta', $choice ), 'The projection carries no meta key.' );
		}
		// A legacy filter that still supplies meta must not bring the line back.
		foreach ( $package_source_choices as $key => $choice ) {
			$package_source_choices[ $key ]['meta'] = 'Legacy meta text';
		}
		$package_source_choices['release_asset']['disabled'] = ! $fallback;
		$package_source_view                                 = 'branch';
		$package_current_source                              = 'branch';
		$identifier_value                                    = 'plugin' === $type ? 'example/example.php' : 'example-theme';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '>Releases</strong>', $html );
		self::assertStringNotContainsString( 'signed push', $html );
		self::assertStringNotContainsString( 'through WordPress', $html );
		self::assertStringNotContainsString( 'Deploy when new packages are released.', $html, 'The pane strapline never doubles the card sub-lines.' );
		if ( 'create' === $mode ) {
			self::assertStringContainsString( 'Install from published releases.', $html );
			self::assertStringContainsString( 'Follows the repository&#039;s default branch.', $html );
			self::assertStringContainsString( 'Installs the files as committed. Booster runs no build steps, so built assets must be committed, or you will need to trigger this process manually.', $html );
			self::assertStringContainsString( '<span id="ran-booster-source-tab-release_asset-meta" class="ran-booster-source-choice__meta" data-ran-booster-source-meta hidden></span>', $html );
		} else {
			self::assertStringNotContainsString( 'data-ran-booster-source-meta', $html );
			self::assertStringNotContainsString( 'ran-booster-source-choice__meta', $html );
		}
		self::assertStringNotContainsString( 'Legacy meta text', $html );
		self::assertStringNotContainsString( 'Included with Booster', $html );
		self::assertStringNotContainsString( 'Choose repository first', $html );
		self::assertStringNotContainsString( 'Git provider capability required', $html );
	}

	public function test_unavailable_edit_source_choice_does_not_reference_a_missing_pane(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$identifier_value       = 'plugin' === $package_view->get_type() ? 'example/example.php' : 'example-theme';
			$package_source_mode    = 'edit';
			$package_source_view    = 'branch';
			$package_current_source = 'branch';
			$package_source_choices = array(
				'branch'        => array(
					'heading'           => 'Branch',
					'description'       => 'Deploy the configured branch.',
					'url'               => 'https://example.test/wp-admin/admin.php?page=' . $package_view->get_page_slug() . '&source_view=branch',
					'disabled'          => false,
					'client_hydratable' => false,
				),
				'release_asset' => array(
					'heading'           => 'Releases',
					'description'       => 'Published releases are unavailable.',
					'url'               => '',
					'disabled'          => true,
					'client_hydratable' => false,
				),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/source-choices.php';
			$html = (string) ob_get_clean();

			self::assertStringContainsString( 'aria-disabled="true"', $html, $package_view->get_type() );
			self::assertStringNotContainsString( 'aria-controls=', $html, $package_view->get_type() );
			self::assertMatchesRegularExpression(
				'/<span(?=[^>]*aria-current="page")(?=[^>]*tabindex="-1")(?=[^>]*data-ran-booster-source-choice="branch")[^>]*>/',
				$html,
				$package_view->get_type()
			);
		}
	}

	/** @return list<array{PackagePagePresenter, PackageSource, bool}> */
	public static function operation_card_matrix(): array {
		$rows = array();
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $view ) {
			foreach ( array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) as $source ) {
				foreach ( 'plugin' === $view->get_type() ? array( true, false ) : array( false ) as $active ) {
					$rows[] = array( $view, $source, $active );
				}
			}
		}

		return $rows;
	}

	#[DataProvider( 'operation_card_matrix' )]
	public function test_package_operation_card_is_symmetrical_across_sources(
		PackagePagePresenter $package_view,
		PackageSource $current_source,
		bool $already_active
	): void {
		$package = $this->package( $package_view );
		$package->set_source( $current_source, 2 );
		$package_provider_settings                  = $this->provider_settings( true );
		$package_source                             = array(
			'current'           => $current_source->value,
			'selected'          => $current_source->value,
			'unavailable'       => false,
			'advanced_sections' => array(),
		);
		$development_environment_detected           = true;
		$GLOBALS['ran_booster_bulk_active_plugins'] = $already_active && 'plugin' === $package_view->get_type() ? array( 'example/example.php' ) : array();
		// The activation link is capability-gated; grant it explicitly instead of relying on whichever capability double loaded first.
		$had_capabilities                         = array_key_exists( 'ran_booster_test_capabilities', $GLOBALS );
		$previous_capabilities                    = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'activate_plugins'      => true,
			'activate_plugin'       => true,
			'deactivate_plugin'     => true,
			'switch_themes'         => true,
			'manage_network_themes' => true,
		);
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_update_source_actions'] = array(
			static function ( string $current, string $selected ): void {
				if ( 'release_asset' === $current && 'release_asset' === $selected ) {
					echo '<button type="button" data-ran-booster-managed-release-review>Review release</button>';
				}
			},
		);

		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		} finally {
			$html = (string) ob_get_clean();
			unset( $GLOBALS['ran_booster_bulk_active_plugins'], $GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_update_source_actions'] );
			if ( $had_capabilities ) {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
			} else {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}
		}

		$source_start = strpos( $html, 'id="ran-booster-advanced-source-settings"' );
		self::assertIsInt( $source_start );
		$operation_start = strpos( $html, 'ran-booster-package-operation-settings ran-booster-card' );
		self::assertIsInt( $operation_start );
		$source_card   = substr( $html, $source_start, $operation_start - $source_start );
		$operation_end = strpos( $html, '</section>', $operation_start );
		self::assertIsInt( $operation_end );
		$card = substr( $html, $operation_start, $operation_end - $operation_start );

		$branch   = PackageSource::BRANCH === $current_source;
		$needles  = array(
			'name="ran_booster[deployment_policy]"',
			$branch ? 'Automatic deploys on push.' : 'Automatic installs validated releases.',
			'data-ran-booster-local-development-warning',
		);
		$previous = -1;
		foreach ( $needles as $needle ) {
			$position = strpos( $card, $needle );
			if ( false === $position ) {
				self::fail( 'Missing in Updates card: ' . $needle );
			}
			self::assertGreaterThan( $previous, $position, $needle );
			$previous = $position;
		}
		// Updates card holds only the select and notices; commit actions live in the Update source footer and Activate sits beside Save.
		self::assertStringNotContainsString( 'ran-booster-package-operation-settings__actions', $card );
		self::assertStringNotContainsString( 'data-ran-booster-settings-reinstall', $card );
		self::assertStringNotContainsString( 'data-ran-booster-managed-release-review', $card );
		self::assertStringNotContainsString( '>Activate ', $card );
		self::assertStringNotContainsString( '>Deactivate ', $card );

		$footer_start = strpos( $source_card, 'data-ran-booster-update-source-footer' );
		self::assertIsInt( $footer_start );
		$footer = substr( $source_card, $footer_start );
		self::assertSame( $branch, str_contains( $footer, 'data-ran-booster-settings-reinstall' ) );
		self::assertSame( ! $branch, str_contains( $footer, 'data-ran-booster-managed-release-review' ) );

		$save_actions = $this->action_group_by_class( $html, 'ran-booster-package-settings__save-actions' );
		if ( 'plugin' === $package_view->get_type() ) {
			self::assertStringNotContainsString( '>Activate plugin</a>', $save_actions );
			self::assertSame( ! $already_active, str_contains( $save_actions, '>Activate in WordPress</a>' ) );
			self::assertSame( $already_active, str_contains( $save_actions, '>Deactivate in WordPress</a>' ) );
		} else {
			self::assertSame( ! $already_active, str_contains( $save_actions, '>Activate theme</a>' ) );
			self::assertStringNotContainsString( 'Deactivate', $save_actions );
		}
	}

	public function test_edit_view_wordpress_activation_links_and_filtered_screen_urls(): void {
		/**
		 * @param array<string, bool> $capabilities
		 * @param list<string>        $active_plugins
		 */
		$render = function (
			PackagePagePresenter $package_view,
			\RAN\Package $package,
			array $capabilities,
			bool $multisite = false,
			array $active_plugins = array()
		): string {
			self::assertNotSame( '', $package_view->get_type() );
			self::assertNotSame( '', (string) $package->get_repository() );
			$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
			$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
			$GLOBALS['ran_booster_bulk_active_plugins']      = $active_plugins;
			$had_capabilities                                = array_key_exists( 'ran_booster_test_capabilities', $GLOBALS );
			$previous_capabilities                           = $GLOBALS['ran_booster_test_capabilities'] ?? null;
			$GLOBALS['ran_booster_test_capabilities']        = $capabilities;
			$package_provider_settings                       = $this->provider_settings( true );

			ob_start();
			try {
				require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			} finally {
				$html = (string) ob_get_clean();
				unset( $GLOBALS['ran_booster_bulk_active_plugins'] );
				$GLOBALS['ran_booster_package_view_multisite']   = false;
				$GLOBALS['ran_booster_dashboard_test_multisite'] = false;
				if ( $had_capabilities ) {
					$GLOBALS['ran_booster_test_capabilities'] = $previous_capabilities;
				} else {
					unset( $GLOBALS['ran_booster_test_capabilities'] );
				}
			}

			return $html;
		};

		$plugin_view = PackagePagePresenter::plugin();
		$plugin      = $this->package( $plugin_view );
		$full_caps   = array(
			'activate_plugins'       => true,
			'activate_plugin'        => true,
			'deactivate_plugin'      => true,
			'manage_network_plugins' => true,
			'switch_themes'          => true,
			'manage_network_themes'  => true,
		);

		// Inactive single-site plugin shows Activate in WordPress with encoded plugin, nonce, and display-name search filter.
		$inactive_html = $render( $plugin_view, $plugin, $full_caps, false, array() );
		$expected_act  = 'https://example.test/wp-admin/plugins.php?action=activate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'activate-plugin_example/example.php' ) ) . '&amp;s=Example%20package';
		self::assertStringContainsString( 'href="' . $expected_act . '">Activate in WordPress</a>', $inactive_html );
		self::assertStringNotContainsString( '>Activate plugin</a>', $inactive_html );
		self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $inactive_html );

		// Active single-site plugin shows Deactivate in WordPress with encoded plugin, nonce, and display-name search filter.
		$active_html    = $render( $plugin_view, $plugin, $full_caps, false, array( 'example/example.php' ) );
		$expected_deact = 'https://example.test/wp-admin/plugins.php?action=deactivate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'deactivate-plugin_example/example.php' ) ) . '&amp;s=Example%20package';
		self::assertStringContainsString( 'href="' . $expected_deact . '">Deactivate in WordPress</a>', $active_html );
		self::assertStringNotContainsString( '>Activate in WordPress</a>', $active_html );

		// Capability guards: missing activate_plugins or per-plugin meta capability hides the respective action link.
		$no_activate_plugins = $render(
			$plugin_view,
			$plugin,
			array(
				'activate_plugins'  => false,
				'activate_plugin'   => true,
				'deactivate_plugin' => true,
			),
			false,
			array( 'example/example.php' )
		);
		self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $no_activate_plugins );
		self::assertStringNotContainsString( 'Open WordPress Plugins', $no_activate_plugins );

		$no_deactivate_meta = $render(
			$plugin_view,
			$plugin,
			array(
				'activate_plugins'  => true,
				'activate_plugin'   => true,
				'deactivate_plugin' => false,
			),
			false,
			array( 'example/example.php' )
		);
		self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $no_deactivate_meta );
		self::assertStringContainsString( 'Open WordPress Plugins', $no_deactivate_meta );

		$no_activate_meta = $render(
			$plugin_view,
			$plugin,
			array(
				'activate_plugins'  => true,
				'activate_plugin'   => false,
				'deactivate_plugin' => true,
			),
			false,
			array()
		);
		self::assertStringNotContainsString( '>Activate in WordPress</a>', $no_activate_meta );

		// Multisite active and inactive plugins omit single-site activate/deactivate actions and keep the filtered network link (#576).
		foreach ( array( array(), array( 'example/example.php' ) ) as $active_plugins ) {
			$network_html = $render( $plugin_view, $plugin, $full_caps, true, $active_plugins );
			self::assertStringNotContainsString( '>Activate in WordPress</a>', $network_html );
			self::assertStringNotContainsString( '>Deactivate in WordPress</a>', $network_html );
			self::assertMatchesRegularExpression(
				'/href="https:\/\/example\.test\/wp-admin\/network\/plugins\.php\?s=Example%20package"[^>]*>.*?<span>Open WordPress Plugins<\/span><\/a>/s',
				$network_html
			);
		}

		// Reserved characters in display names are safely URL-encoded in the filtered WordPress screen and activation links.
		$special_name = 'Acme & Sons + More #1';
		$plugin->name = $special_name;
		$encoded      = rawurlencode( $special_name );
		$special_plug = $render( $plugin_view, $plugin, $full_caps, false, array() );
		self::assertMatchesRegularExpression(
			'/href="https:\/\/example\.test\/wp-admin\/plugins\.php\?s=' . preg_quote( $encoded, '/' ) . '"[^>]*>.*?<span>Open WordPress Plugins<\/span><\/a>/s',
			$special_plug
		);
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/plugins.php?action=activate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'activate-plugin_example/example.php' ) ) . '&amp;s=' . $encoded . '">Activate in WordPress</a>',
			$special_plug
		);
		$special_active_plug = $render( $plugin_view, $plugin, $full_caps, false, array( 'example/example.php' ) );
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/plugins.php?action=deactivate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'deactivate-plugin_example/example.php' ) ) . '&amp;s=' . $encoded . '">Deactivate in WordPress</a>',
			$special_active_plug
		);

		$theme_view  = PackagePagePresenter::theme();
		$theme       = $this->package( $theme_view );
		$theme->name = $special_name;
		$special_thm = $render( $theme_view, $theme, $full_caps, false, array() );
		self::assertMatchesRegularExpression(
			'/href="https:\/\/example\.test\/wp-admin\/themes\.php\?search=' . preg_quote( $encoded, '/' ) . '"[^>]*>.*?<span>Open WordPress Themes<\/span><\/a>/s',
			$special_thm
		);
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/themes.php?action=activate&amp;stylesheet=example-theme&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'switch-theme_example-theme' ) ) . '">Activate theme</a>',
			$special_thm
		);

		// Multisite theme enable link uses WordPress network/themes.php's theme= query parameter.
		$network_theme_html = $render( $theme_view, $theme, $full_caps, true, array() );
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/network/themes.php?action=enable&amp;theme=example-theme&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'enable-theme_example-theme' ) ) . '">Enable theme</a>',
			$network_theme_html
		);
		self::assertStringNotContainsString( 'action=enable&amp;stylesheet=', $network_theme_html );

		// Blank package name falls back via get_display_name() to the identifier on activate/deactivate links.
		$fallback_plugin       = $this->package( $plugin_view );
		$fallback_plugin->name = '   ';
		$fallback_inactive     = $render( $plugin_view, $fallback_plugin, $full_caps, false, array() );
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/plugins.php?action=activate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'activate-plugin_example/example.php' ) ) . '&amp;s=example%2Fexample.php">Activate in WordPress</a>',
			$fallback_inactive
		);

		// Truly empty get_display_name() with a valid identifier omits s= from activate/deactivate links.
		$empty_display_plugin                        = $this->package( $plugin_view );
		$empty_display_plugin->display_name_override = '   ';
		$empty_display_inactive                      = $render( $plugin_view, $empty_display_plugin, $full_caps, false, array() );
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/plugins.php?action=activate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'activate-plugin_example/example.php' ) ) . '">Activate in WordPress</a>',
			$empty_display_inactive
		);
		$empty_display_active = $render( $plugin_view, $empty_display_plugin, $full_caps, false, array( 'example/example.php' ) );
		self::assertStringContainsString(
			'href="https://example.test/wp-admin/plugins.php?action=deactivate&amp;plugin=example%2Fexample.php&amp;_wpnonce=' . esc_attr( wp_create_nonce( 'deactivate-plugin_example/example.php' ) ) . '">Deactivate in WordPress</a>',
			$empty_display_active
		);

		// Empty display name and identifier fall back cleanly to the unfiltered WordPress screen URL.
		$blank_plugin       = new RepeatPackageViewPackage( '' );
		$blank_plugin->name = '   ';
		$blank_plugin->set_repository( $plugin->get_repository() );
		$blank_plugin_html = $render( $plugin_view, $blank_plugin, $full_caps, false, array() );
		self::assertMatchesRegularExpression(
			'/href="https:\/\/example\.test\/wp-admin\/plugins\.php"[^>]*>.*?<span>Open WordPress Plugins<\/span><\/a>/s',
			$blank_plugin_html
		);
		self::assertStringNotContainsString( '>Activate in WordPress</a>', $blank_plugin_html );

		$blank_theme       = new RepeatPackageViewPackage( '' );
		$blank_theme->name = '';
		$blank_theme->set_repository( $theme->get_repository() );
		$blank_theme_html = $render( $theme_view, $blank_theme, $full_caps, false, array() );
		self::assertMatchesRegularExpression(
			'/href="https:\/\/example\.test\/wp-admin\/themes\.php"[^>]*>.*?<span>Open WordPress Themes<\/span><\/a>/s',
			$blank_theme_html
		);
	}

	public function test_package_operation_card_renders_no_empty_action_group(): void {
		$package_view = PackagePagePresenter::plugin();
		$package      = $this->package( $package_view );
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$package_provider_settings                  = $this->provider_settings( true );
		$package_source                             = array(
			'current'           => 'release_asset',
			'selected'          => 'release_asset',
			'unavailable'       => false,
			'advanced_sections' => array(),
		);
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'example/example.php' );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$html = (string) ob_get_clean();
		unset( $GLOBALS['ran_booster_bulk_active_plugins'] );

		// Plugin already active and no Update source footer action: no empty footer band or action group.
		self::assertStringContainsString( 'name="ran_booster[deployment_policy]"', $html );
		self::assertStringNotContainsString( 'ran-booster-package-operation-settings__actions', $html );
		self::assertStringNotContainsString( 'data-ran-booster-update-source-footer', $html );
	}

	/** @return list<array{PackagePagePresenter, PackageSource, bool}> */
	public static function branch_view_source_matrix(): array {
		return array(
			array( PackagePagePresenter::plugin(), PackageSource::BRANCH, false ),
			array( PackagePagePresenter::theme(), PackageSource::BRANCH, false ),
			array( PackagePagePresenter::plugin(), PackageSource::RELEASE_ASSET, true ),
			array( PackagePagePresenter::theme(), PackageSource::RELEASE_ASSET, true ),
		);
	}

	#[DataProvider( 'branch_view_source_matrix' )]
	public function test_branch_view_keeps_its_stable_shell_and_advanced_sections_for_every_current_source(
		PackagePagePresenter $package_view,
		PackageSource $current_source,
		bool $branch_settings_inactive
	): void {
			$package = $this->package( $package_view );
			$package->set_source( $current_source, 2 );

			$package_provider_settings = $this->provider_settings( true );
			$package_source            = array(
				'current'           => $current_source->value,
				'selected'          => PackageSource::BRANCH->value,
				'unavailable'       => false,
				'advanced_sections' => array( '<div class="ran-booster-release-return">Return action<ul class="ran-booster-readiness-list"><!-- ran-booster:return-branch-webhook-readiness --></ul></div>' ),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'data-ran-booster-card="package-edit"', $html, $package_view->get_type() );

			if ( $branch_settings_inactive ) {
				self::assertStringNotContainsString( 'id="ran-booster-source-tab-branch-heading"', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'id="ran-booster-source-pane-branch"', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'data-ran-booster-settings-reinstall', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'id="ran-booster-repository-branch"', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'id="ran-booster-repository-subdirectory"', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'ran-booster-branch-settings', $html, $package_view->get_type() );
				self::assertStringNotContainsString( 'id="ran-booster-branch-readiness"', $html, $package_view->get_type() );
				self::assertStringNotContainsString( '<!-- ran-booster:return-branch-webhook-readiness -->', $html, $package_view->get_type() );
				self::assertStringContainsString( 'class="ran-booster-release-return"', $html, $package_view->get_type() );
				self::assertStringContainsString( '<strong>Webhook secret</strong>', $html, $package_view->get_type() );
				self::assertStringContainsString( '<strong>Webhook receiver</strong>', $html, $package_view->get_type() );
				$return_position  = strpos( $html, 'class="ran-booster-release-return"' );
				$webhook_position = strpos( $html, '<strong>Webhook secret</strong>' );
				self::assertIsInt( $return_position, $package_view->get_type() );
				self::assertIsInt( $webhook_position, $package_view->get_type() );
				self::assertTrue( $return_position < $webhook_position, $package_view->get_type() );
				return;
			}

			self::assertStringNotContainsString( 'id="ran-booster-source-tab-branch-heading"', $html, $package_view->get_type() );
			self::assertStringContainsString( 'ran-booster-branch-pane--direct', $html, $package_view->get_type() );
			$branch_pane_position = strpos( $html, 'id="ran-booster-source-pane-branch"' );
			$return_position      = strpos( $html, 'class="ran-booster-release-return"' );
			self::assertIsInt( $branch_pane_position, $package_view->get_type() );
			self::assertIsInt( $return_position, $package_view->get_type() );
			self::assertTrue( $branch_pane_position < $return_position, $package_view->get_type() );

			self::assertMatchesRegularExpression(
				'/data-ran-booster-branch-fields\s*>/',
				$html,
				$package_view->get_type()
			);
			self::assertDoesNotMatchRegularExpression( '/id="ran-booster-repository-branch"[^>]*disabled="disabled"/', $html, $package_view->get_type() );
			self::assertDoesNotMatchRegularExpression( '/id="ran-booster-repository-subdirectory"[^>]*disabled="disabled"/', $html, $package_view->get_type() );
			self::assertSame( 1, substr_count( $html, '<span id="ran-booster-branch-readiness-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h4">Branch readiness</span>' ), $package_view->get_type() );
			self::assertStringContainsString( 'aria-labelledby="ran-booster-branch-readiness-heading"', $html, $package_view->get_type() );
			self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-branch-settings" data-ran-booster-ui-disclosure-density="compact"', $html, $package_view->get_type() );
			self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-branch-settings-disclosure"[^>]* open\b/', $html, $package_view->get_type() );
			self::assertSame( 1, substr_count( $html, '<span id="ran-booster-branch-settings-heading" class="ran-booster-section__title ran-booster-settings-disclosure__label" data-ran-booster-ui-disclosure-heading="h4">Branch deployment settings</span>' ), $package_view->get_type() );
			self::assertStringContainsString( 'class="screen-reader-text">Branch deployment settings</legend>', $html, $package_view->get_type() );
			self::assertStringContainsString( 'id="ran-booster-branch-readiness"', $html, $package_view->get_type() );
			$readiness_position         = strpos( $html, 'id="ran-booster-branch-readiness"' );
			$branch_disclosure_position = strpos( $html, 'id="ran-booster-branch-settings-disclosure"' );
			$branch_fields_position     = strpos( $html, 'id="ran-booster-repository-branch"' );
			$footer_position            = strpos( $html, 'data-ran-booster-update-source-footer' );
			self::assertIsInt( $readiness_position, $package_view->get_type() );
			self::assertIsInt( $branch_disclosure_position, $package_view->get_type() );
			self::assertIsInt( $branch_fields_position, $package_view->get_type() );
			self::assertIsInt( $footer_position, $package_view->get_type() );
			self::assertTrue( $return_position < $readiness_position, $package_view->get_type() );
			self::assertTrue( $readiness_position < $branch_disclosure_position, $package_view->get_type() );
			self::assertTrue( $branch_disclosure_position < $branch_fields_position, $package_view->get_type() );
			self::assertTrue( $branch_fields_position < $footer_position, $package_view->get_type() );
	}

	public function test_branch_deployment_settings_disclosure_starts_closed_and_opens_on_change_or_error(): void {
		$package_view              = PackagePagePresenter::plugin();
		$package                   = $this->package( $package_view );
		$package_provider_settings = $this->provider_settings( true );
		$package_source            = array(
			'current'  => 'branch',
			'selected' => 'branch',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$default_html = (string) ob_get_clean();
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-branch-settings" data-ran-booster-ui-disclosure-density="compact"', $default_html );
		self::assertDoesNotMatchRegularExpression( '/<details id="ran-booster-branch-settings-disclosure"[^>]* open\b/', $default_html );

		// Unsaved branch change opens the disclosure for no-JS and HTMX swaps.
		$submitted_package = array(
			'branch' => 'develop',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$branch_changed_html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-settings-disclosure"[^>]* open data-ran-booster-force-open>/', $branch_changed_html );

		// Unsaved subdirectory change opens the disclosure as well.
		$submitted_package = array(
			'subdirectory' => 'packages/example',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$subdir_changed_html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-settings-disclosure"[^>]* open data-ran-booster-force-open>/', $subdir_changed_html );

		// Server-reported validation error opens the disclosure even without a value diff.
		$submitted_package         = null;
		$branch_settings_has_error = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$error_html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-settings-disclosure"[^>]* open data-ran-booster-force-open>/', $error_html );
	}

	public function test_update_source_card_header_shows_active_pill_summary_line_and_optional_update_available_pill(): void {
		$package_view              = PackagePagePresenter::plugin();
		$package                   = $this->package( $package_view );
		$package_provider_settings = $this->provider_settings( true );

		// Branch with deployed commit + timestamp uses site date format and monospace ref.
		$previous_options = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'F j, Y';
		try {
			$package_source = array(
				'current'         => 'branch',
				'selected'        => 'branch',
				'deployed_commit' => 'a1b2c3d',
				'deployed_at'     => '2026-12-01 10:00:00',
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$branch_deployed = (string) ob_get_clean();
			self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Active</span>', $branch_deployed );
			self::assertStringContainsString( '<code class="ran-booster-update-source__summary-ref">main @ a1b2c3d</code> · deployed December 1, 2026', $branch_deployed );
			self::assertStringNotContainsString( '10:00:00', $branch_deployed );
			self::assertStringNotContainsString( 'Update available', $branch_deployed );
		} finally {
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
		}

		// Branch with commit only (no timestamp) still renders monospace ref.
		$package_source = array(
			'current'         => 'branch',
			'selected'        => 'branch',
			'deployed_commit' => 'a1b2c3d',
			'deployed_at'     => '',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$branch_commit_only = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<span class="ran-booster-disclosure-card__description ran-booster-update-source__summary-detail"[^>]*>\s*<code class="ran-booster-update-source__summary-ref">main @ a1b2c3d<\/code>\s*<\/span>/', $branch_commit_only );

		// Branch never deployed by Booster yet.
		$package_source = array(
			'current'         => 'branch',
			'selected'        => 'branch',
			'deployed_commit' => '',
			'deployed_at'     => '',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$branch_undeployed = (string) ob_get_clean();
		self::assertStringContainsString( 'main · not deployed by Booster yet', $branch_undeployed );

		// Add-on projection explicitly clearing status suppresses the Active pill (#894).
		$package_source = array(
			'current'                     => 'branch',
			'selected'                    => 'branch',
			'advanced_summary_projection' => array(
				'heading' => 'Branch',
				'badges'  => array(),
				'status'  => '',
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$cleared_status = (string) ob_get_clean();
		self::assertStringNotContainsString( '>Active</span>', $cleared_status );

		// Releases on Stable track with an update available.
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$package_source = array(
			'current'         => 'release_asset',
			'selected'        => 'release_asset',
			'unavailable'     => false,
			'release_summary' => array(
				'installed_version' => '1.4.0',
				'channel'           => 'stable',
				'update_available'  => true,
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$releases_waiting = (string) ob_get_clean();
		self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Stable track</span>', $releases_waiting );
		self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Active</span>', $releases_waiting );
		self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-informational-intent" data-ran-booster-badge data-ran-booster-badge-intent="informational">Update available</span>', $releases_waiting );
		self::assertStringContainsString( 'v1.4.0 installed · Stable track', $releases_waiting );

		// Releases on Preview track with no update available.
		$package_source['release_summary'] = array(
			'installed_version' => '1.4.0-beta.1',
			'channel'           => 'prerelease',
			'update_available'  => false,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$releases_preview = (string) ob_get_clean();
		self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Preview track</span>', $releases_preview );
		self::assertStringContainsString( 'v1.4.0-beta.1 installed · Preview track', $releases_preview );
		self::assertStringNotContainsString( 'Update available', $releases_preview );

		// Releases without a structured channel does not infer Preview from badge strings.
		$package_source = array(
			'current'                     => 'release_asset',
			'selected'                    => 'release_asset',
			'unavailable'                 => false,
			'advanced_summary_projection' => array(
				'heading' => 'Releases',
				'badges'  => array(
					array( 'label' => 'Preview' ),
				),
				'status'  => 'Active',
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$releases_unknown_channel = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Preview track', $releases_unknown_channel );
		self::assertStringNotContainsString( 'Stable track', $releases_unknown_channel );
	}

	#[DataProvider( 'managed_package_context_matrix' )]
	public function test_package_lists_do_not_offer_management_removal_without_asettings_read_failure(
		PackagePagePresenter $package_view,
		string $managed_package_identifier,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		self::assertSame( $managed_package_identifier, $this->package( $package_view )->get_identifier() );
		foreach ( array( 'empty', 'populated', 'filtered', 'no-providers' ) as $state ) {
			$packages           = 'populated' === $state ? array( $this->package( $package_view ) ) : array();
			$package_providers  = 'no-providers' === $state ? array() : $this->provider_settings( true )['providers'];
			$package_list_total = 'filtered' === $state ? 1 : count( $packages );
			$package_list_state = array(
				'search'   => 'filtered' === $state ? 'missing' : '',
				'provider' => '',
				'source'   => '',
				'policy'   => '',
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString( 'Recover package management', $html, $state );
			self::assertStringNotContainsString( 'recovery=1', $html, $state );
			self::assertStringNotContainsString( 'Review management removal', $html, $state );
		}
	}

	#[DataProvider( 'managed_package_context_matrix' )]
	public function test_unidentified_inventory_failure_never_offers_an_installed_package_picker(
		PackagePagePresenter $package_view,
		string $managed_package_identifier,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$packages                                      = array();
		$package_providers                             = array();
		$package_list_unavailable                      = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( $package_view->get_plural_label(), $html );
		self::assertStringContainsString( 'Package settings could not be loaded.', $html );
		self::assertStringNotContainsString( 'Add your first', $html );
		self::assertStringNotContainsString( 'recovery=1', $html );
		self::assertStringNotContainsString( 'Review management removal', $html );
		self::assertStringNotContainsString( $managed_package_identifier, $html );
	}

	#[DataProvider( 'managed_package_context_matrix' )]
	public function test_damaged_package_confirmation_is_exact_and_has_no_unrelated_choices(
		PackagePagePresenter $package_view,
		string $managed_package_identifier,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$recovery_identifier                           = $managed_package_identifier;
		$recovery_name                                 = 'Example <package> ' . str_repeat( 'long-package-name-', 12 );
		$recovery_reason                               = 'The saved update revision is invalid.';
		$recovery_state                                = 'damaged';
		$recovery_blocker                              = null;
		$recovery_confirmation                         = array(
			'id'               => '42',
			'package'          => $managed_package_identifier,
			'type'             => 'plugin' === $package_view->get_type() ? 1 : 2,
			'source'           => 'branch',
			'adoption_token'   => 'lifetime-token',
			'digest'           => 'record-digest',
			'installed_digest' => 'installed-digest',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( esc_html( $recovery_name ), $html );
		self::assertStringContainsString( $recovery_reason, $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="recover-' . $package_view->get_type() . '"', $html );
		self::assertStringContainsString( 'name="ran_booster[identifier]" value="' . $recovery_identifier . '"', $html );
		self::assertStringContainsString( 'name="ran_booster[confirm_package_removal]" value="1" required', $html );
		foreach ( array( 'adoption_token', 'digest', 'installed_digest' ) as $field ) {
			self::assertStringContainsString( 'name="ran_booster[' . $field . ']" value="' . $recovery_confirmation[ $field ] . '"', $html );
		}
		self::assertStringContainsString(
			'name="_wpnonce" value="' . \RAN\Admin\PackageAdminController::recovery_action( $package_view->get_type(), $recovery_identifier, 'lifetime-token', 'record-digest', 'installed-digest' ) . '"',
			$html
		);
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>' ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		$xpath             = new \DOMXPath( $document );
		$padded_task       = $xpath->query( '//div[@class="ran-booster-package-recovery"]/header/following-sibling::section[contains(@class,"ran-booster-card")]//div[contains(@class,"ran-booster-settings-section__body")]//form[@method="post"]' );
		$forms             = $xpath->query( '//form[@method="post"]' );
		$unrelated_choices = $xpath->query( '//select|//form[@method="get"]' );
		self::assertInstanceOf( \DOMNodeList::class, $forms );
		self::assertInstanceOf( \DOMNodeList::class, $unrelated_choices );
		self::assertInstanceOf( \DOMNodeList::class, $padded_task );
		self::assertSame( 1, $padded_task->length );
		self::assertSame( 1, $forms->length );
		self::assertSame( 0, $unrelated_choices->length );
		self::assertStringNotContainsString( 'relink=', $html );
		self::assertStringNotContainsString( 'Link this installed package', $html );
		self::assertStringNotContainsString( 'Recover package management', $html );
	}

	#[DataProvider( 'managed_package_context_matrix' )]
	public function test_healthy_blocked_and_unidentified_recovery_states_offer_no_removal_form(
		PackagePagePresenter $package_view,
		string $managed_package_identifier,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		foreach ( array( 'healthy', 'blocked', 'unknown' ) as $recovery_state ) {
			$recovery_identifier   = 'unknown' === $recovery_state ? '' : $managed_package_identifier;
			$recovery_name         = 'Example package ' . str_repeat( 'long-package-name-', 12 );
			$recovery_reason       = 'A safely bounded <explanation>.';
			$recovery_confirmation = null;
			$recovery_blocker      = null;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString( 'Back to Managed ' . $package_view->get_plural_label(), $html, $recovery_state );
			self::assertStringNotContainsString( 'ran-booster-package-settings__back', $html, $recovery_state );
			self::assertStringContainsString( esc_html( $recovery_name ), $html, $recovery_state );
			self::assertStringNotContainsString( '<form', $html, $recovery_state );
			self::assertStringNotContainsString( '<select', $html, $recovery_state );
			self::assertStringNotContainsString( 'relink=', $html, $recovery_state );
			self::assertStringNotContainsString( 'name="ran_booster[action]"', $html, $recovery_state );
			self::assertSame( 'healthy' === $recovery_state, str_contains( $html, 'Open package settings' ), $recovery_state );
			if ( 'healthy' === $recovery_state ) {
				self::assertStringContainsString( 'package=' . rawurlencode( $managed_package_identifier ), $html );
			} else {
				self::assertStringContainsString( 'A safely bounded &lt;explanation&gt;.', $html, $recovery_state );
			}
		}
	}

	#[DataProvider( 'managed_package_context_matrix' )]
	public function test_unregistered_recovery_view_renders_distinct_disk_state_and_hold_link(
		PackagePagePresenter $package_view,
		string $managed_package_identifier,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$recovery_identifier                           = $managed_package_identifier;
		$recovery_name                                 = 'plugin' === $package_view->get_type() ? 'example-plugin' : 'example-theme';
		$recovery_reason                               = 'WordPress can’t load this managed package.';
		$recovery_blocker                              = null;
		foreach ( array( true, false ) as $folder_absent ) {
			$recovery_state        = 'unregistered';
			$recovery_confirmation = array(
				'id'             => '42',
				'package'        => $managed_package_identifier,
				'type'           => 'plugin' === $package_view->get_type() ? 1 : 2,
				'source'         => 'release_asset',
				'adoption_token' => 'lifetime-token',
				'digest'         => 'record-digest',
				'folder_absent'  => $folder_absent,
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
			$html = (string) ob_get_clean();

			self::assertStringContainsString( 'data-ran-booster-package-failure-state="unregistered"', $html );
			self::assertStringContainsString( 'name="ran_booster[recovery_mode]" value="unregistered"', $html );
			self::assertStringContainsString(
				'name="_wpnonce" value="' . \RAN\Admin\PackageAdminController::unregistered_recovery_action( $package_view->get_type(), $recovery_identifier, 'lifetime-token', 'record-digest' ) . '"',
				$html
			);
			self::assertStringNotContainsString( 'installed_digest', $html );
			if ( $folder_absent ) {
				self::assertStringContainsString( 'Its folder is not on disk.', $html );
				self::assertStringContainsString( 'remove its Booster management record.', $html );
			} else {
				self::assertStringContainsString( 'Its folder is still on disk.', $html );
				self::assertStringContainsString( 'without deleting its files on disk.', $html );
			}
		}

		$recovery_state        = 'blocked';
		$recovery_confirmation = null;
		$recovery_blocker      = 'A deployment attempt is active for this package.';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/recovery.php';
		$blocked_html = (string) ob_get_clean();

		self::assertStringNotContainsString( '<form', $blocked_html );
		self::assertStringContainsString( 'A deployment attempt is active for this package.', $blocked_html );
		self::assertStringContainsString( 'Open Troubleshooting', $blocked_html );
	}

	#[DataProvider( 'managed_package_context_matrix' )]
	public function test_package_index_renders_compact_unavailable_callout_without_mixing_main_table(
		PackagePagePresenter $package_view,
		string $managed_package_identifier,
		bool $multisite
	): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $package_view->get_type() . 's' ] = true;
		$packages             = array();
		$package_providers    = array(
			array(
				'code'  => 'gh',
				'label' => 'GitHub',
			),
			array(
				'code'  => 'bb',
				'label' => 'Bitbucket',
			),
		);
		$package_return_args  = array( 'return_type' => $package_view->get_type() );
		$messages             = array();
		$unavailable_packages = array(
			array(
				'identifier' => $managed_package_identifier,
				'repository' => 'org/broken-release',
				'provider'   => 'gh',
				'source'     => 'release_asset',
			),
			array(
				'identifier' => 'plugin' === $package_view->get_type() ? 'deleted-bb/deleted-bb.php' : 'deleted-bb-theme',
				'repository' => 'team/deleted-branch',
				'provider'   => 'bb',
				'source'     => 'branch',
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/index.php';
		$html = (string) ob_get_clean();

		$expected_heading = 'plugin' === $package_view->get_type() ? 'Unavailable managed plugins' : 'Unavailable managed themes';
		self::assertStringContainsString( 'data-ran-booster-unavailable-packages', $html );
		self::assertStringContainsString( $expected_heading, $html );
		self::assertStringContainsString( 'GitHub · org/broken-release · Releases', $html );
		self::assertStringContainsString( 'Bitbucket · team/deleted-branch · Branch', $html );
		self::assertStringContainsString( 'Review &amp; stop managing', $html );
		self::assertStringContainsString( 'package=' . rawurlencode( $managed_package_identifier ), $html );
		self::assertStringNotContainsString( '<tbody id="the-list">', $html );
	}

	public function test_last_recorded_check_reports_earlier_settings_revision_or_none(): void {
		$package_view = PackagePagePresenter::plugin();
		$package      = $this->package( $package_view );
		$render       = function ( array $check ) use ( $package, $package_view ): string {
			$packages            = array( $package );
			$package_activity    = array( 'items' => array( $package->get_identifier() => array( 'check' => $check ) ) );
			$package_providers   = array();
			$package_return_args = array( 'return_type' => 'plugin' );
			$messages            = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			return (string) ob_get_clean();
		};
		$record       = array(
			'sort_at' => '2026-11-01 10:00:00',
			'status'  => 'succeeded',
			'reason'  => '',
			'message' => '',
		);
		$base         = array(
			'available'   => true,
			'latest'      => null,
			'observation' => null,
		);

		$current = $render( array( 'latest' => $record ) + $base );
		self::assertStringContainsString( '<time datetime="2026-11-01T10:00:00Z">November 1, 2026 10:00 am</time>', $current );
		self::assertStringNotContainsString( 'before the latest settings change', $current );

		$earlier = $render( array( 'earlier' => $record ) + $base );
		self::assertStringContainsString( '<time datetime="2026-11-01T10:00:00Z">November 1, 2026 10:00 am</time>', $earlier );
		self::assertStringContainsString( '(before the latest settings change)', $earlier );

		$none = $render( $base );
		self::assertStringContainsString( 'No check recorded', $none );
		self::assertMatchesRegularExpression( '#activity_package=%5B%22[^"&]*%22%2C%22plugin%22%2C%22[^"&]*%22%5D#', $none );
		self::assertStringNotContainsString( 'activity_subject', $none );
		self::assertStringNotContainsString( 'before the latest settings change', $none );
	}

	public function test_disabled_release_package_shows_the_last_observed_newer_release_as_a_past_observation(): void {
		$package_view = PackagePagePresenter::plugin();
		$render       = function ( \RAN\Deployment\DeploymentPolicy $policy, \RAN\PackageSource $source, string $facts, bool $after_settings_save = false, string $installed_version = '1.0.0' ) use ( $package_view ): string {
			$package = $this->package( $package_view );
			$package->set_deployment_policy( $policy );
			$package->set_source( $source, 1 );
			$package->version    = $installed_version;
			$observation         = array(
				'id'      => 7,
				'sort_at' => '2026-11-01 10:00:00',
				'status'  => 'succeeded',
				'reason'  => 'update_available',
				'message' => '',
				'facts'   => $facts,
			);
			$packages            = array( $package );
			$package_activity    = array(
				'items' => array(
					$package->get_identifier() => array(
						'check' => $after_settings_save
							? array(
								'available'           => true,
								'latest'              => null,
								'observation'         => null,
								'earlier_observation' => $observation,
							)
							: array(
								'available'   => true,
								'latest'      => array_merge( $observation, array( 'id' => 8 ) ),
								'observation' => $observation,
							),
					),
				),
			);
			$package_providers   = array();
			$package_return_args = array( 'return_type' => 'plugin' );
			$messages            = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			return (string) ob_get_clean();
		};
		$newer        = '{"relationship":"newer","candidate_version":"1.2.0"}';

		$disabled = $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::RELEASE_ASSET, $newer );
		self::assertStringContainsString( 'Last observed newer release', $disabled );
		self::assertStringContainsString( '1.2.0, seen <time datetime="2026-11-01T10:00:00Z">November 1, 2026 10:00 am</time>. Not an available update.', $disabled );

		self::assertStringContainsString( '1.2.0, seen <time datetime="2026-11-01T10:00:00Z">November 1, 2026 10:00 am</time>.', $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::RELEASE_ASSET, $newer, true ), 'The observation survives a settings save.' );
		self::assertStringContainsString( '1.2.0-dev, seen <time datetime="2026-11-01T10:00:00Z">November 1, 2026 10:00 am</time>.', $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::RELEASE_ASSET, '{"relationship":"newer","candidate_version":"1.2.0-dev"}', false, '1.2.0-alpha' ) );
		self::assertStringNotContainsString( 'Last observed newer release', $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::RELEASE_ASSET, '{"relationship":"newer","candidate_version":"1.2.0-alpha"}', false, '1.2.0-dev' ) );
		self::assertStringNotContainsString( 'Last observed newer release', $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::RELEASE_ASSET, '{"relationship":"newer","candidate_version":"1.0.0"}', false, '1.0' ) );
		self::assertStringNotContainsString( 'Last observed newer release', $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::RELEASE_ASSET, '{"relationship":"newer","candidate_version":"0.0.1"}' ) );
		self::assertStringNotContainsString( 'Last observed newer release', $render( \RAN\Deployment\DeploymentPolicy::MANUAL, \RAN\PackageSource::RELEASE_ASSET, $newer ) );
		self::assertStringNotContainsString( 'Last observed newer release', $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::BRANCH, $newer ) );
		self::assertStringNotContainsString( 'Last observed newer release', $render( \RAN\Deployment\DeploymentPolicy::DISABLED, \RAN\PackageSource::RELEASE_ASSET, '{"relationship":"same","candidate_version":"1.0.0"}' ) );
	}

	public function test_package_badges_render_known_activity_and_bounded_extension_tones(): void {
		$package_view = PackagePagePresenter::plugin();
		$package      = $this->package( $package_view );
		$package->set_deployment_policy( \RAN\Deployment\DeploymentPolicy::AUTOMATIC );
		$render = static function ( ?\RAN\Deployment\DeploymentAttempt $attempt, array $badges = array() ) use ( $package, $package_view ): string {
			$packages               = array( $package );
			$package_providers      = array(
				array(
					'code'   => 'gh',
					'label'  => 'GitHub',
					'deploy' => true,
				),
			);
			$package_activity       = array( 'items' => array( $package->get_identifier() => array( 'latest' => $attempt ) ) );
			$package_extension_rows = array( $package->get_identifier() => array( 'badges' => $badges ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			return (string) ob_get_clean();
		};

		foreach ( array(
			'queued'          => array( 'Queued', 'pending', 'informational' ),
			'running'         => array( 'Running', 'pending', 'informational' ),
			'succeeded'       => array( 'Succeeded', 'ok', 'stable' ),
			'failed'          => array( 'Failed', 'error', 'high' ),
			'needs_attention' => array( 'Needs attention', 'error', 'high' ),
		) as $state => [ $label, $tone, $intent ] ) {
			$terminal = in_array( $state, array( 'succeeded', 'failed', 'needs_attention' ), true );
			$attempt  = \RAN\Deployment\DeploymentAttempt::from_database(
				array(
					'id'                      => 1,
					'correlation_id'          => str_repeat( '0', 32 ),
					'source'                  => 'manual',
					'operation'               => 'update',
					'package_type'            => 'plugin',
					'package_slug'            => 'example',
					'package_source'          => 'branch',
					'package_source_revision' => 1,
					'release_identity'        => null,
					'provider'                => 'gh',
					'provider_repository_id'  => 'provider-id',
					'requested_ref'           => 'main',
					'resolved_ref'            => null,
					'delivery_id'             => null,
					'delivery_digest'         => null,
					'state'                   => $state,
					'mutation_started_at'     => null,
					'outcome_code'            => match ( $state ) {
					'succeeded' => 'deployed', 'failed' => 'preflight_failed', 'needs_attention' => 'interrupted', default => null },
					'request_json'            => '{"repository":"owner/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
					'created_at'              => '2026-07-19 00:00:00',
					'finished_at'             => $terminal ? '2026-07-19 00:00:00' : null,
					'resolved_at'             => null,
					'resolved_by'             => null,
				)
			);
			if ( 'running' === $state ) {
				$GLOBALS['ran_booster_package_view_translations']['ran-booster']['Running'] = 'Running & "review"';
				$label = 'Running &amp; &quot;review&quot;';
			}
			$html = $render( $attempt );
			unset( $GLOBALS['ran_booster_package_view_translations'] );
			self::assertStringContainsString( 'is-' . $intent . '-intent ran-booster-deployment-state ran-booster-deployment-state--' . $state . '" data-ran-booster-badge data-ran-booster-badge-intent="' . $intent . '" data-ran-booster-activity-state', $html );
			self::assertStringContainsString( '>' . $label . '</span>', $html );
			if ( 'succeeded' !== $state ) {
				self::assertStringContainsString( 'is-' . $intent . '-intent" data-ran-booster-badge data-ran-booster-badge-intent="' . $intent . '" data-ran-booster-activity-badge>' . $label . '</span>', $html );
			}
		}

		foreach ( array(
			'neutral' => 'none',
			'ok'      => 'stable',
			'pending' => 'informational',
			'warning' => 'medium',
			'error'   => 'high',
			'success' => 'stable',
			'info'    => 'informational',
		) as $tone => $intent ) {
			$html = $render(
				null,
				array(
					array(
						'label' => 'Release & "review"',
						'tone'  => $tone,
					),
				)
			);
			self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $intent . '-intent" data-ran-booster-badge data-ran-booster-badge-intent="' . $intent . '">Release &amp; &quot;review&quot;</span>', $html );
		}
		self::assertStringContainsString( '<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none" data-ran-booster-activity-badge hidden></span>', $render( null ) );
	}

	public function test_connect_select_preselects_the_installed_plugin_and_the_repository(): void {
		$package_view              = PackagePagePresenter::plugin();
		$package_provider_settings = $this->provider_settings( true );
		$explicit_provider         = true;
		$open_repository_picker    = false;
		$connect_identifier        = 'my-plugin/my-plugin.php';
		$connect_repository        = 'Owner/my-plugin';
		$choice                    = static fn ( string $identifier, string $name, bool $eligible = true, string $reason = '', string $repository = '', string $working_copy = '' ): array => array(
			'identifier'         => $identifier,
			'name'               => $name,
			'eligible'           => $eligible,
			'reason'             => $reason,
			'provider'           => '' === $repository ? '' : 'gh',
			'repository'         => $repository,
			'suggest_provider'   => '',
			'suggest_repository' => '',
			'working_copy'       => $working_copy,
		);
		$connect_choices           = array(
			'choices' => array(
				$choice( 'my-plugin/my-plugin.php', 'My Plugin' ),
				$choice( 'managed/managed.php', 'Managed', false, 'managed' ),
				$choice( 'other/other.php', 'Other', false ),
			),
			'managed' => array(),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$form = $this->form_by_id( (string) ob_get_clean(), 'ran-booster-package-create-form' );

		self::assertStringContainsString( '<label for="ran-booster-connect">Connect an installed plugin</label>', $form );
		self::assertStringContainsString( '<option value="">None</option>', $form );
		self::assertMatchesRegularExpression( '/<optgroup label="Can be connected">\s*<option value="my-plugin\/my-plugin\.php"[^>]* selected="selected">My Plugin<\/option>\s*<\/optgroup>/', $form );
		self::assertMatchesRegularExpression( '/<optgroup label="Can&#039;t be connected">\s*<option value="" disabled>Managed \(already managed\)<\/option>\s*<option value="" disabled>Other<\/option>/', $form );
		self::assertStringContainsString( 'tab=documentation#ran-booster-connecting-packages">Which plugins can be connected?</a>', $form );
		self::assertStringContainsString( 'placeholder="example/plugin"', $form );
		// Replacing files needs consent; nothing marks the request link-only for the browser to forge.
		self::assertStringContainsString( '>Replace files and connect</button>', $form );
		self::assertMatchesRegularExpression( '/name="ran_booster\[install_another\]" value="1" hidden/', $form );
		self::assertStringNotContainsString( 'name="ran_booster[exact_identifier]"', $form );
		self::assertStringNotContainsString( 'name="ran_booster[dry-run]"', $form );
		self::assertStringNotContainsString( 'name="ran_booster[file]"', $form );
		self::assertMatchesRegularExpression( '/name="ran_booster\[repository\]"[^>]*value="Owner\/my-plugin"/', $form );
		self::assertStringNotContainsString( 'data-ran-booster-update-uri-locked', $form );
		self::assertStringContainsString( 'data-ran-booster-explicit-provider="1"', $form );

		// A failed submit repopulates what the person typed, not the link's prefill.
		$_POST = array( 'ran_booster' => array( 'repository' => 'owner/typed' ) );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		self::assertMatchesRegularExpression( '/name="ran_booster\[repository\]"[^>]*value="owner\/typed"/', (string) ob_get_clean() );
		$_POST = array();

		// A working copy connects without touching its files, with Updates fixed to Disabled.
		$connect_choices['choices'][0] = $choice( 'my-plugin/my-plugin.php', 'My Plugin', true, '', 'owner/my-plugin', '.git' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$working = (string) ob_get_clean();
		self::assertStringContainsString( 'This plugin is a working copy (.git). Booster will connect it without changing its files, with Updates set to Disabled.', $working );
		self::assertStringContainsString( '>Connect plugin</button>', $working );
		self::assertMatchesRegularExpression( '/<option value="disabled"[^>]*selected="selected"/', $working );
		self::assertMatchesRegularExpression( '/<fieldset class="ran-booster-package-link-choice" data-ran-booster-connect-confirm hidden/', $working );
		self::assertMatchesRegularExpression( '/name="ran_booster\[repository\]"[^>]*value="owner\/my-plugin"[^>]*data-ran-booster-update-uri-locked="1"/', $working );

		// An identifier that is not an eligible choice is never preselected and never leaks into add_credential's return_connect.
		$install_lookup_result = array(
			'mode'    => 'lookup',
			'success' => false,
			'status'  => 404,
			'data'    => array(
				'field'   => 'repository',
				'reason'  => 'repository_not_found_or_no_access',
				'message' => 'Not found.',
			),
		);
		foreach ( array( 'other/other.php', 'managed/managed.php', "my-plugin/bad\xFF.php" ) as $refused_identifier ) {
			$connect_identifier = $refused_identifier;
			PackagePagePresenter::record_install_lookup_result( 'plugin', $install_lookup_result );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$plain = $this->form_by_id( (string) ob_get_clean(), 'ran-booster-package-create-form' );
			self::assertStringNotContainsString( 'selected="selected">My Plugin', $plain, $refused_identifier );
			self::assertStringContainsString( '>Install plugin</button>', $plain, $refused_identifier );
			self::assertStringNotContainsString( 'return_connect=', $plain, $refused_identifier );
			self::assertStringNotContainsString( "\u{FFFD}", $plain );
		}
		unset( $install_lookup_result );

		// The JS-only suggestion button hides cleanly without JavaScript.
		$connect_identifier            = 'my-plugin/my-plugin.php';
		$connect_choices['choices'][0] = array(
			'identifier'         => 'my-plugin/my-plugin.php',
			'name'               => 'My Plugin',
			'eligible'           => true,
			'reason'             => '',
			'provider'           => '',
			'repository'         => '',
			'suggest_provider'   => 'gh',
			'suggest_repository' => 'owner/my-plugin',
			'working_copy'       => '',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$suggested = $this->form_by_id( (string) ob_get_clean(), 'ran-booster-package-create-form' );
		self::assertMatchesRegularExpression( '/<button[^>]*class="[^"]*hide-if-no-js[^"]*"[^>]*data-ran-booster-connect-suggest/', $suggested );

		// An older-build stop (#903) keeps confirm_replace checked and pins the exact blocked commit SHA.
		$blocked_commit = str_repeat( 'a', 40 );
		PackagePagePresenter::record_connect_older( 'plugin', $blocked_commit );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$older = $this->form_by_id( (string) ob_get_clean(), 'ran-booster-package-create-form' );
		self::assertMatchesRegularExpression( '/<input type="checkbox" name="ran_booster\[confirm_replace\]"[^>]*checked=[\'"]checked[\'"]/', $older );
		self::assertStringContainsString( '<input type="hidden" name="ran_booster[connect_older_commit]" value="' . $blocked_commit . '">', $older );
		self::assertStringContainsString( 'name="ran_booster[confirm_older]" value="1" required', $older );

		// Literal entity-like and percent-like plugin filenames double-encode cleanly and never alias.
		$exact_cases = array(
			'my-plugin/a&amp;b.php' => 'my-plugin/a&amp;amp;b.php',
			'my-plugin/a&b.php'     => 'my-plugin/a&amp;b.php',
			'my-plugin/m%20ain.php' => 'my-plugin/m%20ain.php',
		);
		foreach ( $exact_cases as $raw_identifier => $expected_html ) {
			$connect_identifier = $raw_identifier;
			$connect_choices    = array(
				'choices' => array( $choice( $raw_identifier, 'Exact' ) ),
				'managed' => array(),
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$rendered = $this->form_by_id( (string) ob_get_clean(), 'ran-booster-package-create-form' );

			self::assertMatchesRegularExpression( '/<option value="' . preg_quote( $expected_html, '/' ) . '"[^>]* selected="selected">Exact<\/option>/', $rendered, $raw_identifier );
			self::assertSame( $raw_identifier, html_entity_decode( $expected_html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'HTML attribute round-trip must return the exact chosen plugin.' );
		}
	}

	/** @return array<string, array{0: 'plugin'|'theme', 1: string, 2: string}> */
	public static function missing_update_capability_create_view_provider(): array {
		return array(
			'plugin without update_plugins' => array( 'plugin', 'my-plugin/my-plugin.php', 'update_plugins' ),
			'theme without update_themes'   => array( 'theme', 'my-theme', 'update_themes' ),
		);
	}

	#[DataProvider( 'missing_update_capability_create_view_provider' )]
	public function test_create_view_gates_connect_selector_and_prefill_without_update_capability( string $type, string $identifier, string $missing_update_cap ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'         => true,
			'install_' . $type . 's' => true,
			$missing_update_cap      => false,
		);
		$package_view                             = 'theme' === $type ? PackagePagePresenter::theme() : PackagePagePresenter::plugin();
		$package_provider_settings                = $this->provider_settings( true );
		$explicit_provider                        = true;
		$open_repository_picker                   = false;
		$connect_identifier                       = $identifier;
		$connect_repository                       = 'Owner/example';
		$connect_provider                         = 'bb';
		$connect_subdirectory                     = 'packages/example';
		$connect_choices                          = array(
			'choices' => array(
				array(
					'identifier'         => $identifier,
					'name'               => 'Example',
					'eligible'           => true,
					'reason'             => '',
					'provider'           => 'gh',
					'repository'         => 'Owner/example',
					'suggest_provider'   => '',
					'suggest_repository' => '',
					'working_copy'       => '',
				),
			),
			'managed' => array(),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$form = $this->form_by_id( (string) ob_get_clean(), 'ran-booster-package-create-form' );
		self::assertStringNotContainsString( 'id="ran-booster-connect"', $form );
		self::assertStringNotContainsString( 'Owner/example', $form );
		self::assertStringNotContainsString( 'packages/example', $form );
		self::assertStringContainsString( '>Install ' . $type . '</button>', $form );
	}

	public function test_edit_summary_aside_shows_installed_version_without_commit_for_branch_and_releases(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package_provider_settings = $this->provider_settings( true );

			// Branch package: aside shows installed version only (never the deployed commit); Update source summary carries the commit.
			$package          = $this->package( $package_view );
			$package->version = '1.4.2';
			$package_source   = array(
				'current_source'     => 'branch',
				'view_source'        => 'branch',
				'source_unavailable' => false,
				'deployed_commit'    => 'a1b2c3d',
				'deployed_at'        => '2026-12-04 12:00:00',
				'choices'            => array(
					'branch' => array(
						'heading'     => 'Branch',
						'description' => 'Branch deployments.',
					),
				),
				'advanced_sections'  => array(),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$branch_html = (string) ob_get_clean();

			if ( 1 !== preg_match( '/<aside class="ran-booster-package-summary[^>]*>(.*?)<\/aside>/s', $branch_html, $branch_aside ) ) {
				self::fail( 'The Branch summary aside did not render.' );
			}
			self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">.*?<span>Branch · main<\/span>.*?<\/p>/s', $branch_aside[1], $package_view->get_type() );
			self::assertStringContainsString( '<p class="ran-booster-package-summary__meta" data-ran-booster-package-summary-version>v1.4.2 installed</p>', $branch_aside[1], $package_view->get_type() );
			self::assertStringNotContainsString( 'a1b2c3d', $branch_aside[1], $package_view->get_type() );
			self::assertStringContainsString( 'main @ a1b2c3d', $branch_html, $package_view->get_type() );

			// Releases package: aside shows installed version (preferring release_summary, stripping leading v).
			$package          = $this->package( $package_view );
			$package->version = '0.2.0';
			$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 2 );
			$package_source = array(
				'current_source'     => 'release_asset',
				'view_source'        => 'release_asset',
				'source_unavailable' => false,
				'release_summary'    => array(
					'installed_version' => 'v0.3.0',
					'channel'           => 'stable',
					'update_available'  => false,
				),
				'choices'            => array(
					'release_asset' => array(
						'heading'     => 'Releases',
						'description' => 'Published releases.',
					),
				),
				'advanced_sections'  => array(),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$release_html = (string) ob_get_clean();

			if ( 1 !== preg_match( '/<aside class="ran-booster-package-summary[^>]*>(.*?)<\/aside>/s', $release_html, $release_aside ) ) {
				self::fail( 'The Releases summary aside did not render.' );
			}
			self::assertMatchesRegularExpression( '/<p class="ran-booster-package-summary__value">.*?<span>Releases<\/span>.*?<\/p>/s', $release_aside[1], $package_view->get_type() );
			self::assertStringContainsString( '<p class="ran-booster-package-summary__meta" data-ran-booster-package-summary-version>v0.3.0 installed</p>', $release_aside[1], $package_view->get_type() );
			self::assertStringNotContainsString( 'vv0.3.0', $release_aside[1], $package_view->get_type() );

			// Empty installed version omits the summary version line cleanly.
			$package          = $this->package( $package_view );
			$package->version = '';
			$package_source   = array(
				'current_source'     => 'branch',
				'view_source'        => 'branch',
				'source_unavailable' => false,
				'choices'            => array(
					'branch' => array(
						'heading'     => 'Branch',
						'description' => 'Branch deployments.',
					),
				),
				'advanced_sections'  => array(),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$empty_version_html = (string) ob_get_clean();

			if ( 1 !== preg_match( '/<aside class="ran-booster-package-summary[^>]*>(.*?)<\/aside>/s', $empty_version_html, $empty_aside ) ) {
				self::fail( 'The empty-version summary aside did not render.' );
			}
			self::assertStringNotContainsString( 'data-ran-booster-package-summary-version', $empty_aside[1], $package_view->get_type() );
		}
	}

	/** @return array{default_provider: string, providers: list<array<string, mixed>>} */
	private function provider_settings( bool $available ): array {
		return array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                  => 'gh',
					'label'                 => 'GitHub',
					'owner_label'           => 'Owner',
					'repository_url_base'   => $available ? 'https://github.com/' : '',
					'credentials_url'       => $available ? 'admin.php?page=ran-booster&tab=gh&view=credentials' : '',
					'available'             => $available,
					'browse'                => $available,
					'deploy'                => $available,
					'webhooks'              => $available,
					'default_credential_id' => '',
					'credential_profiles'   => array(),
				),
			),
		);
	}

	/** @return array{id: string, label: string, kind: string, kind_label: string, detail: string, source: string, configured: bool} */
	private function credential_profile( string $id ): array {
		return array(
			'id'         => $id,
			'label'      => $id,
			'kind'       => 'pat',
			'kind_label' => 'Token',
			'detail'     => '',
			'source'     => 'sidecar',
			'configured' => true,
		);
	}

	private function package( PackagePagePresenter $package_view ): RepeatPackageViewPackage {
		$identifier = 'plugin' === $package_view->get_type() ? 'example/example.php' : 'example-theme';
		$package    = new RepeatPackageViewPackage( $identifier );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'provider-id', 'main' ) );

		return $package;
	}

	private function danger_zone( string $html ): string {
		$start = strpos( $html, '<details id="ran-booster-package-danger-zone" class="ran-booster-settings-disclosure ran-booster-package-danger-zone ran-booster-disclosure"' );
		self::assertNotFalse( $start, 'The package settings page should include the danger zone.' );

		return substr( $html, $start );
	}

	private function form_by_id( string $html, string $id ): string {
		self::assertMatchesRegularExpression( '/<form\s+id="' . preg_quote( $id, '/' ) . '".*?<\/form>/s', $html );
		preg_match( '/<form\s+id="' . preg_quote( $id, '/' ) . '".*?<\/form>/s', $html, $matches );

		self::assertTrue( array_key_exists( 0, $matches ) );

		return $matches[0];
	}


	private function fieldset_html( string $html ): string {
		if ( 1 !== preg_match( '/<fieldset[^>]*>(.*?)<\/fieldset>/s', $html, $matches ) ) {
			self::fail( 'The form must render the repository configuration fieldset.' );
		}

		return trim( $matches[1] );
	}

	public function test_create_and_edit_views_unslash_and_guard_non_scalar_post_repopulation(): void {
		$package_view              = PackagePagePresenter::plugin();
		$package                   = $this->package( $package_view );
		$package_provider_settings = $this->provider_settings( true );
		$package_provider_settings['providers'][0]['credential_profiles'] = array(
			$this->credential_profile( 'cred-1' ),
		);
		$package_provider_settings['providers'][0]['public_lookup']       = array(
			'supports_default' => true,
			'configured_id'    => 'cred-1',
			'configured_label' => 'cred-1',
			'stale'            => false,
		);
		$explicit_provider      = false;
		$open_repository_picker = false;
		$package_source         = array();
		$package_working_copy   = false;

		// 1. create.php reads repopulated fields via $submitted_package with is_scalar() and wp_unslash(),
		// while edit.php stays strictly presentational (zero $_POST references) and delegates repopulation
		// to PackageStatusProjection::edit().
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local template source to verify repopulation contracts.
		$create_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/packages/create.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local template source to verify repopulation contracts.
		$edit_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/packages/edit.php' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local projection source to verify repopulation contracts.
		$projection_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Admin/PackageStatusProjection.php' );

		self::assertStringNotContainsString( '$_POST', $edit_source, 'edit.php must remain free of raw $_POST parsing' );
		self::assertStringNotContainsString( 'public_lookup_profile_id', $create_source, 'create.php must not carry public_lookup_profile_id' );
		self::assertStringNotContainsString( 'public_lookup_profile_id', $edit_source, 'edit.php must not carry public_lookup_profile_id' );
		self::assertStringNotContainsString( 'public_lookup_profile_id', $projection_source, 'PackageStatusProjection.php must not carry public_lookup_profile_id' );
		self::assertDoesNotMatchRegularExpression( '/\$_POST\[\s*\'ran_booster\'\s*\]\[\s*\'(?:credential_id|repository|branch|subdirectory|deployment_policy|provider|provider_repository_id|provider_repository_identity_source|action)\'\s*\]/', $create_source, 'create.php' );
		foreach ( array(
			'create.php'                  => array( $create_source, '$submitted_package' ),
			'PackageStatusProjection.php' => array( $projection_source, '$submitted' ),
		) as $label => [ $source, $var ] ) {
			self::assertStringContainsString( "is_scalar( {$var}['credential_id'] )", $source, $label );
			self::assertStringContainsString( "wp_unslash( (string) {$var}['credential_id'] )", $source, $label );
			self::assertStringContainsString( "is_scalar( {$var}['provider_repository_id'] )", $source, $label );
			self::assertStringContainsString( "wp_unslash( (string) {$var}['provider_repository_id'] )", $source, $label );
			self::assertStringContainsString( "is_scalar( {$var}['provider_repository_identity_source'] )", $source, $label );
			self::assertStringContainsString( "wp_unslash( (string) {$var}['provider_repository_identity_source'] )", $source, $label );
		}

		// 2. Scalar inputs repopulate both views cleanly.
		$submitted_package    = array(
			'action'                              => 'install-plugin',
			'credential_id'                       => 'cred-1',
			'repository'                          => 'owner/example',
			'branch'                              => 'feature/work',
			'subdirectory'                        => 'packages/plugin',
			'deployment_policy'                   => 'manual',
			'provider'                            => 'gh',
			'provider_repository_id'              => 'repo-42',
			'provider_repository_identity_source' => 'picker',
		);
		$_POST['ran_booster'] = $submitted_package;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$create_scalar = (string) ob_get_clean();
		self::assertStringContainsString( 'value="owner/example"', $create_scalar );
		self::assertStringContainsString( 'value="feature/work"', $create_scalar );
		self::assertStringContainsString( 'value="packages/plugin"', $create_scalar );
		self::assertStringContainsString( 'value="repo-42"', $create_scalar );
		self::assertStringContainsString( 'data-ran-booster-attempted', $create_scalar );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit_scalar = (string) ob_get_clean();
		self::assertStringContainsString( 'value="repo-42"', $edit_scalar );

		// 3. Non-scalar array inputs must fall back safely without warnings or "Array" values.
		$submitted_package    = array(
			'action'                              => array( 'install-plugin' ),
			'credential_id'                       => array( 'cred-1' ),
			'repository'                          => array( 'owner/repo' ),
			'branch'                              => array( 'main' ),
			'subdirectory'                        => array( 'sub' ),
			'public_lookup_profile_id'            => array( 'cred-1' ),
			'deployment_policy'                   => array( 'manual' ),
			'provider'                            => array( 'gh' ),
			'provider_repository_id'              => array( '42' ),
			'provider_repository_identity_source' => array( 'picker' ),
		);
		$_POST['ran_booster'] = $submitted_package;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$create_non_scalar = (string) ob_get_clean();
		self::assertStringNotContainsString( 'value="Array"', $create_non_scalar );
		self::assertStringNotContainsString( 'data-ran-booster-attempted', $create_non_scalar );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		$edit_non_scalar = (string) ob_get_clean();
		self::assertStringNotContainsString( 'value="Array"', $edit_non_scalar );
		self::assertStringContainsString( 'value="provider-id"', $edit_non_scalar );
	}

	public function test_no_js_lookup_outcomes_render_field_errors_inline_list_and_multisite_credential_links_for_plugins_and_themes(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package_provider_settings = $this->provider_settings( true );
			$explicit_provider         = false;
			$open_repository_picker    = false;

			// 1. Found outcome renders exact "Repository found.", auto-fills default branch, and updates help copy.
			$_POST['ran_booster'] = array(
				'provider'   => 'gh',
				'repository' => 'acme/first-repo',
				'branch'     => '',
			);
			PackagePagePresenter::record_install_lookup_result(
				$package_view->get_type(),
				array(
					'success' => true,
					'status'  => 200,
					'mode'    => 'lookup',
					'data'    => array(
						'mode'       => 'lookup',
						'message'    => 'Repository found.',
						'repository' => array(
							'locator'                => 'acme/first-repo',
							'provider_repository_id' => '101',
							'default_branch'         => 'main',
						),
					),
				)
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$found_html = (string) ob_get_clean();
			self::assertStringContainsString( 'Repository found.', $found_html );
			self::assertStringContainsString( 'Enter an owner to list their repositories, or an owner/repository to check it.', $found_html );
			self::assertStringContainsString( 'name="ran_booster[branch_auto_filled_value]" class="ran-booster-branch-auto-filled-input" value="main"', $found_html );
			self::assertStringContainsString( 'Installs the latest commit on main', $found_html );
			self::assertStringContainsString( 'data-ran-booster-repository-found="1"', $found_html );
			self::assertStringNotContainsString( 'aria-invalid="true"', $found_html );

			// 1b. Second lookup replaces the auto-filled branch with the new repository's default branch.
			$_POST['ran_booster'] = array(
				'provider'                 => 'gh',
				'repository'               => 'acme/second-repo',
				'branch'                   => 'main',
				'branch_auto_filled_value' => 'main',
			);
			PackagePagePresenter::record_install_lookup_result(
				$package_view->get_type(),
				array(
					'success' => true,
					'status'  => 200,
					'mode'    => 'lookup',
					'data'    => array(
						'mode'       => 'lookup',
						'message'    => 'Repository found.',
						'repository' => array(
							'locator'                => 'acme/second-repo',
							'provider_repository_id' => '202',
							'default_branch'         => 'trunk',
						),
					),
				)
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$second_found_html = (string) ob_get_clean();
			self::assertStringContainsString( 'Installs the latest commit on trunk', $second_found_html );
			self::assertStringContainsString( 'value="trunk"', $second_found_html );

			// 1c. A user-typed branch is preserved across lookups.
			$_POST['ran_booster'] = array(
				'provider'                 => 'gh',
				'repository'               => 'acme/third-repo',
				'branch'                   => 'custom-release',
				'branch_auto_filled_value' => 'trunk',
			);
			PackagePagePresenter::record_install_lookup_result(
				$package_view->get_type(),
				array(
					'success' => true,
					'status'  => 200,
					'mode'    => 'lookup',
					'data'    => array(
						'mode'       => 'lookup',
						'message'    => 'Repository found.',
						'repository' => array(
							'locator'                => 'acme/third-repo',
							'provider_repository_id' => '303',
							'default_branch'         => 'main',
						),
					),
				)
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$custom_branch_html = (string) ob_get_clean();
			self::assertStringContainsString( 'Installs the latest commit on custom-release', $custom_branch_html );
			self::assertStringContainsString( 'name="ran_booster[branch_auto_filled_value]" class="ran-booster-branch-auto-filled-input" value=""', $custom_branch_html );

			// 2. 404 renders #1445 ValidityIndicator under Repository with bold lead, add a credential link, Repository access link, and clears stale auto-filled branch.
			$_POST['ran_booster'] = array(
				'provider'                 => 'gh',
				'repository'               => 'acme/missing-repo',
				'branch'                   => 'main',
				'branch_auto_filled_value' => 'main',
			);
			PackagePagePresenter::record_install_lookup_result(
				$package_view->get_type(),
				array(
					'success' => false,
					'status'  => 404,
					'data'    => array(
						'field'  => 'repository',
						'reason' => 'repository_not_found_or_no_access',
					),
				)
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$not_found_html = (string) ob_get_clean();
			self::assertStringContainsString( 'id="ran-booster-repository-name-error"', $not_found_html );
			self::assertStringContainsString( '<strong>Not found, or private.</strong> Check the name, or choose or ', $not_found_html );
			self::assertStringContainsString( 'add_credential=1', $not_found_html );
			self::assertStringContainsString( 'return_page=' . $package_view->get_create_page_slug(), $not_found_html );
			self::assertStringContainsString( '>add a credential</a>', $not_found_html );
			self::assertStringContainsString( 'href="#ran-booster-credential-id" data-ran-booster-focus-credential>Repository access</a>.', $not_found_html );
			self::assertStringContainsString( 'Installs the latest commit on the default branch', $not_found_html );
			self::assertStringContainsString( 'data-ran-booster-install-summary-source hidden', $not_found_html );
			self::assertStringNotContainsString( 'Installs the latest commit on main', $not_found_html );
			$_POST = array();

			// 3. 401 rejected credential renders #1445 ValidityIndicator under Repository access with bold lead, Replace it link (require_secret=1), and disabled Install buttons.
			$_POST['ran_booster'] = array(
				'provider'      => 'gh',
				'repository'    => 'acme/private-repo',
				'credential_id' => 'cred_1',
			);
			PackagePagePresenter::record_install_lookup_result(
				$package_view->get_type(),
				array(
					'success' => false,
					'status'  => 401,
					'data'    => array(
						'field'               => 'credential',
						'reason'              => 'credential_rejected',
						'credential_id'       => 'cred_1',
						'credential_label'    => 'Team key',
						'credential_editable' => true,
					),
				)
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$rejected_html = (string) ob_get_clean();
			$_POST         = array();
			self::assertStringContainsString( 'id="ran-booster-credential-id-error"', $rejected_html );
			self::assertStringContainsString( '<strong>Team key was rejected.</strong>', $rejected_html );
			self::assertStringContainsString( 'replace_credential=cred_1', $rejected_html );
			self::assertStringContainsString( 'require_secret=1', $rejected_html );
			self::assertStringContainsString( '>Replace it</a>', $rejected_html );
			self::assertStringContainsString( 'aria-invalid="true"', $rejected_html );
			// Rejected credential leaves the repository unfound, so source guidance stays visible and Install buttons stay disabled.
			self::assertStringContainsString( 'data-ran-booster-repository-found="0"', $rejected_html );
			self::assertStringContainsString( 'data-ran-booster-source-repository-guidance>Choose a source once the repository is found.</p>', $rejected_html );
			self::assertMatchesRegularExpression( '/<button[^>]+>Install (?:plugin|theme)<\/button>/', $rejected_html );
			self::assertMatchesRegularExpression( '/<button[^>]+disabled=[\'"]disabled[\'"][^>]*>Install (?:plugin|theme)<\/button>/', $rejected_html );
			self::assertMatchesRegularExpression( '/<button[^>]+disabled=[\'"]disabled[\'"][^>]*>Install and add another<\/button>/', $rejected_html );

			// 4. Inline tinted list renders stacked boxed rows (name above details) without repeating owner name in count.
			PackagePagePresenter::record_install_lookup_result(
				$package_view->get_type(),
				array(
					'success' => true,
					'status'  => 200,
					'mode'    => 'public',
					'data'    => array(
						'mode'         => 'public',
						'repositories' => array(
							array(
								'provider'               => 'gh',
								'locator'                => 'acme/first-pkg',
								'provider_repository_id' => '101',
								'default_branch'         => 'main',
								'private'                => false,
							),
							array(
								'provider'               => 'gh',
								'locator'                => 'acme/second-pkg',
								'provider_repository_id' => '102',
								'default_branch'         => 'develop',
								'private'                => true,
							),
						),
					),
				)
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$list_html = (string) ob_get_clean();
			self::assertStringContainsString( '2 repositories', $list_html );
			self::assertStringContainsString( 'class="ran-booster-repository-picker__repository"', $list_html );
			self::assertStringContainsString( 'acme/first-pkg', $list_html );
			self::assertStringContainsString( 'Public · main', $list_html );
			self::assertStringContainsString( 'Private · develop', $list_html );
		}
	}

	public function test_connect_select_renders_inside_repository_section_before_provider_on_create_and_never_on_edit(): void {
		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package_provider_settings = $this->provider_settings( true );
			$explicit_provider         = false;
			$open_repository_picker    = false;
			$connect_choices           = array(
				'choices' => array(
					array(
						'identifier'         => 'plugin' === $package_view->get_type() ? 'my-plugin/my-plugin.php' : 'my-theme',
						'name'               => 'Installed Example',
						'eligible'           => true,
						'reason'             => '',
						'provider'           => 'gh',
						'repository'         => 'owner/example',
						'suggest_provider'   => '',
						'suggest_repository' => '',
						'working_copy'       => '',
					),
				),
				'managed' => array(),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$create_html = (string) ob_get_clean();

			self::assertSame(
				1,
				preg_match(
					'/<section\b[^>]*aria-labelledby="ran-booster-package-configuration-heading"[^>]*>.*?<\/section>/s',
					$create_html,
					$section_matches
				),
				'Create view must render the Repository section.'
			);
			self::assertTrue( array_key_exists( 0, $section_matches ) );
			$repository_section = $section_matches[0];

			self::assertStringContainsString(
				'class="ran-booster-settings-field ran-booster-settings-field--wide ran-booster-package-connect"',
				$repository_section
			);
			self::assertSame(
				1,
				substr_count( $repository_section, 'ran-booster-settings-fields' ),
				'Connect must sit directly in the Repository grid without a nested .ran-booster-settings-fields wrapper.'
			);
			self::assertStringContainsString( 'data-ran-booster-connect ', $repository_section );
			self::assertStringContainsString( 'data-ran-booster-connect-type="' . $package_view->get_type() . '"', $repository_section );
			self::assertStringContainsString( 'data-ran-booster-connect-managed=', $repository_section );
			self::assertStringContainsString( 'id="ran-booster-connect"', $repository_section );
			self::assertStringContainsString( 'id="ran-booster-connect-help"', $repository_section );
			self::assertStringContainsString( 'id="ran-booster-connect-working-copy"', $repository_section );

			$connect_pos  = strpos( $repository_section, 'id="ran-booster-connect"' );
			$provider_pos = strpos( $repository_section, 'id="ran-booster-provider"' );
			self::assertIsInt( $connect_pos );
			self::assertIsInt( $provider_pos );
			self::assertLessThan( $provider_pos, $connect_pos, 'Connect must render before Git provider inside the Repository card.' );

			// Edit mode must never render the Connect control, even if connect data is present in caller scope.
			$package        = $this->package( $package_view );
			$package_source = array(
				'current_source'     => 'branch',
				'view_source'        => 'branch',
				'source_unavailable' => false,
				'choices'            => array(),
			);
			$connect_data   = $connect_choices;

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$edit_html = (string) ob_get_clean();
			unset( $connect_data );

			self::assertStringNotContainsString( 'data-ran-booster-connect', $edit_html );
			self::assertStringNotContainsString( 'id="ran-booster-connect"', $edit_html );
			self::assertStringNotContainsString( 'ran-booster-package-connect', $edit_html );
		}
	}

	public function test_branch_and_subdirectory_fields_render_full_width_on_create_and_edit(): void {
		$branch_pattern       = '/<div class="ran-booster-settings-field ran-booster-settings-field--wide" data-ran-booster-branch-field\b[^>]*>\s*<label for="ran-booster-repository-branch">/';
		$subdirectory_pattern = '/<div class="ran-booster-settings-field ran-booster-settings-field--wide">\s*<label for="ran-booster-repository-subdirectory">/';

		foreach ( array( PackagePagePresenter::plugin(), PackagePagePresenter::theme() ) as $package_view ) {
			$package_provider_settings = $this->provider_settings( true );
			$explicit_provider         = false;
			$open_repository_picker    = false;

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/create.php';
			$create_html = (string) ob_get_clean();

			self::assertMatchesRegularExpression( $branch_pattern, $create_html, 'Install view branch field must be full-width.' );
			self::assertMatchesRegularExpression( $subdirectory_pattern, $create_html, 'Install view subdirectory field must be full-width.' );
			$create_branch_pos = strpos( $create_html, 'id="ran-booster-repository-branch"' );
			$create_subdir_pos = strpos( $create_html, 'id="ran-booster-repository-subdirectory"' );
			self::assertIsInt( $create_branch_pos );
			self::assertIsInt( $create_subdir_pos );
			self::assertLessThan( $create_subdir_pos, $create_branch_pos );

			$package        = $this->package( $package_view );
			$package_source = array(
				'current_source'     => 'branch',
				'view_source'        => 'branch',
				'source_unavailable' => false,
				'choices'            => array(),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
			$edit_html = (string) ob_get_clean();

			self::assertMatchesRegularExpression( $branch_pattern, $edit_html, 'Edit view branch field must be full-width.' );
			self::assertMatchesRegularExpression( $subdirectory_pattern, $edit_html, 'Edit view subdirectory field must be full-width.' );
			$edit_branch_pos = strpos( $edit_html, 'id="ran-booster-repository-branch"' );
			$edit_subdir_pos = strpos( $edit_html, 'id="ran-booster-repository-subdirectory"' );
			self::assertIsInt( $edit_branch_pos );
			self::assertIsInt( $edit_subdir_pos );
			self::assertLessThan( $edit_subdir_pos, $edit_branch_pos );
		}
	}

	public function test_create_view_pivots_unmanaged_lookup_matches_prevents_managed_dead_ends_and_renders_locked_copy(): void {
		$package_view              = PackagePagePresenter::plugin();
		$explicit_provider         = false;
		$open_repository_picker    = false;
		$package_provider_settings = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'Owner',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'admin.php?page=ran-booster&tab=github',
					'available'                  => true,
					'browse'                     => true,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
		$connect_choices           = array(
			'choices' => array(
				array(
					'identifier'         => 'widget/widget.php',
					'name'               => 'Widget',
					'eligible'           => true,
					'reason'             => '',
					'provider'           => 'gh',
					'repository'         => 'acme/widget',
					'suggest_provider'   => '',
					'suggest_repository' => '',
					'working_copy'       => '',
				),
			),
			'managed' => array(
				array(
					'provider'      => 'gh',
					'repository_id' => '777',
					'repository'    => 'acme/managed-widget',
					'subdirectory'  => '',
					'name'          => 'Managed Widget',
					'url'           => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=managed-widget%2Fmanaged-widget.php',
				),
			),
		);

		// 1. Unmanaged installed match auto-pivots into Connect mode with locked Option A inline copy and escape hatch.
		PackagePagePresenter::record_install_lookup_result(
			'plugin',
			array(
				'success' => true,
				'status'  => 200,
				'mode'    => 'lookup',
				'data'    => array(
					'repository' => array(
						'provider'               => 'gh',
						'locator'                => 'acme/widget',
						'provider_repository_id' => '555',
						'default_branch'         => 'main',
						'private'                => false,
					),
				),
			)
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$unmanaged_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-auto-selected-connect="widget/widget.php"', $unmanaged_html );
		self::assertStringContainsString( 'Widget is already on this site. Continuing will connect the installed copy instead of installing a new one.', $unmanaged_html );
		self::assertStringContainsString( 'href="#ran-booster-connect">Choose a different package</a>', $unmanaged_html );
		self::assertStringContainsString( '>Replace files and connect</button>', $unmanaged_html );
		self::assertStringContainsString( 'I understand this will replace the installed files.', $unmanaged_html );
		self::assertStringContainsString( 'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch main). Any file changes you have made locally will be lost.', $unmanaged_html );

		// 2. Managed repository match promotes Manage <Name> and disables/hides dead-end Install submit buttons.
		PackagePagePresenter::record_install_lookup_result(
			'plugin',
			array(
				'success' => true,
				'status'  => 200,
				'mode'    => 'lookup',
				'data'    => array(
					'repository' => array(
						'provider'               => 'gh',
						'locator'                => 'acme/managed-widget',
						'provider_repository_id' => '777',
						'default_branch'         => 'main',
						'private'                => false,
					),
				),
			)
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$managed_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-managed-match="1"', $managed_html );
		self::assertStringNotContainsString( 'data-ran-booster-auto-selected-connect=', $managed_html );
		self::assertStringContainsString( 'Already managed by Booster.', $managed_html );
		self::assertStringContainsString( 'data-ran-booster-managed-match-subfolder', $managed_html );
		self::assertStringContainsString( 'select Look up again before installing.', $managed_html );
		self::assertMatchesRegularExpression( '/<details id="ran-booster-branch-advanced-disclosure"[^>]*\bopen\b/', $managed_html );
		self::assertStringContainsString( 'data-ran-booster-managed-match-link>Manage Managed Widget</a>', $managed_html );
		self::assertStringNotContainsString( 'data-ran-booster-default-submit', $managed_html );
		self::assertMatchesRegularExpression( '/data-ran-booster-install-submit="primary"[^>]*hidden[^>]*disabled/', $managed_html );

		// 3. Multiple eligible installed plugins sharing an Update URI never auto-pivot (operator chooses target).
		$connect_choices['choices'][] = array(
			'identifier'         => 'widget-pro/widget-pro.php',
			'name'               => 'Widget Pro',
			'eligible'           => true,
			'reason'             => '',
			'provider'           => 'gh',
			'repository'         => 'acme/widget',
			'suggest_provider'   => '',
			'suggest_repository' => '',
			'working_copy'       => '',
		);
		PackagePagePresenter::record_install_lookup_result(
			'plugin',
			array(
				'success' => true,
				'status'  => 200,
				'mode'    => 'lookup',
				'data'    => array(
					'repository' => array(
						'provider'               => 'gh',
						'locator'                => 'acme/widget',
						'provider_repository_id' => '555',
						'default_branch'         => 'main',
						'private'                => false,
					),
				),
			)
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$ambiguous_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'ran-booster-repository-lookup__match', $ambiguous_html );
		self::assertStringNotContainsString( 'data-ran-booster-auto-selected-connect=', $ambiguous_html );
		if ( 1 !== preg_match( '/<select\b[^>]*id="ran-booster-connect"[^>]*>.*?<\/select>/s', $ambiguous_html, $connect_select_match ) ) {
			self::fail( 'Expected the Connect select element in the rendered create form.' );
		}
		self::assertStringNotContainsString( 'selected', $connect_select_match[0] );
		self::assertStringContainsString( '>Install plugin</button>', $ambiguous_html );
		self::assertStringNotContainsString( '>Replace files and connect</button>', $ambiguous_html );

		// 4. Bound older-build retry includes the pinned short commit SHA in the inline replace copy.
		$connect_choices['choices'] = array( $connect_choices['choices'][0] );
		$_POST['ran_booster']       = array(
			'action'     => 'install-plugin',
			'connect'    => 'widget/widget.php',
			'provider'   => 'gh',
			'repository' => 'acme/widget',
			'branch'     => 'legacy-1.0',
		);
		PackagePagePresenter::record_connect_older( 'plugin', '0123456789abcdef0123456789abcdef01234567' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$bound_older_html = (string) ob_get_clean();
		$_POST            = array();

		self::assertStringNotContainsString( 'data-ran-booster-auto-selected-connect=', $bound_older_html );
		self::assertStringContainsString( 'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch legacy-1.0, commit 0123456). Any file changes you have made locally will be lost.', $bound_older_html );
		self::assertStringContainsString( 'I understand this will replace the installed files.', $bound_older_html );
		self::assertStringContainsString( 'I have a database backup. Install the older version.', $bound_older_html );

		// 5. Server-rendered manual Connect selection (via ?connect= entry link or submitted choice) never carries the auto-selected marker, even when a lookup result is present.
		$connect_identifier = 'widget/widget.php';
		PackagePagePresenter::record_install_lookup_result(
			'plugin',
			array(
				'success' => true,
				'status'  => 200,
				'mode'    => 'lookup',
				'data'    => array(
					'repository' => array(
						'provider'               => 'gh',
						'locator'                => 'acme/widget',
						'provider_repository_id' => '555',
						'default_branch'         => 'main',
						'private'                => false,
					),
				),
			)
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		$manual_link_html = (string) ob_get_clean();
		unset( $connect_identifier );

		self::assertStringNotContainsString( 'data-ran-booster-auto-selected-connect=', $manual_link_html );
		self::assertMatchesRegularExpression( '/<option value="widget\/widget\.php"[^>]*selected/', $manual_link_html );
	}

	private function action_group_by_class( string $html, string $css_class ): string {
		self::assertMatchesRegularExpression( '/<div[^>]*class="[^"]*' . preg_quote( $css_class, '/' ) . '[^"]*"[^>]*>.*?<\/div>/s', $html );
		preg_match( '/<div[^>]*class="[^"]*' . preg_quote( $css_class, '/' ) . '[^"]*"[^>]*>.*?<\/div>/s', $html, $matches );

		self::assertTrue( array_key_exists( 0, $matches ) );

		return $matches[0];
	}

	/** @return list<string> */
	private function h3_headings( string $html ): array {
		preg_match_all( '/<h3[^>]*>(.*?)<\/h3>/s', $html, $matches );

		return array_map(
			static fn ( string $heading ): string => trim( wp_strip_all_tags( $heading, true ) ),
			$matches[1]
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused package fake stays beside shared view coverage.
final class RepeatPackageViewPackage extends AbstractPackage {
	public string $name;
	public string $version                = '';
	public ?string $display_name_override = null;

	public function __construct( private readonly string $identifier = '' ) {
		$this->name = 'Example package';
	}

	public function get_display_name(): string {
		return $this->display_name_override ?? parent::get_display_name();
	}

	public function get_identifier(): string {
		return $this->identifier;
	}

	protected function runtime_slug(): string {
		return 'example';
	}
}
