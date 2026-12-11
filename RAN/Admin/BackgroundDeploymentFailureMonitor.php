<?php

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Activity\ActivityStore;
use RAN\AdoptionIdentity;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use Throwable;

/**
 * Derives current update failures and stuck runs from Booster's shared Activity projection.
 */
final class BackgroundDeploymentFailureMonitor {

	/** @var list<array<string, int|string|null>>|null */
	private ?array $failures  = null;
	private bool $unavailable = false;

	public function __construct(
		private ActivityStore $activity,
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ProviderRegistry $providers
	) {
	}

	/** Whether the most recent read could not establish Activity availability. */
	public function unavailable(): bool {
		return $this->unavailable;
	}

	/** @return list<array<string, int|string|null>> */
	public function failures(): array {
		if ( null !== $this->failures ) {
			return $this->failures;
		}

		try {
			list( $managed, $read ) = $this->adopted_packages();
			if ( array() === $read ) {
				$this->unavailable = false;
				$this->failures    = array();

				return $this->failures;
			}
			$result = $this->activity->decisive_update_outcomes( $read );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'background deployment failure status unavailable',
				$failure,
				array(
					'source' => 'admin',
					'step'   => 'background_failure_status',
				)
			);
			$this->unavailable = true;
			$this->failures    = array();

			return $this->failures;
		}

		if ( ! $result['available'] ) {
			BoosterLogger::log(
				'background deployment failure status unavailable',
				array(
					'source'       => 'admin',
					'step'         => 'background_failure_status',
					'outcome_code' => 'activity_unavailable',
				)
			);
			$this->unavailable = true;
			$this->failures    = array();

			return $this->failures;
		}

		$this->unavailable = false;
		$ranked            = array();
		foreach ( $result['outcomes'] as $index => $outcome ) {
			if ( ! isset( $managed[ $index ] ) ) {
				continue;
			}
			$entry = $this->project_failure( $managed[ $index ], $outcome );
			if ( null !== $entry ) {
				$ranked[] = $entry;
			}
		}

		usort(
			$ranked,
			static fn ( array $a, array $b ): int => array( $b['sort_at'], $b['failure']['attempt_id'] ) <=> array( $a['sort_at'], $a['failure']['attempt_id'] )
		);

		$this->failures = array_column( $ranked, 'failure' );

