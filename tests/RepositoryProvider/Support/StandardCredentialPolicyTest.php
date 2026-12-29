<?php
/**
 * Unit tests for StandardCredentialPolicy metadata-driven validation and host closures.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

#[CoversClass( StandardCredentialPolicy::class )]
final class StandardCredentialPolicyTest extends TestCase {

	public function test_normalizes_valid_credentials_from_metadata_and_host_validator(): void {
		$policy = $this->policy(
			host_validator: static function ( string $kind, array $configuration ): array {
				if ( 'workspace' === $kind ) {
					$configuration['workspace'] = strtolower( $configuration['workspace'] );
				}
				return $configuration;
			}
		);

		$normalized = $policy->normalize_credential(
			self::credential_metadata(
				'workspace',
				array(
					'workspace' => '  AcmeTeam  ',
					'api_url'   => '',
				),
				'  CI Token  '
			),
			'  secret-value-123  '
		);

		self::assertSame( 'example', $policy->get_provider()->value );
		self::assertSame(
			array(
				'label'         => 'CI Token',
				'kind'          => 'workspace',
				'configuration' => array( 'workspace' => 'acmeteam' ),
				'secret'        => 'secret-value-123',
			),
			$normalized
		);
	}

	public function test_accepts_sibling_kind_empty_field_and_omits_it_from_selected_kind_record(): void {
		$normalized = $this->policy()->normalize_credential(
			self::credential_metadata( 'personal', array( 'workspace' => '' ) ),
			'token-value'
		);

		self::assertSame( array(), $normalized['configuration'] );
	}

	public function test_rejects_unknown_kind_and_unsupported_fields(): void {
		$policy    = $this->policy();
		$exception = self::capture_runtime_exception(
			static fn () => $policy->normalize_credential( self::credential_metadata( 'unknown' ), 'token-value' ),
			'Unknown credential kind must be rejected.'
		);
		self::assertStringContainsString( 'not supported', $exception->getMessage() );

		$this->expectException( RuntimeException::class );
		$policy->normalize_credential( self::credential_metadata( 'personal', array( 'injected' => 'bad' ) ), 'token-value' );
	}

	public function test_rejects_missing_required_field_and_control_characters(): void {
		$policy = $this->policy();
		$cases  = array(
			array( self::credential_metadata( 'workspace', array( 'workspace' => '   ' ), 'Workspace token' ), 'token-value', InvalidCredentialInput::INVALID_CONFIGURATION, 'Missing required field must throw InvalidCredentialInput.' ),
			array( self::credential_metadata( 'workspace', array( 'workspace' => "acme\r\ninjected" ), 'Workspace token' ), 'token-value', InvalidCredentialInput::INVALID_CONFIGURATION, 'Control characters in configuration must throw InvalidCredentialInput.' ),
			array( self::credential_metadata( 'personal', array(), 'Personal token' ), "token-with\nnewline", InvalidCredentialInput::INVALID_SECRET_SHAPE, 'Control characters in secret must throw InvalidCredentialInput.' ),
		);
		foreach ( $cases as list( $metadata, $secret, $expected_reason, $fail_message ) ) {
			$exception = self::capture_invalid_input(
				static fn () => $policy->normalize_credential( $metadata, $secret ),
				$fail_message
			);
			self::assertSame( $expected_reason, $exception->reason );
		}
	}

	public function test_invokes_optional_submission_validator_and_constant_resolver(): void {
		$policy = $this->policy(
			submission_validator: static function ( array $metadata, string $secret ): void {
				if ( 'personal' === ( $metadata['kind'] ?? '' ) && ! str_starts_with( $secret, 'pat_' ) ) {
					throw new InvalidCredentialInput(
						InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
						'Select the matching personal access token type.'
					);
				}
			},
			constant_names: array( 'RAN_BOOSTER_EXAMPLE_TOKEN' ),
			from_constants: static fn ( array $constants ): ?array => is_string( $constants['RAN_BOOSTER_EXAMPLE_TOKEN'] ?? null )
				? array(
					'label'         => 'Constant',
					'kind'          => 'personal',
					'configuration' => array(),
					'secret'        => $constants['RAN_BOOSTER_EXAMPLE_TOKEN'],
				)
				: null
		);

		self::assertSame( array( 'RAN_BOOSTER_EXAMPLE_TOKEN' ), $policy->get_constant_names() );
		self::assertSame( 'legacy-token', $policy->credential_from_constants( array( 'RAN_BOOSTER_EXAMPLE_TOKEN' => 'legacy-token' ) )['secret'] ?? null );

		$policy->validate_submitted_credential( array( 'kind' => 'personal' ), 'pat_valid' );

		$this->expectException( InvalidCredentialInput::class );
		$policy->validate_submitted_credential( array( 'kind' => 'personal' ), 'wrong_prefix' );
	}

	public function test_rejects_empty_or_duplicate_kinds_at_construction(): void {
		$empty_rejected = false;
		try {
			new StandardCredentialPolicy( ProviderCode::parse( 'example' ), array() );
		} catch ( InvalidArgumentException ) {
			$empty_rejected = true;
		}
		self::assertTrue( $empty_rejected );

		$kind = new CredentialKindMetadata( 'personal', 'Personal token', 'Token' );
		$this->expectException( InvalidArgumentException::class );
		new StandardCredentialPolicy( ProviderCode::parse( 'example' ), array( $kind, $kind ) );
	}

	public function test_validates_https_subpath_url_fields_revalidates_host_validator_and_enforces_constant_names(): void {
		$policy      = $this->policy();
		$valid_cases = array(
			array( 'Self-hosted', 'https://GitLab.Example.Test:443/gitlab/', 'https://gitlab.example.test/gitlab' ),
			array( 'Self-hosted root', 'https://Git.Example.Test:8443/', 'https://git.example.test:8443' ),
		);
		foreach ( $valid_cases as list( $label, $raw_url, $expected_url ) ) {
			$normalized = $policy->normalize_credential( self::credential_metadata( 'self-hosted', array( 'api_url' => $raw_url ), $label ), 'token-value' );
			self::assertSame( $expected_url, $normalized['configuration']['api_url'] );
		}

		foreach ( array(
			'http://gitlab.example.test/gitlab',
			'https://user:pass@gitlab.example.test',
			'https://gitlab.example.test/gitlab?x=1',
			'https://gitlab.example.test/gitlab#frag',
			'https://gitlab.example.test/gitlab/../other',
			'https://gitlab.example.test/gitlab/%2e%2e/other',
			'https://gitlab.example.test/gitlab//sub',
		) as $bad_url ) {
			$exception = self::capture_invalid_input(
				static fn () => $policy->normalize_credential( self::credential_metadata( 'self-hosted', array( 'api_url' => $bad_url ), 'Bad URL' ), 'token-value' ),
				'Invalid HTTPS base URL must be rejected: ' . $bad_url
			);
			self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $exception->reason );
		}

		// Host validator returning undeclared key or non-string value fails closed.
		$bad_validator = $this->policy( host_validator: static fn (): array => array( 'injected_key' => 'evil' ) );
		$exception     = self::capture_runtime_exception(
			static fn () => $bad_validator->normalize_credential( self::credential_metadata( 'workspace', array( 'workspace' => 'acme' ), 'Bad validator' ), 'token-value' ),
			'Host validator returning undeclared keys must throw RuntimeException.'
		);
		self::assertStringContainsString( 'invalid configuration', $exception->getMessage() );

		// Invalid constant name rejected at construction.
		$this->expectException( InvalidArgumentException::class );
		$this->policy( constant_names: array( 'INVALID_CONST' ) );
	}

	public function test_marks_metadata_sensitive_and_redacts_configuration_in_exception_traces(): void {
		foreach ( array( ProviderCredentialPolicy::class, StandardCredentialPolicy::class ) as $type ) {
			foreach ( array( 'normalize_credential', 'validate_submitted_credential' ) as $method_name ) {
				$metadata_param = ( new ReflectionMethod( $type, $method_name ) )->getParameters()[0];
				self::assertSame( 'metadata', $metadata_param->getName() );
				self::assertNotSame( array(), $metadata_param->getAttributes( SensitiveParameter::class ), $type . '::' . $method_name . '($metadata) must carry #[\\SensitiveParameter].' );
			}
		}

		$email_canary  = 'sensitive-account-canary@example.invalid';
		$secret_canary = 'sensitive-token-canary-9876543210';
		$policy        = $this->policy(
			submission_validator: static function ( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
				unset( $metadata, $secret );
				throw new InvalidCredentialInput( InvalidCredentialInput::INVALID_CONFIGURATION, 'Submission rejected.' );
			}
		);

		$cases = array(
			array(
				'normalize_credential',
				static fn () => $policy->normalize_credential(
					array(
						'label'         => 'Account token',
						'kind'          => 'workspace',
						'configuration' => array(
							'workspace' => $email_canary,
							'injected'  => 'force-throw',
						),
					),
					$secret_canary
				),
			),
			array(
				'validate_submitted_credential',
				static fn () => $policy->validate_submitted_credential(
					array(
						'label'         => 'Account token',
						'kind'          => 'workspace',
						'configuration' => array( 'workspace' => $email_canary ),
					),
					$secret_canary
				),
			),
		);

		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Temporarily enable exception frame arguments to prove #[\\SensitiveParameter] redaction at runtime.
		$previous_ignore_args = ini_set( 'zend.exception_ignore_args', '0' );
		try {
			foreach ( $cases as list( $method_name, $invoke ) ) {
				try {
					$invoke();
					self::fail( 'Expected ' . $method_name . '() to throw for trace inspection.' );
				} catch ( Throwable $failure ) {
					$frame = null;
					foreach ( $failure->getTrace() as $candidate ) {
						if ( StandardCredentialPolicy::class === ( $candidate['class'] ?? null ) && ( $candidate['function'] ?? null ) === $method_name ) {
							$frame = $candidate;
							break;
						}
					}
					self::assertIsArray( $frame, 'Expected trace frame for StandardCredentialPolicy::' . $method_name );
					self::assertInstanceOf( SensitiveParameterValue::class, $frame['args'][0] ?? null );
					self::assertInstanceOf( SensitiveParameterValue::class, $frame['args'][1] ?? null );
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect trace bytes in test to prove metadata/secret redaction.
					$serialized = var_export( $failure->getTrace(), true ) . "\n" . $failure->getMessage();
					self::assertStringNotContainsString( $email_canary, $serialized );
					self::assertStringNotContainsString( $secret_canary, $serialized );
				}
			}
		} finally {
			if ( false !== $previous_ignore_args ) {
				// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the process zend.exception_ignore_args setting immediately after trace inspection.
				ini_set( 'zend.exception_ignore_args', $previous_ignore_args );
			}
		}
	}

	/**
	 * @param array<string, mixed> $configuration
	 * @return array<string, mixed>
	 */
	private static function credential_metadata( string $kind, array $configuration = array(), string $label = 'Token' ): array {
		$metadata = array(
			'label' => $label,
			'kind'  => $kind,
		);
		if ( array() !== $configuration ) {
			$metadata['configuration'] = $configuration;
		}
		return $metadata;
	}

	/**
	 * @param callable(): mixed $action
	 */
	private static function capture_invalid_input( callable $action, string $fail_message ): InvalidCredentialInput {
		try {
			$action();
		} catch ( InvalidCredentialInput $exception ) {
			return $exception;
		}
		self::fail( $fail_message );
	}

	/**
	 * @param callable(): mixed $action
	 */
	private static function capture_runtime_exception( callable $action, string $fail_message ): RuntimeException {
		try {
			$action();
		} catch ( RuntimeException $exception ) {
			return $exception;
		}
		self::fail( $fail_message );
	}

	/**
	 * @param list<string> $constant_names
	 */
	private function policy(
		?callable $host_validator = null,
		?callable $submission_validator = null,
		array $constant_names = array(),
		?callable $from_constants = null
	): StandardCredentialPolicy {
		return new StandardCredentialPolicy(
			ProviderCode::parse( 'example' ),
			array(
				new CredentialKindMetadata( 'personal', 'Personal token', 'Token' ),
				new CredentialKindMetadata( 'workspace', 'Workspace token', 'Token', fields: array( new CredentialFieldMetadata( 'workspace', 'Workspace', 'text', true ) ) ),
				new CredentialKindMetadata( 'self-hosted', 'Self-hosted token', 'Token', fields: array( new CredentialFieldMetadata( 'api_url', 'API URL', 'url', true ) ) ),
			),
			$host_validator,
			$submission_validator,
			$constant_names,
			$from_constants
		);
	}
}
