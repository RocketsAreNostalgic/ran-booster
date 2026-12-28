<?php
/**
 * PHPUnit extension that fails the test run if collection or execution terminates before completing normally.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use PHPUnit\Event\Application\Finished as ApplicationFinished;
use PHPUnit\Event\Application\FinishedSubscriber as ApplicationFinishedSubscriber;
use PHPUnit\Event\Test\DataProviderMethodCalled;
use PHPUnit\Event\Test\DataProviderMethodCalledSubscriber;
use PHPUnit\Event\Test\DataProviderMethodFinished;
use PHPUnit\Event\Test\DataProviderMethodFinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestRunner\EventFacadeSealed;
use PHPUnit\Event\TestRunner\EventFacadeSealedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\Event\TestSuite\Loaded;
use PHPUnit\Event\TestSuite\LoadedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Guards PHPUnit collection and execution against silent zero-exit truncation while passing through
 * native PHP fatal errors via error_get_last() and disarming on TestSuite\Loaded, ExecutionFinished,
 * and Application\Finished.
 */
final class PrematureTestRunnerExitExtension implements Extension {

	private const PHASE_COLLECTION  = 'test collection';
	private const PHASE_EXECUTION   = 'test execution';
	private const FATAL_ERROR_TYPES = array(
		E_ERROR,
		E_PARSE,
		E_CORE_ERROR,
		E_COMPILE_ERROR,
		E_USER_ERROR,
		E_RECOVERABLE_ERROR,
	);

	private bool $armed                 = false;
	private bool $collection_guarded    = false;
	private int|false|null $armed_pid   = null;
	private bool $shutdown_registered   = false;
	private string $phase               = self::PHASE_EXECUTION;
	private ?string $last_test          = null;
	private ?string $last_data_provider = null;

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- PHPUnit Extension::bootstrap() requires all three parameters.
	public function bootstrap( Configuration $configuration, Facade $facade, ParameterCollection $parameters ): void {
		// Guard collection only when CLI path arguments resolve on disk so missing-path invocations retain PHPUnit's native exit code 2.
		if ( self::has_resolvable_test_targets( $configuration ) ) {
			$facade->registerSubscribers(
				new class( $this ) implements EventFacadeSealedSubscriber {
					public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- PHPUnit subscriber interface requires the event parameter.
					public function notify( EventFacadeSealed $event ): void {
						$this->guard->arm_collection();
					}
				},
				new class( $this ) implements DataProviderMethodCalledSubscriber {
					public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

					public function notify( DataProviderMethodCalled $event ): void {
						$provider = $event->dataProviderMethod();
						$this->guard->record_data_provider( $provider->className() . '::' . $provider->methodName() );
					}
				},
				new class( $this ) implements DataProviderMethodFinishedSubscriber {
					public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- PHPUnit subscriber interface requires the event parameter.
					public function notify( DataProviderMethodFinished $event ): void {
						$this->guard->clear_data_provider();
					}
				},
				// Disarm on TestSuite\Loaded so --list-suites, --list-groups, --list-tests, --list-tests-xml, and --list-test-files exit cleanly.
				new class( $this ) implements LoadedSubscriber {
					public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- PHPUnit subscriber interface requires the event parameter.
					public function notify( Loaded $event ): void {
						$this->guard->disarm();
					}
				}
			);
		}

		$facade->registerSubscribers(
			new class( $this ) implements ExecutionStartedSubscriber {
				public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- PHPUnit subscriber interface requires the event parameter.
				public function notify( ExecutionStarted $event ): void {
					$this->guard->arm_execution();
				}
			},
			// Track PreparationStarted (before setUp) so exits during setUp() also report the interrupted test.
			new class( $this ) implements PreparationStartedSubscriber {
				public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

				public function notify( PreparationStarted $event ): void {
					$this->guard->record_test( $event->test()->id() );
				}
			},
			new class( $this ) implements ExecutionFinishedSubscriber {
				public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- PHPUnit subscriber interface requires the event parameter.
				public function notify( ExecutionFinished $event ): void {
					$this->guard->disarm();
				}
			},
			new class( $this ) implements ApplicationFinishedSubscriber {
				public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- PHPUnit subscriber interface requires the event parameter.
				public function notify( ApplicationFinished $event ): void {
					$this->guard->disarm();
				}
			}
		);
	}

	/**
	 * Arms the process-owned premature-exit guard before test-file loading and data-provider collection.
	 */
	public function arm_collection(): void {
		// PHPUnit's list commands call EventFacade::seal() a second time after TestSuite\Loaded; guard collection once.
		if ( $this->collection_guarded ) {
			return;
		}

		$this->collection_guarded = true;
		$this->arm_phase( self::PHASE_COLLECTION );
	}

	/**
	 * Arms the process-owned premature-exit guard when test execution starts.
	 */
	public function arm_execution(): void {
		$this->arm_phase( self::PHASE_EXECUTION );
	}

	/**
	 * Records the currently executing data provider for collection-phase diagnostics.
	 */
	public function record_data_provider( string $provider_id ): void {
		$this->last_data_provider = $provider_id;
	}

	/**
	 * Clears the active data provider once it returns or throws normally.
	 */
	public function clear_data_provider(): void {
		$this->last_data_provider = null;
	}

	/**
	 * Records the most recently started test identifier for execution-phase diagnostics.
	 */
	public function record_test( string $test_id ): void {
		$this->last_test = $test_id;
	}

	/**
	 * Disarms the guard once the active PHPUnit collection, execution, or application lifecycle finishes normally.
	 */
	public function disarm(): void {
		$this->armed = false;
	}

	private function arm_phase( string $phase ): void {
		$this->armed              = true;
		$this->armed_pid          = getmypid();
		$this->phase              = $phase;
		$this->last_test          = null;
		$this->last_data_provider = null;

		if ( ! $this->shutdown_registered ) {
			$this->shutdown_registered = true;
			register_shutdown_function( $this->fail_on_premature_exit( ... ) );
		}
	}

	private function fail_on_premature_exit(): void {
		if ( ! $this->armed || getmypid() !== $this->armed_pid ) {
			return;
		}

		// Preserve PHP's native exit code (255) and STDERR when a fatal error is already terminating the process.
		$last_error = error_get_last();
		if ( null !== $last_error && in_array( $last_error['type'], self::FATAL_ERROR_TYPES, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Emit a CLI diagnostic directly to STDERR outside WordPress runtime.
		fwrite(
			STDERR,
			sprintf(
				"\nPHPUnit stopped before finishing %s (%s); failing run with exit code 1 because the phase did not complete normally.\n",
				$this->phase,
				$this->format_interruption_detail()
			)
		);
		exit( 1 );
	}

	private function format_interruption_detail(): string {
		if ( self::PHASE_COLLECTION !== $this->phase ) {
			return sprintf( 'last started test: %s', $this->last_test ?? '<unknown>' );
		}

		if ( null !== $this->last_data_provider ) {
			return sprintf( 'active data provider: %s', $this->last_data_provider );
		}

		return 'during test file loading';
	}

	private static function has_resolvable_test_targets( Configuration $configuration ): bool {
		if ( ! $configuration->hasCliArguments() ) {
			return true;
		}

		foreach ( $configuration->cliArguments() as $cli_argument ) {
			if ( false === realpath( $cli_argument ) ) {
				return false;
			}
		}

		return true;
	}
}
