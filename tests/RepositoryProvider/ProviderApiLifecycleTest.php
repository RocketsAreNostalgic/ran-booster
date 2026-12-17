<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\Support\CapturesBoosterLog;
use ReflectionClass;
use ReflectionNamedType;

final class ProviderApiLifecycleTest extends TestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'registration_load_orders' )]
	public function test_old_provider_is_rejected_before_its_incompatible_class_loads( bool $core_first, int $provider_api, string $provider_class ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_external_fixture_actions'] = array();
		if ( $core_first ) {
			define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		}
		require dirname( __DIR__ ) . '/fixtures/provider-api' . $provider_api . '-registration/provider.php';
		if ( ! $core_first ) {
			define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		}
		$registry  = new ProviderRegistry();
		$callbacks = $GLOBALS['ran_booster_external_fixture_actions']['ran_booster_register_providers'];
		self::assertCount( 1, $callbacks );
		$callbacks[0]( $registry );
		self::assertFalse( class_exists( $provider_class, false ) );
		self::assertSame( array(), $registry->all() );
	}

	/** @return array<string, array{bool, int, string}> */
	public static function registration_load_orders(): array {
		return array(
			'API 11 core first'     => array( true, 11, 'RAN_Booster_ApiElevenWorkflowProvider' ),
			'API 11 provider first' => array( false, 11, 'RAN_Booster_ApiElevenWorkflowProvider' ),
			'API 12 core first'     => array( true, 12, 'RAN_Booster_ApiTwelveProvider' ),
			'API 12 provider first' => array( false, 12, 'RAN_Booster_ApiTwelveProvider' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_conflicting_provider_api_marker_fails_clearly(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WPINC', 'wpinc' );
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 1 );

		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( 'RAN Booster Provider API 16 conflicts with an existing API version marker.' );

		require dirname( __DIR__, 2 ) . '/ran-booster.php';
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_publishes_no_logging_api_marker(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static local bootstrap contract.
		$bootstrap = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );

		self::assertIsString( $bootstrap );
		self::assertStringNotContainsString( 'RAN_BOOSTER_LOGGING_API_VERSION', $bootstrap );
	}

	public function test_provider_registry_exposes_no_logging_facade(): void {
		$registry   = new ReflectionClass( ProviderRegistry::class );
		$parameters = $registry->getConstructor()?->getParameters() ?? array();

		self::assertFalse( $registry->hasMethod( 'logging' ) );
		self::assertCount( 7, $parameters );
		self::assertSame( 'bundled_github_factory', $parameters[6]->getName() );
		self::assertTrue( $parameters[6]->isOptional() );
		self::assertNull( $parameters[6]->getDefaultValue() );
		self::assertInstanceOf( ReflectionNamedType::class, $parameters[6]->getType() );
		self::assertSame( 'callable', $parameters[6]->getType()->getName() );
		self::assertTrue( $parameters[6]->allowsNull() );
		self::assertSame( 'activity_reporter_factory', $parameters[5]->getName() );
		self::assertTrue( $parameters[5]->isOptional() );
		self::assertSame( 'registration_context', $parameters[4]->getName() );
		self::assertTrue( $parameters[4]->isOptional() );
		self::assertTrue( $parameters[4]->allowsNull() );
		self::assertInstanceOf( ReflectionNamedType::class, $parameters[4]->getType() );
		self::assertSame( ProviderRegistrationContext::class, $parameters[4]->getType()->getName() );
	}

	public function test_provider_registry_requires_no_logging_facade(): void {
		self::assertInstanceOf( ProviderRegistry::class, new ProviderRegistry() );
	}

	public function test_managed_release_targets_and_bundled_controls_follow_provider_sealing(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static local bootstrap contract.
		$bootstrap = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );

		self::assertIsString( $bootstrap );
		$provider_registration = strpos( $bootstrap, "do_action( 'ran_booster_register_providers'" );
		$provider_seal         = strpos( $bootstrap, '$provider_registry->seal()' );
		$target_registration   = strpos( $bootstrap, 'ManagedReleaseTargetRegistrar::class )->register()' );
		$release_controls      = strpos( $bootstrap, 'make( ReleaseManagementControls::class )->register()' );

		self::assertIsInt( $provider_registration );
		self::assertIsInt( $provider_seal );
		self::assertIsInt( $target_registration );
		self::assertTrue( $provider_registration < $provider_seal );
		self::assertTrue( $provider_seal < $target_registration );
		self::assertIsInt( $release_controls );
		self::assertTrue( $target_registration < $release_controls );
		self::assertSame( 1, substr_count( $bootstrap, 'ManagedReleaseTargetRegistrar::class )->register()' ) );
		self::assertSame( 1, substr_count( $bootstrap, 'make( ReleaseManagementControls::class )->register()' ) );
		self::assertStringNotContainsString( 'ReleaseWorkflowControls', $bootstrap );
		self::assertStringNotContainsString( 'RAN_BOOSTER_PROSPECTIVE_RELEASE_API_VERSION', $bootstrap );
		self::assertStringNotContainsString( 'ran_booster_release_tracking_ready', $bootstrap );
		self::assertStringNotContainsString( 'ran_booster_prospective_release_ready', $bootstrap );
		self::assertStringContainsString( '$release_seal      = $provider_registry->guard_registration_seal();', $bootstrap );
		self::assertStringContainsString( "'provider registration listener failed'", $bootstrap );
		self::assertStringContainsString( '$release_seal();', $bootstrap );
	}

	public function test_registration_seal_guard_blocks_premature_sealing_and_allows_subsequent_providers(): void {
		$this->start_log_capture();
		$registry     = new ProviderRegistry();
		$release_seal = $registry->guard_registration_seal();

		// A second guard cannot be acquired while registration is active.
		try {
			$registry->guard_registration_seal();
			self::fail( 'Expected active seal guard to reject a nested guard request.' );
		} catch ( LogicException $failure ) {
			self::assertSame( 'Repository provider seal guard is already active.', $failure->getMessage() );
		}

		// A misbehaving listener calling seal() prematurely cannot close the registry.
		$registry->seal();
		self::assertFalse( $registry->is_sealed() );
		self::assertSame(
			array( '[ran-booster] Repository provider premature seal refused. {"step":"provider_registration","outcome_code":"premature_seal_refused"}' ),
			$this->captured_log_lines()
		);

		// Subsequent listeners can still register providers before Core releases the guard and seals.
		$provider = $this->minimal_provider( 'fx', 'Fixture' );
		$registry->register( $provider );
		self::assertSame( $provider, $registry->get( 'fx' ) );

		$release_seal();
		// Releasing twice is idempotent.
		$release_seal();
		$registry->seal();
		self::assertTrue( $registry->is_sealed() );
		self::assertSame( $provider, $registry->get( 'fx' ) );

		$this->expectException( LogicException::class );
		$registry->guard_registration_seal();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_throwing_provider_registration_listener_is_isolated_logged_and_still_seals_registry(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		$this->start_log_capture();

		$registry   = new ProviderRegistry();
		$registered = $this->minimal_provider( 'fx', 'Fixture' );

		add_action(
			'ran_booster_register_providers',
			static function ( ProviderRegistry $providers ) use ( $registered ): void {
				$providers->seal();
				$providers->register( $registered );
			},
			10
		);
		add_action(
			'ran_booster_register_providers',
			static function (): never {
				throw new \RuntimeException( 'third-party-provider-failure' );
			},
			20
		);

		$release_seal = $registry->guard_registration_seal();
		try {
			do_action( 'ran_booster_register_providers', $registry );
		} catch ( \Throwable $exception ) {
			\RAN\Logging\BoosterLogger::log_exception(
				'provider registration listener failed',
				$exception,
				array(
					'step'  => 'provider_registration',
					'event' => 'ran_booster_register_providers',
				)
			);
		} finally {
			$release_seal();
			$registry->seal();
		}

		self::assertTrue( $registry->is_sealed() );
		self::assertSame( $registered, $registry->get( 'fx' ) );
		self::assertSame(
			array(
				'[ran-booster] Repository provider premature seal refused. {"step":"provider_registration","outcome_code":"premature_seal_refused"}',
				'[ran-booster] provider registration listener failed {"step":"provider_registration","event":"ran_booster_register_providers","exception_class":"RuntimeException","exception_code":"0"}',
			),
			$this->captured_log_lines()
		);
	}

	private function minimal_provider( string $code, string $label ): RepositoryProvider {
		$metadata = new ProviderMetadata( ProviderCode::parse( $code ), $label, 'https://example.test/', 'Owner' );

		return new class( $metadata ) implements RepositoryProvider {
			public function __construct( private ProviderMetadata $metadata ) {
			}

			public function get_metadata(): ProviderMetadata {
				return $this->metadata;
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return new class() implements ProviderDiagnostics {
					public function diagnose( ProviderDiagnosticRequest $request ): array {
						unset( $request );
						return array();
					}
				};
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new LogicException( 'Not used in registration isolation test.' );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new LogicException( 'Not used in registration isolation test.' );
			}
		};
	}
}
