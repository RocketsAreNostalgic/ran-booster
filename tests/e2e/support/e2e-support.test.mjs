/**
 * Focused tests for E2E loopback support scripts:
 * - provider-stub-router.php webhook secret sanitization across manifest-seeded
 *   hooks, disk-loaded hooks state, GET list/item responses, POST/PATCH, and
 *   sanitized request logs.
 * - e2e-http-intercept.php strict HTTPS origin validation on
 *   `ran_e2e_webhook_public_origin`.
 */

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
	assertOwnedFixtureFilePath,
	assertOwnedScratchFilePath,
	buildReleaseAssetDescriptor,
	buildStubRepository,
	inspectEncryptedStorePosture,
	restoreStubManifest,
	SEED_HELPERS_PHP_PATH,
	sha256File,
	snapshotStubManifest,
} from '../helpers/journey-fixtures.mjs';
import {
	allocatePort,
	killProcessGroup,
	resolvePhpBin,
	spawnProcessGroup,
} from '../helpers/wp-env.mjs';

const SUPPORT_DIR = path.dirname(fileURLToPath(import.meta.url));
const STUB_ROUTER_PATH = path.join(SUPPORT_DIR, 'provider-stub-router.php');
const INTERCEPT_MU_PATH = path.join(SUPPORT_DIR, 'e2e-http-intercept.php');

async function waitForStubReady(baseUrl, timeoutMs = 10_000) {
	const deadline = Date.now() + timeoutMs;
	for (;;) {
		try {
			const res = await fetch(`${baseUrl}/__e2e/ready`);
			if (res.ok) {
				return;
			}
		} catch {
			// Server still booting.
		}
		if (Date.now() > deadline) {
			throw new Error(
				`Timed out waiting for provider stub at ${baseUrl}`
			);
		}
		await new Promise((resolve) => setTimeout(resolve, 50));
	}
}

