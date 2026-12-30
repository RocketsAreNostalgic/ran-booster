<?php
/**
 * Layer 1 deterministic compatibility gate for listed Booster extensions.
 *
 * Directly exercises RAN\Tooling\ListedExtensionVerifier (from scripts/verify-listed-extensions.php)
 * offline with zero duplicated evaluator, allowlist, SemVer, or header-parsing logic.
 */

declare(strict_types=1);

namespace RAN\Tests\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Booster;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tooling\ListedExtensionVerifier;
use RuntimeException;

require_once dirname( __DIR__, 2 ) . '/scripts/verify-listed-extensions.php';

/**
 * Deterministic unit gate enforcing listed extension API parity, strict SemVer 2.0 parsing,
 * beta-only allowlist hygiene, Composer PHP constraint evaluation, and retry classification.
 */
final class ListedExtensionCompatibilityTest extends TestCase {
	use AssertsExceptions;

	private const SAMPLE_CORE_APIS = array(
		'RAN_BOOSTER_PROVIDER_API_VERSION'          => 15,
		'RAN_BOOSTER_ADDON_API_VERSION'             => 17,
		'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
		'RAN_BOOSTER_PORTABILITY_API_VERSION'       => 5,
	);

	public function test_live_listed_extensions_match_core_apis_or_valid_beta_allowlist(): void {
		$repo_root = dirname( __DIR__, 2 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Offline unit gate reads local repository files without WordPress loaded.
		$bootstrap = file_get_contents( $repo_root . '/ran-booster.php' );
		self::assertIsString( $bootstrap );

		$core_version = ListedExtensionVerifier::parse_plugin_headers( $bootstrap )['Version'][0] ?? '';
		$core_apis    = ListedExtensionVerifier::extract_core_api_constants( $bootstrap );
		$allowlist    = ListedExtensionVerifier::load_allowlist( $repo_root . '/scripts/listed-extension-compat-allowlist.json' );

		self::assertArrayHasKey( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $core_apis );
		self::assertSame( PortabilityFacade::API_VERSION, $core_apis['RAN_BOOSTER_PORTABILITY_API_VERSION'] );

		$evaluation = ListedExtensionVerifier::evaluate_layer_one( $core_version, $core_apis, Booster::extension_declarations( false ), $allowlist );
		self::assertSame( array(), $evaluation['errors'], implode( "\n", $evaluation['errors'] ) );
	}

	public function test_live_listed_extensions_keep_changelog_synced_with_pinned_release_version(): void {
		$declarations = Booster::extension_declarations( false );
		self::assertNotSame( array(), $declarations );

		foreach ( $declarations as $extension ) {
			$id              = (string) ( $extension['id'] ?? '' );
			$release_version = (string) ( $extension['release_version'] ?? '' );
			$canonical_uri   = (string) ( $extension['canonical_update_uri'] ?? '' );
			$changelog       = $extension['changelog'] ?? null;

			self::assertIsArray( $changelog, "Listed extension {$id} must define changelog entries." );
			self::assertNotSame( array(), $changelog, "Listed extension {$id} must define a leading changelog entry for {$release_version}." );
			self::assertIsArray( $changelog[0] ?? null, "Listed extension {$id} leading changelog entry must be an array." );
			self::assertSame(
				$release_version,
				$changelog[0]['version'] ?? null,
				"Listed extension {$id} leading changelog version must match pinned release_version {$release_version}."
			);
			self::assertIsString( $changelog[0]['date'] ?? null, "Listed extension {$id} changelog date must be a string." );
			self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $changelog[0]['date'], "Listed extension {$id} changelog date must use YYYY-MM-DD." );
			self::assertSame(
				rtrim( $canonical_uri, '/' ) . '/blob/main/CHANGELOG.md',
				$extension['changelog_url'] ?? null,
				"Listed extension {$id} changelog_url must point to its repository CHANGELOG.md."
			);
		}
	}

	public function test_beta_prerelease_allows_tracked_allowlisted_mismatch(): void {
		$evaluation = self::evaluate_sample( '1.0.0-beta.55', 4, array( self::sample_allowlist_entry( 4 ) ) );

		self::assertSame( array(), $evaluation['errors'] );
		self::assertArrayHasKey( 'ran-booster-wp-pusher-migrator', $evaluation['allowlisted_ids'] );
	}

