<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';
require_once __DIR__ . '/AuthenticatedPreparedArchiveWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\RepositoryResolverSecretsStub;
use RuntimeException;
use stdClass;
use function RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue;
use function RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests;
use function RAN\BoosterGitHubProvider\V1\repository_resolver_http_reset;
use function RAN\RepositoryProvider\authenticated_archive_actions;
use function RAN\RepositoryProvider\authenticated_archive_filters;
use function RAN\RepositoryProvider\authenticated_archive_hooks_reset;

/**
 * Verifies GitHub archive preparation, branch-head rechecking, one-shot auth, and redirect scrubbing.
 */
final class GitHubArchiveHostIntegrationTest extends TestCase {

	private const TOKEN        = 'github-resolution-token-canary';
	private const COMMIT       = '0123456789abcdef0123456789abcdef01234567';
	private const MOVED_COMMIT = '89abcdef0123456789abcdef0123456789abcdef';
	private const REPO         = 'RocketsAreNostalgic/example-plugin';
	private const REPO_API     = 'https://api.github.com/repos/RocketsAreNostalgic/example-plugin';
	private const CANARY_BODY  = '{"message":"upstream-response-canary"}';

	#[Before]
	protected function set_up(): void {
		authenticated_archive_hooks_reset();
		repository_resolver_http_reset(
			$this->json_response(
				array(
					'id'             => 987654321,
					'full_name'      => 'RocketsAreNostalgic/ran-booster',
					'private'        => false,
					'default_branch' => 'main',
				)
			)
		);
	}

	#[After]
	protected function tear_down(): void {
		authenticated_archive_hooks_reset();
	}

