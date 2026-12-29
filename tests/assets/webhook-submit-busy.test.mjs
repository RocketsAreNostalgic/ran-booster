import assert from 'node:assert/strict';
import test from 'node:test';
import {
	createWpStub,
	extractFunctionSource,
	loadFunction,
	makeEl,
	readAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster-enhanced-mutations.js');

test('confirmPackageReinstall falls back to window.confirm when AlertDialog is unavailable and cancels overwrite when declined', () => {
	const prompts = [];
	let answer = false;
	const confirmPackageReinstall = loadFunction(
		source,
		'confirmPackageReinstall',
		{
			window: {
				confirm(message) {
					prompts.push(message);
					return answer;
				},
			},
			wp: createWpStub(),
		}
	);
	const button = makeEl(
		{},
		{
			'data-reinstall-confirm-title': 'Reinstall Demo Plugin?',
			'data-reinstall-confirm-context': 'Installed version: 1.0.0',
			'data-reinstall-confirm-message':
				'This overwrites the installed files.',
		}
	);

	assert.equal(confirmPackageReinstall(button), 'cancel');
	answer = true;
	assert.equal(confirmPackageReinstall(button), 'proceed');
	assert.equal(prompts.length, 2);
	assert.match(prompts[0], /Reinstall Demo Plugin\?/);
	assert.match(prompts[0], /overwrites the installed files/);
});

test('initSubmitBusy cancels a second native submit while the form is already busy', () => {
	const submitter = makeEl(
		{
			textContent: 'Validate',
			style: { minInlineSize: '' },
			childNodes: [{ textContent: 'Validate' }],
			getBoundingClientRect: () => ({ width: 90 }),
			matches: (sel) => sel === 'button[type="submit"]',
		},
		{ 'data-ran-booster-busy-label': 'Validating…' }
	);
	const form = makeEl(
		{
			elements: [submitter],
			contains: (node) => node === submitter,
			matches: (sel) => sel === 'form[data-ran-booster-submit-busy]',
			querySelectorAll: () => [submitter],
		},
		{ 'data-ran-booster-submit-busy': '' }
	);
	const doc = makeEl({
		createElement: () => makeEl(),
		dispatchEvent: () => true,
	});
	const win = { addEventListener() {}, CustomEvent: TestCustomEvent };
	const fns = [
		'showBusyLabel',
		'busyStatus',
		'restoreBusyLabel',
		'dispatchEnhancedMutationIdle',
		'restoreControlDisabledStates',
		'initSubmitBusy',
	]
		.map((name) => extractFunctionSource(source, name))
		.join('\n');

	Function(
		'window',
		'document',
		`"use strict";\n${fns}\ninitSubmitBusy();`
	)(win, doc);

	const submit = () =>
		doc.fire('submit', {
			target: form,
			submitter,
			defaultPrevented: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
		});

	assert.equal(submit().defaultPrevented, false);
	assert.equal(form.getAttribute('aria-busy'), 'true');
	assert.equal(submit().defaultPrevented, true);
});
