/**
 * Helper-adoption and WCAG 2.2 AA CSS parity guards for Booster's UI shell (#2751).
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const read = (p) => fs.readFileSync(p, 'utf8');
const phpFiles = (d) =>
	fs
		.readdirSync(d, { recursive: true })
		.filter((f) => f.endsWith('.php'))
		.map((f) => path.join(d, f));

test('primitive helper adoption, summary heading, heading_tag, and copy-value labelling guards', () => {
	let disclosures = 0;
	let switches = 0;
	let headingTags = 0;
	const bad = [];
	const comp = `RAN${path.sep}Admin${path.sep}Component${path.sep}`;
	const discRe =
		/AdminDisclosure::(?:markup|print|card|print_card|static_card|disabled_trigger)\(/g;
	const headRe =
		/data-ran-booster-ui-disclosure-heading="([^"]+)"|'heading_tag'\s*=>\s*'([^']*)'/g;
	const sumRe = /<summary\b[^>]*>([\s\S]*?)<\/summary>/gi;
	const ctrlRe =
		/<(?:input|textarea)\b([^>]*\baria-labelledby="[^"]+")[^>]*>/gi;

	for (const file of [...phpFiles('views'), ...phpFiles('RAN')]) {
		const src = read(file);
		const isComp = file.startsWith(comp);
		disclosures += src.match(discRe)?.length ?? 0;
		switches += src.match(/SwitchRow::(?:markup|print)\(/g)?.length ?? 0;
		if (!isComp && /data-ran-booster-ui-(?:disclosure|switch)=/.test(src)) {
			bad.push(`${file}: hand-written disclosure/switch host`);
		}
		for (const [, body] of src.matchAll(sumRe)) {
			if (/<h[1-6]\b/i.test(body)) {
				bad.push(`${file}: bare heading in <summary>`);
			}
		}
		for (const [, attrTag, phpTag] of src.matchAll(headRe)) {
			if (attrTag !== undefined && isComp) {
				continue;
			}
			const tag = attrTag ?? phpTag;
			headingTags += phpTag !== undefined ? 1 : 0;
			if (tag !== 'h3' && tag !== 'h4') {
				bad.push(`${file}: invalid disclosure heading "${tag}"`);
			}
		}
		for (const m of src.matchAll(/data-copy-value-tools\b/g)) {
			const blk = src.slice(m.index, m.index + 1600);
			const ids = new Set(
				[...blk.matchAll(/<label\b[^>]*\bfor="([^"<]+)"/gi)].map(
					(x) => x[1]
				)
			);
			for (const [, a] of blk.matchAll(ctrlRe)) {
				const id = a.match(/\bid="([^"<]+)"/i)?.[1];
				if (id && ids.has(id)) {
					bad.push(`${file}: duplicate label/labelledby #${id}`);
				}
			}
		}
	}

	assert.ok(disclosures >= 30 && switches >= 2 && headingTags >= 10);
	assert.deepEqual(bad, []);
});

test('SC 2.5.8 target sizing covers push-readiness action links and copy buttons', () => {
	assert.match(
		read('assets/ran-booster/30-provider-cards.css'),
		/\.ran-booster-push-readiness__actions\s+a\s*\{[^}]*min-block-size:\s*var\(--ran-booster-space-24\);/
	);
	assert.match(
		read('assets/ran-booster/10-buttons.css'),
		/\.button\.ran-booster-copy-value__button\s*\{[^}]*min-inline-size:\s*32px;[^}]*min-block-size:\s*32px;/
	);
});
