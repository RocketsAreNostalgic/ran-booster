import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);
const rateLimitSource = fs.readFileSync(
	new URL('../../assets/ran-booster-rate-limit.js', import.meta.url),
	'utf8'
);

const declaration = (name) => {
	const constMarker = `\tconst ${name} = `;
	const fnMarker = `\tfunction ${name}(`;
	const start =
		source.indexOf(constMarker) !== -1
			? source.indexOf(constMarker)
			: source.indexOf(fnMarker);
	assert.notEqual(start, -1, `Expected declaration ${name}`);
	const endToken =
		source.indexOf(constMarker) !== -1 ? '\n\t};\n' : '\n\t}\n';
	const end = source.indexOf(endToken, start);
	assert.notEqual(end, -1, `Expected closing brace for ${name}`);
	return source.slice(start, end + endToken.length - 1);
};

class FakeNode {
	constructor(tagName) {
		this.tagName = tagName;
		this.children = [];
		this.dataset = {};
		this.listeners = {};
		this.attributes = new Map();
		this.classes = new Set();
		this.classList = {
			add: (...names) => names.forEach((n) => this.classes.add(n)),
			contains: (n) => this.classes.has(n),
			remove: (...names) => names.forEach((n) => this.classes.delete(n)),
			toggle: (n, force) => {
				if (force === true) {
					this.classes.add(n);
					return true;
				}
				if (force === false) {
					this.classes.delete(n);
					return false;
				}
				return this.classes.has(n)
					? !this.classes.delete(n)
					: Boolean(this.classes.add(n));
			},
		};
		this.hidden = false;
		this.disabled = false;
		this.textContent = '';
	}
	get isConnected() {
		return this.parentNode?.tagName === 'dialog';
	}
	append(...children) {
		for (const child of children) {
			if (child && typeof child === 'object') {
				child.remove?.();
				child.parentNode = this;
			}
			this.children.push(child);
		}
	}
	appendChild(child) {
		this.append(child);
		return child;
	}
	remove() {
		if (this.parentNode) {
			this.parentNode.children = this.parentNode.children.filter(
				(child) => child !== this
			);
			this.parentNode = null;
		}
	}
	replaceChildren(...children) {
		for (const child of this.children) {
			if (child && typeof child === 'object') {
				child.parentNode = null;
			}
		}
		this.children = [];
		this.append(...children);
	}
	addEventListener(type, listener) {
		this.listeners[type] ||= [];
		this.listeners[type].push(listener);
	}
	removeEventListener(type, listener) {
		if (!this.listeners[type]) {
			return;
		}
		this.listeners[type] = this.listeners[type].filter(
			(item) => item !== listener
		);
	}
	getAttribute(name) {
		return this.attributes.get(name) ?? null;
	}
	setAttribute(name, value) {
		this.attributes.set(name, String(value));
	}
	removeAttribute(name) {
		this.attributes.delete(name);
	}
	async dispatch(type) {
		return Promise.all(
			this.listeners[type]?.map((listener) => listener()) || []
		);
	}
	querySelector() {
		return null;
	}
}

const descendants = (node) =>
	(node.children || []).flatMap((child) =>
		child && typeof child === 'object' ? [child, ...descendants(child)] : []
	);
const flush = () => new Promise((resolve) => setImmediate(resolve));

