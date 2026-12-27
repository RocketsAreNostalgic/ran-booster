<?php
/**
 * Unit and inline-view tests for SecretsStorageSetupPresenter provisioning, recovery, redaction, and file-mod causes.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Secrets/SecretsStorageWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;

final class SecretsStorageSetupPresenterTest extends TestCase {

	private const DEFAULT_CANDIDATE  = '/private/.ran-booster/0123456789abcdef/ran-booster-store.json';
	private const RECOVERY_CANDIDATE = '/private/.ran-booster/abcdef0123456789/ran-booster-store.json';
	private const CURRENT_CANDIDATE  = '/private/current/ran-booster-store.json';
	private const SITE_CANDIDATE     = '/private/site/.ran-booster/0123456789abcdef/ran-booster-store.json';
	private const SITE_RECOVERY      = '/private/site/.ran-booster/abcdef0123456789/ran-booster-store.json';
	private const CANARY_CANDIDATE   = '/private/canary/ran-booster-store.json';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['ran_booster_admin_test_translations']       = array();
		$GLOBALS['ran_booster_repository_admin_translations'] = array();
		$GLOBALS['ran_booster_secrets_test_translations']     = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_repository_admin_translations'],
			$GLOBALS['ran_booster_secrets_test_translations'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts']
		);

		parent::tearDown();
	}

	public function test_builds_exact_owner_only_manual_fallback_for_the_protected_overview(): void {
		$candidate = "/srv/private site/.ran-booster/0123456789abcdef/secrets'file.json";
		$root      = $this->repo_root();
		$payload   = $this->build_payload(
			SecretsStorageProvisioningResult::setup_available( $candidate ),
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
			$root
		);

		self::assertTrue( $payload['can_provision'] );
		self::assertSame( $candidate, $payload['candidate_path'] );
		self::assertSame( '/srv/private site/.ran-booster/0123456789abcdef', $payload['candidate_directory'] );
		self::assertSame(
			array(
				"test ! -L '/srv/private site/.ran-booster' && test ! -L '/srv/private site/.ran-booster/0123456789abcdef' && install -d -m 700 -- '/srv/private site/.ran-booster' '/srv/private site/.ran-booster/0123456789abcdef'",
			),
			$payload['directory_commands']
		);
		self::assertSame(
			array(
				'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/srv/private site/.ran-booster/0123456789abcdef' );",
				'wp_cli' => 'wp --path=' . escapeshellarg( $root )
					. " config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/srv/private site/.ran-booster/0123456789abcdef' --type=constant",
			),
			$payload['config_alternatives']
		);
		self::assertStringContainsString( 'not a symbolic link', (string) $payload['manual_preflight'] );
	}

	public function test_translates_preflight_and_storage_result_without_changing_protected_codes_paths_or_commands(): void {
		$preflight_source = 'Before running these commands, verify every existing path component is a real directory owned by the WordPress account and is not a symbolic link.';
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']       = array( $preflight_source => 'Translated preflight guidance.' );
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster'] = $GLOBALS['ran_booster_admin_test_translations']['ran-booster'];
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster']     = array(
			'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.' => 'Stockage sécurisé disponible.',
		);

		$preflight_payload = $this->build_payload( SecretsStorageProvisioningResult::setup_available( self::DEFAULT_CANDIDATE ) );
		self::assertSame( 'Translated preflight guidance.', $preflight_payload['manual_preflight'] );
		self::assertSame( self::DEFAULT_CANDIDATE, $preflight_payload['candidate_path'] );
		self::assertCount( 1, $preflight_payload['directory_commands'] );

		$result_payload = $this->build_payload( SecretsStorageProvisioningResult::setup_available( self::CANARY_CANDIDATE ) );
		self::assertSame( 'Stockage sécurisé disponible.', $result_payload['message'] );
		self::assertSame( 'setup_available', $result_payload['reason_code'] );
		self::assertSame( self::CANARY_CANDIDATE, $result_payload['candidate_path'] );
	}

	public function test_unsupported_and_redacted_results_omit_sensitive_paths_and_commands(): void {
		$unsupported = $this->build_payload( SecretsStorageProvisioningResult::unsupported( 'sodium_unavailable', 'The Sodium extension is required.' ) );
		self::assertSame( 'sodium_unavailable', $unsupported['reason_code'] );
		self::assert_redacted_payload( $unsupported );

		$redacted = $this->build_payload(
			SecretsStorageProvisioningResult::manual_required(
				'location_unavailable',
				'No safe location.',
				self::CANARY_CANDIDATE,
				array(
					array(
						'directory' => '/private/canary',
						'code'      => 'fixture_rejection',
						'reason'    => 'Fixture path rejected.',
						'component' => '/private',
					),
				)
			),
			wordpress_root: $this->repo_root(),
			include_sensitive_details: false
		);
		self::assertSame( 'location_unavailable', $redacted['reason_code'] );
		self::assert_redacted_payload( $redacted );
		self::assertNull( $redacted['path_source'] );
		self::assertNull( $redacted['manual_preflight'] );
		self::assertNull( $redacted['recovery'] );
	}

	public function test_configured_statuses_keep_the_protected_path_without_offering_setup_commands(): void {
		$results = array(
			SecretsStorageProvisioningResult::path_configured(
				candidate_path: self::CANARY_CANDIDATE,
				path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			SecretsStorageProvisioningResult::storage_healthy( self::CANARY_CANDIDATE, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL ),
			SecretsStorageProvisioningResult::storage_needs_attention( self::CANARY_CANDIDATE, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL ),
		);

		foreach ( $results as $result ) {
			$payload = $this->build_payload( $result );
			self::assertSame( self::CANARY_CANDIDATE, $payload['candidate_path'] );
			self::assertSame( '/private/canary', $payload['candidate_directory'] );
			self::assertSame( $result->path_source(), $payload['path_source'] );
			self::assertFalse( $payload['can_provision'] );
			self::assertNull( $payload['manual_preflight'] );
			self::assertSame( array(), $payload['directory_commands'] );
			self::assertNull( $payload['config_alternatives'] );
		}
	}

	#[DataProvider( 'discarded_candidate_reason_cases' )]
	public function test_privileged_overview_localizes_known_discarded_candidate_reasons_without_changing_diagnostics(
		string $code,
		?string $source_message,
		string $expected_reason
	): void {
		if ( null !== $source_message ) {
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'][ $source_message ]       = $expected_reason;
			$GLOBALS['ran_booster_repository_admin_translations']['ran-booster'][ $source_message ] = $expected_reason;
		}
		$candidate = array(
			'directory' => '/var/www/account/.ran-booster/0123456789abcdef',
			'code'      => $code,
			'reason'    => 'Original resolver reason.',
			'component' => '/var/www',
		);
		$payload   = $this->build_payload(
			SecretsStorageProvisioningResult::manual_required(
				code: 'location_unavailable',
				message: 'No safe location.',
				candidate_path: null,
				discarded_candidates: array( $candidate )
			)
		);

		self::assertSame( array( array_merge( $candidate, array( 'reason' => $expected_reason ) ) ), $payload['discarded_candidates'] );
	}

	/** @return iterable<string, array{string, string|null, string}> */
	public static function discarded_candidate_reason_cases(): iterable {
		$reasons = array(
			'invalid_candidate_path'                 => 'The candidate is not a valid absolute ran-booster-store.json path.',
			'temporary_storage'                      => 'The candidate is inside the operating system temporary directory.',
			'inside_unsafe_boundary'                 => 'The candidate is inside a public web or version-control directory.',
			'private_anchor_unavailable'             => 'The private account directory is missing, is not a directory or is a symbolic link.',
			'symlink_or_unreadable_component'        => 'A path component is a symbolic link or could not be inspected.',
			'storage_file_not_regular'               => 'The existing storage target is not a regular file.',
			'storage_file_hard_linked'               => 'The existing storage target has more than one hard link.',
			'path_component_not_directory'           => 'A path component is not a directory.',
			'world_writable_host_ancestor'           => 'A host directory is writable by every local user, so the private account path could be replaced.',
			'php_accessible_group_writable_ancestor' => 'A group-writable host directory is owned by, writable by or grouped with the PHP process, so the private account path could be replaced.',
			'broad_private_path_permissions'         => 'A private path component is writable by its group or by other users.',
			'private_anchor_not_owned'               => 'The private account directory is not writable and owned by the PHP process user.',
		);
		foreach ( $reasons as $code => $reason ) {
			yield $code => array( $code, $reason, 'Translated reason: ' . $code );
		}
		yield 'unknown code' => array( 'future_reason', null, 'Original resolver reason.' );
	}

	public function test_builds_adoption_and_reset_offers_only_for_eligible_states_and_privileged_callers(): void {
		$available = $this->build_payload(
			self::needs_attention(),
			recovery: self::recovery( 'available', self::RECOVERY_CANDIDATE, str_repeat( 'a', 64 ) )
		)['recovery'];
		self::assertNotNull( $available );
		self::assertTrue( $available['can_adopt'] );
		self::assertFalse( $available['can_reset'] );
		self::assertSame( self::RECOVERY_CANDIDATE, $available['candidate_path'] );
		self::assertSame( dirname( self::RECOVERY_CANDIDATE ), $available['candidate_directory'] );

		$blocked = $this->build_payload(
			self::needs_attention( self::CURRENT_CANDIDATE, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL ),
			recovery: self::recovery( 'blocked' )
		)['recovery'];
		self::assertNotNull( $blocked );
		self::assertFalse( $blocked['can_adopt'] );
		self::assertFalse( $blocked['can_reset'] );
		self::assertNull( $blocked['candidate_path'] );

		$reset_recovery = self::recovery( 'reset_available', confirmation: SecretsStorageProvisioner::RESET_CONFIRMATION );
		foreach ( array( 'storage_file_missing', 'storage_key_missing' ) as $reason ) {
			$recovery = $this->build_payload( self::needs_attention( self::CURRENT_CANDIDATE, reason: $reason ), recovery: $reset_recovery )['recovery'];
			self::assertNotNull( $recovery );
			self::assertTrue( $recovery['can_reset'] );
			self::assertFalse( $recovery['can_adopt'] );
			self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $recovery['reset_confirmation'] );
		}

		self::assertNull(
			$this->build_payload( self::needs_attention( self::CURRENT_CANDIDATE ), include_sensitive_details: false, recovery: $reset_recovery )['recovery']
		);

		// Refuse reset projection for manual and unknown path sources regardless of file_mods policy.
		foreach ( array( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN ) as $source ) {
			foreach ( array( true, false ) as $file_mods_allowed ) {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;
				$recovery = $this->build_payload(
					self::needs_attention( '/private/custom/ran-booster-store.json', $source, 'storage_file_missing' ),
					recovery: $reset_recovery
				)['recovery'];
				self::assertNotNull( $recovery );
				self::assertSame( 'blocked', $recovery['state'] );
				self::assertFalse( $recovery['can_reset'] );
				self::assertNull( $recovery['reset_confirmation'] );
			}
		}
	}

	public function test_file_mods_disabled_blocks_setup_adoption_and_reset_while_keeping_manual_instructions(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$root = $this->repo_root();

		$setup = $this->build_payload( SecretsStorageProvisioningResult::setup_available( self::DEFAULT_CANDIDATE ), wordpress_root: $root );
		self::assertTrue( $setup['file_mods_disabled'] );
		self::assertFalse( $setup['can_provision'] );
		self::assertSame( 'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.', $setup['message'] );
		self::assertSame( self::DEFAULT_CANDIDATE, $setup['candidate_path'] );
		self::assertNotNull( $setup['manual_preflight'] );
		self::assertCount( 1, $setup['directory_commands'] );
		self::assertNotNull( $setup['config_alternatives'] );

		$adopt = $this->build_payload(
			self::needs_attention(),
			wordpress_root: $root,
			recovery: self::recovery( 'available', self::RECOVERY_CANDIDATE, str_repeat( 'a', 64 ) )
		);
		$reset = $this->build_payload(
			self::needs_attention( reason: 'storage_file_missing' ),
			wordpress_root: $root,
			recovery: self::recovery( 'reset_available', confirmation: SecretsStorageProvisioner::RESET_CONFIRMATION )
		);
		foreach ( array(
			array( $adopt, 'available', dirname( self::RECOVERY_CANDIDATE ) ),
			array( $reset, 'reset_available', null ),
		) as list( $payload, $expected_state, $expected_dir ) ) {
			self::assertTrue( $payload['file_mods_disabled'] );
			self::assertNotNull( $payload['recovery'] );
			self::assertSame( $expected_state, $payload['recovery']['state'] );
			self::assertFalse( $payload['recovery']['can_adopt'] );
			self::assertFalse( $payload['recovery']['can_reset'] );
			if ( null !== $expected_dir ) {
				self::assertSame( $expected_dir, $payload['recovery']['candidate_directory'] );
			}
		}
	}

	public function test_builds_copy_paste_define_alternatives_for_manual_adoption_when_wp_config_is_not_writable(): void {
		$root    = $this->repo_root();
		$payload = $this->build_payload(
			self::needs_attention( self::SITE_CANDIDATE ),
			wordpress_root: $root,
			recovery: self::recovery( 'manual_required', self::SITE_RECOVERY )
		);

		self::assertNotNull( $payload['recovery'] );
		self::assertSame( 'manual_required', $payload['recovery']['state'] );
		self::assertFalse( $payload['recovery']['can_adopt'] );
		self::assertSame( dirname( self::SITE_RECOVERY ), $payload['recovery']['candidate_directory'] );
		self::assertSame(
			array(
				'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/site/.ran-booster/abcdef0123456789' );",
				'wp_cli' => 'wp --path=' . escapeshellarg( $root )
					. " config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/private/site/.ran-booster/abcdef0123456789' --type=constant",
			),
			$payload['recovery']['config_alternatives']
		);

		// Paths containing single quotes and backslashes are escaped for PHP single-quoted literals.
		$tricky_store    = "/srv/o'reilly\\vault/.ran-booster/abcdef0123456789/ran-booster-store.json";
		$expected_define = "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/srv/o\\'reilly\\\\vault/.ran-booster/abcdef0123456789' );";
		self::assertSame(
			$expected_define,
			$this->build_payload( SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', 'wp-config.php is not writable.', $tricky_store ), wordpress_root: $root )['config_alternatives']['define'] ?? null
		);
		self::assertSame(
			$expected_define,
			$this->build_payload( self::needs_attention( self::SITE_CANDIDATE ), wordpress_root: $root, recovery: self::recovery( 'manual_required', $tricky_store ) )['recovery']['config_alternatives']['define'] ?? null
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_disabled_cause_attributes_disallow_file_mods_constant_and_renders_inline(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress policy constant.
		define( 'DISALLOW_FILE_MODS', true );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$payload = $this->build_payload( SecretsStorageProvisioningResult::setup_available( self::DEFAULT_CANDIDATE ) );
		self::assertTrue( $payload['file_mods_disabled'] );
		self::assertSame( 'Cause: the DISALLOW_FILE_MODS constant is enabled in wp-config.php.', $payload['file_mods_disabled_cause'] );

		$html = self::render_storage_view( $payload );
		self::assertStringContainsString( 'This site does not allow file changes, so Booster cannot change its secure storage.', $html );
		self::assertStringContainsString( 'Cause: the DISALLOW_FILE_MODS constant is enabled in wp-config.php.', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-storage-file-mods-reason"', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_disabled_cause_attributes_filter_basename_only_and_redacts_when_unprivileged(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$root        = sys_get_temp_dir() . '/booster-storage-file-mod-' . bin2hex( random_bytes( 8 ) );
		$plugin_dir  = $root . '/private-server-path/plugins';
		$plugin_file = $plugin_dir . '/site-lockdown/site-lockdown.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable plugin fixture directory.
		mkdir( dirname( $plugin_file ), 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable plugin closure fixture.
		file_put_contents( $plugin_file, "<?php\nreturn static fn (): bool => false;\n" );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
			$closure = require $plugin_file;
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			$set_callbacks = static function ( array $callbacks ): void {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
				$GLOBALS['wp_filter'] = array( 'file_mod_allowed' => (object) array( 'callbacks' => array( 10 => $callbacks ) ) );
			};
			$set_callbacks( array( 'site_lockdown' => array( 'function' => $closure ) ) );

			$setup      = SecretsStorageProvisioningResult::setup_available( self::DEFAULT_CANDIDATE );
			$privileged = $this->build_payload( $setup );
			self::assertSame( 'Cause: a file_mod_allowed filter (registered by plugin site-lockdown).', $privileged['file_mods_disabled_cause'] );
			self::assertStringNotContainsString( 'private-server-path', (string) $privileged['file_mods_disabled_cause'] );
			self::assertStringNotContainsString( $root, (string) $privileged['file_mods_disabled_cause'] );
			self::assertStringContainsString(
				'This site does not allow file changes, so Booster cannot change its secure storage. Cause: a file_mod_allowed filter (registered by plugin site-lockdown).',
				self::render_storage_view( $privileged )
			);

			// Translated plugin nouns and wrapper sentence localize cleanly without splicing untranslated English nouns.
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
				'plugin %s' => 'extension %s',
				'Cause: a file_mod_allowed filter (registered by %s).' => 'Cause : filtre file_mod_allowed (enregistré par %s).',
			);
			self::assertSame( 'Cause : filtre file_mod_allowed (enregistré par extension site-lockdown).', $this->build_payload( $setup )['file_mods_disabled_cause'] );
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array();

			self::assertSame(
				'Cause: a file_mod_allowed filter callback is disabling file modifications.',
				$this->build_payload( $setup, include_sensitive_details: false )['file_mods_disabled_cause']
			);

			// Mixed hook table with an unattributable callback degrades to generic filter attribution (never blames site-lockdown).
			$set_callbacks(
				array(
					'unattributable' => array( 'function' => static fn (): bool => false ),
					'site_lockdown'  => array( 'function' => $closure ),
				)
			);
			self::assertSame(
				'Cause: a file_mod_allowed filter callback is disabling file modifications.',
				$this->build_payload( $setup )['file_mods_disabled_cause']
			);
		} finally {
			self::remove_temp_dir( $root );
		}
	}

	/**
	 * @param array<string, mixed>|null $recovery
	 * @return array<string, mixed>
	 */
	private function build_payload(
		SecretsStorageProvisioningResult $result,
		string $action_url = '/admin',
		string $wordpress_root = '',
		bool $include_sensitive_details = true,
		?array $recovery = null
	): array {
		return ( new SecretsStorageSetupPresenter() )->build( $result, $action_url, $wordpress_root, $include_sensitive_details, $recovery );
	}

	private static function needs_attention(
		string $candidate = self::DEFAULT_CANDIDATE,
		string $source = SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
		?string $reason = null
	): SecretsStorageProvisioningResult {
		return null === $reason
			? SecretsStorageProvisioningResult::storage_needs_attention( $candidate, $source )
			: SecretsStorageProvisioningResult::storage_needs_attention( $candidate, $source, $reason );
	}

	/** @return array<string, mixed> */
	private static function recovery(
		string $state,
		?string $candidate_path = null,
		?string $token = null,
		?string $confirmation = null
	): array {
		$recovery = array(
			'state'          => $state,
			'message'        => 'Recovery state: ' . $state,
			'candidate_path' => $candidate_path,
			'token'          => $token,
		);
		if ( null !== $confirmation ) {
			$recovery['confirmation'] = $confirmation;
		}
		return $recovery;
	}

	private function repo_root(): string {
		return (string) realpath( dirname( __DIR__, 2 ) );
	}

	/** @param array<string, mixed> $payload */
	private static function assert_redacted_payload( array $payload ): void {
		self::assertFalse( $payload['can_provision'] );
		self::assertNull( $payload['candidate_path'] );
		self::assertNull( $payload['candidate_directory'] );
		self::assertSame( array(), $payload['discarded_candidates'] );
		self::assertSame( array(), $payload['directory_commands'] );
		self::assertNull( $payload['config_alternatives'] );
	}

	/** @param array<string, mixed> $secrets_storage */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Bound by variable name for the required settings-storage.php view.
	private static function render_storage_view( array $secrets_storage ): string {
		$secrets_storage_error                = null;
		$credential_storage_documentation_url = 'https://example.test/docs#ran-booster-credential-storage';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		return (string) ob_get_clean();
	}

	private static function remove_temp_dir( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$entries = scandir( $directory );
		foreach ( array_diff( is_array( $entries ) ? $entries : array(), array( '.', '..' ) ) as $entry ) {
			$path = $directory . '/' . $entry;
			if ( is_dir( $path ) ) {
				self::remove_temp_dir( $path );
			} elseif ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test file.
				unlink( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable test directory.
		rmdir( $directory );
	}
}
