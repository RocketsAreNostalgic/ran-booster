/**
 * Phase 2 harness-owned disposable-site fixture seeders and restorers for
 * Categories 1–9 of RAN Booster's degraded-screens Playwright suite.
 *
 * Security & hygiene invariants:
 * - Every mutation requires `buildOwnedSiteCustodyEnv(runtime)` +
 *   `OWNED_SITE_CUSTODY_GUARD_PHP` + `FAIL_CLOSED_WPDB_HELPERS_PHP`.
 * - Every synthetic credential, webhook secret, and Blueprint passphrase is
 *   generated dynamically at runtime via `crypto.randomBytes` and passed
 *   strictly over `stdin` (never hardcoded, never placed in argv or env).
 * - Zero production PHP hooks or shipped file modifications.
 */

import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import {
	buildOwnedSiteCustodyEnv,
	FAIL_CLOSED_WPDB_HELPERS_PHP,
	OWNED_SITE_CUSTODY_GUARD_PHP,
} from '../helpers/harness-state.mjs';
import { wpEval, writeStubManifest } from '../helpers/session.mjs';
import {
	generateSyntheticGitHubToken,
	generateSyntheticPassphrase,
	generateSyntheticSecret,
} from './fixtures.mjs';

export const DS_P2_SLUG_PATTERN = '/\\Ae2e-ds-[a-z0-9-]+\\z/';
const BITBUCKET_EXT_SLUG_PATTERN = '/\\Aran-booster-bitbucket\\z/';
const MIGRATOR_EXT_SLUG_PATTERN = '/\\Aran-booster-wp-pusher-migrator\\z/';

function sha256File(filePath) {
	return crypto
		.createHash('sha256')
		.update(fs.readFileSync(filePath))
		.digest('hex');
}

/**
 * Seed inert active plugins under `wp-content/plugins/` that hook
 * `ran_booster_register_providers` to trigger provider clashes or failing
 * provider API signatures on a disposable site.
 *
 * @param {Object}   runtime Pinned runtime descriptor.
 * @param {Object[]} plugins List of `{ slug, name, hookBody }` descriptors.
 */
