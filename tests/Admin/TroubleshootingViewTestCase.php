<?php
/**
 * Shared test harness base for Troubleshooting, Activity, and Provider Settings view contract tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;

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

abstract class TroubleshootingViewTestCase extends TestCase {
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

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	protected function provider_view_data( array $data ): array {
		$presenter                     = new ProviderSettingsPresenter(
			new ProviderRegistry( array() ),
			new SecretsFile( null, array() ),
			new CredentialUsageReader()
		);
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
			$presenter->profile_list()->project( $data ),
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

	/** @return array<string, mixed> */
	protected function provider_without_optional_settings(): array {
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
	protected function webhook_scopes(): array {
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

	/**
	 * @param array<string, mixed>       $extra
	 * @param list<array<string, mixed>> $credential_kinds
	 * @return array<string, mixed>
	 */
	protected function provider( string $code = 'fixture', ?string $label = null, bool $webhooks = false, array $extra = array(), bool $credentials = false, array $credential_kinds = array() ): array {
		$provider         = $this->provider_without_optional_settings();
		$provider['code'] = $code;
		if ( null !== $label ) {
			$provider['label'] = $label;
		}
		if ( array() !== $credential_kinds ) {
			$provider['credential_kinds'] = $credential_kinds;
		}
		if ( $credentials ) {
			$provider['capabilities']['credentials'] = true;
		}
		if ( $webhooks ) {
			$provider['webhook_scopes']           = $this->webhook_scopes();
			$provider['capabilities']['webhooks'] = true;
		}

		return array() === $extra ? $provider : array_merge( $provider, $extra );
	}

	/**
	 * @param array<string, mixed> $provider
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	protected function project_provider_view( array $provider, ?string $task = null, array $input = array() ): array {
		$base = array(
			'provider'            => $provider,
			'credential_profiles' => array(),
			'webhook_profiles'    => array(),
		);
		if ( null !== $task ) {
			$base['provider_task'] = $task;
		}

		return $this->provider_view_data( array_merge( $base, $input ) );
	}

	/** @param array<string, mixed> $view_data */
	protected function render_view_data( array $view_data, string $template = 'provider.php' ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/' . $template;

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $provider
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $overrides
	 */
	protected function render_provider( array $provider, ?string $task = null, array $input = array(), array $overrides = array() ): string {
		$view_data = $this->project_provider_view( $provider, $task, $input );

		return $this->render_view_data( array() === $overrides ? $view_data : array_merge( $view_data, $overrides ) );
	}

	protected function xpath( string $html ): DOMXPath {
		$document        = new DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<?xml encoding="utf-8" ?>' . $html ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}

		return new DOMXPath( $document );
	}

	/** @param list<string> $needles */
	protected static function assert_contains_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack, $message );
		}
	}

	/** @param list<string> $needles */
	protected static function assert_omits_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack, $message );
		}
	}

	/** @param list<string> $needles */
	protected static function assert_in_order( string $haystack, array $needles ): void {
		$previous = -1;
		foreach ( $needles as $needle ) {
			$position = strpos( $haystack, $needle );
			self::assertIsInt( $position, 'Missing expected marker: ' . $needle );
			self::assertGreaterThan( $previous, $position, 'Marker out of order: ' . $needle );
			$previous = $position;
		}
	}
}
