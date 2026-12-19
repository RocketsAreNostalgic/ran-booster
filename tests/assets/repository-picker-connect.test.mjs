import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);
const dialogSource = fs.readFileSync(
	new URL('../../assets/ran-booster-dialog.js', import.meta.url),
	'utf8'
);

function loadFunctionFrom(code, name) {
	const start = code.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `${name} must exist.`);
	const bodyStart = code.indexOf(') {', start);
	assert.notEqual(bodyStart, -1, `${name} must have a body.`);
	let depth = 0;
	for (let index = bodyStart + 2; index < code.length; index++) {
		if (code[index] === '{') {
			depth += 1;
		} else if (code[index] === '}' && --depth === 0) {
			return code.slice(start, index + 1);
		}
	}
	throw new Error(`${name} must be complete.`);
}

function loadFunction(name) {
	return Function(
		`"use strict"; return (${loadFunctionFrom(source, name)});`
	)();
}

function loadOpenConsentDialog(fakeWindow) {
	return Function(
		'window',
		'openDialog',
		`"use strict";
		${loadFunctionFrom(dialogSource, 'openConsentDialog')}
		return openConsentDialog;`
	)(fakeWindow, fakeWindow.ranBoosterOpenDialog);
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
	// Multiple eligible installed packages sharing an Update URI (e.g., monorepo) never auto-pivot.
	assert.equal(
		connectLookupMatch(
			[
				...choices,
				{
					identifier: 'widget-pro/widget-pro.php',
					provider: 'github',
					repository: 'owner/widget',
				},
			],
			[],
			repository,
			''
		),
		null
	);
	// Multiple managed packages colliding on provider, repository ID, and subfolder stay ambiguous.
	assert.equal(
		connectLookupMatch(
			[],
			[
				...managed,
				{
					...managed[0],
					name: 'Widget Duplicate',
					url: 'admin.php?page=ran-booster-plugins&package=widget-dup%2Fwidget-dup.php',
				},
			],
			repository,
			'packages/widget'
		),
		null
	);
});

