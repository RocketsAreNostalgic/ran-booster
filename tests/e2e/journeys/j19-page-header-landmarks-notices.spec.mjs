/**
 * PageHeader landmark, responsive 48px->40px grid, entity metadata, and
 * provider notice-placement browser contracts (#2748, #2738, #2739).
 */

import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	cleanupDisposablePlugins,
	seedDisposablePlugins,
} from '../helpers/journey-fixtures.mjs';
import {
	assertZeroBlockedOutbound,
	loginAsAdmin,
	resetE2eLogs,
	trackBrowserErrors,
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const SLUG = 'e2e-j19-header-fixture';
const REPO_ID = '919101';
const SLUG_PATTERN = '/\\Ae2e-j19-[a-z0-9-]+\\z/';

function inspectHeader(page) {
	return page.evaluate(() => {
		const header = document.querySelector(
			'header.ran-booster-identity-header'
		);
		const q = (sel) => header?.querySelector(sel);
		const r = (el) => el?.getBoundingClientRect() ?? null;
		const cs = (el) => (el ? window.getComputedStyle(el) : null);
		const section = header?.closest(
			'section.ran-booster-page-shell[aria-labelledby]'
		);
		const mark = q(':scope > .ran-booster-identity-mark');
		const titleRow = q(':scope > .ran-booster-identity-header__title-row');
		const heading = q('h2.ran-booster-page-heading__title');
		const meta = q(':scope > .ran-booster-identity-header__meta');
		const actions = q(':scope > .ran-booster-identity-header__actions');
		const sep = meta?.querySelector('.ran-booster-identity-header__sep');
		const code = meta?.querySelector('code');
		let next = header?.nextElementSibling;
		while (next && r(next).height === 0) {
			next = next.nextElementSibling;
		}
		const notice = document.querySelector(
			'.ran-booster-provider > [data-ran-booster-http-transport-notice]'
		);
		const [hR, mR, tR, metaR, aR, nR, pR] = [
			header,
			mark,
			titleRow,
			meta,
			actions,
			next,
			notice,
		].map(r);
		const codeStyle = cs(code);
		return {
			scoped: Boolean(
				heading?.id &&
				section?.getAttribute('aria-labelledby') === heading.id
			),
			mark: mR ? [Math.round(mR.width), Math.round(mR.height)] : null,
			gap: tR && metaR ? Math.round(metaR.top - tR.bottom) : null,
			bottomGap: hR && nR ? Math.round(nR.top - hR.bottom) : null,
			col3: Boolean(aR && metaR && aR.top < metaR.bottom),
			belowMeta: Boolean(aR && metaR && aR.top >= metaR.bottom - 1),
			sep: sep?.textContent ?? null,
			sepHidden: sep ? cs(sep).display === 'none' : null,
			code: codeStyle
				? [
						codeStyle.backgroundColor,
						codeStyle.paddingTop,
						codeStyle.fontWeight,
					]
				: null,
			metaBadge: Boolean(meta?.querySelector('[data-ran-booster-badge]')),
			metaText: meta?.textContent?.replace(/\s+/g, ' ').trim() ?? '',
			notice: Boolean(
				pR &&
				hR &&
				pR.top >= hR.bottom - 1 &&
				!notice.closest('.ran-booster-card') &&
				Math.abs(Math.round(pR.left - hR.left)) <= 1 &&
				Math.abs(Math.round(pR.right - hR.right)) <= 1
			),
		};
	});
}

test('J19: PageHeader landmarks, 48px->40px grid, entity metadata, and flush provider notices @smoke', async ({
	page,
}) => {
	const runtime = readRuntimeState();
	test.skip(
		!isHarnessOwnedSite(runtime),
		'Requires a harness-owned disposable site.'
	);

	resetE2eLogs();
	const errors = trackBrowserErrors(page);
	seedDisposablePlugins({
		slugPattern: SLUG_PATTERN,
		plugins: [
			{
				slug: SLUG,
				name: 'E2E J19 Header Fixture',
				minimalHeaders: true,
				managedRow: {
					repository: `e2e-fixtures/${SLUG}`,
					providerRepositoryId: REPO_ID,
					deploymentPolicy: 'manual',
				},
			},
		],
	});

	const admin = `${runtime.baseUrl}/wp-admin/admin.php?`;
	const screens = [
		['Managed Plugins', 'page=ran-booster-plugins', 'a'],
		['Install Plugin', 'page=ran-booster-plugins-create', ''],
		[
			'Edit Plugin',
			`page=ran-booster-plugins&package=${encodeURIComponent(`${SLUG}/${SLUG}.php`)}`,
			'c',
		],
		['GitHub Overview', 'page=ran-booster&tab=gh', 'p'],
		['Credentials', 'page=ran-booster&tab=gh&view=credentials', 'ap'],
		[
			'Webhook Secrets',
			'page=ran-booster&tab=gh&view=signing-secrets',
			'ap',
		],
		[
			'Manage Repository',
			`page=ran-booster&tab=gh&panel=repositories&repository=${REPO_ID}`,
			'rp',
		],
		['Documentation', 'page=ran-booster&tab=documentation', ''],
		['Settings', 'page=ran-booster-settings', ''],
		['Troubleshooting', 'page=ran-booster&tab=troubleshooting', ''],
		['Transporter', 'page=ran-booster&tab=portability', ''],
	];

	try {
		await loginAsAdmin(page, runtime);
		const gaps = [];
		for (const [name, query, flags] of screens) {
			await page.setViewportSize(VIEWPORTS.desktop);
			await page.goto(admin + query, { waitUntil: 'domcontentloaded' });
			const m = await inspectHeader(page);
			expect(m.scoped, name).toBe(true);
			expect(m.mark, name).toEqual([48, 48]);
			expect(
				Math.abs(m.gap - 3),
				`${name} title-to-meta`
			).toBeLessThanOrEqual(1);
			expect(
				Math.abs(m.bottomGap - 24),
				`${name} bottom gap`
			).toBeLessThanOrEqual(1);
			gaps.push(m.gap);
			if (flags.includes('a')) {
				expect(m.col3, `${name} col3`).toBe(true);
			}
			if (flags.includes('c')) {
				expect([m.code, m.sep], name).toEqual([
					['rgba(0, 0, 0, 0)', '0px', '500'],
					'\u2022',
				]);
				expect(m.metaText, `${name} meta order`).toMatch(
					/v[\d.]+\s+installed\s*\u2022.*e2e-fixtures\/e2e-j19-header-fixture.*\u2022.*Branch/u
				);
			}
			if (flags.includes('r')) {
				expect([m.metaBadge, m.sep], name).toEqual([true, '\u2022']);
			}
			if (flags.includes('p')) {
				expect(m.notice, `${name} notice`).toBe(true);
			}
			const axe = await new AxeBuilder({ page })
				.include('#wpbody-content')
				.withRules([
					'landmark-banner-is-top-level',
					'heading-order',
					'duplicate-id-aria',
				])
				.analyze();
			expect(axe.violations, `${name} landmark/heading/id`).toEqual([]);
		}
		expect(Math.max(...gaps) - Math.min(...gaps)).toBeLessThanOrEqual(1);

		for (const [name, query, flags] of [
			screens[0],
			screens[2],
			screens[4],
			screens[6],
		]) {
			await page.setViewportSize(VIEWPORTS.mobile);
			await page.goto(admin + query, { waitUntil: 'domcontentloaded' });
			const mob = await inspectHeader(page);
			expect(mob.mark, `${name} mobile`).toEqual([40, 40]);
			if (flags.includes('a')) {
				expect(mob.belowMeta, `${name} mobile CTA`).toBe(true);
			}
			if (flags.includes('c') || flags.includes('r')) {
				expect(mob.sepHidden, `${name} mobile sep`).toBe(true);
			}
			if (flags.includes('p')) {
				expect(mob.notice, `${name} mobile notice`).toBe(true);
			}
			await assertNoHorizontalOverflow(page, `J19 mobile ${name}`);

			await page.setViewportSize(VIEWPORTS.desktop);
			await page.evaluate(() => {
				document.documentElement.dir = 'rtl';
			});
			const rtl = await inspectHeader(page);
			expect(rtl.mark).toEqual([48, 48]);
			if (flags.includes('p')) {
				expect(rtl.notice, `${name} RTL notice`).toBe(true);
			}
			await page.evaluate(() => {
				document.documentElement.dir = 'ltr';
			});
			await page.emulateMedia({ forcedColors: 'active' });
			await scanBoosterAccessibility(page, {
				journey: 'J19',
				state: `${name} forced-colors`,
				media: 'forced-colors: active',
			});
			await page.emulateMedia({ forcedColors: 'none' });
		}

		errors.assertClean();
		assertZeroBlockedOutbound();
	} finally {
		cleanupDisposablePlugins({ slugPattern: SLUG_PATTERN, slugs: [SLUG] });
	}
});
