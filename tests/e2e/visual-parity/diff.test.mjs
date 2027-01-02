/**
 * Unit tests for visual-parity diff runner, HTML review sheet, and CLI
 * (discovered automatically by `pnpm test:e2e:unit`).
 */

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import * as vp from './diff.mjs';
import { encodePngRgba } from './png-diff.mjs';

const CLI = fileURLToPath(new URL('./diff.mjs', import.meta.url));
const SQ = encodePngRgba(2, 2, new Uint8Array(16).fill(180));
const TALL = encodePngRgba(2, 3, new Uint8Array(24).fill(180));
const rm = (p) => fs.rmSync(p, { recursive: true, force: true });
const dirs = (outputRoot, baselineDir, currentDir, diffDir) => ({
	outputRoot,
	baselineDir,
	currentDir,
	diffDir,
});

function mkTmp(t) {
	const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ran-vp-'));
	const out = fs.mkdtempSync(path.join(os.tmpdir(), 'ran-vp-out-'));
	t.after(() => [root, out].forEach(rm));
	const seed = (files) =>
		Object.entries(files).forEach(([rel, data]) => {
			const fp = path.join(root, rel);
			fs.mkdirSync(path.dirname(fp), { recursive: true });
			fs.writeFileSync(fp, data);
		});
	return { root, out, seed };
}

test('runVisualDiff: versioned/nested dirs, cleanup, encoding & escaping', (t) => {
	const { root, seed } = mkTmp(t);
	const base = `${root}/v1.0.0-beta.62`;
	const curr = `${root}/Current Run#1`;
	const diffDir = `${root}/runs/latest/diff`;
	seed({
		'v1.0.0-beta.62/Overview_Desktop.png': SQ,
		'Current Run#1/Overview_Desktop.png': SQ,
		'v1.0.0-beta.62/form.toast.png': SQ,
		'Current Run#1/form.toast.png': TALL,
		'v1.0.0-beta.62/only-before.png': SQ,
		'Current Run#1/only-after.png': SQ,
		'runs/latest/diff/overlays/stale.png': SQ,
	});
	const res = vp.runVisualDiff({
		...dirs(root, base, curr, diffDir),
		generatedAt: '2026-12-01T00:00:00Z',
	});
	assert.equal(fs.existsSync(`${diffDir}/overlays/stale.png`), false);
	const got = res.entries.map((e) => `${e.name}:${e.status}`);
	assert.deepEqual(got, [
		'Overview_Desktop.png:ok',
		'form.toast.png:dimension-mismatch',
		'only-after.png:missing-baseline',
		'only-before.png:missing-current',
	]);
	const html = fs.readFileSync(res.htmlPath, 'utf8');
	assert.ok(html.includes('../../../v1.0.0-beta.62/Overview_Desktop.png'));
	assert.ok(html.includes('../../../Current%20Run%231/Overview_Desktop.png'));
	const sum = JSON.parse(fs.readFileSync(res.summaryPath, 'utf8'));
	assert.equal(sum.changedCount, 3);
	assert.match(vp.resolveVisualDirs({}).diffDir, /visual-parity[\\/]diff$/);

	const render = (entries, generatedAt = 't') =>
		vp.renderVisualDiffHtml({ generatedAt, entries });
	const esc = render([], `<script>"a"&'b'</script>`);
	const exp = '&lt;script&gt;&quot;a&quot;&amp;&#39;b&#39;&lt;/script&gt;';
	assert.ok(!esc.includes('<script>') && esc.includes(exp));
	for (const beforeSrc of [
		'../../a.png',
		'javascript:a.png',
		'https://x.test/a.png',
		'../%2e%2e/a.png',
		'../d%00/a.png',
		'../d\n/a.png',
	]) {
		const row = { name: 'a.png', status: 'ok', beforeSrc };
		assert.throws(() => render([row]), /Unsafe/);
	}
});

test('runVisualDiff: containment, collision, symlink, hard-link, atomic & CLI', (t) => {
	const { root, out, seed } = mkTmp(t);
	const base = `${root}/baseline`;
	const opts = dirs(root, base, `${root}/current`, `${root}/diff`);
	const run = (o = opts) => vp.runVisualDiff(o);
	seed({ 'baseline/shot.png': SQ, 'current/shot.png': SQ });
	for (const k of ['baselineDir', 'currentDir', 'diffDir']) {
		assert.throws(() => run({ ...opts, [k]: out }), /escapes/);
	}
	const col = `${root}/col`;
	const ov = `${col}/overlays`;
	for (const bad of [
		{ ...opts, currentDir: base },
		{ ...opts, diffDir: base },
		dirs(col, ov, `${col}/curr`, col),
	]) {
		assert.throws(() => run(bad), /match/i);
	}

	run();
	const victim = `${out}/victim.txt`;
	fs.writeFileSync(victim, 'keep');
	for (const rel of [
		'index.html',
		'summary.json',
		'overlays/shot.png',
		'overlays',
	]) {
		const fp = `${opts.diffDir}/${rel}`;
		rm(fp);
		fs.symlinkSync(rel === 'overlays' ? out : victim, fp);
		assert.throws(run, /symlink/i);
		fs.unlinkSync(fp);
	}
	const hard = `${opts.diffDir}/index.html`;
	rm(hard);
	fs.linkSync(victim, hard);
	assert.throws(run, /hard-link/i);
	fs.unlinkSync(hard);
	assert.equal(fs.readFileSync(victim, 'utf8'), 'keep');

	fs.writeFileSync(`${base}/bad name.png`, SQ);
	assert.throws(run, /Unsafe PNG capture/i);
	rm(`${base}/bad name.png`);
	fs.symlinkSync(`${base}/shot.png`, `${base}/link.png`);
	assert.throws(run, /symlink/i);
	rm(`${base}/link.png`);

	rm(opts.diffDir);
	seed({ 'baseline/z-bad.png': Buffer.from('bad'), 'current/z-bad.png': SQ });
	assert.throws(run, /Invalid PNG/i);
	assert.equal(fs.existsSync(opts.diffDir), false);

	const cliLink = `${root}/diff-cli.mjs`;
	fs.symlinkSync(CLI, cliLink);
	const env = { ...process.env, RAN_VISUAL_PARITY_DIR: root };
	const cli = () =>
		spawnSync(process.execPath, [cliLink], { env, encoding: 'utf8' });
	const fail = cli();
	assert.equal(fail.status, 1);
	assert.match(fail.stderr, /^Visual diff error: Invalid PNG/m);
	assert.doesNotMatch(fail.stderr, /\n\s+at /);

	rm(`${base}/z-bad.png`);
	rm(`${opts.currentDir}/z-bad.png`);
	const ok = cli();
	assert.equal(ok.status, 0);
	assert.match(ok.stdout, /Visual diff: 1 captures, 0 changed/);
});