test('provider-stub-router strips config.secret from manifest-seeded hooks, disk-loaded hooks, GET list/item responses, POST/PATCH, and logs', async () => {
	const root = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-stub-sanitize-')
	);
	const manifestPath = path.join(root, 'manifest.json');
	const hooksStatePath = path.join(root, 'hooks-state.json');
	const stubLogPath = path.join(root, 'stub.jsonl');
	const serverLogPath = path.join(root, 'stub-server.log');
	fs.writeFileSync(stubLogPath, '', 'utf8');

	const seededSecret = 'seeded_manifest_secret_canary_9911';
	const diskSecret = 'disk_loaded_secret_canary_8822';
	const postedSecret = 'posted_hook_secret_canary_7733';
	const patchedSecret = 'patched_hook_secret_canary_6644';

	const writeManifest = (manifest) => {
		fs.writeFileSync(
			manifestPath,
			JSON.stringify(manifest, null, 2),
			'utf8'
		);
	};

	// 1. Seed manifest hook with config.secret (no hooks_state_file first).
	writeManifest({
		repositories: {
			'e2e-fixtures/seeded-repo': {
				id: 9901,
				name: 'seeded-repo',
				full_name: 'e2e-fixtures/seeded-repo',
				hooks: [
					{
						id: 5101,
						name: 'web',
						active: true,
						events: ['push'],
						config: {
							url: 'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
							content_type: 'json',
							insecure_ssl: '0',
							secret: seededSecret,
						},
					},
				],
			},
			'e2e-fixtures/disk-repo': {
				id: 9902,
				name: 'disk-repo',
				full_name: 'e2e-fixtures/disk-repo',
				hooks: [],
			},
		},
	});

	const port = await allocatePort();
	const baseUrl = `http://127.0.0.1:${port}`;
	const proc = await spawnProcessGroup(
		resolvePhpBin(),
		['-S', `127.0.0.1:${port}`, STUB_ROUTER_PATH],
		{
			cwd: root,
			env: {
				...process.env,
				RAN_E2E_STUB_MANIFEST: manifestPath,
				RAN_E2E_STUB_LOG: stubLogPath,
			},
			logFile: serverLogPath,
		}
	);

	try {
		await waitForStubReady(baseUrl);
		const authHeaders = { Authorization: 'Bearer synthetic-test-token' };

		// GET /hooks for manifest-seeded repo must strip config.secret.
		const seededListRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/seeded-repo/hooks`,
			{ headers: authHeaders }
		);
		assert.equal(seededListRes.status, 200);
		const seededListRaw = await seededListRes.text();
		assert.equal(seededListRaw.includes(seededSecret), false);
		const seededList = JSON.parse(seededListRaw);
		assert.equal(seededList.length, 1);
		assert.equal(seededList[0].id, 5101);
		assert.equal(
			Object.prototype.hasOwnProperty.call(
				seededList[0].config,
				'secret'
			),
			false
		);

		// GET /hooks/{id} for manifest-seeded repo must also strip config.secret.
		const seededItemRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/seeded-repo/hooks/5101`,
			{ headers: authHeaders }
		);
		assert.equal(seededItemRes.status, 200);
		const seededItemRaw = await seededItemRes.text();
		assert.equal(seededItemRaw.includes(seededSecret), false);
		const seededItem = JSON.parse(seededItemRaw);
		assert.equal(seededItem.id, 5101);
		assert.equal(
			Object.prototype.hasOwnProperty.call(seededItem.config, 'secret'),
			false
		);

		// 2. Now enable disk-backed hooks_state_file pre-populated with a raw config.secret.
		fs.writeFileSync(
			hooksStatePath,
			JSON.stringify({
				next_id: 5200,
				repos: {
					'e2e-fixtures/disk-repo': [
						{
							id: 5201,
							name: 'web',
							active: true,
							events: ['push'],
							config: {
								url: 'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
								content_type: 'json',
								insecure_ssl: '0',
								secret: diskSecret,
							},
						},
					],
				},
			}),
			'utf8'
		);
		writeManifest({
			hooks_state_file: hooksStatePath,
			repositories: {
				'e2e-fixtures/seeded-repo': {
					id: 9901,
					name: 'seeded-repo',
					full_name: 'e2e-fixtures/seeded-repo',
					hooks: [
						{
							id: 5101,
							name: 'web',
							active: true,
							events: ['push'],
							config: {
								url: 'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
								content_type: 'json',
								insecure_ssl: '0',
								secret: seededSecret,
							},
						},
					],
				},
				'e2e-fixtures/disk-repo': {
					id: 9902,
					name: 'disk-repo',
					full_name: 'e2e-fixtures/disk-repo',
					hooks: [],
				},
			},
		});

		const diskListRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/disk-repo/hooks`,
			{ headers: authHeaders }
		);
		assert.equal(diskListRes.status, 200);
		const diskListRaw = await diskListRes.text();
		assert.equal(diskListRaw.includes(diskSecret), false);
		const diskList = JSON.parse(diskListRaw);
		assert.equal(diskList.length, 1);
		assert.equal(diskList[0].id, 5201);
		assert.equal(
			Object.prototype.hasOwnProperty.call(diskList[0].config, 'secret'),
			false
		);

		const diskItemRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/disk-repo/hooks/5201`,
			{ headers: authHeaders }
		);
		assert.equal(diskItemRes.status, 200);
		const diskItemRaw = await diskItemRes.text();
		assert.equal(diskItemRaw.includes(diskSecret), false);
		assert.equal(
			Object.prototype.hasOwnProperty.call(
				JSON.parse(diskItemRaw).config,
				'secret'
			),
			false
		);

		// POST + PATCH with config.secret must never echo or store config.secret.
		const postRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/disk-repo/hooks`,
			{
				method: 'POST',
				headers: {
					...authHeaders,
					'Content-Type': 'application/json',
				},
				body: JSON.stringify({
					name: 'web',
					active: true,
					events: ['push'],
					config: {
						url: 'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
						content_type: 'json',
						secret: postedSecret,
					},
				}),
			}
		);
		assert.equal(postRes.status, 201);
		const postRaw = await postRes.text();
		assert.equal(postRaw.includes(postedSecret), false);
		const createdHook = JSON.parse(postRaw);
		assert.equal(
			Object.prototype.hasOwnProperty.call(createdHook.config, 'secret'),
			false
		);

		const patchRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/disk-repo/hooks/${createdHook.id}`,
			{
				method: 'PATCH',
				headers: {
					...authHeaders,
					'Content-Type': 'application/json',
				},
				body: JSON.stringify({
					config: {
						url: 'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
						secret: patchedSecret,
					},
				}),
			}
		);
		assert.equal(patchRes.status, 200);
		const patchRaw = await patchRes.text();
		assert.equal(patchRaw.includes(patchedSecret), false);

		// Verify disk state file and stub log contain ZERO secrets.
		const persistedDiskState = fs.readFileSync(hooksStatePath, 'utf8');
		const stubLogRaw = fs.readFileSync(stubLogPath, 'utf8');
		for (const secret of [
			seededSecret,
			diskSecret,
			postedSecret,
			patchedSecret,
		]) {
			assert.equal(persistedDiskState.includes(secret), false);
			assert.equal(stubLogRaw.includes(secret), false);
		}
		assert.equal(persistedDiskState.includes('"secret"'), false);
	} finally {
		await killProcessGroup(proc.pid, port);
		fs.rmSync(root, { recursive: true, force: true });
	}
});

