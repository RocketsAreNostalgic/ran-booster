/**
 * Single-slot WPDS snackbar feedback host for confirmed Core results and inline failure/warning pointers.
 * Owns `window.ranBoosterFeedback`, consumes `.ran-booster-feedback` and `[data-feedback-key]`
 * notices outside open dialogs, announces via `wp.a11y.speak`, releases the
 * `body.ran-booster-feedback-ready` first-paint hold, and strips one-shot PRG query arguments.
 */
(function () {
	'use strict';

	if (window.ranBoosterFeedback) {
		return;
	}

	const DURATION = 10000;
	const INTENTS = ['success', 'info', 'error', 'warning'];
	const timed = (intent) => intent === 'success' || intent === 'info';
	const TAKEN = 'data-ran-booster-feedback-taken';
	const SPOKEN = 'data-ran-booster-feedback-spoken';
	const READY_CLASS = 'ran-booster-feedback-ready';
	const FOCUS_FALLBACKS =
		'[data-ran-booster-package-settings-save], #ran-booster-save-numeric-bottom, #ran-booster-general-region [data-ran-booster-ui-switch-mount] button[role="switch"], #ran-booster-general-region input[type="number"], #ran-booster-general-region input[role="switch"], #wpadminbar a[href]';
	const RESULT_ARGUMENT =
		/^(general_saved|ran_booster_result|ran_booster_package|ran_booster_retry_(?:provider|at)|ran_booster_release_save_check|_ran_booster_release_save_nonce|_ran_booster_notice_nonce|ran_booster_extension_result|ran_booster_extension_id|_ran_booster_bulk_notice_nonce|ran_booster_bulk_.+|ran_booster_interaction_(?:operation|target|outcome|return|error_region|lock)|_ran_booster_interaction_nonce|ran_booster_release_(?:result|success|type|package|result_nonce|channel|reason|detail)|webhook_management_(?:result|operation|state|ping|ping_state|since|provider|repository|marker)|_ran_booster_webhook_result_nonce)$/;
	const SAVE_BRANCH_CHECK_ARGUMENT =
		/^(ran_booster_repository_branch_check|_ran_booster_repository_branch_nonce)$/;
	const __ = window.wp?.i18n?.__ || ((text) => text);

	let state = null;
	let branchCheckConsumed = false;
	let lastConsumeHasTimed = false;
	let lastConsumeHasFailure = false;

	const all = (root, sel) => Array.from(root?.querySelectorAll?.(sel) || []);
	const parent = () =>
		document.querySelector('.wrap.ran-booster-admin') ||
		document.getElementById('wpcontent') ||
		document.body;

	function el(tag, className, text) {
		const node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text) {
			node.textContent = text;
		}
		return node;
	}

	function safeActionUrl(rawUrl) {
		if (typeof rawUrl !== 'string' || !rawUrl.trim()) {
			return null;
		}
		try {
			const parsed = new URL(rawUrl, window.location.href);
			return /^https?:$/.test(parsed.protocol) &&
				parsed.origin === window.location.origin
				? parsed.href
				: null;
		} catch {
			return null;
		}
	}

	function cloneIcon(templateId, selector) {
		const source = document
			.getElementById(templateId)
			?.content?.querySelector?.(selector);
		const clone = source?.cloneNode?.(true) || null;
		clone?.removeAttribute?.('data-ran-booster-admin-icon');
		return clone;
	}

	function speak(item) {
		if (timed(item.intent) || item.standalone) {
			window.wp?.a11y?.speak?.(item.message, 'polite');
		}
	}

	function arm(item) {
		window.clearTimeout(item.timer);
		item.timer = null;
		if (timed(item.intent) && !item.hover && !item.focus) {
			item.started = Date.now();
			item.timer = window.setTimeout(
				dispose,
				Math.max(0, item.remaining)
			);
		}
	}

	function hold(kind, on) {
		const item = state?.item;
		if (!item || !timed(item.intent) || Boolean(item[kind]) === on) {
			return;
		}
		if (item.timer) {
			item.remaining = Math.max(
				0,
				item.remaining - (Date.now() - item.started)
			);
		}
		item[kind] = on;
		arm(item);
	}

	function restoreFocus() {
		const active = state?.host?.ownerDocument?.activeElement;
		if (!active || !state.host.contains?.(active)) {
			return;
		}
		const candidates = [
			...(state.returnControl ? [state.returnControl] : []),
			...all(document, FOCUS_FALLBACKS),
		];
		for (const candidate of candidates) {
			if (
				!candidate.isConnected ||
				candidate.disabled ||
				!candidate.getClientRects?.().length
			) {
				continue;
			}
			const r = candidate.getBoundingClientRect();
			if (
				r.left >= 0 &&
				r.top >= 0 &&
				r.right <= window.innerWidth &&
				r.bottom <= window.innerHeight
			) {
				candidate.focus({ preventScroll: true });
				if (state.host.ownerDocument.activeElement === candidate) {
					break;
				}
			}
		}
	}

	function dispose() {
		if (!state) {
			return;
		}
		restoreFocus();
		const { host, item } = state;
		state = null;
		branchCheckConsumed = false;
		window.clearTimeout(item?.timer);
		host.remove();
	}

	function place() {
		const target = state && parent();
		if (target && state.host.parentNode !== target) {
			target.append(state.host);
		}
	}

	// Mount inside the Booster frame so CSS container units centre the fixed
	// toast; bail out cleanly if Booster styles did not load so static fallback stays.
	function mount() {
		if (state) {
			place();
			return true;
		}
		const target = parent();
		if (!target || typeof window.getComputedStyle !== 'function') {
			return false;
		}
		const host = el('div', 'ran-booster-snackbar-host');
		const list = el('div', 'ran-booster-snackbar-list');
		host.append(list);
		target.append(host);
		if (window.getComputedStyle(host).containerType !== 'inline-size') {
			host.remove();
			return false;
		}
		host.addEventListener('focusin', () => hold('focus', true));
		host.addEventListener('focusout', (event) => {
			if (!host.contains?.(event.relatedTarget)) {
				hold('focus', false);
			}
		});
		host.addEventListener('keydown', (event) => {
			if (event.key === 'Escape') {
				event.preventDefault?.();
				dispose();
			}
		});
		state = { host, list, item: null, returnControl: null };
		return true;
	}

	function render() {
		const item = state?.item;
		if (!item) {
			return;
		}
		const snackbar = el(
			'div',
			`ran-booster-snackbar ran-booster-snackbar--${item.intent}`
		);
		const icon = el('span', 'ran-booster-snackbar__icon');
		icon.setAttribute('aria-hidden', 'true');
		const noticeGlyph = cloneIcon(
			'ran-booster-notice-icons',
			`[data-ran-booster-notice-icon="${item.intent}"]`
		);
		if (noticeGlyph) {
			icon.append(noticeGlyph);
		}
		snackbar.append(
			icon,
			el('span', 'ran-booster-snackbar__content', item.message)
		);

		const label =
			typeof item.action?.label === 'string'
				? item.action.label.trim()
				: '';
		const href = label ? safeActionUrl(item.action.url) : null;
		if (href) {
			const link = el('a', 'ran-booster-snackbar__action', label);
			link.href = href;
			snackbar.append(link);
		} else if (label && typeof item.action?.onClick === 'function') {
			const btn = el('button', 'ran-booster-snackbar__action', label);
			btn.type = 'button';
			btn.addEventListener('click', () => {
				item.action.onClick();
				dispose();
			});
			snackbar.append(btn);
		}

		const dismissBtn = el('button', 'ran-booster-snackbar__dismiss');
		dismissBtn.type = 'button';
		dismissBtn.setAttribute(
			'aria-label',
			__('Dismiss notice', 'ran-booster')
		);
		const closeGlyph = cloneIcon(
			'ran-booster-admin-icons',
			'[data-ran-booster-admin-icon="close"]'
		);
		if (closeGlyph) {
			dismissBtn.append(closeGlyph);
		} else {
			dismissBtn.textContent = '\u00d7';
		}
		dismissBtn.addEventListener('click', dispose);
		snackbar.append(dismissBtn);

		snackbar.addEventListener('mouseenter', () => hold('hover', true));
		snackbar.addEventListener('mouseleave', () => hold('hover', false));
		state.list.replaceChildren(snackbar);
	}

	function prune() {
		const item = state?.item;
		if (
			item?.target &&
			(!item.target.isConnected ||
				(item.notice &&
					(item.target.hidden || !item.target.hasAttribute(TAKEN))))
		) {
			dispose();
		}
	}

	// Offer navigation only when the inline record adds content or an action.
	function detail(target, message) {
		const available = (n) =>
			!n.closest(
				'[hidden], [inert], :disabled, [aria-hidden="true"], [aria-disabled="true"]'
			) && n.getClientRects().length > 0;
		const trigger = [
			...all(
				target,
				'[data-ran-booster-ui-disclosure] [role="button"][aria-expanded], [data-ran-booster-ui-disclosure] button[aria-expanded]'
			),
			...all(target, 'details > summary'),
		].find(available);
		if (trigger) {
			return { node: trigger, disclosure: true };
		}
		const content =
			target.querySelector?.('[data-ran-booster-ui-notice-content]') ||
			target;
		const control = all(
			content,
			'a[href], button, input:not([type="hidden"]), select, textarea'
		).find(available);
		if (control) {
			return { node: control };
		}
		const norm = (s) => s.replace(/\s+/g, ' ').trim();
		const paragraph = all(content, 'p').find(
			(n) =>
				available(n) &&
				norm(n.textContent) &&
				norm(n.textContent) !== norm(message)
		);
		return paragraph ? { node: paragraph } : null;
	}

	function pointerAction(target, message, explicitAction) {
		if (!detail(target, message)) {
			return explicitAction;
		}
		return {
			label: __('Show details', 'ran-booster'),
			onClick: () => {
				const current = detail(target, message);
				if (!current) {
					return;
				}
				const { node, disclosure } = current;
				if (disclosure) {
					if (node.matches('summary') && node.parentElement) {
						node.parentElement.open = true;
					} else if (node.getAttribute('aria-expanded') === 'false') {
						node.click();
					}
				}
				if (
					!node.matches(
						'a[href], button, input, select, textarea, summary, [role="button"]'
					)
				) {
					node.setAttribute('tabindex', '-1');
				}
				node.focus({ preventScroll: true });
				node.scrollIntoView?.({ block: 'nearest' });
			},
		};
	}

	/**
	 * Show one confirmed result in the single toast slot; newest result
	 * replaces any active toast cleanly while persistent errors stay inline.
	 *
	 * @param {string}                                            message                 Fixed Core feedback copy.
	 * @param {Object}                                            [options]               Presentation options.
	 * @param {'success'|'info'|'error'|'warning'}                [options.intent]        Visual/timer intent (default 'success').
	 * @param {string}                                            [options.id]            Stable deduplication key.
	 * @param {Element|null}                                      [options.target]        Connected inline notice for error/warning pointers.
	 * @param {{label:string,url?:string,onClick?:Function}|null} [options.action]        Optional same-origin link or click action.
	 * @param {boolean}                                           [options.standalone]    Allow warning toast without an inline target.
	 * @param {Element|null}                                      [options.returnControl] Preferred focus-return control on dismiss.
	 * @return {boolean} True when a toast was displayed; false so callers keep static fallback.
	 */
	function show(message, options = {}) {
		const {
			intent = 'success',
			target = null,
			action = null,
			standalone = false,
		} = options;
		const text = typeof message === 'string' ? message.trim() : '';
		const allowStandaloneWarning = standalone && intent === 'warning';
		if (
			!text ||
			!INTENTS.includes(intent) ||
			(!timed(intent) && !allowStandaloneWarning && !target?.isConnected)
		) {
			return false;
		}
		prune();
		const id = [options.id || '', intent, text].join('\u0000');
		if (state?.item?.id === id) {
			state.returnControl = options.returnControl || state.returnControl;
			state.item.remaining = DURATION;
			if (timed(intent) || allowStandaloneWarning) {
				speak(state.item);
			} else if (target) {
				state.item.target = target;
				state.item.notice = false;
				state.item.action = pointerAction(target, text, action);
				render();
			}
			if (state.item.timer) {
				arm(state.item);
			}
			return true;
		}
		if (!mount()) {
			return false;
		}
		if (state.item) {
			restoreFocus();
			window.clearTimeout(state.item.timer);
		}
		const item = {
			id,
			intent,
			message: text,
			remaining: DURATION,
			action:
				!timed(intent) && target
					? pointerAction(target, text, action)
					: action,
			target,
			standalone: allowStandaloneWarning,
		};
		state.returnControl = options.returnControl || state.returnControl;
		state.item = item;
		try {
			render();
		} catch {
			dispose();
			return false;
		}
		speak(item);
		arm(item);
		return true;
	}

	function present(node) {
		const notice = node.hasAttribute('data-ran-booster-ui-notice');
		const intent = node.getAttribute(
			notice ? 'data-ran-booster-ui-notice-intent' : 'data-intent'
		);
		const link = node.querySelector('a.ran-booster-feedback__activity');
		const text =
			(notice
				? node.getAttribute('data-feedback-summary') ||
					node.querySelector?.('.ran-wp-ui-notice__title')
						?.textContent ||
					node.querySelector?.(
						'[data-ran-booster-ui-notice-content] > p'
					)?.textContent
				: Array.from(node.childNodes)
						.filter((child) => child !== link)
						.map((child) => child.textContent)
						.join('')
			)?.trim() ?? '';
		const url = link ? safeActionUrl(link.href) : null;
		const label = link?.textContent?.trim() ?? '';
		const id = node.getAttribute('data-feedback-key');
		const target = notice && !timed(intent) ? node : null;
		if (
			show(text, {
				intent,
				id,
				target,
				action: url && label ? { label, url } : null,
				standalone:
					!notice &&
					node.getAttribute('data-feedback-standalone') === '1',
			})
		) {
			if (
				id === 'package_branch_check' ||
				id === 'package_branch_check_verified'
			) {
				branchCheckConsumed = true;
			}
			if (notice) {
				node.setAttribute(TAKEN, '');
				if (state?.item?.target === node) {
					state.item.notice = true;
				}
			} else {
				node.remove();
			}
			return 1;
		}
		if (timed(intent) && !node.hasAttribute(SPOKEN)) {
			node.setAttribute(SPOKEN, '');
			window.wp?.a11y?.speak?.(text, 'polite');
		}
		return 0;
	}

	function consume() {
		let taken = 0;
		let hasTimed = false;
		let hasFailure = false;
		const record = (node, intent) => {
			const shown = present(node);
			taken += shown;
			if (shown > 0) {
				hasTimed = hasTimed || timed(intent);
				hasFailure = hasFailure || !timed(intent);
			}
		};
		place();
		prune();
		document
			.querySelectorAll('[data-ran-booster-feedback]')
			.forEach((container) => {
				container
					.querySelectorAll('[data-feedback-key]')
					.forEach((item) =>
						record(item, item.getAttribute('data-intent'))
					);
				if (!container.querySelector('[data-feedback-key]')) {
					container.remove();
				}
			});
		document
			.querySelectorAll('[data-ran-booster-ui-notice][data-feedback-key]')
			.forEach((notice) => {
				if (
					!notice.hidden &&
					!notice.hasAttribute(TAKEN) &&
					!notice.closest?.(
						'[hidden], [inert], [aria-modal="true"], [role="dialog"], [role="alertdialog"]'
					)
				) {
					record(
						notice,
						notice.getAttribute('data-ran-booster-ui-notice-intent')
					);
				}
			});
		lastConsumeHasTimed = hasTimed;
		lastConsumeHasFailure = hasFailure;
		return taken;
	}

	function cleanResultUrl() {
		try {
			const url = new URL(window.location.href);
			const keepBranch =
				url.searchParams.has('ran_booster_result') ||
				branchCheckConsumed;
			const keys = Array.from(url.searchParams.keys()).filter(
				(key) =>
					RESULT_ARGUMENT.test(key) ||
					(keepBranch && SAVE_BRANCH_CHECK_ARGUMENT.test(key))
			);
			if (keys.length) {
				keys.forEach((key) => url.searchParams.delete(key));
				window.history.replaceState(window.history.state, '', url);
			}
		} catch {
			// Leave the address unchanged.
		}
	}

	function consumeLoaded() {
		let taken = 0;
		try {
			taken = consume();
		} finally {
			document.body?.classList?.add?.(READY_CLASS);
		}
		if (taken > 0) {
			if (
				new URL(window.location.href).searchParams
					.get('ran_booster_interaction_operation')
					?.startsWith('core:')
			) {
				document
					.querySelector('[data-ran-booster-provider-profile-focus]')
					?.focus({ preventScroll: true });
			}
			if (lastConsumeHasTimed && !lastConsumeHasFailure) {
				cleanResultUrl();
			}
		}
	}

	Object.defineProperty(window, 'ranBoosterFeedback', {
		value: Object.freeze({ show, consume, cleanResultUrl }),
	});

	if (typeof window.wp?.domReady === 'function') {
		window.wp.domReady(consumeLoaded);
	} else if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', consumeLoaded, {
			once: true,
		});
	} else {
		consumeLoaded();
	}
	document.addEventListener('htmx:afterSwap', consume);
	window.addEventListener('pagehide', dispose);
	document.addEventListener('htmx:historyRestore', dispose);
	document.addEventListener('htmx:historyItemCreated', (event) => {
		const item = event.detail.item;
		const snapshot = document.createElement('template');
		snapshot.innerHTML = item.content;
		snapshot.content
			.querySelectorAll('.ran-booster-snackbar-host')
			.forEach((host) => host.remove());
		item.content = snapshot.innerHTML;
	});
})();
