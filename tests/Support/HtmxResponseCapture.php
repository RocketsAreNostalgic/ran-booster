<?php
/**
 * Captures HTTP status, headers, redirects, and echoed body for exit-terminating HTMX/PRG helpers in tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use RuntimeException;

/**
 * Sentinel exception thrown at the exact boundary before exit in HTTP response helpers.
 */
final class HtmxResponseCaptured extends RuntimeException {
}

/**
 * In-process capture harness for NonceField and SignedAdminInteractionFlow responses.
 */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Sentinel exception stays paired with its capture harness.
final class HtmxResponseCapture {

	public ?int $status = null;

	/** @var list<int> */
	public array $statuses = array();

	/** @var list<array{0: string, 1: string}> */
	public array $headers = array();

	/** @var array<string, string> */
	public array $header_map = array();

	/** @var list<string> */
	public array $redirects = array();

	public string $body       = '';
	public bool $terminated   = false;
	private bool $expect_body = false;

	/**
	 * Execute a callback while capturing namespace-level status_header(), header(), wp_safe_redirect(), and echoed response bodies.
	 *
	 * @param callable(): mixed $callback
	 */
	public static function capture( callable $callback ): self {
		$capture                                  = new self();
		$previous                                 = $GLOBALS['ran_booster_test_htmx_capture'] ?? null;
		$GLOBALS['ran_booster_test_htmx_capture'] = $capture;
		$base_level                               = ob_get_level();
		ob_start();
		ob_start(
			static function ( string $chunk ) use ( $capture ): string {
				if ( $capture->expect_body && '' !== $chunk ) {
					$capture->body      .= $chunk;
					$capture->terminated = true;
					throw new HtmxResponseCaptured( 'HTTP response body captured.' );
				}

				return $chunk;
			},
			1
		);
		try {
			$callback();
		} catch ( HtmxResponseCaptured ) {
			$capture->terminated = true;
		} finally {
			while ( ob_get_level() > $base_level ) {
				ob_end_clean();
			}
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_test_htmx_capture'] );
			} else {
				$GLOBALS['ran_booster_test_htmx_capture'] = $previous;
			}
		}

		return $capture;
	}

	/**
	 * Execute a callback while recording non-terminating headers (such as prepare_pending_feedback()).
	 *
	 * @param callable(): mixed $callback
	 */
	public static function observe( callable $callback ): self {
		$capture                                  = new self();
		$previous                                 = $GLOBALS['ran_booster_test_htmx_capture'] ?? null;
		$GLOBALS['ran_booster_test_htmx_capture'] = $capture;
		try {
			$callback();
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_test_htmx_capture'] );
			} else {
				$GLOBALS['ran_booster_test_htmx_capture'] = $previous;
			}
		}

		return $capture;
	}

	public static function active(): ?self {
		$active = $GLOBALS['ran_booster_test_htmx_capture'] ?? null;

		return $active instanceof self ? $active : null;
	}

	public function record_status( int $code ): void {
		$this->status     = $code;
		$this->statuses[] = $code;
	}

	/**
	 * Record an emitted response header; stops capture at terminating HTMX headers
	 * (`HX-Redirect`, `HX-Refresh`, `HX-Reswap: none`), validating emitted headers rather than proving `exit` ran.
	 */
	public function record_header( string $header_line ): void {
		$parts = explode( ':', $header_line, 2 );
		$name  = trim( $parts[0] );
		$value = isset( $parts[1] ) ? ltrim( $parts[1] ) : '';

		$this->headers[]           = array( $name, $value );
		$this->header_map[ $name ] = $value;

		if ( 'HX-Redirect' === $name || 'HX-Refresh' === $name || ( 'HX-Reswap' === $name && 'none' === $value ) ) {
			$this->terminated = true;
			throw new HtmxResponseCaptured( 'HTTP terminating header captured: ' . $name );
		}
		if ( ( 'HX-Reswap' === $name && in_array( $value, array( 'outerHTML', 'innerHTML' ), true ) )
			|| ( 'HX-Trigger-After-Swap' === $name && null !== $this->status ) ) {
			$this->expect_body = true;
		}
	}

	public function record_redirect( string $location ): never {
		$this->redirects[] = $location;
		$this->terminated  = true;
		throw new HtmxResponseCaptured( 'HTTP redirect captured.' );
	}

	public function header( string $name ): ?string {
		return $this->header_map[ $name ] ?? null;
	}
}