function buildCreateSubmitHarness({
	provider = 'acme',
	policy = 'manual',
	connecting = false,
	oneShotProviders = ['acme'],
	installOneShotNonces = {
		disabled: 'nonce-disabled',
		manual: 'nonce-manual',
		automatic: 'nonce-automatic',
	},
	inspectResponse = null,
	inspectPromise = null,
}) {
	const fields = new Map([
		['release_id', { name: 'release_id', value: '' }],
		['release_tag', { name: 'release_tag', value: '' }],
		['release_fingerprint', { name: 'release_fingerprint', value: '' }],
		[
			'ran_booster_release_install_nonce',
			{ name: 'ran_booster_release_install_nonce', value: '' },
		],
		['release_channel', { name: 'release_channel', value: '' }],
		[
			'ran_booster_release_install_another',
			{ name: 'ran_booster_release_install_another', value: '' },
		],
		[
			'ran_booster[action]',
			{ name: 'ran_booster[action]', value: 'install', disabled: false },
		],
	]);
	const appendedInputs = [];
	const formListeners = new Map();
	const docListeners = new Map();
	const attrs = new Map([['hx-post', '/wp-admin/admin.php?page=create']]);
	const submitButton = new FakeNode('button');
	submitButton.textContent = 'Install plugin';
	const siblingButton = new FakeNode('button');
	siblingButton.textContent = 'Install and add another';
	const busyStatus = new FakeNode('span');
	const providerInput = { value: provider };
	const policySelect = { value: policy };
	const installSubmitter = { type: 'submit', name: 'action' };
	const submissions = [];
	const inspectCalls = [];
	const connectDialogs = [];
	const errors = [];
	const windowListeners = new Map();

	const ownerWindow = {
		ranBoosterAnnounce() {},
		addEventListener(type, fn) {
			windowListeners.set(type, fn);
		},
		removeEventListener(type, fn) {
			if (windowListeners.get(type) === fn) {
				windowListeners.delete(type);
			}
		},
	};

	const ownerDocument = {
		defaultView: ownerWindow,
		createElement(tag) {
			const el = new FakeNode(tag);
			el.name = '';
			el.value = '';
			el.type = '';
			return el;
		},
		addEventListener(type, fn) {
			docListeners.set(type, fn);
		},
		removeEventListener(type, fn) {
			if (docListeners.get(type) === fn) {
				docListeners.delete(type);
			}
		},
	};

	let submitHandler = null;
	const form = {
		ownerDocument,
		elements: {
			namedItem(name) {
				return fields.get(name) || null;
			},
		},
		appendChild(child) {
			child.parentNode = form;
			child.remove = () => {
				const idx = appendedInputs.indexOf(child);
				if (idx !== -1) {
					appendedInputs.splice(idx, 1);
				}
			};
			appendedInputs.push(child);
			return child;
		},
		querySelector(selector) {
			if (selector === '.ran-booster-provider-input') {
				return providerInput;
			}
			if (selector.includes('deployment_policy')) {
				return policySelect;
			}
			if (selector === '[data-ran-booster-submit-busy-status]') {
				return busyStatus;
			}
			if (selector === 'input[name="ran_booster_release_install_mode"]') {
				return (
					appendedInputs.find(
						(el) => el.name === 'ran_booster_release_install_mode'
					) || null
				);
			}
			return null;
		},
		getAttribute(name) {
			return attrs.get(name) ?? null;
		},
		setAttribute(name, value) {
			attrs.set(name, String(value));
		},
		removeAttribute(name) {
			attrs.delete(name);
		},
		addEventListener(type, fn) {
			formListeners.set(type, fn);
		},
		removeEventListener(type, fn) {
			if (formListeners.get(type) === fn) {
				formListeners.delete(type);
			}
		},
		requestSubmit(submitter) {
			let handoffPrevented = false;
			if (submitHandler) {
				submitHandler({
					submitter,
					preventDefault() {
						handoffPrevented = true;
					},
					stopImmediatePropagation() {},
				});
			}
			if (handoffPrevented) {
				return;
			}
			const snapshot = {
				submitter,
				hxPost: attrs.get('hx-post'),
				branchActionDisabled: fields.get('ran_booster[action]')
					.disabled,
				fields: Object.fromEntries(
					Array.from(fields.entries()).map(([k, v]) => [k, v.value])
				),
				injected: appendedInputs.map((el) => ({
					name: el.name,
					value: el.value,
				})),
				buttonText: submitButton.textContent,
				buttonDisabled: submitButton.disabled,
				siblingDisabled: siblingButton.disabled,
				buttonAriaBusy: submitButton.getAttribute('aria-busy'),
			};
			submissions.push(snapshot);
		},
	};

	const factory = new Function(
		'env',
		`
		const {
			form,
			config,
			wp,
			window,
			install,
			installActions,
			connecting,
			inspectCall,
			onConnectDialog,
			onError,
		} = env;
		let releaseSelected = true;
		let programmaticSourceSwitch = false;
		let userSelectedSource = false;
		let submittingProspectiveInstall = false;
		let handoffSubmitPending = false;
		let activeInstallRestore = null;
		let installInFlight = false;
		let activeInspectBusy = null;
		let lastClickedInstallButton = null;
		let requestSequence = 0;
		let installInspectSequence = 0;
		let selectedRelease = {
			id: '42',
			tag: 'v1.2.3',
			version: '1.2.3',
			channel: 'stable',
		};
		const oneShotProviders = new Set(config.oneShotProviders || []);
		const validFingerprint = (value) =>
			typeof value === 'string' && /^v2:[a-f0-9]{64}$/.test(value);
		const isConnecting = () => connecting;
		const releaseChannel = () => 'stable';
		const selectedProvider = () =>
			form.querySelector('.ran-booster-provider-input')?.value || '';
		const setReleaseSelectBusy = () => {};
		const clearReleaseFieldError = () => {};
		const clearInstallErrorNotice = () => {};
		const updateAdvancedSummary = () => {};
		const syncSelectionBadges = () => {};
		const cleanupCreateWorkflow = () => {};
		const emitInstallSummarySync = () => {
			// Simulate external listener attempting to re-enable buttons on source change.
			installActions.querySelectorAll('button[type="submit"]').forEach((btn) => {
				btn.disabled = false;
			});
		};
		const showInstallErrorNotice = (msg) => onError(msg);
		const showCandidateUnavailable = (code, data) => onError({ code, data });
		const request = (operation, extra) => inspectCall(operation, extra);
		const openConnectReleaseDialog = (submitter, opts) =>
			onConnectDialog(submitter, opts);
		${declaration('policySelectField')}
		${declaration('selectedDeploymentPolicy')}
		${declaration('syncReleaseImmutabilityWarning')}
		${declaration('oneShotInstallNonce')}
		${declaration('setReleaseInstallBlocked')}
		${declaration('chooseBranch')}
		${declaration('showReady')}
		${declaration('setInstallSubmitBusy')}
		${declaration('installRelease')}
		${declaration('inspectAndInstallRelease')}
		${declaration('handlePageShow')}
		return {
			inspectAndInstallRelease,
			oneShotInstallNonce,
			selectedDeploymentPolicy,
			syncReleaseImmutabilityWarning,
			setSelectedRelease: (next) => {
				selectedRelease = next;
			},
			setReleaseSelected: (next) => {
				releaseSelected = Boolean(next);
			},
			chooseBranch,
			handlePageShow,
			requestSequence: () => requestSequence,
		};
	`
	);

	const harness = factory({
		form,
		config: {
			type: 'plugin',
			adminPostUrl: '/wp-admin/admin-post.php',
			oneShotProviders,
			nonces: {
				installOneShot: installOneShotNonces,
			},
		},
		wp: { i18n: { __: (text) => text, sprintf: (text) => text } },
		window: ownerWindow,
		install: installSubmitter,
		installActions: {
			querySelector: () => submitButton,
			querySelectorAll: () => [submitButton, siblingButton],
		},
		connecting,
		inspectCall: async (operation, extra) => {
			inspectCalls.push({ operation, extra });
			if (inspectPromise) {
				return inspectPromise;
			}
			return (
				inspectResponse || {
					successful: true,
					code: 'release_ready',
					data: {
						release_id: '42',
						tag: 'v1.2.3',
						version: '1.2.3',
						fingerprint: `v2:${'b'.repeat(64)}`,
						install_nonce: 'two-step-inspected-nonce',
						working_copy: false,
						is_older: false,
					},
				}
			);
		},
		onConnectDialog: (submitter, opts) => {
			connectDialogs.push({ submitter, opts });
		},
		onError: (err) => {
			errors.push(err);
		},
	});
	submitHandler = harness.inspectAndInstallRelease;

	return {
		harness,
		form,
		fields,
		attrs,
		formListeners,
		windowListeners,
		appendedInputs,
		submitButton,
		siblingButton,
		installSubmitter,
		submissions,
		inspectCalls,
		connectDialogs,
		errors,
	};
}

