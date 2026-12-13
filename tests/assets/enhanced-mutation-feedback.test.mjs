/**
 * Asset tests for HTMX enhanced mutation lifecycle, inline validation focus, and notices.
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import v8 from 'node:v8';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-enhanced-mutations.js', import.meta.url),
	'utf8'
);
const announceSource = fs.readFileSync(
	new URL('../../assets/ran-booster-announce.js', import.meta.url),
	'utf8'
);
const legacySource = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);
const packageSource = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);
const css = fs.readFileSync(
	new URL(
		'../../assets/ran-booster/15-enhanced-mutations.css',
		import.meta.url
	),
	'utf8'
);
const feedbackSource = fs.readFileSync(
	new URL('../../assets/ran-booster-feedback.js', import.meta.url),
	'utf8'
);
const buttonCss = fs.readFileSync(
	new URL('../../assets/ran-booster/10-buttons.css', import.meta.url),
	'utf8'
);

function extractFunction(name) {
	const signature = `\tfunction ${name}(`;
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

	return source.slice(start, end);
}

function loadFunction(name, dependencies = {}) {
	const localizedDependencies = {
		wp: { i18n: { __: (text) => text } },
		...dependencies,
	};

	// The shared busy-label helpers live beside, not inside, the loaded function.
	return Function(
		...Object.keys(localizedDependencies),
		`"use strict"; ${extractFunction('busyStatus')}\n${extractFunction('showBusyLabel')}\n${extractFunction('restoreBusyLabel')}\nreturn (${extractFunction(name)});`
	)(...Object.values(localizedDependencies));
}

function classList() {
	const classes = new Set();

	return {
		add(...names) {
			names.forEach((name) => classes.add(name));
		},
		contains(name) {
			return classes.has(name);
		},
		remove(...names) {
			names.forEach((name) => classes.delete(name));
		},
	};
}

function fixture() {
	const listeners = new Map();
	const announcements = [];
	const noticeIntents = [];
	const animationFrames = [];
	const replacedUrls = [];
	const assignedUrls = [];
	const scrollCalls = [];
	let packageDisclosures = [
		{ id: 'ran-booster-advanced-source-settings-disclosure', open: false },
		{ id: 'ran-booster-package-danger-zone', open: false },
	];
	let renderedBranchCheckErrors = [];
	let renderedErrors = [];
	const errorAttributes = new Map();
	const formAttributes = new Map();
	const buttonAttributes = new Map();
	const button = {
		classList: classList(),
		disabled: false,
		textContent: 'Save changes',
		getAttribute(name) {
			return buttonAttributes.get(name) ?? null;
		},
		removeAttribute(name) {
			buttonAttributes.delete(name);
		},
		setAttribute(name, value) {
			buttonAttributes.set(name, String(value));
		},
	};
	const secondaryAttributes = new Map([['aria-disabled', 'true']]);
	const secondary = {
		disabled: true,
		getAttribute(name) {
			return secondaryAttributes.get(name) ?? null;
		},
		removeAttribute(name) {
			secondaryAttributes.delete(name);
		},
		setAttribute(name, value) {
			secondaryAttributes.set(name, String(value));
		},
	};
	const error = {
		appendedChildren: [],
		attributes: errorAttributes,
		focusOptions: null,
		hidden: true,
		textContent: 'The setting could not be saved.',
		focus(options) {
			this.focusOptions = options;
		},
		scrollIntoView(options) {
			this.scrollOptions = options;
		},
		hasAttribute(name) {
			return errorAttributes.has(name);
		},
		getAttribute(name) {
			return errorAttributes.get(name) ?? null;
		},
		removeAttribute(name) {
			errorAttributes.delete(name);
		},
		append(child) {
			this.appendedChildren.push(child);
		},
		setAttribute(name, value) {
			errorAttributes.set(name, String(value));
		},
		querySelector(selector) {
			if (selector !== 'p') {
				return null;
			}

			return {
				get textContent() {
					return error.textContent;
				},
				set textContent(value) {
					error.textContent = String(value);
				},
			};
		},
	};
	function formElements(items) {
		items.namedItem = () => null;
		return items;
	}
	const form = {
		classList: classList(),
		dataset: { ranBoosterErrorTarget: '#ran-booster-local-error' },
		elements: formElements([button, secondary]),
		getAttribute(name) {
			return formAttributes.get(name) ?? null;
		},
		hasAttribute() {
			return false;
		},
		matches(selector) {
			return selector === '[data-ran-booster-enhanced-mutation]';
		},
		querySelector(selector) {
			return selector === '[type="submit"]:not([disabled])'
				? button
				: null;
		},
		removeAttribute(name) {
			formAttributes.delete(name);
		},
		setAttribute(name, value) {
			formAttributes.set(name, String(value));
		},
	};
	const sourceProgress = { hidden: true };
	const sourceLinkAttributes = new Map();
	const sourceLink = {
		classList: classList(),
		dataset: { ranBoosterErrorTarget: '#ran-booster-local-error' },
		hasAttribute(name) {
			return sourceLinkAttributes.has(name);
		},
		getAttribute(name) {
			return sourceLinkAttributes.get(name) ?? null;
		},
		matches(selector) {
			return (
				selector === '[data-ran-booster-enhanced-mutation]' ||
				selector === 'a, button'
			);
		},
		removeAttribute(name) {
			sourceLinkAttributes.delete(name);
		},
		setAttribute(name, value) {
			sourceLinkAttributes.set(name, String(value));
		},
	};
	const swapTarget = {
		contains: (element) => element === error,
		querySelectorAll: (selector) =>
			selector.includes('repository-branch-check')
				? renderedBranchCheckErrors
				: renderedErrors,
		closest() {
			return null;
		},
		matches() {
			return false;
		},
	};
	const document = {
		documentElement: { style: { overflowAnchor: '' } },
		addEventListener(name, handler) {
			listeners.set(name, handler);
		},
		createElement() {
			return {
				className: '',
				setAttribute() {},
			};
		},
		getElementById(id) {
			return id === 'ran-booster-local-error' ? error : null;
		},
		querySelector(selector) {
			if (selector === '[data-ran-booster-source-progress]') {
				return sourceProgress;
			}

			return null;
		},
		querySelectorAll(selector) {
			if (
				selector ===
				'[data-ran-booster-package-disclosure], [data-ran-booster-logging-disclosure]'
			) {
				return packageDisclosures;
			}
			if (
				selector ===
				'#wpbody-content [data-ran-booster-repository-branch-check]'
			) {
				return renderedBranchCheckErrors;
			}
			if (
				selector ===
				'#wpbody-content .notice-error, #wpbody-content .error'
			) {
				return [error, ...renderedErrors];
			}

			return [];
		},
	};
	const window = {
		addEventListener(name, handler) {
			listeners.set(`window:${name}`, handler);
		},
		clearTimeout() {},
		innerWidth: 2000,
		history: {
			state: { htmx: true },
			replaceState(state, title, url) {
				replacedUrls.push({ state, title, url: String(url) });
			},
		},
		location: {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
			assign(path) {
				assignedUrls.push(path);
			},
		},
		scrollY: 0,
		scrollTo(x, y) {
			scrollCalls.push({ x, y });
			this.scrollY = y;
		},
		requestAnimationFrame(callback) {
			animationFrames.push(callback);
			return animationFrames.length;
		},
		wp: {
			a11y: {
				speak(message, type) {
					announcements.push({ message, type });
				},
			},
		},
		// Records each in-place intent change and mirrors its class and
		// attribute writes; the helper itself is covered by notice.test.mjs.
		ranBoosterNotice: {
			setIntent(host, intent) {
				noticeIntents.push({ host, intent });
				['notice-error', 'notice-success', 'notice-warning'].forEach(
					(name) => host.classList?.remove(name)
				);
				host.classList?.add(`notice-${intent}`);
				host.setAttribute?.(
					'data-ran-booster-ui-notice-intent',
					intent
				);
				return true;
			},
		},
	};
	Function('window', announceSource)(window);

	return {
		noticeIntents,
		announcements,
		animationFrames,
		button,
		document,
		error,
		errorAttributes,
		form,
		formAttributes,
		listeners,
		assignedUrls,
		replacedUrls,
		secondary,
		scrollCalls,
		setPackageDisclosures(disclosures) {
			packageDisclosures = disclosures;
		},
		setRenderedErrors(errors) {
			renderedErrors = errors;
		},
		setRenderedBranchCheckErrors(errors) {
			renderedBranchCheckErrors = errors;
		},
		swapTarget,
		sourceLink,
		sourceLinkAttributes,
		sourceProgress,
		window,
	};
}

test('a submitter whose progress a switch panel holds stays enabled and keeps its state', () => {
	const state = fixture();
	state.button.hasAttribute = (name) =>
		name === 'data-ran-booster-progress-held';
	state.button.setAttribute('aria-busy', 'true');
	state.button.classList.add('ran-booster-update-is-active');
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });

	assert.equal(state.formAttributes.get('aria-busy'), 'true');
	assert.equal(state.button.disabled, false);
	assert.equal(state.button.getAttribute('aria-disabled'), null);
	assert.equal(state.secondary.disabled, true);

	state.listeners.get('htmx:afterRequest')({ detail: { elt: state.form } });

	assert.equal(state.formAttributes.has('aria-busy'), false);
	assert.equal(state.button.disabled, false);
	assert.equal(state.button.getAttribute('aria-busy'), 'true');
	assert.equal(
		state.button.classList.contains('ran-booster-update-is-active'),
		true,
		'The switch panel releases its own progress state.'
	);
});

test('a form whose progress a switch panel holds is untouched by enhanced-mutations across failures and redirects', () => {
	const state = fixture();
	state.formAttributes.set('data-ran-booster-progress-held', '1');
	state.secondary.disabled = false;
	state.secondary.setAttribute('aria-disabled', 'true');
	state.button.setAttribute('aria-busy', 'true');
	state.button.classList.add('ran-booster-update-is-active');
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});

	init();
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.form },
		preventDefault() {
			throw new Error('Must not cancel a held switch form request.');
		},
	});

	assert.equal(state.button.disabled, false);
	assert.equal(state.secondary.disabled, false);
	assert.equal(state.formAttributes.get('aria-busy'), 'true');

	// While the form stays held (e.g. HX-Location follow-up still in flight),
	// afterRequest on the POST does not clear aria-busy or controls.
	state.listeners.get('htmx:afterRequest')({ detail: { elt: state.form } });
	assert.equal(state.formAttributes.get('aria-busy'), 'true');
	assert.equal(state.secondary.getAttribute('aria-disabled'), 'true');

	// Simulate production listener order on a failed POST: release-management
	// releases the form and restores Look up to aria-disabled="false" first,
	// then enhanced-mutations resetBusy runs second and must not clobber it.
	state.formAttributes.delete('data-ran-booster-progress-held');
	state.formAttributes.delete('aria-busy');
	state.secondary.setAttribute('aria-disabled', 'false');
	state.listeners.get('htmx:afterRequest')({ detail: { elt: state.form } });
	assert.equal(state.secondary.getAttribute('aria-disabled'), 'false');
	assert.equal(state.secondary.disabled, false);
});

test('enhanced mutation feedback is opt-in and restores the submitter after a request', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });

	assert.equal(state.formAttributes.get('aria-busy'), 'true');
	assert.equal(state.button.disabled, true);
	assert.equal(state.secondary.disabled, true);
	assert.equal(state.button.textContent, 'Save changes');
	assert.equal(
		state.button.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		true
	);
	assert.equal(
		state.button.classList.contains('ran-booster-update-is-active'),
		true
	);

	state.listeners.get('htmx:afterRequest')({ detail: { elt: state.form } });

	assert.equal(state.formAttributes.has('aria-busy'), false);
	assert.equal(state.button.disabled, false);
	assert.equal(state.secondary.disabled, true);
	assert.equal(state.secondary.getAttribute('aria-disabled'), 'true');
	assert.equal(state.button.textContent, 'Save changes');
	assert.equal(
		state.button.classList.contains('ran-booster-update-is-active'),
		false
	);
});

test('the settings Save stays busy through its redirect request until that request ends', async () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	init();
	// What htmx 2 sends for a redirect: no successful flag before HX-Location.
	const redirected = () => ({
		elt: state.form,
		xhr: {
			status: 200,
			getResponseHeader: (name) =>
				name === 'HX-Location'
					? '{"path":"/wp-admin/admin.php"}'
					: null,
		},
	});
	const followUp = () => ({
		elt: null,
		xhr: { status: 0 },
		pathInfo: { requestPath: '/wp-admin/admin.php' },
	});
	const busy = () => state.formAttributes.get('aria-busy') === 'true';
	const answer = (detail, issue = () => {}) => {
		state.listeners.get('htmx:beforeRequest')({ detail });
		state.listeners.get('htmx:beforeOnLoad')({ detail });
		// htmx issues the follow-up request here, before the save's afterRequest.
		issue();
		state.listeners.get('htmx:afterRequest')({ detail });
	};
	const issued = (detail) => () =>
		state.listeners.get('htmx:beforeSend')({ detail });

	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-settings-save';
	const loading = followUp();
	answer(redirected(), issued(loading));
	assert.equal(busy(), true);
	assert.equal(state.button.disabled, true);
	// The follow-up ends, here as an abort; htmx sends afterRequest for a load,
	// an error, an abort and a timeout alike.
	state.listeners.get('htmx:afterRequest')({ detail: loading });
	await Promise.resolve();
	assert.equal(busy(), false);
	assert.deepEqual(state.assignedUrls, []);
	assert.equal(state.button.disabled, false);

	// A follow-up that cannot start raises its error before the save's afterRequest.
	answer(redirected(), () =>
		state.listeners.get('htmx:targetError')({ detail: { elt: null } })
	);
	assert.equal(busy(), false);
	assert.equal(state.button.disabled, false);
	assert.deepEqual(state.assignedUrls, ['/wp-admin/admin.php']);

	// No follow-up was started, so the save does not wait for one.
	answer(redirected());
	assert.equal(busy(), false);
	assert.equal(state.assignedUrls.length, 1);

	// A stale save whose load is cancelled issues no follow-up, so it resets.
	const stale = redirected();
	state.listeners.get('htmx:beforeRequest')({ detail: stale });
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: true,
		detail: stale,
	});
	state.listeners.get('htmx:afterRequest')({ detail: stale });
	assert.equal(busy(), false);

	// A refused save and every other enhanced save that redirects reset at once.
	answer({
		...redirected(),
		xhr: { status: 409, getResponseHeader: () => null },
	});
	assert.equal(busy(), false);
	state.form.hasAttribute = () => false;
	answer(redirected());
	assert.equal(busy(), false);
});

function heldSaveFixture() {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	init();
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-settings-save';
	const target =
		'/wp-admin/admin.php?page=ran-booster-plugins&package=a%2Fb.php';
	const save = () => ({
		elt: state.form,
		xhr: {
			status: 200,
			getResponseHeader: (name) =>
				name === 'HX-Location'
					? JSON.stringify({
							path: target,
							target: '#wpbody-content',
						})
					: null,
		},
	});
	// The page load htmx issues for the save, and a request from somewhere else.
	const request = (path) => ({
		elt: null,
		xhr: { status: 0 },
		pathInfo: { requestPath: path },
	});
	const saved = (path = target) => {
		const detail = save();
		const followUp = request(path);
		state.listeners.get('htmx:beforeRequest')({ detail });
		state.listeners.get('htmx:beforeOnLoad')({ detail });
		state.listeners.get('htmx:beforeSend')({ detail: followUp });
		state.listeners.get('htmx:afterRequest')({ detail });
		return followUp;
	};
	const busy = () => state.formAttributes.get('aria-busy') === 'true';

	return { state, target, saved, request, busy };
}

test('a failed page load after a successful save navigates to that page instead of keeping the stale one', async () => {
	const { state, target, saved, busy } = heldSaveFixture();
	const sequences = {
		// htmx raises an HTTP error before afterRequest.
		'HTTP error': ['htmx:responseError', 'htmx:afterRequest'],
		// A dropped connection or a timeout raises afterRequest first.
		'dropped connection': ['htmx:afterRequest', 'htmx:sendError'],
		timeout: ['htmx:afterRequest', 'htmx:timeout'],
		// htmx raises swapError and rethrows, with no afterRequest.
		'cannot render': ['htmx:swapError'],
	};

	for (const [label, events] of Object.entries(sequences)) {
		const followUp = saved();
		const before = state.assignedUrls.length;
		events.forEach((name) =>
			state.listeners.get(name)({ detail: followUp })
		);
		await Promise.resolve();

		assert.equal(state.assignedUrls.length, before + 1, label);
		assert.equal(state.assignedUrls.at(-1), target, label);
		assert.equal(busy(), false, label);
	}

	// A follow-up that loads releases the save without navigating, and so does
	// one that is aborted; once released, a later failure goes nowhere.
	const count = state.assignedUrls.length;
	const loaded = saved();
	state.listeners.get('htmx:afterRequest')({ detail: loaded });
	state.listeners.get('htmx:sendAbort')?.({ detail: loaded });
	await Promise.resolve();
	assert.equal(busy(), false);
	state.listeners.get('htmx:sendError')({ detail: loaded });
	assert.equal(state.assignedUrls.length, count);
});

test("only the held save's own page load is given the 30 second limit", () => {
	const { state, target } = heldSaveFixture();
	const configure = (path) => {
		const detail = { path, timeout: 0 };
		state.listeners.get('htmx:configRequest')({ detail });
		return detail.timeout;
	};
	assert.equal(configure(target), 0, 'No save is held yet.');

	const save = {
		elt: state.form,
		xhr: {
			status: 200,
			getResponseHeader: () => JSON.stringify({ path: target }),
		},
	};
	state.listeners.get('htmx:beforeOnLoad')({ detail: save });
	assert.equal(configure('/wp-admin/admin-ajax.php?lane=unrelated'), 0);
	// htmx starts the timer from this value and reports an expiry as htmx:timeout,
	// which the held save already treats as a failed page load.
	assert.equal(configure(target), 30000);
});

test('a request that could not start navigates only before any follow-up was sent', async () => {
	const { state, target, saved, busy } = heldSaveFixture();
	// Raised with no request attached, while the save's response is still being handled.
	const detail = {
		xhr: {
			status: 200,
			getResponseHeader: (name) =>
				name === 'HX-Location'
					? JSON.stringify({ path: target })
					: null,
		},
	};
	state.form.hasAttribute = () => true;
	state.listeners.get('htmx:beforeOnLoad')({
		detail: { ...detail, elt: state.form },
	});
	state.listeners.get('htmx:targetError')({ detail: { elt: null } });
	assert.deepEqual(state.assignedUrls, [target]);
	assert.equal(busy(), false);

	// With the follow-up already sent, a request-less target error is someone else's.
	const followUp = saved();
	state.listeners.get('htmx:targetError')({ detail: { elt: null } });
	assert.equal(state.assignedUrls.length, 1);
	assert.equal(busy(), true);
	state.listeners.get('htmx:afterRequest')({ detail: followUp });
	await Promise.resolve();
	assert.equal(busy(), false);
});

test('a failing request from somewhere else leaves a held save waiting for its own page load', async () => {
	const { state, target, saved, request, busy } = heldSaveFixture();
	const followUp = saved();
	assert.equal(busy(), true);

	// A different request starts and fails while the follow-up is pending.
	const other = request('/wp-admin/admin-ajax.php?lane=unrelated');
	state.listeners.get('htmx:beforeSend')({ detail: other });
	state.listeners.get('htmx:responseError')({ detail: other });
	state.listeners.get('htmx:afterRequest')({ detail: other });
	state.listeners.get('htmx:sendError')({ detail: other });
	state.listeners.get('htmx:timeout')({ detail: other });
	await Promise.resolve();

	assert.deepEqual(state.assignedUrls, []);
	assert.equal(busy(), true, 'The save is still held.');

	// Its own page load then fails, and that is what navigates.
	state.listeners.get('htmx:afterRequest')({ detail: followUp });
	state.listeners.get('htmx:sendError')({ detail: followUp });
	await Promise.resolve();
	assert.deepEqual(state.assignedUrls, [target]);
	assert.equal(busy(), false);
});

test('enhanced source links use the same busy and restore lifecycle', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});

	init();
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.sourceLink },
	});

	assert.equal(state.sourceLinkAttributes.get('aria-busy'), 'true');
	assert.equal(state.sourceLinkAttributes.get('aria-disabled'), 'true');
	assert.equal(
		state.sourceLink.classList.contains(
			'ran-booster-enhanced-mutation-is-busy'
		),
		true
	);

	state.listeners.get('htmx:afterRequest')({
		detail: { elt: state.sourceLink },
	});

	assert.equal(state.sourceLinkAttributes.has('aria-busy'), false);
	assert.equal(state.sourceLinkAttributes.has('aria-disabled'), false);
	assert.equal(
		state.sourceLink.classList.contains(
			'ran-booster-enhanced-mutation-is-busy'
		),
		false
	);
});

test('source navigation progress belongs to the newest request', () => {
	const state = fixture();
	state.sourceLinkAttributes.set('data-ran-booster-source-choice', 'branch');
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	init();
	const oldRequest = { elt: state.sourceLink, xhr: {} };
	state.listeners.get('htmx:beforeRequest')({ detail: oldRequest });
	assert.equal(state.sourceProgress.hidden, false);
	assert.equal(
		state.sourceLink.classList.contains('ran-booster-update-is-active'),
		false
	);
	// A replacement request can originate from the other source link.
	state.sourceLinkAttributes.delete('aria-busy');
	const newRequest = { elt: state.sourceLink, xhr: {} };
	state.listeners.get('htmx:beforeRequest')({ detail: newRequest });
	state.listeners.get('htmx:afterRequest')({ detail: oldRequest });
	state.listeners.get('htmx:sendError')({ detail: oldRequest });
	state.listeners.get('htmx:afterSwap')({ detail: oldRequest });
	state.listeners.get('htmx:afterSettle')({ detail: oldRequest });
	assert.equal(state.sourceProgress.hidden, false);
	assert.equal(state.sourceLinkAttributes.get('aria-busy'), 'true');
	assert.equal(
		state.sourceLink.classList.contains(
			'ran-booster-enhanced-mutation-is-busy'
		),
		true
	);
	state.listeners.get('htmx:afterRequest')({ detail: newRequest });
	assert.equal(state.sourceProgress.hidden, true);
});

test('an external enhanced submitter prevents native form submission only when HTMX and hx-post are present', () => {
	const state = fixture();
	state.window.htmx = {};
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const htmxSubmitter = {
		matches(selector) {
			return (
				selector === '[data-ran-booster-enhanced-mutation]' ||
				selector === '[type="submit"][form][hx-post]'
			);
		},
	};
	const nativeOnlySubmitter = {
		matches(selector) {
			return (
				selector === '[data-ran-booster-enhanced-mutation]' ||
				selector === '[type="submit"][form]'
			);
		},
	};
	let prevented = false;

	init();
	state.listeners.get('click')({
		preventDefault() {
			prevented = true;
		},
		target: htmxSubmitter,
	});
	assert.equal(prevented, true);

	// Without hx-post on the external submitter, native submission is preserved.
	prevented = false;
	state.listeners.get('click')({
		preventDefault() {
			prevented = true;
		},
		target: nativeOnlySubmitter,
	});
	assert.equal(prevented, false);

	// When HTMX is absent, even an hx-post submitter falls back to native submission.
	delete state.window.htmx;
	prevented = false;
	state.listeners.get('click')({
		preventDefault() {
			prevented = true;
		},
		target: htmxSubmitter,
	});
	assert.equal(prevented, false);
});

test('enhanced mutations preserve viewport and package disclosure states', () => {
	for (const open of [
		[false, false, false],
		[true, true, true],
		[true, false, true],
		[false, true, false],
	]) {
		const state = fixture();
		const init = loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		});
		const ids = [
			'ran-booster-advanced-source-settings-disclosure',
			'ran-booster-release-track-settings',
			'ran-booster-package-danger-zone',
		];
		const replacementDetails = open.map((value, index) => ({
			id: ids[index],
			open: !value,
		}));
		state.window.scrollY = 512;
		state.setPackageDisclosures(
			open.map((value, index) => ({ id: ids[index], open: value }))
		);

		init();
		state.listeners.get('htmx:beforeRequest')({
			detail: { elt: state.form },
		});
		state.listeners.get('htmx:beforeSwap')({
			detail: { elt: state.form, shouldSwap: true },
		});
		assert.equal(
			state.document.documentElement.style.overflowAnchor,
			'none'
		);
		state.setPackageDisclosures(replacementDetails);
		state.window.scrollY = 900;
		state.listeners.get('htmx:afterSwap')({
			detail: {
				elt: state.swapTarget,
				xhr: { status: 200 },
			},
		});

		assert.deepEqual(
			replacementDetails.map((details) => details.open),
			open
		);
		// Restores immediately on afterSwap so the browser never paints a jumped frame.
		assert.deepEqual(state.scrollCalls, [{ x: 0, y: 512 }]);

		state.listeners.get('htmx:afterSettle')({
			detail: { elt: state.swapTarget },
		});

		assert.deepEqual(state.scrollCalls, [{ x: 0, y: 512 }]);
		state.animationFrames.shift()();
		assert.deepEqual(state.scrollCalls, [{ x: 0, y: 512 }]);
		assert.equal(state.document.documentElement.style.overflowAnchor, '');
	}
});

test('an enhanced swap with steady scroll suppresses scroll anchoring without jumping or fighting error scrollIntoView', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	state.window.scrollY = 420;
	init();

	const xhr = { status: 200 };
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.form, xhr },
	});
	state.listeners.get('htmx:beforeSwap')({
		detail: { elt: state.form, xhr, shouldSwap: true },
	});
	assert.equal(state.document.documentElement.style.overflowAnchor, 'none');
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr },
	});
	state.listeners.get('htmx:afterSettle')({
		detail: { elt: state.swapTarget, xhr },
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: state.form, xhr },
	});
	state.animationFrames.shift()();
	assert.deepEqual(state.scrollCalls, []);
	assert.equal(state.document.documentElement.style.overflowAnchor, '');

	// On a 422 inline failure, focusError scrolls to the error and afterSettle does not snap back.
	const errorXhr = { status: 422 };
	state.window.scrollY = 420;
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.form, xhr: errorXhr },
	});
	state.listeners.get('htmx:beforeSwap')({
		detail: { elt: state.form, xhr: errorXhr, shouldSwap: true },
	});
	state.window.scrollY = 300;
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: errorXhr },
	});
	assert.deepEqual(state.error.scrollOptions, { block: 'nearest' });
	state.window.scrollY = 260;
	state.listeners.get('htmx:afterSettle')({
		detail: { elt: state.swapTarget, xhr: errorXhr },
	});
	assert.equal(state.window.scrollY, 260);
	assert.equal(state.document.documentElement.style.overflowAnchor, '');
});

test('logging swaps restore the open details and viewport', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const replacement = { id: 'ran-booster-logging-details', open: false };
	state.setPackageDisclosures([{ id: replacement.id, open: true }]);
	state.window.scrollY = 317;
	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.setPackageDisclosures([replacement]);
	state.window.scrollY = 500;
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: { status: 200 } },
	});
	assert.equal(replacement.open, true);
	state.listeners.get('htmx:afterSettle')({
		detail: { elt: state.swapTarget },
	});
	state.animationFrames.shift()();
	assert.deepEqual(state.scrollCalls, [{ x: 0, y: 317 }]);
});

test('enhanced disclosure restoration is keyed by stable IDs and ignores absent replacements', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const reversedReplacement = [
		{ id: 'ran-booster-package-danger-zone', open: false },
		{ id: 'ran-booster-advanced-source-settings-disclosure', open: true },
	];

	state.setPackageDisclosures([
		{ id: 'ran-booster-advanced-source-settings-disclosure', open: false },
		{ id: 'ran-booster-package-danger-zone', open: true },
	]);
	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.setPackageDisclosures(reversedReplacement);
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: { status: 200 } },
	});

	assert.deepEqual(
		reversedReplacement.map((details) => details.open),
		[true, false]
	);
	state.setPackageDisclosures([]);
	assert.doesNotThrow(() =>
		state.listeners.get('htmx:afterSwap')({
			detail: { elt: state.swapTarget, xhr: { status: 200 } },
		})
	);
});

test('re-evaluating feedback initialization preserves the request lifecycle', () => {
	const state = fixture();
	const handlers = new Map();
	state.document.addEventListener = (name, handler) => {
		const callbacks = handlers.get(name) ?? [];
		callbacks.push(handler);
		handlers.set(name, callbacks);
	};
	const dependencies = { document: state.document, window: state.window };
	loadFunction('initEnhancedMutationFeedback', dependencies)();
	loadFunction('initEnhancedMutationFeedback', dependencies)();

	function dispatch(name) {
		const event = {
			defaultPrevented: false,
			detail: { elt: state.form },
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		for (const handler of handlers.get(name) ?? []) {
			handler(event);
		}
		return event;
	}

	assert.equal(dispatch('htmx:beforeRequest').defaultPrevented, false);
	assert.equal(state.formAttributes.get('aria-busy'), 'true');
	assert.equal(state.button.disabled, true);
	assert.equal(dispatch('htmx:beforeRequest').defaultPrevented, true);
	dispatch('htmx:afterRequest');
	assert.equal(state.formAttributes.has('aria-busy'), false);
	assert.equal(state.button.disabled, false);
	assert.equal(dispatch('htmx:beforeRequest').defaultPrevented, false);
	assert.equal(state.button.disabled, true);
});

test('General feedback requires the matching response and falls back when the shared host is unavailable', () => {
	for (const mode of ['ready', 'host-absent', 'host-refused']) {
		const state = fixture();
		const sourceListeners = new Map();
		const xhrListeners = new Map();
		let region = {
			id: 'ran-booster-general-region',
			isConnected: true,
			contains: () => true,
		};
		state.form.isConnected = true;
		const nativeFeedback = [];
		const shown = [];
		state.form.matches = (selector) =>
			selector === '[data-ran-booster-general-form]' ||
			selector === '[data-ran-booster-enhanced-mutation]';
		state.form.addEventListener = (name, callback) =>
			sourceListeners.set(name, callback);
		state.form.removeEventListener = (name) => sourceListeners.delete(name);
		state.document.getElementById = (id) =>
			id === 'ran-booster-general-region' ? region : state.error;
		if (mode !== 'host-absent') {
			state.window.ranBoosterFeedback = {
				show(message, options) {
					shown.push({ message, options });
					return mode === 'ready';
				},
			};
		}
		const xhr = {
			addEventListener: (name, callback) =>
				xhrListeners.set(name, callback),
			getResponseHeader: () =>
				JSON.stringify({
					'ran-booster:admin-mutation-success': { message: 'Saved.' },
				}),
		};
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		state.listeners.get('htmx:beforeRequest')({
			detail: { elt: state.form, target: region, xhr },
		});
		sourceListeners.get('htmx:beforeOnLoad')({
			detail: { xhr },
			preventDefault() {
				assert.fail('live response vetoed');
			},
		});
		region.isConnected = false;
		region = {
			id: 'ran-booster-general-region',
			hasAttribute: () => true,
			querySelectorAll: () => [],
			append(child) {
				nativeFeedback.push(child);
			},
		};
		state.listeners.get('htmx:afterSwap')({
			detail: { elt: state.form, xhr },
		});
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message: 'Saved.' },
		});
		assert.equal(shown.length, mode === 'host-absent' ? 0 : 1, mode);
		if (mode !== 'host-absent') {
			assert.equal(shown[0].message, 'Saved.', mode);
		}
		if (mode === 'ready') {
			assert.deepEqual(state.announcements, [], mode);
			assert.equal(nativeFeedback.length, 0, mode);
		} else {
			assert.deepEqual(
				state.announcements,
				[{ message: 'Saved.', type: 'polite' }],
				mode
			);
			assert.equal(nativeFeedback.length, 1, mode);
			assert.equal(nativeFeedback[0].textContent, 'Saved.', mode);
		}
		xhrListeners.get('loadend')();
		assert.equal(sourceListeners.has('htmx:beforeOnLoad'), false);
	}
});

test('General request capture tracks every scoped target and ignores others', () => {
	for (const [id, tracked] of [
		['ran-booster-general-region', true],
		['ran-booster-general-hide_github', true],
		['ran-booster-general-self_update_discovery', true],
		['ran-booster-general-branch_sources', true],
		['ran-booster-general-deployment_failure_emails', true],
		['ran-booster-general-prerelease_sources', false],
		['ran-booster-general-downgrades', false],
		['ran-booster-general-numeric', true],
		['ran-booster-general-other', false],
	]) {
		const state = fixture();
		const handlers = new Map();
		const target = { id, isConnected: true, contains: () => true };
		state.form.isConnected = true;
		state.form.matches = (selector) =>
			selector === '[data-ran-booster-general-form]' ||
			selector === '[data-ran-booster-enhanced-mutation]';
		state.form.addEventListener = (name, handler) =>
			handlers.set(name, handler);
		state.document.getElementById = () => target;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		state.listeners.get('htmx:beforeRequest')({
			detail: { elt: state.form, target, xhr: { addEventListener() {} } },
		});
		assert.equal(handlers.has('htmx:beforeOnLoad'), tracked, id);
	}
});

test('General response from a detached source cannot replace a newer target', () => {
	const state = fixture();
	const handlers = new Map();
	const original = {
		id: 'ran-booster-general-region',
		isConnected: true,
		contains: () => false,
	};
	state.form.isConnected = false;
	state.form.matches = (selector) =>
		selector === '[data-ran-booster-general-form]' ||
		selector === '[data-ran-booster-enhanced-mutation]';
	state.form.addEventListener = (name, handler) =>
		handlers.set(name, handler);
	state.document.getElementById = () => original;
	const xhr = { addEventListener() {} };
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.form, target: original, xhr },
	});
	let vetoed = false;
	handlers.get('htmx:beforeOnLoad')({
		detail: { xhr },
		preventDefault() {
			vetoed = true;
		},
	});
	assert.equal(vetoed, true);
});

test('enhanced mutation feedback rejects a duplicate request from its busy form', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	let prevented = false;

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.form },
		preventDefault() {
			prevented = true;
		},
	});

	assert.equal(prevented, true);
});

test('enhanced mutations suppress the competing HTMX View Transition layer', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	let prevented = false;

	init();
	state.listeners.get('htmx:beforeTransition')({
		detail: { elt: state.form },
		preventDefault() {
			prevented = true;
		},
	});

	assert.equal(prevented, true);
});

test('enhanced mutation feedback allows only declared 422 error swaps and keeps errors local', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const detail = {
		elt: state.swapTarget,
		requestConfig: { elt: state.form },
		xhr: { status: 422 },
	};

	init();
	state.listeners.get('htmx:beforeSwap')({ detail });
	state.listeners.get('htmx:afterSwap')({ detail });

	assert.equal(detail.shouldSwap, true);
	assert.equal(detail.swapOverride, undefined);
	assert.equal(state.error.hidden, false);
	assert.equal(state.errorAttributes.has('role'), false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	// Scroll-margin then keeps the failure clear of the sticky Admin Shell.
	assert.deepEqual(state.error.scrollOptions, { block: 'nearest' });
	assert.deepEqual(state.announcements, [
		{ message: 'The setting could not be saved.', type: 'assertive' },
	]);
});

test('credential 422 and 500 failures focus and announce only their own result', () => {
	for (const status of [422, 500]) {
		const state = fixture();
		state.form.hasAttribute = (name) =>
			name === 'data-ran-booster-credential-validation';
		const result = { textContent: `Credential failure ${status}` };
		state.error.textContent = `Expiry unknown ${result.textContent}`;
		state.error.querySelector = (selector) =>
			selector === '[data-ran-booster-credential-result]' ? result : null;
		state.errorAttributes.set('role', 'alert');
		state.setRenderedErrors([
			{
				textContent: 'Other credential failure',
				focus() {
					throw new Error('wrong focus');
				},
			},
		]);
		const init = loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		});
		init();
		const detail = {
			elt: state.swapTarget,
			requestConfig: { elt: state.form },
			xhr: { status },
		};
		state.listeners.get('htmx:afterSwap')({ detail });
		state.listeners.get('htmx:responseError')({ detail });
		assert.deepEqual(state.error.focusOptions, { preventScroll: true });
		assert.equal(state.errorAttributes.has('role'), false);
		assert.deepEqual(state.announcements, [
			{ message: `Credential failure ${status}`, type: 'assertive' },
		]);
	}
});

function credentialResultRowFixture(noticeHidden) {
	const state = fixture();
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-credential-validation';
	const row = { hidden: true };
	const notice = { hidden: noticeHidden };
	const result = {
		textContent: 'The repository provider rejected this credential.',
		closest: (selector) =>
			selector === '[data-ran-booster-ui-notice]' ? notice : null,
	};
	state.error.hidden = false;
	state.error.closest = (selector) =>
		selector === '.ran-booster-provider-management-table__result'
			? row
			: null;
	state.error.querySelector = (selector) =>
		({
			'[data-ran-booster-credential-result]': result,
			'[data-ran-booster-ui-notice]': notice,
		})[selector] || null;
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	return { state, row, notice };
}

test('credential failure reveals its result row once, after the out-of-band label swap', () => {
	const { state, row } = credentialResultRowFixture(false);
	const detail = {
		elt: state.swapTarget,
		requestConfig: { elt: state.form },
		xhr: { status: 422 },
	};
	const afterSwap = state.listeners.get('htmx:afterSwap');
	afterSwap({ target: { id: 'ran-booster-credential-health-one' }, detail });
	assert.equal(row.hidden, true);
	assert.equal(state.error.focusOptions, null);
	assert.deepEqual(state.announcements, []);

	afterSwap({ target: state.error, detail });
	assert.equal(row.hidden, false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{
			message: 'The repository provider rejected this credential.',
			type: 'assertive',
		},
	]);
});

test('credential success shows its result row only while the Notice is visible', () => {
	for (const noticeHidden of [false, true]) {
		const { state, row } = credentialResultRowFixture(noticeHidden);
		state.listeners.get('htmx:afterSwap')({
			target: state.error,
			detail: {
				elt: state.swapTarget,
				requestConfig: { elt: state.form },
				xhr: { status: 200 },
			},
		});
		assert.equal(row.hidden, noticeHidden);
		assert.equal(state.error.focusOptions, null);
	}
});

test('credential transport failure preserves expiry and announces the replacement result', () => {
	const state = fixture();
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-credential-validation';
	const result = { textContent: 'old success', hidden: false, className: '' };
	state.error.textContent = 'Expiry unknown';
	state.error.querySelector = (selector) =>
		selector === '[data-ran-booster-credential-result]' ? result : null;
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	init();
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: { status: 0 } },
	});
	assert.equal(state.error.textContent, 'Expiry unknown');
	assert.equal(
		result.textContent,
		'We could not complete that request. Please try again.'
	);
	assert.equal(result.className, 'ran-booster-credential-health__error');
	assert.equal(result.hidden, false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.equal(state.errorAttributes.has('role'), false);
	assert.deepEqual(state.announcements, [
		{ message: result.textContent, type: 'assertive' },
	]);
});

test('removing a credential validation form aborts its own request only', () => {
	const state = fixture();
	const calls = [];
	state.window.htmx = { trigger: (...args) => calls.push(args) };
	state.form.matches = (selector) =>
		selector === '[data-ran-booster-credential-validation]';
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	init();
	state.listeners.get('htmx:beforeCleanupElement')({ target: state.form });
	state.listeners.get('htmx:beforeCleanupElement')({
		target: { matches: () => false },
	});
	assert.deepEqual(calls, [[state.form, 'htmx:abort']]);
});

test('a package failure focuses and announces its rendered notice without copying it globally', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	state.error.textContent = '';
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';
	const renderedNotice = {
		hidden: false,
		textContent:
			'The GitHub release must contain exactly one uploaded ZIP asset. Why this happened and how to fix it.',
		focusOptions: null,
		closest: (selector) => (selector === '.ran-booster-admin' ? {} : null),
		attributes: new Map(),
		focus(options) {
			this.focusOptions = options;
		},
		hasAttribute(name) {
			return this.attributes.has(name);
		},
		setAttribute(name, value) {
			this.attributes.set(name, String(value));
		},
		querySelector(selector) {
			return selector === 'p'
				? {
						textContent:
							'The GitHub release must contain exactly one uploaded ZIP asset.',
					}
				: null;
		},
	};
	state.setRenderedErrors([renderedNotice]);

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: { status: 200 } },
	});

	assert.equal(state.error.hidden, true);
	assert.equal(state.error.textContent, '');
	assert.equal(state.error.focusOptions, null);
	assert.equal(renderedNotice.attributes.has('role'), false);
	assert.equal(renderedNotice.attributes.get('tabindex'), '-1');
	assert.deepEqual(renderedNotice.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{
			message:
				'The GitHub release must contain exactly one uploaded ZIP asset.',
			type: 'assertive',
		},
	]);
});

test('a branch check leaves an unrelated persistent error untouched', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	state.error.textContent = '';
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-relocate-rendered-error';
	let persistentErrorRemoved = false;
	const persistentError = {
		hidden: false,
		remove() {
			persistentErrorRemoved = true;
		},
		textContent: 'An unrelated persistent error.',
	};
	state.setRenderedErrors([persistentError]);

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: { status: 200 } },
	});

	assert.equal(persistentErrorRemoved, false);
	assert.equal(state.error.hidden, true);
	assert.equal(state.error.textContent, '');
});

test('scoped failures prefer their own target and exclude recreated static notices', () => {
	for (const populated of [true, false]) {
		const state = fixture();
		state.error.textContent = populated ? 'Operation failed.' : '';
		const statics = [
			'data-ran-booster-provider-storage-notice',
			'data-ran-booster-assistance-site-notice',
		].map((marker) => ({
			hidden: false,
			textContent: 'Static problem',
			hasAttribute: (name) => name === marker,
			focus() {
				throw new Error('Static notice focused');
			},
		}));
		state.setRenderedErrors(statics);
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		state.listeners.get('htmx:beforeRequest')({
			detail: { elt: state.form },
		});
		state.listeners.get('htmx:afterSwap')({
			detail: { elt: state.swapTarget, xhr: { status: 422 } },
		});
		assert.equal(
			state.error.textContent,
			populated
				? 'Operation failed.'
				: 'We could not complete that request. Please try again.'
		);
		assert.deepEqual(state.error.focusOptions, { preventScroll: true });
		assert.deepEqual(
			statics.map((notice) => notice.textContent),
			['Static problem', 'Static problem']
		);
	}
});

test('a package response never reveals an empty global error banner', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	state.error.textContent = '';
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: { status: 200 } },
	});

	assert.equal(state.error.hidden, true);
	assert.equal(state.error.focusOptions, null);
});

test('a redirected failure retains its originating form and focuses without scrolling', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: { status: 500 } },
	});

	assert.equal(state.error.hidden, false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.scrollCalls, []);
});

test('a 422 swaps even before the local error host exists', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const detail = {
		elt: state.swapTarget,
		requestConfig: { elt: state.form },
		xhr: { status: 422 },
	};
	state.document.getElementById = () => null;

	init();
	state.listeners.get('htmx:beforeSwap')({ detail });

	assert.equal(detail.shouldSwap, true);
});

test('a package mutation swaps a server-rendered 400 failure instead of navigating', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const detail = {
		elt: state.swapTarget,
		requestConfig: { elt: state.form },
		xhr: { status: 400 },
	};

	init();
	state.listeners.get('htmx:beforeSwap')({ detail });

	assert.equal(detail.shouldSwap, true);
});

test('a package mutation swaps and focuses a server-rendered 403 refusal without generic fallback', () => {
	const state = fixture();
	state.error.textContent = '';
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';
	const refusalText =
		'Package changes are disabled while DISALLOW_FILE_MODS is active.';
	const refusalNotice = {
		hidden: false,
		textContent: refusalText,
		focusOptions: null,
		closest: (selector) => (selector === '.ran-booster-admin' ? {} : null),
		attributes: new Map(),
		focus(options) {
			this.focusOptions = options;
		},
		hasAttribute(name) {
			return this.attributes.has(name);
		},
		getAttribute(name) {
			return this.attributes.get(name) ?? null;
		},
		setAttribute(name, value) {
			this.attributes.set(name, String(value));
		},
		querySelector(selector) {
			return selector === 'p' ? { textContent: refusalText } : null;
		},
	};
	state.setRenderedErrors([refusalNotice]);
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const detail = {
		elt: state.swapTarget,
		requestConfig: { elt: state.form },
		xhr: { status: 403 },
	};

	init();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:beforeSwap')({ detail });
	assert.equal(detail.shouldSwap, true);

	state.listeners.get('htmx:afterSwap')({ detail });
	state.listeners.get('htmx:responseError')({
		detail: { elt: state.form, xhr: detail.xhr },
	});

	assert.equal(state.error.hidden, true);
	assert.equal(state.error.textContent, '');
	assert.equal(refusalNotice.attributes.get('tabindex'), '-1');
	assert.deepEqual(refusalNotice.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{ message: refusalText, type: 'assertive' },
	]);
});

test('a package edit 403 refusal preserves unsaved inputs and focuses the exact server message', () => {
	const state = fixture();
	state.error.textContent = '';
	const refusalText =
		'You do not have permission to choose a repository credential. Nothing was saved.';
	const target = {
		id: 'ran-booster-package-edit-region',
		getAttribute: () => null,
		querySelector: (selector) =>
			selector === '#ran-booster-package-edit-form' ? save : null,
	};
	const saveElements = packageEditControls(
		'plugin',
		'edit-plugin',
		'example/example.php'
	);
	const save = {
		...state.form,
		isConnected: true,
		dataset: {
			...state.form.dataset,
			ranBoosterPackageSettingsSave: 'plugin',
		},
		elements: saveElements,
		form: { elements: saveElements },
		addEventListener() {},
		removeEventListener() {},
		getAttribute: (name) =>
			name === 'hx-target' ? '#ran-booster-package-edit-region' : null,
		hasAttribute: (name) =>
			name === 'data-ran-booster-package-settings-save' ||
			name === 'data-ran-booster-package-mutation',
		matches: (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]' ||
			selector === '[data-ran-booster-package-settings-save]',
		closest: () => null,
	};
	const refusalNotice = {
		hidden: false,
		textContent: refusalText,
		hasAttribute: () => false,
		getAttribute: () => null,
		closest: (selector) => (selector === '.ran-booster-admin' ? {} : null),
		querySelector: (selector) =>
			selector === 'p' ? { textContent: refusalText } : null,
	};
	const region = {
		querySelector(selector) {
			if (selector === '#ran-booster-package-edit-form') {
				return {
					hasAttribute: (name) =>
						name === 'data-ran-booster-attempted',
					elements: packageEditControls(
						'plugin',
						'edit-plugin',
						'example/example.php'
					),
				};
			}
			return null;
		},
		querySelectorAll: (selector) =>
			selector.includes('.notice-error') ? [refusalNotice] : [],
	};
	state.document.getElementById = (id) => {
		if (id === 'ran-booster-local-error') {
			return state.error;
		}
		if (id === 'ran-booster-package-edit-region') {
			return target;
		}
		return null;
	};
	state.window.DOMParser = class {
		parseFromString() {
			return { getElementById: () => region };
		}
	};

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const xhr = {
		status: 403,
		responseText: '<div id="ran-booster-package-edit-region"></div>',
		addEventListener() {},
		getResponseHeader: () => null,
	};
	const detail = {
		elt: save,
		target,
		requestConfig: { elt: save },
		xhr,
	};
	state.listeners.get('htmx:beforeRequest')({ detail });
	state.listeners.get('htmx:beforeSwap')({ detail });
	assert.equal(detail.shouldSwap, false);

	state.listeners.get('htmx:responseError')({ detail });
	state.listeners.get('htmx:afterRequest')({ detail });

	assert.equal(state.error.hidden, false);
	assert.equal(state.error.textContent, refusalText);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{ message: refusalText, type: 'assertive' },
	]);
});

test('a stale package edit swaps its server-rendered 409 conflict locally', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const detail = {
		elt: state.swapTarget,
		requestConfig: { elt: state.form },
		xhr: { status: 409 },
	};

	init();
	state.listeners.get('htmx:beforeSwap')({ detail });
	state.listeners.get('htmx:afterSwap')({ detail });

	assert.equal(detail.shouldSwap, true);
	assert.equal(state.error.hidden, false);
});

test('enhanced mutation feedback also swaps the Core-redacted 500 error locally', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const detail = {
		elt: state.swapTarget,
		requestConfig: { elt: state.form },
		xhr: { status: 500 },
	};

	init();
	state.listeners.get('htmx:beforeSwap')({ detail });
	state.listeners.get('htmx:afterSwap')({ detail });

	assert.equal(detail.shouldSwap, true);
	assert.equal(state.error.hidden, false);
	assert.deepEqual(state.announcements, [
		{ message: 'The setting could not be saved.', type: 'assertive' },
	]);
});

test('source navigation HTTP failures retain the view and announce an error', () => {
	for (const status of [400, 403, 409, 422, 500]) {
		const state = fixture();
		state.sourceLinkAttributes.set(
			'data-ran-booster-source-choice',
			'branch'
		);
		const init = loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
			wp: { i18n: { __: (message) => message } },
		});
		init();
		const detail = {
			elt: state.sourceLink,
			xhr: { status },
			shouldSwap: true,
		};
		state.listeners.get('htmx:beforeRequest')({ detail });
		state.listeners.get('htmx:beforeSwap')({ detail });
		assert.equal(detail.shouldSwap, false, status);
		state.listeners.get('htmx:responseError')({ detail });
		state.listeners.get('htmx:afterRequest')({ detail });
		assert.equal(state.sourceProgress.hidden, true, status);
		assert.equal(
			state.sourceLinkAttributes.has('aria-busy'),
			false,
			status
		);
		assert.equal(state.error.hidden, false, status);
		assert.deepEqual(
			state.error.focusOptions,
			{ preventScroll: true },
			status
		);
		assert.deepEqual(
			state.announcements,
			[
				{
					message:
						'We could not complete that request. Please try again.',
					type: 'assertive',
				},
			],
			status
		);
	}
});

test('Notice transport fallback preserves the owned subtree and uses only its alert boundary', () => {
	const state = fixture();
	const primary = { textContent: 'The previous attempt was rejected.' };
	const detail = {
		hidden: false,
		textContent: 'Previous saved value.',
		setAttribute() {},
	};
	const field = {
		id: 'field-error',
		textContent: 'Previous validation error.',
	};
	const configuration = {
		id: 'configuration-error',
		textContent: 'Configuration remains locked.',
	};
	const content = { primary, detail, field, configuration };
	const mount = { sentinel: true };
	state.error.content = content;
	state.error.mount = mount;
	state.error.attributes.set('data-ran-booster-ui-notice', '');
	Object.defineProperty(state.error, 'textContent', {
		get: () => primary.textContent,
		set() {
			throw new Error('The Notice host cannot be replaced.');
		},
	});
	state.error.querySelector = (selector) =>
		selector === '[data-ran-booster-ui-notice-primary]' ? primary : null;
	state.error.querySelectorAll = (selector) =>
		selector === '[data-ran-booster-ui-notice-detail]' ? [detail] : [field];
	state.form.dataset.ranBoosterSettingsScope = 'numeric';
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: {} },
	});
	assert.match(primary.textContent, /could not complete/);
	assert.equal(state.error.content, content);
	assert.equal(state.error.mount, mount);
	assert.equal(field.id, 'field-error');
	assert.equal(field.textContent, '');
	assert.equal(configuration.textContent, 'Configuration remains locked.');
	assert.equal(detail.hidden, true);
	assert.equal(state.error.hidden, false);
	assert.equal(state.error.attributes.has('role'), false);
	assert.deepEqual(state.announcements, [
		{ message: primary.textContent, type: 'assertive' },
	]);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
});

test('enhanced mutation transport failures reset busy state and keep an error local', () => {
	for (const eventName of [
		'htmx:responseError',
		'htmx:sendError',
		'htmx:swapError',
		'htmx:targetError',
		'htmx:timeout',
	]) {
		const state = fixture();
		const translations = [];
		const translatedFailure =
			'Nous n’avons pas pu effectuer cette demande. Veuillez réessayer.';
		const init = loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
			wp: {
				i18n: {
					__: (message, domain) => {
						translations.push({ message, domain });
						return translatedFailure;
					},
				},
			},
		});

		init();
		state.listeners.get('htmx:beforeRequest')({
			detail: { elt: state.form },
		});
		state.listeners.get(eventName)({
			detail: {
				elt: state.form,
				xhr: { status: 503 },
			},
		});

		assert.equal(state.formAttributes.has('aria-busy'), false, eventName);
		assert.deepEqual(translations, [
			{
				message:
					'We could not complete that request. Please try again.',
				domain: 'ran-booster',
			},
		]);
		assert.equal(state.button.disabled, false, eventName);
		assert.equal(state.error.hidden, false, eventName);
		assert.equal(state.error.textContent, translatedFailure, eventName);
		assert.deepEqual(
			state.announcements,
			[
				{
					message: translatedFailure,
					type: 'assertive',
				},
			],
			eventName
		);
	}
});

test('a settings scope timeout releases busy and leaves the unconfirmed message to the settings runtime', () => {
	const state = fixture();
	state.form.dataset.ranBoosterSettingsScope = 'numeric';
	state.window.ranBoosterSettingsInitialized = true;
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.form },
	});
	state.listeners.get('htmx:timeout')({
		detail: { elt: state.form, xhr: { status: 0 } },
	});

	assert.equal(state.formAttributes.has('aria-busy'), false);
	assert.equal(state.button.disabled, false);
	// No competing generic failure and no success announcement.
	assert.deepEqual(state.announcements, []);
	assert.equal(state.error.hidden, true);
});

function attachCleanup(state) {
	state.window.ranBoosterFeedback = {
		cleanResultUrl() {
			const url = new URL(state.window.location.href);
			for (const key of [...url.searchParams.keys()]) {
				if (
					/^(ran_booster_(result|package|release_)|_ran_booster_notice_nonce)/.test(
						key
					)
				) {
					url.searchParams.delete(key);
				}
			}
			state.window.history.replaceState(
				state.window.history.state,
				'',
				url
			);
		},
	};
}
test('a package mutation retains its success notice and cleans its result URL', () => {
	const state = fixture();
	attachCleanup(state);
	state.window.location.href =
		'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&ran_booster_result=edit&ran_booster_package=example%2Fexample.php&_ran_booster_notice_nonce=signed&package=example%2Fexample.php';
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	let removed = false;
	const successNotice = {
		textContent: 'Plugin was successfully updated.',
		remove() {
			removed = true;
		},
	};
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';
	state.document.querySelector = (selector) =>
		selector.includes('data-ran-booster-confirmed-package-result')
			? {}
			: null;
	state.document.querySelectorAll = (selector) =>
		selector ===
		'#wpbody-content [data-ran-booster-package-success]:not([data-ran-booster-update-summary])'
			? [successNotice]
			: [];
	state.document.dispatchEvent = (event) => {
		state.listeners.get(event.type)?.(event);
	};
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.detail = options.detail;
			this.type = type;
		}
	};

	init();
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: state.swapTarget,
			requestConfig: { elt: state.form },
			xhr: { status: 200 },
		},
	});
	state.listeners.get('htmx:afterSettle')({
		detail: { requestConfig: { elt: state.form } },
	});

	assert.equal(removed, false);

	assert.deepEqual(state.replacedUrls, [
		{
			state: { htmx: true },
			title: '',
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
		},
	]);
});

test('an enhanced read action retains an explicit success notice', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const successNotice = {
		textContent: 'Release eligibility checked; no changes found.',
		remove() {},
	};
	state.document.querySelectorAll = (selector) =>
		selector ===
		'#wpbody-content [data-ran-booster-package-success]:not([data-ran-booster-update-summary])'
			? [successNotice]
			: [];
	state.document.dispatchEvent = (event) => {
		state.listeners.get(event.type)?.(event);
	};
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.detail = options.detail;
			this.type = type;
		}
	};

	init();
	state.listeners.get('htmx:afterSwap')({
		detail: {
			requestConfig: { elt: state.sourceLink },
			xhr: { status: 200 },
		},
	});
	state.listeners.get('htmx:afterSettle')({
		detail: { requestConfig: { elt: state.sourceLink } },
	});
});

test('a package mutation retains an explicitly marked add-on success notice', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	let removed = false;
	const successNotice = {
		textContent: 'Release metadata refreshed.',
		remove() {
			removed = true;
		},
	};
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';
	state.document.querySelectorAll = (selector) => {
		return selector ===
			'#wpbody-content [data-ran-booster-package-success]:not([data-ran-booster-update-summary])'
			? [successNotice]
			: [];
	};
	state.document.dispatchEvent = (event) => {
		state.listeners.get(event.type)?.(event);
	};
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.detail = options.detail;
			this.type = type;
		}
	};

	init();
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: state.swapTarget,
			requestConfig: { elt: state.form },
			xhr: { status: 200 },
		},
	});
	state.listeners.get('htmx:afterSettle')({
		detail: { requestConfig: { elt: state.form } },
	});

	assert.equal(removed, false);
});

test('a package mutation leaves unrelated success notices in place', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	let removed = false;
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';
	const requestedSelectors = [];
	const unrelatedNotice = {
		remove() {
			removed = true;
		},
	};
	state.document.querySelectorAll = (selector) => {
		requestedSelectors.push(selector);
		return selector ===
			'#wpbody-content .notice.notice-success:not([data-ran-booster-update-summary]):not([data-ran-booster-feedback-toast])'
			? [unrelatedNotice]
			: [];
	};
	state.document.dispatchEvent = (event) => {
		state.listeners.get(event.type)?.(event);
	};
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.detail = options.detail;
			this.type = type;
		}
	};
	init();
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: state.swapTarget,
			requestConfig: { elt: state.form },
			xhr: { status: 200 },
		},
	});

	assert.equal(removed, false);

	assert.doesNotMatch(
		requestedSelectors.join('\n'),
		/\.notice\.notice-success/
	);
});

test('a queued package summary remains persistent and never becomes a success toast', () => {
	const state = fixture();
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const queueSummary = {
		textContent: 'Queued 2 plugins for sequential branch reinstall.',
		remove() {
			throw new Error('A queued summary must remain in the page.');
		},
	};
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';
	state.document.querySelectorAll = (selector) => {
		if (
			selector ===
			'#wpbody-content [data-ran-booster-package-success]:not([data-ran-booster-update-summary])'
		) {
			return [];
		}

		return selector ===
			'#wpbody-content .notice.notice-success:not([data-ran-booster-update-summary]):not([data-ran-booster-feedback-toast])'
			? []
			: [queueSummary];
	};
	state.document.dispatchEvent = (event) => {
		state.listeners.get(event.type)?.(event);
	};
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.detail = options.detail;
			this.type = type;
		}
	};

	init();
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: state.swapTarget,
			requestConfig: { elt: state.form },
			xhr: { status: 200 },
		},
	});
});

test('the feedback runtime has no legacy toast presenter', () => {
	assert.match(source, /onDomReady\(initEnhancedMutationFeedback\)/);
	assert.doesNotMatch(legacySource, /initEnhancedMutationFeedback/);
	assert.doesNotMatch(source, /\$\(|\$\.|\}\)\(jQuery\)/);
	assert.doesNotMatch(
		source,
		/data-ran-booster-feedback-toast|showToast|toastTimers|toastAnimations|positionToast/
	);
	assert.doesNotMatch(source, /setTimeout|\.animate\?\./);
	assert.doesNotMatch(source, /#wpbody-content \.notice\.notice-success/);
	assert.match(source, /window\.ranBoosterAnnounce\(/);
	assert.doesNotMatch(source, /wp\.a11y|setAttribute\('(role|aria-live)'/);
	assert.doesNotMatch(packageSource, /packageSourceScrollY/);
	assert.match(
		buttonCss,
		/ran-booster-enhanced-mutation__submitter--busy\.ran-booster-update-is-active::before[\s\S]*repeating-linear-gradient/
	);
	assert.match(css, /ran-booster-snackbar-host/);
});

test('General busy state keeps switches and their fieldsets usable while protecting submit controls', () => {
	const state = fixture();
	state.form.dataset.ranBoosterSettingsScope = 'self_update_discovery';
	const checkbox = {
		disabled: false,
		matches: (selector) => selector.includes('input[role="switch"]'),
	};
	const fieldset = {
		disabled: false,
		matches: (selector) => selector.includes('fieldset'),
	};
	state.form.elements = Object.assign([fieldset, checkbox, state.button], {
		namedItem: () => null,
	});
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	assert.equal(
		fieldset.disabled,
		false,
		'Disabling a fieldset would disable its switch descendants.'
	);
	assert.equal(checkbox.disabled, false);
	assert.equal(state.button.disabled, true);
	assert.equal(state.formAttributes.get('aria-busy'), 'true');
	assert.equal(
		state.form.classList.contains('ran-booster-enhanced-mutation-is-busy'),
		false
	);
	assert.equal(
		state.button.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		false
	);
	assert.equal(
		state.button.classList.contains('ran-booster-update-is-active'),
		false
	);
	state.listeners.get('htmx:afterRequest')({ detail: { elt: state.form } });
	assert.equal(state.button.disabled, false);
	assert.equal(state.formAttributes.has('aria-busy'), false);
});

test('General busy state leaves only the mounted switch subtree operable', () => {
	for (const scope of [
		'hide_github',
		'self_update_discovery',
		'branch_sources',
		'deployment_failure_emails',
		'numeric',
	]) {
		const state = fixture();
		state.form.dataset.ranBoosterSettingsScope = scope;
		const control = (disabled, mounted) => ({
			disabled,
			matches: () => false,
			closest: (selector) =>
				selector.includes('[data-ran-booster-ui-mounted]') && mounted
					? {}
					: null,
			getAttribute: () => null,
			setAttribute() {},
			removeAttribute() {},
		});
		const button = control(false, true);
		const hiddenInput = control(false, true);
		const locked = control(true, true);
		const outside = control(false, false);
		state.form.elements = Object.assign(
			[button, hiddenInput, locked, outside, state.button],
			{ namedItem: () => null }
		);
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		state.listeners.get('htmx:beforeRequest')({
			detail: { elt: state.form },
		});
		assert.equal(button.disabled, scope === 'numeric');
		assert.equal(hiddenInput.disabled, scope === 'numeric');
		assert.equal(locked.disabled, true);
		assert.equal(outside.disabled, true);
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: state.form },
		});
		assert.equal(locked.disabled, true);
		assert.equal(outside.disabled, false);
	}
});

function packageEditControls(type, action, identifier) {
	const fields = new Map([
		['ran_booster[action]', { value: action }],
		[
			type === 'plugin' ? 'ran_booster[file]' : 'ran_booster[stylesheet]',
			{ value: identifier },
		],
	]);
	return { namedItem: (name) => fields.get(name) || null };
}

test('package save feedback requires the matching authoritative edit response', () => {
	for (const scenario of [
		'plugin',
		'theme',
		'no-request',
		'no-load',
		'no-marker',
		'wrong-package',
		'wrong-type',
		'wrong-returned-action',
		'wrong-returned-identifier',
		'install',
		'already-managed',
		'partial-reinstall',
		'recovery',
		'failed-status',
		'plugin-conflict',
		'theme-conflict',
		'other-target-conflict',
		'stale',
		'independent-pending',
		'host-absent',
		'host-refused',
	]) {
		const state = fixture();
		const conflict = scenario.endsWith('-conflict');
		const type = scenario.startsWith('theme') ? 'theme' : 'plugin';
		const identifier =
			type === 'plugin' ? 'example/example.php' : 'example';
		const handlers = new Map();
		const xhr = {
			status: scenario === 'failed-status' ? 500 : 200,
			addEventListener() {},
			getResponseHeader: () => null,
		};
		if (conflict) {
			xhr.status = 409;
		}
		const button = state.button;
		button.dataset = {};
		button.isConnected = true;
		button.matches = (selector) =>
			[
				'[data-ran-booster-enhanced-mutation]',
				'[data-ran-booster-package-settings-save]',
				'a, button',
			].includes(selector);
		button.hasAttribute = () => false;
		button.addEventListener = (name, handler) =>
			handlers.set(name, handler);
		button.removeEventListener = () => {};
		const action = [
			'install',
			'already-managed',
			'partial-reinstall',
		].includes(scenario)
			? scenario
			: `edit-${type}`;
		button.form = {
			elements: packageEditControls(type, action, identifier),
		};
		const oldRegion = {
			id: 'ran-booster-package-edit-region',
			isConnected: true,
			contains: () => true,
		};
		let current = oldRegion;
		let removed = 0;
		let rendered = 0;
		const notice = {
			isConnected: true,
			textContent: 'Package settings saved.',
			dataset: {
				ranBoosterSavedPackage:
					scenario === 'wrong-package' ? 'other' : identifier,
				ranBoosterSavedType: scenario === 'wrong-type' ? 'other' : type,
			},
			remove() {
				removed++;
				this.isConnected = false;
			},
		};
		const returnedAction =
			scenario === 'wrong-returned-action'
				? 'install-plugin'
				: `edit-${type}`;
		const returnedIdentifier = [
			'wrong-returned-identifier',
			'other-target-conflict',
		].includes(scenario)
			? 'other'
			: identifier;
		const newRegion = {
			id: 'ran-booster-package-edit-region',
			querySelector(selector) {
				if (selector === '#ran-booster-package-edit-form') {
					return scenario === 'recovery'
						? null
						: {
								hasAttribute: (name) =>
									conflict &&
									name === 'data-ran-booster-attempted',
								elements: packageEditControls(
									type,
									returnedAction,
									returnedIdentifier
								),
							};
				}
				return scenario === 'no-marker' ? null : notice;
			},
			getBoundingClientRect: () => ({ left: 0, width: 800 }),
			insertAdjacentElement() {},
		};
		state.document.getElementById = (id) => {
			if (id === 'ran-booster-updater-lock-owner') {
				// No lock owner notice is on this page.
				return null;
			}
			return id === 'ran-booster-package-edit-region'
				? current
				: state.error;
		};
		if (scenario !== 'host-absent') {
			state.window.ranBoosterFeedback = {
				show: (message) => {
					assert.equal(message, 'Package settings saved.');
					rendered++;
					return scenario !== 'host-refused';
				},
			};
		}
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const detail = { elt: button, target: oldRegion, xhr };
		if (scenario !== 'no-request') {
			state.listeners.get('htmx:beforeRequest')({ detail });
		}
		if (scenario !== 'no-load' && handlers.has('htmx:beforeOnLoad')) {
			handlers.get('htmx:beforeOnLoad')({
				detail,
				preventDefault() {
					assert.fail('unexpected veto');
				},
			});
		}
		if (scenario === 'stale') {
			state.form.isConnected = true;
			state.form.addEventListener = () => {};
			state.form.removeEventListener = () => {};
			state.listeners.get('htmx:beforeRequest')({
				detail: {
					elt: state.form,
					target: oldRegion,
					xhr: { addEventListener() {} },
				},
			});
		}
		if (scenario === 'independent-pending') {
			state.form.isConnected = true;
			state.form.addEventListener = () => {};
			state.form.removeEventListener = () => {};
			state.listeners.get('htmx:beforeRequest')({
				detail: {
					elt: state.form,
					target: { id: 'other-target' },
					xhr: { addEventListener() {} },
				},
			});
		}
		if (conflict) {
			const response = { getElementById: () => newRegion };
			state.window.DOMParser = class {
				parseFromString() {
					return response;
				}
			};
			newRegion.querySelectorAll = () => [];
			detail.shouldSwap = false;
			state.listeners.get('htmx:beforeSwap')({ detail });
			assert.equal(
				detail.shouldSwap,
				scenario !== 'other-target-conflict',
				scenario
			);
			assert.equal(rendered, 0);
			continue;
		}
		current = newRegion;
		state.listeners.get('htmx:afterSwap')({ detail });
		state.listeners.get('htmx:afterSwap')({ detail });
		state.listeners.get('htmx:afterSettle')({ detail });
		state.listeners.get('htmx:afterSettle')({ detail });
		const success = ['plugin', 'theme', 'independent-pending'].includes(
			scenario
		);
		const fallback = ['host-absent', 'host-refused'].includes(scenario);
		assert.equal(removed, success ? 1 : 0, scenario);
		assert.equal(
			rendered,
			success || scenario === 'host-refused' ? 1 : 0,
			scenario
		);
		assert.deepEqual(
			state.announcements,
			fallback
				? [{ message: 'Package settings saved.', type: 'polite' }]
				: [],
			scenario
		);
	}
});

test('a refused settings save shows the lock owner beside its error until a failure names none', () => {
	const state = fixture();
	const save = state.button;
	save.dataset = {
		ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
	};
	save.isConnected = true;
	save.matches = (selector) =>
		[
			'[data-ran-booster-enhanced-mutation]',
			'[data-ran-booster-package-settings-save]',
			'a, button',
		].includes(selector);
	save.hasAttribute = () => false;
	save.addEventListener = () => {};
	save.removeEventListener = () => {};
	save.form = {
		elements: packageEditControls(
			'plugin',
			'edit-plugin',
			'example/example.php'
		),
	};
	const target = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
		contains: () => true,
	};
	const page = [];
	state.error.after = (node) => page.push(node);
	state.error.id = 'ran-booster-package-mutation-error';
	state.document.getElementById = (id) =>
		id === state.error.id
			? state.error
			: (page.find((node) => node.id === id) ?? null);
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	const ownerNotice = (token) => ({
		id: 'ran-booster-updater-lock-owner',
		token,
		remove() {
			page.splice(page.indexOf(this), 1);
		},
	});
	const refuse = (owner, attempted = true) => {
		const region = {
			querySelector(selector) {
				if (selector === '#ran-booster-package-edit-form') {
					return {
						hasAttribute: (name) =>
							attempted && name === 'data-ran-booster-attempted',
						elements: packageEditControls(
							'plugin',
							'edit-plugin',
							'example/example.php'
						),
					};
				}
				return selector === '#ran-booster-updater-lock-owner'
					? owner
					: null;
			},
			querySelectorAll: () => [],
		};
		state.window.DOMParser = class {
			parseFromString() {
				return { getElementById: () => region };
			}
		};
		const detail = {
			elt: save,
			target,
			xhr: {
				status: 400,
				addEventListener() {},
				getResponseHeader: () => null,
			},
		};
		state.listeners.get('htmx:beforeRequest')({ detail });
		state.listeners.get('htmx:beforeSwap')({ detail });
		assert.equal(detail.shouldSwap, false);
		state.listeners.get('htmx:afterRequest')({ detail });
	};

	// The server-rendered notice, bound to the refusing token, follows the inline error.
	refuse(ownerNotice('first'));
	assert.deepEqual(
		page.map((node) => node.token),
		['first']
	);
	assert.equal(state.error.hidden, false);
	// A later refusal replaces it, and a failure that names no owner removes it.
	refuse(ownerNotice('second'));
	assert.deepEqual(
		page.map((node) => node.token),
		['second']
	);
	refuse(null);
	assert.deepEqual(page, []);
	// Only the authoritative attempted edit response may supply the notice.
	refuse(ownerNotice('unattempted'), false);
	assert.deepEqual(page, []);
	// Failures that never reach the response check also clear an earlier notice,
	// including Save and reinstall on a status the edit response does not own.
	const reinstall = {
		...save,
		matches: (selector) =>
			['[data-ran-booster-enhanced-mutation]', 'a, button'].includes(
				selector
			),
	};
	for (const [eventName, elt, status] of [
		['htmx:sendError', save, 0],
		['htmx:timeout', save, 0],
		['htmx:responseError', reinstall, 503],
	]) {
		refuse(ownerNotice('refused'));
		assert.equal(page.length, 1);
		state.listeners.get(eventName)({
			detail: { elt, target, xhr: { status, addEventListener() {} } },
		});
		assert.deepEqual(page, [], eventName);
	}
});

// Boot the real feedback host on a fixture's window. It shows its snackbars
// through a recorded SnackbarList and scans only the shared error region.
function bootFeedbackHost(state) {
	const roots = [];
	const node = () => {
		const marks = new Map();
		const created = {
			className: '',
			style: {},
			isConnected: true,
			append() {},
			remove() {
				created.isConnected = false;
			},
			addEventListener() {},
			setAttribute: (name, value) => marks.set(name, value),
			hasAttribute: (name) => marks.has(name),
			contains: () => false,
			querySelector: () => (created.rendered ? {} : null),
		};
		return created;
	};
	const hosts = [];
	const document = {
		readyState: 'complete',
		activeElement: null,
		body: node(),
		addEventListener() {},
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: (selector) =>
			selector === '[data-ran-booster-ui-notice][data-feedback-key]' &&
			state.error.hasAttribute('data-feedback-key')
				? [state.error]
				: [],
		createElement() {
			const created = node();
			created.ownerDocument = document;
			hosts.push(created);
			return created;
		},
	};
	Object.assign(state.window, {
		innerHeight: 800,
		setTimeout: () => 0,
		getComputedStyle: () => ({
			paddingLeft: '20px',
			backgroundColor: 'rgba(0, 0, 0, 0.85)',
		}),
	});
	Object.assign(state.window.wp, {
		i18n: { __: (text) => text },
		components: { SnackbarList() {} },
		element: {
			createElement: (component, props) => ({ component, props }),
			flushSync: (callback) => callback(),
			createRoot(host) {
				const root = {
					notices: [],
					unmounted: false,
					render(tree) {
						root.notices = tree.props.notices;
						root.onRemove = tree.props.onRemove;
						host.rendered = root.notices.length > 0;
					},
					unmount() {
						root.unmounted = true;
					},
				};
				roots.push(root);
				return root;
			},
		},
	});
	// The shared region: a coded notice whose primary paragraph holds the shown sentence.
	const paragraph = {
		get textContent() {
			return state.error.textContent;
		},
		set textContent(value) {
			state.error.textContent = String(value);
		},
	};
	Object.assign(state.error, {
		id: 'ran-booster-package-mutation-error',
		isConnected: true,
		textContent: '',
		querySelector: (selector) =>
			[
				'p',
				'[data-ran-booster-ui-notice-primary]',
				'[data-ran-booster-ui-notice-content] > p',
			].includes(selector)
				? paragraph
				: null,
		querySelectorAll: () => [],
	});
	state.error.setAttribute('data-ran-booster-admin-mutation-error', '');
	state.error.setAttribute('data-ran-booster-ui-notice', '');
	state.error.setAttribute('data-ran-booster-ui-notice-intent', 'error');
	Function(
		'window',
		'document',
		'Date',
		'URL',
		feedbackSource
	)(state.window, document, { now: () => 0 }, URL);
	const live = () => {
		const root = roots.at(-1);
		return root && !root.unmounted ? root.notices : [];
	};
	return {
		get pointers() {
			return live().map((notice) => notice.content);
		},
		get silent() {
			return live().every((notice) => notice.spokenMessage === '');
		},
		dismiss() {
			roots.at(-1).onRemove(live()[0].id);
		},
	};
}

test('each enhanced save failure replaces the real host pointer, and one without a key or a transport error clears it', () => {
	const state = fixture();
	const save = state.button;
	save.dataset = {
		ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
	};
	save.isConnected = true;
	save.matches = (selector) =>
		[
			'[data-ran-booster-enhanced-mutation]',
			'[data-ran-booster-package-settings-save]',
			'a, button',
		].includes(selector);
	save.hasAttribute = () => false;
	save.addEventListener = () => {};
	save.removeEventListener = () => {};
	save.form = {
		elements: packageEditControls(
			'plugin',
			'edit-plugin',
			'example/example.php'
		),
	};
	const target = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
		contains: () => true,
	};
	state.document.getElementById = (id) =>
		id === 'ran-booster-package-mutation-error' ? state.error : null;
	const host = bootFeedbackHost(state);
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	const fail = (key, message) => {
		const notice = {
			textContent: message,
			closest: () => true,
			hasAttribute: () => false,
			getAttribute: (name) => (name === 'data-feedback-key' ? key : null),
			querySelector: () => null,
		};
		const region = {
			querySelector(selector) {
				return selector === '#ran-booster-package-edit-form'
					? {
							hasAttribute: (name) =>
								name === 'data-ran-booster-attempted',
							elements: packageEditControls(
								'plugin',
								'edit-plugin',
								'example/example.php'
							),
						}
					: null;
			},
			querySelectorAll: (selector) =>
				selector.includes('.notice-error') ? [notice] : [],
		};
		state.window.DOMParser = class {
			parseFromString() {
				return { getElementById: () => region };
			}
		};
		const detail = {
			elt: save,
			target,
			xhr: {
				status: 400,
				addEventListener() {},
				getResponseHeader: () => null,
			},
		};
		state.listeners.get('htmx:beforeRequest')({ detail });
		state.listeners.get('htmx:beforeSwap')({ detail });
		assert.equal(detail.shouldSwap, false);
		state.listeners.get('htmx:afterRequest')({ detail });
		assert.equal(state.error.hidden, false);
		assert.equal(state.error.textContent, message);
	};
	const key = () => state.error.getAttribute('data-feedback-key');

	fail('package_edit_failed', 'The package changed.');
	assert.equal(key(), 'package_edit_failed');
	assert.deepEqual(host.pointers, ['The package changed.']);
	// The same failure again is still one silent pointer.
	fail('package_edit_failed', 'The package changed.');
	assert.deepEqual(host.pointers, ['The package changed.']);
	assert.equal(host.silent, true);
	// A dismissed pointer comes back with the next identical failure.
	host.dismiss();
	assert.deepEqual(host.pointers, []);
	fail('package_edit_failed', 'The package changed.');
	assert.deepEqual(host.pointers, ['The package changed.']);
	// Each later failure, the same key with new copy included, replaces the
	// pointer, so a fourth still gets one.
	for (const [code, message] of [
		['package_update_failed', 'The reinstall failed.'],
		['package_edit_failed', 'The folder does not match.'],
		['package_unlink_failed', 'The package could not be unlinked.'],
	]) {
		fail(code, message);
		assert.equal(key(), code);
		assert.deepEqual(host.pointers, [message], message);
	}
	// A failure without a closed key leaves the region without a key or pointer.
	for (const uncoded of ['Package <b>failed</b>', null]) {
		fail('package_edit_failed', 'The package changed.');
		fail(uncoded, 'Nothing was saved.');
		assert.equal(state.error.hasAttribute('data-feedback-key'), false);
		assert.deepEqual(host.pointers, []);
	}
	// So does a transport failure, which shows the generic sentence there.
	const reinstall = {
		...save,
		matches: (selector) =>
			['[data-ran-booster-enhanced-mutation]', 'a, button'].includes(
				selector
			),
	};
	for (const [eventName, elt, status] of [
		['htmx:timeout', save, 0],
		['htmx:responseError', reinstall, 503],
	]) {
		fail('package_edit_failed', 'The package changed.');
		assert.deepEqual(host.pointers, ['The package changed.']);
		state.listeners.get(eventName)({
			detail: { elt, target, xhr: { status, addEventListener() {} } },
		});
		assert.equal(
			state.error.textContent,
			'We could not complete that request. Please try again.',
			eventName
		);
		assert.equal(state.error.hasAttribute('data-feedback-key'), false);
		assert.deepEqual(host.pointers, [], eventName);
	}
});

test('retained completed results do not focus an unrelated static provider failure', () => {
	const state = fixture();
	const notice = { textContent: 'Plugin was successfully updated.' };
	const original = state.document.querySelectorAll;
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-mutation';
	state.document.querySelectorAll = (selector) =>
		selector.includes('[data-ran-booster-package-success]')
			? [notice]
			: original(selector);
	let focused = false;
	state.setRenderedErrors([
		{
			textContent: 'Provider unavailable.',
			hidden: false,
			querySelector: () => null,
			hasAttribute: () => false,
			setAttribute() {},
			focus() {
				focused = true;
			},
		},
	]);
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:afterSwap')({
		detail: { requestConfig: { elt: state.form }, xhr: { status: 200 } },
	});
	assert.equal(focused, false);
	assert.equal(state.error.focusOptions, null);
	assert.equal(notice.textContent, 'Plugin was successfully updated.');
});

test('an older same-target read cannot overtake or disrupt the newer package save', () => {
	for (const order of ['read-before-save', 'read-after-save']) {
		const state = fixture();
		const oldHandlers = new Map();
		const saveHandlers = new Map();
		const oldTarget = {
			id: 'ran-booster-package-edit-region',
			isConnected: true,
			contains: () => true,
		};
		let current = oldTarget;
		const oldXhr = {
			status: 200,
			addEventListener() {},
			getResponseHeader: () => null,
		};
		const saveXhr = {
			status: 200,
			addEventListener() {},
			getResponseHeader: () => null,
		};
		const old = state.sourceLink;
		old.isConnected = true;
		old.addEventListener = (name, handler) =>
			oldHandlers.set(name, handler);
		old.removeEventListener = () => {};
		const save = state.button;
		save.dataset = {};
		save.isConnected = true;
		save.matches = (selector) =>
			[
				'[data-ran-booster-enhanced-mutation]',
				'[data-ran-booster-package-settings-save]',
				'a, button',
			].includes(selector);
		save.hasAttribute = () => false;
		save.form = {
			elements: packageEditControls(
				'plugin',
				'edit-plugin',
				'example/example.php'
			),
		};
		save.addEventListener = (name, handler) =>
			saveHandlers.set(name, handler);
		save.removeEventListener = () => {};
		state.document.getElementById = (id) =>
			id === 'ran-booster-package-edit-region' ? current : state.error;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const oldDetail = { elt: old, target: oldTarget, xhr: oldXhr };
		const saveDetail = { elt: save, target: oldTarget, xhr: saveXhr };
		state.listeners.get('htmx:beforeRequest')({ detail: oldDetail });
		let veto = false;
		const readLoad = () =>
			oldHandlers.get('htmx:beforeOnLoad')({
				detail: oldDetail,
				preventDefault() {
					veto = true;
				},
			});
		if (order === 'read-before-save') {
			readLoad();
		}
		state.listeners.get('htmx:beforeRequest')({ detail: saveDetail });
		if (order === 'read-after-save') {
			readLoad();
		}
		assert.equal(veto, order === 'read-after-save');
		state.listeners.get('htmx:sendError')({ detail: oldDetail });
		state.listeners.get('htmx:afterRequest')({ detail: oldDetail });
		assert.equal(save.disabled, true, order);
		assert.equal(state.error.hidden, true, order);
		assert.deepEqual(state.announcements, [], order);
		saveHandlers.get('htmx:beforeOnLoad')({
			detail: saveDetail,
			preventDefault() {
				assert.fail('current save vetoed');
			},
		});
		const notice = {
			isConnected: true,
			textContent: 'Saved.',
			dataset: {
				ranBoosterSavedPackage: 'example/example.php',
				ranBoosterSavedType: 'plugin',
			},
		};
		current = {
			id: 'ran-booster-package-edit-region',
			querySelector: (selector) =>
				selector === '#ran-booster-package-edit-form'
					? save.form
					: notice,
		};
		state.listeners.get('htmx:afterSwap')({ detail: oldDetail });
		state.listeners.get('htmx:afterSwap')({ detail: saveDetail });
		state.listeners.get('htmx:afterSettle')({ detail: oldDetail });
		state.listeners.get('htmx:afterSettle')({ detail: saveDetail });
		assert.deepEqual(
			state.announcements,
			[{ message: 'Saved.', type: 'polite' }],
			order
		);
	}
});

test('a retained non-save result is announced once after its own settled response', () => {
	for (const scenario of [
		'plain',
		'header',
		'live',
		'hidden',
		'live-off',
		'failed',
	]) {
		const hasHeader = scenario === 'header';
		const state = fixture();
		attachCleanup(state);
		const handlers = new Map();
		const target = {
			id: 'wpbody-content',
			isConnected: true,
			contains: () => true,
		};
		let current = target;
		const notice = {
			textContent: 'Metadata refreshed.',
			getClientRects: () => (scenario === 'hidden' ? [] : [{}]),
			closest: () =>
				['live', 'live-off'].includes(scenario)
					? {
							getAttribute: () =>
								scenario === 'live-off' ? 'off' : 'polite',
						}
					: null,
		};
		const xhr = {
			status: scenario === 'failed' ? 500 : 200,
			addEventListener() {},
			getResponseHeader: () =>
				hasHeader
					? JSON.stringify({
							'ran-booster:admin-mutation-success': {
								message: notice.textContent,
							},
						})
					: null,
		};
		state.form.isConnected = true;
		state.form.addEventListener = (name, handler) =>
			handlers.set(name, handler);
		state.form.removeEventListener = () => {};
		state.document.getElementById = (id) =>
			id === 'wpbody-content' ? current : state.error;
		state.document.querySelector = (selector) =>
			selector.includes('data-ran-booster-confirmed-package-result')
				? {}
				: null;
		state.document.querySelectorAll = (selector) =>
			selector.includes('data-ran-booster-package-success')
				? [notice]
				: [];
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const detail = { elt: state.form, target, xhr };
		state.listeners.get('htmx:beforeRequest')({ detail });
		handlers.get('htmx:beforeOnLoad')({
			detail,
			preventDefault() {
				assert.fail('current response vetoed');
			},
		});
		current = {
			id: 'wpbody-content',
			querySelectorAll: () => [notice],
			append() {},
		};
		state.listeners.get('htmx:afterSwap')({ detail });
		if (hasHeader) {
			notice.getClientRects = () => [{}];
			notice.closest = () => null;
			state.listeners.get('ran-booster:admin-mutation-success')({
				detail: { message: notice.textContent },
			});
		} else {
			assert.deepEqual(
				state.announcements.filter((item) => item.type === 'polite'),
				[]
			);
		}
		state.listeners.get('htmx:afterSettle')({ detail });
		state.listeners.get('htmx:afterSettle')({ detail });
		assert.deepEqual(
			state.announcements.filter((item) => item.type === 'polite'),
			['live', 'hidden', 'failed'].includes(scenario)
				? []
				: [{ message: notice.textContent, type: 'polite' }],
			scenario
		);
	}
});

test('a region can anchor its hidden confirmation beside its actions', () => {
	for (const anchored of [true, false]) {
		const state = fixture();
		const handlers = new Map();
		const target = {
			id: 'ran-booster-debug-capture-region',
			isConnected: true,
			contains: () => true,
		};
		const message = 'Temporary logging capture started.';
		const xhr = {
			status: 200,
			addEventListener() {},
			getResponseHeader: () =>
				JSON.stringify({
					'ran-booster:admin-mutation-success': { message },
				}),
		};
		state.form.isConnected = true;
		state.form.addEventListener = (name, handler) =>
			handlers.set(name, handler);
		state.form.removeEventListener = () => {};
		let current = target;
		state.document.getElementById = (id) =>
			id === 'ran-booster-debug-capture-region' ? current : state.error;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const detail = { elt: state.form, target, xhr };
		state.listeners.get('htmx:beforeRequest')({ detail });
		handlers.get('htmx:beforeOnLoad')({
			detail,
			preventDefault() {
				assert.fail('current response vetoed');
			},
		});
		const anchorChildren = [];
		const regionChildren = [];
		current = {
			id: 'ran-booster-debug-capture-region',
			querySelectorAll: () => [],
			querySelector: (selector) =>
				anchored && selector === '[data-ran-booster-success-feedback]'
					? { append: (child) => anchorChildren.push(child) }
					: null,
			append: (child) => regionChildren.push(child),
		};
		state.listeners.get('htmx:afterSwap')({ detail });
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message },
		});

		if (anchored) {
			assert.equal(anchorChildren.length, 1);
			assert.equal(anchorChildren[0].textContent, message);
			assert.equal(anchorChildren[0].className, 'screen-reader-text');
			assert.equal(regionChildren.length, 0);
		} else {
			assert.equal(regionChildren.length, 1);
			assert.equal(regionChildren[0].textContent, message);
			assert.notEqual(regionChildren[0].className, 'screen-reader-text');
			assert.equal(anchorChildren.length, 0);
		}
		assert.deepEqual(
			state.announcements.filter((item) => item.type === 'polite'),
			[{ message, type: 'polite' }]
		);
	}
});

test('stale source and current save failures release their own controls for retry', () => {
	const state = fixture();
	const target = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
		contains: () => true,
	};
	const makeXhr = () => ({ addEventListener() {} });
	const old = state.sourceLink;
	old.isConnected = true;
	old.addEventListener = () => {};
	old.removeEventListener = () => {};
	const save = state.button;
	save.dataset = {};
	save.isConnected = true;
	save.matches = (selector) =>
		[
			'[data-ran-booster-enhanced-mutation]',
			'[data-ran-booster-package-settings-save]',
			'a, button',
		].includes(selector);
	save.hasAttribute = () => false;
	save.form = {
		elements: packageEditControls(
			'plugin',
			'edit-plugin',
			'example/example.php'
		),
	};
	save.addEventListener = () => {};
	save.removeEventListener = () => {};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.sourceLinkAttributes.set('data-ran-booster-source-choice', 'branch');
	const oldDetail = {
		elt: old,
		target: { ...target, id: 'wpbody-content' },
		xhr: makeXhr(),
	};
	const saveDetail = { elt: save, target, xhr: makeXhr() };
	state.listeners.get('htmx:beforeRequest')({ detail: oldDetail });
	assert.equal(state.sourceProgress.hidden, false);
	state.listeners.get('htmx:beforeRequest')({ detail: saveDetail });
	assert.equal(state.sourceProgress.hidden, true);
	state.listeners.get('htmx:sendError')({ detail: oldDetail });
	assert.equal(state.sourceLinkAttributes.has('aria-busy'), false);
	assert.equal(state.sourceLinkAttributes.has('aria-disabled'), false);
	assert.equal(save.disabled, true);
	assert.equal(state.error.hidden, true);
	state.listeners.get('htmx:sendError')({ detail: saveDetail });
	assert.equal(save.disabled, false);
	let prevented = false;
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: old, target, xhr: makeXhr() },
		preventDefault() {
			prevented = true;
		},
	});
	assert.equal(prevented, false);
	assert.equal(state.sourceLinkAttributes.get('aria-busy'), 'true');
});

test('a completed request cannot release a newer request on the same element', () => {
	const state = fixture();
	const target = {
		id: 'wpbody-content',
		isConnected: true,
		contains: () => true,
	};
	state.form.isConnected = true;
	state.form.addEventListener = () => {};
	state.form.removeEventListener = () => {};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	const first = { elt: state.form, target, xhr: { addEventListener() {} } };
	const second = { elt: state.form, target, xhr: { addEventListener() {} } };
	state.listeners.get('htmx:beforeRequest')({ detail: first });
	state.listeners.get('htmx:afterRequest')({ detail: first });
	assert.equal(state.button.disabled, false);
	state.listeners.get('htmx:beforeRequest')({ detail: second });
	state.listeners.get('htmx:afterRequest')({ detail: first });
	state.listeners.get('htmx:sendError')({ detail: first });
	assert.equal(state.button.disabled, true);
	assert.equal(state.formAttributes.get('aria-busy'), 'true');
	assert.equal(state.error.hidden, true);
	state.listeners.get('htmx:afterRequest')({ detail: second });
	assert.equal(state.button.disabled, false);
	assert.equal(state.formAttributes.has('aria-busy'), false);
});

test('non-save success requires its current ready response and preserves native messages', async () => {
	for (const scenario of [
		'current',
		'existing',
		'live',
		'live-off',
		'hidden-existing',
		'unknown',
		'non-2xx',
		'malformed',
		'stale',
		'independent',
		'portal',
		'general-outside',
		'expired',
	]) {
		const state = fixture();
		const regionById = new Map();
		const handlers = new Map();
		const appended = [];
		const existing = {
			hidden: false,
			textContent: 'Confirmed safely.',
			getClientRects: () => (scenario === 'hidden-existing' ? [] : [{}]),
			closest: () =>
				['live', 'live-off'].includes(scenario)
					? {
							getAttribute: () =>
								scenario === 'live-off' ? 'off' : 'polite',
						}
					: null,
		};
		const old = {
			id: 'target-a',
			isConnected: true,
			contains: () => !['general-outside', 'portal'].includes(scenario),
		};
		if (scenario === 'general-outside') {
			old.id = 'ran-booster-general-region';
		}
		const next = {
			id: old.id,
			hasAttribute: () => true,
			querySelectorAll: () =>
				['existing', 'live', 'live-off', 'hidden-existing'].includes(
					scenario
				)
					? [existing]
					: [],
			append: (node) => appended.push(node),
		};
		regionById.set(old.id, old);
		state.document.getElementById = (id) =>
			regionById.get(id) || state.error;
		state.document.createElement = () => ({ textContent: '' });
		state.form.isConnected = true;
		state.form.matches = (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]' ||
			(scenario === 'general-outside' &&
				selector === '[data-ran-booster-general-form]');
		state.form.addEventListener = (name, callback) =>
			handlers.set(name, callback);
		state.form.removeEventListener = () => {};
		const xhr = {
			status: scenario === 'non-2xx' ? 500 : 200,
			addEventListener() {},
			getResponseHeader: () =>
				scenario === 'malformed'
					? '{'
					: JSON.stringify({
							'ran-booster:admin-mutation-success': {
								message: 'Confirmed safely.',
							},
						}),
		};
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const detail = { elt: state.form, target: old, xhr };
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message: 'Confirmed safely.' },
		});
		assert.deepEqual(
			appended,
			[],
			'A naked event must not create feedback.'
		);
		assert.deepEqual(state.announcements, []);
		state.listeners.get('htmx:beforeRequest')({ detail });
		if (['stale', 'independent'].includes(scenario)) {
			const target =
				scenario === 'stale'
					? old
					: { id: 'target-b', isConnected: true };
			regionById.set(target.id, target);
			const other = {
				...state.sourceLink,
				isConnected: true,
				addEventListener() {},
				removeEventListener() {},
			};
			state.listeners.get('htmx:beforeRequest')({
				detail: { elt: other, target, xhr: { addEventListener() {} } },
			});
		}
		let vetoed = false;
		handlers.get('htmx:beforeOnLoad')({
			detail,
			preventDefault() {
				vetoed = true;
			},
		});
		assert.equal(
			vetoed,
			['stale', 'general-outside'].includes(scenario),
			scenario
		);
		regionById.set(old.id, next);
		state.listeners.get('htmx:afterSwap')({ detail });
		if (scenario === 'expired') {
			await Promise.resolve();
		}
		const message =
			scenario === 'unknown' ? 'Different message.' : 'Confirmed safely.';
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message },
		});
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message },
		});
		const produced = [
			'current',
			'independent',
			'portal',
			'hidden-existing',
		].includes(scenario);
		const retained = ['existing', 'live', 'live-off'].includes(scenario);
		assert.equal(appended.length, produced ? 1 : 0, scenario);
		if (produced) {
			assert.equal(
				appended[0].textContent,
				'Confirmed safely.',
				scenario
			);
		}
		assert.deepEqual(
			state.announcements.filter((item) => item.type === 'polite'),
			produced || (retained && scenario !== 'live')
				? [{ message: 'Confirmed safely.', type: 'polite' }]
				: [],
			scenario
		);
	}
});

test('only the three authorized provider saves use the shared Snackbar', () => {
	for (const scenario of [
		'access',
		'access-button',
		'webhook',
		'public',
		'host-absent',
		'host-refused',
		'wrong-target',
		'wrong-operation',
		'wrong-header',
		'bare-header',
		'validation',
		'delete',
		'capture',
		'diagnostics',
	]) {
		const state = fixture();
		const handlers = new Map();
		const actions = {
			access: 'save-access-profile',
			'access-button': 'save-access-profile',
			webhook: 'save-webhook-profile',
			public: 'save-public-lookup-profile',
			'host-absent': 'save-access-profile',
			'host-refused': 'save-access-profile',
			'wrong-target': 'save-access-profile',
			'wrong-operation': 'save-other-profile',
			'wrong-header': 'save-access-profile',
			'bare-header': 'save-access-profile',
			validation: 'validate-access-profile',
			delete: 'delete-access-profile',
			capture: 'capture',
			diagnostics: 'diagnostics',
		};
		const operation = actions[scenario];
		let targetId = 'ran-booster-provider-profile-region';
		if (scenario === 'public') {
			targetId = 'ran-booster-public-lookup-profile-region';
		}
		if (scenario === 'wrong-target') {
			targetId = 'other-region';
		}
		const target = {
			id: targetId,
			isConnected: true,
			contains: () => true,
		};
		let region = target;
		let rendered = 0;
		const appended = [];
		state.form.isConnected = true;
		state.form.elements.namedItem = () => ({ value: operation });
		state.form.addEventListener = (name, callback) =>
			handlers.set(name, callback);
		state.form.removeEventListener = () => {};
		const requestElement =
			scenario === 'access-button' ? state.button : state.form;
		if (requestElement === state.button) {
			requestElement.dataset = {};
			requestElement.isConnected = true;
			requestElement.form = state.form;
			requestElement.matches = (selector) =>
				['[data-ran-booster-enhanced-mutation]', 'a, button'].includes(
					selector
				);
			requestElement.hasAttribute = () => false;
			requestElement.addEventListener = (name, callback) =>
				handlers.set(name, callback);
			requestElement.removeEventListener = () => {};
		}
		state.document.getElementById = (id) =>
			id === targetId ? region : state.error;
		if (scenario !== 'host-absent') {
			state.window.ranBoosterFeedback = {
				show: (message) => {
					assert.equal(message, 'Profile saved.');
					rendered++;
					return scenario !== 'host-refused';
				},
			};
		}
		const payload = { message: 'Profile saved.' };
		if (scenario !== 'public') {
			payload.operation = operation;
			if (scenario === 'wrong-header') {
				payload.operation = 'core:save-webhook-profile';
			} else if (
				scenario !== 'bare-header' &&
				['save-access-profile', 'save-webhook-profile'].includes(
					operation
				)
			) {
				payload.operation = `core:${operation}`;
			}
		}
		const xhr = {
			status: 200,
			addEventListener() {},
			getResponseHeader: () =>
				JSON.stringify({
					'ran-booster:admin-mutation-success': payload,
				}),
		};
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const detail = { elt: requestElement, target, xhr };
		state.listeners.get('htmx:beforeRequest')({ detail });
		handlers.get('htmx:beforeOnLoad')({
			detail,
			preventDefault() {
				assert.fail('current response vetoed');
			},
		});
		region = {
			id: targetId,
			getBoundingClientRect: () => ({ left: 0, width: 800 }),
			insertAdjacentElement() {},
			querySelectorAll: () => [],
			querySelector: () => null,
			append: (node) => appended.push(node),
		};
		state.listeners.get('htmx:afterSwap')({ detail });
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message: payload.message },
		});
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message: payload.message },
		});
		state.listeners.get('htmx:afterSettle')({ detail });
		state.listeners.get('htmx:afterSettle')({ detail });
		const expectedSnackbar = [
			'access',
			'access-button',
			'webhook',
			'public',
		].includes(scenario);
		assert.equal(
			rendered,
			expectedSnackbar || scenario === 'host-refused' ? 1 : 0,
			scenario
		);
		if (expectedSnackbar) {
			assert.deepEqual(appended, [], scenario);
			assert.deepEqual(state.announcements, [], scenario);
		} else if (
			['wrong-target', 'wrong-header', 'bare-header'].includes(scenario)
		) {
			assert.deepEqual(appended, [], scenario);
			assert.deepEqual(state.announcements, [], scenario);
		} else {
			assert.equal(appended.length, 1, scenario);
			assert.equal(appended[0].textContent, payload.message, scenario);
			assert.deepEqual(
				state.announcements,
				[{ message: payload.message, type: 'polite' }],
				scenario
			);
		}
	}
});

test('provider Snackbar hands the host the current visible returned save control', () => {
	for (const scenario of [
		'inside',
		'outside',
		'access-heading',
		'webhook-heading',
		'missing-heading',
		'offscreen-heading',
	]) {
		const state = fixture();
		const handlers = new Map();
		const isPublic = ['inside', 'outside'].includes(scenario);
		let operation = 'save-access-profile';
		if (isPublic) {
			operation = 'save-public-lookup-profile';
		}
		if (scenario === 'webhook-heading') {
			operation = 'save-webhook-profile';
		}
		const target = {
			id: isPublic
				? 'ran-booster-public-lookup-profile-region'
				: 'ran-booster-provider-profile-region',
			isConnected: true,
			contains: () => true,
		};
		let region = target;
		const makeControl = (visible, disabled = false) => ({
			isConnected: true,
			disabled,
			getClientRects: () => (visible ? [{}] : []),
			getBoundingClientRect: () => ({
				left: 10,
				top: 10,
				right: 80,
				bottom: 40,
			}),
			focus() {
				state.document.activeElement = this;
			},
		});
		const hidden = makeControl(false);
		const disabled = makeControl(true, true);
		const returned = makeControl(true);
		const heading = makeControl(true);
		if (scenario === 'offscreen-heading') {
			heading.getBoundingClientRect = () => ({
				left: 2100,
				top: 10,
				right: 2200,
				bottom: 40,
			});
		}
		const fallback = makeControl(true);
		state.document.querySelectorAll = (selector) =>
			selector === '#wpadminbar a[href]' ? [fallback] : [];
		const staleForm = {
			elements: { namedItem: () => ({ value: operation }) },
			querySelectorAll: () => [hidden, disabled],
		};
		const form = {
			elements: { namedItem: () => ({ value: operation }) },
			querySelectorAll: () =>
				isPublic ? [hidden, disabled, returned] : [hidden, disabled],
		};
		state.form.isConnected = true;
		state.form.elements.namedItem = () => ({ value: operation });
		state.form.addEventListener = (name, callback) =>
			handlers.set(name, callback);
		state.form.removeEventListener = () => {};
		state.button.isConnected = false;
		state.document.getElementById = (id) =>
			id === target.id ? region : state.error;
		const shown = [];
		state.window.ranBoosterFeedback = {
			show: (message, options) => {
				shown.push(options);
				return true;
			},
		};
		const xhr = {
			status: 200,
			addEventListener() {},
			getResponseHeader: () =>
				JSON.stringify({
					'ran-booster:admin-mutation-success': isPublic
						? { message: 'Saved.' }
						: { message: 'Saved.', operation: `core:${operation}` },
				}),
		};
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		state.listeners.get('submit')({
			target: state.form,
			submitter: state.button,
		});
		const detail = { elt: state.form, target, xhr };
		state.listeners.get('htmx:beforeRequest')({ detail });
		handlers.get('htmx:beforeOnLoad')({
			detail,
			preventDefault() {
				assert.fail('current response vetoed');
			},
		});
		region = {
			id: target.id,
			querySelectorAll: (selector) =>
				selector === 'form' ? [staleForm, form] : [],
			querySelector: () =>
				scenario === 'missing-heading' || isPublic ? null : heading,
			getBoundingClientRect: () => ({ left: 0, width: 800 }),
			insertAdjacentElement() {},
		};
		state.listeners.get('htmx:afterSwap')({ detail });
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message: 'Saved.' },
		});
		assert.equal(shown.length, 1, scenario);
		let expected = heading;
		if (isPublic) {
			expected = returned;
		} else if (scenario === 'missing-heading') {
			expected = state.button;
		}
		assert.equal(shown[0].returnControl, expected, scenario);
	}
});

test('a correlated Transporter row result retains cells and places feedback inside its last cell', () => {
	for (const scenario of ['standard', 'existing', 'template', 'empty']) {
		const alreadyVisible = scenario === 'existing';
		const state = fixture();
		const handlers = new Map();
		const target = {
			id: 'migration-row',
			tagName: 'TR',
			isConnected: true,
			contains: () => true,
		};
		let current = target;
		const message = 'Migration request completed.';
		const link = { tagName: 'A' };
		const form = { tagName: 'FORM' };
		const existing = {
			textContent: message,
			getClientRects: () => [{}],
			closest: () => null,
		};
		const firstCell = { tagName: 'TD', children: [link] };
		const lastCell = {
			tagName: 'TD',
			children: alreadyVisible ? [form, existing] : [form],
			append(node) {
				this.children.push(node);
			},
		};
		const template = { tagName: 'TEMPLATE' };
		const cells = scenario === 'empty' ? [] : [firstCell, lastCell];
		const children = [
			...cells,
			...(scenario === 'template' ? [template] : []),
		];
		const row = {
			id: target.id,
			tagName: 'TR',
			children,
			cells,
			lastElementChild: children.at(-1) || null,
			insertCell() {
				const cell = {
					tagName: 'TD',
					children: [],
					append(node) {
						this.children.push(node);
					},
				};
				cells.push(cell);
				children.push(cell);
				return cell;
			},
			querySelectorAll: () => (alreadyVisible ? [existing] : []),
			append() {
				assert.fail(
					'A paragraph cannot be appended directly to a row.'
				);
			},
		};
		state.form.isConnected = true;
		state.form.addEventListener = (name, callback) =>
			handlers.set(name, callback);
		state.form.removeEventListener = () => {};
		state.document.getElementById = (id) =>
			id === target.id ? current : state.error;
		state.document.createElement = () => ({ textContent: '' });
		const xhr = {
			status: 200,
			addEventListener() {},
			getResponseHeader: () =>
				JSON.stringify({
					'ran-booster:admin-mutation-success': {
						message,
						operation: 'transporter:migration',
					},
				}),
		};
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const detail = { elt: state.form, target, xhr };
		state.listeners.get('htmx:beforeRequest')({ detail });
		handlers.get('htmx:beforeOnLoad')({
			detail,
			preventDefault() {
				assert.fail('current response vetoed');
			},
		});
		current = row;
		state.listeners.get('htmx:afterSwap')({ detail });
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message },
		});
		state.listeners.get('ran-booster:admin-mutation-success')({
			detail: { message },
		});
		state.listeners.get('htmx:afterSettle')({ detail });
		state.listeners.get('htmx:afterSettle')({ detail });
		assert.equal(row.children, children);
		assert.equal(row.cells, cells);
		const resultCell = cells.at(-1);
		if (scenario === 'empty') {
			assert.equal(cells.length, 1);
			assert.equal(resultCell.children.length, 1);
		} else {
			assert.equal(cells.length, 2);
			assert.equal(firstCell.children[0], link);
			assert.equal(resultCell, lastCell);
			assert.equal(lastCell.children[0], form);
			assert.equal(lastCell.children.length, 2);
		}
		assert.equal(resultCell.children.at(-1).textContent, message);
		if (alreadyVisible) {
			assert.equal(resultCell.children.at(-1), existing);
		}
		if (scenario === 'template') {
			assert.equal(children.at(-1), template);
		}
		assert.deepEqual(state.announcements, [{ message, type: 'polite' }]);
	}
});

test('a fresh operation failure remains available beside recreated static notices', () => {
	const state = fixture();
	state.error.textContent = '';
	const untouched = [
		'data-ran-booster-provider-storage-notice',
		'data-ran-booster-assistance-site-notice',
	].map((marker) => ({
		textContent: marker,
		hidden: false,
		hasAttribute: (name) => name === marker,
		setAttribute() {
			assert.fail('Static notices retain their owner.');
		},
		focus() {
			assert.fail('An unrelated static notice cannot own this failure.');
		},
	}));
	const attributes = new Map();
	let focused = false;
	const operation = {
		textContent: 'The operation failed with its own recovery guidance.',
		hidden: false,
		closest: (selector) => (selector === '.ran-booster-admin' ? {} : null),
		hasAttribute: (name) => attributes.has(name),
		setAttribute: (name, value) => attributes.set(name, value),
		querySelector: () => ({
			textContent: 'The operation failed with its own recovery guidance.',
		}),
		focus() {
			focused = true;
		},
	};
	state.setRenderedErrors([...untouched, operation]);
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: state.swapTarget,
			requestConfig: { elt: state.form },
			xhr: { status: 422 },
		},
	});
	assert.equal(focused, true);
	assert.equal(attributes.has('role'), false);
	assert.deepEqual(state.announcements, [
		{ message: operation.textContent, type: 'assertive' },
	]);
	assert.deepEqual(
		untouched.map((node) => node.textContent),
		[
			'data-ran-booster-provider-storage-notice',
			'data-ran-booster-assistance-site-notice',
		]
	);
});

test('a swapped failure is selected from its returned subtree, including the root itself', async () => {
	for (const scenario of [
		'conflict',
		'unrelated',
		'self-warning',
		'unknown',
	]) {
		const state = fixture();
		const form = state.form;
		const target = state.error;
		const notices = [];
		const message = 'Settings changed. Review the current settings.';
		const prior = {
			textContent: 'Older unrelated error.',
			hidden: false,
			focus() {
				assert.fail('The older failure is outside the swap.');
			},
		};
		const attrs = new Map();
		let focused = 0;
		let updates = 0;
		const candidate = {
			hidden: false,
			textContent:
				scenario === 'self-warning'
					? 'Branch could not be checked.'
					: message,
			closest: (selector) =>
				selector === '.ran-booster-admin' && scenario === 'conflict'
					? {}
					: null,
			getAttribute: (name) => attrs.get(name) ?? null,
			hasAttribute: (name) => attrs.has(name),
			setAttribute: (name, value) => attrs.set(name, String(value)),
			matches: (selector) =>
				selector.includes('repository-branch-check')
					? scenario === 'self-warning'
					: scenario === 'conflict',
			querySelector: (selector) =>
				selector === 'p'
					? { textContent: candidate.textContent }
					: null,
			querySelectorAll: () => [],
			focus() {
				focused++;
			},
			dispatchEvent() {
				updates++;
			},
		};
		let swap = {
			matches: () => false,
			querySelectorAll: (selector) =>
				selector.includes('repository-branch-check') ? [] : notices,
		};
		form.hasAttribute = (name) =>
			name === 'data-ran-booster-relocate-rendered-error';
		form.dataset.ranBoosterErrorTarget =
			'#ran-booster-repository-branch-check-error';
		target.textContent = '';
		state.document.getElementById = () =>
			scenario === 'self-warning' ? candidate : target;
		state.document.querySelectorAll = (selector) =>
			selector.includes('.notice-error') ? [prior] : [];
		state.window.CustomEvent = class {
			constructor(type) {
				this.type = type;
			}
		};
		if (scenario === 'conflict') {
			notices.push(candidate);
		}
		if (scenario === 'self-warning') {
			attrs.set('data-ran-booster-repository-branch-check', '');
			attrs.set('data-ran-booster-ui-notice', '');
			attrs.set('role', 'alert');
			candidate.closest = () => candidate;
			swap = candidate;
		}
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const detail = {
			elt: swap,
			requestConfig: { elt: form },
			xhr: {
				status: ['conflict', 'unrelated'].includes(scenario)
					? 409
					: 200,
			},
		};
		state.listeners.get('htmx:beforeRequest')({ detail: { elt: form } });
		state.listeners.get('htmx:afterSwap')({ detail });
		await Promise.resolve();
		await Promise.resolve();
		if (scenario === 'conflict') {
			assert.equal(target.hidden, true);
			assert.equal(candidate.textContent, message);
			assert.equal(focused, 1);
		} else if (scenario === 'unrelated') {
			assert.match(target.textContent, /could not complete/);
		} else if (scenario === 'self-warning') {
			assert.equal(focused, 1);
			// A rendered warning keeps its intent: nothing to redraw.
			assert.equal(updates, 0);
			assert.deepEqual(state.noticeIntents, []);
			assert.deepEqual(state.announcements, []);
		} else {
			assert.equal(target.hidden, true);
			assert.equal(focused, 0);
		}
	}
});

test('an empty authoritative Notice primary receives the failure, not retained detail text', async () => {
	const state = fixture();
	const primary = { textContent: '' };
	const detail = {
		hidden: false,
		textContent: 'Old diagnostic and action.',
		setAttribute() {},
	};
	const fields = [{ textContent: 'Previous validation field' }];
	let updates = 0;
	state.form.dataset.ranBoosterErrorTarget =
		'#ran-booster-repository-branch-check-error';
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-relocate-rendered-error';
	state.error.attributes.set('data-ran-booster-ui-notice', '');
	state.error.attributes.set('role', 'alert');
	state.error.closest = () => state.error;
	state.error.classList = classList();
	Object.defineProperty(state.error, 'textContent', {
		get: () =>
			`${primary.textContent} ${detail.hidden ? '' : detail.textContent}`,
	});
	state.error.querySelector = (selector) =>
		selector === '[data-ran-booster-ui-notice-primary]' ? primary : null;
	state.error.querySelectorAll = (selector) =>
		selector === '[data-ran-booster-ui-notice-detail]' ? [detail] : fields;
	state.error.dispatchEvent = () => {
		updates++;
	};
	state.window.CustomEvent = class {
		constructor(type) {
			this.type = type;
		}
	};
	state.document.getElementById = () => state.error;
	const unrelated = {
		textContent: 'Static unrelated failure',
		hasAttribute: () => true,
	};
	state.document.querySelectorAll = () => [unrelated];
	const swapped = { matches: () => false, querySelectorAll: () => [] };
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: swapped,
			requestConfig: { elt: state.form },
			xhr: { status: 422 },
		},
	});
	await Promise.resolve();
	await Promise.resolve();
	assert.match(primary.textContent, /could not complete/);
	assert.equal(detail.hidden, true);
	assert.equal(fields[0].textContent, '');
	// The static Notice redraws through the helper; nothing remounts it.
	assert.equal(updates, 0);
	assert.deepEqual(state.noticeIntents, [
		{ host: state.error, intent: 'error' },
	]);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, []);
	assert.equal(unrelated.textContent, 'Static unrelated failure');
});

test('relocated recovery nodes retain identity and are hidden on a later transport failure', async () => {
	const state = fixture();
	const rich = [
		{ id: 'first-details', isConnected: true },
		{ id: 'action', isConnected: true },
		{ id: 'second-details', isConnected: true },
	];
	const inline = { id: 'inline-link', isConnected: true };
	const oldAction = { id: 'old-action', isConnected: true };
	let oldActionCleaned = false;
	const text = { textContent: 'Branch failed. ' };
	const primary = {
		textContent: '',
		childNodes: [oldAction],
		children: [oldAction],
		replaceChildren(...nodes) {
			assert.equal(oldActionCleaned, true);
			this.children = [inline];
			this.childNodes = nodes;
			this.textContent = nodes
				.map((node) => node.textContent || '')
				.join('');
		},
	};
	const details = [];
	const content = {
		childNodes: [],
		append(node) {
			details.push(node);
		},
		querySelectorAll: () => details,
	};
	const sourcePrimary = {
		textContent: 'Branch failed.',
		childNodes: [text, inline],
		remove() {
			sourceContent.childNodes.shift();
		},
	};
	const sourceContent = {
		childNodes: [sourcePrimary, ...rich],
		querySelector: (selector) => (selector === 'p' ? sourcePrimary : null),
	};
	const attrs = new Map([
		['data-ran-booster-repository-branch-check', ''],
		['data-ran-booster-ui-notice-intent', 'warning'],
	]);
	let removed = false;
	let processed = false;
	const disabledProcessed = [];
	const notice = {
		hidden: false,
		isConnected: true,
		textContent: 'Branch failed. Recovery actions.',
		hasAttribute: (name) => attrs.has(name),
		getAttribute: (name) => attrs.get(name) ?? null,
		matches: (selector) => selector.includes('repository-branch-check'),
		querySelector(selector) {
			if (selector === '[data-ran-booster-ui-notice-content]') {
				return sourceContent;
			}
			return selector === 'p' ? sourcePrimary : null;
		},
		querySelectorAll: () => [],
		contains: () => false,
	};
	const swapped = {
		matches: () => false,
		querySelectorAll: (selector) =>
			selector.includes('repository-branch-check') ? [notice] : [],
	};
	state.form.dataset.ranBoosterErrorTarget =
		'#ran-booster-repository-branch-check-error';
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-relocate-rendered-error';
	state.error.attributes.set('data-ran-booster-ui-notice', '');
	state.error.attributes.set('role', 'alert');
	state.error.closest = () => state.error;
	state.error.classList = classList();
	Object.defineProperty(state.error, 'textContent', {
		get: () => primary.textContent,
	});
	state.error.querySelector = (selector) => {
		if (selector === '[data-ran-booster-ui-notice-primary]') {
			return primary;
		}
		if (selector === '[data-ran-booster-ui-notice-content]') {
			return content;
		}
		return null;
	};
	state.error.querySelectorAll = (selector) =>
		selector === '[data-ran-booster-ui-notice-detail]' ? details : [];
	state.error.dispatchEvent = () => {};
	state.window.CustomEvent = class {
		constructor(type) {
			this.type = type;
		}
	};
	state.window.htmx = {
		swap(node, value) {
			assert.equal(value, '');
			if (node === notice) {
				assert.equal(node.isConnected, true);
				assert.deepEqual(sourceContent.childNodes, [
					sourcePrimary,
					...rich,
				]);
				removed = true;
				node.isConnected = false;
			} else if (node === oldAction) {
				assert.equal(node.isConnected, true);
				oldActionCleaned = true;
				node.isConnected = false;
			}
		},
		process(node) {
			if (node === content) {
				processed = true;
				return;
			}
			assert.equal(node.hidden, true);
			assert.equal(node.attributes.get('hx-disable'), '');
			disabledProcessed.push(node);
			assert.ok(
				node.children.every((child) => child.isConnected !== false)
			);
		},
	};
	state.document.getElementById = () => state.error;
	state.document.createElement = () => ({
		hidden: false,
		children: [],
		attributes: new Map(),
		setAttribute(name, value) {
			this.attributes.set(name, value);
		},
		append(...nodes) {
			this.children.push(...nodes);
		},
	});
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:beforeRequest')({ detail: { elt: state.form } });
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: swapped,
			requestConfig: { elt: state.form },
			xhr: { status: 200 },
		},
	});
	await Promise.resolve();
	await Promise.resolve();
	assert.equal(primary.textContent, 'Branch failed. ');
	assert.equal(primary.childNodes[1], inline);
	assert.equal(removed, true);
	assert.equal(processed, true);
	assert.deepEqual(details[0].children, rich);
	assert.equal(details[0].hidden, false);
	primary.childElementCount = 1;
	primary.parentElement = content;
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: {} },
	});
	await Promise.resolve();
	await Promise.resolve();
	assert.match(primary.textContent, /could not complete/);
	assert.equal(details[0].hidden, true);
	assert.deepEqual(details[0].children, rich);
	assert.equal(details[1].hidden, true);
	assert.equal(details[1].children[1], inline);
	assert.equal(inline.isConnected, true);
	assert.deepEqual(disabledProcessed, details);
});

test('a failure is spoken once through the shared helper without a live role', () => {
	const state = fixture();
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: {} },
	});
	assert.equal(state.error.hidden, false);
	assert.equal(state.errorAttributes.has('role'), false);
	assert.equal(state.errorAttributes.has('aria-live'), false);
	assert.equal(state.errorAttributes.get('tabindex'), '-1');
	assert.match(state.error.textContent, /could not complete/);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{
			message: 'We could not complete that request. Please try again.',
			type: 'assertive',
		},
	]);
});

test('a rendered alert host announces itself and is not spoken twice', () => {
	const state = fixture();
	state.errorAttributes.set('role', 'alert');
	state.error.closest = () => state.error;
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: {} },
	});
	assert.equal(state.errorAttributes.get('role'), 'alert');
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, []);
});

test('an aria-live off ancestor uses one manual failure announcement', () => {
	const state = fixture();
	state.error.closest = () => ({ getAttribute: () => 'off' });
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: {} },
	});
	assert.equal(state.error.hidden, false);
	assert.equal(state.errorAttributes.has('role'), false);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{
			message: 'We could not complete that request. Please try again.',
			type: 'assertive',
		},
	]);
});

test('a muted target is spoken once and keeps its muted live attribute', () => {
	const state = fixture();
	state.errorAttributes.set('aria-live', 'off');
	state.error.closest = () => state.error;
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: {} },
	});
	assert.equal(state.errorAttributes.has('role'), false);
	assert.equal(state.errorAttributes.get('aria-live'), 'off');
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{
			message: 'We could not complete that request. Please try again.',
			type: 'assertive',
		},
	]);
});

test('a whole-admin failure leaves unrelated WordPress notices and their actions untouched', () => {
	for (const scenario of ['core-wrapper', 'core-marker', 'no-core']) {
		const state = fixture();
		const wrapper = { className: 'ran-booster-admin' };
		const action = {
			href: 'https://example.test/details',
			isConnected: true,
		};
		const globalAttributes = new Map([['class', 'notice notice-error']]);
		let globalFocused = false;
		let globalRemoved = false;
		const globalNotice = {
			hidden: false,
			textContent: 'Third-party service unavailable.',
			children: [action],
			closest: () => null,
			hasAttribute: (name) => globalAttributes.has(name),
			setAttribute: (name, value) => globalAttributes.set(name, value),
			querySelector: () => ({
				textContent: 'Third-party service unavailable.',
			}),
			focus() {
				globalFocused = true;
			},
			remove() {
				globalRemoved = true;
			},
		};
		let coreFocused = false;
		const coreAttributes = new Map();
		if (scenario === 'core-marker') {
			coreAttributes.set('data-ran-booster-admin-mutation-error', '');
		}
		const coreNotice = {
			hidden: false,
			textContent: 'Settings changed. Review the current settings.',
			hasAttribute: (name) => coreAttributes.has(name),
			setAttribute: (name, value) => coreAttributes.set(name, value),
			closest: (selector) =>
				selector === '.ran-booster-admin' && scenario === 'core-wrapper'
					? wrapper
					: null,
			querySelector: () => ({
				textContent: 'Settings changed. Review the current settings.',
			}),
			focus() {
				coreFocused = true;
			},
		};
		const scope = {
			matches: () => false,
			querySelectorAll: (selector) =>
				selector.includes('repository-branch-check')
					? []
					: [
							globalNotice,
							...(scenario === 'no-core' ? [] : [coreNotice]),
						],
		};
		state.form.hasAttribute = (name) =>
			name === 'data-ran-booster-relocate-rendered-error';
		state.error.textContent = '';
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		state.listeners.get('htmx:beforeRequest')({
			detail: { elt: state.form },
		});
		state.listeners.get('htmx:afterSwap')({
			detail: {
				elt: scope,
				requestConfig: { elt: state.form },
				xhr: { status: 409 },
			},
		});
		assert.equal(globalFocused, false, scenario);
		assert.equal(globalRemoved, false, scenario);
		assert.equal(globalNotice.children[0], action, scenario);
		assert.equal(action.isConnected, true, scenario);
		assert.deepEqual(
			[...globalAttributes],
			[['class', 'notice notice-error']],
			scenario
		);
		if (scenario === 'no-core') {
			assert.equal(coreFocused, false);
			assert.match(state.error.textContent, /could not complete/);
			assert.deepEqual(state.error.focusOptions, { preventScroll: true });
		} else {
			assert.equal(coreFocused, true, scenario);
			assert.equal(
				coreNotice.textContent,
				'Settings changed. Review the current settings.',
				scenario
			);
			assert.equal(state.error.hidden, true, scenario);
		}
	}
});

test('credential transport errors update only the child Notice and retain their focus and announcement owner', () => {
	const state = fixture();
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-credential-validation';
	const result = { textContent: 'old success', hidden: false, className: '' };
	const attributes = new Map();
	const classes = new Set(['notice', 'notice-success', 'inline']);
	const updates = [];
	const notice = {
		hidden: true,
		setAttribute: (name, value) => attributes.set(name, value),
		classList: {
			remove: (name) => classes.delete(name),
			add: (name) => classes.add(name),
		},
		dispatchEvent: (event) =>
			updates.push({
				type: event.type,
				bubbles: event.bubbles,
				intent: attributes.get('data-ran-booster-ui-notice-intent'),
				text: result.textContent,
				hidden: notice.hidden,
			}),
	};
	result.closest = (selector) =>
		selector === '[data-ran-booster-ui-notice]' ? notice : null;
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.type = type;
			this.bubbles = options.bubbles;
		}
	};
	state.error.textContent = 'Expiry unknown';
	state.error.querySelector = (selector) =>
		selector === '[data-ran-booster-credential-result]' ? result : null;
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('htmx:sendError')({
		detail: { elt: state.form, xhr: { status: 0 } },
	});
	assert.equal(state.error.textContent, 'Expiry unknown');
	assert.equal(classes.has('notice-success'), false);
	assert.equal(classes.has('notice-error'), true);
	assert.equal(attributes.get('data-ran-booster-ui-notice-intent'), 'error');
	assert.deepEqual(state.noticeIntents, [{ host: notice, intent: 'error' }]);
	assert.equal(
		result.textContent,
		'We could not complete that request. Please try again.'
	);
	assert.equal(notice.hidden, false);
	// The static Notice redraws through the helper; nothing remounts it.
	assert.deepEqual(updates, []);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
	assert.deepEqual(state.announcements, [
		{ message: result.textContent, type: 'assertive' },
	]);
});

// A minimal DOM that honours the selector: each node names the ancestors it
// sits under, and an unknown selector part fails the test instead of matching.
function stubDocument(nodes) {
	const ancestors = {
		'#wpbody-content': 'wpbody',
		'.wrap.ran-booster-admin': 'frame',
	};
	// A node names its classes and attributes; `:not([attr])` chains exclude.
	const matches = (token, node) => {
		const [base, ...nots] = token.split(':not(');
		const attribute = (part) => part.replace(/\)$/, '').slice(1, -1);
		const has = (part) => {
			const [name, value] = part.split('=');
			return value === undefined
				? name in (node.attributes ?? {})
				: node.attributes?.[name] === value.replaceAll('"', '');
		};
		const known = base.startsWith('.')
			? node.classes?.includes(base.slice(1))
			: has(base.slice(1, -1));
		return known && nots.every((part) => !has(attribute(part)));
	};
	return {
		querySelectorAll: () => [],
		querySelector(selector) {
			const parts = selector
				.split(/,\s*/)
				.map((part) => part.trim().split(/ (.+)/).slice(0, 2));
			for (const [ancestor] of parts) {
				assert.ok(
					ancestors[ancestor],
					`Unexpected ancestor ${ancestor}`
				);
			}
			return (
				nodes.find((node) =>
					parts.some(
						([ancestor, descendant]) =>
							node.under.includes(ancestors[ancestor]) &&
							matches(descendant, node)
					)
				) ?? null
			);
		},
	};
}

