import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-settings.js', import.meta.url),
	'utf8'
);

function createElementNode(tagName, doc) {
	const attrs = new Map();
	const children = [];
	const node = {
		tagName: tagName.toUpperCase(),
		ownerDocument: doc,
		children,
		parentElement: null,
		textContent: '',
		setAttribute(name, value) {
			attrs.set(name, String(value));
		},
		getAttribute(name) {
			return attrs.get(name) ?? null;
		},
		hasAttribute(name) {
			return attrs.has(name);
		},
		removeAttribute(name) {
			attrs.delete(name);
		},
		appendChild(child) {
			child.parentElement = node;
			children.push(child);
			return child;
		},
		remove() {
			if (!node.parentElement) {
				return;
			}
			const idx = node.parentElement.children.indexOf(node);
			if (idx !== -1) {
				node.parentElement.children.splice(idx, 1);
			}
			node.parentElement = null;
		},
		closest(selector) {
			if (
				selector ===
					'[data-ran-booster-field-error-summary] a[href^="#"]' &&
				node.tagName === 'A' &&
				(node.getAttribute('href') || '').startsWith('#') &&
				node.parentElement?.parentElement?.hasAttribute?.(
					'data-ran-booster-field-error-summary'
				)
			) {
				return node;
			}
			return null;
		},
	};
	return node;
}