export function seedProviderTestPlugins(runtime, plugins) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$slug_pattern = '${DS_P2_SLUG_PATTERN}';
		$plugins      = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		if ( ! is_array( $plugins ) ) {
			throw new RuntimeException( 'Invalid provider test plugin specification.' );
		}
		$active = get_option( 'active_plugins', array() );
		if ( ! is_array( $active ) ) {
			$active = array();
		}
		$php_open = chr( 60 ) . '?php';
		foreach ( $plugins as $spec ) {
			$slug = (string) $spec['slug'];
			$name = (string) $spec['name'];
			$body = (string) $spec['hookBody'];
			$remove_verified_fixture_dir( $slug, $slug_pattern );
			$dir = $plugin_root . DIRECTORY_SEPARATOR . $slug;
			wp_mkdir_p( $dir );
			$real_dir = $assert_fixture_tree_safe( $dir, $slug, $slug_pattern );
			if ( null === $real_dir ) {
				throw new RuntimeException( 'Failed to create verified provider test plugin directory.' );
			}
			$code = $php_open . "\\n/*\\nPlugin Name: " . $name . "\\nVersion: 1.0.0\\n*/\\n" . $body . "\\n";
			file_put_contents( $real_dir . DIRECTORY_SEPARATOR . $slug . '.php', $code );
			$basename = $slug . '/' . $slug . '.php';
			if ( ! in_array( $basename, $active, true ) ) {
				$active[] = $basename;
			}
		}
		sort( $active );
		update_option( 'active_plugins', $active );
		delete_option( RAN\\Admin\\GitHubSupplierNotice::OPTION );
		wp_clean_plugins_cache( true );
		`,
		custodyEnv,
		{
			runtime,
			input: JSON.stringify(plugins),
		}
	);
}

/**
 * Remove inert provider test plugin directories after `active_plugins` is restored.
 *
 * @param {Object}   runtime Pinned runtime descriptor.
 * @param {string[]} slugs   Plugin slugs (`e2e-ds-*`).
 */
export function removeFixturePluginDirs(runtime, slugs) {
	if (!Array.isArray(slugs) || slugs.length === 0) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$slug_pattern = '${DS_P2_SLUG_PATTERN}';
		$slugs        = json_decode( (string) getenv( 'E2E_DS_SLUGS' ), true );
		foreach ( is_array( $slugs ) ? $slugs : array() as $slug ) {
			if ( is_string( $slug ) && '' !== $slug ) {
				$remove_verified_fixture_dir( $slug, $slug_pattern );
			}
		}
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_DS_SLUGS: JSON.stringify(slugs),
		},
		{ runtime }
	);
}

function seedInactiveExtension(
	runtime,
	{ slug, slugPattern, pluginName, version }
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$slug         = (string) getenv( 'E2E_DS_EXT_SLUG' );
		$slug_pattern = (string) getenv( 'E2E_DS_EXT_PATTERN' );
		$remove_verified_fixture_dir( $slug, $slug_pattern );
		$dir = $plugin_root . DIRECTORY_SEPARATOR . $slug;
		wp_mkdir_p( $dir );
		$real_dir = $assert_fixture_tree_safe( $dir, $slug, $slug_pattern );
		if ( null === $real_dir ) {
			throw new RuntimeException( 'Failed to create inert extension directory.' );
		}
		$php_open = chr( 60 ) . '?php';
		$name     = (string) getenv( 'E2E_DS_EXT_NAME' );
		$ver      = (string) getenv( 'E2E_DS_EXT_VERSION' );
		$header   = $php_open . "\\n/*\\nPlugin Name: " . $name . "\\nVersion: " . $ver . "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nDescription: Inert E2E extension fixture\\n*/\\n";
		file_put_contents( $real_dir . DIRECTORY_SEPARATOR . $slug . '.php', $header );
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_DS_EXT_SLUG: slug,
			E2E_DS_EXT_PATTERN: slugPattern,
			E2E_DS_EXT_NAME: pluginName,
			E2E_DS_EXT_VERSION: version,
		},
		{ runtime }
	);
}

function removeInactiveExtension(runtime, slug, slugPattern) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$remove_verified_fixture_dir( (string) getenv( 'E2E_DS_EXT_SLUG' ), (string) getenv( 'E2E_DS_EXT_PATTERN' ) );
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_DS_EXT_SLUG: slug,
			E2E_DS_EXT_PATTERN: slugPattern,
		},
		{ runtime }
	);
}

/**
 * Seed an inert inactive `ran-booster-bitbucket` plugin directory on disk so
 * Extensions renders `Incompatible` / older-version compatibility state.
 *
 * @param {Object} runtime           Pinned runtime descriptor.
 * @param {string} [version='0.0.1'] Installed plugin version header.
 */
export function seedInactiveBitbucketExtension(runtime, version = '0.0.1') {
	seedInactiveExtension(runtime, {
		slug: 'ran-booster-bitbucket',
		slugPattern: BITBUCKET_EXT_SLUG_PATTERN,
		pluginName: 'RAN Booster Bitbucket Provider',
		version,
	});
}

/**
 * Remove the inert `ran-booster-bitbucket` extension directory.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function removeInactiveBitbucketExtension(runtime) {
	removeInactiveExtension(
		runtime,
		'ran-booster-bitbucket',
		BITBUCKET_EXT_SLUG_PATTERN
	);
}

/**
 * Seed an inert inactive `ran-booster-wp-pusher-migrator` plugin directory on
 * disk so Extensions renders the compatible `Installed, inactive` state.
 *
 * @param {Object} runtime                   Pinned runtime descriptor.
 * @param {string} [version='0.1.0-beta.13'] Installed plugin version header.
 */
export function seedInactiveMigratorExtension(
	runtime,
	version = '0.1.0-beta.13'
) {
	seedInactiveExtension(runtime, {
		slug: 'ran-booster-wp-pusher-migrator',
		slugPattern: MIGRATOR_EXT_SLUG_PATTERN,
		pluginName: 'RAN Booster WP Pusher Migrator',
		version,
	});
}

/**
 * Remove the inert `ran-booster-wp-pusher-migrator` extension directory.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function removeInactiveMigratorExtension(runtime) {
	removeInactiveExtension(
		runtime,
		'ran-booster-wp-pusher-migrator',
		MIGRATOR_EXT_SLUG_PATTERN
	);
}

/**
 * Seed one or more managed or unmanaged plugin fixtures on disk and (optionally)
 * in `wp_ran_booster_packages`.
 *
 * @param {Object}   runtime  Pinned runtime descriptor.
 * @param {Object[]} fixtures Plugin fixture definitions.
 */
export function seedPluginFixtures(runtime, fixtures) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${DS_P2_SLUG_PATTERN}';
		$items        = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		if ( ! is_array( $items ) ) {
			throw new RuntimeException( 'Invalid plugin fixture specification.' );
		}
		$php_open = chr( 60 ) . '?php';
		foreach ( $items as $item ) {
			$slug      = (string) $item['slug'];
			$file      = $slug . '/' . $slug . '.php';
			$name      = (string) ( $item['name'] ?? $slug );
			$version   = (string) ( $item['version'] ?? '1.0.0' );
			$repo      = (string) ( $item['repo'] ?? 'e2e-fixtures/' . $slug );
			$updateUri = array_key_exists( 'updateUri', $item )
				? (string) $item['updateUri']
				: 'https://github.com/' . $repo;

			$remove_verified_fixture_dir( $slug, $slug_pattern );
			$wpdb_delete_rows( $table, array( 'package' => $file ), 'Failed to clear pre-existing degraded-screens package row' );

			if ( false !== ( $item['installOnDisk'] ?? true ) ) {
				$dir = $plugin_root . DIRECTORY_SEPARATOR . $slug;
				wp_mkdir_p( $dir );
				$real_dir = $assert_fixture_tree_safe( $dir, $slug, $slug_pattern );
				if ( null === $real_dir ) {
					throw new RuntimeException( 'Failed to create verified fixture plugin directory.' );
				}
				$header = $php_open . "\\n/*\\nPlugin Name: " . $name
					. "\\nVersion: " . $version
					. "\\nRequires at least: 7.0\\nRequires PHP: 8.3"
					. ( '' !== $updateUri ? "\\nUpdate URI: " . $updateUri : '' )
					. "\\nDescription: Degraded-screens E2E fixture\\n*/\\n";
				file_put_contents( $real_dir . DIRECTORY_SEPARATOR . $slug . '.php', $header );
				if ( ! empty( $item['gitDir'] ) ) {
					wp_mkdir_p( $real_dir . DIRECTORY_SEPARATOR . '.git' );
					file_put_contents( $real_dir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD', "ref: refs/heads/main\\n" );
				}
			}

			if ( ! empty( $item['managed'] ) ) {
				$provider     = (string) ( $item['provider'] ?? 'gh' );
				$repo_id      = (string) ( $item['repoId'] ?? '920200' );
				$source       = (string) ( $item['source'] ?? 'branch' );
				$release_json = null;
				if ( 'release_asset' === $source ) {
					$channel      = (string) ( $item['channel'] ?? 'stable' );
					$release_json = ( new RAN\\WordPress\\ManagedReleaseConfiguration( $slug, $slug . '.php', $channel ) )->to_json();
				} elseif ( is_string( $item['rawReleaseConfiguration'] ?? null ) ) {
					$release_json = (string) $item['rawReleaseConfiguration'];
				}
				$adoption_token = array_key_exists( 'adoptionToken', $item )
					? $item['adoptionToken']
					: RAN\\AdoptionIdentity::create( $provider, $repo_id );
				$row = array(
					'package'                => $file,
					'repository'             => $repo,
					'branch'                 => (string) ( $item['branch'] ?? ( 'release_asset' === $source ? '' : 'main' ) ),
					'package_type'           => 1,
					'deployment_policy'      => (string) ( $item['policy'] ?? 'manual' ),
					'source'                 => $source,
					'source_revision'        => (int) ( $item['sourceRevision'] ?? 1 ),
					'provider'               => $provider,
					'provider_repository_id' => $repo_id,
					'adoption_token'         => $adoption_token,
					'private'                => ! empty( $item['private'] ) ? 1 : 0,
					'credential_id'          => is_string( $item['credentialId'] ?? null ) && '' !== $item['credentialId'] ? $item['credentialId'] : null,
					'subdirectory'           => is_string( $item['subdirectory'] ?? null ) && '' !== $item['subdirectory'] ? $item['subdirectory'] : null,
					'release_configuration'  => $release_json,
				);
				$wpdb_insert_row( $table, $row, 'Failed to insert degraded-screens managed plugin row' );
			}
		}
		wp_clean_plugins_cache( true );
		`,
		custodyEnv,
		{
			runtime,
			input: JSON.stringify(fixtures),
		}
	);
}

