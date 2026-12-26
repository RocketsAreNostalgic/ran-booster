/**
 * Harness-owned disposable-site fixture seeders, clean restorers, and
 * desktop + mobile scenario capture helpers for the degraded-screens E2E suite.
 *
 * Security & hygiene invariants:
 * - Every mutation requires `isHarnessOwnedSite(runtime)` and enforces
 *   `buildOwnedSiteCustodyEnv()` + `OWNED_SITE_CUSTODY_GUARD_PHP`.
 * - Every `wp-config.php` constant change backs up and restores `wp-config.php`
 *   verbatim via `prepareCleanHarnessStorage` / `restoreVerifiedWpConfigBackup`.
 * - Zero production hooks or shipped PHP modifications.
 */

import { expect } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	buildOwnedSiteCustodyEnv,
	FAIL_CLOSED_WPDB_HELPERS_PHP,
	OWNED_SITE_CUSTODY_GUARD_PHP,
	prepareCleanHarnessStorage,
	restoreVerifiedWpConfigBackup,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertNoPhpErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import { getScenarioDefinition } from './catalog.mjs';
import {
	DEFAULT_CONTACT_SHEET_DIR,
	recordScenarioResult,
	resolveScreenshotPath,
} from './contact-sheet.mjs';
import { isHarnessOwnedSite } from '../helpers/wp-env.mjs';

const ALLOWED_BRIDGE_CONSTANTS = new Set([
	'DISALLOW_FILE_MODS',
	'WP_ENVIRONMENT_TYPE',
	'RAN_BOOSTER_SELF_UPDATE_MODE',
	'RAN_BOOSTER_GH_TOKEN',
	'RAN_BOOSTER_GITHUB_TOKEN',
	'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR',
]);

/**
 * Fail closed when the active E2E runtime is not a fresh harness-owned
 * self-bootstrapped site, ensuring `pnpm e2e:degraded-screens` never skips
 * scenarios silently.
 *
 * @param {Object} runtime Runtime descriptor from `readRuntimeState()`.
 */
export function requireHarnessOwnedSite(runtime) {
	expect(
		isHarnessOwnedSite(runtime),
		'Degraded-screens suite requires a fresh harness-owned self-bootstrapped site (refusing silent skip).'
	).toBe(true);
}

/**
 * Generate a syntactically valid ephemeral GitHub token at runtime so zero
 * hardcoded token literals ever appear in source or Git history.
 *
 * @param {'fine-grained'|'classic'} [kind='fine-grained'] Token shape.
 * @return {string} Ephemeral synthetic token.
 */
export function generateSyntheticGitHubToken(kind = 'fine-grained') {
	const prefix =
		kind === 'classic'
			? ['ghp', ''].join('_')
			: ['github', 'pat', ''].join('_');
	return `${prefix}${crypto.randomBytes(24).toString('hex')}`;
}

/**
 * Generate an ephemeral synthetic webhook signing secret at runtime.
 *
 * @param {number} [bytes=24] Random byte length.
 * @return {string} Ephemeral hex secret.
 */
export function generateSyntheticSecret(bytes = 24) {
	return crypto.randomBytes(bytes).toString('hex');
}

/**
 * Generate a strong ephemeral Blueprint seal passphrase at runtime.
 *
 * @return {string} Ephemeral passphrase.
 */
export function generateSyntheticPassphrase() {
	return `Ds9!${crypto.randomBytes(14).toString('base64url')}`;
}

/**
 * Snapshot the provider stub manifest file so tests can restore it cleanly.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @return {{ exists: boolean, raw: string | null }} Snapshot handle.
 */
export function snapshotStubManifest(runtime) {
	if (
		!runtime?.stubManifestPath ||
		!fs.existsSync(runtime.stubManifestPath)
	) {
		return { exists: false, raw: null };
	}
	return {
		exists: true,
		raw: fs.readFileSync(runtime.stubManifestPath, 'utf8'),
	};
}

/**
 * Restore the provider stub manifest file from a snapshot.
 *
 * @param {Object}      runtime  Pinned runtime descriptor.
 * @param {Object|null} snapshot Snapshot returned by `snapshotStubManifest`.
 */
