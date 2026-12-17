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
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RuntimeException;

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
			array(
				'label'         => '  CI Token  ',
				'kind'          => 'workspace',
				'configuration' => array(
					'workspace' => '  AcmeTeam  ',
					'api_url'   => '',
				),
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
		$policy = $this->policy();

		$normalized = $policy->normalize_credential(
			array(
				'label'         => 'Token',
				'kind'          => 'personal',
				'configuration' => array( 'workspace' => '' ),
			),
			'token-value'
		);

		self::assertSame( array(), $normalized['configuration'] );
	}

	public function test_rejects_unknown_kind_and_unsupported_fields(): void {
		$policy = $this->policy();

		try {
			$policy->normalize_credential(
				array(
					'label' => 'Token',
					'kind'  => 'unknown',
				),
				'token-value'
			);
			self::fail( 'Unknown credential kind must be rejected.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringContainsString( 'not supported', $exception->getMessage() );
		}

		$this->expectException( RuntimeException::class );
		$policy->normalize_credential(
			array(
				'label'         => 'Token',
				'kind'          => 'personal',
				'configuration' => array( 'injected' => 'bad' ),
			),
			'token-value'
		);
	}

	public function test_rejects_missing_required_field_and_control_characters(): void {
		$policy = $this->policy();

		try {
			$policy->normalize_credential(
				array(
					'label'         => 'Workspace token',
					'kind'          => 'workspace',
					'configuration' => array( 'workspace' => '   ' ),
				),
				'token-value'
			);
			self::fail( 'Missing required field must throw InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $exception->reason );
		}

		try {
			$policy->normalize_credential(
				array(
					'label'         => 'Workspace token',
					'kind'          => 'workspace',
					'configuration' => array( 'workspace' => "acme\r\ninjected" ),
				),
				'token-value'
			);
			self::fail( 'Control characters in configuration must throw InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( InvalidCredentialInput::INVALID_CONFIGURATION, $exception->reason );
		}

		try {
			$policy->normalize_credential(
				array(
					'label' => 'Personal token',
					'kind'  => 'personal',
				),
				"token-with\nnewline"
			);
			self::fail( 'Control characters in secret must throw InvalidCredentialInput.' );
		} catch ( InvalidCredentialInput $exception ) {
			self::assertSame( InvalidCredentialInput::INVALID_SECRET_SHAPE, $exception->reason );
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
			constant_names: array( 'EXAMPLE_TOKEN' ),
			from_constants: static fn ( array $constants ): ?array => is_string( $constants['EXAMPLE_TOKEN'] ?? null )
				? array(
					'label'         => 'Constant',
					'kind'          => 'personal',
					'configuration' => array(),
					'secret'        => $constants['EXAMPLE_TOKEN'],
				)
				: null
		);

		self::assertSame( array( 'EXAMPLE_TOKEN' ), $policy->get_constant_names() );
		self::assertSame( 'legacy-token', $policy->credential_from_constants( array( 'EXAMPLE_TOKEN' => 'legacy-token' ) )['secret'] ?? null );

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
				new CredentialKindMetadata(
					'workspace',
					'Workspace token',
					'Token',
					fields: array(
						new CredentialFieldMetadata( 'workspace', 'Workspace', 'text', true ),
					)
				),
				new CredentialKindMetadata(
					'self-hosted',
					'Self-hosted token',
					'Token',
					fields: array(
						new CredentialFieldMetadata( 'api_url', 'API URL', 'url', true ),
					)
				),
			),
			$host_validator,
			$submission_validator,
			$constant_names,
			$from_constants
		);
	}
}