function createNumericHarness({
	values = {
		history_rows: '2000',
		history_days: '30',
		max_download_mib: '50',
	},
	initialErrors = {},
	autofocusId = null,
	collapsed = false,
	enhanced = true,
} = {}) {
	const listeners = new Map();
	const on = (name, fn) =>
		listeners.set(name, [...(listeners.get(name) || []), fn]);

	let triggerClicks = 0;
	let expanded = collapsed ? 'false' : 'true';
	const trigger = {
		getAttribute: (name) => (name === 'aria-expanded' ? expanded : null),
		click() {
			triggerClicks += 1;
			expanded = 'true';
		},
	};
	const cardHost = {
		parentElement: null,
		querySelector(selector) {
			return selector === '[role="button"]' ? trigger : null;
		},
	};

	const body = { classList: { add() {} } };
	const indicators = new Map();
	const inputs = new Map();

	const fieldDefs = [
		{
			key: 'history_rows',
			id: 'ran-booster-history-rows',
			name: 'ran_booster[preferences][history_rows]',
			errorId: 'ran-booster-history-rows-error',
			helpId: 'ran-booster-history-help',
			label: 'Maximum records',
			min: '200',
			max: '100000',
			message: 'Enter a whole number from 200 to 100,000.',
		},
		{
			key: 'history_days',
			id: 'ran-booster-history-days',
			name: 'ran_booster[preferences][history_days]',
			errorId: 'ran-booster-history-days-error',
			helpId: 'ran-booster-history-help',
			label: 'Retention days',
			min: '1',
			max: '365',
			message: 'Enter a whole number from 1 to 365.',
		},
		{
			key: 'max_download_mib',
			id: 'ran-booster-max-download-mib',
			name: 'ran_booster[preferences][max_download_mib]',
			errorId: 'ran-booster-max-download-mib-error',
			helpId: 'ran-booster-max-download-mib-help',
			label: 'Maximum repository ZIP download (MiB)',
			min: '1',
			max: '511.99999904632568359375',
			message: 'Enter a number from 1 to under 512 MiB.',
		},
	];

	const doc = {
		activeElement: body,
		body,
		addEventListener: on,
		createElement(tag) {
			return createElementNode(tag, doc);
		},
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-settings-scope]') {
				return [form];
			}
			return [];
		},
		querySelector(selector) {
			if (
				selector ===
				'[data-ran-booster-settings-scope="numeric"] input[type="number"][aria-invalid="true"][autofocus]:not(:disabled)'
			) {
				return (
					[...inputs.values()].find(
						(input) =>
							!input.disabled &&
							input.getAttribute('aria-invalid') === 'true' &&
							input.hasAttribute('autofocus')
					) || null
				);
			}
			return null;
		},
		getElementById(id) {
			if (id === region.id) {
				return region;
			}
			if (indicators.has(id)) {
				return indicators.get(id);
			}
			for (const input of inputs.values()) {
				if (input.id === id) {
					return input;
				}
			}
			return null;
		},
	};

	const primary = { textContent: '' };
	const detail = { hidden: true, textContent: '' };
	const content = {
		children: [],
		appendChild(child) {
			child.parentElement = content;
			this.children.push(child);
			return child;
		},
		querySelector(selector) {
			return selector === '[data-ran-booster-ui-notice-primary]'
				? primary
				: null;
		},
	};
	const noticeAttrs = new Map([['data-ran-booster-ui-notice', '']]);
	const notice = {
		id: 'ran-booster-general-numeric-error',
		hidden: true,
		ownerDocument: doc,
		focusCount: 0,
		hasAttribute: (name) => noticeAttrs.has(name),
		getAttribute: (name) => noticeAttrs.get(name) ?? null,
		setAttribute: (name, value) => noticeAttrs.set(name, String(value)),
		removeAttribute: (name) => noticeAttrs.delete(name),
		focus() {
			this.focusCount += 1;
			doc.activeElement = notice;
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-ui-notice-primary]') {
				return primary;
			}
			if (selector === '[data-ran-booster-ui-notice-content]') {
				return content;
			}
			return null;
		},
		querySelectorAll(selector) {
			if (selector === '[data-ran-booster-ui-notice-detail]') {
				return [detail];
			}
			if (selector === '[data-ran-booster-field-error-summary]') {
				return content.children.filter((child) =>
					child.hasAttribute('data-ran-booster-field-error-summary')
				);
			}
			if (selector === '[data-ran-booster-ui-notice-request-field]') {
				return content.children.filter((child) =>
					child.hasAttribute(
						'data-ran-booster-ui-notice-request-field'
					)
				);
			}
			return [];
		},
	};

	const status = { textContent: 'No pending numeric changes.' };
	const region = {
		id: 'ran-booster-general-numeric',
		ownerDocument: doc,
		contains: () => true,
		hasAttribute: () => false,
		querySelector(selector) {
			if (selector === '[data-ran-booster-settings-scope]') {
				return form;
			}
			if (
				selector ===
				'input[type="number"][aria-invalid="true"]:not(:disabled)'
			) {
				return (
					[...inputs.values()].find(
						(input) =>
							!input.disabled &&
							input.getAttribute('aria-invalid') === 'true'
					) || null
				);
			}
			if (selector.includes(':not([hidden])')) {
				return notice.hidden ? null : notice;
			}
			return null;
		},
	};

	const form = {
		dataset: {
			ranBoosterSettingsScope: 'numeric',
			ranBoosterConfirmed: '',
			ranBoosterBaseline: JSON.stringify([
				['ran_booster[preferences][history_rows]', '2000'],
				['ran_booster[preferences][history_days]', '30'],
				['ran_booster[preferences][max_download_mib]', '50'],
			]),
		},
		parentElement: region,
		ownerDocument: doc,
		isConnected: true,
		classList: { toggle() {} },
		hasAttribute: () => false,
		closest(selector) {
			if (
				selector === '[data-ran-booster-settings-scope]' ||
				selector === '[data-ran-booster-settings-scope="numeric"]'
			) {
				return form;
			}
			if (
				selector === '[data-ran-booster-ui-disclosure="settings-card"]'
			) {
				return cardHost;
			}
			return null;
		},
		matches: () => false,
		elements: {
			namedItem(name) {
				if (name === 'ran_booster[token]') {
					return { value: 'token-1' };
				}
				return (
					[...inputs.values()].find((item) => item.name === name) ||
					null
				);
			},
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-admin-mutation-error]') {
				return notice;
			}
			if (selector === '[data-ran-booster-unsaved]') {
				return status;
			}
			if (selector === 'input[type="number"][aria-invalid="true"]') {
				return (
					[...inputs.values()].find(
						(input) => input.getAttribute('aria-invalid') === 'true'
					) || null
				);
			}
			return null;
		},
		querySelectorAll(selector) {
			if (selector === 'input[type="number"]') {
				return [...inputs.values()];
			}
			return [];
		},
	};

	for (const def of fieldDefs) {
		const initialError = initialErrors[def.key] || null;
		const span = { textContent: initialError || '' };
		const indicator = {
			id: def.errorId,
			hidden: !initialError,
			span,
			querySelector: (selector) => (selector === 'span' ? span : null),
		};
		indicators.set(def.errorId, indicator);

		const attrs = new Map([
			['min', def.min],
			['max', def.max],
			['data-error-target', def.errorId],
			['data-error-message', def.message],
			['data-field-label', def.label],
			[
				'aria-describedby',
				initialError ? `${def.errorId} ${def.helpId}` : def.helpId,
			],
		]);
		if (initialError) {
			attrs.set('aria-invalid', 'true');
		}
		if (autofocusId === def.id) {
			attrs.set('autofocus', '');
		}

		const input = {
			id: def.id,
			name: def.name,
			value: values[def.key] ?? '',
			disabled: false,
			isConnected: true,
			validity: { badInput: false },
			ownerDocument: doc,
			form,
			focusCount: 0,
			getAttribute: (name) => attrs.get(name) ?? null,
			hasAttribute: (name) => attrs.has(name),
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			closest(selector) {
				if (
					selector === '[data-ran-booster-settings-scope]' ||
					selector === '[data-ran-booster-settings-scope="numeric"]'
				) {
					return form;
				}
				if (
					selector ===
					'[data-ran-booster-ui-disclosure="settings-card"]'
				) {
					return cardHost;
				}
				return null;
			},
			focus() {
				this.focusCount += 1;
				doc.activeElement = input;
			},
		};
		inputs.set(def.key, input);
	}

	const announcements = [];
	const window = {
		document: doc,
		location: { hash: '' },
		addEventListener() {},
		ranBoosterAnnounce(message, politeness, host) {
			announcements.push({ message, politeness, host });
		},
		...(enhanced ? { htmx: { process() {} } } : {}),
	};

	class MockFormData {
		constructor() {
			this.entries = [...inputs.values()]
				.filter((input) => !input.disabled)
				.map((input) => [input.name, input.value]);
		}
		[Symbol.iterator]() {
			return this.entries[Symbol.iterator]();
		}
	}

	vm.runInNewContext(source, {
		window,
		document: doc,
		FormData: MockFormData,
		Event: class {},
		CustomEvent: class {},
		queueMicrotask,
		setTimeout,
	});

	const fire = (name, target, extra = {}) => {
		const event = {
			target,
			defaultPrevented: false,
			stopped: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
			stopImmediatePropagation() {
				this.stopped = true;
			},
			...extra,
		};
		for (const fn of listeners.get(name) || []) {
			fn(event);
		}
		return event;
	};

	return {
		announcements,
		content,
		detail,
		doc,
		fire,
		form,
		getTriggerClicks: () => triggerClicks,
		indicators,
		inputs,
		notice,
		primary,
		region,
	};
}

