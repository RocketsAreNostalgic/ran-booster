/**
 * Masked secret inputs, copy/generate controls, and Provider credential/webhook modals.
 * Owns `[data-access-secret-tools]`, `[data-webhook-secret-tools]`, `[data-copy-value-tools]`,
 * provider credential/delete/swap/webhook modal dialogs, and `ran-booster:provider-tasks-ready` re-init.
 */
(function () {
	'use strict';
	const { __, _n, sprintf } = wp.i18n;

	const accessSecretToolResets = new WeakMap();
	const webhookSecretToolResets = new WeakMap();
	const manualSetupResets = new WeakMap();
	const clipboardStates = new WeakMap();
	const deleteCredentialModalStates = new WeakMap();
	const activeSwapDialogs = new WeakMap();
	const webhookSecretModalStates = new WeakMap();
	const modalHiddenDefaults = new WeakMap();
	let activeManualSetupDialog = null;

	function onDomReady(callback) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', callback, {
				once: true,
			});
			return;
		}

		callback();
	}

	onDomReady(function () {
		initPortabilityPasswordTools();
		initWebhookSecretTools();
		initAccessSecretTools();
		initCredentialSettings();
		initManualWebhookSetup();
	});

	document.addEventListener(
		'ran-booster:provider-tasks-ready',
		function (event) {
			const root = event.detail?.root;
			if (!root) {
				return;
			}

			initWebhookSecretTools(root);
			initCredentialSettings();
			initManualWebhookSetup(root);
		}
	);

	document.addEventListener('htmx:afterSwap', handleProviderProfileSwap);
	document.addEventListener('click', confirmDelegatedSubmit, true);
	document.addEventListener('input', function (event) {
		const input = event.target.closest?.('[data-copy-value]');
		const button = input
			?.closest('[data-copy-value-tools]')
			?.querySelector('[data-copy-value-button]');
		if (button) {
			button.disabled = !readCopyValue(input);
			resetClipboard(button);
		}
	});
	document.addEventListener('click', function (event) {
		const copy = event.target.closest?.('[data-copy-value-button]');
		if (copy) {
			return copyToClipboard(copy);
		}
		if (event.target.closest?.('[data-support-report-download]')) {
			downloadSupportReport(event);
		}
	});
	document.addEventListener(
		'ran-booster:admin-mutation-success',
		handleProviderProfileSuccess
	);

	/*
	 * Submit buttons with data-confirm confirm through the shared AlertDialog
	 * (with native window.confirm fallback) in capture phase, including buttons
	 * created by later HTMX swaps.
	 */
	function confirmDelegatedSubmit(event) {
		const button = event.target.closest?.(
			'button[type="submit"][data-confirm]'
		);
		if (
			!button ||
			button.disabled ||
			button.getAttribute?.('aria-disabled') === 'true'
		) {
			return;
		}
		const bypassed =
			confirmDelegatedSubmit.bypassed ||
			(confirmDelegatedSubmit.bypassed = new WeakSet());
		if (bypassed.has(button)) {
			bypassed.delete(button);
			return;
		}
		const message = button.getAttribute('data-confirm') || '';
		if (!message) {
			return;
		}
		const confirmInput =
			button.form?.querySelector?.('[data-ran-booster-confirm-input]') ||
			null;
		if (confirmInput) {
			confirmInput.value = '0';
		}
		const title = button.getAttribute('data-confirm-title') || '';
		const confirmButtonText =
			button.getAttribute('data-confirm-action') || '';
		const intent =
			button.getAttribute('data-confirm-intent') === 'irreversible'
				? 'irreversible'
				: 'default';
		const opened =
			Boolean(title) &&
			Boolean(
				window.ranBoosterOpenDialog?.confirm?.(
					button,
					title,
					message,
					() => {
						if (
							button.isConnected === false ||
							button.disabled ||
							button.getAttribute?.('aria-disabled') === 'true'
						) {
							return;
						}
						if (confirmInput) {
							confirmInput.value = '1';
						}
						bypassed.add(button);
						button.click();
					},
					() => {
						if (confirmInput) {
							confirmInput.value = '0';
						}
					},
					{
						confirmButtonText,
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
		if (!window.confirm(message)) {
			if (confirmInput) {
				confirmInput.value = '0';
			}
			event.preventDefault();
			event.stopPropagation?.();
			return;
		}
		if (confirmInput) {
			confirmInput.value = '1';
		}
	}

	function resetClipboard(button) {
		const state = clipboardStates.get(button);
		if (!state) {
			return;
		}
		state.generation += 1;
		state.pending = false;
		window.clearTimeout(state.timer);
		state.observer?.disconnect();
		state.observer = null;
		button.classList.remove('is-copied');
		state.status.textContent = '';
		state.status.classList.remove('screen-reader-text');
		if (state.label === null) {
			button.removeAttribute('aria-label');
		} else {
			button.setAttribute('aria-label', state.label);
		}
		if (state.title === null) {
			button.removeAttribute('title');
		} else {
			button.setAttribute('title', state.title);
		}
	}

	function readCopyValue(value) {
		const text = value.value ?? value.textContent;
		return value.dataset.copyValue === 'trim' ? text.trim() : text;
	}

	async function copyToClipboard(button) {
		const root = button.closest('[data-copy-value-tools]');
		const value = root?.querySelector('[data-copy-value]');
		const status = root?.querySelector('[data-copy-value-status]');
		if (button.disabled || !value || !status) {
			return;
		}
		const text = readCopyValue(value);
		if (!text) {
			button.disabled = true;
			return;
		}
		let state = clipboardStates.get(button);
		if (state?.pending) {
			return;
		}
		const field = 'value' in value;
		if (field && value.value !== text) {
			value.value = text;
		}
		if (state) {
			resetClipboard(button);
		} else {
			state = {
				generation: 0,
				label: button.getAttribute('aria-label'),
				title: button.getAttribute('title'),
				pending: false,
				timer: null,
				observer: null,
				status,
			};
			clipboardStates.set(button, state);
		}
		state.status = status;
		button.classList.remove('is-copied');
		status.textContent = '';
		status.classList.remove('screen-reader-text');
		state.pending = true;
		const generation = ++state.generation;
		const current = () =>
			state.generation === generation &&
			button.isConnected !== false &&
			value.isConnected !== false &&
			status.isConnected !== false &&
			readCopyValue(value) === text;
		if (!field) {
			state.observer = new window.MutationObserver(() =>
				resetClipboard(button)
			);
			state.observer.observe(value, {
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
			if (!current()) {
				if (state.generation === generation) {
					resetClipboard(button);
				}
				return;
			}
			state.pending = false;
			button.classList.add('is-copied');
			button.setAttribute('aria-label', status.dataset.copiedMessage);
			button.setAttribute('title', status.dataset.copiedMessage);
			status.classList.add('screen-reader-text');
			status.textContent = status.dataset.copiedMessage;
			state.timer = window.setTimeout(() => resetClipboard(button), 2000);
		} catch {
			if (!current()) {
				if (state.generation === generation) {
					resetClipboard(button);
				}
				return;
			}
			state.pending = false;
			state.observer?.disconnect();
			state.observer = null;
			const masked = field && value.type === 'password';
			let message =
				(masked && status.dataset.copyMaskedFailedMessage) ||
				status.dataset.copyFailedMessage;
			try {
				if (field) {
					value.focus();
					value.select();
				} else {
					const selection =
						value.ownerDocument.defaultView.getSelection();
					const range = value.ownerDocument.createRange();
					range.selectNodeContents(value);
					selection.removeAllRanges();
					selection.addRange(range);
				}
			} catch {
				message =
					(masked && status.dataset.copyMaskedFailedMessage) ||
					__(
						'Clipboard access failed. Select the value and use your browser copy command.',
						'ran-booster'
					);
			}
			status.classList.remove('screen-reader-text');
			status.textContent = message;
		}
	}

	function downloadSupportReport(event) {
		const button = event.target.closest?.('[data-support-report-download]');
		if (!button || button.disabled) {
			return;
		}
		const root = button.closest('[data-copy-value-tools]');
		const input = root?.querySelector('textarea');
		const status = root?.querySelector('[data-copy-value-status]');
		if (!input || !status) {
			return;
		}
		const copy = root.querySelector('[data-copy-value-button]');
		if (copy) {
			resetClipboard(copy);
		}
		status.classList.remove('screen-reader-text');
		let url;
		let link;
		status.textContent = '';
		try {
			const filename = button.dataset.supportReportFilename || '';
			const blob = new Blob([input.value], {
				type: 'application/json;charset=utf-8',
			});
			url = window.URL.createObjectURL(blob);
			link = document.createElement('a');
			link.href = url;
			link.download = /^ran-booster-support-\d{8}-\d{6}\.json$/.test(
				filename
			)
				? filename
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

	function handleProviderProfileSwap(event) {
		const target = event.detail?.target;
		if (target?.id !== 'ran-booster-provider-profile-region') {
			return;
		}

		const region =
			document.getElementById?.('ran-booster-provider-profile-region') ||
			target;
		initWebhookSecretTools(region);
		initAccessSecretTools(region);
		initCredentialSettings();
		initManualWebhookSetup(region);
	}

	function handleProviderProfileSuccess(event) {
		const operation =
			event.detail?.operation || event.detail?.value?.operation || '';
		if (
			![
				'core:save-access-profile',
				'core:swap-access-profile',
				'core:delete-access-profile',
				'core:save-webhook-profile',
				'core:delete-webhook-profile',
			].includes(operation)
		) {
			return;
		}

		if (operation === 'core:save-webhook-profile') {
			activeManualSetupDialog?.close();
		}

		const focusTarget = document.querySelector(
			'#ran-booster-provider-profile-region [data-ran-booster-provider-profile-focus]'
		);
		focusTarget?.focus({ preventScroll: true });
	}

	function generateSecureBase64Url(byteLength) {
		if (
			!window.crypto ||
			typeof window.crypto.getRandomValues !== 'function' ||
			typeof window.btoa !== 'function' ||
			byteLength < 1 ||
			byteLength % 3 !== 0
		) {
			throw new Error();
		}

		const bytes = new Uint8Array(byteLength);
		window.crypto.getRandomValues(bytes);
		const generated = window
			.btoa(String.fromCharCode(...bytes))
			.replace(/\+/g, '-')
			.replace(/\//g, '_')
			.replace(/=+$/, '');

		if (generated.length !== (byteLength / 3) * 4) {
			throw new Error();
		}

		return generated;
	}

	/**
	 * Generate a canonical Standard Webhooks v1 secret (`whsec_` + standard base64 with `=` padding).
	 *
	 * @param {number} [byteLength=32] Random key length in bytes (>= 24).
	 * @return {string} Canonical `whsec_`-prefixed secret.
	 */
	function generateStandardWebhooksSecret(byteLength = 32) {
		if (
			!window.crypto ||
			typeof window.crypto.getRandomValues !== 'function' ||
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
		const toggleLabel =
			visibility.dataset.showLabel ||
			visibility.getAttribute?.('aria-label') ||
			'';
		function reset() {
			input.type = 'password';
			visibility.setAttribute('aria-pressed', 'false');
			visibility.setAttribute('aria-label', toggleLabel);
			visibility.setAttribute('title', toggleLabel);
			icon.classList.add('dashicons-visibility');
			icon.classList.remove('dashicons-hidden');
		}

		visibility.addEventListener('click', function () {
			const showing = input.type === 'password';
			const tooltip = showing
				? visibility.dataset.hideLabel || toggleLabel
				: toggleLabel;

			input.type = showing ? 'text' : 'password';
			visibility.setAttribute('aria-pressed', showing ? 'true' : 'false');
			visibility.setAttribute('aria-label', toggleLabel);
			visibility.setAttribute('title', tooltip);
			icon.classList.toggle('dashicons-visibility', !showing);
			icon.classList.toggle('dashicons-hidden', showing);
			if (onToggle) {
				onToggle(showing);
			}
		});

		reset();
		return { reset };
	}

	function initGeneratedSecretTools(options) {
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
		} = options;
		function showStatus(message, visuallyHidden = false) {
			status.textContent = message || '';
			status.classList.toggle(
				'screen-reader-text',
				Boolean(message) && visuallyHidden
			);
		}

		function updateCopyState() {
			copy.disabled = !readCopyValue(input);
		}

		const visibilityTools = initSecretVisibility(
			input,
			visibility,
			visibilityIcon,
			function (showing) {
				if (
					status.textContent !== status.dataset.copyFailedMessage &&
					status.textContent !==
						status.dataset.copyMaskedFailedMessage
				) {
					return;
				}
				if (showing) {
					input.focus();
					input.select();
					if (status.dataset.copyFailedMessage) {
						showStatus(status.dataset.copyFailedMessage);
					}
					return;
				}
				showStatus(status.dataset.copyMaskedFailedMessage || '');
			}
		);

		function reset() {
			resetClipboard(copy);
			visibilityTools.reset();
			updateCopyState();
			showStatus('');
		}

		if (generate) {
			generate.addEventListener('click', function () {
				resetClipboard(copy);
				try {
					const generated =
						typeof generateSecret === 'function'
							? generateSecret()
							: generateSecureBase64Url(byteLength);
					input.value = generated;
					if (onGenerate) {
						onGenerate(generated);
					}
					updateCopyState();
					showStatus(status.dataset.generatedMessage, true);
				} catch {
					showStatus(status.dataset.generationFailedMessage);
				}
			});
		}

		input.addEventListener('input', function () {
			resetClipboard(copy);
			if (onInput) {
				onInput();
			}
			updateCopyState();
			showStatus('');
		});

		reset();

		return { reset };
	}

	function initPortabilityPasswordTools() {
		const form = document.querySelector('[data-portability-export-form]');
		const password = document.querySelector('[data-portability-password]');
		const confirmation = document.querySelector(
			'[data-portability-password-confirmation]'
		);
		const details = document.getElementById(
			'ran-booster-portability-export-credential-details'
		);
		const visibility = document.querySelector(
			'[data-portability-password-visibility]'
		);
		const visibilityIcon = document.querySelector(
			'[data-portability-password-visibility-icon]'
		);
		const generate = document.querySelector(
			'[data-portability-password-generate]'
		);
		const root = password?.closest('[data-copy-value-tools]');
		const copy = root?.querySelector('[data-copy-value-button]');
		const status = root?.querySelector('[data-copy-value-status]');
		const validation = document.querySelector(
			'[data-portability-password-validation]'
		);

		if (
			!form ||
			!details ||
			!password ||
			!confirmation ||
			!visibility ||
			!visibilityIcon ||
			!generate ||
			!copy ||
			!status ||
			!validation
		) {
			return;
		}
		const credentialChoices = Array.from(
			document.querySelectorAll('[data-portability-export-credential]')
		);

		function isAcceptableBlueprintPassword(value) {
			if (typeof value !== 'string') {
				return false;
			}
			if (
				typeof window.TextEncoder === 'function' &&
				new window.TextEncoder().encode(value).length > 1024
			) {
				return false;
			}
			const chars = Array.from(value);
			if (
				chars.length < 20 ||
				chars.length > 256 ||
				new Set(chars).size < 10
			) {
				return false;
			}
			return !chars.some(function (ch) {
				const code = ch.codePointAt(0);
				return code <= 0x1f || code === 0x7f;
			});
		}

		function clearValidation() {
			clearFieldError(password);
			clearFieldError(confirmation);
		}

		function showValidation(message, field) {
			clearValidation();
			setFieldError(field, message);
			field.focus();
		}

		const tools = initGeneratedSecretTools({
			input: password,
			visibility,
			visibilityIcon,
			generate,
			copy,
			status,
			byteLength: 24,
			onGenerate(generated) {
				confirmation.value = generated;
				clearValidation();
			},
			onInput: clearValidation,
		});

		function hasSelectedCredential() {
			return credentialChoices.some(function (choice) {
				return choice.checked && !choice.disabled;
			});
		}

		function syncCredentialSelection() {
			const selected = hasSelectedCredential();
			details.hidden = !selected;
			password.disabled = !selected;
			confirmation.disabled = !selected;
			visibility.disabled = !selected;
			generate.disabled = !selected;
			if (!selected) {
				password.value = '';
				tools.reset();
				confirmation.value = '';
				clearValidation();
			}
		}

		form.noValidate = true;
		confirmation.addEventListener('input', clearValidation);
		credentialChoices.forEach(function (choice) {
			choice.addEventListener('change', syncCredentialSelection);
		});
		form.addEventListener(
			'ran-booster:portability-credentials-changed',
			syncCredentialSelection
		);
		form.addEventListener(
			'submit',
			function (event) {
				if (!hasSelectedCredential()) {
					return;
				}

				if (password.value === '') {
					event.preventDefault();
					showValidation(
						validation.dataset.requiredMessage,
						password
					);
					return;
				}

				if (!isAcceptableBlueprintPassword(password.value)) {
					event.preventDefault();
					showValidation(
						validation.dataset.weakMessage ||
							__(
								'Password is too short or too simple.',
								'ran-booster'
							),
						password
					);
					return;
				}

				if (password.value !== confirmation.value) {
					event.preventDefault();
					showValidation(
						validation.dataset.mismatchMessage,
						confirmation
					);
				}
			},
			true
		);

		clearValidation();
		syncCredentialSelection();
	}

	function resetWebhookSecretTools(root) {
		const reset = webhookSecretToolResets.get(root);
		if (reset) {
			reset();
		}
	}

	/**
	 * Capture the initial server-rendered values of hidden profile ID and nonce inputs once
	 * before any trigger assigns `.value` (which per HTML spec also updates `.defaultValue`
	 * on `<input type="hidden">`).
	 *
	 * @param {Element|null} form Modal form element.
	 * @return {{ initialProfileId: string|null, initialNonce: string|null }} Captured initial hidden values.
	 */
	function captureModalHiddenDefaults(form) {
		if (!form || typeof form !== 'object') {
			return { initialProfileId: null, initialNonce: null };
		}
		const existing = modalHiddenDefaults.get(form);
		if (existing) {
			return existing;
		}
		const idInput =
			form.elements?.['ran_booster[id]'] ||
			form.querySelector?.('input[name="ran_booster[id]"]');
		const nonceInput =
			form.elements?._wpnonce ||
			form.querySelector?.('input[name="_wpnonce"]');
		const snapshot = {
			initialProfileId:
				idInput && typeof idInput.value === 'string'
					? idInput.value
					: null,
			initialNonce:
				nonceInput && typeof nonceInput.value === 'string'
					? nonceInput.value
					: null,
		};
		modalHiddenDefaults.set(form, snapshot);
		return snapshot;
	}

	/**
	 * Restore hidden profile ID and nonce inputs to their captured initial server-rendered values.
	 *
	 * @param {Element|null}                                                        form       Modal form element.
	 * @param {{ initialProfileId?: string|null, initialNonce?: string|null }|null} [snapshot] Optional captured snapshot.
	 */
	function restoreModalHiddenDefaults(form, snapshot = null) {
		if (!form || typeof form !== 'object') {
			return;
		}
		const defaults = snapshot || captureModalHiddenDefaults(form);
		const idInput =
			form.elements?.['ran_booster[id]'] ||
			form.querySelector?.('input[name="ran_booster[id]"]');
		if (idInput && typeof defaults.initialProfileId === 'string') {
			idInput.value = defaults.initialProfileId;
		}
		const nonceInput =
			form.elements?._wpnonce ||
			form.querySelector?.('input[name="_wpnonce"]');
		if (nonceInput && typeof defaults.initialNonce === 'string') {
			nonceInput.value = defaults.initialNonce;
		}
	}

	function resetCredentialModal(modal) {
		const form = modal.querySelector('form');
		if (typeof captureModalHiddenDefaults === 'function') {
			captureModalHiddenDefaults(form);
		}
		form?.reset();
		if (typeof restoreModalHiddenDefaults === 'function') {
			restoreModalHiddenDefaults(form);
		}
		if (modal.dataset) {
			delete modal.dataset.webhookProfileId;
		}
		if (form?.dataset) {
			delete form.dataset.webhookProfileId;
		}
		const inUseWarning = modal.querySelector(
			'[data-ran-booster-webhook-in-use-warning]'
		);
		if (inUseWarning) {
			inUseWarning.hidden = true;
		}
		modal
			.querySelectorAll?.('.ran-booster-webhook-scope option')
			.forEach(function (option) {
				option.disabled = false;
			});
		modal
			.querySelectorAll?.('[data-webhook-target] option')
			.forEach(function (option) {
				option.disabled =
					option.value === '' ||
					Boolean(option.dataset.webhookProfileId);
			});
		const webhookSecretLabel = modal.querySelector?.(
			'.ran-booster-webhook-secret-label'
		);
		if (webhookSecretLabel?.dataset?.addLabel) {
			webhookSecretLabel.textContent =
				webhookSecretLabel.dataset.addLabel;
		}
		const accessTools = modal.querySelector('[data-access-secret-tools]');
		accessSecretToolResets.get(accessTools)?.();
		const webhookTools = modal.querySelector('[data-webhook-secret-tools]');
		if (webhookTools) {
			resetWebhookSecretTools(webhookTools);
		}
	}

	function initAccessSecretTools(root = document) {
		root.querySelectorAll('[data-access-secret-tools]').forEach(
			function (tools) {
				if (tools.dataset.ranBoosterAccessSecretBound === 'true') {
					return;
				}
				tools.dataset.ranBoosterAccessSecretBound = 'true';
				const input = tools.querySelector('.ran-booster-secret-input');
				const visibility = tools.querySelector(
					'[data-access-secret-visibility]'
				);
				const icon = tools.querySelector(
					'[data-access-secret-visibility-icon]'
				);
				if (!input || !visibility || !icon) {
					return;
				}

				const visibilityTools = initSecretVisibility(
					input,
					visibility,
					icon
				);
				function reset() {
					visibilityTools.reset();
					visibility.disabled = input.value === '';
					visibility.hidden = input.value === '';
				}
				input.addEventListener('input', function () {
					visibility.disabled = input.value === '';
					visibility.hidden = input.value === '';
					const expiryInput =
						input.form?.elements['ran_booster[expires_on]'];
					const isReplaceMode =
						input.form?.elements['ran_booster[require_secret]']
							?.value === '1';
					if (expiryInput && !isReplaceMode) {
						if (
							input.dataset.saved === 'true' &&
							input.value !== '' &&
							expiryInput.dataset.replacementStarted !== 'true'
						) {
							expiryInput.value = '';
							expiryInput.dataset.replacementStarted = 'true';
						} else if (
							input.value === '' &&
							expiryInput.dataset.replacementStarted === 'true'
						) {
							expiryInput.value =
								expiryInput.dataset.originalValue || '';
							expiryInput.dataset.replacementStarted = 'false';
						}
						expiryInput.max =
							input.value === ''
								? expiryInput.dataset.providerMax || ''
								: '';
					}
				});
				accessSecretToolResets.set(tools, reset);
				reset();
			}
		);
	}

	function initWebhookSecretTools(root = document) {
		root.querySelectorAll('[data-webhook-secret-tools]').forEach(
			function (toolRoot) {
				if (
					toolRoot.dataset?.ranBoosterWebhookSecretBound === 'true' ||
					webhookSecretToolResets.has(toolRoot)
				) {
					return;
				}
				const secret = toolRoot.querySelector(
					'[data-webhook-secret-input]'
				);
				const visibility = toolRoot.querySelector(
					'[data-webhook-secret-visibility]'
				);
				const visibilityIcon = toolRoot.querySelector(
					'[data-webhook-secret-visibility-icon]'
				);
				const copy = toolRoot.querySelector('[data-copy-value-button]');
				const status = toolRoot.querySelector(
					'[data-copy-value-status]'
				);

				if (
					!secret ||
					!visibility ||
					!visibilityIcon ||
					!copy ||
					!status
				) {
					return;
				}
				const generate = toolRoot.querySelector(
					'[data-webhook-secret-generate]'
				);
				if (toolRoot.dataset) {
					toolRoot.dataset.ranBoosterWebhookSecretBound = 'true';
				}
				function updateVisibilityState() {
					visibility.disabled = secret.value === '';
					visibility.hidden = secret.value === '';
				}
				const isStandardWebhooks =
					(generate?.dataset?.ranBoosterSecretFormat ||
						toolRoot.dataset?.ranBoosterSecretFormat ||
						'') === 'standard-webhooks';
				const tools = initGeneratedSecretTools({
					input: secret,
					visibility,
					visibilityIcon,
					generate,
					copy,
					status,
					byteLength: 48,
					generateSecret: isStandardWebhooks
						? () => generateStandardWebhooksSecret(32)
						: undefined,
					onGenerate: updateVisibilityState,
					onInput: updateVisibilityState,
				});
				function reset() {
					tools.reset();
					updateVisibilityState();
				}
				webhookSecretToolResets.set(toolRoot, reset);
				reset();

				const form = toolRoot.closest('form');
				if (form) {
					form.addEventListener('submit', function () {
						secret.value = secret.value.trim();
					});
				}
			}
		);
	}

	function fieldErrorIndicator(control) {
		const id = control?.getAttribute?.('data-error-target');
		if (!id) {
			return null;
		}
		const doc = control.ownerDocument || document;
		return doc.getElementById?.(id) || null;
	}

	function setFieldError(control, message) {
		const indicator = fieldErrorIndicator(control);
		if (!control || !indicator) {
			return;
		}
		const id = indicator.id;
		const text = indicator.querySelector?.('span');
		if (text) {
			text.textContent = message;
		} else {
			indicator.textContent = message;
		}
		indicator.hidden = false;
		control.setAttribute('aria-invalid', 'true');
		const existing = (control.getAttribute('aria-describedby') || '')
			.split(/\s+/)
			.filter(Boolean);
		if (id && !existing.includes(id)) {
			control.setAttribute(
				'aria-describedby',
				[id, ...existing].join(' ')
			);
		}
	}

	function clearFieldError(control) {
		if (!control) {
			return;
		}
		control.removeAttribute?.('aria-invalid');
		const indicator = fieldErrorIndicator(control);
		if (indicator) {
			const id = indicator.id;
			const remaining = (control.getAttribute('aria-describedby') || '')
				.split(/\s+/)
				.filter((token) => token && token !== id);
			if (remaining.length) {
				control.setAttribute('aria-describedby', remaining.join(' '));
			} else {
				control.removeAttribute?.('aria-describedby');
			}
			const text = indicator.querySelector?.('span');
			if (text) {
				text.textContent = '';
			}
			indicator.hidden = true;
		}
	}

	function clearAllFieldErrors(form) {
		form?.querySelectorAll?.('[data-error-target]')?.forEach(
			clearFieldError
		);
	}

	function escapeCssId(id) {
		if (!id) {
			return '';
		}
		if (
			typeof window !== 'undefined' &&
			typeof window.CSS?.escape === 'function'
		) {
			return window.CSS.escape(String(id));
		}
		return String(id)
			.replace(/([^\w-])/g, '\\$1')
			.replace(/^(\d)/, '\\3$1 ');
	}

	function clearFormSummaryError(form, errorId) {
		const escapedId = escapeCssId(errorId);
		const notice = escapedId
			? form?.querySelector?.('#' + escapedId)
			: null;
		if (notice) {
			notice.hidden = true;
			notice.removeAttribute?.('role');
			const primary = notice.querySelector?.(
				'[data-ran-booster-ui-notice-primary]'
			);
			if (primary) {
				primary.textContent = '';
			}
			notice
				.querySelectorAll?.('[data-ran-booster-field-error-summary]')
				.forEach((node) => node.remove());
		}
		if (form?.getAttribute?.('aria-describedby') === errorId) {
			form.removeAttribute('aria-describedby');
		}
	}

	function showValidationSummary(form, errorId, errors) {
		const escapedId = escapeCssId(errorId);
		const notice = escapedId
			? form?.querySelector?.('#' + escapedId)
			: null;
		if (!notice) {
			return;
		}
		clearFormSummaryError(form, errorId);
		if (errors.length <= 1) {
			return;
		}
		const doc = form.ownerDocument || document;
		const content = notice.querySelector?.(
			'[data-ran-booster-ui-notice-content]'
		);
		const primary = notice.querySelector?.(
			'[data-ran-booster-ui-notice-primary]'
		);
		if (primary) {
			primary.textContent = __(
				'Review the highlighted fields before saving.',
				'ran-booster'
			);
		}
		if (content && typeof doc.createElement === 'function') {
			const list = doc.createElement('ul');
			list.setAttribute('data-ran-booster-field-error-summary', '');
			errors.forEach(({ control, message }) => {
				const item = doc.createElement('li');
				if (control.id) {
					const link = doc.createElement('a');
					link.href = '#' + control.id;
					link.textContent = message;
					link.addEventListener('click', (event) => {
						event.preventDefault();
						control.focus?.();
					});
					item.appendChild(link);
				} else {
					item.textContent = message;
				}
				list.appendChild(item);
			});
			content.appendChild(list);
		}
		notice.hidden = false;
		form.setAttribute('aria-describedby', errorId);
	}

	function validateCredentialForm(form) {
		const errors = [];
		const label = form.elements['ran_booster[label]'];
		if (label && label.value.trim() === '') {
			errors.push({
				control: label,
				message: __(
					'Enter a label for this credential.',
					'ran-booster'
				),
			});
		}
		const kind = form.elements['ran_booster[kind]'];
		if (kind && !kind.value) {
			errors.push({
				control: kind,
				message: __(
					'Choose a supported credential type.',
					'ran-booster'
				),
			});
		}
		const expiry = form.elements['ran_booster[expires_on]'];
		const selfDestruct = form.elements['ran_booster[self_destruct]'];
		if (expiry) {
			const expiryValue = expiry.value.trim();
			if (selfDestruct?.checked && expiryValue === '') {
				errors.push({
					control: expiry,
					message: __(
						'Enter an expiry / removal date before enabling automatic removal.',
						'ran-booster'
					),
				});
			} else if (expiryValue !== '') {
				if (!/^\d{4}-\d{2}-\d{2}$/.test(expiryValue)) {
					errors.push({
						control: expiry,
						message: __(
							'Enter a valid expiry / removal date.',
							'ran-booster'
						),
					});
				} else if (expiry.max && expiryValue > expiry.max) {
					errors.push({
						control: expiry,
						message: __(
							'The expiry / removal date cannot be later than the expiry reported by the Git provider.',
							'ran-booster'
						),
					});
				}
			}
		}
		form.querySelectorAll?.(
			'.ran-booster-credential-config-field input'
		)?.forEach((input) => {
			if (input.disabled) {
				return;
			}
			const trimmed = input.value.trim();
			if (input.required && trimmed === '') {
				errors.push({
					control: input,
					message: __(
						'Complete every required credential field.',
						'ran-booster'
					),
				});
			} else if (
				input.type === 'email' &&
				trimmed !== '' &&
				(input.validity?.typeMismatch ||
					!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmed))
			) {
				errors.push({
					control: input,
					message: __(
						'Enter a valid account email address.',
						'ran-booster'
					),
				});
			} else if (
				input.type === 'url' &&
				trimmed !== '' &&
				!isValidHttpUrl(trimmed)
			) {
				errors.push({
					control: input,
					message: __('Enter a valid URL.', 'ran-booster'),
				});
			}
		});
		const secret = form.elements['ran_booster[secret]'];
		const requireSecret =
			form.elements['ran_booster[require_secret]']?.value === '1';
		const isEdit = Boolean(form.elements['ran_booster[id]']?.value);
		const hostChanged =
			isEdit && !requireSecret && hostDeterminingFieldsChanged(form);
		if (
			secret &&
			(secret.required || requireSecret || hostChanged) &&
			secret.value.trim() === ''
		) {
			let secretMessage = __(
				'Enter the credential secret.',
				'ran-booster'
			);
			if (requireSecret) {
				secretMessage = __(
					'Enter a new credential secret to replace the saved one.',
					'ran-booster'
				);
			} else if (hostChanged) {
				secretMessage = __(
					'Enter the credential secret again when changing a host setting.',
					'ran-booster'
				);
			}
			errors.push({
				control: secret,
				message: secretMessage,
			});
		}
		return errors;
	}

	function isValidHttpUrl(value) {
		if (/[\x00-\x1f\x7f\s]/.test(value)) {
			return false;
		}
		try {
			const parsed = new URL(value);
			return (
				(parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
				Boolean(parsed.hostname) &&
				parsed.username === '' &&
				parsed.password === '' &&
				!/^https?:\/\/[^/?#]*@/i.test(value)
			);
		} catch {
			return false;
		}
	}

	function hostDeterminingFieldsChanged(form) {
		const kindSelect = form.elements['ran_booster[kind]'];
		const currentKind = kindSelect?.value || '';
		const originalKind = kindSelect?.dataset?.originalKind || '';
		let changed = false;
		form.querySelectorAll?.(
			'.ran-booster-credential-config-field'
		)?.forEach((field) => {
			if (changed) {
				return;
			}
			const hostKinds = (
				field.getAttribute('data-host-determining-kinds') || ''
			)
				.split(',')
				.filter(Boolean);
			if (hostKinds.length === 0) {
				return;
			}
			const isHostCurrent = hostKinds.includes(currentKind);
			const isHostOriginal =
				originalKind !== '' && hostKinds.includes(originalKind);
			if (isHostCurrent !== isHostOriginal) {
				changed = true;
				return;
			}
			if (isHostCurrent) {
				if (originalKind !== '' && currentKind !== originalKind) {
					changed = true;
					return;
				}
				const input = field.querySelector('input');
				const currentValue = (input?.value || '').trim();
				const originalValue = (
					input?.dataset?.originalValue || ''
				).trim();
				if (currentValue !== originalValue) {
					changed = true;
				}
			}
		});
		return changed;
	}

	function validateWebhookForm(form) {
		const errors = [];
		const label = form.elements['ran_booster[label]'];
		if (label && label.value.trim() === '') {
			errors.push({
				control: label,
				message: __(
					'Enter a label for this credential.',
					'ran-booster'
				),
			});
		}
		const scope = form.elements['ran_booster[scope]'];
		if (scope && !scope.value) {
			errors.push({
				control: scope,
				message: __(
					'Choose a supported webhook secret scope.',
					'ran-booster'
				),
			});
		}
		const target = form.elements['ran_booster[target]'];
		if (
			target &&
			!target.disabled &&
			target.required &&
			target.value.trim() === ''
		) {
			errors.push({
				control: target,
				message: __(
					'Enter the target for this webhook secret scope.',
					'ran-booster'
				),
			});
		}
		const secret = form.elements['ran_booster[secret]'];
		if (secret) {
			const trimmed = secret.value.trim();
			if (secret.required && trimmed === '') {
				errors.push({
					control: secret,
					message: __('Enter the webhook secret.', 'ran-booster'),
				});
			} else if (trimmed !== '' && trimmed.length < 32) {
				errors.push({
					control: secret,
					message: __(
						'Enter a webhook secret of at least 32 characters.',
						'ran-booster'
					),
				});
			} else if (trimmed.length > 512) {
				errors.push({
					control: secret,
					message: __(
						'Enter a webhook secret of at most 512 characters.',
						'ran-booster'
					),
				});
			}
		}
		return errors;
	}

	function validateDeleteCredentialForm(form) {
		const errors = [];
		const replacement = form.elements['ran_booster[replacement_id]'];
		if (
			replacement &&
			!replacement.disabled &&
			replacement.value.trim() === ''
		) {
			errors.push({
				control: replacement,
				message: __(
					'Choose a replacement before deleting.',
					'ran-booster'
				),
			});
		}
		return errors;
	}

	function validateSwapCredentialForm(form) {
		const errors = [];
		const replacement = form.elements['ran_booster[replacement_id]'];
		if (
			replacement &&
			!replacement.disabled &&
			replacement.value.trim() === ''
		) {
			errors.push({
				control: replacement,
				message: __(
					'Choose a replacement credential before swapping.',
					'ran-booster'
				),
			});
		}
		return errors;
	}

	function bindFieldErrorValidation(form, errorId, validate) {
		if (!form || form.dataset?.ranBoosterValidationBound === 'true') {
			return;
		}
		if (form.dataset) {
			form.dataset.ranBoosterValidationBound = 'true';
		}
		form.noValidate = true;
		const clearTarget = (event) => {
			if (event.target?.getAttribute?.('data-error-target')) {
				clearFieldError(event.target);
			}
		};
		form.addEventListener('input', clearTarget);
		form.addEventListener('change', clearTarget);
		form.addEventListener(
			'submit',
			(event) => {
				clearAllFieldErrors(form);
				const errors = validate(form);
				if (errors.length === 0) {
					clearFormSummaryError(form, errorId);
					return;
				}
				event.preventDefault();
				event.stopImmediatePropagation?.();
				errors.forEach(({ control, message }) => {
					setFieldError(control, message);
				});
				showValidationSummary(form, errorId, errors);
				const escapedId = escapeCssId(errorId);
				const errorNotice =
					(escapedId && form.querySelector?.('#' + escapedId)) ||
					null;
				const announcement =
					errors.length > 1
						? __(
								'Review the highlighted fields before saving.',
								'ran-booster'
							)
						: errors[0].message;
				window.ranBoosterAnnounce?.(
					announcement,
					'assertive',
					errorNotice
				);
				errors[0].control.focus?.();
			},
			true
		);
	}

	function initCredentialEditor() {
		const editor = document.querySelector('#ran-booster-credential-editor');
		if (!editor || editor.dataset.bound === 'true') {
			return;
		}
		editor.dataset.bound = 'true';
		const form = editor.querySelector('form');
		const initialHiddenDefaults =
			typeof captureModalHiddenDefaults === 'function'
				? captureModalHiddenDefaults(form)
				: null;
		const restoreEditorHiddenDefaults = () => {
			if (typeof resetCredentialModal === 'function') {
				resetCredentialModal(editor);
			} else if (typeof restoreModalHiddenDefaults === 'function') {
				restoreModalHiddenDefaults(form, initialHiddenDefaults);
			}
		};
		const footer = form.querySelector('[data-dialog-footer]');
		const cancel = form.querySelector('[data-credential-cancel]');
		let dialog = null;
		let dirty = editor.dataset.credentialDraft === 'true';
		let confirmationPending = false;
		if (typeof bindFieldErrorValidation === 'function') {
			bindFieldErrorValidation(
				form,
				'ran-booster-access-profile-error',
				validateCredentialForm
			);
		}
		form.addEventListener('input', () => {
			dirty = true;
		});
		form.addEventListener('change', () => {
			dirty = true;
		});
		cancel.addEventListener('click', (event) => {
			if (dialog && !editor.contains(form)) {
				const hasReturnPage = Boolean(
					form.elements['ran_booster[return_page]']?.value
				);
				if (hasReturnPage && cancel.href) {
					return;
				}
				event.preventDefault();
				dialog.close();
			}
		});
		editor
			.querySelector('.ran-booster-credential-kind')
			.addEventListener('change', () => {
				updateCredentialFields(form);
				if (typeof clearFieldError === 'function') {
					form.querySelectorAll?.(
						'.ran-booster-credential-config-field input:disabled'
					)?.forEach(clearFieldError);
				}
			});
		editor
			.querySelector('.ran-booster-credential-self-destruct')
			.addEventListener('change', () => {
				updateCredentialSelfDestructFields(form);
				if (typeof clearFieldError === 'function') {
					clearFieldError(form.elements['ran_booster[expires_on]']);
				}
			});
		const expiry = form.elements['ran_booster[expires_on]'];
		expiry.dataset.originalValue = expiry.value;
		expiry.max = expiry.dataset.providerMax || '';
		updateCredentialFields(editor);
		updateCredentialSelfDestructFields(editor);
		form.noValidate = true;
		editor.querySelector('[data-credential-native-help]').hidden = true;
		document
			.querySelectorAll(
				'.ran-booster-open-credential-modal[data-modal="access"]'
			)
			.forEach((button) => {
				button.addEventListener('click', (event) => {
					if (
						event.ctrlKey ||
						event.metaKey ||
						event.shiftKey ||
						event.altKey ||
						event.button > 0
					) {
						return;
					}
					const id = button.getAttribute('data-id') || '';
					const requireSecret =
						id !== '' &&
						button.getAttribute('data-require-secret') === '1';
					const destination = button.href;
					const identityChanged = () =>
						form.elements['ran_booster[id]'].value !== id ||
						(form.elements['ran_booster[require_secret]']?.value ===
							'1') !==
							requireSecret;
					const switchIdentity = (
						deferred = false,
						confirmed = false
					) => {
						if (
							(deferred ||
								confirmed ||
								typeof window.ranBoosterOpenDialog ===
									'function') &&
							(identityChanged() || (!dirty && editor.hidden))
						) {
							if (identityChanged() || id === '') {
								const error = form.querySelector(
									'#ran-booster-access-profile-error'
								);
								if (error) {
									error.hidden = true;
									error.removeAttribute?.('role');
									error.querySelector(
										'[data-ran-booster-ui-notice-primary]'
									).textContent = '';
									error
										.querySelectorAll?.(
											'[data-ran-booster-field-error-summary]'
										)
										.forEach((node) => node.remove());
								}
								if (
									form.getAttribute('aria-describedby') ===
									'ran-booster-access-profile-error'
								) {
									form.removeAttribute('aria-describedby');
								}
								if (typeof clearAllFieldErrors === 'function') {
									clearAllFieldErrors(form);
								}
							}
							populateCredentialModal(editor, button);
							dirty = false;
						}
						if (typeof window.ranBoosterOpenDialog !== 'function') {
							if (deferred) {
								window.location.assign(destination);
							}
							return;
						}
						const replacing =
							id !== '' &&
							(requireSecret ||
								new URL(window.location.href).searchParams.get(
									'replace_credential'
								) === id);
						try {
							dialog = window.ranBoosterOpenDialog(button, form, {
								title: editor.querySelector(
									'.ran-booster-dialog__title'
								).textContent,
								footer,
								initialFocus: () =>
									form.elements[
										replacing
											? 'ran_booster[secret]'
											: 'ran_booster[label]'
									],
								disablePointerDismissal: true,
								closeLabel: __('Close', 'ran-booster'),
								onClose: () => {
									dialog = null;
									if (!dirty) {
										restoreEditorHiddenDefaults();
									}
								},
							});
						} catch {
							dialog = null;
						}
						if (dialog) {
							event.preventDefault();
						} else if (deferred) {
							window.location.assign(destination);
						}
					};
					if (dirty && identityChanged()) {
						if (confirmationPending) {
							event.preventDefault();
							return;
						}
						const message = __(
							'Discard unsaved credential changes?',
							'ran-booster'
						);
						confirmationPending = true;
						const opened = window.ranBoosterOpenDialog?.confirm?.(
							button,
							__('Unsaved credential changes', 'ran-booster'),
							message,
							() => {
								if (!confirmationPending) {
									return;
								}
								confirmationPending = false;
								if (
									button.isConnected &&
									editor.isConnected &&
									button.href === destination &&
									(button.getAttribute('data-id') || '') ===
										id
								) {
									switchIdentity(true);
								}
							},
							() => {
								confirmationPending = false;
							}
						);
						if (opened) {
							event.preventDefault();
							return;
						}
						confirmationPending = false;
						// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
						if (!window.confirm(message)) {
							event.preventDefault();
							return;
						}
						switchIdentity(false, true);
						return;
					}
					switchIdentity();
				});
			});

		let replaceId = '';
		try {
			replaceId =
				new URL(window.location.href).searchParams.get(
					'replace_credential'
				) || '';
		} catch {
			replaceId = '';
		}
		const replaceButton =
			replaceId !== '' &&
			!editor.hidden &&
			form.elements['ran_booster[id]'].value === replaceId
				? Array.from(
						document.querySelectorAll(
							'.ran-booster-open-credential-modal[data-modal="access"]'
						)
					).find(
						(button) =>
							(button.getAttribute('data-id') || '') === replaceId
					) || null
				: null;
		const openReplaceModal = () => {
			if (
				!replaceButton ||
				dialog ||
				editor.hidden ||
				editor.isConnected === false ||
				form.elements['ran_booster[id]'].value !== replaceId ||
				typeof window.ranBoosterOpenDialog !== 'function'
			) {
				return false;
			}
			try {
				dialog = window.ranBoosterOpenDialog(replaceButton, form, {
					title: editor.querySelector('.ran-booster-dialog__title')
						.textContent,
					footer,
					initialFocus: () => form.elements['ran_booster[secret]'],
					disablePointerDismissal: true,
					closeLabel: __('Close', 'ran-booster'),
					onClose: () => {
						dialog = null;
						if (!dirty) {
							restoreEditorHiddenDefaults();
						}
					},
				});
			} catch {
				dialog = null;
			}
			if (!dialog) {
				return false;
			}
			editor.hidden = true;
			if (typeof window.history?.replaceState === 'function') {
				try {
					const cleaned = new URL(window.location.href);
					cleaned.searchParams.delete('replace_credential');
					cleaned.searchParams.delete('require_secret');
					cleaned.searchParams.delete('return_page');
					cleaned.searchParams.delete('return_repository');
					if (cleaned.hash === '#ran-booster-credential-editor') {
						cleaned.hash = '';
					}
					window.history.replaceState(
						window.history.state,
						'',
						cleaned.toString()
					);
				} catch {
					// Keep the current URL when history rewriting is unavailable.
				}
			}
			return true;
		};
		if (replaceButton && !openReplaceModal()) {
			window.addEventListener('load', openReplaceModal, { once: true });
		}
	}

	function initDeleteCredentialDialog() {
		const modal = document.querySelector('[data-credential-delete-modal]');
		if (!modal) {
			return;
		}
		const form = modal.querySelector('form');
		if (!form) {
			return;
		}
		const footer = form.querySelector('[data-dialog-footer]');
		const cancel = footer?.querySelector('[data-delete-credential-cancel]');
		const replacementSelect = form.querySelector(
			'[data-delete-credential-replacement]'
		);
		const transferField = form.querySelector(
			'[data-delete-credential-public-transfer]'
		);
		const transferInput = form.querySelector(
			'[data-delete-credential-public-transfer-input]'
		);
		const publicDefaultMessage = form.querySelector(
			'[data-delete-credential-public-default]'
		);
		const initialHiddenDefaults =
			typeof captureModalHiddenDefaults === 'function'
				? captureModalHiddenDefaults(form)
				: null;
		// Share modal state across HTMX re-inits so persistent modal listeners
		// and newly swapped triggers reference the same active dialog and trigger.
		let state = deleteCredentialModalStates.get(modal);
		if (!state) {
			state = {
				dialog: null,
				activeTrigger: null,
				activeTitle: __('Delete repository credential?', 'ran-booster'),
				pendingAlertSubmit: null,
				initialHiddenDefaults,
			};
			deleteCredentialModalStates.set(modal, state);
		}

		const syncDeletePublicLookupTransfer = () => {
			const isPublicDefault = modal.dataset?.publicLookupDefault === '1';
			const target = replacementSelect?.value || '';
			const canTransfer =
				isPublicDefault &&
				Boolean(replacementSelect && !replacementSelect.disabled) &&
				target !== '' &&
				target !== ':default';
			if (transferField) {
				transferField.toggleAttribute('hidden', !canTransfer);
			}
			if (transferInput) {
				if (!canTransfer) {
					transferInput.disabled = true;
				} else if (transferInput.disabled) {
					transferInput.disabled = false;
					transferInput.checked = true;
				}
			}
			if (publicDefaultMessage) {
				publicDefaultMessage.toggleAttribute(
					'hidden',
					!isPublicDefault ||
						(canTransfer && Boolean(transferInput?.checked))
				);
			}
		};

		const setTriggerBusy = (trigger, busy) => {
			if (!trigger) {
				return;
			}
			if (busy) {
				trigger.setAttribute('aria-busy', 'true');
				trigger.setAttribute('aria-disabled', 'true');
				trigger.classList.add(
					'ran-booster-enhanced-mutation__submitter--busy'
				);
				return;
			}
			trigger.removeAttribute('aria-busy');
			trigger.removeAttribute('aria-disabled');
			trigger.classList.remove(
				'ran-booster-enhanced-mutation__submitter--busy'
			);
		};

		const revealDeleteErrorRegion = () => {
			const region = form.querySelector(
				'#ran-booster-delete-access-profile-error'
			);
			if (!region) {
				return;
			}
			const wasHidden = region.hidden;
			region.hidden = false;
			if (wasHidden) {
				window.ranBoosterAnnounce?.(
					region.textContent || '',
					'assertive',
					region
				);
			}
			region.focus?.();
		};

		const resetDeleteForm = () => {
			form.reset();
			if (typeof restoreModalHiddenDefaults === 'function') {
				restoreModalHiddenDefaults(form, state.initialHiddenDefaults);
			}
		};

		const openDeleteDialog = (button, title, focusErrorRegion = false) => {
			const errorTarget = () =>
				form.querySelector('#ran-booster-delete-access-profile-error');
			if (typeof window.ranBoosterOpenDialog === 'function') {
				try {
					state.dialog = window.ranBoosterOpenDialog(button, form, {
						title,
						footer,
						initialFocus: focusErrorRegion
							? () => errorTarget() || cancel
							: () => cancel,
						disablePointerDismissal: true,
						closeLabel: __('Close', 'ran-booster'),
						onClose: () => {
							state.dialog = null;
							resetDeleteForm();
							clearAllFieldErrors(form);
							clearFormSummaryError(
								form,
								'ran-booster-delete-access-profile-error'
							);
						},
					});
				} catch {
					state.dialog = null;
				}
			}
			if (state.dialog) {
				if (focusErrorRegion) {
					revealDeleteErrorRegion();
				}
				return true;
			}
			if (focusErrorRegion) {
				modal.hidden = false;
				modal.removeAttribute('hidden');
				revealDeleteErrorRegion();
				return true;
			}
			return false;
		};

		const handleDeleteSubmitOutcome = (event) => {
			if (!state.pendingAlertSubmit && !state.dialog) {
				return;
			}
			const status = event.detail?.xhr?.status;
			// htmx 2.x fires htmx:afterRequest (status 0, successful undefined) right before
			// htmx:sendError / htmx:timeout, so wait for the transport error event.
			if (
				event.type === 'htmx:afterRequest' &&
				event.detail?.successful === undefined &&
				status === 0
			) {
				return;
			}
			const pending = state.pendingAlertSubmit;
			if (pending) {
				state.pendingAlertSubmit = null;
				setTriggerBusy(pending.trigger, false);
			}
			const failed =
				event.type === 'htmx:sendError' ||
				event.type === 'htmx:timeout' ||
				event.detail?.successful === false ||
				(typeof status === 'number' && status >= 400);
			if (!failed) {
				return;
			}
			if (state.dialog) {
				revealDeleteErrorRegion();
				return;
			}
			openDeleteDialog(
				pending?.trigger || state.activeTrigger,
				pending?.title || state.activeTitle,
				true
			);
		};

		const clearAbortedAlertSubmit = (event) => {
			const pending = state.pendingAlertSubmit;
			if (!pending) {
				return;
			}
			if (
				event.type === 'htmx:beforeRequest' &&
				!event.defaultPrevented
			) {
				return;
			}
			state.pendingAlertSubmit = null;
			setTriggerBusy(pending.trigger, false);
		};

		if (modal.dataset.bound !== 'true') {
			modal.dataset.bound = 'true';
			bindFieldErrorValidation(
				form,
				'ran-booster-delete-access-profile-error',
				validateDeleteCredentialForm
			);
			replacementSelect?.addEventListener(
				'change',
				syncDeletePublicLookupTransfer
			);
			transferInput?.addEventListener(
				'change',
				syncDeletePublicLookupTransfer
			);
			cancel?.addEventListener('click', () => {
				if (state.dialog) {
					state.dialog.close();
					return;
				}
				if (!modal.hidden) {
					modal.hidden = true;
					resetDeleteForm();
					clearAllFieldErrors(form);
					clearFormSummaryError(
						form,
						'ran-booster-delete-access-profile-error'
					);
					state.activeTrigger?.focus?.();
				}
			});
			form.addEventListener(
				'htmx:beforeRequest',
				clearAbortedAlertSubmit
			);
			form.addEventListener('htmx:sendAbort', clearAbortedAlertSubmit);
			form.addEventListener('htmx:abort', clearAbortedAlertSubmit);
			form.addEventListener(
				'htmx:afterRequest',
				handleDeleteSubmitOutcome
			);
			form.addEventListener('htmx:sendError', handleDeleteSubmitOutcome);
			form.addEventListener('htmx:timeout', handleDeleteSubmitOutcome);
		}

		document
			.querySelectorAll('.ran-booster-open-delete-credential-modal')
			.forEach((button) => {
				if (button.dataset.ranBoosterCredentialDeleteBound === 'true') {
					return;
				}
				button.dataset.ranBoosterCredentialDeleteBound = 'true';
				button.addEventListener('click', (event) => {
					if (
						event.ctrlKey ||
						event.metaKey ||
						event.shiftKey ||
						event.altKey ||
						event.button > 0
					) {
						return;
					}
					if (
						button.getAttribute('aria-disabled') === 'true' ||
						state.pendingAlertSubmit
					) {
						event.preventDefault();
						return;
					}
					clearAllFieldErrors(form);
					clearFormSummaryError(
						form,
						'ran-booster-delete-access-profile-error'
					);
					populateDeleteCredentialModal(modal, button);
					syncDeletePublicLookupTransfer();
					const title =
						modal
							.querySelector('.ran-booster-dialog__title')
							?.textContent?.trim() ||
						__('Delete repository credential?', 'ran-booster');
					state.activeTrigger = button;
					state.activeTitle = title;
					const confirmButton = form.querySelector(
						'[data-delete-credential-confirm]'
					);
					const replacementField = form.querySelector(
						'[data-delete-credential-replacement-field]'
					);
					const useFormDialog =
						Boolean(confirmButton?.disabled) ||
						Boolean(replacementField && !replacementField.hidden);
					const submitDeleteForm = () => {
						state.pendingAlertSubmit = { trigger: button, title };
						setTriggerBusy(button, true);
						if (typeof form.requestSubmit === 'function') {
							form.requestSubmit();
						} else if (typeof form.submit === 'function') {
							form.submit();
						}
					};
					if (!useFormDialog) {
						const primaryDescription =
							form
								.querySelector(
									'#ran-booster-delete-access-modal-description'
								)
								?.textContent?.trim() || '';
						const extraDetails = [
							form.querySelector(
								'[data-delete-credential-unused]'
							),
							form.querySelector(
								'[data-delete-credential-public-default]'
							),
						]
							.filter((node) => node && !node.hidden)
							.map((node) => node.textContent?.trim() || '')
							.filter((text) => text !== '');
						const openedAlert = Boolean(
							window.ranBoosterOpenDialog?.confirm?.(
								button,
								title,
								primaryDescription,
								() => {
									submitDeleteForm();
								},
								() => {
									resetDeleteForm();
								},
								{
									confirmButtonText: __(
										'Delete',
										'ran-booster'
									),
									intent: 'irreversible',
									details: extraDetails,
								}
							)
						);
						if (openedAlert) {
							event.preventDefault();
							return;
						}
						if (typeof window.confirm === 'function') {
							event.preventDefault();
							const fallbackMessage = [
								title,
								primaryDescription,
								...extraDetails,
							]
								.filter(Boolean)
								.join('\n\n');
							// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
							if (window.confirm(fallbackMessage)) {
								submitDeleteForm();
							} else {
								resetDeleteForm();
							}
							return;
						}
						return;
					}
					if (openDeleteDialog(button, title, false)) {
						event.preventDefault();
					}
				});
			});
	}

	function initSwapCredentialDialog() {
		const modal = document.querySelector('[data-credential-swap-modal]');
		if (!modal) {
			return;
		}
		const form = modal.querySelector('form');
		if (!form) {
			return;
		}
		const initialHiddenDefaults =
			typeof captureModalHiddenDefaults === 'function'
				? captureModalHiddenDefaults(form)
				: null;
		const resetSwapForm = () => {
			form.reset();
			if (typeof restoreModalHiddenDefaults === 'function') {
				restoreModalHiddenDefaults(form, initialHiddenDefaults);
			}
		};
		const footer = form.querySelector('[data-dialog-footer]');
		const cancel = footer?.querySelector('[data-swap-credential-cancel]');
		const replacementSelect = form.querySelector(
			'[data-swap-credential-replacement]'
		);
		const transferField = form.querySelector(
			'[data-swap-credential-public-transfer]'
		);
		const transferInput = form.querySelector(
			'[data-swap-credential-public-transfer-input]'
		);

		const syncSwapPublicLookupTransfer = () => {
			const isPublicDefault = modal.dataset?.publicLookupDefault === '1';
			if (!isPublicDefault) {
				transferField?.toggleAttribute('hidden', true);
				if (transferInput) {
					transferInput.disabled = true;
				}
				return;
			}
			const usageTotal = Number.parseInt(
				modal.dataset?.swapUsageTotal || '0',
				10
			);
			if (usageTotal <= 0) {
				transferField?.toggleAttribute('hidden', true);
				if (transferInput) {
					transferInput.disabled = false;
					transferInput.checked = true;
				}
				return;
			}
			const target = replacementSelect?.value || '';
			const canTransfer = target !== '' && target !== ':default';
			transferField?.toggleAttribute('hidden', !canTransfer);
			if (transferInput) {
				if (!canTransfer) {
					transferInput.disabled = true;
				} else if (transferInput.disabled) {
					transferInput.disabled = false;
					transferInput.checked = true;
				}
			}
		};

		const handleSwapSubmitOutcome = (event) => {
			if (!activeSwapDialogs.get(modal)) {
				return;
			}
			const status = event.detail?.xhr?.status;
			if (
				event.type === 'htmx:afterRequest' &&
				event.detail?.successful === undefined &&
				status === 0
			) {
				return;
			}
			const failed =
				event.type === 'htmx:sendError' ||
				event.type === 'htmx:timeout' ||
				event.detail?.successful === false ||
				(typeof status === 'number' && status >= 400);
			if (!failed) {
				return;
			}
			const region = form.querySelector(
				'#ran-booster-swap-access-profile-error'
			);
			if (region) {
				const wasHidden = region.hidden;
				region.hidden = false;
				if (wasHidden) {
					window.ranBoosterAnnounce?.(
						region.textContent || '',
						'assertive',
						region
					);
				}
				region.focus?.();
			}
		};

		if (modal.dataset.bound !== 'true') {
			modal.dataset.bound = 'true';
			bindFieldErrorValidation(
				form,
				'ran-booster-swap-access-profile-error',
				validateSwapCredentialForm
			);
			replacementSelect?.addEventListener(
				'change',
				syncSwapPublicLookupTransfer
			);
			cancel?.addEventListener('click', () => {
				activeSwapDialogs.get(modal)?.close();
			});
			form.addEventListener('htmx:afterRequest', handleSwapSubmitOutcome);
			form.addEventListener('htmx:sendError', handleSwapSubmitOutcome);
			form.addEventListener('htmx:timeout', handleSwapSubmitOutcome);
		}

		document
			.querySelectorAll('.ran-booster-open-swap-credential-modal')
			.forEach((button) => {
				if (button.dataset.ranBoosterCredentialSwapBound === 'true') {
					return;
				}
				button.dataset.ranBoosterCredentialSwapBound = 'true';
				button.addEventListener('click', (event) => {
					if (
						event.ctrlKey ||
						event.metaKey ||
						event.shiftKey ||
						event.altKey ||
						event.button > 0
					) {
						return;
					}
					if (button.getAttribute('aria-disabled') === 'true') {
						event.preventDefault();
						return;
					}
					if (typeof window.ranBoosterOpenDialog !== 'function') {
						return;
					}
					clearAllFieldErrors(form);
					clearFormSummaryError(
						form,
						'ran-booster-swap-access-profile-error'
					);
					populateSwapCredentialModal(modal, button);
					syncSwapPublicLookupTransfer();
					const title =
						modal
							.querySelector('.ran-booster-dialog__title')
							?.textContent?.trim() ||
						__('Swap credential consumers', 'ran-booster');
					let open = null;
					try {
						open = window.ranBoosterOpenDialog(button, form, {
							title,
							footer,
							initialFocus: () =>
								replacementSelect && !replacementSelect.disabled
									? replacementSelect
									: cancel,
							disablePointerDismissal: true,
							closeLabel: __('Close', 'ran-booster'),
							onClose: () => {
								activeSwapDialogs.delete(modal);
								resetSwapForm();
								clearAllFieldErrors(form);
								clearFormSummaryError(
									form,
									'ran-booster-swap-access-profile-error'
								);
							},
						});
					} catch {
						open = null;
					}
					if (open) {
						activeSwapDialogs.set(modal, open);
						event.preventDefault();
					}
				});
			});
	}

	function initWebhookSecretDialog() {
		const modal = document.querySelector(
			'[data-credential-modal="webhook"]'
		);
		if (!modal) {
			return;
		}
		const form = modal.querySelector('form');
		if (!form) {
			return;
		}
		if (typeof captureModalHiddenDefaults === 'function') {
			captureModalHiddenDefaults(form);
		}
		const footer = form.querySelector('[data-dialog-footer]');
		const cancel = footer?.querySelector('[data-webhook-cancel]');
		// Share modal state across HTMX tab swaps so the persistent Cancel
		// button closes dialogs opened by newly swapped triggers.
		let state = webhookSecretModalStates.get(modal);
		if (!state) {
			state = {
				dialog: null,
				inlineTrigger: null,
			};
			webhookSecretModalStates.set(modal, state);
		}

		if (modal.dataset.bound !== 'true') {
			modal.dataset.bound = 'true';
			bindFieldErrorValidation(
				form,
				'ran-booster-webhook-profile-error',
				validateWebhookForm
			);
			const webhookScope = form.querySelector(
				'.ran-booster-webhook-scope'
			);
			webhookScope?.addEventListener('change', () => {
				updateWebhookFields(form);
				clearFieldError(form.elements['ran_booster[target]']);
			});
			form.querySelector(
				'[data-webhook-secret-generate]'
			)?.addEventListener('click', () => {
				clearFieldError(form.elements['ran_booster[secret]']);
			});
			cancel?.addEventListener('click', () => {
				if (state.dialog) {
					state.dialog.close();
					return;
				}
				if (!modal.hidden) {
					resetCredentialModal(modal);
					clearAllFieldErrors(form);
					clearFormSummaryError(
						form,
						'ran-booster-webhook-profile-error'
					);
					modal.hidden = true;
					state.inlineTrigger?.focus?.();
					state.inlineTrigger = null;
				}
			});
		}

		const openButtons = document.querySelectorAll(
			'.ran-booster-open-credential-modal[data-modal="webhook"]'
		);
		openButtons.forEach((button) => {
			if (button.dataset.ranBoosterCredentialOpenBound === 'true') {
				return;
			}
			button.dataset.ranBoosterCredentialOpenBound = 'true';
			button.addEventListener('click', (event) => {
				event.preventDefault();
				clearAllFieldErrors(form);
				clearFormSummaryError(
					form,
					'ran-booster-webhook-profile-error'
				);
				populateCredentialModal(modal, button);
				if (typeof window.ranBoosterOpenDialog === 'function') {
					let opened = null;
					try {
						opened = window.ranBoosterOpenDialog(button, form, {
							title:
								modal.querySelector(
									'.ran-booster-dialog__title'
								)?.textContent ||
								__('Add webhook secret', 'ran-booster'),
							footer,
							initialFocus: () =>
								form.elements['ran_booster[label]'],
							disablePointerDismissal: true,
							closeLabel: __('Close', 'ran-booster'),
							onClose: () => {
								state.dialog = null;
								resetCredentialModal(modal);
								clearAllFieldErrors(form);
								clearFormSummaryError(
									form,
									'ran-booster-webhook-profile-error'
								);
							},
						});
					} catch {
						opened = null;
					}
					state.dialog = opened;
				}
				if (!state.dialog) {
					state.inlineTrigger = button;
					modal.hidden = false;
					form.elements['ran_booster[label]']?.focus?.();
				}
			});
		});
	}

	function initCredentialSettings() {
		initCredentialEditor();
		initDeleteCredentialDialog();
		initSwapCredentialDialog();
		initWebhookSecretDialog();
	}

	function populateDeleteCredentialModal(modal, button) {
		const form = modal.querySelector('form');
		const usageTotal = Number.parseInt(
			button.getAttribute('data-usage-total') || '',
			10
		);
		const usageKnown = Number.isInteger(usageTotal) && usageTotal >= 0;
		const inUse = usageKnown && usageTotal > 0;
		const label =
			button.getAttribute('data-label') ||
			__('this credential', 'ran-booster');
		const inUseMessage = modal.querySelector(
			'[data-delete-credential-in-use]'
		);
		const unusedMessage = modal.querySelector(
			'[data-delete-credential-unused]'
		);
		const publicDefaultMessage = modal.querySelector(
			'[data-delete-credential-public-default]'
		);
		const transferField = modal.querySelector(
			'[data-delete-credential-public-transfer]'
		);
		const transferInput = modal.querySelector(
			'[data-delete-credential-public-transfer-input]'
		);
		const isPublicDefault =
			button.getAttribute('data-public-lookup-default') === '1';
		const packageRegion = modal.querySelector(
			'[data-delete-credential-packages]'
		);
		const packageList = modal.querySelector(
			'[data-delete-credential-package-list]'
		);
		const confirmButton = modal.querySelector(
			'[data-delete-credential-confirm]'
		);
		const replacementField = modal.querySelector(
			'[data-delete-credential-replacement-field]'
		);
		const replacementSelect = modal.querySelector(
			'[data-delete-credential-replacement]'
		);
		const deletedId = button.getAttribute('data-id') || '';
		const listedPackageCount = Number.parseInt(
			button.getAttribute('data-usage-listed') || '',
			10
		);
		const usageTemplateId =
			button.getAttribute('data-usage-template') || '';
		const usageTemplate = usageTemplateId
			? modal.ownerDocument.getElementById(usageTemplateId)
			: null;
		const showPackages =
			inUse &&
			Number.isInteger(listedPackageCount) &&
			listedPackageCount > 0 &&
			Boolean(usageTemplate);

		const hiddenDefaults =
			typeof captureModalHiddenDefaults === 'function'
				? captureModalHiddenDefaults(form)
				: null;
		form.reset();
		form.elements['ran_booster[id]'].value = deletedId;
		const deleteNonceInput =
			form?.elements?._wpnonce ||
			form?.querySelector?.('input[name="_wpnonce"]');
		if (deleteNonceInput) {
			if (button.hasAttribute?.('data-nonce')) {
				deleteNonceInput.value =
					button.getAttribute('data-nonce') || '';
			} else if (
				hiddenDefaults &&
				typeof hiddenDefaults.initialNonce === 'string'
			) {
				deleteNonceInput.value = hiddenDefaults.initialNonce;
			} else {
				deleteNonceInput.value = '';
			}
		}
		modal.querySelector('[data-delete-credential-label]').textContent =
			sprintf(
				/* translators: %s: credential label. */
				__('“%s”', 'ran-booster'),
				label
			);

		let availableReplacements = 0;
		if (replacementSelect) {
			Array.from(replacementSelect.options || []).forEach(
				function (option) {
					if (option.value === '') {
						option.disabled = false;
						option.hidden = false;
						return;
					}
					const isDeleted =
						deletedId !== '' && option.value === deletedId;
					option.disabled = isDeleted;
					option.hidden = isDeleted;
					if (!isDeleted) {
						availableReplacements += 1;
					}
				}
			);
			replacementSelect.value = '';
		}
		const showReplacement = inUse && availableReplacements > 0;
		if (replacementField) {
			replacementField.toggleAttribute('hidden', !showReplacement);
		}
		if (replacementSelect) {
			replacementSelect.disabled = !showReplacement;
			replacementSelect.required = showReplacement;
		}

		unusedMessage.toggleAttribute('hidden', !usageKnown || inUse);
		inUseMessage.toggleAttribute('hidden', !inUse);
		inUseMessage.textContent = inUse
			? sprintf(
					/* translators: %d: number of managed packages using this credential. */
					_n(
						'This credential is used by %d managed package.',
						'This credential is used by %d managed packages.',
						usageTotal,
						'ran-booster'
					),
					usageTotal
				)
			: '';
		packageList.replaceChildren();
		if (showPackages) {
			packageList.appendChild(usageTemplate.content.cloneNode(true));
		}
		packageRegion.toggleAttribute('hidden', !showPackages);
		if (modal.dataset) {
			modal.dataset.publicLookupDefault = isPublicDefault ? '1' : '0';
		}
		if (transferField) {
			transferField.toggleAttribute('hidden', true);
		}
		if (transferInput) {
			transferInput.disabled = true;
			transferInput.checked = true;
		}
		publicDefaultMessage.toggleAttribute('hidden', !isPublicDefault);
		confirmButton.disabled = !usageKnown || inUse;
		if (showReplacement) {
			confirmButton.disabled = false;
		}
	}

	function populateSwapCredentialModal(modal, button) {
		const form = modal.querySelector('form');
		const usageTotal = Number.parseInt(
			button.getAttribute('data-usage-total') || '0',
			10
		);
		const usageKnown = Number.isInteger(usageTotal) && usageTotal >= 0;
		const inUse = usageKnown && usageTotal > 0;
		const isPublicDefault =
			button.getAttribute('data-public-lookup-default') === '1';
		const label =
			button.getAttribute('data-label') ||
			__('this credential', 'ran-booster');
		const inUseMessage = modal.querySelector(
			'[data-swap-credential-in-use]'
		);
		const packageRegion = modal.querySelector(
			'[data-swap-credential-packages]'
		);
		const packageList = modal.querySelector(
			'[data-swap-credential-package-list]'
		);
		const replacementSelect = modal.querySelector(
			'[data-swap-credential-replacement]'
		);
		const replacementHelp = modal.querySelector(
			'[data-swap-credential-replacement-help]'
		);
		const publicOnlyMessage = modal.querySelector(
			'[data-swap-credential-public-only]'
		);
		const transferField = modal.querySelector(
			'[data-swap-credential-public-transfer]'
		);
		const transferInput = modal.querySelector(
			'[data-swap-credential-public-transfer-input]'
		);
		const confirmButton = modal.querySelector(
			'[data-swap-credential-confirm]'
		);
		const sourceId = button.getAttribute('data-id') || '';
		const listedPackageCount = Number.parseInt(
			button.getAttribute('data-usage-listed') || '',
			10
		);
		const usageTemplateId =
			button.getAttribute('data-usage-template') || '';
		const usageTemplate = usageTemplateId
			? modal.ownerDocument.getElementById(usageTemplateId)
			: null;
		const showPackages =
			inUse &&
			Number.isInteger(listedPackageCount) &&
			listedPackageCount > 0 &&
			Boolean(usageTemplate);

		const hiddenDefaults =
			typeof captureModalHiddenDefaults === 'function'
				? captureModalHiddenDefaults(form)
				: null;
		form.reset();
		form.elements['ran_booster[id]'].value = sourceId;
		const swapNonceInput =
			form?.elements?._wpnonce ||
			form?.querySelector?.('input[name="_wpnonce"]');
		if (swapNonceInput) {
			if (button.hasAttribute?.('data-nonce')) {
				swapNonceInput.value = button.getAttribute('data-nonce') || '';
			} else if (
				hiddenDefaults &&
				typeof hiddenDefaults.initialNonce === 'string'
			) {
				swapNonceInput.value = hiddenDefaults.initialNonce;
			} else {
				swapNonceInput.value = '';
			}
		}
		if (modal.dataset) {
			modal.dataset.publicLookupDefault = isPublicDefault ? '1' : '0';
			modal.dataset.swapUsageTotal = usageKnown ? String(usageTotal) : '';
		}
		modal.querySelector('[data-swap-credential-label]').textContent =
			sprintf(
				/* translators: %s: credential label. */
				__('“%s”', 'ran-booster'),
				label
			);

		let availableTargets = 0;
		if (replacementSelect) {
			Array.from(replacementSelect.options || []).forEach(
				function (option) {
					if (option.value === '') {
						option.disabled = false;
						option.hidden = false;
						return;
					}
					const excluded =
						(sourceId !== '' && option.value === sourceId) ||
						option.value === ':default';
					option.disabled = excluded;
					option.hidden = excluded;
					if (!excluded) {
						availableTargets += 1;
					}
				}
			);
			replacementSelect.value = '';
			replacementSelect.disabled = availableTargets === 0;
			replacementSelect.required = availableTargets > 0;
		}
		if (replacementHelp) {
			replacementHelp.textContent = inUse
				? replacementHelp.dataset.packagesMessage || ''
				: replacementHelp.dataset.publicOnlyMessage || '';
		}
		if (inUseMessage) {
			inUseMessage.toggleAttribute('hidden', !inUse);
			inUseMessage.textContent = inUse
				? sprintf(
						/* translators: %d: number of managed packages using this credential. */
						_n(
							'This credential is used by %d managed package.',
							'This credential is used by %d managed packages.',
							usageTotal,
							'ran-booster'
						),
						usageTotal
					)
				: '';
		}
		if (packageList) {
			packageList.replaceChildren();
			if (showPackages) {
				packageList.appendChild(usageTemplate.content.cloneNode(true));
			}
		}
		packageRegion?.toggleAttribute('hidden', !showPackages);
		publicOnlyMessage?.toggleAttribute('hidden', inUse || !isPublicDefault);
		transferField?.toggleAttribute('hidden', true);
		if (transferInput) {
			transferInput.disabled = inUse || !isPublicDefault;
			transferInput.checked = true;
		}
		if (confirmButton) {
			confirmButton.disabled = !usageKnown || availableTargets === 0;
		}
	}

	function populateCredentialModal(modal, button) {
		const form = modal.querySelector('form');
		const isEdit = Boolean(button.getAttribute('data-id'));
		const modalKind = modal.getAttribute('data-credential-modal');
		const providerLabel = modal.getAttribute('data-provider-label') || '';
		const labelInput = form.elements['ran_booster[label]'];

		const hiddenDefaults =
			typeof captureModalHiddenDefaults === 'function'
				? captureModalHiddenDefaults(form)
				: null;
		resetCredentialModal(modal);
		const storageSetupNote =
			form?.querySelector?.('[data-ran-booster-storage-setup-note]') ||
			modal.querySelector('[data-ran-booster-storage-setup-note]');
		if (storageSetupNote) {
			storageSetupNote.toggleAttribute('hidden', isEdit);
		}
		form.elements['ran_booster[id]'].value =
			button.getAttribute('data-id') || '';
		const modalNonceInput =
			form?.elements?._wpnonce ||
			form?.querySelector?.('input[name="_wpnonce"]');
		if (modalNonceInput) {
			if (button.hasAttribute?.('data-nonce')) {
				modalNonceInput.value = button.getAttribute('data-nonce') || '';
			} else if (
				hiddenDefaults &&
				typeof hiddenDefaults.initialNonce === 'string'
			) {
				modalNonceInput.value = hiddenDefaults.initialNonce;
			}
		}
		labelInput.value = button.getAttribute('data-label') || '';
		const requireSecret =
			isEdit &&
			modalKind === 'access' &&
			button.getAttribute('data-require-secret') === '1';
		const credentialType =
			modalKind === 'access'
				? sprintf(
						/* translators: %s: provider label. */
						__('%s repository credential', 'ran-booster'),
						providerLabel
					)
				: __('webhook secret', 'ran-booster');
		let modalTitle = sprintf(
			/* translators: %s: credential type. */
			__('Add %s', 'ran-booster'),
			credentialType
		);
		if (isEdit) {
			modalTitle = requireSecret
				? sprintf(
						/* translators: %s is the credential label. */
						__('Replace %s', 'ran-booster'),
						credentialType
					)
				: sprintf(
						/* translators: %s is the item being edited. */
						__('Edit %s', 'ran-booster'),
						credentialType
					);
		}
		modal.querySelector('.ran-booster-dialog__title').textContent =
			modalTitle;
		modal.querySelector('.ran-booster-secret-input').required =
			!isEdit || requireSecret;
		const requireSecretInput = form.elements['ran_booster[require_secret]'];
		if (requireSecretInput) {
			requireSecretInput.value = requireSecret ? '1' : '';
		}
		const returnPageInput = form.elements['ran_booster[return_page]'];
		if (returnPageInput) {
			returnPageInput.value = '';
		}

		if (modalKind === 'access') {
			const secretHelp = modal.querySelector('[data-access-secret-help]');
			if (secretHelp) {
				let helpMessage = secretHelp.dataset.addMessage;
				if (requireSecret) {
					helpMessage = secretHelp.dataset.replaceMessage;
				} else if (isEdit) {
					helpMessage = secretHelp.dataset.editMessage;
				}
				secretHelp.textContent = helpMessage;
			}
			modal.querySelector('.ran-booster-secret-input').dataset.saved =
				isEdit ? 'true' : 'false';
			const kindSelect = form.elements['ran_booster[kind]'];
			const expiryInput = form.elements['ran_booster[expires_on]'];
			const selfDestructInput =
				form.elements['ran_booster[self_destruct]'];
			kindSelect.value =
				button.getAttribute('data-kind') || kindSelect.options[0].value;
			kindSelect.dataset.originalKind = isEdit ? kindSelect.value : '';
			if (selfDestructInput) {
				selfDestructInput.checked =
					!requireSecret &&
					button.getAttribute('data-self-destruct') === '1';
			}
			if (expiryInput) {
				const providerExpiry = requireSecret
					? ''
					: button.getAttribute('data-provider-expires-on') || '';
				expiryInput.dataset.providerMax = providerExpiry;
				expiryInput.max = providerExpiry;
				let nextExpiry = '';
				if (!requireSecret) {
					nextExpiry =
						selfDestructInput && selfDestructInput.checked
							? button.getAttribute('data-destroy-on') ||
								button.getAttribute('data-expires-on') ||
								providerExpiry ||
								''
							: button.getAttribute('data-expires-on') ||
								providerExpiry ||
								'';
				}
				expiryInput.value = nextExpiry;
				expiryInput.dataset.originalValue = expiryInput.value;
				expiryInput.dataset.replacementStarted = 'false';
			}

			let configuration = {};
			try {
				configuration = JSON.parse(
					button.getAttribute('data-configuration') || '{}'
				);
			} catch {
				configuration = {};
			}

			modal
				.querySelectorAll('.ran-booster-credential-config-field input')
				.forEach(function (input) {
					const match = input.name.match(
						/\[configuration\]\[([^\]]+)\]$/
					);
					const key = match ? match[1] : '';
					input.value =
						key && typeof configuration[key] === 'string'
							? configuration[key]
							: '';
					input.dataset.originalValue = isEdit ? input.value : '';
				});
			updateCredentialFields(modal);
			updateCredentialSelfDestructFields(modal);
		} else {
			const secretLabel = modal.querySelector?.(
				'.ran-booster-webhook-secret-label'
			);
			if (secretLabel?.dataset) {
				const nextLabel = isEdit
					? secretLabel.dataset.editLabel
					: secretLabel.dataset.addLabel;
				if (nextLabel) {
					secretLabel.textContent = nextLabel;
				}
			}
			const secretInput = modal.querySelector(
				'[data-webhook-secret-input]'
			);
			secretInput.dataset.saved = isEdit ? 'true' : 'false';
			secretInput.placeholder = isEdit
				? '••••••••••'
				: secretInput.dataset.addPlaceholder || '';
			const profileId = button.getAttribute('data-id') || '';
			const scopeSelect = form.elements['ran_booster[scope]'];
			const scopes = Array.from(scopeSelect.options || [], function (o) {
				return o.value;
			});
			const scope =
				button.getAttribute('data-scope') ||
				(scopes.length && !scopes.includes('owner')
					? scopes[0]
					: 'owner');
			const target = button.getAttribute('data-target') || '';
			modal.dataset.webhookProfileId = profileId;
			if (form.dataset) {
				form.dataset.webhookProfileId = profileId;
			}
			scopeSelect.value = scope;
			ensureWebhookTargetOption(modal, scope, target, profileId);
			form.elements['ran_booster[target]'].value = target;
			const inUseWarning = modal.querySelector(
				'[data-ran-booster-webhook-in-use-warning]'
			);
			if (inUseWarning) {
				inUseWarning.toggleAttribute(
					'hidden',
					!isEdit ||
						button.getAttribute('data-webhook-in-use') !== '1'
				);
			}
			updateWebhookFields(modal);
		}
	}

	function ensureWebhookTargetOption(modal, scope, target, profileId) {
		if (!profileId || !target) {
			return;
		}

		const group = Array.from(
			modal.querySelectorAll('[data-webhook-target-options]')
		).find(function (candidate) {
			return candidate.dataset.webhookTargetOptions === scope;
		});
		if (!group) {
			return;
		}

		const normalize = function (value) {
			return value
				.trim()
				.replace(/^\/+|\/+$/g, '')
				.toLowerCase();
		};
		const existing = Array.from(group.querySelectorAll('option')).find(
			function (option) {
				return (
					option.value &&
					normalize(option.value) === normalize(target)
				);
			}
		);
		if (existing) {
			return;
		}

		const option = modal.ownerDocument.createElement('option');
		option.value = target;
		option.textContent = sprintf(
			/* translators: %s: webhook target. */
			__('%s — already configured', 'ran-booster'),
			target
		);
		option.dataset.webhookProfileId = profileId;
		group.appendChild(option);
	}

	function updateCredentialSelfDestructFields(modal) {
		const form = modal.matches('form')
			? modal
			: modal.querySelector('form');
		const checkbox = form.elements['ran_booster[self_destruct]'];
		const input = form.elements['ran_booster[expires_on]'];
		if (!checkbox || !input) {
			return;
		}

		input.required = checkbox.checked;
	}

	function updateCredentialFields(modal) {
		const select = modal.querySelector('.ran-booster-credential-kind');
		const kind = select.value;
		const option = select.options[select.selectedIndex];
		const secretInput = modal.querySelector('.ran-booster-secret-input');
		const secretLabel = modal.querySelector('.ran-booster-secret-label');

		secretLabel.textContent =
			option.getAttribute('data-secret-label') ||
			__('Credential secret', 'ran-booster');
		secretInput.placeholder =
			secretInput.dataset.saved === 'true'
				? '••••••••••'
				: option.getAttribute('data-secret-placeholder') || '';

		modal
			.querySelectorAll('.ran-booster-credential-config-field')
			.forEach(function (field) {
				const kinds = (field.getAttribute('data-kinds') || '').split(
					','
				);
				const active = kinds.includes(kind);
				const input = field.querySelector('input');
				let required = field.getAttribute('data-required') === '1';
				const rawMeta = field.getAttribute('data-kind-meta');
				if (active && rawMeta) {
					try {
						const kindMeta = JSON.parse(rawMeta);
						const meta = kindMeta?.[kind];
						if (meta && typeof meta === 'object') {
							required = Boolean(meta.required);
							if (
								meta.type === 'text' ||
								meta.type === 'email' ||
								meta.type === 'url'
							) {
								input.type = meta.type;
							}
							if (typeof meta.placeholder === 'string') {
								input.placeholder = meta.placeholder;
							}
							if (typeof meta.label === 'string') {
								const label = field.querySelector?.('label');
								const firstNode =
									label?.firstChild ?? label?.childNodes?.[0];
								if (firstNode?.nodeType === 3) {
									firstNode.textContent = meta.label + ' ';
								}
							}
							const helpId = input.id ? input.id + '-help' : '';
							let escapedHelpId = '';
							if (helpId) {
								escapedHelpId =
									typeof window !== 'undefined' &&
									typeof window.CSS?.escape === 'function'
										? window.CSS.escape(helpId)
										: helpId
												.replace(/([^\w-])/g, '\\$1')
												.replace(/^(\d)/, '\\3$1 ');
							}
							const help = helpId
								? field.querySelector?.('#' + escapedHelpId) ||
									(
										field.ownerDocument || document
									)?.getElementById?.(helpId)
								: null;
							if (help) {
								const desc =
									typeof meta.description === 'string'
										? meta.description
										: '';
								help.textContent = desc;
								help.hidden = desc === '';
								const tokens = (
									input.getAttribute?.('aria-describedby') ||
									''
								)
									.split(/\s+/)
									.filter(
										(token) => token && token !== helpId
									);
								if (desc !== '') {
									tokens.push(helpId);
								}
								if (tokens.length) {
									input.setAttribute?.(
										'aria-describedby',
										tokens.join(' ')
									);
								} else {
									input.removeAttribute?.('aria-describedby');
								}
							}
						}
					} catch {
						// Ignore malformed metadata and keep rendered defaults.
					}
				}

				field.toggleAttribute('hidden', !active);
				input.disabled = !active;
				input.required = active && required;
			});
	}

	function updateWebhookFields(modal) {
		const select = modal.querySelector('.ran-booster-webhook-scope');
		const option = select.options[select.selectedIndex];
		if (!option) {
			return;
		}
		const field = modal.querySelector('.ran-booster-webhook-target-field');
		const target = field.querySelector('[data-webhook-target]');
		const required = option.getAttribute('data-requires-target') === '1';
		const profileId = modal.dataset.webhookProfileId || '';
		let activeOptions = null;

		Array.from(select.options).forEach(function (scopeOption) {
			scopeOption.disabled =
				profileId !== '' && scopeOption.value !== option.value;
		});
		Array.from(target.options).forEach(function (targetOption) {
			const configuredFor = targetOption.dataset.webhookProfileId || '';
			targetOption.disabled =
				targetOption.value === '' ||
				(profileId !== ''
					? configuredFor !== profileId
					: configuredFor !== '');
		});
		field.toggleAttribute('hidden', !required);
		target.required = required;
		target.disabled = !required;
		target
			.querySelectorAll('[data-webhook-target-options]')
			.forEach(function (group) {
				const active =
					group.dataset.webhookTargetOptions === option.value;
				group.disabled = !active;
				group.toggleAttribute('hidden', !active);
				if (active) {
					activeOptions = group;
				}
			});
		const selected = target.options[target.selectedIndex];
		if (
			required &&
			(selected?.parentElement !== activeOptions || selected.disabled)
		) {
			const placeholder =
				activeOptions?.querySelector('option[value=""]');
			target.selectedIndex = placeholder
				? Array.from(target.options).indexOf(placeholder)
				: -1;
		}
		const targetLabel =
			option.getAttribute('data-target-label') ||
			__('Target', 'ran-booster');
		field.querySelector('.ran-booster-webhook-target-label').textContent =
			required
				? sprintf(
						/* translators: %s: required field label. */
						__('%s (required)', 'ran-booster'),
						targetLabel
					)
				: targetLabel;
		field.querySelector('.ran-booster-webhook-target-help').textContent =
			option.getAttribute('data-description') || '';
	}

	function initManualSetupContent(content) {
		if (
			!content ||
			content.dataset?.ranBoosterManualSetupBound === 'true'
		) {
			return manualSetupResets.get(content) || null;
		}
		const select = content.querySelector(
			'[data-ran-booster-manual-secret-select]'
		);
		const footer = content.querySelector(
			'[data-ran-booster-manual-setup-footer]'
		);
		const closeButton = footer?.querySelector(
			'[data-ran-booster-manual-setup-close]'
		);
		const form = content.querySelector(
			'[data-ran-booster-manual-secret-form]'
		);
		const toolRoot = content.querySelector('[data-webhook-secret-tools]');
		const secretInput = toolRoot?.querySelector(
			'[data-webhook-secret-input]'
		);
		const visibility = toolRoot?.querySelector(
			'[data-webhook-secret-visibility]'
		);
		const copy = toolRoot?.querySelector('[data-copy-value-button]');
		const status = toolRoot?.querySelector('[data-copy-value-status]');
		const hasEditableForm = Boolean(
			form &&
			select &&
			toolRoot &&
			secretInput &&
			visibility &&
			copy &&
			status
		);
		if (!hasEditableForm && !footer && !select) {
			return null;
		}
		if (content.dataset) {
			content.dataset.ranBoosterManualSetupBound = 'true';
		}

		let inDialog = false;
		const savedHint = content.querySelector(
			'[data-ran-booster-manual-saved-hint]'
		);
		const dialogCancel = footer?.querySelector(
			'[data-ran-booster-manual-secret-cancel]'
		);
		const dialogSave = footer?.querySelector(
			'[data-ran-booster-manual-secret-save]'
		);

		if (closeButton) {
			closeButton.addEventListener('click', function () {
				activeManualSetupDialog?.close();
			});
		}

		if (!hasEditableForm) {
			function resetReadOnly() {
				if (select) {
					const initial = select.dataset?.initialValue ?? '';
					const hasInitial = Array.from(select.options || []).some(
						(option) => option.value === initial
					);
					select.value = hasInitial
						? initial
						: select.options?.[0]?.value || '';
				}
				if (savedHint) {
					savedHint.hidden = !(select?.value || '').startsWith(
						'saved:'
					);
				}
				if (dialogCancel) {
					dialogCancel.hidden = true;
				}
				if (dialogSave) {
					dialogSave.hidden = true;
				}
				if (closeButton) {
					closeButton.hidden = false;
				}
			}

			const readOnlyState = {
				footer,
				reset: resetReadOnly,
				setDialogMode(next) {
					inDialog = Boolean(next);
					if (footer) {
						footer.hidden = !inDialog;
					}
					resetReadOnly();
				},
			};
			manualSetupResets.set(content, readOnlyState);
			resetReadOnly();
			return readOnlyState;
		}

		initWebhookSecretTools(content);

		const idInput = form.querySelector(
			'[data-ran-booster-manual-secret-id]'
		);
		const labelInput = form.querySelector(
			'[data-ran-booster-manual-secret-label]'
		);
		const targetInput = form.querySelector(
			'[data-ran-booster-manual-secret-target]'
		);
		const initialLabel =
			labelInput && typeof labelInput.value === 'string'
				? labelInput.value
				: '';
		const initialTarget =
			targetInput && typeof targetInput.value === 'string'
				? targetInput.value
				: '';
		const inlineActions = form.querySelector(
			'[data-ran-booster-manual-secret-actions]'
		);
		const cancelButton =
			dialogCancel ||
			form.querySelector('[data-ran-booster-manual-secret-cancel]');

		function currentManualErrorRegion() {
			return (
				form.querySelector?.(
					'[data-ran-booster-admin-mutation-error]'
				) || null
			);
		}

		function isNewOrReplace(value) {
			return value === '__new__' || value === '__replace__';
		}

		function clearManualErrors() {
			clearFieldError(secretInput);
			const errorRegion = currentManualErrorRegion();
			if (errorRegion) {
				errorRegion.hidden = true;
				errorRegion.removeAttribute?.('role');
				const primary = errorRegion.querySelector?.(
					'[data-ran-booster-ui-notice-primary]'
				);
				if (primary) {
					primary.textContent = '';
				}
			}
		}

		function syncState(generateNow) {
			clearManualErrors();
			const selectedValue = select.value || '';
			if (isNewOrReplace(selectedValue)) {
				const selectedOption = select.options?.[select.selectedIndex];
				if (idInput) {
					idInput.value = selectedOption?.dataset?.profileId || '';
				}
				if (selectedOption?.dataset?.profileNonce !== undefined) {
					const manualNonceInput =
						form?.elements?._wpnonce ||
						form?.querySelector?.('input[name="_wpnonce"]');
					if (manualNonceInput) {
						manualNonceInput.value =
							selectedOption.dataset.profileNonce;
					}
				}
				if (labelInput) {
					labelInput.value =
						selectedOption?.dataset?.profileLabel ||
						initialLabel ||
						'';
				}
				if (targetInput) {
					targetInput.value =
						selectedOption?.dataset?.profileTarget ||
						initialTarget ||
						'';
				}
				toolRoot.hidden = false;
				if (savedHint) {
					savedHint.hidden = true;
				}
				secretInput.disabled = false;
				if (inlineActions) {
					inlineActions.hidden = inDialog;
				}
				if (dialogCancel) {
					dialogCancel.hidden = false;
				}
				if (dialogSave) {
					dialogSave.hidden = false;
				}
				if (closeButton) {
					closeButton.hidden = true;
				}
				if (generateNow) {
					resetClipboard(copy);
					try {
						const generated =
							toolRoot.dataset?.ranBoosterSecretFormat ===
							'standard-webhooks'
								? generateStandardWebhooksSecret(32)
								: generateSecureBase64Url(48);
						secretInput.type = 'password';
						secretInput.value = generated;
						visibility.disabled = false;
						visibility.hidden = false;
						visibility.setAttribute('aria-pressed', 'false');
						visibility.setAttribute(
							'aria-label',
							visibility.dataset.showLabel
						);
						visibility.setAttribute(
							'title',
							visibility.dataset.showLabel
						);
						copy.disabled = false;
						status.textContent =
							status.dataset.generatedMessage || '';
						status.classList.toggle(
							'screen-reader-text',
							Boolean(status.dataset.generatedMessage)
						);
					} catch {
						secretInput.value = '';
						resetWebhookSecretTools(toolRoot);
						status.textContent =
							status.dataset.generationFailedMessage || '';
						status.classList.remove('screen-reader-text');
					}
				} else {
					secretInput.value = '';
					resetWebhookSecretTools(toolRoot);
				}
				return;
			}

			secretInput.value = '';
			secretInput.disabled = true;
			resetWebhookSecretTools(toolRoot);
			toolRoot.hidden = true;
			if (savedHint) {
				savedHint.hidden = !selectedValue.startsWith('saved:');
			}
			if (inlineActions) {
				inlineActions.hidden = true;
			}
			if (dialogCancel) {
				dialogCancel.hidden = true;
			}
			if (dialogSave) {
				dialogSave.hidden = true;
			}
			if (closeButton) {
				closeButton.hidden = false;
			}
		}

		function reset(generateIfEditable = false) {
			const initial = select.dataset?.initialValue ?? '';
			const hasInitial = Array.from(select.options || []).some(
				(option) => option.value === initial
			);
			select.value = hasInitial
				? initial
				: select.options?.[0]?.value || '';
			syncState(
				Boolean(generateIfEditable) && isNewOrReplace(select.value)
			);
		}

		select.addEventListener('change', function () {
			syncState(true);
		});

		secretInput.addEventListener('input', function () {
			clearFieldError(secretInput);
		});

		if (cancelButton) {
			cancelButton.addEventListener('click', function () {
				const initial = select.dataset?.initialValue ?? '';
				if (
					inDialog &&
					isNewOrReplace(initial) &&
					activeManualSetupDialog
				) {
					activeManualSetupDialog.close();
					return;
				}
				reset(false);
			});
		}

		form.addEventListener('submit', function (event) {
			if (!isNewOrReplace(select.value || '')) {
				event.preventDefault();
				return;
			}
			clearManualErrors();
			secretInput.value = secretInput.value.trim();
			const secretValue = secretInput.value;
			if (!secretValue) {
				const message = __('Enter the webhook secret.', 'ran-booster');
				event.preventDefault();
				event.stopImmediatePropagation?.();
				setFieldError(secretInput, message);
				window.ranBoosterAnnounce?.(message, 'assertive');
				secretInput.focus();
				return;
			}
			if (secretValue.length < 32 || secretValue.length > 512) {
				const message = __(
					'Webhook secrets must be between 32 and 512 characters.',
					'ran-booster'
				);
				event.preventDefault();
				event.stopImmediatePropagation?.();
				setFieldError(secretInput, message);
				window.ranBoosterAnnounce?.(message, 'assertive');
				secretInput.focus();
			}
		});

		const initialErrorRegion = currentManualErrorRegion();
		const errorRegionText = String(
			initialErrorRegion?.querySelector?.(
				'[data-ran-booster-ui-notice-primary]'
			)?.textContent ||
				initialErrorRegion?.textContent ||
				''
		).trim();
		const hasServerManualError =
			secretInput.getAttribute?.('aria-invalid') === 'true' ||
			Boolean(
				initialErrorRegion &&
				!initialErrorRegion.hidden &&
				errorRegionText
			);
		let pendingServerError = hasServerManualError;

		const state = {
			footer,
			reset,
			consumePendingServerError() {
				if (!pendingServerError) {
					return false;
				}
				pendingServerError = false;
				return true;
			},
			setDialogMode(next) {
				inDialog = Boolean(next);
				if (footer) {
					footer.hidden = !inDialog;
				}
				if (inlineActions) {
					inlineActions.hidden =
						inDialog || !isNewOrReplace(select.value || '');
				}
			},
		};
		manualSetupResets.set(content, state);
		const isHiddenDialogSource = Boolean(
			content.closest?.('[data-ran-booster-manual-setup-source]')
		);
		if (!hasServerManualError) {
			reset(!isHiddenDialogSource);
		}
		return state;
	}

	function initManualWebhookSetup(root = document) {
		root.querySelectorAll?.(
			'[data-ran-booster-manual-setup-content]'
		).forEach(function (content) {
			initManualSetupContent(content);
		});

		root.querySelectorAll?.('[data-ran-booster-manual-setup-open]').forEach(
			function (button) {
				if (button.dataset?.ranBoosterManualSetupOpenBound === 'true') {
					return;
				}
				if (button.dataset) {
					button.dataset.ranBoosterManualSetupOpenBound = 'true';
				}
				button.addEventListener('click', function () {
					if (
						button.disabled ||
						button.getAttribute?.('aria-disabled') === 'true'
					) {
						return;
					}
					const section =
						button.closest?.(
							'.ran-booster-repository-webhook-section'
						) || document;
					const source = section.querySelector?.(
						'[data-ran-booster-manual-setup-source]'
					);
					const content = source?.querySelector?.(
						'[data-ran-booster-manual-setup-content]'
					);
					if (!content) {
						return;
					}
					const state = initManualSetupContent(content);
					const footer = state?.footer || null;
					const preserveServerError = Boolean(
						state?.consumePendingServerError?.()
					);
					state?.setDialogMode(true);
					if (!preserveServerError) {
						state?.reset(true);
					}
					if (typeof window.ranBoosterOpenDialog === 'function') {
						const handle = window.ranBoosterOpenDialog(
							button,
							content,
							{
								title: __('Manual setup', 'ran-booster'),
								footer,
								closeLabel: __('Close', 'ran-booster'),
								className: 'ran-booster-manual-setup-dialog',
								disablePointerDismissal: true,
								onClose() {
									if (activeManualSetupDialog === handle) {
										activeManualSetupDialog = null;
									}
									state?.setDialogMode(false);
									state?.reset(false);
								},
							}
						);
						if (handle) {
							activeManualSetupDialog = handle;
							return;
						}
					}
					state?.setDialogMode(false);
					if (!preserveServerError) {
						state?.reset(true);
					}
					source.classList.toggle('hide-if-js');
				});
			}
		);
	}
})();
