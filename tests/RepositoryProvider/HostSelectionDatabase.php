<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

/** Actual host composition uses canonical options SQL fixtures and a passive bundled main file. */
final class HostSelectionDatabase extends \wpdb {
	public string $prefix                 = 'wp_';
	public string $options                = 'wp_options';
	public int $site_key_reads            = 0;
	public ?string $site_key_option_value = null;
	public string $basename;
	private string $main_file;
	private SelectionContextDatabase $authority;
	public function __construct() {
		$this->authority = new SelectionContextDatabase();
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Actual WordPress-owned constant for isolated host composition.
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-host-composition-plugins' );
		}
		if ( ! is_dir( WP_PLUGIN_DIR ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-owned passive plugin root.
			mkdir( WP_PLUGIN_DIR, 0700, true );
		}
		$this->basename  = 'ran-host-composition-' . bin2hex( random_bytes( 6 ) ) . '.php';
		$this->main_file = WP_PLUGIN_DIR . '/' . $this->basename;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Exact test fixture main file, never executable plugin code.
		file_put_contents( $this->main_file, '<?php /* Host composition fixture */' );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Exact WordPress active-plugin wire fixture.
		$this->authority->active_bytes = serialize( array( $this->basename ) );
	}
	public function __destruct() {
		if ( is_file( $this->main_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the dedicated passive fixture main file.
			unlink( $this->main_file );
		}
	}
	/**
	 * @param string $query
	 * @return int|bool
	 */
	public function query( $query ) {
		if ( is_string( $query ) && str_starts_with( ltrim( $query ), 'CREATE TABLE' ) ) {
			return false;
		}
		if ( is_string( $query ) && str_contains( $query, \RAN\Secrets\SiteKeyStore::OPTION_NAME ) ) {
			$this->last_error = '';
			if ( null === $this->site_key_option_value ) {
				$this->last_result = array();

				return 0;
			}
			if ( str_contains( $query, 'SELECT autoload ' ) ) {
				$this->last_result = array( (object) array( 'autoload' => 'off' ) );

				return 1;
			}
			$this->last_result = array( (object) array( 'option_value' => $this->site_key_option_value ) );

			return 1;
		}
		return $this->authority->query( $query );
	}
	public function get_charset_collate(): string {
		return '';
	}
	/** @param string $value */
	public function esc_like( $value ): string {
		return (string) $value;
	}
	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		if ( in_array( \RAN\Secrets\SiteKeyStore::OPTION_NAME, $arguments, true ) ) {
			++$this->site_key_reads;
		}
		return $this->authority->prepare( $query, ...$arguments );
	}
	/**
	 * @param string|null $query
	 * @param int         $x
	 * @param int         $y
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ): string {
		return $this->authority->get_var( $query, $x, $y );
	}
	/**
	 * @param string|null $query
	 * @param string      $output
	 * @param int         $y
	 */
	public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): object {
		return $this->authority->get_row( $query, $output, $y );
	}
	/**
	 * @param string|null $query
	 * @param string      $output
	 * @return list<object>
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): array {
		return $this->authority->get_results( $query, $output );
	}
}
