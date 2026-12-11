<?php

declare(strict_types=1);

namespace RAN\Tests\Quality;

use PHPUnit\Framework\TestCase;

/**
 * Frozen baseline ratchets preventing new production reflection, reverse Admin
 * layer dependencies, and test reflection/source-scanner debt.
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
	 * legacy RAN\Admin\* references queued for removal.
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

	public function test_production_reflection_is_confined_to_frozen_allowlist(): void {
		$actual = $this->matching_php_files(
			array( 'RAN' ),
			fn ( string $source ): bool => $this->uses_reflection_or_closure_bind( $source )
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
			fn ( string $source ): bool => $this->references_admin_namespace( $source )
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
			fn ( string $source ): bool => $this->calls_new_instance_without_constructor( $source )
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
			fn ( string $source ): bool => $this->calls_file_get_contents( $source ),
			static fn ( string $relative ): bool => str_ends_with( $relative, 'Test.php' )
		);

		$this->assert_ratchet_matches(
			$actual,
			self::ADMIN_TEST_FILE_GET_CONTENTS_ALLOWLIST,
			'file_get_contents() calls in tests/Admin/*Test.php'
		);
	}

	/**
	 * @param list<string>                     $directories
	 * @param callable(string): bool           $matcher
	 * @param (callable(string): bool)|null    $path_filter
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
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local owned PHP source tokens for code-health ratchets.
				$source = file_get_contents( $file->getPathname() );
				self::assertIsString( $source, 'Unable to read ' . $relative );
				if ( $matcher( $source ) ) {
					$matches[] = $relative;
				}
			}
		}

		sort( $matches );
		return array_values( array_unique( $matches ) );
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

	private function uses_reflection_or_closure_bind( string $source ): bool {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );

		for ( $index = 0; $index < $count; ++$index ) {
			$token = $tokens[ $index ];
			if ( ! is_array( $token ) ) {
				continue;
			}

			$name = token_name( $token[0] );

			if ( in_array( $name, array( 'T_STRING', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED' ), true ) ) {
				$prev      = $this->previous_significant_token( $tokens, $index );
				$prev_name = is_array( $prev ) ? token_name( $prev[0] ) : null;
				if (
					1 === preg_match( '/^\\\\?Reflection[A-Za-z0-9_]*$/i', $token[1] )
					&& ! in_array( $prev_name, array( 'T_OBJECT_OPERATOR', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_DOUBLE_COLON', 'T_FUNCTION', 'T_CONST', 'T_CLASS', 'T_INTERFACE', 'T_TRAIT', 'T_ENUM' ), true )
				) {
					return true;
				}
			}

			if ( 'T_DOUBLE_COLON' === $name ) {
				$prev = $this->previous_significant_token( $tokens, $index );
				$next = $this->next_significant_token( $tokens, $index );
				if (
					is_array( $prev )
					&& in_array( token_name( $prev[0] ), array( 'T_STRING', 'T_NAME_FULLY_QUALIFIED' ), true )
					&& 'closure' === strtolower( ltrim( $prev[1], '\\' ) )
					&& is_array( $next )
					&& 'T_STRING' === token_name( $next[0] )
					&& in_array( strtolower( $next[1] ), array( 'bind', 'bindto' ), true )
				) {
					return true;
				}
			}

			if ( in_array( $name, array( 'T_OBJECT_OPERATOR', 'T_NULLSAFE_OBJECT_OPERATOR' ), true ) ) {
				$next = $this->next_significant_token( $tokens, $index );
				if ( is_array( $next ) && 'T_STRING' === token_name( $next[0] ) && 'bindto' === strtolower( $next[1] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function references_admin_namespace( string $source ): bool {
		$tokens          = token_get_all( $source );
		$count           = count( $tokens );
		$in_ran_groupuse = false;

		for ( $index = 0; $index < $count; ++$index ) {
			$token = $tokens[ $index ];

			if ( $in_ran_groupuse ) {
				if ( '}' === $token || ';' === $token ) {
					$in_ran_groupuse = false;
					continue;
				}
				if ( is_array( $token ) && in_array( token_name( $token[0] ), array( 'T_STRING', 'T_NAME_QUALIFIED' ), true ) && 1 === preg_match( '/^Admin(?:\\\\|$)/i', $token[1] ) ) {
					return true;
				}
				continue;
			}

			if ( ! is_array( $token ) ) {
				continue;
			}

			$name = token_name( $token[0] );

			if ( in_array( $name, array( 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED' ), true ) && 1 === preg_match( '/^\\\\?RAN\\\\Admin(?:\\\\|$)/i', $token[1] ) ) {
				return true;
			}

			if ( 'T_USE' === $name ) {
				$prefix_index = $this->next_significant_index( $tokens, $index );
				if ( null !== $prefix_index && is_array( $tokens[ $prefix_index ] ) && in_array( token_name( $tokens[ $prefix_index ][0] ), array( 'T_STRING', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED' ), true ) && 'ran' === strtolower( trim( $tokens[ $prefix_index ][1], '\\' ) ) ) {
					$sep_index = $this->next_significant_index( $tokens, $prefix_index );
					if ( null !== $sep_index && is_array( $tokens[ $sep_index ] ) && 'T_NS_SEPARATOR' === token_name( $tokens[ $sep_index ][0] ) ) {
						$brace_index = $this->next_significant_index( $tokens, $sep_index );
						if ( null !== $brace_index && '{' === $tokens[ $brace_index ] ) {
							$in_ran_groupuse = true;
						}
					}
				}
			}
		}

		return false;
	}

	private function calls_new_instance_without_constructor( string $source ): bool {
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && 'T_STRING' === token_name( $token[0] ) && 'newinstancewithoutconstructor' === strtolower( $token[1] ) ) {
				return true;
			}
		}

		return false;
	}

	private function calls_file_get_contents( string $source ): bool {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );

		for ( $index = 0; $index < $count; ++$index ) {
			$token = $tokens[ $index ];
			if ( ! is_array( $token ) || ! in_array( token_name( $token[0] ), array( 'T_STRING', 'T_NAME_FULLY_QUALIFIED' ), true ) ) {
				continue;
			}
			if ( 'file_get_contents' !== strtolower( ltrim( $token[1], '\\' ) ) ) {
				continue;
			}
			$prev      = $this->previous_significant_token( $tokens, $index );
			$prev_name = is_array( $prev ) ? token_name( $prev[0] ) : null;
			$next      = $this->next_significant_token( $tokens, $index );
			if (
				'(' === $next
				&& ! in_array( $prev_name, array( 'T_FUNCTION', 'T_OBJECT_OPERATOR', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_DOUBLE_COLON' ), true )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 * @return array{0: int, 1: string, 2: int}|string|null
	 */
	private function previous_significant_token( array $tokens, int $index ): array|string|null {
		for ( $cursor = $index - 1; $cursor >= 0; --$cursor ) {
			if ( is_array( $tokens[ $cursor ] ) && in_array( $tokens[ $cursor ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $tokens[ $cursor ];
		}

		return null;
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 * @return array{0: int, 1: string, 2: int}|string|null
	 */
	private function next_significant_token( array $tokens, int $index ): array|string|null {
		$next_index = $this->next_significant_index( $tokens, $index );
		return null === $next_index ? null : $tokens[ $next_index ];
	}

	/**
	 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
	 */
	private function next_significant_index( array $tokens, int $index ): ?int {
		$count = count( $tokens );
		for ( $cursor = $index + 1; $cursor < $count; ++$cursor ) {
			if ( is_array( $tokens[ $cursor ] ) && in_array( $tokens[ $cursor ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return $cursor;
		}

		return null;
	}
}
