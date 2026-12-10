import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `${name} must exist.`);
	let depth = 0;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}' && --depth === 0) {
			return Function(
				`"use strict"; return (${source.slice(start, index + 1)});`
			)();
		}
	}
	throw new Error(`${name} must be complete.`);
}

const connectMode = loadFunction('connectMode');
const connectLookupMatch = loadFunction('connectLookupMatch');

function option(value, workingCopy = '') {
	return {
		value,
		getAttribute: (name) =>
			name === 'data-working-copy' ? workingCopy : '',
	};
}

const repository = {
	provider: 'github',
	provider_repository_id: '42',
	locator: 'Owner/Widget',
};
const managed = [
	{
		provider: 'github',
		repository_id: '42',
		subdirectory: 'packages/widget',
		name: 'Widget',
		url: 'admin.php?page=ran-booster-plugins&package=widget%2Fwidget.php',
	},
];
const choices = [
	{
		identifier: 'widget/widget.php',
		provider: 'github',
		repository: 'owner/widget',
	},
];

test('the Connect choice decides between install, link only and replace', () => {
	assert.equal(connectMode(null), '');
	assert.equal(connectMode(option('')), '');
	assert.equal(connectMode(option('widget/widget.php', '.git')), 'working');
	assert.equal(connectMode(option('widget/widget.php')), 'replace');
});

test('a managed repository matches on provider, repository ID and subfolder only', () => {
	assert.deepEqual(
		connectLookupMatch(choices, managed, repository, '/packages/widget/'),
		{ kind: 'managed', name: 'Widget', url: managed[0].url }
	);
	// Another subfolder of the same repository is a different package.
	assert.deepEqual(connectLookupMatch(choices, managed, repository, ''), {
		kind: 'installed',
		identifier: 'widget/widget.php',
	});
	assert.equal(
		connectLookupMatch(
			[],
			managed,
			{ ...repository, provider: 'gitlab' },
			'packages/widget'
		),
		null
	);
	assert.equal(
		connectLookupMatch(
			[],
			managed,
			{ ...repository, provider_repository_id: '' },
			'packages/widget'
		),
		null
	);
});

test('an installed package matches only through the repository its Update URI names', () => {
	assert.equal(
		connectLookupMatch(
			choices,
			[],
			{ ...repository, locator: 'owner/widget-pro' },
			''
		),
		null
	);
	assert.equal(
		connectLookupMatch(
			choices,
			[],
			{ ...repository, provider: 'bitbucket' },
			''
		),
		null
	);
	// No folder-name guessing: an installed folder named like the repository is not a match.
	assert.equal(
		connectLookupMatch(
			[{ identifier: 'widget/widget.php', provider: '', repository: '' }],
			[],
			repository,
			''
		),
		null
	);
	assert.equal(connectLookupMatch(choices, managed, null, ''), null);
});

