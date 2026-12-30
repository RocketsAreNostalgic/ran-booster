/**
 * Declarative Playwright scenario runner, harness-owned disposable-site fixture
 * seeders/restorers, and desktop + mobile capture helpers for RAN Booster's
 * degraded-screens suite.
 *
 * Security & hygiene invariants:
 * - Every mutation requires `isHarnessOwnedSite(runtime)` and enforces
 *   `buildOwnedSiteCustodyEnv()` + `OWNED_SITE_CUSTODY_GUARD_PHP`
 *   (+ `FAIL_CLOSED_WPDB_HELPERS_PHP` on DB mutations).
 * - Every `wp-config.php` constant change backs up and restores `wp-config.php`
 *   verbatim via `prepareCleanHarnessStorage` / `restoreVerifiedWpConfigBackup`.
 * - Every synthetic token, webhook secret, and Blueprint passphrase is generated
 *   at runtime via `crypto.randomBytes` and passed strictly over `stdin`.
 */

import { expect } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { getAxeMode, scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertHeadingHierarchy,
	assertNoHorizontalOverflow,
	assertShellComputedParity,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	buildOwnedSiteCustodyEnv,
	cleanupActivityRows,
	FAIL_CLOSED_WPDB_HELPERS_PHP,
	fillSecretInput,
	OWNED_SITE_CUSTODY_GUARD_PHP,
	prepareCleanHarnessStorage,
	readMaxActivityId,
	restoreHarnessStorage,
	restoreOptions,
	restoreVerifiedWpConfigBackup,
	runTeardownSteps,
	snapshotOptions,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	buildReleaseAssetDescriptor,
	buildStubRepository,
	restoreStubManifest,
	sha256File,
	snapshotStubManifest,
} from '../helpers/journey-fixtures.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';
import { getScenarioDefinition } from './catalog.mjs';
import {
	DEFAULT_CONTACT_SHEET_DIR,
	loadRecordedScenarios,
	prepareContactSheetRun,
	recordScenarioResult,
	resolveScreenshotPath,
	writeContactSheet,
} from './contact-sheet.mjs';

const ALLOWED_BRIDGE_CONSTANTS = new Set([
	'DISALLOW_FILE_MODS',
	'WP_ENVIRONMENT_TYPE',
	'RAN_BOOSTER_SELF_UPDATE_MODE',
	'RAN_BOOSTER_GH_TOKEN',
	'RAN_BOOSTER_GITHUB_TOKEN',
	'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR',
]);

const DS_SLUG_PATTERN = '/\\Ae2e-ds-[a-z0-9-]+\\z/';
const INERT_PLUGINS = Object.freeze({
	wppusher: {
		slug: 'wppusher',
		slugPattern: '/\\Awppusher\\z/',
		pluginName: 'WP Pusher (E2E Inert Fixture)',
		description: 'Inert fixture for coexistence notice verification.',
		requiresHeaders: false,
		activate: true,
	},
	bitbucket: {
		slug: 'ran-booster-bitbucket',
		slugPattern: '/\\Aran-booster-bitbucket\\z/',
		pluginName: 'RAN Booster Bitbucket Provider',
		description: 'Inert E2E extension fixture',
	},
	migrator: {
		slug: 'ran-booster-wp-pusher-migrator',
		slugPattern: '/\\Aran-booster-wp-pusher-migrator\\z/',
		pluginName: 'RAN Booster WP Pusher Migrator',
		description: 'Inert E2E extension fixture',
	},
});

const dsPluginMeta = (slug, name, repoId, shaChar) =>
	Object.freeze({
		slug,
		name,
		file: `${slug}/${slug}.php`,
		repo: `e2e-fixtures/${slug}`,
		repoId,
		sha: shaChar.repeat(40),
	});

export const DS_FRESH_PLUGIN = dsPluginMeta(
	'e2e-ds-fresh-plugin',
	'E2E Degraded Fresh Plugin',
	'920161',
	'a'
);
export const DS_ADOPT_PLUGIN = dsPluginMeta(
	'e2e-ds-adopt-plugin',
	'E2E Degraded Adopt Plugin',
	'920162',
	'b'
);

export const branchPlugin = (
	slug,
	name,
	repoId,
	policy = 'manual',
	extra = {}
) => ({
	slug,
	name,
	managed: true,
	source: 'branch',
	policy,
	repoId,
	...extra,
});

export const releasePlugin = (
	slug,
	name,
	repoId,
	version,
	policy = 'manual',
	extra = {}
) => ({
	slug,
	name,
	version,
	managed: true,
	source: 'release_asset',
	channel: 'stable',
	policy,
	repoId,
	...extra,
});

export const repoWebhook = (label, slug, repoId, origin = 'manual') => ({
	label,
	scope: 'repository',
	target: `e2e-fixtures/${slug}`,
	authorityId: repoId,
	origin,
});

const SECRETS_FILE_BOOTSTRAP_PHP = `$gh_code = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy() );
$secrets = new RAN\\Secrets\\SecretsFile( provider_policies: $policies, availability: new RAN\\Secrets\\SecretsRuntimeAvailability() );`;

const CREATE_STORAGE_LEAF_PHP = `$base = dirname( $site_root ) . DIRECTORY_SEPARATOR . '.ran-booster';
if ( ! is_dir( $base ) ) { if ( ! mkdir( $base, 0700, false ) ) { throw new RuntimeException( 'Failed to create verified .ran-booster base directory.' ); } chmod( $base, 0700 ); }
$leaf = $base . DIRECTORY_SEPARATOR . bin2hex( random_bytes( 16 ) );
if ( ! mkdir( $leaf, 0700, false ) ) { throw new RuntimeException( 'Failed to create verified storage leaf directory.' ); }
chmod( $leaf, 0700 );`;

const VERIFY_STORAGE_BASE_PHP = `$real_base = realpath( dirname( $site_root ) . DIRECTORY_SEPARATOR . '.ran-booster' );
$in_verified_base = static fn( string $raw, string|false $real ): bool => false !== $real && false !== $real_base && ! is_link( $raw ) && str_starts_with( $real, $real_base . DIRECTORY_SEPARATOR ) && str_starts_with( $real, $expected_scratch . DIRECTORY_SEPARATOR );`;

const WRITE_PLUGIN_DIR_PHP = `$write_plugin_dir = static function ( string $slug, string $pat, string $body ) use ( $plugin_root, $remove_verified_fixture_dir, $assert_fixture_tree_safe ): string {
	$remove_verified_fixture_dir( $slug, $pat );
	$dir = $plugin_root . DIRECTORY_SEPARATOR . $slug; wp_mkdir_p( $dir );
	$real = $assert_fixture_tree_safe( $dir, $slug, $pat );
	if ( null === $real ) { throw new RuntimeException( 'Failed to create verified fixture plugin directory.' ); }
	file_put_contents( $real . DIRECTORY_SEPARATOR . $slug . '.php', $body );
	return $real;
};`;

function evalOwnedPhp(
	runtime,
	phpBody,
	{ env = {}, input, wpdb = false, json = false } = {}
) {
	const code = [
		OWNED_SITE_CUSTODY_GUARD_PHP,
		wpdb ? FAIL_CLOSED_WPDB_HELPERS_PHP : '',
		phpBody,
	].join('\n');
	const raw = wpEval(
		code,
		{ ...buildOwnedSiteCustodyEnv(runtime), ...env },
		input !== undefined ? { runtime, input } : { runtime }
	);
	return json ? JSON.parse(raw) : raw;
}

const requireHarnessOwnedSite = (runtime) =>
	expect(
		isHarnessOwnedSite(runtime),
		'Degraded-screens suite requires a fresh harness-owned self-bootstrapped site (refusing silent skip).'
	).toBe(true);

/**
 * Generate a syntactically valid ephemeral GitHub token at runtime.
 *
 * @param {'fine-grained'|'classic'} [kind='fine-grained'] Token shape.
 * @return {string} Ephemeral synthetic token.
 */
export const generateSyntheticGitHubToken = (kind = 'fine-grained') =>
	`${kind === 'classic' ? ['ghp', ''].join('_') : ['github', 'pat', ''].join('_')}${crypto.randomBytes(24).toString('hex')}`;

const writeDegradedStubManifest = (
	runtime,
	repositories = {},
	overrides = {}
) =>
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

