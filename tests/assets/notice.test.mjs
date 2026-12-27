import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-notice.js', import.meta.url),
	'utf8'
);
const php = fs.readFileSync(
	new URL('../../RAN/Admin/Component/NoticeIcon.php', import.meta.url),
	'utf8'
);

// A small element model: enough of the DOM for the helper and no more.
class Element {
	constructor(doc, tag, attributes = {}) {
		this.ownerDocument = doc;
		this.tagName = tag.toUpperCase();
		this.parentElement = null;
		this.children = [];
		this.attributes = new Map(Object.entries(attributes));
		const names = () =>
			new Set(
				(this.attributes.get('class') || '')
					.split(/\s+/)
					.filter(Boolean)
			);
		const save = (set) => this.attributes.set('class', [...set].join(' '));
		this.classList = {
			add: (...xs) => save(new Set([...names(), ...xs])),
			remove: (...xs) =>
				save(new Set([...names()].filter((n) => !xs.includes(n)))),
			contains: (n) => names().has(n),
		};
	}
	get className() {
		return this.attributes.get('class') || '';
	}
	getAttribute = (name) => this.attributes.get(name) ?? null;
	setAttribute = (name, value) => this.attributes.set(name, String(value));
	removeAttribute = (name) => this.attributes.delete(name);
	hasAttribute = (name) => this.attributes.has(name);
	append(node) {
		node.remove();
		node.parentElement = this;
		this.children.push(node);
	}
	after(node) {
		node.remove();
		const siblings = this.parentElement.children;
		siblings.splice(siblings.indexOf(this) + 1, 0, node);
		node.parentElement = this.parentElement;
	}
	remove() {
		if (this.parentElement) {
			const s = this.parentElement.children;
			s.splice(s.indexOf(this), 1);
			this.parentElement = null;
		}
	}
	cloneNode(deep) {
		const copy = new Element(
			this.ownerDocument,
			this.tagName,
			Object.fromEntries(this.attributes)
		);
		if (deep) {
			this.children.forEach((c) => copy.append(c.cloneNode(true)));
		}
		return copy;
	}
	querySelector(selector) {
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

// Builds the page the way NoticeIcon prints it: one template keyed by intent.
function page({ template = true } = {}) {
	const ids = new Map();
	const doc = {
		getElementById: (id) => ids.get(id) || null,
		createElement: (tag) => new Element(doc, tag),
	};
	if (template) {
		const tpl = new Element(doc, 'template', {
			id: 'ran-booster-notice-icons',
		});
		tpl.content = new Element(doc, '#fragment');
		for (const intent of ['info', 'warning', 'success', 'error']) {
			const svg = new Element(doc, 'svg', {
				'data-ran-booster-notice-icon': intent,
				class: 'ran-wp-ui-notice__icon',
				'aria-hidden': 'true',
				focusable: 'false',
			});
			svg.append(new Element(doc, 'path', { d: intent }));
			tpl.content.append(svg);
		}
		ids.set('ran-booster-notice-icons', tpl);
	}
	const host = new Element(doc, 'div', {
		class: 'notice notice-warning inline is-dismissible ran-wp-ui-notice ran-wp-ui-box-sizing is-warning',
		'data-ran-booster-ui-notice': '',
		'data-ran-booster-ui-notice-intent': 'warning',
		tabindex: '-1',
	});
	const description = new Element(doc, 'div', {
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
	const dismiss = new Element(doc, 'button', { class: 'notice-dismiss' });
	host.append(dismiss);
	const window = { document: doc };
	vm.runInNewContext(source, { window });
	return { host, description, dismiss, notice: window.ranBoosterNotice, ids };
}

const iconOf = (host) =>
	host.children.find((c) => c.classList.contains('ran-wp-ui-notice__icon'));

test('setIntent updates classes, intent attribute, cloned icon, neutral, guards, and no-template fallback', () => {
	const { host, description, dismiss, notice, ids } = page();
	const templateContent = ids.get('ran-booster-notice-icons').content;

	for (const intent of ['error', 'info', 'warning', 'success']) {
		assert.equal(notice.setIntent(host, intent), true);
		const classes = host.className.split(' ');
		assert.deepEqual(
			classes.filter((n) => /^(is|notice)-/.test(n)).sort(),
			['is-dismissible', `is-${intent}`, `notice-${intent}`].sort(),
			intent
		);
		for (const kept of [
			'notice',
			'inline',
			'ran-wp-ui-notice',
			'ran-wp-ui-box-sizing',
		]) {
			assert.ok(classes.includes(kept), `${intent} keeps ${kept}`);
		}
		assert.equal(
			host.getAttribute('data-ran-booster-ui-notice-intent'),
			intent
		);
		const icons = host.children.filter((c) =>
			c.classList.contains('ran-wp-ui-notice__icon')
		);
		assert.equal(icons.length, 1, intent);
		// The icon follows the description, as NoticeIcon prints it.
		assert.deepEqual(host.children, [description, icons[0], dismiss]);
		assert.equal(icons[0].children[0].getAttribute('d'), intent);
		assert.equal(icons[0].getAttribute('aria-hidden'), 'true');
		assert.equal(
			icons[0].hasAttribute('data-ran-booster-notice-icon'),
			false
		);
		// A clone: the template keeps its own icon.
		const original = templateContent.querySelector(
			`[data-ran-booster-notice-icon="${intent}"]`
		);
		assert.notEqual(icons[0], original);
		assert.equal(original.parentElement, templateContent);
	}

	assert.equal(notice.setIntent(host, 'neutral'), true);
	assert.equal(iconOf(host), undefined);
	assert.deepEqual(host.children, [description, dismiss]);
	assert.doesNotMatch(host.className, /notice-(info|warning|success|error)/);
	assert.match(host.className, /(^| )is-neutral( |$)/);
	assert.equal(
		host.getAttribute('data-ran-booster-ui-notice-intent'),
		'neutral'
	);
	notice.setIntent(host, 'error');
	assert.equal(host.children.length, 3);
	assert.doesNotMatch(host.className, /is-neutral/);

	const fresh = page();
	const before = fresh.host.className;
	for (const bad of ['high', 'Error', '', undefined]) {
		assert.equal(fresh.notice.setIntent(fresh.host, bad), false);
	}
	assert.equal(fresh.notice.setIntent(null, 'error'), false);
	assert.equal(fresh.host.className, before);
	assert.equal(
		fresh.host.getAttribute('data-ran-booster-ui-notice-intent'),
		'warning'
	);
	assert.equal(iconOf(fresh.host).children[0].getAttribute('d'), 'warning');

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

test('create builds static Notice markup with optional scope, neutral, and no-template handling', () => {
	const { notice } = page();
	const { host, content } = notice.create('warning', {
		className: 'ran-booster-release-candidate__warning',
		scope: 'global',
	});
	// Same classes in PHP host order, and no role/aria-live: callers announce through ranBoosterAnnounce.
	assert.deepEqual(Object.fromEntries(host.attributes), {
		class: 'notice inline ran-wp-ui-notice ran-wp-ui-box-sizing ran-booster-release-candidate__warning is-warning notice-warning',
		'data-ran-booster-ui-notice': '',
		'data-ran-booster-ui-notice-scope': 'global',
		'data-ran-booster-ui-notice-intent': 'warning',
	});
	assert.deepEqual(Object.fromEntries(content.attributes), {
		class: 'ran-wp-ui-text is-body-md ran-wp-ui-notice__description',
		'data-ran-booster-ui-notice-content': '',
	});
	// Content first, then the icon, as NoticeIcon prints it.
	assert.deepEqual(host.children[0], content);
	assert.equal(host.children.length, 2);
	assert.equal(host.children[1].getAttribute('aria-hidden'), 'true');
	assert.equal(host.children[1].children[0].getAttribute('d'), 'warning');

	const info = notice.create('info').host;
	assert.equal(info.hasAttribute('data-ran-booster-ui-notice-scope'), false);
	assert.equal(
		info.className,
		'notice inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info notice-info'
	);
	const neutral = notice.create('neutral').host;
	assert.equal(neutral.children.length, 1);
	assert.equal(neutral.className.includes('notice-neutral'), false);
	const bare = page({ template: false }).notice.create('error').host;
	assert.equal(bare.children.length, 1);
	assert.equal(bare.className.endsWith('is-error notice-error'), true);
});
