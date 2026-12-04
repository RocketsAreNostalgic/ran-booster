<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use LogicException;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Dashboard;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use ReflectionClass;

require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

final class ProviderFileModsUnavailableViewTest extends TestCase {

	private const PROVIDER_REASON = 'This site does not allow file changes, so Booster cannot change saved credentials.';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts']
		);

		parent::tearDown();
	}

	public function test_projection_blocks_editor_opening_when_file_mods_are_disabled(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$presenter = $this->presenter( $this->saved_credentials(), array() );
		$base      = $presenter->build( 'fixture' );
		foreach (
			array(
				array(
					'id'   => '',
					'open' => true,
				),
				array(
					'id'   => 'saved_cred',
					'open' => false,
				),
				array(
					'id'    => '',
					'open'  => true,
					'draft' => true,
					'label' => 'Unsaved draft',
				),
			) as $request
		) {
			$projection = $presenter->build_profile_list_projection(
				$base + array(
					'provider_view'           => 'credentials',
					'provider_list_state'     => $this->list_state(),
					'replace_credential'      => $request['id'],
					'credential_form_request' => $request,
				)
			);

			self::assertTrue( $projection['file_mods_disabled'] );
			self::assertFalse( $projection['credential_form']['open'] );
			self::assertFalse( $projection['credential_form']['draft'] );
		}
	}

	public function test_provider_overview_disables_empty_add_controls_and_keeps_read_only_and_public_lookup(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$empty_html  = $this->render_provider( 'overview', array(), array() );
		$empty_xpath = $this->xpath( $empty_html );

		self::assertSame( 1, substr_count( $empty_html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add credential"])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $empty_html );
		self::assertStringNotContainsString( 'ran-booster-credential-editor', $empty_html );
		self::assertStringNotContainsString( 'save-access-profile', $empty_html );
		self::assertStringNotContainsString( 'save-webhook-profile', $empty_html );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="save-public-lookup-profile"]]//button[@type="submit" and not(@disabled)])' ) );

		$populated_html  = $this->render_provider( 'overview', $this->saved_credentials(), $this->saved_webhooks() );
		$populated_xpath = $this->xpath( $populated_html );

		self::assertSame( 1, substr_count( $populated_html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $populated_xpath->evaluate( 'count(//a[normalize-space(.)="Manage credentials"])' ) );
		self::assertSame( 1.0, $populated_xpath->evaluate( 'count(//a[normalize-space(.)="Manage signing secrets"])' ) );
		self::assertSame( 1.0, $populated_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="save-public-lookup-profile"]]//button[@type="submit" and not(@disabled)])' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $populated_html );
	}

	public function test_credentials_view_disables_mutations_while_keeping_validate_and_constant_labels(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$html  = $this->render_provider(
			'credentials',
			$this->saved_credentials(),
			array(),
			array(
				'id'   => 'saved_cred',
				'open' => true,
			)
		);
		$xpath = $this->xpath( $html );

		self::assertSame( 1, substr_count( $html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add credential"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Edit"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Delete"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="validate-access-profile"]]//button[@type="submit" and not(@disabled)])' ) );
		self::assertSame( 1, substr_count( $html, 'Managed by deployment configuration' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $html );
		self::assertStringNotContainsString( 'ran-booster-open-delete-credential-modal', $html );
		self::assertStringNotContainsString( 'ran-booster-credential-editor', $html );
		self::assertStringNotContainsString( 'save-access-profile', $html );
		self::assertStringNotContainsString( 'delete-access-profile', $html );
		self::assertStringContainsString( 'ran-booster-credential-search', $html );
	}

	public function test_signing_secrets_view_disables_mutations_while_keeping_read_only_list_and_constant_labels(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$html  = $this->render_provider( 'signing-secrets', array(), $this->saved_webhooks() );
		$xpath = $this->xpath( $html );

		self::assertSame( 1, substr_count( $html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Edit"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Delete"])' ) );
		self::assertSame( 1, substr_count( $html, 'Managed by deployment configuration' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $html );
		self::assertStringNotContainsString( 'save-webhook-profile', $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="delete-webhook-profile"]])' ) );
		self::assertStringNotContainsString( 'value="delete-webhook-profile"', $html );
		self::assertStringNotContainsString( 'data-confirm=', $html );
		self::assertStringNotContainsString( 'data-credential-modal="webhook"', $html );
		self::assertStringContainsString( 'ran-booster-secret-search', $html );
	}

	public function test_used_by_links_each_covered_branch_repository_to_its_push_to_deploy_card_on_every_visit(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks   = array(
			array(
				'id'         => 'owner_hook',
				'label'      => '<script>alert("label")</script>',
				'scope'      => 'owner',
				'target'     => 'acme',
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			),
			array(
				'id'           => 'beta_hook',
				'label'        => 'Beta secret',
				'scope'        => 'repository',
				'target'       => 'acme/beta',
				'authority_id' => '102',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
			),
		);
		$repository = static fn ( string $name, ?string $id, string $coverage ): array => array(
			'repository'            => $name,
			'repository_id'         => $id,
			'local_secret_coverage' => $coverage,
		);
		$readiness  = array(
			$repository( 'acme/<img src=x onerror=alert(1)>', '101', 'shared' ),
			$repository( 'acme/beta', '102', 'repository' ),
			$repository( 'acme/no-id', null, 'shared' ),
			$repository( 'other/delta', '201', 'none' ),
		);

		// No save result is involved: a later visit renders the same links.
		foreach ( array( 1, 2 ) as $visit ) {
			$html  = $this->render_provider( 'signing-secrets', array(), $webhooks, array(), array( 'owner', 'repository' ), $readiness );
			$xpath = $this->xpath( $html );
			$links = $xpath->query( '//ul[contains(@class,"ran-booster-webhook-secret-repositories")]/li/a' );
			self::assertNotFalse( $links );
			self::assertSame( 2, $links->length, 'visit ' . $visit );
			$hrefs = array();
			$names = array();
			foreach ( $links as $link ) {
				self::assertInstanceOf( \DOMElement::class, $link );
				$hrefs[] = $link->getAttribute( 'href' );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name.
				$names[] = $link->textContent;
			}
			self::assertSame( array( 'acme/<img src=x onerror=alert(1)>', 'acme/beta' ), $names );
			self::assertStringContainsString( 'panel=repositories&repository=101&repository_view=branch#ran-booster-repository-webhook-automation-heading', $hrefs[0] );
			self::assertStringContainsString( 'panel=repositories&repository=102&repository_view=branch#ran-booster-repository-webhook-automation-heading', $hrefs[1] );
			self::assertStringNotContainsString( '<img src=x', $html );
			self::assertStringNotContainsString( '<script>alert("label")', $html );
		}
	}

	public function test_signing_secrets_below_the_default_limit_report_capacity_without_a_rows_control(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html = $this->render_provider( 'signing-secrets', array(), $this->saved_webhooks() );

		self::assertStringContainsString( '<span>1 of 16 secrets</span>', $html, 'The read-only constant secret sits outside the stored limit.' );
		self::assertStringNotContainsString( 'ran-booster-secret-page-size', $html );
		self::assertStringContainsString( 'data-modal="webhook">Add webhook secret</button>', $html );
		self::assertStringNotContainsString( 'ran-booster-webhook-capacity-note', $html );
	}

	public function test_signing_secrets_at_the_limit_disable_add_with_a_described_capacity_note(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html  = $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( 16 ) );
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( '<span>16 of 16 secrets</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-secret-page-size', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="ran-booster-webhook-capacity-note" and contains(., "Limit of 16 signing secrets reached.") and contains(., "shared owner secret")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-webhook-capacity-note" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[not(@disabled) and normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 16.0, $xpath->evaluate( 'count(//button[not(@disabled) and normalize-space(.)="Edit"])' ), 'Saved secrets stay editable at the limit.' );
	}

	public function test_capacity_counts_saved_secrets_whose_scope_the_provider_no_longer_lists(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks   = $this->many_webhooks( 15 );
		$webhooks[] = array(
			'id'         => 'retired_scope_hook',
			'label'      => 'Retired scope secret',
			'scope'      => 'retired-scope',
			'target'     => 'legacy',
			'source'     => 'file',
			'immutable'  => false,
			'configured' => true,
		);

		$html  = $this->render_provider( 'signing-secrets', array(), $webhooks );
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( 'Retired scope secret', $html, 'A secret whose scope the provider no longer lists stays visible.' );
		self::assertStringContainsString( 'Retired-scope (no longer offered) · legacy', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[.//input[@name="ran_booster[id]" and @value="retired_scope_hook"]]//button[normalize-space(.)="Delete"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-id="retired_scope_hook"])' ), 'It cannot be edited into an unsupported scope.' );
		self::assertStringContainsString( '<span>16 of 16 secrets</span>', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@disabled and @aria-describedby="ran-booster-webhook-capacity-note" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[not(@disabled) and normalize-space(.)="Add webhook secret"])' ) );
	}

	public function test_overview_links_to_retired_scope_secrets_instead_of_offering_add(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks = array_map(
			static fn ( array $webhook ): array => array( 'scope' => 'retired-scope' ) + $webhook,
			$this->many_webhooks( 16 )
		);

		$html  = $this->render_provider( 'overview', array(), $webhooks );
		$xpath = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//a[normalize-space(.)="Manage signing secrets"])' ), 'Retired-scope secrets count as rows, so the overview leads to them.' );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[normalize-space(.)="Add webhook secret"])' ) );
		self::assertStringNotContainsString( 'data-modal="webhook"', $html );
	}

	public function test_capacity_note_and_file_mods_notice_both_describe_the_disabled_add_controls(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$both = 'ran-booster-provider-file-mods-notice ran-booster-webhook-capacity-note';

		$secrets = $this->xpath( $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( 16 ) ) );

		self::assertSame( 1.0, $secrets->evaluate( 'count(//p[@id="ran-booster-webhook-capacity-note" and contains(., "Limit of 16 signing secrets reached.")])' ) );
		self::assertSame( 1.0, $secrets->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $secrets->evaluate( 'count(//button[@disabled and @aria-describedby="' . $both . '" and normalize-space(.)="Add webhook secret"])' ) );
	}

	public function test_retired_owner_secrets_above_the_limit_stay_deletable_on_a_repository_only_provider(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		foreach ( array( 17, 16 ) as $count ) {
			$html  = $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( $count ), array(), array( 'repository' ) );
			$xpath = $this->xpath( $html );

			self::assertStringContainsString( '<span>' . $count . ' of 16 secrets</span>', $html );
			self::assertSame( (float) $count, $xpath->evaluate( 'count(//form[.//input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]//button[not(@disabled) and normalize-space(.)="Delete"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//button[normalize-space(.)="Edit"])' ), 'Owner scope is no longer offered, so no secret can be edited into it.' );
			self::assertStringContainsString( 'Owner (no longer offered) · owner1', $html );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@disabled and @aria-describedby="ran-booster-webhook-capacity-note" and normalize-space(.)="Add webhook secret"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//p[@id="ran-booster-webhook-capacity-note" and normalize-space(.)="Limit of 16 signing secrets reached. Remove a secret before adding another."])' ), 'No shared owner advice when owner scope is not offered.' );
		}
	}

	public function test_a_provider_listing_no_scopes_keeps_delete_only_management_while_secrets_remain(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks = $this->many_webhooks( 17 );

		$overview = $this->xpath( $this->render_provider( 'overview', array(), $webhooks, array(), array() ) );
		self::assertSame( 1.0, $overview->evaluate( 'count(//a[normalize-space(.)="Manage signing secrets"])' ) );
		self::assertSame( 0.0, $overview->evaluate( 'count(//button[normalize-space(.)="Add webhook secret"])' ) );

		$html    = $this->render_provider( 'signing-secrets', array(), $webhooks, array(), array() );
		$secrets = $this->xpath( $html );
		self::assertStringContainsString( '<span>17 of 16 secrets</span>', $html );
		self::assertSame( 17.0, $secrets->evaluate( 'count(//form[.//input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]//button[not(@disabled) and normalize-space(.)="Delete"])' ) );
		self::assertSame( 0.0, $secrets->evaluate( 'count(//button[normalize-space(.)="Edit" or normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 0.0, $secrets->evaluate( 'count(//*[@data-modal="webhook" or @id="ran-booster-webhook-capacity-note"])' ), 'Nothing offers a new secret without a scope to save it under.' );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$locked = $this->xpath( $this->render_provider( 'signing-secrets', array(), $webhooks, array(), array() ) );
		self::assertSame( 17.0, $locked->evaluate( 'count(//button[@disabled and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Delete"])' ) );
		self::assertSame( 0.0, $locked->evaluate( 'count(//button[not(@disabled) and normalize-space(.)="Delete"] | //button[normalize-space(.)="Edit" or normalize-space(.)="Add webhook secret"])' ) );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$empty = $this->render_provider( 'overview', array(), array(), array(), array() );
		self::assertStringNotContainsString( 'ran-booster-webhook-secrets-heading', $empty, 'With nothing saved, a provider listing no scopes shows no signing-secret management.' );
		self::assertStringNotContainsString( 'secrets</span>', $this->render_provider( 'signing-secrets', array(), array(), array(), array() ) );
	}

	public function test_overview_and_status_filters_report_refused_deliveries_only_above_the_limit(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$summary = function ( array $webhooks, string $status = '', string $search = '' ): array {
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'credential_profiles' )->willReturn( array() );
			$secrets->method( 'webhook_profiles' )->willReturn( $webhooks );
			$plugins = $this->createStub( \RAN\Storage\PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
			$themes = $this->createStub( \RAN\Storage\ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$presenter = new ProviderSettingsPresenter(
				new ProviderRegistry( array( $this->fixture_provider() ), new ProviderSecretPolicyCatalog() ),
				$secrets,
				new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new InMemoryPublicRepositoryLookupProfileStore(),
				new InMemoryCredentialExpiryObservationStore(),
				plugins: $plugins,
				themes: $themes
			);

			return $presenter->build_profile_list_projection(
				$presenter->build( 'fixture' ) + array(
					'provider_list_state' => array(
						'status' => $status,
						'search' => $search,
					) + $this->list_state(),
				)
			);
		};

		$over = $summary( $this->many_webhooks( 17 ) );
		self::assertSame( 'attention', $over['webhook_summary']['tone'] );
		self::assertSame( 'Needs attention', $over['webhook_summary']['status'] );
		self::assertSame( 'Signed deliveries are refused while more than 16 secrets are saved. Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', $over['webhook_summary']['description'] );
		self::assertSame( 0, $over['ready_webhook_profile_count'] );
		self::assertSame( 0, $summary( $this->many_webhooks( 17 ), 'ready' )['webhook_list']['total'], 'The Ready locally filter agrees with the summary.' );
		$attention = $summary( $this->many_webhooks( 17 ), 'attention' )['webhook_list'];
		self::assertSame( 17, $attention['total'] );
		self::assertSame( array( 'Deliveries refused: over the secret limit' ), array_values( array_unique( array_column( $attention['rows'], 'health_label' ) ) ) );
		self::assertSame( 17, $summary( $this->many_webhooks( 17 ), '', 'Deliveries refused' )['webhook_list']['total'], 'Search matches the displayed health label.' );
		self::assertSame( 0, $summary( $this->many_webhooks( 17 ), '', 'Remote delivery not verified by Core' )['webhook_list']['total'] );
		$card = $this->render_provider( 'overview', array(), $this->many_webhooks( 17 ) );
		self::assertStringContainsString( 'Signed deliveries are refused while more than 16 secrets are saved.', $card );
		self::assertStringNotContainsString( 'can verify signed deliveries', $card );

		$at = $summary( array_merge( $this->many_webhooks( 16 ), array( $this->saved_webhooks()[1] ) ) );
		self::assertSame( 'Ready locally', $at['webhook_summary']['status'], 'At the limit, plus the constant secret outside it, deliveries still verify.' );
		self::assertSame( '17 local secrets can verify signed deliveries. They do not prove a remote webhook exists.', $at['webhook_summary']['description'] );
		self::assertSame( 17, $at['ready_webhook_profile_count'] );
		$at_limit = array_merge( $this->many_webhooks( 16 ), array( $this->saved_webhooks()[1] ) );
		self::assertSame( 17, $summary( $at_limit, 'ready' )['webhook_list']['total'] );
		self::assertSame( 0, $summary( $at_limit, 'attention' )['webhook_list']['total'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_raised_limit_restores_the_rows_control_and_pagination(): void {
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 25 );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html = $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( 21 ) );

		self::assertStringContainsString( '<span>21 of 25 secrets</span>', $html );
		self::assertStringContainsString( '<label for="ran-booster-secret-page-size">Rows</label>', $html );
		self::assertStringContainsString( 'Page 1 of 2', $html );
		self::assertStringContainsString( 'data-modal="webhook">Add webhook secret</button>', $html );
	}

	public function test_dashboard_storage_summary_gates_can_provision_on_file_mods_policy(): void {
		$dashboard = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$dashboard->set_secrets_storage_provisioning_result(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' )
		);

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$blocked = $dashboard->storage_summary();
		self::assertNotNull( $blocked );
		self::assertFalse( $blocked['can_provision'] );
		self::assertTrue( $blocked['file_mods_disabled'] );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$allowed = $dashboard->storage_summary();
		self::assertNotNull( $allowed );
		self::assertTrue( $allowed['can_provision'] );
		self::assertFalse( $allowed['file_mods_disabled'] );
	}

	public function test_repository_status_links_omit_add_secret_when_file_mods_are_disabled(): void {
		$normalizer   = new ProviderRepositoryRowsNormalizer();
		$provider_url = static fn ( array $args = array() ): string => 'https://example.test/wp-admin/admin.php?' . http_build_query(
			array(
				'page' => 'ran-booster',
				'tab'  => 'fixture',
			) + $args
		);
		$repositories = array(
			array(
				'repository_id'       => '101',
				'target'              => 'acme/uncovered',
				'repository_url'      => 'https://fixtures.example.test/acme/uncovered',
				'source'              => 'branch',
				'package_references'  => array( 'uncovered/uncovered.php' ),
				'deployment_policies' => array(
					'automatic' => 0,
					'manual'    => 1,
					'disabled'  => 0,
				),
			),
			array(
				'repository_id'       => '102',
				'target'              => 'acme/covered',
				'repository_url'      => 'https://fixtures.example.test/acme/covered',
				'source'              => 'branch',
				'package_references'  => array( 'covered/covered.php' ),
				'deployment_policies' => array(
					'automatic' => 0,
					'manual'    => 1,
					'disabled'  => 0,
				),
			),
		);
		$readiness    = array(
			'by_id'         => array(
				'101' => array(
					'repository_id'         => '101',
					'local_secret_coverage' => 'none',
					'reason_codes'          => array(),
				),
				'102' => array(
					'repository_id'         => '102',
					'local_secret_coverage' => 'repository',
					'reason_codes'          => array(),
				),
			),
			'by_repository' => array(),
		);
		$view_urls    = array(
			'status'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101&repository_view=status',
			'branch'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101&repository_view=branch',
			'releases' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101&repository_view=releases',
		);

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$blocked_model = $normalizer->project(
			$repositories,
			'fixture',
			'Fixture',
			'Fixture webhooks',
			'Owner secret',
			'https://example.test/wp-json/ran-booster/v1/webhooks/fixture',
			true,
			$readiness,
			null,
			'101',
			$provider_url,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories'
		);
		$blocked_rows  = array_values( $blocked_model['rows'] );
		self::assertSame( array(), $blocked_rows[0]['status_links'] );
		self::assertCount( 1, $blocked_rows[1]['status_links'] );
		self::assertSame( 'Review repository secret', $blocked_rows[1]['status_links'][0]['label'] );

		ob_start();
		( new RepositoryDetailRenderer() )->render(
			$blocked_rows[0],
			'Fixture',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=activity',
			true,
			'',
			'status',
			$view_urls,
			$view_urls,
			null,
			null
		);
		$blocked_detail = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Add repository secret', $blocked_detail );
		self::assertStringNotContainsString( 'add_webhook_secret=1', $blocked_detail );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$allowed_model = $normalizer->project(
			$repositories,
			'fixture',
			'Fixture',
			'Fixture webhooks',
			'Owner secret',
			'https://example.test/wp-json/ran-booster/v1/webhooks/fixture',
			true,
			$readiness,
			null,
			'101',
			$provider_url,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories'
		);
		$allowed_rows  = array_values( $allowed_model['rows'] );
		self::assertCount( 1, $allowed_rows[0]['status_links'] );
		self::assertSame( 'Add repository secret', $allowed_rows[0]['status_links'][0]['label'] );
	}

	/**
	 * @param list<array<string, mixed>> $credentials
	 * @param list<array<string, mixed>> $webhooks
	 * @param array<string, mixed> $form_request
	 * @param list<'owner'|'repository'> $scope_codes
	 * @param list<array<string, mixed>>|null $readiness_repositories Webhook readiness repositories, when the test supplies them.
	 */
	private function render_provider( string $view, array $credentials, array $webhooks, array $form_request = array(), array $scope_codes = array( 'owner', 'repository' ), ?array $readiness_repositories = null ): string {
		$presenter = $this->presenter( $credentials, $webhooks, $scope_codes );
		$data      = $presenter->build( 'fixture' );
		if ( null !== $readiness_repositories ) {
			$data['webhook_assistance_readiness'] = array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
					'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/fixture',
				),
				'repositories' => $readiness_repositories,
			);
		}
		$data += array(
			'credential_validation_feedback'     => null,
			'provider_view'                      => $view,
			'provider_task'                      => 'status',
			'repository_view'                    => 'status',
			'provider_list_state'                => $this->list_state(),
			'replace_credential'                 => is_string( $form_request['id'] ?? null ) ? $form_request['id'] : '',
			'credential_form_request'            => $form_request,
			'requested_repository_id'            => '',
			'webhook_management'                 => null,
			'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
			'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
			'repository_detail_renderer'         => new RepositoryDetailRenderer(),
			'repository_table_renderer'          => new RepositoryTableRenderer(),
		);
		$data  = array_merge( $data, ( new ProviderRepositoryRowsNormalizer() )->project_page( $data, null ) );
		$data  = array_merge( $data, $presenter->build_profile_list_projection( $data ) );

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed presenter projection to its production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param list<array<string, mixed>> $credentials
	 * @param list<array<string, mixed>> $webhooks
	 * @param list<'owner'|'repository'> $scope_codes
	 */
	private function presenter( array $credentials, array $webhooks, array $scope_codes = array( 'owner', 'repository' ) ): ProviderSettingsPresenter {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( $credentials );
		$secrets->method( 'webhook_profiles' )->willReturn( $webhooks );

		$policies = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array( $this->fixture_provider( $scope_codes ) ), $policies );

		return new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		);
	}

	/** @param list<'owner'|'repository'> $scope_codes */
	private function fixture_provider( array $scope_codes = array( 'owner', 'repository' ) ): RepositoryProvider {
		$code              = ProviderCode::parse( 'fixture' );
		$credential_policy = new ExternalFixtureCredentialPolicy( $code );
		$webhook_policy    = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturn( $code );
		$diagnostics = $this->createStub( ProviderDiagnostics::class );

		return new class( $code, $credential_policy, $webhook_policy, $diagnostics, $scope_codes ) implements RepositoryProvider, ProviderCredentialPolicySupplier, CredentialValidator, WebhookNormalizer, CredentialedPublicRepositoryBrowser {
			public function __construct(
				private ProviderCode $code,
				private ProviderCredentialPolicy $credential_policy,
				private ProviderWebhookPolicy $webhook_policy,
				private ProviderDiagnostics $diagnostics,
				/** @var list<'owner'|'repository'> */
				private array $scope_codes
			) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					$this->code,
					'Fixture',
					'https://fixtures.example.test/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								'api-key',
								'Fixture API key',
								'API key',
								'',
								array( new CredentialFieldMetadata( 'tenant', 'Tenant', 'text', true ) )
							),
						),
						array_map(
							static fn ( string $code ): WebhookScopeMetadata => new WebhookScopeMetadata( $code, 'Fixture ' . $code, true, ucfirst( $code ) ),
							$this->scope_codes
						)
					)
				);
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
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

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}
		};
	}

	/** @return list<array<string, mixed>> */
	private function saved_credentials(): array {
		return array(
			array(
				'id'            => 'saved_cred',
				'label'         => 'Saved token',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'acme' ),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
			),
			array(
				'id'            => SecretsFile::CONSTANT_PROFILE,
				'label'         => 'Constant token',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'acme-const' ),
				'source'        => 'constant',
				'immutable'     => true,
				'configured'    => true,
			),
		);
	}

	/** @return list<array<string, mixed>> */
	private function saved_webhooks(): array {
		return array(
			array(
				'id'         => 'saved_hook',
				'label'      => 'Saved secret',
				'scope'      => 'owner',
				'target'     => 'acme',
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			),
			array(
				'id'         => 'constant_hook',
				'label'      => 'Constant secret',
				'scope'      => 'owner',
				'target'     => 'acme-const',
				'source'     => 'constant',
				'immutable'  => true,
				'configured' => true,
			),
		);
	}

	/** @return list<array<string, mixed>> */
	private function many_webhooks( int $count ): array {
		$webhooks = array();
		foreach ( range( 1, $count ) as $index ) {
			$webhooks[] = array(
				'id'         => 'hook_' . $index,
				'label'      => 'Secret ' . $index,
				'scope'      => 'owner',
				'target'     => 'owner' . $index,
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			);
		}

		return $webhooks;
	}

	/** @return array<string, mixed> */
	private function list_state(): array {
		return array(
			'search'   => '',
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => 20,
			'paged'    => 1,
		);
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return new DOMXPath( $document );
	}
}
