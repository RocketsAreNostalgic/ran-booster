<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once __DIR__ . '/WebhookManagement/Display/WebhookDisplayModelWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use ReflectionClass;
use ReflectionMethod;

/**
 * WebhookDisplayModel::history_details() remains active for the repository list,
 * while the repository detail page replaces Management history and Integration
 * status with the Repository summary sidebar.
 */
final class ManagementHistoryDetailsTest extends TestCase {
	public function test_unverified_state_renders_never_in_repository_summary_and_omits_management_history(): void {
		$html = $this->render( $this->details( null ) );

		self::assertStringContainsString( 'aria-label="Repository summary"', $html );
		self::assertStringContainsString( 'Last verified', $html );
		self::assertStringContainsString( 'Never', $html );
		self::assertStringNotContainsString( '<time', $html );
		self::assertStringNotContainsString( 'Management history', $html );
		self::assertStringNotContainsString( 'Integration status', $html );
		self::assertStringNotContainsString( 'Recorded hook status', $html );
		self::assertStringNotContainsString( 'Recorded hook profile', $html );
	}

	public function test_verified_state_renders_last_verified_as_time_and_active_push_to_deploy_badge(): void {
		$previous_options = $GLOBALS['ran_booster_webhook_display_test_options'] ?? null;
		try {
			$GLOBALS['ran_booster_webhook_display_test_options'] = array(
				'date_format' => 'F j, Y',
				'time_format' => 'g:i a',
			);
			$html = $this->render( $this->details( '2026-12-06T22:00:00Z' ), 1, 0, 0, 'automatic' );

			self::assertStringContainsString( '<time datetime="2026-12-06T22:00:00Z">December 6, 2026 10:00 pm</time>', $html );
			self::assertStringContainsString( 'Signed delivery received; last verified on <time datetime="2026-12-06T22:00:00Z">December 6, 2026 10:00 pm</time>.', $html );
			self::assertStringContainsString( '>Active</span>', $html );
			self::assertStringContainsString( '1 of 1 set to Automatic', $html );
			self::assertStringNotContainsString( '>Never<', $html );
		} finally {
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_webhook_display_test_options'] );
			} else {
				$GLOBALS['ran_booster_webhook_display_test_options'] = $previous_options;
			}
		}
	}

	public function test_repository_details_card_is_hidden_when_empty_and_renders_provider_supplied_rows(): void {
		$empty_html = $this->render( $this->details( null ) );
		self::assertStringNotContainsString( 'Repository details', $empty_html );

		$provider_detail = array(
			'key'      => 'fixture:workflow-status',
			'label'    => 'Provider check',
			'value'    => 'Healthy',
			'tone'     => 'ok',
			'category' => 'release_workflow',
		);
		$populated_html  = $this->render( array_merge( $this->details( null ), array( $provider_detail ) ) );

		self::assertStringContainsString( 'id="ran-booster-repository-details-heading">Repository details</h3>', $populated_html );
		self::assertStringContainsString( 'Provider check', $populated_html );
		self::assertStringContainsString( '>Healthy</span>', $populated_html );
		self::assertStringNotContainsString( 'Webhook verification', $populated_html );
	}

	public function test_summary_sidebar_shows_omitted_inventory_note_when_packages_are_omitted(): void {
		$html = $this->render( array(), 1, 0, 2 );

		self::assertStringContainsString( '3 packages', $html );
		self::assertStringContainsString( '1 shown; 2 more connected', $html );
		self::assertStringNotContainsString( 'set to Automatic', $html );
	}

	public function test_the_repository_list_renders_the_history_details_short_values_as_badges(): void {
		foreach ( array( null, '2026-08-20T01:02:03Z' ) as $verified_at ) {
			ob_start();
			( new RepositoryTableRenderer() )->render(
				'managed-repositories-heading',
				array(
					array(
						'provider_label' => 'GitHub',
						'repository'     => 'owner/repository',
						'historical'     => true,
						'details'        => $this->details( $verified_at ),
						'actions'        => array(),
					),
				)
			);
			$html = (string) ob_get_clean();

			self::assertSame( 1, preg_match( '#<strong>Webhook verification</strong>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge #', $html ) );
			if ( null === $verified_at ) {
				self::assertSame( 1, preg_match( '#<strong>Last verified</strong>\s*<span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent"[^>]*>Never</span>#', $html ) );
			} else {
				self::assertStringContainsString( '<time datetime="2026-08-20T01:02:03Z">', $html );
			}
		}
	}

	public function test_retired_history_and_record_card_css_remains_absent(): void {
		$css = file_get_contents( dirname( __DIR__, 2 ) . '/assets/ran-booster/30-provider-cards.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a stylesheet in a test.
		self::assertIsString( $css );
		self::assertStringNotContainsString( 'repository-detail__history', $css );
		self::assertStringNotContainsString( 'repository-detail__record', $css );
		self::assertStringNotContainsString( 'repository-detail__summary', $css );
		self::assertSame( 0, preg_match( '/\n\.ran-booster-admin \.ran-booster-repository-detail__(group-heading|fact-label)/', $css ) );
	}

	/** @return list<array<string, mixed>> */
	private function details( ?string $verified_at ): array {
		$method = new ReflectionMethod( WebhookDisplayModel::class, 'history_details' );
		$model  = ( new ReflectionClass( WebhookDisplayModel::class ) )->newInstanceWithoutConstructor();
		$result = $method->invoke( $model, $verified_at );
		self::assertIsArray( $result );

		return array_values( $result );
	}

	/** @param list<array<string, mixed>> $details */
	private function render( array $details, int $branch = 1, int $release = 0, int $omitted = 0, string $policy = 'manual' ): string {
		$packages = array();
		for ( $i = 0; $i < $branch; $i++ ) {
			$packages[] = $this->package( 'branch', 'branch-' . $i, $policy );
		}
		for ( $i = 0; $i < $release; $i++ ) {
			$packages[] = $this->package( 'release_asset', 'release-' . $i, $policy );
		}
		ob_start();
		( new RepositoryDetailRenderer() )->render(
			array(
				'repository'                => 'owner/example',
				'repository_url'            => 'https://github.com/owner/example',
				'source_label'              => 'Branch',
				'source_key'                => 'branch',
				'local_secret_coverage'     => 'repository',
				'package_summaries'         => $packages,
				'package_summaries_omitted' => $omitted,
				'details'                   => $details,
				'actions'                   => array(),
			),
			'GitHub',
			'https://example.test/activity',
			true,
			'Receiver ready.',
			null
		);

		return (string) ob_get_clean();
	}

	/** @return array<string, mixed> */
	private function package( string $source, string $identifier, string $policy = 'manual' ): array {
		return array(
			'type'              => 'plugin',
			'identifier'        => $identifier . '/plugin.php',
			'display_name'      => $identifier,
			'settings_url'      => 'https://example.test/' . $identifier,
			'source'            => $source,
			'source_revision'   => 1,
			'branch'            => 'branch' === $source ? 'main' : '',
			'subdirectory'      => '',
			'deployment_policy' => $policy,
		);
	}
}
