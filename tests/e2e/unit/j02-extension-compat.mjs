/**
 * Fail-closed beta compatibility allowlist evaluator for J02 Extensions smoke.
 *
 * Mirrors Layer 1 of scripts/verify-listed-extensions.php so J02 allows zero
 * compatible Install buttons ONLY on strict SemVer `-beta.<numeric>` Core
 * builds where every incompatible fixed-catalogue extension's mismatched API
 * pins appear verbatim in scripts/listed-extension-compat-allowlist.json.
 */

import fs from 'node:fs';

const ALLOWLIST_SCHEMA = 'ran-booster-listed-extension-compat-allowlist';
const ALLOWLIST_SCHEMA_VERSION = 1;
const SEMVER_PATTERN =
	/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-((?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/;
const NUMERIC_ID_PATTERN = /^(?:0|[1-9][0-9]*)$/;
const EXTENSION_ID_PATTERN = /^[a-z0-9][a-z0-9-]*$/;
const API_CONSTANT_PATTERN = /^RAN_BOOSTER_[A-Z0-9_]+_API_VERSION$/;
const TRACKING_ISSUE_PATTERN =
	/^https:\/\/github\.com\/RocketsAreNostalgic\/[A-Za-z0-9_.-]+\/issues\/[1-9][0-9]*$/;
const TOP_LEVEL_KEYS = ['entries', 'schema', 'schema_version'];
const ENTRY_KEYS = [
	'api_constant',
	'expected_pinned_version',
	'id',
	'tracking_issue',
];

function isPlainObjectWithExactKeys(value, expectedSortedKeys) {
	if (!value || typeof value !== 'object' || Array.isArray(value)) {
		return false;
	}
	const keys = Object.keys(value).sort();
	return (
		keys.length === expectedSortedKeys.length &&
		keys.every((key, idx) => key === expectedSortedKeys[idx])
	);
}

/**
 * Return true strictly for valid SemVer 2.0 `-beta.<numeric>` prereleases.
 *
 * @param {unknown} version Core plugin version string.
 * @return {boolean} True only for strict `-beta.<numeric>` SemVer strings.
 */
export function isBetaPrerelease(version) {
	if (typeof version !== 'string') {
		return false;
	}
	const match = SEMVER_PATTERN.exec(version);
	if (!match || !match[4]) {
		return false;
	}
	const prerelease = match[4].split('.');
	return (
		prerelease.length === 2 &&
		prerelease[0] === 'beta' &&
		NUMERIC_ID_PATTERN.test(prerelease[1])
	);
}

/**
 * Validate and index a parsed listed-extension compatibility allowlist document.
 *
 * @param {unknown} document Decoded JSON document.
 * @return {Map<string, Map<string, number>>} Index of extension id to API pin map.
 */
export function parseListedExtensionCompatAllowlist(document) {
	if (!isPlainObjectWithExactKeys(document, TOP_LEVEL_KEYS)) {
		throw new Error(
			'Allowlist top-level fields must be exactly schema, schema_version, and entries.'
		);
	}
	if (
		document.schema !== ALLOWLIST_SCHEMA ||
		document.schema_version !== ALLOWLIST_SCHEMA_VERSION ||
		!Array.isArray(document.entries)
	) {
		throw new Error('Allowlist schema or schema_version is invalid.');
	}

	const index = new Map();
	for (let i = 0; i < document.entries.length; i += 1) {
		const entry = document.entries[i];
		if (!isPlainObjectWithExactKeys(entry, ENTRY_KEYS)) {
			throw new Error(
				`Allowlist entry at index ${i} has unsupported or missing fields.`
			);
		}
		const {
			id,
			api_constant: apiConstant,
			expected_pinned_version: expectedPinnedVersion,
			tracking_issue: trackingIssue,
		} = entry;
		if (
			typeof id !== 'string' ||
			!EXTENSION_ID_PATTERN.test(id) ||
			typeof apiConstant !== 'string' ||
			!API_CONSTANT_PATTERN.test(apiConstant) ||
			!Number.isInteger(expectedPinnedVersion) ||
			expectedPinnedVersion <= 0 ||
			typeof trackingIssue !== 'string' ||
			!TRACKING_ISSUE_PATTERN.test(trackingIssue)
		) {
			throw new Error(
				`Allowlist entry at index ${i} contains invalid field values.`
			);
		}
		const byConstant = index.get(id) ?? new Map();
		if (byConstant.has(apiConstant)) {
			throw new Error(
				`Duplicate allowlist entry for ${id} / ${apiConstant}.`
			);
		}
		byConstant.set(apiConstant, expectedPinnedVersion);
		index.set(id, byConstant);
	}

	return index;
}

/**
 * Load and validate scripts/listed-extension-compat-allowlist.json from disk.
 *
 * @param {string} allowlistPath Absolute path to the allowlist JSON file.
 * @return {Map<string, Map<string, number>>} Validated allowlist index.
 */
export function loadListedExtensionCompatAllowlist(allowlistPath) {
	return parseListedExtensionCompatAllowlist(
		JSON.parse(fs.readFileSync(allowlistPath, 'utf8'))
	);
}

/**
 * Validate observed fixed-catalogue extension cards under the beta-only allowlist.
 *
 * @param {Object}                           params                Evaluation inputs.
 * @param {string}                           params.coreVersion    Active Core plugin version.
 * @param {Array<Object>}                    params.cards          Observed extension cards.
 * @param {Map<string, Map<string, number>>} params.allowlistIndex Validated allowlist index.
 * @return {{ ok: boolean, message: string }} Fail-closed verdict and diagnostic message.
 */
export function validateExtensionCardCompatibility({
	coreVersion,
	cards,
	allowlistIndex,
}) {
	const prefix =
		'Expected at least one compatible fixed-catalogue extension with an Install button';
	if (!Array.isArray(cards) || cards.length === 0) {
		return {
			ok: false,
			message: `${prefix} (no extension cards were returned).`,
		};
	}

	const betaAllowed = isBetaPrerelease(coreVersion);
	const unallowlisted = [];
	const invalidCards = [];

	for (const card of cards) {
		if (
			!Number.isInteger(card.requiredApisCount) ||
			card.requiredApisCount <= 0
		) {
			invalidCards.push(`${card.id || card.name} (empty required_apis)`);
			continue;
		}
		const mismatches = Array.isArray(card.mismatchedApis)
			? card.mismatchedApis
			: [];
		for (const mismatch of mismatches) {
			const hasValidCore =
				Number.isInteger(mismatch.coreVersion) &&
				mismatch.coreVersion > 0;
			const hasValidRequired =
				Number.isInteger(mismatch.requiredVersion) &&
				mismatch.requiredVersion > 0;
			const isAllowlisted =
				betaAllowed &&
				hasValidCore &&
				hasValidRequired &&
				mismatch.requiredVersion !== mismatch.coreVersion &&
				allowlistIndex.get(card.id)?.get(mismatch.apiConstant) ===
					mismatch.requiredVersion;
			if (!isAllowlisted) {
				const coreDisplay = hasValidCore
					? String(mismatch.coreVersion)
					: 'undefined';
				unallowlisted.push(
					`${card.id} pins ${mismatch.apiConstant}=${mismatch.requiredVersion} (Core ${coreDisplay})`
				);
			}
		}
	}

	if (invalidCards.length > 0) {
		return {
			ok: false,
			message: `${prefix}; invalid extension declaration(s): ${invalidCards.join('; ')}.`,
		};
	}

	if (unallowlisted.length > 0) {
		const versionDetail = betaAllowed
			? `Core ${coreVersion}`
			: `non-beta Core version '${coreVersion || '<empty>'}' (beta-only allowlist disabled)`;
		return {
			ok: false,
			message: `${prefix} on ${versionDetail}; unallowlisted API mismatch(es): ${unallowlisted.join('; ')}.`,
		};
	}

	if (!cards.some((card) => card.expectInstallButton)) {
		const nonMismatchCards = cards
			.filter(
				(card) =>
					!Array.isArray(card.mismatchedApis) ||
					card.mismatchedApis.length === 0
			)
			.map((card) => card.id || card.name);
		if (!betaAllowed || nonMismatchCards.length > 0) {
			const reason = !betaAllowed
				? `Core version '${coreVersion || '<empty>'}' is not a -beta prerelease`
				: `compatible extension(s) already installed without an Install button: ${nonMismatchCards.join(', ')}`;
			return { ok: false, message: `${prefix} (${reason}).` };
		}
	}

	return { ok: true, message: '' };
}
