const managedReleaseBrowsers = new WeakSet();
const createReleaseForms = new WeakSet();
const readinessSessionHosts = new WeakSet();
const readinessSessionDocuments = new WeakSet();
const releaseChannelForms = new WeakSet();
const releaseChannelDocuments = new WeakSet();
const switchToBranchPanels = new WeakSet();
const switchToBranchDocuments = new WeakSet();
const switchLockedControls = new WeakMap();
const reviewButtonStates = new WeakMap();
const reviewButtonReappliers = new WeakMap();
let activeCreateReleaseCleanup = null;
let managedReleaseFormId = 0;

const switchToBranchLockReason = () => {
	const translate =
		(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
	return translate(
		'Close Switch to branch to use this action.',
		'ran-booster'
	);
};

const isSwitchToBranchPanelOpen = (scope = document) => {
	const host = scope?.querySelector?.(
		'[data-ran-booster-ui-disclosure="package-switch-to-branch"]'
	);
	if (!host) {
		return false;
	}
	const details = host.querySelector?.('details');
	if (details) {
		return Boolean(details.open || details.hasAttribute?.('open'));
	}
	const trigger = host.querySelector?.('[aria-expanded]');
	return trigger?.getAttribute?.('aria-expanded') === 'true';
};

const lockControlForSwitchPanel = (control, reasonSelector) => {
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
	const reasonText = switchToBranchLockReason();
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
	if (window.ranBoosterReasonTooltipInitialized === true) {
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

const earlierReleasesDisclosure = (summaryText) => {
	const host = document.createElement('div');
	host.setAttribute(
		'data-ran-booster-ui-disclosure',
		'release-earlier-releases'
	);
	host.setAttribute('data-ran-booster-ui-disclosure-density', 'compact');
	host.className = 'ran-booster-release-settings-disclosure';
	const disclosure = document.createElement('details');
	disclosure.className = 'ran-booster-disclosure';
	disclosure.setAttribute('data-ran-booster-ui-disclosure-fallback', '');
	const summary = document.createElement('summary');
	summary.textContent = summaryText;
	const body = document.createElement('div');
	body.className = 'ran-booster-disclosure__body';
	body.setAttribute('data-ran-booster-ui-disclosure-content', '');
	disclosure.append(summary, body);
	host.append(disclosure);
	return { host, body };
};
const mountDisclosure = (host) =>
	host.dispatchEvent(
		new CustomEvent('ran-booster:ui-disclosure-update', {
			bubbles: true,
		})
	);

// The shared anonymous rate-limit hint from the server: its sentence and a link to the lookup card.
const appendLookupHint = (target, hint) => {
	if (!target || !hint || !hint.text || !hint.link || !hint.url) {
		return;
	}
	try {
		const url = new URL(hint.url, window.location.href);
		if (url.origin !== window.location.origin) {
			return;
		}
		const link = document.createElement('a');
		link.href = url.href;
		link.textContent = hint.link;
		target.append(` ${hint.text} `, link);
	} catch {
		// An unusable link leaves the notice without the hint.
	}
};

// The shared rate-limit sentence: the provider and its retry time on this browser's clock.
const rateLimitMessage = (rateLimit) =>
	window.ranBoosterRateLimit.message(rateLimit);

const renderListingObservations = (
	target,
	data = null,
	showZeroSkips = true
) => {
	if (!target) {
		return;
	}
	target.replaceChildren();
	target.hidden = true;
	if (!data) {
		return;
	}
	const { __, sprintf } = wp.i18n;
	const paragraph = (text) => {
		const row = document.createElement('p');
		row.textContent = text;
		target.append(row);
		target.hidden = false;
	};
	if (data.search_exhausted === true) {
		paragraph(
			__(
				'The release search stopped at its limit. Older eligible releases may not be shown.',
				'ran-booster'
			)
		);
	}
	const report = data.diagnostics;
	if (!report) {
		if (Array.isArray(data.candidates) && data.candidates.length === 0) {
			paragraph(
				__(
					'Skipped-release details are unavailable for this search.',
					'ran-booster'
				)
			);
		}
		return;
	}
	if (showZeroSkips || report.dropped_count > 0) {
		paragraph(
			sprintf(
				/* translators: 1: number of release records scanned, 2: number rejected by listing rules. */
				__(
					'%1$d release records checked; %2$d skipped by listing rules.',
					'ran-booster'
				),
				report.scanned_count,
				report.dropped_count
			)
		);
	}

	const reasons = {
		release_metadata_invalid: __(
			'Release metadata is invalid.',
			'ran-booster'
		),
		release_immutable_invalid: __(
			'The release immutable field is missing or invalid.',
			'ran-booster'
		),
		release_publication_invalid: __(
			'The release publication time is invalid.',
			'ran-booster'
		),
		release_page_invalid: __(
			'The release page does not match this repository.',
			'ran-booster'
		),
		release_draft: __('Draft releases are excluded.', 'ran-booster'),
		tag_not_version: __(
			'The release tag is not an accepted version.',
			'ran-booster'
		),
		prerelease_not_allowed: __(
			'Pre-releases are excluded from the selected track.',
			'ran-booster'
		),
	};
	for (const drop of Array.isArray(report.drops)
		? report.drops.slice(0, 8)
		: []) {
		if (!drop || !Object.hasOwn(reasons, drop.reason)) {
			continue;
		}
		paragraph(
			drop.tag
				? sprintf(
						/* translators: 1: screened original release tag, 2: fixed reason the release was skipped. */
						__('%1$s: %2$s', 'ran-booster'),
						drop.tag,
						reasons[drop.reason]
					)
				: reasons[drop.reason]
		);
	}
	if (report.truncated === true) {
		paragraph(
			__(
				'The skipped-release sample is incomplete. Counts include skips not shown here.',
				'ran-booster'
			)
		);
	}
};

const initializeManagedReleaseBrowser = (managedBrowser) => {
	const { __, sprintf } = wp.i18n;
	const branch = Boolean(managedBrowser.dataset.ranBoosterBranchStable);
	if (
		managedBrowser.dataset.ranBoosterManagedReleaseBrowserDisabled ===
			'true' ||
		!managedBrowser.dataset.ranBoosterManagedReleaseListNonce ||
		(!branch &&
			!managedBrowser.dataset.ranBoosterManagedReleaseInspectNonce)
	) {
		return;
	}
	if (managedReleaseBrowsers.has(managedBrowser)) {
		return;
	}
	managedReleaseBrowsers.add(managedBrowser);
	const observations = managedBrowser.querySelector(
		'[data-ran-booster-release-observations]'
	);
	const candidates = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-candidates]'
	);
	const candidateList = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-candidate-list]'
	);
	const placeholder = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-placeholder]'
	);
	const showPlaceholder = (visible) => {
		if (placeholder) {
			placeholder.hidden = !visible;
		}
	};
	const heading = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-heading]'
	);
	const message = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-message]'
	);
	const review = branch
		? null
		: managedBrowser.querySelector(
				'[data-ran-booster-managed-release-review]'
			) ||
			managedBrowser
				.closest?.('#ran-booster-advanced-source-settings')
				?.querySelector?.(
					'[data-ran-booster-managed-release-review]'
				) ||
			document.querySelector?.(
				'[data-ran-booster-managed-release-review]'
			) ||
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
	const errorNotice = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-error]'
	);
	const errorMessage = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-error-message]'
	);
	let selected = null;
	let sequence = 0;
	const setStatus = (title, text) => {
		if (heading) {
			heading.textContent = title;
		}
		if (message) {
			message.textContent = text;
		}
	};
	const defaultReviewLabel = () => __('Review release', 'ran-booster');
	const applyReviewButtonState = ({
		enabled = false,
		label = defaultReviewLabel(),
		primary = false,
		reason = '',
	} = {}) => {
		if (!review) {
			return;
		}
		const panelOpen = isSwitchToBranchPanelOpen(document);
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
	const promptReview = () => {
		if (selected) {
			const isNewer = selected.candidate.version_relationship === 'newer';
			syncReviewButton({
				enabled: true,
				label: sprintf(
					/* translators: %s: selected release version. */
					__('Review %s', 'ran-booster'),
					selected.candidate.version
				),
				primary: isNewer,
			});
		}
		setStatus(__('Releases loaded', 'ran-booster'), '');
	};
	const canInspect = (relationship) =>
		relationship === 'newer' ||
		relationship === 'same' ||
		(relationship === 'older' &&
			managedBrowser.dataset.ranBoosterManagedReleaseOlder === 'true');
	const clearError = () => {
		if (errorNotice) {
			errorNotice.hidden = true;
		}
	};
	const showError = (text, hint = null) => {
		if (errorMessage) {
			errorMessage.textContent = text;
			appendLookupHint(errorMessage, hint);
		}
		if (errorNotice) {
			errorNotice.hidden = false;
		}
	};
	const setListBusy = (busy) => {
		managedBrowser.setAttribute('aria-busy', busy ? 'true' : 'false');
		if (candidates) {
			candidates.disabled = busy;
		}
		if (busy) {
			syncReviewButton({
				enabled: false,
				reason: __('Loading releases…', 'ran-booster'),
			});
		} else if (selected) {
			promptReview();
		}
	};
	const request = async (operation, extra = {}) => {
		const data = new FormData();
		if (branch) {
			data.append('view_source', 'branch');
		}
		data.append(
			'action',
			operation === 'list'
				? 'ran_booster_managed_release_list_candidates'
				: 'ran_booster_managed_release_inspect'
		);
		data.append(
			'expected_type',
			managedBrowser.dataset.ranBoosterManagedReleaseType
		);
		data.append(
			'expected_identifier',
			managedBrowser.dataset.ranBoosterManagedReleaseIdentifier
		);
		data.append(
			'expected_source_revision',
			managedBrowser.dataset.ranBoosterManagedReleaseRevision
		);
		data.append(
			'release_channel',
			managedBrowser.dataset.ranBoosterManagedReleaseChannel
		);
		data.append(
			'_wpnonce',
			operation === 'list'
				? managedBrowser.dataset.ranBoosterManagedReleaseListNonce
				: managedBrowser.dataset.ranBoosterManagedReleaseInspectNonce
		);
		Object.entries(extra).forEach(([key, value]) =>
			data.append(key, value)
		);
		const ajaxUrl = managedBrowser.dataset.ranBoosterManagedReleaseAjaxUrl;
		let requestUrl = ajaxUrl;
		try {
			const parsedUrl = new URL(ajaxUrl);
			requestUrl = `${parsedUrl.pathname}${parsedUrl.search}${parsedUrl.hash}`;
		} catch {
			// Relative AJAX URLs are already safe for same-origin requests.
		}
		const response = await window.fetch(requestUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: data,
		});
		if (!response.ok) {
			throw new Error('request_failed', { cause: response.status });
		}
		return response.json();
	};
	const chosenHost = managedBrowser.querySelector(
		'[data-ran-booster-managed-release-chosen]'
	);
	let activeReview;
	const clearChosen = () => {
		activeReview?.teardown();
		activeReview = null;
		chosenHost?.replaceChildren();
	};
	const showChosen = (fields, relationship, version, body, footer) => {
		const form = document.createElement('form');
		form.className = 'ran-booster-switch-confirmation__form';
		form.id = 'ran-booster-managed-release-form-' + ++managedReleaseFormId;
		form.method = 'post';
		form.action = managedBrowser.dataset.ranBoosterManagedReleasePostUrl;
		const values = {
			action: 'ran_booster_release_install_chosen',
			expected_type: managedBrowser.dataset.ranBoosterManagedReleaseType,
			expected_identifier:
				managedBrowser.dataset.ranBoosterManagedReleaseIdentifier,
			expected_source_revision:
				managedBrowser.dataset.ranBoosterManagedReleaseRevision,
			release_channel:
				managedBrowser.dataset.ranBoosterManagedReleaseChannel,
			...fields,
		};
		for (const [name, value] of Object.entries(values)) {
			const input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			form.append(input);
		}
		const button = document.createElement('button');
		button.type = 'submit';
		button.className = review.className;
		button.classList?.remove?.('is-outline');
		button.classList?.add?.('is-solid');
		button.setAttribute('form', form.id);
		if (relationship === 'older') {
			const warning = document.createElement('p');
			warning.className = 'ran-booster-switch-dialog__database';
			warning.textContent = __(
				'Installing the older release replaces the package files. Database changes will remain. Have a recent database backup ready.',
				'ran-booster'
			);
			const label = document.createElement('label');
			label.className = 'ran-booster-switch-dialog__consent';
			const input = document.createElement('input');
			input.type = 'checkbox';
			input.name = 'confirm_older';
			input.value = '1';
			input.required = true;
			button.disabled = true;
			input.addEventListener('change', () => {
				button.disabled = !input.checked;
			});
			label.append(
				input,
				__(
					"I understand the database won't be rolled back.",
					'ran-booster'
				)
			);
			form.append(warning, label);
		}
		if (relationship === 'same') {
			button.textContent = sprintf(
				/* translators: %s: selected release version. */
				wp.i18n._x(
					'Reinstall %s',
					'chosen release version',
					'ran-booster'
				),
				version
			);
		} else if (relationship === 'older') {
			button.textContent = sprintf(
				/* translators: %s: selected release version. */
				__('Downgrade to %s', 'ran-booster'),
				version
			);
		} else {
			button.textContent = sprintf(
				/* translators: %s: selected release version. */
				__('Upgrade to %s', 'ran-booster'),
				version
			);
		}
		const title = sprintf(
			/* translators: %s: versioned installation action, such as Upgrade to 2.0. */
			__('%s?', 'ran-booster'),
			button.textContent
		);
		body.append(form);
		footer.append(button);
		return title;
	};

	const inspect = async () => {
		if (
			activeReview?.isOpen ||
			!selected ||
			review?.getAttribute('aria-disabled') === 'true'
		) {
			return;
		}
		const { candidate, input, renderRelationship } = selected;
		clearChosen();
		clearError();
		const current = ++sequence;
		const body = document.createElement('div');
		body.className = 'ran-booster-switch-dialog';
		const outcome = document.createElement('p');
		outcome.setAttribute('role', 'status');
		outcome.textContent = sprintf(
			/* translators: %s: selected release version. */
			__('Checking release %s…', 'ran-booster'),
			candidate.version
		);
		body.append(outcome);
		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const cancel = document.createElement('button');
		cancel.type = 'button';
		cancel.className = review.className;
		cancel.classList?.remove?.('is-solid');
		cancel.classList?.add?.('is-outline');
		cancel.textContent = __('Cancel', 'ran-booster');
		footer.append(cancel);
		chosenHost.append(body, footer);
		const handle = window.ranBoosterOpenDialog?.(review, body, {
			/* translators: %s: selected release version. */
			title: sprintf(__('Review %s', 'ran-booster'), candidate.version),
			size: 'medium',
			footer,
		});
		if (!handle) {
			clearChosen();
			showError(
				__(
					'The release review could not open. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}
		activeReview = handle;
		cancel.addEventListener('click', () => {
			++sequence;
			handle.close();
		});
		const isCurrent = () =>
			current === sequence &&
			handle.isOpen &&
			body.isConnected &&
			body.parentNode !== chosenHost;
		try {
			const response = await request('inspect', {
				release_id: candidate.release_id,
				release_tag: candidate.tag,
			});
			if (!isCurrent()) {
				return;
			}
			if (!response.successful || response.code !== 'release_ready') {
				const reason = response.data?.rejection_reason;
				if (
					response.code === 'unable_to_check' &&
					reason === 'rate_limited'
				) {
					const { host, content } =
						window.ranBoosterNotice.create('warning');
					const text = document.createElement('p');
					text.textContent = rateLimitMessage(
						response.data?.rate_limit
					);
					appendLookupHint(text, response.data?.lookup_hint);
					content.append(text);
					host.setAttribute('role', 'alert');
					body.replaceChildren(host);
					return;
				}
				let rejection;
				if (reason === 'digest_missing') {
					rejection = __(
						'The release ZIP has no published digest.',
						'ran-booster'
					);
				} else if (
					[
						'package_asset_missing',
						'package_asset_ambiguous',
					].includes(reason)
				) {
					rejection = __(
						'This release has no qualifying ZIP.',
						'ran-booster'
					);
				} else if (
					[
						'package_header_missing',
						'package_header_invalid',
						'package_header_ambiguous',
						'release_version_mismatch',
					].includes(reason)
				) {
					rejection = __(
						'The release ZIP has no matching package version header.',
						'ran-booster'
					);
				}
				if (rejection) {
					outcome.textContent = rejection;
					return;
				}
				throw new Error('inspection_failed');
			}
			const { version, version_relationship: relationship } =
				response.data;
			candidate.version_relationship = relationship;
			renderRelationship(relationship, version);
			if (input.disabled) {
				input.checked = false;
				selected = null;
			}
			const fields = response.data.chosen_install;
			if (!canInspect(relationship) || !version) {
				const blockedReason =
					relationship === 'older'
						? __(
								'Downgrades are unavailable for this package.',
								'ran-booster'
							)
						: __('Version comparison unavailable', 'ran-booster');
				outcome.textContent = blockedReason;
				if (!selected) {
					syncReviewButton({
						enabled: false,
						reason: blockedReason,
					});
				} else {
					promptReview();
				}
				return;
			}
			if (selected) {
				promptReview();
			}
			outcome.textContent = sprintf(
				/* translators: 1: installed package version, 2: selected release version. */
				__('Installed: %1$s → Selected: %2$s', 'ran-booster'),
				response.data.installed_version,
				version
			);
			if (
				fields?._wpnonce &&
				fields.release_id === candidate.release_id &&
				fields.release_tag === candidate.tag &&
				fields.release_version === version &&
				fields.artifact_identity &&
				fields.artifact_sha256 &&
				fields.installed_version === response.data.installed_version
			) {
				handle.setTitle(
					showChosen(fields, relationship, version, body, footer)
				);
			} else {
				const reason = document.createElement('p');
				reason.textContent =
					relationship === 'same'
						? __(
								'This release matches the installed version. Reinstallation is unavailable.',
								'ran-booster'
							)
						: __(
								'This release passed inspection. Installation from this picker is unavailable.',
								'ran-booster'
							);
				body.append(reason);
				const screenUrl =
					managedBrowser.dataset.ranBoosterManagedReleaseWordpressUrl;
				if (relationship === 'newer' && screenUrl) {
					const link = document.createElement('a');
					link.href = screenUrl;
					link.textContent =
						managedBrowser.dataset.ranBoosterManagedReleaseType ===
						'theme'
							? __('Open WordPress Themes', 'ran-booster')
							: __('Open WordPress Plugins', 'ran-booster');
					body.append(link);
				}
			}
		} catch {
			if (isCurrent()) {
				outcome.textContent = __(
					'Booster could not check the selected release. Use Check now and try again.',
					'ran-booster'
				);
			}
		}
	};
	const list = async () => {
		clearChosen();
		const current = ++sequence;
		renderListingObservations(observations);
		selected = null;
		clearError();
		setListBusy(true);
		if (candidateList) {
			if (window.htmx?.swap) {
				window.htmx.swap(candidateList, '', {
					swapStyle: 'innerHTML',
					swapDelay: 0,
					settleDelay: 0,
					transition: false,
					ignoreTitle: true,
				});
			} else {
				candidateList.replaceChildren();
			}
		}
		if (candidates) {
			candidates.hidden = true;
		}
		showPlaceholder(true);
		setStatus(
			wp.i18n.__('Checking published releases…', 'ran-booster'),
			wp.i18n.__(
				'Reading eligible candidates for this managed package.',
				'ran-booster'
			)
		);
		let lookupHint = null;
		let failureMessage;
		try {
			const response = await request('list');
			if (current !== sequence) {
				return;
			}
			if (response.successful === false) {
				if (response.code === 'unable_to_check') {
					lookupHint = response.data?.lookup_hint;
					failureMessage =
						lookupHint ||
						response.data?.rejection_reason === 'rate_limited'
							? rateLimitMessage(response.data?.rate_limit)
							: wp.i18n.__(
									'Booster could not list releases for this package. Try again.',
									'ran-booster'
								);
				} else if (
					response.code === 'source_changed' ||
					response.code === 'invalid_request'
				) {
					failureMessage = wp.i18n.__(
						'Refresh the package page and try again.',
						'ran-booster'
					);
				}
			}
			const releases = Array.isArray(response.data?.candidates)
				? response.data.candidates.slice(0, 8)
				: [];
			if (
				!response.successful ||
				!['release_candidates_available', 'no_releases'].includes(
					response.code
				) ||
				!candidateList
			) {
				throw new Error('no_releases');
			}
			if (response.code === 'no_releases') {
				const empty = document.createElement('p');
				empty.className = 'ran-booster-release-candidate';
				empty.textContent = wp.i18n.__(
					'No eligible releases were found in this search.',
					'ran-booster'
				);
				candidateList.append(empty);
				if (candidates) {
					candidates.hidden = false;
					showPlaceholder(false);
				}
				setStatus(
					wp.i18n.__('No eligible releases found', 'ran-booster'),
					empty.textContent
				);
				if (!branch) {
					syncReviewButton({
						enabled: false,
						reason: __(
							'No eligible releases are available to review.',
							'ran-booster'
						),
					});
				}
				renderListingObservations(observations, response.data, branch);
				return;
			}
			if (releases.length === 0) {
				throw new Error('invalid_candidates');
			}
			renderListingObservations(observations, response.data, branch);
			const inspectable = releases.filter((candidate) =>
				canInspect(candidate.version_relationship)
			);
			const newerCandidate = inspectable.find(
				(candidate) => candidate.version_relationship === 'newer'
			);
			const preferredCandidate = branch
				? releases.find(
						(candidate) => candidate.latest_eligible === true
					) || releases[0]
				: inspectable[0] || releases[0];
			const installedCandidate = releases.find(
				(candidate) => candidate.version_relationship === 'same'
			);
			const preselected =
				newerCandidate || installedCandidate || inspectable[0];
			const visible = [preferredCandidate];
			if (installedCandidate && !visible.includes(installedCandidate)) {
				visible.push(installedCandidate);
			}
			const earlier = releases.filter(
				(candidate) => !visible.includes(candidate)
			);
			const appendCandidate = (candidate, target) => {
				const label = document.createElement('label');
				label.className = 'ran-booster-release-candidate';
				const input = document.createElement('input');
				input.type = 'radio';
				input.name = 'ran_booster_managed_release_candidate';
				input.dataset.releaseId = String(candidate.release_id);
				const description = document.createElement('span');
				const renderRelationship = (relationship, version) => {
					input.disabled = branch || !canInspect(relationship);
					const latest =
						candidate === preferredCandidate &&
						(!branch || candidate.latest_eligible === true) &&
						(relationship === 'older' || canInspect(relationship))
							? __('Latest eligible', 'ran-booster')
							: '';
					let marker;
					if (relationship === 'older') {
						marker = __('Older than installed', 'ran-booster');
					} else if (relationship === 'same') {
						marker = __('Installed/current', 'ran-booster');
					} else if (!canInspect(relationship)) {
						marker = __(
							'Version comparison unavailable',
							'ran-booster'
						);
					} else {
						marker = __('Newer than installed', 'ran-booster');
					}
					const tag =
						candidate.tag?.replace(/^v/i, '') === version
							? ''
							: candidate.tag;
					description.textContent = [
						version,
						tag,
						candidate.prerelease
							? __('Preview', 'ran-booster')
							: '',
						latest,
						marker,
					]
						.filter(Boolean)
						.join(' · ');
				};
				renderRelationship(
					candidate.version_relationship,
					candidate.version
				);
				const row = { candidate, input, renderRelationship };
				input.addEventListener('change', () => {
					if (
						!input.checked ||
						input.disabled ||
						candidates?.disabled ||
						selected === row
					) {
						return;
					}
					clearChosen();
					selected = row;
					review?.setAttribute('aria-disabled', 'false');
					clearError();
					promptReview();
				});
				if (!branch && candidate === preselected) {
					input.checked = true;
					selected = row;
				}
				label.append(input, description);
				target.append(label);
			};
			visible.forEach((candidate) =>
				appendCandidate(candidate, candidateList)
			);
			if (response.data.installed_version && !installedCandidate) {
				const installed = document.createElement('p');
				installed.className =
					'ran-booster-release-candidate ran-booster-release-installed-version';
				installed.textContent = wp.i18n.sprintf(
					/* translators: %s: installed package version. */
					wp.i18n.__('Installed version: %s', 'ran-booster'),
					response.data.installed_version
				);
				candidateList.append(installed);
			}
			// Explain older releases blocked by downgrade policy once: in the earlier list when one is there, else under
			// the shown release. A switch from Branch may land on an older release, so its browser never explains this.
			const hasOlder = (rows) =>
				rows.some(
					(candidate) => candidate.version_relationship === 'older'
				);
			let olderNote = null;
			if (!branch && !canInspect('older') && hasOlder(releases)) {
				olderNote = document.createElement('p');
				const settingsUrl =
					managedBrowser.dataset
						.ranBoosterManagedReleaseDowngradesUrl;
				if (settingsUrl) {
					const name =
						wp.i18n.__('Allow downgrades', 'ran-booster').trim() ||
						'Allow downgrades';
					/* translators: %s: the linked "Allow downgrades" setting name. */
					const sentence = wp.i18n.__(
						'Older releases need %s in Settings.',
						'ran-booster'
					);
					const parts = sentence.split(/%(?:1\$)?s/);
					if (parts.length === 1) {
						// A translation without a placeholder keeps its text and gets the link after it.
						parts.push('');
						parts[0] += ' ';
					}
					parts.forEach((part, index) => {
						if (index > 0) {
							const link = document.createElement('a');
							link.href = settingsUrl;
							link.textContent = name;
							olderNote.append(link);
						}
						if (part) {
							olderNote.append(part);
						}
					});
				} else {
					olderNote.textContent = wp.i18n.__(
						'Downgrades are unavailable because package data migrations may not be reversible. For recovery, follow the package-specific instructions or restore a backup.',
						'ran-booster'
					);
				}
				if (!hasOlder(earlier)) {
					candidateList.append(olderNote);
				}
			}
			if (earlier.length > 0) {
				const { host: disclosure, body } = earlierReleasesDisclosure(
					wp.i18n.sprintf(
						/* translators: %d: number of earlier releases. */
						wp.i18n._n(
							'Show %d earlier release',
							'Show %d earlier releases',
							earlier.length,
							'ran-booster'
						),
						earlier.length
					)
				);
				if (olderNote && hasOlder(earlier)) {
					body.append(olderNote);
				}
				earlier.forEach((candidate) =>
					appendCandidate(candidate, body)
				);
				candidateList.append(disclosure);
				mountDisclosure(disclosure);
			}
			if (candidates) {
				candidates.hidden = false;
				showPlaceholder(false);
			}
			if (!branch) {
				const trackForm =
					host?.querySelector?.(
						'form.ran-booster-release-channel-form'
					) ||
					document.querySelector?.(
						'form.ran-booster-release-channel-form'
					);
				const isDisabledPolicy =
					trackForm?.dataset?.ranBoosterReleaseChannelPolicy ===
					'disabled';
				const allowDowngrades =
					trackForm?.dataset?.ranBoosterAllowDowngrades === 'true' ||
					canInspect('older');
				const canGoBack = (relationship) =>
					!isDisabledPolicy &&
					(relationship === 'same' ||
						(relationship === 'older' && allowDowngrades));
				const goBackCandidate = releases.find(
					(candidate) =>
						!candidate.prerelease &&
						canGoBack(candidate.version_relationship)
				);
				const goBackVersion = goBackCandidate?.version
					? String(goBackCandidate.version).replace(/^v/i, '')
					: '';
				if (trackForm) {
					if (goBackVersion) {
						trackForm.dataset.ranBoosterGoBackVersion =
							goBackVersion;
					} else {
						delete trackForm.dataset.ranBoosterGoBackVersion;
					}
					const goBackNode = trackForm.querySelector?.(
						'[data-ran-booster-release-track-go-back]'
					);
					if (goBackNode) {
						if (goBackVersion) {
							goBackNode.textContent = sprintf(
								/* translators: %s: available stable release version without leading v. */
								__(
									'To go back sooner, choose v%s below.',
									'ran-booster'
								),
								goBackVersion
							);
							goBackNode.hidden = false;
						} else {
							goBackNode.textContent = '';
							goBackNode.hidden = true;
						}
					}
				}
			}
			if (branch) {
				setStatus(__('Releases loaded', 'ran-booster'), '');
			} else if (selected) {
				promptReview();
			} else if (
				releases.some(
					(candidate) => candidate.version_relationship !== 'older'
				)
			) {
				syncReviewButton({
					enabled: false,
					reason: __(
						'Version comparison unavailable.',
						'ran-booster'
					),
				});
				setStatus(
					__('Version comparison unavailable', 'ran-booster'),
					__(
						'Booster could not compare these release versions with the installed version.',
						'ran-booster'
					)
				);
			} else {
				syncReviewButton({
					enabled: false,
					reason: __(
						'No current or newer release is available to review.',
						'ran-booster'
					),
				});
				if (
					managedBrowser.dataset.ranBoosterManagedReleaseChannel ===
					'prerelease'
				) {
					const { host: warning, content } =
						window.ranBoosterNotice.create('warning', {
							className: 'ran-booster-release-candidate__warning',
							scope: 'global',
						});
					const text = document.createElement('p');
					text.textContent = wp.i18n.__(
						'Preview track currently offers only versions older than installed. WordPress Updates will not downgrade this package.',
						'ran-booster'
					);
					content.append(text);
					candidateList.append(warning);
				}
				setStatus(
					wp.i18n.__(
						'No current or newer published release found',
						'ran-booster'
					),
					wp.i18n.__(
						'Every available release is older. WordPress Updates will not downgrade this package.',
						'ran-booster'
					)
				);
			}
		} catch (error) {
			if (current === sequence) {
				if (
					error?.message === 'request_failed' &&
					Number.isInteger(error.cause)
				) {
					failureMessage = sprintf(
						/* translators: %d: HTTP status returned by the site's release list endpoint. */
						__(
							'This site returned HTTP %d while loading releases. Try again. If this continues, check the site’s server logs.',
							'ran-booster'
						),
						error.cause
					);
				}
				showPlaceholder(false);
				failureMessage ??= wp.i18n.__(
					'Booster did not receive a usable response from this site. Refresh the page and try again.',
					'ran-booster'
				);
				if (!branch) {
					syncReviewButton({
						enabled: false,
						reason: __(
							'Releases could not be loaded. Use Check now and try again.',
							'ran-booster'
						),
					});
				}
				showError(failureMessage, lookupHint);
				setStatus(
					wp.i18n.__(
						'Published releases could not be checked',
						'ran-booster'
					),
					failureMessage
				);
			}
		} finally {
			if (current === sequence) {
				setListBusy(false);
			}
		}
	};
	review?.addEventListener('click', inspect);
	const host = managedBrowser.closest('[data-ran-booster-ui-disclosure]');
	if (branch) {
		host?.addEventListener('change', (event) => {
			if (!event.target.matches('[data-ran-booster-release-channel]')) {
				return;
			}
			let channel = event.target.value;
			if (event.target.type === 'checkbox') {
				channel = event.target.checked ? 'prerelease' : 'stable';
			}
			managedBrowser.dataset.ranBoosterManagedReleaseChannel = channel;
			managedBrowser.dataset.ranBoosterManagedReleaseListNonce =
				channel === 'stable'
					? managedBrowser.dataset.ranBoosterBranchStable
					: managedBrowser.dataset.ranBoosterBranchPreview;
			list();
		});
	}
	if (host && window.MutationObserver) {
		const loadWhenOpen = () => {
			const native = host.querySelector(':scope > details');
			const open = native
				? native.open
				: host
						.querySelector('[role="button"]')
						?.getAttribute('aria-expanded') === 'true';
			if (open) {
				observer.disconnect();
				if (!sequence) {
					list();
				}
			} else if (!branch && !sequence) {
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
	list();
};
(() => {
	'use strict';

	// The source switch bar message follows the track switch and readiness.
	// Readiness is the ready flag on the Use releases button; the not-ready
	// message and tooltip are server-rendered so each is one translatable string.
	const syncUseReleasesState = () => {
		const button = document.querySelector(
			'[data-ran-booster-use-releases]'
		);
		const summary = document.querySelector(
			'[data-ran-booster-use-releases-summary]'
		);
		if (!button || !summary) {
			return;
		}
		const ready = button.dataset.ranBoosterUseReleasesReady === 'true';
		const template = summary.dataset.ranBoosterUseReleasesSummary;
		const unavailable =
			summary.dataset.ranBoosterUseReleasesSummaryUnavailable;
		const summaryBadge = document.querySelector(
			'[data-ran-booster-release-track-summary]'
		);
		const track =
			summaryBadge?.dataset?.ranBoosterTrackShort ||
			summaryBadge?.textContent?.trim();
		if (ready && template && track) {
			summary.textContent = template.replace('%s', track);
		} else if (!ready && unavailable) {
			summary.textContent = unavailable;
		}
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
			const preview =
				event.target.type === 'checkbox'
					? Boolean(event.target.checked)
					: event.target.value === 'prerelease';
			const i18n = typeof wp !== 'undefined' ? wp?.i18n : null;
			const translate = i18n?.__ || ((text) => text);
			summary.textContent = preview
				? summary.dataset?.ranBoosterTrackPreviewLabel ||
					translate('Preview track', 'ran-booster')
				: summary.dataset?.ranBoosterTrackStableLabel ||
					translate('Stable track', 'ran-booster');
			if (summary.dataset) {
				summary.dataset.ranBoosterTrackShort = preview
					? summary.dataset.ranBoosterTrackPreviewShort ||
						translate('Preview', 'ran-booster')
					: summary.dataset.ranBoosterTrackStableShort ||
						translate('Stable', 'ran-booster');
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
		input.checked =
			form.dataset?.ranBoosterReleaseChannelCurrent === 'prerelease';
		const confirmInput = form.querySelector?.(
			'input[name="confirm_channel_change"]'
		);
		if (confirmInput) {
			confirmInput.value = '0';
		}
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
					return;
				}
				const targetChannel = input.checked ? 'prerelease' : 'stable';
				if (channelAskFirstSpec(form, targetChannel)) {
					event.preventDefault();
					confirmAndSubmitManagedChannel(form, input, targetChannel);
				}
			},
			true
		);
		const revealChannelSaveOnFailure = (event) => {
			const elt = event.detail?.elt || event.target;
			const form = elt?.matches?.('form.ran-booster-release-channel-form')
				? elt
				: elt?.closest?.('form.ran-booster-release-channel-form');
			if (!form) {
				return;
			}
			delete form.dataset.ranBoosterChannelSubmitting;
			form.dataset.ranBoosterChannelFailed = '1';
			const saveButton = form.querySelector?.(
				'[data-ran-booster-toggle-save]'
			);
			if (saveButton) {
				saveButton.hidden = false;
			}
		};
		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:timeout',
			'htmx:swapError',
		].forEach((type) =>
			document.addEventListener(type, revealChannelSaveOnFailure)
		);
		document.addEventListener('htmx:afterRequest', (event) => {
			const elt = event.detail?.elt || event.target;
			const form = elt?.matches?.('form.ran-booster-release-channel-form')
				? elt
				: elt?.closest?.('form.ran-booster-release-channel-form');
			if (form && form.isConnected) {
				delete form.dataset.ranBoosterChannelSubmitting;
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
		const managedBrowser = document.querySelector(
			'[data-ran-booster-managed-release-browser]'
		);
		if (managedBrowser) {
			initializeManagedReleaseBrowser(managedBrowser);
			activeCreateReleaseCleanup?.();
			activeCreateReleaseCleanup = null;
			return;
		}
		if (event.detail?.target?.id === 'wpbody-content') {
			initializeCreateReleaseWorkflow();
		}
	};

	document.addEventListener(
		'htmx:afterSwap',
		initializeManagedReleaseBrowserAfterSwap
	);

	const boundSwitchDocuments = new WeakSet();

	const OUTLINE_BUTTON_CLASS =
		'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline';
	const PRIMARY_BUTTON_CLASS =
		'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid';

	function setHiddenInput(form, name, value) {
		let input = form.querySelector(
			'input[type="hidden"][name="' + name + '"]'
		);
		if (!input) {
			input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			form.appendChild(input);
		}
		input.value = value;
	}

	function setHiddenInputs(form, fields) {
		Object.entries(fields).forEach(([name, value]) => {
			if (value === null || value === undefined) {
				removeHiddenInput(form, name);
			} else {
				setHiddenInput(form, name, value);
			}
		});
	}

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

	function clearReturnConfirmation(form) {
		clearHiddenInputs(form, [
			'confirm_return',
			'confirmed_branch',
			'confirmed_commit',
			'confirmed_branch_version',
			'confirmed_installed_version',
			'confirmed_branch_older',
			'confirmed_return_nonce',
			'confirm_older_branch',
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

	function appendPreflightErrorContent(target, data, fallbackMessage) {
		let message =
			typeof data?.message === 'string' && data.message
				? data.message
				: fallbackMessage;
		if (data?.rate_limit && typeof data.rate_limit === 'object') {
			message = rateLimitMessage(data.rate_limit);
			if (
				typeof data.message_suffix === 'string' &&
				data.message_suffix
			) {
				message += ` ${data.message_suffix}`;
			}
		}
		target.appendChild(document.createTextNode(message));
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
				appendPreflightErrorContent(primary, data, fallback);
				const actions = ensureNoticeActions(sharedNotice);
				actions.replaceChildren();
				appendRetry(actions);
				actions.hidden = actions.children.length === 0;
				sharedNotice.hidden = false;
				releaseSharedNotice(sharedNotice);
				sharedNotice.scrollIntoView?.({ block: 'nearest' });
				sharedNotice.focus?.();
				return;
			}
		}

		const switchBar = form.matches?.('.ran-booster-release-return-form')
			? form
			: document.querySelector(
					'[data-ran-booster-source-switch-bar="branch"]'
				);
		const host = switchBar?.parentNode || form.parentNode;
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
		appendPreflightErrorContent(paragraph, data, fallback);
		target.appendChild(paragraph);
		if (typeof form.requestSubmit === 'function') {
			const actions = ensureNoticeActions(notice, target);
			appendRetry(actions);
			actions.hidden = actions.children.length === 0;
		}
		if (switchBar && switchBar.parentNode === host) {
			switchBar.after(notice);
		} else {
			host.prepend(notice);
		}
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

	function closeDialogHandle(handle) {
		if (typeof handle.close === 'function') {
			handle.close();
		} else {
			handle.teardown?.();
		}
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

	async function postPreflightRequest(url, fields) {
		const body = new URLSearchParams(fields);
		try {
			const response = await window.fetch(url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type':
						'application/x-www-form-urlencoded; charset=UTF-8',
				},
				body: body.toString(),
			});
			return {
				failed: false,
				payload: response.ok ? await response.json() : null,
			};
		} catch {
			return { failed: true, payload: null };
		}
	}

	function openConfirmationDialogShell(form, submitter, spec) {
		const { __ } = wp.i18n;
		const appendParagraph = (className, text) => {
			if (!text) {
				return;
			}
			const p = document.createElement('p');
			p.className = className;
			p.textContent = text;
			body.appendChild(p);
		};
		const body = document.createElement('div');
		body.className = 'ran-booster-switch-dialog';
		appendParagraph(
			'ran-booster-switch-dialog__versions',
			spec.versionText
		);
		appendParagraph('ran-booster-switch-dialog__note', spec.beforeNote);
		appendParagraph(
			'ran-booster-switch-dialog__database',
			spec.databaseText
		);
		appendParagraph('ran-booster-switch-dialog__note', spec.afterNote);

		let olderCheckbox = null;
		if (spec.isOlder) {
			const consentLabel = document.createElement('label');
			consentLabel.className = 'ran-booster-switch-dialog__consent';
			olderCheckbox = document.createElement('input');
			olderCheckbox.type = 'checkbox';
			olderCheckbox.setAttribute(spec.olderConsentAttr, '');
			const consentText = document.createElement('span');
			consentText.textContent = __(
				"I understand the database won't be rolled back.",
				'ran-booster'
			);
			consentLabel.append(olderCheckbox, consentText);
			body.appendChild(consentLabel);
		}

		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const makeButton = (attr, text, value = '') => {
			const button = document.createElement('button');
			button.type = 'button';
			button.className = OUTLINE_BUTTON_CLASS;
			button.setAttribute(attr, value);
			button.textContent = text;
			return button;
		};
		const cancelButton = makeButton(
			spec.cancelAttr,
			__('Cancel', 'ran-booster')
		);
		const confirmButton = makeButton(spec.confirmAttr, spec.confirmLabel);
		if (spec.isOlder) {
			confirmButton.disabled = true;
		}
		footer.appendChild(cancelButton);
		const extraButton = spec.extraButton
			? makeButton(
					spec.extraButton.attr,
					spec.extraButton.label,
					spec.extraButton.value
				)
			: null;
		if (extraButton) {
			footer.appendChild(extraButton);
		}
		footer.appendChild(confirmButton);

		let host = form.querySelector('[data-ran-booster-switch-dialog-host]');
		if (!host) {
			host = document.createElement('div');
			host.hidden = true;
			host.setAttribute('data-ran-booster-switch-dialog-host', '');
			form.appendChild(host);
		}
		host.replaceChildren(body, footer);

		const handle = window.ranBoosterOpenDialog(submitter || form, body, {
			title: spec.title,
			size: 'medium',
			footer,
		});
		if (!handle) {
			host.remove();
			spec.onFallback();
			return null;
		}
		olderCheckbox?.addEventListener('change', () => {
			confirmButton.disabled = !olderCheckbox.checked;
		});
		cancelButton.addEventListener('click', () => {
			spec.onCancel?.();
			closeDialogHandle(handle);
		});
		const allButtons = [cancelButton, extraButton, confirmButton].filter(
			Boolean
		);
		return {
			handle,
			host,
			olderCheckbox,
			confirmButton,
			extraButton,
			finalize() {
				allButtons.forEach((button) => {
					button.disabled = true;
				});
				handle.teardown?.();
				host.remove();
			},
		};
	}

	function relationshipValue(relationship, same, older, fallback) {
		if (relationship === 'same') {
			return same;
		}
		return relationship === 'older' ? older : fallback;
	}

	function openSwitchConfirmationDialog(
		form,
		submitter,
		payload,
		expectedChannel,
		expectedChoice
	) {
		const { __, sprintf } = wp.i18n;
		const str = (key, fallback = '') =>
			typeof payload?.[key] === 'string' ? payload[key] : fallback;
		const installedVersion = str('installed_version');
		const releaseVersion = str('release_version');
		const relationship = str('version_relationship', 'newer');
		const isOlder = relationship === 'older';
		const confirmedInstalledVersion = str('confirmed_installed_version');
		if (
			!str('release_identity') ||
			!str('release_tag') ||
			!releaseVersion ||
			!str('confirmed_release_nonce') ||
			(expectedChoice === 'installed' &&
				(!confirmedInstalledVersion ||
					confirmedInstalledVersion !== installedVersion))
		) {
			showSwitchPreflightError(form, null);
			return;
		}

		let versionText = '';
		if (installedVersion && releaseVersion) {
			versionText = sprintf(
				/* translators: 1: currently installed version, 2: published release version to install. */
				__(
					'Installed: %1$s. Latest eligible release: %2$s.',
					'ran-booster'
				),
				installedVersion,
				releaseVersion
			);
		} else if (releaseVersion) {
			versionText = sprintf(
				/* translators: %s: published release version to install. */
				__('Latest eligible release: %s.', 'ran-booster'),
				releaseVersion
			);
		}
		let afterNote = '';
		if (relationship === 'same' || payload?.matching_release) {
			afterNote = __(
				'Same version: this replaces the installed files with the release.',
				'ran-booster'
			);
		} else if (isOlder) {
			afterNote = __(
				"This release is older than what's installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.",
				'ran-booster'
			);
		}
		const confirmLabel = sprintf(
			relationshipValue(
				relationship,
				/* translators: %s: release version to install. */
				__('Reinstall %s (current)', 'ran-booster'),
				/* translators: %s: release version to install. */
				__('Install %s (latest)', 'ran-booster'),
				/* translators: %s: release version to install. */
				__('Upgrade to %s (latest)', 'ran-booster')
			),
			releaseVersion
		);
		const matching = payload?.matching_release;
		const hasMatching =
			matching?.release_identity &&
			matching?.release_tag &&
			matching?.release_version &&
			matching?.confirmed_release_nonce &&
			matching?.confirmed_installed_version === installedVersion &&
			matching?.version_relationship === 'same' &&
			installedVersion;

		const dialog = openConfirmationDialogShell(form, submitter, {
			title: __('Switch to releases?', 'ran-booster'),
			versionText,
			beforeNote: str('fallback_message'),
			databaseText: __(
				'Installs immediately. After switching, Updates will be set to Manual.',
				'ran-booster'
			),
			afterNote,
			isOlder,
			olderConsentAttr: 'data-ran-booster-switch-older-consent',
			cancelAttr: 'data-ran-booster-switch-cancel',
			confirmAttr: 'data-ran-booster-switch-confirm',
			confirmLabel,
			extraButton: hasMatching
				? {
						attr: 'data-ran-booster-switch-choice',
						value: 'installed',
						label: sprintf(
							/* translators: %s: release version to install. */
							__('Reinstall %s (current)', 'ran-booster'),
							matching.release_version
						),
					}
				: null,
			onCancel: () => removeHiddenInput(form, 'switch_release_choice'),
			onFallback: () => submitSwitchForm(form, submitter, false),
		});
		if (!dialog) {
			return;
		}

		function installChoice(candidate, choice) {
			const candidateOlder =
				(candidate.version_relationship || relationship) === 'older';
			if (candidateOlder && !dialog.olderCheckbox?.checked) {
				return;
			}
			if (getSelectedReleaseChannel(form) !== expectedChannel) {
				closeDialogHandle(dialog.handle);
				dialog.host.remove();
				return;
			}
			dialog.finalize();
			setHiddenInputs(form, {
				switch_release_choice: choice,
				confirm_switch: '1',
				confirmed_release_identity: candidate.release_identity,
				confirmed_release_tag: candidate.release_tag,
				confirmed_release_version: candidate.release_version,
				confirmed_release_nonce: candidate.confirmed_release_nonce,
				artifact_identity: candidate.artifact_identity,
				artifact_sha256: candidate.artifact_sha256,
				confirmed_installed_version:
					candidate.confirmed_installed_version || null,
				confirmed_release_older: candidateOlder ? '1' : '0',
				confirm_older_release: candidateOlder ? '1' : null,
				...(candidateOlder
					? {}
					: {
							confirmed_older_release_identity: null,
							confirmed_older_release_tag: null,
							confirmed_older_release_nonce: null,
						}),
			});
			submitSwitchForm(form, submitter, true);
		}
		dialog.confirmButton.addEventListener('click', () =>
			installChoice(payload, expectedChoice)
		);
		dialog.extraButton?.addEventListener('click', () =>
			installChoice(matching, 'installed')
		);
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
		if (
			(spec.preflightSelector &&
				!form.matches?.(spec.preflightSelector)) ||
			(spec.requiresDialog !== false &&
				typeof window.ranBoosterOpenDialog !== 'function') ||
			typeof window.fetch !== 'function'
		) {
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
		submitter?.setAttribute('aria-busy', 'true');

		let result;
		try {
			result = await postPreflightRequest(request.url, {
				...readExpectedPackageFields(form),
				...request.fields,
			});
		} finally {
			lockedControls.forEach((control) => {
				control.disabled = false;
			});
			delete form.dataset[spec.checkingKey];
			submitter?.removeAttribute('aria-busy');
		}

		const { failed, payload } = result;
		if (failed || !payload || payload.successful !== true) {
			spec.onFailure(form, payload?.data || null);
			return;
		}
		spec.onSuccess(form, submitter, payload.data || {}, request);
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
				return {
					url,
					channel,
					fields: {
						action:
							form.getAttribute(
								'data-ran-booster-switch-preflight-action'
							) || 'ran_booster_release_switch_preflight',
						release_channel: channel,
						switch_release_choice: 'latest',
						_wpnonce: nonce,
					},
				};
			},
			controlsToLock: (form) => getReleaseChannelRadios(form),
			onFailure(form, data) {
				removeHiddenInput(form, 'switch_release_choice');
				showSwitchPreflightError(form, data);
			},
			onSuccess(form, submitter, data, request) {
				const payloadChannel =
					typeof data?.channel === 'string' ? data.channel : '';
				if (
					getSelectedReleaseChannel(form) !== request.channel ||
					(payloadChannel && payloadChannel !== request.channel)
				) {
					return;
				}
				openSwitchConfirmationDialog(
					form,
					submitter,
					data,
					request.channel,
					'latest'
				);
			},
		});
	}

	function hideReturnInlineError(panel) {
		const notice = panel?.querySelector?.(
			'[data-ran-booster-return-error]'
		);
		if (!notice) {
			return;
		}
		const messageEl = notice.querySelector?.(
			'[data-ran-booster-return-error-message]'
		);
		if (messageEl) {
			messageEl.replaceChildren();
		}
		notice.hidden = true;
	}

	function showReturnInlineError(form, data, fallbackMessage) {
		clearReturnConfirmation(form);
		const panel = form.closest?.(
			'[data-ran-booster-switch-to-branch-panel]'
		);
		const notice = panel?.querySelector?.(
			'[data-ran-booster-return-error]'
		);
		const messageEl = notice?.querySelector?.(
			'[data-ran-booster-return-error-message]'
		);
		if (!notice || !messageEl) {
			showSwitchPreflightError(
				form,
				data,
				fallbackMessage,
				clearReturnConfirmation
			);
			return;
		}
		messageEl.replaceChildren();
		appendPreflightErrorContent(messageEl, data, fallbackMessage);
		notice.hidden = false;
	}

	function setReturnLookupStatus(panel, state, data, fallbackMessage) {
		const statusEl = panel?.querySelector?.(
			'[data-ran-booster-return-lookup-status]'
		);
		if (!statusEl) {
			return;
		}
		statusEl.replaceChildren();
		statusEl.classList?.toggle?.('is-ok', state === 'ok');
		statusEl.classList?.toggle?.('is-error', state === 'error');
		if (state === 'clear') {
			statusEl.hidden = true;
			return;
		}
		if (state === 'ok') {
			statusEl.textContent = typeof data === 'string' ? data : '';
			statusEl.hidden = !statusEl.textContent;
			return;
		}
		appendPreflightErrorContent(statusEl, data, fallbackMessage);
		statusEl.hidden = false;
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
		const form = panel.querySelector?.('.ran-booster-release-return-form');
		if (form) {
			clearReturnConfirmation(form);
		}
		if (confirmStep) {
			confirmStep.replaceChildren();
			confirmStep.hidden = true;
		}
		if (chooseStep) {
			chooseStep.hidden = false;
		}
		if (options.focusBranch) {
			const branchInput = panel.querySelector?.(
				'input[name="target_branch"]'
			);
			branchInput?.focus?.();
		}
	}

	function closeSwitchToBranchDisclosure(panel, options = {}) {
		resetReturnStepToChoose(panel);
		hideReturnInlineError(panel);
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
			const expandedTrigger = host.querySelector?.(
				'[aria-expanded="true"]'
			);
			trigger =
				expandedTrigger || host.querySelector?.('[aria-expanded]');
			if (expandedTrigger) {
				expandedTrigger.click?.();
			}
		}
		syncSwitchToBranchOpenLocks(document);
		if (options.focusTrigger) {
			trigger?.focus?.();
		}
	}

	function wireInlineReturnConfirmation(panel, confirmContainer) {
		if (!confirmContainer) {
			return;
		}
		const olderCheckbox = confirmContainer.querySelector?.(
			'input[name="confirm_older_branch"]'
		);
		const confirmSubmit = confirmContainer.querySelector?.(
			'[data-ran-booster-return-confirm-submit]'
		);
		if (olderCheckbox && confirmSubmit) {
			confirmSubmit.disabled = !olderCheckbox.checked;
			olderCheckbox.addEventListener('change', () => {
				confirmSubmit.disabled = !olderCheckbox.checked;
			});
		}
		const changeBranch = confirmContainer.querySelector?.(
			'[data-ran-booster-return-change-branch]'
		);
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

	function renderInlineReturnConfirmation(form, payload) {
		const { __, sprintf } = wp.i18n;
		const branchFallback = __(
			'The target branch could not be checked. No package was installed and no package settings were changed.',
			'ran-booster'
		);
		const str = (key) =>
			typeof payload?.[key] === 'string' ? payload[key] : '';
		const branch = str('branch');
		const commit = str('commit');
		const shortCommit = str('short_commit') || commit.slice(0, 7);
		const branchVersion = str('branch_version');
		const installedVersion = str('installed_version');
		const relationship =
			str('relationship') || str('version_relationship') || 'newer';
		const isOlder = relationship === 'older';
		const confirmedNonce = str('confirmed_return_nonce');
		if (
			!branch ||
			!/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/.test(commit) ||
			!branchVersion ||
			!installedVersion ||
			!confirmedNonce
		) {
			showReturnInlineError(form, null, branchFallback);
			return;
		}

		const panel = form.closest?.(
			'[data-ran-booster-switch-to-branch-panel]'
		);
		const chooseStep = panel?.querySelector?.(
			'[data-ran-booster-return-step="choose"]'
		);
		const confirmStep = panel?.querySelector?.(
			'[data-ran-booster-return-step="confirm"]'
		);
		if (!panel || !chooseStep || !confirmStep) {
			showReturnInlineError(form, null, branchFallback);
			return;
		}

		const subdirectory =
			panel.getAttribute?.('data-ran-booster-return-subdirectory') || '';
		const confirmLabel = sprintf(
			relationshipValue(
				relationship,
				/* translators: %s: branch version to install. */
				__('Switch and reinstall %s', 'ran-booster'),
				/* translators: %s: branch version to install. */
				__('Switch and downgrade to %s', 'ran-booster'),
				/* translators: %s: branch version to install. */
				__('Switch and update to %s', 'ran-booster')
			),
			branchVersion
		);
		const versionLine = sprintf(
			/* translators: 1: currently installed version, 2: target branch name, 3: 7-character commit SHA, 4: branch package version. */
			__('Installed: %1$s → Branch %2$s @ %3$s (%4$s).', 'ran-booster'),
			installedVersion,
			branch,
			shortCommit,
			branchVersion
		);
		const afterNote = relationshipValue(
			relationship,
			__(
				'Same version: this replaces the installed files with the branch code.',
				'ran-booster'
			),
			__(
				"This branch version is older than what's installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.",
				'ran-booster'
			),
			''
		);

		const container = document.createElement('div');
		container.className = 'ran-booster-switch-confirmation';
		container.setAttribute('data-ran-booster-return-confirmation', '');
		container.setAttribute('role', 'region');
		container.setAttribute(
			'aria-labelledby',
			'ran-booster-return-confirmation-heading'
		);

		const header = document.createElement('div');
		header.className = 'ran-booster-switch-confirmation__header';
		const heading = document.createElement('h4');
		heading.id = 'ran-booster-return-confirmation-heading';
		heading.className = 'ran-booster-switch-confirmation__title';
		heading.tabIndex = -1;
		heading.textContent = __('Switch to Branch?', 'ran-booster');
		const changeBranchButton = document.createElement('button');
		changeBranchButton.type = 'button';
		changeBranchButton.className = OUTLINE_BUTTON_CLASS;
		changeBranchButton.setAttribute(
			'data-ran-booster-return-change-branch',
			''
		);
		changeBranchButton.textContent = __('Change branch', 'ran-booster');
		header.append(heading, changeBranchButton);
		container.appendChild(header);

		const list = document.createElement('ul');
		list.className = 'ran-booster-readiness-list';
		const appendReadinessRow = (labelText, textContent) => {
			const item = document.createElement('li');
			item.className = 'ran-booster-readiness-item is-ok';
			const strong = document.createElement('strong');
			strong.textContent = labelText;
			const span = document.createElement('span');
			span.textContent = textContent;
			item.append(strong, span);
			list.appendChild(item);
		};
		appendReadinessRow(
			__('Branch', 'ran-booster'),
			sprintf(
				/* translators: 1: branch name, 2: short commit hash. */
				__('Branch %1$s found @ %2$s.', 'ran-booster'),
				branch,
				shortCommit
			)
		);
		appendReadinessRow(
			__('Package build', 'ran-booster'),
			subdirectory
				? sprintf(
						/* translators: 1: branch package version, 2: configured subdirectory. */
						__(
							'Version %1$s found in subdirectory %2$s.',
							'ran-booster'
						),
						branchVersion,
						subdirectory
					)
				: sprintf(
						/* translators: %s: branch package version. */
						__(
							'Version %s found at repository root.',
							'ran-booster'
						),
						branchVersion
					)
		);
		container.appendChild(list);

		const versionsP = document.createElement('p');
		versionsP.className = 'ran-booster-switch-confirmation__versions';
		versionsP.textContent = versionLine;
		container.appendChild(versionsP);

		const changesDiv = document.createElement('div');
		changesDiv.className = 'ran-booster-switch-confirmation__changes';
		const changesHeading = document.createElement('h5');
		changesHeading.textContent = __('What changes', 'ran-booster');
		const changesList = document.createElement('ul');
		[
			__(
				'Installs the branch build immediately and replaces the current package files.',
				'ran-booster'
			),
			__(
				'New releases are no longer offered as updates on this site.',
				'ran-booster'
			),
		].forEach((itemText) => {
			const li = document.createElement('li');
			li.textContent = itemText;
			changesList.appendChild(li);
		});
		changesDiv.append(changesHeading, changesList);
		container.appendChild(changesDiv);

		const databaseP = document.createElement('p');
		databaseP.className = 'ran-booster-switch-confirmation__database';
		databaseP.textContent = __(
			'Installs immediately. After switching, Updates will be set to Manual. Existing repository webhook configuration is unchanged.',
			'ran-booster'
		);
		container.appendChild(databaseP);

		if (afterNote) {
			const noteP = document.createElement('p');
			noteP.className = 'ran-booster-switch-confirmation__note';
			noteP.textContent = afterNote;
			container.appendChild(noteP);
		}

		const confirmForm = document.createElement('form');
		confirmForm.action = form.getAttribute?.('action') || form.action || '';
		confirmForm.method = 'post';
		confirmForm.className = 'ran-booster-switch-confirmation__form';
		confirmForm.setAttribute('data-ran-booster-source-transition', '');
		confirmForm.setAttribute('data-ran-booster-package-mutation', '');

		const returnNonce =
			str('return_nonce') ||
			form.querySelector?.('input[name="_wpnonce"]')?.value ||
			'';
		const expectedFields = readExpectedPackageFields(form);
		const actionValue =
			form.querySelector?.('input[name="action"]')?.value ||
			'ran_booster_release_return_to_branch';
		setHiddenInputs(confirmForm, {
			action: actionValue,
			_wpnonce: returnNonce,
			...expectedFields,
			confirm_return: '1',
			confirmed_branch: branch,
			confirmed_commit: commit,
			confirmed_branch_version: branchVersion,
			confirmed_installed_version: installedVersion,
			confirmed_branch_older: isOlder ? '1' : '0',
			confirmed_return_nonce: confirmedNonce,
		});

		if (isOlder) {
			const consentLabel = document.createElement('label');
			consentLabel.className = 'ran-booster-switch-confirmation__consent';
			const consentInput = document.createElement('input');
			consentInput.type = 'checkbox';
			consentInput.name = 'confirm_older_branch';
			consentInput.value = '1';
			consentInput.required = true;
			const consentText = document.createElement('span');
			consentText.textContent = __(
				"I understand the database won't be rolled back.",
				'ran-booster'
			);
			consentLabel.append(consentInput, consentText);
			confirmForm.appendChild(consentLabel);
		}

		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-panel__footer';
		const confirmButton = document.createElement('button');
		confirmButton.type = 'submit';
		confirmButton.className = PRIMARY_BUTTON_CLASS;
		confirmButton.setAttribute(
			'data-ran-booster-return-confirm-submit',
			''
		);
		confirmButton.setAttribute(
			'data-ran-booster-busy-label',
			__('Switching…', 'ran-booster')
		);
		confirmButton.setAttribute(
			'data-ran-booster-busy-message',
			__(
				'Switching to Branch. This can take a few seconds.',
				'ran-booster'
			)
		);
		confirmButton.textContent = confirmLabel;

		const cancelButton = document.createElement('button');
		cancelButton.type = 'button';
		cancelButton.className = OUTLINE_BUTTON_CLASS;
		cancelButton.setAttribute('data-ran-booster-return-cancel', '');
		cancelButton.textContent = __('Cancel', 'ran-booster');

		footer.append(confirmButton, cancelButton);
		confirmForm.appendChild(footer);

		const busyStatus = document.createElement('span');
		busyStatus.className = 'screen-reader-text';
		busyStatus.setAttribute('role', 'status');
		busyStatus.setAttribute('aria-live', 'polite');
		busyStatus.setAttribute('data-ran-booster-submit-busy-status', '');
		confirmForm.appendChild(busyStatus);

		container.appendChild(confirmForm);
		confirmStep.replaceChildren(container);
		chooseStep.hidden = true;
		confirmStep.hidden = false;
		wireInlineReturnConfirmation(panel, confirmStep);
		heading.focus?.();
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
		hideReturnInlineError(panel);
		setReturnLookupStatus(panel, 'clear');

		const branchInput = form.querySelector?.('input[name="target_branch"]');
		const useBranchButton = panel.querySelector?.(
			'[data-ran-booster-use-branch]'
		);
		const controlsToLock = [
			branchInput,
			lookupButton,
			useBranchButton,
		].filter((control) => control && !control.disabled);
		controlsToLock.forEach((control) => {
			control.disabled = true;
		});
		form.dataset.ranBoosterReturnChecking = '1';
		lookupButton?.setAttribute?.('aria-busy', 'true');
		const originalLabel = lookupButton?.textContent || '';
		const busyLabel =
			lookupButton?.getAttribute?.('data-ran-booster-busy-label') || '';
		if (lookupButton && busyLabel) {
			lookupButton.textContent = busyLabel;
		}

		let result;
		try {
			const rawBranch =
				typeof branchInput?.value === 'string'
					? branchInput.value.trim()
					: '';
			result = await postPreflightRequest(url, {
				...readExpectedPackageFields(form),
				action:
					form.getAttribute?.(
						'data-ran-booster-return-lookup-action'
					) || 'ran_booster_branch_return_lookup',
				target_branch: rawBranch,
				_wpnonce: nonce,
			});
		} finally {
			controlsToLock.forEach((control) => {
				control.disabled = false;
			});
			delete form.dataset.ranBoosterReturnChecking;
			lookupButton?.removeAttribute?.('aria-busy');
			if (lookupButton && originalLabel) {
				lookupButton.textContent = originalLabel;
			}
		}

		const { __, sprintf } = wp.i18n;
		const fallbackMessage = __(
			'The target branch could not be checked. No package was installed and no package settings were changed.',
			'ran-booster'
		);
		const { failed, payload } = result;
		if (failed || !payload || payload.successful !== true) {
			setReturnLookupStatus(
				panel,
				'error',
				payload?.data || null,
				fallbackMessage
			);
			return true;
		}
		const data = payload.data || {};
		const resolvedBranch =
			typeof data.branch === 'string' ? data.branch.trim() : '';
		const fallbackShortCommit =
			typeof data.commit === 'string' ? data.commit.slice(0, 7) : '';
		const shortCommit =
			typeof data.short_commit === 'string' && data.short_commit
				? data.short_commit
				: fallbackShortCommit;
		if (!resolvedBranch || !shortCommit) {
			setReturnLookupStatus(panel, 'error', null, fallbackMessage);
			return true;
		}
		if (branchInput && !branchInput.value.trim()) {
			branchInput.value = resolvedBranch;
		}
		const message =
			typeof data.message === 'string' && data.message
				? data.message
				: sprintf(
						/* translators: 1: branch name, 2: short commit hash. */
						__('Branch %1$s found @ %2$s.', 'ran-booster'),
						resolvedBranch,
						shortCommit
					);
		setReturnLookupStatus(panel, 'ok', message);
		return true;
	}

	function handleReturnToBranchSubmit(event) {
		if (event.defaultPrevented) {
			return;
		}
		const form = event.target;
		if (!form?.matches?.('.ran-booster-release-return-form')) {
			return;
		}
		if (
			event.submitter?.matches?.('[data-ran-booster-return-lookup]') &&
			form.matches?.(
				'.ran-booster-release-return-form[data-ran-booster-return-preflight-url]'
			) &&
			typeof window.fetch === 'function'
		) {
			event.preventDefault();
			event.stopPropagation();
			return runReturnBranchLookup(form, event.submitter);
		}
		return runTransitionPreflightSubmit(event, {
			formSelector: '.ran-booster-release-return-form',
			preflightSelector:
				'.ran-booster-release-return-form[data-ran-booster-return-preflight-url]',
			requiresDialog: false,
			confirmedKey: 'ranBoosterReturnConfirmed',
			fallbackKey: 'ranBoosterReturnNativeFallback',
			checkingKey: 'ranBoosterReturnChecking',
			findSubmitter: (targetForm) =>
				targetForm
					.closest?.('[data-ran-booster-switch-to-branch-panel]')
					?.querySelector?.('[data-ran-booster-use-branch]') ||
				targetForm.querySelector?.('[data-ran-booster-use-branch]') ||
				document.querySelector?.(
					'[data-ran-booster-use-branch][form="' +
						targetForm.id +
						'"]'
				),
			beforePreflight: (targetForm) => {
				const panel = targetForm.closest?.(
					'[data-ran-booster-switch-to-branch-panel]'
				);
				hideReturnInlineError(panel);
			},
			buildRequest(targetForm) {
				const url =
					targetForm.getAttribute(
						'data-ran-booster-return-preflight-url'
					) || '';
				const nonce =
					targetForm.getAttribute(
						'data-ran-booster-return-preflight-nonce'
					) || '';
				if (!url || !nonce) {
					return null;
				}
				const branchInput = targetForm.querySelector(
					'input[name="target_branch"]'
				);
				return {
					url,
					fields: {
						action:
							targetForm.getAttribute(
								'data-ran-booster-return-preflight-action'
							) || 'ran_booster_branch_return_preflight',
						target_branch:
							typeof branchInput?.value === 'string'
								? branchInput.value.trim()
								: '',
						_wpnonce: nonce,
					},
				};
			},
			controlsToLock: (targetForm) => {
				const panel = targetForm.closest?.(
					'[data-ran-booster-switch-to-branch-panel]'
				);
				return [
					targetForm.querySelector?.('input[name="target_branch"]'),
					targetForm.querySelector?.(
						'[data-ran-booster-return-lookup]'
					),
					panel?.querySelector?.('[data-ran-booster-use-branch]'),
				];
			},
			onFailure(targetForm, data) {
				showReturnInlineError(
					targetForm,
					data,
					wp.i18n.__(
						'The target branch could not be checked. No package was installed and no package settings were changed.',
						'ran-booster'
					)
				);
			},
			onSuccess(targetForm, _submitter, data) {
				renderInlineReturnConfirmation(targetForm, data);
			},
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
					}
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
				wireInlineReturnConfirmation(panel, confirmStep);
			}
			const host = panel.closest?.(
				'[data-ran-booster-ui-disclosure="package-switch-to-branch"]'
			);
			if (host) {
				let wasOpen = isSwitchToBranchPanelOpen(document);
				const handleDisclosureChange = () => {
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
	}

	function registerSwitchDialogHandler() {
		if (!document || boundSwitchDocuments.has(document)) {
			return;
		}
		boundSwitchDocuments.add(document);
		document.addEventListener('submit', handleReleaseSwitchSubmit, true);
		document.addEventListener('submit', handleReturnToBranchSubmit, true);
	}

	registerSwitchDialogHandler();
	initializeReadinessSessionHold(document);
	initializeReleaseChannelSwitch(document);
	initializeSwitchToBranchPanel(document);

	const managedBrowser = document.querySelector(
		'[data-ran-booster-managed-release-browser]'
	);
	if (managedBrowser) {
		initializeManagedReleaseBrowser(managedBrowser);
		return;
	}

	initializeCreateReleaseWorkflow();
})();

function initializeCreateReleaseWorkflow() {
	const form = document.querySelector('[data-ran-booster-package-create]');
	const releaseChoice = document.querySelector(
		'[data-ran-booster-source-choice="release_asset"]'
	);
	const branchChoice = document.querySelector(
		'[data-ran-booster-source-choice="branch"]'
	);
	const setup = document.querySelector('[data-ran-booster-release-setup]');
	const localized = window.ranBoosterReleaseManagement;
	const config =
		localized ||
		(setup
			? {
					ajaxUrl: setup.dataset.ranBoosterReleaseAjaxUrl,
					adminPostUrl: setup.dataset.ranBoosterReleaseAdminPostUrl,
					type: setup.dataset.ranBoosterReleaseType,
					supportedProviders: (
						setup.dataset.ranBoosterReleaseSupportedProviders || ''
					)
						.split(',')
						.filter(Boolean),
					actions: {
						listCandidates: 'ran_booster_release_list_candidates',
						inspect: 'ran_booster_release_inspect',
						install: 'ran_booster_release_install',
					},
					nonces: {
						listCandidates:
							setup.dataset.ranBoosterReleaseCandidatesNonce,
						inspect: setup.dataset.ranBoosterReleaseInspectNonce,
						install: setup.dataset.ranBoosterReleaseInstallNonce,
					},
				}
			: null);

	if (!config || !form || !releaseChoice || !branchChoice || !setup) {
		activeCreateReleaseCleanup?.();
		activeCreateReleaseCleanup = null;
		return;
	}
	if (createReleaseForms.has(form)) {
		return;
	}
	activeCreateReleaseCleanup?.();
	activeCreateReleaseCleanup = null;
	createReleaseForms.add(form);

	const heading = setup.querySelector(
		'[data-ran-booster-release-status-heading]'
	);
	const status = setup.querySelector('[data-ran-booster-release-status]');
	const observations = setup.querySelector(
		'[data-ran-booster-release-observations]'
	);
	const message = setup.querySelector(
		'[data-ran-booster-release-status-message]'
	);
	const retry = setup.querySelector('[data-ran-booster-release-retry]');
	const install = setup.querySelector('[data-ran-booster-release-install]');
	const switchBranch = setup.querySelector(
		'[data-ran-booster-release-switch-branch]'
	);
	const details = setup.querySelector('[data-ran-booster-release-details]');
	const candidates = setup.querySelector(
		'[data-ran-booster-release-candidates]'
	);
	const candidateList = setup.querySelector(
		'[data-ran-booster-release-candidate-list]'
	);
	const choiceDescription = releaseChoice.querySelector(
		'[data-ran-booster-source-description]'
	);
	const staticDescription = choiceDescription?.textContent ?? '';
	const channelControl = setup.querySelector(
		'[data-ran-booster-release-channel-control]'
	);

	const advancedSummary = document.querySelector(
		'[data-ran-booster-advanced-source-summary]'
	);
	let requestSequence = 0;
	let selectedRelease = null;
	let releaseSelected = false;
	let discoveryTimer = null;
	const supportedProviders = new Set(
		Array.isArray(config.supportedProviders)
			? config.supportedProviders.filter(
					(provider) =>
						typeof provider === 'string' &&
						/^[a-z][a-z0-9_-]{0,31}$/.test(provider)
				)
			: []
	);
	const validFingerprint = (value) =>
		typeof value === 'string' && /^v2:[a-f0-9]{64}$/.test(value);

	const releaseChannel = () =>
		channelControl?.querySelector(
			'[data-ran-booster-release-channel]:checked'
		)?.value === 'prerelease'
			? 'prerelease'
			: 'stable';

	const includesPrereleases = () => releaseChannel() === 'prerelease';

	const selectedProvider = () =>
		form.querySelector('.ran-booster-provider-input')?.value || '';

	const providerSupported = () => supportedProviders.has(selectedProvider());

	const hasSubdirectory = () =>
		Boolean(
			form
				.querySelector('[name="ran_booster[subdirectory]"]')
				?.value?.trim()
		);

	const updateAdvancedSummary = () => {
		if (!advancedSummary) {
			return;
		}
		if (releaseSelected) {
			advancedSummary.textContent = wp.i18n.sprintf(
				/* translators: %s: selected release track. */
				wp.i18n.__('Releases · %s', 'ran-booster'),
				includesPrereleases()
					? wp.i18n.__('Preview', 'ran-booster')
					: wp.i18n.__('Stable', 'ran-booster')
			);
			return;
		}
		const branch = form.querySelector('[name="ran_booster[branch]"]');
		advancedSummary.textContent = wp.i18n.sprintf(
			/* translators: %s is the repository branch name. */
			wp.i18n.__('Branch · %s', 'ran-booster'),
			branch?.value.trim() ||
				wp.i18n.__('repository default', 'ran-booster')
		);
	};

	const setText = (element, value) => {
		if (element) {
			element.textContent = value;
		}
	};

	const setHidden = (element, hidden) => {
		if (element) {
			element.hidden = hidden;
		}
	};

	const setStatus = (title, description, options = {}) => {
		setText(heading, title);
		setText(message, description);
		status?.classList.toggle(
			'screen-reader-text',
			options.screenReaderOnly === true
		);
		setup.classList.toggle('is-checking', options.checking === true);
		setup.setAttribute(
			'aria-busy',
			options.checking === true ? 'true' : 'false'
		);
		setHidden(retry, options.retry !== true);
		setHidden(switchBranch, options.switchBranch !== true);
	};

	const setChoiceState = (state) => {
		if (['waiting', 'unsupported', 'subdirectory'].includes(state)) {
			renderListingObservations(observations);
		}
		const disabled =
			state === 'waiting' ||
			state === 'unsupported' ||
			state === 'subdirectory';
		releaseChoice.classList.remove(
			'is-checking',
			'is-available',
			'is-unavailable'
		);
		releaseChoice.classList.toggle('is-disabled', disabled);
		releaseChoice.classList.toggle('is-checking', state === 'checking');
		releaseChoice.classList.toggle(
			'ran-booster-enhanced-mutation__submitter--busy',
			state === 'checking'
		);
		releaseChoice.classList.toggle(
			'ran-booster-update-is-active',
			state === 'checking'
		);
		releaseChoice.classList.toggle('is-available', state === 'available');
		releaseChoice.classList.toggle(
			'is-unavailable',
			state === 'unavailable' ||
				state === 'unsupported' ||
				state === 'subdirectory'
		);
		releaseChoice.disabled = false;
		releaseChoice.setAttribute(
			'aria-disabled',
			disabled ? 'true' : 'false'
		);
		releaseChoice.setAttribute('title', disabled ? staticDescription : '');
		releaseChoice.setAttribute(
			'aria-label',
			disabled
				? wp.i18n.sprintf(
						/* translators: %s: release availability description. */
						wp.i18n.__('Releases unavailable: %s', 'ran-booster'),
						staticDescription
					)
				: wp.i18n.__('Releases', 'ran-booster')
		);
		releaseChoice.setAttribute(
			'aria-busy',
			state === 'checking' ? 'true' : 'false'
		);
	};

	const showIdle = () => {
		renderListingObservations(observations);
		selectedRelease = null;
		setChoiceState('available');
		setStatus(
			wp.i18n.__('Published releases', 'ran-booster'),
			includesPrereleases()
				? wp.i18n.__(
						'Select Releases to load stable and preview candidates.',
						'ran-booster'
					)
				: wp.i18n.__(
						'Select Releases to load eligible stable candidates.',
						'ran-booster'
					)
		);
		setHidden(candidates, true);
		setHidden(details, true);
		setHidden(install, true);
		if (candidateList) {
			candidateList.replaceChildren();
		}
	};

	const showWaitingForRepository = () => {
		selectedRelease = null;
		setChoiceState('waiting');
		setStatus(
			wp.i18n.__('Published releases', 'ran-booster'),
			wp.i18n.__(
				'Choose a repository above to load eligible published releases.',
				'ran-booster'
			)
		);
		setHidden(candidates, true);
		setHidden(details, true);
		setHidden(install, true);
		if (candidateList) {
			candidateList.replaceChildren();
		}
	};

	const showUnsupportedProvider = () => {
		selectedRelease = null;
		releaseSelected = false;
		setChoiceState('unsupported');
		setStatus(
			wp.i18n.__('Published releases are unavailable', 'ran-booster'),
			wp.i18n.__(
				'This Git provider does not expose the complete published-release capability. Use Branch tracking for this repository.',
				'ran-booster'
			)
		);
		setHidden(candidates, true);
		setHidden(details, true);
		setHidden(install, true);
		if (candidateList) {
			candidateList.replaceChildren();
		}
		updateAdvancedSummary();
	};

	const showSubdirectoryUnsupported = () => {
		selectedRelease = null;
		releaseSelected = false;
		setChoiceState('subdirectory');
		setStatus(
			wp.i18n.__('Published releases are unavailable', 'ran-booster'),
			wp.i18n.__(
				'Published releases require the repository root. Branch supports the configured subdirectory.',
				'ran-booster'
			)
		);
		setHidden(candidates, true);
		setHidden(details, true);
		setHidden(install, true);
		if (candidateList) {
			candidateList.replaceChildren();
		}
		updateAdvancedSummary();
	};

	const forceBranchForUnsupportedProvider = () => {
		const releaseWasSelected =
			releaseChoice.getAttribute('aria-pressed') === 'true' ||
			releaseSelected;
		showUnsupportedProvider();
		if (releaseWasSelected) {
			branchChoice.focus();
			branchChoice.click();
		}
	};

	const forceBranchForSubdirectory = () => {
		const releaseWasSelected =
			releaseChoice.getAttribute('aria-pressed') === 'true' ||
			releaseSelected;
		showSubdirectoryUnsupported();
		if (releaseWasSelected) {
			branchChoice.focus();
			branchChoice.click();
		}
	};

	const setChecking = (checking, phase = 'discover') => {
		if (checking) {
			setChoiceState('checking');
			const inspecting = phase === 'inspect';
			setStatus(
				inspecting
					? wp.i18n.__('Validating published release…', 'ran-booster')
					: wp.i18n.__('Checking published releases…', 'ran-booster'),
				inspecting
					? wp.i18n.__(
							'Booster is downloading and validating the exact release ZIP for review. It will be discarded after inspection.',
							'ran-booster'
						)
					: wp.i18n.__(
							'Booster is checking release metadata without downloading a package.',
							'ran-booster'
						),
				{ checking: true }
			);
			setHidden(install, true);
			setHidden(details, true);
		}
	};

	const repositoryData = () => {
		const data = new FormData(form);
		data.delete('ran_booster[action]');
		data.delete('_wpnonce');
		data.delete('_wp_http_referer');
		return data;
	};

	const request = async (operation, extra = {}) => {
		const data = repositoryData();
		data.append('action', config.actions[operation]);
		data.append('expected_type', config.type);
		data.append('release_channel', releaseChannel());
		data.append('_wpnonce', config.nonces[operation]);
		Object.entries(extra).forEach(([key, value]) => {
			data.append(key, String(value));
		});
		const response = await window.fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: data,
		});
		if (!response.ok) {
			throw new Error('request_failed');
		}
		return response.json();
	};

	const showUnavailable = (code, hint = null, rateLimit = null) => {
		renderListingObservations(observations);
		if (code === 'unsupported_provider') {
			forceBranchForUnsupportedProvider();
			return;
		}
		const noRelease = code === 'no_releases' || code === 'release_invalid';
		let statusHeading = wp.i18n.__(
			'Published releases could not be checked',
			'ran-booster'
		);
		let statusMessage = wp.i18n.__(
			'Repository access or the Git provider may be temporarily unavailable.',
			'ran-booster'
		);
		if (noRelease && includesPrereleases()) {
			statusHeading = wp.i18n.__(
				'No eligible stable release or pre-release found',
				'ran-booster'
			);
			statusMessage = wp.i18n.__(
				'No eligible releases were found in this search.',
				'ran-booster'
			);
		} else if (noRelease) {
			statusHeading = wp.i18n.__(
				'No eligible stable published release found',
				'ran-booster'
			);
			statusMessage = wp.i18n.__(
				'No eligible releases were found in this search.',
				'ran-booster'
			);
		} else if (rateLimit && typeof rateLimit === 'object') {
			statusMessage = rateLimitMessage(rateLimit);
		}
		selectedRelease = null;
		setChoiceState('unavailable');
		setStatus(statusHeading, statusMessage, {
			retry: !noRelease,
			switchBranch: true,
		});
		if (!noRelease) {
			appendLookupHint(message, hint);
		}
		setHidden(install, true);
		setHidden(details, true);
		setHidden(candidates, true);
	};

	const showCandidateUnavailable = (code, data = null) => {
		selectedRelease = null;
		setChoiceState('unavailable');
		let description =
			code === 'release_invalid'
				? wp.i18n.__(
						'The selected release did not pass the package checks. Earlier releases remain available.',
						'ran-booster'
					)
				: wp.i18n.__(
						'The selected release could not be checked. Earlier releases remain available.',
						'ran-booster'
					);
		if (data?.rejection_reason === 'digest_missing') {
			description = wp.i18n.__(
				'The release ZIP has no published digest.',
				'ran-booster'
			);
		}
		setStatus(
			wp.i18n.__('Published release could not be used', 'ran-booster'),
			description,
			{ retry: true }
		);
		setHidden(install, true);
		setHidden(details, true);
		setHidden(candidates, false);
	};

	const showCandidates = (data) => {
		const releases = Array.isArray(data.candidates)
			? data.candidates.slice(0, 8)
			: [];
		if (!candidateList || releases.length === 0) {
			showUnavailable('no_releases');
			return;
		}
		selectedRelease = null;
		candidateList.replaceChildren();
		const candidateInputs = [];
		const appendCandidate = (candidate, target) => {
			const label = document.createElement('label');
			label.className = 'ran-booster-release-candidate';
			const input = document.createElement('input');
			input.type = 'radio';
			input.name = 'ran_booster_release_candidate';
			input.value = String(candidate.release_id);
			candidateInputs.push(input);
			input.addEventListener('change', () => {
				requestSequence += 1;
				selectedRelease = {
					id: candidate.release_id,
					tag: candidate.tag,
					version: candidate.version,
					channel: releaseChannel(),
				};
				setHidden(details, true);
				setHidden(install, true);
				inspectRelease();
			});
			const text = document.createElement('span');
			const track = candidate.prerelease
				? wp.i18n.__('Preview', 'ran-booster')
				: wp.i18n.__('Stable', 'ran-booster');
			text.textContent = wp.i18n.sprintf(
				/* translators: 1: release version, 2: release tag, 3: release track label. */
				wp.i18n.__('%1$s (%2$s) · %3$s', 'ran-booster'),
				candidate.version,
				candidate.tag,
				track
			);
			label.append(input, text);
			target.append(label);
		};
		appendCandidate(releases[0], candidateList);
		if (releases.length > 1) {
			const earlier = releases.slice(1);
			const { host: disclosure, body } = earlierReleasesDisclosure(
				wp.i18n.sprintf(
					/* translators: %d: number of earlier releases. */
					wp.i18n._n(
						'Show %d earlier release',
						'Show %d earlier releases',
						earlier.length,
						'ran-booster'
					),
					earlier.length
				)
			);
			earlier.forEach((candidate) => appendCandidate(candidate, body));
			candidateList.append(disclosure);
			mountDisclosure(disclosure);
		}
		setChoiceState('available');
		setStatus(
			wp.i18n.__('Releases loaded', 'ran-booster'),
			wp.i18n.sprintf(
				/* translators: %d: number of eligible releases. */
				wp.i18n._n(
					'%d eligible release available. Choose one to run its pre-flight checks.',
					'%d eligible releases available. Choose one to run its pre-flight checks.',
					releases.length,
					'ran-booster'
				),
				releases.length
			),
			{ screenReaderOnly: true }
		);
		setHidden(candidates, false);
		const firstCandidate = candidateInputs[0];
		if (firstCandidate) {
			firstCandidate.checked = true;
			const event =
				typeof Event === 'function'
					? new Event('change', { bubbles: true })
					: { type: 'change' };
			firstCandidate.dispatchEvent(event);
		}
	};

	const listCandidates = async () => {
		renderListingObservations(observations);
		if (hasSubdirectory()) {
			forceBranchForSubdirectory();
			return;
		}
		if (!providerSupported()) {
			forceBranchForUnsupportedProvider();
			return;
		}
		const repository = form.querySelector(
			'[name="ran_booster[repository]"]'
		);
		if (!repository || !repository.value.trim()) {
			showWaitingForRepository();
			return;
		}
		const sequence = ++requestSequence;
		setChecking(true, 'list_candidates');
		try {
			const response = await request('listCandidates');
			if (sequence !== requestSequence) {
				return;
			}
			setChecking(false);
			if (
				response.successful &&
				response.code === 'release_candidates_available'
			) {
				showCandidates(response.data);
			} else {
				showUnavailable(
					response.code,
					response.data?.lookup_hint,
					response.data?.rate_limit
				);
			}
			if (
				(response.successful &&
					response.code === 'release_candidates_available') ||
				response.code === 'no_releases'
			) {
				renderListingObservations(observations, response.data);
			}
		} catch {
			if (sequence === requestSequence) {
				setChecking(false);
				showUnavailable('unable_to_check');
			}
		}
	};

	const showReady = (data) => {
		if (
			!selectedRelease ||
			data.release_id !== selectedRelease.id ||
			data.tag !== selectedRelease.tag ||
			releaseChannel() !== selectedRelease.channel ||
			!validFingerprint(data.fingerprint) ||
			typeof data.install_nonce !== 'string' ||
			!data.install_nonce
		) {
			showUnavailable('unable_to_check');
			return;
		}
		selectedRelease.fingerprint = data.fingerprint;
		selectedRelease.installNonce = data.install_nonce;
		setChoiceState('available');
		setStatus(
			wp.i18n.__('Published release inspected', 'ran-booster'),
			wp.i18n.__(
				'The selected release passed initial inspection. Review the pre-flight checks below before installing.',
				'ran-booster'
			),
			{ screenReaderOnly: true }
		);
		setHidden(details, false);
		setHidden(install, false);
		setText(
			setup.querySelector('[data-ran-booster-release-version]'),
			`${data.version} (${data.tag})`
		);
		setText(
			setup.querySelector('[data-ran-booster-release-package]'),
			config.type === 'plugin'
				? `${data.package_root}/${data.main_file}`
				: data.package_root
		);
	};

	const inspectRelease = async () => {
		if (!selectedRelease) {
			return;
		}
		const sequence = ++requestSequence;
		setChecking(true, 'inspect');
		setup.hidden = false;
		try {
			const response = await request('inspect', {
				release_id: selectedRelease.id,
				release_tag: selectedRelease.tag,
			});
			if (sequence !== requestSequence) {
				return;
			}
			setChecking(false);
			if (response.successful && response.code === 'release_ready') {
				showReady(response.data);
			} else {
				showCandidateUnavailable(response.code, response.data);
			}
		} catch {
			if (sequence === requestSequence) {
				setChecking(false);
				showCandidateUnavailable('unable_to_check');
			}
		}
	};

	const chooseRelease = () => {
		if (releaseChoice.getAttribute('aria-disabled') === 'true') {
			return;
		}
		releaseSelected = true;
		updateAdvancedSummary();
		listCandidates();
	};

	const chooseBranch = () => {
		renderListingObservations(observations);
		releaseSelected = false;
		requestSequence += 1;
		selectedRelease = null;
		updateAdvancedSummary();
	};

	const installRelease = (event) => {
		event.preventDefault();
		if (
			!selectedRelease ||
			!validFingerprint(selectedRelease.fingerprint)
		) {
			showUnavailable('unable_to_check');
			return;
		}
		const values = {
			release_id: selectedRelease.id,
			release_tag: selectedRelease.tag,
			release_fingerprint: selectedRelease.fingerprint,
			ran_booster_release_install_nonce: selectedRelease.installNonce,
			release_channel: selectedRelease.channel,
		};
		for (const [name, value] of Object.entries(values)) {
			const field = form.elements.namedItem(name);
			if (!field) {
				continue;
			}
			if (field.type === 'checkbox') {
				field.checked = String(value) === 'prerelease';
			} else {
				field.value = String(value);
			}
		}
		const branchAction = form.elements.namedItem('ran_booster[action]');
		const branchActionWasDisabled = branchAction?.disabled === true;
		const createPostUrl = form.getAttribute('hx-post');
		const ownerDocument =
			form.ownerDocument ||
			(typeof document !== 'undefined' ? document : null);
		let restored = false;
		const restoreForm = () => {
			if (restored) {
				return;
			}
			restored = true;
			if (createPostUrl === null) {
				form.removeAttribute('hx-post');
			} else {
				form.setAttribute('hx-post', createPostUrl);
			}
			if (branchAction && 'disabled' in branchAction) {
				branchAction.disabled = branchActionWasDisabled;
			}
			form.removeEventListener('htmx:afterRequest', restoreForm);
			form.removeEventListener('htmx:sendAbort', restoreForm);
			form.removeEventListener('htmx:beforeRequest', restoreOnCancel);
			if (typeof ownerDocument?.removeEventListener === 'function') {
				ownerDocument.removeEventListener(
					'htmx:beforeRequest',
					restoreOnCancel
				);
			}
		};
		function restoreOnCancel(requestEvent) {
			const target = requestEvent.detail?.elt || requestEvent.target;
			if (target === form && requestEvent.defaultPrevented) {
				restoreForm();
			}
		}
		if (branchAction && 'disabled' in branchAction) {
			branchAction.disabled = true;
		}
		form.setAttribute('hx-post', config.adminPostUrl);
		form.addEventListener('htmx:afterRequest', restoreForm);
		form.addEventListener('htmx:sendAbort', restoreForm);
		form.addEventListener('htmx:beforeRequest', restoreOnCancel);
		if (typeof ownerDocument?.addEventListener === 'function') {
			ownerDocument.addEventListener(
				'htmx:beforeRequest',
				restoreOnCancel
			);
		}
		try {
			form.requestSubmit(install);
		} catch (error) {
			restoreForm();
			throw error;
		}
	};

	const scheduleDiscovery = () => {
		renderListingObservations(observations);
		requestSequence += 1;
		selectedRelease = null;
		updateAdvancedSummary();
		setHidden(install, true);
		setHidden(details, true);
		if (discoveryTimer) {
			window.clearTimeout(discoveryTimer);
		}
		if (hasSubdirectory()) {
			forceBranchForSubdirectory();
			return;
		}
		if (!providerSupported()) {
			forceBranchForUnsupportedProvider();
			return;
		}
		const repository = form.querySelector(
			'[name="ran_booster[repository]"]'
		);
		if (!repository || !repository.value.trim()) {
			showWaitingForRepository();
			return;
		}
		setHidden(candidates, true);
		if (!releaseSelected) {
			showIdle();
			return;
		}
		setChecking(true, 'list_candidates');
		discoveryTimer = window.setTimeout(listCandidates, 100);
	};

	form.addEventListener('ran-booster:package-source-changed', (event) => {
		if (event.detail?.source === 'release_asset') {
			chooseRelease();
		} else if (event.detail?.source === 'branch') {
			chooseBranch();
		}
	});
	switchBranch?.addEventListener('click', () => {
		branchChoice.focus();
		branchChoice.click();
	});
	retry?.addEventListener('click', listCandidates);
	install?.addEventListener('click', installRelease);
	channelControl?.addEventListener('change', scheduleDiscovery);
	const lifecycle =
		typeof window.AbortController === 'function'
			? new window.AbortController()
			: null;
	const cleanupCreateWorkflow = () => {
		requestSequence += 1;
		if (discoveryTimer) {
			window.clearTimeout(discoveryTimer);
			discoveryTimer = null;
		}
		if (lifecycle) {
			lifecycle.abort();
		} else {
			document.removeEventListener(
				'ran-booster:repository-context-changed',
				handleRepositoryContextChanged
			);
		}
		if (activeCreateReleaseCleanup === cleanupCreateWorkflow) {
			activeCreateReleaseCleanup = null;
		}
	};
	function handleRepositoryContextChanged() {
		if (form.isConnected === false) {
			cleanupCreateWorkflow();
			return;
		}
		scheduleDiscovery();
	}
	activeCreateReleaseCleanup = cleanupCreateWorkflow;
	document.addEventListener(
		'ran-booster:repository-context-changed',
		handleRepositoryContextChanged,
		lifecycle ? { signal: lifecycle.signal } : undefined
	);
	const repositoryContextChanged = (event) => {
		if (
			event.target?.matches(
				'.ran-booster-provider-input, .ran-booster-credential-input, .ran-booster-repository-input, .ran-booster-branch-input, [name="ran_booster[subdirectory]"]'
			)
		) {
			scheduleDiscovery();
		}
	};
	form.addEventListener('input', repositoryContextChanged);
	form.addEventListener('change', repositoryContextChanged);

	scheduleDiscovery();
	updateAdvancedSummary();
}
