<?php
/**
 * Test double WordPressCorePackageExecutor recording plugin and theme installs and updates.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;

final class ProspectiveExecutor extends WordPressCorePackageExecutor {

	public int $install_calls                 = 0;
	public int $update_calls                  = 0;
	public string $package_slug               = '';
	public string $updated_identifier         = '';
	public ?string $subdirectory              = null;
	public ?PreparedPackageArtifact $artifact = null;
	public CorePackageExecutionResult $result;
	public ?\Closure $on_install                 = null;
	public ?\Closure $on_update                  = null;
	public ?ProspectivePluginRepository $plugins = null;
	public bool $mark_installed                  = true;
	public bool $update_version                  = true;

	public function __construct() {
		parent::__construct();
		$this->result = CorePackageExecutionResult::succeeded();
	}

	public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
		unset( $target, $artifact );
	}

	public function install_plugin(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory
	): CorePackageExecutionResult {
		++$this->install_calls;
		$this->artifact     = $artifact;
		$this->package_slug = $package_slug;
		$this->subdirectory = $subdirectory;
		if ( $this->mark_installed && null !== $this->plugins ) {
			$this->plugins->installed = true;
		}
		if ( null !== $this->on_install ) {
			( $this->on_install )();
		}

		return $this->result;
	}
	public function install_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		return $this->install_plugin( $artifact, $package_slug, $subdirectory );
	}

	public function update_plugin(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory,
		string $plugin_file
	): CorePackageExecutionResult {
		++$this->update_calls;
		$this->artifact           = $artifact;
		$this->package_slug       = $package_slug;
		$this->subdirectory       = $subdirectory;
		$this->updated_identifier = $plugin_file;
		if ( $this->update_version && null !== $this->plugins && $this->result->is_successful() ) {
			$this->plugins->installed_version = $artifact->get_expected_version();
		}
		if ( null !== $this->on_update ) {
			( $this->on_update )();
		}

		return $this->result;
	}

	public function update_theme(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory,
		string $stylesheet
	): CorePackageExecutionResult {
		return $this->update_plugin( $artifact, $package_slug, $subdirectory, $stylesheet );
	}
}
