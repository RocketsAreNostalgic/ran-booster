/**
 * Declarative HTMX client for Create and Connect prospective Releases (#2887).
 * Coordinates eager candidate discovery (with server-rendered leaf OOB card
 * updates), one-shot/inspect installs, server-rendered Connect confirmation
 * dialog forms, and local immutability warnings on `[data-ran-booster-package-create]`
 * forms. Consumes `window.ranBoosterReleaseShared`.
 */
const createReleaseForms = new WeakSet();
const createReleaseDocuments = new WeakSet();
let activeCreateReleaseCleanup = null;

const query = (root, selector) => root?.querySelector?.(selector) || null;
const readAttr = (element, name) => element?.getAttribute?.(name) || '';
const isChoiceSelected = (element) =>
	element?.checked === true || readAttr(element, 'aria-pressed') === 'true';
const toProviderSet = (list) =>
	new Set(
		(Array.isArray(list) ? list : []).filter(
			(code) =>
				typeof code === 'string' && /^[a-z][a-z0-9_-]{0,31}$/.test(code)
		)
	);
const OMITTED_PROSPECTIVE_FIELDS = [
	'ran_booster[action]',
	'ran_booster[branch]',
	'_wpnonce',
	'_wp_http_referer',
];

/**
 * Build a URL-encoded prospective POST payload from the Create form, omitting
 * branch-only and parent-form nonce fields (#1690).
 *
 * @param {HTMLFormElement}        form    Create package form.
 * @param {string}                 type    Package type (`plugin` or `theme`).
 * @param {'stable'|'prerelease'}  channel Active release channel.
 * @param {string}                 action  WordPress `admin-post.php` action name.
 * @param {Record<string, string>} extra   Operation-specific fields and nonce.
 * @return {Record<string, string>} Flattened request payload.
 */
function buildProspectivePayload(form, type, channel, action, extra) {
	const data = new FormData(form);
	OMITTED_PROSPECTIVE_FIELDS.forEach((key) => data.delete(key));
	const payload = {
		action,
		expected_type: type,
		release_channel: channel,
	};
	const assignField = (value, key) => {
		payload[key] = String(value);
	};
	if (typeof data.forEach === 'function') {
		data.forEach(assignField);
	} else {
		data.entries?.forEach(([key, value]) => assignField(value, key));
	}
	return Object.assign(payload, extra);
}

/**
 * Update the Branch source-card description to reflect the current branch name.
 *
 * @param {HTMLFormElement} form     Create package form.
 * @param {Element}         card     Branch source choice card.
 * @param {string}          fallback Default static description copy.
 */
function syncBranchCardDescription(form, card, fallback) {
	const description = query(card, '[data-ran-booster-source-description]');
	if (!description) {
		return;
	}
	const { __, sprintf } = wp.i18n;
	const found = readAttr(form, 'data-ran-booster-repository-found') === '1';
	const branchName = found
		? query(form, '[name="ran_booster[branch]"]')?.value?.trim() || ''
		: '';
	if (!branchName) {
		description.textContent = fallback;
		return;
	}
	const autoFilled =
		query(form, '.ran-booster-branch-auto-filled-input')?.value?.trim() ||
		'';
	const template =
		!autoFilled || branchName === autoFilled
			? /* translators: %s: repository branch name. */
				__('Follows the default branch, %s', 'ran-booster')
			: /* translators: %s: repository branch name. */
				__('Follows branch %s', 'ran-booster');
	const code = document.createElement?.('code');
	if (!code || !description.replaceChildren) {
		description.textContent = sprintf(template, branchName);
		return;
	}
	const [before = '', after = ''] = sprintf(template, '\0').split('\0');
	code.textContent = branchName;
	description.replaceChildren(before, code, after);
}

/**
 * Synchronize the provider-scoped action link inside the release immutability warning.
 *
 * @param {Element} warning  Immutability warning notice element.
 * @param {string}  provider Active Git provider code.
 */
function syncImmutabilityActionLink(warning, provider) {
	const link = query(
		warning,
		'[data-ran-booster-create-release-not-immutable-action]'
	);
	if (!link) {
		return;
	}
	const { __ } = wp.i18n;
	const githubDocsUrl = readAttr(
		warning,
		'data-ran-booster-github-docs-url'
	).trim();
	const settingsUrl = readAttr(
		warning,
		'data-ran-booster-mutable-settings-url'
	).trim();
	const useGithubDocs =
		(provider === '' || provider === 'gh') && Boolean(githubDocsUrl);
	const actionsWrap = query(warning, '[data-ran-booster-ui-notice-actions]');
	link.hidden = !useGithubDocs && !settingsUrl;
	if (actionsWrap) {
		actionsWrap.hidden = link.hidden;
	}
	if (useGithubDocs) {
		link.setAttribute?.('href', githubDocsUrl);
		link.setAttribute?.('target', '_blank');
		link.setAttribute?.('rel', 'noopener noreferrer');
		const arrow = document.createElement?.('span');
		const srHint = document.createElement?.('span');
		if (arrow && srHint && link.replaceChildren) {
			arrow.setAttribute('aria-hidden', 'true');
			arrow.textContent = '↗';
			srHint.className = 'screen-reader-text';
			srHint.textContent = ` ${__('(opens in a new tab)', 'ran-booster')}`;
			link.replaceChildren(
				`${__('Immutable releases documentation', 'ran-booster')} `,
				arrow,
				srHint
			);
		} else {
			link.textContent = __(
				'Immutable releases documentation',
				'ran-booster'
			);
		}
	} else if (settingsUrl) {
		link.setAttribute?.('href', settingsUrl);
		link.removeAttribute?.('target');
		link.removeAttribute?.('rel');
		link.textContent = __(
			'Mutable release auto-update setting',
			'ran-booster'
		);
	}
}