test('one-shot install skips AJAX inspect and submits policy-scoped nonce for manual, automatic, and disabled', async () => {
	for (const [policy, expectedNonce] of [
		['manual', 'nonce-manual'],
		['automatic', 'nonce-automatic'],
		['disabled', 'nonce-disabled'],
	]) {
		const env = buildCreateSubmitHarness({
			provider: 'acme',
			policy,
			connecting: false,
		});
		let prevented = false;
		await env.harness.inspectAndInstallRelease({
			preventDefault() {
				prevented = true;
			},
			submitter: env.submitButton,
		});

		assert.equal(prevented, true, policy);
		assert.equal(
			env.inspectCalls.length,
			0,
			`one-shot must skip AJAX inspect for ${policy}`
		);
		assert.equal(env.submissions.length, 1, policy);
		const sub = env.submissions[0];
		assert.equal(sub.hxPost, '/wp-admin/admin-post.php', policy);
		assert.equal(sub.branchActionDisabled, true, policy);
		assert.equal(sub.buttonText, 'Installing…', policy);
		assert.equal(sub.buttonAriaBusy, 'true', policy);
		assert.equal(sub.fields.release_id, '42', policy);
		assert.equal(sub.fields.release_tag, 'v1.2.3', policy);
		assert.equal(sub.fields.release_fingerprint, '', policy);
		assert.equal(
			sub.fields.ran_booster_release_install_nonce,
			expectedNonce,
			policy
		);
		assert.deepEqual(
			sub.injected,
			[{ name: 'ran_booster_release_install_mode', value: 'one_shot' }],
			policy
		);

		// Completing HTMX request cleans up injected hidden mode input and restores button state.
		env.formListeners.get('htmx:afterRequest')?.();
		assert.equal(env.appendedInputs.length, 0, policy);
		assert.equal(env.submitButton.textContent, 'Install plugin', policy);
		assert.equal(env.submitButton.getAttribute('aria-busy'), null, policy);
	}
});

