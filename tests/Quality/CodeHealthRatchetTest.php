<?php

declare(strict_types=1);

namespace RAN\Tests\Quality;

use PHPUnit\Framework\TestCase;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Frozen baseline ratchets preventing new production reflection, reverse Admin
 * layer dependencies, and test reflection/source-scanner debt.
 *
 * Uses nikic/php-parser with NameResolver to resolve real PHP class, namespace,
 * group-use, and function aliases; dynamic class/callable string dispatch is
 * intentionally outside static allowlist scope.
 */
final class CodeHealthRatchetTest extends TestCase {
	/**
	 * Tracked production files under RAN/ currently permitted to use Reflection*
	 * or Closure::bind. Prune entries immediately once removed (e.g. #1207).
	 */
	private const PRODUCTION_REFLECTION_ALLOWLIST = array(
		'RAN/Admin/GitHubVisibility.php',
		'RAN/Internal/CoreContainer.php',
		'RAN/RepositoryProvider/ProviderRegistry.php',
		'RAN/Storage/Database.php',
		'RAN/Troubleshooting/InstallationFacts.php',
		'RAN/Troubleshooting/SupportReport.php',
	);

	/**
	 * Tracked files under RAN/Deployment/, RAN/AddOn/, and RAN/Storage/ with
	 * legacy RAN\Admin\* references (5 direct imports + 2 inline references).
	 */
	private const REVERSE_ADMIN_IMPORT_ALLOWLIST = array(
		'RAN/AddOn/Portability/NativePortabilityFacade.php',
		'RAN/AddOn/ReleaseTracking/NativeProspectiveReleaseFacade.php',
		'RAN/AddOn/ReleaseTracking/NativeReleaseTrackingFacade.php',
		'RAN/Deployment/DeploymentCoordinator.php',
		'RAN/Deployment/DeploymentRequest.php',
		'RAN/Storage/AbstractPackageRepository.php',
		'RAN/Storage/Database.php',
	);

	/**
	 * Frozen baseline of test files calling newInstanceWithoutConstructor().
	 * Prune entries as #1047 replaces constructor bypasses.
	 */
	private const TEST_CONSTRUCTOR_BYPASS_ALLOWLIST = array(
		'tests/AddOn/NativePortabilityFacadeTest.php',
		'tests/AddOn/NativeProspectiveReleaseFacadeTest.php',
		'tests/Admin/AdminIndexViewTest.php',
		'tests/Admin/CredentialEditorFallbackTest.php',
		'tests/Admin/CredentialProfileInteractionDispatcherTest.php',
		'tests/Admin/DashboardBranchCheckCacheTest.php',
		'tests/Admin/DashboardIndexRoutingTest.php',
		'tests/Admin/EncodedPackageIdentifierTest.php',
		'tests/Admin/ExtensionInstallerArchiveTest.php',
		'tests/Admin/InstallSubfolderValidationTest.php',
		'tests/Admin/InstallUpdateCheckTest.php',
		'tests/Admin/ManagementHistoryDetailsTest.php',
		'tests/Admin/NoJsConfirmActionTest.php',
		'tests/Admin/PackageAdminControllerBranchToolsTest.php',
		'tests/Admin/PackageAdminControllerDispatcherTest.php',
		'tests/Admin/PackageBranchChangeSaveTest.php',
		'tests/Admin/PackageBranchCheckFailureTest.php',
		'tests/Admin/PackageConnectControllerTest.php',
		'tests/Admin/PackageEditSnapshotUnslashTest.php',
		'tests/Admin/PackageStatusProjectionTest.php',
		'tests/Admin/PortabilityControllerTest.php',
		'tests/Admin/ProviderConnectionsReadinessTest.php',
		'tests/Admin/ProviderFileModsUnavailableViewTest.php',
		'tests/Admin/ProviderTrustNoticeTest.php',
		'tests/Admin/RepositoryDetailRendererTest.php',
		'tests/Admin/SettingsPageTest.php',
		'tests/Admin/ThemeScreensParityTest.php',
		'tests/Admin/TroubleshootingViewTest.php',
		'tests/Admin/UpdaterLockOwnerNoticeTest.php',
		'tests/Deployment/AdmittedBranchHostAdapterCapacityTest.php',
		'tests/Deployment/AdmittedBranchPathsTest.php',
		'tests/Deployment/CaseSensitiveFolderInstallAndLinkTest.php',
		'tests/Deployment/InstalledPackageSlugRoutesTest.php',
		'tests/Deployment/PostDeployRollbackGuardTest.php',
		'tests/Deployment/UnmatchedPushTest.php',
		'tests/Logging/DashboardNoticeLoggingTest.php',
		'tests/Logging/GitHubDiagnosticsLoggingTest.php',
		'tests/PackageMagicReadTest.php',
		'tests/PackageOperationServiceTest.php',
		'tests/PackageRemovalServiceTest.php',
		'tests/PackageSlugTest.php',
		'tests/Portability/EncryptedStoreBlueprintIntegrationTest.php',
		'tests/Portability/PortabilityApplicationServiceTest.php',
		'tests/Portability/PublicLookupApplyTest.php',
		'tests/RepositoryProvider/ExternalFixturePluginTest.php',
		'tests/RepositoryProvider/ProviderContractsTest.php',
		'tests/Runtime/UnsupportedMultisiteMutationBoundaryTest.php',
		'tests/Secrets/SecretsStorageProvisionerTest.php',
		'tests/Troubleshooting/LocalTroubleshootingPolicyTest.php',
		'tests/Troubleshooting/ManualActionSupportReportTest.php',
		'tests/WordPress/ManagedReleaseRuntimeTest.php',
		'tests/WordPress/ManagedReleaseTargetRegistrarContextTest.php',
		'tests/WordPress/ManagedReleaseThemeRootTest.php',
	);

