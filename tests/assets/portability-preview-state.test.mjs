import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-portability.js', import.meta.url),
	'utf8'
);
const announceSource = fs.readFileSync(
	new URL('../../assets/ran-booster-announce.js', import.meta.url),
	'utf8'
);

function sprintf(format, ...values) {
	let next = 0;

	return format.replace(/%(?:(\d+)\$)?[ds]/g, (match, position) => {
		const index = position ? Number(position) - 1 : next++;
		return String(values[index] ?? match);
	});
}

function loadFunction(name, translations = {}) {
	const signature = `\tfunction ${name}() {`;
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, `The ${name} function must exist.`);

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

	assert.notEqual(end, -1, `The ${name} function must be complete.`);

	return Function(
		'__',
		'_n',
		'sprintf',
		`"use strict"; return (${source.slice(start, end)});`
	)(
		(message) => translations[message] || message,
		(single, plural, count) =>
			translations[count === 1 ? single : plural] ||
			(count === 1 ? single : plural),
		sprintf
	);
}

function checkbox(selector, checked = true, exportIndex = null) {
	const listeners = new Map();

	return {
		checked,
		indeterminate: false,
		listeners,
		addEventListener(type, listener) {
			listeners.set(type, listener);
		},
		getAttribute(attribute) {
			return attribute === 'data-portability-export-package-index'
				? exportIndex
				: null;
		},
		matches(candidate) {
			return candidate === selector;
		},
	};
}

function row(
	index,
	action,
	checked = true,
	type = 'Plugin',
	name = `Package ${index}`,
	identifier = `package-${index}/package.php`,
	credentialOrdinal = null,
	credentialRecovery = false
) {
	const choice =
		action === 'install' || action === 'adopt' || credentialRecovery
			? checkbox('[data-portability-select]', checked)
			: null;

	const item = {
		choice,
		getAttribute(attribute) {
			if (attribute === 'data-portability-release-review') {
				return item.releaseReview ?? null;
			}
			if (attribute === 'data-portability-release-review-nonce') {
				return item.releaseReviewNonce ?? null;
			}
			if (attribute === 'data-portability-review-nonce') {
				return item.reviewNonce ?? null;
			}
			if (attribute === 'data-portability-row') {
				return String(index);
			}
			if (attribute === 'data-portability-action') {
				return action;
			}
			if (attribute === 'data-portability-package-type') {
				return type;
			}
			if (attribute === 'data-portability-package-name') {
				return name;
			}
			if (attribute === 'data-portability-package-identifier') {
				return identifier;
			}
			if (attribute === 'data-portability-credential-ordinal') {
				return credentialOrdinal;
			}
			if (attribute === 'data-portability-credential-recovery') {
				return credentialRecovery ? 'true' : null;
			}
			if (attribute === 'data-portability-credential-provider') {
				return 'gh';
			}
			return null;
		},
		querySelector(selector) {
			if (selector === '[data-portability-target-credential]') {
				return item.targetCredential || null;
			}
			return selector === '[data-portability-select]' ? choice : null;
		},
	};
	if (choice) {
		choice.closest = () => item;
	}

	return item;
}

function exportFixture(states) {
	const master = checkbox('[data-portability-export-select-all]');
	const submit = { disabled: false };
	const count = { textContent: '' };
	const choices = states.map((checked, index) =>
		checkbox('[data-portability-export-select]', checked, String(index))
	);

	globalThis.document = {
		querySelector(selector) {
			return (
				{
					'[data-portability-export-select-all]': master,
					'[data-portability-export-submit]': submit,
					'[data-portability-export-selected-count]': count,
				}[selector] || null
			);
		},
		querySelectorAll(selector) {
			return selector === '[data-portability-export-select]'
				? choices
				: [];
		},
	};

	return { choices, count, master, submit };
}

function credentialExportFixture() {
	const packageMaster = checkbox('[data-portability-export-select-all]');
	const packages = [
		checkbox('[data-portability-export-select]', true, '0'),
		checkbox('[data-portability-export-select]', true, '1'),
	];
	const credentials = [
		checkbox('[data-portability-export-credential]', false),
		checkbox('[data-portability-export-credential]', false),
		checkbox('[data-portability-export-credential]', false),
	];
	credentials.forEach((choice) => {
		choice.disabled = false;
	});
	const rows = ['0', '1'].map((packageIndex, index) => ({
		dataset: { portabilityCredentialPackages: packageIndex },
		hidden: false,
		querySelector(selector) {
			return selector === '[data-portability-export-credential]'
				? credentials[index]
				: null;
		},
	}));
	rows.push({
		dataset: { portabilityCredentialPackages: '' },
		hidden: false,
		querySelector() {
			return null;
		},
	});
	rows.push({
		dataset: {
			portabilityCredentialPackages: '0',
			portabilityCredentialLookup: '',
		},
		hidden: false,
		querySelector(selector) {
			return selector === '[data-portability-export-credential]'
				? credentials[2]
				: null;
		},
	});
	const submit = { disabled: false };
	const events = [];
	const form = {
		dispatchEvent(event) {
			events.push(event.type);
		},
	};
	const summary = {
		dataset: {
			credentialPlural: '%d credentials',
			credentialSingular: '1 credential',
			packageOnlyTemplate: '%s, no repository credentials.',
			packagePlural: '%d packages',
			packageSingular: '1 package',
			protectedTemplate:
				'%1$s, %2$s. Credential permissions have not been assessed.',
		},
		textContent: '',
	};

	globalThis.document = {
		querySelector(selector) {
			return (
				{
					'[data-portability-export-select-all]': packageMaster,
					'[data-portability-export-submit]': submit,
					'[data-portability-export-form]': form,
					'[data-portability-export-summary]': summary,
				}[selector] || null
			);
		},
		querySelectorAll(selector) {
			return (
				{
					'[data-portability-export-select]': packages,
					'[data-portability-export-credential-row]': rows,
					'[data-portability-export-credential]': credentials,
				}[selector] || []
			);
		},
	};
	globalThis.window = {
		CustomEvent: class {
			constructor(type) {
				this.type = type;
			}
		},
	};

	return {
		credentials,
		events,
		packageMaster,
		packages,
		rows,
		summary,
	};
}

function progressButton(idleLabel, busyLabel, labelSelector) {
	const attributes = new Map();
	const classes = new Set([
		'button',
		'button-primary',
		'ran-booster-portability__progress-button',
	]);
	const label = { textContent: idleLabel };
	const button = {
		dataset: { busyLabel },
		disabled: false,
		classList: {
			contains(name) {
				return classes.has(name);
			},
			toggle(name, force) {
				if (force) {
					classes.add(name);
				} else {
					classes.delete(name);
				}
			},
		},
		getAttribute(name) {
			return attributes.get(name) ?? null;
		},
		querySelector(selector) {
			return selector === labelSelector ? label : null;
		},
		removeAttribute(name) {
			attributes.delete(name);
		},
		setAttribute(name, value) {
			attributes.set(name, value);
		},
	};

	return { button, label };
}

function renderPackageCredentialReview(
	action,
	selectedId = null,
	choices = [{ id: 'saved-profile', label: 'Saved PAT' }]
) {
	return execFileSync(
		'php',
		[
			'-r',
			'require $argv[1]; require dirname($argv[2], 2) . "/RAN/Admin/Component/StatusBadge.php"; $portability_review_rows = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR); require $argv[2];',
			fileURLToPath(
				new URL('../Support/WordPressTestStubs.php', import.meta.url)
			),
			fileURLToPath(
				new URL('../../views/portability-review.php', import.meta.url)
			),
		],
		{
			encoding: 'utf8',
			input: JSON.stringify([
				{
					name: 'Package',
					identifier: 'example/example.php',
					type: 'Plugin',
					action,
					reason: 'Repository access',
					credential: {
						choices,
						selected_id: selectedId,
						settings_url: 'https://example.test/settings',
					},
				},
			]),
		}
	);
}