test('Connect mode always runs 2-step inspect and consent modal even when provider supports one-shot', async () => {
	const env = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: true,
	});
	await env.harness.inspectAndInstallRelease({
		preventDefault() {},
		submitter: env.submitButton,
	});

	assert.equal(env.inspectCalls.length, 1);
	assert.equal(env.inspectCalls[0].operation, 'inspect');
	assert.equal(env.connectDialogs.length, 1);
	assert.equal(env.submissions.length, 0);
	assert.equal(env.appendedInputs.length, 0);
});

test('non-one-shot provider (e.g. github-provider beta.32) keeps 2-step inspect -> install with fingerprint', async () => {
	const env = buildCreateSubmitHarness({
		provider: 'gh',
		policy: 'manual',
		connecting: false,
		oneShotProviders: ['acme'],
	});
	await env.harness.inspectAndInstallRelease({
		preventDefault() {},
		submitter: env.submitButton,
	});

	assert.equal(env.inspectCalls.length, 1);
	assert.equal(env.inspectCalls[0].operation, 'inspect');
	assert.equal(env.submissions.length, 1);
	const sub = env.submissions[0];
	assert.equal(sub.fields.release_fingerprint, `v2:${'b'.repeat(64)}`);
	assert.equal(
		sub.fields.ran_booster_release_install_nonce,
		'two-step-inspected-nonce'
	);
	assert.deepEqual(sub.injected, []);
});

test('missing policy nonce for one-shot provider falls back safely to 2-step inspect -> install', async () => {
	const env = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'automatic',
		connecting: false,
		oneShotProviders: ['acme'],
		installOneShotNonces: { manual: 'nonce-manual' },
	});
	await env.harness.inspectAndInstallRelease({
		preventDefault() {},
		submitter: env.submitButton,
	});

	assert.equal(env.inspectCalls.length, 1);
	assert.equal(env.submissions.length, 1);
	assert.equal(
		env.submissions[0].fields.ran_booster_release_install_nonce,
		'two-step-inspected-nonce'
	);
	assert.deepEqual(env.submissions[0].injected, []);
});