function runCleanPackageResultUrl({ href, nodes = [] }) {
	const replaced = [];
	const run = new Function(
		'window',
		'document',
		`${extractFunction('cleanPackageResultUrl').replace(/^\t/gm, '')}\nreturn cleanPackageResultUrl();`
	);
	const result = run(
		{
			location: { href },
			ranBoosterFeedback: {
				cleanResultUrl: () => replaced.push('cleaned'),
			},
			history: {
				state: null,
				replaceState: (state, title, url) => replaced.push(String(url)),
			},
		},
		stubDocument(nodes)
	);
	return { result, replaced };
}

const signed = (operation) =>
	`https://example.test/wp-admin/admin.php?page=ran-booster-plugins&ran_booster_result=${operation}&ran_booster_package=a%2Fb.php&_ran_booster_notice_nonce=abc123`;

test('the persistent server marker confirms a result after its feedback item is consumed', () => {
	const marker = {
		under: ['wpbody'],
		attributes: { 'data-ran-booster-confirmed-package-result': '' },
	};
	const { result, replaced } = runCleanPackageResultUrl({
		href: signed('install'),
		nodes: [marker],
	});
	assert.equal(result, true);
	assert.equal(replaced.length, 1);
});

test('a signed address without the server marker cannot confirm a result', () => {
	const { result, replaced } = runCleanPackageResultUrl({
		href: signed('install'),
	});
	assert.equal(result, false);
	assert.deepEqual(replaced, []);
});