function importFixture(fetchResponse, rowSets = {}, options = {}) {
	const listeners = new Map();
	const events = [];
	const forms = [];
	const htmxProcesses = [];
	const fileAttrs = new Map([
		['data-error-target', 'ran-booster-portability-file-error'],
	]);
	const file = {
		files: [{ name: 'blueprint.zip' }],
		focusCount: 0,
		focus() {
			this.focusCount += 1;
		},
		getAttribute(name) {
			return fileAttrs.get(name) ?? null;
		},
		setAttribute(name, value) {
			fileAttrs.set(name, String(value));
		},
		removeAttribute(name) {
			fileAttrs.delete(name);
		},
	};
	const passwordAttrs = new Map([
		['data-error-target', 'ran-booster-portability-import-password-error'],
	]);
	const password = {
		focusCount: 0,
		focus() {
			this.focusCount += 1;
		},
		getAttribute(name) {
			return passwordAttrs.get(name) ?? null;
		},
		setAttribute(name, value) {
			passwordAttrs.set(name, String(value));
		},
		removeAttribute(name) {
			passwordAttrs.delete(name);
		},
		matches(selector) {
			return selector === 'input[name="password"]';
		},
	};
	const fileErrorSpan = { textContent: '' };
	const fileError = {
		id: 'ran-booster-portability-file-error',
		hidden: true,
		querySelector(selector) {
			return selector === 'span' ? fileErrorSpan : null;
		},
	};
	const passwordErrorSpan = { textContent: '' };
	const passwordError = {
		id: 'ran-booster-portability-import-password-error',
		hidden: true,
		querySelector(selector) {
			return selector === 'span' ? passwordErrorSpan : null;
		},
	};
	const targetCredential = {
		matches(selector) {
			return selector === '[data-portability-target-credential]';
		},
	};
	const previewProgress = progressButton(
		'Review blueprint',
		'Reviewing blueprint…',
		'[data-portability-preview-label]'
	);
	const previewLabel = previewProgress.label;
	const previewSubmit = previewProgress.button;
	const message = {
		closest: () => null,
		className: '',
		hidden: true,
		textContent: '',
		setAttribute(name, value) {
			this[name] = value;
		},
	};
	const spoken = [];
	const announcements = [];
	const applyProgress = progressButton(
		'Apply selected changes',
		'Applying…',
		'[data-portability-apply-label]'
	);
	const apply = {
		...applyProgress.button,
		disabled: true,
		addEventListener(type, listener) {
			listeners.set(`apply:${type}`, listener);
		},
	};
	const noticeCalls = [];
	const results = {
		setAttribute(name, value) {
			this[name] = value;
		},
		clears: 0,
		items: [],
		querySelector(selector) {
			return selector === '[data-ran-booster-ui-notice]'
				? this.items.find(
						(item) =>
							item.getAttribute('data-ran-booster-ui-notice') !==
							null
					) || null
				: null;
		},
		appendChild(item) {
			this.items.push(item);
		},
		replaceChildren() {
			this.clears += 1;
			this.items = [];
		},
	};
	const applySummary = {
		children: [],
		textContent: '',
		classList: {
			add() {},
			remove() {},
		},
		replaceChildren(...children) {
			this.children = children;
			this.textContent = children
				.map((child) => child.textContent)
				.join('');
		},
	};
	const reviewError = {
		hidden: true,
		textContent:
			'The review could not be updated. Choose again or review the Blueprint before applying.',
		closest: () => null,
	};
	let html = '<table>empty</table>';
	let currentRows = [];
	let master = null;
	const selectedCount = { textContent: '' };
	const reviewAttributes = new Map();
	const reviewClasses = new Set();
	const control = (selectors, value = '') => {
		const attributes = new Map();
		return {
			attributes,
			disabled: false,
			focusCalls: 0,
			value,
			closest(selector) {
				return selector === '[data-portability-credential-group]'
					? group
					: null;
			},
			dispatchEvent() {},
			focus() {
				this.focusCalls += 1;
			},
			getAttribute(name) {
				return attributes.get(name) ?? null;
			},
			matches(selector) {
				return selectors.includes(selector);
			},
			setAttribute(name, attributeValue) {
				attributes.set(name, attributeValue);
			},
		};
	};
	const credentialActions = {
		import: control(
			[
				'[data-portability-credential-action]',
				'[data-portability-credential-refresh]',
			],
			'import'
		),
		target: control(['[data-portability-credential-action]'], 'target'),
		leave: control(
			[
				'[data-portability-credential-action]',
				'[data-portability-credential-refresh]',
			],
			'leave'
		),
	};
	const credentialTarget = control(
		[
			'[data-portability-credential-target]',
			'[data-portability-credential-refresh]',
		],
		options.targetValue || ''
	);
	credentialTarget.disabled = true;
	credentialTarget.dispatchedChanges = 0;
	credentialTarget.dispatchEvent = function () {
		this.dispatchedChanges += 1;
		listeners.get('root:change')?.({ target: this });
	};
	const group = {
		getAttribute(name) {
			return name === 'data-portability-credential-ordinal' ? '0' : null;
		},
		querySelector(selector) {
			if (selector === '[data-portability-credential-target]') {
				return credentialTarget;
			}
			if (selector === '[data-portability-credential-action]:checked') {
				return (
					Object.values(credentialActions).find(
						(action) => action.checked
					) || null
				);
			}
			const match = selector.match(
				/^\[data-portability-credential-action\]\[value="(import|target|leave)"\]$/
			);
			return match ? credentialActions[match[1]] : null;
		},
	};
	const credentialRefreshControls = [
		credentialActions.import,
		credentialActions.leave,
		credentialTarget,
	];
	const lookupControl = (selector, value) => ({
		checked: value === 'leave',
		disabled: false,
		value,
		closest(candidate) {
			return candidate === '[data-portability-lookup]'
				? lookupCard
				: null;
		},
		matches(candidate) {
			return candidate === selector;
		},
	});
	const lookupActions = Object.fromEntries(
		['import', 'target', 'leave'].map((value) => [
			value,
			lookupControl('[data-portability-lookup-action]', value),
		])
	);
	const lookupTarget = lookupControl('[data-portability-lookup-target]', '');
	lookupTarget.disabled = true;
	lookupTarget.options = (options.lookupChoices ?? ['saved-id']).map(
		(value) => ({ value, disabled: false })
	);
	const lookupAttributes = {
		'data-portability-lookup-ordinal': '0',
		'data-portability-lookup-current': options.lookupCurrent ?? '',
		'data-portability-credential-provider': 'gh',
		'data-portability-package-type': 'Public repository lookup',
		'data-portability-package-name': 'Lookup token',
		...(options.lookupReviewNonce !== null
			? {
					'data-portability-lookup-review-nonce':
						options.lookupReviewNonce ?? 'lookup-review-nonce',
				}
			: {}),
	};
	const lookupCard = {
		attributes: lookupAttributes,
		getAttribute(name) {
			return lookupAttributes[name] ?? null;
		},
		querySelector(selector) {
			if (selector === '[data-portability-lookup-target]') {
				return lookupTarget;
			}
			if (selector === '[data-portability-lookup-action]:checked') {
				return (
					Object.values(lookupActions).find(
						(action) => action.checked
					) || null
				);
			}
			const match = selector.match(
				/^\[data-portability-lookup-action\]\[value="([a-z]+)"\]$/
			);
			return match ? lookupActions[match[1]] : null;
		},
	};
	let masterWrapper = null;
	function setRows(rows) {
		currentRows = rows.map((item) => row(...item));
		master = currentRows.some((item) => item.choice)
			? checkbox('[data-portability-select-all]')
			: null;
		masterWrapper = master ? { hidden: true } : null;
		if (master) {
			master.closest = (candidate) =>
				candidate === '.ran-booster-portability__toolbar-select'
					? masterWrapper
					: null;
		}
	}
	const review = {
		classList: {
			contains(name) {
				return reviewClasses.has(name);
			},
			remove(name) {
				reviewClasses.delete(name);
			},
			toggle(name, force) {
				if (force) {
					reviewClasses.add(name);
				} else {
					reviewClasses.delete(name);
				}
			},
		},
		getAttribute(name) {
			return reviewAttributes.get(name) ?? null;
		},
		querySelector(selector) {
			if (selector === '[data-portability-select-all]') {
				return master;
			}
			if (selector === '[data-portability-selected-count]') {
				return selectedCount;
			}
			if (selector === '[data-portability-lookup-ordinal="0"]') {
				return options.lookup ? lookupCard : null;
			}
			return selector === '[data-portability-credential-ordinal="0"]'
				? group
				: null;
		},
		querySelectorAll(selector) {
			if (
				selector === '[data-portability-row][data-portability-action]'
			) {
				return currentRows;
			}
			if (selector === '[data-portability-lookup]') {
				return options.lookup ? [lookupCard] : [];
			}
			if (selector === '[data-portability-credential-group]') {
				return options.credentialGroup ? [group] : [];
			}
			if (selector === '[data-portability-credential-refresh]') {
				return [
					...credentialRefreshControls,
					...currentRows
						.map((item) => item.targetCredential)
						.filter(Boolean),
				];
			}
			if (
				selector ===
				'[data-portability-select], [data-portability-select-all]'
			) {
				return [
					...currentRows.map((item) => item.choice).filter(Boolean),
					...(master ? [master] : []),
				];
			}
			return [];
		},
		removeAttribute(name) {
			reviewAttributes.delete(name);
		},
		setAttribute(name, value) {
			reviewAttributes.set(name, String(value));
		},
		toggleAttribute(name, force) {
			if (force) {
				reviewAttributes.set(name, '');
			} else {
				reviewAttributes.delete(name);
			}
		},
	};

	Object.defineProperty(review, 'innerHTML', {
		get() {
			return html;
		},
		set(value) {
			html = value;
			const renderedRows = options.rendered
				? Array.from(
						value.matchAll(
							/<tr data-portability-row="(\d+)" data-portability-action="([a-z]+)"/g
						),
						(match) => [match[1], match[2], true]
					)
				: [];
			setRows(rowSets[value] || renderedRows);
			for (const match of value.matchAll(
				/<select([^>]*data-portability-target-credential[^>]*)>([\s\S]*?)<\/select>/g
			)) {
				const attributes = new Map(
					Array.from(
						match[1].matchAll(/([a-z-]+)="([^"]*)"/g),
						(attribute) => [attribute[1], attribute[2]]
					)
				);
				const item = currentRows.find(
					(candidate) =>
						candidate.getAttribute('data-portability-row') ===
						attributes.get('data-portability-row')
				);
				if (item) {
					item.targetCredential = {
						value:
							match[2].match(
								/<option value="([^"]*)" selected(?:="selected")?>/
							)?.[1] || '',
						getAttribute(name) {
							return attributes.get(name) ?? null;
						},
						setAttribute(name, attributeValue) {
							attributes.set(name, attributeValue);
						},
						matches(selector) {
							return (
								selector ===
									'[data-portability-target-credential]' ||
								(selector ===
									'[data-portability-credential-refresh]' &&
									match[1].includes(
										'data-portability-credential-refresh'
									))
							);
						},
					};
				}
			}
		},
	});

	const form = {
		dataset: { portabilityApplyNonce: 'apply-nonce' },
		addEventListener(type, listener) {
			listeners.set(`form:${type}`, listener);
		},
		querySelector(selector) {
			return (
				{
					'input[type="file"]': file,
					'input[name="password"]': password,
					'[data-portability-file-error]': fileError,
					'[data-portability-import-password-error]': passwordError,
					'[data-portability-preview-submit]': previewSubmit,
				}[selector] || null
			);
		},
	};
	const root = {
		addEventListener(type, listener) {
			listeners.set(`root:${type}`, listener);
		},
		querySelector(selector) {
			return (
				{
					'[data-portability-preview]': form,
					'[data-portability-review]': review,
					'[data-portability-preview-message]': message,
					'[data-portability-apply]': apply,
					'[data-portability-apply-results]': results,
					'[data-portability-apply-summary]': applySummary,
					'[data-portability-review-error]': reviewError,
				}[selector] || null
			);
		},
		querySelectorAll(selector) {
			return selector === '[data-portability-target-credential]'
				? currentRows
						.map((item) => item.targetCredential)
						.filter(Boolean)
				: [];
		},
	};

	globalThis.document = {
		getElementById(id) {
			return (
				{
					'ran-booster-portability-file-error': fileError,
					'ran-booster-portability-import-password-error':
						passwordError,
				}[id] || null
			);
		},
		dispatchEvent(event) {
			events.push(event);
		},
		createElement() {
			const attributes = new Map();
			return {
				setAttribute: (name, value) => attributes.set(name, value),
				getAttribute: (name) => attributes.get(name) ?? null,
				children: [],
				appendChild(child) {
					this.children.push(child);
					child.parentNode = this;
				},
				className: '',
				textContent: '',
			};
		},
		querySelector(selector) {
			return selector === '.ran-booster-portability' ? root : null;
		},
	};
	globalThis.FormData = class {
		constructor() {
			this.values = new Map([
				['action', ['ran_booster_preview_blueprint']],
				['nonce', ['preview-nonce']],
			]);
			forms.push(this);
		}

		append(name, value) {
			this.values.set(name, [...(this.values.get(name) || []), value]);
		}

		get(name) {
			return this.values.get(name)?.[0];
		}

		getAll(name) {
			return this.values.get(name) || [];
		}

		set(name, value) {
			this.values.set(name, [value]);
		}
	};
	globalThis.window = {
		wp: {
			a11y: {
				speak(text, politeness) {
					spoken.push(text);
					announcements.push({ text, politeness });
				},
			},
		},
		CustomEvent: class {
			constructor(type, eventOptions) {
				this.detail = eventOptions.detail;
				this.bubbles = eventOptions.bubbles;
				this.type = type;
			}
		},
		fetch: (url, requestOptions) => fetchResponse(requestOptions.body),
		ranBoosterPortability: { ajaxUrl: '/admin-ajax.php' },
		ranBoosterNotice: {
			// Records how a notice is built and redrawn: the apply results
			// must come from the shared static Notice, never hand-set classes.
			create(intent, notice) {
				const host = globalThis.document.createElement();
				const content = globalThis.document.createElement();
				host.appendChild(content);
				noticeCalls.push({ call: 'create', intent, ...notice });
				globalThis.window.ranBoosterNotice.setIntent(host, intent);
				return { host, content };
			},
			setIntent(host, intent) {
				noticeCalls.push({ call: 'setIntent', intent });
				host.setAttribute('data-ran-booster-ui-notice-intent', intent);
				return true;
			},
		},
	};
	Function('window', announceSource)(globalThis.window);
	if (options.htmx) {
		globalThis.window.htmx = {
			process(scope) {
				htmxProcesses.push(scope);
			},
		};
	}

	return {
		apply,
		applySummary,
		events,
		file,
		fileError,
		fileErrorSpan,
		form,
		forms,
		credentialActions,
		credentialRefreshControls,
		credentialTarget,
		group,
		htmxProcesses,
		listeners,
		lookupActions,
		lookupCard,
		lookupTarget,
		master: () => master,
		masterWrapper: () => masterWrapper,
		selectedCount,
		noticeCalls,
		message,
		announcements,
		spoken,
		password,
		passwordError,
		passwordErrorSpan,
		applyLabel: applyProgress.label,
		previewLabel,
		previewSubmit,
		results,
		review,
		reviewError,
		rows: () => currentRows,
		swapRows(rows) {
			setRows(rows);
		},
		targetCredential,
	};
}

