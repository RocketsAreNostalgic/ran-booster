<?php
/**
 * Quality guard tests for PHPCS/WPCS ruleset selection, suppression guards, and tracked PHP file discovery.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Quality;

use DOMDocument;
use DOMElement;
use DOMXPath;
use FilesystemIterator;
use PHP_CodeSniffer\Config;
use PHP_CodeSniffer\Files\FileList;
use PHP_CodeSniffer\Runner;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Verifies PHPCS/WPCS ruleset selection, suppression guards, and tracked PHP file discovery coverage. */
final class StandardsCoverageTest extends TestCase {

	private const DEFAULT_SNIFFS          = 'WordPress.PHP.YodaConditions,Generic.CodeAnalysis.UnusedFunctionParameter,Universal.NamingConventions.NoReservedKeywordParameterNames';
	private const PREFIX_ALL_GLOBALS      = 'WordPress.NamingConventions.PrefixAllGlobals';
	private const XML_DECLARATION_PATTERN = '~\A(?:\xEF\xBB\xBF)?<\?xml[ \t\r\n]+version[ \t\r\n]*=[ \t\r\n]*(?:"1\.[01]"|\'1\.[01]\')(?:[ \t\r\n]+encoding[ \t\r\n]*=[ \t\r\n]*(?:"[A-Za-z][A-Za-z0-9._-]*"|\'[A-Za-z][A-Za-z0-9._-]*\'))?(?:[ \t\r\n]+standalone[ \t\r\n]*=[ \t\r\n]*(?:"(?:yes|no)"|\'(?:yes|no)\'))?[ \t\r\n]*\?>~';

	/** @var list<string> */
	private array $temp_paths = array();

	#[After]
	protected function cleanup_temp_paths(): void {
		$paths            = array_reverse( $this->temp_paths );
		$this->temp_paths = array();
		foreach ( $paths as $path ) {
			if ( is_link( $path ) || is_file( $path ) ) {
				$this->remove_file( $path );
			} elseif ( is_dir( $path ) ) {
				$this->remove_tree( $path );
			}
		}
	}

	public function test_owned_php_cannot_disable_every_standard(): void {
		foreach ( $this->tracked_php_files( $this->repo_path() ) as $path ) {
			self::assertFalse( $this->has_blanket_suppression( $this->read_file( $path ), $path ), $path . ' must identify the specific rule and reason instead of suppressing a whole standard or category.' );
		}
	}

	public function test_canonical_commands_keep_the_inventory_checker_scope(): void {
		$manifest = $this->decode_json_array( $this->read_file( $this->repo_path( 'composer.json' ) ) );
		self::assertIsArray( $manifest['scripts'] ?? null );
		$scripts = $manifest['scripts'];
		self::assertSame( 'phpcs -d memory_limit=512M --standard=.phpcs.xml --report=summary', $scripts['standards'] ?? null, 'Command changes must preserve the real-checker inventory contract; extra paths or ignore arguments cannot silently narrow it.' );
		self::assertSame( 'phpcbf -d memory_limit=512M --standard=.phpcs.xml --report=summary', $scripts['standards:fix'] ?? null, 'Check and fix must keep the same reviewed selection.' );
		self::assertSame(
			array(
				'Composer\\Config::disableProcessTimeout',
				'@php -d memory_limit=-1 vendor/bin/phpunit --configuration phpunit.xml --fail-on-phpunit-deprecation',
			),
			$scripts['test:unit'] ?? null,
			'Unit tests must disable Composer process timeout before invoking PHPUnit.'
		);
		self::assertSame( 'bash tests/installed-runtime-expectations-contract.sh', $scripts['test:installed-runtime-expectations'] ?? null );
		self::assertIsArray( $scripts['test'] ?? null );
		self::assertContains( '@test:installed-runtime-expectations', $scripts['test'] );

		$package_manifest = $this->decode_json_array( $this->read_file( $this->repo_path( 'package.json' ) ) );
		self::assertIsArray( $package_manifest['scripts'] ?? null );
		$package_scripts = $package_manifest['scripts'];
		self::assertSame( "node --test 'tests/e2e/**/*.test.mjs'", $package_scripts['test:e2e:unit'] ?? null );
		self::assertIsString( $package_scripts['check'] ?? null );
		self::assertStringContainsString( 'pnpm test:e2e:unit', $package_scripts['check'] );
	}

	/** Isolate PHP_CodeSniffer loading so its token polyfills never pollute PHPStan's parser in the shared PHPUnit process. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_checker_selection_covers_tracked_files_exclusions_and_new_roots(): void {
		$tracked  = $this->tracked_php_files( $this->repo_path() );
		$selected = $this->selected_php_files();
		self::assertNotEmpty( $tracked );
		self::assertSame( array(), array_values( array_diff( $tracked, $selected ) ), 'Every tracked PHP file needs standards coverage; a new exclusion requires explicit policy review.' );

		$excluded          = __DIR__ . '/TypeContractRegressionTest.php';
		$files             = array( __FILE__, $excluded );
		$filtered_selected = $this->selected_php_files( array( '--ignore=*/' . basename( $excluded ), ...$files ) );
		self::assertSame( array( __FILE__ ), $filtered_selected );
		self::assertSame( array( $excluded ), array_values( array_diff( $files, $filtered_selected ) ) );
		self::assertSame( $files, $this->selected_php_files( $files ) );

		list( $root, $directory ) = $this->create_temp_git_dir( 'ran-standards' );
		$path                     = $directory . '/probe.php';
		$source                   = "#!/usr/bin/env php\n<?php\n// phpcs:disable\n";
		$this->write_file( $path, $source );
		$this->write_file( $directory . '/new-command', $source );
		$this->git_output( $root, array( 'add', '--', 'new-tooling/probe.php', 'new-tooling/new-command' ) );