test('the install form wires Connect, its confirmation and the lookup match', () => {
	assert.match(source, /initConnectSelect\(form, listeners\.signal, \{/);
	assert.match(source, /validate:\s*validatePackageForm/);
	assert.match(source, /window\.ranBoosterOpenDialog\?\.consent\?\.\(/);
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

	insertBefore(child, referenceNode) {
		if (child.parentNode) {
			child.remove();
		}
		child.parentNode = this;
		const index = referenceNode ? this.children.indexOf(referenceNode) : -1;
		if (index === -1) {
			this.children.push(child);
		} else {
			this.children.splice(index, 0, child);
		}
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
			if (trimmed.startsWith('#')) {
				return this.getAttribute('id') === trimmed.slice(1);
			}
			if (trimmed.startsWith('.')) {
				return this.className.split(/\s+/).includes(trimmed.slice(1));
			}
			const tagAttrMatch = trimmed.match(
				/^([a-z0-9-]+)?\[([^=\]]+)(?:="([^"]*)")?\]$/i
			);
			if (tagAttrMatch) {
				const [, tag, name, expected] = tagAttrMatch;
				if (tag && this.tagName !== tag.toUpperCase()) {
					return false;
				}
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
	connectOlderCommit = '0123456789abcdef0123456789abcdef01234567',
	type = 'plugin',
	providerLabel = 'GitHub',
	widgetWorkingCopy = '',
	extraChoices = [],
	initialConnect = '',
	initialAutoSelectedConnect = '',
	initialLookupMatch = false,
	initialRepository = 'owner/widget',
	initialBranch = 'main',
	branchShortCommit = '',
	initialSubdirectory = '',
	managedList = managed,
	validate = null,
} = {}) {
	const root = new FakeNode('div');
	const doc = {
		body: root,
		createElement: (tag) => new FakeNode(tag),
	};
	const form = new FakeNode('form', {
		'data-ran-booster-repository-found': '1',
		'data-ran-booster-package-mutation-available': '1',
		...(initialAutoSelectedConnect
			? {
					'data-ran-booster-auto-selected-connect':
						initialAutoSelectedConnect,
				}
			: {}),
	});
	form.ownerDocument = doc;
	root.appendChild(form);

	const wrapper = new FakeNode('div', {
		'data-ran-booster-connect': '',
		'data-ran-booster-connect-type': type,
		'data-ran-booster-connect-managed': JSON.stringify(managedList),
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
		'data-working-copy': widgetWorkingCopy,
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
	extraChoices.forEach((choice) => {
		const extra = new FakeNode('option', {
			value: choice.identifier,
			'data-provider': choice.provider || 'github',
			'data-repository': choice.repository || '',
			'data-working-copy': choice.workingCopy || '',
		});
		extra.textContent = choice.name || choice.identifier;
		select.appendChild(extra);
	});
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
	const providerOption = new FakeNode('option', {
		value: 'github',
		'data-label': providerLabel,
	});
	providerOption.textContent = providerLabel;
	providerInput.appendChild(providerOption);
	providerInput.value = 'github';
	Object.defineProperty(providerInput, 'selectedOptions', {
		get() {
			const current = providerInput.children.find(
				(opt) => opt.value === providerInput.value
			);
			return current ? [current] : [];
		},
	});
	const branchInput = new FakeNode('input', {
		type: 'text',
		name: 'ran_booster[branch]',
		class: 'ran-booster-branch-input',
		value: initialBranch,
	});
	if (branchShortCommit) {
		branchInput.setAttribute(
			'data-ran-booster-branch-short-commit',
			branchShortCommit
		);
		branchInput.setAttribute(
			'data-ran-booster-branch-commit-ref',
			initialBranch
		);
	}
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
	if (initialLookupMatch) {
		const serverNotice = new FakeNode('div', {
			class: 'ran-booster-repository-lookup__match',
		});
		const serverNoticeText = new FakeNode('p');
		serverNoticeText.textContent =
			'Widget is already on this site. Continuing will connect the installed copy instead of installing a new one.';
		serverNotice.appendChild(serverNoticeText);
		status.appendChild(serverNotice);
	}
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
	const confirmReplaceHelp = new FakeNode('p', {
		id: 'ran-booster-connect-replace-help',
		class: 'description',
	});
	confirmReplaceField.appendChild(confirmReplaceLabel);
	confirmReplaceField.appendChild(confirmReplaceHelp);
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
			value: connectOlderCommit,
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

	const actionsFooter = new FakeNode('div', {
		class: 'ran-booster-card-footer ran-booster-package-install-actions',
	});
	const primary = new FakeNode('button', {
		'data-ran-booster-install-submit': 'primary',
		'data-ran-booster-install-label':
			type === 'theme' ? 'Install theme' : 'Install plugin',
		'data-ran-booster-connect-label':
			type === 'theme' ? 'Connect theme' : 'Connect plugin',
		'data-ran-booster-replace-label': 'Replace files and connect',
	});
	const another = new FakeNode('button', {
		'data-ran-booster-install-submit': 'another',
	});
	actionsFooter.appendChild(primary);
	actionsFooter.appendChild(another);
	form.appendChild(actionsFooter);

	class FakeEvent {
		constructor(eventType, init = {}) {
			this.type = eventType;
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
		addEventListener(eventType, listener) {
			if (!windowListeners.has(eventType)) {
				windowListeners.set(eventType, []);
			}
			windowListeners.get(eventType).push(listener);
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
		fakeWindow.ranBoosterOpenDialog = (trigger, body, options) => {
			const checkbox = body.querySelector(
				'[data-ran-booster-connect-branch-consent]'
			);
			const footerButtons = options?.footer
				? options.footer.querySelectorAll('button')
				: [];
			const cancelButton = footerButtons[0] || null;
			const confirmButton = footerButtons[1] || null;
			let closed = false;
			const handle = {
				close() {
					if (closed) {
						return;
					}
					closed = true;
					options?.onClose?.();
				},
			};
			const call = {
				trigger,
				body,
				title: options?.title || '',
				description: options?.description || '',
				options,
				checkbox,
				cancelButton,
				confirmButton,
				bodyText: body.querySelector('p')?.textContent || '',
				checkboxLabel: body.querySelector('span')?.textContent || '',
				onConfirm() {
					if (checkbox) {
						checkbox.checked = true;
						checkbox.dispatchEvent(
							new FakeEvent('change', { bubbles: true })
						);
					}
					confirmButton?.dispatchEvent(
						new FakeEvent('click', { bubbles: true })
					);
				},
				onCancel() {
					cancelButton?.dispatchEvent(
						new FakeEvent('click', { bubbles: true })
					);
				},
			};
			dialogs.push(call);
			if (dialogReturnsFalse) {
				return null;
			}
			const moved = [body, options?.footer].filter(Boolean);
			if (!moved.every((node) => node.parentNode)) {
				return null;
			}
			return handle;
		};
		fakeWindow.ranBoosterOpenDialog.consent =
			loadOpenConsentDialog(fakeWindow);
	}

	const initConnectSelect = loadInitConnectSelect({
		__: (text) => text,
		_x: (text) => text,
		sprintf: (template, ...args) => {
			let i = 0;
			return template.replace(/%(?:\d+\$)?s/g, (match) => {
				const numbered = /^%(\d+)\$s$/.exec(match);
				if (numbered) {
					return String(args[Number(numbered[1]) - 1] ?? '');
				}
				return String(args[i++] ?? '');
			});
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
		confirmReplaceLabel,
		confirmReplaceHelp,
		confirmReplace,
		confirmOlderBlock,
		confirmOlderInput,
		confirmOlderCommitInput,
		actionsFooter,
		primary,
		another,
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

test('initConnectSelect uses modal-only replace confirmation on Branch when ranBoosterOpenDialog is available', () => {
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
	assert.equal(dom.dialogs[0].title, 'Connect installed plugin');
	assert.equal(dom.dialogs[0].description, 'Replace the files of Widget?');
	assert.equal(
		dom.dialogs[0].bodyText,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch main). Any file changes you have made locally will be lost.'
	);
	assert.equal(
		dom.dialogs[0].checkboxLabel,
		'I understand this will replace the installed files.'
	);
	assert.equal(dom.dialogs[0].cancelButton.textContent, 'Cancel');
	assert.equal(
		dom.dialogs[0].confirmButton.textContent,
		'Replace files and connect'
	);
	assert.equal(dom.dialogs[0].confirmButton.disabled, true);
	// Clicking confirm while checkbox is unchecked does nothing.
	dom.dialogs[0].confirmButton.dispatchEvent(
		new dom.FakeEvent('click', { bubbles: true })
	);
	assert.equal(dom.submissions.length, 0);

	// Cancelling leaves the checkbox unticked and returns focus to primary.
	dom.dialogs[0].onCancel();
	assert.equal(dom.confirmReplace.checked, false);
	assert.ok(dom.primary.focusedCount >= 1);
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
	assert.equal(dom.confirmReplaceField.hidden, false);
	assert.equal(dom.confirmReplaceLabel.hidden, true);
	assert.equal(dom.confirmReplaceHelp.hidden, false);
	assert.equal(
		dom.confirmReplaceHelp.textContent,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch main, commit 0123456). Any file changes you have made locally will be lost.'
	);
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
	assert.equal(dom.confirmReplaceField.hidden, false);
	assert.equal(dom.confirmReplaceLabel.hidden, true);
	assert.equal(dom.confirmReplaceHelp.hidden, false);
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
	assert.equal(branchDom.confirmReplaceField.hidden, false);
	assert.equal(branchDom.confirmReplaceLabel.hidden, true);
	assert.equal(branchDom.confirmReplaceHelp.hidden, false);
	assert.equal(
		branchDom.confirmReplaceHelp.textContent,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch legacy-1.0, commit 0123456). Any file changes you have made locally will be lost.'
	);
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
	assert.equal(targetDom.dialogs[0].title, 'Connect installed plugin');
	assert.equal(
		targetDom.dialogs[0].description,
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
	assert.equal(dom.dialogs[0].title, 'Connect installed plugin');
	assert.equal(dom.dialogs[0].description, 'Replace the files of Widget?');

	// Cancelling returns focus to primary and keeps confirmReplace unticked.
	dom.dialogs[0].onCancel();
	assert.equal(dom.confirmReplace.checked, false);
	assert.ok(dom.primary.focusedCount >= 1);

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

test('initConnectSelect auto-pivots unmanaged installed lookup matches to Connect mode with an escape hatch', () => {
	const dom = buildConnectDom({ withDialog: true, validate: () => true });

	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);

	// Auto-selects the installed package, switches primary button to Replace files and connect, and hides Install and add another.
	assert.equal(dom.select.value, 'widget/widget.php');
	assert.equal(dom.primary.textContent, 'Replace files and connect');
	assert.equal(dom.another.hidden, true);
	assert.equal(dom.status.hidden, false);

	const notices = dom.status.querySelectorAll(
		'.ran-booster-repository-lookup__match'
	);
	assert.equal(notices.length, 1);
	assert.match(
		notices[0].querySelector('p').textContent,
		/Widget is already on this site\. Continuing will connect the installed copy instead of installing a new one\./
	);
	assert.equal(dom.announcements.length, 1);

	// Escape hatch clears the auto-selected Connect target, restores Install mode, removes the notice, and focuses the select.
	const escapeHatch = notices[0].querySelector(
		'[data-ran-booster-connect-clear]'
	);
	assert.ok(escapeHatch);
	assert.equal(escapeHatch.textContent, 'Choose a different package');
	escapeHatch.dispatchEvent(new dom.FakeEvent('click', { bubbles: true }));

	assert.equal(dom.select.value, '');
	assert.equal(dom.primary.textContent, 'Install plugin');
	assert.equal(dom.another.hidden, false);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		0
	);
	assert.equal(dom.select.focusedCount, 1);
	assert.equal(dom.announcements.length, 2);
});

test('initConnectSelect auto-pivots working-copy installed matches to Connect plugin/theme and clears auto-selection on repo edit', () => {
	const dom = buildConnectDom({
		type: 'theme',
		widgetWorkingCopy: '.git',
	});

	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);

	assert.equal(dom.select.value, 'widget/widget.php');
	assert.equal(dom.primary.textContent, 'Connect theme');
	assert.equal(dom.another.hidden, true);

	// Editing the repository input clears the auto-selected Connect target back to Install mode.
	dom.repoInput.value = 'owner/other-theme';
	dom.repoInput.dispatchEvent(new dom.FakeEvent('input', { bubbles: true }));
	assert.equal(dom.select.value, '');
	assert.equal(dom.primary.textContent, 'Install theme');
	assert.equal(dom.another.hidden, false);
});

test('initConnectSelect prevents dead-end installs for already-managed matches and restores Install on repo edit', () => {
	const dom = buildConnectDom({
		initialSubdirectory: 'packages/widget',
	});

	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);

	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), '1');
	assert.equal(dom.primary.disabled, true);
	assert.equal(dom.primary.hidden, true);
	assert.equal(dom.another.disabled, true);
	assert.equal(dom.another.hidden, true);

	const promotedLink = dom.actionsFooter.querySelector(
		'[data-ran-booster-managed-match-link]'
	);
	assert.ok(promotedLink);
	assert.equal(promotedLink.textContent, 'Manage Widget');
	assert.equal(promotedLink.getAttribute('href'), managed[0].url);

	// Direct form submit is prevented while managed match is active.
	const submitEvent = new dom.FakeEvent('submit', {
		bubbles: true,
		cancelable: true,
		submitter: dom.primary,
	});
	dom.form.dispatchEvent(submitEvent);
	assert.equal(submitEvent.defaultPrevented, true);

	// Editing the repository input clears the managed lock and restores Install controls cleanly.
	dom.repoInput.value = 'owner/brand-new';
	dom.repoInput.dispatchEvent(new dom.FakeEvent('input', { bubbles: true }));
	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), null);
	assert.equal(
		dom.actionsFooter.querySelector(
			'[data-ran-booster-managed-match-link]'
		),
		null
	);
	assert.equal(dom.primary.hidden, false);
	assert.equal(dom.another.hidden, false);
});

test('initConnectSelect clears match notices, auto-selection, and managed locks atomically on subdirectory and programmatic repository change events', () => {
	// Case 1: Subdirectory input/change after unmanaged auto-pivot clears Connect selection and restores Install.
	for (const eventName of ['input', 'change']) {
		const dom = buildConnectDom({ withDialog: true, validate: () => true });
		dom.form.dispatchEvent(
			new dom.FakeEvent('ran-booster:repository-context-changed', {
				bubbles: true,
				detail: { reason: 'lookup', found: true, repository },
			})
		);
		assert.equal(dom.select.value, 'widget/widget.php');
		assert.equal(dom.primary.textContent, 'Replace files and connect');
		assert.equal(
			dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
				.length,
			1
		);

		dom.subdirectoryInput.value = 'packages/other';
		dom.subdirectoryInput.dispatchEvent(
			new dom.FakeEvent(eventName, { bubbles: true })
		);

		assert.equal(dom.select.value, '', eventName);
		assert.equal(dom.primary.textContent, 'Install plugin', eventName);
		assert.equal(dom.another.hidden, false, eventName);
		assert.equal(
			dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
				.length,
			0,
			eventName
		);
	}

	// Case 2: Subdirectory input/change after managed match restores Install AND clears the stale Already managed notice.
	for (const eventName of ['input', 'change']) {
		const dom = buildConnectDom({
			initialSubdirectory: 'packages/widget',
		});
		dom.form.dispatchEvent(
			new dom.FakeEvent('ran-booster:repository-context-changed', {
				bubbles: true,
				detail: { reason: 'lookup', found: true, repository },
			})
		);
		assert.equal(
			dom.form.getAttribute('data-ran-booster-managed-match'),
			'1'
		);
		assert.equal(
			dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
				.length,
			1
		);

		dom.subdirectoryInput.value = 'packages/second';
		dom.subdirectoryInput.dispatchEvent(
			new dom.FakeEvent(eventName, { bubbles: true })
		);

		assert.equal(
			dom.form.getAttribute('data-ran-booster-managed-match'),
			null,
			eventName
		);
		assert.equal(
			dom.actionsFooter.querySelector(
				'[data-ran-booster-managed-match-link]'
			),
			null,
			eventName
		);
		assert.equal(dom.primary.hidden, false, eventName);
		assert.equal(dom.primary.disabled, false, eventName);
		assert.equal(dom.another.hidden, false, eventName);
		assert.equal(
			dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
				.length,
			0,
			eventName
		);
	}

	// Case 3: Programmatic change-only event on repository input (without input) clears managed lock, promoted link, and notice.
	const dom = buildConnectDom({
		initialSubdirectory: 'packages/widget',
	});
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);
	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), '1');
	assert.equal(dom.primary.hidden, true);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		1
	);

	dom.repoInput.value = 'owner/other-repo';
	dom.repoInput.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));

	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), null);
	assert.equal(
		dom.actionsFooter.querySelector(
			'[data-ran-booster-managed-match-link]'
		),
		null
	);
	assert.equal(dom.primary.hidden, false);
	assert.equal(dom.primary.disabled, false);
	assert.equal(dom.another.hidden, false);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		0
	);
});

