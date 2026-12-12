<?php
/**
 * Layer 1 deterministic compatibility gate for listed Booster extensions.
 *
 * Directly exercises RAN\Tooling\ListedExtensionVerifier (from scripts/verify-listed-extensions.php)
 * offline with zero duplicated evaluator, allowlist, SemVer, or header-parsing logic.
 */

declare(strict_types=1);

namespace RAN\Tests\Extension;

use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Booster;
use RAN\Tooling\ListedExtensionVerifier;
use RuntimeException;

require_once dirname( __DIR__, 2 ) . '/scripts/verify-listed-extensions.php';

/**
 * Deterministic unit gate enforcing listed extension API parity, strict SemVer 2.0 parsing,
 * beta-only allowlist hygiene, Composer PHP constraint evaluation, and retry classification.
 */
final class ListedExtensionCompatibilityTest extends TestCase {
	public function test_live_listed_extensions_match_core_apis_or_valid_beta_allowlist(): void {
		$repo_root    = dirname( __DIR__, 2 );
		$bootstrap    = $this->read_text( $repo_root . '/ran-booster.php' );
		$headers      = ListedExtensionVerifier::parse_plugin_headers( $bootstrap );
		$core_version = $headers['Version'][0] ?? '';
		$core_apis    = ListedExtensionVerifier::extract_core_api_constants( $bootstrap );
		$declarations = Booster::extension_declarations( false );
		$allowlist    = ListedExtensionVerifier::load_allowlist( $repo_root . '/scripts/listed-extension-compat-allowlist.json' );

		self::assertArrayHasKey( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $core_apis );
		self::assertSame( PortabilityFacade::API_VERSION, $core_apis['RAN_BOOSTER_PORTABILITY_API_VERSION'] );

		$evaluation = ListedExtensionVerifier::evaluate_layer_one( $core_version, $core_apis, $declarations, $allowlist );
		self::assertSame( array(), $evaluation['errors'], implode( "\n", $evaluation['errors'] ) );
	}

	public function test_beta_prerelease_allows_tracked_allowlisted_mismatch(): void {
		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array( $this->sample_allowlist_entry( 4 ) )
		);