function success(html = '<table>review</table>', data = {}) {
	return {
		json: async () => ({
			success: true,
			data: { html, ...data },
		}),
	};
}

function tick() {
	return new Promise((resolve) => setImmediate(resolve));
}

function cleanup() {
	delete globalThis.document;
	delete globalThis.FormData;
	delete globalThis.window;
}

test('export master selection reflects checked, unchecked and mixed rows', () => {
	const state = exportFixture([true, false]);

	try {
		loadFunction('initPortabilityExportSelection')();

		assert.equal(state.master.checked, false);
		assert.equal(state.master.indeterminate, true);
		assert.equal(state.count.textContent, '1 selected');

		state.choices[1].checked = true;
		state.choices[1].listeners.get('change')();
		assert.equal(state.master.checked, true);
		assert.equal(state.master.indeterminate, false);
		assert.equal(state.count.textContent, '2 selected');

		state.master.checked = false;
		state.master.listeners.get('change')();
		assert.deepEqual(
			state.choices.map((choice) => choice.checked),
			[false, false]
		);
		assert.equal(state.master.indeterminate, false);
		assert.equal(state.submit.disabled, true);
		assert.equal(state.count.textContent, '0 selected');
	} finally {
		cleanup();
	}
});

test('credential export selection follows package relevance and reports selected profiles', () => {
	const state = credentialExportFixture();

	try {
		loadFunction('initPortabilityExportSelection')();
		assert.equal(
			state.summary.textContent,
			'2 packages, no repository credentials.'
		);
		assert.equal(state.rows[2].hidden, false);

		state.credentials[0].checked = true;
		state.credentials[0].listeners.get('change')();
		assert.equal(
			state.summary.textContent,
			'2 packages, 1 credential. Credential permissions have not been assessed.'
		);

		state.credentials[2].checked = true;
		state.packages[0].checked = false;
		state.packages[0].listeners.get('change')();
		assert.equal(state.rows[0].hidden, true);
		assert.equal(state.credentials[0].checked, false);
		assert.equal(state.credentials[0].disabled, true);
		assert.equal(state.rows[2].hidden, false);
		// The lookup profile travels without a package.
		assert.equal(state.rows[3].hidden, false);
		assert.equal(state.credentials[2].disabled, false);
		assert.equal(state.credentials[2].checked, true);
		state.credentials[2].checked = false;
		assert.deepEqual(state.events, [
			'ran-booster:portability-credentials-changed',
		]);

		state.credentials[1].checked = true;
		state.credentials[1].listeners.get('change')();
		assert.equal(state.credentials[1].checked, true);
		assert.equal(
			state.summary.textContent,
			'1 package, 1 credential. Credential permissions have not been assessed.'
		);
	} finally {
		cleanup();
	}
});

test('changing the artifact or password resets saved import choices', async () => {
	const state = importFixture(async () => success(), {
		'<table>review</table>': [['0', 'install', true]],
	});

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		state.listeners.get('root:change')({
			target: state.credentialActions.import,
		});
		await tick();
		assert.equal(
			state.forms.at(-1).get('credential_decisions[0][action]'),
			'import'
		);

		state.rows()[0].choice.checked = false;
		state.listeners.get('root:change')({ target: state.rows()[0].choice });
		assert.equal(state.apply.disabled, true);

		state.listeners.get('form:change')({ target: state.file });
		assert.equal(state.review.innerHTML, '<table>empty</table>');
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(state.rows()[0].choice.checked, true);
		assert.equal(
			state.forms.at(-1).get('credential_decisions[0][action]'),
			undefined
		);

		state.listeners.get('root:change')({
			target: state.credentialActions.import,
		});
		await tick();
		state.rows()[0].choice.checked = false;
		state.listeners.get('root:change')({ target: state.rows()[0].choice });
		state.listeners.get('form:input')({ target: state.password });
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(state.rows()[0].choice.checked, true);
		assert.equal(
			state.forms.at(-1).get('credential_decisions[0][action]'),
			undefined
		);
	} finally {
		cleanup();
	}
});

for (const change of ['file', 'password']) {
	test(`changing ${change} invalidates a delayed review and credential refresh`, async () => {
		let finish;
		let aborted = false;
		const state = importFixture(
			() =>
				new Promise((resolve) => {
					finish = resolve;
				}),
			{
				'<table>old</table>': [['0', 'install', true]],
			}
		);
		try {
			loadFunction('initPortabilityPreview')();
			state.listeners.get('form:submit')({ preventDefault() {} });
			if (change === 'file') {
				state.file.files = [{ name: 'new.zip' }];
				state.listeners.get('form:change')({ target: state.file });
			} else {
				state.listeners.get('form:input')({ target: state.password });
			}
			finish(success('<table>old</table>'));
			await tick();
			assert.equal(state.review.innerHTML, '<table>empty</table>');
			assert.equal(state.apply.disabled, true);
			assert.equal(state.previewSubmit.getAttribute('aria-busy'), null);
			// Only the progress line was spoken; the stale review stays silent.
			assert.deepEqual(state.announcements, [
				{ text: 'Reviewing blueprint…', politeness: 'polite' },
			]);
			const detail = {
				requestConfig: { elt: state.credentialActions.import },
				xhr: {
					abort() {
						aborted = true;
					},
				},
			};
			state.listeners.get('root:htmx:beforeRequest')({ detail });
			state.listeners.get('form:change')({ target: state.file });
			state.listeners.get('root:htmx:beforeSwap')({ detail });
			state.listeners.get('root:htmx:afterSwap')({ detail });
			assert.equal(aborted, true);
			assert.equal(detail.shouldSwap, false);
			assert.equal(state.review.innerHTML, '<table>empty</table>');
			assert.equal(state.apply.disabled, true);
		} finally {
			cleanup();
		}
	});
}

test('preview shows the shared busy state and restores it after success', async () => {
	let finishFetch;
	const state = importFixture(
		() =>
			new Promise((resolve) => {
				finishFetch = resolve;
			})
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });

		assert.equal(state.previewSubmit.disabled, true);
		assert.equal(state.previewSubmit.getAttribute('aria-busy'), 'true');
		assert.equal(state.previewSubmit.getAttribute('aria-disabled'), 'true');
		assert.equal(
			state.previewSubmit.classList.contains(
				'ran-booster-update-is-active'
			),
			true
		);
		assert.equal(state.previewLabel.textContent, 'Reviewing blueprint…');

		finishFetch(success());
		await tick();

		assert.equal(state.previewSubmit.disabled, false);
		assert.equal(state.previewSubmit.getAttribute('aria-busy'), null);
		assert.equal(state.previewSubmit.getAttribute('aria-disabled'), null);
		assert.equal(
			state.previewSubmit.classList.contains(
				'ran-booster-update-is-active'
			),
			false
		);
		assert.equal(state.previewLabel.textContent, 'Review blueprint');
		assert.equal(state.events.length, 1);
		assert.equal(
			state.events[0].type,
			'ran-booster:admin-mutation-success'
		);
		assert.deepEqual(state.events[0].detail, {
			message: 'Blueprint reviewed.',
		});
		assert.equal(state.message.textContent, 'Blueprint reviewed.');
		assert.equal(state.message.hidden, false);
		assert.equal(state.message['aria-live'], undefined);
		assert.deepEqual(state.announcements, [
			{ text: 'Reviewing blueprint…', politeness: 'polite' },
			{ text: 'Blueprint reviewed.', politeness: 'polite' },
		]);
	} finally {
		cleanup();
	}
});

test('a failed preview cannot leave an older review actionable', async () => {
	let finishFetch;
	const state = importFixture(
		() =>
			new Promise((resolve) => {
				finishFetch = resolve;
			})
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.review.innerHTML = '<table>stale</table>';
		state.apply.disabled = false;
		state.listeners.get('form:submit')({ preventDefault() {} });

		assert.equal(state.review.innerHTML, '<table>empty</table>');
		assert.equal(state.apply.disabled, true);
		assert.equal(state.results.clears, 1);
		assert.equal(state.previewSubmit.disabled, true);
		assert.equal(state.previewSubmit.getAttribute('aria-busy'), 'true');

		finishFetch({
			json: async () => ({
				success: false,
				data: { message: 'Safe blueprint read error.' },
			}),
		});
		await tick();

		assert.equal(state.message.textContent, 'Safe blueprint read error.');
		assert.equal(state.message.hidden, false);
		assert.equal(state.review.innerHTML, '<table>empty</table>');
		assert.equal(state.apply.disabled, true);
		assert.equal(state.previewSubmit.disabled, false);
		assert.equal(state.previewSubmit.getAttribute('aria-busy'), null);
		assert.equal(
			state.previewSubmit.classList.contains(
				'ran-booster-update-is-active'
			),
			false
		);
		assert.equal(state.previewLabel.textContent, 'Review blueprint');
	} finally {
		cleanup();
	}
});