test('a coded or excluded notice does not override a server confirmation', () => {
	const marker = {
		under: ['wpbody'],
		attributes: { 'data-ran-booster-confirmed-package-result': '' },
	};
	for (const attributes of [
		{ 'data-intent': 'error', 'data-feedback-key': 'failure' },
		{ 'data-ran-booster-provider-storage-notice': '' },
		{ 'data-ran-booster-assistance-site-notice': '' },
	]) {
		const { result } = runCleanPackageResultUrl({
			href: signed('install'),
			nodes: [marker, { under: ['wpbody', 'frame'], attributes }],
		});
		assert.equal(result, true);
	}
});

test('package-save-submitter routes busy label and disable state to the triggering Save and check button', () => {
	const state = fixture();
	const saveButton = state.button;
	saveButton.dataset = {};
	saveButton.isConnected = true;
	saveButton.style = { minInlineSize: '' };
	saveButton.childNodes = [{ nodeValue: 'Save plugin settings' }];
	saveButton.getBoundingClientRect = () => ({ width: 150 });
	saveButton.replaceChildren = (...nodes) => {
		saveButton.childNodes = nodes;
	};
	saveButton.setAttribute('data-ran-booster-busy-label', 'Saving…');
	saveButton.setAttribute(
		'data-ran-booster-busy-message',
		'Saving package settings. This can take a few seconds.'
	);
	saveButton.matches = (selector) =>
		[
			'[data-ran-booster-enhanced-mutation]',
			'[data-ran-booster-package-settings-save]',
			'a, button',
		].includes(selector);
	saveButton.hasAttribute = () => false;

	const status = { textContent: '' };
	const checkAttributes = new Map([
		['data-ran-booster-busy-label', 'Saving…'],
		[
			'data-ran-booster-busy-message',
			'Saving package settings. This can take a few seconds.',
		],
	]);
	const checkButton = {
		classList: classList(),
		disabled: false,
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Save and check' }],
		form: {
			querySelector: (selector) =>
				selector === '[data-ran-booster-submit-busy-status]'
					? status
					: null,
		},
		getBoundingClientRect: () => ({ width: 120 }),
		replaceChildren(...nodes) {
			this.childNodes = nodes;
		},
		getAttribute: (name) => checkAttributes.get(name) ?? null,
		setAttribute: (name, value) => checkAttributes.set(name, String(value)),
		removeAttribute: (name) => checkAttributes.delete(name),
	};

	state.document.createElement = (tag) => ({
		tagName: tag.toUpperCase(),
		attributes: new Map(),
		textContent: '',
		setAttribute(name, value) {
			this.attributes.set(name, String(value));
		},
	});

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const xhr = { status: 200, addEventListener() {} };
	state.listeners.get('ran-booster:package-save-submitter')({
		detail: { target: saveButton, submitter: checkButton },
	});
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: saveButton, xhr },
	});
	state.listeners.get('ran-booster:package-save-submitter')({
		detail: { target: saveButton, submitter: null },
	});

	assert.equal(saveButton.disabled, true);
	assert.equal(saveButton.getAttribute('aria-busy'), 'true');
	assert.equal(saveButton.childNodes[0].nodeValue, 'Save plugin settings');
	assert.equal(checkButton.disabled, true);
	assert.equal(checkButton.getAttribute('aria-busy'), 'true');
	assert.equal(checkButton.childNodes[0].textContent, 'Saving…');
	assert.equal(
		status.textContent,
		'Saving package settings. This can take a few seconds.'
	);

	const idleEvents = [];
	state.document.dispatchEvent = (event) => {
		idleEvents.push(event);
	};
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.type = type;
			this.detail = options?.detail;
		}
	};

	state.listeners.get('htmx:afterRequest')({
		detail: { elt: saveButton, xhr },
	});
	assert.equal(saveButton.disabled, false);
	assert.equal(saveButton.getAttribute('aria-busy'), null);
	assert.equal(checkButton.disabled, false);
	assert.equal(checkButton.getAttribute('aria-busy'), null);
	assert.equal(checkButton.childNodes[0].nodeValue, 'Save and check');
	assert.equal(status.textContent, '');
	assert.equal(idleEvents.length, 1);
	assert.equal(idleEvents[0].type, 'ran-booster:enhanced-mutation-idle');
	assert.equal(idleEvents[0].detail.target, saveButton);

	// A subsequent save without the handoff uses saveButton itself.
	const secondXhr = { status: 200, addEventListener() {} };
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: saveButton, xhr: secondXhr },
	});
	assert.equal(saveButton.childNodes[0].textContent, 'Saving…');
	assert.equal(checkButton.disabled, false);
	assert.equal(checkButton.childNodes[0].nodeValue, 'Save and check');
});

