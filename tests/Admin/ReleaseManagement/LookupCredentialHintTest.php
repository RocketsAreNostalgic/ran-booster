<?php
/**
 * Unit tests for lookup-credential hints and prospective release failure metadata projection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\ReleaseManagement\ReleaseDiagnosticPresenter;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture;
use RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

/** The anonymous rate-limit hint reaches every release lookup surface once, with one wording and a safe link. */
final class LookupCredentialHintTest extends TestCase {
	private const TEXT = 'A dedicated lookup credential helps avoid rate limits.';
	private const LINK = 'Choose a lookup credential';
	private const CARD = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh#ran-booster-public-lookup-profile-region';

	#[Before]
	public function reset_word_press(): void {
		ReleaseManagementFixture::reset_word_press();
	}

	private function links( string $registered = 'gh' ): ProviderTabLinks {
		return new ProviderTabLinks(
			static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry( array( new ExternalFixtureProvider( $registered ) ) ) )
		);
	}

	public function test_the_shared_hint_links_to_the_current_providers_lookup_card(): void {
		$expected = array(
			'text' => self::TEXT,
			'link' => self::LINK,
			'url'  => self::CARD,
		);

		self::assertSame(
			$expected,
			ProviderTabLinks::lookup_hint( $this->links(), 'https://example.test/wp-admin/admin.php', 'gh' )
		);
		self::assertSame(
			$expected,
			ProviderTabLinks::lookup_hint( null, 'https://example.test/wp-admin/admin.php', 'gh' )
		);
	}

	public function test_the_hint_link_falls_back_to_overview_without_the_card_anchor_when_the_provider_tab_is_unavailable(): void {
		self::assertSame(
			array(
				'text' => self::TEXT,
				'link' => 'Open Booster Overview',
				'url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
			),
			ProviderTabLinks::lookup_hint( $this->links( 'bb' ), 'https://example.test/wp-admin/admin.php', 'gh' )
		);
	}

	public function test_the_presenter_renders_provider_settings_when_available_and_booster_overview_on_fallback(): void {
		$provider_hint = ProviderTabLinks::lookup_hint( $this->links(), 'https://example.test/wp-admin/admin.php', 'gh' );
		self::assertSame(
			' Or choose a dedicated lookup credential in <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh#ran-booster-public-lookup-profile-region">provider settings</a>.',
			ReleaseDiagnosticPresenter::lookup_hint_html( $provider_hint )
		);

		$overview_hint = ProviderTabLinks::lookup_hint( $this->links( 'bb' ), 'https://example.test/wp-admin/admin.php', 'gh' );
		$overview_html = ReleaseDiagnosticPresenter::lookup_hint_html( $overview_hint );
		self::assertSame(
			' Or open <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview">Booster Overview</a> to manage lookup credentials.',
			$overview_html
		);
		self::assertStringNotContainsString( 'provider settings', $overview_html );
		self::assertStringNotContainsString( 'in Open Booster Overview', $overview_html );

		// Escapes special URL characters, ignores untrusted link markup, and rejects empty inputs.
		$escaped = ReleaseDiagnosticPresenter::lookup_hint_html(
			array(
				'url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview&x="a"',
				'link' => '<b>ignored</b>',
			)
		);
		self::assertSame(
			' Or open <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview&amp;x=&quot;a&quot;">Booster Overview</a> to manage lookup credentials.',
			$escaped
		);
		self::assertSame( '', ReleaseDiagnosticPresenter::lookup_hint_html( null ) );
		self::assertSame( '', ReleaseDiagnosticPresenter::lookup_hint_html( array( 'url' => '' ) ) );
	}

	public function test_the_release_track_card_listing_carries_the_hint_for_an_anonymous_rate_limit_only(): void {
		$tracking                                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->anonymous_rate_limit_provider = 'gh';
		$controls                                = ReleaseManagementFixture::controls( $tracking, links: $this->links() );

		$outcome = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request() );

		self::assertSame( 'unable_to_check', $outcome['code'] );
		self::assertFalse( $outcome['successful'] );
		self::assertSame(
			array(
				'lookup_hint' => array(
					'text' => self::TEXT,
					'link' => self::LINK,
					'url'  => self::CARD,
				),
			),
			$outcome['data']
		);

		// An unrelated outage, or a lookup or package credential already in use, reports no provider.
		$tracking->anonymous_rate_limit_provider = null;
		$outcome                                 = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request() );

		self::assertSame( 'unable_to_check', $outcome['code'] );
		self::assertSame( array(), $outcome['data'] );

		$tracking->lookup_rate_limited = true;
		$outcome                       = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request() );
		self::assertSame(
			array(
				'rejection_reason' => 'rate_limited',
				'rate_limit'       => array(
					'provider' => 'GitHub',
					'retry_at' => null,
				),
			),
			$outcome['data']
		);
	}

	public function test_selected_release_review_distinguishes_credentialed_and_anonymous_rate_limits_from_other_failures(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$status                         = ReleaseManagementFixture::status( 'release_asset', $type );
			$tracking                       = new ReleaseTrackingFacadeDouble( $status );
			$controls                       = ReleaseManagementFixture::controls( $tracking, links: $this->links() );
			$request                        = array(
				'expected_type'            => $type,
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => '3',
				'release_channel'          => 'stable',
				'release_id'               => '11',
				'release_tag'              => 'v1.0.0',
				'_wpnonce'                 => 'nonce-for-release-tracking-inspect_candidate-' . $type . '-' . $status->identifier() . '-3-stable',
			);
			$tracking->candidate_inspection = new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'example', reason_code: 'rate_limited' );
			foreach ( array( 'gh', null ) as $provider ) {
				$tracking->anonymous_rate_limit_provider = $provider;
				$outcome                                 = $controls->process_managed_browser_request( 'inspect_candidate', $request );
				self::assertSame( 'unable_to_check', $outcome['code'] );
				self::assertFalse( $outcome['successful'] );
				self::assertSame( 'rate_limited', $outcome['data']['rejection_reason'] );
				self::assertSame( null === $provider ? null : self::CARD, $outcome['data']['lookup_hint']['url'] ?? null );
				self::assertArrayNotHasKey( 'rate_limited_provider', $outcome['data'] );
			}
			$tracking->candidate_inspection = null;
			self::assertSame( array(), $controls->process_managed_browser_request( 'inspect_candidate', $request )['data'] );
		}
	}

	public function test_the_release_track_card_hint_follows_a_hidden_provider_tab_to_overview(): void {
		$tracking                                = new ReleaseTrackingFacadeDouble( ReleaseManagementFixture::status( 'release_asset' ) );
		$tracking->anonymous_rate_limit_provider = 'gh';
		$controls                                = ReleaseManagementFixture::controls( $tracking, links: $this->links( 'bb' ) );

		$outcome = $controls->process_managed_browser_request( 'list_candidates', $this->managed_request() );

		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $outcome['data']['lookup_hint']['url'] );
	}

	public function test_the_add_releases_listing_carries_the_hint_for_an_anonymous_rate_limit_only(): void {
		$result   = ProspectiveReleaseResult::failure( 'unable_to_check', array( 'rate_limited_provider' => 'gh' ) );
		$controls = ReleaseManagementFixture::controls(
			read_candidates: static function () use ( &$result ): ProspectiveReleaseResult {
				return $result;
			},
			links: $this->links()
		);

		$outcome = $controls->process_prospective_request( 'list_candidates', $this->prospective_request() );

		self::assertSame( 'unable_to_check', $outcome['code'] );
		self::assertSame( self::CARD, $outcome['data']['lookup_hint']['url'] );
		self::assertSame( self::TEXT, $outcome['data']['lookup_hint']['text'] );
		self::assertArrayNotHasKey( 'rate_limited_provider', $outcome['data'] );

		// No marker: an unrelated outage or a credential already in use.
		$result  = ProspectiveReleaseResult::failure( 'unable_to_check' );
		$outcome = $controls->process_prospective_request( 'list_candidates', $this->prospective_request() );
		self::assertSame( 'unable_to_check', $outcome['code'] );
		self::assertSame( array(), $outcome['data'] );

		// A marker is honoured only for an unable-to-check failure and a well-formed provider code.
		foreach (
			array(
				ProspectiveReleaseResult::failure( 'no_releases', array( 'rate_limited_provider' => 'gh' ) ),
				ProspectiveReleaseResult::failure( 'unable_to_check', array( 'rate_limited_provider' => 'GH <script>' ) ),
				ProspectiveReleaseResult::failure( 'unable_to_check', array( 'rate_limited_provider' => 7 ) ),
				ProspectiveReleaseResult::failure( 'unable_to_check', array( 'provider_failure' => 'made_up_reason' ) ),
			) as $result
		) {
			$outcome = $controls->process_prospective_request( 'list_candidates', $this->prospective_request() );
			self::assertSame( array(), $outcome['data'] );
		}

		// Closed provider_failure reasons survive prospective listing normalization cleanly.
		$result  = ProspectiveReleaseResult::failure( 'unable_to_check', array( 'provider_failure' => 'credential_rejected' ) );
		$outcome = $controls->process_prospective_request( 'list_candidates', $this->prospective_request() );
		self::assertSame( 'unable_to_check', $outcome['code'] );
		self::assertSame( array( 'provider_failure' => 'credential_rejected' ), $outcome['data'] );
	}

	public function test_the_add_releases_listing_keeps_the_retry_time_when_the_label_is_unusable(): void {
		$label    = str_repeat( 'L', 160 );
		$result   = ProspectiveReleaseResult::failure( 'unable_to_check' );
		$controls = ReleaseManagementFixture::controls(
			read_candidates: static function () use ( &$result ): ProspectiveReleaseResult {
				return $result;
			},
			links: $this->links()
		);

		foreach (
			array(
				'a 65-character label'    => array( str_repeat( 'L', 65 ), str_repeat( 'L', 65 ) ),
				'the contract maximum'    => array( $label, $label ),
				'over the maximum'        => array( $label . 'L', '' ),
				'a control character'     => array( "Git\nHub", '' ),
				'markup, written as text' => array( 'Git <b>Hub</b>', 'Git <b>Hub</b>' ),
				'no label'                => array( 7, '' ),
			) as $name => [ $given, $kept ]
		) {
			$result  = ProspectiveReleaseResult::failure(
				'unable_to_check',
				array(
					'rate_limit' => array(
						'provider' => $given,
						'retry_at' => 1_800_000_000,
					),
				)
			);
			$outcome = $controls->process_prospective_request( 'list_candidates', $this->prospective_request() );
			self::assertSame(
				array(
					'provider' => $kept,
					'retry_at' => 1_800_000_000,
				),
				$outcome['data']['rate_limit'] ?? null,
				$name
			);
		}
	}

	/** @return array<string,string> */
	private function managed_request(): array {
		return array(
			'expected_type'            => 'plugin',
			'expected_identifier'      => 'example/example.php',
			'expected_source_revision' => '3',
			'release_channel'          => 'stable',
			'_wpnonce'                 => 'nonce-for-release-tracking-list_candidates-plugin-example/example.php-3-stable',
		);
	}

	/** @return array<string,mixed> */
	private function prospective_request(): array {
		return array(
			'expected_type'   => 'plugin',
			'_wpnonce'        => 'nonce-for-prospective-release-list_candidates-plugin',
			'release_channel' => 'stable',
			'ran_booster'     => array(
				'provider'   => 'gh',
				'repository' => 'workspace/example',
			),
		);
	}
}
