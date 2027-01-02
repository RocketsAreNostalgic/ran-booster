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
	const DLG_ATTR = 'data-ran-booster-dialog-host';
	const DISC_SEL =
		'[data-ran-booster-package-disclosure], [data-ran-booster-logging-disclosure]';
	const CONFIRMED = new Set([400, 403, 409, 422, 429]);

	const on = (ev, fn, cap) => document.addEventListener(ev, fn, cap);
	const q = (r, s) => r?.querySelector?.(s) || null;
	const qa = (r, s) => [...(r?.querySelectorAll?.(s) || [])];
	const byId = (id) => document.getElementById(id);
	const attr = (el, k) => el?.getAttribute?.(k) || '';
	const has = (el, k) => Boolean(el?.hasAttribute?.(k));
	const hasId = (h, id) =>
		Boolean(id && (h.includes(`id="${id}"`) || h.includes(`id='${id}'`)));
	const formFrom = (el) =>
		el?.matches?.(FORM_SEL) ? el : el?.closest?.(FORM_SEL) || null;
	const reqForm = (e) =>
		formFrom(e.detail?.requestConfig?.elt) ||
		formFrom(e.detail?.elt || e.target);
	const focusable = (el) =>
		Boolean(
			el &&
			!el.disabled &&
			attr(el, 'aria-disabled') !== 'true' &&
			typeof el.focus === 'function'
		);
	const noticeText = (el) =>
		(
			q(el, '[data-ran-booster-ui-notice-primary]')?.textContent ||
			q(el, 'p')?.textContent ||
			el?.textContent ||
			''
		).trim();
	const valOf = (form, names) =>
		names
			.map((n) => (form.form || form).elements?.namedItem?.(n)?.value)
			.find(Boolean) || '';

	const submitters = new WeakMap();
	const busyStates = new WeakMap();
	const redirecting = new WeakSet();
	let pending = null;

	window.wp.domReady(initEnhancedMutationFeedback);
	initSubmitBusy();
	if (!window.ranBoosterActionConfirmInitialized) {
		window.ranBoosterActionConfirmInitialized = true;
		on('click', handlePackageReinstallClick, true);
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
			const w = submitter.getBoundingClientRect().width;
			if (w > 0) {
				submitter.style.minInlineSize = `${w}px`;
			}
		}
		const label = document.createElement('span');
		label.setAttribute('data-ran-booster-submit-busy-label', '');
		label.textContent = busyLabel;
		submitter.replaceChildren(label);
		const st = busyStatus(form, submitter);
		if (st) {
			st.textContent =
				submitter.getAttribute('data-ran-booster-busy-message') ||
				busyLabel;
		}
		return saved;
	}

	function busyStatus(form, submitter) {
		const s = '[data-ran-booster-submit-busy-status]';
		return (
			form.querySelector?.(s) ||
			submitter.form?.querySelector?.(s) ||
			form.form?.querySelector?.(s) ||
			null
		);
	}

	function restoreBusyLabel(form, submitter, saved) {
		if (!saved) {
			return;
		}
		submitter.replaceChildren(...saved.nodes);
		submitter.style.minInlineSize = saved.minInlineSize;
		const st = busyStatus(form, submitter);
		if (st) {
			st.textContent = '';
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
			const inp = button.ownerDocument?.querySelector?.(
				'#ran-booster-repository-branch'
			);
			if (inp && typeof inp.value === 'string') {
				const live = inp.value.trim();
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
				const hasDef =
					typeof inp.defaultValue === 'string' ||
					typeof inp.getAttribute === 'function';
				const prev =
					typeof inp.defaultValue === 'string'
						? inp.defaultValue.trim()
						: (inp.getAttribute?.('value') || '').trim();
				changed = hasDef ? live !== prev : title !== init;
			}
		}
		const ctx = changed
			? ''
			: button.getAttribute('data-reinstall-confirm-context') || '';
		const ok = button.getAttribute('data-reinstall-confirm-action') || '';
		if (
			title &&
			window.ranBoosterOpenDialog?.confirm?.(
				button,
				title,
				msg,
				() => onConfirm?.(),
				() => {},
				{ context: ctx, confirmButtonText: ok }
			)
		) {
			return 'dialog';
		}
		// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
		return window.confirm([title, ctx, msg].filter(Boolean).join('\n\n'))
			? 'proceed'
			: 'cancel';
	}

	function handlePackageReinstallClick(e) {
		const btn = e.target?.closest?.(
			'.button-update-package, button[data-reinstall-confirm-message]'
		);
		if (!btn) {
			return;
		}
		const bypassed =
			handlePackageReinstallClick.bypassed ||
			(handlePackageReinstallClick.bypassed = new WeakSet());
		const busy = btn.getAttribute('aria-busy') === 'true';
		const stop = () => {
			e.preventDefault();
			e.stopPropagation?.();
		};
		if (bypassed.has(btn)) {
			bypassed.delete(btn);
			if (busy) {
				stop();
			}
			if (e.detail > 0) {
				btn.blur?.();
			}
			return;
		}
		if (btn.getAttribute('aria-disabled') === 'true' || busy) {
			stop();
			if (e.detail > 0) {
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
		if (decision !== 'dialog' && e.detail > 0) {
			btn.blur?.();
		}
	}

	/** Reason tooltip for aria-disabled controls: hover/focus open, leave/blur/Escape/scroll close. */
	function initReasonTooltip() {
		if (window.ranBoosterReasonTooltipInitialized) {
			return;
		}
		window.ranBoosterReasonTooltipInitialized = true;
		let visible = null;
		const wrap = (n) =>
			n?.closest?.('[data-ran-booster-reason-tooltip]') || null;
		const hide = () => {
			if (visible) {
				visible.hidden = true;
				visible = null;
			}
		};
		const show = (w) => {
			const b = w.querySelector('[role="tooltip"]');
			if (!b) {
				return;
			}
			if (visible && visible !== b) {
				hide();
			}
			b.hidden = false;
			visible = b;
			const r = (
				w.querySelector('[aria-describedby]') || w
			).getBoundingClientRect();
			const l = Math.min(
				r.left,
				document.documentElement.clientWidth - b.offsetWidth - 8
			);
			const t = r.bottom + 6;
			b.style.left = `${Math.max(8, l)}px`;
			b.style.top = `${t + b.offsetHeight > window.innerHeight - 8 ? Math.max(8, r.top - b.offsetHeight - 6) : t}px`;
		};
		const leave = (e) => {
			const w = wrap(e.target);
			if (w && !w.contains(e.relatedTarget)) {
				hide();
			}
		};
		for (const ev of ['mouseover', 'focusin']) {
			on(ev, (e) => {
				const w = wrap(e.target);
				if (w) {
					show(w);
				}
			});
		}
		on('mouseout', leave);
		on('focusout', leave);
		on('keydown', (e) => e.key === 'Escape' && hide());
		on('scroll', hide, true);
		on(
			'click',
			(e) => {
				const w = wrap(e.target);
				const c = e.target?.closest?.('[aria-disabled="true"]');
				if (w && c && w.contains(c)) {
					e.preventDefault();
					e.stopPropagation();
					show(w);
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
			const s = states.get(form);
			if (!s) {
				return;
			}
			states.delete(form);
			busyForms.delete(form);
			restoreControlDisabledStates(s.others);
			restoreBusyLabel(form, s.sub, s.saved);
			s.sub.removeAttribute('aria-busy');
			s.sub.classList.remove(
				'ran-booster-enhanced-mutation__submitter--busy',
				'ran-booster-update-is-active'
			);
			form.removeAttribute('aria-busy');
			form.classList.remove('ran-booster-enhanced-mutation-is-busy');
			dispatchEnhancedMutationIdle(form);
		};
		const apply = (form, sub) => {
			if (
				!form ||
				states.has(form) ||
				form.getAttribute?.('data-ran-booster-progress-held') === '1' ||
				!sub?.getAttribute?.('data-ran-booster-busy-label')
			) {
				return false;
			}
			const others = [
				...new Set([
					...(form.querySelectorAll?.('button[type="submit"]') || []),
					...Array.from(form.elements || []).filter((c) =>
						c.matches?.('button[type="submit"]')
					),
				]),
			]
				.filter((c) => c !== sub)
				.map((control) => ({
					control,
					disabled: control.disabled,
					ariaDisabled: control.getAttribute('aria-disabled'),
				}));
			states.set(form, { sub, others, saved: showBusyLabel(form, sub) });
			busyForms.add(form);
			form.setAttribute('aria-busy', 'true');
			form.classList.add('ran-booster-enhanced-mutation-is-busy');
			others.forEach(({ control }) => {
				control.disabled = true;
				control.setAttribute('aria-disabled', 'true');
			});
			sub.setAttribute('aria-busy', 'true');
			sub.classList.add(
				'ran-booster-enhanced-mutation__submitter--busy',
				'ran-booster-update-is-active'
			);
			return true;
		};
		document.addEventListener('submit', (e) => {
			const form = e.target;
			const armed = form ? armedMap.get(form) : null;
			if (
				e.defaultPrevented ||
				(!form?.matches?.('form[data-ran-booster-submit-busy]') &&
					!armed)
			) {
				return;
			}
			if (states.has(form)) {
				e.preventDefault();
				return;
			}
			const sub = armed || e.submitter;
			if (
				(armed || form.contains(sub) || sub?.form === form) &&
				apply(form, sub)
			) {
				queueMicrotask(() => e.defaultPrevented && reset(form));
			}
		});
		document.addEventListener('ran-booster:native-submit-busy', (e) => {
			const { form, submitter = null, mode } = e.detail || {};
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
		window.addEventListener('pageshow', (e) => e.persisted && resetAll());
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

	const errorRegion = (form) => {
		const sel = form?.dataset?.ranBoosterErrorTarget || '';
		if (/^#[A-Za-z][A-Za-z0-9_-]*$/.test(sel)) {
			return byId(sel.slice(1));
		}
		return has(form, 'data-ran-booster-package-mutation')
			? q(
					document,
					'.ran-booster-admin :is(.notice-error, .error):not([data-ran-booster-provider-storage-notice]):not([data-ran-booster-assistance-site-notice])'
				) || byId(ERR_ID)
			: null;
	};

	const canSwap = (form, target, retarget, html, dlgHost) => {
		if (!html.trim()) {
			return false;
		}
		if (form?.dataset?.ranBoosterSettingsScope && !retarget) {
			return hasId(html, target?.id);
		}
		if (dlgHost || retarget) {
			return true;
		}
		if (target?.id === EDIT_ID) {
			return hasId(html, EDIT_ID);
		}
		return (
			/data-ran-booster-(?:admin-mutation-error|credential-result|package-form-validation-failed|dialog-body)/.test(
				html
			) || hasId(html, target?.id)
		);
	};

	const focusEl = (el) => {
		if (pending) {
			pending.scrollY = null;
		}
		el.focus?.({ preventScroll: true });
		el.scrollIntoView?.({ block: 'nearest' });
	};

	const clearPending = (s = pending) => {
		if (!s) {
			return;
		}
		if (s.anchorHeld && document.documentElement?.style) {
			s.anchorHeld = false;
			document.documentElement.style.overflowAnchor = s.prevAnchor;
		}
		if (pending === s) {
			pending = null;
			if (window.ranBoosterUI) {
				window.ranBoosterUI.rememberedDisclosureStates = undefined;
			}
		}
	};

	function captureInteraction(form, xhr) {
		const doc = form.ownerDocument || document;
		const active = doc?.activeElement;
		let focusId = has(form, 'data-ran-booster-package-settings-save')
			? active?.id || null
			: null;
		let rowFocus = null;
		if (
			!focusId &&
			active &&
			active !== doc.body &&
			(active === form || form.contains?.(active))
		) {
			if (active.id) {
				focusId = active.id;
			} else {
				const row = form.closest?.('.ran-booster-package-row--primary');
				const id =
					q(row, 'input[name="ran_booster[identifiers][]"]')?.value ||
					valOf(form, [
						'expected_identifier',
						'ran_booster[file]',
						'ran_booster[stylesheet]',
					]);
				if (id) {
					rowFocus = {
						id,
						action: valOf(form, ['action', 'ran_booster[action]']),
					};
				}
			}
		}
		const disclosures = {
			...Object.fromEntries(
				qa(document, DISC_SEL)
					.filter((el) => el.id)
					.map((el) => [el.id, el.open])
			),
			...(window.ranBoosterUI?.disclosureOpenStates?.() ?? {}),
		};
		pending = {
			form,
			xhr,
			scrollY: window.scrollY,
			focusId,
			rowFocus,
			disclosures,
			followUpPath: null,
		};
		if (window.ranBoosterUI) {
			window.ranBoosterUI.rememberedDisclosureStates = disclosures;
		}
	}

	function restoreInteraction(complete = false) {
		const s = pending;
		if (!s) {
			return;
		}
		qa(document, DISC_SEL).forEach((el) => {
			if (has(el, 'data-ran-booster-force-open')) {
				el.open = true;
				if (window.ranBoosterUI?.rememberedDisclosureStates && el.id) {
					window.ranBoosterUI.rememberedDisclosureStates[el.id] =
						true;
				}
			} else if (typeof s.disclosures?.[el.id] === 'boolean') {
				el.open = s.disclosures[el.id];
			}
		});
		const syncScroll = () =>
			typeof s.scrollY === 'number' &&
			window.scrollY !== s.scrollY &&
			window.scrollTo(0, s.scrollY);
		if (!complete) {
			syncScroll();
			return;
		}
		pending = null;
		if (window.ranBoosterUI) {
			window.ranBoosterUI.rememberedDisclosureStates = undefined;
		}
		const doc = s.form?.ownerDocument || document;
		if (!doc?.activeElement || doc.activeElement === doc.body) {
			let target =
				s.focusId &&
				(doc.getElementById?.(s.focusId) || byId(s.focusId));
			if (!focusable(target) && s.rowFocus?.id) {
				const row = qa(
					doc.querySelectorAll ? doc : document,
					'.ran-booster-package-row--primary'
				).find(
					(r) =>
						q(r, 'input[name="ran_booster[identifiers][]"]')
							?.value === s.rowFocus.id
				);
				const match = qa(row, 'form').find(
					(f) =>
						s.rowFocus.action &&
						valOf(f, ['action', 'ran_booster[action]']) ===
							s.rowFocus.action
				);
				target =
					q(match, '[type="submit"]') ||
					qa(
						row,
						'.ran-booster-package-row__action-group :is(a[href], button)'
					).find(focusable);
			}
			if (focusable(target)) {
				target.focus({ preventScroll: true });
			}
		}
		syncScroll();
		if (typeof s.scrollY === 'number') {
			window.requestAnimationFrame(() => {
				syncScroll();
				clearPending(s);
			});
		} else {
			clearPending(s);
		}
	}

	function setBusy(form, xhr) {
		if (attr(form, 'aria-busy') === 'true') {
			return;
		}
		const sub =
			submitters.get(form) ||
			(form.matches?.('a, button')
				? form
				: q(form, '[type="submit"]:not([disabled])'));
		if (!sub) {
			return;
		}
		const formHeld = attr(form, 'data-ran-booster-progress-held') === '1';
		const held = formHeld || has(sub, 'data-ran-booster-progress-held');
		const scope = form.dataset?.ranBoosterSettingsScope;
		const sw = Boolean(scope && scope !== 'numeric');
		const skip =
			formHeld ||
			has(form, 'hx-disabled-elt') ||
			has(form, 'data-hx-disabled-elt');
		const swSel =
			'[data-ran-booster-ui-switch="general-preference"][data-ran-booster-ui-mounted] > [data-ran-booster-ui-switch-mount]';
		const formEls =
			form.elements ||
			(has(form, 'data-ran-booster-package-settings-save')
				? form.form?.elements || []
				: []);
		const controls = skip
			? []
			: [...new Set([...Array.from(formEls), form, sub])]
					.filter(
						(c) =>
							!(held && c === sub) &&
							!(
								scope &&
								(c.matches?.(
									'input[role="switch"], fieldset'
								) ||
									(sw && c.closest?.(swSel)))
							)
					)
					.map((control) => ({
						control,
						disabled: control.disabled === true,
						ariaDisabled: control.getAttribute?.('aria-disabled'),
					}));
		busyStates.set(form, {
			xhr,
			controls,
			sub,
			held,
			subAriaBusy: sub.getAttribute('aria-busy'),
			savedLabel: formHeld || sw ? null : showBusyLabel(form, sub),
		});
		form.setAttribute('aria-busy', 'true');
		if (formHeld) {
			return;
		}
		if (!sw) {
			form.classList.add('ran-booster-enhanced-mutation-is-busy');
		}
		controls.forEach(({ control, disabled }) => {
			control.disabled = true;
			control.setAttribute?.('aria-disabled', 'true');
			if (!disabled) {
				control.setAttribute?.('data-ran-booster-busy-disabled', '1');
			}
		});
		if (!held) {
			sub.setAttribute('aria-busy', 'true');
			if (!sw) {
				sub.classList.add(
					'ran-booster-enhanced-mutation__submitter--busy',
					'ran-booster-update-is-active'
				);
			}
		}
	}

	function resetBusy(form, xhr) {
		const s = busyStates.get(form);
		if (s?.xhr && s.xhr !== xhr) {
			return;
		}
		if (s) {
			restoreControlDisabledStates(s.controls, true);
			if (!s.held) {
				if (s.subAriaBusy === null) {
					s.sub.removeAttribute('aria-busy');
				} else {
					s.sub.setAttribute('aria-busy', s.subAriaBusy);
				}
				s.sub.classList.remove(
					'ran-booster-enhanced-mutation__submitter--busy',
					'ran-booster-update-is-active'
				);
				restoreBusyLabel(form, s.sub, s.savedLabel);
			}
			busyStates.delete(form);
		}
		if (attr(form, 'data-ran-booster-progress-held') === '1') {
			return;
		}
		form.removeAttribute('aria-busy');
		form.classList.remove('ran-booster-enhanced-mutation-is-busy');
		dispatchEnhancedMutationIdle(form);
	}

	function syncCredRow(region) {
		const row = region?.closest?.(
			'.ran-booster-provider-management-table__result'
		);
		if (!row) {
			return;
		}
		const notice = q(region, '[data-ran-booster-ui-notice]');
		const shown = !region.hidden && Boolean(notice && !notice.hidden);
		row.hidden = !shown;
		if (shown && has(notice, 'data-feedback-key')) {
			window.ranBoosterFeedback?.consume?.();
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
			? q(region, '[data-ran-booster-credential-result]')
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
		if (fallback) {
			if (cred) {
				cred.textContent = msg;
				cred.className = 'ran-booster-credential-health__error';
				cred.hidden = false;
			} else {
				if (has(region, 'data-ran-booster-ui-notice')) {
					window.ranBoosterNotice.setIntent(region, intent);
				}
				const primary = q(
					region,
					'[data-ran-booster-ui-notice-primary]'
				);
				if (primary) {
					primary.textContent = msg;
					const actions = q(
						region,
						'[data-ran-booster-ui-notice-actions]'
					);
					if (actions) {
						actions.replaceChildren?.();
						actions.hidden = true;
					}
					qa(region, '[data-ran-booster-ui-notice-detail]').forEach(
						(d) => (d.hidden = true)
					);
					qa(
						region,
						'[data-ran-booster-ui-notice-request-field]'
					).forEach((f) => (f.textContent = ''));
				} else if (!has(region, 'data-ran-booster-ui-notice')) {
					region.textContent = msg;
				}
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
			qa(form, '[data-ran-booster-field-error]').find(
				(el) => attr(el, 'data-ran-booster-field-error') === field
			);
		const ctrl =
			ind?.id &&
			qa(form, '[data-error-target]').find(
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
		window.ranBoosterAnnounce(
			msg,
			attr(region, 'data-ran-booster-ui-notice-intent') === 'warning'
				? 'polite'
				: 'assertive',
			region
		);
		focusEl(region);
		if (has(region, 'data-feedback-key')) {
			window.ranBoosterFeedback?.consume?.();
		}
	}

	function focusRenderedFailure(form, scope, allowWarning) {
		const sel = allowWarning
			? '.notice-error, .error, .notice-warning[data-feedback-key]'
			: '.notice-error, .error';
		const notice = [
			...(scope?.matches?.(sel) ? [scope] : []),
			...qa(scope, sel),
		].find(
			(el) =>
				(has(el, 'data-ran-booster-repository-branch-check') ||
					has(el, 'data-ran-booster-admin-mutation-error') ||
					el.closest?.('.ran-booster-admin')) &&
				!has(el, 'data-ran-booster-provider-storage-notice') &&
				!has(el, 'data-ran-booster-assistance-site-notice') &&
				el.hidden !== true &&
				noticeText(el) !== ''
		);
		if (notice) {
			focusError(form, undefined, notice);
		}
		return Boolean(notice);
	}

	function mountDialogHost(host, form, trigger, status) {
		const frag =
			q(host, '[data-ran-booster-dialog-title]') ||
			host.firstElementChild;
		const body = q(frag, '[data-ran-booster-dialog-body]');
		const failClosed = () => {
			host.replaceChildren?.();
			focusError(
				form,
				fallbackCopy(false, status),
				errorRegion(form),
				'error'
			);
		};
		if (!body || typeof window.ranBoosterOpenDialog !== 'function') {
			failClosed();
			return;
		}
		const footer = q(frag, '[data-ran-booster-dialog-footer]');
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
			canClose: () => !q(body, '[aria-busy="true"]'),
			onClose: () => host.replaceChildren?.(),
		});
		if (!handle) {
			failClosed();
			return;
		}
		qa(
			footer || body,
			'[data-ran-booster-dialog-cancel], [data-ran-booster-switch-dialog-cancel], [data-ran-booster-branch-switch-dialog-cancel]'
		).forEach((btn) =>
			btn.addEventListener(
				'click',
				() =>
					!btn.disabled &&
					!q(body, '[aria-busy="true"]') &&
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
		const first = q(updated, '[aria-invalid="true"]');
		if (!first) {
			return;
		}
		const trig = q(
			first.closest?.('[data-ran-booster-ui-disclosure]'),
			'[role="button"]'
		);
		if (attr(trig, 'aria-expanded') === 'false') {
			trig.click?.();
		}
		const det = first.closest?.('details');
		if (det && !det.open) {
			det.open = true;
		}
		const doc = updated.ownerDocument || document;
		const act = doc?.activeElement;
		if (
			(!act ||
				act === doc.body ||
				updated.contains?.(act) ||
				act.isConnected === false) &&
			focusable(first)
		) {
			focusEl(first);
		}
		const text = (
			q(
				updated,
				'[data-ran-booster-package-error-summary] [data-ran-booster-ui-notice-primary]'
			)?.textContent ||
			q(updated, '[data-ran-booster-field-error]:not([hidden])')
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

		on(
			'submit',
			(e) => {
				if (
					e.target.id === 'ran-booster-package-edit-form' &&
					attr(
						byId('ran-booster-package-settings-save'),
						'aria-busy'
					) === 'true'
				) {
					e.preventDefault();
					return;
				}
				const form = formFrom(e.target);
				if (form && e.submitter) {
					submitters.set(form, e.submitter);
				}
			},
			true
		);
		on(
			'click',
			(e) =>
				window.htmx &&
				formFrom(e.target)?.matches?.(
					'[type="submit"][form][hx-post]'
				) &&
				e.preventDefault()
		);
		on('ran-booster:package-save-submitter', (e) => {
			const t = formFrom(e.detail?.target);
			if (t?.matches?.('[data-ran-booster-package-settings-save]')) {
				if (e.detail?.submitter) {
					submitters.set(t, e.detail.submitter);
				} else {
					submitters.delete(t);
				}
			}
		});
		on('htmx:beforeRequest', (e) => {
			const form = !e.defaultPrevented ? reqForm(e) : null;
			if (!form) {
				return;
			}
			if (attr(form, 'aria-busy') === 'true') {
				e.preventDefault();
				return;
			}
			const xhr = e.detail?.xhr;
			if (!form.dataset?.ranBoosterSettingsScope) {
				captureInteraction(form, xhr);
			}
			setBusy(form, xhr);
			queueMicrotask(() => {
				if (e.defaultPrevented) {
					resetBusy(form, xhr);
					if (pending?.xhr === xhr) {
						clearPending();
					}
				}
			});
		});
		on(
			'htmx:beforeCleanupElement',
			(e) =>
				e.target?.matches?.(
					'[data-ran-booster-credential-validation]'
				) && window.htmx?.trigger?.(e.target, 'htmx:abort')
		);
		on('htmx:beforeTransition', (e) => reqForm(e) && e.preventDefault());
		on('htmx:beforeOnLoad', (e) => {
			const xhr = e.detail?.xhr;
			if (
				e.defaultPrevented ||
				!xhr ||
				xhr.status < 200 ||
				xhr.status >= 300
			) {
				return;
			}
			const form = reqForm(e);
			if (xhr.getResponseHeader?.('HX-Redirect')) {
				redirecting.add(xhr);
				if (
					has(form, 'data-ran-booster-package-settings-save') &&
					typeof window.CustomEvent === 'function'
				) {
					document.dispatchEvent(
						new window.CustomEvent(
							'ran-booster:package-settings-saved',
							{ detail: { target: form, xhr } }
						)
					);
				}
				return;
			}
			const raw = xhr.getResponseHeader?.('HX-Location');
			if (!raw || pending?.xhr !== xhr) {
				return;
			}
			let path = raw;
			let swap = '';
			try {
				const p = JSON.parse(raw);
				if (p && typeof p === 'object') {
					path = typeof p.path === 'string' && p.path ? p.path : raw;
					swap = typeof p.swap === 'string' ? p.swap : '';
				}
			} catch {}
			try {
				const a = new URL(window.location.href);
				const b = new URL(path, a);
				if (
					!/\b(?:show|scroll):window:top\b/i.test(swap) &&
					a.origin === b.origin &&
					a.pathname === b.pathname &&
					['page', 'tab', 'package'].every(
						(k) => a.searchParams.get(k) === b.searchParams.get(k)
					)
				) {
					pending.followUpPath = path;
				}
			} catch {}
		});
		on('htmx:beforeSend', (e) => {
			const path = e.detail?.pathInfo?.requestPath;
			const xhr = e.detail?.xhr;
			if (!xhr || reqForm(e) || !pending?.followUpPath || !path) {
				return;
			}
			try {
				const a = new URL(path, window.location.href);
				const b = new URL(pending.followUpPath, window.location.href);
				if (a.pathname === b.pathname && a.search === b.search) {
					pending.xhr = xhr;
					pending.followUpPath = null;
				}
			} catch {}
		});
		on('htmx:beforeSwap', (e) => {
			const xhr = e.detail?.xhr;
			const target = e.detail?.target || e.target;
			const form = reqForm(e);
			const dlgHost = has(target, DLG_ATTR);
			if (!form && !dlgHost) {
				return;
			}
			const status = Number(xhr?.status || 0);
			const retarget = xhr?.getResponseHeader?.('HX-Retarget') || '';
			const html =
				typeof xhr?.responseText === 'string' ? xhr.responseText : '';
			if (status >= 400) {
				const allow =
					(CONFIRMED.has(status) || status === 500) &&
					canSwap(form, target, retarget, html, dlgHost);
				e.detail.shouldSwap = allow;
				e.detail.isError = !allow;
				if (!allow && dlgHost) {
					target.replaceChildren?.();
				}
			} else if (
				target?.id === EDIT_ID &&
				!retarget &&
				!dlgHost &&
				!hasId(html, EDIT_ID)
			) {
				e.detail.shouldSwap = false;
				e.detail.isError = true;
			}
			if (e.detail.shouldSwap === false) {
				return;
			}
			if (
				pending?.disclosures &&
				html.includes('data-ran-booster-force-open')
			) {
				for (const [tag] of html.matchAll(/<details\b[^>]*>/gi)) {
					const id =
						tag.includes('data-ran-booster-force-open') &&
						/\bid=(["'])([^"']+)\1/i.exec(tag)?.[2];
					if (id) {
						pending.disclosures[id] = true;
					}
				}
			}
			if (
				pending &&
				!pending.anchorHeld &&
				(!pending.xhr || pending.xhr === xhr) &&
				document.documentElement?.style
			) {
				pending.prevAnchor =
					document.documentElement.style.overflowAnchor || '';
				pending.anchorHeld = true;
				document.documentElement.style.overflowAnchor = 'none';
			}
		});
		on('htmx:afterSwap', (e) => {
			const xhr = e.detail?.xhr;
			const target = e.detail?.target || e.target;
			const form =
				reqForm(e) || (pending?.xhr === xhr ? pending.form : null);
			const status = Number(xhr?.status || 0);
			if (has(target, DLG_ATTR)) {
				mountDialogHost(
					target,
					form,
					submitters.get(form) ||
						e.detail?.requestConfig?.elt ||
						e.detail?.elt ||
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
				if (e.target && e.target !== result) {
					return;
				}
				syncCredRow(result);
			}
			if (pending && (!pending.xhr || pending.xhr === xhr)) {
				restoreInteraction(false);
			}
			const scope =
				(target?.id && byId(target.id)) || e.detail?.elt || target;
			if (
				status === 400 &&
				q(scope, '[data-ran-booster-package-form-validation-failed]')
			) {
				focusValidationFailure(scope);
				return;
			}
			if (
				status < 400 &&
				q(
					document,
					'#wpbody-content [data-ran-booster-confirmed-package-result]'
				)
			) {
				window.ranBoosterFeedback?.cleanResultUrl?.();
				return;
			}
			if (status >= 400) {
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
				return;
			}
			if (
				has(form, 'data-ran-booster-package-mutation') &&
				errorRegion(form)
			) {
				focusRenderedFailure(form, scope, false);
			}
		});
		on('htmx:afterSettle', (e) => {
			const xhr = e.detail?.xhr;
			const form =
				reqForm(e) || (pending?.xhr === xhr ? pending.form : null);
			if (
				form &&
				!form.dataset?.ranBoosterSettingsScope &&
				pending &&
				(!pending.xhr || pending.xhr === xhr)
			) {
				restoreInteraction(true);
			}
		});
		on('ran-booster:admin-mutation-success', (e) => {
			const msg = e.detail?.message || e.detail?.value?.message;
			if (typeof msg !== 'string' || !msg.trim()) {
				return;
			}
			const src = e.target?.isConnected ? e.target : null;
			const form = formFrom(src);
			const returnControl =
				q(src, '[data-ran-booster-provider-profile-focus]') ||
				q(src, '[type="submit"]:not([disabled])') ||
				(form && submitters.get(form)) ||
				null;
			if (window.ranBoosterFeedback?.show?.(msg, { returnControl })) {
				if (has(form, 'data-ran-booster-credential-validation')) {
					const result = errorRegion(form);
					const notice = q(result, '[data-ran-booster-ui-notice]');
					if (notice) {
						notice.hidden = true;
					}
					syncCredRow(result);
				}
				return;
			}
			window.ranBoosterAnnounce?.(msg, 'polite');
		});
		on('htmx:afterRequest', (e) => {
			const xhr = e.detail?.xhr;
			const form = reqForm(e);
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
		].forEach((ev) =>
			on(ev, (e) => {
				const xhr = e.detail?.xhr;
				const target = e.detail?.target || e.target;
				const form = reqForm(e);
				if (has(target, DLG_ATTR)) {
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
					!form ||
					(form.dataset?.ranBoosterSettingsScope &&
						window.ranBoosterSettingsInitialized)
				) {
					return;
				}
				const region = errorRegion(form);
				if (
					has(form, 'data-ran-booster-package-mutation') ||
					region?.id === ERR_ID
				) {
					byId(LOCK_ID)?.remove();
				}
				const status = Number(xhr?.status || 0);
				const unconfirmed =
					ev !== 'htmx:responseError' || !CONFIRMED.has(status);
				if (has(region, 'data-ran-booster-admin-mutation-error')) {
					region.removeAttribute('data-feedback-key');
					region.removeAttribute('data-ran-booster-feedback-taken');
				}
				focusError(
					form,
					fallbackCopy(unconfirmed, status),
					region,
					unconfirmed ? 'warning' : 'error'
				);
				window.ranBoosterFeedback?.consume?.();
			})
		);
		on('htmx:sendAbort', (e) => {
			const xhr = e.detail?.xhr;
			if (pending && (!pending.xhr || pending.xhr === xhr)) {
				clearPending();
			}
			const form = reqForm(e);
			if (form) {
				resetBusy(form, xhr);
			}
		});
	}
})();