/**
 * Clean up managed/unmanaged plugin fixtures (disk dirs + DB package rows).
 *
 * @param {Object}   runtime Pinned runtime descriptor.
 * @param {string[]} slugs   Plugin slugs (`e2e-ds-*`).
 */
export function cleanupPluginFixtures(runtime, slugs) {
	if (!Array.isArray(slugs) || slugs.length === 0) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${DS_P2_SLUG_PATTERN}';
		$slugs        = json_decode( (string) getenv( 'E2E_DS_SLUGS' ), true );
		foreach ( is_array( $slugs ) ? $slugs : array() as $slug ) {
			if ( ! is_string( $slug ) || '' === $slug ) {
				continue;
			}
			$remove_verified_fixture_dir( $slug, $slug_pattern );
			$wpdb_delete_rows( $table, array( 'package' => $slug . '/' . $slug . '.php' ), 'Failed to delete degraded-screens package row' );
		}
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_DS_SLUGS: JSON.stringify(slugs),
		},
		{ runtime }
	);
}

/**
 * Provision Booster's real default encrypted storage via `SecretsStorageProvisioner`,
 * then optionally save one or more GitHub credentials and/or webhook secrets
 * using dynamically generated runtime tokens (never hardcoded!).
 *
 * @param {Object}   runtime               Pinned runtime descriptor.
 * @param {Object}   [options]             Optional credentials and webhook secrets to seed.
 * @param {Object[]} [options.credentials] List of `{ label, kind, owner, manualExpiresOn? }`.
 * @param {Object[]} [options.webhooks]    List of `{ label, scope, target, authorityId?, origin? }`.
 * @return {{ configuredPath: string, credentialIds: string[], webhookIds: string[] }} Seeded IDs and storage file path.
 */
export function provisionStorageAndSecrets(
	runtime,
	{ credentials = [], webhooks = [] } = {}
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const enrichedCredentials = credentials.map((cred) => ({
		...cred,
		secret: generateSyntheticGitHubToken(cred.kind || 'fine-grained'),
	}));
	const enrichedWebhooks = webhooks.map((hook) => ({
		...hook,
		secret: generateSyntheticSecret(24),
	}));

	const raw = wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$payload = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		if ( ! is_array( $payload ) ) {
			throw new RuntimeException( 'Invalid storage seed payload.' );
		}
		$gh_code  = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
		$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
		$policies->register(
			$gh_code,
			new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(),
			new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy()
		);
		$secrets = new RAN\\Secrets\\SecretsFile(
			provider_policies: $policies,
			availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
		);
		$provisioner = new RAN\\Secrets\\SecretsStorageProvisioner( secrets: $secrets );
		$configured  = $provisioner->configuration_facts();
		if ( null === $configured ) {
			$base = dirname( $site_root ) . DIRECTORY_SEPARATOR . '.ran-booster';
			if ( ! is_dir( $base ) ) {
				if ( ! mkdir( $base, 0700, false ) ) {
					throw new RuntimeException( 'Failed to create verified .ran-booster base directory.' );
				}
				chmod( $base, 0700 );
			}
			$leaf = $base . DIRECTORY_SEPARATOR . bin2hex( random_bytes( 16 ) );
			if ( ! mkdir( $leaf, 0700, false ) ) {
				throw new RuntimeException( 'Failed to create verified storage leaf directory.' );
			}
			chmod( $leaf, 0700 );
			$configured_path = $leaf . DIRECTORY_SEPARATOR . 'ran-booster-store.json';
			$writer          = new RAN\\Secrets\\WpConfigSecretsPathWriter();
			$writer->write( $site_root . DIRECTORY_SEPARATOR . 'wp-config.php', $configured_path );
			$secrets->bind_provisioned_path( $configured_path );
		} else {
			$configured_path = (string) $configured['path'];
		}

		$credential_ids = array();
		$observations   = new RAN\\Admin\\CredentialExpiryObservationStore();
		$observations->read_material_tags_with( $secrets->credential_material_tag( ... ) );
		foreach ( $payload['credentials'] ?? array() as $cred ) {
			$kind   = (string) ( $cred['kind'] ?? 'fine-grained' );
			$config = 'classic' === $kind ? array() : array( 'owner' => (string) ( $cred['owner'] ?? 'e2e-fixtures' ) );
			$id     = $secrets->save_credential(
				$gh_code,
				null,
				array(
					'label'         => (string) $cred['label'],
					'kind'          => $kind,
					'configuration' => $config,
				),
				(string) $cred['secret']
			);
			if ( is_string( $cred['manualExpiresOn'] ?? null ) && '' !== $cred['manualExpiresOn'] ) {
				$observations->set_manual_expiry( 'gh', $id, (string) $cred['manualExpiresOn'] );
			}
			$credential_ids[] = $id;
		}

		$webhook_ids = array();
		foreach ( $payload['webhooks'] ?? array() as $hook ) {
			$id = $secrets->save_webhook(
				$gh_code,
				null,
				array(
					'label'        => (string) $hook['label'],
					'scope'        => (string) ( $hook['scope'] ?? 'repository' ),
					'target'       => (string) ( $hook['target'] ?? '' ),
					'authority_id' => (string) ( $hook['authorityId'] ?? '' ),
					'origin'       => (string) ( $hook['origin'] ?? 'manual' ),
				),
				(string) $hook['secret']
			);
			$webhook_ids[] = $id;
		}

		echo wp_json_encode( array(
			'configuredPath' => (string) $configured_path,
			'credentialIds'  => $credential_ids,
			'webhookIds'     => $webhook_ids,
		) );
		`,
		custodyEnv,
		{
			runtime,
			input: JSON.stringify({
				credentials: enrichedCredentials,
				webhooks: enrichedWebhooks,
			}),
		}
	);
	return JSON.parse(raw);
}

/**
 * Create a sibling empty leaf directory under `<dirname(site_root)>/.ran-booster/`
 * and retarget Booster's owned `wp-config.php` storage constant to that empty
 * leaf while leaving the original authenticated leaf and DB key intact, so
 * Settings -> Secure credential storage offers `Reconnect existing storage`.
 *
 * @param {Object} runtime     Pinned runtime descriptor.
 * @param {string} currentFile Original provisioned `ran-booster-store.json` path.
 * @return {{ originalLeafDir: string, emptyLeafDir: string }} Leaf directories for verified cleanup.
 */
export function retargetToEmptySiblingStorageLeaf(runtime, currentFile) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const raw = wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$current_file = (string) getenv( 'E2E_DS_CURRENT_FILE' );
		$orig_leaf    = dirname( $current_file );
		$base         = dirname( $orig_leaf );
		if ( '.ran-booster' !== basename( $base ) || ! str_starts_with( (string) realpath( $base ), $expected_scratch . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Refusing sibling leaf creation outside verified scratch .ran-booster directory.' );
		}
		$empty_leaf = $base . DIRECTORY_SEPARATOR . bin2hex( random_bytes( 16 ) );
		if ( ! mkdir( $empty_leaf, 0700, false ) ) {
			throw new RuntimeException( 'Failed to create sibling empty storage leaf.' );
		}
		chmod( $empty_leaf, 0700 );
		$replacement_file = $empty_leaf . DIRECTORY_SEPARATOR . 'ran-booster-store.json';
		$writer           = new RAN\\Secrets\\WpConfigSecretsPathWriter();
		$writer->retarget_owned_definition( $site_root . DIRECTORY_SEPARATOR . 'wp-config.php', $current_file, $replacement_file );
		echo wp_json_encode( array(
			'originalLeafDir' => realpath( $orig_leaf ),
			'emptyLeafDir'    => realpath( $empty_leaf ),
		) );
		`,
		{
			...custodyEnv,
			E2E_DS_CURRENT_FILE: currentFile,
		},
		{ runtime }
	);
	return JSON.parse(raw);
}

