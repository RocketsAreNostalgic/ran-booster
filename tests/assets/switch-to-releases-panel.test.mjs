import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

function attrToDatasetKey(name) {
	return name.slice(5).replace(/-([a-z0-9])/g, (_, ch) => ch.toUpperCase());
}

function createFakeDom({
	hasSharedErrorHost = true,
	hasConfirmStep = true,
	hasKept = false,
	startsOpen = false,
	mountedDisclosure = false,
	disclosureDisabled = false,
	disclosureDescribedBy = '',
	reinstallDisabled = false,
	branchCheckDisabled = false,
	includeReadinessGuide = false,
	includeAdvancedDisclosure = false,
	includeReleaseSelect = false,
	branch = 'main',
	commit = 'a1b2c3d',
} = {}) {
	const documentListeners = [];
	const mutationObservers = [];

	class FakeClassList {
		constructor(el) {
			this.el = el;
		}
		_tokens() {
			return this.el.className
				.split(/\s+/)
				.map((t) => t.trim())
				.filter(Boolean);
		}
		contains(token) {
			return this._tokens().includes(token);
		}
		add(...tokens) {
			const set = new Set(this._tokens());
			for (const t of tokens) {
				set.add(t);
			}
			this.el.className = Array.from(set).join(' ');
		}
		remove(...tokens) {
			const set = new Set(this._tokens());
			for (const t of tokens) {
				set.delete(t);
			}
			this.el.className = Array.from(set).join(' ');
		}
		toggle(token, force) {
			const has = this.contains(token);
			const next = force === undefined ? !has : Boolean(force);
			if (next) {
				this.add(token);
			} else {
				this.remove(token);
			}
			return next;
		}
	}

	class FakeElement {
		constructor(tagName) {
			this.tagName = tagName.toUpperCase();
			this.children = [];
			this.parentNode = null;
			this.attributes = new Map();
			this.listeners = new Map();
			this.dataset = {};
			this.style = {};
			this.hidden = false;
			this.disabled = false;
			this.checked = false;
			this.open = false;
			this.type = '';
			this.name = '';
			this.value = '';
			this.href = '';
			this.id = '';
			this.className = '';
			this.classList = new FakeClassList(this);
			this._textContent = '';
			this.focused = false;
			this.tabIndex = 0;
			this.clickedCount = 0;
		}

		get textContent() {
			if (this.children.length === 0) {
				return this._textContent;
			}
			return (
				this._textContent +
				this.children.map((child) => child.textContent).join('')
			);
		}

		set textContent(value) {
			this.children = [];
			this._textContent = String(value);
		}

		setAttribute(name, value) {
			const str = String(value);
			this.attributes.set(name, str);
			if (name === 'id') {
				this.id = str;
			}
			if (name === 'class') {
				this.className = str;
			}
			if (name === 'open') {
				this.open = true;
			}
			if (name.startsWith('data-')) {
				this.dataset[attrToDatasetKey(name)] = str;
			}
		}

		getAttribute(name) {
			if (name === 'id' && this.id) {
				return this.id;
			}
			if (name === 'class' && this.className) {
				return this.className;
			}
			if (name.startsWith('data-')) {
				const key = attrToDatasetKey(name);
				if (Object.hasOwn(this.dataset, key)) {
					return this.dataset[key];
				}
			}
			return this.attributes.has(name) ? this.attributes.get(name) : null;
		}

		hasAttribute(name) {
			if (name.startsWith('data-')) {
				const key = attrToDatasetKey(name);
				if (Object.hasOwn(this.dataset, key)) {
					return true;
				}
			}
			return this.attributes.has(name);
		}

		removeAttribute(name) {
			this.attributes.delete(name);
			if (name === 'open') {
				this.open = false;
			}
			if (name.startsWith('data-')) {
				delete this.dataset[attrToDatasetKey(name)];
			}
		}

		appendChild(node) {
			if (node.tagName === '#DOCUMENT-FRAGMENT') {
				for (const child of [...node.children]) {
					this.appendChild(child);
				}
				return node;
			}
			if (node.parentNode) {
				const idx = node.parentNode.children.indexOf(node);
				if (idx !== -1) {
					node.parentNode.children.splice(idx, 1);
				}
			}
			node.parentNode = this;
			this.children.push(node);
			return node;
		}

		append(...nodes) {
			for (const node of nodes) {
				if (typeof node === 'string') {
					const text = new FakeElement('#text');
					text._textContent = node;
					this.appendChild(text);
				} else if (node) {
					this.appendChild(node);
				}
			}
		}

		replaceChildren(...nodes) {
			for (const child of [...this.children]) {
				child.parentNode = null;
			}
			this.children = [];
			this._textContent = '';
			for (const node of nodes) {
				this.appendChild(node);
			}
		}

		after(node) {
			if (!this.parentNode) {
				return;
			}
			if (node.parentNode) {
				const oldIdx = node.parentNode.children.indexOf(node);
				if (oldIdx !== -1) {
					node.parentNode.children.splice(oldIdx, 1);
				}
			}
			const idx = this.parentNode.children.indexOf(this);
			node.parentNode = this.parentNode;
			this.parentNode.children.splice(idx + 1, 0, node);
		}

		prepend(node) {
			if (node.parentNode) {
				const oldIdx = node.parentNode.children.indexOf(node);
				if (oldIdx !== -1) {
					node.parentNode.children.splice(oldIdx, 1);
				}
			}
			node.parentNode = this;
			this.children.unshift(node);
		}

		remove() {
			if (this.parentNode) {
				const idx = this.parentNode.children.indexOf(this);
				if (idx !== -1) {
					this.parentNode.children.splice(idx, 1);
				}
				this.parentNode = null;
			}
		}

		cloneNode(deep = false) {
			const clone = new FakeElement(this.tagName);
			clone.id = this.id;
			clone.className = this.className;
			clone.type = this.type;
			clone.name = this.name;
			clone.value = this.value;
			clone.href = this.href;
			clone.hidden = this.hidden;
			clone.disabled = this.disabled;
			clone.checked = this.checked;
			clone.open = this.open;
			clone._textContent = this._textContent;
			for (const [k, v] of this.attributes.entries()) {
				clone.setAttribute(k, v);
			}
			if (deep) {
				for (const child of this.children) {
					clone.appendChild(child.cloneNode(true));
				}
			}
			return clone;
		}

		addEventListener(type, fn, capture = false) {
			const list = this.listeners.get(type) || [];
			list.push({ fn, capture: Boolean(capture) });
			this.listeners.set(type, list);
		}

		dispatchEvent(event) {
			event.target = event.target || this;
			const chain = [];
			let cur = this;
			while (cur) {
				chain.unshift(cur);
				cur = cur.parentNode;
			}
			// Document capture listeners
			for (const entry of documentListeners) {
				if (entry.type === event.type && entry.capture) {
					entry.listener(event);
					if (event.immediateStopped) {
						return !event.defaultPrevented;
					}
				}
			}
			// Ancestor capture
			for (const node of chain) {
				for (const entry of node.listeners.get(event.type) || []) {
					if (entry.capture) {
						entry.fn(event);
						if (event.immediateStopped) {
							return !event.defaultPrevented;
						}
					}
				}
			}
			// Bubble
			const bubbleChain =
				event.bubbles === false ? [this] : [...chain].reverse();
			for (const node of bubbleChain) {
				for (const entry of node.listeners.get(event.type) || []) {
					if (!entry.capture) {
						entry.fn(event);
						if (event.immediateStopped) {
							return !event.defaultPrevented;
						}
					}
				}
				if (event.propagationStopped) {
					return !event.defaultPrevented;
				}
			}
			if (event.bubbles !== false && !event.propagationStopped) {
				for (const entry of documentListeners) {
					if (entry.type === event.type && !entry.capture) {
						entry.listener(event);
					}
				}
			}
			return !event.defaultPrevented;
		}

		makeEvent(type, extra = {}) {
			return {
				type,
				target: this,
				bubbles: extra.bubbles ?? true,
				defaultPrevented: false,
				propagationStopped: false,
				immediateStopped: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
				stopPropagation() {
					this.propagationStopped = true;
				},
				stopImmediatePropagation() {
					this.propagationStopped = true;
					this.immediateStopped = true;
				},
				...extra,
			};
		}

		click() {
			this.clickedCount += 1;
			if (this.hasAttribute('aria-expanded')) {
				const expanded = this.getAttribute('aria-expanded') === 'true';
				this.setAttribute('aria-expanded', expanded ? 'false' : 'true');
				notifyObservers();
			}
			return this.dispatchClick();
		}

		dispatchClick() {
			const event = this.makeEvent('click');
			this.dispatchEvent(event);
			return event;
		}

		dispatchChange() {
			const event = this.makeEvent('change');
			this.dispatchEvent(event);
			return event;
		}

		dispatchKeydown(key) {
			const event = this.makeEvent('keydown', { key });
			this.dispatchEvent(event);
			return event;
		}

		focus(options) {
			this.focused = true;
			this.focusOptions = options;
		}

		scrollIntoView(options) {
			this.scrollOptions = options;
		}

		contains(node) {
			return (
				this === node ||
				this.children.some((child) => child.contains(node))
			);
		}

		matchesSingle(selector) {
			const trimmed = selector.trim();
			if (!trimmed) {
				return false;
			}
			if (trimmed === 'details > summary') {
				return (
					this.tagName === 'SUMMARY' &&
					this.parentNode?.tagName === 'DETAILS'
				);
			}
			if (trimmed === 'details') {
				return this.tagName === 'DETAILS';
			}
			if (trimmed === 'summary') {
				return this.tagName === 'SUMMARY';
			}
			// Split tag, #id, .class, [attr], [attr="val"]
			let rest = trimmed;
			const tagMatch = rest.match(/^([a-zA-Z0-9_-]+)/);
			if (tagMatch) {
				if (this.tagName !== tagMatch[1].toUpperCase()) {
					return false;
				}
				rest = rest.slice(tagMatch[0].length);
			}
			while (rest.length > 0) {
				if (rest.startsWith(':checked')) {
					if (!this.checked) {
						return false;
					}
					rest = rest.slice(8);
				} else if (rest.startsWith('#')) {
					const m = rest.match(/^#([a-zA-Z0-9_-]+)/);
					if (!m || this.id !== m[1]) {
						return false;
					}
					rest = rest.slice(m[0].length);
				} else if (rest.startsWith('.')) {
					const m = rest.match(/^\.([a-zA-Z0-9_-]+)/);
					if (!m || !this.classList.contains(m[1])) {
						return false;
					}
					rest = rest.slice(m[0].length);
				} else if (rest.startsWith('[')) {
					const m = rest.match(
						/^\[([a-zA-Z0-9_-]+)(?:="([^"]*)")?\]/
					);
					if (!m) {
						return false;
					}
					const [, attr, expected] = m;
					if (expected === undefined) {
						if (
							!this.hasAttribute(attr) &&
							!(attr === 'name' && this.name) &&
							!(attr === 'type' && this.type)
						) {
							return false;
						}
					} else {
						let actual;
						if (attr === 'name') {
							actual = this.name;
						} else if (attr === 'type') {
							actual = this.type;
						} else {
							actual = this.getAttribute(attr);
						}
						if (actual !== expected) {
							return false;
						}
					}
					rest = rest.slice(m[0].length);
				} else {
					return false;
				}
			}
			return true;
		}

		matches(selector) {
			return selector.split(',').some((part) => this.matchesSingle(part));
		}

		closest(selector) {
			let cur = this;
			while (cur) {
				if (cur.matches(selector)) {
					return cur;
				}
				cur = cur.parentNode;
			}
			return null;
		}

		findAll(predicate) {
			const out = [];
			for (const child of this.children) {
				if (predicate(child)) {
					out.push(child);
				}
				out.push(...child.findAll(predicate));
			}
			return out;
		}

		querySelector(selector) {
			return this.querySelectorAll(selector)[0] || null;
		}

		querySelectorAll(selector) {
			return this.findAll((el) => el.matches(selector));
		}
	}

	function notifyObservers() {
		for (const obs of mutationObservers) {
			obs.callback([]);
		}
	}

	const doc = {
		readyState: 'complete',
		documentElement: new FakeElement('html'),
		body: new FakeElement('body'),
		sharedErrorHost: null,
		createElement(tag) {
			return new FakeElement(tag);
		},
		createElementNS(_ns, tag) {
			return new FakeElement(tag);
		},
		createDocumentFragment() {
			return new FakeElement('#document-fragment');
		},
		createTextNode(text) {
			const node = new FakeElement('#text');
			node._textContent = String(text);
			return node;
		},
		getElementById(id) {
			return doc.body.findAll((el) => el.id === id)[0] || null;
		},
		querySelector(selector) {
			return doc.body.querySelector(selector);
		},
		querySelectorAll(selector) {
			return doc.body.querySelectorAll(selector);
		},
		addEventListener(type, listener, capture = false) {
			documentListeners.push({
				type,
				listener,
				capture: Boolean(capture),
			});
		},
		dispatchDocumentEvent(type, detail = {}) {
			const event = {
				type,
				detail,
				target: doc.body,
				defaultPrevented: false,
				propagationStopped: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
				stopPropagation() {
					this.propagationStopped = true;
				},
			};
			for (const entry of documentListeners) {
				if (entry.type === type) {
					entry.listener(event);
				}
			}
			return event;
		},
	};
	doc.documentElement.appendChild(doc.body);

	if (hasSharedErrorHost) {
		const errorHost = new FakeElement('div');
		errorHost.id = 'ran-booster-package-mutation-error';
		errorHost.hidden = true;
		const content = new FakeElement('div');
		content.className =
			'ran-wp-ui-text is-body-md ran-wp-ui-notice__description';
		content.setAttribute('data-ran-booster-ui-notice-content', '');
		const primary = new FakeElement('p');
		primary.setAttribute('data-ran-booster-ui-notice-primary', '');
		content.appendChild(primary);
		errorHost.appendChild(content);
		const actions = new FakeElement('div');
		actions.className = 'ran-wp-ui-notice__actions';
		actions.setAttribute('data-ran-booster-ui-notice-actions', '');
		actions.hidden = true;
		errorHost.appendChild(actions);
		doc.body.appendChild(errorHost);
		doc.sharedErrorHost = errorHost;
	}

	// Branch edit stack: Switch to releases disclosure + Branch readiness + Footer Reinstall
	const disclosureHost = new FakeElement('div');
	disclosureHost.setAttribute(
		'data-ran-booster-ui-disclosure',
		'package-switch-to-releases'
	);
	disclosureHost.setAttribute(
		'data-ran-booster-ui-disclosure-density',
		'compact'
	);
	if (disclosureDisabled) {
		disclosureHost.setAttribute(
			'data-ran-booster-disclosure-disabled',
			'true'
		);
	}
	if (disclosureDescribedBy) {
		disclosureHost.setAttribute(
			'data-ran-booster-disclosure-describedby',
			disclosureDescribedBy
		);
	}

	let details = null;
	let trigger = null;
	const summaryMeta = new FakeElement('small');
	summaryMeta.id = 'ran-booster-switch-to-releases-status';
	summaryMeta.setAttribute('data-ran-booster-switch-releases-meta', '');
	summaryMeta.hidden = !hasKept;
	if (hasKept) {
		summaryMeta.textContent = '7 of 8 ready · checked Dec 2, 2026';
	}

	const disclosureBody = new FakeElement('div');
	disclosureBody.setAttribute('data-ran-booster-ui-disclosure-content', '');

	if (mountedDisclosure) {
		trigger = new FakeElement('div');
		trigger.setAttribute('role', 'button');
		trigger.setAttribute('aria-expanded', startsOpen ? 'true' : 'false');
		trigger.appendChild(summaryMeta);
		disclosureHost.appendChild(trigger);
		disclosureHost.appendChild(disclosureBody);
	} else {
		details = new FakeElement('details');
		details.id = 'ran-booster-switch-to-releases';
		details.setAttribute('data-ran-booster-ui-disclosure-fallback', '');
		details.open = startsOpen;
		if (startsOpen) {
			details.setAttribute('open', '');
		}
		trigger = new FakeElement('summary');
		trigger.appendChild(summaryMeta);
		details.appendChild(trigger);
		details.appendChild(disclosureBody);
		disclosureHost.appendChild(details);
	}

	const panel = new FakeElement('div');
	panel.className = 'ran-booster-switch-to-releases';
	panel.setAttribute('data-ran-booster-switch-to-releases-panel', '');
	panel.setAttribute(
		'data-ran-booster-switch-releases-has-kept',
		hasKept ? '1' : '0'
	);
	panel.setAttribute('data-ran-booster-switch-base-blocked', '0');
	panel.setAttribute('data-ran-booster-switch-type', 'plugin');
	panel.setAttribute(
		'data-ran-booster-switch-identifier',
		'example/example.php'
	);
	panel.setAttribute('data-ran-booster-switch-revision', '3');
	panel.setAttribute(
		'data-ran-booster-switch-check-url',
		'/wp-admin/admin-ajax.php'
	);
	panel.setAttribute(
		'data-ran-booster-switch-check-action',
		'ran_booster_release_switch_check'
	);
	panel.setAttribute(
		'data-ran-booster-switch-check-nonces',
		JSON.stringify({ stable: 'chk-stable', prerelease: 'chk-preview' })
	);
	if (branch) {
		panel.setAttribute('data-ran-booster-switch-branch', branch);
	}
	if (commit) {
		panel.setAttribute('data-ran-booster-switch-commit', commit);
	}

	const checkStep = new FakeElement('div');
	checkStep.setAttribute('data-ran-booster-switch-releases-step', 'check');

	const checkNotice = new FakeElement('div');
	checkNotice.setAttribute('data-ran-booster-switch-check-notice', '');
	checkNotice.hidden = true;
	const checkNoticeMsg = new FakeElement('p');
	checkNoticeMsg.setAttribute(
		'data-ran-booster-switch-check-notice-message',
		''
	);
	checkNotice.appendChild(checkNoticeMsg);
	checkStep.appendChild(checkNotice);

	const form = new FakeElement('form');
	form.id = 'ran-booster-release-track-form';
	form.className = 'ran-booster-release-switch-form';
	form.setAttribute(
		'data-ran-booster-switch-preflight-url',
		'/wp-admin/admin-ajax.php'
	);
	form.setAttribute(
		'data-ran-booster-switch-preflight-action',
		'ran_booster_release_switch_preflight'
	);
	form.setAttribute(
		'data-ran-booster-switch-preflight-nonces',
		JSON.stringify({ stable: 'pf-stable', prerelease: 'pf-preview' })
	);
	for (const [name, value] of [
		['expected_type', 'plugin'],
		['expected_identifier', 'example/example.php'],
		['expected_source_revision', '3'],
	]) {
		const hidden = new FakeElement('input');
		hidden.type = 'hidden';
		hidden.name = name;
		hidden.value = value;
		form.appendChild(hidden);
	}
	const switchRow = new FakeElement('div');
	switchRow.className = 'ran-booster-settings__switch-row';
	const channelToggle = new FakeElement('input');
	channelToggle.id = 'ran-booster-release-channel';
	channelToggle.type = 'checkbox';
	channelToggle.name = 'release_channel';
	channelToggle.value = 'prerelease';
	channelToggle.checked = false;
	channelToggle.setAttribute('data-ran-booster-release-channel', '');
	switchRow.appendChild(channelToggle);
	const channelToggleBadge = new FakeElement('span');
	channelToggleBadge.className =
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent';
	channelToggleBadge.textContent = 'Off';
	channelToggleBadge.setAttribute('data-ran-booster-badge', '');
	channelToggleBadge.setAttribute('data-ran-booster-badge-intent', 'none');
	channelToggleBadge.setAttribute('data-ran-booster-toggle-status', '');
	channelToggleBadge.setAttribute('role', 'status');
	switchRow.appendChild(channelToggleBadge);
	form.appendChild(switchRow);
	checkStep.appendChild(form);

	let releaseField = null;
	let releaseSelect = null;
	let releaseMessage = null;
	if (includeReleaseSelect) {
		releaseField = new FakeElement('div');
		releaseField.setAttribute('data-ran-booster-switch-release-field', '');
		releaseField.setAttribute(
			'data-ran-booster-switch-list-url',
			'/wp-admin/admin-ajax.php'
		);
		releaseField.setAttribute(
			'data-ran-booster-switch-list-nonces',
			JSON.stringify({
				stable: 'list-stable',
				prerelease: 'list-preview',
			})
		);
		releaseField.hidden = true;
		releaseSelect = new FakeElement('select');
		releaseSelect.id = 'ran-booster-switch-release-select';
		releaseSelect.disabled = true;
		releaseSelect.setAttribute(
			'data-ran-booster-switch-release-select',
			''
		);
		releaseMessage = new FakeElement('p');
		releaseMessage.hidden = true;
		releaseMessage.setAttribute(
			'data-ran-booster-switch-release-message',
			''
		);
		releaseField.append(releaseSelect, releaseMessage);
		checkStep.appendChild(releaseField);
	}

	const gateList = new FakeElement('ul');
	gateList.setAttribute('data-ran-booster-switch-readiness-list', '');
	checkStep.appendChild(gateList);

	const failNotice = new FakeElement('div');
	failNotice.setAttribute('role', 'alert');
	failNotice.setAttribute('data-ran-booster-switch-fail-notice', '');
	failNotice.hidden = true;
	failNotice.setAttribute('hidden', '');
	const failNoticeMsg = new FakeElement('p');
	failNoticeMsg.setAttribute(
		'data-ran-booster-switch-fail-notice-message',
		''
	);
	failNotice.appendChild(failNoticeMsg);
	checkStep.appendChild(failNotice);

	let advancedDisclosureHost = null;
	let advancedDisclosureDetails = null;
	let advancedDisclosureTrigger = null;
	if (includeAdvancedDisclosure) {
		advancedDisclosureHost = new FakeElement('div');
		advancedDisclosureHost.setAttribute(
			'data-ran-booster-ui-disclosure',
			'package-switch-advanced-release'
		);
		if (mountedDisclosure) {
			advancedDisclosureTrigger = new FakeElement('div');
			advancedDisclosureTrigger.setAttribute('role', 'button');
			advancedDisclosureTrigger.setAttribute('aria-expanded', 'false');
			advancedDisclosureTrigger.textContent = 'Advanced: release track';
			advancedDisclosureHost.appendChild(advancedDisclosureTrigger);
		} else {
			advancedDisclosureDetails = new FakeElement('details');
			advancedDisclosureDetails.setAttribute(
				'data-ran-booster-ui-disclosure-fallback',
				''
			);
			advancedDisclosureTrigger = new FakeElement('summary');
			advancedDisclosureTrigger.textContent = 'Advanced: release track';
			advancedDisclosureDetails.appendChild(advancedDisclosureTrigger);
			advancedDisclosureHost.appendChild(advancedDisclosureDetails);
		}
		checkStep.appendChild(advancedDisclosureHost);
	}

	const checkForm = new FakeElement('form');
	checkForm.setAttribute('data-ran-booster-switch-check-form', '');
	const checkChannelInput = new FakeElement('input');
	checkChannelInput.type = 'hidden';
	checkChannelInput.name = 'release_channel';
	checkChannelInput.value = 'stable';
	checkChannelInput.setAttribute('data-ran-booster-switch-check-channel', '');
	checkForm.appendChild(checkChannelInput);
	const checkNonceInput = new FakeElement('input');
	checkNonceInput.type = 'hidden';
	checkNonceInput.name = '_wpnonce';
	checkNonceInput.value = 'chk-stable';
	checkForm.appendChild(checkNonceInput);
	const recheckButton = new FakeElement('button');
	recheckButton.type = 'submit';
	recheckButton.setAttribute('data-ran-booster-switch-recheck', '');
	recheckButton.setAttribute('data-ran-booster-busy-label', 'Checking…');
	recheckButton.setAttribute(
		'data-ran-booster-busy-message',
		'Checking published releases and readiness.'
	);
	recheckButton.textContent = hasKept ? 'Recheck' : 'Check';
	checkForm.appendChild(recheckButton);
	checkStep.appendChild(checkForm);

	const checkedRelease = new FakeElement('span');
	checkedRelease.setAttribute('data-ran-booster-switch-checked-release', '');
	checkedRelease.hidden = true;
	checkStep.appendChild(checkedRelease);

	const checkedTime = new FakeElement('span');
	checkedTime.setAttribute('data-ran-booster-switch-checked-time', '');
	checkedTime.hidden = true;
	checkStep.appendChild(checkedTime);

	const checkStatus = new FakeElement('span');
	checkStatus.setAttribute('data-ran-booster-switch-check-status', '');
	checkStep.appendChild(checkStatus);

	const useReleasesWrap = new FakeElement('span');
	useReleasesWrap.className = 'ran-booster-reason-tooltip';
	const submitButton = new FakeElement('button');
	submitButton.type = 'submit';
	submitButton.form = form;
	submitButton.setAttribute('form', 'ran-booster-release-track-form');
	submitButton.setAttribute('data-ran-booster-use-releases', '');
	submitButton.setAttribute('data-ran-booster-use-releases-ready', 'true');
	submitButton.setAttribute('aria-disabled', 'false');
	submitButton.textContent = 'Use releases';
	const useReleasesReason = new FakeElement('span');
	useReleasesReason.id = 'ran-booster-release-use-releases-reason';
	useReleasesReason.setAttribute('role', 'tooltip');
	useReleasesReason.hidden = true;
	useReleasesReason.textContent = 'Available once the readiness checks pass.';
	useReleasesWrap.append(submitButton, useReleasesReason);

	const cancelLink = new FakeElement('a');
	cancelLink.href = '#ran-booster-advanced-source-settings';
	cancelLink.setAttribute('data-ran-booster-switch-releases-cancel', '');
	cancelLink.textContent = 'Cancel';

	const guideButton = new FakeElement('button');
	guideButton.type = 'button';
	guideButton.setAttribute(
		'data-ran-booster-release-setup-guide-open',
		'switch_panel'
	);
	guideButton.textContent = 'Release setup guide';

	const guideSource = new FakeElement('div');
	guideSource.className = 'ran-booster-release-setup-guide hide-if-js';
	guideSource.setAttribute('data-ran-booster-release-setup-guide-source', '');
	const guideDetails = new FakeElement('details');
	const guideContent = new FakeElement('div');
	guideContent.setAttribute(
		'data-ran-booster-release-setup-guide-content',
		''
	);
	guideContent.textContent = 'name: Build and release';
	guideDetails.appendChild(guideContent);
	guideSource.appendChild(guideDetails);

	checkStep.append(useReleasesWrap, cancelLink, guideButton, guideSource);
	panel.appendChild(checkStep);

	let confirmStep = null;
	if (hasConfirmStep) {
		confirmStep = new FakeElement('div');
		confirmStep.setAttribute(
			'data-ran-booster-switch-releases-step',
			'confirm'
		);
		confirmStep.hidden = true;
		panel.appendChild(confirmStep);
	}
	disclosureBody.appendChild(panel);
	doc.body.appendChild(disclosureHost);

	// Branch controls locked when Switch to releases is open
	const reinstallForm = new FakeElement('form');
	const reinstallWrap = new FakeElement('span');
	reinstallWrap.className = 'ran-booster-reason-tooltip';
	const reinstallButton = new FakeElement('button');
	reinstallButton.type = 'submit';
	reinstallButton.setAttribute('data-ran-booster-settings-reinstall', '');
	reinstallButton.disabled = reinstallDisabled;
	reinstallButton.setAttribute(
		'aria-disabled',
		reinstallDisabled ? 'true' : 'false'
	);
	const reinstallReason = new FakeElement('span');
	reinstallReason.id = 'ran-booster-reinstall-reason';
	reinstallReason.setAttribute('role', 'tooltip');
	reinstallReason.hidden = true;
	reinstallWrap.append(reinstallButton, reinstallReason);
	reinstallForm.appendChild(reinstallWrap);
	doc.body.appendChild(reinstallForm);

	const branchCheckForm = new FakeElement('form');
	const branchCheckButton = new FakeElement('button');
	branchCheckButton.id = 'ran-booster-branch-readiness-check';
	branchCheckButton.type = 'submit';
	branchCheckButton.disabled = branchCheckDisabled;
	branchCheckButton.setAttribute(
		'aria-disabled',
		branchCheckDisabled ? 'true' : 'false'
	);
	branchCheckForm.appendChild(branchCheckButton);
	doc.body.appendChild(branchCheckForm);

	let readinessGuideButton = null;
	let readinessGuideSource = null;
	let readinessGuideDetails = null;
	let readinessGuideContent = null;
	if (includeReadinessGuide) {
		const readinessBody = new FakeElement('div');
		readinessBody.className = 'ran-booster-readiness-disclosure__body';
		readinessGuideButton = new FakeElement('button');
		readinessGuideButton.type = 'button';
		readinessGuideButton.setAttribute(
			'data-ran-booster-release-setup-guide-open',
			'readiness'
		);
		readinessGuideButton.textContent = 'Release setup guide';
		readinessGuideSource = new FakeElement('div');
		readinessGuideSource.className =
			'ran-booster-release-setup-guide hide-if-js';
		readinessGuideSource.setAttribute(
			'data-ran-booster-release-setup-guide-source',
			''
		);
		readinessGuideDetails = new FakeElement('details');
		readinessGuideContent = new FakeElement('div');
		readinessGuideContent.setAttribute(
			'data-ran-booster-release-setup-guide-content',
			''
		);
		readinessGuideContent.textContent = 'Readiness workflow YAML';
		readinessGuideDetails.appendChild(readinessGuideContent);
		readinessGuideSource.appendChild(readinessGuideDetails);
		readinessBody.append(readinessGuideButton, readinessGuideSource);
		doc.body.appendChild(readinessBody);
	}

	return {
		doc,
		disclosureHost,
		details,
		trigger,
		summaryMeta,
		panel,
		checkStep,
		confirmStep,
		checkNotice,
		checkNoticeMsg,
		failNotice,
		failNoticeMsg,
		advancedDisclosureHost,
		advancedDisclosureDetails,
		advancedDisclosureTrigger,
		gateList,
		checkForm,
		checkChannelInput,
		checkNonceInput,
		recheckButton,
		checkedRelease,
		checkedTime,
		checkStatus,
		form,
		releaseField,
		releaseSelect,
		releaseMessage,
		channelToggle,
		channelToggleBadge,
		submitButton,
		useReleasesWrap,
		useReleasesReason,
		cancelLink,
		guideButton,
		guideSource,
		guideDetails,
		guideContent,
		reinstallForm,
		reinstallWrap,
		reinstallButton,
		reinstallReason,
		branchCheckForm,
		branchCheckButton,
		readinessGuideButton,
		readinessGuideSource,
		readinessGuideDetails,
		readinessGuideContent,
		documentListeners,
		notifyObservers,
	};
}

// The shared Dialog keeps the content where it is in these fake documents:
// the confirmation stays inside the hidden Step 2 host the switch parks it in.
function fakeSwitchDialog(dialogs) {
	return (trigger, content, options) => {
		const handle = {
			trigger,
			content,
			options,
			isOpen: true,
			torndown: false,
			close() {
				if (!handle.isOpen) {
					return;
				}
				handle.isOpen = false;
				options.onClose?.();
			},
			// Escape, the close icon or an outside press.
			dismiss() {
				if (options.canClose?.() !== false) {
					handle.close();
				}
			},
			teardown() {
				handle.torndown = true;
				handle.close();
			},
		};
		dialogs.push(handle);
		return handle;
	};
}

function checkConsents(root) {
	for (const box of root.querySelectorAll(
		'[data-ran-booster-switch-consent]'
	)) {
		box.checked = true;
		box.dispatchChange();
	}
}

function bootSwitchRuntime(options = {}) {
	const {
		fetchImpl,
		noticeCreateImpl = null,
		feedback = undefined,
		ranBoosterBadge = undefined,
		domOptions = {},
	} = options;
	const dialogs = [];
	const openDialogImpl =
		'openDialogImpl' in options
			? options.openDialogImpl
			: fakeSwitchDialog(dialogs);
	const dom = createFakeDom(domOptions);
	const historyReplaced = [];
	const windowListeners = new Map();
	const win = {
		addEventListener(type, listener) {
			const list = windowListeners.get(type) || [];
			list.push(listener);
			windowListeners.set(type, list);
		},
		dispatchWindowEvent(type, event = {}) {
			(windowListeners.get(type) || []).forEach((listener) =>
				listener({ type, ...event })
			);
		},
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			origin: 'https://example.test',
		},
		history: {
			state: null,
			replaceState(_state, _title, url) {
				historyReplaced.push(String(url));
			},
		},
		wp: {
			i18n: {
				__(text) {
					return text;
				},
				_n(single, plural, count) {
					return count === 1 ? single : plural;
				},
				sprintf(format, ...args) {
					let out = format.replace(/%(\d+)\$[sd]/g, (_, idx) =>
						String(args[Number(idx) - 1] ?? '')
					);
					let i = 0;
					out = out.replace(/%[sd]/g, () => String(args[i++] ?? ''));
					return out;
				},
			},
		},
		fetch: fetchImpl,
		ranBoosterOpenDialog: openDialogImpl,
		ranBoosterNotice: {
			create:
				noticeCreateImpl ||
				function (intent, { className = '' } = {}) {
					const host = dom.doc.createElement('div');
					host.className =
						`notice notice-${intent} inline ran-wp-ui-notice ran-wp-ui-box-sizing is-${intent}` +
						(className ? ` ${className}` : '');
					host.setAttribute('data-ran-booster-ui-notice', '');
					host.setAttribute(
						'data-ran-booster-ui-notice-intent',
						intent
					);
					const content = dom.doc.createElement('div');
					content.className = 'ran-wp-ui-notice__description';
					content.setAttribute(
						'data-ran-booster-ui-notice-content',
						''
					);
					host.appendChild(content);
					return { host, content };
				},
		},
		ranBoosterFeedback: feedback,
		ranBoosterBadge,
		MutationObserver: class {
			constructor(cb) {
				this.cb = cb;
				dom.mutationCallbacks = dom.mutationCallbacks || [];
				dom.mutationCallbacks.push(cb);
			}
			observe() {}
			disconnect() {}
		},
	};

	const triggerMutations = () => {
		for (const cb of dom.mutationCallbacks || []) {
			cb([]);
		}
	};

	const context = {
		window: win,
		document: dom.doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		WeakSet,
		Set,
		JSON,
		setTimeout,
		CustomEvent: class {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
			}
		},
	};
	vm.runInNewContext(source, context);

	const submitEntries = dom.documentListeners.filter(
		(entry) => entry.type === 'submit' && entry.capture === true
	);
	assert.ok(
		submitEntries.length > 0,
		'Expected capture-phase submit handlers.'
	);

	async function triggerFormSubmit(targetForm, submitter = null) {
		const event = {
			type: 'submit',
			target: targetForm,
			submitter,
			defaultPrevented: false,
			propagationStopped: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			stopPropagation() {
				this.propagationStopped = true;
			},
		};
		for (const entry of submitEntries) {
			await entry.listener(event);
		}
		return event;
	}

	async function triggerSubmit(submitter = dom.submitButton) {
		return triggerFormSubmit(dom.form, submitter);
	}

	function openDisclosure() {
		if (dom.details) {
			dom.details.open = true;
			dom.details.setAttribute('open', '');
			dom.details.dispatchEvent(
				dom.details.makeEvent('toggle', { bubbles: false })
			);
		} else {
			dom.trigger.setAttribute('aria-expanded', 'true');
		}
		triggerMutations();
	}

	function closeDisclosure() {
		if (dom.details) {
			dom.details.open = false;
			dom.details.removeAttribute('open');
			dom.details.dispatchEvent(
				dom.details.makeEvent('toggle', { bubbles: false })
			);
		} else {
			dom.trigger.setAttribute('aria-expanded', 'false');
		}
		triggerMutations();
	}

	return {
		...dom,
		win,
		dialogs,
		historyReplaced,
		triggerSubmit,
		triggerFormSubmit,
		triggerMutations,
		openDisclosure,
		closeDisclosure,
	};
}

