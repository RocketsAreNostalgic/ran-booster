<?php
/**
 * Contract tests for ProviderRepositoryRowsNormalizer projection, enrichment boundaries, and URL validation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionNormalizer.php';
require_once dirname( __DIR__, 2 ) . '/RAN/Admin/ProviderRepositoryRowsNormalizer.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use LogicException;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Webhook\WebhookStateStore;

/** Contracts for ProviderRepositoryRowsNormalizer row projection, filter isolation, escaping, and URL validation. */
final class ProviderRepositoryRowsNormalizerTest extends TestCase {

	use AssertsMarkupStrings;

	#[Before]
	protected function set_up(): void {
		$GLOBALS['ran_booster_documentation_test_filters']                 = array();
		$GLOBALS['ran_booster_repository_webhook_management_test_options'] = array();
		unset( $GLOBALS['ran_booster_package_view_multisite'] );
	}

	public function test_project_applies_bounded_provider_enrichment_before_normalization(): void {
		$this->add_rows_filter(
			static function ( array $rows, string $provider_code, array $projections, string $return_url ): array {
				self::assertSame( array( 'gh', 'https://example.test/repositories' ), array( $provider_code, $return_url ) );
				self::assertNotEmpty( $projections );
				$key                       = (string) array_key_first( $rows );
				$rows[ $key ]['details'][] = array(
					'key'      => 'gh:release-automation-example',
					'label'    => 'Release automation',
					'value'    => 'Ready to assess',
					'tone'     => 'ok',
					'category' => 'release_workflow',
				);
				$rows[ $key ]['actions']['gh:release-automation'] = array(
					'key'           => 'gh:release-automation',
					'label'         => 'Release automation',
					'type'          => 'link',
					'url'           => 'https://example.test/package-settings',
					'hidden'        => array(),
					'disabled'      => false,
					'external'      => false,
					'described_by'  => '',
					'screen_reader' => 'example/example.php',
				);

				return $rows;
			}
		);

		$result = $this->project_rows(
			array(
				self::repo_input(
					'example/example',
					'101',
					extra: array(
						'automatic_count'      => 0,
						'repository_url'       => 'https://github.com/example/example',
						'webhook_settings_url' => null,
					)
				),
			),
			array(
				'101' => array(
					'repository_id'         => '101',
					'eligible'              => true,
					'package_references'    => array( 'example/example.php' ),
					'deployment_policies'   => self::policies(),
					'reason_codes'          => array(),
					'local_secret_coverage' => 'repository',
				),
			)
		);
		$row    = array_values( $result['rows'] )[0];
		self::assertSame( array( 'Ready to assess', 'release_workflow', 'gh:release-automation' ), array( $row['details'][0]['value'], $row['details'][0]['category'], $row['actions']['gh:release-automation']['key'] ) );
	}

