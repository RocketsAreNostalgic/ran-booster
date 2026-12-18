<?php
/**
 * Bounded, non-secret operation result for stateless repository webhook lifecycle actions.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\FailureText;

/**
 * Bounded, non-secret truth about one fixed webhook operation with type-safe v4 named factories.
 *
 * @phpstan-type WebhookConfigurationMap array{endpoint:string,events:string,content_type:string,active:string}
 */
final readonly class RepositoryWebhookOperationResult {
	public const MAX_REMEDIATION_BYTES  = 255;
	private const ALLOWED_CONFIG_VALUES = array( 'matched', 'mismatched', 'unknown' );
	private const MATCHED_CONFIGURATION = array(
		'endpoint'     => 'matched',
		'events'       => 'matched',
		'content_type' => 'matched',
		'active'       => 'matched',
	);

	private string $remediation;

	/**
	 * @param WebhookConfigurationMap $configuration
	 * @throws InvalidArgumentException When any bounded field or configuration map is invalid.
	 */
	public function __construct(
		private string $state,
		private string $code,
		private string $observed_at,
		private ?string $hook_id,
		private array $configuration,
		private string $delivery,
		string $remediation
	) {
		$this->assert_value( $state, array( 'succeeded', 'partial', 'ambiguous', 'failed' ) );
		$this->assert_text( $code, 96, '/\A[a-z0-9][a-z0-9._-]*\z/D' );
		$this->assert_text( $observed_at, 32, '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D' );
		if ( null !== $hook_id ) {
			$this->assert_text( $hook_id, 191, '/\A[A-Za-z0-9._:-]+\z/D' );
		}
		if ( array( 'endpoint', 'events', 'content_type', 'active' ) !== array_keys( $configuration ) ) {
			throw new InvalidArgumentException( 'Webhook operation result is invalid.' );
		}
		foreach ( $configuration as $value ) {
			$this->assert_value( $value, self::ALLOWED_CONFIG_VALUES );
		}
		$this->assert_value( $delivery, array( 'configured_pending_delivery', 'verified', 'unverified', 'unknown', 'absent' ) );
		// Empty means no guidance: it is what a screened-out text becomes, and copies of a result pass it back in.
		if ( '' !== $remediation ) {
			$this->assert_text( $remediation, self::MAX_REMEDIATION_BYTES );
		}
		// The guidance is kept only when the shared screen accepts the whole text; otherwise it is empty, never redacted or partly kept.
		$this->remediation = FailureText::display( $remediation, self::MAX_REMEDIATION_BYTES ) ?? '';
	}

	/**
	 * Build an ordered 4-key webhook configuration map without memorizing key order.
	 *
	 * @return WebhookConfigurationMap
	 * @throws InvalidArgumentException When any configuration value is outside `matched|mismatched|unknown`.
	 */
	public static function configuration( string $endpoint = 'unknown', string $events = 'unknown', string $content_type = 'unknown', string $active = 'unknown' ): array {
		foreach ( array( $endpoint, $events, $content_type, $active ) as $value ) {
			if ( ! in_array( $value, self::ALLOWED_CONFIG_VALUES, true ) ) {
				throw new InvalidArgumentException( 'Webhook operation result is invalid.' );
			}
		}

		return array(
			'endpoint'     => $endpoint,
			'events'       => $events,
			'content_type' => $content_type,
			'active'       => $active,
		);
	}

	/** Succeeded upsert outcome for a newly created webhook confirmed by readback. */
	public static function created( ?string $hook_id = null, string $remediation = 'Send a correctly signed push delivery before treating the hook as verified.', ?string $observed_at = null ): self {
		return new self( 'succeeded', 'configured_pending_delivery', $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, self::MATCHED_CONFIGURATION, 'configured_pending_delivery', $remediation );
	}

	/** Succeeded upsert outcome for an updated webhook confirmed by readback. */
	public static function repaired( ?string $hook_id = null, string $remediation = 'Send a correctly signed push delivery before treating the hook as verified.', ?string $observed_at = null ): self {
		return new self( 'succeeded', 'repaired_pending_delivery', $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, self::MATCHED_CONFIGURATION, 'configured_pending_delivery', $remediation );
	}

	/** Succeeded read-only check outcome when every remote webhook setting matches. */
	public static function confirmed( ?string $hook_id = null, string $remediation = 'A correctly signed inbound delivery is still required for verification.', ?string $observed_at = null ): self {
		return new self( 'succeeded', 'configuration_confirmed', $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, self::MATCHED_CONFIGURATION, 'unknown', $remediation );
	}

	/**
	 * Succeeded read-only check outcome when a matching webhook has known configuration drift.
	 *
	 * @param WebhookConfigurationMap $configuration Must contain only `matched`/`mismatched` values, with at least one `mismatched` unless `$provider_setting_mismatched` is true.
	 * @throws InvalidArgumentException When any field is `unknown` or no drift is present.
	 */
	public static function drift( array $configuration, ?string $hook_id = null, string $remediation = 'Repair the webhook before relying on it.', ?string $observed_at = null, bool $provider_setting_mismatched = false ): self {
		if ( in_array( 'unknown', $configuration, true ) || ( ! $provider_setting_mismatched && ! in_array( 'mismatched', $configuration, true ) ) ) {
			throw new InvalidArgumentException( 'Webhook drift requires known configuration with at least one mismatched field.' );
		}

		return new self( 'succeeded', 'configuration_drift', $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, $configuration, 'unknown', $remediation );
	}

	/**
	 * Succeeded absence outcome for check/ping (`hook_absent`) or delete (`absence_confirmed`).
	 *
	 * @throws InvalidArgumentException When `$code` is not `hook_absent` or `absence_confirmed`.
	 */
	public static function absent( string $code = 'hook_absent', ?string $hook_id = null, string $remediation = '', ?string $observed_at = null ): self {
		if ( ! in_array( $code, array( 'hook_absent', 'absence_confirmed' ), true ) ) {
			throw new InvalidArgumentException( 'Webhook absence result requires hook_absent or absence_confirmed.' );
		}

		return new self( 'succeeded', $code, $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, self::configuration(), 'absent', $remediation );
	}

	/** Succeeded ping outcome proving only that the provider accepted the ping request. */
	public static function ping_requested( ?string $hook_id = null, string $remediation = 'The provider accepted the ping request. Only an authenticated inbound delivery can verify the signing secret.', ?string $observed_at = null ): self {
		return new self( 'succeeded', 'ping_requested', $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, self::MATCHED_CONFIGURATION, 'unknown', $remediation );
	}

	/**
	 * Failed outcome when the action stopped before any uncompensated remote change remains.
	 *
	 * @param WebhookConfigurationMap|null $configuration Defaults to all-unknown when omitted.
	 * @throws InvalidArgumentException When `$delivery` is outside `unknown|absent`.
	 */
	public static function failed( string $code, string $remediation = '', ?string $hook_id = null, ?array $configuration = null, string $delivery = 'unknown', ?string $observed_at = null ): self {
		if ( ! in_array( $delivery, array( 'unknown', 'absent' ), true ) ) {
			throw new InvalidArgumentException( 'Failed webhook results may only report unknown or absent delivery.' );
		}

		return new self( 'failed', $code, $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, $configuration ?? self::configuration(), $delivery, $remediation );
	}

	/**
	 * Partial outcome when a remote mutation succeeded or remains present in an incomplete state.
	 *
	 * @param WebhookConfigurationMap|null $configuration Defaults to all-unknown when omitted.
	 */
	public static function partial( string $code, string $remediation = '', ?string $hook_id = null, ?array $configuration = null, ?string $observed_at = null ): self {
		return new self( 'partial', $code, $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, $configuration ?? self::configuration(), 'unknown', $remediation );
	}

	/**
	 * Ambiguous outcome when a remote mutation was attempted and its final state could not be confirmed.
	 *
	 * @param WebhookConfigurationMap|null $configuration Defaults to all-unknown when omitted.
	 */
	public static function ambiguous( string $code, string $remediation = '', ?string $hook_id = null, ?array $configuration = null, ?string $observed_at = null ): self {
		return new self( 'ambiguous', $code, $observed_at ?? gmdate( 'Y-m-d\TH:i:s\Z' ), $hook_id, $configuration ?? self::configuration(), 'unknown', $remediation );
	}

	public function succeeded(): bool {
		return 'succeeded' === $this->state;
	}

	public function confirms_absence(): bool {
		return $this->succeeded() && 'absent' === $this->delivery;
	}

	public function state(): string {
		return $this->state;
	}

	public function code(): string {
		return $this->code;
	}

	public function hook_id(): ?string {
		return $this->hook_id;
	}

	public function as_partial( string $code, string $remediation ): self {
		return new self( 'partial', $code, $this->observed_at, $this->hook_id, $this->configuration, $this->delivery, $remediation );
	}

	/** @return array{state:string,code:string,observed_at:string,hook_id:?string,configuration:WebhookConfigurationMap,delivery:string,remediation:string} */
	public function to_array(): array {
		return array(
			'state'         => $this->state,
			'code'          => $this->code,
			'observed_at'   => $this->observed_at,
			'hook_id'       => $this->hook_id,
			'configuration' => $this->configuration,
			'delivery'      => $this->delivery,
			'remediation'   => $this->remediation,
		);
	}

	/** @param list<string> $allowed */
	private function assert_value( string $value, array $allowed ): void {
		if ( ! in_array( $value, $allowed, true ) ) {
			throw new InvalidArgumentException( 'Webhook operation result is invalid.' );
		}
	}

	private function assert_text( string $value, int $limit, ?string $pattern = null ): void {
		if ( '' === $value || strlen( $value ) > $limit || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) || ( null !== $pattern && 1 !== preg_match( $pattern, $value ) ) ) {
			throw new InvalidArgumentException( 'Webhook operation result is invalid.' );
		}
	}
}
