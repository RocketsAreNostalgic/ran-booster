/**
 * Asset contract and behavioral tests for provider modal dialog footers, URL/host validation,
 * and dynamic per-kind credential field metadata.
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const dialogSource = fs.readFileSync(
	new URL('../../assets/ran-booster-dialog.js', import.meta.url),
	'utf8'
);
const announceSource = fs.readFileSync(
	new URL('../../assets/ran-booster-announce.js', import.meta.url),
	'utf8'
);
const secureInputsSource = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

class FakeNode extends EventTarget {
	constructor(tag, doc, nodeType = 1) {
		super();
		this.tagName = tag.toUpperCase();
		this.nodeType = nodeType;
		this.ownerDocument = doc;
		this.parentNode = null;
		this.childNodes = [];
		this.attributes = new Map();
		this.dataset = {};
		this.className = '';
		this.hidden = false;
		this.disabled = false;
		this.required = false;
		this.checked = false;
		this.value = '';
		this.type = '';
		this.name = '';
		this.id = '';
		this.href = '';
		this.max = '';
		this.placeholder = '';
		this.noValidate = false;
		this._textContent = '';
		this.selectedIndex = 0;
		this.focused = 0;
		this.classList = {
			add: (...names) => {
				const set = new Set(
					this.className.split(/\s+/).filter(Boolean)
				);
				names.forEach((name) => set.add(name));
				this.className = Array.from(set).join(' ');
			},
			remove: (...names) => {
				const set = new Set(
					this.className.split(/\s+/).filter(Boolean)
				);
				names.forEach((name) => set.delete(name));
				this.className = Array.from(set).join(' ');
			},
			toggle: (name, force) => {
				const set = new Set(
					this.className.split(/\s+/).filter(Boolean)
				);
				const has = set.has(name);
				if (force === undefined ? !has : force) {
					set.add(name);
				} else {
					set.delete(name);
				}
				this.className = Array.from(set).join(' ');
			},
			contains: (name) =>
				this.className.split(/\s+/).filter(Boolean).includes(name),
		};
	}

	get parentElement() {
		return this.parentNode;
	}

	get children() {
		return this.childNodes.filter((child) => child.nodeType === 1);
	}

	get isConnected() {
		return (
			this === this.ownerDocument.body || !!this.parentNode?.isConnected
		);
	}

	get options() {
		if (this.tagName !== 'SELECT') {
			return [];
		}
		return this.querySelectorAll('option');
	}

	get elements() {
		if (this.tagName !== 'FORM') {
			return {};
		}
		const map = {};
		this.querySelectorAll('input, select, textarea, button').forEach(
			(control) => {
				if (control.name) {
					map[control.name] = control;
				}
			}
		);
		return map;
	}

	contains(node) {
		return (
			this === node ||
			this.childNodes.some((child) => child.contains(node))
		);
	}

	insertBefore(node, before) {
		node.remove();
		const index = this.childNodes.indexOf(before);
		this.childNodes.splice(
			index < 0 ? this.childNodes.length : index,
			0,
			node
		);
		node.parentNode = this;
		return node;
	}

	appendChild(node) {
		return this.insertBefore(node, null);
	}

	get textContent() {
		if (this.childNodes.length > 0) {
			return this.childNodes.map((child) => child.textContent).join('');
		}
		return this._textContent;
	}

	set textContent(value) {
		this._textContent = String(value ?? '');
		this.childNodes = [];
	}

	append(...nodes) {
		nodes.forEach((node) => this.appendChild(node));
	}

	replaceChildren(...nodes) {
		this.childNodes.slice().forEach((child) => child.remove());
		this.append(...nodes);
	}

	remove() {
		if (this.parentNode) {
			const siblings = this.parentNode.childNodes;
			siblings.splice(siblings.indexOf(this), 1);
			this.parentNode = null;
		}
	}

	replaceWith(node) {
		const parent = this.parentNode;
		parent.insertBefore(node, this);
		this.remove();
	}

	setAttribute(name, value) {
		const stringValue = String(value);
		this.attributes.set(name, stringValue);
		if (name === 'id') {
			this.id = stringValue;
		} else if (name === 'class') {
			this.className = stringValue;
		} else if (name === 'name') {
			this.name = stringValue;
		} else if (name === 'type') {
			this.type = stringValue;
		} else if (name === 'value') {
			this.value = stringValue;
		} else if (name === 'href') {
			this.href = stringValue;
		} else if (name === 'hidden') {
			this.hidden = true;
		} else if (name.startsWith('data-')) {
			const key = name
				.slice(5)
				.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
			this.dataset[key] = stringValue;
		}
	}

	getAttribute(name) {
		if (name === 'id' && this.id) {
			return this.id;
		}
		if (name === 'class' && this.className) {
			return this.className;
		}
		if (name === 'name' && this.name) {
			return this.name;
		}
		if (name === 'type' && this.type) {
			return this.type;
		}
		if (name === 'href' && this.href) {
			return this.href;
		}
		return this.attributes.has(name) ? this.attributes.get(name) : null;
	}

	hasAttribute(name) {
		if (name === 'hidden') {
			return this.hidden;
		}
		return this.attributes.has(name);
	}

	removeAttribute(name) {
		this.attributes.delete(name);
		if (name === 'hidden') {
			this.hidden = false;
		}
	}

	toggleAttribute(name, force) {
		const enable = force === undefined ? !this.hasAttribute(name) : force;
		if (enable) {
			this.setAttribute(name, '');
		} else {
			this.removeAttribute(name);
		}
	}

	focus() {
		this.focused += 1;
		this.ownerDocument.activeElement = this;
	}

	reset() {
		this.resetCount = (this.resetCount || 0) + 1;
	}

	dispatchEvent(event) {
		if (!event.target) {
			Object.defineProperty(event, 'target', {
				value: this,
				configurable: true,
			});
		}
		if (event.bubbles && this.parentNode && !event.cancelBubble) {
			super.dispatchEvent(event);
			return this.parentNode.dispatchEvent(event);
		}
		return super.dispatchEvent(event);
	}

	matches(selector) {
		return selector
			.split(',')
			.map((part) => part.trim())
			.some((part) => matchesSingleSelector(this, part));
	}

	closest(selector) {
		let current = this;
		while (current && current.nodeType === 1) {
			if (current.matches(selector)) {
				return current;
			}
			current = current.parentNode;
		}
		return null;
	}

	querySelectorAll(selector) {
		const results = [];
		const parts = selector.split(',').map((part) => part.trim());
		const walk = (node) => {
			for (const child of node.childNodes) {
				if (child.nodeType !== 1) {
					continue;
				}
				if (
					parts.some((part) => matchesDescendant(child, this, part))
				) {
					results.push(child);
				}
				walk(child);
			}
		};
		walk(this);
		return results;
	}

	querySelector(selector) {
		return this.querySelectorAll(selector)[0] || null;
	}
}

function matchesDescendant(node, root, selector) {
	const tokens = selector.split(/\s+/).filter(Boolean);
	if (!matchesSingleSelector(node, tokens[tokens.length - 1])) {
		return false;
	}
	if (tokens.length === 1) {
		return true;
	}
	let index = tokens.length - 2;
	let current = node.parentNode;
	while (current && current !== root && index >= 0) {
		if (matchesSingleSelector(current, tokens[index])) {
			index -= 1;
		}
		current = current.parentNode;
	}
	return index < 0;
}

function matchesSingleSelector(node, selector) {
	if (node.nodeType !== 1) {
		return false;
	}
	let remaining = selector;
	if (remaining.endsWith(':disabled')) {
		if (!node.disabled) {
			return false;
		}
		remaining = remaining.slice(0, -':disabled'.length);
	}
	const attrRegex = /\[([^\]=]+)(?:="([^"]*)")?\]/g;
	let match;
	while ((match = attrRegex.exec(remaining)) !== null) {
		const [, attr, expected] = match;
		if (expected === undefined) {
			if (!node.hasAttribute(attr)) {
				return false;
			}
		} else if (node.getAttribute(attr) !== expected) {
			return false;
		}
	}
	remaining = remaining.replace(attrRegex, '');
	const idMatch = remaining.match(/#([A-Za-z0-9_-]+)/);
	if (idMatch) {
		if (node.id !== idMatch[1]) {
			return false;
		}
		remaining = remaining.replace(idMatch[0], '');
	}
	const classes = [];
	remaining = remaining.replace(/\.([A-Za-z0-9_-]+)/g, (_, cls) => {
		classes.push(cls);
		return '';
	});
	if (classes.some((cls) => !node.classList.contains(cls))) {
		return false;
	}
	if (remaining && node.tagName !== remaining.toUpperCase()) {
		return false;
	}
	return true;
}

function createHarness({
	withDialogRuntime = true,
	replacementOptions = [],
	storageSetupNote = false,
	manualServerError = '',
	withManualSetup = false,
} = {}) {
	const doc = new EventTarget();
	doc.readyState = 'complete';
	doc.body = new FakeNode('body', doc);
	doc.activeElement = doc.body;
	doc.createElement = (tag) => new FakeNode(tag, doc);
	doc.createComment = (text) => new FakeNode('#comment:' + text, doc, 8);
	doc.getElementById = (id) => doc.body.querySelector('#' + id);
	doc.querySelector = (selector) => doc.body.querySelector(selector);
	doc.querySelectorAll = (selector) => doc.body.querySelectorAll(selector);

	const el = (tag, attrs = {}, children = []) => {
		const node = doc.createElement(tag);
		for (const [key, value] of Object.entries(attrs)) {
			if (key === 'text') {
				node.textContent = value;
			} else if (key === 'hidden') {
				node.hidden = Boolean(value);
			} else if (key === 'required') {
				node.required = Boolean(value);
			} else if (key === 'disabled') {
				node.disabled = Boolean(value);
			} else if (key === 'checked') {
				node.checked = Boolean(value);
			} else if (key === 'value') {
				node.value = value;
			} else {
				node.setAttribute(key, value);
			}
		}
		children.forEach((child) => node.appendChild(child));
		return node;
	};

	const renderRecord = {
		mountedRoots: [],
		lastTree: null,
		footerSlot: null,
		contentSlot: null,
	};

	const renderVNode = (vnode, container) => {
		if (
			vnode === null ||
			vnode === undefined ||
			typeof vnode === 'boolean'
		) {
			return;
		}
		if (Array.isArray(vnode)) {
			vnode.forEach((item) => renderVNode(item, container));
			return;
		}
		if (typeof vnode === 'string' || typeof vnode === 'number') {
			container.textContent += String(vnode);
			return;
		}
		const node = doc.createElement(
			typeof vnode.type === 'string' ? vnode.type : 'div'
		);
		if (vnode.props?.className) {
			node.className = vnode.props.className;
		}
		if (vnode.type === 'Dialog.Footer') {
			node.setAttribute('data-wp-ui-dialog-footer', 'true');
			renderRecord.footerSlot = node;
		}
		if (vnode.type === 'Dialog.Content') {
			node.setAttribute('data-wp-ui-dialog-content', 'true');
			renderRecord.contentSlot = node;
		}
		if (vnode.type === 'Dialog.CloseIconButton') {
			node.setAttribute('data-wp-ui-dialog-close-icon', 'true');
		}
		container.appendChild(node);
		vnode.children.forEach((child) => renderVNode(child, node));
		if (typeof vnode.props?.ref === 'function') {
			vnode.props.ref(node);
		}
	};

	const window = new EventTarget();
	window.CSS = {
		escape: (value) => String(value).replace(/([^\w-])/g, '\\$1'),
	};
	window.location = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
		search: '',
		assign() {},
	};
	window.setTimeout = () => 1;
	window.clearTimeout = () => {};
	window.confirm = () => false;
	window.wp = {
		domReady(callback) {
			if (doc.readyState === 'loading') {
				doc.addEventListener('DOMContentLoaded', callback, {
					once: true,
				});
				return;
			}
			callback();
		},
		i18n: {
			__: (text) => text,
			_n: (single, plural, count) => (count === 1 ? single : plural),
			sprintf: (template, ...values) => {
				let i = 0;
				return template.replace(/%(?:\d+\$)?[ds]/g, () =>
					String(values[i++])
				);
			},
		},
		element: {
			createElement: (type, props, ...children) => ({
				type,
				props: props || {},
				children: children.flat(),
			}),
			createRoot: (host) => {
				const rootObj = {
					host,
					lastRootProps: null,
					render(tree) {
						renderRecord.lastTree = tree;
						rootObj.lastRootProps = tree?.props || null;
						const portal =
							tree?.children?.[0]?.props?.portal?.props
								?.container || host;
						portal.replaceChildren();
						if (tree?.props?.open) {
							renderVNode(tree, portal);
						} else {
							tree?.props?.onOpenChangeComplete?.(false);
						}
					},
					unmount() {
						host.replaceChildren();
					},
				};
				renderRecord.mountedRoots.push(rootObj);
				return rootObj;
			},
			flushSync: (callback) => callback(),
		},
	};

	if (withDialogRuntime) {
		window.ranBoosterUI = {
			version: '0.26.0',
			Dialog: {
				Root: 'Dialog.Root',
				Popup: 'Dialog.Popup',
				Header: 'Dialog.Header',
				Title: 'Dialog.Title',
				Description: 'Dialog.Description',
				Content: 'Dialog.Content',
				Footer: 'Dialog.Footer',
				CloseIconButton: 'Dialog.CloseIconButton',
				Portal: 'Dialog.Portal',
			},
		};
	}

	// Build all 3 provider dialogs matching views/provider/modals.php.
	const region = el('div', { id: 'ran-booster-provider-profile-region' });

	const accessTrigger = el('a', {
		href: 'https://example.test/wp-admin/admin.php?add_credential=1',
		class: 'ran-booster-open-credential-modal',
		'data-modal': 'access',
		'data-id': '',
	});
	const accessError = el(
		'div',
		{ id: 'ran-booster-access-profile-error', hidden: true },
		[
			el('div', { 'data-ran-booster-ui-notice-content': '' }, [
				el('p', { 'data-ran-booster-ui-notice-primary': '' }),
			]),
		]
	);
	const accessLabelError = el(
		'p',
		{
			id: 'ran-booster-access-label-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const accessSecretError = el(
		'p',
		{
			id: 'ran-booster-access-secret-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const accessExpiryError = el(
		'p',
		{
			id: 'ran-booster-access-expires-on-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const accessLabelInput = el('input', {
		id: 'ran-booster-access-label',
		name: 'ran_booster[label]',
		required: true,
		'data-error-target': 'ran-booster-access-label-error',
	});
	const accessKindSelect = el(
		'select',
		{
			id: 'ran-booster-access-kind',
			name: 'ran_booster[kind]',
			class: 'ran-booster-credential-kind',
		},
		[
			el('option', {
				value: 'token',
				'data-secret-label': 'Token',
				'data-secret-placeholder': 'ghp_...',
			}),
		]
	);
	accessKindSelect.value = 'token';
	const accessExpiryInput = el('input', {
		id: 'ran-booster-access-expires-on',
		type: 'date',
		name: 'ran_booster[expires_on]',
		'data-provider-max': '2027-06-01',
		'data-error-target': 'ran-booster-access-expires-on-error',
		'aria-describedby': 'ran-booster-expiry-removal-help',
	});
	const accessSelfDestruct = el('input', {
		type: 'checkbox',
		name: 'ran_booster[self_destruct]',
		class: 'ran-booster-credential-self-destruct',
	});
	const accessSecretInput = el('input', {
		id: 'ran-booster-access-secret',
		type: 'password',
		name: 'ran_booster[secret]',
		class: 'ran-booster-secret-input',
		required: true,
		'data-saved': 'false',
		'data-error-target': 'ran-booster-access-secret-error',
		'aria-describedby': 'ran-booster-access-secret-help',
	});
	const accessCancel = el('a', {
		href: 'https://example.test/credentials',
		'data-credential-cancel': '',
		text: 'Cancel',
	});
	const accessSubmit = el('button', {
		type: 'submit',
		form: 'ran-booster-access-profile-form',
		text: 'Save credential',
	});
	const accessFooter = el(
		'div',
		{
			class: 'ran-booster-credential-modal__actions',
			'data-dialog-footer': '',
		},
		[accessCancel, accessSubmit]
	);
	const accessEditTrigger = el('a', {
		href: 'https://example.test/wp-admin/admin.php?replace_credential=cred_1',
		class: 'ran-booster-open-credential-modal',
		'data-modal': 'access',
		'data-id': 'cred_1',
		'data-label': 'Existing key',
		'data-kind': 'token',
		'data-expires-on': '2099-05-01',
		'data-provider-expires-on': '2099-06-01',
		'data-self-destruct': '1',
		'data-destroy-on': '2099-05-01',
	});
	const accessReplaceTrigger = el('a', {
		href: 'https://example.test/wp-admin/admin.php?replace_credential=cred_1&require_secret=1',
		class: 'ran-booster-open-credential-modal',
		'data-modal': 'access',
		'data-require-secret': '1',
		'data-id': 'cred_1',
		'data-label': 'Existing key',
		'data-kind': 'token',
		'data-expires-on': '2099-05-01',
		'data-provider-expires-on': '2099-06-01',
		'data-self-destruct': '1',
		'data-destroy-on': '2099-05-01',
	});
	const accessRequireSecretInput = el('input', {
		type: 'hidden',
		name: 'ran_booster[require_secret]',
		value: '',
	});
	const accessStorageSetupNote = storageSetupNote
		? el('p', {
				class: 'description',
				'data-ran-booster-storage-setup-note': '',
				text: 'Booster will create encrypted storage for credentials and add one line to wp-config.php.',
			})
		: null;
	const accessForm = el(
		'form',
		{ id: 'ran-booster-access-profile-form', novalidate: '' },
		[
			accessError,
			el('input', { type: 'hidden', name: 'ran_booster[id]', value: '' }),
			accessRequireSecretInput,
			accessLabelInput,
			accessLabelError,
			el('p', { 'data-credential-native-help': '' }),
			accessKindSelect,
			accessExpiryInput,
			accessExpiryError,
			accessSelfDestruct,
			el('span', { class: 'ran-booster-secret-label' }),
			accessSecretInput,
			accessSecretError,
			el('span', {
				id: 'ran-booster-access-secret-help',
				'data-access-secret-help': '',
				'data-add-message': 'Required when adding.',
				'data-edit-message': 'Saved.',
			}),
			...(accessStorageSetupNote ? [accessStorageSetupNote] : []),
			accessFooter,
		]
	);
	const accessEditor = el(
		'div',
		{
			id: 'ran-booster-credential-editor',
			'data-credential-modal': 'access',
			'data-provider-label': 'GitHub',
			hidden: true,
		},
		[
			el('h2', {
				class: 'ran-booster-dialog__title',
				text: 'Add repository credential',
			}),
			accessForm,
		]
	);

	// Delete credential dialog
	const deleteTrigger = el('a', {
		href: 'https://example.test/confirm-delete',
		class: 'ran-booster-open-delete-credential-modal',
		'data-id': 'cred_1',
		'data-label': 'Deployment key',
		'data-usage-total': '0',
		'data-usage-listed': '0',
		'data-public-lookup-default': '1',
	});
	const deleteBlockedTrigger = el('a', {
		href: 'https://example.test/confirm-delete-blocked',
		class: 'ran-booster-open-delete-credential-modal',
		'data-id': 'cred_2',
		'data-label': 'In-use key',
		'data-usage-total': '2',
		'data-usage-listed': '0',
		'data-public-lookup-default': '0',
	});
	const deleteInUsePublicTrigger = el('a', {
		href: 'https://example.test/confirm-delete-public',
		class: 'ran-booster-open-delete-credential-modal',
		'data-id': 'cred_2',
		'data-label': 'In-use default key',
		'data-usage-total': '2',
		'data-usage-listed': '0',
		'data-public-lookup-default': '1',
	});
	const deleteCancel = el('button', {
		type: 'button',
		'data-delete-credential-cancel': '',
		text: 'Cancel',
	});
	const deleteConfirm = el('button', {
		type: 'submit',
		form: 'ran-booster-delete-access-profile-form',
		'data-delete-credential-confirm': '',
		text: 'Delete',
	});
	const deleteFooter = el(
		'div',
		{
			class: 'ran-booster-credential-modal__actions',
			'data-dialog-footer': '',
		},
		[deleteCancel, deleteConfirm]
	);
	const deleteReplacementSelect = el(
		'select',
		{
			id: 'ran-booster-delete-access-replacement',
			name: 'ran_booster[replacement_id]',
			'data-delete-credential-replacement': '',
			'data-error-target': 'ran-booster-delete-access-replacement-error',
			'aria-describedby': 'ran-booster-delete-access-replacement-help',
			disabled: true,
		},
		[
			el('option', { value: '', text: 'Choose a replacement' }),
			el('option', {
				value: ':default',
				text: 'Default / public repository',
			}),
			...replacementOptions.map((option) =>
				el('option', { value: option.id, text: option.label })
			),
		]
	);
	const deleteReplacementError = el(
		'p',
		{
			id: 'ran-booster-delete-access-replacement-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const deleteReplacementField = el(
		'div',
		{
			class: 'ran-booster-credential-modal__field',
			'data-delete-credential-replacement-field': '',
			hidden: true,
		},
		[
			deleteReplacementSelect,
			deleteReplacementError,
			el('span', { id: 'ran-booster-delete-access-replacement-help' }),
		]
	);
	const deletePublicTransferInput = el('input', {
		id: 'ran-booster-delete-access-transfer-public-lookup',
		type: 'checkbox',
		name: 'ran_booster[transfer_public_lookup]',
		value: '1',
		checked: true,
		disabled: true,
		'data-delete-credential-public-transfer-input': '',
	});
	const deletePublicTransferField = el(
		'div',
		{
			class: 'ran-booster-credential-modal__field',
			'data-delete-credential-public-transfer': '',
			hidden: true,
		},
		[deletePublicTransferInput]
	);
	const deletePublicDefaultMessage = el('p', {
		'data-delete-credential-public-default': '',
		text: 'This credential is the default for public repository lookup.',
		hidden: true,
	});
	const deleteForm = el(
		'form',
		{ id: 'ran-booster-delete-access-profile-form', novalidate: '' },
		[
			el('input', { type: 'hidden', name: 'ran_booster[id]', value: '' }),
			el('p', { id: 'ran-booster-delete-access-modal-description' }, [
				el('span', { text: 'You are about to delete ' }),
				el('strong', { 'data-delete-credential-label': '' }),
				el('span', {
					text: ' from this site. This removes its saved secret and cannot be undone.',
				}),
			]),
			el('p', {
				'data-delete-credential-unused': '',
				text: 'Booster has verified that no managed package currently uses this credential.',
			}),
			el('p', { 'data-delete-credential-in-use': '', hidden: true }),
			el('div', { 'data-delete-credential-packages': '', hidden: true }, [
				el('div', { 'data-delete-credential-package-list': '' }),
			]),
			deleteReplacementField,
			deletePublicTransferField,
			deletePublicDefaultMessage,
			el(
				'div',
				{ id: 'ran-booster-delete-access-profile-error', hidden: true },
				[
					el('div', { 'data-ran-booster-ui-notice-content': '' }, [
						el('p', { 'data-ran-booster-ui-notice-primary': '' }),
					]),
				]
			),
			deleteFooter,
		]
	);
	const deleteModal = el(
		'div',
		{
			id: 'ran-booster-delete-access-modal',
			'data-credential-delete-modal': '',
			hidden: true,
		},
		[
			el('h2', {
				class: 'ran-booster-dialog__title',
				text: 'Delete repository credential?',
			}),
			deleteForm,
		]
	);

	// Swap consumers dialog
	const swapTrigger = el('a', {
		href: 'https://example.test/confirm-swap',
		class: 'ran-booster-open-swap-credential-modal',
		'data-id': 'cred_2',
		'data-label': 'Expired key',
		'data-usage-total': '2',
		'data-usage-listed': '0',
		'data-public-lookup-default': '1',
	});
	const swapPublicOnlyTrigger = el('a', {
		href: 'https://example.test/confirm-swap-public',
		class: 'ran-booster-open-swap-credential-modal',
		'data-id': 'cred_2',
		'data-label': 'Lookup key',
		'data-usage-total': '0',
		'data-usage-listed': '0',
		'data-public-lookup-default': '1',
	});
	const swapCancel = el('button', {
		type: 'button',
		'data-swap-credential-cancel': '',
		text: 'Cancel',
	});
	const swapConfirm = el('button', {
		type: 'submit',
		form: 'ran-booster-swap-access-profile-form',
		'data-swap-credential-confirm': '',
		text: 'Swap consumers',
	});
	const swapFooter = el(
		'div',
		{
			class: 'ran-booster-credential-modal__actions',
			'data-dialog-footer': '',
		},
		[swapCancel, swapConfirm]
	);
	const swapReplacementSelect = el(
		'select',
		{
			id: 'ran-booster-swap-access-replacement',
			name: 'ran_booster[replacement_id]',
			'data-swap-credential-replacement': '',
			'data-error-target': 'ran-booster-swap-access-replacement-error',
			'aria-describedby': 'ran-booster-swap-access-replacement-help',
		},
		[
			el('option', { value: '', text: 'Choose a replacement' }),
			...replacementOptions.map((option) =>
				el('option', { value: option.id, text: option.label })
			),
		]
	);
	const swapReplacementError = el(
		'p',
		{
			id: 'ran-booster-swap-access-replacement-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const swapTransferInput = el('input', {
		id: 'ran-booster-swap-access-transfer-public-lookup',
		type: 'checkbox',
		name: 'ran_booster[transfer_public_lookup]',
		value: '1',
		checked: true,
		disabled: true,
		'data-swap-credential-public-transfer-input': '',
	});
	const swapTransferField = el(
		'div',
		{
			class: 'ran-booster-credential-modal__field',
			'data-swap-credential-public-transfer': '',
			hidden: true,
		},
		[swapTransferInput]
	);
	const swapPublicOnlyNote = el('p', {
		'data-swap-credential-public-only': '',
		hidden: true,
	});
	const swapError = el(
		'div',
		{
			id: 'ran-booster-swap-access-profile-error',
			tabindex: '-1',
			hidden: true,
		},
		[
			el('div', { 'data-ran-booster-ui-notice-content': '' }, [
				el('p', { 'data-ran-booster-ui-notice-primary': '' }),
			]),
		]
	);
	const swapForm = el(
		'form',
		{ id: 'ran-booster-swap-access-profile-form', novalidate: '' },
		[
			el('input', { type: 'hidden', name: 'ran_booster[id]', value: '' }),
			el('p', { id: 'ran-booster-swap-access-modal-description' }, [
				el('strong', { 'data-swap-credential-label': '' }),
			]),
			el('p', { 'data-swap-credential-in-use': '', hidden: true }),
			el(
				'section',
				{
					'data-swap-credential-packages': '',
					'aria-labelledby':
						'ran-booster-swap-credential-packages-title',
					hidden: true,
				},
				[el('div', { 'data-swap-credential-package-list': '' })]
			),
			swapReplacementSelect,
			swapReplacementError,
			el('span', {
				id: 'ran-booster-swap-access-replacement-help',
				'data-swap-credential-replacement-help': '',
				'data-packages-message': 'Packages message',
				'data-public-only-message': 'Public only message',
			}),
			swapTransferField,
			swapPublicOnlyNote,
			swapError,
			swapFooter,
		]
	);
	const swapModal = el(
		'div',
		{
			id: 'ran-booster-swap-access-modal',
			'data-credential-swap-modal': '',
			hidden: true,
		},
		[
			el('h2', {
				class: 'ran-booster-dialog__title',
				text: 'Swap credential consumers',
			}),
			swapForm,
		]
	);

	// Webhook secret dialog
	const webhookTrigger = el('button', {
		type: 'button',
		class: 'ran-booster-open-credential-modal',
		'data-modal': 'webhook',
	});
	const webhookEditTrigger = el('button', {
		type: 'button',
		class: 'ran-booster-open-credential-modal',
		'data-modal': 'webhook',
		'data-id': 'wh_1',
		'data-label': 'Existing webhook',
		'data-scope': 'owner',
		'data-target': 'acme',
		'data-webhook-in-use': '1',
	});
	const webhookUnusedEditTrigger = el('button', {
		type: 'button',
		class: 'ran-booster-open-credential-modal',
		'data-modal': 'webhook',
		'data-id': 'wh_unused',
		'data-label': 'Unused webhook',
		'data-scope': 'owner',
		'data-target': 'acme',
		'data-webhook-in-use': '0',
	});
	const webhookInUseWarning = el(
		'div',
		{
			'data-ran-booster-webhook-in-use-warning': '',
			hidden: true,
		},
		[
			el('p', {
				text: 'Repositories using this secret will need Set up to send the new value.',
			}),
		]
	);
	const webhookStorageSetupNote = storageSetupNote
		? el('p', {
				class: 'description',
				'data-ran-booster-storage-setup-note': '',
				text: 'Booster will create encrypted storage for credentials and add one line to wp-config.php.',
			})
		: null;
	const webhookError = el(
		'div',
		{
			id: 'ran-booster-webhook-profile-error',
			'data-ran-booster-admin-mutation-error': '',
			tabindex: '-1',
			hidden: true,
		},
		[
			el('div', { 'data-ran-booster-ui-notice-content': '' }, [
				el('p', { 'data-ran-booster-ui-notice-primary': '' }),
			]),
		]
	);
	const webhookLabelError = el(
		'p',
		{
			id: 'ran-booster-webhook-label-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const webhookTargetError = el(
		'p',
		{
			id: 'ran-booster-webhook-target-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const webhookSecretError = el(
		'p',
		{
			id: 'ran-booster-webhook-secret-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const webhookLabelInput = el('input', {
		id: 'ran-booster-webhook-label',
		name: 'ran_booster[label]',
		required: true,
		'data-error-target': 'ran-booster-webhook-label-error',
	});
	const ownerOpt = el('option', {
		value: 'owner',
		'data-requires-target': '1',
		'data-target-label': 'Owner',
		'data-description': 'Choose an owner.',
	});
	const webhookScopeSelect = el(
		'select',
		{
			id: 'ran-booster-webhook-scope',
			name: 'ran_booster[scope]',
			class: 'ran-booster-webhook-scope',
		},
		[ownerOpt]
	);
	webhookScopeSelect.value = 'owner';
	const webhookTargetPlaceholder = el('option', {
		value: '',
		disabled: true,
	});
	const webhookTargetChoice = el('option', { value: 'acme' });
	const webhookTargetGroup = el(
		'optgroup',
		{ 'data-webhook-target-options': 'owner' },
		[webhookTargetPlaceholder, webhookTargetChoice]
	);
	const webhookTargetSelect = el(
		'select',
		{
			id: 'ran-booster-webhook-target',
			name: 'ran_booster[target]',
			'data-webhook-target': '',
			'data-error-target': 'ran-booster-webhook-target-error',
			'aria-describedby': 'ran-booster-webhook-target-help',
		},
		[webhookTargetGroup]
	);
	const webhookSecretInput = el('input', {
		id: 'ran-booster-webhook-secret',
		type: 'password',
		name: 'ran_booster[secret]',
		class: 'ran-booster-secret-input',
		'data-webhook-secret-input': '',
		'data-add-placeholder': 'Long random secret',
		'data-error-target': 'ran-booster-webhook-secret-error',
		'aria-describedby': 'ran-booster-webhook-secret-guidance',
	});
	const webhookGenerateButton = el('button', {
		type: 'button',
		'data-webhook-secret-generate': '',
	});
	const webhookCancel = el('button', {
		type: 'button',
		'data-webhook-cancel': '',
		text: 'Cancel',
	});
	const webhookSubmit = el('button', {
		type: 'submit',
		form: 'ran-booster-webhook-profile-form',
		text: 'Save webhook secret',
	});
	const webhookFooter = el(
		'div',
		{
			class: 'ran-booster-credential-modal__actions',
			'data-dialog-footer': '',
		},
		[webhookCancel, webhookSubmit]
	);
	const webhookForm = el(
		'form',
		{ id: 'ran-booster-webhook-profile-form', novalidate: '' },
		[
			webhookError,
			el('input', { type: 'hidden', name: 'ran_booster[id]', value: '' }),
			webhookLabelInput,
			webhookLabelError,
			webhookScopeSelect,
			el('div', { class: 'ran-booster-webhook-target-field' }, [
				el('span', { class: 'ran-booster-webhook-target-label' }),
				webhookTargetSelect,
				webhookTargetError,
				el('span', {
					id: 'ran-booster-webhook-target-help',
					class: 'ran-booster-webhook-target-help',
				}),
			]),
			webhookInUseWarning,
			webhookSecretInput,
			webhookGenerateButton,
			webhookSecretError,
			el('span', { id: 'ran-booster-webhook-secret-guidance' }),
			...(webhookStorageSetupNote ? [webhookStorageSetupNote] : []),
			webhookFooter,
		]
	);
	const webhookModal = el(
		'div',
		{
			id: 'ran-booster-webhook-editor',
			'data-credential-modal': 'webhook',
			'data-provider-label': 'GitHub',
			hidden: true,
		},
		[
			el('h2', {
				class: 'ran-booster-dialog__title',
				text: 'Add webhook secret',
			}),
			webhookForm,
		]
	);

	let manualOpenButton = null;
	let manualErrorRegion = null;
	let manualErrorPrimary = null;
	let manualCloseButton = null;
	let manualCancelButton = null;
	let manualForm = null;
	let manualSecretInput = null;
	if (manualServerError || withManualSetup) {
		manualOpenButton = el('button', {
			type: 'button',
			'data-ran-booster-manual-setup-open': '',
			text: 'Manual setup',
		});
		manualErrorPrimary = el('p', {
			'data-ran-booster-ui-notice-primary': '',
			text: manualServerError,
		});
		manualErrorRegion = el(
			'div',
			{
				id: 'ran-booster-manual-webhook-profile-error',
				'data-ran-booster-admin-mutation-error': '',
				...(manualServerError ? { role: 'alert' } : {}),
				tabindex: '-1',
				hidden: !manualServerError,
			},
			[manualErrorPrimary]
		);
		const manualSelect = el(
			'select',
			{
				'data-ran-booster-manual-secret-select': '',
				'data-initial-value': '__replace__',
				value: '__replace__',
			},
			[
				el('option', {
					value: '__replace__',
					'data-profile-id': 'wh_repo_1',
					'data-profile-label': 'Repo hook',
					'data-profile-target': 'acme/plugin',
					text: 'Replace "Repo hook" with a new value',
				}),
			]
		);
		manualSecretInput = el('input', {
			type: 'password',
			name: 'ran_booster[secret]',
			'data-webhook-secret-input': '',
			'data-error-target': 'ran-booster-manual-webhook-secret-error',
		});
		const manualSecretError = el(
			'p',
			{ id: 'ran-booster-manual-webhook-secret-error', hidden: true },
			[el('span')]
		);
		const manualToolRoot = el(
			'div',
			{
				'data-ran-booster-manual-secret-editor': '',
				'data-webhook-secret-tools': '',
				hidden: false,
			},
			[
				manualSecretInput,
				manualSecretError,
				el('button', {
					type: 'button',
					'data-webhook-secret-visibility': '',
					'data-show-label': 'Show secret',
					'data-hide-label': 'Hide secret',
					hidden: true,
				}),
				el('button', {
					type: 'button',
					'data-copy-value-button': '',
					disabled: true,
				}),
				el('span', { 'data-copy-value-status': '' }),
				el('div', { 'data-ran-booster-manual-secret-actions': '' }),
			]
		);
		manualForm = el(
			'form',
			{
				id: 'ran-booster-manual-webhook-secret-form',
				'data-ran-booster-manual-secret-form': '',
				'data-ran-booster-error-target':
					'#ran-booster-manual-webhook-profile-error',
			},
			[
				manualErrorRegion,
				el('input', {
					type: 'hidden',
					name: 'ran_booster[form_source]',
					value: 'manual_setup',
				}),
				el('input', {
					type: 'hidden',
					'data-ran-booster-manual-secret-id': '',
					value: 'wh_repo_1',
				}),
				el('input', {
					type: 'hidden',
					'data-ran-booster-manual-secret-label': '',
					value: 'Repo hook',
				}),
				el('input', {
					type: 'hidden',
					'data-ran-booster-manual-secret-target': '',
					value: 'acme/plugin',
				}),
				manualSelect,
				manualToolRoot,
			]
		);
		manualCancelButton = el('button', {
			type: 'button',
			'data-ran-booster-manual-secret-cancel': '',
			text: 'Cancel',
		});
		manualCloseButton = el('button', {
			type: 'button',
			'data-ran-booster-manual-setup-close': '',
			hidden: true,
			text: 'Close',
		});
		const manualFooter = el(
			'div',
			{ 'data-ran-booster-manual-setup-footer': '', hidden: true },
			[
				manualCancelButton,
				el('button', {
					type: 'submit',
					'data-ran-booster-manual-secret-save': '',
					text: 'Save webhook secret',
				}),
				manualCloseButton,
			]
		);
		const manualContent = el(
			'div',
			{ 'data-ran-booster-manual-setup-content': '' },
			[manualForm, manualFooter]
		);
		const manualSource = el(
			'div',
			{ 'data-ran-booster-manual-setup-source': '', class: 'hide-if-js' },
			[manualContent]
		);
		const manualSection = el(
			'section',
			{ class: 'ran-booster-repository-webhook-section' },
			[manualOpenButton, manualSource]
		);
		region.append(manualSection);
	}

	region.append(
		accessTrigger,
		accessEditTrigger,
		accessReplaceTrigger,
		accessEditor,
		deleteTrigger,
		deleteBlockedTrigger,
		deleteInUsePublicTrigger,
		deleteModal,
		swapTrigger,
		swapPublicOnlyTrigger,
		swapModal,
		webhookTrigger,
		webhookEditTrigger,
		webhookUnusedEditTrigger,
		webhookModal
	);
	doc.body.appendChild(region);

	const announcements = [];
	window.wp.a11y = {
		speak: (text, politeness) => {
			announcements.push({ text, politeness });
		},
	};
	const context = {
		window,
		document: doc,
		wp: window.wp,
		URL,
		URLSearchParams,
		AbortController,
		Event,
		queueMicrotask,
	};
	vm.runInNewContext(announceSource, context);
	if (withDialogRuntime) {
		vm.runInNewContext(dialogSource, context);
	}
	vm.runInNewContext(secureInputsSource, context);

	return {
		doc,
		window,
		region,
		el,
		announcements,
		renderRecord,
		accessTrigger,
		accessEditTrigger,
		accessReplaceTrigger,
		accessRequireSecretInput,
		accessStorageSetupNote,
		accessEditor,
		accessForm,
		accessFooter,
		accessCancel,
		accessSubmit,
		accessError,
		accessLabelInput,
		accessLabelError,
		accessExpiryInput,
		accessExpiryError,
		accessSelfDestruct,
		accessSecretInput,
		accessSecretError,
		deleteTrigger,
		deleteBlockedTrigger,
		deleteInUsePublicTrigger,
		deleteModal,
		deleteForm,
		deleteReplacementField,
		deleteReplacementSelect,
		deleteReplacementError,
		deletePublicTransferField,
		deletePublicTransferInput,
		deletePublicDefaultMessage,
		deleteFooter,
		deleteCancel,
		deleteConfirm,
		swapTrigger,
		swapPublicOnlyTrigger,
		swapModal,
		swapForm,
		swapReplacementSelect,
		swapReplacementError,
		swapTransferField,
		swapTransferInput,
		swapPublicOnlyNote,
		swapError,
		swapFooter,
		swapCancel,
		swapConfirm,
		webhookTrigger,
		webhookEditTrigger,
		webhookUnusedEditTrigger,
		webhookInUseWarning,
		webhookStorageSetupNote,
		webhookModal,
		webhookForm,
		webhookFooter,
		webhookCancel,
		webhookSubmit,
		webhookError,
		webhookLabelInput,
		webhookLabelError,
		webhookTargetSelect,
		webhookTargetError,
		webhookSecretInput,
		webhookSecretError,
		webhookGenerateButton,
		manualOpenButton,
		manualForm,
		manualSecretInput,
		manualErrorRegion,
		manualErrorPrimary,
		manualCloseButton,
		manualCancelButton,
	};
}

test('all three provider dialogs place [Cancel] [Action] in Dialog.Footer with JS and restore them inside <form> on close', () => {
	const h = createHarness({ withDialogRuntime: true });

	const cases = [
		{
			name: 'credential editor',
			trigger: h.accessTrigger,
			host: h.accessEditor,
			form: h.accessForm,
			footer: h.accessFooter,
			cancel: h.accessCancel,
			action: h.accessSubmit,
			expectedFormId: 'ran-booster-access-profile-form',
		},
		{
			name: 'blocked delete credential',
			trigger: h.deleteBlockedTrigger,
			host: h.deleteModal,
			form: h.deleteForm,
			footer: h.deleteFooter,
			cancel: h.deleteCancel,
			action: h.deleteConfirm,
			expectedFormId: 'ran-booster-delete-access-profile-form',
		},
		{
			name: 'webhook secret',
			trigger: h.webhookTrigger,
			host: h.webhookModal,
			form: h.webhookForm,
			footer: h.webhookFooter,
			cancel: h.webhookCancel,
			action: h.webhookSubmit,
			expectedFormId: 'ran-booster-webhook-profile-form',
		},
	];

	for (const entry of cases) {
		assert.equal(
			entry.form.contains(entry.footer),
			true,
			`${entry.name}: footer starts inside <form> before opening`
		);

		const openClick = new Event('click', { cancelable: true });
		entry.trigger.dispatchEvent(openClick);
		assert.equal(
			openClick.defaultPrevented,
			true,
			`${entry.name}: JS dialog intercepts trigger click`
		);

		assert.equal(
			h.renderRecord.contentSlot.contains(entry.form),
			true,
			`${entry.name}: <form> renders inside Dialog.Content`
		);
		assert.equal(
			h.renderRecord.footerSlot.contains(entry.footer),
			true,
			`${entry.name}: [data-dialog-footer] renders inside Dialog.Footer`
		);
		assert.equal(
			entry.form.contains(entry.footer),
			false,
			`${entry.name}: footer is moved out of <form> into Dialog.Footer while open`
		);
		assert.deepEqual(
			entry.footer.children,
			[entry.cancel, entry.action],
			`${entry.name}: footer renders [Cancel] [Action] order`
		);
		assert.equal(
			entry.action.getAttribute('form'),
			entry.expectedFormId,
			`${entry.name}: submit action stays bound to its form via form="<id>"`
		);

		entry.cancel.dispatchEvent(new Event('click', { cancelable: true }));
		assert.equal(
			entry.host.contains(entry.form),
			true,
			`${entry.name}: closing returns <form> to its host`
		);
		assert.equal(
			entry.form.contains(entry.footer),
			true,
			`${entry.name}: closing restores footer inside <form>`
		);
	}
});

test('deletable credential opens irreversible AlertDialog with Delete action, description details, and submits form on confirm', () => {
	const h = createHarness({ withDialogRuntime: true });
	const calls = [];
	let submitted = 0;
	h.deleteForm.requestSubmit = () => {
		submitted += 1;
	};
	h.window.ranBoosterOpenDialog.confirm = (
		trigger,
		title,
		description,
		onConfirm,
		onCancel,
		options
	) => {
		calls.push({
			trigger,
			title,
			description,
			onConfirm,
			onCancel,
			options,
		});
		return true;
	};

	const click = new Event('click', { cancelable: true });
	h.deleteTrigger.dispatchEvent(click);

	assert.equal(click.defaultPrevented, true);
	assert.equal(calls.length, 1);
	assert.equal(calls[0].trigger, h.deleteTrigger);
	assert.equal(calls[0].title, 'Delete repository credential?');
	assert.equal(
		calls[0].description,
		'You are about to delete “Deployment key” from this site. This removes its saved secret and cannot be undone.'
	);
	assert.equal(calls[0].options.confirmButtonText, 'Delete');
	assert.equal(calls[0].options.intent, 'irreversible');
	assert.deepEqual(Array.from(calls[0].options.details), [
		'Booster has verified that no managed package currently uses this credential.',
		'This credential is the default for public repository lookup.',
	]);
	assert.equal(submitted, 0);
	calls[0].onConfirm();
	assert.equal(submitted, 1);
	assert.equal(h.deleteTrigger.getAttribute('aria-busy'), 'true');
	assert.equal(h.deleteTrigger.getAttribute('aria-disabled'), 'true');

	// Simulate a 422 server failure (e.g., race where a package was assigned the credential)
	// retargeting #ran-booster-delete-access-profile-error while the host modal is still hidden.
	assert.equal(h.deleteModal.hidden, true);
	const initialError = h.deleteForm.querySelector(
		'#ran-booster-delete-access-profile-error'
	);
	const swappedError = h.doc.createElement('div');
	swappedError.setAttribute('id', 'ran-booster-delete-access-profile-error');
	swappedError.setAttribute('role', 'alert');
	swappedError.setAttribute('tabindex', '-1');
	const errorText = h.doc.createElement('p');
	errorText.textContent =
		'This repository credential is used by 1 managed package.';
	swappedError.appendChild(errorText);
	if (initialError) {
		initialError.replaceWith(swappedError);
	} else {
		h.deleteForm.appendChild(swappedError);
	}

	const afterRequest = new Event('htmx:afterRequest', { bubbles: true });
	afterRequest.detail = { successful: false, xhr: { status: 422 } };
	h.deleteForm.dispatchEvent(afterRequest);

	assert.equal(h.deleteTrigger.getAttribute('aria-busy'), null);
	assert.equal(h.deleteTrigger.getAttribute('aria-disabled'), null);
	assert.equal(
		h.deleteModal.contains(h.deleteForm),
		false,
		'Failed AlertDialog delete moves the form into the visible Dialog out of the hidden host'
	);
	assert.equal(
		h.renderRecord.contentSlot.contains(h.deleteForm),
		true,
		'Failed AlertDialog delete renders the form inside Dialog.Content'
	);
	assert.equal(
		h.renderRecord.footerSlot.contains(h.deleteFooter),
		true,
		'Failed AlertDialog delete renders Dialog.Footer'
	);
	assert.equal(swappedError.hidden, false);
	assert.equal(
		h.doc.activeElement,
		swappedError,
		'Failed AlertDialog delete focuses the visible error region'
	);
});

test('without Dialog runtime, all three dialogs keep Cancel and Action buttons inside <form> and delete credential retains native fallback', () => {
	const h = createHarness({ withDialogRuntime: false });

	assert.equal(h.accessForm.contains(h.accessFooter), true);
	assert.equal(h.deleteForm.contains(h.deleteFooter), true);
	assert.equal(h.webhookForm.contains(h.webhookFooter), true);

	delete h.window.confirm;
	const deleteClick = new Event('click', { cancelable: true });
	h.deleteTrigger.dispatchEvent(deleteClick);
	assert.equal(
		deleteClick.defaultPrevented,
		false,
		'Delete credential link navigates to the server-rendered no-JS confirm step when neither AlertDialog nor window.confirm is available'
	);

	const prompts = [];
	let submitted = 0;
	h.deleteForm.requestSubmit = () => {
		submitted += 1;
	};
	h.window.confirm = (message) => {
		prompts.push(message);
		return true;
	};
	const fallbackClick = new Event('click', { cancelable: true });
	h.deleteTrigger.dispatchEvent(fallbackClick);
	assert.equal(fallbackClick.defaultPrevented, true);
	assert.equal(prompts.length, 1);
	assert.equal(prompts[0].includes('Delete repository credential?'), true);
	assert.equal(prompts[0].includes('“Deployment key”'), true);
	assert.equal(submitted, 1);

	// Failed HTMX response on the native confirm fallback unhides the host and focuses the error.
	assert.equal(h.deleteModal.hidden, true);
	const existingFallbackError = h.deleteForm.querySelector(
		'#ran-booster-delete-access-profile-error'
	);
	const fallbackError = h.doc.createElement('div');
	fallbackError.setAttribute('id', 'ran-booster-delete-access-profile-error');
	fallbackError.setAttribute('role', 'alert');
	fallbackError.setAttribute('tabindex', '-1');
	fallbackError.textContent = 'Delete failed.';
	if (existingFallbackError) {
		existingFallbackError.replaceWith(fallbackError);
	} else {
		h.deleteForm.appendChild(fallbackError);
	}

	const failedFallback = new Event('htmx:afterRequest', { bubbles: true });
	failedFallback.detail = { successful: false, xhr: { status: 422 } };
	h.deleteForm.dispatchEvent(failedFallback);

	assert.equal(h.deleteModal.hidden, false);
	assert.equal(fallbackError.hidden, false);
	assert.equal(h.doc.activeElement, fallbackError);

	h.deleteCancel.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.deleteModal.hidden, true);
	assert.equal(h.doc.activeElement, h.deleteTrigger);
});

test('deletable credential surfaces errors for real htmx 2.x two-event sendError and timeout sequences and clears cancelled requests', () => {
	for (const withDialogRuntime of [true, false]) {
		for (const transportEvent of ['htmx:sendError', 'htmx:timeout']) {
			const h = createHarness({ withDialogRuntime });
			let confirmCallback = null;
			h.deleteForm.requestSubmit = () => {};
			if (withDialogRuntime) {
				h.window.ranBoosterOpenDialog.confirm = (
					_trigger,
					_title,
					_description,
					onConfirm
				) => {
					confirmCallback = onConfirm;
					return true;
				};
			} else {
				h.window.confirm = () => true;
			}

			h.deleteTrigger.dispatchEvent(
				new Event('click', { cancelable: true })
			);
			if (withDialogRuntime) {
				confirmCallback();
			}
			assert.equal(h.deleteTrigger.getAttribute('aria-busy'), 'true');
			assert.equal(h.deleteModal.hidden, true);

			// htmx 2.x fires htmx:afterRequest with status 0 and undefined successful FIRST.
			const earlyAfter = new Event('htmx:afterRequest', {
				bubbles: true,
			});
			earlyAfter.detail = { xhr: { status: 0 } };
			h.deleteForm.dispatchEvent(earlyAfter);

			// Transport failure fires right after, when enhanced-mutations populates the notice.
			const errorRegion = h.deleteForm.querySelector(
				'#ran-booster-delete-access-profile-error'
			);
			assert.ok(errorRegion);
			const transport = new Event(transportEvent, { bubbles: true });
			transport.detail = { xhr: { status: 0 } };
			h.deleteForm.dispatchEvent(transport);

			assert.equal(h.deleteTrigger.getAttribute('aria-busy'), null);
			assert.equal(h.deleteTrigger.getAttribute('aria-disabled'), null);
			assert.equal(errorRegion.hidden, false);
			assert.equal(h.doc.activeElement, errorRegion);
			if (withDialogRuntime) {
				assert.equal(
					h.renderRecord.contentSlot.contains(h.deleteForm),
					true,
					`${transportEvent}: Dialog opens to expose the error region`
				);
			} else {
				assert.equal(
					h.deleteModal.hidden,
					false,
					`${transportEvent}: native fallback unhides modal host`
				);
			}
		}
	}

	// Cancelled htmx:beforeRequest clears busy state so subsequent clicks are not stuck.
	const h = createHarness({ withDialogRuntime: true });
	let confirmCallback = null;
	h.deleteForm.requestSubmit = () => {};
	h.window.ranBoosterOpenDialog.confirm = (
		_trigger,
		_title,
		_description,
		onConfirm
	) => {
		confirmCallback = onConfirm;
		return true;
	};
	h.deleteTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	confirmCallback();
	assert.equal(h.deleteTrigger.getAttribute('aria-busy'), 'true');

	const beforeReq = new Event('htmx:beforeRequest', {
		bubbles: true,
		cancelable: true,
	});
	beforeReq.preventDefault();
	h.deleteForm.dispatchEvent(beforeReq);
	assert.equal(h.deleteTrigger.getAttribute('aria-busy'), null);
	assert.equal(h.deleteTrigger.getAttribute('aria-disabled'), null);
});

test('credential editor validates with ValidityIndicator, preserves aria-describedby, focuses first invalid field, and clears on change', () => {
	const h = createHarness({ withDialogRuntime: true });
	h.accessTrigger.dispatchEvent(new Event('click', { cancelable: true }));

	// Multiple invalid fields: Label + Secret empty.
	const multiSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(multiSubmit);
	assert.equal(multiSubmit.defaultPrevented, true);
	assert.equal(h.accessLabelInput.getAttribute('aria-invalid'), 'true');
	assert.equal(h.accessLabelError.hidden, false);
	assert.equal(h.accessSecretInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.accessSecretInput.getAttribute('aria-describedby'),
		'ran-booster-access-secret-error ran-booster-access-secret-help'
	);
	assert.equal(h.accessSecretError.hidden, false);
	assert.equal(h.doc.activeElement, h.accessLabelInput);
	assert.equal(
		h.accessError.hidden,
		false,
		'More than one invalid field shows the summary error notice'
	);
	assert.equal(
		h.accessError.querySelectorAll(
			'[data-ran-booster-field-error-summary] a'
		).length,
		2
	);

	// Typing into Label clears its field error without disturbing Secret.
	h.accessLabelInput.value = 'Deployment token';
	h.accessLabelInput.dispatchEvent(new Event('input', { bubbles: true }));
	assert.equal(h.accessLabelInput.getAttribute('aria-invalid'), null);
	assert.equal(h.accessLabelError.hidden, true);

	// Re-submitting with only Secret invalid shows only ValidityIndicator (no summary notice) and focuses Secret.
	const singleSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(singleSubmit);
	assert.equal(singleSubmit.defaultPrevented, true);
	assert.equal(h.accessError.hidden, true);
	assert.equal(h.accessSecretError.hidden, false);
	assert.equal(h.doc.activeElement, h.accessSecretInput);

	// Fixing Secret clears its error while preserving its help description ID.
	h.accessSecretInput.value = 'ghp_exampletokenvalue';
	h.accessSecretInput.dispatchEvent(new Event('input', { bubbles: true }));
	assert.equal(h.accessSecretInput.getAttribute('aria-invalid'), null);
	assert.equal(
		h.accessSecretInput.getAttribute('aria-describedby'),
		'ran-booster-access-secret-help'
	);
	assert.equal(h.accessSecretError.hidden, true);

	// Valid submission proceeds cleanly.
	const validSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(validSubmit);
	assert.equal(validSubmit.defaultPrevented, false);
});

test('webhook secret dialog validates with ValidityIndicator, preserves guidance aria-describedby, and clears on Generate or input', () => {
	const h = createHarness({ withDialogRuntime: true });
	h.webhookTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(
		h.webhookForm.querySelector('.ran-booster-webhook-target-label')
			?.textContent,
		'Owner (required)'
	);

	// Label filled, target filled, secret too short -> single ValidityIndicator under Secret.
	h.webhookLabelInput.value = 'Org secret';
	h.webhookTargetSelect.value = 'acme';
	h.webhookSecretInput.value = 'short';

	const shortSubmit = new Event('submit', { cancelable: true });
	h.webhookForm.dispatchEvent(shortSubmit);
	assert.equal(shortSubmit.defaultPrevented, true);
	assert.equal(h.webhookError.hidden, true);
	assert.equal(h.webhookSecretInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.webhookSecretInput.getAttribute('aria-describedby'),
		'ran-booster-webhook-secret-error ran-booster-webhook-secret-guidance'
	);
	assert.equal(h.webhookSecretError.hidden, false);
	assert.equal(h.doc.activeElement, h.webhookSecretInput);

	// Clicking Generate secret clears the secret field error while preserving guidance aria-describedby.
	h.webhookGenerateButton.dispatchEvent(new Event('click'));
	assert.equal(h.webhookSecretInput.getAttribute('aria-invalid'), null);
	assert.equal(
		h.webhookSecretInput.getAttribute('aria-describedby'),
		'ran-booster-webhook-secret-guidance'
	);
	assert.equal(h.webhookSecretError.hidden, true);

	// Valid 32+ char secret submits cleanly.
	h.webhookSecretInput.value = 'a'.repeat(48);
	const validSubmit = new Event('submit', { cancelable: true });
	h.webhookForm.dispatchEvent(validSubmit);
	assert.equal(validSubmit.defaultPrevented, false);
});

test('in-use credential delete opens Dialog with replacement select, Cancel focus, and ValidityIndicator validation', () => {
	const h = createHarness({
		withDialogRuntime: true,
		replacementOptions: [
			{ id: 'cred_2', label: 'In-use key' },
			{ id: 'cred_3', label: 'Backup key' },
		],
	});
	let alertCalls = 0;
	h.window.ranBoosterOpenDialog.confirm = () => {
		alertCalls += 1;
		return true;
	};

	const click = new Event('click', { cancelable: true });
	h.deleteBlockedTrigger.dispatchEvent(click);

	assert.equal(click.defaultPrevented, true);
	assert.equal(
		alertCalls,
		0,
		'In-use delete with replacement must open Dialog, not AlertDialog'
	);
	assert.equal(h.renderRecord.contentSlot.contains(h.deleteForm), true);
	assert.equal(h.renderRecord.footerSlot.contains(h.deleteFooter), true);
	assert.equal(
		h.renderRecord.lastTree.children[0].props.initialFocus(),
		h.deleteCancel
	);
	assert.equal(h.deleteReplacementField.hidden, false);
	assert.equal(h.deleteReplacementSelect.disabled, false);
	assert.equal(h.deleteConfirm.disabled, false);

	// Submitting without choosing a replacement shows ValidityIndicator and focuses select.
	const missingSubmit = new Event('submit', { cancelable: true });
	h.deleteForm.dispatchEvent(missingSubmit);
	assert.equal(missingSubmit.defaultPrevented, true);
	assert.equal(
		h.deleteReplacementSelect.getAttribute('aria-invalid'),
		'true'
	);
	assert.equal(
		h.deleteReplacementSelect.getAttribute('aria-describedby'),
		'ran-booster-delete-access-replacement-error ran-booster-delete-access-replacement-help'
	);
	assert.equal(h.deleteReplacementError.hidden, false);
	assert.equal(h.doc.activeElement, h.deleteReplacementSelect);

	// Choosing the replacement clears the field error and allows submission.
	h.deleteReplacementSelect.value = 'cred_3';
	h.deleteReplacementSelect.dispatchEvent(
		new Event('change', { bubbles: true })
	);
	assert.equal(h.deleteReplacementSelect.getAttribute('aria-invalid'), null);
	assert.equal(h.deleteReplacementError.hidden, true);
	assert.equal(
		h.deleteReplacementSelect.getAttribute('aria-describedby'),
		'ran-booster-delete-access-replacement-help'
	);

	const validSubmit = new Event('submit', { cancelable: true });
	h.deleteForm.dispatchEvent(validSubmit);
	assert.equal(validSubmit.defaultPrevented, false);

	// A 422 server failure on the open in-use Dialog keeps the Dialog open and focuses its visible error region.
	const existingError = h.deleteForm.querySelector(
		'#ran-booster-delete-access-profile-error'
	);
	const serverError = h.doc.createElement('div');
	serverError.setAttribute('id', 'ran-booster-delete-access-profile-error');
	serverError.setAttribute('role', 'alert');
	serverError.setAttribute('tabindex', '-1');
	serverError.textContent =
		'The chosen replacement credential is no longer available. Choose another replacement.';
	existingError.replaceWith(serverError);

	const failedInUse = new Event('htmx:afterRequest', { bubbles: true });
	failedInUse.detail = { successful: false, xhr: { status: 422 } };
	h.deleteForm.dispatchEvent(failedInUse);

	assert.equal(
		h.renderRecord.contentSlot.contains(h.deleteForm),
		true,
		'422 failure keeps the in-use delete form mounted inside Dialog.Content'
	);
	assert.equal(serverError.hidden, false);
	assert.equal(
		h.doc.activeElement,
		serverError,
		'422 failure inside the open in-use Dialog focuses the error region'
	);
});

test('sole saved in-use credential allows selecting Default / public repository replacement', () => {
	const h = createHarness({
		withDialogRuntime: true,
		replacementOptions: [],
	});

	const click = new Event('click', { cancelable: true });
	h.deleteBlockedTrigger.dispatchEvent(click);
	assert.equal(click.defaultPrevented, true);
	assert.equal(h.deleteReplacementField.hidden, false);
	assert.equal(h.deleteReplacementSelect.disabled, false);
	assert.equal(h.deleteConfirm.disabled, false);

	const missingSubmit = new Event('submit', { cancelable: true });
	h.deleteForm.dispatchEvent(missingSubmit);
	assert.equal(missingSubmit.defaultPrevented, true);
	assert.equal(h.deleteReplacementError.hidden, false);

	h.deleteReplacementSelect.value = ':default';
	h.deleteReplacementSelect.dispatchEvent(
		new Event('change', { bubbles: true })
	);
	assert.equal(h.deleteReplacementError.hidden, true);
	assert.equal(h.deleteReplacementSelect.getAttribute('aria-invalid'), null);

	const validSubmit = new Event('submit', { cancelable: true });
	h.deleteForm.dispatchEvent(validSubmit);
	assert.equal(validSubmit.defaultPrevented, false);
});

test('storage setup note shows on Add and hides on Edit for credential and webhook dialogs', () => {
	const h = createHarness({
		withDialogRuntime: true,
		storageSetupNote: true,
	});

	h.accessTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.accessStorageSetupNote.hidden, false);
	h.accessCancel.dispatchEvent(new Event('click', { cancelable: true }));

	h.accessEditTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.accessStorageSetupNote.hidden, true);
	h.accessCancel.dispatchEvent(new Event('click', { cancelable: true }));

	h.webhookTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.webhookStorageSetupNote.hidden, false);
	h.webhookCancel.dispatchEvent(new Event('click', { cancelable: true }));

	h.webhookEditTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	assert.equal(h.webhookStorageSetupNote.hidden, true);
});

test('Replace credential with require_secret=1 requires a non-blank secret before saving', () => {
	const h = createHarness({ withDialogRuntime: true });
	const requireSecretInput = h.doc.createElement('input');
	requireSecretInput.setAttribute('type', 'hidden');
	requireSecretInput.setAttribute('name', 'ran_booster[require_secret]');
	requireSecretInput.value = '1';
	h.accessForm.appendChild(requireSecretInput);

	const idInput = h.accessForm.querySelector('input[name="ran_booster[id]"]');
	idInput.value = 'cred_1';
	h.accessLabelInput.value = 'Existing key';
	h.accessSecretInput.setAttribute('data-saved', 'true');
	h.accessSecretInput.required = true;
	h.accessSecretInput.value = '   ';

	const blankSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(blankSubmit);
	assert.equal(blankSubmit.defaultPrevented, true);
	assert.equal(h.accessSecretInput.getAttribute('aria-invalid'), 'true');
	assert.equal(h.accessSecretError.hidden, false);
	assert.equal(
		h.accessSecretError.textContent,
		'Enter a new credential secret to replace the saved one.'
	);
	assert.equal(h.doc.activeElement, h.accessSecretInput);

	// Providing a new secret clears the error and allows submission.
	h.accessSecretInput.value = 'ghp_replacement_token';
	h.accessSecretInput.dispatchEvent(new Event('input', { bubbles: true }));
	assert.equal(h.accessSecretInput.getAttribute('aria-invalid'), null);
	assert.equal(h.accessSecretError.hidden, true);

	const validSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(validSubmit);
	assert.equal(validSubmit.defaultPrevented, false);

	// Clearing require_secret restores ordinary edit behavior where a blank secret keeps the saved one.
	requireSecretInput.value = '';
	h.accessSecretInput.required = false;
	h.accessSecretInput.value = '';
	const ordinaryEditSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(ordinaryEditSubmit);
	assert.equal(ordinaryEditSubmit.defaultPrevented, false);
});

test('webhook edit dialog shows pre-save Set up warning for in-use secrets, hides for unused/add, and allows blank secret on edit', () => {
	const h = createHarness({ withDialogRuntime: true });

	// Editing an in-use secret opens the shared Dialog, shows the pre-save warning, and allows keeping the saved secret blank.
	h.webhookEditTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	assert.equal(h.renderRecord.contentSlot.contains(h.webhookForm), true);
	assert.equal(h.webhookInUseWarning.hidden, false);
	assert.equal(h.webhookSecretInput.required, false);
	assert.equal(h.webhookLabelInput.value, 'Existing webhook');

	const blankEditSubmit = new Event('submit', { cancelable: true });
	h.webhookForm.dispatchEvent(blankEditSubmit);
	assert.equal(blankEditSubmit.defaultPrevented, false);

	// Closing resets the warning to hidden.
	h.webhookCancel.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.webhookInUseWarning.hidden, true);

	// Editing an unused secret keeps the pre-save warning hidden.
	h.webhookUnusedEditTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	assert.equal(h.webhookInUseWarning.hidden, true);
	h.webhookCancel.dispatchEvent(new Event('click', { cancelable: true }));

	// Adding a new secret keeps the pre-save warning hidden.
	h.webhookTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.webhookInUseWarning.hidden, true);
});

test('manual setup dialog source preserves server-rendered alert through hydration and first open, then clears on close', () => {
	const alertText = 'Choose a managed repository for this webhook secret.';
	const h = createHarness({
		withDialogRuntime: true,
		manualServerError: alertText,
	});

	// Hydration keeps the server-rendered alert intact inside the dialog source.
	assert.equal(h.manualErrorRegion.hidden, false);
	assert.equal(h.manualErrorPrimary.textContent, alertText);

	// First open preserves the server-rendered alert inside the Manual setup dialog.
	h.manualOpenButton.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.manualErrorRegion.hidden, false);
	assert.equal(h.manualErrorPrimary.textContent, alertText);

	// Closing clears the alert, and a subsequent reopen starts clean.
	const activeRoot = h.renderRecord.mountedRoots.at(-1);
	activeRoot.lastRootProps.onOpenChange(false);
	assert.equal(h.manualErrorRegion.hidden, true);
	assert.equal(h.manualErrorPrimary.textContent, '');

	h.manualOpenButton.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.manualErrorRegion.hidden, true);
});

test('inline Replace token trigger focuses secret, clears old expiry, prompts before discarding draft on mode switch, and resets cleanly back to Edit', () => {
	const h = createHarness({ withDialogRuntime: true });

	const replaceClick = new Event('click', { cancelable: true });
	h.accessReplaceTrigger.dispatchEvent(replaceClick);
	assert.equal(replaceClick.defaultPrevented, true);
	assert.equal(h.accessRequireSecretInput.value, '1');
	assert.equal(h.accessSecretInput.required, true);
	assert.equal(
		h.accessExpiryInput.value,
		'',
		'Replace token must start with blank expiry rather than carrying old expired date forward'
	);
	assert.equal(h.accessExpiryInput.max, '');
	assert.equal(h.accessSelfDestruct.checked, false);
	assert.equal(
		h.renderRecord.lastTree.children[0].props.initialFocus(),
		h.accessSecretInput
	);
	assert.equal(
		h.accessEditor.querySelector('.ran-booster-dialog__title')?.textContent,
		'Replace GitHub repository credential'
	);

	// Blank submit fails on the required secret field.
	const blankSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(blankSubmit);
	assert.equal(blankSubmit.defaultPrevented, true);
	assert.equal(h.accessSecretError.hidden, false);
	assert.equal(h.doc.activeElement, h.accessSecretInput);

	// Typing a new expiry and then typing a secret does not wipe the newly entered expiry.
	h.accessExpiryInput.value = '2028-09-01';
	h.accessExpiryInput.dispatchEvent(new Event('change', { bubbles: true }));
	h.accessSecretInput.value = 'ghp_rotated_secret_value';
	h.accessSecretInput.dispatchEvent(new Event('input', { bubbles: true }));
	assert.equal(h.accessExpiryInput.value, '2028-09-01');

	// Switching from Replace token to Edit on the same credential while dirty prompts before discarding draft.
	const confirmCalls = [];
	let onConfirmDiscard = null;
	let onCancelDiscard = null;
	h.window.ranBoosterOpenDialog.confirm = (
		_trigger,
		title,
		_description,
		onConfirm,
		onCancel
	) => {
		confirmCalls.push(title);
		onConfirmDiscard = onConfirm;
		onCancelDiscard = onCancel;
		return true;
	};
	h.accessCancel.dispatchEvent(new Event('click', { cancelable: true }));

	const dirtySwitchToEdit = new Event('click', { cancelable: true });
	h.accessEditTrigger.dispatchEvent(dirtySwitchToEdit);
	assert.equal(dirtySwitchToEdit.defaultPrevented, true);
	assert.equal(confirmCalls.length, 1);
	assert.equal(
		h.accessRequireSecretInput.value,
		'1',
		'Canceling mode switch preserves unsaved Replace token draft'
	);
	assert.equal(h.accessExpiryInput.value, '2028-09-01');
	onCancelDiscard();
	assert.equal(h.accessRequireSecretInput.value, '1');

	// Confirming discard switches the same credential cleanly into ordinary Edit mode.
	const confirmedSwitchToEdit = new Event('click', { cancelable: true });
	h.accessEditTrigger.dispatchEvent(confirmedSwitchToEdit);
	assert.equal(confirmCalls.length, 2);
	onConfirmDiscard();
	assert.equal(h.accessRequireSecretInput.value, '');
	assert.equal(h.accessSecretInput.required, false);
	assert.equal(h.accessSecretError.hidden, true);
	assert.equal(h.accessExpiryInput.value, '2099-05-01');
	assert.equal(h.accessSelfDestruct.checked, true);
	assert.equal(
		h.renderRecord.lastTree.children[0].props.initialFocus(),
		h.accessLabelInput
	);
	assert.equal(
		h.accessEditor.querySelector('.ran-booster-dialog__title')?.textContent,
		'Edit GitHub repository credential'
	);
});

test('in-use delete dialog toggles default public-lookup transfer checkbox when choosing a saved replacement', () => {
	const h = createHarness({
		withDialogRuntime: true,
		replacementOptions: [
			{ id: 'cred_2', label: 'In-use default key' },
			{ id: 'cred_3', label: 'New key' },
		],
	});

	h.deleteInUsePublicTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	assert.equal(h.deletePublicTransferField.hidden, true);
	assert.equal(h.deletePublicTransferInput.disabled, true);
	assert.equal(h.deletePublicDefaultMessage.hidden, false);

	// Selecting another saved credential enables & checks transfer and hides the Anonymous fallback warning.
	h.deleteReplacementSelect.value = 'cred_3';
	h.deleteReplacementSelect.dispatchEvent(
		new Event('change', { bubbles: true })
	);
	assert.equal(h.deletePublicTransferField.hidden, false);
	assert.equal(h.deletePublicTransferInput.disabled, false);
	assert.equal(h.deletePublicTransferInput.checked, true);
	assert.equal(h.deletePublicDefaultMessage.hidden, true);

	// Unchecking restores the Anonymous fallback warning.
	h.deletePublicTransferInput.checked = false;
	h.deletePublicTransferInput.dispatchEvent(
		new Event('change', { bubbles: true })
	);
	assert.equal(h.deletePublicDefaultMessage.hidden, false);

	// Switching to :default disables & hides transfer and keeps Anonymous warning visible.
	h.deleteReplacementSelect.value = ':default';
	h.deleteReplacementSelect.dispatchEvent(
		new Event('change', { bubbles: true })
	);
	assert.equal(h.deletePublicTransferField.hidden, true);
	assert.equal(h.deletePublicTransferInput.disabled, true);
	assert.equal(h.deletePublicDefaultMessage.hidden, false);
});

test('Swap consumers dialog mounts in Dialog.Footer, validates target, announces via ranBoosterAnnounce without role=alert, and survives HTMX re-init', () => {
	const h = createHarness({
		withDialogRuntime: true,
		replacementOptions: [
			{ id: 'cred_2', label: 'Expired key' },
			{ id: 'cred_3', label: 'Replacement key' },
		],
	});

	assert.equal(
		h.swapError.getAttribute('role'),
		null,
		'Hidden swap error region must not carry role="alert" so ranBoosterAnnounce does not skip it'
	);
	assert.equal(
		Array.from(h.swapReplacementSelect.options).some(
			(opt) => opt.value === ':default'
		),
		false,
		'Standalone Swap must never offer :default'
	);

	const click = new Event('click', { cancelable: true });
	h.swapTrigger.dispatchEvent(click);
	assert.equal(click.defaultPrevented, true);
	assert.equal(h.renderRecord.contentSlot.contains(h.swapForm), true);
	assert.equal(h.renderRecord.footerSlot.contains(h.swapFooter), true);
	assert.equal(
		h.renderRecord.lastTree.children[0].props.initialFocus(),
		h.swapReplacementSelect
	);
	assert.equal(h.swapReplacementSelect.options[1].disabled, true);
	assert.equal(h.swapReplacementSelect.options[2].disabled, false);
	assert.equal(h.swapTransferField.hidden, true);

	// Submitting without choosing a target shows ValidityIndicator, focuses select, and speaks via ranBoosterAnnounce.
	h.announcements.length = 0;
	const missingSubmit = new Event('submit', { cancelable: true });
	h.swapForm.dispatchEvent(missingSubmit);
	assert.equal(missingSubmit.defaultPrevented, true);
	assert.equal(h.swapReplacementError.hidden, false);
	assert.equal(h.doc.activeElement, h.swapReplacementSelect);
	assert.deepEqual(h.announcements, [
		{
			text: 'Choose a replacement credential before swapping.',
			politeness: 'assertive',
		},
	]);

	// Selecting another saved credential enables & checks default public-lookup transfer and clears validation error.
	h.swapReplacementSelect.value = 'cred_3';
	h.swapReplacementSelect.dispatchEvent(
		new Event('change', { bubbles: true })
	);
	assert.equal(h.swapReplacementError.hidden, true);
	assert.equal(h.swapTransferField.hidden, false);
	assert.equal(h.swapTransferInput.disabled, false);
	assert.equal(h.swapTransferInput.checked, true);

	const validSubmit = new Event('submit', { cancelable: true });
	h.swapForm.dispatchEvent(validSubmit);
	assert.equal(validSubmit.defaultPrevented, false);

	// HTMX 422 keeps the Swap dialog open, reveals & focuses #ran-booster-swap-access-profile-error, and announces assertively.
	h.announcements.length = 0;
	h.swapError.querySelector(
		'[data-ran-booster-ui-notice-primary]'
	).textContent = 'The chosen replacement credential is no longer available.';
	const failedSwap = new Event('htmx:afterRequest', { bubbles: true });
	failedSwap.detail = { successful: false, xhr: { status: 422 } };
	h.swapForm.dispatchEvent(failedSwap);
	assert.equal(h.swapError.hidden, false);
	assert.equal(h.doc.activeElement, h.swapError);
	assert.deepEqual(h.announcements, [
		{
			text: 'The chosen replacement credential is no longer available.',
			politeness: 'assertive',
		},
	]);

	h.swapCancel.dispatchEvent(new Event('click', { cancelable: true }));

	// Public-lookup-only swap keeps transfer input enabled+checked and shows public-only note.
	h.swapPublicOnlyTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	assert.equal(h.swapPublicOnlyNote.hidden, false);
	assert.equal(h.swapTransferField.hidden, true);
	assert.equal(h.swapTransferInput.disabled, false);
	assert.equal(h.swapTransferInput.checked, true);
	h.swapCancel.dispatchEvent(new Event('click', { cancelable: true }));

	// HTMX re-init with a newly swapped trigger shares the WeakMap dialog ref with the original Cancel & error handlers.
	const swappedButton = h.el('a', {
		href: 'https://example.test/confirm-swap-after-htmx',
		class: 'ran-booster-open-swap-credential-modal',
		'data-id': 'cred_2',
		'data-label': 'Swapped row key',
		'data-usage-total': '1',
		'data-usage-listed': '0',
		'data-public-lookup-default': '0',
	});
	h.region.appendChild(swappedButton);
	const readyEvent = new Event('ran-booster:provider-tasks-ready');
	readyEvent.detail = { root: h.region };
	h.doc.dispatchEvent(readyEvent);

	const postSwapClick = new Event('click', { cancelable: true });
	swappedButton.dispatchEvent(postSwapClick);
	assert.equal(postSwapClick.defaultPrevented, true);
	assert.equal(h.renderRecord.contentSlot.contains(h.swapForm), true);

	h.swapError.hidden = true;
	h.swapError.querySelector(
		'[data-ran-booster-ui-notice-primary]'
	).textContent = 'Swap failed after HTMX re-init.';
	const postSwapFailure = new Event('htmx:afterRequest', { bubbles: true });
	postSwapFailure.detail = { successful: false, xhr: { status: 422 } };
	h.swapForm.dispatchEvent(postSwapFailure);
	assert.equal(h.swapError.hidden, false);
	assert.equal(h.doc.activeElement, h.swapError);

	h.swapCancel.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(
		h.swapModal.contains(h.swapForm),
		true,
		'Cancel bound before HTMX swap must still close dialogs opened by triggers bound after HTMX swap'
	);
});

test('submitting Manual setup, closing it while pending, and opening Edit secret keeps distinct error IDs and never routes errors or focus into Edit secret', () => {
	const h = createHarness({
		withDialogRuntime: true,
		withManualSetup: true,
	});

	// Both webhook error slots start hidden without role="alert" so ranBoosterAnnounce speaks assertively.
	assert.equal(h.webhookError.id, 'ran-booster-webhook-profile-error');
	assert.equal(h.webhookError.getAttribute('role'), null);
	assert.equal(
		h.manualErrorRegion.id,
		'ran-booster-manual-webhook-profile-error'
	);
	assert.equal(h.manualErrorRegion.getAttribute('role'), null);

	// 1. Open Manual setup and submit a valid secret replacement (HTMX request is now in flight).
	h.manualOpenButton.dispatchEvent(new Event('click', { cancelable: true }));
	h.manualSecretInput.value = 's'.repeat(48);
	const manualSubmit = new Event('submit', { cancelable: true });
	h.manualForm.dispatchEvent(manualSubmit);
	assert.equal(manualSubmit.defaultPrevented, false);
	assert.equal(
		h.manualErrorRegion.id,
		'ran-booster-manual-webhook-profile-error',
		'Submitting Manual setup must never claim #ran-booster-webhook-profile-error'
	);
	assert.equal(h.webhookError.id, 'ran-booster-webhook-profile-error');

	// 2. Close Manual setup while its HTMX request is pending, then open Edit secret.
	const manualRoot = h.renderRecord.mountedRoots.at(-1);
	manualRoot.lastRootProps.onOpenChange(false);

	h.webhookEditTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	h.webhookLabelInput.focus();
	assert.equal(h.doc.activeElement, h.webhookLabelInput);
	assert.equal(
		h.manualErrorRegion.id,
		'ran-booster-manual-webhook-profile-error',
		'Opening Edit secret must never mutate Manual setup error ID'
	);
	assert.equal(
		h.webhookError.id,
		'ran-booster-webhook-profile-error',
		'Edit secret keeps its own stable error ID'
	);

	// 3. Manual setup's pending 422 response arrives via HX-Retarget: #ran-booster-manual-webhook-profile-error (outerHTML).
	const swappedManualPrimary = h.el('p', {
		'data-ran-booster-ui-notice-primary': '',
		text: 'Manual setup refusal.',
	});
	const swappedManualError = h.el(
		'div',
		{
			id: 'ran-booster-manual-webhook-profile-error',
			'data-ran-booster-admin-mutation-error': '',
			tabindex: '-1',
			hidden: false,
		},
		[swappedManualPrimary]
	);
	const targetById = h.doc.getElementById(
		'ran-booster-manual-webhook-profile-error'
	);
	assert.equal(targetById, h.manualErrorRegion);
	targetById.replaceWith(swappedManualError);

	// Edit secret's own error region stays hidden & empty, and focus remains in Edit secret.
	assert.equal(h.webhookError.hidden, true);
	assert.equal(
		h.webhookError.querySelector('[data-ran-booster-ui-notice-primary]')
			.textContent,
		''
	);
	assert.equal(h.doc.activeElement, h.webhookLabelInput);

	// Edit secret client-side validation announces via ranBoosterAnnounce without role="alert".
	h.announcements.length = 0;
	h.webhookLabelInput.value = '';
	const invalidEditSubmit = new Event('submit', { cancelable: true });
	h.webhookForm.dispatchEvent(invalidEditSubmit);
	assert.equal(invalidEditSubmit.defaultPrevented, true);
	assert.deepEqual(h.announcements, [
		{
			text: 'Enter a label for this credential.',
			politeness: 'assertive',
		},
	]);

	// 4. Reopening and closing Manual setup looks up and clears the swapped notice element cleanly.
	h.webhookCancel.dispatchEvent(new Event('click', { cancelable: true }));
	h.manualOpenButton.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(swappedManualError.hidden, true);
	assert.equal(swappedManualPrimary.textContent, '');
});

test('Webhook Secret and Delete Credential modals keep Cancel and HTMX error handlers wired across HTMX tab swaps', () => {
	const h = createHarness({
		withDialogRuntime: true,
		replacementOptions: [
			{ id: 'cred_2', label: 'In-use key' },
			{ id: 'cred_3', label: 'Backup key' },
		],
	});

	// Simulate an HTMX Provider task tab swap inserting brand-new triggers while modals stay mounted.
	const swappedPanel = h.el('section', {
		id: 'ran-booster-provider-task-panel',
	});
	const swappedWebhookTrigger = h.el('a', {
		class: 'ran-booster-open-credential-modal',
		'data-modal': 'webhook',
		href: '#ran-booster-webhook-editor',
	});
	const swappedDeleteTrigger = h.el('a', {
		class: 'ran-booster-open-delete-credential-modal',
		'data-id': 'cred_2',
		'data-label': 'In-use key',
		'data-usage-total': '1',
		'data-usage-listed': '1',
		href: '#ran-booster-delete-access-modal',
	});
	swappedPanel.appendChild(swappedWebhookTrigger);
	swappedPanel.appendChild(swappedDeleteTrigger);
	h.doc.body.appendChild(swappedPanel);

	h.doc.dispatchEvent(
		new CustomEvent('ran-booster:provider-tasks-ready', {
			detail: { root: swappedPanel },
		})
	);

	// 1. Opening Webhook Secret modal from the swapped trigger and clicking persistent Cancel closes the dialog.
	swappedWebhookTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	assert.equal(
		h.renderRecord.contentSlot.contains(h.webhookForm),
		true,
		'Swapped webhook trigger must open the shared dialog'
	);
	h.webhookCancel.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(
		h.webhookModal.contains(h.webhookForm),
		true,
		'Persistent Cancel button must close the dialog opened by a swapped trigger'
	);

	// 2. Opening Delete Credential modal from a swapped trigger keeps Cancel and HTMX error announcements working.
	swappedDeleteTrigger.dispatchEvent(
		new Event('click', { cancelable: true })
	);
	assert.equal(
		h.renderRecord.contentSlot.contains(h.deleteForm),
		true,
		'Swapped delete trigger must open the shared dialog'
	);
	h.announcements.length = 0;
	const deleteError = h.deleteForm.querySelector(
		'#ran-booster-delete-access-profile-error'
	);
	deleteError.querySelector(
		'[data-ran-booster-ui-notice-primary]'
	).textContent = 'Delete request failed.';
	deleteError.hidden = true;
	h.deleteForm.dispatchEvent(
		new CustomEvent('htmx:afterRequest', {
			detail: { successful: false, xhr: { status: 422 } },
		})
	);
	assert.equal(deleteError.hidden, false);
	assert.deepEqual(h.announcements, [
		{
			text: 'Delete request failed.',
			politeness: 'assertive',
		},
	]);

	h.deleteCancel.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(
		h.deleteModal.contains(h.deleteForm),
		true,
		'Persistent Delete Cancel button must close the dialog opened by a swapped trigger'
	);
});

test('access and delete modal error summaries drop role="alert" on clear so validation announces assertively', () => {
	const h = createHarness({ withDialogRuntime: true });

	// Simulate server-rendered visible alert on access error summary.
	h.accessError.setAttribute('role', 'alert');
	h.accessError.hidden = false;

	// Opening Add credential clears the error summary and strips role="alert".
	h.accessTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(h.accessError.hidden, true);
	assert.equal(h.accessError.getAttribute('role'), null);

	// Submitting invalid empty credential form announces assertively through ranBoosterAnnounce.
	h.announcements.length = 0;
	h.accessLabelInput.value = '';
	h.accessSecretInput.value = '';
	const submit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(submit);
	assert.equal(submit.defaultPrevented, true);
	assert.equal(h.accessError.hidden, false);
	assert.equal(h.accessError.getAttribute('role'), null);
	assert.deepEqual(h.announcements, [
		{
			text: 'Review the highlighted fields before saving.',
			politeness: 'assertive',
		},
	]);
});

test('access modal validates url fields and requires re-entering secret when editing a host-determining field', () => {
	const h = createHarness({ withDialogRuntime: true });
	const el = (tag, attrs = {}, children = []) => {
		const node = h.doc.createElement(tag);
		for (const [key, value] of Object.entries(attrs)) {
			if (key === 'text') {
				node.textContent = value;
			} else if (key === 'hidden') {
				node.hidden = Boolean(value);
			} else if (key === 'required') {
				node.required = Boolean(value);
			} else if (key === 'disabled') {
				node.disabled = Boolean(value);
			} else if (key === 'value') {
				node.value = value;
			} else {
				node.setAttribute(key, value);
			}
		}
		children.forEach((child) => node.appendChild(child));
		return node;
	};

	const urlError = el(
		'p',
		{
			id: 'ran-booster-access-config-instance_url-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const urlInput = el('input', {
		id: 'ran-booster-access-config-instance_url',
		type: 'url',
		name: 'ran_booster[configuration][instance_url]',
		required: true,
		'data-error-target': 'ran-booster-access-config-instance_url-error',
	});
	const urlField = el(
		'div',
		{
			class: 'ran-booster-credential-modal__field ran-booster-credential-config-field',
			'data-kinds': 'token',
			'data-required': '1',
			'data-host-determining-kinds': 'token',
		},
		[urlInput, urlError]
	);
	const noteError = el(
		'p',
		{
			id: 'ran-booster-access-config-owner-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const noteInput = el('input', {
		id: 'ran-booster-access-config-owner',
		type: 'text',
		name: 'ran_booster[configuration][owner]',
		'data-error-target': 'ran-booster-access-config-owner-error',
	});
	const noteField = el(
		'div',
		{
			class: 'ran-booster-credential-modal__field ran-booster-credential-config-field',
			'data-kinds': 'token',
			'data-required': '0',
		},
		[noteInput, noteError]
	);
	h.accessForm.append(urlField, noteField);
	h.accessEditTrigger.setAttribute(
		'data-configuration',
		JSON.stringify({
			instance_url: 'https://git.one.example',
			owner: 'acme',
		})
	);

	// 1. Open edit modal and submit with an invalid URL: blocked on the URL input.
	h.accessEditTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(urlInput.value, 'https://git.one.example');
	assert.equal(urlInput.dataset.originalValue, 'https://git.one.example');

	h.announcements.length = 0;
	urlInput.value = 'not-a-valid-url';
	h.accessSecretInput.value = 'new-secret';
	const invalidUrlSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(invalidUrlSubmit);
	assert.equal(invalidUrlSubmit.defaultPrevented, true);
	assert.equal(urlInput.getAttribute('aria-invalid'), 'true');
	assert.equal(urlError.textContent, 'Enter a valid URL.');

	// 2. Edit a non-host-determining field with blank secret: allowed.
	urlInput.value = 'https://git.one.example';
	noteInput.value = 'beta';
	h.accessSecretInput.value = '';
	const nonHostSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(nonHostSubmit);
	assert.equal(nonHostSubmit.defaultPrevented, false);

	// 3. Edit the host-determining URL with blank secret: refused on the secret input and announced assertively.
	h.announcements.length = 0;
	urlInput.value = 'https://git.two.example';
	h.accessSecretInput.value = '';
	const hostChangeSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(hostChangeSubmit);
	assert.equal(hostChangeSubmit.defaultPrevented, true);
	assert.equal(h.accessSecretInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.doc.getElementById('ran-booster-access-secret-error').textContent,
		'Enter the credential secret again when changing a host setting.'
	);
	assert.equal(h.doc.activeElement, h.accessSecretInput);
	assert.deepEqual(h.announcements, [
		{
			text: 'Enter the credential secret again when changing a host setting.',
			politeness: 'assertive',
		},
	]);

	// 4. Re-entering a secret allows the host-determining URL edit to submit.
	h.accessSecretInput.value = 'fresh-secret-canary';
	const hostWithSecretSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(hostWithSecretSubmit);
	assert.equal(hostWithSecretSubmit.defaultPrevented, false);

	// 5. Credential-bearing URLs are rejected client-side; percent-encoded paths are accepted.
	for (const badCredUrl of [
		'https://user:pass@git.example.test/api',
		'https://token@git.example.test',
		'https://:@git.example.test',
	]) {
		urlInput.value = badCredUrl;
		h.accessSecretInput.value = 'fresh-secret-canary';
		const credUrlSubmit = new Event('submit', { cancelable: true });
		h.accessForm.dispatchEvent(credUrlSubmit);
		assert.equal(
			credUrlSubmit.defaultPrevented,
			true,
			`Expected credential-bearing URL to be rejected: ${badCredUrl}`
		);
		assert.equal(urlInput.getAttribute('aria-invalid'), 'true');
		assert.equal(urlError.textContent, 'Enter a valid URL.');
	}

	urlInput.value = 'https://git.example.test/api/my%20org/v4';
	h.accessSecretInput.value = 'fresh-secret-canary';
	const encodedPathSubmit = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(encodedPathSubmit);
	assert.equal(encodedPathSubmit.defaultPrevented, false);
});

test('multi-kind shared field keys update type, required, label, and help on kind switch and require secret across host-determining kinds', () => {
	const h = createHarness();
	const el = (tag, attrs = {}, children = []) => {
		const node = h.doc.createElement(tag);
		for (const [key, value] of Object.entries(attrs)) {
			if (key === 'hidden') {
				node.hidden = value;
			} else if (key === 'required') {
				node.required = value;
			} else if (key === 'textContent') {
				node.textContent = value;
			} else {
				node.setAttribute(key, value);
			}
		}
		children.forEach((child) => node.appendChild(child));
		return node;
	};

	const kindSelect = h.accessForm.elements['ran_booster[kind]'];
	const oauthOption = el('option', {
		value: 'oauth',
		'data-secret-label': 'OAuth token',
		'data-secret-placeholder': 'oauth_...',
		textContent: 'OAuth',
	});
	const cloudOption = el('option', {
		value: 'cloud',
		'data-secret-label': 'Cloud token',
		'data-secret-placeholder': 'cloud_...',
		textContent: 'Cloud',
	});
	kindSelect.appendChild(oauthOption);
	kindSelect.appendChild(cloudOption);

	const sharedInput = el('input', {
		id: 'ran-booster-access-config-endpoint',
		type: 'url',
		name: 'ran_booster[configuration][endpoint]',
		required: true,
		placeholder: 'https://git.example',
		'data-error-target': 'ran-booster-access-config-endpoint-error',
		'aria-describedby': 'ran-booster-access-config-endpoint-help',
	});
	const labelTextNode = {
		nodeType: 3,
		textContent: 'Instance URL (required) ',
		parentNode: null,
		childNodes: [],
		contains: () => false,
		querySelectorAll: () => [],
		remove() {},
	};
	const sharedLabel = el(
		'label',
		{ for: 'ran-booster-access-config-endpoint' },
		[labelTextNode, sharedInput]
	);
	const sharedError = el(
		'p',
		{
			id: 'ran-booster-access-config-endpoint-error',
			class: 'ran-wp-ui-validity-indicator is-invalid',
			hidden: true,
		},
		[el('span')]
	);
	const sharedHelp = el('span', {
		id: 'ran-booster-access-config-endpoint-help',
		class: 'description',
		textContent: 'Base URL for your self-hosted instance.',
	});
	const sharedField = el(
		'div',
		{
			class: 'ran-booster-credential-modal__field ran-booster-credential-config-field',
			'data-kinds': 'token,oauth,cloud',
			'data-required': '1',
			'data-host-determining-kinds': 'token,oauth',
			'data-kind-meta': JSON.stringify({
				token: {
					label: 'Instance URL (required)',
					type: 'url',
					required: true,
					placeholder: 'https://git.example',
					description: 'Base URL for your self-hosted instance.',
				},
				oauth: {
					label: 'OAuth Instance URL (required)',
					type: 'url',
					required: true,
					placeholder: 'https://oauth.git.example',
					description: 'Base URL for OAuth self-hosted instance.',
				},
				cloud: {
					label: 'Region label',
					type: 'text',
					required: false,
					placeholder: 'eu-west',
					description: 'Optional cloud region tag.',
				},
			}),
		},
		[sharedLabel, sharedError, sharedHelp]
	);
	h.accessForm.append(sharedField);
	h.accessEditTrigger.setAttribute('data-kind', 'token');
	h.accessEditTrigger.setAttribute(
		'data-configuration',
		JSON.stringify({ endpoint: 'https://git.one.example' })
	);

	// Open edit modal on 'token'.
	h.accessEditTrigger.dispatchEvent(new Event('click', { cancelable: true }));
	assert.equal(sharedInput.type, 'url');
	assert.equal(sharedInput.required, true);
	assert.equal(labelTextNode.textContent, 'Instance URL (required) ');
	assert.equal(
		sharedHelp.textContent,
		'Base URL for your self-hosted instance.'
	);

	// Switch to 'cloud': metadata updates to text / optional / cloud help.
	kindSelect.value = 'cloud';
	kindSelect.selectedIndex = 2;
	kindSelect.dispatchEvent(new Event('change'));
	assert.equal(sharedInput.type, 'text');
	assert.equal(sharedInput.required, false);
	assert.equal(sharedInput.placeholder, 'eu-west');
	assert.equal(labelTextNode.textContent, 'Region label ');
	assert.equal(sharedHelp.textContent, 'Optional cloud region tag.');

	// Switch to 'oauth' (same host-determining field key as original 'token'): metadata updates AND secret re-entry is required.
	kindSelect.value = 'oauth';
	kindSelect.selectedIndex = 1;
	kindSelect.dispatchEvent(new Event('change'));
	assert.equal(sharedInput.type, 'url');
	assert.equal(sharedInput.required, true);
	assert.equal(sharedInput.placeholder, 'https://oauth.git.example');
	assert.equal(labelTextNode.textContent, 'OAuth Instance URL (required) ');
	assert.equal(
		sharedHelp.textContent,
		'Base URL for OAuth self-hosted instance.'
	);

	sharedInput.value = 'https://git.one.example';
	h.accessSecretInput.value = '';
	const sameKeyKindSwitch = new Event('submit', { cancelable: true });
	h.accessForm.dispatchEvent(sameKeyKindSwitch);
	assert.equal(sameKeyKindSwitch.defaultPrevented, true);
	assert.equal(h.accessSecretInput.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.doc.getElementById('ran-booster-access-secret-error').textContent,
		'Enter the credential secret again when changing a host setting.'
	);
});
