/**
 * Webhook management signed-delivery HTMX polling coordination, result settlement,
 * feedback presentation, and client-side validation for #repository-webhook-management-form.
 * Owns `[data-ran-booster-poll="webhook-delivery"]` and `[data-ran-booster-webhook-result]` notices.
 */
(function () {
	'use strict';

	const WAITING_INTENT = 'info';
	const SECTION = '.ran-booster-repository-webhook-section';
	const POLL_SELECTOR = '[data-ran-booster-poll="webhook-delivery"]';
	const SETTLED = 'data-ran-booster-webhook-result';
	const TAKEN = 'data-ran-booster-feedback-taken';
	const SPOKEN = 'data-ran-booster-feedback-spoken';
	const fallbacks = new WeakMap();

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
			notice?.getAttribute?.(SETTLED) ||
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

	function activatePoll(container, fromSwap) {
		if (!container || fallbacks.has(container)) {
			return;
		}
		const label = container.getAttribute?.(
			'data-ran-booster-webhook-listen-label'
		);
		const notice = container.querySelector?.(
			'[data-ran-booster-ui-notice]'
		);
		const target = notice?.querySelector?.(
			'[data-ran-booster-webhook-listen-text]'
		);
		if (!label || !notice || !target) {
			return;
		}
		fallbacks.set(container, {
			intent:
				notice.getAttribute?.('data-ran-booster-ui-notice-intent') ||
				'warning',
			text: target.textContent || '',
		});
		target.textContent = label;
		window.ranBoosterNotice?.setIntent(notice, WAITING_INTENT);
		const doc = notice.ownerDocument || document;
		if (
			fromSwap &&
			(!doc.activeElement || doc.activeElement === doc.body)
		) {
			focusNotice(notice);
		}
	}

	function settleOnPollError(container) {
		const saved = fallbacks.get(container);
		fallbacks.delete(container);
		const operation =
			container.getAttribute?.('data-ran-booster-webhook-operation') ||
			'upsert';
		const notice = container.querySelector?.(
			'[data-ran-booster-ui-notice]'
		);
		const target = notice?.querySelector?.(
			'[data-ran-booster-webhook-listen-text]'
		);
		if (saved && target) {
			target.textContent = saved.text;
		}
		if (saved && notice) {
			window.ranBoosterNotice?.setIntent(notice, saved.intent);
		}
		const settledContainer = container.cloneNode?.(true) || container;
		[
			'data-ran-booster-poll',
			'hx-get',
			'hx-trigger',
			'hx-target',
			'hx-select',
			'hx-vals',
			'hx-swap',
			'hx-sync',
		].forEach((attr) => settledContainer.removeAttribute?.(attr));
		if (settledContainer !== container) {
			container.replaceWith?.(settledContainer);
		}
		const settledNotice = settledContainer.querySelector?.(
			'[data-ran-booster-ui-notice]'
		);
		if (settledNotice) {
			settledNotice.setAttribute?.(SETTLED, operation);
			settle(settledNotice, true, true);
		}
	}

	function settle(notice, fromSwap, fromPoll = false) {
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
		if (fromPoll && shown) {
			window.ranBoosterFeedback?.cleanResultUrl?.();
		}
		const activeElement = doc.activeElement;
		const focusLost =
			!activeElement ||
			(doc.body && activeElement === doc.body) ||
			activeElement.isConnected === false;
		const canMoveFocus =
			focusLost ||
			(!fromPoll &&
				fromSwap &&
				notice.closest?.(SECTION)?.contains?.(activeElement) === true);
		if (canMoveFocus) {
			focusNotice(notice);
		}
		const spokenText = announcement(notice);
		// A shown timed toast announces politely through the shared feedback host;
		// fall back to ranBoosterAnnounce only when no timed toast was shown.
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

	function scan(root, fromSwap = false, fromPoll = false) {
		focusInvalidField(root, fromSwap);
		const pollers = root?.matches?.(POLL_SELECTOR)
			? [root]
			: Array.from(root?.querySelectorAll?.(POLL_SELECTOR) || []);
		if (pollers.length) {
			activatePoll(pollers[pollers.length - 1], fromSwap);
			return;
		}
		const settled = root?.matches?.('[' + SETTLED + ']')
			? [root]
			: Array.from(root?.querySelectorAll?.('[' + SETTLED + ']') || []);
		if (settled.length) {
			settle(settled[settled.length - 1], fromSwap, fromPoll);
		}
	}

	// Visibility gating without HTMX allowEval expressions.
	document.addEventListener('htmx:beforeRequest', (event) => {
		const elt = event.detail?.elt;
		if (
			elt?.getAttribute?.('data-ran-booster-poll') !== 'webhook-delivery'
		) {
			return;
		}
		if (document.visibilityState !== 'visible') {
			event.preventDefault();
		}
	});

	document.addEventListener('visibilitychange', () => {
		if (document.visibilityState !== 'visible') {
			return;
		}
		document.querySelectorAll?.(POLL_SELECTOR)?.forEach((elt) => {
			window.htmx?.trigger?.(elt, 'ran-booster:poll-refresh');
		});
	});

	function handlePollError(event) {
		const elt = event.detail?.elt;
		if (
			elt?.getAttribute?.('data-ran-booster-poll') !== 'webhook-delivery'
		) {
			return;
		}
		settleOnPollError(elt);
	}

	document.addEventListener('htmx:responseError', handlePollError);
	document.addEventListener('htmx:sendError', handlePollError);
	document.addEventListener('submit', validateWebhookForm, true);
	document.addEventListener('change', (event) => {
		if (
			event.target?.id === CREDENTIAL_SELECT_ID ||
			event.target?.id === WEBHOOK_PROFILE_SELECT_ID
		) {
			clearSelectFieldError(event.target);
		}
	});
	// htmx paints a swap before it settles and fires htmx:load, so a polling
	// or settled result is claimed immediately on swap.
	document.addEventListener('htmx:afterSwap', (event) => {
		const fromPoll =
			event.detail?.requestConfig?.elt?.getAttribute?.(
				'data-ran-booster-poll'
			) === 'webhook-delivery';
		scan(
			event.detail?.elt || event.detail?.target || document,
			true,
			fromPoll
		);
	});
	document.addEventListener('htmx:load', (event) =>
		scan(event.detail?.elt, true)
	);
	scan(document);
	if (document.readyState === 'loading') {
		window.wp.domReady(() => scan(document));
	}
})();