/**
 * Remove a verified storage leaf directory inside `<scratchDir>/.ran-booster/`.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @param {string} leafDir Canonical leaf directory path.
 */
export function removeVerifiedStorageLeaf(runtime, leafDir) {
	if (!leafDir) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$leaf      = (string) getenv( 'E2E_DS_LEAF_DIR' );
		$real_leaf = realpath( $leaf );
		$base      = dirname( $site_root ) . DIRECTORY_SEPARATOR . '.ran-booster';
		$real_base = realpath( $base );
		if ( false === $real_leaf || false === $real_base || is_link( $leaf )
			|| ! str_starts_with( $real_leaf, $real_base . DIRECTORY_SEPARATOR )
			|| ! str_starts_with( $real_leaf, $expected_scratch . DIRECTORY_SEPARATOR ) ) {
			return;
		}
		foreach ( array( 'ran-booster-store.json', 'ran-booster-store.json.lock' ) as $name ) {
			$entry = $real_leaf . DIRECTORY_SEPARATOR . $name;
			if ( is_file( $entry ) && ! is_link( $entry ) ) {
				unlink( $entry );
			}
		}
		if ( is_dir( $real_leaf ) ) {
			@rmdir( $real_leaf );
		}
		`,
		{
			...custodyEnv,
			E2E_DS_LEAF_DIR: leafDir,
		},
		{ runtime }
	);
}

/**
 * Seed a single invalid package row in `wp_ran_booster_packages` so
 * Troubleshooting -> Installation flags `Managed Plugins & Themes` as `Incomplete`.
 *
 * @param {Object} runtime                                Pinned runtime descriptor.
 * @param {string} [pkg='e2e-ds-invalid-row/invalid.php'] Package column value.
 */
export function seedInvalidPackageInventoryRow(
	runtime,
	pkg = 'e2e-ds-invalid-row/invalid.php'
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table = ran_booster_table_name();
		$pkg   = (string) getenv( 'E2E_DS_INVALID_PKG' );
		$wpdb_delete_rows( $table, array( 'package' => $pkg ), 'Failed to clear invalid inventory row' );
		$wpdb_insert_row(
			$table,
			array(
				'package'                => $pkg,
				'repository'             => 'not a valid repo locator!!!',
				'branch'                 => '',
				'package_type'           => 1,
				'deployment_policy'      => 'invalid',
				'source'                 => 'branch',
				'source_revision'        => 1,
				'provider'               => 'gh',
				'provider_repository_id' => '',
				'adoption_token'         => null,
				'private'                => 0,
			),
			'Failed to insert invalid package inventory row'
		);
		`,
		{
			...custodyEnv,
			E2E_DS_INVALID_PKG: pkg,
		},
		{ runtime }
	);
}

/**
 * Delete a seeded invalid package row from `wp_ran_booster_packages`.
 *
 * @param {Object} runtime                                Pinned runtime descriptor.
 * @param {string} [pkg='e2e-ds-invalid-row/invalid.php'] Package column value.
 */
