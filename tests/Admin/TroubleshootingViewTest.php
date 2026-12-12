<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentAttempt;

require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionNormalizer.php';
require_once dirname( __DIR__, 2 ) . '/RAN/Admin/ProviderRepositoryRowsNormalizer.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for Troubleshooting and Activity server-rendered admin views. */
final class TroubleshootingViewTest extends TestCase {

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_legacy_file_constant_takes_precedence_even_with_nonstring_value(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/configured' );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', false );
		$dashboard = ( new \ReflectionClass( \RAN\Dashboard::class ) )->newInstanceWithoutConstructor();
		$details   = $dashboard->storage_installation_projection()['details'] ?? array();
		self::assertSame( array( 'configuration' => 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' ), $details );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_storage_projection_reads_private_configuration_only_for_both_capabilities(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/configured' );
		$provisioner = new class() extends \RAN\Secrets\SecretsStorageProvisioner {
			public int $reads = 0;
			public function configuration_facts(): array {
				++$this->reads;
				return array(
					'path'   => '/private/configured/secrets.json',
					'source' => 'manual',
				);
			}
		};
		$dashboard   = ( new \ReflectionClass( \RAN\Dashboard::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( \RAN\Dashboard::class, 'secrets_storage' ) )->setValue( $dashboard, $provisioner );
		foreach ( array( 'manage_options', 'activate_plugins' ) as $denied ) {
			$GLOBALS['ran_booster_test_capabilities'] = array( $denied => false );
			self::assertArrayNotHasKey( 'details', $dashboard->storage_installation_projection() );
		}
		self::assertSame( 0, $provisioner->reads );
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$details                                  = $dashboard->storage_installation_projection()['details'] ?? array();
		self::assertSame( '/private/configured', $details['configured_location'] );
		self::assertSame( '/private/configured/secrets.json', $details['storage_file'] );
		self::assertSame( 'manual', $details['path_source'] );
		self::assertSame( 1, $provisioner->reads );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_journal_outcomes_translate_when_rendered(): void {
		foreach ( array(
			'diagnostics.partial'                   => 'Diagnostics returned a partial report.',
			'diagnostics.passed'                    => 'Diagnostics passed.',
			'diagnostics.failed'                    => 'Diagnostics reported failures.',
			'diagnostics.warning'                   => 'Diagnostics reported warnings.',
			'diagnostics.not_configured'            => 'Diagnostics found missing configuration.',
			'webhook.operation_succeeded'           => 'Webhook operation completed.',
			'webhook.operation_failed'              => 'Webhook operation failed.',
			'webhook.remote_unconfirmed'            => 'The remote webhook outcome is unconfirmed.',
			'webhook.local_persistence_conflict'    => 'Remote webhook work completed; local persistence is unconfirmed.',
			'webhook.local_persistence_unconfirmed' => 'Remote webhook work completed; local persistence is unconfirmed.',
		) as $reason => $source ) {
			self::assertSame( $source, \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', $reason ) );
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source ] = 'Résultat traduit';
			self::assertSame( 'Résultat traduit', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', $reason ) );
			unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source ] );
		}
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function provider_view_data( array $data ): array {
		$presenter                     = ( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		$data['provider_list_state'] ??= array(
			'search'   => '',
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'orderby'  => 'name',
			'order'    => 'asc',
			'paged'    => 1,
			'per_page' => 20,
		);

		return array_merge(
			$data,
			$presenter->build_profile_list_projection( $data ),
			( new ProviderRepositoryRowsNormalizer() )->project_page( $data ),
			array(
				'webhook_management'                 => null,
				'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
				'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
				'repository_detail_renderer'         => new RepositoryDetailRenderer(),
				'repository_table_renderer'          => new RepositoryTableRenderer(),
			)
		);
	}

	public function test_credential_search_matches_the_full_kind_name_behind_the_short_label(): void {
		foreach ( array(
			'personal access token' => 1,
			'classic pat'           => 1,
			'unrelated'             => 0,
		) as $search => $expected ) {
			$data = $this->provider_view_data(
				array(
					'provider'            => array(
						'code'             => 'gh',
						'label'            => 'GitHub',
						'credential_kinds' => array(
							array(
								'code'        => 'pat',
								'label'       => 'Personal access token (classic)',
								'short_label' => 'Classic PAT',
								'fields'      => array(),
							),
						),
					),
					'provider_view'       => 'credentials',
					'credential_profiles' => array(
						array(
							'id'         => 'deploy',
							'label'      => 'Deploy',
							'kind'       => 'pat',
							'configured' => true,
						),
					),
					'provider_list_state' => array(
						'search'   => $search,
						'kind'     => '',
						'scope'    => '',
						'status'   => '',
						'orderby'  => 'name',
						'order'    => 'asc',
						'paged'    => 1,
						'per_page' => 20,
					),
				)
			);
			self::assertIsArray( $data['credential_list'] );
			self::assertSame( $expected, $data['credential_list']['total'], $search );
			if ( 1 === $expected ) {
				self::assertSame( 'Classic PAT', $data['credential_list']['rows'][0]['kind_label'] ?? null );
			}
		}
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_view_filters']      = array();
		$GLOBALS['ran_booster_admin_view_actions']      = array();
		$GLOBALS['ran_booster_admin_test_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_admin_view_filters'],
			$GLOBALS['ran_booster_admin_view_actions']
		);
	}

	public function test_omits_redundant_page_label_without_changing_the_active_panel(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Diagnostics'] = 'Diagnostic traduit';
		$troubleshooting_panel = 'diagnostics';
		$troubleshooting       = array( 'providers' => array() );
		$debug_capture         = array(
			'state'    => 'inactive',
			'filename' => 'ran-booster-debug.php',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( '>Diagnostic traduit</p>', $html );
		self::assertStringContainsString( 'panel=diagnostics" aria-current="page"', $html );
	}

	/** @return array<string, array{string, bool}> */
	public static function logging_states_and_footer_bands(): array {
		return array(
			'inactive'    => array( 'inactive', true ),
			'active'      => array( 'active', true ),
			'retained'    => array( 'retained', true ),
			'unavailable' => array( 'unavailable', false ),
			'malformed'   => array( 'malformed', false ),
		);
	}

	#[DataProvider( 'logging_states_and_footer_bands' )]
	public function test_logging_card_is_footed_only_when_the_capture_band_renders( string $state, bool $has_band ): void {
		$troubleshooting_panel = 'logging';
		$troubleshooting       = array( 'providers' => array() );
		$debug_capture         = array(
			'state'           => $state,
			'filename'        => 'ran-booster-debug.php',
			'content'         => "[ran-booster] event one\n[ran-booster] event two",
			'capture_until'   => '2026-11-11 15:00 UTC',
			'delete_after'    => '2026-11-12 15:00 UTC',
			'configured_path' => '/var/www/wp-content/ran-booster-debug.php',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath  = new \DOMXPath( $document );
		$footed = 'contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content--footed ")';

		self::assertSame( $has_band ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[' . $footed . '])' ) );
		self::assertSame( $has_band ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[' . $footed . ']//section[@id="ran-booster-debug-capture-region"]/div[contains(@class,"ran-booster-debug-capture__panel")]/div[last()][contains(concat(" ", normalize-space(@class), " "), " ran-booster-card-footer ")])' ) );
		self::assertSame( $has_band ? 0.0 : 1.0, $xpath->evaluate( 'count(//div[contains(@class,"ran-booster-card__content") and not(' . $footed . ')]//section[@id="ran-booster-debug-capture-region"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@hidden and (@role="alert" or @role="status")])' ) );
	}

	public function test_installation_details_escape_local_claims_without_provider_actions(): void {
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
			'providers'            => array(),
			'components'           => array(
				array(
					'Name'           => 'GitHub',
					'Provider'       => 'gh',
					'Implementation' => '<component-implementation>',
				),
			),
			'installation_details' => array(
				'Core updates' => array(
					'Marker commit' => '<commit>',
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'id="ran-booster-github-provider-diagnostics"', $html );
		self::assertStringNotContainsString( 'GitHub provider details', $html );
		self::assertStringNotContainsString( 'GitHub replacement plugins detected', $html );
		self::assertStringNotContainsString( 'Needs attention', $html );
		self::assertStringNotContainsString( 'These are local configuration details.', $html );
		self::assertStringContainsString( 'Run protected checks, temporarily capture Booster events, or review recent update activity.', $html );
		self::assertStringNotContainsString( 'Use Diagnostics to check repository access.', $html );
		self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">GitHub</span>', $html );
		foreach ( array( '<commit>', '<component-implementation>' ) as $claim ) {
			self::assertStringNotContainsString( $claim, $html );
			self::assertStringContainsString( htmlspecialchars( $claim, ENT_QUOTES ), $html );
		}
		self::assertStringNotContainsString( 'Manage GitHub provider', $html );
		self::assertStringNotContainsString( 'value="adopt-github"', $html );
		self::assertStringNotContainsString( 'value="recover-github-native"', $html );
		self::assertStringNotContainsString( 'Recover management without changing installed files:', $html );

		$document        = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		try {
			$document->loadHTML( $html );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-github-provider-diagnostics" and contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__installation-entry ") and ancestor::*[@data-ran-booster-card="troubleshooting"]])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-github-provider-diagnostics" and self::div and @data-ran-booster-ui-disclosure="installation-section" and @data-ran-booster-ui-disclosure-density="prominent"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open)]/summary[not(@aria-label) and .//span[contains(@class, "ran-booster-troubleshooting__entry-title") and normalize-space(.)="GitHub"]]/following-sibling::div[@data-ran-booster-ui-disclosure-content])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-github-provider-diagnostics"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-github-provider-diagnostics"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open)]//code[text()="<component-implementation>"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-github-provider-diagnostics"]/details[@data-ran-booster-ui-disclosure-fallback]//div[dt="Implementation fingerprint"]/dd/code[text()="<component-implementation>"])' ) );
		$rows = $xpath->query( '//dl[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__fields-list ")]/div' );
		self::assertInstanceOf( \DOMNodeList::class, $rows );
		self::assertGreaterThan( 0, $rows->length );
		foreach ( $rows as $row ) {
			self::assertInstanceOf( \DOMElement::class, $row );
			self::assertSame( 1.0, $xpath->evaluate( 'count(./dt)', $row ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(./dd/code)', $row ) );
		}
	}

	public function test_component_card_labels_use_displayed_names(): void {
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
			'providers'  => array(),
			'components' => array(
				array(
					'Name'           => 'GitHub',
					'Provider'       => 'gh',
					'Implementation' => 'fingerprint',
				),
				array(
					'Name' => 'Extension "<unsafe>"',
					'Fact' => 'value',
				),
				array( 'Fact' => 'value' ),
			),
		);
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Technical details: %s'] = 'Détails techniques : %s';
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Technical details']     = 'Détails techniques';
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Unknown']               = 'Inconnu';
		try {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$html = (string) ob_get_clean();
		} finally {
			unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Technical details: %s'], $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Technical details'], $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Unknown'] );
		}

		self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">GitHub</span>', $html );
		self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Extension &quot;&lt;unsafe&gt;&quot;</span>', $html );
		self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Inconnu</span>', $html );
		self::assertStringContainsString( '<span class="ran-booster-troubleshooting__entry-title">Extension &quot;&lt;unsafe&gt;&quot;', $html );
		self::assertStringContainsString( '<span class="ran-booster-troubleshooting__entry-title">Inconnu', $html );
		self::assertStringNotContainsString( 'Détails techniques', $html );
		self::assertStringContainsString( 'id="ran-booster-github-provider-diagnostics" class="ran-booster-troubleshooting__installation-entry" data-ran-booster-ui-disclosure="installation-section"', $html );
		self::assertStringContainsString( '<code>fingerprint</code>', $html );
	}

	public function test_installation_entries_use_h4_titles_without_a_provider_warning_row(): void {
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
			'providers'  => array(),
			'components' => array(
				array(
					'Name'           => 'GitHub',
					'Provider'       => 'gh',
					'Admission'      => 'Admitted',
					'Implementation' => 'runtime-fingerprint',
				),
				array(
					'Name'      => 'Bitbucket Cloud',
					'Provider'  => 'bb',
					'Active'    => 'Yes',
					'Installed' => 'Yes',
					'Version'   => '2.0',
					'Fact'      => 'value',
				),
				array(
					'Name'      => 'Migrator',
					'Active'    => 'No',
					'Installed' => 'Yes',
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath   = new \DOMXPath( $document );
		$class   = static fn( string $name ): string => 'contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__' . $name . ' ")';
		$summary = '//div[@id="ran-booster-github-provider-diagnostics"]/details/summary';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary . '/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge and normalize-space(.)="Active"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary . '//span[' . $class( 'entry-description' ) . ' and normalize-space(.)="Included with Booster"])' ) );
		// An entry with nothing to expand is a real h4.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[' . $class( 'installation-entry--static' ) . ']/div[' . $class( 'entry-header' ) . ']/div[' . $class( 'entry-row' ) . ']/div[' . $class( 'entry-heading' ) . ']/h4[' . $class( 'entry-title' ) . ' and normalize-space(.)="Migrator"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//h4//h4 | //summary//h4 | //*[@role="heading"])' ) );
		// The ruled section headings stay real h3 elements.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h3[@id="ran-booster-installation-heading" and contains(concat(" ", normalize-space(@class), " "), " ran-booster-section__title--ruled ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h3[@id="ran-booster-components-heading" and contains(concat(" ", normalize-space(@class), " "), " ran-booster-section__title--ruled ")])' ) );
	}

	public function test_component_details_only_render_when_they_have_facts(): void {
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
			'providers'  => array(),
			'components' => array(
				array(
					'Name'      => 'Migrator',
					'Installed' => 'Yes',
					'Active'    => 'No',
					'Version'   => '1.0',
				),
				array(),
				array(
					'Name'         => 'Empty capabilities',
					'Capabilities' => '',
				),
				array(
					'Name'         => 'Invalid capabilities',
					'Capabilities' => array(),
				),
				array(
					'Name'         => 'Facts',
					'Zero'         => '0',
					'Numeric zero' => 0,
					'Unknown'      => 'Unknown',
					'Unavailable'  => 'Unavailable',
				),
				array(
					'Name'         => 'Capabilities only',
					'Capabilities' => 'RepositoryBrowser',
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html            = (string) ob_get_clean();
		$document        = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		try {
			$document->loadHTML( $html );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}
		$xpath = new \DOMXPath( $document );
		$entry = static fn( string $name ): string => '//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__installation-entry ") and .//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__entry-title ") and starts-with(normalize-space(.), "' . $name . '")]]';
		foreach ( array( 'Migrator', 'Unknown', 'Empty capabilities', 'Invalid capabilities' ) as $name ) {
			$card = $entry( $name );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $card . ')' ), $name );
			// An entry with nothing to expand keeps the card header without the disclosure.
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $card . '[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__installation-entry--static ") and not(@data-ran-booster-ui-disclosure)])' ), $name );
			self::assertSame( 0.0, $xpath->evaluate( 'count(' . $card . '//details | ' . $card . '//*[@data-ran-booster-ui-disclosure] | ' . $card . '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-disclosure__body ")])' ), $name );
		}
		$migrator = $entry( 'Migrator' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $migrator . '[ancestor::*[@data-ran-booster-card="troubleshooting"]])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $migrator . '//*[contains(@class, "ran-booster-troubleshooting__entry-title")]/code[text()="1.0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $migrator . '//span[contains(@class, "ran-booster-troubleshooting__entry-meta")]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent and text()="Inactive" and not(*)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $migrator . '//span[contains(@class, "ran-booster-troubleshooting__entry-description") and text()="Installed extension"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(' . $entry( 'Facts' ) . '//dd/code[text()="0"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//div[@data-ran-booster-ui-disclosure="installation-section" and @data-ran-booster-ui-disclosure-density="prominent"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open)]/div[@data-ran-booster-ui-disclosure-content])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//details[not(@open)])' ) );
		foreach ( array( '0', 'Unknown', 'Unavailable', 'RepositoryBrowser' ) as $value ) {
			self::assertStringContainsString( '<code>' . $value . '</code>', $html );
		}
		self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Capabilities only</span>', $html );
		self::assertStringContainsString( 'Implemented capabilities', $html );
	}

	public function test_installation_names_each_provider_source(): void {
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
			'components' => array(
				array(
					'Name'           => 'GitHub',
					'Provider'       => 'gh',
					'Admission'      => 'Admitted',
					'Implementation' => 'runtime-fingerprint',
					'Capabilities'   => 'CredentialValidator, RepositoryBrowser',
				),
				array(
					'Name'      => 'Bitbucket Cloud',
					'Provider'  => 'bb',
					'Active'    => 'Yes',
					'Installed' => 'Yes',
					'Version'   => '2.0',
				),
				array(
					'Name'      => 'Migration add-on',
					'Active'    => 'No',
					'Installed' => 'Yes',
					'Version'   => '1.0',
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Included with Booster', $html );
		self::assertStringNotContainsString( 'Provider source unknown', $html );
		self::assertStringNotContainsString( 'replacement plugins', $html );
		self::assertStringContainsString( 'Implementation fingerprint', $html );
		self::assertStringContainsString( '<code>CredentialValidator</code>, <code>RepositoryBrowser</code>', $html );
		self::assertStringContainsString( 'Provider extension: Bitbucket Cloud', $html );
		self::assertStringContainsString( 'Installed extension', $html );
		$version_separator = ' <span class="ran-booster-troubleshooting__version-separator" aria-hidden="true">•</span> ';
		self::assertStringContainsString( '<span class="ran-booster-troubleshooting__entry-title">Bitbucket Cloud' . $version_separator . '<code class="ran-booster-troubleshooting__version">2.0</code></span>', $html );
		self::assertStringContainsString( '<h4 class="ran-booster-troubleshooting__entry-title">Migration add-on' . $version_separator . '<code class="ran-booster-troubleshooting__version">1.0</code></h4>', $html );
		self::assertStringNotContainsString( 'Provided by', $html );
		self::assertStringContainsString( '>Inactive</span>', $html );
		self::assertMatchesRegularExpression( '/>\s*Status unavailable\s*<\/span>/', $html );

		$troubleshooting['components'][1]['Name'] = '<Custom integration>';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Provider extension: &lt;Custom integration&gt;', $html );
		self::assertStringNotContainsString( '<Custom integration>', $html );
		self::assertStringNotContainsString( 'Rockets Are Nostalgic', $html );
	}

	public function test_installation_describes_github_by_its_supplier(): void {
		$troubleshooting_panel = 'installation';
		$render                = static function ( array $component, string $supplier ) use ( $troubleshooting_panel ): \DOMXPath {
			$troubleshooting = array(
				'components'      => array( $component ),
				'github_supplier' => $supplier,
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( '<alpha>', $html );
			$document = new \DOMDocument();
			$document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
			return new \DOMXPath( $document );
		};
		$entry                 = '//*[@id="ran-booster-github-provider-diagnostics"]';

		$xpath = $render(
			array(
				'Name'         => 'GitHub',
				'Provider'     => 'gh',
				'Admission'    => 'Not admitted',
				'Selection'    => 'Not applicable',
				'Availability' => 'Unavailable',
				'Supplier'     => 'Add-on failed to load',
			),
			'GitHub is unavailable because <alpha> could not load.'
		);
		self::assertSame( 'GitHub is unavailable because <alpha> could not load.', $xpath->evaluate( 'string(' . $entry . '//span[contains(@class, "ran-booster-troubleshooting__entry-description")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $entry . '//span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none" and text()="Unavailable"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $entry . '//dt[text()="Supplier"])' ) );

		$xpath = $render(
			array(
				'Name'           => 'GitHub',
				'Provider'       => 'gh',
				'Admission'      => 'Admitted',
				'Implementation' => 'runtime-fingerprint',
				'Supplier'       => 'Add-on',
			),
			'GitHub is provided by <alpha>.'
		);
		self::assertSame( 'GitHub is provided by <alpha>.', $xpath->evaluate( 'string(' . $entry . '//span[contains(@class, "ran-booster-troubleshooting__entry-description")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $entry . '//span[@data-ran-booster-badge and @data-ran-booster-badge-intent="stable" and text()="Active"])' ) );
	}

	public function test_installation_sections_are_expandable_cards_with_header_summary_and_badge(): void {
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
			'environment'          => array(
				'WordPress' => '7.1',
				'PHP'       => '8.4',
				'Database'  => '<database>',
			),
			'storage'              => array(),
			'components'           => array(
				array(
					'Name'      => 'Migrator',
					'Installed' => 'Yes',
					'Active'    => 'No',
					'Version'   => '1.0',
				),
			),
			'installation_details' => array( 'Core updates' => array( 'Updater code' => '<update>' ) ),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$entry = ' contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__installation-entry ")';
		$class = static fn( string $name ): string => 'contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__' . $name . ' ")';
		// Environment, storage and Core updates are expandable; the Migrator has nothing to expand.
		self::assertSame( 3.0, $xpath->evaluate( 'count(//section[@id="ran-booster-installation-details"]/div[' . $entry . '])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]/div[' . $entry . '])' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//section[@id="ran-booster-installation-details"]/div[' . $entry . ' and @data-ran-booster-ui-disclosure="installation-section" and @data-ran-booster-ui-disclosure-density="prominent"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open)]/div[@data-ran-booster-ui-disclosure-content])' ) );
		foreach ( array( 'Environment', 'Secure credential storage', 'Core updates' ) as $title ) {
			$summary = '//div[' . $entry . ']/details/summary[not(@aria-label) and .//span[' . $class( 'entry-title' ) . ' and normalize-space(.)="' . $title . '"]]';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary . '/span[@data-ran-booster-ui-disclosure-heading]/span[' . $class( 'entry-description' ) . '])' ), $title );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary . '/following-sibling::div[@data-ran-booster-ui-disclosure-content])' ), $title );
		}
		// The header summaries keep the existing sentences and code formatting.
		$summary_for = static fn( string $title ): string => '//summary[not(@aria-label) and .//span[' . $class( 'entry-title' ) . ' and normalize-space(.)="' . $title . '"]]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Environment' ) . '//span[' . $class( 'entry-description' ) . ']/code[text()="7.1"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Environment' ) . '//span[' . $class( 'entry-description' ) . ']/code[text()="8.4"])' ) );
		// Badges sit in the header meta slot, and the body holds the details and the settings link.
		foreach ( array( 'Secure credential storage', 'Core updates' ) as $title ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( $title ) . '/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge])' ), $title );
		}
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Environment' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="Database"]/following-sibling::dd/code[text()="<database>"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Secure credential storage' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//p[text()="Storage details are unavailable for this request."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Secure credential storage' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//a[contains(@href, "ran-booster-settings#ran-booster-storage") and text()="Open secure credential storage settings"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Core updates' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="Updater code"]/following-sibling::dd/code[text()="<update>"])' ) );
		// No nested Card, no compact installation disclosures and no removed disclosure labels remain.
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-troubleshooting__installation-card")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//section[@id="ran-booster-installation-details"]//*[@data-ran-booster-ui-disclosure="installation-component" or @data-ran-booster-ui-disclosure-density="compact"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//section[@id="ran-booster-installation-details"]//*[contains(@class, "ran-booster-panel") or contains(@class, "ran-booster-page-shell")])' ) );
		foreach ( array( 'Environment details', 'Technical details' ) as $removed ) {
			self::assertStringNotContainsString( $removed, $html );
		}
		self::assertStringNotContainsString( 'aria-label="Storage details"', $html );
		self::assertStringNotContainsString( '>Storage details</summary>', $html );
		self::assertStringContainsString( '&lt;database&gt;', $html );
		// The Providers and extensions heading follows the Core updates card and the footnote follows the cards.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@id="ran-booster-installation-details"]/following-sibling::section[@aria-labelledby="ran-booster-components-heading"]/h3[@id="ran-booster-components-heading"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]/p)' ) );
		$troubleshooting['environment'] = array( 'WordPress' => '7.1' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$summary_only = (string) ob_get_clean();
		$document     = new \DOMDocument();
		$document->loadHTML( $summary_only, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[' . $entry . ' and ' . $class( 'installation-entry--static' ) . ']//h4[' . $class( 'entry-title' ) . ' and text()="Environment"])' ) );
	}

	public function test_installation_is_default_and_renders_ordered_escaped_facts(): void {
		$troubleshooting = array(
			'environment' => array(
				'WordPress' => '<wordpress>',
				'PHP'       => '<runtime>',
				'Database'  => '<database>',
			),
			'storage'     => array(
				'state'   => 'actionable',
				'message' => '<storage>',
				'url'     => 'https://example.test/settings',
				'details' => array(
					'configuration'       => '<constant>',
					'configured_location' => '<location>',
					'storage_file'        => '<file>',
					'path_source'         => 'manual',
				),
			),
			'components'  => array( array( 'Name' => '<component>' ) ),
		);
		foreach ( array( null ) as $troubleshooting_panel ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'panel=installation" aria-current="page"', $html );
			self::assertStringNotContainsString( 'value="run-troubleshooting"', $html );
			foreach ( array( '<wordpress>', '<runtime>', '<database>', '<storage>', '<constant>', '<location>', '<file>', '<component>' ) as $value ) {
				self::assertStringNotContainsString( $value, $html );
				self::assertStringContainsString( htmlspecialchars( $value, ENT_QUOTES ), $html );
			}
			self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage"', $html );
			self::assertStringContainsString( '<code class="ran-booster-onboarding__storage-inline">&lt;constant&gt;</code>', $html );
			self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Secure credential storage</span>', $html );
			self::assertStringContainsString( '>Open secure credential storage settings</a>', $html );
			self::assertStringNotContainsString( '<form', $html );
			self::assertStringContainsString( '<dt>Storage directory</dt>', $html );
			self::assertStringContainsString( '<dt>Storage file</dt>', $html );
			self::assertStringContainsString( '<code class="ran-booster-onboarding__storage-inline">Configured path</code>', $html );
			self::assertStringNotContainsString( 'Custom wp-config.php path', $html );
			self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Environment</span>', $html );
			self::assertStringContainsString( '<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback>' . "\n" . '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Environment</span>', $html );
			self::assertStringNotContainsString( 'data-ran-booster-ui-disclosure-fallback open>', $html );
			$labels    = array( 'entry-title">Environment</', 'entry-title">Secure credential storage</', 'entry-title">Core updates</', '>Providers and extensions</h3>' );
			$positions = array_map( static fn ( $label ) => strpos( $html, $label ), $labels );
			foreach ( $positions as $position ) {
				self::assertIsInt( $position ); }
			self::assertSame( $positions, array_values( array_unique( $positions ) ) );
			$sorted = $positions;
			sort( $sorted );
			self::assertSame( $sorted, $positions );
		}
		$troubleshooting['storage']['state'] = 'unknown';
		unset( $troubleshooting['storage']['details'] );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'href="https://example.test/settings"', $html );
		self::assertStringContainsString( '>Not checked</span>', $html );
		self::assertStringContainsString( 'Storage details are unavailable for this request.', $html );
		self::assertStringNotContainsString( '<dt>Configuration constant</dt>', $html );
		// Exercise each badge projection and its native fallback in the rendered DOM.
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Not checked'] = 'Quoted "label" & <state>';
		$cases = array(
			array(
				'healthy',
				'enabled',
				'blocked',
				array(
					'Name'   => 'A',
					'Active' => 'Yes',
				),
				array( 'Healthy', 'stable', 'ok' ),
				array( 'Checks enabled', 'stable', 'ok' ),
				array( 'Active', 'stable', 'ok' ),
			),
			array(
				'configured',
				'enabled',
				'unavailable',
				array(
					'Name'   => 'B',
					'Active' => 'No',
				),
				array( 'Path configured', 'none', 'neutral' ),
				array( 'Checks enabled', 'stable', 'ok' ),
				array( 'Inactive', 'none', 'neutral' ),
			),
			array(
				'actionable',
				'disabled',
				null,
				array(
					'Name'      => 'C',
					'Provider'  => 'bb',
					'Admission' => 'Admitted',
				),
				array( 'Needs attention', 'medium', 'warning' ),
				array( 'Checks disabled', 'none', 'neutral' ),
				array( 'Active', 'stable', 'ok' ),
			),
			array(
				'unavailable',
				null,
				null,
				array(
					'Name'     => 'D',
					'Provider' => 'gh',
				),
				array( 'Unavailable', 'high', 'error' ),
				array( 'Status unavailable', 'none', 'neutral' ),
				array( 'Unknown', 'none', 'neutral' ),
			),
			array(
				null,
				null,
				null,
				array(
					'Name'    => 'E',
					'Version' => '9.0',
				),
				array( 'Quoted "label" & <state>', 'none', 'neutral' ),
				array( 'Status unavailable', 'none', 'neutral' ),
				array( 'Unknown', 'none', 'neutral' ),
			),
			array( 'unexpected', null, null, array( 'Name' => 'F' ), array( 'Quoted "label" & <state>', 'none', 'neutral' ), array( 'Status unavailable', 'none', 'neutral' ), array( 'Unknown', 'none', 'neutral' ) ),
		);
		foreach ( $cases as $case ) {
			$troubleshooting  = array(
				'storage'    => null === $case[0] ? array() : array( 'state' => $case[0] ),
				'components' => array( $case[3] ),
			);
			$core_self_update = array(
				'effective_mode' => $case[1],
				'updater_state'  => $case[2],
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
			$badge_html      = (string) ob_get_clean();
			$document        = new \DOMDocument();
			$previous_errors = libxml_use_internal_errors( true );
			try {
				$document->loadHTML( $badge_html );
			} finally {
				libxml_clear_errors();
				libxml_use_internal_errors( $previous_errors );
			}
			$xpath = new \DOMXPath( $document );
			$hosts = $xpath->query( '//span[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__entry-meta ")]/span[@data-ran-booster-badge]' );
			self::assertInstanceOf( \DOMNodeList::class, $hosts );
			self::assertCount( 3, $hosts );
			foreach ( array_slice( $case, 4 ) as $index => $expected ) {
				$host = $hosts->item( $index );
				self::assertInstanceOf( \DOMElement::class, $host );
				self::assertSame( $expected[0], $xpath->evaluate( 'string(.)', $host ) );
				self::assertSame( $expected[1], $host->getAttribute( 'data-ran-booster-badge-intent' ) );
				self::assertFalse( $host->hasAttribute( 'role' ) );
				self::assertFalse( $host->hasAttribute( 'aria-live' ) );
				self::assertSame( 'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $expected[1] . '-intent', $host->getAttribute( 'class' ) );
				self::assertSame( 0.0, $xpath->evaluate( 'count(./*)', $host ) );
				self::assertSame( 0.0, $xpath->evaluate( 'count(.//*[@role or @aria-live])', $host ) );
			}
		}
		unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Not checked'] );
	}

	public function test_troubleshooting_navigation_precedes_the_panel_for_every_view(): void {
		foreach ( array(
			array( 'installation', 'list' ),
			array( 'diagnostics', 'list' ),
			array( 'activity', 'list' ),
			array( 'activity', 'detail' ),
			array( 'logging', 'list' ),
			array( 'support-report', 'list' ),
		) as $case ) {
			list( $troubleshooting_panel, $mode ) = $case;
			$troubleshooting                      = array(
				'providers'  => array(),
				'components' => array(
					array(
						'Name'     => 'GitHub',
						'Provider' => 'gh',
					),
				),
			);
			$deployment_activity                  = array( 'mode' => $mode );
			$debug_capture                        = array( 'state' => 'inactive' );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$html     = (string) ob_get_clean();
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath  = new \DOMXPath( $document );
			$region = '//*[@id="ran-booster-troubleshooting-diagnostics-region"]';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $region . '//nav[@aria-label="Troubleshooting views"])' ), $troubleshooting_panel . ':' . $mode );
			self::assertSame( 0.0, $xpath->evaluate( 'count(' . $region . '//nav[@aria-label="Troubleshooting views"]/ancestor::*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-panel ") or @data-ran-booster-card])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $region . '//nav[@aria-label="Troubleshooting views"]/following-sibling::div[@data-ran-booster-card="troubleshooting"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $region . '//*[@data-ran-booster-card="troubleshooting"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(' . $region . '//*[@data-ran-booster-card="troubleshooting"]//*[@data-ran-booster-card])' ), $troubleshooting_panel . ':' . $mode );
			self::assertSame( 5.0, $xpath->evaluate( 'count(' . $region . '//nav/ul/li/a)' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $region . '//nav/ul/li/a[@aria-current="page" and contains(@href, "panel=' . $troubleshooting_panel . '")])' ) );
			foreach ( \RAN\Admin\AdminRoutes::TROUBLESHOOTING_PANELS as $index => $key ) {
				self::assertSame( 1.0, $xpath->evaluate( 'count(' . $region . '//nav/ul/li[' . ( $index + 1 ) . ']/a[contains(@href, "panel=' . $key . '")])' ) );
				// Contract: each slug is its visible label, lowercased and hyphenated. The report panel keeps its original slug under its renamed label.
				$label_slug = strtolower( str_replace( ' ', '-', trim( (string) $xpath->evaluate( 'string(' . $region . '//nav/ul/li[' . ( $index + 1 ) . ']/a)' ) ) ) );
				self::assertSame( $key, 'diagnostic-report' === $label_slug ? 'support-report' : $label_slug );
			}
			if ( 'diagnostics' === $troubleshooting_panel ) {
				// The tabs replace and the Diagnostics form drops at the same region boundary, so they never run at once.
				self::assertSame( 1.0, $xpath->evaluate( 'count(' . $region . '//form[@hx-target="#ran-booster-troubleshooting-diagnostics-region" and @hx-sync="#ran-booster-troubleshooting-diagnostics-region:drop"])' ) );
			}
		}
	}

	public function test_troubleshooting_views_use_the_shared_boosted_underline_tabs(): void {
		foreach ( \RAN\Admin\AdminRoutes::TROUBLESHOOTING_PANELS as $troubleshooting_panel ) {
			$troubleshooting     = array(
				'providers'  => array(),
				'components' => array(),
			);
			$deployment_activity = array( 'mode' => 'list' );
			$debug_capture       = array( 'state' => 'inactive' );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$html     = (string) ob_get_clean();
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );
			$navs  = $xpath->query( '//*[@id="ran-booster-troubleshooting-diagnostics-region"]//nav[@aria-label="Troubleshooting views"]' );
			self::assertInstanceOf( \DOMNodeList::class, $navs );
			self::assertCount( 1, $navs );
			$nav = $navs->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $nav );

			self::assertSame( \RAN\Admin\Component\SectionTabs::STRIP_CLASS . ' ran-booster-troubleshooting__tabs', $nav->getAttribute( 'class' ), $troubleshooting_panel );
			foreach ( array(
				'hx-boost'    => 'true',
				'hx-target'   => '#ran-booster-troubleshooting-diagnostics-region',
				'hx-select'   => '#ran-booster-troubleshooting-diagnostics-region',
				'hx-swap'     => 'outerHTML transition:false show:none',
				'hx-push-url' => 'true',
				'hx-history'  => 'false',
				'hx-sync'     => '#ran-booster-troubleshooting-diagnostics-region:replace',
			) as $attribute => $value ) {
				self::assertSame( $value, $nav->getAttribute( $attribute ), $troubleshooting_panel . ':' . $attribute );
			}
			self::assertSame( \RAN\Admin\Component\SectionTabs::LIST_CLASS, $xpath->evaluate( 'string(./ul/@class)', $nav ) );
			self::assertSame( 5.0, $xpath->evaluate( 'count(./ul/li/a)', $nav ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(./ul/li/a[@aria-current="page"])', $nav ) );
			foreach ( \RAN\Admin\AdminRoutes::TROUBLESHOOTING_PANELS as $index => $key ) {
				$tabs = $xpath->query( './ul/li[' . ( $index + 1 ) . ']/a', $nav );
				self::assertInstanceOf( \DOMNodeList::class, $tabs );
				$tab = $tabs->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $tab );
				$current = $key === $troubleshooting_panel;
				self::assertSame( \RAN\Admin\Component\SectionTabs::TAB_CLASS . ( $current ? ' current' : '' ), $tab->getAttribute( 'class' ) );
				self::assertMatchesRegularExpression( '#^https?://[^?]+/admin\.php\?page=ran-booster&tab=troubleshooting&panel=' . preg_quote( $key, '#' ) . '$#', $tab->getAttribute( 'href' ) );
				// Relative, so the swap request stays on the admin path that served the page.
				self::assertSame( 'admin.php?page=ran-booster&tab=troubleshooting&panel=' . $key, $tab->getAttribute( 'hx-get' ) );
				self::assertSame( 'ran-booster-troubleshooting-diagnostics-region', $tab->getAttribute( 'aria-controls' ) );
				self::assertSame( $current ? 'page' : '', $tab->getAttribute( 'aria-current' ) );
			}

			$progress_slots = $xpath->query( './p[@data-ran-booster-provider-task-progress]', $nav );
			self::assertInstanceOf( \DOMNodeList::class, $progress_slots );
			$progress = $progress_slots->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $progress );
			self::assertSame( '', $progress->getAttribute( 'role' ) );
			self::assertTrue( $progress->hasAttribute( 'hidden' ) );
			self::assertStringContainsString( '<span class="screen-reader-text">Loading Troubleshooting view…</span></p>', $html );

			$errors = $xpath->query( '//*[@id="ran-booster-troubleshooting-diagnostics-region"]//*[@data-ran-booster-provider-task-error]' );
			self::assertInstanceOf( \DOMNodeList::class, $errors );
			self::assertCount( 1, $errors );
			$error = $errors->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $error );
			self::assertSame( '', $error->getAttribute( 'role' ) );
			self::assertSame( '-1', $error->getAttribute( 'tabindex' ) );
			self::assertTrue( $error->hasAttribute( 'hidden' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(./preceding-sibling::*[1][@data-ran-booster-provider-task-error])', $nav ) );

			self::assertStringNotContainsString( 'nav-tab', $html );
			self::assertStringNotContainsString( 'ran-booster-secondary-nav', $html );
		}
	}

	public function test_logging_follows_deployment_activity_in_accessible_secondary_navigation(): void {
		$troubleshooting_panel = 'logging';
		$troubleshooting       = array();
		$debug_capture         = array(
			'state'    => 'inactive',
			'filename' => 'ran-booster-debug.php',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		$diagnostics_position = strpos( $html, '>Diagnostics</a>' );
		$activity_position    = strpos( $html, '>Activity</a>' );
		$logging_position     = strpos( $html, '>Logging</a>' );

		self::assertIsInt( $diagnostics_position );
		self::assertIsInt( $activity_position );
		self::assertIsInt( $logging_position );
		self::assertLessThan( $activity_position, $diagnostics_position );
		self::assertLessThan( $logging_position, $activity_position );
		self::assertStringContainsString( 'aria-label="Troubleshooting views"', $html );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath          = new \DOMXPath( $document );
		$heading_panels = $xpath->query( '//*[@id="ran-booster-troubleshooting-heading"]/ancestor::*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-panel ")]' );
		$panel_nav      = $xpath->query( '//*[@id="ran-booster-troubleshooting-diagnostics-region"]//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-panel ")]//nav[@aria-label="Troubleshooting views"]' );
		self::assertInstanceOf( \DOMNodeList::class, $heading_panels );
		self::assertInstanceOf( \DOMNodeList::class, $panel_nav );
		self::assertCount( 0, $heading_panels );
		self::assertCount( 0, $panel_nav );
		self::assertStringContainsString( 'panel=logging" aria-current="page"', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-debug-capture-heading" class="ran-booster-section__title">Logging</h3>', $html );
		self::assertStringContainsString( 'Start 60-minute capture', $html );
		self::assertStringNotContainsString( '>Debug capture</a>', $html );
		self::assertStringNotContainsString( 'name="ran_booster[action]" value="run-troubleshooting"', $html );
	}

	public function test_core_update_status_keeps_friendly_copy_separate_from_technical_details(): void {
		$troubleshooting = array(
			'providers'              => array( 'gh' => 'GitHub' ),
			'provider_locator_hints' => array(),
			'credentials'            => array(),
			'selected_provider'      => 'gh',
			'credential_id'          => '',
			'repository'             => '',
			'ran'                    => false,
			'results'                => array(),
			'partial'                => false,
			'partial_reason'         => null,
			'report'                 => '',
			'core_self_update'       => array(
				'requested_mode'  => 'auto',
				'effective_mode'  => 'disabled',
				'reason'          => 'source_checkout',
				'marker_version'  => null,
				'marker_commit'   => null,
				'updater_state'   => 'inactive',
				'updater_code'    => 'native_discovery_disabled',
				'offered_version' => null,
				'last_check'      => null,
				'next_check'      => null,
			),
		);

		$troubleshooting['installation_details'] = array( 'Core updates' => array( 'Updater code' => 'native_discovery_disabled' ) );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<span class="ran-booster-troubleshooting__entry-title">Core updates</span>', $html );
		self::assertStringContainsString(
			'Core updates are off for this source installation. Booster will not check for or replace itself.',
			$html
		);
		self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Core updates</span>', $html );
		self::assertStringContainsString( '<code>native_discovery_disabled</code>', $html );
		self::assertStringNotContainsString( 'cannot reach its configured GitHub release feed', $html );
		$troubleshooting['core_self_update']['requested_mode'] = 'disabled';
		$troubleshooting['core_self_update']['reason']         = 'configuration_disabled';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Turned off programmatically in site configuration.', $html );
		self::assertStringNotContainsString( 'Site configuration has turned Booster update checks off.', $html );
		$troubleshooting['core_self_update']['reason']         = 'preference_disabled';
		$troubleshooting['core_self_update']['marker_version'] = '1.2.3';
		$troubleshooting['core_self_update']['marker_commit']  = str_repeat( 'a', 40 );
		foreach ( array( 'blocked', 'unavailable' ) as $state ) {
			$troubleshooting['core_self_update']['updater_state'] = $state;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'Core updates are turned off in Settings.', $html );
			self::assertStringNotContainsString( 'Core updates are off for this source installation.', $html );
			self::assertStringNotContainsString( 'retry automatically', $html );
		}
	}

	public function test_official_feed_failure_uses_nontechnical_troubleshooting_copy(): void {
		$troubleshooting = array(
			'providers'              => array( 'gh' => 'GitHub' ),
			'provider_locator_hints' => array(),
			'credentials'            => array(),
			'selected_provider'      => 'gh',
			'credential_id'          => '',
			'repository'             => '',
			'ran'                    => false,
			'results'                => array(),
			'partial'                => false,
			'partial_reason'         => null,
			'report'                 => '',
			'core_self_update'       => array(
				'requested_mode'  => 'auto',
				'effective_mode'  => 'enabled',
				'reason'          => 'verified_release',
				'marker_version'  => '1.2.3',
				'marker_commit'   => str_repeat( 'a', 40 ),
				'updater_state'   => 'unavailable',
				'updater_code'    => 'github_updater_github_http_error',
				'offered_version' => null,
				'last_check'      => 1_700_000_000,
				'next_check'      => 1_700_000_900,
			),
		);

		$troubleshooting['installation_details'] = array( 'Core updates' => array( 'Updater code' => 'github_updater_github_http_error' ) );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString(
			'Booster could not check for Core updates. The installed version will keep working, and Booster will retry automatically.',
			$html
		);
		self::assertStringContainsString( '<code>github_updater_github_http_error</code>', $html );
		self::assertStringNotContainsString( 'install a verified release ZIP manually', $html );
	}

	public function test_check_outcomes_have_domain_labels_instead_of_machine_codes(): void {
		self::assertSame( 'No newer release was found.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'succeeded', 'no_newer_candidate' ) );
		self::assertSame( 'Repository branch and archive verified.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'succeeded', 'verified' ) );
		self::assertSame( 'Completion not recorded', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'incomplete', '', 'Resolving revision.' ) );
		self::assertSame( 'Check could not complete.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'unknown_vendor_code' ) );
		self::assertStringContainsString( 'configured package subdirectory', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'subdirectory_unavailable' ) );
		self::assertSame( 'The configured repository subdirectory could not be verified.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'subdirectory_unverified' ) );
		self::assertSame( 'The saved branch could not be found. Check the branch name on the provider.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'rejected', 'ref_not_found' ) );
		self::assertSame( 'The branch lookup was redirected. The branch may have been renamed or the repository moved. Check the current name on the provider.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'rejected', 'redirect_blocked' ) );
		self::assertStringContainsString( 'Review the package settings', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'unable_to_check' ) );
		self::assertSame( \RAN\Admin\DeploymentOutcomeMessage::for_code( 'provider_unavailable' ), \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'failed', 'provider_unavailable' ) );
	}

	public function test_blueprint_export_counts_show_in_the_details_even_when_zero_and_only_inside_their_bounds(): void {
		self::assertSame( 'Blueprint exported.', \RAN\Admin\DeploymentOutcomeMessage::for_activity( 'succeeded', 'blueprint.exported' ) );
		self::assertSame(
			array(
				'Plugins'     => '2',
				'Themes'      => '0',
				'Credentials' => '999999',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":999999,"plugin_count":2,"theme_count":0}' )
		);
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":-1,"plugin_count":1000000,"theme_count":"2"}' ) );
		self::assertSame(
			array(
				'Plugins'     => '3 (Alpha, Beta, and Gamma)',
				'Themes'      => '4 (Delta and 3 more)',
				'Credentials' => '1 (Work)',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":1,"exported_credentials":"Work\\u001fExtra","exported_plugins":"Alpha\\u001fBeta\\u001fGamma","exported_themes":"Delta","plugin_count":3,"theme_count":4}' )
		);
		self::assertSame(
			array(
				'Plugins'     => '1 (%l)',
				'Themes'      => '2 (%l and 0)',
				'Credentials' => '1 (0)',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"credential_count":1,"exported_credentials":"0","exported_plugins":"%l","exported_themes":"%l\\u001f0","plugin_count":1,"theme_count":2}' )
		);
		$GLOBALS['ran_booster_list_item_separator'] = '、';
		try {
			self::assertSame( array( 'Plugins' => '3 (Alpha、Beta and 1 more)' ), array_slice( \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"exported_plugins":"Alpha\\u001fBeta","plugin_count":3}' ), 0, 1 ) );
		} finally {
			unset( $GLOBALS['ran_booster_list_item_separator'] );
		}
	}

	public function test_activity_outcomes_separate_status_from_wrapping_message(): void {
		foreach ( array(
			array( 'queued', 'Queued', 'pending', 'informational', 'activity' ),
			array( 'running', 'Running', 'pending', 'informational', 'activity' ),
			array( 'incomplete', 'Unconfirmed', 'neutral', 'none', 'activity' ),
			array( 'succeeded', 'Succeeded', 'ok', 'stable', 'activity' ),
			array( 'updated', 'Updated', 'ok', 'stable', 'activity' ),
			array( 'failed', 'Failed', 'error', 'high', 'activity' ),
			array( 'rejected', 'Rejected', 'neutral', 'none', 'activity' ),
			array( 'skipped', 'Skipped', 'neutral', 'none', 'activity' ),
			array( 'needs_attention', 'Needs attention', 'error', 'high', 'activity' ),
			array( 'other', 'Unknown', 'neutral', 'none', 'activity' ),
			array( 'other', 'other', 'neutral', 'none', 'deployment' ),
		) as [ $state, $expected_label, $tone, $intent, $source ] ) {
			$message = 'incomplete' === $state ? 'Completion not recorded' : 'A long <result> with an explanatory message.';
			if ( 'Queued' === $expected_label ) {
				$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Queued'] = 'Quoted "label" & <state>';
				$expected_label = 'Quoted "label" & <state>';
			}
			$deployment_activity  = array(
				'items' => array(
					array(
						'record_source'      => $source,
						'activity_record_id' => '42',
						'state'              => $state,
						'provider_label'     => 'A long source identifier',
						'package_type'       => 'succeeded' === $state ? 'plugin' : 'provider',
						'subject_identity'   => 'example/example.php',
						'provenance'         => 'provider',
						'operation'          => 'provider.check',
						'message'            => 'A long <result> with an explanatory message.',
						'reason'             => 'test.reason',
						'remediation'        => 'Try again.',
					),
				),
			);
			$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'data-ran-booster-activity-row="42"', $html );
			unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Queued'] );
			self::assertStringContainsString( 'data-label="Source">' . ( 'activity' === $source ? 'A long source identifier' : 'Branch deployment' ) . '</td>', $html );
			if ( 'succeeded' === $state ) {
				self::assertStringContainsString( 'Plugin: example/example.php', $html );
			}
			self::assertStringContainsString( 'is-' . $intent . '-intent ran-booster-deployment-state ran-booster-deployment-state--' . $state . '" data-ran-booster-badge data-ran-booster-badge-intent="' . $intent . '">' . esc_html( $expected_label ) . '</span>', $html );
			if ( 'deployment' === $source ) {
				self::assertStringNotContainsString( 'ran-booster-attempt-row__message', $html );
			} else {
				self::assertStringContainsString( '<span class="ran-booster-attempt-row__message">' . esc_html( $message ) . '</span>', $html );
				self::assertStringContainsString( '<dt>Reported by</dt><dd>Reported by Git provider</dd>', $html );
				self::assertStringContainsString( '<dt>Reason</dt><dd>test.reason</dd>', $html );
				self::assertStringContainsString( '<dt>Remediation</dt><dd>Try again.</dd>', $html );
				self::assertStringNotContainsString( '<result>', $html );
			}

			$document        = new \DOMDocument();
			$previous_errors = libxml_use_internal_errors( true );
			try {
				$document->loadHTML( $html );
			} finally {
				libxml_clear_errors();
				libxml_use_internal_errors( $previous_errors );
			}
			$xpath = new \DOMXPath( $document );
			$hosts = $xpath->query( '//span[@class="ran-booster-attempt-row__outcome"]/span[@data-ran-booster-badge]' );
			self::assertInstanceOf( \DOMNodeList::class, $hosts );
			self::assertCount( 1, $hosts );
			$host = $hosts->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $host );
			self::assertSame( $expected_label, $xpath->evaluate( 'string(.)', $host ) );
			self::assertSame( $intent, $host->getAttribute( 'data-ran-booster-badge-intent' ) );
			self::assertSame( 'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $intent . '-intent ran-booster-deployment-state ran-booster-deployment-state--' . $state, $host->getAttribute( 'class' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(./*)', $host ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(.//*[@role or @aria-live])', $host ) );
			self::assertSame( 'activity' === $source ? 1.0 : 0.0, $xpath->evaluate( 'count(./following-sibling::span[@class="ran-booster-attempt-row__message"])', $host ) );
		}
	}

	public function test_activity_renders_only_closed_observation_facts(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source' => 'activity',
					'state'         => 'failed',
					'operation'     => 'core.diagnostics',
					'facts'         => '{"diagnostic_passed":3,"diagnostic_warning":1,"diagnostic_failed":2,"diagnostic_not_configured":0,"partial_reason":"deadline_exhausted","expiry_state":"unknown","expires_at":null,"webhook_state":"partial","webhook_delivery":"configured_pending_delivery","webhook_persistence":"not_confirmed","webhook_local_code":"write_failed","authorization":"Bearer private-token","message":"<script>private</script>"}',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();
		foreach ( array(
			'Diagnostics passed'               => '3',
			'Diagnostic warnings'              => '1',
			'Diagnostics failed'               => '2',
			'Diagnostics not configured'       => '0',
			'Credential expiry'                => 'Unknown',
			'Webhook operation'                => 'Partially completed',
			'Webhook delivery'                 => 'Configured; delivery not yet verified',
			'Webhook local record'             => 'Not confirmed',
			'Diagnostic partial-result reason' => 'deadline_exhausted',
		) as $expected_key => $expected_value ) {
			self::assertStringContainsString( '<dt>' . $expected_key . '</dt><dd>' . $expected_value . '</dd>', $html );
		}
		self::assertStringNotContainsString( 'private-token', $html );
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( 'Credential expires (UTC)', $html );
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"diagnostic_failed":99,"expiry_state":"<script>","webhook_local_code":["private-token"]}' ) );
		self::assertSame( array( 'Webhook local result code' => '404' ), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"webhook_local_code":"404"}' ) );
		self::assertSame( array( 'Credential expiry' => 'Known' ), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"expiry_state":"known","expires_at":"2026-01-01T00:00:00Z\\u0000"}' ) );
		self::assertSame( array(), \RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{invalid' ) );
		self::assertSame(
			array(
				'Credential expiry'        => 'Known',
				'Credential expires (UTC)' => '2026-11-01T12:00:00Z',
			),
			\RAN\Admin\DeploymentOutcomeMessage::activity_facts( '{"expiry_state":"known","expires_at":"2026-11-01T12:00:00Z"}' )
		);
	}

	public function test_activity_distinguishes_provider_reports_from_core_records(): void {
		foreach ( array(
			'provider' => 'Reported by Git provider',
			'core'     => 'Recorded by Core',
		) as $provenance => $expected_label ) {
			$deployment_activity  = array(
				'items' => array(
					array(
						'record_source' => 'activity',
						'provenance'    => $provenance,
						'state'         => 'succeeded',
						'message'       => 'Repository inspected.',
						'operation'     => 'gh.inspect',
					),
				),
			);
			$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '<dt>Reported by</dt><dd>' . $expected_label . '</dd>', $html );
			self::assertStringNotContainsString( 'Reconcile stopped worker', $html );
		}
	}

	public function test_a_stopped_attempt_never_offers_release_for_whoever_holds_the_lock_now(): void {
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$journal->rows                           = array( self::attempt_row( 'worker_stopped' ) );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$token                                   = '1700000000.123456789123456789123456789';
		$previous_database                       = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The updater lock reads its row through this isolated fake.
		$GLOBALS['wpdb'] = $journal;
		$_GET            = array(
			'attempt'   => '17',
			'reference' => str_repeat( 'a', 32 ),
		);
		$rendered        = array();
		try {
			// A later, unrelated Booster operation holds the lock with its own record, then a foreign lock row does.
			foreach ( array( $token, '1700000001' ) as $row ) {
				$journal->option_rows = array(
					'auto_updater.lock' => $row,
					\RAN\WordPress\WordPressUpdaterLock::OWNER_OPTION => $token . '|package_operation|1700000000',
				);
				$db->read_results     = array( array() );
				$deployment_activity  = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
				$rendered[] = (string) ob_get_clean();
			}
		} finally {
			$_GET = array();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
			$GLOBALS['wpdb'] = $previous_database;
		}

		// The attempt record holds no lock token, so nothing ties the current holder to this attempt.
		self::assertCount( 2, $rendered );
		foreach ( $rendered as $page ) {
			self::assertStringContainsString( 'Deployment activity details', $page );
			self::assertStringNotContainsString( 'release-updater-lock', $page );
		}
	}

	public function test_a_run_the_pause_refused_shows_as_skipped_in_activity(): void {
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$row                                     = self::attempt_row( 'source_paused' );
		$journal->rows                           = array( $row );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$facts                                   = array(
			'deployment_attempt_id'          => 17,
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'source_paused',
			'deployment_mutation_started_at' => null,
		);
		$record                                  = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => '<script>canary</script>',
			'status'           => 'failed',
			'reason'           => 'source_paused',
			'sort_at'          => '2026-11-17 00:00:00',
			'provider'         => 'gh',
			'facts'            => wp_json_encode( $facts ),
		);
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		try {
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();

			self::assertSame( 'skipped', $deployment_activity['items'][0]['state'] );
			self::assertStringContainsString( '>Skipped</span>', $html );
			self::assertStringNotContainsString( '>Failed</span>', $html );

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$detail = (string) ob_get_clean();

			self::assertStringContainsString( '<dt>State</dt><dd>skipped</dd>', $detail );
			self::assertStringNotContainsString( 'Failure reason', $detail );
		} finally {
			$_GET = array();
		}
	}

	public function test_working_copy_list_and_detail_copy_requires_core_provenance_and_exact_tuple(): void {
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$row                                     = self::attempt_row( 'policy_blocked' );
		$journal->rows                           = array( $row );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$facts                                   = array(
			'branch_refusal'                 => 'target_is_working_copy',
			'deployment_attempt_id'          => 17,
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'policy_blocked',
			'deployment_mutation_started_at' => null,
		);
		$record                                  = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => '<script>canary</script>',
			'status'           => 'failed',
			'reason'           => 'policy_blocked',
			'sort_at'          => '2026-11-17 00:00:00',
			'provider'         => 'gh',
			'facts'            => wp_json_encode( $facts ),
		);
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		try {
			foreach ( array( 'core', 'provider' ) as $provenance ) {
				$record['provenance'] = $provenance;
				$_GET                 = array();
				$db->read_results     = array( array(), array(), array( $record ) );
				$deployment_activity  = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
				$index               = (string) ob_get_clean();
				$_GET                = array(
					'attempt'   => '17',
					'reference' => str_repeat( 'a', 32 ),
				);
				$db->read_results    = array( array( $record ) );
				$deployment_activity = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
				$detail = (string) ob_get_clean();
				foreach ( array( $index, $detail ) as $html ) {
					self::assertStringContainsString( 'core' === $provenance ? 'version-controlled working copy' : 'A package update policy blocked', $html );
					self::assertStringNotContainsString( '<script>canary</script>', $html );
				}
			}
		} finally {
			$_GET = array();
		}
	}

	public function test_source_code_list_and_detail_use_screened_core_failure_references(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the isolated request fixture.
		$previous_get                            = $_GET;
		$had_options                             = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$previous_options                        = $GLOBALS['ran_booster_activity_options'] ?? null;
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$row                                     = array(
			'id'                      => 17,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'failed',
			'mutation_started_at'     => null,
			'outcome_code'            => 'provider_request_invalid',
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800,"installed_identifier":"example/main.php","adoption_token":"gh:R_example:00000000-0000-4000-8000-000000000001"}',
			'created_at'              => '2026-11-17 00:00:00',
			'finished_at'             => '2026-11-17 00:00:01',
		);
		$journal->rows                           = array( $row );
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$facts                                   = array(
			'source_code'                    => 'api.abuse_detected',
			'deployment_attempt_id'          => 17,
			'deployment_package_slug'        => 'example',
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'provider_request_invalid',
			'deployment_mutation_started_at' => null,
		);
		$record                                  = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/main.php',
			'adoption_token'   => 'gh:R_example:00000000-0000-4000-8000-000000000001',
			'status'           => 'failed',
			'reason'           => 'provider_request_invalid',
			'sort_at'          => '2026-11-17 00:00:00',
			'provider'         => 'gh',
			'facts'            => wp_json_encode( $facts ),
		);
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		try {
			foreach ( array( 'core', 'provider' ) as $provenance ) {
				$record['provenance'] = $provenance;
				$_GET                 = array();
				$db->read_results     = array( array(), array(), array( $record ) );
				$deployment_activity  = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
				$index               = (string) ob_get_clean();
				$_GET                = array(
					'attempt'   => '17',
					'reference' => str_repeat( 'a', 32 ),
				);
				$db->read_results    = array( array( $record ) );
				$deployment_activity = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
				$detail = (string) ob_get_clean();
				foreach ( array( $index, $detail ) as $html ) {
					if ( 'core' === $provenance ) {
						self::assertSame( 1, substr_count( $html, '<dt>Failure reference</dt>' ) );
						self::assertStringNotContainsString( '<dt>Source code</dt>', $html );
						self::assertStringContainsString( 'api.abuse_detected', $html );
						self::assertStringContainsString( 'GitHub', $html );
					} else {
						self::assertStringNotContainsString( 'api.abuse_detected', $html );
					}
					self::assertStringNotContainsString( '<script>canary</script>', $html );
				}
			}
			$record['provenance'] = 'core';
			$valid_record         = $record;
			foreach ( array(
				array( 'status' => 'succeeded' ),
				array( 'status' => 'incomplete' ),
				array( 'status' => 'skipped' ),
				array( 'provenance' => 'provider' ),
				array( 'operation' => 'delete' ),
				array( 'operation' => 'credential.save' ),
			) as $change ) {
				$record           = array_replace( $valid_record, $change );
				$_GET             = array(
					'attempt'   => '17',
					'reference' => str_repeat( 'a', 32 ),
				);
				$db->read_results = array( array( $record ) );
				self::assertNull( $presenter->activity()['source_reference'] ?? null, implode( ', ', array_keys( $change ) ) );
				$_GET             = array();
				$db->read_results = array( array(), array(), array( $record ) );
				$listing          = $presenter->activity();
				self::assertNull( $listing['items'][0]['source_reference'] ?? null, implode( ', ', array_keys( $change ) ) );
			}
			$spaced           = array_replace( $valid_record, array( 'subject_identity' => 'example/My Plugin.php' ) );
			$_GET             = array();
			$db->read_results = array( array(), array(), array( $spaced ) );
			self::assertSame( 'api.abuse_detected', $presenter->activity()['items'][0]['source_reference'] );
			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$journal->rows       = array( array_replace( $row, array( 'request_json' => str_replace( 'example/main.php', 'example/My Plugin.php', $row['request_json'] ) ) ) );
			$db->read_results    = array( array( $spaced ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'GitHub: <code>api.abuse_detected</code>', (string) ob_get_clean() );
			$journal->rows       = array( $row );
			$record              = $valid_record;
			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $record, $record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringNotContainsString( 'api.abuse_detected', (string) ob_get_clean() );
			$db->read_results    = array( false );
			$deployment_activity = $presenter->activity();
			self::assertFalse( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'repository or credential configuration is invalid', (string) ob_get_clean() );
			foreach ( array(
				'failed'          => 'provider_request_invalid',
				'running'         => null,
				'needs_attention' => 'restoration_uncertain',
			) as $state => $outcome ) {
				$journal->rows = array(
					array_replace(
						$row,
						array(
							'state'        => $state,
							'outcome_code' => $outcome,
							'finished_at'  => null === $outcome ? null : $row['finished_at'],
						)
					),
				);
				if ( 'needs_attention' === $state ) {
					$journal->rows[] = array_replace(
						$row,
						array(
							'id'             => 18,
							'correlation_id' => str_repeat( 'b', 32 ),
							'state'          => 'succeeded',
							'outcome_code'   => 'deployed',
						)
					);
				}
				foreach ( array( false, true ) as $throwing ) {
					// WordPress query filters can throw through get_results(), rather than returning false.
					$db->read_failure    = $throwing ? new \RuntimeException( 'Optional Activity query filter failed.' ) : null;
					$db->read_results    = array( false );
					$deployment_activity = $presenter->activity();
					self::assertFalse( $deployment_activity['unavailable'] );
					self::assertNotNull( $deployment_activity['detail'] );
					self::assertNull( $deployment_activity['source_reference'] ?? null );
					ob_start();
					require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
					$html     = (string) ob_get_clean();
					$expected = 'running' === $state ? 'Reconcile stopped worker' : ( 'needs_attention' === $state ? 'Booster verified a later deployment' : 'repository or credential configuration is invalid' );
					self::assertStringContainsString( $expected, $html );
					if ( 'needs_attention' === $state ) {
						self::assertSame( 18, $deployment_activity['later_verified_attempt']?->get_id() );
					}
				}
				$db->read_failure = null;
			}
			$journal->rows    = array( $row );
			$without_activity = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts );
			self::assertFalse( $without_activity->activity()['unavailable'] );
			$journal->fail_reads = true;
			$deployment_activity = $presenter->activity();
			self::assertTrue( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'Deployment activity is temporarily unavailable.', (string) ob_get_clean() );
			$journal->fail_reads        = false;
			$record['provider']         = 'bb';
			$record['operation']        = 'credential.validate';
			$record['subject_type']     = 'provider';
			$record['status']           = 'rejected';
			$record['subject_identity'] = 'bb';
			$record['reason']           = 'credential.invalid';
			$record['facts']            = wp_json_encode( array( 'source_code' => 'api.abuse_detected' ) );
			$_GET                       = array();
			$db->read_results           = array( array(), array(), array( $record ) );
			$deployment_activity        = $presenter->activity( array( 'bb' => '<provider>' ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( '&lt;provider&gt;: <code>api.abuse_detected</code>', $html );
			self::assertStringNotContainsString( '<provider>', $html );
			$credential_record = $record;
			foreach ( array(
				'credential.invalid'          => 'rejected',
				'credential.unavailable'      => 'failed',
				'credential.rate_limited'     => 'failed',
				'credential.invalid_response' => 'failed',
			) as $reason => $status ) {
				$record           = array_replace(
					$credential_record,
					array(
						'reason' => $reason,
						'status' => $status,
					)
				);
				$db->read_results = array( array(), array(), array( $record ) );
				$listing          = $presenter->activity();
				self::assertSame( 'api.abuse_detected', $listing['items'][0]['source_reference'] );
				foreach ( array( array( 'status' => 'succeeded' ), array( 'provenance' => 'provider' ), array( 'operation' => 'credential.save' ) ) as $change ) {
					$db->read_results = array( array(), array(), array( array_replace( $record, $change ) ) );
					$listing          = $presenter->activity();
					self::assertNull( $listing['items'][0]['source_reference'] ?? null );
				}
			}
			$record                     = $credential_record;
			$record['provider']         = 'missing-provider';
			$record['subject_identity'] = 'missing-provider';
			$db->read_results           = array( array(), array(), array( $record ) );
			$deployment_activity        = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			self::assertStringContainsString( 'missing-provider: <code>api.abuse_detected</code>', (string) ob_get_clean() );
			$translations = $GLOBALS['ran_booster_admin_test_translations'];
			try {
				$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Failure reference'] = 'Same label';
				$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Credential expiry'] = 'Same label';
				foreach ( array( null, 'secret_orchid', "api.error\n", 'api%2eerror', 123, array( 'api.error' ), 'api.abuse_detected' ) as $value ) {
					$record['facts']     = wp_json_encode(
						array(
							'expiry_state' => 'not_reported',
							'source_code'  => $value,
						)
					);
					$db->read_results    = array( array(), array(), array( $record ) );
					$deployment_activity = $presenter->activity();
					ob_start();
					require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
					$html = (string) ob_get_clean();
					self::assertStringContainsString( 'Not reported', $html );
					self::assertSame( 'api.abuse_detected' === $value, str_contains( $html, 'missing-provider: <code>' ) );
					$_GET                = array(
						'attempt'   => '17',
						'reference' => str_repeat( 'a', 32 ),
					);
					$detail_record       = array_replace(
						$valid_record,
						array(
							'facts' => wp_json_encode(
								array_replace(
									$facts,
									array(
										'source_code'  => $value,
										'expiry_state' => 'not_reported',
									)
								)
							),
						)
					);
					$db->read_results    = array( array( $detail_record ) );
					$deployment_activity = $presenter->activity();
					ob_start();
					require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
					self::assertSame( 'api.abuse_detected' === $value, str_contains( (string) ob_get_clean(), 'GitHub: <code>' ) );
					$_GET = array();

				}
			} finally {
				$GLOBALS['ran_booster_admin_test_translations'] = $translations;
			}
		} finally {
			$_GET = $previous_get;
			if ( $had_options ) {
				$GLOBALS['ran_booster_activity_options'] = $previous_options;
			} else {
				unset( $GLOBALS['ran_booster_activity_options'] );
			}
		}
	}

	public function test_activity_list_detail_and_notice_render_retry_at_and_bounded_cause_safely(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the isolated request fixture.
		$previous_get                            = $_GET;
		$had_options                             = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$previous_options                        = $GLOBALS['ran_booster_activity_options'] ?? null;
		$db                                      = new \RAN\Tests\Activity\ActivityConnection();
		$journal                                 = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$presenter                               = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$troubleshooting_base                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$future                                  = time() + 600;
		$past                                    = time() - 600;
		$base_record                             = array(
			'id'               => 1,
			'correlation'      => str_repeat( 'a', 32 ),
			'provenance'       => 'core',
			'operation'        => 'update',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/main.php',
			'adoption_token'   => 'gh:R_example:00000000-0000-4000-8000-000000000001',
			'status'           => 'failed',
			'reason'           => 'provider_rate_limited',
			'sort_at'          => '2026-12-11 19:00:00',
			'provider'         => 'gh',
		);
		$base_facts                              = array(
			'deployment_attempt_id'          => 17,
			'deployment_package_slug'        => 'example',
			'deployment_source'              => 'manual',
			'deployment_state'               => 'failed',
			'deployment_outcome'             => 'provider_rate_limited',
			'deployment_mutation_started_at' => null,
		);

		try {
			// 1. Future retry_at renders <time data-ran-booster-rate-limit="GitHub"> in list, detail, retained detail, and failure notice.
			$journal->rows       = array( self::attempt_row( 'provider_rate_limited' ) );
			$rate_limit_record   = array_replace( $base_record, array( 'facts' => wp_json_encode( $base_facts + array( 'retry_at' => $future ) ) ) );
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $rate_limit_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$index = (string) ob_get_clean();

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $rate_limit_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$detail = (string) ob_get_clean();

			// Pruned attempt row falls back to retained detail and preserves <time> rendering.
			$journal->rows       = array();
			$db->read_results    = array( array( $rate_limit_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$retained_detail = (string) ob_get_clean();

			$db->read_results = array( array( $rate_limit_record ) );
			$notice           = $presenter->deployment_failure( 'provider_rate_limited', str_repeat( 'a', 32 ), 'update-plugin' );
			self::assertIsArray( $notice );
			$expected_time_tag = '<time datetime="' . gmdate( 'Y-m-d\TH:i:s\Z', $future ) . '" data-ran-booster-rate-limit="GitHub">';
			foreach ( array( $index, $detail, $retained_detail, $notice['message']['message'] ) as $html ) {
				self::assertStringContainsString( $expected_time_tag, $html );
				self::assertStringNotContainsString( '&lt;time', $html );
				self::assertStringNotContainsString( '<dt>Cause</dt>', $html );
			}

			// 2. Passed retry_at cleanly omits <time> and restores the unchanged base sentence.
			$journal->rows       = array( self::attempt_row( 'provider_rate_limited' ) );
			$past_record         = array_replace( $base_record, array( 'facts' => wp_json_encode( $base_facts + array( 'retry_at' => $past ) ) ) );
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $past_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$past_index = (string) ob_get_clean();
			self::assertStringContainsString( 'The Git provider rate limit was reached.', $past_index );
			self::assertStringNotContainsString( 'data-ran-booster-rate-limit', $past_index );

			// 3. Closed updater branch_reason renders as a <code> Cause row in list and detail; notice keeps the outcome sentence.
			$journal->rows       = array( self::attempt_row( 'upgrader_failed' ) );
			$reason_record       = array_replace(
				$base_record,
				array(
					'reason' => 'upgrader_failed',
					'facts'  => wp_json_encode(
						array_replace(
							$base_facts,
							array(
								'deployment_outcome' => 'upgrader_failed',
								'branch_reason'      => 'core_wordpress_failed',
							)
						)
					),
				)
			);
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $reason_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$reason_index = (string) ob_get_clean();

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $reason_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$reason_detail = (string) ob_get_clean();
			foreach ( array( $reason_index, $reason_detail ) as $html ) {
				self::assertSame( 1, substr_count( $html, '<dt>Cause</dt><dd><code>core_wordpress_failed</code></dd>' ) );
			}
			$db->read_results = array( array( $reason_record ) );
			$reason_notice    = $presenter->deployment_failure( 'upgrader_failed', str_repeat( 'a', 32 ), 'update-plugin' );
			self::assertIsArray( $reason_notice );
			self::assertStringContainsString( 'WordPress could not complete the package update', $reason_notice['message']['message'] );
			self::assertStringNotContainsString( 'core_wordpress_failed', $reason_notice['message']['message'] );

			// 4. Cleanup-replaced outcome renders the real outcome's existing sentence as Cause in list and detail.
			$journal->rows       = array( self::attempt_row( 'archive_cleanup_failed' ) );
			$replaced_record     = array_replace(
				$base_record,
				array(
					'reason' => 'archive_cleanup_failed',
					'facts'  => wp_json_encode(
						array_replace(
							$base_facts,
							array(
								'deployment_outcome' => 'archive_cleanup_failed',
								'branch_reason'      => 'cleanup_also_failed',
								'replaced_outcome'   => 'upgrader_failed',
							)
						)
					),
				)
			);
			$_GET                = array();
			$db->read_results    = array( array(), array(), array( $replaced_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			$replaced_index = (string) ob_get_clean();

			$_GET                = array(
				'attempt'   => '17',
				'reference' => str_repeat( 'a', 32 ),
			);
			$db->read_results    = array( array( $replaced_record ) );
			$deployment_activity = $presenter->activity();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$replaced_detail = (string) ob_get_clean();
			foreach ( array( $replaced_index, $replaced_detail ) as $html ) {
				self::assertStringContainsString( '<dt>Cause</dt><dd>WordPress could not complete the package update', $html );
				self::assertStringNotContainsString( '<code>cleanup_also_failed</code>', $html );
			}

			// 5. Untrusted/sentinel cause or non-core provenance omits the Cause row and leaks nothing.
			foreach ( array(
				array(
					'provenance' => 'provider',
					'facts'      => wp_json_encode( array_replace( $base_facts, array( 'branch_reason' => 'core_wordpress_failed' ) ) ),
				),
				array(
					'provenance' => 'core',
					'facts'      => wp_json_encode(
						array_replace(
							$base_facts,
							array(
								'branch_reason'    => '<script>sentinel-canary</script>',
								'replaced_outcome' => 'Authorization: Bearer secret-canary',
							)
						)
					),
				),
			) as $untrusted ) {
				$bad_record          = array_replace( $reason_record, $untrusted );
				$_GET                = array();
				$db->read_results    = array( array(), array(), array( $bad_record ) );
				$deployment_activity = $presenter->activity();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
				$bad_html = (string) ob_get_clean();
				self::assertStringNotContainsString( '<dt>Cause</dt>', $bad_html );
				self::assertStringNotContainsString( 'canary', $bad_html );
			}
		} finally {
			$_GET = $previous_get;
			if ( $had_options ) {
				$GLOBALS['ran_booster_activity_options'] = $previous_options;
			} else {
				unset( $GLOBALS['ran_booster_activity_options'] );
			}
		}
	}

	public function test_deployment_activity_shows_the_recorded_failure_reason(): void {
		$attempt             = DeploymentAttempt::from_database(
			array(
				'id'                      => 1,
				'correlation_id'          => str_repeat( 'a', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'release_identity'        => null,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-1',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'failed',
				'mutation_started_at'     => null,
				'outcome_code'            => 'provider_rate_limited',
				'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:00:00',
				'finished_at'             => '2026-07-23 06:00:01',
			)
		);
		$deployment_activity = array(
			'items'                 => array( $attempt->safe_data() ),
			'unavailable'           => false,
			'has_cursor'            => false,
			'activity_filter_key'   => str_repeat( 'a', 64 ),
			'next_cursor'           => 'v1|cursor|2026-07-23 06:00:00|activity|1',
			'package_settings_urls' => array(
				'plugin' => array(
					'example' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
				),
			),
			'filter_options'        => array(
				'providers' => array(
					array(
						'value' => 'gh',
						'label' => 'GitHub',
					),
				),
				'packages'  => array(
					array(
						'value' => 'non-package',
						'label' => 'Non-package events',
					),
					array(
						'value' => '["gh","plugin","example/example.php"]',
						'label' => 'GitHub · Plugin: Example (example/example.php)',
					),
				),
			),
			'filter_state'          => array(
				'provider' => 'gh',
				'package'  => '["gh","plugin","example/example.php"]',
			),
		);
		$deployment_activity['items'][0]['activity_record_id'] = '9007199254740993';
		$troubleshooting_base                                  = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		// The Troubleshooting page supplies the single Card frame; Activity is a plain section within it.
		self::assertStringContainsString( '<section class="ran-booster-activity" aria-labelledby="ran-booster-activity-heading" data-ran-booster-activity', $html );
		self::assertStringNotContainsString( 'data-ran-booster-card="activity"', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-filter="' . str_repeat( 'a', 64 ) . '"', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-list', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-row="9007199254740993"', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-load-older', $html );
		self::assertStringContainsString( 'data-ran-booster-activity-progress', $html );
		self::assertStringContainsString(
			'<p class="screen-reader-text" data-ran-booster-activity-announcement role="status" aria-live="polite"></p>',
			$html
		);
		self::assertStringContainsString( 'data-ran-booster-activity-error tabindex="-1" hidden', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__subject">Subject</th>', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__source">Source</th>', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__activity">Activity</th>', $html );
		self::assertStringContainsString( '<th scope="col" class="ran-booster-attempt-table__outcome">Outcome</th>', $html );
		self::assertStringNotContainsString( '>Details</th>', $html );
		self::assertStringContainsString( 'data-label="Subject"', $html );
		self::assertStringContainsString( '<select id="ran-booster-activity-provider" name="activity_provider">', $html );
		self::assertStringContainsString( '<option value="">All Git providers</option>', $html );
		self::assertStringContainsString( 'value="gh"  selected="selected">GitHub</option>', $html );
		self::assertStringContainsString( '<label class="screen-reader-text" for="ran-booster-activity-package">Activity subject</label>', $html );
		self::assertStringContainsString( '<option value="">All subjects</option>', $html );
		self::assertStringContainsString( '<option value="non-package" >Non-package events</option>', $html );
		self::assertStringContainsString( 'value="[&quot;gh&quot;,&quot;plugin&quot;,&quot;example/example.php&quot;]"  selected="selected">GitHub · Plugin: Example (example/example.php)</option>', $html );
		self::assertStringContainsString( '>Clear filters</a>', $html );
		self::assertStringContainsString( 'activity_provider=gh&amp;activity_package=%5B%22gh%22%2C%22plugin%22%2C%22example%2Fexample.php%22%5D&amp;before=v1%7Ccursor', $html );
		self::assertStringContainsString( 'data-label="Source"', $html );
		self::assertStringContainsString( 'data-label="Source">Branch deployment</td>', $html );
		self::assertStringContainsString( 'ran-booster-deployment-state--failed" data-ran-booster-badge data-ran-booster-badge-intent="high">Failed</span>', $html );
		self::assertStringContainsString( 'data-label="Activity"', $html );
		self::assertStringContainsString( 'data-label="Outcome"', $html );
		self::assertStringContainsString( 'Review recorded checks and deployments.', $html );
		self::assertStringNotContainsString( 'Published release', $html );
		self::assertStringContainsString( '<dl class="ran-booster-activity__details">', $html );
		self::assertStringContainsString( '<dt>Failure reason</dt><dd>The Git provider rate limit was reached.', $html );
		self::assertStringContainsString( 'Wait for its quota to reset', $html );
		self::assertStringContainsString( '<dt>Reference</dt>', $html );
		self::assertStringNotContainsString( 'Support reference', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins&amp;package=plugin%2Fexample.php', $html );
		self::assertStringContainsString( 'Open plugin settings', $html );
	}

	public function test_a_blueprint_export_site_row_names_this_site_booster_and_its_counts(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '8',
					'state'              => 'succeeded',
					'provider_label'     => '',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'provenance'         => 'core',
					'operation'          => 'blueprint.export',
					'reason'             => 'blueprint.exported',
					'facts'              => '{"credential_count":0,"plugin_count":2,"theme_count":1}',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<td data-label="Activity">Blueprint export</td>', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*This site</td>#', $html );
		self::assertStringContainsString( '<td class="ran-booster-attempt-row__source" data-label="Source">Booster Core</td>', $html );
		self::assertStringContainsString( 'Blueprint exported.', $html );
		foreach ( array(
			'Plugins'     => '2',
			'Themes'      => '1',
			'Credentials' => '0',
		) as $label => $count ) {
			self::assertMatchesRegularExpression( '#<dt>' . $label . '</dt>\s*<dd>' . $count . '</dd>#', $html );
		}
	}

	public function test_activity_view_renders_adoption_release_install_and_blueprint_apply_labels_with_accessible_disclosures(): void {
		$deployment_activity  = array(
			'package_display_names' => array(
				'plugin' => array(
					'alpha/alpha.php' => 'Alpha Plugin',
				),
			),
			'items'                 => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '11',
					'created_at'         => '2026-12-11 14:00:00',
					'state'              => 'succeeded',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'subject_identity'   => 'alpha/alpha.php',
					'provenance'         => 'core',
					'operation'          => 'package.adopt',
					'reason'             => 'package_adopted',
					'message'            => 'Installed package adopted by Booster.',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '12',
					'created_at'         => '2026-12-11 14:01:00',
					'state'              => 'succeeded',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'subject_identity'   => 'alpha/alpha.php',
					'provenance'         => 'core',
					'operation'          => 'package.install',
					'reason'             => 'package_installed',
					'message'            => 'Published release installed and managed by Booster.',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '13',
					'created_at'         => '2026-12-11 14:02:00',
					'state'              => 'incomplete',
					'provider_label'     => 'GitHub',
					'package_type'       => 'theme',
					'subject_identity'   => 'beta-theme',
					'provenance'         => 'core',
					'operation'          => 'blueprint.apply',
					'stage'              => 'blueprint.verification_unconfirmed',
					'reason'             => '',
					'message'            => 'Booster could not confirm that the applied package matches the Blueprint.',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<td data-label="Activity">Adopt package</td>', $html );
		self::assertStringContainsString( '<td data-label="Activity">Install release</td>', $html );
		self::assertStringContainsString( '<td data-label="Activity">Blueprint apply</td>', $html );
		self::assertStringContainsString( 'Plugin: Alpha Plugin', $html );
		self::assertStringContainsString( 'Theme: beta-theme', $html );
		self::assertStringContainsString( '<dd>Recorded by Core</dd>', $html );
		self::assertStringContainsString( '<dd>blueprint.verification_unconfirmed</dd>', $html );
		self::assertStringContainsString( 'aria-label="View details: Plugin: Alpha Plugin, Adopt package,', $html );
		self::assertStringContainsString( 'aria-label="View details: Plugin: Alpha Plugin, Install release,', $html );
		self::assertStringContainsString( 'aria-label="View details: Theme: beta-theme, Blueprint apply,', $html );
	}

	/**
	 * Activity is a native table: one row group per record holds its summary
	 * row and a full-width details row, so no ARIA table roles are needed and
	 * the load-older append can move whole records.
	 */
	public function test_activity_renders_a_semantic_table_without_table_roles(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '7',
					'state'              => 'skipped',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'subject_identity'   => 'github',
					'provenance'         => 'core',
					'operation'          => 'diagnostics.run',
					'message'            => 'Diagnostics found missing configuration.',
				),
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => '6',
					'id'                 => 6,
					'state'              => 'failed',
					'outcome_code'       => 'provider_unavailable',
					'package_slug'       => 'example',
					'package_type'       => 'plugin',
					'operation'          => 'install',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		if ( 1 !== preg_match( '/<table class="ran-booster-data-table ran-booster-attempt-list" data-ran-booster-activity-list>(.*?)<\/table>/s', $html, $table ) ) {
			self::fail( 'Activity must render its records in a native table.' );
		}
		$markup = $table[1];

		self::assertStringContainsString( '<div class="ran-booster-data-table-wrap ran-booster-attempt-table">', $html );
		if ( 1 !== preg_match( '/<div class="ran-booster-collection">\s*<div class="ran-booster-package-list-controls ran-booster-collection__toolbar">[\s\S]*?<\/form>\s*<\/div>\s*<div class="ran-booster-data-table-wrap ran-booster-attempt-table">/', $html ) ) {
			self::fail( 'The Activity filters must sit in the toolbar of the same frame as the Activity table.' );
		}
		self::assertStringContainsString( '<caption class="screen-reader-text">Recorded checks and deployments</caption>', $markup );
		self::assertSame( 1, substr_count( $markup, '<thead>' ) );
		self::assertSame( 5, substr_count( $markup, '<th scope="col"' ) );
		self::assertSame( 2, substr_count( $markup, '<tbody class="ran-booster-attempt-row" data-ran-booster-activity-row="' ) );
		self::assertSame( 2, substr_count( $markup, '<tr class="ran-booster-attempt-row__summary">' ) );
		self::assertSame( 2, substr_count( $markup, '<td colspan="5" class="ran-booster-attempt-row__details-cell">' ) );
		self::assertSame( 2, substr_count( $markup, '<td class="ran-booster-attempt-row__time" data-label="Time">' ) );
		self::assertSame( 10, preg_match_all( '/<td[^>]* data-label="/', $markup ) );
		self::assertSame( 0, preg_match( '/role="(?:table|grid|row|rowgroup|cell|gridcell|columnheader|rowheader|region)"/', $html ) );
		self::assertStringNotContainsString( 'tabindex="0"', $html );
		self::assertStringNotContainsString( '<li', $markup );
		self::assertStringNotContainsString( '<ul', $html );

		// Each record's disclosure stays in its own row group, after the summary row.
		if ( 1 !== preg_match( '/data-ran-booster-activity-row="7">(.*?)<\/tbody>/s', $markup, $record ) ) {
			self::fail( 'The first record must render as its own row group.' );
		}
		$summary_at = strpos( $record[1], 'ran-booster-attempt-row__summary' );
		$details_at = strpos( $record[1], 'data-ran-booster-ui-disclosure="activity-details"' );
		self::assertIsInt( $summary_at );
		self::assertIsInt( $details_at );
		self::assertLessThan( $details_at, $summary_at );
		self::assertStringContainsString( '<details data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure">', $record[1] );
	}

	/**
	 * Every row's disclosure is a separate control, so each needs its own
	 * accessible name carrying the row's subject, activity and time while the
	 * visible label stays "View details".
	 */
	public function test_activity_disclosures_have_distinct_accessible_names_with_row_context(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '7',
					'created_at'         => '2026-11-10 22:51:20',
					'state'              => 'skipped',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'subject_identity'   => 'github',
					'operation'          => 'diagnostics.run',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '8',
					'created_at'         => '2026-11-10 22:49:02',
					'state'              => 'succeeded',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'subject_identity'   => 'github',
					'operation'          => 'diagnostics.run',
				),
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => '6',
					'id'                 => 6,
					'created_at'         => '2026-11-09 08:00:00',
					'state'              => 'failed',
					'outcome_code'       => 'provider_unavailable',
					'package_slug'       => 'example',
					'package_type'       => 'plugin',
					'subject_identity'   => 'example/example.php',
					'operation'          => 'install',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		$count = preg_match_all( '/<summary aria-label="([^"]*)">View details<\/summary>/', $html, $matches );
		self::assertSame( 3, $count );
		$names = $matches[1];
		self::assertCount( 3, array_unique( $names ) );
		self::assertSame( 'View details: GitHub, Diagnostics run, November 10, 2026 10:51 pm', $names[0] );
		self::assertSame( 'View details: GitHub, Diagnostics run, November 10, 2026 10:49 pm', $names[1] );
		self::assertSame( 'View details: Plugin: example/example.php, Install, November 9, 2026 8:00 am', $names[2] );
		self::assertSame( 3, substr_count( $html, '>View details</summary>' ) );
	}

	/**
	 * Two different add-on failure reports recorded in the same minute must carry
	 * their validated add-on identifier and translated failure reason in row
	 * context and disclosure accessible names so screen-reader controls stay distinct.
	 */
	public function test_addon_failure_reports_in_same_minute_have_distinct_disclosure_accessible_names(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '21',
					'created_at'         => '2026-11-10 22:51:10',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_tables_missing',
					'facts'              => '{"addon_slug":"wp-pusher-migrator","reason":"addon.source_tables_missing"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '22',
					'created_at'         => '2026-11-10 22:51:42',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_read_failed',
					'facts'              => '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '23',
					'created_at'         => '2026-11-10 22:51:50',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_tables_missing',
					'facts'              => '{"addon_slug":"other-first-party-addon","reason":"addon.source_tables_missing"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '24',
					'created_at'         => '2026-11-10 22:51:55',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'unlisted_raw_reason',
					'facts'              => '{"addon_slug":"Bad <Slug>"}',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		$count = preg_match_all( '/<summary aria-label="([^"]*)">View details<\/summary>/', $html, $matches );
		self::assertSame( 4, $count );
		$names = $matches[1];
		self::assertCount( 4, array_unique( $names ) );
		self::assertSame(
			'View details: Add-on: wp-pusher-migrator, Add-on report: The add-on could not find the expected source plugin database tables., November 10, 2026 10:51 pm',
			$names[0]
		);
		self::assertSame(
			'View details: Add-on: wp-pusher-migrator, Add-on report: The add-on encountered a database error while reading source plugin records., November 10, 2026 10:51 pm',
			$names[1]
		);
		self::assertSame(
			'View details: Add-on: other-first-party-addon, Add-on report: The add-on could not find the expected source plugin database tables., November 10, 2026 10:51 pm',
			$names[2]
		);
		self::assertSame(
			'View details: This site, Add-on report, November 10, 2026 10:51 pm',
			$names[3]
		);
		self::assertStringContainsString( 'Add-on: wp-pusher-migrator', $html );
		self::assertStringContainsString( 'Add-on: other-first-party-addon', $html );
		self::assertStringNotContainsString( 'Bad &lt;Slug&gt;', $html );
		self::assertStringNotContainsString( 'Bad <Slug>', $html );
	}

	public function test_activity_subjects_keep_provider_and_repository_records_distinct(): void {
		$deployment_activity  = array(
			'items'       => array(
				array(
					'record_source'    => 'activity',
					'state'            => 'succeeded',
					'operation'        => 'provider.check',
					'provider'         => 'gh',
					'provider_label'   => 'GitHub',
					'package_type'     => 'provider',
					'subject_identity' => 'gh',
				),
				array(
					'record_source'    => 'activity',
					'state'            => 'succeeded',
					'operation'        => 'repository.check',
					'provider'         => 'gh',
					'provider_label'   => 'GitHub',
					'package_type'     => 'repository',
					'subject_identity' => 'rockets/booster',
				),
			),
			'unavailable' => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '>GitHub</td>', $html );
		self::assertStringContainsString( 'GitHub · Repository: rockets/booster', $html );
		self::assertStringNotContainsString( 'GitHub · Repository: gh', $html );
	}

	public function test_activity_subjects_use_resolved_package_display_name_and_link_for_release_checks(): void {
		$deployment_activity  = array(
			'items'                 => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '11',
					'created_at'         => '2026-11-11 08:00:00',
					'state'              => 'succeeded',
					'operation'          => 'release.check',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'ran-booster-github-example/ran-booster-github-example.php',
					'subject_identity'   => 'ran-booster-github-example/ran-booster-github-example.php',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '12',
					'created_at'         => '2026-11-11 07:59:00',
					'state'              => 'succeeded',
					'operation'          => 'release.check',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'theme',
					'package_slug'       => 'example-theme',
					'subject_identity'   => 'example-theme',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '13',
					'created_at'         => '2026-11-11 07:58:00',
					'state'              => 'succeeded',
					'operation'          => 'release.check',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'deleted-plugin/deleted-plugin.php',
					'subject_identity'   => 'deleted-plugin/deleted-plugin.php',
				),
			),
			'package_settings_urls' => array(
				'plugin' => array(
					'ran-booster-github-example/ran-booster-github-example.php' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=ran-booster-github-example%2Fran-booster-github-example.php',
				),
				'theme'  => array(
					'example-theme' => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
				),
			),
			'package_display_names' => array(
				'plugin' => array(
					'ran-booster-github-example/ran-booster-github-example.php' => 'RAN Booster GitHub Example',
				),
				'theme'  => array(
					'example-theme' => 'Example Theme',
				),
			),
			'unavailable'           => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=ran-booster-github-example%2Fran-booster-github-example.php">Plugin: RAN Booster GitHub Example</a>', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes&amp;package=example-theme">Theme: Example Theme</a>', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*Plugin: deleted-plugin/deleted-plugin\.php\s*</td>#', $html );
		self::assertStringContainsString( 'aria-label="View details: Plugin: RAN Booster GitHub Example, Release check, November 11, 2026 8:00 am"', $html );
	}

	public function test_activity_pagination_encodes_selected_package_json_before_escaping_urls(): void {
		$package              = '["gh","plugin","example/a&b=1?x#quote\\".php"]';
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$render               = static function ( array $activity ) use ( $troubleshooting_base ): string {
			$deployment_activity = $activity;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			return (string) ob_get_clean();
		};
		$filters              = array(
			'filter_state' => array(
				'provider' => 'gh',
				'package'  => $package,
			),
			'unavailable'  => false,
		);
		$next                 = $render(
			array_merge(
				$filters,
				array(
					'items'       => array(
						array(
							'record_source' => 'activity',
							'state'         => 'succeeded',
						),
					),
					'has_cursor'  => true,
					'next_cursor' => 'v1|fingerprint|2026-10-12 17:00:00|activity|7',
				)
			)
		);
		$latest               = $render(
			array_merge(
				$filters,
				array(
					'items'      => array(),
					'has_cursor' => true,
				)
			)
		);
		$encoded_package      = '%5B%22gh%22%2C%22plugin%22%2C%22example%2Fa%26b%3D1%3Fx%23quote%5C%22.php%22%5D';
		$selected_url         = 'page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_provider=gh&amp;activity_package=' . $encoded_package;

		self::assertStringContainsString( $selected_url . '&amp;before=v1%7Cfingerprint%7C2026-10-12%2017%3A00%3A00%7Cactivity%7C7', $next );
		self::assertStringContainsString( ' is-neutral is-outline">Filter</button>', $next );
		self::assertStringContainsString( '>View older activity</a>', $next );
		self::assertSame( 1, substr_count( $next, '>View latest activity</a>' ) );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Clear filters</a>', $next );
		self::assertStringContainsString( $selected_url . '">View latest activity</a>', $latest );
		self::assertStringNotContainsString( '&amp;before=', $latest );
	}


	public function test_activity_runner_form_retains_its_native_post_contract(): void {
		$deployment_activity  = array(
			'items'       => array( array( 'state' => 'queued' ) ),
			'unavailable' => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<form method="post" data-ran-booster-activity-runner>', $html );
		self::assertStringContainsString( 'name="_wpnonce"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="request-deployment-runner"', $html );
		self::assertStringContainsString( '<button type="submit" name="submit" class="' . \RAN\Admin\Component\ButtonClasses::secondary() . '">Request deployment runner</button>', $html );
		self::assertDoesNotMatchRegularExpression( '/class="(?:[^"]*\s)?button(?:\s[^"]*)?"/', $html );
	}

	public function test_deployment_activity_renders_known_package_version_failure_in_index_and_detail(): void {
		$row                  = array(
			'id'                      => 2,
			'correlation_id'          => str_repeat( 'd', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'repository-1',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'failed',
			'mutation_started_at'     => null,
			'outcome_code'            => 'package_version_missing',
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-07-23 06:00:00',
			'finished_at'             => '2026-07-23 06:00:01',
		);
		$attempt              = DeploymentAttempt::from_database( $row );
		$deployment_activity  = array(
			'items'                 => array( $attempt->safe_data() ),
			'unavailable'           => false,
			'has_cursor'            => false,
			'next_cursor'           => null,
			'package_settings_urls' => array(
				'plugin' => array(
					'example' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$index = (string) ob_get_clean();

		$deployment_activity['detail'] = $attempt;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$detail = (string) ob_get_clean();

		foreach ( array( $index, $detail ) as $html ) {
			self::assertStringContainsString( 'Version: 0.1.0', $html );
			self::assertStringContainsString( 'rebuild the archive', $html );
			self::assertStringNotContainsString( 'unavailable deployment outcome', $html );
			self::assertStringNotContainsString( 'Authorization', $html );
			self::assertStringNotContainsString( 'secret-canary', $html );
			self::assertStringContainsString( 'page=ran-booster-plugins&amp;package=plugin%2Fexample.php', $html );
		}
		self::assertStringNotContainsString( 'Recovery steps', $detail );

		$deployment_activity['detail'] = DeploymentAttempt::from_database( array( 'outcome_code' => 'deployment_maintenance_active' ) + $row );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=documentation#ran-booster-deployment-recovery">Recovery steps</a>', (string) ob_get_clean() );
	}

	public function test_needs_attention_detail_shows_origin_and_protected_resolution_confirmation(): void {
		$attempt              = DeploymentAttempt::from_database(
			array(
				'id'                      => 7,
				'correlation_id'          => str_repeat( 'b', 32 ),
				'source'                  => 'webhook',
				'operation'               => 'update',
				'package_type'            => 'theme',
				'package_slug'            => 'example-theme',
				'package_source'          => 'branch',
				'package_source_revision' => 2,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-7',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => 'delivery-7',
				'delivery_digest'         => str_repeat( 'c', 64 ),
				'state'                   => 'needs_attention',
				'mutation_started_at'     => '2026-07-23 06:00:00',
				'outcome_code'            => 'interrupted',
				'request_json'            => '{"repository":"org/example-theme","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example-theme","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":null,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:00:00',
				'finished_at'             => '2026-07-23 06:00:01',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);
		$deployment_activity  = array(
			'detail'                => $attempt,
			'unavailable'           => false,
			'package_settings_urls' => array(
				'theme' => array(
					'example-theme' => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<dt>Origin</dt><dd>Repository webhook</dd>', $html );
		self::assertStringContainsString( '<code data-copy-value>delivery-7</code>', $html );
		self::assertStringContainsString( 'aria-label="Copy Git provider request ID"', $html );
		self::assertStringContainsString( 'aria-label="Copy reference"', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-resolve-needs-attention"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="resolve-needs-attention"', $html );
		self::assertStringContainsString( 'name="ran_booster[attempt_id]" value="7"', $html );
		self::assertStringContainsString( 'name="ran_booster[correlation_id]" value="' . str_repeat( 'b', 32 ) . '"', $html );
		self::assertStringContainsString( 'name="ran_booster[confirm_reviewed]" value="1" required', $html );
		self::assertStringContainsString( 'I have checked the package&#039;s current state and want to allow another deployment.', $html );
		self::assertStringContainsString( 'Allow retry and return to theme settings', $html );
		self::assertStringContainsString( '<form method="post" action="https://example.test/wp-admin/admin.php?page=ran-booster-themes&amp;package=example-theme">', $html );
		self::assertStringNotContainsString( 'Blocked retry requests', $html );
		self::assertStringContainsString( 'Back to Activity</a>', $html );
		self::assertStringNotContainsString( 'class="button" href="' . $troubleshooting_base . '&amp;panel=activity"', $html );
		self::assertStringContainsString( 'panel=activity', $html );
		self::assertStringContainsString( 'page=ran-booster-themes&amp;package=example-theme', $html );
		self::assertStringContainsString( 'Open theme settings', $html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-deployment-recovery">Recovery steps</a>', $html );
		self::assertStringNotContainsString( 'class="button button-primary" href="https://example.test/wp-admin/admin.php?page=ran-booster-themes', $html );
	}

	public function test_empty_deployment_history_uses_the_first_use_message(): void {
		$deployment_activity = array(
			'items'       => array(),
			'unavailable' => false,
			'has_cursor'  => false,
			'next_cursor' => null,
		);

		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'No activity has been recorded yet.', $html );
		self::assertStringNotContainsString( 'No older activity is available.', $html );
	}

	public function test_historical_restoration_uncertainty_explains_later_verified_recovery(): void {
		$uncertain            = DeploymentAttempt::from_database(
			array(
				'id'                      => 7,
				'correlation_id'          => str_repeat( 'b', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 2,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-7',
				'requested_ref'           => 'main',
				'resolved_ref'            => 'abc123',
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'needs_attention',
				'mutation_started_at'     => '2026-07-23 06:00:00',
				'outcome_code'            => 'restoration_uncertain',
				'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:00:00',
				'finished_at'             => '2026-07-23 06:00:01',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);
		$later_success        = DeploymentAttempt::from_database(
			array(
				'id'                      => 8,
				'correlation_id'          => str_repeat( 'c', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 2,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-7',
				'requested_ref'           => 'main',
				'resolved_ref'            => 'abc123',
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'succeeded',
				'mutation_started_at'     => '2026-07-23 06:05:00',
				'outcome_code'            => 'deployed',
				'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:05:00',
				'finished_at'             => '2026-07-23 06:05:01',
			)
		);
		$deployment_activity  = array(
			'detail'                 => $uncertain,
			'later_verified_attempt' => $later_success,
			'unavailable'            => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'WordPress reported that it changed this package', $html );
		self::assertStringContainsString( 'Checking the box only clears the retry block. It does not change the package or prove what happened before.', $html );
		self::assertStringContainsString( 'activity #8', $html );
		self::assertStringContainsString( 'Allow retry', $html );
		self::assertStringNotContainsString( 'Git provider request ID', $html );
	}

	public function test_exhausted_deployment_history_offers_the_latest_page(): void {
		$deployment_activity = array(
			'items'       => array(),
			'unavailable' => false,
			'has_cursor'  => true,
			'next_cursor' => null,
		);

		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<p class="ran-booster-collection__empty" data-ran-booster-activity-exhausted>No older activity is available.</p>', $html );
		self::assertSame( 1, substr_count( $html, '>View latest activity</a>' ) );
		self::assertStringContainsString( '>View latest activity</a>', $html );
		self::assertStringContainsString( 'panel=activity', $html );
		self::assertStringNotContainsString( 'No activity has been recorded yet.', $html );
	}

	public function test_diagnostics_without_results_render_only_the_form_card_with_a_footer_band(): void {
		$troubleshooting_panel = 'diagnostics';
		$troubleshooting       = array(
			'providers'         => array( 'gh' => 'GitHub' ),
			'credentials'       => array(),
			'selected_provider' => 'gh',
			'credential_id'     => '',
			'repository'        => '',
			'ran'               => false,
			'results'           => array(),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Why published releases may be skipped', $html );
		self::assertStringNotContainsString( 'troubleshooting-skipped-releases', $html );
		self::assertStringNotContainsString( 'data-ran-booster-release-observations', $html );
		self::assertStringNotContainsString( 'ran_booster_release_list_candidates', $html );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-troubleshooting-diagnostics-region"]//*[@data-ran-booster-card="troubleshooting"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-troubleshooting-results"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__results-card ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content--footed ")]/form/div[last()][contains(concat(" ", normalize-space(@class), " "), " ran-booster-card-footer ")]/button[@type="submit"])' ) );
	}

	public function test_renders_protected_provider_form_accessible_results_and_whitelist_report(): void {
		$troubleshooting_panel = 'diagnostics';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exercise a deterministic frozen JSON fixture with strict encoding errors.
		$report_json     = json_encode(
			array(
				'schema_version' => 2,
				'sections'       => array(
					'environment' => array(
						'state' => 'Included',
						'data'  => array( 'example' => '<tag> & \"quoted\"' ),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
		);
		$troubleshooting = array(
			'providers'              => array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			),
			'provider_locator_hints' => array(
				'gh' => 'owner/repository',
				'bb' => 'workspace/repository',
			),
			'credentials'            => array(
				'gh' => array(
					array(
						'id'    => 'github-private',
						'label' => 'GitHub private access',
					),
				),
				'bb' => array(
					array(
						'id'    => 'bitbucket-private',
						'label' => 'Bitbucket private access',
					),
				),
			),
			'selected_provider'      => 'bb',
			'credential_id'          => 'bitbucket-private',
			'repository'             => 'workspace/repository',
			'ran'                    => true,
			'partial'                => true,
			'partial_reason'         => 'remote_calls_exhausted',
			'report'                 => $report_json,
			'results'                => array(
				array(
					'status'      => 'pass',
					'code'        => 'local.runtime.ready',
					'message'     => 'The runtime is ready.',
					'remediation' => 'No action is required.',
				),
				array(
					'status'      => 'pass',
					'code'        => 'bb.credential.valid',
					'message'     => 'Bitbucket accepted the selected credential.',
					'remediation' => 'No action is needed.',
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="ran_booster[action]" value="run-troubleshooting"', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-run-troubleshooting"', $html );
		self::assertStringContainsString( '>Run diagnostics</button>', $html );
		self::assertStringContainsString( 'value="bb" selected="selected"', $html );
		self::assertStringContainsString( 'class="ran-booster-troubleshooting__credential"', $html );
		self::assertStringNotContainsString( 'type="text" name="ran_booster[credential_id]"', $html );
		self::assertStringContainsString( '>No saved credential (check public access)</option>', $html );
		self::assertStringContainsString( '>Bitbucket private access</option>', $html );
		self::assertStringContainsString( 'data-provider="gh" disabled="disabled" hidden', $html );
		self::assertStringContainsString( 'maxlength="512"', $html );
		self::assertStringContainsString( '>Choose a Git provider and run a health check.</p>', $html );
		self::assertStringContainsString( '<span class="ran-booster-troubleshooting__entry-title">Check credential or repository access (optional)</span>', $html );
		self::assertMatchesRegularExpression( '/<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">[^<]+<\/span>\s*<span class="ran-booster-troubleshooting__entry-description">Checks credential and repository access only\.<\/span><\/span><\/summary>/', $html );
		self::assertMatchesRegularExpression( '/<div class="ran-booster-troubleshooting__specific" data-ran-booster-ui-disclosure="troubleshooting-credential-check" data-ran-booster-ui-disclosure-density="compact">\s*<details data-ran-booster-ui-disclosure-fallback class="ran-booster-troubleshooting__disclosure ran-booster-disclosure" open>/', $html );
		self::assertStringContainsString( '>Required for private repositories.</span>', $html );
		self::assertStringContainsString( '>Without a credential, Booster only checks public repos.</span>', $html );
		foreach ( array(
			'Run full diagnostics',
			'Results below describe only this diagnostic run',
			'Start with a Git provider to run a general health check.',
			'they do not scope Push-to-Deploy delivery results',
			'This is a credential reference, not the credential secret',
			'Enter a repository only when diagnosing',
			'The active Git provider can read every credential',
			'Only install Git provider integrations you trust',
			'does not authenticate a third-party publisher',
			'Only use Git provider plugins you trust',
			'provider-notice',
			'The full check makes temporary local marker files',
		) as $removed ) {
			self::assertStringNotContainsString( $removed, $html );
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath  = new \DOMXPath( $document );
		$fields = $xpath->query( '//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__specific ")][@data-ran-booster-ui-disclosure]/details[@data-ran-booster-ui-disclosure-fallback]/div[@data-ran-booster-ui-disclosure-content][contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__fields ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $fields );
		self::assertCount( 1, $fields );
		$fields_body = $fields->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $fields_body );
		self::assertSame( 2.0, $xpath->evaluate( 'count(./p)', $fields_body ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(./p/label/span[contains(concat(" ", normalize-space(@class), " "), " description ")][normalize-space(.)="(optional)"])', $fields_body ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(./div)', $fields_body ) );
		$subline = $xpath->query( '//div[@data-ran-booster-ui-disclosure="troubleshooting-credential-check"]/details/summary/span[@data-ran-booster-ui-disclosure-heading]/span[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__entry-description ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $subline );
		self::assertCount( 1, $subline );
		$subline_node = $subline->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $subline_node );
		self::assertSame( 'Checks credential and repository access only.', trim( (string) $xpath->evaluate( 'string(.)', $subline_node ) ) );
		self::assertStringContainsString( 'placeholder="owner/repository (GitHub) or workspace/repository (Bitbucket)"', $html );
		self::assertStringContainsString( 'class="ran-booster-data-table-wrap"', $html );
		self::assertStringContainsString( '<table class="ran-booster-data-table ran-booster-data-table--rows ran-booster-troubleshooting__table">', $html );
		self::assertStringContainsString( 'class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent ran-booster-diagnostic-status ran-booster-diagnostic-status--pass"', $html );
		self::assertStringContainsString( 'data-label="Status"', $html );
		self::assertStringContainsString( 'data-label="Action"', $html );
		self::assertStringContainsString( 'aria-live="polite"', $html );
		self::assertStringContainsString( '<tbody class="ran-booster-troubleshooting__local-results">', $html );
		self::assertStringContainsString( '<tbody class="ran-booster-troubleshooting__provider-results">', $html );
		self::assertLessThan(
			strpos( $html, '<tbody class="ran-booster-troubleshooting__provider-results">' ),
			strpos( $html, '<tbody class="ran-booster-troubleshooting__local-results">' )
		);
		self::assertStringContainsString( 'for="ran-booster-troubleshooting-provider"', $html );
		self::assertStringContainsString( 'for="ran-booster-troubleshooting-credential"', $html );
		self::assertStringContainsString( 'for="ran-booster-troubleshooting-repository"', $html );
		self::assertStringContainsString( '<caption class="screen-reader-text">', $html );
		self::assertStringContainsString( 'The five-request Git provider budget was reached.', $html );
		self::assertStringContainsString( '>local.runtime.ready</code>', $html );
		self::assertStringNotContainsString( '<textarea', $html );
		self::assertStringNotContainsString( 'id="ran-booster-installation-details"', $html );

		// The form Card ends in the footer band and the results sit in their own sibling Card inside the same region.
		$region_cards = '//*[@id="ran-booster-troubleshooting-diagnostics-region"]/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-page-shell__body ")]/div[@data-ran-booster-card="troubleshooting"]';
		self::assertSame( 2.0, $xpath->evaluate( 'count(' . $region_cards . ')' ) );
		$form_content = '(' . $region_cards . ')[1]/div/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content--footed ")]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form_content . '/form[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__form ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form_content . '/form/div[last()][contains(concat(" ", normalize-space(@class), " "), " ran-booster-card-footer ")]/button[@type="submit"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $form_content . '/form//p[button])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $form_content . '//*[@id="ran-booster-troubleshooting-results"])' ) );
		$results_content = '(' . $region_cards . ')[2][contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__results-card ")]/div/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content ")]';
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $results_content . '[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content--footed ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $results_content . '/div[@id="ran-booster-troubleshooting-results"][@aria-live="polite"]/h3[normalize-space(.)="Diagnostic results"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $results_content . '//div[@class="ran-booster-collection"]/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-data-table-wrap ")]/table)' ) );
		self::assertStringContainsString( '2 checks run for Bitbucket.', $html );

		// Before a report exists the single Card still renders the empty preview, with Copy and Download unavailable.
		$troubleshooting_panel               = 'support-report';
		$troubleshooting['report_generated'] = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$empty_html = (string) ob_get_clean();
		$empty_doc  = new \DOMDocument();
		$empty_doc->loadHTML( $empty_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$empty_xpath = new \DOMXPath( $empty_doc );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//*[@data-ran-booster-card="troubleshooting"])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//textarea[@id="ran-booster-troubleshooting-report"][@readonly][@placeholder="No report generated yet."][normalize-space(.)=""])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//button[@data-copy-value-button][@disabled])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//button[@data-support-report-download][@disabled])' ) );

		$troubleshooting['report_generated'] = true;
		$troubleshooting['report_filename']  = 'ran-booster-support-20261031-120000.json';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertStringContainsString( '<textarea', $html );
		self::assertStringContainsString( 'Sanitized JSON preview', $html );
		self::assertStringContainsString( 'class="ran-booster-troubleshooting__report-field"', $html );
		self::assertStringContainsString( 'data-copy-value-button aria-label="Copy JSON report"', $html );
		self::assertStringContainsString( '<svg class="ran-booster-copy-value__icon"', $html );
		self::assertStringContainsString( 'data-copy-value-status role="status" aria-live="polite" aria-atomic="true"', $html );
		self::assertStringContainsString( 'Download JSON report', $html );
		self::assertStringContainsString( 'data-support-report-filename="ran-booster-support-20261031-120000.json"', $html );

		// One footed Card: the preview box (label, textarea, Copy icon inside the box, status) precedes the disclosure, which precedes the footer band that ends the Card with Generate then Download.
		$cls     = static fn( string $name ): string => 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-card="troubleshooting"])' ) );
		$content = '//*[@data-ran-booster-card="troubleshooting"]/div/div[' . $cls( 'ran-booster-card__content--footed' ) . ']';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $content . '/form[@data-copy-value-tools])' ) );
		$tools = $content . '/form[@data-copy-value-tools]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[last()][' . $cls( 'ran-booster-card-footer' ) . '])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[last()]/button[1][@type="submit"][normalize-space(.)="Generate diagnostic report"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[last()]/button[2][@data-support-report-download][not(@disabled)])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(' . $tools . '/div[last()]/button)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/p/label[@for="ran-booster-troubleshooting-report"]/strong[normalize-space(.)="Sanitized JSON preview"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[' . $cls( 'ran-booster-troubleshooting__report-field' ) . ']/textarea[@id="ran-booster-troubleshooting-report"][@readonly]/following-sibling::button[@data-copy-value-button][not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/p[@data-copy-value-status][@role="status"]/following-sibling::div[' . $cls( 'ran-booster-troubleshooting__support-disclosure' ) . ']/following-sibling::div[' . $cls( 'ran-booster-card-footer' ) . '])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[' . $cls( 'ran-booster-troubleshooting__support-disclosure' ) . ']//summary[normalize-space(.)="Evidence and recovery guidance"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[' . $cls( 'ran-booster-troubleshooting__results-card' ) . '])' ) );
		self::assertSame( 1, preg_match( '/<textarea[^>]*readonly[^>]*>(.*?)<\/textarea>/s', $html, $matches ) );
		self::assertArrayHasKey( 1, $matches );
		if ( ! isset( $matches[1] ) ) {
			self::fail( 'Report textarea capture is missing.' );
		}
		$preview = html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		self::assertSame( $report_json, $preview );
		self::assertSame( 2, json_decode( $preview, true, 512, JSON_THROW_ON_ERROR )['schema_version'] );
		self::assertSame( '<tag> & \"quoted\"', json_decode( $preview, true, 512, JSON_THROW_ON_ERROR )['sections']['environment']['data']['example'] );
		self::assertStringContainsString( '<summary>Evidence and recovery guidance</summary>', $html );
		self::assertStringContainsString( 'Diagnostic runs from the last hour are included automatically.', $html );
		self::assertStringContainsString( 'Logging captures Booster events only. If evidence is missing, start Logging, reproduce the problem, then generate another report. Earlier events cannot be recovered.', $html );
		self::assertStringContainsString( 'If administration cannot load, use WordPress recovery mode or your host’s support. External server logs are not collected.', $html );
		self::assertStringNotContainsString( 'Available diagnostic runs from the last hour', $html );
		self::assertStringNotContainsString( 'hosting support route', $html );
	}

	public function test_escapes_every_submitted_and_result_field(): void {
		$troubleshooting_panel = 'diagnostics';
		$canary                = '<img src=x onerror=alert(1)>';
		$troubleshooting       = array(
			'providers'         => array( 'gh" onclick="alert(1)' => $canary ),
			'credentials'       => array(
				'gh" onclick="alert(1)' => array(
					array(
						'id'    => $canary,
						'label' => $canary,
					),
				),
			),
			'selected_provider' => 'gh" onclick="alert(1)',
			'credential_id'     => $canary,
			'repository'        => $canary,
			'ran'               => true,
			'partial'           => false,
			'partial_reason'    => null,
			'report'            => $canary,
			'results'           => array(
				array(
					'status'      => 'pass',
					'code'        => $canary,
					'message'     => $canary,
					'remediation' => $canary,
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( $canary, $html );
		self::assertStringNotContainsString( '<img', $html );
		self::assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		self::assertStringContainsString( 'gh&quot; onclick=&quot;alert(1)', $html );
	}

	public function test_provider_settings_omits_profile_id_from_routine_display(): void {
		$profile_canary      = '<img src=x onerror=alert(1)>';
		$provider            = array(
			'code'             => 'fixture',
			'label'            => 'Fixture',
			'credential_kinds' => array(
				array(
					'code'               => 'fixture',
					'label'              => 'Fixture credential',
					'secret_label'       => 'Secret',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(),
			'capabilities'     => array(
				'package'     => true,
				'browse'      => true,
				'credentials' => false,
				'webhooks'    => false,
			),
		);
		$credential_profiles = array(
			array(
				'id'            => $profile_canary,
				'label'         => 'Fixture profile',
				'kind'          => 'fixture',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'constant',
				'editable'      => false,
			),
		);
		$webhook_profiles    = array();
		$secrets_path        = 'Deployment configuration';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( $profile_canary, $html );
		self::assertStringNotContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
	}

	public function test_provider_settings_omits_unsupported_credential_and_webhook_controls(): void {
		$provider            = $this->provider_without_optional_settings();
		$credential_profiles = array();
		$webhook_profiles    = array();
		$secrets_path        = '/safe/path';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'ran-booster-provider__header', $html );
		self::assertStringNotContainsString( '>Repository provider</p>', $html );
		self::assertStringContainsString( 'Repository access, integrations and connected packages.', $html );
		self::assertStringNotContainsString( 'Manage repository access, integrations and the packages connected to this site.', $html );
		self::assertStringNotContainsString( 'id="ran-booster-access-tokens-heading"', $html );
		self::assertStringNotContainsString( '>Add credential</button>', $html );
		self::assertStringNotContainsString( 'data-credential-modal="access"', $html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-secrets-heading"', $html );
		self::assertStringNotContainsString( '>Add webhook secret</button>', $html );
		self::assertStringNotContainsString( 'data-credential-modal="webhook"', $html );
		self::assertStringNotContainsString( 'ran-booster-secrets-location', $html );
	}

	public function test_provider_settings_requires_both_webhook_capability_and_scopes(): void {
		foreach (
			array(
				'capability-only' => array( true, array() ),
				'scopes-only'     => array( false, $this->webhook_scopes() ),
			) as $case
		) {
			$provider                             = $this->provider_without_optional_settings();
			$provider['capabilities']['webhooks'] = $case[0];
			$provider['webhook_scopes']           = $case[1];
			$credential_profiles                  = array();
			$webhook_profiles                     = array();
			$secrets_path                         = '/safe/path';

			$provider_view_data = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString( 'id="ran-booster-webhook-secrets-heading"', $html );
			self::assertStringNotContainsString( 'data-credential-modal="webhook"', $html );
		}
	}

	public function test_provider_settings_keeps_built_in_credential_and_webhook_controls(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
		$provider['credential_kinds']         = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_setup']            = array(
			'location'                   => 'Repository Settings → Webhooks → Add webhook',
			'event'                      => 'Push event',
			'documentation_url'          => 'https://provider.example/webhooks',
			'delivery_documentation_url' => 'https://provider.example/deliveries',
		);
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$managed_webhook_repositories         = array(
			'available'    => true,
			'owners'       => array( 'owner' ),
			'repositories' => array(
				array(
					'target'               => 'owner/example',
					'repository_id'        => 'repo-42',
					'package_count'        => 1,
					'automatic_count'      => 0,
					'package_references'   => array( 'plugin/example.php' ),
					'deployment_policies'  => array(
						'automatic' => 0,
						'manual'    => 0,
						'disabled'  => 1,
					),
					'repository_url'       => 'https://github.com/owner/example',
					'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
				),
			),
		);
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(
				array(
					'provider_code'         => 'gh',
					'repository_id'         => 'repo-42',
					'repository'            => 'owner/example',
					'label'                 => 'owner/example',
					'package_references'    => array( 'plugin/example.php' ),
					'deployment_policies'   => array(
						'automatic' => 0,
						'manual'    => 0,
						'disabled'  => 1,
					),
					'status'                => 'ready',
					'reason_codes'          => array(),
					'local_secret_coverage' => 'none',
					'eligible'              => true,
				),
			),
		);
		$secrets_path                         = '/absolute/path-secret-canary/secrets.json';
		$provider_task                        = 'repositories';
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-provider', $html );
		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$provider['code'] = $code;
			$provider_task    = 'repositories';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$rendered = (string) ob_get_clean();
			foreach ( array( 'ran-booster-access-tokens-heading', 'ran-booster-repository-integrations-heading' ) as $heading ) {
				self::assertSame( 1, preg_match( '/<section[^>]*data-ran-booster-card="provider"[^>]*aria-labelledby="' . $heading . '"/', $rendered ) );
			}
			self::assertStringNotContainsString( 'ran-booster-webhook-secrets-heading', $rendered );
			self::assertStringContainsString( 'id="ran-booster-provider-task-panel"', $rendered );

			$provider_task = 'push-to-deploy';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$push_rendered = (string) ob_get_clean();
			foreach ( array( 'ran-booster-access-tokens-heading', 'ran-booster-repository-integrations-heading', 'ran-booster-webhook-secrets-heading' ) as $heading ) {
				self::assertSame( 1, preg_match( '/<section[^>]*data-ran-booster-card="provider"[^>]*aria-labelledby="' . $heading . '"/', $push_rendered ) );
			}
		}
		$provider_task = 'push-to-deploy';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$push_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Repository access', $html );
		self::assertStringContainsString( 'Saved credentials are used for repository access.', $html );
		self::assertStringNotContainsString( 'Saved credentials can be used for repository access.', $html );
		self::assertStringNotContainsString( 'Open credential management to review saved credentials and their usage.', $html );
		self::assertStringContainsString( '>Add credential</a>', $html );
		self::assertStringContainsString( 'data-credential-modal="access"', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-management-table--access', $html );
		self::assertStringContainsString( 'id="ran-booster-webhook-secrets-heading" class="ran-booster-section__title">Webhook secrets</h4>', $push_html );
		self::assertStringContainsString( 'Webhook secrets verify repository webhook deliveries.', $push_html );
		self::assertStringContainsString(
			'data-modal="webhook" data-nonce="' . wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', (string) $provider['code'] ) ) . '">Add webhook secret</a>',
			$push_html
		);
		self::assertGreaterThan( strpos( $push_html, 'id="ran-booster-repository-integrations-heading"' ), strpos( $push_html, 'id="ran-booster-webhook-secrets-heading"' ) );
		self::assertSame( 0, substr_count( $push_html, 'Manage webhook secrets' ) );
		self::assertStringContainsString( 'id="ran-booster-repository-integrations-heading" class="ran-booster-section__title">Repository integrations</h3>', $html );
		self::assertStringNotContainsString( 'Review managed repositories and available integrations.', $html );
		self::assertSame( 1, substr_count( $html, 'ran-booster-status-summary--pending' ) );
		self::assertSame( 2, substr_count( $push_html, 'ran-booster-status-summary--pending' ) );
		self::assertStringContainsString( '<strong>Webhook secrets</strong> <span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">No secret saved</span>', $push_html );
		self::assertStringContainsString( '<strong>No credential saved</strong> <span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Not set up</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-status-dot', $html );
		self::assertStringNotContainsString( 'ran-booster-status-summary--attention', $html );
		self::assertStringNotContainsString( 'panel=status', $html );
		self::assertStringNotContainsString( 'panel=webhook-receiver', $html );
		self::assertStringContainsString( 'panel=repositories', $html );
		self::assertStringContainsString( 'panel=push-to-deploy', $html );
		self::assertStringContainsString( 'owner/example', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-list" role="list"', $html );
		self::assertStringContainsString( 'data-ran-booster-provider-repository', $html );
		self::assertStringContainsString( '<label class="screen-reader-text" for="ran-booster-provider-repository-search">Filter managed repositories</label>', $html );
		self::assertStringContainsString( 'placeholder="Filter managed repositories…" data-ran-booster-provider-repository-filter', $html );
		if ( 1 !== preg_match( '/<div class="ran-booster-collection">\s*<div class="ran-booster-provider-repository-tools ran-booster-collection__toolbar">[\s\S]*?data-ran-booster-provider-repository-count[\s\S]*?<\/div>\s*<div class="ran-booster-repository-list"/', $html ) ) {
			self::fail( 'The repository filter and count must sit in the toolbar of the same frame as the repository list.' );
		}
		self::assertStringNotContainsString( 'Search managed repositories', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__summary"', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__identity"', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__overview"', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__actions"', $html );
		self::assertStringNotContainsString( 'ran-booster-webhook-repositories__setup-link', $html );
		self::assertStringContainsString( 'Plugin · Branch · 1 package', $html );
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
		self::assertStringContainsString( '(opens in a new tab)', $html );
		self::assertStringNotContainsString( 'Push-to-Deploy URL configured', $html );
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringNotContainsString( '1 repositories', $html );
		self::assertStringNotContainsString( '0 of 1 packages Automatic', $html );
		self::assertStringNotContainsString( 'Repository identified', $html );
		self::assertStringContainsString( 'No secret', $html );
		self::assertStringNotContainsString( 'Push-to-Deploy disabled; pushes are ignored.', $html );
		self::assertStringContainsString( 'ran-booster-repository-record__management-detail--warning">No secret</span>', $html );
		self::assertStringNotContainsString( '>1 managed package</span>', $html );
		self::assertStringContainsString( 'data-webhook-target-options="owner"', $html );
		self::assertStringContainsString( 'data-webhook-target-options="repository"', $html );
		self::assertStringContainsString( '<option value="owner">owner</option>', $html );
		self::assertStringContainsString( '<option value="owner/example">owner/example</option>', $html );
		self::assertStringNotContainsString( 'assisted_repository=repo-42', $html );
		self::assertStringNotContainsString( '>Manage webhook</button>', $html );
		self::assertStringContainsString( 'Manage repository', $html );
		self::assertStringContainsString( 'panel=repositories&repository=repo-42', html_entity_decode( $html ) );
		self::assertStringNotContainsString( 'Fixture webhooks', $html );
		self::assertStringNotContainsString( 'Plugin settings', $html );
		self::assertStringNotContainsString( 'class="ran-booster-repository-record__details"', $html );
		self::assertStringNotContainsString( '>Set up in GitHub</a>', $html );
		self::assertStringContainsString( 'Add webhook secret', $html );
		self::assertStringContainsString( 'data-credential-modal="webhook"', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-management-table--webhook', $html );
		self::assertStringContainsString( 'data-webhook-secret-tools', $html );
		self::assertStringContainsString( 'data-webhook-secret-generate', $html );
		self::assertStringNotContainsString( $secrets_path, $html );
		self::assertStringContainsString( 'data-copy-value-button aria-label="Copy secret"', $html );
		self::assertStringContainsString( 'data-webhook-secret-visibility', $html );
		self::assertStringContainsString( 'minlength="32" maxlength="512"', $html );
		self::assertStringContainsString( 'aria-controls="ran-booster-webhook-secret"', $html );
		self::assertStringContainsString( 'A secure 64-character webhook secret was generated.', $html );
		self::assertStringContainsString( 'Copy the secret before saving.', $html );
		self::assertStringContainsString( 'saving it here does not create or verify the remote webhook', $html );

		$provider_task      = 'push-to-deploy';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$setup_html    = (string) ob_get_clean();
		$provider_task = 'repositories';

		self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $setup_html );
		self::assertStringContainsString( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', $setup_html );
		self::assertStringNotContainsString( 'Keep this URL reachable: do not cache, challenge or transform its requests.', $setup_html );
		self::assertStringContainsString( 'Use a unique generated secret for each repository.', $setup_html );
		self::assertStringContainsString( 'Git provider request ID in Booster Activity', $setup_html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-push-to-deploy', html_entity_decode( $setup_html ) );

		$requested_repository_id = 'repo-42';
		$provider_view_data      = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Back to repositories', $repository_html );
		self::assertStringContainsString( 'Packages (0)', $repository_html );
		self::assertStringContainsString( 'Repository summary', $repository_html );
		self::assertStringNotContainsString( 'Management history', $repository_html );
		self::assertStringNotContainsString( '#ran-booster-branch-readiness', html_entity_decode( $repository_html ) );
		self::assertStringNotContainsString( 'data-ran-booster-provider-repository-filter', $repository_html );
		self::assertSame( 0, substr_count( $repository_html, 'data-ran-booster-provider-repository' ) );
		self::assertStringNotContainsString( "\n\t\t\tManage webhook", $repository_html );

		$repository_view    = 'branch';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_branch_html = (string) ob_get_clean();
		self::assertStringContainsString( '>Push-to-Deploy</h3>', $repository_branch_html );

		$requested_repository_id = 'stale-repository';
		$provider_view_data      = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$stale_repository_html   = (string) ob_get_clean();
		$requested_repository_id = '';

		self::assertStringContainsString( 'That managed repository is no longer available.', $stale_repository_html );
		self::assertSame( 0, substr_count( $stale_repository_html, 'data-ran-booster-provider-repository' ) );

		$GLOBALS['ran_booster_admin_view_filters'] = array();
		$provider_view_data                        = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$without_add_on_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Manage webhook', $without_add_on_html );
		self::assertStringNotContainsString( 'disabled aria-disabled="true"', $without_add_on_html );
		self::assertStringNotContainsString( 'assisted_repository=', $without_add_on_html );
		self::assertStringNotContainsString( 'ran-booster-repository-record__details', $without_add_on_html );
		self::assertStringContainsString( 'Manage repository', $without_add_on_html );
		self::assertStringNotContainsString( 'Plugin settings', $without_add_on_html );

		$provider['credential_kinds']     = array();
		$has_webhook_settings             = false;
		$repository_integration_available = false;
		$public_lookup_profile            = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$without_capabilities = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-card="provider"', $without_capabilities );
	}

	public function test_release_managed_repository_is_visible_but_excluded_from_webhook_composition(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$managed_webhook_repositories         = array(
			'available'    => true,
			'owners'       => array(),
			'repositories' => array(),
		);
		$provider_repositories                = array(
			'available'    => true,
			'owners'       => array( 'owner' ),
			'repositories' => array(
				array(
					'target'               => 'owner/release-theme',
					'repository_id'        => 'release-repository-42',
					'source'               => 'release_asset',
					'package_count'        => 1,
					'automatic_count'      => 0,
					'package_references'   => array( 'release-theme' ),
					'deployment_policies'  => array(
						'automatic' => 0,
						'manual'    => 1,
						'disabled'  => 0,
					),
					'repository_url'       => 'https://github.com/owner/release-theme',
					'webhook_settings_url' => null,
					'retained_webhook'     => array(
						'evidence_available'        => true,
						'local_secret_coverage'     => 'repository',
						'branch_package_references' => array(),
					),
				),
			),
		);
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
		$secrets_path                         = '/safe/path';
		$provider_task                        = 'repositories';
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'ran-booster-repository-record--release', $html );
		self::assertStringContainsString( 'Theme · Releases · 1 package', $html );
		self::assertStringContainsString( 'Releases', $html );
		self::assertStringContainsString( 'ran-booster-repository-record__management-detail--info">Ignores pushes</span>', $html );
		self::assertStringNotContainsString( 'Local signing setup is retained for an easier return to Branch.', $html );
		self::assertStringNotContainsString( 'Pushes are ignored.', $html );
		self::assertSame( 0, substr_count( $html, 'disabled aria-disabled="true"' ) );
		self::assertStringContainsString( 'Manage repository', $html );
		self::assertStringNotContainsString( 'Review webhook cleanup', $html );
		self::assertStringNotContainsString( 'Theme settings', $html );
		self::assertStringNotContainsString( 'source_view=branch', $html );
		self::assertStringNotContainsString( '#ran-booster-branch-readiness', $html );
		self::assertStringNotContainsString( 'ran-booster-repository-record__details', $html );

		$provider_repositories['repositories'][0]['retained_webhook']['local_secret_coverage'] = 'none';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$without_evidence = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Review webhook cleanup', $without_evidence );
		self::assertStringNotContainsString( 'No matching local signing setup is saved.', $without_evidence );
		self::assertStringNotContainsString( 'Local signing setup could not be checked.', $without_evidence );
		self::assertStringNotContainsString( 'This package ignores pushes.', $without_evidence );
		self::assertStringNotContainsString( 'Pushes are ignored.', $without_evidence );
		self::assertStringNotContainsString( 'release-source', $without_evidence );
		self::assertStringContainsString( 'Theme · Releases · 1 package', $without_evidence );
		self::assertStringContainsString( 'Ignores pushes', $without_evidence );
		self::assertStringNotContainsString( 'Fixture webhooks', $without_evidence );
		self::assertStringContainsString( 'Manage repository', $without_evidence );
	}

	public function test_n5b_provider_readiness_notice_preserves_severity_content_and_guards(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_task                        = 'push-to-deploy';
		// Each reason is the shared webhook-screen sentence carrying its own one link; no trailing link follows.
		$https    = 'This site needs a <a href="[^"]*options-general\.php">public HTTPS URL</a> to receive webhooks; manual updates still work\.';
		$database = 'Webhook setup is paused while Booster&#039;s <a href="[^"]*page=ran-booster&amp;tab=troubleshooting">database storage</a> needs attention\.';
		$cases    = array(
			array( array( 'database_unavailable' ), 'https://example.test/hook', 'warning', $database ),
			array( array( 'secrets_storage_unavailable' ), 'https://example.test/hook', 'warning', 'Webhook setup is paused while <a href="[^"]*page=ran-booster-settings\#ran-booster-storage">secure credential storage</a> is unavailable; public repositories still update manually\.' ),
			array( array( 'managed_packages_unavailable' ), 'https://example.test/hook', 'warning', 'Webhook setup is paused because Booster couldn&#039;t read its <a href="[^"]*page=ran-booster-plugins">managed packages</a>\.' ),
			array( array( 'callback_requires_public_https' ), 'http://localhost/hook', 'warning', $https ),
			array( array( 'unknown-canary' ), 'https://example.test/hook', 'warning', '' ),
			// A storage failure outranks the address, whose sentence would claim manual updates still work.
			array( array( 'callback_requires_public_https', 'database_unavailable' ), 'http://example.test/hook', 'warning', $database ),
		);
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => true );
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = false;
		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$provider['code'] = $code;
			foreach ( $cases as list( $codes, $endpoint, $intent, $reason ) ) {
				$webhook_assistance_readiness = array(
					'site' => array(
						'status'       => 'blocked',
						'reason_codes' => $codes,
						'callback_url' => $endpoint,
					),
				);
				$provider_view_data           = $this->provider_view_data( get_defined_vars() );
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
				extract( $provider_view_data );
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/provider.php';
				$html = (string) ob_get_clean();
				if ( '' === $reason ) {
					self::assertMatchesRegularExpression( '~<div class="notice notice-' . $intent . ' inline ran-booster-push-deploy__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $intent . '" data-ran-booster-assistance-site-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="' . $intent . '">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Push-to-Deploy is not ready\.</p>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~', $html );
					self::assertStringNotContainsString( 'ran-wp-ui-notice__title', $html );
				} else {
					self::assertMatchesRegularExpression( '~<div class="notice notice-' . $intent . ' inline ran-booster-push-deploy__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $intent . '" data-ran-booster-assistance-site-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="' . $intent . '">\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Push-to-Deploy is not ready\.</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>' . $reason . '</p>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~', $html );
				}
				self::assertStringNotContainsString( '<strong>Push-to-Deploy is not ready.</strong>', $html );
				self::assertStringNotContainsString( 'unknown-canary', $html );
			}
		}
		unset( $GLOBALS['ran_booster_webhook_display_test_capabilities'], $GLOBALS['ran_booster_webhook_display_test_multisite'] );
		$webhook_assistance_readiness = array(
			'site' => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'database_unavailable' ),
				'callback_url' => 'https://example.test/hook',
			),
		);
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		$delivery_notices = array();
		foreach ( array( 'push-to-deploy', 'repositories' ) as $delivery_task ) {
			$provider_task = $delivery_task;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();
			if ( 'repositories' === $delivery_task ) {
				self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
				self::assertStringNotContainsString( 'Push-to-Deploy is not ready', $html );
				continue;
			}
			self::assertSame( 1, substr_count( $html, 'data-ran-booster-assistance-site-notice' ), $delivery_task );
			self::assertSame( 1, substr_count( $html, '>database storage</a>' ), $delivery_task );
			if ( 1 !== preg_match( '~<div class="notice [^"]*" data-ran-booster-assistance-site-notice.*?</svg>\s*</div>~s', $html, $notice ) ) {
				self::fail( 'The shared delivery notice is missing from ' . $delivery_task . '.' );
			}
			$delivery_notices[ $delivery_task ] = $notice[0];
			// The notice sits inside the webhook setup card ahead of its setup controls.
			if ( 1 !== preg_match( '~<section id="ran-booster-provider-task-panel".*?<div class="notice [^"]*" data-ran-booster-assistance-site-notice~s', $html, $head ) ) {
				self::fail( 'The shared delivery notice does not sit in the ' . $delivery_task . ' panel.' );
			}
			self::assertStringContainsString( 'data-ran-booster-receiver-setup', $head[0], $delivery_task );
			self::assertStringNotContainsString( 'ran-booster-webhook-endpoint', $head[0], $delivery_task );
			self::assertStringContainsString( 'notice-warning', $delivery_notices[ $delivery_task ], $delivery_task );
		}
		self::assertArrayHasKey( 'push-to-deploy', $delivery_notices );
		$provider_task = 'push-to-deploy';
		foreach ( array(
			array(
				'site' => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
			),
			array(),
		) as $readiness ) {
			$webhook_assistance_readiness = $readiness;
			$provider_view_data           = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		}
		$webhook_assistance_provider_capable = true;
		$repository_integration_available    = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		$repository_integration_available = true;
		$provider_view                    = 'credentials';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		$provider_view           = 'overview';
		$provider_task           = 'repositories';
		$requested_repository_id = 'missing';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
	}

	/**
	 * @param array<string,mixed> $readiness
	 * @param list<array<string,mixed>> $repositories
	 * @param (callable(array<string,mixed>):array<string,mixed>)|null $mutate_view_data Adjusts the projected view data before rendering.
	 * @return array<string,string> Rendered HTML per sub-panel.
	 */
	private function render_provider_panels( array $readiness, array $repositories, ?callable $mutate_view_data = null ): array {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_setup']            = array(
			'location'                   => 'Repository Settings → Webhooks → Add webhook',
			'event'                      => 'Push event',
			'documentation_url'          => 'https://provider.example/webhooks',
			'delivery_documentation_url' => 'https://provider.example/deliveries',
		);
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$webhook_assistance_readiness         = $readiness;
		$provider_repositories                = array(
			'available'    => true,
			'repositories' => $repositories,
		);
		$panels                               = array();
		foreach ( array( 'repositories', 'push-to-deploy' ) as $panel_name ) {
			$provider_task      = $panel_name;
			$provider_view_data = $this->provider_view_data( get_defined_vars() );
			// The receiver offers Automated setup only for a provider with complete webhook management.
			$provider_view_data['webhook_management'] = new class() {
				public function supports_provider( string $provider_code ): bool {
					return 'gh' === $provider_code;
				}
			};
			if ( null !== $mutate_view_data ) {
				$provider_view_data = $mutate_view_data( $provider_view_data );
			}
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$panels[ $panel_name ] = (string) ob_get_clean();
		}

		foreach ( $panels as $html ) {
			preg_match_all( '/data-ran-booster-provider-task="([a-z-]+)"/', $html, $task_values );
			self::assertSame( array(), array_diff( $task_values[1], \RAN\Admin\AdminRoutes::PROVIDER_TASKS ) );
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );
			$links = $xpath->query( '//a[contains(@class,"ran-booster-provider-task-tab")]' );
			self::assertInstanceOf( \DOMNodeList::class, $links );
			self::assertCount( count( \RAN\Admin\AdminRoutes::PROVIDER_TASKS ), $links );
			foreach ( \RAN\Admin\AdminRoutes::PROVIDER_TASKS as $index => $slug ) {
				$link = $links->item( $index );
				self::assertInstanceOf( \DOMElement::class, $link );
				self::assertStringContainsString( 'panel=' . $slug, $link->getAttribute( 'href' ) );
				// Contract: each slug is its visible label, lowercased and hyphenated.
				self::assertSame( $slug, strtolower( str_replace( ' ', '-', trim( (string) $xpath->evaluate( 'string(.)', $link ) ) ) ) );
			}
		}

		return $panels;
	}

	/** @return list<array<string,mixed>> */
	private function branch_and_release_repositories(): array {
		return array(
			array(
				'target'              => 'owner/branch-repo',
				'repository_id'       => 'branch-1',
				'source'              => 'branch',
				'package_references'  => array( 'branch/package.php' ),
				'deployment_policies' => array(
					'automatic' => 1,
					'manual'    => 0,
					'disabled'  => 0,
				),
			),
			array(
				'target'        => 'owner/release-repo',
				'repository_id' => 'release-1',
				'source'        => 'release_asset',
			),
		);
	}

	public function test_receiver_puts_automated_and_manual_setup_in_one_tabbed_card(): void {
		$ready = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
		$html  = $this->render_provider_panels( $ready, $this->branch_and_release_repositories() )['push-to-deploy'];

		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringContainsString( '<section id="ran-booster-receiver-setup" class="ran-booster-settings-section ran-booster-card ran-booster-provider-receiver" data-ran-booster-card="provider" data-ran-booster-receiver-setup><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">', $html );
		self::assertStringNotContainsString( 'Automated setup</h5>', $html );
		self::assertStringNotContainsString( 'Manual setup</h5>', $html );
		self::assertStringNotContainsString( 'Booster can set up and check a webhook', $html );
		// The panels are the native fallback: no server tab roles. The script moves them into public WordPress UI Tabs, which own the tab roles, selection and keyboard.
		self::assertStringContainsString( '<div class="ran-booster-provider-receiver__tabs" data-ran-booster-receiver-tabs data-ran-booster-receiver-tabs-label="Webhook setup">', $html );
		self::assertStringNotContainsString( 'role="tablist"', $html );
		self::assertStringNotContainsString( 'role="tab"', $html );
		self::assertStringNotContainsString( 'role="tabpanel"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-receiver-tab=', $html );
		self::assertStringContainsString( '<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated" data-ran-booster-receiver-panel-label="Automated setup">', $html );
		// The tabs script restores the fallback only before a swap; it relies on htmx never snapshotting this region.
		self::assertMatchesRegularExpression( '~id="ran-booster-provider-tasks"[^>]*hx-history="false"~', $html );
		// With JavaScript the manual panel waits hidden for the tabs; without it both panels show.
		self::assertStringContainsString( '<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual" data-ran-booster-receiver-panel-label="Manual setup">', $html );
		self::assertSame( 2, preg_match_all( '~<div class="ran-booster-provider-receiver__panel[^"]*" data-ran-booster-receiver-panel="[a-z]+" data-ran-booster-receiver-panel-label="[^"]+">~', $html ) );
		// Both panels are direct children of the tabs container, which closes after the manual panel.
		if ( 1 !== preg_match( '~<div class="ran-booster-provider-receiver__tabs"[^>]*>\s*<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated".*?</form>\s*</div>\s*<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual".*?</details></div>\s*</div>\s*</div>\s*</div></div></section>~s', $html ) ) {
			self::fail( 'The receiver panels are not the two children of the tabs container.' );
		}

		self::assertMatchesRegularExpression( '~<label for="ran-booster-receiver-repository">Repository \(required\)</label>\s*<select id="ran-booster-receiver-repository" name="repository" required~', $html );
		if ( 1 !== preg_match( '~<form class="ran-booster-provider-receiver__form" method="get" action="[^"]*">(.*?)</form>~s', $html, $form ) ) {
			self::fail( 'The automated setup form is missing.' );
		}
		self::assertStringContainsString( 'name="page" value="ran-booster"', $form[1] );
		self::assertStringContainsString( 'name="tab" value="gh"', $form[1] );
		self::assertStringContainsString( 'name="panel" value="repositories"', $form[1] );
		self::assertStringNotContainsString( 'name="repository_view"', $form[1] );
		self::assertStringContainsString( '<option value="">Choose a repository</option>', $form[1] );
		self::assertMatchesRegularExpression( '~<option value="branch-1" data-ran-booster-webhook-set="false">\s*owner/branch-repo\s*</option>~', $form[1] );
		// Owner decision (2026-11-16): releases-only repositories are listed but not selectable.
		self::assertMatchesRegularExpression( '~<option value="release-1" data-ran-booster-webhook-set="false" disabled>\s*owner/release-repo — Push-to-Deploy ineligible\s*</option>~u', $form[1] );
		self::assertStringNotContainsString( '🟢', $form[1] );
		self::assertMatchesRegularExpression( '~<button type="submit" [^>]*data-ran-booster-receiver-submit>Manage webhook</button>~', $form[1] );
		self::assertStringNotContainsString( 'Pushes are ignored', $html );

		// Order: the tabs container, the automated panel (line before the select), then the manual panel (line first) and Payload URL.
		$tabs      = (int) strpos( $html, 'data-ran-booster-receiver-tabs ' );
		$auto      = (int) strpos( $html, 'data-ran-booster-receiver-panel="automated"' );
		$auto_line = (int) strpos( $html, 'Booster can set up a Push-to-Deploy webhook for you. Choose a repository below to get started.' );
		$select    = (int) strpos( $html, '<select id="ran-booster-receiver-repository"' );
		$manual    = (int) strpos( $html, 'data-ran-booster-receiver-panel="manual"' );
		$man_line  = (int) strpos( $html, 'Generate a webhook for Push-to-Deploy manually using these values. Use a unique generated secret for each repository.' );
		$payload   = (int) strpos( $html, 'Payload URL' );
		self::assertTrue( $tabs > 0 && $tabs < $auto && $auto < $auto_line && $auto_line < $select && $select < $manual && $manual < $man_line && $man_line < $payload );
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $html );
		// The reachability sentence is a plain paragraph in the manual disclosure body: after the provider steps list, before the timeouts paragraph, never a list item; the orphan line and its Learn more link are gone from the panel top.
		self::assertStringNotContainsString( 'Keep this URL reachable', $html );
		self::assertStringNotContainsString( 'about keeping the webhook receiver URL reachable', $html );
		if ( 1 !== preg_match( '~data-ran-booster-ui-disclosure="provider-webhook-setup"[^>]*>\s*(<details[^>]*>.*?</details>)~s', $html, $disclosure ) ) {
			self::fail( 'The manual setup disclosure was not rendered.' );
		}
		$sentence = 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.';
		self::assertSame( 1, substr_count( $html, $sentence ) );
		self::assertSame( 1, substr_count( $disclosure[1], $sentence ) );
		self::assertStringContainsString( 'ran-booster-provider-disclosure__body', $disclosure[1] );
		self::assertSame( 1, preg_match( '~</ol>\s*<p>' . preg_quote( $sentence, '~' ) . '</p>\s*<p>For timeouts and failed responses~', $disclosure[1] ) );
		self::assertSame( 0, preg_match( '~<li>[^<]*Keep the webhook receiver URL reachable~', $html ) );
		self::assertGreaterThan( (int) strpos( $html, 'data-ran-booster-receiver-panel="manual"' ), (int) strpos( $html, $sentence ) );
		self::assertMatchesRegularExpression( '~data-ran-booster-receiver-panel="manual"[^>]*>\s*<p class="ran-booster-section__description">Generate a webhook for Push-to-Deploy manually using these values\.~', $html );
		self::assertMatchesRegularExpression( '~data-ran-booster-receiver-panel="automated"[^>]*>\s*<p class="ran-booster-section__description">Booster can set up a Push-to-Deploy webhook for you\. Choose a repository below to get started\.</p>\s*<form~', $html );
		// Standing guidance is plain description text, never a notice.
		if ( preg_match_all( '~<div class="notice [^"]*ran-wp-ui-notice[^"]*".*?</div>\s*(?:<svg.*?</svg>\s*)?</div>~s', $html, $notices ) ) {
			foreach ( $notices[0] as $notice_html ) {
				self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $notice_html );
				self::assertStringNotContainsString( 'do not cache, challenge or transform', $notice_html );
			}
		}
		self::assertStringContainsString( 'Updates a Branch package on this site when you push to its branch on Fixture, via a webhook trigger.', $html );
		self::assertStringNotContainsString( 'This Git provider uses one shared receiver on this site.', $html );

		$empty       = $this->render_provider_panels( $ready, array() )['push-to-deploy'];
		$unsupported = $this->render_provider_panels(
			$ready,
			$this->branch_and_release_repositories(),
			static function ( array $data ): array {
				$data['webhook_management'] = null;

				return $data;
			}
		)['push-to-deploy'];
		foreach ( array( $empty, $unsupported ) as $manual_only ) {
			self::assertStringNotContainsString( 'data-ran-booster-receiver-tabs', $manual_only );
			self::assertStringNotContainsString( 'data-ran-booster-receiver-panel', $manual_only );
			self::assertStringNotContainsString( 'hide-if-js', $manual_only );
			self::assertStringContainsString( '<div class="ran-booster-provider-receiver__panel">', $manual_only );
			self::assertStringNotContainsString( 'Automated setup', $manual_only );
			self::assertStringNotContainsString( 'data-ran-booster-receiver-submit', $manual_only );
			self::assertStringContainsString( 'Payload URL', $manual_only );
		}
	}

	public function test_receiver_marks_repositories_with_a_recorded_identified_webhook(): void {
		$ready        = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
		$with_records = static function ( array $data ): array {
			$flags = array(
				'branch-1'  => array( true, true ),
				'release-1' => array( true, false ),
			);
			foreach ( $data['repository_table_rows'] as $index => $row ) {
				$flag = $flags[ $row['repository_id'] ] ?? null;
				if ( null === $flag ) {
					continue;
				}
				$data['repository_table_rows'][ $index ]['details'] = array(
					array(
						'key'        => 'core:webhook-recorded-status',
						'label'      => 'Recorded hook status',
						'value'      => 'Configured',
						'recorded'   => $flag[0],
						'identified' => $flag[1],
					),
				);
			}

			return $data;
		};
		$html         = $this->render_provider_panels( $ready, $this->branch_and_release_repositories(), $with_records )['push-to-deploy'];

		self::assertStringContainsString( 'data-ran-booster-webhook-set="true">', $html );
		// Plain option text: no colour emoji, which option text cannot style and screen readers announce as noise.
		self::assertMatchesRegularExpression( '~<option value="branch-1" data-ran-booster-webhook-set="true">\s*owner/branch-repo — webhook set up\s*</option>~u', $html );
		self::assertMatchesRegularExpression( '~<option value="release-1" data-ran-booster-webhook-set="false" disabled>\s*owner/release-repo — Push-to-Deploy ineligible\s*</option>~u', $html );
		self::assertStringNotContainsString( '🟢', $html );
		self::assertSame( 1, substr_count( $html, ' — webhook set up' ) );
	}

	public function test_push_to_deploy_panel_leads_with_the_notice_and_holds_readiness_setup_secrets_and_activity(): void {
		$blocked = array(
			'site'         => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'callback_requires_public_https' ),
				'callback_url' => 'http://localhost:10013/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
		$panels  = $this->render_provider_panels( $blocked, $this->branch_and_release_repositories() );
		$html    = $panels['push-to-deploy'];

		self::assertGreaterThan( 0, (int) strpos( $html, 'data-ran-booster-assistance-site-notice' ) );
		self::assertLessThan( (int) strpos( $html, 'data-ran-booster-receiver-setup' ), (int) strpos( $html, 'ran-booster-push-readiness__list' ) );
		self::assertLessThan( (int) strpos( $html, 'data-ran-booster-assistance-site-notice' ), (int) strpos( $html, 'data-ran-booster-receiver-setup' ) );
		self::assertLessThan( (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ), (int) strpos( $html, 'data-ran-booster-assistance-site-notice' ) );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-standalone-link-row' ), (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ) );
		self::assertSame( 1, substr_count( $html, 'View Activity' ) );
		self::assertStringContainsString( '<p class="ran-booster-standalone-link-row"><a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">View Activity</a></p>', $html );
		self::assertGreaterThan( (int) strpos( $html, 'id="ran-booster-provider-task-panel"' ), (int) strpos( $html, 'View Activity' ) );
		self::assertStringNotContainsString( 'View Activity', $panels['repositories'] );
		self::assertStringContainsString( 'notice-warning', $html );
		self::assertStringNotContainsString( 'notice-info', $html );
		self::assertStringNotContainsString( 'Review repositories', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-task-actions', $html );
		self::assertStringNotContainsString( 'Release packages recorded', $html );
		self::assertStringNotContainsString( 'Release workflow observations', $html );
		// The site reason appears once, in the Push-to-Deploy notice only; the Webhook receiver row shows its status value.
		self::assertSame( 1, substr_count( $html, 'public HTTPS URL' ) );
		self::assertStringNotContainsString( 'public HTTPS address', $html );
		self::assertStringContainsString( 'Not ready for Git provider delivery', $html );
		if ( 1 !== preg_match( '~data-ran-booster-assistance-site-notice.*?</svg>\s*</div>~s', $html, $notice ) ) {
			self::fail( 'The notice is missing.' );
		}
		self::assertStringContainsString( 'This site needs a ', $notice[0] );
		self::assertStringNotContainsString( 'Review WordPress URLs', $html );

		$ready_html = $this->render_provider_panels(
			array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
				'repositories' => array(),
			),
			$this->branch_and_release_repositories()
		)['push-to-deploy'];
		self::assertStringNotContainsString( 'public HTTPS URL', $ready_html );
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $ready_html );
		self::assertStringContainsString( 'data-ran-booster-receiver-setup', $ready_html );
		self::assertStringContainsString( 'id="ran-booster-webhook-secrets-heading"', $ready_html );
		self::assertLessThan( (int) strpos( $ready_html, 'id="ran-booster-webhook-secrets-heading"' ), (int) strpos( $ready_html, 'data-ran-booster-receiver-setup' ) );
		self::assertLessThan( (int) strpos( $ready_html, 'ran-booster-standalone-link-row' ), (int) strpos( $ready_html, 'id="ran-booster-webhook-secrets-heading"' ) );
		self::assertSame( 1, substr_count( $ready_html, 'View Activity' ) );
	}

	public function test_provider_settings_explains_blocked_local_assisted_hook_setup(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_setup']            = array(
			'location'                   => 'Repository Settings → Webhooks → Add webhook',
			'event'                      => 'Push event',
			'documentation_url'          => 'https://provider.example/webhooks',
			'delivery_documentation_url' => 'https://provider.example/deliveries',
		);
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$managed_webhook_repositories         = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'               => 'owner/example',
					'repository_id'        => 'repo-42',
					'package_count'        => 1,
					'automatic_count'      => 1,
					'package_references'   => array( 'plugin/example.php' ),
					'deployment_policies'  => array(
						'automatic' => 1,
						'manual'    => 0,
						'disabled'  => 0,
					),
					'repository_url'       => 'https://github.com/owner/example',
					'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
				),
			),
		);
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'callback_requires_public_https' ),
				'callback_url' => 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(
				array(
					'provider_code'         => 'gh',
					'repository_id'         => null,
					'repository'            => 'owner/example',
					'deployment_policies'   => array(
						'automatic' => 1,
						'manual'    => 0,
						'disabled'  => 0,
					),
					'reason_codes'          => array( 'repository_identity_conflict' ),
					'local_secret_coverage' => 'shared',
					'eligible'              => false,
				),
			),
		);
		$secrets_path                         = '/safe/path';
		$provider_task                        = 'repositories';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringNotContainsString( 'Push-to-Deploy is not ready', $html );
		self::assertStringContainsString( 'Owner secret', $html );
		self::assertStringContainsString( 'These packages disagree about this repository&#039;s name or ID.', $html );
		self::assertStringNotContainsString( 'Review record', $html );
		self::assertStringNotContainsString( 'Managed packages for this repository disagree about its provider identity.', $html );
		self::assertStringNotContainsString( '>Manage webhook</button>', $html );
		self::assertStringNotContainsString( 'aria-describedby="ran-booster-provider-readiness-reason-0 ran-booster-provider-readiness-reason-0-site"', $html );
		self::assertStringNotContainsString( 'assisted_repository=repo-42', $html );

		$webhook_assistance_readiness['repositories'][0] = array(
			'provider_code'         => 'gh',
			'repository_id'         => 'repo-42',
			'repository'            => 'owner/example',
			'package_references'    => array( 'plugin/example.php' ),
			'deployment_policies'   => array(
				'automatic' => 1,
				'manual'    => 0,
				'disabled'  => 0,
			),
			'local_secret_coverage' => 'shared',
			'eligible'              => false,
		);
		$requested_repository_id                         = 'repo-42';
		$repository_view                                 = 'branch';
		$provider_view_data                              = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_html = (string) ob_get_clean();

		self::assertStringContainsString( '>Push-to-Deploy</h3>', $repository_html );
		self::assertStringContainsString( 'id="ran-booster-repository-webhook-site-notice"', $repository_html );
		self::assertMatchesRegularExpression( '~<p>This site needs a (?:<a href="[^"]*">)?public HTTPS URL(?:</a>)? to receive webhooks; manual updates still work\.</p>~', $repository_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-inline', $repository_html );

		$webhook_assistance_readiness = null;
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$unknown_readiness_html = (string) ob_get_clean();
		self::assertStringContainsString( '<p>Booster can&#039;t manage this webhook here.</p>', $unknown_readiness_html );
		self::assertStringNotContainsString( 'public HTTPS URL', $unknown_readiness_html );
		self::assertStringNotContainsString( 'This site is not ready to receive Git provider deliveries.', $unknown_readiness_html );
	}

	public function test_provider_branch_view_preserves_the_webhook_controls_output(): void {
		$provider                     = $this->provider_without_optional_settings();
		$credential_profiles          = array();
		$webhook_profiles             = array();
		$provider_task                = 'repositories';
		$requested_repository_id      = 'repo-42';
		$repository_view              = 'branch';
		$managed_webhook_repositories = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'             => 'owner/example',
					'repository_id'      => 'repo-42',
					'package_count'      => 1,
					'package_references' => array( 'plugin/example.php' ),
				),
			),
		);
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		// Exercise the production view callback with the controls' void rendering contract.
		$webhook_management = new class() {
			public function has_management_capability( string $provider_code ): bool {
				return 'fixture' === $provider_code;
			}

			public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): void {
				TestCase::assertSame( 'fixture', $provider_code );
				TestCase::assertSame( 'repo-42', $repository_id );
				TestCase::assertStringContainsString( 'panel=repositories', $return_url );
				TestCase::assertStringContainsString( 'repository=repo-42', $return_url );
				TestCase::assertStringNotContainsString( 'repository_view', $return_url );
				TestCase::assertTrue( $has_branch_consumer );
				TestCase::assertSame( 'owner/example', $repository );
				echo '<div data-test-webhook-controls>Webhook controls</div>';
			}
		};
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div data-test-webhook-controls>Webhook controls</div>', $html );
		self::assertStringNotContainsString( 'Repository webhook management is temporarily unavailable', $html );
	}

	public function test_repository_detail_page_contains_the_region_its_webhook_forms_target(): void {
		$provider                     = $this->provider_without_optional_settings();
		$credential_profiles          = array();
		$webhook_profiles             = array();
		$provider_task                = 'repositories';
		$requested_repository_id      = 'repo-42';
		$repository_view              = 'branch';
		$managed_webhook_repositories = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'             => 'owner/example',
					'repository_id'      => 'repo-42',
					'package_count'      => 1,
					'package_references' => array( 'plugin/example.php' ),
				),
			),
		);
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		$webhook_management = new class() {
			public function has_management_capability( string $provider_code ): bool {
				return 'fixture' === $provider_code;
			}

			public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): void {
				TestCase::assertSame( array( 'fixture', 'repo-42', true, 'owner/example' ), array( $provider_code, $repository_id, $has_branch_consumer, $repository ) );
				TestCase::assertStringContainsString( 'repository=repo-42', $return_url );
				echo '<div data-test-webhook-controls>Webhook controls</div>';
			}
		};
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		// The webhook panel's enhanced forms swap this region; without it htmx sends nothing.
		$region   = \RAN\Admin\Interaction\AdminInteractionTarget::PROVIDER_REPOSITORIES->element_id();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $region . '"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $region . '"]//div[@data-test-webhook-controls])' ) );
	}

	public function test_provider_webhooks_only_deduplicates_a_surviving_matching_panel_link(): void {
		foreach ( array( 'gh', 'bb', 'fixture' ) as $provider_code ) {
			foreach ( array( 'same', 'different', 'no_link', 'empty', 'throws', 'absent', 'no_outer', 'disabled', 'post', 'internal' ) as $mode ) {
				$provider                     = $this->provider_without_optional_settings();
				$provider['code']             = $provider_code;
				$provider['label']            = array(
					'gh'      => 'GitHub',
					'bb'      => 'Bitbucket',
					'fixture' => 'Fixture Forge',
				)[ $provider_code ];
				$credential_profiles          = array();
				$webhook_profiles             = array();
				$provider_task                = 'repositories';
				$requested_repository_id      = 'repo-42';
				$repository_view              = 'branch';
				$managed_webhook_repositories = array(
					'available'    => true,
					'repositories' => array(
						array(
							'target'             => 'owner/example',
							'repository_id'      => 'repo-42',
							'package_references' => array( 'plugin/example.php' ),
						),
					),
				);
				$provider_view_data           = $this->provider_view_data( get_defined_vars() );
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
				extract( $provider_view_data );
				$url                                = 'https://forge.example.test/owner/example/settings/hooks';
				$selected_repository_row['actions'] = 'no_outer' === $mode ? array() : array(
					'core:provider-webhooks' => array(
						'key'      => 'core:provider-webhooks',
						'label'    => 'Legacy action',
						'type'     => 'post' === $mode ? 'post' : 'link',
						'url'      => 'internal' === $mode ? 'https://example.test/admin.php' : $url,
						'disabled' => 'disabled' === $mode,
						'external' => 'internal' !== $mode,
						'hidden'   => array( '_wpnonce' => 'fixture-nonce' ),
					),
				);
				$webhook_management                 = new class( $provider_code, $mode, $url ) {
					public function __construct( private string $provider_code, private string $mode, private string $url ) {}
					public function has_management_capability( string $provider_code ): bool {
						TestCase::assertSame( $this->provider_code, $provider_code );
						return 'absent' !== $this->mode;
					}
					public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): ?string {
						TestCase::assertSame( $this->provider_code, $provider_code );
						TestCase::assertSame( 'repo-42', $repository_id );
						TestCase::assertStringContainsString( 'panel=repositories', $return_url );
						TestCase::assertStringContainsString( 'repository=repo-42', $return_url );
						TestCase::assertStringNotContainsString( 'repository_view', $return_url );
						TestCase::assertTrue( $has_branch_consumer );
						TestCase::assertSame( 'owner/example', $repository );
						if ( 'throws' === $this->mode ) {
							echo 'Discarded partial output';
							throw new \RuntimeException( 'Fixture panel failure' );
						}
						if ( 'empty' === $this->mode ) {
							echo '  ';
							return $this->url;
						}
						echo '<div data-test-webhook-controls>Retained native controls';
						$url = 'different' === $this->mode ? 'https://other.example.test/hooks' : $this->url;
						if ( 'no_link' !== $this->mode ) {
							echo '<a href="' . esc_url( $url ) . '">Panel destination</a>';
						}
						echo '</div>';
						return 'no_link' === $this->mode ? null : $url;
					}
				};
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/provider.php';
				$html = (string) ob_get_clean();
				self::assertSame( 1, substr_count( $html, 'href="' . $url . '"' ) );
				self::assertStringNotContainsString( 'Discarded partial output', $html );
				$document = new \DOMDocument();
				$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath = new \DOMXPath( $document );
				self::assertSame( in_array( $mode, array( 'no_link', 'empty', 'throws', 'absent' ), true ) ? 0.0 : 1.0, $xpath->evaluate( 'count(//div[@data-test-webhook-controls]/a)' ) );
				if ( in_array( $mode, array( 'no_link', 'empty', 'throws', 'absent', 'different' ), true ) ) {
					self::assertStringContainsString( 'Manage repo webhooks on ' . $provider['label'], $html );
					self::assertStringContainsString( '<span aria-hidden="true">↗</span>', $html );
					self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
				}
				if ( 'disabled' === $mode ) {
					self::assertStringContainsString( 'disabled aria-disabled="true">Legacy action</button>', $html );
				} elseif ( 'post' === $mode ) {
					self::assertStringContainsString( 'name="_wpnonce" value="fixture-nonce"', $html );
					self::assertStringContainsString( 'type="submit" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline">Legacy action</button>', $html );
				}
			}
		}
	}

	public function test_credential_result_notice_keeps_the_permanent_status_label_outside_its_message(): void {
		$credential_health_id    = 'fixture';
		$credential_health_label = 'Retained status label';
		foreach ( array( array( null, null ), array( 'Validation failed', null ), array( null, 'Validation complete' ) ) as list( $credential_validation_error, $credential_validation_message ) ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-credential-health.php';
			$html     = (string) ob_get_clean();
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath   = new \DOMXPath( $document );
			$regions = $xpath->query( '//*[@data-ran-booster-admin-mutation-error]' );
			self::assertNotFalse( $regions );
			self::assertCount( 1, $regions );
			$region = $regions->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $region );
			self::assertFalse( $region->hasAttribute( 'data-ran-booster-ui-notice' ) );
			self::assertSame( '-1', $region->getAttribute( 'tabindex' ) );
			// The short Health label lives in its own cell, not in the result row.
			self::assertSame( 0.0, $xpath->evaluate( 'count(./span)', $region ) );
			self::assertStringNotContainsString( 'Retained status label', $html );
			$delivery_notices = $xpath->query( './div[@data-ran-booster-ui-notice]', $region );
			self::assertNotFalse( $delivery_notices );
			self::assertCount( 1, $delivery_notices );
			$notice = $delivery_notices->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $notice );
			self::assertSame( null !== $credential_validation_error ? 'error' : 'success', $notice->getAttribute( 'data-ran-booster-ui-notice-intent' ) );
			self::assertSame( null === $credential_validation_error && null === $credential_validation_message, $notice->hasAttribute( 'hidden' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(./div[@data-ran-booster-ui-notice-content]/p[@data-ran-booster-credential-result])', $notice ) );
			$text = $xpath->evaluate( 'string(.)', $notice );
			self::assertIsString( $text );
			self::assertSame( $credential_validation_error ?? $credential_validation_message ?? '', trim( $text ) );
		}
	}

	public function test_credential_health_label_is_replaced_out_of_band_only_in_the_validation_response(): void {
		$credential_health_id    = 'fixture';
		$credential_health_label = 'Expires <soon>';
		foreach ( array( false, true ) as $credential_health_label_oob ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-credential-health-label.php';
			$html = trim( (string) ob_get_clean() );
			self::assertSame(
				'<span id="ran-booster-credential-health-fixture"' . ( $credential_health_label_oob ? ' hx-swap-oob="true"' : '' ) . '>Expires &lt;soon&gt;</span>',
				$html
			);
		}

		$controller = (string) file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Admin/ProviderProfileAdminController.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
		if ( 1 !== preg_match( '/function respond_to_htmx_credential_validation\([\s\S]*?\n\t}\n/', $controller, $m ) ) {
			self::fail( 'The credential validation HTMX response is missing.' );
		}
		$response = $m[0];
		self::assertStringContainsString( '$credential_health_label_oob   = true;', $response );
		// The result host is the primary swap; the label follows as an out-of-band fragment.
		self::assertMatchesRegularExpression( "#require [^;]+'/views/provider-credential-health\\.php';\s+require [^;]+'/views/provider-credential-health-label\\.php';#", $response );
	}

	public function test_provider_settings_shows_only_pathless_recovery_guidance_when_storage_is_unavailable(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['credential_kinds']         = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$secrets_storage_unavailable          = true;
		$provider_task                        = 'push-to-deploy';
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'secrets_storage_unavailable' ),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-provider-storage-notice', $html );
		self::assertStringContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'Webhook setup is paused while <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">secure credential storage</a> is unavailable', $html );
		self::assertStringContainsString( 'Saved credentials are unavailable.', $html );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $html );
		self::assertStringContainsString( 'Review Secure credential storage in Settings', $html );
		self::assertMatchesRegularExpression( '~<div class="notice notice-error inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-storage-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Saved credentials are unavailable\.</p>\s*</div>\s*<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]*page=ran-booster-settings#ran-booster-storage">Review Secure credential storage in Settings</a>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~', $html );
		self::assertStringNotContainsString( '<strong>Saved credentials are unavailable.</strong>', $html );
		self::assertStringNotContainsString( 'Restore the matching sidecar', $html );
		self::assertStringNotContainsString( '+ Add credential', $html );
		self::assertStringNotContainsString( '+ Add webhook secret', $html );
		self::assertStringNotContainsString( 'data-credential-modal=', $html );
		self::assertStringNotContainsString( '/absolute/path-secret-canary', $html );
	}

	public function test_provider_settings_shows_one_public_lookup_dropdown_without_aprofile_checkbox(): void {
		$provider                     = $this->provider_without_optional_settings();
		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array(
			array(
				'id'                    => 'public_lookup',
				'label'                 => 'Public lookup',
				'kind'                  => 'token',
				'configuration'         => array(),
				'configured'            => true,
				'source'                => 'file',
				'editable'              => true,
				'public_lookup_default' => true,
				'usage'                 => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			),
		);
		$public_lookup_profile        = array(
			'configured_id' => 'public_lookup',
			'stale'         => false,
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, 'id="ran-booster-public-lookup-profile"' ) );
		self::assertStringNotContainsString( 'ran-booster-provider-management-table--access', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-public-lookup-heading" class="ran-booster-section__title">Public repository lookup</h3>', $html );
		self::assertStringContainsString( 'id="ran-booster-public-lookup-profile-region"', $html );
		self::assertStringContainsString( 'data-ran-booster-admin-mutation-region="public-lookup-profile"', $html );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $html );
		self::assertStringContainsString( 'hx-target="#ran-booster-public-lookup-profile-region"', $html );
		self::assertStringContainsString( 'hx-swap="outerHTML transition:true show:none"', $html );
		self::assertStringContainsString( 'id="ran-booster-public-lookup-profile-error"', $html );
		self::assertStringNotContainsString( 'reduce Git provider rate-limit interruptions', $html );
		self::assertStringContainsString( 'Lookup credential', $html );
		self::assertStringContainsString( '>Anonymous</option>', $html );
		self::assertStringContainsString( 'Public lookup (public_lookup)', $html );
		self::assertStringContainsString( 'Use a dedicated, expiring, least-privilege credential, separate from any that can access private repositories or deployments.', $html );
		self::assertStringNotContainsString( 'Prefer a dedicated, expiring', $html );
		self::assertStringNotContainsString( 'dedicated saved credential', $html );
		self::assertStringContainsString( 'Credential guidance', $html );
		self::assertStringNotContainsString( 'The active Git provider can read every credential saved under its Git provider code', $html );
		self::assertStringContainsString( 'Deleting it returns Fixture public lookup to Anonymous', $html );
		self::assertStringContainsString( 'ran-booster-credential-self-destruct', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-disclosure ran-booster-public-lookup-profile', $html );

		$explanation_position = strpos( $html, 'Choose Anonymous, or use a saved credential to reduce rate-limit interruptions.' );
		$controls_position    = strpos( $html, 'ran-booster-public-lookup-profile__controls' );
		$guidance_position    = strpos( $html, '<div class="ran-booster-public-lookup-profile__guidance">' );
		self::assertIsInt( $explanation_position );
		self::assertIsInt( $controls_position );
		self::assertIsInt( $guidance_position );
		self::assertLessThan( $controls_position, $explanation_position );
		self::assertLessThan( $guidance_position, $controls_position );
		self::assertStringNotContainsString( '<aside', $html );
	}

	public function test_provider_settings_shows_astale_public_lookup_preference(): void {
		$provider                     = $this->provider_without_optional_settings();
		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array();
		$public_lookup_profile        = array(
			'configured_id' => 'missing_profile',
			'stale'         => true,
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Missing profile (missing_profile)', $html );
		self::assertStringContainsString( 'configured public lookup profile is missing', $html );
	}

	public function test_public_lookup_fragment_accepts_the_provider_settings_payload_directly(): void {
		$provider                    = $this->provider_without_optional_settings();
		$credential_profiles         = array();
		$public_lookup_profile       = array(
			'configured_id' => '',
			'stale'         => false,
		);
		$public_lookup_profile_error = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider-public-lookup-profile.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-public-lookup-profile-region"', $html );
		self::assertStringContainsString( '>Anonymous</option>', $html );
		self::assertStringContainsString( 'hidden', $html );
		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$provider['code'] = $code;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-public-lookup-profile.php';
			$rendered = (string) ob_get_clean();
			self::assertSame( 1, substr_count( $rendered, 'data-ran-booster-card="provider"' ) );
			self::assertStringContainsString( 'hx-target="#ran-booster-public-lookup-profile-region"', $rendered );
		}
	}

	public function test_validation_feedback_is_scoped_to_the_credential_health_cell(): void {
		$provider                                = $this->provider_without_optional_settings();
		$provider['capabilities']['credentials'] = true;
		$provider['credential_kinds']            = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles                     = array();
		foreach ( array( 'profile_one', 'profile_two' ) as $id ) {
			$credential_profiles[] = array(
				'id'            => $id,
				'label'         => $id,
				'kind'          => 'token',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'file',
				'editable'      => true,
				'usage'         => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
				'expiry_status' => array( 'badge_label' => 'Expiry unknown' ),
			);
		}
		$webhook_profiles               = array();
		$provider_view                  = 'credentials';
		$credential_validation_feedback = array(
			'provider' => 'fixture',
			'id'       => 'profile_one',
			'message'  => null,
			'error'    => 'Rejected <unsafe>',
		);
		$provider_view_data             = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html     = (string) ob_get_clean();
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath  = new \DOMXPath( $dom );
		$first  = $xpath->query( '//*[@id="ran-booster-credential-validation-error-profile_one"]' );
		$second = $xpath->query( '//*[@id="ran-booster-credential-validation-error-profile_two"]' );
		$health = $xpath->query( '//tbody/tr[@class="ran-booster-provider-management-table__result"][not(@hidden)]/td[@colspan="6"][@class="ran-booster-provider-management-table__result-cell"]/*[@id="ran-booster-credential-validation-error-profile_one"]' );
		$hidden = $xpath->query( '//tbody/tr[@class="ran-booster-provider-management-table__result"][@hidden]/td/*[@id="ran-booster-credential-validation-error-profile_two"]' );
		$label  = $xpath->query( '//td[@data-label="Health"]/span[@id="ran-booster-credential-health-profile_one"]' );
		self::assertInstanceOf( \DOMNodeList::class, $first );
		self::assertInstanceOf( \DOMNodeList::class, $second );
		self::assertInstanceOf( \DOMNodeList::class, $health );
		self::assertCount( 1, $first );
		self::assertCount( 1, $second );
		self::assertCount( 1, $health );
		self::assertInstanceOf( \DOMNodeList::class, $hidden );
		self::assertCount( 1, $hidden );
		self::assertInstanceOf( \DOMNodeList::class, $label );
		self::assertCount( 1, $label );
		self::assertSame( 'Expiry unknown', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-health-profile_one"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//td[@data-label="Health"]//*[@data-ran-booster-admin-mutation-error])' ) );
		self::assertStringNotContainsString( 'Expiry unknown', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_one"])' ) );
		self::assertStringContainsString( 'Rejected <unsafe>', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_one"])' ) );
		self::assertStringNotContainsString( 'Rejected', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_two"])' ) );
		self::assertStringContainsString( 'Rejected &lt;unsafe&gt;', $html );
		self::assertSame( 1, substr_count( $html, 'Rejected &lt;unsafe&gt;' ) );
		self::assertSame( 2, substr_count( $html, 'data-ran-booster-credential-validation' ) );

		$credential_validation_feedback = array(
			'provider' => 'fixture',
			'id'       => 'profile_one',
			'message'  => 'Validation succeeded.',
			'error'    => null,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$success_html = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $success_html, 'Validation succeeded.' ) );
		self::assertStringNotContainsString( 'Rejected &lt;unsafe&gt;', $success_html );

		$credential_validation_feedback['provider'] = 'another-provider';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$other_provider_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Validation succeeded.', $other_provider_html );
	}

	public function test_provider_settings_show_usage_links_and_credential_deletion_modal(): void {
		$provider = $this->provider_without_optional_settings();

		$provider['capabilities']['credentials'] = true;

		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array(
			array(
				'id'                    => 'profile_one',
				'label'                 => 'Profile one',
				'kind'                  => 'token',
				'configuration'         => array(),
				'configured'            => true,
				'source'                => 'file',
				'editable'              => true,
				'public_lookup_default' => true,
				'usage'                 => array(
					'available' => true,
					'total'     => 3,
					'packages'  => array(
						array(
							'type'         => 'plugin',
							'identifier'   => 'example/example.php',
							'display_name' => 'Example Plugin',
							'installed'    => true,
							'edit_url'     => 'admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
						),
						array(
							'type'         => 'theme',
							'identifier'   => 'example-theme',
							'display_name' => 'Example Theme',
							'installed'    => true,
							'edit_url'     => 'admin.php?page=ran-booster-themes&package=example-theme',
						),
						array(
							'type'         => 'theme',
							'identifier'   => 'missing-theme',
							'display_name' => 'missing-theme',
							'installed'    => false,
							'edit_url'     => null,
						),
					),
				),
			),
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';
		$provider_view                = 'credentials';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<details class="ran-booster-usage-disclosure">', $html );
		self::assertStringContainsString( '<summary>3 packages</summary>', $html );
		self::assertStringNotContainsString( 'Back to Fixture overview', $html );
		$this->assert_flat_profile_layout( $html );
		self::assertStringContainsString( 'id="ran-booster-provider-profile-region"', $html );
		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Credentials</h2>', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="validate-access-profile"', $html );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $html );
		self::assertStringContainsString( 'hx-target="#ran-booster-credential-validation-error-profile_one"', $html );
		self::assertStringContainsString( 'id="ran-booster-credential-validation-error-profile_one"', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins&amp;package=example%2Fexample.php', $html );
		self::assertStringContainsString( 'page=ran-booster-themes&amp;package=example-theme', $html );
		self::assertStringContainsString( '(not installed)', $html );
		self::assertStringContainsString( 'ran-booster-open-delete-credential-modal', $html );
		self::assertStringContainsString( 'data-usage-total="3"', $html );
		self::assertStringContainsString( 'data-usage-listed="3"', $html );
		self::assertStringContainsString( 'data-usage-template="ran-booster-delete-credential-usage-0"', $html );
		self::assertStringContainsString( 'data-public-lookup-default="1"', $html );
		self::assertStringContainsString( 'data-credential-delete-modal', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-delete-access-modal-description"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="delete-access-profile"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertSame( 3, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 3, substr_count( $html, 'hx-select="#ran-booster-provider-profile-region"' ) );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-access-profile-error"', $html );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-swap-access-profile-error"', $html );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-delete-access-profile-error"', $html );
		self::assertStringContainsString( 'core:save-access-profile', html_entity_decode( $html, ENT_QUOTES, 'UTF-8' ) );
		self::assertStringContainsString( 'data-delete-credential-confirm>Delete</button>', $html );
		self::assertStringContainsString( 'Deleting it returns Fixture public lookup to Anonymous', $html );
		self::assertStringContainsString( 'Connected packages', $html );
		self::assertStringContainsString( 'ran-booster-delete-credential-package-list', $html );
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+<a class="ran-booster-delete-credential-package-link" href="admin\.php\?page=ran-booster-plugins&amp;package=example%2Fexample\.php">Example Plugin<\/a>/',
			$html
		);
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+<a class="ran-booster-delete-credential-package-link" href="admin\.php\?page=ran-booster-themes&amp;package=example-theme">Example Theme<\/a>/',
			$html
		);
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+ran-booster-delete-credential-package-link--unavailable">missing-theme \(not installed\)<\/span>/',
			$html
		);
		self::assertStringNotContainsString( 'Plugin: example/example.php', $html );
		self::assertStringNotContainsString( 'Theme: missing-theme', $html );
		self::assertStringNotContainsString( 'Before deleting a credential', $html );
		self::assertStringNotContainsString( 'Return here and delete the credential after its usage reaches zero.', $html );
	}

	public function test_provider_settings_block_deletion_when_usage_cannot_be_verified(): void {
		$provider                     = $this->provider_without_optional_settings();
		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array(
			array(
				'id'            => 'profile_one',
				'label'         => 'Profile one',
				'kind'          => 'token',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'file',
				'editable'      => true,
				'usage'         => array(
					'available' => false,
					'total'     => null,
					'packages'  => array(),
				),
			),
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';
		$provider_view                = 'credentials';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Usage unavailable', $html );
		self::assertStringContainsString( 'disabled="disabled"', $html );
	}

	public function test_webhook_security_notice_preserves_content_and_provider_guards(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_task                        = 'push-to-deploy';
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		foreach ( array( 'gh', 'bb', 'other' ) as $provider_code ) {
			$provider_view_data['provider']['code'] = $provider_code;
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			$webhook_operations_url = 'https://example.test/guide?one=1&two="safe"';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $html );
			self::assertStringNotContainsString( 'notice-info', $html );
			self::assertSame( 1, substr_count( $html, 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.' ) );
			self::assertStringNotContainsString( 'Keep this URL reachable: do not cache, challenge or transform its requests.', $html );
			self::assertStringNotContainsString( 'about keeping the webhook receiver URL reachable', $html );
			self::assertStringNotContainsString( 'notice-warning', $html );
			// The troubleshooting sentence and the operations guide moved into the manual setup disclosure (inline when the provider has no setup metadata).
			$guidance = 1 === preg_match( '~data-ran-booster-ui-disclosure="provider-webhook-setup"[^>]*>\s*(<details.*?</details>)~s', $html, $disclosure ) ? $disclosure[1] : $html;
			self::assertStringContainsString( 'For timeouts and failed responses, compare Git provider delivery history with the Git provider request ID in Booster Activity.', $guidance );
			self::assertMatchesRegularExpression( '~<a href="https://example\.test/guide\?one=1&amp;two=&quot;safe&quot;" target="_blank" rel="noopener noreferrer">Read the webhook operations guide <span aria-hidden="true">~', $guidance );
			self::assertSame( 1, substr_count( $html, 'Read the webhook operations guide' ) );
			self::assertSame( 1, substr_count( $html, 'Git provider request ID in Booster Activity' ) );
		}
		$provider_task = 'repositories';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
		$provider_task                        = 'push-to-deploy';
		$provider['capabilities']['webhooks'] = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
		$provider['capabilities']['webhooks'] = true;
		$repository_integration_available     = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
		$repository_integration_available = true;
		$provider_view                    = 'credentials';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
	}

	public function test_provider_task_navigation_selects_status_setup_and_empty_repositories(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'bb';
		$provider['label']                    = 'Bitbucket';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_setup']            = array(
			'location'                   => 'Repository settings → Webhooks',
			'event'                      => 'Repository push',
			'documentation_url'          => 'https://provider.example/bitbucket-webhooks',
			'delivery_documentation_url' => 'https://provider.example/bitbucket-deliveries',
		);
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$managed_webhook_repositories         = array(
			'available'    => true,
			'repositories' => array(),
		);
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/bb',
			),
			'repositories' => array(),
		);
		$provider_repositories                = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'                    => 'workspace/partial',
					'repository_id'             => 'partial-1',
					'source'                    => 'mixed',
					'package_references'        => array( 'branch/package.php', 'release/package.php' ),
					'package_summaries'         => array(
						array(
							'type'              => 'plugin',
							'identifier'        => 'branch/package.php',
							'display_name'      => 'Branch package',
							'settings_url'      => 'https://example.test/branch-package',
							'source'            => 'branch',
							'source_revision'   => 1,
							'branch'            => 'main',
							'subdirectory'      => '',
							'deployment_policy' => 'manual',
						),
					),
					'package_summaries_omitted' => 1,
				),
			),
		);

		$provider_task      = 'repositories';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$default_html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-provider-tasks"', $default_html );
		self::assertStringContainsString( 'data-ran-booster-ui-navigation="thin"', $default_html );
		self::assertStringContainsString( 'hx-target="#ran-booster-provider-task-panel"', $default_html );
		self::assertStringContainsString( 'hx-select="#ran-booster-provider-task-panel"', $default_html );
		self::assertStringContainsString( 'hx-swap="outerHTML transition:false show:none"', $default_html );
		self::assertStringContainsString( 'hx-push-url="true"', $default_html );
		self::assertStringContainsString( 'hx-history="false"', $default_html );
		self::assertStringContainsString( 'hx-sync="this:replace"', $default_html );
		self::assertSame( 2, substr_count( $default_html, 'hx-get="admin.php?page=ran-booster&amp;tab=bb&amp;panel=' ) );
		self::assertSame( 3, substr_count( $default_html, 'data-ran-booster-provider-task="' ) );
		self::assertSame( 1, substr_count( $default_html, 'hx-boost="true"' ) );
		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$dom->loadHTML( $default_html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$xpath      = new \DOMXPath( $dom );
		$task_links = $xpath->query( '//ul[contains(concat(" ", normalize-space(@class), " "), " filter-links ")]/li/a[@data-ran-booster-provider-task]' );
		self::assertInstanceOf( \DOMNodeList::class, $task_links );
		self::assertSame( 2, $task_links->length );
		self::assertStringContainsString( 'data-ran-booster-provider-task-progress', $default_html );
		self::assertStringContainsString( 'data-ran-booster-provider-task-error', $default_html );
		self::assertMatchesRegularExpression(
			'/<nav class="ran-booster-provider-task-tabs"[\s\S]+data-ran-booster-provider-task-progress[\s\S]+<\/nav>/',
			$default_html
		);
		self::assertMatchesRegularExpression(
			'/panel=repositories"[^>]+data-ran-booster-provider-task="repositories"[^>]+aria-current="page">Repositories<\/a>/',
			$default_html
		);
		self::assertStringNotContainsString( 'panel=status', $default_html );
		self::assertStringNotContainsString( 'panel=webhook-receiver', $default_html );
		self::assertStringNotContainsString( 'id="ran-booster-provider-status-heading"', $default_html );
		self::assertStringNotContainsString( 'Release packages recorded', $default_html );
		self::assertStringNotContainsString( 'workflows need review', $default_html );
		self::assertStringNotContainsString( 'Repository hooks', $default_html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-instructions-heading"', $default_html );

		$provider_task      = 'push-to-deploy';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$setup_html = (string) ob_get_clean();

		// Only the task navigation is boosted; the manual setup disclosure carries no internal link.
		self::assertSame( 1, substr_count( $setup_html, 'hx-boost="true"' ) );
		self::assertMatchesRegularExpression(
			'/id="ran-booster-provider-task-tab-push-to-deploy"[^>]+panel=push-to-deploy"[^>]+data-ran-booster-provider-task="push-to-deploy"[^>]+aria-current="page">Push-to-Deploy<\/a>/',
			$setup_html
		);
		self::assertStringContainsString( 'aria-labelledby="ran-booster-provider-task-tab-push-to-deploy"', $setup_html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-instructions-heading"', $setup_html );
		self::assertStringContainsString( 'Updates a Branch package on this site when you push to its branch on Bitbucket, via a webhook trigger.', $setup_html );
		self::assertStringNotContainsString( 'This Git provider uses one shared receiver on this site.', $setup_html );
		self::assertStringContainsString( 'id="ran-booster-webhook-secrets-heading"', $setup_html );
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure="provider-push-readiness"', $setup_html );
		self::assertStringContainsString( '<span data-ran-booster-ui-disclosure-heading="h4">Readiness</span>', $setup_html );
		self::assertStringContainsString( '<span class="ran-booster-push-readiness-disclosure__summary">No webhook secret yet</span>', $setup_html );
		self::assertStringNotContainsString( 'Manage repositories', $setup_html );
		self::assertStringContainsString( 'panel=repositories', $setup_html );
		self::assertStringContainsString( 'Payload URL', $setup_html );
		self::assertStringContainsString( 'application/json', $setup_html );
		self::assertStringContainsString( 'Repository push', $setup_html );
		self::assertStringContainsString( 'Open Bitbucket instructions', $setup_html );
		self::assertStringContainsString( 'Detailed manual setup and troubleshooting', $setup_html );
		self::assertStringNotContainsString( 'Choose a webhook secret', $setup_html );
		self::assertStringNotContainsString( 'Manage webhook automatically', $setup_html );
		self::assertStringNotContainsString( 'enable Automatic from package settings', $setup_html );
		self::assertStringNotContainsString( 'GitHub', $setup_html );

		$provider_task         = 'repositories';
		$provider_repositories = array(
			'available'    => true,
			'repositories' => array(),
		);
		$provider_view_data    = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repositories_html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $repositories_html, 'hx-boost="true"' ) );
		self::assertMatchesRegularExpression(
			'/panel=repositories"[^>]+data-ran-booster-provider-task="repositories"[^>]+aria-current="page">Repositories<\/a>/',
			$repositories_html
		);
		self::assertStringContainsString( '<h4 id="ran-booster-managed-webhook-repositories-heading" class="ran-booster-section__title">Managed repositories</h4>', $repositories_html );
		self::assertStringContainsString( 'No managed Bitbucket repositories are available yet.', $repositories_html );
		self::assertStringContainsString( 'page=ran-booster-plugins-create&amp;provider=bb', $repositories_html );
		self::assertStringContainsString( '>Install a plugin</a>', $repositories_html );
		self::assertStringContainsString( 'page=ran-booster-themes-create&amp;provider=bb', $repositories_html );
		self::assertStringContainsString( '>Install a theme</a>', $repositories_html );
		self::assertStringNotContainsString( 'Assisted Hooks', $repositories_html );
		self::assertStringNotContainsString( 'GitHub', $repositories_html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_provider_repositories_keeps_incomplete_inventory_warning_and_omits_removed_status_counts(): void {
		$provider              = $this->provider_without_optional_settings();
		$credential_profiles   = array();
		$webhook_profiles      = array();
		$provider_task         = 'repositories';
		$provider_repositories = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'                    => 'owner/releases',
					'repository_id'             => 'release-42',
					'source'                    => 'release_asset',
					'package_references'        => array( 'first/plugin.php', 'second/plugin.php' ),
					'package_summaries'         => array(
						array(
							'type'              => 'plugin',
							'identifier'        => 'first/plugin.php',
							'display_name'      => 'First plugin',
							'settings_url'      => 'https://example.test/first',
							'source'            => 'release_asset',
							'source_revision'   => 1,
							'branch'            => '',
							'subdirectory'      => '',
							'deployment_policy' => 'manual',
						),
					),
					'package_summaries_omitted' => 1,
				),
			),
		);
		$provider_view_data    = $this->provider_view_data( get_defined_vars() );
		self::assertTrue( $provider_view_data['repository_inventory_available'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $provider_view_data );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Package inventory incomplete', $html );
		self::assertStringNotContainsString( 'Release packages recorded', $html );
		self::assertStringNotContainsString( 'Release workflow observations', $html );
		self::assertStringNotContainsString( '0 workflows need review', $html );
		self::assertStringNotContainsString( 'observation shown needs review', $html );
		self::assertStringNotContainsString( 'observations shown need review', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_provider_repository_detail_keeps_supplied_workflow_observation_while_overview_omits_status_counts(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_repositories                = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'            => 'owner/release',
					'repository_id'     => 'release-42',
					'source'            => 'release_asset',
					'package_summaries' => array(
						array(
							'type'              => 'plugin',
							'identifier'        => 'release/plugin.php',
							'display_name'      => 'Release plugin',
							'settings_url'      => 'https://example.test/release-settings',
							'source'            => 'release_asset',
							'source_revision'   => 1,
							'branch'            => '',
							'subdirectory'      => '',
							'deployment_policy' => 'manual',
						),
					),
					'retained_webhook'  => array(
						'evidence_available'        => true,
						'local_secret_coverage'     => 'repository',
						'branch_package_references' => array(),
					),
				),
			),
		);
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_provider_repository_rows'][] = static function ( array $rows ): array {
			$rows['release-42']['details'][] = array(
				'key'            => 'fixture:workflow-review',
				'label'          => 'Workflow observation',
				'value'          => 'Review retained workflow',
				'tone'           => 'warning',
				'category'       => 'release_workflow',
				'review_summary' => true,
			);
			return $rows;
		};
		$provider_task      = 'push-to-deploy';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$push_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Release packages recorded', $push_html );
		self::assertStringNotContainsString( 'Release workflow observations', $push_html );
		self::assertStringNotContainsString( '0 workflows need review', $push_html );
		self::assertSame( 1, substr_count( $push_html, 'View Activity' ) );

		$provider_task           = 'repositories';
		$requested_repository_id = 'release-42';
		$provider_view_data      = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Review retained workflow', $repository_html );
		self::assertStringContainsString( 'https://example.test/release-settings', $repository_html );
		self::assertStringNotContainsString( 'Back to repositories', $repository_html );
	}

	public function test_provider_repositories_distinguishes_empty_unavailable_and_partial_inventory(): void {
		foreach ( array( true, false ) as $available ) {
			$provider                             = $this->provider_without_optional_settings();
			$provider['capabilities']['webhooks'] = true;
			$provider['webhook_scopes']           = $this->webhook_scopes();
			$credential_profiles                  = array();
			$webhook_profiles                     = array();
			$provider_repositories                = array(
				'available'    => $available,
				'repositories' => array(),
			);
			$provider_task                        = 'repositories';
			$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$repositories_html = (string) ob_get_clean();
			self::assertSame( ! $available, str_contains( $repositories_html, 'Managed repository status is temporarily unavailable.' ) );
			self::assertStringNotContainsString( 'Repository inventory is unavailable; shown records may be incomplete.', $repositories_html );

			$provider_task      = 'push-to-deploy';
			$provider_view_data = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$push_html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'Release packages recorded', $push_html );
			self::assertStringNotContainsString( 'workflows need review', $push_html );
			self::assertStringNotContainsString( 'Repository hooks', $push_html );
			self::assertStringContainsString( 'Readiness not assessed', $push_html );
			self::assertStringNotContainsString( 'Repository inventory is unavailable; shown records may be incomplete.', $push_html );
		}
	}

	public function test_provider_repositories_shows_incomplete_inventory_note_with_saved_records_even_without_webhooks(): void {
		foreach ( array( true, false ) as $webhooks_capable ) {
			$provider                             = $this->provider_without_optional_settings();
			$provider['capabilities']['webhooks'] = $webhooks_capable;
			$provider['webhook_scopes']           = $webhooks_capable ? $this->webhook_scopes() : array();
			$credential_profiles                  = array();
			$webhook_profiles                     = array();
			$provider_repositories                = array(
				'available'    => false,
				'repositories' => array(
					array(
						'target'              => 'owner/saved-record',
						'repository_id'       => 'saved-1',
						'source'              => 'branch',
						'package_references'  => array( 'saved/saved.php' ),
						'automatic_count'     => 0,
						'deployment_policies' => array(
							'automatic' => 0,
							'manual'    => 1,
							'disabled'  => 0,
						),
					),
				),
			);
			$provider_task                        = 'repositories';
			$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'owner/saved-record', $html );
			self::assertStringContainsString( 'Repository inventory is unavailable; shown records may be incomplete.', $html );
			self::assertStringNotContainsString( 'Managed repository status is temporarily unavailable.', $html );
			self::assertLessThan( (int) strpos( $html, 'ran-booster-collection' ), (int) strpos( $html, 'Repository inventory is unavailable; shown records may be incomplete.' ) );
		}
	}

