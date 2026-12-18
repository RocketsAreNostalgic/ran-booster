<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Secrets/SecretsStorageWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageProvisioner;

final class SecretsStorageSetupPresenterTest extends TestCase {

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
		$root      = (string) realpath( dirname( __DIR__, 2 ) );
		$payload   = ( new SecretsStorageSetupPresenter() )->build(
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

	public function test_builds_translated_manual_preflight_without_changing_commands_or_paths(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']       = array(
			'Before running these commands, verify every existing path component is a real directory owned by the WordPress account and is not a symbolic link.' => 'Translated preflight guidance.',
		);
		$GLOBALS['ran_booster_repository_admin_translations']['ran-booster'] = $GLOBALS['ran_booster_admin_test_translations']['ran-booster'];

		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			'/admin'
		);

		self::assertSame( 'Translated preflight guidance.', $payload['manual_preflight'] );
		self::assertSame( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', $payload['candidate_path'] );
		self::assertSame( 1, count( $payload['directory_commands'] ) );
	}

	public function test_unsupported_status_contains_no_path_or_manual_command(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::unsupported(
				'sodium_unavailable',
				'The Sodium extension is required.'
			),
			'/admin'
		);

		self::assertFalse( $payload['can_provision'] );
		self::assertSame( 'sodium_unavailable', $payload['reason_code'] );
		self::assertNull( $payload['candidate_path'] );
		self::assertNull( $payload['candidate_directory'] );
		self::assertSame( array(), $payload['discarded_candidates'] );
		self::assertSame( array(), $payload['directory_commands'] );
		self::assertNull( $payload['config_alternatives'] );
	}

	public function test_presents_translated_storage_result_without_changing_its_protected_code_or_path(): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.' => 'Stockage sécurisé disponible.',
		);
		$candidate = '/private/canary/ran-booster-store.json';
		$payload   = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::setup_available( $candidate ),
			'/admin'
		);

		self::assertSame( 'Stockage sécurisé disponible.', $payload['message'] );
		self::assertSame( 'setup_available', $payload['reason_code'] );
		self::assertSame( $candidate, $payload['candidate_path'] );
	}

	public function test_configured_statuses_keep_the_protected_path_without_offering_setup_commands(): void {
		$results = array(
			SecretsStorageProvisioningResult::path_configured(
				candidate_path: '/private/canary/ran-booster-store.json',
				path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			SecretsStorageProvisioningResult::storage_healthy(
				'/private/canary/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL
			),
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/canary/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL
			),
		);

		foreach ( $results as $result ) {
			$payload = ( new SecretsStorageSetupPresenter() )->build(
				$result,
				'/admin'
			);

			self::assertSame( '/private/canary/ran-booster-store.json', $payload['candidate_path'] );
			self::assertSame( '/private/canary', $payload['candidate_directory'] );
			self::assertSame( $result->path_source(), $payload['path_source'] );
			self::assertFalse( $payload['can_provision'] );
			self::assertNull( $payload['manual_preflight'] );
			self::assertSame( array(), $payload['directory_commands'] );
			self::assertNull( $payload['config_alternatives'] );
		}
	}

	public function test_sensitive_setup_details_are_redacted_for_auser_without_both_capabilities(): void {
		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::manual_required(
				'location_unavailable',
				'No safe location.',
				null,
				array(
					array(
						'directory' => '/private/canary',
						'code'      => 'fixture_rejection',
						'reason'    => 'Fixture path rejected.',
						'component' => '/private',
					),
				)
			),
			'/admin',
			(string) realpath( dirname( __DIR__, 2 ) ),
			false
		);

		self::assertFalse( $payload['can_provision'] );
		self::assertSame( 'location_unavailable', $payload['reason_code'] );
		self::assertNull( $payload['candidate_path'] );
		self::assertNull( $payload['candidate_directory'] );
		self::assertNull( $payload['path_source'] );
		self::assertSame( array(), $payload['discarded_candidates'] );
		self::assertNull( $payload['manual_preflight'] );
		self::assertSame( array(), $payload['directory_commands'] );
		self::assertNull( $payload['config_alternatives'] );
		self::assertNull( $payload['recovery'] );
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
		$discarded = array(
			array(
				'directory' => '/var/www/account/.ran-booster/0123456789abcdef',
				'code'      => $code,
				'reason'    => 'Original resolver reason.',
				'component' => '/var/www',
			),
		);
		$payload   = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::manual_required(
				code: 'location_unavailable',
				message: 'No safe location.',
				candidate_path: null,
				discarded_candidates: $discarded
			),
			'/admin'
		);

		self::assertSame(
			array(
				array(
					'directory' => '/var/www/account/.ran-booster/0123456789abcdef',
					'code'      => $code,
					'reason'    => $expected_reason,
					'component' => '/var/www',
				),
			),
			$payload['discarded_candidates']
		);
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

	public function test_builds_an_adoption_offer_only_for_an_available_recovery_state(): void {
		$recovery_path = '/private/.ran-booster/abcdef0123456789/ran-booster-store.json';
		$payload       = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			'/admin',
			'',
			true,
			array(
				'state'          => 'available',
				'message'        => 'Authenticated prior storage found.',
				'candidate_path' => $recovery_path,
				'token'          => str_repeat( 'a', 64 ),
			)
		);

		self::assertNotNull( $payload['recovery'] );
		self::assertTrue( $payload['recovery']['can_adopt'] );
		self::assertFalse( $payload['recovery']['can_reset'] );
		self::assertSame( $recovery_path, $payload['recovery']['candidate_path'] );
		self::assertSame( dirname( $recovery_path ), $payload['recovery']['candidate_directory'] );

		$blocked = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/current/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL
			),
			'/admin',
			'',
			true,
			array(
				'state'          => 'blocked',
				'message'        => 'Unsafe prior storage found.',
				'candidate_path' => null,
				'token'          => null,
			)
		);
		self::assertNotNull( $blocked['recovery'] );
		self::assertFalse( $blocked['recovery']['can_adopt'] );
		self::assertFalse( $blocked['recovery']['can_reset'] );
		self::assertNull( $blocked['recovery']['candidate_path'] );
	}

	public function test_builds_the_same_explicit_reset_offer_for_either_incomplete_storage_half(): void {
		foreach ( array( 'storage_file_missing', 'storage_key_missing' ) as $reason ) {
			$payload = ( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::storage_needs_attention(
					'/private/current/ran-booster-store.json',
					SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
					$reason
				),
				'/admin',
				'',
				true,
				array(
					'state'          => 'reset_available',
					'message'        => 'One storage half is missing.',
					'candidate_path' => null,
					'token'          => null,
					'confirmation'   => SecretsStorageProvisioner::RESET_CONFIRMATION,
				)
			);

			self::assertNotNull( $payload['recovery'] );
			self::assertTrue( $payload['recovery']['can_reset'] );
			self::assertFalse( $payload['recovery']['can_adopt'] );
			self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $payload['recovery']['reset_confirmation'] );
		}

		$redacted = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/current/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			'/admin',
			'',
			false,
			array(
				'state'        => 'reset_available',
				'message'      => 'An orphaned key was found.',
				'confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
			)
		);
		self::assertNull( $redacted['recovery'] );
	}

	public function test_file_mods_disabled_blocks_setup_adoption_and_reset_while_keeping_manual_instructions(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$candidate = '/private/.ran-booster/0123456789abcdef/ran-booster-store.json';
		$root      = (string) realpath( dirname( __DIR__, 2 ) );

		$setup = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::setup_available( $candidate ),
			'/admin',
			$root
		);
		self::assertTrue( $setup['file_mods_disabled'] );
		self::assertFalse( $setup['can_provision'] );
		self::assertSame( 'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.', $setup['message'] );
		self::assertSame( $candidate, $setup['candidate_path'] );
		self::assertNotNull( $setup['manual_preflight'] );
		self::assertCount( 1, $setup['directory_commands'] );
		self::assertNotNull( $setup['config_alternatives'] );

		$adopt = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				$candidate,
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			'/admin',
			$root,
			true,
			array(
				'state'          => 'available',
				'message'        => 'Authenticated prior storage found.',
				'candidate_path' => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
				'token'          => str_repeat( 'a', 64 ),
			)
		);
		self::assertTrue( $adopt['file_mods_disabled'] );
		self::assertNotNull( $adopt['recovery'] );
		self::assertSame( 'available', $adopt['recovery']['state'] );
		self::assertFalse( $adopt['recovery']['can_adopt'] );
		self::assertFalse( $adopt['recovery']['can_reset'] );
		self::assertSame( '/private/.ran-booster/abcdef0123456789', $adopt['recovery']['candidate_directory'] );

		$reset = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				$candidate,
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
				'storage_file_missing'
			),
			'/admin',
			$root,
			true,
			array(
				'state'        => 'reset_available',
				'message'      => 'One storage half is missing.',
				'confirmation' => SecretsStorageProvisioner::RESET_CONFIRMATION,
			)
		);
		self::assertTrue( $reset['file_mods_disabled'] );
		self::assertNotNull( $reset['recovery'] );
		self::assertSame( 'reset_available', $reset['recovery']['state'] );
		self::assertFalse( $reset['recovery']['can_adopt'] );
		self::assertFalse( $reset['recovery']['can_reset'] );
	}

	public function test_builds_copy_paste_define_alternatives_for_manual_adoption_when_wp_config_is_not_writable(): void {
		$recovery_path = '/private/site/.ran-booster/abcdef0123456789/ran-booster-store.json';
		$root          = (string) realpath( dirname( __DIR__, 2 ) );
		$payload       = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/site/.ran-booster/0123456789abcdef/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			'/admin',
			$root,
			true,
			array(
				'state'          => 'manual_required',
				'message'        => 'wp-config.php is not writable.',
				'candidate_path' => $recovery_path,
				'token'          => null,
			)
		);

		self::assertNotNull( $payload['recovery'] );
		self::assertSame( 'manual_required', $payload['recovery']['state'] );
		self::assertFalse( $payload['recovery']['can_adopt'] );
		self::assertSame( '/private/site/.ran-booster/abcdef0123456789', $payload['recovery']['candidate_directory'] );
		self::assertSame(
			array(
				'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/site/.ran-booster/abcdef0123456789' );",
				'wp_cli' => 'wp --path=' . escapeshellarg( $root )
					. " config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/private/site/.ran-booster/abcdef0123456789' --type=constant",
			),
			$payload['recovery']['config_alternatives']
		);

		// Paths containing single quotes and backslashes are escaped for PHP single-quoted literals.
		$tricky_dir   = "/srv/o'reilly\\vault/.ran-booster/abcdef0123456789";
		$tricky_setup = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::manual_required(
				'wp_config_not_writable',
				'wp-config.php is not writable.',
				$tricky_dir . '/ran-booster-store.json'
			),
			'/admin',
			$root
		);
		self::assertSame(
			"define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/srv/o\\'reilly\\\\vault/.ran-booster/abcdef0123456789' );",
			$tricky_setup['config_alternatives']['define'] ?? null
		);

		$tricky_adopt = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/site/.ran-booster/0123456789abcdef/ran-booster-store.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
			),
			'/admin',
			$root,
			true,
			array(
				'state'          => 'manual_required',
				'message'        => 'wp-config.php is not writable.',
				'candidate_path' => $tricky_dir . '/ran-booster-store.json',
				'token'          => null,
			)
		);
		self::assertSame(
			"define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/srv/o\\'reilly\\\\vault/.ran-booster/abcdef0123456789' );",
			$tricky_adopt['recovery']['config_alternatives']['define'] ?? null
		);
	}

	public function test_presenter_refuses_reset_projection_for_manual_and_unknown_path_sources(): void {
		foreach ( array( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN ) as $source ) {
			foreach ( array( true, false ) as $file_mods_allowed ) {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;
				$payload = ( new SecretsStorageSetupPresenter() )->build(
					SecretsStorageProvisioningResult::storage_needs_attention(
						'/private/custom/ran-booster-store.json',
						$source,
						'storage_file_missing'
					),
					'/admin',
					'',
					true,
					array(
						'state'          => 'reset_available',
						'message'        => 'Reset is blocked for custom paths.',
						'candidate_path' => null,
						'token'          => null,
						'confirmation'   => SecretsStorageProvisioner::RESET_CONFIRMATION,
					)
				);

				self::assertNotNull( $payload['recovery'] );
				self::assertSame( 'blocked', $payload['recovery']['state'] );
				self::assertFalse( $payload['recovery']['can_reset'] );
				self::assertNull( $payload['recovery']['reset_confirmation'] );
			}
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_file_mods_disabled_cause_attributes_disallow_file_mods_constant_and_renders_inline(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress policy constant.
		define( 'DISALLOW_FILE_MODS', true );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$payload = ( new SecretsStorageSetupPresenter() )->build(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			'/admin'
		);

		self::assertTrue( $payload['file_mods_disabled'] );
		self::assertSame( 'Cause: the DISALLOW_FILE_MODS constant is enabled in wp-config.php.', $payload['file_mods_disabled_cause'] );

		$secrets_storage                      = $payload;
		$secrets_storage_error                = null;
		$credential_storage_documentation_url = 'https://example.test/docs#ran-booster-credential-storage';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'This site does not allow file changes, so Booster cannot change its secure storage.', $html );
		self::assertStringContainsString( 'Cause: the DISALLOW_FILE_MODS constant is enabled in wp-config.php.', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-storage-file-mods-reason"', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_file_mods_disabled_cause_attributes_filter_basename_only_and_redacts_when_unprivileged(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$root       = sys_get_temp_dir() . '/booster-storage-file-mod-' . bin2hex( random_bytes( 8 ) );
		$plugin_dir = $root . '/private-server-path/plugins';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable plugin fixture directory.
		mkdir( $plugin_dir . '/site-lockdown', 0700, true );
		$plugin_file = $plugin_dir . '/site-lockdown/site-lockdown.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable plugin closure fixture.
		file_put_contents( $plugin_file, "<?php\nreturn static fn (): bool => false;\n" );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
			$closure = require $plugin_file;
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'site_lockdown' => array( 'function' => $closure ),
						),
					),
				),
			);

			$privileged = ( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
				'/admin'
			);
			self::assertSame( 'Cause: a file_mod_allowed filter (registered by plugin site-lockdown).', $privileged['file_mods_disabled_cause'] );
			self::assertStringNotContainsString( 'private-server-path', (string) $privileged['file_mods_disabled_cause'] );
			self::assertStringNotContainsString( $root, (string) $privileged['file_mods_disabled_cause'] );

			$secrets_storage                      = $privileged;
			$secrets_storage_error                = null;
			$credential_storage_documentation_url = 'https://example.test/docs#ran-booster-credential-storage';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'This site does not allow file changes, so Booster cannot change its secure storage. Cause: a file_mod_allowed filter (registered by plugin site-lockdown).', $html );

			// Translated plugin nouns and wrapper sentence localize cleanly without splicing untranslated English nouns.
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
				'plugin %s' => 'extension %s',
				'Cause: a file_mod_allowed filter (registered by %s).' => 'Cause : filtre file_mod_allowed (enregistré par %s).',
			);
			$localized = ( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
				'/admin'
			);
			self::assertSame( 'Cause : filtre file_mod_allowed (enregistré par extension site-lockdown).', $localized['file_mods_disabled_cause'] );
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array();

			$unprivileged = ( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
				'/admin',
				'',
				false
			);
			self::assertSame( 'Cause: a file_mod_allowed filter callback is disabling file modifications.', $unprivileged['file_mods_disabled_cause'] );

			// Mixed hook table with an unattributable callback degrades to generic filter attribution (never blames site-lockdown).
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace isolated hook table with mixed callbacks.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'unattributable' => array( 'function' => static fn (): bool => false ),
							'site_lockdown'  => array( 'function' => $closure ),
						),
					),
				),
			);
			$mixed                = ( new SecretsStorageSetupPresenter() )->build(
				SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' ),
				'/admin'
			);
			self::assertSame( 'Cause: a file_mod_allowed filter callback is disabling file modifications.', $mixed['file_mods_disabled_cause'] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture file.
			unlink( $plugin_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable plugin directory.
			rmdir( dirname( $plugin_file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable plugins root.
			rmdir( $plugin_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable parent directory.
			rmdir( dirname( $plugin_dir ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture root.
			rmdir( $root );
		}
	}
}