test('import master and apply state follow only checked actionable rows', async () => {
	const state = importFixture(async () => success(), {
		'<table>review</table>': [
			['0', 'install', true],
			['1', 'adopt', true],
			['2', 'protected', false],
		],
	});

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		assert.equal(state.master().checked, true);
		assert.equal(state.apply.disabled, false);
		assert.equal(state.selectedCount.textContent, '2 selected');

		state.rows()[0].choice.checked = false;
		state.listeners.get('root:change')({ target: state.rows()[0].choice });
		assert.equal(state.master().checked, false);
		assert.equal(state.master().indeterminate, true);
		assert.equal(state.selectedCount.textContent, '1 selected');

		state.master().checked = false;
		state.listeners.get('root:change')({ target: state.master() });
		assert.equal(state.rows()[1].choice.checked, false);
		assert.equal(state.master().indeterminate, false);
		assert.equal(state.apply.disabled, true);
		assert.equal(state.selectedCount.textContent, '0 selected');

		state.master().checked = true;
		state.listeners.get('root:change')({ target: state.master() });
		assert.equal(state.rows()[0].choice.checked, true);
		assert.equal(state.rows()[1].choice.checked, true);
		assert.equal(state.apply.disabled, false);
	} finally {
		cleanup();
	}
});

test('target credential previews preserve known choices and keep new defaults', async () => {
	let previews = 0;
	const state = importFixture(
		async () =>
			success(
				++previews === 1
					? '<table>first</table>'
					: '<table>second</table>'
			),
		{
			'<table>first</table>': [
				['0', 'install', true],
				['1', 'adopt', true],
			],
			'<table>second</table>': [
				['0', 'install', true],
				['1', 'adopt', true],
				['2', 'install', true],
			],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		state.rows()[0].choice.checked = false;
		state.listeners.get('root:change')({ target: state.rows()[0].choice });
		state.listeners.get('root:change')({
			target: state.targetCredential,
		});
		await tick();

		assert.deepEqual(
			state.rows().map((item) => item.choice.checked),
			[false, true, true]
		);
		assert.equal(state.master().indeterminate, true);
	} finally {
		cleanup();
	}
});

test('HTMX credential refresh keeps the full review and restores selections after a narrow swap', async () => {
	const state = importFixture(
		async () => success('<table>review</table>'),
		{
			'<table>review</table>': [
				[
					'0',
					'install',
					true,
					'Plugin',
					'Package 0',
					'package-0/package.php',
					'0',
				],
				['1', 'adopt', true],
			],
		},
		{ htmx: true }
	);

	try {
		loadFunction('initPortabilityPreview')();
		assert.deepEqual(
			state.credentialRefreshControls.map((control) =>
				control.getAttribute('hx-post')
			),
			['/admin-ajax.php', '/admin-ajax.php', '/admin-ajax.php']
		);
		assert.deepEqual(state.htmxProcesses, [state.review]);

		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.deepEqual(state.htmxProcesses, [state.review, state.review]);
		assert.equal(state.apply.disabled, false);

		state.rows()[0].choice.checked = false;
		state.listeners.get('root:change')({ target: state.rows()[0].choice });
		const fullReview = state.review.innerHTML;
		state.listeners.get('root:change')({
			target: state.credentialActions.import,
		});
		assert.equal(state.apply.disabled, true);
		assert.equal(state.review.innerHTML, fullReview);

		const xhr = {};
		const refreshDetail = {
			requestConfig: { elt: state.credentialActions.import },
			xhr,
		};
		state.listeners.get('root:htmx:beforeRequest')({
			detail: refreshDetail,
		});
		assert.equal(state.review.innerHTML, fullReview);
		assert.equal(state.review.getAttribute('aria-busy'), 'true');
		assert.equal(state.review.classList.contains('is-updating'), true);
		assert.equal(state.apply.disabled, true);
		assert.equal(state.rows()[0].choice.disabled, true);

		const resultClears = state.results.clears;
		state.swapRows([
			[
				'0',
				'install',
				true,
				'Plugin',
				'Package 0',
				'package-0/package.php',
				'0',
			],
			['1', 'adopt', true],
			['2', 'install', true],
		]);
		state.listeners.get('root:htmx:afterSwap')({ detail: refreshDetail });

		assert.equal(state.review.innerHTML, fullReview);
		assert.deepEqual(
			state.rows().map((item) => item.choice.checked),
			[false, true, true]
		);
		assert.equal(state.master().indeterminate, true);
		assert.equal(state.apply.disabled, false);
		assert.equal(state.review.getAttribute('aria-busy'), null);
		assert.equal(state.review.classList.contains('is-updating'), false);
		assert.equal(state.reviewError.hidden, true);
		assert.equal(state.results.clears, resultClears + 1);
	} finally {
		cleanup();
	}
});

test('failed HTMX credential refresh retains the review and keeps Apply disabled', async () => {
	const state = importFixture(
		async () => success('<table>review</table>'),
		{
			'<table>review</table>': [['0', 'install', true]],
		},
		{ htmx: true }
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const fullReview = state.review.innerHTML;
		state.results.items.push({ retained: true });

		state.listeners.get('root:change')({
			target: state.credentialActions.leave,
		});
		const xhr = {};
		const refreshDetail = {
			requestConfig: { elt: state.credentialActions.leave },
			xhr,
		};
		state.listeners.get('root:htmx:beforeRequest')({
			detail: refreshDetail,
		});
		assert.equal(state.review.getAttribute('aria-busy'), 'true');
		assert.equal(state.rows()[0].choice.disabled, true);
		state.announcements.length = 0;
		state.listeners.get('root:htmx:afterRequest')({
			detail: { ...refreshDetail, successful: false },
		});

		assert.equal(state.review.innerHTML, fullReview);
		assert.equal(state.rows().length, 1);
		assert.equal(state.rows()[0].choice.disabled, false);
		assert.equal(state.apply.disabled, true);
		assert.equal(state.reviewError.hidden, false);
		assert.deepEqual(state.announcements, [
			{
				text: state.reviewError.textContent,
				politeness: 'assertive',
			},
		]);
		assert.equal(state.review.getAttribute('aria-busy'), null);
		assert.equal(state.review.classList.contains('is-updating'), false);
		assert.deepEqual(state.results.items, [{ retained: true }]);
	} finally {
		cleanup();
	}
});

test('target action without an ID only reveals and focuses its select', async () => {
	const state = importFixture(
		async () => success('<table>review</table>'),
		{
			'<table>review</table>': [
				[
					'0',
					'install',
					true,
					'Plugin',
					'Package 0',
					'package-0/package.php',
					'0',
				],
			],
		},
		{ htmx: true }
	);

	try {
		loadFunction('initPortabilityPreview', {
			'%d package change': '%d modification de paquet',
			'%d package changes': '%d modifications de paquet',
			'%d repository credential': '%d identifiant de dépôt',
			'%d repository credentials': '%d identifiants de dépôt',
			'%d saved credential': '%d identifiant enregistré',
			'%d saved credentials': '%d identifiants enregistrés',
			'Package changes: %d': 'パッケージ変更: %d。',
			'Credentials to import: %d': 'インポートする認証情報: %d。',
			'Saved credentials to use: %d': '使用する保存済み認証情報: %d。',
			'Deployment will remain Disabled.':
				'Le déploiement restera désactivé.',
			'Credential permissions have not been assessed.':
				'Les autorisations des identifiants n’ont pas été évaluées.',
		})();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const formCount = state.forms.length;
		const fullReview = state.review.innerHTML;

		state.listeners.get('root:change')({
			target: state.credentialActions.target,
		});
		assert.equal(state.credentialTarget.disabled, false);
		assert.equal(state.credentialTarget.focusCalls, 1);
		assert.equal(state.credentialTarget.dispatchedChanges, 0);
		assert.equal(state.forms.length, formCount);
		assert.equal(state.review.innerHTML, fullReview);
		assert.equal(state.apply.disabled, true);
		assert.equal(
			state.applySummary.textContent,
			'パッケージ変更: 1。 インポートする認証情報: 0。 使用する保存済み認証情報: 0。 Le déploiement restera désactivé. Les autorisations des identifiants n’ont pas été évaluées. '
		);

		state.credentialTarget.value = 'target-profile';
		state.listeners.get('root:change')({
			target: state.credentialActions.target,
		});
		assert.equal(state.credentialTarget.dispatchedChanges, 1);
		assert.equal(state.credentialTarget.focusCalls, 1);
		assert.equal(state.forms.length, formCount);
		assert.equal(state.apply.disabled, true);
		assert.equal(
			state.applySummary.textContent,
			'パッケージ変更: 1。 インポートする認証情報: 0。 使用する保存済み認証情報: 1。 Le déploiement restera désactivé. Les autorisations des identifiants n’ont pas été évaluées. '
		);
	} finally {
		cleanup();
	}
});

test('credential decisions have no default and the same exact choice reaches Preview and Apply', async () => {
	const submitted = [];
	const state = importFixture(
		async (data) => {
			submitted.push(data);
			return data.get('action') === 'ran_booster_apply_blueprint'
				? success('', {
						credential_state: 'transferred_available',
						message: 'Applied.',
						status: 'installed',
					})
				: success();
		},
		{
			'<table>review</table>': [
				[
					'0',
					'install',
					true,
					'Plugin',
					'Package 0',
					'package-0/package.php',
					'0',
				],
			],
		}
	);
	const target = { disabled: true, value: '' };
	const group = {
		getAttribute(name) {
			return name === 'data-portability-credential-ordinal' ? '0' : null;
		},
		querySelector(selector) {
			return selector === '[data-portability-credential-target]'
				? target
				: null;
		},
	};
	const importChoice = {
		value: 'import',
		closest() {
			return group;
		},
		matches(selector) {
			return selector === '[data-portability-credential-action]';
		},
	};

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(
			submitted[0].get('credential_decisions[0][action]'),
			undefined
		);

		state.listeners.get('root:change')({ target: importChoice });
		await tick();
		assert.equal(
			submitted[1].get('credential_decisions[0][action]'),
			'import'
		);
		assert.equal(
			submitted[1].get('credential_decisions[0][target_id]'),
			undefined
		);

		state.listeners.get('apply:click')();
		await tick();
		assert.equal(
			submitted[2].get('credential_decisions[0][action]'),
			'import'
		);
		assert.equal(
			state.results.items[0].children[0].children[1].textContent,
			'Transferred credential is available on this site.'
		);
	} finally {
		cleanup();
	}
});

