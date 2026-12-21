<?php

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;

#[CoversClass( BlueprintPlanItem::class )]
#[CoversClass( TargetPackageAction::class )]
#[CoversClass( TargetPackageReason::class )]
final class TargetPackagePlanningTest extends TestCase {
	public function test_contract_uses_only_the_declared_actions_and_reasons(): void {
		self::assertSame(
			array( 'install', 'adopt', 'managed', 'protected', 'blocked' ),
			array_column( TargetPackageAction::cases(), 'value' )
		);
		self::assertSame(
			array(
				'none',
				'already_managed',
				'management_conflict',
				'stale_management',
				'malformed_management',
				'credential_required',
				'local_secret_store_unavailable',
				'repository_access_failed',
				'repository_identity_mismatch',
				'destination_conflict',
				'package_folder_mismatch',
				'provider_unavailable',
				'provider_temporarily_unavailable',
				'release_unavailable',
				'release_review_changed',
				'preview_rate_limited',
				'preview_budget_exhausted',
				'unsupported_blueprint_operation',
				'branch_sources_paused',
				'lock_unavailable',
				'conflicting_plugin_active',
				'self_update_blocked',
				'unsupported_package_layout',
				'repository_source_conflict',
			),
			array_column( TargetPackageReason::cases(), 'value' )
		);
		self::assertSame( 'Managed by Booster', TargetPackageReason::ALREADY_MANAGED->message() );
	}

	#[DataProvider( 'valid_pairs' )]
	public function test_plan_item_accepts_valid_action_reason_pairs( TargetPackageAction $action, TargetPackageReason $reason ): void {
		$item = new BlueprintPlanItem( $this->package(), $action, $reason );

		self::assertSame( $action, $item->action );
		self::assertSame( $reason, $item->reason );
	}

