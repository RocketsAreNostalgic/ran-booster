/**
 * Helper-adoption, scrollable table landmark, and WCAG 2.2 AA CSS parity
 * guards for Booster's UI shell (#2751).
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const read = (p) => fs.readFileSync(p, 'utf8');
const byExt = (dir, ext, recursive = true) =>
	fs
		.readdirSync(dir, { recursive })
		.filter((f) => f.endsWith(ext))
		.map((f) => path.join(dir, f));

const DISC_RE =
	/AdminDisclosure::(?:markup|print|card|print_card|static_card|disabled_trigger)\(/g;
const HEAD_RE =
	/data-ran-booster-ui-disclosure-heading="([^"]+)"|'heading_tag'\s*=>\s*'([^']*)'/g;
const HOST_RE = /data-ran-booster-ui-(?:disclosure|switch)(?![\w-])/;
const WRAP_RE =
	/<div\b[^>]*\bclass="[^"]*\bran-booster-data-table-wrap\b[^"]*"[^>]*>/g;
const SUM_RE = /<summary\b[^>]*>([\s\S]*?)<\/summary>/gi;
const CTRL_RE = /<(?:input|textarea)\b([^>]*)>/gi;
const WRAP_ATTRS = ['role="region"', 'tabindex="0"', 'aria-label="'];

test('primitive adoption, summary headings, copy-value labelling, and scrollable table landmark guards', () => {
	let [disclosures, switches, headingTags, tableWraps] = [0, 0, 0, 0];
	const bad = [];
	const comp = `RAN${path.sep}Admin${path.sep}Component${path.sep}`;
	const adminDir = `RAN${path.sep}Admin${path.sep}`;

	for (const file of [...byExt('views', '.php'), ...byExt('RAN', '.php')]) {
		const src = read(file);
		const markup = src.replace(/<\?php[\s\S]*?\?>/g, 'PHP_EXPR');
		const isComp = file.startsWith(comp);
		disclosures += src.match(DISC_RE)?.length ?? 0;
		switches += src.match(/SwitchRow::(?:markup|print)\(/g)?.length ?? 0;
		if (!isComp && HOST_RE.test(markup)) {
			bad.push(`${file}: hand-written disclosure/switch host`);
		}
		for (const [, body] of markup.matchAll(SUM_RE)) {
			if (/<h[1-6]\b/i.test(body)) {
				bad.push(`${file}: bare heading in <summary>`);
			}
		}
		for (const [, attrTag, phpTag] of src.matchAll(HEAD_RE)) {
			if (attrTag !== undefined && isComp) {
				continue;
			}
			const tag = attrTag ?? phpTag;
			headingTags += phpTag !== undefined ? 1 : 0;
			if (tag !== 'h3' && tag !== 'h4') {
				bad.push(`${file}: invalid disclosure heading "${tag}"`);
			}
		}
		for (const m of markup.matchAll(/data-copy-value-tools\b/g)) {
			const blk = markup.slice(m.index, m.index + 1600);
			const ids = new Set(
				[...blk.matchAll(/<label\b[^>]*\bfor="([^"<]+)"/gi)].map(
					(x) => x[1]
				)
			);
			for (const [, a] of blk.matchAll(CTRL_RE)) {
				const id = a.match(/\bid="([^"<]+)"/i)?.[1];
				if (id && ids.has(id) && /\baria-labelledby="[^"]+"/i.test(a)) {
					bad.push(`${file}: duplicate label/labelledby #${id}`);
				}
			}
		}
		if (file.startsWith(`views${path.sep}`) || file.startsWith(adminDir)) {
			for (const [tag] of markup.matchAll(WRAP_RE)) {
				tableWraps += 1;
				if (!WRAP_ATTRS.every((a) => tag.includes(a))) {
					bad.push(
						`${file}: data-table-wrap missing region/tabindex/label`
					);
				}
			}
			if (/<thead\b[^>]*>[\s\S]*?<td\b[\s\S]*?<\/thead>/i.test(markup)) {
				bad.push(`${file}: <td> inside <thead>`);
			}
		}
	}

	assert.ok(
		disclosures >= 30 &&
			switches >= 2 &&
			headingTags >= 10 &&
			tableWraps >= 7
	);
	assert.deepEqual(bad, []);
});

test('CSS parity covers confirm-action ownership, readiness messages, push-readiness links, and copy buttons', () => {
	const sheets = [
		...byExt('assets', '.css', false),
		...byExt('assets/ran-booster', '.css', false),
	].map((f) => [
		f.replaceAll(path.sep, '/'),
		read(f).replace(/\/\*[\s\S]*?\*\//g, ''),
	]);
	const matching = (re) =>
		sheets.filter(([, css]) => re.test(css)).map(([f]) => f);

	assert.deepEqual(matching(/\.ran-booster-confirm-action(?:\b|__|--)/), [
		'assets/ran-booster/25-admin-primitives.css',
	]);
	assert.deepEqual(
		matching(/\.ran-booster-readiness-item\s*>\s*span:last-child\b/),
		[]
	);
	assert.ok(
		matching(
			/\.ran-booster-readiness-item__message\s*\{[^}]*color:\s*var\(--ran-booster-text-muted\);/
		).length > 0
	);
	assert.match(
		read('assets/ran-booster/30-provider-cards.css'),
		/\.ran-booster-push-readiness__actions\s+a\s*\{[^}]*min-block-size:\s*var\(--ran-booster-space-24\);/
	);
	assert.match(
		read('assets/ran-booster/10-buttons.css'),
		/\.button\.ran-booster-copy-value__button\s*\{[^}]*min-inline-size:\s*(?:32px|var\(--wpds-dimension-size-md\));[^}]*min-block-size:\s*(?:32px|var\(--wpds-dimension-size-md\));/
	);
});
