<?php

declare(strict_types=1);

namespace RAN\Uninstall;

// Exact inode and empty-directory checks require native local filesystem operations.

use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\Interaction\SignedAdminInteractionFlow;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\Admin\WebhookManagement\WebhookStateStore;
use RAN\Booster;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\TemporaryDebugCapture;
use RAN\PackageSource;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Storage\Database;
use RAN\Storage\SchemaConnection;
use RAN\WordPress\ManagedReleaseConfiguration;
use RuntimeException;

/**
 * Removes verified local state owned by Core and bundled components during WordPress uninstall.
 */
class LocalDataRemover {

	private const OPTION_NAMES = array(
		'ran_booster_overview_presentation',
		Database::VERSION_OPTION,
		\RAN\Activity\ActivityStore::VERSION_OPTION,
		CredentialExpiryObservationStore::OPTION_NAME,
		PublicRepositoryLookupProfileStore::OPTION_NAME,
		RepositoryBranchCheckEvidenceStore::OPTION_NAME,
		WebhookStateStore::OPTION_NAME,
		GeneralPreferenceStore::OPTION_NAME,
		\RAN\Troubleshooting\DiagnosticRunStore::OPTION_NAME,
		\RAN\WordPress\CoreSelfUpdateCheck::OPTION_NAME,
		\RAN\WordPress\WordPressUpdaterLock::OWNER_OPTION,
		\RAN\Admin\GitHubSupplierNotice::OPTION,
	);

	private const USER_META_KEYS = array(
		DevelopmentSafetyNoticeController::USER_META_KEY,
		CoreSelfUpdateDevelopmentNotice::USER_META_KEY,
		CredentialExpiryNotice::USER_META_KEY,
		DeploymentAdminPresenter::USER_META_KEY,
		FeedbackFlash::USER_META_KEY,
		SignedAdminInteractionFlow::MESSAGE_META_KEY,
	);

	private const UPDATER_OPTION_PREFIX = 'ran_wp_gh_op_v1_';

	/** Per-identity offer maps in WordPress's update transients; `checked` and `last_checked` stay intact. */
	private const UPDATE_TRANSIENT_MAPS = array( 'response', 'no_update', 'ran_wp_release_updater_metadata_offers' );

	private const UPDATE_TRANSIENT_CAS_ATTEMPTS = 3;

	private object $database;
	private ?string $verified_table_prefix = null;
	private ?int $lower_case_table_names   = null;

	public function __construct(
		private readonly SecretsFile $secrets,
		private readonly TemporaryDebugCapture $debug_capture,
		private readonly WpConfigSecretsPathWriter $config_writer,
		?object $database = null
	) {
		global $wpdb;

		$this->database = $database ?? $wpdb;
	}

	public function remove(): void {
		$this->assert_exact_converted_site_scope();

		$sidecar_path = $this->secrets->path();
		$config_path  = null === $sidecar_path
			? $this->loaded_wp_config_path_for_retry()
			: $this->loaded_wp_config_path();

		$owned_definition = false;
		$this->assert_cleanup_capabilities();
		if ( null !== $config_path ) {
			if ( null !== $sidecar_path ) {

				$owned_definition = $this->config_writer->assert_owned_definition_removable( $config_path, $sidecar_path );
				if ( function_exists( 'is_multisite' ) && is_multisite() && ! $owned_definition ) {
					throw new RuntimeException( 'Booster could not verify the converted installation configuration ownership.' );
				}
			}
			$this->assert_wp_config_lock_removable( $config_path );
		}
		$this->secrets->assert_managed_storage_deletable();

		$this->debug_capture->assert_managed_storage_deletable();
		$this->assert_no_recorded_custody();

		$this->debug_capture->delete_managed_storage();
		$this->secrets->delete_managed_storage();
		$this->clear_scheduled_work();
		$this->clear_updater_state();
		$this->clear_user_metadata();
		$this->delete_options();
		$this->drop_tables();

		if ( null !== $config_path ) {
			if ( $owned_definition && null !== $sidecar_path ) {
				// Recovery can retarget the definition to an operator-restored directory.
				$this->config_writer->remove_owned_definition( $config_path, $sidecar_path );
			}
			$this->remove_wp_config_lock( $config_path );
		}
	}