test('initSubmitBusy applies and restores busy feedback for armed and fallback native Save and check submits', async () => {
	const documentListeners = new Map();
	const windowListeners = new Map();
	const dispatched = [];
	const status = { textContent: '' };
	const makeButton = (label, busyLabel, busyMessage) => {
		const attrs = new Map([
			['data-ran-booster-busy-label', busyLabel],
			['data-ran-booster-busy-message', busyMessage],
		]);
		return {
			classList: classList(),
			disabled: false,
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: label }],
			matches: (selector) => selector === 'button[type="submit"]',
			getBoundingClientRect: () => ({ width: 120 }),
			replaceChildren(...nodes) {
				this.childNodes = nodes;
			},
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
		};
	};
	const saveButton = makeButton(
		'Save plugin settings',
		'Saving…',
		'Saving package settings. This can take a few seconds.'
	);
	const checkButton = makeButton(
		'Save and check',
		'Saving…',
		'Saving package settings. This can take a few seconds.'
	);
	const formAttrs = new Map();
	const editForm = {
		id: 'ran-booster-package-edit-form',
		classList: classList(),
		elements: [saveButton],
		matches: () => false,
		contains: () => false,
		querySelector: (selector) =>
			selector === '[data-ran-booster-submit-busy-status]'
				? status
				: null,
		querySelectorAll: () => [],
		setAttribute: (name, value) => formAttrs.set(name, String(value)),
		removeAttribute: (name) => formAttrs.delete(name),
		getAttribute: (name) => formAttrs.get(name) ?? null,
	};
	const document = {
		addEventListener: (name, fn) => documentListeners.set(name, fn),
		dispatchEvent: (event) => dispatched.push(event),
		querySelectorAll: () => [],
		getElementById: (id) =>
			id === 'ran-booster-package-edit-form' ? editForm : null,
		createElement: (tag) => ({
			tagName: tag.toUpperCase(),
			attributes: new Map(),
			textContent: '',
			setAttribute(name, value) {
				this.attributes.set(name, String(value));
			},
		}),
	};
	const window = {
		CustomEvent: class {
			constructor(type, options) {
				this.type = type;
				this.detail = options?.detail;
			}
		},
		addEventListener: (name, fn) => windowListeners.set(name, fn),
	};

	loadFunction('initSubmitBusy', { document, window })();

	// Cancelled submit does not apply busy state.
	documentListeners.get('ran-booster:native-submit-busy')({
		detail: { form: editForm, mode: 'arm', submitter: checkButton },
	});
	documentListeners.get('submit')({
		target: editForm,
		submitter: saveButton,
		defaultPrevented: true,
		preventDefault() {},
	});
	assert.equal(checkButton.getAttribute('aria-busy'), null);
	assert.equal(saveButton.disabled, false);

	// A later submit listener cancelling the event rolls back busy state in the microtask.
	const lateCancelled = {
		target: editForm,
		submitter: saveButton,
		defaultPrevented: false,
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	documentListeners.get('submit')(lateCancelled);
	assert.equal(checkButton.getAttribute('aria-busy'), 'true');
	assert.equal(saveButton.disabled, true);
	lateCancelled.preventDefault();
	await Promise.resolve();
	assert.equal(editForm.getAttribute('aria-busy'), null);
	assert.equal(checkButton.getAttribute('aria-busy'), null);
	assert.equal(checkButton.childNodes[0].nodeValue, 'Save and check');
	assert.equal(saveButton.disabled, false);
	assert.equal(status.textContent, '');
	assert.equal(dispatched.at(-1).type, 'ran-booster:enhanced-mutation-idle');
	assert.equal(dispatched.at(-1).detail.target, editForm);

	// Valid armed requestSubmit applies busy state to the clicked button and disables Save.
	documentListeners.get('submit')({
		target: editForm,
		submitter: saveButton,
		defaultPrevented: false,
		preventDefault() {},
	});
	documentListeners.get('ran-booster:native-submit-busy')({
		detail: { form: editForm, mode: 'arm', submitter: null },
	});
	assert.equal(editForm.getAttribute('aria-busy'), 'true');
	assert.equal(checkButton.getAttribute('aria-busy'), 'true');
	assert.equal(checkButton.childNodes[0].textContent, 'Saving…');
	assert.equal(
		status.textContent,
		'Saving package settings. This can take a few seconds.'
	);
	assert.equal(saveButton.disabled, true);

	// Persisted pageshow restores both buttons and dispatches idle.
	windowListeners.get('pageshow')({ persisted: true });
	assert.equal(editForm.getAttribute('aria-busy'), null);
	assert.equal(checkButton.getAttribute('aria-busy'), null);
	assert.equal(checkButton.childNodes[0].nodeValue, 'Save and check');
	assert.equal(saveButton.disabled, false);
	assert.equal(status.textContent, '');
	assert.equal(dispatched.at(-1).type, 'ran-booster:enhanced-mutation-idle');
	assert.equal(dispatched.at(-1).detail.target, editForm);

	// Legacy submit() fallback uses mode: 'apply' directly and also resets on persisted pageshow.
	documentListeners.get('ran-booster:native-submit-busy')({
		detail: { form: editForm, mode: 'apply', submitter: checkButton },
	});
	assert.equal(editForm.getAttribute('aria-busy'), 'true');
	assert.equal(checkButton.getAttribute('aria-busy'), 'true');
	assert.equal(checkButton.childNodes[0].textContent, 'Saving…');
	assert.equal(saveButton.disabled, true);

	windowListeners.get('pageshow')({ persisted: true });
	assert.equal(checkButton.getAttribute('aria-busy'), null);
	assert.equal(saveButton.disabled, false);
});