	public function test_receiver_manual_guidance_keeps_external_links_without_an_internal_repositories_link(): void {
		$providers = array(
			'gh'      => array( 'GitHub', 'https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks#creating-a-repository-webhook', 'https://docs.github.com/en/webhooks/testing-and-troubleshooting-webhooks/viewing-webhook-deliveries' ),
			'bb'      => array( 'Bitbucket', 'https://support.atlassian.com/bitbucket-cloud/docs/manage-webhooks/', 'https://support.atlassian.com/bitbucket-cloud/docs/troubleshoot-webhooks/' ),
			'fixture' => array( 'Fixture Forge', 'https://forge.example.test/setup', 'https://forge.example.test/deliveries' ),
		);
		foreach ( $providers as $code => list( $label, $documentation_url, $delivery_url ) ) {
			foreach ( array( 'distinct', 'same', 'absent' ) as $state ) {
				$provider                             = $this->provider_without_optional_settings();
				$provider['code']                     = $code;
				$provider['label']                    = $label;
				$provider['capabilities']['webhooks'] = true;
				$provider['webhook_scopes']           = $this->webhook_scopes();
				$provider['webhook_setup']            = 'absent' === $state ? null : array(
					'location'                   => 'Repository settings',
					'event'                      => 'Push',
					'documentation_url'          => $documentation_url,
					'delivery_documentation_url' => 'same' === $state ? $documentation_url : $delivery_url,
				);
				$payload_url                          = 'https://example.com/wp-json/ran-booster/v1/webhooks/' . $code;
				$provider_view_data                   = $this->provider_view_data(
					array(
						'provider'                     => $provider,
						'credential_profiles'          => array(),
						'webhook_profiles'             => array(),
						'provider_task'                => 'push-to-deploy',
						'webhook_assistance_readiness' => array(
							'site' => array(
								'status'       => 'ready',
								'reason_codes' => array(),
								'callback_url' => $payload_url,
							),
						),
					)
				);
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
				extract( $provider_view_data );
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/provider.php';
				$html     = (string) ob_get_clean();
				$document = new \DOMDocument();
				$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath = new \DOMXPath( $document );
				// The manual setup disclosure no longer carries a Manage repositories link; without provider guidance the standalone link remains.
				$links = $xpath->query( '//a[normalize-space(.)="Manage repositories"]' );
				self::assertNotFalse( $links );
				self::assertCount( 'absent' === $state ? 1 : 0, $links );
				self::assertSame( 0.0, $xpath->evaluate( 'count(//details//a[normalize-space(.)="Manage repositories"])' ) );
				if ( 'absent' === $state ) {
					$link = $links->item( 0 );
					self::assertInstanceOf( \DOMElement::class, $link );
					self::assertSame( '', $link->getAttribute( 'class' ) );
					self::assertSame( $provider_view_data['task_urls']['repositories'], $link->getAttribute( 'href' ) );
					self::assertSame( $provider_view_data['task_request_urls']['repositories'], $link->getAttribute( 'hx-get' ) );
					self::assertSame( 'true', $link->getAttribute( 'hx-boost' ) );
					self::assertSame( '#ran-booster-provider-task-panel', $xpath->evaluate( 'string(ancestor::*[@id="ran-booster-provider-tasks"]/@hx-target)', $link ) );
					self::assertSame( '', $link->getAttribute( 'target' ) );
					self::assertSame( 0.0, $xpath->evaluate( 'count(.//span[@aria-hidden="true"])', $link ) );
				}
				self::assertSame( 'absent' === $state ? 0.0 : 1.0, $xpath->evaluate( 'count(//details[summary[normalize-space(.)="Detailed manual setup and troubleshooting"]][not(@open)])' ) );
				self::assertSame( 'absent' === $state ? 0.0 : 1.0, $xpath->evaluate( 'count(//a[@href="' . $documentation_url . '"])' ) );
				self::assertSame( 'distinct' === $state ? 1.0 : 0.0, $xpath->evaluate( 'count(//a[starts-with(normalize-space(.),"Delivery troubleshooting")])' ) );
				$external = $xpath->query( '//details//a[@target="_blank"]' );
				self::assertNotFalse( $external );
				self::assertCount( 'absent' === $state ? 0 : ( 'same' === $state ? 2 : 3 ), $external );
				foreach ( $external as $anchor ) {
					self::assertInstanceOf( \DOMElement::class, $anchor );
					self::assertSame( '', $anchor->getAttribute( 'class' ) );
					self::assertSame( 'noopener noreferrer', $anchor->getAttribute( 'rel' ) );
					self::assertSame( '↗', $xpath->evaluate( 'string(.//span[@aria-hidden="true"])', $anchor ) );
					self::assertSame( ' (opens in a new tab)', $xpath->evaluate( 'string(.//span[@class="screen-reader-text"])', $anchor ) );
				}
				$url_tools = '//span[@class="ran-booster-webhook-url"][@data-copy-value-tools]';
				$url_copy  = $url_tools . '/button[@data-copy-value-button]';
				self::assertSame( $payload_url, $xpath->evaluate( 'string(' . $url_tools . '/input[@data-copy-value][@readonly]/@value)' ) );
				self::assertSame( 1.0, $xpath->evaluate( 'count(' . $url_copy . '[@type="button"])' ) );
				self::assertSame( 'Copy payload URL', $xpath->evaluate( 'string(' . $url_copy . '/@aria-label)' ) );
				self::assertSame( 'Copy payload URL', $xpath->evaluate( 'string(' . $url_copy . '/@title)' ) );
				self::assertSame( '', $xpath->evaluate( 'normalize-space(' . $url_copy . ')' ) );
				self::assertSame( 2.0, $xpath->evaluate( 'count(' . $url_copy . '/svg[@aria-hidden="true"][@focusable="false"])' ) );
				self::assertSame( 1.0, $xpath->evaluate( 'count(' . $url_tools . '/span[@data-copy-value-status][@role="status"][@aria-live="polite"][@aria-atomic="true"])' ) );
				self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $html );
				self::assertStringContainsString( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', $html );
				self::assertStringNotContainsString( 'Keep this URL reachable: do not cache, challenge or transform its requests.', $html );
			}
		}
	}

