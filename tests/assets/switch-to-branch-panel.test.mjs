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
	startsOpen = false,
	mountedDisclosure = false,
	reviewAriaDisabled = 'false',
	reviewLabel = 'Review 2.0.0',
	reviewReason = '',
	checkDisabled = false,
	includeNativeUpdate = true,
	includeManagedBrowser = false,
	serverConfirmStep = false,
	serverConfirmOlder = false,
	disclosureDisabled = false,
	disclosureDescribedBy = '',
	webhookTemplate = false,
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

		focus(options) {
			this.focused = true;
			this.focusOptions = options;
		}

		contains(node) {
			return (
				this === node ||
				this.children.some((child) => child.contains(node))
			);
		}

		cloneNode(deep) {
			const copy = new FakeElement(this.tagName);
			copy.className = this.className;
			copy._textContent = this._textContent;
			this.attributes.forEach((value, name) =>
				copy.setAttribute(name, value)
			);
			if (deep) {
				this.children.forEach((child) =>
					copy.appendChild(child.cloneNode(true))
				);
			}
			return copy;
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
		if (disclosureDisabled) {
			disclosureHost.setAttribute(
				'data-ran-booster-disclosure-disabled',
				'true'
			);
			if (disclosureDescribedBy) {
				disclosureHost.setAttribute(
					'data-ran-booster-disclosure-describedby',
					disclosureDescribedBy
				);
			}
		}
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

	const chooseStep = new FakeElement('div');
	chooseStep.setAttribute('data-ran-booster-return-step', 'choose');
	chooseStep.hidden = Boolean(serverConfirmStep);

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

	const branchField = new FakeElement('div');
	branchField.className = 'ran-booster-release-return__branch-field';

	const branchRow = new FakeElement('div');
	branchRow.className = 'ran-booster-release-return__branch-row';

	const branchInput = new FakeElement('input');
	branchInput.id = 'ran-booster-return-target-branch';
	branchInput.type = 'text';
	branchInput.name = 'target_branch';
	branchInput.value = targetBranch;
	branchInput.setAttribute(
		'aria-describedby',
		'ran-booster-release-return-branch-hint'
	);
	branchInput.setAttribute(
		'data-error-target',
		'ran-booster-return-target-branch-error'
	);
	branchRow.appendChild(branchInput);

	const lookupButton = new FakeElement('button');
	lookupButton.type = 'submit';
	lookupButton.name = 'return_branch_action';
	lookupButton.value = 'lookup';
	lookupButton.textContent = 'Look up';
	lookupButton.setAttribute('data-ran-booster-return-lookup', '');
	lookupButton.setAttribute('data-ran-booster-busy-label', 'Looking up…');
	branchRow.appendChild(lookupButton);

	const branchFieldError = new FakeElement('p');
	branchFieldError.id = 'ran-booster-return-target-branch-error';
	branchFieldError.className =
		'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid';
	branchFieldError.setAttribute('data-ran-booster-return-branch-error', '');
	branchFieldError.hidden = true;
	const branchFieldErrorText = new FakeElement('span');
	branchFieldErrorText.setAttribute(
		'data-ran-booster-return-branch-error-text',
		''
	);
	branchFieldError.appendChild(branchFieldErrorText);

	const branchHint = new FakeElement('span');
	branchHint.id = 'ran-booster-release-return-branch-hint';
	branchHint.className = 'description';
	branchHint.textContent =
		'Leave empty to use the repository’s default branch.';

	const lookupStatus = new FakeElement('p');
	lookupStatus.setAttribute('data-ran-booster-return-lookup-status', '');
	lookupStatus.hidden = true;

	branchField.append(branchRow, branchFieldError, branchHint, lookupStatus);
	form.appendChild(branchField);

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
	confirmStep.hidden = !serverConfirmStep;

	let confirmChangeLink = null;
	let confirmOlderCheckbox = null;
	let confirmSubmitButton = null;
	let confirmCancelLink = null;
	if (serverConfirmStep) {
		const container = new FakeElement('div');
		container.className = 'ran-booster-switch-confirmation';
		container.setAttribute('data-ran-booster-return-confirmation', '');
		confirmChangeLink = new FakeElement('a');
		confirmChangeLink.href = '#ran-booster-advanced-source-settings';
		confirmChangeLink.textContent = 'Choose another branch';
		confirmChangeLink.setAttribute(
			'data-ran-booster-return-change-branch',
			''
		);
		const confirmForm = new FakeElement('form');
		confirmForm.className = 'ran-booster-switch-confirmation__form';
		if (serverConfirmOlder) {
			confirmOlderCheckbox = new FakeElement('input');
			confirmOlderCheckbox.type = 'checkbox';
			confirmOlderCheckbox.name = 'confirm_older_branch';
			confirmOlderCheckbox.value = '1';
			confirmOlderCheckbox.setAttribute(
				'data-ran-booster-switch-consent',
				''
			);
			confirmForm.appendChild(confirmOlderCheckbox);
		}
		confirmSubmitButton = new FakeElement('button');
		confirmSubmitButton.type = 'submit';
		confirmSubmitButton.textContent = serverConfirmOlder
			? 'Switch and downgrade to 0.9.0'
			: 'Switch and update to 1.2.0';
		confirmSubmitButton.setAttribute(
			'data-ran-booster-return-confirm-submit',
			''
		);
		confirmCancelLink = new FakeElement('a');
		confirmCancelLink.href = '#ran-booster-advanced-source-settings';
		confirmCancelLink.textContent = 'Cancel';
		confirmCancelLink.setAttribute('data-ran-booster-return-cancel', '');
		const confirmFooter = new FakeElement('div');
		confirmFooter.className = 'ran-booster-switch-panel__footer';
		confirmFooter.append(
			confirmSubmitButton,
			confirmChangeLink,
			confirmCancelLink
		);
		confirmForm.appendChild(confirmFooter);
		container.appendChild(confirmForm);
		confirmStep.appendChild(container);
	}

	if (webhookTemplate) {
		// The server renders the webhook readiness rows into this template.
		const template = new FakeElement('template');
		template.setAttribute('data-ran-booster-return-webhook-readiness', '');
		template.content = new FakeElement('#fragment');
		for (const [label, text] of [
			[
				'Webhook secret',
				'A shared owner webhook secret covers this repository.',
			],
			['Webhook receiver', 'Webhook receiver is ready.'],
		]) {
			const row = new FakeElement('li');
			row.className = 'ran-booster-readiness-item is-ok';
			row.textContent = `${label} ${text}`;
			template.content.appendChild(row);
		}
		panel.appendChild(template);
	}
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
		confirmChangeLink,
		confirmOlderCheckbox,
		confirmSubmitButton,
		confirmCancelLink,
		form,
		branchField,
		branchInput,
		branchFieldError,
		branchFieldErrorText,
		branchHint,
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

function bootPanelRuntime({
	fetchImpl,
	openDialogImpl,
	locationHref = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
	...domOptions
} = {}) {
	const dom = createFakeDom(domOptions);
	const replacedUrls = [];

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
			href: locationHref,
			origin: 'https://example.test',
		},
		history: {
			state: null,
			replaceState(_state, _title, url) {
				const next = String(url);
				replacedUrls.push(next);
				win.location.href = next;
			},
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
		ranBoosterNotice: {
			create(intent, { className = '' } = {}) {
				const host = dom.doc.createElement('div');
				host.className =
					`notice notice-${intent} inline ran-wp-ui-notice ran-wp-ui-box-sizing is-${intent}` +
					(className ? ` ${className}` : '');
				host.setAttribute('data-ran-booster-ui-notice', '');
				host.setAttribute('data-ran-booster-ui-notice-intent', intent);
				const content = dom.doc.createElement('div');
				content.className = 'ran-wp-ui-notice__description';
				content.setAttribute('data-ran-booster-ui-notice-content', '');
				host.appendChild(content);
				return { host, content };
			},
		},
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

	function fireDocumentEvent(type, detail = {}) {
		const ev = { type, detail, target: dom.doc };
		for (const entry of dom.documentListeners) {
			if (entry.type === type) {
				entry.listener(ev);
			}
		}
		return ev;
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

	return {
		...dom,
		win,
		replacedUrls,
		triggerSubmit,
		fireDocumentEvent,
		setNativeDetailsOpen,
	};
}

test('source removes the inline-only return confirmation builder and currently active copy', () => {
	assert.doesNotMatch(source, /renderInlineReturnConfirmation/);
	assert.doesNotMatch(source, /Branch currently active\./);
	assert.doesNotMatch(source, /Releases currently active\./);
});

// The shared Dialog keeps its content in place in this fake document.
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

function returnPreview(relationship = 'newer') {
	return {
		ok: true,
		async json() {
			return {
				successful: true,
				code: 'ready',
				data: {
					branch: 'develop',
					commit: COMMIT_SHA,
					short_commit: 'abcdef1',
					branch_version:
						relationship === 'older' ? '0.9.0' : '1.2.0',
					installed_version: '1.0.0',
					relationship,
					version_relationship: relationship,
					is_older: relationship === 'older',
					return_nonce: 'return-nonce-2',
					confirmed_return_nonce: 'confirmed-return-nonce',
				},
			};
		},
	};
}

function bootDialogReturn(relationship = 'newer') {
	const dialogs = [];
	const fetchCalls = [];
	let resolveFetch;
	const env = bootPanelRuntime({
		targetBranch: 'develop',
		startsOpen: true,
		webhookTemplate: true,
		fetchImpl(url, init) {
			fetchCalls.push({ url, init });
			return new Promise((resolve) => {
				resolveFetch = () => resolve(returnPreview(relationship));
			});
		},
		openDialogImpl: fakeSwitchDialog(dialogs),
	});
	const submits = [];
	env.form.requestSubmit = () => {
		const field = (name) =>
			env.form.querySelector(`input[type="hidden"][name="${name}"]`)
				?.value ?? null;
		submits.push(
			Object.fromEntries(
				[
					'_wpnonce',
					'confirm_return',
					'confirmed_branch',
					'confirmed_commit',
					'confirmed_branch_version',
					'confirmed_installed_version',
					'confirmed_branch_older',
					'confirmed_return_nonce',
					'confirm_older_branch',
				].map((name) => [name, field(name)])
			)
		);
	};
	return {
		env,
		dialogs,
		fetchCalls,
		submits,
		resolve: () => resolveFetch(),
	};
}

async function loadReturnStepTwo(relationship) {
	const boot = bootDialogReturn(relationship);
	const pending = boot.env.triggerSubmit();
	await new Promise((tick) => setTimeout(tick, 0));
	boot.resolve();
	await pending;
	return boot;
}

test('Use branch checks the branch over AJAX with focusable progress and loads readiness into the card', async () => {
	const { env, dialogs, fetchCalls, resolve } = bootDialogReturn();
	const pending = env.triggerSubmit();
	await new Promise((tick) => setTimeout(tick, 0));
	assert.equal(fetchCalls.length, 1);
	assert.equal(env.submitButton.disabled, false);
	assert.equal(env.submitButton.getAttribute('aria-busy'), 'true');
	assert.equal(env.submitButton.textContent, 'Checking…');
	assert.equal(env.lookupButton.getAttribute('aria-disabled'), 'true');
	assert.equal(env.cancelLink.getAttribute('aria-disabled'), 'true');
	assert.equal(env.branchInput.disabled, true);
	assert.equal(
		env.lookupButton.click().defaultPrevented,
		true,
		'Look up is ignored while checking.'
	);
	const params = new URLSearchParams(fetchCalls[0].init.body);
	assert.equal(params.get('action'), 'ran_booster_branch_return_preflight');
	assert.equal(params.get('target_branch'), 'develop');
	assert.equal(params.get('_wpnonce'), 'pf-ret-1');
	assert.equal(params.get('expected_identifier'), 'example/example.php');

	resolve();
	const event = await pending;
	assert.equal(event.defaultPrevented, true);
	assert.equal(env.submitButton.getAttribute('aria-busy'), null);
	assert.equal(env.branchInput.disabled, false);
	assert.equal(env.chooseStep.hidden, true);
	assert.equal(env.confirmStep.hidden, false);
	assert.equal(dialogs.length, 0, 'Step 2 stays in the card.');
	const text = env.confirmStep.textContent;
	assert.match(text, /Branch readiness/);
	assert.match(text, /Branch develop found @ abcdef1\./);
	assert.match(text, /Version 1\.2\.0 found at repository root\./);
	assert.match(
		text,
		/Webhook secret A shared owner webhook secret covers this repository\./
	);
	assert.match(text, /Webhook receiver Webhook receiver is ready\./);
	assert.equal(
		env.confirmStep.findAll((el) => el.tagName === 'CODE').length,
		3,
		'Branch, commit and version render as code.'
	);
	const heading = env.confirmStep.querySelector(
		'.ran-booster-return-readiness__heading'
	);
	assert.equal(heading.focused, true);
	assert.equal(heading.focusOptions.preventScroll, true);
	const footerLabels = env.confirmStep
		.querySelector('.ran-booster-switch-panel__footer')
		.children.map((button) => button.textContent);
	assert.deepEqual(footerLabels, [
		'Use branch',
		'Choose another branch',
		'Cancel',
	]);
});

test('Use branch opens the final confirmation Dialog with one warning and a consent-gated signed submit', async () => {
	const { env, dialogs, submits } = await loadReturnStepTwo('newer');
	const review = env.confirmStep.querySelector(
		'[data-ran-booster-return-review]'
	);
	review.click();
	assert.equal(dialogs.length, 1);
	const [dialog] = dialogs;
	assert.equal(dialog.trigger, review);
	assert.equal(dialog.options.title, 'Switch to Branch?');
	assert.equal(dialog.options.disablePointerDismissal, true);
	assert.match(
		dialog.content.textContent,
		/Installed: 1\.0\.0 → Branch develop @ abcdef1 \(1\.2\.0\)\./
	);
	const notices = dialog.content.querySelectorAll(
		'[data-ran-booster-switch-notice]'
	);
	assert.equal(notices.length, 1, 'One info notice instead of two warnings.');
	assert.equal(
		notices[0].getAttribute('data-ran-booster-ui-notice-intent'),
		'info'
	);
	assert.equal(
		notices[0].textContent,
		'Existing repository Push-to-Deploy webhook configuration will not be changed.'
	);
	const consent = dialog.content.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	assert.match(
		consent.parentNode.textContent,
		/I understand this will immediately replace the installed files with incoming branch code\. Updates will be set to Manual\./
	);
	const confirm = dialog.options.footer.querySelector(
		'[data-ran-booster-return-confirm-submit]'
	);
	assert.equal(confirm.textContent, 'Switch and update to 1.2.0');
	assert.equal(confirm.disabled, true);
	confirm.click();
	assert.equal(submits.length, 0);
	consent.checked = true;
	consent.dispatchChange();
	assert.equal(confirm.disabled, false);
	confirm.click();
	assert.deepEqual(submits, [
		{
			_wpnonce: 'return-nonce-2',
			confirm_return: '1',
			confirmed_branch: 'develop',
			confirmed_commit: COMMIT_SHA,
			confirmed_branch_version: '1.2.0',
			confirmed_installed_version: '1.0.0',
			confirmed_branch_older: '0',
			confirmed_return_nonce: 'confirmed-return-nonce',
			confirm_older_branch: null,
		},
	]);
	assert.equal(confirm.disabled, false, 'Progress keeps it focusable.');
	assert.equal(confirm.getAttribute('aria-busy'), 'true');
	assert.equal(
		confirm.classList.contains('ran-booster-update-is-active'),
		true,
		'Confirm button inside Dialog carries striped progress class.'
	);
	assert.equal(confirm.textContent, 'Switching…');
	confirm.click();
	assert.equal(submits.length, 1, 'Repeat presses are ignored.');
	dialog.dismiss();
	assert.equal(dialog.isOpen, true, 'A submitting switch stays open.');
	const passed = await env.triggerSubmit(null);
	assert.equal(passed.defaultPrevented, false, 'The signed submit goes on.');
});

test('a downgrade needs the database consent, and Cancel or Choose another branch clear the confirmation', async () => {
	const { env, dialogs, submits } = await loadReturnStepTwo('older');
	const review = env.confirmStep.querySelector(
		'[data-ran-booster-return-review]'
	);
	review.click();
	let [dialog] = dialogs;
	const olderNotice = dialog.content.querySelector(
		'[data-ran-booster-switch-notice]'
	);
	assert.equal(
		olderNotice.getAttribute('data-ran-booster-ui-notice-intent'),
		'warning'
	);
	assert.equal(
		olderNotice.textContent,
		"This branch version is older than what's installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready. Existing repository Push-to-Deploy webhook configuration will not be changed."
	);
	assert.match(
		dialog.content.textContent,
		/I understand this will immediately replace the installed files with older branch code, Updates will be set to Manual, and the database won't be rolled back\./
	);
	dialog.options.footer
		.querySelector('[data-ran-booster-switch-dialog-cancel]')
		.click();
	assert.equal(dialog.isOpen, false);
	assert.equal(env.confirmStep.hidden, false, 'Step 2 stays in the card.');

	review.click();
	dialog = dialogs[1];
	const consent = dialog.content.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	consent.checked = true;
	consent.dispatchChange();
	const footerButtons = dialog.options.footer.children;
	assert.equal(footerButtons.length, 2);
	assert.equal(
		footerButtons[0].getAttribute('data-ran-booster-switch-dialog-cancel'),
		''
	);
	assert.equal(
		footerButtons[1].getAttribute('data-ran-booster-return-confirm-submit'),
		''
	);
	const confirm = footerButtons[1];
	assert.equal(confirm.textContent, 'Switch and downgrade to 0.9.0');
	confirm.click();
	assert.equal(submits[0].confirm_older_branch, '1');
	assert.equal(submits[0].confirmed_branch_older, '1');

	// A failed switch tears down the Dialog synchronously and leaves no confirmation behind.
	const xhr = { status: 500, getResponseHeader: () => null };
	env.fireDocumentEvent('htmx:beforeSend', { elt: env.form, xhr });
	env.fireDocumentEvent('htmx:afterRequest', {
		elt: env.form,
		xhr,
		successful: false,
	});
	assert.equal(dialog.isOpen, false);
	assert.equal(dialog.torndown, true);
	assert.equal(
		env.form.querySelector('input[type="hidden"][name="confirm_return"]'),
		null
	);

	env.confirmStep
		.querySelector('[data-ran-booster-return-change-branch]')
		.click();
	assert.equal(env.chooseStep.hidden, false);
	assert.equal(env.confirmStep.hidden, true);
	assert.equal(env.confirmStep.children.length, 0);
	assert.equal(env.branchInput.focused, true);
});

test('a failed branch check routes field-caused errors to ValidityIndicator and non-field errors to lookup status while keeping Step 1', async () => {
	const dialogs = [];
	const env = bootPanelRuntime({
		targetBranch: 'missing',
		startsOpen: true,
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: false,
						code: 'provider_reference_unavailable',
						data: { message: 'Branch missing was not found.' },
					};
				},
			};
		},
		openDialogImpl: fakeSwitchDialog(dialogs),
	});
	const event = await env.triggerSubmit();
	assert.equal(event.defaultPrevented, true);
	assert.equal(env.branchFieldError.hidden, false);
	assert.equal(
		env.branchFieldErrorText.textContent,
		'Branch missing was not found.'
	);
	assert.equal(env.branchInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		env.branchInput.getAttribute('aria-describedby'),
		'ran-booster-return-target-branch-error ran-booster-release-return-branch-hint'
	);
	assert.equal(env.branchInput.focused, true);
	assert.equal(env.lookupStatus.hidden, true);
	assert.equal(env.chooseStep.hidden, false);
	assert.equal(env.confirmStep.hidden, true);
	assert.equal(env.submitButton.getAttribute('aria-busy'), null);
	assert.equal(dialogs.length, 0);

	// Editing Target branch clears the field error and restores hint-only aria-describedby.
	env.branchInput.value = 'main';
	env.branchInput.dispatchEvent({ type: 'input' });
	assert.equal(env.branchFieldError.hidden, true);
	assert.equal(env.branchFieldErrorText.textContent, '');
	assert.equal(env.branchInput.getAttribute('aria-invalid'), null);
	assert.equal(
		env.branchInput.getAttribute('aria-describedby'),
		'ran-booster-release-return-branch-hint'
	);

	// A preflight payload missing return_nonce fails closed as a non-field status error and stays on Step 1.
	const noNonceEnv = bootPanelRuntime({
		targetBranch: 'develop',
		startsOpen: true,
		async fetchImpl() {
			return {
				ok: true,
				async json() {
					return {
						successful: true,
						code: 'ready',
						data: {
							branch: 'develop',
							commit: COMMIT_SHA,
							short_commit: 'abcdef1',
							branch_version: '1.2.0',
							installed_version: '1.0.0',
							relationship: 'newer',
							confirmed_return_nonce: 'nonce-ok',
						},
					};
				},
			};
		},
		openDialogImpl: fakeSwitchDialog(dialogs),
	});
	await noNonceEnv.triggerSubmit();
	assert.equal(noNonceEnv.lookupStatus.hidden, false);
	assert.equal(noNonceEnv.lookupStatus.classList.contains('is-error'), true);
	assert.equal(noNonceEnv.branchFieldError.hidden, true);
	assert.equal(noNonceEnv.branchInput.getAttribute('aria-invalid'), null);
	assert.equal(noNonceEnv.chooseStep.hidden, false);
	assert.equal(noNonceEnv.confirmStep.hidden, true);
});

