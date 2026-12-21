import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-enhanced-mutations.js', import.meta.url),
	'utf8'
);

function extractFunction(name) {
	const start = source.indexOf(`\tfunction ${name}(`);
	assert.notEqual(start, -1, `The ${name} function must exist.`);
	let depth = 0;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				return source.slice(start, index + 1);
			}
		}
	}
	throw new Error(`Function ${name} is incomplete.`);
}

test('confirmPackageReinstall falls back to window.confirm when AlertDialog is unavailable and cancels overwrite when declined', () => {
	const prompts = [];
	let answer = false;
	const confirmPackageReinstall = Function(
		'window',
		'wp',
		`"use strict"; return (${extractFunction('confirmPackageReinstall')});`
	)(
		{
			confirm(message) {
				prompts.push(message);
				return answer;
			},
		},
		{ i18n: { __: (s) => s, sprintf: (s) => s } }
	);

	const attrs = new Map([
		['data-reinstall-confirm-title', 'Reinstall Demo Plugin?'],
		['data-reinstall-confirm-context', 'Installed version: 1.0.0'],
		[
			'data-reinstall-confirm-message',
			'This overwrites the installed files.',
		],
	]);
	const button = {
		getAttribute: (name) => attrs.get(name) ?? null,
		hasAttribute: () => false,
	};

	assert.equal(confirmPackageReinstall(button), 'cancel');
	answer = true;
	assert.equal(confirmPackageReinstall(button), 'proceed');
	assert.equal(prompts.length, 2);
	assert.match(prompts[0], /Reinstall Demo Plugin\?/);
	assert.match(prompts[0], /overwrites the installed files/);
});

test('initSubmitBusy cancels a second native submit while the form is already busy', () => {
	const docListeners = new Map();
	const makeEl = (attrs = {}, text = '') => {
		const map = new Map(Object.entries(attrs));
		const classes = new Set();
		return {
			disabled: false,
			textContent: text,
			style: { minInlineSize: '' },
			childNodes: [{ textContent: text }],
			classList: {
				add: (...names) => names.forEach((n) => classes.add(n)),
				remove: (...names) => names.forEach((n) => classes.delete(n)),
				contains: (name) => classes.has(name),
			},
			getAttribute: (name) => map.get(name) ?? null,
			setAttribute: (name, value) => map.set(name, String(value)),
			removeAttribute: (name) => map.delete(name),
			getBoundingClientRect: () => ({ width: 90 }),
			replaceChildren() {},
			append() {},
			matches: (sel) => sel === 'button[type="submit"]',
		};
	};

	const submitter = makeEl(
		{ 'data-ran-booster-busy-label': 'Validating…' },
		'Validate'
	);
	const form = makeEl({ 'data-ran-booster-submit-busy': '' });
	form.elements = [submitter];
	form.contains = (node) => node === submitter;
	form.matches = (sel) => sel === 'form[data-ran-booster-submit-busy]';
	form.querySelector = () => null;
	form.querySelectorAll = () => [submitter];

	const doc = {
		addEventListener(type, fn) {
			const list = docListeners.get(type) ?? [];
			list.push(fn);
			docListeners.set(type, list);
		},
		createElement: () => makeEl(),
		dispatchEvent: () => true,
	};
	const win = { addEventListener() {}, CustomEvent: class {} };

	Function(
		'window',
		'document',
		`"use strict";
${extractFunction('showBusyLabel')}
${extractFunction('busyStatus')}
${extractFunction('restoreBusyLabel')}
${extractFunction('dispatchEnhancedMutationIdle')}
${extractFunction('restoreControlDisabledStates')}
${extractFunction('initSubmitBusy')}
initSubmitBusy();`
	)(win, doc);

	const submit = () => {
		const event = {
			target: form,
			submitter,
			defaultPrevented: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		(docListeners.get('submit') ?? []).forEach((fn) => fn(event));
		return event;
	};

	assert.equal(submit().defaultPrevented, false);
	assert.equal(form.getAttribute('aria-busy'), 'true');
	assert.equal(submit().defaultPrevented, true);
});
