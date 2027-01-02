/**
 * Pure-Node PNG RGBA codec and union-canvas red pixel-diff overlay generator
 * for RAN Booster visual-parity checks (zero filesystem I/O, zero npm deps).
 */

import zlib from 'node:zlib';

const PNG_SIGNATURE = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);

const FILTER_PREDICTORS = [
	() => 0,
	(left) => left,
	(_left, up) => up,
	(left, up) => Math.floor((left + up) / 2),
	(left, up, upLeft) => {
		const estimate = left + up - upLeft;
		const distLeft = Math.abs(estimate - left);
		const distUp = Math.abs(estimate - up);
		const distUpLeft = Math.abs(estimate - upLeft);
		if (distLeft <= distUp && distLeft <= distUpLeft) {
			return left;
		}
		return distUp <= distUpLeft ? up : upLeft;
	},
];

function encodeChunk(type, payload) {
	const body = Buffer.concat([Buffer.from(type, 'ascii'), payload]);
	const out = Buffer.alloc(body.length + 8);
	out.writeUInt32BE(payload.length, 0);
	body.copy(out, 4);
	out.writeUInt32BE(zlib.crc32(body), body.length + 4);
	return out;
}

/**
 * Decode a non-interlaced 8-bit RGB or RGBA PNG buffer into raw RGBA bytes.
 *
 * Supports scanline filters 0-4, multiple IDAT chunks, and 6-byte RGB `tRNS`
 * key transparency; rejects corrupt headers, invalid `tRNS`, truncated data,
 * unsupported bit depths/color types/interlacing, and unknown filter bytes.
 *
 * @param {Buffer|Uint8Array} input Raw PNG bytes.
 * @return {{ width: number, height: number, data: Uint8Array }} RGBA image.
 */
export function decodePngRgba(input) {
	if (!(input instanceof Uint8Array)) {
		throw new Error('Invalid PNG signature or IHDR');
	}
	const buf = Buffer.isBuffer(input) ? input : Buffer.from(input);
	const okSig = buf.length >= 33 && buf.subarray(0, 8).equals(PNG_SIGNATURE);
	const okIhdr = okSig && buf.readUInt32BE(8) === 13;
	if (!okIhdr || buf.toString('ascii', 12, 16) !== 'IHDR') {
		throw new Error('Invalid PNG signature or IHDR');
	}
	const width = buf.readUInt32BE(16);
	const height = buf.readUInt32BE(20);
	const bpp = { 2: 3, 6: 4 }[buf[25]] || 0;
	const okFmt = width && height && buf[24] === 8 && bpp;
	if (!okFmt || buf[26] || buf[27] || buf[28]) {
		const info = `depth=${buf[24]}, color=${buf[25]}, interlace=${buf[28]}`;
		throw new Error(`Unsupported PNG (${info})`);
	}

	const idats = [];
	let trns = null;
	let off = 8;
	let hasEnd = false;
	while (off < buf.length) {
		const len = off + 12 <= buf.length ? buf.readUInt32BE(off) : -1;
		if (len < 0 || off + 12 + len > buf.length) {
			throw new Error('Truncated PNG chunk');
		}
		const tag = buf.toString('ascii', off + 4, off + 8);
		if (tag === 'IDAT') {
			idats.push(buf.subarray(off + 8, off + 8 + len));
		} else if (tag === 'tRNS') {
			if (trns || bpp === 4 || len !== 6 || idats.length) {
				throw new Error('Invalid PNG tRNS chunk');
			}
			trns = buf.subarray(off + 8, off + 8 + len);
		} else if (tag === 'IEND') {
			hasEnd = len === 0;
			break;
		}
		off += len + 12;
	}
	if (!hasEnd || !idats.length) {
		throw new Error('Missing PNG IDAT or IEND');
	}

	const stride = width * bpp;
	const raw = zlib.inflateSync(Buffer.concat(idats));
	if (raw.length < height * (stride + 1)) {
		throw new Error('Truncated PNG scanlines');
	}
	const dec = new Uint8Array(height * stride);
	for (let y = 0; y < height; y += 1) {
		const row = y * (stride + 1);
		const predict = FILTER_PREDICTORS[raw[row]];
		if (!predict) {
			throw new Error(`Unsupported PNG filter: ${raw[row]}`);
		}
		const dst = y * stride;
		const prev = dst - stride;
		for (let i = 0; i < stride; i += 1) {
			const left = i >= bpp ? dec[dst + i - bpp] : 0;
			const up = y ? dec[prev + i] : 0;
			const upLeft = y && i >= bpp ? dec[prev + i - bpp] : 0;
			dec[dst + i] = (raw[row + 1 + i] + predict(left, up, upLeft)) % 256;
		}
	}
	if (bpp === 4) {
		return { width, height, data: dec };
	}

	const data = new Uint8Array(width * height * 4);
	const key = trns
		? [trns.readUInt16BE(0), trns.readUInt16BE(2), trns.readUInt16BE(4)]
		: null;
	for (let p = 0; p < width * height; p += 1) {
		const [r, g, b] = [dec[p * 3], dec[p * 3 + 1], dec[p * 3 + 2]];
		const hit = key && r === key[0] && g === key[1] && b === key[2];
		data.set([r, g, b, hit ? 0 : 255], p * 4);
	}
	return { width, height, data };
}

