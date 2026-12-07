import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

const COMMIT_SHA = 'abcdef1234567890abcdef1234567890abcdef12';

function createFakeDom({
	ariaDisabled = 'false',
	targetBranch = 'main',
	subdirectory = '',
	startsOpen = false,
	mountedDisclosure = false,
	reviewAriaDisabled = 'false',
	reviewLabel = 'Review 2.0.0',
	reviewReason = '',
	checkDisabled = false,
	includeNativeUpdate = true,
	includeManagedBrowser = false,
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
			this.required = false;
			this.open = false;
			this.type = '';
			this.name = '';
			this.value = '';
			this.href = '';
			this.action = '';
			this.method = '';
			this.id = '';
			this.className = '';
			this.classList = new FakeClassList(this);
			this._textContent = '';
			this.focused = false;
			this.submittedWith = null;
			this.tabIndex = 0;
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
			this.attributes.set(name, String(value));
			if (name === 'id') {
				this.id = String(value);
			}
			if (name === 'action') {
				this.action = String(value);
			}
			if (name === 'open') {
				this.open = true;
			}
		}

		getAttribute(name) {
			if (name === 'id' && this.id) {
				return this.id;
			}
			if (name === 'action' && this.action) {
				return this.action;
			}
			return this.attributes.has(name) ? this.attributes.get(name) : null;
		}

		hasAttribute(name) {
			if (name === 'open' && this.open) {
				return true;
			}
			return this.attributes.has(name);
		}

		removeAttribute(name) {
			this.attributes.delete(name);
			if (name === 'open') {
				this.open = false;
			}
		}

		appendChild(node) {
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
				this.appendChild(node);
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

		remove() {
			if (this.parentNode) {
				const idx = this.parentNode.children.indexOf(this);
				if (idx !== -1) {
					this.parentNode.children.splice(idx, 1);
				}
				this.parentNode = null;
			}
		}

		addEventListener(type, fn) {
			const list = this.listeners.get(type) || [];
			list.push(fn);
			this.listeners.set(type, list);
		}

		dispatchEvent(event) {
			const ev = {
				target: this,
				defaultPrevented: false,
				propagationStopped: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
				stopPropagation() {
					this.propagationStopped = true;
				},
				...event,
			};
			for (const fn of this.listeners.get(ev.type) || []) {
				fn(ev);
			}
			return !ev.defaultPrevented;
		}

		click() {
			const ev = {
				type: 'click',
				target: this,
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
				if (entry.type === 'click' && entry.capture) {
					entry.listener(ev);
				}
			}
			if (!ev.propagationStopped) {
				for (const fn of this.listeners.get('click') || []) {
					fn(ev);
				}
			}
			return ev;
		}

		dispatchChange() {
			for (const fn of this.listeners.get('change') || []) {
				fn({ target: this });
			}
		}

		focus() {
			this.focused = true;
		}

		contains(node) {
			return (
				this === node ||
				this.children.some((child) => child.contains(node))
			);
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

		matches(selector) {
			return selector
				.split(',')
				.map((part) => part.trim())
				.some((part) => {
					if (part === 'details') {
						return this.tagName === 'DETAILS';
					}
					if (part === 'summary') {
						return this.tagName === 'SUMMARY';
					}
					if (part.startsWith('#')) {
						return this.id === part.slice(1);
					}
					if (part.startsWith('.')) {
						const attrMatch = part.match(
							/^\.([A-Za-z0-9_-]+)\[([^\]]+)\]$/
						);
						if (attrMatch) {
							return (
								this.classList.contains(attrMatch[1]) &&
								this.matches(`[${attrMatch[2]}]`)
							);
						}
						return this.classList.contains(part.slice(1));
					}
					const attrEq = part.match(/^\[([^=\]]+)="([^"]*)"\]$/);
					if (attrEq) {
						return this.getAttribute(attrEq[1]) === attrEq[2];
					}
					const attrOnly = part.match(/^\[([^\]]+)\]$/);
					if (attrOnly) {
						return this.hasAttribute(attrOnly[1]);
					}
					const inputHidden = part.match(
						/^input\[type="hidden"\]\[name="([^"]+)"\]$/
					);
					if (inputHidden) {
						return (
							this.tagName === 'INPUT' &&
							this.type === 'hidden' &&
							this.name === inputHidden[1]
						);
					}
					const inputName = part.match(/^input\[name="([^"]+)"\]$/);
					if (inputName) {
						return (
							this.tagName === 'INPUT' &&
							this.name === inputName[1]
						);
					}
					const attrWithForm = part.match(
						/^\[([^\]]+)\]\[form="([^"]*)"\]$/
					);
					if (attrWithForm) {
						return (
							this.hasAttribute(attrWithForm[1]) &&
							this.getAttribute('form') === attrWithForm[2]
						);
					}
					return false;
				});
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

	const doc = {
		body: new FakeElement('body'),
		createElement(tag) {
			return new FakeElement(tag);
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
			documentListeners.push({ type, listener, capture });
		},
	};

	const disclosureHost = new FakeElement('div');
	disclosureHost.setAttribute(
		'data-ran-booster-ui-disclosure',
		'package-switch-to-branch'
	);

	let details = null;
	let summary = null;
	let mountedTrigger = null;
	let contentParent = disclosureHost;

	if (mountedDisclosure) {
		mountedTrigger = new FakeElement('button');
		mountedTrigger.type = 'button';
		mountedTrigger.setAttribute(
			'aria-expanded',
			startsOpen ? 'true' : 'false'
		);
		mountedTrigger.addEventListener('click', () => {
			const next =
				mountedTrigger.getAttribute('aria-expanded') === 'true'
					? 'false'
					: 'true';
			mountedTrigger.setAttribute('aria-expanded', next);
			for (const obs of mutationObservers) {
				obs.callback();
			}
		});
		disclosureHost.appendChild(mountedTrigger);
	} else {
		details = new FakeElement('details');
		details.id = 'ran-booster-switch-to-branch';
		details.open = startsOpen;
		if (startsOpen) {
			details.setAttribute('open', '');
		}
		summary = new FakeElement('summary');
		details.appendChild(summary);
		disclosureHost.appendChild(details);
		contentParent = details;
	}

	const panel = new FakeElement('div');
	panel.className = 'ran-booster-release-return';
	panel.setAttribute('data-ran-booster-switch-to-branch-panel', '');
	panel.setAttribute('data-ran-booster-return-subdirectory', subdirectory);
	panel.setAttribute(
		'data-ran-booster-return-cancel-url',
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&source_view=release_asset#ran-booster-advanced-source-settings'
	);

	const chooseStep = new FakeElement('div');
	chooseStep.setAttribute('data-ran-booster-return-step', 'choose');

	const errorNotice = new FakeElement('div');
	errorNotice.setAttribute('data-ran-booster-return-error', '');
	errorNotice.hidden = true;
	const errorMessage = new FakeElement('p');
	errorMessage.setAttribute('data-ran-booster-return-error-message', '');
	errorNotice.appendChild(errorMessage);
	chooseStep.appendChild(errorNotice);

	const form = new FakeElement('form');
	form.id = 'ran-booster-return-branch-form';
	form.action = '/wp-admin/admin-post.php';
	form.className =
		'ran-booster-release-return-form ran-booster-source-transition';
	form.setAttribute(
		'data-ran-booster-return-preflight-url',
		'/wp-admin/admin-ajax.php'
	);
	form.setAttribute(
		'data-ran-booster-return-preflight-action',
		'ran_booster_branch_return_preflight'
	);
	form.setAttribute(
		'data-ran-booster-return-lookup-action',
		'ran_booster_branch_return_lookup'
	);
	form.setAttribute('data-ran-booster-return-preflight-nonce', 'pf-ret-1');

	for (const [name, value] of [
		['action', 'ran_booster_release_return_to_branch'],
		['_wpnonce', 'initial-return-nonce'],
		['expected_type', 'plugin'],
		['expected_identifier', 'example/example.php'],
		['expected_source_revision', '4'],
	]) {
		const hidden = new FakeElement('input');
		hidden.type = 'hidden';
		hidden.name = name;
		hidden.value = value;
		form.appendChild(hidden);
	}

	const branchInput = new FakeElement('input');
	branchInput.type = 'text';
	branchInput.name = 'target_branch';
	branchInput.value = targetBranch;
	form.appendChild(branchInput);

	const lookupButton = new FakeElement('button');
	lookupButton.type = 'submit';
	lookupButton.name = 'return_branch_action';
	lookupButton.value = 'lookup';
	lookupButton.textContent = 'Look up';
	lookupButton.setAttribute('data-ran-booster-return-lookup', '');
	lookupButton.setAttribute('data-ran-booster-busy-label', 'Looking up…');
	form.appendChild(lookupButton);

	const lookupStatus = new FakeElement('p');
	lookupStatus.setAttribute('data-ran-booster-return-lookup-status', '');
	lookupStatus.hidden = true;
	form.appendChild(lookupStatus);

	chooseStep.appendChild(form);

	const footer = new FakeElement('div');
	footer.className = 'ran-booster-switch-panel__footer';

	const submitButton = new FakeElement('button');
	submitButton.type = 'submit';
	submitButton.textContent = 'Use branch';
	submitButton.setAttribute('form', form.id);
	submitButton.setAttribute('data-ran-booster-use-branch', '');
	submitButton.setAttribute('aria-disabled', ariaDisabled);
	submitButton.form = form;
	footer.appendChild(submitButton);

	const cancelLink = new FakeElement('a');
	cancelLink.href = '#ran-booster-advanced-source-settings';
	cancelLink.textContent = 'Cancel';
	cancelLink.setAttribute('data-ran-booster-return-cancel', '');
	footer.appendChild(cancelLink);

	chooseStep.appendChild(footer);

	const confirmStep = new FakeElement('div');
	confirmStep.setAttribute('data-ran-booster-return-step', 'confirm');
	confirmStep.hidden = true;

	panel.append(chooseStep, confirmStep);
	contentParent.appendChild(panel);
	doc.body.appendChild(disclosureHost);

	// Release readiness Check now form
	const checkForm = new FakeElement('form');
	checkForm.className = 'ran-booster-release-check-form';
	const checkWrapper = new FakeElement('span');
	checkWrapper.className = 'ran-booster-reason-tooltip';
	const checkNowButton = new FakeElement('button');
	checkNowButton.type = 'submit';
	checkNowButton.id = 'ran-booster-release-readiness-check';
	checkNowButton.disabled = checkDisabled;
	checkNowButton.setAttribute(
		'aria-disabled',
		checkDisabled ? 'true' : 'false'
	);
	checkNowButton.textContent = 'Check now';
	const checkReason = new FakeElement('span');
	checkReason.id = 'ran-booster-release-readiness-check-reason';
	checkReason.className = 'ran-booster-reason-tooltip__bubble';
	checkReason.setAttribute('data-ran-booster-release-check-reason', '');
	checkReason.hidden = true;
	checkWrapper.append(checkNowButton, checkReason);
	checkForm.appendChild(checkWrapper);
	doc.body.appendChild(checkForm);

	// Update source footer: Review <version> + Update to %s
	const reviewWrapper = new FakeElement('span');
	reviewWrapper.className = 'ran-booster-reason-tooltip';
	if (reviewAriaDisabled === 'true') {
		reviewWrapper.setAttribute('data-ran-booster-reason-tooltip', '');
	}
	const reviewButton = new FakeElement('button');
	reviewButton.type = 'button';
	reviewButton.className = 'ran-wp-ui-button is-outline';
	reviewButton.textContent = reviewLabel;
	reviewButton.setAttribute('data-ran-booster-managed-release-review', '');
	reviewButton.setAttribute('aria-disabled', reviewAriaDisabled);
	if (reviewAriaDisabled === 'true' && reviewReason) {
		reviewButton.setAttribute(
			'aria-describedby',
			'ran-booster-managed-release-review-reason'
		);
		reviewButton.setAttribute('title', reviewReason);
	}
	const reviewReasonEl = new FakeElement('span');
	reviewReasonEl.id = 'ran-booster-managed-release-review-reason';
	reviewReasonEl.className = 'ran-booster-reason-tooltip__bubble';
	reviewReasonEl.setAttribute(
		'data-ran-booster-managed-release-review-reason',
		''
	);
	reviewReasonEl.textContent = reviewReason;
	reviewReasonEl.hidden = true;
	reviewWrapper.append(reviewButton, reviewReasonEl);
	doc.body.appendChild(reviewWrapper);

	let nativeUpdateLink = null;
	let nativeUpdateReason = null;
	if (includeNativeUpdate) {
		const updateWrapper = new FakeElement('span');
		updateWrapper.className = 'ran-booster-reason-tooltip';
		nativeUpdateLink = new FakeElement('a');
		nativeUpdateLink.href = '/wp-admin/plugins.php?action=update-selected';
		nativeUpdateLink.textContent = 'Update to 2.0.0';
		nativeUpdateLink.setAttribute(
			'data-ran-booster-managed-release-native-update',
			''
		);
		nativeUpdateReason = new FakeElement('span');
		nativeUpdateReason.id =
			'ran-booster-managed-release-native-update-reason';
		nativeUpdateReason.className = 'ran-booster-reason-tooltip__bubble';
		nativeUpdateReason.setAttribute(
			'data-ran-booster-managed-release-native-update-reason',
			''
		);
		nativeUpdateReason.hidden = true;
		updateWrapper.append(nativeUpdateLink, nativeUpdateReason);
		doc.body.appendChild(updateWrapper);
	}

	let managedBrowser = null;
	if (includeManagedBrowser) {
		managedBrowser = new FakeElement('div');
		managedBrowser.setAttribute(
			'data-ran-booster-managed-release-browser',
			''
		);
		managedBrowser.dataset = {
			ranBoosterManagedReleaseBrowserDisabled: 'false',
			ranBoosterManagedReleaseType: 'plugin',
			ranBoosterManagedReleaseIdentifier: 'example/example.php',
			ranBoosterManagedReleaseRevision: '4',
			ranBoosterManagedReleaseChannel: 'stable',
			ranBoosterManagedReleaseListNonce: 'list-nonce-1',
			ranBoosterManagedReleaseInspectNonce: 'inspect-nonce-1',
			ranBoosterManagedReleaseAjaxUrl: '/wp-admin/admin-ajax.php',
			ranBoosterManagedReleasePostUrl: '/wp-admin/admin-post.php',
			ranBoosterManagedReleaseOlder: 'false',
		};
		const candidateList = new FakeElement('div');
		candidateList.setAttribute(
			'data-ran-booster-managed-release-candidate-list',
			''
		);
		const candidatesFieldset = new FakeElement('fieldset');
		candidatesFieldset.setAttribute(
			'data-ran-booster-managed-release-candidates',
			''
		);
		candidatesFieldset.hidden = true;
		candidatesFieldset.appendChild(candidateList);
		managedBrowser.appendChild(candidatesFieldset);
		doc.body.appendChild(managedBrowser);
	}

	return {
		doc,
		disclosureHost,
		details,
		summary,
		mountedTrigger,
		panel,
		chooseStep,
		confirmStep,
		errorNotice,
		errorMessage,
		form,
		branchInput,
		lookupButton,
		lookupStatus,
		submitButton,
		cancelLink,
		checkForm,
		checkNowButton,
		checkReason,
		reviewButton,
		reviewReasonEl,
		nativeUpdateLink,
		nativeUpdateReason,
		documentListeners,
		mutationObservers,
	};
}

