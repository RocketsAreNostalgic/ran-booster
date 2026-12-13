import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const icons = path.join(
	fs.realpathSync('node_modules/@wordpress/ui'),
	'../icons/build-module/library'
);

test('AdminNotice wraps wp_get_admin_notice() and emits the static public Notice structure', () => {
	const helper = fs.readFileSync(
		'RAN/Admin/Component/AdminNotice.php',
		'utf8'
	);
	assert.match(helper, /wp_get_admin_notice\(/);
	assert.match(helper, /'ran-wp-ui-notice'/);
	assert.match(helper, /'ran-wp-ui-box-sizing'/);
	assert.match(
		helper,
		/ran-wp-ui-text is-heading-md ran-wp-ui-notice__title/
	);
	assert.match(
		helper,
		/<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>/
	);
	assert.match(
		helper,
		/<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions/
	);
	assert.match(
		helper,
		/<button type="button" class="notice-dismiss" hidden style="display:none">/
	);
	// The icon follows the content, as Notice.Root draws it after children.
	assert.match(helper, /NoticeIcon::markup\( \$intent \)/);
	assert.doesNotMatch(helper, /politeness|notice-list|aria-live/);

	const settingsView = fs.readFileSync('views/settings-general.php', 'utf8');
	assert.match(settingsView, /AdminNotice::print\(/);
	assert.match(settingsView, /'ran-booster-general-' \. \$scope \. '-error'/);
	assert.match(settingsView, /data-ran-booster-admin-mutation-error/);
});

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

test('static notices hand their frame to the layer and no fallback or React mount code remains', () => {
	const primitives = fs.readFileSync(
		'assets/ran-booster/25-admin-primitives.css',
		'utf8'
	);
	// Inside .ran-booster-admin or a dialog portal, and for a global notice wherever it renders.
	for (const suffix of [
		'\\.ran-wp-ui-notice__description \\{',
		'\\.ran-wp-ui-notice__description\\n\\tp \\{',
		'\\.ran-wp-ui-notice__description\\n\\tp\\n\\t\\+ p \\{',
	]) {
		assert.match(
			primitives,
			new RegExp(
				`:is\\(\\n\\t\\t\\.ran-booster-admin,\\n\\t\\t\\.ran-booster-ui-dialog-portal,[\\s\\S]*?\\)\\n\\t${suffix}`
			)
		);
	}
	const frame = primitives.match(
		/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\) \.notice\.ran-wp-ui-notice,\n\.notice\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\] \{([^}]*)\}/
	);
	assert.ok(frame, 'core .notice reset');
	assert.match(frame[1], /\n\tbox-sizing: border-box;/);
	for (const property of [
		'padding',
		'border',
		'border-radius',
		'box-shadow',
		'background',
	]) {
		assert.match(frame[1], new RegExp(`\\n\\t${property}: revert-layer;`));
	}
	assert.match(
		primitives,
		/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\n\t\.ran-wp-ui-notice\[hidden\],\n\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\[hidden\] \{\n\tdisplay: none;\n\}/
	);
	assert.match(
		primitives,
		/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\n\t\.ran-wp-ui-notice__actions\[hidden\],\n\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\n\t\.ran-wp-ui-notice__actions\[hidden\] \{\n\tdisplay: none;\n\}/
	);
	// Core's dismiss button sits in the Notice's close-icon grid slot.
	const dismiss = primitives.match(
		/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\n\t\.notice\.ran-wp-ui-notice\n\t> \.notice-dismiss,\n\.notice\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\n\t> \.notice-dismiss \{([^}]*)\}/
	);
	assert.ok(dismiss, 'dismiss button placement');
	for (const declaration of [
		'position: static;',
		'grid-column: 3;',
		'grid-row: 1;',
		'margin-inline-start: var(--wpds-dimension-gap-xs);',
	]) {
		assert.ok(dismiss[1].includes(`\n\t${declaration}`), declaration);
	}
	const title = primitives.match(
		/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\n\t\.ran-wp-ui-notice\n\t> \.ran-wp-ui-notice__title,\n\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\n\t> \.ran-wp-ui-notice__title \{([^}]*)\}/
	);
	assert.ok(title, 'static notice title reset');
	for (const declaration of [
		'margin: 0;',
		'font-size: revert-layer;',
		'font-weight: revert-layer;',
	]) {
		assert.ok(title[1].includes(`\n\t${declaration}`), declaration);
	}
	assert.match(
		primitives,
		/\.ran-booster-admin\n\t\.ran-wp-ui-notice\n\t\.ran-wp-ui-notice__actions\n\t> \[data-ran-booster-notice-preference-mode="snooze"\],\n\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\n\t\.ran-wp-ui-notice__actions\n\t> \[data-ran-booster-notice-preference-mode="snooze"\] \{\n\tmargin-inline-start: auto;\n\}/
	);
	assert.match(
		primitives,
		/\.ran-wp-ui-notice\[data-ran-booster-ui-notice-scope="global"\]\s+a\.ran-wp-ui-button \{[^}]*color: var\(--wp-ui-button-foreground-color\);/
	);
	assert.doesNotMatch(
		primitives,
		/data-ran-booster-ui-mounted|\.ran-booster-ui-notice|--ran-booster-notice-/,
		'assets/ran-booster/25-admin-primitives.css must not keep mounted or fallback notice rules'
	);
	assert.match(
		primitives,
		/\.ran-wp-ui-notice__description\n\tp\n\t\+ p \{[^}]*margin-block-start:\s*var\(\s*--ran-booster-space-8,\s*var\(--wpds-dimension-gap-sm\)\s*\)/
	);
	assert.match(
		primitives,
		/\.notice\.ran-wp-ui-notice\s*>\s*\.notice-dismiss[\s\S]*?margin-inline-start:\s*var\(--wpds-dimension-gap-xs\)/
	);

	const cardsJs = fs.readFileSync('assets/ran-booster-cards.js', 'utf8');
	assert.doesNotMatch(
		cardsJs,
		/mountNotice|NoticeRoot|NoticeDescription|ui-notice-update|data-ran-booster-ui-notice/
	);
	const expiryNotice = fs.readFileSync(
		'RAN/Admin/CredentialExpiryNotice.php',
		'utf8'
	);
	assert.match(expiryNotice, /AdminNotice::print\(/);
	assert.match(expiryNotice, /'dismissible'\s*=>\s*true/);
	assert.match(expiryNotice, /'dismiss_button'\s*=>\s*true/);
	assert.doesNotMatch(expiryNotice, /Dismiss this reminder/);

	const failureNotice = fs.readFileSync(
		'RAN/Admin/DeploymentAdminPresenter.php',
		'utf8'
	);
	assert.match(failureNotice, /AdminNotice::print\(/);
	assert.match(failureNotice, /'dismiss_button'\s*=>\s*true/);
	assert.doesNotMatch(failureNotice, /Acknowledge this incident/);

	const baseView = fs.readFileSync('views/base.php', 'utf8');
	assert.match(baseView, /AdminNotice::print\(/);
	assert.match(baseView, /'ran-booster-package-mutation-error'/);
	assert.match(baseView, /'actions_hidden'\s*=>\s*true/);
});

function phpFiles(dir) {
	return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const file = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			return phpFiles(file);
		}
		return entry.name.endsWith('.php') ? [file] : [];
	});
}