test('the install form wires Connect, its confirmation and the lookup match', () => {
	assert.match(source, /initConnectSelect\(form, listeners\.signal, \{/);
	assert.match(source, /validate:\s*validatePackageForm/);
	assert.match(source, /window\.ranBoosterOpenDialog\?\.confirm\?\.\(/);
	assert.match(source, /window\.ranBoosterNotice\.create\('info'/);
	assert.doesNotMatch(
		source,
		/setAttribute\(\s*'data-ran-booster-ui-notice-intent'/
	);
});

function loadInitConnectSelect(env) {
	const extract = (name) => {
		const start = source.indexOf(`\tfunction ${name}(`);
		assert.notEqual(start, -1, `${name} must exist.`);
		let depth = 0;
		for (
			let index = source.indexOf('{', start);
			index < source.length;
			index++
		) {
			if (source[index] === '{') {
				depth += 1;
			} else if (source[index] === '}' && --depth === 0) {
				return source.slice(start, index + 1);
			}
		}
		throw new Error(`${name} must be complete.`);
	};
	return Function(
		'__',
		'_x',
		'sprintf',
		'window',
		'Event',
		`"use strict";
		${extract('connectMode')}
		${extract('connectLookupMatch')}
		${extract('initConnectSelect')}
		return initConnectSelect;`
	)(env.__, env._x, env.sprintf, env.window, env.Event);
}

class FakeNode {
	constructor(tagName, attrs = {}) {
		this.tagName = tagName.toUpperCase();
		this.attributes = new Map(Object.entries(attrs));
		this.children = [];
		this.parentNode = null;
		this.listeners = new Map();
		this.hidden = false;
		this.disabled = false;
		this.required = false;
		this.checked = false;
		this.value = attrs.value ?? '';
		this.textContent = '';
		this.className = attrs.class || '';
		this.isConnected = true;
	}

	getAttribute(name) {
		if (name === 'class') {
			return this.className;
		}
		return this.attributes.has(name) ? this.attributes.get(name) : null;
	}

	setAttribute(name, value) {
		if (name === 'class') {
			this.className = String(value);
		}
		this.attributes.set(name, String(value));
	}

	hasAttribute(name) {
		if (name === 'class') {
			return this.className !== '';
		}
		return this.attributes.has(name);
	}

	removeAttribute(name) {
		this.attributes.delete(name);
	}

	focus() {
		this.focusedCount = (this.focusedCount || 0) + 1;
	}

	closest(selector) {
		let current = this;
		while (current) {
			if (current.matches(selector)) {
				return current;
			}
			current = current.parentNode;
		}
		return null;
	}

	appendChild(child) {
		if (child.parentNode) {
			child.remove();
		}
		child.parentNode = this;
		this.children.push(child);
		return child;
	}

	replaceChildren(...nodes) {
		this.children.forEach((child) => {
			child.parentNode = null;
		});
		this.children = [];
		nodes.forEach((node) => this.appendChild(node));
	}

	remove() {
		if (!this.parentNode) {
			return;
		}
		const index = this.parentNode.children.indexOf(this);
		if (index !== -1) {
			this.parentNode.children.splice(index, 1);
		}
		this.parentNode = null;
	}

	matches(selector) {
		return selector.split(',').some((part) => {
			const trimmed = part.trim();
			if (trimmed.startsWith('.')) {
				return this.className.split(/\s+/).includes(trimmed.slice(1));
			}
			const attrMatch = trimmed.match(/^\[([^=\]]+)(?:="([^"]*)")?\]$/);
			if (attrMatch) {
				const [, name, expected] = attrMatch;
				const actual = this.getAttribute(name);
				return expected === undefined
					? actual !== null
					: actual === expected;
			}
			return this.tagName === trimmed.toUpperCase();
		});
	}

	querySelectorAll(selector) {
		const results = [];
		const visit = (node) => {
			for (const child of node.children) {
				if (child.matches(selector)) {
					results.push(child);
				}
				visit(child);
			}
		};
		visit(this);
		return results;
	}

	querySelector(selector) {
		return this.querySelectorAll(selector)[0] || null;
	}

	addEventListener(type, listener) {
		if (!this.listeners.has(type)) {
			this.listeners.set(type, []);
		}
		this.listeners.get(type).push(listener);
	}

	removeEventListener(type, listener) {
		const list = this.listeners.get(type);
		if (!list) {
			return;
		}
		const index = list.indexOf(listener);
		if (index !== -1) {
			list.splice(index, 1);
		}
	}

	dispatchEvent(event) {
		if (!event.target) {
			event.target = this;
		}
		let current = this;
		while (current) {
			const listeners = [...(current.listeners.get(event.type) || [])];
			for (const listener of listeners) {
				listener(event);
				if (event.immediatePropagationStopped) {
					break;
				}
			}
			current = event.bubbles ? current.parentNode : null;
		}
		return !event.defaultPrevented;
	}
}

function buildConnectDom({
	preListeners = () => {},
	withDialog = false,
	dialogReturnsFalse = false,
	connectOlder = false,
	initialConnect = '',
	initialRepository = 'owner/widget',
	initialBranch = 'main',
	initialSubdirectory = '',
	validate = null,
} = {}) {
	const doc = {
		createElement: (tag) => new FakeNode(tag),
	};
	const form = new FakeNode('form');
	form.ownerDocument = doc;

	const wrapper = new FakeNode('div', {
		'data-ran-booster-connect': '',
		'data-ran-booster-connect-type': 'plugin',
		'data-ran-booster-connect-managed': JSON.stringify(managed),
	});
	const select = new FakeNode('select', {
		'data-ran-booster-connect-select': '',
	});
	const noneOption = new FakeNode('option', { value: '' });
	noneOption.textContent = 'None';
	const widgetOption = new FakeNode('option', {
		value: 'widget/widget.php',
		'data-provider': 'github',
		'data-repository': 'owner/widget',
		'data-working-copy': '',
	});
	widgetOption.textContent = 'Widget';
	const otherOption = new FakeNode('option', {
		value: 'second/second.php',
		'data-provider': 'github',
		'data-repository': 'owner/second-widget',
		'data-working-copy': '',
	});
	otherOption.textContent = 'Second Widget';
	select.appendChild(noneOption);
	select.appendChild(widgetOption);
	select.appendChild(otherOption);
	Object.defineProperty(select, 'selectedOptions', {
		get() {
			const current = select.children.find(
				(opt) => opt.value === select.value
			);
			return current ? [current] : [];
		},
	});
	select.value = initialConnect;
	wrapper.appendChild(select);
	form.appendChild(wrapper);

	const repoInput = new FakeNode('input', {
		type: 'text',
		name: 'ran_booster[repository]',
		class: 'ran-booster-repository-input',
		value: initialRepository,
	});
	const providerInput = new FakeNode('select', {
		class: 'ran-booster-provider-input',
	});
	providerInput.value = 'github';
	const branchInput = new FakeNode('input', {
		type: 'text',
		name: 'ran_booster[branch]',
		class: 'ran-booster-branch-input',
		value: initialBranch,
	});
	const branchLookupButton = new FakeNode('button', {
		type: 'submit',
		name: 'ran_booster[branch_lookup]',
		value: '1',
		formnovalidate: '',
		'data-ran-booster-branch-lookup': '',
	});
	const subdirectoryInput = new FakeNode('input', {
		type: 'text',
		name: 'ran_booster[subdirectory]',
		class: 'ran-booster-subdirectory-input',
		value: initialSubdirectory,
	});
	const status = new FakeNode('div', {
		'data-ran-booster-repository-lookup-status': '',
	});
	form.appendChild(repoInput);
	form.appendChild(providerInput);
	form.appendChild(branchInput);
	form.appendChild(branchLookupButton);
	form.appendChild(subdirectoryInput);
	form.appendChild(status);

	const branchTab = new FakeNode('button', {
		'data-ran-booster-source-choice': 'branch',
		'aria-pressed': 'true',
	});
	form.appendChild(branchTab);

	const releaseTab = new FakeNode('button', {
		'data-ran-booster-source-choice': 'release_asset',
	});
	const releaseDesc = new FakeNode('span', {
		'data-ran-booster-source-description': '',
	});
	releaseDesc.textContent = 'Install published releases.';
	const releaseBadge = new FakeNode('span', {
		'data-ran-booster-source-badge': '',
	});
	releaseBadge.hidden = true;
	releaseTab.appendChild(releaseDesc);
	releaseTab.appendChild(releaseBadge);
	form.appendChild(releaseTab);

	const confirm = new FakeNode('fieldset', {
		'data-ran-booster-connect-confirm': '',
	});
	const confirmFields = new FakeNode('div', {
		class: 'ran-booster-settings-fields',
	});
	const confirmReplaceField = new FakeNode('div', {
		class: 'ran-booster-settings-field ran-booster-settings-field--wide',
	});
	const confirmReplaceLabel = new FakeNode('label');
	const confirmReplace = new FakeNode('input', {
		type: 'checkbox',
		name: 'ran_booster[confirm_replace]',
		value: '1',
		'data-ran-booster-connect-confirm-replace': '',
	});
	confirmReplace.checked = connectOlder;
	confirmReplaceLabel.appendChild(confirmReplace);
	confirmReplaceField.appendChild(confirmReplaceLabel);
	confirmFields.appendChild(confirmReplaceField);
	let confirmOlderBlock = null;
	let confirmOlderInput = null;
	let confirmOlderCommitInput = null;
	if (connectOlder) {
		confirmOlderBlock = new FakeNode('div', {
			class: 'ran-booster-settings-field ran-booster-settings-field--wide',
			'data-ran-booster-connect-older': '',
		});
		confirmOlderCommitInput = new FakeNode('input', {
			type: 'hidden',
			name: 'ran_booster[connect_older_commit]',
			value: '0123456789abcdef0123456789abcdef01234567',
		});
		confirmOlderInput = new FakeNode('input', {
			type: 'checkbox',
			name: 'ran_booster[confirm_older]',
			value: '1',
		});
		confirmOlderInput.required = true;
		confirmOlderBlock.appendChild(confirmOlderCommitInput);
		confirmOlderBlock.appendChild(confirmOlderInput);
		confirmFields.appendChild(confirmOlderBlock);
	}
	confirm.appendChild(confirmFields);
	form.appendChild(confirm);

	const primary = new FakeNode('button', {
		'data-ran-booster-install-submit': 'primary',
		'data-ran-booster-install-label': 'Install plugin',
		'data-ran-booster-connect-label': 'Connect plugin',
		'data-ran-booster-replace-label': 'Replace files and connect',
	});
	form.appendChild(primary);

	class FakeEvent {
		constructor(type, init = {}) {
			this.type = type;
			this.bubbles = Boolean(init.bubbles);
			this.cancelable = Boolean(init.cancelable);
			this.detail = init.detail;
			this.submitter = init.submitter ?? null;
			this.key = init.key ?? '';
			this.persisted = Boolean(init.persisted);
			this.target = init.target ?? null;
			this.defaultPrevented = false;
			this.immediatePropagationStopped = false;
		}

		preventDefault() {
			this.defaultPrevented = true;
		}

		stopImmediatePropagation() {
			this.immediatePropagationStopped = true;
		}
	}

	const submissions = [];
	form.requestSubmit = function (submitter = null) {
		const submitEvent = new FakeEvent('submit', {
			bubbles: true,
			cancelable: true,
			submitter,
		});
		form.dispatchEvent(submitEvent);
		if (!submitEvent.defaultPrevented) {
			const payload = {};
			if (
				confirmReplace.checked &&
				!confirm.disabled &&
				!confirmReplace.disabled
			) {
				payload['ran_booster[confirm_replace]'] =
					confirmReplace.value || '1';
			}
			if (
				confirmOlderInput &&
				confirmOlderInput.checked &&
				!confirm.disabled &&
				!confirmOlderInput.disabled
			) {
				payload['ran_booster[confirm_older]'] =
					confirmOlderInput.value || '1';
			}
			if (
				confirmOlderCommitInput &&
				!confirm.disabled &&
				!confirmOlderCommitInput.disabled
			) {
				payload['ran_booster[connect_older_commit]'] =
					confirmOlderCommitInput.value;
			}
			submissions.push({
				submitter,
				confirmDisabled: confirm.disabled,
				confirmReplaceChecked: confirmReplace.checked,
				payload,
			});
		}
	};

	preListeners({ form, releaseBadge });

	const announcements = [];
	const lookups = [];
	const dialogs = [];
	const windowListeners = new Map();
	const fakeWindow = {
		addEventListener(type, listener) {
			if (!windowListeners.has(type)) {
				windowListeners.set(type, []);
			}
			windowListeners.get(type).push(listener);
		},
		dispatchEvent(event) {
			for (const listener of [
				...(windowListeners.get(event.type) || []),
			]) {
				listener(event);
			}
			return !event.defaultPrevented;
		},
		ranBoosterNotice: {
			create(_intent, opts = {}) {
				const host = new FakeNode('div', {
					class: opts.className || '',
				});
				const content = new FakeNode('div');
				host.appendChild(content);
				return { host, content };
			},
		},
		ranBoosterAnnounce(text) {
			announcements.push(text);
		},
	};
	if (withDialog) {
		fakeWindow.ranBoosterOpenDialog = {
			confirm(trigger, title, description, onConfirm, onCancel, options) {
				const call = {
					trigger,
					title,
					description,
					onConfirm,
					onCancel,
					options,
				};
				dialogs.push(call);
				return dialogReturnsFalse ? false : call;
			},
		};
	}

	const initConnectSelect = loadInitConnectSelect({
		__: (text) => text,
		_x: (text) => text,
		sprintf: (template, ...args) => {
			let i = 0;
			return template.replace(/%(?:\d+\$)?s/g, () => args[i++] ?? '');
		},
		window: fakeWindow,
		Event: FakeEvent,
	});
	const deps = {
		lookup: (targetForm) => lookups.push(targetForm),
	};
	if (typeof validate === 'function') {
		deps.validate = validate;
	}
	initConnectSelect(form, undefined, deps);

	return {
		form,
		window: fakeWindow,
		select,
		repoInput,
		providerInput,
		branchInput,
		branchLookupButton,
		subdirectoryInput,
		status,
		branchTab,
		releaseTab,
		releaseDesc,
		releaseBadge,
		confirm,
		confirmReplaceField,
		confirmReplace,
		confirmOlderBlock,
		confirmOlderInput,
		confirmOlderCommitInput,
		primary,
		lookups,
		announcements,
		dialogs,
		submissions,
		FakeEvent,
	};
}

test('initConnectSelect keeps Releases selectable in Connect mode instead of blocking it', () => {
	const dom = buildConnectDom();

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(dom.releaseTab.getAttribute('aria-disabled'), null);
	assert.equal(
		dom.releaseTab.getAttribute('data-ran-booster-connect-blocked'),
		null
	);
	assert.equal(dom.releaseDesc.textContent, 'Install published releases.');
	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplace.required, true);
});

test('initConnectSelect removes stale lookup match notices when the user manually selects a Connect target', () => {
	const dom = buildConnectDom();

	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		1
	);

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		0
	);
});

test('initConnectSelect replaces any existing lookup match notice instead of appending duplicates', () => {
	const dom = buildConnectDom();

	for (let i = 0; i < 3; i++) {
		dom.form.dispatchEvent(
			new dom.FakeEvent('ran-booster:repository-context-changed', {
				bubbles: true,
				detail: { reason: 'lookup', found: true, repository },
			})
		);
	}
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		1
	);

	// Looking up a non-matching repository clears the previous match notice.
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: {
				reason: 'lookup',
				found: true,
				repository: {
					provider: 'github',
					provider_repository_id: '999',
					locator: 'owner/other',
				},
			},
		})
	);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		0
	);
});

