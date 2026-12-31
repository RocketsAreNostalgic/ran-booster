// Non-E2E unit & contract tests for assets/ran-booster-notice.js
// (standard error/warning notice rendering and lookup errors are verified in J16 & J17).
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';
import { FakeElement, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-notice.js');
const php = fs.readFileSync(
	new URL('../../RAN/Admin/Component/NoticeIcon.php', import.meta.url),
	'utf8'
);

class NoticeElement extends FakeElement {
	constructor(doc, tag, attributes = {}) {
		super(tag, { ownerDocument: doc }, attributes);
	}
	after(node) {
		node.remove();
		const siblings = this.parentElement.children;
		siblings.splice(siblings.indexOf(this) + 1, 0, node);
		node.parentElement = this.parentElement;
	}
	cloneNode(deep) {
		const copy = new NoticeElement(
			this.ownerDocument,
			this.tagName,
			Object.fromEntries(this.attributes)
		);
		if (deep) {
			this.children.forEach((c) => copy.appendChild(c.cloneNode(true)));
		}
		return copy;
	}
	querySelector(selector) {
		if (selector === 'a') {
			return this.children.find((c) => c.tagName === 'A') || null;
		}
		const direct = selector.match(/^:scope > \.([\w-]+)$/);
		if (direct) {
			return (
				this.children.find((c) => c.classList.contains(direct[1])) ||
				null
			);
		}
		const keyed = selector.match(/^\[([\w-]+)="([\w-]+)"\]$/);
		assert.ok(keyed, `unsupported selector ${selector}`);
		for (const child of this.children) {
			if (child.getAttribute(keyed[1]) === keyed[2]) {
				return child;
			}
			const found = child.querySelector(selector);
			if (found) {
				return found;
			}
		}
		return null;
	}
}

function page({ template = true } = {}) {
	const ids = new Map();
	const doc = {
		getElementById: (id) => ids.get(id) || null,
		createElement: (tag) => new NoticeElement(doc, tag),
	};
	if (template) {
		const tpl = new NoticeElement(doc, 'template', {
			id: 'ran-booster-notice-icons',
		});
		tpl.content = new NoticeElement(doc, '#fragment');
		for (const intent of ['info', 'warning', 'success', 'error']) {
			const svg = new NoticeElement(doc, 'svg', {
				'data-ran-booster-notice-icon': intent,
				class: 'ran-wp-ui-notice__icon',
				'aria-hidden': 'true',
				focusable: 'false',
			});
			svg.append(new NoticeElement(doc, 'path', { d: intent }));
			tpl.content.append(svg);
		}
		ids.set('ran-booster-notice-icons', tpl);
	}
	const host = new NoticeElement(doc, 'div', {
		class: 'notice notice-warning inline is-dismissible ran-wp-ui-notice ran-wp-ui-box-sizing is-warning',
		'data-ran-booster-ui-notice': '',
		'data-ran-booster-ui-notice-intent': 'warning',
		tabindex: '-1',
	});
	const description = new NoticeElement(doc, 'div', {
		class: 'ran-wp-ui-text is-body-md ran-wp-ui-notice__description',
	});
	host.append(description);
	const initial = ids
		.get('ran-booster-notice-icons')
		?.content.querySelector('[data-ran-booster-notice-icon="warning"]')
		.cloneNode(true);
	if (initial) {
		initial.removeAttribute('data-ran-booster-notice-icon');
		host.append(initial);
	}
	const dismiss = new NoticeElement(doc, 'button', {
		class: 'notice-dismiss',
	});
	host.append(dismiss);
	const window = { document: doc };
	vm.runInNewContext(source, { window });
	return { host, description, dismiss, notice: window.ranBoosterNotice, ids };
}

const iconOf = (host) =>
	host.children.find((c) => c.classList.contains('ran-wp-ui-notice__icon'));

test('setIntent clones template icons without mutating the template, handles neutral/invalid intents, and tolerates missing template', () => {
	const { host, description, dismiss, notice, ids } = page();
	const templateContent = ids.get('ran-booster-notice-icons').content;

	assert.equal(notice.setIntent(host, 'error'), true);
	const cloned = iconOf(host);
	assert.deepEqual(host.children, [description, cloned, dismiss]);
	assert.equal(cloned.children[0].getAttribute('d'), 'error');
	assert.equal(cloned.hasAttribute('data-ran-booster-notice-icon'), false);
	const original = templateContent.querySelector(
		'[data-ran-booster-notice-icon="error"]'
	);
	assert.notEqual(cloned, original);
	assert.equal(original.parentElement, templateContent);

	assert.equal(notice.setIntent(host, 'neutral'), true);
	assert.equal(iconOf(host), undefined);
	assert.deepEqual(host.children, [description, dismiss]);
	assert.doesNotMatch(host.className, /notice-(info|warning|success|error)/);
	assert.match(host.className, /(^| )is-neutral( |$)/);

	notice.setIntent(host, 'info');
	assert.equal(host.children.length, 3);
	assert.doesNotMatch(host.className, /is-neutral/);

	const fresh = page();
	const before = fresh.host.className;
	for (const bad of ['high', 'Error', '', undefined]) {
		assert.equal(fresh.notice.setIntent(fresh.host, bad), false);
	}
	assert.equal(fresh.notice.setIntent(null, 'error'), false);
	assert.equal(fresh.host.className, before);

	const noTpl = page({ template: false });
	assert.equal(noTpl.notice.setIntent(noTpl.host, 'error'), true);
	assert.match(noTpl.host.className, /notice-error/);
	assert.equal(iconOf(noTpl.host), undefined);
});

test('setIntent writes no live region/role/focus and matches NoticeIcon template contract', () => {
	const { host, notice } = page();
	notice.setIntent(host, 'error');
	assert.deepEqual([...host.attributes.keys()].sort(), [
		'class',
		'data-ran-booster-ui-notice',
		'data-ran-booster-ui-notice-intent',
		'tabindex',
	]);
	assert.doesNotMatch(
		source,
		/aria-live|role|\.focus\(|speak|ranBoosterAnnounce\(/
	);
	assert.match(php, /TEMPLATE_ID = 'ran-booster-notice-icons';/);
	assert.match(source, /getElementById\('ran-booster-notice-icons'\)/);
	assert.match(php, /' data-ran-booster-notice-icon="' \. \$intent \. '"'/);
	assert.match(
		source,
		/icon\.removeAttribute\('data-ran-booster-notice-icon'\)/
	);
});

test('create handles optional scope, neutral intent, and no-template fallback', () => {
	const { notice } = page();
	const { host, content } = notice.create('warning', {
		className: 'ran-booster-release-candidate__warning',
		scope: 'global',
	});
	assert.equal(
		host.getAttribute('data-ran-booster-ui-notice-scope'),
		'global'
	);
	assert.equal(host.children[0], content);
	assert.equal(host.children[1].children[0].getAttribute('d'), 'warning');

	const info = notice.create('info').host;
	assert.equal(info.hasAttribute('data-ran-booster-ui-notice-scope'), false);

	const neutral = notice.create('neutral').host;
	assert.equal(neutral.children.length, 1);
	assert.equal(neutral.className.includes('notice-neutral'), false);

	const bare = page({ template: false }).notice.create('error').host;
	assert.equal(bare.children.length, 1);
	assert.equal(bare.className.endsWith('is-error notice-error'), true);
});

test('field-error helpers manage aria-invalid, preserve existing aria-describedby tokens, and support summaries', () => {
	const { notice, ids } = page();
	const doc = notice.create('error').host.ownerDocument;
	const span = new NoticeElement(doc, 'span');
	const indicator = new NoticeElement(doc, 'p', { id: 'pw-error' });
	indicator.id = 'pw-error';
	indicator.hidden = true;
	indicator.append(span);
	indicator.querySelector = (sel) => (sel === 'span' ? span : null);
	ids.set('pw-error', indicator);

	const input = new NoticeElement(doc, 'input', {
		id: 'pw-input',
		'data-error-target': 'pw-error',
		'aria-describedby': 'pw-help',
	});
	input.id = 'pw-input';

	assert.equal(notice.setFieldError(input, 'Password required.'), true);
	assert.equal(span.textContent, 'Password required.');
	assert.equal(indicator.hidden, false);
	assert.equal(input.getAttribute('aria-invalid'), 'true');
	assert.equal(input.getAttribute('aria-describedby'), 'pw-error pw-help');

	assert.equal(notice.setFieldError(input, 'Password too weak.'), true);
	assert.equal(input.getAttribute('aria-describedby'), 'pw-error pw-help');

	assert.equal(notice.clearFieldError(input), true);
	assert.equal(input.hasAttribute('aria-invalid'), false);
	assert.equal(input.getAttribute('aria-describedby'), 'pw-help');
	assert.equal(span.textContent, '');
	assert.equal(indicator.hidden, true);

	const bareInput = new NoticeElement(doc, 'input', {
		'data-error-target': 'pw-error',
	});
	assert.equal(notice.setFieldError(bareInput, 'Required.'), true);
	assert.equal(
		notice.clearFieldError(bareInput, { onlyIfInvalid: true }),
		true
	);
	assert.equal(bareInput.hasAttribute('aria-describedby'), false);
	assert.equal(
		notice.clearFieldError(bareInput, { onlyIfInvalid: true }),
		false
	);

	const { host, content } = notice.create('error');
	host.querySelector = (sel) =>
		sel === '[data-ran-booster-ui-notice-content]' ? content : null;
	host.querySelectorAll = (sel) =>
		sel === '[data-ran-booster-field-error-summary]'
			? content.children.filter((c) =>
					c.hasAttribute('data-ran-booster-field-error-summary')
				)
			: [];
	const selected = [];
	const list = notice.renderFieldErrorSummary(
		host,
		[
			{ control: input, label: 'Password', message: 'Too short.' },
			{ id: 'confirm-input', message: 'Does not match.' },
		],
		{
			requestField: true,
			onSelect: (entry) => selected.push(entry.message),
		}
	);
	assert.equal(
		list.hasAttribute('data-ran-booster-ui-notice-request-field'),
		true
	);
	assert.equal(list.children.length, 2);
	assert.equal(
		list.children[0].children[0].getAttribute('href'),
		'#pw-input'
	);
	assert.equal(
		list.children[0].children[0].textContent,
		'Password: Too short.'
	);
	list.children[0].children[0].click();
	assert.deepEqual(selected, ['Too short.']);
	assert.equal(notice.pruneFieldErrorSummary(host, 'pw-input'), 1);
	assert.equal(notice.pruneFieldErrorSummary(host, 'confirm-input'), 0);
	notice.clearFieldErrorSummary(host);
	assert.equal(
		host.querySelectorAll('[data-ran-booster-field-error-summary]').length,
		0
	);
});