test('Switch to branch Dialog does not trap the user when requestSubmit throws or no-ops', async () => {
	const dialogs = [];
	const env = bootPanelRuntime({
		targetBranch: 'develop',
		startsOpen: true,
		async fetchImpl() {
			return returnPreview('newer');
		},
		openDialogImpl: fakeSwitchDialog(dialogs),
	});
	env.form.requestSubmit = () => {
		throw new Error('Detached form');
	};
	await env.triggerSubmit();
	env.confirmStep.querySelector('[data-ran-booster-return-review]').click();
	const dialog = dialogs[0];
	const consent = dialog.content.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	consent.checked = true;
	consent.dispatchChange();
	const confirm = dialog.options.footer.querySelector(
		'[data-ran-booster-return-confirm-submit]'
	);
	confirm.click();
	assert.equal(confirm.getAttribute('aria-busy'), null);
	assert.equal(dialog.options.canClose(), true);
	dialog.dismiss();
	assert.equal(dialog.isOpen, false);

	// Silent requestSubmit no-op also releases progress on the next tick.
	env.form.requestSubmit = () => {};
	env.confirmStep.querySelector('[data-ran-booster-return-review]').click();
	const second = dialogs[1];
	const secondConsent = second.content.querySelector(
		'[data-ran-booster-switch-consent]'
	);
	secondConsent.checked = true;
	secondConsent.dispatchChange();
	const secondConfirm = second.options.footer.querySelector(
		'[data-ran-booster-return-confirm-submit]'
	);
	secondConfirm.click();
	assert.equal(secondConfirm.getAttribute('aria-busy'), 'true');
	await new Promise((resolve) => setTimeout(resolve, 5));
	assert.equal(secondConfirm.getAttribute('aria-busy'), null);
	assert.equal(second.options.canClose(), true);
	second.dismiss();
	assert.equal(second.isOpen, false);
});