test('pending prospective install disables submit buttons and blocks any second submit outside the internal handoff', async () => {
	const env = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: false,
	});

	let firstPrevented = false;
	await env.harness.inspectAndInstallRelease({
		preventDefault() {
			firstPrevented = true;
		},
		stopImmediatePropagation() {},
		submitter: env.submitButton,
	});

	assert.equal(firstPrevented, true);
	assert.equal(env.submissions.length, 1);
	assert.equal(env.submissions[0].buttonDisabled, true);
	assert.equal(env.submissions[0].siblingDisabled, true);
	assert.equal(env.submitButton.disabled, true);
	assert.equal(env.siblingButton.disabled, true);

	// A second submit while pending must be prevented (even with submitter === installSubmitter or visible button).
	for (const submitter of [
		env.submitButton,
		env.siblingButton,
		env.installSubmitter,
		null,
	]) {
		let secondPrevented = false;
		let secondStopped = false;
		await env.harness.inspectAndInstallRelease({
			preventDefault() {
				secondPrevented = true;
			},
			stopImmediatePropagation() {
				secondStopped = true;
			},
			submitter,
		});
		assert.equal(secondPrevented, true);
		assert.equal(secondStopped, true);
	}

	// Switching to Branch while a release install is pending keeps buttons disabled and cancels submit.
	env.harness.chooseBranch();
	assert.equal(env.submitButton.disabled, true);
	assert.equal(env.siblingButton.disabled, true);
	let branchSubmitPrevented = false;
	await env.harness.inspectAndInstallRelease({
		preventDefault() {
			branchSubmitPrevented = true;
		},
		stopImmediatePropagation() {},
		submitter: env.submitButton,
	});
	assert.equal(branchSubmitPrevented, true);
	assert.equal(env.submissions.length, 1);
});

test('pageshow (bfcache / Back) restores busy buttons, form state, and transient one-shot fields/nonces', async () => {
	const env = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'automatic',
		connecting: false,
	});

	await env.harness.inspectAndInstallRelease({
		preventDefault() {},
		stopImmediatePropagation() {},
		submitter: env.submitButton,
	});

	assert.equal(env.submissions.length, 1);
	assert.equal(env.submitButton.disabled, true);
	assert.equal(env.siblingButton.disabled, true);
	assert.equal(env.submitButton.textContent, 'Installing…');
	assert.equal(env.appendedInputs.length, 1);
	assert.equal(
		env.fields.get('ran_booster_release_install_nonce').value,
		'nonce-automatic'
	);
	assert.equal(typeof env.windowListeners.get('pageshow'), 'function');

	// Non-persisted pageshow must NOT disarm a pending install.
	env.windowListeners.get('pageshow')({ persisted: false });
	env.harness.handlePageShow({ persisted: false });
	assert.equal(env.submitButton.disabled, true);
	assert.equal(env.appendedInputs.length, 1);
	assert.equal(
		env.fields.get('ran_booster_release_install_nonce').value,
		'nonce-automatic'
	);

	// Simulate returning via browser Back / bfcache.
	env.windowListeners.get('pageshow')({ persisted: true });

	assert.equal(env.submitButton.disabled, false);
	assert.equal(env.siblingButton.disabled, false);
	assert.equal(env.submitButton.textContent, 'Install plugin');
	assert.equal(env.submitButton.getAttribute('aria-busy'), null);
	assert.equal(env.appendedInputs.length, 0);
	assert.equal(env.fields.get('ran_booster_release_install_nonce').value, '');
	assert.equal(env.fields.get('release_fingerprint').value, '');
	assert.equal(
		env.fields.get('ran_booster_release_install_another').value,
		''
	);
	assert.equal(env.fields.get('ran_booster[action]').disabled, false);
	assert.equal(env.attrs.get('hx-post'), '/wp-admin/admin.php?page=create');
	assert.equal(env.windowListeners.has('pageshow'), false);

	// After pageshow restoration, a fresh submission is accepted again.
	await env.harness.inspectAndInstallRelease({
		preventDefault() {},
		stopImmediatePropagation() {},
		submitter: env.submitButton,
	});
	assert.equal(env.submissions.length, 2);

	// Persisted pageshow invalidates an in-flight 2-step inspection without breaking an active discovery request.
	let resolveInspect;
	const pendingInspect = new Promise((resolve) => {
		resolveInspect = resolve;
	});
	const twoStep = buildCreateSubmitHarness({
		provider: 'gh',
		policy: 'manual',
		connecting: false,
		oneShotProviders: ['acme'],
		inspectPromise: pendingInspect,
	});
	const inFlight = twoStep.harness.inspectAndInstallRelease({
		preventDefault() {},
		stopImmediatePropagation() {},
		submitter: twoStep.submitButton,
	});
	const discoverySequenceBeforeBack = twoStep.harness.requestSequence();
	assert.equal(twoStep.submitButton.disabled, true);
	twoStep.harness.handlePageShow({ persisted: true });
	assert.equal(twoStep.submitButton.disabled, false);
	assert.equal(
		twoStep.attrs.get('data-ran-booster-release-install-blocked'),
		'0'
	);
	assert.equal(
		twoStep.harness.requestSequence(),
		discoverySequenceBeforeBack
	);
	resolveInspect({
		successful: true,
		code: 'release_ready',
		data: {
			release_id: '42',
			tag: 'v1.2.3',
			version: '1.2.3',
			fingerprint: `v2:${'b'.repeat(64)}`,
			install_nonce: 'stale-inspect-nonce',
		},
	});
	await inFlight;
	assert.equal(twoStep.submissions.length, 0);
});

