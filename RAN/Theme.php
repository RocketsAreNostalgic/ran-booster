<?php
/**
 * Installed WordPress theme value object for Booster package management.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\UpdaterSupport\V1\PackageDirectory;
use WP_Theme;

/** Installed WordPress theme value object identified by its stylesheet folder name. */
class Theme extends AbstractPackage {

	protected ?string $stylesheet = null;
	protected ?string $name       = null;
	protected ?string $version    = null;

	/** Build an installed theme value object from WordPress's `WP_Theme` metadata object. */
	public static function from_wp_theme_object( WP_Theme $wp_theme ): static {
		$name    = $wp_theme->get( 'Name' );
		$version = $wp_theme->get( 'Version' );

		$theme             = new static();
		$theme->stylesheet = $wp_theme->get_stylesheet();
		$theme->name       = is_string( $name ) ? $name : '';
		$theme->version    = is_string( $version ) ? $version : '';

		return $theme;
	}

	public function get_identifier(): string {
		return $this->stylesheet ?? '';
	}

	public function get_version(): string {
		return $this->version ?? '';
	}

	public function get_display_name(): string {
		$name = trim( $this->name ?? '' );

		return '' === $name ? $this->get_identifier() : $name;
	}

	/**
	 * Installed WordPress stylesheet used by get_slug(); empty or nested stylesheets fail
	 * slug validation with \InvalidArgumentException (nested theme stylesheets tracked under #1258).
	 */
	protected function runtime_slug(): string {
		return PackageDirectory::installed_slug( 'theme', $this->get_identifier() );
	}
}
