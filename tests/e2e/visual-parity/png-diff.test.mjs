/**
 * Deterministic unit tests for the pure-Node PNG codec and pixel differ
 * (run automatically via `pnpm test:e2e:unit`).
 */

import assert from 'node:assert/strict';
import test from 'node:test';
import zlib from 'node:zlib';
import { decodePngRgba, diffPngBuffers, encodePngRgba } from './png-diff.mjs';

const PNG_SIG = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);

function makeChunk(tag, payload) {
	const body = Buffer.concat([Buffer.from(tag, 'ascii'), payload]);
	const out = Buffer.alloc(body.length + 8);
	out.writeUInt32BE(payload.length, 0);
	body.copy(out, 4);
	out.writeUInt32BE(zlib.crc32(body), body.length + 4);
	return out;
}

function paeth(left, up, upLeft) {
	const est = left + up - upLeft;
	const [pa, pb, pc] = [
		Math.abs(est - left),
		Math.abs(est - up),
		Math.abs(est - upLeft),
	];
	if (pa <= pb && pa <= pc) {
		return left;
	}
	return pb <= pc ? up : upLeft;
}

function buildMultiIdatPng(colorType, pixels, trnsChunks = []) {
	const bpp = colorType === 2 ? 3 : 4;
	const stride = 2 * bpp;
	const predictors = [
		() => 0,
		(l) => l,
		(_l, u) => u,
		(l, u) => Math.floor((l + u) / 2),
		paeth,
	];
	const raw = Buffer.alloc(5 * (stride + 1));
	for (let y = 0; y < 5; y += 1) {
		raw[y * (stride + 1)] = y;
		for (let i = 0; i < stride; i += 1) {
			const l = i >= bpp ? pixels[y * stride + i - bpp] : 0;
			const u = y ? pixels[(y - 1) * stride + i] : 0;
			const ul = y && i >= bpp ? pixels[(y - 1) * stride + i - bpp] : 0;
			const pred = predictors[y](l, u, ul);
			raw[y * (stride + 1) + 1 + i] =
				(pixels[y * stride + i] - pred + 256) % 256;
		}
	}
	const ihdr = Buffer.alloc(13);
	ihdr.writeUInt32BE(2, 0);
	ihdr.writeUInt32BE(5, 4);
	ihdr.set([8, colorType], 8);
	const deflated = zlib.deflateSync(raw);
	const mid = Math.floor(deflated.length / 2);
	return Buffer.concat([
		PNG_SIG,
		makeChunk('IHDR', ihdr),
		makeChunk('tEXt', Buffer.from('k\0v')),
		...trnsChunks.map((buf) => makeChunk('tRNS', buf)),
		makeChunk('IDAT', deflated.subarray(0, mid)),
		makeChunk('IDAT', deflated.subarray(mid)),
		makeChunk('IEND', Buffer.alloc(0)),
	]);
}

test('decodePngRgba handles filters 0-4, multi-IDAT, RGB/RGBA, and tRNS', () => {
	// 2x5 non-uniform pixels exercising wrap-around, odd Average, and Paeth a/b/c.
	const rgb = [
		10, 200, 100, 250, 15, 30, 5, 240, 10, 15, 19, 251, 200, 10, 100, 11,
		200, 50, 100, 250, 10, 200, 2, 10, 10, 200, 200, 15, 199, 99,
	];
	const rgba = rgb.flatMap((v, i) =>
		i % 3 === 2 ? [v, (i * 17) % 256] : [v]
	);
	const rgbOut = rgb.flatMap((v, i) => (i % 3 === 2 ? [v, 255] : [v]));
	assert.deepEqual(
		[...decodePngRgba(buildMultiIdatPng(2, rgb)).data],
		rgbOut
	);
	assert.deepEqual([...decodePngRgba(buildMultiIdatPng(6, rgba)).data], rgba);

	const trnsKey = Buffer.from([0, 10, 0, 200, 0, 100]);
	const decodedTrns = decodePngRgba(buildMultiIdatPng(2, rgb, [trnsKey]));
	assert.deepEqual(
		[...decodedTrns.data.subarray(0, 8)],
		[10, 200, 100, 0, 250, 15, 30, 255]
	);

	const badTrns = [
		buildMultiIdatPng(6, rgba, [trnsKey]),
		buildMultiIdatPng(2, rgb, [Buffer.alloc(4)]),
		buildMultiIdatPng(2, rgb, [trnsKey, trnsKey]),
	];
	badTrns.forEach((png) => assert.throws(() => decodePngRgba(png), /tRNS/));
});

