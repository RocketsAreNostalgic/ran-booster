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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Tooling\ListedExtensionVerifier;
use ZipArchive;

require_once dirname( __DIR__, 2 ) . '/scripts/verify-listed-extensions.php';

/**
 * Offline subprocess contract tests for scripts/verify-listed-extensions.php and quality.yml wiring.
 */
final class VerifyListedExtensionsScriptTest extends TestCase {
	private const PLUGIN_SLUG        = 'ran-booster-example';
	private const PLUGIN_BASENAME    = 'ran-booster-example/ran-booster-example.php';
	private const COMPOSER_PATH      = 'ran-booster-example/composer.json';
	private const RELEASE_VERSION    = '0.1.0-beta.1';
	private const BETA_CORE_VERSION  = '1.0.0-beta.55';
	private const PROVIDER_15        = array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 );
	private const UNREACHABLE_ERRORS = array(
		'declares no authoritative Booster API requirements',
		'uncalled/unreachable PHP checks',
	);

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
		$result = $this->run_zip_case(
			array(
				self::PLUGIN_BASENAME                => self::plugin_bootstrap_php(),
				'ran-booster-example/src/Plugin.php' => self::reachable_plugin_class_php(),
			),
			array(
				'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
				'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
			)
		);

		$this->assert_passes( $result );
	}

	public function test_valid_zip_with_composer_manifest_and_compatible_require_php_passes(): void {
		$result = $this->run_zip_case(
			array(
				self::PLUGIN_BASENAME => self::plugin_header_php( self::RELEASE_VERSION, '8.3', '7.0' ),
				self::COMPOSER_PATH   => self::composer_manifest_json(
					array(
						'portability'       => 5,
						'admin-interaction' => 3,
					),
					'^8.2',
					array(
						'plugin-basename'    => self::PLUGIN_BASENAME,
						'requires-php'       => '8.3',
						'requires-wordpress' => '7.0',
					),
					array( 'name' => 'ran/booster-example' )
				),
			),
			array(
				'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5,
				'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
			),
			'1.0.0'
		);

		$this->assert_passes( $result );
	}

	public function test_manifest_free_zip_bootstrap_calling_named_functions_hook_closures_and_iife_passes(): void {
		$result = $this->run_zip_case(
			array(
				self::PLUGIN_BASENAME                     => self::plugin_header_php()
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
			),
			array(
				'RAN_BOOSTER_PROVIDER_API_VERSION'    => 15,
				'RAN_BOOSTER_ADDON_API_VERSION'       => 17,
				'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5,
				'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
			)
		);

		$this->assert_passes( $result );
	}

	/**
	 * @param array<string, string> $extra_files   Additional archive files keyed by full archive path.
	 * @param array<string, int>    $required_apis Declared required_apis map.
	 */
	#[DataProvider( 'provide_manifest_free_unreachable_cases' )]
	public function test_manifest_free_unreachable_php_api_checks_fail_closed(
		string $bootstrap_body,
		array $extra_files = array(),
		array $required_apis = self::PROVIDER_15
	): void {
		$files  = array_merge(
			array(
				self::PLUGIN_BASENAME => '' !== $bootstrap_body
					? self::plugin_header_php() . "\n{$bootstrap_body}\n"
					: self::plugin_header_php(),
			),
			$extra_files
		);
		$result = $this->run_zip_case( $files, $required_apis );

		$this->assert_fails_with( $result, self::UNREACHABLE_ERRORS );
	}

	/**
	 * @return array<string, array{0: string, 1?: array<string, string>, 2?: array<string, int>}>
	 */
	public static function provide_manifest_free_unreachable_cases(): array {
		return array(
			'uncalled_dead_code_php_helper'      => array(
				'',
				array(
					'ran-booster-example/src/Plugin.php' => "<?php\nfinal class Plugin {\n\tprivate static function ok(): bool {\n\t\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION && 17 === RAN_BOOSTER_ADDON_API_VERSION;\n\t}\n}\n",
				),
				array(
					'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
					'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
				),
			),
			'unregistered_closure'               => array(
				"\$unused = function (): bool {\n\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n};",
			),
			'unregistered_arrow_function'        => array(
				'$unused = static fn(): bool => 15 === RAN_BOOSTER_PROVIDER_API_VERSION;',
			),
			'unregistered_closure_inside_hook'   => array(
				"add_action( 'plugins_loaded', static function (): void {\n\t\$dead = function (): bool {\n\t\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n\t};\n} );",
			),
			'hook_callback_in_unreferenced_file' => array(
				"add_action( 'plugins_loaded', 'RAN\\\\Example\\\\check_provider_api' );",
				array(
					'ran-booster-example/includes/never-loaded.php' => "<?php\nnamespace RAN\\Example;\nfunction check_provider_api(): bool {\n\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n}\n",
				),
			),
			'uninvoked_bare_function_fcc'        => array(
				"function guard(): bool {\n\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n}\nguard(...);",
			),
			'uninvoked_assigned_function_fcc'    => array(
				"function guard(): bool {\n\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n}\n\$fn = guard(...);",
			),
			'uninvoked_static_method_fcc'        => array(
				'$fn = \\RAN\\Example\\Plugin::guard(...);',
				array(
					'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tpublic static function guard(): bool {\n\t\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n\t}\n}\n",
				),
			),
			'uninvoked_instance_method_fcc'      => array(
				"\$plugin = new \\RAN\\Example\\Plugin();\n\$fn = \$plugin->guard(...);",
				array(
					'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tpublic function guard(): bool {\n\t\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n\t}\n}\n",
				),
			),
		);
	}

	/**
	 * @param array<string, string> $relative_files Additional files relative to ran-booster-example/.
	 */
	#[DataProvider( 'provide_composer_autoloader_cases' )]
	public function test_composer_autoload_files_reachability(
		array $relative_files,
		bool $should_pass,
		string $bootstrap_require = '/vendor/autoload.php'
	): void {
		$files = array(
			self::PLUGIN_BASENAME                    => self::plugin_header_php()
				. "\nrequire_once __DIR__ . '{$bootstrap_require}';\n"
				. "add_action( 'plugins_loaded', \\RAN\\Example\\check_provider_api(...) );\n",
			'ran-booster-example/vendor/composer/autoload_files.php' => "<?php\n\$vendorDir = dirname( __DIR__ );\n\$baseDir = dirname( \$vendorDir );\nreturn array(\n\t'abc123' => \$baseDir . '/includes/guard.php',\n);\n",
			'ran-booster-example/includes/guard.php' => "<?php\nnamespace RAN\\Example;\nfunction check_provider_api(): bool {\n\treturn 15 === \\RAN_BOOSTER_PROVIDER_API_VERSION;\n}\n",
		);
		foreach ( $relative_files as $relative_path => $contents ) {
			$files[ self::PLUGIN_SLUG . '/' . $relative_path ] = $contents;
		}

		$result = $this->run_zip_case( $files );
		if ( $should_pass ) {
			$this->assert_passes( $result );
		} else {
			$this->assert_fails_with( $result, self::UNREACHABLE_ERRORS );
		}
	}

	/**
	 * @return array<string, array{0: array<string, string>, 1: bool, 2?: string}>
	 */
	public static function provide_composer_autoloader_cases(): array {
		$loader_entry      = "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\nreturn ComposerAutoloaderInitFixture::getLoader();\n";
		$autoload_real_php = "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$filesToLoad = \\Composer\\Autoload\\ComposerStaticInitFixture::\$files;\n\t\t\$requireFile = \\Closure::bind(static function (\$fileIdentifier, \$file) {\n\t\t\trequire \$file;\n\t\t}, null, null);\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\t\$requireFile(\$fileIdentifier, \$file);\n\t\t}\n\t}\n}\n";
		$load_files_loop   = "\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\nforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\trequire \$file;\n}";
		$c1_loader_prefix  = "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$includeFiles = require __DIR__ . '/autoload_files.php';\n\t\tforeach (\$includeFiles as \$fileIdentifier => \$file) {\n\t\t\tcomposerRequireFixture(\$fileIdentifier, \$file);\n\t\t}\n\t}\n}\nfunction composerRequireFixture(\$fileIdentifier, \$file) {\n\t";
		$autoload          = static fn ( string $php, bool $pass ): array => array(
			array( 'vendor/autoload.php' => "<?php\n{$php}\n" ),
			$pass,
		);
		$autoload_real     = static fn ( string $body, bool $pass ): array => array(
			array(
				'vendor/autoload.php'               => $loader_entry,
				'vendor/composer/autoload_real.php' => "<?php\nclass ComposerAutoloaderInitFixture {\n\tpublic static function getLoader() {\n\t\t\$filesToLoad = \\Composer\\Autoload\\ComposerStaticInitFixture::\$files;\n{$body}\n\t}\n}\n",
			),
			$pass,
		);

		return array(
			// Negative: map-only, bypassed loader, overwritten/empty map, noop closure, or unrelated require.
			'direct_autoload_files_map_only'              => array( array(), false, '/vendor/composer/autoload_files.php' ),
			'autoload_php_map_only_no_foreach'            => $autoload( "require_once __DIR__ . '/composer/autoload_files.php';", false ),
			'autoload_real_without_get_loader'            => array(
				array(
					'vendor/autoload.php'               => "<?php\nrequire_once __DIR__ . '/composer/autoload_real.php';\n",
					'vendor/composer/autoload_real.php' => $autoload_real_php,
				),
				false,
			),
			'loop_requires_unrelated_file'                => array(
				array(
					'vendor/autoload.php'           => "<?php\n\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\nforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\trequire __DIR__ . '/composer/unrelated.php';\n}\n",
					'vendor/composer/unrelated.php' => "<?php\n",
				),
				false,
			),
			'empty_files_to_load_loop'                    => $autoload( "\$filesToLoad = array();\nforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\trequire \$file;\n}", false ),
			'overwritten_empty_files_to_load'             => $autoload_real( "\t\t\$filesToLoad = array();\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\trequire \$file;\n\t\t}", false ),
			'reassigned_noop_require_closure'             => $autoload_real( "\t\t\$requireFile = \\Closure::bind(static function (\$fileIdentifier, \$file) {\n\t\t\trequire \$file;\n\t\t}, null, null);\n\t\t\$requireFile = static function (\$fileIdentifier, \$file) {};\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\t\$requireFile(\$fileIdentifier, \$file);\n\t\t}", false ),
			'in_loop_reassigned_noop_closure'             => $autoload_real( "\t\t\$requireFile = \\Closure::bind(static function (\$fileIdentifier, \$file) {\n\t\t\trequire \$file;\n\t\t}, null, null);\n\t\tforeach (\$filesToLoad as \$fileIdentifier => \$file) {\n\t\t\t\$requireFile = static function (\$fileIdentifier, \$file) {};\n\t\t\t\$requireFile(\$fileIdentifier, \$file);\n\t\t}", false ),
			'composer_require_fn_unrelated'               => array(
				array(
					'vendor/autoload.php'               => $loader_entry,
					'vendor/composer/autoload_real.php' => $c1_loader_prefix . "require __DIR__ . '/unrelated.php';\n}\n",
					'vendor/composer/unrelated.php'     => "<?php\n",
				),
				false,
			),
			// Positive: Composer 2 & 1 real autoloaders and reachable IIFE / call_user_func autoloaders.
			'composer_2_autoload_real'                    => array(
				array(
					'vendor/autoload.php'               => $loader_entry,
					'vendor/composer/autoload_real.php' => $autoload_real_php,
				),
				true,
			),
			'composer_1_autoload_real'                    => array(
				array(
					'vendor/autoload.php'               => $loader_entry,
					'vendor/composer/autoload_real.php' => $c1_loader_prefix . "require \$file;\n}\n",
				),
				true,
			),
			'static_iife_autoload_php'                    => $autoload( "(static function () {\n{$load_files_loop}\n})();", true ),
			'static_iife_use_captured_map'                => $autoload( "\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n(static function () use ( \$filesToLoad ) {\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();", true ),
			'call_user_func_static_iife'                  => $autoload( "call_user_func( static function () {\n{$load_files_loop}\n} );", true ),
			'namespaced_fq_call_user_func_iife'           => $autoload( "namespace RAN\\Example;\nfunction call_user_func( callable \$cb ): void {}\n\\call_user_func( static function () {\n{$load_files_loop}\n} );", true ),
			'namespaced_imported_call_user_func_iife'     => $autoload( "namespace RAN\\Example;\nuse function call_user_func;\ncall_user_func( static function () {\n{$load_files_loop}\n} );", true ),
			'bracketed_global_ns_static_iife'             => $autoload( "namespace {\n(static function () {\n{$load_files_loop}\n})();\n}", true ),
			'bracketed_named_ns_static_and_use_iife'      => $autoload( "namespace Foo {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t(static function () use ( \$filesToLoad ) {\n\t\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\t\trequire \$file;\n\t\t}\n\t})();\n}", true ),
			'bracketed_global_ns_call_user_func_iife'     => $autoload( "namespace {\ncall_user_func( static function () {\n{$load_files_loop}\n} );\n}", true ),
			'bracketed_named_ns_imported_call_user_func'  => $autoload( "namespace Foo {\nuse function call_user_func;\ncall_user_func( static function () {\n{$load_files_loop}\n} );\n}", true ),
			'global_mixed_group_shadow_fq_call_user_func' => $autoload( "use Foo\\{function noop as call_user_func};\n\\call_user_func( static function () {\n{$load_files_loop}\n} );", true ),
			// Negative: unreachable, shadowed, non-executing, or generator IIFE autoloaders.
			'iife_requires_unrelated_file'                => array(
				array(
					'vendor/autoload.php'           => "<?php\n(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire __DIR__ . '/composer/unrelated.php';\n\t}\n})();\n",
					'vendor/composer/unrelated.php' => "<?php\n",
				),
				false,
			),
			'iife_empty_files_map'                        => $autoload( "(static function () {\n\t\$filesToLoad = array();\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();", false ),
			'iife_missing_use_capture'                    => $autoload( "\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n(static function () {\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();", false ),
			'uninvoked_closure_autoload'                  => $autoload( "\$loader = static function () {\n{$load_files_loop}\n};", false ),
			'iife_unconditional_return_before_loop'       => $autoload( "(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\treturn;\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();", false ),
			'iife_generator_yield'                        => $autoload( "(static function () {\n\tyield;\n{$load_files_loop}\n})();", false ),
			'iife_generator_yield_from_after_loop'        => $autoload( "(static function () {\n{$load_files_loop}\n\tif ( false ) {\n\t\tyield from array();\n\t}\n})();", false ),
			'iife_short_circuited_and'                    => $autoload( "false && (static function () {\n{$load_files_loop}\n})();", false ),
			'iife_inside_if_conditional'                  => $autoload( "if ( false ) {\n(static function () {\n{$load_files_loop}\n})();\n}", false ),
			'namespaced_noop_call_user_func'              => $autoload( "namespace RAN\\Example;\nfunction call_user_func( callable \$cb ): void {}\ncall_user_func( static function () {\n{$load_files_loop}\n} );", false ),
			'later_ns_use_function_does_not_leak_unbracketed' => $autoload( "namespace RAN\\First;\nfunction call_user_func( callable \$cb ): void {}\ncall_user_func( static function () {\n{$load_files_loop}\n} );\nnamespace RAN\\Second;\nuse function call_user_func;", false ),
			'later_ns_use_function_does_not_leak_bracketed' => $autoload( "namespace RAN\\First {\nfunction call_user_func( callable \$cb ): void {}\ncall_user_func( static function () {\n{$load_files_loop}\n} );\n}\nnamespace RAN\\Second {\nuse function call_user_func;\n}", false ),
			'global_mixed_group_use_shadows_call_user_func' => $autoload( "use Foo\\{function noop as call_user_func};\ncall_user_func( static function () {\n{$load_files_loop}\n} );", false ),
			'global_group_use_function_shadows_call_user_func' => $autoload( "use function Foo\\{noop as call_user_func};\ncall_user_func( static function () {\n{$load_files_loop}\n} );", false ),
			'iife_bare_block_return_before_loop'          => $autoload( "(static function () {\n\t\$filesToLoad = require __DIR__ . '/composer/autoload_files.php';\n\t{\n\t\treturn;\n\t}\n\tforeach ( \$filesToLoad as \$fileIdentifier => \$file ) {\n\t\trequire \$file;\n\t}\n})();", false ),
		);
	}

	#[DataProvider( 'provide_direct_api_guard_reachability_cases' )]
	public function test_manifest_free_direct_api_guard_reachability( string $php_body, bool $should_pass ): void {
		$result = $this->run_zip_case( self::guard_files( $php_body ) );

		if ( $should_pass ) {
			$this->assert_passes( $result );
		} else {
			$this->assert_fails_with( $result, self::UNREACHABLE_ERRORS );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function provide_direct_api_guard_reachability_cases(): array {
		return array(
			'short_circuited_and_iife'         => array( "false && (static function () {\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();", false ),
			'short_circuited_or_iife'          => array( "true || (static function () {\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();", false ),
			'short_circuited_and_direct_check' => array( 'false && RAN_BOOSTER_PROVIDER_API_VERSION === 15;', false ),
			'dead_if_false_branch'             => array( "if ( false ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}", false ),
			'dead_if_zero_branch'              => array( "if ( 0 ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}", false ),
			'dead_if_null_branch'              => array( "if ( null ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}", false ),
			'dead_if_not_true_branch'          => array( "if ( ! true ) {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}", false ),
			'after_unconditional_return'       => array( "return;\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}", false ),
			'after_bare_block_return'          => array( "{\n\treturn;\n}\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}", false ),
			'after_unconditional_exit'         => array( "exit( 0 );\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}", false ),
			'after_unconditional_throw'        => array( "throw new \\RuntimeException( 'stop' );\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}", false ),
			'iife_after_bare_block_return'     => array( "(static function () {\n\t{\n\t\treturn;\n\t}\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();", false ),
			'generator_iife_direct_check'      => array( "(static function () {\n\tyield;\n\treturn RAN_BOOSTER_PROVIDER_API_VERSION === 15;\n})();", false ),
			'after_conditional_exit_guard'     => array( "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}", true ),
			'after_short_circuit_or_exit'      => array( "defined( 'ABSPATH' ) || exit;\nif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\treturn;\n}", true ),
			'else_after_if_false'              => array( "if ( false ) {\n\treturn;\n} else {\n\tif ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) {\n\t\treturn;\n\t}\n}", true ),
			'direct_return_guard_expr'         => array( 'return 15 === RAN_BOOSTER_PROVIDER_API_VERSION;', true ),
			'bracketed_ns_standalone_guard'    => array( "namespace {\n\t(static function () {\n\t\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n\t})();\n}", true ),
		);
	}

	#[DataProvider( 'provide_parenthesized_mismatch_guards' )]
	public function test_parenthesized_php_guards_and_version_compare_mismatches_fail_closed( string $guard_expression ): void {
		$result = $this->run_zip_case( self::guard_files( $guard_expression, true ), self::PROVIDER_15, '1.0.0' );

		$this->assert_fails_with( $result, array( 'shipped PHP source requires RAN_BOOSTER_PROVIDER_API_VERSION=14' ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function provide_parenthesized_mismatch_guards(): array {
		return array(
			'parenthesized_constant_not_identical'   => array( "if ( (\\constant('RAN_BOOSTER_PROVIDER_API_VERSION')) !== 14 ) { return; }" ),
			'double_parenthesized_both_sides'        => array( "if ( ((\\constant('RAN_BOOSTER_PROVIDER_API_VERSION'))) === (14) ) { return; }" ),
			'parenthesized_less_than'                => array( 'if ( (RAN_BOOSTER_PROVIDER_API_VERSION) < 14 ) { return; }' ),
			'version_compare_parenthesized'          => array( "if ( version_compare( (\\constant('RAN_BOOSTER_PROVIDER_API_VERSION')), ('14'), '<' ) ) { return; }" ),
			'string_cast_and_numeric_string_literal' => array( "if ( (string) ((\\constant('RAN_BOOSTER_PROVIDER_API_VERSION'))) !== ('14') ) { return; }" ),
			'symmetric_numeric_string_and_cast'      => array( "if ( (\"14\") !== (string) ((\\constant('RAN_BOOSTER_PROVIDER_API_VERSION'))) ) { return; }" ),
		);
	}

	#[DataProvider( 'provide_php_guard_comparison_cases' )]
	public function test_php_guard_comparison_and_type_rules(
		string $guard_expression,
		bool $with_manifest,
		?string $expected_error
	): void {
		$result = $this->run_zip_case( self::guard_files( $guard_expression, $with_manifest ) );

		if ( null === $expected_error ) {
			$this->assert_passes( $result );
		} else {
			$this->assert_fails_with( $result, array( $expected_error ) );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: bool, 2: string|null}>
	 */
	public static function provide_php_guard_comparison_cases(): array {
		$cases = array(
			// Strict comparison operand type mismatches and matched-type valid forms.
			'manifest_free_int_not_identical_string' => array( "if ( RAN_BOOSTER_PROVIDER_API_VERSION !== '15' ) { return; }", false, 'mismatched operand types' ),
			'manifest_free_int_identical_string'     => array( "if ( RAN_BOOSTER_PROVIDER_API_VERSION === '15' ) { return; }", false, 'mismatched operand types' ),
			'manifest_free_string_cast_vs_int'       => array( 'if ( (string) RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) { return; }', false, 'mismatched operand types' ),
			'manifest_backed_int_not_identical_str'  => array( "if ( RAN_BOOSTER_PROVIDER_API_VERSION !== '15' ) { return; }", true, 'mismatched operand types' ),
			'defined_and_strict_identical'           => array( "if ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) { return; }", false, null ),
			'string_cast_identical_string'           => array( "if ( (string) RAN_BOOSTER_PROVIDER_API_VERSION === '15' ) { return; }", false, null ),
			'int_cast_string_identical'              => array( "if ( (int) '15' === RAN_BOOSTER_PROVIDER_API_VERSION ) { return; }", false, null ),
			'loose_equal_string'                     => array( "if ( RAN_BOOSTER_PROVIDER_API_VERSION == '15' ) { return; }", false, null ),
			'greater_than_or_equal_int'              => array( 'if ( RAN_BOOSTER_PROVIDER_API_VERSION >= 15 ) { return; }', false, null ),
		);

		$dual_mode_guards = array(
			'arithmetic_rhs'                        => array( 'if ( RAN_BOOSTER_PROVIDER_API_VERSION !== (14) + 0 ) { return; }', 'unsupported comparison' ),
			'float_cast_lhs'                        => array( 'if ( (float) (RAN_BOOSTER_PROVIDER_API_VERSION) !== 14 ) { return; }', 'unsupported comparison' ),
			'bitshift_rhs'                          => array( 'if ( RAN_BOOSTER_PROVIDER_API_VERSION === 15 << 1 ) { return; }', 'unsupported comparison' ),
			'wrapped_arithmetic_rhs'                => array( "if ( ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION !== (14) + 0 ) === true ) { return; }", 'unsupported comparison' ),
			'guard_after_preceding_if_block'        => array( "if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) ) {\n\treturn;\n}\nRAN_BOOSTER_PROVIDER_API_VERSION === 15 && function_exists( 'add_action' );", null ),
			'parenthesized_guard_after_if_block'    => array( "if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) ) {\n\treturn;\n}\n( RAN_BOOSTER_PROVIDER_API_VERSION ) === 15 ? null : add_action( 'init', '__return_null' );", null ),
			'boolean_wrapper_identical_true'        => array( "if ( ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) === true ) { return; }", null ),
			'boolean_wrapper_not_identical_false'   => array( "if ( ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && RAN_BOOSTER_PROVIDER_API_VERSION === 15 ) !== false ) { return; }", null ),
			'boolean_wrapper_yoda_true_and_vc_call' => array( "if ( true === ( defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' ) && version_compare( RAN_BOOSTER_PROVIDER_API_VERSION, '15', '>=' ) ) ) { return; }", null ),
		);

		foreach ( $dual_mode_guards as $case_name => $spec ) {
			$cases[ "{$case_name} (manifest_backed)" ] = array( $spec[0], true, $spec[1] );
			$cases[ "{$case_name} (manifest_free)" ]   = array( $spec[0], false, $spec[1] );
		}

		return $cases;
	}

	public function test_composer_require_php_stability_flag_passes_and_malformed_or_branch_fails_closed(): void {
		$run_require_php = fn ( string $constraint ): array => $this->run_zip_case(
			array(
				self::PLUGIN_BASENAME => self::plugin_header_php( self::RELEASE_VERSION, '8.3', '7.0' ),
				self::COMPOSER_PATH   => self::composer_manifest_json( array( 'provider' => 15 ), $constraint ),
			),
			self::PROVIDER_15,
			'1.0.0'
		);

		$this->assert_passes( $run_require_php( '^8.3@stable' ) );
		$this->assert_fails_with( $run_require_php( '^8.3 || invalid' ), array( 'composer.json require.php is invalid' ) );
	}

	/**
	 * @param array<string, string> $files                 Archive entry path => file contents.
	 * @param list<string>          $expected_errors       Required stderr fragments.
	 * @param array<string, int>    $required_apis         Declared required_apis map.
	 * @param array<string, mixed>  $declaration_overrides Optional overrides for the generated declaration.
	 */
	#[DataProvider( 'provide_validation_failure_cases' )]
	public function test_validation_and_contract_mismatches_fail_closed(
		array $files,
		array $expected_errors,
		string $core_version = self::BETA_CORE_VERSION,
		array $required_apis = self::PROVIDER_15,
		array $declaration_overrides = array()
	): void {
		$result = $this->run_zip_case( $files, $required_apis, $core_version, $declaration_overrides );

		$this->assert_fails_with( $result, $expected_errors );
	}

	/**
	 * @return array<string, array{0: array<string, string>, 1: list<string>, 2?: string, 3?: array<string, int>, 4?: array<string, mixed>}>
	 */
	public static function provide_validation_failure_cases(): array {
		$portability_5 = array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5 );

		return array(
			'manifest_and_disagreeing_fq_constant_call'  => array(
				array(
					self::PLUGIN_BASENAME                => self::plugin_header_php( self::RELEASE_VERSION, '8.3', '7.0' ),
					self::COMPOSER_PATH                  => self::composer_manifest_json( array( 'portability' => 5 ) ),
					'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tprivate const REQUIRED = 4;\n\tpublic function check(): bool {\n\t\treturn self::REQUIRED === \\constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' );\n\t}\n}\n",
				),
				array( 'shipped PHP source requires RAN_BOOSTER_PORTABILITY_API_VERSION=4' ),
				'1.0.0',
				$portability_5,
			),
			'sha256_mismatch'                            => array(
				array(
					self::PLUGIN_BASENAME                => self::plugin_bootstrap_php(),
					'ran-booster-example/src/Plugin.php' => self::reachable_plugin_class_php(),
				),
				array( 'SHA-256 mismatch' ),
				self::BETA_CORE_VERSION,
				self::PROVIDER_15,
				array( 'asset_sha256' => str_repeat( '0', 64 ) ),
			),
			'composer_manifest_api_mismatch'             => array(
				array(
					self::PLUGIN_BASENAME => self::plugin_header_php(),
					self::COMPOSER_PATH   => self::composer_manifest_json( array( 'portability' => 4 ) ),
				),
				array( 'composer.json requires RAN_BOOSTER_PORTABILITY_API_VERSION=4' ),
				self::BETA_CORE_VERSION,
				$portability_5,
			),
			'php_source_fq_constant_api_mismatch'        => array(
				array(
					self::PLUGIN_BASENAME                => self::plugin_bootstrap_php(),
					'ran-booster-example/src/Plugin.php' => "<?php\nnamespace RAN\\Example;\nfinal class Plugin {\n\tprivate const REQUIRED_PORTABILITY_API_VERSION = 4;\n\tpublic static function boot(): void {\n\t\tadd_action( 'init', array( new self(), 'ok' ) );\n\t}\n\tpublic function ok(): bool {\n\t\treturn self::REQUIRED_PORTABILITY_API_VERSION === \\constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' );\n\t}\n}\n",
				),
				array( 'shipped PHP source requires RAN_BOOSTER_PORTABILITY_API_VERSION=4' ),
				self::BETA_CORE_VERSION,
				$portability_5,
			),
			'missing_manifest_and_php_api_checks'        => array(
				array( self::PLUGIN_BASENAME => self::plugin_header_php() ),
				array( 'declares no authoritative Booster API requirements' ),
			),
			'missing_plugin_name_header'                 => array(
				array(
					self::PLUGIN_BASENAME => "<?php\n/**\n * Version: 0.1.0-beta.1\n * Requires at least: 7.0\n * Requires PHP: 8.2\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster-example\n */\n",
					self::COMPOSER_PATH   => self::valid_composer_json(),
				),
				array( 'missing a single non-empty Plugin Name header' ),
				'1.0.0',
			),
			'higher_php_or_wp_floor_than_core'           => array(
				array(
					self::PLUGIN_BASENAME => self::plugin_header_php( self::RELEASE_VERSION, '8.4', '7.1' ),
					self::COMPOSER_PATH   => self::valid_composer_json(),
				),
				array(
					'Requires PHP (8.4) exceeds Booster Core floor',
					'Requires at least (7.1) exceeds Booster Core floor',
				),
			),
			'omitted_requires_php_and_at_least_headers'  => array(
				array(
					self::PLUGIN_BASENAME => "<?php\n/**\n * Plugin Name: RAN Booster Example\n * Version: 0.1.0-beta.1\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster-example\n */\n",
					self::COMPOSER_PATH   => self::valid_composer_json(),
				),
				array(
					'missing a single non-empty Requires PHP header',
					'missing a single non-empty Requires at least header',
				),
				'1.0.0',
			),
			'non_string_manifest_floors_and_require_php' => array(
				array(
					self::PLUGIN_BASENAME => self::plugin_header_php( self::RELEASE_VERSION, '8.3', '7.0' ),
					self::COMPOSER_PATH   => self::composer_manifest_json(
						array( 'provider' => 15 ),
						'^8.4',
						array(
							'requires-php'       => 8.3,
							'requires-wordpress' => 7,
						)
					),
				),
				array(
					'composer.json require.php (^8.4) is not satisfied by Booster Core PHP floor',
					'requires-php must be a version string',
					'requires-wordpress must be a version string',
				),
				'1.0.0',
			),
			'version_header_mismatch'                    => array(
				array(
					self::PLUGIN_BASENAME => self::plugin_header_php( '0.1.0-beta.99' ),
					self::COMPOSER_PATH   => self::valid_composer_json(),
				),
				array( "plugin Version header '0.1.0-beta.99' does not match release_version '0.1.0-beta.1'" ),
			),
			'non_https_asset_url'                        => array(
				array(
					self::PLUGIN_BASENAME => self::plugin_header_php(),
					self::COMPOSER_PATH   => self::valid_composer_json(),
				),
				array( 'non-HTTPS or malformed asset_url' ),
				self::BETA_CORE_VERSION,
				self::PROVIDER_15,
				array( 'asset_url' => 'http://github.com/RocketsAreNostalgic/ran-booster-example/releases/download/v0.1.0-beta.1/ran-booster-example-0.1.0-beta.1.zip' ),
			),
		);
	}

	/**
	 * @param array<string, string> $extra_files Archive entries added alongside the valid plugin header and composer.json.
	 */
	#[DataProvider( 'provide_archive_safety_cases' )]
	public function test_archive_safety_rejects_traversal_symlink_collisions_and_out_of_root_entries(
		array $extra_files,
		string $expected_error,
		?string $symlink_entry = null
	): void {
		$files  = array_merge(
			array(
				self::PLUGIN_BASENAME => self::plugin_header_php(),
				self::COMPOSER_PATH   => self::valid_composer_json(),
			),
			$extra_files
		);
		$result = $this->run_zip_case( $files, self::PROVIDER_15, '1.0.0', array(), $symlink_entry );

		$this->assert_fails_with( $result, array( $expected_error ) );
	}

	/**
	 * @return array<string, array{0: array<string, string>, 1: string, 2?: string}>
	 */
	public static function provide_archive_safety_cases(): array {
		return array(
			'path_traversal'        => array(
				array( 'ran-booster-example/../evil.php' => "<?php\n" ),
				'path_dot_segment',
			),
			'outside_plugin_root'   => array(
				array( 'other-root/file.php' => "<?php\n" ),
				'outside_plugin_root',
			),
			'symlink_entry'         => array(
				array( 'ran-booster-example/link.php' => 'ran-booster-example.php' ),
				'entry_type_special',
				'ran-booster-example/link.php',
			),
			'case_collision'        => array(
				array(
					'ran-booster-example/src/Helper.php' => "<?php\n",
					'ran-booster-example/src/helper.php' => "<?php\n",
				),
				'path_duplicate',
			),
			'file_parent_collision' => array(
				array(
					'ran-booster-example/src'            => 'not-a-dir',
					'ran-booster-example/src/Helper.php' => "<?php\n",
				),
				'file_parent_collision',
			),
		);
	}

	public function test_over_limit_expanded_metadata_entry_fails_closed(): void {
		// Generate incompressible payload exceeding MAX_METADATA_ENTRY_BYTES so it stays below the compression-ratio limit and specifically exercises the per-entry metadata cap.
		$padding            = bin2hex( random_bytes( (int) ( ListedExtensionVerifier::MAX_METADATA_ENTRY_BYTES / 2 ) + 64 ) );
		$oversized_manifest = '{"comment":"' . $padding . '"}';
		self::assertGreaterThan( ListedExtensionVerifier::MAX_METADATA_ENTRY_BYTES, strlen( $oversized_manifest ) );

		$result = $this->run_zip_case(
			array(
				self::PLUGIN_BASENAME => self::plugin_header_php(),
				self::COMPOSER_PATH   => $oversized_manifest,
			),
			self::PROVIDER_15,
			'1.0.0'
		);

		$this->assert_fails_with( $result, array( 'exceeds metadata inspection limit' ) );
	}

	public function test_beta_allowlist_skips_during_beta_and_hard_fails_on_non_beta_and_malformed_versions(): void {
		$dir          = $this->create_temp_dir();
		$zip          = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				self::PLUGIN_BASENAME => self::plugin_header_php(),
				self::COMPOSER_PATH   => self::composer_manifest_json( array( 'portability' => 4 ) ),
			)
		);
		$declarations = array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 4 ) ) );
		$allowlist    = array(
			array(
				'id'                      => self::PLUGIN_SLUG,
				'api_constant'            => 'RAN_BOOSTER_PORTABILITY_API_VERSION',
				'expected_pinned_version' => 4,
				'tracking_issue'          => 'https://github.com/RocketsAreNostalgic/ran-booster/issues/1390',
			),
		);

		$beta_result = $this->run_script( $dir, $declarations, $allowlist, array(), self::BETA_CORE_VERSION );
		self::assertSame( 0, $beta_result['exit'], $beta_result['stderr'] );
		self::assertStringContainsString( 'SKIP ran-booster-example (beta allowlist:', $beta_result['stdout'] );

		foreach ( array( '1.0.0-rc.1', '1.0.0', '1.0.0+meta', '1.0.0-alpha.1', '01.0.0-beta.1', '1.0.0-beta.' ) as $rejected_version ) {
			$result = $this->run_script( $dir, $declarations, $allowlist, array( self::PLUGIN_SLUG => $zip ), $rejected_version );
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
	 * Build an isolated ZIP fixture and invoke the verifier script against it.
	 *
	 * @param array<string, string> $files                 Archive entry path => file contents.
	 * @param array<string, int>    $required_apis         Declared required_apis map.
	 * @param array<string, mixed>  $declaration_overrides Optional overrides for the generated declaration.
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_zip_case(
		array $files,
		array $required_apis = self::PROVIDER_15,
		string $core_version = self::BETA_CORE_VERSION,
		array $declaration_overrides = array(),
		?string $symlink_entry = null
	): array {
		$dir         = $this->create_temp_dir();
		$zip         = $this->build_zip( $dir . '/ran-booster-example.zip', $files, $symlink_entry );
		$declaration = array_merge( $this->declaration( $zip, $required_apis ), $declaration_overrides );

		return $this->run_script(
			$dir,
			array( $declaration ),
			array(),
			array( self::PLUGIN_SLUG => $zip ),
			$core_version
		);
	}

	/**
	 * @param array{exit: int, stdout: string, stderr: string} $result Subprocess result.
	 */
	private function assert_passes( array $result ): void {
		self::assertSame( 0, $result['exit'], $result['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'] );
	}

	/**
	 * @param array{exit: int, stdout: string, stderr: string} $result             Subprocess result.
	 * @param list<string>                                     $expected_fragments Required stderr fragments.
	 */
	private function assert_fails_with( array $result, array $expected_fragments ): void {
		self::assertSame( 1, $result['exit'], $result['stderr'] );
		foreach ( $expected_fragments as $fragment ) {
			self::assertStringContainsString( $fragment, $result['stderr'] );
		}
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

		$this->write_file( $declarations_path, self::encode_json( $declarations ) );
		$this->write_file(
			$allowlist_path,
			self::encode_json(
				array(
					'schema'         => 'ran-booster-listed-extension-compat-allowlist',
					'schema_version' => 1,
					'entries'        => $allowlist,
				)
			)
		);
		$this->write_file( $fixture_map_path, self::encode_json( array() === $fixture_map ? new \stdClass() : $fixture_map ) );
		$this->write_file(
			$core_apis_path,
			self::encode_json(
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
			'id'                   => self::PLUGIN_SLUG,
			'plugin'               => self::PLUGIN_BASENAME,
			'required_apis'        => $required_apis,
			'release_version'      => self::RELEASE_VERSION,
			'asset_url'            => 'https://github.com/RocketsAreNostalgic/ran-booster-example/releases/download/v0.1.0-beta.1/ran-booster-example-0.1.0-beta.1.zip',
			'asset_sha256'         => $sha256,
			'canonical_update_uri' => 'https://github.com/RocketsAreNostalgic/ran-booster-example',
		);
	}

	/**
	 * @return array<string, string>
	 */
	private static function guard_files( string $php_body, bool $with_manifest = false ): array {
		$files = array(
			self::PLUGIN_BASENAME => self::plugin_header_php( self::RELEASE_VERSION, '8.3', '7.0' ) . "\n{$php_body}\n",
		);
		if ( $with_manifest ) {
			$files[ self::COMPOSER_PATH ] = self::valid_composer_json();
		}

		return $files;
	}

	/**
	 * Encode an example composer.json manifest while preserving omitted optional keys verbatim.
	 *
	 * @param array<string, int>   $required_apis   Short API key => required version.
	 * @param array<string, mixed> $extension_extra Additional extra.ran-booster-extension fields.
	 * @param array<string, mixed> $top_level_extra Additional top-level composer.json fields.
	 */
	private static function composer_manifest_json(
		array $required_apis,
		?string $require_php = null,
		array $extension_extra = array(),
		array $top_level_extra = array()
	): string {
		$manifest = $top_level_extra;
		if ( null !== $require_php ) {
			$manifest['require'] = array( 'php' => $require_php );
		}
		$manifest['extra'] = array(
			'ran-booster-extension' => array_merge(
				array( 'id' => self::PLUGIN_SLUG ),
				$extension_extra,
				array(
					'booster-apis' => array(
						'required' => $required_apis,
					),
				)
			),
		);

		return self::encode_json( $manifest );
	}

	private static function valid_composer_json(): string {
		return self::composer_manifest_json( array( 'provider' => 15 ), '^8.2' );
	}

	private static function plugin_header_php(
		string $version = self::RELEASE_VERSION,
		string $requires_php = '8.2',
		string $requires_wp = '7.0'
	): string {
		return "<?php\n/**\n"
			. " * Plugin Name: RAN Booster Example\n"
			. " * Version: {$version}\n"
			. " * Requires at least: {$requires_wp}\n"
			. " * Requires PHP: {$requires_php}\n"
			. " * Update URI: https://github.com/RocketsAreNostalgic/ran-booster-example\n"
			. " */\n";
	}

	private static function plugin_bootstrap_php(): string {
		return self::plugin_header_php()
			. "\ndeclare(strict_types=1);\n\\RAN\\Example\\Plugin::boot();\n";
	}

	private static function reachable_plugin_class_php(): string {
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
			. "\t\t\t&& 15 === RAN_BOOSTER_PROVIDER_API_VERSION\n"
			. "\t\t\t&& defined( 'RAN_BOOSTER_ADDON_API_VERSION' )\n"
			. "\t\t\t&& 17 === RAN_BOOSTER_ADDON_API_VERSION;\n"
			. "\t}\n"
			. "}\n";
	}

	/**
	 * @param array<string, string> $files Archive entry path => file contents.
	 */
	private function build_zip( string $path, array $files, ?string $symlink_entry = null ): string {
		$zip = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $files as $entry_name => $contents ) {
			self::assertTrue( $zip->addFromString( $entry_name, $contents ) );
		}
		if ( null !== $symlink_entry ) {
			self::assertTrue(
				$zip->setExternalAttributesName( $symlink_entry, ZipArchive::OPSYS_UNIX, ( 0120777 << 16 ) )
			);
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

	private static function encode_json( mixed $value ): string {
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
