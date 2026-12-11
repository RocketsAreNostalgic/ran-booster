<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Tests\Support\CapturesBoosterLog;

require_once __DIR__ . '/GitHubSupersedeWordPressFunctions.php';

/** A plugin supersedes the bundled GitHub module for the request; a failed or conflicting claim leaves GitHub unavailable. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GitHubSupersedeRegistrationTest extends TestCase {
	use CapturesBoosterLog;

	private int $bundled_calls = 0;

	private bool $bundled_fails = false;

	public function test_without_a_claim_core_registers_the_bundled_module_at_seal(): void {
		$registry = $this->registry();
		self::assertSame( 0, $this->bundled_calls );
		self::assertNull( $registry->github_supplier() );
		$registry->seal();
		self::assertSame( 1, $this->bundled_calls );
		self::assertSame( ProviderRegistry::GITHUB_BUNDLED, $registry->github_supplier() );
		self::assertSame( array(), $registry->github_claimants() );
		self::assertArrayHasKey( 'gh', $registry->metadata() );
		self::assertFalse( $registry->bundled_github_failed() );
	}

	public function test_a_plugin_claim_registers_in_place_of_the_bundled_module(): void {
		$provider                                  = $this->provider();
		$GLOBALS['ran_booster_supersede_provider'] = $provider;
		$registry                                  = $this->registry();
		$registry->supersede_github( self::alpha()['valid'] );
		$registry->seal();
		self::assertSame( 0, $this->bundled_calls );
		self::assertSame( 'alpha', $registry->github_supplier() );
		self::assertSame( array( 'alpha' ), $registry->github_claimants() );
		self::assertSame( $provider, $registry->get( 'gh' ) );
		self::assertFalse( $registry->bundled_github_failed() );
	}

	public function test_a_second_claim_is_a_conflict_and_neither_factory_runs(): void {
		$registry = $this->registry();
		$registry->supersede_github( self::alpha()['valid'] );
		$registry->supersede_github( require dirname( __DIR__ ) . '/fixtures/github-supersede/beta/factory.php' );
		$registry->seal();
		self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, $registry->github_supplier() );
		self::assertSame( array( 'alpha', 'beta' ), $registry->github_claimants() );
		$this->assert_unavailable( $registry );
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function failed_claims(): iterable {
		yield 'a factory defined outside the plugin directories' => array( 'outside', array() );
		yield 'a factory without the Provider API 15 signature' => array( 'legacy', array( 'alpha' ) );
		yield 'a factory that throws' => array( 'throws', array( 'alpha' ) );
		yield 'a provider that is not GitHub' => array( 'foreign', array( 'alpha' ) );
	}

	/** @param list<string> $claimants */
	#[DataProvider( 'failed_claims' )]
	public function test_a_failed_claim_leaves_github_unavailable_without_the_bundled_module( string $claim, array $claimants ): void {
		$GLOBALS['ran_booster_supersede_provider'] = match ( $claim ) {
			'throws' => null,
			'foreign' => $this->provider( 'https://gitlab.com/' ),
			default => $this->provider(),
		};
		$registry = $this->registry();
		$registry->supersede_github(
			match ( $claim ) {
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The unattributed claim keeps the Provider API 15 factory signature so only attribution can fail; it must never run.
				'outside' => static fn ( ProviderCredentialStore $credentials, AuthenticatedWebhookDeliveryEvidenceReader $evidence, ProviderRegistrationContext $context ): never => throw new \LogicException( 'An unattributed claim must never run.' ),
				'legacy' => self::alpha()['legacy'],
				default => self::alpha()['valid'],
			}
		);
		$registry->seal();
		self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, $registry->github_supplier() );
		self::assertSame( $claimants, $registry->github_claimants() );
		$this->assert_unavailable( $registry );
	}

	public function test_gh_is_registered_only_through_the_seam(): void {
		$registry = $this->registry();
		try {
			$registry->register_with_credential_store( 'gh', self::alpha()['valid'] );
			self::fail( 'A direct gh registration was accepted.' );
		} catch ( \LogicException $failure ) {
			self::assertSame( 'GitHub is registered by Core.', $failure->getMessage() );
		}
		$registry->seal();
		$this->expectException( \LogicException::class );
		$registry->supersede_github( self::alpha()['valid'] );
	}

	public function test_one_plugin_claiming_twice_is_a_conflict_that_names_it_once(): void {
		$registry = $this->registry();
		$registry->supersede_github( self::alpha()['valid'] );
		$registry->supersede_github( self::alpha()['valid'] );
		$registry->seal();
		self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, $registry->github_supplier() );
		self::assertSame( array( 'alpha' ), $registry->github_claimants() );
		$this->assert_unavailable( $registry );
	}

	public function test_a_bundled_module_that_fails_to_build_does_not_read_as_bundled(): void {
		$this->bundled_fails = true;
		$registry            = $this->registry();
		$before_seal         = $registry->bundled_github_failed();
		$registry->seal();
		self::assertSame( 1, $this->bundled_calls );
		self::assertNull( $registry->github_supplier() );
		self::assertArrayNotHasKey( 'gh', $registry->metadata() );
		self::assertFalse( $before_seal );
		self::assertTrue( $registry->bundled_github_failed() );
	}

	public function test_a_registry_without_the_bundled_module_is_not_a_bundled_failure(): void {
		$foreign = new ProviderRegistry();
		$foreign->seal();
		self::assertFalse( $foreign->bundled_github_failed() );
	}

	public function test_duplicate_non_github_provider_claims_fail_closed_at_seal_without_affecting_other_providers(): void {
		$gitlab                                    = $this->provider( 'https://gitlab.com/', 'gl', 'GitLab' );
		$bitbucket                                 = $this->provider( 'https://bitbucket.org/', 'bb', 'Bitbucket' );
		$GLOBALS['ran_booster_supersede_provider'] = $gitlab;
		$registry                                  = $this->registry();

		$this->start_log_capture();
		try {
			$registry->register_with_credential_store( 'gl', self::alpha()['valid'] );
			$registry->register_with_credential_store( 'gl', require dirname( __DIR__ ) . '/fixtures/github-supersede/beta/factory.php' );
			$registry->register( $bitbucket );
			$registry->seal();

			self::assertSame( array( 'gl' => array( 'alpha', 'beta' ) ), $registry->conflicted_providers() );
			self::assertArrayNotHasKey( 'gl', $registry->all() );
			self::assertArrayNotHasKey( 'gl', $registry->metadata() );
			self::assertSame( $bitbucket, $registry->get( 'bb' ) );
			self::assertArrayHasKey( 'gh', $registry->metadata() );
			self::assertSame(
				array( '[ran-booster] Repository provider claim refused. {"step":"provider_registration","provider":"gl","outcome_code":"provider_conflict"}' ),
				$this->captured_log_lines()
			);
		} finally {
			$this->stop_log_capture();
		}
	}

	public function test_claimant_attribution_resolves_symlinked_plugin_directory_and_bound_wrapper_factory(): void {
		$root        = sys_get_temp_dir() . '/ran-symlink-claimant-' . bin2hex( random_bytes( 6 ) );
		$plugins_dir = $root . '/plugins';
		$target_dir  = $root . '/dev-checkout/symlink-github';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated symlink attribution fixture.
		mkdir( $plugins_dir, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated symlink attribution fixture.
		mkdir( $target_dir, 0700, true );
		$factory_file = $target_dir . '/factory.php';
		$helper_file  = $target_dir . '/holder.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated symlink attribution fixture.
		file_put_contents(
			$factory_file,
			<<<'PHP'
<?php
declare(strict_types=1);
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\RepositoryProvider;
return static function ( ProviderCredentialStore $credentials, AuthenticatedWebhookDeliveryEvidenceReader $evidence, ProviderRegistrationContext $context ): RepositoryProvider {
	unset( $credentials, $evidence, $context );
	return $GLOBALS['ran_booster_supersede_provider'];
};
PHP
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated symlink attribution fixture.
		file_put_contents(
			$helper_file,
			<<<'PHP'
<?php
declare(strict_types=1);
return new class() {};
PHP
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Isolated symlink attribution fixture.
		symlink( $target_dir, $plugins_dir . '/symlink-github' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate the WordPress plugin root in a separate process.
		define( 'WP_PLUGIN_DIR', $plugins_dir );

		try {
			$provider                                  = $this->provider();
			$GLOBALS['ran_booster_supersede_provider'] = $provider;
			$registry                                  = $this->registry();
			$symlink_factory                           = require $plugins_dir . '/symlink-github/factory.php';
			$registry->supersede_github( $symlink_factory );
			$registry->seal();

			self::assertSame( 'symlink-github', $registry->github_supplier() );
			self::assertSame( array( 'symlink-github' ), $registry->github_claimants() );
			self::assertSame( $provider, $registry->get( 'gh' ) );

			$holder          = require $plugins_dir . '/symlink-github/holder.php';
			$wrapped_factory = \Closure::bind(
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Provider API 15 factory signature.
				function ( ProviderCredentialStore $credentials, AuthenticatedWebhookDeliveryEvidenceReader $evidence, ProviderRegistrationContext $context ) use ( $provider ): RepositoryProvider {
					return $provider;
				},
				$holder
			);
			self::assertInstanceOf( \Closure::class, $wrapped_factory );

			$wrapped_registry = $this->registry();
			$wrapped_registry->supersede_github( $wrapped_factory );
			$wrapped_registry->seal();

			self::assertSame( 'symlink-github', $wrapped_registry->github_supplier() );
			self::assertSame( array( 'symlink-github' ), $wrapped_registry->github_claimants() );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated symlink attribution cleanup.
			unlink( $plugins_dir . '/symlink-github' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated symlink attribution cleanup.
			unlink( $factory_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated symlink attribution cleanup.
			unlink( $helper_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated symlink attribution cleanup.
			rmdir( $target_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated symlink attribution cleanup.
			rmdir( $root . '/dev-checkout' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated symlink attribution cleanup.
			rmdir( $plugins_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated symlink attribution cleanup.
			rmdir( $root );
		}
	}

	private function assert_unavailable( ProviderRegistry $registry ): void {
		self::assertSame( 0, $this->bundled_calls );
		self::assertArrayNotHasKey( 'gh', $registry->metadata() );
		self::assertFalse( $registry->bundled_github_failed() );
	}

	/** @return array{valid: \Closure, legacy: \Closure} */
	private static function alpha(): array {
		return require dirname( __DIR__ ) . '/fixtures/github-supersede/alpha/factory.php';
	}

	private function registry(): ProviderRegistry {
		$credentials = $this->createStub( ProviderCredentialStore::class );
		$evidence    = $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class );
		$bundled     = $this->provider();
		return new ProviderRegistry(
			credential_store_factory: static fn (): ProviderCredentialStore => $credentials,
			delivery_evidence_reader_factory: static fn (): AuthenticatedWebhookDeliveryEvidenceReader => $evidence,
			bundled_github_factory: function ( ProviderCredentialStore $store, AuthenticatedWebhookDeliveryEvidenceReader $reader, ProviderRegistrationContext $context ) use ( $bundled ): RepositoryProvider {
				unset( $store, $reader, $context );
				++$this->bundled_calls;
				if ( $this->bundled_fails ) {
					throw new \RuntimeException( 'The bundled module failed to build.' );
				}
				return $bundled;
			}
		);
	}

	private function provider( string $url_base = 'https://github.com/', string $code = 'gh', string $label = 'GitHub' ): RepositoryProvider {
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( $code ), $label, $url_base, 'Owner' ) );
		$provider->method( 'get_provider_diagnostics' )->willReturn( $this->createStub( ProviderDiagnostics::class ) );
		return $provider;
	}
}
