import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);
const enhancedMutationsSource = fs.readFileSync(
	new URL('../../assets/ran-booster-enhanced-mutations.js', import.meta.url),
	'utf8'
);

function loadFunction(name, scriptSource = source) {
	const signature = `\tfunction ${name}(`;
	const start = scriptSource.indexOf(signature);

	assert.notEqual(start, -1, `The ${name} function must exist.`);

	let depth = 0;
	let end = -1;
	for (
		let index = scriptSource.indexOf('{', start);
		index < scriptSource.length;
		index++
	) {
		if (scriptSource[index] === '{') {
			depth += 1;
		} else if (scriptSource[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				end = index + 1;
				break;
			}
		}
	}

	assert.notEqual(end, -1, `The ${name} function must be complete.`);

	const __ = (message) => message;
	const sprintf = (template, ...values) => {
		let index = 0;
		return template.replace(/%(?:\d+\$)?[ds]/g, () =>
			String(values[index++])
		);
	};

	return Function(
		'__',
		'sprintf',
		'wp',
		`"use strict"; return (${scriptSource.slice(start, end)});`
	)(__, sprintf, { i18n: { __, sprintf } });
}

function element(initialAttributes = {}) {
	const attributes = new Map(Object.entries(initialAttributes));
	const classes = new Set();

	return {
		attributes,
		className: '',
		classList: {
			add(...names) {
				names.forEach((name) => classes.add(name));
			},
			remove(...names) {
				names.forEach((name) => classes.delete(name));
			},
			toggle(name, enabled) {
				if (enabled) {
					classes.add(name);
				} else {
					classes.delete(name);
				}
			},
			contains(name) {
				return classes.has(name);
			},
		},
		disabled: true,
		hidden: false,
		textContent: '',
		hasAttribute(name) {
			return attributes.has(name);
		},
		getAttribute(name) {
			return attributes.get(name) ?? null;
		},
		removeAttribute(name) {
			attributes.delete(name);
		},
		setAttribute(name, value) {
			attributes.set(name, String(value));
		},
	};
}

function rowFixture(id, state = 'queued', packageSource = 'branch') {
	const reference = id.toString(16).padStart(32, '0');
	const row = element({
		'data-attempt-id': String(id),
		'data-attempt-reference': reference,
		'data-attempt-state': state,
		'data-package-source': packageSource,
	});
	function badgeHost(className = '') {
		const host = element({ 'data-ran-booster-badge': '' });
		host.className = className;
		return host;
	}
	const badge = badgeHost();
	const button = element({
		'data-idle-label': 'Reinstall plugin',
		'data-update-can-run': '1',
	});
	const label = element();
	const message = element({
		'aria-live': 'polite',
		'data-ran-booster-update-message': '',
	});
	const messageUpdates = [];
	let messageText = '';
	Object.defineProperty(message, 'textContent', {
		get: () => messageText,
		set(value) {
			messageText = value;
			messageUpdates.push(value);
		},
	});
	const activityState = badgeHost(
		'ran-booster-deployment-state ran-booster-deployment-state--queued'
	);
	const statusLine = element();
	const pausedStatus = element();
	pausedStatus.hidden = true;
	const children = new Map([
		[
			'.ran-booster-package-row__status-line:not([data-ran-booster-paused-status])',
			statusLine,
		],
		['[data-ran-booster-paused-status]', pausedStatus],
		['[data-ran-booster-activity-badge]', badge],
		['[data-ran-booster-update-button]', button],
		['[data-ran-booster-update-label]', label],
		['[data-ran-booster-update-message]', message],
	]);

	row.querySelector = (selector) => children.get(selector) ?? null;
	row.nextElementSibling = {
		querySelector(selector) {
			return selector === '[data-ran-booster-activity-state]'
				? activityState
				: null;
		},
	};

	return {
		activityState,
		badge,
		button,
		label,
		message,
		messageUpdates,
		pausedStatus,
		reference,
		row,
		statusLine,
	};
}

function environment(rows, responses) {
	const timers = [];
	const events = [];
	const speech = [];
	const requests = [];
	let request = 0;
	const summary = element({
		'data-queued': String(rows.length),
		'data-skipped': '0',
	});
	const summaryMessage = element();
	const noticeUpdates = [];
	const intents = [];
	summary.dispatchEvent = (event) =>
		noticeUpdates.push({
			type: event.type,
			bubbles: event.bubbles,
			intent: summary.getAttribute('data-ran-booster-ui-notice-intent'),
			text: summaryMessage.textContent,
		});
	summary.querySelector = (selector) =>
		selector === '[data-ran-booster-update-summary-message]'
			? summaryMessage
			: null;
	const settings = {
		action: 'ran_booster_package_update_progress',
		ajaxUrl: '/wp-admin/admin-ajax.php',
		interval: 1000,
		maxPolls: 10,
		nonce: 'nonce',
	};
	const document = {
		dispatchEvent(event) {
			events.push(event);
		},
		hidden: false,
		querySelector(selector) {
			if (selector === '[data-ran-booster-bulk-form]') {
				return {
					getAttribute() {
						return 'plugin';
					},
				};
			}
			if (selector === '[data-ran-booster-update-summary]') {
				return summary;
			}
			return null;
		},
		querySelectorAll(selector) {
			return selector ===
				'[data-ran-booster-package-progress][data-package-source="branch"]'
				? rows
						.filter(
							(item) =>
								item.row.getAttribute('data-package-source') ===
								'branch'
						)
						.map((item) => item.row)
				: [];
		},
	};
	const window = {
		wp: { a11y: { speak: (...args) => speech.push(args) } },
		CustomEvent: class {
			constructor(type, options) {
				this.detail = options.detail;
				this.bubbles = options.bubbles;
				this.type = type;
			}
		},
		URLSearchParams,
		ranBoosterBadge: {
			update(badge, label, intent) {
				if (typeof label === 'string') {
					badge.textContent = label;
				}
				badge.setAttribute('data-ran-booster-badge-intent', intent);
				badge.updates = (badge.updates ?? 0) + 1;
			},
		},
		ranBoosterNotice: {
			setIntent(host, intent) {
				host.classList.remove(
					'notice-error',
					'notice-success',
					'notice-warning'
				);
				host.classList.add('notice-' + intent);
				host.setAttribute('data-ran-booster-ui-notice-intent', intent);
				intents.push({
					intent,
					text: summaryMessage.textContent,
				});
				return true;
			},
		},
		ranBoosterPackageProgress: settings,
		setTimeout(callback) {
			timers.push(callback);
		},
		async fetch(_url, options) {
			const body = new URLSearchParams(options.body);
			requests.push(body);
			const response = responses[request++];
			if (typeof response === 'function') {
				return response(body);
			}
			if (response instanceof Error) {
				throw response;
			}
			const items = {};
			rows.forEach((item) => {
				const value =
					typeof response === 'string'
						? response
						: response[item.row.getAttribute('data-attempt-id')];
				items[item.row.getAttribute('data-attempt-id')] = {
					attempt_id: Number(
						item.row.getAttribute('data-attempt-id')
					),
					reference: item.reference,
					...(typeof value === 'string' ? { state: value } : value),
				};
			});

			return {
				ok: true,
				async json() {
					return { data: { items }, success: true };
				},
			};
		},
	};

	return {
		document,
		events,
		speech,
		requests,
		noticeUpdates,
		intents,
		summary,
		summaryMessage,
		timers,
		window,
	};
}

