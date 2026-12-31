// Shared one-way helpers for lightweight asset tests in tests/assets/.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

export const readAsset = (relativePath) =>
	fs.readFileSync(
		new URL(`../../assets/${relativePath}`, import.meta.url),
		'utf8'
	);

export function extractFunctionSource(
	source,
	name,
	{ indent = null, async: isAsync = null } = {}
) {
	const signatures =
		indent !== null
			? [`${indent}${isAsync ? 'async ' : ''}function ${name}(`]
			: [
					`\tfunction ${name}(`,
					`\tasync function ${name}(`,
					`function ${name}(`,
					`async function ${name}(`,
				];
	let start = -1;
	for (const signature of signatures) {
		start = source.indexOf(signature);
		if (start !== -1) {
			break;
		}
	}
	assert.notEqual(start, -1, `Function ${name} must exist.`);

	const lineStart = source.lastIndexOf('\n', start) + 1;
	const lineIndent = source.slice(lineStart).match(/^[ \t]*/)[0];
	if (lineIndent) {
		const closing = `\n${lineIndent}}\n`;
		const end = source.indexOf(closing, start);
		if (end !== -1) {
			return source.slice(start, end + closing.length - 1);
		}
	}
	let depth = 0;
	for (let i = source.indexOf('{', start); i < source.length; i++) {
		if (source[i] === '{') {
			depth += 1;
		} else if (source[i] === '}' && --depth === 0) {
			return source.slice(start, i + 1);
		}
	}
	assert.fail(`Function ${name} must be complete.`);
}

