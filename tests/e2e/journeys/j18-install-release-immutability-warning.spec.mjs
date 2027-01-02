/**
 * Browser contract for Install form release immutability warnings (#2133),
 * declarative HTMX prospective discovery/installs (#2887), and WCAG 2.2 AA
 * live-region / Retry focus / concurrency / non-leakage invariants.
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
	const releaseChecked = initialSource === 'release_asset' ? ' checked' : '';
	const branchChecked = initialSource === 'branch' ? ' checked' : '';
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
		<input type="hidden" name="_wpnonce" value="parent-branch-nonce" />
		<input type="hidden" name="_wp_http_referer" value="/wp-admin/admin.php?page=ran-booster-plugins-create" />
		<input type="hidden" name="ran_booster[action]" value="install-plugin" />
		<label for="ran-booster-provider">Provider</label>
		<select id="ran-booster-provider" name="ran_booster[provider]" class="ran-booster-provider-input">
			<option value="gh" data-label="GitHub" selected>GitHub</option>
			<option value="bb" data-label="Bitbucket">Bitbucket</option>
		</select>
		<label for="ran-booster-repository-name">Repository</label>
		<input id="ran-booster-repository-name" type="text" name="ran_booster[repository]" class="ran-booster-repository-input" value="owner/example" />

		<fieldset>
			<legend class="screen-reader-text">Update source</legend>
			<div data-ran-booster-source-card="release_asset">
				<input id="ran-booster-source-tab-release_asset" type="radio" name="ran_booster_source_choice" value="release_asset" data-ran-booster-source-choice="release_asset"${releaseChecked} />
				<label for="ran-booster-source-tab-release_asset" class="ran-booster-source-choice__trigger">
					<span id="ran-booster-source-tab-release_asset-heading" data-ran-booster-source-heading>Published releases</span>
				</label>
				<span id="ran-booster-source-tab-release_asset-badge" data-ran-booster-source-badge hidden></span>
				<small id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description>Install published releases.</small>
				<span id="ran-booster-source-tab-release_asset-meta" data-ran-booster-source-meta hidden></span>
			</div>
			<div data-ran-booster-source-card="branch">
				<input id="ran-booster-source-tab-branch" type="radio" name="ran_booster_source_choice" value="branch" data-ran-booster-source-choice="branch"${branchChecked} />
				<label for="ran-booster-source-tab-branch" class="ran-booster-source-choice__trigger">
					<span id="ran-booster-source-tab-branch-heading" data-ran-booster-source-heading>Branch</span>
				</label>
				<span id="ran-booster-source-tab-branch-badge" data-ran-booster-source-badge hidden></span>
				<small id="ran-booster-source-tab-branch-description" data-ran-booster-source-description>Install from branch.</small>
			</div>
		</fieldset>

		<div data-ran-booster-source-pane="branch"${branchPaneHidden}>
			<label for="ran-booster-repository-branch">Repository branch</label>
			<input id="ran-booster-repository-branch" type="text" name="ran_booster[branch]" class="ran-booster-branch-input" value="${initialBranchValue}"${branchDisabledAttr} />
		</div>

		<div
			id="ran-booster-source-pane-release_asset"
			data-ran-booster-release-setup
			hx-post="${AJAX_URL}"
			hx-target="#ran-booster-prospective-candidates"
			hx-swap="outerHTML"
			hx-sync="this:replace"
			hx-params="none"
			hx-trigger="ran-booster:prospective-discover"
		>
			${releaseChannelMarkup}
			<div id="ran-booster-prospective-status" role="status" aria-live="polite" aria-atomic="true" data-ran-booster-release-status>
				<div class="ran-booster-release-status" data-ran-booster-release-status-inner hidden>
					<p data-ran-booster-release-status-heading>Published releases</p>
					<p>
						<span data-ran-booster-release-status-message>Choose a repository, then select Releases.</span>
						<button id="ran-booster-prospective-switch-branch" type="button" data-ran-booster-release-switch-branch hidden>Use branch</button>
					</p>
					<button id="ran-booster-prospective-retry" type="button" data-ran-booster-release-retry hidden>Retry release check</button>
				</div>
			</div>
			<template id="ran-booster-prospective-unavailable-template" data-card-description="Published releases could not be checked right now.">
				<div class="ran-booster-release-status" data-ran-booster-release-status-inner>
					<p data-ran-booster-release-status-heading>Published releases could not be checked</p>
					<p>
						<span data-ran-booster-release-status-message>Repository access or the Git provider may be temporarily unavailable.</span>
						<button id="ran-booster-prospective-switch-branch" type="button" data-ran-booster-release-switch-branch>Use branch</button>
					</p>
					<button id="ran-booster-prospective-retry" type="button" data-ran-booster-release-retry>Retry release check</button>
				</div>
				<span data-ran-booster-unavailable-badge><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Unavailable</span></span>
			</template>
			<div id="ran-booster-prospective-candidates" data-ran-booster-release-candidates hidden>
				<label for="ran-booster-release-select">Release</label>
				<select id="ran-booster-release-select" name="ran_booster_release_candidate" data-ran-booster-release-select></select>
			</div>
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
	<div hidden data-ran-booster-connect-release-dialog-host></div>
</main>
</body>
</html>`;
}

function buildCandidatesFragment(
	provider,
	channel = 'stable',
	selectedId = ''
) {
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
					data-card-description="v2.0.0 · ${trackLabel}"
					data-publication-immutable="0"
					data-provenance-verified="0"
					selected
				>v2.0.0</option>
			</select>
		</div>
		<span id="ran-booster-source-tab-release_asset-badge" data-ran-booster-source-badge hx-swap-oob="outerHTML"><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Available</span></span>
		<small id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description hx-swap-oob="outerHTML">v2.0.0 · ${trackLabel}</small>
		<span id="ran-booster-source-tab-release_asset-meta" data-ran-booster-source-meta hidden hx-swap-oob="outerHTML"></span>
		<div id="ran-booster-prospective-status" hx-swap-oob="innerHTML"><div class="ran-booster-release-status screen-reader-text" data-ran-booster-release-status-inner><p data-ran-booster-release-status-heading>Releases loaded</p><p><span data-ran-booster-release-status-message>1 release found.</span></p></div></div>`;
	}
	const options =
		channel === 'prerelease'
			? [
					{
						id: 'gh-1.3.0-beta.1',
						tag: 'v1.3.0-beta.1',
						version: '1.3.0-beta.1',
						immutable: '1',
					},
					{
						id: 'gh-1.2.3',
						tag: 'v1.2.3',
						version: '1.2.3',
						immutable: '0',
					},
					{
						id: 'gh-1.2.4',
						tag: 'v1.2.4',
						version: '1.2.4',
						immutable: '1',
					},
				]
			: [
					{
						id: 'gh-1.2.3',
						tag: 'v1.2.3',
						version: '1.2.3',
						immutable: '0',
					},
					{
						id: 'gh-1.2.4',
						tag: 'v1.2.4',
						version: '1.2.4',
						immutable: '1',
					},
				];
	const activeOpt =
		options.find((item) => item.id === selectedId) || options[0];
	const optionMarkup = options
		.map(
			(item) => `<option
				value="${item.id}"
				data-release-tag="${item.tag}"
				data-release-version="${item.version}"
				data-card-description="v${item.version} · ${trackLabel}"
				data-publication-immutable="${item.immutable}"
				data-provenance-verified="0"
				${item.id === activeOpt.id ? 'selected' : ''}
			>${item.tag}</option>`
		)
		.join('\n');
	return `<div id="ran-booster-prospective-candidates" data-ran-booster-release-candidates data-ran-booster-prospective-list-fragment data-state="available">
		<label for="ran-booster-release-select">Release</label>
		<select id="ran-booster-release-select" name="ran_booster_release_candidate" data-ran-booster-release-select>
			${optionMarkup}
		</select>
	</div>
	<span id="ran-booster-source-tab-release_asset-badge" data-ran-booster-source-badge hx-swap-oob="outerHTML"><span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent" data-ran-booster-badge data-ran-booster-badge-intent="stable">Available</span></span>
	<small id="ran-booster-source-tab-release_asset-description" data-ran-booster-source-description hx-swap-oob="outerHTML">v${activeOpt.version} · ${trackLabel}</small>
	<span id="ran-booster-source-tab-release_asset-meta" data-ran-booster-source-meta hidden hx-swap-oob="outerHTML"></span>
	<div id="ran-booster-prospective-status" hx-swap-oob="innerHTML"><div class="ran-booster-release-status screen-reader-text" data-ran-booster-release-status-inner><p data-ran-booster-release-status-heading>Releases loaded</p><p><span data-ran-booster-release-status-message>${options.length} releases found.</span></p></div></div>`;
}

async function mountInstallForm(
	page,
	{
		allowMutable,
		initialSource = 'release_asset',
		initialBranchValue = '',
		initialBranchDisabled = false,
		includePreviewSwitch = false,
		onAjaxRoute = null,
		onInstallRoute = null,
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
			if (onAjaxRoute && (await onAjaxRoute(route, postData))) {
				return;
			}
			const params = new URLSearchParams(postData);
			if (postData.includes('ran_booster_release_inspect')) {
				const relId = params.get('release_id') || 'gh-1.2.3';
				const relTag = params.get('release_tag') || 'v1.2.3';
				await route.fulfill({
					status: 200,
					contentType: 'text/html; charset=utf-8',
					body: `<div data-ran-booster-prospective-inspect-fragment data-state="ready" data-release-id="${relId}" data-release-tag="${relTag}" data-fingerprint="v2:${'a'.repeat(64)}" data-install-nonce="nonce-install-1"></div>`,
				});
				return;
			}
			const provider = (
				params.get('ran_booster[provider]') || 'gh'
			).trim();
			const channel = (params.get('release_channel') || 'stable').trim();
			const selectedId = (
				params.get('ran_booster_release_candidate') || ''
			).trim();
			await route.fulfill({
				status: 200,
				contentType: 'text/html; charset=utf-8',
				body: buildCandidatesFragment(provider, channel, selectedId),
			});
			return;
		}
		if (request.url() === ADMIN_POST_URL) {
			const postData = request.postData() || '';
			adminPosts.push(postData);
			if (onInstallRoute && (await onInstallRoute(route, postData))) {
				return;
			}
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

const switchRadioSource = (page, source) =>
	page.evaluate((nextSource) => {
		const form = document.getElementById('ran-booster-package-create-form');
		const rel = form.querySelector(
			'[data-ran-booster-source-choice="release_asset"]'
		);
		const br = form.querySelector(
			'[data-ran-booster-source-choice="branch"]'
		);
		rel.checked = nextSource === 'release_asset';
		br.checked = nextSource === 'branch';
		form.querySelector('[data-ran-booster-source-pane="branch"]').hidden =
			nextSource !== 'branch';
		form.dispatchEvent(
			new CustomEvent('ran-booster:package-source-changed', {
				bubbles: true,
				detail: { source: nextSource },
			})
		);
	}, source);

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

		await policySelect.selectOption('manual');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);
		await policySelect.selectOption('automatic');
		await expect(warning).toBeVisible();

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
		await expect(
			page.locator('#ran-booster-source-tab-release_asset-description')
		).toHaveText('v1.2.4 · Stable track');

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

		await expect(releaseSelect).toHaveValue('gh-1.2.3');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);

		await providerSelect.selectOption('bb');
		await expect(releaseSelect).toHaveValue('bb-2.0.0');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);

		await policySelect.selectOption('manual');
		await policySelect.selectOption('automatic');
		await expect(warning).toBeHidden();
		await expect(policySelect).toHaveAttribute(
			'aria-describedby',
			'ran-booster-deployment-policy-description'
		);

		runtime.assertClean();
	});

	test('omits parent action, parent nonce, and >191-byte hidden branch field on prospective requests (#1690, #2887)', async ({
		page,
	}) => {
		const longBranch = 'b'.repeat(220);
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

		// 1. Background list_candidates omits ran_booster[action], parent _wpnonce, and >191-byte ran_booster[branch].
		await expect.poll(() => runtime.ajaxPosts.length).toBe(1);
		const listParams = new URLSearchParams(runtime.ajaxPosts[0]);
		expect(listParams.get('action')).toBe(
			'ran_booster_release_list_candidates'
		);
		expect(listParams.get('_wpnonce')).toBe('nonce-list');
		expect(listParams.has('ran_booster[action]')).toBe(false);
		expect(listParams.has('ran_booster[branch]')).toBe(false);
		expect(listParams.has('_wp_http_referer')).toBe(false);
		await expect(branchInput).toBeEnabled();
		await expect(branchInput).toHaveValue(longBranch);
		await assertZeroAxeViolations('branch-active-long-branch');

		// 2. Switching to Releases disables ran_booster[branch]; inspect & install omit parent action/branch/nonce.
		await switchRadioSource(page, 'release_asset');
		await expect(branchInput).toBeDisabled();
		await expect(branchInput).toHaveValue(longBranch);
		await assertZeroAxeViolations('releases-active-branch-disabled');

		await page
			.locator('[data-ran-booster-install-submit="primary"]')
			.click();
		await expect.poll(() => runtime.ajaxPosts.length).toBe(2);
		const inspectParams = new URLSearchParams(runtime.ajaxPosts[1]);
		expect(inspectParams.get('action')).toBe('ran_booster_release_inspect');
		expect(inspectParams.has('ran_booster[action]')).toBe(false);
		expect(inspectParams.has('ran_booster[branch]')).toBe(false);
		await expect.poll(() => runtime.adminPosts.length).toBe(1);
		const installParams = new URLSearchParams(runtime.adminPosts[0]);
		expect(installParams.get('action')).toBe('ran_booster_release_install');
		expect(installParams.has('ran_booster[action]')).toBe(false);
		expect(installParams.has('ran_booster[branch]')).toBe(false);

		// 3. Switching back to Branch re-enables ran_booster[branch] with the 220-byte value intact.
		await switchRadioSource(page, 'branch');
		await expect(branchInput).toBeEnabled();
		await expect(branchInput).toHaveValue(longBranch);
		runtime.assertClean();

		// 4. HTMX history-restore regression: mounting with Releases active and branch disabled re-enables on Branch.
		const restored = await mountInstallForm(page, {
			allowMutable: false,
			initialSource: 'release_asset',
			initialBranchValue: longBranch,
			initialBranchDisabled: true,
		});
		await expect(branchInput).toBeDisabled();
		await switchRadioSource(page, 'branch');
		await expect(branchInput).toBeEnabled();
		await expect(branchInput).toHaveValue(longBranch);
		restored.assertClean();
	});

	test('syncs mounted @wordpress/ui Switch and preserves selected release across Preview toggle (#2866, #2887)', async ({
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
		const releaseSelect = page.locator('[data-ran-booster-release-select]');

		// (a) Unmodified default selection advances to newest pre-release when Preview turns on (omitting ran_booster_release_candidate).
		await expect(releaseSelect).toHaveValue('gh-1.2.3');
		await switchBtn.click();
		await expect(switchBtn).toBeFocused();
		await expect(switchBtn).toHaveAttribute('aria-checked', 'true');
		await expect(statusPill).toHaveText('Active');
		await expect(statusPill).toHaveAttribute(
			'data-ran-booster-badge-intent',
			'stable'
		);
		await expect(releaseSelect).toHaveValue('gh-1.3.0-beta.1');
		await expect(summary).toHaveText('v1.3.0-beta.1 · Preview track');
		const defaultPreviewReq = runtime.ajaxPosts.find((b) =>
			b.includes('release_channel=prerelease')
		);
		expect(defaultPreviewReq).toBeTruthy();
		expect(
			new URLSearchParams(defaultPreviewReq).has(
				'ran_booster_release_candidate'
			)
		).toBe(false);

		// Turn Preview back off before testing explicit user selection.
		await page.keyboard.press('Space');
		await expect(switchBtn).toBeFocused();
		await expect(switchBtn).toHaveAttribute('aria-checked', 'false');
		await expect(releaseSelect).toHaveValue('gh-1.2.3');
		await expect(summary).toHaveText('v1.2.3 · Stable track');

		// (b) Explicit user pick (gh-1.2.4) sends ran_booster_release_candidate and stays preserved across Preview toggles.
		await releaseSelect.selectOption('gh-1.2.4');
		await expect(summary).toHaveText('v1.2.4 · Stable track');
		const prevCount = runtime.ajaxPosts.length;
		await switchBtn.click();
		await expect.poll(() => runtime.ajaxPosts.length).toBe(prevCount + 1);
		await expect(releaseSelect).toHaveValue('gh-1.2.4');
		await expect(summary).toHaveText('v1.2.4 · Preview track');
		expect(
			new URLSearchParams(runtime.ajaxPosts[prevCount]).get(
				'ran_booster_release_candidate'
			)
		).toBe('gh-1.2.4');

		await page.keyboard.press('Space');
		await expect(switchBtn).toBeFocused();
		await expect(switchBtn).toHaveAttribute('aria-checked', 'false');
		await expect(statusPill).toHaveText('Inactive');
		await expect(releaseSelect).toHaveValue('gh-1.2.4');
		await expect(summary).toHaveText('v1.2.4 · Stable track');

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

	test('recovers cleanly from discovery 503, keeps live region mounted and Retry focused, aborts overlaps, and guards stale inspect/mid-install locks', async ({
		page,
	}) => {
		let failList = true;
		let delayFirstOverlap = false;
		let releaseFirstOverlap = null;
		let delayInspect = false;
		let releaseInspect = null;
		let releaseInstall = null;

		const runtime = await mountInstallForm(page, {
			allowMutable: false,
			includePreviewSwitch: true,
			onAjaxRoute: async (route, postData) => {
				if (
					postData.includes('ran_booster_release_list_candidates') &&
					failList
				) {
					await route.fulfill({
						status: 503,
						contentType: 'text/plain',
						body: 'Service Unavailable',
					});
					return true;
				}
				if (
					postData.includes('ran_booster_release_list_candidates') &&
					delayFirstOverlap
				) {
					delayFirstOverlap = false;
					await new Promise((resolve) => {
						releaseFirstOverlap = resolve;
					});
					await route.fulfill({
						status: 200,
						contentType: 'text/html; charset=utf-8',
						body: buildCandidatesFragment('bb', 'stable'),
					});
					return true;
				}
				if (
					postData.includes('ran_booster_release_inspect') &&
					delayInspect
				) {
					delayInspect = false;
					await new Promise((resolve) => {
						releaseInspect = resolve;
					});
					await route.fulfill({
						status: 200,
						contentType: 'text/html; charset=utf-8',
						body: `<div data-ran-booster-prospective-inspect-fragment data-state="ready" data-release-id="gh-1.2.3" data-release-tag="v1.2.3" data-fingerprint="v2:${'a'.repeat(64)}" data-install-nonce="nonce-install-1"></div>`,
					});
					return true;
				}
				return false;
			},
			onInstallRoute: async (route) => {
				await new Promise((resolve) => {
					releaseInstall = resolve;
				});
				await route.fulfill({ status: 204, body: '' });
				return true;
			},
		});

		// Record persistent live-region DOM node identity (WCAG SC 4.1.3).
		await page.evaluate(() => {
			window.__statusNode = document.getElementById(
				'ran-booster-prospective-status'
			);
		});

		// 1. Initial 503 auto-discovery falls back to Branch; selecting Releases shows real unavailable UI with Retry + Use branch.
		await expect(
			page.locator('#ran-booster-source-tab-release_asset-badge')
		).toContainText('Unavailable');
		await switchRadioSource(page, 'release_asset');
		const retryBtn = page.locator('#ran-booster-prospective-retry');
		const switchBtn = page.locator(
			'#ran-booster-prospective-switch-branch'
		);
		await expect(retryBtn).toBeVisible();
		await expect(switchBtn).toBeVisible();
		await expect(
			page.locator('[data-ran-booster-release-status-heading]')
		).toHaveText('Published releases could not be checked');
		const sameAfterFail = await page.evaluate(
			() =>
				document.getElementById('ran-booster-prospective-status') ===
				window.__statusNode
		);
		expect(sameAfterFail).toBe(true);

		// 2. Activating Retry when still 503 keeps focus on Retry (WCAG SC 2.4.3 — never drops to body).
		const countBeforeRetry = runtime.ajaxPosts.length;
		await retryBtn.focus();
		await retryBtn.click();
		await expect
			.poll(() => runtime.ajaxPosts.length)
			.toBe(countBeforeRetry + 1);
		await expect(retryBtn).toBeVisible();
		await expect(retryBtn).toBeFocused();

		// 3. Retry succeeds: live region stays mounted and candidates load cleanly.
		failList = false;
		await retryBtn.click();
		const releaseSelect = page.locator('[data-ran-booster-release-select]');
		await expect(releaseSelect).toHaveValue('gh-1.2.3');
		const sameAfterSuccess = await page.evaluate(
			() =>
				document.getElementById('ran-booster-prospective-status') ===
				window.__statusNode
		);
		expect(sameAfterSuccess).toBe(true);

		// 4. Overlapping discovery: delayed request A superseded by request B aborts A and applies B cleanly.
		delayFirstOverlap = true;
		const previewSwitch = page.locator(
			'[data-ran-booster-ui-switch="release-channel"][data-ran-booster-ui-mounted] button[role="switch"]'
		);
		await previewSwitch.click();
		await expect.poll(() => Boolean(releaseFirstOverlap)).toBe(true);
		await previewSwitch.click();
		releaseFirstOverlap?.();
		await expect(releaseSelect).toHaveValue('gh-1.2.3');
		await expect(
			page.locator('#ran-booster-source-tab-release_asset-description')
		).toHaveText('v1.2.3 · Stable track');

		// 5. Changing release picker while inspection is in flight rejects the stale inspect response.
		delayInspect = true;
		const primaryBtn = page.locator(
			'[data-ran-booster-install-submit="primary"]'
		);
		await primaryBtn.click();
		await expect.poll(() => Boolean(releaseInspect)).toBe(true);
		await releaseSelect.selectOption('gh-1.2.4');
		releaseInspect?.();
		await expect(primaryBtn).toBeEnabled();
		expect(runtime.adminPosts.length).toBe(0);

		// 6. Switching to Branch while a mutating install POST is in flight preserves the busy lock.
		await primaryBtn.click();
		await expect.poll(() => Boolean(releaseInstall)).toBe(true);
		await expect(primaryBtn).toBeDisabled();
		await switchRadioSource(page, 'branch');
		await expect(primaryBtn).toBeDisabled();
		expect(
			await page
				.locator('#ran-booster-package-create-form')
				.getAttribute('data-ran-booster-release-install-in-flight')
		).toBe('1');
		releaseInstall?.();
		await expect(primaryBtn).toBeEnabled();
	});
});
