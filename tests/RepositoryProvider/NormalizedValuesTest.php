<?php
/**
 * Unit tests for normalized repository provider value objects and webhook request budgets.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\ManagedRepository;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryBrowseMode;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Tests\Support\AssertsExceptions;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use TypeError;

/** Checks provider wire values and rejection boundaries independently of provider adapters. */
final class NormalizedValuesTest extends TestCase {
	use AssertsExceptions;

	private const GITHUB_HEADERS    = array( 'x-github-event', 'x-github-delivery', 'x-hub-signature-256' );
	private const BITBUCKET_HEADERS = array( 'x-event-key', 'x-request-uuid', 'x-hub-signature' );
	private const STANDARD_HEADERS  = array( 'webhook-id', 'webhook-timestamp', 'webhook-signature' );

	public function test_repository_descriptor_has_the_exact_normalized_edge_shape(): void {
		$repository = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'RocketsAreNostalgic/ran-booster', 'ran-booster', '1234', true, 'main', 'credential-one' );

		self::assertSame(
			array(
				'provider'               => 'gh',
				'locator'                => 'RocketsAreNostalgic/ran-booster',
				'package_slug'           => 'ran-booster',
				'provider_repository_id' => '1234',
				'private'                => true,
				'default_branch'         => 'main',
				'credential_id'          => 'credential-one',
			),
			$repository->to_array()
		);
	}

	public function test_owned_named_arguments_preserve_positional_defaults_and_wire_values(): void {
		$provider = ProviderCode::parse( 'gh' );
		foreach ( array( false, true ) as $is_private ) {
			$descriptor = new RepositoryDescriptor( provider: $provider, locator: 'owner/package', package_slug: 'package', provider_repository_id: '1234', is_private: $is_private, default_branch: 'main', credential_id: 'credential-one' );
			$positional = new RepositoryDescriptor( $provider, 'owner/package', 'package', '1234', $is_private, 'main', 'credential-one' );
			self::assertEquals( $positional, $descriptor );
			self::assertSame( $positional->to_array(), $descriptor->to_array() );
			self::assertSame( $is_private, $descriptor->to_array()['private'] );
			self::assertSame( $is_private, $descriptor->private );

			$reference = new RepositoryReference( locator: 'owner/package', provider_repository_id: '1234', is_private: $is_private, credential_id: 'credential-one' );
			self::assertEquals( new RepositoryReference( 'owner/package', '1234', $is_private, 'credential-one' ), $reference );
			self::assertEquals( RepositoryReference::from_descriptor( $descriptor ), $reference );
			self::assertSame( $is_private, $reference->with_credential( null )->private );

			$managed = new ManagedRepository( provider: $provider, locator: 'owner/package', provider_repository_id: '1234', branch: 'main', is_private: $is_private, credential_id: 'credential-one' );
			self::assertEquals( new ManagedRepository( $provider, 'owner/package', '1234', 'main', $is_private, 'credential-one' ), $managed );
			self::assertEquals( $reference, $managed->reference );
		}

		$defaults = new ManagedRepository( provider: 'gh', locator: 'owner/package', provider_repository_id: '1234', branch: '' );
		self::assertEquals( new ManagedRepository( 'gh', 'owner/package', '1234', '' ), $defaults );
		self::assertFalse( $defaults->reference->private );
		self::assertNull( $defaults->reference->credential_id );
		self::assertSame( 'main', $defaults->branch );
		foreach ( array( RepositoryDescriptor::class, RepositoryReference::class ) as $class ) {
			$property = ( new ReflectionClass( $class ) )->getProperty( 'private' );
			self::assertTrue( $property->isPublic() );
			self::assertTrue( $property->isReadOnly() );
		}
	}

	public function test_reference_credential_changes_preserve_optional_and_opaque_repository_identity(): void {
		foreach ( array( null, 'fixture:group/subgroup/package' ) as $repository_id ) {
			$reference = new RepositoryReference( 'group/subgroup/package', $repository_id, true, null );
			$updated   = $reference->with_credential( 'credential-one' );

			self::assertSame( $repository_id, $updated->provider_repository_id );
			self::assertSame( $reference->locator, $updated->locator );
			self::assertTrue( $updated->private );
			self::assertSame( 'credential-one', $updated->credential_id );
			self::assertNull( $reference->credential_id );
		}
	}

	/** @return iterable<string, array{string, string, string, string, string}> */
	public static function repository_identities(): iterable {
		yield 'opaque' => array( 'fixture', ' group/subgroup/package ', 'package', 'fixture:group/subgroup/package', 'main' );
		yield 'mixed case' => array( 'gh', 'RocketsAreNostalgic/tnyGmaps', 'tnyGmaps', '565105478', 'master' );
		yield 'byte limits' => array( 'fixture', str_repeat( 'l', 512 ), str_repeat( 's', 191 ), 'fixture-id', 'main' );
	}

	#[DataProvider( 'repository_identities' )]
	public function test_repository_contracts_preserve_identity( string $provider, string $locator, string $slug, string $id, string $branch ): void {
		$repository = new RepositoryDescriptor( ProviderCode::parse( $provider ), $locator, $slug, $id, false, $branch, null );

		self::assertSame( $locator, ( new RepositoryLookupRequest( $locator ) )->locator );
		self::assertSame( $locator, $repository->locator );
		self::assertSame( $locator, RepositoryReference::from_descriptor( $repository )->locator );
		self::assertSame( $slug, $repository->package_slug );
		self::assertSame( $id, $repository->provider_repository_id );
	}

	/** @return iterable<string, array{string}> */
	public static function invalid_opaque_locators(): iterable {
		yield 'empty' => array( '' );
		yield 'newline' => array( "group/pack\nage" );
		yield 'oversized' => array( str_repeat( 'l', 513 ) );
	}

	#[DataProvider( 'invalid_opaque_locators' )]
	public function test_repository_contracts_reject_invalid_locators( string $locator ): void {
		self::assert_throws( InvalidArgumentException::class, static fn () => new RepositoryLookupRequest( $locator ) );
		self::assert_throws( InvalidArgumentException::class, static fn () => new RepositoryReference( $locator, 'fixture-id', false, null ) );
		self::assert_throws( InvalidArgumentException::class, static fn () => new RepositoryDescriptor( ProviderCode::parse( 'fixture' ), $locator, 'package', 'fixture-id', false, 'main', null ) );
	}

	public function test_descriptor_rejects_invalid_slugs(): void {
		foreach ( array( '', 'group/package', '../package', str_repeat( 's', 192 ) ) as $slug ) {
			self::assert_throws(
				InvalidArgumentException::class,
				static fn () => new RepositoryDescriptor( ProviderCode::parse( 'fixture' ), 'group/subgroup/package', $slug, 'fixture-id', false, 'main', null )
			);
		}
	}

	public function test_repository_references_and_archive_requests_enforce_optional_branch_contract(): void {
		$repository = new RepositoryDescriptor( ProviderCode::parse( 'bb' ), 'workspace/project', 'project', '{repository-uuid}', false, 'main', null );
		$reference  = RepositoryReference::from_descriptor( $repository );
		$request    = new ArchiveRequest( $reference, 'd34db33f', 'main' );

		self::assertSame( 'workspace/project', $reference->locator );
		self::assertFalse( $reference->private );
		self::assertSame( 'd34db33f', $request->ref );
		self::assertSame( 'main', $request->expected_branch );
		self::assertSame( $reference, $request->repository );
		self::assertNull( ( new ArchiveRequest( $reference, 'd34db33f' ) )->expected_branch );

		self::assert_throws( InvalidArgumentException::class, static fn () => new ArchiveRequest( $reference, 'd34db33f', " \t\n" ) );
	}

	public function test_repository_browse_request_carries_scope_and_requires_credential_for_accessible_mode(): void {
		$public = RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic' );
		self::assertSame( RepositoryBrowseMode::PUBLIC_OWNER, $public->get_mode() );
		self::assertSame( 'RocketsAreNostalgic', $public->get_owner() );
		self::assertNull( $public->get_credential_id() );

		$public_with_profile = RepositoryBrowseRequest::public_owner( 'RocketsAreNostalgic', 'public-lookup' );
		self::assertSame( RepositoryBrowseMode::PUBLIC_OWNER, $public_with_profile->get_mode() );
		self::assertSame( 'RocketsAreNostalgic', $public_with_profile->get_owner() );
		self::assertSame( 'public-lookup', $public_with_profile->get_credential_id() );

		$accessible = RepositoryBrowseRequest::accessible( 'credential-one' );
		self::assertSame( RepositoryBrowseMode::ACCESSIBLE, $accessible->get_mode() );
		self::assertNull( $accessible->get_owner() );
		self::assertSame( 'credential-one', $accessible->get_credential_id() );

		self::assert_throws( InvalidArgumentException::class, static fn () => new RepositoryBrowseRequest( RepositoryBrowseMode::ACCESSIBLE ) );
	}

	public function test_push_event_has_the_exact_normalized_edge_shape(): void {
		$event = new PushEvent( ProviderCode::parse( 'bb' ), 'workspace/project', '{repository-uuid}', 'main', 'd34db33f', 'delivery-one' );

		self::assertSame(
			array(
				'provider'               => 'bb',
				'repository'             => 'workspace/project',
				'provider_repository_id' => '{repository-uuid}',
				'branch'                 => 'main',
				'commit'                 => 'd34db33f',
				'delivery_id'            => 'delivery-one',
			),
			$event->to_array()
		);
	}

	public function test_webhook_envelope_orders_events_distinguishes_probe_and_ignored_and_rejects_empty_events(): void {
		$first  = new PushEvent( ProviderCode::parse( 'bb' ), 'workspace/project', 'one', 'main', 'aaa', 'request' );
		$second = new PushEvent( ProviderCode::parse( 'bb' ), 'workspace/project', 'one', 'release', 'bbb', 'request' );
		foreach ( array(
			WebhookEnvelope::events( $first, $second ),
			WebhookEnvelope::events( second: $first, first: $second ),
			WebhookEnvelope::events( $first, remaining: $second ),
		) as $envelope ) {
			self::assertTrue( $envelope->has_events() );
			self::assertFalse( $envelope->is_probe() );
			self::assertFalse( $envelope->is_ignored() );
			self::assertSame( array( $first, $second ), $envelope->get_events() );
		}
		self::assert_throws( InvalidArgumentException::class, static fn () => WebhookEnvelope::events() );

		$empty_probe = WebhookEnvelope::probe();
		self::assertTrue( $empty_probe->is_probe() );
		self::assertSame( array(), $empty_probe->get_events() );
		self::assertNull( $empty_probe->get_repository_id() );
		self::assertNull( $empty_probe->get_repository() );

		$named_probe = WebhookEnvelope::probe( '4001', 'owner/example' );
		self::assertTrue( $named_probe->is_probe() );
		self::assertSame( '4001', $named_probe->get_repository_id() );
		self::assertSame( 'owner/example', $named_probe->get_repository() );

		$blank_probe = WebhookEnvelope::probe( '  ', "\t" );
		self::assertNull( $blank_probe->get_repository_id() );
		self::assertNull( $blank_probe->get_repository() );

		self::assertTrue( WebhookEnvelope::ignored()->is_ignored() );
		self::assertSame( array(), WebhookEnvelope::ignored()->get_events() );
	}

	public function test_webhook_request_normalizes_aliases_and_drops_unplanned_or_sensitive_headers(): void {
		$github = self::github_request(
			array(
				'X-GitHub-Event'      => array( 'push' ),
				'X-GitHub-Delivery'   => array( 'delivery-one' ),
				'X-Hub-Signature-256' => array( 'sha256=signature' ),
			),
			'{"ref":"refs/heads/main"}'
		);
		self::assertSame( '{"ref":"refs/heads/main"}', $github->get_body() );
		self::assertSame( 'push', $github->get_header( 'x-github-event' ) );
		self::assertSame( 'delivery-one', $github->get_header( 'X-GITHUB-DELIVERY' ) );
		self::assertSame( 'sha256=signature', $github->get_header( 'x-hub-signature-256' ) );
		self::assertSame( array( 'push' ), $github->get_raw_header_values( 'X_GITHUB_EVENT' ) );

		$aliased = self::github_request(
			array(
				'X-GitHub-Event' => array( ' push ', 'push' ),
				'X_GitHub_Event' => 'push',
			)
		);
		self::assertSame( 'push', $aliased->get_header( 'x-github-event' ) );
		self::assertSame( array( ' push ', 'push', 'push' ), $aliased->get_raw_header_values( 'x-github-event' ) );
		self::assertSame( array(), $aliased->get_raw_header_values( 'authorization' ) );

		$bitbucket = new WebhookRequest(
			ProviderCode::parse( 'bb' ),
			'{}',
			array(
				'X_EVENT_KEY'     => array( 'repo:push' ),
				'x_request_UUID'  => 'request-one',
				'X_HUB_SIGNATURE' => array( 'signature' ),
			),
			self::BITBUCKET_HEADERS
		);
		self::assertSame( 'repo:push', $bitbucket->get_header( 'x-event-key' ) );
		self::assertSame( 'request-one', $bitbucket->get_header( 'X_REQUEST_UUID' ) );
		self::assertSame( 'signature', $bitbucket->get_header( 'x-hub-signature' ) );

		$filtered = self::github_request(
			array(
				'Authorization'   => array( 'Bearer omitted' ),
				'Cookie'          => array( 'session=omitted' ),
				'X-Custom-Secret' => array( 'omitted' ),
				'X-GitHub-Event'  => array( 'push' ),
			)
		);
		foreach ( array( 'authorization', 'cookie', 'x-custom-secret' ) as $name ) {
			self::assertNull( $filtered->get_header( $name ) );
			self::assertSame( array(), $filtered->get_raw_header_values( $name ) );
		}
		self::assertSame( 'push', $filtered->get_header( 'x-github-event' ) );
	}

	/** @return iterable<string, array{string|list<string>}> */
	public static function invalid_event_headers(): iterable {
		yield 'ambiguous' => array( array( 'push', 'ping' ) );
		yield 'missing' => array( array() );
		yield 'oversized' => array( str_repeat( 'e', 257 ) );
	}

	/** @param string|list<string> $value */
	#[DataProvider( 'invalid_event_headers' )]
	public function test_webhook_request_rejects_invalid_retained_values( #[\SensitiveParameter] string|array $value ): void {
		$this->expectException( InvalidArgumentException::class );
		self::github_request( array( 'X-GitHub-Event' => $value ) );
	}

	public function test_webhook_request_enforces_standard_signature_ceiling_malformed_auth_retention_and_aggregate_cap(): void {
		$sixteen_signatures = implode( ' ', array_fill( 0, 16, 'v1,' . str_repeat( 'A', 43 ) . '=' ) );
		$standard           = new WebhookRequest(
			ProviderCode::parse( 'gl' ),
			'{}',
			array( 'Webhook-Signature' => $sixteen_signatures ),
			self::STANDARD_HEADERS
		);
		self::assertSame( $sixteen_signatures, $standard->get_header( 'webhook-signature' ) );
		self::assertSame( array( $sixteen_signatures ), $standard->get_raw_header_values( 'webhook-signature' ) );
		self::assert_throws(
			InvalidArgumentException::class,
			static fn () => new WebhookRequest( ProviderCode::parse( 'gl' ), '{}', array( 'Webhook-Signature' => str_repeat( 's', 1025 ) ), array( 'webhook-signature' ) )
		);

		$malformed = new WebhookRequest(
			ProviderCode::parse( 'gl' ),
			'{}',
			array(
				'webhook-id'        => array( 'msg_1', 'msg_2' ),
				'webhook-timestamp' => '   ',
				'webhook-signature' => array(),
			),
			self::STANDARD_HEADERS
		);
		self::assertNull( $malformed->get_header( 'webhook-id' ) );
		self::assertNull( $malformed->get_header( 'webhook-timestamp' ) );
		self::assertNull( $malformed->get_header( 'webhook-signature' ) );
		self::assertSame( array( 'msg_1', 'msg_2' ), $malformed->get_raw_header_values( 'webhook-id' ) );
		self::assertSame( array( '   ' ), $malformed->get_raw_header_values( 'webhook-timestamp' ) );
		self::assertSame( array( '' ), $malformed->get_raw_header_values( 'webhook-signature' ) );

		$headers = array();
		$policy  = array();
		foreach ( range( 1, 16 ) as $index ) {
			$name             = 'x-provider-' . $index;
			$headers[ $name ] = str_repeat( 'v', 128 );
			$policy[]         = $name;
		}
		self::assert_throws(
			InvalidArgumentException::class,
			static fn () => new WebhookRequest( ProviderCode::parse( 'gh' ), '{}', $headers, $policy )
		);
	}

	public function test_valid_credential_validation_result_contains_no_display_message(): void {
		self::assertTrue( CredentialValidationResult::valid()->is_valid() );
		self::assertNull( CredentialValidationResult::valid()->get_display_message() );
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function untrusted_credential_validation_messages(): array {
		return array(
			'canary'    => array( 'invalid', 'provider-validation-canary', CredentialValidationResult::INVALID, 'The repository provider rejected this credential.' ),
			'header'    => array( 'unavailable', 'Authorization: Bearer provider-header-canary', CredentialValidationResult::UNAVAILABLE, 'The repository provider could not validate this credential. Try again later.' ),
			'multiline' => array( 'rate_limited', "Validation failed\r\nSet-Cookie: provider-multiline-canary=1", CredentialValidationResult::RATE_LIMITED, 'The repository provider rate-limited credential validation. Try again later.' ),
			'oversize'  => array( 'invalid_response', str_repeat( 'provider-oversize-canary-', 256 ), CredentialValidationResult::INVALID_RESPONSE, 'The repository provider returned an invalid credential-validation response.' ),
		);
	}

	#[DataProvider( 'untrusted_credential_validation_messages' )]
	public function test_credential_validation_result_discards_untrusted_provider_text(
		string $factory,
		#[\SensitiveParameter] string $untrusted_message,
		string $reason,
		string $expected_message
	): void {
		$factory_method = new ReflectionMethod( CredentialValidationResult::class, $factory );
		$result         = $factory_method->invokeArgs( null, array() );

		// The only optional input is the typed carrier; provider text cannot be passed.
		self::assertSame( 1, $factory_method->getNumberOfParameters() );
		$parameter_type = $factory_method->getParameters()[0]->getType();
		self::assertInstanceOf( ReflectionNamedType::class, $parameter_type );
		self::assertSame( ProviderFailure::class, $parameter_type->getName() );
		self::assertTrue( $parameter_type->allowsNull() );

		$error = self::assert_throws( TypeError::class, static fn () => $factory_method->invokeArgs( null, array( $untrusted_message ) ), 'A factory must not accept provider text.' );
		self::assertStringContainsString( 'ProviderFailure', $error->getMessage() );

		self::assertInstanceOf( CredentialValidationResult::class, $result );
		self::assertFalse( $result->is_valid() );
		self::assertSame( $reason, $result->reason );
		self::assertSame( $expected_message, $result->get_display_message() );
		self::assertNotSame( '', $result->get_display_message() );
		self::assertLessThanOrEqual( 160, strlen( $expected_message ) );
		self::assertDoesNotMatchRegularExpression( '/[\x00-\x1F\x7F]/', $expected_message );
		self::assertStringNotContainsString( 'canary', $expected_message );
		self::assertStringNotContainsString( $untrusted_message, $expected_message );
	}

	/** @param class-string $class_name */
	#[TestWith( array( RepositoryDescriptor::class ) )]
	#[TestWith( array( RepositoryBrowseRequest::class ) )]
	#[TestWith( array( RepositoryReference::class ) )]
	#[TestWith( array( ArchiveRequest::class ) )]
	#[TestWith( array( PushEvent::class ) )]
	public function test_data_transfer_objects_do_not_expose_raw_secret_or_token_fields( string $class_name ): void {
		$properties = array_column( ( new ReflectionClass( $class_name ) )->getProperties(), 'name' );
		self::assertNotEmpty( $properties );
		self::assertDoesNotMatchRegularExpression( '/(?:token|secret)/i', implode( ' ', $properties ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function invalid_release_artifact_fields(): iterable {
		yield 'oversized artifact identity' => array( str_repeat( 'a', 192 ), '' );
		yield 'spaces-only artifact identity' => array( '   ', '' );
		yield 'padded oversized artifact identity' => array( str_repeat( ' ', 190 ) . 'a ', '' );
		yield 'control char in artifact identity' => array( "asset\n1", '' );
		yield 'NUL in artifact identity' => array( "asset\0", '' );
		yield 'uppercase sha256' => array( 'asset-1', str_repeat( 'A', 64 ) );
		yield 'short sha256' => array( 'asset-1', str_repeat( 'a', 63 ) );
		yield 'prefixed sha256' => array( 'asset-1', 'sha256:' . str_repeat( 'a', 64 ) );
		yield 'non-hex sha256' => array( 'asset-1', str_repeat( 'g', 64 ) );
	}

	#[DataProvider( 'invalid_release_artifact_fields' )]
	public function test_release_candidate_and_inspection_reject_unbounded_artifact_fields( string $identity, string $sha256 ): void {
		self::assert_throws( InvalidArgumentException::class, static fn () => self::candidate( $identity, $sha256 ) );
		self::assert_throws( InvalidArgumentException::class, static fn () => self::inspection( $identity, $sha256 ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function valid_artifact_fields(): iterable {
		yield 'byte limits' => array( str_repeat( 'x', 191 ), str_repeat( 'a', 64 ) );
		yield 'empty' => array( '', '' );
	}

	#[DataProvider( 'valid_artifact_fields' )]
	public function test_release_candidate_and_inspection_preserve_artifact_fields( string $identity, string $sha ): void {
		foreach ( array( self::candidate( $identity, $sha ), self::inspection( $identity, $sha ) ) as $release ) {
			self::assertSame( $identity, $release->artifact_identity );
			self::assertSame( $sha, $release->artifact_sha256 );
		}
	}

	public function test_provider_admin_metadata_validates_and_rejects_locator_hints(): void {
		self::assertSame( 'owner/repository', ( new ProviderAdminMetadata( array(), array(), null, null, '  owner/repository  ' ) )->repository_locator_hint );

		foreach ( array( "owner/repo\n", "owner/repo\0", str_repeat( 'a', 501 ), str_repeat( ' ', 250 ) . 'a' . str_repeat( ' ', 250 ), str_repeat( ' ', 501 ) ) as $hint ) {
			self::assert_throws( InvalidArgumentException::class, static fn () => new ProviderAdminMetadata( array(), array(), null, null, $hint ) );
		}
	}

	/** @return iterable<string, array{string, string, string, string, string}> */
	public static function invalid_push_event_inputs(): iterable {
		yield 'oversized repository' => array( str_repeat( 'a', 513 ), 'repo-1', 'main', 'abc123', 'del-1' );
		yield 'control char in repository' => array( "owner/repo\n", 'repo-1', 'main', 'abc123', 'del-1' );
		yield 'oversized provider_repository_id' => array( 'owner/repo', str_repeat( '1', 192 ), 'main', 'abc123', 'del-1' );
		yield 'control char in provider_repository_id' => array( 'owner/repo', "repo\r1", 'main', 'abc123', 'del-1' );
		yield 'oversized branch' => array( 'owner/repo', 'repo-1', str_repeat( 'b', 256 ), 'abc123', 'del-1' );
		yield 'control char in branch' => array( 'owner/repo', 'repo-1', "main\x7F", 'abc123', 'del-1' );
		yield 'oversized commit' => array( 'owner/repo', 'repo-1', 'main', str_repeat( 'c', 192 ), 'del-1' );
		yield 'control char in commit' => array( 'owner/repo', 'repo-1', 'main', "abc\0def", 'del-1' );
		yield 'oversized delivery_id' => array( 'owner/repo', 'repo-1', 'main', 'abc123', str_repeat( 'd', 192 ) );
		yield 'control char in delivery_id' => array( 'owner/repo', 'repo-1', 'main', 'abc123', "del\t1" );
	}

	#[DataProvider( 'invalid_push_event_inputs' )]
	public function test_push_event_rejects_oversized_and_control_character_inputs(
		string $repository,
		string $repository_id,
		string $branch,
		string $commit,
		string $delivery_id
	): void {
		$this->expectException( InvalidArgumentException::class );

		new PushEvent( ProviderCode::parse( 'gh' ), $repository, $repository_id, $branch, $commit, $delivery_id );
	}

	/** @return iterable<string, array{?string, ?string}> */
	public static function invalid_webhook_probe_inputs(): iterable {
		yield 'oversized repository_id' => array( str_repeat( '1', 192 ), null );
		yield 'oversized whitespace repository_id' => array( str_repeat( ' ', 192 ), null );
		yield 'newline in repository_id' => array( "4001\n", null );
		yield 'bare newline repository_id' => array( "\n", null );
		yield 'bare NUL repository_id' => array( "\0", null );
		yield 'tab in non-blank repository_id' => array( "4001\t", null );
		yield 'oversized repository' => array( null, str_repeat( 'a', 513 ) );
		yield 'oversized whitespace repository' => array( null, str_repeat( ' ', 513 ) );
		yield 'newline in repository' => array( null, "owner/repo\r\n" );
		yield 'bare NUL repository' => array( null, "\0" );
		yield 'tab in non-blank repository' => array( null, "owner/repo\t" );
	}

	#[DataProvider( 'invalid_webhook_probe_inputs' )]
	public function test_webhook_probe_rejects_oversized_and_control_character_inputs( ?string $repository_id, ?string $repository ): void {
		$this->expectException( InvalidArgumentException::class );

		WebhookEnvelope::probe( $repository_id, $repository );
	}

	/** @param array<string, string|list<string>> $headers */
	private static function github_request( #[\SensitiveParameter] array $headers, string $body = '{}' ): WebhookRequest {
		return new WebhookRequest( ProviderCode::parse( 'gh' ), $body, $headers, self::GITHUB_HEADERS );
	}

	private static function candidate( string $identity, string $sha256 ): RepositoryReleaseCandidate {
		return new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-08-17T12:00:00Z', array( 'example-1.2.3.zip' ), $identity, $sha256 );
	}

	private static function inspection( string $identity, string $sha256 ): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ), $identity, $sha256 );
	}
}