function sampleEightGates(ready = true) {
	return [
		{
			key: 'repository_access',
			label: 'Repository access',
			state: 'is-ok',
			message: 'Connected to example/example.',
			fix_url: null,
			fix_label: null,
		},
		{
			key: 'installed_identity',
			label: 'Installed identity and Update URI',
			state: 'is-ok',
			message: 'Matches the configured repository.',
			fix_url: null,
			fix_label: null,
		},
		{
			key: 'published_releases',
			label: 'Repository has published releases',
			state: ready ? 'is-ok' : 'is-error',
			message: ready
				? 'Found release v1.6.0.'
				: 'No published releases found.',
			fix_url: null,
			fix_label: null,
		},
		{
			key: 'release_zip',
			label: 'Release has a valid ZIP asset',
			state: ready ? 'is-ok' : 'is-pending',
			message: ready
				? 'Valid ZIP asset attached.'
				: 'Checked once a published release exists.',
			fix_url: null,
			fix_label: null,
		},
		{
			key: 'zip_structure',
			label: 'ZIP matches package structure',
			state: ready ? 'is-ok' : 'is-pending',
			message: ready
				? 'Package directory matches.'
				: 'Checked once a valid ZIP asset exists.',
			fix_url: null,
			fix_label: null,
		},
		{
			key: 'package_header',
			label: 'Package header matches',
			state: ready ? 'is-ok' : 'is-pending',
			message: ready
				? 'Header matches installed package.'
				: 'Checked once ZIP structure passes.',
			fix_url: null,
			fix_label: null,
		},
		{
			key: 'version_matches_tag',
			label: 'Version header matches tag',
			state: ready ? 'is-ok' : 'is-pending',
			message: ready
				? 'Version 1.6.0 matches v1.6.0.'
				: 'Checked once package header passes.',
			fix_url: null,
			fix_label: null,
		},
		{
			key: 'site_compatibility',
			label: 'Compatible with this site',
			state: ready ? 'is-ok' : 'is-pending',
			message: ready
				? 'Compatible with WordPress and PHP.'
				: 'Checked once version header matches.',
			fix_url: null,
			fix_label: null,
		},
	];
}

