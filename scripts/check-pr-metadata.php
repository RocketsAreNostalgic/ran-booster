<?php
/**
 * CI metadata and commit-message leak hygiene checker for pull requests.
 *
 * Scans PR_TITLE, PR_BODY, and base..head commit messages for local-machine
 * paths/links, automated-tool attribution markers, and provider secret token
 * prefixes while emitting strictly non-echoing failure diagnostics.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

$ran_booster_pr_metadata_status = ( static function (): int {
	$root        = dirname( __DIR__ );
	$env         = static fn( string $key ): string => is_string( getenv( $key ) ) ? (string) getenv( $key ) : '';
	$split_lines = static function ( #[\SensitiveParameter] string $text ): array {
		$parts = preg_split( '/\r\n|\r|\n/', $text );
		return is_array( $parts ) ? $parts : array();
	};
	$fail        = static function ( string $message, int $code = 2 ): int {
		fwrite( STDERR, "::error::PR metadata hygiene check failed: {$message}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Emit non-echoing CLI diagnostic to stderr.
		return $code;
	};

	$repo_dir = '' !== $env( 'PR_REPO_DIR' ) ? $env( 'PR_REPO_DIR' ) : $root;
	$base_sha = trim( $env( 'PR_BASE_SHA' ) );
	$head_sha = trim( $env( 'PR_HEAD_SHA' ) );
	$rules    = array(
		'local-path'    => '~(?<![A-Za-z0-9._-])(?:/Users/|/home/|/private/tmp(?![A-Za-z0-9._-])|/var/folders(?![A-Za-z0-9._-]))|(?i:\bfile://|\bt3-thread:|\bLocal(?: |%20)Sites\b|\.local(?![a-z0-9_-]))|(?<![A-Za-z0-9_])[A-Za-z]:\\\\~',
		'attribution'   => '~(?i:(?:^|\b)Co-Authored-By\s*:|\bGenerated\s+(?:with|by)\b|\b(?:Anthropic|Claude|OpenAI|ChatGPT|Codex|Gemini|Antigravity|Copilot|Windsurf|Aider)\b|\bGPT-[0-9][A-Za-z0-9.-]*\b|\b(?:Opus|Sonnet|Haiku)\s*[0-9](?:\.[0-9])?\b|\bCursor\s+(?:AI|Agent|IDE|Composer)\b|@codesmith-bot\b)~',
		'secret-prefix' => '~(?<![A-Za-z0-9_])(?:(?:gh[pousr]|github_pat)_[A-Za-z0-9_]{8,}|(?:ATBB|ATATT)[A-Za-z0-9_-]{10,}|whsec_[A-Za-z0-9+/=_-]{12,}|AKIA[0-9A-Z]{16}(?![A-Za-z0-9])|sk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,})~',
	);

	// Anchored whole-line exemptions for stock bot metadata (Release Please footer and Dependabot trailer).
	$allowed_attribution_line = '/^(?:This PR was generated with \[Release Please\]\(https:\/\/github\.com\/googleapis\/release-please\)\. See \[documentation\]\(https:\/\/github\.com\/googleapis\/release-please#release-please\)\.|Co-Authored-By\s*:\s*dependabot\[bot\]\s*<[0-9]+\+dependabot\[bot\]@users\.noreply\.github\.com>)$/i';
	$normalize_template_line  = static fn( string $line ): string => (string) preg_replace( '/^- \[[xX]\] /', '- [ ] ', trim( $line ) );

	$template_lines = array();
	$template_path  = $root . '/.github/pull_request_template.md';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local PR template file for exact-line exemption.
	$template_raw = is_file( $template_path ) ? file_get_contents( $template_path ) : false;
	if ( is_string( $template_raw ) ) {
		foreach ( $split_lines( $template_raw ) as $line ) {
			$normalized = $normalize_template_line( $line );
			if ( '' !== $normalized ) {
				$template_lines[ $normalized ] = true;
			}
		}
	}

	/** @return list<array{string, int, string}> */
	$scan_text = static function ( string $field, #[\SensitiveParameter] string $text, bool $is_pr_body ) use ( $rules, $allowed_attribution_line, $template_lines, $normalize_template_line, $split_lines ): array {
		if ( '' === $text ) {
			return array();
		}
		$lines  = $split_lines( $text );
		$fenced = array();
		if ( $is_pr_body ) {
			$open = null;
			foreach ( $lines as $index => $line ) {
				if ( null === $open && 1 === preg_match( '/^\s*(`{3,}|~{3,})(.*)$/', $line, $m ) && ( '`' !== $m[1][0] || ! str_contains( $m[2], '`' ) ) ) {
					$open = array( $index, $m[1][0], strlen( $m[1] ) );
				} elseif ( null !== $open && 1 === preg_match( '/^\s*' . preg_quote( $open[1], '/' ) . '{' . $open[2] . ',}\s*$/', $line ) ) {
					$fenced += array_fill( $open[0] + 1, max( 0, $index - $open[0] - 1 ), true );
					$open    = null;
				}
			}
		}

		$found = array();
		foreach ( $lines as $index => $line ) {
			if ( $is_pr_body && isset( $template_lines[ $normalize_template_line( $line ) ] ) ) {
				continue;
			}
			$in_fence            = isset( $fenced[ $index ] );
			$attribution_allowed = 1 === preg_match( $allowed_attribution_line, trim( $line ) );
			foreach ( $rules as $category => $pattern ) {
				if ( ( 'secret-prefix' !== $category && $in_fence ) || ( 'attribution' === $category && $attribution_allowed ) ) {
					continue;
				}
				if ( 1 === preg_match( $pattern, $line ) ) {
					$found[] = array( $field, $index + 1, $category );
				}
			}
		}
		return $found;
	};

	/** @param list<string> $arguments Git subcommand and arguments. */
	$git = static function ( array $arguments ) use ( $repo_dir ): ?string {
		$descriptors = array(
			1 => array( 'pipe', 'w' ),
			2 => array( 'file', '/dev/null', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Read git commit metadata with a fixed argument vector and no shell.
		$process = proc_open( array_values( array_merge( array( 'git', '-C', $repo_dir ), $arguments ) ), $descriptors, $pipes );
		if ( ! is_resource( $process ) ) {
			return null;
		}
		$output = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close local process pipe.
		return 0 === proc_close( $process ) && is_string( $output ) ? $output : null;
	};

	if ( 1 !== preg_match( '/^[0-9a-f]{40}$/i', $base_sha ) || 1 !== preg_match( '/^[0-9a-f]{40}$/i', $head_sha ) ) {
		return $fail( 'PR_BASE_SHA and PR_HEAD_SHA must be full 40-character commit SHAs.' );
	}

	$has_range = static fn( string $a, string $b ): bool => '' !== $a && '' !== $b && null !== $git( array( 'merge-base', $a, $b ) );
	$range     = $has_range( $base_sha, $head_sha ) ? $base_sha . '..' . $head_sha : null;
	if ( null === $range ) {
		$parent1 = trim( (string) $git( array( 'rev-parse', '--verify', '--quiet', 'HEAD^1^{commit}' ) ) );
		$parent2 = trim( (string) $git( array( 'rev-parse', '--verify', '--quiet', 'HEAD^2^{commit}' ) ) );
		if ( strtolower( $parent2 ) === strtolower( $head_sha ) && $has_range( $parent1, $parent2 ) ) {
			$range = $parent1 . '..' . $parent2;
		}
	}
	if ( null === $range ) {
		return $fail( 'unable to resolve base..head commit history (ensure full fetch-depth: 0 checkout).' );
	}

	$raw_commits = $git( array( 'log', '-z', '--format=%H%n%B', $range ) );
	if ( null === $raw_commits ) {
		return $fail( 'git log failed for resolved commit range.' );
	}

	$violations   = array_merge( $scan_text( 'PR title', $env( 'PR_TITLE' ), false ), $scan_text( 'PR body', $env( 'PR_BODY' ), true ) );
	$commit_count = 0;
	foreach ( explode( "\0", $raw_commits ) as $entry ) {
		if ( strlen( $entry ) < 41 || 1 !== preg_match( '/^[0-9a-f]{40}$/i', substr( $entry, 0, 40 ) ) ) {
			continue;
		}
		++$commit_count;
		$violations = array_merge( $violations, $scan_text( 'commit ' . substr( $entry, 0, 12 ), substr( $entry, 41 ), false ) );
	}

	if ( array() !== $violations ) {
		foreach ( $violations as list( $field, $line_number, $category ) ) {
			$fail( sprintf( '%s line %d matched forbidden %s pattern.', $field, $line_number, $category ), 1 );
		}
		return 1;
	}

	fwrite( STDOUT, sprintf( "PR metadata hygiene check passed (title, body, %d commit(s)).\n", $commit_count ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Emit concise CLI pass summary to stdout.
	return 0;
} )();
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The closure returns only an integer CLI status.
exit( $ran_booster_pr_metadata_status );
