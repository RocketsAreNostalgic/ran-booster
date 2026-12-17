<?php
/**
 * Composable 3-mode archive preparation flow with permanent repository-ID verification.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\StaleDeployment;
use RuntimeException;
use Throwable;

/**
 * Runs historical (`selected_commit`), automatic (`expected_branch`), and manual archive preparation around host closures.
 *
 * Verifies permanent repository identity on preparation and on `verify_current_head()`, throws `StaleDeployment`
 * when the expected commit or branch head no longer matches, and wires `AuthenticatedPreparedArchive` with
 * optional `operation_allowed` guards.
 */
final readonly class ArchivePreparationFlow {

	/** @var Closure(RepositoryReference): string */
	private Closure $resolve_repository_id;

	/** @var Closure(RepositoryReference, string): string */
	private Closure $resolve_branch_head;

	/** @var Closure(RepositoryReference, string): string */
	private Closure $resolve_immutable_ref;

	/** @var Closure(RepositoryReference, string): string */
	private Closure $build_archive_url;

	/** @var (Closure(RepositoryReference): ?Closure)|null */
	private ?Closure $build_authorizer;

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/** @var list<int> */
	private array $allowed_commit_lengths;

	/**
	 * @param callable(RepositoryReference): string          $resolve_repository_id  Returns the current permanent provider repository ID.
	 * @param callable(RepositoryReference, string): string  $resolve_branch_head    Returns the current commit SHA for an expected branch.
	 * @param callable(RepositoryReference, string): string  $resolve_immutable_ref  Resolves a branch, tag, or commit to an immutable commit SHA.
	 * @param callable(RepositoryReference, string): string  $build_archive_url      Builds the HTTPS archive URL for the resolved commit SHA.
	 * @param (callable(RepositoryReference): ?Closure)|null $build_authorizer       Optional factory returning a one-request archive authorizer closure.
	 * @param (callable(): bool)|null                        $operation_allowed      Optional fresh host operation guard wired to `AuthenticatedPreparedArchive`.
	 * @param ProviderCredentialStore|null                   $credentials            Optional credential store used to pin default private credential identity on historical requests.
	 * @param list<int>                                      $allowed_commit_lengths Permitted hex commit lengths (`40` and/or `64`).
	 * @param bool                                           $supports_historical    Whether archive API v2 `selected_commit` requests are supported.
	 * @throws InvalidArgumentException When allowed commit lengths are empty or unsupported.
	 */
	public function __construct(
		callable $resolve_repository_id,
		callable $resolve_branch_head,
		callable $resolve_immutable_ref,
		callable $build_archive_url,
		?callable $build_authorizer = null,
		?callable $operation_allowed = null,
		private ?ProviderCredentialStore $credentials = null,
		array $allowed_commit_lengths = array( 40 ),
		private bool $supports_historical = true
	) {
		$validated_lengths = array();
		foreach ( $allowed_commit_lengths as $length ) {
			if ( 40 !== $length && 64 !== $length ) {
				throw new InvalidArgumentException( 'Allowed commit lengths must contain only 40 and/or 64.' );
			}
			$validated_lengths[ $length ] = true;
		}
		if ( array() === $validated_lengths ) {
			throw new InvalidArgumentException( 'Archive preparation requires at least one allowed commit length.' );
		}

		$this->resolve_repository_id  = Closure::fromCallable( $resolve_repository_id );
		$this->resolve_branch_head    = Closure::fromCallable( $resolve_branch_head );
		$this->resolve_immutable_ref  = Closure::fromCallable( $resolve_immutable_ref );
		$this->build_archive_url      = Closure::fromCallable( $build_archive_url );
		$this->build_authorizer       = null === $build_authorizer ? null : Closure::fromCallable( $build_authorizer );
		$this->operation_allowed      = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
		$this->allowed_commit_lengths = array_keys( $validated_lengths );
	}

	/**
	 * Prepare one repository-bound immutable archive and pre-install head verifier.
	 *
	 * @throws RuntimeException      When repository identity or inputs are invalid, or operation guard refuses.
	 * @throws StaleDeployment       When the expected branch head or selected commit no longer matches.
	 * @throws ProviderRequestFailed When repository identity changed or provider calls fail.
	 */
	public function prepare( ArchiveRequest $request ): PreparedArchive {
		$repository    = $request->repository;
		$repository_id = $repository->provider_repository_id;
		$selected      = $request->selected_commit;

		if ( null !== $selected && ( ! $this->supports_historical || ! $this->is_valid_commit( $selected, false ) ) ) {
			throw new RuntimeException( 'The provider does not support this selected commit identity.', 400 );
		}
		if ( null === $repository_id ) {
			throw new RuntimeException( 'The managed repository does not have a stable provider identity.', 409 );
		}

		$this->assert_operation_allowed();
		$head_verifier = null;

		if ( null !== $selected ) {
			$repository    = $this->pin_historical_credential( $repository );
			$head_verifier = fn () => $this->verify_expected_commit(
				$repository,
				$repository_id,
				$selected,
				fn (): string => ( $this->resolve_immutable_ref )( $repository, $selected ),
				'The provider did not resolve the selected commit exactly.'
			);
			$head_verifier();
			$resolved_ref  = $selected;
		} elseif ( null !== $request->expected_branch ) {
			if ( ! $this->is_valid_commit( $request->ref, true ) ) {
				throw new RuntimeException( 'The deployment event does not contain a valid commit.', 400 );
			}
			$commit          = strtolower( $request->ref );
			$expected_branch = $request->expected_branch;
			$head_verifier   = fn () => $this->verify_expected_commit(
				$repository,
				$repository_id,
				$commit,
				fn (): string => ( $this->resolve_branch_head )( $repository, $expected_branch ),
				'The deployment event is stale because the configured branch has moved.'
			);
			$head_verifier();
			$resolved_ref    = $commit;
		} else {
			$this->assert_repository_identity( $repository, $repository_id );
			$resolved_ref = $this->require_valid_commit( ( $this->resolve_immutable_ref )( $repository, $request->ref ) );
		}

		$this->assert_operation_allowed();
		$url = ( $this->build_archive_url )( $repository, $resolved_ref );
		if ( ! self::is_safe_archive_url( $url ) ) {
			throw new RuntimeException( 'The prepared archive URL is invalid.' );
		}

		$authorizer = null !== $this->build_authorizer ? ( $this->build_authorizer )( $repository ) : null;

		return new AuthenticatedPreparedArchive( $url, $resolved_ref, $authorizer, $head_verifier, $this->operation_allowed );
	}

	/** @param callable(): string $resolve_commit */
	private function verify_expected_commit( RepositoryReference $repository, string $repository_id, string $expected_commit, callable $resolve_commit, string $stale_message ): void {
		$this->assert_operation_allowed();
		$this->assert_repository_identity( $repository, $repository_id );
		if ( ! hash_equals( $expected_commit, $this->require_valid_commit( $resolve_commit() ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal stale-deployment message; never rendered directly.
			throw new StaleDeployment( $stale_message, 409 );
		}
	}

	/**
	 * @param RepositoryReference<string> $repository
	 * @return RepositoryReference<string>
	 */
	private function pin_historical_credential( RepositoryReference $repository ): RepositoryReference {
		if ( ! $repository->private || null !== $repository->credential_id || null === $this->credentials ) {
			return $repository;
		}
		$this->assert_operation_allowed();
		$credential = $this->credentials->credential_material( null );
		$this->assert_operation_allowed();
		$id = $credential['id'] ?? null;
		if ( ! is_string( $id ) || '' === trim( $id ) ) {
			throw new RuntimeException( 'The selected provider credential identity is unavailable.' );
		}

		return $repository->with_credential( $id );
	}

	private function assert_repository_identity( RepositoryReference $repository, string $expected_repository_id ): void {
		if ( ! hash_equals( $expected_repository_id, ( $this->resolve_repository_id )( $repository ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed closed ProviderFailure carrier; never rendered directly.
			throw new ProviderRequestFailed( new ProviderFailure( 'repository_identity_changed' ) );
		}
	}

	private function assert_operation_allowed(): void {
		if ( null === $this->operation_allowed ) {
			return;
		}
		try {
			$allowed = true === ( $this->operation_allowed )();
		} catch ( Throwable ) {
			$allowed = false;
		}
		if ( ! $allowed ) {
			throw new RuntimeException( 'The provider archive operation is unavailable.' );
		}
	}

	private function require_valid_commit( string $commit ): string {
		if ( ! $this->is_valid_commit( $commit, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed closed ProviderFailure carrier; never rendered directly.
			throw new ProviderRequestFailed( new ProviderFailure( 'response_invalid' ) );
		}

		return strtolower( $commit );
	}

	private function is_valid_commit( string $commit, bool $case_insensitive ): bool {
		return in_array( strlen( $commit ), $this->allowed_commit_lengths, true )
			&& 1 === preg_match( $case_insensitive ? '/\A[0-9a-f]+\z/iD' : '/\A[0-9a-f]+\z/D', $commit );
	}

	private static function is_safe_archive_url( string $url ): bool {
		if ( '' === $url || 1 === preg_match( '/[\x00-\x20\x7F\\\\]/', $url ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone Support SDK helper operates without requiring WordPress bootstrap.
		$parts = parse_url( $url );

		return is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && '' !== ( $parts['host'] ?? '' ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['fragment'] );
	}
}