function bootPanelRuntime({ fetchImpl, openDialogImpl, ...domOptions } = {}) {
	const dom = createFakeDom(domOptions);

	class FakeMutationObserver {
		constructor(callback) {
			this.callback = callback;
			dom.mutationObservers.push(this);
		}
		observe() {}
		disconnect() {}
	}

	class FakeFormData {
		constructor() {
			this.params = new URLSearchParams();
		}
		append(k, v) {
			this.params.append(k, String(v));
		}
		toString() {
			return this.params.toString();
		}
	}

	const win = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
			origin: 'https://example.test',
		},
		wp: {
			i18n: {
				__(text) {
					return text;
				},
				sprintf(format, ...args) {
					let out = format.replace(/%(\d+)\$s/g, (_, idx) =>
						String(args[Number(idx) - 1] ?? '')
					);
					let i = 0;
					out = out.replace(/%s/g, () => String(args[i++] ?? ''));
					return out;
				},
			},
		},
		fetch: fetchImpl,
		ranBoosterOpenDialog: openDialogImpl,
		MutationObserver: FakeMutationObserver,
		ranBoosterReasonTooltipInitialized: false,
	};

	const context = {
		window: win,
		document: dom.doc,
		wp: win.wp,
		URL,
		URLSearchParams,
		FormData: FakeFormData,
		Event: class FakeEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
				this.cancelable = Boolean(init.cancelable);
			}
		},
		WeakSet,
		WeakMap,
		JSON,
		setTimeout,
	};
	vm.runInNewContext(source, context);

	const submitEntries = dom.documentListeners.filter(
		(entry) => entry.type === 'submit' && entry.capture === true
	);

	async function triggerSubmit(
		submitter = dom.submitButton,
		targetForm = dom.form
	) {
		const event = {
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

	function setNativeDetailsOpen(open) {
		dom.details.open = open;
		if (open) {
			dom.details.setAttribute('open', '');
		} else {
			dom.details.removeAttribute('open');
		}
		dom.details.dispatchEvent({ type: 'toggle' });
	}

	return { ...dom, win, triggerSubmit, setNativeDetailsOpen };
}

test('source removes legacy return-to-branch dialog and currently active copy', () => {
	assert.doesNotMatch(source, /openReturnConfirmationDialog/);
	assert.doesNotMatch(source, /Branch currently active\./);
	assert.doesNotMatch(source, /Releases currently active\./);
});

test('newer branch preflight renders inline Step 2 confirmation without opening a modal dialog', async () => {
	const fetchCalls = [];
	let dialogOpened = 0;

	const env = bootPanelRuntime({
		targetBranch: 'develop',
		subdirectory: 'packages/plugin',
		startsOpen: true,
		async fetchImpl(url, init) {
			fetchCalls.push({ url, body: String(init.body) });
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'develop',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '1.2.0',
							installed_version: '1.0.0',
							relationship: 'newer',
							confirmed_return_nonce: 'signed-ret-1',
							return_nonce: 'fresh-return-nonce',
						},
					};
				},
			};
		},
		openDialogImpl() {
			dialogOpened += 1;
			return null;
		},
	});

	const ev = await env.triggerSubmit();
	assert.equal(ev.defaultPrevented, true);
	assert.equal(ev.propagationStopped, true);
	assert.equal(dialogOpened, 0);
	assert.equal(fetchCalls.length, 1);

	const params = new URLSearchParams(fetchCalls[0].body);
	assert.equal(params.get('action'), 'ran_booster_branch_return_preflight');
	assert.equal(params.get('_wpnonce'), 'pf-ret-1');
	assert.equal(params.get('expected_type'), 'plugin');
	assert.equal(params.get('expected_identifier'), 'example/example.php');
	assert.equal(params.get('expected_source_revision'), '4');
	assert.equal(params.get('target_branch'), 'develop');

	assert.equal(env.chooseStep.hidden, true);
	assert.equal(env.confirmStep.hidden, false);
	const heading = env.confirmStep.querySelector(
		'#ran-booster-return-confirmation-heading'
	);
	assert.ok(heading);
	assert.equal(heading.textContent, 'Switch to Branch?');
	assert.equal(heading.focused, true);
	assert.match(
		env.confirmStep.textContent,
		/Branch develop found @ abcdef1\./
	);
	assert.match(
		env.confirmStep.textContent,
		/Version 1\.2\.0 found in subdirectory packages\/plugin\./
	);
	assert.match(
		env.confirmStep.textContent,
		/Installed: 1\.0\.0 → Branch develop @ abcdef1 \(1\.2\.0\)\./
	);
	assert.match(
		env.confirmStep.textContent,
		/New releases are no longer offered as updates on this site\./
	);
	assert.match(
		env.confirmStep.textContent,
		/Installs immediately\. After switching, Updates will be set to Manual\. Existing repository webhook configuration is unchanged\./
	);

	const confirmForm = env.confirmStep.querySelector(
		'.ran-booster-switch-confirmation__form'
	);
	assert.ok(confirmForm);
	assert.equal(
		confirmForm.querySelector('input[type="hidden"][name="_wpnonce"]')
			?.value,
		'fresh-return-nonce'
	);
	assert.equal(
		confirmForm.querySelector('input[type="hidden"][name="confirm_return"]')
			?.value,
		'1'
	);
	assert.equal(
		confirmForm.querySelector(
			'input[type="hidden"][name="confirmed_branch"]'
		)?.value,
		'develop'
	);
	assert.equal(
		confirmForm.querySelector(
			'input[type="hidden"][name="confirmed_commit"]'
		)?.value,
		COMMIT_SHA
	);
	assert.equal(
		confirmForm.querySelector(
			'input[type="hidden"][name="confirmed_branch_version"]'
		)?.value,
		'1.2.0'
	);
	assert.equal(
		confirmForm.querySelector(
			'input[type="hidden"][name="confirmed_installed_version"]'
		)?.value,
		'1.0.0'
	);
	assert.equal(
		confirmForm.querySelector(
			'input[type="hidden"][name="confirmed_branch_older"]'
		)?.value,
		'0'
	);
	assert.equal(
		confirmForm.querySelector(
			'input[type="hidden"][name="confirmed_return_nonce"]'
		)?.value,
		'signed-ret-1'
	);

	const confirmBtn = confirmForm.querySelector(
		'[data-ran-booster-return-confirm-submit]'
	);
	assert.equal(confirmBtn.textContent, 'Switch and update to 1.2.0');
	assert.equal(confirmBtn.disabled, false);

	const cancelBtn = confirmForm.querySelector(
		'[data-ran-booster-return-cancel]'
	);
	assert.ok(cancelBtn);
	assert.match(cancelBtn.className, /\bis-neutral\b/);
	assert.match(cancelBtn.className, /\bis-outline\b/);
	assert.doesNotMatch(cancelBtn.className, /\bis-minimal\b/);
});