// ============================================================================
// Migrated behavioral assertions from retired release-switch-dialog.test.mjs
// ============================================================================

test('newer release preflight opens the final confirmation in the shared Dialog and submits signed fields', async () => {
	const fetchCalls = [];
	const events = [];

	const env = bootSwitchRuntime({
		async fetchImpl(url, init) {
			fetchCalls.push({ url, init });
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '1.5.0-dev',
							release_version: '1.6.0',
							fallback_message:
								'Release 1.7.0 was skipped. The published package is missing its WordPress version header.',
							release_identity: '101',
							release_tag: 'v1.6.0',
							confirmed_release_nonce: 'candidate-nonce',
							version_relationship: 'newer',
						},
					};
				},
			};
		},
	});

	env.form.requestSubmit = function (submitter) {
		events.push('requestSubmit:' + (submitter === env.submitButton));
		assert.equal(env.form.dataset.ranBoosterSwitchConfirmed, '1');
		assert.equal(
			env.form.querySelector(
				'input[type="hidden"][name="confirm_switch"]'
			)?.value,
			'1'
		);
		assert.equal(
			env.form.querySelector(
				'input[type="hidden"][name="confirm_older_release"]'
			),
			null
		);
	};

	const submitEvent = await env.triggerSubmit();
	assert.equal(submitEvent.defaultPrevented, true);
	assert.equal(submitEvent.propagationStopped, true);
	assert.equal(env.dialogs.length, 1);
	const [dialog] = env.dialogs;
	assert.equal(dialog.trigger, env.submitButton);
	assert.equal(dialog.options.title, 'Switch to releases?');
	assert.equal(dialog.options.disablePointerDismissal, true);
	assert.equal(dialog.content.parentNode, env.confirmStep);
	assert.equal(dialog.options.footer.parentNode, env.confirmStep);
	assert.equal(fetchCalls.length, 1);
	assert.equal(fetchCalls[0].url, '/wp-admin/admin-ajax.php');
	const params = new URLSearchParams(fetchCalls[0].init.body);
	assert.equal(params.get('action'), 'ran_booster_release_switch_preflight');
	assert.equal(params.get('release_channel'), 'stable');
	assert.equal(params.get('_wpnonce'), 'pf-stable');

	assert.equal(env.checkStep.hidden, false, 'Step 1 stays in the card.');
	assert.equal(env.confirmStep.hidden, true, 'The card does not change.');
	assert.match(
		env.confirmStep.textContent,
		/Installed: 1\.5\.0-dev\. Latest eligible release: 1\.6\.0\./
	);
	assert.match(
		env.confirmStep.textContent,
		/Updates will be set to Manual\./
	);
	assert.doesNotMatch(
		env.confirmStep.textContent,
		/roll back database changes|database backup/
	);
	const notices = env.confirmStep.querySelectorAll(
		'[data-ran-booster-switch-notice]'
	);
	assert.equal(
		notices.length,
		1,
		'One warning notice for the skipped release.'
	);
	assert.equal(
		notices[0].getAttribute('data-ran-booster-ui-notice-intent'),
		'warning'
	);
	assert.equal(
		notices[0].textContent,
		'Release 1.7.0 was skipped. The published package is missing its WordPress version header.'
	);

	const confirmBtn = env.confirmStep.querySelector(
		'[data-ran-booster-switch-confirm]'
	);
	assert.ok(confirmBtn);
	assert.equal(confirmBtn.textContent, 'Upgrade to 1.6.0 (latest)');
	assert.equal(confirmBtn.disabled, true, 'Gated by its consent box.');
	const consent = env.confirmStep.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	assert.match(
		consent.parentNode.textContent,
		/I understand this will immediately replace the installed files with the release build\. Updates will be set to Manual\./
	);
	confirmBtn.dispatchClick();
	assert.deepEqual(events, [], 'An unchecked switch does nothing.');
	consent.checked = true;
	consent.dispatchEvent(consent.makeEvent('change'));
	assert.equal(confirmBtn.disabled, false);
	confirmBtn.dispatchClick();
	assert.deepEqual(events, ['requestSubmit:true']);
	assert.equal(confirmBtn.disabled, false, 'Progress keeps it focusable.');
	assert.equal(confirmBtn.getAttribute('aria-busy'), 'true');
	dialog.dismiss();
	assert.equal(dialog.isOpen, true, 'A submitting switch stays open.');
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_release_identity"]'
		).value,
		'101'
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_release_version"]'
		).value,
		'1.6.0'
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="confirmed_release_nonce"]'
		).value,
		'candidate-nonce'
	);

	// Subsequent confirmed submit bypasses capture handler.
	const secondEvent = await env.triggerSubmit();
	assert.equal(secondEvent.defaultPrevented, false);
});

test('same version combines its warning into one notice gated by one consent box', async () => {
	const env = bootSwitchRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '1.5.0-dev',
							release_version: '1.5.0',
							release_identity: '101',
							release_tag: 'v1.5.0',
							confirmed_release_nonce: 'candidate-nonce',
							version_relationship: 'same',
						},
					};
				},
			};
		},
	});

	await env.triggerSubmit();
	const notices = env.confirmStep.querySelectorAll(
		'[data-ran-booster-switch-notice]'
	);
	assert.equal(notices.length, 1);
	assert.equal(
		notices[0].getAttribute('data-ran-booster-ui-notice-intent'),
		'info'
	);
	assert.equal(
		notices[0].textContent,
		'Same version: this replaces the installed files with the release.'
	);
	const consents = env.confirmStep.querySelectorAll(
		'[data-ran-booster-switch-consent]'
	);
	assert.equal(consents.length, 1);
	const confirmBtn = env.confirmStep.querySelector(
		'[data-ran-booster-switch-confirm]'
	);
	assert.equal(confirmBtn.disabled, true);
	consents[0].checked = true;
	consents[0].dispatchChange();
	assert.equal(confirmBtn.disabled, false);
	assert.equal(confirmBtn.textContent, 'Install the 1.5.0 release');
});

test('older release disables confirm until consent checkbox is checked and sends signed older tokens', async () => {
	let submittedFields = null;
	const env = bootSwitchRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '2.0.0',
							release_version: '1.9.0',
							release_identity: '101',
							release_tag: 'v1.9.0',
							confirmed_release_nonce: 'candidate-nonce',
							version_relationship: 'older',
							channel: 'prerelease',
						},
					};
				},
			};
		},
	});
	env.channelToggle.checked = true;
	env.form.requestSubmit = function () {
		const val = (name) =>
			env.form.querySelector('input[type="hidden"][name="' + name + '"]')
				?.value ?? null;
		submittedFields = {
			confirm_older_release: val('confirm_older_release'),
			identity: val('confirmed_release_identity'),
			tag: val('confirmed_release_tag'),
			nonce: val('confirmed_release_nonce'),
			version: val('confirmed_release_version'),
			older: val('confirmed_release_older'),
		};
	};

	await env.triggerSubmit();
	assert.match(
		env.confirmStep.textContent,
		/This release is older than what's installed\./
	);
	assert.match(
		env.confirmStep.textContent,
		/cannot roll back database changes/
	);
	assert.match(env.confirmStep.textContent, /recent database backup/);
	assert.match(
		env.confirmStep.textContent,
		/I understand this will immediately replace the installed files with the older release, Updates will be set to Manual, and the database won't be rolled back\./
	);
	const confirmBtn = env.confirmStep.querySelector(
		'[data-ran-booster-switch-confirm]'
	);
	assert.equal(confirmBtn.disabled, true);
	confirmBtn.dispatchClick();
	assert.equal(submittedFields, null);

	const checkbox = env.confirmStep.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	assert.ok(checkbox);
	assert.equal(
		env.confirmStep.querySelectorAll('[data-ran-booster-switch-notice]')
			.length,
		1
	);
	checkbox.checked = true;
	checkbox.dispatchChange();
	assert.equal(confirmBtn.disabled, false);
	confirmBtn.dispatchClick();
	assert.deepEqual(submittedFields, {
		confirm_older_release: '1',
		identity: '101',
		tag: 'v1.9.0',
		nonce: 'candidate-nonce',
		version: '1.9.0',
		older: '1',
	});
});

test('older release fails closed without identity/tag/nonce and does not show Step 2', async () => {
	const env = bootSwitchRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '2.0.0',
							release_version: '1.9.0',
							version_relationship: 'older',
							channel: 'stable',
						},
					};
				},
			};
		},
	});

	await env.triggerSubmit();
	assert.equal(env.confirmStep.hidden, true);
	assert.equal(env.doc.sharedErrorHost.hidden, false);
	assert.match(
		env.doc.sharedErrorHost.textContent,
		/Published releases could not be checked\./
	);
});