export function cleanupInvalidPackageInventoryRow(
	runtime,
	pkg = 'e2e-ds-invalid-row/invalid.php'
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table = ran_booster_table_name();
		$pkg   = (string) getenv( 'E2E_DS_INVALID_PKG' );
		$wpdb_delete_rows( $table, array( 'package' => $pkg ), 'Failed to delete invalid inventory row' );
		`,
		{
			...custodyEnv,
			E2E_DS_INVALID_PKG: pkg,
		},
		{ runtime }
	);
}

/**
 * Seed 101 valid managed-package DB rows (`e2e-ds-bulk-001`..`101`) so
 * Troubleshooting -> Installation renders the `> 100` package inventory warning.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function seedOverflowPackageInventoryRows(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table = ran_booster_table_name();
		$wpdb_exec_mutation(
			"DELETE FROM {$table} WHERE package LIKE 'e2e-ds-bulk-%'",
			'Failed to clear pre-existing overflow inventory rows'
		);
		$values = array();
		for ( $i = 1; $i <= 101; $i++ ) {
			$slug   = sprintf( 'e2e-ds-bulk-%03d', $i );
			$pkg    = $slug . '/' . $slug . '.php';
			$repo   = 'e2e-fixtures/' . $slug;
			$repoid = (string) ( 925000 + $i );
			$token  = RAN\\AdoptionIdentity::create( 'gh', $repoid );
			$values[] = $wpdb->prepare(
				'(%s, %s, %s, 1, %s, %s, 1, %s, %s, %s, 0)',
				$pkg,
				$repo,
				'main',
				'manual',
				'branch',
				'gh',
				$repoid,
				$token
			);
		}
		$sql = "INSERT INTO {$table} (package, repository, branch, package_type, deployment_policy, source, source_revision, provider, provider_repository_id, adoption_token, private) VALUES " . implode( ', ', $values );
		$wpdb_exec_mutation( $sql, 'Failed to bulk insert 101 overflow inventory rows' );
		`,
		custodyEnv,
		{ runtime }
	);
}

/**
 * Remove all `e2e-ds-bulk-*` overflow inventory rows.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function cleanupOverflowPackageInventoryRows(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table = ran_booster_table_name();
		$wpdb_exec_mutation(
			"DELETE FROM {$table} WHERE package LIKE 'e2e-ds-bulk-%'",
			'Failed to delete overflow inventory rows'
		);
		`,
		custodyEnv,
		{ runtime }
	);
}

/**
 * Seed a deployment attempt row in `wp_ran_booster_deployment_attempts`
 * (e.g., stalled running worker >30m, held `needs_attention`, or `failed`).
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @param {Object} spec    Attempt fields.
 * @return {{ id: number, correlationId: string }} Inserted attempt identifiers.
 */
export function seedDeploymentAttempt(runtime, spec) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const correlationId = crypto.randomBytes(16).toString('hex');
	const raw = wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table     = RAN\\Storage\\Database::attempt_table_name();
		$pkg_table = ran_booster_table_name();
		$spec      = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		$pkg_file  = (string) $spec['slug'] . '/' . (string) $spec['slug'] . '.php';
		$row_token = $wpdb->get_var( $wpdb->prepare( "SELECT adoption_token FROM {$pkg_table} WHERE package = %s", $pkg_file ) );
		$adoption  = is_string( $row_token ) && '' !== $row_token ? $row_token : null;
		$request   = new RAN\\Deployment\\DeploymentRequest(
			repository: (string) $spec['repo'],
			credential_id: null,
			is_private: false,
			configured_branch: 'main',
			package_slug: (string) $spec['slug'],
			subdirectory: null,
			deployment_policy: RAN\\Deployment\\DeploymentPolicy::AUTOMATIC,
			initiating_user_id: null,
			installed_identifier: null !== $adoption ? $pkg_file : null,
			adoption_token: $adoption
		);
		$request_json = $request->to_json();
		$created_at  = gmdate( 'Y-m-d H:i:s', time() - (int) ( $spec['ageSeconds'] ?? 60 ) );
		$finished_at = ! empty( $spec['finished'] ) ? gmdate( 'Y-m-d H:i:s', time() - 30 ) : null;
		$mutation_at = ! empty( $spec['mutationStarted'] ) ? $created_at : null;
		$source          = (string) ( $spec['source'] ?? 'webhook' );
		$delivery_id     = 'webhook' === $source ? 'e2e-ds-' . (string) $spec['correlationId'] : null;
		$delivery_digest = 'webhook' === $source ? hash( 'sha256', (string) $spec['correlationId'] ) : null;
		$wpdb_insert_row(
			$table,
			array(
				'correlation_id'          => (string) $spec['correlationId'],
				'source'                  => $source,
				'operation'               => (string) ( $spec['operation'] ?? 'update' ),
				'package_type'            => 'plugin',
				'package_slug'            => (string) $spec['slug'],
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'provider'                => 'gh',
				'provider_repository_id'  => (string) $spec['repoId'],
				'requested_ref'           => 'main',
				'resolved_ref'            => str_repeat( 'a', 40 ),
				'delivery_id'             => $delivery_id,
				'delivery_digest'         => $delivery_digest,
				'state'                   => (string) $spec['state'],
				'mutation_started_at'     => $mutation_at,
				'outcome_code'            => $spec['outcomeCode'] ?? null,
				'request_json'            => $request_json,
				'created_at'              => $created_at,
				'finished_at'             => $finished_at,
				'resolved_at'             => null,
				'resolved_by'             => null,
			),
			'Failed to insert degraded-screens deployment attempt'
		);
		$inserted_id  = (int) $wpdb->insert_id;
		$inserted_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $inserted_id ) );
		if ( ! is_object( $inserted_row ) ) {
			throw new RuntimeException( 'Inserted deployment attempt row could not be read back.' );
		}
		RAN\\Deployment\\DeploymentAttempt::from_database( $inserted_row );
		echo wp_json_encode( array(
			'id'            => $inserted_id,
			'correlationId' => (string) $spec['correlationId'],
		) );
		`,
		custodyEnv,
		{
			runtime,
			input: JSON.stringify({ ...spec, correlationId }),
		}
	);
	return JSON.parse(raw);
}

/**
 * Delete seeded deployment attempts by correlation ID.
 *
 * @param {Object}   runtime        Pinned runtime descriptor.
 * @param {string[]} correlationIds Correlation IDs to delete.
 */
export function cleanupDeploymentAttempts(runtime, correlationIds) {
	if (!Array.isArray(correlationIds) || correlationIds.length === 0) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table = RAN\\Storage\\Database::attempt_table_name();
		$ids   = json_decode( (string) getenv( 'E2E_DS_CORRELATIONS' ), true );
		foreach ( is_array( $ids ) ? $ids : array() as $cid ) {
			if ( is_string( $cid ) && '' !== $cid ) {
				$wpdb_delete_rows( $table, array( 'correlation_id' => $cid ), 'Failed to delete degraded-screens deployment attempt' );
			}
		}
		`,
		{
			...custodyEnv,
			E2E_DS_CORRELATIONS: JSON.stringify(correlationIds),
		},
		{ runtime }
	);
}

