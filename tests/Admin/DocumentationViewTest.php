<?php
/**
 * Security, sanitization, anchor-reservation, and filter-isolation tests for the Documentation view.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Admin\DocumentationHookRenderer;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\CompleteWebhookManagementCapabilityProvider;
use RAN\Tests\Support\DomXPathTrait;
use RAN\Webhook\WebhookStateStore;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/DocumentationHookRenderer.php';
require_once dirname( __DIR__ ) . '/Support/WebhookManagementCapabilityProviders.php';

/** Escaping, HTML sanitization, anchor-hijack prevention, and add-on filter isolation for views/documentation.php. */
final class DocumentationViewTest extends TestCase {
	use AssertsMarkupStrings;
	use CapturesBoosterLog;
	use DomXPathTrait;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_documentation_test_actions'] = array();
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$GLOBALS['ran_booster_admin_view_filters']         = array();
		$GLOBALS['ran_booster_admin_test_translations']    = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset(
			$GLOBALS['ran_booster_documentation_test_actions'],
			$GLOBALS['ran_booster_documentation_test_filters'],
			$GLOBALS['ran_booster_admin_view_filters'],
			$GLOBALS['ran_booster_admin_test_translations']
		);
	}

	public function test_escapes_provider_text_sanitizes_addon_html_and_secures_external_links(): void {
		$documentation   = $this->provider_documentation();
		$documentation[] = $this->gitlab_provider( 'GitLab <script>alert(1)</script>', 'Guidance <strong>pending</strong>.' );
		$received        = array(
			'url'   => null,
			'scope' => null,
			'meta'  => null,
		);
		$provider_filter = static function ( array $sections, string $url, string $scope, ?ProviderMetadata $meta ) use ( &$received ): array {
			$received   = array(
				'url'   => $url,
				'scope' => $scope,
				'meta'  => $meta,
			);
			$sections[] = self::doc_section(
				'fixture-gh-guide',
				'Add-on <guide>',
				'<p>Guide <strong>content</strong><script>alert(1)</script><a href="https://example.test/a" target="_blank" rel="noopener noreferrer">Ext</a></p>'
			);

			return $sections;
		};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] = $provider_filter;

		$html = $this->render_view( $documentation );

		self::assertIsString( $received['url'] );
		self::assertStringContainsString( 'tab=documentation', $received['url'] );
		self::assertSame( 'site', $received['scope'] );
		self::assertSame( $documentation[0]['metadata'], $received['meta'] );
		self::assert_omits_all( $html, array( '<script>', '<strong>pending</strong>' ) );
		self::assert_contains_all(
			$html,
			array(
				'GitLab &lt;script&gt;alert(1)&lt;/script&gt; credentials and access',
				'Guidance &lt;strong&gt;pending&lt;/strong&gt;.',
				'Add-on &lt;guide&gt;',
				'https://docs.github.com/tokens?mode=&quot;safe&quot;',
			)
		);
		$blank_links = substr_count( $html, 'target="_blank"' );
		self::assertGreaterThan( 0, $blank_links );
		self::assertSame( $blank_links, substr_count( $html, 'rel="noopener noreferrer"' ) );
	}

	public function test_documentation_icons_use_16px_inline_and_toc_baseline_with_18px_chapter_headings(): void {
		$xpath = self::dom_xpath( $this->render_view( $this->provider_documentation() ) );

		self::assertGreaterThanOrEqual(
			3.0,
			$xpath->evaluate( 'count(//div[contains(@class, "ran-booster-documentation__index-chapter")]/h4/*[local-name()="svg" and @width="16" and @height="16" and @aria-hidden="true" and @focusable="false"])' )
		);
		self::assert_xpath_count(
			0,
			$xpath,
			'//div[contains(@class, "ran-booster-documentation__index-chapter")]/h4/*[local-name()="svg" and (@width!="16" or @height!="16")]'
		);
		self::assertGreaterThanOrEqual(
			3.0,
			$xpath->evaluate( 'count(//section[contains(@class, "ran-booster-documentation__chapter")]/h3/*[local-name()="svg" and @width="18" and @height="18" and @aria-hidden="true" and @focusable="false"])' )
		);
		self::assert_xpath_count(
			0,
			$xpath,
			'//section[contains(@class, "ran-booster-documentation__chapter")]/h3/*[local-name()="svg" and (@width!="18" or @height!="18")]'
		);
		self::assert_xpath_count(
			0,
			$xpath,
			'//*[local-name()="svg" and (@width="14" or @width="15" or @height="14" or @height="15")]'
		);
	}

	public function test_reserved_anchors_core_guides_and_duplicate_ids_cannot_be_hijacked_by_addons(): void {
		$providers        = $this->provider_documentation();
		$providers[]      = $this->gitlab_provider(
			'GitLab',
			'GitLab credentials guidance.',
			new ProviderMetadata( ProviderCode::parse( 'gl' ), 'GitLab', 'https://gitlab.com/', 'Owner' )
		);
		$release_controls = new ReleaseManagementControls(
			$this->createMock( NativeReleaseTrackingFacade::class ),
			$this->createMock( NativeProspectiveReleaseFacade::class ),
			static function (): ProspectiveReleaseResult {
				throw new \BadMethodCallException( 'Unused in documentation view tests.' );
			}
		);
		$webhook_controls = $this->webhook_management_controls();

		$register_core_filters = static function () use ( $release_controls, $webhook_controls ): void {
			$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][]      = array( $release_controls, 'filter_documentation_sections' );
			$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] = static fn ( array $sections ): array => $webhook_controls->documentation_sections( $sections, 'gh', 'GitHub' );
			$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_bb'][] = static fn ( array $sections ): array => $webhook_controls->documentation_sections( $sections, 'bb', 'Bitbucket' );
		};

		$register_core_filters();
		$baseline_ids = $this->extract_unique_ids( self::dom_xpath( $this->render_view( $providers ) ) );
		foreach ( array( 'ran-booster-wp-pusher-migration', 'ran-booster-documentation-published-releases', 'ran-booster-repository-webhook-management-guide-gh', 'ran-booster-repository-webhook-management-guide-bb', 'ran-booster-fix-addon-paused', 'ran-booster-about' ) as $expected_id ) {
			self::assertContains( $expected_id, $baseline_ids );
		}
		self::assertNotContains( 'ran-booster-repository-webhook-management-guide-gl', $baseline_ids );

		$reserved_targets = array_values(
			array_unique(
				array_merge(
					array_filter( $baseline_ids, static fn ( string $id ): bool => 'ran-booster-wp-pusher-migration' !== $id ),
					array( 'ran-booster-repository-webhook-management-guide-gl' )
				)
			)
		);
		$hijack_sections  = static fn ( string $phase, string $source ): array => array_map(
			static fn ( string $id ): array => self::doc_section( $id, 'INJECTED_ADDON_MARKER ' . $phase . ' ' . $source . ' ' . $id, '<p>INJECTED_ADDON_MARKER</p>' ),
			$reserved_targets
		);

		// 1. Pre-Core hijack + post-Core mutation/deletion + duplicate IDs + multiple open disclosures.
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		foreach ( array(
			'ran_booster_documentation_sections_after_provider_gh' => 'after_gh',
			'ran_booster_documentation_sections_after_provider_bb' => 'after_bb',
			'ran_booster_documentation_sections_after_provider_gl' => 'after_gl',
			'ran_booster_documentation_sections_before_about'      => 'before_about',
		) as $hook => $source ) {
			$this->push_sections( $hook, $hijack_sections( 'pre', $source ) );
		}
		$register_core_filters();
		$this->push_sections(
			'ran_booster_documentation_sections_after_provider_gh',
			array_merge( $hijack_sections( 'post', 'after_gh' ), array( self::doc_section( 'fixture-legit-gh-guide', 'Legitimate GitHub guide', '<p>Legitimate GitHub content.</p>', array( 'open' => true ) ) ) ),
			true
		);
		$this->push_sections( 'ran_booster_documentation_sections_after_provider_bb', $hijack_sections( 'post', 'after_bb' ), true );
		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array_merge(
				$hijack_sections( 'post', 'before_about' ),
				array(
					self::doc_section( 'fixture-legit-gh-guide', 'Duplicate ignored', '<p>Ignored.</p>' ),
					self::doc_section( 'fixture-legit-global-guide', 'Legitimate global guide', '<p>Legitimate global content.</p>', array( 'open' => true ) ),
				)
			),
			true
		);

		$attacked_html  = $this->render_view( $providers );
		$attacked_xpath = self::dom_xpath( $attacked_html );
		$attacked_ids   = $this->extract_unique_ids( $attacked_xpath );

		self::assert_omits_all( $attacked_html, array( 'INJECTED_ADDON_MARKER', 'Duplicate ignored' ) );
		self::assertNotContains( 'ran-booster-repository-webhook-management-guide-gl', $attacked_ids );
		self::assertSame( array(), array_diff( $baseline_ids, $attacked_ids ) );
		self::assertSame( array( 'fixture-legit-gh-guide', 'fixture-legit-global-guide' ), array_values( array_diff( $attacked_ids, $baseline_ids ) ) );
		$open = $attacked_xpath->query( '//details[@name="ran-booster-documentation"][@open]' );
		self::assertInstanceOf( \DOMNodeList::class, $open );
		self::assertCount( 1, $open );
		self::assertInstanceOf( \DOMElement::class, $open->item( 0 ) );
		self::assertSame( 'fixture-legit-gh-guide', $open->item( 0 )->getAttribute( 'id' ) );
		self::assert_contains_all( $attacked_html, array( 'Legitimate GitHub content.', 'Legitimate global content.' ) );

		// 2. Callback priority ordering is preserved when add-ons run before and after Core.
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$this->push_sections( 'ran_booster_documentation_sections_after_provider_gh', array( self::doc_section( 'fixture-before-core-gh', 'Before GH', '<p>Before.</p>' ) ) );
		$this->push_sections( 'ran_booster_documentation_sections_before_about', array( self::doc_section( 'fixture-before-core-global', 'Before global', '<p>Before.</p>' ) ) );
		$register_core_filters();
		$this->push_sections( 'ran_booster_documentation_sections_after_provider_gh', array( self::doc_section( 'fixture-after-core-gh', 'After GH', '<p>After.</p>' ) ) );
		$this->push_sections( 'ran_booster_documentation_sections_before_about', array( self::doc_section( 'fixture-after-core-global', 'After global', '<p>After.</p>' ) ) );

		$ordered_html = $this->render_view( $providers );
		foreach (
			array(
				array( 'fixture-before-core-gh', 'ran-booster-repository-webhook-management-guide-gh', 'fixture-after-core-gh' ),
				array( 'fixture-before-core-global', 'ran-booster-documentation-published-releases', 'fixture-after-core-global' ),
			) as $triplet
		) {
			self::assert_ordered_substrings( $ordered_html, array_map( static fn ( string $id ): string => 'id="' . $id . '"', $triplet ) );
		}

		// 3. Direct calls outside the view do not leak stale Core snapshots into an unregistered render.
		$release_controls->filter_documentation_sections( array(), 'https://example.test/docs', 'site' );
		$webhook_controls->documentation_sections( array(), 'gh', 'GitHub' );
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$unregistered_ids                                  = $this->extract_unique_ids( self::dom_xpath( $this->render_view( $providers ) ) );
		self::assertNotContains( 'ran-booster-documentation-published-releases', $unregistered_ids );
		self::assertNotContains( 'ran-booster-repository-webhook-management-guide-gh', $unregistered_ids );
	}

	public function test_throwing_core_documentation_guide_logs_and_renders_unavailable_fallback(): void {
		$this->start_log_capture();
		$core_snapshot = null;
		$renderer      = new DocumentationHookRenderer();

		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array( self::doc_section( 'ran-booster-documentation-published-releases', 'INJECTED_ADDON_MARKER hijack', '<p>INJECTED_ADDON_MARKER</p>' ) )
		);
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] = static function ( array $sections ) use ( &$core_snapshot ): array {
			$core_snapshot = self::doc_section(
				'ran-booster-documentation-published-releases',
				'Releases',
				static function (): never {
					throw new \RuntimeException( 'Synthetic Core guide failure.' );
				}
			);
			$sections[]    = $core_snapshot;
			return $sections;
		};
		$this->push_sections( 'ran_booster_documentation_sections_before_about', array(), true );

		$prepared = $renderer->prepare_sections(
			'ran_booster_documentation_sections_before_about',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
			'site',
			null,
			null,
			array( 'ran-booster-documentation-published-releases' => true ),
			static function () use ( &$core_snapshot ): ?array {
				$taken         = $core_snapshot;
				$core_snapshot = null;
				return $taken;
			}
		);

		self::assertCount( 1, $prepared );
		self::assertSame( 'ran-booster-documentation-published-releases', $prepared[0]['id'] );
		self::assertStringContainsString( 'An add-on guide is temporarily unavailable.', $prepared[0]['content'] );
		self::assert_omits_all( $prepared[0]['content'], array( 'Synthetic Core guide failure.', 'INJECTED_ADDON_MARKER' ) );
		self::assertSame(
			array(
				'[ran-booster] documentation section rendering failed {"source":"admin","step":"documentation_section_render","provider":"","exception_class":"RuntimeException","exception_code":"0"}',
			),
			$this->captured_log_lines()
		);
	}

	public function test_custom_chapters_fallback_and_throwing_filter_isolation(): void {
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_documentation_chapters'][] = static fn ( array $chapters ): array => array_merge(
			$chapters,
			array(
				array(
					'id'    => 'fixture-first',
					'title' => 'First <chapter>',
				),
				array(
					'id'    => 'bad id',
					'title' => 'Malformed title',
				),
				array(
					'id'    => 'core',
					'title' => 'Reserved core',
				),
			)
		);
		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array(
				self::doc_section( 'fixture-first-article', 'First article', '<p>First.</p>', array( 'chapter' => 'fixture-first' ) ),
				self::doc_section( 'ran-booster-documentation-chapter-fixture-first', 'Collision', '<p>Collision.</p>', array( 'chapter' => 'fixture-first' ) ),
				self::doc_section( 'fixture-fallback', 'Fallback', '<p>Fallback.</p>', array( 'chapter' => 'fixture-missing' ) ),
			)
		);

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = self::dom_xpath( $html );
		$this->extract_unique_ids( $xpath );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h3[@id="ran-booster-documentation-chapter-fixture-first-2"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//details[@id="ran-booster-documentation-chapter-fixture-first"])' ) );
		self::assert_omits_all( $html, array( '<chapter>', 'Malformed title', 'Reserved core' ) );
		self::assert_contains_all( $html, array( 'First &lt;chapter&gt;', 'id="fixture-fallback"' ) );

		$this->start_log_capture();
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_documentation_chapters'] = array(
			static function (): never {
				throw new \RuntimeException( 'chapter-filter-boom' );
			},
		);

		$isolated = $this->render_view( $this->provider_documentation() );
		self::assert_contains_all( $isolated, array( 'id="ran-booster-quick-start"', 'id="ran-booster-about"' ) );
		self::assertSame(
			array(
				'[ran-booster] documentation chapter filter failed {"source":"admin","step":"documentation_chapter_filter","event":"ran_booster_documentation_chapters","exception_class":"RuntimeException","exception_code":"0"}',
			),
			$this->captured_log_lines()
		);
	}

	public function test_migrator_contribution_ownership_and_failure_isolation(): void {
		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array(
				self::doc_section(
					'ran-booster-wp-pusher-migration',
					'Migrator guide',
					static function (): void {
						echo '<p id="nested-migration-anchor">Extension-owned guidance.</p>';
					}
				),
			)
		);
		$owned = $this->render_view( $this->provider_documentation() );
		self::assertSame( 1, substr_count( $owned, 'id="ran-booster-wp-pusher-migration"' ) );
		self::assertStringContainsString( 'Extension-owned guidance.', $owned );
		self::assert_omits_all( $owned, array( 'nested-migration-anchor', 'Read the Migrator guidance' ) );

		foreach ( array(
			'empty contribution'    => false,
			'throwing contribution' => true,
		) as $label => $throws ) {
			$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'] = array();
			$this->push_sections(
				'ran_booster_documentation_sections_before_about',
				array(
					self::doc_section(
						'ran-booster-wp-pusher-migration',
						'Migrator guide',
						static function () use ( $throws ): void {
							if ( $throws ) {
								throw new \RuntimeException( 'Synthetic guide failure.' );
							}
						}
					),
				)
			);
			$html = $this->render_view( $this->provider_documentation() );
			self::assertSame( ! $throws, str_contains( $html, 'Read the Migrator guidance' ), $label );
			self::assertSame( $throws, str_contains( $html, 'An add-on guide is temporarily unavailable.' ), $label );
			self::assertStringNotContainsString( 'Synthetic guide failure.', $html, $label );
		}
	}

	public function test_large_repository_archives_documents_unified_expanded_ceiling_and_activity_log_boundary(): void {
		$html = $this->render_view( $this->provider_documentation() );

		self::assert_contains_all(
			$html,
			array(
				'This site currently allows Git ZIP archives up to 50 MiB compressed and 200 MiB expanded.',
				'Booster derives a shared 4× expanded-content ceiling from this limit and applies it uniformly across both Branch packages and Published releases',
				'It does not set installed size or Activity log retention.',
				'published release inspection, installation and managed updates.',
			)
		);
		self::assert_omits_all(
			$html,
			array(
				'GitHub release inspection',
				'the release updater has separate expansion safeguards.',
				'installed size or History retention.',
			)
		);
	}

	/** @param list<array<string, mixed>> $added */
	private function push_sections( string $hook, array $added, bool $replace = false ): void {
		$GLOBALS['ran_booster_documentation_test_filters'][ $hook ][] = static fn ( array $sections ): array => $replace ? $added : array_merge( $sections, $added );
	}

	/**
	 * @param string|callable      $content
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function doc_section( string $id, string $summary, string|callable $content, array $extra = array() ): array {
		return array(
			'id'      => $id,
			'summary' => $summary,
			'content' => $content,
		) + $extra;
	}

	/** @return array<string, mixed> */
	private function gitlab_provider( string $label, string $summary, ?ProviderMetadata $metadata = null ): array {
		$entry = array(
			'code'            => 'gl',
			'label'           => $label,
			'setup_available' => false,
			'credentials'     => array(
				'summary' => $summary,
				'links'   => array(),
			),
			'webhook'         => null,
		);
		if ( null !== $metadata ) {
			$entry['metadata'] = $metadata;
		}

		return $entry;
	}

	/** @param list<string> $needles */
	private static function assert_ordered_substrings( string $html, array $needles ): void {
		$previous = -1;
		foreach ( $needles as $needle ) {
			$position = strpos( $html, $needle );
			self::assertIsInt( $position, 'Missing substring: ' . $needle );
			self::assertGreaterThan( $previous, $position, 'Out-of-order substring: ' . $needle );
			$previous = $position;
		}
	}

	/** @param list<array<string, mixed>> $provider_documentation Display-safe provider guidance. */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Included view template reads $provider_documentation from caller scope.
	private function render_view( array $provider_documentation ): string {
		$tabs                = array_map(
			static fn ( array $tab ): array => array(
				'key'   => $tab[0],
				'label' => $tab[1],
				'url'   => 'https://example.test/wp-admin/admin.php?page=' . $tab[2],
			),
			array(
				array( 'gh', 'GitHub', 'ran-booster&tab=gh' ),
				array( 'bb', 'Bitbucket', 'ran-booster&tab=bb' ),
				array( 'portability', 'Transporter', 'ran-booster-transporter' ),
				array( 'troubleshooting', 'Troubleshooting', 'ran-booster&tab=troubleshooting' ),
			)
		);
		$documentation_url   = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation';
		$documentation_scope = 'site';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/documentation.php';

		return (string) ob_get_clean();
	}

	/** @return list<string> */
	private function extract_unique_ids( \DOMXPath $xpath ): array {
		$seen     = array();
		$id_nodes = $xpath->query( '//*[@id]' );
		self::assertInstanceOf( \DOMNodeList::class, $id_nodes );

		foreach ( $id_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			$id = $node->getAttribute( 'id' );
			self::assertNotSame( '', $id );
			self::assertArrayNotHasKey( $id, $seen, 'Duplicate ID: ' . $id );
			$seen[ $id ] = true;
		}

		return array_keys( $seen );
	}

	private function webhook_management_controls(): RepositoryWebhookManagementControls {
		$plugin_repo = $this->createMock( PluginRepository::class );
		$theme_repo  = $this->createMock( ThemeRepository::class );
		$secrets     = new SecretsFile( '/unused/doc-view-test-secrets.php', array() );
		$controls    = new RepositoryWebhookManagementControls(
			new WebhookReadiness(
				$plugin_repo,
				$theme_repo,
				$secrets,
				$this->createMock( Database::class ),
				static fn (): bool => true,
				static fn (): string => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh'
			),
			new WebhookStateStore(
				static fn (): bool => true,
				static fn (): array => array(
					'exists' => false,
					'value'  => array(),
				)
			),
			$secrets,
			$this->createMock( AdminInteractionFacade::class ),
			new ProviderRegistry(
				array(
					new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ),
					new CompleteWebhookManagementCapabilityProvider( 'bb', 'Bitbucket' ),
				)
			),
			dirname( __DIR__, 2 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new ManagedPackageWebhookAuthorityResolver( $plugin_repo, $theme_repo )
		);
		$controls->register();

		return $controls;
	}

	/** @return list<array<string, mixed>> */
	private function provider_documentation(): array {
		return array(
			array(
				'metadata'        => new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ),
				'code'            => 'gh',
				'label'           => 'GitHub',
				'setup_available' => true,
				'credentials'     => array(
					'summary' => 'Public repositories need no token.',
					'links'   => array(
						array(
							'label' => 'GitHub token guidance',
							'url'   => 'https://docs.github.com/tokens?mode="safe"',
						),
					),
				),
				'webhook'         => array(
					'location'                   => 'Repository Settings → Webhooks',
					'event'                      => 'Just the push event',
					'documentation_url'          => 'https://docs.github.com/webhooks',
					'delivery_documentation_url' => 'https://docs.github.com/deliveries',
				),
			),
			array(
				'metadata'        => new ProviderMetadata( ProviderCode::parse( 'bb' ), 'Bitbucket', 'https://bitbucket.org/', 'Owner' ),
				'code'            => 'bb',
				'label'           => 'Bitbucket',
				'setup_available' => true,
				'credentials'     => array(
					'summary' => 'Use a workspace-scoped API token.',
					'links'   => array(
						array(
							'label' => 'Bitbucket API token guidance',
							'url'   => 'https://support.atlassian.com/api-tokens',
						),
					),
				),
				'webhook'         => array(
					'location'                   => 'Repository settings → Webhooks',
					'event'                      => 'Repository push',
					'documentation_url'          => 'https://support.atlassian.com/webhooks',
					'delivery_documentation_url' => 'https://support.atlassian.com/deliveries',
				),
			),
		);
	}
}