test('single invalid numeric submit shows per-field ValidityIndicator, links aria-describedby, hides top notice, reveals card, and focuses input', () => {
	const h = createNumericHarness({
		values: {
			history_rows: '199',
			history_days: '30',
			max_download_mib: '50',
		},
		collapsed: true,
	});

	const submit = h.fire('submit', h.form);
	const rows = h.inputs.get('history_rows');
	const rowsIndicator = h.indicators.get('ran-booster-history-rows-error');

	assert.equal(submit.defaultPrevented, true);
	assert.equal(submit.stopped, true);
	assert.equal(rowsIndicator.hidden, false);
	assert.equal(
		rowsIndicator.span.textContent,
		'Enter a whole number from 200 to 100,000.'
	);
	assert.equal(rows.getAttribute('aria-invalid'), 'true');
	assert.equal(
		rows.getAttribute('aria-describedby'),
		'ran-booster-history-rows-error ran-booster-history-help'
	);
	assert.equal(h.notice.hidden, true);
	assert.equal(h.getTriggerClicks(), 1);
	assert.equal(h.doc.activeElement, rows);

	// Editing the invalid input clears its error while preserving the help description.
	rows.value = '500';
	h.fire('input', rows);
	assert.equal(rows.getAttribute('aria-invalid'), null);
	assert.equal(
		rows.getAttribute('aria-describedby'),
		'ran-booster-history-help'
	);
	assert.equal(rowsIndicator.hidden, true);
	assert.equal(rowsIndicator.span.textContent, '');
});

