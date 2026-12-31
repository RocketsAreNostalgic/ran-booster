/**
 * General Settings instant toggles (HTMX optimistic flip with error revert),
 * numeric/storage validation via ranBoosterNotice, and disclosure/focus preservation.
 * Owns `[data-ran-booster-settings-scope]` and `[data-ran-booster-storage-reset-form]`.
 */
(() => {
	if (window.ranBoosterSettingsInitialized) {
		return;
	}
	window.ranBoosterSettingsInitialized = true;

	const SCOPE = '[data-ran-booster-settings-scope]';
	const CARD = '[data-ran-booster-ui-disclosure="settings-card"]';
	const CONFIG = '[data-ran-booster-ui-disclosure="settings-configuration"]';
	const ERROR = '[data-ran-booster-admin-mutation-error]';
	const PRIMARY = '[data-ran-booster-ui-notice-primary]';
	const SUMMARY_ONLY = 'data-ran-booster-field-summary-only';
	const SWITCH_HOST = '[data-ran-booster-ui-switch="general-preference"]';
	const INVALID_NUM =
		'input[type="number"][aria-invalid="true"]:not(:disabled)';
	const __ = window.wp?.i18n?.__ || ((m) => m);
	const REJECTED_MSG = __(
		'The request was rejected. Review the page and try again.',
		'ran-booster'
	);
	const NO_REPLY_MSG = __(
		"Booster didn't get a reply, so this may have finished. Reload the page to check.",
		'ran-booster'
	);
	const LEAVE_MSG = __(
		'Leave Settings with unsaved or unconfirmed changes?',
		'ran-booster'
	);
	const on = (t, ev, fn, cap) => t.addEventListener(ev, fn, cap);
	const q = (r, s) => r?.querySelector?.(s) || null;
	const qa = (r, s) => [...(r?.querySelectorAll?.(s) || [])];
	const attr = (el, k) => el?.getAttribute?.(k) || '';
	const has = (el, k) => Boolean(el?.hasAttribute?.(k));
	const noticeApi = () => window.ranBoosterNotice;
	const discApi = () => window.ranBoosterDisclosure;
	const scopeForm = (el) => el?.closest?.(SCOPE) || null;
	const toggleOf = (f) => q(f, 'input[role="switch"]');
	const isConfirmed = (f) => f?.dataset?.ranBoosterConfirmed === '1';
	const configId = (h) =>
		attr(h, 'data-ran-booster-configuration-id') ||
		q(h, 'details[id]')?.id ||
		'';
	const focusIfIdle = (el) => {
		const doc = el?.ownerDocument || document;
		if (!doc.activeElement || doc.activeElement === doc.body) {
			el?.focus?.();
		}
	};
	const numericDirty = (f) =>
		f?.dataset?.ranBoosterSettingsScope === 'numeric' &&
		JSON.stringify(
			[...new FormData(f)].filter(([n]) =>
				n.startsWith('ran_booster[preferences][')
			)
		) !== (f.dataset.ranBoosterBaseline || '');

	const swapState = new WeakMap();
	const desiredToggle = new Map();
	const suppressErrorDrain = new WeakSet();
	let nativeSubmitting = null;

	// Open collapsed settings cards so errors, invalid fields, or hash targets stay visible.
	const reveal = (el, includeSelf = false) => {
		let opened = false;
		let host = el?.closest?.(CARD);
		if (!includeSelf && host === el) {
			host = null;
		}
		for (; host; host = host.parentElement?.closest?.(CARD)) {
			const api = discApi();
			if (!api?.isOpen?.(host) && api?.setOpen?.(host, true)) {
				opened = true;
			}
		}
		return opened;
	};

	const syncToggle = (form, active) => {
		const badge = q(form, '[data-ran-booster-toggle-status]');
		if (badge) {
			window.ranBoosterBadge?.update(
				badge,
				active
					? __('Active', 'ran-booster')
					: __('Inactive', 'ran-booster'),
				active ? 'stable' : 'draft'
			);
		}
		const retry = q(form, '[data-ran-booster-toggle-save]');
		if (retry) {
			retry.hidden = Boolean(window.htmx);
		}
		toggleOf(form)?.dispatchEvent?.(
			new CustomEvent('ran-booster:ui-switch-update', { bubbles: true })
		);
	};

	const syncNumeric = (form, saving = false, announce = true) => {
		const dirty = saving || numericDirty(form);
		form.classList.toggle('ran-booster-settings--pending', dirty);
		const status = q(form, '[data-ran-booster-unsaved]');
		let msg = __('No pending numeric changes.', 'ran-booster');
		if (saving) {
			msg = __('Saving…', 'ran-booster');
		} else if (dirty) {
			msg = __('Unsaved numeric changes.', 'ran-booster');
		}
		if (status && status.textContent !== msg) {
			status.textContent = msg;
			if (announce) {
				window.ranBoosterAnnounce(msg);
			}
		}
	};

	const syncForms = () =>
		qa(document, SCOPE).forEach((f) =>
			toggleOf(f)
				? syncToggle(f, isConfirmed(f))
				: syncNumeric(f, false, false)
		);

	const showError = (form, message) => {
		const err = q(form, ERROR);
		if (!err) {
			return;
		}
		const primary =
			q(err, PRIMARY) ||
			(has(err, 'data-ran-booster-ui-notice') ? null : err);
		if (primary) {
			primary.textContent = message;
		}
		qa(err, '[data-ran-booster-ui-notice-detail]').forEach(
			(n) => (n.hidden = true)
		);
		qa(err, '[data-ran-booster-ui-notice-request-field]').forEach(
			(n) => (n.textContent = '')
		);
		noticeApi()?.clearFieldErrorSummary?.(err);
		[
			SUMMARY_ONLY,
			'data-ran-booster-general-warning',
			'data-ran-booster-feedback-taken',
		].forEach((a) => err.removeAttribute(a));
		noticeApi()?.setIntent?.(err, 'error');
		err.setAttribute('data-ran-booster-save-level-error', '');
		err.setAttribute(
			'data-feedback-key',
			`general_settings_${form.dataset.ranBoosterSettingsScope}`
		);
		err.hidden = false;
		err.setAttribute('tabindex', '-1');
		reveal(err);
		focusIfIdle(err);
		window.ranBoosterAnnounce(message, 'assertive', err);
		window.ranBoosterFeedback?.consume?.();
	};

	const clearNumericSummary = (form) => {
		const box = q(form, ERROR);
		if (!box) {
			return;
		}
		noticeApi()?.clearFieldErrorSummary?.(box);
		if (!has(box, SUMMARY_ONLY)) {
			return;
		}
		box.removeAttribute(SUMMARY_ONLY);
		const primary = q(box, PRIMARY);
		if (primary) {
			primary.textContent = '';
		}
		box.hidden = true;
	};

	const validNumber = (input) => {
		if (input.validity?.badInput) {
			return false;
		}
		const raw = String(input.value ?? '');
		if (input.name === 'ran_booster[preferences][max_download_mib]') {
			const mib = Number(raw);
			const bytes = Math.round(mib * 1048576);
			return (
				/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,20})?$/.test(raw) &&
				mib >= 1 &&
				mib <= 536870911 / 1048576 &&
				bytes >= 1048576 &&
				bytes <= 536870911
			);
		}
		const val = Number(raw);
		const min = Number(attr(input, 'min') || -Infinity);
		const max = Number(attr(input, 'max') || Infinity);
		return (
			/^(?:0|[1-9][0-9]*)$/.test(raw) &&
			Number.isSafeInteger(val) &&
			val >= min &&
			val <= max
		);
	};

	const renderNumericSummary = (form, invalid) => {
		const box = q(form, ERROR);
		if (!box) {
			return;
		}
		const saveLevel =
			has(box, 'data-ran-booster-save-level-error') ||
			(!box.hidden && !has(box, SUMMARY_ONLY));
		const summary = __(
			'Review the highlighted fields before saving.',
			'ran-booster'
		);
		if (!saveLevel) {
			qa(box, '[data-ran-booster-ui-notice-detail]').forEach(
				(n) => (n.hidden = true)
			);
			const primary = q(box, PRIMARY);
			if (primary) {
				primary.textContent = summary;
			}
			box.setAttribute(SUMMARY_ONLY, '');
		}
		noticeApi()?.renderFieldErrorSummary?.(box, invalid, {
			requestField: true,
		});
		box.setAttribute('tabindex', '-1');
		box.hidden = false;
		window.ranBoosterAnnounce(summary, 'assertive', box);
	};

	const validateNumericForm = (form) => {
		const invalid = [];
		const fallback = __(
			'Enter a valid value within the displayed limits.',
			'ran-booster'
		);
		for (const input of qa(form, 'input[type="number"]')) {
			if (input.disabled || !attr(input, 'data-error-target')) {
				continue;
			}
			noticeApi()?.clearFieldError?.(input, { onlyIfInvalid: true });
			if (!validNumber(input)) {
				const message = attr(input, 'data-error-message') || fallback;
				noticeApi()?.setFieldError?.(input, message);
				invalid.push({
					control: input,
					label: attr(input, 'data-field-label'),
					message,
				});
			}
		}
		clearNumericSummary(form);
		if (!invalid.length) {
			return true;
		}
		if (invalid.length > 1) {
			renderNumericSummary(form, invalid);
		}
		reveal(invalid[0].control);
		invalid[0].control.focus?.();
		return false;
	};

	const validateStorageReset = (form, event) => {
		const input = q(form, '[data-ran-booster-reset-confirmation]');
		if (!input) {
			return;
		}
		const expected =
			attr(input, 'data-ran-booster-reset-confirmation') ||
			attr(input, 'pattern');
		if ((input.value || '') !== expected) {
			event.preventDefault();
			noticeApi()?.setFieldError?.(
				input,
				attr(input, 'data-error-message')
			);
			reveal(input);
			input.focus?.();
			return;
		}
		noticeApi()?.clearFieldError?.(input, { onlyIfInvalid: true });
	};

	const clearValidated = (target) => {
		if (!attr(target, 'data-error-target')) {
			return;
		}
		noticeApi()?.clearFieldError?.(target, { onlyIfInvalid: true });
		const num = target.closest?.(
			'[data-ran-booster-settings-scope="numeric"]'
		);
		if (!num) {
			return;
		}
		const left =
			noticeApi()?.pruneFieldErrorSummary?.(
				q(num, ERROR),
				target.id || ''
			) ?? 0;
		if (!left || !q(num, INVALID_NUM)) {
			clearNumericSummary(num);
		}
	};

	const captureFocusId = (form, active) => {
		const toggle = toggleOf(form);
		if (toggle?.closest?.(SWITCH_HOST)?.contains?.(active)) {
			return toggle.id;
		}
		const disc = active?.closest?.(CONFIG);
		const id = disc && configId(disc);
		return id && active?.closest?.('[role="button"], summary')
			? `${id}-summary`
			: active?.id || null;
	};

	const resolveFocus = (region, form, id, doc) => {
		const toggle = toggleOf(form);
		if (id === toggle?.id) {
			const host = toggle.closest?.(SWITCH_HOST);
			return has(host, 'data-ran-booster-ui-mounted')
				? q(
						host,
						':scope > [data-ran-booster-ui-switch-mount] button[role="switch"]'
					)
				: doc.getElementById?.(id);
		}
		if (id.endsWith('-summary')) {
			const host = qa(region, CONFIG).find(
				(h) => configId(h) === id.slice(0, -8)
			);
			return q(host, '[role="button"], details > summary');
		}
		return doc.getElementById?.(id) || null;
	};

	const restoreFocus = (region, form, meta, failed) => {
		const doc = form.ownerDocument || document;
		const cur = doc.activeElement;
		const owned =
			!cur ||
			cur === meta.active ||
			cur === doc.body ||
			cur.id === meta.focusId;
		if (!meta.focusId || !owned) {
			return;
		}
		if (failed) {
			const errEl =
				q(region, INVALID_NUM) || q(region, `${ERROR}:not([hidden])`);
			errEl?.focus?.();
			return;
		}
		resolveFocus(region, form, meta.focusId, doc)?.focus?.({
			preventScroll: true,
		});
	};

	const syncNavigation = (region) => {
		const nav = q(region, 'template[data-ran-booster-general-navigation]');
		if (!nav) {
			return;
		}
		const host = q(document, '.ran-admin-shell__navigation');
		if (host) {
			const active = (host.ownerDocument || document).activeElement;
			const focused = host.contains?.(active);
			const href = focused ? attr(active, 'href') : null;
			host.dispatchEvent(
				new CustomEvent('htmx:beforeCleanupElement', {
					bubbles: true,
					detail: { elt: host },
				})
			);
			host.replaceChildren(nav.content.cloneNode(true));
			if (focused) {
				const link =
					qa(host, 'a[href]').find((a) => attr(a, 'href') === href) ||
					q(host, 'a[aria-current="page"]') ||
					q(host, 'a[href]');
				link?.focus?.({ preventScroll: true });
			}
			document.dispatchEvent(new Event('ran-booster:ui-ready'));
		}
		nav.remove();
	};

	const reconcileToggle = (form, meta, saved) => {
		const toggle = toggleOf(form);
		const confirmed = isConfirmed(form);
		const desired = desiredToggle.get(meta.scope);
		const pending = saved && desired !== undefined && desired !== confirmed;
		if (!pending) {
			desiredToggle.delete(meta.scope);
		}
		toggle.checked = pending ? desired : confirmed;
		// Release focus from the swapped-in native checkbox so Switch mounts cleanly.
		if (
			meta.focusId === toggle.id &&
			(form.ownerDocument || document).activeElement === toggle
		) {
			toggle.blur?.();
		}
		syncToggle(form, toggle.checked);
		if (pending && window.htmx) {
			window.htmx.process?.(form);
			form.requestSubmit?.();
		}
	};

	on(document, 'click', (e) => {
		const link = e.target?.closest?.(
			'[data-ran-booster-field-error-summary] a[href^="#"]'
		);
		const target =
			link && document.getElementById?.(attr(link, 'href').slice(1));
		if (target) {
			e.preventDefault();
			reveal(target);
			target.focus?.();
		}
	});

	on(document, 'input', (e) => {
		clearValidated(e.target);
		const form = scopeForm(e.target);
		if (form && !toggleOf(form)) {
			syncNumeric(form);
		}
	});

	on(document, 'change', (e) => {
		clearValidated(e.target);
		const form = scopeForm(e.target);
		const toggle = toggleOf(form);
		if (!form || !toggle || e.target !== toggle) {
			return;
		}
		syncToggle(form, toggle.checked);
		if (window.htmx && !toggle.disabled) {
			desiredToggle.set(
				form.dataset.ranBoosterSettingsScope,
				toggle.checked
			);
			window.htmx.process?.(form);
			form.requestSubmit?.();
		}
	});

	on(
		document,
		'submit',
		(e) => {
			if (has(e.target, 'data-ran-booster-storage-reset-form')) {
				validateStorageReset(e.target, e);
				return;
			}
			const form = scopeForm(e.target);
			if (!form) {
				return;
			}
			if (
				form.dataset.ranBoosterSettingsScope === 'numeric' &&
				!validateNumericForm(form)
			) {
				e.preventDefault();
				e.stopImmediatePropagation();
				return;
			}
			if (!window.htmx) {
				nativeSubmitting = form;
				queueMicrotask(
					() => e.defaultPrevented && (nativeSubmitting = null)
				);
			}
		},
		true
	);

	on(
		document,
		'htmx:beforeRequest',
		(e) => {
			const form = scopeForm(e.detail?.elt);
			if (form && suppressErrorDrain.has(form)) {
				suppressErrorDrain.delete(form);
				e.preventDefault();
				return;
			}
			if (!form) {
				const dirty = qa(document, SCOPE).some(
					(f) => numericDirty(f) && e.detail?.target?.contains?.(f)
				);
				// eslint-disable-next-line no-alert -- Enhanced navigation requires an explicit leave decision.
				if (dirty && !window.confirm(LEAVE_MSG)) {
					e.preventDefault();
				}
				return;
			}
			const region = form.parentElement;
			const active = (form.ownerDocument || document).activeElement;
			if (e.detail?.xhr) {
				swapState.set(e.detail.xhr, {
					scope: form.dataset.ranBoosterSettingsScope,
					openDisclosures: qa(region, CONFIG)
						.filter((h) => discApi()?.isOpen?.(h))
						.map(configId)
						.filter(Boolean),
					focusId: region?.contains?.(active)
						? captureFocusId(form, active)
						: null,
					active,
				});
			}
			if (toggleOf(form)) {
				window.ranBoosterAnnounce(__('Saving…', 'ran-booster'));
			} else {
				syncNumeric(form, true);
			}
		},
		true
	);

	on(document, 'htmx:afterSwap', (e) => {
		const meta = swapState.get(e.detail?.xhr);
		if (!meta) {
			syncForms();
			return;
		}
		if (e.target?.id !== `ran-booster-general-${meta.scope}`) {
			return;
		}
		swapState.delete(e.detail.xhr);
		const region = document.getElementById?.(
			`ran-booster-general-${meta.scope}`
		);
		const form = q(region, SCOPE);
		if (!region || !form) {
			return;
		}
		qa(region, CONFIG).forEach(
			(h) =>
				meta.openDisclosures.includes(configId(h)) &&
				discApi()?.setOpen?.(h, true)
		);
		const saved = has(region, 'data-ran-booster-general-saved');
		const warning = has(q(form, ERROR), 'data-ran-booster-general-warning');
		if (toggleOf(form)) {
			reconcileToggle(form, meta, saved);
		} else {
			syncNumeric(form, false, false);
		}
		syncNavigation(region);
		const failed = !saved && !warning;
		if (failed) {
			reveal(region);
		}
		restoreFocus(region, form, meta, failed);
	});

	// Runs on window (after document's enhanced-mutations beforeSwap) to prevent
	// un-retargeted 4xx/5xx error fragments from outerHTML-wiping the scope form.
	on(window, 'htmx:beforeSwap', (e) => {
		const target = e.detail?.target || e.target;
		const form =
			scopeForm(e.detail?.requestConfig?.elt) ||
			(target?.id?.startsWith?.('ran-booster-general-')
				? q(target, SCOPE)
				: null);
		const xhr = e.detail?.xhr;
		const status = Number(xhr?.status || 0);
		if (!form || status < 400 || xhr?.getResponseHeader?.('HX-Retarget')) {
			return;
		}
		const targetId = target?.id || '';
		const html =
			typeof xhr?.responseText === 'string' ? xhr.responseText : '';
		if (
			!targetId ||
			(!html.includes(`id="${targetId}"`) &&
				!html.includes(`id='${targetId}'`))
		) {
			e.detail.shouldSwap = false;
			e.detail.isError = true;
		}
	});

	const handleHtmxError = (eventName) => (e) => {
		const form = scopeForm(e.detail?.elt || e.target);
		if (!form?.isConnected) {
			return;
		}
		desiredToggle.delete(form.dataset.ranBoosterSettingsScope);
		suppressErrorDrain.add(form);
		queueMicrotask(() => suppressErrorDrain.delete(form));
		const toggle = toggleOf(form);
		if (toggle) {
			const confirmed = isConfirmed(form);
			toggle.checked = confirmed;
			syncToggle(form, confirmed);
		} else {
			syncNumeric(form, false, false);
		}
		const status = Number(e.detail?.xhr?.status || 0);
		const rejected =
			eventName === 'htmx:responseError' &&
			[400, 403, 409, 422, 429].includes(status);
		showError(form, rejected ? REJECTED_MSG : NO_REPLY_MSG);
	};
	[
		'htmx:responseError',
		'htmx:sendError',
		'htmx:swapError',
		'htmx:targetError',
		'htmx:timeout',
	].forEach((ev) => on(document, ev, handleHtmxError(ev)));

	on(document, 'invalid', (e) => reveal(e.target), true);
	const revealHash = () => {
		try {
			const el = document.getElementById?.(
				decodeURIComponent(window.location.hash.slice(1))
			);
			if (el && reveal(el, true)) {
				el.scrollIntoView?.();
			}
		} catch {}
	};
	on(window, 'hashchange', revealHash);
	on(window, 'beforeunload', (e) => {
		const submitting = nativeSubmitting;
		nativeSubmitting = null;
		if (
			qa(document, SCOPE).some((f) => f !== submitting && numericDirty(f))
		) {
			e.preventDefault();
			e.returnValue = '';
		}
	});
	on(document, 'htmx:historyRestore', syncForms);
	on(window, 'pageshow', (e) => e.persisted && syncForms());

	syncForms();
	document.body?.classList?.add?.('ran-booster-settings-ready');
	revealHash();
	const invalid =
		q(
			document,
			'[data-ran-booster-storage-reset-form] [data-ran-booster-reset-confirmation][aria-invalid="true"]'
		) ||
		q(
			document,
			`[data-ran-booster-settings-scope="numeric"] ${INVALID_NUM}[autofocus]`
		);
	if (invalid) {
		reveal(invalid);
		focusIfIdle(invalid);
	}
})();
