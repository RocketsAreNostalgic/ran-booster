import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { createWpStub, makeEl, readAsset } from './helpers.mjs';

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
				querySelector: (selector) =>
					selector === '[data-copy-value]' || selector === 'textarea'
						? input
						: status,
			}),
		};
		const document = makeEl({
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
		const wp = createWpStub({ doc: document });
		vm.runInNewContext(source, {
			wp,
			Blob,
			document,
			window: {
				wp,
				URL: {
					createObjectURL: (blob) => {
						blobs.push(blob);
						return 'blob:report';
					},
					revokeObjectURL: (url) => revoked.push(url),
				},
			},
		});
		await document.fire('click', {
			target: {
				closest: (selector) =>
					selector === '[data-support-report-download]'
						? button
						: null,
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