test('initConnectSelect leaves target selection to the operator when multiple eligible installed packages share an Update URI', () => {
	const dom = buildConnectDom({
		withDialog: true,
		extraChoices: [
			{
				identifier: 'widget-pro/widget-pro.php',
				name: 'Widget Pro',
				provider: 'github',
				repository: 'owner/widget',
			},
		],
	});

	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);

	assert.equal(dom.select.value, '');
	assert.equal(dom.primary.textContent, 'Install plugin');
	assert.equal(dom.another.hidden, false);
	assert.equal(
		dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
			.length,
		0
	);
});

test('initConnectSelect uses branch-only wording for unbound Branch Connect and includes commit SHA only when bound to the submit', () => {
	// Unbound Branch Connect never displays an unbound lookup commit SHA, even if present on the branch input.
	const unboundPlugin = buildConnectDom({
		withDialog: true,
		type: 'plugin',
		providerLabel: 'GitHub',
		initialConnect: 'widget/widget.php',
		initialBranch: 'main',
		branchShortCommit: 'abcdef1',
		validate: () => true,
	});
	unboundPlugin.primary.dispatchEvent(
		new unboundPlugin.FakeEvent('click', {
			bubbles: true,
			cancelable: true,
		})
	);
	assert.equal(unboundPlugin.dialogs[0].title, 'Connect installed plugin');
	assert.equal(
		unboundPlugin.dialogs[0].description,
		'Replace the files of Widget?'
	);
	assert.equal(
		unboundPlugin.dialogs[0].bodyText,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch main). Any file changes you have made locally will be lost.'
	);
	assert.equal(
		unboundPlugin.confirmReplaceHelp.textContent,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch main). Any file changes you have made locally will be lost.'
	);

	const unboundTheme = buildConnectDom({
		withDialog: true,
		type: 'theme',
		providerLabel: 'Bitbucket',
		initialConnect: 'widget/widget.php',
		initialBranch: 'release',
		branchShortCommit: '1234567',
		validate: () => true,
	});
	unboundTheme.primary.dispatchEvent(
		new unboundTheme.FakeEvent('click', { bubbles: true, cancelable: true })
	);
	assert.equal(unboundTheme.dialogs[0].title, 'Connect installed theme');
	assert.equal(
		unboundTheme.dialogs[0].bodyText,
		'When connecting an already installed theme, Booster downloads and replaces its files from Bitbucket (branch release). Any file changes you have made locally will be lost.'
	);

	// Bound commit SHA (older-build retry with ran_booster[connect_older_commit]) stays visible alongside backup acknowledgement and includes `, commit <short-sha>`.
	const boundOlder = buildConnectDom({
		withDialog: true,
		connectOlder: true,
		connectOlderCommit: 'abcdef1234567890abcdef1234567890abcdef12',
		type: 'plugin',
		providerLabel: 'GitHub',
		initialConnect: 'widget/widget.php',
		initialBranch: 'legacy-1.0',
		validate: () => true,
	});
	assert.equal(boundOlder.confirm.hidden, false);
	assert.equal(boundOlder.confirmReplaceField.hidden, false);
	assert.equal(boundOlder.confirmReplaceLabel.hidden, true);
	assert.equal(boundOlder.confirmReplaceHelp.hidden, false);
	assert.equal(boundOlder.confirmOlderBlock.hidden, false);
	assert.equal(
		boundOlder.confirmReplaceHelp.textContent,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch legacy-1.0, commit abcdef1). Any file changes you have made locally will be lost.'
	);

	// Ordinary unbound Branch Connect keeps inline copy hidden and opens the modal with branch-only wording.
	assert.equal(unboundPlugin.confirm.hidden, true);
	assert.equal(unboundTheme.confirm.hidden, true);

	// Editing the branch invalidates the bound commit and reverts to branch-only wording.
	boundOlder.branchInput.value = 'main';
	boundOlder.branchInput.dispatchEvent(
		new boundOlder.FakeEvent('input', { bubbles: true })
	);
	assert.equal(
		boundOlder.confirmReplaceHelp.textContent,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch main). Any file changes you have made locally will be lost.'
	);
	boundOlder.primary.dispatchEvent(
		new boundOlder.FakeEvent('click', { bubbles: true, cancelable: true })
	);
	assert.equal(
		boundOlder.dialogs[0].bodyText,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (branch main). Any file changes you have made locally will be lost.'
	);

	const defaultBranch = buildConnectDom({
		withDialog: true,
		type: 'theme',
		providerLabel: 'GitHub',
		initialConnect: 'widget/widget.php',
		initialBranch: '',
		validate: () => true,
	});
	defaultBranch.primary.dispatchEvent(
		new defaultBranch.FakeEvent('click', {
			bubbles: true,
			cancelable: true,
		})
	);
	assert.equal(
		defaultBranch.dialogs[0].bodyText,
		'When connecting an already installed theme, Booster downloads and replaces its files from GitHub (default branch). Any file changes you have made locally will be lost.'
	);
});