	/**
	 * Frozen baseline of tests/Admin/ test files calling file_get_contents()
	 * (includes legacy UI/CSS source-scanning tests queued for #1047 plus five
	 * disposable sidecar/ZIP fixture readers).
	 */
	private const ADMIN_TEST_FILE_GET_CONTENTS_ALLOWLIST = array(
		'tests/Admin/AdminAssetContractTest.php',
		'tests/Admin/CredentialExpiryReminderTest.php',
		'tests/Admin/CredentialMaterialTagTest.php',
		'tests/Admin/CredentialProfileInteractionDispatcherTest.php',
		'tests/Admin/DocumentationViewTest.php',
		'tests/Admin/ExtensionInstallerTest.php',
		'tests/Admin/ExtensionsPageTest.php',
		'tests/Admin/ExternalLinkMarkerTest.php',
		'tests/Admin/Feedback/FeedbackFlashTest.php',
		'tests/Admin/InstallSubfolderValidationTest.php',
		'tests/Admin/Interaction/CoreAdminInteractionFacadeTest.php',
		'tests/Admin/InvalidFieldBorderContractTest.php',
		'tests/Admin/ManagementHistoryDetailsTest.php',
		'tests/Admin/NonceFieldTest.php',
		'tests/Admin/OnboardingViewTest.php',
		'tests/Admin/PackageBusyLabelContractTest.php',
		'tests/Admin/PackageControlContractTest.php',
		'tests/Admin/PackageIndexNoticePlacementTest.php',
		'tests/Admin/PopoverTest.php',
		'tests/Admin/PortabilityControllerTest.php',
		'tests/Admin/PortabilityMigrationHooksTest.php',
		'tests/Admin/ReleaseManagement/ReleaseManagementControlsTest.php',
		'tests/Admin/ReleaseManagement/ReleaseManagementProspectiveAdministrationTest.php',
		'tests/Admin/ReleaseManagement/TagReleaseWorkflowSnippetTest.php',
		'tests/Admin/RepeatPackageViewTest.php',
		'tests/Admin/SettingsPageTest.php',
		'tests/Admin/StatusToneVocabularyTest.php',
		'tests/Admin/TroubleshootingViewTest.php',
		'tests/Admin/WebhookManagement/WebhookManagementCurrentRuntimeBoundaryTest.php',
	);

	private ?Parser $parser = null;

	public function test_production_reflection_is_confined_to_frozen_allowlist(): void {
		$actual = $this->matching_php_files(
			array( 'RAN' ),
			fn ( array $nodes ): bool => $this->uses_reflection_or_closure_bind( $nodes )
		);

		$this->assert_ratchet_matches(
			$actual,
			self::PRODUCTION_REFLECTION_ALLOWLIST,
			'Production Reflection* / Closure::bind usage under RAN/'
		);
	}