test('same branch version renders reinstall copy without older checkbox', async () => {
	const env = bootPanelRuntime({
		targetBranch: '',
		startsOpen: true,
		async fetchImpl(_url, init) {
			const params = new URLSearchParams(String(init.body));
			assert.equal(params.get('target_branch'), '');
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'main',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '1.0.0',
							installed_version: '1.0.0',
							relationship: 'same',
							confirmed_return_nonce: 'signed-same',
							return_nonce: 'ret-same',
						},
					};
				},
			};
		},
	});

	await env.triggerSubmit();
	assert.match(
		env.confirmStep.textContent,
		/Same version: this replaces the installed files with the branch code\./
	);
	assert.equal(
		env.confirmStep.querySelector('input[name="confirm_older_branch"]'),
		null
	);
	const confirmBtn = env.confirmStep.querySelector(
		'[data-ran-booster-return-confirm-submit]'
	);
	assert.equal(confirmBtn.textContent, 'Switch and reinstall 1.0.0');
	assert.equal(confirmBtn.disabled, false);
});

test('older branch requires consent checkbox before enabling downgrade submit', async () => {
	const env = bootPanelRuntime({
		startsOpen: true,
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'legacy',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '0.9.0',
							installed_version: '1.0.0',
							relationship: 'older',
							confirmed_return_nonce: 'signed-older',
							return_nonce: 'ret-older',
						},
					};
				},
			};
		},
	});

	await env.triggerSubmit();
	assert.match(
		env.confirmStep.textContent,
		/This branch version is older than what's installed\. Switching replaces the code but cannot roll back database changes\. Have a recent database backup ready\./
	);
	assert.match(
		env.confirmStep.textContent,
		/I understand the database won't be rolled back\./
	);

	const checkbox = env.confirmStep.querySelector(
		'input[name="confirm_older_branch"]'
	);
	const confirmBtn = env.confirmStep.querySelector(
		'[data-ran-booster-return-confirm-submit]'
	);
	assert.ok(checkbox);
	assert.equal(confirmBtn.textContent, 'Switch and downgrade to 0.9.0');
	assert.equal(confirmBtn.disabled, true);

	checkbox.checked = true;
	checkbox.dispatchChange();
	assert.equal(confirmBtn.disabled, false);
	assert.equal(
		env.confirmStep.querySelector(
			'input[type="hidden"][name="confirmed_branch_older"]'
		)?.value,
		'1'
	);
});