test('multiple invalid numeric inputs show per-field indicators, multi-field summary links, focus first invalid input, and clear on edit', () => {
	const h = createNumericHarness({
		values: {
			history_rows: '2000',
			history_days: '',
			max_download_mib: '512',
		},
	});
	// Also test browser badInput on a number input.
	h.inputs.get('history_days').validity.badInput = true;
	h.announcements.length = 0;

	const submit = h.fire('submit', h.form);
	const days = h.inputs.get('history_days');
	const download = h.inputs.get('max_download_mib');

	assert.equal(submit.defaultPrevented, true);
	assert.equal(h.doc.activeElement, days);
	assert.equal(days.getAttribute('aria-invalid'), 'true');
	assert.equal(download.getAttribute('aria-invalid'), 'true');
	assert.equal(
		h.indicators.get('ran-booster-history-days-error').hidden,
		false
	);
	assert.equal(
		h.indicators.get('ran-booster-max-download-mib-error').hidden,
		false
	);
	assert.equal(h.notice.hidden, false);
	assert.equal(h.notice.getAttribute('role'), null);
	assert.deepEqual(h.announcements, [
		{
			message: 'Review the highlighted fields before saving.',
			politeness: 'assertive',
			host: h.notice,
		},
	]);
	assert.equal(
		h.primary.textContent,
		'Review the highlighted fields before saving.'
	);

	const summaryList = h.content.children.find((child) =>
		child.hasAttribute('data-ran-booster-field-error-summary')
	);
	assert.ok(summaryList);
	assert.equal(summaryList.children.length, 2);
	const secondLink = summaryList.children[1].children[0];
	assert.equal(
		secondLink.getAttribute('href'),
		'#ran-booster-max-download-mib'
	);
	assert.equal(
		secondLink.textContent,
		'Maximum repository ZIP download (MiB): Enter a number from 1 to under 512 MiB.'
	);

	// Clicking a summary link moves focus to the linked field.
	const click = h.fire('click', secondLink);
	assert.equal(click.defaultPrevented, true);
	assert.equal(h.doc.activeElement, download);

	// Editing the first invalid field prunes its summary item immediately; clearing both hides the summary-only notice.
	days.validity.badInput = false;
	days.value = '30';
	h.fire('input', days);
	assert.equal(h.notice.hidden, false);
	assert.equal(summaryList.children.length, 1);
	assert.equal(
		summaryList.children[0].getAttribute('data-field-id'),
		'ran-booster-max-download-mib'
	);

	download.value = '50.5';
	h.fire('change', download);
	assert.equal(h.notice.hidden, true);
	assert.equal(
		h.content.children.filter((child) =>
			child.hasAttribute('data-ran-booster-field-error-summary')
		).length,
		0
	);
	assert.equal(download.getAttribute('aria-invalid'), null);
	assert.equal(
		download.getAttribute('aria-describedby'),
		'ran-booster-max-download-mib-help'
	);
});