	/**
	 * @return array<string, array{
	 *     list<array<string, mixed>>,
	 *     list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}>,
	 *     ?int,
	 *     list<string>
	 * }>
	 */
	public static function layer_one_failure_cases(): array {
		$undefined_api                     = self::sample_declarations( 5 );
		$undefined_api[0]['required_apis'] = array( 'RAN_BOOSTER_REMOVED_API_VERSION' => 1 );
		$duplicate                         = self::sample_allowlist_entry( 4 );

		return array(
			'unlisted api mismatch during beta' => array( self::sample_declarations( 4 ), array(), 1, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION=4', 'Core provides 5' ) ),
			'undefined core api constant'       => array( $undefined_api, array(), 1, array( 'undefined Core API constant RAN_BOOSTER_REMOVED_API_VERSION' ) ),
			'stale allowlist matching core'     => array( self::sample_declarations( 5 ), array( self::sample_allowlist_entry( 5 ) ), 1, array( 'Stale allowlist entry', 'already matches Core 5' ) ),
			'stale allowlist removed extension' => array( self::sample_declarations( 5 ), array( self::sample_allowlist_entry( 4, id: 'ran-booster-removed-addon' ) ), 1, array( 'Stale allowlist entry', 'ran-booster-removed-addon' ) ),
			'stale allowlist obsolete constant' => array( self::sample_declarations( 5 ), array( self::sample_allowlist_entry( 4, api_constant: 'RAN_BOOSTER_OBSOLETE_API_VERSION' ) ), 1, array( 'Stale allowlist entry', 'RAN_BOOSTER_OBSOLETE_API_VERSION' ) ),
			'stale allowlist drifted version'   => array( self::sample_declarations( 3 ), array( self::sample_allowlist_entry( 4 ) ), null, array( 'Stale allowlist entry', 'expected_pinned_version=4' ) ),
			'duplicate allowlist entry'         => array( self::sample_declarations( 4 ), array( $duplicate, $duplicate ), 1, array( 'Duplicate allowlist entry' ) ),
		);
	}

	/**
	 * @param list<array<string, mixed>>                                                                        $declarations
	 * @param list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}> $allowlist
	 * @param list<string>                                                                                      $expected_fragments
	 */
	#[DataProvider( 'layer_one_failure_cases' )]
	public function test_layer_one_rejects_mismatched_undefined_stale_and_duplicate_entries(
		array $declarations,
		array $allowlist,
		?int $expected_error_count,
		array $expected_fragments
	): void {
		$evaluation = ListedExtensionVerifier::evaluate_layer_one( '1.0.0-beta.55', self::SAMPLE_CORE_APIS, $declarations, $allowlist );
		if ( null === $expected_error_count ) {
			self::assertNotSame( array(), $evaluation['errors'] );
		} else {
			self::assertCount( $expected_error_count, $evaluation['errors'] );
		}

		$joined = implode( "\n", $evaluation['errors'] );
		foreach ( $expected_fragments as $fragment ) {
			self::assertStringContainsString( $fragment, $joined );
		}
	}

	public function test_strict_semver_validation_and_beta_exception_boundaries(): void {
		$allowlist = array( self::sample_allowlist_entry( 4 ) );

		// Malformed versions must be rejected and never grant the beta allowlist exception.
		foreach ( array( '01.0.0-beta.1', '1.0.0-beta.', '1.0.0-', '1.0.0-beta.01', '1.0', '' ) as $malformed ) {
			self::assertNull( ListedExtensionVerifier::parse_semver( $malformed ), "Expected malformed: {$malformed}" );
			self::assertFalse( ListedExtensionVerifier::is_beta_prerelease( $malformed ), "Malformed version must not be beta: {$malformed}" );

			$evaluation = self::evaluate_sample( $malformed, 4, $allowlist );
			$joined     = implode( "\n", $evaluation['errors'] );
			self::assertStringContainsString( 'Core Version header is missing or malformed', $joined, "Expected malformed error for {$malformed}" );
			self::assertStringContainsString( 'must be empty for non-beta Core version', $joined, "Expected allowlist rejection for {$malformed}" );
			self::assertSame( array(), $evaluation['allowlisted_ids'], "Malformed version must never populate allowlisted_ids: {$malformed}" );
		}

		// Valid non-beta versions (including +build metadata, -alpha.*, -rc.*, stable, non-numeric beta) reject the allowlist.
		foreach ( array( '1.0.0+meta', '1.0.0-alpha.1', '1.0.0-rc.1', '1.0.0', '1.0.0-beta.foo', '1.0.0-beta' ) as $non_beta ) {
			self::assertNotNull( ListedExtensionVerifier::parse_semver( $non_beta ), "Expected valid SemVer: {$non_beta}" );
			self::assertFalse( ListedExtensionVerifier::is_beta_prerelease( $non_beta ), "Expected non-beta: {$non_beta}" );
			self::assertSame( array(), self::evaluate_sample( $non_beta, 5 )['errors'], "Expected clean pass for valid SemVer {$non_beta}" );

			$joined = implode( "\n", self::evaluate_sample( $non_beta, 4, $allowlist )['errors'] );
			self::assertStringNotContainsString( 'malformed', $joined, "Valid SemVer {$non_beta} must not be reported malformed" );
			self::assertStringContainsString( "must be empty for non-beta Core version {$non_beta}", $joined );
			self::assertStringContainsString( 'RAN_BOOSTER_PORTABILITY_API_VERSION=4, but Core provides 5', $joined );
		}

		$beta = ListedExtensionVerifier::parse_semver( '1.0.0-beta.55' );
		self::assertNotNull( $beta );
		self::assertTrue( $beta['is_beta'] );
		self::assertTrue( ListedExtensionVerifier::is_beta_prerelease( '1.0.0-beta.55' ) );
	}

	public function test_composer_php_constraint_evaluation_handles_standard_ranges_and_rejects_malformed(): void {
		foreach ( array( '^8.2', '^8.3', '^8.3@stable', '>=8.3@dev', '>=8.2', '>=8.3 <8.4', '>=8.3 <9.0', '>=8.2, <8.6', '~8.2', '~8.3.0', '8.3.*', '8.*', '*', '8.2 - 8.4', '^8.2 || ^8.3', '^8.4 || ^8.3' ) as $compatible ) {
			self::assertTrue( ListedExtensionVerifier::satisfies_composer_version_constraint( '8.3.0', $compatible ), "Expected 8.3.0 to satisfy {$compatible}" );
		}

		foreach ( array( '^8.4', '>=8.4', '>=8.3.1', '~8.2.0', '8.4.*', '8.2.*', '8.4 - 8.5', '^8.4 || ^9.0', '<8.3' ) as $incompatible ) {
			self::assertFalse( ListedExtensionVerifier::satisfies_composer_version_constraint( '8.3.0', $incompatible ), "Expected 8.3.0 NOT to satisfy {$incompatible}" );
		}

		foreach ( array( '', '   ', 'invalid', '^8.3 || ', '^8.3 || invalid', 'invalid || ^8.3', '>=8.3@unknown' ) as $malformed ) {
			$exception = self::assert_throws( RuntimeException::class, static fn (): bool => ListedExtensionVerifier::satisfies_composer_version_constraint( '8.3.0', $malformed ), "Expected RuntimeException for malformed Composer constraint '{$malformed}'." );
			self::assertNotSame( '', $exception->getMessage() );
		}
	}

	public function test_download_retry_classification_retries_only_transient_failures(): void {
		// Retryable transient network/408/429/5xx failures vs deterministic 4xx (even with cURL errors) and size-limit failures.
		$retryable     = array( array( false, 0, false ), array( false, 0, false, 28 ), array( true, 408, false ), array( false, 408, false, 28 ), array( true, 429, false ), array( false, 429, false, 18 ), array( true, 500, false ), array( true, 502, false ), array( true, 503, false ) );
		$non_retryable = array( array( true, 404, false ), array( true, 403, false ), array( true, 400, false ), array( false, 403, false, 18 ), array( false, 404, false, 56 ), array( true, 403, false, 18 ), array( true, 404, false, 56 ), array( false, 0, true ), array( true, 503, true ) );

		foreach ( $retryable as $args ) {
			self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( ...$args ) );
		}
		foreach ( $non_retryable as $args ) {
			self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( ...$args ) );
		}
	}

	/**
	 * @param list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}> $allowlist
	 * @return array{errors: list<string>, allowlisted_ids: array<string, list<string>>}
	 */
	private static function evaluate_sample( string $core_version, int $migrator_portability_version, array $allowlist = array() ): array {
		return ListedExtensionVerifier::evaluate_layer_one( $core_version, self::SAMPLE_CORE_APIS, self::sample_declarations( $migrator_portability_version ), $allowlist );
	}

	/** @return list<array<string, mixed>> */
	private static function sample_declarations( int $migrator_portability_version ): array {
		return array(
			array(
				'id'            => 'ran-booster-bitbucket',
				'required_apis' => array(
					'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
					'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
				),
			),
			array(
				'id'            => 'ran-booster-wp-pusher-migrator',
				'required_apis' => array(
					'RAN_BOOSTER_PORTABILITY_API_VERSION' => $migrator_portability_version,
					'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
				),
			),
		);
	}

	/** @return array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string} */
	private static function sample_allowlist_entry( int $expected_pinned_version, string $id = 'ran-booster-wp-pusher-migrator', string $api_constant = 'RAN_BOOSTER_PORTABILITY_API_VERSION' ): array {
		return array(
			'id'                      => $id,
			'api_constant'            => $api_constant,
			'expected_pinned_version' => $expected_pinned_version,
			'tracking_issue'          => 'https://github.com/RocketsAreNostalgic/ran-booster/issues/1390',
		);
	}
}