test('initConnectSelect hydrates server-rendered auto-selected Connect on boot and preserves genuine manual selections', () => {
	// 1. Server-rendered auto-selected match keeps its lookup notice on boot and clears cleanly on repo or subdirectory edits.
	for (const [controlKey, value] of [
		['repoInput', 'owner/other-plugin'],
		['subdirectoryInput', 'packages/other'],
	]) {
		const dom = buildConnectDom({
			withDialog: true,
			initialConnect: 'widget/widget.php',
			initialAutoSelectedConnect: 'widget/widget.php',
			initialLookupMatch: true,
		});
		dom.repoInput.setAttribute('data-ran-booster-update-uri-locked', '1');

		assert.equal(dom.select.value, 'widget/widget.php');
		assert.equal(dom.primary.textContent, 'Replace files and connect');
		assert.equal(dom.another.hidden, true);
		assert.equal(
			dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
				.length,
			1
		);

		dom[controlKey].value = value;
		dom[controlKey].dispatchEvent(
			new dom.FakeEvent('input', { bubbles: true })
		);

		assert.equal(dom.select.value, '', controlKey);
		assert.equal(
			dom.form.getAttribute('data-ran-booster-auto-selected-connect'),
			null,
			controlKey
		);
		assert.equal(
			dom.repoInput.getAttribute('data-ran-booster-update-uri-locked'),
			null,
			controlKey
		);
		assert.equal(dom.primary.textContent, 'Install plugin', controlKey);
		assert.equal(dom.another.hidden, false, controlKey);
		assert.equal(
			dom.status.querySelectorAll('.ran-booster-repository-lookup__match')
				.length,
			0,
			controlKey
		);
	}

	// 2. Server-rendered manual selection (no auto-selected attribute) stays preserved across repository/subdirectory edits and lookups.
	const manualDom = buildConnectDom({
		withDialog: true,
		initialConnect: 'widget/widget.php',
	});
	assert.equal(
		manualDom.form.getAttribute('data-ran-booster-auto-selected-connect'),
		null
	);
	assert.equal(manualDom.select.value, 'widget/widget.php');
	assert.equal(manualDom.primary.textContent, 'Replace files and connect');

	manualDom.subdirectoryInput.value = 'packages/other';
	manualDom.subdirectoryInput.dispatchEvent(
		new manualDom.FakeEvent('input', { bubbles: true })
	);
	assert.equal(manualDom.select.value, 'widget/widget.php');
	assert.equal(manualDom.primary.textContent, 'Replace files and connect');

	manualDom.repoInput.value = 'owner/other-plugin';
	manualDom.repoInput.dispatchEvent(
		new manualDom.FakeEvent('input', { bubbles: true })
	);
	assert.equal(manualDom.select.value, 'widget/widget.php');
	assert.equal(manualDom.primary.textContent, 'Replace files and connect');

	manualDom.form.dispatchEvent(
		new manualDom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository },
		})
	);
	assert.equal(manualDom.select.value, 'widget/widget.php');
	assert.equal(
		manualDom.status.querySelectorAll(
			'.ran-booster-repository-lookup__match'
		).length,
		0
	);
});