test('encodePngRgba emits valid CRCs and codec rejects corrupt inputs', () => {
	const enc = encodePngRgba(2, 2, new Uint8Array(16).fill(120));
	for (let o = 8; o < enc.length; o += enc.readUInt32BE(o) + 12) {
		const len = enc.readUInt32BE(o);
		assert.equal(
			enc.readUInt32BE(o + 8 + len),
			zlib.crc32(enc.subarray(o + 4, o + 8 + len))
		);
	}
	assert.equal(enc.readUInt32BE(enc.length - 4), 0xae426082);

	const tweak = (i, v) => Object.assign(Buffer.from(enc), { [i]: v });
	const withIdat = (idat) =>
		Buffer.concat([
			enc.subarray(0, 33),
			idat,
			makeChunk('IEND', Buffer.alloc(0)),
		]);
	const badFilter = makeChunk(
		'IDAT',
		zlib.deflateSync(Buffer.from([5, ...Array(17).fill(0)]))
	);
	const shortScan = makeChunk('IDAT', zlib.deflateSync(Buffer.from([0, 0])));
	const noIdat = Buffer.concat([
		enc.subarray(0, 33),
		makeChunk('IEND', Buffer.alloc(0)),
	]);
	const cases = [
		['not-bytes', /signature/i],
		[Buffer.from('bad'), /signature/i],
		[tweak(12, 88), /IHDR/i],
		[tweak(24, 16), /Unsupported PNG/i],
		[tweak(25, 3), /Unsupported PNG/i],
		[tweak(28, 1), /interlace=1/i],
		[enc.subarray(0, 40), /Truncated PNG chunk/i],
		[noIdat, /Missing PNG IDAT/i],
		[withIdat(shortScan), /Truncated PNG scanlines/i],
		[withIdat(badFilter), /Unsupported PNG filter/i],
	];
	cases.forEach(([buf, rx]) => assert.throws(() => decodePngRgba(buf), rx));
	assert.throws(() => encodePngRgba(0, 2, new Uint8Array()), /dimensions/);
	assert.throws(() => encodePngRgba(2, 2, new Uint8Array(4)), /length/);
});

test('diffPngBuffers renders red overlays, respects tolerance, and excludes empty union corners', () => {
	const base = new Uint8Array(64).fill(200);
	const next = new Uint8Array(base);
	next[4] = 195;
	const pBase = encodePngRgba(4, 4, base);
	const pNext = encodePngRgba(4, 4, next);
	assert.equal(diffPngBuffers(pBase, pBase).percentChanged, 0);

	const diff = diffPngBuffers(pBase, pNext, 0);
	assert.deepEqual(
		[diff.changedPixels, diff.percentChanged, diff.dimensionMismatch],
		[1, 6.25, false]
	);
	const overlay = decodePngRgba(diff.diffPng).data;
	assert.deepEqual([...overlay.subarray(0, 4)], [241, 241, 241, 255]);
	assert.deepEqual([...overlay.subarray(4, 8)], [255, 0, 64, 255]);
	assert.equal(diffPngBuffers(pBase, pNext, 5).changedPixels, 0);

	const tall = encodePngRgba(1, 2, new Uint8Array(8).fill(200));
	const wide = encodePngRgba(2, 1, new Uint8Array(8).fill(200));
	const mis = diffPngBuffers(tall, wide);
	assert.deepEqual(
		[
			mis.dimensionMismatch,
			mis.baselineSize,
			mis.currentSize,
			mis.totalPixels,
			mis.changedPixels,
		],
		[true, '1x2', '2x1', 3, 2]
	);
	const misOut = decodePngRgba(mis.diffPng).data;
	assert.deepEqual([...misOut.subarray(0, 4)], [241, 241, 241, 255]);
	assert.deepEqual([...misOut.subarray(4, 8)], [255, 0, 64, 255]);
	assert.deepEqual([...misOut.subarray(8, 12)], [255, 0, 64, 255]);
	assert.deepEqual([...misOut.subarray(12, 16)], [0, 0, 0, 0]);
});
