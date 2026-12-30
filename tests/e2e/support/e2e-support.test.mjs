/**
 * Focused tests for E2E loopback support scripts:
 * - provider-stub-router.php webhook secret sanitization across manifest-seeded
 *   hooks, disk-loaded hooks state, GET list/item responses, POST/PATCH, and
 *   sanitized request logs.
 * - provider-stub-router.php cross-host `302` archive redirects (`api.github.com`
 *   -> `release-assets.githubusercontent.com` and `codeload.github.com`) and
 *   fail-closed `403` refusal when credential headers reach download hosts.
 * - e2e-http-intercept.php provider host forwarding (`X-RAN-E2E-Target-Host`,
 *   `redirection = 0`, auth-header boolean logging) and strict HTTPS origin
 *   validation on `ran_e2e_webhook_public_origin`.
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
const WEBHOOK_URL =
	'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh';
const AUTH_HEADERS = { Authorization: 'Bearer synthetic-test-token' };

const makeHook = (id, secret) => ({
	id,
	name: 'web',
	active: true,
	events: ['push'],
	config: {
		url: WEBHOOK_URL,
		content_type: 'json',
		insecure_ssl: '0',
		secret,
	},
});

async function waitForStubReady(baseUrl, timeoutMs = 10_000) {
	const deadline = Date.now() + timeoutMs;
	for (;;) {
		try {
			if ((await fetch(`${baseUrl}/__e2e/ready`)).ok) {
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

async function withStubServer(prefix, initialManifest, fn) {
	const root = fs.mkdtempSync(path.join(os.tmpdir(), prefix));
	const manifestPath = path.join(root, 'manifest.json');
	const stubLogPath = path.join(root, 'stub.jsonl');
	const writeManifest = (m) =>
		fs.writeFileSync(manifestPath, JSON.stringify(m, null, 2), 'utf8');
	fs.writeFileSync(stubLogPath, '', 'utf8');
	writeManifest(initialManifest);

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
			logFile: path.join(root, 'stub-server.log'),
		}
	);
	try {
		await waitForStubReady(baseUrl);
		return await fn({ root, baseUrl, stubLogPath, writeManifest });
	} finally {
		await killProcessGroup(proc.pid, port);
		fs.rmSync(root, { recursive: true, force: true });
	}
}

test('provider-stub-router strips config.secret from manifest-seeded hooks, disk-loaded hooks, GET list/item responses, POST/PATCH, and logs', async () => {
	const seededSecret = 'seeded_manifest_secret_canary_9911';
	const diskSecret = 'disk_loaded_secret_canary_8822';
	const postedSecret = 'posted_hook_secret_canary_7733';
	const patchedSecret = 'patched_hook_secret_canary_6644';
	const repositories = {
		'e2e-fixtures/seeded-repo': {
			id: 9901,
			name: 'seeded-repo',
			full_name: 'e2e-fixtures/seeded-repo',
			hooks: [makeHook(5101, seededSecret)],
		},
		'e2e-fixtures/disk-repo': {
			id: 9902,
			name: 'disk-repo',
			full_name: 'e2e-fixtures/disk-repo',
			hooks: [],
		},
	};

	await withStubServer(
		'ran-e2e-stub-sanitize-',
		{ repositories },
		async ({ root, baseUrl, stubLogPath, writeManifest }) => {
			const assertSanitized = async (
				url,
				secret,
				expectedStatus = 200,
				init = { headers: AUTH_HEADERS }
			) => {
				const res = await fetch(`${baseUrl}${url}`, init);
				assert.equal(res.status, expectedStatus);
				const raw = await res.text();
				assert.equal(raw.includes(secret), false);
				return JSON.parse(raw);
			};
			const assertNoConfigSecret = (hook) =>
				assert.equal(
					Object.prototype.hasOwnProperty.call(hook.config, 'secret'),
					false
				);

			const assertHookEndpoints = async (repo, id, secret) => {
				const list = await assertSanitized(
					`/repos/e2e-fixtures/${repo}/hooks`,
					secret
				);
				assert.equal(list.length, 1);
				assert.equal(list[0].id, id);
				assertNoConfigSecret(list[0]);
				const item = await assertSanitized(
					`/repos/e2e-fixtures/${repo}/hooks/${id}`,
					secret
				);
				assert.equal(item.id, id);
				assertNoConfigSecret(item);
			};

			// 1. Manifest-seeded repo GET list & GET item strip config.secret.
			await assertHookEndpoints('seeded-repo', 5101, seededSecret);

			// 2. Disk-backed hooks_state_file pre-populated with raw config.secret.
			const hooksStatePath = path.join(root, 'hooks-state.json');
			fs.writeFileSync(
				hooksStatePath,
				JSON.stringify({
					next_id: 5200,
					repos: {
						'e2e-fixtures/disk-repo': [makeHook(5201, diskSecret)],
					},
				}),
				'utf8'
			);
			writeManifest({ hooks_state_file: hooksStatePath, repositories });
			await assertHookEndpoints('disk-repo', 5201, diskSecret);

			// 3. POST + PATCH with config.secret never echo or persist config.secret.
			const jsonHeaders = {
				...AUTH_HEADERS,
				'Content-Type': 'application/json',
			};
			const created = await assertSanitized(
				'/repos/e2e-fixtures/disk-repo/hooks',
				postedSecret,
				201,
				{
					method: 'POST',
					headers: jsonHeaders,
					body: JSON.stringify({
						name: 'web',
						active: true,
						events: ['push'],
						config: {
							url: WEBHOOK_URL,
							content_type: 'json',
							secret: postedSecret,
						},
					}),
				}
			);
			assertNoConfigSecret(created);

			await assertSanitized(
				`/repos/e2e-fixtures/disk-repo/hooks/${created.id}`,
				patchedSecret,
				200,
				{
					method: 'PATCH',
					headers: jsonHeaders,
					body: JSON.stringify({
						config: { url: WEBHOOK_URL, secret: patchedSecret },
					}),
				}
			);

			// 4. Disk state file and stub log contain zero secrets.
			const diskState = fs.readFileSync(hooksStatePath, 'utf8');
			const stubLog = fs.readFileSync(stubLogPath, 'utf8');
			for (const secret of [
				seededSecret,
				diskSecret,
				postedSecret,
				patchedSecret,
			]) {
				assert.equal(diskState.includes(secret), false);
				assert.equal(stubLog.includes(secret), false);
			}
			assert.equal(diskState.includes('"secret"'), false);
		}
	);
});

test('provider-stub-router resolves /contents/{path} directories by both branch name and commit SHA', async () => {
	const developSha = '2a4b6c8d0e'.repeat(4);
	assert.notEqual(developSha.toUpperCase(), developSha);
	await withStubServer(
		'ran-e2e-stub-contents-',
		{
			repositories: {
				'e2e-fixtures/subdir-repo': {
					id: 9903,
					name: 'subdir-repo',
					full_name: 'e2e-fixtures/subdir-repo',
					default_branch: 'main',
					branches: {
						main: { sha: '1'.repeat(40), directories: [] },
						develop: {
							sha: developSha,
							directories: ['packages/plugin'],
						},
					},
				},
			},
		},
		async ({ baseUrl }) => {
			const byBranch = await fetch(
				`${baseUrl}/repos/e2e-fixtures/subdir-repo/contents/packages/plugin?ref=develop`
			);
			assert.equal(byBranch.status, 200);
			const byBranchBody = await byBranch.json();
			assert.equal(Array.isArray(byBranchBody), true);
			assert.equal(byBranchBody[0].path, 'packages/plugin');

			const bySha = await fetch(
				`${baseUrl}/repos/e2e-fixtures/subdir-repo/contents/packages/plugin?ref=${developSha.toUpperCase()}`
			);
			assert.equal(bySha.status, 200);
			const byShaBody = await bySha.json();
			assert.equal(Array.isArray(byShaBody), true);
			assert.equal(byShaBody[0].type, 'dir');

			assert.equal(
				(
					await fetch(
						`${baseUrl}/repos/e2e-fixtures/subdir-repo/contents/packages/missing?ref=${developSha}`
					)
				).status,
				404
			);
			const commitRes = await fetch(
				`${baseUrl}/repos/e2e-fixtures/subdir-repo/commits/${developSha.toUpperCase()}`
			);
			assert.equal(commitRes.status, 200);
			assert.equal(await commitRes.text(), developSha);
		}
	);
});

test('provider-stub-router honors method-scoped hooks_errors and bounded delay_ms without leaking secrets', async () => {
	const canary = 'hooks_error_secret_canary_5511';
	await withStubServer(
		'ran-e2e-stub-errors-',
		{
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
						PATCH: { status: 502, message: 'Bad Gateway' },
					},
				},
			},
		},
		async ({ baseUrl, stubLogPath }) => {
			const headers = {
				...AUTH_HEADERS,
				'Content-Type': 'application/json',
			};
			const startedAt = Date.now();
			assert.equal(
				(
					await fetch(`${baseUrl}/repos/e2e-fixtures/err-repo`, {
						headers,
					})
				).status,
				200
			);
			const elapsedMs = Date.now() - startedAt;
			assert.ok(
				elapsedMs >= 30,
				`Expected delay_ms >= 30ms, got ${elapsedMs}`
			);

			const body = JSON.stringify({
				config: { url: WEBHOOK_URL, secret: canary },
			});
			const postRes = await fetch(
				`${baseUrl}/repos/e2e-fixtures/err-repo/hooks`,
				{ method: 'POST', headers, body }
			);
			assert.equal(postRes.status, 403);
			const postRaw = await postRes.text();
			assert.equal(postRaw.includes(canary), false);
			assert.match(postRaw, /Resource not accessible/);

			const patchRes = await fetch(
				`${baseUrl}/repos/e2e-fixtures/err-repo/hooks/5001`,
				{ method: 'PATCH', headers, body }
			);
			assert.equal(patchRes.status, 502);
			assert.equal((await patchRes.text()).includes(canary), false);
			assert.equal(
				fs.readFileSync(stubLogPath, 'utf8').includes(canary),
				false
			);
		}
	);
});

test('provider-stub-router emits cross-host 302 archive redirects and rejects forwarded auth headers on download hosts', async () => {
	const token = 'redirect_auth_token_canary_4477';
	const sha = 'a1b2c3d4e5'.repeat(4);
	const relHost = 'release-assets.githubusercontent.com';
	const zipHost = 'codeload.github.com';
	const hdr = 'X-RAN-E2E-Target-Host';

	await withStubServer(
		'ran-e2e-stub-redirects-',
		{ repositories: {} },
		async ({ root, baseUrl, stubLogPath, writeManifest }) => {
			const relZip = path.join(root, 'rel.zip');
			const zipZip = path.join(root, 'zip.zip');
			fs.writeFileSync(relZip, 'PK-release-bytes', 'utf8');
			fs.writeFileSync(zipZip, 'PK-branch-bytes', 'utf8');
			const missing = path.join(root, 'miss.zip');
			const repo = buildStubRepository({
				id: 9905,
				slug: 'r',
				repo: 'e2e-fixtures/r',
				branches: {
					main: { sha, zip_path: zipZip },
					'no-zip': { sha: 'b'.repeat(40) },
					gone: { sha: 'c'.repeat(40), zip_path: missing },
				},
				releases: [
					{
						id: 701,
						tag_name: 'v2.0.0',
						assets: [
							{ id: 801, name: 'a.zip', file_path: relZip },
							{ id: 802, name: 'b.zip', file_path: missing },
						],
					},
				],
			});
			writeManifest({ repositories: { 'e2e-fixtures/r': repo } });

			const get = (p, headers = {}, redirect = 'follow') =>
				fetch(`${baseUrl}${p}`, { headers, redirect });
			const upSha = sha.toUpperCase();
			const relLoc = `https://${relHost}/github-production-release-asset/e2e-fixtures/r/801`;
			const zipLoc = `https://${zipHost}/e2e-fixtures/r/legacy.zip/${upSha}`;
			const relAuth = [
				['Authorization', `Bearer ${token}`],
				['Proxy-Authorization', `Basic ${token}`],
				['Private-Token', token],
			];
			const cases = [
				[
					'/repos/e2e-fixtures/r/releases/assets/801',
					relLoc,
					relHost,
					'PK-release-bytes',
					relAuth,
				],
				[
					`/repos/e2e-fixtures/r/zipball/${upSha}`,
					zipLoc,
					zipHost,
					'PK-branch-bytes',
					relAuth.slice(0, 1),
				],
			];

			for (const [p1, loc, dlHost, bytes, authCases] of cases) {
				const h1 = await get(
					p1,
					{
						Authorization: `Bearer ${token}`,
						[hdr]: 'api.github.com',
					},
					'manual'
				);
				assert.equal(h1.status, 302);
				assert.equal(await h1.text(), '');
				assert.equal(h1.headers.get('location'), loc);
				const dlPath = new URL(loc).pathname;
				const h2 = await get(dlPath, { [hdr]: dlHost });
				assert.equal(h2.status, 200);
				assert.equal(await h2.text(), bytes);
				for (const [k, v] of authCases) {
					const leaked = await get(dlPath, { [k]: v, [hdr]: dlHost });
					assert.equal(leaked.status, 403);
					assert.equal((await leaked.text()).includes(token), false);
				}
				assert.equal(
					(await get(dlPath, { [hdr]: 'api.github.com' })).status,
					400
				);
			}

			for (const p of [
				'/releases/assets/999',
				'/releases/assets/802',
				'/zipball/no-zip',
				'/zipball/gone',
			]) {
				assert.equal(
					(await get(`/repos/e2e-fixtures/r${p}`, {}, 'manual'))
						.status,
					404
				);
			}

			const rawLog = fs.readFileSync(stubLogPath, 'utf8');
			assert.equal(rawLog.includes(token), false);
			const logged = new Set(
				rawLog
					.trim()
					.split('\n')
					.map((l) => {
						const e = JSON.parse(l);
						return `${e.endpoint}|${e.host}|${e.status}|${e.has_auth_header}`;
					})
			);
			for (const expected of [
				'release_asset|api.github.com|302|true',
				`release_asset_download|${relHost}|200|false`,
				`release_asset_download_auth_leaked|${relHost}|403|true`,
				'zipball|api.github.com|302|true',
				`zipball_download|${zipHost}|200|false`,
				`zipball_download_auth_leaked|${zipHost}|403|true`,
			]) {
				assert.equal(
					logged.has(expected),
					true,
					`Missing: ${expected}`
				);
			}
		}
	);
});

test('e2e-http-intercept forwards release-assets and codeload hosts with X-RAN-E2E-Target-Host, redirection=0, and sanitized auth flags', () => {
	const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ran-e2e-ic-hosts-'));
	try {
		const logPath = path.join(root, 'intercept.jsonl');
		const token = 'intercept_secret_canary_3399';
		const script = `
			define( 'ABSPATH', ${JSON.stringify(`${root}/`)} );
			define( 'RAN_E2E_STUB_URL', 'http://127.0.0.1:45555' );
			define( 'RAN_E2E_INTERCEPT_LOG', ${JSON.stringify(logPath)} );
			define( 'RAN_E2E_HEARTBEAT_FILE', ${JSON.stringify(path.join(root, 'hb.txt'))} );
			class WP_Error { public function __construct( public string $code, public string $message ) {} }
			$GLOBALS['f'] = array(); $GLOBALS['fwd'] = array();
			function get_option( $n, $d = false ) { return 'siteurl' === $n ? 'http://127.0.0.1:41234' : $d; }
			function add_filter( $t, $cb, $p = 10, $a = 1 ) { $GLOBALS['f'][ $t ][] = $cb; }
			function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
			function wp_json_encode( $d ) { return json_encode( $d ); }
			function wp_remote_request( $u, $a ) { $GLOBALS['fwd'][] = array( $u, $a['redirection'] ?? null, $a['headers'] ?? array() ); return array( 'response' => array( 'code' => 200 ) ); }
			require ${JSON.stringify(INTERCEPT_MU_PATH)};
			$cb = $GLOBALS['f']['pre_http_request'][0];
			$cb( false, array( 'method' => 'GET', 'redirection' => 5, 'headers' => array( 'Authorization' => 'Bearer ' . ${JSON.stringify(token)}, 'x-ran-e2e-target-host' => 'spoofed.invalid' ) ), 'https://api.github.com/repos/o/r/releases/assets/1' );
			$cb( false, array( 'method' => 'GET', 'redirection' => 0, 'headers' => array() ), 'https://release-assets.githubusercontent.com/github-production-release-asset/o/r/1' );
			$cb( false, array( 'method' => 'GET', 'redirection' => 0, 'headers' => array( 'Private-Token' => ${JSON.stringify(token)} ) ), 'https://codeload.github.com/o/r/legacy.zip/main' );
			$b = $cb( false, array( 'method' => 'GET', 'headers' => array() ), 'https://unlisted.example.invalid/a.zip' );
			echo json_encode( array( 'fwd' => $GLOBALS['fwd'], 'blocked' => $b instanceof WP_Error ? $b->code : null ) );`;
		const res = JSON.parse(
			execFileSync(resolvePhpBin(), ['-r', script], { encoding: 'utf8' })
		);
		assert.equal(res.blocked, 'ran_e2e_outbound_blocked');
		assert.deepEqual(
			res.fwd.map(
				([u, r, h]) => `${u}|${r}|${h['X-RAN-E2E-Target-Host']}`
			),
			[
				'http://127.0.0.1:45555/repos/o/r/releases/assets/1|0|api.github.com',
				'http://127.0.0.1:45555/github-production-release-asset/o/r/1|0|release-assets.githubusercontent.com',
				'http://127.0.0.1:45555/o/r/legacy.zip/main|0|codeload.github.com',
			]
		);
		assert.equal('x-ran-e2e-target-host' in res.fwd[0][2], false);
		const rawLog = fs.readFileSync(logPath, 'utf8');
		assert.equal(rawLog.includes(token), false);
		const rows = rawLog
			.trim()
			.split('\n')
			.map((l) => JSON.parse(l))
			.map((e) => `${e.kind}|${e.host}|${e.has_auth_header}`);
		assert.deepEqual(rows, [
			'intercepted|api.github.com|true',
			'intercepted|release-assets.githubusercontent.com|false',
			'intercepted|codeload.github.com|true',
			'blocked_outbound|unlisted.example.invalid|false',
		]);
	} finally {
		fs.rmSync(root, { recursive: true, force: true });
	}
});

test('e2e-http-intercept strictly validates ran_e2e_webhook_public_origin as https://<host>[:<port>] only', () => {
	const root = fs.mkdtempSync(
		path.join(os.tmpdir(), 'ran-e2e-origin-validate-')
	);
	try {
		const script = `
			define( 'ABSPATH', ${JSON.stringify(`${root}/`)} );
			define( 'RAN_E2E_HEARTBEAT_FILE', ${JSON.stringify(path.join(root, 'heartbeat.txt'))} );
			$GLOBALS['e2e_filters'] = array();
			$GLOBALS['e2e_options'] = array( 'siteurl' => 'http://127.0.0.1:41234' );
			function get_option( $n, $d = false ) { return array_key_exists( $n, $GLOBALS['e2e_options'] ) ? $GLOBALS['e2e_options'][ $n ] : $d; }
			function add_filter( $tag, $cb, $p = 10, $a = 1 ) { $GLOBALS['e2e_filters'][ $tag ][] = $cb; }
			function wp_parse_url( $url, $c = -1 ) { return parse_url( $url, $c ); }
			function wp_json_encode( $d ) { return json_encode( $d ); }
			require ${JSON.stringify(INTERCEPT_MU_PATH)};
			$filters = $GLOBALS['e2e_filters']['rest_url'] ?? array();
			if ( 1 !== count( $filters ) ) { throw new RuntimeException( 'Expected rest_url filter to register.' ); }
			$out = array();
			foreach ( json_decode( file_get_contents( 'php://stdin' ), true ) as $c ) {
				$GLOBALS['e2e_options']['ran_e2e_webhook_public_origin'] = $c['origin'];
				$out[] = $filters[0]( $c['fallback'], $c['path'] );
			}
			echo json_encode( $out );`;

		const fallback =
			'http://127.0.0.1:41234/wp-json/ran-booster/v1/webhooks/gh';
		const whPath = 'ran-booster/v1/webhooks/gh';
		const maxHost = `https://${'a'.repeat(63)}.${'b'.repeat(63)}.${'c'.repeat(63)}.${'d'.repeat(61)}`;
		const cases = [
			['https://booster-e2e.example.com', whPath, fallback, WEBHOOK_URL],
			[
				'https://booster-e2e.example.com/',
				`/${whPath}`,
				fallback,
				WEBHOOK_URL,
			],
			[
				'https://booster-e2e.example.com:8443',
				whPath,
				fallback,
				'https://booster-e2e.example.com:8443/wp-json/ran-booster/v1/webhooks/gh',
			],
			[
				'https://booster-e2e.example.com:8443/',
				whPath,
				fallback,
				'https://booster-e2e.example.com:8443/wp-json/ran-booster/v1/webhooks/gh',
			],
			[maxHost, whPath, fallback, `${maxHost}/wp-json/${whPath}`],
			[
				'https://booster-e2e.example.com',
				'wp/v2/posts',
				'http://127.0.0.1:41234/wp-json/wp/v2/posts',
				'http://127.0.0.1:41234/wp-json/wp/v2/posts',
			],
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
			].map((origin) => [origin, whPath, fallback, fallback]),
		].map(([origin, restPath, fb, expected]) => ({
			origin,
			path: restPath,
			fallback: fb,
			expected,
		}));

		const actuals = JSON.parse(
			execFileSync(resolvePhpBin(), ['-r', script], {
				encoding: 'utf8',
				input: JSON.stringify(cases),
			})
		);
		cases.forEach((tc, i) =>
			assert.equal(
				actuals[i],
				tc.expected,
				`Origin ${JSON.stringify(tc.origin)} on path ${JSON.stringify(tc.path)} returned unexpected URL`
			)
		);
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
		const outsideDir = path.join(root, 'outside-dir');
		fs.mkdirSync(fixturesDir, { recursive: true });
		fs.mkdirSync(outsideDir, { recursive: true });
		fs.writeFileSync(outsideFile, 'outside', 'utf8');

		const runtime = {
			scratchDir,
			fixturesDir,
			stubManifestPath: path.join(scratchDir, 'manifest.json'),
		};
		assert.equal(
			assertOwnedScratchFilePath(
				runtime,
				path.join(scratchDir, 'ok.json'),
				'test scratch'
			),
			path.join(scratchDir, 'ok.json')
		);

		const symlinkTarget = path.join(fixturesDir, 'link.zip');
		const symlinkedScratchSub = path.join(scratchDir, 'sub-link');
		const symlinkedFixturesSub = path.join(fixturesDir, 'sub-link');
		const symlinkedScratchRoot = path.join(root, 'scratch-link');
		fs.symlinkSync(outsideFile, symlinkTarget);
		fs.symlinkSync(outsideDir, symlinkedScratchSub);
		fs.symlinkSync(outsideDir, symlinkedFixturesSub);
		fs.symlinkSync(scratchDir, symlinkedScratchRoot);

		for (const [fn, pattern] of [
			[
				() =>
					assertOwnedScratchFilePath(
						runtime,
						outsideFile,
						'escape scratch'
					),
				/escaped verified scratchDir/,
			],
			[
				() => assertOwnedFixtureFilePath(runtime, symlinkTarget),
				/symlink detected/,
			],
			[
				() =>
					assertOwnedScratchFilePath(
						runtime,
						path.join(symlinkedScratchSub, 'nested.json'),
						'nested scratch'
					),
				/symlink detected/,
			],
			[
				() =>
					assertOwnedFixtureFilePath(
						runtime,
						path.join(symlinkedFixturesSub, 'nested.zip'),
						'nested fixture'
					),
				/symlink detected/,
			],
			[
				() =>
					assertOwnedScratchFilePath(
						{ ...runtime, scratchDir: symlinkedScratchRoot },
						path.join(symlinkedScratchRoot, 'ok.json'),
						'symlinked scratch root'
					),
				/missing, symlinked, or not a directory/,
			],
			[
				() =>
					assertOwnedFixtureFilePath(
						runtime,
						path.join(scratchDir, 'not-in-fixtures.zip')
					),
				/escaped verified fixturesDir/,
			],
		]) {
			assert.throws(fn, pattern);
		}

		// Manifest snapshot/restore round-trip.
		const absentSnap = snapshotStubManifest(runtime);
		assert.deepEqual(absentSnap, { exists: false, raw: null });
		fs.writeFileSync(runtime.stubManifestPath, '{"a":1}', 'utf8');
		const presentSnap = snapshotStubManifest(runtime);
		assert.deepEqual(presentSnap, { exists: true, raw: '{"a":1}' });
		restoreStubManifest(runtime, absentSnap);
		assert.equal(fs.existsSync(runtime.stubManifestPath), false);
		restoreStubManifest(runtime, presentSnap);
		assert.equal(
			fs.readFileSync(runtime.stubManifestPath, 'utf8'),
			'{"a":1}'
		);

		// Release asset + repo descriptor + sha256File + secret token guards.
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
			$capture = static function ( callable $fn ): string {
				try { $fn(); return 'allowed'; } catch ( RuntimeException $e ) { return $e->getMessage(); }
			};
			$bad_dir = $root . DIRECTORY_SEPARATOR . 'e2e-j01-symlinked';
			mkdir( $bad_dir, 0755, true );
			symlink( ${JSON.stringify(outside)}, $bad_dir . DIRECTORY_SEPARATOR . 'evil.php' );
			$ok_zip = ${JSON.stringify(path.join(root, 'ok.zip'))};
			RAN\\Tests\\E2E\\Support\\write_zip_files( $ok_zip, array( 'demo/demo.php' => RAN\\Tests\\E2E\\Support\\build_plugin_php( array( 'name' => 'Demo', 'version' => '2.0.0', 'repo' => 'e2e-fixtures/demo' ) ) ) );
			$canary = 'canary_secret_must_never_appear_in_trace_9988';
			$trace_redacted = false;
			try {
				RAN\\Tests\\E2E\\Support\\execute_seed_action( 'verify_stored_secret', array( 'kind' => 'credential', 'profileId' => '', 'expectedSecret' => $canary ) );
			} catch ( RuntimeException $e ) {
				$trace_redacted = ! str_contains( $e->getTraceAsString(), $canary );
			}
			echo json_encode( array(
				'disallowedSlug' => $capture( static fn() => RAN\\Tests\\E2E\\Support\\assert_fixture_tree_safe( $root, 'not-e2e', '/\\Ae2e-j01-[a-z0-9-]+\\z/' ) ),
				'protectedSlug' => $capture( static fn() => RAN\\Tests\\E2E\\Support\\assert_fixture_tree_safe( $root, 'e2e-j12-active', '/\\Ae2e-j12-[a-z0-9-]+\\z/', array( 'e2e-j12-active' ) ) ),
				'symlinkTree' => $capture( static fn() => RAN\\Tests\\E2E\\Support\\assert_fixture_tree_safe( $root, 'e2e-j01-symlinked', '/\\Ae2e-j01-[a-z0-9-]+\\z/' ) ),
				'symlinkZip' => $capture( static fn() => RAN\\Tests\\E2E\\Support\\write_zip_files( ${JSON.stringify(symlinkZip)}, array( 'a.php' => 'x' ) ) ),
				'zipExists' => is_file( $ok_zip ),
				'unscopedRule' => $capture( static fn() => RAN\\Tests\\E2E\\Support\\build_activity_rule_where( 10, array() ) ),
				'scopedWhere' => RAN\\Tests\\E2E\\Support\\build_activity_rule_where( 10, array( 'provider' => 'gh', 'operations' => array( 'update' ), 'subjects' => array( 'a/a.php' ) ) ),
				'traceRedacted' => $trace_redacted,
			) );`;
		const res = JSON.parse(
			execFileSync(
				resolvePhpBin(),
				['-d', 'zend.exception_ignore_args=0', '-r', script],
				{ encoding: 'utf8' }
			)
		);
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
