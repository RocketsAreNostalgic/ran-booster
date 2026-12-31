/**
 * Prospective release management client for Create and Connect package screens.
 * Owns candidate discovery, release inspection, one-shot/connect confirmation
 * dialogs, and release immutability warnings on `[data-ran-booster-package-create]`
 * forms; consumes shared helpers from `window.ranBoosterReleaseShared` and
 * server config from `window.ranBoosterReleaseManagement`.
 */
const createReleaseForms = new WeakSet();
const createReleaseDocuments = new WeakSet();
let activeCreateReleaseCleanup = null;

function initializeCreateReleaseWorkflow() {
	const {
		htmxFragmentError,
		openFragmentDialog,
		postHtmxFragment,
		replaceWithFragmentChildren,
		syncPreviewToggleBadge,
	} = window.ranBoosterReleaseShared || {};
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
	const staticDescription = choiceDescription?.textContent ?? '';
	const staticBranchDescription = branchDescription?.textContent ?? '';
	const channelControl = setup.querySelector(
		'[data-ran-booster-release-channel-control]'
	);
	const connectSelect = form.querySelector(
		'[data-ran-booster-connect-select]'
	);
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
	const branchInput =
		form.querySelector?.('[name="ran_booster[branch]"]') ||
		form.elements?.namedItem?.('ran_booster[branch]') ||
		null;
	let releaseSelected = releaseChoice.getAttribute('aria-pressed') === 'true';
	const setReleaseSelected = (selected) => {
		releaseSelected = Boolean(selected);
		if (branchInput && 'disabled' in branchInput) {
			branchInput.disabled = releaseSelected;
		}
	};
	let userSelectedSource = Boolean(
		form.hasAttribute?.('data-ran-booster-attempted') ||
		form.getAttribute?.('data-ran-booster-release-install-failed') === '1'
	);
	let programmaticSourceSwitch = false;
	let installInFlight = false;
	let activeInspectBusy = null;
	let submittingProspectiveInstall = false;
	let handoffSubmitPending = false;
	let activeInstallRestore = null;
	let activeConnectDialog = null;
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

	const setExternalActionLinkContent = (link, label) => {
		if (
			typeof document.createElement !== 'function' ||
			typeof link.replaceChildren !== 'function'
		) {
			link.textContent = label;
			return;
		}
		const arrow = document.createElement('span');
		arrow.setAttribute('aria-hidden', 'true');
		arrow.textContent = '↗';
		const srHint = document.createElement('span');
		srHint.className = 'screen-reader-text';
		srHint.textContent = ` ${wp.i18n.__('(opens in a new tab)', 'ran-booster')}`;
		link.replaceChildren(`${label} `, arrow, srHint);
	};

	const syncReleaseImmutabilityAction = (createNotImmutableWarning) => {
		const createNotImmutableAction =
			createNotImmutableWarning.querySelector?.(
				'[data-ran-booster-create-release-not-immutable-action]'
			);
		if (!createNotImmutableAction) {
			return;
		}
		const createNotImmutableActionsWrap =
			createNotImmutableWarning.querySelector?.(
				'[data-ran-booster-ui-notice-actions]'
			);
		const provider = selectedProvider();
		const isGitHubProvider = provider === '' || provider === 'gh';
		const githubDocsUrl = (
			createNotImmutableWarning.getAttribute?.(
				'data-ran-booster-github-docs-url'
			) || ''
		).trim();
		const mutableSettingsUrl = (
			createNotImmutableWarning.getAttribute?.(
				'data-ran-booster-mutable-settings-url'
			) || ''
		).trim();
		let actionHidden = false;
		if (isGitHubProvider && githubDocsUrl !== '') {
			createNotImmutableAction.setAttribute?.('href', githubDocsUrl);
			createNotImmutableAction.setAttribute?.('target', '_blank');
			createNotImmutableAction.setAttribute?.(
				'rel',
				'noopener noreferrer'
			);
			setExternalActionLinkContent(
				createNotImmutableAction,
				wp.i18n.__('Immutable releases documentation', 'ran-booster')
			);
		} else if (mutableSettingsUrl !== '') {
			createNotImmutableAction.setAttribute?.('href', mutableSettingsUrl);
			createNotImmutableAction.removeAttribute?.('target');
			createNotImmutableAction.removeAttribute?.('rel');
			createNotImmutableAction.textContent = wp.i18n.__(
				'Mutable release auto-update setting',
				'ran-booster'
			);
		} else {
			actionHidden = true;
		}
		createNotImmutableAction.hidden = actionHidden;
		if (createNotImmutableActionsWrap) {
			createNotImmutableActionsWrap.hidden = actionHidden;
		}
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
		const allowMutableReleaseAutoUpdates =
			createNotImmutableWarning.getAttribute?.(
				'data-ran-booster-allow-mutable-release-auto-updates'
			) === '1';
		const policyField = policySelectField();
		const isNotImmutable = Boolean(
			!allowMutableReleaseAutoUpdates &&
			releaseSelected &&
			selectedRelease &&
			selectedDeploymentPolicy() === 'automatic' &&
			selectedRelease.publicationImmutable === false
		);
		createNotImmutableWarning.hidden = !isNotImmutable;
		if (isNotImmutable && createNotImmutableMessage) {
			const version =
				typeof selectedRelease.version === 'string'
					? selectedRelease.version.trim()
					: '';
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
		if (isNotImmutable) {
			syncReleaseImmutabilityAction(createNotImmutableWarning);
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
			const parts = wp.i18n.sprintf(template, marker).split(marker);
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
				branchDescription.textContent = wp.i18n.sprintf(
					template,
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
		installErrorNotice.removeAttribute?.('role');
	};

	const showInstallErrorNotice = (
		content,
		fallbackMessage = '',
		{ focus = false } = {}
	) => {
		if (!installErrorNotice) {
			return;
		}
		const host = installErrorNotice.querySelector(
			'[data-ran-booster-ui-notice-content]'
		);
		if (host) {
			const p = document.createElement('p');
			replaceWithFragmentChildren(p, content, fallbackMessage);
			host.replaceChildren(p);
		}
		installErrorNotice.setAttribute?.('role', 'alert');
		installErrorNotice.setAttribute?.('tabindex', '-1');
		installErrorNotice.hidden = false;
		const text = (
			installErrorNotice.textContent ||
			fallbackMessage ||
			''
		).trim();
		if (text) {
			window.ranBoosterAnnounce?.(text, 'assertive');
		}
		if (focus) {
			installErrorNotice.focus?.();
		}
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
		releaseChoice.disabled =
			state === 'waiting' ||
			form.getAttribute?.(
				'data-ran-booster-package-mutation-available'
			) === '0';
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
		setReleaseSelected(false);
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
		setReleaseSelected(false);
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
		setReleaseSelected(false);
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
		data.delete('ran_booster[branch]');
		data.delete('_wpnonce');
		data.delete('_wp_http_referer');
		return data;
	};

	const postProspectiveFragment = async (
		operation,
		extra,
		selector,
		marker
	) => {
		const data = repositoryData();
		data.append('action', config.actions[operation]);
		data.append('expected_type', config.type);
		data.append('release_channel', releaseChannel());
		data.append('_wpnonce', config.nonces[operation]);
		Object.entries(extra || {}).forEach(([key, value]) => {
			data.append(key, String(value));
		});
		return postHtmxFragment(config.ajaxUrl, data, selector, marker);
	};

	const parseNullableBoolAttr = (el, attr) => {
		const raw = el.getAttribute(attr);
		if (raw === '1') {
			return true;
		}
		return raw === '0' ? false : null;
	};

	const optionToCandidate = (option) => ({
		release_id: option.value,
		tag: option.getAttribute('data-release-tag') || '',
		version: option.getAttribute('data-release-version') || '',
		artifact_identity: option.getAttribute('data-artifact-identity') || '',
		artifact_sha256: option.getAttribute('data-artifact-sha256') || '',
		listing_proof: option.getAttribute('data-listing-proof') || '',
		publication_immutable: parseNullableBoolAttr(
			option,
			'data-publication-immutable'
		),
		provenance_verified: parseNullableBoolAttr(
			option,
			'data-provenance-verified'
		),
	});

	const applyProspectiveListFragment = (fragment, options) => {
		const opts = options || {};
		const state = fragment?.getAttribute?.('data-state') || 'unavailable';
		if (state === 'unsupported_provider') {
			forceBranchForUnsupportedProvider(false);
			return;
		}
		if (state === 'available' && releaseSelect) {
			const optionNodes = Array.from(
				fragment.querySelectorAll(
					'[data-ran-booster-prospective-options] option'
				)
			);
			if (optionNodes.length > 0) {
				const releases = optionNodes.map(optionToCandidate);
				loadedCandidates = releases;
				loadedCandidatesKey = currentCandidatesKey();
				loadedRepositoryKey = currentRepositoryKey();
				clearReleaseFieldError();
				clearInstallErrorNotice();
				setReleaseSelectBusy(false);
				releaseSelect.replaceChildren(...optionNodes);
				const preserved = userSelectedReleaseId
					? releases.find(
							(candidate) =>
								String(candidate.release_id) ===
								userSelectedReleaseId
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
					artifactIdentity: preferred.artifact_identity,
					artifactSha256: preferred.artifact_sha256,
					listingProof: preferred.listing_proof,
					publicationImmutable: preferred.publication_immutable,
					provenanceVerified: preferred.provenance_verified,
				};
				setChoiceState('available');
				const willAutoSelectRelease =
					opts.autoSelect && !userSelectedSource;
				setReleaseCardVisual({
					description: releaseCardSubtitle(preferred.version),
					badge: wp.i18n.__('Available', 'ran-booster'),
					badgeIntent: 'stable',
				});
				setStatus(
					fragment.getAttribute('data-status-heading') ||
						wp.i18n.__('Releases loaded', 'ran-booster'),
					fragment.getAttribute('data-status-message') || '',
					{ screenReaderOnly: true, hidden: false }
				);
				setHidden(candidates, false);
				setReleaseInstallBlocked(false);
				if (willAutoSelectRelease) {
					selectSourceCard('release_asset', false);
				}
				if (typeof syncReleaseImmutabilityWarning === 'function') {
					syncReleaseImmutabilityWarning();
				}
				emitInstallSummarySync();
				return;
			}
		}

		selectedRelease = null;
		userSelectedReleaseId = '';
		loadedCandidates = [];
		loadedCandidatesKey = '';
		loadedRepositoryKey = '';
		setReleaseSelectBusy(false);
		releaseSelect?.replaceChildren();
		setHidden(candidates, true);
		const statusHeading =
			fragment?.getAttribute?.('data-status-heading') ||
			wp.i18n.__(
				'Published releases could not be checked',
				'ran-booster'
			);
		if (state === 'no_releases') {
			setChoiceState('no_releases');
			setReleaseCardVisual({
				description:
					fragment.getAttribute('data-card-description') ||
					staticDescription,
				badge:
					fragment.getAttribute('data-card-badge') ||
					wp.i18n.__('No releases', 'ran-booster'),
				badgeIntent:
					fragment.getAttribute('data-card-badge-intent') || 'none',
			});
			setStatus(
				statusHeading,
				fragment.getAttribute('data-status-message') || '',
				{
					retry: false,
					switchBranch: true,
					hidden: !releaseSelected,
				}
			);
			setReleaseInstallBlocked(true);
			if (
				opts.autoSelect ||
				releaseSelected ||
				branchChoice.getAttribute('aria-pressed') !== 'true'
			) {
				selectSourceCard('branch', false);
			}
			return;
		}

		setChoiceState('unavailable');
		setReleaseCardVisual({
			description:
				fragment?.getAttribute?.('data-card-description') ||
				wp.i18n.__(
					'Published releases could not be checked right now.',
					'ran-booster'
				),
			badge:
				fragment?.getAttribute?.('data-card-badge') ||
				wp.i18n.__('Unavailable', 'ran-booster'),
			badgeIntent:
				fragment?.getAttribute?.('data-card-badge-intent') || 'none',
		});
		if (
			opts.autoSelect ||
			(!releaseSelected &&
				branchChoice.getAttribute('aria-pressed') !== 'true')
		) {
			selectSourceCard('branch', false);
		}
		setStatus(statusHeading, '', {
			retry: true,
			switchBranch: true,
			hidden: !releaseSelected,
		});
		const statusHtmlEl = fragment?.querySelector?.(
			'[data-ran-booster-prospective-status-html]'
		);
		replaceWithFragmentChildren(
			message,
			statusHtmlEl,
			wp.i18n.__(
				'Repository access or the Git provider may be temporarily unavailable.',
				'ran-booster'
			)
		);
		setReleaseInstallBlocked(releaseSelected);
		if (typeof syncReleaseImmutabilityWarning === 'function') {
			syncReleaseImmutabilityWarning();
		}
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
		const result = await postProspectiveFragment(
			'listCandidates',
			{ connecting: isConnecting() ? '1' : '0' },
			'[data-ran-booster-prospective-list-fragment]',
			'data-ran-booster-prospective-list-fragment'
		);
		if (sequence !== requestSequence) {
			return;
		}
		setChecking(false);
		applyProspectiveListFragment(result.ok ? result.fragment : null, opts);
	};

	const applyReadyFragment = (fragment) => {
		const releaseId = fragment.getAttribute('data-release-id') || '';
		const tag = fragment.getAttribute('data-release-tag') || '';
		const fingerprint = fragment.getAttribute('data-fingerprint') || '';
		const installNonce = fragment.getAttribute('data-install-nonce') || '';
		if (
			!selectedRelease ||
			releaseId !== selectedRelease.id ||
			tag !== selectedRelease.tag ||
			releaseChannel() !== selectedRelease.channel ||
			!validFingerprint(fingerprint) ||
			!installNonce
		) {
			showInstallErrorNotice(
				wp.i18n.__(
					'The selected release could not be verified. Try again.',
					'ran-booster'
				)
			);
			return false;
		}
		selectedRelease.fingerprint = fingerprint;
		selectedRelease.installNonce = installNonce;
		selectedRelease.workingCopy =
			fragment.getAttribute('data-working-copy') === '1';
		selectedRelease.isOlder =
			fragment.getAttribute('data-is-older') === '1';
		selectedRelease.installedVersion =
			fragment.getAttribute('data-installed-version') || '';
		return true;
	};

	const chooseRelease = () => {
		if (releaseChoice.getAttribute('aria-disabled') === 'true') {
			return;
		}
		if (!programmaticSourceSwitch) {
			userSelectedSource = true;
		}
		setReleaseSelected(true);
		clearInstallErrorNotice();
		updateAdvancedSummary();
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
		setReleaseSelected(false);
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
		const createSwap = form.getAttribute('hx-swap');
		let injectedInstallAction = null;
		if (ownerDocument && typeof form.appendChild === 'function') {
			injectedInstallAction = ownerDocument.createElement('input');
			injectedInstallAction.type = 'hidden';
			injectedInstallAction.name = 'action';
			injectedInstallAction.value =
				config.actions?.install || 'ran_booster_release_install';
			form.appendChild(injectedInstallAction);
		}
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
			if (createSwap === null) {
				form.removeAttribute('hx-swap');
			} else {
				form.setAttribute('hx-swap', createSwap);
			}
			injectedInstallAction?.remove?.();
			window.htmx?.process?.(form);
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
			form.removeEventListener?.(
				'htmx:afterRequest',
				handleInstallOutcome
			);
			form.removeEventListener?.('htmx:sendError', handleInstallOutcome);
			form.removeEventListener?.('htmx:timeout', handleInstallOutcome);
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
		function handleInstallOutcome(requestEvent) {
			const target = requestEvent?.detail?.elt || requestEvent?.target;
			if (target && target !== form) {
				return;
			}
			const responseStatus = requestEvent?.detail?.xhr?.status;
			// htmx 2.x fires htmx:afterRequest (status 0, successful undefined) right
			// before htmx:sendError / htmx:timeout / htmx:sendAbort; wait for the
			// terminal transport event so dropped connections still surface the alert.
			if (
				requestEvent?.type === 'htmx:afterRequest' &&
				requestEvent.detail?.successful === undefined &&
				!requestEvent.detail?.failed &&
				responseStatus === 0
			) {
				return;
			}
			const failed =
				requestEvent?.type === 'htmx:sendError' ||
				requestEvent?.type === 'htmx:timeout' ||
				requestEvent?.detail?.failed === true ||
				requestEvent?.detail?.successful === false ||
				(typeof responseStatus === 'number' && responseStatus >= 400);
			if (
				!failed &&
				requestEvent?.detail?.xhr?.getResponseHeader?.('HX-Redirect')
			) {
				return;
			}
			if (failed) {
				activeConnectDialog?.teardown?.();
				activeConnectDialog = null;
			}
			restoreForm();
			if (failed) {
				const errorMessage = connectOptions?.connect
					? wp.i18n.__(
							'Could not confirm whether the connection completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
							'ran-booster'
						)
					: wp.i18n.__(
							'Could not confirm whether the installation completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
							'ran-booster'
						);
				showInstallErrorNotice(errorMessage, '', { focus: true });
			}
		}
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
		form.setAttribute('hx-swap', 'none');
		window.htmx?.process?.(form);
		form.addEventListener('htmx:afterRequest', handleInstallOutcome);
		form.addEventListener('htmx:sendError', handleInstallOutcome);
		form.addEventListener('htmx:timeout', handleInstallOutcome);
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

	const openConnectReleaseDialog = (submitter, fragment) => {
		const workingCopy = selectedRelease?.workingCopy === true;
		const isOlder = !workingCopy && selectedRelease?.isOlder === true;
		const tpl = fragment?.querySelector?.(
			'[data-ran-booster-connect-dialog-template]'
		);
		let host =
			form.parentElement?.querySelector?.(
				'[data-ran-booster-connect-release-dialog-host]'
			) ||
			document.querySelector?.(
				'[data-ran-booster-connect-release-dialog-host]'
			) ||
			null;
		if (
			(!host || form.contains?.(host)) &&
			typeof document.createElement === 'function'
		) {
			host = document.createElement('div');
			host.hidden = true;
			host.setAttribute(
				'data-ran-booster-connect-release-dialog-host',
				''
			);
			(form.parentElement || document.body)?.append?.(host);
		}
		if (tpl?.content) {
			const clone = document.createElement('div');
			clone.setAttribute(
				'data-ran-booster-dialog-title',
				tpl.getAttribute('data-ran-booster-dialog-title') || ''
			);
			clone.setAttribute(
				'data-ran-booster-dialog-description',
				tpl.getAttribute('data-ran-booster-dialog-description') || ''
			);
			clone.setAttribute(
				'data-ran-booster-dialog-tone',
				tpl.getAttribute('data-ran-booster-dialog-tone') || ''
			);
			clone.append(tpl.content.cloneNode(true));
			let connectHandle = null;
			let submitted = false;
			const dialog = openFragmentDialog(submitter || form, host, clone, {
				className: 'ran-booster-connect-release-confirmation-dialog',
				onClose() {
					if (
						connectHandle &&
						activeConnectDialog === connectHandle
					) {
						activeConnectDialog = null;
					}
					if (!submitted) {
						submitter?.focus?.();
					}
				},
			});
			if (dialog) {
				connectHandle = dialog.handle;
				activeConnectDialog = connectHandle;
				const checkboxes = Array.from(
					dialog.body.querySelectorAll(
						'[data-ran-booster-connect-release-consent]'
					)
				);
				const confirmBtn = dialog.footer?.querySelector(
					'[data-ran-booster-connect-release-confirm]'
				);
				const syncConsent = () => {
					if (confirmBtn) {
						confirmBtn.disabled = !checkboxes.every(
							(box) => box.checked
						);
					}
				};
				syncConsent();
				checkboxes.forEach((box) =>
					box.addEventListener('change', syncConsent)
				);
				confirmBtn?.addEventListener('click', () => {
					if (confirmBtn.disabled) {
						return;
					}
					submitted = true;
					dialog.handle.close();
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
				});
				return;
			}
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
		const providerSelect = form.querySelector?.(
			'.ran-booster-provider-input'
		);
		const providerOption =
			providerSelect?.selectedOptions?.[0] ||
			providerSelect?.options?.[providerSelect.selectedIndex] ||
			null;
		const providerLabel = (
			providerOption?.getAttribute?.('data-label') ||
			providerOption?.textContent ||
			''
		).trim();
		const result = await postProspectiveFragment(
			'inspect',
			{
				release_id: selectedRelease.id,
				release_tag: selectedRelease.tag,
				release_version: String(selectedRelease?.version || '').trim(),
				connect_package_name: connectPackageName(),
				connect_provider_label: providerLabel,
				connect_working_copy_marker:
					connectWorkingCopyMarker() || '.git',
			},
			'[data-ran-booster-prospective-inspect-fragment]',
			'data-ran-booster-prospective-inspect-fragment'
		);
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
		const fragment = result.ok ? result.fragment : null;
		const state = fragment?.getAttribute?.('data-state') || 'notice_error';
		if (state === 'ready' && applyReadyFragment(fragment)) {
			if (connecting) {
				busy.restore();
				activeInspectBusy = null;
				installInFlight = false;
				openConnectReleaseDialog(submitter, fragment);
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
		if (state === 'field_error' && fragment) {
			const errorHtml = fragment.querySelector(
				'[data-ran-booster-prospective-error-html]'
			);
			revealReleaseAdvancedDisclosure();
			setHidden(candidates, false);
			if (releaseFieldErrorText) {
				replaceWithFragmentChildren(releaseFieldErrorText, errorHtml);
			}
			setHidden(releaseFieldError, false);
			setHidden(
				releaseFieldActions,
				fragment.getAttribute('data-show-switch-branch') !== '1'
			);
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
			window.ranBoosterAnnounce?.(
				(releaseFieldErrorText?.textContent || '').trim(),
				'assertive'
			);
			return;
		}
		const errorHtml = fragment?.querySelector?.(
			'[data-ran-booster-prospective-error-html]'
		);
		showInstallErrorNotice(
			errorHtml,
			htmxFragmentError(
				result.status,
				wp.i18n.__(
					'The selected release could not be checked. Try again or choose another release.',
					'ran-booster'
				)
			)
		);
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
				badge: wp.i18n.__('Available', 'ran-booster'),
				badgeIntent: 'stable',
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
		activeConnectDialog?.teardown?.();
		activeConnectDialog = null;
		activeInstallRestore?.();
		setReleaseSelectBusy(false);
		if (discoveryTimer) {
			window.clearTimeout(discoveryTimer);
			discoveryTimer = null;
		}
		if (branchInput && 'disabled' in branchInput) {
			branchInput.disabled = false;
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
		activeConnectDialog?.teardown?.();
		activeConnectDialog = null;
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

	const channelInput =
		form.getAttribute?.('data-ran-booster-return-release-channel') ===
		'prerelease'
			? channelControl?.querySelector?.(
					'[data-ran-booster-release-channel]'
				)
			: null;
	if (channelInput && !channelInput.checked) {
		channelInput.checked = true;
		syncPreviewToggleBadge(channelInput, true);
		if (typeof CustomEvent === 'function') {
			channelInput.dispatchEvent?.(
				new CustomEvent('ran-booster:ui-switch-update', {
					bubbles: true,
				})
			);
		}
	}

	if (isRepositoryFound()) {
		scheduleDiscovery({ autoSelect: !userSelectedSource });
	} else {
		showWaitingForRepository();
	}
	setReleaseSelected(releaseSelected);
	syncInstallChannelBadge();
	updateAdvancedSummary();
}

if (!createReleaseDocuments.has(document)) {
	createReleaseDocuments.add(document);
	document.addEventListener('htmx:afterSettle', (event) => {
		if (event.detail?.target?.id === 'wpbody-content') {
			initializeCreateReleaseWorkflow();
		}
	});
	document.addEventListener(
		'htmx:historyRestore',
		initializeCreateReleaseWorkflow
	);
}

initializeCreateReleaseWorkflow();
