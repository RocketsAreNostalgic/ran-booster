/**
 * Webhook management signed-delivery polling, result settlement, feedback pointer
 * presentation, and client-side validation for #repository-webhook-management-form.
 * Owns `[data-ran-booster-webhook-delivery-poll]` and `[data-ran-booster-webhook-result]` notices.
 */
(function () {
	'use strict';

	// After a Set up or Validate whose ping was sent, the webhook
	// result checks back for the signed delivery: a few reads of the stored
	// record over about ten seconds, timed from when listening starts, so a
	// hidden tab never restarts the window. While it listens, a waiting copy
	// stands in for the server's notice, which is kept untouched. A confirmed
	// record brings one render of the panel's own page, which swaps in every
	// part showing this webhook's state. Otherwise the server's notice
	// returns as it was rendered. Only one result listens at a time.
	const CHECKS = [1000, 2000, 3000, 5000, 7000, 10000];
	const END = CHECKS[CHECKS.length - 1];
	// The waiting state's one intent.
	const WAITING_INTENT = 'info';
	const SECTION = '.ran-booster-repository-webhook-section';
	const RESULT =
		SECTION + ' .ran-booster-repository-webhook-management__result';
	// The badge heading, the state line, the result and the sidebar summary.
	const PARTS = [
		SECTION + ' #ran-booster-repository-webhook-automation-heading',
		SECTION + ' [data-ran-booster-repository-webhook-state]',
		RESULT,
		'[data-ran-booster-repository-summary]',
	];
	const LISTEN = 'data-ran-booster-webhook-listen';
	const SETTLED = 'data-ran-booster-webhook-result';
	const TAKEN = 'data-ran-booster-feedback-taken';
	const SPOKEN = 'data-ran-booster-feedback-spoken';
	let active = null;
	let confirmingSwap = false;

	function normalize(value) {
		return typeof value === 'string'
			? value.replace(/\s+/g, ' ').trim()
			: '';
	}

	function summary(node) {
		const explicit = normalize(
			node?.getAttribute?.('data-feedback-summary')
		);
		if (explicit) {
			return explicit;
		}
		const content = node?.querySelector?.(
			'[data-ran-booster-ui-notice-content]'
		);
		const first = normalize(content?.querySelector?.('p')?.textContent);
		return first || normalize(content?.textContent);
	}

	function announcement(node) {
		const content = node?.querySelector?.(
			'[data-ran-booster-ui-notice-content]'
		);
		const paragraphs = Array.from(content?.querySelectorAll?.('p') || [])
			.map((paragraph) => normalize(paragraph.textContent))
			.filter(Boolean);
		if (paragraphs.length) {
			return paragraphs.join(' ');
		}
		return summary(node);
	}

	function clearBusyStatus(node) {
		const status = (node?.closest?.(SECTION) || document).querySelector?.(
			'[data-ran-booster-submit-busy-status]'
		);
		if (status) {
			status.textContent = '';
		}
	}

	function focusNotice(notice) {
		if (!notice) {
			return;
		}
		notice.setAttribute?.('tabindex', '-1');
		notice.focus?.({ preventScroll: true });
	}

	function politenessFor(notice, intent, explicitOperation = '') {
		const operation =
			explicitOperation ||
			notice?.getAttribute?.('data-ran-booster-webhook-result') ||
			notice?.getAttribute?.('data-ran-booster-webhook-operation') ||
			'';
		if (operation === 'validate' || intent !== 'error') {
			return 'polite';
		}
		return 'assertive';
	}

	function presentFeedback(notice, intent, id, options = {}) {
		if (!notice) {
			return false;
		}
		const message = summary(notice);
		let shown = notice.hasAttribute?.(TAKEN) === true;
		if (!shown && message) {
			shown =
				window.ranBoosterFeedback?.show(message, {
					intent,
					id,
					...options,
				}) === true;
			if (shown) {
				notice.setAttribute?.(TAKEN, '');
			}
		}
		return shown;
	}

	// Ends listening and puts the pending sentence back. A settled warning
	// gets the feedback host's pointer, which is silent, so it is announced
	// here, once.
	function stop(state, settled) {
		if (state.stopped) {
			return;
		}
		state.stopped = true;
		window.clearTimeout(state.timer);
		if (active === state) {
			active = null;
		}
		const doc = state.waiting.ownerDocument || document;
		const shouldFocus =
			settled &&
			(state.waiting.contains?.(doc.activeElement) ||
				doc.activeElement === state.waiting ||
				(doc.body && doc.activeElement === doc.body));
		if (state.waiting.isConnected) {
			state.waiting.replaceWith(state.notice);
		}
		if (!settled || !state.notice.isConnected) {
			return;
		}
		clearBusyStatus(state.notice);
		const intent = state.notice.getAttribute(
			'data-ran-booster-ui-notice-intent'
		);
		const id =
			state.notice.getAttribute('data-feedback-key') ||
			'repository-webhook-management:delivery';
		if (
			presentFeedback(state.notice, intent, id, { target: state.notice })
		) {
			window.ranBoosterFeedback?.cleanResultUrl?.();
		}
		if (shouldFocus) {
			focusNotice(state.notice);
		}
		window.ranBoosterAnnounce?.(
			announcement(state.notice),
			politenessFor(state.notice, intent),
			state.notice
		);
	}

	async function confirm(state) {
		let page = null;
		try {
			const response = await window.fetch(state.settleUrl, {
				credentials: 'same-origin',
			});
			if (!response.ok) {
				throw new Error('Webhook panel unavailable.');
			}
			page = new window.DOMParser().parseFromString(
				await response.text(),
				'text/html'
			);
		} catch {
			stop(state, true);
			return;
		}
		if (state.stopped) {
			return;
		}
		const doc = state.waiting.ownerDocument;
		// A part absent from both pages, such as a history card a screen lacks, is skipped.
		const swaps = PARTS.map((part) => [
			doc.querySelector(part),
			page.querySelector(part),
		]).filter(([current, next]) => current || next);
		if (
			typeof window.htmx?.swap !== 'function' ||
			swaps.some(([current, next]) => !current || !next)
		) {
			stop(state, true);
			return;
		}
		state.stopped = true;
		active = null;
		const focused = swaps.some(([current]) =>
			current.contains(doc.activeElement)
		);
		confirmingSwap = true;
		try {
			swaps.forEach(([current, next]) =>
				window.htmx.swap(current, next.outerHTML, {
					swapStyle: 'outerHTML',
					swapDelay: 0,
					settleDelay: 0,
					transition: false,
					ignoreTitle: true,
				})
			);
		} finally {
			confirmingSwap = false;
		}
		const result = doc.querySelector(
			RESULT + ' [data-ran-booster-ui-notice]'
		);
		if (result) {
			result.removeAttribute?.(SETTLED);
		}
		clearBusyStatus(result);
		const intent =
			result?.getAttribute?.('data-ran-booster-ui-notice-intent') ||
			'success';
		const id =
			result?.getAttribute?.('data-feedback-key') ||
			'repository-webhook-management:delivery';
		const shown = presentFeedback(result, intent, id);
		if (shown) {
			window.ranBoosterFeedback?.cleanResultUrl?.();
		}
		// Focus inside a replaced part moves to the result without scrolling.
		// A shown success toast announces politely through SnackbarList, so
		// fall back to ranBoosterAnnounce only when no toast was shown.
		if (
			result &&
			(focused || (doc.body && doc.activeElement === doc.body))
		) {
			focusNotice(result);
		}
		if (
			result &&
			!shown &&
			!focused &&
			result.hasAttribute?.(SPOKEN) !== true
		) {
			window.ranBoosterAnnounce?.(
				announcement(result),
				politenessFor(result, intent),
				result
			);
		}
	}

	async function check(state) {
		if (state.stopped) {
			return;
		}
		if (!state.waiting.isConnected) {
			stop(state, false);
			return;
		}
		let delivered = false;
		try {
			const response = await window.fetch(state.statusUrl, {
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			});
			const payload = await response.json();
			if (!response.ok || payload?.success !== true) {
				throw new Error('Webhook delivery status unavailable.');
			}
			delivered = payload.data?.delivered === true;
		} catch {
			stop(state, true);
			return;
		}
		if (state.stopped) {
			return;
		}
		if (delivered) {
			await confirm(state);
		} else if (
			++state.index < CHECKS.length &&
			Date.now() < state.start + END
		) {
			schedule(state);
		} else {
			stop(state, true);
		}
	}

	function schedule(state) {
		// A check a hidden tab held back skips the slots it missed, and one
		// held past the window is the last, so a hidden tab costs at most one
		// late read.
		while (
			state.index < CHECKS.length - 1 &&
			state.start + CHECKS[state.index] <= Date.now()
		) {
			state.index++;
		}
		state.timer = window.setTimeout(
			() => check(state),
			Math.max(0, state.start + CHECKS[state.index] - Date.now())
		);
	}

	function listen(notice, fromSwap) {
		const statusUrl = notice.getAttribute(LISTEN);
		const settleUrl = notice.getAttribute(
			'data-ran-booster-webhook-settle'
		);
		const label = notice.getAttribute(
			'data-ran-booster-webhook-listen-label'
		);
		// The marker goes now, so a saved or restored page never listens again.
		notice.removeAttribute(LISTEN);
		const waiting = notice.cloneNode(true);
		const target = waiting.querySelector(
			'[data-ran-booster-webhook-listen-text]'
		);
		if (!target || !statusUrl || !settleUrl || !label) {
			return;
		}
		if (active) {
			stop(active, false);
		}
		target.textContent = label;
		window.ranBoosterNotice?.setIntent(waiting, WAITING_INTENT);
		notice.replaceWith(waiting);
		const doc = waiting.ownerDocument || document;
		if (
			fromSwap &&
			(!doc.activeElement || doc.activeElement === doc.body)
		) {
			focusNotice(waiting);
		}
		active = {
			notice,
			waiting,
			statusUrl,
			settleUrl,
			start: Date.now(),
			index: 0,
			stopped: false,
			timer: 0,
		};
		schedule(active);
	}

	function settle(notice, fromSwap) {
		if (!notice || !notice.hasAttribute?.(SETTLED)) {
			return;
		}
		const operation = notice.getAttribute(SETTLED) || 'upsert';
		notice.removeAttribute(SETTLED);
		clearBusyStatus(notice);
		const doc = notice.ownerDocument || document;
		const intent =
			notice.getAttribute('data-ran-booster-ui-notice-intent') || 'error';
		const id =
			notice.getAttribute('data-feedback-key') ||
			'repository-webhook-management:' + operation;
		const timed = intent === 'success' || intent === 'info';
		const shown = presentFeedback(
			notice,
			intent,
			id,
			timed ? {} : { target: notice }
		);
		const activeElement = doc.activeElement;
		const canMoveFocus =
			!activeElement ||
			(doc.body && activeElement === doc.body) ||
			activeElement.isConnected === false ||
			(fromSwap &&
				notice.closest?.(SECTION)?.contains?.(activeElement) === true);
		if (canMoveFocus) {
			focusNotice(notice);
		}
		const spokenText = announcement(notice);
		if (
			spokenText &&
			(!timed || (!shown && notice.hasAttribute?.(SPOKEN) !== true))
		) {
			window.ranBoosterAnnounce?.(
				spokenText,
				politenessFor(notice, intent, operation),
				notice
			);
		}
	}

	const FORM_ID = 'repository-webhook-management-form';
	const CREDENTIAL_SELECT_ID =
		'repository-webhook-management-saved-credential';
	const WEBHOOK_PROFILE_SELECT_ID =
		'repository-webhook-management-webhook-profile';

	function selectErrorIndicator(select) {
		const id = select?.getAttribute?.('data-error-target');
		if (!id) {
			return null;
		}
		const doc = select.ownerDocument || document;
		return doc.getElementById?.(id) || null;
	}

	function setSelectFieldError(select, message) {
		const indicator = selectErrorIndicator(select);
		if (!select || !indicator) {
			return;
		}
		const text = indicator.querySelector?.('span');
		if (text) {
			text.textContent = message;
		} else {
			indicator.textContent = message;
		}
		indicator.hidden = false;
		select.setAttribute('aria-invalid', 'true');
		const existing = (select.getAttribute('aria-describedby') || '')
			.split(/\s+/)
			.filter(Boolean);
		if (indicator.id && !existing.includes(indicator.id)) {
			select.setAttribute(
				'aria-describedby',
				[indicator.id, ...existing].join(' ')
			);
		}
	}

	function clearSelectFieldError(select) {
		if (!select || select.getAttribute?.('aria-invalid') !== 'true') {
			return;
		}
		select.removeAttribute?.('aria-invalid');
		const indicator = selectErrorIndicator(select);
		if (!indicator) {
			return;
		}
		const remaining = (select.getAttribute('aria-describedby') || '')
			.split(/\s+/)
			.filter((token) => token && token !== indicator.id);
		if (remaining.length) {
			select.setAttribute('aria-describedby', remaining.join(' '));
		} else {
			select.removeAttribute?.('aria-describedby');
		}
		const text = indicator.querySelector?.('span');
		if (text) {
			text.textContent = '';
		}
		indicator.hidden = true;
	}

	function isBlankEnabledSelect(select) {
		return Boolean(
			select && !select.disabled && (select.value || '').trim() === ''
		);
	}

	function validateWebhookForm(event) {
		const form = event.target;
		if (form?.id !== FORM_ID) {
			return;
		}
		if (
			event.submitter?.formNoValidate ||
			event.submitter?.hasAttribute?.('formnovalidate')
		) {
			return;
		}
		const operation =
			event.submitter?.value ??
			event.submitter?.getAttribute?.('value') ??
			'';
		const credentialSelect = form.querySelector?.(
			'#' + CREDENTIAL_SELECT_ID
		);
		const profileSelect = form.querySelector?.(
			'#' + WEBHOOK_PROFILE_SELECT_ID
		);
		const invalidSelects = [];
		if (isBlankEnabledSelect(credentialSelect)) {
			setSelectFieldError(
				credentialSelect,
				credentialSelect.getAttribute('data-error-message') || ''
			);
			invalidSelects.push(credentialSelect);
		}
		if (operation === 'upsert') {
			if (isBlankEnabledSelect(profileSelect)) {
				setSelectFieldError(
					profileSelect,
					profileSelect.getAttribute('data-error-message') || ''
				);
				invalidSelects.push(profileSelect);
			}
		} else if (profileSelect) {
			clearSelectFieldError(profileSelect);
		}
		if (!invalidSelects.length) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation?.();
		invalidSelects[0].focus?.();
	}

	function findInvalidField(root, id) {
		const selector = '#' + id + '[aria-invalid="true"]';
		return root?.matches?.(selector)
			? root
			: root?.querySelector?.(selector) || null;
	}

	function focusInvalidField(root, fromSwap) {
		const select =
			findInvalidField(root, CREDENTIAL_SELECT_ID) ||
			findInvalidField(root, WEBHOOK_PROFILE_SELECT_ID);
		if (!select) {
			return;
		}
		const doc = select.ownerDocument || document;
		if (
			fromSwap ||
			!doc.activeElement ||
			(doc.body && doc.activeElement === doc.body)
		) {
			select.focus?.();
		}
	}

	function scan(root, fromSwap = false) {
		if (confirmingSwap) {
			return;
		}
		focusInvalidField(root, fromSwap);
		const found = root?.matches?.('[' + LISTEN + ']')
			? [root]
			: Array.from(root?.querySelectorAll?.('[' + LISTEN + ']') || []);
		// Only the newest result listens.
		if (found.length) {
			listen(found[found.length - 1], fromSwap);
			return;
		}
		const settled = root?.matches?.('[' + SETTLED + ']')
			? [root]
			: Array.from(root?.querySelectorAll?.('[' + SETTLED + ']') || []);
		if (settled.length) {
			settle(settled[settled.length - 1], fromSwap);
		}
	}

	function leave() {
		if (active) {
			stop(active, false);
		}
	}

	document.addEventListener('submit', validateWebhookForm, true);
	document.addEventListener('change', (event) => {
		if (
			event.target?.id === CREDENTIAL_SELECT_ID ||
			event.target?.id === WEBHOOK_PROFILE_SELECT_ID
		) {
			clearSelectFieldError(event.target);
		}
	});
	// htmx paints a swap before it settles and fires htmx:load, so a result
	// is claimed as soon as it is swapped in, before the server's warning
	// style can be painted. For outerHTML swaps, detail.target is the
	// detached node and detail.elt is the inserted replacement.
	document.addEventListener('htmx:afterSwap', (event) =>
		scan(event.detail?.elt || event.detail?.target || document, true)
	);
	document.addEventListener('htmx:load', (event) =>
		scan(event.detail?.elt, true)
	);
	document.addEventListener('htmx:beforeCleanupElement', (event) => {
		if (active && event.detail?.elt?.contains?.(active.waiting)) {
			stop(active, false);
		}
	});
	document.addEventListener('htmx:beforeHistorySave', leave);
	window.addEventListener('pagehide', leave);
	// The script prints in the footer, after the panel, so a loaded page is
	// claimed at once rather than after the rest of the page has parsed.
	scan(document);
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', () => scan(document), {
			once: true,
		});
	}
})();