test('provider-stub-router resolves /contents/{path} directories by both branch name and commit SHA', async () => {
	const root = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-stub-contents-')
	);
	const manifestPath = path.join(root, 'manifest.json');
	const stubLogPath = path.join(root, 'stub.jsonl');
	const serverLogPath = path.join(root, 'stub-server.log');
	fs.writeFileSync(stubLogPath, '', 'utf8');

	const developSha = '2a4b6c8d0e'.repeat(4);
	assert.notEqual(developSha.toUpperCase(), developSha);
	fs.writeFileSync(
		manifestPath,
		JSON.stringify({
			repositories: {
				'e2e-fixtures/subdir-repo': {
					id: 9903,
					name: 'subdir-repo',
					full_name: 'e2e-fixtures/subdir-repo',
					default_branch: 'main',
					branches: {
						main: {
							sha: '1'.repeat(40),
							directories: [],
						},
						develop: {
							sha: developSha,
							directories: ['packages/plugin'],
						},
					},
				},
			},
		}),
		'utf8'
	);

	const port = await allocatePort();
	const baseUrl = `http://127.0.0.1:${port}`;
	const proc = await spawnProcessGroup(
		resolvePhpBin(),
		['-S', `127.0.0.1:${port}`, STUB_ROUTER_PATH],
		{
			cwd: root,
			env: {
				...process.env,
				RAN_E2E_STUB_MANIFEST: manifestPath,
				RAN_E2E_STUB_LOG: stubLogPath,
			},
			logFile: serverLogPath,
		}
	);

	try {
		await waitForStubReady(baseUrl);

		const byBranchRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/subdir-repo/contents/packages/plugin?ref=develop`
		);
		assert.equal(byBranchRes.status, 200);
		const byBranchBody = await byBranchRes.json();
		assert.equal(Array.isArray(byBranchBody), true);
		assert.equal(byBranchBody[0].path, 'packages/plugin');

		const byShaRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/subdir-repo/contents/packages/plugin?ref=${developSha.toUpperCase()}`
		);
		assert.equal(byShaRes.status, 200);
		const byShaBody = await byShaRes.json();
		assert.equal(Array.isArray(byShaBody), true);
		assert.equal(byShaBody[0].type, 'dir');

		const missingRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/subdir-repo/contents/packages/missing?ref=${developSha}`
		);
		assert.equal(missingRes.status, 404);

		const commitByShaRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/subdir-repo/commits/${developSha.toUpperCase()}`
		);
		assert.equal(commitByShaRes.status, 200);
		assert.equal(await commitByShaRes.text(), developSha);
	} finally {
		await killProcessGroup(proc.pid, port);
		fs.rmSync(root, { recursive: true, force: true });
	}
});