/**
 * Toggle the Create release immutability warning and policy `aria-describedby` (#2133).
 *
 * @param {HTMLFormElement} form          Create package form.
 * @param {boolean}         releaseActive Whether Releases is the active update source.
 * @param {Element|null}    option        Selected release `<option>`.
 * @param {Element|null}    policyField   Deployment policy `<select>` or `<input>`.
 * @param {string}          provider      Active Git provider code.
 * @param {Object}          shared        `window.ranBoosterReleaseShared` helpers.
 */
function syncReleaseImmutabilityWarning(
	form,
	releaseActive,
	option,
	policyField,
	provider,
	shared
) {
	const warning = query(
		form,
		'[data-ran-booster-create-release-not-immutable-warning]'
	);
	if (!warning) {
		return;
	}
	const { __, sprintf } = wp.i18n;
	const show =
		readAttr(
			warning,
			'data-ran-booster-allow-mutable-release-auto-updates'
		) !== '1' &&
		releaseActive &&
		Boolean(option) &&
		String(policyField?.value ?? 'manual').trim() === 'automatic' &&
		readAttr(option, 'data-publication-immutable') === '0';
	warning.hidden = !show;
	shared.updateDescribedBy?.(policyField, warning.id, show);
	if (!show) {
		return;
	}
	const messageEl = query(
		warning,
		'[data-ran-booster-create-release-not-immutable-message]'
	);
	const version = readAttr(option, 'data-release-version').trim();
	if (messageEl) {
		messageEl.textContent = version
			? sprintf(
					/* translators: %s: release version or tag, for example 1.2.3 or v1.2.3. */
					__(
						"Automatic won't install %s: the release isn't immutable.",
						'ran-booster'
					),
					version
				)
			: __(
					"Automatic won't install this release: the release isn't immutable.",
					'ran-booster'
				);
	}
	syncImmutabilityActionLink(warning, provider);
}

/**
 * Show or clear the Create prospective release install error notice.
 *
 * @param {HTMLFormElement}  form       Create package form.
 * @param {Object}           shared     `window.ranBoosterReleaseShared` helpers.
 * @param {Node|string|null} content    Fragment node or message string; empty clears.
 * @param {string}           [fallback] Fallback message when `content` is empty.
 * @param {boolean}          [focus]    Move focus onto the alert notice.
 */
function setInstallErrorNotice(
	form,
	shared,
	content,
	fallback = '',
	focus = false
) {
	const notice = query(form, '[data-ran-booster-release-install-error]');
	if (!notice) {
		return;
	}
	const host = query(notice, '[data-ran-booster-ui-notice-content]');
	if (!content && !fallback) {
		host?.replaceChildren();
		notice.hidden = true;
		notice.removeAttribute?.('role');
		return;
	}
	if (host) {
		const paragraph = document.createElement('p');
		shared.replaceWithFragmentChildren?.(paragraph, content, fallback);
		host.replaceChildren(paragraph);
	}
	notice.setAttribute?.('role', 'alert');
	notice.setAttribute?.('tabindex', '-1');
	notice.hidden = false;
	const text = (notice.textContent || fallback || '').trim();
	if (text) {
		window.ranBoosterAnnounce?.(text, 'assertive');
	}
	if (focus) {
		notice.focus?.();
	}
}

/**
 * Watch a single HTMX install/connect request for authoritative `2xx` `HX-Redirect`
 * versus uncertain failure or abort.
 *
 * @param {Element}    element    Submitting form element.
 * @param {() => void} onRedirect Called when a `2xx` `HX-Redirect` is observed.
 * @param {() => void} onFail     Called on 4xx/5xx, network error, timeout, or missing redirect.
 * @param {() => void} [onAbort]  Called on `htmx:sendAbort`.
 * @return {() => void} Fallback failure handler for rejected `htmx.ajax` promises.
 */
function watchInstallRequest(element, onRedirect, onFail, onAbort) {
	let settled = false;
	const detach = () => {
		if (!settled) {
			settled = true;
			listeners.forEach(([name, handler]) =>
				element.removeEventListener?.(name, handler)
			);
		}
	};
	const onBeforeOnLoad = (event) => {
		const xhr = event?.detail?.xhr;
		if (
			!event?.defaultPrevented &&
			(event?.detail?.elt || event?.target) === element &&
			xhr?.status >= 200 &&
			xhr.status < 300 &&
			!xhr.getResponseHeader?.('HX-Location')?.trim() &&
			xhr.getResponseHeader?.('HX-Redirect')?.trim()
		) {
			onRedirect();
		}
	};
	const onOutcome = (event) => {
		if ((event?.detail?.elt || event?.target) !== element) {
			return;
		}
		const detail = event?.detail || {};
		const xhr = detail.xhr;
		if (
			event?.type === 'htmx:afterRequest' &&
			detail.successful === undefined &&
			!detail.failed &&
			xhr?.status === 0
		) {
			return;
		}
		const failed =
			event?.type === 'htmx:sendError' ||
			event?.type === 'htmx:timeout' ||
			detail.failed === true ||
			detail.successful === false ||
			(typeof xhr?.status === 'number' && xhr.status >= 400);
		detach();
		if (!failed && xhr?.getResponseHeader?.('HX-Redirect')?.trim()) {
			onRedirect();
		} else {
			onFail();
		}
	};
	const onSendAbort = () => {
		detach();
		onAbort?.();
	};
	const listeners = [
		['htmx:beforeOnLoad', onBeforeOnLoad],
		['htmx:afterRequest', onOutcome],
		['htmx:sendError', onOutcome],
		['htmx:timeout', onOutcome],
		['htmx:sendAbort', onSendAbort],
	];
	listeners.forEach(([name, handler]) =>
		element.addEventListener(name, handler)
	);
	return () => {
		if (!settled) {
			detach();
			onFail();
		}
	};
}