test('Change branch returns to Step 1 and focuses target_branch', async () => {
	const env = bootPanelRuntime({
		startsOpen: true,
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						data: {
							branch: 'main',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '1.1.0',
							installed_version: '1.0.0',
							relationship: 'newer',
							confirmed_return_nonce: 'signed-change',
							return_nonce: 'ret-change',
						},
					};
				},
			};
		},
	});

	await env.triggerSubmit();
	assert.equal(env.chooseStep.hidden, true);
	assert.equal(env.confirmStep.hidden, false);

	const changeBtn = env.confirmStep.querySelector(
		'[data-ran-booster-return-change-branch]'
	);
	assert.ok(changeBtn);
	changeBtn.click();

	assert.equal(env.chooseStep.hidden, false);
	assert.equal(env.confirmStep.hidden, true);
	assert.equal(env.confirmStep.children.length, 0);
	assert.equal(env.branchInput.focused, true);
});

test('Look up resolves explicit branch, prefills blank default branch, and reports not found errors inline', async () => {
	const requests = [];
	const responses = [
		{
			successful: true,
			data: {
				branch: 'develop',
				commit: COMMIT_SHA,
				short_commit: 'abcdef1',
				is_default: false,
				message: 'Branch develop found @ abcdef1.',
			},
		},
		{
			successful: true,
			data: {
				branch: 'main',
				commit: COMMIT_SHA,
				short_commit: 'abcdef1',
				is_default: true,
				message: 'Default branch main found @ abcdef1.',
			},
		},
		{
			successful: false,
			data: {
				message:
					'Branch not found in the repository. Check the branch name and try again.',
			},
		},
	];
	let idx = 0;

	const env = bootPanelRuntime({
		targetBranch: 'develop',
		startsOpen: true,
		async fetchImpl(url, init) {
			requests.push({ url, body: String(init.body) });
			const payload = responses[idx++];
			return {
				ok: true,
				async json() {
					return payload;
				},
			};
		},
	});

	await env.triggerSubmit(env.lookupButton);
	assert.equal(requests.length, 1);
	const firstParams = new URLSearchParams(requests[0].body);
	assert.equal(firstParams.get('action'), 'ran_booster_branch_return_lookup');
	assert.equal(firstParams.get('target_branch'), 'develop');
	assert.equal(env.lookupStatus.hidden, false);
	assert.equal(env.lookupStatus.classList.contains('is-ok'), true);
	assert.equal(
		env.lookupStatus.textContent,
		'Branch develop found @ abcdef1.'
	);

	// Blank input resolves and prefills the default branch.
	env.branchInput.value = '';
	await env.triggerSubmit(env.lookupButton);
	const secondParams = new URLSearchParams(requests[1].body);
	assert.equal(secondParams.get('target_branch'), '');
	assert.equal(env.branchInput.value, 'main');
	assert.equal(
		env.lookupStatus.textContent,
		'Default branch main found @ abcdef1.'
	);

	// Not found shows inline error.
	env.branchInput.value = 'missing-branch';
	await env.triggerSubmit(env.lookupButton);
	assert.equal(env.lookupStatus.hidden, false);
	assert.equal(env.lookupStatus.classList.contains('is-error'), true);
	assert.match(env.lookupStatus.textContent, /Branch not found/);
});