function installDegradedConstantsBridge(runtime) {
	const wpConfigSnapshot = prepareCleanHarnessStorage(runtime, 'ds-bridge');
	const constantsPath = path.join(
		wpConfigSnapshot.scratchDir,
		'degraded-constants.json'
	);
	try {
		fs.writeFileSync(constantsPath, '{}\n', 'utf8');
		const content = fs.readFileSync(wpConfigSnapshot.wpConfigPath, 'utf8');
		const idx = content.indexOf(
			"require_once ABSPATH . 'wp-settings.php';"
		);
		if (idx === -1) {
			throw new Error(
				'Could not locate wp-settings.php require anchor in harness wp-config.php.'
			);
		}
		const esc = constantsPath.replace(/\\/g, '\\\\').replace(/'/g, "\\'");
		const allowed = [...ALLOWED_BRIDGE_CONSTANTS]
			.map((n) => `'${n}'`)
			.join(', ');
		const block = [
			'// BEGIN RAN E2E DEGRADED CONSTANTS BRIDGE',
			`if ( function_exists( 'opcache_invalidate' ) ) { @opcache_invalidate( __FILE__, true ); }`,
			`if ( is_file( '${esc}' ) ) { $ran_e2e_ds_raw = file_get_contents( '${esc}' ); $ran_e2e_ds_map = is_string( $ran_e2e_ds_raw ) ? json_decode( $ran_e2e_ds_raw, true ) : null; if ( is_array( $ran_e2e_ds_map ) ) { foreach ( array( ${allowed} ) as $ran_e2e_ds_name ) { if ( array_key_exists( $ran_e2e_ds_name, $ran_e2e_ds_map ) && ! defined( $ran_e2e_ds_name ) ) { define( $ran_e2e_ds_name, $ran_e2e_ds_map[ $ran_e2e_ds_name ] ); } } } unset( $ran_e2e_ds_raw, $ran_e2e_ds_map, $ran_e2e_ds_name ); }`,
			'// END RAN E2E DEGRADED CONSTANTS BRIDGE',
			'',
		].join('\n');
		fs.writeFileSync(
			wpConfigSnapshot.wpConfigPath,
			content.slice(0, idx) + block + content.slice(idx),
			'utf8'
		);
	} catch (error) {
		fs.rmSync(constantsPath, { force: true });
		restoreVerifiedWpConfigBackup(wpConfigSnapshot);
		throw error;
	}
	return { wpConfigSnapshot, constantsPath };
}

function setDegradedConstants(bridge, constants = {}) {
	if (!bridge?.constantsPath) {
		throw new Error('Missing degraded-constants bridge handle.');
	}
	const filtered = {};
	for (const [name, value] of Object.entries(constants)) {
		if (!ALLOWED_BRIDGE_CONSTANTS.has(name)) {
			throw new Error(`Disallowed degraded-screens constant: ${name}`);
		}
		filtered[name] = value;
	}
	const tmp = `${bridge.constantsPath}.tmp`;
	fs.writeFileSync(tmp, `${JSON.stringify(filtered, null, 2)}\n`, 'utf8');
	fs.renameSync(tmp, bridge.constantsPath);
}

function removeDegradedConstantsBridge(bridge) {
	if (!bridge) {
		return;
	}
	try {
		if (bridge.constantsPath) {
			fs.rmSync(bridge.constantsPath, { force: true });
		}
	} finally {
		restoreVerifiedWpConfigBackup(bridge.wpConfigSnapshot);
	}
}

export const clearDatabaseEncryptionKey = (runtime) =>
	evalOwnedPhp(
		runtime,
		`delete_option( RAN\\Secrets\\SiteKeyStore::OPTION_NAME );`
	);
export const hasDatabaseEncryptionKey = (runtime) =>
	wpEval(
		`echo null !== ( new RAN\\Secrets\\SiteKeyStore() )->load( false ) ? '1' : '0';`,
		{},
		{ runtime }
	) === '1';

const seedInertPlugin = (runtime, spec) =>
	evalOwnedPhp(
		runtime,
		`${WRITE_PLUGIN_DIR_PHP}
		$s = json_decode( (string) file_get_contents( 'php://stdin' ), true ); $slug = (string) $s['slug'];
		$req = ( $s['requiresHeaders'] ?? true ) ? "\\nRequires at least: 7.0\\nRequires PHP: 8.3" : '';
		$hdr = chr( 60 ) . "?php\\n/*\\nPlugin Name: " . (string) $s['pluginName'] . "\\nVersion: " . (string) ( $s['version'] ?? '1.0.0' ) . $req . "\\nDescription: " . (string) ( $s['description'] ?? 'Inert E2E fixture' ) . "\\n*/\\n";
		$write_plugin_dir( $slug, (string) $s['slugPattern'], $hdr );
		if ( ! empty( $s['activate'] ) ) { $a = get_option( 'active_plugins', array() ); $a = is_array( $a ) ? $a : array(); $b = $slug . '/' . $slug . '.php'; if ( ! in_array( $b, $a, true ) ) { $a[] = $b; sort( $a ); update_option( 'active_plugins', $a ); } }
		wp_clean_plugins_cache( true );`,
		{ input: JSON.stringify(spec) }
	);

const removeInertPlugin = (runtime, slug, slugPattern) =>
	evalOwnedPhp(
		runtime,
		`$remove_verified_fixture_dir( (string) getenv( 'E2E_DS_EXT_SLUG' ), (string) getenv( 'E2E_DS_EXT_PATTERN' ) ); wp_clean_plugins_cache( true );`,
		{
			env: { E2E_DS_EXT_SLUG: slug, E2E_DS_EXT_PATTERN: slugPattern },
		}
	);

const seedPluginFixtures = (runtime, fixtures) =>
	evalOwnedPhp(
		runtime,
		`${WRITE_PLUGIN_DIR_PHP}
		$table = ran_booster_table_name(); $pat = '${DS_SLUG_PATTERN}';
		$items = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		if ( ! is_array( $items ) ) { throw new RuntimeException( 'Invalid plugin fixture specification.' ); }
		foreach ( $items as $item ) {
			$slug = (string) $item['slug']; $file = $slug . '/' . $slug . '.php';
			$name = (string) ( $item['name'] ?? $slug ); $ver = (string) ( $item['version'] ?? '1.0.0' );
			$repo = (string) ( $item['repo'] ?? 'e2e-fixtures/' . $slug );
			$uri  = array_key_exists( 'updateUri', $item ) ? (string) $item['updateUri'] : 'https://github.com/' . $repo;
			$wpdb_delete_rows( $table, array( 'package' => $file ), 'Failed to clear pre-existing degraded-screens package row' );
			if ( false !== ( $item['installOnDisk'] ?? true ) ) {
				$hdr = chr( 60 ) . "?php\\n/*\\nPlugin Name: {$name}\\nVersion: {$ver}\\nRequires at least: 7.0\\nRequires PHP: 8.3" . ( '' !== $uri ? "\\nUpdate URI: {$uri}" : '' ) . "\\nDescription: Degraded-screens E2E fixture\\n*/\\n";
				$real = $write_plugin_dir( $slug, $pat, $hdr );
				if ( ! empty( $item['gitDir'] ) ) { wp_mkdir_p( $real . DIRECTORY_SEPARATOR . '.git' ); file_put_contents( $real . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD', "ref: refs/heads/main\\n" ); }
			} else { $remove_verified_fixture_dir( $slug, $pat ); }
			if ( ! empty( $item['managed'] ) ) {
				$provider = (string) ( $item['provider'] ?? 'gh' ); $repo_id = (string) ( $item['repoId'] ?? '920200' );
				$source = (string) ( $item['source'] ?? 'branch' ); $rel_json = null;
				if ( 'release_asset' === $source ) { $rel_json = ( new RAN\\WordPress\\ManagedReleaseConfiguration( $slug, $slug . '.php', (string) ( $item['channel'] ?? 'stable' ) ) )->to_json(); }
				elseif ( is_string( $item['rawReleaseConfiguration'] ?? null ) ) { $rel_json = (string) $item['rawReleaseConfiguration']; }
				$wpdb_insert_row( $table, array(
					'package' => $file, 'repository' => $repo, 'branch' => (string) ( $item['branch'] ?? ( 'release_asset' === $source ? '' : 'main' ) ),
					'package_type' => 1, 'deployment_policy' => (string) ( $item['policy'] ?? 'manual' ), 'source' => $source,
					'source_revision' => (int) ( $item['sourceRevision'] ?? 1 ), 'provider' => $provider, 'provider_repository_id' => $repo_id,
					'adoption_token' => array_key_exists( 'adoptionToken', $item ) ? $item['adoptionToken'] : RAN\\AdoptionIdentity::create( $provider, $repo_id ),
					'private' => ! empty( $item['private'] ) ? 1 : 0,
					'credential_id' => is_string( $item['credentialId'] ?? null ) && '' !== $item['credentialId'] ? $item['credentialId'] : null,
					'subdirectory' => is_string( $item['subdirectory'] ?? null ) && '' !== $item['subdirectory'] ? $item['subdirectory'] : null,
					'release_configuration' => $rel_json,
				), 'Failed to insert degraded-screens managed plugin row' );
			}
		}
		wp_clean_plugins_cache( true );`,
		{ input: JSON.stringify(fixtures), wpdb: true }
	);

export function cleanupPluginFixtures(runtime, slugs) {
	if (!Array.isArray(slugs) || slugs.length === 0) {
		return;
	}
	evalOwnedPhp(
		runtime,
		`$table = ran_booster_table_name(); $pat = '${DS_SLUG_PATTERN}';
		foreach ( json_decode( (string) getenv( 'E2E_DS_SLUGS' ), true ) ?: array() as $slug ) { if ( is_string( $slug ) && '' !== $slug ) { $remove_verified_fixture_dir( $slug, $pat ); $wpdb_delete_rows( $table, array( 'package' => $slug . '/' . $slug . '.php' ), 'Failed to delete degraded-screens package row' ); } }
		wp_clean_plugins_cache( true );`,
		{ env: { E2E_DS_SLUGS: JSON.stringify(slugs) }, wpdb: true }
	);
}

const normalizeCreds = (creds = []) =>
	creds.map((c) => {
		const obj =
			typeof c === 'string'
				? { label: c, kind: 'fine-grained', owner: 'e2e-fixtures' }
				: c;
		return {
			...obj,
			secret: generateSyntheticGitHubToken(obj.kind || 'fine-grained'),
		};
	});

function provisionStorageAndSecrets(
	runtime,
	{ credentials = [], creds = [], webhooks = [] } = {}
) {
	return evalOwnedPhp(
		runtime,
		`$payload = json_decode( (string) file_get_contents( 'php://stdin' ), true );
		if ( ! is_array( $payload ) ) { throw new RuntimeException( 'Invalid storage seed payload.' ); }
		${SECRETS_FILE_BOOTSTRAP_PHP}
		$configured = ( new RAN\\Secrets\\SecretsStorageProvisioner( secrets: $secrets ) )->configuration_facts();
		if ( null === $configured ) {
			${CREATE_STORAGE_LEAF_PHP}
			$configured_path = $leaf . DIRECTORY_SEPARATOR . 'ran-booster-store.json';
			( new RAN\\Secrets\\WpConfigSecretsPathWriter() )->write( $site_root . DIRECTORY_SEPARATOR . 'wp-config.php', $configured_path );
			$secrets->bind_provisioned_path( $configured_path );
		} else { $configured_path = (string) $configured['path']; }
		$credential_ids = array(); $observations = new RAN\\Admin\\CredentialExpiryObservationStore();
		$observations->read_material_tags_with( $secrets->credential_material_tag( ... ) );
		foreach ( $payload['credentials'] ?? array() as $cred ) {
			$kind = (string) ( $cred['kind'] ?? 'fine-grained' ); $cfg = 'classic' === $kind ? array() : array( 'owner' => (string) ( $cred['owner'] ?? 'e2e-fixtures' ) );
			$id = $secrets->save_credential( $gh_code, null, array( 'label' => (string) $cred['label'], 'kind' => $kind, 'configuration' => $cfg ), (string) $cred['secret'] );
			if ( is_string( $cred['manualExpiresOn'] ?? null ) && '' !== $cred['manualExpiresOn'] ) { $observations->set_manual_expiry( 'gh', $id, (string) $cred['manualExpiresOn'] ); }
			$credential_ids[] = $id;
		}
		$webhook_ids = array();
		foreach ( $payload['webhooks'] ?? array() as $hook ) {
			$webhook_ids[] = $secrets->save_webhook( $gh_code, null, array( 'label' => (string) $hook['label'], 'scope' => (string) ( $hook['scope'] ?? 'repository' ), 'target' => (string) ( $hook['target'] ?? '' ), 'authority_id' => (string) ( $hook['authorityId'] ?? '' ), 'origin' => (string) ( $hook['origin'] ?? 'manual' ) ), (string) $hook['secret'] );
		}
		echo wp_json_encode( array( 'configuredPath' => (string) $configured_path, 'credentialIds' => $credential_ids, 'webhookIds' => $webhook_ids ) );`,
		{
			input: JSON.stringify({
				credentials: normalizeCreds([...credentials, ...creds]),
				webhooks: webhooks.map((h) => ({
					...h,
					secret: crypto.randomBytes(24).toString('hex'),
				})),
			}),
			json: true,
		}
	);
}

export const provisionUnknownSourceStorage = (runtime) =>
	evalOwnedPhp(
		runtime,
		`$token = (string) file_get_contents( 'php://stdin' ); ${CREATE_STORAGE_LEAF_PHP}
		$file_path = $leaf . DIRECTORY_SEPARATOR . 'ran-booster-store.json'; ${SECRETS_FILE_BOOTSTRAP_PHP}
		$secrets->bind_provisioned_path( $file_path );
		$secrets->save_credential( $gh_code, null, array( 'label' => 'E2E Cron Warning Cred', 'kind' => 'fine-grained', 'configuration' => array( 'owner' => 'e2e-fixtures' ) ), $token );
		echo wp_json_encode( array( 'leafDir' => realpath( $leaf ), 'filePath' => realpath( $file_path ) ) );`,
		{ input: generateSyntheticGitHubToken('fine-grained'), json: true }
	);

export const retargetToEmptySiblingStorageLeaf = (runtime, currentFile) =>
	evalOwnedPhp(
		runtime,
		`$current_file = (string) getenv( 'E2E_DS_CURRENT_FILE' ); $orig_leaf = dirname( $current_file ); $base = dirname( $orig_leaf );
		if ( '.ran-booster' !== basename( $base ) || ! str_starts_with( (string) realpath( $base ), $expected_scratch . DIRECTORY_SEPARATOR ) ) { throw new RuntimeException( 'Refusing sibling leaf creation outside verified scratch .ran-booster directory.' ); }
		$empty_leaf = $base . DIRECTORY_SEPARATOR . bin2hex( random_bytes( 16 ) );
		if ( ! mkdir( $empty_leaf, 0700, false ) ) { throw new RuntimeException( 'Failed to create sibling empty storage leaf.' ); } chmod( $empty_leaf, 0700 );
		( new RAN\\Secrets\\WpConfigSecretsPathWriter() )->retarget_owned_definition( $site_root . DIRECTORY_SEPARATOR . 'wp-config.php', $current_file, $empty_leaf . DIRECTORY_SEPARATOR . 'ran-booster-store.json' );
		echo wp_json_encode( array( 'originalLeafDir' => realpath( $orig_leaf ), 'emptyLeafDir' => realpath( $empty_leaf ) ) );`,
		{ env: { E2E_DS_CURRENT_FILE: currentFile }, json: true }
	);

export const removeVerifiedStorageLeaf = (runtime, leafDir) =>
	leafDir &&
	evalOwnedPhp(
		runtime,
		`${VERIFY_STORAGE_BASE_PHP} $leaf = (string) getenv( 'E2E_DS_LEAF_DIR' ); $real_leaf = realpath( $leaf );
		if ( ! $in_verified_base( $leaf, $real_leaf ) ) { return; }
		foreach ( array( 'ran-booster-store.json', 'ran-booster-store.json.lock' ) as $name ) { $e = $real_leaf . DIRECTORY_SEPARATOR . $name; if ( is_file( $e ) && ! is_link( $e ) ) { unlink( $e ); } }
		if ( is_dir( $real_leaf ) ) { @rmdir( $real_leaf ); }`,
		{ env: { E2E_DS_LEAF_DIR: leafDir } }
	);

export const corruptVerifiedStorageFile = (runtime, filePath) =>
	filePath &&
	evalOwnedPhp(
		runtime,
		`${VERIFY_STORAGE_BASE_PHP} $file = (string) getenv( 'E2E_DS_STORAGE_FILE' ); $real_file = realpath( $file );
		if ( ! $in_verified_base( $file, $real_file ) || 'ran-booster-store.json' !== basename( $real_file ) ) { throw new RuntimeException( 'Refusing write outside verified .ran-booster storage file.' ); }
		if ( false === file_put_contents( $real_file, '{"corrupted":true}' ) ) { throw new RuntimeException( 'Failed to corrupt verified storage file.' ); }
		chmod( $real_file, 0600 );`,
		{ env: { E2E_DS_STORAGE_FILE: filePath } }
	);

export const seedWebhookUpsertProvenance = (
	runtime,
	repoId,
	webhookId,
	revision = 1
) =>
	evalOwnedPhp(
		runtime,
		`if ( RAN\\Webhook\\WebhookStateStore::WRITE_FAILED === ( new RAN\\Webhook\\WebhookStateStore() )->record_upsert( 'gh', (string) getenv( 'E2E_DS_WH_REPO_ID' ), (string) getenv( 'E2E_DS_WH_SECRET_ID' ), (int) getenv( 'E2E_DS_WH_SECRET_REV' ) ) ) { throw new RuntimeException( 'Failed to record webhook upsert provenance.' ); }`,
		{
			env: {
				E2E_DS_WH_REPO_ID: repoId,
				E2E_DS_WH_SECRET_ID: webhookId,
				E2E_DS_WH_SECRET_REV: String(revision),
			},
		}
	);

export const readWebhookSecretProbe = (runtime, repoId, webhookId) =>
	evalOwnedPhp(
		runtime,
		`$repo_id = (string) getenv( 'E2E_DS_WH_REPO_ID' ); $webhook_id = (string) getenv( 'E2E_DS_WH_SECRET_ID' );
		${SECRETS_FILE_BOOTSTRAP_PHP}
		$record = $secrets->webhook_materials( $gh_code )[ $webhook_id ] ?? null; $state = ( new RAN\\Webhook\\WebhookStateStore() )->find( 'gh', $repo_id );
		echo wp_json_encode( array(
			'revision' => is_array( $record ) && is_int( $record['revision'] ?? null ) ? $record['revision'] : null,
			'secretHash' => is_array( $record ) && is_string( $record['secret'] ?? null ) ? hash( 'sha256', $record['secret'] ) : null,
			'stateSecretId' => is_array( $state ) && is_string( $state['created_secret_id'] ?? null ) ? $state['created_secret_id'] : null,
			'stateRevision' => is_array( $state ) && is_int( $state['created_secret_revision'] ?? null ) ? $state['created_secret_revision'] : null,
		) );`,
		{
			env: { E2E_DS_WH_REPO_ID: repoId, E2E_DS_WH_SECRET_ID: webhookId },
			json: true,
		}
	);

function createFixturePluginZip(runtime, spec) {
	const zipPath = path.join(runtime.fixturesDir, spec.zipFilename);
	evalOwnedPhp(
		runtime,
		`$spec = json_decode( (string) file_get_contents( 'php://stdin' ), true ); $zip_path = (string) $spec['zipPath'];
		if ( file_exists( $zip_path ) ) { unlink( $zip_path ); }
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) { throw new RuntimeException( 'Failed to create fixture ZIP.' ); }
		if ( ! empty( $spec['rawEntryContent'] ) ) { $zip->addFromString( (string) $spec['rawEntryPath'], (string) $spec['rawEntryContent'] ); }
		else {
			$root = (string) ( $spec['rootDir'] ?? $spec['slug'] ); $entry = (string) ( $spec['entryPath'] ?? ( $root . '/' . $spec['slug'] . '.php' ) );
			$hdr = chr( 60 ) . "?php\\n/*\\nPlugin Name: " . (string) $spec['name'] . "\\nVersion: " . (string) ( $spec['version'] ?? '1.0.0' ) . "\\nRequires at least: 7.0\\nRequires PHP: 8.3" . ( ! empty( $spec['updateUri'] ) ? "\\nUpdate URI: " . (string) $spec['updateUri'] : '' ) . "\\nDescription: Degraded-screens E2E fixture\\n*/\\n";
			$zip->addFromString( $entry, $hdr );
		}
		$zip->close();`,
		{ input: JSON.stringify({ ...spec, zipPath }) }
	);
	return {
		zipPath,
		size: fs.statSync(zipPath).size,
		sha256: sha256File(zipPath),
	};
}

function createBlueprintFixture(
	runtime,
	{ filename, packages, sealed = false }
) {
	const zipPath = path.join(runtime.fixturesDir, filename);
	const passphrase = sealed
		? `Ds9!${crypto.randomBytes(14).toString('base64url')}`
		: null;
	const wrongPassphrase = sealed
		? `Ds9!${crypto.randomBytes(14).toString('base64url')}`
		: null;
	const sealToken = sealed
		? generateSyntheticGitHubToken('fine-grained')
		: null;
	evalOwnedPhp(
		runtime,
		`$spec = json_decode( (string) file_get_contents( 'php://stdin' ), true ); $records = array();
		foreach ( $spec['packages'] as $pkg ) {
			$rc = 'release_asset' === ( $pkg['source'] ?? 'branch' ) ? new RAN\\WordPress\\ManagedReleaseConfiguration( (string) $pkg['packageRoot'], (string) $pkg['metadataFile'], (string) ( $pkg['channel'] ?? 'stable' ) ) : null;
			$records[] = new RAN\\Portability\\BlueprintPackage( (string) ( $pkg['type'] ?? 'plugin' ), (string) $pkg['identifier'], (string) $pkg['displayName'], (string) ( $pkg['provider'] ?? 'gh' ), (string) $pkg['repoId'], (string) $pkg['repo'], null === $rc ? (string) ( $pkg['branch'] ?? 'main' ) : '', null === $rc ? ( $pkg['subdirectory'] ?? null ) : null, $rc );
		}
		$creds = array();
		if ( is_string( $spec['sealToken'] ?? null ) && '' !== $spec['sealToken'] && array() !== $records ) {
			$creds[] = new RAN\\Portability\\BlueprintCredential( 'gh', 'E2E Sealed Blueprint Credential', 'fine-grained', array( 'owner' => 'e2e-fixtures' ), (string) $spec['sealToken'], array( array( 'type' => $records[0]->type, 'identifier' => $records[0]->identifier ) ) );
		}
		$pass = is_string( $spec['passphrase'] ?? null ) && '' !== $spec['passphrase'] ? (string) $spec['passphrase'] : null;
		( new RAN\\Portability\\BlueprintArchive() )->write_to( (string) $spec['zipPath'], new RAN\\Portability\\PackageBlueprint( $records, $creds ), $pass );`,
		{ input: JSON.stringify({ zipPath, packages, passphrase, sealToken }) }
	);
	return { zipPath, passphrase, wrongPassphrase };
}

const buildStubRelease = (
	repo,
	{
		id,
		assetId,
		tag,
		sha,
		zip,
		prerelease = false,
		immutable = true,
		publishedAt = '2026-12-05T00:00:00Z',
	}
) => ({
	id,
	tag_name: tag,
	commit_sha: sha.length === 1 ? sha.repeat(40) : sha,
	draft: false,
	prerelease,
	immutable,
	published_at: publishedAt,
	html_url: `https://github.com/${repo}/releases/tag/${tag}`,
	assets: [
		buildReleaseAssetDescriptor({
			id: assetId,
			repo,
			zipPath: zip.zipPath,
			digest: `sha256:${zip.sha256}`,
		}),
	],
});

export function buildStubRepo(
	repo,
	repoId,
	{
		sha = 'a',
		zipPath,
		directories,
		releases = [],
		hooks,
		hooksErrors,
		delayMs,
	} = {}
) {
	const [, slug = repo] = repo.split('/');
	return {
		...buildStubRepository({
			id: repoId,
			slug,
			repo,
			releases,
			branches: {
				main: {
					sha: sha.length === 1 ? sha.repeat(40) : sha,
					...(zipPath ? { zip_path: zipPath } : {}),
					...(directories ? { directories } : {}),
				},
			},
		}),
		...(delayMs ? { delay_ms: delayMs } : {}),
		...(hooks !== undefined ? { hooks } : {}),
		...(hooksErrors ? { hooks_errors: hooksErrors } : {}),
	};
}

function filterExpectedHttpConsoleErrors(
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
		const hm = htmxRegex.exec(msg);
		if (hm) {
			htmxCounts.set(hm[1], (htmxCounts.get(hm[1]) ?? 0) + 1);
			continue;
		}
		const lm = loadRegex.exec(msg);
		if (lm) {
			loadCounts.set(lm[1], (loadCounts.get(lm[1]) ?? 0) + 1);
			continue;
		}
		unexpected.push(msg);
	}
	expect(unexpected).toEqual([]);
	for (const [status, count] of loadCounts.entries()) {
		const paired = htmxCounts.get(status) ?? 0;
		expect(
			count,
			`Expected every HTTP ${status} "Failed to load resource" console error (${count}) to pair with an HTMX error matching /${endpointPattern}/ (saw ${paired}).`
		).toBeLessThanOrEqual(paired);
	}
	const filteredCount = errors.consoleErrors.length;
	errors.consoleErrors.length = 0;
	return filteredCount;
}

