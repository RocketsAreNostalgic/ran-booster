<?php
/**
 * Contract tests for AdminAddOnRegistry and AdminAddOnTab registration boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RAN\Admin\AdminAddOnContext;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Admin\Component\AdminIcon;
use RAN\Extension\ExtensionMetadata;
use RAN\Tests\Support\CapturesBoosterLog;

final class AdminAddOnRegistryTest extends TestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_repository_admin_allowed'] = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset( $GLOBALS['ran_booster_repository_admin_allowed'], $GLOBALS['ran_booster_repository_admin_capabilities'] );
	}

	public function test_add_on_api_seven_construction_boundaries_do_not_expose_generic_logging(): void {
		$registry_parameters = array_map(
			static fn ( \ReflectionParameter $parameter ): string => $parameter->getName(),
			( new ReflectionMethod( AdminAddOnRegistry::class, '__construct' ) )->getParameters()
		);
		$context_parameters  = array_map(
			static fn ( \ReflectionParameter $parameter ): string => $parameter->getName(),
			( new ReflectionMethod( AdminAddOnContext::class, 'for_current_administrator' ) )->getParameters()
		);

		self::assertSame( array( 'add_on_api_version' ), $registry_parameters );
		self::assertSame( array( 'tab_key', 'booster_url', 'scope', 'add_on_api_version', 'extension' ), $context_parameters );
		self::assertNotContains( 'logging', $registry_parameters );
		self::assertNotContains( 'logger', $context_parameters );
		self::assertNotContains( 'facades', $context_parameters );
	}

	public function test_sealed_registry_provides_one_trusted_callable_tab(): void {
		$registry = new AdminAddOnRegistry( 18 );
		$rendered = array();
		$tab      = new AdminAddOnTab(
			'ran-booster-example',
			'example',
			'Example',
			static function ( AdminAddOnContext $context ) use ( &$rendered ): void {
				$rendered[] = $context->tab_key();
			},
			18,
			18
		);

		self::assertTrue( $registry->register( $tab ) );
		$registry->seal();
		$context = $registry->context_for(
			$tab,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=example',
			'site'
		);
		$tab->render( $context );

		self::assertSame( array( $tab ), $registry->all() );
		self::assertSame( $tab, $registry->get( 'example' ) );
		self::assertSame( array( 'example' ), $rendered );
		self::assertSame( 'site', $context->scope() );
		self::assertSame( 18, $context->add_on_api_version() );
	}

	/** @return list<array{string, string}> */
	public static function invalid_tab_definitions(): array {
		return array(
			array( 'Uppercase', 'Valid label' ),
			array( '../path', 'Valid label' ),
			array( 'valid', '' ),
			array( 'valid', "Unsafe\nlabel" ),
			array( 'valid', str_repeat( 'x', 65 ) ),
		);
	}

	#[DataProvider( 'invalid_tab_definitions' )]
	public function test_tab_rejects_unsafe_keys_and_labels( string $key, string $label ): void {
		$this->expectException( InvalidArgumentException::class );

		new AdminAddOnTab( 'ran-booster-test', $key, $label, static function (): void {} );
	}

	public function test_registry_rejects_non_positive_api_version(): void {
		$this->expectException( LogicException::class );
		new AdminAddOnRegistry( 0 );
	}

	public function test_tab_rejects_invalid_api_bounds(): void {
		$this->expectException( InvalidArgumentException::class );
		new AdminAddOnTab( 'ran-booster-example', 'example', 'Example', static function (): void {}, 18, 17 );
	}

	public function test_registry_rejects_duplicate_and_late_registration(): void {
		$this->start_log_capture();
		$registry  = new AdminAddOnRegistry();
		$first     = $this->tab( 'first' );
		$duplicate = new AdminAddOnTab( 'ran-booster-other', 'first', 'Other First', static function (): void {} );

		self::assertTrue( $registry->register( $first ) );
		self::assertFalse( $registry->register( $duplicate ) );
		self::assertSame( array( $first ), $registry->all() );
		self::assertSame( $first, $registry->get( 'first' ) );
		self::assertSame(
			array( '[ran-booster] add-on tab registration refused {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","outcome_code":"duplicate_tab_key"}' ),
			$this->captured_log_lines()
		);

		$registry->seal();
		$this->expectException( LogicException::class );
		$registry->register( $this->tab( 'late' ) );
	}

	public function test_registry_allows_only_one_tab_per_add_on(): void {
		$this->start_log_capture();
		$registry = new AdminAddOnRegistry();
		$first    = $this->tab( 'first' );

		self::assertTrue( $registry->register( $first ) );
		self::assertFalse( $registry->register( new AdminAddOnTab( 'ran-booster-test', 'second', 'Second', static function (): void {} ) ) );
		self::assertSame( array( $first ), $registry->all() );
		self::assertSame(
			array( '[ran-booster] add-on tab registration refused {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","outcome_code":"duplicate_add_on_slug"}' ),
			$this->captured_log_lines()
		);
	}

	public function test_registry_rejects_incompatible_generation(): void {
		$this->start_log_capture();
		$registry = new AdminAddOnRegistry( 18 );
		$healthy  = new AdminAddOnTab( 'ran-booster-healthy', 'healthy', 'Healthy', static function (): void {}, 18, 18 );

		self::assertFalse(
			$registry->register(
				new AdminAddOnTab( 'ran-booster-future', 'future', 'Future', static function (): void {}, 19, null )
			)
		);
		self::assertTrue( $registry->register( $healthy ) );
		self::assertSame( array( $healthy ), $registry->all() );
		self::assertSame(
			array(
				'[ran-booster] add-on tab registration refused {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","outcome_code":"incompatible_api_version"}',
			),
			$this->captured_log_lines()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_throwing_registration_listener_is_caught_logged_and_still_seals_registry(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		$this->start_log_capture();

		$healthy = new AdminAddOnTab( 'ran-booster-healthy', 'healthy', 'Healthy', static function (): void {}, 18, 18 );
		add_action(
			'ran_booster_register_admin_tabs',
			static function ( AdminAddOnRegistry $registry ) use ( $healthy ): void {
				$registry->register( $healthy );
			},
			10
		);
		add_action(
			'ran_booster_register_admin_tabs',
			static function (): never {
				throw new \RuntimeException( 'third-party-addon-failure' );
			},
			20
		);

		$registry = new AdminAddOnRegistry( 18 );
		$registry->dispatch_registration();

		self::assertSame( array( $healthy ), $registry->all() );
		self::assertSame( $healthy, $registry->get( 'healthy' ) );
		self::assertSame(
			array( '[ran-booster] add-on tab registration listener failed {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","exception_class":"RuntimeException","exception_code":"0"}' ),
			$this->captured_log_lines()
		);

		$this->expectException( LogicException::class );
		$registry->register( $this->tab( 'late' ) );
	}

	public function test_context_cannot_be_created_for_an_unauthorized_user(): void {
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;

		$this->expectException( LogicException::class );
		$this->context( 'example' );
	}

	public function test_context_enforces_scope_specific_capability_and_exposes_can_manage(): void {
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options'         => true,
			'manage_network_options' => false,
		);

		$site_context = $this->context( 'example', 18, 'site' );
		self::assertSame( 'site', $site_context->scope() );
		self::assertTrue( $site_context->can_manage() );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = false;
		self::assertFalse( $site_context->can_manage() );

		// A site-only administrator cannot construct a network-scoped context.
		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_options'] = true;
		try {
			$this->context( 'example', 18, 'network' );
			self::fail( 'Network scope must require manage_network_options.' );
		} catch ( LogicException $failure ) {
			self::assertSame( 'Add-on tabs require the Booster administrator capability.', $failure->getMessage() );
		}

		// A network administrator can construct a network-scoped context, not a site-only context without manage_options.
		$GLOBALS['ran_booster_repository_admin_capabilities'] = array(
			'manage_options'         => false,
			'manage_network_options' => true,
		);
		$network_context                                      = $this->context( 'example', 18, 'network' );
		self::assertSame( 'network', $network_context->scope() );
		self::assertTrue( $network_context->can_manage() );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_network_options'] = false;
		self::assertFalse( $network_context->can_manage() );

		$GLOBALS['ran_booster_repository_admin_capabilities']['manage_network_options'] = true;
		try {
			$this->context( 'example', 18, 'site' );
			self::fail( 'Site scope must require manage_options.' );
		} catch ( LogicException $failure ) {
			self::assertSame( 'Add-on tabs require the Booster administrator capability.', $failure->getMessage() );
		}

		// Unknown scope fails with the scope invariant before capability evaluation.
		try {
			$this->context( 'example', 18, 'invalid' );
			self::fail( 'Unknown scope must be rejected.' );
		} catch ( LogicException $failure ) {
			self::assertSame( 'Add-on tabs require a known administration scope.', $failure->getMessage() );
		}
	}

	public function test_renderer_rejects_another_tabs_context(): void {
		$this->expectException( LogicException::class );
		$this->tab( 'first' )->render( $this->context( 'other' ) );
	}

	public function test_tab_renders_only_inside_its_declared_api_bounds(): void {
		$tab = new AdminAddOnTab( 'ran-booster-test', 'compatible', 'Compatible', static function (): void {}, 18, 18 );

		self::assertFalse( $tab->supports( $this->context( 'compatible', 17 ) ) );
		self::assertFalse( $tab->supports( $this->context( 'compatible', 19 ) ) );
		self::assertTrue( $tab->supports( $this->context( 'compatible', 18 ) ) );
	}

	public function test_tab_supports_optional_extension_metadata_with_null_default_and_context_identity_mark(): void {
		$legacy = new AdminAddOnTab( 'ran-booster-legacy', 'legacy', 'Legacy', static function (): void {} );
		self::assertNull( $legacy->extension() );

		$extension = new ExtensionMetadata(
			version: '2.0.0-beta.1',
			homepage_url: 'https://example.test/addon',
			primary_color: '#1868db',
			secondary_color: '#f2efe5'
		);
		$tab       = new AdminAddOnTab(
			'ran-booster-example',
			'example',
			'Example',
			static function (): void {},
			18,
			18,
			$extension
		);

		self::assertSame( $extension, $tab->extension() );

		$registry = new AdminAddOnRegistry( 18 );
		self::assertTrue( $registry->register( $legacy ) );
		self::assertTrue( $registry->register( $tab ) );
		$registry->seal();

		self::assertSame( array( 'ran-booster-example' => $extension ), $registry->extensions() );

		$legacy_context = $registry->context_for( $legacy, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=legacy', 'site' );
		self::assertSame(
			AdminIcon::identity_mark( null, '', true, AdminIcon::FALLBACK_ADDON ),
			$legacy_context->identity_mark_html()
		);

		$branded_context = $registry->context_for( $tab, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=example', 'site' );
		self::assertSame(
			AdminIcon::identity_mark( $extension, '', true, AdminIcon::FALLBACK_ADDON ),
			$branded_context->identity_mark_html()
		);
		self::assertStringContainsString( 'ran-booster-identity-mark--tinted', $branded_context->identity_mark_html() );
		self::assertStringContainsString( '--ran-booster-identity-mark-bg: #f2efe5; --ran-booster-identity-mark-color: #1868db;', $branded_context->identity_mark_html() );
	}

	private function tab( string $key ): AdminAddOnTab {
		return new AdminAddOnTab( 'ran-booster-test', $key, 'Label', static function (): void {} );
	}

	private function context( string $tab_key, int $add_on_api_version = 18, string $scope = 'site' ): AdminAddOnContext {
		return AdminAddOnContext::for_current_administrator(
			$tab_key,
			'network' === $scope
				? 'https://example.test/wp-admin/network/admin.php?page=ran-booster'
				: 'https://example.test/wp-admin/admin.php?page=ran-booster',
			$scope,
			$add_on_api_version
		);
	}
}
