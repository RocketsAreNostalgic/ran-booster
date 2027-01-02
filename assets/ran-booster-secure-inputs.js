/**
 * Masked secret inputs, CSPRNG generators, clipboard/download helpers, manual webhook setup,
 * and declarative HTMX Provider modals with preload-on-intent, 200ms busy indicator, and 422 OOB validity sync.
 * Owns `[data-access-secret-tools]`, `[data-webhook-secret-tools]`, `[data-copy-value-tools]`,
 * `[data-support-report-summary-copy]`, `[data-support-report-download]`,
 * `[hx-target="#ran-booster-provider-modal-host"]`, and `ran-booster:provider-tasks-ready` re-init.
 */
(function () {
	'use strict';
	const { __, sprintf } = wp.i18n;
	const CACHE_TTL = 15000;
	const CACHE_MAX = 8;
	const PRELOAD_DELAY = 65;
	const BUSY_DELAY = 200;
	const HOST_ID = 'ran-booster-provider-modal-host';
	const TRIGGER_SEL = `[hx-target="#${HOST_ID}"][hx-get]`;
	const BUSY_CLS = 'ran-booster-enhanced-mutation__submitter--busy';
	const MODAL_FORMS =
		/^ran-booster-(access|webhook|delete-access|swap-access)-profile-form$/;

	const clipboardStates = new WeakMap();
	const webhookSecretToolResets = new WeakMap();
	const manualSetupResets = new WeakMap();
	const loadingTimers = new WeakMap();
	const preloadCache = new Map();
	const preloadInFlight = new Map();
	let activeManualDialog = null;
	let activeModalTrigger = null;
	let pendingDeleteAlert = null;
	let preloadTimer = null;
	let preloadPendingKey = '';

	const notice = () => window.ranBoosterNotice;
	const hide = (el, on) => el && (el.hidden = Boolean(on));
	const escCss = (id) => (window.CSS?.escape ? window.CSS.escape(id) : id);
	const isMod = (e) =>
		Boolean(
			e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button > 0
		);
	const isOff = (el) =>
		!el || el.disabled || el.getAttribute?.('aria-disabled') === 'true';
	const errIdFor = (form) =>
		(form?.getAttribute?.('data-ran-booster-error-target') || '').replace(
			/^#/,
			''
		);

	function sameOriginModalUrl(el) {
		const raw = el?.getAttribute?.('hx-get') || '';
		if (!raw) {
			return '';
		}
		try {
			const u = new URL(raw, window.location.href);
			if (u.origin !== window.location.origin) {
				return '';
			}
			return u.toString();
		} catch {
			return '';
		}
	}

	function setBusy(el, on, delay = 0) {
		if (!el) {
			return;
		}
		window.clearTimeout?.(loadingTimers.get(el));
		loadingTimers.delete(el);
		if (!on) {
			el.classList?.remove(BUSY_CLS);
			el.removeAttribute?.('aria-busy');
			el.removeAttribute?.('aria-disabled');
			return;
		}
		el.setAttribute?.('aria-busy', 'true');
		el.setAttribute?.('aria-disabled', 'true');
		if (delay > 0 && typeof window.setTimeout === 'function') {
			loadingTimers.set(
				el,
				window.setTimeout(() => {
					loadingTimers.delete(el);
					if (el.getAttribute?.('aria-busy') === 'true') {
						el.classList?.add(BUSY_CLS);
					}
				}, delay)
			);
			return;
		}
		el.classList?.add(BUSY_CLS);
	}

	function cancelPreload() {
		window.clearTimeout?.(preloadTimer);
		preloadTimer = null;
		preloadPendingKey = '';
	}

	function clearPreload() {
		cancelPreload();
		preloadInFlight.forEach((ctrl) => ctrl?.abort?.());
		preloadInFlight.clear();
		preloadCache.clear();
	}

	function readPreload(url) {
		const hit = preloadCache.get(url);
		if (!hit || hit.expiresAt <= Date.now()) {
			preloadCache.delete(url);
			return '';
		}
		return hit.html;
	}

	function warmModalUrl(url) {
		if (
			!url ||
			readPreload(url) ||
			preloadInFlight.has(url) ||
			typeof window.fetch !== 'function'
		) {
			return;
		}
		const ctrl =
			typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		preloadInFlight.set(url, ctrl);
		window
			.fetch(url, {
				method: 'GET',
				credentials: 'same-origin',
				headers: { 'HX-Request': 'true' },
				...(ctrl?.signal ? { signal: ctrl.signal } : {}),
			})
			.then((res) => (res?.ok && !res.redirected ? res.text() : ''))
			.then((html) => {
				if (
					preloadInFlight.get(url) !== ctrl ||
					!html.includes('data-provider-modal="')
				) {
					return;
				}
				if (preloadCache.size >= CACHE_MAX) {
					preloadCache.delete(preloadCache.keys().next().value);
				}
				preloadCache.set(url, {
					html,
					expiresAt: Date.now() + CACHE_TTL,
				});
			})
			.catch(() => {})
			.finally(() => {
				if (preloadInFlight.get(url) === ctrl) {
					preloadInFlight.delete(url);
				}
			});
	}

	function prefetchProviderModal(e) {
		onPreloadIntent('pointerdown', e);
	}

	function onPreloadIntent(type, e) {
		if (type === 'pointerenter' && e.pointerType === 'touch') {
			return;
		}
		const trigger = e.target?.closest?.(TRIGGER_SEL);
		const url =
			!isOff(trigger) &&
			trigger.getAttribute?.('aria-busy') !== 'true' &&
			typeof window.ranBoosterOpenDialog === 'function'
				? sameOriginModalUrl(trigger)
				: '';
		if (!url) {
			return;
		}
		if (type === 'pointerdown') {
			if (!isMod(e)) {
				cancelPreload();
				warmModalUrl(url);
			}
			return;
		}
		if (preloadPendingKey !== url && !readPreload(url)) {
			cancelPreload();
			preloadPendingKey = url;
			preloadTimer = window.setTimeout?.(() => {
				preloadTimer = null;
				preloadPendingKey = '';
				warmModalUrl(url);
			}, PRELOAD_DELAY);
		}
	}

	function manualSetupErrorHost(trigger) {
		const section = trigger?.closest?.(
			'.ran-booster-repository-webhook-section'
		);
		const existing =
			section?.querySelector?.('#repository-webhook-management-error') ||
			document.getElementById?.('repository-webhook-management-error') ||
			section?.querySelector?.('[data-ran-booster-manual-setup-error]');
		if (existing) {
			return existing;
		}
		const container = section || trigger?.parentElement;
		if (!container || typeof document.createElement !== 'function') {
			return null;
		}
		const slot = document.createElement('div');
		slot.setAttribute?.('data-ran-booster-manual-setup-error', '');
		container.prepend?.(slot);
		return slot;
	}

	function showModalLoadError(trigger) {
		const slot = manualSetupErrorHost(trigger);
		const msg = __(
			'Could not open Manual setup. Reload the page and try again.',
			'ran-booster'
		);
		if (!slot) {
			window.ranBoosterAnnounce?.(msg, 'assertive');
			return;
		}
		const created = notice()?.create?.('error', { scope: 'global' });
		const box = created?.host || document.createElement?.('div');
		if (!box) {
			slot.textContent = msg;
			window.ranBoosterAnnounce?.(msg, 'assertive', slot);
			return;
		}
		if (!created) {
			box.className = 'notice notice-error inline';
		}
		box.setAttribute?.('role', 'alert');
		box.setAttribute?.('tabindex', '-1');
		box.setAttribute?.('data-ran-booster-manual-setup-load-error', '');
		const p = document.createElement?.('p');
		if (p) {
			p.textContent = msg;
			(created?.content || box).replaceChildren?.(p);
		} else {
			(created?.content || box).textContent = msg;
		}
		slot.replaceChildren?.(box);
		window.ranBoosterAnnounce?.(msg, 'assertive', box);
		box.focus?.();
	}

	function fallbackToHref(trigger) {
		if (trigger?.isConnected === false) {
			return;
		}
		if (trigger?.href) {
			window.location.assign(trigger.href);
			return;
		}
		showModalLoadError(trigger);
	}

	function clearModalHost(host) {
		if (host && typeof window.CustomEvent === 'function') {
			host.dispatchEvent?.(
				new window.CustomEvent('htmx:beforeCleanupElement', {
					bubbles: true,
					detail: { elt: host },
				})
			);
		}
		host?.replaceChildren?.();
	}

	function clearActiveModal(trigger) {
		setBusy(trigger, false);
		if (activeModalTrigger === trigger) {
			activeModalTrigger = null;
		}
	}

	window.wp.domReady(() => {
		initPortabilityPasswordTools();
		initProviderRegion(document);
		autoOpenReplaceCredential();
	});

	document.addEventListener('ran-booster:provider-tasks-ready', (e) => {
		if (e.detail?.root) {
			initProviderRegion(e.detail.root);
		}
	});
	document.addEventListener(
		'ran-booster:admin-mutation-success',
		clearPreload
	);
	window.addEventListener?.('pagehide', clearPreload);
	document.addEventListener('submit', clearPreload, true);
	document.addEventListener('click', confirmDelegatedSubmit, true);
	document.addEventListener('pointerdown', prefetchProviderModal);
	['pointerenter', 'focusin'].forEach((t) =>
		document.addEventListener(t, (e) => onPreloadIntent(t, e), true)
	);
	['pointerleave', 'focusout'].forEach((t) =>
		document.addEventListener(
			t,
			(e) => {
				const tr = e.target?.closest?.(TRIGGER_SEL);
				if (tr && sameOriginModalUrl(tr) === preloadPendingKey) {
					cancelPreload();
				}
			},
			true
		)
	);

	document.addEventListener('input', (e) => {
		const inp = e.target.closest?.('[data-copy-value]');
		const btn = inp
			?.closest('[data-copy-value-tools]')
			?.querySelector('[data-copy-value-button]');
		if (btn) {
			btn.disabled = !readCopyValue(inp);
			resetClipboard(btn);
		}
	});

	document.addEventListener(
		'click',
		(e) => {
			const link = e.target.closest?.(
				'[data-ran-booster-field-error-summary] a[href^="#"]'
			);
			if (link) {
				const dest = document.getElementById?.(
					(link.getAttribute('href') || '').slice(1)
				);
				if (dest?.focus) {
					e.preventDefault();
					dest.focus();
				}
				return;
			}
			const copy = e.target.closest?.('[data-copy-value-button]');
			if (copy) {
				return copyToClipboard(copy);
			}
			const sum = e.target.closest?.(
				'[data-support-report-summary-copy]'
			);
			if (sum) {
				return copyToClipboard(sum, true);
			}
			if (e.target.closest?.('[data-support-report-download]')) {
				return downloadSupportReport(e);
			}
			const trigger = e.target.closest?.(TRIGGER_SEL);
			if (!trigger) {
				return;
			}
			if (isOff(trigger) || pendingDeleteAlert) {
				e.preventDefault();
				e.stopImmediatePropagation?.();
				return;
			}
			const url = sameOriginModalUrl(trigger);
			if (
				isMod(e) ||
				typeof window.ranBoosterOpenDialog !== 'function' ||
				!url
			) {
				// Let browser follow href natively without HTMX interception.
				e.stopImmediatePropagation?.();
				return;
			}
			const cached = readPreload(url);
			const host = document.getElementById?.(HOST_ID);
			if (cached && host) {
				preloadCache.delete(url);
				e.preventDefault();
				e.stopImmediatePropagation?.();
				host.innerHTML = cached;
				window.htmx?.process?.(host);
				openModalFromHost(trigger, host);
			}
		},
		true
	);

	document.addEventListener('htmx:beforeRequest', (e) => {
		if (e.detail?.target?.id !== HOST_ID) {
			return;
		}
		const trigger = e.detail?.elt;
		const url = sameOriginModalUrl(trigger);
		if (typeof window.ranBoosterOpenDialog !== 'function' || !url) {
			e.preventDefault();
			fallbackToHref(trigger);
			return;
		}
		preloadInFlight.get(url)?.abort?.();
		preloadInFlight.delete(url);
		preloadCache.delete(url);
		if (activeModalTrigger && activeModalTrigger !== trigger) {
			setBusy(activeModalTrigger, false);
		}
		activeModalTrigger = trigger;
		setBusy(trigger, true, BUSY_DELAY);
	});

	document.addEventListener('htmx:beforeSwap', (e) => {
		if (e.detail?.target?.id !== HOST_ID) {
			return;
		}
		const xhr = e.detail?.xhr;
		const html = String(e.detail?.serverResponse || '');
		const trigger = e.detail?.requestConfig?.elt || activeModalTrigger;
		const expected = sameOriginModalUrl(trigger);
		const redirected = Boolean(
			xhr?.responseURL && expected && xhr.responseURL !== expected
		);
		if (
			(xhr?.status || 0) !== 200 ||
			redirected ||
			!html.includes('data-provider-modal="')
		) {
			e.detail.shouldSwap = false;
			clearActiveModal(trigger);
			fallbackToHref(trigger);
		}
	});

	['htmx:responseError', 'htmx:sendError', 'htmx:timeout'].forEach((ev) =>
		document.addEventListener(ev, (e) => {
			if (e.detail?.target?.id !== HOST_ID) {
				return;
			}
			const trigger = e.detail?.elt || activeModalTrigger;
			clearActiveModal(trigger);
			fallbackToHref(trigger);
		})
	);

	document.addEventListener('htmx:afterRequest', (e) => {
		if ((e.detail?.requestConfig?.verb || 'get').toLowerCase() !== 'get') {
			clearPreload();
		}
		if (e.detail?.target?.id === HOST_ID) {
			const trigger = e.detail?.elt || activeModalTrigger;
			if (pendingDeleteAlert?.trigger !== trigger) {
				setBusy(trigger, false);
			}
			if (activeModalTrigger === trigger) {
				activeModalTrigger = null;
			}
		}
	});

	document.addEventListener('htmx:afterSwap', (e) => {
		const target = e.detail?.target;
		if (target?.id === HOST_ID) {
			const trigger = e.detail?.requestConfig?.elt || activeModalTrigger;
			clearActiveModal(trigger);
			openModalFromHost(trigger, target);
			return;
		}
		if (target?.id === 'ran-booster-provider-profile-region') {
			clearPreload();
			pendingDeleteAlert = null;
			initProviderRegion(
				document.getElementById?.(
					'ran-booster-provider-profile-region'
				) || target
			);
			return;
		}
		const form =
			e.detail?.requestConfig?.elt?.closest?.('form') ||
			target?.closest?.('form');
		if (
			form &&
			(e.detail?.xhr?.status || 0) >= 400 &&
			(form.hasAttribute?.('data-ran-booster-manual-secret-form') ||
				form.closest?.('[data-provider-modal]') ||
				MODAL_FORMS.test(form.id || ''))
		) {
			syncFormValidity(form);
		}
	});

	function initProviderRegion(root) {
		initWebhookSecretTools(root);
		initAccessSecretTools(root);
		[
			['#ran-booster-credential-editor', 'access'],
			['#ran-booster-webhook-editor', 'webhook'],
		].forEach(([sel, type]) => {
			const el = root.querySelector?.(sel);
			if (el && !el.hidden && el.dataset?.inlineBound !== 'true') {
				if (el.dataset) {
					el.dataset.inlineBound = 'true';
				}
				bindModalBehaviors(el, type);
			}
		});
		// Remove the hidden no-JS manual-setup copy when declarative HTMX owns the modal, preventing duplicate IDs.
		if (
			root.querySelector?.('[data-ran-booster-manual-setup-open][hx-get]')
		) {
			root.querySelectorAll?.(
				'[data-ran-booster-manual-setup-source]'
			)?.forEach((el) => el.remove?.());
		}
		root.querySelectorAll?.(
			'[data-ran-booster-manual-setup-content]'
		)?.forEach((el) => {
			if (!el.closest?.('[data-ran-booster-manual-setup-source]')) {
				initManualSetupContent(el);
			}
		});
	}

	function confirmDelegatedSubmit(event) {
		const btn = event.target.closest?.(
			'button[type="submit"][data-confirm]'
		);
		if (isOff(btn)) {
			return;
		}
		const bypassed =
			confirmDelegatedSubmit.bypassed ||
			(confirmDelegatedSubmit.bypassed = new WeakSet());
		if (bypassed.has(btn)) {
			bypassed.delete(btn);
			return;
		}
		const msg = btn.getAttribute('data-confirm') || '';
		if (!msg) {
			return;
		}
		const ci = btn.form?.querySelector?.(
			'[data-ran-booster-confirm-input]'
		);
		const setC = (v) => ci && (ci.value = v);
		setC('0');
		const title = btn.getAttribute('data-confirm-title') || '';
		const raw = btn.getAttribute('data-confirm-intent');
		const opened =
			Boolean(title) &&
			Boolean(
				window.ranBoosterOpenDialog?.confirm?.(
					btn,
					title,
					msg,
					() => {
						if (btn.isConnected !== false && !isOff(btn)) {
							setC('1');
							bypassed.add(btn);
							btn.click();
						}
					},
					() => setC('0'),
					{
						confirmButtonText:
							btn.getAttribute('data-confirm-action') || '',
						intent:
							raw === 'irreversible' || raw === 'warning'
								? raw
								: 'default',
					}
				)
			);
		// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
		if (opened || !window.confirm(msg)) {
			if (!opened) {
				setC('0');
			}
			event.preventDefault();
			event.stopPropagation?.();
			return;
		}
		setC('1');
	}

	function resetClipboard(button) {
		const s = button ? clipboardStates.get(button) : null;
		if (!s) {
			return;
		}
		s.generation += 1;
		s.pending = false;
		window.clearTimeout(s.timer);
		s.timer = null;
		s.observer?.disconnect();
		s.observer = null;
		if (s.summary) {
			return;
		}
		button.classList.remove('is-copied');
		[
			['aria-label', s.label],
			['title', s.title],
		].forEach(([k, v]) =>
			v === null ? button.removeAttribute(k) : button.setAttribute(k, v)
		);
		s.status.textContent = '';
		s.status.classList.remove('screen-reader-text');
	}

	function readCopyValue(value) {
		const t = value.value ?? value.textContent;
		return value.dataset.copyValue === 'trim' ? t.trim() : t;
	}

	async function copyToClipboard(button, summary = false) {
		const root = button.closest('[data-copy-value-tools]');
		const status = root?.querySelector('[data-copy-value-status]');
		const value = summary ? null : root?.querySelector('[data-copy-value]');
		if (button.disabled || !status || (!summary && !value)) {
			return;
		}
		if (summary) {
			resetClipboard(root.querySelector?.('[data-copy-value-button]'));
		}
		const read = () =>
			summary
				? button.dataset?.supportReportSummary || ''
				: readCopyValue(value);
		const text = read();
		if (!text) {
			if (!summary) {
				button.disabled = true;
			}
			return;
		}
		let s = clipboardStates.get(button);
		if (s?.pending) {
			return;
		}
		const field = !summary && 'value' in value;
		if (field && value.value !== text) {
			value.value = text;
		}
		if (s) {
			resetClipboard(button);
		} else {
			s = {
				generation: 0,
				label: button.getAttribute?.('aria-label') ?? null,
				title: button.getAttribute?.('title') ?? null,
				pending: false,
				timer: null,
				observer: null,
				status,
				summary,
			};
			clipboardStates.set(button, s);
		}
		s.status = status;
		if (!summary) {
			button.classList.remove('is-copied');
		}
		status.textContent = '';
		status.classList.remove('screen-reader-text');
		s.pending = true;
		const gen = ++s.generation;
		const live = () =>
			s.generation === gen &&
			button.isConnected !== false &&
			status.isConnected !== false &&
			(summary || value.isConnected !== false) &&
			read() === text;
		if (!summary && !field) {
			s.observer = new window.MutationObserver(() =>
				resetClipboard(button)
			);
			s.observer.observe(value, {
				childList: true,
				characterData: true,
				subtree: true,
			});
		}
		let ok = false;
		try {
			if (typeof window.navigator?.clipboard?.writeText !== 'function') {
				throw new Error();
			}
			await window.navigator.clipboard.writeText(text);
			ok = true;
		} catch {
			ok = false;
		}
		if (!live()) {
			if (s.generation === gen) {
				resetClipboard(button);
			}
			return;
		}
		s.pending = false;
		if (ok) {
			const copied =
				(summary && button.dataset?.copiedMessage) ||
				status.dataset?.copiedMessage ||
				'';
			status.textContent = copied;
			if (summary) {
				s.timer = window.setTimeout(() => {
					if (
						s.generation === gen &&
						status.isConnected !== false &&
						status.textContent === copied
					) {
						status.textContent = '';
					}
				}, 2000);
				return;
			}
			button.classList.add('is-copied');
			button.setAttribute('aria-label', copied);
			button.setAttribute('title', copied);
			status.classList.add('screen-reader-text');
			s.timer = window.setTimeout(() => resetClipboard(button), 2000);
			return;
		}
		s.observer?.disconnect();
		s.observer = null;
		const fallback = __(
			'Clipboard access failed. Select the value and use your browser copy command.',
			'ran-booster'
		);
		status.classList.remove('screen-reader-text');
		if (summary) {
			status.textContent = button.dataset?.copyFailedMessage || fallback;
			return;
		}
		const masked = field && value.type === 'password';
		let msg =
			(masked && status.dataset.copyMaskedFailedMessage) ||
			status.dataset.copyFailedMessage;
		try {
			if (field) {
				value.focus();
				value.select();
			} else {
				const r = value.ownerDocument.createRange();
				r.selectNodeContents(value);
				const sel = value.ownerDocument.defaultView.getSelection();
				sel.removeAllRanges();
				sel.addRange(r);
			}
		} catch {
			msg =
				(masked && status.dataset.copyMaskedFailedMessage) || fallback;
		}
		status.textContent = msg;
	}

	function downloadSupportReport(event) {
		const btn = event.target.closest?.('[data-support-report-download]');
		const root = btn?.closest('[data-copy-value-tools]');
		const input = root?.querySelector('textarea');
		const status = root?.querySelector('[data-copy-value-status]');
		if (!btn || btn.disabled || !input || !status) {
			return;
		}
		resetClipboard(root.querySelector('[data-copy-value-button]'));
		resetClipboard(
			root.querySelector?.('[data-support-report-summary-copy]')
		);
		status.classList.remove('screen-reader-text');
		status.textContent = '';
		let url;
		let link;
		try {
			const name = btn.dataset.supportReportFilename || '';
			url = window.URL.createObjectURL(
				new Blob([input.value], {
					type: 'application/json;charset=utf-8',
				})
			);
			link = document.createElement('a');
			link.href = url;
			link.download = /^ran-booster-support-\d{8}-\d{6}\.json$/.test(name)
				? name
				: 'ran-booster-support.json';
			document.body.appendChild(link);
			link.click();
		} catch {
			input.focus();
			input.select();
			status.textContent =
				status.dataset.downloadFailedMessage ||
				__(
					'Download failed. Select the report and save it manually.',
					'ran-booster'
				);
		} finally {
			link?.remove();
			if (url) {
				window.URL.revokeObjectURL(url);
			}
		}
	}

	function generateSecureBase64Url(byteLength) {
		if (
			typeof window.crypto?.getRandomValues !== 'function' ||
			typeof window.btoa !== 'function' ||
			byteLength < 1 ||
			byteLength % 3 !== 0
		) {
			throw new Error();
		}
		const bytes = new Uint8Array(byteLength);
		window.crypto.getRandomValues(bytes);
		const out = window
			.btoa(String.fromCharCode(...bytes))
			.replace(/\+/g, '-')
			.replace(/\//g, '_')
			.replace(/=+$/, '');
		if (out.length !== (byteLength / 3) * 4) {
			throw new Error();
		}
		return out;
	}

	function generateStandardWebhooksSecret(byteLength = 32) {
		if (
			typeof window.crypto?.getRandomValues !== 'function' ||
			typeof window.btoa !== 'function' ||
			byteLength < 24
		) {
			throw new Error();
		}
		const bytes = new Uint8Array(byteLength);
		window.crypto.getRandomValues(bytes);
		const encoded = window.btoa(String.fromCharCode(...bytes));
		if (encoded.length !== Math.ceil(byteLength / 3) * 4) {
			throw new Error();
		}
		return `whsec_${encoded}`;
	}

	function initSecretVisibility(input, visibility, icon, onToggle) {
		const label =
			visibility.dataset.showLabel ||
			visibility.getAttribute?.('aria-label') ||
			'';
		const apply = (show) => {
			const name = show ? 'eye-off' : 'eye';
			input.type = show ? 'text' : 'password';
			visibility.setAttribute('aria-pressed', show ? 'true' : 'false');
			visibility.setAttribute('aria-label', label);
			visibility.setAttribute(
				'title',
				show ? visibility.dataset.hideLabel || label : label
			);
			icon.setAttribute?.('data-icon-state', name);
			const doc =
				icon.ownerDocument ||
				(typeof document !== 'undefined' ? document : null);
			const src = doc
				?.getElementById?.('ran-booster-admin-icons')
				?.content?.querySelector?.(
					`[data-ran-booster-admin-icon="${name}"]`
				);
			if (src?.cloneNode && icon.replaceChildren) {
				const clone = src.cloneNode(true);
				clone.removeAttribute?.('data-ran-booster-admin-icon');
				icon.replaceChildren(clone);
			}
		};
		visibility.addEventListener('click', () => {
			const show = input.type === 'password';
			apply(show);
			onToggle?.(show);
		});
		apply(false);
		return { reset: () => apply(false) };
	}

	function initGeneratedSecretTools({
		input,
		visibility,
		visibilityIcon,
		generate,
		copy,
		status,
		byteLength,
		generateSecret,
		onGenerate,
		onInput,
	}) {
		const show = (msg, srOnly = false) => {
			status.textContent = msg || '';
			status.classList.toggle(
				'screen-reader-text',
				Boolean(msg) && srOnly
			);
		};
		const syncCopy = () => (copy.disabled = !readCopyValue(input));
		const vis = initSecretVisibility(
			input,
			visibility,
			visibilityIcon,
			(showing) => {
				const {
					copyFailedMessage: failed,
					copyMaskedFailedMessage: masked,
				} = status.dataset;
				if (
					status.textContent !== failed &&
					status.textContent !== masked
				) {
					return;
				}
				if (showing) {
					input.focus();
					input.select();
					if (failed) {
						show(failed);
					}
				} else {
					show(masked || '');
				}
			}
		);
		const reset = () => {
			resetClipboard(copy);
			vis.reset();
			syncCopy();
			show('');
		};
		const gen = ({ resetVisibility = false } = {}) => {
			resetClipboard(copy);
			try {
				const secret =
					typeof generateSecret === 'function'
						? generateSecret()
						: generateSecureBase64Url(byteLength);
				if (resetVisibility) {
					vis.reset();
				}
				input.value = secret;
				onGenerate?.(secret);
				syncCopy();
				show(status.dataset.generatedMessage, true);
				return true;
			} catch {
				if (resetVisibility) {
					input.value = '';
					reset();
				}
				show(status.dataset.generationFailedMessage);
				return false;
			}
		};
		generate?.addEventListener('click', () => gen());
		input.addEventListener('input', () => {
			resetClipboard(copy);
			onInput?.();
			syncCopy();
			show('');
		});
		reset();
		return { reset, generate: gen };
	}

	function isAcceptableBlueprintPassword(value) {
		if (
			typeof value !== 'string' ||
			(typeof window.TextEncoder === 'function' &&
				new window.TextEncoder().encode(value).length > 1024)
		) {
			return false;
		}
		const chars = Array.from(value);
		return (
			chars.length >= 20 &&
			chars.length <= 256 &&
			new Set(chars).size >= 10 &&
			!chars.some((ch) => {
				const c = ch.codePointAt(0);
				return c <= 0x1f || c === 0x7f;
			})
		);
	}

	function initPortabilityPasswordTools() {
		const [form, pw, cf, details, vis, icon, gen, val] = [
			'[data-portability-export-form]',
			'[data-portability-password]',
			'[data-portability-password-confirmation]',
			'#ran-booster-portability-export-credential-details',
			'[data-portability-password-visibility]',
			'[data-portability-password-visibility-icon]',
			'[data-portability-password-generate]',
			'[data-portability-password-validation]',
		].map((s) => document.querySelector(s));
		const root = pw?.closest('[data-copy-value-tools]');
		const copy = root?.querySelector('[data-copy-value-button]');
		const status = root?.querySelector('[data-copy-value-status]');
		if (
			![form, details, pw, cf, vis, icon, gen, copy, status, val].every(
				Boolean
			)
		) {
			return;
		}
		const choices = Array.from(
			document.querySelectorAll('[data-portability-export-credential]')
		);
		const clearErr = () =>
			[pw, cf].forEach((el) => notice()?.clearFieldError?.(el));
		const tools = initGeneratedSecretTools({
			input: pw,
			visibility: vis,
			visibilityIcon: icon,
			generate: gen,
			copy,
			status,
			byteLength: 24,
			onGenerate: (s) => {
				cf.value = s;
				clearErr();
			},
			onInput: clearErr,
		});
		const hasChoice = () => choices.some((c) => c.checked && !c.disabled);
		const sync = () => {
			const on = hasChoice();
			details.hidden = !on;
			[pw, cf, vis, gen].forEach((c) => (c.disabled = !on));
			if (!on) {
				pw.value = cf.value = '';
				tools.reset();
				clearErr();
			}
		};
		form.noValidate = true;
		cf.addEventListener('input', clearErr);
		choices.forEach((c) => c.addEventListener('change', sync));
		form.addEventListener(
			'ran-booster:portability-credentials-changed',
			sync
		);
		form.addEventListener(
			'submit',
			(e) => {
				if (!hasChoice()) {
					return;
				}
				let err = null;
				if (!pw.value) {
					err = [val.dataset.requiredMessage, pw];
				} else if (!isAcceptableBlueprintPassword(pw.value)) {
					err = [
						val.dataset.weakMessage ||
							__(
								'Password is too short or too simple.',
								'ran-booster'
							),
						pw,
					];
				} else if (pw.value !== cf.value) {
					err = [val.dataset.mismatchMessage, cf];
				}
				if (err) {
					e.preventDefault();
					clearErr();
					notice()?.setFieldError?.(err[1], err[0]);
					err[1].focus();
				}
			},
			true
		);
		clearErr();
		sync();
	}

	function initAccessSecretTools(root = document) {
		root.querySelectorAll('[data-access-secret-tools]').forEach((tools) => {
			if (tools.dataset.ranBoosterAccessSecretBound === 'true') {
				return;
			}
			tools.dataset.ranBoosterAccessSecretBound = 'true';
			const inp = tools.querySelector('.ran-booster-secret-input');
			const vis = tools.querySelector('[data-access-secret-visibility]');
			const icon = tools.querySelector(
				'[data-access-secret-visibility-icon]'
			);
			if (!inp || !vis || !icon) {
				return;
			}
			initSecretVisibility(inp, vis, icon).reset();
			const sync = () => (vis.disabled = vis.hidden = !inp.value);
			inp.addEventListener('input', () => {
				sync();
				const exp = inp.form?.elements['ran_booster[expires_on]'];
				if (!exp) {
					return;
				}
				if (
					inp.dataset.saved === 'true' &&
					inp.value &&
					exp.dataset.replacementStarted !== 'true'
				) {
					exp.value = '';
					exp.dataset.replacementStarted = 'true';
				} else if (
					!inp.value &&
					exp.dataset.replacementStarted === 'true'
				) {
					exp.value = exp.dataset.originalValue || '';
					exp.dataset.replacementStarted = 'false';
				}
				exp.max = inp.value ? '' : exp.dataset.providerMax || '';
			});
			sync();
		});
	}

	function initWebhookSecretTools(root = document) {
		root.querySelectorAll('[data-webhook-secret-tools]').forEach((el) => {
			if (
				el.dataset?.ranBoosterWebhookSecretBound === 'true' ||
				webhookSecretToolResets.has(el)
			) {
				return;
			}
			const [sec, vis, icon, copy, status] = [
				'[data-webhook-secret-input]',
				'[data-webhook-secret-visibility]',
				'[data-webhook-secret-visibility-icon]',
				'[data-copy-value-button]',
				'[data-copy-value-status]',
			].map((s) => el.querySelector(s));
			if (!sec || !vis || !icon || !copy || !status) {
				return;
			}
			const gen = el.querySelector('[data-webhook-secret-generate]');
			if (el.dataset) {
				el.dataset.ranBoosterWebhookSecretBound = 'true';
			}
			const sync = () => (vis.disabled = vis.hidden = !sec.value);
			const isStd =
				(gen?.dataset?.ranBoosterSecretFormat ||
					el.dataset?.ranBoosterSecretFormat) === 'standard-webhooks';
			const tools = initGeneratedSecretTools({
				input: sec,
				visibility: vis,
				visibilityIcon: icon,
				generate: gen,
				copy,
				status,
				byteLength: 48,
				generateSecret: isStd
					? () => generateStandardWebhooksSecret(32)
					: undefined,
				onGenerate: sync,
				onInput: sync,
			});
			const reset = () => {
				tools.reset();
				sync();
			};
			webhookSecretToolResets.set(el, {
				reset,
				generate: (o) => {
					const ok = tools.generate(o);
					if (!ok) {
						sync();
					}
					return ok;
				},
			});
			reset();
			el.closest('form')?.addEventListener(
				'submit',
				() => (sec.value = sec.value.trim())
			);
		});
	}

	function syncFormValidity(form) {
		const errId = errIdFor(form);
		const doc = form.ownerDocument || document;
		const byId = (id) =>
			id
				? doc?.getElementById?.(id) ||
					form.querySelector?.('#' + escCss(id))
				: null;
		let firstInvalid = null;
		form.querySelectorAll?.('[data-error-target]')?.forEach((ctrl) => {
			const id = ctrl.getAttribute?.('data-error-target') || '';
			const ind = byId(id);
			const trulyDisabled =
				Boolean(ctrl.disabled) &&
				ctrl.getAttribute?.('data-ran-booster-busy-disabled') !== '1';
			const bad =
				!trulyDisabled &&
				Boolean(ind && !ind.hidden && (ind.textContent || '').trim());
			if (bad) {
				ctrl.setAttribute?.('aria-invalid', 'true');
				notice()?.updateDescribedBy?.(ctrl, id, true, true);
				firstInvalid = firstInvalid || ctrl;
			} else {
				ctrl.removeAttribute?.('aria-invalid');
				notice()?.updateDescribedBy?.(ctrl, id, false);
			}
		});
		const box = byId(errId);
		if (
			box &&
			!box.hidden &&
			box.dataset?.ranBoosterValidationSummary === '1'
		) {
			form.setAttribute?.('aria-describedby', errId);
		} else if (errId && form.getAttribute?.('aria-describedby') === errId) {
			form.removeAttribute?.('aria-describedby');
		}
		if (firstInvalid) {
			const focus = () =>
				firstInvalid.isConnected !== false &&
				firstInvalid.focus?.({ preventScroll: true });
			if (typeof queueMicrotask === 'function') {
				queueMicrotask(focus);
			} else {
				focus();
			}
		}
	}

	function bindFormErrorClearing(form) {
		if (!form || form.dataset?.ranBoosterValidationBound === 'true') {
			return;
		}
		if (form.dataset) {
			form.dataset.ranBoosterValidationBound = 'true';
		}
		form.noValidate = true;
		const errId = errIdFor(form);
		const clearOne = (ev) => {
			const ctrl = ev.target;
			if (!ctrl?.getAttribute?.('data-error-target')) {
				return;
			}
			notice()?.clearFieldError?.(ctrl, { scope: form });
			const box = errId
				? form.querySelector?.('#' + escCss(errId))
				: null;
			if (
				box?.dataset?.ranBoosterValidationSummary === '1' &&
				ctrl.id &&
				notice()?.pruneFieldErrorSummary?.(box, ctrl.id) === 0
			) {
				box.hidden = true;
				form.removeAttribute?.('aria-describedby');
			}
		};
		form.addEventListener('input', clearOne);
		form.addEventListener('change', clearOne);
	}

	function applyFieldKindMeta(field, inp, kind) {
		let req = field.getAttribute('data-required') === '1';
		const raw = field.getAttribute('data-kind-meta');
		if (!raw) {
			return req;
		}
		try {
			const m = JSON.parse(raw)?.[kind];
			if (!m || typeof m !== 'object') {
				return req;
			}
			req = Boolean(m.required);
			if (['text', 'email', 'url'].includes(m.type)) {
				inp.type = m.type;
			}
			if (typeof m.placeholder === 'string') {
				inp.placeholder = m.placeholder;
			}
			const lbl =
				field.querySelector?.('[data-credential-config-label]') ||
				field.querySelector?.('label');
			if (typeof m.label === 'string' && lbl) {
				lbl.textContent = m.label;
			}
			if (inp.id) {
				notice()?.updateDescribedBy?.(inp, `${inp.id}-help`, false);
			}
			const anchor = field.querySelector?.('.ran-booster-popover-anchor');
			const details = anchor?.querySelector?.(
				'details.ran-booster-popover'
			);
			if (anchor && details) {
				const d =
					typeof m.description === 'string' ? m.description : '';
				const fire = (type) => {
					if (typeof window.CustomEvent === 'function') {
						anchor.dispatchEvent?.(
							new window.CustomEvent(type, {
								bubbles: true,
								detail: { elt: anchor },
							})
						);
					}
				};
				fire('htmx:beforeCleanupElement');
				const content = details.querySelector?.(
					'[data-ran-booster-popover-content]'
				);
				const p = content?.querySelector?.('p') || content;
				if (p) {
					p.textContent = d;
				}
				const sr = details.querySelector?.(
					'summary .screen-reader-text'
				);
				if (typeof m.help_label === 'string' && m.help_label && sr) {
					sr.textContent = m.help_label;
				}
				details.open = false;
				if (d) {
					details.hidden = false;
					details.setAttribute?.('data-ran-booster-popover', '');
					fire('htmx:afterProcessNode');
				} else {
					details.hidden = true;
					details.removeAttribute?.('data-ran-booster-popover');
				}
			}
		} catch {
			// Ignore malformed metadata and keep defaults.
		}
		return req;
	}

	function updateCredentialFields(scope) {
		const sel = scope.querySelector('.ran-booster-credential-kind');
		const opt = sel?.options?.[sel.selectedIndex];
		if (!opt) {
			return;
		}
		const kind = sel.value;
		const sec = scope.querySelector('.ran-booster-secret-input');
		const lbl = scope.querySelector('.ran-booster-secret-label');
		if (lbl) {
			lbl.textContent =
				opt.getAttribute('data-secret-label') ||
				__('Credential secret', 'ran-booster');
		}
		if (sec) {
			sec.placeholder =
				sec.dataset.saved === 'true'
					? '••••••••••'
					: opt.getAttribute('data-secret-placeholder') || '';
		}
		scope
			.querySelectorAll('.ran-booster-credential-config-field')
			.forEach((field) => {
				const active = (field.getAttribute('data-kinds') || '')
					.split(',')
					.includes(kind);
				const inp = field.querySelector('input');
				const req = active
					? applyFieldKindMeta(field, inp, kind)
					: false;
				field.toggleAttribute('hidden', !active);
				inp.disabled = !active;
				inp.required = active && req;
			});
	}

	function updateSelfDestruct(form) {
		const cb = form.elements['ran_booster[self_destruct]'];
		const inp = form.elements['ran_booster[expires_on]'];
		if (!cb || !inp) {
			return;
		}
		inp.required = cb.checked;
		if (cb.checked) {
			const now = new Date().toISOString().slice(0, 10);
			const min = inp.dataset?.selfDestructMin || '';
			inp.min = /^\d{4}-\d{2}-\d{2}$/.test(min) && min > now ? min : now;
		} else {
			inp.min = '';
			inp.removeAttribute?.('min');
		}
	}

	function updateWebhookFields(scope) {
		const sel = scope.querySelector('.ran-booster-webhook-scope');
		const opt = sel?.options?.[sel.selectedIndex];
		const field = scope.querySelector('.ran-booster-webhook-target-field');
		const target = field?.querySelector('[data-webhook-target]');
		if (!opt || !target) {
			return;
		}
		const req = opt.getAttribute('data-requires-target') === '1';
		const pid = scope.dataset?.webhookProfileId || '';
		let activeGroup = null;
		Array.from(sel.options).forEach(
			(o) => (o.disabled = pid !== '' && o.value !== opt.value)
		);
		Array.from(target.options).forEach((o) => {
			const gs = o.parentElement?.dataset?.webhookTargetOptions || '';
			const cf = o.dataset.webhookProfileId || '';
			o.disabled =
				(gs !== '' && gs !== opt.value) ||
				!o.value ||
				(pid !== '' ? cf !== pid : cf !== '');
		});
		field.toggleAttribute('hidden', !req);
		target.required = req;
		target.disabled = !req;
		target
			.querySelectorAll('[data-webhook-target-options]')
			.forEach((g) => {
				const on = g.dataset.webhookTargetOptions === opt.value;
				g.disabled = !on;
				g.toggleAttribute('hidden', !on);
				if (on) {
					activeGroup = g;
				}
			});
		const chosen = target.options[target.selectedIndex];
		if (req && (chosen?.parentElement !== activeGroup || chosen.disabled)) {
			const ph = activeGroup?.querySelector('option[value=""]');
			target.selectedIndex = ph
				? Array.from(target.options).indexOf(ph)
				: -1;
		}
		const tLabel =
			opt.getAttribute('data-target-label') ||
			__('Target', 'ran-booster');
		const lNode = field.querySelector('.ran-booster-webhook-target-label');
		if (lNode) {
			lNode.textContent = req
				? sprintf(
						/* translators: %s: required field label. */ __(
							'%s (required)',
							'ran-booster'
						),
						tLabel
					)
				: tLabel;
		}
		const hNode = field.querySelector('.ran-booster-webhook-target-help');
		if (hNode) {
			hNode.textContent = opt.getAttribute('data-description') || '';
		}
	}

	function bindModalBehaviors(node, type) {
		const form = node.querySelector('form');
		if (!form) {
			return null;
		}
		bindFormErrorClearing(form);
		if (type === 'access') {
			initAccessSecretTools(node);
			const exp = form.elements['ran_booster[expires_on]'];
			if (exp) {
				exp.dataset.originalValue = exp.value;
				exp.max = exp.dataset.providerMax || '';
			}
			hide(node.querySelector('[data-credential-native-help]'), true);
			updateCredentialFields(node);
			updateSelfDestruct(form);
			form.querySelector(
				'.ran-booster-credential-kind'
			)?.addEventListener('change', () => {
				updateCredentialFields(form);
				form.querySelectorAll?.(
					'.ran-booster-credential-config-field input:disabled'
				)?.forEach((el) =>
					notice()?.clearFieldError?.(el, { scope: form })
				);
			});
			form.querySelector(
				'.ran-booster-credential-self-destruct'
			)?.addEventListener('change', () => {
				updateSelfDestruct(form);
				notice()?.clearFieldError?.(
					form.elements['ran_booster[expires_on]'],
					{ scope: form }
				);
			});
		} else if (type === 'webhook') {
			initWebhookSecretTools(node);
			updateWebhookFields(node);
			form.querySelector('.ran-booster-webhook-scope')?.addEventListener(
				'change',
				() => {
					updateWebhookFields(form);
					notice()?.clearFieldError?.(
						form.elements['ran_booster[target]'],
						{ scope: form }
					);
				}
			);
			form.querySelector(
				'[data-webhook-secret-generate]'
			)?.addEventListener('click', () =>
				notice()?.clearFieldError?.(
					form.elements['ran_booster[secret]'],
					{ scope: form }
				)
			);
		} else if (type === 'delete-access' || type === 'swap-access') {
			const p = type === 'delete-access' ? 'delete' : 'swap';
			const sel = form.querySelector(
				`[data-${p}-credential-replacement]`
			);
			const tf = form.querySelector(
				`[data-${p}-credential-public-transfer]`
			);
			const ti = form.querySelector(
				`[data-${p}-credential-public-transfer-input]`
			);
			const pd = form.querySelector(
				'[data-delete-credential-public-default]'
			);
			const sync = () => {
				const isPub = node.dataset?.publicLookupDefault === '1';
				if (
					p === 'swap' &&
					isPub &&
					Number.parseInt(node.dataset?.swapUsageTotal || '0', 10) <=
						0
				) {
					hide(tf, true);
					if (ti) {
						ti.disabled = false;
						ti.checked = true;
					}
					return;
				}
				const can =
					isPub &&
					Boolean(sel && !sel.disabled && sel.value) &&
					sel.value !== ':default';
				hide(tf, !can);
				if (ti) {
					if (!can) {
						ti.disabled = true;
					} else if (ti.disabled) {
						ti.disabled = false;
						ti.checked = true;
					}
				}
				hide(pd, !isPub || (can && Boolean(ti?.checked)));
			};
			sel?.addEventListener('change', sync);
			ti?.addEventListener('change', sync);
			sync();
		}
		return form;
	}

	function openDialogShell(trigger, form, node, initialFocus, onClose) {
		if (typeof window.ranBoosterOpenDialog !== 'function') {
			return null;
		}
		try {
			return window.ranBoosterOpenDialog(trigger, form, {
				title:
					node.dataset?.dialogTitle ||
					node
						.querySelector('.ran-booster-dialog__title')
						?.textContent?.trim() ||
					'',
				footer: form.querySelector('[data-dialog-footer]'),
				initialFocus,
				disablePointerDismissal: true,
				closeLabel: __('Close', 'ran-booster'),
				onClose,
			});
		} catch {
			return null;
		}
	}

	function revealError(form, errId) {
		const box = errId ? form?.querySelector?.('#' + escCss(errId)) : null;
		if (!box) {
			return;
		}
		const wasHidden = box.hidden;
		box.hidden = false;
		if (wasHidden) {
			window.ranBoosterAnnounce?.(
				box.textContent || '',
				'assertive',
				box
			);
		}
		box.focus?.();
	}

	function openManualSetupModal(trigger, node, host) {
		const content =
			node.querySelector?.('[data-ran-booster-manual-setup-content]') ||
			node;
		const state = initManualSetupContent(content);
		state?.setDialogMode(true);
		state?.reset(true);
		const handle =
			typeof window.ranBoosterOpenDialog === 'function'
				? window.ranBoosterOpenDialog(trigger, content, {
						title:
							node.dataset?.dialogTitle ||
							__('Manual setup', 'ran-booster'),
						footer: state?.footer || null,
						closeLabel: __('Close', 'ran-booster'),
						className: 'ran-booster-manual-setup-dialog',
						disablePointerDismissal: true,
						onClose() {
							if (activeManualDialog === handle) {
								activeManualDialog = null;
							}
							state?.setDialogMode(false);
							state?.reset(false);
							clearModalHost(host);
						},
					})
				: null;
		if (!handle) {
			clearModalHost(host);
			showModalLoadError(trigger);
			return false;
		}
		manualSetupErrorHost(trigger)
			?.querySelector?.('[data-ran-booster-manual-setup-load-error]')
			?.remove?.();
		activeManualDialog = handle;
		window.htmx?.process?.(content);
		return true;
	}

	function openDeleteAlertDialog(trigger, node, form, host) {
		const details = [
			'[data-delete-credential-unused]',
			'[data-delete-credential-public-default]',
		]
			.map((s) => form.querySelector(s))
			.filter((n) => n && !n.hidden)
			.map(
				(n) =>
					(
						n.querySelector?.(
							'[data-delete-credential-public-default-text]'
						) || n
					).textContent?.trim() || ''
			)
			.filter(Boolean);
		return Boolean(
			window.ranBoosterOpenDialog?.confirm?.(
				trigger,
				node
					.querySelector('.ran-booster-dialog__title')
					?.textContent?.trim() ||
					__('Delete repository credential?', 'ran-booster'),
				form
					.querySelector(
						'#ran-booster-delete-access-modal-description'
					)
					?.textContent?.trim() || '',
				() => {
					pendingDeleteAlert = { trigger, form };
					setBusy(trigger, true);
					if (typeof form.requestSubmit === 'function') {
						form.requestSubmit();
					} else {
						form.submit?.();
					}
				},
				() => clearModalHost(host),
				{
					confirmButtonText: __('Delete', 'ran-booster'),
					intent: 'irreversible',
					details,
				}
			)
		);
	}

	function openModalFromHost(trigger, host) {
		const node = host?.querySelector?.('[data-provider-modal]');
		const type = node?.getAttribute?.('data-provider-modal') || '';
		document
			.querySelectorAll?.(
				'#ran-booster-credential-editor,#ran-booster-webhook-editor,[data-provider-modal]'
			)
			?.forEach((el) => {
				if (
					el !== host &&
					!host.contains?.(el) &&
					(el.hidden ||
						(type &&
							el.getAttribute?.('data-provider-modal') === type))
				) {
					el.remove?.();
				}
			});
		if (!node || !type) {
			clearModalHost(host);
			fallbackToHref(trigger);
			return false;
		}
		if (type === 'manual-setup') {
			return openManualSetupModal(trigger, node, host);
		}
		const form = bindModalBehaviors(node, type);
		if (!form) {
			clearModalHost(host);
			fallbackToHref(trigger);
			return false;
		}
		const cancel = form.querySelector(
			'[data-credential-cancel],[data-webhook-cancel],[data-delete-credential-cancel],[data-swap-credential-cancel]'
		);
		const errId = errIdFor(form);
		let dialog = null;
		const openDialog = (focusErr = false) => {
			const focus = () => {
				if (focusErr && errId) {
					return form.querySelector('#' + escCss(errId)) || cancel;
				}
				if (type === 'delete-access') {
					return cancel;
				}
				if (type === 'swap-access') {
					const rep = form.elements['ran_booster[replacement_id]'];
					return rep && !rep.disabled ? rep : cancel;
				}
				return form.elements['ran_booster[label]'];
			};
			dialog = openDialogShell(trigger, form, node, focus, () => {
				dialog = null;
				clearModalHost(host);
			});
			if (dialog) {
				window.htmx?.process?.(form);
				if (focusErr) {
					revealError(form, errId);
				}
			}
			return Boolean(dialog);
		};
		cancel?.addEventListener('click', (e) => {
			if (dialog) {
				e.preventDefault();
				dialog.close();
			}
		});
		const onHtmx = (e) => {
			if (
				e.type === 'htmx:afterRequest' &&
				e.detail?.successful === undefined &&
				e.detail?.xhr?.status === 0
			) {
				return;
			}
			const pending =
				pendingDeleteAlert?.form === form ? pendingDeleteAlert : null;
			if (pending) {
				pendingDeleteAlert = null;
				setBusy(pending.trigger, false);
			}
			const status = e.detail?.xhr?.status;
			if (
				e.type === 'htmx:sendError' ||
				e.type === 'htmx:timeout' ||
				e.detail?.successful === false ||
				(typeof status === 'number' && status >= 400)
			) {
				if (dialog && status !== 422) {
					revealError(form, errId);
				} else if (!dialog && pending) {
					openDialog(true);
				}
			}
		};
		['htmx:afterRequest', 'htmx:sendError', 'htmx:timeout'].forEach((ev) =>
			form.addEventListener(ev, onHtmx)
		);
		if (
			type === 'delete-access' &&
			node.dataset?.dialogMode === 'alert' &&
			openDeleteAlertDialog(trigger, node, form, host)
		) {
			return true;
		}
		if (!openDialog(false)) {
			clearModalHost(host);
			fallbackToHref(trigger);
			return false;
		}
		return true;
	}

	function autoOpenReplaceCredential() {
		let replaceId = '';
		try {
			replaceId =
				new URL(window.location.href).searchParams.get(
					'replace_credential'
				) || '';
		} catch {
			return;
		}
		const ed = document.querySelector('#ran-booster-credential-editor');
		const form = ed?.querySelector('form');
		const trigger =
			replaceId &&
			ed &&
			!ed.hidden &&
			form?.elements?.['ran_booster[id]']?.value === replaceId
				? Array.from(
						document.querySelectorAll(
							'.ran-booster-open-credential-modal[data-modal="access"]'
						)
					).find(
						(b) => (b.getAttribute('data-id') || '') === replaceId
					)
				: null;
		if (!trigger) {
			return;
		}
		let dialog = null;
		const tryOpen = () => {
			if (dialog || ed.hidden || ed.isConnected === false) {
				return false;
			}
			dialog = openDialogShell(
				trigger,
				form,
				ed,
				() => form.elements['ran_booster[secret]'],
				() => {
					dialog = null;
					ed.remove?.();
				}
			);
			if (!dialog) {
				return false;
			}
			window.htmx?.process?.(form);
			form.querySelector('[data-credential-cancel]')?.addEventListener(
				'click',
				(e) => {
					if (
						dialog &&
						!form.elements['ran_booster[return_page]']?.value
					) {
						e.preventDefault();
						dialog.close();
					}
				}
			);
			ed.hidden = true;
			try {
				const u = new URL(window.location.href);
				[
					'replace_credential',
					'return_page',
					'return_repository',
				].forEach((k) => u.searchParams.delete(k));
				if (u.hash === '#ran-booster-credential-editor') {
					u.hash = '';
				}
				window.history?.replaceState?.(
					window.history.state,
					'',
					u.toString()
				);
			} catch {
				// Keep URL when history rewriting is unavailable.
			}
			return true;
		};
		if (!tryOpen()) {
			window.addEventListener('load', tryOpen, { once: true });
		}
	}

	function resetManualSelect(sel, hint) {
		if (sel) {
			const init = sel.dataset?.initialValue ?? '';
			sel.value = Array.from(sel.options || []).some(
				(o) => o.value === init
			)
				? init
				: sel.options?.[0]?.value || '';
		}
		hide(hint, !(sel?.value || '').startsWith('saved:'));
	}

	function initManualSetupContent(content) {
		if (
			!content ||
			content.dataset?.ranBoosterManualSetupBound === 'true'
		) {
			return manualSetupResets.get(content) || null;
		}
		const [sel, footer, form, tools] = [
			'[data-ran-booster-manual-secret-select]',
			'[data-ran-booster-manual-setup-footer]',
			'[data-ran-booster-manual-secret-form]',
			'[data-webhook-secret-tools]',
		].map((s) => content.querySelector(s));
		const sec = tools?.querySelector('[data-webhook-secret-input]');
		const editable = Boolean(
			form &&
			sel &&
			tools &&
			sec &&
			tools.querySelector('[data-webhook-secret-visibility]') &&
			tools.querySelector('[data-copy-value-button]') &&
			tools.querySelector('[data-copy-value-status]')
		);
		if (!editable && !footer && !sel) {
			return null;
		}
		const hint = content.querySelector(
			'[data-ran-booster-manual-saved-hint]'
		);
		if (content.dataset) {
			content.dataset.ranBoosterManualSetupBound = 'true';
		}
		if (!editable) {
			const ro = {
				footer: null,
				reset: () => resetManualSelect(sel, hint),
				setDialogMode() {
					hide(footer, true);
					resetManualSelect(sel, hint);
				},
			};
			manualSetupResets.set(content, ro);
			ro.reset();
			return ro;
		}
		initWebhookSecretTools(content);
		bindFormErrorClearing(form);
		let inDialog = false;
		const dCancel = footer?.querySelector(
			'[data-ran-booster-manual-secret-cancel]'
		);
		const dSave = footer?.querySelector(
			'[data-ran-booster-manual-secret-save]'
		);
		const [idIn, lblIn, tgtIn, inlineAct] = [
			'[data-ran-booster-manual-secret-id]',
			'[data-ran-booster-manual-secret-label]',
			'[data-ran-booster-manual-secret-target]',
			'[data-ran-booster-manual-secret-actions]',
		].map((s) => form.querySelector(s));
		const initLbl = typeof lblIn?.value === 'string' ? lblIn.value : '';
		const initTgt = typeof tgtIn?.value === 'string' ? tgtIn.value : '';
		const isEdit = (v) => v === '__new__' || v === '__replace__';
		const sync = (gen) => {
			notice()?.clearFieldError?.(sec, { scope: form });
			const box = form.querySelector?.(
				'[data-ran-booster-admin-mutation-error]'
			);
			if (box) {
				box.hidden = true;
				box.removeAttribute?.('role');
				const p = box.querySelector?.(
					'[data-ran-booster-ui-notice-primary]'
				);
				if (p) {
					p.textContent = '';
				}
			}
			const v = sel.value || '';
			const on = isEdit(v);
			if (on) {
				const opt = sel.options?.[sel.selectedIndex]?.dataset;
				if (idIn) {
					idIn.value = opt?.profileId || '';
				}
				const ni =
					opt?.profileNonce !== undefined
						? form.elements?._wpnonce ||
							form.querySelector?.('input[name="_wpnonce"]')
						: null;
				if (ni) {
					ni.value = opt.profileNonce;
				}
				if (lblIn) {
					lblIn.value = opt?.profileLabel || initLbl;
				}
				if (tgtIn) {
					tgtIn.value = opt?.profileTarget || initTgt;
				}
			}
			tools.hidden = !on;
			sec.disabled = !on;
			hide(hint, on || !v.startsWith('saved:'));
			hide(inlineAct, !on || inDialog);
			hide(dCancel, !on);
			hide(dSave, !on);
			if (on && gen) {
				webhookSecretToolResets
					.get(tools)
					?.generate({ resetVisibility: true });
			} else {
				sec.value = '';
				webhookSecretToolResets.get(tools)?.reset();
			}
		};
		const reset = (gen = false) => {
			resetManualSelect(sel, hint);
			sync(Boolean(gen) && isEdit(sel.value));
		};
		sel.addEventListener('change', () => sync(true));
		(
			dCancel ||
			form.querySelector('[data-ran-booster-manual-secret-cancel]')
		)?.addEventListener('click', () =>
			inDialog &&
			isEdit(sel.dataset?.initialValue ?? '') &&
			activeManualDialog
				? activeManualDialog.close()
				: reset(false)
		);
		form.addEventListener('submit', (e) => {
			if (!isEdit(sel.value || '')) {
				e.preventDefault();
				return;
			}
			sec.value = sec.value.trim();
		});
		const state = {
			footer,
			reset,
			setDialogMode(next) {
				inDialog = Boolean(next);
				hide(footer, !inDialog);
				hide(inlineAct, inDialog || !isEdit(sel.value || ''));
			},
		};
		manualSetupResets.set(content, state);
		reset(true);
		return state;
	}
})();