test('track control locks during pending preflight, restores afterwards, and discards mismatched responses', async () => {
	let resolveFetch;
	const env = bootSwitchRuntime({
		fetchImpl() {
			return new Promise((resolve) => {
				resolveFetch = resolve;
			});
		},
	});

	const pending = env.triggerSubmit();
	assert.equal(env.channelToggle.disabled, true);

	env.channelToggle.checked = true;
	resolveFetch({
		ok: true,
		async json() {
			return {
				successful: true,
				code: 'ready',
				data: {
					installed_version: '1.0.0',
					release_version: '2.0.0',
					release_identity: '101',
					release_tag: 'v2.0.0',
					confirmed_release_nonce: 'nonce',
					version_relationship: 'newer',
					channel: 'stable',
				},
			};
		},
	});
	await pending;
	assert.equal(env.channelToggle.disabled, false);
	assert.equal(env.confirmStep.hidden, true);
});

test('Dialog Cancel closes it without submitting, keeps the card open, and clears stale confirmation fields', async () => {
	let submitted = 0;
	const env = bootSwitchRuntime({
		domOptions: { startsOpen: true, hasKept: true },
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '1.0.0',
							release_version: '2.0.0',
							release_identity: '101',
							release_tag: 'v2.0.0',
							confirmed_release_nonce: 'candidate-nonce',
							version_relationship: 'newer',
						},
					};
				},
			};
		},
	});
	env.form.requestSubmit = function () {
		submitted += 1;
	};

	await env.triggerSubmit();
	assert.equal(env.confirmStep.hidden, true);
	const [dialog] = env.dialogs;
	const cancelBtn = env.confirmStep.querySelector(
		'[data-ran-booster-switch-dialog-cancel]'
	);
	assert.ok(cancelBtn);
	cancelBtn.dispatchClick();

	assert.equal(dialog.isOpen, false);
	assert.equal(env.details.open, true, 'The card stays as it was.');
	assert.equal(env.confirmStep.hidden, true);
	assert.equal(env.confirmStep.children.length, 0);
	assert.equal(env.checkStep.hidden, false);
	assert.equal(submitted, 0);
	assert.equal(
		env.form.querySelector('input[type="hidden"][name="confirm_switch"]'),
		null
	);
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="switch_release_choice"]'
		),
		null
	);
});

test('missing shared Dialog falls back to the unconfirmed native submit', async () => {
	let fallbackRequests = 0;
	const env = bootSwitchRuntime({
		openDialogImpl: () => null,
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '1.0.0',
							release_version: '2.0.0',
							release_identity: '101',
							release_tag: 'v2.0.0',
							confirmed_release_nonce: 'candidate-nonce',
							version_relationship: 'newer',
						},
					};
				},
			};
		},
	});
	env.form.requestSubmit = function () {
		fallbackRequests += 1;
		assert.equal(env.form.dataset.ranBoosterSwitchNativeFallback, '1');
	};
	await env.triggerSubmit();
	assert.equal(fallbackRequests, 1);
	assert.equal(env.confirmStep.children.length, 0);
});

test('missing inline confirm host falls back to unconfirmed native submit without confirm_switch=1', async () => {
	let fallbackRequests = 0;
	const env = bootSwitchRuntime({
		domOptions: { hasConfirmStep: false },
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							version_relationship: 'newer',
							release_version: '2.0.0',
							release_identity: '101',
							release_tag: 'v2.0.0',
							confirmed_release_nonce: 'candidate-nonce',
						},
					};
				},
			};
		},
	});
	env.form.requestSubmit = function () {
		fallbackRequests += 1;
		assert.equal(
			env.form.querySelector(
				'input[type="hidden"][name="confirm_switch"]'
			),
			null
		);
		assert.equal(env.form.dataset.ranBoosterSwitchNativeFallback, '1');
	};

	await env.triggerSubmit();
	assert.equal(fallbackRequests, 1);
});

test('aria-disabled submitter does not issue preflight fetch', async () => {
	let fetches = 0;
	const env = bootSwitchRuntime({
		async fetchImpl() {
			fetches += 1;
			return {
				ok: true,
				async json() {
					return {};
				},
			};
		},
	});
	env.submitButton.setAttribute('aria-disabled', 'true');
	const ev = await env.triggerSubmit();
	assert.equal(ev.defaultPrevented, true);
	assert.equal(fetches, 0);
});

test('both choices submit their exact preflight tuple in one click when matching_release is present', async () => {
	for (const [selector, identity, choice, version, nonce, tag] of [
		[
			'[data-ran-booster-switch-choice="installed"]',
			'same-id',
			'installed',
			'1.0.0',
			'same-nonce',
			'v1.0.0',
		],
		[
			'[data-ran-booster-switch-confirm]',
			'latest-id',
			'latest',
			'1.1.0',
			'latest-nonce',
			'v1.1.0',
		],
	]) {
		let fetches = 0;
		const env = bootSwitchRuntime({
			async fetchImpl() {
				fetches++;
				return {
					ok: true,
					async json() {
						return {
							successful: true,
							data: {
								installed_version: '1.0',
								release_version: '1.1.0',
								release_identity: 'latest-id',
								artifact_identity: 'latest-id-zip',
								artifact_sha256: 'a'.repeat(64),
								release_tag: 'v1.1.0',
								confirmed_release_nonce: 'latest-nonce',
								version_relationship: 'newer',
								confirmed_installed_version: '1.0',
								matching_release: {
									release_version: '1.0.0',
									release_identity: 'same-id',
									artifact_identity: 'same-id-zip',
									artifact_sha256: 'b'.repeat(64),
									release_tag: 'v1.0.0',
									confirmed_release_nonce: 'same-nonce',
									version_relationship: 'same',
									confirmed_installed_version: '1.0',
								},
							},
						};
					},
				};
			},
		});
		let submitted = 0;
		env.form.requestSubmit = () => {
			submitted++;
		};
		await env.triggerSubmit();
		const matchingBtn = env.confirmStep.querySelector(
			'[data-ran-booster-switch-choice="installed"]'
		);
		const latestBtn = env.confirmStep.querySelector(
			'[data-ran-booster-switch-confirm]'
		);
		assert.ok(matchingBtn);
		assert.ok(latestBtn);
		assert.match(matchingBtn.textContent, /Install the 1\.0\.0 release/);
		assert.match(latestBtn.textContent, /Upgrade to 1\.1\.0/);
		// The same-version choice has its own block, warning and consent box.
		const target = env.confirmStep.querySelector(
			'[data-ran-booster-switch-older-target]'
		);
		assert.ok(target.contains(matchingBtn));
		assert.match(
			target.textContent,
			/Install the 1\.0\.0 release: Same version: this replaces the installed files with the release\./
		);
		assert.equal(
			env.confirmStep.querySelectorAll(
				'[data-ran-booster-switch-consent]'
			).length,
			2
		);
		assert.equal(matchingBtn.disabled, true);
		assert.equal(latestBtn.disabled, true);
		checkConsents(env.confirmStep);
		env.confirmStep.querySelector(selector).dispatchClick();
		const field = (name) =>
			env.form.querySelector('input[type="hidden"][name="' + name + '"]')
				?.value;
		assert.equal(field('artifact_identity'), identity + '-zip');
		assert.equal(
			field('artifact_sha256'),
			(choice === 'installed' ? 'b' : 'a').repeat(64)
		);
		assert.equal(field('confirmed_release_identity'), identity);
		assert.equal(field('confirmed_release_version'), version);
		assert.equal(field('confirmed_release_nonce'), nonce);
		assert.equal(field('confirmed_release_tag'), tag);
		assert.equal(field('switch_release_choice'), choice);
		assert.equal(field('confirmed_installed_version'), '1.0');
		assert.equal(submitted, 1);
		assert.equal(fetches, 1);
	}
});

test('does not offer a matching release button when preflight did not find a distinct candidate', async () => {
	const env = bootSwitchRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							installed_version: '1.5.0',
							release_version: '1.5.0',
							release_identity: 'id',
							release_tag: 'v1.5.0',
							confirmed_release_nonce: 'nonce',
							version_relationship: 'same',
						},
					};
				},
			};
		},
	});
	await env.triggerSubmit();
	assert.equal(
		env.confirmStep.querySelectorAll('[data-ran-booster-switch-choice]')
			.length,
		0
	);
});

test('metadata failure offers compact Try again inside shared notice actions part and clears on retry success', async () => {
	const requests = [];
	let succeed = false;
	const env = bootSwitchRuntime({
		async fetchImpl(_url, init) {
			requests.push(new URLSearchParams(init.body));
			return {
				ok: true,
				async json() {
					return succeed
						? {
								successful: true,
								data: {
									channel: 'stable',
									installed_version: '1.0.0',
									release_version: '2.0.0',
									release_identity: 'gh:rel-2',
									release_tag: 'v2.0.0',
									confirmed_release_nonce: 'nonce-1',
									version_relationship: 'newer',
								},
							}
						: {
								successful: false,
								data: { message: '<unsafe>' },
							};
				},
			};
		},
	});
	let submits = 0;
	env.form.requestSubmit = () => {
		submits++;
	};
	await env.triggerSubmit();
	const notice = env.doc.getElementById('ran-booster-package-mutation-error');
	const primary = notice.querySelector(
		'[data-ran-booster-ui-notice-primary]'
	);
	const actions = notice.querySelector(
		'[data-ran-booster-ui-notice-actions]'
	);
	const buttons = actions.querySelectorAll('[data-ran-booster-switch-retry]');
	assert.equal(buttons.length, 1);
	assert.equal(actions.hidden, false);
	assert.equal(buttons[0].textContent, 'Try again');
	assert.match(buttons[0].className, /\bis-compact\b/);
	assert.match(buttons[0].className, /\bran-wp-ui-notice__action-button\b/);
	assert.match(primary.textContent, /<unsafe>/);
	buttons[0].dispatchClick();
	buttons[0].dispatchClick();
	assert.equal(submits, 1);

	succeed = true;
	await env.triggerSubmit();
	assert.equal(requests.length, 2);
	assert.equal(
		requests[1].get('release_channel'),
		requests[0].get('release_channel')
	);
	assert.equal(notice.hidden, true);
	assert.equal(actions.hidden, true);
	assert.equal(actions.children.length, 0);
});

test('fallback preflight error notice renders inside check step with compact Try again in actions part', async () => {
	const env = bootSwitchRuntime({
		domOptions: { hasSharedErrorHost: false },
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: false,
						data: { message: 'Provider rejected access.' },
					};
				},
			};
		},
	});
	env.form.requestSubmit = () => {};
	await env.triggerSubmit();
	const created = env.checkStep.querySelectorAll(
		'[data-ran-booster-switch-preflight-error]'
	);
	assert.equal(created.length, 1);
	const actions = created[0].querySelector(
		'[data-ran-booster-ui-notice-actions]'
	);
	assert.ok(actions);
	assert.equal(actions.hidden, false);
	const retry = actions.querySelectorAll('[data-ran-booster-switch-retry]');
	assert.equal(retry.length, 1);
	assert.match(retry[0].className, /\bis-compact\b/);
});

test('release check releases earlier Save failure pointer whenever hiding or rewriting shared error', async () => {
	const consumed = [];
	let payload = { successful: false, data: { message: 'Not checked.' } };
	const env = bootSwitchRuntime({
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return payload;
				},
			};
		},
		feedback: {
			consume() {
				const notice = env.doc.sharedErrorHost;
				consumed.push({
					hidden: notice.hidden,
					key: notice.getAttribute('data-feedback-key'),
					taken: notice.hasAttribute(
						'data-ran-booster-feedback-taken'
					),
				});
			},
		},
	});
	const saveFailure = () => {
		const notice = env.doc.sharedErrorHost;
		notice.hidden = false;
		notice.setAttribute('data-feedback-key', 'package_edit_failed');
		notice.setAttribute('data-ran-booster-feedback-taken', '');
		consumed.length = 0;
	};
	const released = (hidden) => ({ hidden, key: null, taken: false });

	saveFailure();
	await env.triggerSubmit();
	assert.match(env.doc.sharedErrorHost.textContent, /Not checked\./);
	assert.deepEqual(consumed, [released(true), released(false)]);

	payload = {
		successful: true,
		code: 'ready',
		data: {
			installed_version: '1.5.0',
			release_version: '1.6.0',
			release_identity: '101',
			release_tag: 'v1.6.0',
			confirmed_release_nonce: 'candidate-nonce',
			version_relationship: 'newer',
		},
	};
	saveFailure();
	await env.triggerSubmit();
	assert.equal(env.doc.sharedErrorHost.hidden, true);
	assert.deepEqual(consumed, [released(true)]);
});

// ============================================================================
// PR 15 Switch to releases kept check, auto-check, Recheck, locks, and guide
// ============================================================================

test('opening Switch to releases without a kept result auto-checks once and updates all 8 gates, summary, and Use releases', async () => {
	const fetchCalls = [];
	let resolveFetch;
	const env = bootSwitchRuntime({
		domOptions: { hasKept: false, startsOpen: false },
		fetchImpl(url, init) {
			fetchCalls.push({ url, init });
			return new Promise((resolve) => {
				resolveFetch = resolve;
			});
		},
	});

	assert.equal(
		fetchCalls.length,
		0,
		'Closed panel makes zero requests on load.'
	);
	assert.equal(env.summaryMeta.hidden, true);

	env.openDisclosure();
	assert.equal(
		fetchCalls.length,
		1,
		'First open without kept result triggers AJAX check.'
	);
	const body = new URLSearchParams(fetchCalls[0].init.body);
	assert.equal(body.get('action'), 'ran_booster_release_switch_check');
	assert.equal(body.get('release_channel'), 'stable');
	assert.equal(body.get('_wpnonce'), 'chk-stable');
	assert.equal(env.recheckButton.disabled, false);
	assert.equal(env.recheckButton.getAttribute('aria-busy'), 'true');
	assert.equal(
		env.recheckButton.classList.contains('ran-booster-update-is-active'),
		true
	);
	assert.equal(env.recheckButton.textContent, 'Checking…');
	assert.equal(
		env.cancelLink.getAttribute('aria-disabled'),
		null,
		'Read-only Check leaves Cancel usable.'
	);

	resolveFetch({
		ok: true,
		async json() {
			return {
				successful: true,
				data: {
					gates: sampleEightGates(false),
					passed_count: 2,
					total_count: 8,
					is_ready: false,
					can_switch: false,
					summary_text: '2 of 8 ready · checked Dec 7, 2026',
					release_line: '',
					checked_text: 'Dec 7, 2026 08:00',
					checked_iso: '2026-12-07T08:00:00Z',
					cooldown_active: false,
				},
			};
		},
	});
	await new Promise((r) => setTimeout(r, 0));

	assert.equal(env.gateList.children.length, 8);
	assert.equal(
		env.gateList.children[2].getAttribute(
			'data-ran-booster-readiness-gate'
		),
		'published_releases'
	);
	assert.match(env.gateList.children[2].className, /\bis-error\b/);
	assert.match(env.gateList.children[3].className, /\bis-pending\b/);
	assert.match(
		env.gateList.children[3].textContent,
		/Checked once a published release exists\./
	);
	assert.equal(env.summaryMeta.hidden, false);
	assert.equal(
		env.summaryMeta.textContent,
		'2 of 8 ready · checked Dec 7, 2026'
	);
	assert.equal(env.checkedTime.hidden, false);
	assert.match(env.checkedTime.textContent, /Checked Dec 7, 2026 08:00/);
	const timeNode = env.checkedTime.querySelector('time');
	assert.equal(timeNode?.getAttribute('datetime'), '2026-12-07T08:00:00Z');
	assert.equal(env.recheckButton.textContent, 'Recheck');
	assert.equal(env.recheckButton.disabled, false);
	assert.equal(env.submitButton.getAttribute('aria-disabled'), 'true');
	assert.equal(env.panel.dataset.ranBoosterSwitchReleasesHasKept, '1');

	// Closing and reopening after kept result is stored makes ZERO additional requests.
	env.closeDisclosure();
	env.openDisclosure();
	assert.equal(fetchCalls.length, 1);
});

