import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const announceSource = fs.readFileSync(
	new URL('../../assets/ran-booster-announce.js', import.meta.url),
	'utf8'
);
const pickerSource = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);
const releaseSource = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

class FakeClassList {
	constructor() {
		this.set = new Set();
	}
	add(...names) {
		names.forEach((name) => this.set.add(name));
	}
	remove(...names) {
		names.forEach((name) => this.set.delete(name));
	}
	toggle(name, force) {
		if (force === undefined) {
			if (this.set.has(name)) {
				this.set.delete(name);
				return false;
			}
			this.set.add(name);
			return true;
		}
		if (force) {
			this.set.add(name);
			return true;
		}
		this.set.delete(name);
		return false;
	}
	contains(name) {
		return this.set.has(name);
	}
}

class FakeElement {
	constructor(tagName, ownerDocument) {
		this.tagName = tagName.toUpperCase();
		this.ownerDocument = ownerDocument;
		this.attributes = new Map();
		this.dataset = {};
		this.classList = new FakeClassList();
		this.children = [];
		this.parentElement = null;
		this.parentNode = null;
		this.hidden = false;
		this.disabled = false;
		this.value = '';
		this.textContent = '';
		this.listeners = new Map();
		this.isConnected = true;
	}
	get className() {
		return Array.from(this.classList.set).join(' ');
	}
	set className(value) {
		this.classList.set = new Set(
			String(value || '')
				.split(/\s+/)
				.filter(Boolean)
		);
	}
	get id() {
		return this.attributes.get('id') || '';
	}
	set id(value) {
		this.attributes.set('id', String(value));
	}
	get name() {
		return this.attributes.get('name') || '';
	}
	set name(value) {
		this.attributes.set('name', String(value));
	}
	setAttribute(name, value) {
		this.attributes.set(name, String(value));
		if (name === 'class') {
			this.className = value;
		}
	}
	getAttribute(name) {
		return this.attributes.has(name) ? this.attributes.get(name) : null;
	}
	hasAttribute(name) {
		return this.attributes.has(name);
	}
	removeAttribute(name) {
		this.attributes.delete(name);
	}
	appendChild(child) {
		if (child && child.nodeType === 3) {
			this.textContent += child.data;
			return child;
		}
		child.parentElement = this;
		child.parentNode = this;
		this.children.push(child);
		return child;
	}
	prepend(child) {
		child.parentElement = this;
		child.parentNode = this;
		this.children.unshift(child);
		return child;
	}
	replaceChildren(...nodes) {
		this.children = [];
		this.textContent = '';
		nodes.forEach((node) => this.appendChild(node));
	}
	addEventListener(type, fn) {
		if (!this.listeners.has(type)) {
			this.listeners.set(type, []);
		}
		this.listeners.get(type).push(fn);
	}
	dispatchEvent(event) {
		const evt = event || {};
		evt.target = evt.target || this;
		evt.preventDefault = evt.preventDefault || (() => {});
		(this.listeners.get(evt.type) || []).forEach((fn) => fn(evt));
		if (evt.bubbles && this.parentElement) {
			this.parentElement.dispatchEvent(evt);
		}
		return true;
	}
	matches(selector) {
		return selector
			.split(',')
			.map((part) => part.trim())
			.some((part) => {
				if (part.includes(' ')) {
					const tokens = part.split(/\s+/);
					const leaf = tokens.pop();
					if (!this.matches(leaf)) {
						return false;
					}
					let ancestor = this.parentElement;
					while (tokens.length && ancestor) {
						if (ancestor.matches(tokens[tokens.length - 1])) {
							tokens.pop();
						}
						ancestor = ancestor.parentElement;
					}
					return tokens.length === 0;
				}
				if (part.startsWith('[') && part.endsWith(']')) {
					const inner = part.slice(1, -1);
					const eq = inner.indexOf('=');
					if (eq === -1) {
						return this.attributes.has(inner);
					}
					const key = inner.slice(0, eq).trim();
					const val = inner
						.slice(eq + 1)
						.trim()
						.replace(/^["']|["']$/g, '');
					return this.getAttribute(key) === val;
				}
				if (part.includes('[')) {
					const [base, rest] = part.split(/(?=\[)/);
					const baseOk =
						!base ||
						(base.startsWith('.')
							? this.classList.contains(base.slice(1))
							: this.tagName === base.toUpperCase());
					return baseOk && this.matches(rest);
				}
				if (part.startsWith('.')) {
					return this.classList.contains(part.slice(1));
				}
				if (part.startsWith('#')) {
					return this.id === part.slice(1);
				}
				return this.tagName === part.toUpperCase();
			});
	}
	closest(selector) {
		let cur = this;
		while (cur) {
			if (cur.matches(selector)) {
				return cur;
			}
			cur = cur.parentElement;
		}
		return null;
	}
	querySelectorAll(selector) {
		const out = [];
		const walk = (node) => {
			for (const child of node.children) {
				if (child.matches(selector)) {
					out.push(child);
				}
				walk(child);
			}
		};
		walk(this);
		return out;
	}
	querySelector(selector) {
		return this.querySelectorAll(selector)[0] || null;
	}
	focus() {}
	scrollIntoView() {}
}

function createDoc() {
	const docListeners = new Map();
	const doc = {
		readyState: 'complete',
		body: null,
		createElement(tag) {
			return new FakeElement(tag, doc);
		},
		createTextNode(text) {
			return { nodeType: 3, data: String(text ?? '') };
		},
		addEventListener(type, fn) {
			if (!docListeners.has(type)) {
				docListeners.set(type, []);
			}
			docListeners.get(type).push(fn);
		},
		dispatchEvent(event) {
			(docListeners.get(event.type) || []).forEach((fn) => fn(event));
		},
		querySelectorAll(selector) {
			return doc.body.querySelectorAll(selector);
		},
		querySelector(selector) {
			return doc.body.querySelector(selector);
		},
		getElementById(id) {
			return doc.body.querySelector(`#${id}`);
		},
	};
	doc.body = new FakeElement('body', doc);
	return doc;
}

test('ranBoosterAnnounce suppresses double announcements for already-live hosts and speaks for non-live hosts', () => {
	const spoken = [];
	const doc = createDoc();
	const liveHost = doc.createElement('p');
	liveHost.setAttribute('role', 'status');
	const plainHost = doc.createElement('p');

	const context = {
		window: {
			wp: {
				a11y: {
					speak(message, politeness) {
						spoken.push([message, politeness]);
					},
				},
			},
		},
	};
	context.window.window = context.window;
	vm.runInNewContext(announceSource, context);

	assert.equal(
		context.window.ranBoosterAnnounce('Already live', 'polite', liveHost),
		false
	);
	assert.equal(
		context.window.ranBoosterAnnounce('Fresh status', 'polite', plainHost),
		true
	);
	assert.equal(
		context.window.ranBoosterAnnounce(
			'Fresh error',
			'assertive',
			plainHost
		),
		true
	);
	assert.deepEqual(spoken, [
		['Fresh status', 'polite'],
		['Fresh error', 'assertive'],
	]);
});

test('repository picker announces branch lookup, picker status/errors, and branch change preview with host', async () => {
	const announcements = [];
	const doc = createDoc();
	const form = doc.createElement('form');
	form.id = 'ran-booster-package-edit-form';
	const field = doc.createElement('div');
	field.setAttribute('data-ran-booster-branch-field', '');
	field.className = 'ran-booster-settings-field';

	const branchInput = doc.createElement('input');
	branchInput.className = 'ran-booster-branch-input';
	branchInput.name = 'ran_booster[branch]';
	branchInput.value = 'main';
	branchInput.form = form;

	const lookupButton = doc.createElement('button');
	lookupButton.setAttribute('data-ran-booster-branch-lookup', '');
	lookupButton.textContent = 'Look up';

	const listButton = doc.createElement('button');
	listButton.setAttribute('data-ran-booster-branch-list', '');
	listButton.textContent = 'List branches';

	const lookupStatus = doc.createElement('p');
	lookupStatus.setAttribute('data-ran-booster-branch-lookup-status', '');
	lookupStatus.hidden = true;

	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-branch-picker-panel', '');
	panel.hidden = true;
	const filterInput = doc.createElement('input');
	filterInput.setAttribute('data-ran-booster-branch-picker-filter', '');
	const listStatus = doc.createElement('div');
	listStatus.setAttribute('data-ran-booster-branch-picker-status', '');
	listStatus.hidden = true;
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;
	panel.appendChild(filterInput);
	panel.appendChild(listStatus);
	panel.appendChild(listEl);

	const preview = doc.createElement('div');
	preview.setAttribute('data-ran-booster-branch-change-preview', '');
	preview.setAttribute('data-ran-booster-saved-branch', 'main');
	preview.setAttribute('data-ran-booster-saved-subdirectory', '');
	preview.hidden = true;
	const previewSummary = doc.createElement('p');
	previewSummary.setAttribute('data-ran-booster-branch-change-summary', '');
	preview.appendChild(previewSummary);

	field.appendChild(branchInput);
	field.appendChild(lookupButton);
	field.appendChild(listButton);
	field.appendChild(lookupStatus);
	field.appendChild(panel);
	field.appendChild(preview);
	form.appendChild(field);
	doc.body.appendChild(form);

	const responses = [];
	const context = {
		document: doc,
		URLSearchParams,
		AbortController,
		Event: class FakeEvent {
			constructor(type, opts = {}) {
				this.type = type;
				this.bubbles = Boolean(opts.bubbles);
			}
		},
		wp: {
			i18n: {
				__: (text) => text,
				sprintf: (fmt, ...args) => {
					let i = 0;
					return fmt.replace(/%(?:\d+\$)?s/g, () => args[i++] ?? '');
				},
			},
		},
		window: null,
	};
	context.window = {
		document: doc,
		wp: context.wp,
		ranBoosterRepoPicker: {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			branchNonce: 'nonce-123',
			branchLookupAction: 'ran_booster_lookup_branch',
			branchListAction: 'ran_booster_list_branches',
			providers: [],
		},
		ranBoosterAnnounce(message, politeness, host) {
			announcements.push({ message, politeness, host });
		},
		async fetch() {
			const next = responses.shift();
			if (next instanceof Error) {
				throw next;
			}
			return {
				ok: next.ok !== false,
				async json() {
					return next.body;
				},
			};
		},
	};
	context.window.window = context.window;

	vm.runInNewContext(pickerSource, context);

	// 1. Lookup success -> polite with lookupStatus host
	responses.push({
		ok: true,
		body: { success: true, data: { message: 'Branch main verified.' } },
	});
	lookupButton.dispatchEvent({ type: 'click' });
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(announcements.at(-1), {
		message: 'Branch main verified.',
		politeness: 'polite',
		host: lookupStatus,
	});

	// 2. Lookup error -> assertive with lookupStatus host
	responses.push({
		ok: false,
		body: { success: false, data: { message: 'Branch not found.' } },
	});
	lookupButton.dispatchEvent({ type: 'click' });
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(announcements.at(-1), {
		message: 'Branch not found.',
		politeness: 'assertive',
		host: lookupStatus,
	});

	// 3. Branch list loading + partial status -> polite with listStatus host
	responses.push({
		ok: true,
		body: {
			success: true,
			data: {
				branches: ['main', 'release'],
				default_branch: 'main',
				message: 'Showing first 2 branches.',
			},
		},
	});
	const beforeList = announcements.length;
	listButton.dispatchEvent({ type: 'click' });
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(announcements.slice(beforeList), [
		{
			message: 'Listing branches…',
			politeness: 'polite',
			host: listStatus,
		},
		{
			message: 'Showing first 2 branches.',
			politeness: 'polite',
			host: listStatus,
		},
	]);

	// 4. Filter yielding 0 matches -> polite with listStatus host
	filterInput.value = 'no-match';
	filterInput.dispatchEvent({ type: 'input' });
	assert.deepEqual(announcements.at(-1), {
		message:
			'No listed branches match your filter. Type a branch name directly if needed.',
		politeness: 'polite',
		host: listStatus,
	});

	// 5. Branch list failure -> assertive with listStatus host
	responses.push(new Error('network down'));
	listButton.dispatchEvent({ type: 'click' });
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(announcements.at(-1), {
		message:
			'The Git provider could not be reached. Type a branch name directly or try again later.',
		politeness: 'assertive',
		host: listStatus,
	});

	// 6. Branch change preview -> polite with preview host
	branchInput.value = 'develop';
	branchInput.dispatchEvent({ type: 'input', bubbles: true });
	assert.equal(announcements.at(-1).politeness, 'polite');
	assert.equal(announcements.at(-1).host, preview);
	assert.match(announcements.at(-1).message, /develop/);
});

test('release management announces direct branch switch errors and return branch picker status with host', async () => {
	const announcements = [];
	const doc = createDoc();

	// Set up Return-to-branch picker panel + form
	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-switch-to-branch-panel', '');
	const returnForm = doc.createElement('form');
	returnForm.className = 'ran-booster-release-return-form';
	returnForm.setAttribute('data-ran-booster-return-preflight-url', '/ajax');
	returnForm.setAttribute('data-ran-booster-return-preflight-nonce', 'n-1');
	const listBtn = doc.createElement('button');
	listBtn.setAttribute('data-ran-booster-return-branch-list', '');
	listBtn.textContent = 'List branches';
	const pickerPanel = doc.createElement('div');
	pickerPanel.setAttribute('data-ran-booster-return-branch-picker-panel', '');
	pickerPanel.hidden = true;
	const filterInput = doc.createElement('input');
	filterInput.setAttribute('data-ran-booster-branch-picker-filter', '');
	const statusEl = doc.createElement('div');
	statusEl.setAttribute('data-ran-booster-branch-picker-status', '');
	statusEl.hidden = true;
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;
	pickerPanel.appendChild(filterInput);
	pickerPanel.appendChild(statusEl);
	pickerPanel.appendChild(listEl);
	returnForm.appendChild(listBtn);
	returnForm.appendChild(pickerPanel);
	panel.appendChild(returnForm);
	doc.body.appendChild(panel);

	// Set up direct branch switch form missing dialog host -> triggers setDirectBranchSwitchError
	const editForm = doc.createElement('form');
	editForm.id = 'ran-booster-package-edit-form';
	const branchField = doc.createElement('div');
	branchField.setAttribute('data-ran-booster-branch-field', '');
	const branchInput = doc.createElement('input');
	branchInput.className = 'ran-booster-branch-input';
	branchInput.value = 'develop';
	branchInput.form = editForm;
	const preview = doc.createElement('div');
	preview.setAttribute('data-ran-booster-branch-change-preview', '');
	preview.setAttribute('data-ran-booster-saved-branch', 'main');
	const switchError = doc.createElement('div');
	switchError.setAttribute('data-ran-booster-branch-switch-error', '');
	switchError.hidden = true;
	const switchErrorMsg = doc.createElement('p');
	switchErrorMsg.setAttribute(
		'data-ran-booster-branch-switch-error-message',
		''
	);
	switchError.appendChild(switchErrorMsg);
	const switchTrigger = doc.createElement('button');
	switchTrigger.id = 'ran-booster-package-settings-save';
	switchTrigger.setAttribute('data-ran-booster-package-settings-save', '');
	switchTrigger.form = editForm;
	branchField.appendChild(branchInput);
	branchField.appendChild(preview);
	branchField.appendChild(switchError);
	branchField.appendChild(switchTrigger);
	editForm.appendChild(branchField);
	doc.body.appendChild(editForm);

	const context = {
		document: doc,
		URLSearchParams,
		WeakMap,
		WeakSet,
		Set,
		Map,
		Event: class FakeEvent {
			constructor(type, opts = {}) {
				this.type = type;
				this.bubbles = Boolean(opts.bubbles);
			}
		},
		wp: {
			i18n: {
				__: (text) => text,
				sprintf: (fmt, ...args) => {
					let i = 0;
					return fmt.replace(/%(?:\d+\$)?s/g, () => args[i++] ?? '');
				},
			},
		},
		window: null,
	};
	const responses = [];
	context.window = {
		document: doc,
		wp: context.wp,
		ranBoosterAnnounce(message, politeness, host) {
			announcements.push({ message, politeness, host });
		},
		async fetch() {
			const next = responses.shift();
			return {
				ok: next.ok !== false,
				status: next.status ?? (next.ok === false ? 502 : 200),
				async text() {
					return JSON.stringify(next.body);
				},
				async json() {
					return next.body;
				},
			};
		},
	};
	context.window.window = context.window;

	vm.runInNewContext(releaseSource, context);

	// 1. Direct branch switch error -> assertive with switchError host
	doc.dispatchEvent({
		type: 'click',
		target: switchTrigger,
		preventDefault() {},
		stopPropagation() {},
	});
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(announcements.at(-1), {
		message:
			'The branch switch confirmation dialog is unavailable. Refresh the page and try again.',
		politeness: 'assertive',
		host: switchError,
	});

	// 2. Return branch list loading (polite) + error (assertive) with statusEl host
	responses.push({
		ok: true,
		status: 200,
		body: {
			successful: false,
			data: { message: 'Provider unreachable.' },
		},
	});
	const beforeList = announcements.length;
	doc.dispatchEvent({
		type: 'submit',
		target: returnForm,
		submitter: listBtn,
		preventDefault() {},
		stopPropagation() {},
	});
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(announcements.slice(beforeList), [
		{
			message: 'Listing branches…',
			politeness: 'polite',
			host: statusEl,
		},
		{
			message: 'Provider unreachable.',
			politeness: 'assertive',
			host: statusEl,
		},
	]);

	// 3. Return branch list partial message (polite) + empty filter (polite) with statusEl host
	responses.push({
		ok: true,
		status: 200,
		body: {
			successful: true,
			data: {
				branches: ['main', 'release'],
				default_branch: 'main',
				message: 'Showing first 2 branches.',
			},
		},
	});
	const beforeSuccessList = announcements.length;
	doc.dispatchEvent({
		type: 'submit',
		target: returnForm,
		submitter: listBtn,
		preventDefault() {},
		stopPropagation() {},
	});
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(announcements.slice(beforeSuccessList), [
		{
			message: 'Listing branches…',
			politeness: 'polite',
			host: statusEl,
		},
		{
			message: 'Showing first 2 branches.',
			politeness: 'polite',
			host: statusEl,
		},
	]);

	filterInput.value = 'missing';
	doc.dispatchEvent({ type: 'input', target: filterInput });
	assert.deepEqual(announcements.at(-1), {
		message:
			'No listed branches match your filter. Type a branch name directly if needed.',
		politeness: 'polite',
		host: statusEl,
	});
});

function renderProductionReturnBranchHosts() {
	const rootDir = fileURLToPath(new URL('../..', import.meta.url));
	const phpScript = [
		'require $argv[1] . "/tests/bootstrap.php";',
		'require_once $argv[1] . "/tests/Support/WPError.php";',
		'require_once $argv[1] . "/tests/Support/WordPressTestStubs.php";',
		'require_once $argv[1] . "/tests/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php";',
		'require_once $argv[1] . "/tests/Admin/ReleaseManagement/Support/ReleaseManagementFixtures.php";',
		'require_once $argv[1] . "/tests/Storage/StorageTestEnvironment.php";',
		'require_once $argv[1] . "/tests/Activity/ActivityConnection.php";',
		'require_once $argv[1] . "/tests/Activity/ActivityWordPressFunctions.php";',
		'\\RAN\\Tests\\Admin\\ReleaseManagement\\Support\\ReleaseManagementFixture::reset_word_press();',
		'\\RAN\\Admin\\ReleaseManagement\\ReleaseManagementControls::configure_branch_lister(static fn (): bool => true, static fn (): array => ["success" => true, "status" => 200, "data" => ["branches" => ["main"]]]);',
		'$tracking = new \\RAN\\Tests\\Admin\\ReleaseManagement\\Support\\ReleaseTrackingFacadeDouble(\\RAN\\Tests\\Admin\\ReleaseManagement\\Support\\ReleaseManagementFixture::status("release_asset", "plugin"));',
		'$controls = \\RAN\\Tests\\Admin\\ReleaseManagement\\Support\\ReleaseManagementFixture::controls($tracking);',
		'$package = new \\RAN\\Tests\\Admin\\ReleaseManagement\\Support\\PackageProjection("release_asset", "plugin", 3, "", "main");',
		'ob_start();',
		'$controls->render_advanced_source_section("edit", "plugin", "release_asset", $package, $package->settings_url());',
		'$html = (string) ob_get_clean();',
		'$doc = new DOMDocument("1.0", "UTF-8");',
		'@$doc->loadHTML("<meta charset=\\"utf-8\\">" . $html);',
		'$xpath = new DOMXPath($doc);',
		'$attrs = static function (string $query) use ($xpath): array {',
		'  $node = $xpath->query($query)->item(0);',
		'  if (!$node instanceof DOMElement) { return []; }',
		'  $out = [];',
		'  foreach ($node->attributes as $attr) { $out[$attr->name] = $attr->value; }',
		'  return $out;',
		'};',
		'echo json_encode([',
		'  "lookup" => $attrs("//p[@data-ran-booster-return-lookup-status]"),',
		'  "picker" => $attrs("//div[@data-ran-booster-branch-picker-status]"),',
		'], JSON_THROW_ON_ERROR);',
	].join(' ');
	return JSON.parse(
		execFileSync('php', ['-r', phpScript, rootDir], { encoding: 'utf8' })
	);
}

test('production Return-to-Branch lookup and picker hosts deliver assertive errors through real ranBoosterAnnounce', async () => {
	const hosts = renderProductionReturnBranchHosts();
	assert.ok('data-ran-booster-return-lookup-status' in hosts.lookup);
	assert.ok('data-ran-booster-branch-picker-status' in hosts.picker);
	assert.equal(
		'role' in hosts.lookup,
		false,
		'Return lookup status host must not hardcode role="status"'
	);
	assert.equal(
		'aria-live' in hosts.lookup,
		false,
		'Return lookup status host must not hardcode aria-live'
	);
	assert.equal(
		'role' in hosts.picker,
		false,
		'Return branch picker status host must not hardcode role="status"'
	);
	assert.equal(
		'aria-live' in hosts.picker,
		false,
		'Return branch picker status host must not hardcode aria-live'
	);

	const spoken = [];
	const doc = createDoc();
	const panel = doc.createElement('div');
	panel.setAttribute('data-ran-booster-switch-to-branch-panel', '');
	const returnForm = doc.createElement('form');
	returnForm.className = 'ran-booster-release-return-form';
	returnForm.setAttribute('data-ran-booster-return-preflight-url', '/ajax');
	returnForm.setAttribute('data-ran-booster-return-preflight-nonce', 'n-2');
	const branchInput = doc.createElement('input');
	branchInput.name = 'target_branch';
	branchInput.value = 'develop';
	const lookupBtn = doc.createElement('button');
	lookupBtn.setAttribute('data-ran-booster-return-lookup', '');
	lookupBtn.textContent = 'Look up';
	const listBtn = doc.createElement('button');
	listBtn.setAttribute('data-ran-booster-return-branch-list', '');
	listBtn.textContent = 'List branches';

	const lookupStatus = doc.createElement('p');
	Object.entries(hosts.lookup).forEach(([name, value]) => {
		if (name === 'hidden') {
			lookupStatus.hidden = true;
		} else {
			lookupStatus.setAttribute(name, value);
		}
	});

	const pickerPanel = doc.createElement('div');
	pickerPanel.setAttribute('data-ran-booster-return-branch-picker-panel', '');
	pickerPanel.hidden = true;
	const filterInput = doc.createElement('input');
	filterInput.setAttribute('data-ran-booster-branch-picker-filter', '');
	const pickerStatus = doc.createElement('div');
	Object.entries(hosts.picker).forEach(([name, value]) => {
		if (name === 'hidden') {
			pickerStatus.hidden = true;
		} else {
			pickerStatus.setAttribute(name, value);
		}
	});
	const listEl = doc.createElement('ul');
	listEl.setAttribute('data-ran-booster-branch-picker-list', '');
	listEl.hidden = true;

	pickerPanel.appendChild(filterInput);
	pickerPanel.appendChild(pickerStatus);
	pickerPanel.appendChild(listEl);
	returnForm.appendChild(branchInput);
	returnForm.appendChild(lookupBtn);
	returnForm.appendChild(listBtn);
	returnForm.appendChild(lookupStatus);
	returnForm.appendChild(pickerPanel);
	panel.appendChild(returnForm);
	doc.body.appendChild(panel);

	const responses = [];
	const context = {
		document: doc,
		URLSearchParams,
		WeakMap,
		WeakSet,
		Set,
		Map,
		Event: class FakeEvent {
			constructor(type, opts = {}) {
				this.type = type;
				this.bubbles = Boolean(opts.bubbles);
			}
		},
		wp: {
			a11y: {
				speak(message, politeness) {
					spoken.push([message, politeness]);
				},
			},
			i18n: {
				__: (text) => text,
				sprintf: (fmt, ...args) => {
					let i = 0;
					return fmt.replace(/%(?:\d+\$)?s/g, () => args[i++] ?? '');
				},
			},
		},
		window: null,
	};
	context.window = {
		document: doc,
		wp: context.wp,
		async fetch() {
			const next = responses.shift();
			return {
				ok: next.ok !== false,
				status: next.status ?? (next.ok === false ? 502 : 200),
				async text() {
					return JSON.stringify(next.body);
				},
				async json() {
					return next.body;
				},
			};
		},
	};
	context.window.window = context.window;

	// Run the real ran-booster-announce.js so host live-region suppression is actually exercised.
	vm.runInNewContext(announceSource, context);
	vm.runInNewContext(releaseSource, context);

	// 1. Return-to-Branch lookup error reaches wp.a11y.speak assertively (not suppressed).
	responses.push({
		ok: true,
		status: 200,
		body: {
			success: false,
			data: {
				code: 'provider_failed',
				message: 'Git provider lookup failed.',
			},
		},
	});
	doc.dispatchEvent({
		type: 'submit',
		target: returnForm,
		submitter: lookupBtn,
		preventDefault() {},
		stopPropagation() {},
	});
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(spoken.at(-1), [
		'Git provider lookup failed.',
		'assertive',
	]);

	// 2. Return-to-Branch picker error reaches wp.a11y.speak assertively (not suppressed).
	responses.push({
		ok: true,
		status: 200,
		body: {
			successful: false,
			data: { message: 'Provider unreachable for branch list.' },
		},
	});
	doc.dispatchEvent({
		type: 'submit',
		target: returnForm,
		submitter: listBtn,
		preventDefault() {},
		stopPropagation() {},
	});
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(spoken.at(-1), [
		'Provider unreachable for branch list.',
		'assertive',
	]);
});