test('server-requested disclosure open state takes precedence over pre-save closed restoration and clears on follow-up settlement', () => {
	const state = fixture();
	state.window.ranBoosterUI = {};
	state.window.location = {
		href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
	};
	state.window.DOMParser = class {
		parseFromString(html) {
			return {
				querySelectorAll: (selector) =>
					selector === '[data-ran-booster-force-open]' &&
					html.includes('data-ran-booster-force-open')
						? [
								{
									id: 'ran-booster-advanced-source-settings-disclosure',
								},
							]
						: [],
			};
		}
	};
	state.form.hasAttribute = (name) =>
		name === 'data-ran-booster-package-settings-save';
	const init = loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	});
	const forceOpenAdvanced = {
		id: 'ran-booster-advanced-source-settings-disclosure',
		open: true,
		hasAttribute: (name) => name === 'data-ran-booster-force-open',
	};
	const dangerZone = {
		id: 'ran-booster-package-danger-zone',
		open: false,
		hasAttribute: () => false,
	};

	state.setPackageDisclosures([
		{ id: 'ran-booster-advanced-source-settings-disclosure', open: false },
		{ id: 'ran-booster-package-danger-zone', open: true },
	]);
	init();
	const followUpPath =
		'/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php&ran_booster_release_save_check=0123456789abcdef';
	const saveXhr = {
		status: 200,
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({ path: followUpPath })
				: null,
	};
	state.listeners.get('htmx:beforeRequest')({
		detail: { elt: state.form, xhr: saveXhr },
	});
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates[
			'ran-booster-advanced-source-settings-disclosure'
		],
		false
	);

	// The Save POST returns HX-Location, and HTMX sends the correlated follow-up GET XHR.
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: state.form, xhr: saveXhr },
	});
	const followUpXhr = {
		status: 200,
		responseText:
			'<details id="ran-booster-advanced-source-settings-disclosure" open data-ran-booster-force-open></details>',
	};
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: state.swapTarget,
			xhr: followUpXhr,
			pathInfo: { requestPath: followUpPath },
		},
	});
	state.listeners.get('htmx:beforeSwap')({
		detail: { elt: state.swapTarget, xhr: followUpXhr, shouldSwap: true },
	});
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates[
			'ran-booster-advanced-source-settings-disclosure'
		],
		true,
		'rememberedDisclosureStates promotes the server-forced disclosure to open before Disclosure mount.'
	);

	state.setPackageDisclosures([forceOpenAdvanced, dangerZone]);
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: state.swapTarget, xhr: followUpXhr },
	});

	assert.equal(
		forceOpenAdvanced.open,
		true,
		'A server-forced Advanced settings disclosure stays open after the follow-up GET swap.'
	);
	assert.equal(
		dangerZone.open,
		true,
		'Non-forced disclosures still restore their pre-save open state.'
	);

	// Settling the correlated follow-up GET clears rememberedDisclosureStates so later packages do not inherit it.
	state.listeners.get('htmx:afterSettle')({
		detail: { elt: state.swapTarget, xhr: followUpXhr },
	});
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates,
		undefined,
		'rememberedDisclosureStates clears when the follow-up GET settles.'
	);
});

test('cancelling htmx:beforeRequest rolls back busy state for Save and the clicked Save and check button without an XHR', async () => {
	const state = fixture();
	const dispatched = [];
	state.document.dispatchEvent = (event) => dispatched.push(event);
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.type = type;
			this.detail = options?.detail;
		}
	};
	state.window.ranBoosterUI = {};
	const makeClassList = () => {
		const names = new Set();
		return {
			add: (name) => names.add(name),
			remove: (name) => names.delete(name),
			contains: (name) => names.has(name),
		};
	};
	const saveAttrs = new Map([
		['id', 'ran-booster-package-settings-save'],
		['data-ran-booster-enhanced-mutation', ''],
		['data-ran-booster-package-settings-save', ''],
	]);
	const saveButton = {
		id: 'ran-booster-package-settings-save',
		classList: makeClassList(),
		disabled: false,
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Save plugin settings' }],
		matches: (selector) =>
			selector.includes('button') ||
			selector === '[data-ran-booster-package-settings-save]',
		closest: (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]'
				? saveButton
				: null,
		hasAttribute: (name) => saveAttrs.has(name),
		getAttribute: (name) => saveAttrs.get(name) ?? null,
		setAttribute: (name, value) => saveAttrs.set(name, String(value)),
		removeAttribute: (name) => saveAttrs.delete(name),
		getBoundingClientRect: () => ({ width: 120 }),
		replaceChildren(...nodes) {
			this.childNodes = nodes;
		},
	};
	const checkAttrs = new Map([
		['id', 'ran-booster-release-readiness-check'],
		['data-ran-booster-busy-label', 'Saving…'],
	]);
	const checkButton = {
		id: 'ran-booster-release-readiness-check',
		classList: makeClassList(),
		disabled: false,
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Save and check' }],
		matches: (selector) =>
			selector.includes('button') ||
			selector === '[data-ran-booster-package-settings-save]',
		hasAttribute: (name) => checkAttrs.has(name),
		getAttribute: (name) => checkAttrs.get(name) ?? null,
		setAttribute: (name, value) => checkAttrs.set(name, String(value)),
		removeAttribute: (name) => checkAttrs.delete(name),
		getBoundingClientRect: () => ({ width: 120 }),
		replaceChildren(...nodes) {
			this.childNodes = nodes;
		},
	};
	state.setPackageDisclosures([
		{ id: 'ran-booster-advanced-source-settings-disclosure', open: false },
	]);
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	// Already-prevented beforeRequest never starts busy feedback.
	state.listeners.get('ran-booster:package-save-submitter')({
		detail: { target: saveButton, submitter: checkButton },
	});
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: true,
		detail: { elt: saveButton, xhr: { id: 'early-veto' } },
		preventDefault() {},
	});
	assert.equal(saveButton.disabled, false);
	assert.equal(checkButton.disabled, false);
	assert.equal(checkButton.getAttribute('aria-busy'), null);

	// A later listener cancelling beforeRequest sends no XHR and emits no afterRequest;
	// the microtask rolls back both buttons, restores the label, and emits idle.
	const lateVeto = {
		defaultPrevented: false,
		detail: { elt: saveButton, xhr: { id: 'late-veto' } },
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	state.listeners.get('htmx:beforeRequest')(lateVeto);
	assert.equal(saveButton.getAttribute('aria-busy'), 'true');
	assert.equal(saveButton.disabled, true);
	assert.equal(checkButton.disabled, true);
	assert.equal(checkButton.getAttribute('aria-busy'), 'true');
	assert.equal(checkButton.childNodes[0].textContent, 'Saving…');

	lateVeto.preventDefault();
	await Promise.resolve();

	assert.equal(saveButton.getAttribute('aria-busy'), null);
	assert.equal(saveButton.disabled, false);
	assert.equal(checkButton.disabled, false);
	assert.equal(checkButton.getAttribute('aria-busy'), null);
	assert.equal(checkButton.childNodes[0].nodeValue, 'Save and check');
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates,
		undefined
	);
	assert.equal(dispatched.at(-1).type, 'ran-booster:enhanced-mutation-idle');
	assert.equal(dispatched.at(-1).detail.target, saveButton);
});

test('a vetoed later Save restores an earlier in-flight request record and cleans up its beforeOnLoad listener', async () => {
	const state = fixture();
	const announced = [];
	state.window.ranBoosterAnnounce = (message) => announced.push(message);
	const target = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const editFields = {
		'ran_booster[action]': { value: 'edit-plugin' },
		'ran_booster[file]': { value: 'example/example.php' },
	};
	const updatedTarget = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
		querySelector: (selector) => {
			if (selector === '[data-ran-booster-package-saved]') {
				return {
					isConnected: true,
					dataset: {
						ranBoosterSavedPackage: 'example/example.php',
						ranBoosterSavedType: 'plugin',
					},
					textContent: 'Plugin settings saved.',
					remove() {},
				};
			}
			if (selector === '#ran-booster-package-edit-form') {
				return {
					elements: {
						namedItem: (name) => editFields[name] ?? null,
					},
				};
			}
			return null;
		},
	};
	let currentRegion = target;
	state.document.getElementById = (id) =>
		id === target.id ? currentRegion : null;
	const editForm = {
		id: 'ran-booster-package-edit-form',
		elements: {
			namedItem: (name) => editFields[name] ?? null,
		},
	};
	const makeSaveTrigger = (id) => {
		const attrs = new Map([
			['id', id],
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-settings-save', ''],
		]);
		const beforeOnLoadListeners = new Set();
		const trigger = {
			id,
			form: editForm,
			isConnected: true,
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: 'Save' }],
			matches: (selector) =>
				selector.includes('button') ||
				selector === '[data-ran-booster-package-settings-save]',
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? trigger
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener: (name, fn) => {
				if (name === 'htmx:beforeOnLoad') {
					beforeOnLoadListeners.add(fn);
				}
			},
			removeEventListener: (name, fn) => {
				if (name === 'htmx:beforeOnLoad') {
					beforeOnLoadListeners.delete(fn);
				}
			},
			beforeOnLoadListeners,
		};
		return trigger;
	};
	const firstTrigger = makeSaveTrigger('first-save');
	const secondTrigger = makeSaveTrigger('second-save');
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const firstXhr = {
		status: 200,
		addEventListener() {},
		getResponseHeader: () => null,
	};
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: firstTrigger, target, xhr: firstXhr },
		preventDefault() {},
	});
	// Earlier request completes its beforeOnLoad check and is ready to swap.
	firstTrigger.beforeOnLoadListeners.forEach((fn) =>
		fn({ detail: { xhr: firstXhr }, preventDefault() {} })
	);

	// A second Save on the same target is vetoed in htmx:beforeRequest.
	const vetoedXhr = { status: 0, addEventListener() {} };
	const vetoedEvent = {
		defaultPrevented: false,
		detail: { elt: secondTrigger, target, xhr: vetoedXhr },
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	state.listeners.get('htmx:beforeRequest')(vetoedEvent);
	assert.equal(secondTrigger.beforeOnLoadListeners.size, 1);
	vetoedEvent.preventDefault();
	await Promise.resolve();

	assert.equal(
		secondTrigger.beforeOnLoadListeners.size,
		0,
		'Cancelled beforeRequest removes its beforeOnLoad listener.'
	);

	// The earlier request's swap and settle still pass freshness and announce the saved notice.
	currentRegion = updatedTarget;
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: updatedTarget, xhr: firstXhr },
	});
	state.listeners.get('htmx:afterSettle')({
		detail: { elt: updatedTarget, xhr: firstXhr },
	});
	assert.deepEqual(announced, ['Plugin settings saved.']);
});

test('repeated committed Saves on a retained target release predecessor records on beforeSend while in flight', async () => {
	v8.setFlagsFromString('--expose_gc');
	const gc = vm.runInNewContext('gc');
	const state = fixture();
	const announced = [];
	state.window.ranBoosterAnnounce = (message) => announced.push(message);
	const recordRefs = [];
	const OrigWeakMap = globalThis.WeakMap;
	class InspectableWeakMap extends OrigWeakMap {
		set(key, value) {
			if (key?.id === 'ran-booster-package-edit-region') {
				recordRefs.push(new WeakRef(value));
			}
			return super.set(key, value);
		}
	}
	const target = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const editFields = {
		'ran_booster[action]': { value: 'edit-plugin' },
		'ran_booster[file]': { value: 'example/example.php' },
	};
	const editForm = {
		id: 'ran-booster-package-edit-form',
		elements: {
			namedItem: (name) => editFields[name] ?? null,
		},
	};
	const attrs = new Map([
		['id', 'ran-booster-package-settings-save'],
		['data-ran-booster-enhanced-mutation', ''],
		['data-ran-booster-package-settings-save', ''],
	]);
	const beforeOnLoadListeners = new Set();
	const trigger = {
		id: 'ran-booster-package-settings-save',
		form: editForm,
		isConnected: true,
		disabled: false,
		classList: { add() {}, remove() {}, contains: () => false },
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Save' }],
		matches: (selector) =>
			selector.includes('button') ||
			selector === '[data-ran-booster-package-settings-save]',
		closest: (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]'
				? trigger
				: null,
		hasAttribute: (name) => attrs.has(name),
		getAttribute: (name) => attrs.get(name) ?? null,
		setAttribute: (name, value) => attrs.set(name, String(value)),
		removeAttribute: (name) => attrs.delete(name),
		addEventListener: (name, fn) => {
			if (name === 'htmx:beforeOnLoad') {
				beforeOnLoadListeners.add(fn);
			}
		},
		removeEventListener: (name, fn) => {
			if (name === 'htmx:beforeOnLoad') {
				beforeOnLoadListeners.delete(fn);
			}
		},
	};
	state.document.getElementById = (id) => (id === target.id ? target : null);
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
		WeakMap: InspectableWeakMap,
	})();

	const xhrRefs = [];
	const runSave = (index, finish) => {
		const loadendListeners = [];
		const xhr = {
			id: `retry-${index}`,
			status: 422,
			addEventListener: (name, fn) => {
				if (name === 'loadend') {
					loadendListeners.push(fn);
				}
			},
			getResponseHeader: () => null,
		};
		xhrRefs.push(new WeakRef(xhr));
		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: trigger, target, xhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: trigger, target, xhr },
		});
		if (finish) {
			state.listeners.get('htmx:afterRequest')({
				detail: { elt: trigger, target, xhr },
			});
			loadendListeners.forEach((fn) => fn());
			return null;
		}
		return { xhr, loadendListeners };
	};

	for (let i = 0; i < 9; i += 1) {
		runSave(i, true);
	}
	// Keep the 10th request in flight (after beforeSend, before loadend) to prove zero
	// completed predecessors remain reachable through listener closures or target records.
	const inFlight = runSave(9, false);
	await new Promise((resolve) => setTimeout(resolve, 0));
	gc();
	await new Promise((resolve) => setTimeout(resolve, 0));
	gc();

	assert.equal(
		xhrRefs.slice(0, 9).filter((ref) => ref.deref() !== undefined).length,
		0,
		'No earlier completed XHR may remain reachable while the 10th request is in flight.'
	);
	assert.equal(
		recordRefs.slice(0, 9).filter((ref) => ref.deref() !== undefined)
			.length,
		0,
		'No earlier completed request record may remain reachable while the 10th request is in flight.'
	);

	// A late before-request cancellation for the committed 10th request is a no-op.
	const lateCancel = {
		defaultPrevented: false,
		detail: { elt: trigger, target, xhr: inFlight.xhr },
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	state.listeners.get('htmx:before-request')(lateCancel);
	lateCancel.preventDefault();
	await Promise.resolve();
	assert.equal(beforeOnLoadListeners.size, 1);

	state.listeners.get('htmx:afterRequest')({
		detail: { elt: trigger, target, xhr: inFlight.xhr },
	});
	inFlight.loadendListeners.forEach((fn) => fn());
	assert.equal(beforeOnLoadListeners.size, 0);
	assert.deepEqual(announced, []);
});

test('cancelling htmx:before-request or an extension veto rolls back Save busy state, while beforeSend commits it', async () => {
	const state = fixture();
	const dispatched = [];
	state.document.dispatchEvent = (event) => dispatched.push(event);
	state.window.CustomEvent = class {
		constructor(type, options) {
			this.type = type;
			this.detail = options?.detail;
		}
	};
	state.window.htmx = {};
	const makeClassList = () => {
		const names = new Set();
		return {
			add: (name) => names.add(name),
			remove: (name) => names.delete(name),
			contains: (name) => names.has(name),
		};
	};
	const saveAttrs = new Map([
		['id', 'ran-booster-package-settings-save'],
		['data-ran-booster-enhanced-mutation', ''],
		['data-ran-booster-package-settings-save', ''],
	]);
	const saveButton = {
		id: 'ran-booster-package-settings-save',
		classList: makeClassList(),
		disabled: false,
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Save plugin settings' }],
		matches: (selector) =>
			selector.includes('button') ||
			selector === '[data-ran-booster-package-settings-save]',
		closest: (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]'
				? saveButton
				: null,
		hasAttribute: (name) => saveAttrs.has(name),
		getAttribute: (name) => saveAttrs.get(name) ?? null,
		setAttribute: (name, value) => saveAttrs.set(name, String(value)),
		removeAttribute: (name) => saveAttrs.delete(name),
		getBoundingClientRect: () => ({ width: 120 }),
		replaceChildren(...nodes) {
			this.childNodes = nodes;
		},
	};
	const checkAttrs = new Map([
		['id', 'ran-booster-release-readiness-check'],
		['data-ran-booster-busy-label', 'Saving…'],
	]);
	const checkButton = {
		id: 'ran-booster-release-readiness-check',
		classList: makeClassList(),
		disabled: false,
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Save and check' }],
		matches: (selector) => selector.includes('button'),
		hasAttribute: (name) => checkAttrs.has(name),
		getAttribute: (name) => checkAttrs.get(name) ?? null,
		setAttribute: (name, value) => checkAttrs.set(name, String(value)),
		removeAttribute: (name) => checkAttrs.delete(name),
		getBoundingClientRect: () => ({ width: 120 }),
		replaceChildren(...nodes) {
			this.childNodes = nodes;
		},
	};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();
	state.listeners.get('ran-booster:package-save-submitter')({
		detail: { target: saveButton, submitter: checkButton },
	});

	// 1. htmx:beforeRequest passes, then HTMX 2.0.10's kebab-case htmx:before-request is cancelled.
	const kebabXhr = { id: 'kebab-veto' };
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveButton, xhr: kebabXhr },
		preventDefault() {},
	});
	const kebabEvent = {
		defaultPrevented: false,
		detail: { elt: saveButton, xhr: kebabXhr },
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	state.listeners.get('htmx:before-request')(kebabEvent);
	kebabEvent.preventDefault();
	await Promise.resolve();
	assert.equal(saveButton.getAttribute('aria-busy'), null);
	assert.equal(saveButton.disabled, false);
	assert.equal(checkButton.disabled, false);
	assert.equal(checkButton.childNodes[0].nodeValue, 'Save and check');
	assert.equal(dispatched.at(-1).type, 'ran-booster:enhanced-mutation-idle');

	// 2. An HTMX extension vetoes without calling preventDefault(), so beforeSend never fires.
	const extVetoXhr = { id: 'ext-veto', send() {} };
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveButton, xhr: extVetoXhr },
		preventDefault() {},
	});
	await Promise.resolve();
	assert.equal(saveButton.getAttribute('aria-busy'), null);
	assert.equal(saveButton.disabled, false);
	assert.equal(checkButton.disabled, false);

	// 3. When beforeSend fires, the accepted request remains busy after the microtask.
	const sentXhr = { id: 'sent', send() {} };
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveButton, xhr: sentXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: saveButton, xhr: sentXhr },
	});
	await Promise.resolve();
	assert.equal(saveButton.getAttribute('aria-busy'), 'true');
	assert.equal(saveButton.disabled, true);
});

test('vetoing a source-choice navigation after an earlier one completed keeps source progress hidden', async () => {
	const state = fixture();
	const progress = { hidden: true };
	state.document.querySelector = (selector) =>
		selector === '[data-ran-booster-source-progress]' ? progress : null;
	const makeSourceLink = () => {
		const attrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-source-choice', 'release_asset'],
		]);
		const link = {
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: 'Published releases' }],
			matches: (selector) => selector.includes('a'),
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? link
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
		};
		return link;
	};
	const link = makeSourceLink();
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	// First source navigation runs and completes, hiding progress while retaining sourceRequest.
	const firstXhr = { id: 'source-1' };
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: link, xhr: firstXhr },
		preventDefault() {},
	});
	assert.equal(progress.hidden, false);
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: link, xhr: firstXhr },
	});
	assert.equal(progress.hidden, true);

	// Second source navigation is vetoed; rollback must keep progress hidden.
	const secondXhr = { id: 'source-2' };
	const secondEvent = {
		defaultPrevented: false,
		detail: { elt: link, xhr: secondXhr },
		preventDefault() {
			this.defaultPrevented = true;
		},
	};
	state.listeners.get('htmx:beforeRequest')(secondEvent);
	assert.equal(progress.hidden, false);
	secondEvent.preventDefault();
	await Promise.resolve();
	assert.equal(
		progress.hidden,
		true,
		'Rollback must not re-show source progress after the earlier navigation already finished.'
	);
});

test('completed, aborted, and 204 no-swap source-choice navigations release the previous #wpbody-content target and its detached controls', async () => {
	v8.setFlagsFromString('--expose_gc');
	const gc = vm.runInNewContext('gc');

	for (const outcome of ['swap', 'abort', 'no-swap-204']) {
		const state = fixture();
		state.window.ranBoosterUI = {};
		const progress = { hidden: true };
		state.document.querySelector = (selector) =>
			selector === '[data-ran-booster-source-progress]' ? progress : null;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();

		const refs = (() => {
			const detachedForm = { id: 'ran-booster-package-edit-form' };
			const detachedSave = { id: 'ran-booster-package-settings-save' };
			const detachedCheck = { id: 'ran-booster-branch-readiness-check' };
			const oldTarget = {
				id: 'wpbody-content',
				isConnected: true,
				children: [detachedForm, detachedSave, detachedCheck],
			};
			const attrs = new Map([
				['data-ran-booster-enhanced-mutation', ''],
				['data-ran-booster-source-choice', 'release_asset'],
			]);
			const beforeOnLoadListeners = new Set();
			const sourceLink = {
				isConnected: true,
				disabled: false,
				ownerDocument: state.document,
				classList: { add() {}, remove() {}, contains: () => false },
				style: { minInlineSize: '' },
				childNodes: [{ nodeValue: 'Published releases' }],
				matches: (selector) => selector === 'a, button',
				closest: (selector) =>
					selector === '[data-ran-booster-enhanced-mutation]'
						? sourceLink
						: null,
				hasAttribute: (name) => attrs.has(name),
				getAttribute: (name) => attrs.get(name) ?? null,
				setAttribute: (name, value) => attrs.set(name, String(value)),
				removeAttribute: (name) => attrs.delete(name),
				addEventListener: (name, fn) => {
					if (name === 'htmx:beforeOnLoad') {
						beforeOnLoadListeners.add(fn);
					}
				},
				removeEventListener: (name, fn) => {
					if (name === 'htmx:beforeOnLoad') {
						beforeOnLoadListeners.delete(fn);
					}
				},
			};
			const loadendListeners = [];
			const xhr = {
				id: `source-nav-${outcome}`,
				status: outcome === 'no-swap-204' ? 204 : 200,
				addEventListener: (name, fn) => {
					if (name === 'loadend') {
						loadendListeners.push(fn);
					}
				},
				getResponseHeader: () => null,
			};

			state.listeners.get('htmx:beforeRequest')({
				defaultPrevented: false,
				detail: { elt: sourceLink, target: oldTarget, xhr },
				preventDefault() {},
			});
			assert.equal(
				beforeOnLoadListeners.size,
				1,
				`captureRequest must register the #wpbody-content request record for ${outcome}.`
			);
			state.listeners.get('htmx:beforeSend')({
				detail: { elt: sourceLink, target: oldTarget, xhr },
			});
			oldTarget.isConnected = false;
			sourceLink.isConnected = false;

			if (outcome === 'swap') {
				state.listeners.get('htmx:afterSwap')({
					detail: { elt: sourceLink, xhr },
				});
				state.listeners.get('htmx:afterRequest')({
					detail: { elt: sourceLink, xhr },
				});
				loadendListeners.forEach((fn) => fn());
				state.listeners.get('htmx:afterSettle')({
					detail: { elt: sourceLink, xhr },
				});
				while (state.animationFrames.length > 0) {
					state.animationFrames.shift()();
				}
			} else if (outcome === 'abort') {
				state.listeners.get('htmx:afterRequest')({
					detail: { elt: sourceLink, xhr },
				});
				state.listeners.get('htmx:sendAbort')({
					detail: { elt: sourceLink, xhr },
				});
				loadendListeners.forEach((fn) => fn());
			} else {
				// HTTP 204 no-swap emits afterRequest + loadend with no afterSwap or afterSettle.
				state.listeners.get('htmx:afterRequest')({
					detail: { elt: sourceLink, xhr },
				});
				loadendListeners.forEach((fn) => fn());
			}

			assert.equal(beforeOnLoadListeners.size, 0);
			return {
				targetRef: new WeakRef(oldTarget),
				formRef: new WeakRef(detachedForm),
				saveRef: new WeakRef(detachedSave),
				checkRef: new WeakRef(detachedCheck),
				xhrRef: new WeakRef(xhr),
			};
		})();

		await new Promise((resolve) => setTimeout(resolve, 0));
		gc();
		await new Promise((resolve) => setTimeout(resolve, 0));
		gc();

		assert.equal(
			state.window.ranBoosterUI.rememberedDisclosureStates,
			undefined,
			`rememberedDisclosureStates must clear on ${outcome}.`
		);
		assert.equal(
			refs.xhrRef.deref(),
			undefined,
			`Source-choice XHR must be released on ${outcome}.`
		);
		assert.equal(
			refs.targetRef.deref(),
			undefined,
			`Previous #wpbody-content target must be collectible on ${outcome}.`
		);
		assert.equal(
			refs.formRef.deref(),
			undefined,
			`Detached edit form must be collectible on ${outcome}.`
		);
		assert.equal(
			refs.saveRef.deref(),
			undefined,
			`Detached Save button must be collectible on ${outcome}.`
		);
		assert.equal(
			refs.checkRef.deref(),
			undefined,
			`Detached Check branch button must be collectible on ${outcome}.`
		);
	}
});