export function restoreStubManifest(runtime, snapshot) {
	if (!runtime?.stubManifestPath) {
		return;
	}
	if (snapshot?.exists && typeof snapshot.raw === 'string') {
		const tmpPath = `${runtime.stubManifestPath}.tmp`;
		fs.writeFileSync(tmpPath, snapshot.raw, 'utf8');
		fs.renameSync(tmpPath, runtime.stubManifestPath);
	} else if (fs.existsSync(runtime.stubManifestPath)) {
		fs.rmSync(runtime.stubManifestPath, { force: true });
	}
}

/**
 * Install a test-only, allowlisted JSON constants bridge in the harness-owned
 * site's `wp-config.php` once for the suite so toggling `DISALLOW_FILE_MODS` or
 * `WP_ENVIRONMENT_TYPE` between scenarios reads fresh JSON on every request and
 * never hits PHP OPcache `revalidate_freq` staleness across `php -S` workers.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @return {{ wpConfigSnapshot: Object, constantsPath: string }} Bridge handle for `setDegradedConstants` and `removeDegradedConstantsBridge`.
 */
export function installDegradedConstantsBridge(runtime) {
	const wpConfigSnapshot = prepareCleanHarnessStorage(runtime, 'ds-bridge');
	const constantsPath = path.join(
		wpConfigSnapshot.scratchDir,
		'degraded-constants.json'
	);

	try {
		fs.writeFileSync(constantsPath, '{}\n', 'utf8');
		const wpConfigContent = fs.readFileSync(
			wpConfigSnapshot.wpConfigPath,
			'utf8'
		);
		const anchor = "require_once ABSPATH . 'wp-settings.php';";
		const anchorIndex = wpConfigContent.indexOf(anchor);
		if (anchorIndex === -1) {
			throw new Error(
				'Could not locate wp-settings.php require anchor in harness wp-config.php.'
			);
		}
		const escapedPath = constantsPath
			.replace(/\\/g, '\\\\')
			.replace(/'/g, "\\'");
		const bridgeBlock = [
			'// BEGIN RAN E2E DEGRADED CONSTANTS BRIDGE',
			`if ( function_exists( 'opcache_invalidate' ) ) {`,
			`	@opcache_invalidate( __FILE__, true );`,
			'}',
			`if ( is_file( '${escapedPath}' ) ) {`,
			`	$ran_e2e_ds_raw = file_get_contents( '${escapedPath}' );`,
			`	$ran_e2e_ds_map = is_string( $ran_e2e_ds_raw ) ? json_decode( $ran_e2e_ds_raw, true ) : null;`,
			`	if ( is_array( $ran_e2e_ds_map ) ) {`,
			`		foreach ( array( 'DISALLOW_FILE_MODS', 'WP_ENVIRONMENT_TYPE', 'RAN_BOOSTER_SELF_UPDATE_MODE', 'RAN_BOOSTER_GH_TOKEN', 'RAN_BOOSTER_GITHUB_TOKEN', 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) as $ran_e2e_ds_name ) {`,
			`			if ( array_key_exists( $ran_e2e_ds_name, $ran_e2e_ds_map ) && ! defined( $ran_e2e_ds_name ) ) {`,
			`				define( $ran_e2e_ds_name, $ran_e2e_ds_map[ $ran_e2e_ds_name ] );`,
			`			}`,
			`		}`,
			`	}`,
			`	unset( $ran_e2e_ds_raw, $ran_e2e_ds_map, $ran_e2e_ds_name );`,
			'}',
			'// END RAN E2E DEGRADED CONSTANTS BRIDGE',
			'',
		].join('\n');

		const updatedContent =
			wpConfigContent.slice(0, anchorIndex) +
			bridgeBlock +
			wpConfigContent.slice(anchorIndex);
		fs.writeFileSync(wpConfigSnapshot.wpConfigPath, updatedContent, 'utf8');
	} catch (error) {
		fs.rmSync(constantsPath, { force: true });
		restoreVerifiedWpConfigBackup(wpConfigSnapshot);
		throw error;
	}

	return { wpConfigSnapshot, constantsPath };
}

/**
 * Atomically update the active allowlisted constants read by the E2E bridge.
 *
 * @param {{ constantsPath: string }}      bridge    Bridge handle from `installDegradedConstantsBridge`.
 * @param {Object<string, boolean|string>} constants Map of allowlisted constants to define (empty object clears all).
 */
export function setDegradedConstants(bridge, constants = {}) {
	if (!bridge || typeof bridge.constantsPath !== 'string') {
		throw new Error('Missing degraded-constants bridge handle.');
	}
	const filtered = {};
	for (const [name, value] of Object.entries(constants)) {
		if (!ALLOWED_BRIDGE_CONSTANTS.has(name)) {
			throw new Error(`Disallowed degraded-screens constant: ${name}`);
		}
		filtered[name] = value;
	}
	const tmpPath = `${bridge.constantsPath}.tmp`;
	fs.writeFileSync(tmpPath, `${JSON.stringify(filtered, null, 2)}\n`, 'utf8');
	fs.renameSync(tmpPath, bridge.constantsPath);
}

/**
 * Remove the temporary constants JSON file and restore `wp-config.php` verbatim.
 *
 * @param {{ wpConfigSnapshot: Object, constantsPath: string } | null} bridge Bridge handle.
 */
export function removeDegradedConstantsBridge(bridge) {
	if (!bridge) {
		return;
	}
	try {
		if (bridge.constantsPath && fs.existsSync(bridge.constantsPath)) {
			fs.rmSync(bridge.constantsPath, { force: true });
		}
	} finally {
		restoreVerifiedWpConfigBackup(bridge.wpConfigSnapshot);
	}
}

/**
 * Seed the `ran_booster_secrets_key_v1` database encryption key via Booster's
 * `SiteKeyStore` without configuring a storage path constant, triggering
 * `storage_key_present_without_path`.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function seedDatabaseEncryptionKeyWithoutPath(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		if ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) ) {
			throw new RuntimeException( 'Refusing key-without-path seed: storage path constant is configured.' );
		}
		$store = new RAN\\Secrets\\SiteKeyStore();
		$store->load_or_create();
		if ( null === $store->load( false ) ) {
			throw new RuntimeException( 'Failed to verify seeded database encryption key.' );
		}
		`,
		custodyEnv,
		{ runtime }
	);
}

/**
 * Remove `ran_booster_secrets_key_v1` on a verified harness-owned site.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function clearDatabaseEncryptionKey(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		delete_option( RAN\\Secrets\\SiteKeyStore::OPTION_NAME );
		`,
		custodyEnv,
		{ runtime }
	);
}

/**
 * Verify whether `ran_booster_secrets_key_v1` is currently present in the DB.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @return {boolean} True when a valid site key is stored.
 */
export function hasDatabaseEncryptionKey(runtime) {
	return (
		wpEval(
			`
			echo null !== ( new RAN\\Secrets\\SiteKeyStore() )->load( false ) ? '1' : '0';
			`,
			{},
			{ runtime }
		) === '1'
	);
}

const WP_PUSHER_SLUG_PATTERN = '/\\Awppusher\\z/';

/**
 * Seed an inert `wp-content/plugins/wppusher/wppusher.php` stub and add it to
 * `active_plugins` so Booster renders its persistent WP Pusher coexistence
 * conflict notice without executing any external code.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function seedWpPusherConflict(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$slug_pattern = '${WP_PUSHER_SLUG_PATTERN}';
		$remove_verified_fixture_dir( 'wppusher', $slug_pattern );
		$dir = $plugin_root . DIRECTORY_SEPARATOR . 'wppusher';
		wp_mkdir_p( $dir );
		$real_dir = $assert_fixture_tree_safe( $dir, 'wppusher', $slug_pattern );
		if ( null === $real_dir ) {
			throw new RuntimeException( 'Failed to create verified inert WP Pusher fixture directory.' );
		}
		$php_open = chr( 60 ) . '?php';
		$header   = $php_open . "\\n/*\\nPlugin Name: WP Pusher (E2E Inert Fixture)\\nVersion: 1.0.0\\nDescription: Inert fixture for coexistence notice verification.\\n*/\\n";
		file_put_contents( $real_dir . DIRECTORY_SEPARATOR . 'wppusher.php', $header );

		$active = get_option( 'active_plugins', array() );
		if ( ! is_array( $active ) ) {
			$active = array();
		}
		if ( ! in_array( 'wppusher/wppusher.php', $active, true ) ) {
			$active[] = 'wppusher/wppusher.php';
			sort( $active );
			update_option( 'active_plugins', $active );
		}
		wp_clean_plugins_cache( true );
		`,
		custodyEnv,
		{ runtime }
	);
}

/**
 * Remove the inert `wp-content/plugins/wppusher` directory after
 * `active_plugins` has been restored.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function removeWpPusherFixtureDir(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$remove_verified_fixture_dir( 'wppusher', '${WP_PUSHER_SLUG_PATTERN}' );
		wp_clean_plugins_cache( true );
		`,
		custodyEnv,
		{ runtime }
	);
}