async function captureDegradedScenario(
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
	fs.mkdirSync(path.join(path.resolve(outputDir), 'screenshots'), {
		recursive: true,
	});
	const captures = {};
	for (const name of ['desktop', 'mobile']) {
		const viewport = VIEWPORTS[name];
		await page.setViewportSize(viewport);
		await waitForPaintSettle(page);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		await assertNoHorizontalOverflow(page, `${id} (${name})`);
		await assertHeadingHierarchy(page, `${id} (${name})`);
		await assertShellComputedParity(page, `${id} (${name})`);
		const axe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: `${id}-${name}`,
			media: 'default',
		});
		expect(
			axe.violationCount,
			`Expected zero Axe WCAG 2.2 AA violations on ${id} (${name}): ${JSON.stringify(axe.violations)}`
		).toBe(0);
		const shotPaths = resolveScreenshotPath(outputDir, id, name);
		await page.screenshot({ path: shotPaths.absolutePath, fullPage: true });
		captures[name] = {
			viewport: `${viewport.width}x${viewport.height}`,
			axeViolations: axe.violationCount,
			overflowPx: 0,
			screenshot: shotPaths.relativePath,
		};
	}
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
		desktop: captures.desktop,
		mobile: captures.mobile,
	};
	recordScenarioResult(recorded, outputDir);
	return recorded;
}

