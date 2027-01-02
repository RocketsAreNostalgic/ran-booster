/**
 * Pure-Node PNG RGBA codec, red pixel-diff overlay generator, and standalone
 * HTML review sheet renderer for RAN Booster visual-parity checks.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import zlib from 'node:zlib';
import { escapeHtml } from '../degraded-screens/contact-sheet.mjs';
import { REPO_ROOT } from '../helpers/wp-env.mjs';

const DEFAULT_ROOT = path.resolve(REPO_ROOT, 'build/visual-parity');
const PNG_SIG = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);
const SAFE_PNG = /^[a-z0-9][a-z0-9-]{1,95}\.png$/;
const SAFE_IMG =
	/^(?:\.\.\/[a-z0-9][a-z0-9_-]{0,63}\/)?(?:[a-z0-9][a-z0-9_-]{0,63}\/)*[a-z0-9][a-z0-9-]{1,95}\.png$/;
const PREDICTORS = [
	() => 0,
	(left) => left,
	(_left, up) => up,
	(left, up) => Math.floor((left + up) / 2),
	(a, b, c) => {
		const [pa, pb, pc] = [a, b, c].map((v) => Math.abs(a + b - c - v));
		if (pa <= pb && pa <= pc) {
			return a;
		}
		return pb <= pc ? b : c;
	},
];

const encodeChunk = (type, data) => {
	const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
	const out = Buffer.alloc(body.length + 8);
	out.writeUInt32BE(data.length, 0);
	body.copy(out, 4);
	out.writeUInt32BE(zlib.crc32(body), body.length + 4);
	return out;
};

const realPath = (p) => {
	const abs = path.resolve(p);
	if (fs.existsSync(abs)) {
		return fs.realpathSync(abs);
	}
	const dir = path.dirname(abs);
	return dir === abs ? abs : path.join(realPath(dir), path.basename(abs));
};

const containPath = (rootDir, target) => {
	const resolved = realPath(target);
	const rel = path.relative(realPath(rootDir), resolved);
	const outside = rel === '..' || rel.startsWith(`..${path.sep}`);
	if (outside || path.isAbsolute(rel)) {
		throw new Error(`Path escapes visual-parity root: ${target}`);
	}
	return resolved;
};

const isChangedEntry = (e) => e.status !== 'ok' || e.changedPixels > 0;

const safeImgSrc = (src) => {
	if (src && (typeof src !== 'string' || !SAFE_IMG.test(src))) {
		throw new Error(`Unsafe relative image path: ${src}`);
	}
	return src || '';
};

/**
 * Decode a non-interlaced 8-bit RGB or RGBA PNG buffer into raw RGBA bytes.
 *
 * @param {Buffer|Uint8Array} input Raw PNG bytes.
 * @return {{ width: number, height: number, data: Uint8Array }} Decoded RGBA pixels.
 */
