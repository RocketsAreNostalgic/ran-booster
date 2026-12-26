<?php
/**
 * Compact security, sanitization, anchor-reservation, and filter-isolation tests for the Documentation view.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\Tests\Support\CapturesBoosterLog;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/DocumentationHookRenderer.php';

final class DocumentationViewTest extends TestCase {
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
		$documentation[] = array(
			'code'            => 'gl',
			'label'           => 'GitLab <script>alert(1)</script>',
			'setup_available' => false,
			'credentials'     => array(
				'summary' => 'Guidance <strong>pending</strong>.',
				'links'   => array(),
			),
			'webhook'         => null,
		);
		$received_meta   = null;
		$provider_filter = static function ( array $sections, string $url, string $scope, ?ProviderMetadata $meta ) use ( &$received_meta ): array {
			self::assertStringContainsString( 'tab=documentation', $url );
			self::assertSame( 'site', $scope );
			$received_meta = $meta;
			$sections[]    = array(
				'id'      => 'fixture-gh-guide',
				'summary' => 'Add-on <guide>',
				'content' => '<p>Guide <strong>content</strong><script>alert(1)</script><a href="https://example.test/a" target="_blank" rel="noopener noreferrer">Ext</a></p>',
			);

			return $sections;
		};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] = $provider_filter;
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_documentation_sections_after_provider_gh'][]         = $provider_filter;

		$html = $this->render_view( $documentation );

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<strong>pending</strong>', $html );
		self::assertStringNotContainsString( 'canary-secret', $html );
		self::assertStringContainsString( 'GitLab &lt;script&gt;alert(1)&lt;/script&gt; credentials and access', $html );
		self::assertStringContainsString( 'Guidance &lt;strong&gt;pending&lt;/strong&gt;.', $html );
		self::assertStringContainsString( 'Add-on &lt;guide&gt;', $html );
		self::assertStringContainsString( 'https://docs.github.com/tokens?mode=&quot;safe&quot;', $html );
		self::assertSame( substr_count( $html, 'target="_blank"' ), substr_count( $html, 'rel="noopener noreferrer"' ) );
		self::assertSame( $documentation[0]['metadata'], $received_meta );
	}

	public function test_reserved_anchors_and_duplicate_ids_cannot_be_hijacked_by_addons(): void {
		$reserved_ids = array(
			'ran-booster-requirements',
			'ran-booster-working-copies',
			'ran-booster-package-requirements',
			'ran-booster-connecting-packages',
			'ran-booster-about',
			'ran-booster-documentation-provider-bb',
			'ran-booster-documentation-heading',
			'ran-booster-documentation-index-heading',
			'ran-booster-webhook-cleanup',
			'ran-booster-documentation-webhook-gh',
			'ran-booster-fix-addon-paused',
		);

		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] = static function ( array $sections ) use ( $reserved_ids ): array {
			$sections[] = array(
				'id'      => 'first-open',
				'summary' => 'First open',
				'content' => '<p>First.</p>',
				'open'    => true,
			);
			$sections[] = array(
				'id'      => 'first-open',
				'summary' => 'Duplicate ignored',
				'content' => '<p>Ignored.</p>',
			);
			$sections[] = array(
				'id'      => 'second-open',
				'summary' => 'Second open',
				'content' => '<p>Second.</p>',
				'open'    => true,
			);
			foreach ( $reserved_ids as $id ) {
				$sections[] = array(
					'id'      => $id,
					'summary' => 'Hijack ' . $id,
					'content' => '<p>Hijack body ' . $id . '</p>',
				);
			}

			return $sections;
		};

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
	 * Verifies every anchor printed directly by views/documentation.php (excluding
	 * the intentional ran-booster-wp-pusher-migration fallback; filter-contributed
	 * Booster guides are outside this view's direct anchors) is reserved against add-ons.
	 */
	public function test_every_direct_documentation_view_id_except_migrator_fallback_is_reserved_against_addons(): void {
		$providers      = $this->provider_documentation();
		$baseline_html  = $this->render_view( $providers );
		$baseline_xpath = $this->create_xpath( $baseline_html );
		$baseline_ids   = $this->extract_unique_ids( $baseline_xpath );

		self::assertContains( 'ran-booster-wp-pusher-migration', $baseline_ids );
		self::assertStringContainsString( 'This storage belongs to this site', $baseline_html );
		self::assertStringContainsString( 'give this site its own folder', $baseline_html );
		self::assertSame( 1.0, $baseline_xpath->evaluate( 'count(//p[preceding-sibling::h4[1][@id="ran-booster-manual-storage-override"] and contains(., "If another site still uses this folder, copy the file and its lock instead, and leave the originals in place.")])' ) );

		$direct_view_reserved_ids = array_values(
			array_filter(
				$baseline_ids,
				static fn ( string $id ): bool => 'ran-booster-wp-pusher-migration' !== $id
			)
		);

		foreach (
			array(
				'ran-booster-documentation-heading',
				'ran-booster-documentation-index-heading',
				'ran-booster-manual-storage-override',
				'ran-booster-automatic-release-updates',
				'ran-booster-documentation-chapter-core',
				'ran-booster-documentation-chapter-provider-gh',
				'ran-booster-documentation-chapter-provider-bb',
				'ran-booster-documentation-chapter-reference',
				'ran-booster-documentation-provider-gh',
				'ran-booster-documentation-provider-bb',
				'ran-booster-documentation-webhook-gh',
				'ran-booster-documentation-webhook-bb',
				'ran-booster-fix-addon-paused',
				'ran-booster-about',
			) as $expected_id
		) {
			self::assertContains( $expected_id, $direct_view_reserved_ids, 'Expected direct Documentation view ID missing from baseline: ' . $expected_id );
		}

		$hijack_callback = static function ( string $source ) use ( $direct_view_reserved_ids ): callable {
			return static function ( array $sections ) use ( $direct_view_reserved_ids, $source ): array {
				foreach ( $direct_view_reserved_ids as $id ) {
					$sections[] = array(
						'id'      => $id,
						'summary' => 'INJECTED_ADDON_MARKER summary ' . $source . ' ' . $id,
						'content' => '<p>INJECTED_ADDON_MARKER body ' . $source . ' ' . $id . '</p>',
					);
				}

				return $sections;
			};
		};

		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] = $hijack_callback( 'provider_gh' );
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][]      = $hijack_callback( 'before_about' );

		$attacked_html  = $this->render_view( $providers );
		$attacked_xpath = $this->create_xpath( $attacked_html );
		$attacked_ids   = $this->extract_unique_ids( $attacked_xpath );

		self::assertStringNotContainsString( 'INJECTED_ADDON_MARKER', $attacked_html );
		self::assertSame( $baseline_ids, $attacked_ids );

		foreach (
			array(
				'ran-booster-documentation-chapter-core',
				'ran-booster-documentation-chapter-provider-gh',
				'ran-booster-documentation-chapter-provider-bb',
				'ran-booster-documentation-chapter-reference',
			) as $chapter_heading_id
		) {
			self::assertSame( 1.0, $attacked_xpath->evaluate( 'count(//*[@id="' . $chapter_heading_id . '"])' ) );
			self::assertSame( 0.0, $attacked_xpath->evaluate( 'count(//*[@id="' . $chapter_heading_id . '-2"])' ) );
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
	}

	public function test_custom_chapters_fallback_and_throwing_filter_isolation(): void {
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_documentation_chapters'][]                      = static fn ( array $chapters ): array => array_merge(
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
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] = static function ( array $sections ): array {
			$sections[] = array(
				'id'      => 'fixture-first-article',
				'summary' => 'First article',
				'content' => '<p>First.</p>',
				'chapter' => 'fixture-first',
			);
			$sections[] = array(
				'id'      => 'ran-booster-documentation-chapter-fixture-first',
				'summary' => 'Custom chapter heading collision',
				'content' => '<p>Collision article.</p>',
				'chapter' => 'fixture-first',
			);
			$sections[] = array(
				'id'      => 'fixture-fallback',
				'summary' => 'Fallback article',
				'content' => '<p>Fallback.</p>',
				'chapter' => 'fixture-missing',
			);

			return $sections;
		};

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );
		$this->extract_unique_ids( $xpath );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//h3[@id="ran-booster-documentation-chapter-fixture-first-2"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//details[@id="ran-booster-documentation-chapter-fixture-first"])' ) );
		self::assertStringNotContainsString( '<chapter>', $html );
		self::assertStringContainsString( 'First &lt;chapter&gt;', $html );
		self::assertStringNotContainsString( 'Malformed title', $html );
		self::assertStringNotContainsString( 'Reserved core', $html );
		self::assertStringContainsString( 'id="fixture-fallback"', $html );

		// Throwing chapter filter is isolated, logs structured metadata without raw message, and preserves core chapters.
		$this->start_log_capture();
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_documentation_chapters'] = array(
			static function (): never {
				throw new \RuntimeException( 'chapter-filter-boom' );
			},
		);

		$isolated = $this->render_view( $this->provider_documentation() );
		self::assertStringContainsString( 'id="ran-booster-quick-start"', $isolated );
		self::assertStringContainsString( 'id="ran-booster-about"', $isolated );
		self::assertSame(
			array(
				'[ran-booster] documentation chapter filter failed {"source":"admin","step":"documentation_chapter_filter","event":"ran_booster_documentation_chapters","exception_class":"RuntimeException","exception_code":"0"}',
			),
			$this->captured_log_lines()
		);
	}

	public function test_migrator_contribution_ownership_and_failure_isolation(): void {
		// 1. Valid contribution owns the anchor, strips nested IDs, and suppresses fallback.
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'] = array(
			static function ( array $sections ): array {
				$sections[] = array(
					'id'      => 'ran-booster-wp-pusher-migration',
					'summary' => 'Migrator guide',
					'content' => static function (): void {
						echo '<p id="nested-migration-anchor">Extension-owned guidance.</p>';
					},
				);
				return $sections;
			},
		);
		$owned = $this->render_view( $this->provider_documentation() );
		self::assertSame( 1, substr_count( $owned, 'id="ran-booster-wp-pusher-migration"' ) );
		self::assertStringContainsString( 'Extension-owned guidance.', $owned );
		self::assertStringNotContainsString( 'nested-migration-anchor', $owned );
		self::assertStringNotContainsString( 'Read the Migrator guidance', $owned );

		// 2. Empty contribution falls back; throwing callback keeps an unavailable notice without leaking exception text.
		foreach ( array( false, true ) as $throws ) {
			$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'] = array(
				static fn ( array $sections ): array => array_merge(
					$sections,
					array(
						array(
							'id'      => 'ran-booster-wp-pusher-migration',
							'summary' => 'Migrator guide',
							'content' => static function () use ( $throws ): void {
								if ( $throws ) {
									throw new \RuntimeException( 'Synthetic guide failure.' );
								}
							},
						),
					)
				),
			);
			$html = $this->render_view( $this->provider_documentation() );
			self::assertSame( ! $throws, str_contains( $html, 'Read the Migrator guidance' ) );
			self::assertSame( $throws, str_contains( $html, 'An add-on guide is temporarily unavailable.' ) );
			self::assertStringNotContainsString( 'Synthetic guide failure.', $html );
		}
	}

	public function test_static_copy_uses_the_plugin_text_domain(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
			'Quick start'               => 'Demarrage rapide',
			'%s credentials and access' => 'Identifiants et acces %s',
			'About Booster'             => 'A propos de Booster',
		);

		$fired_hooks = array();
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_after_provider_gh'][] = static function ( array $sections ) use ( &$fired_hooks ): array {
			$fired_hooks[] = 'ran_booster_documentation_sections_after_provider_gh';
			$sections[]    = array(
				'id'      => 'fixture-after-gh',
				'summary' => 'After GitHub section',
				'content' => '<p>Provider extension note.</p>',
			);

			return $sections;
		};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][]      = static function ( array $sections ) use ( &$fired_hooks ): array {
			$fired_hooks[] = 'ran_booster_documentation_sections_before_about';
			$sections[]    = array(
				'id'      => 'fixture-before-about',
				'summary' => 'Before About section',
				'content' => '<p>Global extension note.</p>',
			);

			return $sections;
		};

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );

		$summary_text = static function ( string $details_id ) use ( $xpath ): string {
			return trim( (string) $xpath->evaluate( 'string(//details[@id="' . $details_id . '"]/summary)' ) );
		};

		self::assertSame( 'Demarrage rapide', $summary_text( 'ran-booster-quick-start' ) );
		self::assertStringNotContainsString( 'Quick start', $html );
		self::assertSame( 'Identifiants et acces GitHub', $summary_text( 'ran-booster-documentation-provider-gh' ) );
		self::assertSame( 'Identifiants et acces Bitbucket', $summary_text( 'ran-booster-documentation-provider-bb' ) );
		self::assertStringNotContainsString( 'GitHub credentials and access', $html );
		self::assertSame( 'A propos de Booster', $summary_text( 'ran-booster-about' ) );
		self::assertStringNotContainsString( 'About Booster', $html );

		self::assertSame(
			array(
				'ran_booster_documentation_sections_after_provider_gh',
				'ran_booster_documentation_sections_before_about',
			),
			$fired_hooks
		);

		$positions = array(
			strpos( $html, 'id="ran-booster-documentation-provider-gh"' ),
			strpos( $html, 'id="fixture-after-gh"' ),
			strpos( $html, 'id="fixture-before-about"' ),
			strpos( $html, 'id="ran-booster-about"' ),
		);
		foreach ( $positions as $position ) {
			self::assertIsInt( $position );
		}
		self::assertLessThan( $positions[1], $positions[0] );
		self::assertLessThan( $positions[2], $positions[1] );
		self::assertLessThan( $positions[3], $positions[2] );
	}

	public function test_paused_addon_help_entry_renders_in_core_and_cannot_be_claimed_by_addons(): void {
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_documentation_sections_before_about'][] = static function ( array $sections ): array {
			$sections[] = array(
				'id'      => 'ran-booster-fix-addon-paused',
				'summary' => 'Add-on hijack paused entry',
				'content' => '<p>Add-on hijack paused body.</p>',
			);

			return $sections;
		};

		$html  = $this->render_view( $this->provider_documentation() );
		$xpath = $this->create_xpath( $html );

		$this->extract_unique_ids( $xpath );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//nav//a[@href="#ran-booster-fix-addon-paused"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-documentation-chapter-core"]//details[@id="ran-booster-fix-addon-paused"])' ) );
		self::assertSame(
			'When an add-on is paused',
			trim( (string) $xpath->evaluate( 'string(//details[@id="ran-booster-fix-addon-paused"]/summary)' ) )
		);
		$body = (string) $xpath->evaluate( 'string(//details[@id="ran-booster-fix-addon-paused"]/div)' );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//details[@id="ran-booster-fix-addon-paused"]//ol/li)' ) );
		self::assertStringContainsString( 'Your plugins and themes keep running, but Booster can’t update packages that need the add-on.', $body );
		self::assertStringContainsString( 'Update the plugin the notice names, under Plugins in WordPress.', $body );
		self::assertStringContainsString( 'If there is no update yet, wait for one. Don’t delete Booster to clear the notice, because that also deletes your saved credentials.', $body );
		self::assertStringNotContainsString( 'Booster → Extensions', $body );
		self::assertStringNotContainsString( 'Add-on hijack paused entry', $html );
		self::assertStringNotContainsString( 'Add-on hijack paused body.', $html );
	}

	/**
	 * @param list<array<string, mixed>> $provider_documentation Display-safe provider guidance.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The included production view reads these parameters as local template variables.
	private function render_view( array $provider_documentation ): string {
		$tabs                = array(
			array(
				'key'   => 'gh',
				'label' => 'GitHub',
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
			),
			array(
				'key'   => 'bb',
				'label' => 'Bitbucket',
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb',
			),
			array(
				'key'   => 'portability',
				'label' => 'Transporter',
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter',
			),
			array(
				'key'   => 'troubleshooting',
				'label' => 'Troubleshooting',
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
			),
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
