/**
 * Browser contract for Install form release immutability warnings (#2133).
 *
 * Executes the real `assets/ran-booster-release-management.js` client in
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

import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';

const REPO_ROOT = path.resolve(
	path.dirname(fileURLToPath(import.meta.url)),
	'../../..'
);
const RELEASE_MANAGEMENT_SCRIPT = path.join(
	REPO_ROOT,
	'assets/ran-booster-release-management.js'
);

const GITHUB_DOCS_URL =
	'https://docs.github.com/en/code-security/supply-chain-security/understanding-your-software-supply-chain/immutable-releases';
const MUTABLE_SETTINGS_URL =
	'https://booster.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-mutable_release_auto_updates';
const INSTALL_PAGE_URL = 'https://booster.test/wp-admin/install-plugin';
const AJAX_URL = 'https://booster.test/wp-admin/admin-ajax.php';

function buildInstallFormHtml({ allowMutable }) {
	const allowAttr = allowMutable ? '1' : '0';
	return `<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Install Plugin</title></head>
<body>
	<form
		id="ran-booster-package-create-form"
		data-ran-booster-package-create="1"
		data-ran-booster-repository-found="1"
	>
		<select id="ran-booster-provider" name="ran_booster[provider]" class="ran-booster-provider-input">
			<option value="gh" data-label="GitHub" selected>GitHub</option>
			<option value="bb" data-label="Bitbucket">Bitbucket</option>
		</select>
		<input type="text" name="ran_booster[repository]" class="ran-booster-repository-input" value="owner/example" />

		<div data-ran-booster-source-card>
			<button type="button" data-ran-booster-source-choice="release_asset" aria-pressed="true">
				<span data-ran-booster-source-heading>Published releases</span>
				<span data-ran-booster-source-description>Install published releases.</span>
				<span data-ran-booster-source-badge>Selected</span>
				<span data-ran-booster-source-meta></span>
			</button>
		</div>
		<div data-ran-booster-source-card>
			<button type="button" data-ran-booster-source-choice="branch" aria-pressed="false">
				<span data-ran-booster-source-description>Install from branch.</span>
				<span data-ran-booster-source-badge></span>
			</button>
		</div>

		<div data-ran-booster-release-setup>
			<div data-ran-booster-release-status hidden>
				<p data-ran-booster-release-status-heading></p>
				<p data-ran-booster-release-status-message></p>
			</div>
			<div data-ran-booster-release-candidates hidden>
				<select data-ran-booster-release-select></select>
			</div>
		</div>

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
	</form>
</body>
</html>`;
}

function buildCandidatesFragment(provider) {
	if (provider === 'bb') {
		return `<div data-ran-booster-prospective-list-fragment data-state="available" data-status-heading="Releases loaded" data-status-message="1 release found.">
			<select data-ran-booster-prospective-options>
				<option
					value="bb-2.0.0"
					data-release-tag="v2.0.0"
					data-release-version="2.0.0"
					data-publication-immutable="0"
					data-provenance-verified="0"
				>v2.0.0</option>
			</select>
		</div>`;
	}
	return `<div data-ran-booster-prospective-list-fragment data-state="available" data-status-heading="Releases loaded" data-status-message="2 releases found.">
		<select data-ran-booster-prospective-options>
			<option
				value="gh-1.2.3"
				data-release-tag="v1.2.3"
				data-release-version="1.2.3"
				data-publication-immutable="0"
				data-provenance-verified="0"
			>v1.2.3</option>
			<option
				value="gh-1.2.4"
				data-release-tag="v1.2.4"
				data-release-version="1.2.4"
				data-publication-immutable="1"
				data-provenance-verified="0"
			>v1.2.4</option>
		</select>
	</div>`;
}

async function mountInstallForm(page, { allowMutable }) {
	const pageErrors = [];
	const consoleErrors = [];
	page.on('pageerror', (error) => pageErrors.push(error.message));
	page.on('console', (msg) => {
		if (msg.type() === 'error') {
			consoleErrors.push(msg.text());
		}
	});

	await page.route('https://booster.test/**', async (route) => {
		const request = route.request();
		if (request.url() === INSTALL_PAGE_URL) {
			await route.fulfill({
				status: 200,
				contentType: 'text/html; charset=utf-8',
				body: buildInstallFormHtml({ allowMutable }),
			});
			return;
		}
		if (request.url() === AJAX_URL) {
			const postData = request.postData() || '';
			const providerMatch = postData.match(
				/name="ran_booster\[provider\]"\r?\n\r?\n([^\r\n]+)/
			);
			const provider = providerMatch ? providerMatch[1].trim() : 'gh';
			await route.fulfill({
				status: 200,
				contentType: 'text/html; charset=utf-8',
				body: buildCandidatesFragment(provider),
			});
			return;
		}
		await route.abort();
	});

	await page.goto(INSTALL_PAGE_URL);
	await page.evaluate((ajaxUrl) => {
		window.wp = {
			i18n: {
				__: (text) => text,
				sprintf: (template, ...args) => {
					let index = 0;
					return template.replace(/%s/g, () =>
						index < args.length ? String(args[index++]) : ''
					);
				},
			},
		};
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
	}, AJAX_URL);

	await page.addScriptTag({ path: RELEASE_MANAGEMENT_SCRIPT });

	return {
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
});