function createManagedReviewHarness(inspectResponse) {
	const nodes = new Map();
	const browser = new FakeNode('section');
	browser.closest = () => null;
	browser.dataset = {
		ranBoosterManagedReleaseType: 'plugin',
		ranBoosterManagedReleaseIdentifier: 'example/plugin.php',
		ranBoosterManagedReleaseRevision: '3',
		ranBoosterManagedReleaseChannel: 'stable',
		ranBoosterManagedReleaseListNonce: 'list-nonce',
		ranBoosterManagedReleaseInspectNonce: 'inspect-nonce',
		ranBoosterManagedReleaseAjaxUrl: '/ajax',
		ranBoosterManagedReleaseNativeUpdateVersion: '',
		ranBoosterManagedReleaseNativeUpdateReleaseId: '',
	};
	for (const name of [
		'candidates',
		'placeholder',
		'chosen',
		'candidate-list',
		'review',
		'heading',
		'message',
		'error',
		'error-message',
		'details',
		'native-update',
		'version',
		'relationship',
	]) {
		nodes.set(name, new FakeNode(name));
	}
	nodes.get('candidates').hidden = true;
	nodes.get('error').hidden = true;
	browser.querySelector = (selector) =>
		'[data-ran-booster-managed-release-native-update]' === selector
			? null
			: nodes.get(selector.match(/managed-release-([a-z-]+)/)?.[1]) ||
				null;

	const dialogs = [];
	class FormData {
		constructor() {
			this.values = new Map();
		}
		append(key, value) {
			this.values.set(key, value);
		}
	}

	const responses = [
		{
			successful: true,
			code: 'release_candidates_available',
			data: {
				installed_version: '1.0.0',
				candidates: [
					{
						release_id: 'rel-1',
						tag: 'v1.1.0',
						version: '1.1.0',
						version_relationship: 'newer',
						published_at: '2026-07-28T09:00:00Z',
						prerelease: false,
					},
				],
			},
		},
		inspectResponse,
	];

	const context = {
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.bubbles = options?.bubbles;
			}
		},
		Date,
		FormData,
		URL,
		wp: {
			i18n: {
				__(text) {
					return text;
				},
				_x(text) {
					return text;
				},
				_n(singular, plural, count) {
					return count === 1 ? singular : plural;
				},
				sprintf(template, ...values) {
					let index = 0;
					return template.replace(/%(?:\d+\$)?[ds]/g, () =>
						String(values[index++])
					);
				},
			},
		},
		document: {
			querySelector(selector) {
				if (selector === '[data-ran-booster-managed-release-browser]') {
					return browser;
				}
				return null;
			},
			addEventListener() {},
			createElement: (tag) => new FakeNode(tag),
			createTextNode: (textContent) => ({
				tagName: '#text',
				textContent,
				children: [],
			}),
		},
		window: {
			ranBoosterOpenDialog(trigger, body, options) {
				const surface = new FakeNode('dialog');
				surface.append(body, options.footer);
				const handle = {
					isOpen: true,
					title: options.title,
					body,
					surface,
					setTitle(next) {
						this.title = next;
					},
					close() {
						this.isOpen = false;
					},
				};
				dialogs.push(handle);
				return handle;
			},
			ranBoosterNotice: {
				create(intent) {
					const host = new FakeNode('div');
					const content = new FakeNode('div');
					host.dataset.intent = intent;
					host.append(content);
					return { host, content };
				},
			},
			async fetch() {
				const next = responses.shift();
				return {
					ok: true,
					async json() {
						return next;
					},
				};
			},
		},
	};
	context.window.document = context.document;
	context.window.FormData = FormData;
	context.globalThis = context;

	vm.runInNewContext(rateLimitSource + '\n' + source, context);
	return { nodes, dialogs };
}