async function loginAsUser(page, username, password, runtime) {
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

const roleOpts = (name, exact) =>
	typeof name === 'string' && exact ? { name, exact: true } : { name };
const toArray = (v) => {
	if (v === undefined) {
		return [];
	}
	return Array.isArray(v) ? v : [v];
};

class ScenarioContext {
	constructor({ page, runtime, id, getBridge, defer }) {
		Object.assign(this, {
			page,
			runtime,
			id,
			getBridge,
			defer,
			errors: null,
			phpLogOffset: 0,
			captured: false,
		});
	}
	loc(target, root = this.page) {
		return typeof target === 'string' ? root.locator(target) : target;
	}
	btn(name, root = this.page, exact = true) {
		return root.getByRole('button', roleOpts(name, exact));
	}
	link(name, root = this.page, exact = true) {
		return root.getByRole('link', roleOpts(name, exact));
	}
	heading(name, level, root = this.page) {
		return root.getByRole('heading', { name, ...(level ? { level } : {}) });
	}
	reviewTable(section) {
		return section.getByRole('table', {
			name: 'Packages in this import review',
		});
	}
	tableRow(table, name) {
		return table.getByRole('row').filter({ hasText: name }).first();
	}
	async see(target, texts, timeout) {
		const el = this.loc(target);
		const opt = timeout ? { timeout } : undefined;
		await expect(el).toBeVisible(opt);
		for (const t of toArray(texts)) {
			await expect(el).toContainText(t, opt);
		}
		return el;
	}
	async click(target, timeout) {
		const el = await this.see(target, undefined, timeout);
		await el.click();
		return el;
	}
	async text(target, texts, timeout) {
		const el = this.loc(target);
		const opt = timeout ? { timeout } : undefined;
		for (const t of toArray(texts)) {
			await expect(el).toContainText(t, opt);
		}
		return el;
	}
	async absent(...targets) {
		for (const t of targets) {
			await expect(this.loc(t)).toHaveCount(0);
		}
	}
	async attr(target, attrs, checkVisible = false) {
		const el = this.loc(target);
		if (checkVisible) {
			await expect(el).toBeVisible();
		}
		for (const [k, v] of Object.entries(attrs)) {
			await expect(el).toHaveAttribute(k, v);
		}
		return el;
	}
	async disabled(target, checkVisible = false) {
		const el = this.loc(target);
		if (checkVisible) {
			await expect(el).toBeVisible();
		}
		await expect(el).toBeDisabled();
		return el;
	}
	async enabled(target, checkVisible = false) {
		const el = this.loc(target);
		if (checkVisible) {
			await expect(el).toBeVisible();
		}
		await expect(el).toBeEnabled();
		return el;
	}
	setConstants(map) {
		setDegradedConstants(this.getBridge(), map);
	}
	isExtensionCompatible(extensionId) {
		const raw = wpEval(
			`$target = (string) getenv( 'E2E_EXTENSION_ID' );
			foreach ( RAN\\Booster::extension_declarations( false ) as $declaration ) {
				if ( ( $declaration['id'] ?? '' ) !== $target ) {
					continue;
				}
				$required   = is_array( $declaration['required_apis'] ?? null ) ? $declaration['required_apis'] : array();
				$compatible = array() !== $required;
				foreach ( $required as $marker => $version ) {
					if ( ! defined( $marker ) || constant( $marker ) !== $version ) {
						$compatible = false;
						break;
					}
				}
				echo wp_json_encode( $compatible );
				return;
			}
			throw new RuntimeException( 'Unknown extension id: ' . $target );`,
			{ E2E_EXTENSION_ID: extensionId },
			{ runtime: this.runtime }
		);
		return JSON.parse(raw);
	}
	snapshotOptions(names, label = 'restore-options') {
		const snap = snapshotOptions(names, { runtime: this.runtime });
		this.defer(label, () =>
			restoreOptions(snap, { runtime: this.runtime })
		);
		return snap;
	}
	seedStorage(tag, opts = {}) {
		const snap = prepareCleanHarnessStorage(this.runtime, tag);
		this.defer(`restore-storage-${tag}`, () => restoreHarnessStorage(snap));
		return provisionStorageAndSecrets(this.runtime, opts);
	}
	stubManifest(repos = {}, overrides = {}) {
		const backup = snapshotStubManifest(this.runtime);
		this.defer('restore-stub', () =>
			restoreStubManifest(this.runtime, backup)
		);
		writeDegradedStubManifest(this.runtime, repos, overrides);
	}
	seedPlugins(fixtures) {
		seedPluginFixtures(this.runtime, fixtures);
		const slugs = fixtures.map((item) => item.slug);
		this.defer(`cleanup-plugins-${slugs[0]}`, () =>
			cleanupPluginFixtures(this.runtime, slugs)
		);
		return slugs;
	}
	seedProviderPlugins(plugins) {
		const opts = snapshotOptions(
			['active_plugins', 'ran_booster_github_supplier_shown'],
			{ runtime: this.runtime }
		);
		const slugs = plugins.map((item) => item.slug);
		this.defer(`remove-provider-dirs-${slugs[0]}`, () =>
			evalOwnedPhp(
				this.runtime,
				`$p = '${DS_SLUG_PATTERN}'; foreach ( json_decode( (string) getenv( 'E2E_DS_SLUGS' ), true ) ?: array() as $s ) { if ( is_string( $s ) && '' !== $s ) { $remove_verified_fixture_dir( $s, $p ); } } wp_clean_plugins_cache( true );`,
				{ env: { E2E_DS_SLUGS: JSON.stringify(slugs) } }
			)
		);
		this.defer('restore-provider-options', () =>
			restoreOptions(opts, { runtime: this.runtime })
		);
		evalOwnedPhp(
			this.runtime,
			`${WRITE_PLUGIN_DIR_PHP}
			$pat = '${DS_SLUG_PATTERN}'; $plugins = json_decode( (string) file_get_contents( 'php://stdin' ), true );
			if ( ! is_array( $plugins ) ) { throw new RuntimeException( 'Invalid provider test plugin specification.' ); }
			$active = get_option( 'active_plugins', array() ); $active = is_array( $active ) ? $active : array();
			foreach ( $plugins as $s ) { $slug = (string) $s['slug']; $write_plugin_dir( $slug, $pat, chr( 60 ) . "?php\\n/*\\nPlugin Name: " . (string) $s['name'] . "\\nVersion: 1.0.0\\n*/\\n" . (string) $s['hookBody'] . "\\n" ); $b = $slug . '/' . $slug . '.php'; if ( ! in_array( $b, $active, true ) ) { $active[] = $b; } }
			sort( $active ); update_option( 'active_plugins', $active ); delete_option( RAN\\Admin\\GitHubSupplierNotice::OPTION ); wp_clean_plugins_cache( true );`,
			{ input: JSON.stringify(plugins) }
		);
	}
	seedAttempt(spec) {
		const correlationId = crypto.randomBytes(16).toString('hex');
		const attempt = evalOwnedPhp(
			this.runtime,
			`$table = RAN\\Storage\\Database::attempt_table_name(); $pkg_table = ran_booster_table_name();
			$s = json_decode( (string) file_get_contents( 'php://stdin' ), true ); $pkg_file = (string) $s['slug'] . '/' . (string) $s['slug'] . '.php';
			$tok = $wpdb->get_var( $wpdb->prepare( "SELECT adoption_token FROM {$pkg_table} WHERE package = %s", $pkg_file ) ); $adoption = is_string( $tok ) && '' !== $tok ? $tok : null;
			$req = new RAN\\Deployment\\DeploymentRequest( repository: (string) $s['repo'], credential_id: null, is_private: false, configured_branch: 'main', package_slug: (string) $s['slug'], subdirectory: null, deployment_policy: RAN\\Deployment\\DeploymentPolicy::AUTOMATIC, initiating_user_id: null, installed_identifier: null !== $adoption ? $pkg_file : null, adoption_token: $adoption );
			$created = gmdate( 'Y-m-d H:i:s', time() - (int) ( $s['ageSeconds'] ?? 60 ) ); $src = (string) ( $s['source'] ?? 'webhook' );
			$wpdb_insert_row( $table, array(
				'correlation_id' => (string) $s['correlationId'], 'source' => $src, 'operation' => (string) ( $s['operation'] ?? 'update' ),
				'package_type' => 'plugin', 'package_slug' => (string) $s['slug'], 'package_source' => 'branch', 'package_source_revision' => 1,
				'provider' => 'gh', 'provider_repository_id' => (string) $s['repoId'], 'requested_ref' => 'main', 'resolved_ref' => str_repeat( 'a', 40 ),
				'delivery_id' => 'webhook' === $src ? 'e2e-ds-' . (string) $s['correlationId'] : null,
				'delivery_digest' => 'webhook' === $src ? hash( 'sha256', (string) $s['correlationId'] ) : null,
				'state' => (string) $s['state'], 'mutation_started_at' => ! empty( $s['mutationStarted'] ) ? $created : null,
				'outcome_code' => $s['outcomeCode'] ?? null, 'request_json' => $req->to_json(),
				'created_at' => $created, 'finished_at' => ! empty( $s['finished'] ) ? gmdate( 'Y-m-d H:i:s', time() - 30 ) : null,
				'resolved_at' => null, 'resolved_by' => null,
			), 'Failed to insert degraded-screens deployment attempt' );
			$id = (int) $wpdb->insert_id; $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
			if ( ! is_object( $row ) ) { throw new RuntimeException( 'Inserted deployment attempt row could not be read back.' ); }
			RAN\\Deployment\\DeploymentAttempt::from_database( $row );
			echo wp_json_encode( array( 'id' => $id, 'correlationId' => (string) $s['correlationId'] ) );`,
			{
				input: JSON.stringify({ ...spec, correlationId }),
				wpdb: true,
				json: true,
			}
		);
		this.defer(`cleanup-attempt-${spec.slug}`, () =>
			evalOwnedPhp(
				this.runtime,
				`$wpdb_delete_rows( RAN\\Storage\\Database::attempt_table_name(), array( 'correlation_id' => (string) getenv( 'E2E_DS_CID' ) ), 'Failed to delete degraded-screens deployment attempt' );`,
				{
					env: { E2E_DS_CID: attempt.correlationId },
					wpdb: true,
				}
			)
		);
		return attempt;
	}
	createZip(label, spec) {
		const zip = createFixturePluginZip(this.runtime, spec);
		this.defer(`remove-${label}-zip`, () =>
			fs.rmSync(zip.zipPath, { force: true })
		);
		return zip;
	}
	stubReleaseRepo({
		slug,
		name,
		repoId,
		branchSha = 'a',
		branchZipTag,
		releases,
	}) {
		const repo = `e2e-fixtures/${slug}`;
		const built = releases.map((r, i) => {
			const ver = r.version ?? r.tag.replace(/^v/, '');
			const zip =
				r.zip ??
				this.createZip(`${slug}-r${i}`, {
					zipFilename: `${slug}-${ver}.zip`,
					slug,
					name,
					version: ver,
					updateUri: `https://github.com/${repo}`,
				});
			return { ...r, zip };
		});
		const branchRel = branchZipTag
			? built.find((r) => r.tag === branchZipTag)
			: built[built.length - 1];
		this.stubManifest({
			[repo]: buildStubRepo(repo, repoId, {
				sha: branchSha,
				zipPath: branchRel?.zip?.zipPath,
				releases: built.map((r) => buildStubRelease(repo, r)),
			}),
		});
		return { slug, repo, repoId };
	}
	createBlueprint(label, opts) {
		const bp = createBlueprintFixture(this.runtime, opts);
		this.defer(`remove-${label}-blueprint`, () =>
			fs.rmSync(bp.zipPath, { force: true })
		);
		return bp;
	}
	createCorruptBlueprint(label, filename) {
		const filePath = path.join(this.runtime.fixturesDir, filename);
		fs.writeFileSync(
			filePath,
			'NOT-A-VALID-BLUEPRINT-ZIP-ARCHIVE\n',
			'utf8'
		);
		this.defer(`remove-${label}-corrupt`, () =>
			fs.rmSync(filePath, { force: true })
		);
		return filePath;
	}
	seedUser(roleSlug, username, caps, label = 'E2E Custom Role') {
		const password = crypto.randomBytes(18).toString('base64url');
		const parsed = evalOwnedPhp(
			this.runtime,
			`$role = (string) getenv( 'E2E_DS_ROLE' ); $user = (string) getenv( 'E2E_DS_USERNAME' );
			$caps = json_decode( (string) getenv( 'E2E_DS_CAPS' ), true ); $pass = (string) file_get_contents( 'php://stdin' );
			if ( ! is_array( $caps ) || ! str_starts_with( $role, 'ran_e2e_' ) || ! str_starts_with( $user, 'ran_e2e_' ) ) { throw new RuntimeException( 'Refusing invalid custom E2E role/user identifiers.' ); }
			remove_role( $role ); add_role( $role, (string) getenv( 'E2E_DS_ROLE_LABEL' ), $caps );
			$e = get_user_by( 'login', $user ); if ( $e instanceof WP_User ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $e->ID ); }
			$uid = wp_insert_user( array( 'user_login' => $user, 'user_pass' => $pass, 'user_email' => $user . '@example.invalid', 'role' => $role ) );
			if ( is_wp_error( $uid ) || ! is_int( $uid ) || $uid <= 0 ) { throw new RuntimeException( 'Failed to create E2E custom role user.' ); }
			echo wp_json_encode( array( 'userId' => $uid ) );`,
			{
				env: {
					E2E_DS_ROLE: roleSlug,
					E2E_DS_USERNAME: username,
					E2E_DS_ROLE_LABEL: label,
					E2E_DS_CAPS: JSON.stringify(caps),
				},
				input: password,
				json: true,
			}
		);
		this.defer(`cleanup-user-${roleSlug}`, () =>
			evalOwnedPhp(
				this.runtime,
				`$e = get_user_by( 'login', (string) getenv( 'E2E_DS_USERNAME' ) ); if ( $e instanceof WP_User ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $e->ID ); } remove_role( (string) getenv( 'E2E_DS_ROLE' ) );`,
				{ env: { E2E_DS_ROLE: roleSlug, E2E_DS_USERNAME: username } }
			)
		);
		return { username, password, role: roleSlug, userId: parsed.userId };
	}
	trackActivity(action, provider = null) {
		const priorMaxId = readMaxActivityId({ runtime: this.runtime });
		this.defer(`cleanup-activity-${action}`, () =>
			cleanupActivityRows(priorMaxId, action, provider, {
				runtime: this.runtime,
			})
		);
		return priorMaxId;
	}
	seedInertExtension(key, version) {
		const spec = { ...INERT_PLUGINS[key], ...(version ? { version } : {}) };
		const activeSnap = spec.activate
			? snapshotOptions(['active_plugins'], { runtime: this.runtime })
			: null;
		this.defer(`remove-${key}-ext`, () =>
			removeInertPlugin(this.runtime, spec.slug, spec.slugPattern)
		);
		if (activeSnap) {
			this.defer(`restore-active-${key}`, () =>
				restoreOptions(activeSnap, { runtime: this.runtime })
			);
		}
		seedInertPlugin(this.runtime, spec);
	}
	seedWpPusher() {
		this.seedInertExtension('wppusher');
	}
	seedWordPressOrgTransient(slug, version = '1.0.0') {
		const backup = wpEval(
			`echo base64_encode( serialize( get_site_transient( 'update_plugins' ) ) );`,
			{},
			{ runtime: this.runtime }
		);
		this.defer('restore-update-plugins-transient', () =>
			wpEval(
				`$raw = base64_decode( (string) getenv( 'E2E_DS_TR' ), true ); $val = false === $raw ? false : unserialize( $raw ); if ( false === $val ) { delete_site_transient( 'update_plugins' ); } else { set_site_transient( 'update_plugins', $val ); }`,
				{ E2E_DS_TR: backup },
				{ runtime: this.runtime }
			)
		);
		evalOwnedPhp(
			this.runtime,
			`require_once ABSPATH . 'wp-admin/includes/plugin.php'; wp_clean_plugins_cache( true );
			$slug = (string) getenv( 'E2E_DS_WPORG_SLUG' ); $ver = (string) getenv( 'E2E_DS_WPORG_VER' ); $plugin = $slug . '/' . $slug . '.php';
			$rec = get_site_transient( 'update_plugins' ); $rec = is_object( $rec ) ? $rec : new stdClass(); $rec->last_checked = time();
			foreach ( array( 'response', 'no_update', 'checked' ) as $k ) { $rec->$k = is_array( $rec->$k ?? null ) ? $rec->$k : array(); }
			foreach ( get_plugins() as $f => $d ) { $rec->checked[ (string) $f ] = (string) ( $d['Version'] ?? '' ); }
			$rec->checked[ $plugin ] = $ver;
			$rec->no_update[ $plugin ] = (object) array( 'id' => 'w.org/plugins/' . $slug, 'slug' => $slug, 'plugin' => $plugin, 'new_version' => $ver, 'url' => 'https://wordpress.org/plugins/' . $slug . '/', 'package' => 'https://downloads.wordpress.org/plugin/' . $slug . '.' . $ver . '.zip' );
			set_site_transient( 'update_plugins', $rec );`,
			{ env: { E2E_DS_WPORG_SLUG: slug, E2E_DS_WPORG_VER: version } }
		);
	}
	seedDbKeyWithoutPath() {
		evalOwnedPhp(
			this.runtime,
			`if ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) ) { throw new RuntimeException( 'Refusing key-without-path seed: storage path constant is configured.' ); }
			$store = new RAN\\Secrets\\SiteKeyStore(); $store->load_or_create();
			if ( null === $store->load( false ) ) { throw new RuntimeException( 'Failed to verify seeded database encryption key.' ); }`
		);
		this.defer('clear-database-key', () =>
			clearDatabaseEncryptionKey(this.runtime)
		);
	}
	installMuPlugin(filename, phpBody) {
		if (!/^e2e-ds-[a-z0-9-]+\.php$/.test(filename)) {
			throw new Error(
				`Invalid temporary MU-plugin filename: ${filename}`
			);
		}
		evalOwnedPhp(
			this.runtime,
			`$mu_dir = $content_root . DIRECTORY_SEPARATOR . 'mu-plugins'; wp_mkdir_p( $mu_dir ); $fn = (string) getenv( 'E2E_DS_MU_FILE' );
			if ( 1 !== preg_match( '/\\Ae2e-ds-[a-z0-9-]+\\.php\\z/', $fn ) ) { throw new RuntimeException( 'Refusing invalid MU-plugin filename.' ); }
			file_put_contents( $mu_dir . DIRECTORY_SEPARATOR . $fn, chr( 60 ) . "?php\\n" . (string) file_get_contents( 'php://stdin' ) . "\\n" );`,
			{ env: { E2E_DS_MU_FILE: filename }, input: phpBody }
		);
		this.defer(`remove-mu-${filename}`, () =>
			evalOwnedPhp(
				this.runtime,
				`$t = $content_root . DIRECTORY_SEPARATOR . 'mu-plugins' . DIRECTORY_SEPARATOR . (string) getenv( 'E2E_DS_MU_FILE' ); if ( is_file( $t ) && ! is_link( $t ) ) { unlink( $t ); }`,
				{
					env: { E2E_DS_MU_FILE: filename },
				}
			)
		);
	}
	seedTransporterAdoptVsFresh() {
		const zips = [
			['ds-fresh', DS_FRESH_PLUGIN],
			['ds-adopt', DS_ADOPT_PLUGIN],
		].map(([label, p]) =>
			this.createZip(label, {
				zipFilename: `${p.slug}-main.zip`,
				slug: p.slug,
				name: p.name,
				rootDir: `${p.slug}-main`,
				updateUri: `https://github.com/${p.repo}`,
			})
		);
		this.seedPlugins([
			{ ...DS_FRESH_PLUGIN, installOnDisk: false, managed: false },
			{ ...DS_ADOPT_PLUGIN, installOnDisk: true, managed: false },
		]);
		const blueprint = this.createBlueprint('adopt-vs-fresh', {
			filename: 'e2e-ds-adopt-vs-fresh-blueprint.zip',
			packages: [DS_FRESH_PLUGIN, DS_ADOPT_PLUGIN].map((p) => ({
				identifier: p.file,
				displayName: p.name,
				repo: p.repo,
				repoId: p.repoId,
				branch: 'main',
			})),
		});
		this.stubManifest({
			[DS_FRESH_PLUGIN.repo]: buildStubRepo(
				DS_FRESH_PLUGIN.repo,
				DS_FRESH_PLUGIN.repoId,
				{
					sha: DS_FRESH_PLUGIN.sha,
					zipPath: zips[0].zipPath,
					directories: [],
				}
			),
			[DS_ADOPT_PLUGIN.repo]: buildStubRepo(
				DS_ADOPT_PLUGIN.repo,
				DS_ADOPT_PLUGIN.repoId,
				{
					sha: DS_ADOPT_PLUGIN.sha,
					zipPath: zips[1].zipPath,
					directories: [],
				}
			),
		});
		return { blueprintZipPath: blueprint.zipPath };
	}
	seedInvalidInventory(pkg = 'e2e-ds-invalid-row/invalid.php') {
		evalOwnedPhp(
			this.runtime,
			`$table = ran_booster_table_name(); $pkg = (string) getenv( 'E2E_DS_INVALID_PKG' );
			$wpdb_delete_rows( $table, array( 'package' => $pkg ), 'Failed to clear invalid inventory row' );
			$wpdb_insert_row( $table, array( 'package' => $pkg, 'repository' => 'not a valid repo locator!!!', 'branch' => '', 'package_type' => 1, 'deployment_policy' => 'invalid', 'source' => 'branch', 'source_revision' => 1, 'provider' => 'gh', 'provider_repository_id' => '', 'adoption_token' => null, 'private' => 0 ), 'Failed to insert invalid package inventory row' );`,
			{ env: { E2E_DS_INVALID_PKG: pkg }, wpdb: true }
		);
		this.defer('cleanup-invalid-inventory-row', () =>
			evalOwnedPhp(
				this.runtime,
				`$wpdb_delete_rows( ran_booster_table_name(), array( 'package' => (string) getenv( 'E2E_DS_INVALID_PKG' ) ), 'Failed to delete invalid inventory row' );`,
				{
					env: { E2E_DS_INVALID_PKG: pkg },
					wpdb: true,
				}
			)
		);
	}
	seedOverflowInventory() {
		evalOwnedPhp(
			this.runtime,
			`$table = ran_booster_table_name(); $wpdb_exec_mutation( "DELETE FROM {$table} WHERE package LIKE 'e2e-ds-bulk-%'", 'Failed to clear pre-existing overflow inventory rows' );
			$values = array();
			for ( $i = 1; $i <= 101; $i++ ) { $slug = sprintf( 'e2e-ds-bulk-%03d', $i ); $rid = (string) ( 925000 + $i ); $values[] = $wpdb->prepare( '(%s, %s, %s, 1, %s, %s, 1, %s, %s, %s, 0)', $slug . '/' . $slug . '.php', 'e2e-fixtures/' . $slug, 'main', 'manual', 'branch', 'gh', $rid, RAN\\AdoptionIdentity::create( 'gh', $rid ) ); }
			$wpdb_exec_mutation( "INSERT INTO {$table} (package, repository, branch, package_type, deployment_policy, source, source_revision, provider, provider_repository_id, adoption_token, private) VALUES " . implode( ', ', $values ), 'Failed to bulk insert 101 overflow inventory rows' );`,
			{ wpdb: true }
		);
		this.defer('cleanup-overflow-inventory-rows', () =>
			evalOwnedPhp(
				this.runtime,
				`$table = ran_booster_table_name(); $wpdb_exec_mutation( "DELETE FROM {$table} WHERE package LIKE 'e2e-ds-bulk-%'", 'Failed to delete overflow inventory rows' );`,
				{ wpdb: true }
			)
		);
	}
	provisionLookupProfile({ storageTag, creds, lookupProfileId }) {
		this.snapshotOptions(
			['ran_booster_public_repository_lookup_profiles'],
			`restore-${storageTag}-options`
		);
		const seeded = this.seedStorage(storageTag, { creds });
		const resolvedLookupId =
			typeof lookupProfileId === 'function'
				? lookupProfileId(seeded)
				: lookupProfileId;
		wpEval(
			`update_option( 'ran_booster_public_repository_lookup_profiles', array( 'gh' => (string) getenv( 'E2E_DS_LOOKUP_ID' ) ), false );`,
			{ E2E_DS_LOOKUP_ID: resolvedLookupId },
			{ runtime: this.runtime }
		);
		return { seeded, resolvedLookupId };
	}
	provisionWebhookError({
		slug,
		repoId,
		storageTag,
		pluginName,
		credentialLabel,
		webhooks = [],
	}) {
		const repo = `e2e-fixtures/${slug}`;
		const stubBackup = snapshotStubManifest(this.runtime);
		this.defer('restore-stub', () =>
			restoreStubManifest(this.runtime, stubBackup)
		);
		this.snapshotOptions(
			[
				'ran_e2e_webhook_public_origin',
				'ran_booster_assisted_hooks_installations',
			],
			'restore-wh-options'
		);
		this.seedPlugins([branchPlugin(slug, pluginName, repoId, 'automatic')]);
		const seeded = this.seedStorage(storageTag, {
			creds: [credentialLabel],
			webhooks,
		});
		wpEval(
			`update_option( 'ran_e2e_webhook_public_origin', (string) getenv( 'E2E_DS_WH_ORIGIN' ), false );`,
			{ E2E_DS_WH_ORIGIN: 'https://webhook-ds.example.com' },
			{ runtime: this.runtime }
		);
		const writeHookErrorManifest = (status, message, branchSha = '8') =>
			writeDegradedStubManifest(this.runtime, {
				[repo]: buildStubRepo(repo, repoId, {
					sha: branchSha,
					hooks: [],
					hooksErrors: { POST: { status, message } },
				}),
			});
		return { repo, seeded, writeHookErrorManifest };
	}
	gotoAdmin(relativeAdminPath) {
		return this.page.goto(
			`${this.runtime.baseUrl}/wp-admin/${relativeAdminPath}`,
			{ waitUntil: 'domcontentloaded' }
		);
	}
	gotoSection(sectionName) {
		return navigateToBoosterSection(this.page, sectionName);
	}
	gotoPackageEdit(slug) {
		return this.gotoAdmin(
			`admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`
		);
	}
	gotoRepoDetail(repoId) {
		return this.gotoAdmin(
			`admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent(repoId)}`
		);
	}
	async openDangerZone() {
		const dz = await this.see('#ran-booster-danger-zone');
		const toggle = this.btn('Danger zone', dz, false).first();
		await ((await toggle.isVisible().catch(() => false))
			? toggle.click()
			: dz.locator('summary').click());
		return dz;
	}
	async reviewBlueprint(
		zipPath,
		{
			password = null,
			expectStatus = null,
			waitForReviewed = true,
			timeout = 15_000,
		} = {}
	) {
		const section = this.page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		if (!(await section.isVisible().catch(() => false))) {
			await this.click(this.btn(/Open a Blueprint/i));
			await expect(section).toBeVisible();
		}
		await section
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(zipPath);
		if (password !== null) {
			await fillSecretInput(
				section
					.locator('input[type="password"], input[name*="pass"]')
					.first(),
				password
			);
		}
		const reviewBtn = this.btn('Review Blueprint', section);
		if (expectStatus !== null) {
			await Promise.all([
				this.page.waitForResponse(
					(res) =>
						res.url().includes('admin-ajax.php') &&
						res.status() === expectStatus
				),
				reviewBtn.click(),
			]);
		} else {
			await reviewBtn.click();
			if (waitForReviewed) {
				await expect(
					section.getByText('Blueprint reviewed.')
				).toBeVisible({ timeout });
			}
		}
		return section;
	}
	waitForPostError(action) {
		return Promise.all([
			this.page.waitForResponse(
				(res) =>
					res.request().method() === 'POST' &&
					res.url().includes('wp-admin/') &&
					res.status() >= 400
			),
			action(),
		]);
	}
	async assertAxeClean(
		state,
		{ viewports = ['desktop'], checkOverflow = false } = {}
	) {
		const multi = viewports.length > 1;
		for (const vp of viewports) {
			const viewport = typeof vp === 'string' ? VIEWPORTS[vp] : vp;
			const label = typeof vp === 'string' ? vp : `${vp.width}px`;
			if (multi || checkOverflow) {
				await this.page.setViewportSize(viewport);
				await waitForPaintSettle(this.page);
			}
			if (checkOverflow) {
				await assertNoHorizontalOverflow(
					this.page,
					`${state} (${label})`
				);
			}
			await assertHeadingHierarchy(this.page, `${state} (${label})`);
			await assertShellComputedParity(this.page, `${state} (${label})`);
			const axe = await scanBoosterAccessibility(this.page, {
				journey: 'DEGRADED',
				state: multi ? `${state}-${label}` : state,
				media: 'default',
			});
			expect(axe.violationCount).toBe(0);
		}
		if (multi) {
			await this.page.setViewportSize(VIEWPORTS.desktop);
		}
	}
	filterHttpErrors(statusPattern, endpointPattern) {
		return filterExpectedHttpConsoleErrors(
			this.errors,
			statusPattern,
			endpointPattern
		);
	}
	async capture(extraOptions = {}) {
		this.captured = true;
		return captureDegradedScenario(this.page, {
			id: this.id,
			errors: this.errors,
			phpLogOffset: this.phpLogOffset,
			runtime: this.runtime,
			...extraOptions,
		});
	}
}

/**
 * Create a degraded-screens suite controller with shared constants-bridge
 * lifecycle, contact-sheet persistence, LIFO teardown, and declarative
 * scenario execution. Call `suite.installHooks(test)` and `test(spec.title, ...)`
 * inside each spec file so Playwright attributes tests to their owning spec.
 *
 * @return {{ installHooks: Function, runScenario: Function }} Suite controller.
 */
export function createDegradedSuite() {
	let constantsBridge = null;
	let cleanupTasks = [];

	function installHooks(test) {
		test.beforeAll(() => {
			const runtime = readRuntimeState();
			requireHarnessOwnedSite(runtime);
			prepareContactSheetRun(
				DEFAULT_CONTACT_SHEET_DIR,
				runtime.scratchDir
			);
			constantsBridge = installDegradedConstantsBridge(runtime);
		});
		test.beforeEach(() => {
			cleanupTasks = [];
			if (constantsBridge) {
				setDegradedConstants(constantsBridge, {});
			}
		});
		test.afterEach(() => {
			const steps = cleanupTasks.slice().reverse();
			cleanupTasks = [];
			if (constantsBridge) {
				steps.push([
					'clear-degraded-constants',
					() => setDegradedConstants(constantsBridge, {}),
				]);
			}
			if (steps.length > 0) {
				runTeardownSteps(steps);
			}
		});
		test.afterAll(() => {
			try {
				const recorded = loadRecordedScenarios(
					DEFAULT_CONTACT_SHEET_DIR
				);
				if (recorded.length > 0) {
					writeContactSheet(recorded, {
						outputDir: DEFAULT_CONTACT_SHEET_DIR,
						axeMode: getAxeMode(),
					});
				}
			} finally {
				if (constantsBridge) {
					removeDegradedConstantsBridge(constantsBridge);
					constantsBridge = null;
				}
			}
		});
	}

	async function runScenario(
		page,
		{
			id,
			constants,
			user = 'admin',
			section,
			adminPath,
			packageSlug,
			repoId,
			options,
			activity,
			plugin,
			plugins,
			storage,
			attempt,
			releaseRepo,
			setup,
			verify,
			afterCapture,
		}
	) {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);
		resetE2eLogs(runtime);

		const ctx = new ScenarioContext({
			page,
			runtime,
			id,
			getBridge: () => constantsBridge,
			defer: (name, fn) => cleanupTasks.push([name, fn]),
		});
		if (constants) {
			ctx.setConstants(constants);
		}
		if (activity) {
			ctx.trackActivity(activity[0], activity[1] ?? null);
		}
		if (options) {
			ctx.snapshotOptions(options);
		}
		const pluginList = plugin ? [plugin] : plugins;
		if (pluginList) {
			ctx.seedPlugins(pluginList);
		}
		let setupState = storage
			? ctx.seedStorage(storage.tag, storage)
			: undefined;
		if (attempt) {
			setupState = ctx.seedAttempt({
				...(plugin
					? {
							slug: plugin.slug,
							repo: plugin.repo ?? `e2e-fixtures/${plugin.slug}`,
							repoId: plugin.repoId,
						}
					: {}),
				...attempt,
			});
		}
		if (releaseRepo) {
			setupState = ctx.stubReleaseRepo({
				...(plugin
					? {
							slug: plugin.slug,
							name: plugin.name,
							repoId: plugin.repoId,
						}
					: {}),
				...releaseRepo,
			});
		}
		if (setup) {
			setupState = await setup(ctx, setupState);
		}

		let authUser = null;
		if (user === 'restricted') {
			authUser = ctx.seedUser(
				'ran_e2e_restricted_installer',
				'ran_e2e_restricted',
				{ read: true, manage_options: true, install_plugins: true },
				'E2E Restricted Installer'
			);
		} else if (user && typeof user === 'object') {
			authUser = ctx.seedUser(
				user.role,
				user.username,
				user.caps,
				user.label
			);
		}

		ctx.errors = trackBrowserErrors(page);
		ctx.phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		if (authUser) {
			await loginAsUser(
				page,
				authUser.username,
				authUser.password,
				runtime
			);
		} else {
			await loginAsAdmin(page, runtime);
		}

		if (section) {
			await ctx.gotoSection(section);
		} else if (packageSlug) {
			await ctx.gotoPackageEdit(packageSlug);
		} else if (repoId) {
			await ctx.gotoRepoDetail(repoId);
		} else if (adminPath) {
			await ctx.gotoAdmin(
				typeof adminPath === 'function'
					? adminPath(setupState)
					: adminPath
			);
		}

		const verifyResult = verify ? await verify(ctx, setupState) : undefined;
		if (!ctx.captured) {
			await ctx.capture(
				verifyResult && typeof verifyResult === 'object'
					? verifyResult
					: {}
			);
		}
		if (afterCapture) {
			await afterCapture(ctx, setupState);
			await assertNoPhpErrors(page, {
				logOffset: ctx.phpLogOffset,
				runtime,
			});
			ctx.errors.assertClean();
		}
		assertZeroBlockedOutbound(runtime);
	}

	return { installHooks, runScenario };
}
