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
use PHPUnit\Framework\Attributes\Before;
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
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\HtmxResponseCapture;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/** Contracts for CoreAdminInteractionFacade, signed feedback delivery, and route validation. */
#[CoversClass( AdminInteractionRequest::class )]
#[CoversClass( AdminInteractionOutcome::class )]
#[CoversClass( AdminInteractionTarget::class )]
#[CoversClass( CoreAdminInteractionFacade::class )]
#[CoversClass( SignedAdminInteractionFlow::class )]
#[CoversClass( SignedAdminInteractionRequest::class )]
final class CoreAdminInteractionFacadeTest extends TestCase {

	use AssertsExceptions;
	use AssertsMarkupStrings;

	private const string FALLBACK                  = 'The result details are not available. Check the page or Activity for the current state.';
	private const string CANONICAL_URL             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101#ran-booster-repository-webhook-management-operation-heading';
	private const string TRANSPORTER_CANONICAL_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability#ran-booster-portability-wp-pusher';

	private ?HtmxResponseCapture $last_capture = null;

	#[Before]
	protected function set_up(): void {
		$this->last_capture = null;

		$GLOBALS['ran_booster_interaction_test_actions']      = array();
		$GLOBALS['ran_booster_interaction_test_translations'] = array();
		$GLOBALS['ran_booster_interaction_test_meta']         = array();
		unset(
			$GLOBALS['ran_booster_notice_scope_screen'],
			$GLOBALS['ran_booster_interaction_test_user'],
			$GLOBALS['ran_booster_interaction_test_blog'],
			$GLOBALS['ran_booster_interaction_test_write_fails'],
			$GLOBALS['ran_booster_interaction_test_multisite'],
			$GLOBALS['ran_booster_interaction_test_nonce_tick'],
			$_SERVER['HTTP_HX_REQUEST'],
			$_SERVER['HTTP_HX_TARGET']
		);
		$_GET  = array();
		$_POST = array();
	}

	public function test_core_publishes_an_independent_versioned_ready_facade(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Static local bootstrap contract.
		$bootstrap = file_get_contents( dirname( __DIR__, 3 ) . '/ran-booster.php' );

		self::assertIsString( $bootstrap );
		self::assertSame( 3, AdminInteractionFacade::API_VERSION );
		self::assert_contains_all(
			$bootstrap,
			array(
				"RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3",
				"do_action( 'ran_booster_admin_interaction_ready', \$admin_interaction )",
			)
		);
	}

	public function test_invalid_requests_and_routes_are_rejected(): void {
		$facade = $this->facade();
		self::assert_throws( InvalidArgumentException::class, static fn () => AdminInteractionRequest::provider_repositories( 'not-namespaced', self::CANONICAL_URL, 'assisted-hooks-error' ), 'unnamespaced operation' );
		self::assert_throws( InvalidArgumentException::class, static fn () => $facade->provider_profile_request( 'save-access-profile', "fixture\n" ), 'trailing newline provider', 'Provider profile interaction route is invalid.' );
		$encoded_tab = AdminInteractionRequest::provider_repositories( 'fixture:review', str_replace( 'tab=gh', 'tab=gh%0A', self::CANONICAL_URL ), 'error' );
		self::assert_throws( InvalidArgumentException::class, static fn () => $facade->is_enhanced_request( $encoded_tab ), 'encoded tab trailing newline' );
		$_GET['view'] = 'signing-secrets';
		self::assert_throws( InvalidArgumentException::class, static fn () => $facade->provider_profile_request( 'save-access-profile', 'fixture' ), 'operation view mismatch' );
	}

	#[TestWith( array( false, "fixture:review\n", 'fixture:row', '', 'error' ), 'request operation' )]
	#[TestWith( array( false, 'fixture:review', "fixture:row\n", '', 'error' ), 'request row namespace' )]
	#[TestWith( array( false, 'fixture:review', 'fixture:row', '', "error\n" ), 'request error id' )]
	#[TestWith( array( true, "fixture:review\n", 'row', '#row', 'error' ), 'signed operation' )]
	#[TestWith( array( true, 'fixture:review', "row\n", '#row', 'error' ), 'signed key' )]
	#[TestWith( array( true, 'fixture:review', 'row', "#row\n", 'error' ), 'signed selector' )]
	#[TestWith( array( true, 'fixture:review', 'row', '#row', "error\n" ), 'signed error id' )]
	public function test_requests_reject_ids_with_a_trailing_newline( bool $signed, string $operation, string $key, string $selector, string $error_id ): void {
		$this->expectException( InvalidArgumentException::class );
		if ( $signed ) {
			new SignedAdminInteractionRequest( $operation, $key, $selector, self::CANONICAL_URL, $error_id );
		} else {
			AdminInteractionRequest::transporter_migration_source_row( $operation, $key, self::TRANSPORTER_CANONICAL_URL, $error_id );
		}
	}