	public function test_project_isolates_core_and_webhook_rows_from_faulty_stripping_forging_or_invalid_filters(): void {
		// 1. Throwing extension preserves Core actions and verified webhook evidence.
		$this->seed_verified_webhook_state();
		$this->add_rows_filter( static fn (): array => throw new \RuntimeException( 'Extension unavailable.' ) );
		$thrown_row = $this->project_single_repository_page( $this->webhook_management_controls() )['repository_table_rows'][0];
		self::assertArrayHasKey( self::package_action_key( 'example/example.php' ), $thrown_row['actions'] );
		self::assertContains( 'Webhook verification', array_column( $thrown_row['details'], 'label' ) );
		self::assertContains( 'Signed delivery received', array_column( $thrown_row['details'], 'value' ) );

		// 2. Stripping extension cannot erase Core webhook evidence.
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$this->add_rows_filter(
			static function ( array $rows ): array {
				$rows['101']['details'] = array();
				return $rows;
			}
		);
		$detail = $this->project_single_repository_page( $this->webhook_management_controls() )['repository_table_rows'][0]['details'][0];
		self::assertSame( array( 'core:webhook-recorded-status', 'Signed delivery received' ), array( $detail['key'], $detail['value'] ) );

		// 3. Forged Core webhook detail key is rejected cleanly.
		$GLOBALS['ran_booster_documentation_test_filters']                 = array();
		$GLOBALS['ran_booster_repository_webhook_management_test_options'] = array();
		$this->add_rows_filter(
			static function ( array $rows ): array {
				$rows['101']['details'][] = array(
					'key'      => 'core:webhook-recorded-status',
					'label'    => 'Recorded hook status',
					'value'    => 'Configured at last check',
					'recorded' => true,
					'state'    => 'configured',
				);
				return $rows;
			}
		);
		$forged = $this->project_single_repository_page( null, true );
		self::assertSame( array(), $forged['repository_table_rows'][0]['details'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $forged );

		// 4. Non-array filter return falls back to Core rows.
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$this->add_rows_filter( static fn (): string => 'invalid enrichment' );
		$invalid = $this->project_single_repository_page();
		self::assertCount( 1, $invalid['repository_table_rows'] );
		self::assertSame( 'example/example', $invalid['repository_table_rows'][0]['repository'] );
		self::assertArrayHasKey( self::package_action_key( 'example/example.php' ), $invalid['repository_table_rows'][0]['actions'] );
	}

	public function test_review_only_rows_explain_identity_conflicts_missing_ids_and_omitted_summaries(): void {
		$conflicting = array(
			$this->summary( 'plugin', 'one/one.php', 'One', 'branch', 'main', '', 'automatic' ),
			$this->summary( 'theme', 'two', 'Two', 'release_asset', 'main', '', 'manual' ),
		);
		$rows        = array_values(
			$this->project_rows(
				array(
					self::repo_input(
						'owner/split',
						'404',
						'release_asset',
						array( 'two' ),
						extra: array(
							'historical'        => true,
							'identity_conflict' => true,
							'package_summaries' => array( $conflicting[1] ),
							'identity_packages' => $conflicting,
						)
					),
					self::repo_input(
						'owner/no-id',
						'',
						'release_asset',
						array( 'a.php', 'b.php' ),
						self::policies( 0, 2 ),
						array(
							'historical'                => true,
							'identity_packages'         => array( $conflicting[0], $conflicting[0] ),
							'identity_packages_omitted' => 3,
						)
					),
				)
			)['rows']
		);

		self::assertSame( 'These packages disagree about this repository\'s name or ID.', $rows[0]['consequence'] );
		self::assertSame( array( 'One', 'Two' ), array_column( $rows[0]['identity_packages'], 'display_name' ) );
		self::assertSame( 'No repository ID is saved for these packages. To record one, stop managing each one and connect it again.', $rows[1]['consequence'] );
		self::assertSame( 3, $rows[1]['identity_packages_omitted'] );
		foreach ( $rows as $row ) {
			self::assertSame( array( true, '', array() ), array( $row['historical'], $row['detail_url'], $row['actions'] ), $row['repository'] );
		}

		$omitted_rows = array_column(
			array_values(
				$this->project_rows(
					array(
						self::repo_input(
							'owner/split',
							'404',
							'release_asset',
							array( 'two' ),
							extra: array(
								'historical'        => true,
								'identity_conflict' => true,
								'package_summaries_omitted' => 21,
							)
						),
						self::repo_input(
							'owner/no-id',
							'',
							'branch',
							array( 'a.php' ),
							extra: array(
								'historical' => true,
								'package_summaries_omitted' => 4,
							)
						),
						self::repo_input( 'owner/fine', '505', 'branch', array( 'b.php' ), extra: array( 'package_summaries_omitted' => 1 ) ),
					)
				)['rows']
			),
			null,
			'repository'
		);

		self::assertSame( 'These packages disagree about this repository\'s name or ID.', $omitted_rows['owner/split']['consequence'] );
		self::assertSame( 21, $omitted_rows['owner/split']['package_summaries_omitted'] );
		self::assertSame( 'No repository ID is saved for this package. To record one, stop managing it and connect it again.', $omitted_rows['owner/no-id']['consequence'] );
		self::assertStringStartsWith( '1 package summary is not shown.', $omitted_rows['owner/fine']['consequence'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_release_webhook_cleanup_link_uses_repository_branch_management(): void {
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$row = $this->project_rows(
			array(
				self::repo_input(
					'example/example',
					'101',
					'release_asset',
					array( 'example/example.php', 'fixture-theme', "fixture-theme\n" ),
					extra: array(
						'automatic_count'  => 0,
						'repository_url'   => 'https://github.com/example/example',
						'retained_webhook' => array( 'local_secret_coverage' => 'repository' ),
					)
				),
			),
			array(),
			'101'
		)['selected'];

		self::assertIsArray( $row );
		self::assertSame( 'Releases', $row['management_label'] );
		$action   = $row['actions']['core:webhook-cleanup-review'];
		$settings = $row['actions'][ self::package_action_key( 'example/example.php' ) ];
		self::assert_contains_all( $action['url'], array( 'panel=repositories', 'repository=101' ) );
		self::assertStringNotContainsString( 'repository_view', $action['url'] );
		self::assertStringEndsWith( '#ran-booster-repository-webhook-heading', $action['url'] );
		$url_parts = wp_parse_url( $action['url'] );
		$fragment  = is_array( $url_parts ) && is_string( $url_parts['fragment'] ?? null ) ? $url_parts['fragment'] : '';
		self::assertSame( 'ran-booster-repository-webhook-heading', $fragment );

		ob_start();
		( new RepositoryDetailRenderer() )->render( $row, 'GitHub', 'https://example.test/activity', true, '', null );
		$detail_html = (string) ob_get_clean();
		self::assertStringContainsString( 'id="' . $fragment . '"', $detail_html );
		self::assertStringNotContainsString( 'Review webhook cleanup', $detail_html );
		self::assertSame( array( $row['consequence_id'], '' ), array( $action['described_by'], $row['consequence'] ) );
		self::assertStringStartsWith( 'https://example.test/wp-admin/network/admin.php?', $settings['url'] );
		self::assertSame( 'fixture-theme', $row['actions'][ self::package_action_key( 'fixture-theme' ) ]['screen_reader'] );
		self::assertArrayNotHasKey( self::package_action_key( "fixture-theme\n" ), $row['actions'] );
	}

	public function test_normalize_preserves_bundled_state_historical_rows_unknown_kind_and_confirm_messages(): void {
		$normalizer                        = new ProviderRepositoryRowsNormalizer();
		$base                              = $this->base_rows();
		$base['repo-42']['details'][]      = array(
			'label' => 'Add-on detail',
			'value' => 'Observed',
			'kind'  => array( 'unbounded' => str_repeat( 'x', 128 ) ),
		);
		$presented                         = $base;
		$presented['repo-42']['details'][] = array(
			'label' => 'Remote hook',
			'value' => 'Configured',
		);
		$presented['repo-42']['actions']['core:webhook-management']['url']      = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&repository=repo-42';
		$presented['repo-42']['actions']['core:webhook-management']['disabled'] = false;
		$presented['repo-42']['actions']['fixture:remove']                      = array(
			'label'           => 'Remove hook',
			'type'            => 'post',
			'url'             => 'https://example.test/wp-admin/admin-post.php',
			'confirm_message' => 'Remove this webhook from the repository?',
			'hidden'          => array(
				'action'   => 'fixture_remove',
				'_wpnonce' => 'nonce',
			),
		);
		$presented['fixture:historical:abc123']                                 = self::historical_row(
			array(
				'fixture:inspect' => array(
					'label' => 'Inspect',
					'type'  => 'link',
					'url'   => 'https://example.test/history/old-42',
				),
			)
		);

		$pass_one   = $normalizer->normalize( $base, $presented, 'gh', true );
		$pass_two   = $normalizer->normalize( $pass_one, $pass_one, 'gh', true );
		$pass_three = $normalizer->normalize( $pass_two, $pass_two, 'gh', false );

		self::assertFalse( $pass_one['repo-42']['actions']['core:webhook-management']['disabled'] );
		self::assertCount( 3, $pass_one['repo-42']['details'] );
		self::assertSame( array( 'unbounded' => str_repeat( 'x', 128 ) ), $pass_one['repo-42']['details'][1]['kind'] );
		self::assertTrue( $pass_one['fixture:historical:abc123']['historical'] );
		self::assertArrayNotHasKey( 'review_url', $pass_one['fixture:historical:abc123'] );
		self::assertSame( 'fixture:inspect', $pass_one['fixture:historical:abc123']['actions']['fixture:inspect']['key'] );
		foreach ( array(
			'pass one'   => $pass_one,
			'pass two'   => $pass_two,
			'pass three' => $pass_three,
		) as $label => $rows ) {
			self::assertSame( 'Remove this webhook from the repository?', $rows['repo-42']['actions']['fixture:remove']['confirm'], $label );
		}
	}

	/**
	 * @return iterable<string, array{
	 *     callable(array<string, array<string, mixed>>, self): array{array<string, array<string, mixed>>, array<string, array<string, mixed>>},
	 *     string
	 * }>
	 */
	public static function invalid_normalize_cases(): iterable {
		yield 'trailing newline historical row key' => array(
			static fn ( array $base ): array => array( $base, $base + array( "fixture:historical:abc123\n" => self::historical_row() ) ),
			'namespaced historical rows',
		);
		yield 'historical post action' => array(
			static fn ( array $base ): array => array(
				$base,
				$base + array(
					'fixture:historical:abc123' => array(
						'provider_code' => 'gh',
						'historical'    => true,
						'actions'       => array(
							'fixture:retry' => array(
								'label'  => 'Retry recorded hook',
								'type'   => 'post',
								'url'    => admin_url( 'admin-post.php' ),
								'hidden' => array(
									'action'   => 'fixture_retry_recorded_hook',
									'_wpnonce' => 'historical-nonce',
								),
							),
						),
					),
				),
			),
			'Historical rows may contain link actions only.',
		);
		yield 'missing core row' => array(
			static fn ( array $base ): array => array( $base, array() ),
			'preserve every Core repository row',
		);
		yield 'core field rewrite' => array(
			static function ( array $base ): array {
				$presented                          = $base;
				$presented['repo-42']['repository'] = 'attacker/rewrite';
				return array( $base, $presented );
			},
			'must not rewrite Core repository fields',
		);
		yield 'removed core integration detail' => array(
			static function ( array $base ): array {
				$base['repo-42']['details'][] = array(
					'key'      => 'core:release-workflow:example/example.php',
					'label'    => 'Release workflow',
					'value'    => 'Ready to assess',
					'tone'     => 'pending',
					'category' => 'release_workflow',
				);
				$presented                    = $base;
				array_pop( $presented['repo-42']['details'] );
				return array( $base, $presented );
			},
			'may append but not replace Core details',
		);
		yield 'core detail key on appended historical row' => array(
			static fn ( array $base ): array => array(
				$base,
				$base + array(
					'fixture:historical:abc123' => self::historical_row(
						array(),
						array(
							array(
								'key'   => 'core:webhook-observation',
								'label' => 'Forged',
								'value' => 'Forged',
							),
						)
					),
				),
			),
			'Provider filters may not append Core detail keys.',
		);
		yield 'wrong provider historical append' => array(
			static fn ( array $base ): array => array(
				$base,
				$base + array(
					'fixture:extra-row' => array(
						'provider_code' => 'bb',
						'historical'    => true,
						'actions'       => array(),
					),
				),
			),
			'namespaced historical rows',
		);
		yield 'unknown integration detail category' => array(
			static function ( array $base ): array {
				$presented                         = $base;
				$presented['repo-42']['details'][] = array(
					'key'      => 'provider:unknown',
					'label'    => 'Nicht klassifiziert',
					'value'    => 'Unknown',
					'category' => 'provider_specific',
				);
				return array( $base, $presented );
			},
			'detail categories are invalid',
		);
		yield 'immutable package summary rewrite' => array(
			static function ( array $base, self $test ): array {
				$base['repo-42']['package_summaries'] = array( $test->summary( 'plugin', 'example/example.php', 'Example', 'branch', 'main', '', 'manual' ) );
				$presented                            = $base;
				$presented['repo-42']['package_summaries'][0]['source'] = 'release_asset';
				return array( $base, $presented );
			},
			'must not rewrite Core repository fields',
		);
	}

	/**
	 * @param callable(array<string, array<string, mixed>>, self): array{array<string, array<string, mixed>>, array<string, array<string, mixed>>} $mutate
	 */
	#[DataProvider( 'invalid_normalize_cases' )]
	public function test_normalize_rejects_contract_violations( callable $mutate, string $expected_message ): void {
		[ $base, $presented ] = $mutate( $this->base_rows(), $this );

		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( $expected_message );

		( new ProviderRepositoryRowsNormalizer() )->normalize( $base, $presented, 'gh' );
	}

	public function test_projects_mixed_sources_and_keeps_webhook_consumers_branch_only(): void {
		$captured_projections = array();
		$this->add_rows_filter(
			static function ( array $rows, string $provider_code, array $projections ) use ( &$captured_projections ): array {
				unset( $provider_code );
				$captured_projections = $projections;
				return $rows;
			}
		);

		$result = $this->project_rows(
			array(
				self::repo_input(
					'owner/mixed',
					'101',
					'mixed',
					array( 'owner/plugin.php', 'owner-theme' ),
					self::policies( 1, 1 ),
					array(
						'branch_package_references' => array( 'owner/plugin.php' ),
						'package_summaries'         => array(
							$this->summary( 'plugin', 'owner/plugin.php', 'Plugin', 'branch', 'main', 'packages/plugin', 'automatic' ),
							$this->summary( 'theme', 'owner-theme', 'Theme', 'release_asset', '', '', 'manual' ),
						),
					)
				),
				self::repo_input( 'owner/release', '202', 'release_asset', array( 'release-theme' ), extra: array( 'package_summaries' => array( $this->summary( 'theme', 'release-theme', 'Release theme', 'release_asset', '', '', 'manual' ) ) ) ),
				self::repo_input( 'owner/branch', '303', 'branch', array( 'branch/plugin.php' ), self::policies( 1, 0 ), array( 'package_summaries' => array( $this->summary( 'plugin', 'branch/plugin.php', 'Branch plugin', 'branch', 'trunk', '', 'automatic' ) ) ) ),
				self::repo_input(
					'owner/unresolved',
					'',
					'branch',
					array( 'unresolved/plugin.php' ),
					extra: array(
						'historical'        => true,
						'package_summaries' => array( $this->summary( 'plugin', 'unresolved/plugin.php', 'Unresolved', 'branch', 'main', '', 'manual' ) ),
					)
				),
				self::repo_input( 'owner/conflict', '404', 'branch', array( 'conflict/plugin.php' ), self::policies( 1, 0 ), array( 'package_summaries' => array( $this->summary( 'plugin', 'conflict/plugin.php', 'Conflict', 'branch', 'main', '', 'automatic' ) ) ) ),
			),
			array(
				'101' => array(
					'repository_id'       => '101',
					'package_references'  => array( 'owner/plugin.php' ),
					'deployment_policies' => self::policies( 1, 0 ),
				),
				'404' => array(
					'repository_id' => '404',
					'reason_codes'  => array( 'repository_identity_conflict' ),
				),
			)
		);

		self::assertCount( 5, $result['rows'] );
		$mixed = $result['rows']['101'];
		self::assertSame( array( 'mixed', 'Conflicting sources', 'Conflicting sources', 'warning', 'packages/plugin', array( 'owner/plugin.php', 'owner-theme' ), 'Automatic: 1', 'Manual: 1', true ), array( $mixed['source_key'], $mixed['source_label'], $mixed['statuses'][0]['label'], $mixed['statuses'][0]['tone'], $mixed['package_summaries'][0]['subdirectory'], $mixed['package_references'], $mixed['policies'][0]['label'], $mixed['policies'][1]['label'], $mixed['has_branch_consumer'] ) );
		self::assertStringContainsString( 'Review the package settings', $mixed['consequence'] );
		self::assertSame(
			array(
				array(
					'label'         => 'Plugin settings',
					'screen_reader' => 'owner/plugin.php',
				),
				array(
					'label'         => 'Theme settings',
					'screen_reader' => 'owner-theme',
				),
			),
			array_map(
				static fn ( array $action ): array => array(
					'label'         => $action['label'],
					'screen_reader' => $action['screen_reader'],
				),
				array_values( $mixed['actions'] )
			)
		);
		self::assertSame( array( 'owner/plugin.php' ), $captured_projections['101']['package_references'] );
		self::assertArrayNotHasKey( '202', $captured_projections );
		self::assertArrayNotHasKey( '404', $captured_projections );
		self::assertFalse( $result['rows']['303']['historical'] );
		$unresolved_key = 'repository:' . hash( 'sha256', 'gh|owner/unresolved|branch' );
		self::assertSame( array( true, array(), true, array() ), array( $result['rows'][ $unresolved_key ]['historical'], $result['rows'][ $unresolved_key ]['actions'], $result['rows']['404']['historical'], $result['rows']['404']['actions'] ) );
	}

	public function test_project_page_builds_exact_repository_view_urls_and_local_release_summary(): void {
		$this->add_rows_filter(
			static function ( array $rows ): array {
				$rows['101']['details'][] = array(
					'key'            => 'gh:release-automation-release-plugin',
					'label'          => 'État du flux de publication',
					'value'          => 'Available from Branch',
					'tone'           => 'pending',
					'category'       => 'release_workflow',
					'review_summary' => true,
				);
				$rows['101']['details'][] = array(
					'key'      => 'gh:release-automation-earlier-release-plugin',
					'label'    => 'Historique',
					'value'    => 'Earlier warning',
					'tone'     => 'warning',
					'category' => 'release_workflow',
				);
				$rows['202']['details'][] = array(
					'key'            => 'gh:release-automation-branch-plugin',
					'label'          => 'Flusso di rilascio',
					'value'          => 'Unavailable',
					'tone'           => 'warning',
					'category'       => 'release_workflow',
					'review_summary' => true,
				);
				$rows['202']['details'][] = array(
					'key'   => 'custom:workflow-review',
					'label' => 'Custom workflow',
					'value' => 'Needs review',
					'kind'  => 'release_workflow',
					'tone'  => 'pending',
				);
				return $rows;
			}
		);

		$result = $this->project_gh_page(
			array(
				array(
					'target'            => 'owner/release',
					'repository_id'     => '101',
					'source'            => 'release_asset',
					'package_summaries' => array( $this->summary( 'plugin', 'release/plugin.php', 'Release', 'release_asset', '', '', 'manual' ) ),
				),
				array(
					'target'            => 'owner/branch',
					'repository_id'     => '202',
					'source'            => 'branch',
					'package_summaries' => array( $this->summary( 'plugin', 'branch/plugin.php', 'Branch', 'branch', 'main', '', 'manual' ) ),
				),
				array(
					'target'            => 'owner/old',
					'repository_id'     => '303',
					'source'            => 'release_asset',
					'historical'        => true,
					'package_summaries' => array( $this->summary( 'plugin', 'old/plugin.php', 'Old', 'release_asset', '', '', 'manual' ) ),
				),
				array(
					'target'                    => 'owner/partial',
					'repository_id'             => '404',
					'source'                    => 'release_asset',
					'package_references'        => array( 'partial/first.php', 'partial/second.php' ),
					'package_summaries_omitted' => 1,
					'package_summaries'         => array( $this->summary( 'plugin', 'partial/plugin.php', 'Partial', 'release_asset', '', '', 'manual' ) ),
				),
			),
			array(
				'repository_view'         => 'releases',
				'requested_repository_id' => '101',
			)
		);

		foreach ( array( 'repository_view', 'repository_view_urls', 'repository_view_request_urls', 'repository_integration_summary' ) as $omitted_key ) {
			self::assertArrayNotHasKey( $omitted_key, $result, $omitted_key );
		}
		self::assertSame( array( 'repositories', array( 'repositories', 'push-to-deploy' ), array( 'repositories', 'push-to-deploy' ) ), array( $result['provider_task'], array_keys( $result['task_urls'] ), array_keys( $result['task_request_urls'] ) ) );
		self::assertStringContainsString( 'panel=repositories&repository=101', html_entity_decode( $result['provider_return_url'] ) );
		self::assertStringNotContainsString( 'repository_view', $result['provider_return_url'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_repository_task_urls_use_network_admin_hrefs_but_keep_relative_htmx_requests_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$result                                        = $this->project_gh_page(
			array(
				array(
					'target'            => 'owner/repository',
					'repository_id'     => '101',
					'source'            => 'branch',
					'package_summaries' => array( $this->summary( 'plugin', 'plugin/plugin.php', 'Plugin', 'branch', 'main', '', 'manual' ) ),
				),
			),
			array( 'requested_repository_id' => '101' )
		);

		$network_base = 'https://example.test/wp-admin/network/admin.php?page=';
		foreach ( array(
			'provider_return_url'    => array( 'ran-booster&tab=gh&panel=repositories&repository=101', html_entity_decode( $result['provider_return_url'] ) ),
			'push-to-deploy'         => array( 'ran-booster&tab=gh&panel=push-to-deploy', html_entity_decode( $result['task_urls']['push-to-deploy'] ) ),
			'webhook_operations_url' => array( 'ran-booster&tab=documentation#ran-booster-push-to-deploy', $result['webhook_operations_url'] ),
			'install_plugin_url'     => array( 'ran-booster-plugins-create&provider=gh', $result['install_plugin_url'] ),
			'install_theme_url'      => array( 'ran-booster-themes-create&provider=gh', $result['install_theme_url'] ),
			'activity_url'           => array( 'ran-booster&tab=troubleshooting&panel=activity', $result['activity_url'] ),
		) as $field => [ $suffix, $actual ] ) {
			self::assertStringStartsWith( $network_base . $suffix, $actual, $field );
		}
		self::assertSame( array( 'admin.php?page=ran-booster&tab=gh&panel=repositories', 'admin.php?page=ran-booster&tab=gh&panel=push-to-deploy' ), array( $result['task_request_urls']['repositories'], $result['task_request_urls']['push-to-deploy'] ) );
	}

	public function test_repository_summary_uses_automatic_branch_aggregate_beyond_package_summary_cap(): void {
		$summaries = array();
		for ( $index = 1; $index <= 20; ++$index ) {
			$summaries[] = $this->summary( 'plugin', 'owner/manual-' . $index . '.php', 'Manual ' . $index, 'branch', 'main', '', 'manual' );
		}

		$result = $this->project_gh_page(
			array(
				self::repo_input(
					'owner/capped',
					'capped-42',
					'branch',
					array( 'owner/manual-1.php' ),
					self::policies( 1, 20 ),
					array(
						'branch_package_references'     => array( 'owner/manual-1.php' ),
						'has_automatic_branch_consumer' => true,
						'package_summaries'             => $summaries,
						'package_summaries_omitted'     => 1,
					)
				),
			),
			array(
				'provider'                     => self::webhook_provider(),
				'managed_webhook_repositories' => array(
					'available'    => true,
					'repositories' => array(),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'reason_codes' => array(),
						'callback_url' => 'https://example.test/webhook',
					),
					'repositories' => array(),
				),
			)
		);

		$row = $result['repository_table_rows'][0];
		self::assertSame( array( 20, 1, false, 'Package inventory incomplete', array() ), array( count( $row['package_summaries'] ), $row['package_summaries_omitted'], $row['has_automatic_branch_consumer'], $row['management_label'], $row['actions'] ) );
		self::assertArrayNotHasKey( 'repository_integration_summary', $result );
	}

	#[TestWith( array( '', false, '' ), 'empty string under DISALLOW_FILE_MODS' )]
	#[TestWith( array( null, false, '' ), 'null settings_url' )]
	#[TestWith( array( null, true, '' ), 'omitted settings_url' )]
	#[TestWith( array( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php', false, 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php' ), 'valid https settings_url' )]
	public function test_package_summaries_normalizes_empty_and_valid_settings_urls( mixed $settings_url, bool $omit, string $expected ): void {
		$summary = $this->summary( 'plugin', 'example/example.php', 'Example', 'branch', 'main', '', 'automatic' );
		if ( $omit ) {
			unset( $summary['settings_url'] );
		} else {
			$summary['settings_url'] = $settings_url;
		}

		$result = $this->project_single_repository_page( null, true, array( $summary ) );
		$row    = $result['repository_table_rows'][0];
		self::assertSame( array( $expected, $expected ), array( $row['package_summaries'][0]['settings_url'], $result['automatic_branch_packages'][0]['settings_url'] ) );

		if ( '' === $expected ) {
			ob_start();
			( new RepositoryTableRenderer() )->render( 'heading', array( $row ) );
			( new RepositoryDetailRenderer() )->render( $row, 'GitHub', 'https://example.test/activity', true, '', null );
			$html = (string) ob_get_clean();
			self::assertStringContainsString( 'Example', $html );
			self::assert_omits_all( $html, array( 'href=""', 'ran-booster-plugins&amp;package=' ) );
		}
	}

	#[TestWith( array( 'javascript:alert(1)', 'Repository URLs must be safe and absolute.' ), 'javascript scheme' )]
	#[TestWith( array( '/wp-admin/admin.php?page=ran-booster-plugins', 'Repository URLs must be safe and absolute.' ), 'relative url' )]
	#[TestWith( array( 'https://user:pass@example.test/wp-admin/admin.php', 'Repository URLs must be safe and absolute.' ), 'credentials in url' )]
	#[TestWith( array( '   ', 'Repository URLs must be safe and absolute.' ), 'whitespace only' )]
	#[TestWith( array( "https://example.test/wp-admin/admin.php\n", 'Repository display values must be bounded strings.' ), 'control character' )]
	#[TestWith( array( 123, 'Repository display values must be bounded strings.' ), 'non-string value' )]
	#[TestWith( array( 'overlong', 'Repository display values must be bounded strings.' ), 'overlong url' )]
	public function test_package_summaries_rejects_invalid_settings_urls( mixed $settings_url, string $expected_message ): void {
		$summary                 = $this->summary( 'plugin', 'example/example.php', 'Example', 'branch', 'main', '', 'manual' );
		$summary['settings_url'] = 'overlong' === $settings_url ? 'https://example.test/' . str_repeat( 'a', 2048 ) : $settings_url;

		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( $expected_message );

		$this->project_single_repository_page( null, false, array( $summary ) );
	}

	/** @param callable $filter */
	private function add_rows_filter( callable $filter ): void {
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_provider_repository_rows'][] = $filter;
	}

	/**
	 * @param list<string>            $package_references
	 * @param array<string, int>|null $policies
	 * @param array<string, mixed>    $extra
	 * @return array<string, mixed>
	 */
	private static function repo_input( string $target, string $repository_id, string $source = 'branch', array $package_references = array( 'example/example.php' ), ?array $policies = null, array $extra = array() ): array {
		return array_merge(
			array(
				'target'              => $target,
				'repository_id'       => $repository_id,
				'source'              => $source,
				'package_references'  => $package_references,
				'deployment_policies' => $policies ?? self::policies(),
			),
			$extra
		);
	}

	/** @return array<string, int> */
	private static function policies( int $automatic = 0, int $manual = 1, int $disabled = 0 ): array {
		return array(
			'automatic' => $automatic,
			'manual'    => $manual,
			'disabled'  => $disabled,
		);
	}

	private static function package_action_key( string $identifier ): string {
		return 'core:package-' . substr( hash( 'sha256', $identifier ), 0, 16 );
	}

	/**
	 * @param array<string, array<string, mixed>> $actions
	 * @param list<array<string, mixed>>          $details
	 * @return array<string, mixed>
	 */
	private static function historical_row( array $actions = array(), array $details = array() ): array {
		return array(
			'provider_code'  => 'gh',
			'provider_label' => 'GitHub',
			'repository_id'  => 'old-42',
			'repository'     => 'owner/historical',
			'historical'     => true,
			'details'        => $details,
			'actions'        => $actions,
		);
	}

	/** @return array<string, mixed> */
	private static function webhook_provider(): array {
		return array(
			'code'           => 'gh',
			'label'          => 'GitHub',
			'owner_label'    => 'Owner',
			'capabilities'   => array( 'webhooks' => true ),
			'webhook_scopes' => array( array( 'code' => 'repository' ) ),
		);
	}

	private function seed_verified_webhook_state(): void {
		$secret_id = 'wh_' . str_repeat( '01234567', 3 );
		$GLOBALS['ran_booster_repository_webhook_management_test_options'][ WebhookStateStore::OPTION_NAME ] = array(
			'gh:101' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-08-20T01:02:03Z',
				'last_verified_secret_id' => $secret_id,
				'created_secret_id'       => $secret_id,
				'created_secret_revision' => 1,
			),
		);
	}

	/**
	 * @param list<array<string, mixed>>              $repositories
	 * @param array<int|string, array<string, mixed>> $projections_by_id
	 * @return array<string, mixed>
	 */
	private function project_rows( array $repositories, array $projections_by_id = array(), string $selected_id = '' ): array {
		return ( new ProviderRepositoryRowsNormalizer() )->project(
			$repositories,
			'gh',
			'GitHub',
			'GitHub webhooks',
			'GitHub secret',
			'https://example.test/webhooks/gh',
			true,
			array(
				'by_id'         => $projections_by_id,
				'by_repository' => array(),
			),
			null,
			$selected_id,
			static fn ( array $arguments = array() ): string => 'https://example.test/provider?' . http_build_query( $arguments ),
			'https://example.test/repositories'
		);
	}

	/**
	 * @param list<array<string, mixed>> $repositories
	 * @param array<string, mixed>       $extra
	 * @return array<string, mixed>
	 */
	private function project_gh_page( array $repositories, array $extra = array(), ?RepositoryWebhookManagementControls $webhook_management = null ): array {
		return ( new ProviderRepositoryRowsNormalizer() )->project_page(
			array_replace(
				array(
					'provider'              => array(
						'code'           => 'gh',
						'label'          => 'GitHub',
						'capabilities'   => array(),
						'webhook_scopes' => array(),
					),
					'provider_task'         => 'repositories',
					'provider_repositories' => array(
						'available'    => true,
						'repositories' => $repositories,
					),
				),
				$extra
			),
			$webhook_management
		);
	}

	/** @return array<string, int|string> */
	private function summary( string $type, string $identifier, string $display_name, string $source, string $branch, string $subdirectory, string $policy ): array {
		return array(
			'type'              => $type,
			'identifier'        => $identifier,
			'display_name'      => $display_name,
			'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-' . ( 'theme' === $type ? 'themes' : 'plugins' ) . '&package=' . rawurlencode( $identifier ),
			'source'            => $source,
			'source_revision'   => 1,
			'branch'            => $branch,
			'subdirectory'      => $subdirectory,
			'deployment_policy' => $policy,
		);
	}

	/**
	 * @param list<array<string, mixed>> $package_summaries
	 * @return array<string, mixed>
	 */
	private function project_single_repository_page( ?RepositoryWebhookManagementControls $webhook_management = null, bool $automatic = false, array $package_summaries = array() ): array {
		$policies = self::policies( $automatic ? 1 : 0, $automatic ? 0 : 1 );

		return $this->project_gh_page(
			array(
				self::repo_input(
					'example/example',
					'101',
					policies: $policies,
					extra: array(
						'automatic_count'               => $automatic ? 1 : 0,
						'has_automatic_branch_consumer' => $automatic,
						'package_summaries'             => $package_summaries,
						'repository_url'                => 'https://github.com/example/example',
						'webhook_settings_url'          => null,
					)
				),
			),
			array(
				'provider'                     => self::webhook_provider(),
				'managed_webhook_repositories' => array(
					'available'    => true,
					'repositories' => array(),
				),
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'ready',
						'reason_codes' => array(),
					),
					'repositories' => array(
						array(
							'repository_id'         => '101',
							'eligible'              => true,
							'package_references'    => array( 'example/example.php' ),
							'deployment_policies'   => $policies,
							'reason_codes'          => array(),
							'local_secret_coverage' => 'repository',
						),
					),
				),
			),
			$webhook_management
		);
	}

	private function webhook_management_controls(): RepositoryWebhookManagementControls {
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$secrets  = new SecretsFile( '/unused/normalizer-secrets.php', array() );
		$database = $this->createStub( Database::class );
		$state    = new WebhookStateStore(
			static fn (): bool => true,
			static function (): array {
				$options = $GLOBALS['ran_booster_repository_webhook_management_test_options'] ?? array();
				$exists  = is_array( $options ) && array_key_exists( WebhookStateStore::OPTION_NAME, $options );
				return array(
					'exists' => $exists,
					'value'  => $exists ? $options[ WebhookStateStore::OPTION_NAME ] : array(),
				);
			}
		);

		return new RepositoryWebhookManagementControls(
			new WebhookReadiness( $plugins, $themes, $secrets, $database ),
			$state,
			$secrets,
			$this->createStub( AdminInteractionFacade::class ),
			new ProviderRegistry(),
			dirname( __DIR__, 2 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes )
		);
	}

	/** @return array<string, array<string, mixed>> */
	private function base_rows(): array {
		return array(
			'repo-42' => array(
				'key'           => 'repo-42',
				'provider_code' => 'gh',
				'repository_id' => 'repo-42',
				'repository'    => 'owner/example',
				'historical'    => false,
				'details'       => array(
					array(
						'label' => 'Packages',
						'value' => '1',
					),
				),
				'actions'       => array(
					'core:webhook-management' => array(
						'label'        => 'Manage webhook',
						'type'         => 'link',
						'url'          => '',
						'disabled'     => true,
						'external'     => false,
						'described_by' => 'webhook-management-reason',
					),
					'core:settings'           => array(
						'label' => 'Plugin settings',
						'type'  => 'link',
						'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
					),
				),
			),
		);
	}
}