test('opening Switch to releases with a valid kept result makes ZERO provider requests', () => {
	let fetchCalls = 0;
	const env = bootSwitchRuntime({
		domOptions: { hasKept: true, startsOpen: false },
		async fetchImpl() {
			fetchCalls += 1;
			return {
				ok: true,
				async json() {
					return {};
				},
			};
		},
	});

	assert.equal(env.summaryMeta.hidden, false);
	assert.equal(
		env.summaryMeta.textContent,
		'7 of 8 ready · checked Dec 2, 2026'
	);
	env.openDisclosure();
	assert.equal(fetchCalls, 0);
	assert.equal(env.recheckButton.textContent, 'Recheck');
});

test('Recheck submits check AJAX for selected track and shows cooldown notice without clearing rows', async () => {
	const fetchCalls = [];
	const env = bootSwitchRuntime({
		domOptions: { hasKept: true, startsOpen: true },
		async fetchImpl(url, init) {
			fetchCalls.push({ url, init });
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							gates: sampleEightGates(true),
							passed_count: 8,
							total_count: 8,
							is_ready: true,
							can_switch: true,
							summary_text: '8 of 8 ready · checked Dec 7, 2026',
							release_line: 'Checked release v1.6.0',
							checked_text: 'Dec 7, 2026 08:05',
							checked_iso: '2026-12-07T08:05:00Z',
							cooldown_active: true,
							message:
								'Checked just now. Showing the last check result.',
						},
					};
				},
			};
		},
	});

	env.channelToggle.checked = true;
	env.channelToggle.dispatchChange();
	assert.equal(env.checkChannelInput.value, 'prerelease');
	assert.equal(env.checkNonceInput.value, 'chk-preview');

	const submitEvent = await env.triggerFormSubmit(
		env.checkForm,
		env.recheckButton
	);
	assert.equal(submitEvent.defaultPrevented, true);
	await new Promise((r) => setTimeout(r, 0));

	assert.equal(fetchCalls.length, 1);
	const body = new URLSearchParams(fetchCalls[0].init.body);
	assert.equal(body.get('release_channel'), 'prerelease');
	assert.equal(body.get('_wpnonce'), 'chk-preview');
	assert.equal(env.gateList.children.length, 8);
	assert.equal(env.checkedRelease.hidden, false);
	assert.equal(env.checkedRelease.textContent, 'Checked release v1.6.0');
	assert.equal(env.submitButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env.checkNotice.hidden, false);
	assert.equal(
		env.checkNoticeMsg.textContent,
		'Checked just now. Showing the last check result.'
	);
});

test('open Switch to releases locks Branch Reinstall and Check now, preserves pre-disabled controls, and unlocks on close/HTMX history', () => {
	for (const mountedDisclosure of [false, true]) {
		const env = bootSwitchRuntime({
			domOptions: {
				hasKept: true,
				startsOpen: false,
				mountedDisclosure,
				reinstallDisabled: false,
				branchCheckDisabled: false,
			},
			async fetchImpl() {
				return {
					ok: true,
					async json() {
						return {};
					},
				};
			},
		});

		assert.equal(
			env.reinstallButton.getAttribute('aria-disabled'),
			'false'
		);
		assert.equal(
			env.branchCheckButton.getAttribute('aria-disabled'),
			'false'
		);

		env.openDisclosure();
		assert.equal(env.reinstallButton.getAttribute('aria-disabled'), 'true');
		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			'1'
		);
		assert.equal(
			env.reinstallReason.textContent,
			'Close Switch to releases to use this action.'
		);
		assert.equal(
			env.branchCheckButton.getAttribute('aria-disabled'),
			'true'
		);
		assert.equal(
			env.branchCheckButton.getAttribute(
				'data-ran-booster-switch-locked'
			),
			'1'
		);
		assert.equal(
			env.branchCheckButton.getAttribute('title'),
			'Close Switch to releases to use this action.'
		);

		// Clicks and submits on locked buttons are blocked.
		const lockedClick = env.reinstallButton.dispatchClick();
		assert.equal(lockedClick.defaultPrevented, true);
		const lockedCheckClick = env.branchCheckButton.dispatchClick();
		assert.equal(lockedCheckClick.defaultPrevented, true);

		// HTMX beforeHistorySave releases locks cleanly so bfcache/history never stores stuck disabled state.
		env.doc.dispatchDocumentEvent('htmx:beforeHistorySave');
		assert.equal(
			env.reinstallButton.getAttribute('aria-disabled'),
			'false'
		);
		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			null
		);
		assert.equal(
			env.branchCheckButton.getAttribute('aria-disabled'),
			'false'
		);
		assert.equal(env.branchCheckButton.getAttribute('title'), null);

		// Re-opening locks again; closing unlocks cleanly.
		env.closeDisclosure();
		env.openDisclosure();
		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			'1'
		);
		env.closeDisclosure();
		assert.equal(
			env.reinstallButton.getAttribute('aria-disabled'),
			'false'
		);
		assert.equal(
			env.branchCheckButton.getAttribute('aria-disabled'),
			'false'
		);
	}

	// Pre-disabled controls are NOT unlocked when Switch to releases closes.
	const preDisabledEnv = bootSwitchRuntime({
		domOptions: {
			hasKept: true,
			startsOpen: false,
			reinstallDisabled: true,
			branchCheckDisabled: true,
		},
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {};
				},
			};
		},
	});
	preDisabledEnv.openDisclosure();
	assert.equal(
		preDisabledEnv.reinstallButton.getAttribute(
			'data-ran-booster-switch-locked'
		),
		null
	);
	assert.equal(
		preDisabledEnv.branchCheckButton.getAttribute(
			'data-ran-booster-switch-locked'
		),
		null
	);
	preDisabledEnv.closeDisclosure();
	assert.equal(preDisabledEnv.reinstallButton.disabled, true);
	assert.equal(preDisabledEnv.branchCheckButton.disabled, true);
});

test('changed-repository state disables Switch to releases trigger with aria-describedby and blocks opening/auto-check', () => {
	let fetchCalls = 0;
	const env = bootSwitchRuntime({
		domOptions: {
			hasKept: false,
			startsOpen: false,
			disclosureDisabled: true,
			disclosureDescribedBy: 'ran-booster-branch-saved-repository-status',
		},
		async fetchImpl() {
			fetchCalls += 1;
			return {
				ok: true,
				async json() {
					return {};
				},
			};
		},
	});

	assert.equal(env.trigger.getAttribute('aria-disabled'), 'true');
	assert.equal(
		env.trigger.getAttribute('aria-describedby'),
		'ran-booster-branch-saved-repository-status'
	);
	const clickEvent = env.trigger.dispatchClick();
	assert.equal(clickEvent.defaultPrevented, true);
	const enterEvent = env.trigger.dispatchKeydown('Enter');
	assert.equal(enterEvent.defaultPrevented, true);
	const spaceEvent = env.trigger.dispatchKeydown(' ');
	assert.equal(spaceEvent.defaultPrevented, true);
	assert.equal(env.details.open, false);
	assert.equal(fetchCalls, 0);
});

test('Release setup guide button opens Dialog in both switch_panel and readiness placements and falls back to native details', () => {
	const dialogCalls = [];
	const env = bootSwitchRuntime({
		domOptions: {
			hasKept: true,
			includeReadinessGuide: true,
		},
		openDialogImpl(trigger, content, options) {
			dialogCalls.push({ trigger, content, options });
			return { close() {}, teardown() {} };
		},
	});

	env.guideButton.dispatchClick();
	env.readinessGuideButton.dispatchClick();
	assert.equal(dialogCalls.length, 2);
	assert.equal(dialogCalls[0].trigger, env.guideButton);
	assert.equal(dialogCalls[0].content, env.guideContent);
	assert.equal(dialogCalls[0].options.title, 'Release setup guide');
	assert.equal(dialogCalls[0].options.size, 'medium');
	assert.equal(dialogCalls[1].trigger, env.readinessGuideButton);
	assert.equal(dialogCalls[1].content, env.readinessGuideContent);
	assert.equal(dialogCalls[1].options.title, 'Release setup guide');

	// Without ranBoosterOpenDialog, clicking reveals the native <details open> fallback.
	const fallbackEnv = bootSwitchRuntime({
		domOptions: { hasKept: true, includeReadinessGuide: true },
		openDialogImpl: undefined,
	});
	assert.equal(
		fallbackEnv.guideSource.classList.contains('hide-if-js'),
		true
	);
	assert.equal(fallbackEnv.guideDetails.open, false);
	fallbackEnv.guideButton.dispatchClick();
	assert.equal(
		fallbackEnv.guideSource.classList.contains('hide-if-js'),
		false
	);
	assert.equal(fallbackEnv.guideDetails.open, true);
});

test('readiness check updates fail-line error notice for singular, plural, and all-pass results', async () => {
	const responses = [
		{
			gates: [
				{
					key: 'provider_access',
					label: 'Access',
					state: 'is-ok',
					passed: true,
					message: 'OK',
				},
				{
					key: 'update_uri',
					label: 'Update URI',
					state: 'is-error',
					passed: false,
					message: 'Missing',
				},
			],
		},
		{
			gates: [
				{
					key: 'provider_access',
					label: 'Access',
					state: 'is-error',
					passed: false,
					message: 'Denied',
				},
				{
					key: 'update_uri',
					label: 'Update URI',
					state: 'is-error',
					passed: false,
					message: 'Missing',
				},
				{
					key: 'release_assets',
					label: 'Assets',
					state: 'is-warning',
					passed: false,
					message: 'Wait',
				},
			],
		},
		{
			gates: [
				{
					key: 'provider_access',
					label: 'Access',
					state: 'is-ok',
					passed: true,
					message: 'OK',
				},
				{
					key: 'update_uri',
					label: 'Update URI',
					state: 'is-ok',
					passed: true,
					message: 'OK',
				},
			],
		},
	];
	let call = 0;
	const env = bootSwitchRuntime({
		domOptions: { hasKept: true, startsOpen: true },
		async fetchImpl() {
			const next = responses[call++];
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'checked',
						data: {
							gates: next.gates,
							can_switch: next.gates.every((g) => g.passed),
							summary_text: 'Checked',
						},
					};
				},
			};
		},
	});

	await env.triggerFormSubmit(env.checkForm, env.recheckButton);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.failNotice.hidden, false);
	assert.equal(
		env.failNoticeMsg.textContent,
		"Can't switch yet. Fix the failed item, then Recheck."
	);

	await env.triggerFormSubmit(env.checkForm, env.recheckButton);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.failNotice.hidden, false);
	assert.equal(
		env.failNoticeMsg.textContent,
		"Can't switch yet. Fix the 3 failed items, then Recheck."
	);

	await env.triggerFormSubmit(env.checkForm, env.recheckButton);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.failNotice.hidden, true);
	assert.equal(env.failNoticeMsg.textContent, '');
});

test('nested Advanced: release track disclosure does not confuse outer open state, auto-check, or branch locks', async () => {
	for (const mountedDisclosure of [false, true]) {
		let fetches = 0;
		const env = bootSwitchRuntime({
			domOptions: {
				hasKept: true,
				startsOpen: false,
				mountedDisclosure,
				includeAdvancedDisclosure: true,
			},
			async fetchImpl() {
				fetches += 1;
				return {
					ok: true,
					async json() {
						return { successful: true, code: 'ready', data: {} };
					},
				};
			},
		});

		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			null
		);

		// Opening the outer disclosure locks Branch controls.
		env.openDisclosure();
		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			'1'
		);

		// Toggling the nested Advanced disclosure leaves outer open state & locks intact.
		if (env.advancedDisclosureDetails) {
			env.advancedDisclosureDetails.open = true;
			env.advancedDisclosureDetails.setAttribute('open', '');
		} else {
			env.advancedDisclosureTrigger.setAttribute('aria-expanded', 'true');
		}
		env.triggerMutations();
		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			'1'
		);

		// Closing the nested disclosure must NOT unlock Branch controls while outer is open.
		if (env.advancedDisclosureDetails) {
			env.advancedDisclosureDetails.open = false;
			env.advancedDisclosureDetails.removeAttribute('open');
		} else {
			env.advancedDisclosureTrigger.setAttribute(
				'aria-expanded',
				'false'
			);
		}
		env.triggerMutations();
		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			'1'
		);

		// Closing the outer disclosure unlocks Branch controls.
		env.closeDisclosure();
		assert.equal(
			env.reinstallButton.getAttribute('data-ran-booster-switch-locked'),
			null
		);
		assert.equal(fetches, 0);
	}
});

test('Dialog confirmation renders What changes and [Cancel] [Action] Dialog footer order', async () => {
	const env = bootSwitchRuntime({
		domOptions: {
			hasKept: true,
			startsOpen: true,
			branch: 'main',
			commit: 'a1b2c3d',
		},
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '1.0.0',
							release_version: '2.0.0',
							release_identity: '201',
							release_tag: 'v2.0.0',
							confirmed_release_nonce: 'nonce-201',
							version_relationship: 'newer',
						},
					};
				},
			};
		},
	});

	await env.triggerSubmit();
	assert.match(env.confirmStep.textContent, /What changes/);
	assert.match(
		env.confirmStep.textContent,
		/main @ a1b2c3d → v2\.0\.0 \(built ZIP\)/
	);
	assert.match(
		env.confirmStep.textContent,
		/Pushes to main are ignored on this site\./
	);

	const footer = env.dialogs[0].options.footer;
	assert.ok(footer);
	const buttons = footer.querySelectorAll('button');
	assert.equal(buttons.length, 2);
	assert.equal(
		buttons[0].getAttribute('data-ran-booster-switch-dialog-cancel'),
		''
	);
	assert.equal(
		buttons[1].getAttribute('data-ran-booster-switch-confirm'),
		''
	);
	// Cancel is the neutral outline Button; the action stays brand solid.
	assert.ok(buttons[0].classList.contains('is-neutral'));
	assert.ok(buttons[0].classList.contains('is-outline'));
	assert.equal(buttons[0].classList.contains('is-minimal'), false);
	assert.ok(buttons[1].classList.contains('is-brand'));
	assert.ok(buttons[1].classList.contains('is-solid'));

	// Without a deployed commit, omits "@ <commit>".
	const noCommitEnv = bootSwitchRuntime({
		domOptions: {
			hasKept: true,
			startsOpen: true,
			branch: 'develop',
			commit: '',
		},
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							installed_version: '1.0.0',
							release_version: '2.0.0',
							release_identity: '202',
							release_tag: 'v2.0.0',
							confirmed_release_nonce: 'nonce-202',
							version_relationship: 'newer',
						},
					};
				},
			};
		},
	});
	await noCommitEnv.triggerSubmit();
	assert.match(
		noCommitEnv.confirmStep.textContent,
		/develop → v2\.0\.0 \(built ZIP\)/
	);
	assert.doesNotMatch(noCommitEnv.confirmStep.textContent, /develop @/);
});