test('Enter in Target branch runs Use branch instead of Look up', async () => {
	const actions = [];
	const env = bootPanelRuntime({
		targetBranch: 'develop',
		startsOpen: true,
		async fetchImpl(_url, init) {
			actions.push(new URLSearchParams(String(init.body)).get('action'));
			return {
				ok: true,
				async json() {
					return {
						successful: false,
						data: { message: 'Checked via Use branch.' },
					};
				},
			};
		},
	});
	env.form.requestSubmit = (submitter) => {
		env.triggerSubmit(submitter);
	};

	const keyEv = env.branchInput.dispatchEvent({
		type: 'keydown',
		key: 'Enter',
	});
	assert.equal(
		keyEv,
		false,
		'Enter keydown should prevent native lookup submit.'
	);
	await new Promise((resolve) => setTimeout(resolve, 0));
	assert.deepEqual(actions, ['ran_booster_branch_return_preflight']);
});

test('preflight failure and invalid payload display inline error inside Switch to branch panel', async () => {
	const responses = [
		{
			successful: false,
			data: { message: 'Branch not found in the repository.' },
		},
		{
			successful: true,
			data: { branch: 'main', commit: 'not-a-sha' },
		},
	];
	let idx = 0;

	const env = bootPanelRuntime({
		startsOpen: true,
		async fetchImpl() {
			const payload = responses[idx++];
			return {
				ok: true,
				async json() {
					return payload;
				},
			};
		},
	});

	await env.triggerSubmit();
	assert.equal(env.errorNotice.hidden, false);
	assert.equal(
		env.errorMessage.textContent,
		'Branch not found in the repository.'
	);
	assert.equal(env.confirmStep.hidden, true);

	await env.triggerSubmit();
	assert.equal(env.errorNotice.hidden, false);
	assert.match(
		env.errorMessage.textContent,
		/The target branch could not be checked\./
	);
	assert.equal(env.confirmStep.hidden, true);
});