test('provider-stub-router honors method-scoped hooks_errors and bounded delay_ms without leaking secrets', async () => {
	const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ran-e2e-stub-errors-'));
	const manifestPath = path.join(root, 'manifest.json');
	const stubLogPath = path.join(root, 'stub.jsonl');
	const serverLogPath = path.join(root, 'stub-server.log');
	fs.writeFileSync(stubLogPath, '', 'utf8');

	const canarySecret = 'hooks_error_secret_canary_5511';
	fs.writeFileSync(
		manifestPath,
		JSON.stringify({
			repositories: {
				'e2e-fixtures/err-repo': {
					id: 9904,
					name: 'err-repo',
					full_name: 'e2e-fixtures/err-repo',
					delay_ms: 40,
					hooks_errors: {
						POST: {
							status: 403,
							message:
								'Resource not accessible by personal access token',
						},
						PATCH: {
							status: 502,
							message: 'Bad Gateway',
						},
					},
				},
			},
		}),
		'utf8'
	);

	const port = await allocatePort();
	const baseUrl = `http://127.0.0.1:${port}`;
	const proc = await spawnProcessGroup(
		resolvePhpBin(),
		['-S', `127.0.0.1:${port}`, STUB_ROUTER_PATH],
		{
			cwd: root,
			env: {
				...process.env,
				RAN_E2E_STUB_MANIFEST: manifestPath,
				RAN_E2E_STUB_LOG: stubLogPath,
			},
			logFile: serverLogPath,
		}
	);

	try {
		await waitForStubReady(baseUrl);
		const authHeaders = {
			Authorization: 'Bearer synthetic-test-token',
			'Content-Type': 'application/json',
		};

		const startedAt = Date.now();
		const repoRes = await fetch(`${baseUrl}/repos/e2e-fixtures/err-repo`, {
			headers: authHeaders,
		});
		const elapsedMs = Date.now() - startedAt;
		assert.equal(repoRes.status, 200);
		assert.ok(
			elapsedMs >= 30,
			`Expected delay_ms >= 30ms, got ${elapsedMs}`
		);

		const postRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/err-repo/hooks`,
			{
				method: 'POST',
				headers: authHeaders,
				body: JSON.stringify({
					config: {
						url: 'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
						secret: canarySecret,
					},
				}),
			}
		);
		assert.equal(postRes.status, 403);
		const postRaw = await postRes.text();
		assert.equal(postRaw.includes(canarySecret), false);
		assert.match(postRaw, /Resource not accessible/);

		const patchRes = await fetch(
			`${baseUrl}/repos/e2e-fixtures/err-repo/hooks/5001`,
			{
				method: 'PATCH',
				headers: authHeaders,
				body: JSON.stringify({
					config: {
						url: 'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
						secret: canarySecret,
					},
				}),
			}
		);
		assert.equal(patchRes.status, 502);
		const patchRaw = await patchRes.text();
		assert.equal(patchRaw.includes(canarySecret), false);

		const stubLogRaw = fs.readFileSync(stubLogPath, 'utf8');
		assert.equal(stubLogRaw.includes(canarySecret), false);
	} finally {
		await killProcessGroup(proc.pid, port);
		fs.rmSync(root, { recursive: true, force: true });
	}
});

test('e2e-http-intercept strictly validates ran_e2e_webhook_public_origin as https://<host>[:<port>] only', () => {
	const root = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-origin-validate-')
	);
	try {
		const heartbeatPath = path.join(root, 'heartbeat.txt');
		const harnessScript = `
			define( 'ABSPATH', ${JSON.stringify(`${root}/`)} );
			define( 'RAN_E2E_HEARTBEAT_FILE', ${JSON.stringify(heartbeatPath)} );
			$GLOBALS['e2e_filters'] = array();
			$GLOBALS['e2e_options'] = array( 'siteurl' => 'http://127.0.0.1:41234' );
			function get_option( $name, $default = false ) {
				return array_key_exists( $name, $GLOBALS['e2e_options'] ) ? $GLOBALS['e2e_options'][ $name ] : $default;
			}
			function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
				$GLOBALS['e2e_filters'][ $tag ][] = $callback;
			}
			function wp_parse_url( $url, $component = -1 ) {
				return parse_url( $url, $component );
			}
			function wp_json_encode( $data ) {
				return json_encode( $data );
			}
			require ${JSON.stringify(INTERCEPT_MU_PATH)};
			$rest_url_filters = $GLOBALS['e2e_filters']['rest_url'] ?? array();
			if ( 1 !== count( $rest_url_filters ) ) {
				throw new RuntimeException( 'Expected rest_url filter to register.' );
			}
			$filter = $rest_url_filters[0];
			$cases  = json_decode( file_get_contents( 'php://stdin' ), true );
			$out    = array();
			foreach ( $cases as $case ) {
				$GLOBALS['e2e_options']['ran_e2e_webhook_public_origin'] = $case['origin'];
				$out[] = $filter( $case['fallback'], $case['path'] );
			}
			echo json_encode( $out );
		`;

		const fallback =
			'http://127.0.0.1:41234/wp-json/ran-booster/v1/webhooks/gh';
		const cases = [
			// Valid strict HTTPS origins.
			{
				origin: 'https://booster-e2e.example.com',
				path: 'ran-booster/v1/webhooks/gh',
				fallback,
				expected:
					'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
			},
			{
				origin: 'https://booster-e2e.example.com/',
				path: '/ran-booster/v1/webhooks/gh',
				fallback,
				expected:
					'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh',
			},
			{
				origin: 'https://booster-e2e.example.com:8443',
				path: 'ran-booster/v1/webhooks/gh',
				fallback,
				expected:
					'https://booster-e2e.example.com:8443/wp-json/ran-booster/v1/webhooks/gh',
			},
			{
				origin: 'https://booster-e2e.example.com:8443/',
				path: 'ran-booster/v1/webhooks/gh',
				fallback,
				expected:
					'https://booster-e2e.example.com:8443/wp-json/ran-booster/v1/webhooks/gh',
			},
			{
				origin: `https://${'a'.repeat(63)}.${'b'.repeat(63)}.${'c'.repeat(63)}.${'d'.repeat(61)}`,
				path: 'ran-booster/v1/webhooks/gh',
				fallback,
				expected: `https://${'a'.repeat(63)}.${'b'.repeat(63)}.${'c'.repeat(63)}.${'d'.repeat(61)}/wp-json/ran-booster/v1/webhooks/gh`,
			},
			// Non-webhook path must remain untouched.
			{
				origin: 'https://booster-e2e.example.com',
				path: 'wp/v2/posts',
				fallback: 'http://127.0.0.1:41234/wp-json/wp/v2/posts',
				expected: 'http://127.0.0.1:41234/wp-json/wp/v2/posts',
			},
			// Rejected origins: userinfo, paths, double slash, query, fragment, http, whitespace, NBSP, brackets, multiple colons, invalid labels/lengths/ports, backslash.
			...[
				'http://booster-e2e.example.com',
				'HTTPS://booster-e2e.example.com',
				'https://user:pass@booster-e2e.example.com',
				'https://user@booster-e2e.example.com',
				'https://@booster-e2e.example.com',
				'https://booster-e2e.example.com/subpath',
				'https://booster-e2e.example.com//',
				'https://booster-e2e.example.com?foo=bar',
				'https://booster-e2e.example.com?',
				'https://booster-e2e.example.com#frag',
				'https://booster-e2e.example.com#',
				'https://booster-e2e.example.com/sub?a=1#b',
				'https://booster-e2e.example.com\\evil',
				'https://booster-e2e.example.com ',
				'https://[invalid]',
				'https://host:abc:444',
				'https://booster-e2e\u00A0.example.com',
				'https://booster-e2e.example.com\u00A0',
				'https://booster-e2e.example.com:0',
				'https://booster-e2e.example.com:08443',
				'https://booster-e2e.example.com:65536',
				'https://-bad.example.com',
				'https://bad-.example.com',
				`https://${'a'.repeat(64)}.example.com`,
				`https://${'a'.repeat(63)}.${'b'.repeat(63)}.${'c'.repeat(63)}.${'d'.repeat(62)}`,
			].map((origin) => ({
				origin,
				path: 'ran-booster/v1/webhooks/gh',
				fallback,
				expected: fallback,
			})),
		];

		const stdout = execFileSync(resolvePhpBin(), ['-r', harnessScript], {
			encoding: 'utf8',
			input: JSON.stringify(cases),
		});
		const actuals = JSON.parse(stdout);
		cases.forEach((testCase, idx) => {
			assert.equal(
				actuals[idx],
				testCase.expected,
				`Origin ${JSON.stringify(testCase.origin)} on path ${JSON.stringify(testCase.path)} returned unexpected URL`
			);
		});
	} finally {
		fs.rmSync(root, { recursive: true, force: true });
	}
});