test('Review release surfaces clear repository identity mismatch message for rejection_reason and provider_repository_changed', async () => {
	const expected =
		'The live repository no longer matches the saved repository identity. No files were changed.';

	for (const response of [
		{
			successful: false,
			code: 'unable_to_check',
			data: { rejection_reason: 'repository_identity_changed' },
		},
		{
			successful: false,
			code: 'provider_repository_changed',
			data: {},
		},
	]) {
		const { nodes, dialogs } = createManagedReviewHarness(response);
		await flush();
		await nodes.get('review').dispatch('click');
		await flush();

		assert.equal(dialogs.length, 1);
		const paragraphs = descendants(dialogs[0].body)
			.filter((n) => n.tagName === 'p')
			.map((n) => n.textContent);
		assert.ok(
			paragraphs.includes(expected),
			`Expected "${expected}" in ${JSON.stringify(paragraphs)}`
		);
		assert.ok(
			!paragraphs.some((text) =>
				text.includes('Booster could not check the selected release.')
			)
		);
	}
});

test('Review release keeps failing closed with the generic failure message on unrecognized errors', async () => {
	const { nodes, dialogs } = createManagedReviewHarness({
		successful: false,
		code: 'unable_to_check',
		data: { rejection_reason: 'unknown_unexpected_reason' },
	});
	await flush();
	await nodes.get('review').dispatch('click');
	await flush();

	assert.equal(dialogs.length, 1);
	const paragraphs = descendants(dialogs[0].body)
		.filter((n) => n.tagName === 'p')
		.map((n) => n.textContent);
	assert.ok(
		paragraphs.includes(
			'Booster could not check the selected release. Use Check now and try again.'
		)
	);
});

test('one-shot install forwards listed artifact identity, sha256, and listing proof and clears them on restore', async () => {
	const sha = 'a'.repeat(64);
	const proof = 'f'.repeat(64);
	const env = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: false,
	});
	env.harness.setSelectedRelease({
		id: '42',
		tag: 'v1.2.3',
		version: '1.2.3',
		channel: 'stable',
		artifactIdentity: '55',
		artifactSha256: sha,
		listingProof: proof,
		publicationImmutable: false,
		provenanceVerified: null,
	});

	await env.harness.inspectAndInstallRelease({
		preventDefault() {},
		submitter: env.submitButton,
	});

	assert.equal(env.submissions.length, 1);
	assert.deepEqual(env.submissions[0].injected, [
		{ name: 'release_artifact_identity', value: '55' },
		{ name: 'release_artifact_sha256', value: sha },
		{ name: 'release_listing_proof', value: proof },
		{ name: 'ran_booster_release_install_mode', value: 'one_shot' },
	]);
	env.formListeners.get('htmx:afterRequest')?.();
	assert.equal(env.appendedInputs.length, 0);
});

