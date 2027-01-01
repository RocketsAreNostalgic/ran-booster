/**
 * Masked secret inputs, CSPRNG generators, clipboard/download helpers, manual webhook setup,
 * and on-demand same-origin HTMX Provider modal loading with `pointerdown` prefetch.
 * Owns `[data-access-secret-tools]`, `[data-webhook-secret-tools]`, `[data-copy-value-tools]`,
 * `[data-support-report-summary-copy]`, `[data-support-report-download]`,
 * `[data-ran-booster-provider-modal-url]` modal triggers, and `ran-booster:provider-tasks-ready` re-init.
 */
(function () {
	'use strict';
	const { __, sprintf } = wp.i18n;
	const CACHE_TTL = 15000;
	const CACHE_MAX = 4;
	const TRIGGER_SEL =
		'.ran-booster-open-credential-modal[data-modal="access"],.ran-booster-open-credential-modal[data-modal="webhook"],.ran-booster-open-delete-credential-modal,.ran-booster-open-swap-credential-modal';

	const clipboardStates = new WeakMap();
	const webhookSecretToolResets = new WeakMap();
	const manualSetupResets = new WeakMap();
	const prefetchCache = new Map();
	let activeManualDialog = null;
	let pendingDeleteAlert = null;
	let modalOpenSeq = 0;
	let activeModalAbort = null;

	const notice = () => window.ranBoosterNotice;
	const hide = (el, on) => el && (el.hidden = Boolean(on));
	const isMod = (e) =>
		Boolean(
			e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button > 0
		);
	const isOff = (el) =>
		!el || el.disabled || el.getAttribute?.('aria-disabled') === 'true';
	const setBusy = (el, on) => {
		if (!el) {
			return;
		}
		el.classList.toggle(
			'ran-booster-enhanced-mutation__submitter--busy',
			on
		);
		['aria-busy', 'aria-disabled'].forEach((a) =>
			on ? el.setAttribute(a, 'true') : el.removeAttribute(a)
		);
	};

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
	document.addEventListener('htmx:afterSwap', (e) => {
		const target = e.detail?.target;
		if (target?.id !== 'ran-booster-provider-profile-region') {
			return;
		}
		modalOpenSeq += 1;
		activeModalAbort?.abort?.();
		activeModalAbort = null;
		prefetchCache.clear();
		pendingDeleteAlert = null;
		initProviderRegion(
			document.getElementById?.('ran-booster-provider-profile-region') ||
				target
		);
	});
	window.addEventListener?.('pagehide', () => prefetchCache.clear());
	document.addEventListener('click', confirmDelegatedSubmit, true);
	document.addEventListener('pointerdown', prefetchProviderModal);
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
	document.addEventListener('click', (e) => {
		const copy = e.target.closest?.('[data-copy-value-button]');
		if (copy) {
			return copyToClipboard(copy);
		}
		const sum = e.target.closest?.('[data-support-report-summary-copy]');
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
	});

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
		const intent =
			raw === 'irreversible' || raw === 'warning' ? raw : 'default';
		const opened =
			Boolean(title) &&
			Boolean(
				window.ranBoosterOpenDialog?.confirm?.(
					btn,
					title,
					msg,
					() => {
						if (btn.isConnected === false || isOff(btn)) {
							return;
						}
						setC('1');
						bypassed.add(btn);
						btn.click();
					},
					() => setC('0'),
					{
						confirmButtonText:
							btn.getAttribute('data-confirm-action') || '',
						intent,
					}
				)
			);
		if (opened) {
			event.preventDefault();
			event.stopPropagation?.();
			return;
		}
		// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
		if (!window.confirm(msg)) {
			setC('0');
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
		try {
			if (typeof window.navigator?.clipboard?.writeText !== 'function') {
				throw new Error();
			}
			await window.navigator.clipboard.writeText(text);
			if (!live()) {
				if (s.generation === gen) {
					resetClipboard(button);
				}
				return;
			}
			s.pending = false;
			const copied =
				(summary && button.dataset?.copiedMessage) ||
				status.dataset?.copiedMessage ||
				'';
			if (summary) {
				status.textContent = copied;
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
			status.textContent = copied;
			s.timer = window.setTimeout(() => resetClipboard(button), 2000);
		} catch {
			if (!live()) {
				if (s.generation === gen) {
					resetClipboard(button);
				}
				return;
			}
			s.pending = false;
			s.observer?.disconnect();
			s.observer = null;
			const fallback = __(
				'Clipboard access failed. Select the value and use your browser copy command.',
				'ran-booster'
			);
			status.classList.remove('screen-reader-text');
			if (summary) {
				status.textContent =
					button.dataset?.copyFailedMessage || fallback;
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
					(masked && status.dataset.copyMaskedFailedMessage) ||
					fallback;
			}
			status.textContent = msg;
		}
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

	function initGeneratedSecretTools(opts) {
		const {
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
		} = opts;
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
				const failed = status.dataset.copyFailedMessage;
				const masked = status.dataset.copyMaskedFailedMessage;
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
		const form = q('[data-portability-export-form]');
		const pw = q('[data-portability-password]');
		const cf = q('[data-portability-password-confirmation]');
		const details = document.getElementById(
			'ran-booster-portability-export-credential-details'
		);
		const vis = q('[data-portability-password-visibility]');
		const icon = q('[data-portability-password-visibility-icon]');
		const gen = q('[data-portability-password-generate]');
		const root = pw?.closest('[data-copy-value-tools]');
		const copy = root?.querySelector('[data-copy-value-button]');
		const status = root?.querySelector('[data-copy-value-status]');
		const val = q('[data-portability-password-validation]');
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
		const clearErr = () => {
			notice()?.clearFieldError?.(pw);
			notice()?.clearFieldError?.(cf);
		};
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
			const q = (s) => el.querySelector(s);
			const sec = q('[data-webhook-secret-input]');
			const vis = q('[data-webhook-secret-visibility]');
			const icon = q('[data-webhook-secret-visibility-icon]');
			const copy = q('[data-copy-value-button]');
			const status = q('[data-copy-value-status]');
			if (!sec || !vis || !icon || !copy || !status) {
				return;
			}
			const gen = q('[data-webhook-secret-generate]');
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

	const utcToday = (inp) => {
		const now = new Date().toISOString().slice(0, 10);
		const min = inp?.dataset?.selfDestructMin || '';
		return /^\d{4}-\d{2}-\d{2}$/.test(min) && min > now ? min : now;
	};

	const isHttpUrl = (v) => {
		if (/[\x00-\x1f\x7f\s]/.test(v) || /^https?:\/\/[^/?#]*@/i.test(v)) {
			return false;
		}
		try {
			const u = new URL(v);
			return (
				(u.protocol === 'http:' || u.protocol === 'https:') &&
				Boolean(u.hostname) &&
				!u.username &&
				!u.password
			);
		} catch {
			return false;
		}
	};

	function hostChanged(form) {
		const cur = form.elements['ran_booster[kind]']?.value || '';
		const orig =
			form.elements['ran_booster[kind]']?.dataset?.originalKind || '';
		return Array.from(
			form.querySelectorAll?.('.ran-booster-credential-config-field') ||
				[]
		).some((f) => {
			const ks = (f.getAttribute('data-host-determining-kinds') || '')
				.split(',')
				.filter(Boolean);
			if (!ks.length) {
				return false;
			}
			const inCur = ks.includes(cur);
			if (inCur !== (orig !== '' && ks.includes(orig))) {
				return true;
			}
			const inp = inCur && f.querySelector('input');
			return (
				inCur &&
				((orig !== '' && cur !== orig) ||
					(inp?.value || '').trim() !==
						(inp?.dataset?.originalValue || '').trim())
			);
		});
	}

	function validateProviderForm(type, form) {
		const errs = [];
		const add = (control, message) => errs.push({ control, message });
		const e = form.elements;
		if (type === 'delete-access' || type === 'swap-access') {
			const r = e['ran_booster[replacement_id]'];
			if (r && !r.disabled && !r.value.trim()) {
				add(
					r,
					type === 'delete-access'
						? __(
								'Choose a replacement before deleting.',
								'ran-booster'
							)
						: __(
								'Choose a replacement credential before swapping.',
								'ran-booster'
							)
				);
			}
			return errs;
		}
		if (e['ran_booster[label]']?.value.trim() === '') {
			add(
				e['ran_booster[label]'],
				__('Enter a label for this credential.', 'ran-booster')
			);
		}
		if (type === 'webhook') {
			if (e['ran_booster[scope]'] && !e['ran_booster[scope]'].value) {
				add(
					e['ran_booster[scope]'],
					__(
						'Choose a supported webhook secret scope.',
						'ran-booster'
					)
				);
			}
			const t = e['ran_booster[target]'];
			if (t && !t.disabled && t.required && !t.value.trim()) {
				add(
					t,
					__(
						'Enter the target for this webhook secret scope.',
						'ran-booster'
					)
				);
			}
			const s = e['ran_booster[secret]'];
			const v = s?.value.trim() || '';
			if (s?.required && !v) {
				add(s, __('Enter the webhook secret.', 'ran-booster'));
			} else if (v && v.length < 32) {
				add(
					s,
					__(
						'Enter a webhook secret of at least 32 characters.',
						'ran-booster'
					)
				);
			} else if (v.length > 512) {
				add(
					s,
					__(
						'Enter a webhook secret of at most 512 characters.',
						'ran-booster'
					)
				);
			}
			return errs;
		}
		if (e['ran_booster[kind]'] && !e['ran_booster[kind]'].value) {
			add(
				e['ran_booster[kind]'],
				__('Choose a supported credential type.', 'ran-booster')
			);
		}
		const exp = e['ran_booster[expires_on]'];
		const sd = e['ran_booster[self_destruct]']?.checked;
		const ev = exp?.value.trim() || '';
		if (exp && sd && !ev) {
			add(
				exp,
				__(
					'Enter an expiry / removal date before enabling automatic removal.',
					'ran-booster'
				)
			);
		} else if (exp && ev) {
			if (!/^\d{4}-\d{2}-\d{2}$/.test(ev)) {
				add(
					exp,
					__('Enter a valid expiry / removal date.', 'ran-booster')
				);
			} else if (exp.max && ev > exp.max) {
				add(
					exp,
					__(
						'The expiry / removal date cannot be later than the expiry reported by the Git provider.',
						'ran-booster'
					)
				);
			} else if (sd && ev < (exp.min = utcToday(exp))) {
				add(
					exp,
					__(
						'The automatic removal date must be today or a future date (UTC).',
						'ran-booster'
					)
				);
			}
		}
		form.querySelectorAll?.(
			'.ran-booster-credential-config-field input:not(:disabled)'
		)?.forEach((inp) => {
			const v = inp.value.trim();
			if (inp.required && !v) {
				add(
					inp,
					__(
						'Complete every required credential field.',
						'ran-booster'
					)
				);
			} else if (
				inp.type === 'email' &&
				v &&
				(inp.validity?.typeMismatch ||
					!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v))
			) {
				add(
					inp,
					__('Enter a valid account email address.', 'ran-booster')
				);
			} else if (inp.type === 'url' && v && !isHttpUrl(v)) {
				add(inp, __('Enter a valid URL.', 'ran-booster'));
			}
		});
		const sec = e['ran_booster[secret]'];
		const hc = Boolean(e['ran_booster[id]']?.value) && hostChanged(form);
		if (sec && (sec.required || hc) && !sec.value.trim()) {
			add(
				sec,
				hc
					? __(
							'Enter the credential secret again when changing a host setting.',
							'ran-booster'
						)
					: __('Enter the credential secret.', 'ran-booster')
			);
		}
		return errs;
	}

	function clearNotice(el, form, errId) {
		if (el) {
			el.hidden = true;
			el.removeAttribute?.('role');
			const p = el.querySelector?.(
				'[data-ran-booster-ui-notice-primary]'
			);
			if (p) {
				p.textContent = '';
			}
			notice()?.clearFieldErrorSummary?.(el);
		}
		if (errId && form?.getAttribute?.('aria-describedby') === errId) {
			form.removeAttribute('aria-describedby');
		}
	}

	function bindModalValidation(form, type) {
		if (!form || form.dataset?.ranBoosterValidationBound === 'true') {
			return;
		}
		if (form.dataset) {
			form.dataset.ranBoosterValidationBound = 'true';
		}
		const errId = (
			form.getAttribute?.('data-ran-booster-error-target') || ''
		).replace(/^#/, '');
		form.noValidate = true;
		const clearOne = (ev) =>
			ev.target?.getAttribute?.('data-error-target') &&
			notice()?.clearFieldError?.(ev.target, { scope: form });
		form.addEventListener('input', clearOne);
		form.addEventListener('change', clearOne);
		form.addEventListener(
			'submit',
			(ev) => {
				prefetchCache.clear();
				notice()?.clearFieldErrors?.(form);
				const box = errId
					? form.querySelector?.('#' + window.CSS.escape(errId))
					: null;
				const errs = validateProviderForm(type, form);
				if (!errs.length) {
					clearNotice(box, form, errId);
					return;
				}
				ev.preventDefault();
				ev.stopImmediatePropagation?.();
				errs.forEach(({ control, message }) =>
					notice()?.setFieldError?.(control, message, { scope: form })
				);
				clearNotice(box, form, errId);
				const summary = __(
					'Review the highlighted fields before saving.',
					'ran-booster'
				);
				if (box && errs.length > 1) {
					const p = box.querySelector?.(
						'[data-ran-booster-ui-notice-primary]'
					);
					if (p) {
						p.textContent = summary;
					}
					notice()?.renderFieldErrorSummary?.(box, errs, {
						onSelect: (entry, click) => {
							click.preventDefault();
							entry.control?.focus?.();
						},
					});
					box.hidden = false;
					form.setAttribute('aria-describedby', errId);
				}
				window.ranBoosterAnnounce?.(
					errs.length > 1 ? summary : errs[0].message,
					'assertive',
					box
				);
				errs[0].control.focus?.();
			},
			true
		);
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
							const hId = inp.id ? inp.id + '-help' : '';
							const help = hId
								? field.querySelector?.(
										'#' + window.CSS.escape(hId)
									) ||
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
			inp.min = utcToday(inp);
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
		bindModalValidation(form, type);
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
					{
						scope: form,
					}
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
						{
							scope: form,
						}
					);
				}
			);
			form.querySelector(
				'[data-webhook-secret-generate]'
			)?.addEventListener('click', () =>
				notice()?.clearFieldError?.(
					form.elements['ran_booster[secret]'],
					{
						scope: form,
					}
				)
			);
		} else {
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
				const u = Number.parseInt(
					node.dataset?.swapUsageTotal || '0',
					10
				);
				if (p === 'swap' && isPub && u <= 0) {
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
		const base =
			trigger.getAttribute?.('data-modal-url') ||
			region?.getAttribute?.('data-ran-booster-provider-modal-url') ||
			'';
		if (
			!base ||
			!['access', 'webhook', 'delete-access', 'swap-access'].includes(
				modal
			)
		) {
			return null;
		}
		try {
			const u = new URL(base, window.location.href);
			if (u.origin !== window.location.origin) {
				return null;
			}
			u.searchParams.set('modal', modal);
			const id = trigger.getAttribute?.('data-id') || '';
			if (id) {
				u.searchParams.set('id', id);
			}
			return { modal, url: u.toString(), region };
		} catch {
			return null;
		}
	}

	function fetchModalFragment(url, signal = undefined) {
		const now = Date.now();
		const hit = prefetchCache.get(url);
		if (hit && hit.expiresAt > now) {
			return hit.promise;
		}
		prefetchCache.delete(url);
		if (prefetchCache.size >= CACHE_MAX) {
			prefetchCache.delete(prefetchCache.keys().next().value);
		}
		const fetchOptions = {
			method: 'GET',
			credentials: 'same-origin',
			headers: { 'HX-Request': 'true' },
		};
		if (signal) {
			fetchOptions.signal = signal;
		}
		const promise = window
			.fetch(url, fetchOptions)
			.then((res) => {
				if (!res?.ok || res.redirected) {
					throw new Error('modal_fetch_failed');
				}
				return res.text();
			})
			.catch((err) => {
				if (prefetchCache.get(url)?.promise === promise) {
					prefetchCache.delete(url);
				}
				throw err;
			});
		if (!signal) {
			prefetchCache.set(url, { promise, expiresAt: now + CACHE_TTL });
		}
		return promise;
	}

	function parseModalFragment(html, expectedModal) {
		if (typeof html !== 'string' || !html.trim()) {
			return null;
		}
		const selector = `[data-provider-modal="${expectedModal}"]`;
		if (typeof document.createElement === 'function') {
			const template = document.createElement('template');
			if (template && template.content && 'innerHTML' in template) {
				template.innerHTML = html;
				const node = template.content.querySelector?.(selector);
				return node ? { fragment: template.content, node } : null;
			}
		}
		if (typeof window.DOMParser === 'function') {
			const parsed = new window.DOMParser().parseFromString(
				html,
				'text/html'
			);
			const node = parsed?.body?.querySelector?.(selector);
			return node ? { html, node } : null;
		}
		return html.includes(`data-provider-modal="${expectedModal}"`)
			? { html, node: null }
			: null;
	}

	function removeStaleInlineModals(host, expectedModal) {
		document
			.querySelectorAll?.(
				'#ran-booster-credential-editor,#ran-booster-webhook-editor,[data-provider-modal]'
			)
			?.forEach((el) => {
				if (el === host || host?.contains?.(el)) {
					return;
				}
				const modalType =
					el.getAttribute?.('data-provider-modal') ||
					el.getAttribute?.('data-credential-modal') ||
					'';
				if (el.hidden || modalType === expectedModal) {
					el.remove?.();
				}
			});
	}

	function prefetchProviderModal(e) {
		if (
			isMod(e) ||
			typeof window.ranBoosterOpenDialog !== 'function' ||
			typeof window.fetch !== 'function'
		) {
			return;
		}
		const trigger = e.target?.closest?.(TRIGGER_SEL);
		if (isOff(trigger) || trigger.getAttribute?.('aria-busy') === 'true') {
			return;
		}
		const req = resolveModalRequest(trigger);
		if (req) {
			fetchModalFragment(req.url).catch(() => {});
		}
	}

	function isDialogOverlayReady(needsAlert) {
		const mount = window.ranBoosterUiMount;
		if (typeof mount?.resolve !== 'function') {
			return typeof window.ranBoosterOpenDialog === 'function';
		}
		const name = needsAlert ? 'AlertDialog' : 'Dialog';
		const parts = needsAlert
			? ['Root', 'Popup']
			: ['Root', 'Popup', 'Header', 'Title'];
		return Boolean(mount.resolve(name, parts));
	}

	function waitForDialogOverlay(needsAlert) {
		if (isDialogOverlayReady(needsAlert)) {
			return Promise.resolve(true);
		}
		const hasTimer = typeof window.setTimeout === 'function';
		return new Promise((resolve) => {
			const deadline = Date.now() + 3000;
			let timer = null;
			const done = (ready) => {
				if (timer !== null) {
					window.clearTimeout?.(timer);
				}
				document.removeEventListener?.('ran-booster:ui-ready', check);
				window.removeEventListener?.('load', check);
				resolve(ready);
			};
			const check = () => {
				if (isDialogOverlayReady(needsAlert)) {
					done(true);
					return;
				}
				if (Date.now() >= deadline) {
					done(false);
					return;
				}
				if (hasTimer) {
					timer = window.setTimeout(check, 25);
				}
			};
			if (hasTimer) {
				timer = window.setTimeout(check, 25);
			}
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
		const box = errId
			? form?.querySelector?.(
					'#' +
						(window.CSS?.escape ? window.CSS.escape(errId) : errId)
				)
			: null;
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
		const errId = (
			form.getAttribute?.('data-ran-booster-error-target') || ''
		).replace(/^#/, '');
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
					return form.querySelector('#' + errId) || cancel;
				}
				if (type === 'delete-access') {
					return cancel;
				}
				if (type === 'swap-access') {
					const s = form.elements['ran_booster[replacement_id]'];
					return s && !s.disabled ? s : cancel;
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
			const failed =
				e.type === 'htmx:sendError' ||
				e.type === 'htmx:timeout' ||
				e.detail?.successful === false ||
				(typeof e.detail?.xhr?.status === 'number' &&
					e.detail.xhr.status >= 400);
			if (!failed) {
				return;
			}
			if (dialog) {
				revealError(form, errId);
			} else if (pending) {
				openDialog(true);
			}
		};
		['htmx:afterRequest', 'htmx:sendError', 'htmx:timeout'].forEach((ev) =>
			form.addEventListener(ev, onHtmx)
		);
		if (type === 'delete-access' && node.dataset?.dialogMode === 'alert') {
			const desc =
				form
					.querySelector(
						'#ran-booster-delete-access-modal-description'
					)
					?.textContent?.trim() || '';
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
					desc,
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
			return;
		}
		if (
			typeof window.ranBoosterOpenDialog !== 'function' ||
			typeof window.fetch !== 'function'
		) {
			return;
		}
		const req = resolveModalRequest(trigger);
		if (!req) {
			return;
		}
		event.preventDefault();
		const fallback = trigger.href;
		const seq = ++modalOpenSeq;
		activeModalAbort?.abort?.();
		const controller =
			typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		activeModalAbort = controller;
		const promise = fetchModalFragment(req.url, controller?.signal);
		prefetchCache.delete(req.url);
		setBusy(trigger, true);
		try {
			const html = await promise;
			if (seq !== modalOpenSeq || trigger.isConnected === false) {
				return;
			}
			const parsed = parseModalFragment(html, req.modal);
			if (!parsed) {
				throw new Error('invalid_modal_fragment');
			}
			const needsAlert =
				req.modal === 'delete-access' &&
				(parsed.node?.dataset?.dialogMode === 'alert' ||
					html.includes('data-dialog-mode="alert"'));
			const overlayReady = await waitForDialogOverlay(needsAlert);
			if (seq !== modalOpenSeq || trigger.isConnected === false) {
				return;
			}
			if (!overlayReady) {
				throw new Error('modal_overlay_unavailable');
			}
			let host =
				req.region?.querySelector?.(
					'[data-ran-booster-provider-modal-host]'
				) ||
				document.getElementById?.('ran-booster-provider-modal-host');
			if (!host && req.region?.appendChild) {
				host = document.createElement('div');
				host.id = 'ran-booster-provider-modal-host';
				host.setAttribute('data-ran-booster-provider-modal-host', '');
				host.hidden = true;
				req.region.appendChild(host);
			}
			if (!host) {
				throw new Error('missing_modal_host');
			}
			removeStaleInlineModals(host, req.modal);
			if (parsed.fragment && typeof host.replaceChildren === 'function') {
				host.replaceChildren(parsed.fragment);
			} else {
				host.innerHTML = parsed.html;
			}
			const selector = `[data-provider-modal="${req.modal}"]`;
			const node =
				host.querySelector?.(selector) ||
				host.querySelector?.('[data-provider-modal]');
			if (
				!node ||
				(node.getAttribute?.('data-provider-modal') || '') !== req.modal
			) {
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
				fallback
			) {
				window.location.assign(fallback);
			}
		} finally {
			if (activeModalAbort === controller) {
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
		const sel = q('[data-ran-booster-manual-secret-select]');
		const footer = q('[data-ran-booster-manual-setup-footer]');
		const form = q('[data-ran-booster-manual-secret-form]');
		const tools = q('[data-webhook-secret-tools]');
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
		if (content.dataset) {
			content.dataset.ranBoosterManualSetupBound = 'true';
		}
		const hint = q('[data-ran-booster-manual-saved-hint]');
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
		let inDialog = false;
		const dCancel = footer?.querySelector(
			'[data-ran-booster-manual-secret-cancel]'
		);
		const dSave = footer?.querySelector(
			'[data-ran-booster-manual-secret-save]'
		);
		const idIn = form.querySelector('[data-ran-booster-manual-secret-id]');
		const lblIn = form.querySelector(
			'[data-ran-booster-manual-secret-label]'
		);
		const tgtIn = form.querySelector(
			'[data-ran-booster-manual-secret-target]'
		);
		const inlineAct = form.querySelector(
			'[data-ran-booster-manual-secret-actions]'
		);
		const initLbl = typeof lblIn?.value === 'string' ? lblIn.value : '';
		const initTgt = typeof tgtIn?.value === 'string' ? tgtIn.value : '';
		const isEdit = (v) => v === '__new__' || v === '__replace__';
		const errBox = () =>
			form.querySelector?.('[data-ran-booster-admin-mutation-error]') ||
			null;
		const clearErr = () => {
			notice()?.clearFieldError?.(sec, { scope: form });
			clearNotice(errBox(), form, '');
		};
		const sync = (gen) => {
			clearErr();
			const v = sel.value || '';
			const on = isEdit(v);
			if (on) {
				const opt = sel.options?.[sel.selectedIndex]?.dataset;
				if (idIn) {
					idIn.value = opt?.profileId || '';
				}
				if (opt?.profileNonce !== undefined) {
					const ni =
						form.elements?._wpnonce ||
						form.querySelector?.('input[name="_wpnonce"]');
					if (ni) {
						ni.value = opt.profileNonce;
					}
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
		sec.addEventListener('input', () =>
			notice()?.clearFieldError?.(sec, { scope: form })
		);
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
			clearErr();
			sec.value = sec.value.trim();
			const v = sec.value;
			let msg = '';
			if (!v) {
				msg = __('Enter the webhook secret.', 'ran-booster');
			} else if (v.length < 32 || v.length > 512) {
				msg = __(
					'Webhook secrets must be between 32 and 512 characters.',
					'ran-booster'
				);
			}
			if (msg) {
				e.preventDefault();
				e.stopImmediatePropagation?.();
				notice()?.setFieldError?.(sec, msg, { scope: form });
				window.ranBoosterAnnounce?.(msg, 'assertive');
				sec.focus();
			}
		});
		const initErr = errBox();
		const hasErr =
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
		let pendingErr = hasErr;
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
		if (!hasErr) {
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
					if (isOff(btn)) {
						return;
					}
					const src = (
						btn.closest?.(
							'.ran-booster-repository-webhook-section'
						) || document
					).querySelector?.('[data-ran-booster-manual-setup-source]');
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
					if (typeof window.ranBoosterOpenDialog === 'function') {
						const handle = window.ranBoosterOpenDialog(
							btn,
							content,
							{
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
							}
						);
						if (handle) {
							activeManualDialog = handle;
							return;
						}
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