/**
 * Install a temporary test-only MU-plugin inside the disposable harness site's
 * `wp-content/mu-plugins/` directory and return its safe filename for cleanup.
 *
 * @param {Object} runtime  Pinned runtime descriptor.
 * @param {string} filename Safe filename (`e2e-ds-*.php`).
 * @param {string} phpBody  PHP code (without opening tag).
 */
export function installTemporaryMuPlugin(runtime, filename, phpBody) {
	if (!/^e2e-ds-[a-z0-9-]+\.php$/.test(filename)) {
		throw new Error(`Invalid temporary MU-plugin filename: ${filename}`);
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$mu_dir   = $content_root . DIRECTORY_SEPARATOR . 'mu-plugins';
		wp_mkdir_p( $mu_dir );
		$filename = (string) getenv( 'E2E_DS_MU_FILE' );
		if ( 1 !== preg_match( '/\\Ae2e-ds-[a-z0-9-]+\\.php\\z/', $filename ) ) {
			throw new RuntimeException( 'Refusing invalid MU-plugin filename.' );
		}
		$target   = $mu_dir . DIRECTORY_SEPARATOR . $filename;
		$php_open = chr( 60 ) . '?php';
		file_put_contents( $target, $php_open . "\\n" . (string) file_get_contents( 'php://stdin' ) . "\\n" );
		`,
		{
			...custodyEnv,
			E2E_DS_MU_FILE: filename,
		},
		{
			runtime,
			input: phpBody,
		}
	);
}

/**
 * Remove a temporary test-only MU-plugin from `wp-content/mu-plugins/`.
 *
 * @param {Object} runtime  Pinned runtime descriptor.
 * @param {string} filename Safe filename (`e2e-ds-*.php`).
 */
export function removeTemporaryMuPlugin(runtime, filename) {
	if (!/^e2e-ds-[a-z0-9-]+\.php$/.test(filename)) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$filename = (string) getenv( 'E2E_DS_MU_FILE' );
		$target   = $content_root . DIRECTORY_SEPARATOR . 'mu-plugins' . DIRECTORY_SEPARATOR . $filename;
		if ( is_file( $target ) && ! is_link( $target ) ) {
			unlink( $target );
		}
		`,
		{
			...custodyEnv,
			E2E_DS_MU_FILE: filename,
		},
		{ runtime }
	);
}

/**
 * Build a plugin ZIP archive inside `runtime.fixturesDir` and return its path,
 * byte size, and SHA-256 digest.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @param {Object} spec    ZIP builder specification.
 * @return {{ zipPath: string, size: number, sha256: string }} Built ZIP metadata.
 */
export function createFixturePluginZip(runtime, spec) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const zipPath = path.join(runtime.fixturesDir, spec.zipFilename);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$spec     = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		$zip_path = (string) $spec['zipPath'];
		if ( file_exists( $zip_path ) ) {
			unlink( $zip_path );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Failed to create fixture ZIP.' );
		}
		$php_open = chr( 60 ) . '?php';
		if ( ! empty( $spec['rawEntryContent'] ) ) {
			$zip->addFromString( (string) $spec['rawEntryPath'], (string) $spec['rawEntryContent'] );
		} else {
			$root   = (string) ( $spec['rootDir'] ?? $spec['slug'] );
			$entry  = (string) ( $spec['entryPath'] ?? ( $root . '/' . $spec['slug'] . '.php' ) );
			$header = $php_open . "\\n/*\\nPlugin Name: " . (string) $spec['name']
				. "\\nVersion: " . (string) ( $spec['version'] ?? '1.0.0' )
				. "\\nRequires at least: 7.0\\nRequires PHP: 8.3"
				. ( ! empty( $spec['updateUri'] ) ? "\\nUpdate URI: " . (string) $spec['updateUri'] : '' )
				. "\\nDescription: Degraded-screens E2E fixture\\n*/\\n";
			$zip->addFromString( $entry, $header );
		}
		$zip->close();
		`,
		custodyEnv,
		{
			runtime,
			input: JSON.stringify({ ...spec, zipPath }),
		}
	);
	const stat = fs.statSync(zipPath);
	return {
		zipPath,
		size: stat.size,
		sha256: sha256File(zipPath),
	};
}

/**
 * Create a sealed (password-protected) or unsealed Blueprint ZIP via Booster's
 * `BlueprintArchive`, plus an optional corrupt non-ZIP file, using dynamically
 * generated runtime passphrases (never hardcoded!).
 *
 * @param {Object}   runtime                Pinned runtime descriptor.
 * @param {Object}   options                Blueprint creation options.
 * @param {string}   options.filename       Blueprint ZIP filename inside `runtime.fixturesDir`.
 * @param {Object[]} options.packages       Array of package specs for `BlueprintPackage`.
 * @param {boolean}  [options.sealed=false] Whether to seal with an ephemeral runtime passphrase.
 * @return {{ zipPath: string, passphrase: string | null, wrongPassphrase: string | null }} Written Blueprint path & ephemeral passphrases.
 */
export function createBlueprintFixture(
	runtime,
	{ filename, packages, sealed = false }
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const zipPath = path.join(runtime.fixturesDir, filename);
	const passphrase = sealed ? generateSyntheticPassphrase() : null;
	const wrongPassphrase = sealed ? generateSyntheticPassphrase() : null;
	const sealToken = sealed
		? generateSyntheticGitHubToken('fine-grained')
		: null;

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$spec     = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		$zip_path = (string) $spec['zipPath'];
		$records  = array();
		foreach ( $spec['packages'] as $pkg ) {
			$release_config = null;
			if ( 'release_asset' === ( $pkg['source'] ?? 'branch' ) ) {
				$release_config = new RAN\\WordPress\\ManagedReleaseConfiguration(
					(string) $pkg['packageRoot'],
					(string) $pkg['metadataFile'],
					(string) ( $pkg['channel'] ?? 'stable' )
				);
			}
			$records[] = new RAN\\Portability\\BlueprintPackage(
				(string) ( $pkg['type'] ?? 'plugin' ),
				(string) $pkg['identifier'],
				(string) $pkg['displayName'],
				(string) ( $pkg['provider'] ?? 'gh' ),
				(string) $pkg['repoId'],
				(string) $pkg['repo'],
				null === $release_config ? (string) ( $pkg['branch'] ?? 'main' ) : '',
				null === $release_config ? ( $pkg['subdirectory'] ?? null ) : null,
				$release_config
			);
		}
		$credentials = array();
		if ( is_string( $spec['sealToken'] ?? null ) && '' !== $spec['sealToken'] && array() !== $records ) {
			$credentials[] = new RAN\\Portability\\BlueprintCredential(
				'gh',
				'E2E Sealed Blueprint Credential',
				'fine-grained',
				array( 'owner' => 'e2e-fixtures' ),
				(string) $spec['sealToken'],
				array(
					array(
						'type'       => $records[0]->type,
						'identifier' => $records[0]->identifier,
					),
				)
			);
		}
		$blueprint = new RAN\\Portability\\PackageBlueprint( $records, $credentials );
		$pass      = is_string( $spec['passphrase'] ?? null ) && '' !== $spec['passphrase'] ? (string) $spec['passphrase'] : null;
		( new RAN\\Portability\\BlueprintArchive() )->write_to( $zip_path, $blueprint, $pass );
		`,
		custodyEnv,
		{
			runtime,
			input: JSON.stringify({ zipPath, packages, passphrase, sealToken }),
		}
	);

	return {
		zipPath,
		passphrase,
		wrongPassphrase,
	};
}

