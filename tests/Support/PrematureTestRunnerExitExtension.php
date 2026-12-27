<?php
/**
 * PHPUnit extension that fails the test run if an in-process exit or die cuts execution short.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Guards PHPUnit runs against silent zero-exit truncation caused by an in-process exit or die.
 */
final class PrematureTestRunnerExitExtension implements Extension {

	private bool $armed               = false;
	private int|false|null $armed_pid = null;
	private bool $shutdown_registered = false;
	private ?string $last_test        = null;

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- PHPUnit Extension::bootstrap() requires all three parameters.
	public function bootstrap( Configuration $configuration, Facade $facade, ParameterCollection $parameters ): void {
		$facade->registerSubscribers(
			new class( $this ) implements ExecutionStartedSubscriber {
				public function __construct( private readonly PrematureTestRunnerExitExtension $guard ) {}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- PHPUnit subscriber interface requires the event parameter.
				public function notify( ExecutionStarted $event ): void {
					$this->guard->arm();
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
			}
		);
	}

	/**
	 * Arms the process-owned premature-exit guard when test execution starts.
	 */
	public function arm(): void {
		$this->armed     = true;
		$this->armed_pid = getmypid();
		$this->last_test = null;

		if ( ! $this->shutdown_registered ) {
			$this->shutdown_registered = true;
			register_shutdown_function( $this->fail_on_premature_exit( ... ) );
		}
	}

	/**
	 * Records the most recently started test identifier for premature-exit diagnostics.
	 */
	public function record_test( string $test_id ): void {
		$this->last_test = $test_id;
	}

	/**
	 * Disarms the guard once PHPUnit finishes running the test suite normally.
	 */
	public function disarm(): void {
		$this->armed = false;
	}

	private function fail_on_premature_exit(): void {
		if ( ! $this->armed || getmypid() !== $this->armed_pid ) {
			return;
		}

		$test = $this->last_test ?? '<unknown>';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Emit a CLI diagnostic directly to STDERR outside WordPress runtime.
		fwrite(
			STDERR,
			sprintf(
				"\nPHPUnit terminated prematurely during test execution (last started test: %s); failing run because an in-process exit or die cut the suite short.\n",
				$test
			)
		);
		exit( 1 );
	}
}
