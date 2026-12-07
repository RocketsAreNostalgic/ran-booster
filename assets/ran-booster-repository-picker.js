(function () {
	'use strict';
	const { __, _n, sprintf } = wp.i18n;

	function onDomReady(callback) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', callback, {
				once: true,
			});
			return;
		}

		callback();
	}

	let cleanupPicker = function () {};
	let pickerComponentsAvailable = false;

	onDomReady(initRepositoryPicker);

	document.addEventListener('htmx:beforeSwap', function (event) {
		if (
			event.detail?.target?.id !== 'wpbody-content' ||
			!event.detail.shouldSwap
		) {
			return;
		}

		cleanupPicker();
	});

	document.addEventListener('htmx:afterSwap', function (event) {
		if (
			['wpbody-content', 'ran-booster-package-edit-region'].includes(
				event.detail?.target?.id
			)
		) {
			initRepositoryPicker();
		}
	});

	function updateDeploymentPolicyAvailability(form, provider) {
		const select = form.querySelector(
			'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
		);

		if (!select) {
			return;
		}

		const automatic = Array.from(select.options).find(function (option) {
			return option.value === 'automatic';
		});

		if (!automatic) {
			return;
		}

		const supported = Boolean(provider && provider.webhooks);
		automatic.disabled = !supported;
		if (!supported && select.value === 'automatic') {
			select.value = 'manual';
		}
	}

	function updateRepositoryPickerAvailability(form, provider) {
		const button = form.querySelector(
			'.ran-booster-open-repository-picker'
		);

		// An installed package keeps its repository, so its picker stays locked.
		if (
			!button ||
			button.hasAttribute('data-ran-booster-repository-locked')
		) {
			return;
		}

		const supported = Boolean(
			pickerComponentsAvailable && provider && provider.browse
		);

		button.disabled = !supported;
		button.hidden = !supported;
		button.title = supported
			? ''
			: __(
					'Repository browsing is not available for this Git provider.',
					'ran-booster'
				);
	}

	function updateProviderTrustNotice(form, provider) {
		const notice = form.querySelector(
			'[data-ran-booster-provider-trust-notice]'
		);

		if (!notice) {
			return;
		}

		const text =
			provider && typeof provider.trust_notice === 'string'
				? provider.trust_notice
				: '';
		const target = notice.querySelector(
			'[data-ran-booster-provider-trust-notice-text]'
		);

		if (target) {
			target.textContent = text;
		}

		notice.hidden = !text;
	}

	function repositoryResultStatus(count, partialMessage) {
		const countMessage = sprintf(
			/* translators: %d is the number of repositories. */
			_n('%d repository', '%d repositories', count, 'ran-booster'),
			count
		);

		return partialMessage
			? countMessage + '. ' + partialMessage
			: countMessage;
	}

	function setRepositoryPickerLoading(list, isLoading) {
		const checking = isLoading === true;

		list.classList.toggle('is-checking', checking);
		list.setAttribute('aria-busy', checking ? 'true' : 'false');
	}

	function emptyRepositoryPickerState() {
		return {
			version: 2,
			lastProvider: '',
			providers: {},
		};
	}

	function normalizeRepositoryPickerState(value) {
		const state = emptyRepositoryPickerState();

		if (!value || typeof value !== 'object' || value.version !== 2) {
			return state;
		}

		if (
			typeof value.lastProvider === 'string' &&
			/^[a-z0-9][a-z0-9_-]{0,63}$/i.test(value.lastProvider)
		) {
			state.lastProvider = value.lastProvider;
		}

		if (!value.providers || typeof value.providers !== 'object') {
			return state;
		}

		Object.keys(value.providers).forEach(function (providerCode) {
			if (
				!/^[a-z0-9][a-z0-9_-]{0,63}$/i.test(providerCode) ||
				!value.providers[providerCode] ||
				typeof value.providers[providerCode] !== 'object'
			) {
				return;
			}

			const provider = value.providers[providerCode];
			const accessible =
				provider.accessible && typeof provider.accessible === 'object'
					? provider.accessible
					: {};
			const publicLookup =
				provider.public && typeof provider.public === 'object'
					? provider.public
					: {};
			const publicIdentity = ['anonymous', 'default', 'profile'].includes(
				publicLookup.identity
			)
				? publicLookup.identity
				: 'anonymous';

			state.providers[providerCode] = {
				mode: provider.mode === 'accessible' ? 'accessible' : 'public',
				accessible: {
					credentialId:
						typeof accessible.credentialId === 'string'
							? accessible.credentialId.slice(0, 191)
							: '',
					filter:
						typeof accessible.filter === 'string'
							? accessible.filter.slice(0, 2048)
							: '',
				},
				public: {
					identity: publicIdentity,
					profileId:
						publicIdentity === 'profile' &&
						typeof publicLookup.profileId === 'string'
							? publicLookup.profileId.slice(0, 191)
							: '',
					owner:
						typeof publicLookup.owner === 'string'
							? publicLookup.owner.slice(0, 255)
							: '',
					filter:
						typeof publicLookup.filter === 'string'
							? publicLookup.filter.slice(0, 2048)
							: '',
				},
			};
		});

		return state;
	}

	function readRepositoryPickerState(storage) {
		if (!storage) {
			return emptyRepositoryPickerState();
		}

		try {
			const value = storage.getItem('ran-booster-repository-picker');

			return value
				? normalizeRepositoryPickerState(JSON.parse(value))
				: emptyRepositoryPickerState();
		} catch {
			return emptyRepositoryPickerState();
		}
	}

	function writeRepositoryPickerState(storage, state) {
		if (!storage) {
			return;
		}

		try {
			storage.setItem(
				'ran-booster-repository-picker',
				JSON.stringify(normalizeRepositoryPickerState(state))
			);
		} catch {
			// Storage can be disabled by browser privacy policy.
		}
	}

	function repositoryPickerStorage(targetWindow) {
		try {
			return targetWindow.sessionStorage;
		} catch {
			return null;
		}
	}

	function repositoryPickerProviderState(state, providerCode) {
		if (
			!Object.prototype.hasOwnProperty.call(state.providers, providerCode)
		) {
			state.providers[providerCode] = {
				mode: 'public',
				accessible: {
					credentialId: '',
					filter: '',
				},
				public: {
					identity: 'default',
					profileId: '',
					owner: '',
					filter: '',
				},
			};
		}

		return state.providers[providerCode];
	}

	function restoreRepositoryPickerProvider(form, state, providers) {
		if (
			!form ||
			form.getAttribute('data-ran-booster-package-create') !== '1' ||
			form.getAttribute('data-ran-booster-explicit-provider') === '1'
		) {
			return false;
		}

		const provider = providers[state.lastProvider];
		const input = form.querySelector('.ran-booster-provider-input');
		const available =
			input &&
			provider &&
			provider.browse &&
			Array.from(input.options).some(function (option) {
				return option.value === state.lastProvider;
			});

		if (!available) {
			return false;
		}

		input.value = state.lastProvider;
		return true;
	}

	function autoOpenRepositoryPicker(form) {
		if (
			!form ||
			form.getAttribute('data-ran-booster-package-create') !== '1' ||
			form.getAttribute('data-ran-booster-open-picker') !== '1'
		) {
			return false;
		}

		const button = form.querySelector(
			'.ran-booster-open-repository-picker'
		);

		if (!button || button.disabled || button.hidden) {
			return false;
		}

		button.click();
		return true;
	}

	function repositoryPickerPublicProfileValue(
		lookup,
		savedLookup,
		availableProfileIds
	) {
		const available = Array.isArray(availableProfileIds)
			? availableProfileIds
			: [];

		if (!savedLookup || savedLookup.identity === 'anonymous') {
			return '';
		}

		if (
			savedLookup.identity === 'profile' &&
			available.includes(savedLookup.profileId)
		) {
			return savedLookup.profileId;
		}

		if (
			savedLookup.identity === 'default' &&
			lookup &&
			!lookup.stale &&
			available.includes(lookup.configured_id)
		) {
			return lookup.configured_id;
		}

		return '';
	}

	function repositoryPickerPublicProfiles(lookup, profiles) {
		const configured = Array.isArray(profiles)
			? profiles.filter(function (profile) {
					return profile && profile.configured !== false;
				})
			: [];

		if (!lookup || !lookup.supports_default) {
			return configured;
		}

		return configured.filter(function (profile) {
			return profile.id === lookup.configured_id;
		});
	}

	function repositoryPickerShowsCredentialsNotice(
		lookup,
		configuredProfiles,
		credentialsUrl
	) {
		return Boolean(
			lookup &&
			Array.isArray(configuredProfiles) &&
			configuredProfiles.length === 0 &&
			credentialsUrl
		);
	}

	function dispatchRepositoryContextChanged(form, reason) {
		if (!form || typeof window.CustomEvent !== 'function') {
			return;
		}

		form.dispatchEvent(
			new window.CustomEvent('ran-booster:repository-context-changed', {
				bubbles: true,
				detail: {
					reason,
				},
			})
		);
	}

	// A control can belong to a form through its form attribute without
	// being a descendant, so fall back to the form's elements collection.
	function findFormControl(form, selector) {
		if (!form) {
			return null;
		}

		const descendant = form.querySelector(selector);
		if (descendant) {
			return descendant;
		}

		return (
			Array.from(form.elements || []).find(function (element) {
				return (
					typeof element.matches === 'function' &&
					element.matches(selector)
				);
			}) || null
		);
	}

	function repositorySelectionControls(form) {
		const controls = {
			repository: findFormControl(form, '.ran-booster-repository-input'),
			branch: findFormControl(form, '.ran-booster-branch-input'),
			credential: findFormControl(form, '.ran-booster-credential-input'),
			provider: findFormControl(form, '.ran-booster-provider-input'),
			providerRepositoryId: findFormControl(
				form,
				'.ran-booster-provider-repository-id-input'
			),
			identitySource: findFormControl(
				form,
				'.ran-booster-provider-repository-identity-source-input'
			),
			publicLookupProfile: findFormControl(
				form,
				'.ran-booster-public-lookup-profile-input'
			),
		};

		return controls.repository && controls.branch ? controls : null;
	}

	// Every required control is found before the first write, so a missing
	// control leaves the form unchanged. Returns the repository input, or
	// null when nothing was applied.
	function applyRepositorySelection(form, repository, selection) {
		const controls = repositorySelectionControls(form);

		if (!controls) {
			return null;
		}

		let credentialInput = controls.credential;
		if (!credentialInput) {
			credentialInput = form.ownerDocument.createElement('input');
			credentialInput.type = 'hidden';
			credentialInput.name = 'ran_booster[credential_id]';
			credentialInput.className = 'ran-booster-credential-input';
			form.appendChild(credentialInput);
		}

		controls.repository.value = repository.locator || '';
		if (controls.provider) {
			controls.provider.value = repository.provider;
			selection.updateProviderForm(form);
		}
		if (controls.providerRepositoryId) {
			controls.providerRepositoryId.value =
				repository.provider_repository_id || '';
		}
		if (controls.identitySource) {
			controls.identitySource.value = 'picker';
		}
		if (controls.publicLookupProfile) {
			controls.publicLookupProfile.value =
				selection.publicLookupProfileId || '';
		}
		controls.branch.value = repository.default_branch || '';
		selection.selectCredential(
			credentialInput,
			repository.provider,
			selection.credentialId || ''
		);

		return controls.repository;
	}

	const branchSaveButtonDefaults = new WeakMap();

	function branchChangeBlockedReason(preview, form, doc) {
		const policySelector =
			'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]';
		const policyInput =
			findFormControl(form, policySelector) ||
			doc?.querySelector?.(policySelector);
		const policyDisabled = policyInput
			? policyInput.value === 'disabled'
			: preview.getAttribute(
					'data-ran-booster-branch-policy-disabled'
				) === '1';
		if (policyDisabled) {
			return 'disabled';
		}
		if (preview.getAttribute('data-ran-booster-branch-paused') === '1') {
			return 'paused';
		}
		if (
			preview.getAttribute('data-ran-booster-branch-working-copy') === '1'
		) {
			return 'working_copy';
		}
		return null;
	}

	function branchChangePreviewSummary(
		targetBranch,
		savedBranch,
		deployedCommit,
		blockedReason
	) {
		if (blockedReason === 'disabled') {
			return __(
				'Updates are set to Disabled, so changing the branch cannot be saved or installed. Change Updates to Manual or Automatic to install another branch.',
				'ran-booster'
			);
		}
		if (blockedReason === 'paused') {
			return __(
				'Branch updates are paused by a site setting, so changing the branch cannot be saved or installed right now.',
				'ran-booster'
			);
		}
		if (blockedReason === 'working_copy') {
			return __(
				'This package is a version-controlled working copy, so Booster cannot install another branch on save. Update it through its version-control workflow.',
				'ran-booster'
			);
		}
		if (!targetBranch) {
			return deployedCommit
				? sprintf(
						/* translators: 1: currently stored branch name, 2: short deployed commit hash. */
						__(
							"Saving installs the repository's default branch now, replacing %1$s @ %2$s.",
							'ran-booster'
						),
						savedBranch,
						deployedCommit
					)
				: sprintf(
						/* translators: %s: currently stored branch name. */
						__(
							"Saving installs the repository's default branch now, replacing %s.",
							'ran-booster'
						),
						savedBranch
					);
		}

		return deployedCommit
			? sprintf(
					/* translators: 1: target branch name, 2: currently stored branch name, 3: short deployed commit hash. */
					__(
						'Saving installs the %1$s branch now, replacing %2$s @ %3$s.',
						'ran-booster'
					),
					targetBranch,
					savedBranch,
					deployedCommit
				)
			: sprintf(
					/* translators: 1: target branch name, 2: currently stored branch name. */
					__(
						'Saving installs the %1$s branch now, replacing %2$s.',
						'ran-booster'
					),
					targetBranch,
					savedBranch
				);
	}

	function normalizePreviewSubdirectory(value) {
		const trimmed = (value || '').trim();
		if (!trimmed) {
			return '';
		}
		return !trimmed.startsWith('/') && trimmed.endsWith('/')
			? trimmed.slice(0, -1)
			: trimmed;
	}

	function subdirectoryChangePreviewSummary(targetSubdirectory) {
		const target = normalizePreviewSubdirectory(targetSubdirectory);
		if (!target) {
			return __(
				'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.',
				'ran-booster'
			);
		}

		return sprintf(
			/* translators: %s: target repository subdirectory. */
			__(
				'Saving updates the subdirectory to %s. It takes effect on the next deploy.',
				'ran-booster'
			),
			target
		);
	}

	function syncBranchChangeSaveButton(button, willInstall) {
		if (!button) {
			return;
		}
		if (!branchSaveButtonDefaults.has(button)) {
			branchSaveButtonDefaults.set(button, {
				hxRequest: button.getAttribute?.('hx-request') ?? null,
				busyLabel:
					button.getAttribute?.('data-ran-booster-busy-label') ??
					null,
				busyMessage:
					button.getAttribute?.('data-ran-booster-busy-message') ??
					null,
			});
		}
		if (willInstall) {
			button.removeAttribute?.('hx-request');
			button.setAttribute?.(
				'data-ran-booster-busy-label',
				__('Saving and installing…', 'ran-booster')
			);
			button.setAttribute?.(
				'data-ran-booster-busy-message',
				__(
					'Saving package settings and installing the new branch. This can take a few seconds.',
					'ran-booster'
				)
			);
			return;
		}
		const defaults = branchSaveButtonDefaults.get(button);
		if (defaults.hxRequest !== null) {
			button.setAttribute?.('hx-request', defaults.hxRequest);
		}
		if (defaults.busyLabel !== null) {
			button.setAttribute?.(
				'data-ran-booster-busy-label',
				defaults.busyLabel
			);
		}
		if (defaults.busyMessage !== null) {
			button.setAttribute?.(
				'data-ran-booster-busy-message',
				defaults.busyMessage
			);
		}
	}

	function syncBranchChangePreview(input) {
		const container =
			input.closest?.('.ran-booster-settings-field, td') ||
			input.parentElement;
		const preview = container?.querySelector?.(
			'[data-ran-booster-branch-change-preview]'
		);
		if (!preview) {
			return;
		}
		const form = input.form || null;
		const doc = input.ownerDocument || document;
		const saveButton =
			findFormControl(form, '[data-ran-booster-package-settings-save]') ||
			doc?.querySelector?.('[data-ran-booster-package-settings-save]') ||
			null;
		const subdirectorySelector =
			'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]';
		const subdirectoryInput =
			findFormControl(form, subdirectorySelector) ||
			doc?.querySelector?.(subdirectorySelector) ||
			null;
		const savedBranch = (
			preview.getAttribute('data-ran-booster-saved-branch') || ''
		).trim();
		const savedSubdirectory = normalizePreviewSubdirectory(
			preview.getAttribute('data-ran-booster-saved-subdirectory') || ''
		);
		const summary = preview.querySelector(
			'[data-ran-booster-branch-change-summary]'
		);
		const warnings = preview.querySelectorAll
			? Array.from(
					preview.querySelectorAll(
						'[data-ran-booster-branch-change-warning]'
					)
				)
			: [];
		const subdirectoryWarnings = preview.querySelectorAll
			? Array.from(
					preview.querySelectorAll(
						'[data-ran-booster-subdirectory-change-warning]'
					)
				)
			: [];
		const nextBranch = (input.value || '').trim();
		const nextSubdirectory = subdirectoryInput
			? normalizePreviewSubdirectory(subdirectoryInput.value || '')
			: savedSubdirectory;
		const branchChanged =
			Boolean(savedBranch) && nextBranch !== savedBranch;
		const subdirectoryChanged =
			Boolean(savedBranch) && nextSubdirectory !== savedSubdirectory;
		if (!branchChanged && !subdirectoryChanged) {
			preview.hidden = true;
			if (summary) {
				summary.textContent = '';
			}
			warnings.forEach(function (warning) {
				warning.hidden = true;
			});
			subdirectoryWarnings.forEach(function (warning) {
				warning.hidden = true;
			});
			syncBranchChangeSaveButton(saveButton, false);
			return;
		}
		const disclosureHost = input.closest?.(
			'[data-ran-booster-ui-disclosure="package-branch-settings"]'
		);
		if (disclosureHost) {
			const trigger = disclosureHost.querySelector?.('[role="button"]');
			if (trigger?.getAttribute?.('aria-expanded') === 'false') {
				trigger.click?.();
			} else if (!trigger) {
				const details = disclosureHost.querySelector?.(
					':scope > details:not([open])'
				);
				if (details) {
					details.open = true;
				}
			}
		}
		if (branchChanged) {
			const blockedReason = branchChangeBlockedReason(preview, form, doc);
			const deployedCommit = (
				preview.getAttribute('data-ran-booster-deployed-commit') || ''
			).trim();
			if (summary) {
				summary.textContent = branchChangePreviewSummary(
					nextBranch,
					savedBranch,
					deployedCommit,
					blockedReason
				);
			}
			warnings.forEach(function (warning) {
				warning.hidden = blockedReason !== null;
			});
			subdirectoryWarnings.forEach(function (warning) {
				warning.hidden = true;
			});
			syncBranchChangeSaveButton(saveButton, blockedReason === null);
			preview.hidden = false;
			return;
		}
		if (summary) {
			summary.textContent =
				subdirectoryChangePreviewSummary(nextSubdirectory);
		}
		warnings.forEach(function (warning) {
			warning.hidden = true;
		});
		subdirectoryWarnings.forEach(function (warning) {
			warning.hidden = false;
		});
		syncBranchChangeSaveButton(saveButton, false);
		preview.hidden = false;
	}

	function initRepositoryPicker() {
		cleanupPicker();
		const listeners = new AbortController();
		cleanupPicker = function () {
			listeners.abort();
		};
		const ui = window.ranBoosterUI;
		const dialog = ui?.Dialog;
		pickerComponentsAvailable = Boolean(
			ui?.version === '0.26.0' &&
			ui.Input &&
			dialog &&
			[
				'Root',
				'Popup',
				'Header',
				'Title',
				'Content',
				'CloseIconButton',
				'Portal',
			].every(function (part) {
				return dialog[part];
			}) &&
			wp.element?.createElement &&
			wp.element?.createRoot &&
			wp.element?.createPortal &&
			wp.element?.flushSync
		);
		const settings = window.ranBoosterRepoPicker || {};
		const providerList = Array.isArray(settings.providers)
			? settings.providers
			: [];
		const providers = {};

		providerList.forEach(function (provider) {
			if (provider && typeof provider.code === 'string') {
				providers[provider.code] = Object.assign({}, provider, {
					label: provider.label || __('Git provider', 'ran-booster'),
					owner_label:
						provider.owner_label || __('owner', 'ran-booster'),
					credential_profiles: Array.isArray(
						provider.credential_profiles
					)
						? provider.credential_profiles
						: [],
				});
			}
		});

		const pickerStorage = repositoryPickerStorage(window);
		const pickerState = readRepositoryPickerState(pickerStorage);
		const pickerButtons = document.querySelectorAll(
			'.ran-booster-open-repository-picker'
		);

		document
			.querySelectorAll('.ran-booster-provider-input')
			.forEach(function (providerInput) {
				const form = providerInput.form;

				if (!form) {
					return;
				}

				restoreRepositoryPickerProvider(form, pickerState, providers);
				updateProviderForm(form, false);
				providerInput.addEventListener(
					'change',
					function () {
						updateProviderForm(form, true);
						dispatchRepositoryContextChanged(form, 'provider');
						const provider = getFormProvider(form);
						if (provider && provider.browse) {
							pickerState.lastProvider = provider.code;
							writeRepositoryPickerState(
								pickerStorage,
								pickerState
							);
						}
					},
					{ signal: listeners.signal }
				);
			});

		document
			.querySelectorAll(
				'.ran-booster-credential-input, .ran-booster-branch-input'
			)
			.forEach(function (input) {
				const isBranch = input.classList.contains(
					'ran-booster-branch-input'
				);
				if (isBranch) {
					syncBranchChangePreview(input);
					input.addEventListener(
						'input',
						function () {
							syncBranchChangePreview(input);
						},
						{ signal: listeners.signal }
					);
				}
				input.addEventListener(
					'change',
					function () {
						if (isBranch) {
							syncBranchChangePreview(input);
						}
						dispatchRepositoryContextChanged(
							input.form,
							input.classList.contains(
								'ran-booster-credential-input'
							)
								? 'credential'
								: 'branch'
						);
					},
					{ signal: listeners.signal }
				);
			});

		document
			.querySelectorAll(
				'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
			)
			.forEach(function (subdirectoryInput) {
				function syncFromSubdirectory() {
					const branchInput =
						findFormControl(
							subdirectoryInput.form,
							'.ran-booster-branch-input'
						) ||
						document.querySelector('.ran-booster-branch-input');
					if (branchInput) {
						syncBranchChangePreview(branchInput);
					}
				}
				subdirectoryInput.addEventListener(
					'input',
					syncFromSubdirectory,
					{ signal: listeners.signal }
				);
				subdirectoryInput.addEventListener(
					'change',
					syncFromSubdirectory,
					{ signal: listeners.signal }
				);
			});

		document
			.querySelectorAll(
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
			)
			.forEach(function (policyInput) {
				policyInput.addEventListener(
					'change',
					function () {
						const branchInput =
							findFormControl(
								policyInput.form,
								'.ran-booster-branch-input'
							) ||
							document.querySelector('.ran-booster-branch-input');
						if (branchInput) {
							syncBranchChangePreview(branchInput);
						}
					},
					{ signal: listeners.signal }
				);
			});

		document
			.querySelectorAll('.ran-booster-repository-input')
			.forEach(function (input) {
				input.addEventListener(
					'input',
					function () {
						const form = input.form;
						const identityInput = form
							? input.form.querySelector(
									'.ran-booster-provider-repository-id-input'
								)
							: null;
						const identitySourceInput = form
							? form.querySelector(
									'.ran-booster-provider-repository-identity-source-input'
								)
							: null;
						const publicLookupProfileInput = form
							? form.querySelector(
									'.ran-booster-public-lookup-profile-input'
								)
							: null;

						if (identityInput) {
							identityInput.value = '';
						}
						if (identitySourceInput) {
							identitySourceInput.value = 'manual';
						}
						if (publicLookupProfileInput) {
							publicLookupProfileInput.value = '';
						}
					},
					{ signal: listeners.signal }
				);
				input.addEventListener(
					'change',
					function () {
						dispatchRepositoryContextChanged(
							input.form,
							'repository'
						);
					},
					{ signal: listeners.signal }
				);
			});

		if (!pickerComponentsAvailable) {
			pickerButtons.forEach(function (button) {
				button.disabled = true;
				button.hidden = true;
			});
		}
		if (!pickerButtons.length || !pickerComponentsAvailable) {
			return;
		}

		let loadedRepositories = null;
		let activeMode = 'public';
		let activeProvider = null;
		let requestSequence = 0;
		let activeButton = null;
		let activeForm = null;
		let partialResultMessage = '';
		let loadedPublicLookupProfileId = '';
		const modal = createPickerModal();
		const { Input } = ui;
		const { createElement, createRoot, createPortal, flushSync } =
			wp.element;
		const host = document.createElement('div');
		const portalContainer = document.createElement('div');
		portalContainer.className = 'ran-booster-repository-picker-portal';
		document.body.append(host, portalContainer);
		const root = createRoot(host);
		let isOpen = false;
		let finalFocusTarget = null;
		let title = '';
		let searchValue = '';
		let searchDisabled = true;
		const modeButtons = modal.querySelectorAll(
			'.ran-booster-repository-picker__mode'
		);
		const accessibleModeButton = modal.querySelector(
			'.ran-booster-repository-picker__mode[data-mode="accessible"]'
		);
		const accessibleOptions = modal.querySelector(
			'.ran-booster-repository-picker__accessible-options'
		);
		const credentialSelect = modal.querySelector(
			'.ran-booster-repository-picker__credential'
		);
		const publicSearch = modal.querySelector(
			'.ran-booster-repository-picker__public-search'
		);
		const publicProfileSelect = modal.querySelector(
			'.ran-booster-repository-picker__public-profile'
		);
		const publicLimitNotice = modal.querySelector(
			'.ran-booster-repository-picker__public-limit-notice'
		);
		const publicLimitLink = modal.querySelector(
			'.ran-booster-repository-picker__public-limit-link'
		);
		const ownerInput = modal.querySelector(
			'.ran-booster-repository-picker__owner'
		);
		const filterHost = modal.querySelector(
			'.ran-booster-repository-picker__filter'
		);
		const search = {
			get value() {
				return searchValue;
			},
			set value(value) {
				searchValue = value;
				if (isOpen) {
					renderPicker();
				}
			},
			get disabled() {
				return searchDisabled;
			},
			set disabled(value) {
				searchDisabled = value;
				if (isOpen) {
					renderPicker();
				}
			},
		};
		const status = modal.querySelector(
			'.ran-booster-repository-picker__status'
		);
		const list = modal.querySelector(
			'.ran-booster-repository-picker__list'
		);

		function renderPicker() {
			flushSync(function () {
				root.render(
					createElement(
						dialog.Root,
						{
							open: isOpen,
							onOpenChange(open) {
								if (!open) {
									closePicker();
								}
							},
							onOpenChangeComplete(open) {
								if (!open && !isOpen) {
									document.body.classList.remove(
										'ran-booster-repository-picker-open'
									);
								}
							},
						},
						createElement(
							dialog.Popup,
							{
								className:
									'ran-booster-repository-picker-modal',
								size: 'stretch',
								portal: createElement(dialog.Portal, {
									container: portalContainer,
								}),
								initialFocus() {
									return activeMode === 'public'
										? ownerInput
										: credentialSelect;
								},
								finalFocus() {
									const focused =
										portalContainer.ownerDocument
											.activeElement;
									if (
										isOpen ||
										!finalFocusTarget?.isConnected ||
										(focused !== document.body &&
											focused !== finalFocusTarget &&
											!portalContainer.contains(focused))
									) {
										return false;
									}
									return finalFocusTarget;
								},
							},
							createElement(
								dialog.Header,
								null,
								createElement(dialog.Title, null, title),
								createElement(dialog.CloseIconButton, {
									label: __(
										'Close repository picker',
										'ran-booster'
									),
								})
							),
							createElement(
								dialog.Content,
								null,
								// React owns the container; the existing controller owns the native body.
								createElement('div', {
									ref(node) {
										if (node && modal.parentNode !== node) {
											node.appendChild(modal);
										}
									},
								}),
								// Input alone owns the filter host's children.
								createPortal(
									createElement(Input, {
										className:
											'ran-booster-repository-picker__search',
										type: 'search',
										'aria-label': __(
											'Filter repository results',
											'ran-booster'
										),
										placeholder: __(
											'Filter repository results…',
											'ran-booster'
										),
										value: searchValue,
										disabled: searchDisabled,
										onChange(event) {
											const value = event.target.value;
											searchValue = value;
											if (activeProvider) {
												currentProviderState()[
													activeMode
												].filter = value;
												persistPickerState();
											}
											if (loadedRepositories !== null) {
												renderRepositories(
													loadedRepositories,
													value
												);
											}
											renderPicker();
										},
									}),
									filterHost
								)
							)
						)
					)
				);
			});
		}

		cleanupPicker = function () {
			cleanupPicker = function () {};
			listeners.abort();
			requestSequence += 1;
			isOpen = false;
			flushSync(function () {
				root.unmount();
			});
			host.remove();
			portalContainer.remove();
			document.body.classList.remove(
				'ran-booster-repository-picker-open'
			);
		};

		pickerButtons.forEach(function (pickerButton) {
			pickerButton.addEventListener(
				'click',
				function () {
					activeButton = this;
					activeForm = this.form;
					activeProvider = getFormProvider(activeForm);

					if (!activeProvider || !activeProvider.browse) {
						return;
					}

					pickerState.lastProvider = activeProvider.code;
					writeRepositoryPickerState(pickerStorage, pickerState);
					configurePicker(activeProvider);
					title =
						this.getAttribute('data-package-type') === 'theme'
							? sprintf(
									/* translators: %s: repository provider label. */
									__(
										'Pick a theme repository from %s',
										'ran-booster'
									),
									activeProvider.label
								)
							: sprintf(
									/* translators: %s: repository provider label. */
									__(
										'Pick a plugin repository from %s',
										'ran-booster'
									),
									activeProvider.label
								);
					const providerState = currentProviderState();
					activeMode =
						providerState.mode === 'accessible' &&
						!accessibleModeButton.disabled
							? 'accessible'
							: 'public';
					showMode(activeMode, false);
					finalFocusTarget = activeButton;
					isOpen = true;
					document.body.classList.add(
						'ran-booster-repository-picker-open'
					);
					renderPicker();
				},
				{ signal: listeners.signal }
			);
		});

		modeButtons.forEach(function (button) {
			button.addEventListener(
				'click',
				function () {
					showMode(button.getAttribute('data-mode'), true);
				},
				{ signal: listeners.signal }
			);
		});

		credentialSelect.addEventListener(
			'change',
			function () {
				currentProviderState().accessible.credentialId =
					credentialSelect.value;
				persistPickerState();
				showAccessibleRepositories();
			},
			{ signal: listeners.signal }
		);
		publicProfileSelect.addEventListener(
			'change',
			function () {
				persistPublicLookupSelection();
				resetPublicResults();
			},
			{ signal: listeners.signal }
		);
		ownerInput.addEventListener(
			'input',
			function () {
				if (!activeProvider) {
					return;
				}
				currentProviderState().public.owner = ownerInput.value;
				persistPickerState();
				resetPublicResults();
			},
			{ signal: listeners.signal }
		);

		publicSearch.addEventListener(
			'submit',
			function (event) {
				event.preventDefault();
				const owner = ownerInput.value.trim();

				if (!owner) {
					requestSequence += 1;
					setRepositoryPickerLoading(list, false);
					loadedRepositories = null;
					search.disabled = true;
					list.replaceChildren();
					setStatus(
						sprintf(
							/* translators: %s: provider-specific repository owner label. */
							__('Enter the %s to search.', 'ran-booster'),
							activeProvider.owner_label.toLowerCase()
						)
					);
					ownerInput.focus();
					return;
				}

				ownerInput.value = owner;
				currentProviderState().public.owner = owner;
				persistPublicLookupSelection();
				const lookup = publicLookupSelection();
				loadRepositories(
					'public',
					owner,
					'',
					lookup.identity,
					lookup.profileId
				);
			},
			{ signal: listeners.signal }
		);

		document
			.querySelectorAll(
				'form[data-ran-booster-package-create="1"][data-ran-booster-open-picker="1"]'
			)
			.forEach(autoOpenRepositoryPicker);

		function createPickerModal() {
			const overlay = document.createElement('div');

			overlay.className = 'ran-booster-repository-picker';
			overlay.innerHTML =
				'<div class="ran-booster-repository-picker__body">' +
				'<div class="ran-booster-repository-picker__modes" role="group">' +
				'<button type="button" class="ran-booster-source-choice ran-booster-repository-picker__mode" data-mode="public" aria-pressed="false">' +
				'<span class="ran-booster-source-choice__radio" aria-hidden="true"></span>' +
				'<span><strong></strong><small></small><span class="ran-booster-source-choice__meta"></span></span>' +
				'</button>' +
				'<button type="button" class="ran-booster-source-choice ran-booster-repository-picker__mode" data-mode="accessible" aria-pressed="false">' +
				'<span class="ran-booster-source-choice__radio" aria-hidden="true"></span>' +
				'<span><strong></strong><small></small><span class="ran-booster-source-choice__meta"></span></span>' +
				'</button>' +
				'</div>' +
				'<div class="ran-booster-repository-picker__profile-options ran-booster-repository-picker__accessible-options" hidden>' +
				'<label for="ran-booster-repository-picker-credential"></label>' +
				'<select id="ran-booster-repository-picker-credential" class="ran-booster-repository-picker__credential"></select>' +
				'</div>' +
				'<form class="ran-booster-repository-picker__public-search" hidden>' +
				'<div class="ran-booster-repository-picker__profile-options">' +
				'<label for="ran-booster-repository-picker-public-profile"></label>' +
				'<select id="ran-booster-repository-picker-public-profile" class="ran-booster-repository-picker__public-profile"></select>' +
				'</div>' +
				'<div data-ran-booster-picker-limit-slot></div>' +
				'<label for="ran-booster-repository-picker-owner" class="ran-booster-repository-picker__owner-label"></label>' +
				'<div class="ran-booster-repository-picker__public-search-fields">' +
				'<input id="ran-booster-repository-picker-owner" class="regular-text ran-booster-repository-picker__owner" type="text" autocomplete="off" autocapitalize="none" spellcheck="false">' +
				'<button type="submit" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid"></button>' +
				'</div>' +
				'</form>' +
				'<div class="ran-booster-repository-picker__filter">' +
				'</div>' +
				'<p class="ran-booster-repository-picker__status"></p>' +
				'<div class="ran-booster-repository-picker__list"></div>' +
				'</div>';
			// The public-limit notice is the shared static Notice, built by the
			// helper and put where the slot stands.
			const limitNotice = window.ranBoosterNotice.create('info', {
				className: 'ran-booster-repository-picker__public-limit-notice',
				scope: 'global',
			});
			limitNotice.host.hidden = true;
			limitNotice.content.innerHTML =
				'<p><span></span> <a class="ran-booster-repository-picker__public-limit-link" href="#"></a></p>';
			overlay
				.querySelector('[data-ran-booster-picker-limit-slot]')
				.replaceWith(limitNotice.host);
			const modeOptions = overlay.querySelectorAll(
				'.ran-booster-repository-picker__mode'
			);
			const limitCopy = overlay.querySelector(
				'.ran-booster-repository-picker__public-limit-notice p span'
			);
			const credentialsLink = overlay.querySelector(
				'.ran-booster-repository-picker__public-limit-link'
			);

			overlay
				.querySelector('.ran-booster-repository-picker__modes')
				.setAttribute(
					'aria-label',
					__('Repository source', 'ran-booster')
				);
			modeOptions[0].querySelector('strong').textContent = __(
				'Public repositories',
				'ran-booster'
			);
			modeOptions[0].querySelector('small').textContent = __(
				'Find public repositories by owner using anonymous or saved access.',
				'ran-booster'
			);
			modeOptions[0].querySelector(
				'.ran-booster-source-choice__meta'
			).textContent = __('Public only', 'ran-booster');
			modeOptions[1].querySelector('strong').textContent = __(
				'Accessible repositories',
				'ran-booster'
			);
			modeOptions[1].querySelector('small').textContent = __(
				'Browse repositories available to a saved access profile.',
				'ran-booster'
			);
			modeOptions[1].querySelector(
				'.ran-booster-source-choice__meta'
			).textContent = __('Saved access required', 'ran-booster');
			overlay
				.querySelectorAll(
					'.ran-booster-repository-picker__profile-options label'
				)
				.forEach(function (label) {
					label.textContent = __(
						'Repository access profile',
						'ran-booster'
					);
				});
			limitCopy.textContent = __(
				'Anonymous API requests have lower rate limits.',
				'ran-booster'
			);
			const linkPlaceholder = '__ran_booster_credentials_link__';
			const credentialsGuidance = sprintf(
				/* translators: %s: Manage credentials link. */
				__(
					'%s to add a search credential for more reliable repository lookup.',
					'ran-booster'
				),
				linkPlaceholder
			);
			const [beforeLink, afterLink = ''] =
				credentialsGuidance.split(linkPlaceholder);
			credentialsLink.textContent = __(
				'Manage credentials',
				'ran-booster'
			);
			credentialsLink.replaceWith(
				document.createTextNode(beforeLink),
				credentialsLink,
				document.createTextNode(afterLink)
			);
			overlay.querySelector(
				'.ran-booster-repository-picker__owner-label'
			).textContent = __('Repository owner', 'ran-booster');
			overlay.querySelector(
				'.ran-booster-repository-picker__owner'
			).placeholder = __('e.g. organisation-or-user', 'ran-booster');
			overlay.querySelector(
				'.ran-booster-repository-picker__public-search button'
			).textContent = __('Search', 'ran-booster');
			return overlay;
		}

		function currentProviderState() {
			return repositoryPickerProviderState(
				pickerState,
				activeProvider.code
			);
		}

		function persistPickerState() {
			writeRepositoryPickerState(pickerStorage, pickerState);
		}

		function persistPublicLookupSelection() {
			if (!activeProvider) {
				return;
			}

			const selection = publicLookupSelection();
			const publicState = currentProviderState().public;
			publicState.identity = selection.identity;
			publicState.profileId = selection.profileId;
			publicState.owner = ownerInput.value;
			persistPickerState();
		}

		function configurePicker(provider) {
			const profiles = Array.isArray(provider.credential_profiles)
				? provider.credential_profiles
				: [];
			const accessibleProfiles = profiles.filter(function (profile) {
				return profile.configured !== false;
			});
			const providerState = currentProviderState();
			const ownerLabel = modal.querySelector(
				'.ran-booster-repository-picker__owner-label'
			);

			credentialSelect.replaceChildren();
			accessibleProfiles.forEach(function (profile) {
				const details = [
					profile.label,
					profile.kind_label,
					profile.detail,
				]
					.filter(Boolean)
					.join(' — ');
				credentialSelect.appendChild(
					new window.Option(
						details || __('Repository credential', 'ran-booster'),
						profile.id || ''
					)
				);
			});
			const formCredential = activeForm
				? findFormControl(activeForm, '.ran-booster-credential-input')
				: null;
			if (
				formCredential &&
				formCredential.value &&
				Array.from(credentialSelect.options).some(function (option) {
					return option.value === formCredential.value;
				})
			) {
				credentialSelect.value = formCredential.value;
			} else if (
				Array.from(credentialSelect.options).some(function (option) {
					return (
						option.value === providerState.accessible.credentialId
					);
				})
			) {
				credentialSelect.value = providerState.accessible.credentialId;
			}
			providerState.accessible.credentialId = credentialSelect.value;
			accessibleModeButton.disabled = accessibleProfiles.length === 0;
			accessibleModeButton.classList.toggle(
				'is-disabled',
				accessibleProfiles.length === 0
			);
			ownerLabel.textContent = sprintf(
				/* translators: 1: repository provider label, 2: provider-specific repository owner label. */
				__('%1$s %2$s', 'ran-booster'),
				provider.label,
				provider.owner_label
			);
			ownerInput.value = providerState.public.owner;
			configurePublicLookup(provider, profiles);
			persistPickerState();
		}

		function configurePublicLookup(provider, profiles) {
			const savedLookup = currentProviderState().public;
			const lookup =
				provider.public_lookup &&
				typeof provider.public_lookup === 'object'
					? provider.public_lookup
					: null;
			publicProfileSelect.replaceChildren(
				new window.Option(__('Anonymous', 'ran-booster'), '')
			);

			const configuredProfiles = repositoryPickerPublicProfiles(
				lookup,
				profiles
			);
			configuredProfiles.forEach(function (profile) {
				const details = [
					profile.label,
					profile.kind_label,
					profile.detail,
				]
					.filter(Boolean)
					.join(' — ');
				publicProfileSelect.appendChild(
					new window.Option(
						details || __('Repository credential', 'ran-booster'),
						profile.id || ''
					)
				);
			});
			const credentialsUrl =
				typeof provider.credentials_url === 'string'
					? provider.credentials_url
					: '';
			const showCredentialsNotice =
				repositoryPickerShowsCredentialsNotice(
					lookup,
					configuredProfiles,
					credentialsUrl
				);
			publicLimitNotice.toggleAttribute('hidden', !showCredentialsNotice);
			if (showCredentialsNotice) {
				publicLimitLink.href = credentialsUrl || '#';
			}
			publicProfileSelect.value = repositoryPickerPublicProfileValue(
				lookup,
				savedLookup,
				configuredProfiles.map(function (profile) {
					return profile.id;
				})
			);
			persistPublicLookupSelection();
		}

		function publicLookupSelection() {
			return publicProfileSelect.value
				? {
						identity: 'profile',
						profileId: publicProfileSelect.value,
					}
				: { identity: 'anonymous', profileId: '' };
		}

		function showMode(mode, moveFocus) {
			requestSequence += 1;
			setRepositoryPickerLoading(list, false);
			activeMode =
				mode === 'accessible' && !accessibleModeButton.disabled
					? 'accessible'
					: 'public';
			const providerState = currentProviderState();
			providerState.mode = activeMode;
			loadedRepositories = null;
			partialResultMessage = '';
			loadedPublicLookupProfileId = '';
			search.value = providerState[activeMode].filter;
			list.replaceChildren();
			persistPickerState();

			modeButtons.forEach(function (button) {
				const isActive =
					button.getAttribute('data-mode') === activeMode;
				button.setAttribute(
					'aria-pressed',
					isActive ? 'true' : 'false'
				);
				button.classList.toggle('is-selected', isActive);
			});

			if (activeMode === 'public') {
				accessibleOptions.setAttribute('hidden', 'hidden');
				publicSearch.removeAttribute('hidden');

				search.disabled = true;
				const owner = ownerInput.value.trim();
				if (owner) {
					const lookup = publicLookupSelection();
					loadRepositories(
						'public',
						owner,
						'',
						lookup.identity,
						lookup.profileId
					);
				} else {
					setStatus(
						sprintf(
							/* translators: 1: provider-specific repository owner label, 2: repository provider label. */
							__(
								'Enter the %1$s to find public repositories on %2$s.',
								'ran-booster'
							),
							activeProvider.owner_label.toLowerCase(),
							activeProvider.label
						)
					);
				}

				if (moveFocus) {
					ownerInput.focus();
				}
				return;
			}

			publicSearch.setAttribute('hidden', 'hidden');
			accessibleOptions.removeAttribute('hidden');

			if (!activeProvider.credential_profiles.length) {
				search.disabled = true;
				setStatus(
					sprintf(
						/* translators: %s: repository provider label. */
						__(
							'Add a repository access credential for %s to browse accessible repositories.',
							'ran-booster'
						),
						activeProvider.label
					)
				);
				if (moveFocus) {
					modeButtons[0].focus();
				}
				return;
			}

			showAccessibleRepositories();
			if (moveFocus) {
				credentialSelect.focus();
			}
		}

		function showAccessibleRepositories() {
			const credentialId = credentialSelect.value;
			loadRepositories('accessible', '', credentialId);
		}

		function loadRepositories(
			mode,
			owner,
			credentialId,
			publicLookupIdentity = 'anonymous',
			publicLookupProfileId = ''
		) {
			if (!activeProvider || !activeProvider.browse) {
				showError(
					__(
						'This Git provider does not support browsing.',
						'ran-booster'
					)
				);
				return;
			}

			const sequence = ++requestSequence;
			const providerCode = activeProvider.code;
			partialResultMessage = '';
			setRepositoryPickerLoading(list, true);
			setStatus(__('Loading repositories…', 'ran-booster'));
			list.replaceChildren();
			search.disabled = true;

			requestRepositoryList(
				{
					action: settings.action || 'ran_booster_list_repositories',
					nonce: settings.nonce || '',
					mode,
					owner: owner || '',
					credential_id: credentialId || '',
					public_lookup_identity: publicLookupIdentity,
					public_lookup_profile_id: publicLookupProfileId,
					provider: providerCode,
				},
				function (response) {
					if (
						sequence !== requestSequence ||
						mode !== activeMode ||
						!activeProvider ||
						providerCode !== activeProvider.code
					) {
						return;
					}

					setRepositoryPickerLoading(list, false);

					if (!response || response.success !== true) {
						showError(getErrorMessage(response));
						return;
					}

					const data = response.data || {};
					let result = Array.isArray(data) ? data : data.repositories;
					result = Array.isArray(result) ? result : [];

					if (
						result.some(function (repository) {
							return (
								!repository ||
								repository.provider !== providerCode
							);
						})
					) {
						showError(
							__(
								'The Git provider returned invalid results.',
								'ran-booster'
							)
						);
						return;
					}

					loadedRepositories = result;
					loadedPublicLookupProfileId =
						mode === 'public' &&
						typeof data.public_lookup_profile_id === 'string'
							? data.public_lookup_profile_id
							: '';
					partialResultMessage =
						data.partial === true &&
						typeof data.message === 'string'
							? data.message
							: '';
					search.disabled = false;
					renderRepositories(loadedRepositories, search.value);
				},
				function (response) {
					if (
						sequence !== requestSequence ||
						mode !== activeMode ||
						!activeProvider ||
						providerCode !== activeProvider.code
					) {
						return;
					}
					setRepositoryPickerLoading(list, false);
					showError(getErrorMessage(response));
				}
			);
		}

		function requestRepositoryList(data, onSuccess, onFailure) {
			const payload = new URLSearchParams(data);

			window
				.fetch(settings.ajaxUrl || window.ajaxurl, {
					body: payload,
					credentials: 'same-origin',
					headers: { Accept: 'application/json' },
					method: 'POST',
				})
				.then(function (response) {
					return response
						.json()
						.catch(function () {
							return null;
						})
						.then(function (responseData) {
							return { data: responseData, ok: response.ok };
						});
				})
				.then(function (result) {
					if (result.ok) {
						onSuccess(result.data);
						return;
					}

					onFailure(result.data);
				})
				.catch(function () {
					onFailure(null);
				});
		}

		function renderRepositories(items, query) {
			const needle = query.trim().toLowerCase();
			const filtered = items.filter(function (repository) {
				return (
					repository &&
					typeof repository.locator === 'string' &&
					repository.locator.toLowerCase().indexOf(needle) !== -1
				);
			});

			list.replaceChildren();

			if (!filtered.length) {
				let emptyMessage = __(
					'No repositories are available to the selected access profile.',
					'ran-booster'
				);

				if (needle) {
					emptyMessage = __(
						'No repositories match your filter.',
						'ran-booster'
					);
				} else if (activeMode === 'public') {
					emptyMessage = sprintf(
						/* translators: %s: provider-specific repository owner label. */
						__(
							'No public repositories were found for this %s.',
							'ran-booster'
						),
						activeProvider.owner_label.toLowerCase()
					);
				}

				setStatus(
					partialResultMessage
						? emptyMessage + ' ' + partialResultMessage
						: emptyMessage
				);
				return;
			}

			setStatus(
				repositoryResultStatus(filtered.length, partialResultMessage)
			);
			filtered.forEach(function (repository) {
				const button = document.createElement('button');
				const name = document.createElement('span');
				const details = document.createElement('span');

				button.type = 'button';
				button.className = 'ran-booster-repository-picker__repository';
				name.className =
					'ran-booster-repository-picker__repository-name';
				details.className =
					'ran-booster-repository-picker__repository-details';
				name.textContent = repository.locator;
				details.textContent =
					(repository.private
						? __('Private', 'ran-booster')
						: __('Public', 'ran-booster')) +
					(repository.default_branch
						? ' · ' + repository.default_branch
						: '') +
					(repository.credential_label
						? ' · ' + repository.credential_label
						: '');
				button.appendChild(name);
				button.appendChild(details);
				button.addEventListener('click', function () {
					selectRepository(repository);
				});
				list.appendChild(button);
			});
		}

		function selectRepository(repository) {
			if (!activeForm || !activeForm.isConnected) {
				return;
			}

			const repositoryInput = applyRepositorySelection(
				activeForm,
				repository,
				{
					publicLookupProfileId:
						activeMode === 'public'
							? loadedPublicLookupProfileId
							: '',
					credentialId:
						activeMode === 'accessible'
							? repository.credential_id ||
								credentialSelect.value ||
								''
							: '',
					updateProviderForm(form) {
						updateProviderForm(form, false);
					},
					selectCredential,
				}
			);

			if (repositoryInput) {
				dispatchRepositoryContextChanged(activeForm, 'picker');
			}
			closePicker(repositoryInput);
		}

		function closePicker(selectionTarget) {
			if (!isOpen) {
				return;
			}
			requestSequence += 1;
			isOpen = false;
			setRepositoryPickerLoading(list, false);
			finalFocusTarget =
				selectionTarget ||
				(activeButton?.isConnected ? activeButton : null);
			if (!finalFocusTarget && activeForm?.isConnected) {
				finalFocusTarget =
					activeForm.querySelector(
						'.ran-booster-open-repository-picker:not([disabled]):not([hidden])'
					) ||
					activeForm.querySelector('.ran-booster-repository-input');
			}
			renderPicker();
		}

		// The status line is announced only while the dialog is open and only
		// when its text changes. Load errors are assertive.
		function writeStatus(message, politeness = 'polite') {
			const changed = status.textContent !== message;
			status.textContent = message;
			if (changed && isOpen) {
				window.ranBoosterAnnounce(message, politeness);
			}
		}

		function setStatus(message) {
			writeStatus(message);
			status.classList.remove(
				'ran-booster-repository-picker__status--error'
			);
		}

		function showError(message) {
			setRepositoryPickerLoading(list, false);
			loadedRepositories = null;
			loadedPublicLookupProfileId = '';
			partialResultMessage = '';
			search.disabled = true;
			list.replaceChildren();
			writeStatus(
				message ||
					__('Repositories could not be loaded.', 'ran-booster'),
				'assertive'
			);
			status.classList.add(
				'ran-booster-repository-picker__status--error'
			);
		}

		function resetPublicResults() {
			requestSequence += 1;
			setRepositoryPickerLoading(list, false);
			loadedRepositories = null;
			loadedPublicLookupProfileId = '';
			partialResultMessage = '';
			search.disabled = true;
			list.replaceChildren();
			setStatus(
				sprintf(
					/* translators: 1: provider-specific repository owner label, 2: repository provider label. */
					__(
						'Enter the %1$s to find public repositories on %2$s.',
						'ran-booster'
					),
					activeProvider.owner_label.toLowerCase(),
					activeProvider.label
				)
			);
		}

		function getErrorMessage(response) {
			const fallback =
				activeMode === 'public'
					? __(
							'Public repositories could not be loaded. Check the owner name and try again.',
							'ran-booster'
						)
					: __(
							'Repositories could not be loaded. Check the selected access profile and try again.',
							'ran-booster'
						);

			if (!response || !response.data) {
				return fallback;
			}

			if (typeof response.data === 'string') {
				return response.data;
			}

			if (
				response.data.rate_limit &&
				typeof response.data.rate_limit === 'object' &&
				window.ranBoosterRateLimit
			) {
				return window.ranBoosterRateLimit.message(
					response.data.rate_limit
				);
			}

			return response.data.message || fallback;
		}

		function getFormProvider(form) {
			if (!form) {
				return null;
			}

			const input = findFormControl(form, '.ran-booster-provider-input');
			const code = input
				? input.value
				: settings.defaultProvider ||
					(providerList.length ? providerList[0].code : '');
			return providers[code] || null;
		}

		function updateProviderForm(form, clearSelection) {
			const provider = getFormProvider(form);
			const credentialInput = findFormControl(
				form,
				'.ran-booster-credential-input'
			);
			const publicLookupProfileInput = findFormControl(
				form,
				'.ran-booster-public-lookup-profile-input'
			);
			const repositoryLink = form.parentElement
				? form.parentElement.querySelector(
						'.ran-booster-repository-link'
					)
				: null;

			if (credentialInput) {
				if (credentialInput.options) {
					credentialInput
						.querySelectorAll('option')
						.forEach(function (option) {
							const optionProvider =
								option.getAttribute('data-provider');
							const available =
								!optionProvider ||
								(provider && optionProvider === provider.code);
							option.disabled = !available;
							option.hidden = !available;
						});

					const selectedOption =
						credentialInput.options[credentialInput.selectedIndex];
					if (
						clearSelection ||
						(selectedOption && selectedOption.disabled)
					) {
						credentialInput.value = '';
					}
				} else if (clearSelection) {
					credentialInput.value = '';
				}
			}

			updateRepositoryPickerAvailability(form, provider);

			updateDeploymentPolicyAvailability(form, provider);

			updateProviderTrustNotice(form, provider);

			if (repositoryLink && provider) {
				const repositoryInput = findFormControl(
					form,
					'.ran-booster-repository-input'
				);
				const repository = repositoryInput ? repositoryInput.value : '';
				repositoryLink.setAttribute(
					'data-repository-base',
					provider.repository_url_base || ''
				);
				repositoryLink.href =
					(provider.repository_url_base || '') +
					repository.replace(/^\/+/, '');
			}

			if (clearSelection) {
				const providerRepositoryIdInput = findFormControl(
					form,
					'.ran-booster-provider-repository-id-input'
				);
				const identitySourceInput = findFormControl(
					form,
					'.ran-booster-provider-repository-identity-source-input'
				);

				if (providerRepositoryIdInput) {
					providerRepositoryIdInput.value = '';
				}
				if (identitySourceInput) {
					identitySourceInput.value = 'manual';
				}
				if (publicLookupProfileInput) {
					publicLookupProfileInput.value = '';
				}
			}
		}

		function selectCredential(select, providerCode, credentialId) {
			if (!select) {
				return;
			}
			if (!select.options) {
				select.value = credentialId || '';
				return;
			}
			const match = Array.from(select.options).find(function (option) {
				return (
					option.value === credentialId &&
					(!credentialId ||
						option.getAttribute('data-provider') === providerCode)
				);
			});

			select.selectedIndex = match ? match.index : 0;
		}
	}
})();