export function decodePngRgba(input) {
	const buf = input instanceof Uint8Array ? Buffer.from(input) : null;
	const okSig = buf && buf.length >= 33 && buf.subarray(0, 8).equals(PNG_SIG);
	const okIhdr = okSig && buf.readUInt32BE(8) === 13;
	if (!okIhdr || buf.toString('ascii', 12, 16) !== 'IHDR') {
		throw new Error('Invalid PNG signature or IHDR');
	}
	const [width, height] = [buf.readUInt32BE(16), buf.readUInt32BE(20)];
	const bpp = { 2: 3, 6: 4 }[buf[25]] || 0;
	const okFmt = width && height && buf[24] === 8 && bpp;
	if (!okFmt || buf[26] || buf[27] || buf[28]) {
		const info = `depth=${buf[24]}, color=${buf[25]}, interlace=${buf[28]}`;
		throw new Error(`Unsupported PNG (${info})`);
	}
	const idats = [];
	let [off, hasEnd] = [8, false];
	while (off < buf.length) {
		const len = off + 12 <= buf.length ? buf.readUInt32BE(off) : -1;
		if (len < 0 || off + 12 + len > buf.length) {
			throw new Error('Truncated PNG chunk');
		}
		const tag = buf.toString('ascii', off + 4, off + 8);
		if (tag === 'IDAT') {
			idats.push(buf.subarray(off + 8, off + 8 + len));
		} else if (tag === 'IEND') {
			hasEnd = true;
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
		const predict = PREDICTORS[raw[row]];
		if (!predict) {
			throw new Error(`Unsupported PNG filter: ${raw[row]}`);
		}
		const [dst, prev] = [y * stride, (y - 1) * stride];
		for (let i = 0; i < stride; i += 1) {
			const l = i >= bpp ? dec[dst + i - bpp] : 0;
			const u = y ? dec[prev + i] : 0;
			const ul = y && i >= bpp ? dec[prev + i - bpp] : 0;
			dec[dst + i] = (raw[row + 1 + i] + predict(l, u, ul)) % 256;
		}
	}
	if (bpp === 4) {
		return { width, height, data: dec };
	}
	const data = new Uint8Array(width * height * 4);
	for (let p = 0; p < width * height; p += 1) {
		const s = p * 3;
		data.set([dec[s], dec[s + 1], dec[s + 2], 255], p * 4);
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
	return Buffer.concat([PNG_SIG, encodeChunk('IHDR', ihdr), idat, iend]);
}

/**
 * Diff two PNG buffers pixel-by-pixel and render a red pixel-diff overlay PNG.
 *
 * Dimension mismatches compare over the union canvas without out-of-bounds
 * reads, marking non-overlapping pixels red and setting `dimensionMismatch`.
 *
 * @param {Buffer|Uint8Array} baselineBuf   Baseline ("Before") PNG bytes.
 * @param {Buffer|Uint8Array} currentBuf    Current ("After") PNG bytes.
 * @param {number}            [tolerance=0] Allowed per-channel delta.
 * @return {{ width: number, height: number, baselineSize: string, currentSize: string, dimensionMismatch: boolean, totalPixels: number, changedPixels: number, percentChanged: number, diffPng: Buffer }} Diff metrics and overlay PNG.
 */
export function diffPngBuffers(baselineBuf, currentBuf, tolerance = 0) {
	const base = decodePngRgba(baselineBuf);
	const curr = decodePngRgba(currentBuf);
	const [bD, cD] = [base.data, curr.data];
	const width = Math.max(base.width, curr.width);
	const height = Math.max(base.height, curr.height);
	const out = new Uint8Array(width * height * 4);
	let changedPixels = 0;
	for (let y = 0; y < height; y += 1) {
		for (let x = 0; x < width; x += 1) {
			const inBase = x < base.width && y < base.height;
			let ok = inBase && x < curr.width && y < curr.height;
			const bi = (y * base.width + x) * 4;
			const ci = (y * curr.width + x) * 4;
			for (let c = 0; ok && c < 4; c += 1) {
				ok = Math.abs(bD[bi + c] - cD[ci + c]) <= tolerance;
			}
			changedPixels += ok ? 0 : 1;
			const s = ok ? cD[ci] + cD[ci + 1] + cD[ci + 2] : 0;
			const g = Math.round(s / 12) + 191;
			const px = ok ? [g, g, g, 255] : [255, 0, 64, 255];
			out.set(px, (y * width + x) * 4);
		}
	}
	const totalPixels = width * height;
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

/**
 * Resolve visual-parity directories from environment variables or defaults.
 *
 * @param {NodeJS.ProcessEnv} [env=process.env] Environment map.
 * @return {{ outputRoot: string, baselineDir: string, currentDir: string, diffDir: string }} Resolved paths.
 */
export const resolveVisualDirs = (env = process.env) => {
	const root = path.resolve(env.RAN_VISUAL_PARITY_DIR || DEFAULT_ROOT);
	const pick = (k, sub) => path.resolve(env[k] || `${root}/${sub}`);
	return {
		outputRoot: root,
		baselineDir: pick('RAN_VISUAL_BASELINE_DIR', 'baseline'),
		currentDir: pick('RAN_VISUAL_CURRENT_DIR', 'current'),
		diffDir: pick('RAN_VISUAL_DIFF_DIR', 'diff'),
	};
};

/**
 * Render a self-contained HTML review sheet comparing Before, After, and Red
 * Pixel-Diff Overlay captures with strict escaping and safe relative paths.
 *
 * @param {Object}   payload             Review sheet data.
 * @param {string}   payload.generatedAt ISO-8601 timestamp.
 * @param {Object[]} payload.entries     Per-capture diff entries.
 * @return {string} Standalone HTML document.
 */
export function renderVisualDiffHtml({ generatedAt, entries }) {
	const changed = entries.filter(isChangedEntry);
	const fig = (name, label, src) => {
		const s = safeImgSrc(src);
		return `<figure><figcaption>${escapeHtml(label)}</figcaption>${s ? `<a href="${escapeHtml(s)}" target="_blank" rel="noopener noreferrer"><img src="${escapeHtml(s)}" alt="${escapeHtml(`${name} — ${label}`)}" loading="lazy"></a>` : '<p class="missing">Missing</p>'}</figure>`;
	};
	const card = (e) => {
		const tone = e.status === 'ok' && e.changedPixels === 0 ? 'ok' : 'warn';
		const pct = `${Number(e.percentChanged ?? 0).toFixed(2)}% changed (${e.changedPixels} px)`;
		const dims = e.dimensions ? ` (${e.dimensions})` : '';
		let badge = e.status === 'ok' ? pct : e.status;
		if (e.status === 'dimension-mismatch') {
			badge = `${e.status}${dims} · ${pct}`;
		}
		const imgs =
			fig(e.name, 'Before', e.beforeSrc) +
			fig(e.name, 'After', e.afterSrc) +
			fig(e.name, 'Red Pixel-Diff Overlay', e.diffSrc);
		return `<article class="card"><header class="card__header"><h2><code>${escapeHtml(e.name)}</code></h2><span class="badge badge--${tone}">${escapeHtml(badge)}</span></header><div class="grid">${imgs}</div></article>`;
	};
	return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>RAN Booster — Visual Parity Diff Sheet</title><style>body{margin:0;padding:24px;font-family:system-ui,sans-serif;background:#f6f7f7;color:#1d2327}.sheet-header,.card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:16px 20px;margin-bottom:20px}.card__header{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:8px;margin-bottom:12px}.card__header h2{margin:0;font-size:1rem}.badge{padding:2px 10px;border-radius:999px;font-size:.82rem;font-weight:600}.badge--ok{background:#edfaef;color:#005c12}.badge--warn{background:#fcf0f1;color:#8a2424}.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}@media (max-width:900px){.grid{grid-template-columns:1fr}}figure{margin:0;border:1px solid #dcdcde;border-radius:4px}figcaption{padding:6px 10px;font-size:.82rem;background:#f0f0f1;border-bottom:1px solid #dcdcde}figure a:focus-visible{outline:2px solid #2271b1;outline-offset:2px}figure img{display:block;width:100%;height:auto}.missing{padding:16px;color:#8a2424;margin:0}</style></head><body><header class="sheet-header"><h1>RAN Booster — Visual Parity Diff Sheet</h1><p>Generated ${escapeHtml(generatedAt)} · Captures: <strong>${escapeHtml(entries.length)}</strong> · Changed/missing: <strong>${escapeHtml(changed.length)}</strong></p></header><main>${entries.map(card).join('\n')}</main></body></html>`;
}

/**
 * Diff matching PNG captures between `baselineDir` and `currentDir`, writing
 * overlays, `index.html`, and `summary.json` into `diffDir` inside `outputRoot`.
 *
 * @param {Object} [opts]             Directory and diff options.
 * @param {string} [opts.outputRoot]  Containing root directory.
 * @param {string} opts.baselineDir   Baseline PNG directory.
 * @param {string} opts.currentDir    Current PNG directory.
 * @param {string} opts.diffDir       Output diff directory.
 * @param {number} [opts.tolerance=0] Allowed per-channel delta.
 * @param {string} [opts.generatedAt] Optional ISO-8601 timestamp override.
 * @return {{ htmlPath: string, summaryPath: string, entries: Object[], maxPercentChanged: number, changedCount: number }} Run summary.
 */
export function runVisualDiff(opts = resolveVisualDirs()) {
	const fallback = path.dirname(path.resolve(opts.diffDir));
	const root = path.resolve(opts.outputRoot || fallback);
	const baselineDir = containPath(root, opts.baselineDir);
	const currentDir = containPath(root, opts.currentDir);
	const diffDir = containPath(root, opts.diffDir);
	const generatedAt = opts.generatedAt || new Date().toISOString();
	const isFile = (d, f) =>
		SAFE_PNG.test(f) && fs.lstatSync(`${d}/${f}`).isFile();
	const list = (d) =>
		fs.existsSync(d) ? fs.readdirSync(d).filter((f) => isFile(d, f)) : [];
	const baseSet = new Set(list(baselineDir));
	const currSet = new Set(list(currentDir));
	const names = [...new Set([...baseSet, ...currSet])].sort();
	if (!names.length) {
		throw new Error(`No PNGs in ${baselineDir} or ${currentDir}`);
	}
	const overlaysDir = containPath(root, path.join(diffDir, 'overlays'));
	fs.mkdirSync(overlaysDir, { recursive: true });
	const toRel = (to) =>
		safeImgSrc(path.relative(diffDir, to).split(path.sep).join('/'));
	const tol = opts.tolerance ?? 0;
	const read = fs.readFileSync;
	const entries = names.map((name) => {
		const hasB = baseSet.has(name);
		const hasC = currSet.has(name);
		const bPath = path.join(baselineDir, name);
		const cPath = path.join(currentDir, name);
		const oPath = path.join(overlaysDir, name);
		let diff = null;
		if (hasB && hasC) {
			diff = diffPngBuffers(read(bPath), read(cPath), tol);
			fs.writeFileSync(oPath, diff.diffPng);
		}
		let status = hasB ? 'missing-current' : 'missing-baseline';
		if (diff) {
			status = diff.dimensionMismatch ? 'dimension-mismatch' : 'ok';
		}
		const entry = {
			name,
			status,
			changedPixels: diff?.changedPixels ?? -1,
			percentChanged: diff?.percentChanged ?? 100,
			beforeSrc: hasB ? toRel(bPath) : '',
			afterSrc: hasC ? toRel(cPath) : '',
			diffSrc: diff ? toRel(oPath) : '',
		};
		if (diff?.dimensionMismatch) {
			entry.dimensions = `${diff.baselineSize} -> ${diff.currentSize}`;
		}
		return entry;
	});
	const pcts = entries.map((e) => e.percentChanged);
	const maxPercentChanged = Math.max(0, ...pcts);
	const changedCount = entries.filter(isChangedEntry).length;
	const htmlPath = path.join(diffDir, 'index.html');
	const summaryPath = path.join(diffDir, 'summary.json');
	const summary = { generatedAt, changedCount, maxPercentChanged, entries };
	fs.writeFileSync(htmlPath, renderVisualDiffHtml({ generatedAt, entries }));
	fs.writeFileSync(summaryPath, JSON.stringify(summary, null, 2));
	return { htmlPath, summaryPath, entries, maxPercentChanged, changedCount };
}

const entryFile = process.argv[1] ? path.resolve(process.argv[1]) : '';
if (entryFile === fileURLToPath(import.meta.url)) {
	const r = runVisualDiff(resolveVisualDirs());
	const msg = `Visual diff: ${r.entries.length} captures, ${r.changedCount} changed/missing, max ${r.maxPercentChanged.toFixed(2)}%.\n`;
	process.stdout.write(msg);
}