test('mismatched-channel cooldown response shows notice without applying stale gates or changing can_switch', async () => {
	const env = bootSwitchRuntime({
		domOptions: { hasKept: true, startsOpen: true },
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: false,
						code: 'cooldown_active',
						data: {
							cooldown_active: true,
							message: 'Checked just now. Try again in a minute.',
						},
					};
				},
			};
		},
	});

	env.submitButton.dataset.ranBoosterUseReleasesReady = 'false';
	env.submitButton.setAttribute('aria-disabled', 'true');
	const existingItem = env.doc.createElement('li');
	existingItem.textContent = 'Existing gate row';
	env.gateList.appendChild(existingItem);

	await env.triggerFormSubmit(env.checkForm, env.recheckButton);
	await new Promise((r) => setTimeout(r, 0));

	assert.equal(env.checkNotice.hidden, false);
	assert.equal(
		env.checkNoticeMsg.textContent,
		'Checked just now. Try again in a minute.'
	);
	assert.equal(env.gateList.children.length, 1);
	assert.equal(env.gateList.children[0].textContent, 'Existing gate row');
	assert.equal(env.submitButton.getAttribute('aria-disabled'), 'true');
});

test('two-choice Step 2 binds downgrade note, checkbox, and older fields strictly to the older fallback button', async () => {
	for (const action of ['upgrade-unchecked', 'upgrade-checked', 'older']) {
		let submitted = 0;
		const noticeCalls = [];
		const envRef = { doc: null };
		const env = bootSwitchRuntime({
			domOptions: {
				hasKept: true,
				startsOpen: true,
				branch: 'main',
				commit: 'a1b2c3d',
			},
			noticeCreateImpl(intent, options = {}) {
				noticeCalls.push(intent);
				const host = envRef.doc.createElement('div');
				host.className = `notice notice-${intent} inline ran-wp-ui-notice ran-wp-ui-box-sizing is-${intent}${options.className ? ` ${options.className}` : ''}`;
				host.setAttribute('data-ran-booster-ui-notice', '');
				host.setAttribute('data-ran-booster-ui-notice-intent', intent);
				const content = envRef.doc.createElement('div');
				content.setAttribute('data-ran-booster-ui-notice-content', '');
				host.appendChild(content);
				return { host, content };
			},
			async fetchImpl() {
				return {
					ok: true,
					async json() {
						return {
							successful: true,
							code: 'ready',
							data: {
								installed_version: '1.3.1',
								confirmed_installed_version: '1.3.1',
								release_version: '2.0.0',
								release_identity: 'rel-2.0.0',
								release_tag: 'v2.0.0',
								artifact_identity: 'asset-2.0.0',
								artifact_sha256: 'a'.repeat(64),
								confirmed_release_nonce: 'nonce-2.0.0',
								version_relationship: 'newer',
								matching_release: {
									installed_version: '1.3.1',
									confirmed_installed_version: '1.3.1',
									release_version: '1.3.0',
									release_identity: 'rel-1.3.0',
									release_tag: 'v1.3.0',
									artifact_identity: 'asset-1.3.0',
									artifact_sha256: 'b'.repeat(64),
									confirmed_release_nonce: 'nonce-1.3.0',
									version_relationship: 'older',
								},
							},
						};
					},
				};
			},
		});
		envRef.doc = env.doc;
		env.form.requestSubmit = () => {
			submitted += 1;
		};

		await env.triggerSubmit();

		const upgradeButton = env.confirmStep.querySelector(
			'[data-ran-booster-switch-confirm]'
		);
		const olderTarget = env.confirmStep.querySelector(
			'[data-ran-booster-switch-older-target]'
		);
		const olderButton = olderTarget?.querySelector(
			'[data-ran-booster-switch-choice="older"]'
		);
		const consent = olderTarget?.querySelector(
			'[data-ran-booster-switch-consent]'
		);
		const upgradeConsent = env.confirmStep
			.querySelectorAll('[data-ran-booster-switch-consent]')
			.find((box) => !olderTarget.contains(box));

		assert.ok(upgradeButton);
		assert.ok(olderTarget);
		assert.ok(olderButton);
		assert.ok(consent);
		assert.equal(upgradeButton.textContent, 'Upgrade to 2.0.0 (latest)');
		assert.equal(olderButton.textContent, 'Install 1.3.0');
		assert.match(
			env.confirmStep.textContent,
			/main @ a1b2c3d → v2\.0\.0 or v1\.3\.0 \(built ZIP\)/
		);
		assert.doesNotMatch(env.confirmStep.textContent, /Same version:/);
		assert.deepEqual(noticeCalls, ['warning']);
		const summaryRow = env.confirmStep.querySelector(
			'.ran-booster-switch-confirmation__summary'
		);
		assert.ok(summaryRow);
		assert.ok(
			summaryRow.querySelector(
				'.ran-booster-switch-confirmation__overview'
			)
		);
		assert.ok(
			summaryRow.querySelector(
				'.ran-booster-switch-confirmation__changes'
			)
		);
		const mainNotice = env.confirmStep
			.querySelectorAll('[data-ran-booster-switch-notice]')
			.find((notice) => !olderTarget.contains(notice));
		assert.equal(
			mainNotice,
			undefined,
			'A newer release without fallback omits a redundant main warning.'
		);
		const olderNotice = olderTarget.querySelector(
			'[data-ran-booster-ui-notice-intent="warning"]'
		);
		assert.ok(olderNotice);
		assert.match(olderNotice.className, /\bnotice-warning\b/);
		assert.match(olderNotice.className, /\bis-warning\b/);
		assert.equal(
			olderNotice.querySelector('strong')?.textContent,
			'Install 1.3.0:'
		);
		assert.match(
			olderNotice.textContent,
			/Install 1\.3\.0: This release is older than what's installed\./
		);
		assert.equal(upgradeButton.disabled, true);
		assert.equal(olderButton.disabled, true);

		// Clicking older button while unchecked does nothing.
		olderButton.dispatchClick();
		assert.equal(submitted, 0);
		upgradeConsent.checked = true;
		upgradeConsent.dispatchChange();
		assert.equal(upgradeButton.disabled, false);
		assert.equal(olderButton.disabled, true, 'Each consent is scoped.');

		const field = (name) =>
			env.form.querySelector(`input[name="${name}"]`)?.value ?? null;

		if (action === 'upgrade-unchecked') {
			upgradeButton.dispatchClick();
			assert.equal(submitted, 1);
			assert.equal(field('switch_release_choice'), 'latest');
			assert.equal(field('confirmed_release_identity'), 'rel-2.0.0');
			assert.equal(field('confirmed_release_older'), '0');
			assert.equal(field('confirm_older_release'), null);
		} else if (action === 'upgrade-checked') {
			consent.checked = true;
			consent.dispatchChange();
			assert.equal(olderButton.disabled, false);
			assert.equal(upgradeButton.disabled, false);
			upgradeButton.dispatchClick();
			assert.equal(submitted, 1);
			assert.equal(field('switch_release_choice'), 'latest');
			assert.equal(field('confirmed_release_identity'), 'rel-2.0.0');
			assert.equal(field('confirmed_release_older'), '0');
			assert.equal(field('confirm_older_release'), null);
		} else {
			consent.checked = true;
			consent.dispatchChange();
			assert.equal(olderButton.disabled, false);
			consent.checked = false;
			consent.dispatchChange();
			assert.equal(olderButton.disabled, true);
			assert.equal(upgradeButton.disabled, false);
			consent.checked = true;
			consent.dispatchChange();
			olderButton.dispatchClick();
			assert.equal(submitted, 1);
			assert.equal(field('switch_release_choice'), 'older');
			assert.equal(field('confirmed_release_identity'), 'rel-1.3.0');
			assert.equal(field('confirmed_release_tag'), 'v1.3.0');
			assert.equal(field('confirmed_release_older'), '1');
			assert.equal(field('confirm_older_release'), '1');
		}
	}
});

test('toggling Include preview releases resets stale gate output, summary meta, Use releases, and check form channel, then checks the new track at once', async () => {
	const fetchCalls = [];
	const env = bootSwitchRuntime({
		domOptions: { hasKept: true, startsOpen: true },
		async fetchImpl(url, init) {
			fetchCalls.push({ url, init });
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							gates: [
								{
									key: 'repository_access',
									label: 'Repository access',
									state: 'is-ok',
									passed: true,
									message: 'Reached.',
								},
								{
									key: 'installed_identity',
									label: 'Installed identity and Update URI',
									state: 'is-ok',
									passed: true,
									message: 'Matched.',
								},
								{
									key: 'published_releases',
									label: 'Repository has published releases',
									state: 'is-ok',
									passed: true,
									message: 'Preview found.',
								},
								{
									key: 'single_zip',
									label: 'Latest release has one ZIP',
									state: 'is-ok',
									passed: true,
									message: 'One ZIP.',
								},
								{
									key: 'zip_folder',
									label: 'ZIP folder matches this plugin',
									state: 'is-ok',
									passed: true,
									message: 'Matches.',
								},
								{
									key: 'update_uri_header',
									label: 'Update URI header',
									state: 'is-ok',
									passed: true,
									message: 'Matches.',
								},
								{
									key: 'version_header',
									label: 'Version header matches tag',
									state: 'is-ok',
									passed: true,
									message: 'Matches.',
								},
								{
									key: 'site_compatibility',
									label: 'Compatible with this site',
									state: 'is-ok',
									passed: true,
									message: 'Compatible.',
								},
							],
							is_ready: true,
							can_switch: true,
							summary_text: '8 of 8 ready · checked Dec 8, 2026',
							release_line: 'Checked release v2.0.0-beta.1',
							checked_text: 'Dec 8, 2026 20:00',
							checked_iso: '2026-12-08T20:00:00Z',
						},
					};
				},
			};
		},
	});

	// Populate stale Stable results before toggling.
	const sampleRows = [
		['repository_access', 'Repository access', 'is-ok', 'Reached.'],
		[
			'installed_identity',
			'Installed identity and Update URI',
			'is-ok',
			'Matched.',
		],
		[
			'published_releases',
			'Repository has published releases',
			'is-error',
			'No stable releases.',
		],
		['single_zip', 'Latest release has one ZIP', 'is-ok', 'One ZIP.'],
	];
	sampleRows.forEach(([key, label, state, msg]) => {
		const li = env.doc.createElement('li');
		li.className = `ran-booster-readiness-item ${state}`;
		li.setAttribute('data-ran-booster-readiness-gate', key);
		const strong = env.doc.createElement('strong');
		strong.textContent = label;
		const span = env.doc.createElement('span');
		span.textContent = msg;
		li.append(strong, span);
		env.gateList.appendChild(li);
	});
	env.summaryMeta.textContent = '2 of 8 ready · checked Dec 7, 2026';
	env.summaryMeta.hidden = false;
	env.checkedRelease.textContent = 'Checked release v1.0.0';
	env.checkedRelease.hidden = false;
	env.checkedTime.textContent = 'Checked Dec 7, 2026';
	env.checkedTime.hidden = false;
	env.failNoticeMsg.textContent =
		"Can't switch yet. Fix the failed item, then Recheck.";
	env.failNotice.hidden = false;
	env.submitButton.dataset.ranBoosterUseReleasesReady = 'true';
	env.submitButton.setAttribute('aria-disabled', 'false');

	// Toggling Include preview releases resets stale output and updates hidden channel/nonce.
	env.channelToggle.checked = true;
	env.channelToggle.dispatchChange();

	// The readiness check for the new track starts without a Recheck click.
	assert.equal(fetchCalls.length, 1);
	const body = new URLSearchParams(fetchCalls[0].init.body);
	assert.equal(body.get('action'), 'ran_booster_release_switch_check');
	assert.equal(body.get('release_channel'), 'prerelease');
	assert.equal(body.get('_wpnonce'), 'chk-preview');
	assert.equal(env.recheckButton.disabled, false);
	assert.equal(env.recheckButton.getAttribute('aria-busy'), 'true');
	assert.equal(
		env.recheckButton.classList.contains('ran-booster-update-is-active'),
		true
	);
	assert.equal(env.recheckButton.textContent, 'Checking…');
	assert.match(
		env.gateList.children[2].textContent,
		/Checking the selected release track…/
	);

	assert.equal(env.checkChannelInput.value, 'prerelease');
	assert.equal(env.checkNonceInput.value, 'chk-preview');
	assert.equal(env.summaryMeta.hidden, true);
	assert.equal(env.summaryMeta.textContent, '');
	assert.equal(env.checkedRelease.hidden, true);
	assert.equal(env.checkedRelease.textContent, '');
	assert.equal(env.checkedTime.hidden, true);
	assert.equal(env.failNotice.hidden, true);
	assert.equal(env.failNoticeMsg.textContent, '');
	assert.equal(env.submitButton.getAttribute('aria-disabled'), 'true');
	assert.equal(
		env.gateList.children[0].className,
		'ran-booster-readiness-item is-ok'
	);
	assert.equal(
		env.gateList.children[1].className,
		'ran-booster-readiness-item is-ok'
	);
	assert.equal(
		env.gateList.children[2].className,
		'ran-booster-readiness-item is-pending'
	);
	assert.equal(
		env.gateList.children[3].className,
		'ran-booster-readiness-item is-pending'
	);

	// The automatic check restores fresh results for the new track.
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.recheckButton.disabled, false);
	assert.equal(env.recheckButton.textContent, 'Recheck');
	assert.equal(env.summaryMeta.hidden, false);
	assert.equal(
		env.summaryMeta.textContent,
		'8 of 8 ready · checked Dec 8, 2026'
	);
	assert.equal(env.checkedRelease.hidden, false);
	assert.equal(
		env.checkedRelease.textContent,
		'Checked release v2.0.0-beta.1'
	);
	assert.equal(env.submitButton.getAttribute('aria-disabled'), 'false');

	// Recheck still checks the selected track on demand.
	await env.triggerFormSubmit(env.checkForm, env.recheckButton);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(fetchCalls.length, 2);
	assert.equal(
		new URLSearchParams(fetchCalls[1].init.body).get('release_channel'),
		'prerelease'
	);
});