const RESTRICTED_ROLE_SLUG = 'ran_e2e_restricted_installer';
const RESTRICTED_USERNAME = 'ran_e2e_restricted';

/**
 * Seed a disposable WordPress custom role and user with explicit capabilities
 * and a runtime-generated ephemeral password.
 *
 * @param {Object}                  runtime                         Pinned runtime descriptor.
 * @param {string}                  roleSlug                        Safe role slug (`ran_e2e_*`).
 * @param {string}                  username                        Safe username (`ran_e2e_*`).
 * @param {Object<string, boolean>} capabilities                    Capability map.
 * @param {string}                  [displayName='E2E Custom Role'] Role label.
 * @return {{ username: string, password: string, role: string, userId: number }} Seeded credentials and identifiers.
 */
export function seedCustomRoleUser(
	runtime,
	roleSlug,
	username,
	capabilities,
	displayName = 'E2E Custom Role'
) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const ephemeralPassword = crypto.randomBytes(18).toString('base64url');
	const raw = wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$role_slug    = (string) getenv( 'E2E_DS_ROLE' );
		$username     = (string) getenv( 'E2E_DS_USERNAME' );
		$display_name = (string) getenv( 'E2E_DS_ROLE_LABEL' );
		$caps         = json_decode( (string) getenv( 'E2E_DS_CAPS' ), true );
		$password     = (string) file_get_contents( 'php://stdin' );
		if ( ! is_array( $caps ) || ! str_starts_with( $role_slug, 'ran_e2e_' ) || ! str_starts_with( $username, 'ran_e2e_' ) ) {
			throw new RuntimeException( 'Refusing invalid custom E2E role/user identifiers.' );
		}
		remove_role( $role_slug );
		add_role( $role_slug, $display_name, $caps );
		$existing = get_user_by( 'login', $username );
		if ( $existing instanceof WP_User ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $existing->ID );
		}
		$user_id = wp_insert_user(
			array(
				'user_login' => $username,
				'user_pass'  => $password,
				'user_email' => $username . '@example.invalid',
				'role'       => $role_slug,
			)
		);
		if ( is_wp_error( $user_id ) || ! is_int( $user_id ) || $user_id <= 0 ) {
			throw new RuntimeException( 'Failed to create E2E custom role user.' );
		}
		echo wp_json_encode( array( 'userId' => $user_id ) );
		`,
		{
			...custodyEnv,
			E2E_DS_ROLE: roleSlug,
			E2E_DS_USERNAME: username,
			E2E_DS_ROLE_LABEL: displayName,
			E2E_DS_CAPS: JSON.stringify(capabilities),
		},
		{
			runtime,
			input: ephemeralPassword,
		}
	);
	const parsed = JSON.parse(raw);
	return {
		username,
		password: ephemeralPassword,
		role: roleSlug,
		userId: parsed.userId,
	};
}

/**
 * Remove a disposable E2E custom-role user and role.
 *
 * @param {Object} runtime  Pinned runtime descriptor.
 * @param {string} roleSlug Role slug (`ran_e2e_*`).
 * @param {string} username Username (`ran_e2e_*`).
 */
export function cleanupCustomRoleUser(runtime, roleSlug, username) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$username  = (string) getenv( 'E2E_DS_USERNAME' );
		$role_slug = (string) getenv( 'E2E_DS_ROLE' );
		$existing  = get_user_by( 'login', $username );
		if ( $existing instanceof WP_User ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $existing->ID );
		}
		remove_role( $role_slug );
		`,
		{
			...custodyEnv,
			E2E_DS_ROLE: roleSlug,
			E2E_DS_USERNAME: username,
		},
		{ runtime }
	);
}

