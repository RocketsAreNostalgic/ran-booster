/**
 * General Settings form state, switch submission sequencing, and disclosure/focus preservation.
 * Owns `[data-ran-booster-settings-scope]` forms and coordinates with HTMX swap events.
 */
(() => {
	if (window.ranBoosterSettingsInitialized) {
		return;
	}
	window.ranBoosterSettingsInitialized = true;
	const states = new Map();
	const requests = new WeakMap();
	const selector = '[data-ran-booster-settings-scope]';
	let nativeSubmitting;
	let activeRequest;
	const waiting = new Map();
	const startupGestureActive = () =>
		[...document.querySelectorAll(selector)].some(
			(form) =>
				[
					'hide_github',
					'self_update_discovery',
					'branch_sources',
					'mutable_release_auto_updates',
					'deployment_failure_emails',
					'security_advisories',
				].includes(form.dataset.ranBoosterSettingsScope) &&
				(form.matches(':active') || form.querySelector(':active'))
		);
	let startupPending = Boolean(window.htmx && startupGestureActive());
	const __ = window.wp?.i18n?.__ || ((message) => message);
	const fingerprint = (form) =>
		JSON.stringify(
			[...new FormData(form)].filter(([name]) =>
				name.startsWith('ran_booster[preferences][')
			)
		);
	const stateFor = (element) =>
		states.get(
			element?.closest?.(selector)?.dataset.ranBoosterSettingsScope
		);
	const configDisclosureSelector =
		'[data-ran-booster-ui-disclosure="settings-configuration"]';
	const configDisclosureId = (host) =>
		host?.getAttribute?.('data-ran-booster-configuration-id') ||
		host?.querySelector?.('details[id]')?.id ||
		'';
	const configDisclosureTrigger = (host) =>
		host?.querySelector?.('[role="button"]') ||
		host?.querySelector?.('details > summary') ||
		null;
	const openConfigDisclosures = (region) =>
		[...(region?.querySelectorAll?.(configDisclosureSelector) || [])]
			.filter((host) => {
				const trigger = host?.querySelector?.('[role="button"]');
				if (trigger) {
					return trigger.getAttribute?.('aria-expanded') === 'true';
				}
				return Boolean(host?.querySelector?.('details')?.open);
			})
			.map(configDisclosureId)
			.filter(Boolean);
	const restoreConfigDisclosures = (region, openIds) => {
		if (!openIds?.length) {
			return;
		}
		for (const host of region?.querySelectorAll?.(
			configDisclosureSelector
		) || []) {
			if (!openIds.includes(configDisclosureId(host))) {
				continue;
			}
			const trigger = host?.querySelector?.('[role="button"]');
			if (trigger) {
				if (trigger.getAttribute?.('aria-expanded') === 'false') {
					trigger.click?.();
				}
			} else {
				const details = host?.querySelector?.('details');
				if (details) {
					details.open = true;
				}
			}
		}
	};
	const focusId = (state, element) => {
		if (
			state.toggle
				?.closest?.('[data-ran-booster-ui-switch="general-preference"]')
				?.contains?.(element)
		) {
			return state.toggle.id;
		}
		const disclosure = element?.closest?.(configDisclosureSelector);
		const disclosureId =
			disclosure?.matches?.(configDisclosureSelector) ||
			disclosure?.getAttribute?.('data-ran-booster-ui-disclosure') ===
				'settings-configuration'
				? configDisclosureId(disclosure)
				: '';
		if (disclosureId) {
			const trigger = configDisclosureTrigger(disclosure);
			if (
				trigger &&
				(element === trigger || trigger.contains?.(element))
			) {
				return `${disclosureId}-summary`;
			}
		}
		return element.id;
	};
	const pending = (state) =>
		Boolean(
			state.flight ||
			state.queued ||
			state.unknown ||
			(state.toggle
				? state.toggle.checked !== state.confirmed
				: fingerprint(state.form) !== state.initial)
		);
	// A failed or unconfirmed save, an invalid field or a deep link must never
	// sit inside a collapsed Card. Opening goes through the Card's own trigger
	// (or its native details before the public Disclosure mounts), so the
	// shared Disclosure keeps owning the open state. Non-hash callers (such as
	// `invalid`) skip the element itself because a Card's header is always
	// visible; fragment deep links (e.g. `#ran-booster-storage`) pass
	// `includeSelf = true` so targeting a collapsed Card host opens it.
	const hostSelector = '[data-ran-booster-ui-disclosure="settings-card"]';
	const reveal = (element, includeSelf = false) => {
		let opened = false;
		let host = element?.closest?.(hostSelector);
		if (!includeSelf && host === element) {
			host = null;
		}
		for (; host; host = host.parentElement?.closest?.(hostSelector)) {
			const trigger = host.querySelector('[role="button"]');
			const details = host.querySelector(':scope > details:not([open])');
			if (trigger?.getAttribute('aria-expanded') === 'false') {
				trigger.click();
				opened = true;
			} else if (!trigger && details) {
				details.open = true;
				opened = true;
			}
		}
		return opened;
	};
	const showError = (state, message) => {
		const error = state.form.querySelector(
			'[data-ran-booster-admin-mutation-error]'
		);
		const primary =
			error.querySelector('[data-ran-booster-ui-notice-primary]') ||
			(!error.hasAttribute('data-ran-booster-ui-notice') ? error : null);
		if (primary) {
			primary.textContent = message;
		}
		for (const detail of error.querySelectorAll(
			'[data-ran-booster-ui-notice-detail]'
		)) {
			detail.hidden = true;
		}
		for (const field of error.querySelectorAll(
			'[data-ran-booster-ui-notice-request-field]'
		)) {
			field.textContent = '';
		}
		for (const summary of error.querySelectorAll(
			'[data-ran-booster-field-error-summary]'
		)) {
			summary.remove?.();
		}
		error.removeAttribute?.('data-ran-booster-field-summary-only');
		error.removeAttribute?.('data-ran-booster-general-warning');
		error.removeAttribute?.('data-ran-booster-feedback-taken');
		window.ranBoosterNotice?.setIntent?.(error, 'error');
		error.setAttribute('data-ran-booster-save-level-error', '');
		error.setAttribute(
			'data-feedback-key',
			`general_settings_${state.scope}`
		);
		error.hidden = false;
		error.setAttribute('tabindex', '-1');
		reveal(error);
		const active = error.ownerDocument?.activeElement;
		if (
			!active ||
			active === error.ownerDocument?.body ||
			state.form.contains?.(active)
		) {
			error.focus?.();
		}
		window.ranBoosterAnnounce(message, 'assertive', error);
		window.ranBoosterFeedback?.consume?.();
	};
	const update = (state) => {
		const dirty = pending(state);
		const status = state.form.querySelector(
			state.toggle
				? '[data-ran-booster-toggle-status]'
				: '[data-ran-booster-unsaved]'
		);
		let message;
		if (state.toggle) {
			message = state.confirmed
				? __('Active', 'ran-booster')
				: __('Inactive', 'ran-booster');
			window.ranBoosterBadge?.update(
				status,
				message,
				state.confirmed ? 'stable' : 'draft'
			);
		} else {
			message = dirty
				? __('Unsaved numeric changes.', 'ran-booster')
				: __('No pending numeric changes.', 'ran-booster');
			if (state.queued) {
				message = __('Waiting to save…', 'ran-booster');
			}
			if (state.flight) {
				message = __('Saving…', 'ran-booster');
			}
		}
		if (!state.toggle && status && status.textContent !== message) {
			status.textContent = message;
			// A failed or unconfirmed save already announced its error.
			if (!state.failed && !state.unknown) {
				window.ranBoosterAnnounce(message);
			}
		}
		state.form.classList.toggle('ran-booster-settings--pending', dirty);
		const retry = state.form.querySelector(
			'[data-ran-booster-toggle-save]'
		);
		if (retry) {
			const hide = Boolean(
				window.htmx && !state.unknown && !state.failed
			);
			if (!hide || !startupPending) {
				retry.hidden = hide;
			}
		}
		state.toggle?.dispatchEvent(
			new CustomEvent('ran-booster:ui-switch-update', { bubbles: true })
		);
	};
	const bind = (deferredScope = null) => {
		for (const form of document.querySelectorAll(selector)) {
			const scope = form.dataset.ranBoosterSettingsScope;
			if (states.get(scope)?.form === form) {
				continue;
			}
			const error = form.querySelector(
				'[data-ran-booster-admin-mutation-error]'
			);
			const state = {
				form,
				scope,
				toggle: form.querySelector('input[role="switch"]'),
				confirmed: form.dataset.ranBoosterConfirmed === '1',
				intent: 0,
				initial: form.dataset.ranBoosterBaseline,
				failed: error.hasAttribute('data-ran-booster-ui-notice')
					? error.hasAttribute('data-ran-booster-general-failed') &&
						!error.hasAttribute('data-ran-booster-general-warning')
					: !error.hidden,
				unknown: false,
				flight: null,
			};
			states.set(scope, state);
			if (scope !== deferredScope) {
				update(state);
			}
		}
		for (const [scope, state] of states) {
			if (!state.form.isConnected) {
				states.delete(scope);
			}
		}
	};
	const submit = (state) => {
		if (
			!state.flight &&
			!state.toggle?.disabled &&
			state.form.isConnected
		) {
			window.htmx?.process?.(state.form);
			state.form.requestSubmit();
		}
	};
	const queue = (state) => {
		state.queued = true;
		if (!state.toggle && !state.locked) {
			state.locked = [
				...state.form.querySelectorAll('input[type="number"]'),
			].filter((control) => !control.disabled);
			state.locked.forEach((control) => {
				control.disabled = true;
			});
		}
		waiting.set(state.scope, state);
		update(state);
	};
	const unlock = (state) => {
		state.locked?.forEach((control) => {
			control.disabled = false;
		});
		state.locked = null;
		state.queued = false;
	};
	const uncertain = (state) => {
		state.flight = null;
		state.unknown = true;
		state.failed = true;
		showError(
			state,
			__(
				"Booster didn't get a reply, so this may have finished. Reload the page to check.",
				'ran-booster'
			)
		);
		update(state);
	};
	const scheduleStartupPresentation = () => {
		if (!startupPending) {
			return;
		}
		setTimeout(() => {
			if (!startupPending || startupGestureActive()) {
				return;
			}
			startupPending = false;
			for (const state of states.values()) {
				const retry = state.form.querySelector(
					'[data-ran-booster-toggle-save]'
				);
				if (state.form.isConnected && retry) {
					retry.hidden = Boolean(
						window.htmx && !state.unknown && !state.failed
					);
				}
			}
		});
	};
	['click', 'pointerup', 'pointercancel', 'keyup'].forEach((event) =>
		document.addEventListener(event, scheduleStartupPresentation, true)
	);
	// Release the first-paint hold on the Save setting actions; bind() now owns
	// whether each one is shown.
	document.body.classList.add('ran-booster-settings-ready');
	bind();
	const fieldErrorIndicator = (input) => {
		const id = input?.getAttribute?.('data-error-target');
		return id ? document.getElementById?.(id) || null : null;
	};
	const setFieldError = (input, message) => {
		const indicator = fieldErrorIndicator(input);
		if (!input || !indicator) {
			return;
		}
		const text = indicator.querySelector?.('span');
		if (text) {
			text.textContent = message;
		} else {
			indicator.textContent = message;
		}
		indicator.hidden = false;
		input.setAttribute('aria-invalid', 'true');
		const existing = (input.getAttribute('aria-describedby') || '')
			.split(/\s+/)
			.filter(Boolean);
		if (indicator.id && !existing.includes(indicator.id)) {
			input.setAttribute(
				'aria-describedby',
				[indicator.id, ...existing].join(' ')
			);
		}
	};
	const clearFieldError = (input) => {
		if (!input || input.getAttribute?.('aria-invalid') !== 'true') {
			return;
		}
		input.removeAttribute?.('aria-invalid');
		const indicator = fieldErrorIndicator(input);
		if (!indicator) {
			return;
		}
		const remaining = (input.getAttribute('aria-describedby') || '')
			.split(/\s+/)
			.filter((token) => token && token !== indicator.id);
		if (remaining.length) {
			input.setAttribute('aria-describedby', remaining.join(' '));
		} else {
			input.removeAttribute?.('aria-describedby');
		}
		const text = indicator.querySelector?.('span');
		if (text) {
			text.textContent = '';
		}
		indicator.hidden = true;
	};
	const hasSaveLevelNotice = (notice) =>
		Boolean(
			notice &&
			(notice.hasAttribute?.('data-ran-booster-save-level-error') ||
				(!notice.hidden &&
					!notice.hasAttribute?.(
						'data-ran-booster-field-summary-only'
					)))
		);
	const clearNumericSummary = (form) => {
		const notice = form?.querySelector?.(
			'[data-ran-booster-admin-mutation-error]'
		);
		if (!notice) {
			return;
		}
		for (const summary of notice.querySelectorAll?.(
			'[data-ran-booster-field-error-summary]'
		) || []) {
			summary.remove?.();
		}
		if (notice.hasAttribute?.('data-ran-booster-field-summary-only')) {
			notice.removeAttribute?.('data-ran-booster-field-summary-only');
			const primary = notice.querySelector?.(
				'[data-ran-booster-ui-notice-primary]'
			);
			if (primary) {
				primary.textContent = '';
			}
			notice.hidden = true;
		}
	};
	const pruneNumericSummary = (form, fieldId) => {
		const notice = form?.querySelector?.(
			'[data-ran-booster-admin-mutation-error]'
		);
		if (!notice) {
			return;
		}
		const summaries = [
			...(notice.querySelectorAll?.(
				'[data-ran-booster-field-error-summary]'
			) || []),
		];
		let remaining = 0;
		for (const summary of summaries) {
			const items = [...(summary.children || [])];
			for (const item of items) {
				const itemId =
					item.getAttribute?.('data-field-id') ||
					(
						item.querySelector?.('a')?.getAttribute?.('href') || ''
					).replace(/^#/, '');
				if (fieldId && itemId === fieldId) {
					item.remove?.();
				}
			}
			remaining += (summary.children || []).length;
		}
		if (
			remaining === 0 ||
			!form.querySelector?.('input[type="number"][aria-invalid="true"]')
		) {
			clearNumericSummary(form);
		}
	};
	const validateNumericInput = (input) => {
		if (input.validity?.badInput) {
			return false;
		}
		const raw = String(input.value ?? '');
		if (input.name === 'ran_booster[preferences][max_download_mib]') {
			if (!/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,20})?$/.test(raw)) {
				return false;
			}
			const mib = Number(raw);
			const bytes = Math.round(mib * 1048576);
			return (
				Number.isFinite(mib) &&
				mib >= 1 &&
				mib <= 536870911 / 1048576 &&
				bytes >= 1048576 &&
				bytes <= 536870911
			);
		}
		if (!/^(?:0|[1-9][0-9]*)$/.test(raw)) {
			return false;
		}
		const value = Number(raw);
		const minAttr = input.getAttribute?.('min');
		const maxAttr = input.getAttribute?.('max');
		const min =
			minAttr !== null && minAttr !== undefined && minAttr !== ''
				? Number(minAttr)
				: NaN;
		const max =
			maxAttr !== null && maxAttr !== undefined && maxAttr !== ''
				? Number(maxAttr)
				: NaN;
		return (
			Number.isSafeInteger(value) &&
			(!Number.isFinite(min) || value >= min) &&
			(!Number.isFinite(max) || value <= max)
		);
	};
	const validateNumericForm = (form) => {
		const inputs = [
			...(form.querySelectorAll?.('input[type="number"]') || []),
		].filter(
			(input) =>
				!input.disabled &&
				Boolean(input.getAttribute?.('data-error-target'))
		);
		if (!inputs.length) {
			return true;
		}
		const invalid = [];
		for (const input of inputs) {
			clearFieldError(input);
			if (!validateNumericInput(input)) {
				const message =
					input.getAttribute('data-error-message') ||
					__(
						'Enter a valid value within the displayed limits.',
						'ran-booster'
					);
				setFieldError(input, message);
				invalid.push({
					input,
					label: input.getAttribute('data-field-label') || '',
					message,
				});
			}
		}
		clearNumericSummary(form);
		if (!invalid.length) {
			return true;
		}
		const notice = form.querySelector?.(
			'[data-ran-booster-admin-mutation-error]'
		);
		if (notice) {
			const saveLevel = hasSaveLevelNotice(notice);
			const primary = notice.querySelector?.(
				'[data-ran-booster-ui-notice-primary]'
			);
			if (invalid.length > 1) {
				const summaryMessage = __(
					'Review the highlighted fields before saving.',
					'ran-booster'
				);
				if (!saveLevel) {
					for (const detail of notice.querySelectorAll?.(
						'[data-ran-booster-ui-notice-detail]'
					) || []) {
						detail.hidden = true;
					}
					if (primary) {
						primary.textContent = summaryMessage;
					}
					notice.setAttribute(
						'data-ran-booster-field-summary-only',
						''
					);
				}
				const content = notice.querySelector?.(
					'[data-ran-booster-ui-notice-content]'
				);
				const doc = form.ownerDocument || document;
				if (content && typeof doc.createElement === 'function') {
					const list = doc.createElement('ul');
					list.setAttribute(
						'data-ran-booster-field-error-summary',
						''
					);
					list.setAttribute(
						'data-ran-booster-ui-notice-request-field',
						''
					);
					for (const { input, label, message } of invalid) {
						const item = doc.createElement('li');
						const text = label ? `${label}: ${message}` : message;
						if (input.id) {
							item.setAttribute('data-field-id', input.id);
							const link = doc.createElement('a');
							link.setAttribute('href', `#${input.id}`);
							link.textContent = text;
							item.appendChild(link);
						} else {
							item.textContent = text;
						}
						list.appendChild(item);
					}
					content.appendChild(list);
				}
				notice.setAttribute('tabindex', '-1');
				notice.hidden = false;
				window.ranBoosterAnnounce?.(
					summaryMessage,
					'assertive',
					notice
				);
			} else if (!saveLevel) {
				if (primary) {
					primary.textContent = '';
				}
				notice.hidden = true;
			}
		}
		reveal(invalid[0].input);
		invalid[0].input.focus?.();
		return false;
	};
	const focusInvalidSettingsInput = () => {
		const input =
			document.querySelector?.(
				'[data-ran-booster-storage-reset-form] [data-ran-booster-reset-confirmation][aria-invalid="true"]'
			) ||
			document.querySelector?.(
				'[data-ran-booster-settings-scope="numeric"] input[type="number"][aria-invalid="true"][autofocus]:not(:disabled)'
			);
		if (!input) {
			return;
		}
		reveal(input);
		const doc = input.ownerDocument || document;
		if (!doc.activeElement || doc.activeElement === doc.body) {
			input.focus?.();
		}
	};
	const clearIfValidatedField = (target) => {
		if (!target?.getAttribute?.('data-error-target')) {
			return;
		}
		clearFieldError(target);
		const numericForm = target.closest?.(
			'[data-ran-booster-settings-scope="numeric"]'
		);
		if (numericForm) {
			pruneNumericSummary(numericForm, target.id || '');
		}
	};
	document.addEventListener('click', (event) => {
		const link = event.target?.closest?.(
			'[data-ran-booster-field-error-summary] a[href^="#"]'
		);
		if (!link) {
			return;
		}
		const target = document.getElementById?.(
			link.getAttribute('href').slice(1)
		);
		if (target) {
			event.preventDefault();
			reveal(target);
			target.focus?.();
		}
	});
	document.addEventListener('input', (event) => {
		clearIfValidatedField(event.target);
		const state = stateFor(event.target);
		if (state && !state.toggle) {
			update(state);
		}
	});
	document.addEventListener('change', (event) => {
		clearIfValidatedField(event.target);
		const state = stateFor(event.target);
		if (!state || (state.toggle && event.target !== state.toggle)) {
			return;
		}
		if (state.toggle) {
			++state.intent;
		}
		update(state);
		if (state.toggle && window.htmx && !state.unknown && !state.failed) {
			submit(state);
		}
	});
	document.addEventListener(
		'submit',
		(event) => {
			if (
				event.target?.hasAttribute?.(
					'data-ran-booster-storage-reset-form'
				)
			) {
				const input = event.target.querySelector?.(
					'[data-ran-booster-reset-confirmation]'
				);
				if (input) {
					const expected =
						input.getAttribute(
							'data-ran-booster-reset-confirmation'
						) ||
						input.getAttribute('pattern') ||
						'';
					if ((input.value || '') !== expected) {
						event.preventDefault();
						setFieldError(
							input,
							input.getAttribute('data-error-message') || ''
						);
						reveal(input);
						input.focus?.();
						return;
					}
					clearFieldError(input);
				}
				return;
			}
			const state = stateFor(event.target);
			if (!state) {
				return;
			}
			if (state.flight) {
				event.preventDefault();
				return;
			}
			if (state.scope === 'numeric' && !validateNumericForm(state.form)) {
				event.preventDefault();
				event.stopImmediatePropagation();
				return;
			}
			if (window.htmx && activeRequest) {
				event.preventDefault();
				event.stopImmediatePropagation();
				queue(state);
				return;
			}
			if (!window.htmx) {
				nativeSubmitting = state;
				queueMicrotask(() => {
					if (event.defaultPrevented) {
						nativeSubmitting = null;
					}
				});
			}
		},
		true
	);
	document.addEventListener(
		'htmx:beforeRequest',
		(event) => {
			const state = stateFor(event.detail?.elt);
			if (!state) {
				if (
					[...states.values()].some(
						(item) =>
							pending(item) &&
							event.detail?.target?.contains(item.form)
					)
				) {
					if (
						// eslint-disable-next-line no-alert -- Enhanced navigation requires an explicit leave decision.
						!window.confirm(
							__(
								'Leave Settings with unsaved or unconfirmed changes?',
								'ran-booster'
							)
						)
					) {
						event.preventDefault();
					}
				}
				return;
			}
			if (state.flight || activeRequest) {
				event.preventDefault();
				return;
			}
			const origin = state.form.ownerDocument.activeElement;
			const record = {
				state,
				desired: state.toggle?.checked,
				intent: state.intent,
				region: state.form.parentElement,
				values: [...new FormData(state.form)].filter(([name]) =>
					name.startsWith('ran_booster[preferences][')
				),
				token: state.form.elements.namedItem('ran_booster[token]')
					.value,
				focus: state.form.parentElement.contains(origin)
					? focusId(state, origin)
					: null,
				active: origin,
				applied: false,
			};
			state.flight = record;
			activeRequest = record;
			requests.set(event.detail.xhr, record);
			if (state.toggle) {
				window.ranBoosterAnnounce?.(__('Saving…', 'ran-booster'));
			}
			update(state);
		},
		true
	);
	document.addEventListener(
		'htmx:beforeOnLoad',
		(event) => {
			const record = requests.get(event.detail?.xhr);
			if (!record) {
				return;
			}
			const { state } = record;
			if (!state.form.isConnected || state.flight !== record) {
				event.preventDefault();
				return;
			}
			try {
				const parsed = new window.DOMParser().parseFromString(
					event.detail.xhr.responseText,
					'text/html'
				);
				const responseForm = parsed
					.getElementById(`ran-booster-general-${state.scope}`)
					?.querySelector(selector);
				const badge =
					state.toggle &&
					responseForm?.querySelector(
						'[data-ran-booster-toggle-status][data-ran-booster-badge]'
					);
				const error = responseForm?.querySelector(
					'[data-ran-booster-admin-mutation-error][data-ran-booster-ui-notice]'
				);
				const content = error?.querySelector(
					'[data-ran-booster-ui-notice-content]'
				);
				const baseline = JSON.parse(
					responseForm?.dataset.ranBoosterBaseline || 'null'
				);
				if (
					!responseForm ||
					responseForm.dataset.ranBoosterSettingsScope !==
						state.scope ||
					!responseForm.elements.namedItem('ran_booster[token]')
						?.value ||
					!error ||
					!content ||
					!content.querySelector(
						'[data-ran-booster-ui-notice-primary]'
					) ||
					!responseForm.querySelector(
						state.toggle
							? '[data-ran-booster-toggle-status]'
							: '[data-ran-booster-unsaved]'
					) ||
					!responseForm.querySelector(
						state.toggle
							? '[data-ran-booster-toggle-save]'
							: '#ran-booster-save-numeric-bottom'
					) ||
					!record.values.every(([name]) =>
						responseForm.elements.namedItem(name)
					) ||
					!Array.isArray(baseline) ||
					!baseline.every(
						(pair) =>
							Array.isArray(pair) &&
							pair.length === 2 &&
							typeof pair[0] === 'string' &&
							typeof pair[1] === 'string' &&
							Number.isFinite(Number(pair[1]))
					) ||
					(state.toggle &&
						(!badge ||
							!responseForm.querySelector(
								'input[role="switch"]'
							) ||
							!['0', '1'].includes(
								responseForm.dataset.ranBoosterConfirmed
							)))
				) {
					event.preventDefault();
					return;
				}
			} catch {
				event.preventDefault();
				return;
			}
			record.openDisclosures = openConfigDisclosures(record.region);
			const active = state.form.ownerDocument.activeElement;
			if (record.region.contains(active)) {
				record.focus = focusId(state, active);
				record.active = active;
			} else if (active !== state.form.ownerDocument.body) {
				record.focus = null;
				record.active = active;
			}
			try {
				const message = JSON.parse(
					event.detail.xhr.getResponseHeader('HX-Trigger-After-Swap')
				)?.['ran-booster:admin-mutation-success']?.message;
				record.confirmedResponse =
					typeof message === 'string' && message.length > 0;
			} catch {
				record.confirmedResponse = false;
			}
			state.form.toggleAttribute(
				'data-ran-booster-general-unconfirmed',
				Boolean(state.toggle && record.desired !== state.toggle.checked)
			);
		},
		true
	);
	document.addEventListener('htmx:afterSwap', (event) => {
		const record = requests.get(event.detail?.xhr);
		if (!record) {
			bind();
			return;
		}
		const { state } = record;
		if (
			record.applied ||
			event.target?.id !== `ran-booster-general-${state.scope}`
		) {
			return;
		}
		const region = document.getElementById(
			`ran-booster-general-${state.scope}`
		);
		if (
			!region ||
			region === record.region ||
			!region.querySelector(selector)
		) {
			uncertain(state);
			return;
		}
		record.applied = true;
		const desired = state.toggle?.checked;
		bind(state.scope);
		restoreConfigDisclosures(region, record.openDisclosures);
		const next = states.get(state.scope);
		let saved = Boolean(
			record.confirmedResponse &&
			region.hasAttribute('data-ran-booster-general-saved')
		);
		const normalize = (values) =>
			JSON.stringify(
				values.map(([name, value]) => [
					name,
					name.endsWith('[max_download_mib]')
						? Math.round(Number(value) * 1048576)
						: Number(value),
				])
			);
		const conflict =
			saved &&
			(next.toggle
				? next.confirmed !== record.desired
				: normalize(JSON.parse(next.initial)) !==
					normalize(record.values));
		if (conflict) {
			saved = false;
			state.form.setAttribute('data-ran-booster-general-unconfirmed', '');
			let current = JSON.parse(next.initial)
				.map(([, value]) => value)
				.join(' / ');
			if (next.toggle) {
				current = next.confirmed
					? __('On', 'ran-booster')
					: __('Off', 'ran-booster');
			}
			showError(
				next,
				__(
					'Settings changed before confirmation. Review the current saved values before retrying:',
					'ran-booster'
				) +
					' ' +
					current
			);
			if (!next.toggle) {
				for (const [name, value] of record.values) {
					next.form.elements.namedItem(name).value = value;
				}
			}
		}
		const scopeError = next.form.querySelector(
			'[data-ran-booster-admin-mutation-error]'
		);
		const partialWarning = Boolean(
			scopeError?.hasAttribute?.('data-ran-booster-general-warning')
		);
		record.saved = saved || partialWarning;
		next.failed = !saved && !partialWarning;
		next.unknown =
			(!record.confirmedResponse &&
				region.hasAttribute('data-ran-booster-general-saved')) ||
			(!saved &&
				!partialWarning &&
				!conflict &&
				!scopeError.hasAttribute('data-ran-booster-general-failed'));
		if (next.toggle) {
			next.intent = state.intent;
			if (next.unknown) {
				next.confirmed = state.confirmed;
				next.form.dataset.ranBoosterConfirmed = state.confirmed
					? '1'
					: '0';
			}
			next.toggle.checked =
				saved || next.unknown || state.intent > record.intent
					? desired
					: next.confirmed;
			// htmx carries focus by id to the swapped-in native checkbox, and a
			// focused checkbox keeps the styled Switch from mounting. Release
			// it here; the focus restore below returns it to the Switch.
			if (
				record.focus === next.toggle.id &&
				next.form.ownerDocument.activeElement === next.toggle
			) {
				next.toggle.blur();
			}
		}
		if (next.unknown) {
			next.form.elements.namedItem('ran_booster[token]').value =
				record.token;
			if (!next.toggle) {
				for (const [name, value] of record.values) {
					next.form.elements.namedItem(name).value = value;
				}
			}
		}
		if (next.unknown) {
			uncertain(next);
		} else {
			update(next);
		}
		const navigation = region.querySelector(
			'template[data-ran-booster-general-navigation]'
		);
		if (navigation) {
			const host = document.querySelector('.ran-admin-shell__navigation');
			if (host) {
				const active = host.ownerDocument.activeElement;
				const focused = host.contains(active);
				const href = focused ? active.getAttribute('href') : null;
				host.dispatchEvent(
					new CustomEvent('htmx:beforeCleanupElement', {
						bubbles: true,
						detail: { elt: host },
					})
				);
				host.replaceChildren(navigation.content.cloneNode(true));
				if (focused) {
					(
						Array.from(host.querySelectorAll('a[href]')).find(
							(link) => link.getAttribute('href') === href
						) ||
						host.querySelector('a[aria-current="page"]') ||
						host.querySelector('a[href]')
					)?.focus({ preventScroll: true });
				}
				document.dispatchEvent(new Event('ran-booster:ui-ready'));
			}
			navigation.remove();
		}
		const active = next.form.ownerDocument.activeElement;
		const restoreFocus =
			record.focus &&
			(active === null ||
				active === record.active ||
				active === next.form.ownerDocument.body ||
				(active.isConnected &&
					region.contains(active) &&
					active.id === record.focus));
		if (saved && restoreFocus) {
			const host =
				record.focus === next.toggle?.id &&
				next.toggle.closest(
					'[data-ran-booster-ui-switch="general-preference"]'
				);
			let control = host?.hasAttribute?.('data-ran-booster-ui-mounted')
				? host.querySelector(
						':scope > [data-ran-booster-ui-switch-mount] button[role="switch"]'
					)
				: null;
			if (!control && record.focus.endsWith('-summary')) {
				const disclosureId = record.focus.slice(0, -'-summary'.length);
				const disclosureHost = [
					...(region.querySelectorAll?.(configDisclosureSelector) ||
						[]),
				].find((item) => configDisclosureId(item) === disclosureId);
				control = disclosureHost
					? configDisclosureTrigger(disclosureHost)
					: null;
			}
			(control || document.getElementById(record.focus))?.focus({
				preventScroll: true,
			});
		}
		if (!saved) {
			reveal(region);
		}
		if (!saved && restoreFocus) {
			(
				region.querySelector(
					'input[type="number"][aria-invalid="true"]:not(:disabled)'
				) ||
				region.querySelector(
					'[data-ran-booster-admin-mutation-error]:not([hidden])'
				)
			)?.focus();
		} else if (
			saved &&
			next.toggle &&
			next.toggle.checked !== record.desired
		) {
			queue(next);
		}
	});
	document.addEventListener('htmx:afterRequest', (event) => {
		const record = requests.get(event.detail?.xhr);
		if (record && !record.applied && record.state.form.isConnected) {
			const status = Number(event.detail?.xhr?.status || 0);
			if ([400, 403, 409, 422, 429].includes(status)) {
				record.state.flight = null;
				record.state.failed = true;
				showError(
					record.state,
					__(
						'The request was rejected. Review the page and try again.',
						'ran-booster'
					)
				);
				update(record.state);
			} else {
				uncertain(record.state);
			}
		}
		if (!record || record !== activeRequest) {
			return;
		}
		activeRequest = null;
		if (!record.saved) {
			for (const state of waiting.values()) {
				unlock(state);
				uncertain(state);
			}
			waiting.clear();
			return;
		}
		const next = waiting.values().next().value;
		if (next) {
			waiting.delete(next.scope);
			unlock(next);
			queueMicrotask(() => submit(next));
		}
	});
	// `invalid` does not bubble; capturing it opens a collapsed Card before the
	// browser tries to focus the invalid control inside it.
	document.addEventListener('invalid', (event) => reveal(event.target), true);
	const revealHash = () => {
		try {
			const target = document.getElementById(
				decodeURIComponent(window.location.hash.slice(1))
			);
			if (target && reveal(target, true)) {
				target.scrollIntoView();
			}
		} catch {
			// No usable fragment.
		}
	};
	window.addEventListener('hashchange', revealHash);
	revealHash();
	focusInvalidSettingsInput();
	window.addEventListener('beforeunload', (event) => {
		const submitting = nativeSubmitting;
		nativeSubmitting = null;
		if (
			[...states.values()].some(
				(state) => state !== submitting && pending(state)
			)
		) {
			event.preventDefault();
			event.returnValue = '';
		}
	});
	const restored = () => {
		// Only a save that was sent or queued, or whose outcome was already
		// unknown, is uncertain after history restoration. Capture that before
		// bind() replaces the state of a restored form.
		const interrupted = new Set();
		for (const [scope, state] of states) {
			if (state.flight || state.queued || state.unknown) {
				interrupted.add(scope);
			}
		}
		for (const state of waiting.values()) {
			unlock(state);
		}
		waiting.clear();
		activeRequest = null;
		bind();
		for (const state of states.values()) {
			if (interrupted.has(state.scope)) {
				// Cached history is not authoritative. A retry retains its original fence.
				uncertain(state);
			} else {
				// An idle form returns to its persisted baseline without a warning.
				state.flight = null;
				update(state);
			}
		}
	};
	document.addEventListener('htmx:historyRestore', restored);
	window.addEventListener('pageshow', (event) => {
		if (event.persisted) {
			restored();
		}
	});
})();
