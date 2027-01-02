import assert from 'node:assert/strict';
import test from 'node:test';
import { FakeElement, loadFunction, readAsset, runAsset } from './helpers.mjs';

const source = readAsset('ran-booster-portability.js');
const exportFieldErrorSelector = loadFunction(
	source,
	'exportFieldErrorSelector'
);
const importFieldErrorTarget = loadFunction(source, 'importFieldErrorTarget');
const orderRowsForApply = loadFunction(source, 'orderRowsForApply');

test('export password errors route strictly by stable code regardless of translated message text', () => {
	for (const [detail, expected] of [
		[
			{
				code: 'password_required',
				message: 'Choisissez un mot de passe avant d’exporter.',
			},
			'[data-portability-password]',
		],
		[
			{
				code: 'password_weak',
				message: 'Passwort ist zu kurz oder zu einfach.',
			},
			'[data-portability-password]',
		],
		[
			{
				code: 'password_mismatch',
				message: 'パスワードが一致しません。',
			},
			'[data-portability-password-confirmation]',
		],
		[
			{ code: 'password_mismatch', message: 'Arbitrary custom message' },
			'[data-portability-password-confirmation]',
		],
	]) {
		assert.equal(exportFieldErrorSelector(detail), expected);
	}
});

test('general, unknown, field-only, or text-only export errors fall back to the page-level notice', () => {
	for (const detail of [
		null,
		undefined,
		{},
		{ message: 'Password is too short or too simple.' },
		{ message: 'The passwords do not match. Nothing was exported.' },
		{
			message:
				'Choose a Blueprint password before exporting credentials.',
		},
		{ field: 'password', message: 'Missing code falls back.' },
		{ field: 'password_confirmation', message: 'Missing code falls back.' },
		{ code: 'sealing_unavailable', message: 'Enable Sodium.' },
		{ code: 400 },
	]) {
		assert.equal(exportFieldErrorSelector(detail), null);
	}
});

test('import field errors route strictly by stable code and fall back on general refusals', () => {
	assert.equal(
		importFieldErrorTarget({
			code: 'blueprint_missing',
			message: 'Choisissez un fichier ZIP Blueprint valide.',
		}),
		'blueprint'
	);
	for (const detail of [
		{ field: 'blueprint' },
		{ code: 'archive_unreadable' },
		{ code: 'legacy_format' },
		{ message: 'Choose a valid Blueprint ZIP.' },
		null,
	]) {
		assert.equal(importFieldErrorTarget(detail), null);
	}
});

test('portability export field error routing does not compare translated password strings', () => {
	const start = source.indexOf('function showPasswordFieldError(');
	assert.notEqual(start, -1);
	assert.doesNotMatch(
		source.slice(start, start + 1200),
		/The passwords do not match|Choose a Blueprint password|Password is too short/
	);
});

test('orderRowsForApply places parent themes before child themes and preserves independent order', () => {
	const row = (id, applyOrder) => ({
		id,
		getAttribute: (name) =>
			name === 'data-portability-apply-order' ? applyOrder : null,
	});
	assert.deepEqual(
		orderRowsForApply([row('acme-child', '1'), row('storefront', '0')]).map(
			(entry) => entry.id
		),
		['storefront', 'acme-child']
	);
	assert.deepEqual(
		orderRowsForApply([
			row('alpha-plugin', '0'),
			row('a-grandchild', '4'),
			row('b-independent', '1'),
			row('m-parent', '3'),
			row('z-grandparent', '2'),
			row('missing-order', null),
			row('malformed-order', 'bad'),
		]).map((entry) => entry.id),
		[
			'alpha-plugin',
			'b-independent',
			'z-grandparent',
			'm-parent',
			'a-grandchild',
			'missing-order',
			'malformed-order',
		]
	);
});

