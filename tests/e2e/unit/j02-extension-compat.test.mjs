/**
 * Unit checks for J02 Extensions beta-only compatibility allowlist guard.
 */

import assert from 'node:assert/strict';
import test from 'node:test';
import { REPO_ROOT } from '../helpers/wp-env.mjs';
import {
	isBetaPrerelease,
	loadListedExtensionCompatAllowlist,
	parseListedExtensionCompatAllowlist,
	validateExtensionCardCompatibility,
} from './j02-extension-compat.mjs';

const BB = 'ran-booster-bitbucket';
const WPP = 'ran-booster-wp-pusher-migrator';
const PROV_API = 'RAN_BOOSTER_PROVIDER_API_VERSION';
const ADDON_API = 'RAN_BOOSTER_ADDON_API_VERSION';
const PORT_API = 'RAN_BOOSTER_PORTABILITY_API_VERSION';
const allow = (id, api, version, num) => ({
	id,
	api_constant: api,
	expected_pinned_version: version,
	tracking_issue: `https://github.com/RocketsAreNostalgic/${id}/issues/${num}`,
});
const doc = (entries) => ({
	schema: 'ran-booster-listed-extension-compat-allowlist',
	schema_version: 1,
	entries,
});
const card = (id, name, pairs, expectInstallButton = false) => ({
	id,
	name,
	expectInstallButton,
	requiredApisCount: 2,
	mismatchedApis: pairs.map(
		([apiConstant, requiredVersion, coreVersion]) => ({
			apiConstant,
			requiredVersion,
			coreVersion,
		})
	),
});

const ALLOWLIST = parseListedExtensionCompatAllowlist(
	doc([
		allow(BB, PROV_API, 15, 149),
		allow(BB, ADDON_API, 17, 149),
		allow(WPP, PORT_API, 5, 115),
	])
);
const MISMATCHED = [
	card(BB, 'Bitbucket Cloud', [
		[PROV_API, 15, 17],
		[ADDON_API, 17, 18],
	]),
	card(WPP, 'WP Pusher Migrator', [[PORT_API, 5, 6]]),
];
const check = (coreVersion, cards, allowlistIndex = ALLOWLIST) =>
	validateExtensionCardCompatibility({ coreVersion, cards, allowlistIndex });

test('isBetaPrerelease admits strict -beta.<numeric> and fails closed otherwise', () => {
	assert.equal(isBetaPrerelease('1.0.0-beta.58'), true);
	assert.equal(isBetaPrerelease('1.0.0-beta.0'), true);
	const rejected =
		'1.0.0-rc.1 1.0.0 1.0.0-alpha.1 1.0.0-beta 1.0.0-beta.01 1.0.0-beta.58.rc 1.0.0+meta'
			.split(' ')
			.concat('');
	for (const v of rejected) {
		assert.equal(isBetaPrerelease(v), false, v);
	}
});

test('allows zero Install buttons only on -beta when every mismatch is allowlisted', () => {
	assert.equal(check('1.0.0-beta.58', MISMATCHED).ok, true);
	for (const v of ['1.0.0-rc.1', '1.0.0', '']) {
		const res = check(v, MISMATCHED);
		assert.equal(res.ok, false, v);
		assert.match(res.message, /non-beta Core version/i);
	}
	const partial = new Map([[BB, new Map([[PROV_API, 15]])]]);
	const partialRes = check('1.0.0-beta.58', MISMATCHED, partial);
	assert.equal(partialRes.ok, false);
	assert.match(partialRes.message, /RAN_BOOSTER_ADDON_API_VERSION=17/);
	const undef = card(WPP, 'WP Pusher Migrator', [[PORT_API, 5, null]]);
	const installed = card(BB, 'Bitbucket Cloud', []);
	assert.equal(check('1.0.0-beta.58', [undef]).ok, false);
	assert.equal(check('1.0.0-beta.58', [installed]).ok, false);
	const dup = allow(BB, PROV_API, 15, 149);
	const parseDup = () => parseListedExtensionCompatAllowlist(doc([dup, dup]));
	assert.throws(parseDup, /Duplicate/);
	const live = `${REPO_ROOT}/scripts/listed-extension-compat-allowlist.json`;
	assert.equal(loadListedExtensionCompatAllowlist(live) instanceof Map, true);
});