test('managed credential recovery enables Apply without claiming a package change', async () => {
	const submitted = [];
	const state = importFixture(
		async (data) => {
			submitted.push(data);
			return data.get('action') === 'ran_booster_apply_blueprint'
				? success('', {
						credential_state: 'transferred_available',
						message:
							'The repository credential is available on this site. The managed package settings were not changed.',
						status: 'credential_available',
					})
				: success(
						data.get('credential_decisions[0][action]') === 'import'
							? '<table>managed recovery</table>'
							: '<table>managed</table>'
					);
		},
		{
			'<table>managed</table>': [
				[
					'0',
					'managed',
					true,
					'Plugin',
					'Package 0',
					'package-0/package.php',
					'0',
					false,
				],
			],
			'<table>managed recovery</table>': [
				[
					'0',
					'managed',
					true,
					'Plugin',
					'Package 0',
					'package-0/package.php',
					'0',
					true,
				],
			],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(state.apply.disabled, true);

		state.listeners.get('root:change')({
			target: state.credentialActions.import,
		});
		await tick();
		assert.equal(state.apply.disabled, false);
		assert.equal(
			state.applySummary.textContent,
			'Package changes: 0 Credentials to import: 1 Saved credentials to use: 0 Managed package settings will remain unchanged. Credential permissions have not been assessed. '
		);
		assert.equal(state.applySummary.children.length, 5);
		assert.equal(
			state.applySummary.children[0].textContent,
			'Package changes: 0 '
		);

		await state.listeners.get('apply:click')();
		const applyData = submitted.find(
			(data) => data.get('action') === 'ran_booster_apply_blueprint'
		);
		assert.ok(applyData);
		assert.equal(applyData.get('row'), '0');
		assert.equal(applyData.get('review_action'), 'managed');
		assert.equal(
			applyData.get('credential_decisions[0][action]'),
			'import'
		);
		assert.equal(
			state.results.items[0].getAttribute(
				'data-ran-booster-ui-notice-intent'
			),
			'success'
		);
		assert.equal(
			state.results.items[0].children[0].children[1].textContent,
			'Transferred credential is available on this site.'
		);
	} finally {
		cleanup();
	}
});

test('apply sends only selected rows serially and preserves choices on review', async () => {
	const applied = [];
	let finishApply;
	let finishReview;
	let previews = 0;
	const state = importFixture(
		(data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				applied.push({
					adopt: data.get('adopt'),
					row: data.get('row'),
				});
				return new Promise((resolve) => {
					finishApply = () =>
						resolve(
							success('', {
								message: 'Applied.',
								status: 'installed',
							})
						);
				});
			}
			if (++previews === 1) {
				return success('<table>review</table>');
			}
			return new Promise((resolve) => {
				finishReview = () => resolve(success('<table>review</table>'));
			});
		},
		{
			'<table>review</table>': [
				['0', 'install', true],
				['1', 'adopt', true],
			],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		state.rows()[0].choice.checked = false;
		state.listeners.get('root:change')({ target: state.rows()[0].choice });
		const applying = state.listeners.get('apply:click')();

		assert.equal(state.apply.disabled, true);
		assert.equal(state.apply.getAttribute('aria-busy'), 'true');
		assert.equal(state.apply.getAttribute('aria-disabled'), 'true');
		assert.equal(
			state.apply.classList.contains('ran-booster-update-is-active'),
			true
		);
		assert.equal(state.applyLabel.textContent, 'Applying…');

		await state.listeners.get('apply:click')();
		assert.equal(applied.length, 1);

		finishApply();
		await tick();
		assert.equal(
			state.results.items[0].children[0].children[0].textContent,
			'Plugin “Package 1” (package-1/package.php) — Applied.'
		);
		assert.equal(state.apply.getAttribute('aria-busy'), 'true');
		assert.equal(state.applyLabel.textContent, 'Applying…');
		assert.equal(state.previewSubmit.getAttribute('aria-busy'), null);
		assert.equal(state.previewLabel.textContent, 'Review blueprint');

		finishReview();
		await applying;

		assert.deepEqual(applied, [{ adopt: '1', row: '1' }]);
		assert.deepEqual(
			state.rows().map((item) => item.choice.checked),
			[false, true]
		);
		assert.equal(state.master().indeterminate, true);
		assert.equal(state.apply.disabled, false);
		assert.equal(state.apply.getAttribute('aria-busy'), null);
		assert.equal(state.apply.getAttribute('aria-disabled'), null);
		assert.equal(
			state.apply.classList.contains('ran-booster-update-is-active'),
			false
		);
		assert.equal(state.applyLabel.textContent, 'Apply selected changes');
		assert.equal(
			state.results.items.at(-1).textContent,
			'All selected changes were applied.'
		);
		assert.equal(state.results['aria-live'], undefined);
		assert.equal(
			state.spoken.filter((text) => text.includes('changes were applied'))
				.length,
			1
		);
	} finally {
		cleanup();
	}
});

function chooseLookup(state, action, target = '') {
	Object.values(state.lookupActions).forEach((control) => {
		control.checked = control.value === action;
	});
	state.lookupTarget.value = target;
	state.listeners.get('root:change')({
		target: state.lookupActions[action],
	});
}

test('a lookup decision alone enables Apply and runs after no package rows with its reviewed current profile', async () => {
	const applied = [];
	const state = importFixture(
		(data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				applied.push(Object.fromEntries(data.values));
				state.lookupCard.attributes['data-portability-lookup-current'] =
					'imported-id';
				return success('', {
					message:
						'Public repository lookup now uses this credential.',
					status: 'lookup_set',
				});
			}
			return success('<table>review</table>');
		},
		{ '<table>review</table>': [] },
		{ lookup: true }
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(state.apply.disabled, true);

		chooseLookup(state, 'target');
		assert.equal(state.lookupTarget.disabled, false);
		assert.equal(state.apply.disabled, true);
		chooseLookup(state, 'import');
		assert.equal(state.lookupTarget.disabled, true);
		assert.equal(state.apply.disabled, false);
		assert.match(
			state.applySummary.textContent,
			/Public repository lookup changes: 1/
		);

		await state.listeners.get('apply:click')();

		assert.deepEqual(applied, [
			{
				action: ['ran_booster_apply_blueprint'],
				nonce: ['apply-nonce'],
				lookup: ['0'],
				lookup_action: ['import'],
				lookup_expected: [''],
				lookup_review_nonce: ['lookup-review-nonce'],
			},
		]);
		assert.equal(
			state.results.items[0].children[0].children[0].textContent,
			'Public repository lookup “Lookup token” — Public repository lookup now uses this credential.'
		);
		assert.equal(
			state.results.items.at(-1).textContent,
			'All selected changes were applied.'
		);
		// The applied decision no longer matches the target's lookup, so it is not offered again.
		assert.equal(state.apply.disabled, true);
	} finally {
		cleanup();
	}
});

test('a saved lookup choice carries its target and a changed lookup drops the decision on review', async () => {
	const applied = [];
	const state = importFixture(
		(data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				applied.push(Object.fromEntries(data.values));
				return success('', {
					message:
						'Public repository lookup changed on this site. Review the Blueprint again.',
					status: 'changed',
				});
			}
			return success('<table>review</table>');
		},
		{ '<table>review</table>': [['0', 'install', false]] },
		{ lookup: true, lookupCurrent: 'old-id' }
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		chooseLookup(state, 'target', 'saved-id');
		state.listeners.get('root:change')({ target: state.lookupTarget });

		await state.listeners.get('apply:click')();

		assert.deepEqual(
			applied.map((data) => [
				data.row,
				data.lookup_action,
				data.lookup_target_id,
				data.lookup_expected,
				data.lookup_review_nonce,
			]),
			[
				[
					undefined,
					['target'],
					['saved-id'],
					['old-id'],
					['lookup-review-nonce'],
				],
			]
		);
		assert.notEqual(
			state.results.items.at(-1).textContent,
			'All selected changes were applied.'
		);
		assert.equal(state.noticeCalls.at(-1).intent, 'warning');
		assert.equal(state.lookupActions.target.checked, true);
		assert.equal(state.apply.disabled, false);

		state.lookupCard.attributes['data-portability-lookup-current'] =
			'other-id';
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(state.apply.disabled, true);
	} finally {
		cleanup();
	}
});

test('a lookup import counts in the summary, a lost response is unconfirmed and a refusal is never a success', async () => {
	const responses = [
		{
			json: async () => {
				throw new SyntaxError('Unexpected end of JSON input');
			},
		},
		success('', {
			message:
				'Public repository lookup is unavailable for this Git provider on this site.',
			status: 'provider_unavailable',
		}),
	];
	const state = importFixture(
		(data) =>
			data.get('action') === 'ran_booster_apply_blueprint'
				? responses.shift()
				: success('<table>review</table>'),
		{ '<table>review</table>': [] },
		{ lookup: true }
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		chooseLookup(state, 'import');
		assert.match(
			state.applySummary.textContent,
			/Credentials to import: 1/
		);
		assert.match(
			state.applySummary.textContent,
			/Saved credentials to use: 0/
		);

		await state.listeners.get('apply:click')();
		assert.match(
			state.results.items[0].children[0].children[0].textContent,
			/could not confirm whether public repository lookup changed/
		);
		assert.equal(state.noticeCalls.at(-1).intent, 'warning');
		assert.notEqual(
			state.results.items.at(-1).textContent,
			'All selected changes were applied.'
		);

		// The live setting is unchanged on review, so the decision stands and can be retried.
		assert.equal(state.apply.disabled, false);
		await state.listeners.get('apply:click')();
		assert.equal(state.noticeCalls.at(-1).intent, 'error');
		assert.ok(
			state.noticeCalls.every(({ intent }) => intent !== 'success')
		);
	} finally {
		cleanup();
	}
});

test('lookup apply reads the latest card review nonce and surfaces skipped review-nonce refusals as warnings', async () => {
	const applied = [];
	const state = importFixture(
		(data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				applied.push(Object.fromEntries(data.values));
				return success('', {
					status: 'skipped',
					message:
						'The reviewed selection changed or expired. Review the Blueprint again.',
					credential_state: 'none',
				});
			}
			return success('<table>review</table>');
		},
		{ '<table>review</table>': [] },
		{ lookup: true, lookupReviewNonce: 'initial-lookup-nonce' }
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		chooseLookup(state, 'import');

		// Simulate a refreshed card nonce before Apply runs.
		state.lookupCard.attributes['data-portability-lookup-review-nonce'] =
			'refreshed-lookup-nonce';
		await state.listeners.get('apply:click')();

		assert.deepEqual(applied[0].lookup_review_nonce, [
			'refreshed-lookup-nonce',
		]);
		assert.equal(state.noticeCalls.at(-1).intent, 'warning');
		assert.match(
			state.results.items[0].children[0].children[0].textContent,
			/reviewed selection changed or expired/
		);
		assert.notEqual(
			state.results.items.at(-1).textContent,
			'All selected changes were applied.'
		);

		// Missing card review nonce omits lookup_review_nonce so the server fails closed cleanly.
		delete state.lookupCard.attributes[
			'data-portability-lookup-review-nonce'
		];
		await state.listeners.get('apply:click')();
		assert.equal(applied[1].lookup_review_nonce, undefined);
	} finally {
		cleanup();
	}
});