		return $this->failures;
	}

	/**
	 * @return array{
	 *     0: list<array{type: 'plugin'|'theme', slug: string, provider: string, credential_id: ?string}>,
	 *     1: list<array{subject_type: 'plugin'|'theme', subject_identity: string, adoption_token: string}>
	 * }
	 */
	private function adopted_packages(): array {
		$managed = array();
		$read    = array();
		$seen    = array();

		foreach ( array(
			'plugin' => array( $this->plugins->all_booster_plugins(), $this->plugins ),
			'theme'  => array( $this->themes->all_booster_themes(), $this->themes ),
		) as $type => list( $packages, $repository ) ) {
			if ( is_array( $packages ) ) {
				foreach ( $packages as $package ) {
					if ( ! $package instanceof Package ) {
						continue;
					}
					$token      = AdoptionIdentity::of( $package );
					$identifier = $package->get_identifier();
					if ( null === $token || ! is_string( $identifier ) ) {
						continue;
					}
					$credential                         = trim( $package->get_credential_id() );
					$seen[ $type . "\0" . $identifier ] = true;
					$managed[]                          = array(
						'type'          => $type,
						'slug'          => (string) $package->get_slug(),
						'provider'      => (string) $package->get_provider_code(),
						'credential_id' => '' !== $credential ? $package->get_credential_id() : null,
					);
					$read[]                             = array(
						'subject_type'     => $type,
						'subject_identity' => $identifier,
						'adoption_token'   => $token,
					);
				}
			}

			foreach ( $repository->unavailable_managed_adoption_records() as $record ) {
				$identifier = $record['identifier'];
				$key        = $type . "\0" . $identifier;
				if ( isset( $seen[ $key ] ) || '' === trim( $record['adoption_token'] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$managed[]    = array(
					'type'          => $type,
					'slug'          => $record['slug'],
					'provider'      => $record['provider'],
					'credential_id' => $record['credential_id'],
				);
				$read[]       = array(
					'subject_type'     => $type,
					'subject_identity' => $identifier,
					'adoption_token'   => $record['adoption_token'],
				);
			}
		}

		return array( $managed, $read );
	}

	/**
	 * @param array{type: 'plugin'|'theme', slug: string, provider: string, credential_id: ?string} $target
	 * @param array{state: 'needs_review'|'failed'|'clear', record: array<string, int|string|null>|null} $outcome
	 * @return array{sort_at: string, failure: array<string, int|string|null>}|null
	 */
	private function project_failure( array $target, array $outcome ): ?array {
		$record = $outcome['record'];
		if ( 'clear' === $outcome['state'] || null === $record ) {
			return null;
		}

		$decoded     = is_string( $record['facts'] ?? null ) ? json_decode( $record['facts'], true ) : null;
		$facts       = is_array( $decoded ) ? $decoded : array();
		$attempt_id  = is_int( $facts['deployment_attempt_id'] ?? null ) && $facts['deployment_attempt_id'] > 0
			? $facts['deployment_attempt_id']
			: null;
		$correlation = is_string( $record['correlation'] ?? null ) && '' !== $record['correlation']
			? $record['correlation']
			: null;
		if ( null === $attempt_id || null === $correlation ) {
			return null;
		}

		$is_stuck = 'needs_review' === $outcome['state'] && 'running' === ( $facts['deployment_state'] ?? null );
		$state    = match ( true ) {
			$is_stuck => 'running',
			'needs_review' === $outcome['state'] => 'needs_attention',
			default => 'failed',
		};
		$outcome_code = $is_stuck ? null : $this->outcome_code( $facts, $record );
		if ( ! $is_stuck && null === $outcome_code ) {
			return null;
		}

		$package_slug = is_string( $facts['deployment_package_slug'] ?? null ) && '' !== $facts['deployment_package_slug']
			? $facts['deployment_package_slug']
			: $target['slug'];
		$provider     = is_string( $record['provider'] ?? null ) && '' !== $record['provider']
			? $record['provider']
			: $target['provider'];

		return array(
			'sort_at' => is_string( $record['sort_at'] ?? null ) ? $record['sort_at'] : '',
			'failure' => array(
				'attempt_id'     => $attempt_id,
				'correlation_id' => $correlation,
				'package_type'   => $target['type'],
				'package_slug'   => $package_slug,
				'provider'       => $provider,
				'provider_label' => $this->provider_label( $provider ),
				'credential_id'  => ! $is_stuck ? $target['credential_id'] : null,
				'state'          => $state,
				'outcome_code'   => $outcome_code,
			),
		);
	}

	/**
	 * @param array<string, mixed> $facts
	 * @param array<string, int|string|null> $record
	 */
	private function outcome_code( array $facts, array $record ): ?string {
		if ( is_string( $facts['deployment_outcome'] ?? null ) && '' !== $facts['deployment_outcome'] ) {
			return $facts['deployment_outcome'];
		}
		if ( is_string( $record['reason'] ?? null ) && '' !== $record['reason'] ) {
			return $record['reason'];
		}

		return null;
	}

	private function provider_label( string $provider ): string {
		try {
			return $this->providers->get( ProviderCode::parse( $provider ) )->get_metadata()->label;
		} catch ( Throwable ) {
			return strtoupper( $provider );
		}
	}

	/** @return array<string, int|string|null>|null */
	public function for_package( string $package_type, string $package_slug ): ?array {
		foreach ( $this->failures() as $failure ) {
			if ( $package_type === $failure['package_type'] && hash_equals( $package_slug, (string) $failure['package_slug'] ) ) {
				return $failure;
			}
		}

		return null;
	}

	public function fingerprint(): ?string {
		$failures = $this->failures();
		if ( array() === $failures ) {
			return null;
		}

		$identity = array_map(
			static fn ( array $failure ): array => array(
				'attempt_id'     => $failure['attempt_id'],
				'correlation_id' => $failure['correlation_id'],
				'state'          => $failure['state'],
				'outcome_code'   => $failure['outcome_code'],
			),
			$failures
		);

		return hash( 'sha256', (string) wp_json_encode( $identity ) );
	}
}
