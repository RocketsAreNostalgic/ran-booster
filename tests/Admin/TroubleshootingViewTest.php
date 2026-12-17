<?php
/**
 * View contract tests for Troubleshooting installation, navigation, logging, and storage projections.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;

/** Contracts for Troubleshooting installation, navigation, and logging server-rendered views. */
final class TroubleshootingViewTest extends TroubleshootingViewTestCase {
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_legacy_file_constant_takes_precedence_even_with_nonstring_value(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/configured' );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', false );
		$secrets   = $this->createStub( \RAN\Secrets\SecretsFile::class );
		$dashboard = new \RAN\Dashboard(
			$this->createStub( \RAN\Storage\Database::class ),
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Booster::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			new \RAN\Admin\ProviderSettingsPresenter( new \RAN\RepositoryProvider\ProviderRegistry(), $secrets, new \RAN\Storage\CredentialUsageReader() ),
			new \RAN\Troubleshooting\TroubleshootingService(
				new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets ),
				new \RAN\RepositoryProvider\ProviderRegistry()
			)
		);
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
		$secrets     = $this->createStub( \RAN\Secrets\SecretsFile::class );
		$dashboard   = new \RAN\Dashboard(
			$this->createStub( \RAN\Storage\Database::class ),
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Booster::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			new \RAN\Admin\ProviderSettingsPresenter( new \RAN\RepositoryProvider\ProviderRegistry(), $secrets, new \RAN\Storage\CredentialUsageReader() ),
			new \RAN\Troubleshooting\TroubleshootingService(
				new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets ),
				new \RAN\RepositoryProvider\ProviderRegistry()
			),
			secrets_storage: $provisioner
		);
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
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $entry . '//span[@data-ran-booster-badge and @data-ran-booster-badge-intent="high" and text()="Unavailable"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $entry . '/details[@open])' ) );
		self::assertGreaterThan( 0.0, $xpath->evaluate( 'count(' . $entry . '//ol/li)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $entry . '//a[contains(@href, "plugins.php")])' ) );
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
				'WordPress'  => '7.1',
				'PHP'        => '8.4',
				'Database'   => '<database>',
				'Web server' => '<server>',
			),
			'booster'              => array(
				'RAN_BOOSTER_RUNTIME_MODE'            => 'single_site_supported',
				'RAN_BOOSTER_PROVIDER_API_VERSION'    => '16',
				'RAN_BOOSTER_ADDON_API_VERSION'       => '18',
				'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => '3',
				'RAN_BOOSTER_PORTABILITY_API_VERSION' => '5',
			),
			'core_self_update'     => array(
				'installed_version' => '1.0.0-beta.59',
				'effective_mode'    => 'disabled',
				'reason'            => 'source_checkout',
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
		// Environment, Booster and Secure storage & database are expandable; the Migrator has nothing to expand.
		self::assertSame( 3.0, $xpath->evaluate( 'count(//section[@id="ran-booster-installation-details"]/div[' . $entry . '])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]/div[' . $entry . '])' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//section[@id="ran-booster-installation-details"]/div[' . $entry . ' and @data-ran-booster-ui-disclosure="installation-section" and @data-ran-booster-ui-disclosure-density="prominent"]/details[@data-ran-booster-ui-disclosure-fallback and not(@open)]/div[@data-ran-booster-ui-disclosure-content])' ) );
		foreach ( array( 'Environment', 'Booster', 'Secure storage & database' ) as $title ) {
			$summary = '//div[' . $entry . ']/details/summary[not(@aria-label) and .//span[' . $class( 'entry-title' ) . ' and normalize-space(.)="' . $title . '"]]';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary . '/span[@data-ran-booster-ui-disclosure-heading]/span[' . $class( 'entry-description' ) . '])' ), $title );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary . '/following-sibling::div[@data-ran-booster-ui-disclosure-content])' ), $title );
		}
		// The header summaries keep the existing sentences and code formatting.
		$summary_for = static fn( string $title ): string => '//summary[not(@aria-label) and .//span[' . $class( 'entry-title' ) . ' and normalize-space(.)="' . $title . '"]]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Environment' ) . '//span[' . $class( 'entry-description' ) . ']/code[text()="7.1"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Environment' ) . '//span[' . $class( 'entry-description' ) . ']/code[text()="8.4"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Environment' ) . '//span[' . $class( 'entry-description' ) . ']/code[text()="<database>"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Booster' ) . '//span[' . $class( 'entry-description' ) . ']/code[text()="1.0.0-beta.59"])' ) );
		// Badges sit in the header meta slot, and the body holds the details and the settings link.
		foreach ( array( 'Booster', 'Secure storage & database' ) as $title ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( $title ) . '/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge])' ), $title );
		}
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Environment' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="Web server"]/following-sibling::dd/code[text()="<server>"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Booster' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="Provider API"]/following-sibling::dd/code[text()="16"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Booster' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="Runtime mode"]/following-sibling::dd/code[text()="single_site_supported"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Booster' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//h5[text()="Core updates"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Booster' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="Updater code"]/following-sibling::dd/code[text()="<update>"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Secure storage & database' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//p[text()="Storage details are unavailable for this request."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $summary_for( 'Secure storage & database' ) . '/following-sibling::div[@data-ran-booster-ui-disclosure-content]//a[contains(@href, "ran-booster-settings#ran-booster-storage") and text()="Open secure credential storage settings"])' ) );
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
		// The Providers and extensions heading follows the Installation section.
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
			'environment'       => array(
				'WordPress'  => '<wordpress>',
				'PHP'        => '<runtime>',
				'Database'   => '<database>',
				'Web server' => '<server>',
			),
			'storage'           => array(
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
			'package_inventory' => array(
				'state'   => 'ready',
				'plugins' => 1,
				'themes'  => 0,
				'message' => 'Package records are readable (1 managed plugin, 0 managed themes).',
				'steps'   => array(),
			),
			'components'        => array( array( 'Name' => '<component>' ) ),
		);
		foreach ( array( null ) as $troubleshooting_panel ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'panel=installation" aria-current="page"', $html );
			self::assertStringNotContainsString( 'value="run-troubleshooting"', $html );
			foreach ( array( '<wordpress>', '<runtime>', '<database>', '<server>', '<storage>', '<constant>', '<location>', '<file>', '<component>' ) as $value ) {
				self::assertStringNotContainsString( $value, $html );
				self::assertStringContainsString( htmlspecialchars( $value, ENT_QUOTES ), $html );
			}
			self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage"', $html );
			self::assertStringContainsString( '<code class="ran-booster-onboarding__storage-inline">&lt;constant&gt;</code>', $html );
			self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Secure storage &amp; database</span>', $html );
			self::assertStringContainsString( '>Open secure credential storage settings</a>', $html );
			self::assertStringNotContainsString( '<form', $html );
			self::assertStringContainsString( '<dt>Storage directory</dt>', $html );
			self::assertStringContainsString( '<dt>Storage file</dt>', $html );
			self::assertStringContainsString( '<code class="ran-booster-onboarding__storage-inline">Configured path</code>', $html );
			self::assertStringNotContainsString( 'Custom wp-config.php path', $html );
			self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Environment</span>', $html );
			// Actionable storage auto-expands, while healthy Environment stays collapsed.
			self::assertStringContainsString( '<div id="ran-booster-installation-storage" class="ran-booster-troubleshooting__installation-entry" data-ran-booster-ui-disclosure="installation-section" data-ran-booster-ui-disclosure-density="prominent">' . "\n" . '<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback open>', $html );
			self::assertStringContainsString( '<div id="ran-booster-installation-environment" class="ran-booster-troubleshooting__installation-entry" data-ran-booster-ui-disclosure="installation-section" data-ran-booster-ui-disclosure-density="prominent">' . "\n" . '<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback>', $html );
			$labels    = array( 'entry-title">Environment</', 'entry-title">Booster</', 'entry-title">Secure storage &amp; database</', 'entry-title">Managed Plugins &amp; Themes</', '>Providers and extensions</h3>' );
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
		// Exercise each badge projection and its native fallback in the rendered DOM (order: Booster, Secure storage & database, Component).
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
				array( 'Checks enabled', 'stable', 'ok' ),
				array( 'Healthy', 'stable', 'ok' ),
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
				array( 'Checks enabled', 'stable', 'ok' ),
				array( 'Path configured', 'none', 'neutral' ),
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
				array( 'Checks disabled', 'none', 'neutral' ),
				array( 'Needs attention', 'medium', 'warning' ),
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
				array( 'Status unavailable', 'none', 'neutral' ),
				array( 'Unavailable', 'high', 'error' ),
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
				array( 'Status unavailable', 'none', 'neutral' ),
				array( 'Quoted "label" & <state>', 'none', 'neutral' ),
				array( 'Unknown', 'none', 'neutral' ),
			),
			array( 'unexpected', null, null, array( 'Name' => 'F' ), array( 'Status unavailable', 'none', 'neutral' ), array( 'Quoted "label" & <state>', 'none', 'neutral' ), array( 'Unknown', 'none', 'neutral' ) ),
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

		self::assertStringContainsString( '<span class="ran-booster-troubleshooting__entry-title">Booster</span>', $html );
		self::assertStringContainsString( '<h5 class="ran-booster-troubleshooting__subsection-title">Core updates</h5>', $html );
		self::assertStringContainsString(
			'Core updates are off for this source installation. Booster will not check for or replace itself.',
			$html
		);
		self::assertStringContainsString( '<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">Booster</span>', $html );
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
				'message' => 'Managed Plugins & Themes check is incomplete: 1 saved package record has invalid settings.',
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

		self::assertStringContainsString( 'id="ran-booster-installation-storage"', $html );
		self::assertStringContainsString( 'id="ran-booster-installation-database"', $html );
		self::assertStringContainsString( 'id="ran-booster-installation-package-inventory"', $html );
		self::assertSame( 2, substr_count( $html, 'data-ran-booster-ui-disclosure-fallback open>' ) );
		self::assertStringContainsString( 'Database operations are paused', $html );
		self::assertStringContainsString( 'Move or restore this site to MySQL 8.0 or newer', $html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-requirements', $html );
		self::assertStringContainsString( '>Incomplete</span>', $html );
		self::assertStringContainsString( 'Managed Plugins &amp; Themes', $html );
		self::assertStringContainsString( 'Managed Plugins &amp; Themes check is incomplete: 1 saved package record has invalid settings.', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins', $html );
		self::assertStringContainsString( 'page=ran-booster-themes', $html );
		self::assertStringContainsString( 'panel=diagnostics', $html );
	}

	/** @return array<string, array{string, ?string, string, string, bool}> */
	public static function unified_storage_rollup_cases(): array {
		return array(
			'healthy + ready'                    => array( 'healthy', 'ready', 'Healthy', 'stable', false ),
			'configured + ready'                 => array( 'configured', 'ready', 'Path configured', 'none', false ),
			'actionable + ready'                 => array( 'actionable', 'ready', 'Needs attention', 'medium', true ),
			'healthy + unsupported database'     => array( 'healthy', 'unsupported', 'Paused', 'high', true ),
			'actionable + schema_unavailable'    => array( 'actionable', 'schema_unavailable', 'Paused', 'high', true ),
			'unavailable + unsupported database' => array( 'unavailable', 'unsupported', 'Needs attention', 'high', true ),
		);
	}

	#[DataProvider( 'unified_storage_rollup_cases' )]
	public function test_unified_storage_badge_rollup_and_auto_expand(
		string $storage_state,
		?string $database_state,
		string $expected_label,
		string $expected_intent,
		bool $expected_open
	): void {
		$troubleshooting  = array(
			'storage'  => array(
				'state'   => $storage_state,
				'message' => 'Storage message.',
			),
			'database' => null === $database_state ? null : array(
				'state'                   => $database_state,
				'schema_version'          => '16.0',
				'expected_schema_version' => '16.0',
				'message'                 => 'Database message.',
				'steps'                   => array(),
			),
		);
		$core_self_update = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$card  = '//*[@id="ran-booster-installation-storage"]';
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $card . '/details/summary/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="' . $expected_intent . '" and normalize-space(.)="' . $expected_label . '"])' )
		);
		self::assertSame(
			$expected_open ? 1.0 : 0.0,
			$xpath->evaluate( 'count(' . $card . '/details[@open])' )
		);
	}

	/** @return array<string, array{array<string, string>, string}> */
	public static function unavailable_provider_recovery_cases(): array {
		return array(
			'github add-on conflict'  => array(
				array(
					'Name'         => 'GitHub',
					'Provider'     => 'gh',
					'Availability' => 'Unavailable',
					'Supplier'     => 'More than one add-on',
				),
				'Deactivate conflicting GitHub provider add-ons',
			),
			'github add-on failed'    => array(
				array(
					'Name'         => 'GitHub',
					'Provider'     => 'gh',
					'Availability' => 'Unavailable',
					'Supplier'     => 'Add-on failed to load',
				),
				'Deactivate or update the failing add-on',
			),
			'bundled github failed'   => array(
				array(
					'Name'         => 'GitHub',
					'Provider'     => 'gh',
					'Availability' => 'Unavailable',
					'Supplier'     => 'Included module failed to load',
				),
				'Verify Booster’s installed plugin files are intact',
			),
			'generic provider failed' => array(
				array(
					'Name'         => 'Bitbucket',
					'Provider'     => 'bb',
					'Availability' => 'Unavailable',
				),
				'compatible with this Booster Provider API version',
			),
		);
	}

	/** @param array<string, string> $component */
	#[DataProvider( 'unavailable_provider_recovery_cases' )]
	public function test_unavailable_provider_surfaces_inline_recovery_steps( array $component, string $expected_step ): void {
		$troubleshooting  = array(
			'components' => array( $component ),
		);
		$core_self_update = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//details[@open])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//span[@data-ran-booster-badge-intent="high" and text()="Unavailable"])' ) );
		self::assertStringContainsString( $expected_step, $html );
		self::assertStringContainsString( 'Open WordPress Plugins', $html );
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
}