/**
 * Write a minimal corrupt non-ZIP file inside `runtime.fixturesDir` for
 * Transporter corrupt-archive validation testing.
 *
 * @param {Object} runtime  Pinned runtime descriptor.
 * @param {string} filename Target filename inside `runtime.fixturesDir`.
 * @return {string} Written file path.
 */
export function createCorruptBlueprintFile(runtime, filename) {
	const filePath = path.join(runtime.fixturesDir, filename);
	fs.writeFileSync(filePath, 'NOT-A-VALID-BLUEPRINT-ZIP-ARCHIVE\n', 'utf8');
	return filePath;
}

/**
 * Write a stub manifest containing a standard healthy GitHub user plus any
 * repository definitions required by a Phase 2 scenario.
 *
 * @param {Object} runtime      Pinned runtime descriptor.
 * @param {Object} repositories Repository map keyed by `owner/repo`.
 * @param {Object} [overrides]  Optional top-level manifest overrides (`user`, `hooks_state_file`, etc.).
 */
export function writeDegradedStubManifest(
	runtime,
	repositories = {},
	overrides = {}
) {
	writeStubManifest(
		{
			user: {
				login: 'e2e-bot',
				fixture: 'degraded-screens-github-user',
				status: 200,
			},
			repositories,
			...overrides,
		},
		runtime
	);
}

/**
 * Provision a healthy encrypted secrets directory under `<scratch>/.ran-booster/`
 * WITHOUT writing a `wp-config.php` literal, so defining
 * `RAN_BOOSTER_ENCRYPTED_SECRETS_DIR` via the dynamic constants bridge yields
 * `storage_healthy` with `path_source = 'unknown'` (triggering the direct-PHP
 * server-cron storage warning `#ran-booster-storage-cli-cron-warning`).
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @return {{ leafDir: string, filePath: string }} Created storage paths for constants bridge & cleanup.
 */
export function provisionUnknownSourceStorage(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const token = generateSyntheticGitHubToken('fine-grained');
	const raw = wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$token = (string) file_get_contents( 'php://stdin' );
		$base  = dirname( $site_root ) . DIRECTORY_SEPARATOR . '.ran-booster';
		if ( ! is_dir( $base ) ) {
			if ( ! mkdir( $base, 0700, false ) ) {
				throw new RuntimeException( 'Failed to create verified .ran-booster base directory.' );
			}
			chmod( $base, 0700 );
		}
		$leaf = $base . DIRECTORY_SEPARATOR . bin2hex( random_bytes( 16 ) );
		if ( ! mkdir( $leaf, 0700, false ) ) {
			throw new RuntimeException( 'Failed to create verified storage leaf directory.' );
		}
		chmod( $leaf, 0700 );
		$file_path = $leaf . DIRECTORY_SEPARATOR . 'ran-booster-store.json';
		$gh_code   = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
		$policies  = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
		$policies->register(
			$gh_code,
			new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(),
			new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy()
		);
		$secrets = new RAN\\Secrets\\SecretsFile(
			provider_policies: $policies,
			availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
		);
		$secrets->bind_provisioned_path( $file_path );
		$secrets->save_credential(
			$gh_code,
			null,
			array(
				'label'         => 'E2E Cron Warning Cred',
				'kind'          => 'fine-grained',
				'configuration' => array( 'owner' => 'e2e-fixtures' ),
			),
			$token
		);
		echo wp_json_encode( array(
			'leafDir'  => realpath( $leaf ),
			'filePath' => realpath( $file_path ),
		) );
		`,
		custodyEnv,
		{
			runtime,
			input: token,
		}
	);
	return JSON.parse(raw);
}

/**
 * Overwrite a verified encrypted storage file inside `<scratchDir>/.ran-booster/`
 * with a non-authentic payload while keeping mode `0600` and the DB encryption
 * key intact, triggering `storage_authentication_failed` (distinct from
 * `storage_key_missing`).
 *
 * @param {Object} runtime  Pinned runtime descriptor.
 * @param {string} filePath Absolute path to `ran-booster-store.json`.
 */
export function corruptVerifiedStorageFile(runtime, filePath) {
	if (!filePath) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$file      = (string) getenv( 'E2E_DS_STORAGE_FILE' );
		$real_file = realpath( $file );
		$real_base = realpath( dirname( $site_root ) . DIRECTORY_SEPARATOR . '.ran-booster' );
		if ( false === $real_file || false === $real_base || is_link( $file )
			|| 'ran-booster-store.json' !== basename( $real_file )
			|| ! str_starts_with( $real_file, $real_base . DIRECTORY_SEPARATOR )
			|| ! str_starts_with( $real_file, $expected_scratch . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Refusing write outside verified .ran-booster storage file.' );
		}
		if ( false === file_put_contents( $real_file, '{"corrupted":true}' ) ) {
			throw new RuntimeException( 'Failed to corrupt verified storage file.' );
		}
		chmod( $real_file, 0600 );
		`,
		{
			...custodyEnv,
			E2E_DS_STORAGE_FILE: filePath,
		},
		{ runtime }
	);
}

