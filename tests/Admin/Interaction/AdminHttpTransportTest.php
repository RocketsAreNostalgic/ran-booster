<?php
/**
 * Unit tests for AdminHttpTransport: HTMX/POST detection, tick-1/tick-2 nonces,
 * HX-Location vs PRG redirects, and mutation-success trigger headers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\Interaction;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NonceField;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Dispatcher;
use RuntimeException;

final class AdminHttpTransportTest extends TestCase {

	/** @var array<string, mixed> */
	private array $previous_server = array();

	/** @var array<string, mixed> */
	private array $previous_post = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$this->previous_server = $_SERVER;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve superglobal state around transport unit tests.
		$this->previous_post = $_POST;
		unset(
			$_SERVER['HTTP_HX_REQUEST'],
			$_SERVER['HTTP_HX_TARGET'],
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_repository_admin_nonce_result']
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_SERVER = $this->previous_server;
		$_POST   = $this->previous_post;
		unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
	}

	/** @return array<string, array{mixed, bool}> */
	public static function htmx_header_cases(): array {
		return array(
			'missing header'        => array( null, false ),
			'canonical true'        => array( 'true', true ),
			'uppercase TRUE'        => array( 'TRUE', true ),
			'mixed case with space' => array( " \tTrUe\r\n ", true ),
			'empty string'          => array( '', false ),
			'false string'          => array( 'false', false ),
			'numeric one'           => array( '1', false ),
			'trailing token'        => array( 'true1', false ),
			'non-string array'      => array( array( 'true' ), false ),
			'boolean true'          => array( true, false ),
		);
	}

	#[DataProvider( 'htmx_header_cases' )]
	public function test_is_htmx_request_matches_case_insensitive_trimmed_true_only( mixed $header, bool $expected ): void {
		if ( null !== $header ) {
			$_SERVER['HTTP_HX_REQUEST'] = $header;
		}

		self::assertSame( $expected, AdminHttpTransport::is_htmx_request() );
	}

	/** @return array<string, array{mixed, bool}> */
	public static function post_method_cases(): array {
		return array(
			'missing method'     => array( null, false ),
			'uppercase POST'     => array( 'POST', true ),
			'lowercase post'     => array( 'post', true ),
			'trimmed mixed Post' => array( ' Post ', true ),
			'GET method'         => array( 'GET', false ),
			'empty string'       => array( '', false ),
			'non-string array'   => array( array( 'POST' ), false ),
		);
	}

	#[DataProvider( 'post_method_cases' )]
	public function test_is_post_request_matches_post_method_only( mixed $method, bool $expected ): void {
		if ( null !== $method ) {
			$_SERVER['REQUEST_METHOD'] = $method;
		}

		self::assertSame( $expected, AdminHttpTransport::is_post_request() );
	}

	public function test_verify_nonce_accepts_both_wordpress_ticks_and_rejects_invalid_values(): void {
		$action = 'ran-booster-transport-test';
		$nonce  = wp_create_nonce( $action );

		$GLOBALS['ran_booster_repository_admin_nonce_result'] = 1;
		self::assertTrue( AdminHttpTransport::verify_nonce( $nonce, $action ) );

		$GLOBALS['ran_booster_repository_admin_nonce_result'] = 2;
		self::assertTrue( AdminHttpTransport::verify_nonce( $nonce, $action ) );

		$GLOBALS['ran_booster_repository_admin_nonce_result'] = false;
		self::assertFalse( AdminHttpTransport::verify_nonce( $nonce, $action ) );

		unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
		self::assertFalse( AdminHttpTransport::verify_nonce( '', $action ) );
		self::assertFalse( AdminHttpTransport::verify_nonce( null, $action ) );
		self::assertFalse( AdminHttpTransport::verify_nonce( array( $nonce ), $action ) );
		self::assertTrue( AdminHttpTransport::verify_nonce( 'token', $action, static fn (): int => 1 ) );
		self::assertTrue( AdminHttpTransport::verify_nonce( 'token', $action, static fn (): int => 2 ) );
		self::assertFalse( AdminHttpTransport::verify_nonce( 'token', $action, static fn (): false => false ) );
		self::assertFalse( AdminHttpTransport::verify_nonce( 'token', $action, static fn (): int => 3 ) );
	}

	public function test_nonce_field_assert_htmx_nonce_uses_trimmed_header_and_accepts_tick_two(): void {
		$action                     = 'ran-booster-htmx-tick-test';
		$_SERVER['HTTP_HX_REQUEST'] = '  True ';
		$_POST['_wpnonce']          = wp_create_nonce( $action );

		$GLOBALS['ran_booster_repository_admin_nonce_result'] = 2;
		$expired_called                                       = false;
		NonceField::assert_htmx_nonce(
			$action,
			'_wpnonce',
			'ran-booster-test-error',
			static function () use ( &$expired_called ): never {
				$expired_called = true;
				throw new RuntimeException( 'expired' );
			}
		);
		self::assertFalse( $expired_called );

		$GLOBALS['ran_booster_repository_admin_nonce_result'] = false;
		try {
			NonceField::assert_htmx_nonce(
				$action,
				'_wpnonce',
				'ran-booster-test-error',
				static function ( string $message ): never {
					throw new RuntimeException( $message );
				}
			);
			self::fail( 'Expected invalid nonce on trimmed HTMX request to trigger expired responder.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'Your session expired. Reload the page and try again.', $exception->getMessage() );
		}
	}

	public function test_htmx_location_header_returns_null_for_native_requests(): void {
		$url = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&saved=1';
		self::assertNull( AdminHttpTransport::htmx_location_header( $url ) );
	}

	public function test_htmx_location_header_builds_default_and_scoped_payloads_for_htmx(): void {
		$url                        = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&saved=1';
		$_SERVER['HTTP_HX_REQUEST'] = '  TRUE  ';
		$default_location           = AdminHttpTransport::htmx_location_header( $url );
		self::assertIsString( $default_location );
		self::assertSame(
			array(
				'path'   => '/wp-admin/admin.php?page=ran-booster-plugins&saved=1',
				'target' => '#wpbody-content',
				'select' => '#wpbody-content',
				'swap'   => 'outerHTML show:none',
			),
			json_decode( $default_location, true )
		);

		$scoped_location = AdminHttpTransport::htmx_location_header(
			$url,
			'#ran-booster-package-edit-region',
			'outerHTML show:window:top',
			'false'
		);
		self::assertIsString( $scoped_location );
		self::assertSame(
			array(
				'path'   => '/wp-admin/admin.php?page=ran-booster-plugins&saved=1',
				'target' => '#ran-booster-package-edit-region',
				'select' => '#ran-booster-package-edit-region',
				'swap'   => 'outerHTML show:window:top',
				'push'   => 'false',
			),
			json_decode( $scoped_location, true )
		);
	}

	public function test_redirect_emits_hx_location_when_prepared_and_prg_redirect_when_absent(): void {
		$url               = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview';
		$captured_headers  = array();
		$captured_redirect = null;
		$outcome           = null;

		$_SERVER['HTTP_HX_REQUEST'] = ' True ';
		$prepared_location          = AdminHttpTransport::htmx_location_header( $url, swap: 'outerHTML show:window:top' );
		self::assertIsString( $prepared_location );

		try {
			AdminHttpTransport::redirect(
				$url,
				$prepared_location,
				emit_header: static function ( string $name, string $value ) use ( &$captured_headers ): never {
					$captured_headers[ $name ] = $value;
					throw new RuntimeException( 'emitted-htmx' );
				},
				redirect: static function ( string $target ) use ( &$captured_redirect ): never {
					$captured_redirect = $target;
					throw new RuntimeException( 'unexpected-native' );
				}
			);
		} catch ( RuntimeException $exception ) {
			$outcome = $exception->getMessage();
		}

		self::assertSame( 'emitted-htmx', $outcome );
		self::assertNull( $captured_redirect );
		self::assertArrayHasKey( 'HX-Location', $captured_headers );
		self::assertSame(
			array(
				'path'   => '/wp-admin/admin.php?page=ran-booster&tab=overview',
				'target' => '#wpbody-content',
				'select' => '#wpbody-content',
				'swap'   => 'outerHTML show:window:top',
			),
			json_decode( $captured_headers['HX-Location'], true )
		);

		foreach ( array( null, '' ) as $absent_location ) {
			$captured_headers  = array();
			$captured_redirect = null;
			$outcome           = null;
			try {
				AdminHttpTransport::redirect(
					$url,
					$absent_location,
					emit_header: static function ( string $name, string $value ) use ( &$captured_headers ): never {
						$captured_headers[ $name ] = $value;
						throw new RuntimeException( 'unexpected-htmx' );
					},
					redirect: static function ( string $target ) use ( &$captured_redirect ): never {
						$captured_redirect = $target;
						throw new RuntimeException( 'emitted-native' );
					}
				);
			} catch ( RuntimeException $exception ) {
				$outcome = $exception->getMessage();
			}

			self::assertSame( 'emitted-native', $outcome );
			self::assertSame( array(), $captured_headers );
			self::assertSame( $url, $captured_redirect );
		}
	}

	public function test_dispatcher_redirect_to_delegates_to_htmx_location_header_without_duplicate_path(): void {
		$dispatcher = new class() extends Dispatcher {
			public ?string $captured_url      = null;
			public ?string $captured_location = null;

			public function __construct() {
				// Skip collaborator wiring for isolated redirect_to() delegation verification.
			}

			public function invoke_redirect_to( string $url ): never {
				$this->redirect_to( $url );
			}

			protected function htmx_location_header( string $url ): ?string {
				$this->captured_url      = $url;
				$this->captured_location = parent::htmx_location_header( $url );

				throw new RuntimeException( 'delegated-to-htmx-location-header' );
			}
		};

		$url                        = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&action=edit&saved=1';
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_SERVER['HTTP_HX_TARGET']  = 'ran-booster-package-edit-region';

		$delegated = null;
		try {
			$dispatcher->invoke_redirect_to( $url );
		} catch ( RuntimeException $exception ) {
			$delegated = $exception->getMessage();
		}

		self::assertSame( 'delegated-to-htmx-location-header', $delegated );
		self::assertSame( $url, $dispatcher->captured_url );
		self::assertIsString( $dispatcher->captured_location );
		self::assertSame(
			array(
				'path'   => '/wp-admin/admin.php?page=ran-booster-plugins&action=edit&saved=1',
				'target' => '#ran-booster-package-edit-region',
				'select' => '#ran-booster-package-edit-region',
				'swap'   => 'outerHTML show:none',
				'push'   => 'false',
			),
			json_decode( $dispatcher->captured_location, true )
		);

		unset( $_SERVER['HTTP_HX_TARGET'] );
		$dispatcher->captured_url      = null;
		$dispatcher->captured_location = null;
		$delegated                     = null;
		try {
			$dispatcher->invoke_redirect_to( $url );
		} catch ( RuntimeException $exception ) {
			$delegated = $exception->getMessage();
		}

		self::assertSame( 'delegated-to-htmx-location-header', $delegated );
		self::assertIsString( $dispatcher->captured_location );
		self::assertSame(
			array(
				'path'   => '/wp-admin/admin.php?page=ran-booster-plugins&action=edit&saved=1',
				'target' => '#wpbody-content',
				'select' => '#wpbody-content',
				'swap'   => 'outerHTML show:none',
			),
			json_decode( $dispatcher->captured_location, true )
		);

		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$dispatcher->captured_location = 'sentinel';
		$delegated                     = null;
		try {
			$dispatcher->invoke_redirect_to( $url );
		} catch ( RuntimeException $exception ) {
			$delegated = $exception->getMessage();
		}

		self::assertSame( 'delegated-to-htmx-location-header', $delegated );
		self::assertNull( $dispatcher->captured_location );
	}

	public function test_success_trigger_helpers_encode_and_emit_shared_mutation_event(): void {
		$captured = array();
		AdminHttpTransport::emit_success_trigger(
			'Settings saved.',
			null,
			static function ( string $name, string $value ) use ( &$captured ): void {
				$captured[ $name ] = $value;
			}
		);
		self::assertSame(
			array( 'ran-booster:admin-mutation-success' => array( 'message' => 'Settings saved.' ) ),
			json_decode( $captured['HX-Trigger-After-Swap'] ?? '', true )
		);

		$with_operation = AdminHttpTransport::success_trigger_header( 'Credential saved.', 'core:save-access-profile' );
		self::assertIsString( $with_operation );
		self::assertSame(
			array(
				'ran-booster:admin-mutation-success' => array(
					'message'   => 'Credential saved.',
					'operation' => 'core:save-access-profile',
				),
			),
			json_decode( $with_operation, true )
		);
	}
}