test('server-rendered Step 2 wires downgrade consent checkbox, Choose another branch, and Cancel cleanly', () => {
	const returnChooseUrl =
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&source_view=release_asset&ran_booster_release_result=return_choose&ran_booster_return_branch=legacy&ran_booster_release_result_nonce=abc';
	const env = bootPanelRuntime({
		startsOpen: true,
		targetBranch: 'legacy',
		serverConfirmStep: true,
		serverConfirmOlder: true,
		locationHref: returnChooseUrl,
	});

	assert.equal(env.confirmStep.hidden, false);
	assert.equal(env.confirmSubmitButton.disabled, true);

	env.confirmOlderCheckbox.checked = true;
	env.confirmOlderCheckbox.dispatchChange();
	assert.equal(env.confirmSubmitButton.disabled, false);

	// Clicking Choose another branch returns to Step 1, focuses target_branch, and cleans return_choose from URL.
	env.confirmChangeLink.click();
	assert.equal(env.chooseStep.hidden, false);
	assert.equal(env.confirmStep.hidden, true);
	assert.equal(env.confirmStep.children.length, 0);
	assert.equal(env.branchInput.focused, true);
	assert.equal(env.branchInput.focusOptions.preventScroll, true);
	assert.equal(env.replacedUrls.length, 1);
	assert.doesNotMatch(env.win.location.href, /ran_booster_release_result=/);
	assert.doesNotMatch(env.win.location.href, /ran_booster_return_branch=/);

	// Step 2 Cancel closes disclosure, unlocks controls, focuses trigger, and cleans return_choose URL.
	const env2 = bootPanelRuntime({
		startsOpen: true,
		serverConfirmStep: true,
		reviewAriaDisabled: 'false',
		locationHref: returnChooseUrl,
	});
	assert.equal(env2.reviewButton.getAttribute('aria-disabled'), 'true');
	env2.confirmCancelLink.click();
	assert.equal(env2.details.open, false);
	assert.equal(env2.summary.focused, true);
	assert.equal(env2.reviewButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env2.chooseStep.hidden, false);
	assert.equal(env2.confirmStep.hidden, true);
	assert.doesNotMatch(env2.win.location.href, /ran_booster_release_result=/);
});

