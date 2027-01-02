/**
 * Masked secret inputs, CSPRNG generators, clipboard/download helpers, manual webhook setup,
 * and declarative same-origin HTMX Provider modals with preload-on-intent and 422 OOB validity sync.
 * Owns `[data-access-secret-tools]`, `[data-webhook-secret-tools]`, `[data-copy-value-tools]`,
 * `[data-support-report-summary-copy]`, `[data-support-report-download]`,
 * declarative `hx-get` / `[data-ran-booster-provider-modal-url]` modal triggers, and `ran-booster:provider-tasks-ready` re-init.
 */
(function () {
	'use strict';
	const { __, sprintf } = wp.i18n;
	const CACHE_TTL = 15000;
	const CACHE_MAX = 8;
	const PRELOAD_DELAY = 65;
	const BUSY_DELAY = 200;
	const MODALS = [
		'access',
		'webhook',
		'delete-access',
		'swap-access',
		'manual-setup',
	];
	const TRIGGER_SEL =
		'.ran-booster-open-credential-modal[data-modal="access"],.ran-booster-open-credential-modal[data-modal="webhook"],.ran-booster-open-delete-credential-modal,.ran-booster-open-swap-credential-modal';
	const BUSY_CLS = 'ran-booster-enhanced-mutation__submitter--busy';
	const MODAL_FORMS =
		/^ran-booster-(access|webhook|delete-access|swap-access)-profile-form$/;

	const clipboardStates = new WeakMap();
	const webhookSecretToolResets = new WeakMap();
	const manualSetupResets = new WeakMap();
	const loadingTimers = new WeakMap();
	const preloadCache = new Map();
	let activeManualDialog = null;
	let pendingDeleteAlert = null;
	let modalOpenSeq = 0;
	let activeModalAbort = null;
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
		preloadCache.forEach((entry) => entry.ctrl?.abort?.());
		preloadCache.clear();
	}

	window.wp.domReady(function () {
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
				if (tr && resolveModalRequest(tr)?.url === preloadPendingKey) {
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
			if (trigger) {
				openProviderModalTrigger(trigger, e);
			}
		},
		true
	);

	document.addEventListener('htmx:beforeRequest', (e) => {
		if (
			e.detail?.target?.id === 'ran-booster-provider-modal-host' &&
			typeof window.ranBoosterOpenDialog !== 'function'
		) {
			e.preventDefault();
		}
	});
	document.addEventListener('htmx:afterRequest', (e) => {
		if ((e.detail?.requestConfig?.verb || 'get').toLowerCase() !== 'get') {
			clearPreload();
		}
	});
	document.addEventListener('htmx:afterSwap', (e) => {
		const target = e.detail?.target;
		if (target?.id === 'ran-booster-provider-profile-region') {
			modalOpenSeq += 1;
			activeModalAbort?.abort?.();
			activeModalAbort = null;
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

	function prefetchProviderModal(e) {
		onPreloadIntent('pointerdown', e);
	}

	function onPreloadIntent(type, e) {
		if (type === 'pointerenter' && e.pointerType === 'touch') {
			return;
		}
		const trigger = e.target?.closest?.(TRIGGER_SEL);
		const req =
			!isOff(trigger) &&
			trigger.getAttribute?.('aria-busy') !== 'true' &&
			typeof window.ranBoosterOpenDialog === 'function' &&
			typeof window.fetch === 'function'
				? resolveModalRequest(trigger)
				: null;
		if (!req) {
			return;
		}
		if (type === 'pointerdown') {
			if (!isMod(e)) {
				cancelPreload();
				fetchModalFragment(req.url).catch(() => {});
			}
			return;
		}
		if (preloadPendingKey !== req.url && !readPreload(req.url)) {
			cancelPreload();
			preloadPendingKey = req.url;
			preloadTimer = window.setTimeout?.(() => {
				preloadTimer = null;
				preloadPendingKey = '';
				fetchModalFragment(req.url).catch(() => {});
			}, PRELOAD_DELAY);
		}
	}

	function initProviderRegion(root) {
		initWebhookSecretTools(root);
		initAccessSecretTools(root);
		initInlineProviderEditors(root);
		initManualWebhookSetup(root);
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
		for (const [k, v] of [
			['aria-label', s.label],
			['title', s.title],
		]) {
			if (v === null) {
				button.removeAttribute(k);
			} else {
				button.setAttribute(k, v);
			}
		}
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
		const q = (s) => document.querySelector(s);
		const [form, pw, cf, details, vis, icon, gen, val] = [
			'[data-portability-export-form]',
			'[data-portability-password]',
			'[data-portability-password-confirmation]',
			'#ran-booster-portability-export-credential-details',
			'[data-portability-password-visibility]',
			'[data-portability-password-visibility-icon]',
			'[data-portability-password-generate]',
			'[data-portability-password-validation]',
		].map(q);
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
				pw.value = '';
				tools.reset();
				cf.value = '';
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
		let firstInvalid = null;
		form.querySelectorAll?.('[data-error-target]')?.forEach((ctrl) => {
			const id = ctrl.getAttribute?.('data-error-target') || '';
			const ind = id
				? doc?.getElementById?.(id) ||
					form.querySelector?.('#' + escCss(id))
				: null;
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
		const box = errId
			? doc?.getElementById?.(errId) ||
				form.querySelector?.('#' + escCss(errId))
			: null;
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
				let req = field.getAttribute('data-required') === '1';
				const raw = active && field.getAttribute('data-kind-meta');
				if (raw) {
					try {
						const m = JSON.parse(raw)?.[kind];
						if (m && typeof m === 'object') {
							req = Boolean(m.required);
							if (['text', 'email', 'url'].includes(m.type)) {
								inp.type = m.type;
							}
							if (typeof m.placeholder === 'string') {
								inp.placeholder = m.placeholder;
							}
							const first =
								field.querySelector?.('label')?.childNodes?.[0];
							if (
								typeof m.label === 'string' &&
								first?.nodeType === 3
							) {
								first.textContent = m.label + ' ';
							}
							const hId = inp.id ? `${inp.id}-help` : '';
							const help = hId
								? field.querySelector?.('#' + escCss(hId)) ||
									(
										field.ownerDocument || document
									)?.getElementById?.(hId)
								: null;
							if (help) {
								const d =
									typeof m.description === 'string'
										? m.description
										: '';
								help.textContent = d;
								help.hidden = !d;
								notice()?.updateDescribedBy?.(
									inp,
									hId,
									Boolean(d)
								);
							}
						}
					} catch {
						// Ignore malformed metadata and keep defaults.
					}
				}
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
						/* translators: %s: required field label. */
						__('%s (required)', 'ran-booster'),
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
					updateWebhookFields(node);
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

	function resolveModalRequest(trigger) {
		let modal = trigger.getAttribute?.('data-modal') || '';
		if (
			trigger.classList?.contains(
				'ran-booster-open-delete-credential-modal'
			)
		) {
			modal = 'delete-access';
		} else if (
			trigger.classList?.contains(
				'ran-booster-open-swap-credential-modal'
			)
		) {
			modal = 'swap-access';
		}
		const region =
			trigger.closest?.('#ran-booster-provider-profile-region') ||
			document.getElementById?.('ran-booster-provider-profile-region');
		const hxUrl = trigger.getAttribute?.('hx-get') || '';
		const base =
			hxUrl ||
			trigger.getAttribute?.('data-modal-url') ||
			region?.getAttribute?.('data-ran-booster-provider-modal-url') ||
			'';
		if (!base || !MODALS.includes(modal)) {
			return null;
		}
		try {
			const u = new URL(base, window.location.href);
			if (u.origin !== window.location.origin) {
				return null;
			}
			if (!hxUrl) {
				u.searchParams.set('modal', modal);
				const id = trigger.getAttribute?.('data-id') || '';
				if (id) {
					u.searchParams.set('id', id);
				}
			}
			return { modal, url: u.toString(), region };
		} catch {
			return null;
		}
	}

	function readPreload(url) {
		const hit = preloadCache.get(url);
		if (!hit || hit.expiresAt <= Date.now()) {
			preloadCache.delete(url);
			return null;
		}
		return hit;
	}

	function fetchModalFragment(url, signal = undefined) {
		const hit = readPreload(url);
		if (hit) {
			return hit.promise;
		}
		if (preloadCache.size >= CACHE_MAX) {
			preloadCache.delete(preloadCache.keys().next().value);
		}
		const ctrl =
			!signal && typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		const promise = window
			.fetch(url, {
				method: 'GET',
				credentials: 'same-origin',
				headers: { 'HX-Request': 'true' },
				...(signal || ctrl?.signal
					? { signal: signal || ctrl.signal }
					: {}),
			})
			.then((res) => {
				if (!res?.ok || res.redirected) {
					throw new Error('modal_fetch_failed');
				}
				return res.text();
			})
			.catch((err) => {
				if (preloadCache.get(url)?.promise === promise) {
					preloadCache.delete(url);
				}
				throw err;
			});
		if (!signal) {
			preloadCache.set(url, {
				promise,
				ctrl,
				expiresAt: Date.now() + CACHE_TTL,
			});
		}
		return promise;
	}

	function waitForDialogOverlay(needsAlert) {
		const ready = () => {
			const m = window.ranBoosterUiMount;
			return typeof m?.resolve === 'function'
				? Boolean(
						m.resolve(
							needsAlert ? 'AlertDialog' : 'Dialog',
							needsAlert
								? ['Root', 'Popup']
								: ['Root', 'Popup', 'Header', 'Title']
						)
					)
				: typeof window.ranBoosterOpenDialog === 'function';
		};
		if (ready()) {
			return Promise.resolve(true);
		}
		return new Promise((resolve) => {
			const deadline = Date.now() + 3000;
			let timer = null;
			const done = (ok) => {
				window.clearTimeout?.(timer);
				document.removeEventListener?.('ran-booster:ui-ready', check);
				window.removeEventListener?.('load', check);
				resolve(ok);
			};
			const check = () => {
				if (ready()) {
					done(true);
				} else if (Date.now() >= deadline) {
					done(false);
				} else {
					timer = window.setTimeout?.(check, 25);
				}
			};
			timer = window.setTimeout?.(check, 25);
			document.addEventListener?.('ran-booster:ui-ready', check);
			window.addEventListener?.('load', check);
		});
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

	function openLoadedModal(trigger, node, type, host) {
		const form = bindModalBehaviors(node, type);
		if (!form) {
			return false;
		}
		const cancel = form.querySelector(
			'[data-credential-cancel],[data-webhook-cancel],[data-delete-credential-cancel],[data-swap-credential-cancel]'
		);
		const errId = errIdFor(form);
		let dialog = null;
		const clearHost = () => {
			if (host && typeof window.CustomEvent === 'function') {
				host.dispatchEvent?.(
					new window.CustomEvent('htmx:beforeCleanupElement', {
						bubbles: true,
						detail: { elt: host },
					})
				);
			}
			host?.replaceChildren?.();
		};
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
				clearHost();
			});
			if (dialog && focusErr) {
				revealError(form, errId);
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
		if (type === 'delete-access' && node.dataset?.dialogMode === 'alert') {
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
			const ok = Boolean(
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
					clearHost,
					{
						confirmButtonText: __('Delete', 'ran-booster'),
						intent: 'irreversible',
						details,
					}
				)
			);
			return ok || openDialog(false);
		}
		return openDialog(false);
	}

	async function openProviderModalTrigger(trigger, event) {
		if (isMod(event)) {
			return;
		}
		if (
			isOff(trigger) ||
			trigger.getAttribute?.('aria-busy') === 'true' ||
			pendingDeleteAlert
		) {
			event.preventDefault();
			event.stopImmediatePropagation?.();
			return;
		}
		const req =
			typeof window.ranBoosterOpenDialog === 'function' &&
			typeof window.fetch === 'function'
				? resolveModalRequest(trigger)
				: null;
		if (!req) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation?.();
		const seq = ++modalOpenSeq;
		activeModalAbort?.abort?.();
		const ctrl =
			typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		activeModalAbort = ctrl;
		const promise = fetchModalFragment(req.url, ctrl?.signal);
		preloadCache.delete(req.url);
		setBusy(trigger, true, BUSY_DELAY);
		try {
			const html = await promise;
			if (seq !== modalOpenSeq || trigger.isConnected === false) {
				return;
			}
			const sel = `[data-provider-modal="${req.modal}"]`;
			const tpl =
				typeof html === 'string' && html.trim()
					? document.createElement?.('template')
					: null;
			let fragment = null;
			let previewNode = null;
			if (tpl?.content && 'innerHTML' in tpl) {
				tpl.innerHTML = html;
				previewNode = tpl.content.querySelector?.(sel);
				fragment = previewNode ? tpl.content : null;
			}
			if (
				!fragment &&
				!(
					typeof html === 'string' &&
					html.includes(`data-provider-modal="${req.modal}"`)
				)
			) {
				throw new Error('invalid_modal_fragment');
			}
			const needsAlert =
				req.modal === 'delete-access' &&
				(previewNode?.dataset?.dialogMode === 'alert' ||
					html.includes('data-dialog-mode="alert"'));
			const ready = await waitForDialogOverlay(needsAlert);
			if (seq !== modalOpenSeq || trigger.isConnected === false) {
				return;
			}
			const host =
				ready &&
				(req.region?.querySelector?.(
					'[data-ran-booster-provider-modal-host]'
				) ||
					document.getElementById?.(
						'ran-booster-provider-modal-host'
					));
			if (!host) {
				throw new Error('modal_host_unavailable');
			}
			document
				.querySelectorAll?.(
					'#ran-booster-credential-editor,#ran-booster-webhook-editor,[data-provider-modal]'
				)
				?.forEach((el) => {
					if (el !== host && !host.contains?.(el) && el.hidden) {
						el.remove?.();
					}
				});
			if (fragment && host.replaceChildren) {
				host.replaceChildren(fragment);
			} else {
				host.innerHTML = html;
			}
			const node = host.querySelector?.(sel);
			if (!node) {
				host.replaceChildren?.();
				throw new Error('invalid_modal_node');
			}
			window.htmx?.process?.(host);
			if (!openLoadedModal(trigger, node, req.modal, host)) {
				host.replaceChildren?.();
				throw new Error('modal_open_failed');
			}
		} catch {
			if (
				seq === modalOpenSeq &&
				trigger.isConnected !== false &&
				trigger.href
			) {
				window.location.assign(trigger.href);
			}
		} finally {
			if (activeModalAbort === ctrl) {
				activeModalAbort = null;
			}
			if (pendingDeleteAlert?.trigger !== trigger) {
				setBusy(trigger, false);
			}
		}
	}

	function initInlineProviderEditors(root) {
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
		const q = (s) => content.querySelector(s);
		const [sel, footer, form, tools] = [
			'[data-ran-booster-manual-secret-select]',
			'[data-ran-booster-manual-setup-footer]',
			'[data-ran-booster-manual-secret-form]',
			'[data-webhook-secret-tools]',
		].map(q);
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
		const hint = q('[data-ran-booster-manual-saved-hint]');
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
		const errBox = () =>
			form.querySelector?.('[data-ran-booster-admin-mutation-error]') ||
			null;
		const sync = (gen) => {
			notice()?.clearFieldError?.(sec, { scope: form });
			const box = errBox();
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
		const initErr = errBox();
		let pendingErr =
			sec.getAttribute?.('aria-invalid') === 'true' ||
			Boolean(
				initErr &&
				!initErr.hidden &&
				String(
					initErr.querySelector?.(
						'[data-ran-booster-ui-notice-primary]'
					)?.textContent ||
						initErr.textContent ||
						''
				).trim()
			);
		const state = {
			footer,
			reset,
			consumePendingServerError: () =>
				pendingErr ? !(pendingErr = false) : false,
			setDialogMode(next) {
				inDialog = Boolean(next);
				hide(footer, !inDialog);
				hide(inlineAct, inDialog || !isEdit(sel.value || ''));
			},
		};
		manualSetupResets.set(content, state);
		if (!pendingErr) {
			reset(!content.closest?.('[data-ran-booster-manual-setup-source]'));
		}
		return state;
	}

	function initManualWebhookSetup(root = document) {
		root.querySelectorAll?.(
			'[data-ran-booster-manual-setup-content]'
		).forEach(initManualSetupContent);
		root.querySelectorAll?.('[data-ran-booster-manual-setup-open]').forEach(
			(btn) => {
				if (btn.dataset?.ranBoosterManualSetupOpenBound === 'true') {
					return;
				}
				if (btn.dataset) {
					btn.dataset.ranBoosterManualSetupOpenBound = 'true';
				}
				btn.addEventListener('click', () => {
					const src = !isOff(btn)
						? (
								btn.closest?.(
									'.ran-booster-repository-webhook-section'
								) || document
							).querySelector?.(
								'[data-ran-booster-manual-setup-source]'
							)
						: null;
					const content = src?.querySelector?.(
						'[data-ran-booster-manual-setup-content]'
					);
					if (!content) {
						return;
					}
					const state = initManualSetupContent(content);
					const keepErr = Boolean(
						state?.consumePendingServerError?.()
					);
					state?.setDialogMode(true);
					if (!keepErr) {
						state?.reset(true);
					}
					const handle = window.ranBoosterOpenDialog?.(btn, content, {
						title: __('Manual setup', 'ran-booster'),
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
						},
					});
					if (handle) {
						activeManualDialog = handle;
						return;
					}
					state?.setDialogMode(false);
					if (!keepErr) {
						state?.reset(true);
					}
					src.classList.toggle('hide-if-js');
				});
			}
		);
	}
})();
