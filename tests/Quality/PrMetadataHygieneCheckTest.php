<?php
/**
 * Deterministic unit tests for the PR metadata and commit-message leak hygiene gate.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Quality;

use PHPUnit\Framework\TestCase;
use RAN\Tests\Support\TempDirectoryTrait;

/** Verifies positive leak catches, non-echoing diagnostics, >250 commit history, shallow rejection, and zero bot/template false positives. */
final class PrMetadataHygieneCheckTest extends TestCase {
	use TempDirectoryTrait;

	public function test_stock_template_release_please_and_dependabot_pass_with_zero_false_positives(): void {
		$repo                    = $this->create_repo_with_commits( array( 'ci(pr): baseline commit' ) );
		$template                = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.github/pull_request_template.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read tracked PR template for test fixture.
		$body                    = "## Why\n\nPlain scope against http://localhost:8888/home/ and cursor: pointer.\n\n```sh\ngrep -nE '/Users/|/home/|Co-Authored-By:'\n```\n\n" . str_replace( '- [ ] ', '- [x] ', $template );
		list( $code, , $stderr ) = $this->run_checker( $repo[0], $repo[1], $repo[2], 'ci(pr): check PR metadata and commits for leak patterns', $body );
		self::assertSame( 0, $code, $stderr );

		$rp_repo = $this->create_repo_with_commits( array( 'chore(main): release 1.0.0-beta.63' ) );
		$rp_body = ":robot: I have created a release *beep* *boop*\n---\n## [1.0.0-beta.63](https://github.com/RocketsAreNostalgic/ran-booster/compare/v1.0.0-beta.62...v1.0.0-beta.63)\n\n---\nThis PR was generated with [Release Please](https://github.com/googleapis/release-please). See [documentation](https://github.com/googleapis/release-please#release-please).\n";
		self::assertSame( 0, $this->run_checker( $rp_repo[0], $rp_repo[1], $rp_repo[2], 'chore(main): release 1.0.0-beta.63', $rp_body )[0] );

		$dep_repo = $this->create_repo_with_commits( array( "build(deps): bump phpstan-wordpress\n\nSigned-off-by: dependabot[bot] <support@github.com>\nCo-authored-by: dependabot[bot] <49699333+dependabot[bot]@users.noreply.github.com>" ) );
		self::assertSame( 0, $this->run_checker( $dep_repo[0], $dep_repo[1], $dep_repo[2], 'build(deps): bump phpstan-wordpress', "Bumps composer dependency.\n\nDependabot will resolve any conflicts." )[0] );
	}

	public function test_catches_paths_attribution_and_secrets_without_echoing_sensitive_values(): void {
		$secret_ghp   = sprintf( '%s%s', 'ghp_', 'CanaryTokenValue1234567890' );
		$secret_atbb  = sprintf( '%s%s', 'ATBB', 'CanaryBitbucketSecret12345' );
		$secret_atatt = sprintf( '%s%s', 'ATATT', 'CanaryAtlassianSecret1234' );
		$secret_pat   = sprintf( '%s%s', 'github_pat_', '11CANARY_Secret987654321' );
		$local_path   = '/Users/canary-dev/Local Sites/demo.local';
		$win_path     = 'C:\\Work\\canary-repo';
		$thread_uri   = 't3-thread://canary-9999';

		$repo                           = $this->create_repo_with_commits(
			array(
				"ci(pr): clean subject\n\nBody line with {$win_path}\nCo-Authored-By: Claude <noreply@anthropic.com>",
				"ci(pr): leak token in commit\n\n{$secret_atbb} and {$secret_atatt}",
			)
		);
		$body                           = "Line one clean\nSee {$local_path}\nOpen {$thread_uri}\nGenerated with Gemini and Copilot\n```sh\nexport TOKEN={$secret_ghp}\n```\nUnclosed:\n```\n/private/tmp/canary-unclosed\n";
		list( $code, $stdout, $stderr ) = $this->run_checker( $repo[0], $repo[1], $repo[2], 'ci(pr): test ' . $secret_pat, $body );

		self::assertSame( 1, $code );
		foreach ( array( 'PR title line 1 matched forbidden secret-prefix pattern.', 'PR body line 2 matched forbidden local-path pattern.', 'PR body line 3 matched forbidden local-path pattern.', 'PR body line 4 matched forbidden attribution pattern.', 'PR body line 6 matched forbidden secret-prefix pattern.', 'PR body line 10 matched forbidden local-path pattern.' ) as $expected ) {
			self::assertStringContainsString( $expected, $stderr );
		}
		self::assertMatchesRegularExpression( '/commit [0-9a-f]{12} line 3 matched forbidden local-path pattern\./', $stderr );
		self::assertMatchesRegularExpression( '/commit [0-9a-f]{12} line 4 matched forbidden attribution pattern\./', $stderr );
		self::assertMatchesRegularExpression( '/commit [0-9a-f]{12} line 3 matched forbidden secret-prefix pattern\./', $stderr );

		$output = $stdout . $stderr;
		foreach ( array( $secret_ghp, $secret_atbb, $secret_atatt, $secret_pat, $local_path, $win_path, $thread_uri, 'canary-unclosed', 'Claude', 'Gemini', 'Copilot' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $output );
		}
	}