test('Look up resolves explicit branch, prefills blank default branch, and reports errors inline', async () => {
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
			code: 'provider_reference_unavailable',
			data: {
				message:
					'Branch not found in the repository. Check the branch name and try again.',
			},
		},
		{
			successful: false,
			code: 'invalid_branch',
			data: {
				message:
					'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.',
			},
		},
		{
			successful: false,
			code: 'provider_failed',
			data: {
				message:
					'The Git provider could not supply the branch archive. Try again.',
			},
		},
		{
			successful: true,
			data: { branch: '', commit: '' },
		},
	];
	let idx = 0;

	let lookupProgressSeen = null;
	const env = bootPanelRuntime({
		targetBranch: 'develop',
		startsOpen: true,
		async fetchImpl(url, init) {
			if (lookupProgressSeen === null) {
				lookupProgressSeen = {
					disabled: env.lookupButton.disabled,
					ariaBusy: env.lookupButton.getAttribute('aria-busy'),
					active: env.lookupButton.classList.contains(
						'ran-booster-update-is-active'
					),
					label: env.lookupButton.textContent,
					cancelAriaDisabled:
						env.cancelLink.getAttribute('aria-disabled'),
				};
			}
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
	assert.deepEqual(lookupProgressSeen, {
		disabled: false,
		ariaBusy: 'true',
		active: true,
		label: 'Looking up…',
		cancelAriaDisabled: null,
	});
	assert.equal(
		env.lookupButton.classList.contains('ran-booster-update-is-active'),
		false
	);
	assert.equal(env.lookupButton.textContent, 'Look up');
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

	// Not found shows ValidityIndicator above the hint with aria-invalid, aria-describedby, and focus.
	env.branchInput.value = 'missing-branch';
	env.branchInput.focused = false;
	await env.triggerSubmit(env.lookupButton);
	assert.equal(env.branchFieldError.hidden, false);
	assert.match(env.branchFieldErrorText.textContent, /Branch not found/);
	assert.equal(env.lookupStatus.hidden, true);
	assert.equal(env.branchInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		env.branchInput.getAttribute('aria-describedby'),
		'ran-booster-return-target-branch-error ran-booster-release-return-branch-hint'
	);
	assert.equal(env.branchInput.focused, true);
	assert.ok(
		env.branchField.children.indexOf(env.branchFieldError) <
			env.branchField.children.indexOf(env.branchHint),
		'ValidityIndicator must sit above the hint text.'
	);

	// User input clears the field error immediately.
	env.branchInput.value = 'bad..branch';
	env.branchInput.dispatchEvent({ type: 'input' });
	assert.equal(env.branchFieldError.hidden, true);
	assert.equal(env.branchInput.getAttribute('aria-invalid'), null);
	assert.equal(
		env.branchInput.getAttribute('aria-describedby'),
		'ran-booster-release-return-branch-hint'
	);

	// Invalid branch syntax also routes to ValidityIndicator with focus.
	env.branchInput.focused = false;
	await env.triggerSubmit(env.lookupButton);
	assert.equal(env.branchFieldError.hidden, false);
	assert.match(
		env.branchFieldErrorText.textContent,
		/Enter a valid Git branch name/
	);
	assert.equal(env.branchInput.getAttribute('aria-invalid'), 'true');
	assert.equal(env.branchInput.focused, true);

	// Non-field provider failure clears field error and reports in lookup status without aria-invalid.
	env.branchInput.focused = false;
	await env.triggerSubmit(env.lookupButton);
	assert.equal(env.branchFieldError.hidden, true);
	assert.equal(env.branchInput.getAttribute('aria-invalid'), null);
	assert.equal(env.branchInput.focused, false);
	assert.equal(env.lookupStatus.hidden, false);
	assert.equal(env.lookupStatus.classList.contains('is-error'), true);
	assert.match(env.lookupStatus.textContent, /Git provider could not supply/);

	// Malformed success payload falls back to generic inline lookup status error without aria-invalid.
	await env.triggerSubmit(env.lookupButton);
	assert.equal(env.branchFieldError.hidden, true);
	assert.equal(env.branchInput.getAttribute('aria-invalid'), null);
	assert.equal(env.lookupStatus.hidden, false);
	assert.equal(env.lookupStatus.classList.contains('is-error'), true);
	assert.match(
		env.lookupStatus.textContent,
		/The target branch could not be checked\./
	);
});

test('Enter in Target branch submits via Use branch instead of Look up', async () => {
	const submittedWith = [];
	const env = bootPanelRuntime({
		targetBranch: 'develop',
		startsOpen: true,
		async fetchImpl() {
			assert.fail(
				'Enter should submit Use branch, not call Look up AJAX.'
			);
		},
	});
	env.form.requestSubmit = async (submitter) => {
		submittedWith.push(submitter);
		return env.triggerSubmit(submitter);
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
	assert.equal(submittedWith.length, 1);
	assert.equal(submittedWith[0], env.submitButton);
});

test('missing fetch falls back to native Look up submit and blocked Use branch cancels submit', async () => {
	const noFetch = bootPanelRuntime({ fetchImpl: undefined });
	const nativeLookupEv = await noFetch.triggerSubmit(noFetch.lookupButton);
	assert.equal(nativeLookupEv.defaultPrevented, false);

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

test('htmx:beforeHistorySave releases transient switch locks and htmx:historyRestore re-syncs cleanly', async () => {
	const env = bootPanelRuntime({
		startsOpen: true,
		reviewAriaDisabled: 'false',
		checkDisabled: false,
		includeNativeUpdate: true,
	});

	// Open at boot: all three controls carry transient switch lock.
	assert.equal(
		env.reviewButton.getAttribute('data-ran-booster-switch-locked'),
		'1'
	);
	assert.equal(
		env.nativeUpdateLink.getAttribute('data-ran-booster-switch-locked'),
		'1'
	);
	assert.equal(
		env.checkNowButton.getAttribute('data-ran-booster-switch-locked'),
		'1'
	);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'true');
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), 'true');
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'true');

	// Before HTMX saves a history snapshot, transient locks are released cleanly.
	env.fireDocumentEvent('htmx:beforeHistorySave');
	assert.equal(
		env.reviewButton.getAttribute('data-ran-booster-switch-locked'),
		null
	);
	assert.equal(
		env.nativeUpdateLink.getAttribute('data-ran-booster-switch-locked'),
		null
	);
	assert.equal(
		env.checkNowButton.getAttribute('data-ran-booster-switch-locked'),
		null
	);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), null);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'false');

	// Restoring history while Switch to branch is open re-applies locks cleanly.
	env.fireDocumentEvent('htmx:historyRestore');
	assert.equal(
		env.reviewButton.getAttribute('data-ran-booster-switch-locked'),
		'1'
	);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'true');
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), 'true');
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'true');

	// Restoring a closed snapshot that still carried an orphaned lock attribute normalizes back to unlocked.
	env.details.open = false;
	env.details.removeAttribute('open');
	env.fireDocumentEvent('htmx:historyRestore');
	assert.equal(
		env.reviewButton.getAttribute('data-ran-booster-switch-locked'),
		null
	);
	assert.equal(
		env.nativeUpdateLink.getAttribute('data-ran-booster-switch-locked'),
		null
	);
	assert.equal(
		env.checkNowButton.getAttribute('data-ran-booster-switch-locked'),
		null
	);
	assert.equal(env.reviewButton.getAttribute('aria-disabled'), 'false');
	assert.equal(env.nativeUpdateLink.getAttribute('aria-disabled'), null);
	assert.equal(env.checkNowButton.getAttribute('aria-disabled'), 'false');
});

