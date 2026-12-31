/**
 * Managed release management client for package Edit and Switch screens.
 * Binds managed release browsing, track switches, readiness disclosure persistence,
 * and Branch/Releases source switching while consuming shared helpers from
 * `window.ranBoosterReleaseShared`.
 */
const {
	htmxFragmentError,
	openFragmentDialog,
	postHtmxFragment,
	replaceWithFragmentChildren,
	syncPreviewToggleBadge,
} = window.ranBoosterReleaseShared || {};
const managedReleaseBrowsers = new WeakSet();
const managedReleaseDocuments = new WeakSet();
const readinessSessionHosts = new WeakSet();
const readinessSessionDocuments = new WeakSet();
const releaseChannelForms = new WeakSet();
const releaseChannelDocuments = new WeakSet();
const switchToBranchPanels = new WeakSet();
const switchToBranchDocuments = new WeakSet();
const switchToReleasesPanels = new WeakSet();
const switchToReleasesDocuments = new WeakSet();
const releaseSetupGuideDocuments = new WeakSet();
const switchLockedControls = new WeakMap();
const directBranchPreflightSeq = new WeakMap();
const reviewButtonStates = new WeakMap();
const reviewButtonReappliers = new WeakMap();

const switchToBranchLockReason = () => {
	const __ = (typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
	return __('Close Switch to branch to use this action.', 'ran-booster');
};

const switchToReleasesLockReason = () => {
	const __ = (typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
	return __('Close Switch to releases to use this action.', 'ran-booster');
};

const DIALOG_CANCEL_BUTTON_CLASS =
	'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline';

const hasExpectedFragment = (html, selector, marker) => {
	if (!html || (marker && !html.includes(marker))) {
		return false;
	}
	if (typeof document.createElement === 'function') {
		const tpl = document.createElement('template');
		if ('innerHTML' in tpl && tpl.content?.querySelector) {
			tpl.innerHTML = html;
			return Boolean(tpl.content.querySelector(selector));
		}
	}
	return true;
};

const restoreSwappedPanelFocus = (
	panel,
	getTarget,
	wasInPanel = false,
	requireLost = false
) => {
	if (!panel) {
		return;
	}
	const doc = panel.ownerDocument || document;
	const active = doc?.activeElement;
	const focusLost =
		!active || active === doc?.body || active === doc?.documentElement;
	if (
		requireLost
			? !wasInPanel || !focusLost
			: !focusLost && !wasInPanel && !(active && panel.contains?.(active))
	) {
		return;
	}
	getTarget?.()?.focus?.({ preventScroll: true });
};

const createInlineAlertNotice = (message, attrName = '') => {
	let host;
	let content;
	if (typeof window.ranBoosterNotice?.create === 'function') {
		const created = window.ranBoosterNotice.create('error');
		host = created.host;
		content = created.content;
	} else {
		host = document.createElement('div');
		content = host;
	}
	host.setAttribute('role', 'alert');
	if (attrName) {
		host.setAttribute(attrName, '');
	}
	const paragraph = document.createElement('p');
	paragraph.textContent = message;
	content.appendChild(paragraph);
	return host;
};

const findDisclosureFallbackDetails = (host) => {
	if (!host) {
		return null;
	}
	const directChild = Array.from(host.children || []).find(
		(child) => child?.tagName === 'DETAILS'
	);
	if (directChild) {
		return directChild;
	}
	const candidates = Array.from(
		host.querySelectorAll?.(
			'details[data-ran-booster-ui-disclosure-fallback]'
		) || []
	);
	return (
		candidates.find(
			(el) => el.closest?.('[data-ran-booster-ui-disclosure]') === host
		) || null
	);
};

const findDisclosureTrigger = (host, selector = '[aria-expanded]') => {
	const candidates = Array.from(host?.querySelectorAll?.(selector) || []);
	return (
		candidates.find(
			(el) => el.closest?.('[data-ran-booster-ui-disclosure]') === host
		) || null
	);
};

const isDisclosureHostOpen = (scope, name) => {
	const host = scope?.querySelector?.(
		`[data-ran-booster-ui-disclosure="${name}"]`
	);
	if (!host) {
		return false;
	}
	const details = findDisclosureFallbackDetails(host);
	if (details) {
		return Boolean(details.open || details.hasAttribute?.('open'));
	}
	const trigger = findDisclosureTrigger(host);
	return trigger?.getAttribute?.('aria-expanded') === 'true';
};

const isSwitchToBranchPanelOpen = (scope = document) =>
	isDisclosureHostOpen(scope, 'package-switch-to-branch');

const isSwitchToReleasesPanelOpen = (scope = document) =>
	isDisclosureHostOpen(scope, 'package-switch-to-releases');

const lockControlForSwitchPanel = (
	control,
	reasonSelector,
	reasonTextOverride = ''
) => {
	if (!control) {
		return;
	}
	if (switchLockedControls.has(control)) {
		return;
	}
	const alreadyDisabled =
		Boolean(control.disabled) ||
		control.getAttribute?.('aria-disabled') === 'true';
	if (alreadyDisabled) {
		return;
	}
	const wrapper = control.closest?.('.ran-booster-reason-tooltip') || null;
	const reasonEl =
		(reasonSelector && wrapper?.querySelector?.(reasonSelector)) ||
		wrapper?.querySelector?.('.ran-booster-reason-tooltip__bubble') ||
		null;
	switchLockedControls.set(control, {
		ariaDisabled: control.getAttribute?.('aria-disabled'),
		ariaDescribedBy: control.getAttribute?.('aria-describedby'),
		title: control.getAttribute?.('title'),
		wrapperHasTooltip:
			wrapper?.hasAttribute?.('data-ran-booster-reason-tooltip') || false,
		reasonText: reasonEl ? reasonEl.textContent : '',
		wrapper,
		reasonEl,
	});
	const reasonText = reasonTextOverride || switchToBranchLockReason();
	control.setAttribute('aria-disabled', 'true');
	control.setAttribute('data-ran-booster-switch-locked', '1');
	if (reasonEl) {
		reasonEl.textContent = reasonText;
		reasonEl.hidden = true;
		if (reasonEl.id) {
			control.setAttribute('aria-describedby', reasonEl.id);
		}
	}
	wrapper?.setAttribute?.('data-ran-booster-reason-tooltip', '');
	if (reasonEl && window.ranBoosterReasonTooltipInitialized === true) {
		control.removeAttribute?.('title');
	} else {
		control.setAttribute?.('title', reasonText);
	}
};

const unlockControlForSwitchPanel = (control) => {
	if (!control || !switchLockedControls.has(control)) {
		return;
	}
	const saved = switchLockedControls.get(control);
	switchLockedControls.delete(control);
	control.removeAttribute?.('data-ran-booster-switch-locked');
	if (saved.ariaDisabled === null || saved.ariaDisabled === undefined) {
		control.removeAttribute?.('aria-disabled');
	} else {
		control.setAttribute?.('aria-disabled', saved.ariaDisabled);
	}
	if (saved.ariaDescribedBy === null || saved.ariaDescribedBy === undefined) {
		control.removeAttribute?.('aria-describedby');
	} else {
		control.setAttribute?.('aria-describedby', saved.ariaDescribedBy);
	}
	if (saved.title === null || saved.title === undefined) {
		control.removeAttribute?.('title');
	} else {
		control.setAttribute?.('title', saved.title);
	}
	if (saved.wrapper) {
		if (saved.wrapperHasTooltip) {
			saved.wrapper.setAttribute?.('data-ran-booster-reason-tooltip', '');
		} else {
			saved.wrapper.removeAttribute?.('data-ran-booster-reason-tooltip');
		}
	}
	if (saved.reasonEl) {
		saved.reasonEl.textContent = saved.reasonText;
		saved.reasonEl.hidden = true;
	}
};

const clearOrphanedSwitchLock = (control) => {
	if (!control) {
		return;
	}
	control.removeAttribute?.('data-ran-booster-switch-locked');
	if (
		control.matches?.(
			'[data-ran-booster-managed-release-review], #ran-booster-release-readiness-check, [data-ran-booster-settings-reinstall], #ran-booster-branch-readiness-check'
		)
	) {
		control.setAttribute('aria-disabled', 'false');
	} else {
		control.removeAttribute?.('aria-disabled');
	}
	control.removeAttribute?.('aria-describedby');
	control.removeAttribute?.('title');
	const wrapper = control.closest?.('.ran-booster-reason-tooltip') || null;
	wrapper?.removeAttribute?.('data-ran-booster-reason-tooltip');
	const reasonEl =
		wrapper?.querySelector?.('.ran-booster-reason-tooltip__bubble') || null;
	if (reasonEl) {
		reasonEl.textContent = '';
		reasonEl.hidden = true;
	}
};

const releaseSwitchToBranchOpenLocks = (scope = document) => {
	if (!scope) {
		return;
	}
	const review = scope.querySelector?.(
		'[data-ran-booster-managed-release-review]'
	);
	if (review) {
		const reapply = reviewButtonReappliers.get(review);
		if (typeof reapply === 'function' && reviewButtonStates.has(review)) {
			reapply(reviewButtonStates.get(review), {
				ignorePanelLock: true,
			});
		}
	}
	const lockedControls = Array.from(
		scope.querySelectorAll?.('[data-ran-booster-switch-locked="1"]') || []
	);
	lockedControls.forEach((control) => {
		if (switchLockedControls.has(control)) {
			unlockControlForSwitchPanel(control);
		} else {
			clearOrphanedSwitchLock(control);
		}
	});
};

const syncSwitchToBranchOpenLocks = (scope = document) => {
	if (!scope) {
		return;
	}
	const open = isSwitchToBranchPanelOpen(scope);
	const review = scope.querySelector?.(
		'[data-ran-booster-managed-release-review]'
	);
	if (review) {
		const reapply = reviewButtonReappliers.get(review);
		if (typeof reapply === 'function' && reviewButtonStates.has(review)) {
			reapply(reviewButtonStates.get(review));
		} else if (open) {
			lockControlForSwitchPanel(
				review,
				'[data-ran-booster-managed-release-review-reason]'
			);
		} else {
			unlockControlForSwitchPanel(review);
		}
	}
	const nativeUpdate = scope.querySelector?.(
		'[data-ran-booster-managed-release-native-update]'
	);
	if (nativeUpdate) {
		if (open) {
			lockControlForSwitchPanel(
				nativeUpdate,
				'[data-ran-booster-managed-release-native-update-reason]'
			);
		} else {
			unlockControlForSwitchPanel(nativeUpdate);
		}
	}
	const checkNow =
		scope.getElementById?.('ran-booster-release-readiness-check') ||
		scope.querySelector?.('#ran-booster-release-readiness-check');
	if (checkNow) {
		if (open) {
			lockControlForSwitchPanel(
				checkNow,
				'[data-ran-booster-release-check-reason]'
			);
		} else {
			unlockControlForSwitchPanel(checkNow);
		}
	}
};

const syncSwitchToReleasesOpenLocks = (scope = document) => {
	if (!scope) {
		return;
	}
	const open = isSwitchToReleasesPanelOpen(scope);
	const reasonText = switchToReleasesLockReason();
	const reinstall = scope.querySelector?.(
		'[data-ran-booster-settings-reinstall]'
	);
	if (reinstall) {
		if (open) {
			lockControlForSwitchPanel(
				reinstall,
				'#ran-booster-reinstall-reason',
				reasonText
			);
		} else {
			unlockControlForSwitchPanel(reinstall);
		}
	}
	const branchCheckNow =
		scope.getElementById?.('ran-booster-branch-readiness-check') ||
		scope.querySelector?.('#ran-booster-branch-readiness-check');
	if (branchCheckNow) {
		if (open) {
			lockControlForSwitchPanel(branchCheckNow, null, reasonText);
		} else {
			unlockControlForSwitchPanel(branchCheckNow);
		}
	}
};

const READINESS_SESSION_PREFIX = 'ran-booster:readiness-open:';

const readReadinessSessionState = (key) => {
	if (!key) {
		return undefined;
	}
	try {
		const value = window.sessionStorage?.getItem(
			`${READINESS_SESSION_PREFIX}${key}`
		);
		if (value === '1') {
			return true;
		}
		if (value === '0') {
			return false;
		}
	} catch {
		// sessionStorage may be unavailable or restricted; fall back to server default.
	}
	return undefined;
};

const writeReadinessSessionState = (key, open) => {
	if (!key) {
		return;
	}
	try {
		window.sessionStorage?.setItem(
			`${READINESS_SESSION_PREFIX}${key}`,
			open ? '1' : '0'
		);
	} catch {
		// sessionStorage may be unavailable or restricted; fail safely.
	}
};

const initializeReadinessSessionHold = (scope = document) => {
	if (!scope) {
		return;
	}
	if (document && !readinessSessionDocuments.has(document)) {
		readinessSessionDocuments.add(document);
		const syncMountedTrigger = (event) => {
			if (
				event.type === 'keydown' &&
				event.key !== 'Enter' &&
				event.key !== ' '
			) {
				return;
			}
			const trigger = event.target?.closest?.(
				'[data-ran-booster-readiness-session-key] [role="button"][aria-expanded]'
			);
			const host = trigger?.closest?.(
				'[data-ran-booster-readiness-session-key]'
			);
			const key =
				host?.getAttribute('data-ran-booster-readiness-session-key') ||
				'';
			if (!trigger || !key) {
				return;
			}
			const record = () => {
				const expanded = trigger.getAttribute('aria-expanded');
				if (expanded === 'true' || expanded === 'false') {
					writeReadinessSessionState(key, expanded === 'true');
				}
			};
			if (typeof queueMicrotask === 'function') {
				queueMicrotask(record);
			} else {
				Promise.resolve().then(record);
			}
		};
		document.addEventListener('click', syncMountedTrigger);
		document.addEventListener('keydown', syncMountedTrigger);
	}
	const hosts = Array.from(
		scope.querySelectorAll?.('[data-ran-booster-readiness-session-key]') ||
			[]
	);
	hosts.forEach((host) => {
		if (readinessSessionHosts.has(host)) {
			return;
		}
		readinessSessionHosts.add(host);
		const key =
			host.getAttribute('data-ran-booster-readiness-session-key') || '';
		if (!key) {
			return;
		}
		const saved = readReadinessSessionState(key);
		const details = host.querySelector?.(
			':scope > details[data-ran-booster-ui-disclosure-fallback]'
		);
		if (details) {
			if (typeof saved === 'boolean' && details.open !== saved) {
				details.open = saved;
			}
			let knownOpen = Boolean(details.open);
			details.addEventListener?.('toggle', () => {
				const nextOpen = Boolean(details.open);
				if (nextOpen === knownOpen) {
					return;
				}
				knownOpen = nextOpen;
				writeReadinessSessionState(key, nextOpen);
			});
			return;
		}
		const trigger = host.querySelector?.('[role="button"][aria-expanded]');
		if (trigger && typeof saved === 'boolean') {
			const expanded = trigger.getAttribute('aria-expanded') === 'true';
			if (expanded !== saved) {
				trigger.click?.();
			}
		}
	});
};

const managedBrowserControllers = new WeakMap();

const registerManagedReleaseHtmxHandlers = () => {
	if (!document || managedReleaseDocuments.has(document)) {
		return;
	}
	managedReleaseDocuments.add(document);
	document.addEventListener('htmx:beforeRequest', (event) => {
		const form = event.detail?.elt;
		if (form?.matches?.('[data-ran-booster-managed-release-list-form]')) {
			const browser = form.closest?.(
				'[data-ran-booster-managed-release-browser]'
			);
			managedBrowserControllers.get(browser)?.onListBeforeRequest?.();
		}
	});
	document.addEventListener('htmx:beforeSwap', (event) => {
		const target =
			event.detail?.target || event.detail?.elt || event.target;
		const isList = target?.matches?.(
			'[data-ran-booster-managed-release-results]'
		);
		const isReview = target?.matches?.(
			'#ran-booster-managed-release-review-stage'
		);
		if (!isList && !isReview) {
			return;
		}
		const xhr = event.detail?.xhr;
		const status = Number(xhr?.status || 0);
		if (
			event.detail?.shouldSwap === false ||
			status < 200 ||
			status >= 300
		) {
			return;
		}
		const browser = target.closest?.(
			'[data-ran-booster-managed-release-browser]'
		);
		const controller = managedBrowserControllers.get(browser);
		const body = String(event.detail?.serverResponse || '');
		const valid = isList
			? hasExpectedFragment(
					body,
					'[data-ran-booster-managed-release-results-fragment]',
					'data-ran-booster-managed-release-results-fragment'
				)
			: hasExpectedFragment(
					body,
					'[data-ran-booster-managed-review-fragment]',
					'data-ran-booster-managed-review-fragment'
				);
		if (!valid) {
			event.detail.shouldSwap = false;
			if (isList) {
				controller?.onListError?.(0);
			} else {
				controller?.onReviewError?.(0);
			}
			return;
		}
		if (isList) {
			controller?.onListBeforeSwap?.();
		}
	});
	document.addEventListener('htmx:afterSettle', (event) => {
		const elt = event.detail?.elt || event.target;
		if (elt?.matches?.('[data-ran-booster-managed-release-results]')) {
			const browser = elt.closest?.(
				'[data-ran-booster-managed-release-browser]'
			);
			managedBrowserControllers.get(browser)?.onListSettled?.();
			return;
		}
		if (elt?.matches?.('#ran-booster-managed-release-review-stage')) {
			const browser = elt.closest?.(
				'[data-ran-booster-managed-release-browser]'
			);
			managedBrowserControllers.get(browser)?.onReviewSettled?.();
		}
	});
	[
		'htmx:responseError',
		'htmx:sendError',
		'htmx:timeout',
		'htmx:swapError',
		'htmx:sendAbort',
	].forEach((eventName) => {
		document.addEventListener(eventName, (event) => {
			const elt = event.detail?.elt || event.target;
			const target = event.detail?.target;
			const isList =
				elt?.matches?.(
					'[data-ran-booster-managed-release-list-form]'
				) ||
				target?.matches?.('[data-ran-booster-managed-release-results]');
			const isReview =
				elt?.matches?.(
					'[data-ran-booster-managed-release-inspect-form]'
				) ||
				target?.matches?.('#ran-booster-managed-release-review-stage');
			if (!isList && !isReview) {
				return;
			}
			const browser =
				elt?.closest?.('[data-ran-booster-managed-release-browser]') ||
				target?.closest?.('[data-ran-booster-managed-release-browser]');
			const controller = managedBrowserControllers.get(browser);
			if (eventName === 'htmx:sendAbort') {
				if (isList) {
					controller?.setBusy?.(false);
				}
				return;
			}
			const status = Number(event.detail?.xhr?.status || 0);
			if (isList) {
				controller?.onListError?.(status);
			} else {
				controller?.onReviewError?.(status);
			}
		});
	});
};

const initializeManagedReleaseBrowser = (managedBrowser) => {
	const { __, sprintf } = wp.i18n;
	if (
		managedBrowser.dataset.ranBoosterManagedReleaseBrowserDisabled ===
		'true'
	) {
		return;
	}
	const listForm = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-list-form]'
	);
	const inspectForm = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-inspect-form]'
	);
	const resultsHost = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-results]'
	);
	const reviewStage = managedBrowser.querySelector(
		'#ran-booster-managed-release-review-stage'
	);
	if (!listForm || !inspectForm || !resultsHost || !reviewStage) {
		return;
	}
	if (managedReleaseBrowsers.has(managedBrowser)) {
		return;
	}
	managedReleaseBrowsers.add(managedBrowser);
	registerManagedReleaseHtmxHandlers();

	const review =
		managedBrowser.querySelector(
			'[data-ran-booster-managed-release-review]'
		) ||
		managedBrowser
			.closest?.('#ran-booster-advanced-source-settings')
			?.querySelector?.('[data-ran-booster-managed-release-review]') ||
		document.querySelector?.('[data-ran-booster-managed-release-review]') ||
		null;
	const reviewWrapper =
		review?.closest?.('.ran-booster-reason-tooltip') || null;
	const reviewReason =
		reviewWrapper?.querySelector?.(
			'[data-ran-booster-managed-release-review-reason]'
		) ||
		reviewWrapper?.querySelector?.('[role="tooltip"]') ||
		document.querySelector?.(
			'[data-ran-booster-managed-release-review-reason]'
		) ||
		null;

	let selected = null;
	let loadedOnce = false;
	let loadScheduled = false;
	let focusWasInBrowser = false;
	let activeDialog = null;

	const defaultReviewLabel = () => __('Review release', 'ran-booster');

	const applyReviewButtonState = (
		{
			enabled = false,
			label = defaultReviewLabel(),
			primary = false,
			reason = '',
		} = {},
		{ ignorePanelLock = false } = {}
	) => {
		if (!review) {
			return;
		}
		const panelOpen =
			!ignorePanelLock && isSwitchToBranchPanelOpen(document);
		if (
			review.getAttribute('data-ran-booster-repository-changed') ===
				'1' ||
			review.getAttribute('data-ran-booster-working-copy') === '1'
		) {
			review.disabled = true;
			review.setAttribute('aria-disabled', 'true');
			return;
		}
		const lockedByPanel = panelOpen && enabled;
		const effectiveEnabled = enabled && !panelOpen;
		review.hidden = false;
		review.textContent = label;
		review.setAttribute(
			'aria-disabled',
			effectiveEnabled ? 'false' : 'true'
		);
		review.classList?.toggle?.('is-solid', effectiveEnabled && primary);
		review.classList?.toggle?.('is-outline', !effectiveEnabled || !primary);
		if (lockedByPanel) {
			review.setAttribute('data-ran-booster-switch-locked', '1');
		} else {
			review.removeAttribute('data-ran-booster-switch-locked');
		}
		if (effectiveEnabled) {
			reviewWrapper?.removeAttribute?.('data-ran-booster-reason-tooltip');
			review.removeAttribute('aria-describedby');
			review.removeAttribute('title');
			if (reviewReason) {
				reviewReason.hidden = true;
			}
			return;
		}
		const reasonText = lockedByPanel
			? switchToBranchLockReason()
			: reason ||
				__(
					'Select a release from the list above to review it.',
					'ran-booster'
				);
		if (reviewReason) {
			reviewReason.textContent = reasonText;
			reviewReason.hidden = true;
		}
		reviewWrapper?.setAttribute?.('data-ran-booster-reason-tooltip', '');
		if (reviewReason?.id) {
			review.setAttribute('aria-describedby', reviewReason.id);
		}
		if (window.ranBoosterReasonTooltipInitialized === true) {
			review.removeAttribute('title');
		} else {
			review.setAttribute('title', reasonText);
		}
	};

	const syncReviewButton = (state = {}) => {
		if (!review) {
			return;
		}
		reviewButtonStates.set(review, state);
		reviewButtonReappliers.set(review, applyReviewButtonState);
		applyReviewButtonState(state);
	};

	const setBusy = (busy) => {
		managedBrowser.setAttribute('aria-busy', busy ? 'true' : 'false');
		const fieldset = resultsHost.querySelector(
			'[data-ran-booster-managed-release-candidates]'
		);
		if (fieldset) {
			fieldset.disabled = busy;
		}
		if (busy) {
			syncReviewButton({
				enabled: false,
				reason: __('Loading releases…', 'ran-booster'),
			});
		}
	};

	const syncGoBackVersion = (version) => {
		const trackForm =
			managedBrowser
				.closest?.('#ran-booster-advanced-source-settings')
				?.querySelector?.('form.ran-booster-release-channel-form') ||
			document.querySelector?.('form.ran-booster-release-channel-form');
		if (trackForm) {
			if (version) {
				trackForm.dataset.ranBoosterGoBackVersion = version;
			} else {
				delete trackForm.dataset.ranBoosterGoBackVersion;
			}
			const waiting = trackForm.querySelector?.(
				'[data-ran-booster-release-track-go-back]'
			);
			if (waiting) {
				if (version) {
					waiting.textContent = sprintf(
						/* translators: %s: available stable release version without leading v. */
						__(
							'To go back sooner, choose v%s below.',
							'ran-booster'
						),
						version
					);
					waiting.hidden = false;
				} else {
					waiting.textContent = '';
					waiting.hidden = true;
				}
			}
		}
	};

	const applyListFragment = (fragment) => {
		setBusy(false);
		const enabled =
			fragment.getAttribute('data-ran-booster-review-enabled') === '1';
		const label =
			fragment.getAttribute('data-ran-booster-review-label') ||
			defaultReviewLabel();
		const primary =
			fragment.getAttribute('data-ran-booster-review-primary') === '1';
		const reason =
			fragment.getAttribute('data-ran-booster-review-reason') || '';
		const selectedId =
			fragment.getAttribute('data-ran-booster-selected-release-id') || '';
		const selectedTag =
			fragment.getAttribute('data-ran-booster-selected-release-tag') ||
			'';
		const selectedVersion =
			fragment.getAttribute(
				'data-ran-booster-selected-release-version'
			) || '';
		selected =
			enabled && selectedId && selectedTag
				? {
						id: selectedId,
						tag: selectedTag,
						version: selectedVersion,
					}
				: null;
		syncReviewButton({ enabled, label, primary, reason });
		syncGoBackVersion(
			fragment.getAttribute('data-ran-booster-go-back-version') || ''
		);
		const announce =
			fragment.getAttribute('data-ran-booster-managed-announce') || '';
		if (announce) {
			window.ranBoosterAnnounce?.(announce, 'polite');
		}
		restoreSwappedPanelFocus(
			managedBrowser,
			() =>
				resultsHost.querySelector(
					'input[name="ran_booster_managed_release_candidate"]:checked, input[name="ran_booster_managed_release_candidate"]:not(:disabled)'
				),
			focusWasInBrowser,
			true
		);
		focusWasInBrowser = false;
	};

	const showListError = (status) => {
		setBusy(false);
		focusWasInBrowser = false;
		selected = null;
		const message = htmxFragmentError(
			status,
			__(
				'Booster did not receive a usable response from this site. Refresh the page and try again.',
				'ran-booster'
			)
		);
		resultsHost
			.querySelector('[data-ran-booster-managed-release-placeholder]')
			?.setAttribute('hidden', '');
		resultsHost
			.querySelector('[data-ran-booster-managed-release-error]')
			?.remove();
		const notice = createInlineAlertNotice(
			message,
			'data-ran-booster-managed-release-error'
		);
		resultsHost.prepend(notice);
		syncReviewButton({
			enabled: false,
			reason: __(
				'Releases could not be loaded. Use Check now and try again.',
				'ran-booster'
			),
		});
		window.ranBoosterAnnounce?.(message, 'assertive', notice);
	};

	const closeActiveDialog = (force = false) => {
		const current = activeDialog;
		activeDialog = null;
		if (force && typeof current?.handle?.teardown === 'function') {
			current.handle.teardown();
			return;
		}
		current?.handle?.close?.();
	};

	const focusActiveDialog = () => {
		if (!activeDialog) {
			return;
		}
		const selector =
			'a[href], button:not(:disabled), input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])';
		const isVisibleStop = (node) =>
			node &&
			!node.disabled &&
			node.getAttribute?.('aria-hidden') !== 'true' &&
			!node.closest?.('[hidden], [inert]');
		const findStop = (container) =>
			Array.from(container?.querySelectorAll?.(selector) || []).find(
				isVisibleStop
			);
		const target =
			findStop(activeDialog.body) ||
			findStop(activeDialog.footer) ||
			activeDialog.body.closest?.('[role="dialog"]') ||
			null;
		target?.focus?.({ preventScroll: true });
	};

	const applyReviewFragment = (fragment) => {
		if (!activeDialog) {
			return;
		}
		const body = fragment.querySelector('[data-ran-booster-dialog-body]');
		if (!body) {
			showReviewError(0);
			return;
		}
		const footer = fragment.querySelector(
			'[data-ran-booster-dialog-footer]'
		);
		const title =
			fragment.getAttribute('data-ran-booster-dialog-title') || '';
		activeDialog.body.replaceChildren(body);
		if (footer) {
			activeDialog.footer.replaceChildren(footer);
		}
		if (title) {
			activeDialog.handle.setTitle?.(title);
		}
		const cancelButton = activeDialog.footer.querySelector(
			'[data-ran-booster-switch-dialog-cancel]'
		);
		const canCloseDialog = () =>
			!activeDialog || activeDialog.canClose?.() !== false;
		cancelButton?.addEventListener('click', () => {
			if (!cancelButton.disabled && canCloseDialog()) {
				closeActiveDialog();
			}
		});
		const form = activeDialog.body.querySelector(
			'form.ran-booster-switch-confirmation__form'
		);
		const submitButton = activeDialog.footer.querySelector(
			'button[type="submit"]'
		);
		const consent = form?.querySelector(
			'[data-ran-booster-switch-consent]'
		);
		if (consent && submitButton) {
			const sync = () => {
				submitButton.disabled = !consent.checked;
			};
			sync();
			consent.addEventListener('change', sync);
		}
		if (form && submitButton) {
			form.addEventListener('submit', (submitEvent) => {
				if (submitEvent.defaultPrevented) {
					return;
				}
				form.setAttribute('aria-busy', 'true');
				if (cancelButton) {
					cancelButton.disabled = true;
				}
				if (consent) {
					consent.setAttribute('aria-disabled', 'true');
				}
				submitButton.setAttribute('aria-busy', 'true');
				const busyLabel = submitButton.getAttribute(
					'data-ran-booster-busy-label'
				);
				if (busyLabel) {
					submitButton.textContent = busyLabel;
				}
			});
			const releaseOnFailure = (event) => {
				if (
					event.type === 'htmx:afterRequest' &&
					event.detail?.successful
				) {
					return;
				}
				form.removeAttribute('aria-busy');
				closeActiveDialog(true);
			};
			form.addEventListener('htmx:afterRequest', releaseOnFailure);
			form.addEventListener('htmx:onLoadError', releaseOnFailure);
		}
		focusActiveDialog();
	};

	const showReviewError = (status) => {
		if (!activeDialog) {
			return;
		}
		const message = htmxFragmentError(
			status,
			__(
				'Booster could not check the selected release. Use Check now and try again.',
				'ran-booster'
			)
		);
		const notice = createInlineAlertNotice(message);
		activeDialog.body.replaceChildren(notice);
		window.ranBoosterAnnounce?.(message, 'assertive', notice);
		const active = activeDialog.body.ownerDocument?.activeElement;
		if (
			!activeDialog.body.contains(active) &&
			!activeDialog.footer.contains(active)
		) {
			focusActiveDialog();
		}
	};

	managedBrowserControllers.set(managedBrowser, {
		setBusy,
		onListBeforeRequest() {
			setBusy(true);
		},
		onListBeforeSwap() {
			const doc = managedBrowser.ownerDocument || document;
			focusWasInBrowser = Boolean(
				doc?.activeElement &&
				managedBrowser.contains?.(doc.activeElement)
			);
		},
		onListSettled() {
			const fragment = resultsHost.querySelector(
				'[data-ran-booster-managed-release-results-fragment]'
			);
			if (fragment) {
				applyListFragment(fragment);
			} else {
				showListError(0);
			}
		},
		onListError: showListError,
		onReviewSettled() {
			const fragment = reviewStage.querySelector(
				'[data-ran-booster-managed-review-fragment]'
			);
			if (fragment) {
				applyReviewFragment(fragment);
			} else {
				showReviewError(0);
			}
		},
		onReviewError: showReviewError,
	});

	const triggerList = async () => {
		if (loadedOnce || !listForm.isConnected) {
			return;
		}
		if (typeof window.htmx?.trigger === 'function') {
			if (document.readyState === 'loading') {
				if (!loadScheduled) {
					loadScheduled = true;
					document.addEventListener(
						'DOMContentLoaded',
						() => {
							loadScheduled = false;
							triggerList();
						},
						{ once: true }
					);
				}
				return;
			}
			window.htmx.process?.(listForm);
			loadedOnce = true;
			window.htmx.trigger(listForm, 'submit');
			return;
		}
		loadedOnce = true;
		setBusy(true);
		const result = await postHtmxFragment(
			listForm.getAttribute('hx-post') || listForm.action,
			new FormData(listForm),
			'[data-ran-booster-managed-release-results-fragment]',
			'data-ran-booster-managed-release-results-fragment'
		);
		if (result.ok && result.fragment) {
			resultsHost.replaceChildren(result.fragment);
			applyListFragment(result.fragment);
		} else {
			showListError(result.status);
		}
	};

	resultsHost.addEventListener('change', (event) => {
		const input = event.target?.closest?.(
			'input[name="ran_booster_managed_release_candidate"]'
		);
		if (!input || input.disabled) {
			return;
		}
		const id = input.getAttribute('data-release-id') || '';
		const tag = input.getAttribute('data-release-tag') || '';
		const version = input.getAttribute('data-release-version') || '';
		const relationship =
			input.getAttribute('data-release-relationship') || '';
		if (!id || !tag) {
			return;
		}
		selected = { id, tag, version };
		syncReviewButton({
			enabled: true,
			label: sprintf(
				/* translators: %s: selected release version. */
				__('Review %s', 'ran-booster'),
				version
			),
			primary: relationship === 'newer',
		});
	});

	review?.addEventListener('click', async () => {
		if (
			!selected ||
			review.disabled ||
			review.getAttribute('aria-disabled') === 'true' ||
			review.getAttribute('data-ran-booster-switch-locked') === '1' ||
			typeof window.ranBoosterOpenDialog !== 'function'
		) {
			return;
		}
		closeActiveDialog();
		let dialogHost = managedBrowser.querySelector(
			'[data-ran-booster-managed-review-dialog-host]'
		);
		if (!dialogHost) {
			dialogHost = document.createElement('div');
			dialogHost.hidden = true;
			dialogHost.setAttribute(
				'data-ran-booster-managed-review-dialog-host',
				''
			);
			managedBrowser.append(dialogHost);
		}
		const body = document.createElement('div');
		const statusLine = document.createElement('p');
		statusLine.setAttribute('role', 'status');
		statusLine.textContent = __('Checking release…', 'ran-booster');
		body.append(statusLine);
		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const cancel = document.createElement('button');
		cancel.type = 'button';
		cancel.className = DIALOG_CANCEL_BUTTON_CLASS;
		cancel.textContent = __('Cancel', 'ran-booster');
		footer.append(cancel);
		dialogHost.replaceChildren(body, footer);
		const canClose = () =>
			Array.from(body.querySelectorAll('form')).every(
				(dialogForm) => dialogForm.getAttribute('aria-busy') !== 'true'
			);
		let handle = null;
		handle = window.ranBoosterOpenDialog(review, body, {
			title: sprintf(
				/* translators: %s: selected release version. */
				__('Review %s', 'ran-booster'),
				selected.version
			),
			footer,
			size: 'medium',
			className: 'ran-booster-switch-dialog',
			closeLabel: __('Close', 'ran-booster'),
			disablePointerDismissal: true,
			canClose,
			onClose() {
				if (handle && activeDialog?.handle === handle) {
					activeDialog = null;
				}
				dialogHost.replaceChildren();
			},
		});
		if (!handle) {
			return;
		}
		activeDialog = { handle, body, footer, canClose };
		cancel.addEventListener('click', () => {
			if (canClose()) {
				closeActiveDialog();
			}
		});

		const setField = (name, value) => {
			const input = inspectForm.querySelector(`input[name="${name}"]`);
			if (input) {
				input.value = value;
			}
		};
		setField('release_id', selected.id);
		setField('release_tag', selected.tag);
		setField('release_version', selected.version);

		if (typeof window.htmx?.trigger === 'function') {
			window.htmx.process?.(inspectForm);
			window.htmx.trigger(inspectForm, 'submit');
			return;
		}
		const result = await postHtmxFragment(
			inspectForm.getAttribute('hx-post') || inspectForm.action,
			new FormData(inspectForm),
			'[data-ran-booster-managed-review-fragment]',
			'data-ran-booster-managed-review-fragment'
		);
		if (result.ok && result.fragment) {
			applyReviewFragment(result.fragment);
		} else {
			showReviewError(result.status);
		}
	});

	const host = managedBrowser.closest('[data-ran-booster-ui-disclosure]');
	if (host && window.MutationObserver) {
		const loadWhenOpen = () => {
			const native = findDisclosureFallbackDetails(host);
			const open = native
				? Boolean(native.open || native.hasAttribute?.('open'))
				: findDisclosureTrigger(host)?.getAttribute('aria-expanded') ===
					'true';
			if (open) {
				observer.disconnect();
				if (!loadedOnce) {
					triggerList();
				}
			} else if (!loadedOnce) {
				syncReviewButton({
					enabled: false,
					reason: __(
						'Open Release track to load releases.',
						'ran-booster'
					),
				});
			}
		};
		const observer = new window.MutationObserver(loadWhenOpen);
		observer.observe(host, {
			attributes: true,
			attributeFilter: ['open', 'aria-expanded'],
			childList: true,
			subtree: true,
		});
		loadWhenOpen();
		return;
	}
	triggerList();
};
(() => {
	'use strict';

	const syncUseReleasesState = () => {
		const button = document.querySelector(
			'[data-ran-booster-use-releases]'
		);
		if (!button) {
			return;
		}
		if (
			button.getAttribute('data-ran-booster-repository-changed') ===
				'1' ||
			button.getAttribute('data-ran-booster-working-copy') === '1'
		) {
			button.disabled = true;
			button.setAttribute('aria-disabled', 'true');
			return;
		}
		const ready = button.dataset.ranBoosterUseReleasesReady === 'true';
		const wrapper = button.closest('.ran-booster-reason-tooltip');
		const reason = wrapper?.querySelector('[role="tooltip"]');
		if (ready) {
			wrapper?.removeAttribute('data-ran-booster-reason-tooltip');
			if (reason) {
				reason.hidden = true;
			}
			if (!button.disabled) {
				button.setAttribute('aria-disabled', 'false');
				if (
					reason &&
					button.getAttribute('aria-describedby') === reason.id
				) {
					button.removeAttribute('aria-describedby');
				}
			}
		} else {
			wrapper?.setAttribute('data-ran-booster-reason-tooltip', '');
			button.setAttribute('aria-disabled', 'true');
			if (reason) {
				button.setAttribute('aria-describedby', reason.id);
			}
		}
	};

	if (typeof window.MutationObserver === 'function') {
		new window.MutationObserver(syncUseReleasesState).observe(
			document.documentElement,
			{
				attributes: true,
				attributeFilter: ['data-ran-booster-use-releases-ready'],
				subtree: true,
			}
		);
	}

	const updateReleaseTrackSummary = (event) => {
		if (!event.target?.matches('[data-ran-booster-release-channel]')) {
			return;
		}
		const preview =
			event.target.type === 'checkbox'
				? Boolean(event.target.checked)
				: event.target.value === 'prerelease';
		if (typeof syncPreviewToggleBadge === 'function') {
			syncPreviewToggleBadge(event.target, preview);
		}
		if (typeof CustomEvent === 'function') {
			event.target.dispatchEvent?.(
				new CustomEvent('ran-booster:ui-switch-update', {
					bubbles: true,
				})
			);
		}
		const disclosure = event.target.closest(
			'#ran-booster-release-track-settings, [data-ran-booster-ui-disclosure="package-release-track"]'
		);
		const summary = disclosure?.querySelector(
			'[data-ran-booster-release-track-summary]'
		);
		if (summary) {
			const i18n = typeof wp !== 'undefined' ? wp?.i18n : null;
			const __ = i18n?.__ || ((text) => text);
			summary.textContent = preview
				? summary.dataset?.ranBoosterTrackPreviewLabel ||
					__('Preview track', 'ran-booster')
				: summary.dataset?.ranBoosterTrackStableLabel ||
					__('Stable track', 'ran-booster');
			if (summary.dataset) {
				summary.dataset.ranBoosterTrackShort = preview
					? summary.dataset.ranBoosterTrackPreviewShort ||
						__('Preview', 'ran-booster')
					: summary.dataset.ranBoosterTrackStableShort ||
						__('Stable', 'ran-booster');
			}
		}
		syncUseReleasesState();
	};

	const channelAskFirstSpec = (form, targetChannel) => {
		const currentChannel =
			form.dataset?.ranBoosterReleaseChannelCurrent || '';
		if (!currentChannel || targetChannel === currentChannel) {
			return null;
		}
		const policy = form.dataset?.ranBoosterReleaseChannelPolicy || '';
		const isAutomatic = policy === 'automatic';
		const isDisabled = policy === 'disabled';
		const installedPreview =
			form.dataset?.ranBoosterReleaseChannelInstalledPreview || '';
		const leavingPreview =
			targetChannel === 'stable' &&
			currentChannel === 'prerelease' &&
			installedPreview !== '';
		if (!isAutomatic && !leavingPreview) {
			return null;
		}
		const { __, sprintf } = wp.i18n;
		const paragraphs = [];
		if (isAutomatic) {
			paragraphs.push(
				__(
					'Updates will change from Automatic to Manual.',
					'ran-booster'
				)
			);
		}
		if (leavingPreview) {
			paragraphs.push(
				sprintf(
					/* translators: %s: currently installed preview version without leading v. */
					__(
						'v%s is a preview. It stays installed until a Stable release newer than it is published.',
						'ran-booster'
					),
					installedPreview
				)
			);
			const goBackVersion = isDisabled
				? ''
				: form.dataset?.ranBoosterGoBackVersion || '';
			if (goBackVersion) {
				paragraphs.push(
					sprintf(
						/* translators: %s: available stable release version without leading v. */
						__(
							'To go back sooner, install v%s from Releases after saving.',
							'ran-booster'
						),
						goBackVersion
					)
				);
			}
		}
		return {
			title:
				targetChannel === 'stable'
					? __('Turn off preview releases?', 'ran-booster')
					: __('Include preview releases?', 'ran-booster'),
			confirmButtonText:
				targetChannel === 'stable'
					? __('Turn off preview releases', 'ran-booster')
					: __('Include preview releases', 'ran-booster'),
			description: paragraphs[0],
			details: paragraphs.slice(1),
			paragraphs,
		};
	};

	const submitManagedChannelForm = (form, confirmed) => {
		const confirmInput = form.querySelector?.(
			'input[name="confirm_channel_change"]'
		);
		if (confirmInput) {
			confirmInput.value = confirmed ? '1' : '0';
		}
		form.dataset.ranBoosterChannelSubmitting = '1';
		const input = form.querySelector?.(
			'[data-ran-booster-managed-release-channel]'
		);
		if (input) {
			syncPreviewToggleBadge(input, Boolean(input.checked), true);
		}
		const saveButton = form.querySelector?.(
			'[data-ran-booster-toggle-save]'
		);
		if (typeof form.requestSubmit === 'function') {
			if (saveButton && !saveButton.disabled) {
				form.requestSubmit(saveButton);
			} else {
				form.requestSubmit();
			}
			return;
		}
		form.submit();
	};

	const revertManagedChannelSwitch = (form, input) => {
		const confirmedPreview =
			form.dataset?.ranBoosterReleaseChannelCurrent === 'prerelease';
		input.checked = confirmedPreview;
		const confirmInput = form.querySelector?.(
			'input[name="confirm_channel_change"]'
		);
		if (confirmInput) {
			confirmInput.value = '0';
		}
		syncPreviewToggleBadge(input, confirmedPreview, false);
		input.dispatchEvent?.(
			new CustomEvent('ran-booster:ui-switch-update', { bubbles: true })
		);
	};

	const confirmAndSubmitManagedChannel = (form, input, targetChannel) => {
		const prompt = channelAskFirstSpec(form, targetChannel);
		if (!prompt) {
			submitManagedChannelForm(form, false);
			return;
		}
		const trigger =
			form.querySelector?.(
				'[data-ran-booster-ui-switch="release-channel"] button[role="switch"]'
			) || input;
		const { __ } = wp.i18n;
		const opened =
			typeof window.ranBoosterOpenDialog?.confirm === 'function' &&
			window.ranBoosterOpenDialog.confirm(
				trigger,
				prompt.title,
				prompt.description,
				() => submitManagedChannelForm(form, true),
				() => revertManagedChannelSwitch(form, input),
				{
					confirmButtonText: prompt.confirmButtonText,
					cancelButtonText: __('Cancel', 'ran-booster'),
					details: prompt.details,
				}
			);
		if (opened) {
			return;
		}
		const nativeMessage = [prompt.title, ...prompt.paragraphs].join('\n\n');
		const confirmed =
			typeof window.confirm === 'function' &&
			// eslint-disable-next-line no-alert -- Native fallback when AlertDialog runtime is unavailable.
			window.confirm(nativeMessage);
		if (confirmed) {
			submitManagedChannelForm(form, true);
		} else {
			revertManagedChannelSwitch(form, input);
		}
	};

	const initializeReleaseChannelSwitch = (scope = document) => {
		if (!scope) {
			return;
		}
		const forms = Array.from(
			scope.querySelectorAll?.('form.ran-booster-release-channel-form') ||
				[]
		);
		forms.forEach((form) => {
			if (releaseChannelForms.has(form)) {
				return;
			}
			releaseChannelForms.add(form);
			const saveButton = form.querySelector?.(
				'[data-ran-booster-toggle-save]'
			);
			if (saveButton && form.dataset?.ranBoosterChannelFailed !== '1') {
				saveButton.hidden = true;
			}
		});
		if (!document || releaseChannelDocuments.has(document)) {
			return;
		}
		releaseChannelDocuments.add(document);
		document.addEventListener('change', (event) => {
			if (
				!event.target?.matches?.(
					'[data-ran-booster-managed-release-channel]'
				)
			) {
				return;
			}
			const form = event.target.closest?.(
				'form.ran-booster-release-channel-form'
			);
			if (
				!form ||
				event.target.disabled ||
				form.dataset?.ranBoosterChannelSubmitting === '1'
			) {
				return;
			}
			event.target.dispatchEvent?.(
				new CustomEvent('ran-booster:ui-switch-update', {
					bubbles: true,
				})
			);
			const targetChannel = event.target.checked
				? 'prerelease'
				: 'stable';
			if (
				targetChannel === form.dataset?.ranBoosterReleaseChannelCurrent
			) {
				syncPreviewToggleBadge(
					event.target,
					targetChannel === 'prerelease',
					false
				);
				return;
			}
			confirmAndSubmitManagedChannel(form, event.target, targetChannel);
		});
		document.addEventListener(
			'submit',
			(event) => {
				if (event.defaultPrevented) {
					return;
				}
				const form = event.target;
				if (
					!form?.matches?.('form.ran-booster-release-channel-form') ||
					form.dataset?.ranBoosterChannelSubmitting === '1'
				) {
					return;
				}
				const input = form.querySelector?.(
					'[data-ran-booster-managed-release-channel]'
				);
				if (!input) {
					return;
				}
				const confirmInput = form.querySelector?.(
					'input[name="confirm_channel_change"]'
				);
				if (confirmInput?.value === '1') {
					syncPreviewToggleBadge(input, Boolean(input.checked), true);
					return;
				}
				const targetChannel = input.checked ? 'prerelease' : 'stable';
				if (channelAskFirstSpec(form, targetChannel)) {
					event.preventDefault();
					confirmAndSubmitManagedChannel(form, input, targetChannel);
					return;
				}
				syncPreviewToggleBadge(input, Boolean(input.checked), true);
			},
			true
		);
		let redirectingChannelForm = null;
		const restoreChannelFormState = (form, failed = false) => {
			if (!form) {
				return;
			}
			if (redirectingChannelForm === form) {
				redirectingChannelForm = null;
			}
			delete form.dataset.ranBoosterChannelSubmitting;
			if (failed) {
				form.dataset.ranBoosterChannelFailed = '1';
				const saveButton = form.querySelector?.(
					'[data-ran-booster-toggle-save]'
				);
				if (saveButton) {
					saveButton.hidden = false;
				}
			}
			const input = form.querySelector?.(
				'[data-ran-booster-managed-release-channel]'
			);
			if (input) {
				syncPreviewToggleBadge(
					input,
					form.dataset?.ranBoosterReleaseChannelCurrent ===
						'prerelease',
					false
				);
			}
		};
		const isHxLocationRedirect = (event) => {
			const xhr = event.detail?.xhr;
			if (
				!xhr ||
				typeof xhr.status !== 'number' ||
				xhr.status < 200 ||
				xhr.status >= 300
			) {
				return false;
			}
			const location = xhr.getResponseHeader?.('HX-Location');
			return typeof location === 'string' && location.trim() !== '';
		};
		const isBodyEventElement = (elt) =>
			!elt || elt === document.body || elt.tagName === 'BODY';
		const revealChannelSaveOnFailure = (event) => {
			const elt = event.detail?.elt || event.target;
			const form = elt?.matches?.('form.ran-booster-release-channel-form')
				? elt
				: elt?.closest?.('form.ran-booster-release-channel-form');
			if (form) {
				restoreChannelFormState(form, true);
				return;
			}
			if (redirectingChannelForm && isBodyEventElement(elt)) {
				const pendingForm = redirectingChannelForm;
				redirectingChannelForm = null;
				if (pendingForm.isConnected) {
					restoreChannelFormState(pendingForm, true);
				}
			}
		};
		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:timeout',
			'htmx:swapError',
			'htmx:sendAbort',
		].forEach((type) =>
			document.addEventListener(type, revealChannelSaveOnFailure)
		);
		document.addEventListener('htmx:afterRequest', (event) => {
			const elt = event.detail?.elt || event.target;
			const form = elt?.matches?.('form.ran-booster-release-channel-form')
				? elt
				: elt?.closest?.('form.ran-booster-release-channel-form');
			if (form) {
				if (isHxLocationRedirect(event)) {
					redirectingChannelForm = form.isConnected ? form : null;
					return;
				}
				if (form.isConnected) {
					restoreChannelFormState(form, false);
				} else if (redirectingChannelForm === form) {
					redirectingChannelForm = null;
				}
				return;
			}
			if (redirectingChannelForm && isBodyEventElement(elt)) {
				const pendingForm = redirectingChannelForm;
				redirectingChannelForm = null;
				if (pendingForm.isConnected) {
					const xhrStatus = event.detail?.xhr?.status;
					const followUpFailed =
						event.detail?.successful === false ||
						event.detail?.failed === true ||
						(typeof xhrStatus === 'number' &&
							(xhrStatus < 200 || xhrStatus >= 400));
					restoreChannelFormState(pendingForm, followUpFailed);
				}
			}
		});
	};

	document.addEventListener('change', updateReleaseTrackSummary);
	syncUseReleasesState();

	const initializeManagedReleaseBrowserAfterSwap = (event) => {
		if (
			!['wpbody-content', 'ran-booster-package-edit-region'].includes(
				event.detail?.target?.id
			)
		) {
			return;
		}
		initializeReadinessSessionHold(document);
		initializeReleaseChannelSwitch(document);
		initializeSwitchToBranchPanel(document);
		initializeSwitchToReleasesPanel(document);
		initializeReleaseSetupGuideDialog();
		const managedBrowser = document.querySelector(
			'[data-ran-booster-managed-release-browser]'
		);
		if (managedBrowser) {
			initializeManagedReleaseBrowser(managedBrowser);
		}
	};

	// A pressed switch-panel button shows Booster's progress state but is never
	// disabled, so it keeps keyboard focus. Presses on it and on its step's other
	// controls are ignored until the request, and the page load it hands off to,
	// end; the button is restored if either fails or never starts.
	const switchProgress = new Map();
	const SWITCH_PROGRESS_HELD = 'data-ran-booster-progress-held';
	const SWITCH_PANEL_RESIZING = 'ran-booster-switch-panel--resizing';
	const switchPanelResizes = new WeakMap();
	let switchScrollSettle = null;

	function holdSwitchProgress(form, button, options = {}) {
		if (!form || !button || switchProgress.has(form)) {
			return null;
		}
		const label =
			options.label ||
			button.getAttribute?.('data-ran-booster-busy-label') ||
			'';
		const record = {
			form,
			button,
			event: options.event || null,
			onEnd: options.onEnd || null,
			scrollY:
				typeof options.scrollY === 'number'
					? options.scrollY
					: window.scrollY,
			xhr: null,
			followUp: false,
			followUpPath: '',
			followUpXhr: null,
			formAriaBusy: form.getAttribute?.('aria-busy') ?? null,
			ariaBusy: button.getAttribute?.('aria-busy') ?? null,
			minInlineSize: button.style?.minInlineSize ?? '',
			nodes: label && button.childNodes ? [...button.childNodes] : null,
			text: label ? button.textContent : null,
			others: (options.others || [])
				.filter((control) => control && control !== button)
				.map((control) => ({
					control,
					ariaDisabled:
						control.getAttribute?.('aria-disabled') ?? null,
				})),
			status:
				form.querySelector?.('[data-ran-booster-submit-busy-status]') ||
				null,
		};
		switchProgress.set(form, record);
		if (label) {
			// Pin the width first so the shorter busy label does not shrink it.
			const width = button.getBoundingClientRect?.()?.width;
			if (width > 0 && button.style) {
				button.style.minInlineSize = `${width}px`;
			}
			const busyLabel = document.createElement('span');
			busyLabel.setAttribute('data-ran-booster-submit-busy-label', '');
			busyLabel.textContent = label;
			button.replaceChildren(busyLabel);
		}
		form.setAttribute?.(SWITCH_PROGRESS_HELD, '1');
		button.setAttribute(SWITCH_PROGRESS_HELD, '1');
		button.setAttribute('aria-busy', 'true');
		button.classList?.add(
			'ran-booster-enhanced-mutation__submitter--busy',
			'ran-booster-update-is-active'
		);
		record.others.forEach(({ control }) =>
			control.setAttribute?.('aria-disabled', 'true')
		);
		if (record.status) {
			record.status.textContent =
				options.message ||
				button.getAttribute?.('data-ran-booster-busy-message') ||
				label;
		}
		if (record.event) {
			watchSwitchProgressSubmit(record);
		}
		return record;
	}

	function releaseSwitchProgress(form) {
		const record = switchProgress.get(form);
		if (!record) {
			return;
		}
		switchProgress.delete(form);
		const { button } = record;
		if (record.nodes) {
			button.replaceChildren(...record.nodes);
		} else if (record.text !== null) {
			button.textContent = record.text;
		}
		if (button.style) {
			button.style.minInlineSize = record.minInlineSize;
		}
		form.removeAttribute?.(SWITCH_PROGRESS_HELD);
		if (record.formAriaBusy === null) {
			form.removeAttribute?.('aria-busy');
		} else {
			form.setAttribute?.('aria-busy', record.formAriaBusy);
		}
		button.removeAttribute?.(SWITCH_PROGRESS_HELD);
		if (record.ariaBusy === null) {
			button.removeAttribute?.('aria-busy');
		} else {
			button.setAttribute('aria-busy', record.ariaBusy);
		}
		button.classList?.remove(
			'ran-booster-enhanced-mutation__submitter--busy',
			'ran-booster-update-is-active'
		);
		record.others.forEach(({ control, ariaDisabled }) => {
			if (ariaDisabled === null) {
				control.removeAttribute?.('aria-disabled');
			} else {
				control.setAttribute?.('aria-disabled', ariaDisabled);
			}
		});
		if (record.status) {
			record.status.textContent = '';
		}
		if (form.dataset?.ranBoosterBranchSwitchConfirmed === '1') {
			delete form.dataset.ranBoosterBranchSwitchConfirmed;
		}
	}

	// A submit that was cancelled or silently failed to dispatch before any
	// request started leaves the button idle again. One left to the browser
	// keeps its progress while it navigates.
	function watchSwitchProgressSubmit(record, requireSubmitEvent = false) {
		setTimeout(() => {
			if (switchProgress.get(record.form) !== record || record.xhr) {
				return;
			}
			if (
				record.event?.defaultPrevented ||
				(requireSubmitEvent && !record.event)
			) {
				releaseSwitchProgress(record.form);
			}
		}, 0);
	}

	function submitHeldSwitchForm(form, record, submitFn) {
		try {
			submitFn();
		} catch {
			if (switchProgress.get(form) === record) {
				releaseSwitchProgress(form);
			}
			return;
		}
		if (
			typeof form.requestSubmit === 'function' &&
			switchProgress.get(form) === record &&
			!record.event &&
			!record.xhr
		) {
			watchSwitchProgressSubmit(record, true);
		}
	}

	function noteSwitchProgressSubmit(event) {
		const record = switchProgress.get(event.target);
		if (record && !record.event) {
			record.event = event;
			watchSwitchProgressSubmit(record);
		}
	}

	function ignoreSwitchProgressClick(event) {
		for (const record of switchProgress.values()) {
			const controls = [
				record.button,
				...record.others.map(({ control }) => control),
			];
			if (
				controls.some(
					(control) =>
						control === event.target ||
						control.contains?.(event.target)
				)
			) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				event.stopPropagation?.();
				return;
			}
		}
	}

	function switchProgressForXhr(xhr) {
		for (const record of switchProgress.values()) {
			if (xhr && (record.xhr === xhr || record.followUpXhr === xhr)) {
				return record;
			}
		}
		return null;
	}

	function parseSwitchHxLocationPath(headerValue) {
		if (typeof headerValue !== 'string' || !headerValue.trim()) {
			return '';
		}
		const trimmed = headerValue.trim();
		if (trimmed.startsWith('{')) {
			try {
				const parsed = JSON.parse(trimmed);
				return typeof parsed?.path === 'string'
					? parsed.path.trim()
					: '';
			} catch {
				return '';
			}
		}
		return trimmed;
	}

	function sameSwitchLocation(first, second) {
		if (!first || !second) {
			return false;
		}
		try {
			const base = window.location?.href || 'http://localhost/';
			const a = new URL(first, base);
			const b = new URL(second, base);
			return a.pathname === b.pathname && a.search === b.search;
		} catch {
			return first === second;
		}
	}

	function trackSwitchProgressRequest(event) {
		const xhr = event.detail?.xhr;
		if (!xhr || switchProgressForXhr(xhr)) {
			return;
		}
		const elt =
			event.detail?.requestConfig?.elt ||
			event.detail?.elt ||
			event.target;
		const own = switchProgress.get(elt?.closest?.('form') || elt);
		if (own && !own.xhr) {
			own.xhr = xhr;
			return;
		}
		// htmx issues an HX-Location follow-up GET on document.body for the exact
		// target path; match both so unrelated concurrent requests are never hijacked.
		if (elt !== document.body) {
			return;
		}
		const requestPath =
			event.detail?.pathInfo?.requestPath ||
			event.detail?.requestConfig?.path ||
			'';
		if (!requestPath) {
			return;
		}
		for (const record of switchProgress.values()) {
			if (
				record.followUp &&
				!record.followUpXhr &&
				sameSwitchLocation(requestPath, record.followUpPath)
			) {
				record.followUpXhr = xhr;
				return;
			}
		}
	}

	function noteSwitchProgressResponse(event) {
		const xhr = event.detail?.xhr;
		const record = switchProgressForXhr(xhr);
		if (!record || event.defaultPrevented) {
			return;
		}
		if (xhr.status < 200 || xhr.status >= 300) {
			// Tear down any open modal before htmx:responseError renders or
			// focuses a page-level error notice behind an inert #wpwrap.
			releaseSwitchProgress(record.form);
			record.onEnd?.({ succeeded: false });
			return;
		}
		if (record.xhr !== xhr) {
			return;
		}
		const followUpPath = parseSwitchHxLocationPath(
			xhr.getResponseHeader?.('HX-Location')
		);
		if (followUpPath) {
			record.followUp = true;
			record.followUpPath = followUpPath;
		}
	}

	function finishSwitchProgressRequest(event) {
		const xhr = event.detail?.xhr;
		const record = switchProgressForXhr(xhr);
		if (!record) {
			return;
		}
		// htmx issues an HX-Location follow-up GET synchronously before the
		// POST's afterRequest. Hold only when that follow-up was actually sent,
		// so a targetError or vetoed follow-up never traps the modal open.
		if (
			event.type !== 'htmx:onLoadError' &&
			record.xhr === xhr &&
			record.followUp &&
			record.followUpXhr
		) {
			return;
		}
		const succeeded =
			event.type !== 'htmx:onLoadError' &&
			Boolean(event.detail?.successful);
		if (succeeded && record.followUpXhr === xhr) {
			switchScrollSettle = { xhr, scrollY: record.scrollY };
		}
		releaseSwitchProgress(record.form);
		record.onEnd?.({ succeeded });
	}

	function releaseUnstartedFollowUpProgress() {
		for (const record of [...switchProgress.values()]) {
			if (record.followUp && !record.followUpXhr) {
				releaseSwitchProgress(record.form);
				record.onEnd?.({ succeeded: false });
			}
		}
	}

	// A switch ends by loading the page again. Load it in place and keep the
	// scroll position the switch started from, instead of jumping to the top
	// or to the card's anchor.
	function holdSwitchFollowUpScroll(event) {
		const record = switchProgressForXhr(event.detail?.xhr);
		if (!record || record.followUpXhr !== event.detail.xhr) {
			return;
		}
		event.detail.swapOverride = 'outerHTML show:none';
		if (event.detail?.pathInfo) {
			event.detail.pathInfo.anchor = null;
		}
	}

	function restoreSwitchScroll(event) {
		if (
			!switchScrollSettle ||
			switchScrollSettle.xhr !== event.detail?.xhr
		) {
			return;
		}
		const { scrollY } = switchScrollSettle;
		switchScrollSettle = null;
		if (typeof scrollY === 'number' && window.scrollY !== scrollY) {
			window.scrollTo?.(0, scrollY);
		}
	}

	function releaseSwitchProgressOnRestore(event) {
		if (event.persisted) {
			[...switchProgress.keys()].forEach(releaseSwitchProgress);
		}
	}

	function prefersReducedMotion() {
		try {
			return Boolean(
				window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches
			);
		} catch {
			return false;
		}
	}

	function switchPanelHeight(panel) {
		const height = panel?.getBoundingClientRect?.()?.height;
		return typeof height === 'number' && height > 0 ? height : 0;
	}

	function settleSwitchPanelHeight(panel) {
		const resize = switchPanelResizes.get(panel);
		if (!resize) {
			return;
		}
		switchPanelResizes.delete(panel);
		if (typeof clearTimeout === 'function') {
			clearTimeout(resize.timer);
		}
		if (resize.onEnd) {
			panel.removeEventListener?.('transitionend', resize.onEnd);
		}
		panel.classList?.remove(SWITCH_PANEL_RESIZING);
		panel.style.height = '';
		panel.style.overflow = '';
	}

	// Ease a switch panel from its earlier height to its new one, so the card
	// does not jump between steps. Reduced motion takes the new height at once.
	function easeSwitchPanelHeight(panel, fromHeight) {
		if (!panel?.style) {
			return;
		}
		settleSwitchPanelHeight(panel);
		const toHeight = switchPanelHeight(panel);
		if (
			!fromHeight ||
			!toHeight ||
			Math.abs(toHeight - fromHeight) < 2 ||
			prefersReducedMotion()
		) {
			return;
		}
		const resize = {
			timer: null,
			onEnd(event) {
				if (event.target === panel && event.propertyName === 'height') {
					settleSwitchPanelHeight(panel);
				}
			},
		};
		switchPanelResizes.set(panel, resize);
		panel.style.overflow = 'hidden';
		panel.style.height = `${fromHeight}px`;
		// Commit the start height so the change below transitions from it.
		switchPanelHeight(panel);
		panel.classList?.add(SWITCH_PANEL_RESIZING);
		panel.style.height = `${toHeight}px`;
		panel.addEventListener?.('transitionend', resize.onEnd);
		resize.timer = setTimeout(() => {
			if (switchPanelResizes.get(panel) === resize) {
				settleSwitchPanelHeight(panel);
			}
		}, 400);
	}

	function transitionSwitchPanel(panel, change) {
		const fromHeight = switchPanelHeight(panel);
		change();
		easeSwitchPanelHeight(panel, fromHeight);
	}

	// Move focus to a new step without the browser's jump to it, then bring it
	// into view only if it is outside the viewport.
	function focusSwitchStep(target) {
		if (typeof target?.focus !== 'function') {
			return;
		}
		target.focus({ preventScroll: true });
		target.scrollIntoView?.({
			block: 'nearest',
			behavior: prefersReducedMotion() ? 'auto' : 'smooth',
		});
	}

	document.addEventListener('htmx:beforeSend', trackSwitchProgressRequest);
	document.addEventListener('htmx:beforeOnLoad', noteSwitchProgressResponse);
	document.addEventListener('htmx:afterRequest', finishSwitchProgressRequest);
	document.addEventListener('htmx:onLoadError', finishSwitchProgressRequest);
	document.addEventListener(
		'htmx:targetError',
		releaseUnstartedFollowUpProgress
	);
	document.addEventListener('htmx:beforeSwap', holdSwitchFollowUpScroll);
	document.addEventListener('htmx:afterSettle', restoreSwitchScroll);
	window.addEventListener?.('pageshow', releaseSwitchProgressOnRestore);

	document.addEventListener('htmx:beforeHistorySave', () => {
		releaseSwitchToBranchOpenLocks(document);
	});
	document.addEventListener('htmx:historyRestore', () => {
		releaseSwitchToBranchOpenLocks(document);
		initializeReadinessSessionHold(document);
		initializeReleaseChannelSwitch(document);
		initializeSwitchToBranchPanel(document);
		initializeSwitchToReleasesPanel(document);
		initializeReleaseSetupGuideDialog();
		const managedBrowser = document.querySelector(
			'[data-ran-booster-managed-release-browser]'
		);
		if (managedBrowser) {
			initializeManagedReleaseBrowser(managedBrowser);
		}
	});
	document.addEventListener(
		'htmx:afterSettle',
		initializeManagedReleaseBrowserAfterSwap
	);

	const boundSwitchDocuments = new WeakSet();

	const OUTLINE_BUTTON_CLASS =
		'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline';

	function removeHiddenInput(form, name) {
		const input = form.querySelector(
			'input[type="hidden"][name="' + name + '"]'
		);
		if (input) {
			input.remove();
		}
	}

	function clearHiddenInputs(form, names) {
		names.forEach((name) => removeHiddenInput(form, name));
	}

	function clearSwitchConfirmation(form) {
		clearHiddenInputs(form, [
			'confirm_switch',
			'artifact_identity',
			'artifact_sha256',
			'confirmed_release_identity',
			'confirmed_release_tag',
			'confirmed_release_version',
			'confirmed_release_nonce',
			'confirmed_release_older',
			'confirmed_installed_version',
			'confirm_older_release',
			'confirmed_older_release_identity',
			'confirmed_older_release_tag',
			'confirmed_older_release_nonce',
		]);
	}

	function submitTransitionForm(
		form,
		submitter,
		confirmed,
		confirmedKey,
		fallbackKey,
		clearConfirmation
	) {
		if (confirmed) {
			form.dataset[confirmedKey] = '1';
		} else {
			form.dataset[fallbackKey] = '1';
			clearConfirmation(form);
		}
		if (typeof form.requestSubmit === 'function') {
			if (
				submitter &&
				(submitter.form === form || form.contains?.(submitter))
			) {
				form.requestSubmit(submitter);
			} else {
				form.requestSubmit();
			}
			return;
		}
		form.submit();
	}

	function submitSwitchForm(form, submitter, confirmed) {
		submitTransitionForm(
			form,
			submitter,
			confirmed,
			'ranBoosterSwitchConfirmed',
			'ranBoosterSwitchNativeFallback',
			clearSwitchConfirmation
		);
	}

	// The shared package error is reused: once this check rewrites or hides it,
	// an earlier Save failure's key and pointer no longer describe it.
	function releaseSharedNotice(sharedNotice) {
		sharedNotice.removeAttribute('data-feedback-key');
		sharedNotice.removeAttribute('data-ran-booster-feedback-taken');
		window.ranBoosterFeedback?.consume?.();
	}

	function ensureNoticeActions(notice, content) {
		let actions = notice.querySelector?.(
			'[data-ran-booster-ui-notice-actions]'
		);
		if (actions) {
			return actions;
		}
		actions = document.createElement('div');
		actions.className = 'ran-wp-ui-notice__actions';
		actions.setAttribute('data-ran-booster-ui-notice-actions', '');
		const after =
			content ||
			notice.querySelector?.('[data-ran-booster-ui-notice-content]');
		if (after && after !== notice && typeof after.after === 'function') {
			after.after(actions);
		} else {
			notice.appendChild(actions);
		}
		return actions;
	}

	function hideSwitchPreflightError() {
		const sharedNotice = document.getElementById(
			'ran-booster-package-mutation-error'
		);
		if (sharedNotice) {
			const primary = sharedNotice.querySelector(
				'[data-ran-booster-ui-notice-primary]'
			);
			if (primary) {
				primary.replaceChildren();
			}
			const actions = sharedNotice.querySelector?.(
				'[data-ran-booster-ui-notice-actions]'
			);
			if (actions) {
				actions.replaceChildren();
				actions.hidden = true;
			}
			sharedNotice.hidden = true;
			releaseSharedNotice(sharedNotice);
		}
		document
			.querySelectorAll('[data-ran-booster-switch-preflight-error]')
			.forEach(function (node) {
				node.remove();
			});
	}

	function showSwitchPreflightError(
		form,
		data,
		fallbackMessage = '',
		clearConfirmation = clearSwitchConfirmation
	) {
		const { __ } = wp.i18n;
		const fallback =
			fallbackMessage ||
			__(
				'Published releases could not be checked. No package was installed and no package settings were changed.',
				'ran-booster'
			);
		const appendRetry = (target) => {
			if (typeof form.requestSubmit !== 'function') {
				return;
			}
			const button = document.createElement('button');
			button.type = 'button';
			button.className = `${OUTLINE_BUTTON_CLASS} is-compact ran-wp-ui-notice__action-button`;
			button.setAttribute('data-ran-booster-switch-retry', '');
			button.textContent = __('Try again', 'ran-booster');
			button.addEventListener('click', function () {
				if (button.disabled) {
					return;
				}
				button.disabled = true;
				clearConfirmation(form);
				form.requestSubmit();
			});
			target.appendChild(button);
		};
		const sharedNotice = document.getElementById(
			'ran-booster-package-mutation-error'
		);
		if (sharedNotice) {
			const primary = sharedNotice.querySelector(
				'[data-ran-booster-ui-notice-primary]'
			);
			if (primary) {
				primary.replaceChildren();
				replaceWithFragmentChildren(primary, data, fallback);
				const actions = ensureNoticeActions(sharedNotice);
				actions.replaceChildren();
				appendRetry(actions);
				actions.hidden = actions.children.length === 0;
				sharedNotice.hidden = false;
				window.ranBoosterAnnounce?.(
					primary.textContent || fallback,
					'assertive',
					sharedNotice
				);
				releaseSharedNotice(sharedNotice);
				sharedNotice.scrollIntoView?.({ block: 'nearest' });
				sharedNotice.focus?.();
				return;
			}
		}

		const switchPanel = form.closest?.(
			'[data-ran-booster-switch-to-releases-panel]'
		);
		const host =
			switchPanel?.querySelector?.(
				'[data-ran-booster-switch-releases-step="check"]'
			) || form.parentNode;
		if (!host) {
			return;
		}
		let notice;
		let target;
		if (typeof window.ranBoosterNotice?.create === 'function') {
			const created = window.ranBoosterNotice.create('error', {
				className: 'ran-booster-switch-preflight-error',
				scope: 'global',
			});
			notice = created.host;
			target = created.content;
		} else {
			notice = document.createElement('div');
			target = notice;
		}
		notice.setAttribute('role', 'alert');
		notice.setAttribute('tabindex', '-1');
		notice.setAttribute('data-ran-booster-switch-preflight-error', '');
		const paragraph = document.createElement('p');
		replaceWithFragmentChildren(paragraph, data, fallback);
		target.appendChild(paragraph);
		if (typeof form.requestSubmit === 'function') {
			const actions = ensureNoticeActions(notice, target);
			appendRetry(actions);
			actions.hidden = actions.children.length === 0;
		}
		host.prepend(notice);
		notice.focus?.();
	}

	function getReleaseChannelRadios(form) {
		const seen = new Set();
		const radios = [];
		const add = (radio) => {
			if (radio && !seen.has(radio)) {
				seen.add(radio);
				radios.push(radio);
			}
		};
		form.querySelectorAll?.('input[name="release_channel"]').forEach(add);
		if (form.id) {
			document
				.querySelectorAll?.(
					'input[name="release_channel"][form="' + form.id + '"]'
				)
				.forEach(add);
		}
		return radios;
	}

	function getSelectedReleaseChannel(form) {
		const checked =
			form.querySelector?.('input[name="release_channel"]:checked') ||
			(form.id
				? document.querySelector?.(
						'input[name="release_channel"][form="' +
							form.id +
							'"]:checked'
					)
				: null);
		return checked ? checked.value : 'stable';
	}

	function readExpectedPackageFields(form) {
		return {
			expected_type:
				form.querySelector('input[name="expected_type"]')?.value || '',
			expected_identifier:
				form.querySelector('input[name="expected_identifier"]')
					?.value || '',
			expected_source_revision:
				form.querySelector('input[name="expected_source_revision"]')
					?.value || '',
		};
	}

	function cleanSwitchConfirmationUrl() {
		if (
			typeof window.history?.replaceState !== 'function' ||
			!window.location?.href
		) {
			return;
		}
		try {
			const url = new URL(window.location.href);
			if (
				url.searchParams.get('ran_booster_release_result') !==
					'switch_choose' &&
				url.searchParams.get('ran_booster_switch_releases_open') !== '1'
			) {
				return;
			}
			[
				'ran_booster_release_result',
				'ran_booster_release_success',
				'ran_booster_release_type',
				'ran_booster_release_package',
				'ran_booster_release_channel',
				'ran_booster_release_reason',
				'ran_booster_release_detail',
				'ran_booster_release_result_nonce',
				'ran_booster_switch_releases_open',
			].forEach((param) => url.searchParams.delete(param));
			window.history.replaceState(window.history.state, '', url);
		} catch {
			// Ignore non-hierarchical locations in synthetic test environments.
		}
	}

	function resetSwitchReleasesStepToCheck(panel, options = {}) {
		if (!panel) {
			return;
		}
		const checkStep = panel.querySelector?.(
			'[data-ran-booster-switch-releases-step="check"]'
		);
		const confirmStep = panel.querySelector?.(
			'[data-ran-booster-switch-releases-step="confirm"]'
		);
		const fromHeight = options.animate ? switchPanelHeight(panel) : 0;
		if (confirmStep) {
			confirmStep.replaceChildren();
			confirmStep.hidden = true;
		}
		if (checkStep) {
			checkStep.hidden = false;
		}
		easeSwitchPanelHeight(panel, fromHeight);
		const form = panel.querySelector?.('.ran-booster-release-switch-form');
		if (form) {
			removeHiddenInput(form, 'switch_release_choice');
			clearSwitchConfirmation(form);
		}
		cleanSwitchConfirmationUrl();
	}

	function closeSwitchToReleasesDisclosure(panel, options = {}) {
		resetSwitchReleasesStepToCheck(panel);
		const host =
			panel?.closest?.(
				'[data-ran-booster-ui-disclosure="package-switch-to-releases"]'
			) ||
			document.querySelector?.(
				'[data-ran-booster-ui-disclosure="package-switch-to-releases"]'
			);
		if (!host) {
			syncSwitchToReleasesOpenLocks(document);
			return;
		}
		const details = findDisclosureFallbackDetails(host);
		let trigger = null;
		if (details) {
			details.open = false;
			details.removeAttribute?.('open');
			trigger = details.querySelector?.('summary') || null;
		} else {
			const expandedTrigger = findDisclosureTrigger(
				host,
				'[aria-expanded="true"]'
			);
			trigger = expandedTrigger || findDisclosureTrigger(host);
			if (expandedTrigger) {
				expandedTrigger.click?.();
			}
		}
		syncSwitchToReleasesOpenLocks(document);
		if (options.focusTrigger) {
			trigger?.focus?.();
		}
	}

	function gateSwitchConsent(checkbox, button) {
		if (!checkbox || !button) {
			return;
		}
		// The box is locked while the switch submits, so a pressed button is
		// never disabled under its progress state.
		const sync = () => {
			button.disabled = !checkbox.checked;
		};
		sync();
		checkbox.addEventListener('change', sync);
	}

	function isDialogSubmitting(body, outerForm = null) {
		if (outerForm && switchProgress.has(outerForm)) {
			return true;
		}
		return Array.from(body?.querySelectorAll?.('form') || []).some(
			(candidate) =>
				switchProgress.has(candidate) ||
				candidate.getAttribute?.('aria-busy') === 'true'
		);
	}

	function closeDialogOnEnd(handle, succeeded) {
		if (succeeded) {
			handle?.close?.();
		} else if (typeof handle?.teardown === 'function') {
			handle.teardown();
		} else {
			handle?.close?.();
		}
	}

	function wireSwitchDialogForms(dialog) {
		const cancelBtn = dialog.footer?.querySelector?.(
			'[data-ran-booster-switch-dialog-cancel]'
		);
		const forms = Array.from(
			dialog.body.querySelectorAll?.(
				'form.ran-booster-switch-confirmation__form'
			) || []
		);
		const targetRadios = Array.from(
			dialog.body.querySelectorAll?.(
				'[data-ran-booster-switch-target-radio]'
			) || []
		);
		if (targetRadios.length > 0 && forms[0]) {
			const primaryForm = forms[0];
			const hiddenHost = primaryForm.querySelector?.(
				'[data-ran-booster-switch-choice-hidden]'
			);
			const noticeSlot = dialog.body.querySelector?.(
				'[data-ran-booster-switch-notice-slot]'
			);
			const consent = primaryForm.querySelector?.(
				'[data-ran-booster-switch-consent]'
			);
			const consentLabel = primaryForm.querySelector?.(
				'[data-ran-booster-switch-consent-label]'
			);
			const submitBtn = primaryForm.id
				? dialog.footer?.querySelector?.(
						`button[type="submit"][form="${primaryForm.id}"]`
					)
				: null;
			const transitionCard = dialog.body.querySelector?.(
				'[data-ran-booster-transition-card]'
			);
			const applyChoice = (radio) => {
				const index =
					radio.getAttribute(
						'data-ran-booster-switch-target-radio'
					) ||
					radio.value ||
					'0';
				const label = radio.getAttribute('data-choice-label') || '';
				const tone = radio.getAttribute('data-choice-tone') || 'amber';
				const olderField =
					radio.getAttribute('data-choice-older-field') || '';
				const consentText =
					radio.getAttribute('data-choice-consent-label') || '';
				const fieldsTpl = dialog.body.querySelector?.(
					`template[data-ran-booster-switch-choice-fields="${index}"]`
				);
				if (hiddenHost && fieldsTpl?.content) {
					hiddenHost.replaceChildren(
						fieldsTpl.content.cloneNode(true)
					);
				}
				const noticeTpl = dialog.body.querySelector?.(
					`template[data-ran-booster-switch-choice-notice="${index}"]`
				);
				if (noticeSlot && noticeTpl?.content) {
					const hasNotice =
						(noticeTpl.content.children?.length || 0) > 0;
					noticeSlot.replaceChildren(
						...(hasNotice
							? [noticeTpl.content.cloneNode(true)]
							: [])
					);
				}
				if (consent) {
					consent.checked = false;
					if (olderField) {
						consent.setAttribute('name', olderField);
						consent.setAttribute('value', '1');
					} else {
						consent.removeAttribute('name');
						consent.removeAttribute('value');
					}
				}
				if (consentLabel && consentText) {
					consentLabel.textContent = consentText;
				}
				if (submitBtn) {
					if (label) {
						submitBtn.textContent = label;
					}
					submitBtn.classList?.toggle(
						'ran-booster-button--caution',
						tone === 'amber'
					);
					submitBtn.classList?.toggle(
						'ran-booster-button--danger',
						tone === 'danger'
					);
					submitBtn.disabled = true;
					submitBtn.removeAttribute?.('aria-disabled');
				}
				if (transitionCard) {
					transitionCard.classList?.remove(
						'is-tone-mist',
						'is-tone-sage',
						'is-tone-amber',
						'is-tone-danger'
					);
					transitionCard.classList?.add(`is-tone-${tone}`);
					transitionCard.setAttribute(
						'data-ran-booster-transition-tone',
						tone
					);
				}
				dialog.handle?.setTone?.(tone);
			};
			targetRadios.forEach((radio) => {
				radio.addEventListener('change', () => {
					if (radio.checked) {
						applyChoice(radio);
					}
				});
			});
		}
		forms.forEach((dialogForm) => {
			const submitBtn =
				(dialogForm.id
					? dialog.footer?.querySelector?.(
							`button[type="submit"][form="${dialogForm.id}"]`
						)
					: null) ||
				dialogForm.querySelector?.('button[type="submit"]');
			const consent = dialogForm.querySelector?.(
				'[data-ran-booster-switch-consent]'
			);
			gateSwitchConsent(consent, submitBtn);
			dialogForm.addEventListener(
				'submit',
				(submitEvent) => {
					if (submitEvent.defaultPrevented) {
						return;
					}
					if (switchProgress.has(dialogForm)) {
						submitEvent.preventDefault();
						submitEvent.stopPropagation();
						return;
					}
					if (
						submitBtn?.disabled ||
						submitBtn?.getAttribute?.('aria-disabled') === 'true'
					) {
						submitEvent.preventDefault();
						return;
					}
					const otherButtons = Array.from(
						dialog.body.querySelectorAll?.(
							'button[type="submit"], [data-ran-booster-switch-consent], [data-ran-booster-switch-target-radio]'
						) || []
					).concat([cancelBtn]);
					holdSwitchProgress(dialogForm, submitBtn, {
						event: submitEvent,
						others: otherButtons.filter(
							(node) => node && node !== submitBtn
						),
						onEnd: ({ succeeded } = {}) => {
							closeDialogOnEnd(dialog.handle, succeeded);
						},
					});
				},
				true
			);
		});
	}

	async function runTransitionPreflightSubmit(event, spec) {
		if (event.defaultPrevented) {
			return;
		}
		const form = event.target;
		if (!form?.matches?.(spec.formSelector)) {
			return;
		}
		if (form.dataset[spec.confirmedKey] === '1') {
			delete form.dataset[spec.confirmedKey];
			noteSwitchProgressSubmit(event);
			return;
		}
		if (form.dataset[spec.fallbackKey] === '1') {
			delete form.dataset[spec.fallbackKey];
			return;
		}
		const submitter = event.submitter || spec.findSubmitter(form);
		if (form.dataset[spec.checkingKey] === '1') {
			event.preventDefault();
			event.stopPropagation();
			return;
		}
		if (
			submitter?.disabled ||
			submitter?.getAttribute('aria-disabled') === 'true'
		) {
			event.preventDefault();
			return;
		}
		spec.beforePreflight?.(form);
		if (typeof window.fetch !== 'function') {
			return;
		}
		const request = spec.buildRequest(form);
		if (!request) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();
		hideSwitchPreflightError();

		const lockedControls = spec
			.controlsToLock(form)
			.filter((control) => control && !control.disabled);
		lockedControls.forEach((control) => {
			control.disabled = true;
		});
		form.dataset[spec.checkingKey] = '1';
		const checking = wp.i18n.__('Checking…', 'ran-booster');
		const progress = holdSwitchProgress(form, submitter, {
			label: checking,
			message: checking,
			others: spec.progressOthers ? spec.progressOthers(form) : [],
		});

		let result;
		try {
			result = await postHtmxFragment(
				request.url,
				{
					...readExpectedPackageFields(form),
					...request.fields,
				},
				request.selector,
				request.marker || ''
			);
		} finally {
			lockedControls.forEach((control) => {
				control.disabled = false;
			});
			delete form.dataset[spec.checkingKey];
			if (progress) {
				releaseSwitchProgress(form);
			}
		}

		if (!result.ok || !result.fragment) {
			spec.onFailure(form, null, result.status);
			return;
		}
		spec.onFragment(form, submitter, result.fragment, request);
	}

	function handleReleaseSwitchSubmit(event) {
		return runTransitionPreflightSubmit(event, {
			formSelector:
				'.ran-booster-release-switch-form[data-ran-booster-switch-preflight-url]',
			confirmedKey: 'ranBoosterSwitchConfirmed',
			fallbackKey: 'ranBoosterSwitchNativeFallback',
			checkingKey: 'ranBoosterSwitchChecking',
			findSubmitter: (form) =>
				document.querySelector(
					'[data-ran-booster-use-releases][form="' + form.id + '"]'
				),
			beforePreflight: (form) =>
				removeHiddenInput(form, 'switch_release_choice'),
			buildRequest(form) {
				const url =
					form.getAttribute(
						'data-ran-booster-switch-preflight-url'
					) || '';
				let nonces = {};
				try {
					nonces =
						JSON.parse(
							form.getAttribute(
								'data-ran-booster-switch-preflight-nonces'
							) || '{}'
						) || {};
				} catch {
					nonces = {};
				}
				const channel = getSelectedReleaseChannel(form);
				const nonce =
					typeof nonces[channel] === 'string' ? nonces[channel] : '';
				if (!url || !nonce) {
					return null;
				}
				const release = selectedSwitchRelease(
					form.closest?.(
						'[data-ran-booster-switch-to-releases-panel]'
					)
				);
				const isLatest = !release || release.latest_eligible === true;
				return {
					url,
					channel,
					release,
					selector:
						'[data-ran-booster-switch-dialog-fragment], [data-ran-booster-switch-preflight-error-fragment]',
					fields: {
						action:
							form.getAttribute(
								'data-ran-booster-switch-preflight-action'
							) || 'ran_booster_release_switch_preflight',
						release_channel: channel,
						switch_release_choice: 'latest',
						is_latest_eligible: isLatest ? '1' : '0',
						...(release
							? {
									release_id: String(release.release_id),
									release_tag: release.tag,
								}
							: {}),
						_wpnonce: nonce,
					},
				};
			},
			controlsToLock: (form) => getReleaseChannelRadios(form),
			progressOthers: (form) => {
				const panel = form.closest?.(
					'[data-ran-booster-switch-to-releases-panel]'
				);
				return [
					panel?.querySelector?.(
						'[data-ran-booster-switch-releases-cancel]'
					),
					panel?.querySelector?.('[data-ran-booster-switch-recheck]'),
				];
			},
			onFailure(form, fragment, status = 0) {
				removeHiddenInput(form, 'switch_release_choice');
				showSwitchPreflightError(
					form,
					fragment,
					htmxFragmentError(status)
				);
			},
			onFragment(form, submitter, fragment, request) {
				if (
					fragment.matches?.(
						'[data-ran-booster-switch-preflight-error-fragment]'
					)
				) {
					removeHiddenInput(form, 'switch_release_choice');
					showSwitchPreflightError(form, fragment);
					return;
				}
				if (getSelectedReleaseChannel(form) !== request.channel) {
					return;
				}
				const panel = form.closest?.(
					'[data-ran-booster-switch-to-releases-panel]'
				);
				const host =
					panel?.querySelector?.(
						'[data-ran-booster-switch-releases-step="confirm"]'
					) || null;
				const dialog = openFragmentDialog(submitter, host, fragment, {
					canClose: (body) => !isDialogSubmitting(body, form),
					onClose() {
						clearSwitchConfirmation(form);
						cleanSwitchConfirmationUrl();
					},
				});
				if (!dialog) {
					submitSwitchForm(form, submitter, false);
					return;
				}
				wireSwitchDialogForms(dialog);
			},
		});
	}

	function getReturnBranchInput(panel) {
		return (
			panel?.querySelector?.('#ran-booster-return-target-branch') ||
			panel?.querySelector?.('input[name="target_branch"]') ||
			null
		);
	}

	function clearReturnBranchFieldError(panel) {
		const indicator = panel?.querySelector?.(
			'[data-ran-booster-return-branch-error]'
		);
		const branchInput = getReturnBranchInput(panel);
		if (indicator) {
			const textEl =
				indicator.querySelector?.(
					'[data-ran-booster-return-branch-error-text]'
				) || indicator.querySelector?.('span');
			if (textEl) {
				textEl.textContent = '';
			}
			indicator.hidden = true;
		}
		if (branchInput) {
			branchInput.removeAttribute?.('aria-invalid');
			if (indicator?.id) {
				const ids = (
					branchInput.getAttribute?.('aria-describedby') || ''
				)
					.split(/\s+/)
					.filter((token) => token && token !== indicator.id);
				if (ids.length) {
					branchInput.setAttribute?.(
						'aria-describedby',
						ids.join(' ')
					);
				} else {
					branchInput.removeAttribute?.('aria-describedby');
				}
			}
		}
	}

	function resetReturnLookupStatusElement(panel) {
		const statusEl = panel?.querySelector?.(
			'[data-ran-booster-return-lookup-status]'
		);
		if (!statusEl) {
			return null;
		}
		statusEl.replaceChildren();
		statusEl.classList?.toggle?.('is-ok', false);
		statusEl.classList?.toggle?.('is-error', false);
		statusEl.hidden = true;
		return statusEl;
	}

	function setReturnBranchFieldError(panel, content, fallbackMessage) {
		const indicator = panel?.querySelector?.(
			'[data-ran-booster-return-branch-error]'
		);
		if (!indicator) {
			setReturnLookupStatus(panel, 'error', content, fallbackMessage);
			return;
		}
		resetReturnLookupStatusElement(panel);
		const textEl =
			indicator.querySelector?.(
				'[data-ran-booster-return-branch-error-text]'
			) || indicator.querySelector?.('span');
		replaceWithFragmentChildren(
			textEl || indicator,
			content,
			fallbackMessage
		);
		indicator.hidden = false;
		const branchInput = getReturnBranchInput(panel);
		if (branchInput) {
			branchInput.setAttribute?.('aria-invalid', 'true');
			if (indicator.id) {
				const ids = (
					branchInput.getAttribute?.('aria-describedby') || ''
				)
					.split(/\s+/)
					.filter(Boolean);
				if (!ids.includes(indicator.id)) {
					branchInput.setAttribute?.(
						'aria-describedby',
						[indicator.id, ...ids].join(' ')
					);
				}
			}
			branchInput.focus?.();
		}
	}

	function setReturnLookupStatus(panel, state, content, fallbackMessage) {
		if (state === 'clear' || state === 'ok') {
			clearReturnBranchFieldError(panel);
		}
		const statusEl = resetReturnLookupStatusElement(panel);
		if (!statusEl || state === 'clear') {
			return;
		}
		if (state === 'ok') {
			statusEl.classList?.toggle?.('is-ok', true);
			replaceWithFragmentChildren(statusEl, content, '');
			const text = (statusEl.textContent || '').trim();
			statusEl.hidden = !text;
			if (text) {
				window.ranBoosterAnnounce?.(text, 'polite', statusEl);
			}
			return;
		}
		statusEl.classList?.toggle?.('is-error', true);
		replaceWithFragmentChildren(statusEl, content, fallbackMessage);
		statusEl.hidden = false;
		const errorText = (
			statusEl.textContent ||
			fallbackMessage ||
			''
		).trim();
		if (errorText) {
			window.ranBoosterAnnounce?.(errorText, 'assertive', statusEl);
		}
	}

	function applyReturnLookupFragment(
		panel,
		branchInput,
		fragment,
		fallbackMessage
	) {
		const state =
			fragment?.getAttribute?.('data-ran-booster-return-lookup-state') ||
			'error';
		if (state === 'ok') {
			const resolvedBranch =
				fragment.getAttribute?.(
					'data-ran-booster-return-resolved-branch'
				) || '';
			if (branchInput && !branchInput.value.trim() && resolvedBranch) {
				branchInput.value = resolvedBranch;
			}
			setReturnLookupStatus(panel, 'ok', fragment);
			return;
		}
		if (state === 'field_error') {
			setReturnBranchFieldError(panel, fragment, fallbackMessage);
			return;
		}
		clearReturnBranchFieldError(panel);
		setReturnLookupStatus(panel, 'error', fragment, fallbackMessage);
	}

	function cleanReturnConfirmationUrl() {
		if (
			typeof window.history?.replaceState !== 'function' ||
			!window.location?.href
		) {
			return;
		}
		try {
			const url = new URL(window.location.href);
			if (
				url.searchParams.get('ran_booster_release_result') !==
				'return_choose'
			) {
				return;
			}
			[
				'ran_booster_release_result',
				'ran_booster_release_success',
				'ran_booster_release_type',
				'ran_booster_release_package',
				'ran_booster_release_channel',
				'ran_booster_release_reason',
				'ran_booster_release_detail',
				'ran_booster_return_branch',
				'ran_booster_release_result_nonce',
			].forEach((param) => url.searchParams.delete(param));
			window.history.replaceState(window.history.state, '', url);
		} catch {
			// Ignore non-hierarchical locations in synthetic test environments.
		}
	}

	const RETURN_CONFIRMATION_FIELDS = [
		'confirm_return',
		'confirmed_branch',
		'confirmed_commit',
		'confirmed_branch_version',
		'confirmed_installed_version',
		'confirmed_branch_older',
		'confirmed_return_nonce',
		'confirm_older_branch',
	];

	function clearReturnConfirmation(form) {
		if (form) {
			clearHiddenInputs(form, RETURN_CONFIRMATION_FIELDS);
		}
	}

	function submitReturnForm(form, confirmed) {
		submitTransitionForm(
			form,
			null,
			confirmed,
			'ranBoosterReturnConfirmed',
			'ranBoosterReturnNativeFallback',
			clearReturnConfirmation
		);
	}

	function mountReturnReadinessStep(form, fragment) {
		const panel = form.closest?.(
			'[data-ran-booster-switch-to-branch-panel]'
		);
		const chooseStep = panel?.querySelector?.(
			'[data-ran-booster-return-step="choose"]'
		);
		const confirmStep = panel?.querySelector?.(
			'[data-ran-booster-return-step="confirm"]'
		);
		if (!panel || !confirmStep) {
			return;
		}
		const list = fragment.querySelector?.(
			'[data-ran-booster-return-readiness-list]'
		);
		const webhookRows = panel
			.querySelector?.('[data-ran-booster-return-webhook-readiness]')
			?.content?.cloneNode?.(true)?.children;
		if (list && webhookRows?.length) {
			list.append(...Array.from(webhookRows));
		}
		transitionSwitchPanel(panel, () => {
			confirmStep.replaceChildren(fragment);
			if (chooseStep) {
				chooseStep.hidden = true;
			}
			confirmStep.hidden = false;
		});
		const heading = confirmStep.querySelector?.(
			'.ran-booster-return-readiness__heading'
		);
		focusSwitchStep(heading);

		const changeBranch = confirmStep.querySelector?.(
			'[data-ran-booster-return-change-branch]'
		);
		changeBranch?.addEventListener('click', () => {
			if (!switchProgress.has(form)) {
				resetReturnStepToChoose(panel, { focusBranch: true });
			}
		});
		const review = confirmStep.querySelector?.(
			'[data-ran-booster-return-review]'
		);
		const host = confirmStep.querySelector?.(
			'[data-ran-booster-return-dialog-host]'
		);
		const dialogTpl = confirmStep.querySelector?.(
			'[data-ran-booster-return-dialog-template]'
		);
		review?.addEventListener('click', () => {
			if (!dialogTpl?.content) {
				submitReturnForm(form, false);
				return;
			}
			const clone = document.createElement('div');
			clone.setAttribute(
				'data-ran-booster-dialog-title',
				dialogTpl.getAttribute('data-ran-booster-dialog-title') || ''
			);
			clone.setAttribute(
				'data-ran-booster-dialog-tone',
				dialogTpl.getAttribute('data-ran-booster-dialog-tone') || ''
			);
			clone.append(dialogTpl.content.cloneNode(true));
			const dialog = openFragmentDialog(review, host, clone, {
				canClose: (body) => !isDialogSubmitting(body, form),
				onClose() {
					clearReturnConfirmation(form);
					cleanReturnConfirmationUrl();
				},
			});
			if (!dialog) {
				submitReturnForm(form, false);
				return;
			}
			wireSwitchDialogForms(dialog);
		});
	}

	function resetReturnStepToChoose(panel, options = {}) {
		if (!panel) {
			return;
		}
		const chooseStep = panel.querySelector?.(
			'[data-ran-booster-return-step="choose"]'
		);
		const confirmStep = panel.querySelector?.(
			'[data-ran-booster-return-step="confirm"]'
		);
		const fromHeight = options.focusBranch ? switchPanelHeight(panel) : 0;
		if (
			confirmStep &&
			!panel.querySelector?.(
				'[data-ran-booster-return-webhook-readiness]'
			)
		) {
			const existingItems = Array.from(
				confirmStep.querySelectorAll?.(
					'.ran-booster-readiness-list > li'
				) || []
			).slice(2);
			if (existingItems.length > 0) {
				const tpl = document.createElement('template');
				tpl.setAttribute(
					'data-ran-booster-return-webhook-readiness',
					''
				);
				existingItems.forEach((item) => {
					const clone = item.cloneNode?.(true);
					if (clone && tpl.content?.appendChild) {
						tpl.content.appendChild(clone);
					}
				});
				panel.appendChild?.(tpl);
			}
		}
		if (confirmStep) {
			confirmStep.replaceChildren();
			confirmStep.hidden = true;
		}
		if (chooseStep) {
			chooseStep.hidden = false;
		}
		easeSwitchPanelHeight(panel, fromHeight);
		clearReturnConfirmation(
			panel.querySelector?.('.ran-booster-release-return-form')
		);
		cleanReturnConfirmationUrl();
		if (options.focusBranch) {
			focusSwitchStep(
				panel.querySelector?.('input[name="target_branch"]')
			);
		}
	}

	function closeSwitchToBranchDisclosure(panel, options = {}) {
		resetReturnStepToChoose(panel);
		const host =
			panel?.closest?.(
				'[data-ran-booster-ui-disclosure="package-switch-to-branch"]'
			) ||
			document.querySelector?.(
				'[data-ran-booster-ui-disclosure="package-switch-to-branch"]'
			);
		if (!host) {
			syncSwitchToBranchOpenLocks(document);
			return;
		}
		const details = host.querySelector?.('details');
		let trigger = null;
		if (details) {
			details.open = false;
			details.removeAttribute?.('open');
			trigger = details.querySelector?.('summary') || null;
		} else {
			const expandedTrigger = findDisclosureTrigger(
				host,
				'[aria-expanded="true"]'
			);
			trigger = expandedTrigger || findDisclosureTrigger(host);
			if (expandedTrigger) {
				expandedTrigger.click?.();
			}
		}
		syncSwitchToBranchOpenLocks(document);
		if (options.focusTrigger) {
			trigger?.focus?.();
		}
	}

	function wireReturnConfirmation(panel, confirmContainer) {
		if (!confirmContainer) {
			return;
		}
		const consent = confirmContainer.querySelector?.(
			'[data-ran-booster-switch-consent]'
		);
		const confirmSubmit = confirmContainer.querySelector?.(
			'[data-ran-booster-return-confirm-submit]'
		);
		gateSwitchConsent(consent, confirmSubmit);
		const changeBranch = confirmContainer.querySelector?.(
			'[data-ran-booster-return-change-branch]'
		);
		const cancelControl = confirmContainer.querySelector?.(
			'[data-ran-booster-return-cancel]'
		);
		const confirmForm = confirmContainer.querySelector?.(
			'.ran-booster-switch-confirmation__form'
		);
		if (
			confirmForm &&
			confirmSubmit &&
			confirmForm.dataset?.ranBoosterConfirmProgressBound !== '1'
		) {
			if (confirmForm.dataset) {
				confirmForm.dataset.ranBoosterConfirmProgressBound = '1';
			}
			confirmForm.addEventListener(
				'submit',
				(event) => {
					if (event.defaultPrevented) {
						return;
					}
					if (switchProgress.has(confirmForm)) {
						event.preventDefault();
						event.stopPropagation();
						return;
					}
					if (
						confirmSubmit.disabled ||
						confirmSubmit.getAttribute?.('aria-disabled') === 'true'
					) {
						event.preventDefault();
						return;
					}
					holdSwitchProgress(confirmForm, confirmSubmit, {
						event,
						others: [consent, changeBranch, cancelControl],
					});
				},
				true
			);
		}
		if (changeBranch && changeBranch.dataset?.ranBoosterBound !== '1') {
			if (changeBranch.dataset) {
				changeBranch.dataset.ranBoosterBound = '1';
			}
			changeBranch.addEventListener('click', (event) => {
				event.preventDefault();
				resetReturnStepToChoose(panel, { focusBranch: true });
			});
		}
	}

	async function runReturnBranchLookup(form, lookupButton) {
		const panel = form.closest?.(
			'[data-ran-booster-switch-to-branch-panel]'
		);
		const url =
			form.getAttribute?.('data-ran-booster-return-preflight-url') || '';
		const nonce =
			form.getAttribute?.('data-ran-booster-return-preflight-nonce') ||
			'';
		if (
			!panel ||
			!url ||
			!nonce ||
			typeof window.fetch !== 'function' ||
			form.dataset?.ranBoosterReturnChecking === '1'
		) {
			return false;
		}
		setReturnLookupStatus(panel, 'clear');

		const branchInput = form.querySelector?.('input[name="target_branch"]');
		const useBranchButton = panel.querySelector?.(
			'[data-ran-booster-use-branch]'
		);
		const inputLocked = Boolean(branchInput && !branchInput.disabled);
		if (inputLocked) {
			branchInput.disabled = true;
		}
		form.dataset.ranBoosterReturnChecking = '1';
		const progress = lookupButton
			? holdSwitchProgress(form, lookupButton, {
					others: [useBranchButton],
				})
			: null;

		let result;
		try {
			const rawBranch =
				typeof branchInput?.value === 'string'
					? branchInput.value.trim()
					: '';
			result = await postHtmxFragment(
				url,
				{
					...readExpectedPackageFields(form),
					action:
						form.getAttribute?.(
							'data-ran-booster-return-lookup-action'
						) || 'ran_booster_branch_return_lookup',
					target_branch: rawBranch,
					_wpnonce: nonce,
				},
				'[data-ran-booster-return-lookup-fragment]',
				'data-ran-booster-return-lookup-fragment'
			);
		} finally {
			if (inputLocked) {
				branchInput.disabled = false;
			}
			delete form.dataset.ranBoosterReturnChecking;
			if (progress) {
				releaseSwitchProgress(form);
			}
		}

		const fallbackMessage = htmxFragmentError(
			result.status,
			wp.i18n.__(
				'The target branch could not be checked. No package was installed and no package settings were changed.',
				'ran-booster'
			),
			{ branch: true }
		);
		if (!result.ok || !result.fragment) {
			clearReturnBranchFieldError(panel);
			setReturnLookupStatus(panel, 'error', null, fallbackMessage);
			return true;
		}
		applyReturnLookupFragment(
			panel,
			branchInput,
			result.fragment,
			fallbackMessage
		);
		return true;
	}

	const RETURN_PREFLIGHT_SPEC = {
		formSelector:
			'.ran-booster-release-return-form[data-ran-booster-return-preflight-url]',
		confirmedKey: 'ranBoosterReturnConfirmed',
		fallbackKey: 'ranBoosterReturnNativeFallback',
		checkingKey: 'ranBoosterReturnChecking',
		findSubmitter: (form) =>
			form
				.closest?.('[data-ran-booster-switch-to-branch-panel]')
				?.querySelector?.('[data-ran-booster-use-branch]') || null,
		buildRequest(form) {
			const url =
				form.getAttribute?.('data-ran-booster-return-preflight-url') ||
				'';
			const nonce =
				form.getAttribute?.(
					'data-ran-booster-return-preflight-nonce'
				) || '';
			if (!url || !nonce) {
				return null;
			}
			const panel = form.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			const branchInput = form.querySelector?.(
				'input[name="target_branch"]'
			);
			return {
				url,
				selector:
					'[data-ran-booster-return-step-fragment], [data-ran-booster-return-lookup-fragment]',
				fields: {
					action:
						form.getAttribute?.(
							'data-ran-booster-return-preflight-action'
						) || 'ran_booster_branch_return_preflight',
					target_branch:
						typeof branchInput?.value === 'string'
							? branchInput.value.trim()
							: '',
					return_subdirectory:
						panel?.getAttribute?.(
							'data-ran-booster-return-subdirectory'
						) || '',
					_wpnonce: nonce,
				},
			};
		},
		controlsToLock: (form) => [
			form.querySelector?.('input[name="target_branch"]'),
		],
		progressOthers: (form) => [
			form.querySelector?.('[data-ran-booster-return-lookup]'),
			form.querySelector?.('[data-ran-booster-return-branch-list]'),
			form
				.closest?.('[data-ran-booster-switch-to-branch-panel]')
				?.querySelector?.('[data-ran-booster-return-cancel]'),
		],
		beforePreflight(form) {
			setReturnLookupStatus(
				form.closest?.('[data-ran-booster-switch-to-branch-panel]'),
				'clear'
			);
		},
		onFailure(form, fragment, status = 0) {
			const panel = form.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			const fallback = htmxFragmentError(
				status,
				wp.i18n.__(
					'The target branch could not be checked. No package was installed and no package settings were changed.',
					'ran-booster'
				),
				{ branch: true }
			);
			clearReturnBranchFieldError(panel);
			setReturnLookupStatus(panel, 'error', fragment, fallback);
		},
		onFragment(form, _submitter, fragment) {
			const panel = form.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			if (
				fragment.matches?.('[data-ran-booster-return-lookup-fragment]')
			) {
				applyReturnLookupFragment(
					panel,
					form.querySelector?.('input[name="target_branch"]'),
					fragment,
					wp.i18n.__(
						'The target branch could not be checked. No package was installed and no package settings were changed.',
						'ran-booster'
					)
				);
				return;
			}
			setReturnLookupStatus(panel, 'clear');
			mountReturnReadinessStep(form, fragment);
		},
	};

	function handleReturnToBranchSubmit(event) {
		if (event.defaultPrevented) {
			return;
		}
		const form = event.target;
		if (!form?.matches?.('.ran-booster-release-return-form')) {
			return;
		}
		if (
			form.dataset?.ranBoosterReturnConfirmed === '1' ||
			form.dataset?.ranBoosterReturnNativeFallback === '1'
		) {
			return runTransitionPreflightSubmit(event, RETURN_PREFLIGHT_SPEC);
		}
		const returnHost = form.closest?.(
			'[data-ran-booster-ui-disclosure="package-switch-to-branch"]'
		);
		if (
			returnHost?.getAttribute?.(
				'data-ran-booster-disclosure-disabled'
			) === 'true' ||
			event.submitter?.getAttribute?.(
				'data-ran-booster-repository-changed'
			) === '1' ||
			event.submitter?.getAttribute?.('data-ran-booster-working-copy') ===
				'1'
		) {
			event.preventDefault();
			event.stopPropagation();
			return;
		}
		if (form.dataset?.ranBoosterReturnChecking === '1') {
			event.preventDefault();
			event.stopPropagation();
			return;
		}
		if (
			event.submitter?.matches?.('[data-ran-booster-return-lookup]') &&
			form.matches?.(RETURN_PREFLIGHT_SPEC.formSelector) &&
			typeof window.fetch === 'function'
		) {
			event.preventDefault();
			event.stopPropagation();
			return runReturnBranchLookup(form, event.submitter);
		}
		if (
			event.submitter?.matches?.(
				'[data-ran-booster-return-branch-list]'
			) &&
			form.matches?.(RETURN_PREFLIGHT_SPEC.formSelector) &&
			typeof window.fetch === 'function'
		) {
			event.preventDefault();
			event.stopPropagation();
			return runReturnBranchList(form, event.submitter);
		}
		if (event.submitter?.matches?.('[data-ran-booster-branch-option]')) {
			event.preventDefault();
			event.stopPropagation();
			selectReturnBranchOption(form, event.submitter);
			return;
		}
		const panel = form.closest?.(
			'[data-ran-booster-switch-to-branch-panel]'
		);
		const submitter =
			event.submitter ||
			panel?.querySelector?.('[data-ran-booster-use-branch]') ||
			null;
		if (
			submitter?.disabled ||
			submitter?.getAttribute?.('aria-disabled') === 'true'
		) {
			event.preventDefault();
			return;
		}
		if (switchProgress.has(form)) {
			event.preventDefault();
			event.stopPropagation();
			return;
		}
		if (!submitter?.matches?.('[data-ran-booster-use-branch]')) {
			return;
		}
		// Step 2 loads in the card and the final step opens in the Dialog.
		// Without either, the server renders Step 2 on the next page.
		if (
			typeof window.ranBoosterOpenDialog === 'function' &&
			typeof window.fetch === 'function' &&
			RETURN_PREFLIGHT_SPEC.buildRequest(form)
		) {
			return runTransitionPreflightSubmit(event, RETURN_PREFLIGHT_SPEC);
		}
		holdSwitchProgress(form, submitter, {
			event,
			others: RETURN_PREFLIGHT_SPEC.progressOthers(form),
		});
	}

	function initializeSwitchToBranchPanel(scope = document) {
		if (!scope) {
			return;
		}
		if (document && !switchToBranchDocuments.has(document)) {
			switchToBranchDocuments.add(document);
			document.addEventListener(
				'click',
				(event) => {
					const lockedTarget = event.target?.closest?.(
						'[data-ran-booster-switch-locked="1"]'
					);
					if (lockedTarget) {
						event.preventDefault();
						event.stopPropagation();
						return;
					}
					const cancelControl = event.target?.closest?.(
						'[data-ran-booster-return-cancel]'
					);
					if (cancelControl) {
						const panel = cancelControl.closest?.(
							'[data-ran-booster-switch-to-branch-panel]'
						);
						if (panel) {
							event.preventDefault();
							closeSwitchToBranchDisclosure(panel, {
								focusTrigger: true,
							});
						}
					}
				},
				true
			);
			document.addEventListener(
				'submit',
				(event) => {
					const form = event.target;
					const submitter = event.submitter;
					const lockedButton =
						submitter?.getAttribute?.(
							'data-ran-booster-switch-locked'
						) === '1' ||
						Boolean(
							form?.querySelector?.(
								'[data-ran-booster-switch-locked="1"]'
							)
						);
					if (lockedButton) {
						event.preventDefault();
						event.stopPropagation();
						return;
					}
					handleDirectBranchSwitchSubmit(event);
				},
				true
			);
		}

		const panels = Array.from(
			scope.querySelectorAll?.(
				'[data-ran-booster-switch-to-branch-panel]'
			) || []
		);
		panels.forEach((panel) => {
			if (switchToBranchPanels.has(panel)) {
				return;
			}
			switchToBranchPanels.add(panel);
			const form = panel.querySelector?.(
				'.ran-booster-release-return-form'
			);
			const branchInput = form?.querySelector?.(
				'input[name="target_branch"]'
			);
			if (branchInput && form) {
				const handleBranchInputChange = () => {
					clearReturnBranchFieldError(panel);
				};
				branchInput.addEventListener('input', handleBranchInputChange);
				branchInput.addEventListener('change', handleBranchInputChange);
				const branchDoc = branchInput.ownerDocument || document;
				if (
					branchInput.getAttribute?.('aria-invalid') === 'true' &&
					!branchInput.disabled &&
					(!branchDoc.activeElement ||
						branchDoc.activeElement === branchDoc.body)
				) {
					branchInput.focus?.();
				}
				branchInput.addEventListener('keydown', (event) => {
					if (event.key !== 'Enter') {
						return;
					}
					event.preventDefault();
					const useBranchButton = panel.querySelector?.(
						'[data-ran-booster-use-branch]'
					);
					if (
						!useBranchButton ||
						useBranchButton.disabled ||
						useBranchButton.getAttribute?.('aria-disabled') ===
							'true'
					) {
						return;
					}
					if (typeof form.requestSubmit === 'function') {
						form.requestSubmit(useBranchButton);
					} else {
						form.dispatchEvent?.(
							new Event('submit', {
								bubbles: true,
								cancelable: true,
							})
						);
					}
				});
			}
			const confirmStep = panel.querySelector?.(
				'[data-ran-booster-return-step="confirm"]'
			);
			if (confirmStep && !confirmStep.hidden) {
				wireReturnConfirmation(panel, confirmStep);
			}
			const host = panel.closest?.(
				'[data-ran-booster-ui-disclosure="package-switch-to-branch"]'
			);
			if (host) {
				const syncDisabledDisclosureTrigger = () => {
					if (
						host.getAttribute(
							'data-ran-booster-disclosure-disabled'
						) !== 'true'
					) {
						return;
					}
					const describedBy =
						host.getAttribute(
							'data-ran-booster-disclosure-describedby'
						) || '';
					const detailsEl = host.querySelector?.('details');
					if (detailsEl) {
						detailsEl.open = false;
						detailsEl.removeAttribute?.('open');
					}
					const triggers = [
						host.querySelector?.('details > summary'),
						host.querySelector?.('[aria-expanded]'),
					];
					triggers.forEach((trigger) => {
						if (!trigger) {
							return;
						}
						trigger.setAttribute('aria-disabled', 'true');
						if (describedBy) {
							trigger.setAttribute(
								'aria-describedby',
								describedBy
							);
						}
					});
				};
				if (
					host.getAttribute(
						'data-ran-booster-disclosure-disabled'
					) === 'true'
				) {
					const blockDisabledDisclosure = (event) => {
						const trigger = event.target?.closest?.(
							'summary, [aria-expanded]'
						);
						if (!trigger || !host.contains(trigger)) {
							return;
						}
						if (
							event.type === 'keydown' &&
							event.key !== 'Enter' &&
							event.key !== ' ' &&
							event.key !== 'Spacebar'
						) {
							return;
						}
						event.preventDefault();
						event.stopImmediatePropagation?.();
						syncDisabledDisclosureTrigger();
					};
					host.addEventListener(
						'click',
						blockDisabledDisclosure,
						true
					);
					host.addEventListener(
						'keydown',
						blockDisabledDisclosure,
						true
					);
					syncDisabledDisclosureTrigger();
				}
				let wasOpen = isSwitchToBranchPanelOpen(document);
				const handleDisclosureChange = () => {
					syncDisabledDisclosureTrigger();
					const nowOpen = isSwitchToBranchPanelOpen(document);
					if (wasOpen && !nowOpen) {
						resetReturnStepToChoose(panel);
					}
					wasOpen = nowOpen;
					syncSwitchToBranchOpenLocks(document);
				};
				const details = host.querySelector?.('details');
				details?.addEventListener?.('toggle', handleDisclosureChange);
				if (typeof window.MutationObserver === 'function') {
					const observer = new window.MutationObserver(
						handleDisclosureChange
					);
					observer.observe(host, {
						attributes: true,
						attributeFilter: ['open', 'aria-expanded'],
						childList: true,
						subtree: true,
					});
				}
			}
		});
		syncSwitchToBranchOpenLocks(document);
		initializeDirectBranchSwitcher(scope);
	}

	const directBranchSwitchDocuments = new WeakSet();

	function filterReturnBranchPickerRows(pickerPanel, query = '') {
		const listEl = pickerPanel?.querySelector?.(
			'[data-ran-booster-branch-picker-list]'
		);
		const statusEl = pickerPanel?.querySelector?.(
			'[data-ran-booster-branch-picker-status]'
		);
		if (!listEl) {
			return;
		}
		const needle = String(query || '')
			.trim()
			.toLowerCase();
		const rows = Array.from(listEl.children || []);
		let visible = 0;
		rows.forEach((row) => {
			const name = (
				row.getAttribute?.('data-ran-booster-branch-row') ||
				row
					.querySelector?.('[data-ran-booster-branch-option]')
					?.getAttribute?.('data-ran-booster-branch-option') ||
				''
			).toLowerCase();
			const matches = !needle || name.includes(needle);
			row.hidden = !matches;
			if (matches) {
				visible += 1;
			}
		});
		listEl.hidden = visible === 0;
		if (statusEl) {
			const baseMessage =
				pickerPanel.getAttribute?.(
					'data-ran-booster-branch-picker-base-status'
				) || '';
			statusEl.classList?.remove?.('is-error');
			if (rows.length > 0 && visible === 0 && needle) {
				const msg = wp.i18n.__(
					'No listed branches match your filter. Type a branch name directly if needed.',
					'ran-booster'
				);
				statusEl.textContent = msg;
				statusEl.hidden = false;
				window.ranBoosterAnnounce?.(msg, 'polite', statusEl);
			} else {
				statusEl.textContent = baseMessage;
				statusEl.hidden = !baseMessage;
			}
		}
	}

	function selectReturnBranchOption(form, optionButton) {
		const branchName =
			optionButton?.getAttribute?.('data-ran-booster-branch-option') ||
			'';
		if (!branchName || !form) {
			return;
		}
		const branchInput = form.querySelector?.('input[name="target_branch"]');
		const pickerPanel = form.querySelector?.(
			'[data-ran-booster-return-branch-picker-panel]'
		);
		if (branchInput) {
			branchInput.value = branchName;
			branchInput.dispatchEvent?.(new Event('input', { bubbles: true }));
			branchInput.dispatchEvent?.(new Event('change', { bubbles: true }));
			branchInput.focus?.();
		}
		if (pickerPanel) {
			pickerPanel.hidden = true;
		}
	}

	async function runReturnBranchList(form, button) {
		const panel = form.closest?.(
			'[data-ran-booster-switch-to-branch-panel]'
		);
		const pickerPanel = form.querySelector?.(
			'[data-ran-booster-return-branch-picker-panel]'
		);
		const listEl = pickerPanel?.querySelector?.(
			'[data-ran-booster-branch-picker-list]'
		);
		const statusEl = pickerPanel?.querySelector?.(
			'[data-ran-booster-branch-picker-status]'
		);
		const filterInput = pickerPanel?.querySelector?.(
			'[data-ran-booster-branch-picker-filter]'
		);
		const url =
			form.getAttribute?.('data-ran-booster-return-preflight-url') || '';
		const nonce =
			form.getAttribute?.('data-ran-booster-return-preflight-nonce') ||
			'';
		if (
			!panel ||
			!pickerPanel ||
			!listEl ||
			!url ||
			!nonce ||
			form.dataset.ranBoosterReturnChecking === '1' ||
			button?.getAttribute?.('aria-disabled') === 'true'
		) {
			return false;
		}
		const { __ } = wp.i18n;
		form.dataset.ranBoosterReturnChecking = '1';
		const originalLabel = button?.textContent || '';
		if (button) {
			button.setAttribute?.('aria-busy', 'true');
			button.setAttribute?.('aria-disabled', 'true');
			button.textContent =
				button.getAttribute?.('data-ran-booster-busy-label') ||
				__('Listing…', 'ran-booster');
		}
		pickerPanel.hidden = false;
		listEl.replaceChildren();
		listEl.hidden = false;
		listEl.classList?.add?.('is-checking');
		if (statusEl) {
			const loadingMessage = __('Listing branches…', 'ran-booster');
			statusEl.classList?.remove?.('is-error');
			statusEl.textContent = loadingMessage;
			statusEl.hidden = false;
			window.ranBoosterAnnounce?.(loadingMessage, 'polite', statusEl);
		}

		let result;
		try {
			result = await postHtmxFragment(
				url,
				{
					...readExpectedPackageFields(form),
					action:
						form.getAttribute?.(
							'data-ran-booster-return-list-action'
						) || 'ran_booster_branch_return_list',
					_wpnonce: nonce,
				},
				'[data-ran-booster-return-branch-picker-fragment]',
				'data-ran-booster-return-branch-picker-fragment'
			);
		} finally {
			delete form.dataset.ranBoosterReturnChecking;
			listEl.classList?.remove?.('is-checking');
			if (button) {
				button.removeAttribute?.('aria-busy');
				button.removeAttribute?.('aria-disabled');
				button.textContent = originalLabel;
			}
		}

		if (!result.ok || !result.fragment) {
			listEl.hidden = true;
			if (statusEl) {
				const errorMessage = htmxFragmentError(
					result.status,
					__(
						'Booster could not list branches. Type a branch name directly or try again later.',
						'ran-booster'
					),
					{ branch: true }
				);
				statusEl.classList?.add?.('is-error');
				statusEl.textContent = errorMessage;
				statusEl.hidden = false;
				window.ranBoosterAnnounce?.(
					errorMessage,
					'assertive',
					statusEl
				);
			}
			return true;
		}

		const ok =
			result.fragment.getAttribute(
				'data-ran-booster-return-branch-list-ok'
			) === '1';
		const nextStatus = result.fragment.querySelector(
			'[data-ran-booster-branch-picker-status]'
		);
		const nextList = result.fragment.querySelector(
			'[data-ran-booster-branch-picker-list]'
		);
		if (statusEl && nextStatus) {
			statusEl.classList?.toggle?.('is-error', !ok);
			replaceWithFragmentChildren(statusEl, nextStatus);
			statusEl.hidden = nextStatus.hidden;
			pickerPanel.setAttribute(
				'data-ran-booster-branch-picker-base-status',
				ok ? (statusEl.textContent || '').trim() : ''
			);
			if (!statusEl.hidden && statusEl.textContent?.trim()) {
				window.ranBoosterAnnounce?.(
					statusEl.textContent.trim(),
					ok ? 'polite' : 'assertive',
					statusEl
				);
			}
		}
		if (nextList) {
			listEl.replaceChildren(...Array.from(nextList.children));
			listEl.hidden = nextList.hidden;
		} else {
			listEl.hidden = true;
		}
		if (ok) {
			if (filterInput) {
				filterInput.value = '';
			}
			filterInput?.focus?.();
		}
		return true;
	}

	function setDirectBranchSwitchError(container, content) {
		const notice = container?.querySelector?.(
			'[data-ran-booster-branch-switch-error]'
		);
		const text = container?.querySelector?.(
			'[data-ran-booster-branch-switch-error-message]'
		);
		if (!notice || !text) {
			return;
		}
		if (!content) {
			text.replaceChildren();
			notice.hidden = true;
			return;
		}
		replaceWithFragmentChildren(text, content);
		notice.hidden = false;
		const announcement = (text.textContent || '').trim();
		if (announcement) {
			window.ranBoosterAnnounce?.(announcement, 'assertive', notice);
		}
	}

	function readDirectBranchFormField(form, selector) {
		if (!form) {
			return null;
		}
		const inside = form.querySelector?.(selector);
		if (inside) {
			return inside;
		}
		if (form.id && typeof document?.querySelector === 'function') {
			const parts = selector
				.split(',')
				.map((part) => `${part.trim()}[form="${form.id}"]`)
				.join(', ');
			return document.querySelector(parts);
		}
		return null;
	}

	function directBranchSwitchBlocked(preview, form) {
		if (!preview) {
			return true;
		}
		if (
			preview.getAttribute?.('data-ran-booster-branch-paused') === '1' ||
			preview.getAttribute?.('data-ran-booster-branch-working-copy') ===
				'1'
		) {
			return true;
		}
		const policySelect = readDirectBranchFormField(
			form,
			'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
		);
		if (policySelect) {
			return (
				String(policySelect.value || '')
					.trim()
					.toLowerCase() === 'disabled'
			);
		}
		return (
			preview.getAttribute?.(
				'data-ran-booster-branch-policy-disabled'
			) === '1'
		);
	}

	function readDirectBranchPreflightSnapshot(form, branchInput, preview) {
		const read = (selector) => {
			const el = readDirectBranchFormField(form, selector);
			return el && typeof el.value === 'string' ? el.value.trim() : '';
		};
		return {
			branch: String(branchInput?.value || '').trim(),
			savedBranch: (
				preview?.getAttribute?.('data-ran-booster-saved-branch') || ''
			).trim(),
			provider: read(
				'.ran-booster-provider-input, [name="ran_booster[provider]"]'
			),
			repository: read(
				'.ran-booster-repository-input, [name="ran_booster[repository]"]'
			),
			credentialId: read(
				'.ran-booster-credential-input, [name="ran_booster[credential_id]"]'
			),
			subdirectory: read(
				'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
			),
			deploymentPolicy: read(
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
			),
		};
	}

	function directBranchPreflightSnapshotMatches(before, after) {
		return (
			before.branch === after.branch &&
			before.savedBranch === after.savedBranch &&
			before.provider === after.provider &&
			before.repository === after.repository &&
			before.credentialId === after.credentialId &&
			before.subdirectory === after.subdirectory &&
			before.deploymentPolicy === after.deploymentPolicy
		);
	}

	async function runDirectBranchSwitchPreflight(form, trigger) {
		const { __ } = wp.i18n;
		const config = window.ranBoosterRepoPicker;
		const branchInput = readDirectBranchFormField(
			form,
			'.ran-booster-branch-input'
		);
		const field =
			branchInput?.closest?.('[data-ran-booster-branch-field]') ||
			document.querySelector?.('[data-ran-booster-branch-field]');
		const preview = field?.querySelector?.(
			'[data-ran-booster-branch-change-preview]'
		);
		const host = document.querySelector?.(
			'[data-ran-booster-branch-switch-dialog-host]'
		);
		if (!branchInput || !field || !preview) {
			return;
		}

		// Fail closed if the shared Dialog host or API is unavailable; never submit unconfirmed.
		if (
			!host ||
			host.isConnected === false ||
			typeof window.ranBoosterOpenDialog !== 'function' ||
			!config?.ajaxUrl ||
			!config?.branchSwitchPreflightAction ||
			!config?.branchNonce ||
			typeof window.fetch !== 'function'
		) {
			setDirectBranchSwitchError(
				field,
				__(
					'The branch switch confirmation dialog is unavailable. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}

		if (
			!field.querySelector?.(
				'[data-ran-booster-branch-switch-confirm]'
			) &&
			typeof form.checkValidity === 'function' &&
			!form.checkValidity()
		) {
			form.reportValidity?.();
			return;
		}
		if (
			form.dataset?.ranBoosterBranchSwitchChecking === '1' ||
			trigger?.getAttribute?.('aria-disabled') === 'true'
		) {
			return;
		}
		const seq = (directBranchPreflightSeq.get(form) || 0) + 1;
		directBranchPreflightSeq.set(form, seq);
		const preflightSnapshot = readDirectBranchPreflightSnapshot(
			form,
			branchInput,
			preview
		);
		form.dataset.ranBoosterBranchSwitchChecking = '1';
		setDirectBranchSwitchError(field, '');

		const originalLabel = trigger?.textContent || '';
		if (trigger) {
			trigger.setAttribute?.('aria-busy', 'true');
			trigger.setAttribute?.('aria-disabled', 'true');
			trigger.textContent =
				trigger.getAttribute?.('data-ran-booster-busy-label') ||
				__('Checking branch…', 'ran-booster');
		}

		const params = new URLSearchParams();
		params.set('action', config.branchSwitchPreflightAction);
		params.set('nonce', config.branchNonce);
		params.set('context', 'edit');
		params.set(
			'package_type',
			field.getAttribute?.('data-ran-booster-branch-package-type') ||
				'plugin'
		);
		const copy = (name, selector) => {
			const el = readDirectBranchFormField(form, selector);
			if (el && typeof el.value === 'string') {
				params.set(name, el.value);
			}
		};
		copy(
			'provider',
			'.ran-booster-provider-input, [name="ran_booster[provider]"]'
		);
		copy(
			'repository',
			'.ran-booster-repository-input, [name="ran_booster[repository]"]'
		);
		copy(
			'credential_id',
			'.ran-booster-credential-input, [name="ran_booster[credential_id]"]'
		);
		copy(
			'expected_credential_id',
			'input[name="ran_booster[expected_credential_id]"]'
		);
		copy(
			'provider_repository_id',
			'.ran-booster-provider-repository-id-input, input[name="ran_booster[provider_repository_id]"]'
		);
		copy(
			'expected_source_revision',
			'input[name="ran_booster[expected_source_revision]"]'
		);
		copy('file', 'input[name="ran_booster[file]"]');
		copy('stylesheet', 'input[name="ran_booster[stylesheet]"]');
		copy(
			'subdirectory',
			'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
		);
		copy(
			'deployment_policy',
			'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
		);
		params.set('branch', String(branchInput.value || '').trim());

		let result;
		try {
			result = await postHtmxFragment(
				config.ajaxUrl,
				params,
				'[data-ran-booster-branch-switch-dialog-fragment], [data-ran-booster-branch-switch-error-fragment]'
			);
		} finally {
			if (directBranchPreflightSeq.get(form) === seq) {
				delete form.dataset.ranBoosterBranchSwitchChecking;
				if (trigger) {
					trigger.removeAttribute?.('aria-busy');
					trigger.removeAttribute?.('aria-disabled');
					trigger.textContent = originalLabel;
				}
			}
		}

		// Discard stale preflight results when the form disconnected, became
		// blocked, or changed branch/repository/policy while checking.
		const stale =
			directBranchPreflightSeq.get(form) !== seq ||
			form.isConnected === false ||
			branchInput.isConnected === false ||
			directBranchSwitchBlocked(preview, form) ||
			!directBranchPreflightSnapshotMatches(
				preflightSnapshot,
				readDirectBranchPreflightSnapshot(form, branchInput, preview)
			);
		if (stale) {
			return;
		}

		if (
			!result.ok ||
			!result.fragment ||
			result.fragment.matches?.(
				'[data-ran-booster-branch-switch-error-fragment]'
			)
		) {
			setDirectBranchSwitchError(
				field,
				result.fragment ||
					htmxFragmentError(
						result.status,
						__(
							'The target branch could not be checked. No package was installed and no package settings were changed.',
							'ran-booster'
						),
						{ branch: true }
					)
			);
			return;
		}

		const fragment = result.fragment;
		const targetBranch = fragment.getAttribute('data-target-branch') || '';
		const targetCommit = fragment.getAttribute('data-target-commit') || '';
		const targetSubdirectory =
			fragment.getAttribute('data-target-subdirectory') || '';
		const confirmNonce = fragment.getAttribute('data-confirm-nonce') || '';
		if (!targetBranch || !targetCommit || !confirmNonce) {
			setDirectBranchSwitchError(
				field,
				__(
					'The target branch could not be verified. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}

		const dialog = openFragmentDialog(
			trigger || branchInput,
			host,
			fragment,
			{
				canClose: () => !switchProgress.has(form),
				onClose() {
					if (!switchProgress.has(form)) {
						clearDirectBranchConfirmedFields(form);
					}
				},
			}
		);
		if (!dialog) {
			setDirectBranchSwitchError(
				field,
				__(
					'The branch switch confirmation dialog is unavailable. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}

		const consent = dialog.body.querySelector(
			'[data-ran-booster-switch-consent]'
		);
		const cancelBtn = dialog.footer?.querySelector(
			'[data-ran-booster-branch-switch-dialog-cancel]'
		);
		const confirmBtn = dialog.footer?.querySelector(
			'[data-ran-booster-branch-switch-dialog-confirm]'
		);
		gateSwitchConsent(consent, confirmBtn);
		confirmBtn?.addEventListener('click', () => {
			if (confirmBtn.disabled || switchProgress.has(form)) {
				return;
			}
			const liveBlocked =
				form.isConnected === false ||
				branchInput.isConnected === false ||
				directBranchSwitchBlocked(preview, form) ||
				!directBranchPreflightSnapshotMatches(
					preflightSnapshot,
					readDirectBranchPreflightSnapshot(
						form,
						branchInput,
						preview
					)
				);
			if (liveBlocked) {
				dialog.handle.close();
				setDirectBranchSwitchError(
					field,
					__(
						'Branch settings changed before confirmation. Try again.',
						'ran-booster'
					)
				);
				return;
			}
			clearInlineDirectBranchConfirm(field, form);
			branchInput.value = targetBranch;
			setDirectBranchHiddenField(
				form,
				'ran_booster[confirm_branch_switch]',
				'1'
			);
			setDirectBranchHiddenField(
				form,
				'ran_booster[confirmed_branch]',
				targetBranch
			);
			setDirectBranchHiddenField(
				form,
				'ran_booster[confirmed_commit]',
				targetCommit
			);
			setDirectBranchHiddenField(
				form,
				'ran_booster[confirmed_subdirectory]',
				targetSubdirectory
			);
			setDirectBranchHiddenField(
				form,
				'ran_booster[confirmed_branch_switch_nonce]',
				confirmNonce
			);
			if (
				typeof form.checkValidity === 'function' &&
				!form.checkValidity()
			) {
				clearDirectBranchConfirmedFields(form);
				dialog.handle.close();
				form.reportValidity?.();
				return;
			}
			const progress = holdSwitchProgress(form, confirmBtn, {
				label: __('Switching…', 'ran-booster'),
				message: __(
					'Switching to the selected branch. This can take a few seconds.',
					'ran-booster'
				),
				others: [cancelBtn, consent, trigger],
				onEnd: ({ succeeded } = {}) => {
					if (!succeeded) {
						delete form.dataset.ranBoosterBranchSwitchConfirmed;
						clearDirectBranchConfirmedFields(form);
					}
					closeDialogOnEnd(dialog.handle, succeeded);
				},
			});
			form.dataset.ranBoosterBranchSwitchConfirmed = '1';
			submitHeldSwitchForm(form, progress, () => {
				if (typeof form.requestSubmit === 'function') {
					form.requestSubmit();
				} else {
					form.submit();
				}
			});
		});
	}

	const DIRECT_BRANCH_CONFIRM_FIELDS = [
		'ran_booster[confirm_branch_switch]',
		'ran_booster[confirmed_branch]',
		'ran_booster[confirmed_commit]',
		'ran_booster[confirmed_subdirectory]',
		'ran_booster[confirmed_branch_switch_nonce]',
	];

	function findDirectBranchFormInputs(form, name) {
		const seen = new Set();
		const inputs = [];
		const add = (node) => {
			if (node && !seen.has(node)) {
				seen.add(node);
				inputs.push(node);
			}
		};
		form?.querySelectorAll?.(`input[name="${name}"]`)?.forEach(add);
		if (form?.id && typeof document?.querySelectorAll === 'function') {
			document
				.querySelectorAll(`input[name="${name}"][form="${form.id}"]`)
				.forEach(add);
		}
		return inputs;
	}

	function clearInlineDirectBranchConfirm(field, form) {
		const root =
			field?.querySelector?.(
				'[data-ran-booster-branch-switch-confirm]'
			) ||
			document?.querySelector?.(
				'[data-ran-booster-branch-field] [data-ran-booster-branch-switch-confirm]'
			);
		if (root) {
			root.querySelectorAll?.('input, button, select, textarea')?.forEach(
				(control) => {
					control.required = false;
					control.removeAttribute?.('required');
					control.disabled = true;
					control.checked = false;
				}
			);
			root.replaceChildren?.();
			root.hidden = true;
		}
		const actions = field?.querySelector?.(
			'[data-ran-booster-branch-switch-actions]'
		);
		if (actions) {
			const preview = field?.querySelector?.(
				'[data-ran-booster-branch-change-preview]'
			);
			const branchInput = readDirectBranchFormField(
				form,
				'.ran-booster-branch-input'
			);
			const saved = (
				preview?.getAttribute?.('data-ran-booster-saved-branch') || ''
			).trim();
			const current = String(branchInput?.value || '').trim();
			if (saved && current !== saved) {
				actions.hidden = false;
			}
		}
	}

	function setDirectBranchHiddenField(form, name, value) {
		const existing = findDirectBranchFormInputs(form, name);
		let canonical = null;
		existing.forEach((node) => {
			const isHiddenInsideForm =
				node.type === 'hidden' && form.contains?.(node);
			if (isHiddenInsideForm && !canonical) {
				canonical = node;
				return;
			}
			node.required = false;
			node.removeAttribute?.('required');
			node.disabled = true;
			node.checked = false;
			node.value = '';
			if (typeof node.remove === 'function') {
				node.remove();
			} else {
				node.parentNode?.removeChild?.(node);
			}
		});
		if (!canonical) {
			canonical = document.createElement('input');
			canonical.type = 'hidden';
			canonical.name = name;
			form.appendChild(canonical);
		}
		canonical.disabled = false;
		canonical.value = value;
	}

	function clearDirectBranchConfirmedFields(form) {
		if (!form) {
			return;
		}
		if (form.dataset?.ranBoosterBranchSwitchConfirmed === '1') {
			delete form.dataset.ranBoosterBranchSwitchConfirmed;
		}
		DIRECT_BRANCH_CONFIRM_FIELDS.forEach((name) => {
			findDirectBranchFormInputs(form, name).forEach((input) => {
				input.value = '';
				input.checked = false;
				input.required = false;
				input.removeAttribute?.('required');
			});
		});
	}

	function shouldInterceptDirectBranchSave(form) {
		if (!form || form.id !== 'ran-booster-package-edit-form') {
			return false;
		}
		if (form.dataset?.ranBoosterBranchSwitchConfirmed === '1') {
			return false;
		}
		const branchInput = readDirectBranchFormField(
			form,
			'.ran-booster-branch-input'
		);
		const field =
			branchInput?.closest?.('[data-ran-booster-branch-field]') ||
			document.querySelector?.('[data-ran-booster-branch-field]');
		const preview = field?.querySelector?.(
			'[data-ran-booster-branch-change-preview]'
		);
		if (!branchInput || !preview) {
			return false;
		}
		const savedBranch = (
			preview.getAttribute?.('data-ran-booster-saved-branch') || ''
		).trim();
		const nextBranch = String(branchInput.value || '').trim();
		if (!savedBranch || nextBranch === savedBranch) {
			return false;
		}
		return !directBranchSwitchBlocked(preview, form);
	}

	function initializeDirectBranchSwitcher(scope = document) {
		if (!scope || !document) {
			return;
		}
		if (!directBranchSwitchDocuments.has(document)) {
			directBranchSwitchDocuments.add(document);

			// Wire live filtering, Escape, Close, and option selection inside Switch to branch picker panels.
			document.addEventListener('input', (event) => {
				const filter = event.target?.closest?.(
					'[data-ran-booster-return-branch-picker-panel] [data-ran-booster-branch-picker-filter]'
				);
				if (!filter) {
					return;
				}
				const pickerPanel = filter.closest?.(
					'[data-ran-booster-return-branch-picker-panel]'
				);
				if (pickerPanel) {
					filterReturnBranchPickerRows(pickerPanel, filter.value);
				}
			});

			document.addEventListener('click', (event) => {
				const closeBtn = event.target?.closest?.(
					'[data-ran-booster-return-branch-picker-panel] [data-ran-booster-branch-picker-close]'
				);
				if (closeBtn) {
					const pickerPanel = closeBtn.closest?.(
						'[data-ran-booster-return-branch-picker-panel]'
					);
					const form = closeBtn.closest?.(
						'.ran-booster-release-return-form'
					);
					if (pickerPanel) {
						pickerPanel.hidden = true;
					}
					form?.querySelector?.(
						'input[name="target_branch"]'
					)?.focus?.();
					return;
				}

				const returnOption = event.target?.closest?.(
					'[data-ran-booster-return-branch-picker-panel] [data-ran-booster-branch-option]'
				);
				if (returnOption) {
					const form = returnOption.closest?.(
						'.ran-booster-release-return-form'
					);
					if (form) {
						event.preventDefault();
						selectReturnBranchOption(form, returnOption);
					}
					return;
				}

				const cancelBranchSwitch = event.target?.closest?.(
					'[data-ran-booster-branch-switch-cancel]'
				);
				if (cancelBranchSwitch) {
					const field = cancelBranchSwitch.closest?.(
						'[data-ran-booster-branch-field]'
					);
					const preview = field?.querySelector?.(
						'[data-ran-booster-branch-change-preview]'
					);
					const branchInput = field?.querySelector?.(
						'.ran-booster-branch-input'
					);
					if (preview && branchInput) {
						event.preventDefault();
						branchInput.value = (
							preview.getAttribute?.(
								'data-ran-booster-saved-branch'
							) || ''
						).trim();
						setDirectBranchSwitchError(field, '');
						branchInput.dispatchEvent?.(
							new Event('input', { bubbles: true })
						);
						branchInput.dispatchEvent?.(
							new Event('change', { bubbles: true })
						);
						branchInput.focus?.();
					}
				}
			});

			document.addEventListener(
				'click',
				(event) => {
					const saveBtn = event.target?.closest?.(
						'#ran-booster-package-settings-save, [data-ran-booster-package-settings-save]'
					);
					if (!saveBtn || saveBtn.disabled) {
						return;
					}
					const form =
						saveBtn.form ||
						document.getElementById?.(
							saveBtn.getAttribute?.('form') ||
								'ran-booster-package-edit-form'
						);
					if (
						saveBtn.getAttribute?.('aria-disabled') === 'true' ||
						form?.dataset?.ranBoosterBranchSwitchChecking === '1'
					) {
						event.preventDefault();
						event.stopPropagation();
						event.stopImmediatePropagation?.();
						return;
					}
					if (!shouldInterceptDirectBranchSave(form)) {
						return;
					}
					event.preventDefault();
					event.stopPropagation();
					event.stopImmediatePropagation?.();
					runDirectBranchSwitchPreflight(form, saveBtn);
				},
				true
			);

			document.addEventListener(
				'htmx:beforeRequest',
				(event) => {
					const elt = event.detail?.elt || event.target;
					const saveBtn = elt?.matches?.(
						'#ran-booster-package-settings-save, [data-ran-booster-package-settings-save]'
					)
						? elt
						: null;
					if (!saveBtn) {
						return;
					}
					const form =
						saveBtn.form ||
						document.getElementById?.(
							saveBtn.getAttribute?.('form') ||
								'ran-booster-package-edit-form'
						);
					if (
						saveBtn.getAttribute?.('aria-disabled') === 'true' ||
						form?.dataset?.ranBoosterBranchSwitchChecking === '1'
					) {
						event.preventDefault();
						event.stopPropagation();
						event.stopImmediatePropagation?.();
						return;
					}
					if (!shouldInterceptDirectBranchSave(form)) {
						return;
					}
					event.preventDefault();
					event.stopPropagation();
					event.stopImmediatePropagation?.();
					runDirectBranchSwitchPreflight(form, saveBtn);
				},
				true
			);

			document.addEventListener('keydown', (event) => {
				if (event.key !== 'Escape') {
					return;
				}
				const pickerPanel = event.target?.closest?.(
					'[data-ran-booster-return-branch-picker-panel]'
				);
				if (pickerPanel && !pickerPanel.hidden) {
					event.preventDefault();
					pickerPanel.hidden = true;
					pickerPanel
						.closest?.('.ran-booster-release-return-form')
						?.querySelector?.('input[name="target_branch"]')
						?.focus?.();
				}
			});
		}
	}

	function handleDirectBranchSwitchSubmit(event) {
		if (event.defaultPrevented) {
			return;
		}
		const form = event.target;
		if (!form || form.id !== 'ran-booster-package-edit-form') {
			return;
		}
		if (form.dataset?.ranBoosterBranchSwitchConfirmed === '1') {
			delete form.dataset.ranBoosterBranchSwitchConfirmed;
			noteSwitchProgressSubmit(event);
			return;
		}
		const submitter = event.submitter || null;
		if (
			form.dataset?.ranBoosterBranchSwitchChecking === '1' ||
			submitter?.getAttribute?.('aria-disabled') === 'true'
		) {
			event.preventDefault();
			event.stopPropagation();
			event.stopImmediatePropagation?.();
			return;
		}
		if (
			submitter?.matches?.(
				'[data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[cancel_branch_switch]"], [name="ran_booster[confirm_branch_switch_submit]"], [name="ran_booster[reinstall_after_save]"]'
			)
		) {
			return;
		}
		const branchInput = readDirectBranchFormField(
			form,
			'.ran-booster-branch-input'
		);
		const field =
			branchInput?.closest?.('[data-ran-booster-branch-field]') ||
			document.querySelector?.('[data-ran-booster-branch-field]');
		const preview = field?.querySelector?.(
			'[data-ran-booster-branch-change-preview]'
		);
		if (!branchInput || !preview) {
			return;
		}
		const savedBranch = (
			preview.getAttribute?.('data-ran-booster-saved-branch') || ''
		).trim();
		const nextBranch = String(branchInput.value || '').trim();
		const branchChanged =
			Boolean(savedBranch) && nextBranch !== savedBranch;
		const isExplicitSwitchTrigger = Boolean(
			submitter?.matches?.('[data-ran-booster-branch-switch-trigger]')
		);
		if (!branchChanged && !isExplicitSwitchTrigger) {
			// Subdirectory-only or policy-only save proceeds untouched.
			return;
		}
		if (directBranchSwitchBlocked(preview, form)) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		const trigger =
			submitter ||
			field?.querySelector?.('[data-ran-booster-branch-switch-trigger]');
		runDirectBranchSwitchPreflight(form, trigger);
	}

	function parseSwitchCheckNonces(panel) {
		try {
			return (
				JSON.parse(
					panel?.getAttribute?.(
						'data-ran-booster-switch-check-nonces'
					) || '{}'
				) || {}
			);
		} catch {
			return {};
		}
	}

	function syncSwitchCheckFormInputs(panel) {
		const switchForm = panel?.querySelector?.(
			'.ran-booster-release-switch-form'
		);
		const checkForm = panel?.querySelector?.(
			'[data-ran-booster-switch-check-form]'
		);
		if (!switchForm || !checkForm) {
			return;
		}
		const channel = getSelectedReleaseChannel(switchForm);
		const channelInput = checkForm.querySelector?.(
			'[data-ran-booster-switch-check-channel]'
		);
		const checkedChannel =
			panel.getAttribute?.('data-ran-booster-switch-checked-channel') ||
			channelInput?.value ||
			channel;
		if (channelInput) {
			channelInput.value = channel;
		}
		const nonces = parseSwitchCheckNonces(panel);
		const nonceInput = checkForm.querySelector?.('input[name="_wpnonce"]');
		if (nonceInput && typeof nonces[channel] === 'string') {
			nonceInput.value = nonces[channel];
		}
		const selectedInput = checkForm.querySelector?.(
			'input[name="selected_release_id"]'
		);
		if (selectedInput) {
			selectedInput.value =
				channel === checkedChannel
					? selectedSwitchRelease(panel)?.release_id || ''
					: '';
		}
	}

	// The PHP-rendered Release select names a release, or null for the server's latest eligible.
	function selectedSwitchRelease(panel) {
		const field = panel?.querySelector?.(
			'[data-ran-booster-switch-release-field]'
		);
		const select = field?.querySelector?.(
			'[data-ran-booster-switch-release-select]'
		);
		if (
			!field ||
			!select ||
			field.hidden ||
			select.disabled ||
			!select.value
		) {
			return null;
		}
		const option =
			select.selectedOptions?.[0] ||
			Array.from(select.options || select.children || []).find(
				(item) => item.value === select.value
			) ||
			null;
		const tag =
			option?.getAttribute?.('data-ran-booster-release-tag') || '';
		return tag
			? {
					release_id: select.value,
					tag,
					latest_eligible:
						option?.getAttribute?.(
							'data-ran-booster-release-latest'
						) === '1',
				}
			: null;
	}

	let pendingSwitchCheckFocus = null;
	let pendingSwitchCheckFocusInPanel = false;

	function clearSwitchCheckError(panel) {
		panel
			?.querySelector?.('[data-ran-booster-switch-check-error]')
			?.remove?.();
	}

	function showSwitchCheckError(panel, message) {
		let notice = null;
		const checkStep = panel?.querySelector?.(
			'[data-ran-booster-switch-releases-step="check"]'
		);
		if (checkStep && typeof document.createElement === 'function') {
			clearSwitchCheckError(panel);
			notice = createInlineAlertNotice(
				message,
				'data-ran-booster-switch-check-error'
			);
			const checkRow = checkStep.querySelector?.(
				'.ran-booster-switch-releases__check-row'
			);
			if (checkRow && typeof checkRow.before === 'function') {
				checkRow.before(notice);
			} else {
				checkStep.prepend(notice);
			}
		}
		window.ranBoosterAnnounce?.(message, 'assertive', notice);
	}

	function markSwitchReadinessStale(panel) {
		if (!panel) {
			return;
		}
		panel
			.querySelector?.('[data-ran-booster-use-releases]')
			?.setAttribute?.('data-ran-booster-use-releases-ready', 'false');
		panel.setAttribute?.('data-ran-booster-switch-releases-has-kept', '0');
		const summary = document.getElementById?.(
			'ran-booster-switch-to-releases-status'
		);
		if (summary) {
			summary.textContent = '';
			summary.hidden = true;
		}
		[
			'[data-ran-booster-switch-checked-release]',
			'[data-ran-booster-switch-checked-time]',
			'[data-ran-booster-switch-release-field]',
		].forEach((sel) => {
			const el = panel.querySelector?.(sel);
			if (el) {
				el.hidden = true;
			}
		});
		const select = panel.querySelector?.(
			'[data-ran-booster-switch-release-select]'
		);
		if (select) {
			select.disabled = true;
			select.value = '';
		}
		syncUseReleasesState();
	}

	function setSwitchCheckBusy(panel, busy) {
		if (!panel) {
			return;
		}
		const button = panel.querySelector?.(
			'[data-ran-booster-switch-recheck]'
		);
		if (busy) {
			panel.setAttribute?.('aria-busy', 'true');
			panel
				.querySelector?.('[data-ran-booster-use-releases]')
				?.setAttribute?.('aria-disabled', 'true');
			if (button) {
				button.dataset.ranBoosterIdleLabel ||= button.textContent || '';
				button.textContent =
					button.getAttribute?.('data-ran-booster-busy-label') ||
					button.textContent;
				button.setAttribute?.('aria-busy', 'true');
			}
			return;
		}
		panel.removeAttribute?.('aria-busy');
		if (button) {
			if (button.dataset?.ranBoosterIdleLabel) {
				button.textContent = button.dataset.ranBoosterIdleLabel;
				delete button.dataset.ranBoosterIdleLabel;
			}
			button.removeAttribute?.('aria-busy');
		}
		syncUseReleasesState();
	}

	function triggerSwitchCheck(panel, focusTarget = null) {
		const checkForm = panel?.querySelector?.(
			'[data-ran-booster-switch-check-form]'
		);
		if (!checkForm || !checkForm.getAttribute?.('hx-post')) {
			return false;
		}
		syncSwitchCheckFormInputs(panel);
		pendingSwitchCheckFocus = focusTarget;
		if (typeof window.htmx?.trigger === 'function') {
			window.htmx.trigger(checkForm, 'submit');
			return true;
		}
		if (typeof checkForm.requestSubmit === 'function') {
			checkForm.requestSubmit();
			return true;
		}
		return false;
	}

	function focusSwitchChannelControl(panel) {
		const input = panel.querySelector?.(
			'[data-ran-booster-release-channel]'
		);
		const ui = input?.id
			? document.getElementById?.(`${input.id}-ui`)
			: null;
		const visibleUi =
			ui && !ui.hidden && !ui.closest?.('[hidden]') ? ui : null;
		(visibleUi || input)?.focus?.({ preventScroll: true });
		if (!visibleUi && input && typeof window.CustomEvent === 'function') {
			setTimeout(() => {
				if (input.isConnected !== false) {
					input.dispatchEvent?.(
						new window.CustomEvent('ran-booster:ui-switch-update', {
							bubbles: true,
							detail: { restoreFocus: true },
						})
					);
				}
			}, 0);
		}
	}

	function restoreSwitchCheckFocus(panel, focusKind, wasInPanel = false) {
		restoreSwappedPanelFocus(
			panel,
			() => {
				if (focusKind === 'channel') {
					focusSwitchChannelControl(panel);
					return null;
				}
				return panel.querySelector?.(
					'[data-ran-booster-switch-recheck]'
				);
			},
			wasInPanel,
			focusKind === 'auto'
		);
	}

	const isStaleSwitchPicker = (panel) =>
		panel?.isConnected === false ||
		panel?.dataset?.ranBoosterSwitchReleasesHasKept !== '1' ||
		panel?.getAttribute?.('aria-busy') === 'true';

	function initializeSwitchToReleasesPanel(scope = document) {
		if (!scope) {
			return;
		}
		if (document && !switchToReleasesDocuments.has(document)) {
			switchToReleasesDocuments.add(document);
			document.addEventListener(
				'click',
				(event) => {
					const lockedTarget = event.target?.closest?.(
						'[data-ran-booster-switch-locked="1"]'
					);
					if (lockedTarget) {
						event.preventDefault();
						event.stopPropagation();
						return;
					}
					const cancelControl = event.target?.closest?.(
						'[data-ran-booster-switch-releases-cancel]'
					);
					if (cancelControl) {
						const panel = cancelControl.closest?.(
							'[data-ran-booster-switch-to-releases-panel]'
						);
						if (panel) {
							event.preventDefault();
							closeSwitchToReleasesDisclosure(panel, {
								focusTrigger: true,
							});
						}
					}
				},
				true
			);
			document.addEventListener(
				'submit',
				(event) => {
					const form = event.target;
					if (
						form?.matches?.('[data-ran-booster-switch-check-form]')
					) {
						const panel = form.closest?.(
							'[data-ran-booster-switch-to-releases-panel]'
						);
						if (panel) {
							syncSwitchCheckFormInputs(panel);
							if (pendingSwitchCheckFocus === null) {
								pendingSwitchCheckFocus = 'recheck';
							}
						}
						return;
					}
					const submitter = event.submitter;
					const lockedButton =
						submitter?.getAttribute?.(
							'data-ran-booster-switch-locked'
						) === '1' ||
						Boolean(
							form?.querySelector?.(
								'[data-ran-booster-switch-locked="1"]'
							)
						);
					if (lockedButton) {
						event.preventDefault();
						event.stopPropagation();
					}
				},
				true
			);
			document.addEventListener('change', (event) => {
				if (
					!event.target?.matches?.(
						'[data-ran-booster-release-channel]'
					)
				) {
					return;
				}
				const panel = event.target.closest?.(
					'[data-ran-booster-switch-to-releases-panel]'
				);
				if (!panel) {
					return;
				}
				syncPreviewToggleBadge(
					event.target,
					event.target.type === 'checkbox'
						? Boolean(event.target.checked)
						: event.target.value === 'prerelease'
				);
				resetSwitchReleasesStepToCheck(panel, { animate: true });
				markSwitchReadinessStale(panel);
				const pickerSlot = panel.querySelector?.(
					'[data-ran-booster-switch-release-picker-slot]'
				);
				if (pickerSlot) {
					window.htmx?.trigger?.(pickerSlot, 'htmx:abort');
				}
				triggerSwitchCheck(panel, 'channel');
			});
			document.addEventListener('htmx:beforeRequest', (event) => {
				const form = event.detail?.elt;
				if (!form?.matches?.('[data-ran-booster-switch-check-form]')) {
					return;
				}
				const panel = form.closest?.(
					'[data-ran-booster-switch-to-releases-panel]'
				);
				clearSwitchCheckError(panel);
				syncSwitchCheckFormInputs(panel);
				setSwitchCheckBusy(panel, true);
			});
			document.addEventListener('htmx:beforeSwap', (event) => {
				const target =
					event.detail?.target || event.detail?.elt || event.target;
				const isPanelTarget = target?.matches?.(
					'[data-ran-booster-switch-to-releases-panel]'
				);
				const isPickerTarget = target?.matches?.(
					'[data-ran-booster-switch-release-picker-slot]'
				);
				if (!isPanelTarget && !isPickerTarget) {
					return;
				}
				const xhr = event.detail?.xhr;
				const status = Number(xhr?.status || 0);
				if (
					event.detail?.shouldSwap === false ||
					status < 200 ||
					status >= 300
				) {
					return;
				}
				const reswapNone =
					event.detail?.swapOverride === 'none' ||
					xhr?.getResponseHeader?.('HX-Reswap') === 'none';
				if (isPickerTarget && reswapNone) {
					return;
				}
				const panel = isPanelTarget
					? target
					: target.closest?.(
							'[data-ran-booster-switch-to-releases-panel]'
						);
				if (isPickerTarget && isStaleSwitchPicker(panel)) {
					event.detail.shouldSwap = false;
					return;
				}
				const body = String(event.detail?.serverResponse || '');
				const valid = isPanelTarget
					? hasExpectedFragment(
							body,
							'#ran-booster-switch-to-releases-panel[data-ran-booster-switch-to-releases-panel]',
							'ran-booster-switch-to-releases-panel'
						)
					: hasExpectedFragment(
							body,
							'[data-ran-booster-switch-release-field]',
							'data-ran-booster-switch-release-field'
						);
				if (!valid) {
					event.detail.shouldSwap = false;
					if (isPanelTarget) {
						pendingSwitchCheckFocus = null;
						pendingSwitchCheckFocusInPanel = false;
						setSwitchCheckBusy(panel, false);
					}
					showSwitchCheckError(panel, htmxFragmentError(0));
					return;
				}
				if (isPanelTarget) {
					const doc = panel?.ownerDocument || document;
					const active = doc?.activeElement;
					pendingSwitchCheckFocusInPanel = Boolean(
						panel && active && panel.contains?.(active)
					);
				}
			});
			document.addEventListener('htmx:afterSettle', (event) => {
				const elt = event.detail?.elt || event.target;
				const panel = elt?.matches?.(
					'[data-ran-booster-switch-to-releases-panel]'
				)
					? elt
					: null;
				if (!panel) {
					return;
				}
				const focusKind = pendingSwitchCheckFocus;
				const wasInPanel = pendingSwitchCheckFocusInPanel;
				pendingSwitchCheckFocus = null;
				pendingSwitchCheckFocusInPanel = false;
				syncSwitchCheckFormInputs(panel);
				syncUseReleasesState();
				syncSwitchToReleasesOpenLocks(document);
				restoreSwitchCheckFocus(panel, focusKind, wasInPanel);
				const summary =
					panel.getAttribute?.('data-ran-booster-switch-announce') ||
					'';
				if (summary) {
					window.ranBoosterAnnounce?.(summary, 'polite');
				}
			});
			[
				'htmx:responseError',
				'htmx:sendError',
				'htmx:timeout',
				'htmx:swapError',
				'htmx:sendAbort',
			].forEach((eventName) => {
				document.addEventListener(eventName, (event) => {
					const elt = event.detail?.elt || event.target;
					const target = event.detail?.target;
					const isCheck =
						elt?.matches?.(
							'[data-ran-booster-switch-check-form]'
						) ||
						target?.matches?.(
							'[data-ran-booster-switch-to-releases-panel]'
						);
					const isPicker =
						elt?.matches?.(
							'[data-ran-booster-switch-release-picker-slot]'
						) ||
						target?.matches?.(
							'[data-ran-booster-switch-release-picker-slot]'
						);
					if (!isCheck && !isPicker) {
						return;
					}
					const panel =
						(target?.matches?.(
							'[data-ran-booster-switch-to-releases-panel]'
						)
							? target
							: null) ||
						elt?.closest?.(
							'[data-ran-booster-switch-to-releases-panel]'
						) ||
						target?.closest?.(
							'[data-ran-booster-switch-to-releases-panel]'
						);
					if (isCheck) {
						setSwitchCheckBusy(panel, false);
					}
					if (
						eventName === 'htmx:sendAbort' ||
						(isPicker && isStaleSwitchPicker(panel))
					) {
						return;
					}
					if (isCheck) {
						pendingSwitchCheckFocus = null;
						pendingSwitchCheckFocusInPanel = false;
					}
					showSwitchCheckError(
						panel,
						htmxFragmentError(
							Number(event.detail?.xhr?.status || 0)
						)
					);
				});
			});
		}

		const panels = Array.from(
			scope.querySelectorAll?.(
				'[data-ran-booster-switch-to-releases-panel]'
			) || []
		);
		panels.forEach((panel) => {
			const panelChannelInput = panel.querySelector?.(
				'[data-ran-booster-release-channel]'
			);
			if (panelChannelInput) {
				syncPreviewToggleBadge(
					panelChannelInput,
					panelChannelInput.type === 'checkbox'
						? Boolean(panelChannelInput.checked)
						: panelChannelInput.value === 'prerelease'
				);
			}
			syncSwitchCheckFormInputs(panel);

			const host = panel.closest?.(
				'[data-ran-booster-ui-disclosure="package-switch-to-releases"]'
			);
			if (!host || switchToReleasesPanels.has(host)) {
				return;
			}
			switchToReleasesPanels.add(host);
			const syncDisabledDisclosureTrigger = () => {
				if (
					host.getAttribute(
						'data-ran-booster-disclosure-disabled'
					) !== 'true'
				) {
					return;
				}
				const describedBy =
					host.getAttribute(
						'data-ran-booster-disclosure-describedby'
					) || '';
				const detailsEl = findDisclosureFallbackDetails(host);
				if (detailsEl) {
					detailsEl.open = false;
					detailsEl.removeAttribute?.('open');
				}
				const triggers = [
					detailsEl?.querySelector?.('summary') || null,
					findDisclosureTrigger(host),
				];
				triggers.forEach((trigger) => {
					if (!trigger) {
						return;
					}
					trigger.setAttribute('aria-disabled', 'true');
					if (describedBy) {
						trigger.setAttribute('aria-describedby', describedBy);
					}
				});
			};
			if (
				host.getAttribute('data-ran-booster-disclosure-disabled') ===
				'true'
			) {
				const blockDisabledDisclosure = (event) => {
					const trigger = event.target?.closest?.(
						'summary, [aria-expanded]'
					);
					if (!trigger || !host.contains(trigger)) {
						return;
					}
					if (
						event.type === 'keydown' &&
						event.key !== 'Enter' &&
						event.key !== ' ' &&
						event.key !== 'Spacebar'
					) {
						return;
					}
					event.preventDefault();
					event.stopImmediatePropagation?.();
					syncDisabledDisclosureTrigger();
				};
				host.addEventListener('click', blockDisabledDisclosure, true);
				host.addEventListener('keydown', blockDisabledDisclosure, true);
				syncDisabledDisclosureTrigger();
			}

			const maybeAutoCheckOnOpen = () => {
				if (
					host.getAttribute(
						'data-ran-booster-disclosure-disabled'
					) === 'true'
				) {
					return;
				}
				const currentPanel = host.querySelector?.(
					'[data-ran-booster-switch-to-releases-panel]'
				);
				if (!currentPanel) {
					return;
				}
				if (
					currentPanel.dataset.ranBoosterSwitchReleasesHasKept === '1'
				) {
					const pickerSlot = currentPanel.querySelector?.(
						'[data-ran-booster-switch-release-picker-slot]'
					);
					if (
						pickerSlot &&
						pickerSlot.getAttribute?.('hx-post') &&
						host.dataset.ranBoosterSwitchPickerLoaded !== '1' &&
						typeof window.htmx?.trigger === 'function'
					) {
						host.dataset.ranBoosterSwitchPickerLoaded = '1';
						syncSwitchCheckFormInputs(currentPanel);
						window.htmx.trigger(
							pickerSlot,
							'ran-booster:load-picker'
						);
					}
					return;
				}
				if (host.dataset.ranBoosterSwitchAutoChecked === '1') {
					return;
				}
				host.dataset.ranBoosterSwitchAutoChecked = '1';
				triggerSwitchCheck(currentPanel, 'auto');
			};

			let wasOpen = isSwitchToReleasesPanelOpen(document);
			if (wasOpen) {
				maybeAutoCheckOnOpen();
			}
			const handleDisclosureChange = () => {
				syncDisabledDisclosureTrigger();
				const nowOpen = isSwitchToReleasesPanelOpen(document);
				if (!wasOpen && nowOpen) {
					maybeAutoCheckOnOpen();
				} else if (wasOpen && !nowOpen) {
					resetSwitchReleasesStepToCheck(
						host.querySelector?.(
							'[data-ran-booster-switch-to-releases-panel]'
						)
					);
				}
				wasOpen = nowOpen;
				syncSwitchToReleasesOpenLocks(document);
			};
			const details = findDisclosureFallbackDetails(host);
			details?.addEventListener?.('toggle', handleDisclosureChange);
			if (typeof window.MutationObserver === 'function') {
				const observer = new window.MutationObserver(
					handleDisclosureChange
				);
				observer.observe(host, {
					attributes: true,
					attributeFilter: ['open', 'aria-expanded'],
					childList: true,
					subtree: true,
				});
			}
		});
		syncSwitchToReleasesOpenLocks(document);
	}

	function initializeReleaseSetupGuideDialog() {
		if (!document || releaseSetupGuideDocuments.has(document)) {
			return;
		}
		releaseSetupGuideDocuments.add(document);
		document.addEventListener('click', (event) => {
			const button = event.target?.closest?.(
				'[data-ran-booster-release-setup-guide-open]'
			);
			if (!button) {
				return;
			}
			const scope =
				button.closest?.(
					'[data-ran-booster-switch-to-releases-panel], .ran-booster-readiness-disclosure__body'
				) || document;
			const source =
				scope.querySelector?.(
					'[data-ran-booster-release-setup-guide-source]'
				) ||
				document.querySelector?.(
					'[data-ran-booster-release-setup-guide-source]'
				);
			const content = source?.querySelector?.(
				'[data-ran-booster-release-setup-guide-content]'
			);
			if (!source || !content) {
				return;
			}
			event.preventDefault();
			const __ =
				(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
			if (typeof window.ranBoosterOpenDialog === 'function') {
				const handle = window.ranBoosterOpenDialog(button, content, {
					title: __('Release setup guide', 'ran-booster'),
					size: 'medium',
					closeLabel: __('Close', 'ran-booster'),
					className: 'ran-booster-release-setup-guide-dialog',
				});
				if (handle) {
					return;
				}
			}
			source.classList?.remove?.('hide-if-js');
			const fallbackDetails = source.querySelector?.('details');
			if (fallbackDetails) {
				fallbackDetails.open = true;
			}
		});
	}

	function registerSwitchDialogHandler() {
		if (!document || boundSwitchDocuments.has(document)) {
			return;
		}
		boundSwitchDocuments.add(document);
		document.addEventListener('click', ignoreSwitchProgressClick, true);
		document.addEventListener('submit', handleReleaseSwitchSubmit, true);
		document.addEventListener('submit', handleReturnToBranchSubmit, true);
	}

	registerSwitchDialogHandler();
	initializeReadinessSessionHold(document);
	initializeReleaseChannelSwitch(document);
	initializeSwitchToBranchPanel(document);
	initializeSwitchToReleasesPanel(document);
	initializeReleaseSetupGuideDialog();

	const managedBrowser = document.querySelector(
		'[data-ran-booster-managed-release-browser]'
	);
	if (managedBrowser) {
		initializeManagedReleaseBrowser(managedBrowser);
	}
})();