	public function test_webhook_commit_checks_current_public_branch_before_preparing_immutable_archive(): void {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->branch_response( 'release/candidate', strtoupper( self::COMMIT ) ),
			)
		);
		$secrets  = new RepositoryResolverSecretsStub();
		$archive  = $this->provider( $secrets )->prepare_archive(
			$this->archive_request( self::COMMIT, false, null, 'release/candidate' )
		);
		$requests = repository_resolver_http_requests();

		self::assertSame( self::REPO_API . '/branches/release%2Fcandidate', $requests[1]['url'] );
		self::assertArrayNotHasKey( 'Authorization', $requests[0]['arguments']['headers'] );
		self::assertArrayNotHasKey( 'Authorization', $requests[1]['arguments']['headers'] );
		self::assertSame( self::REPO_API . '/zipball/' . self::COMMIT, $archive->get_url() );
		self::assertSame( array(), $secrets->lookups );
		self::assertCount( 1, authenticated_archive_filters( 'http_request_args' ) );
		self::assertCount( 1, authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK ) );
		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_private_webhook_head_resolution_uses_selected_credential_before_archive_authentication(): void {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response( true ),
				$this->branch_response( 'main', self::COMMIT ),
			)
		);
		$secrets  = $this->private_secrets();
		$archive  = $this->provider( $secrets )->prepare_archive(
			$this->archive_request( self::COMMIT, true, 'private-profile', 'main' )
		);
		$requests = repository_resolver_http_requests();

		self::assertSame( 'Bearer ' . self::TOKEN, $requests[0]['arguments']['headers']['Authorization'] );
		self::assertSame( 'Bearer ' . self::TOKEN, $requests[1]['arguments']['headers']['Authorization'] );
		self::assertSame( array( 'private-profile', 'private-profile', 'private-profile' ), $secrets->lookups );
		self::assertCount( 2, authenticated_archive_filters( 'http_request_args' ) );
		self::assertCount( 1, authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK ) );

		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_stale_webhook_commit_fails_before_archive_authentication_is_registered(): void {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response( true ),
				$this->branch_response( 'main', self::COMMIT ),
			)
		);
		$provider = $this->provider( $this->private_secrets() );

		try {
			$provider->prepare_archive( $this->archive_request( self::MOVED_COMMIT, true, 'private-profile', 'main' ) );
			self::fail( 'A delayed GitHub webhook commit must not replace the current branch head.' );
		} catch ( StaleDeployment $exception ) {
			self::assertSame( 409, $exception->getCode() );
			self::assertSame( 'The deployment event is stale because the configured branch has moved.', $exception->getMessage() );
		}

		self::assertCount( 2, repository_resolver_http_requests() );
		$this->assert_no_archive_hooks();
	}

	public function test_repository_identity_mismatch_fails_before_branch_lookup_or_archive_authentication(): void {
		repository_resolver_http_queue(
			array( $this->repository_identity_response( true, 'different-repository-id' ) )
		);
		$provider = $this->provider( $this->private_secrets() );

		try {
			$provider->prepare_archive( $this->archive_request( self::COMMIT, true, 'private-profile', 'main' ) );
			self::fail( 'A repository identity mismatch must prevent deployment.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 409, $exception->getCode() );
			self::assertSame( 'repository_identity_changed', $exception->failure->reason );
			self::assertSame( 'The repository provider request failed.', $exception->getMessage() );
		}

		self::assertCount( 1, repository_resolver_http_requests() );
		$this->assert_no_archive_hooks();
	}

	#[DataProvider( 'branch_head_failure_provider' )]
	public function test_branch_head_failures_are_explicit_and_never_prepare_archive_authentication(
		mixed $response,
		int $expected_code,
		string $expected_reason,
		?int $probe_status = null
	): void {
		$responses = array( $this->repository_identity_response( true ), $response );
		$urls      = array( self::REPO_API, self::REPO_API . '/branches/main' );
		if ( null !== $probe_status ) {
			$urls[]      = self::REPO_API . '/branches?per_page=1';
			$responses[] = self::http_response(
				$probe_status,
				200 === $probe_status
					? '[{"name":"other","commit":{"sha":"' . self::COMMIT . '"}}]'
					: self::CANARY_BODY
			);
		}
		repository_resolver_http_queue( $responses );
		$provider = $this->provider( $this->private_secrets() );

		try {
			$provider->prepare_archive( $this->archive_request( self::COMMIT, true, 'private-profile', 'main' ) );
			self::fail( 'A failed GitHub branch-head lookup must prevent deployment.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( $expected_reason, $exception->failure->reason );
			self::assertSame( $expected_code, $exception->getCode() );
			self::assertSame( 'The repository provider request failed.', $exception->getMessage() );
			self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
			self::assertStringNotContainsString( 'upstream-response-canary', $exception->getMessage() );
			// A trace prints string arguments cut to 15 characters, so the prefix is what a leaked argument would show.
			$chain = '';
			for ( $link = $exception; null !== $link; $link = $link->getPrevious() ) {
				$chain .= $link->getMessage() . $link->getTraceAsString();
			}
			self::assertStringNotContainsString( substr( self::TOKEN, 0, 12 ), $chain );
			self::assertStringNotContainsString( 'upstream-resp', $chain );
		}

		$requests = repository_resolver_http_requests();
		self::assertSame( $urls, array_column( $requests, 'url' ) );
		if ( null !== $probe_status ) {
			self::assertSame( $requests[1]['arguments'], $requests[2]['arguments'] );
			self::assertSame( 'GET', $requests[2]['arguments']['method'] ?? 'GET' );
			self::assertSame( 0, $requests[2]['arguments']['redirection'] );
			self::assertSame( 65536, $requests[2]['arguments']['limit_response_size'] );
		}
		$this->assert_no_archive_hooks();
	}

	/**
	 * @return array<string, array{mixed, int, string, 3?:int}>
	 */
	public static function branch_head_failure_provider(): array {
		return array(
			'transport error'     => array( new RepositoryResolverWpError( 'http_request_failed' ), 504, 'transport_other' ),
			'blocked transport'   => array( new RepositoryResolverWpError( 'http_request_not_executed' ), 504, 'blocked_by_site' ),
			'local policy error'  => array( new RepositoryResolverWpError( 'local_policy_canary' ), 504, 'transport_other' ),
			'no transport'        => array( new RepositoryResolverWpError( 'http_failure' ), 504, 'transport_other' ),
			'rate limit'          => array( self::http_response( 429, self::CANARY_BODY, array( 'Retry-After' => '12' ) ), 429, 'rate_limited' ),
			'bad gateway'         => array( self::http_response( 502 ), 502, 'http_5xx' ),
			'temporary service'   => array( self::http_response( 503, self::CANARY_BODY, array( 'Retry-After' => '1200' ) ), 503, 'http_5xx' ),
			'gateway timeout'     => array( self::http_response( 504 ), 504, 'http_5xx' ),
			'not implemented'     => array( self::http_response( 501 ), 501, 'http_5xx' ),
			'http unsupported'    => array( self::http_response( 505 ), 505, 'http_5xx' ),
			'missing branch'      => array( self::http_response( 404 ), 404, 'ref_not_found', 200 ),
			'unconfirmed access'  => array( self::http_response( 404, null ), 404, 'repository_not_found_or_no_access', 403 ),
			'rejected credential' => array( self::http_response( 401, null ), 401, 'credential_rejected' ),
			'denied access'       => array( self::http_response( 403, null ), 403, 'permission_denied' ),
			'refused redirect'    => array( self::http_response( 301, null ), 504, 'redirect_blocked' ),
			'provider failure'    => array( self::http_response( 500 ), 500, 'http_5xx' ),
			'malformed success'   => array( self::http_response( 200, '{"name":"main"}' ), 502, 'response_invalid' ),
		);
	}

	public function test_manual_branch_resolves_once_to_an_immutable_git_hub_commit(): void {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				self::http_response( 200, strtoupper( self::COMMIT ) ),
			)
		);
		$archive  = $this->provider( new RepositoryResolverSecretsStub() )
			->prepare_archive( $this->archive_request( 'release', false ) );
		$requests = repository_resolver_http_requests();

		self::assertCount( 2, $requests );
		self::assertSame( self::REPO_API . '/zipball/' . self::COMMIT, $archive->get_url() );
		self::assertSame( self::COMMIT, $archive->get_resolved_ref() );
		self::assertSame( 'application/vnd.github.sha', $requests[1]['arguments']['headers']['Accept'] );
		self::assertSame( 128, $requests[1]['arguments']['limit_response_size'] );
		$archive->verify_current_head();
		self::assertCount( 2, repository_resolver_http_requests() );
		self::assertCount( 1, authenticated_archive_filters( 'http_request_args' ) );
		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_manual_ref_rejects_an_oversized_sha_only_response_at_the_bounded_http_layer(): void {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				self::http_response( 200, str_repeat( 'a', 200 ) ),
			)
		);

		try {
			$this->provider( new RepositoryResolverSecretsStub() )
				->prepare_archive( $this->archive_request( 'release', false ) );
			self::fail( 'An oversized SHA-only response must not be accepted as an immutable ref.' );
		} catch ( ProviderRequestFailed $exception ) {
			self::assertSame( 502, $exception->getCode() );
			self::assertSame( 'response_invalid', $exception->failure->reason );
			self::assertSame( 'The repository provider request failed.', $exception->getMessage() );
		}

		$requests = repository_resolver_http_requests();
		self::assertSame( 128, $requests[1]['arguments']['limit_response_size'] );
	}

	public function test_automatic_archive_rechecks_the_branch_immediately_before_mutation(): void {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response(),
				$this->branch_response( 'main', self::COMMIT ),
				$this->repository_identity_response(),
				$this->branch_response( 'main', self::MOVED_COMMIT ),
			)
		);
		$archive = $this->provider( new RepositoryResolverSecretsStub() )
			->prepare_archive( $this->archive_request( self::COMMIT, false, null, 'main' ) );

		try {
			$archive->verify_current_head();
			self::fail( 'The second GitHub head check must reject a branch that moved before mutation.' );
		} catch ( StaleDeployment $exception ) {
			self::assertSame( 409, $exception->getCode() );
		}

		self::assertCount( 4, repository_resolver_http_requests() );
	}

	public function test_manual_tag_and_commit_also_resolve_to_immutable_git_hub_commits(): void {
		foreach ( array( 'v1.2.3', strtoupper( self::COMMIT ) ) as $ref ) {
			repository_resolver_http_queue(
				array(
					$this->repository_identity_response(),
					self::http_response( 200, strtoupper( self::COMMIT ) ),
				)
			);
			$archive = $this->provider( new RepositoryResolverSecretsStub() )
				->prepare_archive( $this->archive_request( $ref, false ) );

			self::assertSame( self::COMMIT, $archive->get_resolved_ref(), $ref );
			self::assertStringEndsWith( '/zipball/' . self::COMMIT, $archive->get_url(), $ref );
			self::assertCount( 2, repository_resolver_http_requests(), $ref );
			$archive->cleanup();
		}
	}

	public function test_expected_branch_rejects_non_commit_ref_before_http_or_archive_authentication(): void {
		$secrets  = $this->private_secrets();
		$provider = $this->provider( $secrets );

		try {
			$provider->prepare_archive( $this->archive_request( 'main', true, 'private-profile', 'main' ) );
			self::fail( 'An expected branch must be paired with an immutable commit.' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 400, $exception->getCode() );
		}

		self::assertSame( array(), repository_resolver_http_requests() );
		self::assertSame( array(), $secrets->lookups );
		$this->assert_no_archive_hooks();
	}

	public function test_private_archive_authentication_is_one_shot_and_bound_to_the_exact_immutable_archive(): void {
		$secrets  = $this->private_secrets();
		$archive  = $this->private_immutable_archive( $secrets );
		$callback = authenticated_archive_filters( 'http_request_args' )[1]['callback'];
		$url      = $archive->get_url();
		$ref      = $archive->get_resolved_ref();
		$hostile  = array(
			'https://example.test/archive.zip',
			'https://api.github.com.evil.test/repos/' . self::REPO . '/zipball/' . $ref,
			'https://api.github.com/repos/RocketsAreNostalgic/other-plugin/zipball/' . $ref,
			self::REPO_API . '/zipball/' . self::MOVED_COMMIT,
			'http://api.github.com/repos/' . self::REPO . '/zipball/' . $ref,
			$url . '?download=1',
			$url . '#fragment',
		);

		foreach ( $hostile as $candidate ) {
			$arguments = $callback( array( 'headers' => array( 'Existing' => 'value' ) ), $candidate );

			self::assertSame( array( 'Existing' => 'value' ), $arguments['headers'], $candidate );
			self::assertCount( 2, authenticated_archive_filters( 'http_request_args' ), $candidate );
		}

		$arguments = $callback( array( 'headers' => array( 'Existing' => 'value' ) ), $url );

		self::assertSame( 'value', $arguments['headers']['Existing'] );
		self::assertSame( 'Bearer ' . self::TOKEN, $arguments['headers']['Authorization'] );
		self::assertCount( 1, authenticated_archive_filters( 'http_request_args' ) );
		self::assertCount( 1, authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK ) );
		self::assertSame(
			array( 'private-profile', 'private-profile', 'private-profile', 'private-profile' ),
			$secrets->lookups
		);

		try {
			$callback( array( 'headers' => array() ), $url );
			self::fail( 'Consumed GitHub archive authentication must not be inherited by a later request.' );
		} catch ( RuntimeException $exception ) {
			self::assertStringNotContainsString( self::TOKEN, $exception->getMessage() );
		}

		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_redirect_scrubber_only_removes_auth_inherited_from_the_exact_git_hub_archive_origin(): void {
		$archive           = $this->private_immutable_archive( $this->private_secrets() );
		$request_callback  = authenticated_archive_filters( 'http_request_args' )[1]['callback'];
		$redirect_callback = authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK )[0]['callback'];
		$url               = $archive->get_url();
		$arguments         = $request_callback( array( 'headers' => array() ), $url );
		$location          = 'https://codeload.github.com/' . self::REPO . '/legacy.zip/tokenless';
		$unrelated_headers = $arguments['headers'];
		$archive_headers   = array(
			'authorization' => $arguments['headers']['Authorization'],
			'Existing'      => 'value',
		);

		call_user_func_array(
			$redirect_callback,
			array( &$location, &$unrelated_headers, null, array(), (object) array( 'url' => 'https://example.test/' ) )
		);
		self::assertArrayHasKey( 'Authorization', $unrelated_headers );

		call_user_func_array(
			$redirect_callback,
			array( &$location, &$archive_headers, null, array( 'hooks' => new stdClass() ), (object) array( 'url' => $url ) )
		);
		self::assertArrayNotHasKey( 'authorization', $archive_headers );
		self::assertSame( 'value', $archive_headers['Existing'] );
		self::assertStringNotContainsString( self::TOKEN, $location );

		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	public function test_cleanup_is_idempotent_and_automatic_head_verification_survives_archive_authentication_cleanup(): void {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response( true ),
				$this->branch_response( 'main', self::COMMIT ),
				$this->repository_identity_response( true ),
				$this->branch_response( 'main', self::COMMIT ),
			)
		);
		$archive = $this->provider( $this->private_secrets() )
			->prepare_archive( $this->archive_request( self::COMMIT, true, 'private-profile', 'main' ) );

		authenticated_archive_filters( 'http_request_args' )[1]['callback'](
			array( 'headers' => array() ),
			$archive->get_url()
		);
		$archive->verify_current_head();
		self::assertCount( 4, repository_resolver_http_requests() );

		$archive->cleanup();
		$archive->cleanup();
		$this->assert_no_archive_hooks();
	}

	private function private_immutable_archive( RepositoryResolverSecretsStub $secrets ): AuthenticatedPreparedArchive {
		repository_resolver_http_queue(
			array(
				$this->repository_identity_response( true ),
				self::http_response( 200, self::COMMIT ),
			)
		);
		$archive = $this->provider( $secrets )
			->prepare_archive( $this->archive_request( 'release', true, 'private-profile' ) );

		self::assertInstanceOf( AuthenticatedPreparedArchive::class, $archive );

		return $archive;
	}

	private function private_secrets(): RepositoryResolverSecretsStub {
		return new RepositoryResolverSecretsStub( array( 'private-profile' => self::TOKEN ) );
	}

	private function provider( RepositoryResolverSecretsStub $secrets ): GitHubProvider {
		$provider = GitHubProvider::create(
			$secrets,
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}

	private function archive_request(
		string $ref,
		bool $is_private,
		?string $credential_id = null,
		?string $expected_branch = null
	): ArchiveRequest {
		return new ArchiveRequest(
			new RepositoryReference( self::REPO, '987654321', $is_private, $credential_id ),
			$ref,
			$expected_branch
		);
	}

	private function assert_no_archive_hooks(): void {
		self::assertSame( array(), authenticated_archive_filters( 'http_request_args' ) );
		self::assertSame( array(), authenticated_archive_actions( AuthenticatedPreparedArchive::REDIRECT_HOOK ) );
	}

	/** @return array{response: array{code: int}, body: string} */
	private function repository_identity_response( bool $is_private = false, string $id = '987654321' ): array {
		return $this->json_response(
			array(
				'id'             => $id,
				'full_name'      => self::REPO,
				'private'        => $is_private,
				'default_branch' => 'main',
			)
		);
	}

	/** @return array{response: array{code: int}, body: string} */
	private function branch_response( string $name, string $sha ): array {
		return $this->json_response(
			array(
				'name'   => $name,
				'commit' => array( 'sha' => $sha ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{response: array{code: int}, body: string}
	 */
	private function json_response( array $body ): array {
		return array(
			'response' => array( 'code' => 200 ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress is not loaded in unit tests.
			'body'     => json_encode( $body, JSON_THROW_ON_ERROR ),
		);
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, mixed>
	 */
	private static function http_response( int $code, ?string $body = self::CANARY_BODY, array $headers = array() ): array {
		$response = array( 'response' => array( 'code' => $code ) );
		if ( array() !== $headers ) {
			$response['headers'] = $headers;
		}
		if ( null !== $body ) {
			$response['body'] = $body;
		}

		return $response;
	}
}
