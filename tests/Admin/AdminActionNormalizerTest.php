<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionNormalizer.php';
require_once dirname( __DIR__, 2 ) . '/RAN/Admin/Component/AdminActionRenderer.php';

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminActionNormalizer;
use RAN\Admin\Component\AdminActionRenderer;

final class AdminActionNormalizerTest extends TestCase {

	public function test_normalizes_bounded_link_and_canonical_post_actions(): void {
		$actions = ( new AdminActionNormalizer() )->normalize(
			array(
				'fixture:manage'  => array(
					'label'         => 'Manage releases',
					'type'          => 'link',
					'url'           => 'https://example.test/wp-admin/admin.php?page=fixture',
					'external'      => false,
					'screen_reader' => 'Example Plugin',
				),
				'fixture:refresh' => array(
					'label'  => 'Check published releases',
					'type'   => 'post',
					'url'    => 'https://example.test/wp-admin/admin-post.php',
					'hidden' => array(
						'action'   => 'fixture_refresh',
						'_wpnonce' => 'fixture-nonce',
						'package'  => 'example/example.php',
						'revision' => 3,
					),
				),
			)
		);

		self::assertSame( 'fixture:manage', $actions['fixture:manage']['key'] );
		self::assertSame( array(), $actions['fixture:manage']['hidden'] );
		self::assertFalse( $actions['fixture:manage']['disabled'] );
		self::assertSame( 'fixture_refresh', $actions['fixture:refresh']['hidden']['action'] );
		self::assertSame( '3', $actions['fixture:refresh']['hidden']['revision'] );
	}

	#[TestWith( array( 'manage' ) )]
	#[TestWith( array( "fixture:manage\n" ) )]
	public function test_rejects_invalid_action_keys( string $key ): void {
		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( 'namespaced keys' );

		( new AdminActionNormalizer() )->normalize(
			array(
				$key => array(
					'label' => 'Manage',
					'type'  => 'link',
					'url'   => 'https://example.test/',
				),
			)
		);
	}

	public function test_rejects_post_actions_outside_the_canonical_handler(): void {
		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( 'canonical WordPress handler' );

		( new AdminActionNormalizer() )->normalize(
			array(
				'fixture:refresh' => array(
					'label'  => 'Refresh',
					'type'   => 'post',
					'url'    => 'https://attacker.example/',
					'hidden' => array(
						'action'   => 'fixture_refresh',
						'_wpnonce' => 'nonce',
					),
				),
			)
		);
	}

	public function test_rejects_post_actions_without_anonce(): void {
		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( 'action name and nonce' );

		( new AdminActionNormalizer() )->normalize(
			array(
				'fixture:refresh' => array(
					'label'  => 'Refresh',
					'type'   => 'post',
					'url'    => 'https://example.test/wp-admin/admin-post.php',
					'hidden' => array( 'action' => 'fixture_refresh' ),
				),
			)
		);
	}

	public function test_rejects_hidden_fields_on_links(): void {
		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( 'Link actions must not contain hidden fields' );

		( new AdminActionNormalizer() )->normalize(
			array(
				'fixture:manage' => array(
					'label'  => 'Manage',
					'type'   => 'link',
					'url'    => 'https://example.test/',
					'hidden' => array( 'unsafe' => 'value' ),
				),
			)
		);
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function unsafe_action_provider(): array {
		return array(
			'newline in field name'   => array(
				array(
					'label'  => 'Refresh',
					'type'   => 'post',
					'url'    => 'https://example.test/wp-admin/admin-post.php',
					'hidden' => array(
						'action'     => 'fixture_refresh',
						'_wpnonce'   => 'nonce',
						"revision\n" => 3,
					),
				),
				'hidden fields must be named scalar values',
			),
			'mismatched embedded key' => array(
				array(
					'key'   => 'fixture:other',
					'label' => 'Manage',
					'type'  => 'link',
					'url'   => 'https://example.test/',
				),
				'keys must match',
			),
			'non-boolean flag'        => array(
				array(
					'label'    => 'Manage',
					'type'     => 'link',
					'url'      => 'https://example.test/',
					'disabled' => 0,
				),
				'flags must be booleans',
			),
			'unsafe enabled URL'      => array(
				array(
					'label' => 'Manage',
					'type'  => 'link',
					'url'   => 'javascript:alert(1)',
				),
				'safe absolute URL',
			),
		);
	}

	/** @param array<string, mixed> $action */
	#[DataProvider( 'unsafe_action_provider' )]
	public function test_rejects_ambiguous_or_unsafe_action_state( array $action, string $message ): void {
		$this->expectException( LogicException::class );
		$this->expectExceptionMessage( $message );

		( new AdminActionNormalizer() )->normalize( array( 'fixture:manage' => $action ) );
	}

	public function test_normalization_preserves_confirm_message_across_repeated_passes(): void {
		$normalizer = new AdminActionNormalizer();
		$pass_one   = $normalizer->normalize(
			array(
				'fixture:remove' => array(
					'label'           => 'Remove webhook',
					'type'            => 'post',
					'url'             => 'https://example.test/wp-admin/admin-post.php',
					'confirm_message' => 'Remove this webhook from the repository?',
					'hidden'          => array(
						'action'   => 'fixture_remove',
						'_wpnonce' => 'nonce',
					),
				),
			)
		);
		$pass_two   = $normalizer->normalize( $pass_one );
		$pass_three = $normalizer->normalize( $pass_two );

		self::assertSame( 'Remove this webhook from the repository?', $pass_one['fixture:remove']['confirm'] );
		self::assertSame( $pass_one, $pass_two );
		self::assertSame( $pass_one, $pass_three );
	}

	public function test_renderer_emits_confirm_message_even_when_busy_label_is_omitted(): void {
		$actions = ( new AdminActionNormalizer() )->normalize(
			array(
				'fixture:remove' => array(
					'label'           => 'Remove webhook',
					'type'            => 'post',
					'url'             => 'https://example.test/wp-admin/admin-post.php',
					'confirm_message' => 'Remove this webhook from the repository?',
					'hidden'          => array(
						'action'   => 'fixture_remove',
						'_wpnonce' => 'nonce',
					),
				),
				'fixture:plain'  => array(
					'label'  => 'Refresh status',
					'type'   => 'post',
					'url'    => 'https://example.test/wp-admin/admin-post.php',
					'hidden' => array(
						'action'   => 'fixture_refresh',
						'_wpnonce' => 'nonce',
					),
				),
			)
		);

		ob_start();
		( new AdminActionRenderer() )->render( $actions );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-reinstall-confirm-message="Remove this webhook from the repository?"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-update-button', $html );
		self::assertStringNotContainsString( 'button-update-package', $html );
		self::assertSame( 1, substr_count( $html, 'data-reinstall-confirm-message=' ) );
	}
}
