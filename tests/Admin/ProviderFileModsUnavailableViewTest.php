<?php
/**
 * View and presenter tests for provider file-mods unavailability, signing-secret limits, and rotation notices.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use Closure;
use DOMElement;
use DOMNode;
use DOMXPath;
use LogicException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\BuildsStubDashboard;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\HtmxResponseCapture;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\Tests\Support\TempDirectoryTrait;

require_once __DIR__ . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

/** Contracts for file-mods mutation locks, signing-secret capacity/scopes, and signed rotation notices. */
final class ProviderFileModsUnavailableViewTest extends TroubleshootingViewTestCase {

	use BuildsStubDashboard;
	use ProviderViewFixturesTrait;
	use TempDirectoryTrait;

	private const string PROVIDER_REASON    = 'This site does not allow file changes, so Booster cannot change saved credentials.';
	private const string FILE_MODS_NOTICE   = 'ran-booster-provider-file-mods-notice';
	private const string CAPACITY_NOTE      = 'ran-booster-webhook-capacity-note';
	private const string WEBHOOK_HEADING    = 'ran-booster-repository-webhook-heading';
	private const string AUTOMATION_HEADING = 'ran-booster-repository-webhook-automation-heading';
	private const string INCOMPLETE_HEADING = 'ran-booster-repository-incomplete-inventory-heading';
	private const array MANUAL_POLICIES     = array(
		'automatic' => 0,
		'manual'    => 1,
		'disabled'  => 0,
	);
	private const string DELETE_WEBHOOK_BTN = '//form[.//input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]//button[not(@disabled) and normalize-space(.)="Delete"]';

