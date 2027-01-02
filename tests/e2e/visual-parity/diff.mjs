/**
 * Visual-parity diff runner, standalone HTML review sheet renderer, and CLI
 * for RAN Booster before/after screenshot comparisons (zero npm deps).
 *
 * Reuses `diffPngBuffers` from `./png-diff.mjs` and canonical containment
 * helpers from `../helpers/wp-env.mjs`.
 */

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { escapeHtml } from '../degraded-screens/contact-sheet.mjs';
import {
	isSameOrWithin,
	REPO_ROOT,
	resolveCanonicalPath,
} from '../helpers/wp-env.mjs';
import { diffPngBuffers } from './png-diff.mjs';

const DEFAULT_ROOT = path.resolve(REPO_ROOT, 'build/visual-parity');
const SAFE_PNG = /^[A-Za-z0-9][A-Za-z0-9._-]*\.png$/;
const SAFE_SEG = /^(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2})+$/;
const BAD_DEC = /[\x00-\x1f\x7f/\\:]/;
const { O_WRONLY, O_CREAT, O_TRUNC, O_NOFOLLOW = 0 } = fs.constants;
const WRITE_FLAGS = O_WRONLY + O_CREAT + O_TRUNC + O_NOFOLLOW;

const SHEET_CSS = `
body { margin: 0; padding: 24px; font: 14px/1.4 system-ui, sans-serif; background: #f6f7f7; color: #1d2327; }
body, main { display: grid; gap: 16px; }
.head, .card { background: #fff; border: 1px solid #dcdcde; border-radius: 6px; padding: 16px; }
.card { display: grid; gap: 12px; }
.card-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; }
.card-head h2 { margin: 0; font-size: 1rem; }
.badge { padding: 2px 10px; border-radius: 999px; font-size: .82rem; font-weight: 600; }
.ok { background: #edfaef; color: #005c12; }
.warn { background: #fcf0f1; color: #8a2424; }
.grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
@media (max-width: 900px) { .grid { grid-template-columns: 1fr; } }
figure { margin: 0; border: 1px solid #dcdcde; border-radius: 4px; }
figcaption { padding: 6px 10px; font-size: .82rem; background: #f0f0f1; border-bottom: 1px solid #dcdcde; }
figure a:focus-visible { outline: 2px solid #2271b1; outline-offset: 2px; }
figure img { display: block; width: 100%; height: auto; }
.missing { padding: 16px; color: #8a2424; margin: 0; }`;

