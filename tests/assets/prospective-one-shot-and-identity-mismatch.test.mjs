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
const waitForTask = () =>
	new Promise((resolve) => setTimeout(resolve, 0)).then(flush);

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
	installSubmitter: customInstallSubmitter = undefined,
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
	const submitListeners = [];
	const docListeners = new Map();
	const attrs = new Map([['hx-post', '/wp-admin/admin.php?page=create']]);
	const submitButton = new FakeNode('button');
	submitButton.textContent = 'Install plugin';
	const siblingButton = new FakeNode('button');
	siblingButton.textContent = 'Install and add another';
	const busyStatus = new FakeNode('span');
	const providerInput = { value: provider };
	const policySelect = { value: policy };
	const installSubmitter =
		customInstallSubmitter !== undefined
			? customInstallSubmitter
			: { type: 'submit', name: 'action', disabled: false };
	const submissions = [];
	const submitEvents = [];
	const inspectCalls = [];
	const connectDialogs = [];
	const errors = [];
	const announcements = [];
	const windowListeners = new Map();
	const pendingTimers = new Set();
	let firingSubmissionEvents = false;

	const ownerWindow = {
		ranBoosterAnnounce(text, politeness) {
			announcements.push({ text, politeness });
		},
		setTimeout(fn, delay) {
			const id = setTimeout(() => {
				pendingTimers.delete(id);
				fn();
			}, delay);
			pendingTimers.add(id);
			return id;
		},
		clearTimeout(id) {
			pendingTimers.delete(id);
			clearTimeout(id);
		},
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
		isConnected: true,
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
			if (type === 'submit') {
				submitListeners.push(fn);
				return;
			}
			formListeners.set(type, fn);
		},
		removeEventListener(type, fn) {
			if (type === 'submit') {
				const idx = submitListeners.indexOf(fn);
				if (idx !== -1) {
					submitListeners.splice(idx, 1);
				}
				return;
			}
			if (formListeners.get(type) === fn) {
				formListeners.delete(type);
			}
		},
		requestSubmit(submitter) {
			if (firingSubmissionEvents) {
				// HTML Living Standard §4.10.21.3 step 6: calling
				// requestSubmit() while a submit event is actively
				// dispatching returns silently as a no-op.
				return;
			}
			if (submitter && submitter.disabled) {
				return;
			}
			let stopped = false;
			const submitEvent = {
				type: 'submit',
				submitter: submitter ?? null,
				defaultPrevented: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
				stopImmediatePropagation() {
					stopped = true;
				},
			};
			const listeners = submitHandler
				? [submitHandler, ...submitListeners]
				: [...submitListeners];
			firingSubmissionEvents = true;
			let threw = false;
			try {
				for (const listener of listeners) {
					if (stopped) {
						break;
					}
					listener(submitEvent);
				}
			} catch (error) {
				threw = true;
				firingSubmissionEvents = false;
				throw error;
			} finally {
				if (!threw) {
					// Model WHATWG "clean up after running script": microtasks
					// queued during trusted submit dispatch run BEFORE the
					// browser clears `firing submission events` at task end.
					queueMicrotask(() => {
						queueMicrotask(() => {
							firingSubmissionEvents = false;
						});
					});
				}
			}
			submitEvents.push({
				submitter: submitEvent.submitter,
				defaultPrevented: submitEvent.defaultPrevented,
			});
			if (submitEvent.defaultPrevented) {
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
		let handoffTimer = null;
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
			installRelease,
			oneShotInstallNonce,
			selectedDeploymentPolicy,
			syncReleaseImmutabilityWarning,
			setSelectedRelease: (next) => {
				selectedRelease = next;
			},
			setReleaseSelected: (next) => {
				releaseSelected = Boolean(next);
			},
			bumpRequestSequence: () => {
				requestSequence += 1;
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
		submitListeners,
		windowListeners,
		pendingTimers,
		appendedInputs,
		submitButton,
		siblingButton,
		busyStatus,
		installSubmitter,
		submissions,
		submitEvents,
		inspectCalls,
		connectDialogs,
		errors,
		announcements,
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

test('Review release renders specific copy for all 20 concrete GitHub rejection reasons and carried provider_failure reasons', async () => {
	const generic =
		'Booster could not check the selected release. Use Check now and try again.';
	const expectedRejections = {
		digest_missing:
			'The release ZIP has no published digest. Republish the release ZIP so its digest is available, then check again.',
		download_digest_mismatch:
			'The downloaded ZIP does not match the published digest. Verify or re-upload the release ZIP, then check again.',
		package_asset_missing:
			'This release has no qualifying ZIP. Attach one qualifying package ZIP to the release, then check again.',
		package_asset_ambiguous:
			'This release has multiple qualifying ZIP assets. Remove extra ZIP assets so only one qualifying package ZIP remains, then check again.',
		package_type_mismatch:
			'The release ZIP holds the other package type: a theme instead of a plugin, or a plugin instead of a theme. Upload a matching plugin or theme ZIP, then check again.',
		package_header_missing:
			'The published package is missing a required WordPress plugin or theme header. Add the required header fields (such as Plugin Name or Theme Name and Version) to the main plugin file or theme style.css, republish the ZIP, then check again.',
		package_header_invalid:
			'The published package has an invalid WordPress plugin or theme header. Fix malformed header values (such as Version, Template, or compatibility fields) in the main plugin file or theme style.css, republish the ZIP, then check again.',
		package_header_ambiguous:
			'The published ZIP contains multiple or duplicate WordPress package headers. Keep only one plugin or theme header file with no duplicate header declarations, republish the ZIP, then check again.',
		release_version_mismatch:
			'The release ZIP version does not match the release tag. Align the packaged Version header with the release tag, republish the ZIP, then check again.',
		release_version_invalid:
			'The published release tag does not contain a valid package version. Publish the release using a valid version tag, then check again.',
		package_update_uri_missing:
			'The published ZIP is missing the required Update URI header. Add the repository’s Update URI header to the main plugin file or theme style.css, republish the ZIP, then check again.',
		package_update_uri_invalid:
			'The published ZIP’s Update URI does not match its configured repository. Update the Update URI header to match this repository, republish the ZIP, then check again.',
		package_compatibility_invalid:
			'The published release is not compatible with this WordPress site. Adjust the package’s Requires at least or Requires PHP headers, or upgrade this site before checking again.',
		package_archive_unreadable:
			'The published release archive could not be inspected. Rebuild and re-upload a valid, readable ZIP asset, then check again.',
		package_archive_size_invalid:
			'The downloaded release ZIP size does not match the size reported by the release. Verify the published release asset is intact or re-upload the ZIP if truncated or corrupted, then check again.',
		package_archive_too_large:
			'The published ZIP exceeds the maximum allowed size. Remove unnecessary files to shrink the ZIP and re-upload it, then check again.',
		package_archive_path_unsafe:
			'The published ZIP contains an unsafe file path. Remove symlinks, absolute paths, or parent-directory segments from the ZIP, re-upload it, then check again.',
		package_archive_path_duplicate:
			'The published ZIP contains duplicate file paths. Remove colliding or case-duplicate entries from the ZIP, re-upload it, then check again.',
		package_archive_root_invalid:
			'The published ZIP does not have a single top-level package folder. Package all files inside one matching top-level directory, re-upload the ZIP, then check again.',
		package_archive_entry_limit:
			'The published ZIP exceeds the maximum allowed number of files. Reduce the file count in the ZIP (for example by excluding development or build files), re-upload it, then check again.',
	};

	assert.equal(Object.keys(expectedRejections).length, 20);
	assert.equal(
		new Set(Object.values(expectedRejections)).size,
		20,
		'Every concrete rejection reason must map to its own distinct operator message'
	);
	const diagnosisSentences = new Set();
	const remedySentences = new Set();
	for (const [reason, expected] of Object.entries(expectedRejections)) {
		const sentences = expected.split('. ').filter(Boolean);
		assert.equal(
			sentences.length,
			2,
			`${reason}: expected diagnosis sentence plus actionable next-step sentence`
		);
		assert.match(
			sentences[1],
			/\b(?:check again|checking again)\.$/,
			`${reason}: expected explicit next-step guidance`
		);
		diagnosisSentences.add(sentences[0]);
		remedySentences.add(sentences[1]);
	}
	assert.equal(
		diagnosisSentences.size,
		20,
		'Every concrete rejection reason must provide its own distinct diagnosis'
	);
	assert.equal(
		remedySentences.size,
		20,
		'Every concrete rejection reason must provide its own distinct actionable remedy'
	);

	// releaseFieldErrorMessage() also preserves 20/20 distinct diagnoses for plugin and theme packages.
	for (const type of ['plugin', 'theme']) {
		const fieldFn = Function(
			'config',
			'wp',
			'selectedRelease',
			'isBranchPaused',
			'rateLimitMessage',
			`"use strict";
			${declaration('releaseFieldErrorMessage')}
			return releaseFieldErrorMessage;`
		)(
			{ type },
			{
				i18n: {
					__: (text) => text,
					sprintf: (tpl, ...args) => {
						let i = 0;
						return tpl.replace(/%(?:\d+\$)?s/g, (match) => {
							const numbered = /^%(\d+)\$s$/.exec(match);
							if (numbered) {
								return String(
									args[Number(numbered[1]) - 1] ?? ''
								);
							}
							return String(args[i++] ?? '');
						});
					},
				},
			},
			{ id: '42', tag: 'v1.2.3', version: '1.2.3' },
			() => false,
			() => ''
		);
		const fieldMessages = Object.keys(expectedRejections).map((reason) =>
			fieldFn(reason)
		);
		assert.equal(
			new Set(fieldMessages).size,
			20,
			`${type}: releaseFieldErrorMessage() must return 20 distinct messages`
		);
		assert.match(
			fieldFn('package_header_missing'),
			new RegExp(`missing a required ${type} header`)
		);
		assert.match(
			fieldFn('package_header_invalid'),
			new RegExp(`has an invalid ${type} header`)
		);
		assert.match(
			fieldFn('package_header_ambiguous'),
			new RegExp(`multiple or duplicate ${type} headers`)
		);
		assert.match(
			fieldFn('package_archive_size_invalid'),
			/downloaded release ZIP size does not match the size reported by the release/
		);
	}
	for (const [reason, expected] of Object.entries(expectedRejections)) {
		const { nodes, dialogs } = createManagedReviewHarness({
			successful: false,
			code: 'unable_to_check',
			data: { rejection_reason: reason },
		});
		await flush();
		await nodes.get('review').dispatch('click');
		await flush();

		const paragraphs = descendants(dialogs[0].body)
			.filter((n) => n.tagName === 'p')
			.map((n) => n.textContent);
		assert.ok(
			paragraphs.includes(expected),
			`${reason}: expected "${expected}" in ${JSON.stringify(paragraphs)}`
		);
		assert.ok(!paragraphs.includes(generic), `${reason}: generic fallback`);
	}

	for (const [failure, expected] of Object.entries({
		credential_expired: 'The credential has expired.',
		permission_denied: 'The credential lacks permission for this request.',
		http_5xx: 'The Git provider reported an error.',
	})) {
		const { nodes, dialogs } = createManagedReviewHarness({
			successful: false,
			code: 'unable_to_check',
			data: { provider_failure: failure },
		});
		await flush();
		await nodes.get('review').dispatch('click');
		await flush();

		const paragraphs = descendants(dialogs[0].body)
			.filter((n) => n.tagName === 'p')
			.map((n) => n.textContent);
		assert.ok(
			paragraphs.includes(expected),
			`${failure}: expected "${expected}" in ${JSON.stringify(paragraphs)}`
		);
		assert.ok(
			!paragraphs.includes(generic),
			`${failure}: generic fallback`
		);
	}
});

test('Prospective AJAX notices surface carried provider_failure reasons and rate-limit retry times with assertive live announcements', async () => {
	const retryAt = Math.floor(Date.now() / 1000) + 180;
	const cases = [
		{
			name: 'credential_expired',
			data: { provider_failure: 'credential_expired' },
			expected: 'The credential has expired.',
		},
		{
			name: 'permission_denied',
			data: { provider_failure: 'permission_denied' },
			expected: 'The credential lacks permission for this request.',
		},
		{
			name: 'rate_limited with retry time',
			data: {
				provider_failure: 'rate_limited',
				rate_limit: { provider: 'GitHub', retry_at: retryAt },
			},
			expected: 'GitHub is limiting lookups from this site.',
		},
	];

	for (const scenario of cases) {
		const announcements = [];
		const contentNode = new FakeNode('div');
		const noticeNode = new FakeNode('div');
		noticeNode.hidden = true;
		noticeNode.querySelector = (selector) =>
			selector === '[data-ran-booster-ui-notice-content]'
				? contentNode
				: null;

		const context = {
			wp: {
				i18n: {
					__: (text) => text,
					sprintf: (template, ...values) => {
						let i = 0;
						return template.replace(/%(?:(\d+)\$)?s/g, (_, idx) =>
							String(
								idx !== undefined
									? values[Number(idx) - 1]
									: values[i++]
							)
						);
					},
				},
			},
			document: {
				readyState: 'complete',
				createElement: (tag) => new FakeNode(tag),
				querySelectorAll: () => [],
				addEventListener: () => {},
			},
			window: {
				location: {
					href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
					origin: 'https://example.test',
				},
				ranBoosterAnnounce(text, politeness) {
					announcements.push({ text, politeness });
				},
			},
		};
		context.window.document = context.document;
		context.window.wp = context.wp;
		context.globalThis = context;
		vm.runInNewContext(
			`${rateLimitSource}
			const config = { type: 'plugin' };
			const installErrorNotice = globalThis.__notice;
			const releaseFieldError = null;
			const releaseFieldErrorText = null;
			const releaseFieldActions = null;
			const releaseSelect = null;
			const candidates = null;
			const selectedRelease = null;
			const isBranchPaused = () => false;
			const revealReleaseAdvancedDisclosure = () => {};
			const setHidden = () => {};
			const appendLookupHint = () => {};
			const rateLimitMessage = (facts) => window.ranBoosterRateLimit.message(facts);
			${source.slice(source.indexOf('const providerFailureMessage = '), source.indexOf('const managedInspectionRejectionMessage = '))}
			${declaration('showInstallErrorNotice')}
			${declaration('releaseFieldErrorMessage')}
			${declaration('showCandidateUnavailable')}
			globalThis.__showCandidateUnavailable = showCandidateUnavailable;`,
			Object.assign(context, { __notice: noticeNode })
		);

		context.__showCandidateUnavailable('unable_to_check', scenario.data);
		assert.equal(noticeNode.hidden, false, scenario.name);
		const text = contentNode.children.map((n) => n.textContent).join(' ');
		assert.ok(
			text.includes(scenario.expected),
			`${scenario.name}: expected "${scenario.expected}" in "${text}"`
		);
		assert.equal(announcements.length, 1, scenario.name);
		assert.equal(announcements[0].politeness, 'assertive', scenario.name);
		assert.ok(
			announcements[0].text.includes(scenario.expected),
			scenario.name
		);
	}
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

test('one-shot install defers handoff requestSubmit() to a macrotask out of active submit dispatch and blocks double-submit while pending', async () => {
	const env = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: false,
	});

	// Dispatch through the form's requestSubmit() with WHATWG HTML
	// §4.10.21.3 step 6 re-entrancy guard held across microtasks.
	env.form.requestSubmit(env.submitButton);

	// Synchronously right after the first submit event unwinds:
	// the handoff has not run yet, and buttons are already busy/disabled.
	assert.equal(env.submissions.length, 0);
	assert.equal(env.submitEvents.length, 1);
	assert.equal(env.submitEvents[0].submitter, env.submitButton);
	assert.equal(env.submitEvents[0].defaultPrevented, true);
	assert.equal(env.submitButton.disabled, true);
	assert.equal(env.siblingButton.disabled, true);
	assert.equal(env.submitButton.textContent, 'Installing…');
	assert.equal(env.submitButton.getAttribute('aria-busy'), 'true');
	assert.equal(env.busyStatus.textContent, 'Installing…');
	assert.equal(env.pendingTimers.size, 1);

	// Even after draining microtasks (when a microtask yield would collide
	// with `firing submission events` on trusted click/Enter), the handoff
	// must still be waiting for the macrotask and keep blocking re-submits.
	await Promise.resolve();
	assert.equal(env.submissions.length, 0);
	assert.equal(env.submitButton.disabled, true);

	// A second submit while the macrotask is pending must be prevented.
	let doubleClickPrevented = false;
	let doubleClickStopped = false;
	await env.harness.inspectAndInstallRelease({
		submitter: env.submitButton,
		preventDefault() {
			doubleClickPrevented = true;
		},
		stopImmediatePropagation() {
			doubleClickStopped = true;
		},
	});
	assert.equal(doubleClickPrevented, true);
	assert.equal(doubleClickStopped, true);

	await waitForTask();

	assert.equal(env.pendingTimers.size, 0);
	assert.equal(env.submissions.length, 1);
	assert.equal(env.submitEvents.length, 2);
	assert.equal(env.submitEvents[1].submitter, env.installSubmitter);
	assert.equal(env.submitEvents[1].defaultPrevented, false);
	assert.equal(env.submissions[0].submitter, env.installSubmitter);
	assert.equal(env.submissions[0].hxPost, '/wp-admin/admin-post.php');
	assert.equal(
		env.submissions[0].fields.ran_booster_release_install_nonce,
		'nonce-manual'
	);
	assert.deepEqual(env.submissions[0].injected, [
		{ name: 'ran_booster_release_install_mode', value: 'one_shot' },
	]);
	assert.equal(env.submitListeners.length, 0);
});

test('installRelease early-return invalid metadata and missing/disabled submitter restore busy state cleanly', async () => {
	// 1. One-shot with invalid selectedRelease metadata (missing id/tag).
	const invalidOneShot = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: false,
	});
	invalidOneShot.harness.setSelectedRelease({
		id: '',
		tag: '',
		version: '1.2.3',
		channel: 'stable',
	});
	invalidOneShot.form.requestSubmit(invalidOneShot.submitButton);
	await waitForTask();

	assert.equal(invalidOneShot.submissions.length, 0);
	assert.deepEqual(invalidOneShot.errors, [
		'The selected release could not be verified. Try again.',
	]);
	assert.equal(invalidOneShot.submitButton.disabled, false);
	assert.equal(invalidOneShot.siblingButton.disabled, false);
	assert.equal(invalidOneShot.submitButton.textContent, 'Install plugin');
	assert.equal(invalidOneShot.submitButton.getAttribute('aria-busy'), null);
	assert.equal(invalidOneShot.busyStatus.textContent, '');

	// Once valid metadata is restored, submitting again succeeds cleanly.
	invalidOneShot.harness.setSelectedRelease({
		id: '42',
		tag: 'v1.2.3',
		version: '1.2.3',
		channel: 'stable',
	});
	invalidOneShot.form.requestSubmit(invalidOneShot.submitButton);
	await waitForTask();
	assert.equal(invalidOneShot.submissions.length, 1);

	// 2. Non-one-shot with invalid fingerprint restores onRestore callback.
	const invalidTwoStep = buildCreateSubmitHarness({
		provider: 'gh',
		policy: 'manual',
		connecting: false,
		oneShotProviders: ['acme'],
	});
	let twoStepRestored = 0;
	invalidTwoStep.harness.setSelectedRelease({
		id: '42',
		tag: 'v1.2.3',
		channel: 'stable',
		fingerprint: 'not-a-valid-fingerprint',
	});
	invalidTwoStep.harness.installRelease(null, false, null, {
		onRestore() {
			twoStepRestored += 1;
		},
	});
	assert.equal(twoStepRestored, 1);
	assert.equal(invalidTwoStep.submissions.length, 0);
	assert.deepEqual(invalidTwoStep.errors, [
		'The selected release could not be verified. Try again.',
	]);

	// 3. Disabled or missing hidden install submitter restores without throwing or hanging.
	for (const submitterOverride of [
		{ type: 'submit', name: 'action', disabled: true },
		null,
	]) {
		const env = buildCreateSubmitHarness({
			provider: 'acme',
			policy: 'manual',
			connecting: false,
			installSubmitter: submitterOverride,
		});
		env.form.requestSubmit(env.submitButton);
		await waitForTask();

		assert.equal(env.submissions.length, 0);
		assert.equal(env.submitButton.disabled, false);
		assert.equal(env.siblingButton.disabled, false);
		assert.equal(env.submitButton.textContent, 'Install plugin');
		assert.equal(env.submitButton.getAttribute('aria-busy'), null);
		assert.equal(env.busyStatus.textContent, '');
		assert.equal(
			env.attrs.get('hx-post'),
			'/wp-admin/admin.php?page=create'
		);
		assert.equal(env.appendedInputs.length, 0);
	}
});

test('cancelled or silently dropped handoff requestSubmit() restores form and busy button cleanly', async () => {
	// 1. External submit listener cancels the handoff submit event.
	const cancelled = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'automatic',
		connecting: false,
	});
	const cancelHandoff = (submitEvent) => {
		if (submitEvent.submitter === cancelled.installSubmitter) {
			submitEvent.preventDefault();
		}
	};
	cancelled.form.addEventListener('submit', cancelHandoff);

	cancelled.form.requestSubmit(cancelled.submitButton);
	await waitForTask();

	assert.equal(cancelled.submissions.length, 0);
	assert.equal(cancelled.submitButton.disabled, false);
	assert.equal(cancelled.siblingButton.disabled, false);
	assert.equal(cancelled.submitButton.textContent, 'Install plugin');
	assert.equal(cancelled.submitButton.getAttribute('aria-busy'), null);
	assert.equal(cancelled.busyStatus.textContent, '');
	assert.equal(
		cancelled.attrs.get('hx-post'),
		'/wp-admin/admin.php?page=create'
	);
	assert.equal(cancelled.fields.get('ran_booster[action]').disabled, false);
	assert.equal(cancelled.appendedInputs.length, 0);
	assert.equal(
		cancelled.fields.get('ran_booster_release_install_nonce').value,
		''
	);

	// Removing the cancelling listener allows a subsequent install to succeed.
	cancelled.form.removeEventListener('submit', cancelHandoff);
	cancelled.form.requestSubmit(cancelled.submitButton);
	await waitForTask();
	assert.equal(cancelled.submissions.length, 1);

	// 2. Dropped / silent no-op requestSubmit() (no submit event dispatched).
	const dropped = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: false,
	});
	const originalRequestSubmit = dropped.form.requestSubmit.bind(dropped.form);
	dropped.form.requestSubmit = (submitter) => {
		if (submitter === dropped.installSubmitter) {
			// Simulate browser silently dropping handoff requestSubmit().
			return;
		}
		originalRequestSubmit(submitter);
	};

	dropped.form.requestSubmit(dropped.submitButton);
	await waitForTask();

	assert.equal(dropped.submissions.length, 0);
	assert.equal(dropped.submitButton.disabled, false);
	assert.equal(dropped.siblingButton.disabled, false);
	assert.equal(dropped.submitButton.textContent, 'Install plugin');
	assert.equal(dropped.submitButton.getAttribute('aria-busy'), null);
	assert.equal(dropped.busyStatus.textContent, '');
	assert.equal(
		dropped.attrs.get('hx-post'),
		'/wp-admin/admin.php?page=create'
	);
	assert.equal(dropped.fields.get('ran_booster[action]').disabled, false);
	assert.equal(dropped.appendedInputs.length, 0);
	assert.equal(
		dropped.fields.get('ran_booster_release_install_nonce').value,
		''
	);
	assert.equal(dropped.submitListeners.length, 0);
});