/**
 * Seed a custom WordPress role (`manage_options` + `install_plugins` WITHOUT
 * `update_plugins`, `update_themes`, `install_themes`, or `delete_*`) and a
 * disposable user assigned to it using a fresh ephemeral password.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @return {{ username: string, password: string, role: string, userId: number }} Seeded credentials and identifiers.
 */
export function seedRestrictedInstallerUser(runtime) {
	return seedCustomRoleUser(
		runtime,
		RESTRICTED_ROLE_SLUG,
		RESTRICTED_USERNAME,
		{
			read: true,
			manage_options: true,
			install_plugins: true,
		},
		'E2E Restricted Installer'
	);
}

/**
 * Remove the disposable restricted installer user and custom role.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 */
export function cleanupRestrictedInstallerUser(runtime) {
	cleanupCustomRoleUser(runtime, RESTRICTED_ROLE_SLUG, RESTRICTED_USERNAME);
}

/**
 * Authenticate into WordPress admin as a specific user through `/wp-login.php`.
 *
 * @param {import('@playwright/test').Page} page     Active Playwright page.
 * @param {string}                          username WordPress username.
 * @param {string}                          password WordPress password.
 * @param {Object}                          runtime  Pinned runtime descriptor.
 * @return {Promise<void>} Resolves once the Booster sidebar link is visible.
 */
