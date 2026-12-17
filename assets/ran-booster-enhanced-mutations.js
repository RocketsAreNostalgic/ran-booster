/**
 * HTMX mutation request lifecycle, scoped swap tracking, busy-state, and feedback coordination.
 * Owns `[data-ran-booster-enhanced-mutation]` forms, `[data-ran-booster-general-form]` swap targets,
 * and `[data-reinstall-confirm-message]` / `.button-update-package` click confirmation.
 */
(function () {
	'use strict';

	function onDomReady(callback) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', callback, {
				once: true,
			});
			return;
		}

		callback();
	}

	onDomReady(initEnhancedMutationFeedback);
	initSubmitBusy();
	if (!window.ranBoosterActionConfirmInitialized) {
		window.ranBoosterActionConfirmInitialized = true;
		document.addEventListener('click', handlePackageReinstallClick, true);
	}
	initReasonTooltip();

	/**
	 * Swap a submitter's content for its data-ran-booster-busy-label and announce
	 * its data-ran-booster-busy-message. Shared by plain POST forms and HTMX
	 * package mutations. Returns what restoreBusyLabel needs, or null when the
	 * submitter has no busy label.
	 *
	 * @param {HTMLFormElement} form      The submitted form.
	 * @param {HTMLElement}     submitter The submitting control.
	 */
	function showBusyLabel(form, submitter) {
		const busyLabel = submitter?.getAttribute?.(
			'data-ran-booster-busy-label'
		);
		// A switch panel shows a held submitter's busy label itself.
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
		// Pin the exact width first so a shorter label does not shrink the
		// button. Rounding up would push a grown flex button onto a new line.
		const width = submitter.getBoundingClientRect().width;
		if (width > 0) {
			submitter.style.minInlineSize = `${width}px`;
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

	// A button that is its own enhanced element announces through the status
	// inside the form it belongs to.
	function busyStatus(form, submitter) {
		const selector = '[data-ran-booster-submit-busy-status]';
		return (
			form.querySelector?.(selector) ||
			submitter.form?.querySelector?.(selector) ||
			form.form?.querySelector?.(selector) ||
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
		const message =
			button.getAttribute('data-reinstall-confirm-message') || '';
		if (!message) {
			return 'proceed';
		}
		let title = button.getAttribute('data-reinstall-confirm-title') || '';
		if (button.hasAttribute?.('data-ran-booster-settings-reinstall')) {
			const branchInput = button.ownerDocument?.querySelector?.(
				'#ran-booster-repository-branch'
			);
			if (branchInput && typeof branchInput.value === 'string') {
				const liveBranch = branchInput.value.trim();
				title =
					liveBranch !== ''
						? wp.i18n.sprintf(
								/* translators: %s: repository branch name. */
								wp.i18n.__('Reinstall from %s?', 'ran-booster'),
								liveBranch
							)
						: wp.i18n.__(
								'Reinstall from the default branch?',
								'ran-booster'
							);
			}
		}
		const context =
			button.getAttribute('data-reinstall-confirm-context') || '';
		const confirmButtonText =
			button.getAttribute('data-reinstall-confirm-action') || '';
		if (
			title &&
			window.ranBoosterOpenDialog?.confirm?.(
				button,
				title,
				message,
				() => onConfirm?.(),
				() => {},
				{
					context,
					confirmButtonText,
				}
			)
		) {
			return 'dialog';
		}

		const fallbackMessage = [title, context, message]
			.filter(Boolean)
			.join('\n\n');
		// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
		return window.confirm(fallbackMessage) ? 'proceed' : 'cancel';
	}

	function handlePackageReinstallClick(event) {
		const button =
			event.target?.closest?.('.button-update-package') ||
			event.target?.closest?.('button[data-reinstall-confirm-message]');
		if (!button) {
			return;
		}
		const bypassed =
			handlePackageReinstallClick.bypassed ||
			(handlePackageReinstallClick.bypassed = new WeakSet());
		if (bypassed.has(button)) {
			bypassed.delete(button);
			if (!markPackageUpdateSubmitting(button)) {
				event.preventDefault();
				event.stopPropagation?.();
			}
			if (event.detail > 0) {
				button.blur?.();
			}
			return;
		}
		if (
			button.getAttribute('aria-disabled') === 'true' ||
			!markPackageUpdateSubmitting(button)
		) {
			event.preventDefault();
			event.stopPropagation?.();
			if (event.detail > 0) {
				button.blur?.();
			}
			return;
		}
		const decision = confirmPackageReinstall(button, () => {
			if (
				button.isConnected === false ||
				button.disabled ||
				button.getAttribute('aria-disabled') === 'true'
			) {
				return;
			}
			bypassed.add(button);
			button.click();
		});
		if (decision !== 'proceed') {
			event.preventDefault();
			event.stopPropagation?.();
		}
		if (decision !== 'dialog' && event.detail > 0) {
			button.blur?.();
		}
	}

	function markPackageUpdateSubmitting(button) {
		return button.getAttribute('aria-busy') !== 'true';
	}

	/**
	 * Reason tooltip for a visible control that is inactive (aria-disabled, so it
	 * stays focusable). The wrapper carries data-ran-booster-reason-tooltip and
	 * holds the control (aria-describedby) and its role="tooltip" bubble. Shown on
	 * hover and keyboard focus, hidden on leave, blur, Escape and scroll.
	 * Activation of the aria-disabled control is ignored. Kept small and generic
	 * so the Popover API component planned in issue 783 can replace it.
	 */
	function initReasonTooltip() {
		if (window.ranBoosterReasonTooltipInitialized) {
			return;
		}
		window.ranBoosterReasonTooltipInitialized = true;

		const wrapperSelector = '[data-ran-booster-reason-tooltip]';
		let visible = null;

		function hide() {
			if (visible) {
				visible.hidden = true;
				visible = null;
			}
		}

		function show(wrapper) {
			const bubble = wrapper.querySelector('[role="tooltip"]');
			if (!bubble) {
				return;
			}
			if (visible && visible !== bubble) {
				hide();
			}
			bubble.hidden = false;
			visible = bubble;
			const anchor = (
				wrapper.querySelector('[aria-describedby]') || wrapper
			).getBoundingClientRect();
			const margin = 8;
			const left = Math.min(
				anchor.left,
				document.documentElement.clientWidth -
					bubble.offsetWidth -
					margin
			);
			let top = anchor.bottom + 6;
			if (top + bubble.offsetHeight > window.innerHeight - margin) {
				top = Math.max(margin, anchor.top - bubble.offsetHeight - 6);
			}
			bubble.style.left = `${Math.max(margin, left)}px`;
			bubble.style.top = `${top}px`;
		}

		function wrapperOf(node) {
			return node?.closest?.(wrapperSelector) || null;
		}

		function leaving(event) {
			const wrapper = wrapperOf(event.target);
			if (wrapper && !wrapper.contains(event.relatedTarget)) {
				hide();
			}
		}

		document.addEventListener('mouseover', function (event) {
			const wrapper = wrapperOf(event.target);
			if (wrapper) {
				show(wrapper);
			}
		});
		document.addEventListener('focusin', function (event) {
			const wrapper = wrapperOf(event.target);
			if (wrapper) {
				show(wrapper);
			}
		});
		document.addEventListener('mouseout', leaving);
		document.addEventListener('focusout', leaving);
		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') {
				hide();
			}
		});
		document.addEventListener('scroll', hide, true);
		// Capture phase: ignore activation (click, Enter, Space) while inactive,
		// and show the reason so a tap on touch screens explains it.
		document.addEventListener(
			'click',
			function (event) {
				const wrapper = wrapperOf(event.target);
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

	/**
	 * Plain POST + redirect forms opt in with data-ran-booster-submit-busy. The
	 * pressed button must stay enabled so its name and value still submit; the
	 * browser builds the entry list after the submit event, so only the other
	 * buttons are disabled. Reuses the shared busy classes and styling.
	 */
	function initSubmitBusy() {
		if (window.ranBoosterSubmitBusyInitialized) {
			return;
		}
		window.ranBoosterSubmitBusyInitialized = true;

		const formSelector = 'form[data-ran-booster-submit-busy]';
		const states = new WeakMap();
		const busyForms = new Set();
		const nativeSubmitters = new WeakMap();

		function dispatchIdle(form) {
			if (
				typeof document.dispatchEvent === 'function' &&
				typeof window.CustomEvent === 'function'
			) {
				document.dispatchEvent(
					new window.CustomEvent(
						'ran-booster:enhanced-mutation-idle',
						{
							detail: { target: form },
						}
					)
				);
			}
		}

		function resetSubmitBusy(form) {
			const state = states.get(form);
			if (!state) {
				return;
			}
			states.delete(form);
			busyForms.delete(form);
			state.others.forEach(function (other) {
				other.control.disabled = other.disabled;
				if (other.ariaDisabled === null) {
					other.control.removeAttribute('aria-disabled');
				} else {
					other.control.setAttribute(
						'aria-disabled',
						other.ariaDisabled
					);
				}
			});
			const submitter = state.submitter;
			restoreBusyLabel(form, submitter, state.saved);
			submitter.removeAttribute('aria-busy');
			submitter.classList.remove(
				'ran-booster-enhanced-mutation__submitter--busy',
				'ran-booster-update-is-active'
			);
			form.removeAttribute('aria-busy');
			form.classList.remove('ran-booster-enhanced-mutation-is-busy');
			dispatchIdle(form);
		}

		function applySubmitBusy(form, submitter) {
			if (
				!form ||
				states.has(form) ||
				form.getAttribute?.('data-ran-booster-progress-held') === '1' ||
				!submitter?.getAttribute?.('data-ran-booster-busy-label')
			) {
				return false;
			}

			const others = Array.from(
				new Set([
					...(form.querySelectorAll?.('button[type="submit"]') || []),
					...Array.from(form.elements || []).filter(
						function (control) {
							return control.matches?.('button[type="submit"]');
						}
					),
				])
			)
				.filter(function (control) {
					return control !== submitter;
				})
				.map(function (control) {
					return {
						control,
						disabled: control.disabled,
						ariaDisabled: control.getAttribute('aria-disabled'),
					};
				});
			states.set(form, {
				submitter,
				others,
				saved: showBusyLabel(form, submitter),
			});
			busyForms.add(form);
			form.setAttribute('aria-busy', 'true');
			form.classList.add('ran-booster-enhanced-mutation-is-busy');
			others.forEach(function (other) {
				other.control.disabled = true;
				other.control.setAttribute('aria-disabled', 'true');
			});
			submitter.setAttribute('aria-busy', 'true');
			submitter.classList.add(
				'ran-booster-enhanced-mutation__submitter--busy',
				'ran-booster-update-is-active'
			);
			return true;
		}

		function startSubmitBusy(event) {
			const form = event.target;
			const armedSubmitter = form ? nativeSubmitters.get(form) : null;
			if (
				event.defaultPrevented ||
				(!form?.matches?.(formSelector) && !armedSubmitter)
			) {
				return;
			}
			if (states.has(form)) {
				// A second submit while the first is in flight.
				event.preventDefault();
				return;
			}
			const submitter = armedSubmitter || event.submitter;
			// A submitter outside the form (a footer band) names it with form=.
			if (
				!armedSubmitter &&
				!(form.contains(submitter) || submitter?.form === form)
			) {
				return;
			}

			if (applySubmitBusy(form, submitter)) {
				queueMicrotask(function () {
					if (event.defaultPrevented) {
						resetSubmitBusy(form);
					}
				});
			}
		}

		document.addEventListener('submit', startSubmitBusy);
		document.addEventListener(
			'ran-booster:native-submit-busy',
			function (event) {
				const form = event.detail?.form;
				const submitter = event.detail?.submitter || null;
				if (!form) {
					return;
				}
				if (event.detail?.mode === 'apply') {
					applySubmitBusy(form, submitter);
					return;
				}
				if (submitter) {
					nativeSubmitters.set(form, submitter);
				} else {
					nativeSubmitters.delete(form);
				}
			}
		);
		function resetAllSubmitBusy() {
			Array.from(busyForms).forEach(resetSubmitBusy);
		}

		// Clear the busy lock when a cancelled navigation aborts (for example,
		// choosing Stay in a beforeunload prompt) on browsers with the
		// Navigation API; other browsers keep the duplicate-submit lock intact.
		if (
			window.navigation &&
			typeof window.navigation.addEventListener === 'function'
		) {
			window.navigation.addEventListener('navigateerror', function () {
				resetAllSubmitBusy();
			});
		}
		// Back/forward cache restores the page exactly as it was left.
		window.addEventListener('pageshow', function (event) {
			if (!event.persisted) {
				return;
			}
			resetAllSubmitBusy();
		});
	}

	/**
	 * Keep the interaction layer deliberately inert until a Core-rendered form
	 * opts in. The server remains responsible for choosing the HTMX request,
	 * rendering an authoritative region and emitting a safe named success event.
	 */
	function initEnhancedMutationFeedback() {
		if (window.ranBoosterEnhancedMutationFeedbackInitialized) {
			return;
		}

		const enhancedFormSelector = '[data-ran-booster-enhanced-mutation]';
		const submitters = new WeakMap();
		const busyStates = new WeakMap();
		let pendingInteractionState = null;
		let sourceRequest = null;
		const requests = new WeakMap();
		const redirectingXhrs = new WeakSet();
		const swappedScopedFailures = new WeakSet();
		const pendingBeforeRequestRollbacks = new WeakMap();
		let armedSuccess = null;
		let sourceProgressVisible = false;
		let nextRequestSeq = 0;
		const requestSeqs = new WeakMap();
		const errorRegionSeqsById = new Map();
		const errorRegionSeqs = new WeakMap();

		function parseHxLocation(location) {
			if (typeof location !== 'string' || !location) {
				return null;
			}
			try {
				const parsed = JSON.parse(location);
				if (parsed && typeof parsed === 'object') {
					return {
						path:
							typeof parsed.path === 'string' && parsed.path
								? parsed.path
								: location,
						swap:
							typeof parsed.swap === 'string' ? parsed.swap : '',
					};
				}
			} catch {
				// A plain path is the header's other form.
			}
			return { path: location, swap: '' };
		}

		function hxLocationScrollsToTop(hxLocation) {
			return /\b(?:show|scroll):window:top\b/i.test(
				hxLocation?.swap || ''
			);
		}

		function getErrorRegionSeq(region) {
			if (!region) {
				return 0;
			}
			return region.id
				? errorRegionSeqsById.get(region.id) || 0
				: errorRegionSeqs.get(region) || 0;
		}

		function setErrorRegionSeq(region, seq) {
			if (!region) {
				return;
			}
			if (region.id) {
				if (seq) {
					errorRegionSeqsById.set(region.id, seq);
				} else {
					errorRegionSeqsById.delete(region.id);
				}
			} else if (seq) {
				errorRegionSeqs.set(region, seq);
			} else {
				errorRegionSeqs.delete(region);
			}
		}

		function isStaleErrorOwner(form, xhr) {
			if (!form || !xhr || !requestSeqs.has(xhr)) {
				return false;
			}
			const region = errorRegion(form);
			return Boolean(
				region && getErrorRegionSeq(region) > requestSeqs.get(xhr)
			);
		}

		function showSourceProgress(visible) {
			sourceProgressVisible = Boolean(visible);
			const progress = document.querySelector(
				'[data-ran-booster-source-progress]'
			);
			if (progress) {
				const wasHidden = progress.hidden;
				progress.hidden = !sourceProgressVisible;
				if (sourceProgressVisible && wasHidden) {
					window.ranBoosterAnnounce?.(
						progress.textContent,
						'polite',
						progress
					);
				}
			}
		}

		function captureRequest(event, form) {
			const detail = event.detail;
			const general = form.matches?.('[data-ran-booster-general-form]');
			const operation = (form.form || form).elements?.namedItem(
				'ran_booster[action]'
			)?.value;
			const packageType = form.matches?.(
				'[data-ran-booster-package-settings-save]'
			)
				? /^edit-(plugin|theme)$/.exec(operation || '')?.[1]
				: null;
			const identifierField =
				packageType === 'plugin'
					? 'ran_booster[file]'
					: 'ran_booster[stylesheet]';
			const identifier = packageType
				? form.form.elements.namedItem(identifierField)?.value
				: null;
			if (
				!detail?.xhr ||
				!detail.target?.id ||
				(general &&
					![
						'ran-booster-general-region',
						'ran-booster-general-hide_github',
						'ran-booster-general-self_update_discovery',
						'ran-booster-general-branch_sources',
						'ran-booster-general-deployment_failure_emails',
						'ran-booster-general-numeric',
					].includes(detail.target.id)) ||
				(packageType &&
					(!identifier ||
						detail.target.id !== 'ran-booster-package-edit-region'))
			) {
				return;
			}
			if (packageType) {
				// An earlier source-choice read targets the enclosing WordPress page.
				sourceRequest = null;
				showSourceProgress(false);
			}
			const record = {
				target: detail.target,
				form,
				xhr: detail.xhr,
				payload: null,
				general,
				packageType,
				identifierField,
				identifier,
				operation,
			};
			requests.set(detail.xhr, record);
			requests.set(detail.target, record);
			const onLoad = (response) => {
				if (response.detail?.xhr !== record.xhr) {
					return;
				}
				if (
					document.getElementById(record.target.id) !==
						record.target ||
					!record.target.isConnected ||
					!form.isConnected ||
					(general && !record.target.contains(form)) ||
					(!general && isStaleSourceRequest(response, form))
				) {
					response.preventDefault();
					return;
				}
				record.ready = true;
				record.suppress = form.hasAttribute?.(
					'data-ran-booster-general-unconfirmed'
				);
				try {
					const header = record.xhr.getResponseHeader(
						'HX-Trigger-After-Swap'
					);
					record.payload =
						JSON.parse(header)?.[
							'ran-booster:admin-mutation-success'
						];
				} catch {
					record.payload = null;
				}
				record.providerSave =
					operation === 'save-public-lookup-profile' &&
					record.target.id ===
						'ran-booster-public-lookup-profile-region' &&
					record.payload?.operation === undefined;
				if (
					operation === 'save-public-lookup-profile' &&
					!record.providerSave
				) {
					record.payload = null;
				}
			};
			const cleanup = () => {
				form.removeEventListener('htmx:beforeOnLoad', onLoad, true);
				detail.xhr.removeEventListener?.('loadend', onLoadEnd);
			};
			const onLoadEnd = () => {
				cleanup();
				pendingBeforeRequestRollbacks.get(detail.xhr)?.commit();
				const endedXhr = detail.xhr;
				queueMicrotask(() => {
					releaseTerminalRequestState(endedXhr);
				});
			};
			form.addEventListener('htmx:beforeOnLoad', onLoad, true);
			detail.xhr.addEventListener('loadend', onLoadEnd, { once: true });
			return { record, cleanup, packageType };
		}

		function releaseRequestRecord(xhr) {
			if (!xhr) {
				return;
			}
			const record = requests.get(xhr);
			if (!record) {
				return;
			}
			if (requests.get(record.target) === record) {
				requests.delete(record.target);
			}
			requests.delete(xhr);
		}

		function releaseTerminalRequestState(xhr) {
			if (!xhr || redirectingXhrs.has(xhr)) {
				return;
			}
			const record = requests.get(xhr);
			const recordAwaitingSettle = Boolean(record?.awaitingSettle);
			const interactionMatches = Boolean(
				pendingInteractionState && pendingInteractionState.xhr === xhr
			);
			const interactionAwaitingSettle = Boolean(
				interactionMatches &&
				(pendingInteractionState.awaitingSettle ||
					pendingInteractionState.awaitingFollowUp)
			);
			if (
				xhr === sourceRequest &&
				!recordAwaitingSettle &&
				!interactionAwaitingSettle
			) {
				sourceRequest = null;
				showSourceProgress(false);
			}
			if (interactionMatches && !interactionAwaitingSettle) {
				releaseOverflowAnchor(pendingInteractionState);
				pendingInteractionState = null;
				if (window.ranBoosterUI) {
					window.ranBoosterUI.rememberedDisclosureStates = undefined;
				}
			}
			if (!recordAwaitingSettle) {
				if (
					record?.form &&
					(busyStates.has(record.form) ||
						record.form.getAttribute?.('aria-busy') === 'true')
				) {
					resetBusy(record.form, xhr);
				}
				releaseRequestRecord(xhr);
			}
		}

		function enhancedFormFrom(element) {
			if (!element) {
				return null;
			}

			if (element.matches?.(enhancedFormSelector)) {
				return element;
			}

			return element.closest?.(enhancedFormSelector) || null;
		}

		function requestForm(event) {
			return (
				enhancedFormFrom(event.detail?.requestConfig?.elt) ||
				enhancedFormFrom(event.detail?.elt || event.target)
			);
		}

		function isStaleSourceRequest(event, form) {
			const record = requests.get(event.detail?.xhr);
			return (
				(form?.hasAttribute?.('data-ran-booster-source-choice') &&
					event.detail?.xhr !== sourceRequest) ||
				(record && requests.get(record.target) !== record)
			);
		}

		function isPackageMutation(form) {
			return form?.hasAttribute?.('data-ran-booster-package-mutation');
		}

		// Confirmed rejections: server refused the request before applying changes (#954).
		function isConfirmedFailureStatus(status) {
			return (
				status === 400 ||
				status === 403 ||
				status === 409 ||
				status === 422 ||
				status === 429
			);
		}

		// Statuses where Core can intentionally return a scoped HTMX error fragment.
		function isScopedFailureStatus(status) {
			return (
				status === 400 ||
				status === 403 ||
				status === 409 ||
				status === 422 ||
				status === 500
			);
		}

		// Any transport failure, timeout, swap/target error, or non-confirmed status (5xx, 401, 404)
		// leaves the server outcome uncertain — never advise a blind retry (#954).
		function isUnconfirmedOutcome(eventName, status) {
			return (
				eventName !== 'htmx:responseError' ||
				!isConfirmedFailureStatus(status)
			);
		}

		function fallbackFailureCopy(unconfirmed) {
			return unconfirmed
				? wp.i18n.__(
						"Booster didn't get a reply, so this may have finished. Reload the page to check.",
						'ran-booster'
					)
				: wp.i18n.__(
						'We could not complete that request. Please try again.',
						'ran-booster'
					);
		}

		// Only swap a failure response when the server emitted a Core-rendered fragment;
		// bare HTTP 500 / WP critical error pages must not blank the Booster content area.
		function canSwapScopedFailure(form, event) {
			if (form?.hasAttribute?.('data-ran-booster-source-choice')) {
				return false;
			}
			const xhr = event.detail?.xhr;
			if (xhr?.getResponseHeader?.('HX-Retarget')) {
				return true;
			}
			const html =
				typeof xhr?.responseText === 'string' ? xhr.responseText : '';
			if (!html) {
				return false;
			}
			if (
				html.includes('data-ran-booster-admin-mutation-error') ||
				html.includes('data-ran-booster-credential-result') ||
				html.includes('data-ran-booster-package-form-validation-failed')
			) {
				return true;
			}
			const targetId = event.detail?.target?.id || '';
			return Boolean(
				targetId &&
				(html.includes(`id="${targetId}"`) ||
					html.includes(`id='${targetId}'`))
			);
		}

		function packageRowIdentifier(form, row) {
			const rowInput = row?.querySelector?.(
				'input[name="ran_booster[identifiers][]"]'
			);
			const elements = (form.form || form).elements;
			return (
				rowInput?.value ||
				elements?.namedItem?.('expected_identifier')?.value ||
				elements?.namedItem?.('ran_booster[file]')?.value ||
				elements?.namedItem?.('ran_booster[stylesheet]')?.value ||
				''
			);
		}

		function packageActionName(form) {
			const elements = (form.form || form).elements;
			return (
				elements?.namedItem?.('action')?.value ||
				elements?.namedItem?.('ran_booster[action]')?.value ||
				''
			);
		}

		function isFocusableControl(element) {
			return Boolean(
				element &&
				!element.disabled &&
				element.getAttribute?.('aria-disabled') !== 'true' &&
				typeof element.focus === 'function'
			);
		}

		function captureFocusTarget(form) {
			const doc = form.ownerDocument || document;
			const active = doc?.activeElement || null;
			if (form.matches?.('[data-ran-booster-package-settings-save]')) {
				return {
					focusId: active?.id || null,
					rowFocus: null,
				};
			}
			const withinForm = Boolean(
				active &&
				active !== doc.body &&
				(active === form || form.contains?.(active))
			);
			if (!withinForm) {
				return { focusId: null, rowFocus: null };
			}
			if (active.id) {
				return { focusId: active.id, rowFocus: null };
			}
			const row = form.closest?.('.ran-booster-package-row--primary');
			const identifier = packageRowIdentifier(form, row);
			if (!identifier) {
				return { focusId: null, rowFocus: null };
			}
			const actionGroup = row?.querySelector?.(
				'.ran-booster-package-row__action-group'
			);
			const groupForms = actionGroup?.querySelectorAll
				? Array.from(actionGroup.querySelectorAll('form'))
				: [];
			return {
				focusId: null,
				rowFocus: {
					identifier,
					actionName: packageActionName(form),
					formAction: form.getAttribute?.('action') || '',
					actionIndex: groupForms.indexOf(form),
				},
			};
		}

		function resolveRestoredFocusTarget(state, doc) {
			if (state.focusId) {
				const byId =
					doc.getElementById?.(state.focusId) ||
					document.getElementById?.(state.focusId);
				if (isFocusableControl(byId)) {
					return byId;
				}
			}
			const rowFocus = state.rowFocus;
			if (!rowFocus?.identifier) {
				return null;
			}
			const root = doc.querySelectorAll ? doc : document;
			const rows = Array.from(
				root.querySelectorAll?.('.ran-booster-package-row--primary') ||
					[]
			);
			const matchedRow = rows.find(
				(row) =>
					row.querySelector?.(
						'input[name="ran_booster[identifiers][]"]'
					)?.value === rowFocus.identifier
			);
			const forms = matchedRow
				? Array.from(
						matchedRow.querySelectorAll?.(
							'.ran-booster-package-row__action-group form, form[data-ran-booster-package-mutation]'
						) || []
					)
				: Array.from(
						root.querySelectorAll?.(
							'form[data-ran-booster-package-mutation]'
						) || []
					).filter(
						(candidate) =>
							packageRowIdentifier(candidate, null) ===
							rowFocus.identifier
					);
			let matchedForm = forms.find(
				(candidate) =>
					rowFocus.actionName &&
					packageActionName(candidate) === rowFocus.actionName
			);
			if (
				!matchedForm &&
				rowFocus.actionIndex >= 0 &&
				forms[rowFocus.actionIndex] &&
				(!rowFocus.formAction ||
					(forms[rowFocus.actionIndex].getAttribute?.('action') ||
						'') === rowFocus.formAction)
			) {
				matchedForm = forms[rowFocus.actionIndex];
			}
			const matchedButton = matchedForm?.querySelector?.(
				'button[type="submit"], [type="submit"]'
			);
			if (isFocusableControl(matchedButton)) {
				return matchedButton;
			}
			if (matchedRow) {
				const fallbackControls = Array.from(
					matchedRow.querySelectorAll?.(
						'.ran-booster-package-row__action-group a[href], .ran-booster-package-row__action-group button'
					) || []
				);
				const fallback = fallbackControls.find(isFocusableControl);
				if (fallback) {
					return fallback;
				}
			}
			return null;
		}

		function captureInteractionState(form, xhr) {
			const { focusId, rowFocus } = captureFocusTarget(form);
			pendingInteractionState = {
				disclosureStates: {
					...Object.fromEntries(
						Array.from(
							document.querySelectorAll(
								'[data-ran-booster-package-disclosure], [data-ran-booster-logging-disclosure]'
							),
							(disclosure) => [disclosure.id, disclosure.open]
						).filter(([id]) => id)
					),
					...(window.ranBoosterUI?.disclosureOpenStates?.() ?? {}),
				},
				form,
				xhr,
				scrollY: window.scrollY,
				focusId,
				rowFocus,
				awaitingFollowUp: false,
				followUpPath: null,
			};
			if (window.ranBoosterUI) {
				window.ranBoosterUI.rememberedDisclosureStates =
					pendingInteractionState.disclosureStates;
			}
		}

		function releaseOverflowAnchor(state) {
			if (!state?.overflowAnchorHeld) {
				return;
			}
			state.overflowAnchorHeld = false;
			if (document.documentElement?.style) {
				document.documentElement.style.overflowAnchor =
					state.previousOverflowAnchor;
			}
		}

		function holdOverflowAnchor(xhr) {
			const state = pendingInteractionState;
			if (
				!state ||
				state.overflowAnchorHeld ||
				(state.xhr && xhr && state.xhr !== xhr) ||
				!document.documentElement?.style
			) {
				return;
			}
			state.previousOverflowAnchor =
				document.documentElement.style.overflowAnchor || '';
			state.overflowAnchorHeld = true;
			document.documentElement.style.overflowAnchor = 'none';
		}

		function clearPendingInteractionState(state = pendingInteractionState) {
			if (!state) {
				return;
			}
			state.detachSettleListener?.();
			state.detachSettleListener = null;
			state.settlingTarget = null;
			state.awaitingFollowUp = false;
			state.followUpPath = null;
			state.form = null;
			state.xhr = null;
			releaseOverflowAnchor(state);
			if (pendingInteractionState === state) {
				pendingInteractionState = null;
				if (window.ranBoosterUI) {
					window.ranBoosterUI.rememberedDisclosureStates = undefined;
				}
			}
		}

		function releaseSettlingInteractionOnCleanup(element) {
			const settlingTarget = pendingInteractionState?.settlingTarget;
			if (
				pendingInteractionState?.awaitingSettle &&
				settlingTarget &&
				(element === settlingTarget ||
					element?.contains?.(settlingTarget))
			) {
				const settlingXhr = pendingInteractionState.xhr;
				clearPendingInteractionState(pendingInteractionState);
				releaseRequestRecord(settlingXhr);
			}
		}

		function restoreInteractionState(complete = false) {
			const state = pendingInteractionState;
			if (!state) {
				return;
			}

			Array.from(
				document.querySelectorAll(
					'[data-ran-booster-package-disclosure], [data-ran-booster-logging-disclosure]'
				)
			).forEach(function (disclosure) {
				if (disclosure.hasAttribute?.('data-ran-booster-force-open')) {
					disclosure.open = true;
					if (
						window.ranBoosterUI?.rememberedDisclosureStates &&
						disclosure.id
					) {
						window.ranBoosterUI.rememberedDisclosureStates[
							disclosure.id
						] = true;
					}
					return;
				}
				const open = state.disclosureStates?.[disclosure.id];
				if (typeof open === 'boolean') {
					disclosure.open = open;
				}
			});
			if (!complete) {
				if (
					typeof state.scrollY === 'number' &&
					window.scrollY !== state.scrollY
				) {
					window.scrollTo(0, state.scrollY);
				}
				return;
			}

			pendingInteractionState = null;
			state.detachSettleListener?.();
			state.detachSettleListener = null;
			state.settlingTarget = null;
			const doc = state.form?.ownerDocument || document;
			if (!doc?.activeElement || doc.activeElement === doc.body) {
				resolveRestoredFocusTarget(state, doc)?.focus?.({
					preventScroll: true,
				});
			}
			state.form = null;
			state.xhr = null;
			if (window.ranBoosterUI) {
				window.ranBoosterUI.rememberedDisclosureStates = undefined;
			}
			if (typeof state.scrollY === 'number') {
				if (window.scrollY !== state.scrollY) {
					window.scrollTo(0, state.scrollY);
				}
				window.requestAnimationFrame(function () {
					if (window.scrollY !== state.scrollY) {
						window.scrollTo(0, state.scrollY);
					}
					releaseOverflowAnchor(state);
				});
			} else {
				releaseOverflowAnchor(state);
			}
		}

		function clearLockOwner() {
			document.getElementById('ran-booster-updater-lock-owner')?.remove();
		}

		function errorRegion(form) {
			const target = form.dataset?.ranBoosterErrorTarget || '';
			if (/^#[A-Za-z][A-Za-z0-9_-]*$/.test(target)) {
				return document.getElementById(target.slice(1));
			}

			if (!isPackageMutation(form)) {
				return null;
			}

			return (
				document.querySelector(
					'.ran-booster-admin .notice-error:not([data-ran-booster-provider-storage-notice]):not([data-ran-booster-assistance-site-notice]), .ran-booster-admin .error:not([data-ran-booster-provider-storage-notice]):not([data-ran-booster-assistance-site-notice])'
				) ||
				document.getElementById('ran-booster-package-mutation-error')
			);
		}

		function setBusy(form, xhr) {
			if (form.getAttribute('aria-busy') === 'true') {
				return;
			}

			const submitter =
				submitters.get(form) ||
				(form.matches?.('a, button')
					? form
					: form.querySelector?.('[type="submit"]:not([disabled])'));
			if (!submitter) {
				return;
			}
			// A switch panel shows this submitter's progress itself and keeps it
			// enabled, so it holds keyboard focus; repeat presses are ignored there.
			const formHeld =
				form.getAttribute?.('data-ran-booster-progress-held') === '1';
			const held =
				formHeld ||
				Boolean(
					submitter.hasAttribute?.('data-ran-booster-progress-held')
				);
			if (formHeld) {
				busyStates.set(form, {
					xhr,
					controls: [],
					submitter,
					held: true,
					formHeld: true,
					submitterAriaBusy: null,
					savedLabel: null,
				});
				form.setAttribute('aria-busy', 'true');
				return;
			}

			const switchScope = [
				'hide_github',
				'self_update_discovery',
				'branch_sources',
				'deployment_failure_emails',
			].includes(form.dataset?.ranBoosterSettingsScope);
			const controls = Array.from(
				new Set([
					...Array.from(
						form.elements ||
							(form.hasAttribute?.(
								'data-ran-booster-package-settings-save'
							)
								? form.form?.elements || []
								: [])
					),
					...(submitter === form ? [submitter] : [form, submitter]),
				])
			)
				.filter(
					(control) =>
						!(held && control === submitter) &&
						!(
							form.dataset?.ranBoosterSettingsScope &&
							(control.matches?.(
								'input[role="switch"], fieldset'
							) ||
								(switchScope &&
									control.closest?.(
										'[data-ran-booster-ui-switch="general-preference"][data-ran-booster-ui-mounted] > [data-ran-booster-ui-switch-mount]'
									)))
						)
				)
				.map(function (control) {
					return {
						ariaDisabled: control.getAttribute?.('aria-disabled'),
						disabled: control.disabled === true,
						control,
					};
				});
			busyStates.set(form, {
				xhr,
				controls,
				submitter,
				held,
				submitterAriaBusy: submitter.getAttribute('aria-busy'),
				// Only submitters carrying data-ran-booster-busy-label opt in.
				savedLabel: switchScope ? null : showBusyLabel(form, submitter),
			});
			form.setAttribute('aria-busy', 'true');
			if (!switchScope) {
				form.classList.add('ran-booster-enhanced-mutation-is-busy');
			}
			controls.forEach(function (state) {
				state.control.disabled = true;
				state.control.setAttribute?.('aria-disabled', 'true');
				if (!state.disabled) {
					state.control.setAttribute?.(
						'data-ran-booster-busy-disabled',
						'1'
					);
				}
			});
			if (held) {
				return;
			}
			submitter.setAttribute('aria-busy', 'true');
			if (!switchScope) {
				submitter.classList.add(
					'ran-booster-enhanced-mutation__submitter--busy'
				);
				if (!form.hasAttribute?.('data-ran-booster-source-choice')) {
					submitter.classList.add('ran-booster-update-is-active');
				}
			}
		}

		// Handle HX-Redirect on package settings saves (clear dirty leave guard) and
		// track HX-Location follow-up GETs for list-row scroll/focus preservation.
		function handleBeforeOnLoad(event) {
			const xhr = event.detail?.xhr;
			if (
				event.defaultPrevented ||
				!xhr ||
				xhr.status < 200 ||
				xhr.status >= 300
			) {
				return;
			}
			const form = requestForm(event);
			const redirectUrl = xhr.getResponseHeader?.('HX-Redirect');
			if (redirectUrl) {
				redirectingXhrs.add(xhr);
				if (
					form?.hasAttribute?.(
						'data-ran-booster-package-settings-save'
					) &&
					typeof document.dispatchEvent === 'function' &&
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
			const location = xhr.getResponseHeader?.('HX-Location');
			if (!location) {
				return;
			}
			const parsedLocation = parseHxLocation(location);
			const locationPath = parsedLocation?.path || location;
			if (
				pendingInteractionState &&
				pendingInteractionState.xhr === xhr &&
				!hxLocationScrollsToTop(parsedLocation) &&
				sameScreen(window.location.href, locationPath)
			) {
				pendingInteractionState.awaitingFollowUp = true;
				pendingInteractionState.followUpPath = locationPath;
			}
		}

		function samePage(first, second) {
			try {
				const a = new URL(first, window.location.href);
				const b = new URL(second, window.location.href);
				return a.pathname === b.pathname && a.search === b.search;
			} catch {
				return false;
			}
		}

		function sameScreen(first, second) {
			try {
				const a = new URL(first, window.location.href);
				const b = new URL(second, window.location.href);
				return (
					a.origin === b.origin &&
					a.pathname === b.pathname &&
					a.searchParams.get('page') === b.searchParams.get('page') &&
					a.searchParams.get('tab') === b.searchParams.get('tab') &&
					a.searchParams.get('package') ===
						b.searchParams.get('package')
				);
			} catch {
				return false;
			}
		}

		function captureFollowUp(event) {
			const requestPath = event.detail?.pathInfo?.requestPath;
			const followUpXhr = event.detail?.xhr;
			if (
				followUpXhr &&
				!requestForm(event) &&
				pendingInteractionState?.awaitingFollowUp &&
				requestPath &&
				samePage(requestPath, pendingInteractionState.followUpPath)
			) {
				pendingInteractionState.xhr = followUpXhr;
				pendingInteractionState.awaitingFollowUp = false;
				pendingInteractionState.followUpPath = null;
			}
		}

		function resetBusy(form, xhr) {
			const state = busyStates.get(form);
			if (state?.xhr && state.xhr !== xhr) {
				return;
			}
			const stillFormHeld =
				form.getAttribute?.('data-ran-booster-progress-held') === '1';
			if (state) {
				state.controls.forEach(function (controlState) {
					controlState.control.disabled = controlState.disabled;
					if (!controlState.disabled) {
						controlState.control.removeAttribute?.(
							'data-ran-booster-busy-disabled'
						);
					}
					if (controlState.ariaDisabled === null) {
						controlState.control.removeAttribute?.('aria-disabled');
					} else {
						controlState.control.setAttribute?.(
							'aria-disabled',
							controlState.ariaDisabled
						);
					}
				});
				const submitter = state.submitter;
				if (!state.held) {
					if (state.submitterAriaBusy === null) {
						submitter.removeAttribute('aria-busy');
					} else {
						submitter.setAttribute(
							'aria-busy',
							state.submitterAriaBusy
						);
					}
					submitter.classList.remove(
						'ran-booster-enhanced-mutation__submitter--busy'
					);
					submitter.classList.remove('ran-booster-update-is-active');
					restoreBusyLabel(form, submitter, state.savedLabel);
				}
				busyStates.delete(form);
			}

			if (stillFormHeld) {
				return;
			}
			form.removeAttribute('aria-busy');
			form.classList.remove('ran-booster-enhanced-mutation-is-busy');
			if (
				typeof document.dispatchEvent === 'function' &&
				typeof window.CustomEvent === 'function'
			) {
				document.dispatchEvent(
					new window.CustomEvent(
						'ran-booster:enhanced-mutation-idle',
						{
							detail: { target: form },
						}
					)
				);
			}
		}

		// A credential result fills its own table row, shown only while a result Notice is visible.
		function syncCredentialResultRow(region) {
			const row = region?.closest?.(
				'.ran-booster-provider-management-table__result'
			);
			if (row) {
				const notice = region.querySelector?.(
					'[data-ran-booster-ui-notice]'
				);
				const hasNotice = !region.hidden && !!notice && !notice.hidden;
				row.hidden = !hasNotice;
				if (hasNotice && notice.hasAttribute('data-feedback-key')) {
					window.ranBoosterFeedback?.consume?.();
				}
			}
		}

		function clearInlineFieldErrors(form) {
			form?.querySelectorAll?.('[data-error-target]')?.forEach(
				(control) => {
					control.removeAttribute?.('aria-invalid');
					const targetId =
						control.getAttribute?.('data-error-target') || '';
					if (!targetId) {
						return;
					}
					const indicator =
						(form.ownerDocument || document)?.getElementById?.(
							targetId
						) || null;
					const remaining = (
						control.getAttribute?.('aria-describedby') || ''
					)
						.split(/\s+/)
						.filter((token) => token && token !== targetId);
					if (remaining.length) {
						control.setAttribute?.(
							'aria-describedby',
							remaining.join(' ')
						);
					} else {
						control.removeAttribute?.('aria-describedby');
					}
					if (indicator) {
						const text = indicator.querySelector?.('span');
						if (text) {
							text.textContent = '';
						} else {
							indicator.textContent = '';
						}
						indicator.hidden = true;
					}
				}
			);
		}

		function applyInlineFieldError(form, region, message) {
			const errorField =
				region?.getAttribute?.('data-ran-booster-error-field') || '';
			if (!errorField || !form) {
				return false;
			}
			const indicator = Array.from(
				form.querySelectorAll?.('[data-ran-booster-field-error]') || []
			).find(
				(candidate) =>
					candidate.getAttribute?.('data-ran-booster-field-error') ===
					errorField
			);
			const indicatorId = indicator?.id || '';
			if (!indicator || !indicatorId) {
				return false;
			}
			const control = Array.from(
				form.querySelectorAll?.('[data-error-target]') || []
			).find(
				(candidate) =>
					!candidate.disabled &&
					candidate.getAttribute?.('data-error-target') ===
						indicatorId
			);
			if (!control) {
				return false;
			}
			clearInlineFieldErrors(form);
			const text = indicator.querySelector?.('span');
			if (text) {
				text.textContent = message;
			} else {
				indicator.textContent = message;
			}
			indicator.hidden = false;
			control.setAttribute?.('aria-invalid', 'true');
			const existing = (control.getAttribute?.('aria-describedby') || '')
				.split(/\s+/)
				.filter(Boolean);
			if (!existing.includes(indicatorId)) {
				control.setAttribute?.(
					'aria-describedby',
					[indicatorId, ...existing].join(' ')
				);
			}
			region.hidden = true;
			region.removeAttribute?.('role');
			if (form.getAttribute?.('aria-describedby') === region.id) {
				form.removeAttribute?.('aria-describedby');
			}
			window.ranBoosterAnnounce?.(message, 'assertive');
			if (pendingInteractionState) {
				pendingInteractionState.scrollY = null;
			}
			control.focus?.({ preventScroll: true });
			control.scrollIntoView?.({ block: 'nearest' });
			return true;
		}

		function focusError(
			form,
			fallbackMessage,
			region = errorRegion(form),
			fallbackIntent = 'error'
		) {
			if (!region) {
				return;
			}

			const isCredential = form.hasAttribute(
				'data-ran-booster-credential-validation'
			);
			const isBranchNotice =
				form.dataset.ranBoosterErrorTarget ===
					'#ran-booster-repository-branch-check-error' &&
				region.hasAttribute?.('data-ran-booster-ui-notice');
			const credentialResult = isCredential
				? region.querySelector?.('[data-ran-booster-credential-result]')
				: null;
			const message = (
				fallbackMessage ||
				(credentialResult
					? credentialResult.textContent
					: renderedFailureMessage(region))
			).trim();
			if (!message) {
				region.hidden = true;
				if (isCredential) {
					syncCredentialResultRow(region);
				}
				return;
			}
			if (fallbackMessage) {
				if (isBranchNotice) {
					window.ranBoosterNotice.setIntent(region, fallbackIntent);
				}
				if (credentialResult) {
					credentialResult.textContent = message;
					credentialResult.className =
						'ran-booster-credential-health__error';
					credentialResult.hidden = false;
				} else {
					const primary = region.querySelector?.(
						'[data-ran-booster-ui-notice-primary]'
					);
					if (primary) {
						if (isBranchNotice && primary.childElementCount) {
							const retained = document.createElement('div');
							retained.hidden = true;
							retained.setAttribute(
								'data-ran-booster-ui-notice-detail',
								''
							);
							retained.append(...primary.childNodes);
							primary.parentElement.append(retained);
						}
						primary.textContent = message;
						const actions = region.querySelector?.(
							'[data-ran-booster-ui-notice-actions]'
						);
						if (actions) {
							actions.replaceChildren?.();
							actions.hidden = true;
						}
						region
							.querySelectorAll(
								'[data-ran-booster-ui-notice-detail]'
							)
							.forEach((detail) => {
								detail.hidden = true;
								detail.setAttribute('hx-disable', '');
								// HTMX cleans disabled subtrees without initializing them.
								window.htmx?.process?.(detail);
							});
						region
							.querySelectorAll(
								'[data-ran-booster-ui-notice-request-field]'
							)
							.forEach((field) => {
								field.textContent = '';
							});
					} else if (
						!region.hasAttribute?.('data-ran-booster-ui-notice')
					) {
						region.textContent = message;
					}
				}
			}
			region.hidden = false;
			if (isCredential) {
				const notice = credentialResult?.closest?.(
					'[data-ran-booster-ui-notice]'
				);
				if (notice) {
					window.ranBoosterNotice.setIntent(
						notice,
						fallbackMessage ? fallbackIntent : 'error'
					);
					notice.hidden = false;
				}
				syncCredentialResultRow(region);
				region.removeAttribute?.('role');
				if (pendingInteractionState) {
					pendingInteractionState.scrollY = null;
				}
				region.focus?.({ preventScroll: true });
				// Scroll-margin keeps the failure clear of the sticky Admin Shell.
				region.scrollIntoView?.({ block: 'nearest' });
				window.ranBoosterAnnounce(
					message,
					fallbackMessage && fallbackIntent === 'warning'
						? 'polite'
						: 'assertive',
					notice
				);
				return;
			}
			if (
				!fallbackMessage &&
				applyInlineFieldError(form, region, message)
			) {
				return;
			}
			if (!region.hasAttribute('tabindex')) {
				region.setAttribute('tabindex', '-1');
			}
			const politeness =
				region.getAttribute?.('data-ran-booster-ui-notice-intent') ===
				'warning'
					? 'polite'
					: 'assertive';
			window.ranBoosterAnnounce(message, politeness, region);
			const focus = () => {
				if (
					region.isConnected !== false &&
					renderedFailureMessage(region) === message
				) {
					if (pendingInteractionState) {
						pendingInteractionState.scrollY = null;
					}
					region.focus?.({ preventScroll: true });
					region.scrollIntoView?.({ block: 'nearest' });
				}
			};
			if (isBranchNotice) {
				// Intent changes can queue a second initialization after restore.
				queueMicrotask(() => queueMicrotask(focus));
			} else {
				focus();
			}
		}

		function renderedFailureNotice(scope, allowGeneric) {
			const selectors = ['.notice-error, .error'];
			if (allowGeneric) {
				selectors.push('.notice-warning[data-feedback-key]');
			}
			return selectors
				.flatMap((selector) => [
					...(scope?.matches?.(selector) ? [scope] : []),
					...Array.from(scope?.querySelectorAll?.(selector) || []),
				])
				.find(function (candidate) {
					return (
						(candidate.hasAttribute?.(
							'data-ran-booster-repository-branch-check'
						) ||
							candidate.hasAttribute?.(
								'data-ran-booster-admin-mutation-error'
							) ||
							candidate.closest?.('.ran-booster-admin')) &&
						!candidate.hasAttribute?.(
							'data-ran-booster-provider-storage-notice'
						) &&
						!candidate.hasAttribute?.(
							'data-ran-booster-assistance-site-notice'
						) &&
						candidate.hidden !== true &&
						renderedFailureMessage(candidate) !== ''
					);
				});
		}

		// The shown error keeps a coded failure's closed key, so the feedback host points at it (#755 R4).
		function pointToFailure(region, notice) {
			if (!region) {
				return;
			}
			const key = notice?.getAttribute?.('data-feedback-key') || '';
			// The region is reused: clearing the taken mark retires an earlier
			// failure's pointer and lets the host take this one.
			region.removeAttribute('data-ran-booster-feedback-taken');
			if (region.hidden || !/^[a-z0-9_]{1,64}$/.test(key)) {
				region.removeAttribute('data-feedback-key');
			} else {
				region.setAttribute('data-feedback-key', key);
			}
			window.ranBoosterFeedback?.consume?.();
		}

		function renderedFailureMessage(notice) {
			if (!notice) {
				return '';
			}

			const primary =
				notice.querySelector?.(
					'[data-ran-booster-ui-notice-primary]'
				) || notice.querySelector?.('p');
			return (
				primary ? primary.textContent : notice.textContent || ''
			).trim();
		}

		function focusRenderedFailure(form, scope, allowGeneric) {
			const notice = renderedFailureNotice(scope, allowGeneric);
			if (!notice) {
				return false;
			}
			focusError(form, undefined, notice);
			return true;
		}

		function cleanPackageResultUrl() {
			const confirmed = document.querySelector(
				'#wpbody-content [data-ran-booster-confirmed-package-result]'
			);
			if (confirmed) {
				window.ranBoosterFeedback?.cleanResultUrl();
			}
			return !!confirmed;
		}

		document.addEventListener(
			'submit',
			function (event) {
				if (
					event.target.id === 'ran-booster-package-edit-form' &&
					document
						.getElementById('ran-booster-package-settings-save')
						?.getAttribute('aria-busy') === 'true'
				) {
					event.preventDefault();
					return;
				}
				const form = enhancedFormFrom(event.target);
				if (form && event.submitter) {
					submitters.set(form, event.submitter);
				}
			},
			true
		);

		document.addEventListener('click', function (event) {
			const submitter = enhancedFormFrom(event.target);
			if (
				window.htmx &&
				submitter?.matches?.('[type="submit"][form][hx-post]')
			) {
				event.preventDefault();
			}
		});

		document.addEventListener(
			'ran-booster:package-save-submitter',
			function (event) {
				const target = enhancedFormFrom(event.detail?.target);
				if (
					!target?.matches?.(
						'[data-ran-booster-package-settings-save]'
					)
				) {
					return;
				}
				if (event.detail?.submitter) {
					submitters.set(target, event.detail.submitter);
				} else {
					submitters.delete(target);
				}
			}
		);

		document.addEventListener('htmx:beforeRequest', function (event) {
			if (event.defaultPrevented) {
				return;
			}
			const form = requestForm(event);
			if (!form) {
				return;
			}
			if (form.getAttribute('aria-busy') === 'true') {
				event.preventDefault();
				return;
			}

			let previousSourceRequest = sourceRequest;
			const previousSourceProgressVisible = sourceProgressVisible;
			if (form.hasAttribute?.('data-ran-booster-source-choice')) {
				if (
					document
						.getElementById('ran-booster-package-settings-save')
						?.getAttribute?.('aria-busy') === 'true'
				) {
					event.preventDefault();
					return;
				}
				sourceRequest = event.detail.xhr;
				showSourceProgress(true);
			}
			const xhr = event.detail?.xhr;
			const seq = ++nextRequestSeq;
			if (xhr) {
				requestSeqs.set(xhr, seq);
			}
			let rollbackErrorRegion = errorRegion(form);
			const previousErrorRegionSeq =
				getErrorRegionSeq(rollbackErrorRegion);
			setErrorRegionSeq(rollbackErrorRegion, seq);
			let previousInteractionState = pendingInteractionState;
			const target = event.detail?.target;
			let previousTargetRecord = target
				? requests.get(target)
				: undefined;
			const captured = captureRequest(event, form);
			if (!form.dataset?.ranBoosterSettingsScope) {
				captureInteractionState(form, event.detail.xhr);
			}
			setBusy(form, event.detail.xhr);
			const rollbackKey = xhr || form;
			let settled = false;
			const clearPending = function () {
				previousTargetRecord = undefined;
				previousSourceRequest = undefined;
				previousInteractionState = undefined;
				rollbackErrorRegion = undefined;
				if (pendingBeforeRequestRollbacks.get(rollbackKey) === entry) {
					pendingBeforeRequestRollbacks.delete(rollbackKey);
				}
			};
			const entry = {
				commit() {
					if (settled) {
						return;
					}
					settled = true;
					clearPending();
				},
				rollback() {
					if (settled) {
						return;
					}
					settled = true;
					const priorTargetRecord = previousTargetRecord;
					const priorSourceRequest = previousSourceRequest;
					const priorSourceProgressVisible =
						previousSourceProgressVisible;
					const priorInteractionState = previousInteractionState;
					const priorErrorRegion = rollbackErrorRegion;
					clearPending();
					if (xhr) {
						requestSeqs.delete(xhr);
					}
					if (
						priorErrorRegion &&
						getErrorRegionSeq(priorErrorRegion) === seq
					) {
						setErrorRegionSeq(
							priorErrorRegion,
							previousErrorRegionSeq
						);
					}
					if (captured) {
						captured.cleanup();
						if (requests.get(xhr) === captured.record) {
							requests.delete(xhr);
						}
						if (
							target &&
							requests.get(target) === captured.record
						) {
							if (priorTargetRecord) {
								requests.set(target, priorTargetRecord);
							} else {
								requests.delete(target);
							}
						}
						if (
							captured.packageType &&
							priorSourceRequest &&
							!sourceRequest
						) {
							sourceRequest = priorSourceRequest;
							showSourceProgress(priorSourceProgressVisible);
						}
					}
					if (
						pendingInteractionState &&
						pendingInteractionState.form === form &&
						(!xhr || pendingInteractionState.xhr === xhr)
					) {
						releaseOverflowAnchor(pendingInteractionState);
						pendingInteractionState = priorInteractionState;
						if (window.ranBoosterUI) {
							window.ranBoosterUI.rememberedDisclosureStates =
								priorInteractionState?.disclosureStates;
						}
					}
					if (
						form.hasAttribute?.('data-ran-booster-source-choice') &&
						sourceRequest === xhr
					) {
						sourceRequest = priorSourceRequest;
						showSourceProgress(priorSourceProgressVisible);
					}
					resetBusy(form, xhr);
				},
			};
			pendingBeforeRequestRollbacks.set(rollbackKey, entry);
			queueMicrotask(function () {
				if (
					event.defaultPrevented ||
					(window.htmx &&
						typeof xhr?.send === 'function' &&
						pendingBeforeRequestRollbacks.get(rollbackKey) ===
							entry)
				) {
					entry.rollback();
				}
			});
		});

		document.addEventListener('htmx:before-request', function (event) {
			const rollbackKey = event.detail?.xhr || requestForm(event);
			if (!rollbackKey) {
				return;
			}
			const entry = pendingBeforeRequestRollbacks.get(rollbackKey);
			if (!entry) {
				return;
			}
			if (event.defaultPrevented) {
				entry.rollback();
				return;
			}
			queueMicrotask(function () {
				if (event.defaultPrevented) {
					entry.rollback();
				}
			});
		});

		document.addEventListener(
			'htmx:beforeCleanupElement',
			function (event) {
				const element = event.target;
				if (
					element?.matches?.(
						'[data-ran-booster-credential-validation]'
					)
				) {
					window.htmx?.trigger(element, 'htmx:abort');
				}
				if (typeof releaseSettlingInteractionOnCleanup === 'function') {
					releaseSettlingInteractionOnCleanup(element);
				}
			}
		);

		document.addEventListener('htmx:beforeTransition', function (event) {
			if (requestForm(event)) {
				// The browser's View Transition snapshot occupies the top layer,
				// where feedback cannot remain visible. Keep the existing
				// Core-owned busy feedback without a view transition.
				event.preventDefault();
			}
		});

		function promoteForcedDisclosures(doc) {
			if (!doc?.querySelectorAll) {
				return;
			}
			Array.from(
				doc.querySelectorAll('[data-ran-booster-force-open]')
			).forEach(function (disclosure) {
				if (!disclosure.id) {
					return;
				}
				if (pendingInteractionState?.disclosureStates) {
					pendingInteractionState.disclosureStates[disclosure.id] =
						true;
				}
				if (window.ranBoosterUI?.rememberedDisclosureStates) {
					window.ranBoosterUI.rememberedDisclosureStates[
						disclosure.id
					] = true;
				}
			});
		}

		document.addEventListener('htmx:beforeSwap', function (event) {
			const save = requests.get(event.detail?.xhr);
			if (save?.packageType) {
				const response = new window.DOMParser().parseFromString(
					event.detail.xhr.responseText,
					'text/html'
				);
				const region = response.getElementById(save.target.id);
				const edit = region?.querySelector(
					'#ran-booster-package-edit-form'
				);
				const failed = isScopedFailureStatus(event.detail.xhr.status);
				const samePackage =
					edit?.elements.namedItem('ran_booster[action]')?.value ===
						save.operation &&
					edit.elements.namedItem(save.identifierField)?.value ===
						save.identifier;
				const attempted = edit?.hasAttribute(
					'data-ran-booster-attempted'
				);
				const validationFailed =
					event.detail.xhr.status === 400 &&
					Boolean(
						edit?.hasAttribute?.(
							'data-ran-booster-package-form-validation-failed'
						)
					);
				if (
					samePackage &&
					attempted &&
					(event.detail.xhr.status === 409 || validationFailed) &&
					save.ready &&
					requests.get(save.target) === save
				) {
					// A 409 conflict carries refreshed expected values for a retry;
					// a 400 field-validation failure carries inline ValidityIndicator errors.
					event.detail.shouldSwap = true;
					swappedScopedFailures.add(event.detail.xhr);
					if (validationFailed) {
						save.validationFailed = true;
						if (!isStaleErrorOwner(save.form, event.detail.xhr)) {
							const noticeRegion = errorRegion(save.form);
							if (noticeRegion) {
								noticeRegion.hidden = true;
							}
							clearLockOwner();
						}
					}
					promoteForcedDisclosures(response);
					holdOverflowAnchor(event.detail.xhr);
					return;
				}
				if (failed || !samePackage || attempted) {
					event.detail.shouldSwap = false;
					if (
						pendingInteractionState &&
						(!pendingInteractionState.xhr ||
							pendingInteractionState.xhr === event.detail.xhr)
					) {
						restoreInteractionState(true);
					}
					if (isStaleErrorOwner(save.form, event.detail.xhr)) {
						return;
					}
					const notice = renderedFailureNotice(
						region || response,
						true
					);
					const renderedMsg = renderedFailureMessage(notice);
					const unconfirmed =
						!renderedMsg &&
						!isConfirmedFailureStatus(event.detail.xhr.status);
					const regionTarget = errorRegion(save.form);
					const noticeIsWarning =
						notice?.getAttribute?.(
							'data-ran-booster-ui-notice-intent'
						) === 'warning';
					const intent =
						(notice && noticeIsWarning) || (!notice && unconfirmed)
							? 'warning'
							: 'error';
					if (
						regionTarget?.hasAttribute?.(
							'data-ran-booster-ui-notice'
						)
					) {
						window.ranBoosterNotice?.setIntent?.(
							regionTarget,
							intent
						);
					}
					focusError(
						save.form,
						renderedMsg || fallbackFailureCopy(unconfirmed),
						regionTarget,
						intent
					);
					swappedScopedFailures.add(event.detail.xhr);
					pointToFailure(regionTarget, notice);
					// A lock refusal names its Booster owner beside the error; any other failure clears it.
					clearLockOwner();
					const owner =
						samePackage && attempted
							? region.querySelector(
									'#ran-booster-updater-lock-owner'
								)
							: null;
					if (owner) {
						errorRegion(save.form)?.after(owner);
					}
					return;
				}
				promoteForcedDisclosures(response);
				holdOverflowAnchor(event.detail.xhr);
				return;
			}
			const form = requestForm(event);
			if (form && isScopedFailureStatus(event.detail?.xhr?.status)) {
				const allowed = canSwapScopedFailure(form, event);
				event.detail.shouldSwap = allowed;
				if (allowed && event.detail?.xhr) {
					swappedScopedFailures.add(event.detail.xhr);
				}
			}
			if (event.detail?.shouldSwap !== false) {
				const html = event.detail?.xhr?.responseText;
				if (
					pendingInteractionState &&
					(!pendingInteractionState.xhr ||
						pendingInteractionState.xhr === event.detail?.xhr) &&
					typeof html === 'string' &&
					html.includes('data-ran-booster-force-open') &&
					typeof window.DOMParser === 'function'
				) {
					promoteForcedDisclosures(
						new window.DOMParser().parseFromString(
							html,
							'text/html'
						)
					);
				}
				holdOverflowAnchor(event.detail?.xhr);
			}
		});

		document.addEventListener('htmx:afterSwap', function (event) {
			const general = requests.get(event.detail?.xhr);
			const region = document.getElementById(
				general?.target.id || 'ran-booster-general-region'
			);
			if (
				general?.payload &&
				!general.consumed &&
				region &&
				region !== general.target &&
				(general.general
					? region.hasAttribute('data-ran-booster-general-saved')
					: general.ready &&
						general.xhr.status >= 200 &&
						general.xhr.status < 300 &&
						requests.get(general.target) === general)
			) {
				general.suppress ||= general.form.hasAttribute?.(
					'data-ran-booster-general-unconfirmed'
				);
				armedSuccess = general;
				queueMicrotask(() => {
					if (armedSuccess === general) {
						armedSuccess = null;
					}
				});
			}
			const matchingInteraction =
				pendingInteractionState &&
				(!pendingInteractionState.xhr ||
					pendingInteractionState.xhr === event.detail?.xhr)
					? pendingInteractionState
					: null;
			const form = requestForm(event) || matchingInteraction?.form;
			if (form?.dataset?.ranBoosterSettingsScope) {
				if (general) {
					general.awaitingSettle = true;
				}
				return;
			}
			if (!form || isStaleSourceRequest(event, form)) {
				return;
			}
			if (general) {
				general.awaitingSettle = true;
			}
			if (form.hasAttribute?.('data-ran-booster-credential-validation')) {
				const result = errorRegion(form);
				if (event.target && event.target !== result) {
					// The out-of-band Health label reports its own swap.
					return;
				}
				// Before the success trigger looks for the visible result.
				syncCredentialResultRow(result);
			}
			if (
				pendingInteractionState &&
				(!pendingInteractionState.xhr ||
					pendingInteractionState.xhr === event.detail?.xhr)
			) {
				const state = pendingInteractionState;
				const settlingTarget = event.target;
				const settlingXhr = event.detail?.xhr;
				state.detachSettleListener?.();
				state.awaitingSettle = true;
				state.settlingTarget = settlingTarget || null;
				if (settlingTarget?.addEventListener) {
					const onDetachedSettle = (settleEvent) => {
						if (
							settleEvent.detail?.xhr &&
							settlingXhr &&
							settleEvent.detail.xhr !== settlingXhr
						) {
							return;
						}
						if (
							settlingTarget.isConnected === false &&
							pendingInteractionState === state
						) {
							clearPendingInteractionState(state);
							releaseRequestRecord(settlingXhr);
						}
					};
					settlingTarget.addEventListener(
						'htmx:afterSettle',
						onDetachedSettle,
						{ once: true }
					);
					state.detachSettleListener = () => {
						settlingTarget.removeEventListener?.(
							'htmx:afterSettle',
							onDetachedSettle
						);
					};
				}
				restoreInteractionState();
			}
			const save = requests.get(event.detail?.xhr);
			if (
				save?.validationFailed &&
				save.ready &&
				!save.consumed &&
				requests.get(save.target) === save
			) {
				save.consumed = true;
				const updated =
					document.getElementById(save.target.id) || event.target;
				const firstInvalid = updated?.querySelector?.(
					'[aria-invalid="true"]'
				);
				if (firstInvalid) {
					const disclosureHost = firstInvalid.closest?.(
						'[data-ran-booster-ui-disclosure]'
					);
					const disclosureTrigger =
						disclosureHost?.querySelector?.('[role="button"]');
					if (
						disclosureTrigger?.getAttribute?.('aria-expanded') ===
						'false'
					) {
						disclosureTrigger.click?.();
					}
					const disclosure = firstInvalid.closest?.('details');
					if (disclosure && !disclosure.open) {
						disclosure.open = true;
					}
					const doc = updated.ownerDocument || document;
					const active = doc?.activeElement || null;
					const canClaimFocus =
						!active ||
						active === doc.body ||
						updated.contains?.(active) ||
						active.isConnected === false;
					if (canClaimFocus && isFocusableControl(firstInvalid)) {
						if (pendingInteractionState) {
							pendingInteractionState.scrollY = null;
						}
						firstInvalid.focus({ preventScroll: true });
						firstInvalid.scrollIntoView?.({ block: 'nearest' });
					}
					const summary = updated.querySelector?.(
						'[data-ran-booster-package-error-summary]'
					);
					const firstError = updated.querySelector?.(
						'[data-ran-booster-field-error]:not([hidden])'
					);
					const announcement = summary
						? summary
								.querySelector?.(
									'[data-ran-booster-ui-notice-primary]'
								)
								?.textContent?.trim() || ''
						: firstError?.textContent?.trim() || '';
					if (announcement) {
						window.ranBoosterAnnounce?.(announcement, 'assertive');
					}
				}
				return;
			}

			const success = cleanPackageResultUrl();
			if (success && !isScopedFailureStatus(event.detail?.xhr?.status)) {
				const updated = save && document.getElementById(save.target.id);
				if (
					save?.ready &&
					!save.packageType &&
					save.xhr.status >= 200 &&
					save.xhr.status < 300 &&
					updated &&
					updated !== save.target
				) {
					save.resultRegion = updated;
					save.resultMessage = Array.from(
						updated.querySelectorAll(
							'[data-ran-booster-package-success]:not([data-ran-booster-update-summary])'
						)
					)
						.filter((notice) => {
							const live = notice.closest(
								'[role="status"], [role="alert"], [aria-live]'
							);
							return (
								notice.getClientRects().length > 0 &&
								(!live ||
									live.getAttribute('aria-live') === 'off')
							);
						})
						.map((notice) => notice.textContent.trim())
						.filter(Boolean)
						.join(' ');
				}
				return;
			}

			const scope = event.detail?.elt || event.target;
			const failed = isScopedFailureStatus(event.detail?.xhr?.status);

			if (form && failed) {
				if (
					form.hasAttribute('data-ran-booster-credential-validation')
				) {
					focusError(form);
					return;
				}
				const target = form.dataset.ranBoosterErrorTarget || '';
				const explicit = /^#[A-Za-z][A-Za-z0-9_-]*$/.test(target)
					? document.getElementById(target.slice(1))
					: null;
				if (
					explicit &&
					(scope === explicit || scope?.contains?.(explicit)) &&
					renderedFailureMessage(explicit)
				) {
					focusError(form);
				} else if (
					!focusRenderedFailure(form, scope, true) &&
					explicit
				) {
					const unconfirmed = !isConfirmedFailureStatus(
						event.detail?.xhr?.status
					);
					const intent = unconfirmed ? 'warning' : 'error';
					if (
						explicit.hasAttribute?.(
							'data-ran-booster-admin-mutation-error'
						) &&
						explicit.hasAttribute?.('data-ran-booster-ui-notice')
					) {
						window.ranBoosterNotice?.setIntent?.(explicit, intent);
					}
					focusError(
						form,
						fallbackFailureCopy(unconfirmed),
						explicit,
						intent
					);
				}
				return;
			}

			if (isPackageMutation(form) && errorRegion(form)) {
				focusRenderedFailure(form, scope, false);
			}
		});

		document.addEventListener('htmx:afterSettle', function (event) {
			const matchingInteraction =
				pendingInteractionState &&
				(!pendingInteractionState.xhr ||
					pendingInteractionState.xhr === event.detail?.xhr)
					? pendingInteractionState
					: null;
			const form = requestForm(event) || matchingInteraction?.form;
			if (form?.dataset?.ranBoosterSettingsScope) {
				releaseRequestRecord(event.detail?.xhr);
				return;
			}
			if (form && !isStaleSourceRequest(event, form)) {
				const state = pendingInteractionState;
				const save = requests.get(event.detail?.xhr);
				if (!state?.xhr || state.xhr === event.detail?.xhr) {
					restoreInteractionState(true);
				}
				if (
					form.hasAttribute?.('data-ran-booster-source-choice') &&
					event.detail?.xhr === sourceRequest
				) {
					sourceRequest = null;
				}
				if (
					save?.resultMessage &&
					!save.consumed &&
					requests.get(save.target) === save &&
					document.getElementById(save.target.id) ===
						save.resultRegion
				) {
					save.consumed = true;
					window.ranBoosterAnnounce(save.resultMessage);
				}
				releaseRequestRecord(event.detail?.xhr);
			}
		});

		document.addEventListener(
			'ran-booster:admin-mutation-success',
			function (event) {
				const message =
					event.detail?.message || event.detail?.value?.message;
				if (
					typeof message !== 'string' ||
					!message ||
					armedSuccess?.payload?.message !== message
				) {
					return;
				}
				const confirmed = armedSuccess;
				confirmed.consumed = true;
				armedSuccess = null;
				if (confirmed.suppress) {
					return;
				}
				const region = document.getElementById(confirmed.target.id);
				if (!region || region === confirmed.target) {
					return;
				}
				const returned = confirmed.providerSave
					? Array.from(region.querySelectorAll('form')).filter(
							(form) =>
								form.elements.namedItem('ran_booster[action]')
									?.value === confirmed.operation
						)
					: [];
				const control =
					returned
						.flatMap((form) =>
							Array.from(form.querySelectorAll('[type="submit"]'))
						)
						.find(
							(button) =>
								!button.disabled &&
								button.getClientRects().length > 0
						) ||
					(confirmed.providerSave &&
						region.querySelector(
							'[data-ran-booster-provider-profile-focus]'
						)) ||
					submitters.get(confirmed.form);
				// Every confirmed in-place Core success uses a 1-line Snackbar (#1284).
				if (
					window.ranBoosterFeedback?.show(message, {
						returnControl: control,
					})
				) {
					if (
						confirmed.form?.hasAttribute?.(
							'data-ran-booster-credential-validation'
						)
					) {
						const inlineNotice = region.querySelector?.(
							'[data-ran-booster-ui-notice]'
						);
						if (inlineNotice) {
							inlineNotice.hidden = true;
						}
						syncCredentialResultRow(region);
					}
					return;
				}
				const existing = Array.from(region.querySelectorAll('p')).find(
					(node) =>
						node.getClientRects().length > 0 &&
						node.textContent.trim() === message
				);
				if (!existing) {
					const feedback = document.createElement('p');
					feedback.textContent = message;
					const anchor = region.querySelector?.(
						'[data-ran-booster-success-feedback]'
					);
					if (anchor) {
						feedback.className = 'screen-reader-text';
						anchor.append(feedback);
					} else {
						const result =
							region.tagName === 'TR'
								? region.cells[region.cells.length - 1] ||
									region.insertCell()
								: region;
						result.append(feedback);
					}
				}
				window.ranBoosterAnnounce(message, 'polite', existing);
			}
		);

		document.addEventListener('htmx:beforeOnLoad', handleBeforeOnLoad);
		document.addEventListener('htmx:beforeSend', function (event) {
			const sendXhr = event.detail?.xhr;
			if (sendXhr) {
				pendingBeforeRequestRollbacks.get(sendXhr)?.commit();
			}
			const form = requestForm(event);
			if (form) {
				pendingBeforeRequestRollbacks.get(form)?.commit();
			}
			captureFollowUp(event);
		});
		document.addEventListener('htmx:afterRequest', function (event) {
			const afterXhr = event.detail?.xhr;
			if (afterXhr === sourceRequest && sourceRequest) {
				showSourceProgress(false);
			}
			if (
				pendingInteractionState?.awaitingFollowUp &&
				afterXhr &&
				pendingInteractionState.xhr === afterXhr
			) {
				pendingInteractionState.awaitingFollowUp = false;
				pendingInteractionState.followUpPath = null;
			}
			const form = requestForm(event);
			if (form && !(afterXhr && redirectingXhrs.has(afterXhr))) {
				resetBusy(form, afterXhr);
			}
			const isCurrentSource =
				Boolean(sourceRequest) && afterXhr === sourceRequest;
			const capturedInteraction =
				pendingInteractionState &&
				(!pendingInteractionState.xhr ||
					pendingInteractionState.xhr === afterXhr)
					? pendingInteractionState
					: null;
			const hasTrackedRecord = Boolean(
				afterXhr && requests.has(afterXhr)
			);
			if (
				(isCurrentSource || capturedInteraction || hasTrackedRecord) &&
				!capturedInteraction?.awaitingSettle &&
				!capturedInteraction?.awaitingFollowUp &&
				!(afterXhr && redirectingXhrs.has(afterXhr))
			) {
				queueMicrotask(() => {
					if (afterXhr) {
						releaseTerminalRequestState(afterXhr);
					}
					if (
						capturedInteraction &&
						pendingInteractionState === capturedInteraction &&
						!capturedInteraction.awaitingSettle &&
						!capturedInteraction.awaitingFollowUp
					) {
						clearPendingInteractionState(pendingInteractionState);
					}
				});
			}
		});

		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:swapError',
			'htmx:targetError',
			'htmx:timeout',
		].forEach(function (eventName) {
			document.addEventListener(eventName, function (event) {
				const errorXhr = event.detail?.xhr;
				const form = requestForm(event);
				if (
					!form &&
					pendingInteractionState &&
					((errorXhr && pendingInteractionState.xhr === errorXhr) ||
						(eventName === 'htmx:targetError' &&
							!errorXhr &&
							pendingInteractionState.awaitingFollowUp))
				) {
					clearPendingInteractionState(pendingInteractionState);
				}
				if (form) {
					resetBusy(form, errorXhr);
				}
				if (form && !isStaleSourceRequest(event, form)) {
					if (
						eventName === 'htmx:responseError' &&
						errorXhr &&
						swappedScopedFailures.has(errorXhr)
					) {
						return;
					}

					if (
						form.dataset?.ranBoosterSettingsScope &&
						window.ranBoosterSettingsInitialized
					) {
						releaseRequestRecord(errorXhr);
						return;
					}
					if (
						pendingInteractionState &&
						(errorXhr
							? !pendingInteractionState.xhr ||
								pendingInteractionState.xhr === errorXhr
							: pendingInteractionState.form === form)
					) {
						releaseOverflowAnchor(pendingInteractionState);
						pendingInteractionState = null;
						if (window.ranBoosterUI) {
							window.ranBoosterUI.rememberedDisclosureStates =
								undefined;
						}
					}
					if (!isStaleErrorOwner(form, errorXhr)) {
						if (
							isPackageMutation(form) ||
							form.hasAttribute?.(
								'data-ran-booster-source-choice'
							) ||
							errorRegion(form)?.id ===
								'ran-booster-package-mutation-error'
						) {
							// This failure names no lock owner, so an earlier refusal's notice goes.
							clearLockOwner();
						}
						const region = errorRegion(form);
						const unconfirmed = isUnconfirmedOutcome(
							eventName,
							errorXhr?.status
						);
						const intent = unconfirmed ? 'warning' : 'error';
						if (
							region?.hasAttribute?.(
								'data-ran-booster-admin-mutation-error'
							) &&
							region.hasAttribute?.('data-ran-booster-ui-notice')
						) {
							window.ranBoosterNotice?.setIntent?.(
								region,
								intent
							);
						}
						focusError(
							form,
							fallbackFailureCopy(unconfirmed),
							region,
							intent
						);
						// The generic sentence replaced any coded failure shown there.
						if (
							region?.hasAttribute?.(
								'data-ran-booster-admin-mutation-error'
							)
						) {
							pointToFailure(region, null);
						}
					}
					if (
						form.hasAttribute?.('data-ran-booster-source-choice') &&
						errorXhr === sourceRequest
					) {
						sourceRequest = null;
						showSourceProgress(false);
					}
				}
				if (
					eventName !== 'htmx:responseError' ||
					!errorXhr ||
					!swappedScopedFailures.has(errorXhr)
				) {
					releaseRequestRecord(errorXhr);
				}
			});
		});

		document.addEventListener('htmx:sendAbort', function (event) {
			const abortedXhr = event.detail?.xhr;
			if (abortedXhr === sourceRequest && sourceRequest) {
				sourceRequest = null;
				showSourceProgress(false);
			}
			if (
				pendingInteractionState &&
				(!pendingInteractionState.xhr ||
					pendingInteractionState.xhr === abortedXhr)
			) {
				clearPendingInteractionState(pendingInteractionState);
			}
			releaseRequestRecord(abortedXhr);
			const form = requestForm(event);
			if (form) {
				resetBusy(form, abortedXhr);
			}
		});

		window.ranBoosterEnhancedMutationFeedbackInitialized = true;
	}
})();