test('a saved lookup choice that disappears on review is dropped rather than left blank', async () => {
	const state = importFixture(
		() => success('<table>review</table>'),
		{ '<table>review</table>': [] },
		{
			lookup: true,
			lookupCurrent: 'old-id',
			lookupChoices: ['saved-id', 'other-id'],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		chooseLookup(state, 'target', 'saved-id');
		assert.equal(state.apply.disabled, false);
		assert.match(
			state.applySummary.textContent,
			/Saved credentials to use: 1/
		);

		state.lookupTarget.options = [{ value: 'other-id', disabled: false }];
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(state.apply.disabled, true);
	} finally {
		cleanup();
	}
});

test('one saved profile chosen on a package card and a lookup card counts once', async () => {
	const state = importFixture(
		() => success('<table>review</table>'),
		{
			'<table>review</table>': [
				[
					'0',
					'install',
					true,
					'Plugin',
					'Package 0',
					'package-0/package.php',
					'0',
				],
			],
		},
		{ lookup: true, lookupCurrent: 'old-id' }
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		state.credentialTarget.value = 'saved-id';
		state.listeners.get('root:change')({
			target: state.credentialActions.target,
		});
		await tick();
		chooseLookup(state, 'target', 'saved-id');
		assert.match(
			state.applySummary.textContent,
			/Saved credentials to use: 1/
		);
		chooseLookup(state, 'target', 'other-id');
		assert.match(
			state.applySummary.textContent,
			/Saved credentials to use: 2/
		);
	} finally {
		cleanup();
	}
});

test('an HTMX credential refresh updates the lookup card and drops a disappeared saved choice', async () => {
	const state = importFixture(
		async () => success('<table>review</table>'),
		{ '<table>review</table>': [] },
		{
			htmx: true,
			lookup: true,
			lookupCurrent: 'old-id',
			lookupChoices: ['saved-id', 'other-id'],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		chooseLookup(state, 'target', 'saved-id');
		assert.equal(state.apply.disabled, false);

		const refreshDetail = {
			requestConfig: { elt: state.credentialActions.import },
			xhr: {},
		};
		state.listeners.get('root:htmx:beforeRequest')({
			detail: refreshDetail,
		});
		// The out-of-band swap replaces the lookup card without that saved profile.
		state.lookupTarget.options = [{ value: 'other-id', disabled: false }];
		state.listeners.get('root:htmx:afterSwap')({ detail: refreshDetail });

		assert.equal(state.apply.disabled, true);
		assert.doesNotMatch(
			state.applySummary.textContent,
			/Public repository lookup changes/
		);
	} finally {
		cleanup();
	}
});

test('each Apply request carries its complete selected subset and later Apply reads a fresh selection', async () => {
	const submitted = [];
	let finishFirst;
	const state = importFixture(
		(data) => {
			if (data.get('action') !== 'ran_booster_apply_blueprint') {
				return success('<table>review</table>');
			}
			submitted.push({
				row: data.get('row'),
				selected: data.getAll('selected_rows[]'),
				releaseReview: data.get('release_review') ?? null,
				releaseReviewNonce: data.get('release_review_nonce') ?? null,
			});
			if (submitted.length === 1) {
				return new Promise((resolve) => {
					finishFirst = () =>
						resolve(success('', { status: 'installed' }));
				});
			}
			return success('', { status: 'installed' });
		},
		{
			'<table>review</table>': [
				['2', 'install', true],
				['5', 'install', true],
				['9', 'adopt', true],
			],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		await state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		state.rows()[1].choice.checked = false;
		state.listeners.get('root:change')({ target: state.rows()[1].choice });
		state.rows()[2].releaseReview = JSON.stringify({ release_id: '366' });
		state.rows()[2].releaseReviewNonce = 'release-review-nonce';
		const applying = state.listeners.get('apply:click')();
		assert.deepEqual(submitted, [
			{
				row: '2',
				selected: ['2', '9'],
				releaseReview: null,
				releaseReviewNonce: null,
			},
		]);
		state.rows()[2].releaseReview = 'changed-after-apply-start';
		// Changing a checkbox during the batch cannot change its declared subset.
		state.rows()[2].choice.checked = false;
		finishFirst();
		await applying;
		assert.deepEqual(submitted, [
			{
				row: '2',
				selected: ['2', '9'],
				releaseReview: null,
				releaseReviewNonce: null,
			},
			{
				row: '9',
				selected: ['2', '9'],
				releaseReview: JSON.stringify({ release_id: '366' }),
				releaseReviewNonce: 'release-review-nonce',
			},
		]);

		state.rows().forEach((item, index) => {
			item.choice.checked = index === 1;
		});
		state.listeners.get('root:change')({ target: state.rows()[1].choice });
		await state.listeners.get('apply:click')();
		assert.deepEqual(submitted.at(-1), {
			row: '5',
			selected: ['5'],
			releaseReview: null,
			releaseReviewNonce: null,
		});
		assert.equal(submitted.length, 3);
	} finally {
		cleanup();
	}
});

test('each branch Apply carries its own row review nonce captured when Apply starts', async () => {
	const submitted = [];
	const state = importFixture(
		(data) => {
			if (data.get('action') !== 'ran_booster_apply_blueprint') {
				return success('<table>review</table>');
			}
			submitted.push({
				row: data.get('row'),
				reviewNonce: data.get('review_nonce') ?? null,
				releaseReviewNonce: data.get('release_review_nonce') ?? null,
			});
			if (submitted.length === 1) {
				state.rows()[1].reviewNonce = 'changed-after-apply-start';
			}
			return success('', { status: 'installed' });
		},
		{
			'<table>review</table>': [
				['2', 'install', true],
				['9', 'adopt', true],
				['11', 'install', true],
			],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		await state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		state.rows()[0].reviewNonce = 'install-review-nonce';
		state.rows()[1].reviewNonce = 'adopt-review-nonce';
		state.rows()[2].releaseReview = JSON.stringify({ release_id: '366' });
		state.rows()[2].releaseReviewNonce = 'release-review-nonce';
		await state.listeners.get('apply:click')();
		assert.deepEqual(submitted, [
			{
				row: '2',
				reviewNonce: 'install-review-nonce',
				releaseReviewNonce: null,
			},
			{
				row: '9',
				reviewNonce: 'adopt-review-nonce',
				releaseReviewNonce: null,
			},
			{
				row: '11',
				reviewNonce: null,
				releaseReviewNonce: 'release-review-nonce',
			},
		]);
	} finally {
		cleanup();
	}
});

test('apply identifies the exact package where a serial chain is pending', async () => {
	let finishApply;
	let applies = 0;
	const state = importFixture(
		(data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				if (++applies === 1) {
					return success('', {
						message: 'Installed with deployment disabled.',
						status: 'installed',
					});
				}
				return new Promise((resolve) => {
					finishApply = () =>
						resolve(
							success('', {
								message: 'Adopted: deployment disabled',
								status: 'adopted',
							})
						);
				});
			}

			return success('<table>review</table>');
		},
		{
			'<table>review</table>': [
				[
					'0',
					'install',
					true,
					'Plugin',
					'Forms Plugin',
					'forms/forms.php',
				],
				[
					'1',
					'adopt',
					true,
					'Theme',
					'Campaign Theme',
					'campaign-theme',
				],
			],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		const applying = state.listeners.get('apply:click')();
		await tick();
		assert.equal(state.results.items.length, 2);
		assert.equal(
			state.results.items[0].children[0].children[0].textContent,
			'Plugin “Forms Plugin” (forms/forms.php) — Installed with deployment disabled.'
		);
		assert.equal(
			state.results.items[1].children[0].children[0].textContent,
			'Theme “Campaign Theme” (campaign-theme) — Applying…'
		);

		finishApply();
		await applying;
		assert.equal(state.results.items.length, 3);
		assert.equal(
			state.results.items[1].children[0].children[0].textContent,
			'Theme “Campaign Theme” (campaign-theme) — Adopted: deployment disabled'
		);
	} finally {
		cleanup();
	}
});

test('changing the draft during apply retains the first result and stops subsequent requests', async () => {
	let finish;
	const requests = [];
	const state = importFixture(
		(data) => {
			requests.push(data.get('action'));
			return data.get('action') === 'ran_booster_apply_blueprint'
				? new Promise((resolve) => {
						finish = resolve;
					})
				: success();
		},
		{
			'<table>review</table>': [
				['0', 'install', true],
				['1', 'install', true],
			],
		}
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const applying = state.listeners.get('apply:click')();
		await tick();
		state.file.files = [{ name: 'new.zip' }];
		state.listeners.get('form:change')({ target: state.file });
		finish(
			success('', {
				status: 'installed',
				message: 'Applied old package.',
			})
		);
		await applying;
		assert.deepEqual(requests, [
			'ran_booster_preview_blueprint',
			'ran_booster_apply_blueprint',
		]);
		assert.equal(state.results.items.length, 1);
		assert.match(
			state.results.items[0].children[0].children[0].textContent,
			/Package 0.*Applied old package\./
		);
		assert.equal(state.review.innerHTML, '<table>empty</table>');
		assert.equal(state.apply.disabled, true);
		assert.equal(state.apply.getAttribute('aria-busy'), null);
		assert.equal(
			state.spoken.some((text) => text.includes('changes were applied')),
			false
		);
	} finally {
		cleanup();
	}
});

test('a newer review suppresses completion from an older apply refresh', async () => {
	let previews = 0;
	let finishRefresh;
	const state = importFixture(
		async (data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				return success('', { status: 'installed' });
			}
			return ++previews === 2
				? new Promise((resolve) => {
						finishRefresh = resolve;
					})
				: success();
		},
		{ '<table>review</table>': [['0', 'install', true]] }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const applying = state.listeners.get('apply:click')();
		await tick();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		finishRefresh(success());
		await applying;
		assert.equal(
			state.spoken.some((text) => text.includes('changes were applied')),
			false
		);
		assert.equal(state.message.textContent, 'Blueprint reviewed.');
		assert.equal(state.results.items.length, 1);
	} finally {
		cleanup();
	}
});

test('changing the file during the post-apply refresh suppresses old completion', async () => {
	let previews = 0;
	let finishRefresh;
	const state = importFixture(
		(data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				return success('', {
					status: 'installed',
					message: 'Applied old package.',
				});
			}
			return ++previews === 2
				? new Promise((resolve) => {
						finishRefresh = resolve;
					})
				: success();
		},
		{ '<table>review</table>': [['0', 'install', true]] }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const applying = state.listeners.get('apply:click')();
		await tick();
		state.file.files = [{ name: 'new.zip' }];
		state.listeners.get('form:change')({ target: state.file });
		finishRefresh(success());
		await applying;
		assert.equal(state.review.innerHTML, '<table>empty</table>');
		assert.match(
			state.results.items[0].children[0].children[0].textContent,
			/Applied old package\./
		);
		assert.equal(state.results.items.length, 1);
		assert.equal(
			state.spoken.some((text) => text.includes('changes were applied')),
			false
		);
		assert.equal(state.apply.disabled, true);
	} finally {
		cleanup();
	}
});

test('partial apply keeps row feedback without claiming all changes succeeded', async () => {
	const state = importFixture(
		async (data) =>
			data.get('action') === 'ran_booster_apply_blueprint'
				? success('', { status: 'skipped', message: 'Needs recovery.' })
				: success(),
		{ '<table>review</table>': [['0', 'install', true]] }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		await state.listeners.get('apply:click')();
		assert.match(
			state.results.items[0].children[0].children[0].textContent,
			/Needs recovery\./
		);
		assert.equal(
			state.results.items[0].getAttribute(
				'data-ran-booster-ui-notice-intent'
			),
			'warning'
		);
		assert.equal(
			state.spoken.some((text) => text.includes('changes were applied')),
			false
		);
		assert.equal(state.results.items.length, 1);
	} finally {
		cleanup();
	}
});

test('apply restores a disabled idle state when the final review fails', async () => {
	let previews = 0;
	const state = importFixture(
		async (data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				return success('', {
					message: 'Applied.',
					status: 'installed',
				});
			}
			if (++previews === 1) {
				return success('<table>review</table>');
			}
			return {
				json: async () => ({
					success: false,
					data: { message: 'Safe final review failure.' },
				}),
			};
		},
		{
			'<table>review</table>': [['0', 'install', true]],
		}
	);

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		await state.listeners.get('apply:click')();

		assert.equal(state.message.textContent, 'Safe final review failure.');
		assert.equal(
			state.results.items.at(-1).textContent,
			'All selected changes were applied.'
		);
		assert.equal(state.apply.disabled, true);
		assert.equal(state.apply.getAttribute('aria-busy'), null);
		assert.equal(
			state.apply.classList.contains('ran-booster-update-is-active'),
			false
		);
		assert.equal(state.applyLabel.textContent, 'Apply selected changes');
	} finally {
		cleanup();
	}
});

