<?php
/**
 * Unit tests for ProviderTabLinks lookup-credential hint link generation and Overview fallback.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\ProviderTabLinks;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

final class ProviderTabLinksTest extends TestCase {

	private function links( string ...$registered ): ProviderTabLinks {
		$providers = array_map(
			static fn ( string $code ): ExternalFixtureProvider => new ExternalFixtureProvider( $code ),
			$registered
		);

		return new ProviderTabLinks(
			static fn (): AdminTabRegistry => new AdminTabRegistry( new ProviderRegistry( $providers ) )
		);
	}

	public function test_lookup_hint_links_to_provider_lookup_card_when_provider_tab_is_available(): void {
		self::assertSame(
			array(
				'text' => 'A dedicated lookup credential helps avoid rate limits.',
				'link' => 'Choose a lookup credential',
				'url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh#ran-booster-public-lookup-profile-region',
			),
			ProviderTabLinks::lookup_hint( $this->links( 'gh' ), 'https://example.test/wp-admin/admin.php', 'gh' )
		);
	}

	public function test_lookup_hint_keeps_provider_card_link_when_links_helper_is_absent(): void {
		self::assertSame(
			array(
				'text' => 'A dedicated lookup credential helps avoid rate limits.',
				'link' => 'Choose a lookup credential',
				'url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh#ran-booster-public-lookup-profile-region',
			),
			ProviderTabLinks::lookup_hint( null, 'https://example.test/wp-admin/admin.php', 'gh' )
		);
	}

	public function test_lookup_hint_uses_overview_link_label_when_provider_tab_is_unavailable(): void {
		self::assertSame(
			array(
				'text' => 'A dedicated lookup credential helps avoid rate limits.',
				'link' => 'Open Booster Overview',
				'url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
			),
			ProviderTabLinks::lookup_hint( $this->links( 'bb' ), 'https://example.test/wp-admin/admin.php', 'gh' )
		);
	}
}