/**
 * Reveal a server-rendered prospective release field error and focus the picker.
 *
 * @param {Element} setup    Prospective release setup container.
 * @param {Object}  shared   `window.ranBoosterReleaseShared` helpers.
 * @param {Element} fragment Inspected error fragment.
 */
function showReleaseFieldError(setup, shared, fragment) {
	shared.setDisclosureOpen?.(
		query(
			setup,
			'[data-ran-booster-ui-disclosure="package-release-advanced"]'
		),
		true
	);
	const candidates = query(setup, '[data-ran-booster-release-candidates]');
	const errorEl = query(setup, '[data-ran-booster-release-field-error]');
	const errorText = query(
		setup,
		'[data-ran-booster-release-field-error-text]'
	);
	const fieldActions = query(
		setup,
		'[data-ran-booster-release-field-actions]'
	);
	if (candidates) {
		candidates.hidden = false;
	}
	if (errorText) {
		shared.replaceWithFragmentChildren?.(
			errorText,
			query(fragment, '[data-ran-booster-prospective-error-html]')
		);
	}
	if (errorEl) {
		errorEl.hidden = false;
	}
	if (fieldActions) {
		fieldActions.hidden =
			readAttr(fragment, 'data-show-switch-branch') !== '1';
	}
	const select = query(setup, '[data-ran-booster-release-select]');
	select?.setAttribute?.('aria-invalid', 'true');
	shared.updateDescribedBy?.(select, errorEl?.id, true, true);
	select?.focus?.();
	window.ranBoosterAnnounce?.(
		(errorText?.textContent || '').trim(),
		'assertive'
	);
}