test('initConnectSelect hides Branch replace-files confirmation when Releases is selected in Connect mode', () => {
	const dom = buildConnectDom();

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplace.required, true);

	// Selecting Releases lets the release workflow own its confirmation modal.
	dom.releaseTab.setAttribute('aria-pressed', 'true');
	dom.branchTab.setAttribute('aria-pressed', 'false');
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:install-summary-sync', {
			bubbles: true,
		})
	);

	assert.equal(dom.releaseTab.getAttribute('aria-pressed'), 'true');
	assert.equal(dom.releaseTab.getAttribute('aria-disabled'), null);
	assert.equal(dom.confirm.hidden, true);
	assert.equal(dom.confirmReplace.required, false);

	// Switching back to Branch restores the Branch replace-files confirmation.
	dom.branchTab.setAttribute('aria-pressed', 'true');
	dom.releaseTab.setAttribute('aria-pressed', 'false');
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:install-summary-sync', {
			bubbles: true,
		})
	);

	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplaceField.hidden, false);
	assert.equal(dom.confirmReplace.required, true);
});

test('initConnectSelect uses modal-only replace confirmation on Branch when ranBoosterOpenDialog.confirm is available', () => {
	const dom = buildConnectDom({ withDialog: true, validate: () => true });

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(dom.confirm.hidden, true);
	assert.equal(dom.confirm.disabled, false);
	assert.equal(dom.confirmReplace.required, false);
	assert.equal(dom.confirmReplace.checked, false);

	// Clicking primary opens the modal and prevents immediate submission.
	const clickEvent = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(clickEvent);
	assert.equal(clickEvent.defaultPrevented, true);
	assert.equal(dom.dialogs.length, 1);
	assert.equal(dom.dialogs[0].title, 'Replace the files of Widget?');
	assert.equal(
		dom.dialogs[0].options.confirmButtonText,
		'Replace files and connect'
	);

	// Cancelling leaves the checkbox unticked and returns focus to primary.
	dom.dialogs[0].onCancel();
	assert.equal(dom.confirmReplace.checked, false);
	assert.equal(dom.primary.focusedCount, 1);
	assert.equal(dom.submissions.length, 0);

	// Direct form submit (e.g. pressing Enter) also opens the modal.
	const submitEvent = new dom.FakeEvent('submit', {
		bubbles: true,
		cancelable: true,
	});
	dom.form.dispatchEvent(submitEvent);
	assert.equal(submitEvent.defaultPrevented, true);
	assert.equal(dom.dialogs.length, 2);

	// Confirming ticks the hidden (but enabled) checkbox and submits with ran_booster[confirm_replace]=1.
	dom.dialogs[1].onConfirm();
	assert.equal(dom.submissions.length, 1);
	assert.equal(dom.submissions[0].submitter, dom.primary);
	assert.equal(dom.submissions[0].confirmDisabled, false);
	assert.equal(dom.submissions[0].confirmReplaceChecked, true);
	assert.deepEqual(dom.submissions[0].payload, {
		'ran_booster[confirm_replace]': '1',
	});
	assert.equal(dom.confirmReplace.checked, true);
});