test('repository-changed disclosure stays disabled, blocks opening via click and keyboard, and blocks return submit', async () => {
	const disabledEnv = bootPanelRuntime({
		mountedDisclosure: true,
		startsOpen: false,
		ariaDisabled: 'true',
		disclosureDisabled: true,
		disclosureDescribedBy: 'ran-booster-repository-confirm-result',
	});
	disabledEnv.submitButton.setAttribute(
		'data-ran-booster-repository-changed',
		'1'
	);

	assert.equal(
		disabledEnv.mountedTrigger.getAttribute('aria-disabled'),
		'true'
	);
	assert.equal(
		disabledEnv.mountedTrigger.getAttribute('aria-describedby'),
		'ran-booster-repository-confirm-result'
	);

	let clickPrevented = false;
	const clickEvent = {
		type: 'click',
		target: disabledEnv.mountedTrigger,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
			clickPrevented = true;
		},
		stopImmediatePropagation() {},
	};
	for (const fn of disabledEnv.disclosureHost.listeners.get('click') || []) {
		fn(clickEvent);
	}
	assert.equal(clickPrevented, true);

	let keyPrevented = false;
	const keyEvent = {
		type: 'keydown',
		key: 'Enter',
		target: disabledEnv.mountedTrigger,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
			keyPrevented = true;
		},
		stopImmediatePropagation() {},
	};
	for (const fn of disabledEnv.disclosureHost.listeners.get('keydown') ||
		[]) {
		fn(keyEvent);
	}
	assert.equal(keyPrevented, true);

	const submitEvent = await disabledEnv.triggerSubmit(
		disabledEnv.submitButton
	);
	assert.equal(submitEvent.defaultPrevented, true);
});