	public function test_receiver_route_does_not_offer_setup_without_normalizer(): void {
		$provider              = $this->provider_without_optional_settings();
		$credential_profiles   = array();
		$webhook_profiles      = array();
		$provider_repositories = array(
			'available'    => false,
			'repositories' => array(),
		);
		$provider_task         = 'push-to-deploy';
		$provider_view_data    = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'aria-labelledby="ran-booster-provider-task-tab-push-to-deploy"', $html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-instructions-heading"', $html );
		self::assertStringContainsString( 'Push-to-Deploy guidance is unavailable for this provider.', $html );
		self::assertStringNotContainsString( 'Payload URL', $html );
		self::assertSame( 1, substr_count( $html, 'View Activity' ) );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-standalone-link-row' ), (int) strpos( $html, 'Push-to-Deploy guidance is unavailable for this provider.' ) );
	}

	public function test_webhook_secret_management_uses_provider_neutral_inventory_and_actions(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'bb';
		$provider['label']                    = 'Bitbucket';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array(
			array(
				'id'         => 'workspace-hook',
				'label'      => 'Workspace hook',
				'scope'      => 'owner',
				'target'     => 'workspace',
				'configured' => true,
				'editable'   => true,
				'usage'      => array(
					'available'    => true,
					'total'        => 2,
					'repositories' => array( 'workspace/one', 'workspace/two' ),
				),
			),
			array(
				'id'         => 'repository-hook',
				'label'      => 'Repository hook',
				'scope'      => 'repository',
				'target'     => 'workspace/one',
				'configured' => true,
				'editable'   => true,
				'usage'      => array(
					'available'    => true,
					'total'        => 1,
					'repositories' => array( 'workspace/one' ),
				),
			),
		);
		$managed_webhook_repositories         = array(
			'available'    => true,
			'owners'       => array( 'workspace', 'other-workspace' ),
			'repositories' => array(
				array( 'target' => 'workspace/one' ),
				array( 'target' => 'workspace/two' ),
			),
		);
		$provider_view                        = 'signing-secrets';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		// Every emitted view selector must be a real route.
		preg_match_all( '/[?&;](?:amp;)?view=([a-z-]+)|name="view" value="([a-z-]+)"/', $html, $emitted, PREG_SET_ORDER );
		self::assertNotEmpty( $emitted );
		foreach ( $emitted as $match ) {
			self::assertContains( ( $match[1] ?? '' ) !== '' ? $match[1] : ( $match[2] ?? '' ), \RAN\Admin\AdminRoutes::PROVIDER_VIEWS );
		}
		self::assertStringNotContainsString( 'Back to Bitbucket overview', $html );
		$this->assert_flat_profile_layout( $html );
		self::assertStringContainsString( 'id="ran-booster-provider-profile-region"', $html );
		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Webhook secrets</h2>', $html );
		self::assertStringContainsString( 'Manage the webhook secrets that verify Bitbucket webhook deliveries.', $html );
		self::assertStringContainsString( '>Add webhook secret</a>', $html );
		self::assertStringContainsString( 'ran-booster-provider-management-table--webhook', $html );
		self::assertStringContainsString( '<strong>Workspace hook</strong>', $html );
		self::assertStringContainsString( '<span>Owner · <span class="ran-booster-usage-list__locator-part">workspace</span></span>', $html );
		self::assertStringContainsString( '<span>Repository (no longer offered) · <span class="ran-booster-usage-list__locator-part">workspace/</span><wbr><span class="ran-booster-usage-list__locator-part">one</span></span>', $html );
		self::assertStringContainsString( '>2 packages</td>', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="delete-webhook-profile"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertSame( 3, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 3, substr_count( $html, 'hx-select="#ran-booster-provider-profile-region"' ) );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-webhook-profile-error"', $html );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error"', $html );
		self::assertStringContainsString( 'id="ran-booster-delete-webhook-profile-error"', $html );
		self::assertStringContainsString( 'value="workspace" data-webhook-profile-id="workspace-hook" disabled>workspace — already configured</option>', $html );
		self::assertStringContainsString( 'value="workspace/one" data-webhook-profile-id="repository-hook" disabled>workspace/one — already configured</option>', $html );
		self::assertStringContainsString( '<option value="other-workspace">other-workspace</option>', $html );
		self::assertStringContainsString( '<option value="workspace/two">workspace/two</option>', $html );
		self::assertStringContainsString( 'Remote Git provider webhooks will not be removed.', $html );
		self::assertStringNotContainsString( 'GitHub', $html );
	}

	public function test_empty_credential_and_secret_lists_retain_flat_controls_and_add_actions(): void {
		foreach ( array( 'credentials', 'signing-secrets' ) as $provider_view ) {
			$provider                                = $this->provider_without_optional_settings();
			$provider['credential_kinds']            = array(
				array(
					'code'               => 'token',
					'label'              => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			);
			$provider['webhook_scopes']              = $this->webhook_scopes();
			$provider['capabilities']['credentials'] = true;
			$provider['capabilities']['webhooks']    = true;
			$credential_profiles                     = array();
			$webhook_profiles                        = array();
			$provider_view_data                      = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();

			$this->assert_flat_profile_layout( $html );
			self::assertStringContainsString(
				'credentials' === $provider_view
					? 'No credentials are saved for this Git provider. An expired credential with automatic removal enabled is deleted automatically; use Add credential to save a replacement.'
					: 'No webhook secrets are saved for this Git provider. Use Add webhook secret to save one.',
				$html
			);
			self::assertStringNotContainsString( 'No credentials match the current filters.', $html );
			self::assertStringNotContainsString( 'No webhook secrets match the current filters.', $html );
			self::assertStringContainsString( 'credentials' === $provider_view ? '>Add credential</a>' : '>Add webhook secret</a>', $html );

			$provider_list_state['search'] = 'missing-token';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$filtered_html = (string) ob_get_clean();
			self::assertStringContainsString( 'credentials' === $provider_view ? 'No credentials match the current filters.' : 'No webhook secrets match the current filters.', $filtered_html );
			unset( $provider_list_state );
		}
	}

	public function test_signing_secrets_view_explains_unsupported_provider_with_docs_link(): void {
		$provider_view                        = 'signing-secrets';
		$provider                             = $this->provider_without_optional_settings();
		$provider['label']                    = 'Example Git';
		$provider['capabilities']['webhooks'] = false;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		$provider_view_data['provider_has_webhook_settings'] = false;
		$provider_view_data['has_webhook_settings']          = false;
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-webhook-settings-unsupported', $html );
		self::assertStringContainsString( 'Example Git does not support webhook secrets in Booster.', $html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-push-to-deploy', $html );
		self::assertStringContainsString( '>Read Push-to-Deploy documentation</a>', $html );

		// A webhook-capable provider with unavailable storage shows only the storage-recovery notice, never unsupported.
		$provider['label']                                   = 'GitHub';
		$provider['capabilities']['webhooks']                = true;
		$provider['webhook_scopes']                          = $this->webhook_scopes();
		$secrets_storage_unavailable                         = true;
		$provider_view_data                                  = $this->provider_view_data( get_defined_vars() );
		$provider_view_data['storage_unavailable']           = true;
		$provider_view_data['provider_has_webhook_settings'] = true;
		$provider_view_data['has_webhook_settings']          = false;
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$storage_blocked_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-provider-storage-notice', $storage_blocked_html );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-settings-unsupported', $storage_blocked_html );
		self::assertStringNotContainsString( 'does not support webhook secrets in Booster.', $storage_blocked_html );
	}

	public function test_installation_panel_opens_paused_database_and_unavailable_inventory_with_ordered_steps(): void {
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
			'environment'       => array(
				'WordPress' => '7.0',
				'PHP'       => '8.3',
				'Database'  => '5.7.44',
			),
			'storage'           => array(
				'state'   => 'healthy',
				'message' => 'Storage is ready.',
			),
			'database'          => array(
				'state'                   => 'unsupported',
				'schema_version'          => '15.0',
				'expected_schema_version' => '16.0',
				'message'                 => 'Database operations are paused because this database does not meet Booster’s storage requirements. Existing data was left unchanged.',
				'steps'                   => array(
					'Move or restore this site to MySQL 8.0 or newer or MariaDB 10.11 or newer with InnoDB available.',
					'Open Diagnostics in Troubleshooting and run a check to confirm Database storage passes.',
				),
			),
			'package_inventory' => array(
				'state'   => 'incomplete',
				'plugins' => null,
				'themes'  => 0,
				'message' => 'Managed package inventory is incomplete: 1 saved package record has invalid settings.',
				'steps'   => array(
					'Open Managed plugins and Managed themes to see which package list fails to load or reports invalid saved settings.',
					'Repair or remove the invalid package record in Booster’s package table, or re-adopt the package after verifying its provider and repository.',
				),
			),
			'components'        => array(),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-installation-database"', $html );
		self::assertStringContainsString( 'id="ran-booster-installation-package-inventory"', $html );
		self::assertSame( 2, substr_count( $html, 'data-ran-booster-ui-disclosure-fallback open>' ) );
		self::assertStringContainsString( 'Database operations are paused', $html );
		self::assertStringContainsString( 'Move or restore this site to MySQL 8.0 or newer', $html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-requirements', $html );
		self::assertStringContainsString( '>Incomplete</span>', $html );
		self::assertStringContainsString( 'Managed package inventory is incomplete: 1 saved package record has invalid settings.', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins', $html );
		self::assertStringContainsString( 'page=ran-booster-themes', $html );
		self::assertStringContainsString( 'panel=diagnostics', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_installation_panel_renders_deployment_failure_emails_constant_from_installation_payload(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', false );
		$options_read                                    = array();
		$GLOBALS['ran_booster_storage_test_option_read'] = static function ( string $option ) use ( &$options_read ): void {
			$options_read[] = $option;
		};
		$local                 = new class() extends \RAN\Troubleshooting\LocalTroubleshootingService {
			public function __construct() {
			}
			#[\Override]
			public function database_installation_status( ?string $recorded_schema_version = null ): ?array {
				unset( $recorded_schema_version );
				return null;
			}
			#[\Override]
			public function package_inventory_status(): ?array {
				return null;
			}
		};
		$service               = new \RAN\Troubleshooting\TroubleshootingService( $local, new \RAN\RepositoryProvider\ProviderRegistry() );
		$troubleshooting_panel = 'installation';
		$troubleshooting       = $service->installation_payload(
			array( 'message' => null ),
			array(
				'state'   => 'healthy',
				'message' => 'Storage is ready.',
			)
		);
		self::assertNotContains( \RAN\Settings\GeneralPreferenceStore::OPTION_NAME, $options_read );
		$core_self_update = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//summary[not(@aria-label) and .//span[contains(@class, "ran-booster-troubleshooting__entry-title") and normalize-space(.)="Environment"]]/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS"]/following-sibling::dd/code[text()="Disabled; source=code; locked"])' )
		);
	}

	public function test_activity_detail_renders_retained_activity_after_attempt_journal_pruning(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the isolated request fixture.
		$previous_get         = $_GET;
		$previous_options     = $GLOBALS['ran_booster_activity_options'] ?? null;
		$reference            = str_repeat( 'c', 32 );
		$journal              = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempts             = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts' );
		$db                   = new \RAN\Tests\Activity\ActivityConnection();
		$presenter            = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$retained_record      = (object) array(
			'id'               => 51,
			'correlation'      => $reference,
			'sort_at'          => '2026-09-01 10:00:05',
			'started_at'       => '2026-09-01 10:00:00',
			'completed_at'     => '2026-09-01 10:00:05',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'pruned-plugin/pruned-plugin.php',
			'adoption_token'   => 'gh:R_pruned:00000000-0000-4000-8000-000000000001',
			'context'          => '',
			'context_key'      => hash( 'sha256', "plugin\0pruned-plugin/pruned-plugin.php\0gh:R_pruned:00000000-0000-4000-8000-000000000001\0" ),
			'operation'        => 'update',
			'purpose'          => null,
			'provenance'       => 'core',
			'actor'            => 0,
			'status'           => 'failed',
			'stage'            => 'completed',
			'reason'           => 'provider_credential_rejected',
			'message'          => '',
			'remediation'      => '',
			'facts'            => (string) wp_json_encode(
				array(
					'deployment_attempt_id'          => 88,
					'deployment_package_slug'        => 'pruned-plugin',
					'deployment_source'              => 'webhook',
					'deployment_state'               => 'failed',
					'deployment_requested_ref'       => 'main',
					'deployment_resolved_ref'        => 'deadbeef',
					'deployment_mutation_started_at' => null,
					'deployment_finished_at'         => '2026-09-01 10:00:05',
					'deployment_outcome'             => 'provider_credential_rejected',
					'deployment_resolved_at'         => null,
					'deployment_resolved_by'         => null,
				)
			),
			'effect'           => 'none',
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		try {
			$GLOBALS['ran_booster_activity_options'] = array(
				\RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION,
			);
			$_GET                                    = array(
				'attempt'   => '88',
				'reference' => $reference,
			);
			$db->read_results                        = array( array( $retained_record ) );
			$deployment_activity                     = $presenter->activity();

			self::assertSame( 'detail', $deployment_activity['mode'] );
			self::assertNull( $deployment_activity['detail'] ?? null );
			self::assertIsArray( $deployment_activity['detail_record'] ?? null );
			self::assertSame( 'pruned-plugin', $deployment_activity['detail_record']['package_slug'] );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString( 'That deployment record was not found.', $html );
			self::assertStringContainsString( 'The Git provider rejected the selected credential. Replace or update it.', $html );
			self::assertStringContainsString( 'pruned-plugin', $html );
			self::assertStringContainsString( $reference, $html );
			self::assertStringContainsString( 'Repository webhook', $html );
			self::assertStringContainsString( '<code>deadbeef</code>', $html );
			self::assertStringNotContainsString( 'ran-booster-resolve-needs-attention', $html );
			self::assertStringNotContainsString( 'ran-booster-reconcile-deployment-worker', $html );

			// A mismatched attempt ID must not disclose the retained Activity record.
			$_GET                = array(
				'attempt'   => '89',
				'reference' => $reference,
			);
			$db->read_results    = array( array( $retained_record ) );
			$deployment_activity = $presenter->activity();
			self::assertArrayNotHasKey( 'detail_record', $deployment_activity );
			self::assertFalse( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'That deployment record was not found.', (string) ob_get_clean() );

			// When the journal row is absent and Activity is unavailable, report unavailability rather than not found.
			$_GET                = array(
				'attempt'   => '88',
				'reference' => $reference,
			);
			$db->read_results    = array( false );
			$deployment_activity = $presenter->activity();
			self::assertTrue( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'Deployment activity is temporarily unavailable.', (string) ob_get_clean() );
		} finally {
			$_GET = $previous_get;
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_activity_options'] );
			} else {
				$GLOBALS['ran_booster_activity_options'] = $previous_options;
			}
		}
	}

	private function assert_flat_profile_layout( string $html ): void {
		$document        = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( $html ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}
		$xpath   = new \DOMXPath( $document );
		$region  = '//*[@id="ran-booster-provider-profile-region"]';
		$section = $region . '/section[@aria-labelledby="ran-booster-provider-heading"]';
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $region . '//a[@class="ran-booster-provider-management__back"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '[contains(@class,"ran-booster-panel")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '/preceding-sibling::header[contains(@class,"ran-booster-action-row")]/div/h2[@id="ran-booster-provider-heading"][@tabindex="-1"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '//h2[@id="ran-booster-provider-heading"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '/preceding-sibling::header/*[(self::a and @data-modal="access" and contains(@href,"add_credential=1")) or (self::a and @data-modal="webhook" and contains(@href,"add_webhook_secret=1"))])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '/div[@class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"]/div[@class="ran-booster-card__content"]/div[@class="ran-booster-collection"]/div[@class="ran-booster-collection__toolbar"]/form[@class="ran-booster-provider-list-controls"]/ancestor::div[@class="ran-booster-collection"]/div[@class="ran-booster-data-table-wrap"]/table[contains(concat(" ", @class, " ")," ran-booster-provider-management-table ")][not(contains(@class,"--rows"))])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '//form[@class="ran-booster-provider-list-controls"]//button[@type="submit" and contains(@class,"is-neutral is-outline") and text()="Search"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '//table[contains(@class,"widefat") or contains(@class,"striped")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '/div[@class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"]/div[@class="ran-booster-card__content"]/footer)' ) );
		self::assertStringNotContainsString( 'Saved credentials use Booster encrypted local storage', $html );
		self::assertStringNotContainsString( 'ran-booster-secrets-location', $html );
	}

	/** @return array<string, mixed> */
	private function provider_without_optional_settings(): array {
		return array(
			'code'             => 'fixture',
			'label'            => 'Fixture',
			'credential_kinds' => array(),
			'webhook_scopes'   => array(),
			'capabilities'     => array(
				'package'     => true,
				'browse'      => false,
				'credentials' => false,
				'webhooks'    => false,
			),
		);
	}

	/** @return list<array<string, mixed>> */
	private function webhook_scopes(): array {
		return array(
			array(
				'code'               => 'owner',
				'label'              => 'Owner',
				'requires_target'    => true,
				'target_label'       => 'Owner',
				'target_placeholder' => 'organization-or-user',
				'description'        => '',
			),
		);
	}

	/** @return array<string, mixed> A failed manual Branch attempt with the given outcome. */
	private static function attempt_row( string $outcome ): array {
		return array(
			'id'                      => 17,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'failed',
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome,
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-11-17 00:00:00',
			'finished_at'             => '2026-11-17 00:00:01',
		);
	}
}
