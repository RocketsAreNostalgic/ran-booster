<?php
/**
 * Dashboard signed package install/edit/unlink notices and signed bulk package redirect/tamper/replay tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\{BulkPackageAction, BulkPackageResult, PackageAdminController};

final class DashboardPackageSignedNoticesTest extends DashboardIndexRoutingTestCase {

	#[DataProvider( 'package_type_provider' )]
	public function test_signed_and_forged_install_already_managed_and_recovery_notices( string $type ): void {
		$id = 'plugin' === $type ? 'example/example.php' : 'example-theme';

		foreach ( array(
			'install'         => ucfirst( $type ) . ' was successfully installed.',
			'already-managed' => ucfirst( $type ) . ' is already installed and managed by Booster. No package settings were changed.',
		) as $op => $expected_msg ) {
			$_GET = array_combine( array( 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( $op, $id, wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $op . '|' . $id ) ) );
			$dash = $this->dashboard( $this->throwing_secrets(), database: new ReadyDashboardDatabase() );
			$res  = 'plugin' === $type ? $dash->get_plugins_create() : $dash->get_themes_create();
			self::assertSame( $id, $res['data']['managed_package_identifier'] );
			self::assertCount( 1, $dash->messages );
			self::assertSame( $expected_msg, $dash->messages[0]['message'] );
		}

		// Forged install notice does not project managed_package_identifier or emit notices.
		$_GET   = array_combine( array( 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( 'install', 'forged-package', 'forged' ) );
		$forged = $this->dashboard( $this->throwing_secrets(), database: new ReadyDashboardDatabase() );
		$res    = 'plugin' === $type ? $forged->get_plugins_create() : $forged->get_themes_create();
		self::assertNull( $res['data']['managed_package_identifier'] );
		self::assertSame( array(), $forged->messages );

		// Signed edit/install notice is emitted once even when package settings fail to load into recovery.
		foreach ( array(
			'edit'    => 'saved',
			'install' => 'installed',
		) as $op => $verb ) {
			$_GET      = array_combine( array( 'package', 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( $id, $op, $id, wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $op . '|' . $id ) ) );
			$dash      = $this->dashboard( $this->throwing_secrets(), plugins: new FailingDashboardPluginRepository(), themes: new FailingDashboardThemeRepository() );
			$rec       = 'plugin' === $type ? $dash->get_plugins() : $dash->get_themes();
			$successes = array_values( array_filter( $dash->messages, static fn ( array $m ): bool => 'success' === $m['type'] ) );
			self::assertSame( array( 'packages/recovery', $id, 'blocked' ), array( $rec['view'], $rec['data']['recovery_identifier'], $rec['data']['recovery_state'] ) );
			self::assertCount( 1, $successes );
			self::assertSame( ucfirst( $type ) . ' was successfully ' . $verb . '.', $successes[0]['message'] );
			if ( 'edit' === $op ) {
				self::assertSame( array( $id, $type ), array( $successes[0]['saved_package'], $successes[0]['saved_type'] ) );
			} else {
				self::assertArrayNotHasKey( 'saved_package', $successes[0] );
			}
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_only_signed_edit_receives_save_metadata_and_unlink_and_invalid_ops_are_gated( string $type ): void {
		$id = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		foreach ( array( 'edit', 'install', 'update', 'unlink', 'unlink-and-delete', 'already-managed', 'partialreinstall', 'check' ) as $op ) {
			foreach ( array( true, false ) as $valid_nonce ) {
				$_GET   = array_combine( array( 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ), array( $op, $id, $valid_nonce ? wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $op . '|' . $id ) : 'forged' ) );
				$dash   = $this->dashboard( $this->throwing_secrets() );
				$notice = ( new PackageAdminController() )->add_success_notice( $dash, $type );
				if ( $valid_nonce && 'edit' === $op ) {
					self::assertSame( array_combine( array( 'operation', 'identifier' ), array( 'edit', $id ) ), $notice );
					self::assertSame( array( $id, $type ), array( $dash->messages[0]['saved_package'], $dash->messages[0]['saved_type'] ) );
				} else {
					foreach ( $dash->messages as $msg ) {
						self::assertArrayNotHasKey( 'saved_package', $msg );
						self::assertArrayNotHasKey( 'saved_type', $msg );
					}
					if ( $valid_nonce && in_array( $op, array( 'unlink', 'unlink-and-delete' ), true ) ) {
						$expected = 'unlink' === $op ? ucfirst( $type ) . ' is no longer managed by Booster.' : ucfirst( $type ) . ' was deleted and is no longer managed by Booster.';
						self::assertSame( array( $expected, 'package_' . str_replace( '-', '_', $op ) ), array( $dash->messages[0]['message'], $dash->messages[0]['feedback'] ) );
					}
					if ( ! $valid_nonce || in_array( $op, array( 'partialreinstall', 'check' ), true ) ) {
						self::assertNull( $notice );
						self::assertCount( 0, $dash->messages );
					}
				}
			}
		}
	}

	public function test_bulk_package_redirect_normalizes_filters_and_rejects_cross_type_activation(): void {
		$_GET  = array_combine( array( 's', 'provider', 'source', 'policy', 'attention', 'unsafe' ), array( ' release ', 'BB', 'release_asset', 'automatic', 'Failed', '<script>' ) );
		$url   = $this->dashboard( $this->throwing_secrets() )->bulk_package_redirect( 'theme', BulkPackageResult::policy( BulkPackageAction::POLICY_AUTOMATIC, array_combine( array( 'selected', 'changed', 'unchanged' ), array( 1, 1, 0 ) ) ) );
		$parts = wp_parse_url( $url );
		parse_str( is_array( $parts ) ? (string) ( $parts['query'] ?? '' ) : '', $query );
		self::assertSame( array_combine( array( 'page', 's', 'provider', 'source', 'policy', 'attention' ), array( 'ran-booster-themes', 'release', 'bb', 'release_asset', 'automatic', 'failed' ) ), array_intersect_key( $query, array_flip( array( 'page', 's', 'provider', 'source', 'policy', 'attention' ) ) ) );
		self::assertArrayNotHasKey( 'unsafe', $query );
		self::assertArrayHasKey( '_ran_booster_bulk_notice_nonce', $query );

		$this->expectException( \LogicException::class );
		$this->dashboard( $this->throwing_secrets() )->bulk_package_redirect( 'theme', BulkPackageResult::plugin_activation( BulkPackageAction::ACTIVATE_PLUGINS, 1, 1, 0, array() ) );
	}

	public function test_signed_bulk_notices_report_outcomes_and_reject_tampering_replay_and_forgery(): void {
		$dispatch = function ( string $type, BulkPackageResult $result, ?string $target_type = null, ?callable $mutate = null ): array {
			$dash  = $this->dashboard( $this->throwing_secrets() );
			$url   = $dash->bulk_package_redirect( $type, $result );
			$parts = wp_parse_url( $url );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reconstructs signed redirect query.
			parse_str( is_array( $parts ) ? (string) ( $parts['query'] ?? '' ) : '', $_GET );
			if ( null !== $mutate ) {
				$mutate();
			}
			'theme' === ( $target_type ?? $type ) ? $dash->get_themes() : $dash->get_plugins();
			return $dash->messages;
		};

		// Partial queue + unavailable runner.
		$q1 = $dispatch( 'plugin', BulkPackageResult::queue( 4, 2, array_combine( array( 'busy', 'disabled' ), array( 1, 1 ) ), 'unavailable' ) );
		self::assertCount( 1, $q1 );
		self::assertSame( array( 'warning', 'bulk_update_queue', 2, 2 ), array( $q1[0]['type'], $q1[0]['code'], $q1[0]['queued_updates'], $q1[0]['skipped_updates'] ) );
		self::assertArrayNotHasKey( 'feedback', $q1[0] );
		foreach ( array( 'Queued 2 plugins', 'branch reinstall', 'already queued, running, or needs attention: 1', 'deployment disabled: 1', 'could not schedule the deployment runner' ) as $part ) {
			self::assertStringContainsString( $part, $q1[0]['message'] );
		}

		// All skipped without runner warning.
		$q2 = $dispatch( 'plugin', BulkPackageResult::queue( 2, 0, array( 'disabled' => 2 ), 'not_required' ) );
		self::assertSame( 'warning', $q2[0]['type'] );
		self::assertStringContainsString( 'Queued 0 plugins', $q2[0]['message'] );
		self::assertStringContainsString( 'deployment disabled: 2', $q2[0]['message'] );
		self::assertStringNotContainsString( 'could not schedule the deployment runner', $q2[0]['message'] );

		// Policy success vs policy warning with skipped unavailable provider.
		$p1 = $dispatch( 'theme', BulkPackageResult::policy( BulkPackageAction::POLICY_MANUAL, array_combine( array( 'selected', 'changed', 'unchanged' ), array( 3, 2, 1 ) ) ) );
		self::assertSame( array( 'success', 'bulk_policy', 'Changed 2 themes to Manual. Already in that state: 1.' ), array( $p1[0]['type'], $p1[0]['feedback'], $p1[0]['message'] ) );

		$p2 = $dispatch( 'theme', BulkPackageResult::policy( BulkPackageAction::POLICY_MANUAL, array_combine( array( 'selected', 'changed', 'unchanged' ), array( 2, 1, 1 ) ), array( 'provider_unavailable' => 1 ) ) );
		self::assertSame( array( 'warning', 'bulk_policy', 'bulk_policy', 'Changed 1 themes to Manual. Already in that state: 1. Skipped: 1. Git provider unavailable: 1.' ), array( $p2[0]['type'], $p2[0]['feedback'], $p2[0]['code'], $p2[0]['message'] ) );

		// Bulk error & partial plugin deactivation.
		$err = $dispatch( 'plugin', BulkPackageResult::error( BulkPackageAction::QUEUE_UPDATE, 2, 'stale' ) );
		self::assertSame( array( 'error', 'bulk_error' ), array( $err[0]['type'], $err[0]['feedback'] ) );

		$act = $dispatch( 'plugin', BulkPackageResult::plugin_activation( BulkPackageAction::DEACTIVATE_PLUGINS, 4, 1, 1, array_combine( array( 'deactivation_failed', 'self_deactivation' ), array( 1, 1 ) ) ) );
		self::assertSame( array( 'warning', 'bulk_plugin_state' ), array( $act[0]['type'], $act[0]['feedback'] ) );
		foreach ( array( 'Changed 1 plugins to Inactive in WordPress', 'Already in that state: 1', 'deactivation failed: 1', 'Booster cannot disable itself: 1' ) as $part ) {
			self::assertStringContainsString( $part, $act[0]['message'] );
		}

		// Tampered count, cross-type replay (plugin -> theme), and forged nonce are all rejected.
		$base = BulkPackageResult::queue( 1, 1, array(), 'scheduled' );
		self::assertSame(
			array(),
			$dispatch(
				'plugin',
				$base,
				'plugin',
				static function (): void {
					$_GET['ran_booster_bulk_queued'] = '20';
				}
			)
		);
		self::assertSame( array(), $dispatch( 'plugin', $base, 'theme' ) );
		self::assertSame(
			array(),
			$dispatch(
				'plugin',
				$base,
				'plugin',
				static function (): void {
					$_GET['_ran_booster_bulk_notice_nonce'] = 'forged';
				}
			)
		);
	}
}
