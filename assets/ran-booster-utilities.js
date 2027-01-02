/**
 * Stateless Booster admin utilities: delegated submit confirmations (`[data-confirm]`),
 * clipboard copy (`[data-copy-value-tools]`), support report download, field-error
 * summary jump links, CSPRNG secret generators, visibility toggles, and Transporter
 * export password tools. Publishes `window.ranBoosterSecretTools` for provider editors.
 */
(function () {
	'use strict';
	const { __ } = wp.i18n;

	const clipboardStates = new WeakMap();
	const notice = () => window.ranBoosterNotice;
	const isOff = (el) =>
		!el || el.disabled || el.getAttribute?.('aria-disabled') === 'true';

	window.wp.domReady(() => {
		initPortabilityPasswordTools();
	});

	document.addEventListener('click', confirmDelegatedSubmit, true);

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
		},
		true
	);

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

	window.ranBoosterSecretTools = {
		generateStandardWebhooksSecret,
		initSecretVisibility,
		initGeneratedSecretTools,
	};
})();