test('aborting or 204-completing a superseded source-choice request preserves the newer active request', async () => {
	for (const staleOutcome of ['abort', 'no-swap-204']) {
		const state = fixture();
		state.window.ranBoosterUI = {};
		const progress = { hidden: true };
		state.document.querySelector = (selector) =>
			selector === '[data-ran-booster-source-progress]' ? progress : null;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();

		const makeLink = (choice) => {
			const attrs = new Map([
				['data-ran-booster-enhanced-mutation', ''],
				['data-ran-booster-source-choice', choice],
			]);
			const link = {
				isConnected: true,
				disabled: false,
				ownerDocument: state.document,
				classList: { add() {}, remove() {}, contains: () => false },
				style: { minInlineSize: '' },
				childNodes: [{ nodeValue: choice }],
				matches: (selector) => selector === 'a, button',
				closest: (selector) =>
					selector === '[data-ran-booster-enhanced-mutation]'
						? link
						: null,
				hasAttribute: (name) => attrs.has(name),
				getAttribute: (name) => attrs.get(name) ?? null,
				setAttribute: (name, value) => attrs.set(name, String(value)),
				removeAttribute: (name) => attrs.delete(name),
				addEventListener() {},
				removeEventListener() {},
			};
			return link;
		};

		const target = { id: 'wpbody-content', isConnected: true };
		const firstLink = makeLink('release_asset');
		const secondLink = makeLink('branch');
		const firstXhr = {
			id: `stale-${staleOutcome}`,
			status: staleOutcome === 'no-swap-204' ? 204 : 0,
			addEventListener() {},
			getResponseHeader: () => null,
		};
		const secondXhr = {
			id: `active-${staleOutcome}`,
			status: 200,
			addEventListener() {},
			getResponseHeader: () => null,
		};

		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: firstLink, target, xhr: firstXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: firstLink, target, xhr: firstXhr },
		});

		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: secondLink, target, xhr: secondXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: secondLink, target, xhr: secondXhr },
		});
		const activeDisclosureStates =
			state.window.ranBoosterUI.rememberedDisclosureStates;
		assert.notEqual(activeDisclosureStates, undefined);
		assert.equal(progress.hidden, false);

		state.listeners.get('htmx:afterRequest')({
			detail: { elt: firstLink, xhr: firstXhr },
		});
		if (staleOutcome === 'abort') {
			state.listeners.get('htmx:sendAbort')({
				detail: { elt: firstLink, xhr: firstXhr },
			});
		}
		await new Promise((resolve) => setTimeout(resolve, 0));

		assert.equal(
			progress.hidden,
			false,
			`Stale ${staleOutcome} must not hide progress for the active request.`
		);
		assert.equal(
			state.window.ranBoosterUI.rememberedDisclosureStates,
			activeDisclosureStates,
			`Stale ${staleOutcome} must not clear remembered disclosures for the active request.`
		);

		state.listeners.get('htmx:afterSwap')({
			detail: { elt: secondLink, xhr: secondXhr },
		});
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: secondLink, xhr: secondXhr },
		});
		state.listeners.get('htmx:afterSettle')({
			detail: { elt: secondLink, xhr: secondXhr },
		});
		assert.equal(progress.hidden, true);
		assert.equal(
			state.window.ranBoosterUI.rememberedDisclosureStates,
			undefined
		);
	}
});

test('a live #wpbody-content target releases the completed source XHR after abort, 204, transport error, and detached-link loadend', async () => {
	v8.setFlagsFromString('--expose_gc');
	const gc = vm.runInNewContext('gc');

	for (const outcome of [
		'abort',
		'no-swap-204',
		'transport-error',
		'detached-loadend',
	]) {
		const state = fixture();
		state.window.ranBoosterUI = {};
		const progress = { hidden: true };
		const liveTarget = { id: 'wpbody-content', isConnected: true };
		state.document.querySelector = (selector) =>
			selector === '[data-ran-booster-source-progress]' ? progress : null;
		state.document.getElementById = (id) =>
			id === 'wpbody-content' ? liveTarget : null;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();

		const xhrRef = (() => {
			const attrs = new Map([
				['data-ran-booster-enhanced-mutation', ''],
				['data-ran-booster-source-choice', 'release_asset'],
			]);
			const beforeOnLoadListeners = new Set();
			const sourceLink = {
				isConnected: true,
				disabled: false,
				dataset: {},
				ownerDocument: state.document,
				classList: { add() {}, remove() {}, contains: () => false },
				style: { minInlineSize: '' },
				childNodes: [{ nodeValue: 'Published releases' }],
				matches: (selector) => selector === 'a, button',
				closest: (selector) =>
					selector === '[data-ran-booster-enhanced-mutation]'
						? sourceLink
						: null,
				hasAttribute: (name) => attrs.has(name),
				getAttribute: (name) => attrs.get(name) ?? null,
				setAttribute: (name, value) => attrs.set(name, String(value)),
				removeAttribute: (name) => attrs.delete(name),
				addEventListener: (name, fn) => {
					if (name === 'htmx:beforeOnLoad') {
						beforeOnLoadListeners.add(fn);
					}
				},
				removeEventListener: (name, fn) => {
					if (name === 'htmx:beforeOnLoad') {
						beforeOnLoadListeners.delete(fn);
					}
				},
			};
			const loadendListeners = new Set();
			const xhr = {
				id: `live-target-${outcome}`,
				status: outcome === 'no-swap-204' ? 204 : 0,
				addEventListener: (name, fn) => {
					if (name === 'loadend') {
						loadendListeners.add(fn);
					}
				},
				removeEventListener: (name, fn) => {
					if (name === 'loadend') {
						loadendListeners.delete(fn);
					}
				},
				getResponseHeader: () => null,
			};

			state.listeners.get('htmx:beforeRequest')({
				defaultPrevented: false,
				detail: { elt: sourceLink, target: liveTarget, xhr },
				preventDefault() {},
			});
			assert.equal(beforeOnLoadListeners.size, 1);
			state.listeners.get('htmx:beforeSend')({
				detail: { elt: sourceLink, target: liveTarget, xhr },
			});

			if (outcome === 'abort') {
				state.listeners.get('htmx:afterRequest')({
					detail: { elt: sourceLink, xhr },
				});
				state.listeners.get('htmx:sendAbort')({
					detail: { elt: sourceLink, xhr },
				});
				loadendListeners.forEach((fn) => fn());
			} else if (outcome === 'no-swap-204') {
				state.listeners.get('htmx:afterRequest')({
					detail: { elt: sourceLink, xhr },
				});
				loadendListeners.forEach((fn) => fn());
			} else if (outcome === 'transport-error') {
				state.listeners.get('htmx:sendError')({
					detail: { elt: sourceLink, xhr },
				});
				state.listeners.get('htmx:afterRequest')({
					detail: { elt: sourceLink, xhr },
				});
				loadendListeners.forEach((fn) => fn());
			} else {
				// Detached element: neither afterRequest nor sendAbort bubbles to document; only XHR loadend fires.
				sourceLink.isConnected = false;
				loadendListeners.forEach((fn) => fn());
			}

			assert.equal(beforeOnLoadListeners.size, 0);
			return new WeakRef(xhr);
		})();

		await new Promise((resolve) => setTimeout(resolve, 0));
		gc();
		await new Promise((resolve) => setTimeout(resolve, 0));
		gc();

		// Keep liveTarget explicitly referenced across GC to prove WeakMap(target) released the record.
		assert.equal(liveTarget.isConnected, true);
		assert.equal(
			progress.hidden,
			true,
			`Source progress must hide on ${outcome}.`
		);
		assert.equal(
			state.window.ranBoosterUI.rememberedDisclosureStates,
			undefined,
			`rememberedDisclosureStates must clear on ${outcome}.`
		);
		assert.equal(
			xhrRef.deref(),
			undefined,
			`Live #wpbody-content target must not retain XHR on ${outcome}.`
		);
	}
});

test('loadend preserves disclosure and source state while a swapped request awaits htmx:afterSettle', async () => {
	const state = fixture();
	state.window.ranBoosterUI = {};
	const progress = { hidden: true };
	const target = { id: 'wpbody-content', isConnected: true };
	state.document.querySelector = (selector) =>
		selector === '[data-ran-booster-source-progress]' ? progress : null;
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const attrs = new Map([
		['data-ran-booster-enhanced-mutation', ''],
		['data-ran-booster-source-choice', 'release_asset'],
	]);
	const sourceLink = {
		isConnected: true,
		disabled: false,
		ownerDocument: state.document,
		classList: { add() {}, remove() {}, contains: () => false },
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Published releases' }],
		matches: (selector) => selector === 'a, button',
		closest: (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]'
				? sourceLink
				: null,
		hasAttribute: (name) => attrs.has(name),
		getAttribute: (name) => attrs.get(name) ?? null,
		setAttribute: (name, value) => attrs.set(name, String(value)),
		removeAttribute: (name) => attrs.delete(name),
		addEventListener() {},
		removeEventListener() {},
	};
	const loadendListeners = [];
	const xhr = {
		status: 200,
		addEventListener: (name, fn) => {
			if (name === 'loadend') {
				loadendListeners.push(fn);
			}
		},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: sourceLink, target, xhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: sourceLink, target, xhr },
	});
	const remembered = state.window.ranBoosterUI.rememberedDisclosureStates;
	assert.notEqual(remembered, undefined);

	state.listeners.get('htmx:afterSwap')({
		detail: { elt: sourceLink, xhr },
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: sourceLink, xhr },
	});
	loadendListeners.forEach((fn) => fn());
	await new Promise((resolve) => setTimeout(resolve, 0));

	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates,
		remembered,
		'loadend must not clear remembered disclosures before htmx:afterSettle runs.'
	);

	state.listeners.get('htmx:afterSettle')({
		detail: { elt: sourceLink, xhr },
	});
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates,
		undefined,
		'htmx:afterSettle must clear remembered disclosures.'
	);
});

test('a transport error on an older Check releases request preserves a newer Save disclosure snapshot', async () => {
	const state = fixture();
	state.window.ranBoosterUI = {};
	const disclosure = {
		id: 'ran-booster-advanced-source-settings',
		open: true,
		hasAttribute: () => false,
	};
	const checkErrorRegion = {
		id: 'ran-booster-release-check-error',
		hidden: true,
		textContent: '',
		attributes: new Map(),
		hasAttribute(name) {
			return this.attributes.has(name);
		},
		setAttribute(name, value) {
			this.attributes.set(name, String(value));
		},
		focus() {},
		scrollIntoView() {},
	};
	state.document.querySelectorAll = (selector) =>
		selector.includes('data-ran-booster-package-disclosure')
			? [disclosure]
			: [];
	state.document.getElementById = (id) =>
		id === 'ran-booster-release-check-error' ? checkErrorRegion : null;
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const makeForm = (id, errorTarget, isSave) => {
		const attrs = new Map([['data-ran-booster-enhanced-mutation', '']]);
		if (isSave) {
			attrs.set('data-ran-booster-package-settings-save', '');
		}
		const button = {
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: isSave ? 'Save' : 'Check releases' }],
			getAttribute: () => null,
			setAttribute() {},
			removeAttribute() {},
		};
		const elements = [button];
		elements.namedItem = (name) => {
			if (!isSave && name === 'action') {
				return { value: 'ran_booster_release_change_channel' };
			}
			if (name === 'ran_booster[action]') {
				return { value: isSave ? 'edit-plugin' : 'change-channel' };
			}
			if (name === 'ran_booster[file]') {
				return { value: 'demo/demo.php' };
			}
			return null;
		};
		const form = {
			id,
			isConnected: true,
			dataset: errorTarget ? { ranBoosterErrorTarget: errorTarget } : {},
			ownerDocument: state.document,
			elements,
			classList: { add() {}, remove() {}, contains: () => false },
			querySelector: (selector) =>
				selector === '[type="submit"]:not([disabled])' ? button : null,
			matches: (selector) =>
				isSave
					? selector === '[data-ran-booster-package-settings-save]'
					: false,
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? form
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener() {},
			removeEventListener() {},
		};
		form.form = form;
		return form;
	};

	const checkForm = makeForm(
		'ran-booster-check-releases-form',
		'#ran-booster-release-check-error',
		false
	);
	const saveForm = makeForm('ran-booster-package-edit-form', null, true);
	const pageTarget = { id: 'wpbody-content', isConnected: true };
	const editTarget = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const checkLoadend = [];
	const checkXhr = {
		status: 0,
		addEventListener: (name, fn) => {
			if (name === 'loadend') {
				checkLoadend.push(fn);
			}
		},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	const saveXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	// 1. Check releases starts targeting #wpbody-content with disclosure closed.
	disclosure.open = false;
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: checkForm, target: pageTarget, xhr: checkXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: checkForm, target: pageTarget, xhr: checkXhr },
	});

	// 2. User opens the disclosure and starts Save targeting #ran-booster-package-edit-region.
	disclosure.open = true;
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
	});
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates?.[
			'ran-booster-advanced-source-settings'
		],
		true
	);

	// 3. Older Check releases fails with a transport error; its error renders, while Save's snapshot survives.
	state.listeners.get('htmx:sendError')({
		detail: { elt: checkForm, xhr: checkXhr },
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: checkForm, xhr: checkXhr },
	});
	checkLoadend.forEach((fn) => fn());
	await new Promise((resolve) => setTimeout(resolve, 0));

	assert.equal(checkErrorRegion.hidden, false);
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates?.[
			'ran-booster-advanced-source-settings'
		],
		true,
		'Older Check releases transport error must not clear the newer Save disclosure snapshot.'
	);

	// 4. Newer Save swaps and restores the user's open disclosure choice.
	disclosure.open = false;
	state.listeners.get('htmx:afterSwap')({
		detail: { elt: saveForm, xhr: saveXhr },
	});
	assert.equal(
		disclosure.open,
		true,
		'Save swap must still restore the user disclosure choice captured before the older request failed.'
	);
	state.listeners.get('htmx:afterSettle')({
		detail: { elt: saveForm, xhr: saveXhr },
	});
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates,
		undefined
	);
});

test('a newer Save supersedes an older Check releases POST and its in-flight HX-Location GET', () => {
	const state = fixture();
	state.window.ranBoosterUI = {};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const makePackageForm = (id, isSave) => {
		const attrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-mutation', ''],
		]);
		if (isSave) {
			attrs.set('data-ran-booster-package-settings-save', '');
		}
		const button = {
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: isSave ? 'Save' : 'Check releases' }],
			getAttribute: () => null,
			setAttribute() {},
			removeAttribute() {},
		};
		const elements = [button];
		elements.namedItem = (name) => {
			if (!isSave && name === 'action') {
				return { value: 'ran_booster_release_refresh' };
			}
			if (name === 'ran_booster[action]') {
				return { value: isSave ? 'edit-plugin' : 'check-releases' };
			}
			if (name === 'ran_booster[file]') {
				return { value: 'demo/demo.php' };
			}
			return null;
		};
		const form = {
			id,
			isConnected: true,
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
			},
			ownerDocument: state.document,
			elements,
			classList: { add() {}, remove() {}, contains: () => false },
			querySelector: () => button,
			matches: (selector) =>
				isSave
					? selector === '[data-ran-booster-package-settings-save]'
					: false,
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? form
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener() {},
			removeEventListener() {},
		};
		form.form = form;
		return form;
	};

	const checkForm = makePackageForm('ran-booster-check-releases-form', false);
	const saveForm = makePackageForm('ran-booster-package-edit-form', true);
	const pageBeforeOnLoadListeners = new Set();
	const pageTarget = {
		id: 'wpbody-content',
		isConnected: true,
		addEventListener(name, fn) {
			if (name === 'htmx:beforeOnLoad') {
				pageBeforeOnLoadListeners.add(fn);
			}
		},
		removeEventListener(name, fn) {
			if (name === 'htmx:beforeOnLoad') {
				pageBeforeOnLoadListeners.delete(fn);
			}
		},
	};
	const editTarget = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const checkRedirectPath =
		'/wp-admin/admin.php?page=ran-booster&tab=plugins&action=edit&package=demo%2Fdemo.php&release_check=1';
	const checkPostXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: checkRedirectPath,
						target: '#wpbody-content',
					})
				: null,
	};
	const checkGetLoadend = [];
	const checkGetXhr = {
		status: 200,
		addEventListener(name, fn) {
			if (name === 'loadend') {
				checkGetLoadend.push(fn);
			}
		},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	const saveXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	// 1. Check releases POST returns HX-Location and starts its follow-up GET for #wpbody-content.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: checkForm, target: pageTarget, xhr: checkPostXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: checkForm, target: pageTarget, xhr: checkPostXhr },
	});
	let checkPostPrevented = false;
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: checkForm, xhr: checkPostXhr },
		preventDefault() {
			checkPostPrevented = true;
		},
	});
	assert.equal(checkPostPrevented, false);
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: pageTarget,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: checkGetXhr,
		},
	});
	assert.equal(pageBeforeOnLoadListeners.size, 1);
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: checkForm, xhr: checkPostXhr },
	});

	// 2. User edits the form and triggers Save and check (which submits #ran-booster-package-settings-save).
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
	});

	// 3. The late Check releases HX-Location GET finishes after Save started; both beforeOnLoad and beforeSwap block it.
	let eltBeforeOnLoadPrevented = false;
	pageBeforeOnLoadListeners.forEach((fn) =>
		fn({
			detail: { elt: pageTarget, xhr: checkGetXhr },
			preventDefault() {
				eltBeforeOnLoadPrevented = true;
			},
		})
	);
	assert.equal(
		eltBeforeOnLoadPrevented,
		true,
		'Direct elt beforeOnLoad listener must cancel a superseded Check HX-Location GET even if detached.'
	);

	let docBeforeOnLoadPrevented = false;
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: pageTarget, xhr: checkGetXhr },
		preventDefault() {
			docBeforeOnLoadPrevented = true;
		},
	});
	assert.equal(
		docBeforeOnLoadPrevented,
		true,
		'Document beforeOnLoad must cancel a superseded Check HX-Location GET.'
	);

	const swapDetail = {
		elt: pageTarget,
		xhr: checkGetXhr,
		shouldSwap: true,
	};
	state.listeners.get('htmx:beforeSwap')({ detail: swapDetail });
	assert.equal(
		swapDetail.shouldSwap,
		false,
		'Document beforeSwap must refuse swapping a superseded Check HX-Location GET.'
	);

	checkGetLoadend.forEach((fn) => fn());
	assert.equal(pageBeforeOnLoadListeners.size, 0);
});

test('a late Check releases transport error does not overwrite a newer Save failure on #ran-booster-package-mutation-error', async () => {
	const state = fixture();
	state.window.ranBoosterUI = {};
	const disclosure = {
		id: 'ran-booster-advanced-source-settings',
		open: true,
		hasAttribute: () => false,
	};
	const primary = {
		textContent: 'The package changed.',
		childElementCount: 0,
	};
	const sharedErrorAttrs = new Map([
		['data-ran-booster-admin-mutation-error', ''],
		['data-ran-booster-ui-notice', ''],
		['data-ran-booster-error-code', 'package_edit_failed'],
		['data-ran-booster-feedback-pointer', 'save-pointer'],
	]);
	const sharedErrorRegion = {
		id: 'ran-booster-package-mutation-error',
		hidden: false,
		textContent: 'The package changed.',
		hasAttribute: (name) => sharedErrorAttrs.has(name),
		getAttribute: (name) => sharedErrorAttrs.get(name) ?? null,
		setAttribute: (name, value) =>
			sharedErrorAttrs.set(name, String(value)),
		removeAttribute: (name) => sharedErrorAttrs.delete(name),
		querySelector: (selector) =>
			selector === '[data-ran-booster-ui-notice-primary]'
				? primary
				: null,
		querySelectorAll: () => [],
		focus() {},
		scrollIntoView() {},
	};
	let lockOwnerRemoved = false;
	state.document.querySelectorAll = (selector) =>
		selector.includes('data-ran-booster-package-disclosure')
			? [disclosure]
			: [];
	state.document.getElementById = (id) => {
		if (id === 'ran-booster-package-mutation-error') {
			return sharedErrorRegion;
		}
		if (id === 'ran-booster-updater-lock-owner') {
			return {
				remove() {
					lockOwnerRemoved = true;
				},
			};
		}
		return null;
	};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const makeSharedErrorForm = (id, isSave) => {
		const attrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-mutation', ''],
		]);
		if (isSave) {
			attrs.set('data-ran-booster-package-settings-save', '');
		}
		const button = {
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: isSave ? 'Save' : 'Check releases' }],
			getAttribute: () => null,
			setAttribute() {},
			removeAttribute() {},
		};
		const elements = [button];
		elements.namedItem = (name) => {
			if (!isSave && name === 'action') {
				return { value: 'ran_booster_release_refresh' };
			}
			if (name === 'ran_booster[action]') {
				return { value: isSave ? 'edit-plugin' : 'check-releases' };
			}
			if (name === 'ran_booster[file]') {
				return { value: 'demo/demo.php' };
			}
			return null;
		};
		const form = {
			id,
			isConnected: true,
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
			},
			ownerDocument: state.document,
			elements,
			classList: { add() {}, remove() {}, contains: () => false },
			querySelector: () => button,
			matches: (selector) =>
				isSave
					? selector === '[data-ran-booster-package-settings-save]'
					: false,
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? form
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener() {},
			removeEventListener() {},
		};
		form.form = form;
		return form;
	};

	const checkForm = makeSharedErrorForm(
		'ran-booster-check-releases-form',
		false
	);
	const saveForm = makeSharedErrorForm('ran-booster-package-edit-form', true);
	const pageTarget = { id: 'wpbody-content', isConnected: true };
	const editTarget = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const checkXhr = {
		status: 0,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	const saveXhr = {
		status: 409,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	// 1. Check releases starts targeting #wpbody-content with #ran-booster-package-mutation-error.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: checkForm, target: pageTarget, xhr: checkXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: checkForm, target: pageTarget, xhr: checkXhr },
	});

	// 2. Save starts targeting #ran-booster-package-edit-region with the same shared error target.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
	});

	// 3. Late Check releases transport error arrives; Save's error notice and pointer must stay intact.
	state.listeners.get('htmx:sendError')({
		detail: { elt: checkForm, xhr: checkXhr },
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: checkForm, xhr: checkXhr },
	});
	await new Promise((resolve) => setTimeout(resolve, 0));

	assert.equal(primary.textContent, 'The package changed.');
	assert.equal(
		sharedErrorRegion.getAttribute('data-ran-booster-error-code'),
		'package_edit_failed'
	);
	assert.equal(
		sharedErrorRegion.getAttribute('data-ran-booster-feedback-pointer'),
		'save-pointer'
	);
	assert.equal(lockOwnerRemoved, false);
	assert.equal(
		state.window.ranBoosterUI.rememberedDisclosureStates?.[
			'ran-booster-advanced-source-settings'
		],
		true
	);
});

test('two Check releases redirects to the same URL keep their Save epoch across HTMX queueing', () => {
	const state = fixture();
	state.window.ranBoosterUI = {};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const makePackageForm = (id, isSave) => {
		const attrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-mutation', ''],
		]);
		if (isSave) {
			attrs.set('data-ran-booster-package-settings-save', '');
		}
		const button = {
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: isSave ? 'Save' : 'Check releases' }],
			getAttribute: () => null,
			setAttribute() {},
			removeAttribute() {},
		};
		const elements = [button];
		elements.namedItem = (name) => {
			if (!isSave && name === 'action') {
				return { value: 'ran_booster_release_refresh' };
			}
			if (name === 'ran_booster[action]') {
				return { value: isSave ? 'edit-plugin' : 'check-releases' };
			}
			if (name === 'ran_booster[file]') {
				return { value: 'demo/demo.php' };
			}
			return null;
		};
		const form = {
			id,
			isConnected: true,
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
			},
			ownerDocument: state.document,
			elements,
			classList: { add() {}, remove() {}, contains: () => false },
			querySelector: () => button,
			matches: (selector) =>
				isSave
					? selector === '[data-ran-booster-package-settings-save]'
					: false,
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? form
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener() {},
			removeEventListener() {},
		};
		form.form = form;
		return form;
	};

	const checkForm = makePackageForm('ran-booster-check-releases-form', false);
	const saveForm = makePackageForm('ran-booster-package-edit-form', true);
	const pageTarget = {
		id: 'wpbody-content',
		isConnected: true,
		addEventListener() {},
		removeEventListener() {},
	};
	const editTarget = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const checkRedirectPath =
		'/wp-admin/admin.php?page=ran-booster&tab=plugins&action=edit&package=demo%2Fdemo.php&release_check=1';
	const makeCheckPostXhr = () => ({
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: checkRedirectPath,
						target: '#wpbody-content',
					})
				: null,
	});
	const checkPost1 = makeCheckPostXhr();
	const checkPost2 = makeCheckPostXhr();
	const checkGet1 = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	const checkGet2 = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	const saveXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	// 1. First Check POST returns HX-Location and immediately issues GET #1.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: checkForm, target: pageTarget, xhr: checkPost1 },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: checkForm, target: pageTarget, xhr: checkPost1 },
	});
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: checkForm, xhr: checkPost1 },
		preventDefault() {},
	});
	let get1Prevented = false;
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: {
			elt: pageTarget,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: checkGet1,
		},
		preventDefault() {
			get1Prevented = true;
		},
	});
	assert.equal(get1Prevented, false);
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: pageTarget,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: checkGet1,
		},
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: checkForm, xhr: checkPost1 },
	});

	// 2. While GET #1 is still pending, second Check POST returns HX-Location to the same URL;
	// HTMX queues GET #2 so checkPost2's afterRequest finishes BEFORE GET #2 reaches beforeRequest/beforeSend.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: checkForm, target: pageTarget, xhr: checkPost2 },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: checkForm, target: pageTarget, xhr: checkPost2 },
	});
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: checkForm, xhr: checkPost2 },
		preventDefault() {},
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: checkForm, xhr: checkPost2 },
	});

	// 3. User edits the form and clicks Save and check.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
	});

	// 4. GET #1 finishes -> blocked. HTMX dequeues GET #2 -> cancelled on beforeRequest and blocked on beforeSwap.
	const get1Swap = { elt: pageTarget, xhr: checkGet1, shouldSwap: true };
	state.listeners.get('htmx:beforeSwap')({ detail: get1Swap });
	assert.equal(get1Swap.shouldSwap, false);

	let get2Prevented = false;
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: {
			elt: pageTarget,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: checkGet2,
		},
		preventDefault() {
			get2Prevented = true;
		},
	});
	assert.equal(
		get2Prevented,
		true,
		'Queued Check GET #2 must retain its pre-Save epoch and cancel on beforeRequest.'
	);
	const get2Swap = { elt: pageTarget, xhr: checkGet2, shouldSwap: true };
	state.listeners.get('htmx:beforeSwap')({ detail: get2Swap });
	assert.equal(
		get2Swap.shouldSwap,
		false,
		'Queued Check GET #2 must also refuse swapping on beforeSwap.'
	);
});

test('removing a settling edit region before htmx:afterSettle releases the completed Save XHR', async () => {
	v8.setFlagsFromString('--expose_gc');
	const gc = vm.runInNewContext('gc');

	for (const removalMode of ['beforeCleanupElement', 'detached-settle']) {
		const state = fixture();
		state.window.ranBoosterUI = {};
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();

		const xhrRef = (() => {
			const attrs = new Map([
				['data-ran-booster-enhanced-mutation', ''],
				['data-ran-booster-package-mutation', ''],
				['data-ran-booster-package-settings-save', ''],
			]);
			const button = {
				disabled: false,
				classList: { add() {}, remove() {}, contains: () => false },
				style: { minInlineSize: '' },
				childNodes: [{ nodeValue: 'Save' }],
				getAttribute: () => null,
				setAttribute() {},
				removeAttribute() {},
			};
			const elements = [button];
			elements.namedItem = (name) => {
				if (name === 'ran_booster[action]') {
					return { value: 'edit-plugin' };
				}
				if (name === 'ran_booster[file]') {
					return { value: 'demo/demo.php' };
				}
				return null;
			};
			const saveForm = {
				id: 'ran-booster-package-edit-form',
				isConnected: true,
				dataset: {},
				ownerDocument: state.document,
				elements,
				classList: { add() {}, remove() {}, contains: () => false },
				querySelector: () => button,
				matches: (selector) =>
					selector === '[data-ran-booster-package-settings-save]',
				closest: (selector) =>
					selector === '[data-ran-booster-enhanced-mutation]'
						? saveForm
						: null,
				hasAttribute: (name) => attrs.has(name),
				getAttribute: (name) => attrs.get(name) ?? null,
				setAttribute: (name, value) => attrs.set(name, String(value)),
				removeAttribute: (name) => attrs.delete(name),
				addEventListener() {},
				removeEventListener() {},
			};
			saveForm.form = saveForm;

			const oldEditRegion = {
				id: 'ran-booster-package-edit-region',
				isConnected: true,
			};
			const settleListeners = new Set();
			const newEditRegion = {
				id: 'ran-booster-package-edit-region',
				isConnected: true,
				addEventListener(name, fn) {
					if (name === 'htmx:afterSettle') {
						settleListeners.add(fn);
					}
				},
				removeEventListener(name, fn) {
					if (name === 'htmx:afterSettle') {
						settleListeners.delete(fn);
					}
				},
			};
			const enclosingPage = {
				id: 'wpbody-content',
				contains: (node) => node === newEditRegion,
			};
			const loadendListeners = [];
			const saveXhr = {
				id: `save-detached-${removalMode}`,
				status: 200,
				addEventListener(name, fn) {
					if (name === 'loadend') {
						loadendListeners.push(fn);
					}
				},
				removeEventListener() {},
				getResponseHeader: () => null,
			};

			state.listeners.get('htmx:beforeRequest')({
				defaultPrevented: false,
				detail: { elt: saveForm, target: oldEditRegion, xhr: saveXhr },
				preventDefault() {},
			});
			state.listeners.get('htmx:beforeSend')({
				detail: { elt: saveForm, target: oldEditRegion, xhr: saveXhr },
			});
			state.listeners.get('htmx:afterSwap')({
				target: newEditRegion,
				detail: { elt: saveForm, xhr: saveXhr },
			});
			state.listeners.get('htmx:afterRequest')({
				detail: { elt: saveForm, xhr: saveXhr },
			});
			loadendListeners.forEach((fn) => fn());

			assert.equal(settleListeners.size, 1);

			if (removalMode === 'beforeCleanupElement') {
				newEditRegion.isConnected = false;
				state.listeners.get('htmx:beforeCleanupElement')({
					target: enclosingPage,
				});
				assert.equal(settleListeners.size, 0);
			} else {
				// Detached element receives htmx:afterSettle directly without bubbling to document.
				newEditRegion.isConnected = false;
				Array.from(settleListeners).forEach((fn) => {
					settleListeners.delete(fn);
					fn({
						target: newEditRegion,
						detail: { elt: saveForm, xhr: saveXhr },
					});
				});
			}

			return new WeakRef(saveXhr);
		})();

		await new Promise((resolve) => setTimeout(resolve, 0));
		gc();
		await new Promise((resolve) => setTimeout(resolve, 0));
		gc();

		assert.equal(
			state.window.ranBoosterUI.rememberedDisclosureStates,
			undefined,
			`rememberedDisclosureStates must clear on ${removalMode}.`
		);
		assert.equal(
			xhrRef.deref(),
			undefined,
			`Completed Save XHR must be collectible when settling region is removed via ${removalMode}.`
		);
	}
});

test('three pre-Save Check clicks do not cancel a fresh post-Save Check GET and cancelled queued GETs release their XHR', async () => {
	v8.setFlagsFromString('--expose_gc');
	const gc = vm.runInNewContext('gc');

	const state = fixture();
	state.window.ranBoosterUI = {};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const makePackageForm = (id, isSave) => {
		const attrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-mutation', ''],
		]);
		if (isSave) {
			attrs.set('data-ran-booster-package-settings-save', '');
		}
		const button = {
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [{ nodeValue: isSave ? 'Save' : 'Check releases' }],
			getAttribute: () => null,
			setAttribute() {},
			removeAttribute() {},
		};
		const elements = [button];
		elements.namedItem = (name) => {
			if (!isSave && name === 'action') {
				return { value: 'ran_booster_release_refresh' };
			}
			if (name === 'ran_booster[action]') {
				return { value: isSave ? 'edit-plugin' : 'check-releases' };
			}
			if (name === 'ran_booster[file]') {
				return { value: 'demo/demo.php' };
			}
			return null;
		};
		const form = {
			id,
			isConnected: true,
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
			},
			ownerDocument: state.document,
			elements,
			classList: { add() {}, remove() {}, contains: () => false },
			querySelector: () => button,
			matches: (selector) =>
				isSave
					? selector === '[data-ran-booster-package-settings-save]'
					: false,
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? form
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener() {},
			removeEventListener() {},
		};
		form.form = form;
		return form;
	};

	const checkForm = makePackageForm('ran-booster-check-releases-form', false);
	const saveForm = makePackageForm('ran-booster-package-edit-form', true);
	const bodyBeforeOnLoadListeners = new Set();
	const bodyElt = {
		id: 'wpbody-content',
		isConnected: true,
		addEventListener(name, fn) {
			if (name === 'htmx:beforeOnLoad') {
				bodyBeforeOnLoadListeners.add(fn);
			}
		},
		removeEventListener(name, fn) {
			if (name === 'htmx:beforeOnLoad') {
				bodyBeforeOnLoadListeners.delete(fn);
			}
		},
	};
	const editTarget = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const checkRedirectPath =
		'/wp-admin/admin.php?page=ran-booster&tab=plugins&action=edit&package=demo%2Fdemo.php&release_check=1';
	const makeCheckPostXhr = () => ({
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: checkRedirectPath,
						target: '#wpbody-content',
					})
				: null,
	});
	const runCheckPost = () => {
		const postXhr = makeCheckPostXhr();
		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: checkForm, target: bodyElt, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: checkForm, target: bodyElt, xhr: postXhr },
		});
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: checkForm, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: checkForm, xhr: postXhr },
		});
	};

	// 1. Check click #1 starts GET #1 (sent and still pending).
	const get1Loadend = [];
	const get1 = {
		status: 200,
		addEventListener(name, fn) {
			if (name === 'loadend') {
				get1Loadend.push(fn);
			}
		},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	runCheckPost();
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: {
			elt: bodyElt,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: get1,
		},
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: bodyElt,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: get1,
		},
	});
	assert.equal(bodyBeforeOnLoadListeners.size, 1);

	// 2. Check click #2 and click #3 while GET #1 is still pending (HTMX replaces queued #2 with #3).
	runCheckPost();
	runCheckPost();

	// 3. Edit and click Save and check (advances packageSaveEpoch).
	const saveXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
	});

	// 4. GET #1 completes (blocked and cleaned up), then HTMX dequeues ONLY GET #3, which cancels at beforeRequest without attaching a listener.
	const get1Swap = { elt: bodyElt, xhr: get1, shouldSwap: true };
	state.listeners.get('htmx:beforeSwap')({ detail: get1Swap });
	assert.equal(get1Swap.shouldSwap, false);
	get1Loadend.forEach((fn) => fn());
	assert.equal(bodyBeforeOnLoadListeners.size, 0);

	const cancelledGet3Ref = (() => {
		const get3 = {
			id: 'queued-get-3',
			status: 0,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: () => null,
		};
		let get3Prevented = false;
		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: {
				elt: bodyElt,
				pathInfo: { requestPath: checkRedirectPath },
				xhr: get3,
			},
			preventDefault() {
				get3Prevented = true;
			},
		});
		assert.equal(
			get3Prevented,
			true,
			'Queued pre-Save GET #3 must be cancelled at beforeRequest.'
		);
		assert.equal(
			bodyBeforeOnLoadListeners.size,
			0,
			'Cancelled queued GET #3 must not attach a beforeOnLoad listener to the live body element.'
		);
		return new WeakRef(get3);
	})();

	await new Promise((resolve) => setTimeout(resolve, 0));
	gc();
	await new Promise((resolve) => setTimeout(resolve, 0));
	gc();
	assert.equal(
		bodyElt.isConnected,
		true,
		'Keep bodyElt strongly referenced across GC.'
	);
	assert.equal(
		cancelledGet3Ref.deref(),
		undefined,
		'Cancelled queued GET XHR must be collectible without firing loadend.'
	);

	// 5. Fresh Check click #4 AFTER Save must proceed and swap normally!
	runCheckPost();
	const get4Loadend = [];
	const get4 = {
		status: 200,
		addEventListener(name, fn) {
			if (name === 'loadend') {
				get4Loadend.push(fn);
			}
		},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	let get4Prevented = false;
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: {
			elt: bodyElt,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: get4,
		},
		preventDefault() {
			get4Prevented = true;
		},
	});
	assert.equal(
		get4Prevented,
		false,
		'Fresh post-Save Check GET #4 must NOT be cancelled by an overwritten pre-Save redirect.'
	);
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: bodyElt,
			pathInfo: { requestPath: checkRedirectPath },
			xhr: get4,
		},
	});
	const get4Swap = { elt: bodyElt, xhr: get4, shouldSwap: true };
	state.listeners.get('htmx:beforeSwap')({ detail: get4Swap });
	assert.equal(
		get4Swap.shouldSwap,
		true,
		'Fresh post-Save Check GET #4 must swap normally.'
	);
	get4Loadend.forEach((fn) => fn());
	assert.equal(bodyBeforeOnLoadListeners.size, 0);
});

