import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';

const icons = path.join(
	fs.realpathSync('node_modules/@wordpress/ui'),
	'../icons/build-module/library'
);

test('the Settings error host renders the static public Notice', () => {
	const view = fs.readFileSync('views/settings-general.php', 'utf8');
	const host = view.match(
		/<div id="ran-booster-general-<\?php echo esc_attr\( \$scope \); \?>-error"[\s\S]*?NoticeIcon::print_intent\( 'error' \); \?><\/div>/
	);
	assert.ok(host, 'scope error host');
	assert.match(
		host[0],
		/^<div id="[^"]*" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error data-ran-booster-ui-notice/
	);
	assert.match(
		host[0],
		/><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>/
	);
	// The icon follows the content, as Notice.Root draws it after children.
	assert.match(
		host[0],
		/<\/div><\?php \\RAN\\Admin\\Component\\NoticeIcon::print_intent\( 'error' \); \?><\/div>$/
	);
	assert.doesNotMatch(host[0], /politeness|notice-list|aria-live/);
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

test('static notices hand their frame to the layer and are never a fallback', () => {
	const primitives = fs.readFileSync(
		'assets/ran-booster/25-admin-primitives.css',
		'utf8'
	);
	// Inside .ran-booster-admin or a dialog portal, and for a global notice wherever it renders.
	for (const suffix of [
		':is\\(\\.ran-booster-ui-notice__description, \\.ran-wp-ui-notice__description\\) \\{',
		':is\\(\\.ran-booster-ui-notice__description, \\.ran-wp-ui-notice__description\\)\\n\\tp \\{',
		':is\\(\\.ran-booster-ui-notice__description, \\.ran-wp-ui-notice__description\\)\\n\\tp\\n\\t\\+ p \\{',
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
	const expiryNotice = fs.readFileSync(
		'RAN/Admin/CredentialExpiryNotice.php',
		'utf8'
	);
	assert.match(
		expiryNotice,
		/is-dismissible ran-wp-ui-notice ran-wp-ui-box-sizing/
	);
	assert.match(
		expiryNotice,
		/<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">/
	);
	assert.match(
		expiryNotice,
		/<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions/
	);
	assert.match(
		expiryNotice,
		/<button type="button" class="notice-dismiss" hidden style="display:none">/
	);
	assert.doesNotMatch(expiryNotice, /Dismiss this reminder/);
	const failureNotice = fs.readFileSync(
		'RAN/Admin/DeploymentAdminPresenter.php',
		'utf8'
	);
	assert.match(
		failureNotice,
		/<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">/
	);
	assert.match(
		failureNotice,
		/<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>/
	);
	assert.match(
		failureNotice,
		/<button type="button" class="notice-dismiss" hidden style="display:none">/
	);
	assert.doesNotMatch(failureNotice, /Acknowledge this incident/);
	const baseView = fs.readFileSync('views/base.php', 'utf8');
	assert.match(
		baseView,
		/id="ran-booster-package-mutation-error"[^>]*><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary><\/p><\/div><div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions hidden><\/div><\?php \\RAN\\Admin\\Component\\NoticeIcon::print_intent\( 'error' \); \?><\/div>/
	);
	assert.equal(
		fs.existsSync('assets/ran-booster-notice-compat.css'),
		false,
		'The retired notice compatibility stylesheet must stay deleted.'
	);
	const primitivesCss = fs.readFileSync(
		'assets/ran-booster/25-admin-primitives.css',
		'utf8'
	);
	assert.doesNotMatch(
		primitivesCss,
		/:not\(\[data-ran-booster-ui-mounted\]\)/,
		'assets/ran-booster/25-admin-primitives.css: a fallback rule would style a static notice'
	);
	assert.match(
		primitivesCss,
		/:not\(\[data-ran-booster-ui-mounted\], \.ran-wp-ui-notice\)/
	);
	assert.match(
		primitivesCss,
		/\.ran-wp-ui-notice__description\)\s+p\s+\+\s+p\s*\{[^}]*margin-block-start:\s*var\(\s*--ran-booster-space-8,\s*var\(--wpds-dimension-gap-sm\)\s*\)/
	);
	assert.match(
		primitivesCss,
		/\.notice\.ran-wp-ui-notice\s*>\s*\.notice-dismiss[\s\S]*?margin-inline-start:\s*var\(--wpds-dimension-gap-xs\)/
	);
});

/*
 * PHP-rendered notice hosts that stay mounted by ran-booster-cards.js, each
 * found by a marker inside its opening tag. They render where the static
 * Notice CSS is not guaranteed to load.
 */
const leftMounted = [
	{
		file: 'RAN/Runtime/UnsupportedMultisiteBootstrap.php',
		marker: 'data-ran-booster-unsupported-multisite-notice',
		reason: 'the Multisite safety bootstrap loads no Booster styles or scripts',
	},
	{
		file: 'RAN/Admin/ManagedPluginFailureRows.php',
		marker: 'class="update-message notice inline notice-error notice-alt"',
		reason: 'Plugins rows load the Notice styles only while the failure notice is unacknowledged, and native-update-error.js rewrites them',
	},
];

function phpFiles(dir) {
	return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const file = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			return phpFiles(file);
		}
		return entry.name.endsWith('.php') ? [file] : [];
	});
}

function noticeHosts() {
	const hosts = [];
	for (const file of [...phpFiles('views'), ...phpFiles('RAN')]) {
		const source = fs.readFileSync(file, 'utf8');
		const markers = Array.from(
			source.matchAll(/data-ran-booster-ui-notice(?![-\w])/g),
			(found) => found.index
		);
		markers.forEach((at, index) => {
			const open = source.lastIndexOf('<div', at);
			const content = source.indexOf(
				'data-ran-booster-ui-notice-content',
				at
			);
			const next = markers[index + 1] ?? source.length;
			hosts.push({
				file,
				tag: source.slice(open, at),
				attributes: source.slice(at, content),
				content: source.slice(Math.max(at, content - 160), content),
				body: source.slice(content, next),
			});
		});
	}
	return hosts;
}

test('every PHP-rendered notice host is a static Notice unless left mounted', () => {
	const hosts = noticeHosts();
	assert.ok(hosts.length > 60, `found ${hosts.length} hosts`);
	const allowed = new Set();
	for (const host of hosts) {
		const entry = leftMounted.find(
			(item) =>
				item.file === host.file &&
				(host.tag + host.attributes).includes(item.marker)
		);
		const label = `${host.file}: ${host.tag.slice(0, 120)}`;
		if (entry) {
			allowed.add(entry);
			assert.doesNotMatch(host.tag, /ran-wp-ui-notice/, label);
			continue;
		}
		assert.match(
			host.tag,
			/ran-wp-ui-notice ran-wp-ui-box-sizing (?:is-|<\?php)/,
			label
		);
		assert.match(
			host.content,
			/class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description"/,
			label
		);
		assert.match(
			host.body,
			/NoticeIcon::(?:print_intent|markup)\(/,
			`${label}: intent icon`
		);
		assert.doesNotMatch(
			host.tag + host.body,
			/data-wp-ui-notice-(?:politeness|list)/,
			label
		);
	}
	// Every allowlisted host still exists, so the list cannot go stale.
	assert.deepEqual(
		leftMounted.filter((item) => !allowed.has(item)),
		[]
	);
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