	#[After]
	protected function reset_file_mods_globals(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_interaction_test_multisite'],
			$GLOBALS['ran_booster_interaction_test_actions'],
			$GLOBALS['ran_booster_interaction_test_meta'],
			$GLOBALS['ran_booster_test_capabilities']
		);
		$_GET = array();
	}

	#[DataProvider( 'blocked_editor_request_provider' )]
	public function test_projection_blocks_editor_opening_when_file_mods_are_disabled( string $id, bool $open, bool $draft = false, ?string $label = null ): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$request    = array(
			'id'   => $id,
			'open' => $open,
		) + ( $draft ? array( 'draft' => true ) : array() ) + ( null !== $label ? array( 'label' => $label ) : array() );
		$projection = $this->project_profile_list(
			$this->saved_credentials(),
			array(),
			array(
				'provider_view'           => 'credentials',
				'replace_credential'      => $id,
				'credential_form_request' => $request,
			)
		);

		self::assertTrue( $projection['file_mods_disabled'] );
		self::assertFalse( $projection['credential_form']['open'] );
		self::assertFalse( $projection['credential_form']['draft'] );
	}

	/** @return iterable<string, array{0: string, 1: bool, 2?: bool, 3?: ?string}> */
	public static function blocked_editor_request_provider(): iterable {
		yield 'open new editor' => array( '', true );
		yield 'replace saved credential' => array( 'saved_cred', false );
		yield 'open unsaved draft' => array( '', true, true, 'Unsaved draft' );
	}

	public function test_file_mods_disabled_locks_mutations_across_overview_credentials_and_signing_secrets(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$public_lookup_submit                                    = '//form[input[@name="ran_booster[action]" and @value="save-public-lookup-profile"]]//button[@type="submit" and not(@disabled)]';

		$empty_html  = $this->render_fixture_provider( 'overview' );
		$empty_xpath = $this->xpath( $empty_html );
		self::assertSame( 1, substr_count( $empty_html, self::PROVIDER_REASON ) );
		self::assert_xpath_count( 1, $empty_xpath, '//*[@id="' . self::FILE_MODS_NOTICE . '"]' );
		self::assert_xpath_count( 1, $empty_xpath, $public_lookup_submit );
		self::assert_disabled_button( $empty_xpath, 'Add credential' );
		self::assert_omits_all( $empty_html, array( 'ran-booster-open-credential-modal', 'ran-booster-credential-editor', 'save-access-profile', 'save-webhook-profile' ) );

		self::assert_disabled_button( $this->xpath( $this->render_fixture_provider( 'overview', task: 'push-to-deploy' ) ), 'Add webhook secret' );
		$populated_xpath = $this->xpath( $this->render_fixture_provider( 'overview', $this->saved_credentials(), $this->saved_webhooks() ) );
		self::assert_xpath_count( 1, $populated_xpath, '//a[normalize-space(.)="Manage credentials"]' );
		self::assert_xpath_count( 1, $populated_xpath, $public_lookup_submit );
		self::assert_manage_webhook_links( $this->xpath( $this->render_fixture_provider( 'overview', $this->saved_credentials(), $this->saved_webhooks(), task: 'push-to-deploy' ) ) );

		$cred_html  = $this->render_fixture_provider(
			'credentials',
			$this->saved_credentials(),
			form_request: array(
				'id'   => 'saved_cred',
				'open' => true,
			)
		);
		$cred_xpath = $this->xpath( $cred_html );
		self::assertSame( 1, substr_count( $cred_html, 'Managed by deployment configuration' ) );
		self::assert_xpath_count( 2, $cred_xpath, '//form[input[@name="ran_booster[action]" and @value="validate-access-profile"]]//button[@type="submit" and not(@disabled)]' );
		foreach ( array( 'Add credential', 'Edit', 'Delete' ) as $label ) {
			self::assert_disabled_button( $cred_xpath, $label );
		}
		self::assert_omits_all(
			$cred_html,
			array( 'ran-booster-open-credential-modal', 'ran-booster-open-delete-credential-modal', 'ran-booster-credential-editor', 'save-access-profile', 'delete-access-profile', 'swap-access-profile', 'ran-booster-open-swap-credential-modal', 'Replace token' )
		);

		$hook_html  = $this->render_fixture_provider( 'signing-secrets', webhooks: $this->saved_webhooks() );
		$hook_xpath = $this->xpath( $hook_html );
		self::assertSame( 1, substr_count( $hook_html, 'Managed by deployment configuration' ) );
		self::assert_xpath_count( 0, $hook_xpath, '//form[input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]' );
		foreach ( array( 'Add webhook secret', 'Edit', 'Delete' ) as $label ) {
			self::assert_disabled_button( $hook_xpath, $label );
		}
		self::assert_omits_all( $hook_html, array( 'ran-booster-open-credential-modal', 'save-webhook-profile', 'value="delete-webhook-profile"', 'data-credential-modal="webhook"' ) );
	}

	public function test_credentials_view_renders_single_edit_action_on_expired_rows_and_swap_consumers_only_when_eligible_and_authorized(): void {
		$credentials = array(
			self::fixture_credential( 'expired_cred', 'Expired PAT' ),
			self::fixture_credential( 'healthy_cred', 'Healthy PAT' ),
		);
		$expired     = array(
			'stage'       => 'expired',
			'badge_tone'  => 'error',
			'badge_label' => 'Expired 2026-01-01',
		);
		$usage       = static fn ( int $total ): array => array(
			'available' => true,
			'total'     => $total,
			'packages'  => array(),
		);
		$render      = fn ( array $profiles, array $states ): string => $this->render_fixture_provider(
			'credentials',
			array_values( $profiles ),
			adjust: static function ( array $data ) use ( $states ): array {
				foreach ( $data['credential_profiles'] as &$profile ) {
					if ( isset( $states[ $profile['id'] ] ) ) {
						$profile = array_merge( $profile, $states[ $profile['id'] ] );
					}
				}
				unset( $profile );
				return $data;
			}
		);

		$html  = $render(
			$credentials,
			array(
				'expired_cred' => array(
					'expiry_status'         => $expired,
					'usage'                 => $usage( 2 ),
					'public_lookup_default' => true,
				),
				'healthy_cred' => array(
					'expiry_status' => array(
						'stage'       => 'future',
						'badge_tone'  => 'neutral',
						'badge_label' => 'Expires 2027-12-01',
					),
					'usage'         => $usage( 0 ),
				),
			)
		);
		$xpath = $this->xpath( $html );

		self::assert_omits_all( $html, array( 'Replace token', 'data-require-secret', 'require_secret=1' ) );
		self::assertStringContainsString( 'replace_credential=expired_cred', self::xpath_string( $xpath, '//a[@data-modal="access" and @data-id="expired_cred"]/@href' ) );
		self::assert_xpath_count( 1, $xpath, '//a[@data-modal="access" and @data-id="expired_cred" and normalize-space(.)="Edit"]' );
		self::assert_xpath_count( 1, $xpath, '//a[@data-modal="access" and @data-id="healthy_cred" and normalize-space(.)="Edit"]' );
		self::assert_xpath_count( 1, $xpath, '//a[contains(@class,"ran-booster-open-swap-credential-modal") and @data-id="expired_cred" and normalize-space(.)="Swap consumers"]' );
		self::assert_xpath_count( 0, $xpath, '//a[contains(@class,"ran-booster-open-swap-credential-modal") and @data-id="healthy_cred"]' );
		self::assertStringContainsString( 'data-ran-booster-provider-modal-url=', $html );
		self::assert_xpath_count( 0, $xpath, '//div[@id="ran-booster-delete-access-modal" or @id="ran-booster-swap-access-modal"]' );

		$modal_presenter                      = $this->presenter( $credentials, array() );
		$modal_data                           = $modal_presenter->build( 'fixture' ) + array(
			'provider_view'       => 'credentials',
			'provider_task'       => 'repositories',
			'provider_list_state' => self::default_list_state(),
		);
		$modal_data['credential_profiles'][0] = array_merge(
			$modal_data['credential_profiles'][0],
			array(
				'expiry_status'         => $expired,
				'usage'                 => $usage( 2 ),
				'public_lookup_default' => true,
			)
		);
		$modal_data['credential_profiles'][1] = array_merge(
			$modal_data['credential_profiles'][1],
			array(
				'usage' => $usage( 0 ),
			)
		);
		$modal_data                           = $this->provider_view_data( $modal_data );
		$modal_data                           = array_merge( $modal_data, $modal_presenter->profile_list()->project( $modal_data ) );
		$delete_target                        = $modal_presenter->profile_list()->credential_action_modal(
			$modal_data['credential_list']['rows'],
			'delete-access',
			'expired_cred'
		);
		$swap_target                          = $modal_presenter->profile_list()->credential_action_modal(
			$modal_data['credential_list']['rows'],
			'swap-access',
			'expired_cred'
		);
		$delete_xpath                         = $this->xpath(
			$this->render_view_data(
				$modal_data + array(
					'provider_modal_fragment' => 'delete-access',
					'provider_modal_target'   => $delete_target,
				),
				'provider/modals.php'
			)
		);
		self::assert_xpath_count( 1, $delete_xpath, '//input[@id="ran-booster-delete-access-transfer-public-lookup"]' );
		$swap_xpath = $this->xpath(
			$this->render_view_data(
				$modal_data + array(
					'provider_modal_fragment' => 'swap-access',
					'provider_modal_target'   => $swap_target,
				),
				'provider/modals.php'
			)
		);
		self::assert_xpath_count( 0, $swap_xpath, '//select[@id="ran-booster-swap-access-replacement"]/option[@value=":default"]' );

		// Omitted when only 1 configured credential exists.
		$sole_xpath = $this->xpath( $render( array( $credentials[0] ), array( 'expired_cred' => array( 'usage' => $usage( 2 ) ) ) ) );
		self::assert_xpath_count( 0, $sole_xpath, '//a[contains(@class,"ran-booster-open-swap-credential-modal")] | //table//a[normalize-space(.)="Swap consumers"]' );

		// Without CredentialAuthority (activate_plugins=false), Edit, Swap consumers, and modals are omitted.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		self::assert_omits_all(
			$render(
				$credentials,
				array(
					'expired_cred' => array(
						'expiry_status' => $expired,
						'usage'         => $usage( 2 ),
					),
				)
			),
			array( 'Replace token', 'Swap consumers', 'id="ran-booster-swap-access-modal"', 'id="ran-booster-credential-editor"', 'id="ran-booster-delete-access-modal"' )
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_notice_attributes_disallow_file_mods_constant_on_credentials_and_repository_detail(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress DISALLOW_FILE_MODS constant.
		define( 'DISALLOW_FILE_MODS', true );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$expected_cause = 'Cause: the DISALLOW_FILE_MODS constant is enabled in wp-config.php.';
		foreach ( array( 'overview', 'credentials', 'signing-secrets' ) as $view ) {
			$text = self::xpath_text(
				$this->xpath( $this->render_fixture_provider( $view, $this->saved_credentials(), $this->saved_webhooks() ) ),
				'//*[@id="' . self::FILE_MODS_NOTICE . '"]'
			);
			self::assert_contains_all( $text, array( self::PROVIDER_REASON, $expected_cause ), $view );
		}

		$repo_html = $this->render_fixture_provider(
			'overview',
			readiness_repositories: array( self::readiness_repo_fixture( 'owner/repo', '101', 'none', 'fixture', with_empty_reasons: true ) ),
			provider_repositories: array( 'repositories' => array( self::inventory_row( 'owner/repo', '101' ) ) ),
			requested_repository_id: '101'
		);
		self::assertStringContainsString( self::PROVIDER_REASON . ' ' . $expected_cause, $repo_html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_notice_attributes_filter_sources_without_leaking_paths_and_redacts_unprivileged(): void {
		$root           = $this->make_temp_dir( 'booster-provider-file-mod-' );
		$plugin_dir     = $root . '/private-server-path/plugins';
		$mu_dir         = $root . '/private-server-path/mu-plugins';
		$write_callback = static function ( string $path ): Closure {
			self::make_dir( dirname( $path ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixture.
			file_put_contents( $path, "<?php\nreturn static fn (): bool => false;\n" );
			return require $path;
		};
		$set_filter     = static function ( array $callbacks ): void {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
			$GLOBALS['wp_filter'] = array( 'file_mod_allowed' => (object) array( 'callbacks' => array( 10 => $callbacks ) ) );
		};

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress mu-plugin directory constant.
			define( 'WPMU_PLUGIN_DIR', $mu_dir );
			$plugin_closure = $write_callback( $plugin_dir . '/site-lockdown/site-lockdown.php' );
			$mu_closure     = $write_callback( $mu_dir . '/host-lockdown.php' );
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

			$set_filter( array( 'site_lockdown' => array( 'function' => $plugin_closure ) ) );
			$plugin_html = $this->render_fixture_provider( 'credentials', $this->saved_credentials() );
			self::assertStringContainsString( self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter (registered by plugin site-lockdown).', $plugin_html );
			self::assert_omits_all( $plugin_html, array( $root, $plugin_dir, $mu_dir, 'private-server-path', '/Users/', '/var/', '/srv/', '/home/' ) );

			$set_filter( array( 'host_lockdown' => array( 'function' => $mu_closure ) ) );
			$mu_html = $this->render_fixture_provider( 'credentials', $this->saved_credentials() );
			self::assertStringContainsString( self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter (registered by must-use plugin host-lockdown.php).', $mu_html );
			self::assert_omits_all( $mu_html, array( $root, $plugin_dir, $mu_dir, 'private-server-path' ) );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
			$projection                               = $this->project_profile_list( $this->saved_credentials(), array(), array( 'provider_view' => 'credentials' ) );
			self::assertSame( 'Cause: a file_mod_allowed filter callback is disabling file modifications.', $projection['file_mods_disabled_cause'] );
			unset( $GLOBALS['ran_booster_test_capabilities'] );

			$set_filter(
				array(
					'internal'      => array( 'function' => 'strlen' ),
					'site_lockdown' => array( 'function' => $plugin_closure ),
				)
			);
			$mixed_html = $this->render_fixture_provider( 'credentials', $this->saved_credentials() );
			self::assertStringContainsString( self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter callback is disabling file modifications.', $mixed_html );
			self::assertStringNotContainsString( 'site-lockdown', $mixed_html );
		} finally {
			unset( $GLOBALS['wp_filter'] );
		}
	}

	public function test_used_by_and_rotation_notice_preserve_escaped_repositories_across_search_and_pagination(): void {
		$base_xpath = $this->xpath( $this->render_push_fixture() );
		$owner      = $this->disclosure( $base_xpath, 'owner_hook' );
		self::assertSame( '6 repositories', $owner['summary'] );
		self::assertSame(
			array(
				'acme/<img src=x onerror=alert(1)>' => self::repo_card_url( '101' ),
				'acme/beta'                         => self::repo_card_url( '102' ),
				'acme/moved'                        => null,
				'acme/no-id'                        => null,
				'acme/old'                          => null,
				'acme/partial'                      => self::repo_card_url( '505', self::INCOMPLETE_HEADING ),
			),
			$owner['items']
		);
		self::assertSame( '', $this->disclosure( $base_xpath, 'beta_hook' )['summary'] );
		self::assertSame( array( 'acme/beta' ), array_keys( $this->disclosure( $base_xpath, 'beta_hook' )['items'] ) );

		$filtered_html  = $this->render_push_fixture(
			self::adjust_list_state( array( 'search' => 'Old label' ) ),
			$this->verified_rotation_interaction( 'fixture', 'owner_hook', array( 's' => 'Old label' ) )
		);
		$filtered_xpath = $this->xpath( $filtered_html );
		self::assertSame( array(), $this->disclosure( $filtered_xpath, 'owner_hook' )['items'] );
		$notice = $this->rotation_notice( $filtered_xpath );
		self::assertNotNull( $notice );
		self::assertCount( 2, $notice['sections'] );
		self::assertSame( array( 'acme/<img src=x onerror=alert(1)>', 'acme/moved', 'acme/no-id', 'acme/old', 'acme/partial' ), array_keys( $notice['sections'][0]['items'] ) );
		self::assertNull( $notice['sections'][0]['items']['acme/no-id'] );
		self::assertSame( array( 'acme/beta' ), array_keys( $notice['sections'][1]['items'] ) );
		self::assert_omits_all( $filtered_html, array( '<img src=x', '<script>alert("label")' ) );

		$sorting     = array(
			'orderby' => 'name',
			'order'   => 'asc',
		);
		$paged_xpath = $this->xpath(
			$this->render_push_fixture(
				self::adjust_list_state( array( 'paged' => 2 ) + $sorting ),
				$this->verified_rotation_interaction( 'fixture', 'beta_hook', array( 'paged' => '2' ) + $sorting ),
				array_map( static fn ( int $i ): array => self::webhook_profile_fixture( 'extra_' . $i, sprintf( 'Zeta secret %02d', $i ), 'repository', 'other/repo-' . $i ), range( 1, 20 ) )
			)
		);
		self::assertSame( array(), $this->disclosure( $paged_xpath, 'beta_hook' )['items'] );
		$paged_notice = $this->rotation_notice( $paged_xpath );
		self::assertNotNull( $paged_notice );
		self::assertSame( array( 'acme/beta' => self::repo_card_url( '102' ) ), $paged_notice['items'] );
	}

	#[DataProvider( 'managed_mode_provider' )]
	public function test_rotation_notice_splits_repositories_by_verifying_secret_and_targets_mode_headings( bool $managed ): void {
		$webhooks   = array(
			self::webhook_profile_fixture( 'owner_hook', 'Acme owner secret', 'owner', 'acme' ),
			self::webhook_profile_fixture( 'this_hook', 'Verified-this secret', 'repository', 'acme/verified-this', authority_id: '202' ),
			self::webhook_profile_fixture( 'other_hook', 'Verified-other secret', 'repository', 'acme/verified-other', authority_id: '203' ),
			self::webhook_profile_fixture( 'unknown_hook', 'Unknown secret', 'repository', 'acme/unknown', authority_id: '204' ),
			self::webhook_profile_fixture( 'stale_hook', 'Stale secret', 'repository', 'acme/stale-secret', authority_id: '205' ),
			self::webhook_profile_fixture( 'solo_hook', 'Solo repo secret', 'repository', 'solo/only', authority_id: '301' ),
		);
		$repo_specs = array(
			array( 'acme/only-owner', '201', null, array() ),
			array( 'acme/verified-this', '202', 'owner_hook', array() ),
			array( 'acme/verified-other', '203', 'other_hook', array() ),
			array( 'acme/unknown', '204', null, array() ),
			array( 'acme/stale-secret', '205', 'deleted_hook', array() ),
			array( 'acme/partial', '505', null, array( 'package_summaries_omitted' => 1 ) ),
			array( 'solo/only', '301', null, array() ),
		);

		$repositories = array_map( static fn ( array $spec ): array => self::readiness_repo_fixture( $spec[0], $spec[1], 'shared', 'fixture', verified_secret_id: $spec[2] ), $repo_specs );
		$table_rows   = array( 'repositories' => array_map( static fn ( array $spec ): array => self::inventory_row( $spec[0], $spec[1], $spec[3] ), $repo_specs ) );
		$card         = static fn ( string $id ): string => self::repo_card_url( $id, $managed ? self::AUTOMATION_HEADING : self::WEBHOOK_HEADING );
		$set_managed  = static function ( array $data ) use ( $managed ): array {
			$data['provider']['capabilities']['webhook_lifecycle'] = $managed;
			return $data;
		};
		$render_xpath = fn ( string $secret_id ): DOMXPath => $this->xpath(
			$this->render_fixture_provider( 'signing-secrets', webhooks: $webhooks, readiness_repositories: $repositories, provider_repositories: $table_rows, adjust: $set_managed, interaction: $this->verified_rotation_interaction( 'fixture', $secret_id ) )
		);

		$owner_notice = $this->rotation_notice( $render_xpath( 'owner_hook' ) );
		self::assertNotNull( $owner_notice );
		self::assertCount( 2, $owner_notice['sections'] );
		self::assertStringContainsString( $managed ? 'Open Push-to-Deploy on these repositories and run Set up.' : 'Update the webhook secret on Fixture for these repositories.', $owner_notice['sections'][0]['message'] );
		self::assertSame(
			array(
				'acme/only-owner'    => $card( '201' ),
				'acme/verified-this' => $card( '202' ),
				'acme/partial'       => self::repo_card_url( '505', self::INCOMPLETE_HEADING ),
			),
			$owner_notice['sections'][0]['items']
		);
		self::assertStringContainsString( 'if their webhooks use this secret.', $owner_notice['sections'][1]['message'] );
		self::assertSame(
			array(
				'acme/unknown'      => $card( '204' ),
				'acme/stale-secret' => $card( '205' ),
			),
			$owner_notice['sections'][1]['items']
		);
		self::assertArrayNotHasKey( 'acme/verified-other', $owner_notice['items'] );
		self::assert_omits_all( $owner_notice['sections'][0]['message'] . $owner_notice['sections'][1]['message'], array( 'GitHub', 'Repair' ) );

		$repo_cases = array(
			'solo_hook'    => array( true, 'solo/only', '301' ),
			'other_hook'   => array( true, 'acme/verified-other', '203' ),
			'this_hook'    => null,
			'unknown_hook' => array( false, 'acme/unknown', '204' ),
			'stale_hook'   => array( false, 'acme/stale-secret', '205' ),
		);
		foreach ( $repo_cases as $secret_id => $expected ) {
			$notice = $this->rotation_notice( $render_xpath( $secret_id ) );
			if ( null === $expected ) {
				self::assertNull( $notice );
				continue;
			}
			self::assertNotNull( $notice );
			self::assertCount( 1, $notice['sections'] );
			self::assertSame( $expected[0], ! str_contains( $notice['sections'][0]['message'], 'if its webhook uses this secret.' ) );
			self::assertSame( array( $expected[1] => $card( $expected[2] ) ), $notice['sections'][0]['items'] );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function managed_mode_provider(): iterable {
		yield 'manual' => array( false );
		yield 'managed' => array( true );
	}

	#[DataProvider( 'rejected_rotation_marker_provider' )]
	public function test_a_forged_stale_unknown_or_unused_rotation_marker_shows_no_notice(
		string $mode,
		string $action = 'save-webhook-profile',
		string $provider = 'fixture',
		string $secret_id = 'owner_hook',
		?string $tamper = null,
		bool $failure = false,
		?string $override_view = null
	): void {
		if ( 'raw-unsigned' === $mode || 'raw-signed-nonce' === $mode ) {
			$_GET   = array( 'view' => 'signing-secrets' ) + (
				'raw-unsigned' === $mode
					? array( ProviderProfileAdminController::ROTATED_SECRET => $secret_id )
					: ProviderProfileAdminController::rotation_args( $provider, $secret_id )
			);
			$facade = new CoreAdminInteractionFacade();
			$facade->prepare_pending_feedback();
		} else {
			$rotation      = 'append-rotation-nonce' === $tamper ? array() : ProviderProfileAdminController::rotation_args( $provider, $secret_id );
			$get_overrides = match ( $tamper ) {
				'forged-rotation-nonce'    => array( ProviderProfileAdminController::ROTATED_SECRET_NONCE => 'forged' ),
				'forged-interaction-nonce' => array( '_ran_booster_interaction_nonce' => 'forged' ),
				'append-rotation-nonce'    => ProviderProfileAdminController::rotation_args( $provider, $secret_id ),
				default                    => array(),
			};
			$facade = $this->interaction_after_outcome( $action, $provider, $rotation, $get_overrides, $failure );
		}

		self::assertNull( $this->rotation_notice( $this->xpath( $this->render_push_fixture( null, $facade, view: $override_view ?? 'signing-secrets' ) ) ) );
	}

	/** @return iterable<string, array{0: string, 1?: string, 2?: string, 3?: string, 4?: ?string, 5?: bool, 6?: ?string}> */
	public static function rejected_rotation_marker_provider(): iterable {
		yield 'unsigned raw get' => array( 'raw-unsigned' );
		yield 'valid rotation nonce without signed interaction' => array( 'raw-signed-nonce' );
		yield 'forged rotation nonce' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', 'forged-rotation-nonce' );
		yield 'forged interaction nonce' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', 'forged-interaction-nonce' );
		yield 'delete action with rotation args' => array( 'outcome', 'delete-webhook-profile', 'fixture', 'owner_hook' );
		yield 'valid delete with appended rotation nonce' => array( 'outcome', 'delete-webhook-profile', 'fixture', 'owner_hook', 'append-rotation-nonce' );
		yield 'failed save with rotation args' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', null, true );
		yield 'other provider' => array( 'outcome', 'save-webhook-profile', 'other', 'owner_hook' );
		yield 'unknown secret' => array( 'outcome', 'save-webhook-profile', 'fixture', 'missing_hook' );
		yield 'no repository' => array( 'outcome', 'save-webhook-profile', 'fixture', 'unused_hook' );
		yield 'other provider view' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', null, false, 'credentials' );
	}

	/** @param list<string>|null $reasons */
	#[DataProvider( 'unavailable_inventory_provider' )]
	public function test_an_unavailable_repository_inventory_never_reads_as_no_repositories( ?array $reasons ): void {
		$notice = $this->rotation_notice(
			$this->xpath(
				$this->render_push_fixture(
					static function ( array $data ) use ( $reasons ): array {
						if ( null === $reasons ) {
							unset( $data['webhook_assistance_readiness'] );
						} else {
							$data['webhook_assistance_readiness']['site']['reason_codes'] = $reasons;
						}
						return $data;
					},
					$this->verified_rotation_interaction( 'fixture', 'unused_hook' )
				)
			)
		);
		self::assertNotNull( $notice );
		self::assertSame( 'Booster could not list the repositories that use this secret. Pushes signed with the old value are rejected until each repository is updated.', $notice['message'] );
		self::assertSame( array(), $notice['items'] );
	}

	/** @return iterable<string, array{list<string>|null}> */
	public static function unavailable_inventory_provider(): iterable {
		yield 'readiness missing' => array( null );
		yield 'database unavailable' => array( array( 'database_unavailable' ) );
		yield 'packages unavailable' => array( array( 'managed_packages_unavailable' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_push_to_deploy_links_use_the_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite']     = true;
		$GLOBALS['ran_booster_interaction_test_multisite'] = true;
		$xpath  = $this->xpath( $this->render_push_fixture( null, $this->verified_rotation_interaction( 'fixture', 'beta_hook' ) ) );
		$expect = array( 'acme/beta' => self::repo_card_url( '102', multisite: true ) );

		self::assertSame( $expect, $this->disclosure( $xpath, 'beta_hook' )['items'] );
		self::assertSame( $expect, $this->rotation_notice( $xpath )['items'] ?? null );
	}

	#[DataProvider( 'reload_rotation_notice_provider' )]
	public function test_reloading_the_unchanged_signed_url_does_not_repeat_the_rotation_notice( string $search, bool $enhanced ): void {
		$facade = $this->interaction_after_outcome(
			'save-webhook-profile',
			'fixture',
			ProviderProfileAdminController::rotation_args( 'fixture', 'beta_hook' ),
			list_query: '' === $search ? array() : array( 's' => $search ),
			enhanced: $enhanced
		);
		$adjust = '' === $search ? null : self::adjust_list_state( array( 'search' => $search ) );

		self::assertNotNull( $this->rotation_notice( $this->xpath( $this->render_push_fixture( $adjust, $facade ) ) ) );

		$facade->prepare_pending_feedback();
		self::assertNull( $facade->verified_rotated_webhook( 'fixture' ) );
		self::assertNull( $this->rotation_notice( $this->xpath( $this->render_push_fixture( $adjust, $facade ) ) ) );
	}

	/** @return iterable<string, array{string, bool}> */
	public static function reload_rotation_notice_provider(): iterable {
		yield 'native plain' => array( '', false );
		yield 'htmx plain' => array( '', true );
		yield 'native encoded search' => array( 'Acme & Co+#2', false );
		yield 'htmx encoded search' => array( 'Acme & Co+#2', true );
	}

	public function test_signing_secrets_capacity_scopes_and_refused_delivery_limits(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		// 1. Below limit: constant outside cap, Add carries nonce, no capacity note or Rows control.
		$below_html = $this->render_fixture_provider( 'signing-secrets', webhooks: $this->saved_webhooks() );
		self::assert_contains_all(
			$below_html,
			array(
				'<span>1 of 16 secrets</span>',
				'data-modal="webhook" hx-get="',
				'&amp;modal=webhook" hx-target="#ran-booster-provider-modal-host" hx-select="unset" hx-swap="innerHTML" hx-sync="#ran-booster-provider-modal-host:replace" hx-push-url="false">Add webhook secret</a>',
			)
		);
		self::assert_omits_all( $below_html, array( 'ran-booster-secret-page-size', self::CAPACITY_NOTE ) );

		// 2. At limit (16): Add disabled with capacity note while saved secrets remain editable; file-mods combines both notes.
		$at_xpath = $this->xpath( $this->render_fixture_provider( 'signing-secrets', webhooks: $this->many_webhooks( 16 ) ) );
		self::assert_xpath_count( 1, $at_xpath, '//span[@id="' . self::CAPACITY_NOTE . '" and contains(., "Limit of 16 webhook secrets reached.") and contains(., "shared owner secret")]' );
		self::assert_disabled_button( $at_xpath, 'Add webhook secret', self::CAPACITY_NOTE );
		self::assert_xpath_count( 16, $at_xpath, '//a[@data-modal="webhook" and normalize-space(.)="Edit"]' );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		self::assert_disabled_button(
			$this->xpath( $this->render_fixture_provider( 'signing-secrets', webhooks: $this->many_webhooks( 16 ) ) ),
			'Add webhook secret',
			self::FILE_MODS_NOTICE . ' ' . self::CAPACITY_NOTE
		);

		// 3. Retired & removed scopes count toward capacity, remain deletable (non-editable), respect file-mods lock, and hide empty management.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$retired_webhooks                                        = $this->many_webhooks( 15 );
		$retired_webhooks[]                                      = self::webhook_profile_fixture( 'retired_scope_hook', 'Retired scope secret', 'retired-scope', 'legacy' );
		$retired_html  = $this->render_fixture_provider( 'signing-secrets', webhooks: $retired_webhooks );
		$retired_xpath = $this->xpath( $retired_html );
		self::assert_contains_all( $retired_html, array( 'Retired-scope (no longer offered)', '<span>16 of 16 secrets</span>' ) );
		self::assert_xpath_count( 1, $retired_xpath, '//form[.//input[@name="ran_booster[id]" and @value="retired_scope_hook"]]//button[normalize-space(.)="Delete"]' );
		self::assert_xpath_count( 0, $retired_xpath, '//button[@data-id="retired_scope_hook"]' );
		self::assert_disabled_button( $retired_xpath, 'Add webhook secret', self::CAPACITY_NOTE );

		$repo_only_xpath = $this->xpath( $this->render_fixture_provider( 'signing-secrets', webhooks: $this->many_webhooks( 16 ), scope_codes: array( 'repository' ) ) );
		self::assert_xpath_count( 16, $repo_only_xpath, self::DELETE_WEBHOOK_BTN );
		self::assert_xpath_count( 0, $repo_only_xpath, '//button[normalize-space(.)="Edit"]' );
		self::assert_xpath_count( 1, $repo_only_xpath, '//span[@id="' . self::CAPACITY_NOTE . '" and normalize-space(.)="Limit of 16 webhook secrets reached. Remove a secret before adding another."]' );

		$over_webhooks  = $this->many_webhooks( 17 );
		$no_scope_xpath = $this->xpath( $this->render_fixture_provider( 'signing-secrets', webhooks: $over_webhooks, scope_codes: array() ) );
		self::assert_xpath_count( 17, $no_scope_xpath, self::DELETE_WEBHOOK_BTN );
		self::assert_xpath_count( 0, $no_scope_xpath, '//button[normalize-space(.)="Edit" or normalize-space(.)="Add webhook secret"] | //*[@data-modal="webhook" or @id="' . self::CAPACITY_NOTE . '"]' );
		self::assert_manage_webhook_links( $this->xpath( $this->render_fixture_provider( 'overview', webhooks: $over_webhooks, scope_codes: array(), task: 'push-to-deploy' ) ) );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		self::assert_disabled_button( $this->xpath( $this->render_fixture_provider( 'signing-secrets', webhooks: $over_webhooks, scope_codes: array() ) ), 'Delete', self::FILE_MODS_NOTICE, 17 );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		self::assertStringNotContainsString( 'ran-booster-webhook-secrets-heading', $this->render_fixture_provider( 'overview', scope_codes: array(), task: 'push-to-deploy' ) );
		self::assertStringNotContainsString( 'of 16 secrets</span>', $this->render_fixture_provider( 'signing-secrets', scope_codes: array() ) );

		// 4. Over-limit (>16) reports refused deliveries; at-limit (16 + constant) stays Ready locally.
		$summary = fn ( array $webhooks, string $status = '', string $search = '' ): array => $this->project_profile_list(
			array(),
			array_values( $webhooks ),
			array(
				'provider_list_state' => self::default_list_state(
					array(
						'status' => $status,
						'search' => $search,
					)
				),
			),
			true
		);
		$over    = $summary( $over_webhooks );
		self::assertSame( 'Needs attention', $over['webhook_summary']['status'] );
		self::assertSame( 0, $over['ready_webhook_profile_count'] );
		self::assertSame( 0, $summary( $over_webhooks, 'ready' )['webhook_list']['total'] );
		self::assertSame( 17, $summary( $over_webhooks, 'attention' )['webhook_list']['total'] );
		self::assertSame( 17, $summary( $over_webhooks, '', 'Deliveries refused' )['webhook_list']['total'] );
		self::assertStringContainsString( 'Signed deliveries are refused while more than 16 secrets are saved.', $this->render_fixture_provider( 'overview', webhooks: $over_webhooks, task: 'push-to-deploy' ) );

		$at_limit = array_merge( $this->many_webhooks( 16 ), array( $this->saved_webhooks()[1] ) );
		$at       = $summary( $at_limit );
		self::assertSame( 'Ready locally', $at['webhook_summary']['status'] );
		self::assertSame( 17, $at['ready_webhook_profile_count'] );
		self::assertSame( 17, $summary( $at_limit, 'ready' )['webhook_list']['total'] );
		self::assertSame( 0, $summary( $at_limit, 'attention' )['webhook_list']['total'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_raised_limit_restores_the_rows_control_and_pagination(): void {
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 25 );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		self::assert_contains_all(
			$this->render_fixture_provider( 'signing-secrets', webhooks: $this->many_webhooks( 21 ) ),
			array(
				'<span>21 of 25 secrets</span>',
				'<label for="ran-booster-secret-page-size">Rows</label>',
				'Page 1 of 2',
				'data-modal="webhook" hx-get="',
				'&amp;modal=webhook" hx-target="#ran-booster-provider-modal-host" hx-select="unset" hx-swap="innerHTML" hx-sync="#ran-booster-provider-modal-host:replace" hx-push-url="false">Add webhook secret</a>',
			)
		);
	}

	public function test_dashboard_storage_summary_and_repository_detail_respect_file_mods_lock(): void {
		$dashboard = $this->dashboard();
		$dashboard->set_secrets_storage_provisioning_result(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' )
		);

		foreach ( array( false, true ) as $file_mods_allowed ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;
			$summary = $dashboard->storage_summary();
			self::assertNotNull( $summary );
			self::assertSame( ! $file_mods_allowed, $summary['file_mods_disabled'] );
			self::assertArrayNotHasKey( 'can_provision', $summary );
			self::assertArrayNotHasKey( 'action_url', $summary );
		}

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$provider_url = static fn ( array $args = array() ): string => 'https://example.test/wp-admin/admin.php?' . http_build_query(
			array(
				'page' => 'ran-booster',
				'tab'  => 'fixture',
			) + $args
		);
		$rows         = array_values(
			( new ProviderRepositoryRowsNormalizer() )->project(
				array(
					self::inventory_row(
						'acme/uncovered',
						'101',
						array(
							'repository_url'      => 'https://fixtures.example.test/acme/uncovered',
							'package_references'  => array( 'uncovered/uncovered.php' ),
							'deployment_policies' => self::MANUAL_POLICIES,
						)
					),
				),
				'fixture',
				'Fixture',
				'Fixture webhooks',
				'Owner secret',
				'https://example.test/wp-json/ran-booster/v1/webhooks/fixture',
				true,
				array(
					'by_id'         => array( '101' => self::readiness_repo_fixture( 'acme/uncovered', '101', 'none', with_empty_reasons: true ) ),
					'by_repository' => array(),
				),
				null,
				'101',
				$provider_url,
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories'
			)['rows']
		);
		self::assertArrayNotHasKey( 'status_links', $rows[0] );
		ob_start();
		( new RepositoryDetailRenderer() )->render( $rows[0], 'Fixture', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=activity', true, '', null );
		self::assert_omits_all( (string) ob_get_clean(), array( 'Add repository secret', 'add_webhook_secret=1' ) );
	}

	public function test_repository_detail_manual_setup_respects_assisted_origin_stored_target_casing_and_authority_id(): void {
		$render_detail = fn ( array $webhooks, string $coverage = 'repository' ): string => $this->render_fixture_provider(
			'overview',
			webhooks: array_values( $webhooks ),
			readiness_repositories: array( self::readiness_repo_fixture( 'owner/repo', '101', $coverage, with_empty_reasons: true ) ),
			provider_repositories: array(
				'available'    => true,
				'repositories' => array(
					self::inventory_row(
						'owner/repo',
						'101',
						array(
							'repository_url'      => 'https://fixtures.example.test/owner/repo',
							'package_references'  => array( 'owner/repo.php' ),
							'deployment_policies' => self::MANUAL_POLICIES,
						)
					),
				),
			),
			task: 'repositories',
			requested_repository_id: '101'
		);

		$assisted_html = $render_detail( array( self::webhook_profile_fixture( 'wh_000000000000000000000001', 'Booster managed hook', 'repository', 'owner/repo', authority_id: '101', origin: 'assisted' ) ) );
		self::assert_contains_all( $assisted_html, array( 'Booster managed hook (Fixture repository)', 'value="saved:wh_000000000000000000000001"' ) );
		self::assert_omits_all( $assisted_html, array( 'value="__new__"', 'value="__replace__"', 'data-ran-booster-manual-secret-form', 'Save webhook secret' ) );

		$conflict_html = $render_detail( array( self::webhook_profile_fixture( 'wh_000000000000000000000002', 'Old recreated repo secret', 'repository', 'owner/repo', authority_id: '999', origin: 'manual' ) ), 'none' );
		self::assert_omits_all( $conflict_html, array( 'Old recreated repo secret', 'value="__replace__"' ) );
		self::assertStringContainsString( '>New repository secret</option>', $conflict_html );

		$secrets     = SecretsFileTestFactory::create( $this->make_temp_dir( 'ran-booster-manual-replace-' ) . '/secrets.json', array(), ShippedSecretPolicyCatalog::create() );
		$manual_meta = static fn ( string $label, string $target ): array => array(
			'label'        => $label,
			'scope'        => 'repository',
			'target'       => $target,
			'authority_id' => '101',
			'origin'       => 'manual',
		);
		$saved_id    = $secrets->save_webhook( 'gh', null, $manual_meta( 'Cased manual hook', 'Owner/Repo' ), str_repeat( 'a', 32 ) );
		$xpath       = $this->xpath( $render_detail( array( self::webhook_profile_fixture( $saved_id, 'Cased manual hook', 'repository', 'Owner/Repo', authority_id: '101', origin: 'manual' ) ) ) );
		$changed     = false;
		$replaced_id = $secrets->save_webhook(
			'gh',
			self::xpath_string( $xpath, '//input[@name="ran_booster[id]"]/@value' ),
			$manual_meta(
				self::xpath_string( $xpath, '//input[@name="ran_booster[label]"]/@value' ),
				self::xpath_string( $xpath, '//input[@name="ran_booster[target]"]/@value' )
			),
			str_repeat( 'b', 32 ),
			$changed
		);
		self::assertSame( $saved_id, $replaced_id );
		self::assertTrue( $changed );
	}

	/**
	 * @param (Closure(array<string, mixed>): array<string, mixed>)|null $adjust
	 * @param list<array<string, mixed>>                                 $extra_webhooks
	 */
	private function render_push_fixture( ?Closure $adjust = null, ?CoreAdminInteractionFacade $interaction = null, array $extra_webhooks = array(), string $view = 'signing-secrets' ): string {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		return $this->render_fixture_provider(
			$view,
			webhooks: array_merge(
				array(
					self::webhook_profile_fixture( 'owner_hook', '<script>alert("label")</script> Renamed', 'owner', 'acme' ),
					self::webhook_profile_fixture( 'beta_hook', 'Beta secret', 'repository', 'acme/beta', authority_id: '102' ),
					self::webhook_profile_fixture( 'unused_hook', 'Unused secret', 'repository', 'other/none' ),
				),
				$extra_webhooks
			),
			readiness_repositories: array(
				self::readiness_repo_fixture( 'acme/<img src=x onerror=alert(1)>', '101', 'shared', 'fixture' ),
				self::readiness_repo_fixture( 'acme/beta', '102', 'shared', 'fixture' ),
				self::readiness_repo_fixture( 'acme/moved', null, 'shared', 'fixture' ),
				self::readiness_repo_fixture( 'acme/no-id', null, 'shared', 'fixture' ),
				self::readiness_repo_fixture( 'acme/old', '303', 'shared', 'fixture' ),
				self::readiness_repo_fixture( 'acme/partial', '505', 'shared', 'fixture' ),
				self::readiness_repo_fixture( 'other/delta', '201', 'shared', 'fixture' ),
			),
			provider_repositories: array(
				'repositories' => array(
					self::inventory_row( 'acme/<img src=x onerror=alert(1)>', '101' ),
					self::inventory_row( 'acme/beta', '102' ),
					self::inventory_row( 'acme/moved', '606' ),
					self::inventory_row( 'acme/moved', '607' ),
					self::inventory_row( 'acme/old', '303', array( 'historical' => true ) ),
					self::inventory_row( 'acme/partial', '505', array( 'package_summaries_omitted' => 1 ) ),
					self::inventory_row( 'other/delta', '201' ),
				),
			),
			adjust: $adjust,
			interaction: $interaction
		);
	}

	/** @param array<string, string> $list_query */
	private function verified_rotation_interaction( string $provider, string $secret_id, array $list_query = array() ): CoreAdminInteractionFacade {
		return $this->interaction_after_outcome( 'save-webhook-profile', $provider, ProviderProfileAdminController::rotation_args( $provider, $secret_id ), list_query: $list_query );
	}

	/**
	 * @param array<string, string> $rotation
	 * @param array<string, string> $get_overrides
	 * @param array<string, string> $list_query
	 */
	private function interaction_after_outcome( string $action, string $provider, array $rotation = array(), array $get_overrides = array(), bool $failure = false, array $list_query = array(), bool $enhanced = false ): CoreAdminInteractionFacade {
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		$GLOBALS['ran_booster_interaction_test_meta']    = array();
		$_GET    = array( 'view' => 'signing-secrets' ) + $list_query;
		$facade  = new CoreAdminInteractionFacade();
		$request = $facade->provider_profile_request( $action, $provider, $rotation );
		if ( $enhanced ) {
			$_SERVER['HTTP_HX_REQUEST']       = 'true';
			$_SERVER['HTTP_HX_TARGET']        = 'ran-booster-provider-profile-region';
			$_POST['ran_booster_interaction'] = array(
				'operation' => 'core:' . $action,
				'target'    => ProviderProfileAdminController::TARGET_KEY,
			);
		}
		$capture = HtmxResponseCapture::capture(
			static fn () => $failure
				? $facade->respond_to_provider_profile_validation_failure( $request, 'Enter the Push-to-Deploy secret.' )
				: $facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' )
		);
		self::assertTrue( $capture->terminated );
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'], $_POST['ran_booster_interaction'] );
		$redirected = $enhanced ? ( $capture->header( 'HX-Redirect' ) ?? '' ) : ( $capture->redirects[0] ?? '' );
		self::assertNotSame( '', $redirected );
		$parsed = wp_parse_url( $redirected );
		parse_str( is_array( $parsed ) ? (string) ( $parsed['query'] ?? '' ) : '', $query );
		$_GET = array_merge( $query, $get_overrides );
		$facade->prepare_pending_feedback();

		return $facade;
	}

	/** @return array{summary: string, items: array<string, ?string>} */
	private function disclosure( DOMXPath $xpath, string $secret_id ): array {
		$row_query = '//tr[.//*[@value="' . $secret_id . '"] or .//a[contains(@href,"' . $secret_id . '")]]';
		$details   = $xpath->query( $row_query . '//details[contains(@class,"ran-booster-webhook-secret-repositories")]' );
		self::assertNotFalse( $details );
		if ( 0 === $details->length ) {
			$inline = $xpath->query( $row_query . '/td[@data-label="Used by"]/*[contains(@class,"ran-booster-usage-list__locator")]' );
			self::assertNotFalse( $inline );
			if ( 0 === $inline->length ) {
				return array(
					'summary' => '',
					'items'   => array(),
				);
			}
			self::assertSame( 1, $inline->length );
			$node = $inline->item( 0 );
			self::assertInstanceOf( DOMElement::class, $node );
			$href = 'a' === strtolower( (string) $xpath->evaluate( 'local-name(.)', $node ) ) ? $node->getAttribute( 'href' ) : null;
			return array(
				'summary' => '',
				'items'   => array( self::xpath_text( $xpath, '.', $node ) => $href ),
			);
		}
		self::assertSame( 1, $details->length );
		$detail = $details->item( 0 );
		self::assertInstanceOf( DOMNode::class, $detail );
		return array(
			'summary' => self::xpath_text( $xpath, './summary', $detail ),
			'items'   => $this->list_items( $xpath, $detail ),
		);
	}

	/** @return array{message: string, items: array<string, ?string>, sections: list<array{message: string, items: array<string, ?string>}>}|null */
	private function rotation_notice( DOMXPath $xpath ): ?array {
		$notices = $xpath->query( '//*[@data-ran-booster-webhook-rotation-notice]' );
		self::assertNotFalse( $notices );
		if ( 0 === $notices->length ) {
			return null;
		}
		self::assertSame( 1, $notices->length );
		$notice = $notices->item( 0 );
		self::assertInstanceOf( DOMNode::class, $notice );
		$content_node = self::xpath_element( $xpath, './/*[@data-ran-booster-ui-notice-content]', $notice );
		$children     = $xpath->query( './*', $content_node );
		self::assertNotFalse( $children );

		/** @var list<array{message: string, items: array<string, ?string>}> $sections */
		$sections = array();
		foreach ( $children as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			$tag = strtolower( (string) $xpath->evaluate( 'local-name(.)', $child ) );
			if ( 'p' === $tag ) {
				$sections[] = array(
					'message' => self::xpath_text( $xpath, '.', $child ),
					'items'   => array(),
				);
			} elseif ( 'ul' === $tag && array() !== $sections ) {
				$last          = array_pop( $sections );
				$last['items'] = $this->list_items( $xpath, $child );
				$sections[]    = $last;
			}
		}
		self::assertNotEmpty( $sections );

		return array(
			'message'  => $sections[0]['message'],
			'items'    => $this->list_items( $xpath, $notice ),
			'sections' => $sections,
		);
	}

	/** @return array<string, ?string> */
	private function list_items( DOMXPath $xpath, DOMNode $context ): array {
		$items = array();
		$query = 'ul' === strtolower( (string) $xpath->evaluate( 'local-name(.)', $context ) ) ? './li' : './/ul/li';
		$list  = $xpath->query( $query, $context );
		foreach ( false === $list ? array() : $list as $item ) {
			self::assertInstanceOf( DOMNode::class, $item );
			$link = $xpath->query( './a', $item );
			$href = false !== $link && $link->item( 0 ) instanceof DOMElement ? $link->item( 0 )->getAttribute( 'href' ) : null;
			$items[ self::xpath_text( $xpath, '.', $item ) ] = $href;
		}
		return $items;
	}

	/**
	 * @param list<array<string, mixed>>                                 $credentials
	 * @param list<array<string, mixed>>                                 $webhooks
	 * @param array<string, mixed>                                       $form_request
	 * @param list<'owner'|'repository'>                                 $scope_codes
	 * @param list<array<string, mixed>>|null                            $readiness_repositories
	 * @param array<string, mixed>|null                                  $provider_repositories
	 * @param (Closure(array<string, mixed>): array<string, mixed>)|null $adjust
	 */
	private function render_fixture_provider( string $view, array $credentials = array(), array $webhooks = array(), array $form_request = array(), array $scope_codes = array( 'owner', 'repository' ), ?array $readiness_repositories = null, ?array $provider_repositories = null, ?Closure $adjust = null, ?CoreAdminInteractionFacade $interaction = null, string $task = 'repositories', string $requested_repository_id = '' ): string {
		$presenter = $this->presenter( $credentials, $webhooks, $scope_codes, $interaction );
		$data      = $presenter->build( 'fixture' ) + array(
			'credential_validation_feedback' => null,
			'provider_view'                  => $view,
			'provider_task'                  => $task,
			'provider_list_state'            => self::default_list_state(),
			'replace_credential'             => is_string( $form_request['id'] ?? null ) ? $form_request['id'] : '',
			'credential_form_request'        => $form_request,
			'requested_repository_id'        => $requested_repository_id,
		);
		if ( null !== $readiness_repositories ) {
			$data['webhook_assistance_readiness'] = self::webhook_readiness_fixture( 'ready', 'https://example.com/wp-json/ran-booster/v1/webhooks/fixture', array(), $readiness_repositories );
		}
		if ( null !== $provider_repositories ) {
			$data['provider_repositories'] = $provider_repositories;
		}
		if ( null !== $adjust ) {
			$data = $adjust( $data );
		}
		$data = $this->provider_view_data( $data );
		$data = array_merge( $data, $presenter->profile_list()->project( $data ) );

		return $this->render_view_data( $data, 'provider.php' );
	}

	/**
	 * @param list<array<string, mixed>> $credentials
	 * @param list<array<string, mixed>> $webhooks
	 * @param list<'owner'|'repository'> $scope_codes
	 */
	private function presenter( array $credentials, array $webhooks, array $scope_codes = array( 'owner', 'repository' ), ?CoreAdminInteractionFacade $interaction = null, bool $with_repositories = false ): ProviderSettingsPresenter {
		$secrets = self::createConfiguredStub(
			SecretsFile::class,
			array(
				'credential_profiles' => $credentials,
				'webhook_profiles'    => $webhooks,
			)
		);
		$plugins = $with_repositories ? self::createConfiguredStub( PluginRepository::class, array( 'all_deployment_plugins' => array() ) ) : null;
		$themes  = $with_repositories ? self::createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array() ) ) : null;

		return new ProviderSettingsPresenter(
			new ProviderRegistry( array( $this->fixture_provider( $scope_codes ) ), new ProviderSecretPolicyCatalog() ),
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			plugins: $plugins,
			themes: $themes,
			interaction: $interaction
		);
	}

	/** @param list<'owner'|'repository'> $scope_codes */
	private function fixture_provider( array $scope_codes = array( 'owner', 'repository' ) ): RepositoryProvider {
		$code     = ProviderCode::parse( 'fixture' );
		$metadata = new ProviderMetadata(
			$code,
			'Fixture',
			'https://fixtures.example.test/',
			'Owner',
			new ProviderAdminMetadata(
				array( new CredentialKindMetadata( 'api-key', 'Fixture API key', 'API key', '', array( new CredentialFieldMetadata( 'tenant', 'Tenant', 'text', true ) ) ) ),
				array_map( static fn ( string $scope ): WebhookScopeMetadata => new WebhookScopeMetadata( $scope, 'Fixture ' . $scope, true, ucfirst( $scope ) ), $scope_codes )
			)
		);
		$policy   = self::createConfiguredStub( ProviderWebhookPolicy::class, array( 'get_provider' => $code ) );

		return new class( $metadata, new ExternalFixtureCredentialPolicy( $code ), $policy ) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier, CredentialValidator, WebhookNormalizer, RepositoryBrowser {
			public function __construct(
				ProviderMetadata $metadata,
				private readonly ProviderCredentialPolicy $credential_policy,
				private readonly ProviderWebhookPolicy $webhook_policy
			) {
				parent::__construct( $metadata );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->credential_policy;
			}

			public function validate_credential( string $credential_id ): CredentialValidationResult {
				unset( $credential_id );
				return CredentialValidationResult::valid();
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->webhook_policy;
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				throw new LogicException( 'Not used in presentation test.' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}
		};
	}

	/** @return array<string, mixed> */
	private static function fixture_credential( string $id, string $label, string $tenant = 'acme', bool $constant = false ): array {
		return self::credential_profile_fixture( $id, $label, 'api-key', $constant, overrides: array( 'configuration' => array( 'tenant' => $tenant ) ) );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function inventory_row( string $target, string $id, array $overrides = array() ): array {
		return array_merge(
			array(
				'target'        => $target,
				'repository_id' => $id,
				'source'        => 'branch',
			),
			$overrides
		);
	}

	/** @return list<array<string, mixed>> */
	private function saved_credentials(): array {
		return array(
			self::fixture_credential( 'saved_cred', 'Saved token' ),
			self::fixture_credential( SecretsFile::CONSTANT_PROFILE, 'Constant token', 'acme-const', true ),
		);
	}

	/** @return list<array<string, mixed>> */
	private function saved_webhooks(): array {
		return array(
			self::webhook_profile_fixture( 'saved_hook', 'Saved secret', 'owner', 'acme' ),
			self::webhook_profile_fixture( 'constant_hook', 'Constant secret', 'owner', 'acme-const', constant: true ),
		);
	}

	/** @return list<array<string, mixed>> */
	private function many_webhooks( int $count ): array {
		return array_map( static fn ( int $i ): array => self::webhook_profile_fixture( 'hook_' . $i, 'Secret ' . $i, 'owner', 'owner' . $i ), range( 1, $count ) );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return Closure(array<string, mixed>): array<string, mixed>
	 */
	private static function adjust_list_state( array $overrides ): Closure {
		return static function ( array $data ) use ( $overrides ): array {
			$data['provider_list_state'] = array_merge( $data['provider_list_state'], $overrides );
			return $data;
		};
	}

	private static function repo_card_url( string $id, string $heading = self::WEBHOOK_HEADING, bool $multisite = false ): string {
		return 'https://example.test/' . ( $multisite ? 'wp-admin/network/admin.php' : 'wp-admin/admin.php' ) . '?page=ran-booster&tab=fixture&panel=repositories&repository=' . $id . '#' . $heading;
	}

	/**
	 * @param list<array<string, mixed>> $credentials
	 * @param list<array<string, mixed>> $webhooks
	 * @param array<string, mixed>       $overrides
	 * @return array<string, mixed>
	 */
	private function project_profile_list( array $credentials, array $webhooks, array $overrides = array(), bool $with_repositories = false ): array {
		$presenter = $this->presenter( $credentials, $webhooks, with_repositories: $with_repositories );
		return $presenter->profile_list()->project(
			$presenter->build( 'fixture' ) + $overrides + array( 'provider_list_state' => self::default_list_state() )
		);
	}

	private static function assert_disabled_button( DOMXPath $xpath, string $label, string $described_by = self::FILE_MODS_NOTICE, int $expected = 1 ): void {
		self::assert_xpath_count( $expected, $xpath, '//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="' . $described_by . '" and normalize-space(.)="' . $label . '"]' );
	}

	private static function assert_manage_webhook_links( DOMXPath $xpath ): void {
		self::assert_xpath_count( 1, $xpath, '//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//a[normalize-space(.)="Manage webhook secrets"]' );
		self::assert_xpath_count( 1, $xpath, '//ul[contains(@class,"ran-booster-push-readiness__list")]//a[normalize-space(.)="Manage webhook secrets"]' );
	}
}