test('an overlapping settings Save does not cancel a release-track change response or its HX-Location GET', () => {
	const state = fixture();
	state.window.ranBoosterUI = {};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const makeForm = (id, actionName, isSave) => {
		const attrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-mutation', ''],
		]);
		if (isSave) {
			attrs.set('data-ran-booster-package-settings-save', '');
		}
		const button = {
			disabled: false,
			classList: { add() {}, remove() {}, contains: () => false },
			style: { minInlineSize: '' },
			childNodes: [
				{ nodeValue: isSave ? 'Save' : 'Switch to Preview releases' },
			],
			getAttribute: () => null,
			setAttribute() {},
			removeAttribute() {},
		};
		const elements = [button];
		elements.namedItem = (name) => {
			if (!isSave && name === 'action') {
				return { value: actionName };
			}
			if (isSave && name === 'ran_booster[action]') {
				return { value: 'edit-plugin' };
			}
			if (isSave && name === 'ran_booster[file]') {
				return { value: 'demo/demo.php' };
			}
			return null;
		};
		const form = {
			id,
			isConnected: true,
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
			},
			ownerDocument: state.document,
			elements,
			classList: { add() {}, remove() {}, contains: () => false },
			querySelector: (selector) =>
				selector === '[type="submit"]:not([disabled])' ? button : null,
			matches: (selector) =>
				isSave
					? selector === '[data-ran-booster-package-settings-save]'
					: false,
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? form
					: null,
			hasAttribute: (name) => attrs.has(name),
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener() {},
			removeEventListener() {},
		};
		form.form = form;
		return form;
	};

	const trackForm = makeForm(
		'ran-booster-release-channel-form',
		'ran_booster_release_change_channel',
		false
	);
	const saveForm = makeForm('ran-booster-package-edit-form', null, true);
	const pageTarget = { id: 'wpbody-content', isConnected: true };
	const editTarget = {
		id: 'ran-booster-package-edit-region',
		isConnected: true,
	};
	const trackRedirectPath =
		'/wp-admin/admin.php?page=ran-booster&tab=plugins&action=edit&package=demo%2Fdemo.php&release_channel=prerelease';
	const trackPostXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: trackRedirectPath,
						target: '#wpbody-content',
					})
				: null,
	};
	const trackGetXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};
	const saveXhr = {
		status: 422,
		responseText: '<div id="ran-booster-package-edit-region"></div>',
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	// 1. User clicks Switch to Preview releases.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: trackForm, target: pageTarget, xhr: trackPostXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: trackForm, target: pageTarget, xhr: trackPostXhr },
	});

	// 2. While the track-change POST is held, an overlapping Save runs and returns HTTP 422.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: saveForm, target: editTarget, xhr: saveXhr },
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: saveForm, xhr: saveXhr },
	});

	// 3. The held track-change POST succeeds with HX-Location; Booster must NOT cancel it or its follow-up GET.
	let trackPostPrevented = false;
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: trackForm, xhr: trackPostXhr },
		preventDefault() {
			trackPostPrevented = true;
		},
	});
	assert.equal(
		trackPostPrevented,
		false,
		'An overlapping Save must not cancel a release-track change POST response.'
	);

	let trackGetPrevented = false;
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: {
			elt: pageTarget,
			pathInfo: { requestPath: trackRedirectPath },
			xhr: trackGetXhr,
		},
		preventDefault() {
			trackGetPrevented = true;
		},
	});
	assert.equal(
		trackGetPrevented,
		false,
		'The release-track change HX-Location GET must not be cancelled.'
	);
	const trackGetSwap = {
		elt: pageTarget,
		xhr: trackGetXhr,
		shouldSwap: true,
	};
	state.listeners.get('htmx:beforeSwap')({ detail: trackGetSwap });
	assert.equal(
		trackGetSwap.shouldSwap,
		true,
		'The release-track change HX-Location GET must swap normally to display Preview.'
	);
});

test('holdSaveThroughRedirect dispatches package-settings-saved on 2xx HX-Location so recovery navigation clears the leave guard', () => {
	const state = fixture();
	const dispatched = [];
	state.window.CustomEvent = class CustomEvent {
		constructor(type, init = {}) {
			this.type = type;
			this.detail = init.detail;
		}
	};
	state.document.dispatchEvent = (event) => {
		dispatched.push(event);
		return true;
	};
	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const attrs = new Map([
		['data-ran-booster-enhanced-mutation', ''],
		['data-ran-booster-package-settings-save', ''],
	]);
	const saveButton = {
		id: 'ran-booster-package-settings-save',
		hasAttribute: (name) => attrs.has(name),
		getAttribute: (name) => attrs.get(name) ?? null,
		closest: (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]'
				? saveButton
				: null,
	};
	const failedXhr = {
		status: 422,
		getResponseHeader: () => null,
	};
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: saveButton, xhr: failedXhr },
	});
	assert.equal(
		dispatched.some(
			(event) => event.type === 'ran-booster:package-settings-saved'
		),
		false
	);

	const savedXhr = {
		status: 200,
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: '/wp-admin/admin.php?page=ran-booster&saved=1',
						target: '#wpbody-content',
					})
				: null,
	};
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: saveButton, xhr: savedXhr },
	});
	const savedEvent = dispatched.find(
		(event) => event.type === 'ran-booster:package-settings-saved'
	);
	assert.ok(savedEvent);
	assert.equal(savedEvent.detail.target, saveButton);
	assert.equal(savedEvent.detail.xhr, savedXhr);
});

test('scoped package settings save disables form inputs while saving, delivers snackbar on 200 follow-up, and recovers on 503 follow-up', () => {
	for (const followUpStatus of [200, 503]) {
		const state = fixture();
		const assigned = [];
		const shown = [];
		const dispatched = [];
		state.window.CustomEvent = class CustomEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
			}
		};
		state.window.location = {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=demo%2Fdemo.php',
			assign: (url) => assigned.push(url),
		};
		state.window.ranBoosterFeedback = {
			show: (message) => {
				shown.push(message);
				return true;
			},
		};
		state.document.dispatchEvent = (event) => {
			dispatched.push(event);
			return true;
		};

		const branchInput = {
			name: 'ran_booster[branch]',
			type: 'text',
			value: 'submitted',
			disabled: false,
			attributes: new Map(),
			getAttribute(name) {
				return this.attributes.get(name) ?? null;
			},
			setAttribute(name, value) {
				this.attributes.set(name, String(value));
			},
			removeAttribute(name) {
				this.attributes.delete(name);
			},
		};
		const actionInput = {
			name: 'ran_booster[action]',
			type: 'hidden',
			value: 'edit-plugin',
			disabled: false,
		};
		const fileInput = {
			name: 'ran_booster[file]',
			type: 'hidden',
			value: 'demo/demo.php',
			disabled: false,
		};
		const editFormElements = [actionInput, fileInput, branchInput];
		editFormElements.namedItem = (name) =>
			editFormElements.find((item) => item.name === name) || null;
		const editForm = {
			id: 'ran-booster-package-edit-form',
			elements: editFormElements,
			hasAttribute: () => false,
		};

		const saveAttrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-settings-save', ''],
			['data-ran-booster-package-mutation', ''],
			['data-ran-booster-busy-label', 'Saving…'],
		]);
		const saveClasses = new Set();
		const saveButton = {
			id: 'ran-booster-package-settings-save',
			form: editForm,
			disabled: false,
			isConnected: true,
			textContent: 'Save plugin settings',
			style: { minInlineSize: '' },
			childNodes: [],
			getBoundingClientRect: () => ({ width: 120 }),
			replaceChildren(...nodes) {
				this.textContent = nodes.join('');
			},
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
				ranBoosterBusyLabel: 'Saving…',
			},
			classList: {
				add: (name) => saveClasses.add(name),
				remove: (name) => saveClasses.delete(name),
			},
			hasAttribute: (name) => saveAttrs.has(name),
			getAttribute: (name) => saveAttrs.get(name) ?? null,
			setAttribute: (name, value) => saveAttrs.set(name, String(value)),
			removeAttribute: (name) => saveAttrs.delete(name),
			matches: (selector) =>
				selector.includes('button') ||
				selector.includes('data-ran-booster-enhanced-mutation') ||
				selector.includes('data-ran-booster-package-settings-save'),
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? saveButton
					: null,
			addEventListener() {},
			removeEventListener() {},
			ownerDocument: state.document,
		};

		const oldRegion = {
			id: 'ran-booster-package-edit-region',
			isConnected: true,
		};
		let noticeRemoved = false;
		const savedNotice = {
			isConnected: true,
			textContent: 'Plugin settings saved.',
			dataset: {
				ranBoosterSavedPackage: 'demo/demo.php',
				ranBoosterSavedType: 'plugin',
			},
			remove: () => {
				noticeRemoved = true;
			},
		};
		const newRegion = {
			id: 'ran-booster-package-edit-region',
			isConnected: true,
			querySelector: (selector) => {
				if (selector === '[data-ran-booster-package-saved]') {
					return savedNotice;
				}
				if (selector === '#ran-booster-package-edit-form') {
					return editForm;
				}
				return null;
			},
		};
		let activeRegion = oldRegion;
		state.document.getElementById = (id) => {
			if (id === 'ran-booster-package-edit-region') {
				return activeRegion;
			}
			if (id === 'ran-booster-package-mutation-error') {
				return state.error;
			}
			return null;
		};
		state.window.DOMParser = class {
			parseFromString() {
				return {
					getElementById: (id) =>
						id === 'ran-booster-package-edit-region'
							? newRegion
							: null,
					querySelectorAll: () => [],
				};
			}
		};

		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();

		const redirectPath =
			'/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=demo%2Fdemo.php&saved=1';
		const postXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: (header) =>
				header === 'HX-Location'
					? JSON.stringify({
							path: redirectPath,
							target: '#ran-booster-package-edit-region',
							select: '#ran-booster-package-edit-region',
							swap: 'outerHTML show:none',
							push: 'false',
						})
					: null,
		};
		const followUpXhr = {
			status: followUpStatus,
			responseText: '<div id="ran-booster-package-edit-region"></div>',
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: () => null,
		};

		// 1. Save POST starts and locks both the save button and the edit form's inputs.
		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: saveButton, target: oldRegion, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: saveButton, target: oldRegion, xhr: postXhr },
		});
		assert.equal(branchInput.disabled, true);
		assert.equal(saveButton.disabled, true);
		assert.equal(saveButton.getAttribute('aria-busy'), 'true');

		// 2. Scoped Save POST responds 200 + HX-Location; form stays locked during follow-up GET.
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: saveButton, xhr: postXhr },
		});
		assert.equal(
			dispatched.some(
				(event) => event.type === 'ran-booster:package-settings-saved'
			),
			true
		);
		state.listeners.get('htmx:beforeSend')({
			detail: {
				elt: state.document.body,
				target: oldRegion,
				pathInfo: { requestPath: redirectPath },
				xhr: followUpXhr,
			},
		});
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: saveButton, xhr: postXhr },
		});
		assert.equal(branchInput.disabled, true);
		assert.equal(saveButton.getAttribute('aria-busy'), 'true');

		// 3. Follow-up GET finishes.
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: state.document.body, xhr: followUpXhr },
		});
		const swapDetail = {
			elt: state.document.body,
			target: oldRegion,
			xhr: followUpXhr,
			shouldSwap: followUpStatus === 200,
		};
		state.listeners.get('htmx:beforeSwap')({ detail: swapDetail });

		if (followUpStatus === 200) {
			assert.equal(swapDetail.shouldSwap, true);
			activeRegion = newRegion;
			oldRegion.isConnected = false;
			state.listeners.get('htmx:afterSwap')({
				target: newRegion,
				detail: {
					elt: state.document.body,
					target: newRegion,
					xhr: followUpXhr,
				},
			});
			state.listeners.get('htmx:afterSettle')({
				target: newRegion,
				detail: {
					elt: state.document.body,
					target: newRegion,
					xhr: followUpXhr,
				},
			});
			assert.deepEqual(shown, ['Plugin settings saved.']);
			assert.equal(noticeRemoved, true);
			assert.deepEqual(assigned, []);
		} else {
			assert.equal(swapDetail.shouldSwap, false);
			assert.equal(state.error.hidden, true);
			state.listeners.get('htmx:afterRequest')({
				detail: { elt: state.document.body, xhr: followUpXhr },
			});
			state.listeners.get('htmx:responseError')({
				detail: { elt: state.document.body, xhr: followUpXhr },
			});
			assert.equal(branchInput.disabled, false);
			assert.equal(saveButton.disabled, false);
			assert.equal(saveButton.getAttribute('aria-busy'), null);
			assert.deepEqual(assigned, [redirectPath]);
		}
	}
});

test('a queued Save HX-Location follow-up GET keeps inputs locked and delivers snackbar when dequeued, and recovers on eviction or any dequeue veto', async () => {
	for (const scenario of [
		'dequeued',
		'evicted',
		'competing-extension-cancelled',
		'dequeued-extension-confirm-cancelled',
		'dequeued-capture-before-request-cancelled',
		'dequeued-config-request-cancelled',
		'immediate-vetoed',
		'dequeued-before-onload-vetoed',
		'dequeued-before-swap-vetoed',
		'dequeued-before-swap-superseded',
		'superseded-valid-200',
		'superseded-missing-region-200',
		'superseded-503',
	]) {
		const state = fixture();
		const assigned = [];
		const shown = [];
		state.window.CustomEvent = class CustomEvent {
			constructor(type, init = {}) {
				this.type = type;
				this.detail = init.detail;
			}
		};
		state.window.location = {
			href: 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=demo%2Fdemo.php',
			assign: (url) => assigned.push(url),
		};
		state.window.ranBoosterFeedback = {
			show: (message) => {
				shown.push(message);
				return true;
			},
		};
		state.document.dispatchEvent = () => true;

		const policySelect = {
			name: 'ran_booster[deployment_policy]',
			type: 'select-one',
			value: 'disabled',
			disabled: false,
			attributes: new Map(),
			hasAttribute(name) {
				return this.attributes.has(name);
			},
			getAttribute(name) {
				return this.attributes.get(name) ?? null;
			},
			setAttribute(name, value) {
				this.attributes.set(name, String(value));
			},
			removeAttribute(name) {
				this.attributes.delete(name);
			},
		};
		const editFormElements = [
			{
				name: 'ran_booster[action]',
				type: 'hidden',
				value: 'edit-plugin',
				disabled: false,
			},
			{
				name: 'ran_booster[file]',
				type: 'hidden',
				value: 'demo/demo.php',
				disabled: false,
			},
			policySelect,
		];
		editFormElements.namedItem = (name) =>
			editFormElements.find((item) => item.name === name) || null;
		const editForm = {
			id: 'ran-booster-package-edit-form',
			elements: editFormElements,
			hasAttribute: () => false,
		};

		const saveAttrs = new Map([
			['data-ran-booster-enhanced-mutation', ''],
			['data-ran-booster-package-settings-save', ''],
			['data-ran-booster-package-mutation', ''],
			['data-ran-booster-busy-label', 'Saving…'],
		]);
		const saveButton = {
			id: 'ran-booster-package-settings-save',
			form: editForm,
			disabled: false,
			isConnected: true,
			textContent: 'Save plugin settings',
			style: { minInlineSize: '' },
			childNodes: [],
			getBoundingClientRect: () => ({ width: 120 }),
			replaceChildren(...nodes) {
				this.textContent = nodes.join('');
			},
			dataset: {
				ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
				ranBoosterBusyLabel: 'Saving…',
			},
			classList: { add() {}, remove() {} },
			hasAttribute: (name) => saveAttrs.has(name),
			getAttribute: (name) => saveAttrs.get(name) ?? null,
			setAttribute: (name, value) => saveAttrs.set(name, String(value)),
			removeAttribute: (name) => saveAttrs.delete(name),
			matches: (selector) =>
				selector.includes('button') ||
				selector.includes('data-ran-booster-enhanced-mutation') ||
				selector.includes('data-ran-booster-package-settings-save'),
			closest: (selector) =>
				selector === '[data-ran-booster-enhanced-mutation]'
					? saveButton
					: null,
			addEventListener() {},
			removeEventListener() {},
			ownerDocument: state.document,
		};

		const oldRegion = {
			id: 'ran-booster-package-edit-region',
			isConnected: true,
		};
		let noticeRemoved = false;
		const savedNotice = {
			isConnected: true,
			textContent: 'Plugin settings saved.',
			dataset: {
				ranBoosterSavedPackage: 'demo/demo.php',
				ranBoosterSavedType: 'plugin',
			},
			remove: () => {
				noticeRemoved = true;
			},
		};
		const newRegion = {
			id: 'ran-booster-package-edit-region',
			isConnected: true,
			querySelector(selector) {
				if (selector === '[data-ran-booster-package-saved]') {
					return savedNotice;
				}
				if (selector === '#ran-booster-package-edit-form') {
					return editForm;
				}
				return null;
			},
		};
		let activeRegion = oldRegion;
		state.document.getElementById = (id) => {
			if (id === 'ran-booster-package-edit-region') {
				return activeRegion;
			}
			if (id === 'ran-booster-package-mutation-error') {
				return state.error;
			}
			return null;
		};
		state.window.DOMParser = class {
			parseFromString() {
				return {
					getElementById: (id) =>
						id === 'ran-booster-package-edit-region'
							? newRegion
							: null,
					querySelectorAll: () => [],
				};
			}
		};

		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();

		const redirectPath =
			'/wp-admin/admin.php?page=ran-booster-plugins&action=edit&package=demo%2Fdemo.php&saved=1';
		const postXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: (header) =>
				header === 'HX-Location'
					? JSON.stringify({
							path: redirectPath,
							target: '#ran-booster-package-edit-region',
							select: '#ran-booster-package-edit-region',
							swap: 'outerHTML show:none',
							push: 'false',
						})
					: null,
		};
		const followUpXhr = {
			status: 200,
			responseText: '<div id="ran-booster-package-edit-region"></div>',
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: () => null,
		};

		const blockingXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
		};
		if (scenario !== 'immediate-vetoed') {
			// An earlier Check releases follow-up GET is currently active on document.body.
			state.listeners.get('htmx:beforeSend')({
				detail: {
					elt: state.document.body,
					target: oldRegion,
					pathInfo: {
						requestPath:
							'/wp-admin/admin.php?page=ran-booster-plugins&check=1',
					},
					xhr: blockingXhr,
				},
			});
		}

		// 1. Save POST starts and locks policySelect.
		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: saveButton, target: oldRegion, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: saveButton, target: oldRegion, xhr: postXhr },
		});
		assert.equal(policySelect.disabled, true);

		// 2. Save POST returns 200 + HX-Location.
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: saveButton, xhr: postXhr },
		});
		const confirmEvent = {
			defaultPrevented: false,
			detail: {
				elt: state.document.body,
				verb: 'get',
				path: redirectPath,
			},
		};
		state.listeners.get('htmx:confirm')(confirmEvent);
		if (scenario === 'immediate-vetoed') {
			// No blocking document.body XHR: HTMX starts configRequest immediately, then a capture-phase beforeRequest vetoes it.
			state.listeners.get('htmx:configRequest')({
				detail: { path: redirectPath, timeout: 0 },
			});
			state.listeners.get('htmx:beforeRequest')({
				defaultPrevented: true,
				detail: {
					elt: state.document.body,
					pathInfo: { requestPath: redirectPath },
					xhr: followUpXhr,
				},
			});
			state.listeners.get('htmx:afterRequest')({
				detail: { elt: saveButton, xhr: postXhr },
			});
			assert.equal(policySelect.disabled, false);
			assert.equal(saveButton.getAttribute('aria-busy'), null);
			assert.deepEqual(assigned, [redirectPath]);
			continue;
		}
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: saveButton, xhr: postXhr },
		});

		// Form must remain locked while the Save follow-up GET is queued behind blockingXhr.
		assert.equal(policySelect.disabled, true, scenario);
		assert.equal(
			policySelect.getAttribute('data-ran-booster-busy-disabled'),
			'1',
			scenario
		);
		assert.equal(saveButton.getAttribute('aria-busy'), 'true', scenario);

		if (scenario === 'competing-extension-cancelled') {
			// An extension returns false from htmx:confirm (DOM defaultPrevented stays false).
			// Booster must NOT treat this as an eviction while blockingXhr is still open.
			state.listeners.get('htmx:confirm')({
				defaultPrevented: false,
				detail: {
					elt: state.document.body,
					verb: 'get',
					path: '/wp-admin/admin.php?page=ran-booster-plugins&other=1',
				},
			});
			await Promise.resolve();
			assert.equal(policySelect.disabled, true);
			assert.deepEqual(assigned, []);
		}

		// 3. Blocking GET finishes; HTMX fires afterRequest and synchronously runs m() -> queuedRequests.shift()().
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: state.document.body, xhr: blockingXhr },
		});

		if (scenario === 'evicted') {
			// A genuine competing GET displaced Save from document.body's queue, so Save never reaches beforeSend.
			state.listeners.get('htmx:beforeSend')({
				detail: {
					elt: state.document.body,
					target: oldRegion,
					pathInfo: {
						requestPath:
							'/wp-admin/admin.php?page=ran-booster-plugins&other=1',
					},
					xhr: { addEventListener() {} },
				},
			});
			await Promise.resolve();
			assert.equal(policySelect.disabled, false);
			assert.equal(saveButton.getAttribute('aria-busy'), null);
			assert.deepEqual(assigned, [redirectPath]);
			continue;
		}

		const dequeuedConfirm = {
			defaultPrevented: false,
			detail: {
				elt: state.document.body,
				verb: 'get',
				path: redirectPath,
			},
		};
		state.listeners.get('htmx:confirm')(dequeuedConfirm);
		if (scenario === 'dequeued-extension-confirm-cancelled') {
			// Extension returned false at htmx:confirm (defaultPrevented stays false); beforeSend never runs.
			await Promise.resolve();
			assert.equal(policySelect.disabled, false);
			assert.equal(saveButton.getAttribute('aria-busy'), null);
			assert.deepEqual(assigned, [redirectPath]);
			continue;
		}
		state.listeners.get('htmx:configRequest')({
			detail: { path: redirectPath, timeout: 0 },
		});
		if (scenario === 'dequeued-config-request-cancelled') {
			await Promise.resolve();
			assert.equal(policySelect.disabled, false);
			assert.equal(saveButton.getAttribute('aria-busy'), null);
			assert.deepEqual(assigned, [redirectPath]);
			continue;
		}
		if (scenario === 'dequeued-capture-before-request-cancelled') {
			state.listeners.get('htmx:beforeRequest')({
				defaultPrevented: true,
				detail: {
					elt: state.document.body,
					pathInfo: { requestPath: redirectPath },
					xhr: followUpXhr,
				},
			});
			await Promise.resolve();
			assert.equal(policySelect.disabled, false);
			assert.equal(saveButton.getAttribute('aria-busy'), null);
			assert.deepEqual(assigned, [redirectPath]);
			continue;
		}
		state.listeners.get('htmx:beforeSend')({
			detail: {
				elt: state.document.body,
				target: oldRegion,
				pathInfo: { requestPath: redirectPath },
				xhr: followUpXhr,
			},
		});
		if (
			[
				'superseded-valid-200',
				'superseded-missing-region-200',
				'superseded-503',
			].includes(scenario)
		) {
			const newerForm = {
				id: 'ran-booster-package-other-save',
				disabled: false,
				isConnected: true,
				style: { minInlineSize: '' },
				childNodes: [],
				getBoundingClientRect: () => ({ width: 100 }),
				replaceChildren() {},
				dataset: {},
				classList: { add() {}, remove() {} },
				hasAttribute: (name) =>
					name === 'data-ran-booster-enhanced-mutation',
				getAttribute: () => null,
				setAttribute() {},
				removeAttribute() {},
				matches: (selector) => selector.includes('button'),
				closest: (selector) =>
					selector === '[data-ran-booster-enhanced-mutation]'
						? newerForm
						: null,
				addEventListener() {},
				removeEventListener() {},
				ownerDocument: state.document,
			};
			const newerXhr = {
				addEventListener() {},
				removeEventListener() {},
			};
			state.listeners.get('htmx:beforeRequest')({
				defaultPrevented: false,
				detail: {
					elt: newerForm,
					target: oldRegion,
					xhr: newerXhr,
				},
				preventDefault() {},
			});
			if (scenario === 'superseded-valid-200') {
				let beforeOnLoadPrevented = false;
				state.listeners.get('htmx:beforeOnLoad')({
					defaultPrevented: false,
					detail: { elt: state.document.body, xhr: followUpXhr },
					preventDefault() {
						beforeOnLoadPrevented = true;
					},
				});
				assert.equal(beforeOnLoadPrevented, true, scenario);
			} else if (scenario === 'superseded-missing-region-200') {
				const missingSwap = {
					elt: state.document.body,
					target: oldRegion,
					xhr: followUpXhr,
					shouldSwap: true,
				};
				state.window.DOMParser = class {
					parseFromString() {
						return {
							getElementById: () => null,
							querySelectorAll: () => [],
						};
					}
				};
				state.listeners.get('htmx:beforeSwap')({ detail: missingSwap });
				assert.equal(missingSwap.shouldSwap, false, scenario);
			} else if (scenario === 'superseded-503') {
				followUpXhr.status = 503;
				state.listeners.get('htmx:responseError')({
					detail: { elt: state.document.body, xhr: followUpXhr },
				});
			}
			state.listeners.get('htmx:afterRequest')({
				detail: { elt: state.document.body, xhr: followUpXhr },
			});
			await Promise.resolve();
			assert.equal(policySelect.disabled, false, scenario);
			assert.deepEqual(assigned, [], scenario);
			continue;
		}
		if (scenario === 'dequeued-before-onload-vetoed') {
			state.listeners.get('htmx:beforeOnLoad')({
				defaultPrevented: true,
				detail: { elt: state.document.body, xhr: followUpXhr },
			});
			state.listeners.get('htmx:afterRequest')({
				detail: { elt: state.document.body, xhr: followUpXhr },
			});
			await Promise.resolve();
			assert.equal(policySelect.disabled, false);
			assert.equal(
				policySelect.getAttribute('data-ran-booster-busy-disabled'),
				null
			);
			assert.deepEqual(assigned, [redirectPath]);
			continue;
		}
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: state.document.body, xhr: followUpXhr },
		});
		const swapDetail = {
			elt: state.document.body,
			target: oldRegion,
			xhr: followUpXhr,
			shouldSwap: true,
		};
		state.listeners.get('htmx:beforeSwap')({ detail: swapDetail });
		assert.equal(swapDetail.shouldSwap, true);
		if (
			scenario === 'dequeued-before-swap-vetoed' ||
			scenario === 'dequeued-before-swap-superseded'
		) {
			if (scenario === 'dequeued-before-swap-superseded') {
				// A newer mutation takes ownership of oldRegion before followUpXhr finishes.
				const newerForm = {
					id: 'ran-booster-package-other-save',
					disabled: false,
					isConnected: true,
					style: { minInlineSize: '' },
					childNodes: [],
					getBoundingClientRect: () => ({ width: 100 }),
					replaceChildren() {},
					dataset: {},
					classList: { add() {}, remove() {} },
					hasAttribute: (name) =>
						name === 'data-ran-booster-enhanced-mutation',
					getAttribute: () => null,
					setAttribute() {},
					removeAttribute() {},
					matches: (selector) => selector.includes('button'),
					closest: (selector) =>
						selector === '[data-ran-booster-enhanced-mutation]'
							? newerForm
							: null,
					addEventListener() {},
					removeEventListener() {},
					ownerDocument: state.document,
				};
				const newerXhr = {
					addEventListener() {},
					removeEventListener() {},
				};
				state.listeners.get('htmx:beforeRequest')({
					defaultPrevented: false,
					detail: {
						elt: newerForm,
						target: oldRegion,
						xhr: newerXhr,
					},
					preventDefault() {},
				});
			}
			// External listener sets shouldSwap=false so htmx:afterSwap never fires.
			state.listeners.get('htmx:afterRequest')({
				detail: { elt: state.document.body, xhr: followUpXhr },
			});
			await Promise.resolve();
			assert.equal(policySelect.disabled, false);
			assert.equal(
				policySelect.getAttribute('data-ran-booster-busy-disabled'),
				null
			);
			assert.deepEqual(
				assigned,
				scenario === 'dequeued-before-swap-superseded'
					? []
					: [redirectPath]
			);
			continue;
		}
		activeRegion = newRegion;
		oldRegion.isConnected = false;
		state.listeners.get('htmx:afterSwap')({
			target: newRegion,
			detail: {
				elt: state.document.body,
				target: newRegion,
				xhr: followUpXhr,
			},
		});
		state.listeners.get('htmx:afterSettle')({
			target: newRegion,
			detail: {
				elt: state.document.body,
				target: newRegion,
				xhr: followUpXhr,
			},
		});
		assert.deepEqual(shown, ['Plugin settings saved.']);
		assert.equal(noticeRemoved, true);
		assert.deepEqual(assigned, []);
	}
});

