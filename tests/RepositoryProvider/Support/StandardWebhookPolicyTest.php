<?php
/**
 * Unit tests for StandardWebhookPolicy normalization, authorization, and settings URLs.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\Support\StandardWebhookPolicy;
use RuntimeException;

#[CoversClass( StandardWebhookPolicy::class )]
final class StandardWebhookPolicyTest extends TestCase {

	private const VALID_SECRET = '0123456789abcdef0123456789abcdef';

	public function test_normalizes_owner_and_repository_webhooks_and_authorizes_deliveries(): void {
		$policy = $this->policy();

		self::assertSame( 'example', $policy->get_provider()->value );
		self::assertSame( array( 'x-example-event', 'x-example-signature' ), $policy->get_retained_headers() );
		self::assertSame( 'x-example-signature', $policy->get_signature_header() );

		$owner_record = $policy->normalize_webhook(
			array(
				'label'        => 'Org webhook',
				'scope'        => 'owner',
				'target'       => ' /AcmeOrg/ ',
				'authority_id' => 'ignored-for-owner',
			),
			self::VALID_SECRET
		);
		self::assertSame( '', $owner_record['authority_id'] );
		self::assertSame( 'AcmeOrg', $owner_record['target'] );

		$repo_record = $policy->normalize_webhook(
			array(
				'label'        => 'Repo webhook',
				'scope'        => 'repository',
				'target'       => '/AcmeOrg/plugin-a/',
				'authority_id' => 'repo-123',
			),
			self::VALID_SECRET
		);
		self::assertSame( 'repo-123', $repo_record['authority_id'] );

		$owner_verification = new SignedWebhookVerification(
			ProviderCode::parse( 'example' ),
			array(
				array(
					'id'           => 'wh-1',
					'scope'        => 'owner',
					'target'       => 'acmeorg',
					'authority_id' => '',
				),
			)
		);
		self::assertTrue( $policy->authorize_webhook( $owner_verification, 'repo-123', 'AcmeOrg/plugin-a' ) );
		self::assertFalse( $policy->authorize_webhook( $owner_verification, 'repo-123', 'OtherOrg/plugin-a' ) );

		$repo_verification = new SignedWebhookVerification(
			ProviderCode::parse( 'example' ),
			array(
				array(
					'id'           => 'wh-2',
					'scope'        => 'repository',
					'target'       => 'AcmeOrg/plugin-a',
					'authority_id' => 'repo-123',
				),
			)
		);
		self::assertTrue( $policy->authorize_webhook( $repo_verification, 'repo-123', 'AcmeOrg/plugin-a' ) );
		self::assertFalse( $policy->authorize_webhook( $repo_verification, 'repo-999', 'AcmeOrg/plugin-a' ) );

		$wrong_provider = new SignedWebhookVerification(
			ProviderCode::parse( 'other' ),
			$repo_verification->get_profiles()
		);
		self::assertFalse( $policy->authorize_webhook( $wrong_provider, 'repo-123', 'AcmeOrg/plugin-a' ) );
	}

	public function test_repository_only_policy_rejects_owner_scope_and_omits_settings_url_when_unset(): void {
		$policy = new StandardWebhookPolicy(
			ProviderCode::parse( 'repo-only' ),
			array( 'x-sig' ),
			'x-sig',
			static fn ( string $repo ): bool => 1 === preg_match( '/\A[a-z0-9-]+\/[a-z0-9-]+\z/i', $repo )
		);

		self::assertNull( $policy->repository_webhook_settings_url( 'acme/plugin' ) );

		$this->expectException( RuntimeException::class );
		$policy->normalize_webhook(
			array(
				'label'  => 'Owner hook',
				'scope'  => 'owner',
				'target' => 'acme',
			),
			self::VALID_SECRET
		);
	}

	public function test_rejects_invalid_secret_target_and_missing_repository_authority_id(): void {
		$policy = $this->policy();

		try {
			$policy->normalize_webhook(
				array(
					'label'  => 'Too short',
					'scope'  => 'owner',
					'target' => 'acme',
				),
				'short-secret'
			);
			self::fail( 'Short webhook secret must throw InvalidWebhookInput::INVALID_SECRET.' );
		} catch ( InvalidWebhookInput $exception ) {
			self::assertSame( InvalidWebhookInput::INVALID_SECRET, $exception->reason );
		}

		try {
			$policy->normalize_webhook(
				array(
					'label'  => 'Control char secret',
					'scope'  => 'owner',
					'target' => 'acme',
				),
				self::VALID_SECRET . "\n"
			);
			self::fail( 'Control char webhook secret must throw InvalidWebhookInput::INVALID_SECRET.' );
		} catch ( InvalidWebhookInput $exception ) {
			self::assertSame( InvalidWebhookInput::INVALID_SECRET, $exception->reason );
		}

		try {
			$policy->normalize_webhook(
				array(
					'label'        => 'Bad target',
					'scope'        => 'repository',
					'target'       => 'not-a-repo',
					'authority_id' => 'repo-1',
				),
				self::VALID_SECRET
			);
			self::fail( 'Invalid target must throw InvalidWebhookInput::INVALID_TARGET.' );
		} catch ( InvalidWebhookInput $exception ) {
			self::assertSame( InvalidWebhookInput::INVALID_TARGET, $exception->reason );
		}

		$this->expectException( RuntimeException::class );
		$policy->normalize_webhook(
			array(
				'label'        => 'Missing authority',
				'scope'        => 'repository',
				'target'       => 'acme/plugin',
				'authority_id' => '',
			),
			self::VALID_SECRET
		);
	}

	public function test_repository_target_matching_and_settings_url_closure(): void {
		$policy = $this->policy();

		self::assertTrue( $policy->repository_target_matches( '/Acme/Plugin/', 'acme/plugin' ) );
		self::assertFalse( $policy->repository_target_matches( 'acme/plugin-a', 'acme/plugin-b' ) );
		self::assertSame(
			'https://example.test/acme/plugin/settings/hooks',
			$policy->repository_webhook_settings_url( 'acme/plugin' )
		);
	}

	public function test_rejects_retained_headers_missing_signature_header(): void {
		$this->expectException( InvalidArgumentException::class );

		new StandardWebhookPolicy(
			ProviderCode::parse( 'example' ),
			array( 'x-example-event' ),
			'x-example-signature',
			static fn ( string $repo ): bool => '' !== $repo
		);
	}

	private function policy(): StandardWebhookPolicy {
		return new StandardWebhookPolicy(
			ProviderCode::parse( 'example' ),
			array( 'X-Example-Event', 'X-Example-Signature' ),
			'X-Example-Signature',
			static fn ( string $repo ): bool => 1 === preg_match( '/\A[a-z0-9-]+\/[a-z0-9-]+\z/i', $repo ),
			static fn ( string $owner ): bool => 1 === preg_match( '/\A[a-z0-9-]+\z/i', $owner ),
			static fn ( string $locator ): string => 'https://example.test/' . trim( $locator, '/' ) . '/settings/hooks'
		);
	}
}
