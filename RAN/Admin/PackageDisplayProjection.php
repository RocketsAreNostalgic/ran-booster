<?php

declare(strict_types=1);

namespace RAN\Admin;

/**
 * Read-only package display projection contract implemented by {@see AdminPackageProjection}.
 */
interface PackageDisplayProjection {
	public function type(): string;

	public function identifier(): string;

	public function display_name(): string;

	public function provider_code(): string;

	public function source(): string;

	public function subdirectory(): string;

	public function branch(): string;

	public function deployment_policy(): string;

	public function settings_url(): string;

	public function source_revision(): int;
}
