/**
 * Managed package list, create, and edit admin interactions using delegated events and OOB progress polling.
 * Owns dirty-form leave guards, save-and-check, bulk controls, Create source/summary sync,
 * policy/reinstall controls, confirmed removals, readopt shortcuts, and update progress polling.
 */
(function () {
	'use strict';
	const { __, _n, _x, sprintf } = wp.i18n;
	const q = (root, sel) => root?.querySelector?.(sel) || null;
	const qa = (root, sel) => Array.from(root?.querySelectorAll?.(sel) || []);
	const attr = (el, name) => el?.getAttribute?.(name) || '';
	const has = (el, name) => Boolean(el?.hasAttribute?.(name));
	const setOrRemove = (el, name, value) =>
		value ? el.setAttribute?.(name, value) : el.removeAttribute?.(name);
	const dispatch = (target, name, detail, bubbles = false) => {
		if (
			typeof target?.dispatchEvent === 'function' &&
			typeof window?.CustomEvent === 'function'
		) {
			target.dispatchEvent(
				new window.CustomEvent(name, { bubbles, detail })
			);
		}
	};

	let packageLeaveState;
	let packageLeaveForm;
	const submittedPackageFingerprints = new WeakMap();
	const leaveSubmitBound = new WeakSet();
	const createReleaseStates = new WeakMap();
	const bulkConfirmBypass = new WeakSet();

	function toggleDescribedBy(control, id, add) {
		if (!id || typeof control?.getAttribute !== 'function') {
			return;
		}
		const ids = attr(control, 'aria-describedby')
			.split(/\s+/)
			.filter((token) => token && token !== id);
		if (add) {
			ids.push(id);
		}
		setOrRemove(control, 'aria-describedby', ids.join(' '));
	}

	function openDisclosureHost(host) {
		if (!host) {
			return false;
		}
		const trigger = q(
			host,
			'[role="button"][aria-expanded], button[aria-expanded], [role="button"]'
		);
		if (attr(trigger, 'aria-expanded') === 'false') {
			trigger.click?.();
			return true;
		}
		const details = q(
			host,
			':scope > details:not([open]), details:not([open])'
		);
		if (!trigger && details) {
			details.open = true;
			return true;
		}
		return false;
	}

	function revealBranchSettingsDisclosure(el) {
		return openDisclosureHost(
			el?.closest?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"], [data-ran-booster-ui-disclosure="package-branch-advanced"]'
			)
		);
	}

	function syncBranchDisclosureInput(input) {
		if (
			!input?.matches?.(
				'.ran-booster-branch-input, .ran-booster-subdirectory-input'
			) ||
			!input.closest?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"]'
			)
		) {
			return;
		}
		const initial = (input.defaultValue ?? input.value ?? '').trim();
		if (
			(input.value || '').trim() !== initial ||
			attr(input, 'aria-invalid') === 'true'
		) {
			revealBranchSettingsDisclosure(input);
		}
	}

	function syncReinstallTooltips(scope = document) {
		if (window.ranBoosterReasonTooltipInitialized !== true) {
			return;
		}
		const sel =
			'.ran-booster-package-row__update-form [data-ran-booster-reason-tooltip] [data-ran-booster-update-button]';
		const buttons = qa(scope, sel);
		if (!buttons.length && scope !== document) {
			buttons.push(
				...qa(
					scope,
					'[data-ran-booster-reason-tooltip] [data-ran-booster-update-button]'
				)
			);
		}
		buttons.forEach((button) => {
			if (attr(button, 'aria-disabled') !== 'true') {
				return;
			}
			button.disabled = false;
			button.removeAttribute?.('title');
		});
	}

	function consumeAdvancedSettingsOpenRequest() {
		const url = new URL(window.location.href);
		if (!url.searchParams.has('ran_booster_open_advanced')) {
			return;
		}
		url.searchParams.delete('ran_booster_open_advanced');
		window.history.replaceState(window.history.state, '', url);
	}

	function syncLeaveGuard() {
		const form = q(
			document,
			'#ran-booster-package-edit-form, #ran-booster-package-create-form'
		);
		if (!form) {
			packageLeaveForm = undefined;
			packageLeaveState = undefined;
			return;
		}
		if (form === packageLeaveForm && leaveSubmitBound.has(form)) {
			return;
		}
		packageLeaveForm = form;
		const editableControls = () =>
			Array.from(form.elements || []).filter(
				(c) =>
					(!c.disabled || has(c, 'data-ran-booster-busy-disabled')) &&
					c.name?.startsWith('ran_booster[') &&
					!['hidden', 'button', 'submit', 'reset', 'image'].includes(
						c.type
					)
			);
		const controlValue = (c) =>
			['checkbox', 'radio'].includes(c.type) ? c.checked : c.value;
		const fingerprint = () =>
			JSON.stringify(
				editableControls().map((c) => [c.name, controlValue(c)])
			);
		const expectedValue = (name) => {
			if (!name.startsWith('ran_booster[') || !name.endsWith(']')) {
				return undefined;
			}
			const expName = `ran_booster[expected_${name.slice('ran_booster['.length, -1)}]`;
			const exp =
				typeof form.elements?.namedItem === 'function'
					? form.elements.namedItem(expName)
					: Array.from(form.elements || []).find(
							(item) => item.name === expName
						);
			return typeof exp?.value === 'string' ? exp.value : undefined;
		};
		let attempted = has(form, 'data-ran-booster-attempted');
		let initial = attempted
			? JSON.stringify(
					editableControls().map((c) => {
						const expected = expectedValue(c.name);
						return [
							c.name,
							expected !== undefined ? expected : controlValue(c),
						];
					})
				)
			: fingerprint();
		const state = {
			fingerprint,
			changed: () => fingerprint() !== initial,
			dirty: () => attempted || fingerprint() !== initial,
			markSaved: (savedFingerprint) => {
				initial = savedFingerprint;
				attempted = false;
			},
			submitting: false,
		};
		packageLeaveState = state;
		if (!leaveSubmitBound.has(form)) {
			leaveSubmitBound.add(form);
			form.addEventListener('submit', (event) => {
				queueMicrotask(() => {
					state.submitting = !event.defaultPrevented;
				});
			});
		}
	}

	function editContext() {
		const form = q(document, '#ran-booster-package-edit-form');
		const saveButton = q(
			document,
			'[data-ran-booster-package-settings-save]'
		);
		return {
			form,
			saveButton,
			ready: Boolean(
				form &&
				saveButton &&
				packageLeaveForm === form &&
				typeof packageLeaveState?.changed === 'function'
			),
		};
	}

	function syncSaveAndCheckButton(button, saveButton, shouldMorph) {
		if (
			!button ||
			button.disabled ||
			attr(button, 'aria-disabled') === 'true'
		) {
			return false;
		}
		if (attr(button, 'aria-busy') === 'true') {
			return button.dataset?.ranBoosterMorphed === '1';
		}
		if (!has(button, 'data-ran-booster-check-label')) {
			button.setAttribute(
				'data-ran-booster-check-label',
				button.textContent
			);
		}
		if (!has(button, 'data-ran-booster-check-busy-label')) {
			button.setAttribute(
				'data-ran-booster-check-busy-label',
				attr(button, 'data-ran-booster-busy-label')
			);
		}
		if (!has(button, 'data-ran-booster-check-busy-message')) {
			button.setAttribute(
				'data-ran-booster-check-busy-message',
				attr(button, 'data-ran-booster-busy-message')
			);
		}
		const morph =
			shouldMorph &&
			!saveButton.disabled &&
			attr(saveButton, 'aria-disabled') !== 'true';
		if (button.dataset) {
			button.dataset.ranBoosterMorphed = morph ? '1' : '0';
		}
		const nextLabel = morph
			? __('Save and check', 'ran-booster')
			: attr(button, 'data-ran-booster-check-label') ||
				button.textContent;
		if (button.textContent !== nextLabel) {
			button.textContent = nextLabel;
		}
		setOrRemove(
			button,
			'data-ran-booster-busy-label',
			morph
				? attr(saveButton, 'data-ran-booster-busy-label') ||
						__('Saving…', 'ran-booster')
				: attr(button, 'data-ran-booster-check-busy-label')
		);
		setOrRemove(
			button,
			'data-ran-booster-busy-message',
			morph
				? attr(saveButton, 'data-ran-booster-busy-message') ||
						__(
							'Saving package settings. This can take a few seconds.',
							'ran-booster'
						)
				: attr(button, 'data-ran-booster-check-busy-message')
		);
		return morph;
	}

	function syncSaveAndCheck(target) {
		const { form, saveButton, ready } = editContext();
		if (!ready) {
			return;
		}
		const buttons = qa(document, '[data-ran-booster-save-and-check]');
		if (
			target &&
			target !== saveButton &&
			target !== form &&
			!buttons.some(
				(b) =>
					target === b ||
					target === b.form ||
					target === b.closest?.('form')
			)
		) {
			return;
		}
		const changed = packageLeaveState.changed();
		buttons.forEach((button) =>
			syncSaveAndCheckButton(button, saveButton, changed)
		);
	}

	function getActiveSource(sourceControls) {
		const selected = qa(
			sourceControls,
			'[data-ran-booster-source-choice]'
		).find(
			(tab) =>
				tab.checked === true || tab.classList?.contains?.('is-selected')
		);
		return attr(selected, 'data-ran-booster-source-choice') || 'branch';
	}

	function renderSummaryBadge(container, label, intent) {
		if (!container) {
			return;
		}
		const badge = q(container, '[data-ran-booster-badge]');
		if (badge && window.ranBoosterBadge?.update) {
			window.ranBoosterBadge.update(
				badge,
				label || '',
				label ? intent : 'none'
			);
		} else {
			container.textContent = label || '';
		}
		container.hidden = !label;
	}

	function syncInstallSummary(form, sourceControls) {
		const summaryAside =
			q(
				form.closest?.('.ran-booster-package-settings'),
				'[data-ran-booster-install-summary]'
			) || q(document, '[data-ran-booster-install-summary]');
		if (!summaryAside) {
			return;
		}
		const sq = (part) =>
			q(summaryAside, `[data-ran-booster-install-summary-${part}]`);
		const setRow = (part, label, intent = 'none') => {
			const badgeEl = sq(`${part}-badge`);
			if (badgeEl) {
				renderSummaryBadge(badgeEl, label, intent);
			} else {
				const valueEl = sq(`${part}-value`);
				if (valueEl) {
					valueEl.textContent = label;
				}
			}
		};
		const repository = q(form, '.ran-booster-repository-input');
		const branchInput = q(form, '.ran-booster-branch-input');
		const repositoryFound =
			attr(form, 'data-ran-booster-repository-found') === '1';
		const activeSource = getActiveSource(sourceControls);
		const connectOpt = q(form, '[data-ran-booster-connect-select]')
			?.selectedOptions?.[0];
		const linking =
			activeSource === 'branch' &&
			Boolean(connectOpt?.value && attr(connectOpt, 'data-working-copy'));
		const releaseState = createReleaseStates.get(form) || {
			channel: 'stable',
			version: '',
		};

		const repoRow = sq('repository');
		if (repoRow) {
			repoRow.hidden = !repositoryFound;
		}
		const repoValueEl = sq('repository-value');
		const repoText = (repository?.value || '').trim();
		if (repoValueEl) {
			repoValueEl.textContent =
				repositoryFound && repoText !== '' ? repoText : '—';
		}

		const repoMetaEl = sq('repository-meta');
		if (repoMetaEl) {
			const pSel = q(form, '.ran-booster-provider-input');
			const pOpt = pSel?.options?.[pSel.selectedIndex];
			const pLabel = (
				attr(pOpt, 'data-label') ||
				pOpt?.textContent ||
				''
			).trim();
			const cSel = q(form, '.ran-booster-credential-input');
			const cLabel = cSel?.value
				? (cSel.options?.[cSel.selectedIndex]?.textContent || '')
						.split(' — ')[0]
						.trim()
				: '';
			const accessLabel = cLabel || __('Public', 'ran-booster');
			repoMetaEl.textContent = pLabel
				? sprintf(
						/* translators: 1: Git provider label, 2: Public or selected credential label. */
						_x(
							'%1$s · %2$s',
							'provider and repository access summary',
							'ran-booster'
						),
						pLabel,
						accessLabel
					)
				: accessLabel;
		}

		const sourceRow = sq('source');
		if (sourceRow) {
			sourceRow.hidden = !repositoryFound;
		}
		const sourceValueEl = sq('source-value');
		const sourceLabelEl = sq('source-label');
		const sourceBadgeEl = sq('source-badge');
		const sourceMetaEl = sq('source-meta');
		if (activeSource === 'release_asset') {
			const activeChannel =
				releaseState.channel ||
				q(form, 'input[name="release_channel"]:checked')?.value ||
				'stable';
			const trackLabel =
				activeChannel === 'prerelease'
					? __('Preview track', 'ran-booster')
					: __('Stable track', 'ran-booster');
			if (sourceLabelEl) {
				sourceLabelEl.textContent = __('Releases', 'ran-booster');
				renderSummaryBadge(sourceBadgeEl, trackLabel, 'none');
			} else if (sourceValueEl) {
				sourceValueEl.textContent = sprintf(
					/* translators: %s: selected release track. */
					__('Releases · %s', 'ran-booster'),
					trackLabel
				);
			}
			if (sourceMetaEl) {
				const cleanVer = releaseState.version
					.trim()
					.replace(/^[vV]+/, '');
				sourceMetaEl.textContent = cleanVer
					? sprintf(
							/* translators: %s: release version without leading v. */
							__('Installs v%s', 'ran-booster'),
							cleanVer
						)
					: '';
				sourceMetaEl.hidden = !cleanVer;
			}
		} else {
			if (sourceLabelEl) {
				sourceLabelEl.textContent = __('Branch', 'ran-booster');
				renderSummaryBadge(sourceBadgeEl, '', 'none');
			} else if (sourceValueEl) {
				sourceValueEl.textContent = __('Branch', 'ran-booster');
			}
			if (sourceMetaEl) {
				const branchName = (branchInput?.value || '').trim();
				let branchText;
				if (linking) {
					branchText = branchName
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
					branchText = branchName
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
				sourceMetaEl.textContent = branchText;
				sourceMetaEl.hidden = false;
			}
		}

		if (sq('updates-badge') || sq('updates-value')) {
			const policy =
				q(
					form,
					'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
				)?.value || 'manual';
			const policyMap = {
				automatic: [__('Automatic', 'ran-booster'), 'stable'],
				disabled: [
					_x('Disabled', 'updates policy', 'ran-booster'),
					'none',
				],
			};
			const [policyLabel, policyIntent] = policyMap[policy] || [
				__('Manual', 'ran-booster'),
				'informational',
			];
			setRow('updates', policyLabel, policyIntent);
		}

		const pausedBadge = sq('paused');
		if (pausedBadge) {
			pausedBadge.hidden = !(
				Boolean(q(form, '#ran-booster-branch-paused-warning')) &&
				activeSource === 'branch'
			);
		}

		setRow(
			'wordpress',
			linking
				? __('Unchanged', 'ran-booster')
				: __('Inactive', 'ran-booster')
		);
		const wpMetaEl = sq('wordpress-meta');
		if (wpMetaEl) {
			wpMetaEl.hidden = linking;
			if (!linking) {
				wpMetaEl.textContent = __(
					'Activate it after installing.',
					'ran-booster'
				);
			}
		}
	}

	function syncCreateForm(form) {
		const repository = q(form, '.ran-booster-repository-input');
		const sourceControls = q(form, '[data-ran-booster-source-controls]');
		const installActions = q(
			form,
			'[data-ran-booster-branch-install-actions]'
		);
		if (!repository || !sourceControls || !installActions) {
			return;
		}
		const credential = q(form, '.ran-booster-credential-input');
		const repositoryFound =
			attr(form, 'data-ran-booster-repository-found') === '1';
		if (!repositoryFound) {
			const state = createReleaseStates.get(form);
			if (state) {
				state.version = '';
			}
			qa(sourceControls, '[data-ran-booster-source-choice]').forEach(
				(card) => {
					const host =
						card.closest?.('[data-ran-booster-source-card]') ||
						card;
					card.classList?.toggle?.('is-selected', false);
					if (host !== card) {
						host.classList?.toggle?.('is-selected', false);
					}
					card.checked = false;
					renderSummaryBadge(
						q(host, '[data-ran-booster-source-badge]'),
						'',
						'none'
					);
				}
			);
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
			attr(form, 'data-ran-booster-package-mutation-available') !== '0';
		const activeSource = getActiveSource(sourceControls);
		const pausedRefusal =
			activeSource === 'branch' &&
			Boolean(q(form, '#ran-booster-branch-paused-warning'));
		const releaseBlocked =
			attr(form, 'data-ran-booster-release-install-in-flight') === '1' ||
			(activeSource === 'release_asset' &&
				attr(form, 'data-ran-booster-release-install-blocked') === '1');
		const managedMatch =
			attr(form, 'data-ran-booster-managed-match') === '1';
		const controlsDisabled = !repositoryReady || !mutationAvailable;
		const sourcePanes = q(
			sourceControls,
			'[data-ran-booster-source-panes]'
		);
		sourceControls.classList?.toggle?.('is-disabled', controlsDisabled);
		if (sourcePanes) {
			sourcePanes.disabled = controlsDisabled;
		} else {
			sourceControls.disabled = controlsDisabled;
		}
		qa(sourceControls, '[data-ran-booster-source-choice]').forEach(
			(choice) => {
				if (choice.tagName === 'INPUT') {
					choice.disabled = controlsDisabled;
				}
			}
		);
		const guidance = q(
			form,
			'[data-ran-booster-source-repository-guidance]'
		);
		if (guidance) {
			guidance.hidden = repositoryReady;
		}
		qa(installActions, 'button').forEach((button) => {
			button.disabled =
				!repositoryReady ||
				!mutationAvailable ||
				pausedRefusal ||
				releaseBlocked ||
				managedMatch;
		});
		syncInstallSummary(form, sourceControls);
	}

	function selectSourceChoiceTab(tab, sourceControls) {
		const tabs = qa(sourceControls, '[data-ran-booster-source-choice]');
		const panes = qa(sourceControls, '[data-ran-booster-source-pane]');
		const source = attr(tab, 'data-ran-booster-source-choice');
		if (
			!tabs.length ||
			!panes.length ||
			!source ||
			tab.disabled ||
			attr(tab, 'aria-disabled') === 'true'
		) {
			return;
		}
		tabs.forEach((candidate) => {
			const selected = candidate === tab;
			candidate.classList?.toggle?.('is-selected', selected);
			const host = candidate.closest?.('[data-ran-booster-source-card]');
			if (host && host !== candidate) {
				host.classList?.toggle?.('is-selected', selected);
			}
			candidate.checked = selected;
		});
		panes.forEach((pane) => {
			pane.hidden = attr(pane, 'data-ran-booster-source-pane') !== source;
		});
		const form = sourceControls.closest?.('form') || null;
		const branchLink = q(form, '[data-ran-booster-branch-link-choice]');
		if (branchLink) {
			branchLink.hidden = source !== 'branch';
		}
		const releaseErr = q(form, '[data-ran-booster-release-install-error]');
		if (releaseErr && source !== 'release_asset') {
			releaseErr.hidden = true;
		}
		qa(form, '[data-ran-booster-policy-source]').forEach((hint) => {
			hint.hidden =
				attr(hint, 'data-ran-booster-policy-source') !==
				(source === 'branch' ? 'branch' : 'release_asset');
		});
		dispatch(
			sourceControls,
			'ran-booster:package-source-changed',
			{ source },
			true
		);
	}

	function isEditDirty(settingsForm) {
		return packageLeaveForm === settingsForm && packageLeaveState
			? packageLeaveState.dirty()
			: has(settingsForm, 'data-ran-booster-attempted');
	}

	function revealUnsavedNotice(notice) {
		if (!notice) {
			return;
		}
		const wasHidden = notice.hidden;
		notice.hidden = false;
		if (wasHidden) {
			window.ranBoosterAnnounce?.(
				notice.textContent,
				'assertive',
				notice
			);
		}
	}

	function syncSourceUnsavedGuard() {
		const settingsForm = q(document, '#ran-booster-package-edit-form');
		const sourceShell = q(document, '[data-ran-booster-source-controls]');
		if (!settingsForm || !sourceShell) {
			return;
		}
		const dirty = isEditDirty(settingsForm);
		const notice = q(
			sourceShell,
			'[data-ran-booster-source-unsaved-notice]'
		);
		if (!dirty && notice) {
			notice.hidden = true;
		}
		const useReleases = q(document, '[data-ran-booster-use-releases]');
		if (
			!useReleases ||
			useReleases.dataset?.ranBoosterUseReleasesReady !== 'true'
		) {
			return;
		}
		useReleases.disabled = dirty;
		useReleases.setAttribute('aria-disabled', dirty ? 'true' : 'false');
		if (dirty && notice) {
			revealUnsavedNotice(notice);
			useReleases.setAttribute('aria-describedby', notice.id);
		} else {
			useReleases.removeAttribute('aria-describedby');
		}
	}

	function blockSourceTransitionIfDirty(event) {
		const settingsForm = q(document, '#ran-booster-package-edit-form');
		const sourceShell = q(document, '[data-ran-booster-source-controls]');
		if (!settingsForm || !sourceShell) {
			return;
		}
		if (!isEditDirty(settingsForm)) {
			syncSourceUnsavedGuard();
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation?.();
		revealUnsavedNotice(
			q(sourceShell, '[data-ran-booster-source-unsaved-notice]')
		);
	}

	function syncOperationField(field) {
		const select = q(field, '.ran-booster-deployment-policy-input');
		if (!select) {
			return;
		}
		const operation = field.closest?.(
			'.ran-booster-package-operation-settings'
		);
		const scope = operation ?? field;
		const notice = q(scope, '[data-ran-booster-local-development-warning]');
		if (notice) {
			notice.hidden = select.value === 'disabled';
		}
		const releaseWarning = q(
			scope,
			'[data-ran-booster-release-not-immutable-warning]'
		);
		if (releaseWarning) {
			const hide = select.value !== 'automatic';
			releaseWarning.hidden = hide;
			toggleDescribedBy(select, releaseWarning.id, !hide);
		}
		const save = q(
			document,
			'[data-ran-booster-package-settings-save][data-ran-booster-disable-updates-only="1"]'
		);
		if (save) {
			save.disabled = select.value !== 'disabled';
		}
		const reinstall =
			q(operation, '[data-ran-booster-settings-reinstall]') ||
			q(
				field.closest?.('.ran-booster-package-settings__main'),
				'[data-ran-booster-settings-reinstall]'
			) ||
			q(document, '[data-ran-booster-settings-reinstall]');
		if (!reinstall) {
			return;
		}
		if (
			attr(reinstall, 'data-ran-booster-repository-changed') === '1' ||
			attr(reinstall, 'data-ran-booster-working-copy') === '1'
		) {
			reinstall.disabled = true;
			reinstall.setAttribute('aria-disabled', 'true');
			reinstall.setAttribute('data-update-can-run', '0');
			return;
		}
		const wrapper = reinstall.closest?.('.ran-booster-reason-tooltip');
		const reason = q(wrapper, '[role="tooltip"]');
		const available =
			attr(reinstall, 'data-ran-booster-reinstall-capable') === '1' &&
			select.value !== 'disabled';
		const guarded = window.ranBoosterReasonTooltipInitialized === true;
		reinstall.disabled = !available && !guarded;
		if (guarded || available) {
			reinstall.removeAttribute('title');
		} else if (reason) {
			reinstall.setAttribute('title', reason.textContent);
		}
		reinstall.setAttribute('aria-disabled', available ? 'false' : 'true');
		reinstall.setAttribute('data-update-can-run', available ? '1' : '0');
		if (available) {
			wrapper?.removeAttribute('data-ran-booster-reason-tooltip');
			reinstall.removeAttribute('aria-describedby');
			if (reason) {
				reason.hidden = true;
			}
		} else {
			wrapper?.setAttribute('data-ran-booster-reason-tooltip', '');
			if (reason) {
				reinstall.setAttribute('aria-describedby', reason.id);
			}
		}
	}

	function syncOperationControls() {
		qa(document, '.ran-booster-deployment-policy-field').forEach(
			syncOperationField
		);
	}

	// Compatibility bridge for package mutation forms missing static hx-post or data-ran-booster-error-target.
	function syncUnmigratedMutationForms() {
		qa(
			document,
			'.ran-booster-admin form[method="post"][data-ran-booster-package-mutation]:not([data-ran-booster-native-submit]):not([hx-post][data-ran-booster-error-target])'
		).forEach((form) => {
			let hxPost = attr(form, 'action');
			try {
				const u = new URL(hxPost);
				hxPost = `${u.pathname}${u.search}${u.hash}`;
			} catch {
				// Relative actions already have the HTMX-safe form.
			}
			const attrs = {
				'data-ran-booster-enhanced-mutation': '',
				'data-ran-booster-error-target':
					'#ran-booster-package-mutation-error',
				'hx-post': hxPost,
				'hx-select': '#wpbody-content',
				'hx-swap': 'outerHTML show:none',
				'hx-sync': 'this:drop',
				'hx-target': '#wpbody-content',
			};
			let changed = false;
			Object.entries(attrs).forEach(([k, v]) => {
				if (!has(form, k)) {
					form.setAttribute(k, v);
					changed = true;
				}
			});
			if (changed && window.htmx?.process) {
				window.htmx.process(form);
			}
		});
	}

	function syncBulkForm(form) {
		if (!form?.id || attr(form, 'aria-busy') === 'true') {
			return null;
		}
		const selectAll = q(document, '[data-ran-booster-select-all]');
		const status = q(form, '[data-ran-booster-selection-status]');
		const apply = q(form, '[data-ran-booster-bulk-apply]');
		const action = q(form, 'select[name="ran_booster[bulk_action]"]');
		if (!selectAll || !status || !apply || !action) {
			return null;
		}
		const checkboxes = qa(
			document,
			'[data-ran-booster-package-checkbox]'
		).filter(
			(cb) =>
				attr(cb, 'form') === form.id &&
				(!cb.disabled || has(cb, 'data-ran-booster-busy-disabled'))
		);
		const singular =
			attr(form, 'data-package-type-singular') ||
			__('package', 'ran-booster');
		const plural =
			attr(form, 'data-package-type-label') ||
			__('packages', 'ran-booster');
		if (!checkboxes.length) {
			selectAll.disabled = true;
			apply.disabled = true;
			status.textContent = sprintf(
				/* translators: %s is plugins or themes. */
				__('0 %s selected', 'ran-booster'),
				plural
			);
			return {
				checkboxes,
				eligibleForReinstall: 0,
				selected: 0,
				singular,
				status,
				apply,
				action,
			};
		}
		const selectedBoxes = checkboxes.filter((cb) => cb.checked);
		const selected = selectedBoxes.length;
		const eligibleForReinstall = selectedBoxes.filter(
			(cb) =>
				attr(cb, 'data-ran-booster-branch-reinstall-eligible') !== '0'
		).length;
		selectAll.disabled = false;
		selectAll.checked = selected === checkboxes.length;
		selectAll.indeterminate = selected > 0 && selected < checkboxes.length;
		const selectionMessage = sprintf(
			/* translators: 1: number of selected packages, 2: package type label. */
			_n(
				'%1$d %2$s selected',
				'%1$d %2$s selected',
				selected,
				'ran-booster'
			),
			selected,
			selected === 1 ? singular : plural
		);
		status.textContent =
			action.value === 'queue-update' && selected > eligibleForReinstall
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
		return {
			checkboxes,
			eligibleForReinstall,
			selected,
			singular,
			status,
			apply,
			action,
		};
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

		const isPoll = (elt) =>
			elt?.getAttribute?.('data-ran-booster-poll') === 'package-progress';
		const pollRow = (elt) =>
			isPoll(elt)
				? elt.closest?.('[data-ran-booster-package-progress]') || null
				: null;

		// Send current row state so server skips redundant OOB swaps on unchanged every-3s ticks.
		document.addEventListener('htmx:configRequest', (event) => {
			const row = event.detail?.parameters
				? pollRow(event.detail.elt)
				: null;
			const prev = row?.getAttribute?.('data-attempt-state') || '';
			if (prev) {
				event.detail.parameters.previous_state = prev;
			}
		});

		// Visibility gating and poll cap without HTMX allowEval expressions.
		document.addEventListener('htmx:beforeRequest', (event) => {
			const elt = event.detail?.elt;
			if (!isPoll(elt)) {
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

		// Preserve keyboard focus if an OOB button transition replaces the focused Reinstall button.
		document.addEventListener('htmx:beforeSwap', (event) => {
			const elt = event.detail?.elt;
			const row = pollRow(elt);
			if (!row) {
				return;
			}
			if (elt.dataset) {
				delete elt.dataset.ranBoosterRestoreFocusId;
			}
			const active = (row.ownerDocument || document).activeElement;
			if (
				active?.id &&
				row.contains?.(active) &&
				active.matches?.('[data-ran-booster-update-button]') &&
				elt.dataset
			) {
				elt.dataset.ranBoosterRestoreFocusId = active.id;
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
			const state = event.detail?.state || '';
			if (!row || !state) {
				return;
			}
			if (elt.dataset) {
				delete elt.dataset.ranBoosterPollFailures;
			}
			if (event.detail.unchanged === true) {
				if (elt.dataset) {
					delete elt.dataset.ranBoosterRestoreFocusId;
				}
				return;
			}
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
			if (event.detail.settled === true) {
				syncReinstallTooltips(row);
				const focusId = elt.dataset?.ranBoosterRestoreFocusId;
				if (focusId) {
					delete elt.dataset.ranBoosterRestoreFocusId;
					const doc = row.ownerDocument || document;
					const nextBtn = doc.getElementById?.(focusId);
					if (
						nextBtn &&
						!nextBtn.disabled &&
						doc.activeElement !== nextBtn
					) {
						nextBtn.focus?.({ preventScroll: true });
					}
				}
				elt.remove?.();
			} else if (elt.dataset) {
				delete elt.dataset.ranBoosterRestoreFocusId;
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
		});

		const onError = (event) => {
			const elt = event.detail?.elt;
			if (!isPoll(elt)) {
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

	function syncPackageAdmin() {
		syncUnmigratedMutationForms();
		syncLeaveGuard();
		syncOperationControls();
		qa(document, '[data-ran-booster-package-create="1"]').forEach(
			syncCreateForm
		);
		qa(
			document,
			'[data-ran-booster-ui-disclosure="package-branch-settings"] .ran-booster-branch-input, [data-ran-booster-ui-disclosure="package-branch-settings"] .ran-booster-subdirectory-input'
		).forEach(syncBranchDisclosureInput);
		syncSourceUnsavedGuard();
		syncSaveAndCheck();
		syncReinstallTooltips();
		qa(document, '[data-ran-booster-confirmed-package-removal]').forEach(
			(form) => {
				const confirm = q(
					form,
					'[data-ran-booster-package-removal-confirm]'
				);
				const submit = q(
					form,
					'[data-ran-booster-package-removal-submit]'
				);
				if (confirm && submit) {
					submit.disabled = !confirm.checked;
				}
			}
		);
		const bulkForm = q(document, '[data-ran-booster-bulk-form]');
		if (bulkForm) {
			syncBulkForm(bulkForm);
		}
		initPackageUpdateProgress();
	}

	// Single delegated document-level event bindings (survive HTMX swaps and history restores cleanly).
	const resetLeaveSubmitting = () => {
		if (packageLeaveState) {
			packageLeaveState.submitting = false;
		}
	};
	window.addEventListener('pageshow', resetLeaveSubmitting);
	window.navigation?.addEventListener?.(
		'navigateerror',
		resetLeaveSubmitting
	);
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

	if (window.ranBoosterReasonTooltipInitialized !== true) {
		document.addEventListener(
			'ran-booster:reason-tooltip-ready',
			() => {
				syncReinstallTooltips();
				syncOperationControls();
			},
			{ once: true }
		);
	}

	document.addEventListener(
		'invalid',
		(event) => revealBranchSettingsDisclosure(event.target),
		true
	);
	document.addEventListener('ran-booster:enhanced-mutation-idle', (event) => {
		const target = event.detail?.target;
		syncSaveAndCheck(target);
		if (target?.matches?.('[data-ran-booster-bulk-form]')) {
			syncBulkForm(target);
		}
	});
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
			syncSaveAndCheck(target);
		}
	});

	document.addEventListener(
		'htmx:beforeRequest',
		(event) => {
			const elt = event.detail?.elt || event.target;
			if (elt?.matches?.('form[data-ran-booster-source-transition]')) {
				blockSourceTransitionIfDirty(event);
				return;
			}
			const xhr = event.detail?.xhr;
			if (
				!xhr ||
				!packageLeaveState ||
				!has(elt, 'data-ran-booster-package-settings-save') ||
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

	// Suppress the dirty-form leave guard before HTMX navigates on a 2xx HX-Redirect.
	document.addEventListener('htmx:beforeOnLoad', (event) => {
		const xhr = event.detail?.xhr;
		const elt = event.detail?.elt || event.target;
		const sourceForm = elt?.form || elt;
		const suppresses =
			sourceForm === packageLeaveForm ||
			has(sourceForm, 'data-ran-booster-suppresses-leave-guard');
		if (
			event.defaultPrevented ||
			!xhr ||
			!packageLeaveState ||
			!packageLeaveForm ||
			!suppresses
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

	document.addEventListener(
		'click',
		(event) => {
			const target = event.target;
			const sourceChoice = target?.closest?.(
				'[data-ran-booster-source-controls] [data-ran-booster-source-choice]'
			);
			if (sourceChoice) {
				if (
					sourceChoice.disabled ||
					attr(sourceChoice, 'aria-disabled') === 'true'
				) {
					event.preventDefault();
					return;
				}
				if (sourceChoice.getAttribute?.('href') !== null) {
					blockSourceTransitionIfDirty(event);
				}
				return;
			}

			const saveCheck = target?.closest?.(
				'[data-ran-booster-save-and-check]'
			);
			if (saveCheck) {
				const { form, saveButton, ready } = editContext();
				if (!ready) {
					return;
				}
				if (
					attr(saveButton, 'aria-busy') === 'true' ||
					attr(saveCheck, 'aria-busy') === 'true'
				) {
					event.preventDefault();
					event.stopImmediatePropagation?.();
					return;
				}
				if (
					!syncSaveAndCheckButton(
						saveCheck,
						saveButton,
						packageLeaveState.changed()
					)
				) {
					return;
				}
				event.preventDefault();
				event.stopImmediatePropagation?.();
				if (
					typeof window?.htmx?.trigger === 'function' &&
					has(saveButton, 'hx-post')
				) {
					dispatch(document, 'ran-booster:package-save-submitter', {
						target: saveButton,
						submitter: saveCheck,
					});
					try {
						window.htmx.trigger(saveButton, 'click');
					} finally {
						dispatch(
							document,
							'ran-booster:package-save-submitter',
							{
								target: saveButton,
								submitter: null,
							}
						);
					}
					return;
				}
				dispatch(document, 'ran-booster:native-submit-busy', {
					form,
					mode: 'arm',
					submitter: saveCheck,
				});
				try {
					form.requestSubmit?.(saveButton);
				} finally {
					dispatch(document, 'ran-booster:native-submit-busy', {
						form,
						mode: 'arm',
						submitter: null,
					});
				}
			}
		},
		true
	);

	document.addEventListener('click', (event) => {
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
		const policyLink = event.target?.closest?.(
			'a[href="#ran-booster-deployment-policy"]'
		);
		if (policyLink) {
			const dest = document.getElementById?.(
				'ran-booster-deployment-policy'
			);
			if (dest) {
				event.preventDefault();
				dest.scrollIntoView?.({ block: 'center' });
				dest.focus?.({ preventScroll: true });
			}
			return;
		}
		const readopt = event.target?.closest?.(
			'[data-ran-booster-readopt-shortcut]'
		);
		if (!readopt) {
			return;
		}
		const host = q(
			document,
			'[data-ran-booster-ui-disclosure="package-danger-zone"]'
		);
		const unlinkForm =
			q(host, '[data-ran-booster-unlink-form]') ||
			q(host, 'form[data-ran-booster-confirmed-package-removal]');
		const confirm = q(
			unlinkForm,
			'[data-ran-booster-package-removal-confirm]'
		);
		if (!host || !unlinkForm || !confirm) {
			return;
		}
		event.preventDefault();
		openDisclosureHost(host);
		const readoptInput = q(
			unlinkForm,
			'[data-ran-booster-readopt-input], input[name="ran_booster[readopt]"]'
		);
		if (readoptInput) {
			readoptInput.disabled = false;
			readoptInput.removeAttribute?.('disabled');
			readoptInput.value = '1';
		}
		const reduced = Boolean(
			window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches
		);
		(typeof host.scrollIntoView === 'function'
			? host
			: confirm
		).scrollIntoView?.({
			behavior: reduced ? 'auto' : 'smooth',
			block: 'nearest',
		});
		confirm.focus?.();
	});

	const handleFieldUpdate = (event) => {
		const el = event.target;
		if (!el) {
			return;
		}
		syncBranchDisclosureInput(el);
		const createForm = el.closest?.(
			'[data-ran-booster-package-create="1"]'
		);
		if (createForm) {
			if (
				event.type === 'input' &&
				el.matches?.('.ran-booster-subdirectory-input')
			) {
				const err = q(
					createForm,
					'[data-ran-booster-field-error="subdirectory"]'
				);
				if (err) {
					err.hidden = true;
				}
				el.removeAttribute?.('aria-invalid');
				el.setCustomValidity?.('');
				toggleDescribedBy(el, err?.id, false);
			}
			syncCreateForm(createForm);
		}
		const editForm = q(document, '#ran-booster-package-edit-form');
		if (editForm && (el.form === editForm || editForm.contains?.(el))) {
			syncSaveAndCheck();
			if (
				!el.disabled &&
				![
					'button',
					'hidden',
					'image',
					'reset',
					'submit',
					'radio',
				].includes(el.type)
			) {
				syncSourceUnsavedGuard();
			}
		}
	};
	document.addEventListener('input', handleFieldUpdate);
	document.addEventListener('change', (event) => {
		const el = event.target;
		if (!el) {
			return;
		}
		if (el.matches?.('[data-ran-booster-source-choice]')) {
			const controls = el.closest?.('[data-ran-booster-source-controls]');
			if (controls && el.checked) {
				if (el.disabled || attr(el, 'aria-disabled') === 'true') {
					el.checked = false;
					const active = qa(
						controls,
						'[data-ran-booster-source-choice]'
					).find(
						(c) =>
							c !== el && c.classList?.contains?.('is-selected')
					);
					if (active) {
						active.checked = true;
					}
					return;
				}
				selectSourceChoiceTab(el, controls);
			}
		}
		if (el.matches?.('.ran-booster-deployment-policy-input')) {
			const field = el.closest?.('.ran-booster-deployment-policy-field');
			if (field) {
				syncOperationField(field);
			}
		}
		if (el.matches?.('[data-ran-booster-package-removal-confirm]')) {
			const form = el.closest?.(
				'[data-ran-booster-confirmed-package-removal]'
			);
			const submit = q(form, '[data-ran-booster-package-removal-submit]');
			if (submit) {
				submit.disabled = !el.checked;
			}
		}
		const bulkForm = q(document, '[data-ran-booster-bulk-form]');
		if (bulkForm && attr(bulkForm, 'aria-busy') !== 'true') {
			if (el.matches?.('[data-ran-booster-select-all]')) {
				qa(document, '[data-ran-booster-package-checkbox]')
					.filter(
						(cb) =>
							attr(cb, 'form') === bulkForm.id &&
							(!cb.disabled ||
								has(cb, 'data-ran-booster-busy-disabled'))
					)
					.forEach((cb) => {
						cb.checked = el.checked;
					});
				syncBulkForm(bulkForm);
			} else if (
				el.matches?.(
					'[data-ran-booster-package-checkbox], select[name="ran_booster[bulk_action]"]'
				)
			) {
				syncBulkForm(bulkForm);
			}
		}
		handleFieldUpdate(event);
	});

	document.addEventListener(
		'ran-booster:repository-context-changed',
		(ev) => {
			const createForm =
				ev.target?.closest?.('[data-ran-booster-package-create="1"]') ||
				q(document, '[data-ran-booster-package-create="1"]');
			if (createForm) {
				syncCreateForm(createForm);
			}
			syncSaveAndCheck();
		}
	);
	document.addEventListener('ran-booster:package-source-changed', (ev) => {
		const createForm = ev.target?.closest?.(
			'[data-ran-booster-package-create="1"]'
		);
		if (createForm) {
			syncCreateForm(createForm);
		}
	});
	document.addEventListener('ran-booster:install-summary-sync', (ev) => {
		const createForm = ev.target?.closest?.(
			'[data-ran-booster-package-create="1"]'
		);
		if (!createForm) {
			return;
		}
		const state = createReleaseStates.get(createForm) || {
			channel: 'stable',
			version: '',
		};
		if (typeof ev.detail?.channel === 'string') {
			state.channel = ev.detail.channel;
		}
		if (typeof ev.detail?.version === 'string') {
			state.version = ev.detail.version;
		}
		createReleaseStates.set(createForm, state);
		syncCreateForm(createForm);
	});

	document.addEventListener(
		'submit',
		(event) => {
			const form = event.target;
			if (!form) {
				return;
			}
			if (form.matches?.('form[data-ran-booster-source-transition]')) {
				blockSourceTransitionIfDirty(event);
				return;
			}
			if (
				form.matches?.('[data-ran-booster-confirmed-package-removal]')
			) {
				const confirm = q(
					form,
					'[data-ran-booster-package-removal-confirm]'
				);
				const submit = q(
					form,
					'[data-ran-booster-package-removal-submit]'
				);
				if (confirm && !confirm.checked) {
					event.preventDefault();
					confirm.focus?.();
					if (submit) {
						submit.disabled = true;
					}
				}
				return;
			}
			if (!form.matches?.('[data-ran-booster-bulk-form]')) {
				return;
			}
			if (bulkConfirmBypass.delete(form)) {
				return;
			}
			const state = syncBulkForm(form);
			if (!state) {
				return;
			}
			if (state.selected < 1) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				state.status.textContent = sprintf(
					/* translators: %s: package type label. */
					__('Select at least one %s.', 'ran-booster'),
					state.singular
				);
				state.checkboxes[0]?.focus?.();
				return;
			}
			if (state.action.value !== 'queue-update') {
				return;
			}
			if (state.eligibleForReinstall < 1) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				state.status.textContent = __(
					'Select at least one branch package eligible for Reinstall.',
					'ran-booster'
				);
				return;
			}
			const msg =
				state.eligibleForReinstall === 1
					? attr(form, 'data-reinstall-confirm-singular')
					: attr(form, 'data-reinstall-confirm-plural').replace(
							'{count}',
							String(state.eligibleForReinstall)
						);
			if (!msg) {
				return;
			}
			const opened = Boolean(
				window.ranBoosterOpenDialog?.confirm?.(
					state.apply,
					attr(form, 'data-reinstall-confirm-title') ||
						__('Reinstall selected branches', 'ran-booster'),
					msg,
					() => {
						if (
							form.isConnected === false ||
							state.action.value !== 'queue-update' ||
							(syncBulkForm(form)?.eligibleForReinstall || 0) < 1
						) {
							return;
						}
						bulkConfirmBypass.add(form);
						try {
							if (typeof form.requestSubmit === 'function') {
								form.requestSubmit(state.apply);
							} else {
								form.submit?.();
							}
						} finally {
							bulkConfirmBypass.delete(form);
						}
					},
					() => {
						state.status.textContent = __(
							'Reinstall cancelled.',
							'ran-booster'
						);
					},
					{
						confirmButtonText:
							attr(form, 'data-reinstall-confirm-action') ||
							__('Reinstall', 'ran-booster'),
					}
				)
			);
			if (opened) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				return;
			}
			// eslint-disable-next-line no-alert -- Native fallback when the shared confirmation is unavailable.
			if (!window.confirm(msg)) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				state.status.textContent = __(
					'Reinstall cancelled.',
					'ran-booster'
				);
			}
		},
		true
	);

	window.wp.domReady(() => {
		consumeAdvancedSettingsOpenRequest();
		syncPackageAdmin();
	});
	document.addEventListener('htmx:afterSwap', (event) => {
		const id = event.detail?.target?.id;
		if (id === 'wpbody-content') {
			consumeAdvancedSettingsOpenRequest();
			syncPackageAdmin();
		} else if (
			id === 'ran-booster-package-edit-region' ||
			id === 'ran-booster-package-create-region'
		) {
			syncPackageAdmin();
		}
	});
	document.addEventListener('htmx:historyRestore', syncPackageAdmin);
})();