	/** @return iterable<string, array{TargetPackageAction, TargetPackageReason}> */
	public static function valid_pairs(): iterable {
		yield 'install' => array( TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		yield 'adopt' => array( TargetPackageAction::ADOPT, TargetPackageReason::NONE );
		yield 'managed' => array( TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED );

		foreach ( array( TargetPackageReason::MANAGEMENT_CONFLICT, TargetPackageReason::STALE_MANAGEMENT, TargetPackageReason::MALFORMED_MANAGEMENT ) as $reason ) {
			yield $reason->value => array( TargetPackageAction::PROTECTED, $reason );
		}

		foreach ( array_slice( TargetPackageReason::cases(), 5 ) as $reason ) {
			yield $reason->value => array( TargetPackageAction::BLOCKED, $reason );
		}
	}

	#[DataProvider( 'invalid_pairs' )]
	public function test_plan_item_rejects_invalid_action_reason_pairs( TargetPackageAction $action, TargetPackageReason $reason ): void {
		$this->expectException( InvalidArgumentException::class );

		new BlueprintPlanItem( $this->package(), $action, $reason );
	}

	/** @return iterable<string, array{TargetPackageAction, TargetPackageReason}> */
	public static function invalid_pairs(): iterable {
		yield 'install with block' => array( TargetPackageAction::INSTALL, TargetPackageReason::CREDENTIAL_REQUIRED );
		yield 'adopt with management' => array( TargetPackageAction::ADOPT, TargetPackageReason::ALREADY_MANAGED );
		yield 'managed without reason' => array( TargetPackageAction::MANAGED, TargetPackageReason::NONE );
		yield 'protected with operational reason' => array( TargetPackageAction::PROTECTED, TargetPackageReason::DESTINATION_CONFLICT );
		yield 'blocked without reason' => array( TargetPackageAction::BLOCKED, TargetPackageReason::NONE );
	}

	private function package(): BlueprintPackage {
		return new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', '123', 'owner/repository', 'main', null );
	}

	/**
	 * @param array<string, bool> $capabilities
	 */
	#[DataProvider( 'linked_reason_cases' )]
	public function test_reason_message_html_links_destinations_when_authorized_and_keeps_plain_message(
		TargetPackageReason $reason,
		bool $multisite,
		array $capabilities,
		?string $expected_href,
		?string $expected_link_text
	): void {
		$previous_multisite    = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		$previous_capabilities = $GLOBALS['ran_booster_repository_admin_capabilities'] ?? null;

		$GLOBALS['ran_booster_package_view_multisite']        = $multisite;
		$GLOBALS['ran_booster_repository_admin_capabilities'] = $capabilities;

		try {
			$plain = $reason->message();
			$html  = $reason->message_html();

			self::assertStringNotContainsString( '<a', $plain );
			self::assertStringNotContainsString( 'href=', $plain );
			self::assertSame( $plain, html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

			$document = new \DOMDocument();
			$document->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );

			if ( null === $expected_href ) {
				self::assertSame( 0.0, $xpath->evaluate( 'count(//a)' ) );
			} else {
				self::assertSame( 1.0, $xpath->evaluate( 'count(//a)' ) );
				self::assertSame( $expected_href, $xpath->evaluate( 'string(//a[1]/@href)' ) );
				self::assertSame( $expected_link_text, $xpath->evaluate( 'string(//a[1])' ) );
			}
		} finally {
			if ( null === $previous_multisite ) {
				unset( $GLOBALS['ran_booster_package_view_multisite'] );
			} else {
				$GLOBALS['ran_booster_package_view_multisite'] = $previous_multisite;
			}
			if ( null === $previous_capabilities ) {
				unset( $GLOBALS['ran_booster_repository_admin_capabilities'] );
			} else {
				$GLOBALS['ran_booster_repository_admin_capabilities'] = $previous_capabilities;
			}
		}
	}

	/** @return iterable<string, array{TargetPackageReason, bool, array<string, bool>, ?string, ?string}> */
	public static function linked_reason_cases(): iterable {
		yield 'TP1 branch sources single-site authorized' => array(
			TargetPackageReason::BRANCH_SOURCES_PAUSED,
			false,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources',
			'Settings',
		);
		yield 'TP1 branch sources multisite authorized' => array(
			TargetPackageReason::BRANCH_SOURCES_PAUSED,
			true,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-general-branch_sources',
			'Settings',
		);
		yield 'TP1 branch sources unauthorized' => array(
			TargetPackageReason::BRANCH_SOURCES_PAUSED,
			false,
			array( 'manage_options' => false ),
			null,
			null,
		);
		yield 'TP2 lock unavailable single-site authorized' => array(
			TargetPackageReason::LOCK_UNAVAILABLE,
			false,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
			'Activity',
		);
		yield 'TP2 lock unavailable multisite authorized' => array(
			TargetPackageReason::LOCK_UNAVAILABLE,
			true,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
			'Activity',
		);
		yield 'TP2 lock unavailable unauthorized' => array(
			TargetPackageReason::LOCK_UNAVAILABLE,
			false,
			array( 'manage_options' => false ),
			null,
			null,
		);
		yield 'TP3 conflicting plugin single-site authorized' => array(
			TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE,
			false,
			array(
				'manage_options'   => false,
				'activate_plugins' => true,
			),
			'https://example.test/wp-admin/plugins.php',
			'conflicting deployment plugins',
		);
		yield 'TP3 conflicting plugin single-site unauthorized' => array(
			TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE,
			false,
			array(
				'manage_options'   => true,
				'activate_plugins' => false,
			),
			null,
			null,
		);
		yield 'TP3 conflicting plugin multisite authorized' => array(
			TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE,
			true,
			array( 'manage_network_plugins' => true ),
			'https://example.test/wp-admin/network/plugins.php',
			'conflicting deployment plugins',
		);
		yield 'TP3 conflicting plugin multisite lacks network capability' => array(
			TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE,
			true,
			array(
				'manage_options'         => true,
				'activate_plugins'       => true,
				'manage_network_plugins' => false,
			),
			null,
			null,
		);
		yield 'TP4 local secret store single-site authorized' => array(
			TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE,
			false,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
			'secure storage',
		);
		yield 'TP4 local secret store multisite authorized' => array(
			TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE,
			true,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage',
			'secure storage',
		);
		yield 'TP4 local secret store unauthorized' => array(
			TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE,
			false,
			array( 'manage_options' => false ),
			null,
			null,
		);
		yield 'unlinked reason stays plain text' => array(
			TargetPackageReason::CREDENTIAL_REQUIRED,
			false,
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
			),
			null,
			null,
		);
	}
}
