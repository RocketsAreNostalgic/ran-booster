<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * View contract for the package page Reinstall control (`views/packages/reinstall.php`).
 */
final class PackageReinstallViewTest extends TestCase {

	/** @return iterable<string, array{string, string}> */
	public static function paused_enabled_policy_provider(): iterable {
		yield 'plugin manual' => array( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo/demo.php', 'manual' );
		yield 'plugin automatic' => array( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo/demo.php', 'automatic' );
		yield 'theme manual' => array( 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=demo-theme', 'manual' );
		yield 'theme automatic' => array( 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=demo-theme', 'automatic' );
	}

	#[DataProvider( 'paused_enabled_policy_provider' )]
	public function test_paused_package_keeps_reinstall_enabled_so_click_refuses_like_the_list(
		string $url,
		string $policy
	): void {
		$html = self::render_reinstall(
			$url,
			$policy,
			true,
			false,
			false,
			true,
			'Updates are paused by a <a href="/settings">site setting</a>.',
			'main'
		);

		$tag = preg_match( '/<button\b[^>]*data-ran-booster-settings-reinstall[^>]*>/s', $html, $matches ) ? $matches[0] : '';
		self::assertNotSame( '', $tag );
		self::assertSame( 0, preg_match( '/\sdisabled(\s|>)/', $tag ), 'Paused packages keep Reinstall enabled (#1599, #1146).' );
		self::assertSame( 0, preg_match( '/\stitle=/', $tag ) );
		self::assertStringContainsString( 'aria-disabled="false"', $tag );
		self::assertStringContainsString( 'data-ran-booster-reinstall-capable="1"', $tag );
		self::assertStringContainsString( 'data-update-can-run="1"', $tag );
		self::assertStringNotContainsString( 'data-ran-booster-reason-tooltip', $html );
		self::assertStringNotContainsString( 'aria-describedby=', $tag );
		self::assertStringNotContainsString( 'Updates are paused by a site setting.', $html );
	}

	public function test_paused_package_still_disables_reinstall_for_disabled_policy_unavailable_provider_or_changed_repository(): void {
		$cases = array(
			'disabled policy'    => array( 'disabled', true, false, false, '1', 'Set Updates to Manual or Automatic before reinstalling.' ),
			'provider missing'   => array( 'manual', false, true, false, '0', 'Restore the Git provider before reinstalling.' ),
			'repository changed' => array( 'manual', true, false, true, '0', 'The repository changed identity.' ),
		);

		foreach ( $cases as $label => $case ) {
			list(
				$policy,
				$mutation_available,
				$provider_unavailable,
				$repository_changed_blocked,
				$expected_capable,
				$expected_reason
			) = $case;

			$html = self::render_reinstall(
				'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo/demo.php',
				$policy,
				$mutation_available,
				$provider_unavailable,
				$repository_changed_blocked,
				true,
				'Updates are paused by a <a href="/settings">site setting</a>.',
				'main'
			);

			$tag = preg_match( '/<button\b[^>]*data-ran-booster-settings-reinstall[^>]*>/s', $html, $matches ) ? $matches[0] : '';
			self::assertNotSame( '', $tag, $label );
			self::assertSame( 1, preg_match( '/\sdisabled(\s|>)/', $tag ), $label );
			self::assertStringContainsString( 'aria-disabled="true"', $tag, $label );
			self::assertStringContainsString( 'data-ran-booster-reinstall-capable="' . $expected_capable . '"', $tag, $label );
			self::assertStringContainsString( 'title="' . $expected_reason . '"', $tag, $label );
			self::assertStringContainsString( 'role="tooltip" hidden>' . $expected_reason . '</span>', $html, $label );
		}
	}

	public function test_working_copy_disables_reinstall_and_points_to_shared_reason_line(): void {
		$settings_url                      = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo/demo.php';
		$deployment_policy                 = 'manual';
		$package_mutation_available        = true;
		$provider_unavailable              = false;
		$branch_repository_changed_blocked = false;
		$package_working_copy              = true;
		$working_copy_reason_id            = 'ran-booster-working-copy-reason';
		$saved_branch_value                = 'main';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
		$html = (string) ob_get_clean();

		$reason = \RAN\Admin\PackagePagePresenter::working_copy_disabled_reason();
		$tag    = preg_match( '/<button\b[^>]*data-ran-booster-settings-reinstall[^>]*>/s', $html, $matches ) ? $matches[0] : '';
		self::assertNotSame( '', $tag );
		self::assertSame( 1, preg_match( '/\sdisabled(\s|>)/', $tag ) );
		self::assertStringContainsString( 'aria-disabled="true"', $tag );
		self::assertStringContainsString( 'aria-describedby="ran-booster-working-copy-reason"', $tag );
		self::assertStringContainsString( 'data-ran-booster-working-copy="1"', $tag );
		self::assertStringContainsString( 'data-ran-booster-reinstall-capable="0"', $tag );
		self::assertStringContainsString( 'data-update-can-run="0"', $tag );
		self::assertStringContainsString( 'title="' . $reason . '"', $tag );
		self::assertStringContainsString( 'role="tooltip" hidden>' . $reason . '</span>', $html );
	}

	/** @return iterable<string, array{array{in_progress: bool, needs_attention: bool}, string}> */
	public static function blocked_attempt_provider(): iterable {
		yield 'needs attention' => array(
			array(
				'in_progress'     => false,
				'needs_attention' => true,
			),
			'Review the prior deployment in Activity before reinstalling.',
		);
		yield 'in progress' => array(
			array(
				'in_progress'     => true,
				'needs_attention' => false,
			),
			'A reinstall is already in progress.',
		);
	}

	/** @param array{in_progress: bool, needs_attention: bool} $eligibility */
	#[DataProvider( 'blocked_attempt_provider' )]
	public function test_blocked_deployment_attempt_disables_edit_reinstall_with_matching_reason(
		array $eligibility,
		string $expected_reason
	): void {
		$settings_url                      = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo/demo.php';
		$deployment_policy                 = 'manual';
		$package_mutation_available        = true;
		$provider_unavailable              = false;
		$branch_repository_changed_blocked = false;
		$package_working_copy              = false;
		$reinstall_eligibility             = $eligibility;
		$saved_branch_value                = 'main';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';
		$html = (string) ob_get_clean();

		$tag = preg_match( '/<button\b[^>]*data-ran-booster-settings-reinstall[^>]*>/s', $html, $matches ) ? $matches[0] : '';
		self::assertNotSame( '', $tag );
		self::assertSame( 1, preg_match( '/\sdisabled(\s|>)/', $tag ) );
		self::assertStringContainsString( 'aria-disabled="true"', $tag );
		self::assertStringContainsString( 'data-ran-booster-reinstall-capable="0"', $tag );
		self::assertStringContainsString( 'data-update-can-run="0"', $tag );
		self::assertStringContainsString( 'title="' . $expected_reason . '"', $tag );
		self::assertStringContainsString( 'role="tooltip" hidden>' . $expected_reason . '</span>', $html );
	}

	private static function render_reinstall(
		string $url,
		string $policy,
		bool $mutation_available,
		bool $unavailable_provider,
		bool $repository_changed,
		bool $paused,
		string $paused_text,
		string $branch
	): string {
		$settings_url                      = $url;
		$deployment_policy                 = $policy;
		$package_mutation_available        = $mutation_available;
		$provider_unavailable              = $unavailable_provider;
		$branch_repository_changed_blocked = $repository_changed;
		$package_paused                    = $paused;
		$package_paused_text               = $paused_text;
		$saved_branch_value                = $branch;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/reinstall.php';

		return (string) ob_get_clean();
	}
}