test('shipped package-only picker serializes the explicit row profile through review and Apply', async () => {
	const blocked = renderPackageCredentialReview('blocked');
	const ready = renderPackageCredentialReview('install', 'saved-profile');
	let requests = 0;
	const state = importFixture(
		async (data) => {
			if (data.get('action') === 'ran_booster_apply_blueprint') {
				assert.equal(
					data.get('target_credentials[0]'),
					'saved-profile'
				);
				assert.equal(data.get('row'), '0');
				return success('', {
					status: 'installed',
					credential_state: 'target_selected',
				});
			}
			if (++requests > 1) {
				assert.equal(
					data.get('target_credentials[0]'),
					'saved-profile'
				);
			}
			return success(requests === 1 ? blocked : ready);
		},
		{},
		{ rendered: true }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const picker = state.rows()[0].targetCredential;
		assert.equal(picker.value, '');
		assert.equal(state.apply.disabled, true);
		picker.value = 'saved-profile';
		state.listeners.get('root:change')({ target: picker });
		await tick();
		assert.equal(state.rows()[0].targetCredential.value, 'saved-profile');
		assert.equal(state.apply.disabled, false);
		assert.match(
			state.applySummary.textContent,
			/Saved credentials to use: 1/
		);
		await state.listeners.get('apply:click')();
		assert.ok(
			state.forms.some(
				(data) => data.get('action') === 'ran_booster_apply_blueprint'
			)
		);
	} finally {
		cleanup();
	}
});

test('shipped picker retains an unavailable explicit profile until the operator changes it', async () => {
	const stale = renderPackageCredentialReview(
		'blocked',
		'deleted-profile',
		[]
	);
	const state = importFixture(
		async () => success(stale),
		{},
		{ rendered: true }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(state.rows()[0].targetCredential.value, 'deleted-profile');
		assert.match(stale, /Previously selected credential is unavailable/);
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(
			state.forms[1].get('target_credentials[0]'),
			'deleted-profile'
		);
		assert.equal(state.apply.disabled, true);
	} finally {
		cleanup();
	}
});

test('package-only HTMX picker reuses credential refresh instead of starting a competing fetch', async () => {
	const ready = renderPackageCredentialReview('install', 'saved-profile');
	const state = importFixture(
		async () => success(ready),
		{},
		{ rendered: true, htmx: true }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const picker = state.rows()[0].targetCredential;
		assert.equal(state.apply.disabled, false);
		state.listeners.get('root:change')({ target: picker });
		assert.equal(state.apply.disabled, true);
		await tick();
		assert.equal(state.forms.length, 1);
		assert.equal(picker.getAttribute('hx-post'), '/admin-ajax.php');
		const detail = { xhr: { abort() {} }, requestConfig: { elt: picker } };
		state.listeners.get('root:htmx:beforeRequest')({ detail });
		state.review.innerHTML = ready;
		assert.equal(
			state.rows()[0].targetCredential.getAttribute('hx-post'),
			null
		);
		state.listeners.get('root:htmx:afterSwap')({ detail });
		assert.equal(
			state.rows()[0].targetCredential.getAttribute('hx-post'),
			'/admin-ajax.php'
		);
		assert.match(ready, /hx-sync="\[data-portability-preview\]:replace"/);
		assert.match(
			ready,
			/hx-include="[^"]*\[data-portability-target-credential\]"/
		);
	} finally {
		cleanup();
	}
});

test('manual fetch review aborts and refuses a superseded HTMX credential fragment', async () => {
	const ready = renderPackageCredentialReview('install', 'saved-profile');
	const state = importFixture(
		async () => success(ready),
		{},
		{ rendered: true, htmx: true }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		let aborted = 0;
		const detail = {
			xhr: {
				abort() {
					aborted++;
				},
			},
			requestConfig: { elt: state.rows()[0].targetCredential },
			shouldSwap: true,
		};
		state.listeners.get('root:htmx:beforeRequest')({ detail });
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(aborted, 1);
		assert.equal(
			state.forms[1].get('target_credentials[0]'),
			'saved-profile'
		);
		state.listeners.get('root:htmx:beforeSwap')({ detail });
		assert.equal(detail.shouldSwap, false);
		assert.equal(state.apply.disabled, false);
	} finally {
		cleanup();
	}
});

for (const failedOlderResponse of [false, true]) {
	test(`new HTMX credential review invalidates an older fetch ${failedOlderResponse ? 'failure' : 'response'}`, async () => {
		const ready = renderPackageCredentialReview('install', 'saved-profile');
		let finishOlderFetch;
		let requests = 0;
		const state = importFixture(
			async () =>
				++requests === 1
					? success(ready)
					: new Promise((resolve) => {
							finishOlderFetch = resolve;
						}),
			{},
			{ rendered: true, htmx: true }
		);
		try {
			loadFunction('initPortabilityPreview')();
			state.listeners.get('form:submit')({ preventDefault() {} });
			await tick();
			const picker = state.rows()[0].targetCredential;
			state.listeners.get('form:submit')({ preventDefault() {} });
			const detail = {
				xhr: { abort() {} },
				requestConfig: { elt: picker },
			};
			state.listeners.get('root:htmx:beforeRequest')({ detail });
			state.review.innerHTML = ready;
			state.listeners.get('root:htmx:afterSwap')({ detail });
			finishOlderFetch(
				failedOlderResponse
					? {
							json: async () => {
								throw new Error('obsolete error');
							},
						}
					: success('<table>obsolete</table>')
			);
			await tick();
			assert.equal(
				state.rows()[0].targetCredential.value,
				'saved-profile'
			);
			assert.equal(state.review.innerHTML, ready);
			assert.equal(state.apply.disabled, false);
		} finally {
			cleanup();
		}
	});
}

test('preview failure updates only the retained paragraph inside its Notice', async () => {
	const state = importFixture(async () => ({
		json: async () => ({
			success: false,
			data: { message: 'Safe review error.' },
		}),
	}));
	const updates = [];
	const notice = {
		hidden: true,
		className: '',
		dispatchEvent(event) {
			updates.push({ type: event.type });
		},
	};
	Object.defineProperty(notice, 'textContent', {
		set() {
			throw new Error('Do not replace the Notice content.');
		},
	});
	state.message.closest = () => notice;
	const intents = [];
	globalThis.window.ranBoosterNotice.setIntent = (host, intent) => {
		intents.push({
			host,
			intent,
			text: state.message.textContent,
			hidden: host.hidden,
		});
		return true;
	};
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		// The static Notice redraws through the helper; nothing remounts it.
		assert.deepEqual(
			intents.map(({ host, intent, text, hidden }) => ({
				host: host === notice,
				intent,
				text,
				hidden,
			})),
			[
				{
					host: true,
					intent: 'info',
					text: 'Reviewing blueprint…',
					hidden: false,
				},
				{
					host: true,
					intent: 'error',
					text: 'Safe review error.',
					hidden: false,
				},
			]
		);
		assert.deepEqual(updates, []);
		assert.equal(state.message.className, '');
		assert.equal(state.message['aria-live'], undefined);
		assert.equal(state.apply.disabled, true);
		// Progress stays polite; the review failure is assertive.
		assert.deepEqual(state.announcements, [
			{ text: 'Reviewing blueprint…', politeness: 'polite' },
			{ text: 'Safe review error.', politeness: 'assertive' },
		]);
	} finally {
		cleanup();
	}
});

test('successful preview and draft clearing preserve the original announcement owner and hide both nodes', async () => {
	const state = importFixture(async () => success('<table>reviewed</table>'));
	const notice = {
		hidden: true,
		className: '',
		setAttribute(name, value) {
			this[name] = value;
		},
		dispatchEvent() {},
	};
	state.message.closest = () => notice;
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(notice['data-ran-booster-ui-notice-intent'], 'success');
		assert.equal(notice.hidden, false);
		assert.equal(state.message['aria-live'], undefined);
		const spoken = ['Reviewing blueprint…', 'Blueprint reviewed.'];
		assert.deepEqual(state.spoken, spoken);
		state.listeners.get('form:change')({ target: state.file });
		assert.equal(notice.hidden, true);
		assert.equal(state.message.hidden, true);
		assert.equal(state.message.textContent, '');
		assert.equal(state.apply.disabled, true);
		assert.deepEqual(state.spoken, spoken);
	} finally {
		cleanup();
	}
});