/**
 * Seed a canonical WordPress.org `update_plugins` site transient entry for an
 * unmanaged fixture plugin so Connect recognises it as WordPress.org-listed
 * (Branch-only connect warning from #2331/#2337). Also records every currently
 * installed plugin in `$record->checked` so `refresh_install_update_record()`
 * does not trigger an outbound `wp_update_plugins()` refresh.
 *
 * @param {Object} runtime           Pinned runtime descriptor.
 * @param {string} slug              Plugin folder slug (`e2e-ds-*`).
 * @param {string} [version='1.0.0'] Installed plugin version.
 */
export function seedWordPressOrgUpdateTransient(
	runtime,
	slug,
	version = '1.0.0'
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_clean_plugins_cache( true );
		$slug    = (string) getenv( 'E2E_DS_WPORG_SLUG' );
		$version = (string) getenv( 'E2E_DS_WPORG_VER' );
		$plugin  = $slug . '/' . $slug . '.php';
		$record  = get_site_transient( 'update_plugins' );
		if ( ! is_object( $record ) ) {
			$record = new stdClass();
		}
		$record->last_checked = time();
		if ( ! is_array( $record->response ?? null ) ) {
			$record->response = array();
		}
		if ( ! is_array( $record->no_update ?? null ) ) {
			$record->no_update = array();
		}
		if ( ! is_array( $record->checked ?? null ) ) {
			$record->checked = array();
		}
		foreach ( get_plugins() as $installed_file => $installed_data ) {
			$record->checked[ (string) $installed_file ] = (string) ( $installed_data['Version'] ?? '' );
		}
		$record->checked[ $plugin ]   = $version;
		$record->no_update[ $plugin ] = (object) array(
			'id'          => 'w.org/plugins/' . $slug,
			'slug'        => $slug,
			'plugin'      => $plugin,
			'new_version' => $version,
			'url'         => 'https://wordpress.org/plugins/' . $slug . '/',
			'package'     => 'https://downloads.wordpress.org/plugin/' . $slug . '.' . $version . '.zip',
		);
		set_site_transient( 'update_plugins', $record );
		`,
		{
			...custodyEnv,
			E2E_DS_WPORG_SLUG: slug,
			E2E_DS_WPORG_VER: version,
		},
		{ runtime }
	);
}

/**
 * Record Booster-created repository webhook signing-secret provenance in
 * `WebhookStateStore` so subsequent Set up triggers the in-place replacement
 * path (#1814).
 *
 * @param {Object} runtime      Pinned runtime descriptor.
 * @param {string} repoId       Provider repository ID.
 * @param {string} webhookId    Saved Booster-created webhook secret profile ID.
 * @param {number} [revision=1] Stored secret revision.
 */
export function seedWebhookUpsertProvenance(
	runtime,
	repoId,
	webhookId,
	revision = 1
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$store = new RAN\\Webhook\\WebhookStateStore();
		$write = $store->record_upsert(
			'gh',
			(string) getenv( 'E2E_DS_WH_REPO_ID' ),
			(string) getenv( 'E2E_DS_WH_SECRET_ID' ),
			(int) getenv( 'E2E_DS_WH_SECRET_REV' )
		);
		if ( RAN\\Webhook\\WebhookStateStore::WRITE_FAILED === $write ) {
			throw new RuntimeException( 'Failed to record webhook upsert provenance.' );
		}
		`,
		{
			...custodyEnv,
			E2E_DS_WH_REPO_ID: repoId,
			E2E_DS_WH_SECRET_ID: webhookId,
			E2E_DS_WH_SECRET_REV: String(revision),
		},
		{ runtime }
	);
}

/**
 * Read non-secret persisted webhook secret revision, SHA-256 digest of the
 * stored secret material, and `WebhookStateStore` upsert provenance so tests
 * can assert rollback vs. retention without ever printing secret values.
 *
 * @param {Object} runtime   Pinned runtime descriptor.
 * @param {string} repoId    Provider repository ID.
 * @param {string} webhookId Saved Booster-created webhook secret profile ID.
 * @return {{ revision: number|null, secretHash: string|null, stateSecretId: string|null, stateRevision: number|null }} Persisted probe.
 */
export function readWebhookSecretProbe(runtime, repoId, webhookId) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const raw = wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$repo_id    = (string) getenv( 'E2E_DS_WH_REPO_ID' );
		$webhook_id = (string) getenv( 'E2E_DS_WH_SECRET_ID' );
		$gh_code    = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
		$policies   = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
		$policies->register(
			$gh_code,
			new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(),
			new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy()
		);
		$secrets   = new RAN\\Secrets\\SecretsFile(
			provider_policies: $policies,
			availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
		);
		$materials = $secrets->webhook_materials( $gh_code );
		$record    = $materials[ $webhook_id ] ?? null;
		$state     = ( new RAN\\Webhook\\WebhookStateStore() )->find( 'gh', $repo_id );
		echo wp_json_encode( array(
			'revision'      => is_array( $record ) && is_int( $record['revision'] ?? null ) ? $record['revision'] : null,
			'secretHash'    => is_array( $record ) && is_string( $record['secret'] ?? null ) ? hash( 'sha256', $record['secret'] ) : null,
			'stateSecretId' => is_array( $state ) && is_string( $state['created_secret_id'] ?? null ) ? $state['created_secret_id'] : null,
			'stateRevision' => is_array( $state ) && is_int( $state['created_secret_revision'] ?? null ) ? $state['created_secret_revision'] : null,
		) );
		`,
		{
			...custodyEnv,
			E2E_DS_WH_REPO_ID: repoId,
			E2E_DS_WH_SECRET_ID: webhookId,
		},
		{ runtime }
	);
	return JSON.parse(raw);
}