	public function test_outcome_rejects_control_characters_and_fixes_unexpected_copy(): void {
		$request = $this->request();
		self::assert_throws( InvalidArgumentException::class, static fn () => AdminInteractionOutcome::success( $request, "Unsafe\nmessage" ), 'Control characters must be rejected.' );

		$failure = AdminInteractionOutcome::unexpected_failure( $request );
		self::assertSame( array( 500, 'We could not complete that request. Please try again.' ), array( $failure->status(), $failure->message() ) );

		$GLOBALS['ran_booster_interaction_test_translations'] = array(
			'ran-booster' => array( 'We could not complete that request. Please try again.' => 'Nous n’avons pas pu effectuer cette demande. Veuillez réessayer.' ),
		);
		self::assertSame( 'Nous n’avons pas pu effectuer cette demande. Veuillez réessayer.', AdminInteractionOutcome::unexpected_failure( $request )->message() );
	}

	public function test_core_renders_only_allowlisted_panel_contract_and_checks_declared_enhanced_target(): void {
		$facade     = $this->facade();
		$request    = $this->request();
		$attributes = $this->capture_output( static fn () => $facade->render_form_attributes( $request ) );

		self::assert_contains_all(
			$attributes,
			array(
				' data-ran-booster-enhanced-mutation',
				' data-ran-booster-error-target="#repository-webhook-management-error"',
				' hx-post="/wp-admin/admin-post.php"',
				' hx-sync="this:drop"',
				'&quot;repository-webhook-management:manage-webhook&quot;',
			)
		);
		self::assertSame( 2, substr_count( $attributes, '#ran-booster-provider-profile-region' ) );

		$this->set_enhanced_request();
		self::assertTrue( $facade->is_enhanced_request( $request ) );
		$_POST['ran_booster_interaction']['operation'] = 'other-addon:operation';
		self::assertFalse( $facade->is_enhanced_request( $request ) );

		$this->expectException( InvalidArgumentException::class );
		$facade->render_form_attributes( $this->request( 'https://attacker.example/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories' ) );
	}

