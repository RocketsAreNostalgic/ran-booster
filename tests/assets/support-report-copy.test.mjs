// Non-E2E unit & filename-sanitization tests for assets/ran-booster-secure-inputs.js
// support report JSON download (UTF-8 Blob, path-traversal allowlist, blob revocation).
import assert from 'node:assert/strict';
import test from 'node:test';
import { makeEl, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster-secure-inputs.js');

test('support report download uses UTF-8 JSON, rejects traversal or non-JSON filenames, and revokes its blob URL', async () => {
	for (const [filename, expectedDownload] of [
		[
			'ran-booster-support-20261031-123456.json',
			'ran-booster-support-20261031-123456.json',
		],
		['../private.json', 'ran-booster-support.json'],
		['ran-booster-support-20261031-123456.txt', 'ran-booster-support.json'],
		['', 'ran-booster-support.json'],
	]) {
		const blobs = [];
		const revoked = [];
		const links = [];
		const input = { dataset: {}, value: '{\n  "message": "café 報告"\n}' };
		const status = makeEl();
		const button = {
			dataset: { supportReportFilename: filename },
			closest: () => ({
				querySelector: (sel) =>
					sel === '[data-copy-value]' || sel === 'textarea'
						? input
						: status,
			}),
		};
		const doc = makeEl({
			readyState: 'loading',
			body: { appendChild: (link) => links.push(link) },
			createElement: () => ({
				click() {
					this.clicked = true;
				},
				remove() {
					this.removed = true;
				},
			}),
		});
		runAsset(source, {
			doc,
			win: {
				URL: {
					createObjectURL: (blob) => (
						blobs.push(blob),
						'blob:report'
					),
					revokeObjectURL: (url) => revoked.push(url),
				},
			},
			globals: { Blob },
		});
		await doc.fire('click', {
			target: {
				closest: (sel) =>
					sel === '[data-support-report-download]' ? button : null,
			},
		});
		assert.equal(await blobs[0].text(), input.value);
		assert.equal(JSON.parse(await blobs[0].text()).message, 'café 報告');
		assert.equal(blobs[0].type, 'application/json;charset=utf-8');
		assert.equal(links[0].download, expectedDownload);
		assert.equal(links[0].clicked, true);
		assert.equal(links[0].removed, true);
		assert.deepEqual(revoked, ['blob:report']);
	}
});
