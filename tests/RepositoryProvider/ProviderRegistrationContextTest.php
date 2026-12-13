<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidence;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\InvalidProviderPolicy;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;

final class ProviderRegistrationContextTest extends TestCase {

	public function test_context_exposes_bounded_policy_and_native_checkpoints_and_resolves_lazily(): void {
		$resolutions = 0;
		$context     = new ProviderRegistrationContext(
			static function () use ( &$resolutions ): int {
				++$resolutions;

				return 52_428_800;
			},
		);
		$methods     = get_class_methods( ProviderRegistrationContext::class );
		sort( $methods );

		self::assertSame( 0, $resolutions );
		self::assertSame( 52_428_800, $context->maximum_artifact_bytes() );
		self::assertSame( 1, $resolutions );
		self::assertSame( array( '__construct', 'begin_native_mutation', 'complete_native_mutation', 'maximum_artifact_bytes', 'operation_allowed' ), $methods );
		self::assertSame( array(), ( new \ReflectionClass( ProviderRegistrationContext::class ) )->getProperties( \ReflectionProperty::IS_PUBLIC ) );
	}

	public function test_native_callbacks_are_lazy_and_completion_survives_revoked_approval(): void {
		$allowed = true;
		$events  = array();
		$context = new ProviderRegistrationContext(
			static fn (): int => 1,
			static function () use ( &$allowed ): bool {
				return $allowed; },
			static function ( string $type, string $identity ) use ( &$events ): string {
				$events[] = array( 'begin', $type, $identity );
				return 'exact-owner';
			},
			static function ( string $owner, string $type, string $identity, string $outcome ) use ( &$events ): void {
				$events[] = array( 'complete', $owner, $type, $identity, $outcome );
			}
		);
		self::assertSame( array(), $events );
		self::assertSame( 'exact-owner', $context->begin_native_mutation( 'plugin', 'fixture/main.php' ) );
		$allowed = false;
		$context->complete_native_mutation( 'exact-owner', 'plugin', 'fixture/main.php', 'uncertain' );
		self::assertSame( array( array( 'begin', 'plugin', 'fixture/main.php' ), array( 'complete', 'exact-owner', 'plugin', 'fixture/main.php', 'uncertain' ) ), $events );
		try {
			$context->begin_native_mutation( 'plugin', 'fixture/main.php' );
			self::fail( 'Revoked approval started a native update.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Native provider mutation coordination is unavailable.', $failure->getMessage() );
		}
		self::assertCount( 2, $events );
	}

