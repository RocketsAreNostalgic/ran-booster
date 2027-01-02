<?php
/**
 * View contract tests for Provider Settings webhook setup, readiness notices, and repository inventory.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMElement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Interaction\AdminInteractionTarget;
use RuntimeException;

/** Contracts for Provider Settings webhook management, receiver setup, and repository views. */
final class ProviderSettingsWebhooksAndRepositoriesViewTest extends TroubleshootingViewTestCase {

	private const array MANUAL_POLICIES    = array(
		'automatic' => 0,
		'manual'    => 1,
		'disabled'  => 0,
	);
	private const array AUTOMATIC_POLICIES = array(
		'automatic' => 1,
		'manual'    => 0,
		'disabled'  => 0,
	);
	private const array RETAINED_WEBHOOK   = array(
		'evidence_available'        => true,
		'local_secret_coverage'     => 'repository',
		'branch_package_references' => array(),
	);
	private const array DEFAULT_SETUP      = array(
		'location'                   => 'Repository Settings → Webhooks → Add webhook',
		'event'                      => 'Push event',
		'documentation_url'          => 'https://provider.example/webhooks',
		'delivery_documentation_url' => 'https://provider.example/deliveries',
	);
	private const string REACHABILITY      = 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.';
	private const string GH_CALLBACK       = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';

	public function test_release_managed_repository_is_visible_but_excluded_from_webhook_composition(): void {
		$provider = $this->provider( 'gh', webhooks: true );
		$input    = array(
			'managed_webhook_repositories' => self::inventory( array(), owners: array() ),
			'provider_repositories'        => self::inventory(
				array(
					array(
						'target'               => 'owner/release-theme',
						'repository_id'        => 'release-repository-42',
						'source'               => 'release_asset',
						'package_count'        => 1,
						'automatic_count'      => 0,
						'package_references'   => array( 'release-theme' ),
						'deployment_policies'  => self::MANUAL_POLICIES,
						'repository_url'       => 'https://github.com/owner/release-theme',
						'webhook_settings_url' => null,
						'retained_webhook'     => self::RETAINED_WEBHOOK,
					),
				),
				owners: array( 'owner' )
			),
			'webhook_assistance_readiness' => $this->site_readiness( 'ready', callback_url: self::GH_CALLBACK, repositories: array() ),
			'secrets_path'                 => '/safe/path',
		);

		foreach ( array( 'repository', 'none' ) as $coverage ) {
			$input['provider_repositories']['repositories'][0]['retained_webhook']['local_secret_coverage'] = $coverage;
			$html = $this->render_provider( $provider, 'repositories', $input );
			self::assert_contains_all( $html, array( 'Theme · Releases · 1 package', 'Ignores pushes', 'Manage repository' ), $coverage );
			self::assert_omits_all( $html, array( 'Review webhook cleanup', 'disabled aria-disabled="true"', 'ran-booster-repository-record__details' ), $coverage );
		}
	}

	/** @param list<string> $codes */
	#[DataProvider( 'readiness_notice_case_provider' )]
	public function test_n5b_provider_readiness_notice_preserves_severity_and_content( array $codes, string $endpoint, string $reason ): void {
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => true );
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = false;