	public function test_scans_more_than_250_commits_and_rejects_unresolvable_shallow_range(): void {
		$messages   = array_fill( 0, 255, 'chore(ci): clean history commit' );
		$messages[] = "chore(ci): commit 256 leak\n\nfile:///var/folders/canary/trace.log";
		$repo       = $this->create_repo_with_commits( $messages );

		list( $code, , $stderr ) = $this->run_checker( $repo[0], $repo[1], $repo[2], 'ci(pr): clean title', 'Clean PR body' );
		self::assertSame( 1, $code );
		self::assertMatchesRegularExpression( '/commit [0-9a-f]{12} line 3 matched forbidden local-path pattern\./', $stderr );
		self::assertStringNotContainsString( 'canary', $stderr );

		list( $shallow_code, , $shallow_err ) = $this->run_checker( $repo[0], str_repeat( 'a', 40 ), $repo[2], 'ci(pr): clean title', 'Clean PR body' );
		self::assertSame( 2, $shallow_code );
		self::assertStringContainsString( 'unable to resolve base..head commit history', $shallow_err );
	}

	/**
	 * @param list<string> $commit_messages Messages for commits after base.
	 * @return array{string, string, string}
	 */
	private function create_repo_with_commits( array $commit_messages ): array {
		$dir = $this->make_temp_dir( 'ran-pr-hygiene-' );
		$this->exec_command( array( 'git', 'init', '-q', $dir ) );
		$stream = "commit refs/heads/main\nmark :1\ncommitter Test <test@example.com> 1700000000 +0000\ndata 4\nbase\n";
		foreach ( $commit_messages as $index => $message ) {
			$stream .= sprintf( "commit refs/heads/feature\nmark :%d\ncommitter Test <test@example.com> %d +0000\ndata %d\n%s\nfrom :%d\n", $index + 2, 1700000001 + $index, strlen( $message ), $message, $index + 1 );
		}
		$this->exec_command( array( 'git', '-C', $dir, 'fast-import', '--quiet' ), $stream );
		return array( $dir, trim( $this->exec_command( array( 'git', '-C', $dir, 'rev-parse', 'refs/heads/main' ) )[1] ), trim( $this->exec_command( array( 'git', '-C', $dir, 'rev-parse', 'refs/heads/feature' ) )[1] ) );
	}

	/** @return array{int, string, string} */
	private function run_checker( string $repo_dir, string $base, string $head, string $title, string $body ): array {
		$env = array_merge(
			$_ENV,
			array(
				'PATH'        => (string) getenv( 'PATH' ),
				'PR_REPO_DIR' => $repo_dir,
				'PR_BASE_SHA' => $base,
				'PR_HEAD_SHA' => $head,
				'PR_TITLE'    => $title,
				'PR_BODY'     => $body,
			)
		);
		return $this->exec_command( array( PHP_BINARY, dirname( __DIR__, 2 ) . '/scripts/check-pr-metadata.php' ), '', $env );
	}

	/**
	 * @param list<string>               $command Command vector.
	 * @param array<string, string>|null $env     Optional environment map.
	 * @return array{int, string, string}
	 */
	private function exec_command( array $command, string $stdin = '', ?array $env = null ): array {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute local git/PHP test subprocess without a shell.
		$process = proc_open( $command, array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes, null, $env );
		self::assertIsResource( $process );
		fwrite( $pipes[0], $stdin ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Feed test subprocess stdin.
		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close test subprocess stdin pipe.
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close test subprocess stdout pipe.
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close test subprocess stderr pipe.
		return array( proc_close( $process ), $stdout, $stderr );
	}
}