	public function test_absent_native_callbacks_refuse_both_checkpoints(): void {
		$context = new ProviderRegistrationContext( static fn (): int => 1 );
		foreach ( array( static fn (): string => $context->begin_native_mutation( 'theme', 'fixture' ), static fn () => $context->complete_native_mutation( 'owner', 'theme', 'fixture', 'uncertain' ) ) as $operation ) {
			try {
				$operation();
				self::fail( 'Missing native coordination was accepted.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'Native provider mutation coordination is unavailable.', $failure->getMessage() );
			}
		}
	}

	public function test_partial_native_callback_pair_is_rejected_without_invocation(): void {
		$begin    = static function ( string $type, string $identity ): never {
			throw new \LogicException( $type . $identity );
		};
		$complete = static function ( string $owner, string $type, string $identity, string $outcome ): never {
			throw new \LogicException( $owner . $type . $identity . $outcome );
		};
		foreach ( array( array( $begin, null ), array( null, $complete ) ) as $pair ) {
			try {
				new ProviderRegistrationContext( static fn (): int => 1, null, $pair[0], $pair[1] );
				self::fail( 'Partial callback pair was accepted.' );
			} catch ( \InvalidArgumentException $failure ) {
				self::assertSame( 'Native provider mutation callbacks must be supplied together.', $failure->getMessage() );
			}
		}
	}

	public function test_throwing_operation_guard_refuses_native_begin_without_calling_host(): void {
		$context = new ProviderRegistrationContext(
			static fn (): int => 1,
			static function (): never {
				throw new \LogicException( 'lost authority' ); },
			static function ( string $type, string $identity ): never {
				throw new \LogicException( $type . $identity ); },
			static function ( string $owner, string $type, string $identity, string $outcome ): never {
				throw new \LogicException( $owner . $type . $identity . $outcome ); }
		);
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Native provider mutation coordination is unavailable.' );
		$context->begin_native_mutation( 'theme', 'fixture' );
	}

	public function test_native_host_failures_are_not_reported_as_success(): void {
		$failure = new \RuntimeException( 'host refused' );
		$context = new ProviderRegistrationContext(
			static fn (): int => 1,
			null,
			static function ( string $type, string $identity ) use ( $failure ): never {
				unset( $type, $identity );
				throw $failure; },
			static function ( string $owner, string $type, string $identity, string $outcome ) use ( $failure ): never {
				unset( $owner, $type, $identity, $outcome );
				throw $failure; }
		);
		foreach ( array( static fn (): string => $context->begin_native_mutation( 'theme', 'fixture' ), static fn () => $context->complete_native_mutation( 'owner', 'theme', 'fixture', 'uncertain' ) ) as $operation ) {
			try {
				$operation();
				self::fail( 'Host refusal was ignored.' );
			} catch ( \RuntimeException $observed ) {
				self::assertSame( $failure, $observed );
			}
		}
	}

	public function test_context_defers_resolver_failure_until_policy_is_read(): void {
		$context = new ProviderRegistrationContext(
			static function (): int {
				throw new \InvalidArgumentException( 'invalid host policy' );
			},
		);

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'invalid host policy' );

		$context->maximum_artifact_bytes();
	}