test('initConnectSelect keeps subfolder install discoverable when root package is managed and preserves duplicate-root blocking', () => {
	const rootManaged = [
		{
			provider: 'github',
			repository_id: '777',
			subdirectory: '',
			name: 'Root Widget',
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=root%2Froot.php',
		},
	];
	const dom = buildConnectDom({
		managedList: rootManaged,
		initialSubdirectory: '',
	});
	const disclosure = dom.form.ownerDocument.createElement('details');
	disclosure.setAttribute('id', 'ran-booster-branch-advanced-disclosure');
	disclosure.open = false;
	dom.form.appendChild(disclosure);

	let focused = false;
	dom.subdirectoryInput.focus = () => {
		focused = true;
	};

	const rootRepo = {
		...repository,
		provider_repository_id: '777',
	};
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository: rootRepo },
		})
	);

	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), '1');
	assert.equal(dom.primary.hidden, true);
	// Blur-triggered change on repositoryInput after Enter-to-lookup with unchanged value keeps the notice and cue intact.
	dom.repoInput.dispatchEvent(new dom.FakeEvent('change', { bubbles: true }));
	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), '1');
	const subfolderButton = dom.status.querySelector(
		'[data-ran-booster-managed-match-subfolder]'
	);
	assert.ok(subfolderButton);

	// Clicking the subfolder cue opens Advanced: branch and subfolder and focuses Repository subdirectory.
	subfolderButton.dispatchEvent(
		new dom.FakeEvent('click', { bubbles: true })
	);
	assert.equal(disclosure.open, true);
	assert.equal(focused, true);

	// Entering a subfolder clears the managed match and restores Install buttons.
	dom.subdirectoryInput.value = 'packages/addon';
	dom.subdirectoryInput.dispatchEvent(
		new dom.FakeEvent('input', { bubbles: true })
	);
	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), null);
	assert.equal(dom.primary.hidden, false);
	assert.equal(dom.primary.disabled, false);

	// Clearing the subfolder back to empty re-engages duplicate-root blocking.
	dom.subdirectoryInput.value = '';
	dom.subdirectoryInput.dispatchEvent(
		new dom.FakeEvent('input', { bubbles: true })
	);
	assert.equal(dom.form.getAttribute('data-ran-booster-managed-match'), '1');
	assert.equal(dom.primary.hidden, true);
	assert.equal(dom.primary.disabled, true);

	// Subsequent change/blur with the same managed match preserves the Manage link node and avoids duplicate announcements.
	const manageLinkBeforeChange = dom.form.querySelector(
		'[data-ran-booster-managed-match-link]'
	);
	const noticesBeforeChange = dom.status.children.length;
	const announcesBeforeChange = dom.announcements.length;
	dom.subdirectoryInput.dispatchEvent(
		new dom.FakeEvent('change', { bubbles: true })
	);
	assert.equal(
		dom.form.querySelector('[data-ran-booster-managed-match-link]'),
		manageLinkBeforeChange
	);
	assert.equal(dom.status.children.length, noticesBeforeChange);
	assert.equal(dom.announcements.length, announcesBeforeChange);

	// Repeat lookup that overwrites status contents restores the managed notice, #1812 subfolder cue, and announcement.
	dom.status.replaceChildren();
	dom.form.dispatchEvent(
		new dom.FakeEvent('ran-booster:repository-context-changed', {
			bubbles: true,
			detail: { reason: 'lookup', found: true, repository: rootRepo },
		})
	);
	assert.ok(
		dom.status.querySelector('.ran-booster-repository-lookup__match')
	);
	assert.ok(
		dom.status.querySelector('[data-ran-booster-managed-match-subfolder]')
	);
	assert.equal(dom.announcements.length, announcesBeforeChange + 1);
});