test('toggling Include preview releases discards an in-flight check response, checks the new track once it returns, and preserves local-gate fail notice', async () => {
	const pending = [];
	const env = bootSwitchRuntime({
		domOptions: { hasKept: false, startsOpen: false },
		fetchImpl(_url, init) {
			return new Promise((resolve) => {
				pending.push({
					body: new URLSearchParams(init.body),
					resolve,
				});
			});
		},
	});
	const respond = (entry, data) =>
		entry.resolve({
			ok: true,
			async json() {
				return { successful: true, code: 'ready', data };
			},
		});

	// Opening triggers an auto-check on stable.
	env.openDisclosure();
	assert.equal(pending.length, 1);
	assert.equal(pending[0].body.get('release_channel'), 'stable');
	assert.equal(env.recheckButton.disabled, false);
	assert.equal(env.recheckButton.getAttribute('aria-busy'), 'true');
	assert.equal(
		env.recheckButton.classList.contains('ran-booster-update-is-active'),
		true
	);

	// Flip Include preview releases while the stable check is still pending:
	// the preview check waits for the stable one instead of racing it.
	env.channelToggle.checked = true;
	env.channelToggle.dispatchChange();
	assert.equal(pending.length, 1);

	// Now resolve the stale stable check response as all-pass.
	respond(pending[0], {
		gates: [
			{
				key: 'published_releases',
				label: 'Repository has published releases',
				state: 'is-ok',
				passed: true,
				message: 'Stale stable result.',
			},
		],
		is_ready: true,
		can_switch: true,
		summary_text: '8 of 8 ready · stale',
		release_line: 'Checked release v1.0.0',
	});
	await new Promise((r) => setTimeout(r, 0));

	// Stale stable data must NOT be applied; the preview check runs next.
	assert.equal(env.summaryMeta.hidden, true);
	assert.equal(env.summaryMeta.textContent, '');
	assert.equal(env.checkedRelease.hidden, true);
	assert.equal(env.submitButton.getAttribute('aria-disabled'), 'true');
	assert.equal(env.panel.dataset.ranBoosterSwitchReleasesHasKept, '0');
	assert.equal(pending.length, 2);
	assert.equal(pending[1].body.get('release_channel'), 'prerelease');
	assert.equal(pending[1].body.get('_wpnonce'), 'chk-preview');
	assert.equal(env.recheckButton.disabled, false);
	assert.equal(env.recheckButton.getAttribute('aria-busy'), 'true');
	assert.equal(
		env.recheckButton.classList.contains('ran-booster-update-is-active'),
		true
	);

	respond(pending[1], {
		gates: [
			{
				key: 'published_releases',
				label: 'Repository has published releases',
				state: 'is-ok',
				passed: true,
				message: 'Preview result.',
			},
		],
		is_ready: true,
		can_switch: true,
		summary_text: '8 of 8 ready · preview',
		release_line: 'Checked release v2.0.0-beta.1',
	});
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.recheckButton.disabled, false);
	assert.equal(env.summaryMeta.textContent, '8 of 8 ready · preview');
	assert.equal(env.submitButton.getAttribute('aria-disabled'), 'false');

	// Local gate failure keeps its fail notice visible when toggling the track.
	const localRow = env.doc.createElement('li');
	localRow.className = 'ran-booster-readiness-item is-error';
	localRow.setAttribute(
		'data-ran-booster-readiness-gate',
		'installed_identity'
	);
	env.gateList.replaceChildren(localRow);
	env.failNoticeMsg.textContent =
		"Can't switch yet. Fix the failed item, then Recheck.";
	env.failNotice.hidden = false;
	env.channelToggle.checked = false;
	env.channelToggle.dispatchChange();
	assert.equal(env.failNotice.hidden, false);
	assert.equal(
		env.failNoticeMsg.textContent,
		"Can't switch yet. Fix the failed item, then Recheck."
	);
	assert.equal(pending.length, 3);
	assert.equal(pending[2].body.get('release_channel'), 'stable');
});

test('toggling Include preview releases in Switch to releases updates the On/Off status pill cleanly with or without ranBoosterBadge', () => {
	const helperCalls = [];
	const withHelper = bootSwitchRuntime({
		domOptions: { hasKept: true, startsOpen: true },
		ranBoosterBadge: {
			update(badge, label, intent) {
				helperCalls.push({ badge, label, intent });
				badge.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
				badge.setAttribute('data-ran-booster-badge-intent', intent);
				badge.textContent = label;
			},
		},
	});

	assert.equal(withHelper.channelToggleBadge.textContent, 'Off');
	assert.equal(
		withHelper.channelToggleBadge.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'none'
	);

	withHelper.channelToggle.checked = true;
	withHelper.channelToggle.dispatchChange();
	assert.equal(withHelper.channelToggleBadge.textContent, 'On');
	assert.equal(
		withHelper.channelToggleBadge.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'stable'
	);
	assert.equal(
		withHelper.channelToggleBadge.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent'
	);
	assert.equal(helperCalls.at(-1).label, 'On');
	assert.equal(helperCalls.at(-1).intent, 'stable');

	withHelper.channelToggle.checked = false;
	withHelper.channelToggle.dispatchChange();
	assert.equal(withHelper.channelToggleBadge.textContent, 'Off');
	assert.equal(
		withHelper.channelToggleBadge.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'none'
	);

	// Fallback path when window.ranBoosterBadge is absent.
	const fallbackEnv = bootSwitchRuntime({
		domOptions: { hasKept: true, startsOpen: true },
	});
	fallbackEnv.channelToggle.checked = true;
	fallbackEnv.channelToggle.dispatchChange();
	assert.equal(fallbackEnv.channelToggleBadge.textContent, 'On');
	assert.equal(
		fallbackEnv.channelToggleBadge.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'stable'
	);
	assert.equal(
		fallbackEnv.channelToggleBadge.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent'
	);

	fallbackEnv.channelToggle.checked = false;
	fallbackEnv.channelToggle.dispatchChange();
	assert.equal(fallbackEnv.channelToggleBadge.textContent, 'Off');
	assert.equal(
		fallbackEnv.channelToggleBadge.getAttribute(
			'data-ran-booster-badge-intent'
		),
		'none'
	);
	assert.equal(
		fallbackEnv.channelToggleBadge.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent'
	);
});

function newerReleasePayload() {
	return {
		ok: true,
		async json() {
			return {
				successful: true,
				code: 'ready',
				data: {
					installed_version: '1.5.0',
					release_version: '1.6.0',
					release_identity: '101',
					release_tag: 'v1.6.0',
					confirmed_release_nonce: 'candidate-nonce',
					version_relationship: 'newer',
					matching_release: {
						installed_version: '1.5.0',
						release_version: '1.5.0',
						release_identity: '100',
						release_tag: 'v1.5.0',
						confirmed_release_nonce: 'matching-nonce',
						confirmed_installed_version: '1.5.0',
						version_relationship: 'same',
					},
				},
			};
		},
	};
}

async function bootStepTwo() {
	const env = bootSwitchRuntime({
		async fetchImpl() {
			return newerReleasePayload();
		},
	});
	env.submitButton.setAttribute('data-ran-booster-busy-label', 'Switching…');
	env.submitButton.setAttribute(
		'data-ran-booster-busy-message',
		'Switching to published releases.'
	);
	const status = env.doc.createElement('span');
	status.setAttribute('data-ran-booster-submit-busy-status', '');
	env.form.appendChild(status);
	let submits = 0;
	env.form.requestSubmit = () => {
		submits += 1;
	};
	env.win.scrollY = 640;
	await env.triggerSubmit();
	checkConsents(env.confirmStep);
	const confirmBtn = env.confirmStep.querySelector(
		'[data-ran-booster-switch-confirm]'
	);
	const choiceBtn = env.confirmStep.querySelector(
		'[data-ran-booster-switch-choice]'
	);
	const cancelBtn = env.confirmStep.querySelector(
		'[data-ran-booster-switch-dialog-cancel]'
	);
	return {
		env,
		dialog: env.dialogs[0],
		status,
		confirmBtn,
		choiceBtn,
		cancelBtn,
		submits: () => submits,
	};
}

test('Step 2 install button shows focusable progress and ignores repeat presses until the request fails', async () => {
	const { env, dialog, status, confirmBtn, choiceBtn, cancelBtn, submits } =
		await bootStepTwo();
	assert.equal(dialog.isOpen, true);

	choiceBtn.dispatchClick();
	assert.equal(submits(), 1);
	assert.equal(choiceBtn.disabled, false, 'The pressed button keeps focus.');
	assert.equal(choiceBtn.getAttribute('aria-disabled'), null);
	assert.equal(choiceBtn.getAttribute('aria-busy'), 'true');
	assert.equal(
		choiceBtn.hasAttribute('data-ran-booster-progress-held'),
		true
	);
	assert.equal(choiceBtn.textContent, 'Switching…');
	assert.equal(
		choiceBtn.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		true
	);
	assert.equal(
		choiceBtn.classList.contains('ran-booster-update-is-active'),
		true
	);
	assert.equal(status.textContent, 'Switching to published releases.');
	assert.equal(confirmBtn.disabled, false);
	assert.equal(confirmBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(cancelBtn.getAttribute('aria-disabled'), 'true');
	assert.equal(
		env.form.querySelector(
			'input[type="hidden"][name="switch_release_choice"]'
		).value,
		'installed'
	);

	choiceBtn.dispatchClick();
	const ignoredConfirm = confirmBtn.dispatchClick();
	const ignoredCancel = cancelBtn.dispatchClick();
	assert.equal(submits(), 1, 'Repeat presses are ignored in flight.');
	assert.equal(ignoredConfirm.defaultPrevented, true);
	assert.equal(ignoredCancel.defaultPrevented, true);
	assert.equal(dialog.isOpen, true, 'Cancel is ignored in flight.');
	dialog.dismiss();
	assert.equal(dialog.isOpen, true, 'Escape is ignored in flight.');

	const xhr = { status: 500, getResponseHeader: () => null };
	env.doc.dispatchDocumentEvent('htmx:beforeSend', { elt: env.form, xhr });
	env.doc.dispatchDocumentEvent('htmx:beforeOnLoad', { elt: env.form, xhr });
	env.doc.dispatchDocumentEvent('htmx:afterRequest', {
		elt: env.form,
		xhr,
		successful: false,
	});

	assert.equal(choiceBtn.getAttribute('aria-busy'), null);
	assert.equal(
		choiceBtn.hasAttribute('data-ran-booster-progress-held'),
		false
	);
	assert.match(choiceBtn.textContent, /Install the 1\.5\.0 release/);
	assert.equal(
		choiceBtn.classList.contains('ran-booster-update-is-active'),
		false
	);
	assert.equal(confirmBtn.getAttribute('aria-disabled'), null);
	assert.equal(cancelBtn.getAttribute('aria-disabled'), null);
	assert.equal(status.textContent, '');
	assert.equal(
		dialog.isOpen,
		false,
		'A failed switch closes the Dialog so the page error shows.'
	);
	assert.equal(
		dialog.torndown,
		true,
		'A failed switch tears down synchronously so page error focus is not blocked by inert.'
	);
});

test('Dialog does not trap the user when HX-Location follow-up fails to start or requestSubmit throws/no-ops', async () => {
	// 1. HX-Location follow-up never starts (targetError / vetoed beforeSend).
	const first = await bootStepTwo();
	first.confirmBtn.dispatchClick();
	const post = {
		status: 200,
		getResponseHeader: (name) =>
			name === 'HX-Location' ? '{"path":"/wp-admin/"}' : null,
	};
	first.env.doc.dispatchDocumentEvent('htmx:beforeSend', {
		elt: first.env.form,
		xhr: post,
	});
	first.env.doc.dispatchDocumentEvent('htmx:beforeOnLoad', {
		elt: first.env.form,
		xhr: post,
	});
	// No follow-up htmx:beforeSend arrives before POST afterRequest.
	first.env.doc.dispatchDocumentEvent('htmx:afterRequest', {
		elt: first.env.form,
		xhr: post,
		successful: true,
	});
	assert.equal(first.confirmBtn.getAttribute('aria-busy'), null);
	assert.equal(first.dialog.options.canClose(), true);
	assert.equal(first.dialog.isOpen, false);

	// 2. form.requestSubmit() throws synchronously.
	const second = await bootStepTwo();
	second.env.form.requestSubmit = () => {
		throw new Error('Invalid submitter');
	};
	second.confirmBtn.dispatchClick();
	assert.equal(second.confirmBtn.getAttribute('aria-busy'), null);
	assert.equal(second.dialog.options.canClose(), true);
	second.dialog.dismiss();
	assert.equal(second.dialog.isOpen, false);

	// 3. form.requestSubmit() silently no-ops without firing submit.
	const third = await bootStepTwo();
	third.env.form.requestSubmit = () => {};
	third.confirmBtn.dispatchClick();
	assert.equal(third.confirmBtn.getAttribute('aria-busy'), 'true');
	await new Promise((resolve) => setTimeout(resolve, 5));
	assert.equal(third.confirmBtn.getAttribute('aria-busy'), null);
	assert.equal(third.dialog.options.canClose(), true);
	third.dialog.dismiss();
	assert.equal(third.dialog.isOpen, false);
});

test('Step 2 install progress holds through the HX-Location page load and clears on bfcache restore', async () => {
	const { env, confirmBtn } = await bootStepTwo();
	confirmBtn.dispatchClick();
	const post = {
		status: 200,
		getResponseHeader: (name) =>
			name === 'HX-Location' ? '{"path":"/wp-admin/"}' : null,
	};
	const followUp = { status: 200, getResponseHeader: () => null };
	env.doc.dispatchDocumentEvent('htmx:beforeSend', {
		elt: env.form,
		xhr: post,
	});
	env.doc.dispatchDocumentEvent('htmx:beforeOnLoad', {
		elt: env.form,
		xhr: post,
	});
	env.doc.dispatchDocumentEvent('htmx:beforeSend', {
		elt: env.doc.body,
		xhr: followUp,
		pathInfo: { requestPath: '/wp-admin/' },
	});
	env.doc.dispatchDocumentEvent('htmx:afterRequest', {
		elt: env.form,
		xhr: post,
		successful: true,
	});
	assert.equal(
		confirmBtn.getAttribute('aria-busy'),
		'true',
		'Progress continues while the page that follows loads.'
	);
	assert.equal(env.form.hasAttribute('data-ran-booster-progress-held'), true);

	env.doc.dispatchDocumentEvent('htmx:afterRequest', {
		elt: env.doc.body,
		xhr: followUp,
		successful: false,
	});
	assert.equal(confirmBtn.getAttribute('aria-busy'), null);

	// Re-arm and verify bfcache restore (pageshow persisted: true) releases progress.
	confirmBtn.dispatchClick();
	assert.equal(confirmBtn.getAttribute('aria-busy'), 'true');
	assert.equal(env.form.getAttribute('data-ran-booster-progress-held'), '1');
	env.win.dispatchWindowEvent('pageshow', { persisted: false });
	assert.equal(
		confirmBtn.getAttribute('aria-busy'),
		'true',
		'Non-persisted pageshow leaves active progress intact.'
	);
	env.win.dispatchWindowEvent('pageshow', { persisted: true });
	assert.equal(confirmBtn.getAttribute('aria-busy'), null);
	assert.equal(
		env.form.hasAttribute('data-ran-booster-progress-held'),
		false
	);
});

test('the page load after a switch keeps the scroll position it started from', async () => {
	const { env, confirmBtn } = await bootStepTwo();
	const scrolled = [];
	env.win.scrollTo = (x, y) => {
		scrolled.push(y);
		env.win.scrollY = y;
	};
	confirmBtn.dispatchClick();
	env.win.scrollY = 0;
	const post = {
		status: 200,
		getResponseHeader: (name) =>
			name === 'HX-Location'
				? '{"path":"/wp-admin/admin.php?page=x#ran-booster-advanced-source-settings"}'
				: null,
	};
	const followUp = { status: 200, getResponseHeader: () => null };
	const unrelated = { status: 200, getResponseHeader: () => null };
	env.doc.dispatchDocumentEvent('htmx:beforeSend', {
		elt: env.form,
		xhr: post,
	});
	env.doc.dispatchDocumentEvent('htmx:beforeOnLoad', {
		elt: env.form,
		xhr: post,
	});
	env.doc.dispatchDocumentEvent('htmx:beforeSend', {
		elt: env.doc.body,
		xhr: followUp,
		pathInfo: { requestPath: '/wp-admin/admin.php?page=x' },
	});
	env.doc.dispatchDocumentEvent('htmx:afterRequest', {
		elt: env.form,
		xhr: post,
		successful: true,
	});
	const unrelatedSwap = { swapOverride: 'innerHTML', xhr: unrelated };
	env.doc.dispatchDocumentEvent('htmx:beforeSwap', unrelatedSwap);
	assert.equal(unrelatedSwap.swapOverride, 'innerHTML');
	const swap = {
		xhr: followUp,
		swapOverride: 'outerHTML show:window:top',
		pathInfo: { anchor: 'ran-booster-advanced-source-settings' },
	};
	env.doc.dispatchDocumentEvent('htmx:beforeSwap', swap);
	assert.equal(swap.swapOverride, 'outerHTML show:none');
	assert.equal(swap.pathInfo.anchor, null);
	env.doc.dispatchDocumentEvent('htmx:afterRequest', {
		elt: env.doc.body,
		xhr: followUp,
		successful: true,
	});
	env.doc.dispatchDocumentEvent('htmx:afterSettle', { xhr: followUp });
	assert.deepEqual(
		scrolled,
		[640],
		'The scroll position from before the Dialog opened returns.'
	);
});

test('Step 2 install progress clears when the submit is cancelled before any request starts', async () => {
	const { env, confirmBtn } = await bootStepTwo();
	env.form.requestSubmit = () => {
		env.triggerSubmit(env.submitButton).then((event) => {
			event.preventDefault();
		});
	};
	confirmBtn.dispatchClick();
	assert.equal(confirmBtn.getAttribute('aria-busy'), 'true');
	await new Promise((resolve) => setTimeout(resolve, 5));
	assert.equal(confirmBtn.getAttribute('aria-busy'), null);
	assert.equal(
		confirmBtn.hasAttribute('data-ran-booster-progress-held'),
		false
	);
});

test('Use releases shows checking progress during preflight without being disabled', async () => {
	let resolveFetch;
	const env = bootSwitchRuntime({
		fetchImpl() {
			return new Promise((resolve) => {
				resolveFetch = resolve;
			});
		},
	});
	env.submitButton.textContent = 'Use releases';
	const pending = env.triggerSubmit();
	assert.equal(env.submitButton.disabled, false);
	assert.equal(env.submitButton.getAttribute('aria-busy'), 'true');
	assert.equal(env.submitButton.textContent, 'Checking…');
	assert.equal(
		env.submitButton.classList.contains('ran-booster-update-is-active'),
		true
	);
	const repeat = env.submitButton.dispatchClick();
	assert.equal(repeat.defaultPrevented, true);

	resolveFetch(newerReleasePayload());
	await pending;
	assert.equal(env.submitButton.getAttribute('aria-busy'), null);
	assert.equal(env.submitButton.textContent, 'Use releases');
	assert.equal(
		env.submitButton.classList.contains('ran-booster-update-is-active'),
		false
	);
	assert.equal(env.dialogs.length, 1);
	assert.equal(env.confirmStep.hidden, true);
});

test('opening the confirmation Dialog leaves the card height and steps unchanged', async () => {
	const env = bootSwitchRuntime({
		async fetchImpl() {
			return newerReleasePayload();
		},
	});
	env.panel.getBoundingClientRect = () => ({ height: 120 });
	await env.triggerSubmit();
	assert.equal(env.dialogs.length, 1);
	assert.equal(env.checkStep.hidden, false);
	assert.equal(env.confirmStep.hidden, true);
	assert.equal(env.panel.style.height, undefined);
	assert.equal(
		env.panel.classList.contains('ran-booster-switch-panel--resizing'),
		false
	);
});

// ============================================================================
// Release select (#1658)
// ============================================================================

function switchListCandidate(id, version, relationship, extra = {}) {
	return {
		release_id: id,
		tag: 'v' + version,
		version,
		prerelease: false,
		published_at: '2026-07-20T00:00:00Z',
		version_relationship: relationship,
		zip_count: 1,
		artifact_identity: 'asset-' + version,
		artifact_sha256: 'a'.repeat(64),
		latest_eligible: false,
		...extra,
	};
}

function jsonResponse(payload) {
	return {
		ok: true,
		async json() {
			return payload;
		},
	};
}

function listingPayload(candidates) {
	return {
		successful: true,
		code: candidates.length
			? 'release_candidates_available'
			: 'no_releases',
		data: { installed_version: '1.4.0', candidates },
	};
}

const optionLabels = (select) =>
	select.children.map((option) => option.textContent);

test('Release select lists eligible releases on open with the managed labels, keeps a single release, and hides when none qualify', async () => {
	const requests = [];
	let listing = listingPayload([
		switchListCandidate('rel-2.0.0', '2.0.0', 'newer', {
			latest_eligible: true,
		}),
		switchListCandidate('rel-2.1.0-beta.1', '2.1.0-beta.1', 'newer', {
			prerelease: true,
		}),
		switchListCandidate('rel-1.9.0', '1.9.0', 'newer', { zip_count: 2 }),
		switchListCandidate('rel-1.8.0', '1.8.0', 'newer', {
			artifact_sha256: '',
		}),
		switchListCandidate('rel-1.4.0', '1.4.0', 'same', {
			tag: 'release-1.4.0',
		}),
		switchListCandidate('rel-1.3.0', '1.3.0', 'older'),
	]);
	const boot = () =>
		bootSwitchRuntime({
			domOptions: { hasKept: true, includeReleaseSelect: true },
			async fetchImpl(url, init) {
				const body = new URLSearchParams(init.body);
				requests.push(body);
				return jsonResponse(listing);
			},
		});
	const env = boot();
	assert.equal(requests.length, 0, 'Nothing is listed while closed.');
	assert.equal(env.releaseField.hidden, true);

	env.openDisclosure();
	assert.equal(requests.length, 1, 'A kept check only lists releases.');
	const params = requests[0];
	assert.equal(
		params.get('action'),
		'ran_booster_managed_release_list_candidates'
	);
	assert.equal(params.get('view_source'), 'branch');
	assert.equal(params.get('release_channel'), 'stable');
	assert.equal(params.get('_wpnonce'), 'list-stable');
	assert.equal(params.get('expected_type'), 'plugin');
	assert.equal(params.get('expected_identifier'), 'example/example.php');
	assert.equal(params.get('expected_source_revision'), '3');
	// Loading keeps the field in place, busy and disabled.
	assert.equal(env.releaseField.hidden, false);
	assert.equal(env.releaseSelect.disabled, true);
	assert.equal(env.releaseSelect.getAttribute('aria-busy'), 'true');
	assert.deepEqual(optionLabels(env.releaseSelect), ['Loading releases…']);

	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.releaseSelect.disabled, false);
	assert.equal(env.releaseSelect.getAttribute('aria-busy'), null);
	assert.deepEqual(optionLabels(env.releaseSelect), [
		'2.0.0 · Latest stable · Newer than installed',
		'1.4.0 · release-1.4.0 · Installed',
		'1.3.0 · Older than installed',
	]);
	assert.equal(env.releaseSelect.value, 'rel-1.4.0');
	assert.equal(env.releaseMessage.hidden, true);

	// Reopening does not list again.
	env.closeDisclosure();
	env.openDisclosure();
	assert.equal(requests.length, 1);

	// One eligible release still shows the select.
	listing = listingPayload([
		switchListCandidate('rel-1.4.0', '1.4.0', 'same', {
			latest_eligible: true,
		}),
	]);
	const single = boot();
	single.openDisclosure();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(single.releaseField.hidden, false);
	assert.deepEqual(optionLabels(single.releaseSelect), [
		'1.4.0 · Latest stable · Installed',
	]);

	// No eligible release hides the field.
	listing = listingPayload([
		switchListCandidate('rel-1.9.0', '1.9.0', 'newer', { zip_count: 0 }),
	]);
	const none = boot();
	none.openDisclosure();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(none.releaseField.hidden, true);
	assert.equal(none.releaseSelect.children.length, 0);

	// A failed listing says so without a select to choose from.
	listing = { successful: false, code: 'unable_to_check', data: {} };
	const failed = boot();
	failed.openDisclosure();
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(failed.releaseField.hidden, false);
	assert.equal(failed.releaseSelect.children.length, 0);
	assert.equal(failed.releaseMessage.hidden, false);
	assert.equal(
		failed.releaseMessage.textContent,
		"Releases couldn't be loaded."
	);
});

