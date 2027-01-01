<?php

declare(strict_types=1);

namespace RAN\Tests\Portability;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\NativePortabilityFacade;
use RAN\AddOn\Portability\PortabilityApplyResult;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\AddOn\Portability\PortabilityReviewResult;
use RAN\Admin\Component\AdminIcon;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Extension\ExtensionMetadata;
use RAN\Internal\CoreContainer;
use RAN\Logging\BoosterLogger;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageReason;
use RAN\Tests\Support\AssertsExceptions;
use ReflectionClass;
use ReflectionMethod;
use stdClass;

/** Verifies the Portability API 6 wire, value-object, fingerprint, nonce, and facade contracts. */
final class PortabilityContractTest extends TestCase {

	use AssertsExceptions;

	public function test_api_six_wire_bytes_bind_only_the_portable_candidate(): void {
		// Exact API 6 wire bytes; portable candidate fields remain source-only.
		$candidate = $this->candidate();
		$review    = $this->review( $candidate );
		$facade    = $this->facade();

		self::assertSame(
			'{"type":"plugin","identifier":"example/example.php","display_name":"Example","provider":"gh","repository":"owner/example","branch":"main","subdirectory":null,"credential_id":"target-profile"}',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve the exact canonical bytes used by the hash contract.
			json_encode( $candidate->to_array(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		);
		self::assertSame( 'v1:1a5ff24d3d6459f3f92caddd9a3da66136f628fbd10ad35f18ca9089276c7e27', $review->fingerprint );
		self::assertSame( 'ran-booster-portability-review-v1-5a7e75cbbd2a1fd8f2aaa96ee491376dff36dd2c0dc3c664f8368214a8380650', $facade->nonce_action( 'review', $candidate, null ) );
		self::assertSame( 'ran-booster-portability-apply-v1-5a7e75cbbd2a1fd8f2aaa96ee491376dff36dd2c0dc3c664f8368214a8380650-1a5ff24d3d6459f3f92caddd9a3da66136f628fbd10ad35f18ca9089276c7e27', $facade->nonce_action( 'apply', $candidate, $review->fingerprint ) );
	}

	public function test_completed_php_boundary_rejects_legacy_names_and_accepts_named_arguments(): void {
		$candidate = new PortabilityCandidate( type: 'plugin', identifier: 'example/example.php', display_name: 'Example', provider_code: 'gh', repository: 'owner/example', branch: 'main', credential_id: 'target-profile' );
		$review    = PortabilityReviewResult::from_resolved( candidate: $candidate, action: PortabilityReviewResult::ADOPT, reason: TargetPackageReason::NONE->value, message: 'Ready.', provider_repository_id: 'repository-id', repository_private: true );
		$result    = new PortabilityApplyResult( status: PortabilityApplyResult::ADOPTED, reason: TargetPackageReason::NONE->value, message: 'Adopted.', target_verified: true );
		$facade    = $this->facade();

		self::assertTrue( $result->target_verified );
		self::assertSame( $this->candidate()->to_array(), $candidate->to_array() );
		self::assertSame(
			$facade->nonce_action( 'apply', $candidate, $review->fingerprint ),
			$facade->nonce_action( operation: 'apply', candidate: $candidate, expected_fingerprint: $review->fingerprint )
		);
		self::assertSame(
			$facade->mode_icon_html(),
			$facade->mode_icon_html( extension: null )
		);

		foreach ( array( PortabilityFacade::class, PortabilityCandidate::class, PortabilityReviewResult::class, PortabilityApplyResult::class, NativePortabilityFacade::class ) as $class ) {
			$reflection = new ReflectionClass( $class );
			foreach ( $reflection->getMethods() as $method ) {
				self::assertMatchesRegularExpression( '/^[a-z_]+$/', $method->name );
				foreach ( $method->getParameters() as $parameter ) {
					self::assertMatchesRegularExpression( '/^[a-z_]+$/', $parameter->name );
				}
			}
			foreach ( $reflection->getProperties() as $property ) {
				self::assertMatchesRegularExpression( '/^[a-z_]+$/', $property->name );
			}
		}
	}

	public function test_candidate_projects_only_bounded_target_fields(): void {
		$candidate = $this->candidate();

		self::assertSame(
			array(
				'type'          => 'plugin',
				'identifier'    => 'example/example.php',
				'display_name'  => 'Example',
				'provider'      => 'gh',
				'repository'    => 'owner/example',
				'branch'        => 'main',
				'subdirectory'  => null,
				'credential_id' => 'target-profile',
			),
			$candidate->to_array()
		);
		self::assertSame(
			array( 'type', 'identifier', 'display_name', 'provider_code', 'repository', 'branch', 'subdirectory', 'credential_id' ),
			array_keys( get_object_vars( $candidate ) )
		);
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'invalid_candidate_provider' )]
	public function test_candidate_rejects_non_canonical_or_unbounded_input( array $overrides ): void {
		$this->expectException( InvalidArgumentException::class );

		$this->candidate( $overrides );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function invalid_candidate_provider(): iterable {
		yield 'operation-shaped type' => array( array( 'type' => 'install-plugin' ) );
		yield 'plugin without basename' => array( array( 'identifier' => 'example' ) );
		yield 'theme with plugin path' => array(
			array(
				'type'       => 'theme',
				'identifier' => 'example/example.php',
			),
		);
		yield 'blank display name' => array( array( 'display_name' => '' ) );
		yield 'display control' => array( array( 'display_name' => "Example\nPackage" ) );
		yield 'reserved provider' => array( array( 'provider_code' => 'portability' ) );
		yield 'repository credential' => array( array( 'repository' => 'https://token@example.test/owner/repository' ) );
		yield 'repository query' => array( array( 'repository' => 'https://example.test/owner/repository?token=secret' ) );
		yield 'blank branch' => array( array( 'branch' => '' ) );
		yield 'noncanonical subdirectory' => array( array( 'subdirectory' => 'plugin/' ) );
		yield 'short credential id' => array( array( 'credential_id' => 'ab' ) );
		yield 'credential control' => array( array( 'credential_id' => "target\nprofile" ) );
		yield 'long credential id' => array( array( 'credential_id' => str_repeat( 'a', 65 ) ) );
	}

	public function test_review_result_is_closed_and_version_fingerprint_bound(): void {
		$result     = $this->review( $this->candidate() );
		$reflection = new ReflectionClass( PortabilityReviewResult::class );

		self::assertSame( PortabilityReviewResult::ADOPT, $result->action );
		self::assertMatchesRegularExpression( '/\Av1:[a-f0-9]{64}\z/D', $result->fingerprint );
		self::assertStringNotContainsString( 'target-profile', $result->fingerprint );
		self::assertSame( 'string', (string) $reflection->getProperty( 'action' )->getType() );
		self::assertSame( 'string', (string) $reflection->getMethod( 'from_resolved' )->getParameters()[1]->getType() );
	}

	#[DataProvider( 'invalid_review_provider' )]
	public function test_review_result_rejects_install_unsafe_messages_and_malformed_fingerprints( string $action, string $message, string $fingerprint ): void {
		$this->expectException( InvalidArgumentException::class );

		new PortabilityReviewResult( $this->candidate(), $action, TargetPackageReason::NONE->value, $message, $fingerprint );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function invalid_review_provider(): iterable {
		$valid_fingerprint = 'v1:' . str_repeat( 'a', 64 );

		yield 'install' => array( 'install', 'Ready.', $valid_fingerprint );
		yield 'blank message' => array( PortabilityReviewResult::ADOPT, '', $valid_fingerprint );
		yield 'control in message' => array( PortabilityReviewResult::ADOPT, "Unsafe\nmessage", $valid_fingerprint );
		yield 'unversioned fingerprint' => array( PortabilityReviewResult::ADOPT, 'Ready.', str_repeat( 'a', 64 ) );
		yield 'uppercase fingerprint' => array( PortabilityReviewResult::ADOPT, 'Ready.', 'v1:' . str_repeat( 'A', 64 ) );
	}

	public function test_apply_result_can_verify_only_adopted_or_exact_unchanged_targets(): void {
		self::assertTrue( ( new PortabilityApplyResult( PortabilityApplyResult::ADOPTED, TargetPackageReason::NONE->value, 'The package was adopted.', true ) )->target_verified );
		self::assertFalse( ( new PortabilityApplyResult( PortabilityApplyResult::BLOCKED, TargetPackageReason::PROVIDER_UNAVAILABLE->value, 'The provider is unavailable.', false ) )->target_verified );

		foreach (
			array(
				array( PortabilityApplyResult::ADOPTED, false ),
				array( PortabilityApplyResult::UNCHANGED, false ),
				array( PortabilityApplyResult::BLOCKED, true ),
				array( PortabilityApplyResult::FAILED, true ),
			) as [ $status, $verified ]
		) {
			self::assert_throws( InvalidArgumentException::class, static fn (): PortabilityApplyResult => new PortabilityApplyResult( $status, 'unexpected_failure', 'The target was not verified.', $verified ), 'Invalid target verification state was accepted.' );
		}
	}

	public function test_facade_surface_has_no_lifecycle_or_generic_payload_operations(): void {
		$reflection = new ReflectionClass( PortabilityFacade::class );
		$facade     = $this->facade();
		$methods    = array_column( $reflection->getMethods( ReflectionMethod::IS_PUBLIC ), 'name' );
		sort( $methods );

		self::assertSame( 6, PortabilityFacade::API_VERSION );
		self::assertSame( array( 'apply', 'available_credentials', 'is_package_managed', 'mode_icon_html', 'nonce_action', 'report_failure', 'review' ), $methods );
		self::assertSame( array(), $facade->available_credentials( 'gh' ) );
		self::assertFalse( $facade->report_failure( 'wp-pusher-migrator', 'addon.source_tables_missing' ) );
		self::assertNull( $facade->is_package_managed( 'plugin', 'example/example.php' ) );
		self::assertSame( '', $facade->mode_icon_html() );
		self::assertFalse( $reflection->hasMethod( 'prepare' ) );
		self::assertFalse( $reflection->hasMethod( 'cancel' ) );
	}

	public function test_mode_icon_html_defaults_empty_when_unwired_and_renders_contrast_guarded_migrator_marks_when_wired(): void {
		$two_tone_fallback = new ExtensionMetadata(
			icon_paths: null,
			primary_color: '#428bca',
			secondary_color: '#10364e',
		);

		// Headless PortabilityFacade subclasses stay admin-free and return empty markup.
		$headless = $this->facade();
		self::assertSame( '', $headless->mode_icon_html() );
		self::assertSame( '', $headless->mode_icon_html( $two_tone_fallback ) );

		// BoosterServiceProvider wires AdminIcon into NativePortabilityFacade at the composition root,
		// while an unwired NativePortabilityFacade returns empty markup without an admin dependency.
		$container     = new CoreContainer();
		$had_wpdb      = array_key_exists( 'wpdb', $GLOBALS );
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- BoosterServiceProvider::register() reads WordPress's global wpdb double in isolated unit tests.
		$GLOBALS['wpdb'] = new \wpdb();
		try {
			( new BoosterServiceProvider() )->register( $container, new Booster( $container ), new stdClass(), 'ran-booster/ran-booster.php' );

			$unwired = new NativePortabilityFacade( $container->make( PortabilityApplicationService::class ) );
			self::assertSame( '', $unwired->mode_icon_html() );
			self::assertSame( '', $unwired->mode_icon_html( $two_tone_fallback ) );

			$wired = $container->make( PortabilityFacade::class );
		} finally {
			BoosterLogger::configure_capture( null );
			if ( $had_wpdb ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the pre-existing global wpdb test double after composition wiring.
				$GLOBALS['wpdb'] = $previous_wpdb;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
		self::assertInstanceOf( NativePortabilityFacade::class, $wired );

		$neutral = $wired->mode_icon_html();
		self::assertSame( AdminIcon::markup( AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22 ), $neutral );
		self::assertSame( $neutral, $wired->mode_icon_html( null ) );
		self::assertStringContainsString( 'width="22" height="22" fill="currentColor" aria-hidden="true" focusable="false"', $neutral );
		self::assertStringNotContainsString( 'ran-booster-icon--branded', $neutral );

		$branded_fallback = $wired->mode_icon_html( $two_tone_fallback );
		self::assertSame(
			AdminIcon::extension_markup( $two_tone_fallback, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22, true ),
			$branded_fallback
		);
		self::assertStringContainsString( 'class="ran-booster-icon ran-booster-icon--branded"', $branded_fallback );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #428bca; --ran-booster-icon-secondary-color: #10364e;"', $branded_fallback );
		self::assertStringContainsString( 'class="ran-booster-icon__secondary"', $branded_fallback );
		self::assertStringContainsString( 'aria-hidden="true" focusable="false"', $branded_fallback );

		$custom_paths   = new ExtensionMetadata(
			icon_paths: array( 'M2 2h20v20H2z' ),
			icon_view_box: '0 0 24 24',
			primary_color: '#1868db',
		);
		$branded_custom = $wired->mode_icon_html( $custom_paths );
		self::assertSame(
			AdminIcon::extension_markup( $custom_paths, AdminIcon::FALLBACK_MIGRATOR, 'ran-booster-icon', 22, true ),
			$branded_custom
		);
		self::assertStringContainsString( 'class="ran-booster-icon ran-booster-icon--branded"', $branded_custom );
		self::assertStringContainsString( 'style="--ran-booster-icon-brand-color: #1868db;"', $branded_custom );
		self::assertStringContainsString( '<path d="M2 2h20v20H2z"></path>', $branded_custom );

		$low_contrast = new ExtensionMetadata(
			icon_paths: null,
			primary_color: '#facc15',
			secondary_color: '#f2efe5',
		);
		self::assertSame( $neutral, $wired->mode_icon_html( $low_contrast ) );
	}

	public function test_nonce_scopes_bind_only_digests_and_the_expected_review(): void {
		$facade      = $this->facade();
		$candidate   = $this->candidate();
		$fingerprint = 'v1:' . str_repeat( 'a', 64 );
		$review      = $facade->nonce_action( 'review', $candidate, null );
		$apply       = $facade->nonce_action( 'apply', $candidate, $fingerprint );

		self::assertMatchesRegularExpression( '/\Aran-booster-portability-review-v1-[a-f0-9]{64}\z/D', $review );
		self::assertMatchesRegularExpression( '/\Aran-booster-portability-apply-v1-[a-f0-9]{64}-[a-f0-9]{64}\z/D', $apply );
		self::assertNotSame( $review, $apply );
		self::assertStringNotContainsString( 'owner/example', $apply );
		self::assertNotSame( $review, $facade->nonce_action( 'review', $this->candidate( array( 'branch' => 'develop' ) ), null ) );

		foreach (
			array(
				array( 'review', $fingerprint ),
				array( 'apply', null ),
				array( 'apply', str_repeat( 'a', 64 ) ),
				array( 'delete', null ),
			) as [ $operation, $expected ]
		) {
			self::assert_throws( InvalidArgumentException::class, static fn (): string => $facade->nonce_action( $operation, $candidate, $expected ), 'Invalid nonce scope was accepted.' );
		}
	}

	public function test_review_fingerprint_changes_with_every_authority_input(): void {
		$base        = $this->candidate();
		$fingerprint = $this->review( $base )->fingerprint;
		$overrides   = array(
			array(
				'type'       => 'theme',
				'identifier' => 'example',
			),
			array( 'identifier' => 'other/other.php' ),
			array( 'display_name' => 'Other' ),
			array( 'provider_code' => 'gitlab' ),
			array( 'repository' => 'owner/other' ),
			array( 'branch' => 'develop' ),
			array( 'subdirectory' => 'plugin' ),
			array( 'credential_id' => 'other-profile' ),
		);

		foreach ( $overrides as $candidate_overrides ) {
			self::assertNotSame( $fingerprint, $this->review( $this->candidate( $candidate_overrides ) )->fingerprint );
		}
		self::assertNotSame( $fingerprint, $this->review( $base, 'other-id' )->fingerprint );
		self::assertNotSame( $fingerprint, $this->review( $base, 'repository-id', false )->fingerprint );
		self::assertNotSame( $fingerprint, $this->review( $base, 'repository-id', true, PortabilityReviewResult::BLOCKED )->fingerprint );
		self::assertSame( $fingerprint, $this->review( $base )->fingerprint );
	}

	/** @param array<string, mixed> $overrides */
	private function candidate( array $overrides = array() ): PortabilityCandidate {
		return new PortabilityCandidate(
			...array_merge(
				array(
					'type'          => 'plugin',
					'identifier'    => 'example/example.php',
					'display_name'  => 'Example',
					'provider_code' => 'gh',
					'repository'    => 'owner/example',
					'branch'        => 'main',
					'subdirectory'  => null,
					'credential_id' => 'target-profile',
				),
				$overrides
			)
		);
	}

	private function review( PortabilityCandidate $candidate, ?string $provider_repository_id = 'repository-id', ?bool $is_private = true, string $action = PortabilityReviewResult::ADOPT ): PortabilityReviewResult {
		return PortabilityReviewResult::from_resolved( $candidate, $action, TargetPackageReason::NONE->value, 'Review complete.', $provider_repository_id, $is_private );
	}

	private function facade(): PortabilityFacade {
		return new class() extends PortabilityFacade {
			public function review( PortabilityCandidate $candidate, string $nonce ): PortabilityReviewResult {
				unset( $candidate, $nonce );
				throw new LogicException();
			}

			public function apply( PortabilityCandidate $candidate, string $expected_fingerprint, string $nonce ): PortabilityApplyResult {
				unset( $candidate, $expected_fingerprint, $nonce );
				throw new LogicException();
			}

			public function is_package_managed( string $type, string $identifier ): ?bool {
				unset( $type, $identifier );
				return null;
			}
		};
	}
}