test('initConnectSelect resets confirmReplace when a confirmed submit is synchronously cancelled', () => {
	let blockSubmit = true;
	const dom = buildConnectDom({
		withDialog: true,
		validate: () => true,
		preListeners: ({ form }) => {
			form.addEventListener('submit', (event) => {
				if (blockSubmit) {
					event.preventDefault();
				}
			});
		},
	});

	dom.select.value = 'widget/widget.php';
	dom.select.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));

	const firstClick = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(firstClick);
	assert.equal(dom.dialogs.length, 1);

	// Another listener cancels the submit event, so confirmReplace must reset cleanly.
	dom.dialogs[0].onConfirm();
	assert.equal(dom.submissions.length, 0);
	assert.equal(dom.confirmReplace.checked, false);

	// Next click still opens the modal cleanly and succeeds once unblocked.
	blockSubmit = false;
	const secondClick = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(secondClick);
	assert.equal(secondClick.defaultPrevented, true);
	assert.equal(dom.dialogs.length, 2);

	dom.dialogs[1].onConfirm();
	assert.equal(dom.submissions.length, 1);
	assert.equal(
		dom.submissions[0].payload['ran_booster[confirm_replace]'],
		'1'
	);
});

test('initConnectSelect ignores formnovalidate and install_another submitters for Branch replace modal', () => {
	const dom = buildConnectDom({
		withDialog: true,
		initialConnect: 'widget/widget.php',
		validate: () => true,
	});

	const lookupButton = new FakeNode('button', {
		type: 'submit',
		name: 'ran_booster[branch_lookup]',
		formnovalidate: '',
		'data-ran-booster-branch-lookup': '',
	});
	const installAnotherButton = new FakeNode('button', {
		type: 'submit',
		name: 'ran_booster[install_another]',
		value: '1',
		'data-ran-booster-install-submit': 'another',
	});

	const lookupSubmit = new dom.FakeEvent('submit', {
		bubbles: true,
		cancelable: true,
		submitter: lookupButton,
	});
	dom.form.dispatchEvent(lookupSubmit);
	assert.equal(lookupSubmit.defaultPrevented, false);
	assert.equal(dom.dialogs.length, 0);

	const anotherSubmit = new dom.FakeEvent('submit', {
		bubbles: true,
		cancelable: true,
		submitter: installAnotherButton,
	});
	dom.form.dispatchEvent(anotherSubmit);
	assert.equal(anotherSubmit.defaultPrevented, false);
	assert.equal(dom.dialogs.length, 0);
});

