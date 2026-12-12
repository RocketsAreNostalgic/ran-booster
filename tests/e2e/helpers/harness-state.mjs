/**
 * Lossless option snapshot/restore, scoped Activity cleanup, and verified
 * harness-owned Secure Storage lifecycle helpers for Playwright E2E journeys.
 *
 * Security invariants:
 * - Destructive Secure Storage setup/teardown is strictly gated to
 *   `isHarnessOwnedSite(runtime)` (`mode === 'self-bootstrap' && harnessOwned === true && dbOwned === true`),
 *   verifies the disposable-site marker and `scratchDir` containment, refuses
 *   when pre-existing encryption keys or path constants exist, and removes only
 *   storage leaves proven to have been created during the test run.
 * - Option snapshots use lossless `base64_encode(serialize(...))` restored with
 *   `unserialize(base64_decode(..., true), ['allowed_classes' => false])`.
 * - Never prints or logs secret material or raw filesystem paths.
 */

import { expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { wpEval } from './session.mjs';
import { isHarnessOwnedSite } from './wp-env.mjs';

/**
 * Execute independent teardown rollback steps in isolation so a failure in one
 * step never skips subsequent rollback steps and never hides errors.
 *
 * @param {Array<[string, () => void]>} steps Named synchronous teardown callbacks.
 */
export function runTeardownSteps(steps) {
	const failures = [];
	for (const [label, step] of steps) {
		try {
			step();
		} catch (error) {
			failures.push({ label, error });
		}
	}
	if (failures.length === 1) {
		throw failures[0].error;
	}
	if (failures.length > 1) {
		const summary = failures
			.map(
				({ label, error }) =>
					`${label}: ${error instanceof Error ? error.message : String(error)}`
			)
			.join('; ');
		throw new AggregateError(
			failures.map(({ error }) => error),
			`Multiple teardown rollback steps failed (${failures.length}): ${summary}`
		);
	}
}

/**
 * Populate a secret input without passing the raw secret string through
 * Playwright's `locator.fill()` action call log (which prints raw fill values
 * on timeout or action failure).
 *
 * @param {import('@playwright/test').Locator} locator           Target secret input locator.
 * @param {string}                             secretValue       Synthetic secret value to set.
 * @param {Object}                             [options]         Optional action timeout override.
 * @param {number}                             [options.timeout] Timeout in milliseconds for visibility, editability, and evaluation checks.
 * @return {Promise<void>} Resolves once the input value and events have been dispatched.
 */
export async function fillSecretInput(locator, secretValue, { timeout } = {}) {
	const actionOptions = timeout === undefined ? {} : { timeout };
	await locator.waitFor({ state: 'visible', ...actionOptions });
	await expect(locator).toBeEditable(actionOptions);
	await locator.evaluate(
		(element, value) => {
			const InputCtor =
				element.ownerDocument?.defaultView?.HTMLInputElement ||
				window.HTMLInputElement;
			if (!InputCtor || !(element instanceof InputCtor)) {
				throw new TypeError(
					'Expected an HTMLInputElement for secret input.'
				);
			}
			const setter = Object.getOwnPropertyDescriptor(
				InputCtor.prototype,
				'value'
			)?.set;
			if (setter) {
				setter.call(element, value);
			} else {
				element.value = value;
			}
			element.dispatchEvent(new Event('input', { bubbles: true }));
			element.dispatchEvent(new Event('change', { bubbles: true }));
		},
		secretValue,
		actionOptions
	);
}

/**
 * Capture lossless base64-serialized snapshots of WordPress options before mutation.
 *
 * @param {string[]} optionNames Option names to snapshot.
 * @return {Object<string, { exists: boolean, serializedBase64: string | null }>} Snapshot map keyed by option name.
 */
export function snapshotOptions(optionNames) {
	return JSON.parse(
		wpEval(
			`
			$names    = json_decode( (string) getenv( 'E2E_STATE_OPTIONS' ), true );
			$sentinel = new stdClass();
			$result   = array();
			foreach ( is_array( $names ) ? $names : array() as $name ) {
				if ( ! is_string( $name ) || '' === $name ) {
					continue;
				}
				$existing        = get_option( $name, $sentinel );
				$exists          = ( $existing !== $sentinel );
				$result[ $name ] = array(
					'exists'           => $exists,
					'serializedBase64' => $exists ? base64_encode( serialize( $existing ) ) : null,
				);
			}
			echo wp_json_encode( $result );
			`,
			{ E2E_STATE_OPTIONS: JSON.stringify(optionNames) }
		)
	);
}

/**
 * Losslessly restore WordPress options captured by `snapshotOptions`.
 *
 * @param {Object<string, { exists: boolean, serializedBase64: string | null }> | null} snapshots Snapshot map.
 */
export function restoreOptions(snapshots) {
	if (!snapshots || typeof snapshots !== 'object') {
		return;
	}
	wpEval(
		`
		$snapshots = json_decode( (string) getenv( 'E2E_STATE_OPTION_SNAPSHOTS' ), true );
		if ( ! is_array( $snapshots ) ) {
			return;
		}
		foreach ( $snapshots as $name => $entry ) {
			if ( ! is_string( $name ) || '' === $name || ! is_array( $entry ) ) {
				continue;
			}
			if ( ! empty( $entry['exists'] ) ) {
				$encoded = is_string( $entry['serializedBase64'] ?? null ) ? $entry['serializedBase64'] : '';
				$raw     = base64_decode( $encoded, true );
				if ( false === $raw ) {
					throw new RuntimeException( 'Failed to decode snapshotted option payload: ' . $name );
				}
				$value = unserialize( $raw, array( 'allowed_classes' => false ) );
				if ( false === $value && 'b:0;' !== $raw ) {
					throw new RuntimeException( 'Failed to unserialize snapshotted option payload: ' . $name );
				}
				update_option( $name, $value, false );
			} else {
				delete_option( $name );
			}
		}
		`,
		{ E2E_STATE_OPTION_SNAPSHOTS: JSON.stringify(snapshots) }
	);
}

/**
 * Read the current maximum Activity journal row ID so teardown deletes only
 * rows created by the active journey.
 *
 * @return {number} Current max Activity row ID, or 0 when the table is absent.
 */
export function readMaxActivityId() {
	return Number.parseInt(
		wpEval(`
			global $wpdb;
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) !== $activity_table ) {
				echo '0';
				return;
			}
			echo (string) (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$activity_table}" );
		`),
		10
	);
}

/**
 * Delete Activity rows created after `minActivityId` matching an exact Core
 * operation code (and optional subject identity).
 *
 * @param {number}      minActivityId  Exclusive lower bound row ID.
 * @param {string}      operation      Exact Activity operation name.
 * @param {string|null} [subject=null] Optional exact subject_identity filter.
 */
export function cleanupActivityRows(minActivityId, operation, subject = null) {
	wpEval(
		`
		global $wpdb;
		$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) !== $activity_table ) {
			return;
		}
		$min_id    = (int) getenv( 'E2E_STATE_MIN_ACTIVITY_ID' );
		$operation = (string) getenv( 'E2E_STATE_OPERATION' );
		$subject   = (string) getenv( 'E2E_STATE_SUBJECT' );
		if ( '' === $operation ) {
			throw new RuntimeException( 'Refusing unfiltered Activity cleanup without an explicit operation.' );
		}
		if ( '' !== $subject ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND operation = %s AND subject_identity = %s",
					$min_id,
					$operation,
					$subject
				)
			);
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$activity_table} WHERE id > %d AND operation = %s",
				$min_id,
				$operation
			)
		);
		`,
		{
			E2E_STATE_MIN_ACTIVITY_ID: String(minActivityId),
			E2E_STATE_OPERATION: operation,
			E2E_STATE_SUBJECT: subject || '',
		}
	);
}

/**
 * Verify zero pre-existing Secure Storage state on a harness-owned site and
 * back up `wp-config.php` before any storage provisioning mutation.
 *
 * @param {Object} runtime Runtime descriptor from `readRuntimeState()`.
 * @param {string} prefix  Safe filename prefix for the `wp-config.php` backup.
 * @return {{ wpConfigPath: string, wpConfigBackup: string, scratchDir: string, baseExisted: boolean, preExistingEntries: string[] }} Teardown snapshot.
 */
export function prepareCleanHarnessStorage(runtime, prefix) {
	if (!isHarnessOwnedSite(runtime)) {
		throw new Error(
			'Refusing destructive Secure Storage mutation outside a fresh harness-owned self-bootstrapped site.'
		);
	}
	if (!/^[a-z0-9-]+$/i.test(prefix)) {
		throw new Error(`Invalid backup prefix: ${prefix}`);
	}

	const preState = JSON.parse(
		wpEval(
			`
			$site_root    = realpath( ABSPATH );
			$scratch_root = realpath( (string) getenv( 'E2E_STATE_SCRATCH_DIR' ) );
			$marker       = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
			if ( false === $site_root || false === $scratch_root
				|| ! str_starts_with( $site_root, $scratch_root . DIRECTORY_SEPARATOR )
				|| '' === $marker || ! is_file( $marker ) || is_link( $marker )
				|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup outside a verified harness-owned site.' );
			}
			if ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) || defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup: encrypted secrets path constant is already configured.' );
			}
			if ( false !== get_option( 'ran_booster_secrets_key_v1', false )
				|| null !== ( new RAN\\Secrets\\SiteKeyStore() )->load( false ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup: pre-existing encryption key detected.' );
			}
			$base = dirname( $site_root ) . '/.ran-booster';
			$base_existed = is_dir( $base ) && ! is_link( $base );
			$pre_entries  = array();
			if ( $base_existed ) {
				foreach ( scandir( $base ) ?: array() as $entry ) {
					if ( '.' !== $entry && '..' !== $entry ) {
						$pre_entries[] = $entry;
					}
				}
			}
			echo wp_json_encode( array(
				'baseExisted'        => $base_existed,
				'preExistingEntries' => $pre_entries,
			) );
			`,
			{ E2E_STATE_SCRATCH_DIR: runtime.scratchDir }
		)
	);

	const wpConfigPath = path.join(runtime.wpPath, 'wp-config.php');
	const wpConfigBackup = path.join(
		runtime.scratchDir,
		`${prefix}-wp-config.backup.php`
	);
	fs.copyFileSync(wpConfigPath, wpConfigBackup);

	return {
		wpConfigPath,
		wpConfigBackup,
		scratchDir: runtime.scratchDir,
		baseExisted: Boolean(preState.baseExisted),
		preExistingEntries: Array.isArray(preState.preExistingEntries)
			? preState.preExistingEntries
			: [],
	};
}

/**
 * Remove only a storage leaf proven to have been created inside the owned
 * `scratchDir` during the test run, clear the site encryption key option, and
 * restore the backed-up `wp-config.php`.
 *
 * @param {{ wpConfigPath: string, wpConfigBackup: string, scratchDir: string, baseExisted: boolean, preExistingEntries: string[] } | null} snapshot Teardown snapshot from `prepareCleanHarnessStorage`.
 */
export function restoreHarnessStorage(snapshot) {
	if (!snapshot) {
		return;
	}

	runTeardownSteps([
		[
			'php-storage-leaf-rollback',
			() => {
				wpEval(
					`
					$site_root    = realpath( ABSPATH );
					$scratch_root = realpath( (string) getenv( 'E2E_STATE_SCRATCH_DIR' ) );
					$marker       = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
					if ( false === $site_root || false === $scratch_root
						|| ! str_starts_with( $site_root, $scratch_root . DIRECTORY_SEPARATOR )
						|| '' === $marker || ! is_file( $marker ) || is_link( $marker )
						|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
						throw new RuntimeException( 'Refusing to clean Secure Storage state outside a verified harness-owned site.' );
					}
					delete_option( 'ran_booster_secrets_key_v1' );
					$pre_entries  = json_decode( (string) getenv( 'E2E_STATE_PRE_ENTRIES' ), true );
					$pre_entries  = is_array( $pre_entries ) ? $pre_entries : array();
					$base_existed = '1' === (string) getenv( 'E2E_STATE_BASE_EXISTED' );
					$configured   = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
						? constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
						: ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
							? rtrim( (string) constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ), '/' ) . '/ran-booster-store.json'
							: '' );
					if ( is_string( $configured ) && '' !== $configured ) {
						$leaf      = dirname( $configured );
						$leaf_name = basename( $leaf );
						$base      = dirname( $leaf );
						$parent    = dirname( $site_root );
						$real_leaf = realpath( $leaf );
						if ( false !== $real_leaf && '.ran-booster' === basename( $base )
							&& $base === $parent . '/.ran-booster'
							&& str_starts_with( $real_leaf, $base . DIRECTORY_SEPARATOR )
							&& str_starts_with( $real_leaf, $scratch_root . DIRECTORY_SEPARATOR )
							&& ! is_link( $leaf )
							&& ! in_array( $leaf_name, $pre_entries, true ) ) {
							foreach ( glob( $real_leaf . '/{,.}[!.,!..]*', GLOB_BRACE ) ?: array() as $entry ) {
								if ( is_file( $entry ) || is_link( $entry ) ) {
									unlink( $entry );
								}
							}
							rmdir( $real_leaf );
							if ( ! $base_existed && is_dir( $base ) && ! is_link( $base ) ) {
								$remaining = array_diff( scandir( $base ) ?: array(), array( '.', '..' ) );
								if ( array() === $remaining ) {
									rmdir( $base );
								}
							}
						}
					}
					`,
					{
						E2E_STATE_SCRATCH_DIR: snapshot.scratchDir,
						E2E_STATE_BASE_EXISTED: snapshot.baseExisted
							? '1'
							: '0',
						E2E_STATE_PRE_ENTRIES: JSON.stringify(
							snapshot.preExistingEntries
						),
					}
				);
			},
		],
		[
			'wp-config-restore',
			() => {
				if (fs.existsSync(snapshot.wpConfigBackup)) {
					fs.copyFileSync(
						snapshot.wpConfigBackup,
						snapshot.wpConfigPath
					);
					fs.rmSync(snapshot.wpConfigBackup, { force: true });
				}
			},
		],
	]);
}

/**
 * Wait two animation frames so emulated media changes (e.g. `forcedColors: 'active'`)
 * settle computed styles before layout or Axe checks run.
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {Promise<void>} Resolves after two animation frames.
 */
export async function waitForPaintSettle(page) {
	await page.evaluate(
		() =>
			new Promise((resolve) =>
				window.requestAnimationFrame(() =>
					window.requestAnimationFrame(resolve)
				)
			)
	);
}
