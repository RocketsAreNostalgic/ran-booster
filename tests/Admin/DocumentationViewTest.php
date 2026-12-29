<?php
/**
 * Compact security, sanitization, anchor-reservation, and filter-isolation tests for the Documentation view.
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
use RAN\Extension\ExtensionMetadata;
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
use RAN\Webhook\WebhookStateStore;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/DocumentationHookRenderer.php';
require_once dirname( __DIR__ ) . '/Support/WebhookManagementCapabilityProviders.php';

final class DocumentationViewTest extends TestCase {
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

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
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_documentation_sections_after_provider_gh'][]         = $provider_filter;

		$html = $this->render_view( $documentation );

		self::assertIsString( $received['url'] );
		self::assertStringContainsString( 'tab=documentation', $received['url'] );
		self::assertSame( 'site', $received['scope'] );
		self::assertSame( $documentation[0]['metadata'], $received['meta'] );
		self::assert_omits_all( $html, array( '<script>', '<strong>pending</strong>', 'canary-secret' ) );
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

	public function test_reserved_anchors_and_duplicate_ids_cannot_be_hijacked_by_addons(): void {
		$reserved_ids = array(
			'ran-booster-requirements',
			'ran-booster-working-copies',
			'ran-booster-package-requirements',
			'ran-booster-release-requirements',
			'ran-booster-skipped-releases',
			'ran-booster-release-runtime',
			'ran-booster-deployment-recovery',
			'ran-booster-connecting-packages',
			'ran-booster-about',
			'ran-booster-documentation-provider-bb',
			'ran-booster-documentation-heading',
			'ran-booster-documentation-index-heading',
			'ran-booster-webhook-cleanup',
			'ran-booster-documentation-webhook-gh',
			'ran-booster-fix-addon-paused',
			'ran-booster-documentation-published-releases',
			'ran-booster-repository-webhook-management-guide-gh',
			'ran-booster-repository-webhook-management-guide-bb',
		);

		$added = array(
			self::doc_section( 'first-open', 'First open', '<p>First.</p>', array( 'open' => true ) ),
			self::doc_section( 'first-open', 'Duplicate ignored', '<p>Ignored.</p>' ),
			self::doc_section( 'second-open', 'Second open', '<p>Second.</p>', array( 'open' => true ) ),
		);
		foreach ( $reserved_ids as $id ) {
			$added[] = self::doc_section( $id, 'Hijack ' . $id, '<p>Hijack body ' . $id . '</p>' );
		}
		$this->push_sections( 'ran_booster_documentation_sections_before_about', $added );

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );

		// Only the first requested add-on disclosure opens, and no duplicate IDs exist anywhere in the DOM.
		$open = $xpath->query( '//details[@name="ran-booster-documentation"][@open]' );
		self::assertInstanceOf( \DOMNodeList::class, $open );
		self::assertCount( 1, $open );
		self::assertInstanceOf( \DOMElement::class, $open->item( 0 ) );
		self::assertSame( 'first-open', $open->item( 0 )->getAttribute( 'id' ) );
		self::assertStringNotContainsString( 'Duplicate ignored', $html );

		foreach ( $reserved_ids as $id ) {
			self::assertStringNotContainsString( 'Hijack ' . $id, $html, $id );
		}

		$this->extract_unique_ids( $xpath );
	}

	/**
	 * Structural guard: every anchor printed by views/documentation.php — both direct view
	 * anchors and Core filter-contributed Release Management / Webhook Management guides
	 * (excluding the intentional ran-booster-wp-pusher-migration fallback) — must stay
	 * reserved against external add-on hijacking, mutation, or cross-hook squatting.
	 */
	public function test_every_documentation_view_id_including_core_filter_guides_is_reserved_against_addons(): void {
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
		$baseline_html  = $this->render_view( $providers );
		$baseline_xpath = $this->create_xpath( $baseline_html );
		$baseline_ids   = $this->extract_unique_ids( $baseline_xpath );

		self::assertContains( 'ran-booster-wp-pusher-migration', $baseline_ids );
		self::assert_contains_all( $baseline_html, array( 'This storage belongs to this site', 'give this site its own folder' ) );
		self::assertSame(
			1.0,
			$baseline_xpath->evaluate( 'count(//p[preceding-sibling::h4[1][@id="ran-booster-manual-storage-override"] and contains(., "If another site still uses this folder, copy the file and its lock instead, and leave the originals in place.")])' )
		);

		$chapter_heading_ids = array(
			'ran-booster-documentation-chapter-core',
			'ran-booster-documentation-chapter-provider-gh',
			'ran-booster-documentation-chapter-provider-bb',
			'ran-booster-documentation-chapter-provider-gl',
			'ran-booster-documentation-chapter-reference',
		);
		$core_filter_guides  = array(
			'ran-booster-documentation-published-releases' => array(
				'ran-booster-documentation-chapter-reference',
				'Releases',
				'Published release management lets an eligible Booster-managed plugin or theme follow exact uploaded release ZIPs',
			),
			'ran-booster-repository-webhook-management-guide-gh' => array(
				'ran-booster-documentation-chapter-provider-gh',
				'GitHub webhook management',
				'Booster can set up, validate and remove one GitHub webhook per managed repository',
			),
			'ran-booster-repository-webhook-management-guide-bb' => array(
				'ran-booster-documentation-chapter-provider-bb',
				'Bitbucket webhook management',
				null,
			),
		);
		$expected_ids        = array_merge(
			$chapter_heading_ids,
			array_keys( $core_filter_guides ),
			array(
				'ran-booster-documentation-heading',
				'ran-booster-documentation-index-heading',
				'ran-booster-manual-storage-override',
				'ran-booster-automatic-release-updates',
				'ran-booster-documentation-provider-gh',
				'ran-booster-documentation-provider-bb',
				'ran-booster-documentation-provider-gl',
				'ran-booster-documentation-webhook-gh',
				'ran-booster-documentation-webhook-bb',
				'ran-booster-fix-addon-paused',
				'ran-booster-about',
			)
		);
		foreach ( $expected_ids as $expected_id ) {
			self::assertContains( $expected_id, $baseline_ids, 'Expected Documentation view ID missing from baseline: ' . $expected_id );
		}
		foreach ( array_keys( $core_filter_guides ) as $core_filter_id ) {
			self::assertSame( 1.0, $baseline_xpath->evaluate( 'count(//nav//a[@href="#' . $core_filter_id . '"])' ), 'Missing nav link for Core filter guide: ' . $core_filter_id );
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
			static fn ( string $id ): array => self::doc_section(
				$id,
				'INJECTED_ADDON_MARKER ' . $phase . ' ' . $source . ' ' . $id,
				'<p>INJECTED_ADDON_MARKER ' . $phase . ' body ' . $source . ' ' . $id . '</p>'
			),
			$reserved_targets
		);

		// 1. Pre-Core hijacking + post-Core mutation/deletion attack, with legitimate add-ons preserved.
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
			array_merge( $hijack_sections( 'post', 'after_gh' ), array( self::doc_section( 'fixture-legit-gh-guide', 'Legitimate GitHub add-on guide', '<p>Legitimate GitHub add-on content.</p>' ) ) ),
			true
		);
		$this->push_sections( 'ran_booster_documentation_sections_after_provider_bb', $hijack_sections( 'post', 'after_bb' ), true );
		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array_merge( $hijack_sections( 'post', 'before_about' ), array( self::doc_section( 'fixture-legit-global-guide', 'Legitimate global add-on guide', '<p>Legitimate global add-on content.</p>' ) ) ),
			true
		);

		$attacked_html  = $this->render_view( $providers );
		$attacked_xpath = $this->create_xpath( $attacked_html );
		$attacked_ids   = $this->extract_unique_ids( $attacked_xpath );

		self::assertStringNotContainsString( 'INJECTED_ADDON_MARKER', $attacked_html );
		self::assertNotContains( 'ran-booster-repository-webhook-management-guide-gl', $attacked_ids );
		self::assertSame( array(), array_diff( $baseline_ids, $attacked_ids ) );
		self::assertSame(
			array( 'fixture-legit-gh-guide', 'fixture-legit-global-guide' ),
			array_values( array_diff( $attacked_ids, $baseline_ids ) )
		);

		foreach ( $chapter_heading_ids as $chapter_heading_id ) {
			self::assertSame( 1.0, $attacked_xpath->evaluate( 'count(//*[@id="' . $chapter_heading_id . '"])' ), $chapter_heading_id );
			self::assertSame( 0.0, $attacked_xpath->evaluate( 'count(//*[@id="' . $chapter_heading_id . '-2"])' ), $chapter_heading_id . '-2' );
		}

		$labelled_nodes = $attacked_xpath->query( '//*[@aria-labelledby]' );
		self::assertInstanceOf( \DOMNodeList::class, $labelled_nodes );
		self::assertGreaterThan( 0, $labelled_nodes->length );
		foreach ( $labelled_nodes as $labelled_node ) {
			self::assertInstanceOf( \DOMElement::class, $labelled_node );
			$target_id = $labelled_node->getAttribute( 'aria-labelledby' );
			self::assertSame( 1.0, $attacked_xpath->evaluate( 'count(//*[@id="' . $target_id . '"])' ), 'Broken aria-labelledby target: ' . $target_id );
		}

		$focus_targets = $attacked_xpath->query( '//details[@id] | //h4[@id]' );
		self::assertInstanceOf( \DOMNodeList::class, $focus_targets );
		self::assertGreaterThan( 0, $focus_targets->length );
		foreach ( $focus_targets as $focus_target ) {
			self::assertInstanceOf( \DOMElement::class, $focus_target );
			self::assertSame( '-1', $focus_target->getAttribute( 'tabindex' ), 'Missing tabindex="-1" on anchor target: ' . $focus_target->getAttribute( 'id' ) );
		}

		// Authentic Core filter guides still render in their owning chapters alongside legitimate add-ons.
		foreach ( $core_filter_guides as $guide_id => [ $chapter_id, $expected_summary, $expected_body ] ) {
			self::assertSame( 1.0, $attacked_xpath->evaluate( 'count(//section[@aria-labelledby="' . $chapter_id . '"]//details[@id="' . $guide_id . '"])' ), $guide_id );
			self::assertSame( $expected_summary, trim( (string) $attacked_xpath->evaluate( 'string(//details[@id="' . $guide_id . '"]/summary)' ) ), $guide_id );
			if ( null !== $expected_body ) {
				self::assertStringContainsString( $expected_body, (string) $attacked_xpath->evaluate( 'string(//details[@id="' . $guide_id . '"]/div)' ), $guide_id );
			}
		}
		self::assert_contains_all( $attacked_html, array( 'Legitimate GitHub add-on content.', 'Legitimate global add-on content.' ) );

		// 2. Callback priority ordering is preserved when non-mutating add-ons run before and after Core.
		$GLOBALS['ran_booster_documentation_test_filters'] = array();
		$this->push_sections(
			'ran_booster_documentation_sections_after_provider_gh',
			array_merge( array( self::doc_section( 'fixture-before-core-gh', 'Before Core GitHub guide', '<p>Before Core GitHub.</p>' ) ), $hijack_sections( 'pre', 'order_before_gh' ) )
		);
		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array_merge( array( self::doc_section( 'fixture-before-core-global', 'Before Core global guide', '<p>Before Core global.</p>' ) ), $hijack_sections( 'pre', 'order_before_global' ) )
		);
		$register_core_filters();
		$this->push_sections( 'ran_booster_documentation_sections_after_provider_gh', array( self::doc_section( 'fixture-after-core-gh', 'After Core GitHub guide', '<p>After Core GitHub.</p>' ) ) );
		$this->push_sections( 'ran_booster_documentation_sections_before_about', array( self::doc_section( 'fixture-after-core-global', 'After Core global guide', '<p>After Core global.</p>' ) ) );

		$ordered_html = $this->render_view( $providers );
		self::assertStringNotContainsString( 'INJECTED_ADDON_MARKER', $ordered_html );
		foreach (
			array(
				array( 'fixture-before-core-gh', 'ran-booster-repository-webhook-management-guide-gh', 'fixture-after-core-gh' ),
				array( 'fixture-before-core-global', 'ran-booster-documentation-published-releases', 'fixture-after-core-global' ),
			) as $triplet
		) {
			self::assert_ordered_substrings( $ordered_html, array_map( static fn ( string $id ): string => 'href="#' . $id . '"', $triplet ) );
			self::assert_ordered_substrings( $ordered_html, array_map( static fn ( string $id ): string => 'id="' . $id . '"', $triplet ) );
		}

		// 3. Direct calls outside the view do not leak stale Core snapshots into a render without those filters.
		$release_controls->filter_documentation_sections( array(), 'https://example.test/docs', 'site' );
		$webhook_controls->documentation_sections( array(), 'gh', 'GitHub' );
		$GLOBALS['ran_booster_documentation_test_filters'] = array();

		$unregistered_ids = $this->extract_unique_ids( $this->create_xpath( $this->render_view( $providers ) ) );
		self::assertNotContains( 'ran-booster-documentation-published-releases', $unregistered_ids );
		self::assertNotContains( 'ran-booster-repository-webhook-management-guide-gh', $unregistered_ids );
	}

	public function test_throwing_core_documentation_guide_logs_and_renders_unavailable_fallback(): void {
		$this->start_log_capture();
		$core_snapshot = null;
		$renderer      = new DocumentationHookRenderer();

		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array( self::doc_section( 'ran-booster-documentation-published-releases', 'INJECTED_ADDON_MARKER hijack', '<p>INJECTED_ADDON_MARKER hijack body.</p>' ) )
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
		self::assertSame( 'Releases', $prepared[0]['summary'] );
		self::assertStringContainsString( 'An add-on guide is temporarily unavailable. Check plugin compatibility and the error log.', $prepared[0]['content'] );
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
				self::doc_section( 'ran-booster-documentation-chapter-fixture-first', 'Custom chapter heading collision', '<p>Collision article.</p>', array( 'chapter' => 'fixture-first' ) ),
				self::doc_section( 'fixture-fallback', 'Fallback article', '<p>Fallback.</p>', array( 'chapter' => 'fixture-missing' ) ),
			)
		);

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );
		$this->extract_unique_ids( $xpath );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h3[@id="ran-booster-documentation-chapter-fixture-first-2"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//details[@id="ran-booster-documentation-chapter-fixture-first"])' ) );
		self::assert_omits_all( $html, array( '<chapter>', 'Malformed title', 'Reserved core' ) );
		self::assert_contains_all( $html, array( 'First &lt;chapter&gt;', 'id="fixture-fallback"' ) );

		// Throwing chapter filter is isolated, logs structured metadata without raw message, and preserves core chapters.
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
		// 1. Valid contribution owns the anchor, strips nested IDs, and suppresses fallback.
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

		// 2. Empty contribution falls back; throwing callback keeps an unavailable notice without leaking exception text.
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

	public function test_static_copy_uses_the_plugin_text_domain(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
			'Quick start'               => 'Demarrage rapide',
			'%s credentials and access' => 'Identifiants et acces %s',
			'About Booster'             => 'A propos de Booster',
		);

		$fired_hooks = array();
		foreach (
			array(
				'ran_booster_documentation_sections_after_provider_gh' => self::doc_section( 'fixture-after-gh', 'After GitHub section', '<p>Provider extension note.</p>' ),
				'ran_booster_documentation_sections_before_about'      => self::doc_section( 'fixture-before-about', 'Before About section', '<p>Global extension note.</p>' ),
			) as $hook => $section
		) {
			$GLOBALS['ran_booster_documentation_test_filters'][ $hook ][] = static function ( array $sections ) use ( &$fired_hooks, $hook, $section ): array {
				$fired_hooks[] = $hook;
				$sections[]    = $section;

				return $sections;
			};
		}

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );

		foreach (
			array(
				'ran-booster-quick-start'               => 'Demarrage rapide',
				'ran-booster-documentation-provider-gh' => 'Identifiants et acces GitHub',
				'ran-booster-documentation-provider-bb' => 'Identifiants et acces Bitbucket',
				'ran-booster-about'                     => 'A propos de Booster',
			) as $details_id => $expected_summary
		) {
			self::assertSame( $expected_summary, trim( (string) $xpath->evaluate( 'string(//details[@id="' . $details_id . '"]/summary)' ) ), $details_id );
		}
		self::assert_omits_all( $html, array( 'Quick start', 'GitHub credentials and access', 'About Booster' ) );
		self::assertSame(
			array(
				'ran_booster_documentation_sections_after_provider_gh',
				'ran_booster_documentation_sections_before_about',
			),
			$fired_hooks
		);
		self::assert_ordered_substrings(
			$html,
			array(
				'id="ran-booster-documentation-provider-gh"',
				'id="fixture-after-gh"',
				'id="fixture-before-about"',
				'id="ran-booster-about"',
			)
		);
	}

	public function test_paused_addon_help_entry_renders_in_core_and_cannot_be_claimed_by_addons(): void {
		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array( self::doc_section( 'ran-booster-fix-addon-paused', 'Add-on hijack paused entry', '<p>Add-on hijack paused body.</p>' ) )
		);

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );

		$this->extract_unique_ids( $xpath );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//nav//a[@href="#ran-booster-fix-addon-paused"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-documentation-chapter-core"]//details[@id="ran-booster-fix-addon-paused"])' ) );
		self::assertSame( 'When an add-on is paused', trim( (string) $xpath->evaluate( 'string(//details[@id="ran-booster-fix-addon-paused"]/summary)' ) ) );
		$body = (string) $xpath->evaluate( 'string(//details[@id="ran-booster-fix-addon-paused"]/div)' );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//details[@id="ran-booster-fix-addon-paused"]//ol/li)' ) );
		self::assert_contains_all(
			$body,
			array(
				'Your plugins and themes keep running, but Booster can’t update packages that need the add-on.',
				'Update the plugin the notice names, under Plugins in WordPress.',
				'If there is no update yet, wait for one. Don’t delete Booster to clear the notice, because that also deletes your saved credentials.',
			)
		);
		self::assertStringNotContainsString( 'Booster → Extensions', $body );
		self::assert_omits_all( $html, array( 'Add-on hijack paused entry', 'Add-on hijack paused body.' ) );
	}

	public function test_deployment_recovery_article_covers_unconfirmed_deployments_and_maintenance(): void {
		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );

		self::assertSame( 'When a deployment stops part-way', trim( (string) $xpath->evaluate( 'string(//h4[@id="ran-booster-deployment-recovery"])' ) ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//h4[@id="ran-booster-deployment-recovery"]/following-sibling::ol[1]/li)' ) );
		$lead  = (string) $xpath->evaluate( 'string(//h4[@id="ran-booster-deployment-recovery"]/following-sibling::p[1])' );
		$steps = (string) $xpath->evaluate( 'string(//h4[@id="ran-booster-deployment-recovery"]/following-sibling::ol[1])' );
		self::assert_contains_all(
			$lead,
			array(
				'Needs attention (Branch deployments) or Unconfirmed (Releases updates)',
				'there is no retry block to clear and only the first two steps apply.',
			)
		);
		self::assertStringNotContainsString( 'Needs attention (unconfirmed)', $lead );
		self::assert_contains_all(
			$steps,
			array(
				'Open Plugins or Themes in WordPress',
				'expected version',
				'activation state',
				'for a Needs attention Branch deployment, Booster’s Reinstall stays blocked until you allow a retry',
				'.maintenance',
				'For a Needs attention Branch deployment',
				'switch it to Manual first',
				'Last activity → View details',
				'Allow retry',
				'This only clears the block; it does not change package files or replay missed pushes.',
			)
		);
		self::assertContains( 'ran-booster-deployment-recovery', $this->extract_unique_ids( $xpath ) );
	}

	public function test_add_on_chapter_icons_resolve_extension_metadata_by_slug_or_chapter_id(): void {
		$explicit_extension = new ExtensionMetadata(
			icon_paths: array( 'M2 2h20v20H2z' ),
			primary_color: '#1868db'
		);
		$id_match_extension = new ExtensionMetadata(
			icon_paths: null,
			primary_color: '#428bca'
		);

		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_documentation_chapters'][] = static fn ( array $chapters ): array => array_merge(
			$chapters,
			array(
				array(
					'id'          => 'explicit-guides',
					'title'       => 'Explicit slug chapter',
					'add_on_slug' => 'ran-booster-explicit',
				),
				array(
					'id'    => 'ran-booster-id-match',
					'title' => 'ID match chapter',
				),
				array(
					'id'    => 'unmatched-guides',
					'title' => 'Unmatched chapter',
				),
			)
		);
		$this->push_sections(
			'ran_booster_documentation_sections_before_about',
			array(
				self::doc_section( 'explicit-article', 'Explicit article', '<p>Explicit.</p>', array( 'chapter' => 'explicit-guides' ) ),
				self::doc_section( 'id-match-article', 'ID match article', '<p>ID match.</p>', array( 'chapter' => 'ran-booster-id-match' ) ),
				self::doc_section( 'unmatched-article', 'Unmatched article', '<p>Unmatched.</p>', array( 'chapter' => 'unmatched-guides' ) ),
			)
		);

		$html = $this->render_view(
			$this->provider_documentation(),
			array(
				'ran-booster-explicit' => $explicit_extension,
				'ran-booster-id-match' => $id_match_extension,
			)
		);

		self::assert_contains_all(
			$html,
			array(
				\RAN\Admin\Component\AdminIcon::extension_markup( $explicit_extension, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 14, true ),
				\RAN\Admin\Component\AdminIcon::extension_markup( $explicit_extension, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 16, true ),
				\RAN\Admin\Component\AdminIcon::extension_markup( $id_match_extension, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 14, true ),
				\RAN\Admin\Component\AdminIcon::extension_markup( $id_match_extension, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 16, true ),
				\RAN\Admin\Component\AdminIcon::extension_markup( null, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 14, true ),
				\RAN\Admin\Component\AdminIcon::extension_markup( null, \RAN\Admin\Component\AdminIcon::FALLBACK_ADDON, 'ran-booster-icon--muted', 16, true ),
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

	/**
	 * @param list<array<string, mixed>>       $provider_documentation Display-safe provider guidance.
	 * @param array<string, ExtensionMetadata> $add_on_extensions      Registered add-on ExtensionMetadata keyed by slug.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included production view reads these parameters as local template variables.
	private function render_view( array $provider_documentation, array $add_on_extensions = array() ): string {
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

	private function create_xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new \DOMXPath( $document );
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
					'summary' => 'Public repositories need no token. Private repositories need Contents: Read.',
					'links'   => array(
						array(
							'label' => 'GitHub token guidance',
							'url'   => 'https://docs.github.com/tokens?mode="safe"',
						),
					),
				),
				'webhook'         => array(
					'location'                   => 'Repository Settings → Webhooks → Add webhook',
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
					'summary' => 'Use a workspace-scoped API token with read:repository:bitbucket.',
					'links'   => array(
						array(
							'label' => 'Bitbucket API token guidance',
							'url'   => 'https://support.atlassian.com/api-tokens',
						),
					),
				),
				'webhook'         => array(
					'location'                   => 'Repository settings → Webhooks → Add webhook',
					'event'                      => 'Repository push',
					'documentation_url'          => 'https://support.atlassian.com/webhooks',
					'delivery_documentation_url' => 'https://support.atlassian.com/deliveries',
				),
			),
		);
	}
}