export function loadFunction(source, name, dependencies = {}, options = {}) {
	const fnSource = extractFunctionSource(source, name, options);
	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${fnSource});`
	)(...Object.values(dependencies));
}

export function sprintf(template, ...args) {
	let index = 0;
	return template.replace(/%(?:(\d+)\$)?[ds]/g, (_, pos) => {
		const value = pos ? args[Number(pos) - 1] : args[index++];
		return String(value ?? '');
	});
}

export function createWpStub({ doc = null, i18n = {} } = {}) {
	return {
		domReady(callback) {
			if (doc?.readyState === 'loading') {
				doc.addEventListener('DOMContentLoaded', callback, {
					once: true,
				});
				return;
			}
			callback();
		},
		i18n: {
			__: (text) => text,
			_x: (text) => text,
			_n: (single, plural, count) => (count === 1 ? single : plural),
			_nx: (single, plural, count) => (count === 1 ? single : plural),
			sprintf,
			...i18n,
		},
	};
}

export const makeEvent = (fields = {}) => ({
	defaultPrevented: false,
	preventDefault() {
		this.defaultPrevented = true;
	},
	...fields,
});

export function runAsset(
	source,
	{
		doc = makeEl({ readyState: 'loading' }),
		win = {},
		globals = {},
		i18n,
	} = {}
) {
	const wp = win.wp ?? createWpStub({ doc, i18n });
	win.wp = wp;
	vm.runInNewContext(source, {
		document: doc,
		window: win,
		wp,
		...globals,
	});
	return { doc, win, wp };
}

export class TestCustomEvent {
	constructor(type, init = {}) {
		this.type = type;
		this.bubbles = Boolean(init.bubbles);
		this.detail = init.detail;
	}
}

export class FakeElement {
	constructor(tagName = 'div', props = {}, attrs = {}) {
		this.tagName = tagName.toUpperCase();
		this.attributes = new Map(Object.entries(attrs));
		this.children = [];
		this.parentElement = null;
		this.dataset = {};
		this.hidden = false;
		this.disabled = false;
		this.checked = false;
		this.value = '';
		this.textContent = '';
		this._connected = true;
		this.focusCount = 0;
		this.focusOptions = null;
		this.style = {};
		this.events = [];
		this._listeners = new Map();
		const { selectors, closestMap, matchers, ...rest } = props;
		this._selectors = selectors ?? null;
		this._closestMap = closestMap ?? null;
		this._matchers = matchers ?? null;
		const readClasses = () =>
			new Set(
				(this.attributes.get('class') || '')
					.split(/\s+/)
					.filter(Boolean)
			);
		const writeClasses = (set) =>
			this.attributes.set('class', [...set].join(' '));
		this.classList = {
			add: (...names) =>
				writeClasses(new Set([...readClasses(), ...names])),
			remove: (...names) =>
				writeClasses(
					new Set(
						[...readClasses()].filter((n) => !names.includes(n))
					)
				),
			toggle: (name, force) => {
				const set = readClasses();
				const next =
					force === undefined ? !set.has(name) : Boolean(force);
				set[next ? 'add' : 'delete'](name);
				writeClasses(set);
			},
			contains: (name) => readClasses().has(name),
		};
		Object.assign(this, rest);
	}
	get parentNode() {
		return this.parentElement;
	}
	set parentNode(node) {
		this.parentElement = node;
	}
	get isConnected() {
		return this._connected;
	}
	set isConnected(value) {
		this._connected = Boolean(value);
	}
	get className() {
		return this.attributes.get('class') || '';
	}
	set className(value) {
		this.attributes.set('class', String(value));
	}
	get open() {
		return this.attributes.has('open');
	}
	set open(value) {
		if (value) {
			this.attributes.set('open', '');
		} else {
			this.attributes.delete('open');
		}
	}
	hasAttribute(name) {
		return this.attributes.has(name);
	}
	getAttribute(name) {
		return this.attributes.get(name) ?? null;
	}
	setAttribute(name, value) {
		this.attributes.set(name, String(value));
	}
	removeAttribute(name) {
		this.attributes.delete(name);
	}
	toggleAttribute(name, force) {
		const next =
			force === undefined ? !this.attributes.has(name) : Boolean(force);
		if (name === 'hidden') {
			this.hidden = next;
		}
		if (next) {
			this.attributes.set(name, '');
		} else {
			this.attributes.delete(name);
		}
	}
	addEventListener(type, fn, opts) {
		const list = this._listeners.get(type) ?? [];
		list.push({ fn, once: Boolean(opts?.once) });
		this._listeners.set(type, list);
	}
	fire(type, event = {}) {
		const list = this._listeners.get(type) ?? [];
		this._listeners.set(
			type,
			list.filter((entry) => !entry.once)
		);
		list.forEach((entry) => entry.fn(event));
		return event;
	}
	dispatchEvent(event) {
		this.events.push(event);
		return true;
	}
	click() {
		return this.fire('click', makeEvent({ button: 0 }));
	}
	focus(options = null) {
		this.focusCount += 1;
		this.focusOptions = options;
	}
	select() {}
	appendChild(node) {
		node.remove?.();
		node.parentElement = this;
		this.children.push(node);
		return node;
	}
	append(...nodes) {
		nodes.forEach((node) => this.appendChild(node));
	}
	remove() {
		if (this.parentElement) {
			const siblings = this.parentElement.children;
			const index = siblings.indexOf(this);
			if (index !== -1) {
				siblings.splice(index, 1);
			}
			this.parentElement = null;
		}
	}
	replaceChildren(...nodes) {
		this.children.forEach((node) => {
			if (node && typeof node === 'object' && 'parentElement' in node) {
				node.parentElement = null;
			}
		});
		this.children = [];
		nodes.forEach((node) => {
			if (node && typeof node === 'object') {
				node.remove?.();
				node.parentElement = this;
			}
			this.children.push(node);
		});
	}
	contains(node) {
		return (
			node === this ||
			this.children.some((child) => child.contains?.(node))
		);
	}
	matches(selector) {
		const matcher = this._matchers?.[selector];
		return matcher
			? Boolean(matcher(this))
			: matchSimpleSelector(this, selector);
	}
	closest(selector) {
		if (this._closestMap) {
			return this._closestMap[selector] ?? null;
		}
		for (let node = this; node; node = node.parentElement) {
			if (node.matches?.(selector)) {
				return node;
			}
		}
		return null;
	}
	querySelector(selector) {
		if (this._selectors) {
			return this._selectors[selector] ?? null;
		}
		return this.querySelectorAll(selector)[0] ?? null;
	}
	querySelectorAll(selector) {
		const match =
			this._matchers?.[selector] ??
			((child) => matchSimpleSelector(child, selector));
		const out = [];
		const walk = (node) => {
			for (const child of node.children) {
				if (match(child)) {
					out.push(child);
				}
				walk(child);
			}
		};
		walk(this);
		return out;
	}
}

function matchSimpleSelector(node, selector) {
	return selector
		.split(',')
		.map((part) => part.trim())
		.some((part) => {
			if (/^\.[A-Za-z0-9_-]+$/.test(part)) {
				return node.classList?.contains?.(part.slice(1)) ?? false;
			}
			if (/^[A-Za-z][A-Za-z0-9-]*$/.test(part)) {
				return node.tagName === part.toUpperCase();
			}
			return false;
		});
}

export const makeEl = (props = {}, attrs = {}) =>
	new FakeElement('div', props, attrs);

export const stripCssComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');

export function parseTopLevelCssRules(css) {
	const source = stripCssComments(css);
	const rules = [];
	let cursor = 0;

	while (cursor < source.length) {
		const open = source.indexOf('{', cursor);
		if (open === -1) {
			break;
		}
		let depth = 1;
		let close = open + 1;
		while (close < source.length && depth > 0) {
			if (source[close] === '{') {
				depth += 1;
			} else if (source[close] === '}') {
				depth -= 1;
			}
			close += 1;
		}
		const rawPrelude = source.slice(cursor, open);
		const lastSemi = rawPrelude.lastIndexOf(';');
		const prelude = (
			lastSemi === -1 ? rawPrelude : rawPrelude.slice(lastSemi + 1)
		)
			.replace(/\s+/g, ' ')
			.trim();
		if (prelude && !prelude.startsWith('@')) {
			rules.push({
				selector: prelude,
				body: source.slice(open + 1, close - 1),
			});
		}
		cursor = close;
	}

	return rules;
}

export function findCssRule(rules, selector) {
	const found = rules.find((rule) => rule.selector === selector);
	assert.ok(found, `Missing CSS rule: ${selector}`);
	return found.body;
}

export function resolveColorToken(css, tokenName) {
	const source = stripCssComments(css);
	let current = tokenName;
	for (let depth = 0; depth < 10; depth += 1) {
		const match = source.match(
			new RegExp(`(?:^|[^\\w-])${current}:\\s*([^;]+);`)
		);
		assert.ok(match, `Missing CSS custom property ${current}`);
		const value = match[1].trim();
		if (!value.startsWith('var(')) {
			return value;
		}
		const inner = value.match(/^var\((--[^,)]+)/);
		assert.ok(inner, `Unparseable var() expression: ${value}`);
		current = inner[1].trim();
	}
	assert.fail(`CSS custom property resolution exceeded depth: ${tokenName}`);
}

function parseHexChannels(hex) {
	const clean = hex.replace('#', '');
	const full =
		clean.length === 3
			? clean
					.split('')
					.map((char) => char + char)
					.join('')
			: clean;
	return [0, 2, 4].map((offset) =>
		parseInt(full.slice(offset, offset + 2), 16)
	);
}

function relativeLuminance(hex) {
	const [r, g, b] = parseHexChannels(hex).map((channel) => {
		const srgb = channel / 255;
		return srgb <= 0.04045
			? srgb / 12.92
			: Math.pow((srgb + 0.055) / 1.055, 2.4);
	});
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

export function contrastRatio(hexA, hexB) {
	const l1 = relativeLuminance(hexA);
	const l2 = relativeLuminance(hexB);
	return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}
