/**
 * Browser contract for Install form release immutability warnings (#2133).
 *
 * Executes the real `assets/ran-booster-release-management-shared.js` and
 * `assets/ran-booster-release-management-create.js` clients in
 * Chromium against the exact markup contract rendered by
 * `views/packages/fields/deployment-policy.php`, verifying:
 * - Warning visibility and `aria-describedby` management when
 *   `allow_mutable_release_auto_updates` is Off vs On.
 * - Provider-scoped action link transitions between GitHub (external docs link
 *   with `target="_blank"`, `rel="noopener noreferrer"`, and screen-reader hint)
 *   and non-GitHub providers (same-tab Mutable release auto-update setting link).
 * - Immutable releases with unverified provenance (`publication_immutable=1`, `provenance_verified=0`)
 *   remain Automatic-eligible and hide the warning per `AutomaticEligibility`.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';

const REPO_ROOT = path.resolve(
	path.dirname(fileURLToPath(import.meta.url)),
	'../../..'
);
const UI_FOUNDATION_SCRIPT = path.join(
	REPO_ROOT,
	'assets/lib',
	JSON.parse(
		fs.readFileSync(
			path.join(REPO_ROOT, 'assets/lib/ran-booster-ui-manifest.json'),
			'utf8'
		)
	).foundation
);
const UI_FOUNDATION_URL = 'https://booster.test/assets/ui-foundation.js';
const CARDS_SCRIPT = path.join(REPO_ROOT, 'assets/ran-booster-cards.js');
const HTMX_SCRIPT = path.join(REPO_ROOT, 'assets/lib/htmx/htmx.min.js');
const RELEASE_MANAGEMENT_SHARED_SCRIPT = path.join(
	REPO_ROOT,
	'assets/ran-booster-release-management-shared.js'
);
const RELEASE_MANAGEMENT_CREATE_SCRIPT = path.join(
	REPO_ROOT,
	'assets/ran-booster-release-management-create.js'
);

const GITHUB_DOCS_URL =
	'https://docs.github.com/en/code-security/supply-chain-security/understanding-your-software-supply-chain/immutable-releases';
const MUTABLE_SETTINGS_URL =
	'https://booster.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates';
const INSTALL_PAGE_URL = 'https://booster.test/wp-admin/install-plugin';
const AJAX_URL = 'https://booster.test/wp-admin/admin-ajax.php';
const ADMIN_POST_URL = 'https://booster.test/wp-admin/admin-post.php';

function buildInstallFormHtml({
	allowMutable,
	initialSource = 'release_asset',
	initialBranchValue = '',
	initialBranchDisabled = false,
	includePreviewSwitch = false,
}) {
	const allowAttr = allowMutable ? '1' : '0';
	const releasePressed = initialSource === 'release_asset' ? 'true' : 'false';
	const branchPressed = initialSource === 'branch' ? 'true' : 'false';
	const branchPaneHidden = initialSource === 'release_asset' ? ' hidden' : '';
	const branchDisabledAttr = initialBranchDisabled ? ' disabled' : '';
	const releaseChannelMarkup = includePreviewSwitch
		? `<fieldset class="ran-booster-release-track-control" data-ran-booster-release-channel-control><legend class="screen-reader-text">Release track</legend><label id="ran-booster-release-channel-plugin-label" class="ran-booster-settings__switch-label" for="ran-booster-release-channel-plugin">Include preview releases</label><div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="release-channel"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input id="ran-booster-release-channel-plugin" type="checkbox" role="switch" aria-labelledby="ran-booster-release-channel-plugin-label" aria-describedby="ran-booster-release-channel-description-plugin" name="release_channel" value="prerelease" data-ran-booster-release-channel><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-draft-intent" data-ran-booster-badge data-ran-booster-badge-intent="draft" data-ran-booster-toggle-status role="status">Inactive</span></div><p id="ran-booster-release-channel-description-plugin" class="description">Preview also includes alpha, beta and release-candidate builds. Drafts remain excluded.</p></fieldset>`
		: '<input type="hidden" name="release_channel" value="stable" />';
	return `<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Install Plugin</title><style>button,input,select{min-height:24px}[data-ran-booster-ui-switch-fallback][hidden]{display:none}</style></head>
<body>
<main id="wpbody-content" class="ran-booster-admin">
	<h1>Install Plugin</h1>
	<form
		id="ran-booster-package-create-form"
		data-ran-booster-package-create="1"
		data-ran-booster-repository-found="1"
	>
		<input type="hidden" name="ran_booster[action]" value="install" />
		<label for="ran-booster-provider">Provider</label>
		<select id="ran-booster-provider" name="ran_booster[provider]" class="ran-booster-provider-input">
			<option value="gh" data-label="GitHub" selected>GitHub</option>
			<option value="bb" data-label="Bitbucket">Bitbucket</option>
		</select>
		<label for="ran-booster-repository-name">Repository</label>
		<input id="ran-booster-repository-name" type="text" name="ran_booster[repository]" class="ran-booster-repository-input" value="owner/example" />

		<div data-ran-booster-source-card="release_asset">
			<button id="ran-booster-source-tab-release_asset" type="button" data-ran-booster-source-choice="release_asset" aria-pressed="${releasePressed}">
				<span id="ran-booster-source-tab-release_asset-heading" data-ran-booster-source-heading>Published releases</span>
			</button>
			<span id="ran-booster-source-tab-release_asset-badge" data-ran-booster-source-badge hidden></span>
			<small id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description>Install published releases.</small>
			<span id="ran-booster-source-tab-release_asset-meta" data-ran-booster-source-meta hidden></span>
		</div>
		<div data-ran-booster-source-card="branch">
			<button id="ran-booster-source-tab-branch" type="button" data-ran-booster-source-choice="branch" aria-pressed="${branchPressed}">
				<span id="ran-booster-source-tab-branch-heading" data-ran-booster-source-heading>Branch</span>
			</button>
			<span id="ran-booster-source-tab-branch-badge" data-ran-booster-source-badge hidden></span>
			<small id="ran-booster-source-tab-branch-description" data-ran-booster-source-description>Install from branch.</small>
		</div>

		<div data-ran-booster-source-pane="branch"${branchPaneHidden}>
			<label for="ran-booster-repository-branch">Repository branch</label>
			<input id="ran-booster-repository-branch" type="text" name="ran_booster[branch]" class="ran-booster-branch-input" value="${initialBranchValue}"${branchDisabledAttr} />
		</div>

		<div data-ran-booster-release-setup>
			<input type="hidden" name="release_id" value="" />
			<input type="hidden" name="release_tag" value="" />
			<input type="hidden" name="release_fingerprint" value="" />
			<input type="hidden" name="ran_booster_release_install_nonce" value="" />
			${releaseChannelMarkup}
			<input type="hidden" name="ran_booster_release_install_another" value="" />
			<div id="ran-booster-prospective-status" data-ran-booster-release-status hidden>
				<p data-ran-booster-release-status-heading></p>
				<p data-ran-booster-release-status-message></p>
			</div>
			<div id="ran-booster-prospective-candidates" data-ran-booster-release-candidates hidden>
				<label for="ran-booster-release-select">Release</label>
				<select id="ran-booster-release-select" data-ran-booster-release-select></select>
			</div>
			<button type="submit" formaction="${ADMIN_POST_URL}" formmethod="post" name="action" value="ran_booster_release_install" data-ran-booster-release-install hidden tabindex="-1" aria-hidden="true"></button>
		</div>

		<label for="ran-booster-deployment-policy">Updates</label>
		<select
			id="ran-booster-deployment-policy"
			name="ran_booster[deployment_policy]"
			class="ran-booster-deployment-policy-input"
			aria-describedby="ran-booster-deployment-policy-description"
		>
			<option value="disabled">Disabled</option>
			<option value="manual">Manual</option>
			<option value="automatic" selected>Automatic</option>
		</select>
		<p id="ran-booster-deployment-policy-description">Manual waits for an administrator. Automatic installs validated releases.</p>

		<div
			id="ran-booster-release-not-immutable-warning"
			class="notice notice-warning inline ran-wp-ui-notice is-warning"
			data-ran-booster-create-release-not-immutable-warning
			data-ran-booster-allow-mutable-release-auto-updates="${allowAttr}"
			data-ran-booster-mutable-settings-url="${MUTABLE_SETTINGS_URL}"
			data-ran-booster-github-docs-url="${GITHUB_DOCS_URL}"
			data-ran-booster-ui-notice
			data-ran-booster-ui-notice-intent="warning"
			hidden
		>
			<div class="ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p data-ran-booster-create-release-not-immutable-message></p>
			</div>
			<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>
				<a
					class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link"
					data-ran-booster-create-release-not-immutable-action
					href="${GITHUB_DOCS_URL}"
					target="_blank"
					rel="noopener noreferrer"
				>Immutable releases documentation <span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span></a>
			</div>
		</div>

		<div data-ran-booster-branch-install-actions>
			<button type="submit" data-ran-booster-install-submit="primary">Install plugin</button>
		</div>
	</form>
</main>
</body>
</html>`;
}

function buildCandidatesFragment(provider, channel = 'stable') {
	const trackLabel =
		channel === 'prerelease' ? 'Preview track' : 'Stable track';
	if (provider === 'bb') {
		return `<div id="ran-booster-prospective-candidates" data-ran-booster-release-candidates data-ran-booster-prospective-list-fragment data-state="available">
			<label for="ran-booster-release-select">Release</label>
			<select id="ran-booster-release-select" name="ran_booster_release_candidate" data-ran-booster-release-select>
				<option
					value="bb-2.0.0"
					data-release-tag="v2.0.0"
					data-release-version="2.0.0"
					data-publication-immutable="0"
					data-provenance-verified="0"
					selected
				>v2.0.0</option>
			</select>
		</div>
		<span id="ran-booster-source-tab-release_asset-badge" data-ran-booster-source-badge hx-swap-oob="outerHTML"><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Available</span></span>
		<small id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description hx-swap-oob="outerHTML">v2.0.0 · ${trackLabel}</small>
		<span id="ran-booster-source-tab-release_asset-meta" data-ran-booster-source-meta hidden hx-swap-oob="outerHTML"></span>
		<div id="ran-booster-prospective-status" class="screen-reader-text" data-ran-booster-release-status hx-swap-oob="outerHTML"><p data-ran-booster-release-status-heading>Releases loaded</p><p data-ran-booster-release-status-message>1 release found.</p></div>`;
	}
	return `<div id="ran-booster-prospective-candidates" data-ran-booster-release-candidates data-ran-booster-prospective-list-fragment data-state="available">
		<label for="ran-booster-release-select">Release</label>
		<select id="ran-booster-release-select" name="ran_booster_release_candidate" data-ran-booster-release-select>
			<option
				value="gh-1.2.3"
				data-release-tag="v1.2.3"
				data-release-version="1.2.3"
				data-publication-immutable="0"
				data-provenance-verified="0"
				selected
			>v1.2.3</option>
			<option
				value="gh-1.2.4"
				data-release-tag="v1.2.4"
				data-release-version="1.2.4"
				data-publication-immutable="1"
				data-provenance-verified="0"
			>v1.2.4</option>
		</select>
	</div>
	<span id="ran-booster-source-tab-release_asset-badge" data-ran-booster-source-badge hx-swap-oob="outerHTML"><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Available</span></span>
	<small id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description hx-swap-oob="outerHTML">v1.2.3 · ${trackLabel}</small>
	<span id="ran-booster-source-tab-release_asset-meta" data-ran-booster-source-meta hidden hx-swap-oob="outerHTML"></span>
	<div id="ran-booster-prospective-status" class="screen-reader-text" data-ran-booster-release-status hx-swap-oob="outerHTML"><p data-ran-booster-release-status-heading>Releases loaded</p><p data-ran-booster-release-status-message>2 releases found.</p></div>`;
}

async function mountInstallForm(
	page,
	{
		allowMutable,
		initialSource = 'release_asset',
		initialBranchValue = '',
		initialBranchDisabled = false,
		includePreviewSwitch = false,
	}
) {
	const pageErrors = [];
	const consoleErrors = [];
	const ajaxPosts = [];
	const adminPosts = [];
	page.on('pageerror', (error) => pageErrors.push(error.message));
	page.on('console', (msg) => {
		if (msg.type() === 'error') {
			consoleErrors.push(msg.text());
		}
	});

	await page.unroute('https://booster.test/**').catch(() => {});
	await page.route('https://booster.test/**', async (route) => {
		const request = route.request();
		if (request.url() === INSTALL_PAGE_URL) {
			await route.fulfill({
				status: 200,
				contentType: 'text/html; charset=utf-8',
				body: buildInstallFormHtml({
					allowMutable,
					initialSource,
					initialBranchValue,
					initialBranchDisabled,
					includePreviewSwitch,
				}),
			});
			return;
		}
		if (request.url() === UI_FOUNDATION_URL) {
			await route.fulfill({
				status: 200,
				contentType: 'application/javascript; charset=utf-8',
				body: fs.readFileSync(UI_FOUNDATION_SCRIPT, 'utf8'),
			});
			return;
		}
		if (request.url() === AJAX_URL) {
			const postData = request.postData() || '';
			ajaxPosts.push(postData);
			if (postData.includes('ran_booster_release_inspect')) {
				await route.fulfill({
					status: 200,
					contentType: 'text/html; charset=utf-8',
					body: `<div data-ran-booster-prospective-inspect-fragment data-state="ready" data-release-id="gh-1.2.3" data-release-tag="v1.2.3" data-fingerprint="v2:${'a'.repeat(64)}" data-install-nonce="nonce-install-1"></div>`,
				});
				return;
			}
			const params = new URLSearchParams(postData);
			const providerMatch = postData.match(
				/name="ran_booster\[provider\]"\r?\n\r?\n([^\r\n]+)/
			);
			const provider = (
				params.get('ran_booster[provider]') ||
				(providerMatch ? providerMatch[1] : '') ||
				'gh'
			).trim();
			const channel = (params.get('release_channel') || 'stable').trim();
			await route.fulfill({
				status: 200,
				contentType: 'text/html; charset=utf-8',
				body: buildCandidatesFragment(provider, channel),
			});
			return;
		}
		if (request.url() === ADMIN_POST_URL) {
			adminPosts.push(request.postData() || '');
			await route.fulfill({ status: 204, body: '' });
			return;
		}
		await route.abort();
	});

	await page.goto(INSTALL_PAGE_URL);
	if (includePreviewSwitch) {
		for (const file of [
			'node_modules/react/umd/react.production.min.js',
			'node_modules/react-dom/umd/react-dom.production.min.js',
		]) {
			await page.addScriptTag({ path: path.join(REPO_ROOT, file) });
		}
	}
	await page.evaluate(
		({ ajaxUrl, withUi }) => {
			window.wp = {
				i18n: {
					__: (text) => text,
					isRTL: () => false,
					sprintf: (tpl, ...args) => {
						let i = 0;
						return tpl.replace(
							/%(?:(\d+)\$)?[ds]/g,
							(_, p) =>
								`${(p ? args[Number(p) - 1] : args[i++]) ?? ''}`
						);
					},
				},
				a11y: { speak: () => {} },
				domReady: (fn) => fn(),
			};
			if (withUi) {
				const jsx = (type, { children, ...rest } = {}, key) =>
					window.React.createElement(
						type,
						key === undefined ? rest : { ...rest, key },
						...(children === undefined ? [] : [children])
					);
				window.ReactJSXRuntime = {
					Fragment: window.React.Fragment,
					jsx,
					jsxs: jsx,
				};
				window.wp.element = Object.assign({}, window.React, {
					createRoot: window.ReactDOM.createRoot,
					flushSync: window.ReactDOM.flushSync,
				});
			}
			window.ranBoosterReleaseManagement = {
				ajaxUrl,
				adminPostUrl: 'https://booster.test/wp-admin/admin-post.php',
				type: 'plugin',
				supportedProviders: ['gh', 'bb'],
				oneShotProviders: [],
				actions: {
					listCandidates: 'ran_booster_release_list_candidates',
					inspect: 'ran_booster_release_inspect',
					install: 'ran_booster_release_install',
				},
				nonces: {
					listCandidates: 'nonce-list',
					inspect: 'nonce-inspect',
					install: 'nonce-install',
					installOneShot: {},
				},
			};
		},
		{ ajaxUrl: AJAX_URL, withUi: includePreviewSwitch }
	);

	if (includePreviewSwitch) {
		await page.addScriptTag({ url: UI_FOUNDATION_URL, type: 'module' });
		await page.waitForFunction(() => Boolean(window.ranBoosterUI?.Switch));
		await page.addScriptTag({ path: CARDS_SCRIPT });
	}
	await page.addScriptTag({ path: HTMX_SCRIPT });
	await page.addScriptTag({ path: RELEASE_MANAGEMENT_SHARED_SCRIPT });
	await page.addScriptTag({ path: RELEASE_MANAGEMENT_CREATE_SCRIPT });

	return {
		ajaxPosts,
		adminPosts,
		assertClean() {
			expect(pageErrors, 'Uncaught page errors').toEqual([]);
			expect(consoleErrors, 'Console errors').toEqual([]);
		},
	};
}

test.describe('J18: Install form release immutability warning @smoke', () => {
	test('toggles warning, cleans aria-describedby, and switches link across GitHub and non-GitHub providers', async ({
		page,
	}) => {
		const runtime = await mountInstallForm(page, { allowMutable: false });

		const warning = page.locator(
			'[data-ran-booster-create-release-not-immutable-warning]'
		);
		const message = page.locator(
			'[data-ran-booster-create-release-not-immutable-message]'
		);
		const actionLink = page.locator(
			'[data-ran-booster-create-release-not-immutable-action]'
		);
		const policySelect = page.locator('#ran-booster-deployment-policy');
		const providerSelect = page.locator('#ran-booster-provider');
		const releaseSelect = page.locator('[data-ran-booster-release-select]');

		// 1. GitHub + mutable setting OFF + Automatic shows warning with GitHub external docs link.
		await expect(warning).toBeVisible();
		await expect(message).toHaveText(
			"Automatic won't install 1.2.3: the release isn't immutable."
		);
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning'
		);
		await expect(actionLink).toHaveAttribute('href', GITHUB_DOCS_URL);
		await expect(actionLink).toHaveAttribute('target', '_blank');
		await expect(actionLink).toHaveAttribute('rel', 'noopener noreferrer');
		await expect(actionLink).toContainText(
			'Immutable releases documentation'
		);
		await expect(actionLink.locator('.screen-reader-text')).toHaveText(
			' (opens in a new tab)'
		);

		// 2. Switching Updates to Manual hides warning and cleans up aria-describedby.
		await policySelect.selectOption('manual');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);
		await policySelect.selectOption('automatic');
		await expect(warning).toBeVisible();

		// 3. Switching provider to Bitbucket transitions to internal settings link without GitHub URL or new-tab attrs.
		await providerSelect.selectOption('bb');
		await expect(message).toHaveText(
			"Automatic won't install 2.0.0: the release isn't immutable."
		);
		await expect(warning).toBeVisible();
		await expect(actionLink).toHaveAttribute('href', MUTABLE_SETTINGS_URL);
		await expect(actionLink).not.toHaveAttribute('target', /.*/);
		await expect(actionLink).not.toHaveAttribute('rel', /.*/);
		await expect(actionLink).toHaveText(
			'Mutable release auto-update setting'
		);
		await expect(actionLink.locator('.screen-reader-text')).toHaveCount(0);

		// 4. Switching back to GitHub restores GitHub docs link for mutable release, and hides warning for immutable release even when provenance is unverified.
		await providerSelect.selectOption('gh');
		await expect(releaseSelect).toHaveValue('gh-1.2.3');
		await expect(message).toHaveText(
			"Automatic won't install 1.2.3: the release isn't immutable."
		);
		await expect(actionLink).toHaveAttribute('href', GITHUB_DOCS_URL);
		await expect(actionLink).toHaveAttribute('target', '_blank');
		await expect(actionLink).toHaveAttribute('rel', 'noopener noreferrer');
		await expect(actionLink).toContainText(
			'Immutable releases documentation'
		);
		await expect(actionLink.locator('.screen-reader-text')).toHaveText(
			' (opens in a new tab)'
		);
		await releaseSelect.selectOption('gh-1.2.4');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);

		runtime.assertClean();
	});

	test('suppresses warning and preserves aria-describedby when allow_mutable_release_auto_updates is enabled', async ({
		page,
	}) => {
		const runtime = await mountInstallForm(page, { allowMutable: true });

		const warning = page.locator(
			'[data-ran-booster-create-release-not-immutable-warning]'
		);
		const policySelect = page.locator('#ran-booster-deployment-policy');
		const providerSelect = page.locator('#ran-booster-provider');
		const releaseSelect = page.locator('[data-ran-booster-release-select]');

		// Candidates load for GitHub non-immutable release under Automatic policy, yet warning remains hidden.
		await expect(releaseSelect).toHaveValue('gh-1.2.3');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);

		// Switching to Bitbucket with Automatic policy also keeps warning hidden and aria-describedby clean.
		await providerSelect.selectOption('bb');
		await expect(releaseSelect).toHaveValue('bb-2.0.0');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);

		// Switching policy manual -> automatic still keeps warning suppressed.
		await policySelect.selectOption('manual');
		await policySelect.selectOption('automatic');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);

		runtime.assertClean();
	});

	test('omits >191-byte hidden branch field on prospective release requests and re-enables it after history restore (#1690)', async ({
		page,
	}) => {
		const longBranch = 'b'.repeat(220);
		const switchSource = (source) =>
			page.evaluate((nextSource) => {
				const form = document.getElementById(
					'ran-booster-package-create-form'
				);
				form.querySelector(
					'[data-ran-booster-source-choice="release_asset"]'
				).setAttribute(
					'aria-pressed',
					nextSource === 'release_asset' ? 'true' : 'false'
				);
				form.querySelector(
					'[data-ran-booster-source-choice="branch"]'
				).setAttribute(
					'aria-pressed',
					nextSource === 'branch' ? 'true' : 'false'
				);
				form.querySelector(
					'[data-ran-booster-source-pane="branch"]'
				).hidden = nextSource !== 'branch';
				form.dispatchEvent(
					new CustomEvent('ran-booster:package-source-changed', {
						bubbles: true,
						detail: { source: nextSource },
					})
				);
			}, source);
		const assertZeroAxeViolations = async (state) => {
			const scan = await scanBoosterAccessibility(page, {
				journey: 'J18',
				state,
			});
			expect(scan.violationCount).toBe(0);
		};

		const runtime = await mountInstallForm(page, {
			allowMutable: false,
			initialSource: 'branch',
			initialBranchValue: longBranch,
		});
		const branchInput = page.locator('#ran-booster-repository-branch');

		// 1. Background list_candidates runs while Branch is still active and omits ran_booster[branch].
		await expect.poll(() => runtime.ajaxPosts.length).toBe(1);
		expect(runtime.ajaxPosts[0]).toContain(
			'ran_booster_release_list_candidates'
		);
		expect(runtime.ajaxPosts[0]).not.toContain('ran_booster[branch]');
		await expect(branchInput).toBeEnabled();
		await expect(branchInput).toHaveValue(longBranch);
		await assertZeroAxeViolations('branch-active-long-branch');

		// 2. Switching to Releases disables ran_booster[branch] while preserving its value; inspect & install omit it.
		await switchSource('release_asset');
		await expect(branchInput).toBeDisabled();
		await expect(branchInput).toHaveValue(longBranch);
		await assertZeroAxeViolations('releases-active-branch-disabled');

		await page
			.locator('[data-ran-booster-install-submit="primary"]')
			.click();
		await expect.poll(() => runtime.ajaxPosts.length).toBe(2);
		expect(runtime.ajaxPosts[1]).toContain('ran_booster_release_inspect');
		expect(runtime.ajaxPosts[1]).not.toContain('ran_booster[branch]');
		await expect.poll(() => runtime.adminPosts.length).toBe(1);
		expect(runtime.adminPosts[0]).toContain(
			'action=ran_booster_release_install'
		);
		expect(runtime.adminPosts[0]).not.toContain('ran_booster%5Bbranch%5D');
		expect(runtime.adminPosts[0]).not.toContain('ran_booster[branch]');

		// 3. Switching back to Branch re-enables ran_booster[branch] with the 220-byte value intact.
		await switchSource('branch');
		await expect(branchInput).toBeEnabled();
		await expect(branchInput).toHaveValue(longBranch);
		runtime.assertClean();

		// 4. HTMX history-restore regression (S1): mounting with Releases active and branch snapshotted disabled
		//    still re-enables ran_booster[branch] when switching back to Branch.
		const restored = await mountInstallForm(page, {
			allowMutable: false,
			initialSource: 'release_asset',
			initialBranchValue: longBranch,
			initialBranchDisabled: true,
		});
		await expect(branchInput).toBeDisabled();
		await switchSource('branch');
		await expect(branchInput).toBeEnabled();
		await expect(branchInput).toHaveValue(longBranch);
		restored.assertClean();
	});

	test('syncs mounted @wordpress/ui Switch aria-checked, status pill, and track summary on preview toggle (#2866)', async ({
		page,
	}) => {
		const runtime = await mountInstallForm(page, {
			allowMutable: true,
			includePreviewSwitch: true,
		});
		const switchBtn = page.locator(
			'[data-ran-booster-ui-switch="release-channel"][data-ran-booster-ui-mounted] button[role="switch"]'
		);
		const statusPill = page.locator('[data-ran-booster-toggle-status]');
		const summary = page.locator(
			'#ran-booster-source-tab-release_asset-description'
		);
		const expectTrack = async (on) => {
			await expect(switchBtn).toHaveAttribute('aria-checked', String(on));
			await expect(statusPill).toHaveText(on ? 'Active' : 'Inactive');
			await expect(statusPill).toHaveAttribute(
				'data-ran-booster-badge-intent',
				on ? 'stable' : 'draft'
			);
			await expect(summary).toHaveText(
				`v1.2.3 · ${on ? 'Preview' : 'Stable'} track`
			);
		};
		await expectTrack(false);
		await switchBtn.click();
		await expect(switchBtn).toBeFocused();
		await expectTrack(true);
		await expect
			.poll(() =>
				runtime.ajaxPosts.some((b) =>
					b.includes('release_channel=prerelease')
				)
			)
			.toBe(true);
		await page.keyboard.press('Space');
		await expect(switchBtn).toBeFocused();
		await expectTrack(false);
		await switchBtn.click();
		await expectTrack(true);
		await page.evaluate(() =>
			document.getElementById('ran-booster-package-create-form')?.reset()
		);
		await expect(switchBtn).toHaveAttribute('aria-checked', 'false');
		await expect(statusPill).toHaveText('Inactive');
		const scan = await scanBoosterAccessibility(page, {
			journey: 'J18',
			state: 'install-preview-switch-synced',
		});
		expect(scan.violationCount).toBe(0);
		runtime.assertClean();
	});
});