test('missing fetch falls back to native server-side submit and blocked Use branch cancels submit', async () => {
	const noFetch = bootPanelRuntime({ fetchImpl: undefined });
	const nativeEv = await noFetch.triggerSubmit();
	assert.equal(nativeEv.defaultPrevented, false);

	let fetchCalled = 0;
	const blocked = bootPanelRuntime({
		ariaDisabled: 'true',
		async fetchImpl() {
			fetchCalled += 1;
			return { ok: true, async json() {} };
		},
	});
	const blockedEv = await blocked.triggerSubmit();
	assert.equal(fetchCalled, 0);
	assert.equal(blockedEv.defaultPrevented, true);
});

test('open Switch to branch disables footer actions and Check now, and Cancel or collapse re-enables them', async () => {
	const env = bootPanelRuntime({
		startsOpen: false,
		reviewAriaDisabled: 'false',
		checkDisabled: false,
		includeNativeUpdate: true,
	});

	// Initially closed: all controls enabled.
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), null);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'false');

	// Open disclosure -> all three locked with reason and blocked on click/submit.
	env.setNativeDetailsOpen(true);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'true');
	assert.equal(
		env.reviewReasonEl.textContent,
		'Close Switch to branch to use this action.'
	);
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), 'true');
	assert.equal(
		env.nativeUpdateReason.textContent,
		'Close Switch to branch to use this action.'
	);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'true');
	assert.equal(
		env.checkReason.textContent,
		'Close Switch to branch to use this action.'
	);

	const blockedClick = env.nativeUpdateLink.click();
	assert.equal(blockedClick.defaultPrevented, true);
	const blockedCheckSubmit = await env.triggerSubmit(
		env.checkNowButton,
		env.checkForm
	);
	assert.equal(blockedCheckSubmit.defaultPrevented, true);

	// Clicking Cancel closes disclosure, re-enables all three, and focuses trigger.
	env.cancelLink.click();
	assert.equal(env.details.open, false);
	assert.equal(env.summary.focused, true);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), null);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'false');

	// Re-open, then collapse directly via details toggle -> also re-enables.
	env.setNativeDetailsOpen(true);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'true');
	env.setNativeDetailsOpen(false);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'false');
});