test('initConnectSelect preserves downgrade consent while hiding redundant replace row when dialog is available', () => {
	const dom = buildConnectDom({
		withDialog: true,
		connectOlder: true,
		initialConnect: 'widget/widget.php',
		validate: () => true,
	});

	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplaceField.hidden, true);
	assert.equal(dom.confirmOlderBlock.hidden, false);
	assert.equal(dom.confirmReplace.checked, true);
	assert.equal(dom.confirmReplace.required, false);

	// Submitting downgrade consent does not reopen the replace modal.
	const clickEvent = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(clickEvent);
	assert.equal(clickEvent.defaultPrevented, false);
	assert.equal(dom.dialogs.length, 0);

	const submitEvent = new dom.FakeEvent('submit', {
		bubbles: true,
		cancelable: true,
		submitter: dom.primary,
	});
	dom.form.dispatchEvent(submitEvent);
	assert.equal(submitEvent.defaultPrevented, false);
	assert.equal(dom.dialogs.length, 0);

	// Switching to Releases hides the fieldset; switching back restores downgrade consent.
	dom.releaseTab.setAttribute('aria-pressed', 'true');
	dom.branchTab.setAttribute('aria-pressed', 'false');
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:package-source-changed', {
			bubbles: true,
		})
	);
	assert.equal(dom.confirm.hidden, true);
	assert.equal(dom.confirmReplace.checked, false);

	dom.branchTab.setAttribute('aria-pressed', 'true');
	dom.releaseTab.setAttribute('aria-pressed', 'false');
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:package-source-changed', {
			bubbles: true,
		})
	);
	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplaceField.hidden, true);
	assert.equal(dom.confirmReplace.checked, true);
});