	public function test_domain_addon_and_storage_layers_do_not_add_admin_dependencies(): void {
		$actual = $this->matching_php_files(
			array( 'RAN/Deployment', 'RAN/AddOn', 'RAN/Storage' ),
			fn ( array $nodes ): bool => $this->references_admin_namespace( $nodes )
		);

		$this->assert_ratchet_matches(
			$actual,
			self::REVERSE_ADMIN_IMPORT_ALLOWLIST,
			'Reverse RAN\\Admin\\* references in RAN/Deployment, RAN/AddOn, or RAN/Storage'
		);
	}

	public function test_new_instance_without_constructor_is_confined_to_frozen_allowlist(): void {
		$actual = $this->matching_php_files(
			array( 'tests' ),
			fn ( array $nodes ): bool => $this->calls_new_instance_without_constructor( $nodes )
		);

		$this->assert_ratchet_matches(
			$actual,
			self::TEST_CONSTRUCTOR_BYPASS_ALLOWLIST,
			'Test newInstanceWithoutConstructor() calls under tests/'
		);
	}

	public function test_admin_ui_source_scanning_is_confined_to_frozen_allowlist(): void {
		$actual = $this->matching_php_files(
			array( 'tests/Admin' ),
			fn ( array $nodes ): bool => $this->calls_file_get_contents( $nodes ),
			static fn ( string $relative ): bool => str_ends_with( $relative, 'Test.php' )
		);

		$this->assert_ratchet_matches(
			$actual,
			self::ADMIN_TEST_FILE_GET_CONTENTS_ALLOWLIST,
			'file_get_contents() calls in tests/Admin/*Test.php'
		);
	}

	public function test_name_resolution_detects_aliased_usages_without_alias_false_positives(): void {
		$aliased_closure = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse Closure as Callback;\nCallback::bind( static function (): void {}, null );\n",
			'aliased-closure-probe.php'
		);
		self::assertTrue( $this->uses_reflection_or_closure_bind( $aliased_closure ) );