test('mounted CollapsibleCard disclosure open/close locks and unlocks controls and preserves pre-disabled controls', () => {
	const env = bootPanelRuntime({
		mountedDisclosure: true,
		startsOpen: false,
		reviewAriaDisabled: 'true',
		reviewLabel: 'Review release',
		reviewReason:
			'Release review is unavailable until release status and controls are ready.',
		checkDisabled: true,
		includeNativeUpdate: true,
	});

	// Open mounted disclosure via trigger click.
	env.mountedTrigger.click();
	assert.equal(env.mountedTrigger.getAttribute('aria-expanded'), 'true');
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), 'true');
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'true');
	assert.equal(env.checkNowButton.disabled, true);

	// Close via Cancel -> nativeUpdate re-enabled, pre-disabled Review and Check now stay disabled with original reasons!
	env.cancelLink.click();
	assert.equal(env.mountedTrigger.getAttribute('aria-expanded'), 'false');
	assert.equal(env.mountedTrigger.focused, true);
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), null);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'true');
	assert.equal(
		env.reviewReasonEl.textContent,
		'Release review is unavailable until release status and controls are ready.'
	);
	assert.equal(env.checkNowButton.disabled, true);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'true');
});

test('async candidate load while Switch to branch is open stays locked until panel closes', async () => {
	const env = bootPanelRuntime({
		startsOpen: true,
		reviewAriaDisabled: 'true',
		reviewLabel: 'Review release',
		includeManagedBrowser: true,
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'release_candidates_available',
						data: {
							candidates: [
								{
									release_id: 'rel-2',
									tag: 'v2.0.0',
									version: '2.0.0',
									prerelease: false,
									version_relationship: 'newer',
									latest_eligible: true,
								},
							],
						},
					};
				},
			};
		},
	});

	// Wait for managed browser async list fetch to finish.
	await new Promise((resolve) => setTimeout(resolve, 10));
	assert.equal(env.reviewButton.textContent, 'Review 2.0.0');
	assert.equal(
		env.reviewButton.getAttribute('aria-disabled'),
		'true',
		'Review button must remain disabled while Switch to branch is open.'
	);
	assert.equal(
		env.reviewReasonEl.textContent,
		'Close Switch to branch to use this action.'
	);

	// Closing Switch to branch immediately enables Review 2.0.0 with primary style.
	env.setNativeDetailsOpen(false);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env.reviewButton.classList.contains('is-solid'), true);
});