test('initConnectSelect validates the form before opening the Branch replace modal on click or submit', () => {
	let valid = false;
	let validateCalls = 0;
	const dom = buildConnectDom({
		withDialog: true,
		initialConnect: 'widget/widget.php',
		validate: () => {
			validateCalls += 1;
			return valid;
		},
	});

	const invalidClick = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(invalidClick);
	assert.equal(invalidClick.defaultPrevented, true);
	assert.equal(validateCalls, 1);
	assert.equal(dom.dialogs.length, 0);

	const invalidSubmit = new dom.FakeEvent('submit', {
		bubbles: true,
		cancelable: true,
	});
	dom.form.dispatchEvent(invalidSubmit);
	assert.equal(invalidSubmit.defaultPrevented, true);
	assert.equal(validateCalls, 2);
	assert.equal(dom.dialogs.length, 0);

	// Once fields are valid, clicking primary opens the modal.
	valid = true;
	const validClick = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(validClick);
	assert.equal(validClick.defaultPrevented, true);
	assert.equal(validateCalls, 3);
	assert.equal(dom.dialogs.length, 1);
});

test('initConnectSelect invalidates retained downgrade consent when branch or Connect target changes', () => {
	// Case 1: changing the branch invalidates downgrade consent and re-requires modal confirmation.
	const branchDom = buildConnectDom({
		withDialog: true,
		connectOlder: true,
		initialConnect: 'widget/widget.php',
		initialBranch: 'legacy-1.0',
		validate: () => true,
	});

	assert.equal(branchDom.confirm.hidden, false);
	assert.equal(branchDom.confirmReplaceField.hidden, true);
	assert.equal(branchDom.confirmOlderBlock.hidden, false);
	assert.equal(branchDom.confirmReplace.checked, true);
	assert.equal(branchDom.confirmOlderInput.disabled, false);
	assert.equal(branchDom.confirmOlderCommitInput.disabled, false);

	// Ticking confirm_older without changing target inputs preserves downgrade consent.
	branchDom.confirmOlderInput.checked = true;
	branchDom.confirmOlderInput.dispatchEvent(
		new branchDom.FakeEvent('change', { bubbles: true })
	);
	assert.equal(branchDom.confirmOlderBlock.hidden, false);
	assert.equal(branchDom.confirmReplace.checked, true);

	// Editing the branch invalidates the downgrade warning and resets confirmReplace.
	branchDom.branchInput.value = 'main';
	branchDom.branchInput.dispatchEvent(
		new branchDom.FakeEvent('input', { bubbles: true })
	);
	assert.equal(branchDom.confirm.hidden, true);
	assert.equal(branchDom.confirmOlderBlock.hidden, true);
	assert.equal(branchDom.confirmOlderInput.disabled, true);
	assert.equal(branchDom.confirmOlderInput.required, false);
	assert.equal(branchDom.confirmOlderInput.checked, false);
	assert.equal(branchDom.confirmOlderCommitInput.disabled, true);
	assert.equal(branchDom.confirmReplace.checked, false);

	// Clicking primary now requires fresh modal confirmation and omits stale downgrade fields.
	const branchClick = new branchDom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	branchDom.primary.dispatchEvent(branchClick);
	assert.equal(branchClick.defaultPrevented, true);
	assert.equal(branchDom.dialogs.length, 1);

	branchDom.dialogs[0].onConfirm();
	assert.equal(branchDom.submissions.length, 1);
	assert.deepEqual(branchDom.submissions[0].payload, {
		'ran_booster[confirm_replace]': '1',
	});

	// Case 2: changing the Connect target to another package invalidates downgrade consent.
	const targetDom = buildConnectDom({
		withDialog: true,
		connectOlder: true,
		initialConnect: 'widget/widget.php',
		initialBranch: 'legacy-1.0',
		validate: () => true,
	});

	targetDom.select.value = 'second/second.php';
	targetDom.select.dispatchEvent(
		new targetDom.FakeEvent('change', { bubbles: true })
	);
	assert.equal(targetDom.confirm.hidden, true);
	assert.equal(targetDom.confirmOlderBlock.hidden, true);
	assert.equal(targetDom.confirmOlderInput.disabled, true);
	assert.equal(targetDom.confirmOlderCommitInput.disabled, true);
	assert.equal(targetDom.confirmReplace.checked, false);

	const targetClick = new targetDom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	targetDom.primary.dispatchEvent(targetClick);
	assert.equal(targetClick.defaultPrevented, true);
	assert.equal(targetDom.dialogs.length, 1);
	assert.equal(
		targetDom.dialogs[0].title,
		'Replace the files of Second Widget?'
	);
});

