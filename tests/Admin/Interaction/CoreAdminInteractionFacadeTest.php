<?php
/**
 * Contract tests for CoreAdminInteractionFacade, signed PRG/HTMX flows, and route boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\Interaction;

use function RAN\Admin\Interaction\wp_make_link_relative;

require_once __DIR__ . '/AdminInteractionWordPressFunctions.php';

use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\BoosterNoticeScope;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\Interaction\AdminInteractionOutcome;
use RAN\Admin\Interaction\AdminInteractionRequest;
use RAN\Admin\Interaction\AdminInteractionTarget;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\Interaction\SignedAdminInteractionFlow;
use RAN\Admin\Interaction\SignedAdminInteractionRequest;
use RAN\Admin\Interaction\TransporterRowAdminInteractionFacade;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Tests\Support\HtmxResponseCapture;
use Throwable;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/** Contracts for CoreAdminInteractionFacade, signed feedback delivery, and route validation. */
#[CoversClass( AdminInteractionRequest::class )]
#[CoversClass( AdminInteractionOutcome::class )]
#[CoversClass( AdminInteractionTarget::class )]
#[CoversClass( CoreAdminInteractionFacade::class )]
#[CoversClass( SignedAdminInteractionFlow::class )]
#[CoversClass( SignedAdminInteractionRequest::class )]
final class CoreAdminInteractionFacadeTest extends TestCase {

	private const string FALLBACK                  = 'The result details are not available. Check the page or Activity for the current state.';
	private const string CANONICAL_URL             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101#ran-booster-repository-webhook-management-operation-heading';
	private const string TRANSPORTER_CANONICAL_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability#ran-booster-portability-wp-pusher';

	/** @var list<array{0: string, 1: string}> */
	private array $headers = array();

	/** @var list<int> */
	private array $statuses = array();

	/** @var list<string> */
	private array $redirects = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->headers   = array();
		$this->statuses  = array();
		$this->redirects = array();

