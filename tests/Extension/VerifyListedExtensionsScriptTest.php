<?php
/**
 * Offline unit tests for the Layer 2 release-PR listed-extension verifier CLI script.
 *
 * Exercises scripts/verify-listed-extensions.php via isolated subprocesses using local
 * ZipArchive fixtures and --fixture-map so every ArchiveSafety rule, authoritative
 * metadata contract, floor check, and SemVer/allowlist boundary runs deterministically offline.
 */

declare(strict_types=1);

namespace RAN\Tests\Extension;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use RAN\Tooling\ListedExtensionVerifier;
use ZipArchive;

require_once dirname( __DIR__, 2 ) . '/scripts/verify-listed-extensions.php';

/**
 * Offline subprocess contract tests for scripts/verify-listed-extensions.php and quality.yml wiring.
 */
final class VerifyListedExtensionsScriptTest extends TestCase {
	/** @var list<string> */
	private array $temp_dirs = array();

	#[After]
	protected function clean_up_temp_dirs(): void {
		foreach ( $this->temp_dirs as $dir ) {
			$this->remove_directory( $dir );
		}
		$this->temp_dirs = array();
	}

	public function test_valid_zip_with_bootstrap_reachable_php_api_guards_passes(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_bootstrap_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => $this->reachable_plugin_class_php( 15, 17 ),
			)
		);

		$result = $this->run_script(
			$dir,
			array(
				$this->declaration(
					$zip,
					array(
						'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
						'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
					)
				),
			),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 0, $result['exit'], $result['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'] );
	}

	public function test_valid_zip_with_composer_manifest_and_compatible_require_php_passes(): void {
		$dir      = $this->create_temp_dir();
		$composer = $this->encode_json(
			array(
				'name'    => 'ran/booster-example',
				'require' => array(
					'php' => '^8.2',
				),
				'extra'   => array(
					'ran-booster-extension' => array(
						'id'                 => 'ran-booster-example',
						'plugin-basename'    => 'ran-booster-example/ran-booster-example.php',
						'requires-php'       => '8.3',
						'requires-wordpress' => '7.0',
						'booster-apis'       => array(
							'required' => array(
								'portability'       => 5,
								'admin-interaction' => 3,
							),
						),
					),
				),
			)
		);
		$zip      = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' ),
				'ran-booster-example/composer.json' => $composer,
			)
		);

		$result = $this->run_script(
			$dir,
			array(
				$this->declaration(
					$zip,
					array(
						'RAN_BOOSTER_PORTABILITY_API_VERSION'       => 5,
						'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
					)
				),
			),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 0, $result['exit'], $result['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'] );
	}

	public function test_uncalled_dead_code_php_helper_without_manifest_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\nfinal class Plugin {\n\tprivate static function ok(): bool {\n\t\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION && 17 === RAN_BOOSTER_ADDON_API_VERSION;\n\t}\n}\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array(
				$this->declaration(
					$zip,
					array(
						'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
						'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
					)
				),
			),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'declares no authoritative Booster API requirements', $result['stderr'] );
		self::assertStringContainsString( 'uncalled/unreachable PHP checks', $result['stderr'] );
	}

	public function test_unregistered_closures_and_arrow_functions_without_manifest_fail_closed(): void {
		$cases = array(
			'unregistered_closure'        => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
				. "\n\$unused = function (): bool {\n\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n};\n",
			'unregistered_arrow_function' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
				. "\n\$unused = static fn(): bool => 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n",
			'unregistered_inside_hook'    => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
				. "\nadd_action( 'plugins_loaded', static function (): void {\n\t\$dead = function (): bool {\n\t\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n\t};\n} );\n",
		);

		foreach ( $cases as $case_name => $bootstrap_php ) {
			$dir    = $this->create_temp_dir();
			$zip    = $this->build_zip(
				$dir . '/ran-booster-example.zip',
				array(
					'ran-booster-example/ran-booster-example.php' => $bootstrap_php,
				)
			);
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 1, $result['exit'], "Expected {$case_name} to fail closed." );
			self::assertStringContainsString( 'declares no authoritative Booster API requirements', $result['stderr'], $case_name );
			self::assertStringContainsString( 'uncalled/unreachable PHP checks', $result['stderr'], $case_name );
		}
	}

	public function test_manifest_free_zip_bootstrap_calling_named_functions_hook_closures_and_iife_passes(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/includes/bootstrap.php';\n"
					. "require_once __DIR__ . '/vendor/autoload.php';\n"
					. "ran_example_boot();\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_addon_api(...) );\n"
					. "(static function (): void {\n\t(\\RAN\\Example\\check_portability_api(...))();\n})();\n"
					. "add_filter( 'ran_example_ready', static fn( bool \$ok ): bool => \$ok && 3 === RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nforeach ( require __DIR__ . '/composer/autoload_files.php' as \$file ) {\n\trequire_once \$file;\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => "<?php\n\$vendorDir = dirname( __DIR__ );\n\$baseDir = dirname( \$vendorDir );\nreturn array(\n\t'abc123' => \$baseDir . '/includes/namespaced.php',\n);\n",
				'ran-booster-example/includes/bootstrap.php' => "<?php\nfunction ran_example_boot(): void {\n\tif ( 15 !== RAN_BOOSTER_PROVIDER_API_VERSION ) {\n\t\treturn;\n\t}\n}\n",
				'ran-booster-example/includes/namespaced.php' => "<?php\nnamespace RAN\\Example;\nfunction check_addon_api(): bool {\n\treturn 17 === \\RAN_BOOSTER_ADDON_API_VERSION;\n}\nfunction check_portability_api(): bool {\n\treturn 5 === \\constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' );\n}\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array(
				$this->declaration(
					$zip,
					array(
						'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
						'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
						'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5,
						'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
					)
				),
			),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 0, $result['exit'], $result['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'] );
	}

	public function test_composer_autoload_files_map_only_read_fails_closed_and_real_autoloader_passes(): void {
		$autoload_files_php = "<?php\n\$vendorDir = dirname( __DIR__ );\n\$baseDir = dirname( \$vendorDir );\nreturn array(\n\t'abc123' => \$baseDir . '/includes/guard.php',\n);\n";
		$guard_php          = "<?php\nnamespace RAN\\Example;\nfunction check_provider_api(): bool {\n\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n}\n";
		$autoload_real_php  = "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$filesToLoad = \\Composer\\Autoload\\ComposerStaticInitFixture::\$files;\n\t\t\$requireFile = \\Closure::bind(static function (\$fileIdentifier, \$file) {\n\t\t\trequire \$file;\n\t\t}, null, null);\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\t\$requireFile(\$fileIdentifier, \$file);\n\t\t}\n\t}\n}\n";

		$negative_cases = array(
			'direct_autoload_files_map_only'   => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/composer/autoload_files.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php' => $guard_php,
			),
			'autoload_php_map_only_no_foreach' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_files.php';\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'autoload_real_without_get_loader' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\n",
				'ran-booster-example/vendor/composer/autoload_real.php' => $autoload_real_php,
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'loop_requires_unrelated_file'     => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\nforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\trequire __DIR__ . '/composer/unrelated.php';\n}\n",
				'ran-booster-example/vendor/composer/unrelated.php' => "<?php\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'empty_files_to_load_loop'         => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n\$filesToLoad = array();\nforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\trequire \$file;\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'overwritten_empty_files_to_load'  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\nreturn ComposerAutoloaderInitFixture::getLoader();\n",
				'ran-booster-example/vendor/composer/autoload_real.php' => "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$filesToLoad = \\Composer\\Autoload\\ComposerStaticInitFixture::\$files;\n\t\t\$filesToLoad = array();\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\trequire \$file;\n\t\t}\n\t}\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'reassigned_noop_require_closure'  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\nreturn ComposerAutoloaderInitFixture::getLoader();\n",
				'ran-booster-example/vendor/composer/autoload_real.php' => "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$filesToLoad = \\Composer\\Autoload\\ComposerStaticInitFixture::\$files;\n\t\t\$requireFile = \\Closure::bind(static function (\$fileIdentifier, \$file) {\n\t\t\trequire \$file;\n\t\t}, null, null);\n\t\t\$requireFile = static function (\$fileIdentifier, \$file) {};\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\t\$requireFile(\$fileIdentifier, \$file);\n\t\t}\n\t}\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'in_loop_reassigned_noop_closure'  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\nreturn ComposerAutoloaderInitFixture::getLoader();\n",
				'ran-booster-example/vendor/composer/autoload_real.php' => "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$filesToLoad = \\Composer\\Autoload\\ComposerStaticInitFixture::\$files;\n\t\t\$requireFile = \\Closure::bind(static function (\$fileIdentifier, \$file) {\n\t\t\trequire \$file;\n\t\t}, null, null);\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\t\$requireFile = static function (\$fileIdentifier, \$file) {};\n\t\t\t\$requireFile(\$fileIdentifier, \$file);\n\t\t}\n\t}\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'composer_require_fn_unrelated'    => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\nreturn ComposerAutoloaderInitFixture::getLoader();\n",
				'ran-booster-example/vendor/composer/autoload_real.php' => "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$includeFiles = require __DIR__ . '/autoload_files.php';\n\t\tforeach (\$includeFiles as \$fileIdentifier => \$file) {\n\t\t\tcomposerRequireFixture(\$fileIdentifier, \$file);\n\t\t}\n\t}\n}\nfunction composerRequireFixture(\$fileIdentifier, \$file) {\n\trequire __DIR__ . '/unrelated.php';\n}\n",
				'ran-booster-example/vendor/composer/unrelated.php' => "<?php\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
		);

		foreach ( $negative_cases as $case_name => $files ) {
			$dir    = $this->create_temp_dir();
			$zip    = $this->build_zip( $dir . '/ran-booster-example.zip', $files );
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 1, $result['exit'], "Expected {$case_name} to fail closed." );
			self::assertStringContainsString( 'declares no authoritative Booster API requirements', $result['stderr'], $case_name );
			self::assertStringContainsString( 'uncalled/unreachable PHP checks', $result['stderr'], $case_name );
		}

		$dir      = $this->create_temp_dir();
		$real_zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\nreturn ComposerAutoloaderInitFixture::getLoader();\n",
				'ran-booster-example/vendor/composer/autoload_real.php' => $autoload_real_php,
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			)
		);
		$pass     = $this->run_script(
			$dir,
			array( $this->declaration( $real_zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $real_zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 0, $pass['exit'], $pass['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $pass['stdout'] );

		$c1_dir  = $this->create_temp_dir();
		$c1_zip  = $this->build_zip(
			$c1_dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\nreturn ComposerAutoloaderInitFixture::getLoader();\n",
				'ran-booster-example/vendor/composer/autoload_real.php' => "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$includeFiles = require __DIR__ . '/autoload_files.php';\n\t\tforeach (\$includeFiles as \$fileIdentifier => \$file) {\n\t\t\tcomposerRequireFixture(\$fileIdentifier, \$file);\n\t\t}\n\t}\n}\nfunction composerRequireFixture(\$fileIdentifier, \$file) {\n\trequire \$file;\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			)
		);
		$c1_pass = $this->run_script(
			$c1_dir,
			array( $this->declaration( $c1_zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $c1_zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 0, $c1_pass['exit'], $c1_pass['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $c1_pass['stdout'] );

		$iife_positive_cases = array(
			'static_iife_autoload_php'                    => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'static_iife_use_captured_map'                => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n(static function () use ( \$filesToLoad ) {\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'call_user_func_static_iife'                  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\ncall_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'namespaced_fq_call_user_func_iife'           => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace RAN\\Example;\nfunction call_user_func( callable \$cb ): void {}\n\\call_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'namespaced_imported_call_user_func_iife'     => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace RAN\\Example;\nuse function call_user_func;\ncall_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'bracketed_global_ns_static_iife'             => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace {\n\t(static function () {\n\t\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\t\trequire \$file;\n\t\t}\n\t})();\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'bracketed_named_ns_static_and_use_iife'      => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace Foo {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t(static function () use ( \$filesToLoad ) {\n\t\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\t\trequire \$file;\n\t\t}\n\t})();\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'bracketed_global_ns_call_user_func_iife'     => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace {\n\tcall_user_func( static function () {\n\t\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\t\trequire \$file;\n\t\t}\n\t} );\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'bracketed_named_ns_imported_call_user_func'  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace Foo {\n\tuse function call_user_func;\n\tcall_user_func( static function () {\n\t\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\t\trequire \$file;\n\t\t}\n\t} );\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'global_mixed_group_shadow_fq_call_user_func' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nuse Foo\\{function noop as call_user_func};\n\\call_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
		);

		foreach ( $iife_positive_cases as $case_name => $files ) {
			$iife_dir  = $this->create_temp_dir();
			$iife_zip  = $this->build_zip( $iife_dir . '/ran-booster-example.zip', $files );
			$iife_pass = $this->run_script(
				$iife_dir,
				array( $this->declaration( $iife_zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $iife_zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 0, $iife_pass['exit'], "Expected {$case_name} to pass: {$iife_pass['stderr']}" );
			self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $iife_pass['stdout'], $case_name );
		}

		$iife_negative_cases = array(
			'iife_requires_unrelated_file'          => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire __DIR__ . '/composer/unrelated.php';\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/unrelated.php' => "<?php\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_empty_files_map'                  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n(static function () {\n\t\$filesToLoad = array();\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_missing_use_capture'              => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n(static function () {\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'uninvoked_closure_autoload'            => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n\$loader = static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n};\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_unconditional_return_before_loop' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\treturn;\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_generator_yield'                  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n(static function () {\n\tyield;\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_generator_yield_from_after_loop'  => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n\tif ( false ) {\n\t\tyield from array();\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_short_circuited_and'              => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nfalse && (static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_inside_if_conditional'            => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nif ( false ) {\n\t(static function () {\n\t\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\t\trequire \$file;\n\t\t}\n\t})();\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'namespaced_noop_call_user_func'        => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace RAN\\Example;\nfunction call_user_func( callable \$cb ): void {}\ncall_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'later_ns_use_function_does_not_leak_unbracketed' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace RAN\\First;\nfunction call_user_func( callable \$cb ): void {}\ncall_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\nnamespace RAN\\Second;\nuse function call_user_func;\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'later_ns_use_function_does_not_leak_bracketed' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nnamespace RAN\\First {\n\tfunction call_user_func( callable \$cb ): void {}\n\tcall_user_func( static function () {\n\t\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\t\trequire \$file;\n\t\t}\n\t} );\n}\nnamespace RAN\\Second {\n\tuse function call_user_func;\n}\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'global_mixed_group_use_shadows_call_user_func' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nuse Foo\\{function noop as call_user_func};\ncall_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'global_group_use_function_shadows_call_user_func' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\nuse function Foo\\{noop as call_user_func};\ncall_user_func( static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n} );\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
			'iife_bare_block_return_before_loop'    => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nrequire_once __DIR__ . '/vendor/autoload.php';\n"
					. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
				'ran-booster-example/vendor/autoload.php' => "<?php\n(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t{\n\t\treturn;\n\t}\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();\n",
				'ran-booster-example/vendor/composer/autoload_files.php' => $autoload_files_php,
				'ran-booster-example/includes/guard.php'  => $guard_php,
			),
		);

		foreach ( $iife_negative_cases as $case_name => $files ) {
			$iife_dir  = $this->create_temp_dir();
			$iife_zip  = $this->build_zip( $iife_dir . '/ran-booster-example.zip', $files );
			$iife_fail = $this->run_script(
				$iife_dir,
				array( $this->declaration( $iife_zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $iife_zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 1, $iife_fail['exit'], "Expected {$case_name} to fail closed." );
			self::assertStringContainsString( 'declares no authoritative Booster API requirements', $iife_fail['stderr'], $case_name );
			self::assertStringContainsString( 'uncalled/unreachable PHP checks', $iife_fail['stderr'], $case_name );
		}
	}

	public function test_manifest_free_zip_unreachable_direct_api_guards_fail_closed(): void {
		$unreachable_cases = array(
			'short_circuited_and_iife'         => "false && (static function () {\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();",
			'short_circuited_or_iife'          => "true || (static function () {\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();",
			'short_circuited_and_direct_check' => 'false && RAN_BOOSTER_PROVIDER_API_VERSION === 15;',
			'dead_if_false_branch'             => "if ( false ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}",
			'dead_if_zero_branch'              => "if ( 0 ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}",
			'dead_if_null_branch'              => "if ( null ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}",
			'dead_if_not_true_branch'          => "if ( ! true ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}",
			'after_unconditional_return'       => "return;\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}",
			'after_bare_block_return'          => "{\n\treturn;\n}\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}",
			'after_unconditional_exit'         => "exit( 0 );\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}",
			'after_unconditional_throw'        => "throw new \\RuntimeException( 'stop' );\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}",
			'iife_after_bare_block_return'     => "(static function () {\n\t{\n\t\treturn;\n\t}\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();",
			'generator_iife_direct_check'      => "(static function () {\n\tyield;\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();",
		);

		foreach ( $unreachable_cases as $case_name => $php_body ) {
			$dir    = $this->create_temp_dir();
			$zip    = $this->build_zip(
				$dir . '/ran-booster-example.zip',
				array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' )
						. "\n{$php_body}\n",
				)
			);
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 1, $result['exit'], "Expected {$case_name} to fail closed." );
			self::assertStringContainsString( 'declares no authoritative Booster API requirements', $result['stderr'], $case_name );
			self::assertStringContainsString( 'uncalled/unreachable PHP checks', $result['stderr'], $case_name );
		}

		$reachable_cases = array(
			'after_conditional_exit_guard'  => "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}",
			'after_short_circuit_or_exit'   => "defined( 'ABSPATH' ) || exit;\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}",
			'else_after_if_false'           => "if ( false ) {\n\treturn;\n} else {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}",
			'direct_return_guard_expr'      => 'return 15 === RAN_BOOSTER_PROVIDER_API_VERSION;',
			'bracketed_ns_standalone_guard' => "namespace {\n\t(static function () {\n\t\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n\t})();\n}",
		);

		foreach ( $reachable_cases as $case_name => $php_body ) {
			$dir    = $this->create_temp_dir();
			$zip    = $this->build_zip(
				$dir . '/ran-booster-example.zip',
				array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' )
						. "\n{$php_body}\n",
				)
			);
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 0, $result['exit'], "Expected {$case_name} to pass: {$result['stderr']}" );
			self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'], $case_name );
		}
	}

	public function test_manifest_free_zip_hook_callback_in_unreferenced_file_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nadd_action( 'plugins_loaded', 'RAN\\\\Example\\\\check_provider_api' );\n",
				'ran-booster-example/includes/never-loaded.php' => "<?php\nnamespace RAN\\Example;\nfunction check_provider_api(): bool {\n\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n}\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'declares no authoritative Booster API requirements', $result['stderr'] );
		self::assertStringContainsString( 'uncalled/unreachable PHP checks', $result['stderr'] );
	}

	public function test_manifest_free_zip_uninvoked_first_class_callable_fails_closed(): void {
		$cases = array(
			'bare_function_fcc'     => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nfunction guard(): bool {\n\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n}\nguard(...);\n",
			),
			'assigned_function_fcc' => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\nfunction guard(): bool {\n\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n}\n\$fn = guard(...);\n",
			),
			'static_method_fcc'     => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\n\$fn = \\RAN\\Example\\Plugin::guard(...);\n",
				'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tpublic static function guard(): bool {\n\t\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n\t}\n}\n",
			),
			'instance_method_fcc'   => array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' )
					. "\n\$plugin = new \\RAN\\Example\\Plugin();\n\$fn = \$plugin->guard(...);\n",
				'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tpublic function guard(): bool {\n\t\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n\t}\n}\n",
			),
		);

		foreach ( $cases as $case_name => $files ) {
			$dir    = $this->create_temp_dir();
			$zip    = $this->build_zip( $dir . '/ran-booster-example.zip', $files );
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 1, $result['exit'], "Expected {$case_name} to fail closed." );
			self::assertStringContainsString( 'declares no authoritative Booster API requirements', $result['stderr'], $case_name );
			self::assertStringContainsString( 'uncalled/unreachable PHP checks', $result['stderr'], $case_name );
		}
	}

	public function test_parenthesized_php_guards_and_version_compare_mismatches_fail_closed(): void {
		$cases = array(
			'parenthesized_constant_not_identical'   => "if ( (\\constant('RAN_BOOSTER_PROVIDER_API_VERSION')) !== 14 ) { return; }",
			'double_parenthesized_both_sides'        => "if ( ((\\constant('RAN_BOOSTER_PROVIDER_API_VERSION'))) === (14) ) { return; }",
			'parenthesized_less_than'                => 'if ( (RAN_BOOSTER_PROVIDER_API_VERSION) < 14 ) { return; }',
			'version_compare_parenthesized'          => "if ( version_compare( (\\constant('RAN_BOOSTER_PROVIDER_API_VERSION')), ('14'), '<' ) ) { return; }",
			'string_cast_and_numeric_string_literal' => "if ( (string) ((\\constant('RAN_BOOSTER_PROVIDER_API_VERSION'))) !== ('14') ) { return; }",
			'symmetric_numeric_string_and_cast'      => "if ( (\"14\") !== (string) ((\\constant('RAN_BOOSTER_PROVIDER_API_VERSION'))) ) { return; }",
		);

		foreach ( $cases as $case_name => $guard_expression ) {
			$dir    = $this->create_temp_dir();
			$zip    = $this->build_zip(
				$dir . '/ran-booster-example.zip',
				array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' )
						. "\n{$guard_expression}\n",
					'ran-booster-example/composer.json' => $this->valid_composer_json(),
				)
			);
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0'
			);

			self::assertSame( 1, $result['exit'], "Expected {$case_name} to fail closed." );
			self::assertStringContainsString( 'shipped PHP source requires RAN_BOOSTER_PROVIDER_API_VERSION=14', $result['stderr'], $case_name );
		}
	}

	public function test_strict_comparison_operand_type_mismatch_fails_closed_while_matched_types_pass(): void {
		$mismatched_cases = array(
			'manifest_free_int_not_identical_string' => array(
				'guard'    => "if ( RAN_BOOSTER_PROVIDER_API_VERSION !== '15' ) { return; }",
				'manifest' => false,
			),
			'manifest_free_int_identical_string'     => array(
				'guard'    => "if ( RAN_BOOSTER_PROVIDER_API_VERSION === '15' ) { return; }",
				'manifest' => false,
			),
			'manifest_free_string_cast_vs_int'       => array(
				'guard'    => 'if ( (string) RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) { return; }',
				'manifest' => false,
			),
			'manifest_backed_int_not_identical_str'  => array(
				'guard'    => "if ( RAN_BOOSTER_PROVIDER_API_VERSION !== '15' ) { return; }",
				'manifest' => true,
			),
		);

		foreach ( $mismatched_cases as $case_name => $case ) {
			$dir   = $this->create_temp_dir();
			$files = array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' )
					. "\n{$case['guard']}\n",
			);
			if ( $case['manifest'] ) {
				$files['ran-booster-example/composer.json'] = $this->valid_composer_json();
			}
			$zip    = $this->build_zip( $dir . '/ran-booster-example.zip', $files );
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 1, $result['exit'], "Expected {$case_name} to fail closed." );
			self::assertStringContainsString( 'mismatched operand types', $result['stderr'], $case_name );
		}

		$valid_cases = array(
			'defined_and_strict_identical' => "if ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) { return; }",
			'string_cast_identical_string' => "if ( (string) RAN_BOOSTER_PROVIDER_API_VERSION === '15' ) { return; }",
			'int_cast_string_identical'    => "if ( (int) '15' === RAN_BOOSTER_PROVIDER_API_VERSION ) { return; }",
			'loose_equal_string'           => "if ( RAN_BOOSTER_PROVIDER_API_VERSION == '15' ) { return; }",
			'greater_than_or_equal_int'    => 'if ( RAN_BOOSTER_PROVIDER_API_VERSION >= 15 ) { return; }',
		);

		foreach ( $valid_cases as $case_name => $guard_expression ) {
			$dir    = $this->create_temp_dir();
			$zip    = $this->build_zip(
				$dir . '/ran-booster-example.zip',
				array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' )
						. "\n{$guard_expression}\n",
				)
			);
			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip ),
				'1.0.0-beta.55'
			);

			self::assertSame( 0, $result['exit'], "Expected {$case_name} to pass: {$result['stderr']}" );
			self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'], $case_name );
		}
	}

	public function test_unsupported_api_constant_comparisons_fail_closed_with_and_without_manifest(): void {
		$unsupported_guards = array(
			'arithmetic_rhs'         => 'if ( RAN_BOOSTER_PROVIDER_API_VERSION !== (14) + 0 ) { return; }',
			'float_cast_lhs'         => 'if ( (float) (RAN_BOOSTER_PROVIDER_API_VERSION) !== 14 ) { return; }',
			'bitshift_rhs'           => 'if ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 << 1 ) { return; }',
			'wrapped_arithmetic_rhs' => "if ( ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION !== (14) + 0 ) === true ) { return; }",
		);
		$modes              = array(
			'manifest_backed' => true,
			'manifest_free'   => false,
		);

		foreach ( $unsupported_guards as $case_name => $guard_expression ) {
			foreach ( $modes as $mode => $with_manifest ) {
				$dir   = $this->create_temp_dir();
				$files = array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' )
						. "\n{$guard_expression}\n",
				);
				if ( $with_manifest ) {
					$files['ran-booster-example/composer.json'] = $this->valid_composer_json();
				}
				$zip    = $this->build_zip( $dir . '/ran-booster-example.zip', $files );
				$result = $this->run_script(
					$dir,
					array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
					array(),
					array( 'ran-booster-example' => $zip ),
					'1.0.0-beta.55'
				);

				self::assertSame( 1, $result['exit'], "Expected {$case_name} ({$mode}) to fail closed." );
				self::assertStringContainsString( 'unsupported comparison', $result['stderr'], "{$case_name} ({$mode})" );
			}
		}
	}

	public function test_valid_guards_after_preceding_block_and_inside_boolean_wrapper_pass_with_and_without_manifest(): void {
		$valid_guards = array(
			'guard_after_preceding_if_block'        => "if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) ) {\n\treturn;\n}\nRAN_BOOSTER_PROVIDER_API_VERSION === 15 && function_exists( 'add_action' );",
			'parenthesized_guard_after_if_block'    => "if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) ) {\n\treturn;\n}\n( RAN_BOOSTER_PROVIDER_API_VERSION ) === 15 ? null : add_action( 'init', '__return_null' );",
			'boolean_wrapper_identical_true'        => "if ( ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) === true ) { return; }",
			'boolean_wrapper_not_identical_false'   => "if ( ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) !== false ) { return; }",
			'boolean_wrapper_yoda_true_and_vc_call' => "if ( true === ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && version_compare( RAN_BOOSTER_PROVIDER_API_VERSION, '15', '>=' ) ) ) { return; }",
		);
		$modes        = array(
			'manifest_backed' => true,
			'manifest_free'   => false,
		);

		foreach ( $valid_guards as $case_name => $guard_expression ) {
			foreach ( $modes as $mode => $with_manifest ) {
				$dir   = $this->create_temp_dir();
				$files = array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' )
						. "\n{$guard_expression}\n",
				);
				if ( $with_manifest ) {
					$files['ran-booster-example/composer.json'] = $this->valid_composer_json();
				}
				$zip    = $this->build_zip( $dir . '/ran-booster-example.zip', $files );
				$result = $this->run_script(
					$dir,
					array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
					array(),
					array( 'ran-booster-example' => $zip ),
					'1.0.0-beta.55'
				);

				self::assertSame( 0, $result['exit'], "Expected {$case_name} ({$mode}) to pass: {$result['stderr']}" );
				self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'], "{$case_name} ({$mode})" );
			}
		}
	}

	public function test_composer_require_php_stability_flag_passes_and_malformed_or_branch_fails_closed(): void {
		$dir         = $this->create_temp_dir();
		$valid_zip   = $this->build_zip(
			$dir . '/valid.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' ),
				'ran-booster-example/composer.json' => $this->encode_json(
					array(
						'require' => array(
							'php' => '^8.3@stable',
						),
						'extra'   => array(
							'ran-booster-extension' => array(
								'id'           => 'ran-booster-example',
								'booster-apis' => array(
									'required' => array(
										'provider' => 15,
									),
								),
							),
						),
					)
				),
			)
		);
		$pass_result = $this->run_script(
			$dir,
			array( $this->declaration( $valid_zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $valid_zip ),
			'1.0.0'
		);
		self::assertSame( 0, $pass_result['exit'], $pass_result['stderr'] );

		$malformed_zip = $this->build_zip(
			$dir . '/malformed.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' ),
				'ran-booster-example/composer.json' => $this->encode_json(
					array(
						'require' => array(
							'php' => '^8.3 || invalid',
						),
						'extra'   => array(
							'ran-booster-extension' => array(
								'id'           => 'ran-booster-example',
								'booster-apis' => array(
									'required' => array(
										'provider' => 15,
									),
								),
							),
						),
					)
				),
			)
		);
		$fail_result   = $this->run_script(
			$dir,
			array( $this->declaration( $malformed_zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $malformed_zip ),
			'1.0.0'
		);
		self::assertSame( 1, $fail_result['exit'] );
		self::assertStringContainsString( 'composer.json require.php is invalid', $fail_result['stderr'] );
	}

	public function test_zip_with_manifest_and_disagreeing_fully_qualified_constant_call_fails_closed(): void {
		$dir      = $this->create_temp_dir();
		$composer = $this->encode_json(
			array(
				'extra' => array(
					'ran-booster-extension' => array(
						'id'           => 'ran-booster-example',
						'booster-apis' => array(
							'required' => array(
								'portability' => 5,
							),
						),
					),
				),
			)
		);
		$zip      = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' ),
				'ran-booster-example/composer.json'  => $composer,
				'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tprivate const REQUIRED = 4;\n\tpublic function check(): bool {\n\t\treturn self::REQUIRED === \\constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' );\n\t}\n}\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'shipped PHP source requires RAN_BOOSTER_PORTABILITY_API_VERSION=4', $result['stderr'] );
	}

	public function test_sha256_mismatch_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_bootstrap_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => $this->reachable_plugin_class_php( 15, 17 ),
			)
		);

		$declaration                 = $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) );
		$declaration['asset_sha256'] = str_repeat( '0', 64 );

		$result = $this->run_script(
			$dir,
			array( $declaration ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'SHA-256 mismatch', $result['stderr'] );
	}

	public function test_api_mismatch_in_zip_composer_manifest_fails_closed(): void {
		$dir      = $this->create_temp_dir();
		$composer = $this->encode_json(
			array(
				'extra' => array(
					'ran-booster-extension' => array(
						'id'           => 'ran-booster-example',
						'booster-apis' => array(
							'required' => array(
								'portability' => 4,
							),
						),
					),
				),
			)
		);
		$zip      = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/composer.json' => $composer,
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'composer.json requires RAN_BOOSTER_PORTABILITY_API_VERSION=4', $result['stderr'] );
	}

	public function test_api_mismatch_in_zip_php_source_with_fully_qualified_constant_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_bootstrap_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tprivate const REQUIRED_PORTABILITY_API_VERSION = 4;\n\tpublic static function boot(): void {\n\t\tadd_action( 'init', array( new self(), 'ok' ) );\n\t}\n\tpublic function ok(): bool {\n\t\treturn self::REQUIRED_PORTABILITY_API_VERSION === \\constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' );\n\t}\n}\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'shipped PHP source requires RAN_BOOSTER_PORTABILITY_API_VERSION=4', $result['stderr'] );
	}

	public function test_zip_missing_manifest_and_php_api_checks_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'declares no authoritative Booster API requirements', $result['stderr'] );
	}

	public function test_archive_safety_rejects_traversal_symlink_collisions_and_out_of_root_entries(): void {
		$cases = array(
			'path_traversal'        => array(
				'files'    => array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
					'ran-booster-example/composer.json' => $this->valid_composer_json(),
					'ran-booster-example/../evil.php'   => "<?php\n",
				),
				'expected' => 'path_dot_segment',
				'symlink'  => null,
			),
			'outside_plugin_root'   => array(
				'files'    => array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
					'ran-booster-example/composer.json' => $this->valid_composer_json(),
					'other-root/file.php'               => "<?php\n",
				),
				'expected' => 'outside_plugin_root',
				'symlink'  => null,
			),
			'symlink_entry'         => array(
				'files'    => array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
					'ran-booster-example/composer.json' => $this->valid_composer_json(),
					'ran-booster-example/link.php'      => 'ran-booster-example.php',
				),
				'expected' => 'entry_type_special',
				'symlink'  => 'ran-booster-example/link.php',
			),
			'case_collision'        => array(
				'files'    => array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
					'ran-booster-example/composer.json'  => $this->valid_composer_json(),
					'ran-booster-example/src/Helper.php' => "<?php\n",
					'ran-booster-example/src/helper.php' => "<?php\n",
				),
				'expected' => 'path_duplicate',
				'symlink'  => null,
			),
			'file_parent_collision' => array(
				'files'    => array(
					'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
					'ran-booster-example/composer.json'  => $this->valid_composer_json(),
					'ran-booster-example/src'            => 'not-a-dir',
					'ran-booster-example/src/Helper.php' => "<?php\n",
				),
				'expected' => 'file_parent_collision',
				'symlink'  => null,
			),
		);

		foreach ( $cases as $case_name => $case ) {
			$dir      = $this->create_temp_dir();
			$zip_path = $dir . '/' . $case_name . '.zip';
			$zip      = new ZipArchive();
			self::assertTrue( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
			foreach ( $case['files'] as $entry_name => $contents ) {
				self::assertTrue( $zip->addFromString( $entry_name, $contents ) );
			}
			if ( null !== $case['symlink'] ) {
				self::assertTrue(
					$zip->setExternalAttributesName( $case['symlink'], ZipArchive::OPSYS_UNIX, ( 0120777 << 16 ) )
				);
			}
			self::assertTrue( $zip->close() );

			$result = $this->run_script(
				$dir,
				array( $this->declaration( $zip_path, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
				array(),
				array( 'ran-booster-example' => $zip_path ),
				'1.0.0'
			);

			self::assertSame( 1, $result['exit'], "Expected failure for {$case_name}." );
			self::assertStringContainsString( $case['expected'], $result['stderr'], "Unexpected stderr for {$case_name}: {$result['stderr']}" );
		}
	}

	public function test_missing_plugin_name_header_fails_closed(): void {
		$dir          = $this->create_temp_dir();
		$missing_name = "<?php\n/**\n"
			. " * Version: 0.1.0-beta.1\n"
			. " * Requires at least: 7.0\n"
			. " * Requires PHP: 8.2\n"
			. " * Update URI: https://github.com/RocketsAreNostalgic/ran-booster-example\n"
			. " */\n";
		$zip          = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $missing_name,
				'ran-booster-example/composer.json' => $this->valid_composer_json(),
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'missing a single non-empty Plugin Name header', $result['stderr'] );
	}

	public function test_over_limit_expanded_metadata_entry_fails_closed(): void {
		$dir = $this->create_temp_dir();
		// Generate incompressible payload exceeding MAX_METADATA_ENTRY_BYTES so it stays below the compression-ratio limit and specifically exercises the per-entry metadata cap.
		$padding            = bin2hex( random_bytes( (int) ( ListedExtensionVerifier::MAX_METADATA_ENTRY_BYTES / 2 ) + 64 ) );
		$oversized_manifest = '{"comment":"' . $padding . '"}';
		self::assertGreaterThan( ListedExtensionVerifier::MAX_METADATA_ENTRY_BYTES, strlen( $oversized_manifest ) );

		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/composer.json' => $oversized_manifest,
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'exceeds metadata inspection limit', $result['stderr'] );
	}

	public function test_zip_requiring_higher_php_or_wp_floor_than_core_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.4', '7.1' ),
				'ran-booster-example/composer.json' => $this->valid_composer_json(),
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'Requires PHP (8.4) exceeds Booster Core floor', $result['stderr'] );
		self::assertStringContainsString( 'Requires at least (7.1) exceeds Booster Core floor', $result['stderr'] );
	}

	public function test_omitted_requires_php_or_requires_at_least_headers_fail_closed(): void {
		$dir       = $this->create_temp_dir();
		$no_floors = "<?php\n/**\n"
			. " * Plugin Name: RAN Booster Example\n"
			. " * Version: 0.1.0-beta.1\n"
			. " * Update URI: https://github.com/RocketsAreNostalgic/ran-booster-example\n"
			. " */\n";
		$zip       = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $no_floors,
				'ran-booster-example/composer.json' => $this->valid_composer_json(),
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'missing a single non-empty Requires PHP header', $result['stderr'] );
		self::assertStringContainsString( 'missing a single non-empty Requires at least header', $result['stderr'] );
	}

	public function test_non_string_manifest_floors_and_incompatible_composer_require_php_fail_closed(): void {
		$dir      = $this->create_temp_dir();
		$composer = $this->encode_json(
			array(
				'require' => array(
					'php' => '^8.4',
				),
				'extra'   => array(
					'ran-booster-extension' => array(
						'id'                 => 'ran-booster-example',
						'requires-php'       => 8.3,
						'requires-wordpress' => 7,
						'booster-apis'       => array(
							'required' => array(
								'provider' => 15,
							),
						),
					),
				),
			)
		);
		$zip      = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' ),
				'ran-booster-example/composer.json' => $composer,
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'composer.json require.php (^8.4) is not satisfied by Booster Core PHP floor', $result['stderr'] );
		self::assertStringContainsString( 'requires-php must be a version string', $result['stderr'] );
		self::assertStringContainsString( 'requires-wordpress must be a version string', $result['stderr'] );
	}

	public function test_zip_with_version_header_mismatch_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.99', '8.2', '7.0' ),
				'ran-booster-example/composer.json' => $this->valid_composer_json(),
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( "plugin Version header '0.1.0-beta.99' does not match release_version '0.1.0-beta.1'", $result['stderr'] );
	}

	public function test_non_https_asset_url_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/composer.json' => $this->valid_composer_json(),
			)
		);

		$declaration              = $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) );
		$declaration['asset_url'] = 'http://github.com/RocketsAreNostalgic/ran-booster-example/releases/download/v0.1.0-beta.1/ran-booster-example-0.1.0-beta.1.zip';

		$result = $this->run_script(
			$dir,
			array( $declaration ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.55'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'non-HTTPS or malformed asset_url', $result['stderr'] );
	}

	public function test_beta_allowlist_skips_during_beta_and_hard_fails_on_non_beta_and_malformed_versions(): void {
		$dir          = $this->create_temp_dir();
		$zip          = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/composer.json' => $this->encode_json(
					array(
						'extra' => array(
							'ran-booster-extension' => array(
								'id'           => 'ran-booster-example',
								'booster-apis' => array(
									'required' => array(
										'portability' => 4,
									),
								),
							),
						),
					)
				),
			)
		);
		$declarations = array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 4 ) ) );
		$allowlist    = array(
			array(
				'id'                      => 'ran-booster-example',
				'api_constant'            => 'RAN_BOOSTER_PORTABILITY_API_VERSION',
				'expected_pinned_version' => 4,
				'tracking_issue'          => 'https://github.com/RocketsAreNostalgic/ran-booster/issues/1390',
			),
		);

		$beta_result = $this->run_script( $dir, $declarations, $allowlist, array(), '1.0.0-beta.55' );
		self::assertSame( 0, $beta_result['exit'], $beta_result['stderr'] );
		self::assertStringContainsString( 'SKIP ran-booster-example (beta allowlist:', $beta_result['stdout'] );

		foreach ( array( '1.0.0-rc.1', '1.0.0', '1.0.0+meta', '1.0.0-alpha.1', '01.0.0-beta.1', '1.0.0-beta.' ) as $rejected_version ) {
			$result = $this->run_script( $dir, $declarations, $allowlist, array( 'ran-booster-example' => $zip ), $rejected_version );
			self::assertSame( 1, $result['exit'], "Expected failure on {$rejected_version}." );
			self::assertStringContainsString( "must be empty for non-beta Core version {$rejected_version}", $result['stderr'] );
		}
	}

	public function test_quality_workflow_wires_verifier_only_in_release_candidate_lane(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local workflow contract offline.
		$workflow = file_get_contents( dirname( __DIR__, 2 ) . '/.github/workflows/quality.yml' );
		self::assertIsString( $workflow );

		self::assertSame( 1, substr_count( $workflow, 'php scripts/verify-listed-extensions.php' ) );
		self::assertSame( 1, preg_match( '/^  wordpress-release-candidate:\n(?:(?!^  [a-z]).)*/ms', $workflow, $candidate_job ) );
		self::assertStringContainsString( "if: \${{ needs.runtime-archive.outputs.lane == 'release-candidate' }}", $candidate_job[0] ?? '' );
		self::assertStringContainsString( 'tools: composer:v2, wp-cli:2.12.0', $candidate_job[0] ?? '' );
		self::assertStringContainsString( 'php scripts/verify-listed-extensions.php', $candidate_job[0] ?? '' );

		self::assertSame( 1, preg_match( '/^  repository-quality:\n(?:(?!^  [a-z]).)*/ms', $workflow, $repo_job ) );
		self::assertStringNotContainsString( 'verify-listed-extensions.php', $repo_job[0] ?? '' );
	}

	/**
	 * @param list<array<string, mixed>>                                                                        $declarations Extension declarations fixture.
	 * @param list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}> $allowlist  Allowlist entries fixture.
	 * @param array<string, string>                                                                             $fixture_map Extension id => ZIP path.
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_script(
		string $dir,
		array $declarations,
		array $allowlist,
		array $fixture_map,
		string $core_version
	): array {
		$declarations_path = $dir . '/declarations.json';
		$allowlist_path    = $dir . '/allowlist.json';
		$fixture_map_path  = $dir . '/fixture-map.json';
		$core_apis_path    = $dir . '/core-apis.json';

		$this->write_file( $declarations_path, $this->encode_json( $declarations ) );
		$this->write_file(
			$allowlist_path,
			$this->encode_json(
				array(
					'schema'         => 'ran-booster-listed-extension-compat-allowlist',
					'schema_version' => 1,
					'entries'        => $allowlist,
				)
			)
		);
		$this->write_file( $fixture_map_path, $this->encode_json( array() === $fixture_map ? new \stdClass() : $fixture_map ) );
		$this->write_file(
			$core_apis_path,
			$this->encode_json(
				array(
					'RAN_BOOSTER_PROVIDER_API_VERSION'    => 15,
					'RAN_BOOSTER_ADDON_API_VERSION'       => 17,
					'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
					'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5,
				)
			)
		);

		$command = array(
			PHP_BINARY,
			dirname( __DIR__, 2 ) . '/scripts/verify-listed-extensions.php',
			'--allowlist=' . $allowlist_path,
			'--fixture-map=' . $fixture_map_path,
			'--core-version=' . $core_version,
			'--core-apis-json=' . $core_apis_path,
			'--declarations-json=' . $declarations_path,
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute the real CLI verifier in an isolated offline subprocess.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated subprocess stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated subprocess stderr pipe.
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		self::assertIsString( $stdout );
		self::assertIsString( $stderr );
		return array(
			'exit'   => $exit_code,
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}

	/**
	 * @param array<string, int> $required_apis Expected required_apis map.
	 * @return array<string, mixed>
	 */
	private function declaration( string $zip_path, array $required_apis ): array {
		$sha256 = hash_file( 'sha256', $zip_path );
		self::assertIsString( $sha256 );

		return array(
			'id'                   => 'ran-booster-example',
			'plugin'               => 'ran-booster-example/ran-booster-example.php',
			'required_apis'        => $required_apis,
			'release_version'      => '0.1.0-beta.1',
			'asset_url'            => 'https://github.com/RocketsAreNostalgic/ran-booster-example/releases/download/v0.1.0-beta.1/ran-booster-example-0.1.0-beta.1.zip',
			'asset_sha256'         => $sha256,
			'canonical_update_uri' => 'https://github.com/RocketsAreNostalgic/ran-booster-example',
		);
	}

	private function valid_composer_json(): string {
		return $this->encode_json(
			array(
				'require' => array(
					'php' => '^8.2',
				),
				'extra'   => array(
					'ran-booster-extension' => array(
						'id'           => 'ran-booster-example',
						'booster-apis' => array(
							'required' => array(
								'provider' => 15,
							),
						),
					),
				),
			)
		);
	}

	private function plugin_header_php( string $version, string $requires_php, string $requires_wp ): string {
		return "<?php\n/**\n"
			. " * Plugin Name: RAN Booster Example\n"
			. " * Version: {$version}\n"
			. " * Requires at least: {$requires_wp}\n"
			. " * Requires PHP: {$requires_php}\n"
			. " * Update URI: https://github.com/RocketsAreNostalgic/ran-booster-example\n"
			. " */\n";
	}

	private function plugin_bootstrap_php( string $version, string $requires_php, string $requires_wp ): string {
		return $this->plugin_header_php( $version, $requires_php, $requires_wp )
			. "\ndeclare(strict_types=1);\n\\RAN\\Example\\Plugin::boot();\n";
	}

	private function reachable_plugin_class_php( int $provider_api, int $addon_api ): string {
		return "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n"
			. "\tpublic static function boot(): void {\n"
			. "\t\t\$plugin = new self();\n"
			. "\t\tadd_action( 'ran_booster_register_providers', array( \$plugin, 'register' ) );\n"
			. "\t}\n"
			. "\tpublic function register(): void {\n"
			. "\t\tif ( ! self::has_compatible_core() ) {\n"
			. "\t\t\treturn;\n"
			. "\t\t}\n"
			. "\t}\n"
			. "\tprivate static function has_compatible_core(): bool {\n"
			. "\t\treturn defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' )\n"
			. "\t\t\t&& {$provider_api} === RAN_BOOSTER_PROVIDER_API_VERSION\n"
			. "\t\t\t&& defined( 'RAN_BOOSTER_ADDON_API_VERSION' )\n"
			. "\t\t\t&& {$addon_api} === RAN_BOOSTER_ADDON_API_VERSION;\n"
			. "\t}\n"
			. "}\n";
	}

	/**
	 * @param array<string, string> $files Archive entry path => file contents.
	 */
	private function build_zip( string $path, array $files ): string {
		$zip = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $files as $entry_name => $contents ) {
			self::assertTrue( $zip->addFromString( $entry_name, $contents ) );
		}
		self::assertTrue( $zip->close() );

		return $path;
	}

	private function create_temp_dir(): string {
		$dir = sys_get_temp_dir() . '/ran-ext-verifier-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp directory for offline ZIP fixtures.
		self::assertTrue( mkdir( $dir, 0700, true ) );
		$this->temp_dirs[] = $dir;

		return $dir;
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write offline JSON fixture without WordPress filesystem bootstrap.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private function encode_json( mixed $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode deterministic offline JSON test fixtures.
		return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
	}

	private function remove_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$entries = scandir( $dir );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$full = $dir . '/' . $entry;
				if ( is_dir( $full ) && ! is_link( $full ) ) {
					$this->remove_directory( $full );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up offline test fixture file.
					unlink( $full );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up offline test fixture directory.
		rmdir( $dir );
	}
}
