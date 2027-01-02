/**
 * Declarative HTMX repository lookup, browse, and provider switching (#2890 C2a),
 * plus remaining branch tools, Connect pivot/consent, and package validation (C2b).
 * Owns `[data-ran-booster-repository-lookup]`, `.ran-booster-provider-input`,
 * `[data-ran-booster-branch-field]`, and `[data-ran-booster-connect]` forms;
 * emits `ran-booster:repository-context-changed` and preserves 0ms local filtering.
 */
(function () {
	'use strict';
	const { __, _n, _x, sprintf } = wp.i18n;
	const INSTALL_RETURN_STORAGE_KEY = 'ran-booster-install-return';
	const CREATE_REGION_ID = 'ran-booster-package-create-region';

	// Normalize FormData, URLSearchParams, or plain objects for htmx.ajax values.
	function normalizeHtmxValues(params) {
		if (!params) {
			return {};
		}
		if (typeof FormData !== 'undefined' && params instanceof FormData) {
			return params;
		}
		if (
			typeof URLSearchParams !== 'undefined' &&
			params instanceof URLSearchParams
		) {
			return Object.fromEntries(params.entries());
		}
		const values = {};
		for (const [key, value] of Object.entries(params)) {
			if (value !== undefined && value !== null) {
				values[key] = String(value);
			}
		}
		return values;
	}

	// Post an HTMX fragment request via window.htmx.ajax, validating the expected
	// Booster marker in htmx:beforeSwap so non-Booster error HTML never enters the DOM.
	async function postHtmxFragment(url, params, expectedMarker) {
		if (
			!url ||
			typeof window.htmx?.ajax !== 'function' ||
			typeof document.createElement !== 'function'
		) {
			return { ok: false, status: 0, root: null };
		}
		const stage = document.createElement('div');
		stage.hidden = true;
		stage.setAttribute?.('data-ran-booster-htmx-stage', '');
		(document.body || document.documentElement)?.append?.(stage);
		let status = 0;
		let swapped = false;
		const onBeforeSwap = function (event) {
			status = Number(event.detail?.xhr?.status || 0);
			const html = String(event.detail?.serverResponse || '');
			const allow =
				Boolean(html) &&
				(!expectedMarker || html.includes(expectedMarker));
			event.detail.shouldSwap = allow;
			event.detail.isError = false;
			swapped = allow;
		};
		stage.addEventListener?.('htmx:beforeSwap', onBeforeSwap);
		try {
			await window.htmx.ajax('POST', url, {
				target: stage,
				swap: 'innerHTML',
				values: normalizeHtmxValues(params),
				source: stage,
			});
			const candidate = swapped ? stage.firstElementChild || null : null;
			const root =
				candidate &&
				(!expectedMarker ||
					candidate.getAttribute?.(expectedMarker) === '1')
					? candidate
					: null;
			root?.querySelectorAll?.('script').forEach((node) => node.remove());
			root?.remove?.();
			return { ok: status >= 200 && status < 300, status, root };
		} catch {
			return { ok: false, status, root: null };
		} finally {
			stage.removeEventListener?.('htmx:beforeSwap', onBeforeSwap);
			stage.remove?.();
		}
	}

	// Replace a container's children with cloned server-fragment nodes or safe plain text (optionally in `<p>`).
	function setDomContent(target, fragment, fallbackText, paragraphClass) {
		if (!target) {
			return false;
		}
		const owner = target.ownerDocument || document;
		const nodes = Array.from(fragment?.childNodes || [], (node) =>
			owner?.importNode
				? owner.importNode(node, true)
				: node.cloneNode(true)
		);
		if (nodes.length > 0) {
			target.replaceChildren(...nodes);
			return true;
		}
		if (paragraphClass === undefined) {
			target.textContent = fallbackText || '';
			return Boolean(fallbackText);
		}
		const p = owner.createElement('p');
		if (paragraphClass) {
			p.className = paragraphClass;
		}
		p.textContent = fallbackText || '';
		target.replaceChildren(p);
		return true;
	}

	let cleanupPicker = function () {};
	const branchSaveButtonDefaults = new WeakMap();

	window.wp.domReady(initRepositoryPicker);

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
	});

	const $ = (root, sel) => root?.querySelector?.(sel) || null;
	const attr = (el, name) => el?.getAttribute?.(name) || '';
	const SUBDIR_SEL =
		'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]';
	const POLICY_SEL =
		'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]';
	const CREATE_PAGES = [
		'ran-booster-plugins-create',
		'ran-booster-themes-create',
	];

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
		const detail = Object.assign(
			{
				reason,
				found: attr(form, 'data-ran-booster-repository-found') === '1',
				repository: null,
			},
			extra && typeof extra === 'object' ? extra : null
		);
		form.dispatchEvent(
			new window.CustomEvent('ran-booster:repository-context-changed', {
				bubbles: true,
				detail,
			})
		);
	}

	// Controls can associate via HTML `form` attribute outside the form subtree.
	function findFormControl(form, selector) {
		if (!form) {
			return null;
		}
		return (
			form.querySelector(selector) ||
			Array.from(form.elements || []).find(
				(el) => typeof el.matches === 'function' && el.matches(selector)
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

	function normalizeInstallReturnState(value) {
		if (
			!value ||
			typeof value !== 'object' ||
			value.version !== 1 ||
			!CREATE_PAGES.includes(value.page)
		) {
			return null;
		}
		const str = (v, max) => (typeof v === 'string' ? v.slice(0, max) : '');
		return {
			version: 1,
			page: value.page,
			provider: /^[a-z0-9][a-z0-9_-]{0,31}$/i.test(
				str(value.provider, 32)
			)
				? value.provider
				: '',
			repository: str(value.repository, 512),
			credentialId: /^[A-Za-z0-9_-]{0,64}$/.test(
				str(value.credentialId, 64)
			)
				? value.credentialId
				: '',
			branch: str(value.branch, 191),
			subdirectory: str(value.subdirectory, 255),
			deploymentPolicy: ['manual', 'automatic', 'disabled'].includes(
				value.deploymentPolicy
			)
				? value.deploymentPolicy
				: '',
			focusField:
				value.focusField === 'credential' ? 'credential' : 'repository',
			retryLookup: value.retryLookup === true,
		};
	}

	function hasUnsafeControlChar(value) {
		for (let index = 0; index < value.length; index += 1) {
			const code = value.charCodeAt(index);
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
				segment === '' ||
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

	function applyAutoFilledBranch(
		branchInput,
		defaultBranch,
		autoFilledInput
	) {
		if (!branchInput) {
			return false;
		}
		const wasAuto = isBranchAutoFilled(branchInput, autoFilledInput);
		if (branchInput.value.trim() !== '' && !wasAuto) {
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

	function markBranchManuallyEdited(branchInput, autoFilledInput) {
		if (branchInput?.dataset) {
			branchInput.dataset.ranBoosterAutoBranch = '';
		}
		if (autoFilledInput) {
			autoFilledInput.value = '';
		}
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
		const ids = (control.getAttribute?.('aria-describedby') || '')
			.split(/\s+/)
			.filter((token) => token && token !== id);
		if (present) {
			ids[prepend ? 'unshift' : 'push'](id);
		}
		if (ids.length) {
			control.setAttribute?.('aria-describedby', ids.join(' '));
		} else {
			control.removeAttribute?.('aria-describedby');
		}
	}

	function setFieldValidityError(
		control,
		errorEl,
		renderContent,
		moveFocus,
		customValidityMessage
	) {
		if (!control || !errorEl) {
			return;
		}
		const targetSpan = errorEl.querySelector?.('span');
		if (targetSpan) {
			targetSpan.replaceChildren();
			renderContent(targetSpan);
		}
		errorEl.hidden = false;
		control.setAttribute?.('aria-invalid', 'true');
		if (
			typeof customValidityMessage === 'string' &&
			customValidityMessage !== '' &&
			typeof control.setCustomValidity === 'function'
		) {
			control.setCustomValidity(customValidityMessage);
		}
		updateDescribedBy(control, errorEl.id, true, true);
		if (moveFocus && typeof moveFocus.focus === 'function') {
			moveFocus.focus();
		} else if (moveFocus === true && typeof control.focus === 'function') {
			control.focus();
		}
	}

	function clearFieldValidityError(control, errorEl) {
		if (errorEl) {
			errorEl.querySelector?.('span')?.replaceChildren();
			errorEl.hidden = true;
		}
		if (control) {
			control.removeAttribute?.('aria-invalid');
			control.setCustomValidity?.('');
			updateDescribedBy(control, errorEl?.id, false);
		}
	}

	function ensureFieldErrorElement(control, errorId, fieldKey) {
		const doc = control?.ownerDocument || document;
		const existing =
			doc.getElementById?.(errorId) ||
			control
				?.closest?.('.ran-booster-settings-field, td')
				?.querySelector?.(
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
		const container =
			control?.closest?.('.ran-booster-settings-field, td') ||
			control?.parentElement;
		const helpEl =
			(control?.id && doc.getElementById?.(control.id + '-help')) ||
			container?.querySelector?.('p.description') ||
			null;
		if (helpEl?.parentElement) {
			helpEl.parentElement.insertBefore(p, helpEl);
		} else {
			container?.appendChild(p);
		}
		return p;
	}

	function openDisclosureHost(host) {
		if (!host || window.ranBoosterDisclosure?.setOpen?.(host, true)) {
			return;
		}
		const trigger = host.querySelector?.(
			'[role="button"], [aria-expanded]'
		);
		if (trigger?.getAttribute?.('aria-expanded') === 'false') {
			trigger.click?.();
			return;
		}
		const details = host.querySelector?.('details');
		if (!trigger && details && !details.open) {
			details.open = true;
		}
	}

	function revealPackageFieldDisclosure(control) {
		openDisclosureHost(
			control?.closest?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"], [data-ran-booster-ui-disclosure="package-branch-advanced"]'
			)
		);
	}

	function syncPackageErrorSummary(form, errors) {
		if (!form) {
			return;
		}
		const summaryId = 'ran-booster-package-error-summary';
		const doc = form.ownerDocument || document;
		let summary =
			form.querySelector?.('[data-ran-booster-package-error-summary]') ||
			doc.getElementById?.(summaryId) ||
			null;
		if (!errors || errors.length <= 1) {
			if (summary) {
				summary.hidden = true;
				window.ranBoosterNotice?.clearFieldErrorSummary?.(summary);
			}
			if (form.getAttribute?.('aria-describedby') === summaryId) {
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
			summary.querySelector?.('[data-ran-booster-ui-notice-content]') ||
			summary;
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
		if (!form) {
			return false;
		}
		const releaseChoice = form.querySelector?.(
			'[data-ran-booster-source-choice="release_asset"]'
		);
		if (
			releaseChoice?.checked === true ||
			releaseChoice?.getAttribute?.('aria-pressed') === 'true'
		) {
			return true;
		}
		return Boolean(
			form.querySelector?.('[data-ran-booster-source-pane="branch"]')
				?.hidden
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
			(control?.getAttribute?.('form')
				? doc.getElementById?.(control.getAttribute('form'))
				: null);
		const errorEl =
			knownErrorEl ||
			doc.getElementById?.(errorId) ||
			control
				?.closest?.('.ran-booster-settings-field, td')
				?.querySelector?.(
					`[data-ran-booster-field-error="${fieldKey}"]`
				) ||
			form?.querySelector?.(
				`[data-ran-booster-field-error="${fieldKey}"]`
			) ||
			null;
		clearFieldValidityError(control, errorEl);
		if (!form) {
			return;
		}
		const summary =
			form.querySelector?.('[data-ran-booster-package-error-summary]') ||
			doc.getElementById?.('ran-booster-package-error-summary') ||
			null;
		const remainingSummary =
			summary && control?.id
				? (window.ranBoosterNotice?.pruneFieldErrorSummary?.(
						summary,
						control.id
					) ?? 0)
				: 0;
		const remainingVisible = Array.from(
			doc.querySelectorAll?.('[data-ran-booster-field-error]') || []
		).filter((node) => !node.hidden).length;
		if (remainingVisible <= 1 || remainingSummary <= 1) {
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
			form.getAttribute?.('data-ran-booster-package-create') === '1';
		const validateBranchSourceFields =
			!isCreate || !isCreateReleaseSourceSelected(form);
		const repositoryInput = isCreate
			? findFormControl(form, '.ran-booster-repository-input')
			: null;
		const branchInput =
			findFormControl(form, '.ran-booster-branch-input') ||
			doc.getElementById?.('ran-booster-repository-branch') ||
			null;
		const subdirectoryInput =
			findFormControl(
				form,
				'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
			) ||
			doc.getElementById?.('ran-booster-repository-subdirectory') ||
			null;
		const errors = [];

		if (
			repositoryInput &&
			!repositoryInput.readOnly &&
			!repositoryInput.disabled
		) {
			clearFieldValidityError(
				repositoryInput,
				doc.getElementById?.('ran-booster-repository-name-error')
			);
			if (!isValidRepositorySubmitFormat(repositoryInput.value)) {
				errors.push({
					control: repositoryInput,
					errorId: 'ran-booster-repository-name-error',
					fieldKey: 'repository',
					message: __(
						'Enter a repository in owner/repo format.',
						'ran-booster'
					),
				});
			}
		}

		if (branchInput && !branchInput.disabled) {
			clearFieldValidityError(
				branchInput,
				doc.getElementById?.('ran-booster-repository-branch-error')
			);
			const branchPaneHidden = Boolean(
				branchInput.closest?.('[data-ran-booster-source-pane="branch"]')
					?.hidden
			);
			const trimmedBranch = (branchInput.value || '').trim();
			const savedBranch = (
				doc
					.querySelector?.('[data-ran-booster-branch-change-preview]')
					?.getAttribute?.('data-ran-booster-saved-branch') || ''
			).trim();
			if (
				validateBranchSourceFields &&
				!branchPaneHidden &&
				trimmedBranch !== '' &&
				(isCreate || trimmedBranch !== savedBranch) &&
				!isValidBranchName(trimmedBranch)
			) {
				errors.push({
					control: branchInput,
					errorId: 'ran-booster-repository-branch-error',
					fieldKey: 'branch',
					message: __('Enter a valid branch name.', 'ran-booster'),
				});
			}
		}

		if (subdirectoryInput && !subdirectoryInput.disabled) {
			clearFieldValidityError(
				subdirectoryInput,
				doc.getElementById?.(
					'ran-booster-repository-subdirectory-error'
				)
			);
			const branchPaneHidden = Boolean(
				subdirectoryInput.closest?.(
					'[data-ran-booster-source-pane="branch"]'
				)?.hidden
			);
			if (
				validateBranchSourceFields &&
				!branchPaneHidden &&
				!isValidSubdirectory(subdirectoryInput.value)
			) {
				errors.push({
					control: subdirectoryInput,
					errorId: 'ran-booster-repository-subdirectory-error',
					fieldKey: 'subdirectory',
					message: __(
						'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.',
						'ran-booster'
					),
				});
			}
		}

		if (errors.length === 0) {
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
			const errorEl = ensureFieldErrorElement(
				entry.control,
				entry.errorId,
				entry.fieldKey
			);
			setFieldValidityError(
				entry.control,
				errorEl,
				(container) => {
					container.textContent = entry.message;
				},
				index === 0,
				entry.message
			);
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
		const subSelector =
			'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]';
		const subInput =
			findFormControl(form, subSelector) ||
			doc?.querySelector?.(subSelector) ||
			null;
		const savedBranch = (
			preview.getAttribute('data-ran-booster-saved-branch') || ''
		).trim();
		const savedSub = normalizePreviewSubdirectory(
			preview.getAttribute('data-ran-booster-saved-subdirectory') || ''
		);
		const summary = preview.querySelector(
			'[data-ran-booster-branch-change-summary]'
		);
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
		const switchActions = container?.querySelector?.(
			'[data-ran-booster-branch-switch-actions]'
		);
		const switchTrigger = container?.querySelector?.(
			'[data-ran-booster-branch-switch-trigger]'
		);
		const switchConfirm = container?.querySelector?.(
			'[data-ran-booster-branch-switch-confirm]'
		);
		const switchError = container?.querySelector?.(
			'[data-ran-booster-branch-switch-error]'
		);
		const previousVisible = !preview.hidden;
		const previousSummary = summary?.textContent || '';
		if (!branchChanged && !subChanged) {
			preview.hidden = true;
			if (summary) {
				summary.textContent = '';
			}
			warnings.forEach((w) => {
				w.hidden = true;
			});
			subWarnings.forEach((w) => {
				w.hidden = true;
			});
			if (switchActions) {
				switchActions.hidden = true;
			}
			if (switchError) {
				switchError.hidden = true;
			}
			syncBranchChangeSaveButton(saveButton, false);
			return;
		}
		openDisclosureHost(
			input.closest?.(
				'[data-ran-booster-ui-disclosure="package-branch-settings"]'
			)
		);
		let nextSummary;
		if (branchChanged) {
			const blockedReason = branchChangeBlockedReason(preview, form, doc);
			nextSummary = branchChangePreviewSummary(
				nextBranch,
				savedBranch,
				(
					preview.getAttribute('data-ran-booster-deployed-commit') ||
					''
				).trim(),
				blockedReason
			);
			warnings.forEach((w) => {
				w.hidden = blockedReason !== null;
			});
			subWarnings.forEach((w) => {
				w.hidden = true;
			});
			if (switchActions) {
				switchActions.hidden = Boolean(switchConfirm);
			}
			if (switchTrigger) {
				switchTrigger.disabled = blockedReason !== null;
			}
			syncBranchChangeSaveButton(saveButton, blockedReason === null);
		} else {
			if (switchActions) {
				switchActions.hidden = true;
			}
			if (switchError) {
				switchError.hidden = true;
			}
			nextSummary = subdirectoryChangePreviewSummary(nextSub);
			warnings.forEach((w) => {
				w.hidden = true;
			});
			subWarnings.forEach((w) => {
				w.hidden = false;
			});
			syncBranchChangeSaveButton(saveButton, false);
		}
		if (summary) {
			summary.textContent = nextSummary;
		}
		preview.hidden = false;
		if (
			nextSummary &&
			(!previousVisible || nextSummary !== previousSummary)
		) {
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
			(entry) =>
				repositoryId !== '' &&
				entry.provider === repository.provider &&
				String(entry.repository_id) === repositoryId &&
				String(entry.subdirectory || '') === folder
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
		const installedMatches = (Array.isArray(choices) ? choices : []).filter(
			(choice) =>
				locator !== '' &&
				choice.provider === repository.provider &&
				String(choice.repository).toLowerCase() === locator
		);
		return installedMatches.length === 1
			? { kind: 'installed', identifier: installedMatches[0].identifier }
			: null;
	}

	// Build the canonical server-rendered Connect pivot URL for ?connect=<slug>.
	function buildConnectPivotUrl(
		currentHref,
		connectValue,
		{ lockedRepo = '', provider = '', repository = '' } = {}
	) {
		const url = new URL(currentHref);
		for (const param of [
			'connect',
			'repository',
			'provider',
			'subdirectory',
		]) {
			url.searchParams.delete(param);
		}
		if (connectValue) {
			url.searchParams.set('connect', connectValue);
		}
		if (!lockedRepo) {
			const trimmedRepo = String(repository || '').trim();
			if (trimmedRepo) {
				url.searchParams.set('repository', trimmedRepo);
			}
			if (provider) {
				url.searchParams.set('provider', provider);
			}
		}
		return url.toString();
	}

	// Parse an HTML response in an inert document to verify it carries the expected
	// Connect pivot swap target and #ran-booster-package-create-region form container.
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
			const targetEl = frag.querySelector(`#${targetId}`);
			return Boolean(targetEl?.querySelector(`#${CREATE_REGION_ID}`));
		}
		const hasRegion = new RegExp(
			`<[a-z][\\w:-]*\\b[^>]*\\bid=(["'])${CREATE_REGION_ID}\\1`,
			'i'
		).test(html);
		if (!targetId || targetId === CREATE_REGION_ID) {
			return hasRegion;
		}
		return (
			hasRegion &&
			new RegExp(
				`<[a-z][\\w:-]*\\b[^>]*\\bid=(["'])${targetId}\\1`,
				'i'
			).test(html)
		);
	}

	// Snapshot manually entered source settings before a Connect pivot swaps the form.
	function capturePivotFormState(form) {
		const branchInput = form?.querySelector?.(
			'.ran-booster-branch-input, [name="ran_booster[branch]"]'
		);
		const autoFilledInput = form?.querySelector?.(
			'.ran-booster-branch-auto-filled-input'
		);
		const subdirectoryInput = form?.querySelector?.(
			'.ran-booster-subdirectory-input, [name="ran_booster[subdirectory]"]'
		);
		const credentialSelect = form?.querySelector?.(
			'select.ran-booster-credential-input, select[name="ran_booster[credential_id]"]'
		);
		const credentialRadio = form?.querySelector?.(
			'input[type="radio"][name="ran_booster[credential_id]"]:checked'
		);
		const credentialInput =
			credentialSelect ||
			credentialRadio ||
			form?.querySelector?.(
				'.ran-booster-credential-input, [name="ran_booster[credential_id]"]'
			);
		const pressedSource =
			(
				form?.querySelector?.(
					'[data-ran-booster-source-choice]:checked'
				) ||
				form?.querySelector?.(
					'[data-ran-booster-source-choice][aria-pressed="true"]'
				)
			)?.getAttribute?.('data-ran-booster-source-choice') || '';
		const branch = String(branchInput?.value || '').trim();
		const autoFilled = String(autoFilledInput?.value || '').trim();
		return {
			branch: branch && branch !== autoFilled ? branch : '',
			subdirectory: String(subdirectoryInput?.value || '').trim(),
			credential: String(credentialInput?.value || '').trim(),
			sourceChoice: pressedSource,
		};
	}

	// Reapply captured source settings onto the swapped Create/Connect form.
	function restorePivotFormState(nextForm, captured) {
		if (!nextForm || !captured) {
			return;
		}
		const notify = (el, eventType) => {
			el?.dispatchEvent?.(new Event(eventType, { bubbles: true }));
		};
		if (captured.credential) {
			const credSelect = nextForm.querySelector?.(
				'select.ran-booster-credential-input, select[name="ran_booster[credential_id]"]'
			);
			if (credSelect && !credSelect.disabled) {
				const options = Array.from(
					credSelect.options || credSelect.children || []
				);
				const matchOpt = options.find(
					(opt) =>
						opt.value === captured.credential &&
						!opt.disabled &&
						!opt.hidden
				);
				if (matchOpt) {
					credSelect.value = captured.credential;
					notify(credSelect, 'change');
				}
			} else {
				const radios = Array.from(
					nextForm.querySelectorAll?.(
						'input[type="radio"][name="ran_booster[credential_id]"]'
					) || []
				);
				const matchRadio = radios.find(
					(radio) =>
						radio.value === captured.credential && !radio.disabled
				);
				if (matchRadio) {
					matchRadio.checked = true;
					notify(matchRadio, 'change');
				}
			}
		}
		if (captured.branch) {
			const nextBranch = nextForm.querySelector?.(
				'.ran-booster-branch-input, [name="ran_booster[branch]"]'
			);
			if (nextBranch && !nextBranch.disabled && !nextBranch.value) {
				nextBranch.value = captured.branch;
				const nextAutoFilled = nextForm.querySelector?.(
					'.ran-booster-branch-auto-filled-input'
				);
				if (nextAutoFilled) {
					nextAutoFilled.value = '';
				}
				notify(nextBranch, 'input');
				notify(nextBranch, 'change');
			}
		}
		if (captured.subdirectory) {
			const nextSubdir = nextForm.querySelector?.(
				'.ran-booster-subdirectory-input, [name="ran_booster[subdirectory]"]'
			);
			if (nextSubdir && !nextSubdir.disabled && !nextSubdir.value) {
				nextSubdir.value = captured.subdirectory;
				notify(nextSubdir, 'input');
				notify(nextSubdir, 'change');
			}
		}
		if (captured.sourceChoice) {
			const choiceBtn = nextForm.querySelector?.(
				`[data-ran-booster-source-choice="${captured.sourceChoice}"]`
			);
			if (
				choiceBtn &&
				!choiceBtn.disabled &&
				choiceBtn.getAttribute?.('aria-disabled') !== 'true' &&
				choiceBtn.checked !== true &&
				choiceBtn.getAttribute?.('aria-pressed') !== 'true'
			) {
				choiceBtn.click?.();
			}
		}
	}

	let connectPivotSeq = 0;

	// Compromise C6 Alt A: server-rendered HTMX Connect pivot + Branch Connect consent dialogs.
	function initConnectSelect(form, signal, deps) {
		const select = form.querySelector('[data-ran-booster-connect-select]');
		const wrapper = form.querySelector('[data-ran-booster-connect]');
		if (!select || !wrapper) {
			return;
		}
		const doc = form.ownerDocument || document;
		const activeConnectValue = select.value;
		const type = wrapper.getAttribute('data-ran-booster-connect-type');
		let managed = [];
		try {
			managed = JSON.parse(
				wrapper.getAttribute('data-ran-booster-connect-managed') || '[]'
			);
		} catch {
			managed = [];
		}
		const suggest = form.querySelector(
			'[data-ran-booster-connect-suggest]'
		);
		const confirm = form.querySelector(
			'[data-ran-booster-connect-confirm]'
		);
		const confirmReplace = form.querySelector(
			'[data-ran-booster-connect-confirm-replace]'
		);
		const primary = form.querySelector(
			'[data-ran-booster-install-submit="primary"]'
		);
		const another = form.querySelector(
			'[data-ran-booster-install-submit="another"]'
		);
		const repositoryInput = form.querySelector(
			'.ran-booster-repository-input'
		);
		const providerInput = form.querySelector('.ran-booster-provider-input');
		const branchInput = form.querySelector(
			'.ran-booster-branch-input, [name="ran_booster[branch]"]'
		);
		const subdirectoryInput = form.querySelector(
			'.ran-booster-subdirectory-input, [name="ran_booster[subdirectory]"]'
		);
		const lookupButton = form.querySelector(
			'[data-ran-booster-repository-lookup]'
		);

		let confirmedSubmitInFlight = false;
		let dialogRuntimeFailed = false;
		let lastFoundContext = null;
		let activeManagedMatchKey = '';
		const currentOption = () => select.selectedOptions?.[0] || null;
		const isReleasesSelected = () => {
			const choice = form.querySelector(
				'[data-ran-booster-source-choice="release_asset"]'
			);
			return Boolean(
				choice &&
				(choice.checked === true ||
					choice.getAttribute('aria-pressed') === 'true')
			);
		};
		const hasReplaceDialog = () =>
			!dialogRuntimeFailed &&
			typeof window.ranBoosterOpenDialog?.consent === 'function';
		const olderBlock = () =>
			confirm?.querySelector('[data-ran-booster-connect-older]') || null;

		const syncInlineConfirm = () => {
			const mode = connectMode(currentOption());
			const branchReplace = mode === 'replace' && !isReleasesSelected();
			const olderActive = Boolean(olderBlock());
			const replaceLabel = confirmReplace?.closest?.('label') || null;
			if (hasReplaceDialog()) {
				const showOlder = branchReplace && olderActive;
				if (confirm) {
					confirm.hidden = !showOlder;
				}
				if (replaceLabel) {
					replaceLabel.hidden = showOlder;
				}
				if (confirmReplace) {
					confirmReplace.required = false;
					confirmReplace.checked =
						showOlder || confirmedSubmitInFlight;
				}
				return;
			}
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

		// Swap the server-rendered Create/Connect page over real HTMX (targeting
		// #wpbody-content so Package Admin, page heading, and create-release workflows
		// rebind together) while validating the response and preserving user inputs.
		const pivotConnect = async (
			nextConnect,
			{ lockedRepo = '', autoPivotName = '' } = {}
		) => {
			const pivotUrl = buildConnectPivotUrl(
				window.location.href,
				nextConnect,
				{
					lockedRepo,
					provider: providerInput?.value || '',
					repository: repositoryInput?.value || '',
				}
			);
			const wpbody = doc.getElementById?.('wpbody-content') || null;
			const region = doc.getElementById?.(CREATE_REGION_ID) || null;
			const swapTarget = wpbody || region;
			const swapTargetId = wpbody ? 'wpbody-content' : CREATE_REGION_ID;
			if (typeof window.htmx?.ajax !== 'function' || !swapTarget) {
				window.location?.assign?.(pivotUrl);
				return false;
			}
			const seq = ++connectPivotSeq;
			const repoAtStart = repositoryInput?.value || '';
			let capturedSource = null;
			let pendingRepo = null;
			let pendingLookup = false;
			let pendingFocusId = '';
			let sawBeforeSwap = false;
			let responseStatus = 0;
			let swapAllowed = false;
			let requestFailed = false;
			const onInput = () => {
				if (repositoryInput && repositoryInput.value !== repoAtStart) {
					pendingRepo = repositoryInput.value;
					pendingFocusId = repositoryInput.id || '';
				}
			};
			const onLookupClick = () => {
				pendingLookup = true;
			};
			const onFocusIn = (e) => {
				if (e.target?.id) {
					pendingFocusId = e.target.id;
				}
			};
			const onBeforeSwap = (event) => {
				sawBeforeSwap = true;
				responseStatus = Number(event.detail?.xhr?.status || 0);
				const okStatus = responseStatus >= 200 && responseStatus < 300;
				const allow =
					okStatus &&
					hasPivotMarkup(
						String(event.detail?.serverResponse || ''),
						doc,
						swapTargetId
					);
				event.detail.shouldSwap = allow;
				event.detail.isError = !allow;
				swapAllowed = allow;
			};
			repositoryInput?.addEventListener('input', onInput);
			lookupButton?.addEventListener('click', onLookupClick);
			form.addEventListener('focusin', onFocusIn);
			swapTarget.addEventListener?.('htmx:beforeSwap', onBeforeSwap);
			try {
				capturedSource = capturePivotFormState(form);
				await window.htmx.ajax('GET', pivotUrl, {
					target: `#${swapTargetId}`,
					select: `#${swapTargetId}`,
					swap: 'outerHTML show:none',
				});
			} catch {
				requestFailed = true;
			} finally {
				repositoryInput?.removeEventListener?.('input', onInput);
				lookupButton?.removeEventListener?.('click', onLookupClick);
				form.removeEventListener?.('focusin', onFocusIn);
				swapTarget.removeEventListener?.(
					'htmx:beforeSwap',
					onBeforeSwap
				);
			}
			if (seq !== connectPivotSeq) {
				return false;
			}
			const nextForm = doc.querySelector?.(
				'[data-ran-booster-package-create]'
			);
			const swapped =
				swapAllowed &&
				!requestFailed &&
				Boolean(nextForm) &&
				nextForm !== form;
			if (!swapped) {
				if (
					sawBeforeSwap &&
					responseStatus >= 200 &&
					responseStatus < 400
				) {
					// Likely a WordPress session-expiry redirect (e.g. 200 wp-login.php):
					// navigate cleanly instead of leaving a dead form or corrupting history.
					window.location?.assign?.(pivotUrl);
					return false;
				}
				select.value = activeConnectValue;
				const errMsg = __(
					'Could not switch package mode. Please try again.',
					'ran-booster'
				);
				const status = form.querySelector?.(
					'[data-ran-booster-repository-lookup-status]'
				);
				if (status) {
					status.hidden = false;
					setDomContent(
						status,
						null,
						errMsg,
						'ran-booster-repository-lookup__error'
					);
				}
				window.ranBoosterAnnounce?.(errMsg, 'assertive', status);
				select.focus?.();
				return false;
			}
			window.history?.replaceState?.(window.history.state, '', pivotUrl);
			const nextSelect = nextForm.querySelector(
				'[data-ran-booster-connect-select]'
			);
			const nextRepo = nextForm.querySelector(
				'.ran-booster-repository-input'
			);
			const wpOrg = nextForm.querySelector(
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
				nextRepo?.getAttribute?.(
					'data-ran-booster-update-uri-locked'
				) === '1';
			if (pendingRepo !== null && nextRepo && !isLocked) {
				nextRepo.value = pendingRepo;
			}
			restorePivotFormState(nextForm, capturedSource);
			const shouldLookup = Boolean(
				pendingLookup ||
				(isLocked && nextRepo?.value?.trim()) ||
				(autoPivotName && nextRepo?.value?.trim())
			);
			if (shouldLookup && capturedSource.sourceChoice) {
				const desiredChoice = capturedSource.sourceChoice;
				const onFound = (event) => {
					if (!event.detail?.found) {
						return;
					}
					nextForm.removeEventListener(
						'ran-booster:repository-context-changed',
						onFound
					);
					const choiceBtn = nextForm.querySelector?.(
						`[data-ran-booster-source-choice="${desiredChoice}"]`
					);
					if (
						choiceBtn &&
						!choiceBtn.disabled &&
						choiceBtn.getAttribute?.('aria-disabled') !== 'true' &&
						choiceBtn.checked !== true &&
						choiceBtn.getAttribute?.('aria-pressed') !== 'true'
					) {
						choiceBtn.click?.();
					}
				};
				nextForm.addEventListener(
					'ran-booster:repository-context-changed',
					onFound
				);
			}
			if (shouldLookup) {
				deps.lookup(nextForm);
			}
			if (autoPivotName) {
				const status = nextForm.querySelector(
					'[data-ran-booster-repository-lookup-status]'
				);
				const msg = sprintf(
					/* translators: %s: installed plugin or theme name. */
					__(
						'%s is already on this site. Continuing will connect the installed copy instead of installing a new one.',
						'ran-booster'
					),
					autoPivotName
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
			const focusEl =
				(pendingFocusId && doc.getElementById?.(pendingFocusId)) ||
				nextSelect;
			focusEl?.focus?.();
			return true;
		};

		select.addEventListener(
			'change',
			() => {
				const opt = currentOption();
				pivotConnect(select.value, {
					lockedRepo: opt?.getAttribute?.('data-repository') || '',
				});
			},
			{ signal }
		);

		suggest?.addEventListener(
			'click',
			() => {
				const suggestedProvider =
					suggest.getAttribute('data-provider') || '';
				const suggestedRepo =
					suggest.getAttribute('data-repository') || '';
				if (
					providerInput &&
					suggestedProvider &&
					providerInput.value !== suggestedProvider
				) {
					providerInput.value = suggestedProvider;
					providerInput.dispatchEvent(
						new Event('change', { bubbles: true })
					);
				}
				if (repositoryInput) {
					repositoryInput.value = suggestedRepo;
					repositoryInput.dispatchEvent(
						new Event('input', { bubbles: true })
					);
				}
				deps.lookup(form);
				repositoryInput?.focus?.();
			},
			{ signal }
		);

		const selectedProviderLabel = () => {
			const opt =
				providerInput?.selectedOptions?.[0] ||
				providerInput?.options?.[providerInput.selectedIndex] ||
				null;
			return (
				(
					opt?.getAttribute?.('data-label') ||
					opt?.textContent ||
					''
				).trim() || __('the Git provider', 'ran-booster')
			);
		};

		const openConnectConsentDialog = (event, trigger) => {
			if (
				event.defaultPrevented ||
				isReleasesSelected() ||
				primary?.disabled ||
				confirm?.disabled ||
				confirmedSubmitInFlight ||
				!hasReplaceDialog()
			) {
				return false;
			}
			const opt = currentOption();
			const mode = connectMode(opt);
			const isWorking = mode === 'working';
			const isReplace =
				mode === 'replace' &&
				Boolean(confirmReplace) &&
				!confirmReplace.checked &&
				!olderBlock();
			if (!isWorking && !isReplace) {
				return false;
			}
			if (typeof deps.validate === 'function' && !deps.validate(form)) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				return true;
			}
			const name = (opt.textContent || '').trim();
			const isTheme = type === 'theme';
			const providerLabel = selectedProviderLabel();
			const branchName = (branchInput?.value || '').trim();
			const targetTitle = branchName
				? sprintf(
						/* translators: %s: repository branch name. */
						__('Branch %s', 'ran-booster'),
						branchName
					)
				: __('Default branch', 'ran-booster');
			const focusTarget = primary || trigger;
			const submitConfirmed = () => {
				if (
					!form.isConnected ||
					isReleasesSelected() ||
					primary?.disabled ||
					(typeof deps.validate === 'function' &&
						!deps.validate(form))
				) {
					return;
				}
				let submitAllowed = false;
				const onSubmitCheck = (submitEvent) => {
					if (submitEvent.target && submitEvent.target !== form) {
						return;
					}
					submitAllowed = !submitEvent.defaultPrevented;
				};
				if (isReplace && confirmReplace) {
					form.addEventListener('submit', onSubmitCheck);
					if (doc && doc !== form) {
						doc.addEventListener?.('submit', onSubmitCheck);
					}
				}
				confirmedSubmitInFlight = true;
				if (isReplace && confirmReplace) {
					confirmReplace.checked = true;
				}
				try {
					if (typeof form.requestSubmit === 'function') {
						form.requestSubmit(
							primary && !primary.disabled ? primary : undefined
						);
					} else {
						submitAllowed = true;
						form.submit?.();
					}
				} finally {
					form.removeEventListener?.('submit', onSubmitCheck);
					if (doc && doc !== form) {
						doc.removeEventListener?.('submit', onSubmitCheck);
					}
					confirmedSubmitInFlight = false;
					if (isReplace && confirmReplace && !submitAllowed) {
						confirmReplace.checked = false;
					}
				}
			};
			const marker = opt.getAttribute('data-working-copy') || '.git';
			const defaultReplaceBody = isTheme
				? sprintf(
						/* translators: %s: Git provider label. */
						__(
							'When connecting an already installed theme, Booster downloads and replaces its files from %s (default branch). Any file changes you have made locally will be lost.',
							'ran-booster'
						),
						providerLabel
					)
				: sprintf(
						/* translators: %s: Git provider label. */
						__(
							'When connecting an already installed plugin, Booster downloads and replaces its files from %s (default branch). Any file changes you have made locally will be lost.',
							'ran-booster'
						),
						providerLabel
					);
			const replaceBody =
				form
					.querySelector?.('#ran-booster-connect-replace-help')
					?.textContent?.trim() || defaultReplaceBody;
			const dialogBase = {
				form,
				document: doc,
				hostAttribute: 'data-ran-booster-connect-branch-dialog-host',
				className: 'ran-booster-connect-branch-confirmation-dialog',
				cancelLabel: __('Cancel', 'ran-booster'),
				confirmAttribute: 'data-ran-booster-connect-branch-confirm',
				onConfirm: submitConfirmed,
			};
			const handle = window.ranBoosterOpenDialog.consent(
				focusTarget || form,
				isWorking
					? {
							...dialogBase,
							headerTone: 'sage',
							title: sprintf(
								/* translators: %s: plugin or theme name. */
								__(
									'Connect %s without changing files?',
									'ran-booster'
								),
								name
							),
							summaryText: sprintf(
								/* translators: 1: plugin or theme, 2: version-control folder such as .git. */
								__(
									'This %1$s is a working copy (%2$s). Booster will connect it without changing its files, with Updates set to Disabled.',
									'ran-booster'
								),
								isTheme
									? __('theme', 'ran-booster')
									: __('plugin', 'ran-booster'),
								marker
							),
							transition: {
								tone: 'sage',
								currentIcon: isTheme ? 'site-frame' : 'blocks',
								currentLabel: __('Current', 'ran-booster'),
								currentTitle: name,
								currentMeta: sprintf(
									/* translators: %s: version-control folder such as .git. */
									__('Working copy (%s)', 'ran-booster'),
									marker
								),
								connector: 'lock',
								targetIcon: 'repo',
								targetLabel: __('After', 'ran-booster'),
								targetTitle,
								targetMeta: sprintf(
									/* translators: %s: Git provider label. */
									__('%s · Updates: Disabled', 'ran-booster'),
									providerLabel
								),
							},
							consents: [],
							confirmLabel: isTheme
								? __('Connect theme', 'ran-booster')
								: __('Connect plugin', 'ran-booster'),
							onCancel: () => focusTarget?.focus?.(),
						}
					: {
							...dialogBase,
							headerTone: 'mist',
							title: isTheme
								? __('Connect installed theme', 'ran-booster')
								: __('Connect installed plugin', 'ran-booster'),
							description: sprintf(
								/* translators: %s: plugin or theme name. */
								__('Replace the files of %s?', 'ran-booster'),
								name
							),
							summaryText: replaceBody,
							transition: {
								tone: 'mist',
								currentIcon: isTheme ? 'site-frame' : 'blocks',
								currentLabel: __('Current', 'ran-booster'),
								currentTitle: name,
								currentMeta: isTheme
									? __('Installed theme', 'ran-booster')
									: __('Installed plugin', 'ran-booster'),
								connector: 'arrow',
								targetIcon: 'repo',
								targetLabel: __('After', 'ran-booster'),
								targetTitle,
								targetMeta: providerLabel,
							},
							consents: [
								{
									attribute:
										'data-ran-booster-connect-branch-consent',
									value: 'replace',
									label: __(
										'I understand this will replace the installed files.',
										'ran-booster'
									),
								},
							],
							confirmLabel: __(
								'Replace files and connect',
								'ran-booster'
							),
							onCancel() {
								if (confirmReplace) {
									confirmReplace.checked = false;
								}
								focusTarget?.focus?.();
							},
						}
			);
			event.preventDefault();
			event.stopImmediatePropagation?.();
			if (!handle && isReplace) {
				dialogRuntimeFailed = true;
				syncInlineConfirm();
				confirmReplace?.focus?.();
			}
			return true;
		};

		const nonReplaceSubmitterSelector =
			'[formnovalidate], [data-ran-booster-repository-lookup], [name="ran_booster[select_repository]"], [data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[select_branch]"], [name="ran_booster[cancel_branch_switch]"], [name="ran_booster[install_another]"], [data-ran-booster-install-submit="another"]';

		primary?.addEventListener(
			'click',
			(event) => openConnectConsentDialog(event, primary),
			{ signal, capture: true }
		);
		form.addEventListener(
			'submit',
			(event) => {
				if (
					event.submitter?.formNoValidate ||
					event.submitter?.matches?.(nonReplaceSubmitterSelector)
				) {
					return;
				}
				if (
					form.getAttribute?.('data-ran-booster-managed-match') ===
					'1'
				) {
					event.preventDefault();
					event.stopImmediatePropagation?.();
					return;
				}
				openConnectConsentDialog(event, event.submitter || primary);
			},
			{ signal }
		);
		form.addEventListener(
			'ran-booster:package-source-changed',
			syncInlineConfirm,
			{ signal }
		);

		const openSubfolderField = () => {
			if (isReleasesSelected()) {
				form.querySelector?.(
					'[data-ran-booster-source-choice="branch"]'
				)?.click?.();
			}
			openDisclosureHost(
				subdirectoryInput?.closest?.(
					'[data-ran-booster-ui-disclosure]'
				) ||
					form.querySelector?.(
						'[data-ran-booster-ui-disclosure="package-branch-advanced"]'
					)
			);
			subdirectoryInput?.focus?.();
			window.ranBoosterAnnounce?.(
				__(
					'Advanced: branch and subdirectory opened. Enter a repository subdirectory to install another package from this repository.',
					'ran-booster'
				),
				'polite'
			);
		};

		const clearManagedMatch = () => {
			activeManagedMatchKey = '';
			const hadManaged =
				form.getAttribute?.('data-ran-booster-managed-match') === '1';
			form.removeAttribute?.('data-ran-booster-managed-match');
			form.querySelectorAll?.(
				'[data-ran-booster-managed-match-link], .ran-booster-repository-lookup__match'
			)?.forEach((node) => node.remove());
			if (!hadManaged) {
				return;
			}
			const canEnable =
				form.getAttribute?.('data-ran-booster-repository-found') ===
					'1' &&
				form.getAttribute?.(
					'data-ran-booster-package-mutation-available'
				) !== '0';
			if (primary) {
				primary.hidden = false;
				primary.disabled = !canEnable;
			}
			if (another) {
				another.hidden = select.value !== '';
				another.disabled = !canEnable;
			}
		};

		const renderManagedMatch = (match) => {
			const key = `${match.name}\0${match.url}`;
			if (activeManagedMatchKey === key) {
				return;
			}
			activeManagedMatchKey = key;
			form.setAttribute?.('data-ran-booster-managed-match', '1');
			if (primary) {
				primary.disabled = true;
				primary.hidden = true;
			}
			if (another) {
				another.disabled = true;
				another.hidden = true;
			}
			const actionsContainer =
				primary?.parentNode ||
				form.querySelector?.('.ran-booster-package-install-actions');
			if (actionsContainer) {
				const manageLink = doc.createElement('a');
				manageLink.className =
					'ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid';
				manageLink.setAttribute(
					'data-ran-booster-managed-match-link',
					''
				);
				manageLink.href = match.url;
				manageLink.textContent = sprintf(
					/* translators: %s: plugin or theme name. */
					_x('Manage %s', 'package name', 'ran-booster'),
					match.name
				);
				if (
					primary &&
					primary.parentNode === actionsContainer &&
					typeof actionsContainer.insertBefore === 'function'
				) {
					actionsContainer.insertBefore(manageLink, primary);
				} else {
					actionsContainer.appendChild(manageLink);
				}
			}
			const status = $(
				form,
				'[data-ran-booster-repository-lookup-status]'
			);
			const existing = $(status, '.ran-booster-repository-lookup__match');
			if (existing) {
				status.hidden = false;
				window.ranBoosterAnnounce?.(
					(existing.textContent || '').trim(),
					'polite'
				);
				return;
			}
			if (
				!status ||
				typeof window.ranBoosterNotice?.create !== 'function'
			) {
				return;
			}
			const notice = window.ranBoosterNotice.create('info', {
				className: 'ran-booster-repository-lookup__match',
			});
			const p = doc.createElement('p');
			const a = doc.createElement('a');
			a.href = match.url;
			a.textContent = sprintf(
				/* translators: %s: plugin or theme name. */
				_x('Manage %s', 'package name', 'ran-booster'),
				match.name
			);
			p.append(__('Already managed by Booster.', 'ran-booster') + ' ', a);
			const nodes = [p];
			if (subdirectoryInput) {
				const cue = doc.createElement('p');
				const openLink = doc.createElement('a');
				openLink.href = '#ran-booster-repository-subdirectory';
				openLink.setAttribute(
					'data-ran-booster-managed-match-subfolder',
					''
				);
				openLink.textContent = __(
					'Open Advanced: branch and subdirectory',
					'ran-booster'
				);
				cue.append(
					__('Installing from a subdirectory?', 'ran-booster') + ' ',
					openLink,
					', ' +
						__(
							'enter a repository subdirectory, then select Look up again before installing.',
							'ran-booster'
						)
				);
				nodes.push(cue);
			}
			notice.content.replaceChildren(...nodes);
			status.appendChild(notice.host);
			status.hidden = false;
			window.ranBoosterAnnounce?.(
				nodes.map((n) => n.textContent).join(' '),
				'polite'
			);
		};

		form.addEventListener(
			'click',
			(event) => {
				if (
					event.target?.closest?.(
						'a[data-ran-booster-managed-match-subfolder]'
					)
				) {
					event.preventDefault();
					openSubfolderField();
					return;
				}
				if (
					event.target?.closest?.('[data-ran-booster-connect-clear]')
				) {
					event.preventDefault();
					pivotConnect('').then((cleared) => {
						if (!cleared) {
							return;
						}
						doc.getElementById?.('ran-booster-connect')?.focus?.();
						window.ranBoosterAnnounce?.(
							__(
								'Connect selection cleared. You can choose a different package or continue installing.',
								'ran-booster'
							),
							'polite'
						);
					});
				}
			},
			{ signal }
		);

		const evaluateLookupMatch = (repo, serverMatch) => {
			if (!repo || select.value !== '') {
				clearManagedMatch();
				return;
			}
			if (serverMatch?.kind === 'managed') {
				renderManagedMatch(serverMatch);
				return;
			}
			const choices = Array.from(select.querySelectorAll('option'))
				.filter((opt) => opt.value !== '' && !opt.disabled)
				.map((opt) => ({
					identifier: opt.value,
					name: (opt.textContent || '').trim(),
					provider: opt.getAttribute('data-provider') || '',
					repository: opt.getAttribute('data-repository') || '',
				}));
			const match = connectLookupMatch(
				choices,
				managed,
				repo,
				subdirectoryInput?.value || ''
			);
			if (match?.kind === 'managed') {
				renderManagedMatch(match);
				return;
			}
			clearManagedMatch();
			if (match?.kind === 'installed') {
				const foundChoice = choices.find(
					(c) => c.identifier === match.identifier
				);
				pivotConnect(match.identifier, {
					lockedRepo: foundChoice?.repository || '',
					autoPivotName: foundChoice?.name || match.identifier,
				});
			}
		};

		subdirectoryInput?.addEventListener(
			'input',
			() => evaluateLookupMatch(lastFoundContext),
			{ signal }
		);
		form.addEventListener(
			'ran-booster:repository-context-changed',
			(event) => {
				const detail = event.detail || {};
				if (!detail.found) {
					lastFoundContext = null;
					clearManagedMatch();
					return;
				}
				if (detail.repository) {
					lastFoundContext = detail.repository;
					evaluateLookupMatch(detail.repository, detail.match);
				}
			},
			{ signal }
		);

		syncInlineConfirm();
	}

	function createPageSlug() {
		try {
			const p = new URL(window.location.href).searchParams.get('page');
			return CREATE_PAGES.includes(p) ? p : '';
		} catch {
			return '';
		}
	}

	function pickerEls(form) {
		return {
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
		};
	}

	function repoFromEl(el, provider) {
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
	}

	function clearInputValidity(el, errorId) {
		el?.removeAttribute?.('aria-invalid');
		el?.setCustomValidity?.('');
		updateDescribedBy(el, errorId, false);
	}

	function showLookupNoticeError(els, message, politeness) {
		if (!els.status) {
			return;
		}
		const text =
			message ||
			__('Repository lookup failed. Please try again.', 'ran-booster');
		const notice = window.ranBoosterNotice.create('error', {
			className: 'ran-booster-repository-lookup__error-notice',
		});
		setDomContent(notice.content, null, text, '');
		els.status.replaceChildren(notice.host);
		els.status.hidden = false;
		window.ranBoosterAnnounce(text, politeness || 'assertive');
	}

	function fallbackErrorMsg(mode) {
		if (mode === 'public') {
			return __(
				'Public repositories could not be loaded. Check the owner name and try again.',
				'ran-booster'
			);
		}
		return mode === 'accessible'
			? __(
					'Repositories could not be loaded. Check the selected access profile and try again.',
					'ran-booster'
				)
			: __('Repository lookup failed. Please try again.', 'ran-booster');
	}

	function hideInlinePanel(st, els) {
		st.loadedRepositories = false;
		st.partialResultMessage = '';
		if (els.list) {
			els.list.classList.remove('is-checking');
			els.list.setAttribute('aria-busy', 'false');
			els.list.replaceChildren();
		}
		if (els.search) {
			els.search.disabled = true;
		}
		if (els.panel) {
			els.panel.hidden = true;
		}
	}

	function notifyBranchAutoChange(form, br) {
		if (!br) {
			return;
		}
		syncBranchChangePreview(br);
		if (typeof br.dispatchEvent === 'function') {
			br.dispatchEvent(new Event('change', { bubbles: true }));
		} else {
			dispatchRepositoryContextChanged(form, 'branch');
		}
	}

	function resetLookupContext(form, st, els, opts = {}) {
		form?.setAttribute?.('data-ran-booster-repository-found', '0');
		if (opts.clearIdentity) {
			const idEl = findFormControl(
				form,
				'.ran-booster-provider-repository-id-input'
			);
			const srcEl = findFormControl(
				form,
				'.ran-booster-provider-repository-identity-source-input'
			);
			if (idEl) {
				idEl.value = '';
			}
			if (srcEl) {
				srcEl.value = 'manual';
			}
		}
		if (opts.resetState) {
			st.hasRunForValue = null;
			st.inFlight = false;
			st.inFlightValue = null;
			if (opts.clearProvider) {
				st.lastProvider = '';
			}
		}
		const br = findFormControl(form, '.ran-booster-branch-input');
		const auto = findFormControl(
			form,
			'.ran-booster-branch-auto-filled-input'
		);
		if (clearAutoFilledBranch(br, auto)) {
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
			hideInlinePanel(st, els);
		}
	}

	function filterRenderedRepositories(list, panelStatus, partial, query) {
		if (!list || !panelStatus) {
			return;
		}
		const buttons = Array.from(
			list.querySelectorAll('.ran-booster-repository-picker__repository')
		);
		if (!buttons.length) {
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
		const pol = cur.preserveFocus ? 'polite' : 'assertive';

		if (ok && cur.mode === 'lookup') {
			const repo = repoFromEl(root, cur.provider);
			const idEl = findFormControl(
				form,
				'.ran-booster-provider-repository-id-input'
			);
			const srcEl = findFormControl(
				form,
				'.ran-booster-provider-repository-identity-source-input'
			);
			const br = findFormControl(form, '.ran-booster-branch-input');
			const auto = findFormControl(
				form,
				'.ran-booster-branch-auto-filled-input'
			);
			if (idEl) {
				idEl.value = repo.provider_repository_id || '';
			}
			if (srcEl) {
				srcEl.value = 'picker';
			}
			if (applyAutoFilledBranch(br, repo.default_branch || '', auto)) {
				notifyBranchAutoChange(form, br);
			}
			clearInputValidity(els.repo, 'ran-booster-repository-name-error');
			clearInputValidity(els.cred, 'ran-booster-credential-id-error');
			hideInlinePanel(st, els);
			form.setAttribute?.('data-ran-booster-repository-found', '1');
			if (els.status) {
				els.status.hidden = false;
			}
			window.ranBoosterAnnounce(spoken, 'polite');
			const match =
				d.ranBoosterMatchKind === 'managed'
					? {
							kind: 'managed',
							name: d.ranBoosterMatchName || '',
							url: d.ranBoosterMatchUrl || '',
						}
					: null;
			dispatchRepositoryContextChanged(form, 'lookup', {
				found: true,
				repository: repo,
				match,
			});
			return;
		}
		if (ok && field === 'list') {
			const count = Number(d.ranBoosterPickerCount || 0);
			st.loadedRepositories = count > 0;
			st.partialResultMessage = d.ranBoosterPickerPartialMessage || '';
			if (els.status) {
				els.status.replaceChildren();
				els.status.hidden = true;
			}
			els.list?.classList.remove('is-checking');
			els.list?.setAttribute('aria-busy', 'false');
			clearInputValidity(els.repo, 'ran-booster-repository-name-error');
			clearInputValidity(els.cred, 'ran-booster-credential-id-error');
			if (els.search) {
				els.search.disabled = count === 0;
				if (els.search.value) {
					filterRenderedRepositories(
						els.list,
						els.panelStatus,
						st.partialResultMessage,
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
		if (field === 'repository' || field === 'credential') {
			resetLookupContext(form, st, els, {
				hidePanel: true,
				keepErrors: true,
			});
			const isCred = field === 'credential';
			const inv = isCred ? els.cred : els.repo;
			const errEl = isCred ? els.credErr : els.repoErr;
			clearInputValidity(
				isCred ? els.repo : els.cred,
				isCred
					? 'ran-booster-repository-name-error'
					: 'ran-booster-credential-id-error'
			);
			if (inv && errEl) {
				inv.setAttribute?.('aria-invalid', 'true');
				inv.setCustomValidity?.(spoken);
				updateDescribedBy(inv, errEl.id, true, true);
				const locked =
					els.repo?.readOnly ||
					attr(els.repo, 'data-ran-booster-update-uri-locked') ===
						'1';
				if (!cur.preserveFocus) {
					const target =
						!isCred &&
						d.ranBoosterPickerReason ===
							'repository_not_found_or_no_access' &&
						locked &&
						els.cred
							? els.cred
							: inv;
					target.focus?.({ preventScroll: true });
				}
			}
			dispatchRepositoryContextChanged(form, 'lookup', {
				found: false,
				repository: null,
			});
			window.ranBoosterAnnounce(spoken, pol);
			return;
		}
		resetLookupContext(form, st, els, {
			hidePanel: true,
			keepStatus: true,
			keepErrors: true,
		});
		clearInputValidity(els.repo, 'ran-booster-repository-name-error');
		clearInputValidity(els.cred, 'ran-booster-credential-id-error');
		if (els.status) {
			els.status.hidden = false;
		}
		window.ranBoosterAnnounce(spoken, pol);
		dispatchRepositoryContextChanged(form, 'lookup', {
			found: false,
			repository: null,
		});
	}

	function selectListedRepository(form, st, els, repo) {
		const br = findFormControl(form, '.ran-booster-branch-input');
		if (!form?.isConnected || !els.repo || !br) {
			return;
		}
		const auto = findFormControl(
			form,
			'.ran-booster-branch-auto-filled-input'
		);
		const hadManual =
			br.value.trim() !== '' && !isBranchAutoFilled(br, auto);
		const manualVal = hadManual ? br.value : '';
		els.repo.value = repo.locator || '';
		const idEl = findFormControl(
			form,
			'.ran-booster-provider-repository-id-input'
		);
		const srcEl = findFormControl(
			form,
			'.ran-booster-provider-repository-identity-source-input'
		);
		if (idEl) {
			idEl.value = repo.provider_repository_id || '';
		}
		if (srcEl) {
			srcEl.value = 'picker';
		}
		selectCredential(
			els.cred,
			repo.provider,
			repo.credential_id || els.cred?.value || ''
		);
		if (hadManual) {
			br.value = manualVal;
			markBranchManuallyEdited(br, auto);
		} else {
			br.value = '';
			applyAutoFilledBranch(br, repo.default_branch || '', auto);
			notifyBranchAutoChange(form, br);
		}
		hideInlinePanel(st, els);
		clearFieldValidityError(els.repo, els.repoErr);
		clearFieldValidityError(els.cred, els.credErr);
		st.hasRunForValue = els.repo.value.trim();
		st.lastProvider = repo.provider || '';
		form.setAttribute?.('data-ran-booster-repository-found', '1');
		const foundText = __('Repository found.', 'ran-booster');
		if (els.status) {
			setDomContent(
				els.status,
				null,
				foundText,
				'ran-booster-repository-lookup__found'
			);
			els.status.hidden = false;
		}
		window.ranBoosterAnnounce(foundText, 'polite');
		dispatchRepositoryContextChanged(form, 'picker', {
			found: true,
			repository: repo,
		});
		els.repo.focus?.({ preventScroll: true });
	}

	function restoreCredentialReturn(form, st, storage, codeOf, triggerLookup) {
		if (attr(form, 'data-ran-booster-package-create') !== '1') {
			return;
		}
		let url;
		try {
			url = new URL(window.location.href);
		} catch {
			return;
		}
		const page = createPageSlug();
		const isReplace = url.searchParams.get('return_mode') === 'replace';
		const savedCred = isReplace
			? ''
			: url.searchParams.get('credential_saved') || '';
		const retry = url.searchParams.get('retry_lookup') === '1';
		const saved = normalizeInstallReturnState(
			readStorageJson(storage, INSTALL_RETURN_STORAGE_KEY)
		);
		const els = pickerEls(form);
		if (saved && saved.page === page) {
			try {
				storage?.removeItem(INSTALL_RETURN_STORAGE_KEY);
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
				st.pendingCredId = credId;
				st.pendingRetryLookup = shouldRetry;
				els.prov.value = saved.provider;
				window.htmx?.trigger?.(els.prov, 'ran-booster:provider-switch');
			} else {
				selectCredential(els.cred, codeOf(form), credId);
				dispatchRepositoryContextChanged(form, 'restore');
				if (shouldRetry) {
					triggerLookup(form);
				}
			}
			(saved.focusField === 'credential' ? els.cred : els.repo)?.focus?.({
				preventScroll: true,
			});
		} else if (retry) {
			if (!isReplace && savedCred) {
				selectCredential(els.cred, codeOf(form), savedCred);
			}
			if (els.repo?.value.trim()) {
				triggerLookup(form);
			}
		}
		cleanCredentialReturnUrl(window);
	}

	function bindProviderSwitch(prov, ctx) {
		const form = prov.form;
		if (!form) {
			return;
		}
		const { settings, providers, storage, sig, getState, switches } = ctx;
		$(form, '[data-ran-booster-default-submit]')?.remove();
		const stored = readStorageJson(
			storage,
			'ran-booster-repository-picker'
		);
		const last =
			stored?.version === 3 &&
			typeof stored.lastProvider === 'string' &&
			/^[a-z0-9][a-z0-9_-]{0,63}$/i.test(stored.lastProvider)
				? stored.lastProvider
				: '';
		if (
			attr(form, 'data-ran-booster-package-create') === '1' &&
			attr(form, 'data-ran-booster-explicit-provider') !== '1' &&
			last &&
			prov.value !== last &&
			providers[last]?.browse &&
			Array.from(prov.options || []).some((o) => o.value === last)
		) {
			prov.value = last;
			window.htmx?.trigger?.(prov, 'ran-booster:provider-switch');
		}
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
				const st = getState(form);
				if (els.btn) {
					window.htmx?.trigger?.(els.btn, 'htmx:abort');
				}
				resetLookupContext(form, st, els, {
					clearIdentity: true,
					clearProvider: true,
					hidePanel: true,
					resetState: true,
				});
				dispatchRepositoryContextChanged(form, 'provider', {
					found: false,
					repository: null,
				});
				Object.assign(ev.detail.parameters, {
					action: settings.action || 'ran_booster_list_repositories',
					nonce: settings.nonce || '',
					mode: 'provider_switch',
					provider: prov.value || '',
					selected_credential_id: st.pendingCredId || '',
				});
				st.pendingCredId = '';
			},
			sig
		);
		prov.addEventListener(
			'htmx:beforeRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) !== prov) {
					return;
				}
				const st = getState(form);
				switches.set(form, {
					xhr: ev.detail?.xhr,
					provider: prov.value || '',
					swapped: false,
					handled: false,
					retryLookup: st.pendingRetryLookup,
					retryOptions: st.pendingRetryOptions,
				});
				st.pendingRetryLookup = false;
				st.pendingRetryOptions = null;
			},
			sig
		);
		ctx.bindEnd(prov, (ev) => {
			const cur = switches.get(form);
			if (!cur || ev.detail?.xhr !== cur.xhr) {
				return;
			}
			switches.delete(form);
			if (
				ev.type === 'htmx:sendAbort' ||
				cur.handled ||
				(prov.value || '') !== cur.provider
			) {
				return;
			}
			showLookupNoticeError(
				pickerEls(form),
				__(
					'Could not load provider settings. Please try again.',
					'ran-booster'
				),
				'assertive'
			);
		});
	}

	function bindLookupForm(btn, ctx) {
		const form = btn.form;
		if (!form) {
			return;
		}
		const {
			settings,
			providers,
			storage,
			sig,
			getState,
			codeOf,
			lookups,
			switches,
			triggerLookup,
		} = ctx;
		const init = pickerEls(form);
		const srvRepo = attr(init.repo, 'aria-invalid') === 'true';
		const srvCred = attr(init.cred, 'aria-invalid') === 'true';
		if (
			srvRepo ||
			srvCred ||
			attr(form, 'data-ran-booster-repository-found') === '1'
		) {
			const st = getState(form);
			st.hasRunForValue = init.repo?.value.trim() || '';
			st.lastProvider = codeOf(form);
		}
		if (srvRepo) {
			init.repo?.setCustomValidity?.(
				init.repoErr?.textContent?.trim() ||
					__('Invalid repository.', 'ran-booster')
			);
			dispatchRepositoryContextChanged(form, 'lookup');
		}
		if (srvCred) {
			init.cred?.setCustomValidity?.(
				init.credErr?.textContent?.trim() ||
					__('Invalid credential.', 'ran-booster')
			);
			dispatchRepositoryContextChanged(form, 'lookup');
		}

		init.status?.addEventListener(
			'htmx:beforeSwap',
			(ev) => {
				const xhr = ev.detail?.xhr;
				const html = String(ev.detail?.serverResponse || '');
				const marked = html.includes(
					'data-ran-booster-picker-response="1"'
				);
				const curL = lookups.get(form);
				if (curL && xhr === curL.xhr) {
					const cur =
						codeOf(form) === curL.provider &&
						(curL.mode !== 'lookup' ||
							(pickerEls(form).repo?.value.trim() || '') ===
								curL.rawValue);
					curL.stale = !cur;
					curL.swapped = marked && cur;
					ev.detail.shouldSwap = curL.swapped;
					ev.detail.isError = false;
					return;
				}
				const curS = switches.get(form);
				if (curS && xhr === curS.xhr) {
					curS.swapped =
						marked &&
						html.includes(
							'data-ran-booster-picker-mode="provider_switch"'
						) &&
						codeOf(form) === curS.provider;
					ev.detail.shouldSwap = curS.swapped;
					ev.detail.isError = false;
				}
			},
			sig
		);
		init.status?.addEventListener(
			'htmx:afterSwap',
			(ev) => {
				const xhr = ev.detail?.xhr;
				const curL = lookups.get(form);
				if (curL && xhr === curL.xhr && curL.swapped) {
					curL.handled = true;
					finishLookupSwap(
						form,
						getState(form),
						pickerEls(form),
						curL
					);
					return;
				}
				const curS = switches.get(form);
				if (curS && xhr === curS.xhr && curS.swapped) {
					curS.handled = true;
					const els = pickerEls(form);
					const d =
						$(els.status, '[data-ran-booster-picker-response="1"]')
							?.dataset || {};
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
					hideInlinePanel(getState(form), els);
					updateRepositoryPickerAvailability(form, caps);
					updateDeploymentPolicyAvailability(form, caps);
					const brBtn = findFormControl(
						form,
						'[data-ran-booster-branch-list]'
					);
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
						writeStorageJson(
							storage,
							'ran-booster-repository-picker',
							{ version: 3, lastProvider: curS.provider }
						);
					}
					dispatchRepositoryContextChanged(form, 'provider', {
						found: false,
						repository: null,
					});
					if (curS.retryLookup) {
						switches.delete(form);
						triggerLookup(form, curS.retryOptions);
					}
				}
			},
			sig
		);

		btn.addEventListener(
			'htmx:configRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) !== btn) {
					return;
				}
				const els = pickerEls(form);
				const st = getState(form);
				const code = codeOf(form);
				if (!code || !els.repo) {
					st.pendingLookupOptions = null;
					ev.preventDefault();
					return;
				}
				if (settings.ajaxUrl) {
					ev.detail.path = settings.ajaxUrl;
				}
				const val = els.repo.value.trim();
				const credId = els.cred?.value || '';
				const trail = normalizeTrailingSlashOwner(val);
				const canBrowse =
					attr(btn, 'data-ran-booster-browse-available') === '1' ||
					Boolean(providers[code]?.browse);
				const isLookup =
					!canBrowse ||
					Boolean(val && val.includes('/') && !trail) ||
					(!trail && !val && !credId);
				let mode = 'lookup';
				if (!isLookup) {
					mode = credId ? 'accessible' : 'public';
				}
				const params = {
					action: settings.action || 'ran_booster_list_repositories',
					nonce: settings.nonce || '',
					provider: code,
					mode,
					credential_id: credId,
					return_page: createPageSlug(),
					update_uri_locked:
						els.repo.readOnly ||
						attr(els.repo, 'data-ran-booster-update-uri-locked') ===
							'1'
							? '1'
							: '0',
					package_type: attr(btn, 'data-package-type'),
					subdirectory:
						findFormControl(form, SUBDIR_SEL)?.value?.trim() || '',
					connect:
						$(form, '[data-ran-booster-connect-select]')?.value ||
						'',
					...(isLookup
						? { repository: val }
						: { owner: trail || val }),
				};
				try {
					const u = new URL(window.location.href);
					if (u.searchParams.get('connect')) {
						params.return_connect = u.searchParams.get('connect');
					}
					if (u.searchParams.get('relink')) {
						params.return_relink = u.searchParams.get('relink');
					}
				} catch {
					// Ignore malformed URLs.
				}
				Object.assign(ev.detail.parameters, params);
				st.lastPlan = { mode, provider: code, rawValue: val };
			},
			sig
		);

		btn.addEventListener(
			'htmx:beforeRequest',
			(ev) => {
				if ((ev.detail?.elt || ev.target) !== btn) {
					return;
				}
				const els = pickerEls(form);
				const st = getState(form);
				const plan = st.lastPlan || {
					mode: 'lookup',
					provider: codeOf(form),
					rawValue: els.repo?.value.trim() || '',
				};
				const preserveFocus = Boolean(
					st.pendingLookupOptions?.preserveFocus
				);
				st.pendingLookupOptions = null;
				st.lastPlan = null;
				st.hasRunForValue = plan.rawValue;
				st.lastProvider = plan.provider;
				st.inFlight = true;
				st.inFlightValue = plan.rawValue;
				lookups.set(form, {
					xhr: ev.detail?.xhr,
					...plan,
					preserveFocus,
					swapped: false,
					handled: false,
					stale: false,
				});
				btn.setAttribute?.('aria-busy', 'true');
				clearFieldValidityError(els.repo, els.repoErr);
				clearFieldValidityError(els.cred, els.credErr);
				const busy = __('Checking repository…', 'ran-booster');
				if (plan.mode === 'lookup') {
					hideInlinePanel(st, els);
					if (els.status) {
						setDomContent(
							els.status,
							null,
							busy,
							'ran-booster-repository-lookup__busy'
						);
						els.status.hidden = false;
					}
				} else {
					st.loadedRepositories = false;
					st.partialResultMessage = '';
					form.setAttribute?.(
						'data-ran-booster-repository-found',
						'0'
					);
					if (els.status) {
						els.status.replaceChildren();
						els.status.hidden = true;
					}
					if (els.panel) {
						els.panel.hidden = false;
					}
					if (els.close) {
						els.close.hidden = false;
					}
					if (els.list) {
						els.list.classList.add('is-checking');
						els.list.setAttribute('aria-busy', 'true');
						els.list.replaceChildren();
					}
					if (els.search) {
						els.search.value = '';
						els.search.disabled = true;
					}
					if (els.panelStatus) {
						els.panelStatus.textContent = busy;
					}
				}
				window.ranBoosterAnnounce(busy, 'polite');
			},
			sig
		);

		ctx.bindEnd(btn, (ev) => {
			const cur = lookups.get(form);
			if (!cur || ev.detail?.xhr !== cur.xhr) {
				return;
			}
			lookups.delete(form);
			btn.removeAttribute?.('aria-busy');
			const st = getState(form);
			st.inFlight = false;
			st.inFlightValue = null;
			if (ev.type === 'htmx:sendAbort' || cur.stale || cur.handled) {
				return;
			}
			const els = pickerEls(form);
			resetLookupContext(form, st, els, { hidePanel: true });
			showLookupNoticeError(
				els,
				fallbackErrorMsg(cur.mode),
				cur.preserveFocus ? 'polite' : 'assertive'
			);
			dispatchRepositoryContextChanged(form, 'lookup', {
				found: false,
				repository: null,
			});
		});

		// Delegated credential change survives OOB #ran-booster-credential-field swaps.
		form.addEventListener(
			'change',
			(ev) => {
				if (!ev.target?.matches?.('.ran-booster-credential-input')) {
					return;
				}
				const els = pickerEls(form);
				const st = getState(form);
				clearFieldValidityError(els.cred, els.credErr);
				if (
					st.hasRunForValue !== null &&
					st.hasRunForValue === (els.repo?.value.trim() || '') &&
					st.lastProvider === codeOf(form)
				) {
					triggerLookup(form);
				}
				dispatchRepositoryContextChanged(form, 'credential');
			},
			sig
		);

		init.repo?.addEventListener(
			'input',
			() => {
				window.htmx?.trigger?.(btn, 'htmx:abort');
				resetLookupContext(form, getState(form), pickerEls(form), {
					clearIdentity: true,
					clearSummary: true,
					resetState: true,
				});
				dispatchRepositoryContextChanged(form, 'repository', {
					found: false,
					repository: null,
				});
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
				const st = getState(form);
				if (
					ev.repeat ||
					(st.inFlight && st.inFlightValue === init.repo.value.trim())
				) {
					return;
				}
				triggerLookup(form, { preserveFocus: true });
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
			(ev) => {
				const els = pickerEls(form);
				if (
					ev.target?.closest?.(
						'[data-ran-booster-focus-credential]'
					) &&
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
								findFormControl(
									form,
									'.ran-booster-branch-input'
								)?.value || '',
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
						writeStorageJson(
							storage,
							INSTALL_RETURN_STORAGE_KEY,
							norm
						);
					}
					return;
				}
				const repoBtn = ev.target?.closest?.(
					'.ran-booster-repository-picker__repository'
				);
				if (repoBtn && els.list?.contains?.(repoBtn)) {
					ev.preventDefault();
					selectListedRepository(
						form,
						getState(form),
						els,
						repoFromEl(repoBtn, codeOf(form))
					);
				}
			},
			sig
		);

		init.search?.addEventListener(
			'input',
			() => {
				const st = getState(form);
				if (st.loadedRepositories) {
					const els = pickerEls(form);
					filterRenderedRepositories(
						els.list,
						els.panelStatus,
						st.partialResultMessage,
						els.search.value
					);
				}
			},
			sig
		);
		init.close?.addEventListener(
			'click',
			() => {
				window.htmx?.trigger?.(btn, 'htmx:abort');
				btn.removeAttribute?.('aria-busy');
				const st = getState(form);
				st.inFlight = false;
				st.inFlightValue = null;
				const els = pickerEls(form);
				hideInlinePanel(st, els);
				els.repo?.focus?.({ preventScroll: true });
			},
			sig
		);

		initConnectSelect(form, ctx.signal, {
			lookup: triggerLookup,
			validate: validatePackageForm,
		});
		restoreCredentialReturn(
			form,
			getState(form),
			storage,
			codeOf,
			triggerLookup
		);
	}

	function initRepositoryPicker() {
		cleanupPicker();
		const listeners = new AbortController();
		const sig = { signal: listeners.signal };
		const lookups = new WeakMap();
		const switches = new WeakMap();
		const formState = new WeakMap();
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
		const getState = (form) => {
			if (!formState.has(form)) {
				formState.set(form, {
					hasRunForValue: null,
					inFlight: false,
					inFlightValue: null,
					lastProvider: '',
					loadedRepositories: false,
					partialResultMessage: '',
					pendingLookupOptions: null,
					pendingCredId: '',
					pendingRetryLookup: false,
					pendingRetryOptions: null,
				});
			}
			return formState.get(form);
		};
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
			const st = getState(form);
			if (switches.has(form)) {
				st.pendingRetryLookup = true;
				st.pendingRetryOptions = options || null;
				return;
			}
			st.pendingLookupOptions = options || null;
			window.htmx.trigger(btn, 'ran-booster:repository-lookup');
		};
		const ctx = {
			settings,
			providers,
			storage,
			sig,
			signal: listeners.signal,
			getState,
			codeOf,
			lookups,
			switches,
			triggerLookup,
			bindEnd: (el, fn) =>
				[
					'htmx:afterRequest',
					'htmx:sendError',
					'htmx:timeout',
					'htmx:sendAbort',
				].forEach((n) => el.addEventListener(n, fn, sig)),
		};

		document
			.querySelectorAll('.ran-booster-provider-input')
			.forEach((p) => bindProviderSwitch(p, ctx));
		document.querySelectorAll('.ran-booster-branch-input').forEach((el) => {
			syncBranchChangePreview(el);
			el.addEventListener(
				'input',
				() => {
					clearFieldErrorAndSummary(
						el,
						'ran-booster-repository-branch-error',
						'branch'
					);
					syncBranchChangePreview(el);
					markBranchManuallyEdited(
						el,
						findFormControl(
							el.form,
							'.ran-booster-branch-auto-filled-input'
						)
					);
				},
				sig
			);
			el.addEventListener(
				'change',
				() => {
					clearFieldErrorAndSummary(
						el,
						'ran-booster-repository-branch-error',
						'branch'
					);
					syncBranchChangePreview(el);
					dispatchRepositoryContextChanged(el.form, 'branch');
				},
				sig
			);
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
		document
			.querySelectorAll('[data-ran-booster-repository-lookup]')
			.forEach((btn) => bindLookupForm(btn, ctx));

		initBranchFieldTools(listeners);
		initPackageFormValidation(listeners);
	}

	function initPackageFormValidation(listeners) {
		const nonValidationSubmitterSelector =
			'[data-ran-booster-repository-lookup], [name="ran_booster[select_repository]"], [data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[select_branch]"], [name="ran_booster[cancel_branch_switch]"]';
		const editTriggerSelector =
			'#ran-booster-package-settings-save, [data-ran-booster-package-settings-save], [data-ran-booster-branch-switch-trigger], [name="ran_booster[switch_branch]"]';
		const captureRoot =
			typeof window.addEventListener === 'function' ? window : document;

		const resolveEditForm = (elt) => {
			if (!elt) {
				return null;
			}
			const form =
				elt.id === 'ran-booster-package-edit-form'
					? elt
					: elt.form ||
						document.getElementById?.(
							elt.getAttribute?.('form') ||
								'ran-booster-package-edit-form'
						);
			return form?.id === 'ran-booster-package-edit-form' ? form : null;
		};
		const blockInvalidForm = (event, form) => {
			if (!validatePackageForm(form)) {
				event.preventDefault();
				event.stopPropagation?.();
				event.stopImmediatePropagation?.();
			}
		};

		captureRoot.addEventListener(
			'submit',
			(event) => {
				const form = event.target;
				if (
					!form ||
					(form.id !== 'ran-booster-package-create-form' &&
						form.id !== 'ran-booster-package-edit-form') ||
					event.submitter?.matches?.(nonValidationSubmitterSelector)
				) {
					return;
				}
				blockInvalidForm(event, form);
			},
			{ signal: listeners.signal, capture: true }
		);
		captureRoot.addEventListener(
			'click',
			(event) => {
				const triggerBtn = event.target?.closest?.(editTriggerSelector);
				const form =
					triggerBtn && !triggerBtn.disabled
						? resolveEditForm(triggerBtn)
						: null;
				if (form) {
					blockInvalidForm(event, form);
				}
			},
			{ signal: listeners.signal, capture: true }
		);
		captureRoot.addEventListener(
			'htmx:beforeRequest',
			(event) => {
				const elt = event.detail?.elt || event.target;
				const form = elt?.matches?.(
					editTriggerSelector + ', #ran-booster-package-edit-form'
				)
					? resolveEditForm(elt)
					: null;
				if (form) {
					blockInvalidForm(event, form);
				}
			},
			{ signal: listeners.signal, capture: true }
		);
		document.addEventListener(
			'ran-booster:package-source-changed',
			(event) => {
				if (event.detail?.source !== 'release_asset') {
					return;
				}
				const form =
					event.target?.closest?.(
						'#ran-booster-package-create-form'
					) ||
					document.getElementById?.(
						'ran-booster-package-create-form'
					);
				if (!form) {
					return;
				}
				const branchInput = findFormControl(
					form,
					'.ran-booster-branch-input'
				);
				const subInput = findFormControl(
					form,
					'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
				);
				if (branchInput) {
					clearFieldErrorAndSummary(
						branchInput,
						'ran-booster-repository-branch-error',
						'branch'
					);
				}
				if (subInput) {
					clearFieldErrorAndSummary(
						subInput,
						'ran-booster-repository-subdirectory-error',
						'subdirectory'
					);
				}
			},
			{ signal: listeners.signal }
		);
	}

	function buildBranchRequestParams(form, field, branchInput, action, nonce) {
		const params = {
			action,
			nonce,
			context:
				field.getAttribute?.('data-ran-booster-branch-context') ||
				'create',
			package_type:
				field.getAttribute?.('data-ran-booster-branch-package-type') ||
				'plugin',
			branch:
				typeof branchInput?.value === 'string'
					? branchInput.value.trim()
					: '',
		};
		for (const [name, selector] of [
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
			[
				'subdirectory',
				'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]',
			],
			[
				'deployment_policy',
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]',
			],
		]) {
			const el = findFormControl(form, selector);
			if (el && typeof el.value === 'string') {
				params[name] = el.value;
			}
		}
		return params;
	}

	function filterBranchRows(listEl, statusEl, filterValue, partialFragment) {
		if (!listEl) {
			return;
		}
		const rows = Array.from(
			listEl.querySelectorAll('.ran-booster-branch-picker__row')
		);
		const query = (filterValue || '').trim().toLowerCase();
		let visible = 0;
		rows.forEach((row) => {
			const haystack = (
				row.dataset?.ranBoosterBranchFilterText ||
				row.textContent ||
				''
			).toLowerCase();
			const matched = !query || haystack.includes(query);
			row.hidden = !matched;
			if (matched) {
				visible += 1;
			}
		});
		if (visible === 0) {
			listEl.hidden = true;
			if (statusEl) {
				const message =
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
				statusEl.textContent = message;
				statusEl.hidden = false;
				window.ranBoosterAnnounce?.(message, 'polite', statusEl);
			}
			return;
		}
		listEl.hidden = false;
		if (statusEl) {
			statusEl.classList?.remove?.('is-error');
			statusEl.hidden = !setDomContent(statusEl, partialFragment);
		}
	}

	function initBranchFieldTools(listeners) {
		const config = window.ranBoosterRepoPicker;
		if (
			!config?.ajaxUrl ||
			!config.branchNonce ||
			typeof window.htmx?.ajax !== 'function'
		) {
			return;
		}
		document
			.querySelectorAll('[data-ran-booster-branch-field]')
			.forEach((field) => {
				const branchInput = field.querySelector?.(
					'.ran-booster-branch-input'
				);
				const form = branchInput?.form || field.closest?.('form');
				if (!branchInput || !form) {
					return;
				}
				const lookupButton = field.querySelector?.(
					'[data-ran-booster-branch-lookup]'
				);
				const listButton = field.querySelector?.(
					'[data-ran-booster-branch-list]'
				);
				const lookupStatus = field.querySelector?.(
					'[data-ran-booster-branch-lookup-status]'
				);
				const panel = field.querySelector?.(
					'[data-ran-booster-branch-picker-panel]'
				);
				const filterInput = panel?.querySelector?.(
					'[data-ran-booster-branch-picker-filter]'
				);
				const closeButton = panel?.querySelector?.(
					'[data-ran-booster-branch-picker-close]'
				);
				const listStatus = panel?.querySelector?.(
					'[data-ran-booster-branch-picker-status]'
				);
				const listEl = panel?.querySelector?.(
					'[data-ran-booster-branch-picker-list]'
				);
				let loadedPartialFragment = null;
				let listSeq = 0;
				let lookupSeq = 0;
				const lookupDefaultLabel = lookupButton?.textContent || '';
				const listDefaultLabel = listButton?.textContent || '';

				const setLookupStatus = (kind, fragment, fallbackText) => {
					if (!lookupStatus) {
						return;
					}
					lookupStatus.classList?.remove?.('is-ok', 'is-error');
					if (
						kind === 'clear' ||
						!setDomContent(lookupStatus, fragment, fallbackText)
					) {
						lookupStatus.textContent = '';
						lookupStatus.hidden = true;
						return;
					}
					const isError = kind === 'error';
					lookupStatus.classList?.add?.(
						isError ? 'is-error' : 'is-ok'
					);
					lookupStatus.hidden = false;
					window.ranBoosterAnnounce?.(
						lookupStatus.textContent || '',
						isError ? 'assertive' : 'polite',
						lookupStatus
					);
				};

				const setTriggerBusy = (button, busy, label) => {
					if (!button) {
						return;
					}
					if (busy) {
						button.setAttribute?.('aria-busy', 'true');
						button.setAttribute?.('aria-disabled', 'true');
					} else {
						button.removeAttribute?.('aria-busy');
						button.removeAttribute?.('aria-disabled');
					}
					button.textContent = label;
				};

				const setListStatusError = (fragment, fallbackText) => {
					loadedPartialFragment = null;
					listEl.hidden = true;
					if (!listStatus) {
						return;
					}
					listStatus.classList?.add?.('is-error');
					setDomContent(listStatus, fragment, fallbackText);
					listStatus.hidden = false;
					window.ranBoosterAnnounce?.(
						listStatus.textContent || '',
						'assertive',
						listStatus
					);
				};

				const requestBranchFragment = async (action) => {
					const result = await postHtmxFragment(
						config.ajaxUrl,
						buildBranchRequestParams(
							form,
							field,
							branchInput,
							action,
							config.branchNonce
						),
						'data-ran-booster-branch-response'
					);
					const root =
						result.root?.dataset?.ranBoosterBranchResponse === '1'
							? result.root
							: null;
					return {
						ok:
							result.ok &&
							root?.dataset?.ranBoosterBranchOk === '1',
						root,
					};
				};

				if (lookupButton && config.branchLookupAction) {
					lookupButton.addEventListener(
						'click',
						async (event) => {
							event.preventDefault();
							if (
								lookupButton.getAttribute?.('aria-disabled') ===
								'true'
							) {
								return;
							}
							const seq = ++lookupSeq;
							const originalLabel = lookupButton.textContent;
							setTriggerBusy(
								lookupButton,
								true,
								lookupButton.getAttribute?.(
									'data-ran-booster-busy-label'
								) || __('Looking up…', 'ran-booster')
							);
							setLookupStatus('clear', '');
							try {
								const { ok, root } =
									await requestBranchFragment(
										config.branchLookupAction
									);
								if (seq !== lookupSeq) {
									return;
								}
								if (!ok) {
									setLookupStatus(
										'error',
										root,
										__(
											'The branch could not be checked. Try again later.',
											'ran-booster'
										)
									);
									return;
								}
								const resolved =
									root.dataset.ranBoosterBranchName || '';
								if (resolved && !branchInput.value.trim()) {
									branchInput.value = resolved;
									branchInput.dispatchEvent?.(
										new Event('input', {
											bubbles: true,
										})
									);
									syncBranchChangePreview(branchInput);
								}
								setLookupStatus(
									'ok',
									root,
									__(
										'Branch verified on the Git provider.',
										'ran-booster'
									)
								);
							} catch {
								if (seq === lookupSeq) {
									setLookupStatus(
										'error',
										null,
										__(
											'The Git provider could not be reached. Try again later.',
											'ran-booster'
										)
									);
								}
							} finally {
								if (seq === lookupSeq) {
									setTriggerBusy(
										lookupButton,
										false,
										originalLabel
									);
								}
							}
						},
						{ signal: listeners.signal }
					);
				}

				if (listButton && panel && listEl && config.branchListAction) {
					listButton.addEventListener(
						'click',
						async (event) => {
							event.preventDefault();
							if (
								listButton.getAttribute?.('aria-disabled') ===
								'true'
							) {
								return;
							}
							const seq = ++listSeq;
							const originalLabel = listButton.textContent;
							setTriggerBusy(
								listButton,
								true,
								listButton.getAttribute?.(
									'data-ran-booster-busy-label'
								) || __('Listing…', 'ran-booster')
							);
							panel.hidden = false;
							listEl.replaceChildren();
							listEl.hidden = false;
							listEl.classList?.add?.('is-checking');
							if (listStatus) {
								const loadingMessage = __(
									'Listing branches…',
									'ran-booster'
								);
								listStatus.classList?.remove?.('is-error');
								listStatus.textContent = loadingMessage;
								listStatus.hidden = false;
								window.ranBoosterAnnounce?.(
									loadingMessage,
									'polite',
									listStatus
								);
							}
							try {
								const { ok, root } =
									await requestBranchFragment(
										config.branchListAction
									);
								if (seq !== listSeq) {
									return;
								}
								listEl.classList?.remove?.('is-checking');
								const statusFrag = root?.querySelector?.(
									'[data-ran-booster-branch-fragment-status]'
								);
								const listFrag = root?.querySelector?.(
									'[data-ran-booster-branch-fragment-list]'
								);
								if (!ok) {
									setListStatusError(
										statusFrag,
										__(
											'Booster could not list branches. Type a branch name directly or try again later.',
											'ran-booster'
										)
									);
									return;
								}
								loadedPartialFragment = statusFrag || null;
								setDomContent(listEl, listFrag);
								if (filterInput) {
									filterInput.value = '';
								}
								filterBranchRows(
									listEl,
									listStatus,
									'',
									loadedPartialFragment
								);
								if (root.dataset.ranBoosterBranchAnnouncement) {
									window.ranBoosterAnnounce?.(
										root.dataset
											.ranBoosterBranchAnnouncement,
										'polite',
										listStatus
									);
								}
								filterInput?.focus?.();
							} catch {
								if (seq === listSeq) {
									listEl.classList?.remove?.('is-checking');
									setListStatusError(
										null,
										__(
											'The Git provider could not be reached. Type a branch name directly or try again later.',
											'ran-booster'
										)
									);
								}
							} finally {
								if (seq === listSeq) {
									setTriggerBusy(
										listButton,
										false,
										originalLabel
									);
								}
							}
						},
						{ signal: listeners.signal }
					);
				}

				filterInput?.addEventListener(
					'input',
					() =>
						filterBranchRows(
							listEl,
							listStatus,
							filterInput.value,
							loadedPartialFragment
						),
					{ signal: listeners.signal }
				);

				panel?.addEventListener(
					'click',
					(event) => {
						const branchName =
							event.target
								?.closest?.('[data-ran-booster-branch-option]')
								?.getAttribute?.(
									'data-ran-booster-branch-option'
								) || '';
						if (!branchName) {
							return;
						}
						event.preventDefault();
						const autoFilledInput = findFormControl(
							form,
							'.ran-booster-branch-auto-filled-input'
						);
						if (autoFilledInput) {
							autoFilledInput.value = '';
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
					{ signal: listeners.signal }
				);

				panel?.addEventListener(
					'keydown',
					(event) => {
						if (event.key === 'Escape') {
							event.preventDefault();
							panel.hidden = true;
							branchInput.focus?.();
						}
					},
					{ signal: listeners.signal }
				);

				closeButton?.addEventListener(
					'click',
					() => {
						if (panel) {
							panel.hidden = true;
						}
						branchInput.focus?.();
					},
					{ signal: listeners.signal }
				);

				form.addEventListener(
					'ran-booster:repository-context-changed',
					(event) => {
						if (
							['provider', 'repository', 'credential'].includes(
								event.detail?.reason || ''
							)
						) {
							listSeq += 1;
							lookupSeq += 1;
							loadedPartialFragment = null;
							listEl?.classList?.remove?.('is-checking');
							if (lookupButton && lookupDefaultLabel) {
								setTriggerBusy(
									lookupButton,
									false,
									lookupDefaultLabel
								);
							}
							if (
								listButton &&
								listDefaultLabel &&
								!listButton.hidden
							) {
								setTriggerBusy(
									listButton,
									false,
									listDefaultLabel
								);
							}
							if (panel) {
								panel.hidden = true;
							}
							setLookupStatus('clear', '');
						}
					},
					{ signal: listeners.signal }
				);
			});
	}
})();