test('save-level numeric error is never hidden or overwritten when retrying with 1 or 2 invalid fields', () => {
	const h = createNumericHarness({
		values: {
			history_rows: '199',
			history_days: '30',
			max_download_mib: '50',
		},
	});
	const staleMessage =
		'Settings changed or GitHub eligibility changed. Review the current values and save again.';
	h.notice.setAttribute('data-ran-booster-save-level-error', '');
	h.notice.hidden = false;
	h.primary.textContent = staleMessage;
	h.detail.hidden = false;
	h.detail.textContent =
		'Current saved value: Maximum records: 2000; Retention days: 30; Download limit: 50 MiB.';

	// Retry with 1 invalid numeric field: save-level error stays intact alongside the field indicator.
	const singleSubmit = h.fire('submit', h.form);
	assert.equal(singleSubmit.defaultPrevented, true);
	assert.equal(h.notice.hidden, false);
	assert.equal(h.primary.textContent, staleMessage);
	assert.equal(h.detail.hidden, false);
	assert.equal(
		h.indicators.get('ran-booster-history-rows-error').hidden,
		false
	);

	// Retry with 2 invalid numeric fields: save-level primary and detail stay intact while summary links append.
	h.inputs.get('history_days').value = '0';
	const multiSubmit = h.fire('submit', h.form);
	assert.equal(multiSubmit.defaultPrevented, true);
	assert.equal(h.notice.hidden, false);
	assert.equal(h.primary.textContent, staleMessage);
	assert.equal(h.detail.hidden, false);
	const summaryList = h.content.children.find((child) =>
		child.hasAttribute('data-ran-booster-field-error-summary')
	);
	assert.ok(summaryList);
	assert.equal(summaryList.children.length, 2);

	// Clearing both invalid fields removes the summary list without hiding the save-level error.
	h.inputs.get('history_rows').value = '2000';
	h.fire('input', h.inputs.get('history_rows'));
	assert.equal(summaryList.children.length, 1);
	assert.equal(h.notice.hidden, false);

	h.inputs.get('history_days').value = '30';
	h.fire('input', h.inputs.get('history_days'));
	assert.equal(
		h.content.children.filter((child) =>
			child.hasAttribute('data-ran-booster-field-error-summary')
		).length,
		0
	);
	assert.equal(h.notice.hidden, false);
	assert.equal(h.primary.textContent, staleMessage);
	assert.equal(h.detail.hidden, false);
});

test('valid boundary and decimal numeric submits are allowed through while invalid formats are blocked', () => {
	const validCases = [
		{ history_rows: '200', history_days: '1', max_download_mib: '1' },
		{
			history_rows: '100000',
			history_days: '365',
			max_download_mib: '511.99999904632568359375',
		},
		{ history_rows: '2000', history_days: '30', max_download_mib: '50.5' },
	];
	for (const values of validCases) {
		const h = createNumericHarness({ values });
		const submit = h.fire('submit', h.form);
		assert.equal(submit.defaultPrevented, false);
	}

	const invalidCases = [
		{ history_rows: '200.5', history_days: '30', max_download_mib: '50' },
		{ history_rows: '100001', history_days: '30', max_download_mib: '50' },
		{ history_rows: '2000', history_days: '366', max_download_mib: '50' },
		{ history_rows: '2000', history_days: '30', max_download_mib: '0.9' },
		{ history_rows: '2000', history_days: '30', max_download_mib: '512' },
	];
	for (const values of invalidCases) {
		const h = createNumericHarness({ values });
		const submit = h.fire('submit', h.form);
		assert.equal(submit.defaultPrevented, true);
	}
});

test('server-rendered invalid numeric input with autofocus reveals its collapsed card and receives focus on load', () => {
	const h = createNumericHarness({
		values: {
			history_rows: '2000',
			history_days: '0',
			max_download_mib: '50',
		},
		initialErrors: {
			history_days: 'Enter a whole number from 1 to 365.',
		},
		autofocusId: 'ran-booster-history-days',
		collapsed: true,
	});

	assert.equal(h.getTriggerClicks(), 1);
	assert.equal(h.doc.activeElement, h.inputs.get('history_days'));
});

