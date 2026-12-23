<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminRoutes;
use RAN\Admin\Component\AdminIcon;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\OnboardingPresenter;

final class OnboardingPresenterTest extends TestCase {

	public function test_builds_provider_and_help_links_from_allowlisted_navigation(): void {
		$onboarding = ( new OnboardingPresenter() )->build(
			$this->tabs(),
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create'
		);

		self::assertSame(
			array(
				array(
					'label' => 'GitHub',
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
				),
				array(
					'label' => 'GitLab <unsafe>',
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl',
				),
			),
			$onboarding['provider_links']
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			$onboarding['install_plugin_url']
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create',
			$onboarding['install_theme_url']
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability',
			$onboarding['portability_url']
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
			$onboarding['documentation_url']
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
			$onboarding['troubleshooting_url']
		);
	}

	public function test_allows_no_registered_provider_without_inventing_one(): void {
		$tabs       = array_values(
			array_filter(
				$this->tabs(),
				static fn ( array $tab ): bool => ! $tab['provider']
			)
		);
		$onboarding = ( new OnboardingPresenter() )->build( $tabs, '/plugins', '/themes' );

		self::assertSame( array(), $onboarding['provider_links'] );
	}

	public function test_rejects_incomplete_fixed_navigation(): void {
		$tabs = array_values(
			array_filter(
				$this->tabs(),
				static fn ( array $tab ): bool => 'troubleshooting' !== $tab['key']
			)
		);

		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( 'requires every fixed admin destination' );

		( new OnboardingPresenter() )->build( $tabs, '/plugins', '/themes' );
	}

	/** @return list<array{key: string, label: string, url: string, active: bool, provider: bool}> */
	private function tabs(): array {
		return array(
			array(
				'key'      => 'gh',
				'label'    => 'GitHub',
				'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
				'active'   => true,
				'provider' => true,
			),
			array(
				'key'      => 'gl',
				'label'    => 'GitLab <unsafe>',
				'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl',
				'active'   => false,
				'provider' => true,
			),
			array(
				'key'      => 'portability',
				'label'    => 'Transporter',
				'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability',
				'active'   => false,
				'provider' => false,
			),
			array(
				'key'      => 'documentation',
				'label'    => 'Documentation',
				'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
				'active'   => false,
				'provider' => false,
			),
			array(
				'key'      => 'troubleshooting',
				'label'    => 'Troubleshooting',
				'url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
				'active'   => false,
				'provider' => false,
			),
		);
	}

	/** @return iterable<string, array{bool, string, string}> */
	public static function admin_url_cases(): iterable {
		yield 'single-site default admin.php' => array( false, 'admin.php', 'https://example.test/wp-admin/admin.php' );
		yield 'single-site plugins.php' => array( false, 'plugins.php', 'https://example.test/wp-admin/plugins.php' );
		yield 'multisite admin.php routes to network' => array( true, 'admin.php?page=ran-booster', 'https://example.test/wp-admin/network/admin.php?page=ran-booster' );
		yield 'multisite plugins.php routes to network' => array( true, 'plugins.php', 'https://example.test/wp-admin/network/plugins.php' );
		yield 'multisite admin-post.php stays on site admin' => array( true, 'admin-post.php?action=test', 'https://example.test/wp-admin/admin-post.php?action=test' );
		yield 'multisite admin-ajax.php stays on site admin' => array( true, 'admin-ajax.php?action=test', 'https://example.test/wp-admin/admin-ajax.php?action=test' );
	}

	#[DataProvider( 'admin_url_cases' )]
	public function test_admin_routes_admin_url_respects_multisite_and_endpoints( bool $multisite, string $path, string $expected ): void {
		$previous                                      = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		try {
			self::assertSame( $expected, AdminRoutes::admin_url( $path ) );
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous;
			}
		}
	}

	/** @return iterable<string, array{string, string}> */
	public static function new_operation_labels(): iterable {
		yield 'package.update' => array( 'package.update', 'Update' );
		yield 'package.switch' => array( 'package.switch', 'Switch to releases' );
		yield 'package.switch_to_branch' => array( 'package.switch_to_branch', 'Switch to branch' );
		yield 'package.unlink' => array( 'package.unlink', 'Untrack package' );
		yield 'package.delete' => array( 'package.delete', 'Delete package' );
		yield 'credential.delete' => array( 'credential.delete', 'Delete credential' );
		yield 'storage.provision' => array( 'storage.provision', 'Create secure storage' );
		yield 'storage.adopt' => array( 'storage.adopt', 'Recover secure storage' );
		yield 'storage.reset' => array( 'storage.reset', 'Reset secure storage' );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'new_operation_labels' )]
	public function test_operation_label_maps_native_update_removal_credential_and_storage_operations( string $operation, string $expected ): void {
		self::assertSame( $expected, OnboardingPresenter::operation_label( $operation ) );
	}

	public function test_switch_to_branch_icon_and_outcome_messages_use_branch_copy(): void {
		self::assertSame( 'git-branch', AdminIcon::for_operation( 'package.switch_to_branch' ) );
		self::assertSame( 'tag', AdminIcon::for_operation( 'package.switch' ) );

		self::assertSame(
			'Switched package to branch.',
			DeploymentOutcomeMessage::for_activity( 'succeeded', 'branch_restored' )
		);
		self::assertSame(
			'Switch to branch was refused before installation.',
			DeploymentOutcomeMessage::for_activity( 'rejected', 'branch_switch_refused' )
		);
		self::assertSame(
			'Switch to branch did not complete.',
			DeploymentOutcomeMessage::for_activity( 'failed', 'branch_switch_failed' )
		);
		self::assertStringNotContainsString(
			'published releases',
			DeploymentOutcomeMessage::for_activity( 'succeeded', 'branch_restored' )
		);

		$deployment_activity     = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 1,
					'created_at'         => '2026-11-29 12:00:00',
					'package_type'       => 'plugin',
					'package_slug'       => 'example',
					'subject_identity'   => 'example/example.php',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'operation'          => 'package.switch_to_branch',
					'state'              => 'succeeded',
					'reason'             => 'branch_restored',
					'message'            => 'Switched package to branch.',
					'provenance'         => 'core',
					'correlation'        => str_repeat( 'a', 32 ),
					'completed_at'       => '2026-11-29 12:00:01',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => 2,
					'created_at'         => '2026-11-29 12:01:00',
					'package_type'       => 'plugin',
					'package_slug'       => 'example',
					'subject_identity'   => 'example/example.php',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'operation'          => 'package.switch_to_branch',
					'state'              => 'incomplete',
					'stage'              => 'branch_switch.unconfirmed',
					'reason'             => '',
					'message'            => 'Switch to branch could not be confirmed.',
					'provenance'         => 'core',
					'correlation'        => str_repeat( 'b', 32 ),
				),
			),
		);
		$deployment_action_error = null;
		$troubleshooting_base    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) ) ?? '' );

		self::assertStringContainsString( 'Switch to branch', $text );
		self::assertStringContainsString( 'Switched package to branch.', $text );
		self::assertStringContainsString( 'branch_switch.unconfirmed', $text );
		self::assertStringContainsString( 'data-ran-booster-activity-incident-guidance', $html );
		self::assertStringNotContainsString( 'published releases', $text );
	}
}
