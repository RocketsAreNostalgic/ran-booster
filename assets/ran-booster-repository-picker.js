/**
 * Declarative HTMX repository lookup, browse, provider switching, branch tools,
 * Connect pivot/consent wiring, and package validation (#2890).
 * Owns `[data-ran-booster-repository-lookup]`, `.ran-booster-provider-input`,
 * `[data-ran-booster-branch-field]`, and `[data-ran-booster-connect]` forms;
 * emits `ran-booster:repository-context-changed` and preserves 0ms local filtering.
 */
(function () {
	'use strict';
	const { __, _n, _x, sprintf } = wp.i18n;
	const INSTALL_RETURN_STORAGE_KEY = 'ran-booster-install-return';
	const CREATE_REGION_ID = 'ran-booster-package-create-region';
	const SUBDIR_SEL =
		'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]';
	const POLICY_SEL =
		'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]';
	const CREATE_PAGES = [
		'ran-booster-plugins-create',
		'ran-booster-themes-create',
	];

	let cleanupPicker = function () {};
	const connectPivot = { active: null, pendingMeta: null };
	let latestPickerCtx = null;
	const branchSaveButtonDefaults = new WeakMap();
	const pickerStates = new WeakMap();
	const $ = (root, sel) => root?.querySelector?.(sel) || null;
	const attr = (el, name) => el?.getAttribute?.(name) || '';

	function setParagraph(target, text, className = '') {
		if (!target) {
			return;
		}
		const owner = target.ownerDocument || document;
		const p = owner.createElement('p');
		if (className) {
			p.className = className;
		}
		p.textContent = text || '';
		target.replaceChildren(p);
	}

	function updateDeploymentPolicyAvailability(form, provider) {
		const select = $(form, POLICY_SEL);
		const auto =
			select &&
			Array.from(select.options).find((o) => o.value === 'automatic');
		if (!auto) {
			return;
		}
		auto.disabled = !provider?.webhooks;
		if (auto.disabled && select.value === 'automatic') {
			select.value = 'manual';
		}
	}

	function updateRepositoryPickerAvailability(form, provider) {
		const btn = $(form, '.ran-booster-open-repository-picker');
		if (!btn) {
			return;
		}
		const available = Boolean(provider && provider.available !== false);
		btn.disabled = !available;
		btn.hidden = !available;
		btn.setAttribute?.(
			'data-ran-booster-browse-available',
			provider?.browse ? '1' : '0'
		);
		btn.title = available
			? ''
			: __(
					'Repository lookup is not available for this Git provider.',
					'ran-booster'
				);
	}

	function repositoryResultStatus(count, partialMessage) {
		const countMsg = sprintf(
			/* translators: %d is the number of repositories. */
			_n('%d repository', '%d repositories', count, 'ran-booster'),
			count
		);
		return partialMessage ? countMsg + '. ' + partialMessage : countMsg;
	}

	function readStorageJson(storage, key) {
		try {
			const raw = storage?.getItem(key);
			return raw ? JSON.parse(raw) : null;
		} catch {
			return null;
		}
	}

	function writeStorageJson(storage, key, value) {
		try {
			storage?.setItem(key, JSON.stringify(value));
		} catch {
			// Storage can be disabled by browser privacy policy.
		}
	}

	function dispatchRepositoryContextChanged(form, reason, extra) {
		if (!form || typeof window.CustomEvent !== 'function') {
			return;
		}
		form.dispatchEvent(
			new window.CustomEvent('ran-booster:repository-context-changed', {
				bubbles: true,
				detail: Object.assign(
					{
						reason,
						found:
							attr(form, 'data-ran-booster-repository-found') ===
							'1',
						repository: null,
					},
					extra && typeof extra === 'object' ? extra : null
				),
			})
		);
	}

	// Controls can associate via HTML `form` attribute outside the form subtree.
	function findFormControl(form, selector) {
		return (
			form?.querySelector(selector) ||
			Array.from(form?.elements || []).find((el) =>
				el.matches?.(selector)
			) ||
			null
		);
	}

	function selectCredential(select, providerCode, credentialId) {
		if (!select) {
			return;
		}
		if (!select.options) {
			select.value = credentialId || '';
			return;
		}
		const match = Array.from(select.options).find(
			(o) =>
				o.value === credentialId &&
				(!credentialId || attr(o, 'data-provider') === providerCode)
		);
		select.selectedIndex = match ? match.index : 0;
	}

	function normalizeInstallReturnState(v) {
		if (
			!v ||
			typeof v !== 'object' ||
			v.version !== 1 ||
			!CREATE_PAGES.includes(v.page)
		) {
			return null;
		}
		const s = (x, n) => (typeof x === 'string' ? x.slice(0, n) : '');
		return {
			version: 1,
			page: v.page,
			provider: /^[a-z0-9][a-z0-9_-]{0,31}$/i.test(s(v.provider, 32))
				? v.provider
				: '',
			repository: s(v.repository, 512),
			credentialId: /^[A-Za-z0-9_-]{0,64}$/.test(s(v.credentialId, 64))
				? v.credentialId
				: '',
			branch: s(v.branch, 191),
			subdirectory: s(v.subdirectory, 255),
			deploymentPolicy: ['manual', 'automatic', 'disabled'].includes(
				v.deploymentPolicy
			)
				? v.deploymentPolicy
				: '',
			focusField:
				v.focusField === 'credential' ? 'credential' : 'repository',
			retryLookup: v.retryLookup === true,
		};
	}

	function hasUnsafeControlChar(value) {
		for (let i = 0; i < value.length; i += 1) {
			const code = value.charCodeAt(i);
			if (code < 32 || code === 127) {
				return true;
			}
		}
		return false;
	}

	function isValidRepositorySubmitFormat(value) {
		const raw = typeof value === 'string' ? value : '';
		return Boolean(
			raw.trim() && raw.length <= 512 && !hasUnsafeControlChar(raw)
		);
	}

	function isValidBranchName(value) {
		const raw = typeof value === 'string' ? value.trim() : '';
		if (!raw) {
			return true;
		}
		if (
			raw.length > 255 ||
			raw === '@' ||
			raw.startsWith('-') ||
			raw.startsWith('/') ||
			raw.endsWith('/') ||
			raw.endsWith('.') ||
			raw.includes('..') ||
			raw.includes('@{') ||
			raw.includes('//') ||
			hasUnsafeControlChar(raw) ||
			/[ ~^:?*[\\\%]/.test(raw)
		) {
			return false;
		}
		return raw
			.split('/')
			.every(
				(s) =>
					s !== '' &&
					!s.startsWith('.') &&
					!s.toLowerCase().endsWith('.lock')
			);
	}

	function isValidSubdirectory(value) {
		const raw = typeof value === 'string' ? value : '';
		if (raw.length > 4096 || hasUnsafeControlChar(raw)) {
			return false;
		}
		let trimmed = raw.trim();
		if (!trimmed) {
			return true;
		}
		if (
			trimmed.startsWith('/') ||
			trimmed.includes('\\') ||
			/^[A-Za-z]:/.test(trimmed)
		) {
			return false;
		}
		if (trimmed.endsWith('/')) {
			trimmed = trimmed.slice(0, -1);
		}
		return trimmed.split('/').every((segment, index) => {
			if (
				!segment ||
				segment === '.' ||
				segment === '..' ||
				segment.length > 255
			) {
				return false;
			}
			let decoded = segment;
			for (let pass = 0; pass < 8; pass += 1) {
				let next = decoded;
				try {
					next = decodeURIComponent(decoded);
				} catch {
					break;
				}
				if (next === decoded) {
					return true;
				}
				decoded = next;
				if (
					decoded === '.' ||
					decoded === '..' ||
					decoded.includes('/') ||
					decoded.includes('\\') ||
					hasUnsafeControlChar(decoded) ||
					(index === 0 && /^[A-Za-z]:/.test(decoded))
				) {
					return false;
				}
			}
			try {
				return decodeURIComponent(decoded) === decoded;
			} catch {
				return true;
			}
		});
	}

	function normalizeTrailingSlashOwner(value) {
		const trimmed = typeof value === 'string' ? value.trim() : '';
		if (!trimmed.endsWith('/') || trimmed.length > 512) {
			return '';
		}
		const owner = trimmed.slice(0, -1);
		return owner &&
			owner !== '.' &&
			owner !== '..' &&
			/^[A-Za-z0-9._-]+$/.test(owner)
			? owner
			: '';
	}

	function isBranchAutoFilled(branchInput, autoFilledInput) {
		if (!branchInput) {
			return false;
		}
		if (branchInput.dataset?.ranBoosterAutoBranch === '1') {
			return true;
		}
		const recorded =
			typeof autoFilledInput?.value === 'string'
				? autoFilledInput.value.trim()
				: '';
		return recorded !== '' && branchInput.value.trim() === recorded;
	}

	function markBranchManuallyEdited(branchInput, autoFilledInput) {
		if (branchInput?.dataset) {
			branchInput.dataset.ranBoosterAutoBranch = '';
		}
		if (autoFilledInput) {
			autoFilledInput.value = '';
		}
	}

	function applyAutoFilledBranch(
		branchInput,
		defaultBranch,
		autoFilledInput
	) {
		if (!branchInput) {
			return false;
		}
		if (
			branchInput.value.trim() !== '' &&
			!isBranchAutoFilled(branchInput, autoFilledInput)
		) {
			markBranchManuallyEdited(branchInput, autoFilledInput);
			return false;
		}
		const next =
			typeof defaultBranch === 'string' ? defaultBranch.trim() : '';
		const changed = branchInput.value !== next;
		branchInput.value = next;
		if (branchInput.dataset) {
			branchInput.dataset.ranBoosterAutoBranch = next ? '1' : '';
		}
		if (autoFilledInput) {
			autoFilledInput.value = next;
		}
		return changed;
	}

	function clearAutoFilledBranch(branchInput, autoFilledInput) {
		if (!branchInput || !isBranchAutoFilled(branchInput, autoFilledInput)) {
			return false;
		}
		const changed = branchInput.value !== '';
		branchInput.value = '';
		markBranchManuallyEdited(branchInput, autoFilledInput);
		return changed;
	}

	function updateDescribedBy(control, id, present, prepend = false) {
		if (!control || !id) {
			return;
		}
		if (typeof window.ranBoosterNotice?.updateDescribedBy === 'function') {
			window.ranBoosterNotice.updateDescribedBy(
				control,
				id,
				present,
				prepend
			);
			return;
		}
		const ids = attr(control, 'aria-describedby')
			.split(/\s+/)
			.filter((t) => t && t !== id);
		if (present) {
			ids[prepend ? 'unshift' : 'push'](id);
		}
		if (ids.length) {
			control.setAttribute?.('aria-describedby', ids.join(' '));
		} else {
			control.removeAttribute?.('aria-describedby');
		}
	}

	function clearFieldValidityError(control, errorEl) {
		if (typeof window.ranBoosterNotice?.clearFieldError === 'function') {
			window.ranBoosterNotice.clearFieldError(control, {
				indicator: errorEl || undefined,
			});
		} else {
			if (errorEl) {
				errorEl.querySelector?.('span')?.replaceChildren();
				errorEl.hidden = true;
			}
			control?.removeAttribute?.('aria-invalid');
			updateDescribedBy(control, errorEl?.id, false);
		}
		control?.setCustomValidity?.('');
	}

	function ensureFieldErrorElement(control, errorId, fieldKey) {
		const doc = control?.ownerDocument || document;
		const existing =
			doc.getElementById?.(errorId) ||
			$(
				control?.closest?.('.ran-booster-settings-field, td'),
				`[data-ran-booster-field-error="${fieldKey}"]`
			);
		if (existing || typeof doc.createElement !== 'function') {
			return existing || null;
		}
		const p = doc.createElement('p');
		p.id = errorId;
		p.className =
			'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid';
		p.setAttribute('data-ran-booster-field-error', fieldKey);
		p.hidden = true;
		const icon = doc
			.getElementById?.('ran-booster-notice-icons')
			?.content?.querySelector?.('[data-ran-booster-notice-icon="error"]')
			?.cloneNode?.(true);
		if (icon) {
			icon.removeAttribute?.('data-ran-booster-notice-icon');
			icon.setAttribute?.('class', 'ran-wp-ui-validity-indicator__icon');
			icon.setAttribute?.('width', '16');
			icon.setAttribute?.('height', '16');
			p.appendChild(icon);
		}
		p.appendChild(doc.createElement('span'));
		const box =
			control?.closest?.('.ran-booster-settings-field, td') ||
			control?.parentElement;
		const helpEl =
			(control?.id && doc.getElementById?.(control.id + '-help')) ||
			$(box, 'p.description');
		if (helpEl?.parentElement) {
			helpEl.parentElement.insertBefore(p, helpEl);
		} else {
			box?.appendChild(p);
		}
		return p;
	}

	function openDisclosureHost(host) {
		if (!host || window.ranBoosterDisclosure?.setOpen?.(host, true)) {
			return;
		}
		const trigger = $(host, '[role="button"], [aria-expanded]');
		if (attr(trigger, 'aria-expanded') === 'false') {
			trigger.click?.();
			return;
		}
		const details = $(host, 'details');
		if (!trigger && details && !details.open) {
			details.open = true;
		}
	}

	const revealPackageFieldDisclosure = (control) =>
		openDisclosureHost(
			control?.closest?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"], [data-ran-booster-ui-disclosure="package-branch-advanced"]'
			)
		);

	function syncPackageErrorSummary(form, errors) {
		if (!form) {
			return;
		}
		const summaryId = 'ran-booster-package-error-summary';
		const doc = form.ownerDocument || document;
		let summary =
			$(form, '[data-ran-booster-package-error-summary]') ||
			doc.getElementById?.(summaryId) ||
			null;
		if (!errors || errors.length <= 1) {
			if (summary) {
				summary.hidden = true;
				window.ranBoosterNotice?.clearFieldErrorSummary?.(summary);
			}
			if (attr(form, 'aria-describedby') === summaryId) {
				form.removeAttribute?.('aria-describedby');
			}
			return;
		}
		if (!summary && typeof window.ranBoosterNotice?.create === 'function') {
			summary = window.ranBoosterNotice.create('error').host;
			summary.id = summaryId;
			summary.setAttribute('tabindex', '-1');
			summary.setAttribute('data-ran-booster-package-error-summary', '');
			form.insertBefore?.(summary, form.firstChild);
		}
		if (!summary) {
			return;
		}
		const content =
			$(summary, '[data-ran-booster-ui-notice-content]') || summary;
		content.replaceChildren?.();
		if (typeof doc.createElement === 'function') {
			const lead = doc.createElement('p');
			lead.setAttribute('data-ran-booster-ui-notice-primary', '');
			lead.textContent = __(
				'Review the highlighted fields before saving.',
				'ran-booster'
			);
			content.appendChild(lead);
			window.ranBoosterNotice?.renderFieldErrorSummary?.(
				summary,
				errors,
				{
					onSelect(entry, event) {
						event.preventDefault();
						revealPackageFieldDisclosure(entry.control);
						entry.control?.focus?.();
					},
				}
			);
		}
		summary.hidden = false;
		form.setAttribute?.('aria-describedby', summaryId);
	}

	function isCreateReleaseSourceSelected(form) {
		const choice = $(
			form,
			'[data-ran-booster-source-choice="release_asset"]'
		);
		return Boolean(
			choice?.checked === true ||
			attr(choice, 'aria-pressed') === 'true' ||
			$(form, '[data-ran-booster-source-pane="branch"]')?.hidden
		);
	}

	function clearFieldErrorAndSummary(
		control,
		errorId,
		fieldKey,
		knownErrorEl
	) {
		const doc = control?.ownerDocument || document;
		const form =
			control?.form ||
			(attr(control, 'form')
				? doc.getElementById?.(attr(control, 'form'))
				: null);
		const errorEl =
			knownErrorEl ||
			doc.getElementById?.(errorId) ||
			$(
				control?.closest?.('.ran-booster-settings-field, td'),
				`[data-ran-booster-field-error="${fieldKey}"]`
			) ||
			$(form, `[data-ran-booster-field-error="${fieldKey}"]`);
		clearFieldValidityError(control, errorEl);
		if (!form) {
			return;
		}
		const summary =
			$(form, '[data-ran-booster-package-error-summary]') ||
			doc.getElementById?.('ran-booster-package-error-summary');
		const remSummary =
			summary && control?.id
				? (window.ranBoosterNotice?.pruneFieldErrorSummary?.(
						summary,
						control.id
					) ?? 0)
				: 0;
		const remVisible = Array.from(
			doc.querySelectorAll?.('[data-ran-booster-field-error]') || []
		).filter((node) => !node.hidden).length;
		if (remVisible <= 1 || remSummary <= 1) {
			syncPackageErrorSummary(form, []);
		}
	}

	function validatePackageForm(form) {
		if (!form) {
			return true;
		}
		const doc = form.ownerDocument || document;
		const isCreate =
			form.id === 'ran-booster-package-create-form' ||
			attr(form, 'data-ran-booster-package-create') === '1';
		const checkBranchFields =
			!isCreate || !isCreateReleaseSourceSelected(form);
		const repoEl = isCreate
			? findFormControl(form, '.ran-booster-repository-input')
			: null;
		const brEl =
			findFormControl(form, '.ran-booster-branch-input') ||
			doc.getElementById?.('ran-booster-repository-branch');
		const subEl =
			findFormControl(form, SUBDIR_SEL) ||
			doc.getElementById?.('ran-booster-repository-subdirectory');
		const errors = [];

		if (repoEl && !repoEl.readOnly && !repoEl.disabled) {
			clearFieldValidityError(
				repoEl,
				doc.getElementById?.('ran-booster-repository-name-error')
			);
			if (!isValidRepositorySubmitFormat(repoEl.value)) {
				errors.push({
					control: repoEl,
					errorId: 'ran-booster-repository-name-error',
					fieldKey: 'repository',
					message: __(
						'Enter a repository in owner/repo format.',
						'ran-booster'
					),
				});
			}
		}
		if (brEl && !brEl.disabled) {
			clearFieldValidityError(
				brEl,
				doc.getElementById?.('ran-booster-repository-branch-error')
			);
			const paneHidden = Boolean(
				brEl.closest?.('[data-ran-booster-source-pane="branch"]')
					?.hidden
			);
			const trimmed = (brEl.value || '').trim();
			const saved = attr(
				$(doc, '[data-ran-booster-branch-change-preview]'),
				'data-ran-booster-saved-branch'
			).trim();
			if (
				checkBranchFields &&
				!paneHidden &&
				trimmed !== '' &&
				(isCreate || trimmed !== saved) &&
				!isValidBranchName(trimmed)
			) {
				errors.push({
					control: brEl,
					errorId: 'ran-booster-repository-branch-error',
					fieldKey: 'branch',
					message: __('Enter a valid branch name.', 'ran-booster'),
				});
			}
		}
		if (subEl && !subEl.disabled) {
			clearFieldValidityError(
				subEl,
				doc.getElementById?.(
					'ran-booster-repository-subdirectory-error'
				)
			);
			const paneHidden = Boolean(
				subEl.closest?.('[data-ran-booster-source-pane="branch"]')
					?.hidden
			);
			if (
				checkBranchFields &&
				!paneHidden &&
				!isValidSubdirectory(subEl.value)
			) {
				errors.push({
					control: subEl,
					errorId: 'ran-booster-repository-subdirectory-error',
					fieldKey: 'subdirectory',
					message: __(
						'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.',
						'ran-booster'
					),
				});
			}
		}
		if (!errors.length) {
			syncPackageErrorSummary(form, []);
			return true;
		}
		errors.forEach((entry, index) => {
			if (
				entry.fieldKey === 'branch' ||
				entry.fieldKey === 'subdirectory'
			) {
				revealPackageFieldDisclosure(entry.control);
			}
			const errEl = ensureFieldErrorElement(
				entry.control,
				entry.errorId,
				entry.fieldKey
			);
			if (errEl) {
				if (
					typeof window.ranBoosterNotice?.setFieldError === 'function'
				) {
					window.ranBoosterNotice.setFieldError(
						entry.control,
						entry.message,
						{ indicator: errEl }
					);
				} else {
					const span = $(errEl, 'span') || errEl;
					span.textContent = entry.message;
					errEl.hidden = false;
					entry.control.setAttribute?.('aria-invalid', 'true');
					updateDescribedBy(entry.control, errEl.id, true, true);
				}
				entry.control.setCustomValidity?.(entry.message);
				if (index === 0) {
					entry.control.focus?.();
				}
			}
		});
		syncPackageErrorSummary(form, errors);
		window.ranBoosterAnnounce?.(
			errors.length > 1
				? __(
						'Review the highlighted fields before saving.',
						'ran-booster'
					)
				: errors[0].message,
			'assertive'
		);
		return false;
	}

	function branchChangeBlockedReason(preview, form, doc) {
		const policyEl =
			findFormControl(form, POLICY_SEL) || $(doc, POLICY_SEL);
		const disabled = policyEl
			? policyEl.value === 'disabled'
			: attr(preview, 'data-ran-booster-branch-policy-disabled') === '1';
		if (disabled) {
			return 'disabled';
		}
		if (attr(preview, 'data-ran-booster-branch-paused') === '1') {
			return 'paused';
		}
		if (attr(preview, 'data-ran-booster-branch-working-copy') === '1') {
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
		return target
			? sprintf(
					/* translators: %s: target repository subdirectory. */
					__(
						'Saving updates the subdirectory to %s. It takes effect on the next deploy.',
						'ran-booster'
					),
					target
				)
			: __(
					'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.',
					'ran-booster'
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
		const defs = branchSaveButtonDefaults.get(button);
		for (const [key, name] of [
			['hxRequest', 'hx-request'],
			['busyLabel', 'data-ran-booster-busy-label'],
			['busyMessage', 'data-ran-booster-busy-message'],
		]) {
			if (defs[key] !== null) {
				button.setAttribute?.(name, defs[key]);
			}
		}
	}

	function syncBranchChangePreview(input) {
		const box =
			input.closest?.('.ran-booster-settings-field, td') ||
			input.parentElement;
		const preview = $(box, '[data-ran-booster-branch-change-preview]');
		if (!preview) {
			return;
		}
		const form = input.form || null;
		const doc = input.ownerDocument || document;
		const saveBtn =
			findFormControl(form, '[data-ran-booster-package-settings-save]') ||
			$(doc, '[data-ran-booster-package-settings-save]');
		const subInput =
			findFormControl(form, SUBDIR_SEL) || $(doc, SUBDIR_SEL);
		const savedBranch = attr(
			preview,
			'data-ran-booster-saved-branch'
		).trim();
		const savedSub = normalizePreviewSubdirectory(
			attr(preview, 'data-ran-booster-saved-subdirectory')
		);
		const summary = $(preview, '[data-ran-booster-branch-change-summary]');
		const warnings = Array.from(
			preview.querySelectorAll?.(
				'[data-ran-booster-branch-change-warning]'
			) || []
		);
		const subWarnings = Array.from(
			preview.querySelectorAll?.(
				'[data-ran-booster-subdirectory-change-warning]'
			) || []
		);
		const nextBranch = (input.value || '').trim();
		const nextSub = subInput
			? normalizePreviewSubdirectory(subInput.value || '')
			: savedSub;
		const branchChanged =
			Boolean(savedBranch) && nextBranch !== savedBranch;
		const subChanged = Boolean(savedBranch) && nextSub !== savedSub;
		const switchActions = $(
			box,
			'[data-ran-booster-branch-switch-actions]'
		);
		const switchError = $(box, '[data-ran-booster-branch-switch-error]');
		const wasVisible = !preview.hidden;
		const prevSummary = summary?.textContent || '';

		if (!branchChanged && !subChanged) {
			preview.hidden = true;
			if (summary) {
				summary.textContent = '';
			}
			warnings.concat(subWarnings).forEach((w) => (w.hidden = true));
			if (switchActions) {
				switchActions.hidden = true;
			}
			if (switchError) {
				switchError.hidden = true;
			}
			syncBranchChangeSaveButton(saveBtn, false);
			return;
		}
		const switchTrigger = $(
			box,
			'[data-ran-booster-branch-switch-trigger]'
		);
		const switchConfirm = $(
			box,
			'[data-ran-booster-branch-switch-confirm]'
		);
		openDisclosureHost(
			input.closest?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"]'
			)
		);
		let nextSummary;
		if (branchChanged) {
			const blocked = branchChangeBlockedReason(preview, form, doc);
			nextSummary = branchChangePreviewSummary(
				nextBranch,
				savedBranch,
				attr(preview, 'data-ran-booster-deployed-commit').trim(),
				blocked
			);
			warnings.forEach((w) => (w.hidden = blocked !== null));
			subWarnings.forEach((w) => (w.hidden = true));
			if (switchActions) {
				switchActions.hidden = Boolean(switchConfirm);
			}
			if (switchTrigger) {
				switchTrigger.disabled = blocked !== null;
			}
			syncBranchChangeSaveButton(saveBtn, blocked === null);
		} else {
			if (switchActions) {
				switchActions.hidden = true;
			}
			if (switchError) {
				switchError.hidden = true;
			}
			nextSummary = subdirectoryChangePreviewSummary(nextSub);
			warnings.forEach((w) => (w.hidden = true));
			subWarnings.forEach((w) => (w.hidden = false));
			syncBranchChangeSaveButton(saveBtn, false);
		}
		if (summary) {
			summary.textContent = nextSummary;
		}
		preview.hidden = false;
		if (nextSummary && (!wasVisible || nextSummary !== prevSummary)) {
			window.ranBoosterAnnounce?.(nextSummary, 'polite', preview);
		}
	}

	// Connect mode: '' installs, 'working' links a working copy without writing files, 'replace' replaces files.
	function connectMode(option) {
		if (!option || option.value === '') {
			return '';
		}
		return option.getAttribute('data-working-copy') ? 'working' : 'replace';
	}

	// Unique strong-signal match: managed package on same provider/id/subfolder, or
	// eligible installed package whose Update URI names this repository.
	function connectLookupMatch(choices, managed, repository, subdirectory) {
		if (!repository || !repository.provider) {
			return null;
		}
		const repositoryId = String(repository.provider_repository_id || '');
		const folder = String(subdirectory || '')
			.trim()
			.replace(/^\/+|\/+$/g, '');
		const managedMatches = (Array.isArray(managed) ? managed : []).filter(
			(e) =>
				repositoryId !== '' &&
				e.provider === repository.provider &&
				String(e.repository_id) === repositoryId &&
				String(e.subdirectory || '') === folder
		);
		if (managedMatches.length === 1) {
			return {
				kind: 'managed',
				name: managedMatches[0].name,
				url: managedMatches[0].url,
			};
		}
		if (managedMatches.length > 1) {
			return null;
		}
		const locator = String(repository.locator || '').toLowerCase();
		const installed = (Array.isArray(choices) ? choices : []).filter(
			(c) =>
				locator !== '' &&
				c.provider === repository.provider &&
				String(c.repository).toLowerCase() === locator
		);
		return installed.length === 1
			? { kind: 'installed', identifier: installed[0].identifier }
			: null;
	}

	function buildConnectPivotUrl(
		currentHref,
		connectValue,
		{ lockedRepo = '', provider = '', repository = '' } = {}
	) {
		const url = new URL(currentHref);
		['connect', 'repository', 'provider', 'subdirectory'].forEach((p) =>
			url.searchParams.delete(p)
		);
		if (connectValue) {
			url.searchParams.set('connect', connectValue);
		}
		if (!lockedRepo) {
			const trimmed = String(repository || '').trim();
			if (trimmed) {
				url.searchParams.set('repository', trimmed);
			}
			if (provider) {
				url.searchParams.set('provider', provider);
			}
		}
		return url.toString();
	}

	function hasPivotMarkup(html, ownerDoc, targetId) {
		if (!html || typeof html !== 'string') {
			return false;
		}
		const inertDoc = ownerDoc?.implementation?.createHTMLDocument?.('');
		if (inertDoc?.createRange && inertDoc.body) {
			const range = inertDoc.createRange();
			range.selectNodeContents(inertDoc.body);
			const frag = range.createContextualFragment(html);
			if (!targetId || targetId === CREATE_REGION_ID) {
				return Boolean(frag.querySelector(`#${CREATE_REGION_ID}`));
			}
			return Boolean(
				frag
					.querySelector(`#${targetId}`)
					?.querySelector(`#${CREATE_REGION_ID}`)
			);
		}
		const hasId = (id) =>
			new RegExp(`<[a-z][\\w:-]*\\b[^>]*\\bid=(["'])${id}\\1`, 'i').test(
				html
			);
		return !targetId || targetId === CREATE_REGION_ID
			? hasId(CREATE_REGION_ID)
			: hasId(CREATE_REGION_ID) && hasId(targetId);
	}

	function capturePivotFormState(form) {
		const branchInput = $(
			form,
			'.ran-booster-branch-input, [name="ran_booster[branch]"]'
		);
		const autoFilled = String(
			$(form, '.ran-booster-branch-auto-filled-input')?.value || ''
		).trim();
		const branch = String(branchInput?.value || '').trim();
		const credInput =
			$(
				form,
				'select.ran-booster-credential-input, select[name="ran_booster[credential_id]"]'
			) ||
			$(
				form,
				'input[type="radio"][name="ran_booster[credential_id]"]:checked'
			) ||
			$(
				form,
				'.ran-booster-credential-input, [name="ran_booster[credential_id]"]'
			);
		const sourceEl =
			$(form, '[data-ran-booster-source-choice]:checked') ||
			$(form, '[data-ran-booster-source-choice][aria-pressed="true"]');
		return {
			branch: branch && branch !== autoFilled ? branch : '',
			subdirectory: String($(form, SUBDIR_SEL)?.value || '').trim(),
			credential: String(credInput?.value || '').trim(),
			sourceChoice: attr(sourceEl, 'data-ran-booster-source-choice'),
		};
	}

	function restorePivotFormState(nextForm, captured) {
		if (!nextForm || !captured) {
			return;
		}
		const notify = (el, t) =>
			el?.dispatchEvent?.(new Event(t, { bubbles: true }));
		if (captured.credential) {
			const sel = $(
				nextForm,
				'select.ran-booster-credential-input, select[name="ran_booster[credential_id]"]'
			);
			if (sel && !sel.disabled) {
				const ok = Array.from(sel.options || sel.children || []).some(
					(o) =>
						o.value === captured.credential &&
						!o.disabled &&
						!o.hidden
				);
				if (ok) {
					sel.value = captured.credential;
					notify(sel, 'change');
				}
			} else {
				const radio = Array.from(
					nextForm.querySelectorAll?.(
						'input[type="radio"][name="ran_booster[credential_id]"]'
					) || []
				).find((r) => r.value === captured.credential && !r.disabled);
				if (radio) {
					radio.checked = true;
					notify(radio, 'change');
				}
			}
		}
		if (captured.branch) {
			const br = $(
				nextForm,
				'.ran-booster-branch-input, [name="ran_booster[branch]"]'
			);
			if (br && !br.disabled && !br.value) {
				br.value = captured.branch;
				const auto = $(
					nextForm,
					'.ran-booster-branch-auto-filled-input'
				);
				if (auto) {
					auto.value = '';
				}
				notify(br, 'input');
				notify(br, 'change');
			}
		}
		if (captured.subdirectory) {
			const sub = $(nextForm, SUBDIR_SEL);
			if (sub && !sub.disabled && !sub.value) {
				sub.value = captured.subdirectory;
				notify(sub, 'input');
				notify(sub, 'change');
			}
		}
		if (captured.sourceChoice) {
			const btn = $(
				nextForm,
				`[data-ran-booster-source-choice="${captured.sourceChoice}"]`
			);
			if (
				btn &&
				!btn.disabled &&
				attr(btn, 'aria-disabled') !== 'true' &&
				btn.checked !== true &&
				attr(btn, 'aria-pressed') !== 'true'
			) {
				btn.click?.();
			}
		}
	}

	function finishConnectPivotSwap(event) {
		const pivot = connectPivot.active;
		if (!pivot || !pivot.swapped || event.detail?.xhr !== pivot.xhr) {
			return;
		}
		connectPivot.active = null;
		const doc = document;
		const nextForm = $(doc, '[data-ran-booster-package-create]');
		if (!nextForm) {
			return;
		}
		window.history?.replaceState?.(window.history.state, '', pivot.url);
		const nextRepo = $(nextForm, '.ran-booster-repository-input');
		const wpOrg = $(
			nextForm,
			'[data-ran-booster-connect-wordpress-org-notice]'
		);
		if (wpOrg && !wpOrg.hidden) {
			window.ranBoosterAnnounce?.(
				(wpOrg.textContent || '').trim(),
				'polite',
				wpOrg
			);
		}
		const isLocked =
			attr(nextRepo, 'data-ran-booster-update-uri-locked') === '1';
		if (pivot.pendingRepo !== null && nextRepo && !isLocked) {
			nextRepo.value = pivot.pendingRepo;
		}
		restorePivotFormState(nextForm, pivot.captured);
		const shouldLookup = Boolean(
			pivot.pendingLookup ||
			(isLocked && nextRepo?.value?.trim()) ||
			(pivot.autoPivotName && nextRepo?.value?.trim())
		);
		if (shouldLookup && pivot.captured?.sourceChoice) {
			const desired = pivot.captured.sourceChoice;
			const onFound = (ev) => {
				if (!ev.detail?.found) {
					return;
				}
				nextForm.removeEventListener(
					'ran-booster:repository-context-changed',
					onFound
				);
				const choice = $(
					nextForm,
					`[data-ran-booster-source-choice="${desired}"]`
				);
				if (
					choice &&
					!choice.disabled &&
					attr(choice, 'aria-disabled') !== 'true' &&
					choice.checked !== true &&
					attr(choice, 'aria-pressed') !== 'true'
				) {
					choice.click?.();
				}
			};
			nextForm.addEventListener(
				'ran-booster:repository-context-changed',
				onFound
			);
		}
		if (shouldLookup) {
			latestPickerCtx?.triggerLookup?.(nextForm);
		}
		if (pivot.autoPivotName) {
			const status = $(
				nextForm,
				'[data-ran-booster-repository-lookup-status]'
			);
			const msg = sprintf(
				/* translators: %s: installed plugin or theme name. */
				__(
					'%s is already on this site. Continuing will connect the installed copy instead of installing a new one.',
					'ran-booster'
				),
				pivot.autoPivotName
			);
			if (
				status &&
				typeof window.ranBoosterNotice?.create === 'function'
			) {
				const notice = window.ranBoosterNotice.create('info', {
					className: 'ran-booster-repository-lookup__match',
				});
				const p = doc.createElement('p');
				p.textContent = msg + ' ';
				const btn = doc.createElement('button');
				btn.type = 'button';
				btn.className = 'button-link';
				btn.setAttribute('data-ran-booster-connect-clear', '');
				btn.textContent = __(
					'Choose a different package',
					'ran-booster'
				);
				p.appendChild(btn);
				notice.content.replaceChildren(p);
				status.appendChild(notice.host);
				status.hidden = false;
			}
			window.ranBoosterAnnounce?.(msg, 'polite');
		}
		if (pivot.clearAnnounce) {
			doc.getElementById?.('ran-booster-connect')?.focus?.();
			window.ranBoosterAnnounce?.(
				__(
					'Connect selection cleared. You can choose a different package or continue installing.',
					'ran-booster'
				),
				'polite'
			);
			return;
		}
		const focusEl =
			(pivot.pendingFocusId &&
				doc.getElementById?.(pivot.pendingFocusId)) ||
			$(nextForm, '[data-ran-booster-connect-select]');
		focusEl?.focus?.();
	}

	function initConnectSelect(form, signal, deps) {
		const select = $(form, '[data-ran-booster-connect-select]');
		const wrapper = $(form, '[data-ran-booster-connect]');
		if (!select || !wrapper) {
			return;
		}
		const doc = form.ownerDocument || document;
		const sig = { signal };
		const activeConnectValue = select.value;
		let managed = [];
		try {
			managed = JSON.parse(
				attr(wrapper, 'data-ran-booster-connect-managed') || '[]'
			);
		} catch {
			managed = [];
		}
		const suggest = $(form, '[data-ran-booster-connect-suggest]');
		const confirm = $(form, '[data-ran-booster-connect-confirm]');
		const confirmReplace = $(
			form,
			'[data-ran-booster-connect-confirm-replace]'
		);
		const primary = $(form, '[data-ran-booster-install-submit="primary"]');
		const another = $(form, '[data-ran-booster-install-submit="another"]');
		const repoInput = $(form, '.ran-booster-repository-input');
		const provInput = $(form, '.ran-booster-provider-input');
		const subInput = $(form, SUBDIR_SEL);
		const lookupBtn = $(form, '[data-ran-booster-repository-lookup]');

		let lastFoundContext = null;
		let activeManagedKey = '';
		const connectDialogUrl = attr(primary, 'hx-post');
		const currentOption = () => select.selectedOptions?.[0] || null;
		const hasDialogRuntime = () =>
			typeof window.ranBoosterOpenDialog === 'function';
		const olderBlock = () => $(confirm, '[data-ran-booster-connect-older]');

		const syncPrimaryDialogAttrs = (enabled) => {
			if (!primary || !connectDialogUrl) {
				return;
			}
			if (enabled) {
				if (!primary.hasAttribute?.('hx-post')) {
					primary.setAttribute?.('hx-post', connectDialogUrl);
					primary.setAttribute?.(
						'data-ran-booster-enhanced-mutation',
						''
					);
					window.htmx?.process?.(primary);
				}
				return;
			}
			primary.removeAttribute?.('hx-post');
			primary.removeAttribute?.('data-ran-booster-enhanced-mutation');
		};

		const syncInlineConfirm = () => {
			const mode = connectMode(currentOption());
			const releaseSource = isCreateReleaseSourceSelected(form);
			const branchReplace = mode === 'replace' && !releaseSource;
			const olderActive = Boolean(olderBlock());
			const replaceLabel = confirmReplace?.closest?.('label') || null;
			const useBranchDialog =
				Boolean(connectDialogUrl) &&
				hasDialogRuntime() &&
				!releaseSource &&
				!olderActive;
			syncPrimaryDialogAttrs(useBranchDialog);
			if (hasDialogRuntime()) {
				const showOlder = branchReplace && olderActive;
				if (confirm) {
					confirm.hidden = !showOlder;
				}
				if (replaceLabel) {
					replaceLabel.hidden = showOlder;
				}
				if (confirmReplace) {
					confirmReplace.required = false;
					confirmReplace.checked = showOlder;
				}
				return;
			}
			// Fail-closed native fallback when the Dialog runtime is unavailable.
			if (confirm) {
				confirm.hidden = !branchReplace;
			}
			if (replaceLabel) {
				replaceLabel.hidden = false;
			}
			if (confirmReplace) {
				confirmReplace.required = branchReplace;
				if (!branchReplace) {
					confirmReplace.checked = false;
				}
			}
		};

		const triggerPivot = (nextConnect, meta = null) => {
			const opt = Array.from(select.options || []).find(
				(o) => o.value === nextConnect
			);
			const url = buildConnectPivotUrl(
				window.location.href,
				nextConnect,
				{
					lockedRepo: attr(opt, 'data-repository'),
					provider: provInput?.value || '',
					repository: repoInput?.value || '',
				}
			);
			if (typeof window.htmx?.trigger !== 'function') {
				window.location?.assign?.(url);
				return;
			}
			connectPivot.pendingMeta = meta;
			select.value = nextConnect;
			afterHtmxSettle(select, () =>
				window.htmx.trigger(select, 'ran-booster:connect-pivot')
			);
		};

		select.addEventListener(
			'htmx:configRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) !== select) {
					return;
				}
				const opt = currentOption();
				const url = buildConnectPivotUrl(
					window.location.href,
					select.value,
					{
						lockedRepo: attr(opt, 'data-repository'),
						provider: provInput?.value || '',
						repository: repoInput?.value || '',
					}
				);
				ev.detail.path = url;
				const meta = connectPivot.pendingMeta || {};
				connectPivot.pendingMeta = null;
				connectPivot.active = {
					xhr: null,
					url,
					prevVal: activeConnectValue,
					captured: capturePivotFormState(form),
					repoAtStart: repoInput?.value || '',
					pendingRepo: null,
					pendingLookup: false,
					pendingFocusId: '',
					swapped: false,
					autoPivotName: meta.autoPivotName || '',
					clearAnnounce: Boolean(meta.clearAnnounce),
				};
			},
			sig
		);
		select.addEventListener(
			'htmx:beforeRequest',
			(ev) => {
				if (
					(ev.detail?.elt || ev.target) === select &&
					connectPivot.active
				) {
					connectPivot.active.xhr = ev.detail?.xhr || null;
				}
			},
			sig
		);
		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:timeout',
			'htmx:sendAbort',
		].forEach((evName) =>
			select.addEventListener(
				evName,
				(ev) => {
					const pivot = connectPivot.active;
					if (!pivot || ev.detail?.xhr !== pivot.xhr) {
						return;
					}
					connectPivot.active = null;
					if (evName === 'htmx:sendAbort') {
						return;
					}
					select.value = pivot.prevVal;
					const errMsg = __(
						'Could not switch package mode. Please try again.',
						'ran-booster'
					);
					const status = $(
						form,
						'[data-ran-booster-repository-lookup-status]'
					);
					if (status) {
						status.hidden = false;
						setParagraph(
							status,
							errMsg,
							'ran-booster-repository-lookup__error'
						);
					}
					window.ranBoosterAnnounce?.(errMsg, 'assertive', status);
					select.focus?.();
				},
				sig
			)
		);
		if (typeof window.htmx?.trigger !== 'function') {
			select.addEventListener(
				'change',
				() => triggerPivot(select.value),
				sig
			);
		}
		repoInput?.addEventListener(
			'input',
			() => {
				if (
					connectPivot.active &&
					repoInput.value !== connectPivot.active.repoAtStart
				) {
					connectPivot.active.pendingRepo = repoInput.value;
					connectPivot.active.pendingFocusId = repoInput.id || '';
				}
			},
			sig
		);
		lookupBtn?.addEventListener(
			'click',
			() => {
				if (connectPivot.active) {
					connectPivot.active.pendingLookup = true;
				}
			},
			sig
		);
		form.addEventListener(
			'focusin',
			(ev) => {
				if (connectPivot.active && ev.target?.id) {
					connectPivot.active.pendingFocusId = ev.target.id;
				}
			},
			sig
		);

		suggest?.addEventListener(
			'click',
			() => {
				const sProv = attr(suggest, 'data-provider');
				const sRepo = attr(suggest, 'data-repository');
				if (provInput && sProv && provInput.value !== sProv) {
					provInput.value = sProv;
					provInput.dispatchEvent(
						new Event('change', { bubbles: true })
					);
				}
				if (repoInput) {
					repoInput.value = sRepo;
					repoInput.dispatchEvent(
						new Event('input', { bubbles: true })
					);
				}
				deps.lookup(form);
				repoInput?.focus?.();
			},
			sig
		);

		const nonDialogSubmitSel =
			'[formnovalidate], [data-ran-booster-repository-lookup], [name="ran_booster[select_repository]"], [data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[select_branch]"], [name="ran_booster[cancel_branch_switch]"], [name="ran_booster[install_another]"], [data-ran-booster-install-submit="another"]';

		form.addEventListener(
			'submit',
			(ev) => {
				if (
					ev.defaultPrevented ||
					ev.submitter?.formNoValidate ||
					ev.submitter?.matches?.(nonDialogSubmitSel)
				) {
					return;
				}
				if (attr(form, 'data-ran-booster-managed-match') === '1') {
					ev.preventDefault();
					ev.stopImmediatePropagation?.();
					return;
				}
				if (
					primary?.hasAttribute?.('hx-post') &&
					hasDialogRuntime() &&
					!isCreateReleaseSourceSelected(form) &&
					!olderBlock() &&
					!primary.disabled
				) {
					ev.preventDefault();
					if (
						typeof deps.validate !== 'function' ||
						deps.validate(form)
					) {
						window.htmx?.trigger?.(
							primary,
							'ran-booster:connect-branch-dialog'
						);
					}
				}
			},
			sig
		);
		form.addEventListener(
			'ran-booster:package-source-changed',
			syncInlineConfirm,
			sig
		);

		const clearManagedMatch = () => {
			activeManagedKey = '';
			const had = attr(form, 'data-ran-booster-managed-match') === '1';
			form.removeAttribute?.('data-ran-booster-managed-match');
			form.querySelectorAll?.(
				'[data-ran-booster-managed-match-link], .ran-booster-repository-lookup__match'
			)?.forEach((n) => n.remove());
			if (!had) {
				return;
			}
			const ok =
				attr(form, 'data-ran-booster-repository-found') === '1' &&
				attr(form, 'data-ran-booster-package-mutation-available') !==
					'0';
			if (primary) {
				primary.hidden = false;
				primary.disabled = !ok;
			}
			if (another) {
				another.hidden = select.value !== '';
				another.disabled = !ok;
			}
		};

		const renderManagedMatch = (match) => {
			const key = `${match.name}\0${match.url}`;
			if (activeManagedKey === key) {
				return;
			}
			activeManagedKey = key;
			form.setAttribute?.('data-ran-booster-managed-match', '1');
			form.querySelectorAll?.(
				'[data-ran-booster-managed-match-link]'
			)?.forEach((n) => n.remove());
			[primary, another].forEach((b) => {
				if (b) {
					b.disabled = true;
					b.hidden = true;
				}
			});
			const manageLabel = sprintf(
				/* translators: %s: plugin or theme name. */
				_x('Manage %s', 'package name', 'ran-booster'),
				match.name
			);
			const box =
				primary?.parentNode ||
				$(form, '.ran-booster-package-install-actions');
			if (box) {
				const a = doc.createElement('a');
				a.className =
					'ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid';
				a.setAttribute('data-ran-booster-managed-match-link', '');
				a.href = match.url;
				a.textContent = manageLabel;
				if (primary?.parentNode === box && box.insertBefore) {
					box.insertBefore(a, primary);
				} else {
					box.appendChild(a);
				}
			}
			const status = $(
				form,
				'[data-ran-booster-repository-lookup-status]'
			);
			let notice = $(status, '.ran-booster-repository-lookup__match');
			if (!notice && status) {
				const tpl = $(
					form,
					'template[data-ran-booster-managed-match-template]'
				);
				const src =
					tpl?.content?.firstElementChild || tpl?.firstElementChild;
				if (src) {
					notice = doc.importNode
						? doc.importNode(src, true)
						: src.cloneNode(true);
					if (!subInput) {
						$(notice, '[data-ran-booster-managed-match-subfolder]')
							?.closest?.('p')
							?.remove();
					}
					status.appendChild(notice);
				}
			}
			if (notice) {
				const link = $(
					notice,
					'[data-ran-booster-managed-match-notice-link]'
				);
				if (link) {
					link.href = match.url;
					link.textContent = manageLabel;
				}
				status.hidden = false;
			}
			const spoken = Array.from(notice?.querySelectorAll?.('p') || [])
				.map((p) => (p.textContent || '').trim())
				.filter(Boolean)
				.map((t) => (/[.!?]$/.test(t) ? t : `${t}.`))
				.join(' ');
			window.ranBoosterAnnounce?.(
				spoken ||
					(notice?.textContent || '').trim() ||
					__('Already managed by Booster.', 'ran-booster') +
						' ' +
						manageLabel,
				'polite'
			);
		};

		form.addEventListener(
			'click',
			(ev) => {
				if (
					ev.target?.closest?.(
						'a[data-ran-booster-managed-match-subfolder]'
					)
				) {
					ev.preventDefault();
					if (isCreateReleaseSourceSelected(form)) {
						$(
							form,
							'[data-ran-booster-source-choice="branch"]'
						)?.click?.();
					}
					openDisclosureHost(
						subInput?.closest?.(
							'[data-ran-booster-ui-disclosure]'
						) ||
							$(
								form,
								'[data-ran-booster-ui-disclosure="package-branch-advanced"]'
							)
					);
					subInput?.focus?.();
					window.ranBoosterAnnounce?.(
						__(
							'Advanced: branch and subdirectory opened. Enter a repository subdirectory to install another package from this repository.',
							'ran-booster'
						),
						'polite'
					);
					return;
				}
				if (ev.target?.closest?.('[data-ran-booster-connect-clear]')) {
					ev.preventDefault();
					triggerPivot('', { clearAnnounce: true });
				}
			},
			sig
		);

		const evaluateLookupMatch = (repo, serverMatch) => {
			if (!repo || select.value !== '') {
				clearManagedMatch();
				return;
			}
			const curSubdir = String(subInput?.value || '')
				.trim()
				.replace(/^\/+|\/+$/g, '');
			if (
				serverMatch?.kind === 'managed' &&
				String(serverMatch.subdirectory || '') === curSubdir
			) {
				renderManagedMatch(serverMatch);
				return;
			}
			const choices = Array.from(select.querySelectorAll('option'))
				.filter((o) => o.value !== '' && !o.disabled)
				.map((o) => ({
					identifier: o.value,
					name: (o.textContent || '').trim(),
					provider: attr(o, 'data-provider'),
					repository: attr(o, 'data-repository'),
				}));
			const match = connectLookupMatch(
				choices,
				managed,
				repo,
				subInput?.value || ''
			);
			if (match?.kind === 'managed') {
				renderManagedMatch(match);
				return;
			}
			clearManagedMatch();
			if (match?.kind === 'installed') {
				const found = choices.find(
					(c) => c.identifier === match.identifier
				);
				triggerPivot(match.identifier, {
					autoPivotName: found?.name || match.identifier,
				});
			}
		};

		subInput?.addEventListener(
			'input',
			() => evaluateLookupMatch(lastFoundContext),
			sig
		);
		form.addEventListener(
			'ran-booster:repository-context-changed',
			(ev) => {
				const d = ev.detail || {};
				if (!d.found) {
					lastFoundContext = null;
					clearManagedMatch();
					return;
				}
				if (d.repository) {
					lastFoundContext = d.repository;
					evaluateLookupMatch(d.repository, d.match);
				}
			},
			sig
		);
		syncInlineConfirm();
	}

	// Per-form HTMX lookup/browse/provider-switch state (C2a).
	const getPickerState = (form) => {
		let st = pickerStates.get(form);
		if (!st) {
			st = {
				activeProvider: '',
				lastLookupKey: null,
				browse: null,
				lookup: null,
				providerSwitch: null,
				queuedLookup: null,
				pendingLookupOpts: null,
				switchIntent: null,
				plan: null,
			};
			pickerStates.set(form, st);
		}
		return st;
	};

	const pickerEls = (form) => ({
		prov: findFormControl(form, '.ran-booster-provider-input'),
		repo: findFormControl(form, '.ran-booster-repository-input'),
		cred: findFormControl(form, '.ran-booster-credential-input'),
		btn: $(form, '[data-ran-booster-repository-lookup]'),
		repoErr: $(form, '[data-ran-booster-field-error="repository"]'),
		credErr: $(form, '[data-ran-booster-field-error="credential"]'),
		status: $(form, '[data-ran-booster-repository-lookup-status]'),
		panel: $(form, '[data-ran-booster-repository-picker-panel]'),
		panelStatus: $(form, '.ran-booster-repository-picker__status'),
		search: $(form, '.ran-booster-repository-picker__search'),
		close: $(form, '.ran-booster-repository-picker__close'),
		list: $(form, '.ran-booster-repository-picker__list'),
	});

	const repoFromEl = (el, provider) => {
		const d = el?.dataset || {};
		return {
			credential_id: d.ranBoosterRepoCredentialId || '',
			credential_label: d.ranBoosterRepoCredentialLabel || '',
			default_branch: d.ranBoosterRepoDefaultBranch || '',
			identity_source: d.ranBoosterRepoIdentitySource || 'picker',
			locator: d.ranBoosterRepoLocator || '',
			private: d.ranBoosterRepoPrivate === '1',
			provider,
			provider_repository_id: d.ranBoosterRepoId || '',
		};
	};

	const setBusy = (nodes, on) =>
		nodes.forEach((n) =>
			on
				? n?.setAttribute?.('aria-busy', 'true')
				: n?.removeAttribute?.('aria-busy')
		);
	const clearBothValid = (els) => {
		for (const [el, id] of [
			[els.repo, 'ran-booster-repository-name-error'],
			[els.cred, 'ran-booster-credential-id-error'],
		]) {
			el?.removeAttribute?.('aria-invalid');
			el?.setCustomValidity?.('');
			updateDescribedBy(el, id, false);
		}
	};
	const setIdentity = (form, id, src) => {
		const idEl = findFormControl(
			form,
			'.ran-booster-provider-repository-id-input'
		);
		const srcEl = findFormControl(
			form,
			'.ran-booster-provider-repository-identity-source-input'
		);
		if (idEl) {
			idEl.value = id;
		}
		if (srcEl) {
			srcEl.value = src;
		}
	};
	const emitNotFound = (form, reason) =>
		dispatchRepositoryContextChanged(form, reason, {
			found: false,
			repository: null,
		});
	const rollbackProv = (prov, prev) => {
		if (
			prov &&
			prev &&
			prov.value !== prev &&
			(!prov.options ||
				Array.from(prov.options).some((o) => o.value === prev))
		) {
			prov.value = prev;
		}
	};
	const abortLookup = (st, btn) => {
		if (st.lookup) {
			st.lookup.aborted = true;
			st.lookup = null;
		}
		btn?.removeAttribute?.('aria-busy');
		if (btn) {
			window.htmx?.trigger?.(btn, 'htmx:abort');
		}
	};
	// Wait for any in-progress HTMX outerHTML settle before processing/triggering so settle cannot abort our XHR.
	const afterHtmxSettle = (el, fn) => {
		const settling = el?.closest?.('.htmx-settling, .htmx-added');
		if (!settling || typeof document.addEventListener !== 'function') {
			window.htmx?.process?.(el);
			fn();
			return;
		}
		let done = false;
		const run = () => {
			if (done) {
				return;
			}
			done = true;
			document.removeEventListener?.('htmx:afterSettle', onSettle);
			if (el.isConnected !== false) {
				window.htmx?.process?.(el);
				fn();
			}
		};
		const onSettle = (ev) => {
			if (ev.target === settling || ev.detail?.elt === settling) {
				run();
			}
		};
		document.addEventListener('htmx:afterSettle', onSettle);
		setTimeout(run, 100);
	};
	const createPageSlug = () => {
		try {
			const p = new URL(window.location.href).searchParams.get('page');
			return CREATE_PAGES.includes(p) ? p : '';
		} catch {
			return '';
		}
	};
	const fallbackErrorMsg = (mode) =>
		({
			public: __(
				'Public repositories could not be loaded. Check the owner name and try again.',
				'ran-booster'
			),
			accessible: __(
				'Repositories could not be loaded. Check the selected access profile and try again.',
				'ran-booster'
			),
		})[mode] ||
		__('Repository lookup failed. Please try again.', 'ran-booster');

	const showLookupNoticeError = (els, message, politeness) => {
		if (!els.status) {
			return;
		}
		const text = message || fallbackErrorMsg('lookup');
		const notice = window.ranBoosterNotice.create('error', {
			className: 'ran-booster-repository-lookup__error-notice',
		});
		setParagraph(notice.content, text);
		els.status.replaceChildren(notice.host);
		els.status.hidden = false;
		window.ranBoosterAnnounce(text, politeness || 'assertive');
	};

	const setPickerPanel = (st, els, loadingText) => {
		st.browse = null;
		const loading = Boolean(loadingText);
		if (els.list) {
			els.list.classList.toggle('is-checking', loading);
			els.list.setAttribute('aria-busy', loading ? 'true' : 'false');
			els.list.replaceChildren();
		}
		if (els.search) {
			if (loading) {
				els.search.value = '';
			}
			els.search.disabled = true;
		}
		if (els.panel) {
			els.panel.hidden = !loading;
		}
		if (loading && els.close) {
			els.close.hidden = false;
		}
		if (loading && els.panelStatus) {
			els.panelStatus.textContent = loadingText;
		}
	};

	const notifyBranchAutoChange = (form, br, suppressContext = false) => {
		if (!br) {
			return;
		}
		syncBranchChangePreview(br);
		const st = suppressContext && form ? getPickerState(form) : null;
		if (st) {
			st.suppressBranchContext = true;
		}
		try {
			if (typeof br.dispatchEvent === 'function') {
				br.dispatchEvent(new Event('change', { bubbles: true }));
			} else if (!suppressContext) {
				dispatchRepositoryContextChanged(form, 'branch');
			}
		} finally {
			if (st) {
				st.suppressBranchContext = false;
			}
		}
	};

	function resetLookupContext(form, st, els, opts = {}) {
		form?.setAttribute?.('data-ran-booster-repository-found', '0');
		if (opts.clearIdentity) {
			setIdentity(form, '', 'manual');
		}
		if (opts.resetState) {
			st.lastLookupKey = null;
		}
		const br = findFormControl(form, '.ran-booster-branch-input');
		if (
			clearAutoFilledBranch(
				br,
				findFormControl(form, '.ran-booster-branch-auto-filled-input')
			)
		) {
			notifyBranchAutoChange(form, br);
		}
		if (!opts.keepStatus && els.status) {
			els.status.replaceChildren();
			els.status.hidden = true;
		}
		if (!opts.keepErrors) {
			if (opts.clearSummary) {
				clearFieldErrorAndSummary(
					els.repo,
					'ran-booster-repository-name-error',
					'repository',
					els.repoErr
				);
			} else {
				clearFieldValidityError(els.repo, els.repoErr);
				clearFieldValidityError(els.cred, els.credErr);
			}
		}
		if (opts.hidePanel) {
			setPickerPanel(st, els, '');
		}
	}

	function filterRenderedRepositories(list, panelStatus, partial, query) {
		const buttons = list
			? Array.from(
					list.querySelectorAll(
						'.ran-booster-repository-picker__repository'
					)
				)
			: [];
		if (!buttons.length || !panelStatus) {
			return;
		}
		const needle = (query || '').trim().toLowerCase();
		let visible = 0;
		buttons.forEach((btn) => {
			const hay = (
				btn.dataset?.ranBoosterRepoFilterText ||
				btn.textContent ||
				''
			).toLowerCase();
			btn.hidden = Boolean(needle && !hay.includes(needle));
			if (!btn.hidden) {
				visible += 1;
			}
		});
		const noMatch = __(
			'No repositories were found for that filter.',
			'ran-booster'
		);
		let empty = $(list, '.ran-booster-repository-picker__empty');
		if (visible === 0) {
			if (!empty) {
				empty = (list.ownerDocument || document).createElement('p');
				empty.className = 'ran-booster-repository-picker__empty';
				empty.textContent = noMatch;
				list.appendChild(empty);
			}
			empty.hidden = false;
		} else if (empty) {
			empty.hidden = true;
		}
		const statusText = repositoryResultStatus(visible, partial);
		panelStatus.textContent = statusText;
		let spoken = statusText;
		if (visible === 0) {
			spoken = partial ? noMatch + ' ' + partial : noMatch;
		}
		window.ranBoosterAnnounce?.(spoken, 'polite', panelStatus);
	}

	function cleanCredentialReturnUrl(win) {
		let url;
		try {
			url = new URL(win.location.href);
		} catch {
			return;
		}
		const keys = [
			'credential_saved',
			'retry_lookup',
			'return_mode',
			'return_repository',
		];
		if (
			(url.searchParams.get('ran_booster_release_success') === '0' &&
				url.searchParams.has('ran_booster_release_result')) ||
			!keys.some((k) => url.searchParams.has(k)) ||
			typeof win.history?.replaceState !== 'function'
		) {
			return;
		}
		keys.forEach((k) => url.searchParams.delete(k));
		win.history.replaceState(win.history.state, '', url.toString());
	}

	function applyFoundRepo(
		form,
		st,
		els,
		repo,
		reason,
		{ spoken, match = null, fromPicker = false } = {}
	) {
		const br = findFormControl(form, '.ran-booster-branch-input');
		const auto = findFormControl(
			form,
			'.ran-booster-branch-auto-filled-input'
		);
		setIdentity(form, repo.provider_repository_id || '', 'picker');
		form.setAttribute?.('data-ran-booster-repository-found', '1');
		if (fromPicker) {
			els.repo.value = repo.locator || '';
			selectCredential(
				els.cred,
				repo.provider,
				repo.credential_id || els.cred?.value || ''
			);
			if (br.value.trim() !== '' && !isBranchAutoFilled(br, auto)) {
				markBranchManuallyEdited(br, auto);
			} else {
				br.value = '';
				applyAutoFilledBranch(br, repo.default_branch || '', auto);
				notifyBranchAutoChange(form, br, true);
			}
			clearFieldValidityError(els.repo, els.repoErr);
			clearFieldValidityError(els.cred, els.credErr);
			st.lastLookupKey = `${repo.provider || ''}\0${els.repo.value.trim()}`;
		} else {
			if (applyAutoFilledBranch(br, repo.default_branch || '', auto)) {
				notifyBranchAutoChange(form, br, true);
			}
			clearBothValid(els);
		}
		setPickerPanel(st, els, '');
		const msg = spoken || __('Repository found.', 'ran-booster');
		if (els.status) {
			if (fromPicker) {
				setParagraph(
					els.status,
					msg,
					'ran-booster-repository-lookup__found'
				);
			}
			els.status.hidden = false;
		}
		window.ranBoosterAnnounce(msg, 'polite');
		dispatchRepositoryContextChanged(form, reason, {
			found: true,
			repository: repo,
			...(match ? { match } : null),
		});
		if (fromPicker) {
			els.repo.focus?.({ preventScroll: true });
		}
	}

	function finishLookupSwap(form, st, els, cur) {
		[els.status, els.repoErr, els.credErr, els.list].forEach((n) =>
			n?.querySelectorAll?.('script')?.forEach((s) => s.remove())
		);
		const root = $(els.status, '[data-ran-booster-picker-response="1"]');
		const d = root?.dataset || {};
		const ok = d.ranBoosterPickerOk === '1';
		const field = d.ranBoosterPickerField || 'status';
		const spoken =
			d.ranBoosterPickerAnnouncement || fallbackErrorMsg(cur.mode);
		if (ok && cur.mode === 'lookup') {
			const match =
				d.ranBoosterMatchKind === 'managed'
					? {
							kind: 'managed',
							name: d.ranBoosterMatchName || '',
							url: d.ranBoosterMatchUrl || '',
							subdirectory: d.ranBoosterMatchSubdirectory || '',
						}
					: null;
			applyFoundRepo(
				form,
				st,
				els,
				repoFromEl(root, cur.provider),
				'lookup',
				{ spoken, match }
			);
			return;
		}
		if (ok && field === 'list') {
			const count = Number(d.ranBoosterPickerCount || 0);
			const partial = d.ranBoosterPickerPartialMessage || '';
			st.browse = count > 0 ? { partial } : null;
			if (els.status) {
				els.status.replaceChildren();
				els.status.hidden = true;
			}
			els.list?.classList.remove('is-checking');
			els.list?.setAttribute('aria-busy', 'false');
			clearBothValid(els);
			if (els.search) {
				els.search.disabled = count === 0;
				if (els.search.value) {
					filterRenderedRepositories(
						els.list,
						els.panelStatus,
						partial,
						els.search.value
					);
					return;
				}
			}
			if (spoken) {
				window.ranBoosterAnnounce(spoken, 'polite', els.panelStatus);
			}
			return;
		}
		const isFieldErr = field === 'repository' || field === 'credential';
		resetLookupContext(form, st, els, {
			hidePanel: true,
			keepStatus: !isFieldErr,
			keepErrors: true,
		});
		clearBothValid(els);
		if (isFieldErr) {
			const isCred = field === 'credential';
			const inv = isCred ? els.cred : els.repo;
			const errEl = isCred ? els.credErr : els.repoErr;
			if (inv && errEl) {
				inv.setAttribute?.('aria-invalid', 'true');
				inv.setCustomValidity?.(spoken);
				updateDescribedBy(inv, errEl.id, true, true);
				if (!cur.preserveFocus) {
					const locked =
						els.repo?.readOnly ||
						attr(els.repo, 'data-ran-booster-update-uri-locked') ===
							'1';
					const moveToCred =
						!isCred &&
						d.ranBoosterPickerReason ===
							'repository_not_found_or_no_access' &&
						locked &&
						els.cred;
					(moveToCred ? els.cred : inv).focus?.({
						preventScroll: true,
					});
				}
			}
		} else if (els.status) {
			els.status.hidden = false;
		}
		window.ranBoosterAnnounce(
			spoken,
			cur.preserveFocus ? 'polite' : 'assertive'
		);
		emitNotFound(form, 'lookup');
	}

	function finishProviderSwitchSwap(form, st, els, curS, ctx) {
		els.status?.querySelectorAll?.('script')?.forEach((s) => s.remove());
		const d =
			$(els.status, '[data-ran-booster-picker-response="1"]')?.dataset ||
			{};
		st.providerSwitch = null;
		setBusy([els.prov, els.cred, els.btn], false);
		if (d.ranBoosterPickerOk !== '1') {
			st.queuedLookup = null;
			rollbackProv(els.prov, curS.prevProvider);
			if (els.status) {
				els.status.hidden = false;
			}
			window.ranBoosterAnnounce(
				d.ranBoosterPickerAnnouncement ||
					__(
						'Could not load provider settings. Please try again.',
						'ran-booster'
					),
				'assertive'
			);
			emitNotFound(form, 'provider');
			return;
		}
		st.activeProvider = curS.provider;
		const caps = {
			available: d.ranBoosterProviderAvailable !== '0',
			browse: d.ranBoosterProviderBrowse === '1',
			webhooks: d.ranBoosterProviderWebhooks === '1',
			list_branches: d.ranBoosterProviderListBranches === '1',
		};
		if (els.status) {
			els.status.replaceChildren();
			els.status.hidden = true;
		}
		setPickerPanel(st, els, '');
		updateRepositoryPickerAvailability(form, caps);
		updateDeploymentPolicyAvailability(form, caps);
		const brBtn = findFormControl(form, '[data-ran-booster-branch-list]');
		if (brBtn) {
			brBtn.hidden = !caps.list_branches;
			brBtn.disabled = !caps.list_branches;
			const bp = $(
				brBtn.closest?.('[data-ran-booster-branch-field]'),
				'[data-ran-booster-branch-picker-panel]'
			);
			if (bp) {
				bp.hidden = true;
			}
		}
		if (caps.browse) {
			writeStorageJson(ctx.storage, 'ran-booster-repository-picker', {
				version: 3,
				lastProvider: curS.provider,
			});
		}
		emitNotFound(form, 'provider');
		const queued = st.queuedLookup;
		st.queuedLookup = null;
		if (queued) {
			ctx.triggerLookup(form, queued.options);
		}
	}

	function restoreCreateFormState(form, ctx) {
		if (attr(form, 'data-ran-booster-package-create') !== '1') {
			return;
		}
		const els = pickerEls(form);
		let url = null;
		try {
			url = new URL(window.location.href);
		} catch {
			url = null;
		}
		const params = url?.searchParams;
		const isReplace = params?.get('return_mode') === 'replace';
		const savedCred = isReplace
			? ''
			: params?.get('credential_saved') || '';
		const retry = params?.get('retry_lookup') === '1';
		const saved = normalizeInstallReturnState(
			readStorageJson(ctx.storage, INSTALL_RETURN_STORAGE_KEY)
		);
		let restoredProvider = false;
		if (saved && saved.page === createPageSlug()) {
			try {
				ctx.storage?.removeItem(INSTALL_RETURN_STORAGE_KEY);
			} catch {
				// Ignore storage errors.
			}
			for (const [el, val] of [
				[els.repo, saved.repository],
				[
					findFormControl(form, '.ran-booster-branch-input'),
					saved.branch,
				],
				[findFormControl(form, SUBDIR_SEL), saved.subdirectory],
				[findFormControl(form, POLICY_SEL), saved.deploymentPolicy],
			]) {
				if (el && val) {
					el.value = val;
				}
			}
			const credId = savedCred || saved.credentialId;
			const shouldRetry = Boolean(
				retry && saved.retryLookup && els.repo?.value.trim()
			);
			if (
				els.prov?.options &&
				saved.provider &&
				els.prov.value !== saved.provider &&
				Array.from(els.prov.options).some(
					(o) => o.value === saved.provider
				)
			) {
				restoredProvider = true;
				ctx.triggerProviderSwitch(els.prov, saved.provider, {
					credId,
					retryLookup: shouldRetry,
				});
			} else {
				selectCredential(els.cred, ctx.codeOf(form), credId);
				dispatchRepositoryContextChanged(form, 'restore');
				if (shouldRetry) {
					ctx.triggerLookup(form);
				}
			}
			(saved.focusField === 'credential' ? els.cred : els.repo)?.focus?.({
				preventScroll: true,
			});
		} else if (retry) {
			if (!isReplace && savedCred) {
				selectCredential(els.cred, ctx.codeOf(form), savedCred);
			}
			if (els.repo?.value.trim()) {
				ctx.triggerLookup(form);
			}
		}
		cleanCredentialReturnUrl(window);
		if (
			!restoredProvider &&
			els.prov &&
			attr(form, 'data-ran-booster-explicit-provider') !== '1'
		) {
			const stored = readStorageJson(
				ctx.storage,
				'ran-booster-repository-picker'
			);
			const last =
				stored?.version === 3 &&
				typeof stored.lastProvider === 'string' &&
				/^[a-z0-9][a-z0-9_-]{0,63}$/i.test(stored.lastProvider)
					? stored.lastProvider
					: '';
			if (
				last &&
				els.prov.value !== last &&
				ctx.providers[last]?.browse &&
				Array.from(els.prov.options || []).some((o) => o.value === last)
			) {
				ctx.triggerProviderSwitch(els.prov, last);
			}
		}
	}

	function bindProviderSwitch(prov, ctx) {
		const form = prov.form;
		if (!form) {
			return;
		}
		const { settings, sig } = ctx;
		getPickerState(form).activeProvider =
			prov.value || getPickerState(form).activeProvider;
		$(form, '[data-ran-booster-default-submit]')?.remove();
		prov.addEventListener(
			'htmx:configRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) !== prov) {
					return;
				}
				if (settings.ajaxUrl) {
					ev.detail.path = settings.ajaxUrl;
				}
				const els = pickerEls(form);
				const st = getPickerState(form);
				abortLookup(st, els.btn);
				if (st.providerSwitch) {
					st.providerSwitch.aborted = true;
					st.providerSwitch = null;
				}
				const intent = st.switchIntent;
				st.switchIntent = null;
				st.queuedLookup = intent?.retryLookup
					? { options: null }
					: null;
				resetLookupContext(form, st, els, {
					clearIdentity: true,
					hidePanel: true,
					resetState: true,
				});
				emitNotFound(form, 'provider');
				Object.assign(ev.detail.parameters, {
					action: settings.action || 'ran_booster_list_repositories',
					nonce: settings.nonce || '',
					mode: 'provider_switch',
					provider: prov.value || '',
					selected_credential_id: intent?.credId || '',
				});
			},
			sig
		);
		prov.addEventListener(
			'htmx:beforeRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) !== prov) {
					return;
				}
				const els = pickerEls(form);
				const st = getPickerState(form);
				st.providerSwitch = {
					xhr: ev.detail?.xhr,
					provider: prov.value || '',
					prevProvider: st.activeProvider,
					swapped: false,
					handled: false,
					aborted: false,
				};
				setBusy([prov, els.cred, els.btn], true);
			},
			sig
		);
		ctx.bindEnd(prov, (ev) => {
			const st = getPickerState(form);
			const cur = st.providerSwitch;
			if (!cur || ev.detail?.xhr !== cur.xhr) {
				return;
			}
			const els = pickerEls(form);
			st.providerSwitch = null;
			setBusy([prov, els.cred, els.btn], false);
			if (ev.type === 'htmx:sendAbort' || cur.aborted || cur.handled) {
				return;
			}
			st.queuedLookup = null;
			if ((prov.value || '') !== cur.provider) {
				return;
			}
			rollbackProv(prov, cur.prevProvider);
			showLookupNoticeError(
				els,
				__(
					'Could not load provider settings. Please try again.',
					'ran-booster'
				),
				'assertive'
			);
		});
	}

	const lookupReqKey = (form, els, code) =>
		[
			code,
			els.repo?.value.trim() || '',
			els.cred?.value || '',
			findFormControl(form, SUBDIR_SEL)?.value?.trim() || '',
		].join('\0');

	function handleLookupConfigRequest(form, btn, ev, ctx) {
		const st = getPickerState(form);
		if (st.providerSwitch) {
			st.queuedLookup = { options: st.pendingLookupOpts || null };
			st.pendingLookupOpts = null;
			ev.preventDefault();
			return;
		}
		const els = pickerEls(form);
		const code = ctx.codeOf(form);
		if (!code || !els.repo) {
			st.pendingLookupOpts = null;
			ev.preventDefault();
			return;
		}
		if (ctx.settings.ajaxUrl) {
			ev.detail.path = ctx.settings.ajaxUrl;
		}
		const val = els.repo.value.trim();
		const credId = els.cred?.value || '';
		const subdir = findFormControl(form, SUBDIR_SEL)?.value?.trim() || '';
		const trail = normalizeTrailingSlashOwner(val);
		const canBrowse =
			attr(btn, 'data-ran-booster-browse-available') === '1' ||
			Boolean(ctx.providers[code]?.browse);
		const isLookup =
			!canBrowse ||
			Boolean(val && val.includes('/') && !trail) ||
			(!trail && !val && !credId);
		let mode = 'lookup';
		if (!isLookup) {
			mode = credId ? 'accessible' : 'public';
		}
		const params = {
			action: ctx.settings.action || 'ran_booster_list_repositories',
			nonce: ctx.settings.nonce || '',
			provider: code,
			mode,
			credential_id: credId,
			return_page: createPageSlug(),
			update_uri_locked:
				els.repo.readOnly ||
				attr(els.repo, 'data-ran-booster-update-uri-locked') === '1'
					? '1'
					: '0',
			package_type: attr(btn, 'data-package-type'),
			subdirectory: subdir,
			connect: $(form, '[data-ran-booster-connect-select]')?.value || '',
			...(isLookup ? { repository: val } : { owner: trail || val }),
		};
		try {
			const sp = new URL(window.location.href).searchParams;
			for (const k of ['connect', 'relink']) {
				if (sp.get(k)) {
					params['return_' + k] = sp.get(k);
				}
			}
		} catch {
			// Ignore malformed URLs.
		}
		Object.assign(ev.detail.parameters, params);
		st.plan = {
			mode,
			provider: code,
			rawValue: val,
			key: [code, val, credId, subdir].join('\0'),
		};
	}

	function handleLookupBeforeRequest(form, btn, ev, ctx) {
		const els = pickerEls(form);
		const st = getPickerState(form);
		const plan = st.plan || {
			mode: 'lookup',
			provider: ctx.codeOf(form),
			rawValue: els.repo?.value.trim() || '',
		};
		const preserveFocus = Boolean(st.pendingLookupOpts?.preserveFocus);
		st.pendingLookupOpts = null;
		st.plan = null;
		st.lastLookupKey = `${plan.provider}\0${plan.rawValue}`;
		if (st.lookup) {
			st.lookup.aborted = true;
		}
		st.lookup = {
			xhr: ev.detail?.xhr,
			...plan,
			preserveFocus,
			swapped: false,
			handled: false,
			stale: false,
			aborted: false,
		};
		btn.setAttribute?.('aria-busy', 'true');
		clearFieldValidityError(els.repo, els.repoErr);
		clearFieldValidityError(els.cred, els.credErr);
		const busy = __('Checking repository…', 'ran-booster');
		if (plan.mode === 'lookup') {
			setPickerPanel(st, els, '');
			if (els.status) {
				setParagraph(
					els.status,
					busy,
					'ran-booster-repository-lookup__busy'
				);
				els.status.hidden = false;
			}
		} else {
			form.setAttribute?.('data-ran-booster-repository-found', '0');
			if (els.status) {
				els.status.replaceChildren();
				els.status.hidden = true;
			}
			setPickerPanel(st, els, busy);
		}
		window.ranBoosterAnnounce(busy, 'polite');
	}

	function handleLookupFormClick(form, ev, ctx) {
		const els = pickerEls(form);
		if (
			ev.target?.closest?.('[data-ran-booster-focus-credential]') &&
			els.cred
		) {
			ev.preventDefault();
			els.cred.focus({ preventScroll: true });
			return;
		}
		const retLink = ev.target?.closest?.(
			'[data-ran-booster-credential-return-link]'
		);
		if (retLink) {
			const page = createPageSlug();
			const norm =
				page &&
				normalizeInstallReturnState({
					version: 1,
					page,
					provider: els.prov?.value || '',
					repository: els.repo?.value || '',
					credentialId: els.cred?.value || '',
					branch:
						findFormControl(form, '.ran-booster-branch-input')
							?.value || '',
					subdirectory:
						findFormControl(form, SUBDIR_SEL)?.value || '',
					deploymentPolicy:
						findFormControl(form, POLICY_SEL)?.value || '',
					focusField:
						attr(
							retLink,
							'data-ran-booster-credential-return-link'
						) === 'replace'
							? 'credential'
							: 'repository',
					retryLookup: true,
				});
			if (norm) {
				writeStorageJson(ctx.storage, INSTALL_RETURN_STORAGE_KEY, norm);
			}
			return;
		}
		const repoBtn = ev.target?.closest?.(
			'.ran-booster-repository-picker__repository'
		);
		if (
			repoBtn &&
			els.list?.contains?.(repoBtn) &&
			form?.isConnected &&
			els.repo &&
			findFormControl(form, '.ran-booster-branch-input')
		) {
			ev.preventDefault();
			applyFoundRepo(
				form,
				getPickerState(form),
				els,
				repoFromEl(repoBtn, ctx.codeOf(form)),
				'picker',
				{ fromPicker: true }
			);
		}
	}

	function bindLookupForm(btn, ctx) {
		const form = btn.form;
		if (!form) {
			return;
		}
		const { sig, codeOf } = ctx;
		const init = pickerEls(form);
		const srvRepo = attr(init.repo, 'aria-invalid') === 'true';
		const srvCred = attr(init.cred, 'aria-invalid') === 'true';
		if (
			srvRepo ||
			srvCred ||
			attr(form, 'data-ran-booster-repository-found') === '1'
		) {
			getPickerState(form).lastLookupKey =
				`${codeOf(form)}\0${init.repo?.value.trim() || ''}`;
		}
		for (const [flag, el, err, fb] of [
			[
				srvRepo,
				init.repo,
				init.repoErr,
				__('Invalid repository.', 'ran-booster'),
			],
			[
				srvCred,
				init.cred,
				init.credErr,
				__('Invalid credential.', 'ran-booster'),
			],
		]) {
			if (flag) {
				el?.setCustomValidity?.(err?.textContent?.trim() || fb);
				dispatchRepositoryContextChanged(form, 'lookup');
			}
		}
		init.status?.addEventListener(
			'htmx:beforeSwap',
			(ev) => {
				const st = getPickerState(form);
				const xhr = ev.detail?.xhr;
				const html = String(ev.detail?.serverResponse || '');
				const marked = html.includes(
					'data-ran-booster-picker-response="1"'
				);
				if (st.lookup && xhr === st.lookup.xhr) {
					const cur =
						!st.lookup.aborted &&
						codeOf(form) === st.lookup.provider &&
						(st.lookup.mode !== 'lookup' ||
							(pickerEls(form).repo?.value.trim() || '') ===
								st.lookup.rawValue);
					st.lookup.stale = !cur;
					st.lookup.swapped = marked && cur;
					ev.detail.shouldSwap = st.lookup.swapped;
					ev.detail.isError = false;
				} else if (st.providerSwitch && xhr === st.providerSwitch.xhr) {
					st.providerSwitch.swapped =
						!st.providerSwitch.aborted &&
						marked &&
						html.includes(
							'data-ran-booster-picker-mode="provider_switch"'
						) &&
						codeOf(form) === st.providerSwitch.provider;
					ev.detail.shouldSwap = st.providerSwitch.swapped;
					ev.detail.isError = false;
				}
			},
			sig
		);
		init.status?.addEventListener(
			'htmx:afterSwap',
			(ev) => {
				const st = getPickerState(form);
				const xhr = ev.detail?.xhr;
				if (st.lookup && xhr === st.lookup.xhr && st.lookup.swapped) {
					st.lookup.handled = true;
					finishLookupSwap(form, st, pickerEls(form), st.lookup);
				} else if (
					st.providerSwitch &&
					xhr === st.providerSwitch.xhr &&
					st.providerSwitch.swapped
				) {
					st.providerSwitch.handled = true;
					finishProviderSwitchSwap(
						form,
						st,
						pickerEls(form),
						st.providerSwitch,
						ctx
					);
				}
			},
			sig
		);
		btn.addEventListener(
			'htmx:confirm',
			(ev) => {
				if ((ev.detail?.elt || ev.target) !== btn) {
					return;
				}
				const st = getPickerState(form);
				if (st.providerSwitch) {
					st.queuedLookup = { options: st.pendingLookupOpts || null };
					st.pendingLookupOpts = null;
					ev.preventDefault();
				} else if (
					st.lookup &&
					!st.lookup.aborted &&
					!st.lookup.handled &&
					st.lookup.key ===
						lookupReqKey(form, pickerEls(form), codeOf(form))
				) {
					st.pendingLookupOpts = null;
					ev.preventDefault();
				}
			},
			sig
		);
		btn.addEventListener(
			'htmx:configRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) === btn) {
					handleLookupConfigRequest(form, btn, ev, ctx);
				}
			},
			sig
		);
		btn.addEventListener(
			'htmx:beforeRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) === btn) {
					handleLookupBeforeRequest(form, btn, ev, ctx);
				}
			},
			sig
		);
		ctx.bindEnd(btn, (ev) => {
			const st = getPickerState(form);
			const cur = st.lookup;
			if (!cur || ev.detail?.xhr !== cur.xhr) {
				return;
			}
			st.lookup = null;
			btn.removeAttribute?.('aria-busy');
			if (
				ev.type === 'htmx:sendAbort' ||
				cur.aborted ||
				cur.stale ||
				cur.handled
			) {
				return;
			}
			const els = pickerEls(form);
			resetLookupContext(form, st, els, { hidePanel: true });
			showLookupNoticeError(
				els,
				fallbackErrorMsg(cur.mode),
				cur.preserveFocus ? 'polite' : 'assertive'
			);
			emitNotFound(form, 'lookup');
		});
		// Delegated credential change survives OOB #ran-booster-credential-field swaps.
		form.addEventListener(
			'change',
			(ev) => {
				if (!ev.target?.matches?.('.ran-booster-credential-input')) {
					return;
				}
				const els = pickerEls(form);
				const st = getPickerState(form);
				clearFieldValidityError(els.cred, els.credErr);
				if (
					st.lastLookupKey ===
					`${codeOf(form)}\0${els.repo?.value.trim() || ''}`
				) {
					abortLookup(st, btn);
					ctx.triggerLookup(form);
				}
				dispatchRepositoryContextChanged(form, 'credential');
			},
			sig
		);
		init.repo?.addEventListener(
			'input',
			() => {
				const st = getPickerState(form);
				abortLookup(st, btn);
				resetLookupContext(form, st, pickerEls(form), {
					clearIdentity: true,
					clearSummary: true,
					resetState: true,
				});
				emitNotFound(form, 'repository');
			},
			sig
		);
		init.repo?.addEventListener(
			'keydown',
			(ev) => {
				if (
					ev.key !== 'Enter' ||
					ev.isComposing ||
					ev.keyCode === 229 ||
					ev.altKey ||
					ev.ctrlKey ||
					ev.metaKey ||
					ev.shiftKey ||
					init.repo.readOnly
				) {
					return;
				}
				ev.preventDefault();
				ev.stopPropagation();
				const st = getPickerState(form);
				if (
					ev.repeat ||
					(st.lookup && st.lookup.rawValue === init.repo.value.trim())
				) {
					return;
				}
				ctx.triggerLookup(form, { preserveFocus: true });
			},
			sig
		);
		init.repo?.addEventListener(
			'change',
			() => dispatchRepositoryContextChanged(form, 'repository'),
			sig
		);
		form.addEventListener(
			'click',
			(ev) => handleLookupFormClick(form, ev, ctx),
			sig
		);
		init.search?.addEventListener(
			'input',
			() => {
				const st = getPickerState(form);
				if (st.browse) {
					const els = pickerEls(form);
					filterRenderedRepositories(
						els.list,
						els.panelStatus,
						st.browse.partial,
						els.search.value
					);
				}
			},
			sig
		);
		init.close?.addEventListener(
			'click',
			() => {
				const st = getPickerState(form);
				abortLookup(st, btn);
				const els = pickerEls(form);
				setPickerPanel(st, els, '');
				els.repo?.focus?.({ preventScroll: true });
			},
			sig
		);
		initConnectSelect(form, ctx.signal, {
			lookup: ctx.triggerLookup,
			validate: validatePackageForm,
		});
	}

	function initPackageFormValidation(listeners) {
		const nonValSel =
			'[data-ran-booster-repository-lookup], [name="ran_booster[select_repository]"], [data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[select_branch]"], [name="ran_booster[cancel_branch_switch]"]';
		const triggerSel =
			'#ran-booster-package-settings-save, [data-ran-booster-package-settings-save], [data-ran-booster-branch-switch-trigger], [name="ran_booster[switch_branch]"], [data-ran-booster-connect-branch-trigger]';
		const root =
			typeof window.addEventListener === 'function' ? window : document;
		const sig = { signal: listeners.signal, capture: true };
		const resolveForm = (elt) => {
			if (!elt) {
				return null;
			}
			const form =
				elt.id === 'ran-booster-package-edit-form' ||
				elt.id === 'ran-booster-package-create-form'
					? elt
					: elt.form ||
						elt.closest?.('form') ||
						document.getElementById?.(
							attr(elt, 'form') || 'ran-booster-package-edit-form'
						);
			return form?.id === 'ran-booster-package-edit-form' ||
				form?.id === 'ran-booster-package-create-form'
				? form
				: null;
		};
		const blockInvalid = (ev, form) => {
			if (!validatePackageForm(form)) {
				ev.preventDefault();
				ev.stopPropagation?.();
				ev.stopImmediatePropagation?.();
			}
		};
		root.addEventListener(
			'submit',
			(ev) => {
				const form = ev.target;
				if (
					(form?.id === 'ran-booster-package-create-form' ||
						form?.id === 'ran-booster-package-edit-form') &&
					!ev.submitter?.matches?.(nonValSel)
				) {
					blockInvalid(ev, form);
				}
			},
			sig
		);
		root.addEventListener(
			'click',
			(ev) => {
				const btn = ev.target?.closest?.(triggerSel);
				const form = btn && !btn.disabled ? resolveForm(btn) : null;
				if (form) {
					blockInvalid(ev, form);
				}
			},
			sig
		);
		root.addEventListener(
			'htmx:beforeRequest',
			(ev) => {
				const elt = ev.detail?.elt || ev.target;
				const form = elt?.matches?.(
					triggerSel + ', #ran-booster-package-edit-form'
				)
					? resolveForm(elt)
					: null;
				if (form) {
					blockInvalid(ev, form);
				}
			},
			sig
		);
		document.addEventListener(
			'ran-booster:package-source-changed',
			(ev) => {
				if (ev.detail?.source !== 'release_asset') {
					return;
				}
				const form =
					ev.target?.closest?.('#ran-booster-package-create-form') ||
					document.getElementById?.(
						'ran-booster-package-create-form'
					);
				if (!form) {
					return;
				}
				for (const [sel, id, key] of [
					[
						'.ran-booster-branch-input',
						'ran-booster-repository-branch-error',
						'branch',
					],
					[
						SUBDIR_SEL,
						'ran-booster-repository-subdirectory-error',
						'subdirectory',
					],
				]) {
					const el = findFormControl(form, sel);
					if (el) {
						clearFieldErrorAndSummary(el, id, key);
					}
				}
			},
			{ signal: listeners.signal }
		);
	}

	function buildBranchRequestParams(form, field, branchInput, action, nonce) {
		const params = {
			action,
			nonce,
			context: attr(field, 'data-ran-booster-branch-context') || 'create',
			package_type:
				attr(field, 'data-ran-booster-branch-package-type') || 'plugin',
			branch:
				typeof branchInput?.value === 'string'
					? branchInput.value.trim()
					: '',
		};
		for (const [name, sel] of [
			[
				'provider',
				'.ran-booster-provider-input, [name="ran_booster[provider]"]',
			],
			[
				'repository',
				'.ran-booster-repository-input, [name="ran_booster[repository]"]',
			],
			[
				'credential_id',
				'.ran-booster-credential-input, [name="ran_booster[credential_id]"]',
			],
			[
				'expected_credential_id',
				'input[name="ran_booster[expected_credential_id]"]',
			],
			[
				'provider_repository_id',
				'.ran-booster-provider-repository-id-input, input[name="ran_booster[provider_repository_id]"]',
			],
			[
				'provider_repository_identity_source',
				'.ran-booster-provider-repository-identity-source-input, input[name="ran_booster[provider_repository_identity_source]"]',
			],
			[
				'expected_source_revision',
				'input[name="ran_booster[expected_source_revision]"]',
			],
			['file', 'input[name="ran_booster[file]"]'],
			['stylesheet', 'input[name="ran_booster[stylesheet]"]'],
			['subdirectory', SUBDIR_SEL],
			['deployment_policy', POLICY_SEL],
		]) {
			const el = findFormControl(form, sel);
			if (el && typeof el.value === 'string') {
				params[name] = el.value;
			}
		}
		return params;
	}

	function filterBranchRows(listEl, statusEl, filterValue, partialNode) {
		if (!listEl) {
			return;
		}
		const rows = Array.from(
			listEl.querySelectorAll('.ran-booster-branch-picker__row')
		);
		const query = (filterValue || '').trim().toLowerCase();
		let visible = 0;
		rows.forEach((row) => {
			const hay = (
				row.dataset?.ranBoosterBranchFilterText ||
				row.textContent ||
				''
			).toLowerCase();
			row.hidden = Boolean(query && !hay.includes(query));
			if (!row.hidden) {
				visible += 1;
			}
		});
		if (visible === 0) {
			listEl.hidden = true;
			if (statusEl) {
				const msg =
					rows.length === 0
						? __(
								'No branches were returned for this repository. Type a branch name directly if needed.',
								'ran-booster'
							)
						: __(
								'No listed branches match your filter. Type a branch name directly if needed.',
								'ran-booster'
							);
				statusEl.classList?.remove?.('is-error');
				statusEl.textContent = msg;
				statusEl.hidden = false;
				window.ranBoosterAnnounce?.(msg, 'polite', statusEl);
			}
			return;
		}
		listEl.hidden = false;
		if (statusEl) {
			statusEl.classList?.remove?.('is-error');
			if (partialNode) {
				statusEl.replaceChildren(partialNode.cloneNode(true));
				statusEl.hidden = false;
			} else {
				statusEl.textContent = '';
				statusEl.hidden = true;
			}
		}
	}

	function initBranchFieldTools(ctx) {
		const config = ctx.settings;
		const sig = ctx.sig;
		document
			.querySelectorAll('[data-ran-booster-branch-field]')
			.forEach((field) => {
				const branchInput = $(field, '.ran-booster-branch-input');
				const form = branchInput?.form || field.closest?.('form');
				if (!branchInput || !form) {
					return;
				}
				const lookupBtn = $(field, '[data-ran-booster-branch-lookup]');
				const listBtn = $(field, '[data-ran-booster-branch-list]');
				const lookupStatus = $(
					field,
					'[data-ran-booster-branch-lookup-status]'
				);
				const panel = $(
					field,
					'[data-ran-booster-branch-picker-panel]'
				);
				const filterInput = $(
					panel,
					'[data-ran-booster-branch-picker-filter]'
				);
				const closeBtn = $(
					panel,
					'[data-ran-booster-branch-picker-close]'
				);
				const listStatus = $(
					panel,
					'[data-ran-booster-branch-picker-status]'
				);
				const getListEl = () =>
					$(panel, '[data-ran-booster-branch-picker-list]');
				const lookupDefault = lookupBtn?.textContent || '';
				const listDefault = listBtn?.textContent || '';
				let partialNode = null;

				const setBtnBusy = (btn, busy, label) => {
					if (!btn) {
						return;
					}
					if (busy) {
						btn.setAttribute?.('aria-busy', 'true');
						btn.setAttribute?.('aria-disabled', 'true');
					} else {
						btn.removeAttribute?.('aria-busy');
						btn.removeAttribute?.('aria-disabled');
					}
					btn.textContent = label;
				};
				const clearLookup = () => {
					if (!lookupStatus) {
						return;
					}
					lookupStatus.classList?.remove?.('is-ok', 'is-error');
					lookupStatus.textContent = '';
					lookupStatus.hidden = true;
				};
				const showListErr = (msg) => {
					partialNode = null;
					const ul = getListEl();
					if (ul) {
						ul.classList?.remove?.('is-checking');
						ul.hidden = true;
					}
					if (!listStatus) {
						return;
					}
					listStatus.classList?.add?.('is-error');
					listStatus.textContent = msg;
					listStatus.hidden = false;
					window.ranBoosterAnnounce?.(msg, 'assertive', listStatus);
				};

				const bindBranchHtmx = (btn, target, action, opts) => {
					let req = null;
					const abort = () => {
						if (!req) {
							return;
						}
						req.aborted = true;
						req = null;
						window.htmx?.trigger?.(btn, 'htmx:abort');
					};
					btn.addEventListener(
						'htmx:configRequest',
						(ev) => {
							if ((ev.detail?.elt || ev.target) !== btn) {
								return;
							}
							ev.detail.path = config.ajaxUrl;
							Object.assign(
								ev.detail.parameters,
								buildBranchRequestParams(
									form,
									field,
									branchInput,
									action,
									config.branchNonce
								)
							);
						},
						sig
					);
					btn.addEventListener(
						'htmx:beforeRequest',
						(ev) => {
							if ((ev.detail?.elt || ev.target) !== btn) {
								return;
							}
							if (req) {
								req.aborted = true;
							}
							req = {
								xhr: ev.detail?.xhr,
								swapped: false,
								handled: false,
								aborted: false,
							};
							setBtnBusy(
								btn,
								true,
								attr(btn, 'data-ran-booster-busy-label') ||
									opts.busyFallback
							);
							opts.onStart();
						},
						sig
					);
					target.addEventListener(
						'htmx:beforeSwap',
						(ev) => {
							if (!req || ev.detail?.xhr !== req.xhr) {
								return;
							}
							const allow =
								!req.aborted &&
								String(
									ev.detail?.serverResponse || ''
								).includes(
									'data-ran-booster-branch-response="1"'
								);
							req.swapped = allow;
							ev.detail.shouldSwap = allow;
							ev.detail.isError = false;
						},
						sig
					);
					target.addEventListener(
						'htmx:afterSwap',
						(ev) => {
							if (
								!req ||
								!req.swapped ||
								ev.detail?.xhr !== req.xhr
							) {
								return;
							}
							req.handled = true;
							opts.onSwap();
						},
						sig
					);
					ctx.bindEnd(btn, (ev) => {
						const cur = req;
						if (!cur || ev.detail?.xhr !== cur.xhr) {
							return;
						}
						req = null;
						setBtnBusy(btn, false, opts.defaultLabel);
						if (
							ev.type === 'htmx:sendAbort' ||
							cur.aborted ||
							cur.handled
						) {
							return;
						}
						opts.onFail(ev);
					});
					return abort;
				};

				const abortLookupReq =
					lookupBtn &&
					lookupStatus &&
					config.ajaxUrl &&
					config.branchNonce &&
					config.branchLookupAction
						? bindBranchHtmx(
								lookupBtn,
								lookupStatus,
								config.branchLookupAction,
								{
									busyFallback: __(
										'Looking up…',
										'ran-booster'
									),
									defaultLabel: lookupDefault,
									onStart: clearLookup,
									onSwap: () => {
										lookupStatus
											.querySelectorAll?.('script')
											?.forEach((s) => s.remove());
										const root = $(
											lookupStatus,
											'[data-ran-booster-branch-response="1"]'
										);
										const ok =
											root?.dataset
												?.ranBoosterBranchOk === '1';
										lookupStatus.classList?.remove?.(
											'is-ok',
											'is-error'
										);
										lookupStatus.classList?.add?.(
											ok ? 'is-ok' : 'is-error'
										);
										if (
											!(
												lookupStatus.textContent || ''
											).trim()
										) {
											lookupStatus.textContent = ok
												? __(
														'Branch verified on the Git provider.',
														'ran-booster'
													)
												: __(
														'The branch could not be checked. Try again later.',
														'ran-booster'
													);
										}
										lookupStatus.hidden = false;
										const resolved = ok
											? root.dataset
													?.ranBoosterBranchName || ''
											: '';
										if (
											resolved &&
											!branchInput.value.trim()
										) {
											branchInput.value = resolved;
											branchInput.dispatchEvent?.(
												new Event('input', {
													bubbles: true,
												})
											);
											syncBranchChangePreview(
												branchInput
											);
										}
										window.ranBoosterAnnounce?.(
											(
												lookupStatus.textContent || ''
											).trim(),
											ok ? 'polite' : 'assertive',
											lookupStatus
										);
									},
									onFail: (ev) => {
										const msg =
											ev?.type === 'htmx:afterOnLoad'
												? __(
														'The branch could not be checked. Try again later.',
														'ran-booster'
													)
												: __(
														'The Git provider could not be reached. Try again later.',
														'ran-booster'
													);
										lookupStatus.classList?.remove?.(
											'is-ok'
										);
										lookupStatus.classList?.add?.(
											'is-error'
										);
										lookupStatus.textContent = msg;
										lookupStatus.hidden = false;
										window.ranBoosterAnnounce?.(
											msg,
											'assertive',
											lookupStatus
										);
									},
								}
							)
						: () => {};

				const abortListReq =
					listBtn &&
					panel &&
					listStatus &&
					config.ajaxUrl &&
					config.branchNonce &&
					config.branchListAction
						? bindBranchHtmx(
								listBtn,
								listStatus,
								config.branchListAction,
								{
									busyFallback: __('Listing…', 'ran-booster'),
									defaultLabel: listDefault,
									onStart: () => {
										panel.hidden = false;
										const ul = getListEl();
										if (ul) {
											ul.replaceChildren();
											ul.hidden = false;
											ul.classList?.add?.('is-checking');
										}
										const loading = __(
											'Listing branches…',
											'ran-booster'
										);
										listStatus.classList?.remove?.(
											'is-error'
										);
										listStatus.textContent = loading;
										listStatus.hidden = false;
										window.ranBoosterAnnounce?.(
											loading,
											'polite',
											listStatus
										);
									},
									onSwap: () => {
										const ul = getListEl();
										[listStatus, ul].forEach((n) =>
											n
												?.querySelectorAll?.('script')
												?.forEach((s) => s.remove())
										);
										ul?.classList?.remove?.('is-checking');
										const root = $(
											listStatus,
											'[data-ran-booster-branch-response="1"]'
										);
										if (
											root?.dataset
												?.ranBoosterBranchOk !== '1'
										) {
											partialNode = null;
											if (ul) {
												ul.hidden = true;
											}
											listStatus.classList?.add?.(
												'is-error'
											);
											listStatus.hidden = false;
											window.ranBoosterAnnounce?.(
												(
													listStatus.textContent || ''
												).trim(),
												'assertive',
												listStatus
											);
											return;
										}
										partialNode =
											root.dataset
												?.ranBoosterBranchHasMessage ===
											'1'
												? root.cloneNode(true)
												: null;
										if (filterInput) {
											filterInput.value = '';
										}
										filterBranchRows(
											ul,
											listStatus,
											'',
											partialNode
										);
										if (
											root.dataset
												?.ranBoosterBranchAnnouncement
										) {
											window.ranBoosterAnnounce?.(
												root.dataset
													.ranBoosterBranchAnnouncement,
												'polite',
												listStatus
											);
										}
										filterInput?.focus?.();
									},
									onFail: () =>
										showListErr(
											__(
												'The Git provider could not be reached. Type a branch name directly or try again later.',
												'ran-booster'
											)
										),
								}
							)
						: () => {};

				filterInput?.addEventListener(
					'input',
					() =>
						filterBranchRows(
							getListEl(),
							listStatus,
							filterInput.value,
							partialNode
						),
					sig
				);
				panel?.addEventListener(
					'click',
					(ev) => {
						const branchName = attr(
							ev.target?.closest?.(
								'[data-ran-booster-branch-option]'
							),
							'data-ran-booster-branch-option'
						);
						if (!branchName) {
							return;
						}
						ev.preventDefault();
						const auto = findFormControl(
							form,
							'.ran-booster-branch-auto-filled-input'
						);
						if (auto) {
							auto.value = '';
						}
						branchInput.value = branchName;
						branchInput.dispatchEvent?.(
							new Event('input', { bubbles: true })
						);
						branchInput.dispatchEvent?.(
							new Event('change', { bubbles: true })
						);
						syncBranchChangePreview(branchInput);
						panel.hidden = true;
						branchInput.focus?.();
					},
					sig
				);
				panel?.addEventListener(
					'keydown',
					(ev) => {
						if (ev.key === 'Escape') {
							ev.preventDefault();
							panel.hidden = true;
							branchInput.focus?.();
						}
					},
					sig
				);
				closeBtn?.addEventListener(
					'click',
					() => {
						if (panel) {
							panel.hidden = true;
						}
						branchInput.focus?.();
					},
					sig
				);
				field.addEventListener(
					'click',
					(ev) => {
						if (
							!ev.target?.closest?.(
								'[data-ran-booster-branch-switch-cancel]'
							)
						) {
							return;
						}
						const preview = $(
							field,
							'[data-ran-booster-branch-change-preview]'
						);
						if (!preview) {
							return;
						}
						ev.preventDefault();
						branchInput.value = attr(
							preview,
							'data-ran-booster-saved-branch'
						).trim();
						const err = $(
							field,
							'[data-ran-booster-branch-switch-error]'
						);
						if (err) {
							err.hidden = true;
						}
						branchInput.dispatchEvent?.(
							new Event('input', { bubbles: true })
						);
						branchInput.dispatchEvent?.(
							new Event('change', { bubbles: true })
						);
						branchInput.focus?.();
					},
					sig
				);
				form.addEventListener(
					'ran-booster:repository-context-changed',
					(ev) => {
						if (
							!['provider', 'repository', 'credential'].includes(
								ev.detail?.reason || ''
							)
						) {
							return;
						}
						abortLookupReq();
						abortListReq();
						partialNode = null;
						getListEl()?.classList?.remove?.('is-checking');
						if (lookupBtn && lookupDefault) {
							setBtnBusy(lookupBtn, false, lookupDefault);
						}
						if (listBtn && listDefault && !listBtn.hidden) {
							setBtnBusy(listBtn, false, listDefault);
						}
						if (panel) {
							panel.hidden = true;
						}
						clearLookup();
					},
					sig
				);
			});
	}

	function initRepositoryPicker() {
		cleanupPicker();
		const listeners = new AbortController();
		const sig = { signal: listeners.signal };
		cleanupPicker = function () {
			cleanupPicker = function () {};
			listeners.abort();
		};
		const settings = window.ranBoosterRepoPicker || {};
		const providers = Object.fromEntries(
			(Array.isArray(settings.providers) ? settings.providers : [])
				.filter((p) => p && typeof p.code === 'string')
				.map((p) => [p.code, p])
		);
		let storage = null;
		try {
			storage = window.sessionStorage;
		} catch {
			storage = null;
		}
		const codeOf = (form) =>
			findFormControl(form, '.ran-booster-provider-input')?.value ||
			settings.defaultProvider ||
			settings.providers?.[0]?.code ||
			'';
		const triggerLookup = (form, options) => {
			const btn = $(form, '[data-ran-booster-repository-lookup]');
			if (!btn || typeof window.htmx?.trigger !== 'function') {
				return;
			}
			const st = getPickerState(form);
			if (st.providerSwitch) {
				st.queuedLookup = { options: options || null };
				return;
			}
			afterHtmxSettle(btn, () => {
				if (st.providerSwitch) {
					st.queuedLookup = { options: options || null };
					return;
				}
				st.pendingLookupOpts = options || null;
				window.htmx.trigger(btn, 'ran-booster:repository-lookup');
			});
		};
		const triggerProviderSwitch = (prov, code, opts = {}) => {
			if (!prov || typeof window.htmx?.trigger !== 'function') {
				return;
			}
			getPickerState(prov.form).switchIntent = {
				credId: opts.credId || '',
				retryLookup: Boolean(opts.retryLookup),
			};
			prov.value = code;
			afterHtmxSettle(prov, () =>
				window.htmx.trigger(prov, 'ran-booster:provider-switch')
			);
		};
		const ctx = {
			settings,
			providers,
			storage,
			sig,
			signal: listeners.signal,
			codeOf,
			triggerLookup,
			triggerProviderSwitch,
			bindEnd: (el, fn) =>
				[
					'htmx:afterOnLoad',
					'htmx:sendError',
					'htmx:timeout',
					'htmx:sendAbort',
				].forEach((n) => el.addEventListener(n, fn, sig)),
		};
		latestPickerCtx = ctx;

		const createForms = new Set();
		document
			.querySelectorAll('.ran-booster-provider-input')
			.forEach((p) => {
				bindProviderSwitch(p, ctx);
				if (p.form) {
					createForms.add(p.form);
				}
			});
		document
			.querySelectorAll('[data-ran-booster-repository-lookup]')
			.forEach((btn) => {
				bindLookupForm(btn, ctx);
				if (btn.form) {
					createForms.add(btn.form);
				}
			});
		document.querySelectorAll('.ran-booster-branch-input').forEach((el) => {
			syncBranchChangePreview(el);
			for (const type of ['input', 'change']) {
				el.addEventListener(
					type,
					() => {
						clearFieldErrorAndSummary(
							el,
							'ran-booster-repository-branch-error',
							'branch'
						);
						syncBranchChangePreview(el);
						if (type === 'input') {
							markBranchManuallyEdited(
								el,
								findFormControl(
									el.form,
									'.ran-booster-branch-auto-filled-input'
								)
							);
						} else if (
							!el.form ||
							!getPickerState(el.form).suppressBranchContext
						) {
							dispatchRepositoryContextChanged(el.form, 'branch');
						}
					},
					sig
				);
			}
		});
		const syncBranchFrom = (el, clearErr) => () => {
			if (clearErr) {
				clearFieldErrorAndSummary(
					el,
					'ran-booster-repository-subdirectory-error',
					'subdirectory'
				);
			}
			const br =
				findFormControl(el.form, '.ran-booster-branch-input') ||
				$(document, '.ran-booster-branch-input');
			if (br) {
				syncBranchChangePreview(br);
			}
		};
		document.querySelectorAll(SUBDIR_SEL).forEach((el) => {
			const fn = syncBranchFrom(el, true);
			el.addEventListener('input', fn, sig);
			el.addEventListener('change', fn, sig);
		});
		document
			.querySelectorAll(POLICY_SEL)
			.forEach((el) =>
				el.addEventListener('change', syncBranchFrom(el, false), sig)
			);
		document
			.querySelectorAll('.ran-booster-credential-input')
			.forEach((el) => {
				if (
					el.form &&
					!$(el.form, '[data-ran-booster-repository-lookup]')
				) {
					el.addEventListener(
						'change',
						() =>
							dispatchRepositoryContextChanged(
								el.form,
								'credential'
							),
						sig
					);
				}
			});
		initBranchFieldTools(ctx);
		initPackageFormValidation(listeners);
		createForms.forEach((form) => restoreCreateFormState(form, ctx));
	}

	window.wp.domReady(initRepositoryPicker);

	// Gate submit buttons in server-rendered Branch Connect and Direct Branch Switch dialogs.
	document.addEventListener('change', (ev) => {
		const box = ev.target?.closest?.(
			'[data-ran-booster-connect-branch-consent], [data-ran-booster-switch-consent]'
		);
		const form = box?.closest?.(
			'#ran-booster-connect-branch-form, #ran-booster-branch-switch-confirm-form'
		);
		if (!form?.id) {
			return;
		}
		const btn = $(document, `[type="submit"][form="${form.id}"]`);
		if (!btn || attr(btn, 'aria-busy') === 'true') {
			return;
		}
		const ready = Array.from(
			form.querySelectorAll('input[type="checkbox"][required]')
		).every((cb) => cb.checked === true);
		btn.disabled = !ready;
		btn.removeAttribute?.('aria-disabled');
	});

	// Close server-rendered Connect / Direct Branch Switch dialogs on unconfirmed transport failures (e.g. HTTP 503).
	// Defer via queueMicrotask so enhanced-mutations.js clears aria-busy and re-enables cancel first.
	[
		'htmx:responseError',
		'htmx:sendError',
		'htmx:timeout',
		'htmx:swapError',
	].forEach((evName) =>
		document.addEventListener(evName, (ev) => {
			const elt = ev.detail?.requestConfig?.elt || ev.detail?.elt;
			if (
				!elt?.matches?.(
					'#ran-booster-branch-switch-confirm-form, #ran-booster-connect-branch-form'
				)
			) {
				return;
			}
			const formId = elt.id;
			const closeAndFocusError = () => {
				const cancel = $(
					document,
					`[form="${formId}"][data-ran-booster-branch-switch-dialog-cancel], [form="${formId}"][data-ran-booster-dialog-cancel]`
				);
				cancel?.click?.();
				const err = document.getElementById?.(
					'ran-booster-package-mutation-error'
				);
				if (err && !err.hidden) {
					err.focus?.({ preventScroll: true });
				}
			};
			if (typeof queueMicrotask === 'function') {
				queueMicrotask(closeAndFocusError);
			} else {
				Promise.resolve().then(closeAndFocusError);
			}
		})
	);

	document.addEventListener('htmx:beforeSwap', function (event) {
		const pivot = connectPivot.active;
		if (pivot && event.detail?.xhr === pivot.xhr) {
			const status = Number(event.detail?.xhr?.status || 0);
			const html = String(event.detail?.serverResponse || '');
			const allow =
				status >= 200 &&
				status < 300 &&
				hasPivotMarkup(html, document, 'wpbody-content');
			event.detail.shouldSwap = allow;
			event.detail.isError = !allow;
			pivot.swapped = allow;
			if (!allow && status >= 200 && status < 400) {
				connectPivot.active = null;
				event.detail.isError = false;
				window.location?.assign?.(pivot.url);
				return;
			}
		}
		if (
			event.detail?.target?.id !== 'wpbody-content' ||
			!event.detail.shouldSwap
		) {
			return;
		}
		cleanupPicker();
	});

	document.addEventListener('htmx:afterSwap', function (event) {
		const targetId = event.detail?.target?.id || '';
		const eltId = event.detail?.elt?.id || '';
		if (
			[
				'wpbody-content',
				'ran-booster-package-edit-region',
				CREATE_REGION_ID,
			].includes(targetId) ||
			['wpbody-content', CREATE_REGION_ID].includes(eltId)
		) {
			initRepositoryPicker();
		}
		finishConnectPivotSwap(event);
	});
})();