test('HTMX afterSwap numeric validation failure focuses the first invalid numeric input instead of the group notice', () => {
	const h = createNumericHarness({
		values: {
			history_rows: '2000',
			history_days: '30',
			max_download_mib: '50',
		},
	});
	const rows = h.inputs.get('history_rows');
	h.doc.activeElement = rows;
	const xhr = {
		responseText: '',
		getResponseHeader: () => null,
	};
	h.fire('htmx:beforeRequest', h.form, {
		detail: { elt: h.form, xhr },
	});

	// Simulate HTMX replacing the numeric region with a server-validated failure on history_days.
	const days = h.inputs.get('history_days');
	days.setAttribute('aria-invalid', 'true');
	h.notice.setAttribute('data-ran-booster-general-failed', '');
	h.notice.hidden = false;
	const swappedRegion = {
		...h.region,
		id: 'ran-booster-general-numeric',
	};
	const swappedForm = {
		...h.form,
		parentElement: swappedRegion,
	};
	swappedRegion.querySelector = (selector) => {
		if (selector === '[data-ran-booster-settings-scope]') {
			return swappedForm;
		}
		if (
			selector ===
			'input[type="number"][aria-invalid="true"]:not(:disabled)'
		) {
			return days;
		}
		if (selector.includes(':not([hidden])')) {
			return h.notice;
		}
		return null;
	};
	const origGetById = h.doc.getElementById;
	h.doc.getElementById = (id) =>
		id === 'ran-booster-general-numeric' ? swappedRegion : origGetById(id);
	const origQueryAll = h.doc.querySelectorAll;
	h.doc.querySelectorAll = (selector) =>
		selector === '[data-ran-booster-settings-scope]'
			? [swappedForm]
			: origQueryAll(selector);
	h.doc.activeElement = h.doc.body;

	h.fire('htmx:afterSwap', swappedRegion, {
		detail: { xhr },
	});

	assert.equal(h.doc.activeElement, days);
	assert.equal(h.notice.focusCount, 0);
});

test('HTMX afterSwap numeric validation failure does not steal focus when the user moved elsewhere during flight', () => {
	const h = createNumericHarness({
		values: {
			history_rows: '2000',
			history_days: '30',
			max_download_mib: '50',
		},
	});
	const rows = h.inputs.get('history_rows');
	h.doc.activeElement = rows;
	const xhr = {
		responseText: '',
		getResponseHeader: () => null,
	};
	h.fire('htmx:beforeRequest', h.form, {
		detail: { elt: h.form, xhr },
	});

	const outside = { id: 'unrelated-control' };
	h.doc.activeElement = outside;

	const days = h.inputs.get('history_days');
	days.setAttribute('aria-invalid', 'true');
	h.notice.setAttribute('data-ran-booster-general-failed', '');
	const swappedRegion = {
		...h.region,
		id: 'ran-booster-general-numeric',
	};
	const swappedForm = {
		...h.form,
		parentElement: swappedRegion,
	};
	swappedRegion.querySelector = (selector) => {
		if (selector === '[data-ran-booster-settings-scope]') {
			return swappedForm;
		}
		if (
			selector ===
			'input[type="number"][aria-invalid="true"]:not(:disabled)'
		) {
			return days;
		}
		return null;
	};
	const origGetById = h.doc.getElementById;
	h.doc.getElementById = (id) =>
		id === 'ran-booster-general-numeric' ? swappedRegion : origGetById(id);
	const origQueryAll = h.doc.querySelectorAll;
	h.doc.querySelectorAll = (selector) =>
		selector === '[data-ran-booster-settings-scope]'
			? [swappedForm]
			: origQueryAll(selector);

	h.fire('htmx:afterSwap', swappedRegion, {
		detail: { xhr },
	});

	assert.equal(h.doc.activeElement, outside);
	assert.equal(days.focusCount, 0);
	assert.equal(h.notice.focusCount, 0);
});

