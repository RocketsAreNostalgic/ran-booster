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

	function queryRestoredNodes(selector) {
		const nodes =
			typeof document.querySelectorAll === 'function'
				? Array.from(document.querySelectorAll(selector))
				: [];
		if (nodes.length > 0) {
			return nodes;
		}
		const single = document.querySelector?.(selector);
		return single ? [single] : [];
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

	document.addEventListener('click', handlePackageReinstallClick, true);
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

	function onDomReady(callback) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', callback, {
				once: true,
			});
			return;
		}

		callback();
	}

	onDomReady(function () {
		consumeAdvancedSettingsOpenRequest();
		initPackageAdmin();
	});

	document.addEventListener('htmx:afterSwap', function (event) {
		if (event.detail?.target?.id === 'wpbody-content') {
			consumeAdvancedSettingsOpenRequest();
			const developmentNotice = document.querySelector(
				'[data-ran-booster-core-development-notice]'
			);
			if (developmentNotice) {
				document
					.querySelector('.ran-booster-brand')
					?.after(developmentNotice);
			}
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
		initPackageSourceUnsavedGuard();
		initPackageLeaveGuard();
		initPackageSaveAndCheck();
		initPackageRowReinstallTooltips();
		initConfirmedPackageRemovals();
		initReadoptShortcuts();
		initPackageUpdateProgress();
		recordBoundNodes();
	}

	function revealBranchSettingsDisclosure(element) {
		const host = element?.closest?.(
			'[data-ran-booster-ui-disclosure="package-branch-settings"], [data-ran-booster-ui-disclosure="package-branch-advanced"]'
		);
		if (!host) {
			return false;
		}
		const trigger = host.querySelector?.('[role="button"]');
		if (trigger?.getAttribute?.('aria-expanded') === 'false') {
			trigger.click?.();
			return true;
		}
		const details = host.querySelector?.(':scope > details:not([open])');
		if (!trigger && details) {
			details.open = true;
			return true;
		}
		return false;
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
			if (morph) {
				if (button.textContent !== saveLabel) {
					button.textContent = saveLabel;
				}
				button.setAttribute(
					'data-ran-booster-busy-label',
					saveBusyLabel()
				);
				button.setAttribute(
					'data-ran-booster-busy-message',
					saveBusyMessage()
				);
			} else {
				if (button.textContent !== entry.checkLabel) {
					button.textContent = entry.checkLabel;
				}
				if (entry.checkBusyLabel) {
					button.setAttribute(
						'data-ran-booster-busy-label',
						entry.checkBusyLabel
					);
				} else {
					button.removeAttribute('data-ran-booster-busy-label');
				}
				if (entry.checkBusyMessage) {
					button.setAttribute(
						'data-ran-booster-busy-message',
						entry.checkBusyMessage
					);
				} else {
					button.removeAttribute('data-ran-booster-busy-message');
				}
			}
			return morph;
		};

		const syncAll = function () {
			states.forEach(syncButton);
		};

		packageSaveAndCheckSync = function (target) {
			if (!target) {
				return;
			}
			if (
				target === saveButton ||
				target === settingsForm ||
				states.some(function (entry) {
					return (
						target === entry.button ||
						target === entry.button.form ||
						target === entry.button.closest?.('form')
					);
				})
			) {
				syncAll();
			}
		};

		const dispatchSaveSubmitter = function (submitter) {
			if (
				typeof document.dispatchEvent !== 'function' ||
				typeof window?.CustomEvent !== 'function'
			) {
				return;
			}
			document.dispatchEvent(
				new window.CustomEvent('ran-booster:package-save-submitter', {
					detail: { target: saveButton, submitter },
				})
			);
		};

		const dispatchNativeSubmitBusy = function (mode, submitter) {
			if (
				typeof document.dispatchEvent !== 'function' ||
				typeof window?.CustomEvent !== 'function'
			) {
				return;
			}
			document.dispatchEvent(
				new window.CustomEvent('ran-booster:native-submit-busy', {
					detail: { form: settingsForm, mode, submitter },
				})
			);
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
					dispatchSaveSubmitter(button);
					try {
						window.htmx.trigger(saveButton, 'click');
					} finally {
						dispatchSaveSubmitter(null);
					}
					return;
				}
				if (typeof settingsForm.requestSubmit === 'function') {
					dispatchNativeSubmitBusy('arm', button);
					try {
						settingsForm.requestSubmit(saveButton);
					} finally {
						dispatchNativeSubmitBusy('arm', null);
					}
					return;
				}
				if (
					typeof settingsForm.reportValidity === 'function' &&
					!settingsForm.reportValidity()
				) {
					return;
				}
				if (
					typeof settingsForm.dispatchEvent === 'function' &&
					typeof window?.Event === 'function'
				) {
					const submitEvent = new window.Event('submit', {
						bubbles: true,
						cancelable: true,
					});
					dispatchNativeSubmitBusy('arm', button);
					let cancelled = false;
					try {
						cancelled =
							settingsForm.dispatchEvent(submitEvent) === false ||
							submitEvent.defaultPrevented;
					} finally {
						dispatchNativeSubmitBusy('arm', null);
					}
					if (cancelled) {
						return;
					}
				} else {
					dispatchNativeSubmitBusy('apply', button);
				}
				if (packageLeaveState) {
					packageLeaveState.submitting = true;
				}
				settingsForm.submit?.();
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

	window.addEventListener('pageshow', () => {
		if (packageLeaveState) {
			packageLeaveState.submitting = false;
		}
	});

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
							tab.getAttribute?.('aria-pressed') === 'true' ||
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
					return Boolean(
						form.querySelector(
							'input[name="ran_booster[dry-run]"]:is([type="hidden"], :checked)'
						)
					);
				};

				const renderSummaryBadge = function (container, label, intent) {
					if (!container) {
						return;
					}
					if (!label) {
						if (typeof container.replaceChildren === 'function') {
							container.replaceChildren();
						} else {
							container.textContent = '';
						}
						container.hidden = true;
						return;
					}
					if (
						typeof document?.createElement === 'function' &&
						typeof container.replaceChildren === 'function'
					) {
						const pill = document.createElement('span');
						pill.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
						pill.setAttribute('data-ran-booster-badge', '');
						pill.setAttribute(
							'data-ran-booster-badge-intent',
							intent
						);
						pill.textContent = label;
						container.replaceChildren(pill);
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
							const credLabel =
								credOption?.getAttribute?.(
									'data-credential-label'
								) ||
								(credOption?.textContent || '')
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
							policyLabel = __('Disabled', 'ran-booster');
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
								card.setAttribute?.('aria-pressed', 'false');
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
						activeSource === 'release_asset' &&
						form.getAttribute(
							'data-ran-booster-release-install-blocked'
						) === '1';
					const managedMatch =
						form.getAttribute('data-ran-booster-managed-match') ===
						'1';

					sourceControls.disabled = !repositoryReady;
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
						if (
							typeof subdirectoryInput.setCustomValidity ===
							'function'
						) {
							subdirectoryInput.setCustomValidity('');
						}
						if (
							errorEl?.id &&
							typeof subdirectoryInput.getAttribute === 'function'
						) {
							const ids = (
								subdirectoryInput.getAttribute(
									'aria-describedby'
								) || ''
							)
								.split(/\s+/)
								.filter(Boolean)
								.filter(function (id) {
									return id !== errorEl.id;
								});
							if (ids.length) {
								subdirectoryInput.setAttribute(
									'aria-describedby',
									ids.join(' ')
								);
							} else {
								subdirectoryInput.removeAttribute?.(
									'aria-describedby'
								);
							}
						}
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
						candidate.setAttribute(
							'aria-pressed',
							selected ? 'true' : 'false'
						);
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
					if (tab.tagName !== 'BUTTON') {
						return;
					}
					tab.addEventListener('click', function () {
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

		const controls = Array.from(settingsForm.elements || []).filter(
			function (control) {
				return (
					!control.disabled &&
					![
						'button',
						'hidden',
						'image',
						'reset',
						'submit',
						'radio',
					].includes(control.type)
				);
			}
		);
		const baseline = new Map(
			controls.map(function (control) {
				return [control, settingValue(control)];
			})
		);
		const isDirty = function () {
			return (
				settingsForm.hasAttribute('data-ran-booster-attempted') ||
				controls.some(function (control) {
					return baseline.get(control) !== settingValue(control);
				})
			);
		};
		function settingValue(control) {
			return ['checkbox', 'radio'].includes(control.type)
				? control.checked
				: control.value;
		}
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
		controls.forEach(function (control) {
			control.addEventListener('input', hideNoticeIfClean);
			control.addEventListener('change', hideNoticeIfClean);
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
						if (releaseNotImmutableWarning.id) {
							const describedBy = (
								select.getAttribute?.('aria-describedby') || ''
							)
								.trim()
								.split(/\s+/)
								.filter(
									(id) =>
										id !== '' &&
										id !== releaseNotImmutableWarning.id
								);
							if (!hideReleaseWarning) {
								describedBy.push(releaseNotImmutableWarning.id);
							}
							if (describedBy.length > 0) {
								select.setAttribute?.(
									'aria-describedby',
									describedBy.join(' ')
								);
							} else {
								select.removeAttribute?.('aria-describedby');
							}
						}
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
						? sprintf(
								/* translators: %s: repository branch name. */
								__('Reinstall from %s?', 'ran-booster'),
								liveBranch
							)
						: __(
								'Reinstall from the default branch?',
								'ran-booster'
							);
			}
		}
		const context =
			button.getAttribute('data-reinstall-confirm-context') || '';
		const confirmButtonText =
			button.getAttribute('data-reinstall-confirm-action') || '';
		const opened =
			Boolean(title) &&
			Boolean(
				window.ranBoosterOpenDialog?.confirm?.(
					button,
					title,
					message,
					() => {
						onConfirm?.();
					},
					() => {},
					{
						context,
						confirmButtonText,
					}
				)
			);
		if (opened) {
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

					const trigger = host.querySelector(
						'[role="button"][aria-expanded], button[aria-expanded]'
					);
					if (trigger?.getAttribute?.('aria-expanded') === 'false') {
						trigger.click?.();
					} else {
						const details = host.querySelector(
							':scope > details:not([open]), details:not([open])'
						);
						if (!trigger && details) {
							details.open = true;
						}
					}

					let readoptInput = unlinkForm.querySelector(
						'[data-ran-booster-readopt-input], input[name="ran_booster[readopt]"]'
					);
					if (readoptInput) {
						readoptInput.disabled = false;
						readoptInput.removeAttribute?.('disabled');
						readoptInput.value = '1';
					} else if (typeof document.createElement === 'function') {
						readoptInput = document.createElement('input');
						readoptInput.type = 'hidden';
						readoptInput.name = 'ran_booster[readopt]';
						readoptInput.value = '1';
						readoptInput.setAttribute(
							'data-ran-booster-readopt-input',
							''
						);
						unlinkForm.appendChild?.(readoptInput);
					}

					const reducedMotion =
						typeof window !== 'undefined' &&
						typeof window.matchMedia === 'function' &&
						window.matchMedia('(prefers-reduced-motion: reduce)')
							.matches;
					const scrollTarget =
						typeof host.scrollIntoView === 'function'
							? host
							: confirmation;
					scrollTarget.scrollIntoView?.({
						behavior: reducedMotion ? 'auto' : 'smooth',
						block: 'nearest',
					});
					confirmation.focus?.();
					const ownerDoc = confirmation.ownerDocument;
					if (
						typeof window !== 'undefined' &&
						typeof window.requestAnimationFrame === 'function' &&
						ownerDoc &&
						ownerDoc.activeElement !== confirmation
					) {
						window.requestAnimationFrame(function () {
							if (ownerDoc.activeElement !== confirmation) {
								confirmation.focus?.();
							}
						});
					}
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
		initPackageUpdateProgress.activePoll?.stop();
		initPackageUpdateProgress.activePoll = null;
		const settings = window.ranBoosterPackageProgress || {};
		if (
			!settings.ajaxUrl ||
			!settings.action ||
			!settings.nonce ||
			!settings.labels
		) {
			return;
		}

		const tracked = new Map();
		const summary = document.querySelector(
			'[data-ran-booster-update-summary]'
		);
		const summaryMessage = summary?.querySelector(
			'[data-ran-booster-update-summary-message]'
		);
		let skipped = Math.max(
			0,
			Number(summary?.getAttribute('data-skipped')) || 0
		);
		let observedFailure = false;

		function announceSuccess(message) {
			window.ranBoosterAnnounce?.(message);
			if (typeof window.CustomEvent !== 'function') {
				return;
			}

			document.dispatchEvent(
				new window.CustomEvent('ran-booster:admin-mutation-success', {
					detail: { message },
				})
			);
		}
		document
			.querySelectorAll?.(
				'[data-ran-booster-package-progress][data-package-source="branch"]'
			)
			?.forEach(function (row) {
				const id = row.getAttribute('data-attempt-id') || '';
				const reference =
					row.getAttribute('data-attempt-reference') || '';
				const state = row.getAttribute('data-attempt-state') || '';
				if (
					/^[1-9][0-9]*$/.test(id) &&
					/^[a-f0-9]{32}$/.test(reference) &&
					(state === 'queued' || state === 'running')
				) {
					tracked.set(id, { reference, row });
				}
			});

		function summaryText(template, values) {
			return Object.entries(values).reduce(function (
				message,
				[name, value]
			) {
				return message.replaceAll('{' + name + '}', String(value));
			}, template);
		}

		function updateSummary() {
			if (!summary || !summaryMessage) {
				return;
			}

			let queued = 0;
			let running = 0;
			tracked.forEach(function ({ row }) {
				const state = row.getAttribute('data-attempt-state');
				if (state === 'queued') {
					++queued;
				} else if (state === 'running') {
					++running;
				}
			});

			window.ranBoosterNotice.setIntent(
				summary,
				tracked.size || observedFailure || skipped
					? 'warning'
					: 'success'
			);
			summaryMessage.textContent = summaryText(
				tracked.size
					? settings.labels.summaryActive
					: settings.labels.summaryFinished,
				tracked.size ? { queued, running, skipped } : { skipped }
			);
		}

		if (!tracked.size) {
			if (summary && Number(summary.getAttribute('data-queued')) > 0) {
				observedFailure = true;
				updateSummary();
			}
			return;
		}

		updateSummary();

		const interval = Math.max(1000, Number(settings.interval) || 3000);
		const maxPolls = Math.max(1, Number(settings.maxPolls) || 200);
		let failures = 0;
		let polls = 0;
		let stopped = false;
		let timerId = null;
		let activeController = null;

		function stopPolling() {
			stopped = true;
			if (timerId !== null) {
				window.clearTimeout?.(timerId);
				timerId = null;
			}
			if (activeController) {
				activeController.abort();
				activeController = null;
			}
			if (initPackageUpdateProgress.activePoll === poller) {
				initPackageUpdateProgress.activePoll = null;
			}
		}

		const poller = { stop: stopPolling };
		initPackageUpdateProgress.activePoll = poller;

		function pruneDisconnected() {
			tracked.forEach(function ({ row }, id) {
				if (row.isConnected === false) {
					tracked.delete(id);
				}
			});
		}

		function stopWithMessage(message) {
			stopPolling();
			tracked.forEach(function ({ row }) {
				if (row.isConnected === false) {
					return;
				}
				const status = row.querySelector(
					'[data-ran-booster-update-message]'
				);
				if (status) {
					status.textContent = message;
				}
			});
			tracked.clear();
			observedFailure = true;
			updateSummary();
		}

		function updateRow(row, item) {
			const state = item.state;
			const labels = settings.labels;
			const stateLabels = {
				queued: labels.queued,
				running: labels.running,
				succeeded: labels.succeeded,
				failed: labels.failed,
				skipped: labels.skipped,
				needs_attention: labels.needsAttention,
			};
			const variants = {
				queued: 'pending',
				running: 'pending',
				succeeded: 'ok',
				failed: 'error',
				skipped: 'neutral',
				needs_attention: 'error',
			};
			if (!stateLabels[state] || !variants[state]) {
				return false;
			}

			let intent = 'high';
			if (variants[state] === 'pending') {
				intent = 'informational';
			} else if (variants[state] === 'ok') {
				intent = 'stable';
			} else if (variants[state] === 'neutral') {
				intent = 'none';
			}

			row.setAttribute('data-attempt-state', state);
			const badge = row.querySelector(
				'[data-ran-booster-activity-badge]'
			);
			// A run the source pause refused is not a failure: the row keeps its Paused pill and shows its paused sentence instead of a badge.
			const pausedStatus = row.querySelector(
				'[data-ran-booster-paused-status]'
			);
			if (pausedStatus) {
				const statusLine = row.querySelector(
					'.ran-booster-package-row__status-line:not([data-ran-booster-paused-status])'
				);
				if (statusLine) {
					statusLine.hidden = state === 'skipped';
				}
				pausedStatus.hidden = state !== 'skipped';
			}
			if (badge) {
				badge.hidden = state === 'skipped';
				const label = sprintf(
					/* translators: %s: deployment state label. */
					__('Deployment: %s', 'ran-booster'),
					stateLabels[state]
				);
				window.ranBoosterBadge?.update(badge, label, intent);
			}

			const activityState = row.nextElementSibling?.querySelector(
				'[data-ran-booster-activity-state]'
			);
			if (activityState) {
				window.ranBoosterBadge?.update(
					activityState,
					stateLabels[state],
					intent
				);
				activityState.className = activityState.className.replace(
					/\bran-booster-deployment-state--\S+/,
					'ran-booster-deployment-state--' + state
				);
			}

			const button = row.querySelector(
				'[data-ran-booster-update-button]'
			);
			const buttonLabel = row.querySelector(
				'[data-ran-booster-update-label]'
			);
			const message = row.querySelector(
				'[data-ran-booster-update-message]'
			);
			const inProgress = state === 'queued' || state === 'running';
			const needsAttention = state === 'needs_attention';

			// A settled run reports today's eligibility; without it the row keeps what it loaded with.
			const current = typeof item.can_run === 'boolean';
			if (button && current) {
				const form = button.closest?.('form');
				// The form still submits what the row loaded with, and a changed package refuses that.
				const stale =
					item.can_run &&
					Object.entries(item.expected ?? {}).some(
						([name, value]) =>
							form?.querySelector(
								`input[name="ran_booster[${name}]"]`
							)?.value !== value
					);
				button.setAttribute(
					'data-update-can-run',
					item.can_run && !stale ? '1' : '0'
				);
				button.setAttribute(
					'data-ran-booster-settled-reason',
					(stale ? item.reload_reason : item.settled_reason) ?? ''
				);
			}
			if (button) {
				button.disabled =
					inProgress ||
					(needsAttention && !current) ||
					button.getAttribute('data-update-can-run') !== '1';
				if (inProgress) {
					button.setAttribute('aria-busy', 'true');
					button.setAttribute('aria-disabled', 'true');
				} else {
					button.removeAttribute('aria-busy');
					button.removeAttribute('aria-disabled');
					const wrapper = button.closest?.(
						'.ran-booster-reason-tooltip'
					);
					const reason = wrapper?.querySelector?.('[role="tooltip"]');
					const settledReason = button.getAttribute(
						'data-ran-booster-settled-reason'
					);
					if (button.disabled && reason && settledReason) {
						// The row loaded mid-reinstall, so its bubble still gives that as the reason.
						reason.textContent = settledReason;
						button.setAttribute('aria-disabled', 'true');
						button.setAttribute('aria-describedby', reason.id);
						wrapper.setAttribute(
							'data-ran-booster-reason-tooltip',
							''
						);
						if (
							window.ranBoosterReasonTooltipInitialized === true
						) {
							button.disabled = false;
							button.removeAttribute('title');
						} else {
							button.setAttribute('title', settledReason);
						}
					} else {
						// Enabled, or disabled with no reason to give: drop the in-progress one.
						button.removeAttribute('title');
						button.removeAttribute('aria-describedby');
						wrapper?.removeAttribute(
							'data-ran-booster-reason-tooltip'
						);
						if (reason) {
							reason.textContent = '';
							reason.hidden = true;
						}
					}
				}
				button.classList.toggle(
					'ran-booster-update-is-active',
					inProgress
				);
			}
			if (buttonLabel) {
				if (inProgress) {
					const activeLabel =
						state === 'running'
							? labels.updatingButton
							: labels.queuedButton;
					if (activeLabel) {
						buttonLabel.textContent = activeLabel;
					}
				} else {
					let nextLabel =
						button?.getAttribute('data-idle-label') || '';
					// Unless eligibility was read and the row is runnable again.
					if (
						needsAttention &&
						!(
							current &&
							button?.getAttribute('data-update-can-run') === '1'
						)
					) {
						nextLabel = labels.needsAttention;
					}
					buttonLabel.textContent = nextLabel;
				}
			}
			if (message) {
				let nextMessage = '';
				if (state === 'succeeded') {
					nextMessage = labels.successMessage;
				} else if (state === 'failed') {
					nextMessage = labels.failureMessage;
				} else if (state === 'needs_attention') {
					nextMessage = labels.attentionMessage;
				}
				message.textContent = nextMessage;
			}
			if (state === 'failed' || state === 'needs_attention') {
				observedFailure = true;
			} else if (state === 'succeeded') {
				announceSuccess(labels.successMessage);
			}

			return !inProgress;
		}

		function schedule() {
			if (stopped) {
				return;
			}
			pruneDisconnected();
			if (tracked.size && polls < maxPolls) {
				timerId = window.setTimeout(poll, interval);
			} else if (tracked.size) {
				stopWithMessage(settings.labels.unavailableMessage);
			} else {
				stopPolling();
			}
		}

		async function poll() {
			timerId = null;
			if (stopped) {
				return;
			}
			pruneDisconnected();
			if (!tracked.size) {
				stopPolling();
				return;
			}
			if (document.hidden) {
				schedule();
				return;
			}

			++polls;
			const entries = Array.from(tracked);
			for (let offset = 0; offset < entries.length; offset += 20) {
				if (stopped) {
					return;
				}
				const batch = entries.slice(offset, offset + 20);
				const body = new window.URLSearchParams();
				body.set('action', settings.action);
				body.set('nonce', settings.nonce);
				body.set(
					'package_type',
					document
						.querySelector('[data-ran-booster-bulk-form]')
						?.getAttribute('data-package-type-singular') || ''
				);
				batch.forEach(function ([id, { reference }]) {
					body.set('attempts[' + id + ']', reference);
				});

				try {
					activeController =
						typeof window.AbortController === 'function'
							? new window.AbortController()
							: null;
					const fetchOptions = {
						method: 'POST',
						credentials: 'same-origin',
						headers: {
							'Content-Type':
								'application/x-www-form-urlencoded; charset=UTF-8',
						},
						body: body.toString(),
					};
					if (activeController) {
						fetchOptions.signal = activeController.signal;
					}
					const response = await window.fetch(
						settings.ajaxUrl,
						fetchOptions
					);
					const payload = await response.json();
					activeController = null;
					if (stopped) {
						return;
					}
					if (
						!response.ok ||
						!payload.success ||
						!payload.data?.items
					) {
						throw new Error('Package update progress failed.');
					}

					batch.forEach(function ([id, entry]) {
						if (entry.row.isConnected === false) {
							tracked.delete(id);
							return;
						}
						const item = payload.data.items[id];
						if (
							!item ||
							String(item.attempt_id) !== id ||
							item.reference !== entry.reference
						) {
							return;
						}
						if (updateRow(entry.row, item)) {
							tracked.delete(id);
							if (item.state === 'skipped') {
								++skipped;
							}
						}
					});
					updateSummary();
				} catch (error) {
					activeController = null;
					if (stopped || error?.name === 'AbortError') {
						return;
					}
					++failures;
					if (failures >= 3) {
						stopWithMessage(settings.labels.unavailableMessage);
					}
					schedule();
					return;
				}
			}
			if (stopped) {
				return;
			}
			failures = 0;
			schedule();
		}

		schedule();
	}
})();
