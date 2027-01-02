/**
 * Declarative HTMX 2.0 mutation shell, busy-state, reinstall confirmation, reason tooltip, and dialog mounter.
 * Owns `[data-ran-booster-enhanced-mutation]`, `[data-ran-booster-submit-busy]`, `[data-ran-booster-dialog-host]`,
 * `[data-reinstall-confirm-message]` / `.button-update-package`, and `[data-ran-booster-reason-tooltip]`.
 */
(function () {
	'use strict';

	const FORM_SEL = '[data-ran-booster-enhanced-mutation]';
	const EDIT_ID = 'ran-booster-package-edit-region';
	const ERR_ID = 'ran-booster-package-mutation-error';
	const LOCK_ID = 'ran-booster-updater-lock-owner';
	const DIALOG_ATTR = 'data-ran-booster-dialog-host';
	const DISC_SEL =
		'[data-ran-booster-package-disclosure], [data-ran-booster-logging-disclosure]';
	const CONFIRMED = new Set([400, 403, 409, 422, 429]);
	const BUSY_CLS = [
		'ran-booster-enhanced-mutation__submitter--busy',
		'ran-booster-update-is-active',
	];

	const listen = (name, fn, cap) => document.addEventListener(name, fn, cap);
	const query = (root, sel) => root?.querySelector?.(sel) || null;
	const queryAll = (root, sel) => [...(root?.querySelectorAll?.(sel) || [])];
	const byId = (id) => document.getElementById(id);
	const attr = (el, name) => el?.getAttribute?.(name) || '';
	const has = (el, name) => Boolean(el?.hasAttribute?.(name));
	const hasId = (html, id) =>
		Boolean(
			id && (html.includes(`id="${id}"`) || html.includes(`id='${id}'`))
		);
	const formFrom = (el) =>
		el?.matches?.(FORM_SEL) ? el : el?.closest?.(FORM_SEL) || null;
	const reqForm = (ev) =>
		formFrom(ev.detail?.requestConfig?.elt) ||
		formFrom(ev.detail?.elt || ev.target);
	const noticeText = (el) =>
		(
			query(el, '[data-ran-booster-ui-notice-primary]')?.textContent ||
			query(el, 'p')?.textContent ||
			el?.textContent ||
			''
		).trim();

	const submitters = new WeakMap();
	const busyStates = new WeakMap();
	const dialogHandles = new WeakMap();
	const redirecting = new WeakSet();
	let pending = null;

	window.wp.domReady(initEnhancedMutationFeedback);
	initSubmitBusy();
	if (!window.ranBoosterActionConfirmInitialized) {
		window.ranBoosterActionConfirmInitialized = true;
		listen('click', handlePackageReinstallClick, true);
	}
	initReasonTooltip();

	// Swap a submitter's content for its busy label and announce its busy message.
	function showBusyLabel(form, submitter) {
		const busyLabel = submitter?.getAttribute?.(
			'data-ran-booster-busy-label'
		);
		if (
			!busyLabel ||
			form?.getAttribute?.('data-ran-booster-progress-held') === '1' ||
			submitter.hasAttribute?.('data-ran-booster-progress-held')
		) {
			return null;
		}
		const saved = {
			nodes: Array.from(submitter.childNodes),
			minInlineSize: submitter.style.minInlineSize,
		};
		// Credential Validate buttons reserve busy-label width in CSS via ::after (#2898).
		if (!form?.hasAttribute?.('data-ran-booster-credential-validation')) {
			const width = submitter.getBoundingClientRect().width;
			if (width > 0) {
				submitter.style.minInlineSize = `${width}px`;
			}
		}
		const label = document.createElement('span');
		label.setAttribute('data-ran-booster-submit-busy-label', '');
		label.textContent = busyLabel;
		submitter.replaceChildren(label);
		const status = busyStatus(form, submitter);
		if (status) {
			status.textContent =
				submitter.getAttribute('data-ran-booster-busy-message') ||
				busyLabel;
		}
		return saved;
	}

	function busyStatus(form, submitter) {
		const sel = '[data-ran-booster-submit-busy-status]';
		return (
			form.querySelector?.(sel) ||
			submitter.form?.querySelector?.(sel) ||
			form.form?.querySelector?.(sel) ||
			null
		);
	}

	function restoreBusyLabel(form, submitter, saved) {
		if (!saved) {
			return;
		}
		submitter.replaceChildren(...saved.nodes);
		submitter.style.minInlineSize = saved.minInlineSize;
		const status = busyStatus(form, submitter);
		if (status) {
			status.textContent = '';
		}
	}

	function confirmPackageReinstall(button, onConfirm) {
		const msg = button.getAttribute('data-reinstall-confirm-message') || '';
		if (!msg) {
			return 'proceed';
		}
		const init = button.getAttribute('data-reinstall-confirm-title') || '';
		let title = init;
		let changed = false;
		if (button.hasAttribute?.('data-ran-booster-settings-reinstall')) {
			const input = button.ownerDocument?.querySelector?.(
				'#ran-booster-repository-branch'
			);
			if (input && typeof input.value === 'string') {
				const live = input.value.trim();
				title = live
					? wp.i18n.sprintf(
							/* translators: %s: repository branch name. */
							wp.i18n.__('Reinstall from %s?', 'ran-booster'),
							live
						)
					: wp.i18n.__(
							'Reinstall from the default branch?',
							'ran-booster'
						);
				const prev =
					typeof input.defaultValue === 'string'
						? input.defaultValue.trim()
						: (input.getAttribute?.('value') || '').trim();
				changed =
					typeof input.defaultValue === 'string' ||
					typeof input.getAttribute === 'function'
						? live !== prev
						: title !== init;
			}
		}
		const context = changed
			? ''
			: button.getAttribute('data-reinstall-confirm-context') || '';
		const confirmButtonText =
			button.getAttribute('data-reinstall-confirm-action') || '';
		if (
			title &&
			window.ranBoosterOpenDialog?.confirm?.(
				button,
				title,
				msg,
				() => onConfirm?.(),
				() => {},
				{ context, confirmButtonText }
			)
		) {
			return 'dialog';
		}
		// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
		return window.confirm(
			[title, context, msg].filter(Boolean).join('\n\n')
		)
			? 'proceed'
			: 'cancel';
	}

	function handlePackageReinstallClick(event) {
		const btn = event.target?.closest?.(
			'.button-update-package, button[data-reinstall-confirm-message]'
		);
		if (!btn) {
			return;
		}
		const bypassed = (handlePackageReinstallClick.bypassed ||=
			new WeakSet());
		const blocked =
			btn.getAttribute('aria-disabled') === 'true' ||
			btn.getAttribute('aria-busy') === 'true';
		const stop = () => {
			event.preventDefault();
			event.stopPropagation?.();
		};
		if (bypassed.delete(btn) || blocked) {
			if (blocked) {
				stop();
			}
			if (event.detail > 0) {
				btn.blur?.();
			}
			return;
		}
		const decision = confirmPackageReinstall(btn, () => {
			if (
				btn.isConnected !== false &&
				!btn.disabled &&
				btn.getAttribute('aria-disabled') !== 'true'
			) {
				bypassed.add(btn);
				btn.click();
			}
		});
		if (decision !== 'proceed') {
			stop();
		}
		if (decision !== 'dialog' && event.detail > 0) {
			btn.blur?.();
		}
	}

	/** Reason tooltip for aria-disabled controls: hover/focus open, leave/blur/Escape/scroll close. */
	function initReasonTooltip() {
		if (window.ranBoosterReasonTooltipInitialized) {
			return;
		}
		window.ranBoosterReasonTooltipInitialized = true;
		let visibleBubble = null;
		const findWrapper = (node) =>
			node?.closest?.('[data-ran-booster-reason-tooltip]') || null;
		const hide = () => {
			if (visibleBubble) {
				visibleBubble.hidden = true;
				visibleBubble = null;
			}
		};
		const show = (wrapper) => {
			const bubble = wrapper.querySelector('[role="tooltip"]');
			if (!bubble) {
				return;
			}
			if (visibleBubble && visibleBubble !== bubble) {
				hide();
			}
			bubble.hidden = false;
			visibleBubble = bubble;
			const rect = (
				wrapper.querySelector('[aria-describedby]') || wrapper
			).getBoundingClientRect();
			const left = Math.min(
				rect.left,
				document.documentElement.clientWidth - bubble.offsetWidth - 8
			);
			const top = rect.bottom + 6;
			bubble.style.left = `${Math.max(8, left)}px`;
			bubble.style.top = `${top + bubble.offsetHeight > window.innerHeight - 8 ? Math.max(8, rect.top - bubble.offsetHeight - 6) : top}px`;
		};
		const onLeave = (event) => {
			const wrapper = findWrapper(event.target);
			if (wrapper && !wrapper.contains(event.relatedTarget)) {
				hide();
			}
		};
		['mouseover', 'focusin'].forEach((name) =>
			listen(name, (event) => {
				const wrapper = findWrapper(event.target);
				if (wrapper) {
					show(wrapper);
				}
			})
		);
		listen('mouseout', onLeave);
		listen('focusout', onLeave);
		listen('keydown', (event) => event.key === 'Escape' && hide());
		listen('scroll', hide, true);
		listen(
			'click',
			(event) => {
				const wrapper = findWrapper(event.target);
				const control = event.target?.closest?.(
					'[aria-disabled="true"]'
				);
				if (wrapper && control && wrapper.contains(control)) {
					event.preventDefault();
					event.stopPropagation();
					show(wrapper);
				}
			},
			true
		);
		document.dispatchEvent(
			new CustomEvent('ran-booster:reason-tooltip-ready')
		);
	}

	function dispatchEnhancedMutationIdle(form) {
		if (
			typeof document.dispatchEvent === 'function' &&
			typeof window.CustomEvent === 'function'
		) {
			document.dispatchEvent(
				new window.CustomEvent('ran-booster:enhanced-mutation-idle', {
					detail: { target: form },
				})
			);
		}
	}

	function restoreControlDisabledStates(controls, clearBusyAttr = false) {
		controls.forEach(({ control, disabled, ariaDisabled }) => {
			control.disabled = disabled;
			if (clearBusyAttr && !disabled) {
				control.removeAttribute?.('data-ran-booster-busy-disabled');
			}
			if (ariaDisabled === null) {
				control.removeAttribute?.('aria-disabled');
			} else {
				control.setAttribute?.('aria-disabled', ariaDisabled);
			}
		});
	}

	/** Plain POST + redirect busy lock with Navigation API abort and bfcache recovery. */
	function initSubmitBusy() {
		if (window.ranBoosterSubmitBusyInitialized) {
			return;
		}
		window.ranBoosterSubmitBusyInitialized = true;
		const states = new WeakMap();
		const busyForms = new Set();
		const armedMap = new WeakMap();
		const reset = (form) => {
			const state = states.get(form);
			if (!state) {
				return;
			}
			states.delete(form);
			busyForms.delete(form);
			restoreControlDisabledStates(state.others);
			restoreBusyLabel(form, state.submitter, state.saved);
			state.submitter.removeAttribute('aria-busy');
			state.submitter.classList.remove(
				'ran-booster-enhanced-mutation__submitter--busy',
				'ran-booster-update-is-active'
			);
			form.removeAttribute('aria-busy');
			form.classList.remove('ran-booster-enhanced-mutation-is-busy');
			dispatchEnhancedMutationIdle(form);
		};
		const apply = (form, submitter) => {
			if (
				!form ||
				states.has(form) ||
				form.getAttribute?.('data-ran-booster-progress-held') === '1' ||
				!submitter?.getAttribute?.('data-ran-booster-busy-label')
			) {
				return false;
			}
			const others = [
				...new Set([
					...(form.querySelectorAll?.('button[type="submit"]') || []),
					...Array.from(form.elements || []).filter((control) =>
						control.matches?.('button[type="submit"]')
					),
				]),
			]
				.filter((control) => control !== submitter)
				.map((control) => ({
					control,
					disabled: control.disabled,
					ariaDisabled: control.getAttribute('aria-disabled'),
				}));
			states.set(form, {
				submitter,
				others,
				saved: showBusyLabel(form, submitter),
			});
			busyForms.add(form);
			form.setAttribute('aria-busy', 'true');
			form.classList.add('ran-booster-enhanced-mutation-is-busy');
			others.forEach(({ control }) => {
				control.disabled = true;
				control.setAttribute('aria-disabled', 'true');
			});
			submitter.setAttribute('aria-busy', 'true');
			submitter.classList.add(
				'ran-booster-enhanced-mutation__submitter--busy',
				'ran-booster-update-is-active'
			);
			return true;
		};
		document.addEventListener('submit', (event) => {
			const form = event.target;
			const armed = form ? armedMap.get(form) : null;
			if (
				event.defaultPrevented ||
				(!form?.matches?.('form[data-ran-booster-submit-busy]') &&
					!armed)
			) {
				return;
			}
			if (states.has(form)) {
				event.preventDefault();
				return;
			}
			const submitter = armed || event.submitter;
			if (
				(armed ||
					form.contains(submitter) ||
					submitter?.form === form) &&
				apply(form, submitter)
			) {
				queueMicrotask(() => event.defaultPrevented && reset(form));
			}
		});
		document.addEventListener('ran-booster:native-submit-busy', (event) => {
			const { form, submitter = null, mode } = event.detail || {};
			if (!form) {
				return;
			}
			if (mode === 'apply') {
				apply(form, submitter);
			} else if (submitter) {
				armedMap.set(form, submitter);
			} else {
				armedMap.delete(form);
			}
		});
		const resetAll = () => busyForms.forEach(reset);
		window.navigation?.addEventListener?.('navigateerror', resetAll);
		window.addEventListener(
			'pageshow',
			(event) => event.persisted && resetAll()
		);
	}

	const fallbackCopy = (unconfirmed, status) => {
		if (!unconfirmed && status === 409) {
			return wp.i18n.__(
				'Package settings changed before this request. Reload the page and try again.',
				'ran-booster'
			);
		}
		return unconfirmed
			? wp.i18n.__(
					"Booster didn't get a reply, so this may have finished. Reload the page to check.",
					'ran-booster'
				)
			: wp.i18n.__(
					'We could not complete that request. Please try again.',
					'ran-booster'
				);
	};

	const errorRegion = (el) => {
		const sel =
			el?.dataset?.ranBoosterErrorTarget ||
			attr(el, 'data-ran-booster-error-target');
		if (/^#[A-Za-z][A-Za-z0-9_-]*$/.test(sel)) {
			return byId(sel.slice(1));
		}
		return has(el, 'data-ran-booster-package-mutation')
			? query(
					document,
					'.ran-booster-admin :is(.notice-error, .error):not([data-ran-booster-provider-storage-notice]):not([data-ran-booster-assistance-site-notice])'
				) || byId(ERR_ID)
			: null;
	};

	const dialogErrorRegion = (form, host, trigger, intent) => {
		const found =
			errorRegion(form) ||
			errorRegion(trigger) ||
			errorRegion(host) ||
			byId(ERR_ID);
		if (found) {
			return found;
		}
		const anchor =
			host?.parentElement || trigger?.parentElement || document.body;
		const reused = query(anchor, '[data-ran-booster-dialog-error]');
		if (reused || !anchor) {
			return reused;
		}
		const created = window.ranBoosterNotice?.create?.(intent);
		const node = created?.host || document.createElement('div');
		if (created?.content) {
			const primary = document.createElement('p');
			primary.setAttribute('data-ran-booster-ui-notice-primary', '');
			created.content.append(primary);
		}
		node.setAttribute('data-ran-booster-dialog-error', '');
		node.setAttribute('data-ran-booster-admin-mutation-error', '');
		node.setAttribute('tabindex', '-1');
		anchor.appendChild?.(node);
		return node;
	};

	const canSwap = (form, target, retarget, html, isDialog, status) => {
		if (!html.trim()) {
			return false;
		}
		if (form?.dataset?.ranBoosterSettingsScope && !retarget) {
			return hasId(html, target?.id);
		}
		if (isDialog) {
			return (
				status < 500 ||
				/data-ran-booster-(?:dialog-body|admin-mutation-error)/.test(
					html
				)
			);
		}
		if (retarget) {
			return true;
		}
		return target?.id === EDIT_ID
			? hasId(html, EDIT_ID)
			: /data-ran-booster-(?:admin-mutation-error|credential-result|package-form-validation-failed|dialog-body)/.test(
					html
				) || hasId(html, target?.id);
	};

	const focusEl = (el) => {
		if (pending) {
			pending.scrollY = null;
		}
		el.focus?.({ preventScroll: true });
		el.scrollIntoView?.({ block: 'nearest' });
	};

	const clearPending = () => {
		pending = null;
		if (window.ranBoosterUI) {
			window.ranBoosterUI.rememberedDisclosureStates = undefined;
		}
	};

	const matchedPending = (xhr) =>
		pending && xhr && pending.xhr === xhr ? pending : null;

	const syncCredRow = (region) => {
		const row = region?.closest?.(
			'.ran-booster-provider-management-table__result'
		);
		if (!row) {
			return;
		}
		const notice = query(region, '[data-ran-booster-ui-notice]');
		const shown = !region.hidden && Boolean(notice && !notice.hidden);
		row.hidden = !shown;
		if (shown && has(notice, 'data-feedback-key')) {
			window.ranBoosterFeedback?.consume?.();
		}
	};

	function captureState(form, xhr) {
		const doc = form.ownerDocument || document;
		const active = doc?.activeElement;
		const disclosures = {
			...Object.fromEntries(
				queryAll(document, DISC_SEL)
					.filter((el) => el.id)
					.map((el) => [el.id, el.open])
			),
			...(window.ranBoosterUI?.disclosureOpenStates?.() ?? {}),
		};
		pending = {
			form,
			xhr,
			scrollY: window.scrollY,
			focusId:
				active &&
				active !== doc.body &&
				(has(form, 'data-ran-booster-package-settings-save') ||
					active === form ||
					form.contains?.(active))
					? active.id || null
					: null,
			disclosures,
			followUp: false,
		};
		if (window.ranBoosterUI) {
			window.ranBoosterUI.rememberedDisclosureStates = disclosures;
		}
	}

	function restoreState(complete) {
		const state = pending;
		if (!state) {
			return;
		}
		queryAll(document, DISC_SEL).forEach((details) => {
			if (has(details, 'data-ran-booster-force-open')) {
				details.open = true;
			} else if (typeof state.disclosures?.[details.id] === 'boolean') {
				details.open = state.disclosures[details.id];
			}
		});
		if (
			typeof state.scrollY === 'number' &&
			window.scrollY !== state.scrollY
		) {
			window.scrollTo(0, state.scrollY);
		}
		if (!complete) {
			return;
		}
		clearPending();
		const doc = state.form?.ownerDocument || document;
		const target =
			state.focusId &&
			(!doc?.activeElement || doc.activeElement === doc.body)
				? doc.getElementById?.(state.focusId) || byId(state.focusId)
				: null;
		if (
			target &&
			!target.disabled &&
			attr(target, 'aria-disabled') !== 'true'
		) {
			target.focus?.({ preventScroll: true });
		}
	}

	function setBusy(form, xhr) {
		const sub =
			attr(form, 'aria-busy') === 'true'
				? null
				: submitters.get(form) ||
					(form.matches?.('a, button')
						? form
						: query(form, '[type="submit"]:not([disabled])'));
		if (!sub) {
			return;
		}
		const formHeld = attr(form, 'data-ran-booster-progress-held') === '1';
		const held = formHeld || has(sub, 'data-ran-booster-progress-held');
		const formEls =
			form.elements ||
			(has(form, 'data-ran-booster-package-settings-save')
				? form.form?.elements || []
				: []);
		const controls =
			formHeld ||
			has(form, 'hx-disabled-elt') ||
			has(form, 'data-hx-disabled-elt')
				? []
				: [...new Set([...Array.from(formEls), form, sub])]
						.filter((ctrl) => !(held && ctrl === sub))
						.map((control) => ({
							control,
							disabled: control.disabled === true,
							ariaDisabled:
								control.getAttribute?.('aria-disabled'),
						}));
		busyStates.set(form, {
			xhr,
			controls,
			sub,
			held,
			subAriaBusy: sub.getAttribute('aria-busy'),
			savedLabel: formHeld ? null : showBusyLabel(form, sub),
		});
		form.setAttribute('aria-busy', 'true');
		if (formHeld) {
			return;
		}
		form.classList.add('ran-booster-enhanced-mutation-is-busy');
		controls.forEach(({ control, disabled }) => {
			control.disabled = true;
			control.setAttribute?.('aria-disabled', 'true');
			if (!disabled) {
				control.setAttribute?.('data-ran-booster-busy-disabled', '1');
			}
		});
		if (!held) {
			sub.setAttribute('aria-busy', 'true');
			sub.classList.add(...BUSY_CLS);
		}
	}

	function resetBusy(form, xhr) {
		const state = busyStates.get(form);
		if (state?.xhr && state.xhr !== xhr) {
			return;
		}
		if (state) {
			restoreControlDisabledStates(state.controls, true);
			if (!state.held) {
				if (state.subAriaBusy === null) {
					state.sub.removeAttribute('aria-busy');
				} else {
					state.sub.setAttribute('aria-busy', state.subAriaBusy);
				}
				state.sub.classList.remove(...BUSY_CLS);
				restoreBusyLabel(form, state.sub, state.savedLabel);
			}
			busyStates.delete(form);
		}
		if (attr(form, 'data-ran-booster-progress-held') !== '1') {
			form.removeAttribute('aria-busy');
			form.classList.remove('ran-booster-enhanced-mutation-is-busy');
			dispatchEnhancedMutationIdle(form);
		}
	}

	function focusError(
		form,
		fallback,
		region = errorRegion(form),
		intent = 'error'
	) {
		if (!region) {
			return;
		}
		const isCred = has(form, 'data-ran-booster-credential-validation');
		const cred = isCred
			? query(region, '[data-ran-booster-credential-result]')
			: null;
		const msg = (
			fallback || (cred ? cred.textContent : noticeText(region))
		).trim();
		if (!msg) {
			region.hidden = true;
			if (isCred) {
				syncCredRow(region);
			}
			return;
		}
		if (fallback && cred) {
			cred.textContent = msg;
			cred.className = 'ran-booster-credential-health__error';
			cred.hidden = false;
		} else if (fallback) {
			if (has(region, 'data-ran-booster-ui-notice')) {
				window.ranBoosterNotice.setIntent(region, intent);
			}
			const primary = query(
				region,
				'[data-ran-booster-ui-notice-primary]'
			);
			if (primary) {
				primary.textContent = msg;
				const actions = query(
					region,
					'[data-ran-booster-ui-notice-actions]'
				);
				if (actions) {
					actions.replaceChildren?.();
					actions.hidden = true;
				}
			} else if (!has(region, 'data-ran-booster-ui-notice')) {
				region.textContent = msg;
			}
		}
		region.hidden = false;
		if (isCred) {
			const notice = cred?.closest?.('[data-ran-booster-ui-notice]');
			if (notice) {
				window.ranBoosterNotice.setIntent(
					notice,
					fallback ? intent : 'error'
				);
				notice.hidden = false;
			}
			syncCredRow(region);
			region.removeAttribute?.('role');
			focusEl(region);
			window.ranBoosterAnnounce(
				msg,
				fallback && intent === 'warning' ? 'polite' : 'assertive',
				notice
			);
			return;
		}
		const field = !fallback && attr(region, 'data-ran-booster-error-field');
		const ind =
			field &&
			queryAll(form, '[data-ran-booster-field-error]').find(
				(el) => attr(el, 'data-ran-booster-field-error') === field
			);
		const ctrl =
			ind?.id &&
			queryAll(form, '[data-error-target]').find(
				(el) => !el.disabled && attr(el, 'data-error-target') === ind.id
			);
		if (ctrl) {
			window.ranBoosterNotice?.clearFieldErrors?.(form);
			window.ranBoosterNotice?.setFieldError?.(ctrl, msg, {
				indicator: ind,
			});
			region.hidden = true;
			region.removeAttribute?.('role');
			if (attr(form, 'aria-describedby') === region.id) {
				form.removeAttribute?.('aria-describedby');
			}
			window.ranBoosterAnnounce?.(msg, 'assertive');
			focusEl(ctrl);
			return;
		}
		if (!has(region, 'tabindex')) {
			region.setAttribute('tabindex', '-1');
		}
		const regionIntent = attr(region, 'data-ran-booster-ui-notice-intent');
		window.ranBoosterAnnounce(
			msg,
			regionIntent === 'warning' || regionIntent === 'info'
				? 'polite'
				: 'assertive',
			region
		);
		focusEl(region);
		if (has(region, 'data-feedback-key')) {
			window.ranBoosterFeedback?.consume?.();
		}
	}

	function focusRenderedFailure(form, scope, allowNonError) {
		const isVisibleNotice = (el) =>
			(has(el, 'data-ran-booster-repository-branch-check') ||
				has(el, 'data-ran-booster-admin-mutation-error') ||
				el.closest?.('.ran-booster-admin')) &&
			!has(el, 'data-ran-booster-provider-storage-notice') &&
			!has(el, 'data-ran-booster-assistance-site-notice') &&
			el.hidden !== true &&
			noticeText(el) !== '';
		const pick = (sel, extra = () => true) =>
			[
				...(scope?.matches?.(sel) ? [scope] : []),
				...queryAll(scope, sel),
			].find((el) => isVisibleNotice(el) && extra(el));
		const primarySel = allowNonError
			? '.notice-error, .error, .notice-warning[data-feedback-key]'
			: '.notice-error, .error';
		const notice =
			pick(primarySel) ||
			(allowNonError
				? pick(
						'.notice-info',
						(el) =>
							attr(el, 'data-feedback-key') !==
								'package_saved_before_reinstall' &&
							(has(el, 'data-feedback-key') ||
								el.parentElement === scope ||
								el.parentElement?.id === EDIT_ID ||
								el.parentElement?.classList?.contains?.(
									'ran-booster-admin'
								))
					)
				: null);
		if (notice) {
			focusError(form, undefined, notice);
		}
		return Boolean(notice);
	}

	function mountDialogHost(host, form, trigger, status) {
		const frag =
			query(host, '[data-ran-booster-dialog-title]') ||
			host.firstElementChild;
		const body = query(frag, '[data-ran-booster-dialog-body]');
		const failClosed = () => {
			host.replaceChildren?.();
			const unconfirmed =
				status >= 500 || (status >= 400 && !CONFIRMED.has(status));
			const intent = unconfirmed ? 'warning' : 'error';
			focusError(
				form,
				fallbackCopy(unconfirmed, status),
				dialogErrorRegion(form, host, trigger, intent),
				intent
			);
		};
		if (!body || typeof window.ranBoosterOpenDialog !== 'function') {
			failClosed();
			return;
		}
		const footer = query(frag, '[data-ran-booster-dialog-footer]');
		const innerForms = queryAll(body, FORM_SEL);
		const handle = window.ranBoosterOpenDialog(trigger, body, {
			title: attr(frag, 'data-ran-booster-dialog-title'),
			description: attr(frag, 'data-ran-booster-dialog-description'),
			headerTone: attr(frag, 'data-ran-booster-dialog-tone'),
			footer: footer || undefined,
			size: attr(frag, 'data-ran-booster-dialog-size') || 'medium',
			className: attr(frag, 'data-ran-booster-dialog-class') || undefined,
			closeLabel:
				attr(frag, 'data-ran-booster-dialog-close-label') ||
				wp.i18n.__('Close', 'ran-booster'),
			disablePointerDismissal: true,
			canClose: () => !query(body, '[aria-busy="true"]'),
			onClose: () => {
				innerForms.forEach((f) => dialogHandles.delete(f));
				host.replaceChildren?.();
			},
		});
		if (!handle) {
			failClosed();
			return;
		}
		innerForms.forEach((f) => dialogHandles.set(f, { handle, body }));
		const staleErr =
			errorRegion(form) ||
			errorRegion(trigger) ||
			errorRegion(host) ||
			byId(ERR_ID) ||
			query(
				host?.parentElement || document.body,
				'[data-ran-booster-dialog-error]'
			);
		if (
			staleErr &&
			has(staleErr, 'data-ran-booster-admin-mutation-error')
		) {
			staleErr.hidden = true;
		}
		// Reprocess moved portal nodes so HTMX binds controls inserted before settlement.
		window.htmx?.process?.(body);
		if (footer) {
			window.htmx?.process?.(footer);
		}
		queryAll(
			footer || body,
			'[data-ran-booster-dialog-cancel], [data-ran-booster-switch-dialog-cancel], [data-ran-booster-branch-switch-dialog-cancel]'
		).forEach((btn) =>
			btn.addEventListener(
				'click',
				() =>
					!btn.disabled &&
					!query(body, '[aria-busy="true"]') &&
					handle.close()
			)
		);
	}

	function focusValidationFailure(updated) {
		const err = byId(ERR_ID);
		if (err) {
			err.hidden = true;
		}
		byId(LOCK_ID)?.remove();
		const invalid = query(updated, '[aria-invalid="true"]');
		if (!invalid) {
			return;
		}
		const trig = query(
			invalid.closest?.('[data-ran-booster-ui-disclosure]'),
			'[role="button"]'
		);
		if (attr(trig, 'aria-expanded') === 'false') {
			trig.click?.();
		}
		const det = invalid.closest?.('details');
		if (det) {
			det.open = true;
		}
		const active = (updated.ownerDocument || document)?.activeElement;
		if (
			(!active ||
				active === document.body ||
				updated.contains?.(active) ||
				active.isConnected === false) &&
			!invalid.disabled &&
			attr(invalid, 'aria-disabled') !== 'true'
		) {
			focusEl(invalid);
		}
		const text = (
			query(
				updated,
				'[data-ran-booster-package-error-summary] [data-ran-booster-ui-notice-primary]'
			)?.textContent ||
			query(updated, '[data-ran-booster-field-error]:not([hidden])')
				?.textContent ||
			''
		).trim();
		if (text) {
			window.ranBoosterAnnounce?.(text, 'assertive');
		}
	}

	/** Declarative HTMX 2.0 mutation coordinator for Core and Admin Interaction API 3 forms. */
	function initEnhancedMutationFeedback() {
		if (window.ranBoosterEnhancedMutationFeedbackInitialized) {
			return;
		}
		window.ranBoosterEnhancedMutationFeedbackInitialized = true;

		listen(
			'submit',
			(ev) => {
				if (
					ev.target.id === 'ran-booster-package-edit-form' &&
					attr(
						byId('ran-booster-package-settings-save'),
						'aria-busy'
					) === 'true'
				) {
					ev.preventDefault();
					return;
				}
				const form = formFrom(ev.target);
				if (form && ev.submitter) {
					submitters.set(form, ev.submitter);
				}
			},
			true
		);
		listen(
			'click',
			(ev) =>
				window.htmx &&
				formFrom(ev.target)?.matches?.(
					'[type="submit"][form][hx-post]'
				) &&
				ev.preventDefault()
		);
		listen('ran-booster:package-save-submitter', (ev) => {
			const target = formFrom(ev.detail?.target);
			if (target?.matches?.('[data-ran-booster-package-settings-save]')) {
				if (ev.detail?.submitter) {
					submitters.set(target, ev.detail.submitter);
				} else {
					submitters.delete(target);
				}
			}
		});
		listen('htmx:beforeRequest', (ev) => {
			const form = !ev.defaultPrevented ? reqForm(ev) : null;
			const scope = form?.dataset?.ranBoosterSettingsScope;
			if (!form || (scope && scope !== 'numeric')) {
				return;
			}
			if (attr(form, 'aria-busy') === 'true') {
				ev.preventDefault();
				return;
			}
			const xhr = ev.detail?.xhr;
			if (!scope) {
				captureState(form, xhr);
			}
			setBusy(form, xhr);
			queueMicrotask(() => {
				if (ev.defaultPrevented) {
					resetBusy(form, xhr);
					if (matchedPending(xhr)) {
						clearPending();
					}
				}
			});
		});
		listen(
			'htmx:beforeCleanupElement',
			(ev) =>
				ev.target?.matches?.(
					'[data-ran-booster-credential-validation]'
				) && window.htmx?.trigger?.(ev.target, 'htmx:abort')
		);
		listen(
			'htmx:beforeTransition',
			(ev) => reqForm(ev) && ev.preventDefault()
		);
		listen('htmx:beforeOnLoad', (ev) => {
			const xhr = ev.detail?.xhr;
			if (
				ev.defaultPrevented ||
				!xhr ||
				xhr.status < 200 ||
				xhr.status >= 300
			) {
				return;
			}
			const form = reqForm(ev);
			if (xhr.getResponseHeader?.('HX-Redirect')) {
				redirecting.add(xhr);
				if (
					has(form, 'data-ran-booster-package-settings-save') &&
					typeof window.CustomEvent === 'function'
				) {
					document.dispatchEvent(
						new window.CustomEvent(
							'ran-booster:package-settings-saved',
							{
								detail: { target: form, xhr },
							}
						)
					);
				}
				return;
			}
			const loc = xhr.getResponseHeader?.('HX-Location');
			if (
				loc &&
				matchedPending(xhr) &&
				!/\b(?:show|scroll):window:top\b/i.test(loc)
			) {
				pending.followUp = true;
			}
		});
		listen('htmx:beforeSend', (ev) => {
			const xhr = ev.detail?.xhr;
			if (xhr && !reqForm(ev) && pending?.followUp) {
				pending.xhr = xhr;
				pending.followUp = false;
			}
		});
		listen('htmx:beforeSwap', (ev) => {
			const xhr = ev.detail?.xhr;
			const target = ev.detail?.target || ev.target;
			const form = reqForm(ev);
			const isDialog = has(target, DIALOG_ATTR);
			if (!form && !isDialog) {
				return;
			}
			const status = Number(xhr?.status || 0);
			const retarget = xhr?.getResponseHeader?.('HX-Retarget') || '';
			const html =
				typeof xhr?.responseText === 'string' ? xhr.responseText : '';
			if (status >= 400) {
				const allow =
					(CONFIRMED.has(status) || status === 500) &&
					canSwap(form, target, retarget, html, isDialog, status);
				ev.detail.shouldSwap = allow;
				ev.detail.isError = !allow;
				if (!allow && isDialog) {
					target.replaceChildren?.();
				}
			} else if (
				target?.id === EDIT_ID &&
				!retarget &&
				!isDialog &&
				!hasId(html, EDIT_ID)
			) {
				ev.detail.shouldSwap = false;
				ev.detail.isError = true;
			}
			if (
				ev.detail.shouldSwap !== false &&
				(target?.id === ERR_ID ||
					retarget === `#${ERR_ID}` ||
					has(target, 'data-ran-booster-admin-mutation-error') ||
					/^#ran-booster-(?:branch-switch|connect-branch)-dialog-error$/.test(
						retarget
					))
			) {
				byId(LOCK_ID)?.remove();
			}
		});
		listen('htmx:afterSwap', (ev) => {
			const xhr = ev.detail?.xhr;
			const target = ev.detail?.target || ev.target;
			const matched = matchedPending(xhr);
			const form = reqForm(ev) || matched?.form || null;
			const status = Number(xhr?.status || 0);
			if (has(target, DIALOG_ATTR)) {
				mountDialogHost(
					target,
					form,
					(form && submitters.get(form)) ||
						ev.detail?.requestConfig?.elt ||
						ev.detail?.elt ||
						form,
					status
				);
				return;
			}
			if (!form || form.dataset?.ranBoosterSettingsScope) {
				return;
			}
			if (has(form, 'data-ran-booster-credential-validation')) {
				const result = errorRegion(form);
				if (ev.target && ev.target !== result) {
					return;
				}
				syncCredRow(result);
			}
			if (matched || (pending && !pending.xhr)) {
				restoreState(false);
			}
			const scope =
				(target?.id && byId(target.id)) || ev.detail?.elt || target;
			if (
				status === 400 &&
				query(
					scope,
					'[data-ran-booster-package-form-validation-failed]'
				)
			) {
				focusValidationFailure(scope);
			} else if (
				status === 409 &&
				query(scope, '[data-ran-booster-connect-older]')
			) {
				const err = byId(ERR_ID);
				if (err) {
					err.hidden = true;
				}
				const older = query(scope, '[data-ran-booster-connect-older]');
				focusEl(
					query(older, 'input[name="ran_booster[confirm_older]"]') ||
						older
				);
				const olderText = (
					query(older, '#ran-booster-connect-older-error')
						?.textContent ||
					older.textContent ||
					''
				).trim();
				if (olderText) {
					window.ranBoosterAnnounce?.(olderText, 'assertive');
				}
			} else if (
				status < 400 &&
				query(
					document,
					'#wpbody-content [data-ran-booster-confirmed-package-result]'
				)
			) {
				window.ranBoosterFeedback?.cleanResultUrl?.();
			} else if (status >= 400) {
				if (has(form, 'data-ran-booster-credential-validation')) {
					focusError(form);
					return;
				}
				const exp = errorRegion(form);
				if (
					exp &&
					(scope === exp || scope?.contains?.(exp)) &&
					noticeText(exp)
				) {
					focusError(form, undefined, exp);
				} else if (!focusRenderedFailure(form, scope, true) && exp) {
					const unconfirmed = !CONFIRMED.has(status);
					focusError(
						form,
						fallbackCopy(unconfirmed, status),
						exp,
						unconfirmed ? 'warning' : 'error'
					);
				}
			} else if (
				has(form, 'data-ran-booster-package-mutation') &&
				errorRegion(form)
			) {
				focusRenderedFailure(form, scope, false);
			}
		});
		listen('htmx:afterSettle', (ev) => {
			const xhr = ev.detail?.xhr;
			const matched = matchedPending(xhr);
			const form = reqForm(ev) || matched?.form || null;
			if (
				form &&
				!form.dataset?.ranBoosterSettingsScope &&
				(matched || (pending && !pending.xhr))
			) {
				restoreState(true);
			}
		});
		listen('ran-booster:admin-mutation-success', (ev) => {
			const msg = ev.detail?.message || ev.detail?.value?.message;
			if (typeof msg !== 'string' || !msg.trim()) {
				return;
			}
			const source =
				ev.target?.isConnected && ev.target !== document.body
					? ev.target
					: null;
			const form = formFrom(source);
			const recorded = form ? submitters.get(form) : null;
			const returnControl =
				query(source, '[data-ran-booster-provider-profile-focus]') ||
				(recorded?.isConnected ? recorded : null) ||
				query(source, '[type="submit"]:not([disabled])') ||
				null;
			if (window.ranBoosterFeedback?.show?.(msg, { returnControl })) {
				if (has(form, 'data-ran-booster-credential-validation')) {
					const result = errorRegion(form);
					const notice = query(
						result,
						'[data-ran-booster-ui-notice]'
					);
					if (notice) {
						notice.hidden = true;
					}
					syncCredRow(result);
				}
				return;
			}
			let existing = null;
			if (source) {
				existing =
					queryAll(source, 'p').find(
						(node) =>
							(node.getClientRects?.().length ?? 1) > 0 &&
							node.textContent.trim() === msg
					) || null;
				if (!existing) {
					const feedback = document.createElement('p');
					feedback.textContent = msg;
					const host =
						query(source, '[data-ran-booster-success-feedback]') ||
						(source.tagName === 'TR'
							? source.cells?.[source.cells.length - 1] ||
								source.insertCell?.()
							: source);
					host?.append?.(feedback);
				}
			}
			window.ranBoosterAnnounce?.(msg, 'polite', existing);
		});
		listen('htmx:afterRequest', (ev) => {
			const xhr = ev.detail?.xhr;
			const form = reqForm(ev);
			if (form && !(xhr && redirecting.has(xhr))) {
				resetBusy(form, xhr);
			}
		});
		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:swapError',
			'htmx:targetError',
			'htmx:timeout',
		].forEach((evName) =>
			listen(evName, (ev) => {
				const xhr = ev.detail?.xhr;
				const target = ev.detail?.target || ev.target;
				const form = reqForm(ev);
				const isDialog = has(target, DIALOG_ATTR);
				if (isDialog) {
					target.replaceChildren?.();
				}
				if (
					pending &&
					(!xhr || pending.xhr === xhr || pending.form === form)
				) {
					clearPending();
				}
				if (form) {
					resetBusy(form, xhr);
				}
				if (
					(!form && !isDialog) ||
					(form?.dataset?.ranBoosterSettingsScope &&
						window.ranBoosterSettingsInitialized)
				) {
					return;
				}
				const status = Number(xhr?.status || 0);
				const unconfirmed =
					evName !== 'htmx:responseError' || !CONFIRMED.has(status);
				const intent = unconfirmed ? 'warning' : 'error';
				const trigger =
					(form && submitters.get(form)) ||
					ev.detail?.requestConfig?.elt ||
					ev.detail?.elt ||
					null;
				let region = isDialog
					? dialogErrorRegion(form, target, trigger, intent)
					: errorRegion(form);
				const dialogEntry = form ? dialogHandles.get(form) : null;
				if (
					dialogEntry &&
					(!region || !dialogEntry.body.contains?.(region))
				) {
					dialogHandles.delete(form);
					dialogEntry.handle.teardown?.();
					region = region || byId(ERR_ID);
				}
				if (
					has(form, 'data-ran-booster-package-mutation') ||
					region?.id === ERR_ID ||
					has(region, 'data-ran-booster-admin-mutation-error')
				) {
					byId(LOCK_ID)?.remove();
				}
				if (has(region, 'data-ran-booster-admin-mutation-error')) {
					region.removeAttribute('data-feedback-key');
					region.removeAttribute('data-ran-booster-feedback-taken');
				}
				focusError(
					form,
					fallbackCopy(unconfirmed, status),
					region,
					intent
				);
				window.ranBoosterFeedback?.consume?.();
			})
		);
		listen('htmx:sendAbort', (ev) => {
			const xhr = ev.detail?.xhr;
			if (pending && (!pending.xhr || pending.xhr === xhr)) {
				clearPending();
			}
			const form = reqForm(ev);
			if (form) {
				resetBusy(form, xhr);
			}
		});
	}
})();