test('HTMX afterSwap moves focus to the first invalid numeric field when HTMX restored same-ID focus onto a replacement control inside the swapped region', () => {
	const h = createNumericHarness({
		values: {
			history_rows: '2000',
			history_days: '30',
			max_download_mib: '50',
		},
	});
	const originalRows = h.inputs.get('history_rows');
	h.doc.activeElement = originalRows;
	const xhr = {
		responseText: '',
		getResponseHeader: () => null,
	};
	h.fire('htmx:beforeRequest', h.form, {
		detail: { elt: h.form, xhr },
	});

	// Simulate HTMX replacing the numeric region and restoring focus by ID onto the NEW #ran-booster-history-rows node inside the swapped region.
	const days = h.inputs.get('history_days');
	days.setAttribute('aria-invalid', 'true');
	h.notice.setAttribute('data-ran-booster-general-failed', '');
	const replacementRows = {
		...originalRows,
		isConnected: true,
	};
	const swappedRegion = {
		...h.region,
		id: 'ran-booster-general-numeric',
		contains: (node) => node === replacementRows || node === days,
	};
	const swappedForm = {
		...h.form,
		parentElement: swappedRegion,
	};
	swappedRegion.querySelector = (selector) => {
		if (selector === '[data-ran-booster-settings-scope]') {
			return swappedForm;
		}
		if (
			selector ===
			'input[type="number"][aria-invalid="true"]:not(:disabled)'
		) {
			return days;
		}
		return null;
	};
	const origGetById = h.doc.getElementById;
	h.doc.getElementById = (id) =>
		id === 'ran-booster-general-numeric' ? swappedRegion : origGetById(id);
	const origQueryAll = h.doc.querySelectorAll;
	h.doc.querySelectorAll = (selector) =>
		selector === '[data-ran-booster-settings-scope]'
			? [swappedForm]
			: origQueryAll(selector);
	h.doc.activeElement = replacementRows;

	h.fire('htmx:afterSwap', swappedRegion, {
		detail: { xhr },
	});

	assert.equal(h.doc.activeElement, days);
	assert.equal(days.focusCount, 1);

	// A same-ID element outside the swapped region must still not let Booster steal focus.
	const h2 = createNumericHarness({
		values: {
			history_rows: '2000',
			history_days: '30',
			max_download_mib: '50',
		},
	});
	const rows2 = h2.inputs.get('history_rows');
	h2.doc.activeElement = rows2;
	const xhr2 = { responseText: '', getResponseHeader: () => null };
	h2.fire('htmx:beforeRequest', h2.form, {
		detail: { elt: h2.form, xhr: xhr2 },
	});
	const days2 = h2.inputs.get('history_days');
	days2.setAttribute('aria-invalid', 'true');
	h2.notice.setAttribute('data-ran-booster-general-failed', '');
	const outsideSameId = { id: rows2.id, isConnected: true };
	const swappedRegion2 = {
		...h2.region,
		id: 'ran-booster-general-numeric',
		contains: (node) => node === days2,
	};
	const swappedForm2 = {
		...h2.form,
		parentElement: swappedRegion2,
	};
	swappedRegion2.querySelector = (selector) => {
		if (selector === '[data-ran-booster-settings-scope]') {
			return swappedForm2;
		}
		if (
			selector ===
			'input[type="number"][aria-invalid="true"]:not(:disabled)'
		) {
			return days2;
		}
		return null;
	};
	const origGetById2 = h2.doc.getElementById;
	h2.doc.getElementById = (id) =>
		id === 'ran-booster-general-numeric'
			? swappedRegion2
			: origGetById2(id);
	const origQueryAll2 = h2.doc.querySelectorAll;
	h2.doc.querySelectorAll = (selector) =>
		selector === '[data-ran-booster-settings-scope]'
			? [swappedForm2]
			: origQueryAll2(selector);
	h2.doc.activeElement = outsideSameId;

	h2.fire('htmx:afterSwap', swappedRegion2, {
		detail: { xhr: xhr2 },
	});

	assert.equal(h2.doc.activeElement, outsideSameId);
	assert.equal(days2.focusCount, 0);
});