test('journey-fixtures enforces scratch/fixture containment, symlink refusal, manifest round-trip, and secret guards', () => {
	const root = fs.realpathSync(
		fs.mkdtempSync(path.join(os.tmpdir(), 'ran-e2e-jf-'))
	);
	try {
		const scratchDir = path.join(root, 'scratch');
		const fixturesDir = path.join(scratchDir, 'fixtures');
		const outsideFile = path.join(root, 'outside.txt');
		fs.mkdirSync(fixturesDir, { recursive: true });
		fs.writeFileSync(outsideFile, 'outside', 'utf8');

		const runtime = {
			scratchDir,
			fixturesDir,
			stubManifestPath: path.join(scratchDir, 'manifest.json'),
		};

		// Containment & symlink refusal.
		const safeScratch = assertOwnedScratchFilePath(
			runtime,
			path.join(scratchDir, 'ok.json'),
			'test scratch'
		);
		assert.equal(safeScratch, path.join(scratchDir, 'ok.json'));
		assert.throws(
			() =>
				assertOwnedScratchFilePath(
					runtime,
					outsideFile,
					'escape scratch'
				),
			/escaped verified scratchDir/
		);

		const symlinkTarget = path.join(fixturesDir, 'link.zip');
		fs.symlinkSync(outsideFile, symlinkTarget);
		assert.throws(
			() => assertOwnedFixtureFilePath(runtime, symlinkTarget),
			/symlink detected/
		);
		// Intermediate symlinked subdirectories inside scratchDir and fixturesDir must also be refused.
		const outsideDir = path.join(root, 'outside-dir');
		fs.mkdirSync(outsideDir, { recursive: true });
		const symlinkedScratchSubdir = path.join(scratchDir, 'sub-link');
		fs.symlinkSync(outsideDir, symlinkedScratchSubdir);
		assert.throws(
			() =>
				assertOwnedScratchFilePath(
					runtime,
					path.join(symlinkedScratchSubdir, 'nested.json'),
					'nested scratch'
				),
			/symlink detected/
		);
		const symlinkedFixturesSubdir = path.join(fixturesDir, 'sub-link');
		fs.symlinkSync(outsideDir, symlinkedFixturesSubdir);
		assert.throws(
			() =>
				assertOwnedFixtureFilePath(
					runtime,
					path.join(symlinkedFixturesSubdir, 'nested.zip'),
					'nested fixture'
				),
			/symlink detected/
		);
		// Symlinked scratchDir root itself must be refused.
		const symlinkedScratchRoot = path.join(root, 'scratch-link');
		fs.symlinkSync(scratchDir, symlinkedScratchRoot);
		assert.throws(
			() =>
				assertOwnedScratchFilePath(
					{ ...runtime, scratchDir: symlinkedScratchRoot },
					path.join(symlinkedScratchRoot, 'ok.json'),
					'symlinked scratch root'
				),
			/missing, symlinked, or not a directory/
		);
		assert.throws(
			() =>
				assertOwnedFixtureFilePath(
					runtime,
					path.join(scratchDir, 'not-in-fixtures.zip')
				),
			/escaped verified fixturesDir/
		);

		// Manifest snapshot/restore round-trip (absent -> present -> restored absent -> restored present).
		const absentSnap = snapshotStubManifest(runtime);
		assert.deepEqual(absentSnap, { exists: false, raw: null });
		fs.writeFileSync(runtime.stubManifestPath, '{"a":1}', 'utf8');
		const presentSnap = snapshotStubManifest(runtime);
		assert.equal(presentSnap.exists, true);
		assert.equal(presentSnap.raw, '{"a":1}');
		restoreStubManifest(runtime, absentSnap);
		assert.equal(fs.existsSync(runtime.stubManifestPath), false);
		restoreStubManifest(runtime, presentSnap);
		assert.equal(
			fs.readFileSync(runtime.stubManifestPath, 'utf8'),
			'{"a":1}'
		);

		// Release asset + repo descriptor + sha256File.
		const zipFile = path.join(fixturesDir, 'sample.zip');
		fs.writeFileSync(zipFile, 'PK-stub-bytes', 'utf8');
		const asset = buildReleaseAssetDescriptor({
			id: 42,
			repo: 'e2e-fixtures/sample',
			zipPath: zipFile,
		});
		assert.equal(asset.id, 42);
		assert.equal(asset.name, 'sample.zip');
		assert.equal(asset.digest, `sha256:${sha256File(zipFile)}`);
		const repo = buildStubRepository({
			id: '100',
			slug: 'sample',
			repo: 'e2e-fixtures/sample',
		});
		assert.equal(repo.id, 100);
		assert.equal(repo.html_url, 'https://github.com/e2e-fixtures/sample');

		// Empty/invalid forbiddenTokens rejected before invoking PHP.
		assert.throws(
			() => inspectEncryptedStorePosture(scratchDir, []),
			TypeError
		);
		assert.throws(
			() => inspectEncryptedStorePosture(scratchDir, ['']),
			TypeError
		);
	} finally {
		fs.rmSync(root, { recursive: true, force: true });
	}
});