test('late bubbling htmx:beforeRequest veto restores busy state while htmx:beforeSend keeps form busy until afterRequest', async () => {
	// 1. HTMX intercepts submit (preventDefault) and dispatches htmx:beforeRequest
	// with defaultPrevented=false on form, then a late window listener vetoes it
	// so htmx:beforeSend never fires.
	const vetoed = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: false,
	});
	vetoed.form.addEventListener('submit', (submitEvent) => {
		if (submitEvent.submitter === vetoed.installSubmitter) {
			submitEvent.preventDefault();
			vetoed.formListeners.get('htmx:beforeRequest')?.({
				target: vetoed.form,
				defaultPrevented: false,
			});
		}
	});

	vetoed.form.requestSubmit(vetoed.submitButton);
	await waitForTask();

	assert.equal(vetoed.submissions.length, 0);
	assert.equal(vetoed.submitButton.disabled, false);
	assert.equal(vetoed.siblingButton.disabled, false);
	assert.equal(vetoed.submitButton.textContent, 'Install plugin');
	assert.equal(vetoed.submitButton.getAttribute('aria-busy'), null);
	assert.equal(vetoed.busyStatus.textContent, '');
	assert.equal(
		vetoed.attrs.get('hx-post'),
		'/wp-admin/admin.php?page=create'
	);
	assert.equal(vetoed.appendedInputs.length, 0);
	assert.equal(
		vetoed.fields.get('ran_booster_release_install_nonce').value,
		''
	);
	assert.equal(vetoed.formListeners.has('htmx:beforeSend'), false);

	// 2. When htmx:beforeSend DOES fire, busy state stays active until htmx:afterRequest.
	const htmxSent = buildCreateSubmitHarness({
		provider: 'acme',
		policy: 'manual',
		connecting: false,
	});
	htmxSent.form.addEventListener('submit', (submitEvent) => {
		if (submitEvent.submitter === htmxSent.installSubmitter) {
			submitEvent.preventDefault();
			htmxSent.formListeners.get('htmx:beforeRequest')?.({
				target: htmxSent.form,
				defaultPrevented: false,
			});
			htmxSent.formListeners.get('htmx:beforeSend')?.({
				target: htmxSent.form,
			});
		}
	});

	htmxSent.form.requestSubmit(htmxSent.submitButton);
	await waitForTask();

	assert.equal(htmxSent.submitButton.disabled, true);
	assert.equal(htmxSent.submitButton.textContent, 'Installing…');
	assert.equal(htmxSent.submitButton.getAttribute('aria-busy'), 'true');
	assert.equal(htmxSent.attrs.get('hx-post'), '/wp-admin/admin-post.php');
	assert.equal(htmxSent.formListeners.has('htmx:beforeSend'), false);

	htmxSent.formListeners.get('htmx:afterRequest')?.();
	assert.equal(htmxSent.submitButton.disabled, false);
	assert.equal(htmxSent.submitButton.textContent, 'Install plugin');
	assert.equal(htmxSent.submitButton.getAttribute('aria-busy'), null);
	assert.equal(htmxSent.appendedInputs.length, 0);
});

