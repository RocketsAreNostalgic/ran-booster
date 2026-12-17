<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Direct local filesystem operations exercise the encrypted sidecar lifecycle.

use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RuntimeException;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;

final class WebhookProfileStorageTest extends TestCase {

	private string $directory;
	private string $path;
	private SecretsFile $secrets;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$this->directory = sys_get_temp_dir() . '/ran-booster-webhook-profile-' . bin2hex( random_bytes( 8 ) );
		$this->path      = $this->directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$this->secrets = SecretsFileTestFactory::create( $this->path, array(), ShippedSecretPolicyCatalog::create() );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		InMemorySiteKeyStore::reset( $this->path );
		foreach ( array( $this->path, $this->path . '.lock' ) as $path ) {
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $path );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
			rmdir( $this->directory );
		}

		parent::tearDown();
	}

	public function test_label_edit_preserves_revision_and_secret_replacement_increments_it(): void {
		$id = $this->secrets->save_webhook(
			'gh',
			null,
			$this->owner( 'Owner one', 'ExampleOwner' ),
			str_repeat( 'a', 32 )
		);
		self::assertSame( 1, $this->secrets->webhook_profiles( 'gh' )[ $id ]['revision'] );

		$this->secrets->save_webhook( 'gh', $id, $this->owner( 'Renamed owner', 'ExampleOwner' ), null );
		$renamed = $this->secrets->webhook_profiles( 'gh' )[ $id ];
		self::assertSame( 'Renamed owner', $renamed['label'] );
		self::assertSame( 1, $renamed['revision'] );
		self::assertSame( str_repeat( 'a', 32 ), $this->secrets->webhook_materials( 'gh' )[ $id ]['secret'] );

		$this->secrets->save_webhook( 'gh', $id, $this->owner( 'Renamed owner', 'ExampleOwner' ), str_repeat( 'b', 32 ) );
		self::assertSame( 2, $this->secrets->webhook_profiles( 'gh' )[ $id ]['revision'] );
		self::assertSame( str_repeat( 'b', 32 ), $this->secrets->webhook_materials( 'gh' )[ $id ]['secret'] );
	}

	public function test_conditional_delete_cannot_remove_aconcurrently_rotated_profile(): void {
		$id = $this->secrets->save_webhook(
			'gh',
			null,
			$this->repository( 'Repository', 'owner/example', '101', 'assisted' ),
			str_repeat( 'a', 32 )
		);
		$this->secrets->save_webhook( 'gh', $id, $this->repository( 'Repository', 'owner/example', '101', 'assisted' ), str_repeat( 'b', 32 ) );

		self::assertFalse( $this->secrets->delete_webhook_if_revision( 'gh', $id, 1 ) );
		self::assertSame( 2, $this->secrets->webhook_profiles( 'gh' )[ $id ]['revision'] );
		self::assertTrue( $this->secrets->delete_webhook_if_revision( 'gh', $id, 2 ) );
		self::assertArrayNotHasKey( $id, $this->secrets->webhook_profiles( 'gh' ) );
	}

	public function test_scope_target_authority_and_origin_are_immutable(): void {
		$id = $this->secrets->save_webhook(
			'gh',
			null,
			$this->repository( 'Repository', 'owner/example', '101', 'assisted' ),
			str_repeat( 'a', 32 )
		);

		foreach ( array(
			$this->owner( 'Repository', 'owner', 'assisted' ),
			$this->repository( 'Repository', 'owner/other', '101', 'assisted' ),
			$this->repository( 'Repository', 'owner/example', '102', 'assisted' ),
			$this->repository( 'Repository', 'owner/example', '101', 'manual' ),
		) as $metadata ) {
			try {
				$this->secrets->save_webhook( 'gh', $id, $metadata, null );
				self::fail( 'Immutable webhook authority metadata must reject edits.' );
			} catch ( RuntimeException $exception ) {
				self::assertStringContainsString( 'immutable', $exception->getMessage() );
			}
		}
	}

	public function test_writable_ids_refuse_a_trailing_newline(): void {
		foreach ( array( 'delete_credential', 'delete_webhook' ) as $method ) {
			$refusal = '';
			try {
				$this->secrets->{$method}( 'gh', "credential_1\n" );
			} catch ( RuntimeException $exception ) {
				$refusal = $exception->getMessage();
			}
			self::assertSame( 'Credential ID is invalid or immutable.', $refusal, $method );
		}
	}

	public function test_owner_and_repository_authority_keys_are_unique(): void {
		$this->secrets->save_webhook( 'gh', null, $this->owner( 'Owner', 'ExampleOwner' ), str_repeat( 'a', 32 ) );
		$this->secrets->save_webhook( 'gh', null, $this->repository( 'Repository', 'owner/example', '101' ), str_repeat( 'b', 32 ) );

		foreach ( array(
			$this->owner( 'Duplicate owner', 'exampleowner' ),
			$this->repository( 'Duplicate repository', 'renamed/example', '101' ),
		) as $metadata ) {
			try {
				$this->secrets->save_webhook( 'gh', null, $metadata, str_repeat( 'c', 32 ) );
				self::fail( 'Duplicate webhook authority must be rejected.' );
			} catch ( InvalidWebhookInput $exception ) {
				self::assertSame( InvalidWebhookInput::DUPLICATE_TARGET, $exception->reason );
				self::assertStringContainsString( 'already exists', $exception->getMessage() );
			}
		}
	}

	public function test_provider_profile_count_is_bounded_at_sixteen(): void {
		$this->fill( $this->secrets, SecretsFile::DEFAULT_WEBHOOK_PROFILES );
		self::assertCount( SecretsFile::DEFAULT_WEBHOOK_PROFILES, $this->secrets->webhook_profiles( 'gh' ) );

		try {
			$this->secrets->save_webhook( 'gh', null, $this->owner( 'Overflow', 'owner17' ), str_repeat( 'z', 32 ) );
			self::fail( 'A seventeenth default-limit secret must be refused.' );
		} catch ( InvalidWebhookInput $failure ) {
			self::assertSame( InvalidWebhookInput::CAPACITY, $failure->reason );
			self::assertStringContainsString( 'limit of 16', $failure->getMessage() );
			self::assertStringContainsString( 'shared owner secret', $failure->getMessage() );
		}
	}

	/** @return iterable<string, array{mixed, int}> */
	public static function configured_limits(): iterable {
		yield 'raised' => array( 20, 20 );
		yield 'ceiling' => array( SecretsFile::MAXIMUM_WEBHOOK_PROFILES, SecretsFile::MAXIMUM_WEBHOOK_PROFILES );
		yield 'below floor' => array( 8, SecretsFile::DEFAULT_WEBHOOK_PROFILES );
		yield 'above ceiling' => array( SecretsFile::MAXIMUM_WEBHOOK_PROFILES + 1, SecretsFile::DEFAULT_WEBHOOK_PROFILES );
		yield 'numeric string' => array( '32', SecretsFile::DEFAULT_WEBHOOK_PROFILES );
		yield 'float' => array( 32.0, SecretsFile::DEFAULT_WEBHOOK_PROFILES );
		yield 'boolean' => array( true, SecretsFile::DEFAULT_WEBHOOK_PROFILES );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'configured_limits' )]
	public function test_configured_limit_is_bounded_and_fails_closed_to_the_default( mixed $configured, int $expected ): void {
		self::assertSame( SecretsFile::DEFAULT_WEBHOOK_PROFILES, SecretsFile::webhook_profile_limit( array() ) );
		self::assertSame( $expected, SecretsFile::webhook_profile_limit( array( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' => $configured ) ) );
	}

	public function test_capacity_failure_keeps_the_one_argument_provider_constructor(): void {
		$generic = new InvalidWebhookInput( InvalidWebhookInput::CAPACITY );
		self::assertNull( $generic->limit );
		self::assertStringContainsString( 'shared owner secret', $generic->getMessage() );

		$limited = new InvalidWebhookInput( InvalidWebhookInput::CAPACITY, 20 );
		self::assertSame( 20, $limited->limit );
		self::assertStringContainsString( 'limit of 20', $limited->getMessage() );
	}

	public function test_raised_limit_admits_more_secrets_and_names_the_active_limit(): void {
		$raised = SecretsFileTestFactory::create( $this->path, array( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' => 20 ), ShippedSecretPolicyCatalog::create() );
		$this->fill( $raised, 20 );
		self::assertCount( 20, $raised->webhook_profiles( 'gh' ) );

		$this->expectException( InvalidWebhookInput::class );
		$this->expectExceptionMessage( 'limit of 20' );
		$raised->save_webhook( 'gh', null, $this->owner( 'Overflow', 'owner21' ), str_repeat( 'z', 32 ) );
	}

	public function test_lowered_limit_keeps_saved_secrets_readable_and_editable_but_refuses_additions(): void {
		$raised = SecretsFileTestFactory::create( $this->path, array( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' => 20 ), ShippedSecretPolicyCatalog::create() );
		$ids    = $this->fill( $raised, 20 );

		// The default-limit instance reads the same sidecar after the constant is removed.
		self::assertCount( 20, $this->secrets->webhook_profiles( 'gh' ) );
		self::assertCount( 20, $this->secrets->webhook_materials( 'gh' ), 'Management readers still resolve saved profiles above the limit.' );
		try {
			$this->secrets->webhook_materials( 'gh', intake: true );
			self::fail( 'Delivery intake above the limit must be refused.' );
		} catch ( InvalidWebhookInput $failure ) {
			self::assertSame( InvalidWebhookInput::CAPACITY, $failure->reason );
		}
		$this->secrets->save_webhook( 'gh', $ids[0], $this->owner( 'Renamed', 'owner1' ), str_repeat( 'y', 32 ) );
		self::assertSame( 'Renamed', $this->secrets->webhook_profiles( 'gh' )[ $ids[0] ]['label'] );
		try {
			$this->secrets->save_webhook( 'gh', null, $this->owner( 'Overflow', 'owner21' ), str_repeat( 'z', 32 ) );
			self::fail( 'An addition above a lowered limit must be refused.' );
		} catch ( InvalidWebhookInput $failure ) {
			self::assertSame( InvalidWebhookInput::CAPACITY, $failure->reason );
			self::assertStringContainsString( 'limit of 16', $failure->getMessage() );
		}
		self::assertTrue( $this->secrets->delete_webhook( 'gh', $ids[1] ) );
		self::assertCount( 19, $this->secrets->webhook_profiles( 'gh' ) );
	}

	public function test_submitted_secret_and_target_failures_are_closed_and_do_not_expose_the_secret(): void {
		$secret = "short-secret\ncanary";
		try {
			$this->secrets->save_webhook( 'gh', null, $this->owner( 'Invalid', 'not an owner!' ), str_repeat( 'v', 32 ) );
			self::fail( 'Malformed submitted webhook material must be rejected.' );
		} catch ( InvalidWebhookInput $failure ) {
			self::assertSame( InvalidWebhookInput::INVALID_TARGET, $failure->reason );
			self::assertStringNotContainsString( 'not an owner', $failure->getMessage() );
		}

		try {
			$this->secrets->save_webhook( 'gh', null, $this->owner( 'Invalid secret', 'valid-owner' ), $secret );
			self::fail( 'Malformed submitted webhook secret must be rejected.' );
		} catch ( InvalidWebhookInput $failure ) {
			self::assertSame( InvalidWebhookInput::INVALID_SECRET, $failure->reason );
			self::assertStringContainsString( '32 to 512 bytes', $failure->getMessage() );
			self::assertStringNotContainsString( $secret, $failure->getMessage() );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
			self::assertFalse( str_contains( (string) json_encode( $failure->getTrace() ), $secret ) );
		}
	}

	public function test_save_webhook_reports_secret_value_changes_atomically_from_the_write(): void {
		$changed = true;
		$id      = $this->secrets->save_webhook( 'gh', null, $this->owner( 'Acme', 'acme' ), str_repeat( 'a', 32 ), $changed );
		self::assertFalse( $changed, 'Creating a new secret never counts as a value rotation.' );

		$changed = true;
		$this->secrets->save_webhook( 'gh', $id, $this->owner( 'Acme renamed', 'acme' ), '', $changed );
		self::assertFalse( $changed, 'A label-only edit leaves the secret value unchanged.' );

		$changed = true;
		$this->secrets->save_webhook( 'gh', $id, $this->owner( 'Acme same', 'acme' ), str_repeat( 'a', 32 ), $changed );
		self::assertFalse( $changed, 'Submitting the identical secret value does not raise revision.' );

		$changed = false;
		$this->secrets->save_webhook( 'gh', $id, $this->owner( 'Acme rotated', 'acme' ), str_repeat( 'b', 32 ), $changed );
		self::assertTrue( $changed, 'Replacing an existing secret value raises revision and reports a change.' );
		self::assertSame( 2, $this->secrets->webhook_profiles( 'gh' )[ $id ]['revision'] );

		$changed = true;
		try {
			$this->secrets->save_webhook( 'gh', $id, $this->owner( 'Acme bad', 'acme' ), 'too-short', $changed );
			self::fail( 'An invalid replacement secret must be rejected.' );
		} catch ( InvalidWebhookInput $failure ) {
			self::assertSame( InvalidWebhookInput::INVALID_SECRET, $failure->reason );
			self::assertFalse( $changed, 'A failed write resets the out-parameter to false.' );
		}
	}

	public function test_removed_global_scope_and_constant_are_unavailable(): void {
		$policy = ShippedSecretPolicyCatalog::create()->webhook_policy( 'gh' );
		self::assertSame( array(), $policy->get_constant_names() );
		self::assertNull( $policy->webhook_from_constants( array( 'RAN_BOOSTER_GITHUB_WEBHOOK_SECRET' => str_repeat( 'a', 32 ) ) ) );

		$this->expectException( RuntimeException::class );
		$this->secrets->save_webhook(
			'gh',
			null,
			array(
				'label'        => 'Global',
				'scope'        => 'global',
				'target'       => '',
				'authority_id' => '',
			),
			str_repeat( 'a', 32 )
		);
	}

	public function test_storage_rejects_unknown_scopes_returned_by_apermissive_provider_policy(): void {
		$secrets = SecretsFileTestFactory::create( $this->path, array(), $this->permissive_webhook_policy_catalog() );

		foreach ( array( 'global', 'workspace' ) as $scope ) {
			try {
				$secrets->save_webhook(
					'gh',
					null,
					array(
						'label'        => 'Unsupported scope',
						'scope'        => $scope,
						'target'       => 'owner',
						'authority_id' => '',
					),
					str_repeat( 'a', 32 )
				);
				self::fail( 'Core storage must reject provider-defined webhook scope codes.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'Webhook secret scope must be owner or repository.', $exception->getMessage() );
			}
		}
	}

	/** @return list<string> */
	private function fill( SecretsFile $secrets, int $count ): array {
		$ids = array();
		foreach ( range( 1, $count ) as $index ) {
			$ids[] = $secrets->save_webhook(
				'gh',
				null,
				$this->owner( 'Owner ' . $index, 'owner' . $index ),
				str_repeat( chr( 64 + $index ), 32 )
			);
		}

		return $ids;
	}

	/** @return array<string, mixed> */
	private function owner( string $label, string $owner, string $origin = 'manual' ): array {
		return array(
			'label'        => $label,
			'scope'        => 'owner',
			'target'       => $owner,
			'authority_id' => '',
			'origin'       => $origin,
		);
	}

	/** @return array<string, mixed> */
	private function repository( string $label, string $repository, string $authority_id, string $origin = 'manual' ): array {
		return array(
			'label'        => $label,
			'scope'        => 'repository',
			'target'       => $repository,
			'authority_id' => $authority_id,
			'origin'       => $origin,
		);
	}

	private function permissive_webhook_policy_catalog(): ProviderSecretPolicyCatalog {
		return $this->webhook_policy_catalog_for( 'gh', null );
	}

	public function test_save_webhook_validates_standard_webhooks_secret_encoding_before_writing(): void {
		$secrets = SecretsFileTestFactory::create(
			$this->path,
			array(),
			$this->webhook_policy_catalog_for( 'gl', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS )
		);

		$invalid_secrets = array(
			'plaintext'          => 'plain-text-secret-with-dashes-123456',
			'base64url chars'    => 'whsec_' . str_repeat( 'a-b_', 11 ),
			'invalid base64'     => 'whsec_not!valid!base64!secret!value!!',
			// 20 raw bytes (< 24-byte minimum) encoded to 28 base64 chars (34 chars total with prefix).
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Deterministic short-key test fixture.
			'under 24 raw bytes' => 'whsec_' . base64_encode( 'standard-short-key20' ),
		);

		foreach ( $invalid_secrets as $label => $bad_secret ) {
			try {
				$secrets->save_webhook(
					'gl',
					null,
					$this->repository( 'Repo ' . $label, 'group/repo', '100' ),
					$bad_secret
				);
				self::fail( 'Expected invalid standard-webhooks secret to be rejected: ' . $label );
			} catch ( InvalidWebhookInput $failure ) {
				self::assertSame( InvalidWebhookInput::INVALID_SECRET, $failure->reason, $label );
			}
			self::assertFileDoesNotExist( $this->path, 'Rejected save must not write the sidecar: ' . $label );
		}

		// Valid whsec_ + canonical standard base64 (32 bytes -> 44 chars with '=' padding) succeeds.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Deterministic valid Standard Webhooks test key.
		$prefixed = 'whsec_' . base64_encode( 'standard-webhook-key-00000000032' );
		$saved_id = $secrets->save_webhook(
			'gl',
			null,
			$this->repository( 'Valid prefixed', 'group/repo', '100' ),
			$prefixed
		);
		self::assertSame( $prefixed, $secrets->webhook_materials( 'gl' )[ $saved_id ]['secret'] ?? null );

		// Valid raw canonical standard base64 (24 bytes -> 32 chars) also succeeds.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Deterministic valid raw Standard Webhooks test key.
		$raw_b64  = base64_encode( 'standard-webhook-key-024' );
		$owner_id = $secrets->save_webhook(
			'gl',
			null,
			$this->owner( 'Valid raw base64', 'group' ),
			$raw_b64
		);
		self::assertSame( $raw_b64, $secrets->webhook_materials( 'gl' )[ $owner_id ]['secret'] ?? null );

		// hub-hmac-sha256 providers continue accepting arbitrary 32..512 byte secrets unchanged.
		$hub_secrets = SecretsFileTestFactory::create(
			$this->path,
			array(),
			$this->webhook_policy_catalog_for( 'gh', WebhookVerificationSchemePolicy::HUB_HMAC_SHA256 )
		);
		$hub_id      = $hub_secrets->save_webhook(
			'gh',
			null,
			$this->owner( 'Hub plaintext', 'owner' ),
			'plain-text-secret-with-dashes-123456'
		);
		self::assertSame( 'plain-text-secret-with-dashes-123456', $hub_secrets->webhook_materials( 'gh' )[ $hub_id ]['secret'] ?? null );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_shared_token_secrets(): iterable {
		yield 'below 32-byte minimum' => array( str_repeat( 't', 31 ) );
		yield '257 bytes above ceiling' => array( str_repeat( 't', 257 ) );
		yield '512 bytes above ceiling' => array( str_repeat( 't', 512 ) );
		yield '258 UTF-8 bytes above ceiling' => array( str_repeat( "\xC3\xA9", 129 ) );
		yield '32 ASCII spaces only' => array( str_repeat( ' ', 32 ) );
		yield 'newline control character' => array( str_repeat( 't', 32 ) . "\n" );
		yield 'nul control character' => array( str_repeat( 't', 32 ) . "\0" );
		yield 'tab control character' => array( str_repeat( 't', 32 ) . "\t" );
		yield 'del control character' => array( str_repeat( 't', 32 ) . "\x7F" );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_shared_token_secrets' )]
	public function test_save_webhook_rejects_invalid_shared_token_secrets_before_writing( string $secret ): void {
		$secrets = SecretsFileTestFactory::create(
			$this->path,
			array(),
			$this->webhook_policy_catalog_for( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN )
		);

		try {
			$secrets->save_webhook( 'gl', null, $this->repository( 'Shared token', 'group/repo', '100' ), $secret );
			self::fail( 'Invalid shared-token secret must be rejected before writing.' );
		} catch ( InvalidWebhookInput $failure ) {
			$production_frames = array_values(
				array_filter(
					$failure->getTrace(),
					static fn ( array $frame ): bool => str_starts_with( (string) ( $frame['class'] ?? '' ), 'RAN\\' )
						&& ! str_starts_with( (string) ( $frame['class'] ?? '' ), 'RAN\\Tests\\' )
				)
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated trace assertion without loading WordPress.
			$encoded_trace = (string) json_encode( $production_frames );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Match JSON-escaped control/UTF-8 secret encodings in the trace assertion.
			$encoded_secret = substr( (string) json_encode( $secret ), 1, -1 );
			self::assertSame( InvalidWebhookInput::INVALID_SECRET, $failure->reason );
			self::assertStringNotContainsString( $secret, $failure->getMessage() );
			self::assertNotEmpty( $production_frames );
			self::assertFalse( str_contains( $encoded_trace, $secret ) );
			self::assertFalse( str_contains( $encoded_trace, $encoded_secret ) );
		}

		self::assertFileDoesNotExist( $this->path );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function accepted_scheme_secrets(): iterable {
		yield 'shared-token 32-byte floor' => array( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, str_repeat( 't', 32 ) );
		yield 'shared-token 256-byte ceiling' => array( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, str_repeat( 't', 256 ) );
		yield 'shared-token 256 UTF-8 bytes' => array( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, str_repeat( "\xC3\xA9", 128 ) );
		yield 'hub-hmac-sha256 257 bytes' => array( 'gh', WebhookVerificationSchemePolicy::HUB_HMAC_SHA256, str_repeat( 'h', 257 ) );
		yield 'hub-hmac-sha256 512 bytes' => array( 'gh', WebhookVerificationSchemePolicy::HUB_HMAC_SHA256, str_repeat( 'h', 512 ) );
		yield 'raw-hmac-sha256 512 bytes' => array( 'bb', WebhookVerificationSchemePolicy::RAW_HMAC_SHA256, str_repeat( 'r', 512 ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Deterministic 302-byte Standard Webhooks test key (> 256 bytes, <= 512 bytes).
		yield 'standard-webhooks 302-byte key' => array( 'gl', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS, 'whsec_' . base64_encode( str_repeat( 's', 220 ) ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'accepted_scheme_secrets' )]
	public function test_save_webhook_accepts_valid_shared_token_and_preserves_other_schemes(
		string $provider,
		string $scheme,
		string $secret
	): void {
		$secrets  = SecretsFileTestFactory::create(
			$this->path,
			array(),
			$this->webhook_policy_catalog_for( $provider, $scheme )
		);
		$saved_id = $secrets->save_webhook( $provider, null, $this->repository( 'Valid secret', 'group/repo', '100' ), $secret );

		self::assertSame( $secret, $secrets->webhook_materials( $provider )[ $saved_id ]['secret'] ?? null );
	}

	private function webhook_policy_catalog_for( string $provider, ?string $scheme ): ProviderSecretPolicyCatalog {
		$catalog = new ProviderSecretPolicyCatalog();
		$policy  = null === $scheme
			? new class( $provider ) implements ProviderWebhookPolicy {
				public function __construct( private string $provider ) {
				}

				public function get_provider(): ProviderCode {
					return ProviderCode::parse( $this->provider );
				}

				public function get_retained_headers(): array {
					return array();
				}

				public function get_signature_header(): string {
					return 'x-fixture-signature';
				}

				public function normalize_webhook( array $metadata, mixed $secret ): array {
					$result = $metadata + array( 'secret' => $secret );
					if ( ! isset( $result['label'] ) || ! is_string( $result['label'] ) ) {
						\PHPUnit\Framework\Assert::fail( 'Expected string label in the permissive scope fixture.' );
					}
					if ( ! isset( $result['scope'] ) || ! is_string( $result['scope'] ) ) {
						\PHPUnit\Framework\Assert::fail( 'Expected string scope in the permissive scope fixture.' );
					}
					if ( ! isset( $result['target'] ) || ! is_string( $result['target'] ) ) {
						\PHPUnit\Framework\Assert::fail( 'Expected string target in the permissive scope fixture.' );
					}
					if ( ! isset( $result['authority_id'] ) || ! is_string( $result['authority_id'] ) ) {
						\PHPUnit\Framework\Assert::fail( 'Expected string authority_id in the permissive scope fixture.' );
					}
					if ( ! isset( $result['secret'] ) || ! is_string( $result['secret'] ) ) {
						\PHPUnit\Framework\Assert::fail( 'Expected string secret in the permissive scope fixture.' );
					}
					return $result;
				}

				public function get_constant_names(): array {
					return array();
				}

				public function repository_webhook_settings_url( string $locator ): ?string {
					unset( $locator );
					return null;
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of webhook_from_constants retains the production method contract; these inputs do not affect this controlled result.
				public function webhook_from_constants( array $constants ): ?array {
					return null;
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of authorize_webhook retains the production method contract; these inputs do not affect this controlled result.
				public function authorize_webhook(
					SignedWebhookVerification $verification,
					string $repository_authority_id,
					string $repository
				): bool {
					return false;
				}

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of repository_target_matches retains the production method contract; these inputs do not affect this controlled result.
				public function repository_target_matches( string $target, string $repository_locator ): bool {
					return false;
				}
			}
			: new class( $provider, $scheme ) implements ProviderWebhookPolicy, WebhookVerificationSchemePolicy {
				public function __construct(
					private string $provider,
					private string $scheme
				) {
				}

				public function get_provider(): ProviderCode {
					return ProviderCode::parse( $this->provider );
				}

				public function get_retained_headers(): array {
					return array();
				}

				public function get_signature_header(): string {
					return 'webhook-signature';
				}

				public function get_verification_scheme(): string {
					return $this->scheme;
				}

				public function normalize_webhook( array $metadata, mixed $secret ): array {
					return array(
						'label'        => is_string( $metadata['label'] ?? null ) ? $metadata['label'] : '',
						'scope'        => is_string( $metadata['scope'] ?? null ) ? $metadata['scope'] : 'repository',
						'target'       => is_string( $metadata['target'] ?? null ) ? $metadata['target'] : '',
						'authority_id' => is_string( $metadata['authority_id'] ?? null ) ? $metadata['authority_id'] : '',
						'secret'       => is_string( $secret ) ? $secret : '',
					);
				}

				public function get_constant_names(): array {
					return array();
				}

				public function repository_webhook_settings_url( string $locator ): ?string {
					unset( $locator );
					return null;
				}

				public function webhook_from_constants( array $constants ): ?array {
					unset( $constants );
					return null;
				}

				public function authorize_webhook(
					SignedWebhookVerification $verification,
					string $repository_authority_id,
					string $repository
				): bool {
					unset( $verification, $repository_authority_id, $repository );
					return false;
				}

				public function repository_target_matches( string $target, string $repository_locator ): bool {
					unset( $target, $repository_locator );
					return false;
				}
			};
		$catalog->register( ProviderCode::parse( $provider ), null, $policy );

		return $catalog;
	}
}