		try {
			foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
				$html = $this->render_provider(
					$this->provider( $code, webhooks: true ),
					'push-to-deploy',
					array( 'webhook_assistance_readiness' => $this->site_readiness( 'blocked', $codes, $endpoint ) )
				);
				self::assert_contains_all( $html, array( 'data-ran-booster-assistance-site-notice', 'data-ran-booster-ui-notice-intent="warning"', 'Push-to-Deploy is not ready.' ), $code );
				if ( '' !== $reason ) {
					self::assertMatchesRegularExpression( '~' . $reason . '~', $html, $code );
				} else {
					self::assertStringNotContainsString( 'ran-wp-ui-notice__title', $html, $code );
				}
				self::assertStringNotContainsString( 'unknown-canary', $html, $code );
			}
		} finally {
			unset( $GLOBALS['ran_booster_webhook_display_test_capabilities'], $GLOBALS['ran_booster_webhook_display_test_multisite'] );
		}
	}

	/** @return iterable<string, array{0: list<string>, 1: string, 2: string}> */
	public static function readiness_notice_case_provider(): iterable {
		$https    = 'This site needs a <a href="[^"]*options-general\.php">public HTTPS URL</a> to receive webhooks; manual updates still work\.';
		$database = 'Webhook setup is paused while Booster&#039;s <a href="[^"]*page=ran-booster&amp;tab=troubleshooting">database storage</a> needs attention\.';

		yield 'database unavailable' => array( array( 'database_unavailable' ), 'https://example.test/hook', $database );
		yield 'secrets storage unavailable' => array( array( 'secrets_storage_unavailable' ), 'https://example.test/hook', 'Webhook setup is paused while <a href="[^"]*page=ran-booster-settings\#ran-booster-storage">secure credential storage</a> is unavailable; public repositories still update manually\.' );
		yield 'managed packages unavailable' => array( array( 'managed_packages_unavailable' ), 'https://example.test/hook', 'Webhook setup is paused because Booster couldn&#039;t read its <a href="[^"]*page=ran-booster-plugins">managed packages</a>\.' );
		yield 'callback requires public https' => array( array( 'callback_requires_public_https' ), 'http://localhost/hook', $https );
		yield 'unknown reason code' => array( array( 'unknown-canary' ), 'https://example.test/hook', '' );
		yield 'database failure outranks callback url' => array( array( 'callback_requires_public_https', 'database_unavailable' ), 'http://localhost/hook', $database );
	}

	public function test_n5b_provider_readiness_notice_preserves_placement_and_guards(): void {
		$provider     = $this->provider( 'other', webhooks: true );
		$blocked_view = $this->project_provider_view( $provider, 'push-to-deploy', array( 'webhook_assistance_readiness' => $this->site_readiness( 'blocked', array( 'database_unavailable' ), 'https://example.test/hook' ) ) );

		$push_html = $this->render_view_data( $blocked_view );
		self::assertSame( 1, substr_count( $push_html, 'data-ran-booster-assistance-site-notice' ) );
		self::assert_in_order( $push_html, array( 'data-ran-booster-receiver-setup', 'data-ran-booster-assistance-site-notice' ) );

		$guarded_views = array(
			'repositories task'       => array_merge( $blocked_view, array( 'provider_task' => 'repositories' ) ),
			'ready site'              => $this->project_provider_view( $provider, 'push-to-deploy', array( 'webhook_assistance_readiness' => $this->site_readiness( 'ready' ) ) ),
			'empty readiness'         => $this->project_provider_view( $provider, 'push-to-deploy', array( 'webhook_assistance_readiness' => array() ) ),
			'integration unavailable' => array_merge( $blocked_view, array( 'repository_integration_available' => false ) ),
			'credentials view'        => array_merge( $blocked_view, array( 'provider_view' => 'credentials' ) ),
			'missing repository'      => array_merge(
				$blocked_view,
				array(
					'provider_task'           => 'repositories',
					'requested_repository_id' => 'missing',
				)
			),
		);
		foreach ( $guarded_views as $label => $view_data ) {
			self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $this->render_view_data( $view_data ), $label );
		}
	}

	public function test_receiver_tabs_fallback_without_js_and_omits_tabs_in_manual_only_mode(): void {
		$ready  = $this->site_readiness( 'ready', callback_url: self::GH_CALLBACK, repositories: array() );
		$panels = $this->render_provider_panels( $ready, $this->branch_and_release_repositories() );
		$html   = $panels['push-to-deploy'];

		// Native fallback carries no server tab roles; JS mounts Tabs and hides the manual panel initially.
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-receiver-tabs',
				'data-ran-booster-receiver-panel="automated"',
				'hide-if-js" data-ran-booster-receiver-panel="manual"',
				'aria-label="Repository integration views"',
				'hx-target="#ran-booster-provider-task-panel"',
				'hx-select="#ran-booster-provider-task-panel"',
				'hx-history="false"',
				'data-ran-booster-provider-task-progress',
			)
		);
		self::assert_omits_all( $html, array( 'role="tablist"', 'role="tab"', 'role="tabpanel"' ) );
		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//form[contains(@class,"ran-booster-provider-receiver__form")]//input[@type="hidden" and @name="panel" and @value="repositories"])' ) );

		foreach ( array(
			$this->render_provider_panels( $ready, array() )['push-to-deploy'],
			$this->render_provider_panels( $ready, $this->branch_and_release_repositories(), static fn ( array $data ): array => array_merge( $data, array( 'webhook_management' => null ) ) )['push-to-deploy'],
		) as $manual_only ) {
			self::assertStringContainsString( 'Payload URL', $manual_only );
			self::assert_omits_all( $manual_only, array( 'data-ran-booster-receiver-tabs', 'data-ran-booster-receiver-panel', 'data-ran-booster-receiver-submit' ) );
		}
	}

	public function test_receiver_marks_repositories_with_a_recorded_identified_webhook(): void {
		$ready        = $this->site_readiness( 'ready', callback_url: self::GH_CALLBACK, repositories: array() );
		$with_records = static function ( array $data ): array {
			$flags = array(
				'branch-1'  => array( true, true ),
				'release-1' => array( true, false ),
			);
			foreach ( $data['repository_table_rows'] as $index => $row ) {
				$flag = $flags[ $row['repository_id'] ] ?? null;
				if ( null !== $flag ) {
					$data['repository_table_rows'][ $index ]['details'] = array(
						array(
							'key'        => 'core:webhook-recorded-status',
							'label'      => 'Recorded hook status',
							'value'      => 'Configured',
							'recorded'   => $flag[0],
							'identified' => $flag[1],
						),
					);
				}
			}
			return $data;
		};
		$html         = $this->render_provider_panels( $ready, $this->branch_and_release_repositories(), $with_records )['push-to-deploy'];

		self::assertMatchesRegularExpression( '~<option value="branch-1" data-ran-booster-webhook-set="true">\s*owner/branch-repo — webhook set up\s*</option>~u', $html );
		self::assertMatchesRegularExpression( '~<option value="release-1" data-ran-booster-webhook-set="false" disabled>\s*owner/release-repo — Push-to-Deploy ineligible\s*</option>~u', $html );
		self::assertStringNotContainsString( '🟢', $html );
	}

	public function test_provider_settings_explains_blocked_local_assisted_hook_setup(): void {
		$provider = $this->provider( 'gh', webhooks: true, extra: array( 'webhook_setup' => self::DEFAULT_SETUP ) );
		$input    = array(
			'managed_webhook_repositories' => self::inventory(
				array(
					array(
						'target'               => 'owner/example',
						'repository_id'        => 'repo-42',
						'package_count'        => 1,
						'automatic_count'      => 1,
						'package_references'   => array( 'plugin/example.php' ),
						'deployment_policies'  => self::AUTOMATIC_POLICIES,
						'repository_url'       => 'https://github.com/owner/example',
						'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
					),
				)
			),
			'webhook_assistance_readiness' => $this->site_readiness(
				'blocked',
				array( 'callback_requires_public_https' ),
				'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh',
				array(
					array(
						'provider_code'         => 'gh',
						'repository_id'         => null,
						'repository'            => 'owner/example',
						'deployment_policies'   => self::AUTOMATIC_POLICIES,
						'reason_codes'          => array( 'repository_identity_conflict' ),
						'local_secret_coverage' => 'shared',
						'eligible'              => false,
					),
				)
			),
			'secrets_path'                 => '/safe/path',
		);

		$html = $this->render_provider( $provider, 'repositories', $input );
		self::assert_contains_all( $html, array( 'Owner secret', 'These packages disagree about this repository&#039;s name or ID.' ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-assistance-site-notice', '>Manage webhook</button>', 'assisted_repository=repo-42' ) );

		unset( $input['webhook_assistance_readiness']['repositories'][0]['reason_codes'] );
		$input['webhook_assistance_readiness']['repositories'][0]['repository_id']      = 'repo-42';
		$input['webhook_assistance_readiness']['repositories'][0]['package_references'] = array( 'plugin/example.php' );
		$input['requested_repository_id'] = 'repo-42';
		$input['repository_view']         = 'branch';

		$repository_html = $this->render_provider( $provider, 'repositories', $input );
		self::assertStringContainsString( 'id="ran-booster-repository-webhook-site-notice"', $repository_html );
		self::assertMatchesRegularExpression( '~<p>This site needs a (?:<a href="[^"]*">)?public HTTPS URL(?:</a>)? to receive webhooks; manual updates still work\.</p>~', $repository_html );

		$input['webhook_assistance_readiness'] = null;
		$unknown_html                          = $this->render_provider( $provider, 'repositories', $input );
		self::assertStringContainsString( '<p>Booster can&#039;t manage this webhook here.</p>', $unknown_html );
		self::assertStringNotContainsString( 'public HTTPS URL', $unknown_html );
	}

	public function test_repository_detail_renders_webhook_controls_inside_htmx_target_region(): void {
		$stub = new class() {
			public function has_management_capability( string $provider_code ): bool {
				return 'fixture' === $provider_code;
			}

			public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): void {
				TestCase::assertSame( 'fixture', $provider_code );
				TestCase::assertSame( 'repo-42', $repository_id );
				TestCase::assertStringContainsString( 'panel=repositories', $return_url );
				TestCase::assertStringContainsString( 'repository=repo-42', $return_url );
				TestCase::assertStringNotContainsString( 'repository_view', $return_url );
				TestCase::assertTrue( $has_branch_consumer );
				TestCase::assertSame( 'owner/example', $repository );
				echo '<div data-test-webhook-controls>Webhook controls</div>';
			}
		};

		$html   = $this->render_provider( $this->provider(), 'repositories', $this->branch_detail_input( array( 'package_count' => 1 ) ), array( 'webhook_management' => $stub ) );
		$region = AdminInteractionTarget::PROVIDER_REPOSITORIES->element_id();
		$xpath  = $this->xpath( $html );

		self::assertStringNotContainsString( 'Repository webhook management is temporarily unavailable', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $region . '"]//div[@data-test-webhook-controls])' ) );
	}

	#[DataProvider( 'provider_webhook_deduplication_mode_provider' )]
	public function test_provider_webhooks_only_deduplicates_a_surviving_matching_panel_link( string $mode, float $expected_panel_links, bool $expects_fallback_link ): void {
		$url       = 'https://forge.example.test/owner/example/settings/hooks';
		$providers = array(
			'gh'      => 'GitHub',
			'bb'      => 'Bitbucket',
			'fixture' => 'Fixture Forge',
		);

		foreach ( $providers as $provider_code => $label ) {
			$view_data                                       = $this->project_provider_view( $this->provider( $provider_code, $label ), 'repositories', $this->branch_detail_input() );
			$view_data['selected_repository_row']['actions'] = 'no_outer' === $mode ? array() : array(
				'core:provider-webhooks' => array(
					'key'      => 'core:provider-webhooks',
					'label'    => 'Legacy action',
					'type'     => 'post' === $mode ? 'post' : 'link',
					'url'      => 'internal' === $mode ? 'https://example.test/admin.php' : $url,
					'disabled' => 'disabled' === $mode,
					'external' => 'internal' !== $mode,
					'hidden'   => array( '_wpnonce' => 'fixture-nonce' ),
				),
			);
			$view_data['webhook_management']                 = new class( $provider_code, $mode, $url ) {
				public function __construct( private string $provider_code, private string $mode, private string $url ) {}

				public function has_management_capability( string $provider_code ): bool {
					TestCase::assertSame( $this->provider_code, $provider_code );
					return 'absent' !== $this->mode;
				}

				public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): ?string {
					TestCase::assertSame( $this->provider_code, $provider_code );
					TestCase::assertSame( 'repo-42', $repository_id );
					TestCase::assertStringContainsString( 'panel=repositories', $return_url );
					TestCase::assertTrue( $has_branch_consumer );
					TestCase::assertSame( 'owner/example', $repository );
					if ( 'throws' === $this->mode ) {
						echo 'Discarded partial output';
						throw new RuntimeException( 'Fixture panel failure' );
					}
					if ( 'empty' === $this->mode ) {
						echo '  ';
						return $this->url;
					}
					echo '<div data-test-webhook-controls>Retained native controls';
					$panel_url = 'different' === $this->mode ? 'https://other.example.test/hooks' : $this->url;
					if ( 'no_link' !== $this->mode ) {
						echo '<a href="' . esc_url( $panel_url ) . '">Panel destination</a>';
					}
					echo '</div>';
					return 'no_link' === $this->mode ? null : $panel_url;
				}
			};

			$html = $this->render_view_data( $view_data );
			self::assertSame( 1, substr_count( $html, 'href="' . $url . '"' ), $provider_code );
			self::assertStringNotContainsString( 'Discarded partial output', $html, $provider_code );
			self::assertSame( $expected_panel_links, $this->xpath( $html )->evaluate( 'count(//div[@data-test-webhook-controls]/a)' ), $provider_code );
			if ( $expects_fallback_link ) {
				self::assert_contains_all( $html, array( 'Manage repo webhooks on ' . $label, 'target="_blank" rel="noopener noreferrer"' ), $provider_code );
			}
			if ( 'disabled' === $mode ) {
				self::assertStringContainsString( 'disabled aria-disabled="true">Legacy action</button>', $html, $provider_code );
			} elseif ( 'post' === $mode ) {
				self::assertStringContainsString( 'name="_wpnonce" value="fixture-nonce"', $html, $provider_code );
				self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//button[@type="submit" and normalize-space(.)="Legacy action"])' ), $provider_code );
			}
		}
	}

	/** @return iterable<string, array{0: string, 1: float, 2: bool}> */
	public static function provider_webhook_deduplication_mode_provider(): iterable {
		yield 'same destination link' => array( 'same', 1.0, false );
		yield 'different destination link' => array( 'different', 1.0, true );
		yield 'panel omits link' => array( 'no_link', 0.0, true );
		yield 'panel outputs whitespace only' => array( 'empty', 0.0, true );
		yield 'panel throws after partial output' => array( 'throws', 0.0, true );
		yield 'provider lacks management capability' => array( 'absent', 0.0, true );
		yield 'no outer provider action' => array( 'no_outer', 1.0, false );
		yield 'disabled legacy outer action' => array( 'disabled', 1.0, false );
		yield 'post legacy outer action' => array( 'post', 1.0, false );
		yield 'internal legacy outer action' => array( 'internal', 1.0, false );
	}

	public function test_webhook_security_notice_escapes_guide_url_and_preserves_provider_guards(): void {
		$view_data                           = $this->project_provider_view( $this->provider( webhooks: true ), 'push-to-deploy' );
		$view_data['webhook_operations_url'] = 'https://example.test/guide?one=1&two="safe"';

		foreach ( array( 'gh', 'bb', 'other' ) as $provider_code ) {
			$view_data['provider']['code'] = $provider_code;
			$html                          = $this->render_view_data( $view_data );
			self::assertSame( 1, substr_count( $html, self::REACHABILITY ), $provider_code );
			self::assertMatchesRegularExpression( '~<a href="https://example\.test/guide\?one=1&amp;two=&quot;safe&quot;" target="_blank" rel="noopener noreferrer">Read the webhook operations guide~', $html, $provider_code );
			self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $html, $provider_code );
		}

		foreach ( array(
			'repositories task'       => array( 'provider_task' => 'repositories' ),
			'webhooks disabled'       => array( 'provider' => $this->provider( webhooks: false ) ),
			'integration unavailable' => array( 'repository_integration_available' => false ),
			'credentials view'        => array( 'provider_view' => 'credentials' ),
		) as $label => $override ) {
			self::assertStringNotContainsString( 'Read the webhook operations guide', $this->render_view_data( array_merge( $view_data, $override ) ), $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_repositories_keeps_incomplete_inventory_warning_and_omits_removed_status_counts(): void {
		$view_data = $this->project_provider_view(
			$this->provider(),
			'repositories',
			array(
				'provider_repositories' => self::inventory(
					array(
						array(
							'target'                    => 'owner/releases',
							'repository_id'             => 'release-42',
							'source'                    => 'release_asset',
							'package_references'        => array( 'first/plugin.php', 'second/plugin.php' ),
							'package_summaries'         => array( self::package_summary( 'first/plugin.php', 'First plugin', 'https://example.test/first', 'release_asset' ) ),
							'package_summaries_omitted' => 1,
						),
					)
				),
			)
		);

		self::assertTrue( $view_data['repository_inventory_available'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $view_data );
		$html = $this->render_view_data( $view_data );
		self::assertStringContainsString( 'Package inventory incomplete', $html );
		self::assert_omits_all( $html, array( 'Release packages recorded', 'Release workflow observations' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_repository_detail_keeps_supplied_workflow_observation_while_overview_omits_status_counts(): void {
		$provider = $this->provider( webhooks: true );
		$input    = array(
			'provider_repositories' => self::inventory(
				array(
					array(
						'target'            => 'owner/release',
						'repository_id'     => 'release-42',
						'source'            => 'release_asset',
						'package_summaries' => array( self::package_summary( 'release/plugin.php', 'Release plugin', 'https://example.test/release-settings', 'release_asset' ) ),
						'retained_webhook'  => self::RETAINED_WEBHOOK,
					),
				)
			),
		);
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_provider_repository_rows'][] = static function ( array $rows ): array {
			$rows['release-42']['details'][] = array(
				'key'            => 'fixture:workflow-review',
				'label'          => 'Workflow observation',
				'value'          => 'Review retained workflow',
				'tone'           => 'warning',
				'category'       => 'release_workflow',
				'review_summary' => true,
			);
			return $rows;
		};

		self::assert_omits_all( $this->render_provider( $provider, 'push-to-deploy', $input ), array( 'Release packages recorded', 'Release workflow observations' ) );
		$repository_html = $this->render_provider( $provider, 'repositories', array_merge( $input, array( 'requested_repository_id' => 'release-42' ) ) );
		self::assert_contains_all( $repository_html, array( 'Review retained workflow', 'https://example.test/release-settings' ) );
	}

	#[DataProvider( 'empty_inventory_availability_provider' )]
	public function test_provider_repositories_distinguishes_empty_unavailable_and_partial_inventory( bool $available ): void {
		$provider          = $this->provider( 'bb', 'Bitbucket', webhooks: true );
		$input             = array( 'provider_repositories' => self::inventory( array(), $available ) );
		$repositories_html = $this->render_provider( $provider, 'repositories', $input );
		$unavailable_link  = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Managed repository status</a> is temporarily unavailable.';

		self::assertSame( ! $available, str_contains( $repositories_html, $unavailable_link ) );
		if ( $available ) {
			self::assert_contains_all( $repositories_html, array( 'No managed Bitbucket repositories are available yet.', 'page=ran-booster-plugins-create&amp;provider=bb', 'page=ran-booster-themes-create&amp;provider=bb' ) );
		}
		self::assertStringContainsString( 'Readiness not assessed', $this->render_provider( $provider, 'push-to-deploy', $input ) );
	}

	/** @return iterable<string, array{0: bool}> */
	public static function empty_inventory_availability_provider(): iterable {
		yield 'available' => array( true );
		yield 'unavailable' => array( false );
	}

	#[DataProvider( 'webhook_capability_provider' )]
	public function test_provider_repositories_shows_incomplete_inventory_note_with_saved_records_even_without_webhooks( bool $webhooks_capable ): void {
		$html = $this->render_provider(
			$this->provider( webhooks: $webhooks_capable ),
			'repositories',
			array(
				'provider_repositories' => self::inventory(
					array(
						array(
							'target'              => 'owner/saved-record',
							'repository_id'       => 'saved-1',
							'source'              => 'branch',
							'package_references'  => array( 'saved/saved.php' ),
							'automatic_count'     => 0,
							'deployment_policies' => self::MANUAL_POLICIES,
						),
					),
					false
				),
			)
		);
		$note = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Repository inventory</a> is unavailable; shown records may be incomplete.';

		self::assert_contains_all( $html, array( 'owner/saved-record', $note ) );
		self::assertStringNotContainsString( 'Managed repository status', $html );
	}

	/** @return iterable<string, array{0: bool}> */
	public static function webhook_capability_provider(): iterable {
		yield 'webhooks enabled' => array( true );
		yield 'webhooks disabled' => array( false );
	}

	#[DataProvider( 'manual_guidance_state_provider' )]
	public function test_receiver_manual_guidance_keeps_external_links_without_an_internal_repositories_link(
		string $state,
		int $manage_links,
		float $details_count,
		float $doc_links,
		float $delivery_links,
		int $external_links
	): void {
		$providers = array(
			'gh'      => array( 'GitHub', 'https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks#creating-a-repository-webhook', 'https://docs.github.com/en/webhooks/testing-and-troubleshooting-webhooks/viewing-webhook-deliveries' ),
			'bb'      => array( 'Bitbucket', 'https://support.atlassian.com/bitbucket-cloud/docs/manage-webhooks/', 'https://support.atlassian.com/bitbucket-cloud/docs/troubleshoot-webhooks/' ),
			'fixture' => array( 'Fixture Forge', 'https://forge.example.test/setup', 'https://forge.example.test/deliveries' ),
		);

		foreach ( $providers as $code => list( $label, $documentation_url, $delivery_url ) ) {
			$webhook_setup = 'absent' === $state ? null : array(
				'location'                   => 'Repository settings',
				'event'                      => 'Push',
				'documentation_url'          => $documentation_url,
				'delivery_documentation_url' => 'same' === $state ? $documentation_url : $delivery_url,
			);
			$payload_url   = 'https://example.com/wp-json/ran-booster/v1/webhooks/' . $code;
			$view_data     = $this->project_provider_view(
				$this->provider( $code, $label, true, array( 'webhook_setup' => $webhook_setup ) ),
				'push-to-deploy',
				array( 'webhook_assistance_readiness' => $this->site_readiness( 'ready', callback_url: $payload_url ) )
			);
			$xpath         = $this->xpath( $this->render_view_data( $view_data ) );

			self::assertSame( (float) $manage_links, $xpath->evaluate( 'count(//a[normalize-space(.)="Manage repositories"])' ), $code );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//details//a[normalize-space(.)="Manage repositories"])' ), $code );
			self::assertSame( $details_count, $xpath->evaluate( 'count(//details[summary[normalize-space(.)="Detailed manual setup and troubleshooting"]][not(@open)])' ), $code );
			self::assertSame( $doc_links, $xpath->evaluate( 'count(//a[@href="' . $documentation_url . '"])' ), $code );
			self::assertSame( $delivery_links, $xpath->evaluate( 'count(//a[starts-with(normalize-space(.),"Delivery troubleshooting")])' ), $code );
			self::assertSame( $payload_url, $xpath->evaluate( 'string(//span[@data-copy-value-tools]/code[@data-copy-value])' ), $code );

			$external = $xpath->query( '//details//a[@target="_blank"]' );
			self::assertNotFalse( $external );
			self::assertCount( $external_links, $external, $code );
			foreach ( $external as $anchor ) {
				self::assertInstanceOf( DOMElement::class, $anchor );
				self::assertSame( 'noopener noreferrer', $anchor->getAttribute( 'rel' ), $code );
			}
		}
	}

	/** @return iterable<string, array{0: string, 1: int, 2: float, 3: float, 4: float, 5: int}> */
	public static function manual_guidance_state_provider(): iterable {
		yield 'distinct delivery link' => array( 'distinct', 0, 1.0, 1.0, 1.0, 3 );
		yield 'same delivery link' => array( 'same', 0, 1.0, 1.0, 0.0, 2 );
		yield 'absent provider guidance' => array( 'absent', 1, 0.0, 0.0, 0.0, 0 );
	}

	public function test_receiver_route_does_not_offer_setup_without_normalizer(): void {
		$html = $this->render_provider( $this->provider(), 'push-to-deploy', array( 'provider_repositories' => self::inventory( array(), false ) ) );
		self::assertStringContainsString( 'Push-to-Deploy guidance is unavailable for this provider.', $html );
		self::assertStringNotContainsString( 'Payload URL', $html );
	}

	public function test_repository_integrations_header_renders_activity_log_link_persistently_across_panels(): void {
		$ready              = $this->site_readiness( 'ready', callback_url: self::GH_CALLBACK, repositories: array() );
		$panels             = $this->render_provider_panels( $ready, $this->branch_and_release_repositories() );
		$manual_only_panels = $this->render_provider_panels(
			$ready,
			$this->branch_and_release_repositories(),
			static fn ( array $data ): array => array_merge( $data, array( 'webhook_management' => null ) )
		);
		$no_webhooks_html   = $this->render_provider(
			$this->provider( 'fixture', 'Fixture', webhooks: false ),
			'push-to-deploy',
			array( 'provider_repositories' => self::inventory( array(), false ) )
		);

		$rendered_cases = array(
			'repositories tab'                      => $panels['repositories'],
			'push-to-deploy tab with receiver tabs' => $panels['push-to-deploy'],
			'push-to-deploy manual-only'            => $manual_only_panels['push-to-deploy'],
			'push-to-deploy without webhooks'       => $no_webhooks_html,
		);

		foreach ( $rendered_cases as $case => $html ) {
			$xpath = $this->xpath( $html );
			$links = $xpath->query( '//header[contains(concat(" ",normalize-space(@class)," ")," ran-booster-provider-section__header--with-action ")][h3[@id="ran-booster-repository-integrations-heading"]]/a[contains(concat(" ",normalize-space(@class)," ")," ran-wp-ui-button ") and contains(concat(" ",normalize-space(@class)," ")," is-neutral ") and contains(concat(" ",normalize-space(@class)," ")," is-outline ") and contains(concat(" ",normalize-space(@class)," ")," is-compact ")]' );
			self::assertNotFalse( $links, $case );
			self::assertCount( 1, $links, $case );
			self::assertInstanceOf( DOMElement::class, $links->item( 0 ), $case );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity', $links->item( 0 )->getAttribute( 'href' ), $case );
			self::assertSame( 'Activity log', trim( $links->item( 0 )->textContent ), $case );
			self::assertSame( 1.0, $xpath->evaluate( 'count(.//svg[@aria-hidden="true" and @focusable="false"])', $links->item( 0 ) ), $case );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//h3[@id="ran-booster-repository-integrations-heading"]//a)' ), $case );
			self::assertStringContainsString( '<h3 id="ran-booster-repository-integrations-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'repo', 'ran-booster-icon--muted', 16 ) . '<span>Repository integrations</span></span></h3>', $html, $case );
			if ( 'repositories tab' === $case ) {
				self::assertStringContainsString( '<h4 id="ran-booster-managed-webhook-repositories-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'repo', 'ran-booster-icon--muted', 16 ) . '<span>Managed repositories</span></span></h4>', $html );
			}
			if ( 'push-to-deploy tab with receiver tabs' === $case ) {
				self::assertStringContainsString( '<h4 id="ran-booster-webhook-secrets-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'lock', 'ran-booster-icon--muted', 16 ) . '<span>Webhook secrets</span></span></h4>', $html );
			}
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-provider-task-panel"]//p[contains(concat(" ",normalize-space(@class)," ")," ran-booster-standalone-link-row ")])' ), $case );
			self::assertStringNotContainsString( 'View activity', $html, $case );
		}

		$empty_activity_html = $this->render_provider_panels(
			$ready,
			$this->branch_and_release_repositories(),
			static fn ( array $data ): array => array_merge( $data, array( 'activity_url' => '' ) )
		)['repositories'];
		self::assertSame( 0.0, $this->xpath( $empty_activity_html )->evaluate( 'count(//header[h3[@id="ran-booster-repository-integrations-heading"]]/a)' ) );
	}

	/**
	 * @param list<array<string, mixed>> $repositories
	 * @param list<string>|null          $owners
	 * @return array<string, mixed>
	 */
	private static function inventory( array $repositories, bool $available = true, ?array $owners = null ): array {
		return array(
			'available'    => $available,
			'repositories' => $repositories,
		) + ( null !== $owners ? array( 'owners' => $owners ) : array() );
	}

	/**
	 * @param list<string>                    $reason_codes
	 * @param list<array<string, mixed>>|null $repositories
	 * @return array<string, mixed>
	 */
	private function site_readiness( string $status, array $reason_codes = array(), ?string $callback_url = null, ?array $repositories = null ): array {
		$site = array(
			'status'       => $status,
			'reason_codes' => $reason_codes,
		) + ( null !== $callback_url ? array( 'callback_url' => $callback_url ) : array() );

		return array( 'site' => $site ) + ( null !== $repositories ? array( 'repositories' => $repositories ) : array() );
	}

	/**
	 * @param array<string, mixed>                                     $readiness
	 * @param list<array<string, mixed>>                               $repositories
	 * @param (callable(array<string, mixed>):array<string, mixed>)|null $mutate_view_data
	 * @return array<string, string>
	 */
	private function render_provider_panels( array $readiness, array $repositories, ?callable $mutate_view_data = null ): array {
		$provider = $this->provider( 'gh', webhooks: true, extra: array( 'webhook_setup' => self::DEFAULT_SETUP ) );
		$input    = array(
			'webhook_assistance_readiness' => $readiness,
			'provider_repositories'        => self::inventory( $repositories ),
		);
		$panels   = array();

		foreach ( array( 'repositories', 'push-to-deploy' ) as $panel_name ) {
			$view_data                       = $this->project_provider_view( $provider, $panel_name, $input );
			$view_data['webhook_management'] = new class() {
				public function supports_provider( string $provider_code ): bool {
					return 'gh' === $provider_code;
				}
			};
			if ( null !== $mutate_view_data ) {
				$view_data = $mutate_view_data( $view_data );
			}
			$panels[ $panel_name ] = $this->render_view_data( $view_data );
		}

		return $panels;
	}

	/** @return list<array<string, mixed>> */
	private function branch_and_release_repositories(): array {
		return array(
			array(
				'target'              => 'owner/branch-repo',
				'repository_id'       => 'branch-1',
				'source'              => 'branch',
				'package_references'  => array( 'branch/package.php' ),
				'deployment_policies' => self::AUTOMATIC_POLICIES,
			),
			array(
				'target'        => 'owner/release-repo',
				'repository_id' => 'release-1',
				'source'        => 'release_asset',
			),
		);
	}

	/**
	 * @param array<string, mixed> $repository_overrides
	 * @return array<string, mixed>
	 */
	private function branch_detail_input( array $repository_overrides = array() ): array {
		return array(
			'requested_repository_id'      => 'repo-42',
			'repository_view'              => 'branch',
			'managed_webhook_repositories' => self::inventory(
				array(
					array_merge(
						array(
							'target'             => 'owner/example',
							'repository_id'      => 'repo-42',
							'package_references' => array( 'plugin/example.php' ),
						),
						$repository_overrides
					),
				)
			),
		);
	}

	/** @return array<string, mixed> */
	private static function package_summary( string $identifier, string $display_name, string $settings_url, string $source ): array {
		return array(
			'type'              => 'plugin',
			'identifier'        => $identifier,
			'display_name'      => $display_name,
			'settings_url'      => $settings_url,
			'source'            => $source,
			'source_revision'   => 1,
			'branch'            => '',
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);
	}
}
