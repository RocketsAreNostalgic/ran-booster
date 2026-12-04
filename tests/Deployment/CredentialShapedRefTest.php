<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\CredentialShapedRef;
use RAN\UpdaterSupport\V1\FailureText;

/** The one Core screen for stored deployment and Activity text; the corpus is shared with every place that stores provider text. */
final class CredentialShapedRefTest extends TestCase {

	/** @return iterable<string, array{string}> Token shapes; the canary tails are not real credentials. */
	public static function token_shapes(): iterable {
		$tail = 'Canary1301aB3dE5fG7hJ9kL1mN3pQ5r';
		yield 'GitHub classic PAT' => array( 'ghp_' . $tail );
		yield 'GitHub fine-grained PAT' => array( 'github_pat_11ABCDE0123456789_' . $tail );
		yield 'GitHub OAuth token' => array( 'gho_' . $tail );
		yield 'GitHub server token' => array( 'ghs_' . $tail );
		yield 'GitHub user token' => array( 'ghu_' . $tail );
		yield 'GitHub refresh token' => array( 'ghr_' . $tail );
		yield 'nested GitHub PAT' => array( 'feature/ghp_' . $tail );
		yield 'Bitbucket app password' => array( 'ATBB' . $tail );
		yield 'Bitbucket API token' => array( 'ATATT3' . $tail );
		yield 'JWT' => array( 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMzAxIn0.c2ln' );
		yield 'bare high-entropy token' => array( 'Zq7' . $tail );
		yield 'digit-free GitLab token' => array( 'glpat-abcdefghijKLMNOPQRST' );
		yield 'digit-free Bitbucket app password' => array( 'ATBBabcdefghijKLMNOPqrstuvwxyzABCDEFGHIJ' );
		yield 'base64url token with separators' => array( 'Ab3dE5fG7hJ9kL1m_N3pQ5rS7tU9vW1xY_A1b2C3d4A' );
		yield 'project-scoped key' => array( 'sk-proj-' . $tail );
		yield 'Slack bot token' => array( 'xoxb-123456789012-canary' );
		yield 'bearer value' => array( 'Bearer canary1301value' );
		yield 'Bitbucket token user' => array( 'x-token-auth:canary1301' );
		yield 'credential assignment' => array( 'token=canary1301' );
		yield 'URL credentials' => array( 'https://user:canary1301@example.test/repo' );
	}

	/** @return iterable<string, array{string}> Codes, refs, slugs and sentences that must keep passing. */
	public static function legitimate_values(): iterable {
		foreach ( array(
			'main',
			'feature/login-button',
			'dependabot/npm_and_yarn/lodash-4.17.21',
			'refs/tags/v2.3.4',
			'acme/ghp-pages',
			'ghp_example',
			str_repeat( '0123456789abcdef', 2 ) . '01234567',
			str_repeat( '0123456789abcdef', 4 ),
			'provider_rate_limited',
			'http_403',
			'release_digest_mismatch',
			'owner/repository',
			'1.0.0-beta.44+build.7',
			'{a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d}',
			'72d3162e-cc78-11e3-81ab-4c9367dc0958',
			'MDEwOlJlcG9zaXRvcnkxMjk2MjY5',
			'example/ReleaseCandidateBuild202612040001.php',
			'Feature-Add-Login-Button-For-Users-2024-Q4',
			'WooCommerceSubscriptionsGiftingAddOnV2',
			'sk-login-button-styles',
			'task/npm_upgrade-lockfile-2026',
			'task/npm_updateconfiguration',
			'example/npm_updateconfiguration.php',
			'sk-loginbuttonstyles',
			'The provider rate limit was reached. Try again later.',
		) as $value ) {
			yield $value => array( $value );
		}
	}

	#[DataProvider( 'token_shapes' )]
	public function test_token_shapes_are_refused_here_and_by_failure_text( string $value ): void {
		self::assertTrue( CredentialShapedRef::matches( $value ) );
		self::assertNull( FailureText::identifier( $value ) );
		self::assertNull( FailureText::strict( $value, 255 ) );
		$this->expectException( CredentialShapedRef::class );
		CredentialShapedRef::assert_safe( $value );
	}

	#[DataProvider( 'legitimate_values' )]
	public function test_legitimate_values_pass( string $value ): void {
		self::assertFalse( CredentialShapedRef::matches( $value ) );
		CredentialShapedRef::assert_safe( $value );
	}

	/** A fresh process compiles the patterns without JIT, so the backtracking limit applies to every stage. */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_an_engine_failure_counts_as_a_match(): void {
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Negative test: the separate process compiles the patterns without JIT.
		ini_set( 'pcre.jit', '0' );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Negative test: forces a PCRE engine failure in this separate process.
		ini_set( 'pcre.backtrack_limit', '1' );
		// Legitimate values that pass normally; each exhausts the limit, which must refuse them.
		foreach ( array( 'example/ReleaseCandidateBuild202612040001.php', str_repeat( 'a', 40 ), 'ab://cdefgh' ) as $value ) {
			self::assertTrue( CredentialShapedRef::matches( $value ) );
		}
	}
}