test('setReviewBusy locks active controls, restores blurred lookup focus, and disables select-all without selectable checkboxes', () => {
	assert.doesNotMatch(source, /\bnew Map\(/);
	const rowCb = new FakeElement('input', { disabled: false });
	const lLeave = new FakeElement('input', {
		id: 'ran-booster-portability-credential-lookup-0-action-leave',
		disabled: false,
	});
	const lOff = new FakeElement('input', { disabled: true });
	const master = new FakeElement('input', { disabled: false });
	const ctrls = [rowCb, lLeave, lOff];
	const doc = new FakeElement('document', {
		body: new FakeElement('body'),
		activeElement: lLeave,
		getElementById: (id) => (id === lLeave.id ? lLeave : null),
	});
	const review = new FakeElement('div', {
		ownerDocument: doc,
		contains: (n) => n === lLeave,
		querySelector: (s) =>
			s === '[data-portability-select-all]' ? master : null,
		querySelectorAll: (s) =>
			s === '[data-portability-busy-disabled]'
				? ctrls.filter((n) =>
						n.hasAttribute('data-portability-busy-disabled')
					)
				: ctrls,
	});
	const badAdopt = new FakeElement(
		'tr',
		{ querySelector: () => null },
		{ 'data-portability-row': '1', 'data-portability-action': 'adopt' }
	);
	const q = (el, sel) => el?.querySelector?.(sel) ?? null;
	const qa = (el, sel) => Array.from(el?.querySelectorAll?.(sel) ?? []);
	const actionableRows = Function(
		'review,q,qa',
		`"use strict"; return (${source.slice(source.indexOf("() =>\n\t\t\tqa(\n\t\t\t\treview,\n\t\t\t\t'[data-portability-row]"), source.indexOf('\n\t\tconst selectedRows')).replace(/;\s*$/, '')});`
	)({ querySelectorAll: () => [badAdopt] }, q, qa);
	let synced = 0;
	const setReviewBusy = Function(
		'review,q,qa,syncReviewControls,actionableRows,updateSelectionControls,focusElement',
		`"use strict"; let busyFocusedId = ''; let reviewConfirmed = true; return (${source.slice(source.indexOf('\t\tfunction setReviewBusy('), source.indexOf('\n\t\tfunction finishReview('))});`
	)(
		review,
		q,
		qa,
		() => (synced += 1),
		actionableRows,
		() => {},
		(el) => el?.focus?.()
	);

	setReviewBusy(true);
	assert.deepEqual(
		[
			...ctrls.map((c) => c.disabled),
			lOff.hasAttribute('data-portability-busy-disabled'),
			master.disabled,
		],
		[true, true, true, false, true]
	);
	doc.activeElement = doc.body;
	setReviewBusy(false);
	assert.deepEqual(
		[
			...ctrls.map((c) => c.disabled),
			lLeave.focusCount,
			master.disabled,
			synced,
		],
		[false, false, true, 1, true, 1]
	);

	const events = [];
	const cancelActiveReview = Function(
		'showMessage,xhr,done',
		`"use strict"; let reviewEpoch = 0, activeReviewXhr = xhr, activeReviewKind = 'preview', pendingPostApplyResolve = done; ${source.slice(source.indexOf('\t\tfunction settlePostApply('), source.indexOf('\n\t\tfunction setReviewBusy('))}; return cancelActiveReview;`
	)(
		(t, i) => events.push(['msg', t, i]),
		{ abort: () => events.push(['abort']) },
		() => events.push(['settled'])
	);
	cancelActiveReview();
	assert.deepEqual(events, [['abort'], ['msg', '', 'info'], ['settled']]);
});

test('portability export password errors delegate to ranBoosterNotice.setFieldError while preserving aria-describedby hints', () => {
	const span = new FakeElement('span');
	const indicator = new FakeElement('p', {
		id: 'pw-err',
		hidden: true,
		querySelector: (s) => (s === 'span' ? span : null),
	});
	const pwInput = new FakeElement(
		'input',
		{},
		{ 'data-error-target': 'pw-err', 'aria-describedby': 'pw-hint' }
	);
	const doc = new FakeElement('document', {
		getElementById: (id) => (id === 'pw-err' ? indicator : null),
	});
	pwInput.ownerDocument = doc;
	const spoken = [];
	const win = {
		document: doc,
		ranBoosterAnnounce: (text, p) => spoken.push([text, p]),
	};
	runAsset(readAsset('ran-booster-notice.js'), { doc, win });
	const showPasswordFieldError = loadFunction(
		source,
		'showPasswordFieldError',
		{
			exportFieldErrorSelector,
			form: {
				querySelector: (s) =>
					s === '[data-portability-password]' ? pwInput : null,
			},
			window: win,
		},
		{ indent: '\t\t' }
	);
	assert.equal(
		showPasswordFieldError('Enter a password.', {
			code: 'password_required',
		}),
		true
	);
	assert.equal(span.textContent, 'Enter a password.');
	assert.equal(indicator.hidden, false);
	assert.equal(pwInput.getAttribute('aria-invalid'), 'true');
	assert.equal(pwInput.getAttribute('aria-describedby'), 'pw-err pw-hint');
	assert.equal(pwInput.focusCount, 1);
	assert.deepEqual(spoken, [['Enter a password.', 'assertive']]);
});
