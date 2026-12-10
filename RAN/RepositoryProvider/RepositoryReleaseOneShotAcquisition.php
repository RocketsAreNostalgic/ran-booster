<?php

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Path-free inspection evidence paired with its single-use release artifact
 * from one-shot acquisition.
 */
final readonly class RepositoryReleaseOneShotAcquisition {
	public function __construct(
		public RepositoryReleaseInspection $inspection,
		public RepositoryReleaseArtifact $artifact
	) {
	}
}
