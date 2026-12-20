import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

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
		const listeners = new Map();
		const blobs = [];
		const revoked = [];
		const links = [];
		const input = { dataset: {}, value: '{\n  "message": "café 報告"\n}' };
		const status = {
			textContent: '',
			classList: { add() {}, remove() {} },
			dataset: {},
		};
		const button = {
			dataset: { supportReportFilename: filename },
			closest: () => ({
				querySelector: (selector) =>
					selector === '[data-copy-value]' || selector === 'textarea'
						? input
						: status,
			}),
		};
		const document = {
			readyState: 'loading',
			addEventListener: (name, callback) => listeners.set(name, callback),
			body: { appendChild: (link) => links.push(link) },
			createElement: () => ({
				click() {
					this.clicked = true;
				},
				remove() {
					this.removed = true;
				},
			}),
		};
		const wp = {
			domReady(callback) {
				if (document.readyState === 'loading') {
					document.addEventListener('DOMContentLoaded', callback, {
						once: true,
					});
					return;
				}
				callback();
			},
			i18n: { __: (value) => value },
		};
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
		await listeners.get('click')({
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
