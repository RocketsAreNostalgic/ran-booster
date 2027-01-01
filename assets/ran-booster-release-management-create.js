/**
 * Prospective release management client for Create and Connect package screens.
 * Owns candidate discovery, release inspection, one-shot/connect confirmation
 * dialogs, and release immutability warnings on `[data-ran-booster-package-create]`
 * forms; consumes HTMX helpers from `window.ranBoosterReleaseShared` and server
 * config from `window.ranBoosterReleaseManagement`.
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
		setDisclosureOpen,
		syncPreviewToggleBadge,
		updateDescribedBy,
	} = window.ranBoosterReleaseShared || {};
	const form = document.querySelector('[data-ran-booster-package-create]');
	const releaseChoice = document.querySelector(
		'[data-ran-booster-source-choice="release_asset"]'
	);
	const branchChoice = document.querySelector(
		'[data-ran-booster-source-choice="branch"]'
	);
	const setup = document.querySelector('[data-ran-booster-release-setup]');
	const config =
		window.ranBoosterReleaseManagement ||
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

	const { __, sprintf } = wp.i18n;
	const q = (root, sel) => root?.querySelector?.(sel) || null;
	const heading = q(setup, '[data-ran-booster-release-status-heading]');
	const status = q(setup, '[data-ran-booster-release-status]');
	const message = q(setup, '[data-ran-booster-release-status-message]');
	const retry = q(setup, '[data-ran-booster-release-retry]');
	const install = q(setup, '[data-ran-booster-release-install]');
	const switchBranch = q(setup, '[data-ran-booster-release-switch-branch]');
	const candidates = q(setup, '[data-ran-booster-release-candidates]');
	const releaseSelect = q(setup, '[data-ran-booster-release-select]');
	const releaseFieldError = q(
		setup,
		'[data-ran-booster-release-field-error]'
	);
	const releaseFieldErrorText = q(
		setup,
		'[data-ran-booster-release-field-error-text]'
	);
	const releaseFieldActions = q(
		setup,
		'[data-ran-booster-release-field-actions]'
	);
	const releaseFieldSwitchBranch = q(
		setup,
		'[data-ran-booster-release-field-switch-branch]'
	);
	const releaseDisclosure = q(
		setup,
		'[data-ran-booster-ui-disclosure="package-release-advanced"]'
	);
	const installErrorNotice = q(
		form,
		'[data-ran-booster-release-install-error]'
	);
	const installActions = q(form, '[data-ran-booster-branch-install-actions]');
	const releaseCard =
		releaseChoice.closest?.('[data-ran-booster-source-card]') ||
		releaseChoice;
	const branchCard =
		branchChoice.closest?.('[data-ran-booster-source-card]') ||
		branchChoice;
	const choiceHeading = q(releaseCard, '[data-ran-booster-source-heading]');
	const choiceDescription = q(
		releaseCard,
		'[data-ran-booster-source-description]'
	);
	const choiceBadge = q(releaseCard, '[data-ran-booster-source-badge]');
	const choiceMeta = q(releaseCard, '[data-ran-booster-source-meta]');
	const branchDescription = q(
		branchCard,
		'[data-ran-booster-source-description]'
	);
	const staticDescription = choiceDescription?.textContent ?? '';
	const staticBranchDescription = branchDescription?.textContent ?? '';
	const channelControl = q(
		setup,
		'[data-ran-booster-release-channel-control]'
	);
	const connectSelect = q(form, '[data-ran-booster-connect-select]');
	const advancedSummary = document.querySelector(
		'[data-ran-booster-advanced-source-summary]'
	);
	const branchInput =
		q(form, '[name="ran_booster[branch]"]') ||
		form.elements?.namedItem?.('ran_booster[branch]') ||
		null;

	const TRANSIENT_INSTALL_FIELDS = [
		'ran_booster_release_install_nonce',
		'release_fingerprint',
		'release_artifact_identity',
		'release_artifact_sha256',
		'release_listing_proof',
		'ran_booster_release_install_another',
	];

	const toProviderSet = (list) =>
		new Set(
			Array.isArray(list)
				? list.filter(
						(p) =>
							typeof p === 'string' &&
							/^[a-z][a-z0-9_-]{0,31}$/.test(p)
					)
				: []
		);
	const supportedProviders = toProviderSet(config.supportedProviders);
	const oneShotProviders = toProviderSet(config.oneShotProviders);
	const validFingerprint = (value) =>
		typeof value === 'string' && /^v2:[a-f0-9]{64}$/.test(value);

	let requestSequence = 0;
	let installInspectSequence = 0;
	let selectedRelease = null;
	let userSelectedReleaseId = '';
	let loadedCandidatesKey = '';
	let loadedRepositoryKey = '';
	let releaseSelected = releaseChoice.getAttribute('aria-pressed') === 'true';
	let userSelectedSource = Boolean(
		form.hasAttribute?.('data-ran-booster-attempted') ||
		form.getAttribute?.('data-ran-booster-release-install-failed') === '1'
	);
	let programmaticSourceSwitch = false;
	let installInFlight = false;
	let activeInspectBusy = null;
	let submittingProspectiveInstall = false;
	let handoffSubmitPending = false;
	let installRedirectPending = false;
	let activeInstallRestore = null;
	let activeConnectDialog = null;
	let lastClickedInstallButton = null;
	let discoveryTimer = null;
	let handoffTimer = null;

	const selectedConnectOption = () =>
		connectSelect?.selectedOptions?.[0] || null;
	const connectIdentifier = () => selectedConnectOption()?.value || '';
	const isConnecting = () => connectIdentifier() !== '';
	const connectPackageName = () =>
		selectedConnectOption()?.textContent?.trim() || connectIdentifier();
	const connectWorkingCopyMarker = () =>
		selectedConnectOption()?.getAttribute?.('data-working-copy') || '';
	const setReleaseSelected = (selected) => {
		releaseSelected = Boolean(selected);
		if (branchInput && 'disabled' in branchInput) {
			branchInput.disabled = releaseSelected;
		}
	};
	const releaseChannel = () =>
		q(channelControl, '[data-ran-booster-release-channel]:checked')
			?.value === 'prerelease'
			? 'prerelease'
			: 'stable';
	const includesPrereleases = () => releaseChannel() === 'prerelease';
	const selectedProvider = () =>
		q(form, '.ran-booster-provider-input')?.value || '';
	const providerSupported = () => supportedProviders.has(selectedProvider());
	const policySelectField = () =>
		q(
			form,
			'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"], input[name="ran_booster[deployment_policy]"]'
		) || form.elements?.namedItem?.('ran_booster[deployment_policy]');
	const selectedDeploymentPolicy = () => {
		const raw = String(policySelectField()?.value ?? 'manual').trim();
		return raw === 'disabled' || raw === 'manual' || raw === 'automatic'
			? raw
			: '';
	};
	const isRepositoryFound = () =>
		form.getAttribute('data-ran-booster-repository-found') === '1';
	const hasSubdirectory = () =>
		Boolean(q(form, '[name="ran_booster[subdirectory]"]')?.value?.trim());
	const currentRepositoryKey = () =>
		[
			selectedProvider(),
			q(form, '[name="ran_booster[repository]"]')?.value?.trim() || '',
			q(form, '.ran-booster-credential-input')?.value || '',
		].join('\n');
	const currentCandidatesKey = () =>
		[currentRepositoryKey(), releaseChannel()].join('\n');

	const parseNullableBool = (el, attr) => {
		const raw = el?.getAttribute?.(attr);
		if (raw === '1') {
			return true;
		}
		return raw === '0' ? false : null;
	};
	const readReleaseFromOption = (option) =>
		option && option.value
			? {
					id: String(option.value),
					tag: option.getAttribute?.('data-release-tag') || '',
					version:
						option.getAttribute?.('data-release-version') || '',
					channel: releaseChannel(),
					artifactIdentity:
						option.getAttribute?.('data-artifact-identity') || '',
					artifactSha256:
						option.getAttribute?.('data-artifact-sha256') || '',
					listingProof:
						option.getAttribute?.('data-listing-proof') || '',
					publicationImmutable: parseNullableBool(
						option,
						'data-publication-immutable'
					),
					provenanceVerified: parseNullableBool(
						option,
						'data-provenance-verified'
					),
				}
			: null;

	const emitInstallSummarySync = () => {
		if (
			typeof form.dispatchEvent !== 'function' ||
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
		const pending = installInFlight || submittingProspectiveInstall;
		form.setAttribute?.(
			'data-ran-booster-release-install-blocked',
			blocked || pending ? '1' : '0'
		);
		emitInstallSummarySync();
		if (pending) {
			installActions
				?.querySelectorAll?.('button[type="submit"]')
				?.forEach((button) => {
					button.disabled = true;
				});
		}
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
		srHint.textContent = ` ${__('(opens in a new tab)', 'ran-booster')}`;
		link.replaceChildren(`${label} `, arrow, srHint);
	};

	const syncReleaseImmutabilityWarning = () => {
		const warning = q(
			form,
			'[data-ran-booster-create-release-not-immutable-warning]'
		);
		if (!warning) {
			return;
		}
		const allowMutable =
			warning.getAttribute?.(
				'data-ran-booster-allow-mutable-release-auto-updates'
			) === '1';
		const isNotImmutable = Boolean(
			!allowMutable &&
			releaseSelected &&
			selectedRelease &&
			selectedDeploymentPolicy() === 'automatic' &&
			selectedRelease.publicationImmutable === false
		);
		warning.hidden = !isNotImmutable;
		if (isNotImmutable) {
			const msgEl = q(
				warning,
				'[data-ran-booster-create-release-not-immutable-message]'
			);
			const version = String(selectedRelease.version || '').trim();
			if (msgEl) {
				msgEl.textContent = version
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
			const action = q(
				warning,
				'[data-ran-booster-create-release-not-immutable-action]'
			);
			if (action) {
				const actionsWrap = q(
					warning,
					'[data-ran-booster-ui-notice-actions]'
				);
				const provider = selectedProvider();
				const githubDocsUrl = (
					warning.getAttribute?.(
						'data-ran-booster-github-docs-url'
					) || ''
				).trim();
				const mutableSettingsUrl = (
					warning.getAttribute?.(
						'data-ran-booster-mutable-settings-url'
					) || ''
				).trim();
				let hidden = false;
				if ((provider === '' || provider === 'gh') && githubDocsUrl) {
					action.setAttribute?.('href', githubDocsUrl);
					action.setAttribute?.('target', '_blank');
					action.setAttribute?.('rel', 'noopener noreferrer');
					setExternalActionLinkContent(
						action,
						__('Immutable releases documentation', 'ran-booster')
					);
				} else if (mutableSettingsUrl) {
					action.setAttribute?.('href', mutableSettingsUrl);
					action.removeAttribute?.('target');
					action.removeAttribute?.('rel');
					action.textContent = __(
						'Mutable release auto-update setting',
						'ran-booster'
					);
				} else {
					hidden = true;
				}
				action.hidden = hidden;
				if (actionsWrap) {
					actionsWrap.hidden = hidden;
				}
			}
		}
		updateDescribedBy?.(policySelectField(), warning.id, isNotImmutable);
	};

	const oneShotInstallNonce = () => {
		if (isConnecting() || !oneShotProviders.has(selectedProvider())) {
			return '';
		}
		const policy = selectedDeploymentPolicy();
		const nonces = config.nonces?.installOneShot;
		const nonce =
			policy &&
			nonces &&
			typeof nonces === 'object' &&
			Object.hasOwn(nonces, policy)
				? nonces[policy]
				: '';
		return typeof nonce === 'string' ? nonce : '';
	};

	const setCardBadge = (badgeEl, label, intent = 'informational') => {
		if (!badgeEl) {
			return;
		}
		badgeEl.replaceChildren();
		if (!label) {
			badgeEl.hidden = true;
			return;
		}
		const pill = document.createElement('span');
		pill.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
		pill.setAttribute('data-ran-booster-badge', '');
		pill.setAttribute('data-ran-booster-badge-intent', intent);
		pill.textContent = label;
		badgeEl.append(pill);
		badgeEl.hidden = false;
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
		const fallback =
			staticBranchDescription ||
			__("Follows the repository's default branch.", 'ran-booster');
		const branchName = isRepositoryFound()
			? q(form, '[name="ran_booster[branch]"]')?.value?.trim() || ''
			: '';
		if (!branchName) {
			branchDescription.textContent = fallback;
			return;
		}
		const autoFilled =
			q(
				form,
				'[name="ran_booster[branch_auto_filled_value]"]'
			)?.value?.trim() || '';
		const template =
			!autoFilled || branchName === autoFilled
				? /* translators: %s: repository branch name. */
					__('Follows the default branch, %s', 'ran-booster')
				: /* translators: %s: repository branch name. */
					__('Follows branch %s', 'ran-booster');
		const marker = '__RAN_BRANCH__';
		const parts = sprintf(template, marker).split(marker);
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
			branchDescription.textContent = sprintf(template, branchName);
		}
	};

	const releaseCardSubtitle = (version) => {
		const cleanVersion = String(version || '')
			.trim()
			.replace(/^[vV]+/, '');
		if (!cleanVersion) {
			return staticDescription;
		}
		return sprintf(
			/* translators: 1: release version without leading v; 2: track label (Stable track or Preview track). */
			__('v%1$s · %2$s', 'ran-booster'),
			cleanVersion,
			includesPrereleases()
				? __('Preview track', 'ran-booster')
				: __('Stable track', 'ran-booster')
		);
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

	const updateReleaseCard = (state, visual = null) => {
		const disabled =
			state === 'unsupported' ||
			state === 'subdirectory' ||
			state === 'no_releases';
		const checking = state === 'checking';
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
			checking
		);
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'ran-booster-enhanced-mutation__submitter--busy',
			checking
		);
		toggleSourceChoiceClass(
			releaseChoice,
			releaseCard,
			'ran-booster-update-is-active',
			checking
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
			state === 'unavailable' || disabled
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
		releaseChoice.setAttribute('aria-busy', checking ? 'true' : 'false');
		if (visual) {
			if (choiceDescription) {
				choiceDescription.textContent =
					visual.description ?? staticDescription;
			}
			setCardBadge(
				choiceBadge,
				visual.badge || '',
				visual.badgeIntent || 'informational'
			);
			if (choiceMeta) {
				choiceMeta.textContent = visual.meta || '';
				choiceMeta.hidden = !visual.meta;
			}
		}
		syncReleaseCardAccessibility();
	};

	const updateAdvancedSummary = () => {
		if (!advancedSummary) {
			return;
		}
		advancedSummary.textContent = releaseSelected
			? sprintf(
					/* translators: %s: selected release track. */
					__('Releases · %s', 'ran-booster'),
					includesPrereleases()
						? __('Preview', 'ran-booster')
						: __('Stable', 'ran-booster')
				)
			: sprintf(
					/* translators: %s is the repository branch name. */
					__('Branch · %s', 'ran-booster'),
					q(form, '[name="ran_booster[branch]"]')?.value.trim() ||
						__('repository default', 'ran-booster')
				);
	};

	const setHidden = (el, hidden) => {
		if (el) {
			el.hidden = hidden;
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
		q(
			installErrorNotice,
			'[data-ran-booster-ui-notice-content]'
		)?.replaceChildren();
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
		const host = q(
			installErrorNotice,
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
			updateDescribedBy?.(releaseSelect, releaseFieldError?.id, false);
		}
	};

	const setStatus = (title, description, opts = {}) => {
		if (heading) {
			heading.textContent = title;
		}
		if (message) {
			message.textContent = description;
		}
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

	const resetProspectiveState = (
		state,
		description,
		statusTitle,
		statusBody
	) => {
		selectedRelease = null;
		userSelectedReleaseId = '';
		loadedCandidatesKey = '';
		loadedRepositoryKey = '';
		setReleaseSelected(false);
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseSelectBusy(false);
		if (state === 'waiting') {
			userSelectedSource = false;
			toggleSourceChoiceClass(releaseChoice, releaseCard, 'is-selected');
			releaseChoice.setAttribute('aria-pressed', 'false');
			toggleSourceChoiceClass(branchChoice, branchCard, 'is-selected');
			branchChoice.setAttribute('aria-pressed', 'false');
			syncBranchCardMeta();
		}
		updateReleaseCard(state, { description });
		setStatus(statusTitle, statusBody, { hidden: true });
		setHidden(candidates, true);
		releaseSelect?.replaceChildren();
		setReleaseInstallBlocked(false);
		if (state !== 'waiting') {
			updateAdvancedSummary();
		}
		syncReleaseImmutabilityWarning();
	};

	const showWaitingForRepository = () =>
		resetProspectiveState(
			'waiting',
			staticDescription,
			__('Published releases', 'ran-booster'),
			__(
				'Choose a repository above to load eligible published releases.',
				'ran-booster'
			)
		);

	const forceBranchReason = (state, moveFocus = true) => {
		const releaseWasSelected =
			releaseChoice.getAttribute('aria-pressed') === 'true' ||
			releaseSelected;
		const branchAlreadySelected =
			branchChoice.getAttribute('aria-pressed') === 'true';
		if (state === 'unsupported') {
			resetProspectiveState(
				'unsupported',
				__('Not available for this Git provider.', 'ran-booster'),
				__('Published releases are unavailable', 'ran-booster'),
				__(
					'This Git provider does not expose the complete published-release capability. Use Branch tracking for this repository.',
					'ran-booster'
				)
			);
		} else {
			resetProspectiveState(
				'subdirectory',
				__('Requires the repository root.', 'ran-booster'),
				__('Published releases are unavailable', 'ran-booster'),
				__(
					'Published releases require the repository root. Branch supports the configured subdirectory.',
					'ran-booster'
				)
			);
		}
		if (releaseWasSelected || !branchAlreadySelected) {
			selectSourceCard('branch', moveFocus);
		}
	};

	const setChecking = (checking, phase = 'discover') => {
		if (!checking) {
			return;
		}
		const inspecting = phase === 'inspect';
		updateReleaseCard(
			'checking',
			inspecting
				? null
				: {
						description: staticDescription,
						meta: __('Checking releases…', 'ran-booster'),
					}
		);
		setStatus(
			inspecting
				? __('Validating published release…', 'ran-booster')
				: __('Checking published releases…', 'ran-booster'),
			inspecting
				? __(
						'Booster is downloading and validating the exact release ZIP for review. It will be discarded after inspection.',
						'ran-booster'
					)
				: __(
						'Booster is checking release metadata without downloading a package.',
						'ran-booster'
					),
			{ checking: true, screenReaderOnly: true, hidden: false }
		);
	};

	const postProspectiveFragment = (operation, extra, selector, marker) => {
		const data = new FormData(form);
		for (const key of [
			'ran_booster[action]',
			'ran_booster[branch]',
			'_wpnonce',
			'_wp_http_referer',
		]) {
			data.delete(key);
		}
		data.append('action', config.actions[operation]);
		data.append('expected_type', config.type);
		data.append('release_channel', releaseChannel());
		data.append('_wpnonce', config.nonces[operation]);
		Object.entries(extra || {}).forEach(([key, value]) => {
			data.append(key, String(value));
		});
		return postHtmxFragment(config.ajaxUrl, data, selector, marker);
	};

	const applyProspectiveListFragment = (fragment, opts = {}) => {
		const state = fragment?.getAttribute?.('data-state') || 'unavailable';
		if (state === 'unsupported_provider') {
			forceBranchReason('unsupported', false);
			return;
		}
		if (state === 'available' && releaseSelect) {
			const optionNodes = Array.from(
				fragment.querySelectorAll(
					'[data-ran-booster-prospective-options] option'
				)
			);
			if (optionNodes.length > 0) {
				loadedCandidatesKey = currentCandidatesKey();
				loadedRepositoryKey = currentRepositoryKey();
				clearReleaseFieldError();
				clearInstallErrorNotice();
				setReleaseSelectBusy(false);
				releaseSelect.replaceChildren(...optionNodes);
				const preserved = userSelectedReleaseId
					? optionNodes.find(
							(opt) => String(opt.value) === userSelectedReleaseId
						) || null
					: null;
				if (!preserved) {
					userSelectedReleaseId = '';
				}
				const preferred = preserved || optionNodes[0];
				releaseSelect.value = String(preferred.value);
				selectedRelease = readReleaseFromOption(preferred);
				updateReleaseCard('available', {
					description: releaseCardSubtitle(selectedRelease?.version),
					badge: __('Available', 'ran-booster'),
					badgeIntent: 'stable',
				});
				setStatus(
					fragment.getAttribute('data-status-heading') ||
						__('Releases loaded', 'ran-booster'),
					fragment.getAttribute('data-status-message') || '',
					{ screenReaderOnly: true, hidden: false }
				);
				setHidden(candidates, false);
				setReleaseInstallBlocked(false);
				if (opts.autoSelect && !userSelectedSource) {
					selectSourceCard('release_asset', false);
				}
				syncReleaseImmutabilityWarning();
				emitInstallSummarySync();
				return;
			}
		}

		selectedRelease = null;
		userSelectedReleaseId = '';
		loadedCandidatesKey = '';
		loadedRepositoryKey = '';
		setReleaseSelectBusy(false);
		releaseSelect?.replaceChildren();
		setHidden(candidates, true);
		const statusHeading =
			fragment?.getAttribute?.('data-status-heading') ||
			__('Published releases could not be checked', 'ran-booster');
		if (state === 'no_releases') {
			updateReleaseCard('no_releases', {
				description:
					fragment.getAttribute('data-card-description') ||
					staticDescription,
				badge:
					fragment.getAttribute('data-card-badge') ||
					__('No releases', 'ran-booster'),
				badgeIntent:
					fragment.getAttribute('data-card-badge-intent') || 'none',
			});
			setStatus(
				statusHeading,
				fragment.getAttribute('data-status-message') || '',
				{ retry: false, switchBranch: true, hidden: !releaseSelected }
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

		updateReleaseCard('unavailable', {
			description:
				fragment?.getAttribute?.('data-card-description') ||
				__(
					'Published releases could not be checked right now.',
					'ran-booster'
				),
			badge:
				fragment?.getAttribute?.('data-card-badge') ||
				__('Unavailable', 'ran-booster'),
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
		replaceWithFragmentChildren(
			message,
			q(fragment, '[data-ran-booster-prospective-status-html]'),
			__(
				'Repository access or the Git provider may be temporarily unavailable.',
				'ran-booster'
			)
		);
		setReleaseInstallBlocked(releaseSelected);
		syncReleaseImmutabilityWarning();
	};

	const listCandidates = async (opts = {}) => {
		if (hasSubdirectory()) {
			forceBranchReason('subdirectory', false);
			return;
		}
		if (!providerSupported()) {
			forceBranchReason('unsupported', false);
			return;
		}
		const repository = q(form, '[name="ran_booster[repository]"]');
		if (!repository?.value.trim() || !isRepositoryFound()) {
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
				__(
					'The selected release could not be verified. Try again.',
					'ran-booster'
				)
			);
			return false;
		}
		Object.assign(selectedRelease, {
			fingerprint,
			installNonce,
			workingCopy: fragment.getAttribute('data-working-copy') === '1',
			isOlder: fragment.getAttribute('data-is-older') === '1',
			installedVersion:
				fragment.getAttribute('data-installed-version') || '',
		});
		return true;
	};

	const cancelPendingInspect = () => {
		if (typeof handoffTimer === 'function') {
			handoffTimer();
		}
		if (installInFlight) {
			activeInspectBusy?.restore();
			activeInspectBusy = null;
			installInFlight = false;
		}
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
		syncReleaseImmutabilityWarning();
		if (
			(releaseSelect?.options?.length ||
				releaseSelect?.children?.length ||
				0) > 0 &&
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
		cancelPendingInspect();
		setReleaseSelectBusy(false);
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseInstallBlocked(false);
		updateAdvancedSummary();
		syncReleaseImmutabilityWarning();
	};

	const clearTransientInstallFields = () => {
		TRANSIENT_INSTALL_FIELDS.forEach((name) => {
			const field = form.elements?.namedItem?.(name);
			if (field && 'value' in field) {
				field.value = '';
			}
		});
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
				__(
					'The selected release could not be verified. Try again.',
					'ran-booster'
				)
			);
			return;
		}
		if (
			!install ||
			install.disabled ||
			typeof form.requestSubmit !== 'function'
		) {
			oneShotOptions?.onRestore?.();
			return;
		}
		const ownerDoc = form.ownerDocument || document;
		const ownerWin = ownerDoc?.defaultView || window;
		const injected = [];
		const appendHidden = (name, value) => {
			if (
				!ownerDoc?.createElement ||
				typeof form.appendChild !== 'function'
			) {
				return null;
			}
			const input = ownerDoc.createElement('input');
			input.type = 'hidden';
			input.name = name;
			input.value = String(value);
			form.appendChild(input);
			injected.push(input);
			return input;
		};
		const values = {
			release_id: selectedRelease.id,
			release_tag: selectedRelease.tag,
			release_fingerprint: oneShotNonce
				? ''
				: selectedRelease.fingerprint,
			release_artifact_identity: oneShotNonce
				? selectedRelease.artifactIdentity || ''
				: '',
			release_artifact_sha256: oneShotNonce
				? selectedRelease.artifactSha256 || ''
				: '',
			release_listing_proof: oneShotNonce
				? selectedRelease.listingProof || ''
				: '',
			ran_booster_release_install_nonce: oneShotNonce
				? oneShotNonce
				: selectedRelease.installNonce,
			release_channel: selectedRelease.channel,
			ran_booster_release_install_another:
				!connectOptions?.connect && installAnother ? '1' : '',
		};
		for (const [name, value] of Object.entries(values)) {
			const field = form.elements.namedItem(name);
			if (!field) {
				if (
					value !== '' &&
					(name === 'release_artifact_identity' ||
						name === 'release_artifact_sha256' ||
						name === 'release_listing_proof')
				) {
					appendHidden(name, value);
				}
				continue;
			}
			if (field.type === 'checkbox') {
				field.checked = String(value) === 'prerelease';
			} else {
				field.value = String(value);
			}
		}
		const modeField =
			q(form, 'input[name="ran_booster_release_install_mode"]') ||
			(oneShotNonce
				? form.elements?.namedItem?.('ran_booster_release_install_mode')
				: null);
		const modeFieldPreviousValue = modeField ? modeField.value : null;
		if (oneShotNonce) {
			if (modeField) {
				modeField.value = 'one_shot';
			} else {
				appendHidden('ran_booster_release_install_mode', 'one_shot');
			}
		} else if (modeField) {
			modeField.value = '';
		}
		const confirmReplaceCheckbox = q(
			form,
			'input[name="ran_booster[confirm_replace]"]'
		);
		const confirmReplaceWasChecked =
			confirmReplaceCheckbox?.checked === true;
		if (connectOptions?.connect) {
			if (connectOptions.confirmReplace) {
				if (confirmReplaceCheckbox) {
					confirmReplaceCheckbox.checked = true;
				} else {
					appendHidden('ran_booster[confirm_replace]', '1');
				}
			} else if (confirmReplaceCheckbox) {
				confirmReplaceCheckbox.checked = false;
			}
			if (connectOptions.confirmOlder) {
				appendHidden('ran_booster[confirm_older]', '1');
			}
		}
		const branchAction = form.elements.namedItem('ran_booster[action]');
		const branchActionWasDisabled = branchAction?.disabled === true;
		const createPostUrl = form.getAttribute('hx-post');
		const createSwap = form.getAttribute('hx-swap');
		appendHidden(
			'action',
			config.actions?.install || 'ran_booster_release_install'
		);

		let restored = false;
		const restoreForm = () => {
			if (restored) {
				return;
			}
			restored = true;
			submittingProspectiveInstall = false;
			handoffSubmitPending = false;
			installRedirectPending = false;
			if (activeInstallRestore === restoreForm) {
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
			injected.forEach((input) => input?.remove?.());
			window.htmx?.process?.(form);
			if (branchAction && 'disabled' in branchAction) {
				branchAction.disabled = branchActionWasDisabled;
			}
			if (modeField && modeFieldPreviousValue !== null) {
				modeField.value = modeFieldPreviousValue;
			}
			if (oneShotNonce) {
				clearTransientInstallFields();
			}
			if (confirmReplaceCheckbox) {
				confirmReplaceCheckbox.checked = confirmReplaceWasChecked;
			}
			oneShotOptions?.onRestore?.();
			for (const [evt, fn] of [
				['htmx:beforeOnLoad', markInstallRedirectPending],
				['htmx:afterRequest', handleInstallOutcome],
				['htmx:sendError', handleInstallOutcome],
				['htmx:timeout', handleInstallOutcome],
				['htmx:sendAbort', restoreForm],
				['htmx:beforeRequest', restoreOnCancel],
			]) {
				form.removeEventListener?.(evt, fn);
			}
			ownerDoc?.removeEventListener?.(
				'htmx:beforeRequest',
				restoreOnCancel
			);
			ownerWin?.removeEventListener?.('pageshow', restoreOnPageShow);
		};
		function markInstallRedirectPending(requestEvent) {
			const target = requestEvent?.detail?.elt || requestEvent?.target;
			const xhr = requestEvent?.detail?.xhr;
			const redirectUrl = xhr?.getResponseHeader?.('HX-Redirect');
			if (
				!requestEvent?.defaultPrevented &&
				(!target || target === form) &&
				xhr &&
				xhr.status >= 200 &&
				xhr.status < 300 &&
				!xhr.getResponseHeader?.('HX-Location')?.trim() &&
				typeof redirectUrl === 'string' &&
				redirectUrl.trim() !== ''
			) {
				installRedirectPending = true;
			}
		}
		function handleInstallOutcome(requestEvent) {
			const target = requestEvent?.detail?.elt || requestEvent?.target;
			if (target && target !== form) {
				return;
			}
			const responseStatus = requestEvent?.detail?.xhr?.status;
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
			const redirectUrl =
				requestEvent?.detail?.xhr?.getResponseHeader?.('HX-Redirect');
			if (
				!failed &&
				typeof redirectUrl === 'string' &&
				redirectUrl.trim() !== ''
			) {
				installRedirectPending = true;
				return;
			}
			if (failed) {
				activeConnectDialog?.teardown?.();
				activeConnectDialog = null;
			}
			restoreForm();
			if (failed) {
				showInstallErrorNotice(
					connectOptions?.connect
						? __(
								'Could not confirm whether the connection completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
								'ran-booster'
							)
						: __(
								'Could not confirm whether the installation completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
								'ran-booster'
							),
					'',
					{ focus: true }
				);
			}
		}
		function restoreOnPageShow(pageShowEvent) {
			if (!pageShowEvent?.persisted) {
				return;
			}
			installInspectSequence += 1;
			restoreForm();
			clearTransientInstallFields();
			setReleaseInstallBlocked(releaseSelected && !selectedRelease);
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
		for (const [evt, fn] of [
			['htmx:beforeOnLoad', markInstallRedirectPending],
			['htmx:afterRequest', handleInstallOutcome],
			['htmx:sendError', handleInstallOutcome],
			['htmx:timeout', handleInstallOutcome],
			['htmx:sendAbort', restoreForm],
			['htmx:beforeRequest', restoreOnCancel],
		]) {
			form.addEventListener(evt, fn);
		}
		ownerDoc?.addEventListener?.('htmx:beforeRequest', restoreOnCancel);
		ownerWin?.addEventListener?.('pageshow', restoreOnPageShow);
		installRedirectPending = false;
		activeInstallRestore = restoreForm;
		submittingProspectiveInstall = true;
		handoffSubmitPending = true;

		let handoffEvent = null;
		let handoffHtmxStarted = false;
		const trackHandoffSubmit = (e) => {
			handoffEvent = e;
		};
		const trackHandoffBeforeSend = (e) => {
			if ((e?.detail?.elt || e?.target) === form) {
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
			handoffSubmitPending = false;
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
		const busyStatus = q(form, '[data-ran-booster-submit-busy-status]');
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
		const tpl = q(fragment, '[data-ran-booster-connect-dialog-template]');
		let host =
			q(
				form.parentElement,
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
			for (const attr of [
				'data-ran-booster-dialog-title',
				'data-ran-booster-dialog-description',
				'data-ran-booster-dialog-tone',
			]) {
				clone.setAttribute(attr, tpl.getAttribute(attr) || '');
			}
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
				const confirmBtn = q(
					dialog.footer,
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
						__('Connecting…', 'ran-booster')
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
			__(
				'The confirmation dialog could not be opened. Reload the page and try again. No files were changed.',
				'ran-booster'
			)
		);
	};

	const yieldMacrotask = () =>
		new Promise((resolve) => {
			let settled = false;
			const setT = window.setTimeout || setTimeout;
			const clearT = window.clearTimeout || clearTimeout;
			const finish = () => {
				if (settled) {
					return;
				}
				settled = true;
				if (handoffTimer === cancel) {
					handoffTimer = null;
				}
				resolve();
			};
			const timerId = setT(finish, 0);
			const cancel = () => {
				clearT(timerId);
				finish();
			};
			handoffTimer = cancel;
		});

	const inspectAndInstallRelease = async (event) => {
		if (handoffSubmitPending && install && event.submitter === install) {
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
				__('Choose a release before installing.', 'ran-booster')
			);
			return;
		}
		const submitter =
			event.submitter ||
			lastClickedInstallButton ||
			q(installActions, 'button[type="submit"]');
		const connecting = isConnecting();
		const installAnother =
			!connecting &&
			submitter?.getAttribute?.('name') ===
				'ran_booster[install_another]' &&
			submitter?.value === '1';
		installInFlight = true;
		clearReleaseFieldError();
		clearInstallErrorNotice();

		const oneShotNonce = connecting ? '' : oneShotInstallNonce();
		if (oneShotNonce) {
			const busy = setInstallSubmitBusy(
				submitter,
				__('Installing…', 'ran-booster')
			);
			activeInspectBusy = busy;
			const restoreBusy = () => {
				if (activeInspectBusy === busy) {
					busy.restore();
					activeInspectBusy = null;
				}
			};
			const sequence = ++requestSequence;
			const inspectSequence = ++installInspectSequence;
			await yieldMacrotask();
			if (
				form.isConnected === false ||
				!releaseSelected ||
				sequence !== requestSequence ||
				inspectSequence !== installInspectSequence ||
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
			__('Checking release…', 'ran-booster')
		);
		activeInspectBusy = busy;
		const sequence = ++requestSequence;
		const inspectSequence = ++installInspectSequence;
		const providerSelect = q(form, '.ran-booster-provider-input');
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
			inspectSequence !== installInspectSequence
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
			busy.updateLabel(__('Installing…', 'ran-booster'));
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
			setDisclosureOpen?.(releaseDisclosure, true);
			setHidden(candidates, false);
			if (releaseFieldErrorText) {
				replaceWithFragmentChildren(
					releaseFieldErrorText,
					q(fragment, '[data-ran-booster-prospective-error-html]')
				);
			}
			setHidden(releaseFieldError, false);
			setHidden(
				releaseFieldActions,
				fragment.getAttribute('data-show-switch-branch') !== '1'
			);
			if (releaseSelect) {
				releaseSelect.setAttribute?.('aria-invalid', 'true');
				updateDescribedBy?.(
					releaseSelect,
					releaseFieldError?.id,
					true,
					true
				);
				releaseSelect.focus?.();
			}
			window.ranBoosterAnnounce?.(
				(releaseFieldErrorText?.textContent || '').trim(),
				'assertive'
			);
			return;
		}
		showInstallErrorNotice(
			q(fragment, '[data-ran-booster-prospective-error-html]'),
			htmxFragmentError(
				result.status,
				__(
					'The selected release could not be checked. Try again or choose another release.',
					'ran-booster'
				)
			)
		);
	};

	const scheduleDiscovery = (opts = {}) => {
		requestSequence += 1;
		cancelPendingInspect();
		const refreshInPlace =
			Boolean(candidates && !candidates.hidden) &&
			Boolean(loadedRepositoryKey) &&
			loadedRepositoryKey === currentRepositoryKey();
		selectedRelease = null;
		loadedCandidatesKey = '';
		if (!refreshInPlace) {
			loadedRepositoryKey = '';
			userSelectedReleaseId = '';
		}
		clearReleaseFieldError();
		clearInstallErrorNotice();
		syncBranchCardMeta();
		updateAdvancedSummary();
		syncReleaseImmutabilityWarning();
		if (discoveryTimer) {
			window.clearTimeout(discoveryTimer);
			discoveryTimer = null;
		}
		if (!isRepositoryFound()) {
			showWaitingForRepository();
			return;
		}
		if (hasSubdirectory()) {
			forceBranchReason('subdirectory', false);
			return;
		}
		if (!providerSupported()) {
			forceBranchReason('unsupported', false);
			return;
		}
		if (!q(form, '[name="ran_booster[repository]"]')?.value.trim()) {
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
		cancelPendingInspect();
		const opt =
			releaseSelect.selectedOptions?.[0] ||
			Array.from(
				releaseSelect.options || releaseSelect.children || []
			).find((o) => String(o.value) === releaseSelect.value) ||
			null;
		selectedRelease = readReleaseFromOption(opt);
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
		userSelectedReleaseId = selectedRelease ? selectedRelease.id : '';
		if (selectedRelease) {
			updateReleaseCard('available', {
				description: releaseCardSubtitle(selectedRelease.version),
				badge: __('Available', 'ran-booster'),
				badgeIntent: 'stable',
			});
		}
		clearReleaseFieldError();
		clearInstallErrorNotice();
		setReleaseInstallBlocked(!selectedRelease);
		syncReleaseImmutabilityWarning();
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
			installActions
				?.querySelectorAll?.('button[type="submit"]')
				?.forEach((button) => {
					button.disabled = true;
				});
		}
	});
	switchBranch?.addEventListener('click', () =>
		selectSourceCard('branch', true)
	);
	releaseFieldSwitchBranch?.addEventListener('click', () => {
		clearReleaseFieldError();
		selectSourceCard('branch', true);
	});
	retry?.addEventListener('click', () =>
		listCandidates({ autoSelect: false })
	);
	install?.addEventListener('click', (event) => {
		if (submittingProspectiveInstall) {
			event.preventDefault();
			return;
		}
		installRelease(event);
	});
	const syncInstallChannelBadge = () => {
		const channelInput = q(
			channelControl,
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
	const navigation =
		form.ownerDocument?.defaultView?.navigation || window.navigation;
	const cleanupCreateWorkflow = () => {
		requestSequence += 1;
		cancelPendingInspect();
		activeConnectDialog?.teardown?.();
		activeConnectDialog = null;
		installRedirectPending = false;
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
		navigation?.removeEventListener?.('navigateerror', handleNavigateError);
		if (activeCreateReleaseCleanup === cleanupCreateWorkflow) {
			activeCreateReleaseCleanup = null;
		}
	};
	// Restore busy buttons and temporary HTMX form mutations if an authoritative HX-Redirect aborts.
	function handleNavigateError() {
		if (form.isConnected === false) {
			cleanupCreateWorkflow();
			return;
		}
		if (!installRedirectPending) {
			return;
		}
		installRedirectPending = false;
		activeInstallRestore?.();
		if (activeInspectBusy) {
			activeInspectBusy.restore();
			activeInspectBusy = null;
		}
		submittingProspectiveInstall = false;
		handoffSubmitPending = false;
		setReleaseInstallBlocked(releaseSelected && !selectedRelease);
	}
	function handlePageShow(event) {
		if (!event?.persisted) {
			return;
		}
		if (form.isConnected === false) {
			cleanupCreateWorkflow();
			return;
		}
		installInspectSequence += 1;
		cancelPendingInspect();
		activeConnectDialog?.teardown?.();
		activeConnectDialog = null;
		installRedirectPending = false;
		activeInstallRestore?.();
		submittingProspectiveInstall = false;
		handoffSubmitPending = false;
		setReleaseInstallBlocked(releaseSelected && !selectedRelease);
		const staleMode = q(
			form,
			'input[name="ran_booster_release_install_mode"]'
		);
		if (staleMode) {
			staleMode.value = '';
		}
		clearTransientInstallFields();
	}
	function handleRepositoryContextChanged(event) {
		if (form.isConnected === false) {
			cleanupCreateWorkflow();
			return;
		}
		if ((event?.detail?.reason || '') === 'branch') {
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
	if (navigation && typeof navigation.addEventListener === 'function') {
		navigation.addEventListener(
			'navigateerror',
			handleNavigateError,
			lifecycle ? { signal: lifecycle.signal } : undefined
		);
	}

	const repositoryContextChanged = (event) => {
		if (
			event.target?.matches(
				'.ran-booster-deployment-policy-input, [name="ran_booster[deployment_policy]"]'
			)
		) {
			syncReleaseImmutabilityWarning();
			return;
		}
		if (event.target?.matches('.ran-booster-branch-input')) {
			syncBranchCardMeta();
			updateAdvancedSummary();
			return;
		}
		if (
			event.target?.matches(
				'[name="ran_booster[subdirectory]"], .ran-booster-provider-input, .ran-booster-credential-input, .ran-booster-repository-input'
			)
		) {
			scheduleDiscovery({ autoSelect: false });
		}
	};
	form.addEventListener('input', repositoryContextChanged);
	form.addEventListener('change', repositoryContextChanged);
	form.addEventListener('reset', () => {
		(window.setTimeout || setTimeout)(syncInstallChannelBadge, 0);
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
			? q(channelControl, '[data-ran-booster-release-channel]')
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
	const handleCreateSwap = (event) => {
		const targetId = event.detail?.target?.id || '';
		const eltId = event.detail?.elt?.id || '';
		if (
			targetId === 'wpbody-content' ||
			eltId === 'wpbody-content' ||
			targetId === 'ran-booster-package-create-region' ||
			eltId === 'ran-booster-package-create-region'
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
