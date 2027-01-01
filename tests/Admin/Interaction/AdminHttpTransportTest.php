<?php
/**
 * Unit tests for AdminHttpTransport: HTMX/POST detection, tick-1/tick-2 nonces,
 * HX-Location vs PRG redirects, and mutation-success trigger headers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\Interaction;

require_once __DIR__ . '/AdminInteractionWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\NonceField;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Dispatcher;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\HtmxResponseCapture;
use RuntimeException;

final class AdminHttpTransportTest extends TestCase {
	use AssertsExceptions;

	/** @var array<string, mixed> */
	private array $previous_server = array();

	/** @var array<string, mixed> */
	private array $previous_post = array();

	#[Before]
	protected function save_superglobals(): void {
		$this->previous_server = $_SERVER;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve superglobal state around transport unit tests.
		$this->previous_post = $_POST;
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'], $_SERVER['REQUEST_METHOD'], $GLOBALS['ran_booster_repository_admin_nonce_result'] );
	}

	#[After]
	protected function restore_superglobals(): void {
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

		foreach ( array( array( 1, true ), array( 2, true ), array( false, false ) ) as $case ) {
			$GLOBALS['ran_booster_repository_admin_nonce_result'] = $case[0];
			self::assertSame( $case[1], AdminHttpTransport::verify_nonce( $nonce, $action ) );
		}

		unset( $GLOBALS['ran_booster_repository_admin_nonce_result'] );
		foreach ( array( '', null, array( $nonce ) ) as $invalid ) {
			self::assertFalse( AdminHttpTransport::verify_nonce( $invalid, $action ) );
		}
		foreach ( array( array( 1, true ), array( 2, true ), array( false, false ), array( 3, false ) ) as $case ) {
			$result = $case[0];
			self::assertSame( $case[1], AdminHttpTransport::verify_nonce( 'token', $action, static fn (): int|false => $result ) );
		}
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
		self::assert_throws(
			RuntimeException::class,
			static fn () => NonceField::assert_htmx_nonce( $action, '_wpnonce', 'ran-booster-test-error', static fn ( string $message ): never => throw new RuntimeException( $message ) ),
			'Expected invalid nonce on trimmed HTMX request to trigger expired responder.',
			'Your session expired. Reload the page and try again.'
		);
	}

	public function test_htmx_location_header_returns_null_for_native_requests(): void {
		self::assertNull( AdminHttpTransport::htmx_location_header( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&saved=1' ) );
	}

	public function test_htmx_location_header_builds_default_and_scoped_payloads_for_htmx(): void {
		$url                        = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&saved=1';
		$path                       = '/wp-admin/admin.php?page=ran-booster-plugins&saved=1';
		$_SERVER['HTTP_HX_REQUEST'] = '  TRUE  ';
		self::assert_hx_location_payload( AdminHttpTransport::htmx_location_header( $url ), $path );
		self::assert_hx_location_payload(
			AdminHttpTransport::htmx_location_header( $url, '#ran-booster-package-edit-region', 'outerHTML show:window:top', 'false' ),
			$path,
			'#ran-booster-package-edit-region',
			'outerHTML show:window:top',
			'false'
		);
	}

	public function test_redirect_emits_hx_location_when_prepared_and_prg_redirect_when_absent(): void {
		$url                        = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview';
		$_SERVER['HTTP_HX_REQUEST'] = ' True ';
		$prepared_location          = AdminHttpTransport::htmx_location_header( $url, swap: 'outerHTML show:window:top' );
		self::assertIsString( $prepared_location );

		$htmx = self::capture_redirect( $url, $prepared_location );
		self::assertSame( 'emitted-htmx', $htmx['outcome'] );
		self::assertNull( $htmx['redirect'] );
		self::assertArrayHasKey( 'HX-Location', $htmx['headers'] );
		self::assert_hx_location_payload( $htmx['headers']['HX-Location'], '/wp-admin/admin.php?page=ran-booster&tab=overview', swap: 'outerHTML show:window:top' );

		foreach ( array( null, '' ) as $absent_location ) {
			$native = self::capture_redirect( $url, $absent_location );
			self::assertSame( 'emitted-native', $native['outcome'] );
			self::assertSame( array(), $native['headers'] );
			self::assertSame( $url, $native['redirect'] );
		}
	}

	public function test_dispatcher_redirect_to_delegates_to_htmx_location_header_without_duplicate_path(): void {
		$dispatcher = new class() extends Dispatcher {
			public ?string $captured_url      = null;
			public ?string $captured_location = null;

			public function __construct() {}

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

		self::assert_throws( RuntimeException::class, static fn () => $dispatcher->invoke_redirect_to( $url ), '', 'delegated-to-htmx-location-header' );
		self::assertSame( $url, $dispatcher->captured_url );
		self::assertNull( $dispatcher->captured_location );

		unset( $_SERVER['HTTP_HX_TARGET'] );
		$dispatcher->captured_url      = null;
		$dispatcher->captured_location = null;
		self::assert_throws( RuntimeException::class, static fn () => $dispatcher->invoke_redirect_to( $url ), '', 'delegated-to-htmx-location-header' );
		self::assert_hx_location_payload( $dispatcher->captured_location, '/wp-admin/admin.php?page=ran-booster-plugins&action=edit&saved=1' );

		unset( $_SERVER['HTTP_HX_REQUEST'] );
		$dispatcher->captured_location = 'sentinel';
		self::assert_throws( RuntimeException::class, static fn () => $dispatcher->invoke_redirect_to( $url ), '', 'delegated-to-htmx-location-header' );
		self::assertNull( $dispatcher->captured_location );
	}

	public function test_success_trigger_helpers_encode_and_emit_shared_mutation_event(): void {
		$captured = HtmxResponseCapture::observe( static fn () => AdminHttpTransport::emit_success_trigger( 'Settings saved.' ) );
		self::assertSame(
			array( 'ran-booster:admin-mutation-success' => array( 'message' => 'Settings saved.' ) ),
			json_decode( $captured->header( 'HX-Trigger-After-Swap' ) ?? '', true )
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

	public function test_send_htmx_ajax_html_supplies_explicit_description_for_http_286(): void {
		foreach ( array(
			array( 286, 'Stop Polling', '<span>settled</span>' ),
			array( 204, '', '' ),
		) as [$status, $expected_description, $body] ) {
			unset( $GLOBALS['ran_booster_interaction_test_status_description'] );
			$echoed   = '';
			$captured = HtmxResponseCapture::observe(
				static function () use ( $status, $body, &$echoed ): void {
					ob_start();
					try {
						AdminHttpTransport::send_htmx_ajax_html( $status, $body );
					} catch ( RuntimeException $exception ) {
						if ( 'ran_booster_test_wp_die' !== $exception->getMessage() ) {
							throw $exception;
						}
					} finally {
						$echoed = (string) ob_get_clean();
					}
				}
			);
			self::assertSame( $status, $captured->status );
			self::assertSame( $expected_description, $GLOBALS['ran_booster_interaction_test_status_description'] ?? null );
			self::assertSame( $body, $echoed );
		}
		unset( $GLOBALS['ran_booster_interaction_test_status_description'] );
	}

	private static function assert_hx_location_payload( ?string $json, string $path, string $target = '#wpbody-content', string $swap = 'outerHTML show:none', ?string $push = null ): void {
		self::assertIsString( $json );
		$expected = array(
			'path'   => $path,
			'target' => $target,
			'select' => $target,
			'swap'   => $swap,
		);
		if ( null !== $push ) {
			$expected['push'] = $push;
		}
		self::assertSame( $expected, json_decode( $json, true ) );
	}

	/** @return array{outcome: ?string, headers: array<string, string>, redirect: ?string} */
	private static function capture_redirect( string $url, ?string $prepared_location ): array {
		$headers  = array();
		$redirect = null;
		$outcome  = null;
		try {
			AdminHttpTransport::redirect(
				$url,
				$prepared_location,
				emit_header: static function ( string $name, string $value ) use ( &$headers ): never {
					$headers[ $name ] = $value;
					throw new RuntimeException( 'emitted-htmx' );
				},
				redirect: static function ( string $target ) use ( &$redirect ): never {
					$redirect = $target;
					throw new RuntimeException( 'emitted-native' );
				}
			);
		} catch ( RuntimeException $exception ) {
			$outcome = $exception->getMessage();
		}

		return array(
			'outcome'  => $outcome,
			'headers'  => $headers,
			'redirect' => $redirect,
		);
	}
}
