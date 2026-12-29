import assert from 'node:assert/strict';
import test from 'node:test';
import { createWpStub, makeEl, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-enhanced-mutations.js');
const css = readAsset('ran-booster/15-enhanced-mutations.css');

function setup() {
	const dispatched = [];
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
		querySelector: (selector) =>
			selector === '[role="tooltip"]' ? bubble : null,
		getBoundingClientRect: () => ({ left: 300, top: 100, bottom: 130 }),
	};
	control.closest = (selector) =>
		({
			'[data-ran-booster-reason-tooltip]': wrapper,
			'[aria-disabled="true"]': control,
		})[selector] ?? null;
	const document = makeEl({
		readyState: 'loading',
		documentElement: { clientWidth: 375 },
		dispatchEvent: (event) => {
			dispatched.push(event.type);
			return true;
		},
	});
	const window = {
		innerHeight: 800,
		addEventListener() {},
		wp: createWpStub({ doc: document }),
	};
	Function('window', 'document', source)(window, document);
	return { document, bubble, control, outside, dispatched };
}

test('the reason shows on hover and keyboard focus and hides on leave, blur and Escape', () => {
	const { document, bubble, control, outside } = setup();

	document.fire('mouseover', { target: control });
	assert.equal(bubble.hidden, false);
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

test('the bubble stays inside a 375px viewport and does not leave the control', () => {
	const { document, bubble, control, outside } = setup();

	document.fire('mouseover', { target: control });
	assert.equal(bubble.style.left, '167px', 'Clamped to 375 - 200 - 8.');
	assert.equal(bubble.style.top, '136px');
	document.fire('mouseout', { target: control, relatedTarget: control });
	assert.equal(bubble.hidden, false, 'Moving within the wrapper keeps it.');
	document.fire('mouseout', { target: control, relatedTarget: outside });
	assert.equal(bubble.hidden, true);
});

test('activation is ignored while aria-disabled and explains itself', () => {
	const { document, bubble, control } = setup();
	const event = {
		target: control,
		prevented: false,
		stopped: false,
		preventDefault() {
			this.prevented = true;
		},
		stopPropagation() {
			this.stopped = true;
		},
	};
	document.fire('click', event);
	assert.equal(event.prevented, true);
	assert.equal(event.stopped, true);
	assert.equal(bubble.hidden, false);
});

test('an active control is not blocked', () => {
	const { document, control } = setup();
	control.closest = (selector) =>
		selector === '[data-ran-booster-reason-tooltip]' ? {} : null;
	document.fire('click', {
		target: control,
		preventDefault() {
			assert.fail('Active controls must submit.');
		},
		stopPropagation() {},
	});
});

test('the bubble is fixed-positioned so a card overflow cannot clip it', () => {
	assert.match(
		css,
		/\.ran-booster-reason-tooltip__bubble \{[^}]*position: fixed;/
	);
	assert.match(css, /\.ran-booster-reason-tooltip__bubble\[hidden\]/);
});

test('the tooltip announces when its activation guard is installed', () => {
	assert.deepEqual(setup().dispatched, ['ran-booster:reason-tooltip-ready']);
});