test('e2e-seed-helpers.php enforces slug/protected-slug/symlink tree guards, ZIP creation, and activity rule predicates', () => {
	const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ran-e2e-php-seed-'));
	try {
		const pluginRoot = path.join(root, 'plugins');
		fs.mkdirSync(pluginRoot, { recursive: true });
		const symlinkZip = path.join(root, 'symlink.zip');
		const outside = path.join(root, 'outside.txt');
		fs.writeFileSync(outside, 'x', 'utf8');
		fs.symlinkSync(outside, symlinkZip);

		const script = `
			require_once ${JSON.stringify(SEED_HELPERS_PHP_PATH)};
			function wp_delete_file( string $file ): void { @unlink( $file ); }
			$root = realpath( ${JSON.stringify(pluginRoot)} );
			$results = array();

			// 1. Disallowed slug rejected.
			try {
				RAN\\Tests\\E2E\\Support\\assert_fixture_tree_safe( $root, 'not-e2e', '/\\Ae2e-j01-[a-z0-9-]+\\z/' );
				$results['disallowedSlug'] = 'allowed';
			} catch ( RuntimeException $e ) {
				$results['disallowedSlug'] = $e->getMessage();
			}

			// 2. Protected slug (active theme) rejected.
			try {
				RAN\\Tests\\E2E\\Support\\assert_fixture_tree_safe( $root, 'e2e-j12-active', '/\\Ae2e-j12-[a-z0-9-]+\\z/', array( 'e2e-j12-active' ) );
				$results['protectedSlug'] = 'allowed';
			} catch ( RuntimeException $e ) {
				$results['protectedSlug'] = $e->getMessage();
			}

			// 3. Symlink inside fixture directory rejected.
			$bad_dir = $root . DIRECTORY_SEPARATOR . 'e2e-j01-symlinked';
			mkdir( $bad_dir, 0755, true );
			symlink( ${JSON.stringify(outside)}, $bad_dir . DIRECTORY_SEPARATOR . 'evil.php' );
			try {
				RAN\\Tests\\E2E\\Support\\assert_fixture_tree_safe( $root, 'e2e-j01-symlinked', '/\\Ae2e-j01-[a-z0-9-]+\\z/' );
				$results['symlinkTree'] = 'allowed';
			} catch ( RuntimeException $e ) {
				$results['symlinkTree'] = $e->getMessage();
			}

			// 4. Symlinked ZIP target rejected; regular ZIP created cleanly.
			try {
				RAN\\Tests\\E2E\\Support\\write_zip_files( ${JSON.stringify(symlinkZip)}, array( 'a.php' => 'x' ) );
				$results['symlinkZip'] = 'allowed';
			} catch ( RuntimeException $e ) {
				$results['symlinkZip'] = $e->getMessage();
			}
			$ok_zip = ${JSON.stringify(path.join(root, 'ok.zip'))};
			RAN\\Tests\\E2E\\Support\\write_zip_files( $ok_zip, array( 'demo/demo.php' => RAN\\Tests\\E2E\\Support\\build_plugin_php( array( 'name' => 'Demo', 'version' => '2.0.0', 'repo' => 'e2e-fixtures/demo' ) ) ) );
			$results['zipExists'] = is_file( $ok_zip );

			// 5. Unscoped Activity cleanup rule rejected; scoped rule builds expected WHERE clause.
			try {
				RAN\\Tests\\E2E\\Support\\build_activity_rule_where( 10, array() );
				$results['unscopedRule'] = 'allowed';
			} catch ( RuntimeException $e ) {
				$results['unscopedRule'] = $e->getMessage();
			}
			$where = RAN\\Tests\\E2E\\Support\\build_activity_rule_where( 10, array( 'provider' => 'gh', 'operations' => array( 'update' ), 'subjects' => array( 'a/a.php' ) ) );
			$results['scopedWhere'] = $where;

			// 6. SensitiveParameter redacts secret payloads from stack traces even when zend.exception_ignore_args=0.
			$canary = 'canary_secret_must_never_appear_in_trace_9988';
			try {
				RAN\\Tests\\E2E\\Support\\execute_seed_action(
					'verify_stored_secret',
					array( 'kind' => 'credential', 'profileId' => '', 'expectedSecret' => $canary )
				);
				$results['traceRedacted'] = false;
			} catch ( RuntimeException $e ) {
				$results['traceRedacted'] = ! str_contains( $e->getTraceAsString(), $canary );
			}

			echo json_encode( $results );
		`;
		const stdout = execFileSync(
			resolvePhpBin(),
			['-d', 'zend.exception_ignore_args=0', '-r', script],
			{ encoding: 'utf8' }
		);
		const res = JSON.parse(stdout);
		assert.match(res.disallowedSlug, /disallowed slug/);
		assert.match(res.protectedSlug, /protected slug/);
		assert.match(res.symlinkTree, /containing a symlink/);
		assert.match(res.symlinkZip, /symlinked fixture ZIP/);
		assert.equal(res.zipExists, true);
		assert.match(res.unscopedRule, /unscoped Activity cleanup rule/);
		assert.equal(
			res.scopedWhere.sql,
			'id > %d AND provider = %s AND operation IN (%s) AND subject_identity IN (%s)'
		);
		assert.deepEqual(res.scopedWhere.args, [10, 'gh', 'update', 'a/a.php']);
		assert.equal(res.traceRedacted, true);
	} finally {
		fs.rmSync(root, { recursive: true, force: true });
	}
});