	public function test_every_opted_in_credential_bearing_factory_receives_the_same_host_context(): void {
		$context  = new ProviderRegistrationContext( static fn (): int => 67_108_864 );
		$observed = array();
		$registry = $this->registry( $context );

		$registry->register_with_credential_store(
			'fixture-one',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				ProviderRegistrationContext $registration_context
			) use ( &$observed ): ExternalFixtureProvider {
				unset( $delivery_evidence );
				$observed[] = $registration_context;

				return new ExternalFixtureProvider( 'fixture-one', $credentials );
			}
		);
		$registry->register_with_credential_store(
			'fixture-two',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				ProviderRegistrationContext $registration_context
			) use ( &$observed ): ExternalFixtureProvider {
				unset( $delivery_evidence );
				$observed[] = $registration_context;

				return new ExternalFixtureProvider( 'fixture-two', $credentials );
			}
		);

		self::assertCount( 2, $observed );
		self::assertSame( $context, $observed[0] );
		self::assertSame( $context, $observed[1] );
	}

	public function test_api13_rejects_two_argument_factories_before_invocation(): void {
		$registry = $this->registry( new ProviderRegistrationContext( static fn (): int => 52_428_800 ) );

		$this->expectException( InvalidProviderPolicy::class );
		$this->expectExceptionMessage( 'The provider factory does not implement the Provider API 16 registration signature.' );

		$registry->register_with_credential_store(
			'bb',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence
			): ExternalFixtureProvider {
				unset( $delivery_evidence );

				return new ExternalFixtureProvider( 'bb', $credentials );
			}
		);
	}

	public function test_api13_rejects_variadic_third_parameter(): void {
		$registry = $this->registry( new ProviderRegistrationContext( static fn (): int => 52_428_800 ) );

		$this->expectException( InvalidProviderPolicy::class );
		$this->expectExceptionMessage( 'The provider factory does not implement the Provider API 16 registration signature.' );

		$registry->register_with_credential_store(
			'variadic',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				mixed ...$additional
			): ExternalFixtureProvider {
				unset( $delivery_evidence, $additional );

				return new ExternalFixtureProvider( 'variadic', $credentials );
			}
		);
	}

	public function test_api13_rejects_by_reference_context_parameter(): void {
		$registry = $this->registry( new ProviderRegistrationContext( static fn (): int => 52_428_800 ) );

		$this->expectException( InvalidProviderPolicy::class );
		$this->expectExceptionMessage( 'The provider factory does not implement the Provider API 16 registration signature.' );

		$registry->register_with_credential_store(
			'by-reference',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				ProviderRegistrationContext &$registration_context
			): ExternalFixtureProvider {
				unset( $delivery_evidence, $registration_context );

				return new ExternalFixtureProvider( 'by-reference', $credentials );
			}
		);
	}



	public function test_api13_rejects_nullable_registration_context(): void {
		$registry = $this->registry( new ProviderRegistrationContext( static fn (): int => 52_428_800 ) );

		$this->expectException( InvalidProviderPolicy::class );
		$this->expectExceptionMessage( 'The provider factory does not implement the Provider API 16 registration signature.' );

		$registry->register_with_credential_store(
			'nullable-context',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				?ProviderRegistrationContext $registration_context
			): ExternalFixtureProvider {
				unset( $delivery_evidence, $registration_context );

				return new ExternalFixtureProvider( 'nullable-context', $credentials );
			}
		);
	}

	public function test_api13_rejects_incorrect_first_parameter_type(): void {
		$registry = $this->registry( new ProviderRegistrationContext( static fn (): int => 52_428_800 ) );

		$this->expectException( InvalidProviderPolicy::class );

		$registry->register_with_credential_store(
			'wrong-credentials',
			static function (
				object $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				ProviderRegistrationContext $registration_context
			): ExternalFixtureProvider {
				unset( $delivery_evidence, $registration_context );
				assert( $credentials instanceof ProviderCredentialStore );

				return new ExternalFixtureProvider( 'wrong-credentials', $credentials );
			}
		);
	}

	public function test_api13_rejects_incorrect_second_parameter_type(): void {
		$registry = $this->registry( new ProviderRegistrationContext( static fn (): int => 52_428_800 ) );

		$this->expectException( InvalidProviderPolicy::class );

		$registry->register_with_credential_store(
			'wrong-evidence',
			static function (
				ProviderCredentialStore $credentials,
				object $delivery_evidence,
				ProviderRegistrationContext $registration_context
			): ExternalFixtureProvider {
				unset( $delivery_evidence, $registration_context );

				return new ExternalFixtureProvider( 'wrong-evidence', $credentials );
			}
		);
	}

	public function test_api13_rejects_additional_factory_parameters(): void {
		$registry = $this->registry( new ProviderRegistrationContext( static fn (): int => 52_428_800 ) );

		$this->expectException( InvalidProviderPolicy::class );

		$registry->register_with_credential_store(
			'extra-argument',
			static function (
				ProviderCredentialStore $credentials,
				AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				ProviderRegistrationContext $registration_context,
				?string $extra = null
			): ExternalFixtureProvider {
				unset( $delivery_evidence, $registration_context, $extra );

				return new ExternalFixtureProvider( 'extra-argument', $credentials );
			}
		);
	}

	private function registry( ProviderRegistrationContext $context ): ProviderRegistry {
		$credentials       = new class() implements ProviderCredentialStore {
			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): ?array {
				unset( $id );

				return null;
			}

		};
		$delivery_evidence = new class() implements AuthenticatedWebhookDeliveryEvidenceReader {
			public function latest_authenticated_delivery(): ?AuthenticatedWebhookDeliveryEvidence {
				return null;
			}

			public function has_webhook_profile(): bool {
				return false;
			}
		};

		return new ProviderRegistry(
			array(),
			new ProviderSecretPolicyCatalog(),
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Provider registration and dependency callbacks retain the production callback arguments; this fixture supplies a controlled provider or service.
			static fn ( ProviderCode $code ): ProviderCredentialStore => $credentials,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Provider registration and dependency callbacks retain the production callback arguments; this fixture supplies a controlled provider or service.
			static fn ( ProviderCode $code ): AuthenticatedWebhookDeliveryEvidenceReader => $delivery_evidence,
			$context
		);
	}
}