export async function loginAsUser(page, username, password, runtime) {
	await page.context().clearCookies();
	await page.goto(`${runtime.baseUrl}/wp-login.php`, {
		waitUntil: 'domcontentloaded',
	});
	await page.getByLabel('Username or Email Address').fill(username);
	await page.getByLabel('Password', { exact: true }).fill(password);
	await page.getByRole('button', { name: 'Log In' }).click();
	await page.waitForURL(/\/wp-admin\/?/);
	await expect(
		page
			.locator('#adminmenu')
			.getByRole('link', { name: 'Booster', exact: true })
			.first()
	).toBeVisible();
}

const DS_TRANSPORTER_SLUG_PATTERN = '/\\Ae2e-ds-[a-z0-9-]+\\z/';
export const DS_FRESH_PLUGIN = Object.freeze({
	slug: 'e2e-ds-fresh-plugin',
	name: 'E2E Degraded Fresh Plugin',
	file: 'e2e-ds-fresh-plugin/e2e-ds-fresh-plugin.php',
	repo: 'e2e-fixtures/e2e-ds-fresh-plugin',
	repoId: '920161',
	sha: 'a'.repeat(40),
});
export const DS_ADOPT_PLUGIN = Object.freeze({
	slug: 'e2e-ds-adopt-plugin',
	name: 'E2E Degraded Adopt Plugin',
	file: 'e2e-ds-adopt-plugin/e2e-ds-adopt-plugin.php',
	repo: 'e2e-fixtures/e2e-ds-adopt-plugin',
	repoId: '920162',
	sha: 'b'.repeat(40),
});

/**
 * Seed the Transporter adopt-vs-fresh-install fixture set:
 * - Pre-installs `DS_ADOPT_PLUGIN` as an unmanaged plugin on disk.
 * - Ensures `DS_FRESH_PLUGIN` is absent on disk and unmanaged in DB.
 * - Writes stub repository ZIP archives and stub manifest for both repos.
 * - Writes a canonical package-only Blueprint ZIP via `BlueprintArchive`.
 *
 * @param {Object} runtime Pinned runtime descriptor.
 * @return {{ blueprintZipPath: string, stubManifestBackup: { exists: boolean, raw: string | null }, fixtureFiles: string[] }} Fixture handles for cleanup.
 */