test('one-shot deferred macrotask aborts, cancels timers, and restores cleanly on discovery reset, form disconnect, branch switch, or pageshow', async () => {
	for (const scenario of [
		'discovery-reset',
		'disconnect',
		'choose-branch',
		'pageshow',
	]) {
		const env = buildCreateSubmitHarness({
			provider: 'acme',
			policy: 'manual',
			connecting: false,
		});

		env.form.requestSubmit(env.submitButton);
		assert.equal(env.submitButton.disabled, true, scenario);
		assert.equal(env.submitButton.textContent, 'Installing…', scenario);
		assert.equal(env.pendingTimers.size, 1, scenario);

		if (scenario === 'discovery-reset') {
			env.harness.bumpRequestSequence();
		} else if (scenario === 'disconnect') {
			env.form.isConnected = false;
		} else if (scenario === 'choose-branch') {
			env.harness.chooseBranch();
			assert.equal(
				env.pendingTimers.size,
				0,
				`${scenario}: timer cleared`
			);
		} else if (scenario === 'pageshow') {
			env.harness.handlePageShow({ persisted: true });
			assert.equal(
				env.pendingTimers.size,
				0,
				`${scenario}: timer cleared`
			);
		}

		await waitForTask();

		assert.equal(env.pendingTimers.size, 0, scenario);
		assert.equal(env.submissions.length, 0, scenario);
		assert.equal(env.submitButton.disabled, false, scenario);
		assert.equal(env.siblingButton.disabled, false, scenario);
		assert.equal(env.submitButton.textContent, 'Install plugin', scenario);
		assert.equal(
			env.submitButton.getAttribute('aria-busy'),
			null,
			scenario
		);
		assert.equal(env.busyStatus.textContent, '', scenario);
		assert.equal(env.appendedInputs.length, 0, scenario);

		// Confirm installInFlight was cleared and a fresh submit works once reconnected / on Releases.
		if (scenario === 'disconnect') {
			env.form.isConnected = true;
		} else if (scenario === 'choose-branch') {
			env.harness.setReleaseSelected(true);
		}
		env.form.requestSubmit(env.submitButton);
		await waitForTask();
		assert.equal(env.submissions.length, 1, `${scenario}: retry`);
	}
});
