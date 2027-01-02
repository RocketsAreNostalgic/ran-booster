/** Unit tests for pure-Node PNG codec, pixel-diff overlay, and HTML sheet. */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import zlib from 'node:zlib';
import * as vp from './diff.mjs';

test('PNG filters 0-4 (RGB/RGBA) and invalid PNG rejection', () => {
	const base = vp.encodePngRgba(2, 2, new Uint8Array(16).fill(80));
	const mk = (t, d) => {
		const hdr = Buffer.from([0, 0, 0, d.length, ...Buffer.from(t)]);
		return Buffer.concat([hdr, d, Buffer.alloc(4)]);
	};
	for (const ct of [2, 6]) {
		const n = ct === 2 ? 3 : 4;
		const ih = Buffer.from(base.subarray(16, 29));
		ih[9] = ct;
		for (let f = 0; f <= 4; f += 1) {
			const c0 = Array(n).fill(80);
			const r0 = [f, ...c0, ...Array(n).fill([80, 0, 80, 40, 0][f])];
			const c1 = Array(n).fill([80, 80, 0, 40, 0][f]);
			const r1 = [f, ...c1, ...Array(n).fill(f ? 0 : 80)];
			const z = zlib.deflateSync(Buffer.from([...r0, ...r1]));
			const parts = [base.subarray(0, 8), mk('IHDR', ih), mk('IDAT', z)];
			const png = Buffer.concat([...parts, mk('IEND', Buffer.alloc(0))]);
			const dec = vp.decodePngRgba(png).data.subarray(12, 16);
			assert.deepEqual([...dec], [80, 80, 80, ct === 2 ? 255 : 80]);
		}
	}
	const tweak = (i, v) => Object.assign(Buffer.from(base), { [i]: v });
	const ok = [
		[Buffer.from('bad'), /signature/i],
		[tweak(24, 16), /Unsupported PNG/i],
		[tweak(25, 3), /Unsupported PNG/i],
		[tweak(28, 1), /interlace=1/i],
		[base.subarray(0, 40), /Truncated/i],
	];
	ok.forEach(([b, rx]) => assert.throws(() => vp.decodePngRgba(b), rx));
	assert.throws(() => vp.encodePngRgba(0, 2, new Uint8Array()), /dimensions/);
	assert.throws(() => vp.encodePngRgba(2, 2, new Uint8Array(4)), /length/);
});

test('diffPngBuffers overlay, tolerance, and dimension mismatch', () => {
	const [a, b] = [new Uint8Array(64).fill(200), new Uint8Array(64).fill(200)];
	b[4] = 195;
	const [pA, pB] = [vp.encodePngRgba(4, 4, a), vp.encodePngRgba(4, 4, b)];
	assert.equal(vp.diffPngBuffers(pA, pA).percentChanged, 0);
	const d = vp.diffPngBuffers(pA, pB, 0);
	assert.deepEqual([d.changedPixels, d.percentChanged], [1, 6.25]);
	const px1 = vp.decodePngRgba(d.diffPng).data.subarray(4, 8);
	assert.deepEqual([...px1], [255, 0, 64, 255]);
	assert.equal(vp.diffPngBuffers(pA, pB, 5).changedPixels, 0);
	const small = vp.encodePngRgba(2, 2, new Uint8Array(16).fill(200));
	const mis = vp.diffPngBuffers(pA, small);
	assert.deepEqual([mis.dimensionMismatch, mis.changedPixels], [true, 12]);
	const oob = vp.decodePngRgba(mis.diffPng).data.subarray(12, 16);
	assert.deepEqual([...oob], [255, 0, 64, 255]);
});

test('runVisualDiff and renderVisualDiffHtml escape HTML and block traversal', () => {
	const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'ran-vp-'));
	try {
		const baseDir = `${tmp}/baseline`;
		const currDir = `${tmp}/current`;
		const diffDir = `${tmp}/diff`;
		[baseDir, currDir].forEach((d) => fs.mkdirSync(d));
		const sq = vp.encodePngRgba(2, 2, new Uint8Array(16).fill(180));
		const tall = vp.encodePngRgba(2, 3, new Uint8Array(24).fill(180));
		const put = (f, buf) => fs.writeFileSync(f, buf);
		put(`${baseDir}/dash-desktop.png`, sq);
		put(`${currDir}/dash-desktop.png`, sq);
		put(`${baseDir}/form-mobile.png`, sq);
		put(`${currDir}/form-mobile.png`, tall);
		put(`${baseDir}/only-before.png`, sq);
		put(`${baseDir}/Bad_Name.png`, sq);
		fs.symlinkSync(`${baseDir}/dash-desktop.png`, `${baseDir}/link.png`);
		const opts = { outputRoot: tmp, baselineDir: baseDir, diffDir };
		Object.assign(opts, { currentDir: currDir, generatedAt: '2026-12-01' });
		const res = vp.runVisualDiff(opts);
		const got = res.entries.map((e) => `${e.name}:${e.status}`);
		assert.deepEqual(got, [
			'dash-desktop.png:ok',
			'form-mobile.png:dimension-mismatch',
			'only-before.png:missing-current',
		]);
		const html = fs.readFileSync(res.htmlPath, 'utf8');
		assert.match(html, /0\.00% changed \(0 px\)/);
		assert.match(html, /dimension-mismatch \(2x2 -&gt; 2x3\)/);
		assert.match(html, /\.\.\/baseline\/dash-desktop\.png/);
		const raw = `<script>"a"&'b'</script>`;
		const render = vp.renderVisualDiffHtml;
		const esc = render({ generatedAt: raw, entries: [] });
		const rx =
			/&lt;script&gt;&quot;a&quot;&amp;&#39;b&#39;&lt;\/script&gt;/;
		assert.doesNotMatch(esc, /<script>/);
		assert.match(esc, rx);
		const bad = { name: 'a.png', status: 'ok', beforeSrc: '../../a.png' };
		const badH = () => render({ generatedAt: 't', entries: [bad] });
		const badD = () =>
			vp.runVisualDiff({ ...opts, baselineDir: `${tmp}/..` });
		assert.throws(badH, /Unsafe/);
		assert.throws(badD, /root/);
		const defDiff = vp.resolveVisualDirs({}).diffDir;
		assert.match(defDiff, /build[\\/]visual-parity[\\/]diff$/);
	} finally {
		fs.rmSync(tmp, { recursive: true, force: true });
	}
});