		$aliased_reflection = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse ReflectionClass as Inspector;\n\$r = new Inspector( \\stdClass::class );\n",
			'aliased-reflection-probe.php'
		);
		self::assertTrue( $this->uses_reflection_or_closure_bind( $aliased_reflection ) );

		$aliased_admin = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse RAN as Root;\nRoot\\Admin\\Foo::bar();\n",
			'aliased-admin-probe.php'
		);
		self::assertTrue( $this->references_admin_namespace( $aliased_admin ) );

		$non_admin_alias = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Deployment;\nuse RAN\\{Storage\\Database as Admin};\n\$ref = Admin::class;\n",
			'non-admin-alias-probe.php'
		);
		self::assertFalse( $this->references_admin_namespace( $non_admin_alias ) );

		$aliased_file_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nuse function file_get_contents as read_file;\n\$css = read_file( '/tmp/probe.css' );\n",
			'aliased-file-read-probe.php'
		);
		self::assertTrue( $this->calls_file_get_contents( $aliased_file_read ) );

		$namespaced_file_read = $this->parse_resolved_ast(
			"<?php\nnamespace RAN\\Tests\\Admin;\nuse function RAN\\Tests\\Admin\\file_get_contents;\n\$css = file_get_contents( '/tmp/probe.css' );\n",
			'namespaced-file-read-probe.php'
		);
		self::assertFalse( $this->calls_file_get_contents( $namespaced_file_read ) );
	}

	/**
	 * @param list<string>                  $directories
	 * @param callable(array<Node>): bool   $matcher
	 * @param (callable(string): bool)|null $path_filter
	 * @return list<string>
	 */
	private function matching_php_files( array $directories, callable $matcher, ?callable $path_filter = null ): array {
		$root    = dirname( __DIR__, 2 );
		$matches = array();

		foreach ( $directories as $directory ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root . '/' . $directory, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( ! $file instanceof \SplFileInfo || ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
					continue;
				}
				$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
				if ( null !== $path_filter && ! $path_filter( $relative ) ) {
					continue;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local owned PHP source AST for code-health ratchets.
				$source = file_get_contents( $file->getPathname() );
				self::assertIsString( $source, 'Unable to read ' . $relative );
				$nodes = $this->parse_resolved_ast( $source, $relative );
				if ( $matcher( $nodes ) ) {
					$matches[] = $relative;
				}
			}
		}

		sort( $matches );
		return array_values( array_unique( $matches ) );
	}

	/**
	 * @return array<Node>
	 */
	private function parse_resolved_ast( string $source, string $label ): array {
		if ( null === $this->parser ) {
			$this->parser = ( new ParserFactory() )->createForNewestSupportedVersion();
		}

		$nodes = $this->parser->parse( $source );
		self::assertIsArray( $nodes, 'Unable to parse ' . $label );

		return ( new NodeTraverser( new NameResolver() ) )->traverse( $nodes );
	}

	/**
	 * @param list<string> $actual
	 * @param list<string> $allowlist
	 */
	private function assert_ratchet_matches( array $actual, array $allowlist, string $label ): void {
		$unexpected = array_values( array_diff( $actual, $allowlist ) );
		$stale      = array_values( array_diff( $allowlist, $actual ) );

		self::assertSame(
			array(),
			$unexpected,
			$label . ' must not expand into new files (see .agents/skills/code-review/references/booster-code-smells.md).'
		);
		self::assertSame(
			array(),
			$stale,
			$label . ' allowlist has stale entries that no longer match; prune them from CodeHealthRatchetTest.'
		);
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function uses_reflection_or_closure_bind( array $nodes ): bool {
		foreach ( $this->imported_targets( $nodes ) as $target ) {
			if ( 1 === preg_match( '/^Reflection[A-Za-z0-9_]*$/i', $target ) ) {
				return true;
			}
		}

		$finder = new NodeFinder();
		return null !== $finder->findFirst(
			$nodes,
			static function ( Node $node ): bool {
				if ( $node instanceof Node\Name\FullyQualified && 1 === preg_match( '/^Reflection[A-Za-z0-9_]*$/i', $node->toString() ) ) {
					return true;
				}
				if (
					$node instanceof Node\Expr\StaticCall
					&& $node->class instanceof Node\Name\FullyQualified
					&& 'closure' === strtolower( $node->class->toString() )
					&& $node->name instanceof Node\Identifier
					&& in_array( strtolower( $node->name->toString() ), array( 'bind', 'bindto' ), true )
				) {
					return true;
				}
				if (
					( $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall )
					&& $node->name instanceof Node\Identifier
					&& 'bindto' === strtolower( $node->name->toString() )
				) {
					return true;
				}
				return false;
			}
		);
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function references_admin_namespace( array $nodes ): bool {
		foreach ( $this->imported_targets( $nodes ) as $target ) {
			if ( 1 === preg_match( '/^RAN\\\\Admin(?:\\\\|$)/i', $target ) ) {
				return true;
			}
		}

		$finder = new NodeFinder();
		return null !== $finder->findFirst(
			$nodes,
			static fn ( Node $node ): bool => $node instanceof Node\Name\FullyQualified
				&& 1 === preg_match( '/^RAN\\\\Admin(?:\\\\|$)/i', $node->toString() )
		);
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function calls_new_instance_without_constructor( array $nodes ): bool {
		$finder = new NodeFinder();
		return null !== $finder->findFirst(
			$nodes,
			static fn ( Node $node ): bool => ( $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall )
				&& $node->name instanceof Node\Identifier
				&& 'newinstancewithoutconstructor' === strtolower( $node->name->toString() )
		);
	}

	/**
	 * @param array<Node> $nodes
	 */
	private function calls_file_get_contents( array $nodes ): bool {
		$finder = new NodeFinder();
		return null !== $finder->findFirst(
			$nodes,
			static fn ( Node $node ): bool => $node instanceof Node\Expr\FuncCall
				&& $node->name instanceof Node\Name
				&& 'file_get_contents' === strtolower( $node->name->toString() )
		);
	}

	/**
	 * Collects resolved import targets from use and group-use statements (ignoring aliases).
	 *
	 * @param array<Node> $nodes
	 * @return list<string>
	 */
	private function imported_targets( array $nodes ): array {
		$finder  = new NodeFinder();
		$targets = array();

		foreach ( $finder->findInstanceOf( $nodes, Node\Stmt\Use_::class ) as $use_stmt ) {
			foreach ( $use_stmt->uses as $use ) {
				$targets[] = ltrim( $use->name->toString(), '\\' );
			}
		}

		foreach ( $finder->findInstanceOf( $nodes, Node\Stmt\GroupUse::class ) as $group_use ) {
			$prefix = ltrim( $group_use->prefix->toString(), '\\' );
			foreach ( $group_use->uses as $use ) {
				$targets[] = $prefix . '\\' . ltrim( $use->name->toString(), '\\' );
			}
		}

		return $targets;
	}
}