test('initConnectSelect routes Enter in text inputs to primary Replace modal without blocking Branch lookup clicks', () => {
	const dom = buildConnectDom({
		withDialog: true,
		initialConnect: 'widget/widget.php',
		validate: () => true,
	});

	let branchLookupClicks = 0;
	dom.branchLookupButton.addEventListener('click', (event) => {
		event.preventDefault();
		branchLookupClicks += 1;
	});

	// Pressing Enter in the branch text input prevents native lookup activation and opens the Replace modal.
	const enterInBranch = new dom.FakeEvent('keydown', {
		bubbles: true,
		cancelable: true,
		key: 'Enter',
	});
	dom.branchInput.dispatchEvent(enterInBranch);
	assert.equal(enterInBranch.defaultPrevented, true);
	assert.equal(branchLookupClicks, 0);
	assert.equal(dom.dialogs.length, 1);
	assert.equal(dom.dialogs[0].title, 'Replace the files of Widget?');

	// Cancelling returns focus to primary and keeps confirmReplace unticked.
	dom.dialogs[0].onCancel();
	assert.equal(dom.confirmReplace.checked, false);
	assert.equal(dom.primary.focusedCount, 1);

	// Pressing Enter in subdirectory input also routes to primary and opens the Replace modal.
	const enterInSubdirectory = new dom.FakeEvent('keydown', {
		bubbles: true,
		cancelable: true,
		key: 'Enter',
	});
	dom.subdirectoryInput.dispatchEvent(enterInSubdirectory);
	assert.equal(enterInSubdirectory.defaultPrevented, true);
	assert.equal(dom.dialogs.length, 2);

	// Confirming submits via primary with ran_booster[confirm_replace]=1.
	dom.dialogs[1].onConfirm();
	assert.equal(dom.submissions.length, 1);
	assert.equal(dom.submissions[0].submitter, dom.primary);
	assert.deepEqual(dom.submissions[0].payload, {
		'ran_booster[confirm_replace]': '1',
	});

	// Explicit clicks on the Branch lookup button still work untouched.
	const lookupClick = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.branchLookupButton.dispatchEvent(lookupClick);
	assert.equal(branchLookupClicks, 1);
});