function initializeCreateReleaseWorkflow() {
	const shared = window.ranBoosterReleaseShared || {};
	const form = query(document, '[data-ran-booster-package-create]');
	const releaseChoice = query(
		document,
		'[data-ran-booster-source-choice="release_asset"]'
	);
	const branchChoice = query(
		document,
		'[data-ran-booster-source-choice="branch"]'
	);
	const setup = query(document, '[data-ran-booster-release-setup]');
	const config = window.ranBoosterReleaseManagement;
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

	const { __, sprintf } = wp.i18n;
	const releaseCard =
		releaseChoice.closest?.('[data-ran-booster-source-card]') ||
		releaseChoice;
	const branchCard =
		branchChoice.closest?.('[data-ran-booster-source-card]') ||
		branchChoice;
	const installActions = query(
		form,
		'[data-ran-booster-branch-install-actions]'
	);
	const connectSelect = query(form, '[data-ran-booster-connect-select]');
	const branchInput =
		query(form, '[name="ran_booster[branch]"]') ||
		form.elements?.namedItem?.('ran_booster[branch]') ||
		null;
	const staticReleaseDescription =
		query(releaseCard, '[data-ran-booster-source-description]')
			?.textContent ||
		__('Install published release ZIPs.', 'ran-booster');
	const staticBranchDescription =
		query(branchCard, '[data-ran-booster-source-description]')
			?.textContent ||
		__("Follows the repository's default branch.", 'ran-booster');
	const supportedProviders = toProviderSet(config.supportedProviders);
	const oneShotProviders = toProviderSet(config.oneShotProviders);
	const busyClasses = [
		'ran-booster-enhanced-mutation__submitter--busy',
		'ran-booster-update-is-active',
	];

	const state = {
		listSequence: 0,
		inspectSequence: 0,
		loadedCandidatesKey: '',
		discoveryTimer: null,
		cancelYield: null,
		savedButtons: null,
		busySubmitter: null,
		activeDialog: null,
		lastSubmitter: null,
		programmaticSwitch: false,
		installInFlight: false,
		redirectPending: false,
		userSelectedSource: Boolean(
			form.hasAttribute?.('data-ran-booster-attempted') ||
			readAttr(form, 'data-ran-booster-release-install-failed') === '1'
		),
	};

	const activeChannel = () =>
		query(setup, '[data-ran-booster-release-channel]:checked')?.value ===
		'prerelease'
			? 'prerelease'
			: 'stable';
	const activeProvider = () =>
		query(form, '.ran-booster-provider-input')?.value || '';
	const policyField = () =>
		query(
			form,
			'.ran-booster-deployment-policy-input, [name="ran_booster[deployment_policy]"]'
		) || form.elements?.namedItem?.('ran_booster[deployment_policy]');
	const selectedConnectOption = () =>
		connectSelect?.selectedOptions?.[0] || null;
	const releaseSelect = () =>
		query(setup, '[data-ran-booster-release-select]');
	const selectedReleaseOption = () => {
		const select = releaseSelect();
		return (
			select?.selectedOptions?.[0] ||
			Array.from(select?.options || select?.children || []).find(
				(option) => String(option.value) === select?.value
			) ||
			null
		);
	};
	const candidatesKey = () =>
		[
			activeProvider(),
			query(form, '[name="ran_booster[repository]"]')?.value?.trim() ||
				'',
			query(form, '.ran-booster-credential-input')?.value || '',
			activeChannel(),
		].join('\n');
	const setBranchDisabled = (disabled) => {
		if (branchInput && 'disabled' in branchInput) {
			branchInput.disabled = Boolean(disabled);
		}
	};
	const emitSummarySync = () =>
		typeof window.CustomEvent === 'function' &&
		form.dispatchEvent?.(
			new window.CustomEvent('ran-booster:install-summary-sync', {
				bubbles: true,
				detail: {
					channel: activeChannel(),
					version: readAttr(
						selectedReleaseOption(),
						'data-release-version'
					),
				},
			})
		);
	const syncImmutability = () =>
		syncReleaseImmutabilityWarning(
			form,
			isChoiceSelected(releaseChoice),
			selectedReleaseOption(),
			policyField(),
			activeProvider(),
			shared
		);
	const syncChannelBadge = () => {
		const input = query(setup, '[data-ran-booster-release-channel]');
		if (input) {
			shared.syncPreviewToggleBadge?.(
				input,
				activeChannel() === 'prerelease'
			);
		}
	};
	const setInstallBlocked = (blocked) => {
		form.setAttribute?.(
			'data-ran-booster-release-install-blocked',
			blocked || state.installInFlight ? '1' : '0'
		);
		emitSummarySync();
		if (state.installInFlight) {
			installActions
				?.querySelectorAll?.('button[type="submit"]')
				?.forEach((button) => {
					button.disabled = true;
				});
		}
	};
	const setSubmitBusy = (submitter, label) => {
		const liveStatus = query(form, '[data-ran-booster-submit-busy-status]');
		if (!state.savedButtons) {
			state.savedButtons = Array.from(
				installActions?.querySelectorAll?.('button[type="submit"]') ||
					[]
			).map((button) => [button, button.disabled, button.textContent]);
			state.busySubmitter = submitter;
		}
		state.savedButtons.forEach(([button]) => {
			button.disabled = true;
			if (button === state.busySubmitter) {
				button.textContent = label;
				button.setAttribute?.('aria-busy', 'true');
				button.classList?.add(...busyClasses);
			}
		});
		if (liveStatus) {
			liveStatus.textContent = label;
		}
		window.ranBoosterAnnounce?.(label, 'polite');
	};
	const restoreSubmitBusy = () => {
		state.savedButtons?.forEach(([button, disabled, text]) => {
			button.textContent = text;
			button.disabled = disabled;
			button.removeAttribute?.('aria-busy');
			button.classList?.remove(...busyClasses);
		});
		const liveStatus = query(form, '[data-ran-booster-submit-busy-status]');
		if (liveStatus) {
			liveStatus.textContent = '';
		}
		state.savedButtons = null;
		state.busySubmitter = null;
		state.installInFlight = false;
	};
	const clearErrors = (includeField = false) => {
		setInstallErrorNotice(form, shared, '');
		if (!includeField) {
			return;
		}
		const errorEl = query(setup, '[data-ran-booster-release-field-error]');
		const fieldActions = query(
			setup,
			'[data-ran-booster-release-field-actions]'
		);
		if (errorEl) {
			errorEl.hidden = true;
		}
		if (fieldActions) {
			fieldActions.hidden = true;
		}
		const select = releaseSelect();
		select?.removeAttribute?.('aria-invalid');
		shared.updateDescribedBy?.(select, errorEl?.id, false);
	};
	const setReleaseCardState = (cardState) => {
		const disabled = [
			'unsupported',
			'subdirectory',
			'no_releases',
		].includes(cardState);
		const checking = cardState === 'checking';
		[
			['is-disabled', disabled],
			['is-checking', checking],
			['ran-booster-enhanced-mutation__submitter--busy', checking],
			['ran-booster-update-is-active', checking],
			['is-available', cardState === 'available'],
			['is-unavailable', cardState === 'unavailable' || disabled],
		].forEach(([className, enabled]) => {
			releaseChoice.classList?.toggle?.(className, enabled);
			if (releaseCard !== releaseChoice) {
				releaseCard.classList?.toggle?.(className, enabled);
			}
		});
		releaseChoice.disabled =
			cardState === 'waiting' ||
			readAttr(form, 'data-ran-booster-package-mutation-available') ===
				'0';
		if (disabled) {
			releaseChoice.setAttribute?.('aria-disabled', 'true');
		} else {
			releaseChoice.removeAttribute?.('aria-disabled');
		}
		releaseChoice.setAttribute?.('aria-busy', String(checking));
		setup.classList?.toggle?.('is-checking', checking);
		setup.setAttribute?.('aria-busy', String(checking));
		const metaEl = query(releaseCard, '[data-ran-booster-source-meta]');
		shared.updateDescribedBy?.(
			releaseChoice,
			metaEl?.id,
			Boolean(metaEl && !metaEl.hidden && metaEl.textContent?.trim())
		);
	};
	const selectSourceCard = (targetSource, moveFocus = false) => {
		const target =
			targetSource === 'release_asset' ? releaseChoice : branchChoice;
		if (
			!target ||
			isChoiceSelected(target) ||
			readAttr(target, 'aria-disabled') === 'true'
		) {
			return;
		}
		state.programmaticSwitch = true;
		try {
			if (moveFocus) {
				target.focus?.();
			}
			target.click?.();
		} finally {
			state.programmaticSwitch = false;
		}
	};
	const uncertainOutcomeMessage = (connecting) =>
		connecting
			? __(
					'Could not confirm whether the connection completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
					'ran-booster'
				)
			: __(
					'Could not confirm whether the installation completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
					'ran-booster'
				);
	const resetLocalState = (cardState, description) => {
		state.loadedCandidatesKey = '';
		setBranchDisabled(false);
		clearErrors(true);
		[
			query(setup, '[data-ran-booster-release-candidates]'),
			query(setup, '[data-ran-booster-release-status]'),
			query(releaseCard, '[data-ran-booster-source-badge]'),
			query(releaseCard, '[data-ran-booster-source-meta]'),
		].forEach((element) => {
			if (element) {
				element.hidden = true;
			}
		});
		releaseSelect()?.replaceChildren();
		query(
			releaseCard,
			'[data-ran-booster-source-badge]'
		)?.replaceChildren();
		const descEl = query(
			releaseCard,
			'[data-ran-booster-source-description]'
		);
		if (descEl) {
			descEl.textContent = description;
		}
		const metaEl = query(releaseCard, '[data-ran-booster-source-meta]');
		if (metaEl) {
			metaEl.textContent = '';
		}
		if (cardState === 'waiting') {
			state.userSelectedSource = false;
			[
				[releaseChoice, releaseCard],
				[branchChoice, branchCard],
			].forEach(([choice, card]) => {
				choice.classList?.remove?.('is-selected');
				card.classList?.remove?.('is-selected');
				if (choice.type === 'radio') {
					choice.checked = false;
				} else {
					choice.setAttribute?.('aria-pressed', 'false');
				}
			});
		}
		setReleaseCardState(cardState);
		setInstallBlocked(false);
		syncBranchCardDescription(form, branchCard, staticBranchDescription);
		syncImmutability();
	};
	const forceBranchChoice = (cardState, description) => {
		const shouldSelectBranch =
			isChoiceSelected(releaseChoice) || !isChoiceSelected(branchChoice);
		resetLocalState(cardState, description);
		if (shouldSelectBranch) {
			selectSourceCard('branch');
		}
	};

	const runDiscovery = async (autoSelect = false) => {
		if (
			readAttr(form, 'data-ran-booster-repository-found') !== '1' ||
			!query(form, '[name="ran_booster[repository]"]')?.value?.trim()
		) {
			resetLocalState('waiting', staticReleaseDescription);
			return;
		}
		if (query(form, '[name="ran_booster[subdirectory]"]')?.value?.trim()) {
			forceBranchChoice(
				'subdirectory',
				__('Requires the repository root.', 'ran-booster')
			);
			return;
		}
		if (!supportedProviders.has(activeProvider())) {
			forceBranchChoice(
				'unsupported',
				__('Not available for this Git provider.', 'ran-booster')
			);
			return;
		}
		const target = query(setup, '[data-ran-booster-release-candidates]');
		const url = shared.sameOriginPostUrl?.(config.ajaxUrl);
		if (!target || !url || typeof window.htmx?.ajax !== 'function') {
			return;
		}
		const sequence = ++state.listSequence;
		const select = releaseSelect();
		if (select && !target.hidden) {
			select.disabled = true;
			select.setAttribute?.('aria-busy', 'true');
		}
		const metaEl = query(releaseCard, '[data-ran-booster-source-meta]');
		if (metaEl) {
			metaEl.textContent = __('Checking releases…', 'ran-booster');
			metaEl.hidden = false;
		}
		setReleaseCardState('checking');
		let swapped = false;
		const guardSwap = (event) => {
			const status = Number(event.detail?.xhr?.status || 0);
			const allowed =
				sequence === state.listSequence &&
				status >= 200 &&
				status < 300 &&
				String(event.detail?.serverResponse || '').includes(
					'data-ran-booster-prospective-list-fragment'
				);
			event.detail.shouldSwap = allowed;
			event.detail.isError = false;
			swapped = allowed;
		};
		target.addEventListener?.('htmx:beforeSwap', guardSwap);
		try {
			await window.htmx.ajax('POST', url, {
				target,
				swap: 'outerHTML',
				source: setup,
				values: buildProspectivePayload(
					form,
					config.type,
					activeChannel(),
					config.actions.listCandidates,
					{
						_wpnonce: config.nonces.listCandidates,
						connecting: selectedConnectOption()?.value ? '1' : '0',
						release_selected: isChoiceSelected(releaseChoice)
							? '1'
							: '0',
					}
				),
			});
		} catch {
			swapped = false;
		} finally {
			target.removeEventListener?.('htmx:beforeSwap', guardSwap);
		}
		if (sequence !== state.listSequence) {
			return;
		}
		const listState = swapped
			? readAttr(
					query(
						setup,
						'[data-ran-booster-prospective-list-fragment]'
					),
					'data-state'
				) || 'unavailable'
			: 'unavailable';
		if (listState === 'unsupported_provider') {
			forceBranchChoice(
				'unsupported',
				__('Not available for this Git provider.', 'ran-booster')
			);
			return;
		}
		if (listState === 'available' && selectedReleaseOption()) {
			state.loadedCandidatesKey = candidatesKey();
			clearErrors();
			setReleaseCardState('available');
			setInstallBlocked(false);
			if (autoSelect && !state.userSelectedSource) {
				selectSourceCard('release_asset');
			}
			syncImmutability();
			emitSummarySync();
			return;
		}
		state.loadedCandidatesKey = '';
		if (!swapped) {
			resetLocalState(
				'unavailable',
				__(
					'Published releases could not be checked right now.',
					'ran-booster'
				)
			);
			const statusEl = query(setup, '[data-ran-booster-release-status]');
			if (statusEl) {
				statusEl.hidden = !isChoiceSelected(releaseChoice);
			}
		} else {
			setReleaseCardState(
				listState === 'no_releases' ? 'no_releases' : 'unavailable'
			);
		}
		if (
			autoSelect ||
			(listState === 'no_releases' && isChoiceSelected(releaseChoice)) ||
			(!isChoiceSelected(releaseChoice) &&
				!isChoiceSelected(branchChoice))
		) {
			selectSourceCard('branch');
		}
		setInstallBlocked(
			listState === 'no_releases' || isChoiceSelected(releaseChoice)
		);
		syncImmutability();
	};
	const scheduleDiscovery = (autoSelect = false, immediate = false) => {
		state.listSequence += 1;
		window.clearTimeout(state.discoveryTimer);
		state.discoveryTimer = null;
		syncBranchCardDescription(form, branchCard, staticBranchDescription);
		syncImmutability();
		if (immediate) {
			runDiscovery(autoSelect);
		} else {
			state.discoveryTimer = window.setTimeout(() => {
				state.discoveryTimer = null;
				runDiscovery(autoSelect);
			}, 100);
		}
	};

	const submitDirectInstall = (extraFields) => {
		const url = shared.sameOriginPostUrl?.(config.adminPostUrl);
		if (!url || typeof window.htmx?.ajax !== 'function') {
			restoreSubmitBusy();
			setInstallErrorNotice(
				form,
				shared,
				uncertainOutcomeMessage(false),
				'',
				true
			);
			return;
		}
		const fail = watchInstallRequest(
			form,
			() => {
				state.redirectPending = true;
			},
			() => {
				state.redirectPending = false;
				restoreSubmitBusy();
				setInstallErrorNotice(
					form,
					shared,
					uncertainOutcomeMessage(false),
					'',
					true
				);
			},
			() => {
				state.redirectPending = false;
				restoreSubmitBusy();
			}
		);
		window.htmx
			.ajax('POST', url, {
				source: form,
				target: form,
				swap: 'none',
				values: buildProspectivePayload(
					form,
					config.type,
					activeChannel(),
					config.actions.install,
					extraFields
				),
			})
			?.catch?.(fail);
	};
	const openConnectDialog = (submitter, fragment) => {
		const host = query(
			document,
			'[data-ran-booster-connect-release-dialog-host]'
		);
		let submitting = false;
		const dialog = shared.openFragmentDialog?.(
			submitter || form,
			host,
			fragment,
			{
				className: 'ran-booster-connect-release-confirmation-dialog',
				canClose: () => !submitting,
				onClose() {
					if (state.activeDialog === dialog?.handle) {
						state.activeDialog = null;
					}
					if (!submitting) {
						submitter?.focus?.();
					}
				},
			}
		);
		if (!dialog) {
			setInstallErrorNotice(
				form,
				shared,
				__(
					'The confirmation dialog could not be opened. Reload the page and try again. No files were changed.',
					'ran-booster'
				)
			);
			return;
		}
		state.activeDialog = dialog.handle;
		const connectForm = query(
			dialog.body,
			'[data-ran-booster-connect-release-form]'
		);
		const consentBoxes = Array.from(
			dialog.body.querySelectorAll?.(
				'[data-ran-booster-connect-release-consent]'
			) || []
		);
		const confirmButton = query(
			dialog.footer,
			'[data-ran-booster-connect-release-confirm]'
		);
		const syncConsent = () => {
			if (confirmButton) {
				confirmButton.disabled = !consentBoxes.every(
					(checkbox) => checkbox.checked
				);
			}
		};
		syncConsent();
		consentBoxes.forEach((checkbox) =>
			checkbox.addEventListener('change', syncConsent)
		);
		if (!connectForm) {
			return;
		}
		const cancelButton = query(
			dialog.footer,
			'[data-ran-booster-switch-dialog-cancel]'
		);
		const liveStatus = query(form, '[data-ran-booster-submit-busy-status]');
		window.htmx?.process?.(connectForm);
		connectForm.addEventListener('htmx:beforeRequest', () => {
			submitting = true;
			const label = __('Connecting…', 'ran-booster');
			if (confirmButton) {
				confirmButton.disabled = true;
				confirmButton.textContent = label;
				confirmButton.setAttribute?.('aria-busy', 'true');
			}
			if (cancelButton) {
				cancelButton.disabled = true;
			}
			if (liveStatus) {
				liveStatus.textContent = label;
			}
			window.ranBoosterAnnounce?.(label, 'polite');
		});
		watchInstallRequest(
			connectForm,
			() => {
				state.redirectPending = true;
			},
			() => {
				submitting = true;
				state.redirectPending = false;
				if (liveStatus) {
					liveStatus.textContent = '';
				}
				dialog.handle.teardown();
				state.activeDialog = null;
				setInstallErrorNotice(
					form,
					shared,
					uncertainOutcomeMessage(true),
					'',
					true
				);
			}
		);
	};

	const handleSubmit = async (event) => {
		if (!isChoiceSelected(releaseChoice)) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation?.();
		if (state.installInFlight) {
			return;
		}
		const option = selectedReleaseOption();
		if (!option?.value) {
			setInstallErrorNotice(
				form,
				shared,
				__('Choose a release before installing.', 'ran-booster')
			);
			return;
		}
		const submitter =
			event.submitter ||
			state.lastSubmitter ||
			query(installActions, 'button[type="submit"]');
		const connecting = Boolean(selectedConnectOption()?.value);
		const installAnother =
			!connecting &&
			readAttr(submitter, 'name') === 'ran_booster[install_another]' &&
			submitter?.value === '1';
		clearErrors(true);
		state.installInFlight = true;
		const policy = String(policyField()?.value ?? 'manual').trim();
		const oneShotNonce =
			!connecting &&
			oneShotProviders.has(activeProvider()) &&
			config.nonces?.installOneShot &&
			Object.hasOwn(config.nonces.installOneShot, policy)
				? String(config.nonces.installOneShot[policy] || '')
				: '';
		const sequence = ++state.inspectSequence;
		if (oneShotNonce) {
			setSubmitBusy(submitter, __('Installing…', 'ran-booster'));
			await new Promise((resolve) => {
				const timer = (window.setTimeout || setTimeout)(resolve, 0);
				state.cancelYield = () => {
					(window.clearTimeout || clearTimeout)(timer);
					resolve();
				};
			});
			state.cancelYield = null;
			if (
				form.isConnected === false ||
				!isChoiceSelected(releaseChoice) ||
				sequence !== state.inspectSequence ||
				!state.installInFlight
			) {
				restoreSubmitBusy();
				return;
			}
			submitDirectInstall({
				ran_booster_release_install_mode: 'one_shot',
				ran_booster_release_install_nonce: oneShotNonce,
				release_id: String(option.value),
				release_tag: readAttr(option, 'data-release-tag'),
				release_artifact_identity: readAttr(
					option,
					'data-artifact-identity'
				),
				release_artifact_sha256: readAttr(
					option,
					'data-artifact-sha256'
				),
				release_listing_proof: readAttr(option, 'data-listing-proof'),
				ran_booster_release_install_another: installAnother ? '1' : '',
			});
			return;
		}
		const releaseId = String(option.value);
		const releaseTag = readAttr(option, 'data-release-tag');
		setSubmitBusy(submitter, __('Checking release…', 'ran-booster'));
		const providerSelect = query(form, '.ran-booster-provider-input');
		const providerOption =
			providerSelect?.selectedOptions?.[0] ||
			providerSelect?.options?.[providerSelect.selectedIndex] ||
			null;
		const result = await shared.postHtmxFragment(
			config.ajaxUrl,
			buildProspectivePayload(
				form,
				config.type,
				activeChannel(),
				config.actions.inspect,
				{
					_wpnonce: config.nonces.inspect,
					release_id: releaseId,
					release_tag: releaseTag,
					release_version: readAttr(
						option,
						'data-release-version'
					).trim(),
					connect_package_name:
						selectedConnectOption()?.textContent?.trim() ||
						selectedConnectOption()?.value ||
						'',
					connect_provider_label: (
						readAttr(providerOption, 'data-label') ||
						providerOption?.textContent ||
						''
					).trim(),
					connect_working_copy_marker:
						readAttr(
							selectedConnectOption(),
							'data-working-copy'
						) || '.git',
				}
			),
			'[data-ran-booster-prospective-inspect-fragment]',
			'data-ran-booster-prospective-inspect-fragment'
		);
		if (sequence !== state.inspectSequence) {
			restoreSubmitBusy();
			return;
		}
		const fragment = result.ok ? result.fragment : null;
		const inspectState = readAttr(fragment, 'data-state') || 'notice_error';
		const fingerprint = readAttr(fragment, 'data-fingerprint');
		const installNonce = readAttr(fragment, 'data-install-nonce');
		if (
			inspectState === 'ready' &&
			readAttr(fragment, 'data-release-id') === releaseId &&
			readAttr(fragment, 'data-release-tag') === releaseTag &&
			/^v2:[a-f0-9]{64}$/.test(fingerprint) &&
			installNonce
		) {
			if (connecting) {
				restoreSubmitBusy();
				openConnectDialog(submitter, fragment);
			} else {
				setSubmitBusy(submitter, __('Installing…', 'ran-booster'));
				submitDirectInstall({
					release_id: releaseId,
					release_tag: releaseTag,
					release_fingerprint: fingerprint,
					ran_booster_release_install_nonce: installNonce,
					ran_booster_release_install_another: installAnother
						? '1'
						: '',
				});
			}
			return;
		}
		restoreSubmitBusy();
		if (inspectState === 'field_error' && fragment) {
			showReleaseFieldError(setup, shared, fragment);
			return;
		}
		setInstallErrorNotice(
			form,
			shared,
			query(fragment, '[data-ran-booster-prospective-error-html]'),
			shared.htmxFragmentError?.(
				result.status,
				__(
					'The selected release could not be checked. Try again or choose another release.',
					'ran-booster'
				)
			)
		);
	};

	const lifecycle =
		typeof window.AbortController === 'function'
			? new window.AbortController()
			: null;
	const navigation =
		form.ownerDocument?.defaultView?.navigation || window.navigation;
	const resetTransient = (bumpInspect = false) => {
		if (bumpInspect) {
			state.inspectSequence += 1;
			state.cancelYield?.();
		}
		state.activeDialog?.teardown?.();
		state.activeDialog = null;
		state.redirectPending = false;
		restoreSubmitBusy();
		setInstallBlocked(
			isChoiceSelected(releaseChoice) && !selectedReleaseOption()
		);
	};
	const cleanup = () => {
		state.listSequence += 1;
		window.clearTimeout(state.discoveryTimer);
		state.discoveryTimer = null;
		resetTransient(true);
		setBranchDisabled(false);
		if (lifecycle) {
			lifecycle.abort();
		} else {
			document.removeEventListener(
				'ran-booster:repository-context-changed',
				handleRepositoryContextChanged
			);
			window.removeEventListener?.('pageshow', handlePageShow);
		}
		navigation?.removeEventListener?.('navigateerror', handleNavigateError);
		if (activeCreateReleaseCleanup === cleanup) {
			activeCreateReleaseCleanup = null;
		}
	};
	function handleNavigateError() {
		if (form.isConnected === false) {
			cleanup();
		} else if (state.redirectPending) {
			resetTransient();
		}
	}
	function handlePageShow(event) {
		if (event?.persisted) {
			if (form.isConnected === false) {
				cleanup();
			} else {
				resetTransient(true);
			}
		}
	}
	function handleRepositoryContextChanged(event) {
		if (form.isConnected === false) {
			cleanup();
		} else if ((event?.detail?.reason || '') === 'branch') {
			syncBranchCardDescription(
				form,
				branchCard,
				staticBranchDescription
			);
		} else if (
			event?.detail?.found === true ||
			readAttr(form, 'data-ran-booster-repository-found') === '1'
		) {
			state.userSelectedSource = false;
			scheduleDiscovery(true);
		} else {
			resetLocalState('waiting', staticReleaseDescription);
		}
	}
	activeCreateReleaseCleanup = cleanup;
	const signalOptions = lifecycle ? { signal: lifecycle.signal } : undefined;
	document.addEventListener(
		'ran-booster:repository-context-changed',
		handleRepositoryContextChanged,
		signalOptions
	);
	window.addEventListener?.('pageshow', handlePageShow, signalOptions);
	navigation?.addEventListener?.(
		'navigateerror',
		handleNavigateError,
		signalOptions
	);

	installActions?.addEventListener('click', (event) => {
		const button = event.target?.closest?.('button[type="submit"]');
		if (button) {
			state.lastSubmitter = button;
		}
	});
	setup.addEventListener('click', (event) => {
		if (
			event.target?.closest?.(
				'[data-ran-booster-release-switch-branch], [data-ran-booster-release-field-switch-branch]'
			)
		) {
			clearErrors(true);
			selectSourceCard('branch', true);
		} else if (
			event.target?.closest?.('[data-ran-booster-release-retry]')
		) {
			scheduleDiscovery(false, true);
		}
	});
	form.addEventListener('submit', handleSubmit);
	form.addEventListener('ran-booster:package-source-changed', (event) => {
		const source = event.detail?.source;
		if (source === 'release_asset') {
			if (readAttr(releaseChoice, 'aria-disabled') === 'true') {
				return;
			}
			if (!state.programmaticSwitch) {
				state.userSelectedSource = true;
			}
			setBranchDisabled(true);
			clearErrors();
			syncImmutability();
			if (
				selectedReleaseOption() &&
				state.loadedCandidatesKey === candidatesKey()
			) {
				setInstallBlocked(false);
				emitSummarySync();
			} else {
				scheduleDiscovery(false, true);
			}
		} else if (source === 'branch') {
			if (!state.programmaticSwitch) {
				state.userSelectedSource = true;
			}
			setBranchDisabled(false);
			state.listSequence += 1;
			state.inspectSequence += 1;
			state.cancelYield?.();
			restoreSubmitBusy();
			clearErrors(true);
			setInstallBlocked(false);
			syncBranchCardDescription(
				form,
				branchCard,
				staticBranchDescription
			);
			syncImmutability();
		}
	});
	const handleFieldChange = (event) => {
		const target = event.target;
		if (target?.matches?.('[data-ran-booster-release-select]')) {
			const option = selectedReleaseOption();
			const version = readAttr(option, 'data-release-version')
				.trim()
				.replace(/^[vV]+/, '');
			const descriptionEl = query(
				releaseCard,
				'[data-ran-booster-source-description]'
			);
			if (descriptionEl && version) {
				descriptionEl.textContent = sprintf(
					/* translators: 1: release version without leading v; 2: track label (Stable track or Preview track). */
					__('v%1$s · %2$s', 'ran-booster'),
					version,
					activeChannel() === 'prerelease'
						? __('Preview track', 'ran-booster')
						: __('Stable track', 'ran-booster')
				);
			}
			clearErrors(true);
			setInstallBlocked(!option);
			syncImmutability();
		} else if (target?.matches?.('[data-ran-booster-release-channel]')) {
			syncChannelBadge();
			scheduleDiscovery(false);
		} else if (
			target?.matches?.(
				'.ran-booster-deployment-policy-input, [name="ran_booster[deployment_policy]"]'
			)
		) {
			syncImmutability();
		} else if (target?.matches?.('.ran-booster-branch-input')) {
			syncBranchCardDescription(
				form,
				branchCard,
				staticBranchDescription
			);
		} else if (
			target?.matches?.(
				'[name="ran_booster[subdirectory]"], .ran-booster-provider-input, .ran-booster-credential-input, .ran-booster-repository-input'
			)
		) {
			scheduleDiscovery(false);
		}
	};
	form.addEventListener('input', handleFieldChange);
	form.addEventListener('change', handleFieldChange);
	form.addEventListener('reset', () => {
		(window.setTimeout || setTimeout)(syncChannelBadge, 0);
	});
	connectSelect?.addEventListener('change', () => {
		clearErrors(true);
		emitSummarySync();
	});

	if (
		readAttr(form, 'data-ran-booster-return-release-channel') ===
		'prerelease'
	) {
		const channelInput = query(setup, '[data-ran-booster-release-channel]');
		if (channelInput && !channelInput.checked) {
			channelInput.checked = true;
			syncChannelBadge();
			if (typeof CustomEvent === 'function') {
				channelInput.dispatchEvent?.(
					new CustomEvent('ran-booster:ui-switch-update', {
						bubbles: true,
					})
				);
			}
		}
	}
	if (readAttr(form, 'data-ran-booster-repository-found') === '1') {
		scheduleDiscovery(!state.userSelectedSource);
	} else {
		resetLocalState('waiting', staticReleaseDescription);
	}
	setBranchDisabled(isChoiceSelected(releaseChoice));
	syncChannelBadge();
	syncBranchCardDescription(form, branchCard, staticBranchDescription);
}

if (!createReleaseDocuments.has(document)) {
	createReleaseDocuments.add(document);
	const handleCreateSwap = (event) => {
		const ids = [event.detail?.target?.id, event.detail?.elt?.id];
		if (
			ids.includes('wpbody-content') ||
			ids.includes('ran-booster-package-create-region')
		) {
			initializeCreateReleaseWorkflow();
		}
	};
	document.addEventListener('htmx:afterSwap', handleCreateSwap);
	document.addEventListener('htmx:afterSettle', handleCreateSwap);
	document.addEventListener(
		'htmx:historyRestore',
		initializeCreateReleaseWorkflow
	);
}

initializeCreateReleaseWorkflow();