		self::assertSame( array(), $evaluation['errors'] );
		self::assertArrayHasKey( 'ran-booster-wp-pusher-migrator', $evaluation['allowlisted_ids'] );
	}

	public function test_unlisted_api_mismatch_fails_even_during_beta_prerelease(): void {
		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array()
		);

		self::assertCount( 1, $evaluation['errors'] );
		self::assertStringContainsString( 'RAN_BOOSTER_PORTABILITY_API_VERSION=4', $evaluation['errors'][0] );
		self::assertStringContainsString( 'Core provides 5', $evaluation['errors'][0] );
	}

	public function test_undefined_core_api_constant_fails(): void {
		$declarations                     = $this->sample_declarations( 5 );
		$declarations[0]['required_apis'] = array(
			'RAN_BOOSTER_REMOVED_API_VERSION' => 1,
		);

		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$declarations,
			array()
		);

		self::assertCount( 1, $evaluation['errors'] );
		self::assertStringContainsString( 'undefined Core API constant RAN_BOOSTER_REMOVED_API_VERSION', $evaluation['errors'][0] );
	}

	public function test_stale_allowlist_entry_fails_when_extension_already_matches_core(): void {
		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$this->sample_declarations( 5 ),
			array( $this->sample_allowlist_entry( 5 ) )
		);

		self::assertCount( 1, $evaluation['errors'] );
		self::assertStringContainsString( 'Stale allowlist entry', $evaluation['errors'][0] );
		self::assertStringContainsString( 'already matches Core 5', $evaluation['errors'][0] );
	}

	public function test_stale_allowlist_entry_fails_when_extension_id_no_longer_exists(): void {
		$entry       = $this->sample_allowlist_entry( 4 );
		$entry['id'] = 'ran-booster-removed-addon';

		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$this->sample_declarations( 5 ),
			array( $entry )
		);

		self::assertCount( 1, $evaluation['errors'] );
		self::assertStringContainsString( 'Stale allowlist entry', $evaluation['errors'][0] );
		self::assertStringContainsString( 'ran-booster-removed-addon', $evaluation['errors'][0] );
	}

	public function test_stale_allowlist_entry_fails_when_constant_no_longer_exists(): void {
		$entry                 = $this->sample_allowlist_entry( 4 );
		$entry['api_constant'] = 'RAN_BOOSTER_OBSOLETE_API_VERSION';

		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$this->sample_declarations( 5 ),
			array( $entry )
		);

		self::assertCount( 1, $evaluation['errors'] );
		self::assertStringContainsString( 'Stale allowlist entry', $evaluation['errors'][0] );
		self::assertStringContainsString( 'RAN_BOOSTER_OBSOLETE_API_VERSION', $evaluation['errors'][0] );
	}

	public function test_stale_allowlist_entry_fails_when_expected_pinned_version_drifts(): void {
		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$this->sample_declarations( 3 ),
			array( $this->sample_allowlist_entry( 4 ) )
		);

		self::assertNotSame( array(), $evaluation['errors'] );
		$joined = implode( "\n", $evaluation['errors'] );
		self::assertStringContainsString( 'Stale allowlist entry', $joined );
		self::assertStringContainsString( 'expected_pinned_version=4', $joined );
	}

	public function test_strict_semver_validation_and_beta_exception_boundaries(): void {
		// Malformed versions must be rejected and never grant the beta allowlist exception.
		foreach ( array( '01.0.0-beta.1', '1.0.0-beta.', '1.0.0-', '1.0.0-beta.01', '1.0', '' ) as $malformed ) {
			self::assertNull( ListedExtensionVerifier::parse_semver( $malformed ), "Expected malformed: {$malformed}" );
			self::assertFalse( ListedExtensionVerifier::is_beta_prerelease( $malformed ), "Malformed version must not be beta: {$malformed}" );

			$evaluation = ListedExtensionVerifier::evaluate_layer_one(
				$malformed,
				$this->sample_core_apis(),
				$this->sample_declarations( 4 ),
				array( $this->sample_allowlist_entry( 4 ) )
			);
			$joined     = implode( "\n", $evaluation['errors'] );
			self::assertStringContainsString( 'Core Version header is missing or malformed', $joined, "Expected malformed error for {$malformed}" );
			self::assertStringContainsString( 'must be empty for non-beta Core version', $joined, "Expected allowlist rejection for {$malformed}" );
			self::assertSame( array(), $evaluation['allowlisted_ids'], "Malformed version must never populate allowlisted_ids: {$malformed}" );
		}

		// Valid non-beta versions (including +build metadata, -alpha.*, -rc.*, stable, non-numeric beta) reject the allowlist.
		foreach ( array( '1.0.0+meta', '1.0.0-alpha.1', '1.0.0-rc.1', '1.0.0', '1.0.0-beta.foo', '1.0.0-beta' ) as $non_beta ) {
			self::assertNotNull( ListedExtensionVerifier::parse_semver( $non_beta ), "Expected valid SemVer: {$non_beta}" );
			self::assertFalse( ListedExtensionVerifier::is_beta_prerelease( $non_beta ), "Expected non-beta: {$non_beta}" );

			// Passes cleanly when allowlist is empty and APIs match.
			$clean = ListedExtensionVerifier::evaluate_layer_one(
				$non_beta,
				$this->sample_core_apis(),
				$this->sample_declarations( 5 ),
				array()
			);
			self::assertSame( array(), $clean['errors'], "Expected clean pass for valid SemVer {$non_beta}" );

			// Hard-fails when allowlist is non-empty.
			$blocked = ListedExtensionVerifier::evaluate_layer_one(
				$non_beta,
				$this->sample_core_apis(),
				$this->sample_declarations( 4 ),
				array( $this->sample_allowlist_entry( 4 ) )
			);
			$joined  = implode( "\n", $blocked['errors'] );
			self::assertStringNotContainsString( 'malformed', $joined, "Valid SemVer {$non_beta} must not be reported malformed" );
			self::assertStringContainsString( "must be empty for non-beta Core version {$non_beta}", $joined );
			self::assertStringContainsString( 'RAN_BOOSTER_PORTABILITY_API_VERSION=4, but Core provides 5', $joined );
		}

		// Valid `-beta.<numeric>` prerelease admits tracked allowlist.
		$beta = ListedExtensionVerifier::parse_semver( '1.0.0-beta.55' );
		self::assertNotNull( $beta );
		self::assertTrue( $beta['is_beta'] );
		self::assertTrue( ListedExtensionVerifier::is_beta_prerelease( '1.0.0-beta.55' ) );
	}

	public function test_duplicate_allowlist_entry_fails(): void {
		$entry      = $this->sample_allowlist_entry( 4 );
		$evaluation = ListedExtensionVerifier::evaluate_layer_one(
			'1.0.0-beta.55',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array( $entry, $entry )
		);

		self::assertCount( 1, $evaluation['errors'] );
		self::assertStringContainsString( 'Duplicate allowlist entry', $evaluation['errors'][0] );
	}

	public function test_composer_php_constraint_evaluation_handles_standard_ranges_and_rejects_malformed(): void {
		foreach ( array( '^8.2', '^8.3', '^8.3@stable', '>=8.3@dev', '>=8.2', '>=8.3 <8.4', '>=8.3 <9.0', '>=8.2, <8.6', '~8.2', '~8.3.0', '8.3.*', '8.*', '*', '8.2 - 8.4', '^8.2 || ^8.3', '^8.4 || ^8.3' ) as $compatible ) {
			self::assertTrue(
				ListedExtensionVerifier::satisfies_composer_version_constraint( '8.3.0', $compatible ),
				"Expected 8.3.0 to satisfy {$compatible}"
			);
		}

		foreach ( array( '^8.4', '>=8.4', '>=8.3.1', '~8.2.0', '8.4.*', '8.2.*', '8.4 - 8.5', '^8.4 || ^9.0', '<8.3' ) as $incompatible ) {
			self::assertFalse(
				ListedExtensionVerifier::satisfies_composer_version_constraint( '8.3.0', $incompatible ),
				"Expected 8.3.0 NOT to satisfy {$incompatible}"
			);
		}

		foreach ( array( '', '   ', 'invalid', '^8.3 || ', '^8.3 || invalid', 'invalid || ^8.3', '>=8.3@unknown' ) as $malformed ) {
			try {
				ListedExtensionVerifier::satisfies_composer_version_constraint( '8.3.0', $malformed );
				self::fail( "Expected RuntimeException for malformed Composer constraint '{$malformed}'." );
			} catch ( RuntimeException $exception ) {
				self::assertNotSame( '', $exception->getMessage() );
			}
		}
	}

	public function test_download_retry_classification_retries_only_transient_failures(): void {
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( false, 0, false ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( false, 0, false, 28 ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( true, 408, false ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( false, 408, false, 28 ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( true, 429, false ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( false, 429, false, 18 ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( true, 500, false ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( true, 502, false ) );
		self::assertTrue( ListedExtensionVerifier::is_retryable_download_failure( true, 503, false ) );

		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( true, 404, false ) );
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( true, 403, false ) );
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( true, 400, false ) );
		// Deterministic 4xx client errors must take precedence over cURL transfer errors (e.g. partial 403/404 body).
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( false, 403, false, 18 ) );
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( false, 404, false, 56 ) );
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( true, 403, false, 18 ) );
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( true, 404, false, 56 ) );
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( false, 0, true ) );
		self::assertFalse( ListedExtensionVerifier::is_retryable_download_failure( true, 503, true ) );
	}

	/**
	 * @return array<string, int>
	 */
	private function sample_core_apis(): array {
		return array(
			'RAN_BOOSTER_PROVIDER_API_VERSION'          => 15,
			'RAN_BOOSTER_ADDON_API_VERSION'             => 17,
			'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
			'RAN_BOOSTER_PORTABILITY_API_VERSION'       => 5,
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function sample_declarations( int $migrator_portability_version ): array {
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

	/**
	 * @return array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}
	 */
	private function sample_allowlist_entry( int $expected_pinned_version ): array {
		return array(
			'id'                      => 'ran-booster-wp-pusher-migrator',
			'api_constant'            => 'RAN_BOOSTER_PORTABILITY_API_VERSION',
			'expected_pinned_version' => $expected_pinned_version,
			'tracking_issue'          => 'https://github.com/RocketsAreNostalgic/ran-booster/issues/1390',
		);
	}

	private function read_text( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Offline unit gate reads local repository files without WordPress loaded.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents, "Could not read {$path}." );

		return $contents;
	}
}
