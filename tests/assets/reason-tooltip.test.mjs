// Non-E2E unit & CSS-contract tests for assets/ran-booster-enhanced-mutations.js
// reason tooltips (hover/focus/Escape, 375px clamp, aria-disabled click guard).
import assert from 'node:assert/strict';
import test from 'node:test';
import { createWpStub, makeEl, makeEvent, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-enhanced-mutations.js');
const css = readAsset('ran-booster/15-enhanced-mutations.css');

function setup() {
	const outside = { closest: () => null };
	const bubble = {
		hidden: true,
		style: {},
		offsetWidth: 200,
		offsetHeight: 30,
	};
	const control = makeEl(
		{},
		{ 'aria-disabled': 'true', 'aria-describedby': 'reason' }
	);
	const wrapper = {
		contains: (node) => node === control || node === bubble,
		querySelector: (sel) => (sel === '[role="tooltip"]' ? bubble : null),
		getBoundingClientRect: () => ({ left: 300, top: 100, bottom: 130 }),
	};
	control.closest = (sel) =>
		({
			'[data-ran-booster-reason-tooltip]': wrapper,
			'[aria-disabled="true"]': control,
		})[sel] ?? null;
	const doc = makeEl({
		readyState: 'loading',
		documentElement: { clientWidth: 375 },
	});
	const win = {
		innerHeight: 800,
		addEventListener() {},
		wp: createWpStub({ doc }),
	};
	Function('window', 'document', source)(win, doc);
	return { document: doc, bubble, control, outside };
}

test('the reason shows on hover/focus, clamps inside 375px viewport, hides on leave/blur/Escape, and announces ready', () => {
	const { document, bubble, control, outside } = setup();
	assert.deepEqual(
		document.events.map((e) => e.type),
		['ran-booster:reason-tooltip-ready']
	);

	document.fire('mouseover', { target: control });
	assert.equal(bubble.hidden, false);
	assert.equal(bubble.style.left, '167px', 'Clamped to 375 - 200 - 8.');
	assert.equal(bubble.style.top, '136px');
	document.fire('mouseout', { target: control, relatedTarget: control });
	assert.equal(bubble.hidden, false, 'Moving within the wrapper keeps it.');
	document.fire('mouseout', { target: control, relatedTarget: outside });
	assert.equal(bubble.hidden, true);

	document.fire('focusin', { target: control });
	assert.equal(bubble.hidden, false);
	document.fire('focusout', { target: control, relatedTarget: outside });
	assert.equal(bubble.hidden, true);

	document.fire('focusin', { target: control });
	document.fire('keydown', { key: 'Escape' });
	assert.equal(bubble.hidden, true);
});

test('activation is blocked while aria-disabled, active controls submit, and bubble CSS stays fixed-positioned', () => {
	const { document, bubble, control } = setup();
	let stopped = false;
	const event = makeEvent({
		target: control,
		stopPropagation: () => (stopped = true),
	});
	document.fire('click', event);
	assert.equal(event.defaultPrevented, true);
	assert.equal(stopped, true);
	assert.equal(bubble.hidden, false);

	const active = setup();
	active.control.closest = (sel) =>
		sel === '[data-ran-booster-reason-tooltip]' ? {} : null;
	active.document.fire('click', {
		target: active.control,
		preventDefault: () => assert.fail('Active controls must submit.'),
		stopPropagation() {},
	});

	assert.match(
		css,
		/\.ran-booster-reason-tooltip__bubble \{[^}]*position: fixed;/
	);
	assert.match(css, /\.ran-booster-reason-tooltip__bubble\[hidden\]/);
});