function bootUseBranchProgress() {
	const env = bootPanelRuntime({ targetBranch: 'develop', startsOpen: true });
	env.submitButton.setAttribute('data-ran-booster-busy-label', 'Switching…');
	env.submitButton.setAttribute(
		'data-ran-booster-busy-message',
		'Switching to Branch.'
	);
	return env;
}

test('without the shared Dialog, Use branch shows focusable progress through the HX-Location load of the server Step 2', async () => {
	const env = bootUseBranchProgress();
	const ev = await env.triggerSubmit();
	assert.equal(ev.defaultPrevented, false);
	const useBranch = env.submitButton;
	assert.equal(useBranch.disabled, false, 'Use branch keeps focus.');
	assert.equal(useBranch.getAttribute('aria-disabled'), 'false');
	assert.equal(useBranch.getAttribute('aria-busy'), 'true');
	assert.equal(
		useBranch.hasAttribute('data-ran-booster-progress-held'),
		true
	);
	assert.equal(useBranch.textContent, 'Switching…');
	assert.equal(
		useBranch.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		true
	);
	assert.equal(
		useBranch.classList.contains('ran-booster-update-is-active'),
		true
	);
	assert.equal(env.lookupButton.getAttribute('aria-disabled'), 'true');
	assert.equal(env.cancelLink.getAttribute('aria-disabled'), 'true');

	const repeat = await env.triggerSubmit();
	assert.equal(repeat.defaultPrevented, true, 'A repeat submit is ignored.');
	assert.equal(useBranch.click().defaultPrevented, true);

	assert.equal(env.form.getAttribute('data-ran-booster-progress-held'), '1');
	assert.equal(
		env.form.getAttribute('aria-busy'),
		null,
		'Form aria-busy stays clear until htmx:beforeRequest runs.'
	);

	const post = {
		status: 200,
		getResponseHeader: (name) =>
			name === 'HX-Location'
				? '{"path":"/wp-admin/admin.php?page=ran-booster-package-edit#ran-booster-advanced-source-settings"}'
				: null,
	};
	const unrelated = { status: 200, getResponseHeader: () => null };
	const followUp = { status: 200, getResponseHeader: () => null };
	env.fireDocumentEvent('htmx:beforeSend', { elt: env.form, xhr: post });
	env.fireDocumentEvent('htmx:beforeOnLoad', { elt: env.form, xhr: post });
	// An unrelated concurrent request must not be hijacked as the follow-up.
	env.fireDocumentEvent('htmx:beforeSend', {
		elt: env.doc.body,
		xhr: unrelated,
		pathInfo: { requestPath: '/wp-admin/admin-ajax.php?action=other' },
	});
	const unrelatedSwap = env.fireDocumentEvent('htmx:beforeSwap', {
		xhr: unrelated,
		swapOverride: 'innerHTML',
		pathInfo: { anchor: 'keep-me' },
	});
	assert.equal(unrelatedSwap.detail.swapOverride, 'innerHTML');
	assert.equal(unrelatedSwap.detail.pathInfo.anchor, 'keep-me');

	env.fireDocumentEvent('htmx:beforeSend', {
		elt: env.doc.body,
		xhr: followUp,
		pathInfo: {
			requestPath:
				'/wp-admin/admin.php?page=ran-booster-package-edit#ran-booster-advanced-source-settings',
		},
	});
	env.fireDocumentEvent('htmx:afterRequest', {
		elt: env.form,
		xhr: post,
		successful: true,
	});
	assert.equal(useBranch.getAttribute('aria-busy'), 'true');
	assert.equal(env.form.hasAttribute('data-ran-booster-progress-held'), true);

	const swap = env.fireDocumentEvent('htmx:beforeSwap', {
		xhr: followUp,
		swapOverride: 'outerHTML show:window:top',
		pathInfo: { anchor: 'ran-booster-advanced-source-settings' },
	});
	assert.equal(
		swap.detail.swapOverride,
		'outerHTML show:none',
		'Step 2 loads in place instead of jumping to the top.'
	);
	assert.equal(
		swap.detail.pathInfo.anchor,
		null,
		'Step 2 clears the HX-Location anchor so htmx does not jump after settle.'
	);

	env.fireDocumentEvent('htmx:afterRequest', {
		xhr: followUp,
		successful: false,
	});
	assert.equal(useBranch.getAttribute('aria-busy'), null);
	assert.equal(
		useBranch.hasAttribute('data-ran-booster-progress-held'),
		false
	);
	assert.equal(
		env.form.hasAttribute('data-ran-booster-progress-held'),
		false
	);
	assert.equal(env.form.getAttribute('aria-busy'), null);
	assert.equal(useBranch.textContent, 'Use branch');
	assert.equal(env.lookupButton.getAttribute('aria-disabled'), null);
	assert.equal(env.cancelLink.getAttribute('aria-disabled'), null);
});

