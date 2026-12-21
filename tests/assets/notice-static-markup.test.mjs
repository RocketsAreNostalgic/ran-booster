import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const icons = path.join(
	fs.realpathSync('node_modules/@wordpress/ui'),
	'../icons/build-module/library'
);

function phpFiles(dir) {
	return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const file = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			return phpFiles(file);
		}
		return entry.name.endsWith('.php') ? [file] : [];
	});
}

test('NoticeIcon draws the glyphs the installed Notice.Root uses', () => {
	const php = fs.readFileSync('RAN/Admin/Component/NoticeIcon.php', 'utf8');
	for (const [intent, glyph] of [
		['info', 'info'],
		['warning', 'caution'],
		['success', 'published'],
		['error', 'error'],
	]) {
		const source = fs.readFileSync(`${icons}/${glyph}.mjs`, 'utf8');
		const expected = Array.from(
			source.matchAll(
				/jsx\(Path, \{\s*d: "([^"]+)"(,\s*strokeLinejoin: "round")?/g
			),
			(found) => `array( '${found[1]}', ${found[2] ? 'true' : 'false'} )`
		);
		assert.ok(expected.length > 0, glyph);
		assert.match(source, /viewBox: "0 0 24 24"/);
		assert.match(source, /stroke: "currentColor",\s*strokeWidth: "1.5"/);
		const entry = php.match(
			new RegExp(`'${intent}'\\s*=> array\\(([\\s\\S]*?)\\n\\t\\t\\),`)
		);
		assert.ok(entry, intent);
		assert.deepEqual(
			Array.from(
				entry[1].matchAll(/array\( '[^']+', (?:true|false) \)/g),
				(found) => found[0]
			),
			expected,
			intent
		);
	}
});

test('static notices preserve [hidden] precedence and keep React mount/fallback code retired', () => {
	const primitives = fs.readFileSync(
		'assets/ran-booster/25-admin-primitives.css',
		'utf8'
	);
	assert.match(
		primitives,
		/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\n\t:is\(\.ran-wp-ui-notice, \.ran-wp-ui-notice__actions\)\[hidden\],\n\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\[hidden\],\n\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\n\t\.ran-wp-ui-notice__actions\[hidden\] \{\n\tdisplay: none;\n\}/
	);
	assert.doesNotMatch(
		primitives,
		/data-ran-booster-ui-mounted|\.ran-booster-ui-notice|--ran-booster-notice-/,
		'assets/ran-booster/25-admin-primitives.css must not keep mounted or fallback notice rules'
	);
	assert.doesNotMatch(
		fs.readFileSync('assets/ran-booster-cards.js', 'utf8'),
		/mountNotice|NoticeRoot|NoticeDescription|ui-notice-update|data-ran-booster-ui-notice/
	);
});

test('all PHP-rendered static notices use the shared markup contract and native surfaces stay native', () => {
	const files = [...phpFiles('views'), ...phpFiles('RAN')];
	let helperCalls = 0;
	for (const file of files) {
		const source = fs.readFileSync(file, 'utf8');
		helperCalls +=
			source.match(/AdminNotice::(?:markup|print|print_text)\(/g)
				?.length ?? 0;
		if (file === 'RAN/Admin/Component/AdminNotice.php') {
			continue;
		}
		const markers = Array.from(
			source.matchAll(/data-ran-booster-ui-notice(?![-\w])/g),
			(found) => found.index
		);
		for (let i = 0; i < markers.length; i++) {
			const at = markers[i];
			const open = source.lastIndexOf('<div', at);
			const content = source.indexOf(
				'data-ran-booster-ui-notice-content',
				at
			);
			const next = markers[i + 1] ?? source.length;
			const tag = source.slice(open, at);
			const contentSlice = source.slice(
				Math.max(at, content - 160),
				content
			);
			const body = source.slice(content, next);
			const label = `${file}: ${tag.slice(0, 120)}`;
			assert.match(
				tag,
				/ran-wp-ui-notice ran-wp-ui-box-sizing (?:is-|<\?php)/,
				label
			);
			assert.match(
				contentSlice,
				/class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description"/,
				label
			);
			assert.match(body, /NoticeIcon::(?:print_intent|markup)\(/, label);
			assert.doesNotMatch(
				tag + body,
				/data-wp-ui-notice-(?:politeness|list)/,
				label
			);
		}
	}
	assert.ok(
		helperCalls >= 60,
		`expected shared AdminNotice calls across views and RAN/, found ${helperCalls}`
	);
	for (const nativeFile of [
		'RAN/Runtime/UnsupportedMultisiteBootstrap.php',
		'RAN/Admin/ManagedPluginFailureRows.php',
	]) {
		const source = fs.readFileSync(nativeFile, 'utf8');
		assert.doesNotMatch(source, /data-ran-booster-ui-notice/, nativeFile);
		assert.match(source, /wp_admin_notice\(/, nativeFile);
	}
});

test('in-place intent changes go through ranBoosterNotice.setIntent() and base prints one icon template', () => {
	for (const [file, calls] of [
		['assets/ran-booster-portability.js', 2],
		['assets/ran-booster-enhanced-mutations.js', 2],
		['assets/ran-booster-packages.js', 1],
	]) {
		const source = fs.readFileSync(file, 'utf8');
		assert.equal(
			source.match(/window\.ranBoosterNotice\.setIntent\(/g)?.length,
			calls,
			file
		);
		assert.doesNotMatch(
			source,
			/notice\.className = |message\.className = |classList\.(?:add|remove)\([^)]*'notice-(?:error|warning|success|info)'/,
			file
		);
		assert.doesNotMatch(
			source,
			/setAttribute\(\s*'data-ran-booster-ui-notice-intent'/,
			file
		);
	}

	const base = fs.readFileSync('views/base.php', 'utf8');
	assert.equal(base.match(/NoticeIcon::print_template\(\)/g)?.length, 1);
	const tail = base.slice(base.lastIndexOf('</div>'));
	assert.match(tail, /NoticeIcon::print_template\(\);/);
	assert.doesNotMatch(tail, /\bif\s*\(/);
});
