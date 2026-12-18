<?php
/**
 * Closed security and compatibility advisory severity taxonomy.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Advisories;

/**
 * Closed advisory severity levels admitted by Core (security and compatibility only).
 *
 * Structurally excludes promotional or marketing categories.
 */
enum AdvisorySeverity: string {
	case Critical = 'critical';
	case Warning  = 'warning';
	case Notice   = 'notice';

	/**
	 * Map severity to the AdminNotice visual intent vocabulary.
	 *
	 * @return 'error'|'warning'|'info'
	 */
	public function notice_intent(): string {
		return match ( $this ) {
			self::Critical => 'error',
			self::Warning  => 'warning',
			self::Notice   => 'info',
		};
	}

	/** Whether this severity surfaces as a Booster-wide admin banner outside Overview. */
	public function show_booster_wide(): bool {
		return self::Critical === $this || self::Warning === $this;
	}

	/** Relative priority rank for deterministic highest-severity-first ordering. */
	public function rank(): int {
		return match ( $this ) {
			self::Critical => 3,
			self::Warning  => 2,
			self::Notice   => 1,
		};
	}
}
