<?php
/**
 * Internal Core value object pairing one-shot release inspection facts with archive custody.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Path-free inspection evidence paired with its single-use release artifact
 * from one-shot acquisition.
 *
 * @internal Core-internal release custody value object; providers implement RepositoryReleaseSupport instead.
 */
final readonly class RepositoryReleaseOneShotAcquisition {
	public function __construct(
		public RepositoryReleaseInspection $inspection,
		public RepositoryReleaseArtifact $artifact
	) {
	}
}
