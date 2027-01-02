/**
 * Managed package list and create/edit admin interactions, leave guards, and HTMX history restore.
 * Owns `#ran-booster-package-edit-form`, `#ran-booster-package-create-form`, bulk controls,
 * source/policy controls, confirmed removals, and update progress polling.
 */
(function () {
	'use strict';
	const { __, _n, _x, sprintf } = wp.i18n;
	let packageLeaveState;
	let packageLeaveForm;
	let packageSaveAndCheckSync;
	const submittedPackageFingerprints = new WeakMap();
	const liveBoundNodes = new WeakSet();
	const restoredBoundSelectors = [
		[
			'#ran-booster-package-edit-form, #ran-booster-package-create-form',
			'ranBoosterLeaveGuardBound',
		],
		[
			'#ran-booster-package-edit-form, #ran-booster-package-create-form',
			'ranBoosterSourceUnsavedGuardBound',
		],
		[
			'#ran-booster-package-edit-form, #ran-booster-package-create-form',
			'ranBoosterSaveAndCheckBound',
		],
		[
			'.ran-booster-deployment-policy-field',
			'ranBoosterOperationControlsBound',
		],
		['[data-ran-booster-save-and-check]', 'ranBoosterSaveAndCheckBound'],
		[
			'[data-ran-booster-readopt-shortcut]',
			'ranBoosterReadoptShortcutBound',
		],
		[
			'[data-ran-booster-confirmed-package-removal]',
			'ranBoosterPackageRemovalBound',
		],
		[
			'[data-ran-booster-package-create="1"]',
			'ranBoosterSourceControlsBound',
		],
		['[data-ran-booster-source-controls]', 'ranBoosterSourceTabsBound'],
		[
			'[data-ran-booster-ui-disclosure="package-branch-settings"]',
			'ranBoosterBranchSettingsDisclosureBound',
		],
		['[data-ran-booster-bulk-form]', 'ranBoosterBulkControlsBound'],
	];

	function toggleDescribedBy(control, id, add) {
		if (!id || typeof control?.getAttribute !== 'function') {
			return;
		}
		const ids = (control.getAttribute('aria-describedby') || '')
			.split(/\s+/)
			.filter((token) => token && token !== id);
		if (add) {
			ids.push(id);
		}
		if (ids.length) {
			control.setAttribute?.('aria-describedby', ids.join(' '));
		} else {
			control.removeAttribute?.('aria-describedby');
		}
	}

	function queryRestoredNodes(selector) {
		const nodes =
			typeof document.querySelectorAll === 'function'
				? Array.from(document.querySelectorAll(selector))
				: [];
		return nodes.length
			? nodes
			: [document.querySelector?.(selector)].filter(Boolean);
	}

	function recordBoundNodes() {
		restoredBoundSelectors.forEach(function ([selector, flag]) {
			queryRestoredNodes(selector).forEach(function (node) {
				if (node?.dataset?.[flag] === 'true') {
					liveBoundNodes.add(node);
				}
			});
		});
	}

	document.addEventListener('click', handleDeploymentPolicyFocusClick);
	document.addEventListener(
		'invalid',
		(event) => {
			revealBranchSettingsDisclosure(event.target);
		},
		true
	);

	document.addEventListener('ran-booster:enhanced-mutation-idle', (event) => {
		packageSaveAndCheckSync?.(event.detail?.target);
	});

	document.addEventListener(
		'htmx:beforeRequest',
		(event) => {
			const elt = event.detail?.elt || event.target;
			const xhr = event.detail?.xhr;
			if (
				!xhr ||
				!packageLeaveState ||
				!elt?.hasAttribute?.(
					'data-ran-booster-package-settings-save'
				) ||
				(elt.form || elt) !== packageLeaveForm
			) {
				return;
			}
			submittedPackageFingerprints.set(
				xhr,
				packageLeaveState.fingerprint()
			);
		},
		true
	);

	document.addEventListener('ran-booster:package-settings-saved', (event) => {
		const target = event.detail?.target;
		const xhr = event.detail?.xhr;
		if (
			!xhr ||
			!packageLeaveState ||
			(target?.form || target) !== packageLeaveForm
		) {
			return;
		}
		const saved = submittedPackageFingerprints.get(xhr);
		if (saved !== undefined) {
			packageLeaveState.markSaved(saved);
			packageSaveAndCheckSync?.(target);
		}
	});

	// Suppress the dirty-form leave guard before HTMX navigates on a 2xx HX-Redirect.
	document.addEventListener('htmx:beforeOnLoad', (event) => {
		const xhr = event.detail?.xhr;
		const elt = event.detail?.elt || event.target;
		const sourceForm = elt?.form || elt;
		const suppressesLeaveGuard =
			sourceForm === packageLeaveForm ||
			Boolean(
				sourceForm?.hasAttribute?.(
					'data-ran-booster-suppresses-leave-guard'
				)
			);
		if (
			event.defaultPrevented ||
			!xhr ||
			!packageLeaveState ||
			!packageLeaveForm ||
			!suppressesLeaveGuard
		) {
			return;
		}
		const redirectUrl = xhr.getResponseHeader?.('HX-Redirect');
		if (
			xhr.status >= 200 &&
			xhr.status < 300 &&
			!xhr.getResponseHeader?.('HX-Location')?.trim() &&
			typeof redirectUrl === 'string' &&
			redirectUrl.trim() !== ''
		) {
			packageLeaveState.submitting = true;
		}
	});

	window.wp.domReady(function () {
		consumeAdvancedSettingsOpenRequest();
		initPackageAdmin();
	});

	document.addEventListener('htmx:afterSwap', function (event) {
		if (event.detail?.target?.id === 'wpbody-content') {
			consumeAdvancedSettingsOpenRequest();
			initPackageAdmin();
		} else if (
			event.detail?.target?.id === 'ran-booster-package-edit-region'
		) {
			initPackageAdmin();
		}
	});

	// History restores replace DOM subtrees with clones whose data attributes survive, but listeners do not.
	document.addEventListener('htmx:historyRestore', function () {
		restoredBoundSelectors.forEach(function ([selector, flag]) {
			queryRestoredNodes(selector).forEach(function (node) {
				if (node?.dataset && !liveBoundNodes.has(node)) {
					delete node.dataset[flag];
				}
			});
		});
		initPackageAdmin();
	});

	function consumeAdvancedSettingsOpenRequest() {
		const url = new URL(window.location.href);
		if (!url.searchParams.has('ran_booster_open_advanced')) {
			return;
		}

		url.searchParams.delete('ran_booster_open_advanced');
		window.history.replaceState(window.history.state, '', url);
	}

	function initPackageAdmin() {
		initBulkPackageControls();
		initPackageMutationForms();
		initPackageOperationControls();
		initPackageSourceControls();
		initBranchSettingsDisclosure();
		initPackageLeaveGuard();
		initPackageSourceUnsavedGuard();
		initPackageSaveAndCheck();
		initPackageRowReinstallTooltips();
		initConfirmedPackageRemovals();
		initReadoptShortcuts();
		initPackageUpdateProgress();
		recordBoundNodes();
	}

	function openDisclosureHost(host) {
		if (!host) {
			return false;
		}
		const trigger = host.querySelector?.(
			'[role="button"][aria-expanded], button[aria-expanded], [role="button"]'
		);
		if (trigger?.getAttribute?.('aria-expanded') === 'false') {
			trigger.click?.();
			return true;
		}
		const details = host.querySelector?.(
			':scope > details:not([open]), details:not([open])'
		);
		if (!trigger && details) {
			details.open = true;
			return true;
		}
		return false;
	}

	function revealBranchSettingsDisclosure(element) {
		return openDisclosureHost(
			element?.closest?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"], [data-ran-booster-ui-disclosure="package-branch-advanced"]'
			)
		);
	}

	function initBranchSettingsDisclosure() {
		document
			.querySelectorAll?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"]'
			)
			?.forEach(function (host) {
				if (
					host.dataset?.ranBoosterBranchSettingsDisclosureBound ===
					'true'
				) {
					return;
				}
				if (host.dataset) {
					host.dataset.ranBoosterBranchSettingsDisclosureBound =
						'true';
				}
				const inputs = Array.from(
					host.querySelectorAll(
						'.ran-booster-branch-input, .ran-booster-subdirectory-input'
					)
				);
				inputs.forEach(function (input) {
					const initial = (
						input.defaultValue ??
						input.value ??
						''
					).trim();
					const sync = function () {
						const changed = (input.value || '').trim() !== initial;
						const invalid =
							input.getAttribute?.('aria-invalid') === 'true';
						if (changed || invalid) {
							revealBranchSettingsDisclosure(input);
						}
					};
					input.addEventListener('input', sync);
					input.addEventListener('change', sync);
					sync();
				});
			});
	}

	function initPackageRowReinstallTooltips() {
		const sync = function () {
			if (window.ranBoosterReasonTooltipInitialized !== true) {
				return;
			}
			document
				.querySelectorAll?.(
					'.ran-booster-package-row__update-form [data-ran-booster-reason-tooltip] [data-ran-booster-update-button]'
				)
				?.forEach(function (button) {
					if (
						button.getAttribute('aria-disabled') !== 'true' ||
						button.getAttribute('aria-busy') === 'true'
					) {
						return;
					}
					button.disabled = false;
					button.removeAttribute('title');
				});
		};

		if (window.ranBoosterReasonTooltipInitialized !== true) {
			document.addEventListener(
				'ran-booster:reason-tooltip-ready',
				sync,
				{ once: true }
			);
		}
		sync();
	}

	function initPackageLeaveGuard() {
		const form = document.querySelector(
			'#ran-booster-package-edit-form, #ran-booster-package-create-form'
		);
		if (!form) {
			packageLeaveForm = undefined;
			packageLeaveState = undefined;
			packageSaveAndCheckSync = undefined;
			return;
		}
		if (form.dataset.ranBoosterLeaveGuardBound === 'true') {
			return;
		}
		form.dataset.ranBoosterLeaveGuardBound = 'true';
		packageLeaveForm = form;
		packageSaveAndCheckSync = undefined;
		const editableControls = () =>
			Array.from(form.elements).filter(
				(control) =>
					(!control.disabled ||
						control.hasAttribute?.(
							'data-ran-booster-busy-disabled'
						)) &&
					control.name?.startsWith('ran_booster[') &&
					!['hidden', 'button', 'submit', 'reset', 'image'].includes(
						control.type
					)
			);
		const controlValue = (control) =>
			['checkbox', 'radio'].includes(control.type)
				? control.checked
				: control.value;
		const fingerprint = () =>
			JSON.stringify(
				editableControls().map((control) => [
					control.name,
					controlValue(control),
				])
			);
		const expectedValue = (name) => {
			if (!name.startsWith('ran_booster[') || !name.endsWith(']')) {
				return undefined;
			}
			const field = name.slice('ran_booster['.length, -1);
			const expectedName = `ran_booster[expected_${field}]`;
			const expected =
				typeof form.elements.namedItem === 'function'
					? form.elements.namedItem(expectedName)
					: Array.from(form.elements).find(
							(item) => item.name === expectedName
						);
			return typeof expected?.value === 'string'
				? expected.value
				: undefined;
		};
		let attempted = form.hasAttribute('data-ran-booster-attempted');
		let initial = attempted
			? JSON.stringify(
					editableControls().map((control) => {
						const expected = expectedValue(control.name);
						return [
							control.name,
							expected !== undefined
								? expected
								: controlValue(control),
						];
					})
				)
			: fingerprint();
		packageLeaveState = {
			fingerprint,
			changed: () => fingerprint() !== initial,
			dirty: () => attempted || fingerprint() !== initial,
			markSaved: (savedFingerprint) => {
				initial = savedFingerprint;
				attempted = false;
			},
			submitting: false,
		};
		const state = packageLeaveState;
		form.addEventListener('submit', (event) => {
			queueMicrotask(() => {
				state.submitting = !event.defaultPrevented;
			});
		});
	}

	function initPackageSaveAndCheck() {
		const settingsForm = document.querySelector(
			'#ran-booster-package-edit-form'
		);
		const saveButton = document.querySelector(
			'[data-ran-booster-package-settings-save]'
		);
		const buttons = Array.from(
			document.querySelectorAll?.('[data-ran-booster-save-and-check]') ||
				[]
		).filter(function (button) {
			return (
				!button.disabled &&
				button.getAttribute('aria-disabled') !== 'true'
			);
		});

		if (!settingsForm || !saveButton || !buttons.length) {
			packageSaveAndCheckSync = undefined;
			return;
		}
		if (
			settingsForm.dataset?.ranBoosterSaveAndCheckBound === 'true' ||
			packageLeaveForm !== settingsForm ||
			typeof packageLeaveState?.changed !== 'function'
		) {
			return;
		}

		if (settingsForm.dataset) {
			settingsForm.dataset.ranBoosterSaveAndCheckBound = 'true';
		}

		const saveLabel = __('Save and check', 'ran-booster');
		const saveBusyLabel = () =>
			saveButton.getAttribute('data-ran-booster-busy-label') ||
			__('Saving…', 'ran-booster');
		const saveBusyMessage = () =>
			saveButton.getAttribute('data-ran-booster-busy-message') ||
			__(
				'Saving package settings. This can take a few seconds.',
				'ran-booster'
			);
		const shouldSaveAndCheck = () =>
			!saveButton.disabled &&
			saveButton.getAttribute('aria-disabled') !== 'true' &&
			packageLeaveState.changed();

		const states = buttons.map(function (button) {
			if (!button.hasAttribute('data-ran-booster-check-label')) {
				button.setAttribute(
					'data-ran-booster-check-label',
					button.textContent
				);
			}
			if (!button.hasAttribute('data-ran-booster-check-busy-label')) {
				button.setAttribute(
					'data-ran-booster-check-busy-label',
					button.getAttribute('data-ran-booster-busy-label') || ''
				);
			}
			if (!button.hasAttribute('data-ran-booster-check-busy-message')) {
				button.setAttribute(
					'data-ran-booster-check-busy-message',
					button.getAttribute('data-ran-booster-busy-message') || ''
				);
			}
			return {
				button,
				checkLabel:
					button.getAttribute('data-ran-booster-check-label') ||
					button.textContent,
				checkBusyLabel:
					button.getAttribute('data-ran-booster-check-busy-label') ||
					'',
				checkBusyMessage:
					button.getAttribute(
						'data-ran-booster-check-busy-message'
					) || '',
				morphed: null,
			};
		});

		const syncButton = function (entry) {
			const { button } = entry;
			if (button.getAttribute('aria-busy') === 'true') {
				return Boolean(entry.morphed);
			}
			const morph = shouldSaveAndCheck();
			if (morph === entry.morphed) {
				return morph;
			}
			entry.morphed = morph;
			const nextLabel = morph ? saveLabel : entry.checkLabel;
			if (button.textContent !== nextLabel) {
				button.textContent = nextLabel;
			}
			const setOrRemove = (attr, value) =>
				value
					? button.setAttribute(attr, value)
					: button.removeAttribute(attr);
			setOrRemove(
				'data-ran-booster-busy-label',
				morph ? saveBusyLabel() : entry.checkBusyLabel
			);
			setOrRemove(
				'data-ran-booster-busy-message',
				morph ? saveBusyMessage() : entry.checkBusyMessage
			);
			return morph;
		};

		const syncAll = function () {
			states.forEach(syncButton);
		};

		packageSaveAndCheckSync = function (target) {
			if (
				target &&
				(target === saveButton ||
					target === settingsForm ||
					states.some(
						({ button }) =>
							target === button ||
							target === button.form ||
							target === button.closest?.('form')
					))
			) {
				syncAll();
			}
		};

		const dispatch = (name, detail) => {
			if (
				typeof document.dispatchEvent === 'function' &&
				typeof window?.CustomEvent === 'function'
			) {
				document.dispatchEvent(
					new window.CustomEvent(name, { detail })
				);
			}
		};

		states.forEach(function (entry) {
			const { button } = entry;
			if (button.dataset?.ranBoosterSaveAndCheckBound === 'true') {
				return;
			}
			if (button.dataset) {
				button.dataset.ranBoosterSaveAndCheckBound = 'true';
			}
			button.addEventListener('click', function (event) {
				if (
					saveButton.getAttribute('aria-busy') === 'true' ||
					button.getAttribute('aria-busy') === 'true'
				) {
					event.preventDefault();
					event.stopImmediatePropagation?.();
					return;
				}
				if (!syncButton(entry)) {
					return;
				}
				event.preventDefault();
				event.stopImmediatePropagation?.();
				if (
					typeof window?.htmx?.trigger === 'function' &&
					saveButton.hasAttribute?.('hx-post')
				) {
					dispatch('ran-booster:package-save-submitter', {
						target: saveButton,
						submitter: button,
					});
					try {
						window.htmx.trigger(saveButton, 'click');
					} finally {
						dispatch('ran-booster:package-save-submitter', {
							target: saveButton,
							submitter: null,
						});
					}
					return;
				}
				dispatch('ran-booster:native-submit-busy', {
					form: settingsForm,
					mode: 'arm',
					submitter: button,
				});
				try {
					settingsForm.requestSubmit?.(saveButton);
				} finally {
					dispatch('ran-booster:native-submit-busy', {
						form: settingsForm,
						mode: 'arm',
						submitter: null,
					});
				}
			});
		});

		settingsForm.addEventListener('input', syncAll);
		settingsForm.addEventListener('change', syncAll);
		settingsForm.addEventListener(
			'ran-booster:repository-context-changed',
			syncAll
		);
		Array.from(settingsForm.elements || []).forEach(function (control) {
			if (
				control.disabled ||
				!control.name?.startsWith('ran_booster[') ||
				['hidden', 'button', 'submit', 'reset', 'image'].includes(
					control.type
				) ||
				settingsForm.contains?.(control)
			) {
				return;
			}
			control.addEventListener('input', syncAll);
			control.addEventListener('change', syncAll);
		});

		syncAll();
	}

	const resetPackageLeaveSubmitting = () => {
		if (packageLeaveState) {
			packageLeaveState.submitting = false;
		}
	};

	window.addEventListener('pageshow', resetPackageLeaveSubmitting);

	// Restore dirty-form protection if an authoritative redirect is aborted.
	if (
		window.navigation &&
		typeof window.navigation.addEventListener === 'function'
	) {
		window.navigation.addEventListener(
			'navigateerror',
			resetPackageLeaveSubmitting
		);
	}

	window.addEventListener('beforeunload', (event) => {
		if (
			packageLeaveState &&
			!packageLeaveState.submitting &&
			packageLeaveState.dirty()
		) {
			event.preventDefault();
			event.returnValue = '';
		}
	});

	function initPackageSourceControls() {
		document
			.querySelectorAll?.('[data-ran-booster-package-create="1"]')
			?.forEach(function (form) {
				if (form.dataset?.ranBoosterSourceControlsBound === 'true') {
					return;
				}

				const repository = form.querySelector(
					'.ran-booster-repository-input'
				);
				const sourceControls = form.querySelector(
					'[data-ran-booster-source-controls]'
				);
				const installActions = form.querySelector(
					'[data-ran-booster-branch-install-actions]'
				);

				if (!repository || !sourceControls || !installActions) {
					return;
				}

				const guidance = form.querySelector(
					'[data-ran-booster-source-repository-guidance]'
				);
				const branchInput = form.querySelector(
					'.ran-booster-branch-input'
				);
				const subdirectoryInput = form.querySelector(
					'.ran-booster-subdirectory-input'
				);
				const summaryAside =
					form
						.closest?.('.ran-booster-package-settings')
						?.querySelector?.(
							'[data-ran-booster-install-summary]'
						) ||
					document.querySelector?.(
						'[data-ran-booster-install-summary]'
					) ||
					null;
				form.dataset.ranBoosterSourceControlsBound = 'true';
				// While branch sources are paused the server refuses all branch installs and connections, including working copies.
				const branchPaused = Boolean(
					form.querySelector('#ran-booster-branch-paused-warning')
				);
				const releaseSummaryState = {
					channel: 'stable',
					version: '',
				};

				const getActiveSource = function () {
					const tabs = Array.from(
						sourceControls.querySelectorAll?.(
							'[data-ran-booster-source-choice]'
						) || []
					);
					const selected = tabs.find(function (tab) {
						return (
							tab.checked === true ||
							tab.classList?.contains?.('is-selected')
						);
					});
					return (
						selected?.getAttribute?.(
							'data-ran-booster-source-choice'
						) || 'branch'
					);
				};

				const isRepositoryFound = function () {
					return (
						form.getAttribute(
							'data-ran-booster-repository-found'
						) === '1'
					);
				};

				const isLinking = function () {
					const option = form.querySelector?.(
						'[data-ran-booster-connect-select]'
					)?.selectedOptions?.[0];
					return Boolean(
						option?.value &&
						option.getAttribute?.('data-working-copy')
					);
				};

				const renderSummaryBadge = function (container, label, intent) {
					if (!container) {
						return;
					}
					const badge = container.querySelector?.(
						'[data-ran-booster-badge]'
					);
					if (!label) {
						if (badge && window.ranBoosterBadge?.update) {
							window.ranBoosterBadge.update(badge, '', 'none');
						} else {
							container.textContent = '';
						}
						container.hidden = true;
						return;
					}
					if (badge && window.ranBoosterBadge?.update) {
						window.ranBoosterBadge.update(badge, label, intent);
					} else {
						container.textContent = label;
					}
					container.hidden = false;
				};

				const syncInstallSummary = function () {
					if (!summaryAside) {
						return;
					}
					const repositoryFound = isRepositoryFound();
					const activeSource = getActiveSource();
					const linking = activeSource === 'branch' && isLinking();
					const repoText = repository.value.trim();

					const repoRow = summaryAside.querySelector(
						'[data-ran-booster-install-summary-repository]'
					);
					if (repoRow) {
						repoRow.hidden = !repositoryFound;
					}

					const repoValueEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-repository-value]'
					);
					if (repoValueEl) {
						repoValueEl.textContent =
							repositoryFound && repoText !== '' ? repoText : '—';
					}

					const repoMetaEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-repository-meta]'
					);
					if (repoMetaEl) {
						const providerSelect = form.querySelector(
							'.ran-booster-provider-input'
						);
						const providerOption =
							providerSelect?.options?.[
								providerSelect.selectedIndex
							];
						const providerLabel = (
							providerOption?.getAttribute?.('data-label') ||
							providerOption?.textContent ||
							''
						).trim();
						const credentialSelect = form.querySelector(
							'.ran-booster-credential-input'
						);
						let accessLabel = __('Public', 'ran-booster');
						if (credentialSelect && credentialSelect.value) {
							const credOption =
								credentialSelect.options?.[
									credentialSelect.selectedIndex
								];
							const credLabel = (credOption?.textContent || '')
								.split(' — ')[0]
								.trim();
							if (credLabel) {
								accessLabel = credLabel;
							}
						}
						repoMetaEl.textContent = providerLabel
							? sprintf(
									/* translators: 1: Git provider label, 2: Public or selected credential label. */
									_x(
										'%1$s · %2$s',
										'provider and repository access summary',
										'ran-booster'
									),
									providerLabel,
									accessLabel
								)
							: accessLabel;
					}

					const sourceRow = summaryAside.querySelector(
						'[data-ran-booster-install-summary-source]'
					);
					if (sourceRow) {
						sourceRow.hidden = !repositoryFound;
					}
					const sourceValueEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-source-value]'
					);
					const sourceLabelEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-source-label]'
					);
					const sourceBadgeEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-source-badge]'
					);
					const sourceMetaEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-source-meta]'
					);
					if (activeSource === 'release_asset') {
						const checkedChannel = form.querySelector(
							'input[name="release_channel"]:checked'
						)?.value;
						const activeChannel =
							releaseSummaryState.channel ||
							checkedChannel ||
							'stable';
						const trackBadgeLabel =
							activeChannel === 'prerelease'
								? __('Preview track', 'ran-booster')
								: __('Stable track', 'ran-booster');
						if (sourceLabelEl) {
							sourceLabelEl.textContent = __(
								'Releases',
								'ran-booster'
							);
							renderSummaryBadge(
								sourceBadgeEl,
								trackBadgeLabel,
								'none'
							);
						} else if (sourceValueEl) {
							sourceValueEl.textContent = sprintf(
								/* translators: %s: selected release track. */
								__('Releases · %s', 'ran-booster'),
								trackBadgeLabel
							);
						}
						if (sourceMetaEl) {
							const cleanVersion = releaseSummaryState.version
								.trim()
								.replace(/^[vV]+/, '');
							if (cleanVersion) {
								sourceMetaEl.textContent = sprintf(
									/* translators: %s: release version without leading v. */
									__('Installs v%s', 'ran-booster'),
									cleanVersion
								);
								sourceMetaEl.hidden = false;
							} else {
								sourceMetaEl.textContent = '';
								sourceMetaEl.hidden = true;
							}
						}
					} else {
						if (sourceLabelEl) {
							sourceLabelEl.textContent = __(
								'Branch',
								'ran-booster'
							);
							renderSummaryBadge(sourceBadgeEl, '', 'none');
						} else if (sourceValueEl) {
							sourceValueEl.textContent = __(
								'Branch',
								'ran-booster'
							);
						}
						if (sourceMetaEl) {
							const branchName = (
								branchInput?.value || ''
							).trim();
							if (linking) {
								sourceMetaEl.textContent = branchName
									? sprintf(
											/* translators: %s: repository branch name. */
											__(
												'Updates from the latest commit on %s',
												'ran-booster'
											),
											branchName
										)
									: __(
											'Updates from the latest commit on the default branch',
											'ran-booster'
										);
							} else {
								sourceMetaEl.textContent = branchName
									? sprintf(
											/* translators: %s: repository branch name. */
											__(
												'Installs the latest commit on %s',
												'ran-booster'
											),
											branchName
										)
									: __(
											'Installs the latest commit on the default branch',
											'ran-booster'
										);
							}
							sourceMetaEl.hidden = false;
						}
					}

					const updatesBadgeEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-updates-badge]'
					);
					const updatesValueEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-updates-value]'
					);
					if (updatesBadgeEl || updatesValueEl) {
						const policySelect = form.querySelector(
							'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
						);
						const policyValue = policySelect?.value || 'manual';
						let policyLabel = __('Manual', 'ran-booster');
						let policyIntent = 'informational';
						if (policyValue === 'automatic') {
							policyLabel = __('Automatic', 'ran-booster');
							policyIntent = 'stable';
						} else if (policyValue === 'disabled') {
							policyLabel = _x(
								'Disabled',
								'updates policy',
								'ran-booster'
							);
							policyIntent = 'none';
						}
						if (updatesBadgeEl) {
							renderSummaryBadge(
								updatesBadgeEl,
								policyLabel,
								policyIntent
							);
						} else if (updatesValueEl) {
							updatesValueEl.textContent = policyLabel;
						}
					}

					const pausedBadge = summaryAside.querySelector(
						'[data-ran-booster-install-summary-paused]'
					);
					if (pausedBadge) {
						pausedBadge.hidden = !(
							branchPaused && activeSource === 'branch'
						);
					}

					const wpBadgeEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-wordpress-badge]'
					);
					const wpValueEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-wordpress-value]'
					);
					const wpMetaEl = summaryAside.querySelector(
						'[data-ran-booster-install-summary-wordpress-meta]'
					);
					const wpStatusLabel = linking
						? __('Unchanged', 'ran-booster')
						: __('Inactive', 'ran-booster');
					if (wpBadgeEl) {
						renderSummaryBadge(wpBadgeEl, wpStatusLabel, 'none');
					} else if (wpValueEl) {
						wpValueEl.textContent = wpStatusLabel;
					}
					if (wpMetaEl) {
						wpMetaEl.hidden = linking;
						if (!linking) {
							wpMetaEl.textContent = __(
								'Activate it after installing.',
								'ran-booster'
							);
						}
					}
				};

				const synchronizeAvailability = function () {
					const credential = form.querySelector(
						'.ran-booster-credential-input'
					);
					const repositoryFound = isRepositoryFound();
					if (!repositoryFound) {
						releaseSummaryState.version = '';
						sourceControls
							.querySelectorAll?.(
								'[data-ran-booster-source-choice]'
							)
							?.forEach(function (card) {
								const cardHost =
									card.closest?.(
										'[data-ran-booster-source-card]'
									) || card;
								card.classList?.toggle?.('is-selected', false);
								if (cardHost !== card) {
									cardHost.classList?.toggle?.(
										'is-selected',
										false
									);
								}
								card.checked = false;
								const cardBadge = cardHost.querySelector?.(
									'[data-ran-booster-source-badge]'
								);
								if (cardBadge) {
									renderSummaryBadge(cardBadge, '', 'none');
								}
							});
					}
					const repositoryValid =
						repository.value.trim() !== '' &&
						(typeof repository.checkValidity !== 'function' ||
							repository.checkValidity());
					const credentialValid =
						!credential ||
						typeof credential.checkValidity !== 'function' ||
						credential.checkValidity();
					const repositoryReady =
						repositoryFound && repositoryValid && credentialValid;
					const mutationAvailable =
						form.getAttribute(
							'data-ran-booster-package-mutation-available'
						) !== '0';
					const activeSource = getActiveSource();
					const pausedRefusal =
						activeSource === 'branch' && branchPaused;
					const releaseBlocked =
						form.getAttribute(
							'data-ran-booster-release-install-in-flight'
						) === '1' ||
						(activeSource === 'release_asset' &&
							form.getAttribute(
								'data-ran-booster-release-install-blocked'
							) === '1');
					const managedMatch =
						form.getAttribute('data-ran-booster-managed-match') ===
						'1';

					const controlsDisabled =
						!repositoryReady || !mutationAvailable;
					const sourcePanes = sourceControls.querySelector?.(
						'[data-ran-booster-source-panes]'
					);
					sourceControls.classList?.toggle?.(
						'is-disabled',
						controlsDisabled
					);
					if (sourcePanes) {
						sourcePanes.disabled = controlsDisabled;
					} else {
						sourceControls.disabled = controlsDisabled;
					}
					sourceControls
						.querySelectorAll?.('[data-ran-booster-source-choice]')
						?.forEach(function (choice) {
							if (choice.tagName === 'INPUT') {
								choice.disabled = controlsDisabled;
							}
						});
					if (guidance) {
						guidance.hidden = repositoryReady;
					}
					installActions
						.querySelectorAll('button')
						.forEach(function (button) {
							button.disabled =
								!repositoryReady ||
								!mutationAvailable ||
								pausedRefusal ||
								releaseBlocked ||
								managedMatch;
						});
					syncInstallSummary();
				};

				if (branchInput) {
					branchInput.addEventListener('input', syncInstallSummary);
					branchInput.addEventListener('change', syncInstallSummary);
				}

				if (subdirectoryInput) {
					subdirectoryInput.addEventListener('input', function () {
						const errorEl = form.querySelector(
							'[data-ran-booster-field-error="subdirectory"]'
						);
						if (errorEl) {
							errorEl.hidden = true;
						}
						subdirectoryInput.removeAttribute?.('aria-invalid');
						subdirectoryInput.setCustomValidity?.('');
						toggleDescribedBy(
							subdirectoryInput,
							errorEl?.id,
							false
						);
					});
				}

				repository.addEventListener('input', synchronizeAvailability);
				repository.addEventListener('change', synchronizeAvailability);
				form.addEventListener(
					'ran-booster:repository-context-changed',
					synchronizeAvailability
				);
				form.addEventListener(
					'ran-booster:package-source-changed',
					synchronizeAvailability
				);
				form.addEventListener(
					'ran-booster:install-summary-sync',
					function (event) {
						const detail = event?.detail;
						if (detail && typeof detail === 'object') {
							if (typeof detail.channel === 'string') {
								releaseSummaryState.channel = detail.channel;
							}
							if (typeof detail.version === 'string') {
								releaseSummaryState.version = detail.version;
							}
						}
						synchronizeAvailability();
					}
				);
				form.addEventListener('change', synchronizeAvailability);
				synchronizeAvailability();
			});

		document
			.querySelectorAll?.('[data-ran-booster-source-controls]')
			?.forEach(function (sourceControls) {
				if (
					sourceControls.dataset?.ranBoosterSourceTabsBound === 'true'
				) {
					return;
				}

				const tabs = Array.from(
					sourceControls.querySelectorAll(
						'[data-ran-booster-source-choice]'
					)
				);
				const panes = Array.from(
					sourceControls.querySelectorAll(
						'[data-ran-booster-source-pane]'
					)
				);
				const form =
					typeof sourceControls.closest === 'function'
						? sourceControls.closest('form')
						: null;
				const branchLinkChoice = form?.querySelector(
					'[data-ran-booster-branch-link-choice]'
				);
				const releaseInstallError = form?.querySelector(
					'[data-ran-booster-release-install-error]'
				);

				if (!tabs.length || !panes.length) {
					return;
				}

				sourceControls.dataset.ranBoosterSourceTabsBound = 'true';

				const selectTab = function (tab) {
					const source = tab.getAttribute(
						'data-ran-booster-source-choice'
					);
					if (
						!source ||
						tab.disabled ||
						tab.getAttribute('aria-disabled') === 'true'
					) {
						return;
					}

					tabs.forEach(function (candidate) {
						const selected = candidate === tab;
						candidate.classList.toggle('is-selected', selected);
						const cardHost = candidate.closest?.(
							'[data-ran-booster-source-card]'
						);
						if (cardHost && cardHost !== candidate) {
							cardHost.classList.toggle('is-selected', selected);
						}
						candidate.checked = selected;
					});
					panes.forEach(function (pane) {
						pane.hidden =
							pane.getAttribute(
								'data-ran-booster-source-pane'
							) !== source;
					});
					if (branchLinkChoice) {
						branchLinkChoice.hidden = source !== 'branch';
					}
					if (releaseInstallError && source !== 'release_asset') {
						releaseInstallError.hidden = true;
					}
					if (typeof form?.querySelectorAll === 'function') {
						form.querySelectorAll(
							'[data-ran-booster-policy-source]'
						).forEach(function (hint) {
							hint.hidden =
								hint.getAttribute(
									'data-ran-booster-policy-source'
								) !==
								(source === 'branch'
									? 'branch'
									: 'release_asset');
						});
					}
					if (
						typeof sourceControls.dispatchEvent === 'function' &&
						typeof window !== 'undefined' &&
						typeof window.CustomEvent === 'function'
					) {
						sourceControls.dispatchEvent(
							new window.CustomEvent(
								'ran-booster:package-source-changed',
								{
									bubbles: true,
									detail: { source },
								}
							)
						);
					}
				};

				tabs.forEach(function (tab) {
					tab.addEventListener('click', function (event) {
						if (
							tab.disabled ||
							tab.getAttribute('aria-disabled') === 'true'
						) {
							event.preventDefault();
						}
					});
					tab.addEventListener('change', function () {
						if (!tab.checked) {
							return;
						}
						if (
							tab.disabled ||
							tab.getAttribute('aria-disabled') === 'true'
						) {
							tab.checked = false;
							const active = tabs.find(function (candidate) {
								return (
									candidate !== tab &&
									candidate.classList.contains('is-selected')
								);
							});
							if (active) {
								active.checked = true;
							}
							return;
						}
						selectTab(tab);
					});
				});
			});
	}

	function initPackageSourceUnsavedGuard() {
		const settingsForm = document.querySelector(
			'#ran-booster-package-edit-form'
		);
		const sourceShell = document.querySelector(
			'[data-ran-booster-source-controls]'
		);

		if (
			!settingsForm ||
			!sourceShell ||
			settingsForm.dataset?.ranBoosterSourceUnsavedGuardBound === 'true'
		) {
			return;
		}

		settingsForm.dataset.ranBoosterSourceUnsavedGuardBound = 'true';

		const isDirty = () =>
			packageLeaveForm === settingsForm && packageLeaveState
				? packageLeaveState.dirty()
				: settingsForm.hasAttribute('data-ran-booster-attempted');
		const notice = sourceShell.querySelector(
			'[data-ran-booster-source-unsaved-notice]'
		);
		const useReleases = document.querySelector(
			'[data-ran-booster-use-releases]'
		);
		const revealUnsavedNotice = function () {
			if (!notice) {
				return;
			}
			const wasHidden = notice.hidden;
			notice.hidden = false;
			if (wasHidden && typeof window !== 'undefined') {
				window.ranBoosterAnnounce?.(
					notice.textContent,
					'assertive',
					notice
				);
			}
		};
		const syncUseReleases = function () {
			if (
				!useReleases ||
				useReleases.dataset.ranBoosterUseReleasesReady !== 'true'
			) {
				return;
			}
			const dirty = isDirty();
			useReleases.disabled = dirty;
			useReleases.setAttribute('aria-disabled', dirty ? 'true' : 'false');
			if (dirty && notice) {
				revealUnsavedNotice();
				useReleases.setAttribute('aria-describedby', notice.id);
			} else {
				useReleases.removeAttribute('aria-describedby');
			}
		};
		const hideNoticeIfClean = function () {
			if (!isDirty() && notice) {
				notice.hidden = true;
			}
			syncUseReleases();
		};
		const blockIfDirty = function (event) {
			if (!isDirty()) {
				hideNoticeIfClean();
				return false;
			}

			event.preventDefault();
			event.stopImmediatePropagation?.();
			revealUnsavedNotice();
			return true;
		};
		Array.from(settingsForm.elements || []).forEach(function (control) {
			if (
				!control.disabled &&
				![
					'button',
					'hidden',
					'image',
					'reset',
					'submit',
					'radio',
				].includes(control.type)
			) {
				control.addEventListener('input', hideNoticeIfClean);
				control.addEventListener('change', hideNoticeIfClean);
			}
		});
		syncUseReleases();

		sourceShell
			.querySelectorAll('[data-ran-booster-source-choice]')
			.forEach(function (choice) {
				if (
					choice.getAttribute('href') === null ||
					choice.disabled ||
					choice.getAttribute('aria-disabled') === 'true'
				) {
					return;
				}
				choice.addEventListener('click', blockIfDirty, true);
			});

		document
			.querySelectorAll('form[data-ran-booster-source-transition]')
			.forEach(function (transitionForm) {
				transitionForm.addEventListener('submit', blockIfDirty, true);
				transitionForm.addEventListener(
					'htmx:beforeRequest',
					blockIfDirty,
					true
				);
			});
	}

	function handleDeploymentPolicyFocusClick(event) {
		if (
			event.defaultPrevented ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey ||
			(typeof event.button === 'number' && event.button !== 0)
		) {
			return;
		}
		const link = event.target?.closest?.(
			'a[href="#ran-booster-deployment-policy"]'
		);
		if (!link) {
			return;
		}
		const target = document.getElementById('ran-booster-deployment-policy');
		if (!target) {
			return;
		}
		event.preventDefault();
		target.scrollIntoView?.({ block: 'center' });
		target.focus?.({ preventScroll: true });
	}

	function initPackageOperationControls() {
		document
			.querySelectorAll?.('.ran-booster-deployment-policy-field')
			.forEach(function (field) {
				if (
					field.dataset?.ranBoosterOperationControlsBound === 'true'
				) {
					return;
				}

				const select = field.querySelector(
					'.ran-booster-deployment-policy-input'
				);
				if (!select) {
					return;
				}
				const operation = field.closest(
					'.ran-booster-package-operation-settings'
				);
				const notice = (operation ?? field).querySelector(
					'[data-ran-booster-local-development-warning]'
				);
				const releaseNotImmutableWarning = (
					operation ?? field
				).querySelector(
					'[data-ran-booster-release-not-immutable-warning]'
				);
				const reinstall =
					operation?.querySelector?.(
						'[data-ran-booster-settings-reinstall]'
					) ||
					field
						.closest?.('.ran-booster-package-settings__main')
						?.querySelector?.(
							'[data-ran-booster-settings-reinstall]'
						) ||
					document.querySelector?.(
						'[data-ran-booster-settings-reinstall]'
					) ||
					null;
				const wrapper = reinstall?.closest(
					'.ran-booster-reason-tooltip'
				);
				const reason = wrapper?.querySelector('[role="tooltip"]');
				const save = document.querySelector?.(
					'[data-ran-booster-package-settings-save][data-ran-booster-disable-updates-only="1"]'
				);

				const sync = function () {
					if (notice) {
						notice.hidden = select.value === 'disabled';
					}
					if (releaseNotImmutableWarning) {
						const hideReleaseWarning = select.value !== 'automatic';
						releaseNotImmutableWarning.hidden = hideReleaseWarning;
						toggleDescribedBy(
							select,
							releaseNotImmutableWarning.id,
							!hideReleaseWarning
						);
					}
					if (save) {
						save.disabled = select.value !== 'disabled';
					}
					if (reinstall) {
						if (
							reinstall.getAttribute(
								'data-ran-booster-repository-changed'
							) === '1' ||
							reinstall.getAttribute(
								'data-ran-booster-working-copy'
							) === '1'
						) {
							reinstall.disabled = true;
							reinstall.setAttribute('aria-disabled', 'true');
							reinstall.setAttribute('data-update-can-run', '0');
						} else {
							const available =
								reinstall.getAttribute(
									'data-ran-booster-reinstall-capable'
								) === '1' && select.value !== 'disabled';
							// Native disabled blocks the post until the activation guard exists; then aria-disabled keeps it focusable for the tooltip.
							const guarded =
								window.ranBoosterReasonTooltipInitialized ===
								true;
							reinstall.disabled = !available && !guarded;
							if (guarded || available) {
								reinstall.removeAttribute('title');
							} else if (reason) {
								reinstall.setAttribute(
									'title',
									reason.textContent
								);
							}
							reinstall.setAttribute(
								'aria-disabled',
								available ? 'false' : 'true'
							);
							reinstall.setAttribute(
								'data-update-can-run',
								available ? '1' : '0'
							);
							if (available) {
								wrapper?.removeAttribute(
									'data-ran-booster-reason-tooltip'
								);
								reinstall.removeAttribute('aria-describedby');
								if (reason) {
									reason.hidden = true;
								}
							} else {
								wrapper?.setAttribute(
									'data-ran-booster-reason-tooltip',
									''
								);
								if (reason) {
									reinstall.setAttribute(
										'aria-describedby',
										reason.id
									);
								}
							}
						}
					}
				};

				if (field.dataset) {
					field.dataset.ranBoosterOperationControlsBound = 'true';
				}
				select.addEventListener('change', sync);
				if (window.ranBoosterReasonTooltipInitialized !== true) {
					document.addEventListener(
						'ran-booster:reason-tooltip-ready',
						sync,
						{ once: true }
					);
				}
				sync();
			});
	}

	/**
	 * Apply the shared HTMX contract to every Core package operation form.
	 *
	 * Core-rendered package POST forms opt in explicitly. This keeps transport
	 * decoration in one place without inferring authority from hidden fields.
	 * Add-on actions continue to receive the same contract from
	 * AdminActionRenderer.
	 */
	function initPackageMutationForms() {
		document
			.querySelectorAll?.(
				'.ran-booster-admin form[method="post"][data-ran-booster-package-mutation]'
			)
			?.forEach(function (form) {
				if (form.hasAttribute('data-ran-booster-native-submit')) {
					return;
				}

				const nativeAction = form.getAttribute('action') || '';
				let hxPost = nativeAction;
				try {
					const actionUrl = new URL(nativeAction);
					hxPost = `${actionUrl.pathname}${actionUrl.search}${actionUrl.hash}`;
				} catch {
					// Relative actions already have the HTMX-safe form.
				}
				let requiresProcessing = false;
				const attributes = {
					'data-ran-booster-enhanced-mutation': '',
					'data-ran-booster-error-target':
						'#ran-booster-package-mutation-error',
					'hx-post': hxPost,
					'hx-select': '#wpbody-content',
					'hx-swap': 'outerHTML show:none',
					'hx-sync': 'this:drop',
					'hx-target': '#wpbody-content',
				};

				Object.entries(attributes).forEach(function ([name, value]) {
					if (!form.hasAttribute(name)) {
						form.setAttribute(name, value);
						requiresProcessing = true;
					}
				});

				if (requiresProcessing && window.htmx?.process) {
					window.htmx.process(form);
				}
			});
	}

	function initConfirmedPackageRemovals() {
		document
			.querySelectorAll?.('[data-ran-booster-confirmed-package-removal]')
			?.forEach(function (form) {
				if (form.dataset.ranBoosterPackageRemovalBound === 'true') {
					return;
				}

				const confirmation = form.querySelector(
					'[data-ran-booster-package-removal-confirm]'
				);
				const submit = form.querySelector(
					'[data-ran-booster-package-removal-submit]'
				);
				if (!confirmation || !submit) {
					return;
				}

				form.dataset.ranBoosterPackageRemovalBound = 'true';

				function synchronize() {
					submit.disabled = !confirmation.checked;
				}

				confirmation.addEventListener('change', synchronize);
				form.addEventListener('submit', function (event) {
					if (!confirmation.checked) {
						event.preventDefault();
						confirmation.focus();
						synchronize();
					}
				});
				synchronize();
			});
	}

	function initReadoptShortcuts() {
		document
			.querySelectorAll?.('[data-ran-booster-readopt-shortcut]')
			?.forEach(function (link) {
				if (link.dataset?.ranBoosterReadoptShortcutBound === 'true') {
					return;
				}
				if (link.dataset) {
					link.dataset.ranBoosterReadoptShortcutBound = 'true';
				}

				link.addEventListener('click', function (event) {
					const host = document.querySelector(
						'[data-ran-booster-ui-disclosure="package-danger-zone"]'
					);
					if (!host) {
						return;
					}
					const unlinkForm =
						host.querySelector('[data-ran-booster-unlink-form]') ||
						host.querySelector(
							'form[data-ran-booster-confirmed-package-removal]'
						);
					const confirmation = unlinkForm?.querySelector(
						'[data-ran-booster-package-removal-confirm]'
					);
					if (!unlinkForm || !confirmation) {
						return;
					}

					event.preventDefault();
					openDisclosureHost(host);

					const readoptInput = unlinkForm.querySelector(
						'[data-ran-booster-readopt-input], input[name="ran_booster[readopt]"]'
					);
					if (readoptInput) {
						readoptInput.disabled = false;
						readoptInput.removeAttribute?.('disabled');
						readoptInput.value = '1';
					}

					const reducedMotion = Boolean(
						window.matchMedia?.('(prefers-reduced-motion: reduce)')
							?.matches
					);
					(typeof host.scrollIntoView === 'function'
						? host
						: confirmation
					).scrollIntoView?.({
						behavior: reducedMotion ? 'auto' : 'smooth',
						block: 'nearest',
					});
					confirmation.focus?.();
				});
			});
	}

	function initBulkPackageControls() {
		const form = document.querySelector('[data-ran-booster-bulk-form]');
		if (
			!form ||
			!form.id ||
			form.dataset?.ranBoosterBulkControlsBound === 'true'
		) {
			return;
		}
		if (form.dataset) {
			form.dataset.ranBoosterBulkControlsBound = 'true';
		}

		const selectAll = document.querySelector(
			'[data-ran-booster-select-all]'
		);
		const status = form.querySelector(
			'[data-ran-booster-selection-status]'
		);
		const apply = form.querySelector('[data-ran-booster-bulk-apply]');
		const action = form.querySelector(
			'select[name="ran_booster[bulk_action]"]'
		);

		if (!selectAll || !status || !apply || !action) {
			return;
		}

		const checkboxes = Array.from(
			document.querySelectorAll('[data-ran-booster-package-checkbox]')
		).filter(function (checkbox) {
			return (
				checkbox.getAttribute('form') === form.id && !checkbox.disabled
			);
		});
		const singular =
			form.getAttribute('data-package-type-singular') ||
			__('package', 'ran-booster');
		const plural =
			form.getAttribute('data-package-type-label') ||
			__('packages', 'ran-booster');
		const reinstallConfirmTitle =
			form.getAttribute('data-reinstall-confirm-title') ||
			__('Reinstall selected branches', 'ran-booster');
		const reinstallConfirmAction =
			form.getAttribute('data-reinstall-confirm-action') ||
			__('Reinstall', 'ran-booster');
		const reinstallConfirmSingular =
			form.getAttribute('data-reinstall-confirm-singular') || '';
		const reinstallConfirmPlural =
			form.getAttribute('data-reinstall-confirm-plural') || '';

		if (!checkboxes.length) {
			selectAll.disabled = true;
			apply.disabled = true;
			status.textContent = sprintf(
				/* translators: %s is plugins or themes. */
				__('0 %s selected', 'ran-booster'),
				plural
			);
			return;
		}

		function updateSelection() {
			const selectedCheckboxes = checkboxes.filter(function (checkbox) {
				return checkbox.checked;
			});
			const selected = selectedCheckboxes.length;
			const eligibleForReinstall = selectedCheckboxes.filter(
				function (checkbox) {
					return (
						checkbox.getAttribute(
							'data-ran-booster-branch-reinstall-eligible'
						) !== '0'
					);
				}
			).length;

			selectAll.checked = selected === checkboxes.length;
			selectAll.indeterminate =
				selected > 0 && selected < checkboxes.length;
			const packageType = selected === 1 ? singular : plural;
			const selectionMessage = sprintf(
				/* translators: 1: number of selected packages, 2: package type label. */
				_n(
					'%1$d %2$s selected',
					'%1$d %2$s selected',
					selected,
					'ran-booster'
				),
				selected,
				packageType
			);
			status.textContent =
				action.value === 'queue-update' &&
				selected > eligibleForReinstall
					? sprintf(
							/* translators: 1: selected-package summary, 2: number eligible for branch reinstall. */
							__(
								'%1$s. %2$d eligible for branch Reinstall.',
								'ran-booster'
							),
							selectionMessage,
							eligibleForReinstall
						)
					: selectionMessage;
			apply.disabled =
				selected < 1 ||
				!action.value ||
				(action.value === 'queue-update' && eligibleForReinstall < 1);

			return { eligibleForReinstall, selected };
		}

		selectAll.addEventListener('change', function () {
			checkboxes.forEach(function (checkbox) {
				checkbox.checked = selectAll.checked;
			});
			updateSelection();
		});

		checkboxes.forEach(function (checkbox) {
			checkbox.addEventListener('change', updateSelection);
		});
		action.addEventListener('change', updateSelection);

		let bulkConfirmBypass = false;

		form.addEventListener('submit', function (event) {
			if (bulkConfirmBypass) {
				bulkConfirmBypass = false;
				return;
			}
			const selection = updateSelection();
			const selected = selection.selected;
			if (selected < 1) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				status.textContent = sprintf(
					/* translators: %s: package type label. */
					__('Select at least one %s.', 'ran-booster'),
					singular
				);
				checkboxes[0].focus();
				return;
			}

			if (action.value === 'queue-update') {
				if (selection.eligibleForReinstall < 1) {
					event.preventDefault();
					event.stopImmediatePropagation?.();
					status.textContent = __(
						'Select at least one branch package eligible for Reinstall.',
						'ran-booster'
					);
					return;
				}
				const message =
					selection.eligibleForReinstall === 1
						? reinstallConfirmSingular
						: reinstallConfirmPlural.replace(
								'{count}',
								String(selection.eligibleForReinstall)
							);
				if (!message) {
					return;
				}
				const opened = Boolean(
					window.ranBoosterOpenDialog?.confirm?.(
						apply,
						reinstallConfirmTitle,
						message,
						() => {
							if (
								form.isConnected === false ||
								action.value !== 'queue-update' ||
								updateSelection().eligibleForReinstall < 1
							) {
								return;
							}
							bulkConfirmBypass = true;
							try {
								if (typeof form.requestSubmit === 'function') {
									form.requestSubmit(apply);
								} else {
									form.submit?.();
								}
							} finally {
								bulkConfirmBypass = false;
							}
						},
						() => {
							status.textContent = __(
								'Reinstall cancelled.',
								'ran-booster'
							);
						},
						{
							confirmButtonText: reinstallConfirmAction,
						}
					)
				);
				if (opened) {
					event.preventDefault();
					event.stopImmediatePropagation?.();
					return;
				}
				// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
				if (!window.confirm(message)) {
					event.preventDefault();
					event.stopImmediatePropagation?.();
					status.textContent = __(
						'Reinstall cancelled.',
						'ran-booster'
					);
				}
			}
		});

		updateSelection();
	}

	function initPackageUpdateProgress() {
		const unavailableMsg = __(
			'Live reinstall progress is unavailable. Refresh this page to check the latest state.',
			'ran-booster'
		);

		function activeProgressRows() {
			return Array.from(
				document.querySelectorAll?.(
					'[data-ran-booster-package-progress][data-package-source="branch"]'
				) || []
			).filter((row) => {
				const state = row.getAttribute?.('data-attempt-state');
				return (
					row.isConnected !== false &&
					(state === 'queued' || state === 'running')
				);
			});
		}

		function updateSummary(incSkipped = false, fail = false) {
			const summary = document.querySelector?.(
				'[data-ran-booster-update-summary]'
			);
			const msg = summary?.querySelector?.(
				'[data-ran-booster-update-summary-message]'
			);
			if (!summary || !msg) {
				return;
			}
			const skipped =
				Math.max(
					0,
					Number(summary.getAttribute?.('data-skipped')) || 0
				) + (incSkipped ? 1 : 0);
			if (incSkipped) {
				summary.setAttribute?.('data-skipped', String(skipped));
			}
			if (fail) {
				summary.setAttribute?.('data-ran-booster-observed-failure', '');
			}
			const rows = activeProgressRows();
			const queued = rows.filter(
				(r) => r.getAttribute?.('data-attempt-state') === 'queued'
			).length;
			const running = rows.length - queued;
			const hadFail =
				summary.hasAttribute?.('data-ran-booster-observed-failure') ===
				true;
			window.ranBoosterNotice.setIntent(
				summary,
				rows.length || hadFail || skipped ? 'warning' : 'success'
			);
			msg.textContent = rows.length
				? sprintf(
						/* translators: 1: number of queued reinstalls, 2: number of running reinstalls, 3: number of skipped reinstalls. */
						__(
							'Booster reinstalls are in progress. Queued: %1$d. Reinstalling: %2$d. Skipped: %3$d.',
							'ran-booster'
						),
						queued,
						running,
						skipped
					)
				: sprintf(
						/* translators: %d: number of skipped reinstalls. */
						__(
							'Booster reinstalls have finished. Review the package statuses below. Skipped: %d.',
							'ran-booster'
						),
						skipped
					);
		}

		function stopRowPoller(poller) {
			const row = poller?.closest?.(
				'[data-ran-booster-package-progress]'
			);
			poller?.remove?.();
			if (!row) {
				return;
			}
			row.setAttribute?.('data-attempt-state', 'unavailable');
			const msg = row.querySelector?.(
				'[data-ran-booster-update-message]'
			);
			if (msg) {
				msg.textContent = unavailableMsg;
			}
			updateSummary(false, true);
		}

		function syncRow(row, detail) {
			const state = detail.state || '';
			const busy = state === 'queued' || state === 'running';
			row.setAttribute?.('data-attempt-state', state);
			const paused = row.querySelector?.(
				'[data-ran-booster-paused-status]'
			);
			if (paused) {
				const line = row.querySelector?.(
					'.ran-booster-package-row__status-line:not([data-ran-booster-paused-status])'
				);
				if (line) {
					line.hidden = state === 'skipped';
				}
				paused.hidden = state !== 'skipped';
			}

			const btn = row.querySelector?.('[data-ran-booster-update-button]');
			if (btn) {
				if (detail.hasEligibility === true) {
					btn.setAttribute?.(
						'data-update-can-run',
						detail.canRun === true ? '1' : '0'
					);
					btn.setAttribute?.(
						'data-ran-booster-settled-reason',
						typeof detail.settledReason === 'string'
							? detail.settledReason
							: ''
					);
				}
				btn.disabled =
					busy ||
					(state === 'needs_attention' &&
						detail.hasEligibility !== true) ||
					btn.getAttribute?.('data-update-can-run') !== '1';
				btn.classList?.toggle?.('ran-booster-update-is-active', busy);
				if (busy) {
					btn.setAttribute?.('aria-busy', 'true');
					btn.setAttribute?.('aria-disabled', 'true');
				} else {
					btn.removeAttribute?.('aria-busy');
					btn.removeAttribute?.('aria-disabled');
					const wrap = btn.closest?.('.ran-booster-reason-tooltip');
					const tip = wrap?.querySelector?.('[role="tooltip"]');
					const reason = btn.getAttribute?.(
						'data-ran-booster-settled-reason'
					);
					if (btn.disabled && tip && reason) {
						tip.textContent = reason;
						btn.setAttribute?.('aria-disabled', 'true');
						btn.setAttribute?.('aria-describedby', tip.id);
						wrap.setAttribute?.(
							'data-ran-booster-reason-tooltip',
							''
						);
						btn.setAttribute?.('title', reason);
						initPackageRowReinstallTooltips();
					} else {
						btn.removeAttribute?.('title');
						btn.removeAttribute?.('aria-describedby');
						wrap?.removeAttribute?.(
							'data-ran-booster-reason-tooltip'
						);
						if (tip) {
							tip.textContent = '';
							tip.hidden = true;
						}
					}
				}
			}
			if (state === 'succeeded') {
				window.ranBoosterAnnounce?.(
					__('Package reinstalled.', 'ran-booster'),
					'polite',
					row.querySelector?.('[data-ran-booster-update-message]')
				);
			}
			updateSummary(
				state === 'skipped',
				state === 'failed' || state === 'needs_attention'
			);
		}

		const initSummary = document.querySelector?.(
			'[data-ran-booster-update-summary]'
		);
		if (activeProgressRows().length) {
			updateSummary();
		} else if (Number(initSummary?.getAttribute?.('data-queued')) > 0) {
			updateSummary(false, true);
		}

		if (initPackageUpdateProgress.bound === true) {
			return;
		}
		initPackageUpdateProgress.bound = true;

		// Visibility gating and poll cap without HTMX allowEval expressions.
		document.addEventListener('htmx:beforeRequest', (event) => {
			const elt = event.detail?.elt;
			if (
				elt?.getAttribute?.('data-ran-booster-poll') !==
				'package-progress'
			) {
				return;
			}
			if (document.visibilityState !== 'visible') {
				event.preventDefault();
				return;
			}
			const rem = Number(
				elt.getAttribute?.('data-ran-booster-poll-remaining')
			);
			if (Number.isFinite(rem)) {
				if (rem <= 0) {
					event.preventDefault();
					stopRowPoller(elt);
				} else {
					elt.setAttribute?.(
						'data-ran-booster-poll-remaining',
						String(rem - 1)
					);
				}
			}
		});

		document.addEventListener('visibilitychange', () => {
			if (document.visibilityState !== 'visible') {
				return;
			}
			document
				.querySelectorAll?.(
					'[data-ran-booster-poll="package-progress"]'
				)
				?.forEach((elt) =>
					window.htmx?.trigger?.(elt, 'ran-booster:poll-refresh')
				);
		});

		document.addEventListener('ran-booster:package-progress', (event) => {
			const elt = event.target;
			const row = elt?.closest?.('[data-ran-booster-package-progress]');
			if (!row || !event.detail?.state) {
				return;
			}
			if (elt.dataset) {
				delete elt.dataset.ranBoosterPollFailures;
			}
			syncRow(row, event.detail);
			if (event.detail.settled === true) {
				elt.remove?.();
			}
		});

		const onError = (event) => {
			const elt = event.detail?.elt;
			if (
				elt?.getAttribute?.('data-ran-booster-poll') !==
				'package-progress'
			) {
				return;
			}
			const status = Number(event.detail?.xhr?.status || 0);
			const fails =
				(Number(elt.dataset?.ranBoosterPollFailures) || 0) + 1;
			if (elt.dataset) {
				elt.dataset.ranBoosterPollFailures = String(fails);
			}
			if (status === 400 || status === 403 || fails >= 3) {
				stopRowPoller(elt);
			}
		};
		document.addEventListener('htmx:responseError', onError);
		document.addEventListener('htmx:sendError', onError);
	}
})();