export function seedTransporterAdoptVsFreshFixtures(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const stubManifestBackup = fs.existsSync(runtime.stubManifestPath)
		? {
				exists: true,
				raw: fs.readFileSync(runtime.stubManifestPath, 'utf8'),
			}
		: { exists: false, raw: null };

	const freshZipPath = path.join(
		runtime.fixturesDir,
		`${DS_FRESH_PLUGIN.slug}-main.zip`
	);
	const adoptZipPath = path.join(
		runtime.fixturesDir,
		`${DS_ADOPT_PLUGIN.slug}-main.zip`
	);
	const blueprintZipPath = path.join(
		runtime.fixturesDir,
		'e2e-ds-adopt-vs-fresh-blueprint.zip'
	);

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${DS_TRANSPORTER_SLUG_PATTERN}';
		$fresh        = json_decode( (string) getenv( 'E2E_DS_FRESH' ), true );
		$adopt        = json_decode( (string) getenv( 'E2E_DS_ADOPT' ), true );
		$blueprint_zp = (string) getenv( 'E2E_DS_BLUEPRINT_ZIP' );

		$remove_verified_fixture_dir( (string) $fresh['slug'], $slug_pattern );
		$remove_verified_fixture_dir( (string) $adopt['slug'], $slug_pattern );
		foreach ( array( $fresh['file'], $adopt['file'] ) as $pkg_file ) {
			$wpdb_exec_mutation(
				$wpdb->prepare( "DELETE FROM {$table} WHERE package = %s", (string) $pkg_file ),
				'Failed to clear pre-existing degraded-screens package row'
			);
		}

		$php_open = chr( 60 ) . '?php';
		foreach ( array( $fresh, $adopt ) as $fixture ) {
			$header = $php_open . "\\n/*\\nPlugin Name: " . (string) $fixture['name']
				. "\\nVersion: 1.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. (string) $fixture['repo'] . "\\nDescription: Degraded-screens E2E fixture\\n*/\\n";

			$zip_path = (string) $fixture['zipPath'];
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create degraded-screens fixture ZIP.' );
			}
			$zip->addFromString( (string) $fixture['slug'] . '-main/' . (string) $fixture['slug'] . '.php', $header );
			$zip->close();

			if ( ! empty( $fixture['preinstall'] ) ) {
				$dir = $plugin_root . DIRECTORY_SEPARATOR . (string) $fixture['slug'];
				wp_mkdir_p( $dir );
				$real_dir = $assert_fixture_tree_safe( $dir, (string) $fixture['slug'], $slug_pattern );
				if ( null === $real_dir ) {
					throw new RuntimeException( 'Failed to create unmanaged adopt plugin fixture directory.' );
				}
				file_put_contents( $real_dir . DIRECTORY_SEPARATOR . (string) $fixture['slug'] . '.php', $header );
			}
		}

		$blueprint = new RAN\\Portability\\PackageBlueprint(
			array(
				new RAN\\Portability\\BlueprintPackage(
					'plugin',
					(string) $fresh['file'],
					(string) $fresh['name'],
					'gh',
					(string) $fresh['repoId'],
					(string) $fresh['repo'],
					'main',
					null
				),
				new RAN\\Portability\\BlueprintPackage(
					'plugin',
					(string) $adopt['file'],
					(string) $adopt['name'],
					'gh',
					(string) $adopt['repoId'],
					(string) $adopt['repo'],
					'main',
					null
				),
			),
			array()
		);
		( new RAN\\Portability\\BlueprintArchive() )->write_to( $blueprint_zp, $blueprint, null );
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_DS_FRESH: JSON.stringify({
				...DS_FRESH_PLUGIN,
				zipPath: freshZipPath,
				preinstall: false,
			}),
			E2E_DS_ADOPT: JSON.stringify({
				...DS_ADOPT_PLUGIN,
				zipPath: adoptZipPath,
				preinstall: true,
			}),
			E2E_DS_BLUEPRINT_ZIP: blueprintZipPath,
		},
		{ runtime }
	);

	writeStubManifest(
		{
			user: {
				login: 'e2e-bot',
				fixture: 'degraded-screens-github-user',
				status: 200,
			},
			repositories: {
				[DS_FRESH_PLUGIN.repo]: {
					id: Number(DS_FRESH_PLUGIN.repoId),
					name: DS_FRESH_PLUGIN.slug,
					full_name: DS_FRESH_PLUGIN.repo,
					private: false,
					default_branch: 'main',
					html_url: `https://github.com/${DS_FRESH_PLUGIN.repo}`,
					owner: { login: 'e2e-fixtures' },
					branches: {
						main: {
							sha: DS_FRESH_PLUGIN.sha,
							zip_path: freshZipPath,
							directories: [],
						},
					},
					releases: [],
				},
				[DS_ADOPT_PLUGIN.repo]: {
					id: Number(DS_ADOPT_PLUGIN.repoId),
					name: DS_ADOPT_PLUGIN.slug,
					full_name: DS_ADOPT_PLUGIN.repo,
					private: false,
					default_branch: 'main',
					html_url: `https://github.com/${DS_ADOPT_PLUGIN.repo}`,
					owner: { login: 'e2e-fixtures' },
					branches: {
						main: {
							sha: DS_ADOPT_PLUGIN.sha,
							zip_path: adoptZipPath,
							directories: [],
						},
					},
					releases: [],
				},
			},
		},
		runtime
	);

	return {
		blueprintZipPath,
		stubManifestBackup,
		fixtureFiles: [freshZipPath, adoptZipPath, blueprintZipPath],
	};
}