test('toggling Include preview releases refreshes the Release select in place and ignores a superseded listing', async () => {
	const pending = [];
	const env = bootSwitchRuntime({
		domOptions: { hasKept: true, includeReleaseSelect: true },
		fetchImpl(_url, init) {
			return new Promise((resolve) => {
				pending.push({ body: new URLSearchParams(init.body), resolve });
			});
		},
	});
	const of = (action) =>
		pending.filter((entry) => entry.body.get('action') === action);

	env.openDisclosure();
	const [stableList] = of('ran_booster_managed_release_list_candidates');
	assert.equal(stableList.body.get('release_channel'), 'stable');

	env.channelToggle.checked = true;
	env.channelToggle.dispatchChange();
	const lists = of('ran_booster_managed_release_list_candidates');
	assert.equal(lists.length, 2);
	assert.equal(lists[1].body.get('release_channel'), 'prerelease');
	assert.equal(lists[1].body.get('_wpnonce'), 'list-preview');
	assert.equal(of('ran_booster_release_switch_check').length, 1);
	assert.equal(env.releaseSelect.disabled, true);
	assert.equal(env.releaseSelect.getAttribute('aria-busy'), 'true');

	// The superseded Stable listing lands late and changes nothing.
	stableList.resolve(
		jsonResponse(
			listingPayload([
				switchListCandidate('rel-2.0.0', '2.0.0', 'newer', {
					latest_eligible: true,
				}),
			])
		)
	);
	await new Promise((r) => setTimeout(r, 0));
	assert.deepEqual(optionLabels(env.releaseSelect), ['Loading releases…']);
	assert.equal(env.releaseSelect.disabled, true);

	lists[1].resolve(
		jsonResponse(
			listingPayload([
				switchListCandidate(
					'rel-2.1.0-beta.1',
					'2.1.0-beta.1',
					'newer',
					{
						prerelease: true,
						latest_eligible: true,
					}
				),
				switchListCandidate('rel-2.0.0', '2.0.0', 'newer'),
			])
		)
	);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.releaseSelect.disabled, false);
	assert.deepEqual(optionLabels(env.releaseSelect), [
		'2.1.0-beta.1 · Latest pre-release · Newer than installed',
		'2.0.0 · Newer than installed',
	]);
	assert.equal(env.releaseSelect.value, 'rel-2.1.0-beta.1');

	// Recheck refreshes the list on the same track and keeps the choice.
	env.releaseSelect.value = 'rel-2.0.0';
	of('ran_booster_release_switch_check')[0].resolve(
		jsonResponse({ successful: true, code: 'ready', data: {} })
	);
	await new Promise((r) => setTimeout(r, 0));
	await env.triggerFormSubmit(env.checkForm, env.recheckButton);
	const refreshed = of('ran_booster_managed_release_list_candidates');
	assert.equal(refreshed.length, 3);
	assert.equal(refreshed[2].body.get('release_channel'), 'prerelease');
	refreshed[2].resolve(
		jsonResponse(
			listingPayload([
				switchListCandidate(
					'rel-2.1.0-beta.1',
					'2.1.0-beta.1',
					'newer',
					{
						prerelease: true,
						latest_eligible: true,
					}
				),
				switchListCandidate('rel-2.0.0', '2.0.0', 'newer'),
			])
		)
	);
	await new Promise((r) => setTimeout(r, 0));
	assert.equal(env.releaseSelect.value, 'rel-2.0.0');
});

function bootSelectedReleaseSwitch(preflightData) {
	const preflights = [];
	const env = bootSwitchRuntime({
		domOptions: { hasKept: true, includeReleaseSelect: true },
		async fetchImpl(_url, init) {
			const body = new URLSearchParams(init.body);
			if (body.get('action') === 'ran_booster_release_switch_preflight') {
				preflights.push(body);
				return jsonResponse({
					successful: true,
					code: 'ready',
					data: preflightData(body),
				});
			}
			return jsonResponse(
				listingPayload([
					switchListCandidate('rel-2.0.0', '2.0.0', 'newer', {
						latest_eligible: true,
					}),
					switchListCandidate('rel-1.3.0', '1.3.0', 'older'),
				])
			);
		},
	});
	return { env, preflights };
}

const signedOption = (id, version, relationship, extra = {}) => ({
	installed_version: '1.4.0',
	confirmed_installed_version: '1.4.0',
	release_version: version,
	release_identity: id,
	release_tag: 'v' + version,
	artifact_identity: 'asset-' + version,
	artifact_sha256: 'a'.repeat(64),
	confirmed_release_nonce: 'nonce-' + id,
	relationship,
	version_relationship: relationship,
	channel: 'stable',
	fallback_message: '',
	...extra,
});

test('Use releases preflights the selected older release and confirms exactly that release with its consent', async () => {
	const { env, preflights } = bootSelectedReleaseSwitch(() =>
		signedOption('rel-1.3.0', '1.3.0', 'older')
	);
	const submitted = [];
	env.form.requestSubmit = () => submitted.push(true);
	env.openDisclosure();
	await new Promise((r) => setTimeout(r, 0));
	env.releaseSelect.value = 'rel-1.3.0';

	await env.triggerSubmit();
	assert.equal(preflights.length, 1);
	assert.equal(preflights[0].get('release_id'), 'rel-1.3.0');
	assert.equal(preflights[0].get('release_tag'), 'v1.3.0');
	assert.equal(preflights[0].get('release_channel'), 'stable');
	assert.equal(env.dialogs.length, 1);
	assert.match(
		env.confirmStep.textContent,
		/Installed: 1\.4\.0\. Selected release: 1\.3\.0\./
	);
	assert.doesNotMatch(env.confirmStep.textContent, /latest/i);
	assert.match(env.confirmStep.textContent, /main @ a1b2c3d → v1\.3\.0/);
	assert.equal(
		env.confirmStep.querySelector('[data-ran-booster-switch-choice]'),
		null,
		'A chosen release is confirmed on its own.'
	);
	const confirm = env.confirmStep.querySelector(
		'[data-ran-booster-switch-confirm]'
	);
	assert.equal(confirm.textContent, 'Install 1.3.0');
	assert.equal(confirm.disabled, true);
	checkConsents(env.confirmStep);
	confirm.dispatchClick();
	assert.equal(submitted.length, 1);
	const hidden = (name) =>
		env.form.querySelector(`input[type="hidden"][name="${name}"]`)?.value;
	assert.equal(hidden('confirmed_release_identity'), 'rel-1.3.0');
	assert.equal(hidden('confirmed_release_tag'), 'v1.3.0');
	assert.equal(hidden('confirmed_release_nonce'), 'nonce-rel-1.3.0');
	assert.equal(hidden('confirmed_release_older'), '1');
	assert.equal(hidden('confirm_older_release'), '1');
	assert.equal(hidden('switch_release_choice'), 'older');
	assert.equal(hidden('artifact_identity'), 'asset-1.3.0');
});

test('Use releases with the latest release selected keeps the latest wording and fallback choice', async () => {
	const { env, preflights } = bootSelectedReleaseSwitch(() =>
		signedOption('rel-2.0.0', '2.0.0', 'newer', {
			matching_release: signedOption('rel-1.3.0', '1.3.0', 'older'),
		})
	);
	env.openDisclosure();
	await new Promise((r) => setTimeout(r, 0));

	await env.triggerSubmit();
	assert.equal(preflights[0].get('release_id'), 'rel-2.0.0');
	assert.match(
		env.confirmStep.textContent,
		/Latest eligible release: 2\.0\.0\./
	);
	assert.equal(
		env.confirmStep.querySelector('[data-ran-booster-switch-confirm]')
			.textContent,
		'Upgrade to 2.0.0 (latest)'
	);
	assert.ok(
		env.confirmStep.querySelector('[data-ran-booster-switch-choice]')
	);
});

test('a preflight answer for a different release than the selected one fails closed', async () => {
	const { env } = bootSelectedReleaseSwitch(() =>
		signedOption('rel-2.0.0', '2.0.0', 'newer')
	);
	env.openDisclosure();
	await new Promise((r) => setTimeout(r, 0));
	env.releaseSelect.value = 'rel-1.3.0';

	await env.triggerSubmit();
	assert.equal(env.dialogs.length, 0);
	assert.equal(env.doc.sharedErrorHost.hidden, false);
});