test('only a correlated terminal success updates the native live region once', async () => {
	const template = fs.readFileSync(
		new URL('../../views/packages/index.php', import.meta.url),
		'utf8'
	);
	assert.match(
		template,
		/<span class="screen-reader-text" aria-live="polite" data-ran-booster-update-message><\/span>/
	);
	const success = rowFixture(81);
	const failure = rowFixture(82);
	const response = (reference, successState, failureState) => ({
		ok: true,
		async json() {
			return {
				success: true,
				data: {
					items: {
						81: { attempt_id: 81, reference, state: successState },
						82: {
							attempt_id: 82,
							reference: failure.reference,
							state: failureState,
						},
					},
				},
			};
		},
	});
	const fixture = environment(
		[success, failure],
		[
			() => response('0'.repeat(32), 'succeeded', 'running'),
			() => response(success.reference, 'succeeded', 'running'),
			() => response(success.reference, 'succeeded', 'failed'),
		]
	);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
		assert.deepEqual(fixture.speech, []);
		assert.deepEqual(success.messageUpdates, []);
		assert.equal(success.message.getAttribute('aria-live'), 'polite');
		await runTimer(fixture.timers);
		assert.deepEqual(success.messageUpdates, ['Package reinstalled.']);
		await runTimer(fixture.timers);
		assert.deepEqual(fixture.speech, []);
		assert.deepEqual(success.messageUpdates, ['Package reinstalled.']);
		assert.equal(success.message.textContent, 'Package reinstalled.');
		assert.equal(
			failure.message.textContent,
			'Package reinstall failed. Review deployment activity.'
		);
		assert.equal(fixture.events.length, 1);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

async function runTimer(timers) {
	const callback = timers.shift();
	assert.ok(callback, 'A status poll must be scheduled.');
	await callback();
}

test('published-release rows are excluded from branch activity polling', () => {
	const row = rowFixture(6, 'running', 'release_asset');
	const fixture = environment([row], ['succeeded']);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;

	try {
		loadFunction('initPackageUpdateProgress')();

		assert.equal(fixture.timers.length, 0);
		assert.equal(row.badge.textContent, '');
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('running update becomes a visible success and restores its button', async () => {
	const row = rowFixture(7);
	const fixture = environment([row], ['running', 'succeeded']);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;

	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);

		assert.equal(row.button.disabled, true);
		assert.equal(row.button.getAttribute('aria-busy'), 'true');
		assert.equal(row.button.getAttribute('aria-disabled'), 'true');
		assert.equal(
			row.button.classList.contains('ran-booster-update-is-active'),
			true
		);
		assert.equal(row.label.textContent, 'Reinstall in progress…');
		assert.equal(row.badge.textContent, 'Deployment: Running');
		assert.equal(
			fixture.summaryMessage.textContent,
			'Booster reinstalls are in progress. Queued: 0. Reinstalling: 1. Skipped: 0.'
		);

		await runTimer(fixture.timers);

		assert.equal(row.button.disabled, false);
		assert.equal(row.button.getAttribute('aria-busy'), null);
		assert.equal(row.button.getAttribute('aria-disabled'), null);
		assert.equal(
			row.button.classList.contains('ran-booster-update-is-active'),
			false
		);
		assert.equal(row.label.textContent, 'Reinstall plugin');
		assert.equal(
			row.badge.getAttribute('data-ran-booster-badge-intent'),
			'stable'
		);
		assert.equal(row.badge.textContent, 'Deployment: Succeeded');
		assert.equal(row.message.textContent, 'Package reinstalled.');
		assert.equal(
			fixture.summaryMessage.textContent,
			'Booster reinstalls have finished. Review the package statuses below. Skipped: 0.'
		);
		assert.equal(
			fixture.summary.classList.contains('notice-success'),
			true
		);
		assert.equal(fixture.timers.length, 0);
		assert.equal(fixture.events.length, 1);
		assert.equal(
			fixture.events[0].type,
			'ran-booster:admin-mutation-success'
		);
		assert.deepEqual(fixture.events[0].detail, {
			message: 'Package reinstalled.',
		});
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('unknown poll state leaves badge and attempt unchanged', async () => {
	const row = rowFixture(70);
	const fixture = environment([row], ['unknown']);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
		assert.equal(row.row.getAttribute('data-attempt-state'), 'queued');
		assert.equal(row.badge.updates, undefined);
		assert.equal(row.activityState.updates, undefined);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('updates change the badges in place across repeated states', async () => {
	const row = rowFixture(71);
	const fixture = environment([row], ['running', 'running', 'failed']);
	row.badge.hidden = true;
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
		await runTimer(fixture.timers);
		assert.equal(row.badge.hidden, false);
		assert.equal(
			row.badge.getAttribute('data-ran-booster-badge-intent'),
			'informational'
		);
		assert.equal(row.badge.textContent, 'Deployment: Running');
		assert.equal(row.badge.updates, 2);
		await runTimer(fixture.timers);
		assert.equal(row.activityState.textContent, 'Failed');
		assert.equal(
			row.activityState.className,
			'ran-booster-deployment-state ran-booster-deployment-state--failed'
		);
		assert.equal(
			row.activityState.getAttribute('data-ran-booster-badge-intent'),
			'high'
		);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('higher-priority status without activity hook remains untouched', async () => {
	const row = rowFixture(72);
	const originalQuery = row.row.querySelector;
	row.row.querySelector = (selector) =>
		selector === '[data-ran-booster-activity-badge]'
			? null
			: originalQuery(selector);
	row.badge.textContent = 'Git provider unavailable';
	const fixture = environment([row], ['failed']);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
		assert.equal(row.badge.textContent, 'Git provider unavailable');
		assert.equal(row.badge.updates, undefined);
		assert.equal(row.activityState.textContent, 'Failed');
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('failure is retryable while needs-attention remains blocked', async () => {
	const failed = rowFixture(8);
	const attention = rowFixture(9);
	const fixture = environment(
		[failed, attention],
		[{ 8: 'failed', 9: 'needs_attention' }]
	);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;

	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);

		assert.equal(failed.button.disabled, false);
		assert.equal(
			failed.message.textContent,
			'Package reinstall failed. Review deployment activity.'
		);
		assert.equal(attention.button.disabled, true);
		assert.equal(attention.label.textContent, 'Needs attention');
		assert.equal(
			attention.message.textContent,
			'Package reinstall needs attention. Review deployment activity before retrying.'
		);
		assert.equal(
			fixture.summary.classList.contains('notice-warning'),
			true
		);
		assert.equal(fixture.timers.length, 0);
		assert.equal(fixture.events.length, 0);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

// A row as the view renders it mid-reinstall: the bubble gives the in-progress reason.
function reinstallingRow(id, canRun, settledReason, formFields = {}) {
	const row = rowFixture(id, 'running');
	const bubble = element();
	bubble.id = `ran-booster-reinstall-reason-${id}`;
	bubble.hidden = true;
	bubble.textContent = 'A reinstall is already in progress.';
	const wrapper = element({ 'data-ran-booster-reason-tooltip': '' });
	wrapper.querySelector = (selector) =>
		selector === '[role="tooltip"]' ? bubble : null;
	Object.entries({
		'aria-busy': 'true',
		'aria-describedby': bubble.id,
		'aria-disabled': 'true',
		'data-ran-booster-settled-reason': settledReason,
		'data-update-can-run': canRun,
		title: bubble.textContent,
	}).forEach(([name, value]) => row.button.setAttribute(name, value));
	const form = {
		querySelector(selector) {
			const name = selector.match(
				/^input\[name="ran_booster\[(\w+)\]"\]$/
			)?.[1];
			return name in formFields ? { value: formFields[name] } : null;
		},
	};
	row.button.closest = (selector) =>
		({ '.ran-booster-reason-tooltip': wrapper, form })[selector] ?? null;

	return { ...row, bubble, wrapper };
}

for (const guarded of [true, false]) {
	test(`a finished reinstall that stays disabled restores its reason (tooltip guard ${guarded ? 'ready' : 'absent'})`, async () => {
		const cases = [
			[21, '0', 'succeeded', 'Restore the Git provider.'],
			[22, '0', 'failed', 'Set Updates to Manual or Automatic.'],
			[23, '0', 'skipped', 'Restore the repository credential.'],
			[24, '1', 'needs_attention', 'Review the prior deployment.'],
		];
		const rows = cases.map(([id, canRun, , reason]) =>
			reinstallingRow(id, canRun, reason)
		);
		const fixture = environment(rows, [
			Object.fromEntries(cases.map(([id, , state]) => [id, state])),
		]);
		fixture.window.ranBoosterReasonTooltipInitialized = guarded;
		globalThis.document = fixture.document;
		globalThis.window = fixture.window;

		try {
			loadFunction('initPackageUpdateProgress')();
			await runTimer(fixture.timers);

			rows.forEach((row, index) => {
				const reason = cases[index][3];
				assert.equal(row.button.getAttribute('aria-busy'), null);
				assert.equal(row.button.getAttribute('aria-disabled'), 'true');
				assert.equal(
					row.button.getAttribute('aria-describedby'),
					row.bubble.id
				);
				assert.equal(row.bubble.textContent, reason);
				assert.equal(
					row.wrapper.hasAttribute('data-ran-booster-reason-tooltip'),
					true
				);
				// The guard keeps the button focusable; without it native disabled and title carry the reason.
				assert.equal(row.button.disabled, !guarded);
				assert.equal(
					row.button.getAttribute('title'),
					guarded ? null : reason
				);
			});
		} finally {
			delete globalThis.document;
			delete globalThis.window;
		}
	});
}

test('a finished reinstall that is enabled again drops the in-progress reason', async () => {
	const row = reinstallingRow(25, '1', 'Review the prior deployment.');
	const fixture = environment([row], ['succeeded']);
	fixture.window.ranBoosterReasonTooltipInitialized = true;
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;

	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);

		assert.equal(row.button.disabled, false);
		assert.equal(row.button.getAttribute('aria-disabled'), null);
		assert.equal(row.button.getAttribute('aria-describedby'), null);
		assert.equal(row.button.getAttribute('title'), null);
		assert.equal(
			row.wrapper.hasAttribute('data-ran-booster-reason-tooltip'),
			false
		);
		assert.equal(row.bubble.hidden, true);
		assert.equal(row.bubble.textContent, '');
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

async function settleRow(row, item) {
	const fixture = environment(
		[row],
		[{ [row.row.getAttribute('data-attempt-id')]: item }]
	);
	fixture.window.ranBoosterReasonTooltipInitialized = true;
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;

	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
}

const reviewReason = 'Review the prior deployment.';

for (const [change, state, reason] of [
	['the provider became unavailable', 'failed', 'Restore the Git provider.'],
	[
		'updates were turned off',
		'succeeded',
		'Set Updates to Manual or Automatic.',
	],
]) {
	test(`a row that loaded runnable is blocked when ${change} during the run`, async () => {
		const row = reinstallingRow(26, '1', reviewReason);

		await settleRow(row, { state, can_run: false, settled_reason: reason });

		assert.equal(row.button.getAttribute('data-update-can-run'), '0');
		assert.equal(row.button.getAttribute('aria-disabled'), 'true');
		assert.equal(
			row.button.getAttribute('aria-describedby'),
			row.bubble.id
		);
		assert.equal(row.bubble.textContent, reason);
		assert.equal(
			row.wrapper.hasAttribute('data-ran-booster-reason-tooltip'),
			true
		);
		assert.equal(row.button.disabled, false);
	});
}

const reloadReason = 'This package changed. Reload the page.';

function saved(overrides = {}) {
	return {
		expected_credential_id: '',
		expected_deployment_policy: 'manual',
		expected_source_revision: '1',
		...overrides,
	};
}

test('a row that loaded blocked is enabled when the provider returns during the run', async () => {
	const row = reinstallingRow(27, '0', 'Restore the Git provider.', saved());

	await settleRow(row, {
		state: 'succeeded',
		can_run: true,
		settled_reason: '',
		expected: saved(),
		reload_reason: reloadReason,
	});

	assert.equal(row.button.getAttribute('data-update-can-run'), '1');
	assert.equal(row.button.disabled, false);
	assert.equal(row.button.getAttribute('aria-disabled'), null);
	assert.equal(row.button.getAttribute('aria-describedby'), null);
	assert.equal(row.button.getAttribute('title'), null);
	assert.equal(row.bubble.textContent, '');
	assert.equal(
		row.wrapper.hasAttribute('data-ran-booster-reason-tooltip'),
		false
	);
});

for (const [change, loaded, current] of [
	[
		'updates went from Disabled to Manual',
		saved({ expected_deployment_policy: 'disabled' }),
		saved(),
	],
	[
		'another credential was saved',
		saved(),
		saved({ expected_credential_id: 'profile_2' }),
	],
	[
		'the source revision moved on',
		saved(),
		saved({ expected_source_revision: '3' }),
	],
	['the form lacks a saved field', {}, saved()],
]) {
	test(`a form the server would refuse stays blocked when ${change}`, async () => {
		const row = reinstallingRow(29, '0', 'Set Updates to Manual.', loaded);

		await settleRow(row, {
			state: 'succeeded',
			can_run: true,
			settled_reason: '',
			expected: current,
			reload_reason: reloadReason,
		});

		assert.equal(row.button.getAttribute('data-update-can-run'), '0');
		assert.equal(row.button.getAttribute('aria-disabled'), 'true');
		assert.equal(
			row.button.getAttribute('aria-describedby'),
			row.bubble.id
		);
		assert.equal(row.bubble.textContent, reloadReason);
	});
}

test('a runnable row stays blocked when its eligibility could not be read', async () => {
	const reason = 'Could not confirm package status. Reload the page.';
	const row = reinstallingRow(32, '1', reviewReason, saved());

	await settleRow(row, {
		state: 'succeeded',
		can_run: false,
		settled_reason: reason,
	});

	assert.equal(row.button.getAttribute('data-update-can-run'), '0');
	assert.equal(row.button.getAttribute('aria-disabled'), 'true');
	assert.equal(row.button.getAttribute('aria-describedby'), row.bubble.id);
	assert.equal(row.bubble.textContent, reason);
	assert.equal(row.message.textContent, 'Package reinstalled.');
});

test('a stale form keeps the server reason while the package is still blocked', async () => {
	const row = reinstallingRow(30, '1', reviewReason, saved());

	await settleRow(row, {
		state: 'succeeded',
		can_run: false,
		settled_reason: 'A reinstall is already in progress.',
		expected: saved({ expected_deployment_policy: 'automatic' }),
		reload_reason: reloadReason,
	});

	assert.equal(row.button.getAttribute('aria-disabled'), 'true');
	assert.equal(row.bubble.textContent, 'A reinstall is already in progress.');
});

for (const [resolution, canRun, label] of [
	['is resolved before the poll sees it', true, 'Reinstall plugin'],
	['is still unresolved', false, 'Needs attention'],
]) {
	test(`a needs-attention run that ${resolution} follows current eligibility`, async () => {
		const row = reinstallingRow(31, '1', reviewReason, saved());

		await settleRow(row, {
			state: 'needs_attention',
			can_run: canRun,
			settled_reason: canRun ? '' : reviewReason,
			expected: saved(),
			reload_reason: reloadReason,
		});

		assert.equal(
			row.button.getAttribute('aria-disabled'),
			canRun ? null : 'true'
		);
		assert.equal(row.label.textContent, label);
		assert.equal(
			row.message.textContent,
			'Package reinstall needs attention. Review deployment activity before retrying.'
		);
	});
}

for (const [missing, initialReason, payload] of [
	['no rendered reason', null, {}],
	['an empty rendered reason', '', {}],
	[
		'an empty server reason',
		reviewReason,
		{ can_run: false, settled_reason: '' },
	],
]) {
	test(`a finished disabled row with ${missing} drops the in-progress reason`, async () => {
		const row = reinstallingRow(28, '0', initialReason ?? '');
		if (initialReason === null) {
			row.button.removeAttribute('data-ran-booster-settled-reason');
		}

		await settleRow(row, { state: 'failed', ...payload });

		assert.equal(row.button.disabled, true);
		assert.equal(row.button.getAttribute('aria-describedby'), null);
		assert.equal(row.button.getAttribute('title'), null);
		assert.equal(row.bubble.textContent, '');
		assert.equal(row.bubble.hidden, true);
		assert.equal(
			row.wrapper.hasAttribute('data-ran-booster-reason-tooltip'),
			false
		);
	});
}

test('a run the pause refused is skipped, not a failure', async () => {
	const skipped = rowFixture(11);
	const fixture = environment([skipped], [{ 11: 'skipped' }]);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;

	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);

		assert.equal(skipped.badge.hidden, true);
		assert.equal(skipped.statusLine.hidden, true);
		assert.equal(skipped.pausedStatus.hidden, false);
		assert.equal(skipped.activityState.textContent, 'Skipped');
		assert.equal(skipped.message.textContent, '');
		assert.equal(skipped.button.disabled, false);
		assert.equal(
			fixture.summary.classList.contains('notice-warning'),
			true
		);
		assert.equal(
			fixture.summaryMessage.textContent,
			'Booster reinstalls have finished. Review the package statuses below. Skipped: 1.'
		);
		assert.equal(fixture.timers.length, 0);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('repeated transport failure stops polling with an honest status', async () => {
	const row = rowFixture(10);
	const fixture = environment(
		[row],
		[new Error('offline'), new Error('offline'), new Error('offline')]
	);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;

	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
		await runTimer(fixture.timers);
		await runTimer(fixture.timers);

		assert.equal(row.button.disabled, true);
		assert.equal(
			row.message.textContent,
			'Live reinstall progress is unavailable. Refresh this page to check the latest state.'
		);
		assert.equal(fixture.timers.length, 0);
		assert.equal(fixture.events.length, 0);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('manual update leaves busy ownership to the shared runtime', () => {
	const button = element();
	const label = element();
	button.disabled = false;
	button.querySelector = (selector) =>
		selector === '[data-ran-booster-update-label]' ? label : null;
	const markSubmitting = loadFunction(
		'markPackageUpdateSubmitting',
		enhancedMutationsSource
	);

	assert.equal(markSubmitting(button), true);
	assert.equal(button.disabled, false);
	assert.equal(button.getAttribute('aria-busy'), null);
	assert.equal(button.getAttribute('aria-disabled'), null);
	assert.equal(
		button.classList.contains('ran-booster-update-is-active'),
		false
	);
	assert.equal(label.textContent, '');
	assert.equal(markSubmitting(button), true);
});

test('branch reinstall opens AlertDialog with title, installed context, overwrite description and Reinstall action', () => {
	const button = element({
		'data-reinstall-confirm-title': 'Reinstall from main?',
		'data-reinstall-confirm-context': 'Installed: main @ a1b2c3d',
		'data-reinstall-confirm-action': 'Reinstall',
		'data-reinstall-confirm-message':
			'Reinstalling replaces the files with the latest commit and overwrites local changes.',
	});
	const dialogs = [];
	let confirmed = 0;
	globalThis.window = {
		ranBoosterOpenDialog: {
			confirm(trigger, title, description, onConfirm, onCancel, options) {
				dialogs.push({
					trigger,
					title,
					description,
					onConfirm,
					onCancel,
					options,
				});
				return true;
			},
		},
		confirm() {
			throw new Error(
				'window.confirm must not run when AlertDialog opens'
			);
		},
	};

	try {
		const confirmReinstall = loadFunction(
			'confirmPackageReinstall',
			enhancedMutationsSource
		);

		assert.equal(
			confirmReinstall(button, () => {
				confirmed += 1;
			}),
			'dialog'
		);
		assert.equal(dialogs.length, 1);
		assert.equal(dialogs[0].trigger, button);
		assert.equal(dialogs[0].title, 'Reinstall from main?');
		assert.equal(
			dialogs[0].description,
			'Reinstalling replaces the files with the latest commit and overwrites local changes.'
		);
		assert.deepEqual(dialogs[0].options, {
			context: 'Installed: main @ a1b2c3d',
			confirmButtonText: 'Reinstall',
		});

		dialogs[0].onCancel();
		assert.equal(confirmed, 0);
		dialogs[0].onConfirm();
		assert.equal(confirmed, 1);
	} finally {
		delete globalThis.window;
	}
});

test('branch reinstall falls back to window.confirm with title and description when AlertDialog is unavailable', () => {
	const button = element({
		'data-reinstall-confirm-title': 'Reinstall Example Plugin?',
		'data-reinstall-confirm-context': 'main · not deployed by Booster yet',
		'data-reinstall-confirm-action': 'Reinstall',
		'data-reinstall-confirm-message':
			'Reinstalling replaces the files with the latest commit and overwrites local changes.',
	});
	const messages = [];
	globalThis.window = {
		ranBoosterOpenDialog: {
			confirm: () => false,
		},
		confirm(message) {
			messages.push(message);
			return false;
		},
	};

	try {
		const confirmReinstall = loadFunction(
			'confirmPackageReinstall',
			enhancedMutationsSource
		);

		assert.equal(confirmReinstall(button), 'cancel');
		assert.deepEqual(messages, [
			'Reinstall Example Plugin?\n\nmain · not deployed by Booster yet\n\nReinstalling replaces the files with the latest commit and overwrites local changes.',
		]);
	} finally {
		delete globalThis.window;
	}
});

test('package-page reinstall reads live edited branch input so dirty branch names are truthful', () => {
	const branchInput = { value: 'main', defaultValue: 'main' };
	const button = element({
		'data-ran-booster-settings-reinstall': '',
		'data-reinstall-confirm-title': 'Reinstall from main?',
		'data-reinstall-confirm-context': 'Installed: main @ a1b2c3d',
		'data-reinstall-confirm-action': 'Reinstall',
		'data-reinstall-confirm-message':
			'Reinstalling replaces the files with the latest commit and overwrites local changes.',
	});
	button.hasAttribute = (name) =>
		name === 'data-ran-booster-settings-reinstall';
	button.ownerDocument = {
		querySelector: (selector) =>
			selector === '#ran-booster-repository-branch' ? branchInput : null,
	};
	const dialogs = [];
	globalThis.window = {
		ranBoosterOpenDialog: {
			confirm(
				_trigger,
				title,
				description,
				_onConfirm,
				_onCancel,
				options
			) {
				dialogs.push({ title, description, options });
				return true;
			},
		},
	};

	try {
		const confirmReinstall = loadFunction(
			'confirmPackageReinstall',
			enhancedMutationsSource
		);

		assert.equal(confirmReinstall(button), 'dialog');
		assert.equal(dialogs[0].title, 'Reinstall from main?');
		assert.equal(dialogs[0].options.context, 'Installed: main @ a1b2c3d');

		branchInput.value = '  develop  ';
		assert.equal(confirmReinstall(button), 'dialog');
		assert.equal(dialogs[1].title, 'Reinstall from develop?');
		assert.equal(dialogs[1].options.context, '');

		branchInput.value = '   ';
		assert.equal(confirmReinstall(button), 'dialog');
		assert.equal(dialogs[2].title, 'Reinstall from the default branch?');
		assert.equal(dialogs[2].options.context, '');
	} finally {
		delete globalThis.window;
	}
});

test('capture-phase reinstall click handler blocks HTMX on cancel, resumes once on confirm, and skips stale or busy buttons', () => {
	const dialogs = [];
	globalThis.window = {
		ranBoosterOpenDialog: {
			confirm(trigger, title, description, onConfirm, onCancel, options) {
				dialogs.push({
					trigger,
					title,
					description,
					onConfirm,
					onCancel,
					options,
				});
				return true;
			},
		},
	};

	try {
		const confirmPackageReinstall = loadFunction(
			'confirmPackageReinstall',
			enhancedMutationsSource
		);
		const markPackageUpdateSubmitting = loadFunction(
			'markPackageUpdateSubmitting',
			enhancedMutationsSource
		);
		const signature = '\tfunction handlePackageReinstallClick(';
		const start = enhancedMutationsSource.indexOf(signature);
		let depth = 0;
		let end = -1;
		for (
			let index = enhancedMutationsSource.indexOf('{', start);
			index < enhancedMutationsSource.length;
			index++
		) {
			if (enhancedMutationsSource[index] === '{') {
				depth += 1;
			} else if (enhancedMutationsSource[index] === '}') {
				depth -= 1;
				if (depth === 0) {
					end = index + 1;
					break;
				}
			}
		}
		const handleClick = Function(
			'confirmPackageReinstall',
			'markPackageUpdateSubmitting',
			`"use strict"; return (${enhancedMutationsSource.slice(start, end)});`
		)(confirmPackageReinstall, markPackageUpdateSubmitting);

		const button = element({
			'data-reinstall-confirm-title': 'Reinstall from main?',
			'data-reinstall-confirm-context': 'Installed: main @ a1b2c3d',
			'data-reinstall-confirm-action': 'Reinstall',
			'data-reinstall-confirm-message':
				'Reinstalling replaces the files with the latest commit and overwrites local changes.',
		});
		button.isConnected = true;
		button.disabled = false;
		button.blur = () => {};
		button.closest = (selector) =>
			selector === '.button-update-package' ? button : null;

		let htmxFires = 0;
		const dispatchClick = () => {
			const event = {
				target: button,
				prevented: false,
				stopped: false,
				preventDefault() {
					this.prevented = true;
				},
				stopPropagation() {
					this.stopped = true;
				},
			};
			handleClick(event);
			if (!event.stopped) {
				htmxFires += 1;
			}
			return event;
		};
		button.click = () => {
			dispatchClick();
		};

		const first = dispatchClick();
		assert.equal(first.prevented, true);
		assert.equal(first.stopped, true);
		assert.equal(htmxFires, 0);
		assert.equal(dialogs.length, 1);

		dialogs[0].onCancel();
		assert.equal(htmxFires, 0);

		dialogs[0].onConfirm();
		assert.equal(htmxFires, 1);
		assert.equal(dialogs.length, 1);

		// A subsequent real click must confirm again.
		const second = dispatchClick();
		assert.equal(second.prevented, true);
		assert.equal(second.stopped, true);
		assert.equal(dialogs.length, 2);

		// A disconnected button on stale confirm must not fire.
		button.isConnected = false;
		dialogs[1].onConfirm();
		assert.equal(htmxFires, 1);

		// An aria-busy button is blocked without opening a dialog.
		button.isConnected = true;
		button.setAttribute('aria-busy', 'true');
		const busy = dispatchClick();
		assert.equal(busy.prevented, true);
		assert.equal(busy.stopped, true);
		assert.equal(dialogs.length, 2);
	} finally {
		delete globalThis.window;
	}
});

function boundedProgressResponse(body, state = 'succeeded') {
	const references = Array.from(body.entries()).filter(([key]) =>
		key.startsWith('attempts[')
	);
	const items = Object.fromEntries(
		references.map(([key, reference]) => {
			const id = key.slice(9, -1);
			return [id, { attempt_id: Number(id), reference, state }];
		})
	);
	return {
		ok: references.length <= 20,
		async json() {
			return { success: references.length <= 20, data: { items } };
		},
	};
}

for (const count of [20, 21, 50]) {
	test(`progress polling covers ${count} rows in requests of at most 20`, async () => {
		const rows = Array.from({ length: count }, (_, i) => rowFixture(i + 1));
		const fixture = environment(
			rows,
			Array(3).fill(boundedProgressResponse)
		);
		globalThis.document = fixture.document;
		globalThis.window = fixture.window;
		try {
			loadFunction('initPackageUpdateProgress')();
			await runTimer(fixture.timers);
			const requested = fixture.requests.flatMap((body) =>
				Array.from(body.keys()).filter((key) =>
					key.startsWith('attempts[')
				)
			);
			assert.deepEqual(
				requested,
				rows.map((_, i) => `attempts[${i + 1}]`)
			);
			assert.ok(fixture.requests.every((body) => body.size - 3 <= 20));
			assert.equal(fixture.events.length, count);
			assert.equal(fixture.timers.length, 0);
		} finally {
			delete globalThis.document;
			delete globalThis.window;
		}
	});
}

test('a later chunk failure retains earlier success and stops before remaining chunks', async () => {
	const rows = Array.from({ length: 50 }, (_, i) => rowFixture(i + 1));
	const fixture = environment(rows, [
		boundedProgressResponse,
		new Error('offline'),
		new Error('offline'),
		new Error('offline'),
	]);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		for (let i = 0; i < 3; i++) {
			await runTimer(fixture.timers);
		}
		assert.equal(fixture.requests.length, 4);
		assert.ok(
			fixture.requests
				.slice(1)
				.every(
					(body) =>
						body.has('attempts[21]') && !body.has('attempts[41]')
				)
		);
		assert.equal(fixture.events.length, 20);
		assert.ok(
			rows
				.slice(0, 20)
				.every(
					(row) => row.message.textContent === 'Package reinstalled.'
				)
		);
		assert.ok(
			rows
				.slice(20)
				.every(
					(row) =>
						row.message.textContent ===
							'Live reinstall progress is unavailable. Refresh this page to check the latest state.' &&
						row.button.disabled
				)
		);
		assert.equal(
			fixture.summary.classList.contains('notice-warning'),
			true
		);
		assert.equal(fixture.timers.length, 0);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('pending successful chunks do not reset repeated later-chunk failures', async () => {
	const rows = Array.from({ length: 21 }, (_, i) => rowFixture(i + 1));
	const pending = (body) => boundedProgressResponse(body, 'running');
	const unavailable = () => ({
		ok: false,
		json: async () => ({ success: false }),
	});
	const fixture = environment(rows, [
		pending,
		unavailable,
		pending,
		unavailable,
		pending,
		unavailable,
	]);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		for (let i = 0; i < 3; i++) {
			await runTimer(fixture.timers);
		}
		assert.equal(fixture.requests.length, 6);
		assert.equal(fixture.events.length, 0);
		assert.equal(fixture.timers.length, 0);
		assert.ok(
			rows.every(
				(row) =>
					row.message.textContent ===
					'Live reinstall progress is unavailable. Refresh this page to check the latest state.'
			)
		);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('hidden time consumes no poll budget and one visible poll covers every chunk', async () => {
	const rows = Array.from({ length: 50 }, (_, i) => rowFixture(i + 1));
	const pending = (body) => boundedProgressResponse(body, 'running');
	const fixture = environment(rows, Array(3).fill(pending));
	fixture.window.ranBoosterPackageProgress.maxPolls = 1;
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		fixture.document.hidden = true;
		await runTimer(fixture.timers);
		assert.equal(fixture.requests.length, 0);
		fixture.document.hidden = false;
		await runTimer(fixture.timers);
		assert.equal(fixture.requests.length, 3);
		assert.equal(fixture.timers.length, 0);
		assert.equal(fixture.events.length, 0);
		assert.ok(
			rows.every(
				(row) =>
					row.message.textContent ===
					'Live reinstall progress is unavailable. Refresh this page to check the latest state.'
			)
		);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('chunk responses cannot complete a row with a different correlation reference', async () => {
	const rows = Array.from({ length: 21 }, (_, i) => rowFixture(i + 1));
	const mismatched = (body) => {
		const result = boundedProgressResponse(body);
		const json = result.json;
		result.json = async () => {
			const payload = await json();
			Object.values(payload.data.items).forEach((item) => {
				item.reference = 'f'.repeat(32);
			});
			return payload;
		};
		return result;
	};
	const fixture = environment(rows, [
		boundedProgressResponse,
		mismatched,
		boundedProgressResponse,
	]);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
		assert.equal(fixture.events.length, 20);
		assert.equal(rows[20].row.getAttribute('data-attempt-state'), 'queued');
		await runTimer(fixture.timers);
		assert.equal(fixture.events.length, 21);
		assert.equal(fixture.requests[2].size - 3, 1);
		assert.equal(fixture.timers.length, 0);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

for (const [terminal, skipped, intent] of [
	['succeeded', 0, 'success'],
	['succeeded', 1, 'warning'],
	['failed', 0, 'warning'],
	['needs_attention', 0, 'warning'],
]) {
	test(`progress Notice publishes ${intent} for ${terminal} with ${skipped} skipped`, async () => {
		const row = rowFixture(91);
		const fixture = environment([row], [terminal]);
		fixture.summary.setAttribute('data-skipped', String(skipped));
		Object.defineProperty(fixture.summary, 'textContent', {
			set() {
				throw new Error('Retain the Notice content.');
			},
		});
		globalThis.document = fixture.document;
		globalThis.window = fixture.window;
		try {
			loadFunction('initPackageUpdateProgress')();
			assert.equal(fixture.intents.at(-1).intent, 'warning');
			await runTimer(fixture.timers);
			// The helper redraws the static Notice before the text changes.
			assert.equal(fixture.intents.at(-1).intent, intent);
			assert.equal(
				fixture.summaryMessage.textContent,
				`Booster reinstalls have finished. Review the package statuses below. Skipped: ${skipped}.`
			);
			assert.deepEqual(fixture.noticeUpdates, []);
			assert.equal(
				fixture.summary.classList.contains('notice-' + intent),
				true
			);
			assert.equal(
				fixture.events.length,
				terminal === 'succeeded' ? 1 : 0
			);
		} finally {
			delete globalThis.document;
			delete globalThis.window;
		}
	});
}

test('re-initializing cancels prior polling timers, aborts in-flight fetches, and ignores disconnected rows', async () => {
	const firstRow = rowFixture(101);
	const secondRow = rowFixture(102);
	const cleared = [];
	const signals = [];
	let nextTimerId = 1;
	const scheduled = new Map();
	let resolveFirstFetch;

	const firstFixture = environment(
		[firstRow],
		[
			() =>
				new Promise((resolve) => {
					resolveFirstFetch = resolve;
				}),
		]
	);
	const origFetch = firstFixture.window.fetch;
	firstFixture.window.AbortController = AbortController;
	firstFixture.window.setTimeout = (callback) => {
		const id = nextTimerId++;
		scheduled.set(id, callback);
		return id;
	};
	firstFixture.window.clearTimeout = (id) => {
		cleared.push(id);
		scheduled.delete(id);
	};
	firstFixture.window.fetch = (url, options) => {
		signals.push(options.signal);
		return origFetch(url, options);
	};

	const initPackageUpdateProgress = loadFunction('initPackageUpdateProgress');
	globalThis.document = firstFixture.document;
	globalThis.window = firstFixture.window;
	try {
		initPackageUpdateProgress();
		assert.equal(scheduled.size, 1);
		const firstTimer = scheduled.get(1);
		scheduled.delete(1);
		const inflight = firstTimer();
		assert.equal(signals.length, 1);
		assert.equal(signals[0].aborted, false);

		// A swap re-initializes with a fresh row: the previous in-flight fetch must be aborted.
		const secondFixture = environment(
			[secondRow],
			['running', 'succeeded']
		);
		const spoken = [];
		secondFixture.window.AbortController = AbortController;
		secondFixture.window.ranBoosterAnnounce = (msg) => spoken.push(msg);
		secondFixture.window.setTimeout = firstFixture.window.setTimeout;
		secondFixture.window.clearTimeout = firstFixture.window.clearTimeout;
		globalThis.document = secondFixture.document;
		globalThis.window = secondFixture.window;

		initPackageUpdateProgress();
		assert.equal(signals[0].aborted, true);
		resolveFirstFetch({
			ok: true,
			async json() {
				return { success: true, data: { items: {} } };
			},
		});
		await inflight;

		// Run poll 1 ('running') -> applies localized updatingButton label.
		const secondTimerId = Array.from(scheduled.keys())[0];
		const secondTimer = scheduled.get(secondTimerId);
		scheduled.delete(secondTimerId);
		await secondTimer();
		assert.equal(secondRow.label.textContent, 'Reinstall in progress…');

		// Run poll 2 ('succeeded') -> speaks via ranBoosterAnnounce and restores idle label.
		const thirdTimerId = Array.from(scheduled.keys())[0];
		const thirdTimer = scheduled.get(thirdTimerId);
		scheduled.delete(thirdTimerId);
		await thirdTimer();
		assert.equal(secondRow.label.textContent, 'Reinstall plugin');
		assert.deepEqual(spoken, ['Package reinstalled.']);
		assert.equal(scheduled.size, 0);

		// A disconnected row stops polling immediately without fetching.
		const detachedRow = rowFixture(103);
		const detachedFixture = environment([detachedRow], ['running']);
		detachedFixture.window.setTimeout = firstFixture.window.setTimeout;
		detachedFixture.window.clearTimeout = firstFixture.window.clearTimeout;
		globalThis.document = detachedFixture.document;
		globalThis.window = detachedFixture.window;
		initPackageUpdateProgress();
		assert.equal(scheduled.size, 1);
		detachedRow.row.isConnected = false;
		const detachedTimerId = Array.from(scheduled.keys())[0];
		const detachedTimer = scheduled.get(detachedTimerId);
		scheduled.delete(detachedTimerId);
		await detachedTimer();
		assert.equal(detachedFixture.requests.length, 0);
		assert.equal(scheduled.size, 0);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('queued poll state applies localized queuedButton label', async () => {
	const row = rowFixture(104, 'queued');
	const fixture = environment([row], ['queued', 'succeeded']);
	const spoken = [];
	fixture.window.ranBoosterAnnounce = (message) => spoken.push(message);
	globalThis.document = fixture.document;
	globalThis.window = fixture.window;
	try {
		loadFunction('initPackageUpdateProgress')();
		await runTimer(fixture.timers);
		assert.equal(row.label.textContent, 'Reinstall queued');
		await runTimer(fixture.timers);
		assert.equal(row.label.textContent, 'Reinstall plugin');
		assert.deepEqual(spoken, ['Package reinstalled.']);
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});

test('confirm message handler attaches to add-on action buttons without busy_label or update-button class', () => {
	const confirmedMessages = [];
	let confirmAnswer = false;
	globalThis.window = {
		confirm(message) {
			confirmedMessages.push(message);
			return confirmAnswer;
		},
	};

	try {
		const confirmPackageReinstall = loadFunction(
			'confirmPackageReinstall',
			enhancedMutationsSource
		);
		const markPackageUpdateSubmitting = loadFunction(
			'markPackageUpdateSubmitting',
			enhancedMutationsSource
		);
		const signature = '\tfunction handlePackageReinstallClick(';
		const start = enhancedMutationsSource.indexOf(signature);
		let depth = 0;
		let end = -1;
		for (
			let index = enhancedMutationsSource.indexOf('{', start);
			index < enhancedMutationsSource.length;
			index++
		) {
			if (enhancedMutationsSource[index] === '{') {
				depth += 1;
			} else if (enhancedMutationsSource[index] === '}') {
				depth -= 1;
				if (depth === 0) {
					end = index + 1;
					break;
				}
			}
		}
		const handleClick = Function(
			'confirmPackageReinstall',
			'markPackageUpdateSubmitting',
			`"use strict"; return (${enhancedMutationsSource.slice(start, end)});`
		)(confirmPackageReinstall, markPackageUpdateSubmitting);

		const button = element({
			'data-reinstall-confirm-message':
				'Remove this webhook from the repository?',
		});
		button.isConnected = true;
		button.disabled = false;
		button.blur = () => {};
		// Only matches button[data-reinstall-confirm-message], NOT .button-update-package.
		button.closest = (selector) =>
			selector === 'button[data-reinstall-confirm-message]'
				? button
				: null;

		const dispatch = () => {
			const event = {
				target: button,
				detail: 1,
				prevented: false,
				stopped: false,
				preventDefault() {
					this.prevented = true;
				},
				stopPropagation() {
					this.stopped = true;
				},
			};
			handleClick(event);
			return event;
		};

		confirmAnswer = false;
		const cancelled = dispatch();
		assert.equal(cancelled.prevented, true);
		assert.equal(cancelled.stopped, true);
		assert.deepEqual(confirmedMessages, [
			'Remove this webhook from the repository?',
		]);

		confirmAnswer = true;
		const accepted = dispatch();
		assert.equal(accepted.prevented, false);
		assert.equal(accepted.stopped, false);
		assert.deepEqual(confirmedMessages, [
			'Remove this webhook from the repository?',
			'Remove this webhook from the repository?',
		]);
	} finally {
		delete globalThis.window;
	}
});