		$GLOBALS['ran_booster_interaction_test_actions']      = array();
		$GLOBALS['ran_booster_interaction_test_translations'] = array();
		$GLOBALS['ran_booster_interaction_test_meta']         = array();
		unset( $GLOBALS['ran_booster_notice_scope_screen'], $GLOBALS['ran_booster_interaction_test_user'], $GLOBALS['ran_booster_interaction_test_blog'], $GLOBALS['ran_booster_interaction_test_write_fails'], $GLOBALS['ran_booster_interaction_test_multisite'], $GLOBALS['ran_booster_interaction_test_nonce_tick'] );
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'] );
	}

	public function test_core_publishes_an_independent_versioned_ready_facade(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static local bootstrap contract.
		$bootstrap = file_get_contents( dirname( __DIR__, 3 ) . '/ran-booster.php' );

		self::assertIsString( $bootstrap );
		self::assertSame( 3, AdminInteractionFacade::API_VERSION );
		self::assertStringContainsString( "RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3", $bootstrap );
		self::assertStringContainsString( "do_action( 'ran_booster_admin_interaction_ready', \$admin_interaction )", $bootstrap );
	}

	public function test_request_and_outcome_reject_unbounded_public_values(): void {
		$this->expectException( InvalidArgumentException::class );
		AdminInteractionRequest::provider_repositories( 'not-namespaced', self::CANONICAL_URL, 'assisted-hooks-error' );
	}

	#[TestWith( array( "fixture:review\n", 'fixture:row', 'error' ) )]
	#[TestWith( array( 'fixture:review', "fixture:row\n", 'error' ) )]
	#[TestWith( array( 'fixture:review', 'fixture:row', "error\n" ) )]
	public function test_request_rejects_ids_with_a_trailing_newline( string $operation, string $row_namespace, string $error_id ): void {
		$this->expectException( InvalidArgumentException::class );
		AdminInteractionRequest::transporter_migration_source_row( $operation, $row_namespace, self::TRANSPORTER_CANONICAL_URL, $error_id );
	}

	#[TestWith( array( "fixture:review\n", 'row', '#row', 'error' ) )]
	#[TestWith( array( 'fixture:review', "row\n", '#row', 'error' ) )]
	#[TestWith( array( 'fixture:review', 'row', "#row\n", 'error' ) )]
	#[TestWith( array( 'fixture:review', 'row', '#row', "error\n" ) )]
	public function test_signed_request_rejects_ids_with_a_trailing_newline( string $operation, string $key, string $selector, string $error_id ): void {
		$this->expectException( InvalidArgumentException::class );
		new SignedAdminInteractionRequest( $operation, $key, $selector, self::CANONICAL_URL, $error_id );
	}

	public function test_provider_profile_rejects_a_provider_with_a_trailing_newline(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Provider profile interaction route is invalid.' );
		$this->facade()->provider_profile_request( 'save-access-profile', "fixture\n" );
	}

	public function test_repositories_panel_rejects_a_tab_with_an_encoded_trailing_newline(): void {
		$url     = str_replace( 'tab=gh', 'tab=gh%0A', self::CANONICAL_URL );
		$request = AdminInteractionRequest::provider_repositories( 'fixture:review', $url, 'error' );

		$this->expectException( InvalidArgumentException::class );
		$this->facade()->is_enhanced_request( $request );
	}

	public function test_outcome_rejects_control_characters_and_fixes_unexpected_copy(): void {
		$request = $this->request();

		self::assert_throws(
			InvalidArgumentException::class,
			static fn () => AdminInteractionOutcome::success( $request, "Unsafe\nmessage" ),
			failure_message: 'Control characters must be rejected.'
		);

		$failure = AdminInteractionOutcome::unexpected_failure( $request );
		self::assertSame( 500, $failure->status() );
		self::assertSame( 'We could not complete that request. Please try again.', $failure->message() );
	}

	public function test_unexpected_failure_uses_the_plugin_translation_domain(): void {
		$source = 'We could not complete that request. Please try again.';
		$GLOBALS['ran_booster_interaction_test_translations'] = array(
			'ran-booster' => array( $source => 'Nous n’avons pas pu effectuer cette demande. Veuillez réessayer.' ),
		);

		$failure = AdminInteractionOutcome::unexpected_failure( $this->request() );

		self::assertSame( 'Nous n’avons pas pu effectuer cette demande. Veuillez réessayer.', $failure->message() );
	}

	public function test_core_renders_only_the_allowlisted_provider_panel_contract(): void {
		$facade     = $this->facade();
		$attributes = $this->capture_output( fn () => $facade->render_form_attributes( $this->request() ) );

		self::assertStringContainsString( ' data-ran-booster-enhanced-mutation', $attributes );
		self::assertStringContainsString( ' data-ran-booster-error-target="#repository-webhook-management-error"', $attributes );
		self::assertStringContainsString( ' hx-post="/wp-admin/admin-post.php"', $attributes );
		self::assertSame( 2, substr_count( $attributes, '#ran-booster-provider-profile-region' ) );
		self::assertStringContainsString( ' hx-sync="this:drop"', $attributes );
		self::assertStringContainsString( '&quot;repository-webhook-management:manage-webhook&quot;', $attributes );

		$this->expectException( InvalidArgumentException::class );
		$facade->render_form_attributes(
			$this->request( 'https://attacker.example/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories' )
		);
	}

	public function test_enhanced_request_requires_the_exact_target_and_declared_values(): void {
		$facade  = $this->facade();
		$request = $this->request();
		$this->set_enhanced_request();

		self::assertTrue( $facade->is_enhanced_request( $request ) );

		$_POST['ran_booster_interaction']['operation'] = 'other-addon:operation';
		self::assertFalse( $facade->is_enhanced_request( $request ) );
	}

	public function test_transporter_row_target_is_core_derived_and_route_bounded(): void {
		$facade  = $this->facade();
		$request = $this->transporter_request();

		self::assertInstanceOf( TransporterRowAdminInteractionFacade::class, $facade );
		self::assertSame( AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE, $request->target() );
		self::assertMatchesRegularExpression( '/^transporter_migration_source_[a-f0-9]{32}$/', $request->target_key() );
		self::assertMatchesRegularExpression( '/^ran-booster-transporter-migration-source-[a-f0-9]{32}$/', $request->target_element_id() );

		$attributes = $this->capture_output( static fn () => $facade->render_form_attributes( $request ) );
		self::assertSame( 2, substr_count( $attributes, $request->target_selector() ) );

		$this->expectException( InvalidArgumentException::class );
		$facade->render_form_attributes(
			$this->transporter_request( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability&source=12' )
		);
	}

	public function test_transporter_target_requires_a_complete_instance(): void {
		$target   = AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE;
		$instance = str_repeat( 'a', 32 );
		self::assertSame( 'transporter_migration_source_' . $instance, $target->key( $instance ) );
		self::assertSame( '#ran-booster-transporter-migration-source-' . $instance, $target->selector( $instance ) );

		foreach ( array( null, '', 'invalid', str_repeat( 'a', 31 ), $instance . "\n" ) as $invalid ) {
			foreach ( array( 'key', 'selector' ) as $method ) {
				self::assert_throws(
					InvalidArgumentException::class,
					static fn () => 'key' === $method ? $target->key( $invalid ) : $target->selector( $invalid ),
					'Transporter migration targets require a Core-derived row instance.',
					'Expected an invalid migration instance to be rejected.'
				);
			}
		}
	}

	public function test_transporter_enhanced_success_returns_one_exact_row_fragment(): void {
		$facade  = $this->facade();
		$request = $this->transporter_request();
		$this->set_enhanced_request( $request->operation(), $request->target_key(), $request->target_element_id() );

		$html = $this->capture_termination(
			static fn () => $facade->respond_with_transporter_row_fragment(
				AdminInteractionOutcome::success( $request, 'Package checked.' ),
				static function ( string $element_id ): void {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Exact Core-derived safe element ID fixture.
					echo '<tr id="' . $element_id . '"><td>Checked</td></tr>';
				}
			)
		);

		self::assertSame( array( 200 ), $this->statuses );
		self::assertSame( '<tr id="' . $request->target_element_id() . '"><td>Checked</td></tr>', $html );
		self::assertSame( wp_make_link_relative( self::TRANSPORTER_CANONICAL_URL ), $this->header( 'HX-Replace-Url' ) );
		self::assertStringContainsString( 'Package checked.', (string) $this->header( 'HX-Trigger-After-Swap' ) );
		self::assertSame( array(), $this->redirects );
	}

	public function test_transporter_row_fragment_keeps_prg_when_request_is_not_enhanced(): void {
		$facade   = $this->facade();
		$request  = $this->transporter_request();
		$rendered = false;

		$this->capture_termination(
			static function () use ( $facade, $request, &$rendered ): void {
				$facade->respond_with_transporter_row_fragment(
					AdminInteractionOutcome::success( $request, 'Package checked.' ),
					static function () use ( &$rendered ): void {
						$rendered = true;
					}
				);
			}
		);

		self::assertFalse( $rendered );
		self::assertCount( 1, $this->redirects );
		self::assertStringContainsString( 'ran_booster_interaction_outcome=success', $this->redirects[0] );
		$this->load_query_from_url( $this->redirects[0] );
		$facade->prepare_pending_feedback();
		self::assertCount( 1, $this->admin_notices() );
	}

	#[TestWith( array( '<tr id="%s"></tr><tr id="other-row"></tr>' ), 'sibling row' )]
	#[TestWith( array( '<tr id="%s"><td><tr id="nested-row"></tr></td></tr>' ), 'nested row' )]
	public function test_invalid_transporter_row_fragment_refreshes_after_truthful_success( string $invalid_fragment ): void {
		$facade  = $this->facade();
		$request = $this->transporter_request();
		$this->set_enhanced_request( $request->operation(), $request->target_key(), $request->target_element_id() );

		$html = $this->capture_termination(
			static fn () => $facade->respond_with_transporter_row_fragment(
				AdminInteractionOutcome::success( $request, 'Package checked.' ),
				static function ( string $element_id ) use ( $invalid_fragment ): void {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Deliberately invalid closed local fragments exercise rejection.
					printf( $invalid_fragment, $element_id );
				}
			)
		);

		self::assertSame( '', $html );
		self::assertSame( array( 200 ), $this->statuses );
		self::assertSame( 'true', $this->header( 'HX-Refresh' ) );
		self::assertStringContainsString( 'Package checked.', (string) $this->header( 'HX-Trigger' ) );
	}

	public function test_enhanced_success_reloads_the_provider_view_with_signed_feedback(): void {
		$facade = $this->facade();
		$this->set_enhanced_request();

		$this->capture_termination(
			fn () => $facade->respond( AdminInteractionOutcome::success( $this->request(), 'GitHub webhook configured.' ) )
		);

		// A located swap would carry the message only on its follow-up request, where nothing shows it.
		$redirect = $this->assert_htmx_redirect();
		self::assertStringNotContainsString( 'configured', rawurldecode( $redirect ) );

		$this->load_query_from_url( $redirect );
		$this->headers = array();
		$this->clear_htmx_request();
		self::assertStringContainsString( 'GitHub webhook configured.', $this->render_single_pending_notice( $facade ) );
	}

	#[TestWith( array( 'ran_booster_interaction_outcome', 'validation_failure' ), 'tampered outcome' )]
	#[TestWith( array( 'repository', '202' ), 'replayed for another repository' )]
	public function test_tampered_or_replayed_pending_feedback_is_ignored( string $field, string $value ): void {
		$facade = $this->facade();
		$this->set_enhanced_request();
		$this->capture_termination(
			fn () => $facade->respond( AdminInteractionOutcome::success( $this->request(), 'Original success.' ) )
		);
		$this->load_query_from_url( (string) $this->header( 'HX-Redirect' ) );
		$_GET[ $field ] = $value;
		$this->set_htmx_headers();
		$observed = HtmxResponseCapture::observe( static fn () => $facade->prepare_pending_feedback() );

		self::assertSame( array(), $observed->headers );
	}

	public function test_enhanced_failure_uses_core_escaped_persistent_error(): void {
		$facade = $this->facade();
		$this->set_enhanced_request();

		$html = $this->capture_termination(
			fn () => $facade->respond(
				AdminInteractionOutcome::validation_failure( $this->request(), 'Could not verify <the hook>.' )
			)
		);

		$this->assert_htmx_validation_error_headers( '#repository-webhook-management-error' );
		self::assertStringContainsString( 'Could not verify &lt;the hook&gt;.', $html );
		self::assertStringNotContainsString( '<the hook>', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="error"', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-scope="global"', $html );
		self::assertStringContainsString( 'role="alert" tabindex="-1"', $html );
		self::assertStringContainsString( 'class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error', $html );
		self::assertMatchesRegularExpression( '~<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>Could not verify &lt;the hook&gt;\.</p></div><svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg></div>~', $html );
	}

	#[TestWith( array( 'success', 'GitHub webhook configured.', 'success', 'status', 'GitHub webhook configured.' ), 'success' )]
	#[TestWith( array( 'accepted', 'Request accepted.', 'info', 'status', 'Request accepted.' ), 'accepted' )]
	#[TestWith( array( 'validation_failure', 'Could not verify <the hook>.', 'error', 'alert', 'Could not verify &lt;the hook&gt;.' ), 'validation failure' )]
	#[TestWith( array( 'unexpected_failure', null, 'error', 'alert', 'We could not complete that request. Please try again.' ), 'unexpected failure' )]
	public function test_normal_request_retains_signed_post_redirect_get_notice(
		string $kind,
		?string $input_message,
		string $intent,
		string $role,
		string $expected_message
	): void {
		$facade  = $this->facade();
		$outcome = $this->outcome_for( $this->request(), $kind, $input_message );
		$this->capture_termination( static fn () => $facade->respond( $outcome ) );

		self::assertCount( 1, $this->redirects );
		$this->load_query_from_url( $this->redirects[0] );
		$html = $this->render_single_pending_notice( $facade );

		self::assertStringContainsString( 'class="notice notice-' . $intent . '"', $html );
		self::assertStringContainsString( 'role="' . $role . '"', $html );
		self::assertStringContainsString( '<p>' . $expected_message . '</p></div>', $html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-notice', $html );
	}

	#[TestWith( array( 'success', 'Secret-looking success text.' ), 'success' )]
	#[TestWith( array( 'accepted', 'Accepted text.' ), 'accepted' )]
	#[TestWith( array( 'validation_failure', 'Failure text.' ), 'validation failure' )]
	public function test_no_outcome_redirect_carries_display_text( string $kind, string $message ): void {
		$outcome = $this->outcome_for( $this->request(), $kind, $message );
		$url     = $this->redirect_for( $outcome );

		self::assertStringNotContainsString( 'message', $url );
		self::assertStringNotContainsString( rawurlencode( $outcome->message() ), $url );
		self::assertStringNotContainsString( 'text', $url );
		// Negative control: the text is held server-side, so the check above could fail.
		self::assertSame( $outcome->message(), $this->held_row()['message'] );
	}

	#[TestWith( array( 'Add-on saved.' ), 'plain' )]
	#[TestWith( array( 'Path C:\\Temp saved.' ), 'single backslash' )]
	#[TestWith( array( 'UNC \\\\server\\share saved.' ), 'double backslash' )]
	public function test_outcome_text_round_trips_through_the_one_shot_row( string $message ): void {
		$url  = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), $message ) );
		$html = $this->pending_html( $url );

		self::assertStringContainsString( '<p>' . htmlspecialchars( $message, ENT_QUOTES ) . '</p>', $html );
		self::assertStringNotContainsString( self::FALLBACK, $html );
		self::assertNull( $this->held_row(), 'The claim must delete the row.' );
	}

	public function test_outcome_text_is_one_shot_and_a_no_javascript_reload_shows_the_neutral_fallback(): void {
		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Saved once.' ) );

		self::assertStringContainsString( 'Saved once.', $this->pending_html( $url ) );
		$reload = $this->pending_html( $url );
		self::assertStringContainsString( self::FALLBACK, $reload );
		self::assertStringContainsString( 'notice notice-info', $reload );
		self::assertStringContainsString( 'role="status"', $reload );
		self::assertStringNotContainsString( 'Saved once.', $reload );
	}

	public function test_another_user_never_receives_the_text_and_sees_only_the_fallback(): void {
		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Private.' ) );
		$GLOBALS['ran_booster_interaction_test_user'] = 2;
		$html = $this->pending_html( $url );
		unset( $GLOBALS['ran_booster_interaction_test_user'] );

		self::assertStringNotContainsString( 'Private.', $html );
		self::assertStringContainsString( self::FALLBACK, $html );
		self::assertNotNull( $this->held_row(), 'The owner keeps their own row.' );
	}

	public function test_text_is_scoped_to_the_site_that_wrote_it(): void {
		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Site one.' ) );
		$GLOBALS['ran_booster_interaction_test_blog'] = 2;
		$html = $this->pending_html( $url );
		unset( $GLOBALS['ran_booster_interaction_test_blog'] );

		self::assertStringNotContainsString( 'Site one.', $html );
		self::assertStringContainsString( self::FALLBACK, $html );
		self::assertSame( 1, $this->held_row()['site'] );
		self::assertStringContainsString( 'Site one.', $this->pending_html( $url ) );
	}

	public function test_expired_text_shows_the_fallback_and_is_deleted(): void {
		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Old.' ) );
		$this->expire_held_row();
		$html = $this->pending_html( $url );

		self::assertStringContainsString( self::FALLBACK, $html );
		self::assertStringNotContainsString( 'Old.', $html );
		self::assertNull( $this->held_row() );
	}

	public function test_an_expired_row_is_reaped_on_admin_init_without_any_marker(): void {
		$this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Abandoned.' ) );
		$_GET = array();
		$this->expire_held_row();
		$this->facade()->prepare_pending_feedback();

		self::assertNull( $this->held_row() );
	}

	public function test_an_unexpired_row_survives_admin_init_without_its_marker(): void {
		$this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Pending.' ) );
		$_GET = array();
		$this->facade()->prepare_pending_feedback();

		self::assertNotNull( $this->held_row() );
	}

	public function test_a_failed_write_falls_back_to_the_neutral_notice(): void {
		$GLOBALS['ran_booster_interaction_test_write_fails'] = true;
		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Lost.' ) );
		unset( $GLOBALS['ran_booster_interaction_test_write_fails'] );
		$html = $this->pending_html( $url );

		self::assertStringContainsString( self::FALLBACK, $html );
		self::assertStringNotContainsString( 'Lost.', $html );
		self::assertStringNotContainsStringIgnoringCase( 'retry', self::FALLBACK );
		self::assertStringNotContainsStringIgnoringCase( 'failed', self::FALLBACK );
	}

	public function test_the_fallback_is_neutral_for_every_kind_and_never_a_timed_success_event(): void {
		foreach ( array(
			array( 'success', 'S.' ),
			array( 'accepted', 'A.' ),
			array( 'validation_failure', 'V.' ),
		) as [ $kind, $message ] ) {
			$GLOBALS['ran_booster_interaction_test_meta'] = array();
			$url = $this->redirect_for( $this->outcome_for( $this->request(), $kind, $message ) );
			$GLOBALS['ran_booster_interaction_test_meta'] = array();
			$html = $this->pending_html( $url );
			self::assertStringContainsString( 'notice notice-info', $html );
			self::assertStringContainsString( self::FALLBACK, $html );
		}

		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Gone.' ) );
		$GLOBALS['ran_booster_interaction_test_meta'] = array();
		$this->load_query_from_url( $url );
		$this->set_htmx_headers();
		$observed = HtmxResponseCapture::observe( fn () => $this->facade()->prepare_pending_feedback() );

		self::assertNull( $observed->header( 'HX-Trigger-After-Swap' ) );
		self::assertNotNull( $observed->header( 'HX-Replace-Url' ) );
	}

	#[TestWith( array( 'ran_booster_interaction_outcome', 'validation_failure' ), 'wrong kind' )]
	#[TestWith( array( '_ran_booster_interaction_nonce', 'forged' ), 'wrong nonce' )]
	public function test_a_wrong_kind_or_wrong_nonce_shows_nothing_even_with_a_held_row( string $field, string $value ): void {
		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Real.' ) );
		$this->load_query_from_url( $url );
		$_GET[ $field ] = $value;
		$this->facade()->prepare_pending_feedback();

		self::assertArrayNotHasKey( 'admin_notices', $GLOBALS['ran_booster_interaction_test_actions'] );
		self::assertNotNull( $this->held_row(), 'A rejected marker must not consume the row.' );
	}

	#[TestWith( array( 1 ), 'current tick' )]
	#[TestWith( array( 2 ), 'previous tick' )]
	public function test_pending_feedback_accepts_both_valid_nonce_ticks_and_rejects_an_invalid_nonce( int $tick ): void {
		$url = $this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Held across ticks.' ) );
		$GLOBALS['ran_booster_interaction_test_nonce_tick'] = $tick;

		$this->load_query_from_url( $url );
		$_GET['_ran_booster_interaction_nonce'] = 'forged';
		$this->facade()->prepare_pending_feedback();
		self::assertArrayNotHasKey( 'admin_notices', $GLOBALS['ran_booster_interaction_test_actions'] );
		self::assertNotNull( $this->held_row(), 'An invalid nonce must not consume the row.' );

		$html = $this->pending_html( $url );
		self::assertStringContainsString( 'Held across ticks.', $html );
		self::assertNull( $this->held_row(), 'A valid nonce on either tick claims the row.' );
	}

	public function test_no_outcome_row_carries_a_secret_shaped_event_id(): void {
		$this->redirect_for( AdminInteractionOutcome::success( $this->request(), 'Bounded.' ) );

		self::assertSame( array( 'at', 'site', 'action', 'message' ), array_keys( (array) $this->held_row() ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_success_and_accepted_use_the_feedback_host_and_failures_and_fallback_stay_notices_on_booster_screens(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_notice_scope_screen'] = (object) array( 'id' => 'toplevel_page_ran-booster' );
		$request                                    = $this->request();
		$render                                     = function ( AdminInteractionOutcome $outcome, bool $lose_row = false ): string {
			$GLOBALS['ran_booster_interaction_test_meta'] = array();
			$url = $this->redirect_for( $outcome );
			if ( $lose_row ) {
				$GLOBALS['ran_booster_interaction_test_meta'] = array();
			}
			$this->pending_html( $url );

			return $this->capture_output( static fn () => BoosterNoticeScope::render_shell_notices() );
		};

		foreach ( array(
			array( AdminInteractionOutcome::success( $request, 'Add-on saved <it>.' ), 'interaction_success', 'success', 'Add-on saved &lt;it&gt;.' ),
			array( AdminInteractionOutcome::accepted( $request, 'Queued.' ), 'interaction_accepted', 'info', 'Queued.' ),
		) as [ $outcome, $key, $intent, $text ] ) {
			$html = $render( $outcome );
			self::assertStringContainsString( '<div class="ran-booster-feedback" data-ran-booster-feedback>', $html );
			self::assertStringContainsString( 'data-feedback-key="' . $key . '" data-intent="' . $intent . '" role="status">' . $text . '</div>', $html );
			self::assertStringNotContainsString( 'notice notice-', $html );
		}

		foreach ( array(
			array( AdminInteractionOutcome::validation_failure( $request, 'Could not <verify>.' ), 'interaction_validation_failure' ),
			array( AdminInteractionOutcome::unexpected_failure( $request ), 'interaction_unexpected_failure' ),
		) as [ $failure, $key ] ) {
			$html = $render( $failure );
			self::assertStringContainsString( 'notice notice-error', $html );
			self::assertStringContainsString( 'role="alert"', $html );
			// The notice carries the key, so the host takes it, shows a pointer and strips the address.
			self::assertStringContainsString( 'data-feedback-key="' . $key . '"', $html );
			self::assertStringNotContainsString( 'data-ran-booster-feedback', $html );
		}

		$html = $render( AdminInteractionOutcome::success( $request, 'Gone.' ), true );
		self::assertStringContainsString( 'notice notice-info', $html );
		self::assertStringContainsString( self::FALLBACK, $html );
		self::assertStringNotContainsString( 'data-ran-booster-feedback', $html, 'The fallback is persistent, not a timed snackbar.' );
		self::assertStringNotContainsString( 'data-feedback-key', $html );
	}

	public function test_register_owns_only_the_pending_feedback_hook(): void {
		$this->facade()->register();

		self::assertArrayHasKey( 'admin_init', $GLOBALS['ran_booster_interaction_test_actions'] );
		self::assertCount( 1, $GLOBALS['ran_booster_interaction_test_actions']['admin_init'] );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: array<string, string>}> */
	public static function provider_profile_success_cases(): array {
		return array(
			'save access profile'    => array(
				'save-access-profile',
				'credentials',
				'Repository credential saved.',
				array(
					's'        => 'Deployment',
					'kind'     => 'api-key',
					'status'   => 'ready',
					'orderby'  => 'usage',
					'order'    => 'desc',
					'paged'    => '2',
					'per_page' => '50',
				),
			),
			'save webhook profile'   => array( 'save-webhook-profile', 'signing-secrets', 'Push-to-Deploy secret saved.', array() ),
			// A delete answers the same way: its message is shown by the page it reloads, not by a follow-up swap.
			'delete access profile'  => array( 'delete-access-profile', 'credentials', 'Repository credential removed.', array() ),
			'delete webhook profile' => array( 'delete-webhook-profile', 'signing-secrets', 'Push-to-Deploy secret removed.', array() ),
		);
	}

	/** @param array<string, string> $list_args */
	#[DataProvider( 'provider_profile_success_cases' )]
	public function test_core_provider_profile_success_uses_signed_full_page_navigation(
		string $action,
		string $view,
		string $message,
		array $list_args
	): void {
		$_GET    = array_merge( array( 'view' => $view ), $list_args );
		$facade  = $this->facade();
		$request = $facade->provider_profile_request( $action, 'fixture' );
		$this->set_enhanced_request( 'core:' . $action, ProviderProfileAdminController::TARGET_KEY );
		$_POST['ran_booster']['secret'] = 'secret-canary-provider-profile';

		$this->capture_termination( static fn () => $facade->respond_to_provider_profile_success( $request, $message ) );

		$redirect = $this->assert_htmx_redirect();
		foreach ( $this->headers as $header ) {
			self::assertStringNotContainsString( 'secret-canary', $header[1] );
		}

		$query = $this->load_query_from_url( $redirect );
		self::assertSame( 'core:' . $action, $query['ran_booster_interaction_operation'] ?? null );
		self::assertSame( $request->canonical_url, $query['ran_booster_interaction_return'] ?? null );
		$this->headers = array();
		$this->clear_htmx_request();
		$html = $this->render_single_pending_notice( $facade );
		self::assertStringContainsString( 'notice notice-success', $html );
		self::assertStringContainsString( $message, $html );
	}

	public function test_core_provider_profile_save_keeps_native_signed_prg_fallback(): void {
		$facade       = $this->facade();
		$_GET['view'] = 'credentials';
		$request      = $facade->provider_profile_request( 'save-access-profile', 'fixture' );

		$this->capture_termination(
			static fn () => $facade->respond_to_provider_profile_success( $request, 'Repository credential saved.' )
		);

		self::assertSame( array(), $this->headers );
		self::assertSame( array(), $this->statuses );
		self::assertCount( 1, $this->redirects );
		$this->load_query_from_url( $this->redirects[0] );
		$facade->prepare_pending_feedback();
		self::assertCount( 1, $this->admin_notices() );
	}

	/** @return array<string, array{0: string, 1: mixed, 2: string}> */
	public static function webhook_profile_canonical_url_cases(): array {
		return array(
			'valid repository detail'  => array( 'repositories', 'repository:42/example', '&panel=repositories&repository=repository%3A42%2Fexample' ),
			'array repository dropped' => array( 'repositories', array( '101' ), '&panel=repositories' ),
			'blank repository dropped' => array( 'repositories', '  ', '&panel=repositories' ),
			'DEL char dropped'         => array( 'repositories', "repo\x7f", '&panel=repositories' ),
			'overlong id dropped'      => array( 'repositories', str_repeat( 'a', 192 ), '&panel=repositories' ),
			'push-to-deploy panel'     => array( 'push-to-deploy', null, '&panel=push-to-deploy' ),
			'removed status panel'     => array( 'status', null, '' ),
			'removed receiver panel'   => array( 'webhook-receiver', null, '' ),
		);
	}

	#[DataProvider( 'webhook_profile_canonical_url_cases' )]
	public function test_core_webhook_profile_request_preserves_bounded_repository_detail(
		string $panel,
		mixed $repository,
		string $expected_suffix
	): void {
		$_GET = array( 'panel' => $panel );
		if ( null !== $repository ) {
			$_GET['repository'] = $repository;
		}
		$request = $this->facade()->provider_profile_request( 'save-webhook-profile', 'fixture' );

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture' . $expected_suffix,
			$request->canonical_url
		);
	}

	#[TestWith( array( 'repo-id ' ), 'padded id' )]
	#[TestWith( array( 'repo+id%20&view#part' ), 'query characters' )]
	public function test_signed_profile_return_preserves_the_exact_repository_detail( string $repository_id ): void {
		$facade  = $this->facade();
		$_GET    = array(
			'panel'      => 'repositories',
			'repository' => $repository_id,
		);
		$request = $facade->provider_profile_request( 'save-webhook-profile', 'fixture' );
		$this->capture_termination(
			static fn () => $facade->respond_to_provider_profile_success( $request, 'Signing secret saved.' )
		);

		self::assertCount( 1, $this->redirects );
		$query = $this->load_query_from_url( $this->redirects[0] );
		self::assertSame( $repository_id, $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
		$facade->prepare_pending_feedback();
		self::assertCount( 1, $this->admin_notices() );
	}

	/** @param non-empty-string $base */
	#[TestWith( array( false, 'https://example.test/wp-admin/admin.php' ), 'single-site' )]
	#[TestWith( array( true, 'https://example.test/wp-admin/network/admin.php' ), 'multisite' )]
	public function test_a_signed_rotation_marker_survives_the_save_return_on_single_site_and_multisite( bool $multisite, string $base ): void {
		$GLOBALS['ran_booster_interaction_test_multisite'] = $multisite;
		$_GET     = array( 'view' => 'signing-secrets' );
		$facade   = $this->facade();
		$rotation = ProviderProfileAdminController::rotation_args( 'fixture', 'webhook_owner' );
		$request  = $facade->provider_profile_request( 'save-webhook-profile', 'fixture', $rotation );

		self::assertStringStartsWith( $base . '?page=ran-booster&tab=fixture', $request->canonical_url );
		self::assertStringContainsString( 'ran_booster_rotated_secret=webhook_owner', $request->canonical_url );

		$this->capture_termination(
			static fn () => $facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' )
		);
		self::assertCount( 1, $this->redirects );
		self::assertStringStartsWith( $base, $this->redirects[0] );
		$this->load_query_from_url( $this->redirects[0] );
		$facade->prepare_pending_feedback();
		self::assertCount( 1, $this->admin_notices(), 'The signed return keeps the marker.' );
		self::assertSame( 'webhook_owner', $facade->verified_rotated_webhook( 'fixture' ) );
		self::assertNull( $facade->verified_rotated_webhook( 'other' ) );
	}

	/** @return iterable<string, array{0: string, 1: bool}> */
	public static function rotation_reload_cases(): iterable {
		foreach ( array( '', 'Acme & Co', 'Acme+Co', 'Acme #2' ) as $search ) {
			foreach ( array( false, true ) as $enhanced ) {
				yield ( $enhanced ? 'HTMX' : 'Native' ) . ( '' === $search ? '' : ' (' . $search . ')' ) => array( $search, $enhanced );
			}
		}
	}

	// Reloading the unchanged signed redirect URL (native or HTMX) after the held result is consumed clears the rotation marker,
	// including when search filters contain &, +, or # characters that WordPress add_query_arg() requires callers to encode.
	#[DataProvider( 'rotation_reload_cases' )]
	public function test_reloading_signed_redirect_clears_rotation_marker( string $search, bool $enhanced ): void {
		$_GET    = array( 'view' => 'signing-secrets' ) + ( '' === $search ? array() : array( 's' => $search ) );
		$facade  = $this->facade();
		$request = $facade->provider_profile_request(
			'save-webhook-profile',
			'fixture',
			ProviderProfileAdminController::rotation_args( 'fixture', 'webhook_owner' )
		);
		if ( $enhanced ) {
			$this->set_enhanced_request( 'core:save-webhook-profile', ProviderProfileAdminController::TARGET_KEY );
		}
		$this->capture_termination(
			static fn () => $facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' )
		);
		$this->clear_htmx_request();
		$destination = $enhanced ? ( $this->header( 'HX-Redirect' ) ?? '' ) : ( $this->redirects[0] ?? '' );
		self::assertNotSame( '', $destination );
		$loaded = $this->load_query_from_url( $destination );
		if ( '' !== $search ) {
			self::assertSame( $search, $loaded['s'] ?? null );
		}

		$facade->prepare_pending_feedback();
		self::assertCount( 1, $this->admin_notices(), 'first load' );
		self::assertSame( 'webhook_owner', $facade->verified_rotated_webhook( 'fixture' ), 'first load' );

		$facade->prepare_pending_feedback();
		self::assertNull( $facade->verified_rotated_webhook( 'fixture' ), 'reload clears marker' );
	}

	#[TestWith( array( 'save-webhook-profile', 'success', 'forged_nonce', 'Push-to-Deploy secret saved.', 0 ), 'forged nonce' )]
	#[TestWith( array( 'delete-webhook-profile', 'success', 'request', 'Push-to-Deploy secret removed.', 0 ), 'delete with rotation arg' )]
	#[TestWith( array( 'delete-webhook-profile', 'success', 'appended', 'Push-to-Deploy secret removed.', 1 ), 'delete with appended arg' )]
	#[TestWith( array( 'save-webhook-profile', 'validation_failure', 'request', 'Enter the Push-to-Deploy secret.', null ), 'validation failure' )]
	public function test_rejected_rotation_markers_never_expose_a_rotated_webhook(
		string $action,
		string $response_kind,
		string $rotation_placement,
		string $message,
		?int $expected_notices
	): void {
		$_GET     = array( 'view' => 'signing-secrets' );
		$facade   = $this->facade();
		$rotation = ProviderProfileAdminController::rotation_args( 'fixture', 'webhook_owner' );
		$request  = $facade->provider_profile_request(
			$action,
			'fixture',
			'appended' === $rotation_placement ? array() : $rotation
		);

		$this->capture_termination(
			static fn () => 'validation_failure' === $response_kind
				? $facade->respond_to_provider_profile_validation_failure( $request, $message )
				: $facade->respond_to_provider_profile_success( $request, $message )
		);

		$this->load_query_from_url( $this->redirects[0] );
		if ( 'forged_nonce' === $rotation_placement ) {
			$_GET[ ProviderProfileAdminController::ROTATED_SECRET_NONCE ] = 'forged';
		} elseif ( 'appended' === $rotation_placement ) {
			$_GET += $rotation;
		}

		$facade->prepare_pending_feedback();
		if ( null !== $expected_notices ) {
			self::assertCount( $expected_notices, $this->admin_notices() );
		}
		self::assertNull( $facade->verified_rotated_webhook( 'fixture' ) );
	}

	public function test_core_provider_profile_failure_is_local_for_htmx_and_prg_for_no_java_script(): void {
		$facade       = $this->facade();
		$_GET['view'] = 'signing-secrets';
		$request      = $facade->provider_profile_request( 'save-webhook-profile', 'fixture' );
		$this->set_enhanced_request( 'core:save-webhook-profile', ProviderProfileAdminController::TARGET_KEY );
		$_POST['ran_booster']['secret'] = 'secret-canary-provider-profile';

		$html = $this->capture_termination(
			static fn () => $facade->respond_to_provider_profile_validation_failure( $request, 'Enter the Push-to-Deploy secret.' )
		);

		$this->assert_htmx_validation_error_headers( '#ran-booster-webhook-profile-error' );
		self::assertNull( $this->header( 'HX-Location' ) );
		self::assertSame( array(), $this->redirects );
		self::assertStringContainsString( 'Enter the Push-to-Deploy secret.', $html );
		self::assertStringNotContainsString( 'secret-canary', $html );
		self::assertNull( $this->header( 'HX-Trigger-After-Swap' ) );

		$this->headers  = array();
		$this->statuses = array();
		$this->clear_htmx_request();
		$this->capture_termination(
			static fn () => $facade->respond_to_provider_profile_validation_failure( $request, 'Enter the Push-to-Deploy secret.' )
		);

		self::assertCount( 1, $this->redirects );
		self::assertStringContainsString( 'ran_booster_interaction_outcome=validation_failure', $this->redirects[0] );
	}

	public function test_core_provider_profile_route_rejects_an_operation_view_mismatch(): void {
		$_GET['view'] = 'signing-secrets';

		$this->expectException( InvalidArgumentException::class );
		$this->facade()->provider_profile_request( 'save-access-profile', 'fixture' );
	}

	public function test_save_webhook_profile_accepts_distinct_manual_setup_error_region_and_rejects_arbitrary_regions(): void {
		$facade  = $this->facade();
		$request = $facade->provider_profile_request(
			'save-webhook-profile',
			'fixture',
			array(),
			ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION
		);

		self::assertSame( ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION, $request->error_region_id );

		// Non-HTMX signed redirect with manual-setup error region verifies cleanly on landing.
		$this->capture_termination(
			static fn () => $facade->respond_to_provider_profile_validation_failure(
				$request,
				'Choose a managed repository for this webhook secret.'
			)
		);
		self::assertCount( 1, $this->redirects );
		$this->load_query_from_url( $this->redirects[0] );
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		$facade->prepare_pending_feedback();
		self::assertCount( 1, $GLOBALS['ran_booster_interaction_test_actions'] );

		// Arbitrary or cross-action error regions are rejected.
		$this->expectException( InvalidArgumentException::class );
		$facade->provider_profile_request( 'save-access-profile', 'fixture', array(), ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION );
	}

	#[TestWith( array( false, 'https://example.test/wp-admin/admin.php', 'https://example.test/wp-admin/network/admin.php', 'Single-site must reject network admin return URLs.' ), 'single-site' )]
	#[TestWith( array( true, 'https://example.test/wp-admin/network/admin.php', 'https://example.test/wp-admin/admin.php', 'Multisite must reject non-network admin return URLs.' ), 'multisite' )]
	public function test_canonical_url_validation_uses_network_admin_route_on_multisite_and_site_admin_on_single_site(
		bool $multisite,
		string $accepted_base,
		string $rejected_base,
		string $rejection_message
	): void {
		$facade = $this->facade();
		$GLOBALS['ran_booster_interaction_test_multisite'] = $multisite;

		$accepted_repo      = AdminInteractionRequest::provider_repositories( 'fixture:check', $accepted_base . '?page=ran-booster&tab=gh&panel=repositories', 'fixture-error' );
		$accepted_transport = AdminInteractionRequest::transporter_migration_source_row( 'wp-pusher:check', 'wp-pusher:row', $accepted_base . '?page=ran-booster&tab=portability', 'wp-pusher-error' );
		$rejected_repo      = AdminInteractionRequest::provider_repositories( 'fixture:check', $rejected_base . '?page=ran-booster&tab=gh&panel=repositories', 'fixture-error' );
		$rejected_transport = AdminInteractionRequest::transporter_migration_source_row( 'wp-pusher:check', 'wp-pusher:row', $rejected_base . '?page=ran-booster&tab=portability', 'wp-pusher-error' );

		self::assertFalse( $facade->is_enhanced_request( $accepted_repo ) );
		self::assertFalse( $facade->is_enhanced_request( $accepted_transport ) );
		self::assertStringContainsString(
			'data-ran-booster-enhanced-mutation',
			$this->capture_output( static fn () => $facade->render_form_attributes( $accepted_repo ) )
		);

		foreach ( array( $rejected_repo, $rejected_transport ) as $rejected ) {
			self::assert_throws(
				InvalidArgumentException::class,
				static fn () => $facade->is_enhanced_request( $rejected ),
				'Administration interaction return URL must use the canonical WordPress administration route.',
				$rejection_message
			);
		}
	}

	public function test_canonical_transporter_page_route_is_accepted_for_attributes_redirects_and_notices(): void {
		$facade  = $this->facade();
		$request = $this->transporter_request( 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher' );

		// Form attributes render cleanly for canonical page=ran-booster-transporter.
		$attributes = $this->capture_output( static fn () => $facade->render_form_attributes( $request ) );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $attributes );
		self::assertSame( 2, substr_count( $attributes, $request->target_selector() ) );

		// Native redirect round-trip + pending notice preparation succeed with page=ran-booster-transporter.
		$this->capture_termination(
			static fn () => $facade->respond( AdminInteractionOutcome::success( $request, 'Transporter package reviewed.' ) )
		);
		self::assertCount( 1, $this->redirects );
		self::assertStringStartsWith( 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter&', $this->redirects[0] );

		$this->load_query_from_url( $this->redirects[0] );
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		self::assertStringContainsString( 'Transporter package reviewed.', $this->render_single_pending_notice( $facade ) );

		// Multisite network admin accepts network page=ran-booster-transporter and rejects site route.
		$GLOBALS['ran_booster_interaction_test_multisite'] = true;
		self::assertFalse(
			$facade->is_enhanced_request(
				$this->transporter_request( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-transporter' )
			)
		);
		$GLOBALS['ran_booster_interaction_test_multisite'] = false;

		// Extra or mixed query parameters on page=ran-booster-transporter are still rejected.
		foreach ( array(
			'https://example.test/wp-admin/admin.php?page=ran-booster-transporter&source=12',
			'https://example.test/wp-admin/admin.php?page=ran-booster-transporter&tab=portability',
		) as $invalid_url ) {
			self::assert_throws(
				InvalidArgumentException::class,
				fn () => $facade->render_form_attributes( $this->transporter_request( $invalid_url ) ),
				'Administration interaction return URL must identify the canonical Transporter tab.',
				'Expected invalid Transporter route to be rejected: ' . $invalid_url
			);
		}
	}

	private function request( string $url = self::CANONICAL_URL ): AdminInteractionRequest {
		return AdminInteractionRequest::provider_repositories(
			'repository-webhook-management:manage-webhook',
			$url,
			'repository-webhook-management-error'
		);
	}

	private function transporter_request( string $url = self::TRANSPORTER_CANONICAL_URL ): AdminInteractionRequest {
		return AdminInteractionRequest::transporter_migration_source_row(
			'wp-pusher:review-package',
			'wp-pusher:package-deadbeef',
			$url,
			'wp-pusher-migration-error'
		);
	}

	private function facade(): CoreAdminInteractionFacade {
		return new CoreAdminInteractionFacade();
	}

	private function outcome_for( AdminInteractionRequest $request, string $kind, ?string $message = null ): AdminInteractionOutcome {
		return match ( $kind ) {
			'success'            => AdminInteractionOutcome::success( $request, (string) $message ),
			'accepted'           => AdminInteractionOutcome::accepted( $request, (string) $message ),
			'validation_failure' => AdminInteractionOutcome::validation_failure( $request, (string) $message ),
			'unexpected_failure' => AdminInteractionOutcome::unexpected_failure( $request ),
			default              => throw new InvalidArgumentException( 'Unsupported test outcome kind: ' . $kind ),
		};
	}

	private function set_htmx_headers( string $hx_target = 'ran-booster-provider-profile-region' ): void {
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_SERVER['HTTP_HX_TARGET']  = $hx_target;
	}

	private function set_enhanced_request(
		string $operation = 'repository-webhook-management:manage-webhook',
		string $target = 'provider_repositories',
		string $hx_target = 'ran-booster-provider-profile-region'
	): void {
		$this->set_htmx_headers( $hx_target );
		$_POST['ran_booster_interaction'] = array(
			'operation' => $operation,
			'target'    => $target,
		);
	}

	private function clear_htmx_request(): void {
		$_POST = array();
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'] );
	}

	/** @param callable(): mixed $callback */
	private function capture_output( callable $callback ): string {
		ob_start();
		$callback();

		return (string) ob_get_clean();
	}

	/** @param callable(): mixed $callback */
	private function capture_termination( callable $callback ): string {
		$capture         = HtmxResponseCapture::capture( $callback );
		$this->headers   = array_merge( $this->headers, $capture->headers );
		$this->statuses  = array_merge( $this->statuses, $capture->statuses );
		$this->redirects = array_merge( $this->redirects, $capture->redirects );
		self::assertTrue( $capture->terminated, 'The facade response must terminate the request.' );

		return $capture->body;
	}

	private function assert_htmx_redirect(): string {
		self::assertSame( array( 200 ), $this->statuses );
		$redirect = $this->header( 'HX-Redirect' );
		self::assertNotNull( $redirect );
		self::assertNull( $this->header( 'HX-Location' ) );
		self::assertNull( $this->header( 'HX-Trigger-After-Swap' ) );
		self::assertSame( array(), $this->redirects );

		return $redirect;
	}

	private function assert_htmx_validation_error_headers( string $retarget ): void {
		self::assertSame( array( 422 ), $this->statuses );
		self::assertSame( $retarget, $this->header( 'HX-Retarget' ) );
		self::assertNull( $this->header( 'HX-Redirect' ), 'A failure stays in the panel; only a success reloads the provider view.' );
		self::assertSame( 'unset', $this->header( 'HX-Reselect' ) );
		self::assertSame( 'outerHTML', $this->header( 'HX-Reswap' ) );
	}

	private function redirect_for( AdminInteractionOutcome $outcome ): string {
		$this->redirects = array();
		$facade          = $this->facade();
		$this->capture_termination( static fn () => $facade->respond( $outcome ) );

		return $this->redirects[0];
	}

	/** Runs the pending-feedback hook against a redirect URL and returns what the notices print. */
	private function pending_html( string $url ): string {
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		$this->load_query_from_url( $url );
		$this->facade()->prepare_pending_feedback();

		return $this->capture_output(
			function (): void {
				foreach ( $this->admin_notices() as $notice ) {
					$notice['callback']();
				}
			}
		);
	}

	private function render_single_pending_notice( CoreAdminInteractionFacade $facade ): string {
		$facade->prepare_pending_feedback();
		$notices = $this->admin_notices();
		self::assertCount( 1, $notices );

		return $this->capture_output( static fn () => $notices[0]['callback']() );
	}

	/** @return list<array{callback: callable(): void}> */
	private function admin_notices(): array {
		return $GLOBALS['ran_booster_interaction_test_actions']['admin_notices'] ?? array();
	}

	private function held_row(): mixed {
		return $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] ?? null;
	}

	private function expire_held_row(): void {
		$held       = $this->held_row();
		$held['at'] = time() - 120;
		$GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] = $held;
	}

	private function header( string $name ): ?string {
		foreach ( $this->headers as $header ) {
			if ( $name === $header[0] ) {
				return $header[1];
			}
		}

		return null;
	}

	/** @return array<array-key, mixed> */
	private function load_query_from_url( string $url ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused local URL fixture.
		$query = (string) parse_url( $url, PHP_URL_QUERY );
		parse_str( $query, $parsed );
		$_GET = $parsed;

		return $parsed;
	}

	/**
	 * Assert that a callable throws the expected exception and optionally matches its message.
	 *
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 */
	private static function assert_throws(
		string $expected_class,
		callable $callback,
		?string $expected_message = null,
		string $failure_message = ''
	): void {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught, $failure_message );
		if ( null !== $expected_message ) {
			self::assertSame( $expected_message, $caught->getMessage(), $failure_message );
		}
	}
}