test('a Run diagnostics 200 without its region leaves the form idle with its alert shown', () => {
	const state = fixture();
	const regionId = 'ran-booster-troubleshooting-diagnostics-region';
	// Both runtimes listen on one document, as on the Troubleshooting page.
	const handlers = new Map();
	const region = {
		id: regionId,
		isConnected: true,
		addEventListener() {},
		querySelector: (selector) =>
			selector === '.ran-booster-troubleshooting__tabs' ? {} : null,
	};
	const document = {
		...state.document,
		addEventListener(name, handler, capture) {
			const list = handlers.get(name) ?? [];
			handlers.set(
				name,
				capture ? [handler, ...list] : [...list, handler]
			);
		},
		getElementById: (id) =>
			id === regionId ? region : state.document.getElementById(id),
	};
	const emit = (name, detail) => {
		const event = {
			defaultPrevented: false,
			detail,
			target: detail.elt,
			preventDefault() {
				this.defaultPrevented = true;
			},
		};
		(handlers.get(name) ?? []).forEach((handler) => handler(event));
		return event;
	};
	const htmx = {
		config: {},
		trigger(elt, name, detail) {
			detail.elt = elt;
			emit(name, detail);
		},
	};
	state.form.closest = (selector) =>
		selector === 'form[data-ran-booster-enhanced-mutation]'
			? state.form
			: null;
	state.form.addEventListener = () => {};
	state.form.removeEventListener = () => {};
	loadFunction('initEnhancedMutationFeedback', {
		document,
		window: state.window,
	})();
	const start = legacySource.indexOf(
		'\tfunction initProviderTaskNavigation('
	);
	const end = legacySource.indexOf('\tfunction initDocumentationDeepLinks(');
	Function(
		'CustomEvent',
		'DOMParser',
		'document',
		'htmx',
		'initProviderRepositoryFilter',
		'window',
		`"use strict"; ${legacySource.slice(start, end)}; initProviderTaskNavigation();`
	)(
		class {},
		class {
			parseFromString(html) {
				return {
					getElementById: (id) =>
						html.includes(`id="${id}"`) ? {} : null,
				};
			}
		},
		document,
		htmx,
		() => {},
		{ ...state.window, addEventListener() {} }
	);

	const detail = {
		elt: state.form,
		requestConfig: { elt: state.form },
		serverResponse: '<html><body><p>Request blocked</p></body></html>',
		shouldSwap: true,
		target: region,
		xhr: {
			status: 200,
			responseURL: 'https://example.test/wp-admin/admin.php',
			addEventListener() {},
			removeEventListener() {},
		},
	};
	emit('htmx:beforeRequest', detail);
	assert.equal(state.formAttributes.get('aria-busy'), 'true');
	assert.equal(state.button.disabled, true);

	const swap = emit('htmx:beforeSwap', detail);
	emit('htmx:afterRequest', detail);

	assert.equal(swap.detail.shouldSwap, false);
	assert.equal(swap.defaultPrevented, true);
	assert.deepEqual(state.assignedUrls, []);
	assert.equal(state.formAttributes.has('aria-busy'), false);
	assert.equal(state.button.disabled, false);
	assert.equal(state.error.hidden, false);
	assert.equal(
		state.error.textContent,
		'We could not complete that request. Please try again.'
	);
	assert.deepEqual(state.error.focusOptions, { preventScroll: true });
});

test('a 400 swap carrying a coded warning notice focuses the warning politely without showing the fallback error region', () => {
	const state = fixture();
	state.error.textContent = '';
	const warningAttributes = new Map([
		['data-feedback-key', 'package_update_failed'],
		['data-ran-booster-ui-notice', ''],
		['data-ran-booster-ui-notice-intent', 'warning'],
	]);
	const warning = {
		hidden: false,
		isConnected: true,
		focusOptions: null,
		textContent:
			'Updates are paused by a site setting. No files were changed.',
		hasAttribute: (name) => warningAttributes.has(name),
		getAttribute: (name) => warningAttributes.get(name) ?? null,
		setAttribute: (name, value) => warningAttributes.set(name, value),
		closest: (selector) => (selector === '.ran-booster-admin' ? {} : null),
		matches: (selector) =>
			selector === '.notice-warning[data-feedback-key]',
		querySelector: (selector) =>
			selector === 'p'
				? {
						textContent:
							'Updates are paused by a site setting. No files were changed.',
					}
				: null,
		focus(options) {
			this.focusOptions = options;
		},
		scrollIntoView() {},
	};
	const scope = {
		matches: () => false,
		contains: (node) => node === state.error || node === warning,
		querySelectorAll: (selector) =>
			selector === '.notice-warning[data-feedback-key]' ? [warning] : [],
	};

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	state.listeners.get('htmx:afterSwap')({
		target: scope,
		detail: {
			elt: scope,
			requestConfig: { elt: state.form },
			xhr: { status: 400 },
		},
	});

	assert.equal(state.error.hidden, true);
	assert.equal(state.error.textContent, '');
	assert.deepEqual(warning.focusOptions, { preventScroll: true });
	assert.equal(warningAttributes.get('tabindex'), '-1');
	assert.deepEqual(state.announcements, [
		{
			message:
				'Updates are paused by a site setting. No files were changed.',
			type: 'polite',
		},
	]);
});

test('generic mutation failure resets warning intent back to error on the shared mutation error region', () => {
	const state = fixture();
	const primary = { textContent: '' };
	state.error.setAttribute('data-ran-booster-admin-mutation-error', '');
	state.error.setAttribute('data-ran-booster-ui-notice', '');
	state.error.setAttribute('data-ran-booster-ui-notice-intent', 'warning');
	state.error.querySelector = (selector) =>
		selector === '[data-ran-booster-ui-notice-primary]' ? primary : null;
	state.error.querySelectorAll = () => [];

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	state.listeners.get('htmx:timeout')({
		detail: {
			elt: state.form,
			requestConfig: { elt: state.form },
			xhr: { status: 0 },
		},
	});

	assert.deepEqual(state.noticeIntents, [
		{ host: state.error, intent: 'error' },
	]);
	assert.equal(state.error.hidden, false);
	assert.equal(
		primary.textContent,
		'We could not complete that request. Please try again.'
	);
	assert.deepEqual(state.announcements, [
		{
			message: 'We could not complete that request. Please try again.',
			type: 'assertive',
		},
	]);
});

function createListRowFixture({
	doc,
	identifier = 'demo/demo.php',
	actionName = 'ran_booster_release_refresh',
	actionField = 'action',
	identifierField = 'expected_identifier',
	buttonDisabled = false,
	formAction = '/wp-admin/admin-post.php',
} = {}) {
	const attrs = new Map([
		['action', formAction],
		['data-ran-booster-enhanced-mutation', ''],
		['data-ran-booster-package-mutation', ''],
		[
			'data-ran-booster-error-target',
			'#ran-booster-package-mutation-error',
		],
	]);
	const buttonAttrs = new Map();
	const button = {
		disabled: buttonDisabled,
		focusOptions: null,
		focusCalls: 0,
		classList: { add() {}, remove() {}, contains: () => false },
		style: { minInlineSize: '' },
		childNodes: [{ nodeValue: 'Check releases' }],
		getAttribute: (name) => buttonAttrs.get(name) ?? null,
		setAttribute: (name, value) => buttonAttrs.set(name, String(value)),
		removeAttribute: (name) => buttonAttrs.delete(name),
		focus(options) {
			this.focusCalls += 1;
			this.focusOptions = options;
			doc.activeElement = this;
		},
	};
	const editLink = {
		disabled: false,
		focusOptions: null,
		focusCalls: 0,
		getAttribute: () => null,
		focus(options) {
			this.focusCalls += 1;
			this.focusOptions = options;
			doc.activeElement = this;
		},
	};
	const elements = [button];
	elements.namedItem = (name) => {
		if (name === actionField) {
			return { value: actionName };
		}
		if (name === identifierField) {
			return { value: identifier };
		}
		return null;
	};
	let row = null;
	const form = {
		isConnected: true,
		dataset: {
			ranBoosterErrorTarget: '#ran-booster-package-mutation-error',
		},
		ownerDocument: doc,
		elements,
		classList: { add() {}, remove() {}, contains: () => false },
		contains: (node) => node === form || node === button,
		querySelector: (selector) =>
			selector.includes('submit') ? button : null,
		matches: (selector) =>
			selector === '[data-ran-booster-enhanced-mutation]',
		closest: (selector) => {
			if (selector === '[data-ran-booster-enhanced-mutation]') {
				return form;
			}
			if (selector === '.ran-booster-package-row--primary') {
				return row;
			}
			return null;
		},
		hasAttribute: (name) => attrs.has(name),
		getAttribute: (name) => attrs.get(name) ?? null,
		setAttribute: (name, value) => attrs.set(name, String(value)),
		removeAttribute: (name) => attrs.delete(name),
		addEventListener() {},
		removeEventListener() {},
	};
	form.form = form;
	const actionGroup = {
		querySelectorAll: (selector) => {
			if (selector === 'form') {
				return [form];
			}
			return [];
		},
	};
	row = {
		querySelector: (selector) => {
			if (selector === 'input[name="ran_booster[identifiers][]"]') {
				return { value: identifier };
			}
			if (selector === '.ran-booster-package-row__action-group') {
				return actionGroup;
			}
			return null;
		},
		querySelectorAll: (selector) => {
			if (selector.includes('form')) {
				return [form];
			}
			if (selector.includes('a[href]')) {
				return [button, editLink];
			}
			return [];
		},
	};
	return { row, form, button, editLink };
}

test('list-row Check releases HX-Location follow-up GET preserves scrollY, holds overflowAnchor, and restores keyboard focus with preventScroll', async () => {
	const state = fixture();
	state.document.body = { tagName: 'BODY' };
	let rows = [];
	const originalQuerySelectorAll = state.document.querySelectorAll;
	state.document.querySelectorAll = (selector) => {
		if (selector === '.ran-booster-package-row--primary') {
			return rows;
		}
		return originalQuerySelectorAll(selector);
	};

	const initial = createListRowFixture({ doc: state.document });
	rows = [initial.row];
	state.document.activeElement = initial.button;
	state.window.scrollY = 640;

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const target = {
		id: 'wpbody-content',
		isConnected: true,
		addEventListener() {},
		removeEventListener() {},
	};
	const redirectPath = '/wp-admin/admin.php?page=ran-booster-plugins';
	const postLoadend = [];
	const postXhr = {
		status: 200,
		addEventListener(name, fn) {
			if (name === 'loadend') {
				postLoadend.push(fn);
			}
		},
		removeEventListener() {},
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: redirectPath,
						target: '#wpbody-content',
						select: '#wpbody-content',
						swap: 'outerHTML show:none',
					})
				: null,
	};
	const followUpXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	// 1. User activates Check releases at scrollY = 640 via keyboard.
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: initial.form, target, xhr: postXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: initial.form, target, xhr: postXhr },
	});
	// Disabling the busy button drops focus to body while the request is in flight.
	state.document.activeElement = state.document.body;

	// 2. POST returns HX-Location (outerHTML show:none), HTMX immediately starts the follow-up GET, then POST finishes.
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: initial.form, xhr: postXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:confirm')({
		defaultPrevented: false,
		detail: { verb: 'get', path: redirectPath },
	});
	state.listeners.get('htmx:configRequest')({
		detail: { path: redirectPath },
	});
	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: {
			elt: state.document.body,
			pathInfo: { requestPath: redirectPath },
			xhr: followUpXhr,
		},
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: state.document.body,
			pathInfo: { requestPath: redirectPath },
			xhr: followUpXhr,
		},
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: initial.form, xhr: postXhr },
	});
	postLoadend.forEach((fn) => fn());
	await Promise.resolve();

	// 3. Follow-up GET swaps #wpbody-content; overflowAnchor is held and scrollY + keyboard focus are restored.
	state.listeners.get('htmx:beforeSwap')({
		detail: { elt: target, xhr: followUpXhr, shouldSwap: true },
	});
	assert.equal(
		state.document.documentElement.style.overflowAnchor,
		'none',
		'overflowAnchor must be held across the HX-Location follow-up swap.'
	);

	const replacement = createListRowFixture({ doc: state.document });
	rows = [replacement.row];
	state.window.scrollY = 0;
	state.document.activeElement = state.document.body;

	state.listeners.get('htmx:afterSwap')({
		target,
		detail: { elt: target, xhr: followUpXhr },
	});
	assert.equal(
		state.window.scrollY,
		640,
		'scrollY must be restored immediately on afterSwap.'
	);

	state.listeners.get('htmx:afterSettle')({
		target,
		detail: { elt: target, xhr: followUpXhr },
	});
	assert.equal(replacement.button.focusCalls, 1);
	assert.deepEqual(replacement.button.focusOptions, { preventScroll: true });
	assert.equal(state.document.activeElement, replacement.button);
	assert.equal(state.window.scrollY, 640);

	state.animationFrames.shift()();
	assert.equal(state.window.scrollY, 640);
	assert.equal(state.document.documentElement.style.overflowAnchor, '');
});

test('sibling list-row HX-Location actions (branch Reinstall) preserve scrollY and fall back keyboard focus to the row enabled action', async () => {
	const state = fixture();
	state.document.body = { tagName: 'BODY' };
	let rows = [];
	const originalQuerySelectorAll = state.document.querySelectorAll;
	state.document.querySelectorAll = (selector) => {
		if (selector === '.ran-booster-package-row--primary') {
			return rows;
		}
		return originalQuerySelectorAll(selector);
	};

	const initial = createListRowFixture({
		doc: state.document,
		identifier: 'branch-plugin/branch.php',
		actionName: 'update-plugin',
		actionField: 'ran_booster[action]',
		identifierField: 'ran_booster[file]',
		formAction: '',
	});
	rows = [initial.row];
	state.document.activeElement = initial.button;
	state.window.scrollY = 815;

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const target = {
		id: 'wpbody-content',
		isConnected: true,
		addEventListener() {},
		removeEventListener() {},
	};
	const redirectPath =
		'/wp-admin/admin.php?page=ran-booster-plugins&ran_booster_result=update';
	const postXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: redirectPath,
						target: '#wpbody-content',
						select: '#wpbody-content',
						swap: 'outerHTML show:none',
					})
				: null,
	};
	const followUpXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: initial.form, target, xhr: postXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: initial.form, target, xhr: postXhr },
	});
	state.document.activeElement = state.document.body;
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: initial.form, xhr: postXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: state.document.body,
			pathInfo: { requestPath: redirectPath },
			xhr: followUpXhr,
		},
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: initial.form, xhr: postXhr },
	});
	await Promise.resolve();

	// After queueing Reinstall, the row's Reinstall button is disabled/in-progress; Edit settings stays enabled.
	const replacement = createListRowFixture({
		doc: state.document,
		identifier: 'branch-plugin/branch.php',
		actionName: 'update-plugin',
		actionField: 'ran_booster[action]',
		identifierField: 'ran_booster[file]',
		buttonDisabled: true,
		formAction: '',
	});
	rows = [replacement.row];

	state.listeners.get('htmx:beforeSwap')({
		detail: { elt: target, xhr: followUpXhr, shouldSwap: true },
	});
	assert.equal(state.document.documentElement.style.overflowAnchor, 'none');
	state.window.scrollY = 120;
	state.listeners.get('htmx:afterSwap')({
		target,
		detail: { elt: target, xhr: followUpXhr },
	});
	assert.equal(state.window.scrollY, 815);
	state.listeners.get('htmx:afterSettle')({
		target,
		detail: { elt: target, xhr: followUpXhr },
	});

	assert.equal(replacement.button.focusCalls, 0);
	assert.equal(replacement.editLink.focusCalls, 1);
	assert.deepEqual(replacement.editLink.focusOptions, {
		preventScroll: true,
	});
	assert.equal(state.document.activeElement, replacement.editLink);
	state.animationFrames.shift()();
	assert.equal(state.window.scrollY, 815);
	assert.equal(state.document.documentElement.style.overflowAnchor, '');
});

test('HX-Location with show:window:top or cross-screen navigation does not carry prior scrollY, and failed follow-ups clear state', async () => {
	// 1. Intentional show:window:top redirect (e.g. confirmed switch on package edit).
	{
		const state = fixture();
		state.form.addEventListener = () => {};
		state.form.removeEventListener = () => {};
		state.window.location.href =
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo%2Fdemo.php';
		state.document.body = { tagName: 'BODY' };
		state.window.scrollY = 720;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const target = { id: 'wpbody-content', isConnected: true };
		const redirectPath =
			'/wp-admin/admin.php?page=ran-booster-plugins&package=demo%2Fdemo.php&ran_booster_release_result=release_enabled';
		const postXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: (header) =>
				header === 'HX-Location'
					? JSON.stringify({
							path: redirectPath,
							target: '#wpbody-content',
							select: '#wpbody-content',
							swap: 'outerHTML show:window:top',
						})
					: null,
		};
		const followUpXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: () => null,
		};

		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: state.form, target, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: state.form, target, xhr: postXhr },
		});
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: state.form, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: {
				elt: state.document.body,
				pathInfo: { requestPath: redirectPath },
				xhr: followUpXhr,
			},
		});
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: state.form, xhr: postXhr },
		});
		await Promise.resolve();

		state.window.scrollY = 0;
		state.listeners.get('htmx:beforeSwap')({
			detail: { elt: target, xhr: followUpXhr, shouldSwap: true },
		});
		assert.equal(state.document.documentElement.style.overflowAnchor, '');
		state.listeners.get('htmx:afterSwap')({
			target,
			detail: { elt: target, xhr: followUpXhr },
		});
		state.listeners.get('htmx:afterSettle')({
			target,
			detail: { elt: target, xhr: followUpXhr },
		});
		assert.equal(state.window.scrollY, 0);
		assert.deepEqual(state.scrollCalls, []);
	}

	// 2. Cross-screen navigation (package edit -> package list after unlink) does not carry edit scrollY.
	{
		const state = fixture();
		state.form.addEventListener = () => {};
		state.form.removeEventListener = () => {};
		state.window.location.href =
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=demo%2Fdemo.php';
		state.document.body = { tagName: 'BODY' };
		state.window.scrollY = 780;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const target = { id: 'wpbody-content', isConnected: true };
		const redirectPath =
			'/wp-admin/admin.php?page=ran-booster-plugins&ran_booster_result=unlink';
		const postXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: (header) =>
				header === 'HX-Location'
					? JSON.stringify({
							path: redirectPath,
							target: '#wpbody-content',
							select: '#wpbody-content',
							swap: 'outerHTML show:none',
						})
					: null,
		};
		const followUpXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: () => null,
		};

		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: state.form, target, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: state.form, target, xhr: postXhr },
		});
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: state.form, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: {
				elt: state.document.body,
				pathInfo: { requestPath: redirectPath },
				xhr: followUpXhr,
			},
		});
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: state.form, xhr: postXhr },
		});
		await Promise.resolve();

		state.window.scrollY = 0;
		state.listeners.get('htmx:beforeSwap')({
			detail: { elt: target, xhr: followUpXhr, shouldSwap: true },
		});
		state.listeners.get('htmx:afterSwap')({
			target,
			detail: { elt: target, xhr: followUpXhr },
		});
		state.listeners.get('htmx:afterSettle')({
			target,
			detail: { elt: target, xhr: followUpXhr },
		});
		assert.equal(state.window.scrollY, 0);
		assert.deepEqual(state.scrollCalls, []);
	}

	// 3. Failed follow-up GET releases pending interaction state cleanly.
	{
		const state = fixture();
		state.form.addEventListener = () => {};
		state.form.removeEventListener = () => {};
		state.document.body = { tagName: 'BODY' };
		state.window.scrollY = 550;
		loadFunction('initEnhancedMutationFeedback', {
			document: state.document,
			window: state.window,
		})();
		const target = { id: 'wpbody-content', isConnected: true };
		const redirectPath = '/wp-admin/admin.php?page=ran-booster-plugins';
		const postXhr = {
			status: 200,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: (header) =>
				header === 'HX-Location'
					? JSON.stringify({
							path: redirectPath,
							target: '#wpbody-content',
							select: '#wpbody-content',
							swap: 'outerHTML show:none',
						})
					: null,
		};
		const followUpXhr = {
			status: 0,
			addEventListener() {},
			removeEventListener() {},
			getResponseHeader: () => null,
		};

		state.listeners.get('htmx:beforeRequest')({
			defaultPrevented: false,
			detail: { elt: state.form, target, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: { elt: state.form, target, xhr: postXhr },
		});
		state.listeners.get('htmx:beforeOnLoad')({
			defaultPrevented: false,
			detail: { elt: state.form, xhr: postXhr },
			preventDefault() {},
		});
		state.listeners.get('htmx:beforeSend')({
			detail: {
				elt: state.document.body,
				pathInfo: { requestPath: redirectPath },
				xhr: followUpXhr,
			},
		});
		state.listeners.get('htmx:afterRequest')({
			detail: { elt: state.form, xhr: postXhr },
		});
		await Promise.resolve();

		state.listeners.get('htmx:sendError')({
			detail: { elt: state.document.body, xhr: followUpXhr },
		});
		state.window.scrollY = 0;
		state.listeners.get('htmx:afterSwap')({
			target,
			detail: { elt: target, xhr: { status: 200 } },
		});
		assert.equal(state.window.scrollY, 0);
		assert.equal(state.document.documentElement.style.overflowAnchor, '');
	}
});

test('list-row Check releases HX-Location failure notice focuses the error without snapping scroll back', async () => {
	const state = fixture();
	state.document.body = { tagName: 'BODY' };
	const initial = createListRowFixture({ doc: state.document });
	state.document.activeElement = initial.button;
	state.window.scrollY = 640;

	const renderedFailure = {
		hidden: false,
		isConnected: true,
		textContent: 'GitHub could not be reached. Try again later.',
		focusOptions: null,
		scrollOptions: null,
		attributes: new Map(),
		hasAttribute(name) {
			return this.attributes.has(name);
		},
		getAttribute(name) {
			return this.attributes.get(name) ?? null;
		},
		setAttribute(name, value) {
			this.attributes.set(name, String(value));
		},
		closest: (selector) => (selector === '.ran-booster-admin' ? {} : null),
		querySelector: () => null,
		focus(options) {
			this.focusOptions = options;
			state.document.activeElement = this;
		},
		scrollIntoView(options) {
			this.scrollOptions = options;
			state.window.scrollY = 48;
		},
	};
	const originalGetElementById = state.document.getElementById;
	state.document.getElementById = (id) =>
		id === 'ran-booster-package-mutation-error'
			? state.error
			: originalGetElementById(id);

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	const target = {
		id: 'wpbody-content',
		isConnected: true,
		matches: () => false,
		querySelectorAll: (selector) =>
			selector.includes('.notice-error') ? [renderedFailure] : [],
		addEventListener() {},
		removeEventListener() {},
	};
	const redirectPath =
		'/wp-admin/admin.php?page=ran-booster-plugins&ran_booster_release_result=provider_unavailable';
	const postXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: (header) =>
			header === 'HX-Location'
				? JSON.stringify({
						path: redirectPath,
						target: '#wpbody-content',
						select: '#wpbody-content',
						swap: 'outerHTML show:none',
					})
				: null,
	};
	const followUpXhr = {
		status: 200,
		addEventListener() {},
		removeEventListener() {},
		getResponseHeader: () => null,
	};

	state.listeners.get('htmx:beforeRequest')({
		defaultPrevented: false,
		detail: { elt: initial.form, target, xhr: postXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: { elt: initial.form, target, xhr: postXhr },
	});
	state.document.activeElement = state.document.body;
	state.listeners.get('htmx:beforeOnLoad')({
		defaultPrevented: false,
		detail: { elt: initial.form, xhr: postXhr },
		preventDefault() {},
	});
	state.listeners.get('htmx:beforeSend')({
		detail: {
			elt: state.document.body,
			pathInfo: { requestPath: redirectPath },
			xhr: followUpXhr,
		},
	});
	state.listeners.get('htmx:afterRequest')({
		detail: { elt: initial.form, xhr: postXhr },
	});
	await Promise.resolve();

	state.listeners.get('htmx:beforeSwap')({
		detail: { elt: target, xhr: followUpXhr, shouldSwap: true },
	});
	state.listeners.get('htmx:afterSwap')({
		target,
		detail: { elt: target, xhr: followUpXhr },
	});
	assert.deepEqual(renderedFailure.focusOptions, { preventScroll: true });
	assert.deepEqual(renderedFailure.scrollOptions, { block: 'nearest' });
	assert.equal(state.document.activeElement, renderedFailure);

	state.listeners.get('htmx:afterSettle')({
		target,
		detail: { elt: target, xhr: followUpXhr },
	});
	assert.equal(state.window.scrollY, 48);
	assert.equal(state.document.activeElement, renderedFailure);
	assert.equal(state.document.documentElement.style.overflowAnchor, '');
});

test('signed HTMX credential refusals with data-ran-booster-error-field apply aria-invalid, aria-describedby, and focus to the target field', () => {
	const state = fixture();
	const makeElement = (id, attrs = {}) => {
		const map = new Map(Object.entries(attrs));
		let focused = 0;
		let scrolled = 0;
		const span = { textContent: '' };
		return {
			id,
			hidden: Boolean(attrs.hidden),
			disabled: false,
			textContent: '',
			ownerDocument: state.document,
			getAttribute: (name) => (map.has(name) ? map.get(name) : null),
			setAttribute: (name, value) => map.set(name, String(value)),
			removeAttribute: (name) => map.delete(name),
			hasAttribute: (name) => map.has(name),
			querySelector: (selector) => (selector === 'span' ? span : null),
			focus() {
				focused += 1;
				state.document.activeElement = this;
			},
			scrollIntoView() {
				scrolled += 1;
			},
			get span() {
				return span;
			},
			get focusCount() {
				return focused;
			},
			get scrollCount() {
				return scrolled;
			},
		};
	};

	const secretIndicator = makeElement('ran-booster-access-secret-error', {
		'data-ran-booster-field-error': 'secret',
		hidden: true,
	});
	const secretControl = makeElement('ran-booster-access-secret', {
		'data-error-target': 'ran-booster-access-secret-error',
		'aria-describedby': 'ran-booster-access-secret-help',
	});
	const urlIndicator = makeElement(
		'ran-booster-access-config-instance_url-error',
		{
			'data-ran-booster-field-error': 'configuration.instance_url',
			hidden: true,
		}
	);
	const urlControl = makeElement('ran-booster-access-config-instance_url', {
		'data-error-target': 'ran-booster-access-config-instance_url-error',
		'aria-describedby': 'ran-booster-access-config-instance_url-help',
	});

	state.form.dataset.ranBoosterErrorTarget =
		'#ran-booster-access-profile-error';
	state.form.querySelectorAll = (selector) => {
		if (selector === '[data-ran-booster-field-error]') {
			return [secretIndicator, urlIndicator];
		}
		if (selector === '[data-error-target]') {
			return [secretControl, urlControl];
		}
		return [];
	};

	const originalGetElementById = state.document.getElementById;
	state.document.getElementById = (id) => {
		if (id === 'ran-booster-access-profile-error') {
			return state.error;
		}
		if (id === 'ran-booster-access-secret-error') {
			return secretIndicator;
		}
		if (id === 'ran-booster-access-config-instance_url-error') {
			return urlIndicator;
		}
		return originalGetElementById(id);
	};

	let currentErrorField = 'secret';
	let currentMessage =
		'Enter the credential secret again when changing a host setting.';
	state.error.id = 'ran-booster-access-profile-error';
	state.error.hidden = false;
	state.error.getAttribute = (name) =>
		name === 'data-ran-booster-error-field' ? currentErrorField : null;
	state.error.removeAttribute = () => {};
	state.error.querySelector = (selector) =>
		selector === '[data-ran-booster-ui-notice-primary]'
			? { textContent: currentMessage }
			: null;

	loadFunction('initEnhancedMutationFeedback', {
		document: state.document,
		window: state.window,
	})();

	// 1. Host-determining refusal targets the secret field.
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: state.error,
			requestConfig: { elt: state.form },
			xhr: { status: 422 },
		},
	});
	assert.equal(secretControl.getAttribute('aria-invalid'), 'true');
	assert.equal(
		secretControl.getAttribute('aria-describedby'),
		'ran-booster-access-secret-error ran-booster-access-secret-help'
	);
	assert.equal(secretIndicator.hidden, false);
	assert.equal(secretIndicator.span.textContent, currentMessage);
	assert.equal(state.error.hidden, true);
	assert.equal(secretControl.focusCount, 1);
	assert.equal(state.document.activeElement, secretControl);
	assert.deepEqual(state.announcements, [
		{ message: currentMessage, type: 'assertive' },
	]);

	// 2. Subsequent URL validation refusal clears secret error and targets configuration.instance_url.
	state.announcements.length = 0;
	currentErrorField = 'configuration.instance_url';
	currentMessage = 'Enter a valid URL.';
	state.error.hidden = false;
	state.listeners.get('htmx:afterSwap')({
		detail: {
			elt: state.error,
			requestConfig: { elt: state.form },
			xhr: { status: 422 },
		},
	});
	assert.equal(secretControl.getAttribute('aria-invalid'), null);
	assert.equal(
		secretControl.getAttribute('aria-describedby'),
		'ran-booster-access-secret-help'
	);
	assert.equal(secretIndicator.hidden, true);
	assert.equal(urlControl.getAttribute('aria-invalid'), 'true');
	assert.equal(
		urlControl.getAttribute('aria-describedby'),
		'ran-booster-access-config-instance_url-error ran-booster-access-config-instance_url-help'
	);
	assert.equal(urlIndicator.hidden, false);
	assert.equal(urlIndicator.span.textContent, 'Enter a valid URL.');
	assert.equal(state.error.hidden, true);
	assert.equal(urlControl.focusCount, 1);
	assert.equal(state.document.activeElement, urlControl);
	assert.deepEqual(state.announcements, [
		{ message: 'Enter a valid URL.', type: 'assertive' },
	]);
});

function runShippedAssetEntryPoint(assetSource, readyState) {
	const state = fixture();
	const documentListeners = new Map();
	const windowListeners = new Map();
	const addListener = (store) => (type, handler, options) => {
		const entries = store.get(type) || [];
		entries.push({
			handler,
			once: Boolean(
				options && typeof options === 'object' && options.once
			),
		});
		store.set(type, entries);
	};
	const removeListener = (store) => (type, handler) => {
		const entries = store.get(type);
		if (!entries) {
			return;
		}
		store.set(
			type,
			entries.filter((entry) => entry.handler !== handler)
		);
	};
	const dispatch = (store) => (event) => {
		const entries = [...(store.get(event.type) || [])];
		for (const entry of entries) {
			if (entry.once) {
				removeListener(store)(event.type, entry.handler);
			}
			entry.handler(event);
		}
		return true;
	};

	state.document.readyState = readyState;
	state.document.addEventListener = addListener(documentListeners);
	state.document.removeEventListener = removeListener(documentListeners);
	state.document.dispatchEvent = dispatch(documentListeners);
	state.window.addEventListener = addListener(windowListeners);
	state.window.removeEventListener = removeListener(windowListeners);
	state.window.CustomEvent = CustomEvent;

	const wp = {
		a11y: state.window.wp.a11y,
		i18n: { __: (text) => text },
	};
	state.window.wp = wp;

	vm.runInNewContext(assetSource, {
		CustomEvent,
		URL,
		clearTimeout,
		document: state.document,
		queueMicrotask,
		setTimeout,
		window: state.window,
		wp,
	});

	return {
		state,
		dispatchDocument(type, event = {}) {
			return state.document.dispatchEvent({ type, ...event });
		},
	};
}

function assertShippedEntryPointLifecycle(assetSource, readyState) {
	const { state, dispatchDocument } = runShippedAssetEntryPoint(
		assetSource,
		readyState
	);

	if (readyState === 'loading') {
		assert.notEqual(
			state.window.ranBoosterEnhancedMutationFeedbackInitialized,
			true,
			'Must wait for DOMContentLoaded while document is loading.'
		);
		dispatchDocument('DOMContentLoaded');
	}

	assert.equal(
		state.window.ranBoosterEnhancedMutationFeedbackInitialized,
		true,
		`Shipped entry point must initialize for readyState=${readyState}.`
	);

	dispatchDocument('htmx:beforeRequest', { detail: { elt: state.form } });
	assert.equal(
		state.formAttributes.get('aria-busy'),
		'true',
		'htmx:beforeRequest must mark the enhanced form busy.'
	);
	assert.equal(
		state.button.disabled,
		true,
		'htmx:beforeRequest must disable the submitter.'
	);
	assert.equal(
		state.button.classList.contains(
			'ran-booster-enhanced-mutation__submitter--busy'
		),
		true,
		'htmx:beforeRequest must mark the submitter busy.'
	);

	dispatchDocument('htmx:sendError', { detail: { elt: state.form } });
	assert.equal(
		state.formAttributes.has('aria-busy'),
		false,
		'htmx:sendError must clear busy state on the form.'
	);
	assert.equal(
		state.button.disabled,
		false,
		'htmx:sendError must re-enable the submitter.'
	);
	assert.equal(
		state.error.hidden,
		false,
		'htmx:sendError must reveal the error region.'
	);
	assert.deepEqual(state.announcements, [
		{
			message: 'We could not complete that request. Please try again.',
			type: 'assertive',
		},
	]);
}

test('shipped asset entry point boots on DOMContentLoaded and when already ready, wiring submitter busy state and announcements', () => {
	assertShippedEntryPointLifecycle(source, 'loading');
	assertShippedEntryPointLifecycle(source, 'interactive');
	assertShippedEntryPointLifecycle(source, 'complete');
});

test('returning early from onDomReady fails the shipped entry-point startup contract', () => {
	const brokenStartup = source.replace(
		'function onDomReady(callback) {',
		'function onDomReady(callback) { return;'
	);
	assert.notEqual(
		brokenStartup,
		source,
		'Fault injection must modify onDomReady in memory.'
	);
	const expectedError = {
		name: 'AssertionError',
		message: /must initialize/,
	};
	assert.throws(
		() => assertShippedEntryPointLifecycle(brokenStartup, 'loading'),
		expectedError
	);
	assert.throws(
		() => assertShippedEntryPointLifecycle(brokenStartup, 'interactive'),
		expectedError
	);
	assert.throws(
		() => assertShippedEntryPointLifecycle(brokenStartup, 'complete'),
		expectedError
	);
});
