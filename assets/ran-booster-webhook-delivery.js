/**
 * Webhook management signed-delivery HTMX polling coordination, result settlement,
 * feedback presentation, and field-error wiring via window.ranBoosterNotice for
 * #repository-webhook-management-form.
 * Owns `[data-ran-booster-poll="webhook-delivery"]` and `[data-ran-booster-webhook-result]` notices.
 */
(function () {
	'use strict';

	const SECTION = '.ran-booster-repository-webhook-section';
	const POLL_SEL = '[data-ran-booster-poll="webhook-delivery"]';
	const SETTLED = 'data-ran-booster-webhook-result';
	const TAKEN = 'data-ran-booster-feedback-taken';
	const SPOKEN = 'data-ran-booster-feedback-spoken';
	const FORM_ID = 'repository-webhook-management-form';
	const CRED_ID = 'repository-webhook-management-saved-credential';
	const PROF_ID = 'repository-webhook-management-webhook-profile';
	const STRIP_ATTRS = [
		'data-ran-booster-poll',
		'hx-get',
		'hx-trigger',
		'hx-target',
		'hx-select',
		'hx-vals',
		'hx-swap',
		'hx-sync',
	];
	const fallbacks = new WeakMap();
	const norm = (v) =>
		typeof v === 'string' ? v.replace(/\s+/g, ' ').trim() : '';
	const noticeApi = () => window.ranBoosterNotice;
	const findAll = (root, sel) =>
		root?.matches?.(sel)
			? [root]
			: Array.from(root?.querySelectorAll?.(sel) || []);

	function noticeSummary(node) {
		const explicit = norm(node?.getAttribute?.('data-feedback-summary'));
		if (explicit) {
			return explicit;
		}
		const content = node?.querySelector?.(
			'[data-ran-booster-ui-notice-content]'
		);
		return (
			norm(content?.querySelector?.('p')?.textContent) ||
			norm(content?.textContent)
		);
	}

	function noticeAnnouncement(node) {
		const content = node?.querySelector?.(
			'[data-ran-booster-ui-notice-content]'
		);
		const lines = Array.from(content?.querySelectorAll?.('p') || [])
			.map((p) => norm(p.textContent))
			.filter(Boolean);
		return lines.length ? lines.join(' ') : noticeSummary(node);
	}

	function focusNotice(node) {
		node?.setAttribute?.('tabindex', '-1');
		node?.focus?.({ preventScroll: true });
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
		noticeApi()?.setIntent?.(notice, 'info');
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
		const op =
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
			noticeApi()?.setIntent?.(notice, saved.intent);
		}
		const settled = container.cloneNode?.(true) || container;
		STRIP_ATTRS.forEach((attr) => settled.removeAttribute?.(attr));
		if (settled !== container) {
			container.replaceWith?.(settled);
		}
		const settledNotice = settled.querySelector?.(
			'[data-ran-booster-ui-notice]'
		);
		if (settledNotice) {
			settledNotice.setAttribute?.(SETTLED, op);
			settle(settledNotice, true, true);
		}
	}

	function settle(notice, fromSwap, fromPoll = false) {
		if (!notice || !notice.hasAttribute?.(SETTLED)) {
			return;
		}
		const op = notice.getAttribute(SETTLED) || 'upsert';
		notice.removeAttribute(SETTLED);
		const status = (notice.closest?.(SECTION) || document).querySelector?.(
			'[data-ran-booster-submit-busy-status]'
		);
		if (status) {
			status.textContent = '';
		}
		const doc = notice.ownerDocument || document;
		const intent =
			notice.getAttribute('data-ran-booster-ui-notice-intent') || 'error';
		const id =
			notice.getAttribute('data-feedback-key') ||
			`repository-webhook-management:${op}`;
		const timed = intent === 'success' || intent === 'info';
		const message = noticeSummary(notice);
		let shown = notice.hasAttribute?.(TAKEN) === true;
		if (!shown && message) {
			shown =
				window.ranBoosterFeedback?.show(message, {
					intent,
					id,
					...(timed ? {} : { target: notice }),
				}) === true;
			if (shown) {
				notice.setAttribute?.(TAKEN, '');
			}
		}
		if (fromPoll && shown) {
			window.ranBoosterFeedback?.cleanResultUrl?.();
		}
		const active = doc.activeElement;
		const focusLost =
			!active ||
			(doc.body && active === doc.body) ||
			active.isConnected === false;
		if (
			focusLost ||
			(!fromPoll &&
				fromSwap &&
				notice.closest?.(SECTION)?.contains?.(active))
		) {
			focusNotice(notice);
		}
		const spoken = noticeAnnouncement(notice);
		if (spoken && (!timed || (!shown && !notice.hasAttribute?.(SPOKEN)))) {
			const politeness =
				op === 'validate' || intent !== 'error'
					? 'polite'
					: 'assertive';
			window.ranBoosterAnnounce?.(spoken, politeness, notice);
		}
	}

	function validateWebhookForm(event) {
		const form = event.target;
		if (
			form?.id !== FORM_ID ||
			event.submitter?.formNoValidate ||
			event.submitter?.hasAttribute?.('formnovalidate')
		) {
			return;
		}
		const op =
			event.submitter?.value ??
			event.submitter?.getAttribute?.('value') ??
			'';
		const cred = form.querySelector?.(`#${CRED_ID}`);
		const prof = form.querySelector?.(`#${PROF_ID}`);
		const blank = (el) =>
			Boolean(el && !el.disabled && (el.value || '').trim() === '');
		const invalid = [];
		if (blank(cred)) {
			noticeApi()?.setFieldError?.(
				cred,
				cred.getAttribute('data-error-message') || ''
			);
			invalid.push(cred);
		}
		if (op === 'upsert' && blank(prof)) {
			noticeApi()?.setFieldError?.(
				prof,
				prof.getAttribute('data-error-message') || ''
			);
			invalid.push(prof);
		} else if (op !== 'upsert' && prof) {
			noticeApi()?.clearFieldError?.(prof, { onlyIfInvalid: true });
		}
		if (!invalid.length) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation?.();
		invalid[0].focus?.();
	}

	function scan(root, fromSwap = false, fromPoll = false) {
		const invalid = [CRED_ID, PROF_ID]
			.map((id) => findAll(root, `#${id}[aria-invalid="true"]`)[0])
			.find(Boolean);
		if (invalid) {
			const doc = invalid.ownerDocument || document;
			if (
				fromSwap ||
				!doc.activeElement ||
				(doc.body && doc.activeElement === doc.body)
			) {
				invalid.focus?.();
			}
		}
		const pollers = findAll(root, POLL_SEL);
		if (pollers.length) {
			activatePoll(pollers[pollers.length - 1], fromSwap);
			return;
		}
		const settled = findAll(root, `[${SETTLED}]`);
		if (settled.length) {
			settle(settled[settled.length - 1], fromSwap, fromPoll);
		}
	}

	// Visibility gating without HTMX allowEval expressions.
	document.addEventListener('htmx:beforeRequest', (event) => {
		if (
			event.detail?.elt?.getAttribute?.('data-ran-booster-poll') ===
				'webhook-delivery' &&
			document.visibilityState !== 'visible'
		) {
			event.preventDefault();
		}
	});
	document.addEventListener('visibilitychange', () => {
		if (document.visibilityState === 'visible') {
			document
				.querySelectorAll?.(POLL_SEL)
				?.forEach((elt) =>
					window.htmx?.trigger?.(elt, 'ran-booster:poll-refresh')
				);
		}
	});
	const handlePollError = (event) => {
		const elt = event.detail?.elt;
		if (
			elt?.getAttribute?.('data-ran-booster-poll') === 'webhook-delivery'
		) {
			settleOnPollError(elt);
		}
	};
	document.addEventListener('htmx:responseError', handlePollError);
	document.addEventListener('htmx:sendError', handlePollError);
	document.addEventListener('submit', validateWebhookForm, true);
	document.addEventListener('change', (event) => {
		if (event.target?.id === CRED_ID || event.target?.id === PROF_ID) {
			noticeApi()?.clearFieldError?.(event.target, {
				onlyIfInvalid: true,
			});
		}
	});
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