/**
 * Clean up all Transporter adopt-vs-fresh fixtures (plugin dirs, DB rows, ZIPs,
 * and stub manifest).
 *
 * @param {Object}      runtime Pinned runtime descriptor.
 * @param {Object|null} handle  Handle returned by `seedTransporterAdoptVsFreshFixtures`.
 */
export function cleanupTransporterAdoptVsFreshFixtures(runtime, handle) {
	if (!handle) {
		return;
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${DS_TRANSPORTER_SLUG_PATTERN}';
		$remove_verified_fixture_dir( '${DS_FRESH_PLUGIN.slug}', $slug_pattern );
		$remove_verified_fixture_dir( '${DS_ADOPT_PLUGIN.slug}', $slug_pattern );
		foreach ( array( '${DS_FRESH_PLUGIN.file}', '${DS_ADOPT_PLUGIN.file}' ) as $pkg_file ) {
			$wpdb_exec_mutation(
				$wpdb->prepare( "DELETE FROM {$table} WHERE package = %s", $pkg_file ),
				'Failed to delete degraded-screens package row'
			);
		}
		wp_clean_plugins_cache( true );
		`,
		custodyEnv,
		{ runtime }
	);

	for (const filePath of handle.fixtureFiles || []) {
		if (fs.existsSync(filePath)) {
			fs.rmSync(filePath, { force: true });
		}
	}

	if (handle.stubManifestBackup?.exists) {
		fs.writeFileSync(
			runtime.stubManifestPath,
			handle.stubManifestBackup.raw,
			'utf8'
		);
	} else if (fs.existsSync(runtime.stubManifestPath)) {
		fs.rmSync(runtime.stubManifestPath, { force: true });
	}
}

/**
 * Assert that all captured browser console errors match an expected negative
 * HTTP status & admin endpoint pattern, require every generic Chromium
 * `Failed to load resource` entry for a given status code to be paired with
 * a matching HTMX `Response Status Error Code <status> from ...<endpoint>`
 * entry, clear them from `errors.consoleErrors`, and return the filtered count
 * for `captureDegradedScenario`.
 *
 * @param {Object} errors          Tracker returned by `trackBrowserErrors`.
 * @param {string} statusPattern   Regex alternation of expected HTTP statuses (e.g. `'400|401|422'`).
 * @param {string} endpointPattern Regex fragment matching the expected wp-admin endpoint.
 * @return {number} Count of filtered expected HTTP console entries.
 */
export function filterExpectedHttpConsoleErrors(
	errors,
	statusPattern,
	endpointPattern
) {
	const loadRegex = new RegExp(
		`^Failed to load resource: the server responded with a status of (${statusPattern})(?:\\b|\\s|\\()`
	);
	const htmxRegex = new RegExp(
		`^Response Status Error Code (${statusPattern}) from (?:https?:\\/\\/[^/\\s]+)?\\/?${endpointPattern}`
	);
	const loadCounts = new Map();
	const htmxCounts = new Map();
	const unexpected = [];

	for (const msg of errors.consoleErrors) {
		const htmxMatch = htmxRegex.exec(msg);
		if (htmxMatch) {
			const status = htmxMatch[1];
			htmxCounts.set(status, (htmxCounts.get(status) ?? 0) + 1);
			continue;
		}
		const loadMatch = loadRegex.exec(msg);
		if (loadMatch) {
			const status = loadMatch[1];
			loadCounts.set(status, (loadCounts.get(status) ?? 0) + 1);
			continue;
		}
		unexpected.push(msg);
	}

	expect(unexpected).toEqual([]);
	for (const [status, count] of loadCounts.entries()) {
		const pairedCount = htmxCounts.get(status) ?? 0;
		expect(
			count,
			`Expected every HTTP ${status} "Failed to load resource" console error (${count}) to pair with an HTMX error matching /${endpointPattern}/ (saw ${pairedCount}).`
		).toBeLessThanOrEqual(pairedCount);
	}

	const filteredCount = errors.consoleErrors.length;
	errors.consoleErrors.length = 0;
	return filteredCount;
}

/**
 * Run all automated per-screen checks (zero PHP errors, zero horizontal
 * overflow, zero Axe WCAG 2.2 AA violations) and capture desktop + mobile
 * full-page screenshots into `build/degraded-screens/screenshots/`.
 *
 * @param {import('@playwright/test').Page} page                                   Active Playwright page on the target screen.
 * @param {Object}                          options                                Capture context.
 * @param {string}                          options.id                             Scenario ID from `catalog.mjs`.
 * @param {Object}                          options.errors                         Tracker returned by `trackBrowserErrors`.
 * @param {number}                          options.phpLogOffset                   Offset from `capturePhpLogOffset`.
 * @param {Object}                          options.runtime                        Pinned runtime descriptor.
 * @param {string}                          [options.outputDir]                    Optional contact sheet output directory.
 * @param {string}                          [options.knownDefect='']               Explicit pre-existing defect summary recorded into manifest.json and index.html when non-empty.
 * @param {number}                          [options.filteredExpectedHttpErrors=0] Count of expected HTTP 4xx browser console responses explicitly filtered during negative-path assertions.
 * @return {Promise<Object>} Recorded scenario entry for the HTML contact sheet.
 */
export async function captureDegradedScenario(
	page,
	{
		id,
		errors,
		phpLogOffset,
		runtime,
		outputDir = DEFAULT_CONTACT_SHEET_DIR,
		knownDefect = '',
		filteredExpectedHttpErrors = 0,
	}
) {
	const definition = getScenarioDefinition(id);
	const screenshotsDir = path.join(path.resolve(outputDir), 'screenshots');
	fs.mkdirSync(screenshotsDir, { recursive: true });

	// Desktop (1280x800) checks & full-page capture.
	await page.setViewportSize(VIEWPORTS.desktop);
	await waitForPaintSettle(page);
	await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
	await assertNoHorizontalOverflow(page, `${id} (desktop)`);
	const desktopAxe = await scanBoosterAccessibility(page, {
		journey: 'DEGRADED',
		state: `${id}-desktop`,
		media: 'default',
	});
	expect(
		desktopAxe.violationCount,
		`Expected zero Axe WCAG 2.2 AA violations on ${id} (desktop): ${JSON.stringify(desktopAxe.violations)}`
	).toBe(0);
	const desktopPaths = resolveScreenshotPath(outputDir, id, 'desktop');
	await page.screenshot({ path: desktopPaths.absolutePath, fullPage: true });

	// Mobile (390x844) checks & full-page capture.
	await page.setViewportSize(VIEWPORTS.mobile);
	await waitForPaintSettle(page);
	await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
	await assertNoHorizontalOverflow(page, `${id} (mobile)`);
	const mobileAxe = await scanBoosterAccessibility(page, {
		journey: 'DEGRADED',
		state: `${id}-mobile`,
		media: 'default',
	});
	expect(
		mobileAxe.violationCount,
		`Expected zero Axe WCAG 2.2 AA violations on ${id} (mobile): ${JSON.stringify(mobileAxe.violations)}`
	).toBe(0);
	const mobilePaths = resolveScreenshotPath(outputDir, id, 'mobile');
	await page.screenshot({ path: mobilePaths.absolutePath, fullPage: true });

	// Restore desktop viewport for any follow-up assertions.
	await page.setViewportSize(VIEWPORTS.desktop);
	await waitForPaintSettle(page);
	errors.assertClean();

	const recorded = {
		...definition,
		consoleErrors: errors.consoleErrors.length,
		pageErrors: errors.pageErrors.length,
		...(filteredExpectedHttpErrors > 0
			? { filteredExpectedHttpErrors }
			: {}),
		phpClean: true,
		...(knownDefect ? { knownDefect } : {}),
		desktop: {
			viewport: `${VIEWPORTS.desktop.width}x${VIEWPORTS.desktop.height}`,
			axeViolations: desktopAxe.violationCount,
			overflowPx: 0,
			screenshot: desktopPaths.relativePath,
		},
		mobile: {
			viewport: `${VIEWPORTS.mobile.width}x${VIEWPORTS.mobile.height}`,
			axeViolations: mobileAxe.violationCount,
			overflowPx: 0,
			screenshot: mobilePaths.relativePath,
		},
	};
	recordScenarioResult(recorded, outputDir);
	return recorded;
}