		$fixture_tracked  = $this->tracked_php_files( $root );
		$fixture_selected = $this->selected_php_files( array( $directory ) );
		self::assertSame( array( $directory . '/new-command', $path ), $fixture_tracked );
		self::assertSame( array( $directory . '/new-command' ), array_values( array_diff( $fixture_tracked, $fixture_selected ) ), 'The canonical standards coverage comparison must reject an unsupported PHP entrypoint.' );
		self::assertContains( $path, $fixture_selected );
		self::assertTrue( $this->has_blanket_suppression( $this->read_file( $fixture_tracked[0] ) ) );

		// Distinct stems preserve both suffix cases on case-insensitive filesystems.
		$template_names = array( 'template.phtml', 'template-uppercase.PHTML', 'template.inc', 'template.html', 'template.htm', 'template.custom', 'template.tpl', 'template.png', 'template-command' );
		foreach ( $template_names as $name ) {
			$this->write_file( $directory . '/' . $name, ( 'template.png' === $name ? "\x89PNG\r\n\x1a\n" : '' ) . str_repeat( '<p>Template</p>', 100 ) . '<?php function ( {' );
			$this->git_output( $root, array( 'add', '--', 'new-tooling/' . $name ) );
		}
		$after_templates_tracked  = $this->tracked_php_files( $root );
		$after_templates_selected = $this->selected_php_files( array( $directory ) );
		foreach ( $template_names as $name ) {
			self::assertContains( $directory . '/' . $name, $after_templates_tracked );
		}
		foreach ( array( 'template.phtml', 'template-uppercase.PHTML', 'template-command' ) as $unselected ) {
			self::assertNotContains( $directory . '/' . $unselected, $after_templates_selected );
		}
	}

	public function test_tracked_php_discovery_distinguishes_short_tags_xml_and_inert_formats(): void {
		list( $root, $directory ) = $this->create_temp_git_dir( 'ran-discovery' );
		$short_path               = $directory . '/short.tpl';
		foreach ( array(
			'<main>Template</main><? echo 7; ?>'        => true,
			"\xEF\xBB\xBF<? echo 7; ?>"                 => true,
			str_repeat( '<p>Template</p>', 100 ) . '<? echo 7; ?>' => true,
			'<?xmlfoo ?>'                               => true,
			'<?xml version="1.0"?><root/><? echo 7; ?>' => true,
			'<?xml version="1.0"?><root/>'              => false,
			"\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?><root/>" => false,
		) as $source => $expected ) {
			$this->write_file( $short_path, $source );
			$this->git_output( $root, array( 'add', '--', 'new-tooling/short.tpl' ) );
			self::assertSame( $expected, in_array( $short_path, $this->tracked_php_files( $root ), true ), $source );
		}

		foreach ( array(
			'example.md'   => 'Example: <?php echo 1;',
			'example.json' => '"Example: <?php echo 1;"',
			'example.sh'   => "#!/usr/bin/env bash\necho '<?php echo 1;'\n",
		) as $name => $inert_source ) {
			$fixture_path = $directory . '/' . $name;
			$this->write_file( $fixture_path, $inert_source );
			$this->git_output( $root, array( 'add', '--', 'new-tooling/' . $name ) );
			self::assertNotContains( $fixture_path, $this->tracked_php_files( $root ) );
			$this->write_file( $fixture_path, '<? echo 7; ?>' );
			self::assertContains( $fixture_path, $this->tracked_php_files( $root ) );
			if ( 'example.md' !== $name ) {
				$this->write_file( $fixture_path, '<p>Template</p><? echo 7; ?>' );
				self::assertContains( $fixture_path, $this->tracked_php_files( $root ) );
			}
		}
	}

	/** @return array<string, array{string, string, string}> */
	public static function provide_narrowed_real_annotations(): array {
		return array(
			'escape_output'      => array( 'RAN/Admin/Component/RepositoryDetailRenderer.php', 'WordPress.Security.EscapeOutput.OutputNotEscaped', "echo \$unescaped_probe;\n" ),
			'nonce_verification' => array( 'RAN/Admin/DeploymentAdminPresenter.php', 'WordPress.Security.NonceVerification.Recommended', "\$query_probe = \$_GET['probe'];\n" ),
			'prefix_all_globals' => array( 'tests/Uninstall/UninstallWordPressFunctions.php', 'WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound', "function unrelated_probe() {}\n" ),
			'alternative_fopen'  => array( 'RAN/Secrets/PosixLockedFile.php', 'WordPress.WP.AlternativeFunctions.file_system_operations_fopen', "fopen( '/tmp/unused-probe', 'rb' );\n" ),
			'alternative_parse'  => array( 'RAN/Deployment/BranchArchiveTransfer.php', 'WordPress.WP.AlternativeFunctions.parse_url_parse_url', "parse_url( 'https://example.invalid/' );\n" ),
		);
	}

	#[DataProvider( 'provide_narrowed_real_annotations' )]
	public function test_narrowed_real_annotations_do_not_cover_new_neighbors( string $path, string $diagnostic, string $probe ): void {
		$source = $this->read_file( $this->repo_path( $path ) );
		self::assertStringContainsString( 'phpcs:ignore ' . $diagnostic, $source );
		$sniff = implode( '.', array_slice( explode( '.', $diagnostic ), 0, 3 ) );
		self::assertNotContains( $diagnostic, $this->inspect( $source, $path, $sniff )['sources'] );
		self::assertContains( $diagnostic, $this->inspect( $source . "\n" . $probe, $path, $sniff )['sources'] );
	}

	public function test_rule_exclusions_only_cover_the_immutable_generated_binding(): void {
		$exclusions = $this->query_elements( $this->read_file( $this->repo_path( '.phpcs.xml' ) ), '//rule/exclude-pattern | //rule/exclude' );
		self::assertCount( 2, $exclusions );
		$patterns = array();
		foreach ( $exclusions as $entry ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes the native parentNode property.
			$parent = $entry->parentNode;
			self::assertInstanceOf( DOMElement::class, $parent );
			self::assertSame( self::PREFIX_ALL_GLOBALS . '.NonPrefixedVariableFound', $parent->getAttribute( 'ref' ) );
			$patterns[] = $this->node_text( $entry );
		}
		self::assertSame(
			array(
				'/views/generated/ran-admin-shell\\.php$',
				'/views/generated/ran-admin-shell-footer\\.php$',
			),
			$patterns
		);
		$root = $this->repo_path();
		foreach ( $this->tracked_php_files( $root ) as $path ) {
			self::assertFalse( $this->has_generated_binding_collision( substr( $path, strlen( $root ) + 1 ) ), 'Only the exact parity-checked root bindings may receive the generated-variable exception: ' . $path );
		}
	}

	public function test_phpstan_annotations_are_identifier_local_with_reasons(): void {
		foreach ( $this->tracked_php_files( $this->repo_path() ) as $path ) {
			foreach ( token_get_all( $this->read_file( $path ) ) as $token ) {
				if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				if ( preg_match_all( '/@phpstan-ignore[^\r\n]*/i', $token[1], $annotations ) ) {
					foreach ( $annotations[0] as $annotation ) {
						self::assertMatchesRegularExpression( '/^@phpstan-ignore\s+[a-zA-Z][a-zA-Z0-9]*\.[a-zA-Z0-9.]+(?:\s*,\s*[a-zA-Z][a-zA-Z0-9]*\.[a-zA-Z0-9.]+)*\s+\(\S.+\)/', $annotation, $path . ':' . $token[2] );
					}
				}
			}
		}
	}

	public function test_blanket_guard_distinguishes_annotations_from_fixture_strings(): void {
		foreach ( array( '// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda', '// phpcs:ignore WordPress.WP.AlternativeFunctions -- Whole sniff.', '// phpcs:disable WordPress.PHP.YodaConditions.NotYoda -- Still future-wide.', '// @CODINGSTANDARDSCHANGESETTING WordPress.NamingConventions.PrefixAllGlobals prefixes rogue', '// PHPCS:DISABLE', '// phpcs:ignorefile', '// phpcs:ignore WordPress -- Too broad.', '// phpcs:disable WordPress.Security -- Too broad.', '// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda, WordPress -- Mixed broad selector.', '// phpcs:disable', '// phpcs:disable -- fixture', '// phpcs:ignore', '// phpcs:ignoreFile -- fixture', "/**\n * @codingStandardsIgnoreStart\n */", '/** @codingStandardsIgnoreFile */', '/** @codingStandardsIgnoreLine */' ) as $annotation ) {
			self::assertTrue( $this->has_blanket_suppression( "<?php\n" . $annotation . "\n" ), $annotation );
		}
		foreach ( array( "<?php\n// phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- Required evaluation order.\n", '<?php $fixture = "// phpcs:disable";', '<?php $fixture = "/* @codingStandardsIgnoreFile */";' ) as $accepted ) {
			self::assertFalse( $this->has_blanket_suppression( $accepted ), $accepted );
		}
	}

	public function test_a_template_binding_cannot_authorize_another_directive_in_the_same_comment(): void {
		$source = "<?php\n/* phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Caller binding.\nphpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Unrelated future-wide escape.\n*/\necho \$_GET['x'];";
		self::assertNotContains( 'WordPress.Security.EscapeOutput.OutputNotEscaped', $this->inspect( $source, 'views/probe.php', 'WordPress.Security.EscapeOutput' )['sources'] );
		self::assertTrue( $this->has_blanket_suppression( $source, 'views/probe.php' ) );
		self::assertFalse( $this->has_blanket_suppression( "<?php\n// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Caller binding.\n", 'views/probe.php' ) );
	}

	public function test_legacy_and_block_suppressions_cannot_hide_checker_findings(): void {
		$probe  = 'function ran_booster_probe( $unused, $value ) { return $value === 1; }';
		$result = $this->inspect( "<?php\n" . $probe, 'RAN/NewQualityProbe.php' );
		self::assertContains( 'WordPress.PHP.YodaConditions.NotYoda', $result['sources'] );
		self::assertContains( 'Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed', $result['sources'] );
		foreach ( array( '@codingStandardsIgnoreStart', '@codingStandardsIgnoreFile', '@codingStandardsIgnoreLine', 'phpcs:disable', 'PHPCS:DISABLE', 'phpcs:ignorefile', 'phpcs:ignoreFileSuffix', 'phpcs:ignoreFile', 'phpcs:ignore' ) as $directive ) {
			foreach ( array( '// ' . $directive, '/* ' . $directive . ' */' ) as $annotation ) {
				$source = "<?php\n" . $annotation . "\n" . $probe;
				self::assertSame( array(), $this->inspect( $source, 'RAN/NewQualityProbe.php' )['sources'], $annotation . ' must demonstrate a real checker suppression.' );
				self::assertTrue( $this->has_blanket_suppression( $source ), $annotation . ' must still fail the independent blanket guard.' );
			}
		}
	}

	public function test_broad_selectors_really_hide_diagnostics_but_fail_the_guard(): void {
		foreach ( array( 'phpcs:ignore WordPress', 'PHPCS:DISABLE WordPress.PHP', 'phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed, WordPress' ) as $directive ) {
			$source = "<?php\n// " . $directive . " -- Broad fixture.\nfunction ran_booster_probe( \$value ) { return \$value === 1; }";
			self::assertNotContains( 'WordPress.PHP.YodaConditions.NotYoda', $this->inspect( $source, 'views/nested/new-probe.php' )['sources'] );
			self::assertTrue( $this->has_blanket_suppression( $source ) );
		}
	}

	public function test_inline_properties_cannot_redefine_the_approved_prefix_policy(): void {
		$sniff  = self::PREFIX_ALL_GLOBALS;
		$source = "<?php\nfunction rogue_function() {}\n";
		self::assertContains( $sniff . '.NonPrefixedFunctionFound', $this->inspect( $source, 'RAN/NewQualityProbe.php', $sniff )['sources'] );
		foreach ( array( 'phpcs:set', 'PHPCS:SET', '@codingStandardsChangeSetting' ) as $directive ) {
			$mutated = "<?php\n// " . $directive . ' ' . $sniff . " prefixes rogue\nfunction rogue_function() {}\n";
			self::assertSame( array(), $this->inspect( $mutated, 'RAN/NewQualityProbe.php', $sniff )['sources'], 'The property annotation must demonstrate a real checker bypass.' );
			self::assertTrue( $this->has_blanket_suppression( $mutated ), 'Source annotations cannot replace the approved ruleset property.' );
		}
	}

	public function test_owned_paths_enforce_condition_parameter_and_variable_naming_checks(): void {
		foreach ( array( 'RAN/NewQualityProbe.php', 'views/new-quality-probe.php', 'scripts/new-quality-probe.php', 'tests/Quality/NewQualityProbe.php', 'new-quality-probe.php' ) as $path ) {
			$result = $this->inspect( '<?php function ran_booster_probe( $unused, $value ) { return $value === 1; }', $path );
			self::assertNotSame( 0, $result['exit'], $path );
			self::assertContains( 'WordPress.PHP.YodaConditions.NotYoda', $result['sources'], $path );
			self::assertContains( 'Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed', $result['sources'], $path );
			self::assertSame( array_fill( 0, 2, 'WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase' ), $this->inspect( '<?php function ran_booster_probe( $camelCase ) { return $camelCase; }', $path, 'WordPress.NamingConventions.ValidVariableName' )['sources'], $path );
		}
	}

	public function test_local_ruleset_arguments_preserve_canonical_diagnostics(): void {
		$xml = $this->read_file( $this->repo_path( '.phpcs.xml' ) );
		self::assertFalse( $this->has_unreviewed_arguments( $xml ), 'Local checker arguments must preserve the reviewed canonical invocation.' );
		$source     = '<?php function ran_booster_probe( $camelCase ) { return $camelCase; }';
		$diagnostic = 'WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase';
		self::assertContains( $diagnostic, $this->inspect( $source, 'RAN/NewQualityProbe.php', '' )['sources'] );
		foreach ( array(
			'sniffs'  => 'Generic.PHP.Syntax',
			'exclude' => 'WordPress.NamingConventions.ValidVariableName',
		) as $name => $value ) {
			$fixture_xml = str_replace( '</ruleset>', '<arg name="' . $name . '" value="' . $value . '"/></ruleset>', $xml );
			self::assertTrue( $this->has_unreviewed_arguments( $fixture_xml ) );
			self::assertNotContains( $diagnostic, $this->inspect_with_ruleset( 'ran-arguments', $fixture_xml, $source, 'RAN/NewQualityProbe.php' )['sources'], 'The rejected argument must hide an actual diagnostic without a probe sniff override.' );
		}
	}

	public function test_owned_method_rule_removal_cannot_hide_inherited_declarations(): void {
		$diagnostic = 'RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase';
		$source     = "<?php\nnamespace RAN;\nclass Probe extends \\stdClass {\n// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Required foreign spelling in this boundary fixture.\npublic function acceptedLegacy(): void {}\npublic function camelCase(): void {}\n}\n";
		foreach ( array( 'RAN/NewQualityProbe.php', 'tests/Quality/NewQualityProbe.php' ) as $path ) {
			$result = $this->inspect( $source, $path, '' );
			self::assertSame( 1, count( array_filter( $result['sources'], static fn( string $actual ): bool => $diagnostic === $actual ) ), 'The canonical profile must reject the neighboring owned method without overriding sniff selection.' );
		}
		$xml         = $this->read_file( $this->repo_path( '.phpcs.xml' ) );
		$fixture_xml = str_replace( '<rule ref="RANOwnedMethods"/>', '', $xml );
		self::assertNotSame( $xml, $fixture_xml, 'The negative control must remove the actual owned-method rule.' );
		self::assertNotContains( $diagnostic, $this->inspect_with_ruleset( 'ran-owned-methods', $fixture_xml, $source, 'RAN/NewQualityProbe.php' )['sources'], 'Deleting the rule must demonstrate a real inherited-method bypass that the canonical probe prevents.' );
	}

	public function test_local_xml_selectors_and_exit_configuration_cannot_weaken_checks(): void {
		$xml = $this->read_file( $this->repo_path( '.phpcs.xml' ) );
		self::assertFalse( $this->has_unreviewed_xml_selection( $xml ) );
		$source     = '<?php json_encode( array() );';
		$diagnostic = 'WordPress.WP.AlternativeFunctions.json_encode_json_encode';
		self::assertContains( $diagnostic, $this->inspect( $source, 'RAN/FutureSelection.php', '' )['sources'] );
		foreach ( array(
			array( str_replace( '</ruleset>', '<rule ref="' . $diagnostic . '"><include-pattern>*/existing-only.php</include-pattern></rule></ruleset>', $xml ), false ),
			array( str_replace( '<rule ref="RANWordPressPlugin"/>', '<rule ref="RANWordPressPlugin" phpcbf-only="true"/>', $xml ), false ),
			array( str_replace( '<rule ref="RANWordPressPlugin"/>', '<rule ref="RANWordPressPlugin" phpcs-only="false"/>', $xml ), false ),
			array( str_replace( '</ruleset>', '<config name="ignore_errors_on_exit" value="1"/><config name="ignore_warnings_on_exit" value="1"/></ruleset>', $xml ), true ),
		) as list( $mutation, $keeps_diagnostic_with_zero_exit ) ) {
			self::assertTrue( $this->has_unreviewed_xml_selection( $mutation ) );
			$result = $this->inspect_with_ruleset( 'ran-selector', $mutation, $source, 'RAN/FutureSelection.php' );
			if ( $keeps_diagnostic_with_zero_exit ) {
				self::assertContains( $diagnostic, $result['sources'] );
				self::assertSame( 0, $result['exit'], 'The rejected config hides diagnostic failure in the exit status.' );
			} else {
				self::assertNotContains( $diagnostic, $result['sources'], 'The rejected selector must hide the actual native JSON diagnostic.' );
			}
		}
	}

	public function test_root_exclusions_need_review_before_future_files_exist(): void {
		$xml = $this->read_file( $this->repo_path( '.phpcs.xml' ) );
		self::assertFalse( $this->has_unreviewed_xml_selection( $xml ) );
		foreach ( array(
			str_replace( '</ruleset>', '<exclude-pattern>*/not-yet-created/*</exclude-pattern></ruleset>', $xml ),
			str_replace( '<exclude-pattern>/vendor/</exclude-pattern>', '', $xml ),
			str_replace( '<exclude-pattern>/vendor/</exclude-pattern>', '<exclude-pattern>/vendor/</exclude-pattern><exclude-pattern>/vendor/</exclude-pattern>', $xml ),
			str_replace( '<exclude-pattern>/vendor/', '<exclude-pattern type="relative">/vendor/', $xml ),
			str_replace( '<exclude-pattern>/vendor/', '<exclude-pattern>*/vendor/', $xml ),
			str_replace( '<exclude-pattern>/views/generated/', '<exclude-pattern type="relative">/views/generated/', $xml ),
		) as $mutation ) {
			self::assertNotSame( $xml, $mutation );
			self::assertTrue( $this->has_unreviewed_xml_selection( $mutation ) );
		}
	}

	public function test_generated_binding_suffix_collision_requires_explicit_review(): void {
		$diagnostic     = self::PREFIX_ALL_GLOBALS . '.NonPrefixedVariableFound';
		$allowed_roots  = array(
			'views/generated/ran-admin-shell.php',
			'views/generated/ran-admin-shell-footer.php',
		);
		$candidate_list = array(
			'views/generated/ran-admin-shell.php',
			'new-root/views/generated/ran-admin-shell.php',
			'views/generated/RAN-ADMIN-SHELL.php',
			'RAN/views/generated/ran-admin-shell.php',
			'views/generated/ran-admin-shell-footer.php',
			'new-root/views/generated/ran-admin-shell-footer.php',
			'views/generated/RAN-ADMIN-SHELL-FOOTER.php',
			'RAN/views/generated/ran-admin-shell-footer.php',
		);
		foreach ( $candidate_list as $path ) {
			self::assertNotContains( $diagnostic, $this->inspect( '<?php $unrelated = 1;', $path, '' )['sources'], 'Locked PHPCS rule patterns match absolute suffixes and ignore relative mode.' );
			self::assertSame( ! in_array( $path, $allowed_roots, true ), $this->has_generated_binding_collision( $path ) );
		}
		self::assertContains( $diagnostic, $this->inspect( '<?php $unrelated = 1;', 'views/generated/ran-admin-shell.php-extra.php', '' )['sources'] );
		self::assertContains( $diagnostic, $this->inspect( '<?php $unrelated = 1;', 'views/generated/ran-admin-shell-footer.php-extra.php', '' )['sources'] );
		self::assertSame( array(), $this->inspect( '<?php $binding = true;', 'RAN/views/generated/ran-admin-shell.php', self::PREFIX_ALL_GLOBALS )['sources'], 'The collision guard must detect this real rule-pattern exemption.' );
		self::assertSame( array(), $this->inspect( '<?php $binding = true;', 'RAN/views/generated/ran-admin-shell-footer.php', self::PREFIX_ALL_GLOBALS )['sources'], 'The collision guard must detect this real rule-pattern exemption.' );
	}

	public function test_below_threshold_severity_hides_real_diagnostics_but_fails_the_guard(): void {
		$xml = $this->read_file( $this->repo_path( '.phpcs.xml' ) );
		self::assertFalse( $this->has_disabled_severity( $xml ), 'Local severity overrides must meet the default minimum diagnostic severity of five.' );
		foreach ( array( 0, 1, 4 ) as $level ) {
			$fixture_xml = str_replace( '</ruleset>', '<rule ref="WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase"><severity>' . $level . '</severity></rule></ruleset>', $xml );
			self::assertTrue( $this->has_disabled_severity( $fixture_xml ) );
			$result = $this->inspect_with_ruleset( 'ran-severity', $fixture_xml, '<?php function ran_booster_probe( $camelCase ) { return $camelCase; }', 'RAN/NewQualityProbe.php', 'WordPress.NamingConventions.ValidVariableName' );
			self::assertSame( array(), $result['sources'], 'The rejected configuration must demonstrate a real checker bypass.' );
			self::assertSame( 0, $result['exit'] );
		}
		foreach ( array( '00', '-1', 'invalid' ) as $severity ) {
			self::assertTrue( $this->has_disabled_severity( '<ruleset><rule ref="WordPress"><severity>' . $severity . '</severity></rule></ruleset>' ) );
		}
		self::assertFalse( $this->has_disabled_severity( '<ruleset><rule ref="WordPress"><severity>5</severity></rule></ruleset>' ) );
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function provide_reserved_parameter_contracts(): array {
		return array(
			'theme_object'          => array( 'RAN/Theme.php', '$wp_theme', '$object', 'objectFound' ),
			'plugin_array'          => array( 'RAN/Plugin.php', '$plugin_data', '$array', 'arrayFound' ),
			'managed_repository'    => array( 'RAN/ManagedRepository.php', '$is_private', '$private', 'privateFound' ),
			'repository_descriptor' => array( 'RAN/RepositoryProvider/RepositoryDescriptor.php', '$is_private', '$private', 'privateFound' ),
			'repository_reference'  => array( 'RAN/RepositoryProvider/RepositoryReference.php', '$is_private', '$private', 'privateFound' ),
		);
	}

	#[DataProvider( 'provide_reserved_parameter_contracts' )]
	public function test_owned_factories_and_dtos_enforce_reserved_parameter_names( string $path, string $parameter, string $reserved, string $code ): void {
		$sniff  = 'Universal.NamingConventions.NoReservedKeywordParameterNames';
		$source = $this->read_file( $this->repo_path( $path ) );
		self::assertStringContainsString( $parameter, $source );
		$accepted = $this->inspect( $source, $path, $sniff );
		self::assertSame( 0, $accepted['exit'], $path );
		self::assertSame( array(), $accepted['sources'], $path );
		$regressed = $this->inspect( str_replace( $parameter, $reserved, $source ), $path, $sniff );
		self::assertNotSame( 0, $regressed['exit'], $path );
		self::assertSame( array( $sniff . '.' . $code ), $regressed['sources'], $path );
	}

	/** @return array<string, array{string, string, string, bool, list<string>, bool, list<int>|null}> */
	public static function provide_inline_probe_cases(): array {
		return array(
			'inherited_unused_private_param'  => array( '<?php class Probe extends ParentProbe { private function owned_helper( $unused ) { return true; } }', 'RAN/NewQualityProbe.php', self::DEFAULT_SNIFFS, false, array( 'Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass' ), false, null ),
			'reserved_parameter_name'         => array( '<?php function ran_booster_probe( $default ) { return $default; }', 'RAN/NewQualityProbe.php', self::DEFAULT_SNIFFS, false, array( 'Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound' ), false, null ),
			'signature_exception_scoped'      => array( "<?php\n// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required external callback signature.\nfunction ran_booster_callback( \$unused ) { return true; }\nfunction ran_booster_helper( \$unused ) { return true; }\n", 'RAN/NewQualityProbe.php', self::DEFAULT_SNIFFS, false, array( 'Generic.CodeAnalysis.UnusedFunctionParameter.Found' ), true, array( 4 ) ),
			'compliant_new_file'              => array( '<?php function ran_booster_probe( $value ) { return 1 === $value; }', 'RAN/NewQualityProbe.php', self::DEFAULT_SNIFFS, true, array(), true, null ),
			'view_binding_exact_diagnostic'   => array( "<?php\n// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Caller-owned include bindings.\n\$binding = true;\nfunction unprefixed_helper() {}", 'views/new-probe.php', self::PREFIX_ALL_GLOBALS, false, array( self::PREFIX_ALL_GLOBALS . '.NonPrefixedFunctionFound' ), true, null ),
			'wordpress_double_fixture_scoped' => array( "<?php\n// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress-owned fixture identity.\nfunction wp_example() {}\nfunction owned_helper() {}\n", 'tests/fixtures/new-double.php', self::PREFIX_ALL_GLOBALS, false, array( self::PREFIX_ALL_GLOBALS . '.NonPrefixedFunctionFound' ), true, array( 4 ) ),
		);
	}

	/**
	 * @param list<string>   $expected_sources
	 * @param list<int>|null $expected_lines
	 */
	#[DataProvider( 'provide_inline_probe_cases' )]
	public function test_inline_diagnostic_probes( string $source, string $path, string $sniffs, bool $expect_zero_exit, array $expected_sources, bool $exact_sources, ?array $expected_lines ): void {
		$result = $this->inspect( $source, $path, $sniffs );
		self::assertSame( $expect_zero_exit, 0 === $result['exit'] );
		if ( $exact_sources ) {
			self::assertSame( $expected_sources, $result['sources'] );
		} else {
			foreach ( $expected_sources as $diagnostic ) {
				self::assertContains( $diagnostic, $result['sources'] );
			}
		}
		if ( null !== $expected_lines ) {
			self::assertSame( $expected_lines, $result['lines'] );
		}
	}

	public function test_local_variable_paths_do_not_exempt_new_declarations_or_hooks(): void {
		$sniff   = self::PREFIX_ALL_GLOBALS;
		$payload = 'function unprefixed_helper() {} class UnprefixedType {} const UNPREFIXED_VALUE = 1; do_action( "unprefixed_hook" );';
		foreach ( array( 'views/new-probe.php', 'views/nested/new-probe.php', 'RAN/views/new-probe.php', 'tests/new-probe.php', 'tests/fixtures/nested/new-probe.php', 'RAN/tests/new-probe.php' ) as $path ) {
			$variable = str_contains( $path, 'views/' ) ? '$view_binding' : '$fixture_state';
			$result   = $this->inspect( '<?php ' . $variable . ' = true; ' . $payload, $path, $sniff );
			foreach ( array( 'NonPrefixedFunctionFound', 'NonPrefixedClassFound', 'NonPrefixedConstantFound', 'NonPrefixedHooknameFound', 'NonPrefixedVariableFound' ) as $code ) {
				self::assertContains( $sniff . '.' . $code, $result['sources'], $path );
			}
		}
		self::assertContains( $sniff . '.NonPrefixedVariableFound', $this->inspect( '<?php $view_binding = true;', 'RAN/NewProbe.php', $sniff )['sources'] );
	}

	public function test_namespace_exceptions_do_not_disable_unrelated_namespaces(): void {
		$sniff = self::PREFIX_ALL_GLOBALS;
		foreach ( array( 'RAN/NewProbe.php', 'tests/fixtures/NewProbe.php' ) as $path ) {
			self::assertContains( $sniff . '.NonPrefixedNamespaceFound', $this->inspect( '<?php namespace Unrelated;', $path, $sniff )['sources'] );
			self::assertSame( array(), $this->inspect( '<?php namespace RAN\\Quality;', $path, $sniff )['sources'] );
		}
		$source = "<?php\nnamespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Established namespace identity.\nnamespace Unrelated;\n";
		$result = $this->inspect( $source, 'tests/fixtures/NewProbe.php', $sniff );
		self::assertSame( array( $sniff . '.NonPrefixedNamespaceFound' ), $result['sources'] );
		self::assertSame( array( 3 ), $result['lines'] );
	}

	/** @return list<string> */
	private function tracked_php_files( string $root ): array {
		$output = $this->git_output( $root, array( 'ls-files', '-z' ) );
		$paths  = array_map( static fn( string $path ): string => $root . '/' . $path, array_filter( explode( "\0", $output ), static fn( string $path ): bool => '' !== $path ) );
		$paths  = array_values(
			array_filter(
				$paths,
				function ( string $path ): bool {
					$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
					$header    = $this->read_file( $path );
					// Only actual data and declared shell fixtures retain embedded PHP examples.
					$json_data = 'json' === $extension && null !== json_decode( $header );
					$shell     = 'sh' === $extension && 1 === preg_match( '~\A#!(?:/usr/bin/env[ \t]+bash|/bin/bash)(?:[ \t][^\r\n]*)?\r?\n~', $header );
					$template  = 'md' !== $extension && ! $json_data && ! $shell;
					// Strip only a genuine leading XML declaration; later processing instructions remain visible.
					$header = preg_replace( self::XML_DECLARATION_PATTERN, '', $header ) ?? $header;
					return in_array( $extension, array( 'php', 'phtml' ), true ) || 1 === preg_match( $template ? '/<\?/' : '/\A(?:\xEF\xBB\xBF)?(?:#![^\r\n]*\R)?\s*<\?/', $header );
				}
			)
		);
		sort( $paths );
		return $paths;
	}

	/**
	 * @param list<string> $arguments
	 * @return list<string>
	 */
	private function selected_php_files( array $arguments = array() ): array {
		$root = $this->repo_path();
		require_once $root . '/vendor/squizlabs/php_codesniffer/autoload.php';
		$runner         = new Runner();
		$runner->config = new Config( array( '--standard=' . $root . '/.phpcs.xml', ...$arguments ) );
		$runner->init();
		$paths = array();
		foreach ( new FileList( $runner->config, $runner->ruleset ) as $path => $file ) {
			self::assertIsString( $path );
			$paths[] = $path;
		}
		sort( $paths );
		return $paths;
	}

	private function has_blanket_suppression( string $source, string $path = '' ): bool {
		foreach ( token_get_all( $source ) as $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			if ( 1 === preg_match( '/@codingStandards(?:Ignore(?:Start|File|Line)|ChangeSetting)|phpcs:(?:set\b|ignoreFile|(?:disable|ignore)(?:\s*(?:--[^\r\n]*)?\s*(?:\*\/)?\s*$))/im', $token[1] ) ) {
				return true;
			}
			if ( ! preg_match_all( '/phpcs:(disable|ignore)\b([^\r\n]*)/i', $token[1], $matches ) ) {
				continue;
			}
			foreach ( $matches[2] as $index => $directive ) {
				if ( ! preg_match( '/--\s+\S/', $directive ) ) {
					return true;
				}
				if ( 'disable' === strtolower( $matches[1][ $index ] ) ) {
					$template_binding = preg_match( '~(?:^|/)views/(?!generated/).*\.php$~', str_replace( '\\', '/', $path ) )
						&& preg_match( '/^\s*WordPress\.NamingConventions\.PrefixAllGlobals\.NonPrefixedVariableFound\s+--\s+\S/i', $directive );
					if ( ! $template_binding ) {
						return true;
					}
				}
				foreach ( explode( ',', explode( '--', $directive, 2 )[0] ) as $selector ) {
					if ( count( explode( '.', trim( $selector, " \t*/" ) ) ) < 4 ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	private function has_unreviewed_xml_selection( string $source ): bool {
		$xpath = $this->xpath( $source );
		if ( array() !== $this->query_elements( $xpath, '//rule/include-pattern | //*[@phpcs-only or @phpcbf-only]' ) ) {
			return true;
		}
		foreach ( $this->query_elements( $xpath, '//exclude-pattern' ) as $exclusion ) {
			if ( $exclusion->hasAttributes() ) {
				return true;
			}
		}
		$root_exclusions = array_map( fn( DOMElement $exclusion ): string => $this->node_text( $exclusion ), $this->query_elements( $xpath, '/ruleset/exclude-pattern' ) );
		sort( $root_exclusions );
		if ( array( '/.phpcs-cache', '/.phpunit.cache/', '/.plugin-check/', '/coverage/', '/node_modules/', '/ran-booster-workbench/', '/vendor/' ) !== $root_exclusions ) {
			return true;
		}
		return array( 'minimum_wp_version:7.0', 'testVersion:8.3-' ) !== $this->sorted_name_value_pairs( $xpath, '//config' );
	}

	private function has_generated_binding_collision( string $path ): bool {
		if ( in_array( $path, array( 'views/generated/ran-admin-shell.php', 'views/generated/ran-admin-shell-footer.php' ), true ) ) {
			return false;
		}
		return 1 === preg_match( '~(?:^|/)views/generated/ran-admin-shell(?:-footer)?\\.php$~i', $path );
	}

	private function has_unreviewed_arguments( string $xml ): bool {
		return array( ':sp', 'basepath:.', 'colors:', 'extensions:php', 'parallel:4' ) !== $this->sorted_name_value_pairs( $this->xpath( $xml ), '//arg' );
	}

	private function has_disabled_severity( string $xml ): bool {
		foreach ( $this->query_elements( $xml, '//rule/severity' ) as $severity ) {
			$text = $this->node_text( $severity );
			if ( ! preg_match( '/^[1-9][0-9]*$/D', trim( $text ) ) || 5 > (int) $text ) {
				return true;
			}
		}
		return false;
	}

	/** @return array{exit: int, sources: list<string>, lines: list<int>} */
	private function inspect_with_ruleset( string $prefix, string $xml, string $source, string $path, string $sniffs = '' ): array {
		$ruleset_path       = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 12 ) ) . '.xml';
		$this->temp_paths[] = $ruleset_path;
		$this->write_file( $ruleset_path, $xml );
		return $this->inspect( $source, $path, $sniffs, $ruleset_path );
	}

	/** @return array{exit: int, sources: list<string>, lines: list<int>} */
	private function inspect( string $source, string $path, string $sniffs = self::DEFAULT_SNIFFS, ?string $standard = null ): array {
		$root                          = $this->repo_path();
		list( $exit, $output, $error ) = $this->run_process(
			array(
				PHP_BINARY,
				$root . '/vendor/bin/phpcs',
				'--standard=' . ( $standard ?? $root . '/.phpcs.xml' ),
				...( '' === $sniffs ? array() : array( '--sniffs=' . $sniffs ) ),
				'--report=json',
				'--no-colors',
				'--parallel=1',
				'--stdin-path=' . $root . '/' . $path,
				'-q',
				'-',
			),
			$root,
			$source
		);
		self::assertSame( '', $error );
		$report = $this->decode_json_array( $output );
		self::assertIsArray( $report['files'] ?? null );
		$sources = array();
		$lines   = array();
		foreach ( $report['files'] as $file ) {
			self::assertIsArray( $file );
			self::assertIsArray( $file['messages'] ?? null );
			foreach ( $file['messages'] as $message ) {
				self::assertIsArray( $message );
				self::assertIsString( $message['source'] ?? null );
				self::assertIsInt( $message['line'] ?? null );
				$sources[] = $message['source'];
				$lines[]   = $message['line'];
			}
		}
		return array(
			'exit'    => $exit,
			'sources' => $sources,
			'lines'   => $lines,
		);
	}

	/** @param list<string> $arguments */
	private function git_output( string $root, array $arguments ): string {
		list( $status, $output, $error ) = $this->run_process( array( 'git', '-C', $root, ...$arguments ) );
		self::assertSame( 0, $status, $error );
		return $output;
	}

	/**
	 * @param list<string> $command
	 * @return array{int, string, string}
	 */
	private function run_process( array $command, ?string $cwd = null, ?string $stdin = null ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Run only locked local CLI tools (git or phpcs) without invoking a shell.
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$cwd
		);
		self::assertIsResource( $process );
		if ( null !== $stdin ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Feed only an in-memory fixture to the locked CLI checker.
			self::assertSame( strlen( $stdin ), fwrite( $pipes[0], $stdin ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only the test-owned subprocess stdin pipe.
		self::assertTrue( fclose( $pipes[0] ) );
		$output = stream_get_contents( $pipes[1] );
		$error  = stream_get_contents( $pipes[2] );
		foreach ( array( $pipes[1], $pipes[2] ) as $pipe ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only the test-owned subprocess output pipes.
			self::assertTrue( fclose( $pipe ) );
		}
		$exit = proc_close( $process );
		self::assertIsString( $output );
		self::assertIsString( $error );
		return array( $exit, $output, $error );
	}

	private function xpath( string $xml ): DOMXPath {
		$document = new DOMDocument();
		self::assertTrue( $document->loadXML( $xml, LIBXML_NONET ) );
		return new DOMXPath( $document );
	}

	/** @return list<DOMElement> */
	private function query_elements( DOMXPath|string $source, string $expression ): array {
		$nodes = ( $source instanceof DOMXPath ? $source : $this->xpath( $source ) )->query( $expression );
		self::assertNotFalse( $nodes );
		$elements = array();
		foreach ( $nodes as $node ) {
			self::assertInstanceOf( DOMElement::class, $node );
			$elements[] = $node;
		}
		return $elements;
	}

	/** @return list<string> */
	private function sorted_name_value_pairs( DOMXPath $xpath, string $expression ): array {
		$pairs = array_map( static fn( DOMElement $element ): string => $element->getAttribute( 'name' ) . ':' . $element->getAttribute( 'value' ), $this->query_elements( $xpath, $expression ) );
		sort( $pairs );
		return $pairs;
	}

	private function node_text( DOMElement $element ): string {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes the native textContent property.
		return $element->textContent;
	}

	/** @return array<int|string, mixed> */
	private function decode_json_array( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/** @return array{string, string} */
	private function create_temp_git_dir( string $prefix ): array {
		$root               = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex( random_bytes( 8 ) );
		$directory          = $root . '/new-tooling';
		$this->temp_paths[] = $root;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only isolated test-owned Git fixture directories.
		self::assertTrue( mkdir( $directory, 0700, true ), 'Failed to create fixture directory: ' . $directory );
		$this->git_output( $root, array( 'init', '--quiet' ) );
		return array( $root, $directory );
	}

	private function read_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local owned source or configuration without executing fixtures.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents, 'Failed to read file: ' . $path );
		return $contents;
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write inert fixtures inside test-owned temporary paths.
		self::assertSame( strlen( $contents ), file_put_contents( $path, $contents ), 'Failed to write fixture file: ' . $path );
	}

	private function remove_file( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only test-owned fixture files or symlinks.
		self::assertTrue( unlink( $path ), 'Failed to remove fixture file: ' . $path );
	}

	private function remove_tree( string $directory ): void {
		$dirs = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $entry ) {
			if ( $entry instanceof SplFileInfo && $entry->isDir() && ! $entry->isLink() ) {
				$dirs[] = $entry->getPathname();
			} elseif ( $entry instanceof SplFileInfo ) {
				$this->remove_file( $entry->getPathname() );
			}
		}
		$dirs[] = $directory;
		foreach ( $dirs as $dir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only empty test-owned fixture directories.
			self::assertTrue( rmdir( $dir ), 'Failed to remove fixture directory: ' . $dir );
		}
	}

	private function repo_path( string $relative = '' ): string {
		return dirname( __DIR__, 2 ) . ( '' === $relative ? '' : '/' . $relative );
	}
}