	public function test_transporter_row_target_is_core_derived_route_bounded_and_requires_complete_instance(): void {
		$facade  = $this->facade();
		$request = $this->transporter_request();

		self::assertInstanceOf( TransporterRowAdminInteractionFacade::class, $facade );
		self::assertSame( AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE, $request->target() );
		self::assertMatchesRegularExpression( '/^transporter_migration_source_[a-f0-9]{32}$/', $request->target_key() );
		self::assertMatchesRegularExpression( '/^ran-booster-transporter-migration-source-[a-f0-9]{32}$/', $request->target_element_id() );
		self::assertSame( 2, substr_count( $this->capture_output( static fn () => $facade->render_form_attributes( $request ) ), $request->target_selector() ) );

		$target   = AdminInteractionTarget::TRANSPORTER_MIGRATION_SOURCE;
		$instance = str_repeat( 'a', 32 );
		self::assertSame( array( 'transporter_migration_source_' . $instance, '#ran-booster-transporter-migration-source-' . $instance ), array( $target->key( $instance ), $target->selector( $instance ) ) );
		foreach ( array( null, '', 'invalid', str_repeat( 'a', 31 ), $instance . "\n" ) as $invalid ) {
			foreach ( array( 'key', 'selector' ) as $method ) {
				self::assert_throws( InvalidArgumentException::class, static fn () => 'key' === $method ? $target->key( $invalid ) : $target->selector( $invalid ), 'Invalid instance', 'Transporter migration targets require a Core-derived row instance.' );
			}
		}

		$this->expectException( InvalidArgumentException::class );
		$facade->render_form_attributes( $this->transporter_request( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability&source=12' ) );
	}

	public function test_transporter_row_fragment_returns_exact_row_for_htmx_and_keeps_prg_otherwise(): void {
		$facade  = $this->facade();
		$request = $this->transporter_request();
		$this->set_enhanced_request( $request->operation(), $request->target_key(), $request->target_element_id() );

		$capture = $this->capture_termination(
			static fn () => $facade->respond_with_transporter_row_fragment(
				AdminInteractionOutcome::success( $request, 'Package checked.' ),
				static function ( string $element_id ): void {
					echo '<tr id="' . esc_attr( $element_id ) . '"><td>Checked</td></tr>';
				}
			)
		);
		self::assertSame( array( array( 200 ), '<tr id="' . $request->target_element_id() . '"><td>Checked</td></tr>', wp_make_link_relative( self::TRANSPORTER_CANONICAL_URL ), array() ), array( $capture->statuses, $capture->body, $capture->header( 'HX-Replace-Url' ), $capture->redirects ) );
		self::assertStringContainsString( 'Package checked.', (string) $capture->header( 'HX-Trigger-After-Swap' ) );

		// Non-HTMX request skips the fragment renderer and falls back to signed PRG.
		$this->clear_htmx_request();
		$rendered = false;
		$prg      = $this->capture_termination(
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
		self::assertCount( 1, $prg->redirects );
		self::assertStringContainsString( 'ran_booster_interaction_outcome=success', $prg->redirects[0] );
		$this->assert_single_redirect_notice( $facade );
	}

	#[TestWith( array( false ), 'sibling row' )]
	#[TestWith( array( true ), 'nested row' )]
	public function test_invalid_transporter_row_fragment_refreshes_after_truthful_success( bool $nested ): void {
		$facade  = $this->facade();
		$request = $this->transporter_request();
		$this->set_enhanced_request( $request->operation(), $request->target_key(), $request->target_element_id() );

		$capture = $this->capture_termination(
			static fn () => $facade->respond_with_transporter_row_fragment(
				AdminInteractionOutcome::success( $request, 'Package checked.' ),
				static function ( string $element_id ) use ( $nested ): void {
					echo '<tr id="' . esc_attr( $element_id ) . '">' . ( $nested ? '<td><tr id="nested-row"></tr></td></tr>' : '</tr><tr id="other-row"></tr>' );
				}
			)
		);

		self::assertSame( array( '', array( 200 ), 'true' ), array( $capture->body, $capture->statuses, $capture->header( 'HX-Refresh' ) ) );
		self::assertStringContainsString( 'Package checked.', (string) $capture->header( 'HX-Trigger' ) );
	}

	public function test_enhanced_success_reloads_with_signed_feedback_and_failure_stays_local_and_escaped(): void {
		$facade = $this->facade();
		$this->set_enhanced_request();
		$this->capture_termination( fn () => $facade->respond( AdminInteractionOutcome::success( $this->request(), 'GitHub webhook configured.' ) ) );

		$redirect = $this->assert_htmx_redirect();
		self::assertStringNotContainsString( 'configured', rawurldecode( $redirect ) );
		$this->load_query_from_url( $redirect );
		$this->clear_htmx_request();
		self::assertStringContainsString( 'GitHub webhook configured.', $this->render_single_pending_notice( $facade ) );

		// Enhanced validation failure returns 422 escaped alert without redirect.
		$this->set_enhanced_request();
		$failure = $this->capture_termination( fn () => $facade->respond( AdminInteractionOutcome::validation_failure( $this->request(), 'Could not verify <the hook>.' ) ) );
		$this->assert_htmx_validation_error_headers( '#repository-webhook-management-error' );
		self::assert_contains_all(
			$failure->body,
			array(
				'Could not verify &lt;the hook&gt;.',
				'data-ran-booster-ui-notice-intent="error"',
				'data-ran-booster-ui-notice-scope="global"',
				'role="alert" tabindex="-1"',
				'data-ran-booster-admin-mutation-error',
			)
		);
		self::assertStringNotContainsString( '<the hook>', $failure->body );
	}

	#[TestWith( array( 'ran_booster_interaction_outcome', 'validation_failure' ), 'tampered outcome' )]
	#[TestWith( array( 'repository', '202' ), 'replayed for another repository' )]
	public function test_tampered_or_replayed_pending_feedback_is_ignored( string $field, string $value ): void {
		$facade = $this->facade();
		$this->set_enhanced_request();
		$capture = $this->capture_termination( fn () => $facade->respond( AdminInteractionOutcome::success( $this->request(), 'Original success.' ) ) );
		$this->load_query_from_url( (string) $capture->header( 'HX-Redirect' ) );
		$_GET[ $field ] = $value;
		$this->set_htmx_headers();

		self::assertSame( array(), HtmxResponseCapture::observe( static fn () => $facade->prepare_pending_feedback() )->headers );
	}

	#[TestWith( array( 'success', 'GitHub webhook configured.', 'success', 'status', 'GitHub webhook configured.' ), 'success' )]
	#[TestWith( array( 'accepted', 'Request accepted.', 'info', 'status', 'Request accepted.' ), 'accepted' )]
	#[TestWith( array( 'validation_failure', 'Could not verify <the hook>.', 'error', 'alert', 'Could not verify &lt;the hook&gt;.' ), 'validation failure' )]
	#[TestWith( array( 'unexpected_failure', null, 'error', 'alert', 'We could not complete that request. Please try again.' ), 'unexpected failure' )]
	public function test_normal_request_retains_signed_post_redirect_get_notice( string $kind, ?string $input_message, string $intent, string $role, string $expected_message ): void {
		$facade  = $this->facade();
		$outcome = $this->outcome_for( $this->request(), $kind, $input_message );
		$capture = $this->capture_termination( static fn () => $facade->respond( $outcome ) );

		self::assertCount( 1, $capture->redirects );
		$this->load_query_from_url( $capture->redirects[0] );
		$html = $this->render_single_pending_notice( $facade );

		self::assert_contains_all( $html, array( 'class="notice notice-' . $intent . '"', 'role="' . $role . '"', '<p>' . $expected_message . '</p></div>' ) );
		self::assertStringNotContainsString( 'data-ran-booster-ui-notice', $html );
	}

	#[TestWith( array( 'success', 'Secret-looking success text.' ), 'success' )]
	#[TestWith( array( 'accepted', 'Accepted text.' ), 'accepted' )]
	#[TestWith( array( 'validation_failure', 'Failure text.' ), 'validation failure' )]
	public function test_no_outcome_redirect_carries_display_text( string $kind, string $message ): void {
		$outcome = $this->outcome_for( $this->request(), $kind, $message );
		$url     = $this->redirect_for( $outcome );

		self::assert_omits_all( $url, array( 'message', rawurlencode( $outcome->message() ), 'text' ) );
		self::assertSame( $outcome->message(), $this->held_row()['message'] );
	}

	#[TestWith( array( 'Add-on saved.' ), 'plain' )]
	#[TestWith( array( 'Path C:\\Temp saved.' ), 'single backslash' )]
	#[TestWith( array( 'UNC \\\\server\\share saved.' ), 'double backslash' )]
	public function test_outcome_text_round_trips_through_the_one_shot_row( string $message ): void {
		$url  = $this->success_redirect( $message );
		$html = $this->pending_html( $url );

		self::assertStringContainsString( '<p>' . htmlspecialchars( $message, ENT_QUOTES ) . '</p>', $html );
		self::assertStringNotContainsString( self::FALLBACK, $html );
		self::assertNull( $this->held_row(), 'The claim must delete the row.' );

		if ( 'Add-on saved.' === $message ) {
			$reload = $this->pending_html( $url );
			self::assert_contains_all( $reload, array( self::FALLBACK, 'notice notice-info', 'role="status"' ) );
			self::assertStringNotContainsString( $message, $reload );
		}
	}

	public function test_held_outcome_text_enforces_user_site_expiry_schema_and_write_failure_boundaries(): void {
		// Bounded row schema carries no secret-shaped event ID.
		$user_url = $this->success_redirect( 'Private.' );
		self::assertSame( array( 'at', 'site', 'action', 'message' ), array_keys( (array) $this->held_row() ) );

		// Another user never receives the text and the owner keeps their row.
		$GLOBALS['ran_booster_interaction_test_user'] = 2;
		$this->assert_fallback_only( $this->pending_html( $user_url ), 'Private.' );
		unset( $GLOBALS['ran_booster_interaction_test_user'] );
		self::assertNotNull( $this->held_row(), 'The owner keeps their own row.' );

		// Text is scoped to the site that wrote it; site 1 can still claim it afterward.
		$site_url                                     = $this->success_redirect( 'Site one.' );
		$GLOBALS['ran_booster_interaction_test_blog'] = 2;
		$this->assert_fallback_only( $this->pending_html( $site_url ), 'Site one.' );
		unset( $GLOBALS['ran_booster_interaction_test_blog'] );
		self::assertSame( 1, $this->held_row()['site'] );
		self::assertStringContainsString( 'Site one.', $this->pending_html( $site_url ) );

		// Expired text shows the fallback and is deleted.
		$expired_url = $this->success_redirect( 'Old.' );
		$this->expire_held_row();
		$this->assert_fallback_only( $this->pending_html( $expired_url ), 'Old.' );
		self::assertNull( $this->held_row() );

		// Failed write falls back neutrally without suggesting retry or failure.
		$GLOBALS['ran_booster_interaction_test_write_fails'] = true;
		$failed_url = $this->success_redirect( 'Lost.' );
		unset( $GLOBALS['ran_booster_interaction_test_write_fails'] );
		$this->assert_fallback_only( $this->pending_html( $failed_url ), 'Lost.' );
		self::assertStringNotContainsStringIgnoringCase( 'retry', self::FALLBACK );
		self::assertStringNotContainsStringIgnoringCase( 'failed', self::FALLBACK );
	}

	#[TestWith( array( true ), 'expired row is reaped' )]
	#[TestWith( array( false ), 'unexpired row survives' )]
	public function test_admin_init_without_marker_reaps_only_expired_rows( bool $expire ): void {
		$this->success_redirect( $expire ? 'Abandoned.' : 'Pending.' );
		$_GET = array();
		if ( $expire ) {
			$this->expire_held_row();
		}
		$this->facade()->prepare_pending_feedback();

		if ( $expire ) {
			self::assertNull( $this->held_row() );
		} else {
			self::assertNotNull( $this->held_row() );
		}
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
			self::assert_contains_all( $this->pending_html( $url ), array( 'notice notice-info', self::FALLBACK ), $kind );
		}

		$url = $this->success_redirect( 'Gone.' );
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
		$this->assert_rejected_marker_preserves_row( $this->success_redirect( 'Real.' ), $field, $value, 'A rejected marker must not consume the row.' );
	}

	#[TestWith( array( 1 ), 'current tick' )]
	#[TestWith( array( 2 ), 'previous tick' )]
	public function test_pending_feedback_accepts_both_valid_nonce_ticks_and_rejects_an_invalid_nonce( int $tick ): void {
		$url = $this->success_redirect( 'Held across ticks.' );
		$GLOBALS['ran_booster_interaction_test_nonce_tick'] = $tick;

		$this->assert_rejected_marker_preserves_row( $url, '_ran_booster_interaction_nonce', 'forged', 'An invalid nonce must not consume the row.' );
		self::assertStringContainsString( 'Held across ticks.', $this->pending_html( $url ) );
		self::assertNull( $this->held_row(), 'A valid nonce on either tick claims the row.' );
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
			self::assert_contains_all( $html, array( '<div class="ran-booster-feedback" data-ran-booster-feedback>', 'data-feedback-key="' . $key . '" data-intent="' . $intent . '" role="status">' . $text . '</div>' ), $key );
			self::assertStringNotContainsString( 'notice notice-', $html, $key );
		}

		foreach ( array(
			array( AdminInteractionOutcome::validation_failure( $request, 'Could not <verify>.' ), 'interaction_validation_failure' ),
			array( AdminInteractionOutcome::unexpected_failure( $request ), 'interaction_unexpected_failure' ),
		) as [ $failure, $key ] ) {
			$html = $render( $failure );
			self::assert_contains_all( $html, array( 'notice notice-error', 'role="alert"', 'data-feedback-key="' . $key . '"' ), $key );
			self::assertStringNotContainsString( 'data-ran-booster-feedback', $html, $key );
		}

		$html = $render( AdminInteractionOutcome::success( $request, 'Gone.' ), true );
		self::assert_contains_all( $html, array( 'notice notice-info', self::FALLBACK ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-feedback', 'data-feedback-key' ) );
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
			'delete access profile'  => array( 'delete-access-profile', 'credentials', 'Repository credential removed.', array() ),
			'delete webhook profile' => array( 'delete-webhook-profile', 'signing-secrets', 'Push-to-Deploy secret removed.', array() ),
		);
	}

	/** @param array<string, string> $list_args */
	#[DataProvider( 'provider_profile_success_cases' )]
	public function test_core_provider_profile_success_uses_signed_full_page_navigation( string $action, string $view, string $message, array $list_args ): void {
		$_GET    = array_merge( array( 'view' => $view ), $list_args );
		$facade  = $this->facade();
		$request = $facade->provider_profile_request( $action, 'fixture' );
		$this->set_enhanced_request( 'core:' . $action, ProviderProfileAdminController::TARGET_KEY );
		$_POST['ran_booster']['secret'] = 'secret-canary-provider-profile';

		$capture  = $this->capture_termination( static fn () => $facade->respond_to_provider_profile_success( $request, $message ) );
		$redirect = $this->assert_htmx_redirect();
		foreach ( $capture->headers as $header ) {
			self::assertStringNotContainsString( 'secret-canary', $header[1], $header[0] );
		}

		$query = $this->load_query_from_url( $redirect );
		self::assertSame( array( 'core:' . $action, $request->canonical_url ), array( $query['ran_booster_interaction_operation'] ?? null, $query['ran_booster_interaction_return'] ?? null ) );
		$this->clear_htmx_request();
		self::assert_contains_all( $this->render_single_pending_notice( $facade ), array( 'notice notice-success', $message ) );
	}

	public function test_core_provider_profile_save_keeps_native_signed_prg_fallback(): void {
		$facade       = $this->facade();
		$_GET['view'] = 'credentials';
		$request      = $facade->provider_profile_request( 'save-access-profile', 'fixture' );
		$capture      = $this->capture_termination( static fn () => $facade->respond_to_provider_profile_success( $request, 'Repository credential saved.' ) );

		self::assertSame( array( array(), array() ), array( $capture->headers, $capture->statuses ) );
		$this->assert_single_redirect_notice( $facade );
	}

	#[TestWith( array( 'repositories', 'repository:42/example', '&panel=repositories&repository=repository%3A42%2Fexample' ), 'valid repository detail' )]
	#[TestWith( array( 'repositories', array( '101' ), '&panel=repositories' ), 'array repository dropped' )]
	#[TestWith( array( 'repositories', '  ', '&panel=repositories' ), 'blank repository dropped' )]
	#[TestWith( array( 'repositories', "repo\x7f", '&panel=repositories' ), 'DEL char dropped' )]
	#[TestWith( array( 'repositories', 'overlong', '&panel=repositories' ), 'overlong id dropped' )]
	#[TestWith( array( 'push-to-deploy', null, '&panel=push-to-deploy' ), 'push-to-deploy panel' )]
	#[TestWith( array( 'status', null, '' ), 'removed status panel' )]
	#[TestWith( array( 'webhook-receiver', null, '' ), 'removed receiver panel' )]
	public function test_core_webhook_profile_request_preserves_bounded_repository_detail( string $panel, mixed $repository, string $expected_suffix ): void {
		$_GET = array( 'panel' => $panel );
		if ( null !== $repository ) {
			$_GET['repository'] = 'overlong' === $repository ? str_repeat( 'a', 192 ) : $repository;
		}
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture' . $expected_suffix, $this->facade()->provider_profile_request( 'save-webhook-profile', 'fixture' )->canonical_url );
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
		$this->capture_termination( static fn () => $facade->respond_to_provider_profile_success( $request, 'Signing secret saved.' ) );

		$query = $this->assert_single_redirect_notice( $facade );
		self::assertSame( $repository_id, $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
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

		$capture = $this->capture_termination( static fn () => $facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' ) );
		self::assertCount( 1, $capture->redirects );
		self::assertStringStartsWith( $base, $capture->redirects[0] );
		$this->assert_single_redirect_notice( $facade, 'The signed return keeps the marker.' );
		self::assertSame( array( 'webhook_owner', null ), array( $facade->verified_rotated_webhook( 'fixture' ), $facade->verified_rotated_webhook( 'other' ) ) );
	}

	/** @return iterable<string, array{0: string, 1: bool}> */
	public static function rotation_reload_cases(): iterable {
		foreach ( array( '', 'Acme & Co', 'Acme+Co', 'Acme #2' ) as $search ) {
			foreach ( array( false, true ) as $enhanced ) {
				yield ( $enhanced ? 'HTMX' : 'Native' ) . ( '' === $search ? '' : ' (' . $search . ')' ) => array( $search, $enhanced );
			}
		}
	}

	#[DataProvider( 'rotation_reload_cases' )]
	public function test_reloading_signed_redirect_clears_rotation_marker( string $search, bool $enhanced ): void {
		$_GET    = array( 'view' => 'signing-secrets' ) + ( '' === $search ? array() : array( 's' => $search ) );
		$facade  = $this->facade();
		$request = $facade->provider_profile_request( 'save-webhook-profile', 'fixture', ProviderProfileAdminController::rotation_args( 'fixture', 'webhook_owner' ) );
		if ( $enhanced ) {
			$this->set_enhanced_request( 'core:save-webhook-profile', ProviderProfileAdminController::TARGET_KEY );
		}
		$capture = $this->capture_termination( static fn () => $facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' ) );
		$this->clear_htmx_request();
		$destination = $enhanced ? ( $capture->header( 'HX-Redirect' ) ?? '' ) : ( $capture->redirects[0] ?? '' );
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
	public function test_rejected_rotation_markers_never_expose_a_rotated_webhook( string $action, string $response_kind, string $rotation_placement, string $message, ?int $expected_notices ): void {
		$_GET     = array( 'view' => 'signing-secrets' );
		$facade   = $this->facade();
		$rotation = ProviderProfileAdminController::rotation_args( 'fixture', 'webhook_owner' );
		$request  = $facade->provider_profile_request( $action, 'fixture', 'appended' === $rotation_placement ? array() : $rotation );
		$capture  = $this->capture_termination(
			static fn () => 'validation_failure' === $response_kind
				? $facade->respond_to_provider_profile_validation_failure( $request, $message )
				: $facade->respond_to_provider_profile_success( $request, $message )
		);

		$this->load_query_from_url( $capture->redirects[0] );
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

		$capture = $this->capture_termination( static fn () => $facade->respond_to_provider_profile_validation_failure( $request, 'Enter the Push-to-Deploy secret.' ) );
		$this->assert_htmx_validation_error_headers( '#ran-booster-webhook-profile-error' );
		self::assertSame( array( null, array(), null ), array( $capture->header( 'HX-Location' ), $capture->redirects, $capture->header( 'HX-Trigger-After-Swap' ) ) );
		self::assertStringContainsString( 'Enter the Push-to-Deploy secret.', $capture->body );
		self::assertStringNotContainsString( 'secret-canary', $capture->body );

		$this->clear_htmx_request();
		$prg = $this->capture_termination( static fn () => $facade->respond_to_provider_profile_validation_failure( $request, 'Enter the Push-to-Deploy secret.' ) );
		self::assertCount( 1, $prg->redirects );
		self::assertStringContainsString( 'ran_booster_interaction_outcome=validation_failure', $prg->redirects[0] );
	}

	public function test_save_webhook_profile_accepts_distinct_manual_setup_error_region_and_rejects_arbitrary_regions(): void {
		$facade  = $this->facade();
		$request = $facade->provider_profile_request( 'save-webhook-profile', 'fixture', array(), ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION );
		self::assertSame( ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION, $request->error_region_id );

		$this->capture_termination( static fn () => $facade->respond_to_provider_profile_validation_failure( $request, 'Choose a managed repository for this webhook secret.' ) );
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		$this->assert_single_redirect_notice( $facade );
		self::assertCount( 1, $GLOBALS['ran_booster_interaction_test_actions'] );

		$this->expectException( InvalidArgumentException::class );
		$facade->provider_profile_request( 'save-access-profile', 'fixture', array(), ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION );
	}

	#[TestWith( array( false, 'https://example.test/wp-admin/admin.php', 'https://example.test/wp-admin/network/admin.php', 'Single-site must reject network admin return URLs.' ), 'single-site' )]
	#[TestWith( array( true, 'https://example.test/wp-admin/network/admin.php', 'https://example.test/wp-admin/admin.php', 'Multisite must reject non-network admin return URLs.' ), 'multisite' )]
	public function test_canonical_url_validation_uses_network_admin_route_on_multisite_and_site_admin_on_single_site( bool $multisite, string $accepted_base, string $rejected_base, string $rejection_message ): void {
		$facade = $this->facade();
		$GLOBALS['ran_booster_interaction_test_multisite'] = $multisite;

		$accepted_repo      = $this->request( $accepted_base . '?page=ran-booster&tab=gh&panel=repositories' );
		$accepted_transport = $this->transporter_request( $accepted_base . '?page=ran-booster&tab=portability' );
		self::assertFalse( $facade->is_enhanced_request( $accepted_repo ) );
		self::assertFalse( $facade->is_enhanced_request( $accepted_transport ) );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $this->capture_output( static fn () => $facade->render_form_attributes( $accepted_repo ) ) );

		foreach ( array( $this->request( $rejected_base . '?page=ran-booster&tab=gh&panel=repositories' ), $this->transporter_request( $rejected_base . '?page=ran-booster&tab=portability' ) ) as $rejected ) {
			self::assert_throws( InvalidArgumentException::class, static fn () => $facade->is_enhanced_request( $rejected ), $rejection_message, 'Administration interaction return URL must use the canonical WordPress administration route.' );
		}
	}

	public function test_canonical_transporter_page_route_is_accepted_for_attributes_redirects_and_notices(): void {
		$facade     = $this->facade();
		$request    = $this->transporter_request( 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter#ran-booster-portability-wp-pusher' );
		$attributes = $this->capture_output( static fn () => $facade->render_form_attributes( $request ) );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $attributes );
		self::assertSame( 2, substr_count( $attributes, $request->target_selector() ) );

		$capture = $this->capture_termination( static fn () => $facade->respond( AdminInteractionOutcome::success( $request, 'Transporter package reviewed.' ) ) );
		self::assertCount( 1, $capture->redirects );
		self::assertStringStartsWith( 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter&', $capture->redirects[0] );
		$this->load_query_from_url( $capture->redirects[0] );
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		self::assertStringContainsString( 'Transporter package reviewed.', $this->render_single_pending_notice( $facade ) );

		$GLOBALS['ran_booster_interaction_test_multisite'] = true;
		self::assertFalse( $facade->is_enhanced_request( $this->transporter_request( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-transporter' ) ) );
		$GLOBALS['ran_booster_interaction_test_multisite'] = false;

		foreach ( array(
			'https://example.test/wp-admin/admin.php?page=ran-booster-transporter&source=12',
			'https://example.test/wp-admin/admin.php?page=ran-booster-transporter&tab=portability',
		) as $invalid_url ) {
			self::assert_throws( InvalidArgumentException::class, fn () => $facade->render_form_attributes( $this->transporter_request( $invalid_url ) ), 'Invalid Transporter route: ' . $invalid_url, 'Administration interaction return URL must identify the canonical Transporter tab.' );
		}
	}

	private function request( string $url = self::CANONICAL_URL ): AdminInteractionRequest {
		return AdminInteractionRequest::provider_repositories( 'repository-webhook-management:manage-webhook', $url, 'repository-webhook-management-error' );
	}

	private function transporter_request( string $url = self::TRANSPORTER_CANONICAL_URL ): AdminInteractionRequest {
		return AdminInteractionRequest::transporter_migration_source_row( 'wp-pusher:review-package', 'wp-pusher:package-deadbeef', $url, 'wp-pusher-migration-error' );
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

	private function set_enhanced_request( string $operation = 'repository-webhook-management:manage-webhook', string $target = 'provider_repositories', string $hx_target = 'ran-booster-provider-profile-region' ): void {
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
	private function capture_termination( callable $callback ): HtmxResponseCapture {
		$capture = HtmxResponseCapture::capture( $callback );
		self::assertTrue( $capture->terminated, 'The facade response must terminate the request.' );
		$this->last_capture = $capture;

		return $capture;
	}

	private function assert_fallback_only( string $html, string $omitted_message ): void {
		self::assertStringContainsString( self::FALLBACK, $html );
		self::assertStringNotContainsString( $omitted_message, $html );
	}

	private function assert_rejected_marker_preserves_row( string $url, string $field, string $value, string $row_message ): void {
		$this->load_query_from_url( $url );
		$_GET[ $field ] = $value;
		$this->facade()->prepare_pending_feedback();

		self::assertArrayNotHasKey( 'admin_notices', $GLOBALS['ran_booster_interaction_test_actions'] );
		self::assertNotNull( $this->held_row(), $row_message );
	}

	/** @return array<array-key, mixed> */
	private function assert_single_redirect_notice( CoreAdminInteractionFacade $facade, string $message = '' ): array {
		self::assertNotNull( $this->last_capture );
		self::assertCount( 1, $this->last_capture->redirects );
		$query = $this->load_query_from_url( $this->last_capture->redirects[0] );
		$facade->prepare_pending_feedback();
		self::assertCount( 1, $this->admin_notices(), $message );

		return $query;
	}

	private function assert_htmx_redirect(): string {
		self::assertNotNull( $this->last_capture );
		self::assertSame( array( array( 200 ), null, null, array() ), array( $this->last_capture->statuses, $this->last_capture->header( 'HX-Location' ), $this->last_capture->header( 'HX-Trigger-After-Swap' ), $this->last_capture->redirects ) );
		$redirect = $this->last_capture->header( 'HX-Redirect' );
		self::assertNotNull( $redirect );

		return $redirect;
	}

	private function assert_htmx_validation_error_headers( string $retarget ): void {
		self::assertNotNull( $this->last_capture );
		self::assertSame( array( array( 422 ), $retarget, null, 'unset', 'outerHTML' ), array( $this->last_capture->statuses, $this->last_capture->header( 'HX-Retarget' ), $this->last_capture->header( 'HX-Redirect' ), $this->last_capture->header( 'HX-Reselect' ), $this->last_capture->header( 'HX-Reswap' ) ) );
	}

	private function success_redirect( string $message ): string {
		return $this->redirect_for( AdminInteractionOutcome::success( $this->request(), $message ) );
	}

	private function redirect_for( AdminInteractionOutcome $outcome ): string {
		$capture = $this->capture_termination( fn () => $this->facade()->respond( $outcome ) );
		self::assertCount( 1, $capture->redirects );

		return $capture->redirects[0];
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

	/** @return array<array-key, mixed> */
	private function load_query_from_url( string $url ): array {
		$parts = wp_parse_url( $url );
		parse_str( is_array( $parts ) ? (string) ( $parts['query'] ?? '' ) : '', $parsed );
		$_GET = $parsed;

		return $parsed;
	}
}