	/** A read-only snapshot; it does not exclude work that begins after this check. */
	private function assert_no_recorded_custody(): void {
		$database = $this->database;
		if ( ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection ) || ! isset( $database->options ) || ! is_string( $database->options ) || '' === $database->options ) {
			throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
		}
		$options = $database->prepare(
			'SELECT option_name FROM %i WHERE BINARY option_name = BINARY %s',
			$database->options,
			Database::VERSION_OPTION
		);
		$rows    = $this->custody_rows( $database, $options );
		$present = array();
		foreach ( $rows as $row ) {
			$name = $row->option_name ?? null;
			if ( Database::VERSION_OPTION !== $name || isset( $present[ $name ] ) ) {
				throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
			}
			$present[ $name ] = true;
		}
		$suppress_errors      = method_exists( $database, 'suppress_errors' ) ? $database->suppress_errors( ... ) : null;
		$previous_suppression = $suppress_errors?->__invoke( true );
		try {
			$mode_rows = $this->custody_rows( $database, 'SELECT @@lower_case_table_names AS lower_case_table_names' );
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
		} finally {
			$suppress_errors?->__invoke( $previous_suppression );
		}
		$value = $mode_rows[0]->lower_case_table_names ?? null;
		if ( 1 !== count( $mode_rows ) || ! in_array( $value, array( 0, 1, 2, '0', '1', '2' ), true ) ) {
			throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
		}

