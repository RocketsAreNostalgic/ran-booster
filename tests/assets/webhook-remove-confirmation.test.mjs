import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadHandler() {
	const signature = '\tfunction confirmDelegatedSubmit(';
	const start = source.indexOf(signature);
	assert.notEqual(start, -1, 'The delegated confirm handler must exist.');

	let depth = 0;
	let end = -1;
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
				end = index + 1;
				break;
			}
		}
	}
	assert.notEqual(end, -1);

	return Function(
		'window',
		`"use strict"; return (${source.slice(start, end)});`
	);
}

function button(
	message,
	{
		disabled = false,
		ariaDisabled = false,
		title = null,
		action = null,
		intent = null,
		connected = true,
	} = {}
) {
	const attrs = new Map([['data-confirm', message]]);
	if (title !== null) {
		attrs.set('data-confirm-title', title);
	}
	if (action !== null) {
		attrs.set('data-confirm-action', action);
	}
	if (intent !== null) {
		attrs.set('data-confirm-intent', intent);
	}
	let clicks = 0;
	const node = {
		disabled,
		isConnected: connected,
		get clicks() {
			return clicks;
		},
		getAttribute: (name) => {
			if (name === 'aria-disabled') {
				return ariaDisabled ? 'true' : null;
			}
			return attrs.has(name) ? attrs.get(name) : null;
		},
		click() {
			clicks += 1;
		},
	};
	node.closest = (selector) =>
		selector === 'button[type="submit"][data-confirm]' ? node : null;
	return node;
}

function click(handler, target) {
	const event = {
		target,
		prevented: false,
		stopped: false,
		preventDefault() {
			this.prevented = true;
		},
		stopPropagation() {
			this.stopped = true;
		},
	};
	handler(event);
	return event;
}

test('the document listener is registered in capture phase for clicks', () => {
	assert.match(
		source,
		/document\.addEventListener\('click', confirmDelegatedSubmit, true\)/
	);
});

test('shared AlertDialog confirms Remove webhook and Delete webhook secret asynchronously', () => {
	const calls = [];
	const handler = loadHandler()({
		ranBoosterOpenDialog: {
			confirm(trigger, title, description, onConfirm, onCancel, options) {
				calls.push({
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
	});

	const removeButton = button(
		'Remove this webhook from the repository? Booster will delete the webhook on GitHub.',
		{
			title: 'Remove webhook',
			action: 'Remove',
			intent: 'irreversible',
		}
	);
	removeButton.click = function () {
		const resumed = click(handler, removeButton);
		assert.equal(resumed.prevented, false);
		assert.equal(resumed.stopped, false);
		removeButton.resumedCount = (removeButton.resumedCount || 0) + 1;
	};

	const initial = click(handler, removeButton);
	assert.equal(initial.prevented, true);
	assert.equal(initial.stopped, true);
	assert.equal(calls.length, 1);
	assert.equal(calls[0].title, 'Remove webhook');
	assert.deepEqual(calls[0].options, {
		confirmButtonText: 'Remove',
		intent: 'irreversible',
	});

	calls[0].onCancel();
	assert.equal(removeButton.resumedCount || 0, 0);

	calls[0].onConfirm();
	assert.equal(removeButton.resumedCount, 1);
	assert.equal(calls.length, 1);

	const deleteButton = button(
		'Remove this local secret? Remote Git provider webhooks will not be removed.',
		{
			title: 'Delete webhook secret',
			action: 'Delete',
			intent: 'irreversible',
		}
	);
	const deleteClick = click(handler, deleteButton);
	assert.equal(deleteClick.prevented, true);
	assert.equal(calls.length, 2);
	assert.equal(calls[1].title, 'Delete webhook secret');
	assert.deepEqual(calls[1].options, {
		confirmButtonText: 'Delete',
		intent: 'irreversible',
	});
});

test('stale confirmation does not submit a disconnected or disabled button', () => {
	let confirmCallback;
	const handler = loadHandler()({
		ranBoosterOpenDialog: {
			confirm(_trigger, _title, _description, onConfirm) {
				confirmCallback = onConfirm;
				return true;
			},
		},
	});
	const target = button('Remove?', {
		title: 'Remove webhook',
		action: 'Remove',
		intent: 'irreversible',
	});
	click(handler, target);
	target.isConnected = false;
	confirmCallback();
	assert.equal(target.clicks, 0);
});

test('cancelling the native fallback prevents the submission when AlertDialog is unavailable', () => {
	const asked = [];
	const handler = loadHandler()({
		ranBoosterOpenDialog: {
			confirm: () => false,
		},
		confirm: (message) => {
			asked.push(message);
			return false;
		},
	});

	const event = click(
		handler,
		button('Remove this webhook?', { title: 'Remove webhook' })
	);
	assert.equal(event.prevented, true);
	assert.equal(event.stopped, true);
	assert.deepEqual(asked, ['Remove this webhook?']);
});

test('accepting the native fallback lets the submission proceed and marks the confirm input', () => {
	const confirmInput = { value: '0' };
	const target = button('Remove?');
	target.form = {
		querySelector(selector) {
			return selector === '[data-ran-booster-confirm-input]'
				? confirmInput
				: null;
		},
	};
	const handler = loadHandler()({ confirm: () => true });

	assert.equal(click(handler, target).prevented, false);
	assert.equal(confirmInput.value, '1');
});

test('AlertDialog sets the confirm input only on confirm and resets it on cancel', () => {
	let callbacks;
	const confirmInput = { value: '0' };
	const handler = loadHandler()({
		ranBoosterOpenDialog: {
			confirm(_trigger, _title, _description, onConfirm, onCancel) {
				callbacks = { onConfirm, onCancel };
				return true;
			},
		},
	});
	const target = button('Remove?', {
		title: 'Remove webhook',
		action: 'Remove',
		intent: 'irreversible',
	});
	target.form = {
		querySelector(selector) {
			return selector === '[data-ran-booster-confirm-input]'
				? confirmInput
				: null;
		},
	};

	click(handler, target);
	assert.equal(confirmInput.value, '0');
	callbacks.onCancel();
	assert.equal(confirmInput.value, '0');
	callbacks.onConfirm();
	assert.equal(confirmInput.value, '1');
	assert.equal(target.clicks, 1);
});

test('a button created by a later DOM swap is still confirmed', () => {
	const handler = loadHandler()({ confirm: () => false });
	const root = { children: [button('first')] };

	assert.equal(click(handler, root.children[0]).prevented, true);
	root.children = [button('second')];
	assert.equal(click(handler, root.children[0]).prevented, true);
});

test('disabled, aria-disabled, or unrelated buttons are skipped', () => {
	let asked = 0;
	const handler = loadHandler()({
		confirm: () => {
			asked += 1;
			return false;
		},
	});

	assert.equal(
		click(handler, button('x', { disabled: true })).prevented,
		false
	);
	assert.equal(
		click(handler, button('x', { ariaDisabled: true })).prevented,
		false
	);
	assert.equal(click(handler, { closest: () => null }).prevented, false);
	assert.equal(asked, 0);
});