test('no PHP-rendered notice relies on React mounting and all static notices use the shared markup contract', () => {
	const files = [...phpFiles('views'), ...phpFiles('RAN')];
	let helperCalls = 0;
	for (const file of files) {
		const source = fs.readFileSync(file, 'utf8');
		helperCalls +=
			source.match(/AdminNotice::(?:markup|print|text|print_text)\(/g)
				?.length ?? 0;
		if (file === 'RAN/Admin/Component/AdminNotice.php') {
			continue;
		}
		const markers = Array.from(
			source.matchAll(/data-ran-booster-ui-notice(?![-\w])/g),
			(found) => found.index
		);
		for (let index = 0; index < markers.length; index++) {
			const at = markers[index];
			const open = source.lastIndexOf('<div', at);
			const content = source.indexOf(
				'data-ran-booster-ui-notice-content',
				at
			);
			const next = markers[index + 1] ?? source.length;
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
			assert.match(
				body,
				/NoticeIcon::(?:print_intent|markup)\(/,
				`${label}: intent icon`
			);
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

/*
 * Static hosts whose intent a script changes in place. The script calls
 * ranBoosterNotice.setIntent(), which takes the icon from the one per-page
 * template; it never writes the intent classes or attribute itself.
 */
test('in-place intent changes go through the notice helper', () => {
	for (const [file, calls] of [
		['assets/ran-booster-portability.js', 3],
		['assets/ran-booster-enhanced-mutations.js', 3],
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
	}
	// No script writes the intent attribute itself: it comes from the helper.
	for (const file of [
		'assets/ran-booster-portability.js',
		'assets/ran-booster-enhanced-mutations.js',
		'assets/ran-booster-packages.js',
	]) {
		assert.doesNotMatch(
			fs.readFileSync(file, 'utf8'),
			/setAttribute\(\s*'data-ran-booster-ui-notice-intent'/,
			file
		);
	}
});

test('the shell prints one shared icon template after the page on every screen', () => {
	const base = fs.readFileSync('views/base.php', 'utf8');
	assert.equal(base.match(/NoticeIcon::print_template\(\)/g)?.length, 1);
	const tail = base.slice(base.lastIndexOf('</div>'));
	assert.match(tail, /NoticeIcon::print_template\(\);/);
	assert.doesNotMatch(tail, /\bif\s*\(/);
});