test('Use branch progress releases on htmx:onLoadError and Step 2 confirm holds focusable progress', async () => {
	const env = bootUseBranchProgress();
	await env.triggerSubmit();
	const post = { status: 200, getResponseHeader: () => null };
	env.fireDocumentEvent('htmx:beforeSend', { elt: env.form, xhr: post });
	env.fireDocumentEvent('htmx:onLoadError', { elt: env.form, xhr: post });
	assert.equal(env.submitButton.getAttribute('aria-busy'), null);
	assert.equal(
		env.form.hasAttribute('data-ran-booster-progress-held'),
		false
	);

	const confirmEnv = bootPanelRuntime({
		serverConfirmStep: true,
		startsOpen: true,
	});
	const confirmForm = confirmEnv.confirmStep.querySelector(
		'.ran-booster-switch-confirmation__form'
	);
	confirmEnv.confirmSubmitButton.setAttribute(
		'data-ran-booster-busy-label',
		'Switching…'
	);
	const submitEv = {
		type: 'submit',
		target: confirmForm,
		submitter: confirmEnv.confirmSubmitButton,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
		stopPropagation() {},
	};
	confirmForm.dispatchEvent(submitEv);
	assert.equal(submitEv.defaultPrevented, false);
	assert.equal(confirmEnv.confirmSubmitButton.disabled, false);
	assert.equal(
		confirmEnv.confirmSubmitButton.getAttribute('aria-busy'),
		'true'
	);
	assert.equal(
		confirmForm.getAttribute('data-ran-booster-progress-held'),
		'1'
	);
	assert.equal(
		confirmEnv.confirmChangeLink.getAttribute('aria-disabled'),
		'true'
	);
	assert.equal(
		confirmEnv.confirmCancelLink.getAttribute('aria-disabled'),
		'true'
	);
});