		$mode                         = (int) $value;
		$this->lower_case_table_names = $mode;
		$table                        = $this->verified_table_prefix . 'ran_booster_deployment_attempts';
		$query                        = $database->prepare(
			2 === $mode
				? 'SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND CAST(LOWER(TABLE_NAME) AS BINARY) = CAST(%s AS BINARY)'
				: 'SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(%s AS BINARY)',
			0 === $mode ? $table : strtolower( $table )
		);
		$found                        = $this->custody_rows( $database, $query );
		if ( array() === $found ) {
			if ( array() !== $present ) {
				throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
			}
			return;
		}
		if ( 1 !== count( $found ) || ! $this->table_name_matches_mode( $table, $found[0]->table_name ?? null, $mode ) ) {
			throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
		}
		$query = $database->prepare( "SELECT id FROM %i WHERE state IS NULL OR BINARY state NOT IN (BINARY 'succeeded', BINARY 'failed', BINARY 'needs_attention') OR (BINARY state = BINARY 'needs_attention' AND (resolved_at IS NULL OR resolved_by IS NULL)) LIMIT 1", $table );
		if ( array() !== $this->custody_rows( $database, $query ) ) {
			throw new RuntimeException( 'Booster has unfinished work that must be resolved before cleanup.' );
		}
	}

	private function table_name_matches_mode( string $expected, mixed $actual, int $mode ): bool {
		if ( ! is_string( $actual ) ) {
			return false;
		}

		return match ( $mode ) {
			0 => hash_equals( $expected, $actual ),
			1 => hash_equals( strtolower( $expected ), $actual ),
			2 => 0 === strcasecmp( $expected, $actual ),
			default => false,
		};
	}

	/** @return list<object> */
	private function custody_rows( \wpdb|SchemaConnection $database, mixed $query ): array {
		if ( ! is_string( $query ) ) {
			throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
		}
		$read_error           = static fn (): string => (string) $database->last_error;
		$database->last_error = '';
		if ( $database instanceof \wpdb || property_exists( $database, 'last_result' ) ) {
			$read_result           = static fn (): mixed => $database->last_result;
			$database->last_result = null;
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative prepared read; cleanup must distinguish cancelled queries and errors from empty results.
			$result = $database->query( $query );
			$rows   = $read_result();
			if ( false === $result || ! is_array( $rows ) || ( is_int( $result ) && count( $rows ) !== $result ) || '' !== $read_error() ) {
				throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
			}
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative prepared read; cleanup must distinguish absence from errors.
			$rows = $database->get_results( $query );
			if ( ! is_array( $rows ) || '' !== $read_error() ) {
				throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
			}
		}
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) ) {
				throw new RuntimeException( 'Booster could not verify recorded work before cleanup.' );
			}
		}
		return array_values( $rows );
	}

	protected function clear_scheduled_work(): void {
		if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
			throw new RuntimeException( 'Booster scheduled work could not be removed.' );
		}
		if ( false === wp_clear_scheduled_hook( WordPressWorkerWakeup::HOOK, array() ) ) {
			throw new RuntimeException( 'Booster scheduled work could not be removed.' );
		}
	}

	protected function clear_updater_state(): void {
		$database = $this->database;
		if ( ! function_exists( 'delete_option' )
			|| ! $this->has_update_transient_storage()
			|| ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection )
			|| ! isset( $database->options )
			|| ! is_string( $database->options )
			|| '' === $database->options
		) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		$targets = $this->owned_updater_targets();

		foreach ( $targets['options'] as $option ) {
			delete_option( $option );
			if ( ! $this->option_is_absent( $option ) ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
		}

		$this->prune_update_transient( 'update_plugins', $targets['plugin'] );
		$this->prune_update_transient( 'update_themes', $targets['theme'] );
	}

	/** Bypass WordPress option caches after deletion, including their negative cache. */
	private function option_is_absent( string $option ): bool {
		$database = $this->database;
		if ( ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection ) || ! isset( $database->options ) || ! is_string( $database->options ) || '' === $database->options ) {
			return false;
		}
		try {
			$query = $database->prepare( 'SELECT option_name FROM %i WHERE BINARY option_name = BINARY %s LIMIT 1', $database->options, $option );
			return array() === $this->custody_rows( $database, $query );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @return array{plugin: list<string>, theme: list<string>, options: list<string>} */
	private function owned_updater_targets(): array {
		$plugin_targets = array( 'ran-booster/ran-booster.php' );
		if ( defined( 'WP_UNINSTALL_PLUGIN' ) && is_string( constant( 'WP_UNINSTALL_PLUGIN' ) ) && '' !== constant( 'WP_UNINSTALL_PLUGIN' ) ) {
			$plugin_targets[] = str_replace( '\\', '/', constant( 'WP_UNINSTALL_PLUGIN' ) );
		}
		if ( function_exists( 'plugin_basename' ) ) {
			$basename = plugin_basename( dirname( __DIR__, 2 ) . '/ran-booster.php' );
			if ( is_string( $basename ) && '' !== $basename ) {
				$plugin_targets[] = str_replace( '\\', '/', $basename );
			}
		}
		foreach ( Booster::extension_declarations( false ) as $extension ) {
			if ( is_string( $extension['plugin'] ?? null ) && '' !== $extension['plugin'] ) {
				$plugin_targets[] = $extension['plugin'];
			}
		}

		$plugin_targets = array_values( array_unique( $plugin_targets ) );
		$options        = array();
		foreach ( $plugin_targets as $identifier ) {
			$options = array_merge( $options, $this->plugin_authority_options( $identifier, null ) );
		}

		$managed = $this->managed_release_targets();

		return array(
			'plugin'  => array_values( array_unique( array_merge( $plugin_targets, $managed['plugin'] ) ) ),
			'theme'   => array_values( array_unique( $managed['theme'] ) ),
			'options' => array_values( array_unique( array_merge( $options, $managed['options'] ) ) ),
		);
	}

	/**
	 * Derive exact legacy updater authority option keys for a verified Booster-owned plugin target.
	 *
	 * @return list<string>
	 */
	private function plugin_authority_options( string $identifier, ?ManagedReleaseConfiguration $configuration ): array {
		$normalized = trim( str_replace( '\\', '/', $identifier ), '/' );
		$directory  = dirname( $normalized );
		$file       = basename( $normalized );
		$options    = array();
		if ( '' !== $directory && '.' !== $directory && '' !== $file ) {
			$options[] = $this->package_updater_authority_option( 'plugin', $directory, $file );
		}
		if ( null !== $configuration && '' !== $file ) {
			$options[] = $this->package_updater_authority_option( 'plugin', $configuration->package_root(), $file );
		}

		return array_values( array_unique( $options ) );
	}

	/**
	 * Derive exact legacy updater authority option keys for a verified Booster-owned theme target.
	 *
	 * @return list<string>
	 */
	private function theme_authority_options( string $stylesheet, ?ManagedReleaseConfiguration $configuration ): array {
		$normalized = trim( str_replace( '\\', '/', $stylesheet ), '/' );
		$options    = array();
		if ( '' !== $normalized && ! str_contains( $normalized, '/' ) ) {
			$options[] = $this->package_updater_authority_option( 'theme', $normalized, 'style.css' );
		}
		if ( null !== $configuration ) {
			$options[] = $this->package_updater_authority_option( 'theme', $configuration->package_root(), 'style.css' );
		}

		return array_values( array_unique( $options ) );
	}

	private function package_updater_authority_option( string $type, string $directory, string $file ): string {
		$target = implode( "\0", array( $type, $directory, $file ) );

		return self::UPDATER_OPTION_PREFIX . substr( hash( 'sha256', $target ), 0, 32 );
	}

	private function has_update_transient_storage(): bool {
		if ( $this->using_external_object_cache() ) {
			return function_exists( 'wp_cache_get' ) && function_exists( 'wp_cache_set' );
		}

		if ( ! function_exists( 'maybe_serialize' ) || ! function_exists( 'maybe_unserialize' ) ) {
			return false;
		}
		$database = $this->database;
		if ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection ) {
			return false;
		}
		if ( $this->is_multisite_scope() ) {
			return function_exists( 'get_current_network_id' )
				&& isset( $database->sitemeta )
				&& is_string( $database->sitemeta )
				&& '' !== $database->sitemeta;
		}

		return isset( $database->options )
			&& is_string( $database->options )
			&& '' !== $database->options;
	}

	private function using_external_object_cache(): bool {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	private function is_multisite_scope(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}

	/**
	 * Read the authoritative stored update transient directly from external cache (forced) or database
	 * without running option, site-option, or transient read filters.
	 *
	 * @return array{found: bool, value: mixed, raw: ?string}
	 */
	private function read_authoritative_update_transient( string $transient_name ): array {
		if ( $this->using_external_object_cache() ) {
			if ( ! function_exists( 'wp_cache_get' ) ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			$found = false;
			$value = wp_cache_get( $transient_name, 'site-transient', true, $found );

			return array(
				'found' => true === $found,
				'value' => $value,
				'raw'   => null,
			);
		}

		$database = $this->database;
		if ( ! function_exists( 'maybe_unserialize' )
			|| ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection )
		) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		$option_name = '_site_transient_' . $transient_name;
		if ( $this->is_multisite_scope() ) {
			if ( ! function_exists( 'get_current_network_id' )
				|| ! isset( $database->sitemeta )
				|| ! is_string( $database->sitemeta )
				|| '' === $database->sitemeta
			) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			$rows = $this->custody_rows(
				$database,
				$database->prepare(
					'SELECT meta_value FROM %i WHERE site_id = %d AND meta_key = %s AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY) LIMIT 1',
					$database->sitemeta,
					get_current_network_id(),
					$option_name,
					$option_name
				)
			);
			if ( array() === $rows ) {
				return array(
					'found' => false,
					'value' => false,
					'raw'   => null,
				);
			}
			$raw = $rows[0]->meta_value ?? null;
		} else {
			if ( ! isset( $database->options )
				|| ! is_string( $database->options )
				|| '' === $database->options
			) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			$rows = $this->custody_rows(
				$database,
				$database->prepare(
					'SELECT option_value FROM %i WHERE option_name = %s AND CAST(option_name AS BINARY) = CAST(%s AS BINARY) LIMIT 1',
					$database->options,
					$option_name,
					$option_name
				)
			);
			if ( array() === $rows ) {
				return array(
					'found' => false,
					'value' => false,
					'raw'   => null,
				);
			}
			$raw = $rows[0]->option_value ?? null;
		}

		return array(
			'found' => true,
			'value' => is_string( $raw ) ? maybe_unserialize( $raw ) : false,
			'raw'   => is_string( $raw ) ? $raw : null,
		);
	}

	/**
	 * Persist the pruned update transient directly to the database using an exact binary CAS
	 * predicate against the previously read raw bytes, never deleting the shared entry.
	 *
	 * @return bool True when the CAS update matched and updated the row; false on CAS mismatch.
	 */
	private function write_authoritative_db_update_transient( string $transient_name, object $value, string $expected_raw ): bool {
		$database = $this->database;
		if ( ! function_exists( 'maybe_serialize' )
			|| ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection )
		) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		$option_name = '_site_transient_' . $transient_name;
		$serialized  = maybe_serialize( $value );
		if ( ! is_string( $serialized ) ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		$read_error           = static fn (): string => (string) $database->last_error;
		$database->last_error = '';
		if ( $this->is_multisite_scope() ) {
			if ( ! function_exists( 'get_current_network_id' )
				|| ! isset( $database->sitemeta )
				|| ! is_string( $database->sitemeta )
				|| '' === $database->sitemeta
			) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			$network_id = get_current_network_id();
			$query      = $database->prepare(
				'UPDATE %i SET meta_value = %s WHERE site_id = %d AND meta_key = %s AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY) AND CAST(meta_value AS BINARY) = CAST(%s AS BINARY) LIMIT 1',
				$database->sitemeta,
				$serialized,
				$network_id,
				$option_name,
				$option_name,
				$expected_raw
			);
			if ( ! is_string( $query ) ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative CAS update bypasses option/transient filters and protects concurrent standalone offers; caches are invalidated immediately below.
			$updated = $database->query( $query );
			if ( false === $updated || '' !== $read_error() ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			if ( 0 === $updated ) {
				return false;
			}
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $network_id . ':' . $option_name, 'site-options' );
				wp_cache_delete( $network_id . ':notoptions', 'site-options' );
				wp_cache_delete( $transient_name, 'site-transient' );
			}

			return true;
		}

		if ( ! isset( $database->options )
			|| ! is_string( $database->options )
			|| '' === $database->options
		) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}
		$query = $database->prepare(
			'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_name AS BINARY) = CAST(%s AS BINARY) AND CAST(option_value AS BINARY) = CAST(%s AS BINARY) LIMIT 1',
			$database->options,
			$serialized,
			$option_name,
			$option_name,
			$expected_raw
		);
		if ( ! is_string( $query ) ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authoritative CAS update bypasses option/transient filters and protects concurrent standalone offers; caches are invalidated immediately below.
		$updated = $database->query( $query );
		if ( false === $updated || '' !== $read_error() ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}
		if ( 0 === $updated ) {
			return false;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option_name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}

		return true;
	}

	/**
	 * Prune only verified Booster-owned keys from the authoritative WordPress update transient
	 * without ever deleting the shared transient on write failure or overwriting concurrent writes.
	 *
	 * @param list<string> $targets
	 */
	private function prune_update_transient( string $transient_name, array $targets ): void {
		if ( array() === $targets ) {
			return;
		}

		if ( $this->using_external_object_cache() ) {
			$this->prune_external_cache_update_transient( $transient_name, $targets );

			return;
		}

		for ( $attempt = 0; $attempt < self::UPDATE_TRANSIENT_CAS_ATTEMPTS; ++$attempt ) {
			try {
				$snapshot = $this->read_authoritative_update_transient( $transient_name );
			} catch ( \Throwable ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			if ( ! $snapshot['found'] || ! is_object( $snapshot['value'] ) || null === $snapshot['raw'] ) {
				return;
			}

			$copy = $this->prune_transient_object( $snapshot['value'], $targets );
			if ( null === $copy ) {
				return;
			}

			try {
				$updated = $this->write_authoritative_db_update_transient( $transient_name, $copy, $snapshot['raw'] );
			} catch ( \Throwable ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			if ( ! $updated ) {
				continue;
			}

			try {
				$verified = $this->read_authoritative_update_transient( $transient_name );
			} catch ( \Throwable ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			if ( is_object( $verified['value'] ) && $this->transient_has_any_target( $verified['value'], $targets ) ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}

			return;
		}

		throw new RuntimeException( 'Booster updater state could not be removed.' );
	}

	/** @param list<string> $targets */
	private function prune_external_cache_update_transient( string $transient_name, array $targets ): void {
		try {
			$snapshot = $this->read_authoritative_update_transient( $transient_name );
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}
		if ( ! $snapshot['found'] || ! is_object( $snapshot['value'] ) ) {
			return;
		}

		$copy = $this->prune_transient_object( $snapshot['value'], $targets );
		if ( null === $copy ) {
			return;
		}

		try {
			if ( ! function_exists( 'wp_cache_set' )
				|| true !== wp_cache_set( $transient_name, $copy, 'site-transient', 0 )
			) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			$verified = $this->read_authoritative_update_transient( $transient_name );
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}
		if ( ! $verified['found'] || ! is_object( $verified['value'] ) || $this->transient_has_any_target( $verified['value'], $targets ) ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}
	}

	/**
	 * Clone the transient and remove only verified Booster targets, returning null when unchanged.
	 *
	 * @param list<string> $targets
	 */
	private function prune_transient_object( object $transient, array $targets ): ?object {
		$copy    = clone $transient;
		$changed = false;
		foreach ( self::UPDATE_TRANSIENT_MAPS as $map ) {
			if ( ! isset( $copy->{$map} ) || ! is_array( $copy->{$map} ) ) {
				continue;
			}
			foreach ( $targets as $target ) {
				if ( array_key_exists( $target, $copy->{$map} ) ) {
					unset( $copy->{$map}[ $target ] );
					$changed = true;
				}
			}
		}

		return $changed ? $copy : null;
	}

	/** @param list<string> $targets */
	private function transient_has_any_target( object $transient, array $targets ): bool {
		foreach ( self::UPDATE_TRANSIENT_MAPS as $map ) {
			if ( ! isset( $transient->{$map} ) || ! is_array( $transient->{$map} ) ) {
				continue;
			}
			foreach ( $targets as $target ) {
				if ( array_key_exists( $target, $transient->{$map} ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/** @return array{plugin: list<string>, theme: list<string>, options: list<string>} */
	private function managed_release_targets(): array {
		$empty    = array(
			'plugin'  => array(),
			'theme'   => array(),
			'options' => array(),
		);
		$database = $this->database;
		if ( null === $this->verified_table_prefix
			|| null === $this->lower_case_table_names
			|| ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection )
		) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		$table = $this->verified_table_prefix . 'ran_booster_packages';
		$mode  = $this->lower_case_table_names;
		try {
			$exists_query = $database->prepare(
				2 === $mode
					? 'SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND CAST(LOWER(TABLE_NAME) AS BINARY) = CAST(%s AS BINARY)'
					: 'SELECT TABLE_NAME AS table_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(%s AS BINARY)',
				0 === $mode ? $table : strtolower( $table )
			);
			$found        = $this->custody_rows( $database, $exists_query );
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		if ( array() === $found ) {
			return $empty;
		}
		if ( 1 !== count( $found ) || ! $this->table_name_matches_mode( $table, $found[0]->table_name ?? null, $mode ) ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		try {
			$rows = $this->custody_rows(
				$database,
				$database->prepare(
					'SELECT package_type, package, release_configuration FROM %i WHERE source = %s',
					$table,
					PackageSource::RELEASE_ASSET->value
				)
			);
		} catch ( \Throwable ) {
			throw new RuntimeException( 'Booster updater state could not be removed.' );
		}

		$targets = $empty;
		foreach ( $rows as $row ) {
			$type    = $row->package_type ?? null;
			$package = $row->package ?? null;
			if ( ! is_string( $package ) || '' === $package ) {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
			$configuration = null;
			$raw_config    = $row->release_configuration ?? null;
			if ( is_string( $raw_config ) && '' !== $raw_config ) {
				try {
					$configuration = ManagedReleaseConfiguration::from_json( $raw_config );
				// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fall back to the installed identifier when damaged configuration JSON is encountered during uninstall.
				} catch ( \InvalidArgumentException ) {
					// Damaged configuration must not trap uninstall when the installed package identifier is valid.
				}
			}
			if ( 1 === $type || '1' === $type ) {
				$targets['plugin'][] = $package;
				$targets['options']  = array_merge( $targets['options'], $this->plugin_authority_options( $package, $configuration ) );
			} elseif ( 2 === $type || '2' === $type ) {
				$targets['theme'][] = $package;
				$targets['options'] = array_merge( $targets['options'], $this->theme_authority_options( $package, $configuration ) );
			} else {
				throw new RuntimeException( 'Booster updater state could not be removed.' );
			}
		}

		return $targets;
	}

	protected function clear_user_metadata(): void {
		if ( ! function_exists( 'delete_metadata' ) ) {
			throw new RuntimeException( 'Booster user notices could not be removed.' );
		}

		foreach ( self::USER_META_KEYS as $meta_key ) {
			delete_metadata( 'user', 0, $meta_key, '', true );
			if ( ! $this->user_meta_is_absent( $meta_key ) ) {
				throw new RuntimeException( 'Booster user notices could not be removed.' );
			}
		}
	}

	/** Bypass WordPress metadata caches after deletion to distinguish absence from write errors. */
	private function user_meta_is_absent( string $meta_key ): bool {
		$database = $this->database;
		if ( ( ! $database instanceof \wpdb && ! $database instanceof SchemaConnection )
			|| ! isset( $database->usermeta )
			|| ! is_string( $database->usermeta )
			|| '' === $database->usermeta
		) {
			return false;
		}
		try {
			$query = $database->prepare(
				'SELECT umeta_id FROM %i WHERE meta_key = %s AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY) LIMIT 1',
				$database->usermeta,
				$meta_key,
				$meta_key
			);
			return array() === $this->custody_rows( $database, $query );
		} catch ( \Throwable ) {
			return false;
		}
	}

	protected function drop_tables(): void {
		if ( null === $this->verified_table_prefix
			|| ! method_exists( $this->database, 'prepare' )
			|| ! method_exists( $this->database, 'query' )
		) {
			throw new RuntimeException( 'Booster tables could not be removed.' );
		}

		foreach (
			array(
				$this->verified_table_prefix . 'ran_booster_packages',
				$this->verified_table_prefix . 'ran_booster_deployment_attempts',
				$this->verified_table_prefix . \RAN\Activity\ActivityStore::TABLE_SUFFIX,
			) as $table
		) {
			$query = $this->database->prepare( 'DROP TABLE IF EXISTS %i', $table );
			if ( false === $this->database->query( $query ) ) {
				throw new RuntimeException( 'Booster tables could not be removed.' );
			}
		}
	}

	protected function delete_options(): void {
		if ( ! function_exists( 'delete_option' ) ) {
			throw new RuntimeException( 'Booster options could not be removed.' );
		}

		foreach ( array_values( array_unique( self::OPTION_NAMES ) ) as $option ) {
			delete_option( $option );
			if ( ! $this->option_is_absent( $option ) ) {
				throw new RuntimeException( 'Booster options could not be removed.' );
			}
		}
	}

	private function assert_exact_converted_site_scope(): void {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return;
		}

		if ( ! function_exists( 'get_current_blog_id' )
			|| ! function_exists( 'get_main_site_id' )
			|| get_current_blog_id() !== get_main_site_id()
			|| ! isset( $this->database->prefix, $this->database->base_prefix )
			|| ! isset( $this->database->options )
			|| ! is_string( $this->database->prefix )
			|| ! is_string( $this->database->base_prefix )
			|| ! is_string( $this->database->options )
			|| '' === $this->database->prefix
			|| ! hash_equals( $this->database->base_prefix, $this->database->prefix )
			|| ! hash_equals( $this->database->base_prefix . 'options', $this->database->options )
		) {
			throw new RuntimeException( 'Booster could not verify the converted installation cleanup scope.' );
		}
	}

	private function assert_cleanup_capabilities(): void {
		if ( ! function_exists( 'wp_clear_scheduled_hook' )
			|| ! function_exists( 'delete_option' )
			|| ! function_exists( 'get_option' )
			|| ! $this->has_update_transient_storage()
			|| ! function_exists( 'delete_metadata' )
			|| ! isset( $this->database->prefix, $this->database->usermeta )
			|| ! is_string( $this->database->prefix )
			|| '' === $this->database->prefix
			|| ! is_string( $this->database->usermeta )
			|| '' === $this->database->usermeta
			|| ! method_exists( $this->database, 'prepare' )
			|| ! method_exists( $this->database, 'query' )
		) {
			throw new RuntimeException( 'Booster could not verify the local cleanup capabilities.' );
		}

		$this->verified_table_prefix = $this->database->prefix;
	}

	protected function loaded_wp_config_path(): string {
		$root = $this->canonical_directory( defined( 'ABSPATH' ) && is_string( constant( 'ABSPATH' ) ) ? ABSPATH : '' );
		if ( null === $root ) {
			throw new RuntimeException( 'The loaded WordPress configuration could not be verified.' );
		}

		$supported = array();
		$in_root   = $this->canonical_regular_file( $root . '/wp-config.php' );
		if ( null !== $in_root ) {
			$supported[] = $in_root;
		}

		$parent = dirname( $root );
		if ( ! is_file( $parent . '/wp-settings.php' ) ) {
			$above_root = $this->canonical_regular_file( $parent . '/wp-config.php' );
			if ( null !== $above_root ) {
				$supported[] = $above_root;
			}
		}

		$loaded = array();
		foreach ( get_included_files() as $included ) {
			if ( 'wp-config.php' !== basename( $included ) ) {
				continue;
			}
			$canonical = $this->canonical_regular_file( $included );
			if ( null === $canonical ) {
				throw new RuntimeException( 'The loaded WordPress configuration could not be verified.' );
			}
			$loaded[] = $canonical;
		}

		$supported = array_values( array_unique( $supported ) );
		$loaded    = array_values( array_unique( $loaded ) );
		if ( array() === $loaded
			&& 1 === count( $supported )
			&& defined( 'WP_CLI' )
			&& true === WP_CLI
		) {
			return $supported[0];
		}
		if ( 1 !== count( $loaded ) || ! in_array( $loaded[0], $supported, true ) ) {
			throw new RuntimeException( 'The loaded WordPress configuration could not be verified.' );
		}

		return $loaded[0];
	}

	private function loaded_wp_config_path_for_retry(): ?string {
		try {
			return $this->loaded_wp_config_path();
		} catch ( \Throwable ) {
			return null;
		}
	}

	private function remove_wp_config_lock( string $config_path ): void {
		$lock_path = $config_path . '.ran-booster.lock';
		if ( ! file_exists( $lock_path ) && ! is_link( $lock_path ) ) {
			return;
		}

		$this->assert_wp_config_lock_removable( $config_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the exact configuration lock after native type, link count, mode, size and ownership verification.
		if ( ! unlink( $lock_path ) ) {
			throw new RuntimeException( 'The Booster WordPress configuration lock could not be removed safely.' );
		}
	}

	private function assert_wp_config_lock_removable( string $config_path ): void {
		$lock_path = $config_path . '.ran-booster.lock';
		if ( ! file_exists( $lock_path ) && ! is_link( $lock_path ) ) {
			return;
		}

		$stat = lstat( $lock_path );
		if ( is_link( $lock_path )
			|| false === $stat
			|| 0100000 !== ( $stat['mode'] & 0170000 )
			|| 1 !== $stat['nlink']
			|| 0600 !== ( $stat['mode'] & 0777 )
			|| 0 !== $stat['size']
			|| ! function_exists( 'posix_geteuid' )
			|| posix_geteuid() !== $stat['uid']
		) {
			throw new RuntimeException( 'The Booster WordPress configuration lock could not be removed safely.' );
		}
	}

	private function canonical_directory( string $path ): ?string {
		if ( '' === trim( $path ) || ! stream_is_local( $path ) ) {
			return null;
		}
		$real = realpath( $path );

		return false !== $real && is_dir( $real ) ? rtrim( $real, '/' ) : null;
	}

	private function canonical_regular_file( string $path ): ?string {
		if ( is_link( $path ) || ! is_file( $path ) || ! stream_is_local( $path ) ) {
			return null;
		}
		$real = realpath( $path );
		if ( false === $real || $this->normalize_path( $path ) !== $this->normalize_path( $real ) ) {
			return null;
		}

		return $real;
	}

	private function normalize_path( string $path ): string {
		return rtrim( str_replace( '\\', '/', $path ), '/' );
	}
}