test('initConnectSelect falls back to inline consent when ranBoosterOpenDialog.confirm returns false', () => {
	const dom = buildConnectDom({
		withDialog: true,
		dialogReturnsFalse: true,
		initialConnect: 'widget/widget.php',
		validate: () => true,
	});

	assert.equal(dom.confirm.hidden, true);
	assert.equal(dom.confirmReplace.required, false);
	assert.equal(dom.confirmReplace.checked, false);

	const clickEvent = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(clickEvent);
	assert.equal(clickEvent.defaultPrevented, true);
	assert.equal(dom.dialogs.length, 1);
	assert.equal(dom.submissions.length, 0);
	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplaceField.hidden, false);
	assert.equal(dom.confirmReplace.required, true);
	assert.equal(dom.confirmReplace.checked, false);
	assert.equal(dom.confirmReplace.focusedCount, 1);

	// Subsequent syncs keep the inline fallback visible instead of re-hiding it.
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:install-summary-sync', {
			bubbles: true,
		})
	);
	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplace.required, true);

	// Ticking the revealed checkbox lets the user submit cleanly without retrying the broken dialog.
	dom.confirmReplace.checked = true;
	dom.form.requestSubmit(dom.primary);
	assert.equal(dom.dialogs.length, 1);
	assert.equal(dom.submissions.length, 1);
	assert.deepEqual(dom.submissions[0].payload, {
		'ran_booster[confirm_replace]': '1',
	});

	// Returning via bfcache (persisted pageshow) also clears the inline fallback checkbox.
	dom.window.dispatchEvent(
		new dom.FakeEvent('pageshow', { persisted: true })
	);
	assert.equal(dom.confirm.hidden, false);
	assert.equal(dom.confirmReplace.required, true);
	assert.equal(dom.confirmReplace.checked, false);
});

test('initConnectSelect clears confirmReplace on persisted pageshow so bfcache return re-opens the modal', () => {
	const dom = buildConnectDom({
		withDialog: true,
		initialConnect: 'widget/widget.php',
		validate: () => true,
	});

	// First submit via modal confirmation.
	const firstClick = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(firstClick);
	assert.equal(dom.dialogs.length, 1);
	dom.dialogs[0].onConfirm();
	assert.equal(dom.submissions.length, 1);
	assert.equal(dom.confirmReplace.checked, true);

	// Non-persisted pageshow does not clear state unexpectedly.
	dom.window.dispatchEvent(
		new dom.FakeEvent('pageshow', { persisted: false })
	);
	assert.equal(dom.confirmReplace.checked, true);

	// Persisted pageshow (bfcache return) clears confirmReplace so the next click opens the modal again.
	dom.window.dispatchEvent(
		new dom.FakeEvent('pageshow', { persisted: true })
	);
	assert.equal(dom.confirmReplace.checked, false);
	assert.equal(dom.confirm.hidden, true);

	const secondClick = new dom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	dom.primary.dispatchEvent(secondClick);
	assert.equal(secondClick.defaultPrevented, true);
	assert.equal(dom.dialogs.length, 2);
});
