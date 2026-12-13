/**
 * Release management client for managed release browsing, source switching,
 * direct branch-switch preflight, and prospective create/connect release installs.
 * Binds `submit`, HTMX, `pageshow`, and `ran-booster:*` lifecycle events on Core package forms.
 */
const managedReleaseBrowsers = new WeakSet();
const createReleaseForms = new WeakSet();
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

const switchToReleasesLockReason = () => {
	const translate =
		(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
	return translate(
		'Close Switch to releases to use this action.',
		'ran-booster'
	);
};

/**
 * Closed operator-facing copy for Core-projected ProviderFailure request reasons.
 *
 * @param {unknown} reason Closed ProviderFailure reason identifier.
 * @return {string} Localized operator sentence, or empty string when unrecognized.
 */
const providerFailureMessage = (reason) => {
	if (typeof reason !== 'string' || !reason) {
		return '';
	}
	const __ = (typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
	switch (reason) {
		case 'credential_missing':
			return __(
				'No credential is saved for this request.',
				'ran-booster'
			);
		case 'credential_store_unavailable':
			return __(
				'Booster could not read the saved credential.',
				'ran-booster'
			);
		case 'credential_format_invalid':
			return __(
				'The saved credential is not in a format the provider accepts.',
				'ran-booster'
			);
		case 'credential_rejected':
			return __(
				'The Git provider rejected the credential.',
				'ran-booster'
			);
		case 'credential_expired':
			return __('The credential has expired.', 'ran-booster');
		case 'permission_denied':
			return __(
				'The credential lacks permission for this request.',
				'ran-booster'
			);
		case 'rate_limited':
			return __(
				'The Git provider rate limit has been reached.',
				'ran-booster'
			);
		case 'rate_limited_secondary':
			return __(
				'The Git provider is throttling requests.',
				'ran-booster'
			);
		case 'repository_not_found_or_no_access':
			return __(
				'The repository was not found, or the credential cannot access it.',
				'ran-booster'
			);
		case 'repository_not_found':
			return __('The repository does not exist.', 'ran-booster');
		case 'ref_not_found':
			return __(
				'The requested revision is not available.',
				'ran-booster'
			);
		case 'owner_not_found':
			return __(
				'The repository owner could not be found.',
				'ran-booster'
			);
		case 'repository_identity_changed':
			return __(
				'The repository changed identity. Review the package source.',
				'ran-booster'
			);
		case 'repository_no_default_branch':
			return __('The repository has no default branch.', 'ran-booster');
		case 'http_timeout':
			return __(
				'The Git provider took too long to respond.',
				'ran-booster'
			);
		case 'dns_failed':
			return __(
				'This site could not look up the Git provider host.',
				'ran-booster'
			);
		case 'tls_failed':
			return __(
				'This site could not make a secure connection to the Git provider.',
				'ran-booster'
			);
		case 'blocked_by_site':
			return __(
				'This site blocks outbound requests to the Git provider.',
				'ran-booster'
			);
		case 'redirect_blocked':
			return __(
				'The Git provider redirected the request somewhere that is not allowed.',
				'ran-booster'
			);
		case 'transport_other':
			return __('The Git provider could not be reached.', 'ran-booster');
		case 'http_4xx_other':
			return __('The Git provider refused the request.', 'ran-booster');
		case 'http_5xx':
			return __('The Git provider reported an error.', 'ran-booster');
		case 'response_invalid':
			return __(
				'The Git provider returned an invalid response.',
				'ran-booster'
			);
		case 'response_too_large':
			return __(
				'The Git provider returned too much data.',
				'ran-booster'
			);
		case 'site_filesystem_unsupported':
			return __(
				'This site’s filesystem method does not support the operation.',
				'ran-booster'
			);
		case 'site_zip_unavailable':
			return __('This server cannot read ZIP packages.', 'ran-booster');
		case 'operation_superseded':
			return __('A newer operation replaced this one.', 'ran-booster');
		default:
			return '';
	}
};

/**
 * Closed operator-facing copy for managed release inspection rejections.
 *
 * @param {unknown} reason       Closed rejection_reason identifier.
 * @param {unknown} responseCode Response code for identity-mismatch parity.
 * @return {string} Localized rejection sentence, or empty string when unrecognized.
 */
const managedInspectionRejectionMessage = (reason, responseCode = '') => {
	const __ = (typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
	if (
		reason === 'repository_identity_changed' ||
		responseCode === 'provider_repository_changed'
	) {
		return __(
			'The live repository no longer matches the saved repository identity. No files were changed.',
			'ran-booster'
		);
	}
	switch (reason) {
		case 'digest_missing':
			return __(
				'The release ZIP has no published digest. Republish the release ZIP so its digest is available, then check again.',
				'ran-booster'
			);
		case 'download_digest_mismatch':
			return __(
				'The downloaded ZIP does not match the published digest. Verify or re-upload the release ZIP, then check again.',
				'ran-booster'
			);
		case 'package_asset_missing':
			return __(
				'This release has no qualifying ZIP. Attach one qualifying package ZIP to the release, then check again.',
				'ran-booster'
			);
		case 'package_asset_ambiguous':
			return __(
				'This release has multiple qualifying ZIP assets. Remove extra ZIP assets so only one qualifying package ZIP remains, then check again.',
				'ran-booster'
			);
		case 'package_type_mismatch':
			return __(
				'The release ZIP holds the other package type: a theme instead of a plugin, or a plugin instead of a theme. Upload a matching plugin or theme ZIP, then check again.',
				'ran-booster'
			);
		case 'package_header_missing':
			return __(
				'The published package is missing a required WordPress plugin or theme header. Add the required header fields (such as Plugin Name or Theme Name and Version) to the main plugin file or theme style.css, republish the ZIP, then check again.',
				'ran-booster'
			);
		case 'package_header_invalid':
			return __(
				'The published package has an invalid WordPress plugin or theme header. Fix malformed header values (such as Version, Template, or compatibility fields) in the main plugin file or theme style.css, republish the ZIP, then check again.',
				'ran-booster'
			);
		case 'package_header_ambiguous':
			return __(
				'The published ZIP contains multiple or duplicate WordPress package headers. Keep only one plugin or theme header file with no duplicate header declarations, republish the ZIP, then check again.',
				'ran-booster'
			);
		case 'release_version_mismatch':
			return __(
				'The release ZIP version does not match the release tag. Align the packaged Version header with the release tag, republish the ZIP, then check again.',
				'ran-booster'
			);
		case 'release_version_invalid':
			return __(
				'The published release tag does not contain a valid package version. Publish the release using a valid version tag, then check again.',
				'ran-booster'
			);
		case 'package_update_uri_missing':
			return __(
				'The published ZIP is missing the required Update URI header. Add the repository’s Update URI header to the main plugin file or theme style.css, republish the ZIP, then check again.',
				'ran-booster'
			);
		case 'package_update_uri_invalid':
			return __(
				'The published ZIP’s Update URI does not match its configured repository. Update the Update URI header to match this repository, republish the ZIP, then check again.',
				'ran-booster'
			);
		case 'package_compatibility_invalid':
			return __(
				'The published release is not compatible with this WordPress site. Adjust the package’s Requires at least or Requires PHP headers, or upgrade this site before checking again.',
				'ran-booster'
			);
		case 'archive_php_requirement_incompatible':
			return __(
				'The published release requires a different PHP version than this site runs. Update the package’s Requires PHP header or upgrade PHP on this site, then check again.',
				'ran-booster'
			);
		case 'archive_wordpress_requirement_incompatible':
			return __(
				'The published release requires a different WordPress version than this site runs. Update the package’s Requires at least header or upgrade WordPress on this site, then check again.',
				'ran-booster'
			);
		case 'package_archive_unreadable':
			return __(
				'The published release archive could not be inspected. Rebuild and re-upload a valid, readable ZIP asset, then check again.',
				'ran-booster'
			);
		case 'package_archive_size_invalid':
			return __(
				'The downloaded release ZIP size does not match the size reported by the release. Verify the published release asset is intact or re-upload the ZIP if truncated or corrupted, then check again.',
				'ran-booster'
			);
		case 'package_archive_too_large':
			return __(
				'The published ZIP exceeds the maximum allowed size. Remove unnecessary files to shrink the ZIP and re-upload it, then check again.',
				'ran-booster'
			);
		case 'package_archive_path_unsafe':
			return __(
				'The published ZIP contains an unsafe file path. Remove symlinks, absolute paths, or parent-directory segments from the ZIP, re-upload it, then check again.',
				'ran-booster'
			);
		case 'package_archive_path_duplicate':
			return __(
				'The published ZIP contains duplicate file paths. Remove colliding or case-duplicate entries from the ZIP, re-upload it, then check again.',
				'ran-booster'
			);
		case 'package_archive_root_invalid':
			return __(
				'The published ZIP does not have a single top-level package folder. Package all files inside one matching top-level directory, re-upload the ZIP, then check again.',
				'ran-booster'
			);
		case 'package_archive_entry_limit':
			return __(
				'The published ZIP exceeds the maximum allowed number of files. Reduce the file count in the ZIP (for example by excluding development or build files), re-upload it, then check again.',
				'ran-booster'
			);
		default:
			return '';
	}
};

const syncPreviewToggleBadge = (input, checked, saving = false) => {
	const badge = input
		?.closest?.('.ran-booster-settings__switch-row')
		?.querySelector?.('[data-ran-booster-toggle-status]');
	if (!badge) {
		return;
	}
	const __ = (typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
	let label = __('Off', 'ran-booster');
	let intent = 'none';
	if (saving) {
		label = __('Saving…', 'ran-booster');
		intent = 'informational';
	} else if (checked) {
		label = __('On', 'ran-booster');
		intent = 'stable';
	}
	if (
		typeof window !== 'undefined' &&
		typeof window.ranBoosterBadge?.update === 'function'
	) {
		window.ranBoosterBadge.update(badge, label, intent);
		return;
	}
	badge.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
	badge.setAttribute?.('data-ran-booster-badge-intent', intent);
	if (badge.textContent !== label) {
		badge.textContent = label;
	}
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

// Dialog footers read [Cancel] [Action]; Cancel is the neutral outline Button.
const DIALOG_CANCEL_BUTTON_CLASS =
	'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline';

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

// Append a server-generated same-origin http(s) Credentials link using safe DOM APIs.
const appendCredentialLink = (target, credentialLink) => {
	const rawUrl =
		typeof credentialLink?.url === 'string'
			? credentialLink.url.trim()
			: '';
	const label =
		typeof credentialLink?.label === 'string'
			? credentialLink.label.trim()
			: '';
	if (!target || !rawUrl || !label) {
		return;
	}
	try {
		const parsed = new URL(rawUrl, window.location.href);
		if (
			(parsed.protocol !== 'http:' && parsed.protocol !== 'https:') ||
			parsed.origin !== window.location.origin
		) {
			return;
		}
		const link = document.createElement('a');
		link.href = parsed.href;
		link.setAttribute?.('href', parsed.href);
		link.textContent = label;
		target.appendChild(document.createTextNode(' '));
		target.appendChild(link);
	} catch {
		// An unusable link leaves the error message plain text.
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
	const hasValidChosenFields = (
		fields,
		candidate,
		version,
		installedVersion
	) =>
		Boolean(
			fields?._wpnonce &&
			fields.release_id === candidate.release_id &&
			fields.release_tag === candidate.tag &&
			fields.release_version === version &&
			fields.artifact_identity &&
			fields.artifact_sha256 &&
			fields.installed_version === installedVersion
		);
	const resolveNativeUpdateUrl = (responseData) => {
		const footerLink =
			managedBrowser
				.closest?.('#ran-booster-advanced-source-settings')
				?.querySelector?.(
					'[data-ran-booster-managed-release-native-update]'
				) ||
			document.querySelector?.(
				'[data-ran-booster-managed-release-native-update]'
			) ||
			null;
		const footerHref =
			footerLink &&
			!footerLink.disabled &&
			footerLink.getAttribute?.('aria-disabled') !== 'true'
				? footerLink.getAttribute?.('href') || ''
				: '';
		const rawUrl = responseData?.native_update_url || footerHref;
		if (!rawUrl) {
			return '';
		}
		try {
			const parsed = new URL(rawUrl, window.location.href);
			return parsed.origin === window.location.origin ? parsed.href : '';
		} catch {
			return '';
		}
	};
	const showChosen = (
		fields,
		relationship,
		version,
		body,
		footer,
		labelOverride = ''
	) => {
		const form = document.createElement('form');
		form.className = 'ran-booster-switch-confirmation__form';
		form.id = 'ran-booster-managed-release-form-' + ++managedReleaseFormId;
		form.method = 'post';
		form.action = managedBrowser.dataset.ranBoosterManagedReleasePostUrl;
		form.setAttribute('data-ran-booster-submit-busy', '');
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
		button.setAttribute(
			'data-ran-booster-busy-label',
			__('Installing…', 'ran-booster')
		);
		button.setAttribute(
			'data-ran-booster-busy-message',
			__(
				'Installing the selected release. This can take a few seconds.',
				'ran-booster'
			)
		);
		const busyStatus = document.createElement('span');
		busyStatus.className = 'screen-reader-text';
		busyStatus.setAttribute('role', 'status');
		busyStatus.setAttribute('aria-live', 'polite');
		busyStatus.setAttribute('data-ran-booster-submit-busy-status', '');
		form.append(busyStatus);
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
		if (labelOverride) {
			button.textContent = labelOverride;
		} else if (relationship === 'same') {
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
		cancel.className = DIALOG_CANCEL_BUTTON_CLASS;
		cancel.textContent = __('Cancel', 'ran-booster');
		footer.append(cancel);
		chosenHost.append(body, footer);
		const canClose = () =>
			Array.from(body.children || []).every(
				(node) =>
					node.tagName?.toLowerCase?.() !== 'form' ||
					node.getAttribute?.('aria-busy') !== 'true'
			);
		const handle = window.ranBoosterOpenDialog?.(review, body, {
			/* translators: %s: selected release version. */
			title: sprintf(__('Review %s', 'ran-booster'), candidate.version),
			size: 'medium',
			footer,
			canClose,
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
			if (!canClose()) {
				return;
			}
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
				const rejection = managedInspectionRejectionMessage(
					reason,
					response.code
				);
				if (rejection) {
					outcome.textContent = rejection;
					return;
				}
				const providerFailureText =
					response.code === 'unable_to_check'
						? providerFailureMessage(
								response.data?.provider_failure
							)
						: '';
				if (providerFailureText) {
					outcome.textContent = providerFailureText;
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
								'Older releases need Updates set to Manual.',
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
				hasValidChosenFields(
					fields,
					candidate,
					version,
					response.data.installed_version
				)
			) {
				handle.setTitle(
					showChosen(fields, relationship, version, body, footer)
				);
			} else {
				const refusal = response.data.chosen_refusal || '';
				const screenUrl =
					managedBrowser.dataset.ranBoosterManagedReleaseWordpressUrl;
				const appendScreenLink = () => {
					if (!screenUrl) {
						return;
					}
					const link = document.createElement('a');
					link.href = screenUrl;
					link.textContent =
						managedBrowser.dataset.ranBoosterManagedReleaseType ===
						'theme'
							? __('Open WordPress Themes', 'ran-booster')
							: __('Open WordPress Plugins', 'ran-booster');
					body.append(link);
				};
				if (refusal === 'native_offer') {
					const nativeUrl = resolveNativeUpdateUrl(response.data);
					if (nativeUrl) {
						const updateLabel = sprintf(
							/* translators: %s: release version. */
							__('Update to %s', 'ran-booster'),
							version
						);
						const updateLink = document.createElement('a');
						updateLink.className = (
							review.className ||
							'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline'
						).replace(
							/\bran-wp-ui-reset-button\b/,
							'ran-wp-ui-reset-a'
						);
						updateLink.classList?.remove?.('is-outline');
						updateLink.classList?.add?.('is-solid');
						updateLink.href = nativeUrl;
						updateLink.setAttribute('href', nativeUrl);
						updateLink.setAttribute(
							'data-ran-booster-review-native-update',
							''
						);
						updateLink.textContent = updateLabel;
						footer.append(updateLink);
					} else {
						appendScreenLink();
					}
				} else if (refusal === 'manual_required') {
					const reason = document.createElement('p');
					if (relationship === 'older') {
						reason.textContent = __(
							'Older releases need Updates set to Manual.',
							'ran-booster'
						);
						body.append(reason);
					} else {
						const trackForm =
							host?.querySelector?.(
								'form.ran-booster-release-channel-form'
							) ||
							document.querySelector?.(
								'form.ran-booster-release-channel-form'
							);
						const policy =
							response.data.deployment_policy ||
							trackForm?.dataset
								?.ranBoosterReleaseChannelPolicy ||
							'';
						reason.textContent =
							policy === 'automatic'
								? __(
										"This release passed inspection. Choosing a release needs Updates set to Manual, so WordPress doesn't replace it with the newest release.",
										'ran-booster'
									)
								: __(
										'This release passed inspection. Choosing a release needs Updates set to Manual.',
										'ran-booster'
									);
						body.append(reason);
						const manualFields = response.data.manual_install;
						if (
							manualFields?.switch_to_manual === '1' &&
							hasValidChosenFields(
								manualFields,
								candidate,
								version,
								response.data.installed_version
							)
						) {
							const manualLabel =
								relationship === 'same'
									? sprintf(
											/* translators: %s: selected release version. */
											__(
												'Set to Manual and reinstall %s',
												'ran-booster'
											),
											version
										)
									: sprintf(
											/* translators: %s: selected release version. */
											__(
												'Set to Manual and install %s',
												'ran-booster'
											),
											version
										);
							showChosen(
								manualFields,
								relationship,
								version,
								body,
								footer,
								manualLabel
							);
						}
					}
				} else {
					const refusalMessages = {
						forced_off: __(
							"Updates are turned off by this site's configuration.",
							'ran-booster'
						),
						blocked: __(
							'Resolve the repository notice above before reviewing a release.',
							'ran-booster'
						),
						ineligible: __(
							'The installed plugin or theme identity is not eligible for published release tracking.',
							'ran-booster'
						),
						source_changed: __(
							'Package settings changed after this browser page was opened. Refresh the page, review the current settings, then try again.',
							'ran-booster'
						),
						self_target: __(
							'Booster itself cannot be installed from this picker. Use WordPress Updates instead.',
							'ran-booster'
						),
					};
					const reason = document.createElement('p');
					if (Object.hasOwn(refusalMessages, refusal)) {
						reason.textContent = refusalMessages[refusal];
						body.append(reason);
						if (refusal === 'self_target') {
							appendScreenLink();
						}
					} else {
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
						if (relationship === 'newer') {
							appendScreenLink();
						}
					}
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
					const providerFailureText = providerFailureMessage(
						response.data?.provider_failure
					);
					failureMessage =
						lookupHint ||
						response.data?.rejection_reason === 'rate_limited'
							? rateLimitMessage(response.data?.rate_limit)
							: providerFailureText ||
								wp.i18n.__(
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
			const isComparableRelationship = (relationship) =>
				relationship === 'older' || canInspect(relationship);
			const preferredCandidate = branch
				? releases.find(
						(candidate) => candidate.latest_eligible === true
					) || releases[0]
				: inspectable[0] || releases[0];
			let latestStableCandidate = null;
			let latestPrereleaseCandidate = null;
			if (branch) {
				if (preferredCandidate?.latest_eligible === true) {
					if (preferredCandidate.prerelease) {
						latestPrereleaseCandidate = preferredCandidate;
					} else {
						latestStableCandidate = preferredCandidate;
					}
				}
			} else {
				latestStableCandidate =
					releases.find(
						(candidate) =>
							!candidate.prerelease &&
							isComparableRelationship(
								candidate.version_relationship
							)
					) || null;
				if (
					preferredCandidate?.prerelease &&
					isComparableRelationship(
						preferredCandidate.version_relationship
					)
				) {
					latestPrereleaseCandidate = preferredCandidate;
				}
			}
			const installedCandidate = releases.find(
				(candidate) => candidate.version_relationship === 'same'
			);
			const installedInspectable = inspectable.find(
				(candidate) => candidate.version_relationship === 'same'
			);
			const preselected =
				installedInspectable || newerCandidate || inspectable[0];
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
					const comparable = isComparableRelationship(relationship);
					let choiceName = '';
					if (comparable && candidate === latestStableCandidate) {
						choiceName = __('Latest stable', 'ran-booster');
					} else if (
						comparable &&
						candidate === latestPrereleaseCandidate
					) {
						choiceName = __('Latest pre-release', 'ran-booster');
					} else if (candidate.prerelease) {
						choiceName = __('Pre-release', 'ran-booster');
					}
					let marker;
					if (relationship === 'older') {
						marker = __('Older than installed', 'ran-booster');
					} else if (relationship === 'same') {
						marker = __('Installed', 'ran-booster');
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
					description.textContent = [version, tag, choiceName, marker]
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
			// Explain older releases blocked by Updates policy once: in the earlier list when one is there, else under
			// the shown release. A switch from Branch may land on an older release, so its browser never explains this.
			const hasOlder = (rows) =>
				rows.some(
					(candidate) => candidate.version_relationship === 'older'
				);
			let olderNote = null;
			if (!branch && !canInspect('older') && hasOlder(releases)) {
				olderNote = document.createElement('p');
				olderNote.textContent = wp.i18n.__(
					'Older releases need Updates set to Manual.',
					'ran-booster'
				);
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
				const policy =
					trackForm?.dataset?.ranBoosterReleaseChannelPolicy || '';
				const isDisabledPolicy = policy === 'disabled';
				const isManualPolicy = policy === 'manual';
				const canGoBack = (relationship) =>
					!isDisabledPolicy &&
					(relationship === 'same' || relationship === 'older');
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
						if (isManualPolicy && goBackVersion) {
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
			activeCreateReleaseCleanup?.();
			activeCreateReleaseCleanup = null;
			return;
		}
		if (event.detail?.target?.id === 'wpbody-content') {
			initializeCreateReleaseWorkflow();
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
		if (
			record?.xhr !== xhr ||
			event.defaultPrevented ||
			xhr.status < 200 ||
			xhr.status >= 300
		) {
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
			activeCreateReleaseCleanup?.();
			activeCreateReleaseCleanup = null;
			return;
		}
		initializeCreateReleaseWorkflow();
	});
	document.addEventListener(
		'htmx:afterSwap',
		initializeManagedReleaseBrowserAfterSwap
	);

	const boundSwitchDocuments = new WeakSet();

	const OUTLINE_BUTTON_CLASS =
		'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline';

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
		appendCredentialLink(target, data?.credential_link);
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
		appendPreflightErrorContent(paragraph, data, fallback);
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

	const PRIMARY_BUTTON_CLASS =
		'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid';

	const READINESS_STATE_ICONS = {
		'is-ok': {
			modifier: 'is-success',
			paths: [
				[
					'M12 19.25C16.0041 19.25 19.25 16.0041 19.25 12C19.25 7.99594 16.0041 4.75 12 4.75C7.99594 4.75 4.75 7.99594 4.75 12C4.75 16.0041 7.99594 19.25 12 19.25Z',
					true,
				],
				['M9 12L11 14L15 10', false],
			],
		},
		'is-warning': {
			modifier: 'is-warning',
			paths: [
				[
					'M12 8L12 13M12 14.5L12 16M4.75 12C4.75 7.99593 7.99594 4.75 12 4.75C16.0041 4.75 19.25 7.99594 19.25 12C19.25 16.0041 16.0041 19.25 12 19.25C7.99594 19.25 4.75 16.0041 4.75 12Z',
					true,
				],
			],
		},
		'is-error': {
			modifier: 'is-error',
			paths: [
				[
					'M12 9L12 14M12 15.5V17M11.1284 5.04947L3.83827 18.0097C3.46331 18.6763 3.94502 19.5 4.70985 19.5H19.2902C20.055 19.5 20.5367 18.6763 20.1617 18.0097L12.8716 5.04947C12.4893 4.36982 11.5107 4.36982 11.1284 5.04947Z',
					false,
				],
			],
		},
		'is-pending': {
			modifier: 'is-not-checked',
			paths: [
				[
					'M10.49 4.91A7.25 7.25 0 0 1 13.51 4.91M15.95 5.92A7.25 7.25 0 0 1 18.08 8.05M19.09 10.49A7.25 7.25 0 0 1 19.09 13.51M18.08 15.95A7.25 7.25 0 0 1 15.95 18.08M13.51 19.09A7.25 7.25 0 0 1 10.49 19.09M8.05 18.08A7.25 7.25 0 0 1 5.92 15.95M4.91 13.51A7.25 7.25 0 0 1 4.91 10.49M5.92 8.05A7.25 7.25 0 0 1 8.05 5.92',
					false,
				],
			],
		},
		'is-neutral': {
			modifier: 'is-not-applicable',
			paths: [
				[
					'M12 19.25C16.0041 19.25 19.25 16.0041 19.25 12C19.25 7.99594 16.0041 4.75 12 4.75C7.99594 4.75 4.75 7.99594 4.75 12C4.75 16.0041 7.99594 19.25 12 19.25Z',
					true,
				],
				['M8.5 12H15.5', false],
			],
		},
	};

	function createReadinessStateIcon(state) {
		const spec = READINESS_STATE_ICONS[state];
		if (!spec || typeof document.createElementNS !== 'function') {
			return null;
		}
		const ns = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('class', `ran-booster-status-icon ${spec.modifier}`);
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('width', '20');
		svg.setAttribute('height', '20');
		svg.setAttribute('fill', 'none');
		svg.setAttribute('stroke', 'currentColor');
		svg.setAttribute('stroke-width', '1.5');
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('focusable', 'false');
		spec.paths.forEach(([d, round]) => {
			const path = document.createElementNS(ns, 'path');
			path.setAttribute('d', d);
			if (round) {
				path.setAttribute('stroke-linejoin', 'round');
			}
			svg.appendChild(path);
		});
		return svg;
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

	function relationshipValue(relationship, same, older, fallback) {
		if (relationship === 'same') {
			return same;
		}
		return relationship === 'older' ? older : fallback;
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

	// The sentence a same or older target adds to the switch notice; a newer
	// target (and a same-version branch switch) adds none.
	function switchRelationshipNote(relationship, branch) {
		const { __ } = wp.i18n;
		if (relationship === 'same') {
			return branch
				? ''
				: __(
						'Same version: this replaces the installed files with the release.',
						'ran-booster'
					);
		}
		if (relationship === 'older') {
			return branch
				? __(
						"This branch version is older than what's installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.",
						'ran-booster'
					)
				: __(
						"This release is older than what's installed. Switching replaces the code but cannot roll back database changes. Have a recent database backup ready.",
						'ran-booster'
					);
		}
		return '';
	}

	function createSwitchNotice(parts, lead = '', intent = 'warning') {
		const text = parts.filter(Boolean).join(' ');
		if (!text && !lead) {
			return null;
		}
		const safeIntent = intent === 'info' ? 'info' : 'warning';
		let host;
		let content;
		if (typeof window.ranBoosterNotice?.create === 'function') {
			const created = window.ranBoosterNotice.create(safeIntent, {
				className: 'ran-booster-switch-confirmation__note',
			});
			host = created.host;
			content = created.content;
		} else {
			host = document.createElement('div');
			host.className = 'ran-booster-switch-confirmation__note';
			content = host;
		}
		host.setAttribute('data-ran-booster-switch-notice', '');
		const paragraph = document.createElement('p');
		if (lead) {
			const strong = document.createElement('strong');
			strong.textContent = lead;
			paragraph.append(strong, document.createTextNode(' '));
		}
		paragraph.append(document.createTextNode(text));
		content.appendChild(paragraph);
		return host;
	}

	// Every switch button stays disabled until its own consent box is checked.
	// A downgrade names the signed older-consent field the server enforces.
	function createSwitchConsent(older, button, branch = false) {
		const { __ } = wp.i18n;
		const label = document.createElement('label');
		label.className = 'ran-booster-switch-confirmation__consent';
		const checkbox = document.createElement('input');
		checkbox.type = 'checkbox';
		checkbox.setAttribute('data-ran-booster-switch-consent', '');
		const text = document.createElement('span');
		if (older) {
			text.textContent = branch
				? __(
						"I understand this will immediately replace the installed files with older branch code, Updates will be set to Manual, and the database won't be rolled back.",
						'ran-booster'
					)
				: __(
						"I understand this will immediately replace the installed files with the older release, Updates will be set to Manual, and the database won't be rolled back.",
						'ran-booster'
					);
		} else {
			text.textContent = branch
				? __(
						'I understand this will immediately replace the installed files with incoming branch code. Updates will be set to Manual.',
						'ran-booster'
					)
				: __(
						'I understand this will immediately replace the installed files with the release build. Updates will be set to Manual.',
						'ran-booster'
					);
		}
		label.append(checkbox, text);
		gateSwitchConsent(checkbox, button);
		return { label, checkbox };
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

	function createSwitchButton(className, attr, text) {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = className;
		button.setAttribute(attr, '');
		button.textContent = text;
		return button;
	}

	function createSwitchChanges(lines) {
		const { __ } = wp.i18n;
		const box = document.createElement('div');
		box.className = 'ran-booster-switch-confirmation__changes';
		const heading = document.createElement('h5');
		heading.textContent = __('What changes', 'ran-booster');
		const list = document.createElement('ul');
		lines.forEach((line) => {
			const item = document.createElement('li');
			item.textContent = line;
			list.appendChild(item);
		});
		box.append(heading, list);
		return box;
	}

	function createSwitchSummary(versionText, changeLines) {
		const summary = document.createElement('div');
		summary.className = 'ran-booster-switch-confirmation__summary';
		const overview = document.createElement('div');
		overview.className = 'ran-booster-switch-confirmation__overview';
		if (versionText) {
			const versions = document.createElement('p');
			versions.className = 'ran-booster-switch-confirmation__versions';
			versions.textContent = versionText;
			overview.appendChild(versions);
		}
		summary.append(overview, createSwitchChanges(changeLines));
		return summary;
	}

	// The final switch confirmation opens in the shared Dialog. Its nodes wait
	// in a hidden host on the page while the Dialog is closed, so the card does
	// not change. The Dialog cannot be dismissed while the switch is submitting.
	function openSwitchDialog(trigger, host, form, body, footer, options) {
		host.replaceChildren(body, footer);
		const handle =
			typeof window.ranBoosterOpenDialog === 'function'
				? window.ranBoosterOpenDialog(trigger, body, {
						title: options.title,
						size: 'medium',
						footer,
						className: 'ran-booster-switch-confirmation-dialog',
						disablePointerDismissal: true,
						canClose: () => !switchProgress.has(form),
						onClose: options.onClose,
					})
				: null;
		if (!handle) {
			host.replaceChildren();
		}
		return handle;
	}

	function openSwitchConfirmationDialog(
		form,
		submitter,
		payload,
		expectedChannel,
		expectedChoice,
		isLatest = true
	) {
		const { __, sprintf } = wp.i18n;
		const _x = wp.i18n._x || ((text) => text);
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

		const panel = form.closest?.(
			'[data-ran-booster-switch-to-releases-panel]'
		);
		const confirmStep = panel?.querySelector?.(
			'[data-ran-booster-switch-releases-step="confirm"]'
		);
		if (!panel || !confirmStep) {
			submitSwitchForm(form, submitter, false);
			return;
		}

		let versionText = '';
		if (installedVersion && releaseVersion && !isLatest) {
			versionText = sprintf(
				/* translators: 1: currently installed version, 2: release version chosen in the Release select. */
				__('Installed: %1$s. Selected release: %2$s.', 'ran-booster'),
				installedVersion,
				releaseVersion
			);
		} else if (installedVersion && releaseVersion) {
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
		const matching = isLatest ? payload?.matching_release : null;
		const matchingRelationship =
			matching?.version_relationship || matching?.relationship || '';
		const hasMatching = Boolean(
			matching?.release_identity &&
			matching?.release_tag &&
			matching?.release_version &&
			matching?.confirmed_release_nonce &&
			matching?.confirmed_installed_version === installedVersion &&
			(matchingRelationship === 'same' ||
				matchingRelationship === 'older') &&
			installedVersion
		);
		const extraIsOlder = hasMatching && matchingRelationship === 'older';
		/* translators: %s: release version to install. */
		const sameLabel = __('Install the %s release', 'ran-booster');
		let olderLabel;
		let newerLabel;
		if (isLatest) {
			/* translators: %s: release version to install. */
			olderLabel = __('Install %s (latest)', 'ran-booster');
			/* translators: %s: release version to install. */
			newerLabel = __('Upgrade to %s (latest)', 'ran-booster');
		} else {
			/* translators: %s: release version to install. */
			olderLabel = _x('Install %s', 'release version', 'ran-booster');
			/* translators: %s: selected release version. */
			newerLabel = __('Upgrade to %s', 'ran-booster');
		}
		const confirmLabel = sprintf(
			relationshipValue(relationship, sameLabel, olderLabel, newerLabel),
			releaseVersion
		);

		const branch = (
			str('branch') ||
			panel.getAttribute?.('data-ran-booster-switch-branch') ||
			document
				.querySelector?.('[data-ran-booster-saved-branch]')
				?.getAttribute?.('data-ran-booster-saved-branch') ||
			''
		).trim();
		const commit = (
			str('commit') ||
			panel.getAttribute?.('data-ran-booster-switch-commit') ||
			document
				.querySelector?.('[data-ran-booster-deployed-commit]')
				?.getAttribute?.('data-ran-booster-deployed-commit') ||
			''
		).trim();
		const bareRelease = releaseVersion.replace(/^[vV]+/, '');
		const bareSecond = hasMatching
			? matching.release_version.replace(/^[vV]+/, '')
			: '';
		const versionDisplay =
			bareRelease && bareSecond
				? sprintf(
						/* translators: 1: latest release version without leading v, 2: alternative release version without leading v. */
						__('%1$s or v%2$s', 'ran-booster'),
						bareRelease,
						bareSecond
					)
				: bareRelease;
		const changeLines = [];
		if (versionDisplay) {
			if (branch) {
				changeLines.push(
					commit
						? sprintf(
								/* translators: 1: tracked branch name, 2: short deployed commit hash, 3: release version without leading v. */
								__(
									'%1$s @ %2$s → v%3$s (built ZIP)',
									'ran-booster'
								),
								branch,
								commit,
								versionDisplay
							)
						: sprintf(
								/* translators: 1: tracked branch name, 2: release version without leading v. */
								__('%1$s → v%2$s (built ZIP)', 'ran-booster'),
								branch,
								versionDisplay
							)
				);
			} else {
				changeLines.push(
					commit
						? sprintf(
								/* translators: 1: short deployed commit hash, 2: release version without leading v. */
								__(
									'Tracked branch @ %1$s → v%2$s (built ZIP)',
									'ran-booster'
								),
								commit,
								versionDisplay
							)
						: sprintf(
								/* translators: %s: release version without leading v. */
								__(
									'Tracked branch → v%s (built ZIP)',
									'ran-booster'
								),
								versionDisplay
							)
				);
			}
		}
		changeLines.push(
			branch
				? sprintf(
						/* translators: %s: tracked branch name. */
						__(
							'Pushes to %s are ignored on this site.',
							'ran-booster'
						),
						branch
					)
				: __(
						'Pushes to the tracked branch are ignored on this site.',
						'ran-booster'
					)
		);

		const container = document.createElement('div');
		container.className = 'ran-booster-switch-confirmation';
		container.setAttribute('data-ran-booster-switch-confirmation', '');
		const confirmButton = createSwitchButton(
			PRIMARY_BUTTON_CLASS,
			'data-ran-booster-switch-confirm',
			confirmLabel
		);
		const consent = createSwitchConsent(isOlder, confirmButton, false);
		const fallbackMessage = str('fallback_message');
		const switchNotice = createSwitchNotice(
			[fallbackMessage, switchRelationshipNote(relationship, false)],
			'',
			isOlder || fallbackMessage ? 'warning' : 'info'
		);
		container.append(createSwitchSummary(versionText, changeLines));
		if (switchNotice) {
			container.append(switchNotice);
		}
		container.append(consent.label);

		let extraButton = null;
		let extraConsent = null;
		if (hasMatching) {
			extraButton = createSwitchButton(
				OUTLINE_BUTTON_CLASS,
				'data-ran-booster-switch-choice',
				extraIsOlder
					? sprintf(
							/* translators: %s: release version to install. */
							_x('Install %s', 'release version', 'ran-booster'),
							matching.release_version
						)
					: sprintf(
							/* translators: %s: release version to install. */
							__('Install the %s release', 'ran-booster'),
							matching.release_version
						)
			);
			extraButton.setAttribute(
				'data-ran-booster-switch-choice',
				extraIsOlder ? 'older' : 'installed'
			);
			extraConsent = createSwitchConsent(
				extraIsOlder,
				extraButton,
				false
			);
			const target = document.createElement('div');
			target.className = 'ran-booster-switch-confirmation__older-target';
			target.setAttribute('data-ran-booster-switch-older-target', '');
			const actions = document.createElement('div');
			actions.className =
				'ran-booster-switch-confirmation__older-actions';
			actions.appendChild(extraButton);
			const extraNotice = createSwitchNotice(
				[switchRelationshipNote(matchingRelationship, false)],
				sprintf(
					/* translators: %s: button label for the secondary release target. */
					__('%s:', 'ran-booster'),
					extraButton.textContent
				),
				extraIsOlder ? 'warning' : 'info'
			);
			if (extraNotice) {
				target.append(extraNotice);
			}
			target.append(extraConsent.label, actions);
			container.appendChild(target);
		}

		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const cancelButton = createSwitchButton(
			DIALOG_CANCEL_BUTTON_CLASS,
			'data-ran-booster-switch-dialog-cancel',
			__('Cancel', 'ran-booster')
		);
		footer.append(cancelButton, confirmButton);

		const scrollY = window.scrollY;
		const handle = openSwitchDialog(
			submitter || form,
			confirmStep,
			form,
			container,
			footer,
			{
				title: __('Switch to releases?', 'ran-booster'),
				onClose() {
					confirmStep.replaceChildren();
					if (!switchProgress.has(form)) {
						removeHiddenInput(form, 'switch_release_choice');
						clearSwitchConfirmation(form);
					}
					cleanSwitchConfirmationUrl();
				},
			}
		);
		if (!handle) {
			submitSwitchForm(form, submitter, false);
			return;
		}
		cancelButton.addEventListener('click', () => handle.close());

		const stepControls = [
			confirmButton,
			extraButton,
			cancelButton,
			consent.checkbox,
			extraConsent?.checkbox,
		];
		function installChoice(candidate, choice, button, checkbox) {
			if (switchProgress.has(form) || !checkbox?.checked) {
				return;
			}
			if (getSelectedReleaseChannel(form) !== expectedChannel) {
				handle.close();
				return;
			}
			const candidateOlder =
				(candidate.version_relationship ||
					candidate.relationship ||
					relationship) === 'older';
			const progress = holdSwitchProgress(form, button, {
				label: submitter?.getAttribute?.('data-ran-booster-busy-label'),
				message: submitter?.getAttribute?.(
					'data-ran-booster-busy-message'
				),
				others: stepControls,
				scrollY,
				onEnd: ({ succeeded } = {}) => {
					if (succeeded) {
						handle.close();
					} else if (typeof handle.teardown === 'function') {
						handle.teardown();
					} else {
						handle.close();
					}
				},
			});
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
			submitHeldSwitchForm(form, progress, () =>
				submitSwitchForm(form, submitter, true)
			);
		}
		confirmButton.addEventListener('click', () =>
			installChoice(
				payload,
				expectedChoice,
				confirmButton,
				consent.checkbox
			)
		);
		extraButton?.addEventListener('click', () =>
			installChoice(
				matching,
				extraIsOlder ? 'older' : 'installed',
				extraButton,
				extraConsent.checkbox
			)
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
			result = await postPreflightRequest(request.url, {
				...readExpectedPackageFields(form),
				...request.fields,
			});
		} finally {
			lockedControls.forEach((control) => {
				control.disabled = false;
			});
			delete form.dataset[spec.checkingKey];
			if (progress) {
				releaseSwitchProgress(form);
			}
		}

		const { failed, payload } = result;
		if (failed || !payload || payload.successful !== true) {
			spec.onFailure(form, payload?.data || null, payload?.code || '');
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
				const release = selectedSwitchRelease(
					form.closest?.(
						'[data-ran-booster-switch-to-releases-panel]'
					)
				);
				return {
					url,
					channel,
					release,
					fields: {
						action:
							form.getAttribute(
								'data-ran-booster-switch-preflight-action'
							) || 'ran_booster_release_switch_preflight',
						release_channel: channel,
						switch_release_choice: 'latest',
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
				const { release } = request;
				if (
					release &&
					(data.release_identity !== String(release.release_id) ||
						data.release_tag !== release.tag)
				) {
					showSwitchPreflightError(form, null);
					return;
				}
				const isLatest = !release || release.latest_eligible === true;
				openSwitchConfirmationDialog(
					form,
					submitter,
					data,
					request.channel,
					isLatest
						? 'latest'
						: relationshipValue(
								data.version_relationship,
								'installed',
								'older',
								'latest'
							),
					isLatest
				);
			},
		});
	}

	const RETURN_BRANCH_FIELD_ERROR_CODES = new Set([
		'invalid_branch',
		'provider_reference_unavailable',
		'package_type_mismatch',
	]);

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

	function setReturnBranchFieldError(panel, data, fallbackMessage) {
		const indicator = panel?.querySelector?.(
			'[data-ran-booster-return-branch-error]'
		);
		if (!indicator) {
			setReturnLookupStatus(panel, 'error', data, fallbackMessage);
			return;
		}
		resetReturnLookupStatusElement(panel);
		const message = formatSwitchBranchError(data, fallbackMessage);
		const textEl =
			indicator.querySelector?.(
				'[data-ran-booster-return-branch-error-text]'
			) || indicator.querySelector?.('span');
		if (textEl) {
			textEl.textContent = message;
		} else {
			indicator.textContent = message;
		}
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

	function showReturnBranchError(panel, code, data, fallbackMessage) {
		if (
			!data?.rate_limit &&
			typeof code === 'string' &&
			RETURN_BRANCH_FIELD_ERROR_CODES.has(code)
		) {
			setReturnBranchFieldError(panel, data, fallbackMessage);
			return;
		}
		clearReturnBranchFieldError(panel);
		setReturnLookupStatus(panel, 'error', data, fallbackMessage);
	}

	function setReturnLookupStatus(panel, state, data, fallbackMessage) {
		if (state === 'clear' || state === 'ok') {
			clearReturnBranchFieldError(panel);
		}
		const statusEl = resetReturnLookupStatusElement(panel);
		if (!statusEl) {
			return;
		}
		if (state === 'clear') {
			return;
		}
		if (state === 'ok') {
			statusEl.classList?.toggle?.('is-ok', true);
			const message = typeof data === 'string' ? data : '';
			statusEl.textContent = message;
			statusEl.hidden = !message;
			if (message) {
				window.ranBoosterAnnounce?.(message, 'polite', statusEl);
			}
			return;
		}
		statusEl.classList?.toggle?.('is-error', true);
		appendPreflightErrorContent(statusEl, data, fallbackMessage);
		statusEl.hidden = false;
		const errorText = (
			statusEl.textContent ||
			(typeof data === 'string' ? data : data?.message) ||
			fallbackMessage ||
			''
		).trim();
		if (errorText) {
			window.ranBoosterAnnounce?.(errorText, 'assertive', statusEl);
		}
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

	// Append a translated sentence whose placeholders may sit in <code> tags,
	// building the code elements instead of parsing markup.
	function appendCodeSentence(target, format, values) {
		const pattern = /(<code>)?%(?:(\d+)\$)?s(<\/code>)?/g;
		let last = 0;
		let next = 0;
		let match;
		while ((match = pattern.exec(format)) !== null) {
			target.append(
				document.createTextNode(format.slice(last, match.index))
			);
			const value = String(
				values[match[2] ? Number(match[2]) - 1 : next++] ?? ''
			);
			if (match[1] && match[3]) {
				const code = document.createElement('code');
				code.textContent = value;
				target.append(code);
			} else {
				target.append(
					document.createTextNode(
						(match[1] || '') + value + (match[3] || '')
					)
				);
			}
			last = pattern.lastIndex;
		}
		target.append(document.createTextNode(format.slice(last)));
	}

	function createReadyReadinessItem(label, format, values) {
		const item = document.createElement('li');
		item.className = 'ran-booster-readiness-item is-ok';
		const icon = createReadinessStateIcon('is-ok');
		if (icon) {
			item.appendChild(icon);
		}
		const strong = document.createElement('strong');
		strong.textContent = label;
		const text = document.createElement('span');
		appendCodeSentence(text, format, values);
		item.append(strong, text);
		return item;
	}

	function validReturnPreview(data) {
		return Boolean(
			typeof data?.branch === 'string' &&
			data.branch.trim() &&
			typeof data.commit === 'string' &&
			/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/.test(data.commit) &&
			typeof data.branch_version === 'string' &&
			data.branch_version &&
			typeof data.installed_version === 'string' &&
			data.installed_version &&
			['newer', 'same', 'older'].includes(data.relationship) &&
			typeof data.return_nonce === 'string' &&
			data.return_nonce &&
			typeof data.confirmed_return_nonce === 'string' &&
			data.confirmed_return_nonce
		);
	}

	// Step 2 stays in the card: the branch's readiness, then a button that
	// opens the final confirmation in the shared Dialog.
	function showReturnReadinessStep(form, data) {
		const { __ } = wp.i18n;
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
			submitReturnForm(form, false);
			return;
		}
		const shortCommit =
			typeof data.short_commit === 'string' && data.short_commit
				? data.short_commit
				: data.commit.slice(0, 7);
		const subdirectory = (
			panel.getAttribute?.('data-ran-booster-return-subdirectory') || ''
		).trim();

		const readiness = document.createElement('div');
		readiness.className = 'ran-booster-return-readiness';
		const heading = document.createElement('h4');
		heading.className = 'ran-booster-return-readiness__heading';
		heading.tabIndex = -1;
		heading.textContent = __('Branch readiness', 'ran-booster');
		const list = document.createElement('ul');
		list.className = 'ran-booster-readiness-list';
		list.append(
			createReadyReadinessItem(
				__('Branch', 'ran-booster'),
				/* translators: 1: target branch name, 2: short commit hash. */
				__(
					'Branch <code>%1$s</code> found @ <code>%2$s</code>.',
					'ran-booster'
				),
				[data.branch, shortCommit]
			),
			subdirectory
				? createReadyReadinessItem(
						__('Package build', 'ran-booster'),
						/* translators: 1: branch package version, 2: configured subdirectory. */
						__(
							'Version <code>%1$s</code> found in subdirectory <code>%2$s</code>.',
							'ran-booster'
						),
						[data.branch_version, subdirectory]
					)
				: createReadyReadinessItem(
						__('Package build', 'ran-booster'),
						/* translators: %s: branch package version. */
						__(
							'Version <code>%s</code> found at repository root.',
							'ran-booster'
						),
						[data.branch_version]
					)
		);
		// The webhook rows come from the page, rendered by the same template
		// as the no-JavaScript Step 2.
		const webhookRows = panel
			.querySelector?.('[data-ran-booster-return-webhook-readiness]')
			?.content?.cloneNode?.(true)?.children;
		list.append(...Array.from(webhookRows || []));
		readiness.append(heading, list);

		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-panel__footer';
		const review = createSwitchButton(
			PRIMARY_BUTTON_CLASS,
			'data-ran-booster-return-review',
			__('Use branch', 'ran-booster')
		);
		const changeBranch = createSwitchButton(
			OUTLINE_BUTTON_CLASS,
			'data-ran-booster-return-change-branch',
			__('Choose another branch', 'ran-booster')
		);
		const cancel = createSwitchButton(
			OUTLINE_BUTTON_CLASS,
			'data-ran-booster-return-cancel',
			__('Cancel', 'ran-booster')
		);
		footer.append(review, changeBranch, cancel);
		const dialogHost = document.createElement('div');
		dialogHost.hidden = true;

		transitionSwitchPanel(panel, () => {
			confirmStep.replaceChildren(readiness, footer, dialogHost);
			if (chooseStep) {
				chooseStep.hidden = true;
			}
			confirmStep.hidden = false;
		});
		focusSwitchStep(heading);

		changeBranch.addEventListener('click', () => {
			if (!switchProgress.has(form)) {
				resetReturnStepToChoose(panel, { focusBranch: true });
			}
		});
		review.addEventListener('click', () =>
			openReturnConfirmationDialog(form, data, review, dialogHost, [
				changeBranch,
				cancel,
			])
		);
	}

	function openReturnConfirmationDialog(form, data, review, host, others) {
		const { __, sprintf } = wp.i18n;
		if (switchProgress.has(form)) {
			return;
		}
		const relationship = data.relationship;
		const isOlder = relationship === 'older';
		const shortCommit =
			typeof data.short_commit === 'string' && data.short_commit
				? data.short_commit
				: data.commit.slice(0, 7);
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
			data.branch_version
		);
		const body = document.createElement('div');
		body.className = 'ran-booster-switch-confirmation';
		body.setAttribute('data-ran-booster-return-confirmation', '');
		const confirm = createSwitchButton(
			PRIMARY_BUTTON_CLASS,
			'data-ran-booster-return-confirm-submit',
			confirmLabel
		);
		const consent = createSwitchConsent(isOlder, confirm, true);
		const returnNotice = createSwitchNotice(
			[
				switchRelationshipNote(relationship, true),
				__(
					'Existing repository Push-to-Deploy webhook configuration will not be changed.',
					'ran-booster'
				),
			],
			'',
			isOlder ? 'warning' : 'info'
		);
		body.append(
			createSwitchSummary(
				sprintf(
					/* translators: 1: currently installed version, 2: target branch name, 3: 7-character commit SHA, 4: branch package version. */
					__(
						'Installed: %1$s → Branch %2$s @ %3$s (%4$s).',
						'ran-booster'
					),
					data.installed_version,
					data.branch,
					shortCommit,
					data.branch_version
				),
				[
					__(
						'Installs the branch build immediately and replaces the current package files.',
						'ran-booster'
					),
					__(
						'New releases are no longer offered as updates on this site.',
						'ran-booster'
					),
				]
			)
		);
		if (returnNotice) {
			body.append(returnNotice);
		}
		body.append(consent.label);
		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const cancel = createSwitchButton(
			DIALOG_CANCEL_BUTTON_CLASS,
			'data-ran-booster-switch-dialog-cancel',
			__('Cancel', 'ran-booster')
		);
		footer.append(cancel, confirm);

		const scrollY = window.scrollY;
		const handle = openSwitchDialog(review, host, form, body, footer, {
			title: __('Switch to Branch?', 'ran-booster'),
			onClose() {
				host.replaceChildren();
				if (!switchProgress.has(form)) {
					clearReturnConfirmation(form);
				}
			},
		});
		if (!handle) {
			submitReturnForm(form, false);
			return;
		}
		cancel.addEventListener('click', () => handle.close());
		confirm.addEventListener('click', () => {
			if (switchProgress.has(form) || !consent.checkbox.checked) {
				return;
			}
			const progress = holdSwitchProgress(form, confirm, {
				message: __(
					'Switching to Branch. This can take a few seconds.',
					'ran-booster'
				),
				label: __('Switching…', 'ran-booster'),
				others: [consent.checkbox, cancel, review, ...others],
				scrollY,
				onEnd: ({ succeeded } = {}) => {
					if (succeeded) {
						handle.close();
					} else if (typeof handle.teardown === 'function') {
						handle.teardown();
					} else {
						handle.close();
					}
				},
			});
			if (typeof data.return_nonce === 'string' && data.return_nonce) {
				setHiddenInput(form, '_wpnonce', data.return_nonce);
			}
			setHiddenInputs(form, {
				confirm_return: '1',
				confirmed_branch: data.branch,
				confirmed_commit: data.commit,
				confirmed_branch_version: data.branch_version,
				confirmed_installed_version: data.installed_version,
				confirmed_branch_older: isOlder ? '1' : '0',
				confirmed_return_nonce: data.confirmed_return_nonce,
				confirm_older_branch: isOlder ? '1' : null,
			});
			submitHeldSwitchForm(form, progress, () =>
				submitReturnForm(form, true)
			);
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
			if (inputLocked) {
				branchInput.disabled = false;
			}
			delete form.dataset.ranBoosterReturnChecking;
			if (progress) {
				releaseSwitchProgress(form);
			}
		}

		const { __, sprintf } = wp.i18n;
		const fallbackMessage = __(
			'The target branch could not be checked. No package was installed and no package settings were changed.',
			'ran-booster'
		);
		const { failed, payload } = result;
		if (failed || !payload || payload.successful !== true) {
			showReturnBranchError(
				panel,
				payload?.code || '',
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
			showReturnBranchError(panel, '', null, fallbackMessage);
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
			const branchInput = form.querySelector?.(
				'input[name="target_branch"]'
			);
			return {
				url,
				fields: {
					action:
						form.getAttribute?.(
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
		onFailure(form, data, code = '') {
			showReturnBranchError(
				form.closest?.('[data-ran-booster-switch-to-branch-panel]'),
				code,
				data,
				wp.i18n.__(
					'The target branch could not be checked. No package was installed and no package settings were changed.',
					'ran-booster'
				)
			);
		},
		onSuccess(form, submitter, data) {
			if (!validReturnPreview(data)) {
				RETURN_PREFLIGHT_SPEC.onFailure(form, null);
				return;
			}
			setReturnLookupStatus(
				form.closest?.('[data-ran-booster-switch-to-branch-panel]'),
				'clear'
			);
			showReturnReadinessStep(form, data);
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

	const returnBranchListState = new WeakMap();
	const directBranchSwitchDocuments = new WeakSet();

	function formatSwitchBranchError(data, fallback) {
		if (
			data &&
			data.rate_limit &&
			typeof data.rate_limit === 'object' &&
			window.ranBoosterRateLimit &&
			typeof window.ranBoosterRateLimit.message === 'function'
		) {
			const base = window.ranBoosterRateLimit.message(data.rate_limit);
			const suffix =
				typeof data.message_suffix === 'string' && data.message_suffix
					? ` ${data.message_suffix}`
					: '';
			if (base) {
				return (base + suffix).trim();
			}
		}
		if (data && typeof data.message === 'string' && data.message.trim()) {
			return data.message.trim();
		}
		return fallback;
	}

	function renderReturnBranchPickerRows(
		pickerPanel,
		branches,
		defaultBranch,
		filterValue,
		partialMessage
	) {
		const { __ } = wp.i18n;
		const listEl = pickerPanel?.querySelector?.(
			'[data-ran-booster-branch-picker-list]'
		);
		const statusEl = pickerPanel?.querySelector?.(
			'[data-ran-booster-branch-picker-status]'
		);
		if (!listEl) {
			return;
		}
		listEl.replaceChildren();
		const query = (filterValue || '').trim().toLowerCase();
		const filtered = branches.filter(
			(name) => !query || name.toLowerCase().includes(query)
		);
		if (filtered.length === 0) {
			listEl.hidden = true;
			if (statusEl) {
				const statusMessage =
					branches.length === 0
						? __(
								'No branches were returned for this repository. Type a branch name directly if needed.',
								'ran-booster'
							)
						: __(
								'No listed branches match your filter. Type a branch name directly if needed.',
								'ran-booster'
							);
				statusEl.classList?.remove?.('is-error');
				statusEl.textContent = statusMessage;
				statusEl.hidden = false;
				window.ranBoosterAnnounce?.(statusMessage, 'polite', statusEl);
			}
			return;
		}
		filtered.forEach((branchName) => {
			const li = document.createElement('li');
			li.className =
				'ran-booster-repository-picker__item-row ran-booster-branch-picker__row';
			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className =
				'ran-booster-repository-picker__item ran-booster-branch-picker__item';
			btn.setAttribute('data-ran-booster-branch-option', branchName);
			const nameWrap = document.createElement('span');
			nameWrap.className =
				'ran-booster-repository-picker__repo ran-booster-branch-picker__name';
			const code = document.createElement('code');
			code.className = 'ran-booster-branch-picker__branch';
			code.textContent = branchName;
			nameWrap.appendChild(code);
			if (defaultBranch && branchName === defaultBranch) {
				const badge = document.createElement('span');
				badge.className =
					'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent ran-booster-branch-picker__default';
				badge.setAttribute('data-ran-booster-badge', '');
				badge.setAttribute('data-ran-booster-badge-intent', 'none');
				badge.textContent = __('Default', 'ran-booster');
				nameWrap.appendChild(badge);
			}
			btn.appendChild(nameWrap);
			li.appendChild(btn);
			listEl.appendChild(li);
		});
		listEl.hidden = false;
		if (statusEl) {
			statusEl.classList?.remove?.('is-error');
			statusEl.textContent = partialMessage || '';
			statusEl.hidden = !partialMessage;
			if (partialMessage) {
				window.ranBoosterAnnounce?.(partialMessage, 'polite', statusEl);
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
			result = await postPreflightRequest(url, {
				...readExpectedPackageFields(form),
				action:
					form.getAttribute?.(
						'data-ran-booster-return-list-action'
					) || 'ran_booster_branch_return_list',
				_wpnonce: nonce,
			});
		} finally {
			delete form.dataset.ranBoosterReturnChecking;
			listEl.classList?.remove?.('is-checking');
			if (button) {
				button.removeAttribute?.('aria-busy');
				button.removeAttribute?.('aria-disabled');
				button.textContent = originalLabel;
			}
		}

		const { failed, payload } = result;
		if (failed || !payload || payload.successful !== true) {
			returnBranchListState.delete(pickerPanel);
			listEl.hidden = true;
			if (statusEl) {
				const errorMessage = formatSwitchBranchError(
					payload?.data,
					__(
						'Booster could not list branches. Type a branch name directly or try again later.',
						'ran-booster'
					)
				);
				statusEl.classList?.add?.('is-error');
				statusEl.textContent = errorMessage;
				appendCredentialLink(statusEl, payload?.data?.credential_link);
				statusEl.hidden = false;
				window.ranBoosterAnnounce?.(
					errorMessage,
					'assertive',
					statusEl
				);
			}
			return true;
		}

		const data = payload.data || {};
		const branches = Array.isArray(data.branches)
			? data.branches.filter((b) => typeof b === 'string' && b)
			: [];
		const defaultBranch =
			typeof data.default_branch === 'string' ? data.default_branch : '';
		const partialMessage =
			typeof data.message === 'string' ? data.message : '';
		returnBranchListState.set(pickerPanel, {
			branches,
			defaultBranch,
			partialMessage,
		});
		if (filterInput) {
			filterInput.value = '';
		}
		renderReturnBranchPickerRows(
			pickerPanel,
			branches,
			defaultBranch,
			'',
			partialMessage
		);
		filterInput?.focus?.();
		return true;
	}

	function setDirectBranchSwitchError(
		container,
		message,
		credentialLink = null
	) {
		const notice = container?.querySelector?.(
			'[data-ran-booster-branch-switch-error]'
		);
		const text = container?.querySelector?.(
			'[data-ran-booster-branch-switch-error-message]'
		);
		if (!notice || !text) {
			return;
		}
		if (!message) {
			text.textContent = '';
			notice.hidden = true;
			return;
		}
		text.textContent = message;
		appendCredentialLink(text, credentialLink);
		notice.hidden = false;
		window.ranBoosterAnnounce?.(message, 'assertive', notice);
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
		const { __, sprintf } = wp.i18n;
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

		let response;
		let payload = null;
		try {
			response = await window.fetch(config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type':
						'application/x-www-form-urlencoded; charset=UTF-8',
				},
				body: params.toString(),
			});
			payload = await response.json().catch(() => null);
		} catch {
			response = null;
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

		if (!response?.ok || !payload || payload.success !== true) {
			setDirectBranchSwitchError(
				field,
				formatSwitchBranchError(
					payload?.data,
					__(
						'The target branch could not be checked. No package was installed and no package settings were changed.',
						'ran-booster'
					)
				),
				payload?.data?.credential_link
			);
			return;
		}

		const data = payload.data || {};
		const currentBranch =
			typeof data.current_branch === 'string' && data.current_branch
				? data.current_branch
				: (
						preview.getAttribute?.(
							'data-ran-booster-saved-branch'
						) || ''
					).trim();
		const targetBranch =
			typeof data.target_branch === 'string'
				? data.target_branch.trim()
				: '';
		const targetCommit =
			typeof data.commit === 'string' ? data.commit.trim() : '';
		const confirmNonce =
			typeof data.confirm_nonce === 'string'
				? data.confirm_nonce.trim()
				: '';
		const targetSubdirectory =
			typeof data.subdirectory === 'string'
				? data.subdirectory.trim()
				: '';
		let shortCommit = '';
		if (typeof data.short_commit === 'string' && data.short_commit) {
			shortCommit = data.short_commit;
		} else if (targetCommit) {
			shortCommit = targetCommit.slice(0, 7);
		}
		if (
			!targetBranch ||
			!/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/.test(targetCommit) ||
			!confirmNonce
		) {
			setDirectBranchSwitchError(
				field,
				__(
					'The target branch could not be verified. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}

		const resetsToManual = data.resets_to_manual === true;
		const subdirUnverified = data.subdirectory_unverified === true;
		const body = document.createElement('div');
		body.className = 'ran-booster-switch-confirmation';
		const versionLine = shortCommit
			? sprintf(
					/* translators: 1: current branch, 2: target branch, 3: 7-character commit SHA. */
					__(
						'Current branch %1$s → Branch %2$s @ %3$s.',
						'ran-booster'
					),
					currentBranch,
					targetBranch,
					shortCommit
				)
			: sprintf(
					/* translators: 1: current branch, 2: target branch. */
					__('Current branch %1$s → Branch %2$s.', 'ran-booster'),
					currentBranch,
					targetBranch
				);
		const changeLines = [
			__(
				'Installs the selected branch immediately and replaces the current package files.',
				'ran-booster'
			),
			resetsToManual
				? __(
						'Updates will be reset from Automatic to Manual so you can opt back in intentionally.',
						'ran-booster'
					)
				: __('Updates remain set to Manual.', 'ran-booster'),
		];
		if (subdirUnverified) {
			changeLines.push(
				__(
					'Booster could not verify the configured subdirectory ahead of time; it will be checked during deployment.',
					'ran-booster'
				)
			);
		}
		body.append(createSwitchSummary(versionLine, changeLines));
		const noticeParts = [
			__(
				'Changing the branch replaces the code, but it cannot roll back database changes. Have a recent database backup ready.',
				'ran-booster'
			),
		];
		if (resetsToManual) {
			noticeParts.push(
				__(
					'Existing repository Push-to-Deploy webhook configuration will not be changed.',
					'ran-booster'
				)
			);
		}
		const switchNotice = createSwitchNotice(noticeParts, '', 'info');
		if (switchNotice) {
			body.append(switchNotice);
		}

		const confirm = createSwitchButton(
			PRIMARY_BUTTON_CLASS,
			'data-ran-booster-branch-switch-dialog-confirm',
			__('Switch branch', 'ran-booster')
		);
		const consent = createSwitchConsent(false, confirm, true);
		body.append(consent.label);

		const footer = document.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const cancel = createSwitchButton(
			DIALOG_CANCEL_BUTTON_CLASS,
			'data-ran-booster-switch-dialog-cancel',
			__('Cancel', 'ran-booster')
		);
		footer.append(cancel, confirm);

		const scrollY = window.scrollY;
		const handle = openSwitchDialog(trigger, host, form, body, footer, {
			title: __('Switch branch?', 'ran-booster'),
			onClose() {
				host.replaceChildren();
				if (!switchProgress.has(form)) {
					clearDirectBranchConfirmedFields(form);
				}
			},
		});
		// Fail closed if the shared Dialog cannot open; never submit unconfirmed.
		if (!handle) {
			setDirectBranchSwitchError(
				field,
				__(
					'The branch switch confirmation dialog could not open. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}

		// Neutralize any server-rendered inline confirmation once the modal takes over
		// so its required checkbox and hidden fields cannot duplicate inputs or stall submit.
		clearInlineDirectBranchConfirm(field, form);

		cancel.addEventListener('click', () => handle.close());
		confirm.addEventListener('click', () => {
			if (switchProgress.has(form) || !consent.checkbox.checked) {
				return;
			}
			clearInlineDirectBranchConfirm(field, form);
			branchInput.value = targetBranch;
			const policySelect = readDirectBranchFormField(
				form,
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
			);
			if (
				resetsToManual &&
				policySelect &&
				policySelect.value === 'automatic'
			) {
				policySelect.value = 'manual';
			}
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
				handle.close();
				form.reportValidity?.();
				return;
			}
			const progress = holdSwitchProgress(form, confirm, {
				message: __(
					'Switching branch. This can take a few seconds.',
					'ran-booster'
				),
				label: __('Switching…', 'ran-booster'),
				others: [consent.checkbox, cancel, trigger],
				scrollY,
				onEnd: ({ succeeded } = {}) => {
					if (!succeeded) {
						delete form.dataset.ranBoosterBranchSwitchConfirmed;
					}
					if (succeeded) {
						handle.close();
					} else if (typeof handle.teardown === 'function') {
						handle.teardown();
					} else {
						handle.close();
					}
				},
			});
			form.dataset.ranBoosterBranchSwitchConfirmed = '1';
			if (progress) {
				// Let the form submit synchronously or via HTMX with fail-safe progress recovery.
				submitHeldSwitchForm(form, progress, () => {
					if (typeof form.requestSubmit === 'function') {
						form.requestSubmit();
					} else {
						form.submit?.();
					}
				});
			}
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
				if (!pickerPanel) {
					return;
				}
				let state = returnBranchListState.get(pickerPanel);
				if (!state) {
					const listEl = pickerPanel.querySelector?.(
						'[data-ran-booster-branch-picker-list]'
					);
					let defaultBranch = '';
					const branches = Array.from(
						listEl?.querySelectorAll?.(
							'[data-ran-booster-branch-option]'
						) || []
					).map((btn) => {
						const name =
							btn.getAttribute?.(
								'data-ran-booster-branch-option'
							) || '';
						if (
							btn.querySelector?.(
								'.ran-booster-branch-picker__default'
							)
						) {
							defaultBranch = name;
						}
						return name;
					});
					state = {
						branches,
						defaultBranch,
						partialMessage: '',
					};
					returnBranchListState.set(pickerPanel, state);
				}
				renderReturnBranchPickerRows(
					pickerPanel,
					state.branches,
					state.defaultBranch,
					filter.value,
					state.partialMessage
				);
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

	function createSwitchReadinessGateItem(gate, allowedStates) {
		const state = allowedStates.has(gate.state) ? gate.state : 'is-pending';
		const item = document.createElement('li');
		item.className = `ran-booster-readiness-item ${state}`;
		if (typeof gate.key === 'string' && gate.key) {
			item.setAttribute('data-ran-booster-readiness-gate', gate.key);
		}
		const icon = createReadinessStateIcon(state);
		if (icon) {
			item.appendChild(icon);
		}
		const label = document.createElement('strong');
		label.textContent = typeof gate.label === 'string' ? gate.label : '';
		item.appendChild(label);
		const desc = document.createElement('span');
		desc.appendChild(
			document.createTextNode(
				typeof gate.message === 'string' ? gate.message : ''
			)
		);
		if (
			typeof gate.fix_url === 'string' &&
			gate.fix_url &&
			typeof gate.fix_label === 'string' &&
			gate.fix_label &&
			/^(?:https?:\/\/|\/)/i.test(gate.fix_url)
		) {
			desc.appendChild(document.createTextNode(' '));
			const link = document.createElement('a');
			link.href = gate.fix_url;
			link.textContent = gate.fix_label;
			desc.appendChild(link);
		}
		item.appendChild(desc);
		return item;
	}

	function renderSwitchReadinessGates(panel, gates) {
		const list = panel?.querySelector?.(
			'[data-ran-booster-switch-readiness-list]'
		);
		if (!list || !Array.isArray(gates) || gates.length === 0) {
			return;
		}
		const allowedStates = new Set([
			'is-ok',
			'is-warning',
			'is-error',
			'is-pending',
			'is-neutral',
		]);
		const fragment = document.createDocumentFragment();
		gates.forEach((gate) => {
			if (!gate || typeof gate !== 'object') {
				return;
			}
			fragment.appendChild(
				createSwitchReadinessGateItem(gate, allowedStates)
			);
		});
		list.replaceChildren(fragment);
	}

	function setSwitchCheckNotice(panel, data, fallbackMessage = '') {
		const notice = panel?.querySelector?.(
			'[data-ran-booster-switch-check-notice]'
		);
		const messageEl = notice?.querySelector?.(
			'[data-ran-booster-switch-check-notice-message]'
		);
		if (!notice || !messageEl) {
			return;
		}
		messageEl.replaceChildren();
		if (!data && !fallbackMessage) {
			notice.hidden = true;
			return;
		}
		if (typeof data === 'string') {
			if (!data) {
				notice.hidden = true;
				return;
			}
			messageEl.textContent = data;
			notice.hidden = false;
			return;
		}
		appendPreflightErrorContent(messageEl, data, fallbackMessage);
		notice.hidden = !messageEl.textContent;
	}

	function applySwitchCheckSummaryMeta(host, data) {
		const meta = host?.querySelector?.(
			'[data-ran-booster-switch-releases-meta]'
		);
		if (!meta) {
			return;
		}
		const summaryText =
			typeof data?.summary_text === 'string' ? data.summary_text : '';
		if (!summaryText) {
			return;
		}
		meta.textContent = summaryText;
		meta.hidden = false;
		meta.removeAttribute?.('hidden');
	}

	function setSwitchFailNotice(panel, gates) {
		const notice = panel?.querySelector?.(
			'[data-ran-booster-switch-fail-notice]'
		);
		const messageEl = notice?.querySelector?.(
			'[data-ran-booster-switch-fail-notice-message]'
		);
		if (
			!notice ||
			!messageEl ||
			!Array.isArray(gates) ||
			gates.length === 0
		) {
			return;
		}
		const allPassed = gates.every((gate) => gate && gate.passed === true);
		if (allPassed) {
			messageEl.textContent = '';
			notice.hidden = true;
			notice.setAttribute?.('hidden', '');
			return;
		}
		const failedCount = Math.max(
			1,
			gates.filter(
				(gate) =>
					gate &&
					(gate.state === 'is-error' || gate.state === 'is-warning')
			).length
		);
		const __ =
			(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
		const _n =
			(typeof wp !== 'undefined' && wp?.i18n?._n) ||
			((single, plural, count) => (count === 1 ? single : plural));
		const sprintf =
			(typeof wp !== 'undefined' && wp?.i18n?.sprintf) ||
			((template, value) =>
				String(template).replace('%d', String(value)));
		messageEl.textContent =
			failedCount === 1
				? __(
						"Can't switch yet. Fix the failed item, then Recheck.",
						'ran-booster'
					)
				: sprintf(
						/* translators: %d: number of failed release readiness items. */
						_n(
							"Can't switch yet. Fix the %d failed item, then Recheck.",
							"Can't switch yet. Fix the %d failed items, then Recheck.",
							failedCount,
							'ran-booster'
						),
						failedCount
					);
		notice.hidden = false;
		notice.removeAttribute?.('hidden');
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
		if (channelInput) {
			channelInput.value = channel;
		}
		const nonces = parseSwitchCheckNonces(panel);
		const nonceInput = checkForm.querySelector?.('input[name="_wpnonce"]');
		if (nonceInput && typeof nonces[channel] === 'string') {
			nonceInput.value = nonces[channel];
		}
	}

	function resetSwitchCheckStateForChannelChange(panel) {
		syncSwitchCheckFormInputs(panel);
		resetSwitchReleasesStepToCheck(panel, { animate: true });
		setSwitchCheckNotice(panel, null);
		panel.dataset.ranBoosterSwitchReleasesHasKept = '0';
		panel.dataset.ranBoosterSwitchCheckToken = String(
			Number(panel.dataset.ranBoosterSwitchCheckToken || '0') + 1
		);

		const hideCleared = (el) => {
			if (!el) {
				return;
			}
			el.replaceChildren?.();
			el.textContent = '';
			el.hidden = true;
			el.setAttribute?.('hidden', '');
		};
		const host = panel.closest?.(
			'[data-ran-booster-ui-disclosure="package-switch-to-releases"]'
		);
		hideCleared(
			host?.querySelector?.('[data-ran-booster-switch-releases-meta]')
		);
		hideCleared(
			panel.querySelector?.('[data-ran-booster-switch-checked-release]')
		);
		hideCleared(
			panel.querySelector?.('[data-ran-booster-switch-checked-time]')
		);
		const statusRegion = panel.querySelector?.(
			'[data-ran-booster-switch-check-status]'
		);
		if (statusRegion) {
			statusRegion.textContent = '';
		}

		const localGates = new Set(['repository_access', 'installed_identity']);
		const list = panel.querySelector?.(
			'[data-ran-booster-switch-readiness-list]'
		);
		const rows = Array.from(
			list?.querySelectorAll?.('[data-ran-booster-readiness-gate]') || []
		);
		const localFailed = rows.some(
			(row) =>
				localGates.has(
					row.getAttribute?.('data-ran-booster-readiness-gate') || ''
				) && /\bis-(?:error|warning)\b/.test(row.className || '')
		);
		if (!localFailed) {
			const failNotice = panel.querySelector?.(
				'[data-ran-booster-switch-fail-notice]'
			);
			const failMessage = failNotice?.querySelector?.(
				'[data-ran-booster-switch-fail-notice-message]'
			);
			if (failNotice && failMessage) {
				failMessage.textContent = '';
				failNotice.hidden = true;
				failNotice.setAttribute?.('hidden', '');
			}
			if (rows.length > 0) {
				const __ =
					(typeof wp !== 'undefined' && wp?.i18n?.__) ||
					((text) => text);
				const pendingMessage =
					panel.getAttribute?.('data-ran-booster-switch-check-url') &&
					typeof window.fetch === 'function'
						? __(
								'Checking the selected release track…',
								'ran-booster'
							)
						: __(
								'Not checked yet for the selected release track. Select Recheck to check.',
								'ran-booster'
							);
				const pendingStates = new Set(['is-pending']);
				const nextRows = rows.map((row) => {
					const key =
						row.getAttribute?.('data-ran-booster-readiness-gate') ||
						'';
					if (localGates.has(key)) {
						return row;
					}
					return createSwitchReadinessGateItem(
						{
							key,
							state: 'is-pending',
							label:
								row.querySelector?.('strong')?.textContent ||
								'',
							message: pendingMessage,
						},
						pendingStates
					);
				});
				list.replaceChildren(...nextRows);
			}
		}

		const useReleases = panel.querySelector?.(
			'[data-ran-booster-use-releases]'
		);
		if (
			useReleases &&
			panel.getAttribute('data-ran-booster-switch-base-blocked') !== '1'
		) {
			useReleases.dataset.ranBoosterUseReleasesReady = 'false';
			syncUseReleasesState();
		}
	}

	// The Release select lists what Use releases can install on the chosen
	// track, filtered as the server's switch preflight filters it.
	const switchReleaseCandidates = new WeakMap();

	function switchReleaseParts(panel) {
		const field = panel?.querySelector?.(
			'[data-ran-booster-switch-release-field]'
		);
		const select = field?.querySelector?.(
			'[data-ran-booster-switch-release-select]'
		);
		const message = field?.querySelector?.(
			'[data-ran-booster-switch-release-message]'
		);
		return field && select ? { field, select, message } : null;
	}

	function isSwitchReleaseCandidate(candidate, channel) {
		return Boolean(
			candidate &&
			typeof candidate === 'object' &&
			!(channel === 'stable' && candidate.prerelease === true) &&
			candidate.release_id &&
			typeof candidate.tag === 'string' &&
			candidate.tag &&
			typeof candidate.version === 'string' &&
			candidate.version &&
			['newer', 'same', 'older'].includes(
				candidate.version_relationship
			) &&
			candidate.zip_count === 1 &&
			typeof candidate.artifact_identity === 'string' &&
			candidate.artifact_identity &&
			/^[a-f0-9]{64}$/.test(candidate.artifact_sha256 || '')
		);
	}

	function switchReleaseOptionLabel(candidate) {
		const { __ } = wp.i18n;
		let choiceName = '';
		if (candidate.latest_eligible === true) {
			choiceName = candidate.prerelease
				? __('Latest pre-release', 'ran-booster')
				: __('Latest stable', 'ran-booster');
		} else if (candidate.prerelease) {
			choiceName = __('Pre-release', 'ran-booster');
		}
		const marker = relationshipValue(
			candidate.version_relationship,
			__('Installed', 'ran-booster'),
			__('Older than installed', 'ran-booster'),
			__('Newer than installed', 'ran-booster')
		);
		const tag =
			candidate.tag.replace(/^v/i, '') === candidate.version
				? ''
				: candidate.tag;
		return [candidate.version, tag, choiceName, marker]
			.filter(Boolean)
			.join(' · ');
	}

	function setSwitchReleaseMessage(parts, text) {
		if (parts.message) {
			parts.message.textContent = text;
			parts.message.hidden = !text;
		}
	}

	// The release the select names, or null for the server's latest eligible.
	function selectedSwitchRelease(panel) {
		const parts = switchReleaseParts(panel);
		if (!parts || parts.field.hidden || parts.select.disabled) {
			return null;
		}
		return (
			(switchReleaseCandidates.get(parts.select) || []).find(
				(candidate) =>
					String(candidate.release_id) === parts.select.value
			) || null
		);
	}

	async function loadSwitchReleases(panel) {
		const parts = switchReleaseParts(panel);
		const url =
			parts?.field.getAttribute('data-ran-booster-switch-list-url') || '';
		if (!parts || !url || typeof window.fetch !== 'function') {
			return false;
		}
		const { __ } = wp.i18n;
		const { field, select } = parts;
		const switchForm = panel.querySelector?.(
			'.ran-booster-release-switch-form'
		);
		const channel = switchForm
			? getSelectedReleaseChannel(switchForm)
			: 'stable';
		let nonces = {};
		try {
			nonces =
				JSON.parse(
					field.getAttribute('data-ran-booster-switch-list-nonces') ||
						'{}'
				) || {};
		} catch {
			nonces = {};
		}
		const nonce =
			typeof nonces[channel] === 'string' ? nonces[channel] : '';
		if (!nonce) {
			return false;
		}
		// A later toggle or Recheck supersedes this request.
		const sequence = String(
			Number(field.dataset.ranBoosterSwitchListSequence || '0') + 1
		);
		field.dataset.ranBoosterSwitchListSequence = sequence;
		const previous =
			select.dataset.ranBoosterSwitchListChannel === channel
				? select.value
				: '';
		switchReleaseCandidates.delete(select);
		const loading = document.createElement('option');
		loading.value = '';
		loading.textContent = __('Loading releases…', 'ran-booster');
		select.replaceChildren(loading);
		select.disabled = true;
		select.setAttribute('aria-busy', 'true');
		setSwitchReleaseMessage(parts, '');
		field.hidden = false;

		const { failed, payload } = await postPreflightRequest(url, {
			action: 'ran_booster_managed_release_list_candidates',
			view_source: 'branch',
			expected_type:
				panel.getAttribute?.('data-ran-booster-switch-type') || '',
			expected_identifier:
				panel.getAttribute?.('data-ran-booster-switch-identifier') ||
				'',
			expected_source_revision:
				panel.getAttribute?.('data-ran-booster-switch-revision') || '',
			release_channel: channel,
			_wpnonce: nonce,
		});
		if (
			field.dataset.ranBoosterSwitchListSequence !== sequence ||
			(switchForm && getSelectedReleaseChannel(switchForm) !== channel)
		) {
			return true;
		}
		select.removeAttribute('aria-busy');
		select.dataset.ranBoosterSwitchListChannel = channel;
		if (failed || !payload || payload.successful !== true) {
			select.replaceChildren();
			const rateLimit = payload?.data?.rate_limit;
			setSwitchReleaseMessage(
				parts,
				rateLimit && typeof rateLimit === 'object'
					? rateLimitMessage(rateLimit)
					: __("Releases couldn't be loaded.", 'ran-booster')
			);
			return true;
		}
		const releases = (
			Array.isArray(payload.data?.candidates)
				? payload.data.candidates
				: []
		).filter((candidate) => isSwitchReleaseCandidate(candidate, channel));
		if (releases.length === 0) {
			select.replaceChildren();
			field.hidden = true;
			return true;
		}
		switchReleaseCandidates.set(select, releases);
		select.replaceChildren(
			...releases.map((candidate) => {
				const option = document.createElement('option');
				option.value = String(candidate.release_id);
				option.textContent = switchReleaseOptionLabel(candidate);
				return option;
			})
		);
		const preferred =
			releases.find(
				(candidate) => String(candidate.release_id) === previous
			) ||
			releases.find(
				(candidate) => candidate.version_relationship === 'same'
			) ||
			releases.find((candidate) => candidate.latest_eligible === true) ||
			releases[0];
		select.value = String(preferred.release_id);
		select.disabled = false;
		return true;
	}

	async function runSwitchReadinessCheck(panel, options = {}) {
		if (!panel) {
			return false;
		}
		if (panel.dataset?.ranBoosterSwitchReadinessChecking === '1') {
			// A track toggle checks again once the superseded check returns.
			if (options.queueIfBusy) {
				panel.dataset.ranBoosterSwitchCheckQueued = '1';
			}
			return false;
		}
		const url =
			panel.getAttribute?.('data-ran-booster-switch-check-url') || '';
		if (!url || typeof window.fetch !== 'function') {
			return false;
		}
		const switchForm = panel.querySelector?.(
			'.ran-booster-release-switch-form'
		);
		const channel = switchForm
			? getSelectedReleaseChannel(switchForm)
			: 'stable';
		const nonces = parseSwitchCheckNonces(panel);
		const nonce =
			typeof nonces[channel] === 'string' ? nonces[channel] : '';
		if (!nonce) {
			return false;
		}
		const checkToken = String(
			Number(panel.dataset.ranBoosterSwitchCheckToken || '0')
		);

		const { __ } = wp.i18n;
		const recheckButton =
			options.triggerButton ||
			panel.querySelector?.('[data-ran-booster-switch-recheck]');
		const checkForm =
			panel.querySelector?.('[data-ran-booster-switch-check-form]') ||
			panel;
		const useReleasesButton = panel.querySelector?.(
			'[data-ran-booster-use-releases]'
		);
		const statusRegion = panel.querySelector?.(
			'[data-ran-booster-switch-check-status]'
		);
		const busyLabel =
			recheckButton?.getAttribute?.('data-ran-booster-busy-label') ||
			__('Checking…', 'ran-booster');
		const busyMessage =
			recheckButton?.getAttribute?.('data-ran-booster-busy-message') ||
			'';

		panel.dataset.ranBoosterSwitchReadinessChecking = '1';
		setSwitchCheckNotice(panel, null);
		const progress = recheckButton
			? holdSwitchProgress(checkForm, recheckButton, {
					label: busyLabel,
					message: busyMessage,
					others: [useReleasesButton],
				})
			: null;
		if (!progress && statusRegion && busyMessage) {
			statusRegion.textContent = busyMessage;
		}

		let result;
		try {
			result = await postPreflightRequest(url, {
				action:
					panel.getAttribute?.(
						'data-ran-booster-switch-check-action'
					) || 'ran_booster_release_switch_check',
				expected_type:
					panel.getAttribute?.('data-ran-booster-switch-type') || '',
				expected_identifier:
					panel.getAttribute?.(
						'data-ran-booster-switch-identifier'
					) || '',
				expected_source_revision:
					panel.getAttribute?.('data-ran-booster-switch-revision') ||
					'',
				release_channel: channel,
				_wpnonce: nonce,
			});
		} finally {
			delete panel.dataset.ranBoosterSwitchReadinessChecking;
			if (progress) {
				releaseSwitchProgress(checkForm);
			}
			syncUseReleasesState();
		}
		const stale =
			(switchForm && getSelectedReleaseChannel(switchForm) !== channel) ||
			String(Number(panel.dataset.ranBoosterSwitchCheckToken || '0')) !==
				checkToken;
		if (panel.dataset.ranBoosterSwitchCheckQueued === '1') {
			delete panel.dataset.ranBoosterSwitchCheckQueued;
			return runSwitchReadinessCheck(panel);
		}
		if (stale) {
			return true;
		}

		const fallbackError = __(
			'Published releases could not be checked. No package was installed and no package settings were changed.',
			'ran-booster'
		);
		const { failed, payload } = result;
		if (failed || !payload || payload.successful !== true) {
			setSwitchCheckNotice(panel, payload?.data || null, fallbackError);
			if (statusRegion) {
				statusRegion.textContent =
					payload?.data?.message || fallbackError;
			}
			return true;
		}

		const data = payload.data || {};
		panel.dataset.ranBoosterSwitchReleasesHasKept = '1';
		if (recheckButton) {
			recheckButton.textContent = __('Recheck', 'ran-booster');
		}
		renderSwitchReadinessGates(panel, data.gates);
		setSwitchFailNotice(panel, data.gates);
		const host = panel.closest?.(
			'[data-ran-booster-ui-disclosure="package-switch-to-releases"]'
		);
		applySwitchCheckSummaryMeta(host, data);

		const releaseEl = panel.querySelector?.(
			'[data-ran-booster-switch-checked-release]'
		);
		if (releaseEl) {
			const releaseLine =
				typeof data.release_line === 'string' ? data.release_line : '';
			releaseEl.textContent = releaseLine;
			releaseEl.hidden = !releaseLine;
		}
		const timeEl = panel.querySelector?.(
			'[data-ran-booster-switch-checked-time]'
		);
		if (timeEl) {
			const checkedText =
				typeof data.checked_text === 'string' ? data.checked_text : '';
			const checkedIso =
				typeof data.checked_iso === 'string' ? data.checked_iso : '';
			if (checkedText) {
				const timeNode = document.createElement('time');
				if (checkedIso) {
					timeNode.setAttribute('datetime', checkedIso);
				}
				timeNode.textContent = checkedText;
				/* translators: %s is the date and time of the last check. */
				const template = __('Checked %s', 'ran-booster');
				const parts = template.split('%s');
				timeEl.replaceChildren();
				if (parts[0]) {
					timeEl.appendChild(document.createTextNode(parts[0]));
				}
				timeEl.appendChild(timeNode);
				if (parts[1]) {
					timeEl.appendChild(document.createTextNode(parts[1]));
				}
				timeEl.hidden = false;
			} else if (
				typeof data.summary_text === 'string' &&
				data.summary_text
			) {
				timeEl.textContent = data.summary_text;
				timeEl.hidden = false;
			}
		}

		const useReleases = panel.querySelector?.(
			'[data-ran-booster-use-releases]'
		);
		if (
			useReleases &&
			panel.getAttribute('data-ran-booster-switch-base-blocked') !== '1'
		) {
			useReleases.dataset.ranBoosterUseReleasesReady =
				data.can_switch === true ? 'true' : 'false';
			syncUseReleasesState();
		}

		if (data.cooldown_active === true && typeof data.message === 'string') {
			setSwitchCheckNotice(panel, data.message);
		} else if (data.rate_limit && typeof data.rate_limit === 'object') {
			setSwitchCheckNotice(panel, data);
		} else {
			setSwitchCheckNotice(panel, null);
		}
		if (statusRegion) {
			statusRegion.textContent =
				typeof data.summary_text === 'string' ? data.summary_text : '';
		}
		return true;
	}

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
						if (
							panel &&
							panel.getAttribute?.(
								'data-ran-booster-switch-check-url'
							) &&
							typeof window.fetch === 'function'
						) {
							event.preventDefault();
							event.stopPropagation();
							syncSwitchCheckFormInputs(panel);
							runSwitchReadinessCheck(panel, {
								triggerButton: event.submitter || null,
							});
							loadSwitchReleases(panel);
							return;
						}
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
		}

		const panels = Array.from(
			scope.querySelectorAll?.(
				'[data-ran-booster-switch-to-releases-panel]'
			) || []
		);
		panels.forEach((panel) => {
			if (switchToReleasesPanels.has(panel)) {
				return;
			}
			switchToReleasesPanels.add(panel);
			panel.addEventListener('change', (event) => {
				if (
					event.target?.matches?.(
						'[data-ran-booster-release-channel]'
					)
				) {
					syncPreviewToggleBadge(
						event.target,
						event.target.type === 'checkbox'
							? Boolean(event.target.checked)
							: event.target.value === 'prerelease'
					);
					resetSwitchCheckStateForChannelChange(panel);
					runSwitchReadinessCheck(panel, { queueIfBusy: true });
					loadSwitchReleases(panel);
				}
			});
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
			if (!host) {
				return;
			}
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
				if (
					switchReleaseParts(panel) &&
					!switchReleaseParts(panel).field.dataset
						.ranBoosterSwitchListSequence
				) {
					loadSwitchReleases(panel);
				}
				if (
					panel.dataset.ranBoosterSwitchReleasesHasKept === '1' ||
					panel.dataset.ranBoosterSwitchAutoChecked === '1'
				) {
					return;
				}
				panel.dataset.ranBoosterSwitchAutoChecked = '1';
				runSwitchReadinessCheck(panel);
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
					resetSwitchReleasesStepToCheck(panel);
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
			const translate =
				(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
			if (typeof window.ranBoosterOpenDialog === 'function') {
				const handle = window.ranBoosterOpenDialog(button, content, {
					title: translate('Release setup guide', 'ran-booster'),
					size: 'medium',
					closeLabel: translate('Close', 'ran-booster'),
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
					oneShotProviders: [],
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
						installOneShot: {},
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
	const message = setup.querySelector(
		'[data-ran-booster-release-status-message]'
	);
	const retry = setup.querySelector('[data-ran-booster-release-retry]');
	const install = setup.querySelector('[data-ran-booster-release-install]');
	const switchBranch = setup.querySelector(
		'[data-ran-booster-release-switch-branch]'
	);
	const candidates = setup.querySelector(
		'[data-ran-booster-release-candidates]'
	);
	const releaseSelect = setup.querySelector(
		'[data-ran-booster-release-select]'
	);
	const releaseFieldError = setup.querySelector(
		'[data-ran-booster-release-field-error]'
	);
	const releaseFieldErrorText = setup.querySelector(
		'[data-ran-booster-release-field-error-text]'
	);
	const releaseFieldActions = setup.querySelector(
		'[data-ran-booster-release-field-actions]'
	);
	const releaseFieldSwitchBranch = setup.querySelector(
		'[data-ran-booster-release-field-switch-branch]'
	);
	const releaseDisclosure = setup.querySelector(
		'[data-ran-booster-ui-disclosure="package-release-advanced"]'
	);
	const installErrorNotice = form.querySelector(
		'[data-ran-booster-release-install-error]'
	);
	const installActions = form.querySelector(
		'[data-ran-booster-branch-install-actions]'
	);
	const releaseCard =
		releaseChoice.closest?.('[data-ran-booster-source-card]') ||
		releaseChoice;
	const branchCard =
		branchChoice.closest?.('[data-ran-booster-source-card]') ||
		branchChoice;
	const choiceHeading = releaseCard.querySelector(
		'[data-ran-booster-source-heading]'
	);
	const choiceDescription = releaseCard.querySelector(
		'[data-ran-booster-source-description]'
	);
	const choiceBadge = releaseCard.querySelector(
		'[data-ran-booster-source-badge]'
	);
	const choiceMeta = releaseCard.querySelector(
		'[data-ran-booster-source-meta]'
	);
	const branchDescription = branchCard.querySelector(
		'[data-ran-booster-source-description]'
	);
	const branchBadge = branchCard.querySelector(
		'[data-ran-booster-source-badge]'
	);
	const staticDescription = choiceDescription?.textContent ?? '';
	const staticBranchDescription = branchDescription?.textContent ?? '';
	const channelControl = setup.querySelector(
		'[data-ran-booster-release-channel-control]'
	);
	const connectWrapper = form.querySelector('[data-ran-booster-connect]');
	const connectSelect = form.querySelector(
		'[data-ran-booster-connect-select]'
	);
	const connectDocsUrl =
		connectWrapper?.getAttribute?.('data-ran-booster-connect-docs-url') ||
		'';
	const selectedConnectOption = () =>
		connectSelect?.selectedOptions?.[0] || null;
	const connectIdentifier = () => selectedConnectOption()?.value || '';
	const isConnecting = () => connectIdentifier() !== '';
	const connectPackageName = () =>
		selectedConnectOption()?.textContent?.trim() || connectIdentifier();
	const connectWorkingCopyMarker = () =>
		selectedConnectOption()?.getAttribute?.('data-working-copy') || '';

	const advancedSummary = document.querySelector(
		'[data-ran-booster-advanced-source-summary]'
	);
	let requestSequence = 0;
	let installInspectSequence = 0;
	let selectedRelease = null;
	let userSelectedReleaseId = '';
	let loadedCandidates = [];
	let loadedCandidatesKey = '';
	let loadedRepositoryKey = '';
	let releaseSelected = releaseChoice.getAttribute('aria-pressed') === 'true';
	let userSelectedSource = false;
	let programmaticSourceSwitch = false;
	let installInFlight = false;
	let activeInspectBusy = null;
	let submittingProspectiveInstall = false;
	let handoffSubmitPending = false;
	let activeInstallRestore = null;
	let lastClickedInstallButton = null;
	let discoveryTimer = null;
	let handoffTimer = null;
	const supportedProviders = new Set(
		Array.isArray(config.supportedProviders)
			? config.supportedProviders.filter(
					(provider) =>
						typeof provider === 'string' &&
						/^[a-z][a-z0-9_-]{0,31}$/.test(provider)
				)
			: []
	);
	const oneShotProviders = new Set(
		Array.isArray(config.oneShotProviders)
			? config.oneShotProviders.filter(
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

	const policySelectField = () => {
		return (
			form.querySelector?.(
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"], input[name="ran_booster[deployment_policy]"]'
			) || form.elements?.namedItem?.('ran_booster[deployment_policy]')
		);
	};

	const selectedDeploymentPolicy = () => {
		const field = policySelectField();
		if (!field) {
			return 'manual';
		}
		const raw = typeof field.value === 'string' ? field.value.trim() : '';
		return raw === 'disabled' || raw === 'manual' || raw === 'automatic'
			? raw
			: '';
	};

	const syncReleaseImmutabilityWarning = () => {
		const createNotImmutableWarning = form.querySelector?.(
			'[data-ran-booster-create-release-not-immutable-warning]'
		);
		if (!createNotImmutableWarning) {
			return;
		}
		const createNotImmutableMessage =
			createNotImmutableWarning.querySelector?.(
				'[data-ran-booster-create-release-not-immutable-message]'
			);
		const policyField = policySelectField();
		const isNotImmutable = Boolean(
			releaseSelected &&
			selectedRelease &&
			selectedDeploymentPolicy() === 'automatic' &&
			(selectedRelease.publicationImmutable === false ||
				(selectedRelease.publicationImmutable === true &&
					selectedRelease.provenanceVerified === false))
		);
		createNotImmutableWarning.hidden = !isNotImmutable;
		if (isNotImmutable && createNotImmutableMessage) {
			const version =
				typeof selectedRelease.version === 'string'
					? selectedRelease.version.trim()
					: '';
			const notAttested =
				selectedRelease.publicationImmutable === true &&
				selectedRelease.provenanceVerified === false;
			if (notAttested) {
				createNotImmutableMessage.textContent = version
					? wp.i18n.sprintf(
							/* translators: %s: release version or tag, for example 1.2.3 or v1.2.3. */
							wp.i18n.__(
								"Automatic won't install %s: the release provenance isn't verified.",
								'ran-booster'
							),
							version
						)
					: wp.i18n.__(
							"Automatic won't install this release: the release provenance isn't verified.",
							'ran-booster'
						);
			} else {
				createNotImmutableMessage.textContent = version
					? wp.i18n.sprintf(
							/* translators: %s: release version or tag, for example 1.2.3 or v1.2.3. */
							wp.i18n.__(
								"Automatic won't install %s: the release isn't immutable.",
								'ran-booster'
							),
							version
						)
					: wp.i18n.__(
							"Automatic won't install this release: the release isn't immutable.",
							'ran-booster'
						);
			}
		}
		if (policyField && createNotImmutableWarning.id) {
			const describedBy = (
				policyField.getAttribute?.('aria-describedby') || ''
			)
				.trim()
				.split(/\s+/)
				.filter(
					(id) => id !== '' && id !== createNotImmutableWarning.id
				);
			if (isNotImmutable) {
				describedBy.push(createNotImmutableWarning.id);
			}
			if (describedBy.length > 0) {
				policyField.setAttribute?.(
					'aria-describedby',
					describedBy.join(' ')
				);
			} else {
				policyField.removeAttribute?.('aria-describedby');
			}
		}
	};

	const oneShotInstallNonce = () => {
		if (isConnecting() || !oneShotProviders.has(selectedProvider())) {
			return '';
		}
		const policy = selectedDeploymentPolicy();
		if (!policy) {
			return '';
		}
		const nonces = config.nonces?.installOneShot;
		if (
			!nonces ||
			typeof nonces !== 'object' ||
			!Object.hasOwn(nonces, policy)
		) {
			return '';
		}
		const nonce = nonces[policy];
		return typeof nonce === 'string' && nonce !== '' ? nonce : '';
	};

	const isRepositoryFound = () =>
		form.getAttribute('data-ran-booster-repository-found') === '1';

	const hasSubdirectory = () =>
		Boolean(
			form
				.querySelector('[name="ran_booster[subdirectory]"]')
				?.value?.trim()
		);

	const currentRepositoryKey = () => {
		const repo =
			form
				.querySelector('[name="ran_booster[repository]"]')
				?.value?.trim() || '';
		const cred =
			form.querySelector('.ran-booster-credential-input')?.value || '';
		return [selectedProvider(), repo, cred].join('\n');
	};

	const currentCandidatesKey = () => {
		return [currentRepositoryKey(), releaseChannel()].join('\n');
	};

	const emitInstallSummarySync = () => {
		if (
			typeof form.dispatchEvent !== 'function' ||
			typeof window === 'undefined' ||
			typeof window.CustomEvent !== 'function'
		) {
			return;
		}
		form.dispatchEvent(
			new window.CustomEvent('ran-booster:install-summary-sync', {
				bubbles: true,
				detail: {
					channel: releaseChannel(),
					version: selectedRelease?.version || '',
				},
			})
		);
	};

	const setReleaseInstallBlocked = (blocked) => {
		const pending =
			(typeof installInFlight !== 'undefined' && installInFlight) ||
			(typeof submittingProspectiveInstall !== 'undefined' &&
				submittingProspectiveInstall);
		form.setAttribute?.(
			'data-ran-booster-release-install-blocked',
			blocked || pending ? '1' : '0'
		);
		emitInstallSummarySync();
		if (pending && typeof installActions !== 'undefined') {
			Array.from(
				installActions?.querySelectorAll?.('button[type="submit"]') ||
					[]
			).forEach((button) => {
				button.disabled = true;
			});
		}
	};

	const isBranchPaused = () =>
		Boolean(form.querySelector('#ran-booster-branch-paused-warning'));

	const setCardBadge = (badgeEl, label, intent = 'informational') => {
		if (!badgeEl) {
			return;
		}
		badgeEl.replaceChildren();
		if (label) {
			const pill = document.createElement('span');
			pill.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
			pill.setAttribute('data-ran-booster-badge', '');
			pill.setAttribute('data-ran-booster-badge-intent', intent);
			pill.textContent = label;
			badgeEl.append(pill);
			badgeEl.hidden = false;
		} else {
			badgeEl.hidden = true;
		}
	};

	const syncReleaseCardAccessibility = () => {
		if (choiceHeading?.id) {
			releaseChoice.setAttribute('aria-labelledby', choiceHeading.id);
		}
		const describedIds = [];
		if (choiceDescription?.id && choiceDescription.textContent?.trim()) {
			describedIds.push(choiceDescription.id);
		}
		if (
			choiceMeta?.id &&
			!choiceMeta.hidden &&
			choiceMeta.textContent?.trim()
		) {
			describedIds.push(choiceMeta.id);
		}
		if (describedIds.length > 0) {
			releaseChoice.setAttribute(
				'aria-describedby',
				describedIds.join(' ')
			);
		} else {
			releaseChoice.removeAttribute?.('aria-describedby');
		}
		releaseChoice.removeAttribute?.('title');
		releaseChoice.removeAttribute?.('aria-label');
	};

	const syncBranchCardMeta = () => {
		if (!branchDescription) {
			return;
		}
		if (!isRepositoryFound()) {
			branchDescription.textContent =
				staticBranchDescription ||
				wp.i18n.__(
					"Follows the repository's default branch.",
					'ran-booster'
				);
			setCardBadge(branchBadge, '');
			return;
		}
		const branchName =
			form.querySelector('[name="ran_booster[branch]"]')?.value?.trim() ||
			'';
		const autoFilled =
			form
				.querySelector('[name="ran_booster[branch_auto_filled_value]"]')
				?.value?.trim() || '';
		if (branchName) {
			let template;
			if (!autoFilled || branchName === autoFilled) {
				/* translators: %s: repository branch name. */
				template = wp.i18n.__(
					'Follows the default branch, %s',
					'ran-booster'
				);
			} else {
				/* translators: %s: repository branch name. */
				template = wp.i18n.__('Follows branch %s', 'ran-booster');
			}
			const marker = '__RAN_BRANCH__';
			const parts = template.replace('%s', marker).split(marker);
			if (
				typeof document?.createElement === 'function' &&
				typeof branchDescription.replaceChildren === 'function'
			) {
				const code = document.createElement('code');
				code.textContent = branchName;
				branchDescription.replaceChildren(
					parts[0] || '',
					code,
					parts[1] || ''
				);
			} else {
				branchDescription.textContent = template.replace(
					'%s',
					branchName
				);
			}
		} else {
			branchDescription.textContent =
				staticBranchDescription ||
				wp.i18n.__(
					"Follows the repository's default branch.",
					'ran-booster'
				);
		}
	};

	const syncSelectionBadges = () => {
		if (!isRepositoryFound()) {
			setCardBadge(branchBadge, '');
			return;
		}
		const branchIsSelected =
			branchChoice.getAttribute('aria-pressed') === 'true';
		setCardBadge(
			branchBadge,
			branchIsSelected ? wp.i18n.__('Selected', 'ran-booster') : '',
			'informational'
		);
		if (loadedCandidates.length > 0) {
			setCardBadge(
				choiceBadge,
				releaseSelected
					? wp.i18n.__('Selected', 'ran-booster')
					: wp.i18n.__('Available', 'ran-booster'),
				releaseSelected ? 'informational' : 'stable'
			);
		}
	};

	const releaseCardSubtitle = (version) => {
		const cleanVersion = String(version || '')
			.trim()
			.replace(/^[vV]+/, '');
		const trackLabel = includesPrereleases()
			? wp.i18n.__('Preview track', 'ran-booster')
			: wp.i18n.__('Stable track', 'ran-booster');
		if (!cleanVersion) {
			return staticDescription;
		}
		return wp.i18n.sprintf(
			/* translators: 1: release version without leading v; 2: track label (Stable track or Preview track). */
			wp.i18n.__('v%1$s · %2$s', 'ran-booster'),
			cleanVersion,
			trackLabel
		);
	};

	const setReleaseCardVisual = (options) => {
		const opts = options || {};
		const description =
			opts.description !== undefined
				? opts.description
				: staticDescription;
		const badge = opts.badge || '';
		const badgeIntent = opts.badgeIntent || 'informational';
		const meta = opts.meta || '';
		if (choiceDescription) {
			choiceDescription.textContent = description;
		}
		setCardBadge(choiceBadge, badge, badgeIntent);
		if (choiceMeta) {
			choiceMeta.textContent = meta;
			choiceMeta.hidden = !meta;
		}
		syncReleaseCardAccessibility();
	};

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

	const setReleaseSelectBusy = (busy) => {
		if (!releaseSelect) {
			return;
		}
		releaseSelect.disabled = busy;
		if (busy) {
			releaseSelect.setAttribute?.('aria-busy', 'true');
		} else {
			releaseSelect.removeAttribute?.('aria-busy');
		}
	};

	const clearInstallErrorNotice = () => {
		if (!installErrorNotice) {
			return;
		}
		const content = installErrorNotice.querySelector(
			'[data-ran-booster-ui-notice-content]'
		);
		content?.replaceChildren();
		installErrorNotice.hidden = true;
	};

	const showInstallErrorNotice = (errorMessage, hint = null) => {
		if (!installErrorNotice) {
			return;
		}
		const content = installErrorNotice.querySelector(
			'[data-ran-booster-ui-notice-content]'
		);
		if (content) {
			const p = document.createElement('p');
			p.textContent = errorMessage;
			appendLookupHint(p, hint);
			content.replaceChildren(p);
		}
		installErrorNotice.hidden = false;
		window.ranBoosterAnnounce?.(errorMessage, 'assertive');
	};

	const clearReleaseFieldError = () => {
		if (releaseFieldErrorText) {
			releaseFieldErrorText.textContent = '';
		}
		setHidden(releaseFieldError, true);
		setHidden(releaseFieldActions, true);
		if (releaseSelect) {
			releaseSelect.removeAttribute?.('aria-invalid');
			if (releaseFieldError?.id) {
				const ids = (
					releaseSelect.getAttribute?.('aria-describedby') || ''
				)
					.split(/\s+/)
					.filter(Boolean)
					.filter((id) => id !== releaseFieldError.id);
				if (ids.length) {
					releaseSelect.setAttribute?.(
						'aria-describedby',
						ids.join(' ')
					);
				} else {
					releaseSelect.removeAttribute?.('aria-describedby');
				}
			}
		}
	};

	const revealReleaseAdvancedDisclosure = () => {
		if (!releaseDisclosure) {
			return;
		}
		const trigger = releaseDisclosure.querySelector?.(
			'[role="button"][aria-expanded], button[aria-expanded]'
		);
		if (trigger?.getAttribute?.('aria-expanded') === 'false') {
			trigger.click?.();
			return;
		}
		const details = releaseDisclosure.querySelector?.(
			':scope > details:not([open]), details:not([open])'
		);
		if (!trigger && details) {
			details.open = true;
		}
	};

	// #1534: Install links the other type's Install form with the provider and
	// repository filled in. Connect (linking an installed package) names the
	// other type without a link.
	const otherTypeInstallUrl = () => {
		const base = setup.dataset?.ranBoosterReleaseOtherInstallUrl || '';
		if (
			!base ||
			isConnecting() ||
			form.querySelector(
				'input[name="ran_booster[dry-run]"]:is([type="hidden"], :checked)'
			)
		) {
			return '';
		}
		const url = new URL(base, window.location.href);
		const provider = selectedProvider();
		const repository =
			form
				.querySelector('[name="ran_booster[repository]"]')
				?.value?.trim() || '';
		if (provider) {
			url.searchParams.set('provider', provider);
		}
		if (repository) {
			url.searchParams.set('return_repository', repository);
		}
		return url.toString();
	};

	const appendOtherTypeInstallLink = (host) => {
		const href = otherTypeInstallUrl();
		if (!href) {
			return '';
		}
		/* translators: %s: link to the Install a plugin or Install a theme form. */
		const template = wp.i18n.__('Install it from %s.', 'ran-booster');
		const label =
			config.type === 'theme'
				? wp.i18n.__('Install a plugin', 'ran-booster')
				: wp.i18n.__('Install a theme', 'ran-booster');
		const [before, after = ''] = template.split('%s');
		const link = document.createElement('a');
		link.href = href;
		link.textContent = label;
		host.append(' ' + before, link, after);
		return ' ' + before + label + after;
	};

	const releaseFieldErrorMessage = (reason) => {
		const isTheme = config.type === 'theme';
		if (reason === 'package_type_mismatch') {
			return isTheme
				? wp.i18n.__('This repository holds a plugin.', 'ran-booster')
				: wp.i18n.__('This repository holds a theme.', 'ran-booster');
		}
		const branchPaused = isBranchPaused();
		if (reason === 'connect_folder_mismatch') {
			const mismatchBase = isTheme
				? wp.i18n.__(
						'This release installs into a different folder than the installed theme. No files were changed.',
						'ran-booster'
					)
				: wp.i18n.__(
						'This release installs into a different folder or main file than the installed plugin. No files were changed.',
						'ran-booster'
					);
			return branchPaused
				? mismatchBase
				: `${mismatchBase} ${wp.i18n.__('Use Branch to connect it.', 'ran-booster')}`;
		}
		if (reason === 'installed_update_uri_missing') {
			const missingBase = wp.i18n.__(
				"This working copy's installed header has no Update URI for this repository, so Releases can't connect without changing files. No files were changed.",
				'ran-booster'
			);
			return branchPaused
				? missingBase
				: `${missingBase} ${wp.i18n.__('Use Branch to connect it.', 'ran-booster')}`;
		}
		if (reason === 'installed_update_uri_mismatch') {
			const uriMismatchBase = wp.i18n.__(
				"This working copy's installed Update URI doesn't match this repository, so Releases can't connect without changing files. No files were changed.",
				'ran-booster'
			);
			return branchPaused
				? uriMismatchBase
				: `${uriMismatchBase} ${wp.i18n.__('Use Branch to connect it.', 'ran-booster')}`;
		}
		const cleanVersion = String(selectedRelease?.version || '')
			.trim()
			.replace(/^[vV]+/, '');
		const versionLabel = cleanVersion
			? `v${cleanVersion}`
			: String(selectedRelease?.tag || '').trim();
		const nextStep = branchPaused
			? wp.i18n.__('Choose a different release.', 'ran-booster')
			: wp.i18n.__(
					'Choose a different release, or use Branch.',
					'ran-booster'
				);
		let detail = '';
		switch (reason) {
			case 'digest_missing':
				detail = wp.i18n.__(
					'It has no published ZIP checksum, so Booster cannot verify it.',
					'ran-booster'
				);
				break;
			case 'download_digest_mismatch':
				detail = wp.i18n.__(
					'The downloaded ZIP does not match the published digest.',
					'ran-booster'
				);
				break;
			case 'package_asset_missing':
				detail = wp.i18n.__(
					'It has no installable ZIP asset.',
					'ran-booster'
				);
				break;
			case 'package_asset_ambiguous':
				detail = wp.i18n.__(
					'It has more than one ZIP asset, so Booster cannot tell which to install.',
					'ran-booster'
				);
				break;
			case 'package_header_missing':
				detail = isTheme
					? wp.i18n.__(
							'The release ZIP is missing a required theme header.',
							'ran-booster'
						)
					: wp.i18n.__(
							'The release ZIP is missing a required plugin header.',
							'ran-booster'
						);
				break;
			case 'package_header_invalid':
				detail = isTheme
					? wp.i18n.__(
							'The release ZIP has an invalid theme header.',
							'ran-booster'
						)
					: wp.i18n.__(
							'The release ZIP has an invalid plugin header.',
							'ran-booster'
						);
				break;
			case 'package_header_ambiguous':
				detail = isTheme
					? wp.i18n.__(
							'The release ZIP contains multiple or duplicate theme headers.',
							'ran-booster'
						)
					: wp.i18n.__(
							'The release ZIP contains multiple or duplicate plugin headers.',
							'ran-booster'
						);
				break;
			case 'release_version_mismatch':
				detail = wp.i18n.__(
					'The release ZIP version does not match the release tag.',
					'ran-booster'
				);
				break;
			case 'release_version_invalid':
				detail = wp.i18n.__(
					'The published release tag does not contain a valid package version.',
					'ran-booster'
				);
				break;
			case 'package_update_uri_missing':
				detail = wp.i18n.__(
					'The published ZIP is missing the required Update URI header.',
					'ran-booster'
				);
				break;
			case 'package_update_uri_invalid':
				detail = wp.i18n.__(
					'The published ZIP’s Update URI does not match its configured repository.',
					'ran-booster'
				);
				break;
			case 'package_compatibility_invalid':
				detail = wp.i18n.__(
					'The published release is not compatible with this WordPress site.',
					'ran-booster'
				);
				break;
			case 'package_archive_unreadable':
				detail = wp.i18n.__(
					'The published release archive could not be inspected.',
					'ran-booster'
				);
				break;
			case 'package_archive_size_invalid':
				detail = wp.i18n.__(
					'The downloaded release ZIP size does not match the size reported by the release.',
					'ran-booster'
				);
				break;
			case 'package_archive_too_large':
				detail = wp.i18n.__(
					'The published ZIP exceeds the maximum allowed size.',
					'ran-booster'
				);
				break;
			case 'package_archive_path_unsafe':
				detail = wp.i18n.__(
					'The published ZIP contains an unsafe file path.',
					'ran-booster'
				);
				break;
			case 'package_archive_path_duplicate':
				detail = wp.i18n.__(
					'The published ZIP contains duplicate file paths.',
					'ran-booster'
				);
				break;
			case 'package_archive_root_invalid':
				detail = wp.i18n.__(
					'The published ZIP does not have a single top-level package folder.',
					'ran-booster'
				);
				break;
			case 'package_archive_entry_limit':
				detail = wp.i18n.__(
					'The published ZIP exceeds the maximum allowed number of files.',
					'ran-booster'
				);
				break;
			case 'package_identity_mismatch':
				detail = isTheme
					? wp.i18n.__(
							'The release folder does not match an installable theme layout.',
							'ran-booster'
						)
					: wp.i18n.__(
							'The release folder does not match an installable plugin layout.',
							'ran-booster'
						);
				break;
			case 'release_identity_mismatch':
				detail = wp.i18n.__(
					'The release changed on the Git provider while checking.',
					'ran-booster'
				);
				break;
			default:
				detail = '';
				break;
		}
		if (versionLabel && detail) {
			return wp.i18n.sprintf(
				/* translators: 1: release version such as v0.3.0; 2: specific check failure reason; 3: next-step guidance. */
				wp.i18n.__(
					"Version %1$s didn't pass its checks. %2$s No files were changed. %3$s",
					'ran-booster'
				),
				versionLabel,
				detail,
				nextStep
			);
		}
		if (versionLabel) {
			return wp.i18n.sprintf(
				/* translators: 1: release version such as v0.3.0; 2: next-step guidance. */
				wp.i18n.__(
					"Version %1$s didn't pass its checks. No files were changed. %2$s",
					'ran-booster'
				),
				versionLabel,
				nextStep
			);
		}
		if (detail) {
			return wp.i18n.sprintf(
				/* translators: 1: specific check failure reason; 2: next-step guidance. */
				wp.i18n.__(
					"The selected release didn't pass its checks. %1$s No files were changed. %2$s",
					'ran-booster'
				),
				detail,
				nextStep
			);
		}
		return wp.i18n.sprintf(
			/* translators: %s: next-step guidance. */
			wp.i18n.__(
				"The selected release didn't pass its checks. No files were changed. %s",
				'ran-booster'
			),
			nextStep
		);
	};

	const setStatus = (title, description, options) => {
		const opts = options || {};
		setText(heading, title);
		setText(message, description);
		if (status) {
			status.hidden = opts.hidden === true;
			status.classList?.toggle(
				'screen-reader-text',
				opts.screenReaderOnly === true
			);
		}
		setup.classList.toggle('is-checking', opts.checking === true);
		setup.setAttribute(
			'aria-busy',
			opts.checking === true ? 'true' : 'false'
		);
		setHidden(retry, opts.retry !== true);
		setHidden(switchBranch, opts.switchBranch !== true);
	};

	const toggleSourceChoiceClass = (choice, card, className, force) => {
		if (force === undefined) {
			choice.classList.remove(className);
			if (card !== choice) {
				card.classList?.remove?.(className);
			}
			return;
		}
		choice.classList.toggle(className, force);
		if (card !== choice) {
			card.classList?.toggle?.(className, force);
		}
	};

	const setChoiceState = (state) => {
		const disabled =
			state === 'unsupported' ||
			state === 'subdirectory' ||
			state === 'no_releases';
		toggleSourceChoiceClass(releaseChoice, releaseCard, 'is-checking');
		toggleSourceChoiceClass(releaseChoice, releaseCard, 'is-available');
		toggleSourceChoiceClass(releaseChoice, releaseCard, 'is-unavailable');
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'is-disabled',
			disabled
		);
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'is-checking',
			state === 'checking'
		);
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'ran-booster-enhanced-mutation__submitter--busy',
			state === 'checking'
		);
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'ran-booster-update-is-active',
			state === 'checking'
		);
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'is-available',
			state === 'available'
		);
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'is-unavailable',
			state === 'unavailable' ||
				state === 'no_releases' ||
				state === 'unsupported' ||
				state === 'subdirectory'
		);
		releaseChoice.disabled = false;
		if (disabled) {
			releaseChoice.setAttribute('aria-disabled', 'true');
		} else {
			releaseChoice.removeAttribute?.('aria-disabled');
		}
		releaseChoice.setAttribute(
			'aria-busy',
			state === 'checking' ? 'true' : 'false'
		);
		syncReleaseCardAccessibility();
	};

	const selectSourceCard = (targetSource, moveFocus = false) => {
		const target =
			targetSource === 'release_asset' ? releaseChoice : branchChoice;
		if (
			!target ||
			target.getAttribute('aria-pressed') === 'true' ||
			target.getAttribute('aria-disabled') === 'true'
		) {
			return;
		}
		programmaticSourceSwitch = true;
		try {
			if (moveFocus) {
				target.focus?.();
			}
			target.click?.();
		} finally {
			programmaticSourceSwitch = false;
		}
	};

	const showWaitingForRepository = () => {
		selectedRelease = null;
		userSelectedReleaseId = '';
		loadedCandidates = [];
		loadedCandidatesKey = '';
		loadedRepositoryKey = '';
		releaseSelected = false;
		userSelectedSource = false;
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseSelectBusy(false);
		toggleSourceChoiceClass(releaseChoice, releaseCard, 'is-selected');
		releaseChoice.setAttribute('aria-pressed', 'false');
		toggleSourceChoiceClass(branchChoice, branchCard, 'is-selected');
		branchChoice.setAttribute('aria-pressed', 'false');
		setChoiceState('waiting');
		setReleaseCardVisual({ description: staticDescription });
		syncBranchCardMeta();
		setStatus(
			wp.i18n.__('Published releases', 'ran-booster'),
			wp.i18n.__(
				'Choose a repository above to load eligible published releases.',
				'ran-booster'
			),
			{ hidden: true }
		);
		setHidden(candidates, true);
		if (releaseSelect) {
			releaseSelect.replaceChildren();
		}
		setReleaseInstallBlocked(false);
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
	};

	const showUnsupportedProvider = () => {
		selectedRelease = null;
		userSelectedReleaseId = '';
		loadedCandidates = [];
		loadedCandidatesKey = '';
		loadedRepositoryKey = '';
		releaseSelected = false;
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseSelectBusy(false);
		const reason = wp.i18n.__(
			'Not available for this Git provider.',
			'ran-booster'
		);
		setChoiceState('unsupported');
		setReleaseCardVisual({ description: reason });
		setStatus(
			wp.i18n.__('Published releases are unavailable', 'ran-booster'),
			wp.i18n.__(
				'This Git provider does not expose the complete published-release capability. Use Branch tracking for this repository.',
				'ran-booster'
			),
			{ hidden: true }
		);
		setHidden(candidates, true);
		if (releaseSelect) {
			releaseSelect.replaceChildren();
		}
		setReleaseInstallBlocked(false);
		updateAdvancedSummary();
		syncSelectionBadges();
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
	};

	const showSubdirectoryUnsupported = () => {
		selectedRelease = null;
		userSelectedReleaseId = '';
		loadedCandidates = [];
		loadedCandidatesKey = '';
		loadedRepositoryKey = '';
		releaseSelected = false;
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseSelectBusy(false);
		const reason = wp.i18n.__(
			'Requires the repository root.',
			'ran-booster'
		);
		setChoiceState('subdirectory');
		setReleaseCardVisual({ description: reason });
		setStatus(
			wp.i18n.__('Published releases are unavailable', 'ran-booster'),
			wp.i18n.__(
				'Published releases require the repository root. Branch supports the configured subdirectory.',
				'ran-booster'
			),
			{ hidden: true }
		);
		setHidden(candidates, true);
		if (releaseSelect) {
			releaseSelect.replaceChildren();
		}
		setReleaseInstallBlocked(false);
		updateAdvancedSummary();
		syncSelectionBadges();
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
	};

	const forceBranchForUnsupportedProvider = (moveFocus = true) => {
		const releaseWasSelected =
			releaseChoice.getAttribute('aria-pressed') === 'true' ||
			releaseSelected;
		const branchAlreadySelected =
			branchChoice.getAttribute('aria-pressed') === 'true';
		showUnsupportedProvider();
		if (releaseWasSelected || !branchAlreadySelected) {
			selectSourceCard('branch', moveFocus);
		}
	};

	const forceBranchForSubdirectory = (moveFocus = true) => {
		const releaseWasSelected =
			releaseChoice.getAttribute('aria-pressed') === 'true' ||
			releaseSelected;
		const branchAlreadySelected =
			branchChoice.getAttribute('aria-pressed') === 'true';
		showSubdirectoryUnsupported();
		if (releaseWasSelected || !branchAlreadySelected) {
			selectSourceCard('branch', moveFocus);
		}
	};

	const setChecking = (checking, phase = 'discover') => {
		if (checking) {
			setChoiceState('checking');
			const inspecting = phase === 'inspect';
			if (!inspecting) {
				setReleaseCardVisual({
					description: staticDescription,
					meta: wp.i18n.__('Checking releases…', 'ran-booster'),
				});
			}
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
				{ checking: true, screenReaderOnly: true, hidden: false }
			);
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

	const showUnavailable = (
		code,
		hint = null,
		rateLimit = null,
		options,
		providerFailure = ''
	) => {
		const opts = options || {};
		if (code === 'unsupported_provider') {
			forceBranchForUnsupportedProvider(false);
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
		const providerFailureText = providerFailureMessage(providerFailure);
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
		} else if (providerFailureText) {
			statusMessage = providerFailureText;
		}
		selectedRelease = null;
		userSelectedReleaseId = '';
		loadedCandidates = [];
		loadedCandidatesKey = '';
		loadedRepositoryKey = '';
		setReleaseSelectBusy(false);
		if (releaseSelect) {
			releaseSelect.replaceChildren();
		}
		setHidden(candidates, true);
		if (noRelease) {
			const typeWord =
				config.type === 'theme'
					? wp.i18n.__('theme', 'ran-booster')
					: wp.i18n.__('plugin', 'ran-booster');
			const noReleaseDescription = isConnecting()
				? wp.i18n.sprintf(
						/* translators: %s: plugin or theme. */
						wp.i18n.__(
							"No releases published yet. Connect on Branch; this %s's settings will show how to set up releases.",
							'ran-booster'
						),
						typeWord
					)
				: wp.i18n.sprintf(
						/* translators: %s: plugin or theme. */
						wp.i18n.__(
							"No releases published yet. Install on Branch; this %s's settings will show how to set up releases.",
							'ran-booster'
						),
						typeWord
					);
			setChoiceState('no_releases');
			setReleaseCardVisual({
				description: noReleaseDescription,
				badge: wp.i18n.__('No releases', 'ran-booster'),
				badgeIntent: 'none',
			});
			setStatus(statusHeading, statusMessage, {
				retry: false,
				switchBranch: true,
				hidden: !releaseSelected,
			});
			setReleaseInstallBlocked(true);
			if (
				opts.autoSelect ||
				releaseSelected ||
				branchChoice.getAttribute('aria-pressed') !== 'true'
			) {
				selectSourceCard('branch', false);
			}
			syncSelectionBadges();
			return;
		}
		setChoiceState('unavailable');
		setReleaseCardVisual({ description: staticDescription });
		setStatus(statusHeading, statusMessage, {
			retry: true,
			switchBranch: true,
			hidden: false,
		});
		appendLookupHint(message, hint);
		setReleaseInstallBlocked(releaseSelected);
		syncSelectionBadges();
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
	};

	const showCandidateUnavailable = (code, data = null) => {
		const reason =
			typeof data?.rejection_reason === 'string'
				? data.rejection_reason
				: '';
		if (code === 'release_invalid') {
			const typeMismatch = reason === 'package_type_mismatch';
			let errorText = releaseFieldErrorMessage(reason);
			revealReleaseAdvancedDisclosure();
			setHidden(candidates, false);
			if (releaseFieldErrorText) {
				releaseFieldErrorText.textContent = errorText;
				if (typeMismatch) {
					errorText += appendOtherTypeInstallLink(
						releaseFieldErrorText
					);
				}
			}
			setHidden(releaseFieldError, false);
			// The line names the remedy; Use Branch instead would contradict it.
			setHidden(releaseFieldActions, isBranchPaused() || typeMismatch);
			if (releaseSelect) {
				releaseSelect.setAttribute?.('aria-invalid', 'true');
				if (releaseFieldError?.id) {
					const ids = (
						releaseSelect.getAttribute?.('aria-describedby') || ''
					)
						.split(/\s+/)
						.filter(Boolean);
					if (!ids.includes(releaseFieldError.id)) {
						ids.unshift(releaseFieldError.id);
						releaseSelect.setAttribute?.(
							'aria-describedby',
							ids.join(' ')
						);
					}
				}
				releaseSelect.focus?.();
			}
			window.ranBoosterAnnounce?.(errorText, 'assertive');
			return;
		}

		let noticeText = wp.i18n.__(
			'The selected release could not be checked. Try again or choose another release.',
			'ran-booster'
		);
		const providerFailureText = providerFailureMessage(
			data?.provider_failure
		);
		if (data?.rate_limit && typeof data.rate_limit === 'object') {
			noticeText = rateLimitMessage(data.rate_limit);
		} else if (providerFailureText) {
			noticeText = providerFailureText;
		} else if (code === 'source_paused') {
			noticeText = wp.i18n.__(
				'Release installs are paused by a site setting.',
				'ran-booster'
			);
		} else if (code === 'connect_ineligible') {
			noticeText =
				config.type === 'theme'
					? wp.i18n.__(
							"This theme can't be connected to this release. No files were changed. Refresh the page and try again.",
							'ran-booster'
						)
					: wp.i18n.__(
							"This plugin can't be connected to this release. No files were changed. Refresh the page and try again.",
							'ran-booster'
						);
		} else if (code === 'package_already_exists') {
			noticeText = wp.i18n.__(
				'This package is already managed by Booster. No files were changed.',
				'ran-booster'
			);
		} else if (code === 'working_copy_policy_required') {
			noticeText = wp.i18n.__(
				'A working copy connects with Updates set to Disabled. No files were changed.',
				'ran-booster'
			);
		}
		showInstallErrorNotice(noticeText, data?.lookup_hint);
	};

	const formatCandidateOptionLabel = (
		candidate,
		latestStable,
		latestPrerelease
	) => {
		let choiceName = '';
		if (candidate === latestStable) {
			choiceName = wp.i18n.__('Latest stable', 'ran-booster');
		} else if (candidate === latestPrerelease) {
			choiceName = wp.i18n.__('Latest pre-release', 'ran-booster');
		} else if (candidate.prerelease) {
			choiceName = wp.i18n.__('Pre-release', 'ran-booster');
		}
		const tag =
			candidate.tag?.replace(/^v/i, '') === candidate.version
				? ''
				: candidate.tag;
		return [candidate.version, tag, choiceName].filter(Boolean).join(' · ');
	};

	const showCandidates = (data, options) => {
		const opts = options || {};
		const releases = Array.isArray(data.candidates)
			? data.candidates.slice(0, 8)
			: [];
		if (!releaseSelect || releases.length === 0) {
			showUnavailable('no_releases', null, null, opts);
			return;
		}
		loadedCandidates = releases;
		loadedCandidatesKey = currentCandidatesKey();
		loadedRepositoryKey = currentRepositoryKey();
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseSelectBusy(false);
		releaseSelect.replaceChildren();
		const latestStable =
			releases.find((candidate) => !candidate.prerelease) || null;
		const latestPrerelease =
			releases.find((candidate) => Boolean(candidate.prerelease)) || null;
		releases.forEach((candidate) => {
			const option = document.createElement('option');
			option.value = String(candidate.release_id);
			option.textContent = formatCandidateOptionLabel(
				candidate,
				latestStable,
				latestPrerelease
			);
			releaseSelect.append(option);
		});
		const preserved = userSelectedReleaseId
			? releases.find(
					(candidate) =>
						String(candidate.release_id) === userSelectedReleaseId
				) || null
			: null;
		if (!preserved) {
			userSelectedReleaseId = '';
		}
		const preferred = preserved || releases[0];
		releaseSelect.value = String(preferred.release_id);
		selectedRelease = {
			id: preferred.release_id,
			tag: preferred.tag,
			version: preferred.version,
			channel: releaseChannel(),
			artifactIdentity:
				typeof preferred.artifact_identity === 'string'
					? preferred.artifact_identity
					: '',
			artifactSha256:
				typeof preferred.artifact_sha256 === 'string'
					? preferred.artifact_sha256
					: '',
			listingProof:
				typeof preferred.listing_proof === 'string'
					? preferred.listing_proof
					: '',
			publicationImmutable:
				typeof preferred.publication_immutable === 'boolean'
					? preferred.publication_immutable
					: null,
			provenanceVerified:
				typeof preferred.provenance_verified === 'boolean'
					? preferred.provenance_verified
					: null,
		};
		setChoiceState('available');
		const willAutoSelectRelease = opts.autoSelect && !userSelectedSource;
		const willBeSelected = releaseSelected || willAutoSelectRelease;
		setReleaseCardVisual({
			description: releaseCardSubtitle(preferred.version),
			badge: willBeSelected
				? wp.i18n.__('Selected', 'ran-booster')
				: wp.i18n.__('Available', 'ran-booster'),
			badgeIntent: willBeSelected ? 'informational' : 'stable',
		});
		setStatus(
			wp.i18n.__('Releases loaded', 'ran-booster'),
			wp.i18n.sprintf(
				/* translators: %d: number of eligible releases. */
				wp.i18n._n(
					'%d eligible release available.',
					'%d eligible releases available.',
					releases.length,
					'ran-booster'
				),
				releases.length
			),
			{ screenReaderOnly: true, hidden: false }
		);
		setHidden(candidates, false);
		setReleaseInstallBlocked(false);
		if (willAutoSelectRelease) {
			selectSourceCard('release_asset', false);
		}
		syncSelectionBadges();
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
		emitInstallSummarySync();
	};

	const listCandidates = async (options) => {
		const opts = options || {};
		if (hasSubdirectory()) {
			forceBranchForSubdirectory(false);
			return;
		}
		if (!providerSupported()) {
			forceBranchForUnsupportedProvider(false);
			return;
		}
		const repository = form.querySelector(
			'[name="ran_booster[repository]"]'
		);
		if (!repository || !repository.value.trim() || !isRepositoryFound()) {
			showWaitingForRepository();
			return;
		}
		const sequence = ++requestSequence;
		if (candidates && !candidates.hidden) {
			clearReleaseFieldError();
			setReleaseSelectBusy(true);
		}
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
				showCandidates(response.data, opts);
			} else {
				showUnavailable(
					response.code,
					response.data?.lookup_hint,
					response.data?.rate_limit,
					opts,
					response.data?.provider_failure
				);
			}
		} catch {
			if (sequence === requestSequence) {
				setChecking(false);
				showUnavailable('unable_to_check', null, null, opts);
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
			showInstallErrorNotice(
				wp.i18n.__(
					'The selected release could not be verified. Try again.',
					'ran-booster'
				)
			);
			return false;
		}
		selectedRelease.fingerprint = data.fingerprint;
		selectedRelease.installNonce = data.install_nonce;
		selectedRelease.workingCopy = data.working_copy === true;
		selectedRelease.isOlder = data.is_older === true;
		selectedRelease.installedVersion =
			typeof data.installed_version === 'string'
				? data.installed_version
				: '';
		return true;
	};

	const chooseRelease = () => {
		if (releaseChoice.getAttribute('aria-disabled') === 'true') {
			return;
		}
		if (!programmaticSourceSwitch) {
			userSelectedSource = true;
		}
		releaseSelected = true;
		clearInstallErrorNotice();
		updateAdvancedSummary();
		syncSelectionBadges();
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
		if (
			loadedCandidates.length > 0 &&
			loadedCandidatesKey === currentCandidatesKey()
		) {
			setReleaseSelectBusy(false);
			setHidden(candidates, false);
			setReleaseInstallBlocked(!selectedRelease);
			emitInstallSummarySync();
			return;
		}
		listCandidates({ autoSelect: false });
	};

	const chooseBranch = () => {
		if (!programmaticSourceSwitch) {
			userSelectedSource = true;
		}
		releaseSelected = false;
		requestSequence += 1;
		if (typeof handoffTimer === 'function') {
			handoffTimer();
		}
		if (installInFlight) {
			activeInspectBusy?.restore();
			activeInspectBusy = null;
			installInFlight = false;
		}
		setReleaseSelectBusy(false);
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseInstallBlocked(false);
		updateAdvancedSummary();
		syncSelectionBadges();
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
	};

	const installRelease = (
		event,
		installAnother = false,
		connectOptions = null,
		oneShotOptions = null
	) => {
		event?.preventDefault?.();
		const oneShotNonce =
			!connectOptions?.connect &&
			typeof oneShotOptions?.oneShotNonce === 'string' &&
			oneShotOptions.oneShotNonce !== ''
				? oneShotOptions.oneShotNonce
				: '';
		const releaseValid = oneShotNonce
			? Boolean(selectedRelease?.id && selectedRelease?.tag)
			: Boolean(
					selectedRelease &&
					validFingerprint(selectedRelease.fingerprint)
				);
		if (!releaseValid) {
			oneShotOptions?.onRestore?.();
			showInstallErrorNotice(
				wp.i18n.__(
					'The selected release could not be verified. Try again.',
					'ran-booster'
				)
			);
			return;
		}
		if (
			typeof install === 'undefined' ||
			!install ||
			install.disabled ||
			typeof form.requestSubmit !== 'function'
		) {
			oneShotOptions?.onRestore?.();
			return;
		}
		const expectedArtifactIdentity =
			oneShotNonce && typeof selectedRelease.artifactIdentity === 'string'
				? selectedRelease.artifactIdentity
				: '';
		const expectedArtifactSha256 =
			oneShotNonce && typeof selectedRelease.artifactSha256 === 'string'
				? selectedRelease.artifactSha256
				: '';
		const listingProof =
			oneShotNonce && typeof selectedRelease.listingProof === 'string'
				? selectedRelease.listingProof
				: '';
		const values = {
			release_id: selectedRelease.id,
			release_tag: selectedRelease.tag,
			release_fingerprint: oneShotNonce
				? ''
				: selectedRelease.fingerprint,
			release_artifact_identity: expectedArtifactIdentity,
			release_artifact_sha256: expectedArtifactSha256,
			release_listing_proof: listingProof,
			ran_booster_release_install_nonce: oneShotNonce
				? oneShotNonce
				: selectedRelease.installNonce,
			release_channel: selectedRelease.channel,
			ran_booster_release_install_another:
				!connectOptions?.connect && installAnother ? '1' : '',
		};
		const ownerDocument =
			form.ownerDocument ||
			(typeof document !== 'undefined' ? document : null);
		const injectedArtifactFields = [];
		for (const [name, value] of Object.entries(values)) {
			const field = form.elements.namedItem(name);
			if (!field) {
				if (
					(name === 'release_artifact_identity' ||
						name === 'release_artifact_sha256' ||
						name === 'release_listing_proof') &&
					value !== '' &&
					ownerDocument &&
					typeof form.appendChild === 'function'
				) {
					const injected = ownerDocument.createElement('input');
					injected.type = 'hidden';
					injected.name = name;
					injected.value = String(value);
					form.appendChild(injected);
					injectedArtifactFields.push(injected);
				}
				continue;
			}
			if (field.type === 'checkbox') {
				field.checked = String(value) === 'prerelease';
			} else {
				field.value = String(value);
			}
		}
		const modeField = oneShotNonce
			? form.querySelector?.(
					'input[name="ran_booster_release_install_mode"]'
				) ||
				form.elements?.namedItem?.('ran_booster_release_install_mode')
			: form.querySelector?.(
					'input[name="ran_booster_release_install_mode"]'
				) || null;
		const modeFieldPreviousValue = modeField ? modeField.value : null;
		let injectedInstallMode = null;
		if (oneShotNonce) {
			if (modeField) {
				modeField.value = 'one_shot';
			} else if (
				ownerDocument &&
				typeof form.appendChild === 'function'
			) {
				injectedInstallMode = ownerDocument.createElement('input');
				injectedInstallMode.type = 'hidden';
				injectedInstallMode.name = 'ran_booster_release_install_mode';
				injectedInstallMode.value = 'one_shot';
				form.appendChild(injectedInstallMode);
			}
		} else if (modeField) {
			modeField.value = '';
		}
		const confirmReplaceCheckbox = form.querySelector?.(
			'input[name="ran_booster[confirm_replace]"]'
		);
		const confirmReplaceWasChecked =
			confirmReplaceCheckbox?.checked === true;
		let injectedConfirmReplace = null;
		let injectedConfirmOlder = null;
		if (connectOptions?.connect) {
			if (connectOptions.confirmReplace) {
				if (confirmReplaceCheckbox) {
					confirmReplaceCheckbox.checked = true;
				} else if (ownerDocument) {
					injectedConfirmReplace =
						ownerDocument.createElement('input');
					injectedConfirmReplace.type = 'hidden';
					injectedConfirmReplace.name =
						'ran_booster[confirm_replace]';
					injectedConfirmReplace.value = '1';
					form.appendChild(injectedConfirmReplace);
				}
			} else if (confirmReplaceCheckbox) {
				confirmReplaceCheckbox.checked = false;
			}
			if (connectOptions.confirmOlder && ownerDocument) {
				injectedConfirmOlder = ownerDocument.createElement('input');
				injectedConfirmOlder.type = 'hidden';
				injectedConfirmOlder.name = 'ran_booster[confirm_older]';
				injectedConfirmOlder.value = '1';
				form.appendChild(injectedConfirmOlder);
			}
		}
		const branchAction = form.elements.namedItem('ran_booster[action]');
		const branchActionWasDisabled = branchAction?.disabled === true;
		const createPostUrl = form.getAttribute('hx-post');
		const ownerWindow =
			ownerDocument?.defaultView ||
			(typeof window !== 'undefined' ? window : null);
		let restored = false;
		const clearTransientFields = () => {
			for (const name of [
				'ran_booster_release_install_nonce',
				'release_fingerprint',
				'release_artifact_identity',
				'release_artifact_sha256',
				'release_listing_proof',
				'ran_booster_release_install_another',
			]) {
				const field = form.elements.namedItem(name);
				if (field && 'value' in field) {
					field.value = '';
				}
			}
		};
		const restoreForm = () => {
			if (restored) {
				return;
			}
			restored = true;
			submittingProspectiveInstall = false;
			if (typeof handoffSubmitPending !== 'undefined') {
				handoffSubmitPending = false;
			}
			if (
				typeof activeInstallRestore !== 'undefined' &&
				activeInstallRestore === restoreForm
			) {
				activeInstallRestore = null;
			}
			if (createPostUrl === null) {
				form.removeAttribute('hx-post');
			} else {
				form.setAttribute('hx-post', createPostUrl);
			}
			if (branchAction && 'disabled' in branchAction) {
				branchAction.disabled = branchActionWasDisabled;
			}
			if (modeField && modeFieldPreviousValue !== null) {
				modeField.value = modeFieldPreviousValue;
			}
			injectedInstallMode?.remove?.();
			injectedArtifactFields.forEach((field) => {
				field?.remove?.();
			});
			if (oneShotNonce) {
				clearTransientFields();
			}
			if (confirmReplaceCheckbox) {
				confirmReplaceCheckbox.checked = confirmReplaceWasChecked;
			}
			injectedConfirmReplace?.remove?.();
			injectedConfirmOlder?.remove?.();
			oneShotOptions?.onRestore?.();
			form.removeEventListener?.('htmx:afterRequest', restoreForm);
			form.removeEventListener?.('htmx:sendAbort', restoreForm);
			form.removeEventListener?.('htmx:beforeRequest', restoreOnCancel);
			if (typeof ownerDocument?.removeEventListener === 'function') {
				ownerDocument.removeEventListener(
					'htmx:beforeRequest',
					restoreOnCancel
				);
			}
			if (typeof ownerWindow?.removeEventListener === 'function') {
				ownerWindow.removeEventListener('pageshow', restoreOnPageShow);
			}
		};
		function restoreOnPageShow(pageShowEvent) {
			if (!pageShowEvent?.persisted) {
				return;
			}
			if (typeof installInspectSequence !== 'undefined') {
				installInspectSequence += 1;
			}
			restoreForm();
			clearTransientFields();
			if (
				typeof setReleaseInstallBlocked === 'function' &&
				typeof releaseSelected !== 'undefined'
			) {
				setReleaseInstallBlocked(releaseSelected && !selectedRelease);
			}
		}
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
		if (typeof ownerWindow?.addEventListener === 'function') {
			ownerWindow.addEventListener('pageshow', restoreOnPageShow);
		}
		if (typeof activeInstallRestore !== 'undefined') {
			activeInstallRestore = restoreForm;
		}
		submittingProspectiveInstall = true;
		if (typeof handoffSubmitPending !== 'undefined') {
			handoffSubmitPending = true;
		}
		let handoffEvent = null;
		let handoffHtmxStarted = false;
		const trackHandoffSubmit = (submitEvent) => {
			handoffEvent = submitEvent;
		};
		const trackHandoffBeforeSend = (sendEvent) => {
			const target = sendEvent?.detail?.elt || sendEvent?.target;
			if (target === form) {
				handoffHtmxStarted = true;
			}
		};
		form.addEventListener?.('submit', trackHandoffSubmit);
		form.addEventListener?.('htmx:beforeSend', trackHandoffBeforeSend);
		try {
			form.requestSubmit(install);
		} catch (error) {
			restoreForm();
			throw error;
		} finally {
			form.removeEventListener?.('submit', trackHandoffSubmit);
			form.removeEventListener?.(
				'htmx:beforeSend',
				trackHandoffBeforeSend
			);
			if (typeof handoffSubmitPending !== 'undefined') {
				handoffSubmitPending = false;
			}
		}
		if (
			!handoffHtmxStarted &&
			(!handoffEvent || handoffEvent.defaultPrevented)
		) {
			restoreForm();
		}
	};

	const setInstallSubmitBusy = (submitter, labelText) => {
		const buttons = Array.from(
			installActions?.querySelectorAll?.('button[type="submit"]') || []
		);
		const saved = buttons.map((button) => ({
			button,
			disabled: button.disabled,
			text: button.textContent,
		}));
		buttons.forEach((button) => {
			button.disabled = true;
			if (button === submitter) {
				button.textContent = labelText;
				button.setAttribute('aria-busy', 'true');
				button.classList?.add(
					'ran-booster-enhanced-mutation__submitter--busy',
					'ran-booster-update-is-active'
				);
			}
		});
		const busyStatus = form.querySelector(
			'[data-ran-booster-submit-busy-status]'
		);
		if (busyStatus) {
			busyStatus.textContent = labelText;
		}
		window.ranBoosterAnnounce?.(labelText, 'polite');
		return {
			updateLabel(nextLabel) {
				if (submitter) {
					submitter.textContent = nextLabel;
				}
				if (busyStatus) {
					busyStatus.textContent = nextLabel;
				}
				window.ranBoosterAnnounce?.(nextLabel, 'polite');
			},
			restore() {
				saved.forEach(({ button, disabled, text }) => {
					button.textContent = text;
					button.disabled = disabled;
					button.removeAttribute?.('aria-busy');
					button.classList?.remove(
						'ran-booster-enhanced-mutation__submitter--busy',
						'ran-booster-update-is-active'
					);
				});
				if (busyStatus) {
					busyStatus.textContent = '';
				}
			},
		};
	};

	const openConnectReleaseDialog = (submitter, options) => {
		const doc = form.ownerDocument || document;
		const isTheme = config.type === 'theme';
		const typeWord = isTheme
			? wp.i18n.__('theme', 'ran-booster')
			: wp.i18n.__('plugin', 'ran-booster');
		const packageName = connectPackageName();
		const providerSelect = form.querySelector?.(
			'.ran-booster-provider-input'
		);
		const providerOption =
			providerSelect?.selectedOptions?.[0] ||
			providerSelect?.options?.[providerSelect.selectedIndex] ||
			Array.from(providerSelect?.children || []).find(
				(child) => child?.value === providerSelect?.value
			) ||
			null;
		const providerLabel =
			(
				providerOption?.getAttribute?.('data-label') ||
				providerOption?.textContent ||
				''
			).trim() || wp.i18n.__('the Git provider', 'ran-booster');
		const cleanVersion = String(selectedRelease?.version || '')
			.trim()
			.replace(/^[vV]+/, '');
		const versionLabel = cleanVersion
			? `v${cleanVersion}`
			: String(selectedRelease?.tag || '').trim();
		const workingCopy = options.workingCopy === true;
		const isOlder = !workingCopy && options.isOlder === true;
		const marker = connectWorkingCopyMarker() || '.git';
		let title = wp.i18n.__('Connect installed plugin', 'ran-booster');
		if (workingCopy) {
			title = wp.i18n.sprintf(
				/* translators: %s: plugin or theme name. */
				wp.i18n.__('Connect %s without changing files?', 'ran-booster'),
				packageName
			);
		} else if (isTheme) {
			title = wp.i18n.__('Connect installed theme', 'ran-booster');
		}
		const subheading = workingCopy
			? ''
			: wp.i18n.sprintf(
					/* translators: %s: plugin or theme name. */
					wp.i18n.__('Replace the files of %s?', 'ran-booster'),
					packageName
				);
		let summaryText = '';
		if (workingCopy) {
			summaryText = wp.i18n.sprintf(
				/* translators: 1: plugin or theme, 2: version-control marker such as .git, 3: release version such as v1.2.3. */
				wp.i18n.__(
					'This %1$s is a working copy (%2$s). Booster will connect it to release %3$s with Updates set to Disabled. No files will be changed.',
					'ran-booster'
				),
				typeWord,
				marker,
				versionLabel
			);
		} else if (isTheme) {
			summaryText = wp.i18n.sprintf(
				/* translators: 1: Git provider label, 2: release version such as v1.2.3. */
				wp.i18n.__(
					'When connecting an already installed theme, Booster downloads and replaces its files from %1$s (release %2$s). Any file changes you have made locally will be lost.',
					'ran-booster'
				),
				providerLabel,
				versionLabel
			);
		} else {
			summaryText = wp.i18n.sprintf(
				/* translators: 1: Git provider label, 2: release version such as v1.2.3. */
				wp.i18n.__(
					'When connecting an already installed plugin, Booster downloads and replaces its files from %1$s (release %2$s). Any file changes you have made locally will be lost.',
					'ran-booster'
				),
				providerLabel,
				versionLabel
			);
		}
		const consents = workingCopy
			? [
					{
						attribute: 'data-ran-booster-connect-release-consent',
						value: 'working',
						label: wp.i18n.__(
							"I understand Booster will connect this working copy with Updates set to Disabled and won't change its files.",
							'ran-booster'
						),
					},
				]
			: [
					{
						attribute: 'data-ran-booster-connect-release-consent',
						value: 'replace',
						label: wp.i18n.__(
							'I understand this will replace the installed files.',
							'ran-booster'
						),
					},
				];
		if (isOlder) {
			consents.push({
				attribute: 'data-ran-booster-connect-release-consent',
				value: 'older',
				label: wp.i18n.__(
					'I have a database backup. Install the older release.',
					'ran-booster'
				),
			});
		}

		let confirmLabel = wp.i18n.__(
			'Replace files and connect',
			'ran-booster'
		);
		if (workingCopy) {
			confirmLabel = isTheme
				? wp.i18n.__('Connect theme', 'ran-booster')
				: wp.i18n.__('Connect plugin', 'ran-booster');
		}

		const proceed = () => {
			const busy = setInstallSubmitBusy(
				submitter,
				wp.i18n.__('Connecting…', 'ran-booster')
			);
			activeInspectBusy = busy;
			const restoreBusy = () => {
				if (activeInspectBusy === busy) {
					busy.restore();
					activeInspectBusy = null;
				}
			};
			try {
				installRelease(
					null,
					false,
					{
						connect: true,
						workingCopy,
						confirmReplace: !workingCopy,
						confirmOlder: isOlder,
					},
					{ onRestore: restoreBusy }
				);
			} catch (error) {
				restoreBusy();
				throw error;
			}
		};

		if (typeof window.ranBoosterOpenDialog?.consent === 'function') {
			const extraNodes = [];
			if (workingCopy && connectDocsUrl) {
				const docsParagraph = doc.createElement('p');
				const docsLink = doc.createElement('a');
				docsLink.href = connectDocsUrl;
				docsLink.textContent = wp.i18n.__(
					'Learn about connecting working copies',
					'ran-booster'
				);
				docsParagraph.appendChild(docsLink);
				extraNodes.push(docsParagraph);
			}

			if (isOlder) {
				const olderText = wp.i18n.__(
					"This release is older than what's installed. Connecting replaces the code but cannot roll back database changes. Have a recent database backup ready.",
					'ran-booster'
				);
				if (typeof window.ranBoosterNotice?.create === 'function') {
					const notice = window.ranBoosterNotice.create('warning');
					const p = doc.createElement('p');
					p.textContent = olderText;
					notice.content.replaceChildren(p);
					extraNodes.push(notice.host);
				} else {
					const p = doc.createElement('p');
					p.textContent = olderText;
					extraNodes.push(p);
				}
			}

			const handle = window.ranBoosterOpenDialog.consent(
				submitter || form,
				{
					form,
					document: doc,
					hostAttribute:
						'data-ran-booster-connect-release-dialog-host',
					className:
						'ran-booster-connect-release-confirmation-dialog',
					title,
					description: subheading,
					summaryText,
					extraNodes,
					consents,
					cancelLabel: wp.i18n.__('Cancel', 'ran-booster'),
					confirmLabel,
					confirmAttribute:
						'data-ran-booster-connect-release-confirm',
					onConfirm: proceed,
					onCancel() {
						submitter?.focus?.();
					},
				}
			);
			if (handle) {
				return;
			}
		}

		if (isOlder) {
			showInstallErrorNotice(
				wp.i18n.__(
					"This release is older than what's installed. Connecting replaces the code but cannot roll back database changes. Have a recent database backup ready. No files were changed.",
					'ran-booster'
				)
			);
			return;
		}
		showInstallErrorNotice(
			wp.i18n.__(
				'The confirmation dialog could not be opened. Reload the page and try again. No files were changed.',
				'ran-booster'
			)
		);
	};

	const inspectAndInstallRelease = async (event) => {
		if (
			typeof handoffSubmitPending !== 'undefined' &&
			handoffSubmitPending &&
			typeof install !== 'undefined' &&
			event.submitter === install
		) {
			return;
		}
		if (installInFlight || submittingProspectiveInstall) {
			event.preventDefault();
			event.stopImmediatePropagation?.();
			return;
		}
		if (!releaseSelected) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation?.();
		if (!selectedRelease) {
			showInstallErrorNotice(
				wp.i18n.__('Choose a release before installing.', 'ran-booster')
			);
			return;
		}
		const submitter =
			event.submitter ||
			lastClickedInstallButton ||
			installActions?.querySelector?.('button[type="submit"]') ||
			null;
		const connecting = isConnecting();
		const installAnother =
			!connecting &&
			submitter?.getAttribute?.('name') ===
				'ran_booster[install_another]' &&
			submitter?.value === '1';
		installInFlight = true;
		clearReleaseFieldError();
		clearInstallErrorNotice();
		const oneShotNonce =
			!connecting && typeof oneShotInstallNonce === 'function'
				? oneShotInstallNonce()
				: '';
		if (oneShotNonce) {
			const busy = setInstallSubmitBusy(
				submitter,
				wp.i18n.__('Installing…', 'ran-booster')
			);
			activeInspectBusy = busy;
			const restoreBusy = () => {
				if (activeInspectBusy === busy) {
					busy.restore();
					activeInspectBusy = null;
				}
			};
			const sequence = ++requestSequence;
			const inspectSequence =
				typeof installInspectSequence !== 'undefined'
					? ++installInspectSequence
					: 0;
			// Yield to a browser macrotask so trusted submit dispatch finishes
			// and clears `firing submission events` before requestSubmit().
			await new Promise((resolve) => {
				let settled = false;
				let cancelHandoff = null;
				const finish = () => {
					if (settled) {
						return;
					}
					settled = true;
					if (
						typeof handoffTimer !== 'undefined' &&
						handoffTimer === cancelHandoff
					) {
						handoffTimer = null;
					}
					resolve();
				};
				const hasWindowTimers =
					typeof window !== 'undefined' &&
					typeof window.setTimeout === 'function' &&
					typeof window.clearTimeout === 'function';
				const timerId = hasWindowTimers
					? window.setTimeout(finish, 0)
					: setTimeout(finish, 0);
				cancelHandoff = () => {
					if (hasWindowTimers) {
						window.clearTimeout(timerId);
					} else {
						clearTimeout(timerId);
					}
					finish();
				};
				if (typeof handoffTimer !== 'undefined') {
					handoffTimer = cancelHandoff;
				}
			});
			if (
				form.isConnected === false ||
				!releaseSelected ||
				sequence !== requestSequence ||
				(typeof installInspectSequence !== 'undefined' &&
					inspectSequence !== installInspectSequence) ||
				activeInspectBusy !== busy
			) {
				if (activeInspectBusy === busy) {
					restoreBusy();
					installInFlight = false;
				}
				return;
			}
			installInFlight = false;
			try {
				installRelease(null, installAnother, null, {
					oneShotNonce,
					onRestore: restoreBusy,
				});
			} catch (error) {
				restoreBusy();
				throw error;
			}
			return;
		}
		const busy = setInstallSubmitBusy(
			submitter,
			wp.i18n.__('Checking release…', 'ran-booster')
		);
		activeInspectBusy = busy;
		const sequence = ++requestSequence;
		const inspectSequence =
			typeof installInspectSequence !== 'undefined'
				? ++installInspectSequence
				: 0;
		try {
			const response = await request('inspect', {
				release_id: selectedRelease.id,
				release_tag: selectedRelease.tag,
			});
			if (
				sequence !== requestSequence ||
				(typeof installInspectSequence !== 'undefined' &&
					inspectSequence !== installInspectSequence)
			) {
				if (activeInspectBusy === busy) {
					busy.restore();
					activeInspectBusy = null;
					installInFlight = false;
				}
				return;
			}
			if (
				response.successful &&
				response.code === 'release_ready' &&
				showReady(response.data)
			) {
				if (connecting) {
					busy.restore();
					activeInspectBusy = null;
					installInFlight = false;
					openConnectReleaseDialog(submitter, {
						workingCopy: selectedRelease.workingCopy === true,
						isOlder: selectedRelease.isOlder === true,
					});
					return;
				}
				busy.updateLabel(wp.i18n.__('Installing…', 'ran-booster'));
				const restoreBusy = () => {
					if (activeInspectBusy === busy) {
						busy.restore();
						activeInspectBusy = null;
					}
				};
				installInFlight = false;
				try {
					installRelease(null, installAnother, null, {
						onRestore: restoreBusy,
					});
				} catch (error) {
					restoreBusy();
					throw error;
				}
				return;
			}
			busy.restore();
			activeInspectBusy = null;
			installInFlight = false;
			showCandidateUnavailable(response.code, response.data);
		} catch {
			if (
				sequence === requestSequence &&
				(typeof installInspectSequence === 'undefined' ||
					inspectSequence === installInspectSequence)
			) {
				busy.restore();
				activeInspectBusy = null;
				installInFlight = false;
				showCandidateUnavailable('unable_to_check');
			}
		}
	};

	const scheduleDiscovery = (options) => {
		const opts = options || {};
		requestSequence += 1;
		if (typeof handoffTimer === 'function') {
			handoffTimer();
		}
		if (installInFlight) {
			activeInspectBusy?.restore();
			activeInspectBusy = null;
			installInFlight = false;
		}
		const refreshInPlace =
			Boolean(candidates && !candidates.hidden) &&
			Boolean(loadedRepositoryKey) &&
			loadedRepositoryKey === currentRepositoryKey();
		selectedRelease = null;
		loadedCandidates = [];
		loadedCandidatesKey = '';
		if (!refreshInPlace) {
			loadedRepositoryKey = '';
			userSelectedReleaseId = '';
		}
		clearReleaseFieldError();
		clearInstallErrorNotice();
		syncBranchCardMeta();
		updateAdvancedSummary();
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
		if (discoveryTimer) {
			window.clearTimeout(discoveryTimer);
			discoveryTimer = null;
		}
		if (!isRepositoryFound()) {
			showWaitingForRepository();
			return;
		}
		if (hasSubdirectory()) {
			forceBranchForSubdirectory(false);
			return;
		}
		if (!providerSupported()) {
			forceBranchForUnsupportedProvider(false);
			return;
		}
		const repository = form.querySelector(
			'[name="ran_booster[repository]"]'
		);
		if (!repository || !repository.value.trim()) {
			showWaitingForRepository();
			return;
		}
		if (refreshInPlace) {
			setReleaseSelectBusy(true);
		} else {
			setReleaseSelectBusy(false);
			setHidden(candidates, true);
		}
		setChecking(true, 'list_candidates');
		const autoSelect = opts.autoSelect === true;
		discoveryTimer = window.setTimeout(() => {
			listCandidates({ autoSelect });
		}, 100);
	};

	releaseSelect?.addEventListener('change', () => {
		requestSequence += 1;
		if (installInFlight) {
			if (typeof handoffTimer === 'function') {
				handoffTimer();
			}
			activeInspectBusy?.restore();
			activeInspectBusy = null;
			installInFlight = false;
		}
		const chosen =
			loadedCandidates.find(
				(candidate) =>
					String(candidate.release_id) === releaseSelect.value
			) || null;
		selectedRelease = chosen
			? {
					id: chosen.release_id,
					tag: chosen.tag,
					version: chosen.version,
					channel: releaseChannel(),
					artifactIdentity:
						typeof chosen.artifact_identity === 'string'
							? chosen.artifact_identity
							: '',
					artifactSha256:
						typeof chosen.artifact_sha256 === 'string'
							? chosen.artifact_sha256
							: '',
					listingProof:
						typeof chosen.listing_proof === 'string'
							? chosen.listing_proof
							: '',
					publicationImmutable:
						typeof chosen.publication_immutable === 'boolean'
							? chosen.publication_immutable
							: null,
					provenanceVerified:
						typeof chosen.provenance_verified === 'boolean'
							? chosen.provenance_verified
							: null,
				}
			: null;
		for (const name of [
			'release_artifact_identity',
			'release_artifact_sha256',
			'release_listing_proof',
		]) {
			const field = form.elements?.namedItem?.(name);
			if (field && 'value' in field) {
				field.value = '';
			}
		}
		userSelectedReleaseId = chosen ? String(chosen.release_id) : '';
		if (chosen) {
			setReleaseCardVisual({
				description: releaseCardSubtitle(chosen.version),
				badge: releaseSelected
					? wp.i18n.__('Selected', 'ran-booster')
					: wp.i18n.__('Available', 'ran-booster'),
				badgeIntent: releaseSelected ? 'informational' : 'stable',
			});
		}
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseInstallBlocked(!selectedRelease);
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
	});

	installActions?.addEventListener('click', (event) => {
		const button = event.target?.closest?.('button[type="submit"]');
		if (button) {
			lastClickedInstallButton = button;
		}
	});

	form.addEventListener('submit', inspectAndInstallRelease);
	form.addEventListener('ran-booster:package-source-changed', (event) => {
		if (event.detail?.source === 'release_asset') {
			chooseRelease();
		} else if (event.detail?.source === 'branch') {
			chooseBranch();
		}
		if (installInFlight || submittingProspectiveInstall) {
			Array.from(
				installActions?.querySelectorAll?.('button[type="submit"]') ||
					[]
			).forEach((button) => {
				button.disabled = true;
			});
		}
	});
	switchBranch?.addEventListener('click', () => {
		selectSourceCard('branch', true);
	});
	releaseFieldSwitchBranch?.addEventListener('click', () => {
		clearReleaseFieldError();
		selectSourceCard('branch', true);
	});
	retry?.addEventListener('click', () => {
		listCandidates({ autoSelect: false });
	});
	install?.addEventListener('click', (event) => {
		if (submittingProspectiveInstall) {
			event.preventDefault();
			return;
		}
		installRelease(event);
	});
	const syncInstallChannelBadge = () => {
		const channelInput = channelControl?.querySelector?.(
			'[data-ran-booster-release-channel]'
		);
		if (channelInput) {
			syncPreviewToggleBadge(channelInput, includesPrereleases());
		}
	};
	channelControl?.addEventListener('change', () => {
		scheduleDiscovery({ autoSelect: false });
		syncInstallChannelBadge();
	});
	const lifecycle =
		typeof window.AbortController === 'function'
			? new window.AbortController()
			: null;
	const cleanupCreateWorkflow = () => {
		requestSequence += 1;
		if (typeof handoffTimer === 'function') {
			handoffTimer();
		}
		activeInstallRestore?.();
		setReleaseSelectBusy(false);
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
			window.removeEventListener?.('pageshow', handlePageShow);
		}
		if (activeCreateReleaseCleanup === cleanupCreateWorkflow) {
			activeCreateReleaseCleanup = null;
		}
	};
	function handlePageShow(event) {
		if (!event?.persisted) {
			return;
		}
		if (form.isConnected === false) {
			cleanupCreateWorkflow();
			return;
		}
		installInspectSequence += 1;
		if (typeof handoffTimer === 'function') {
			handoffTimer();
		}
		activeInstallRestore?.();
		if (activeInspectBusy) {
			activeInspectBusy.restore();
			activeInspectBusy = null;
		}
		installInFlight = false;
		submittingProspectiveInstall = false;
		handoffSubmitPending = false;
		setReleaseInstallBlocked(releaseSelected && !selectedRelease);
		const staleMode = form.querySelector?.(
			'input[name="ran_booster_release_install_mode"]'
		);
		if (staleMode) {
			staleMode.value = '';
		}
		for (const name of [
			'ran_booster_release_install_nonce',
			'release_fingerprint',
			'release_artifact_identity',
			'release_artifact_sha256',
			'release_listing_proof',
			'ran_booster_release_install_another',
		]) {
			const field = form.elements?.namedItem?.(name);
			if (field && 'value' in field) {
				field.value = '';
			}
		}
	}
	function handleRepositoryContextChanged(event) {
		if (form.isConnected === false) {
			cleanupCreateWorkflow();
			return;
		}
		const reason = event?.detail?.reason || '';
		if (reason === 'branch') {
			syncBranchCardMeta();
			updateAdvancedSummary();
			return;
		}
		if (event?.detail?.found === true || isRepositoryFound()) {
			userSelectedSource = false;
			scheduleDiscovery({ autoSelect: true });
		} else {
			showWaitingForRepository();
		}
	}
	activeCreateReleaseCleanup = cleanupCreateWorkflow;
	document.addEventListener(
		'ran-booster:repository-context-changed',
		handleRepositoryContextChanged,
		lifecycle ? { signal: lifecycle.signal } : undefined
	);
	window.addEventListener?.(
		'pageshow',
		handlePageShow,
		lifecycle ? { signal: lifecycle.signal } : undefined
	);
	const repositoryContextChanged = (event) => {
		if (
			event.target?.matches(
				'.ran-booster-deployment-policy-input, [name="ran_booster[deployment_policy]"]'
			)
		) {
			if (typeof syncReleaseImmutabilityWarning === 'function') {
				syncReleaseImmutabilityWarning();
			}
			return;
		}
		if (event.target?.matches('.ran-booster-branch-input')) {
			syncBranchCardMeta();
			updateAdvancedSummary();
			return;
		}
		if (event.target?.matches('[name="ran_booster[subdirectory]"]')) {
			scheduleDiscovery({ autoSelect: false });
			return;
		}
		if (
			event.target?.matches(
				'.ran-booster-provider-input, .ran-booster-credential-input, .ran-booster-repository-input'
			)
		) {
			scheduleDiscovery({ autoSelect: false });
		}
	};
	form.addEventListener('input', repositoryContextChanged);
	form.addEventListener('change', repositoryContextChanged);
	form.addEventListener('reset', () => {
		if (typeof window?.setTimeout === 'function') {
			window.setTimeout(syncInstallChannelBadge, 0);
		} else {
			syncInstallChannelBadge();
		}
	});

	connectSelect?.addEventListener('change', () => {
		if (selectedRelease) {
			delete selectedRelease.fingerprint;
			delete selectedRelease.installNonce;
			delete selectedRelease.workingCopy;
			delete selectedRelease.isOlder;
		}
		clearReleaseFieldError();
		clearInstallErrorNotice();
		emitInstallSummarySync();
	});

	if (isRepositoryFound()) {
		scheduleDiscovery({ autoSelect: true });
	} else {
		showWaitingForRepository();
	}
	syncInstallChannelBadge();
	updateAdvancedSummary();
}