test('apply result keeps its message, credential and added recovery nodes across intent changes', async () => {
	let finishApply;
	const state = importFixture(
		(data) =>
			data.get('action') === 'ran_booster_apply_blueprint'
				? new Promise((resolve) => {
						finishApply = resolve;
					})
				: success('<table>review</table>'),
		{ '<table>review</table>': [['0', 'install', true]] }
	);
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		const applying = state.listeners.get('apply:click')();
		const item = state.results.items[0],
			content = item.children[0],
			text = content.children[0];
		const recovery = { textContent: 'Existing recovery link' };
		content.appendChild(recovery);
		assert.equal(
			item.getAttribute('data-ran-booster-ui-notice-intent'),
			'info'
		);
		finishApply(
			success('', {
				status: 'installed',
				message: 'Applied.',
				credential_state: 'transferred_available',
			})
		);
		await applying;
		assert.equal(state.results.items[0], item);
		assert.equal(item.children[0], content);
		assert.equal(content.children[0], text);
		assert.equal(content.children[1], recovery);
		assert.equal(
			content.children[2].textContent,
			'Transferred credential is available on this site.'
		);
		assert.equal(
			item.getAttribute('data-ran-booster-ui-notice-intent'),
			'success'
		);
		assert.equal(state.results['aria-live'], undefined);
		// One static Notice is created per row and only redrawn after that;
		// the apply result never sets the Notice classes itself.
		assert.deepEqual(
			state.noticeCalls.filter(({ call }) => call === 'create'),
			[
				{
					call: 'create',
					intent: 'info',
					className: 'ran-booster-portability__apply-result',
				},
			]
		);
		assert.deepEqual(
			state.noticeCalls.map(({ call, intent }) => `${call}:${intent}`),
			['create:info', 'setIntent:info', 'setIntent:success']
		);
		assert.equal(item.className, '');
		// Each row result and the completion are spoken politely, once, in
		// the order the former polite results region announced them.
		assert.deepEqual(
			state.announcements.map((entry) => entry.text),
			[
				'Reviewing blueprint…',
				'Blueprint reviewed.',
				'Plugin “Package 0” (package-0/package.php) — Applying…',
				'Plugin “Package 0” (package-0/package.php) — Applied. Transferred credential is available on this site.',
				'Reviewing blueprint…',
				'All selected changes were applied.',
			]
		);
		assert.ok(
			state.announcements.every(
				({ politeness }) => politeness === 'polite'
			)
		);
		state.listeners.get('form:change')({ target: state.file });
		assert.equal(state.results.items.length, 0);
	} finally {
		cleanup();
	}
});

test('review resets and preview updates use htmx.swap when available so nested controls clean up', async () => {
	const swaps = [];
	const state = importFixture(
		() => success('<table>swapped-review</table>'),
		{ '<table>swapped-review</table>': [['0', 'install', true]] }
	);
	globalThis.window.htmx = {
		process(node) {
			state.htmxProcesses.push(node);
		},
		swap(target, markup, spec) {
			swaps.push({ target, markup, spec });
			if (target === state.review) {
				state.review.innerHTML = markup;
			} else if (target === state.results && markup === '') {
				state.results.replaceChildren();
			}
		},
	};
	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		const reviewSwaps = swaps.filter(
			(call) => call.target === state.review
		);
		assert.equal(reviewSwaps.length, 2);
		assert.equal(reviewSwaps[0].markup, '<table>empty</table>');
		assert.equal(reviewSwaps[1].markup, '<table>swapped-review</table>');
		for (const call of reviewSwaps) {
			assert.deepEqual(call.spec, {
				swapStyle: 'innerHTML',
				swapDelay: 0,
				settleDelay: 0,
				transition: false,
				ignoreTitle: true,
			});
		}
	} finally {
		cleanup();
	}
});

test('import preview renders Blueprint ZIP errors in a field ValidityIndicator while keeping ambiguous archive/password and server errors in the Notice', async () => {
	let fetchCount = 0;
	let nextMessage = '';
	const state = importFixture(async () => {
		fetchCount += 1;
		return {
			json: async () => ({
				success: false,
				data: { message: nextMessage },
			}),
		};
	});

	try {
		loadFunction('initPortabilityPreview')();
		assert.equal(state.form.noValidate, true);

		// Missing file on submit: no fetch, ValidityIndicator under Blueprint ZIP, aria-invalid + aria-describedby + focus.
		state.file.files = [];
		state.listeners.get('form:submit')({ preventDefault() {} });
		assert.equal(fetchCount, 0);
		assert.equal(state.message.hidden, true);
		assert.equal(state.fileError.hidden, false);
		assert.equal(
			state.fileErrorSpan.textContent,
			'Choose a valid Blueprint ZIP.'
		);
		assert.equal(state.file.getAttribute('aria-invalid'), 'true');
		assert.equal(
			state.file.getAttribute('aria-describedby'),
			'ran-booster-portability-file-error'
		);
		assert.equal(state.file.focusCount, 1);

		// Choosing a file clears the missing-file ValidityIndicator.
		state.file.files = [{ name: 'blueprint.zip' }];
		state.listeners.get('form:change')({ target: state.file });
		assert.equal(state.fileError.hidden, true);
		assert.equal(state.file.getAttribute('aria-invalid'), null);
		assert.equal(state.file.getAttribute('aria-describedby'), null);

		// Server-side invalid Blueprint ZIP refusal routes to the Blueprint ZIP ValidityIndicator (not the Notice).
		nextMessage = 'Choose a valid Blueprint ZIP.';
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(fetchCount, 1);
		assert.equal(state.message.hidden, true);
		assert.equal(state.fileError.hidden, false);
		assert.equal(state.fileErrorSpan.textContent, nextMessage);
		assert.equal(state.file.getAttribute('aria-invalid'), 'true');
		assert.equal(
			state.file.getAttribute('aria-describedby'),
			'ran-booster-portability-file-error'
		);
		assert.equal(state.file.focusCount, 2);

		// Ambiguous archive-read refusal (malformed ZIP or wrong password) stays in the page notice and does not mark password invalid.
		nextMessage =
			'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.';
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(fetchCount, 2);
		assert.equal(state.fileError.hidden, true);
		assert.equal(state.password.getAttribute('aria-invalid'), null);
		assert.equal(state.password.getAttribute('aria-describedby'), null);
		assert.equal(state.password.focusCount, 0);
		assert.equal(state.message.hidden, false);
		assert.equal(state.message.textContent, nextMessage);

		// Genuine server/action failure also stays in the page notice region.
		nextMessage = 'Your session expired. Reload the page and try again.';
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();
		assert.equal(fetchCount, 3);
		assert.equal(state.fileError.hidden, true);
		assert.equal(state.password.getAttribute('aria-invalid'), null);
		assert.equal(state.message.hidden, false);
		assert.equal(state.message.textContent, nextMessage);
	} finally {
		cleanup();
	}
});

test('import preview JS unhides bulk-selection toggle, wires row toggling, and manages saved-credential select disabled state', async () => {
	const state = importFixture(
		async () => ({
			json: async () => ({
				success: true,
				data: { html: 'reviewed' },
			}),
		}),
		{
			reviewed: [
				[0, 'install', true],
				[1, 'adopt', true],
			],
		},
		{ lookup: true, credentialGroup: true }
	);

	// Server HTML renders both saved-credential selects enabled for no-JS usability.
	state.credentialTarget.disabled = false;
	state.lookupTarget.disabled = false;

	try {
		loadFunction('initPortabilityPreview')();
		// On init with JS, unselected saved-credential selects become disabled until their "target" radio is chosen.
		assert.equal(state.credentialTarget.disabled, true);
		assert.equal(state.lookupTarget.disabled, true);

		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		// JS reveals the server-hidden bulk-selection wrapper and keeps selects disabled while non-target radios stand.
		assert.equal(state.masterWrapper().hidden, false);
		assert.equal(state.credentialTarget.disabled, true);
		assert.equal(state.lookupTarget.disabled, true);

		// Clearing Select all actionable changes unchecks every actionable row and disables Apply.
		state.master().checked = false;
		state.listeners.get('root:change')({ target: state.master() });
		assert.deepEqual(
			state.rows().map((item) => item.choice.checked),
			[false, false]
		);
		assert.equal(state.apply.disabled, true);

		// Re-checking Select all actionable changes re-checks every actionable row and re-enables Apply.
		state.master().checked = true;
		state.listeners.get('root:change')({ target: state.master() });
		assert.deepEqual(
			state.rows().map((item) => item.choice.checked),
			[true, true]
		);
		assert.equal(state.apply.disabled, false);

		// Choosing "Use a saved credential" enables the select; switching back to "Import" disables it again.
		state.credentialActions.target.checked = true;
		state.listeners.get('root:change')({
			target: state.credentialActions.target,
		});
		assert.equal(state.credentialTarget.disabled, false);
		state.credentialActions.target.checked = false;
		state.credentialActions.import.checked = true;
		state.listeners.get('root:change')({
			target: state.credentialActions.import,
		});
		assert.equal(state.credentialTarget.disabled, true);
		await tick();
	} finally {
		cleanup();
	}
});

test('import preview focus restoration escapes special selector characters with and without CSS.escape', async () => {
	const queriedReview = [];
	const queriedGroup = [];
	const focused = [];
	const state = importFixture(
		async () => ({
			json: async () => ({
				success: true,
				data: { html: 'reviewed' },
			}),
		}),
		{ reviewed: [] },
		{ credentialGroup: true }
	);
	const fakeControl = {
		focus() {
			focused.push('control');
		},
	};
	const fakeGroup = {
		getAttribute(name) {
			return name === 'data-portability-credential-ordinal'
				? '0"quoted'
				: null;
		},
		querySelector(selector) {
			queriedGroup.push(selector);
			return fakeControl;
		},
	};
	const originalReviewQuerySelector = state.review.querySelector;
	state.review.querySelector = (selector) => {
		queriedReview.push(selector);
		if (selector.startsWith('[data-portability-credential-ordinal=')) {
			return fakeGroup;
		}
		return originalReviewQuerySelector(selector);
	};

	const quotedAction = {
		checked: true,
		disabled: false,
		value: 'im"port\\action',
		closest(candidate) {
			return candidate === '[data-portability-credential-group]'
				? fakeGroup
				: null;
		},
		matches(candidate) {
			return (
				candidate === '[data-portability-credential-action]' ||
				candidate === '[data-portability-credential-refresh]'
			);
		},
	};

	try {
		loadFunction('initPortabilityPreview')();
		state.listeners.get('form:submit')({ preventDefault() {} });
		await tick();

		// Fallback escaping when window.CSS.escape is unavailable.
		state.listeners.get('root:change')({ target: quotedAction });
		await tick();
		assert.equal(
			queriedReview.at(-1),
			'[data-portability-credential-ordinal="0\\"quoted"]'
		);
		assert.equal(
			queriedGroup.at(-1),
			'[data-portability-credential-action][value="im\\"port\\\\action"]'
		);

		// Uses window.CSS.escape when available in the browser.
		globalThis.window.CSS = {
			escape: (value) => 'ESC_' + String(value).replace(/"/g, '\\"'),
		};
		state.listeners.get('root:change')({ target: quotedAction });
		await tick();
		assert.equal(
			queriedReview.at(-1),
			'[data-portability-credential-ordinal="ESC_0\\"quoted"]'
		);
		assert.equal(
			queriedGroup.at(-1),
			'[data-portability-credential-action][value="ESC_im\\"port\\action"]'
		);
		assert.equal(focused.length, 2);
	} finally {
		cleanup();
	}
});