test('Use branch progress clears when the submit is cancelled before a request starts', async () => {
	const env = bootUseBranchProgress();
	const ev = await env.triggerSubmit();
	ev.preventDefault();
	assert.equal(env.submitButton.getAttribute('aria-busy'), 'true');
	await new Promise((resolve) => setTimeout(resolve, 5));
	assert.equal(env.submitButton.getAttribute('aria-busy'), null);
	assert.equal(env.submitButton.textContent, 'Use branch');
	const again = await env.triggerSubmit();
	assert.equal(again.defaultPrevented, false);
});

test('server-rendered invalid Target branch focuses on init and clears on user input', () => {
	const dom = createFakeDom({
		targetBranch: 'bad..branch',
		startsOpen: true,
	});
	dom.branchInput.setAttribute('aria-invalid', 'true');
	dom.branchInput.setAttribute(
		'aria-describedby',
		'ran-booster-return-target-branch-error ran-booster-release-return-branch-hint'
	);
	dom.branchFieldError.hidden = false;
	dom.branchFieldErrorText.textContent =
		'Enter a valid Git branch name, or leave Target branch empty to use the repository’s default branch.';

	const win = {
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
			origin: 'https://example.test',
		},
		history: { state: null, replaceState() {} },
		wp: {
			i18n: {
				__: (text) => text,
				sprintf: (fmt, ...args) =>
					fmt.replace(/%(?:\d+\$)?s/g, () =>
						String(args.shift() ?? '')
					),
			},
		},
		document: dom.doc,
		Event: class FakeEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.bubbles = Boolean(init.bubbles);
				this.cancelable = Boolean(init.cancelable);
			}
		},
		CustomEvent: class FakeCustomEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
			}
		},
	};
	dom.branchInput.ownerDocument = dom.doc;
	vm.runInNewContext(source, {
		window: win,
		document: dom.doc,
		wp: win.wp,
		Event: win.Event,
		CustomEvent: win.CustomEvent,
		URL,
		URLSearchParams,
		setTimeout,
		clearTimeout,
	});

	assert.equal(dom.branchInput.focused, true);
	dom.branchInput.value = 'main';
	dom.branchInput.dispatchEvent({ type: 'input' });
	assert.equal(dom.branchFieldError.hidden, true);
	assert.equal(dom.branchFieldErrorText.textContent, '');
	assert.equal(dom.branchInput.getAttribute('aria-invalid'), null);
	assert.equal(
		dom.branchInput.getAttribute('aria-describedby'),
		'ran-booster-release-return-branch-hint'
	);
});

test('Switch to branch Look up error appends same-origin credential_link safely and omits cross-origin links', async () => {
	let payload = {
		successful: false,
		code: 'provider_credential_rejected',
		data: {
			message:
				'The Git provider rejected access to this repository. Check the saved credential and try again.',
			credential_link: {
				url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-9',
				label: 'Check saved credentials',
			},
		},
	};
	const env = bootPanelRuntime({
		targetBranch: 'main',
		startsOpen: true,
		async fetchImpl() {
			return {
				ok: true,
				status: 200,
				async json() {
					return payload;
				},
			};
		},
	});

	await env.triggerSubmit(env.lookupButton);
	await new Promise((resolve) => setTimeout(resolve, 10));

	assert.equal(env.lookupStatus.hidden, false);
	assert.equal(env.lookupStatus.classList.contains('is-error'), true);
	const link = env.lookupStatus.children.find((node) => node.tagName === 'A');
	assert.ok(link);
	assert.equal(
		link.getAttribute('href'),
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-9'
	);
	assert.equal(link.textContent, 'Check saved credentials');

	// Cross-origin URL must be rejected while leaving the plain-text message intact.
	payload = {
		successful: false,
		code: 'provider_credential_rejected',
		data: {
			message:
				'The Git provider rejected access to this repository. Check the saved credential and try again.',
			credential_link: {
				url: 'https://evil.example/wp-admin/admin.php',
				label: 'Check saved credentials',
			},
		},
	};
	await env.triggerSubmit(env.lookupButton);
	await new Promise((resolve) => setTimeout(resolve, 10));
	assert.equal(
		env.lookupStatus.children.find((node) => node.tagName === 'A'),
		undefined
	);
	assert.equal(
		env.lookupStatus.textContent,
		'The Git provider rejected access to this repository. Check the saved credential and try again.'
	);
});