/**
 * Encode raw 8-bit RGBA pixels into a valid non-interlaced PNG buffer.
 *
 * @param {number}     width  Image width in pixels.
 * @param {number}     height Image height in pixels.
 * @param {Uint8Array} rgba   Contiguous RGBA bytes (`width * height * 4`).
 * @return {Buffer} Encoded PNG bytes.
 */
export function encodePngRgba(width, height, rgba) {
	const okDims = Number.isInteger(width) && Number.isInteger(height);
	if (!okDims || width < 1 || height < 1) {
		throw new Error('Invalid PNG dimensions');
	}
	const stride = width * 4;
	if (!(rgba instanceof Uint8Array) || rgba.length !== stride * height) {
		throw new Error('Invalid RGBA buffer length');
	}
	const ihdr = Buffer.alloc(13);
	ihdr.writeUInt32BE(width, 0);
	ihdr.writeUInt32BE(height, 4);
	ihdr.set([8, 6], 8);
	const raw = Buffer.alloc((stride + 1) * height);
	for (let y = 0; y < height; y += 1) {
		const row = rgba.subarray(y * stride, (y + 1) * stride);
		raw.set(row, y * (stride + 1) + 1);
	}
	const idat = encodeChunk('IDAT', zlib.deflateSync(raw));
	const iend = encodeChunk('IEND', Buffer.alloc(0));
	return Buffer.concat([
		PNG_SIGNATURE,
		encodeChunk('IHDR', ihdr),
		idat,
		iend,
	]);
}

/**
 * Diff two PNG buffers pixel-by-pixel and render a red pixel-diff overlay PNG.
 *
 * Dimension mismatches compare over the union of both images (`inBase || inCurr`)
 * without out-of-bounds reads; doubly-empty corners remain transparent and are
 * excluded from `totalPixels` and `changedPixels`.
 *
 * @param {Buffer|Uint8Array} baselineBuf   Baseline ("Before") PNG bytes.
 * @param {Buffer|Uint8Array} currentBuf    Current ("After") PNG bytes.
 * @param {number}            [tolerance=0] Allowed per-channel delta.
 * @return {Object} Diff metrics, dimensions, and overlay PNG buffer.
 */
export function diffPngBuffers(baselineBuf, currentBuf, tolerance = 0) {
	const base = decodePngRgba(baselineBuf);
	const curr = decodePngRgba(currentBuf);
	const [bData, cData] = [base.data, curr.data];
	const width = Math.max(base.width, curr.width);
	const height = Math.max(base.height, curr.height);
	const out = new Uint8Array(width * height * 4);
	let totalPixels = 0;
	let changedPixels = 0;

	for (let y = 0; y < height; y += 1) {
		for (let x = 0; x < width; x += 1) {
			const inBase = x < base.width && y < base.height;
			const inCurr = x < curr.width && y < curr.height;
			if (!inBase && !inCurr) {
				continue;
			}
			totalPixels += 1;
			let ok = inBase && inCurr;
			const bi = (y * base.width + x) * 4;
			const ci = (y * curr.width + x) * 4;
			for (let c = 0; ok && c < 4; c += 1) {
				ok = Math.abs(bData[bi + c] - cData[ci + c]) <= tolerance;
			}
			changedPixels += ok ? 0 : 1;
			const sum = ok ? cData[ci] + cData[ci + 1] + cData[ci + 2] : 0;
			const gray = Math.round(sum / 12) + 191;
			const px = ok ? [gray, gray, gray, 255] : [255, 0, 64, 255];
			out.set(px, (y * width + x) * 4);
		}
	}

	const pct = ((changedPixels / totalPixels) * 100).toFixed(4);
	const same = base.width === curr.width && base.height === curr.height;
	return {
		width,
		height,
		baselineSize: `${base.width}x${base.height}`,
		currentSize: `${curr.width}x${curr.height}`,
		dimensionMismatch: !same,
		totalPixels,
		changedPixels,
		percentChanged: Number(pct),
		diffPng: encodePngRgba(width, height, out),
	};
}