const lstat = (p) => fs.lstatSync(p, { throwIfNoEntry: false });
const isChanged = (e) => e.status !== 'ok' || e.changedPixels > 0;
const sameDir = (a, b) => isSameOrWithin(a, b) && isSameOrWithin(b, a);
const encHex = (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`;
const encSeg = (s) =>
	s === '..' ? '..' : encodeURIComponent(s).replace(/[!'()*]/g, encHex);

function assertDir(root, dir, label, noLink) {
	const abs = typeof dir === 'string' && dir.trim() ? path.resolve(dir) : '';
	const st = abs ? lstat(abs) : null;
	if (noLink && st && (st.isSymbolicLink() || !st.isDirectory())) {
		throw new Error(`Refusing symlink or non-directory ${label}`);
	}
	const canon = abs ? resolveCanonicalPath(abs) : '';
	if (!canon || !isSameOrWithin(canon, root)) {
		throw new Error(`${label} escapes visual-parity root`);
	}
	return canon;
}

function okDirSeg(s) {
	try {
		const d = SAFE_SEG.test(s) ? decodeURIComponent(s) : '';
		return Boolean(d) && d !== '.' && d !== '..' && !BAD_DEC.test(d);
	} catch {
		return false;
	}
}

function assertSafeRelImg(src, maxUp = 1) {
	if (!src) {
		return '';
	}
	const segs = typeof src === 'string' ? src.split('/') : [];
	const up = segs.findIndex((s) => s !== '..');
	const rest = up < 0 ? [] : segs.slice(up);
	const file = rest.pop() || '';
	const okFile = SAFE_PNG.test(file) && !file.includes('..');
	if (up < 0 || up > maxUp || !okFile || !rest.every(okDirSeg)) {
		throw new Error(`Unsafe relative image path: ${String(src)}`);
	}
	return src;
}

function assertRegularFile(root, target, allowMissing = true) {
	const parent = resolveCanonicalPath(path.dirname(target));
	if (!isSameOrWithin(parent, root)) {
		throw new Error('Path escapes visual-parity root');
	}
	const st = lstat(target);
	const bad = st ? st.isSymbolicLink() || !st.isFile() : !allowMissing;
	if (bad) {
		const base = path.basename(target);
		throw new Error(`Refusing symlink or non-file: ${base}`);
	}
}

function writeNoFollow(root, target, content) {
	assertRegularFile(root, target);
	const fd = fs.openSync(target, WRITE_FLAGS, 0o644);
	try {
		fs.writeFileSync(fd, content);
	} finally {
		fs.closeSync(fd);
	}
}

function listPngs(dir, root, label) {
	const dirSt = lstat(dir);
	if (!dirSt) {
		return [];
	}
	if (!dirSt.isDirectory()) {
		throw new Error(`Expected directory for ${label}`);
	}
	return fs.readdirSync(dir).filter((name) => {
		if (!/\.png$/i.test(name)) {
			return false;
		}
		if (!SAFE_PNG.test(name) || name.includes('..')) {
			throw new Error(`Unsafe PNG capture filename: ${name}`);
		}
		assertRegularFile(root, path.join(dir, name), false);
		return true;
	});
}

/**
 * Resolve visual-parity directories from environment variables or defaults.
 *
 * @param {NodeJS.ProcessEnv} [env=process.env] Environment map.
 * @return {Object} Resolved `outputRoot`, `baselineDir`, `currentDir`, `diffDir`.
 */
export function resolveVisualDirs(env = process.env) {
	const outputRoot = path.resolve(env.RAN_VISUAL_PARITY_DIR || DEFAULT_ROOT);
	const pick = (k, sub) => path.resolve(env[k] || path.join(outputRoot, sub));
	return {
		outputRoot,
		baselineDir: pick('RAN_VISUAL_BASELINE_DIR', 'baseline'),
		currentDir: pick('RAN_VISUAL_CURRENT_DIR', 'current'),
		diffDir: pick('RAN_VISUAL_DIFF_DIR', 'diff'),
	};
}

/**
 * Render a standalone HTML review sheet comparing Before, After, and Red
 * Pixel-Diff Overlay captures with strict escaping and safe relative paths.
 *
 * @param {Object}   payload             Review sheet data.
 * @param {string}   payload.generatedAt ISO-8601 timestamp.
 * @param {Object[]} payload.entries     Per-capture diff entries.
 * @param {number}   [payload.maxUp=1]   Allowed leading `../` segments.
 * @return {string} Standalone HTML document.
 */
export function renderVisualDiffHtml({ generatedAt, entries, maxUp = 1 }) {
	const h = escapeHtml;
	const changed = entries.filter(isChanged).length;
	const fig = (name, label, src) => {
		const safe = h(assertSafeRelImg(src, maxUp));
		const img = `<img src="${safe}" alt="${h(`${name} — ${label}`)}" loading="lazy">`;
		const link = `<a href="${safe}" target="_blank" rel="noopener noreferrer">${img}</a>`;
		const body = safe ? link : '<p class="missing">Missing</p>';
		return `<figure><figcaption>${h(label)}</figcaption>${body}</figure>`;
	};
	const cards = entries.map((e) => {
		const tone = isChanged(e) ? 'warn' : 'ok';
		const pct = `${Number(e.percentChanged ?? 0).toFixed(2)}% changed (${e.changedPixels} px)`;
		let badge = e.status === 'ok' ? pct : e.status;
		if (e.status === 'dimension-mismatch') {
			badge = `${e.status}${e.dimensions ? ` (${e.dimensions})` : ''} · ${pct}`;
		}
		const imgs = [
			fig(e.name, 'Before', e.beforeSrc),
			fig(e.name, 'After', e.afterSrc),
			fig(e.name, 'Red Pixel-Diff Overlay', e.diffSrc),
		].join('');
		return [
			`<article class="card"><header class="card-head"><h2><code>${h(e.name)}</code></h2>`,
			`<span class="badge ${tone}">${h(badge)}</span></header>`,
			`<div class="grid">${imgs}</div></article>`,
		].join('\n');
	});
	return [
		'<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">',
		'<meta name="viewport" content="width=device-width,initial-scale=1">',
		'<title>RAN Booster — Visual Parity Diff Sheet</title>',
		`<style>${SHEET_CSS}</style></head><body>`,
		'<header class="head"><h1>RAN Booster — Visual Parity Diff Sheet</h1>',
		`<p>Generated ${h(generatedAt)} · Captures: <strong>${h(entries.length)}</strong>`,
		` · Changed/missing: <strong>${h(changed)}</strong></p></header>`,
		`<main>${cards.join('\n')}</main></body></html>`,
	].join('\n');
}

/**
 * Diff matching PNG captures between `baselineDir` and `currentDir`, writing
 * overlays, `index.html`, and `summary.json` into `diffDir` inside `outputRoot`.
 *
 * Validates all directories, capture filenames, and PNG diffs in memory before
 * removing stale overlays or writing output files.
 *
 * @param {Object} [opts] Directory and diff options.
 * @return {Object} Written paths, entries, `maxPercentChanged`, `changedCount`.
 */
export function runVisualDiff(opts = resolveVisualDirs()) {
	const fb = path.dirname(path.resolve(opts.diffDir || DEFAULT_ROOT));
	const root = resolveCanonicalPath(opts.outputRoot || fb);
	const baseDir = assertDir(root, opts.baselineDir, 'baselineDir', false);
	const currDir = assertDir(root, opts.currentDir, 'currentDir', false);
	const diffDir = assertDir(root, opts.diffDir, 'diffDir', true);
	const overlaysDir = path.join(diffDir, 'overlays');
	const canonOv = assertDir(root, overlaysDir, 'overlaysDir', true);
	const outDirs = [diffDir, canonOv];
	if (outDirs.some((o) => sameDir(o, baseDir) || sameDir(o, currDir))) {
		throw new Error('Output dir must not match baselineDir or currentDir');
	}

	const baseSet = new Set(listPngs(baseDir, root, 'baselineDir'));
	const currSet = new Set(listPngs(currDir, root, 'currentDir'));
	const names = [...new Set([...baseSet, ...currSet])].sort();
	if (!names.length) {
		throw new Error('No PNG captures found in baselineDir or currentDir');
	}

	const relRoot = path.relative(root, diffDir);
	const maxUp = relRoot ? relRoot.split(path.sep).length : 0;
	const rel = (to) => {
		const parts = path.relative(diffDir, to).split(path.sep);
		return assertSafeRelImg(parts.map(encSeg).join('/'), maxUp);
	};
	const [tol, read] = [opts.tolerance ?? 0, fs.readFileSync];
	const overlays = [];
	const entries = names.map((name) => {
		const bPath = baseSet.has(name) ? path.join(baseDir, name) : '';
		const cPath = currSet.has(name) ? path.join(currDir, name) : '';
		const oPath = path.join(overlaysDir, name);
		let diff = null;
		if (bPath && cPath) {
			diff = diffPngBuffers(read(bPath), read(cPath), tol);
			overlays.push([oPath, diff.diffPng]);
		}
		let status = bPath ? 'missing-current' : 'missing-baseline';
		if (diff) {
			status = diff.dimensionMismatch ? 'dimension-mismatch' : 'ok';
		}
		const entry = {
			name,
			status,
			changedPixels: diff?.changedPixels ?? -1,
			percentChanged: diff?.percentChanged ?? 100,
			beforeSrc: bPath ? rel(bPath) : '',
			afterSrc: cPath ? rel(cPath) : '',
			diffSrc: diff ? rel(oPath) : '',
		};
		if (diff?.dimensionMismatch) {
			entry.dimensions = `${diff.baselineSize} -> ${diff.currentSize}`;
		}
		return entry;
	});

	const generatedAt = opts.generatedAt || new Date().toISOString();
	const pcts = entries.map((e) => e.percentChanged);
	const maxPercentChanged = Math.max(0, ...pcts);
	const changedCount = entries.filter(isChanged).length;
	const htmlPath = path.join(diffDir, 'index.html');
	const summaryPath = path.join(diffDir, 'summary.json');
	const html = renderVisualDiffHtml({ generatedAt, entries, maxUp });
	const summary = { generatedAt, changedCount, maxPercentChanged, entries };

	const existing = lstat(overlaysDir)
		? fs.readdirSync(overlaysDir).map((f) => path.join(overlaysDir, f))
		: [];
	const planned = overlays.map(([f]) => f);
	for (const fp of [htmlPath, summaryPath, ...existing, ...planned]) {
		assertRegularFile(root, fp);
	}

	fs.mkdirSync(overlaysDir, { recursive: true });
	for (const fp of existing.filter((f) => /\.png$/i.test(f))) {
		fs.unlinkSync(fp);
	}
	overlays.forEach(([fp, buf]) => writeNoFollow(root, fp, buf));
	writeNoFollow(root, htmlPath, html);
	writeNoFollow(root, summaryPath, JSON.stringify(summary, null, 2));
	return { htmlPath, summaryPath, entries, maxPercentChanged, changedCount };
}

const self = resolveCanonicalPath(fileURLToPath(import.meta.url));
if (process.argv[1] && resolveCanonicalPath(process.argv[1]) === self) {
	try {
		const r = runVisualDiff(resolveVisualDirs());
		const pct = r.maxPercentChanged.toFixed(2);
		process.stdout.write(
			`Visual diff: ${r.entries.length} captures, ${r.changedCount} changed/missing, max ${pct}%.\n`
		);
	} catch (err) {
		process.stderr.write(`Visual diff error: ${err?.message ?? err}\n`);
		process.exitCode = 1;
	}
}