test('Branch Connect unifies replace and working-copy modals with transition cards and confirmAction forwards warning intent', () => {
	// 1. Branch Connect Replace opens with mist header tone and transition card.
	const replaceDom = buildConnectDom({
		withDialog: true,
		initialConnect: 'widget/widget.php',
		validate: () => true,
	});
	const replaceClick = new replaceDom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	replaceDom.primary.dispatchEvent(replaceClick);
	assert.equal(replaceClick.defaultPrevented, true);
	assert.equal(replaceDom.dialogs.length, 1);
	assert.equal(replaceDom.dialogs[0].options.headerTone, 'mist');
	const replaceCard = replaceDom.dialogs[0].body.querySelector(
		'[data-ran-booster-transition-card]'
	);
	assert.ok(replaceCard);
	assert.equal(
		replaceCard.getAttribute('data-ran-booster-transition-tone'),
		'mist'
	);

	// 2. Branch Connect Working Copy (.git) opens with sage tone, lock connector, zero consent checkboxes, and enabled confirm CTA.
	const workingDom = buildConnectDom({
		withDialog: true,
		widgetWorkingCopy: '.git',
		initialConnect: 'widget/widget.php',
		validate: () => true,
	});
	const workingClick = new workingDom.FakeEvent('click', {
		bubbles: true,
		cancelable: true,
	});
	workingDom.primary.dispatchEvent(workingClick);
	assert.equal(workingClick.defaultPrevented, true);
	assert.equal(workingDom.dialogs.length, 1);
	assert.equal(workingDom.dialogs[0].options.headerTone, 'sage');
	assert.equal(
		workingDom.dialogs[0].title,
		'Connect Widget without changing files?'
	);
	assert.equal(workingDom.dialogs[0].checkbox, null);
	assert.equal(workingDom.dialogs[0].confirmButton.disabled, false);
	assert.equal(
		workingDom.dialogs[0].confirmButton.textContent,
		'Connect plugin'
	);
	const workingCard = workingDom.dialogs[0].body.querySelector(
		'[data-ran-booster-transition-card]'
	);
	assert.ok(workingCard);
	assert.equal(
		workingCard.getAttribute('data-ran-booster-transition-tone'),
		'sage'
	);
	workingDom.dialogs[0].onConfirm();
	assert.equal(workingDom.submissions.length, 1);

	// 3. confirmAction in ran-booster-dialog.js forwards intent: 'warning'.
	const renderedProps = [];
	const mockBody = {
		children: [],
		append() {},
	};
	const mockDoc = {
		body: mockBody,
		createElement() {
			return {
				className: '',
				remove() {},
			};
		},
		addEventListener() {},
		removeEventListener() {},
	};
	const confirmAction = Function(
		'window',
		'confirming',
		'confirmSequence',
		`"use strict";
		${loadFunctionFrom(dialogSource, 'confirmAction')}
		return confirmAction;`
	)(
		{
			ranBoosterUI: {
				version: '0.26.0',
				AlertDialog: {
					Root: 'AlertRoot',
					Popup: 'AlertPopup',
				},
			},
			wp: {
				element: {
					createElement(type, props, ...children) {
						if (type === 'AlertPopup') {
							renderedProps.push(props);
						}
						return { type, props, children };
					},
					createRoot() {
						return { render() {}, unmount() {} };
					},
					flushSync(fn) {
						fn();
					},
				},
			},
		},
		false,
		0
	);
	assert.equal(
		confirmAction(
			{ ownerDocument: mockDoc, isConnected: true, focus() {} },
			'Caution',
			'Proceed?',
			() => {},
			() => {},
			{ intent: 'warning', confirmButtonText: 'Discard' }
		),
		true
	);
	assert.equal(renderedProps.length, 1);
	assert.equal(renderedProps[0].intent, 'warning');
	assert.equal(
		renderedProps[0]['data-ran-booster-confirm-intent'],
		'warning'
	);
	assert.equal(renderedProps[0].confirmButtonText, 'Discard');
});
