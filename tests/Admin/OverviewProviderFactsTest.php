<?php
/**
 * Unit tests for passive overview provider facts and extension-origin verification.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\TempDirectoryTrait;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class OverviewProviderFactsTest extends TestCase {
	use TempDirectoryTrait;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_extension_origin_requires_matching_active_registered_implementation(): void {
		$root        = $this->make_temp_dir( 'ran-overview-provider-' );
		$plugin_file = $root . '/ran-booster-bitbucket/ran-booster-bitbucket.php';
		self::make_dir( $root . '/ran-booster-bitbucket' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Copy isolated catalogue fixture into emulated WP_PLUGIN_DIR so positive path attribution verifies it.
		file_put_contents( $plugin_file, (string) file_get_contents( dirname( __DIR__ ) . '/Troubleshooting/OfficialBitbucketProviderFixture.php' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Emulate the WordPress-owned path in a separate process.
		define( 'WP_PLUGIN_DIR', $root );
		require_once $plugin_file;

		try {
			$secrets   = $this->createMock( SecretsFile::class );
			$presenter = new ProviderSettingsPresenter( new ProviderRegistry( array( new \RAN\Booster\Bitbucket\BitbucketProvider() ) ), $secrets, new CredentialUsageReader() );

			$GLOBALS['ran_booster_bulk_active_plugins'] = array();
			$facts                                      = $presenter->overview_provider_facts();
			self::assertArrayHasKey( 'bb', $facts );
			self::assertNull( $facts['bb']['source_name'] );

			$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
			$facts                                      = $presenter->overview_provider_facts();
			self::assertArrayHasKey( 'bb', $facts );
			self::assertSame( 'Bitbucket Cloud', $facts['bb']['source_name'] );

			$wrong = ( new ProviderSettingsPresenter( new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) ), $secrets, new CredentialUsageReader() ) )->overview_provider_facts();
			self::assertArrayHasKey( 'bb', $wrong );
			self::assertNull( $wrong['bb']['source_name'] );
		} finally {
			unset( $GLOBALS['ran_booster_bulk_active_plugins'] );
		}
	}

	public function test_passive_facts_report_admission_and_conflicts_without_reading_secrets(): void {
		$secrets = $this->createMock( SecretsFile::class );
		foreach ( array( 'credentials_for', 'credential_profiles', 'credential_material' ) as $method ) {
			$secrets->expects( self::never() )->method( $method );
		}
		$facts   = static fn ( ProviderRegistry $registry, bool $notice = true ): array => ( new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader(), github_supplier: $notice ? new GitHubSupplierNotice( $registry ) : null ) )->overview_provider_facts();
		$both    = static fn (): ProviderRegistry => new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) );
		$bb_only = static fn (): ProviderRegistry => new ProviderRegistry( array( new ExternalFixtureProvider( 'bb' ) ) );

		$bundled = $facts( GitHubSupplierState::apply( $both(), ProviderRegistry::GITHUB_BUNDLED ) );
		self::assertSame(
			array(
				'admitted'    => true,
				'message'     => null,
				'source_kind' => 'bundled',
				'source_name' => null,
			),
			$bundled['gh']
		);
		self::assertSame(
			array(
				'admitted'    => true,
				'message'     => null,
				'source_kind' => null,
				'source_name' => null,
			),
			$bundled['bb']
		);
		self::assertSame(
			array(
				'admitted'    => true,
				'message'     => null,
				'source_kind' => 'replacement',
				'source_name' => 'supplier-fixture-a',
			),
			$facts( GitHubSupplierState::apply( $both(), 'supplier-fixture-a', array( 'supplier-fixture-a' ) ) )['gh']
		);

		$conflict = $facts( GitHubSupplierState::apply( $bb_only(), ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'supplier-fixture-a', 'supplier-fixture-b' ) ) )['gh'];
		self::assertFalse( $conflict['admitted'] );
		self::assertNull( $conflict['source_kind'] );
		self::assertNull( $conflict['source_name'] );
		self::assertStringContainsString( 'supplier-fixture-a, supplier-fixture-b', (string) $conflict['message'] );

		// Without the notice service the reason is still stated generically.
		self::assertSame( 'GitHub could not load.', $facts( GitHubSupplierState::apply( $bb_only(), ProviderRegistry::GITHUB_SUPERSEDE_FAILED ), false )['gh']['message'] );

		$bundled_failed = $bb_only();
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $bundled_failed, static fn (): null => null );
		( new \ReflectionProperty( ProviderRegistry::class, 'sealed' ) )->setValue( $bundled_failed, true );
		$failed_gh = $facts( $bundled_failed )['gh'];
		self::assertFalse( $failed_gh['admitted'] );
		self::assertNull( $failed_gh['source_kind'] );
		self::assertStringContainsString( 'could not load', (string) $failed_gh['message'] );

		// A registry that does not own GitHub reports only what is registered.
		self::assertSame( array( 'bb' ), array_keys( $facts( $bb_only() ) ) );
		self::assertNull( $facts( $both() )['gh']['source_kind'] );

		// Conflicted non-GitHub provider reports unavailable without hiding other providers.
		$registry = new ProviderRegistry();
		$registry->register( new ExternalFixtureProvider( 'gl' ) );
		$registry->register( new ExternalFixtureProvider( 'gl' ) );
		$registry->register( new ExternalFixtureProvider( 'bb' ) );
		$registry->seal();
		$conflicted = $facts( $registry );
		self::assertTrue( $conflicted['bb']['admitted'] );
		self::assertFalse( $conflicted['gl']['admitted'] );
		self::assertStringContainsString( 'Provider "gl" is unavailable', (string) $conflicted['gl']['message'] );
	}
}
