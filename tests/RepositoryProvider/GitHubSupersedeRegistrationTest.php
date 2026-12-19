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
		$this->start_log_capture();
		try {
			$registry->seal();
			self::assertSame( 1, $this->bundled_calls );
			self::assertNull( $registry->github_supplier() );
			self::assertArrayNotHasKey( 'gh', $registry->metadata() );
			self::assertFalse( $before_seal );
			self::assertTrue( $registry->bundled_github_failed() );
			$lines = $this->captured_log_lines();
			self::assertNotEmpty(
				array_filter(
					$lines,
					static fn ( string $line ): bool => str_contains( $line, '"step":"provider_factory"' )
						&& str_contains( $line, '"provider":"gh"' )
						&& str_contains( $line, '"provider_source":"bundled"' )
				)
			);
			foreach ( $lines as $line ) {
				self::assertStringNotContainsString( 'bundled failure', $line );
			}
		} finally {
			$this->stop_log_capture();
		}
	}

	public function test_an_external_github_factory_failure_logs_provider_and_addon_source_without_raw_message(): void {
		$GLOBALS['ran_booster_supersede_provider'] = null;
		$registry                                  = $this->registry();
		$this->start_log_capture();
		try {
			$registry->supersede_github( self::alpha()['valid'] );
			$registry->seal();
			self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, $registry->github_supplier() );
			$lines = $this->captured_log_lines();
			self::assertNotEmpty(
				array_filter(
					$lines,
					static fn ( string $line ): bool => str_contains( $line, '"step":"provider_factory"' )
						&& str_contains( $line, '"provider":"gh"' )
						&& str_contains( $line, '"provider_source":"addon"' )
				)
			);
			foreach ( $lines as $line ) {
				self::assertStringNotContainsString( 'The test supplies no provider.', $line );
				self::assertStringNotContainsString( dirname( __DIR__ ), $line );
			}
		} finally {
			$this->stop_log_capture();
		}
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

	public function test_conflicting_non_github_claimants_never_invoke_factories_or_issue_credential_stores(): void {
		$credentials     = $this->createStub( ProviderCredentialStore::class );
		$evidence        = $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class );
		$bundled         = $this->provider();
		$bitbucket       = $this->provider( 'https://bitbucket.org/', 'bb', 'Bitbucket' );
		$issued_for      = array();
		$gl_factory_runs = 0;
		$bb_factory_runs = 0;

		$registry = new ProviderRegistry(
			credential_store_factory: static function ( ProviderCode $code ) use ( $credentials, &$issued_for ): ProviderCredentialStore {
				$issued_for[] = $code->value;
				return $credentials;
			},
			delivery_evidence_reader_factory: static fn (): AuthenticatedWebhookDeliveryEvidenceReader => $evidence,
			bundled_github_factory: static function ( ProviderCredentialStore $store, AuthenticatedWebhookDeliveryEvidenceReader $reader, ProviderRegistrationContext $context ) use ( $bundled ): RepositoryProvider {
				unset( $store, $reader, $context );
				return $bundled;
			}
		);

		$gl_claim = static function ( ProviderCredentialStore $store, AuthenticatedWebhookDeliveryEvidenceReader $reader, ProviderRegistrationContext $context ) use ( &$gl_factory_runs ): RepositoryProvider {
			unset( $store, $reader, $context );
			++$gl_factory_runs;
			throw new \LogicException( 'Conflicting non-GitHub factory must never run.' );
		};
		$bb_claim = static function ( ProviderCredentialStore $store, AuthenticatedWebhookDeliveryEvidenceReader $reader, ProviderRegistrationContext $context ) use ( $bitbucket, &$bb_factory_runs ): RepositoryProvider {
			unset( $store, $reader, $context );
			++$bb_factory_runs;
			return $bitbucket;
		};

		// Two claimants on 'gl' plus a third claimant on 'gl' and a healthy unconflicted 'bb' claim.
		$registry->register_with_credential_store( 'gl', $gl_claim );
		$registry->register_with_credential_store( 'gl', $gl_claim );
		$registry->register_with_credential_store( 'gl', $gl_claim );
		$registry->register_with_credential_store( 'bb', $bb_claim );

		// Nothing executes before seal().
		self::assertSame( 0, $gl_factory_runs );
		self::assertSame( 0, $bb_factory_runs );
		self::assertSame( array(), $issued_for );

		$registry->seal();

		self::assertSame( 0, $gl_factory_runs );
		self::assertSame( 1, $bb_factory_runs );
		self::assertSame( array( 'bb', 'gh' ), $issued_for );
		self::assertArrayNotHasKey( 'gl', $registry->all() );
		self::assertArrayHasKey( 'gl', $registry->conflicted_providers() );
		self::assertSame( $bitbucket, $registry->get( 'bb' ) );
		self::assertSame( $bundled, $registry->get( 'gh' ) );
	}

	public function test_wp_plugin_paths_requires_a_directory_boundary_so_sibling_paths_do_not_bleed(): void {
		$root         = sys_get_temp_dir() . '/ran-wp-plugin-paths-' . bin2hex( random_bytes( 6 ) );
		$plugins_dir  = $root . '/plugins';
		$supplier_dir = $root . '/dev/supplier';
		$neighbor_dir = $root . '/dev/supplier-neighbor';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated wp_plugin_paths boundary fixture.
		mkdir( $plugins_dir, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated wp_plugin_paths boundary fixture.
		mkdir( $supplier_dir, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated wp_plugin_paths boundary fixture.
		mkdir( $neighbor_dir, 0700, true );

		$factory_code  = <<<'PHP'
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
PHP;
		$supplier_file = $supplier_dir . '/plugin.php';
		$neighbor_file = $neighbor_dir . '/plugin.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated wp_plugin_paths boundary fixture.
		file_put_contents( $supplier_file, $factory_code );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated wp_plugin_paths boundary fixture.
		file_put_contents( $neighbor_file, $factory_code );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate WP_PLUGIN_DIR in this separate process.
		define( 'WP_PLUGIN_DIR', $plugins_dir );
		$real_supplier = realpath( $supplier_dir );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Emulate WordPress's $wp_plugin_paths realpath map in this isolated process.
		$GLOBALS['wp_plugin_paths'] = array(
			$plugins_dir . '/supplier' => is_string( $real_supplier ) ? $real_supplier : $supplier_dir,
		);

		try {
			$provider                                  = $this->provider();
			$GLOBALS['ran_booster_supersede_provider'] = $provider;

			$neighbor_registry = $this->registry();
			$neighbor_registry->supersede_github( require $neighbor_file );
			$neighbor_registry->seal();
			self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, $neighbor_registry->github_supplier() );
			self::assertSame( array(), $neighbor_registry->github_claimants() );
			$this->assert_unavailable( $neighbor_registry );

			$supplier_registry = $this->registry();
			$supplier_registry->supersede_github( require $supplier_file );
			$supplier_registry->seal();
			self::assertSame( 'supplier', $supplier_registry->github_supplier() );
			self::assertSame( array( 'supplier' ), $supplier_registry->github_claimants() );
			self::assertSame( $provider, $supplier_registry->get( 'gh' ) );
		} finally {
			unset( $GLOBALS['wp_plugin_paths'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated wp_plugin_paths boundary cleanup.
			unlink( $supplier_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated wp_plugin_paths boundary cleanup.
			unlink( $neighbor_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated wp_plugin_paths boundary cleanup.
			rmdir( $supplier_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated wp_plugin_paths boundary cleanup.
			rmdir( $neighbor_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated wp_plugin_paths boundary cleanup.
			rmdir( $root . '/dev' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated wp_plugin_paths boundary cleanup.
			rmdir( $plugins_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated wp_plugin_paths boundary cleanup.
			rmdir( $root );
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

	/** @return iterable<string, array{string}> */
	public static function forbidden_bundled_github_namespaces(): iterable {
		yield 'canonical bundled namespace prefix' => array( 'RAN\\BoosterGitHubProvider\\ExternalFixture' );
		yield 'mixed-case bundled namespace prefix' => array( 'ran\\boostergithubprovider\\MixedCaseFixture' );
	}

	#[DataProvider( 'forbidden_bundled_github_namespaces' )]
	public function test_supersede_github_rejects_external_provider_in_bundled_github_namespace( string $provider_namespace ): void {
		$provider                                  = $this->provider_in_namespace( $provider_namespace, 'ForbiddenGitHubProvider' );
		$GLOBALS['ran_booster_supersede_provider'] = $provider;

		$registry = $this->registry();
		$registry->supersede_github( self::alpha()['valid'] );
		$registry->seal();

		self::assertSame( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, $registry->github_supplier() );
		self::assertSame( array( 'alpha' ), $registry->github_claimants() );
		$this->assert_unavailable( $registry );
	}

	public function test_bundled_github_factory_may_still_supply_bundled_github_namespace(): void {
		$bundled     = $this->provider_in_namespace( 'RAN\\BoosterGitHubProvider\\BundledFixture', 'BundledGitHubProvider' );
		$credentials = $this->createStub( ProviderCredentialStore::class );
		$evidence    = $this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class );
		$registry    = new ProviderRegistry(
			credential_store_factory: static fn (): ProviderCredentialStore => $credentials,
			delivery_evidence_reader_factory: static fn (): AuthenticatedWebhookDeliveryEvidenceReader => $evidence,
			bundled_github_factory: static function ( ProviderCredentialStore $store, AuthenticatedWebhookDeliveryEvidenceReader $reader, ProviderRegistrationContext $context ) use ( $bundled ): RepositoryProvider {
				unset( $store, $reader, $context );

				return $bundled;
			}
		);

		$registry->seal();

		self::assertSame( ProviderRegistry::GITHUB_BUNDLED, $registry->github_supplier() );
		self::assertSame( $bundled, $registry->get( 'gh' ) );
	}

	private function provider_in_namespace( string $provider_namespace, string $short_name ): RepositoryProvider {
		$file = sys_get_temp_dir() . '/ran-gh-ns-guard-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$code = <<<PHP
<?php
declare(strict_types=1);
namespace {$provider_namespace};
use RAN\\RepositoryProvider\\ArchiveRequest;
use RAN\\RepositoryProvider\\PreparedArchive;
use RAN\\RepositoryProvider\\ProviderCode;
use RAN\\RepositoryProvider\\ProviderDiagnosticRequest;
use RAN\\RepositoryProvider\\ProviderDiagnostics;
use RAN\\RepositoryProvider\\ProviderMetadata;
use RAN\\RepositoryProvider\\RepositoryDescriptor;
use RAN\\RepositoryProvider\\RepositoryLookupRequest;
use RAN\\RepositoryProvider\\RepositoryProvider;
final class {$short_name} implements RepositoryProvider {
	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
	}
	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest \$request ): array {
				unset( \$request );
				return array();
			}
		};
	}
	public function resolve_repository( RepositoryLookupRequest \$request ): RepositoryDescriptor {
		unset( \$request );
		throw new \\RuntimeException( 'Unused in registration test.' );
	}
	public function prepare_archive( ArchiveRequest \$request ): PreparedArchive {
		unset( \$request );
		throw new \\RuntimeException( 'Unused in registration test.' );
	}
}
PHP;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated temporary fixture exercising runtime namespace guard.
		file_put_contents( $file, $code );
		try {
			require_once $file;
			$class_name = $provider_namespace . '\\' . $short_name;
			$instance   = new $class_name();
			self::assertInstanceOf( RepositoryProvider::class, $instance );

			return $instance;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temporary namespace fixture.
			unlink( $file );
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
