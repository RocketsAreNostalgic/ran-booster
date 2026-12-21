<?php
/**
 * Installed WordPress plugin value object for Booster package management.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\UpdaterSupport\V1\PackageDirectory;

/** Installed WordPress plugin value object identified by its plugin file relative to `WP_PLUGIN_DIR`. */
class Plugin extends AbstractPackage {

	protected ?string $file    = null;
	protected ?string $name    = null;
	protected ?string $version = null;

	/**
	 * Build an installed plugin value object from WordPress plugin header metadata.
	 *
	 * @param array<string, mixed> $plugin_data Plugin header array returned by WordPress.
	 */
	public static function from_wp_array( string $file, array $plugin_data ): static {
		$plugin          = new static();
		$plugin->file    = $file;
		$plugin->name    = is_string( $plugin_data['Name'] ?? null ) ? $plugin_data['Name'] : '';
		$plugin->version = is_string( $plugin_data['Version'] ?? null ) ? $plugin_data['Version'] : '';

		return $plugin;
	}

	public function get_identifier(): string {
		return $this->file ?? '';
	}

	public function get_version(): string {
		return $this->version ?? '';
	}

	public function get_display_name(): string {
		$name = trim( $this->name ?? '' );

		return '' === $name ? $this->get_identifier() : $name;
	}

	protected function runtime_slug(): string {
		return PackageDirectory::installed_slug( 'plugin', $this->get_identifier() );
	}
}