test('install screen toggles non-immutable warning for mutable Releases + Automatic candidates', () => {
	const policyAttrs = new Map([
		['aria-describedby', 'ran-booster-deployment-policy-description'],
	]);
	const policySelect = {
		value: 'automatic',
		getAttribute: (name) =>
			policyAttrs.has(name) ? policyAttrs.get(name) : null,
		setAttribute: (name, value) => policyAttrs.set(name, String(value)),
		removeAttribute: (name) => policyAttrs.delete(name),
	};
	const warningMessage = { textContent: '' };
	const warning = {
		id: 'ran-booster-release-not-immutable-warning',
		hidden: true,
		querySelector: (selector) =>
			selector ===
			'[data-ran-booster-create-release-not-immutable-message]'
				? warningMessage
				: null,
	};
	const form = {
		querySelector: (selector) => {
			if (
				selector ===
				'[data-ran-booster-create-release-not-immutable-warning]'
			) {
				return warning;
			}
			if (selector.includes('deployment_policy')) {
				return policySelect;
			}
			return null;
		},
		elements: { namedItem: () => null },
	};
	const factory = new Function(
		'env',
		`
		const { form, wp } = env;
		let releaseSelected = true;
		let selectedRelease = null;
		${declaration('policySelectField')}
		${declaration('selectedDeploymentPolicy')}
		${declaration('syncReleaseImmutabilityWarning')}
		return {
			syncReleaseImmutabilityWarning,
			setSelectedRelease: (next) => { selectedRelease = next; },
			setReleaseSelected: (next) => { releaseSelected = Boolean(next); },
		};
		`
	);
	const harness = factory({
		form,
		wp: {
			i18n: {
				__: (text) => text,
				sprintf: (template, arg) => template.replace('%s', String(arg)),
			},
		},
	});

	// Mutable GitHub listing (publicationImmutable: false, provenanceVerified: null) warns under Automatic.
	harness.setSelectedRelease({
		id: '42',
		tag: 'v1.2.3',
		version: '1.2.3',
		publicationImmutable: false,
		provenanceVerified: null,
	});
	harness.syncReleaseImmutabilityWarning();
	assert.equal(warning.hidden, false);
	assert.equal(
		warningMessage.textContent,
		"Automatic won't install 1.2.3: the release isn't immutable."
	);
	assert.equal(
		policyAttrs.get('aria-describedby'),
		'ran-booster-deployment-policy-description ran-booster-release-not-immutable-warning'
	);

	// Immutable listing (publicationImmutable: true, provenanceVerified: null) does not falsely warn.
	harness.setSelectedRelease({
		id: '43',
		tag: 'v1.2.4',
		version: '1.2.4',
		publicationImmutable: true,
		provenanceVerified: null,
	});
	harness.syncReleaseImmutabilityWarning();
	assert.equal(warning.hidden, true);
	assert.equal(
		policyAttrs.get('aria-describedby'),
		'ran-booster-deployment-policy-description'
	);

	// Immutable but unattested (publicationImmutable: true, provenanceVerified: false) emits accurate provenance wording.
	harness.setSelectedRelease({
		id: '44',
		tag: 'v1.2.5',
		version: '1.2.5',
		publicationImmutable: true,
		provenanceVerified: false,
	});
	harness.syncReleaseImmutabilityWarning();
	assert.equal(warning.hidden, false);
	assert.equal(
		warningMessage.textContent,
		"Automatic won't install 1.2.5: the release provenance isn't verified."
	);

	// Switching back to mutable warns, then switching policy to manual or source to branch hides it.
	harness.setSelectedRelease({
		id: '42',
		tag: 'v1.2.3',
		version: '1.2.3',
		publicationImmutable: false,
		provenanceVerified: null,
	});
	harness.syncReleaseImmutabilityWarning();
	assert.equal(warning.hidden, false);

	policySelect.value = 'manual';
	harness.syncReleaseImmutabilityWarning();
	assert.equal(warning.hidden, true);

	policySelect.value = 'automatic';
	harness.setReleaseSelected(false);
	harness.syncReleaseImmutabilityWarning();
	assert.equal(warning.hidden, true);
});
