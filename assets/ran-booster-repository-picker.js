/**
 * Repository lookup, credential selection hints, and branch lookup/list picker controls.
 * Owns `[data-ran-booster-repository-lookup]` and `[data-ran-booster-branch-field]` forms,
 * emitting `ran-booster:repository-context-changed` when provider, repository, or credential changes.
 */
(function () {
	'use strict';
	const { __, _n, _x, sprintf } = wp.i18n;
	const INSTALL_RETURN_STORAGE_KEY = 'ran-booster-install-return';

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
	const branchSaveButtonDefaults = new WeakMap();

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

		// An installed package keeps its repository, so its lookup control stays locked.
		if (
			!button ||
			button.hasAttribute('data-ran-booster-repository-locked')
		) {
			return;
		}

		const available = Boolean(provider && provider.available !== false);
		const browseSupported = Boolean(provider && provider.browse);

		button.disabled = !available;
		button.hidden = !available;
		button.setAttribute?.(
			'data-ran-booster-browse-available',
			browseSupported ? '1' : '0'
		);
		button.title = available
			? ''
			: __(
					'Repository lookup is not available for this Git provider.',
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

	function updateCredentialHint(form, provider) {
		const help = form.querySelector('[data-ran-booster-credential-help]');
		const permissionHint = form.querySelector(
			'[data-ran-booster-credential-permission-hint]'
		);
		const credentialInput = findFormControl(
			form,
			'.ran-booster-credential-input'
		);

		const example =
			provider &&
			typeof provider.credential_example === 'string' &&
			provider.credential_example !== ''
				? provider.credential_example
				: __('an access token', 'ran-booster');

		if (help) {
			help.textContent = sprintf(
				/* translators: %s: provider-supplied credential example with article, such as "a personal access token" or "an access token". */
				__('Credential (for example, %s)', 'ran-booster'),
				example
			);
		}

		const permissionText =
			provider && typeof provider.credential_permission_hint === 'string'
				? provider.credential_permission_hint
				: '';

		if (permissionHint) {
			permissionHint.textContent = permissionText;
			permissionHint.hidden = !permissionText;
		}

		if (
			credentialInput &&
			typeof credentialInput.getAttribute === 'function'
		) {
			const ids = (credentialInput.getAttribute('aria-describedby') || '')
				.split(/\s+/)
				.filter(Boolean)
				.filter(function (id) {
					return id !== 'ran-booster-credential-permission-hint';
				});
			if (permissionText && permissionHint?.id) {
				ids.push(permissionHint.id);
			}
			if (ids.length) {
				credentialInput.setAttribute('aria-describedby', ids.join(' '));
			}
		}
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
			version: 3,
			lastProvider: '',
			providers: {},
		};
	}

	function normalizeRepositoryPickerState(value) {
		const state = emptyRepositoryPickerState();

		if (!value || typeof value !== 'object' || value.version !== 3) {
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
			state.providers[providerCode] = {
				filter:
					typeof provider.filter === 'string'
						? provider.filter.slice(0, 2048)
						: '',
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
				filter: '',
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

	function dispatchRepositoryContextChanged(form, reason, extra) {
		if (!form || typeof window.CustomEvent !== 'function') {
			return;
		}

		const detail = Object.assign(
			{
				reason,
				found:
					form.getAttribute?.('data-ran-booster-repository-found') ===
					'1',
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
		controls.branch.value = repository.default_branch || '';
		selection.selectCredential(
			credentialInput,
			repository.provider,
			selection.credentialId || ''
		);

		return controls.repository;
	}

	function normalizeInstallReturnState(value) {
		if (!value || typeof value !== 'object' || value.version !== 1) {
			return null;
		}
		if (
			![
				'ran-booster-plugins-create',
				'ran-booster-themes-create',
			].includes(value.page)
		) {
			return null;
		}
		return {
			version: 1,
			page: value.page,
			provider:
				typeof value.provider === 'string' &&
				/^[a-z0-9][a-z0-9_-]{0,31}$/i.test(value.provider)
					? value.provider
					: '',
			repository:
				typeof value.repository === 'string'
					? value.repository.slice(0, 512)
					: '',
			credentialId:
				typeof value.credentialId === 'string' &&
				/^[A-Za-z0-9_-]{0,64}$/.test(value.credentialId)
					? value.credentialId
					: '',
			branch:
				typeof value.branch === 'string'
					? value.branch.slice(0, 191)
					: '',
			subdirectory:
				typeof value.subdirectory === 'string'
					? value.subdirectory.slice(0, 255)
					: '',
			deploymentPolicy: ['manual', 'automatic', 'disabled'].includes(
				value.deploymentPolicy
			)
				? value.deploymentPolicy
				: '',
			dryRun: value.dryRun === true,
			focusField:
				value.focusField === 'credential' ? 'credential' : 'repository',
			retryLookup: value.retryLookup === true,
		};
	}

	function readInstallReturnState(storage) {
		if (!storage) {
			return null;
		}
		try {
			const raw = storage.getItem(INSTALL_RETURN_STORAGE_KEY);
			return raw ? normalizeInstallReturnState(JSON.parse(raw)) : null;
		} catch {
			return null;
		}
	}

	function writeInstallReturnState(storage, state) {
		if (!storage) {
			return;
		}
		const normalized = normalizeInstallReturnState(state);
		if (!normalized) {
			return;
		}
		try {
			storage.setItem(
				INSTALL_RETURN_STORAGE_KEY,
				JSON.stringify(normalized)
			);
		} catch {
			// Storage can be disabled by browser privacy policy.
		}
	}

	function clearInstallReturnState(storage) {
		if (!storage) {
			return;
		}
		try {
			storage.removeItem(INSTALL_RETURN_STORAGE_KEY);
		} catch {
			// Storage can be disabled by browser privacy policy.
		}
	}

	function buildCredentialActionUrl(credentialsUrl, action, options) {
		const opts = options && typeof options === 'object' ? options : {};
		const credentialId =
			typeof opts.credentialId === 'string' ? opts.credentialId : '';
		const returnPage =
			typeof opts.returnPage === 'string' ? opts.returnPage : '';
		const returnRepository =
			typeof opts.returnRepository === 'string'
				? opts.returnRepository
				: '';
		const baseHref = typeof opts.baseHref === 'string' ? opts.baseHref : '';
		if (typeof credentialsUrl !== 'string' || credentialsUrl === '') {
			return '';
		}
		let url;
		try {
			url = new URL(credentialsUrl, baseHref || window.location.href);
		} catch {
			return '';
		}
		if (action === 'replace' && credentialId) {
			url.searchParams.set('replace_credential', credentialId);
			url.searchParams.set('require_secret', '1');
		} else {
			url.searchParams.set('add_credential', '1');
		}
		const hasControlChar = (value) =>
			Array.from(value).some((ch) => {
				const code = ch.charCodeAt(0);
				return code < 32 || code === 127;
			});
		const hasReturnPage = [
			'ran-booster-plugins-create',
			'ran-booster-themes-create',
		].includes(returnPage);
		if (hasReturnPage) {
			url.searchParams.set('return_page', returnPage);
		}
		if (returnRepository && /^[^/\s]+\/[^/\s]+$/.test(returnRepository)) {
			url.searchParams.set('return_repository', returnRepository);
		}
		if (hasReturnPage) {
			try {
				const currentUrl = new URL(baseHref || window.location.href);
				const returnConnect =
					typeof opts.returnConnect === 'string'
						? opts.returnConnect
						: currentUrl.searchParams.get('connect') || '';
				const returnRelink =
					typeof opts.returnRelink === 'string'
						? opts.returnRelink
						: currentUrl.searchParams.get('relink') || '';
				if (returnRelink && !hasControlChar(returnRelink)) {
					url.searchParams.set('return_relink', returnRelink);
				} else if (returnConnect && !hasControlChar(returnConnect)) {
					url.searchParams.set('return_connect', returnConnect);
				}
			} catch {
				// Ignore malformed current URLs.
			}
		}
		url.hash = 'ran-booster-credential-editor';
		return url.toString();
	}

	function isValidRepositoryFormat(value) {
		const trimmed = typeof value === 'string' ? value.trim() : '';
		if (
			!trimmed ||
			trimmed.length > 512 ||
			/[\x00-\x1F\x7F]/.test(trimmed)
		) {
			return false;
		}
		const parts = trimmed.split('/');
		if (parts.length !== 2) {
			return false;
		}
		return parts.every(function (segment) {
			return (
				segment !== '' &&
				segment !== '.' &&
				segment !== '..' &&
				/^[A-Za-z0-9._-]+$/.test(segment)
			);
		});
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
		const trimmed = raw.trim();
		return Boolean(
			trimmed && raw.length <= 512 && !hasUnsafeControlChar(raw)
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
		return raw.split('/').every(function (segment) {
			return (
				segment !== '' &&
				!segment.startsWith('.') &&
				!segment.toLowerCase().endsWith('.lock')
			);
		});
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
		return trimmed.split('/').every(function (segment, index) {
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
		if (
			owner === '' ||
			owner === '.' ||
			owner === '..' ||
			!/^[A-Za-z0-9._-]+$/.test(owner)
		) {
			return '';
		}
		return owner;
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
		const trimmedCurrent = branchInput.value.trim();
		const wasAuto = isBranchAutoFilled(branchInput, autoFilledInput);
		if (trimmedCurrent !== '' && !wasAuto) {
			if (branchInput.dataset) {
				branchInput.dataset.ranBoosterAutoBranch = '';
			}
			if (autoFilledInput) {
				autoFilledInput.value = '';
			}
			return false;
		}
		const nextBranch =
			typeof defaultBranch === 'string' ? defaultBranch.trim() : '';
		const changed = branchInput.value !== nextBranch;
		branchInput.value = nextBranch;
		if (branchInput.dataset) {
			branchInput.dataset.ranBoosterAutoBranch = nextBranch ? '1' : '';
		}
		if (autoFilledInput) {
			autoFilledInput.value = nextBranch;
		}
		return changed;
	}

	function clearAutoFilledBranch(branchInput, autoFilledInput) {
		if (!branchInput || !isBranchAutoFilled(branchInput, autoFilledInput)) {
			return false;
		}
		const changed = branchInput.value !== '';
		branchInput.value = '';
		if (branchInput.dataset) {
			branchInput.dataset.ranBoosterAutoBranch = '';
		}
		if (autoFilledInput) {
			autoFilledInput.value = '';
		}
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
		const targetSpan = errorEl.querySelector('span');
		if (targetSpan) {
			targetSpan.replaceChildren();
			renderContent(targetSpan);
		}
		errorEl.hidden = false;
		control.setAttribute('aria-invalid', 'true');
		if (
			typeof customValidityMessage === 'string' &&
			customValidityMessage !== '' &&
			typeof control.setCustomValidity === 'function'
		) {
			control.setCustomValidity(customValidityMessage);
		}
		if (errorEl.id) {
			const ids = (control.getAttribute('aria-describedby') || '')
				.split(/\s+/)
				.filter(Boolean);
			if (!ids.includes(errorEl.id)) {
				ids.unshift(errorEl.id);
				control.setAttribute('aria-describedby', ids.join(' '));
			}
		}
		if (moveFocus && typeof moveFocus.focus === 'function') {
			moveFocus.focus();
		} else if (moveFocus === true && typeof control.focus === 'function') {
			control.focus();
		}
	}

	function clearFieldValidityError(control, errorEl) {
		if (errorEl) {
			const targetSpan = errorEl.querySelector('span');
			if (targetSpan) {
				targetSpan.replaceChildren();
			}
			errorEl.hidden = true;
		}
		if (control) {
			control.removeAttribute('aria-invalid');
			if (typeof control.setCustomValidity === 'function') {
				control.setCustomValidity('');
			}
			if (errorEl?.id) {
				const ids = (control.getAttribute('aria-describedby') || '')
					.split(/\s+/)
					.filter(Boolean)
					.filter(function (id) {
						return id !== errorEl.id;
					});
				if (ids.length) {
					control.setAttribute('aria-describedby', ids.join(' '));
				} else {
					control.removeAttribute('aria-describedby');
				}
			}
		}
	}

	function createValidityErrorIcon(doc) {
		const template = doc?.getElementById?.('ran-booster-notice-icons');
		const templateIcon = template?.content?.querySelector?.(
			'[data-ran-booster-notice-icon="error"]'
		);
		if (templateIcon && typeof templateIcon.cloneNode === 'function') {
			const icon = templateIcon.cloneNode(true);
			icon.removeAttribute?.('data-ran-booster-notice-icon');
			icon.setAttribute?.('class', 'ran-wp-ui-validity-indicator__icon');
			icon.setAttribute?.('width', '16');
			icon.setAttribute?.('height', '16');
			return icon;
		}
		if (typeof doc?.createElementNS !== 'function') {
			return null;
		}
		const ns = 'http://www.w3.org/2000/svg';
		const svg = doc.createElementNS(ns, 'svg');
		svg.setAttribute('class', 'ran-wp-ui-validity-indicator__icon');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('width', '16');
		svg.setAttribute('height', '16');
		svg.setAttribute('fill', 'none');
		svg.setAttribute('stroke', 'currentColor');
		svg.setAttribute('stroke-width', '1.5');
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('focusable', 'false');
		const path = doc.createElementNS(ns, 'path');
		path.setAttribute(
			'd',
			'M12 9L12 14M12 15.5V17M11.1284 5.04947L3.83827 18.0097C3.46331 18.6763 3.94502 19.5 4.70985 19.5H19.2902C20.055 19.5 20.5367 18.6763 20.1617 18.0097L12.8716 5.04947C12.4893 4.36982 11.5107 4.36982 11.1284 5.04947Z'
		);
		svg.appendChild(path);
		return svg;
	}

	function ensureFieldErrorElement(control, errorId, fieldKey) {
		const doc = control?.ownerDocument || document;
		const existing =
			doc.getElementById?.(errorId) ||
			control
				?.closest?.('.ran-booster-settings-field, td')
				?.querySelector?.(
					'[data-ran-booster-field-error="' + fieldKey + '"]'
				);
		if (existing) {
			return existing;
		}
		if (typeof doc.createElement !== 'function') {
			return null;
		}
		const p = doc.createElement('p');
		p.id = errorId;
		p.className =
			'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid';
		p.setAttribute('data-ran-booster-field-error', fieldKey);
		p.hidden = true;
		const icon = createValidityErrorIcon(doc);
		if (icon) {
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
		if (helpEl && helpEl.parentElement) {
			helpEl.parentElement.insertBefore(p, helpEl);
		} else if (container) {
			container.appendChild(p);
		}
		return p;
	}

	function revealPackageFieldDisclosure(control) {
		const host = control?.closest?.(
			'[data-ran-booster-ui-disclosure="package-branch-settings"], [data-ran-booster-ui-disclosure="package-branch-advanced"]'
		);
		if (!host) {
			return;
		}
		const trigger = host.querySelector?.('[role="button"]');
		if (trigger?.getAttribute?.('aria-expanded') === 'false') {
			trigger.click?.();
			return;
		}
		const details =
			host.querySelector?.(':scope > details:not([open])') ||
			host.querySelector?.('details');
		if (!trigger && details && !details.open) {
			details.open = true;
		}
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
				summary
					.querySelectorAll?.(
						'[data-ran-booster-field-error-summary]'
					)
					.forEach(function (node) {
						node.remove();
					});
			}
			if (form.getAttribute?.('aria-describedby') === summaryId) {
				form.removeAttribute?.('aria-describedby');
			}
			return;
		}
		if (!summary && typeof window.ranBoosterNotice?.create === 'function') {
			const created = window.ranBoosterNotice.create('error');
			summary = created.host;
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
			const list = doc.createElement('ul');
			list.setAttribute('data-ran-booster-field-error-summary', '');
			errors.forEach(function (entry) {
				const item = doc.createElement('li');
				if (entry.control?.id) {
					const link = doc.createElement('a');
					link.setAttribute('href', '#' + entry.control.id);
					link.textContent = entry.message;
					link.addEventListener('click', function (event) {
						event.preventDefault();
						revealPackageFieldDisclosure(entry.control);
						entry.control.focus?.();
					});
					item.appendChild(link);
				} else {
					item.textContent = entry.message;
				}
				list.appendChild(item);
			});
			content.appendChild(list);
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
		if (releaseChoice?.getAttribute?.('aria-pressed') === 'true') {
			return true;
		}
		const sourceInput = form.querySelector?.(
			'input[name="ran_booster[source]"]:checked, input[type="hidden"][name="ran_booster[source]"], select[name="ran_booster[source]"]'
		);
		if (sourceInput?.value === 'release_asset') {
			return true;
		}
		const branchPane = form.querySelector?.(
			'[data-ran-booster-source-pane="branch"]'
		);
		return Boolean(branchPane?.hidden);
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
					'[data-ran-booster-field-error="' + fieldKey + '"]'
				) ||
			form?.querySelector?.(
				'[data-ran-booster-field-error="' + fieldKey + '"]'
			) ||
			null;
		clearFieldValidityError(control, errorEl);
		if (form) {
			const summaryId = 'ran-booster-package-error-summary';
			const summary =
				form.querySelector?.(
					'[data-ran-booster-package-error-summary]'
				) ||
				doc.getElementById?.(summaryId) ||
				null;
			const summaryList = summary?.querySelector?.(
				'[data-ran-booster-field-error-summary]'
			);
			if (summaryList && control?.id) {
				const targetHref = '#' + control.id;
				Array.from(summaryList.querySelectorAll?.('li') || []).forEach(
					function (item) {
						const link = item.querySelector?.('a');
						const href =
							link?.getAttribute?.('href') || link?.href || '';
						if (href === targetHref) {
							item.remove();
						}
					}
				);
			}
			const remaining = Array.from(
				doc.querySelectorAll?.('[data-ran-booster-field-error]') || []
			).filter(function (node) {
				return !node.hidden;
			});
			const remainingSummaryItems = summaryList
				? summaryList.querySelectorAll?.('li')?.length || 0
				: 0;
			if (remaining.length <= 1 || remainingSummaryItems <= 1) {
				syncPackageErrorSummary(form, []);
			}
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
			const preview = doc.querySelector?.(
				'[data-ran-booster-branch-change-preview]'
			);
			const savedBranch = (
				preview?.getAttribute?.('data-ran-booster-saved-branch') || ''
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

		errors.forEach(function (entry, index) {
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
				function (container) {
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
			if (switchActions) {
				switchActions.hidden = true;
			}
			if (switchError) {
				switchError.hidden = true;
			}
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
			const nextSummary = branchChangePreviewSummary(
				nextBranch,
				savedBranch,
				deployedCommit,
				blockedReason
			);
			if (summary) {
				summary.textContent = nextSummary;
			}
			warnings.forEach(function (warning) {
				warning.hidden = blockedReason !== null;
			});
			subdirectoryWarnings.forEach(function (warning) {
				warning.hidden = true;
			});
			if (switchActions) {
				switchActions.hidden = Boolean(switchConfirm);
			}
			if (switchTrigger) {
				switchTrigger.disabled = blockedReason !== null;
			}
			syncBranchChangeSaveButton(saveButton, blockedReason === null);
			preview.hidden = false;
			if (
				typeof window !== 'undefined' &&
				nextSummary &&
				(!previousVisible || nextSummary !== previousSummary)
			) {
				window.ranBoosterAnnounce?.(nextSummary, 'polite', preview);
			}
			return;
		}
		if (switchActions) {
			switchActions.hidden = true;
		}
		if (switchError) {
			switchError.hidden = true;
		}
		const nextSummary = subdirectoryChangePreviewSummary(nextSubdirectory);
		if (summary) {
			summary.textContent = nextSummary;
		}
		warnings.forEach(function (warning) {
			warning.hidden = true;
		});
		subdirectoryWarnings.forEach(function (warning) {
			warning.hidden = false;
		});
		syncBranchChangeSaveButton(saveButton, false);
		preview.hidden = false;
		if (
			typeof window !== 'undefined' &&
			nextSummary &&
			(!previousVisible || nextSummary !== previousSummary)
		) {
			window.ranBoosterAnnounce?.(nextSummary, 'polite', preview);
		}
	}

	// The Connect choice's mode: '' installs, 'working' links a working copy
	// without writing files, 'replace' replaces the installed files (#1424).
	function connectMode(option) {
		if (!option || option.value === '') {
			return '';
		}
		return option.getAttribute('data-working-copy') ? 'working' : 'replace';
	}

	// Strong signals only (#1473): a managed package on the same provider,
	// repository ID and subfolder, or an eligible installed package whose
	// Update URI names this repository. No folder-name guessing.
	function connectLookupMatch(choices, managed, repository, subdirectory) {
		if (!repository || !repository.provider) {
			return null;
		}
		const repositoryId = String(repository.provider_repository_id || '');
		const folder = String(subdirectory || '')
			.trim()
			.replace(/^\/+|\/+$/g, '');
		const managedMatch = (Array.isArray(managed) ? managed : []).find(
			function (entry) {
				return (
					repositoryId !== '' &&
					entry.provider === repository.provider &&
					String(entry.repository_id) === repositoryId &&
					String(entry.subdirectory || '') === folder
				);
			}
		);
		if (managedMatch) {
			return {
				kind: 'managed',
				name: managedMatch.name,
				url: managedMatch.url,
			};
		}
		const locator = String(repository.locator || '').toLowerCase();
		const installed = (Array.isArray(choices) ? choices : []).find(
			function (choice) {
				return (
					locator !== '' &&
					choice.provider === repository.provider &&
					String(choice.repository).toLowerCase() === locator
				);
			}
		);
		return installed
			? { kind: 'installed', identifier: installed.identifier }
			: null;
	}

	function initConnectSelect(form, signal, deps) {
		const select = form.querySelector('[data-ran-booster-connect-select]');
		const wrapper = form.querySelector('[data-ran-booster-connect]');
		if (!select || !wrapper) {
			return;
		}
		const doc = form.ownerDocument;
		const type = wrapper.getAttribute('data-ran-booster-connect-type');
		let managed = [];
		try {
			managed = JSON.parse(
				wrapper.getAttribute('data-ran-booster-connect-managed') || '[]'
			);
		} catch {
			managed = [];
		}
		const hint = form.querySelector(
			'[data-ran-booster-connect-repository-hint]'
		);
		const suggestion = form.querySelector(
			'[data-ran-booster-connect-suggestion]'
		);
		const suggest = form.querySelector(
			'[data-ran-booster-connect-suggest]'
		);
		const workingNotice = form.querySelector(
			'[data-ran-booster-connect-working-copy-notice]'
		);
		const workingText = form.querySelector(
			'[data-ran-booster-connect-working-copy-text]'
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
		const policy = form.querySelector(
			'.ran-booster-deployment-policy-input'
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
		const credentialInput = form.querySelector(
			'.ran-booster-credential-input, [name="ran_booster[credential_id]"]'
		);
		let previousPolicy = policy ? policy.value : '';
		let linkMarker = null;
		let confirmedReplaceSubmitInFlight = false;
		let dialogRuntimeFailed = false;
		let autoSelectedConnect = '';
		let autoPivoting = false;

		const isReleasesSelected = function () {
			return (
				form
					.querySelector(
						'[data-ran-booster-source-choice="release_asset"]'
					)
					?.getAttribute('aria-pressed') === 'true'
			);
		};

		const hasReplaceDialog = function () {
			return (
				!dialogRuntimeFailed &&
				typeof window.ranBoosterOpenDialog === 'function'
			);
		};

		const selectedProviderLabel = function () {
			const option =
				providerInput?.selectedOptions?.[0] ||
				providerInput?.options?.[providerInput.selectedIndex] ||
				Array.from(providerInput?.children || []).find(
					function (child) {
						return child?.value === providerInput?.value;
					}
				) ||
				null;
			const label = (
				option?.getAttribute?.('data-label') ||
				option?.textContent ||
				''
			).trim();
			return label || __('the Git provider', 'ran-booster');
		};

		const branchShortCommit = function (branchName) {
			if (!branchName || !branchInput) {
				return '';
			}
			const verifiedRef = (
				branchInput.getAttribute?.(
					'data-ran-booster-branch-commit-ref'
				) || ''
			).trim();
			const sha = (
				branchInput.getAttribute?.(
					'data-ran-booster-branch-short-commit'
				) || ''
			).trim();
			if (verifiedRef === branchName && /^[a-f0-9]{7,64}$/i.test(sha)) {
				return sha.slice(0, 7);
			}
			return '';
		};

		const branchReplaceBodyText = function () {
			const providerLabel = selectedProviderLabel();
			const branchName = (branchInput?.value || '').trim();
			const shortSha = branchShortCommit(branchName);
			const isTheme = type === 'theme';
			if (branchName && shortSha) {
				return isTheme
					? sprintf(
							/* translators: 1: Git provider label, 2: repository branch name, 3: short commit hash. */
							__(
								'When connecting an already installed theme, Booster downloads and replaces its files from %1$s (branch %2$s, commit %3$s). Any file changes you have made locally will be lost.',
								'ran-booster'
							),
							providerLabel,
							branchName,
							shortSha
						)
					: sprintf(
							/* translators: 1: Git provider label, 2: repository branch name, 3: short commit hash. */
							__(
								'When connecting an already installed plugin, Booster downloads and replaces its files from %1$s (branch %2$s, commit %3$s). Any file changes you have made locally will be lost.',
								'ran-booster'
							),
							providerLabel,
							branchName,
							shortSha
						);
			}
			if (branchName) {
				return isTheme
					? sprintf(
							/* translators: 1: Git provider label, 2: repository branch name. */
							__(
								'When connecting an already installed theme, Booster downloads and replaces its files from %1$s (branch %2$s). Any file changes you have made locally will be lost.',
								'ran-booster'
							),
							providerLabel,
							branchName
						)
					: sprintf(
							/* translators: 1: Git provider label, 2: repository branch name. */
							__(
								'When connecting an already installed plugin, Booster downloads and replaces its files from %1$s (branch %2$s). Any file changes you have made locally will be lost.',
								'ran-booster'
							),
							providerLabel,
							branchName
						);
			}
			return isTheme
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
		};

		const emitInstallSummarySync = function () {
			if (
				typeof form.dispatchEvent !== 'function' ||
				typeof window.CustomEvent !== 'function'
			) {
				return;
			}
			form.dispatchEvent(
				new window.CustomEvent('ran-booster:install-summary-sync', {
					bubbles: true,
				})
			);
		};

		const applyManagedMatch = function (match) {
			form.setAttribute?.('data-ran-booster-managed-match', '1');
			const actionsContainer =
				primary?.parentNode ||
				form.querySelector?.('.ran-booster-package-install-actions') ||
				null;
			if (primary) {
				primary.disabled = true;
				primary.hidden = true;
			}
			if (another) {
				another.disabled = true;
				another.hidden = true;
			}
			if (actionsContainer) {
				form.querySelectorAll?.(
					'[data-ran-booster-managed-match-link]'
				)?.forEach(function (existing) {
					existing.remove();
				});
				const manageLink = doc.createElement('a');
				manageLink.className =
					'ran-wp-ui-reset-a ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid';
				manageLink.setAttribute(
					'data-ran-booster-managed-match-link',
					''
				);
				manageLink.href = match.url;
				manageLink.setAttribute('href', match.url);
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
			emitInstallSummarySync();
		};

		const clearManagedMatch = function () {
			const hadManaged =
				form.getAttribute?.('data-ran-booster-managed-match') === '1' ||
				Boolean(
					form.querySelector?.(
						'[data-ran-booster-managed-match-link]'
					)
				);
			form.removeAttribute?.('data-ran-booster-managed-match');
			form.querySelectorAll?.(
				'[data-ran-booster-managed-match-link]'
			)?.forEach(function (link) {
				link.remove();
			});
			if (!hadManaged) {
				return;
			}
			const option = select.selectedOptions
				? select.selectedOptions[0]
				: null;
			const mode = connectMode(option);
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
				another.hidden = mode !== '';
				another.disabled = !canEnable;
			}
			emitInstallSummarySync();
		};

		const notifyConnectSelectChange = function () {
			autoPivoting = true;
			try {
				select.dispatchEvent(new Event('change', { bubbles: true }));
			} finally {
				autoPivoting = false;
			}
		};

		const clearAutoSelectedConnect = function () {
			if (!autoSelectedConnect || select.value !== autoSelectedConnect) {
				autoSelectedConnect = '';
				return false;
			}
			autoSelectedConnect = '';
			select.value = '';
			repositoryInput?.removeAttribute?.(
				'data-ran-booster-update-uri-locked'
			);
			sync(false);
			notifyConnectSelectChange();
			return true;
		};

		const olderBlock = function () {
			return confirm
				? confirm.querySelector('[data-ran-booster-connect-older]')
				: null;
		};

		const confirmReplaceField = function () {
			return (
				confirmReplace?.closest?.('.ran-booster-settings-field') || null
			);
		};

		const readDowngradeTargetSnapshot = function () {
			return {
				connect: select.value || '',
				provider: providerInput?.value || '',
				repository: (repositoryInput?.value || '').trim(),
				branch: (branchInput?.value || '').trim(),
				subdirectory: (subdirectoryInput?.value || '').trim(),
				credential: credentialInput?.value || '',
			};
		};

		let downgradeSnapshot = olderBlock()
			? readDowngradeTargetSnapshot()
			: null;
		let downgradeActive = Boolean(downgradeSnapshot);

		const downgradeSnapshotMatches = function () {
			if (!downgradeActive || !downgradeSnapshot) {
				return false;
			}
			const current = readDowngradeTargetSnapshot();
			return (
				current.connect === downgradeSnapshot.connect &&
				current.provider === downgradeSnapshot.provider &&
				current.repository === downgradeSnapshot.repository &&
				current.branch === downgradeSnapshot.branch &&
				current.subdirectory === downgradeSnapshot.subdirectory &&
				current.credential === downgradeSnapshot.credential
			);
		};

		const invalidateDowngradeConsent = function () {
			if (!downgradeActive) {
				return;
			}
			downgradeActive = false;
			downgradeSnapshot = null;
			const older = olderBlock();
			if (older) {
				older.hidden = true;
				older
					.querySelectorAll('input, select, textarea, button')
					.forEach(function (control) {
						control.disabled = true;
						if ('required' in control) {
							control.required = false;
						}
						if ('checked' in control) {
							control.checked = false;
						}
					});
			}
			if (confirmReplace && !confirmedReplaceSubmitInFlight) {
				confirmReplace.checked = false;
			}
		};

		const hasActiveOlderConsent = function () {
			if (!downgradeActive) {
				return false;
			}
			if (!downgradeSnapshotMatches()) {
				invalidateDowngradeConsent();
				return false;
			}
			return Boolean(olderBlock());
		};

		const choices = function () {
			return Array.from(select.querySelectorAll('option'))
				.filter(function (option) {
					return option.value !== '' && !option.disabled;
				})
				.map(function (option) {
					return {
						identifier: option.value,
						provider: option.getAttribute('data-provider') || '',
						repository:
							option.getAttribute('data-repository') || '',
					};
				});
		};

		const syncBranchReplaceConfirm = function (mode) {
			const branchReplace = mode === 'replace' && !isReleasesSelected();
			const olderActive = hasActiveOlderConsent();
			const replaceField = confirmReplaceField();
			const replaceHelp = form.querySelector?.(
				'#ran-booster-connect-replace-help'
			);
			if (replaceHelp && branchReplace) {
				replaceHelp.textContent = branchReplaceBodyText();
			}
			if (hasReplaceDialog()) {
				const showOlderConsent = branchReplace && olderActive;
				if (confirm) {
					confirm.hidden = !showOlderConsent;
				}
				if (replaceField) {
					replaceField.hidden = showOlderConsent;
				}
				if (confirmReplace) {
					confirmReplace.required = false;
					if (showOlderConsent) {
						confirmReplace.checked = true;
					} else if (!confirmedReplaceSubmitInFlight) {
						confirmReplace.checked = false;
					}
				}
				return;
			}
			if (confirm) {
				confirm.hidden = !branchReplace;
			}
			if (replaceField) {
				replaceField.hidden = false;
			}
			if (confirmReplace) {
				confirmReplace.required = branchReplace;
				if (!branchReplace) {
					confirmReplace.checked = false;
				}
			}
		};

		// Fill the provider and repository the package names, then look it up.
		const lookUp = function (provider, repository) {
			if (providerInput && provider && providerInput.value !== provider) {
				providerInput.value = provider;
				providerInput.dispatchEvent(
					new Event('change', { bubbles: true })
				);
			}
			if (repositoryInput) {
				repositoryInput.value = repository || '';
				repositoryInput.dispatchEvent(
					new Event('input', { bubbles: true })
				);
			}
			deps.lookup(form);
		};

		const clearLookupMatches = function () {
			form.querySelectorAll(
				'.ran-booster-repository-lookup__match'
			).forEach(function (node) {
				node.remove();
			});
		};

		const sync = function (fromUser, options) {
			const preserveLookupMatch = options?.preserveLookupMatch === true;
			const option = select.selectedOptions
				? select.selectedOptions[0]
				: null;
			const mode = connectMode(option);
			if (mode !== '' && !preserveLookupMatch) {
				clearLookupMatches();
			}
			const repository = option?.getAttribute('data-repository') || '';
			const suggested =
				option?.getAttribute('data-suggest-repository') || '';
			if (hint) {
				hint.hidden = mode === '' || repository !== '';
			}
			if (suggestion && suggest) {
				suggestion.hidden =
					mode === '' || repository !== '' || suggested === '';
				suggest.setAttribute(
					'data-provider',
					option?.getAttribute('data-suggest-provider') || ''
				);
				suggest.setAttribute('data-repository', suggested);
				suggest.textContent = sprintf(
					/* translators: %s: owner/repository suggested by the package's own URI header. */
					__('Use %s', 'ran-booster'),
					suggested
				);
			}
			if (workingNotice && workingText) {
				workingNotice.hidden = mode !== 'working';
				if (mode === 'working') {
					workingText.textContent = sprintf(
						/* translators: 1: plugin or theme, 2: version-control folder such as .git. */
						__(
							'This %1$s is a working copy (%2$s). Booster will connect it without changing its files, with Updates set to Disabled.',
							'ran-booster'
						),
						type,
						option.getAttribute('data-working-copy')
					);
				}
			}
			syncBranchReplaceConfirm(mode);
			if (policy) {
				if (mode === 'working') {
					if (policy.getAttribute('aria-disabled') !== 'true') {
						previousPolicy = policy.value;
					}
					policy.value = 'disabled';
					policy.setAttribute('aria-disabled', 'true');
					policy.setAttribute(
						'aria-describedby',
						'ran-booster-connect-working-copy'
					);
				} else if (policy.getAttribute('aria-disabled') === 'true') {
					policy.removeAttribute('aria-disabled');
					policy.removeAttribute('aria-describedby');
					policy.value = previousPolicy || policy.value;
				}
			}
			// The summary reads a hidden dry-run as "files unchanged"; the
			// server drops it and decides from the Connect choice itself.
			if (mode === 'working' && !linkMarker) {
				linkMarker = doc.createElement('input');
				linkMarker.type = 'hidden';
				linkMarker.name = 'ran_booster[dry-run]';
				linkMarker.value = '1';
				form.appendChild(linkMarker);
			} else if (mode !== 'working' && linkMarker) {
				linkMarker.remove();
				linkMarker = null;
			}
			if (primary) {
				const label = primary.getAttribute(
					{
						'': 'data-ran-booster-install-label',
						working: 'data-ran-booster-connect-label',
						replace: 'data-ran-booster-replace-label',
					}[mode]
				);
				if (label) {
					primary.textContent = label;
				}
				primary.setAttribute(
					'data-ran-booster-busy-label',
					mode === ''
						? __('Installing…', 'ran-booster')
						: __('Connecting…', 'ran-booster')
				);
				primary.setAttribute(
					'data-ran-booster-busy-message',
					mode === ''
						? __(
								'Installing. This can take a few seconds.',
								'ran-booster'
							)
						: __(
								'Connecting. This can take a few seconds.',
								'ran-booster'
							)
				);
			}
			if (another) {
				another.hidden =
					mode !== '' ||
					form.getAttribute?.('data-ran-booster-managed-match') ===
						'1';
			}
			if (fromUser && repository !== '' && repositoryInput) {
				repositoryInput.setAttribute(
					'data-ran-booster-update-uri-locked',
					'1'
				);
				lookUp(option.getAttribute('data-provider'), repository);
			} else if (fromUser && repositoryInput) {
				repositoryInput.removeAttribute(
					'data-ran-booster-update-uri-locked'
				);
			}
			[policy, linkMarker].forEach(function (control) {
				control?.dispatchEvent?.(
					new Event('change', { bubbles: true })
				);
			});
		};

		// A working copy connects with Updates fixed to Disabled.
		policy?.addEventListener(
			'change',
			function () {
				if (
					policy.getAttribute('aria-disabled') === 'true' &&
					policy.value !== 'disabled'
				) {
					policy.value = 'disabled';
				}
			},
			{ signal }
		);
		select.addEventListener(
			'change',
			function () {
				if (autoPivoting) {
					return;
				}
				autoSelectedConnect = '';
				clearManagedMatch();
				sync(true);
			},
			{ signal }
		);
		suggest?.addEventListener(
			'click',
			function () {
				lookUp(
					suggest.getAttribute('data-provider'),
					suggest.getAttribute('data-repository')
				);
				repositoryInput?.focus?.();
			},
			{ signal }
		);

		const nonReplaceSubmitterSelector =
			'[formnovalidate], [data-ran-booster-repository-lookup], [name="ran_booster[select_repository]"], [data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[select_branch]"], [name="ran_booster[cancel_branch_switch]"], [name="ran_booster[install_another]"], [data-ran-booster-install-submit="another"]';

		const isNonReplaceSubmitter = function (submitter) {
			if (!submitter) {
				return false;
			}
			return Boolean(
				submitter.formNoValidate ||
				submitter.hasAttribute?.('formnovalidate') ||
				submitter.matches?.(nonReplaceSubmitterSelector)
			);
		};

		const openReplaceDialog = function (event, trigger) {
			if (
				event.defaultPrevented ||
				isReleasesSelected() ||
				primary?.disabled ||
				confirm?.disabled
			) {
				return false;
			}
			const option = select.selectedOptions
				? select.selectedOptions[0]
				: null;
			const mode = connectMode(option);
			const wasDowngradeActive = downgradeActive;
			const olderConsentActive = hasActiveOlderConsent();
			if (wasDowngradeActive && !olderConsentActive) {
				syncBranchReplaceConfirm(mode);
			}
			if (
				mode !== 'replace' ||
				!confirmReplace ||
				confirmReplace.checked ||
				!hasReplaceDialog() ||
				olderConsentActive
			) {
				return false;
			}
			if (typeof deps.validate === 'function' && !deps.validate(form)) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				return true;
			}
			const name = (option.textContent || '').trim();
			const focusTarget = primary || trigger;
			const title =
				type === 'theme'
					? __('Connect installed theme', 'ran-booster')
					: __('Connect installed plugin', 'ran-booster');
			const subheading = sprintf(
				/* translators: %s: plugin or theme name. */
				__('Replace the files of %s?', 'ran-booster'),
				name
			);
			const bodyText = branchReplaceBodyText();
			const dialogContainer = form.parentNode || doc.body || form;
			let dialogHost = dialogContainer?.querySelector?.(
				'[data-ran-booster-connect-branch-dialog-host]'
			);
			if (!dialogHost && dialogContainer?.appendChild) {
				dialogHost = doc.createElement('div');
				dialogHost.hidden = true;
				dialogHost.setAttribute(
					'data-ran-booster-connect-branch-dialog-host',
					''
				);
				dialogContainer.appendChild(dialogHost);
			}
			const body = doc.createElement('div');
			body.className = 'ran-booster-connect-release-dialog';
			const summary = doc.createElement('p');
			summary.textContent = bodyText;
			body.appendChild(summary);

			const consentLabel = doc.createElement('label');
			consentLabel.className = 'ran-booster-switch-confirmation__consent';
			const checkbox = doc.createElement('input');
			checkbox.type = 'checkbox';
			checkbox.required = true;
			checkbox.setAttribute(
				'data-ran-booster-connect-branch-consent',
				'replace'
			);
			const consentText = doc.createElement('span');
			consentText.textContent = __(
				'I understand this will replace the installed files.',
				'ran-booster'
			);
			consentLabel.appendChild(checkbox);
			consentLabel.appendChild(consentText);
			body.appendChild(consentLabel);

			const footer = doc.createElement('div');
			footer.className = 'ran-booster-switch-dialog__actions';
			const cancelButton = doc.createElement('button');
			cancelButton.type = 'button';
			cancelButton.className =
				'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline';
			cancelButton.textContent = __('Cancel', 'ran-booster');

			const confirmButton = doc.createElement('button');
			confirmButton.type = 'button';
			confirmButton.className =
				'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid';
			confirmButton.disabled = true;
			confirmButton.setAttribute('aria-disabled', 'true');
			confirmButton.setAttribute(
				'data-ran-booster-connect-branch-confirm',
				''
			);
			confirmButton.textContent = __(
				'Replace files and connect',
				'ran-booster'
			);

			checkbox.addEventListener('change', function () {
				const ready = checkbox.checked === true;
				confirmButton.disabled = !ready;
				confirmButton.setAttribute(
					'aria-disabled',
					ready ? 'false' : 'true'
				);
			});

			let handle = null;
			let confirmed = false;
			const executeConfirmedSubmit = function () {
				if (
					!form.isConnected ||
					isReleasesSelected() ||
					primary?.disabled ||
					confirm?.disabled ||
					connectMode(
						select.selectedOptions
							? select.selectedOptions[0]
							: null
					) !== 'replace'
				) {
					return;
				}
				if (
					typeof deps.validate === 'function' &&
					!deps.validate(form)
				) {
					confirmReplace.checked = false;
					return;
				}
				confirmedReplaceSubmitInFlight = true;
				confirmReplace.checked = true;
				let capturedSubmitEvent = null;
				const trackSubmit = function (submitEvent) {
					capturedSubmitEvent = submitEvent;
				};
				form.addEventListener('submit', trackSubmit);
				try {
					if (typeof form.requestSubmit === 'function') {
						if (primary && !primary.disabled) {
							form.requestSubmit(primary);
						} else {
							form.requestSubmit();
						}
					} else {
						capturedSubmitEvent = {
							defaultPrevented: false,
						};
						form.submit?.();
					}
				} finally {
					form.removeEventListener?.('submit', trackSubmit);
					confirmedReplaceSubmitInFlight = false;
					if (
						!capturedSubmitEvent ||
						capturedSubmitEvent.defaultPrevented
					) {
						confirmReplace.checked = false;
					}
				}
			};

			cancelButton.addEventListener('click', function () {
				handle?.close?.();
				confirmReplace.checked = false;
				focusTarget?.focus?.();
			});
			confirmButton.addEventListener('click', function () {
				if (confirmed || !checkbox.checked) {
					return;
				}
				confirmed = true;
				handle?.close?.();
				executeConfirmedSubmit();
			});

			footer.appendChild(cancelButton);
			footer.appendChild(confirmButton);
			dialogHost?.replaceChildren?.(body, footer);
			handle = window.ranBoosterOpenDialog?.(focusTarget || form, body, {
				title,
				description: subheading,
				size: 'medium',
				footer,
				className: 'ran-booster-connect-branch-confirmation-dialog',
				disablePointerDismissal: true,
				onClose() {
					dialogHost?.replaceChildren?.();
					if (!confirmed) {
						confirmReplace.checked = false;
						focusTarget?.focus?.();
					}
				},
			});
			if (handle) {
				event.preventDefault();
				event.stopImmediatePropagation?.();
				return true;
			}
			dialogHost?.replaceChildren?.();
			dialogRuntimeFailed = true;
			event.preventDefault();
			event.stopImmediatePropagation?.();
			syncBranchReplaceConfirm(mode);
			confirmReplace.focus?.();
			return true;
		};

		// Replacing installed files needs explicit consent: with the shared
		// dialog available it is the only route; the inline checkbox remains
		// as the no-JS/no-dialog fallback.
		primary?.addEventListener(
			'click',
			function (event) {
				openReplaceDialog(event, primary);
			},
			{ signal, capture: true }
		);
		// Branch lookup/list stay type="submit" for no-JS; route Enter in
		// create text fields to primary when enabled so Branch Replace opens
		// its confirmation modal instead of triggering Branch lookup.
		form.addEventListener(
			'keydown',
			function (event) {
				if (
					event.key !== 'Enter' ||
					event.defaultPrevented ||
					event.isComposing ||
					event.altKey ||
					event.ctrlKey ||
					event.metaKey ||
					event.shiftKey
				) {
					return;
				}
				const target = event.target;
				if (!target || target.tagName !== 'INPUT') {
					return;
				}
				const inputType = String(
					target.type || target.getAttribute?.('type') || 'text'
				).toLowerCase();
				if (
					![
						'text',
						'search',
						'url',
						'email',
						'tel',
						'number',
						'password',
					].includes(inputType) ||
					target.matches?.(
						'.ran-booster-repository-picker__search, [data-ran-booster-branch-picker-filter]'
					) ||
					target.closest?.(
						'[data-ran-booster-repository-picker], [data-ran-booster-branch-picker-panel]'
					)
				) {
					return;
				}
				if (
					!primary ||
					primary.disabled ||
					primary.hidden ||
					primary.getAttribute?.('aria-disabled') === 'true'
				) {
					return;
				}
				event.preventDefault();
				if (typeof form.requestSubmit === 'function') {
					form.requestSubmit(primary);
				} else {
					form.dispatchEvent?.(
						new Event('submit', {
							bubbles: true,
							cancelable: true,
						})
					);
				}
			},
			{ signal }
		);
		form.addEventListener(
			'submit',
			function (event) {
				if (isNonReplaceSubmitter(event.submitter)) {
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
				openReplaceDialog(event, event.submitter || primary);
			},
			{ signal }
		);

		const syncSourceConfirm = function () {
			const mode = connectMode(
				select.selectedOptions ? select.selectedOptions[0] : null
			);
			syncBranchReplaceConfirm(mode);
		};
		const checkDowngradeTargetChange = function () {
			if (downgradeActive && !downgradeSnapshotMatches()) {
				invalidateDowngradeConsent();
				syncSourceConfirm();
			}
		};
		form.addEventListener('input', checkDowngradeTargetChange, { signal });
		form.addEventListener('change', checkDowngradeTargetChange, { signal });
		form.addEventListener(
			'ran-booster:repository-context-changed',
			checkDowngradeTargetChange,
			{ signal }
		);
		form.addEventListener(
			'ran-booster:package-source-changed',
			syncSourceConfirm,
			{ signal }
		);
		form.addEventListener(
			'ran-booster:install-summary-sync',
			syncSourceConfirm,
			{ signal }
		);
		if (typeof window.addEventListener === 'function') {
			window.addEventListener(
				'pageshow',
				function (event) {
					if (!event.persisted) {
						return;
					}
					confirmedReplaceSubmitInFlight = false;
					if (!hasActiveOlderConsent()) {
						if (confirmReplace) {
							confirmReplace.checked = false;
						}
						syncSourceConfirm();
					}
				},
				{ signal }
			);
		}

		const clearLookupPivotOnEdit = function () {
			clearLookupMatches();
			clearManagedMatch();
			clearAutoSelectedConnect();
		};
		repositoryInput?.addEventListener('input', clearLookupPivotOnEdit, {
			signal,
		});
		providerInput?.addEventListener('change', clearLookupPivotOnEdit, {
			signal,
		});
		subdirectoryInput?.addEventListener('input', clearManagedMatch, {
			signal,
		});
		subdirectoryInput?.addEventListener('change', clearManagedMatch, {
			signal,
		});

		form.addEventListener(
			'ran-booster:repository-context-changed',
			function (event) {
				const detail = event.detail || {};
				const hasManualConnect =
					select.value !== '' && select.value !== autoSelectedConnect;
				if (!detail.found) {
					clearLookupMatches();
					clearManagedMatch();
					clearAutoSelectedConnect();
					return;
				}
				if (hasManualConnect) {
					clearLookupMatches();
					clearManagedMatch();
					return;
				}
				if (!detail.repository) {
					return;
				}
				clearLookupMatches();
				const subdirectory = form.querySelector(
					'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
				);
				const match = connectLookupMatch(
					choices(),
					managed,
					detail.repository,
					subdirectory ? subdirectory.value : ''
				);
				if (!match) {
					clearManagedMatch();
					clearAutoSelectedConnect();
					return;
				}
				const status = form.querySelector(
					'[data-ran-booster-repository-lookup-status]'
				);
				if (match.kind === 'managed') {
					clearAutoSelectedConnect();
					applyManagedMatch(match);
					if (
						!status ||
						typeof window.ranBoosterNotice?.create !== 'function'
					) {
						return;
					}
					const notice = window.ranBoosterNotice.create('info', {
						className: 'ran-booster-repository-lookup__match',
					});
					const text = doc.createElement('p');
					text.textContent =
						__('Already managed by Booster.', 'ran-booster') + ' ';
					const link = doc.createElement('a');
					link.href = match.url;
					link.textContent = sprintf(
						/* translators: %s: plugin or theme name. */
						_x('Manage %s', 'package name', 'ran-booster'),
						match.name
					);
					text.appendChild(link);
					notice.content.replaceChildren(text);
					status.appendChild(notice.host);
					status.hidden = false;
					window.ranBoosterAnnounce?.(text.textContent, 'polite');
					return;
				}

				clearManagedMatch();
				autoSelectedConnect = match.identifier;
				select.value = match.identifier;
				sync(false, { preserveLookupMatch: true });
				notifyConnectSelectChange();

				const matchedOption = select.selectedOptions
					? select.selectedOptions[0]
					: null;
				const matchedName = (matchedOption?.textContent || '').trim();
				const noticeMessage = matchedName
					? sprintf(
							/* translators: %s: installed plugin or theme name. */
							__(
								'%s is already on this site. Continuing will connect the installed copy instead of installing a new one.',
								'ran-booster'
							),
							matchedName
						)
					: __(
							'Already on this site. Continuing will connect the installed copy instead of installing a new one.',
							'ran-booster'
						);

				if (
					!status ||
					typeof window.ranBoosterNotice?.create !== 'function'
				) {
					window.ranBoosterAnnounce?.(noticeMessage, 'polite');
					return;
				}
				const notice = window.ranBoosterNotice.create('info', {
					className: 'ran-booster-repository-lookup__match',
				});
				const text = doc.createElement('p');
				text.textContent = noticeMessage + ' ';
				const button = doc.createElement('button');
				button.type = 'button';
				button.className = 'button-link';
				button.setAttribute('data-ran-booster-connect-clear', '');
				button.textContent = __(
					'Choose a different package',
					'ran-booster'
				);
				button.addEventListener('click', function () {
					autoSelectedConnect = '';
					select.value = '';
					repositoryInput?.removeAttribute?.(
						'data-ran-booster-update-uri-locked'
					);
					sync(false);
					notifyConnectSelectChange();
					notice.host.remove();
					select.focus?.();
					window.ranBoosterAnnounce?.(
						__(
							'Connect selection cleared. You can choose a different package or continue installing.',
							'ran-booster'
						),
						'polite'
					);
				});
				text.appendChild(button);
				notice.content.replaceChildren(text);
				status.appendChild(notice.host);
				status.hidden = false;
				window.ranBoosterAnnounce?.(noticeMessage, 'polite');
			},
			{ signal }
		);

		sync(false);
	}

	function initRepositoryPicker() {
		cleanupPicker();
		const listeners = new AbortController();
		let requestSequence = 0;
		let singleLookupSequence = 0;
		cleanupPicker = function () {
			cleanupPicker = function () {};
			requestSequence += 1;
			singleLookupSequence += 1;
			listeners.abort();
		};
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
		const formLookupState = new WeakMap();

		function getLookupState(form) {
			if (!formLookupState.has(form)) {
				formLookupState.set(form, {
					hasRunForValue: null,
					lastMode: null,
					lastOwner: '',
					lastProvider: '',
					loadedRepositories: null,
					partialResultMessage: '',
				});
			}
			return formLookupState.get(form);
		}

		function getCurrentCreatePageSlug() {
			try {
				const page = new URL(window.location.href).searchParams.get(
					'page'
				);
				if (
					[
						'ran-booster-plugins-create',
						'ran-booster-themes-create',
					].includes(page)
				) {
					return page;
				}
			} catch {
				// Ignore malformed URLs.
			}
			return '';
		}

		function captureReturnState(form, focusField) {
			const page = getCurrentCreatePageSlug();
			if (!page || !form) {
				return;
			}
			const providerInput = findFormControl(
				form,
				'.ran-booster-provider-input'
			);
			const repositoryInput = findFormControl(
				form,
				'.ran-booster-repository-input'
			);
			const credentialInput = findFormControl(
				form,
				'.ran-booster-credential-input'
			);
			const branchInput = findFormControl(
				form,
				'.ran-booster-branch-input'
			);
			const subdirectoryInput = findFormControl(
				form,
				'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
			);
			const policyInput = findFormControl(
				form,
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
			);
			const dryRunInput = form.querySelector(
				'input[type="checkbox"][name="ran_booster[dry-run]"]'
			);

			writeInstallReturnState(pickerStorage, {
				version: 1,
				page,
				provider: providerInput ? providerInput.value : '',
				repository: repositoryInput ? repositoryInput.value : '',
				credentialId: credentialInput ? credentialInput.value : '',
				branch: branchInput ? branchInput.value : '',
				subdirectory: subdirectoryInput ? subdirectoryInput.value : '',
				deploymentPolicy: policyInput ? policyInput.value : '',
				dryRun: Boolean(dryRunInput && dryRunInput.checked),
				focusField,
				retryLookup: true,
			});
		}

		function formLookupElements(form) {
			return {
				repositoryInput: findFormControl(
					form,
					'.ran-booster-repository-input'
				),
				credentialInput: findFormControl(
					form,
					'.ran-booster-credential-input'
				),
				lookupButton: form.querySelector(
					'[data-ran-booster-repository-lookup]'
				),
				repositoryError: form.querySelector(
					'[data-ran-booster-field-error="repository"]'
				),
				credentialError: form.querySelector(
					'[data-ran-booster-field-error="credential"]'
				),
				lookupStatus: form.querySelector(
					'[data-ran-booster-repository-lookup-status]'
				),
				panel: form.querySelector(
					'[data-ran-booster-repository-picker-panel]'
				),
				panelStatus: form.querySelector(
					'.ran-booster-repository-picker__status'
				),
				search: form.querySelector(
					'.ran-booster-repository-picker__search'
				),
				closeButton: form.querySelector(
					'.ran-booster-repository-picker__close'
				),
				list: form.querySelector(
					'.ran-booster-repository-picker__list'
				),
			};
		}

		function clearLookupStatus(els) {
			if (!els.lookupStatus) {
				return;
			}
			els.lookupStatus.replaceChildren();
			els.lookupStatus.hidden = true;
		}

		function showLookupBusy(els) {
			if (!els.lookupStatus) {
				return;
			}
			const text = __('Checking repository…', 'ran-booster');
			const p = document.createElement('p');
			p.className = 'ran-booster-repository-lookup__busy';
			p.textContent = text;
			els.lookupStatus.replaceChildren(p);
			els.lookupStatus.hidden = false;
			window.ranBoosterAnnounce(text, 'polite');
		}

		function showLookupFound(form, els) {
			form?.setAttribute?.('data-ran-booster-repository-found', '1');
			if (!els.lookupStatus) {
				return;
			}
			const text = __('Repository found.', 'ran-booster');
			const p = document.createElement('p');
			p.className = 'ran-booster-repository-lookup__found';
			p.textContent = text;
			els.lookupStatus.replaceChildren(p);
			els.lookupStatus.hidden = false;
			window.ranBoosterAnnounce(text, 'polite');
		}

		function showLookupNoticeError(els, message) {
			if (!els.lookupStatus) {
				return;
			}
			const text =
				message ||
				__(
					'Repository lookup failed. Please try again.',
					'ran-booster'
				);
			const notice = window.ranBoosterNotice.create('error', {
				className: 'ran-booster-repository-lookup__error-notice',
			});
			const p = document.createElement('p');
			p.textContent = text;
			notice.content.replaceChildren(p);
			els.lookupStatus.replaceChildren(notice.host);
			els.lookupStatus.hidden = false;
			window.ranBoosterAnnounce(text, 'assertive');
		}

		function hideInlinePanel(form, els) {
			const state = getLookupState(form);
			state.loadedRepositories = null;
			state.partialResultMessage = '';
			if (els.list) {
				setRepositoryPickerLoading(els.list, false);
				els.list.replaceChildren();
			}
			if (els.search) {
				els.search.disabled = true;
			}
			if (els.panel) {
				els.panel.hidden = true;
			}
		}

		function notifyBranchAutoChange(form, branchInput) {
			if (!branchInput) {
				return;
			}
			syncBranchChangePreview(branchInput);
			if (typeof branchInput.dispatchEvent === 'function') {
				branchInput.dispatchEvent(
					new Event('change', { bubbles: true })
				);
			} else if (form) {
				dispatchRepositoryContextChanged(form, 'branch');
			}
		}

		function appendTemplateWithTokens(container, template, tokens) {
			const parts = [template];
			Object.keys(tokens).forEach(function (placeholder) {
				for (let index = parts.length - 1; index >= 0; index -= 1) {
					if (typeof parts[index] !== 'string') {
						continue;
					}
					const split = parts[index].split(placeholder);
					if (split.length > 1) {
						const replacement = [];
						split.forEach(function (chunk, chunkIndex) {
							if (chunk !== '') {
								replacement.push(chunk);
							}
							if (chunkIndex < split.length - 1) {
								replacement.push(tokens[placeholder]());
							}
						});
						parts.splice(index, 1, ...replacement);
					}
				}
			});
			parts.forEach(function (part) {
				if (typeof part === 'string') {
					container.appendChild(document.createTextNode(part));
				} else if (part) {
					container.appendChild(part);
				}
			});
		}

		function createRepositoryAccessLink(els) {
			const link = document.createElement('a');
			link.href = '#ran-booster-credential-id';
			link.textContent = __('Repository access', 'ran-booster');
			link.setAttribute('data-ran-booster-focus-credential', '');
			link.addEventListener('click', function (event) {
				if (els.credentialInput) {
					event.preventDefault();
					els.credentialInput.focus();
				}
			});
			return link;
		}

		function showNotFoundFieldError(form, els, provider) {
			const isLocked = Boolean(
				els.repositoryInput &&
				(els.repositoryInput.readOnly ||
					els.repositoryInput.getAttribute(
						'data-ran-booster-update-uri-locked'
					) === '1')
			);
			const leadText = __('Not found, or private.', 'ran-booster');
			const addLabel = __('add a credential', 'ran-booster');
			const accessLabel = __('Repository access', 'ran-booster');
			const addUrl = buildCredentialActionUrl(
				provider?.credentials_url || '',
				'add',
				{
					returnPage: getCurrentCreatePageSlug(),
					returnRepository: els.repositoryInput?.value?.trim() || '',
				}
			);
			const leadToken = '__ran_booster_not_found_lead__';
			const addToken = '__ran_booster_add_credential_link__';
			const accessToken = '__ran_booster_repository_access_link__';
			let template;
			let announcement;
			if (addUrl) {
				if (isLocked) {
					template = sprintf(
						/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
						__('%1$s Choose or %2$s in %3$s.', 'ran-booster'),
						leadToken,
						addToken,
						accessToken
					);
					announcement = sprintf(
						/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
						__('%1$s Choose or %2$s in %3$s.', 'ran-booster'),
						leadText,
						addLabel,
						accessLabel
					);
				} else {
					template = sprintf(
						/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
						__(
							'%1$s Check the name, or choose or %2$s in %3$s.',
							'ran-booster'
						),
						leadToken,
						addToken,
						accessToken
					);
					announcement = sprintf(
						/* translators: 1: bold "Not found, or private.", 2: "add a credential" link, 3: "Repository access" field link. */
						__(
							'%1$s Check the name, or choose or %2$s in %3$s.',
							'ran-booster'
						),
						leadText,
						addLabel,
						accessLabel
					);
				}
			} else if (isLocked) {
				template = sprintf(
					/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
					__('%1$s Choose a credential in %2$s.', 'ran-booster'),
					leadToken,
					accessToken
				);
				announcement = sprintf(
					/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
					__('%1$s Choose a credential in %2$s.', 'ran-booster'),
					leadText,
					accessLabel
				);
			} else {
				template = sprintf(
					/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
					__(
						'%1$s Check the name, or choose a credential in %2$s.',
						'ran-booster'
					),
					leadToken,
					accessToken
				);
				announcement = sprintf(
					/* translators: 1: bold "Not found, or private.", 2: "Repository access" field link. */
					__(
						'%1$s Check the name, or choose a credential in %2$s.',
						'ran-booster'
					),
					leadText,
					accessLabel
				);
			}
			const focusTarget =
				isLocked && els.credentialInput
					? els.credentialInput
					: els.repositoryInput;

			setFieldValidityError(
				els.repositoryInput,
				els.repositoryError,
				function (container) {
					const tokens = {};
					tokens[leadToken] = function () {
						const strong = document.createElement('strong');
						strong.textContent = leadText;
						return strong;
					};
					tokens[accessToken] = function () {
						return createRepositoryAccessLink(els);
					};
					if (addUrl) {
						tokens[addToken] = function () {
							const link = document.createElement('a');
							link.href = addUrl;
							link.textContent = addLabel;
							link.setAttribute(
								'data-ran-booster-credential-return-link',
								'add'
							);
							link.addEventListener('click', function () {
								captureReturnState(
									form,
									isLocked ? 'credential' : 'repository'
								);
							});
							return link;
						};
					}
					appendTemplateWithTokens(container, template, tokens);
				},
				focusTarget,
				announcement
			);
			dispatchRepositoryContextChanged(form, 'lookup');
			window.ranBoosterAnnounce(announcement, 'assertive');
		}

		function showCredentialFieldError(form, els, provider, data) {
			const label =
				typeof data?.credential_label === 'string' &&
				data.credential_label !== ''
					? data.credential_label
					: __('This credential', 'ran-booster');
			const reason = data?.reason || '';
			const expiredOn =
				typeof data?.expired_on === 'string' ? data.expired_on : '';
			const credentialId =
				typeof data?.credential_id === 'string'
					? data.credential_id
					: '';
			const editable = data?.credential_editable === true;
			const replaceUrl =
				editable && credentialId
					? buildCredentialActionUrl(
							provider?.credentials_url || '',
							'replace',
							{
								credentialId,
								returnPage: getCurrentCreatePageSlug(),
								returnRepository:
									els.repositoryInput?.value?.trim() || '',
							}
						)
					: '';
			const leadToken = '__ran_booster_credential_lead__';
			const replaceToken = '__ran_booster_replace_link__';
			let leadText;
			if (reason === 'credential_expired') {
				leadText = expiredOn
					? sprintf(
							/* translators: 1: credential label, 2: expiry date in YYYY-MM-DD format. */
							__('%1$s expired %2$s.', 'ran-booster'),
							label,
							expiredOn
						)
					: sprintf(
							/* translators: %s: credential label. */
							__('%s has expired.', 'ran-booster'),
							label
						);
			} else if (reason === 'credential_rejected') {
				leadText = sprintf(
					/* translators: %s: credential label. */
					__('%s was rejected.', 'ran-booster'),
					label
				);
			} else {
				const fallback =
					typeof data?.message === 'string' && data.message !== ''
						? data.message
						: __(
								'The selected credential is no longer available. Choose another.',
								'ran-booster'
							);
				setFieldValidityError(
					els.credentialInput,
					els.credentialError,
					function (container) {
						container.textContent = fallback;
					},
					els.credentialInput,
					fallback
				);
				dispatchRepositoryContextChanged(form, 'lookup');
				window.ranBoosterAnnounce(fallback, 'assertive');
				return;
			}

			const linkLabel = __('Replace it', 'ran-booster');
			const template = sprintf(
				/* translators: 1: bold credential failure lead, 2: "Replace it" link. */
				__('%1$s %2$s, or choose another.', 'ran-booster'),
				leadToken,
				replaceToken
			);
			const announcement = sprintf(
				/* translators: 1: bold credential failure lead, 2: "Replace it" link. */
				__('%1$s %2$s, or choose another.', 'ran-booster'),
				leadText,
				linkLabel
			);
			setFieldValidityError(
				els.credentialInput,
				els.credentialError,
				function (container) {
					const tokens = {};
					tokens[leadToken] = function () {
						const strong = document.createElement('strong');
						strong.textContent = leadText;
						return strong;
					};
					tokens[replaceToken] = function () {
						if (replaceUrl) {
							const link = document.createElement('a');
							link.href = replaceUrl;
							link.textContent = linkLabel;
							link.setAttribute(
								'data-ran-booster-credential-return-link',
								'replace'
							);
							link.setAttribute(
								'data-credential-id',
								credentialId
							);
							link.addEventListener('click', function () {
								captureReturnState(form, 'credential');
							});
							return link;
						}
						return document.createTextNode(linkLabel);
					};
					appendTemplateWithTokens(container, template, tokens);
				},
				els.credentialInput,
				announcement
			);
			dispatchRepositoryContextChanged(form, 'lookup');
			window.ranBoosterAnnounce(announcement, 'assertive');
		}

		function showInvalidFormatError(form, els, message) {
			const text =
				message ||
				__('Enter a repository in owner/repo format.', 'ran-booster');
			setFieldValidityError(
				els.repositoryInput,
				els.repositoryError,
				function (container) {
					container.textContent = text;
				},
				els.repositoryInput,
				text
			);
			dispatchRepositoryContextChanged(form, 'lookup');
			window.ranBoosterAnnounce(text, 'assertive');
		}

		function handleLookupFailure(
			form,
			els,
			provider,
			response,
			fallbackMode
		) {
			form?.setAttribute?.('data-ran-booster-repository-found', '0');
			const data =
				response && typeof response.data === 'object'
					? response.data
					: {};
			const reason = typeof data?.reason === 'string' ? data.reason : '';
			const field = typeof data?.field === 'string' ? data.field : '';

			const branchInput = findFormControl(
				form,
				'.ran-booster-branch-input'
			);
			const autoFilledInput = findFormControl(
				form,
				'.ran-booster-branch-auto-filled-input'
			);
			if (clearAutoFilledBranch(branchInput, autoFilledInput)) {
				notifyBranchAutoChange(form, branchInput);
			}

			clearLookupStatus(els);
			clearFieldValidityError(els.repositoryInput, els.repositoryError);
			clearFieldValidityError(els.credentialInput, els.credentialError);

			if (
				field === 'credential' ||
				reason === 'credential_rejected' ||
				reason === 'credential_expired'
			) {
				hideInlinePanel(form, els);
				showCredentialFieldError(form, els, provider, data);
				return;
			}

			if (
				reason === 'repository_not_found_or_no_access' &&
				field === 'repository'
			) {
				hideInlinePanel(form, els);
				showNotFoundFieldError(form, els, provider);
				return;
			}

			if (
				reason === 'invalid_repository_format' ||
				field === 'repository'
			) {
				hideInlinePanel(form, els);
				showInvalidFormatError(form, els, data?.message);
				return;
			}

			hideInlinePanel(form, els);
			showLookupNoticeError(els, getErrorMessage(response, fallbackMode));
			dispatchRepositoryContextChanged(form, 'lookup', {
				found: false,
				repository: null,
			});
		}

		function renderRepositories(
			form,
			els,
			items,
			query,
			activeMode,
			provider
		) {
			if (!els.list || !els.panelStatus) {
				return;
			}
			const state = getLookupState(form);
			const needle = (query || '').trim().toLowerCase();
			const filtered = items.filter(function (repository) {
				return (
					repository &&
					typeof repository.locator === 'string' &&
					repository.locator.toLowerCase().indexOf(needle) !== -1
				);
			});

			els.list.replaceChildren();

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
						(
							provider?.owner_label || __('owner', 'ran-booster')
						).toLowerCase()
					);
				} else if (activeMode === 'accessible' && state.lastOwner) {
					emptyMessage = sprintf(
						/* translators: %s: provider-specific repository owner label. */
						__(
							'No repositories were found for this %s.',
							'ran-booster'
						),
						(
							provider?.owner_label || __('owner', 'ran-booster')
						).toLowerCase()
					);
				}

				const text = state.partialResultMessage
					? emptyMessage + ' ' + state.partialResultMessage
					: emptyMessage;
				els.panelStatus.textContent = text;
				window.ranBoosterAnnounce(text, 'polite');
				return;
			}

			const statusText = repositoryResultStatus(
				filtered.length,
				state.partialResultMessage
			);
			els.panelStatus.textContent = statusText;
			window.ranBoosterAnnounce(statusText, 'polite');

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
					selectRepository(form, els, repository);
				});
				els.list.appendChild(button);
			});
		}

		function selectRepository(form, els, repository) {
			if (!form || !form.isConnected) {
				return;
			}
			const branchInput = findFormControl(
				form,
				'.ran-booster-branch-input'
			);
			const autoFilledInput = findFormControl(
				form,
				'.ran-booster-branch-auto-filled-input'
			);
			const hadManualBranch =
				Boolean(branchInput) &&
				branchInput.value.trim() !== '' &&
				!isBranchAutoFilled(branchInput, autoFilledInput);
			const manualBranchValue = hadManualBranch ? branchInput.value : '';
			const credentialId = els.credentialInput
				? els.credentialInput.value
				: '';
			const repositoryInput = applyRepositorySelection(form, repository, {
				credentialId: repository.credential_id || credentialId || '',
				updateProviderForm(targetForm) {
					updateProviderForm(targetForm, false);
				},
				selectCredential,
			});

			if (branchInput) {
				if (hadManualBranch) {
					branchInput.value = manualBranchValue;
					markBranchManuallyEdited(branchInput, autoFilledInput);
				} else {
					branchInput.value = '';
					applyAutoFilledBranch(
						branchInput,
						repository.default_branch || '',
						autoFilledInput
					);
					notifyBranchAutoChange(form, branchInput);
				}
			}

			hideInlinePanel(form, els);
			clearFieldValidityError(els.repositoryInput, els.repositoryError);
			clearFieldValidityError(els.credentialInput, els.credentialError);

			if (repositoryInput) {
				const state = getLookupState(form);
				state.hasRunForValue = repositoryInput.value.trim();
				state.lastMode = 'lookup';
				state.lastProvider = repository.provider || '';
				showLookupFound(form, els);
				dispatchRepositoryContextChanged(form, 'picker', {
					found: true,
					repository,
				});
				repositoryInput.focus?.();
			}
		}

		function runRepositoryLookup(form) {
			const provider = getFormProvider(form);
			const els = formLookupElements(form);
			if (!provider || !els.repositoryInput) {
				return;
			}

			const rawValue = els.repositoryInput.value.trim();
			const credentialId = els.credentialInput
				? els.credentialInput.value
				: '';
			const state = getLookupState(form);

			clearFieldValidityError(els.repositoryInput, els.repositoryError);
			clearFieldValidityError(els.credentialInput, els.credentialError);
			hideInlinePanel(form, els);

			if (!isValidRepositoryFormat(rawValue)) {
				form?.setAttribute?.('data-ran-booster-repository-found', '0');
				state.hasRunForValue = rawValue;
				state.lastMode = 'lookup';
				state.lastProvider = provider.code;
				clearLookupStatus(els);
				showInvalidFormatError(form, els);
				return;
			}

			const sequence = ++requestSequence;
			const lookupSequence = ++singleLookupSequence;
			const providerCode = provider.code;
			state.hasRunForValue = rawValue;
			state.lastMode = 'lookup';
			state.lastProvider = providerCode;
			showLookupBusy(els);

			requestRepositoryList(
				{
					action: settings.action || 'ran_booster_list_repositories',
					nonce: settings.nonce || '',
					mode: 'lookup',
					repository: rawValue,
					credential_id: credentialId || '',
					provider: providerCode,
				},
				function (response) {
					const currentProvider = getFormProvider(form);
					const currentRepository = els.repositoryInput
						? els.repositoryInput.value.trim()
						: '';
					if (
						sequence !== requestSequence ||
						lookupSequence !== singleLookupSequence ||
						currentRepository !== rawValue ||
						!currentProvider ||
						currentProvider.code !== providerCode
					) {
						return;
					}
					if (
						!response ||
						response.success !== true ||
						!response.data?.repository
					) {
						handleLookupFailure(
							form,
							els,
							currentProvider,
							response,
							'lookup'
						);
						return;
					}

					const repo = response.data.repository;
					if (repo.provider !== providerCode) {
						form?.setAttribute?.(
							'data-ran-booster-repository-found',
							'0'
						);
						showLookupNoticeError(
							els,
							__(
								'The Git provider returned invalid results.',
								'ran-booster'
							)
						);
						dispatchRepositoryContextChanged(form, 'lookup', {
							found: false,
							repository: null,
						});
						return;
					}

					const identityInput = findFormControl(
						form,
						'.ran-booster-provider-repository-id-input'
					);
					const identitySourceInput = findFormControl(
						form,
						'.ran-booster-provider-repository-identity-source-input'
					);
					const branchInput = findFormControl(
						form,
						'.ran-booster-branch-input'
					);
					const autoFilledInput = findFormControl(
						form,
						'.ran-booster-branch-auto-filled-input'
					);

					if (identityInput) {
						identityInput.value = repo.provider_repository_id || '';
					}
					if (identitySourceInput) {
						identitySourceInput.value = 'picker';
					}
					if (
						applyAutoFilledBranch(
							branchInput,
							repo.default_branch || '',
							autoFilledInput
						)
					) {
						notifyBranchAutoChange(form, branchInput);
					}

					showLookupFound(form, els);
					dispatchRepositoryContextChanged(form, 'lookup', {
						found: true,
						repository: repo,
					});
				},
				function (response) {
					const currentProvider = getFormProvider(form);
					const currentRepository = els.repositoryInput
						? els.repositoryInput.value.trim()
						: '';
					if (
						sequence !== requestSequence ||
						lookupSequence !== singleLookupSequence ||
						currentRepository !== rawValue ||
						!currentProvider ||
						currentProvider.code !== providerCode
					) {
						return;
					}
					handleLookupFailure(
						form,
						els,
						currentProvider,
						response,
						'lookup'
					);
				}
			);
		}

		function loadRepositories(
			form,
			mode,
			owner,
			credentialId,
			initialFilter
		) {
			const provider = getFormProvider(form);
			const els = formLookupElements(form);
			if (!provider || !els.panel || !els.list) {
				return;
			}
			if (!provider.browse) {
				showLookupNoticeError(
					els,
					__(
						'This Git provider does not support browsing.',
						'ran-booster'
					)
				);
				return;
			}

			const sequence = ++requestSequence;
			const providerCode = provider.code;
			const normalizedOwner =
				typeof owner === 'string' ? owner.trim() : '';
			const state = getLookupState(form);
			state.hasRunForValue = els.repositoryInput
				? els.repositoryInput.value.trim()
				: '';
			state.lastMode = mode;
			state.lastOwner = normalizedOwner;
			state.lastProvider = providerCode;
			state.loadedRepositories = null;
			state.partialResultMessage = '';

			form?.setAttribute?.('data-ran-booster-repository-found', '0');
			clearLookupStatus(els);
			clearFieldValidityError(els.repositoryInput, els.repositoryError);
			clearFieldValidityError(els.credentialInput, els.credentialError);

			els.panel.hidden = false;
			if (els.closeButton) {
				els.closeButton.hidden = false;
			}
			setRepositoryPickerLoading(els.list, true);
			els.list.replaceChildren();
			if (els.search) {
				els.search.value =
					typeof initialFilter === 'string' ? initialFilter : '';
				els.search.disabled = true;
			}
			const checkingText = __('Checking repository…', 'ran-booster');
			if (els.panelStatus) {
				els.panelStatus.textContent = checkingText;
			}
			window.ranBoosterAnnounce(checkingText, 'polite');

			requestRepositoryList(
				{
					action: settings.action || 'ran_booster_list_repositories',
					nonce: settings.nonce || '',
					mode,
					owner: normalizedOwner,
					credential_id: credentialId || '',
					provider: providerCode,
				},
				function (response) {
					const currentProvider = getFormProvider(form);
					if (
						sequence !== requestSequence ||
						!currentProvider ||
						providerCode !== currentProvider.code
					) {
						return;
					}

					setRepositoryPickerLoading(els.list, false);

					if (!response || response.success !== true) {
						handleLookupFailure(
							form,
							els,
							currentProvider,
							response,
							mode
						);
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
						hideInlinePanel(form, els);
						showLookupNoticeError(
							els,
							__(
								'The Git provider returned invalid results.',
								'ran-booster'
							)
						);
						return;
					}

					state.loadedRepositories = result;
					state.partialResultMessage =
						data.partial === true &&
						typeof data.message === 'string'
							? data.message
							: '';
					if (els.search) {
						els.search.disabled = false;
					}
					renderRepositories(
						form,
						els,
						result,
						els.search ? els.search.value : '',
						mode,
						currentProvider
					);
				},
				function (response) {
					const currentProvider = getFormProvider(form);
					if (
						sequence !== requestSequence ||
						!currentProvider ||
						providerCode !== currentProvider.code
					) {
						return;
					}
					setRepositoryPickerLoading(els.list, false);
					handleLookupFailure(
						form,
						els,
						currentProvider,
						response,
						mode
					);
				}
			);
		}

		function triggerLookupAction(form) {
			const provider = getFormProvider(form);
			const els = formLookupElements(form);
			if (!provider || !els.repositoryInput) {
				return;
			}
			const value = els.repositoryInput.value.trim();
			const credentialId = els.credentialInput
				? els.credentialInput.value
				: '';
			const trailingOwner = normalizeTrailingSlashOwner(value);

			if (value && value.includes('/') && !trailingOwner) {
				runRepositoryLookup(form);
				return;
			}

			const owner = trailingOwner || value;
			if (owner && provider.browse) {
				loadRepositories(
					form,
					credentialId ? 'accessible' : 'public',
					owner,
					credentialId,
					''
				);
				return;
			}

			if (credentialId && provider.browse) {
				loadRepositories(form, 'accessible', '', credentialId, '');
				return;
			}

			form?.setAttribute?.('data-ran-booster-repository-found', '0');
			const state = getLookupState(form);
			state.hasRunForValue = value;
			state.lastMode = 'lookup';
			state.lastProvider = provider.code;
			clearLookupStatus(els);
			hideInlinePanel(form, els);
			showInvalidFormatError(form, els);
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

		function getErrorMessage(response, activeMode) {
			let fallback = __(
				'Repository lookup failed. Please try again.',
				'ran-booster'
			);
			if (activeMode === 'public') {
				fallback = __(
					'Public repositories could not be loaded. Check the owner name and try again.',
					'ran-booster'
				);
			} else if (activeMode === 'accessible') {
				fallback = __(
					'Repositories could not be loaded. Check the selected access profile and try again.',
					'ran-booster'
				);
			}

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

			const branchListButton = findFormControl(
				form,
				'[data-ran-booster-branch-list]'
			);
			if (branchListButton) {
				const listSupported = Boolean(
					provider && provider.list_branches
				);
				branchListButton.hidden = !listSupported;
				branchListButton.disabled = !listSupported;
				if (!listSupported || clearSelection) {
					const branchField = branchListButton.closest?.(
						'[data-ran-booster-branch-field]'
					);
					const branchPanel = branchField?.querySelector?.(
						'[data-ran-booster-branch-picker-panel]'
					);
					if (branchPanel) {
						branchPanel.hidden = true;
					}
				}
			}

			updateDeploymentPolicyAvailability(form, provider);

			updateProviderTrustNotice(form, provider);

			updateCredentialHint(form, provider);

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
				form?.setAttribute?.('data-ran-booster-repository-found', '0');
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

				const els = formLookupElements(form);
				const state = getLookupState(form);
				state.hasRunForValue = null;
				state.lastMode = null;
				state.lastOwner = '';
				state.lastProvider = '';
				const branchInput = findFormControl(
					form,
					'.ran-booster-branch-input'
				);
				const autoFilledInput = findFormControl(
					form,
					'.ran-booster-branch-auto-filled-input'
				);
				if (clearAutoFilledBranch(branchInput, autoFilledInput)) {
					notifyBranchAutoChange(form, branchInput);
				}
				clearLookupStatus(els);
				clearFieldValidityError(
					els.repositoryInput,
					els.repositoryError
				);
				clearFieldValidityError(
					els.credentialInput,
					els.credentialError
				);
				hideInlinePanel(form, els);
				dispatchRepositoryContextChanged(form, 'provider', {
					found: false,
					repository: null,
				});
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

		function restoreReturnFromCredentialScreen(form) {
			if (
				!form ||
				form.getAttribute('data-ran-booster-package-create') !== '1'
			) {
				return;
			}

			let url;
			try {
				url = new URL(window.location.href);
			} catch {
				return;
			}
			const page = getCurrentCreatePageSlug();
			const returnMode = url.searchParams.get('return_mode') || '';
			const isReplaceReturn = returnMode === 'replace';
			const savedCredentialId = isReplaceReturn
				? ''
				: url.searchParams.get('credential_saved') || '';
			const retryLookupParam =
				url.searchParams.get('retry_lookup') === '1';
			const savedState = readInstallReturnState(pickerStorage);

			if (savedState && savedState.page === page) {
				clearInstallReturnState(pickerStorage);

				const providerInput = findFormControl(
					form,
					'.ran-booster-provider-input'
				);
				const repositoryInput = findFormControl(
					form,
					'.ran-booster-repository-input'
				);
				const credentialInput = findFormControl(
					form,
					'.ran-booster-credential-input'
				);
				const branchInput = findFormControl(
					form,
					'.ran-booster-branch-input'
				);
				const subdirectoryInput = findFormControl(
					form,
					'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
				);
				const policyInput = findFormControl(
					form,
					'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
				);
				const dryRunInput = form.querySelector(
					'input[type="checkbox"][name="ran_booster[dry-run]"]'
				);

				if (
					providerInput &&
					savedState.provider &&
					providerInput.options
				) {
					const hasOption = Array.from(providerInput.options).some(
						function (option) {
							return option.value === savedState.provider;
						}
					);
					if (hasOption) {
						providerInput.value = savedState.provider;
						updateProviderForm(form, false);
					}
				}
				if (repositoryInput && savedState.repository) {
					repositoryInput.value = savedState.repository;
				}
				if (branchInput && savedState.branch) {
					branchInput.value = savedState.branch;
				}
				if (subdirectoryInput && savedState.subdirectory) {
					subdirectoryInput.value = savedState.subdirectory;
				}
				if (policyInput && savedState.deploymentPolicy) {
					policyInput.value = savedState.deploymentPolicy;
				}
				if (dryRunInput && !dryRunInput.disabled) {
					dryRunInput.checked = savedState.dryRun;
				}
				const targetCredential =
					savedCredentialId || savedState.credentialId;
				const activeProvider = getFormProvider(form);
				if (credentialInput && activeProvider) {
					selectCredential(
						credentialInput,
						activeProvider.code,
						targetCredential
					);
				}

				dispatchRepositoryContextChanged(form, 'restore');

				const focusControl =
					savedState.focusField === 'credential'
						? credentialInput
						: repositoryInput;
				if (focusControl && typeof focusControl.focus === 'function') {
					focusControl.focus();
				}

				if (
					retryLookupParam &&
					savedState.retryLookup &&
					repositoryInput &&
					repositoryInput.value.trim()
				) {
					triggerLookupAction(form);
				}
			} else if (retryLookupParam) {
				const repositoryInput = findFormControl(
					form,
					'.ran-booster-repository-input'
				);
				const credentialInput = findFormControl(
					form,
					'.ran-booster-credential-input'
				);
				const activeProvider = getFormProvider(form);
				if (
					!isReplaceReturn &&
					savedCredentialId &&
					credentialInput &&
					activeProvider
				) {
					selectCredential(
						credentialInput,
						activeProvider.code,
						savedCredentialId
					);
				}
				if (repositoryInput && repositoryInput.value.trim()) {
					triggerLookupAction(form);
				}
			}

			if (
				(url.searchParams.has('credential_saved') ||
					retryLookupParam ||
					url.searchParams.has('return_mode') ||
					url.searchParams.has('return_repository')) &&
				typeof window.history?.replaceState === 'function'
			) {
				url.searchParams.delete('credential_saved');
				url.searchParams.delete('retry_lookup');
				url.searchParams.delete('return_mode');
				url.searchParams.delete('return_repository');
				window.history.replaceState(
					window.history.state,
					'',
					url.toString()
				);
			}
		}

		document
			.querySelectorAll('.ran-booster-provider-input')
			.forEach(function (providerInput) {
				const form = providerInput.form;

				if (!form) {
					return;
				}

				const defaultSubmit = form.querySelector(
					'[data-ran-booster-default-submit]'
				);
				if (defaultSubmit) {
					defaultSubmit.remove();
				}
				const lookupButton = form.querySelector(
					'.ran-booster-open-repository-picker[data-ran-booster-repository-lookup]'
				);
				if (lookupButton && lookupButton.type === 'submit') {
					lookupButton.type = 'button';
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
				const isCredential = input.classList.contains(
					'ran-booster-credential-input'
				);
				if (isBranch) {
					syncBranchChangePreview(input);
					input.addEventListener(
						'input',
						function () {
							clearFieldErrorAndSummary(
								input,
								'ran-booster-repository-branch-error',
								'branch'
							);
							syncBranchChangePreview(input);
						},
						{ signal: listeners.signal }
					);
				}
				input.addEventListener(
					'change',
					function () {
						if (isBranch) {
							clearFieldErrorAndSummary(
								input,
								'ran-booster-repository-branch-error',
								'branch'
							);
							syncBranchChangePreview(input);
						}
						if (isCredential && input.form) {
							const form = input.form;
							const els = formLookupElements(form);
							const state = getLookupState(form);
							clearFieldValidityError(
								els.credentialInput,
								els.credentialError
							);
							const currentRepo = els.repositoryInput
								? els.repositoryInput.value.trim()
								: '';
							const currentProvider = getFormProvider(form);
							// Changing Repository access re-runs the lookup in place whenever a lookup has already run for the current repository value.
							if (
								state.hasRunForValue !== null &&
								state.hasRunForValue === currentRepo &&
								currentProvider &&
								state.lastProvider === currentProvider.code
							) {
								triggerLookupAction(form);
							}
						}
						dispatchRepositoryContextChanged(
							input.form,
							isCredential ? 'credential' : 'branch'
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
					clearFieldErrorAndSummary(
						subdirectoryInput,
						'ran-booster-repository-subdirectory-error',
						'subdirectory'
					);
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
			.querySelectorAll('.ran-booster-branch-input')
			.forEach(function (branchInput) {
				branchInput.addEventListener(
					'input',
					function () {
						const form = branchInput.form;
						const autoFilledInput = form
							? findFormControl(
									form,
									'.ran-booster-branch-auto-filled-input'
								)
							: null;
						markBranchManuallyEdited(branchInput, autoFilledInput);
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
						if (!form) {
							return;
						}
						++singleLookupSequence;
						form.setAttribute?.(
							'data-ran-booster-repository-found',
							'0'
						);
						const identityInput = form.querySelector(
							'.ran-booster-provider-repository-id-input'
						);
						const identitySourceInput = form.querySelector(
							'.ran-booster-provider-repository-identity-source-input'
						);

						if (identityInput) {
							identityInput.value = '';
						}
						if (identitySourceInput) {
							identitySourceInput.value = 'manual';
						}

						const els = formLookupElements(form);
						const state = getLookupState(form);
						state.hasRunForValue = null;
						state.lastMode = null;
						state.lastOwner = '';
						const branchInput = findFormControl(
							form,
							'.ran-booster-branch-input'
						);
						const autoFilledInput = findFormControl(
							form,
							'.ran-booster-branch-auto-filled-input'
						);
						if (
							clearAutoFilledBranch(branchInput, autoFilledInput)
						) {
							notifyBranchAutoChange(form, branchInput);
						}
						clearFieldErrorAndSummary(
							els.repositoryInput,
							'ran-booster-repository-name-error',
							'repository',
							els.repositoryError
						);
						clearLookupStatus(els);
						dispatchRepositoryContextChanged(form, 'repository', {
							found: false,
							repository: null,
						});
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

		document
			.querySelectorAll('[data-ran-booster-repository-lookup]')
			.forEach(function (lookupButton) {
				const form = lookupButton.form;
				if (!form) {
					return;
				}
				const els = formLookupElements(form);

				// Sync customValidity and lookup state when a server-rendered no-JS lookup result is already present on load.
				const hasServerRepoError =
					els.repositoryInput &&
					els.repositoryInput.getAttribute('aria-invalid') === 'true';
				const hasServerCredError =
					els.credentialInput &&
					els.credentialInput.getAttribute('aria-invalid') === 'true';
				const hasServerFound =
					form.getAttribute('data-ran-booster-repository-found') ===
					'1';
				if (
					hasServerRepoError ||
					hasServerCredError ||
					hasServerFound
				) {
					const initialState = getLookupState(form);
					const initialProvider = getFormProvider(form);
					if (initialProvider) {
						initialState.hasRunForValue = els.repositoryInput
							? els.repositoryInput.value.trim()
							: '';
						initialState.lastMode = 'lookup';
						initialState.lastProvider = initialProvider.code;
					}
				}
				if (
					hasServerRepoError &&
					typeof els.repositoryInput.setCustomValidity === 'function'
				) {
					const serverError =
						els.repositoryError?.textContent?.trim() ||
						__('Invalid repository.', 'ran-booster');
					els.repositoryInput.setCustomValidity(serverError);
					dispatchRepositoryContextChanged(form, 'lookup');
				}
				if (
					hasServerCredError &&
					typeof els.credentialInput.setCustomValidity === 'function'
				) {
					const serverCredError =
						els.credentialError?.textContent?.trim() ||
						__('Invalid credential.', 'ran-booster');
					els.credentialInput.setCustomValidity(serverCredError);
					dispatchRepositoryContextChanged(form, 'lookup');
				}

				// Bind server-rendered credential focus links so clicking moves focus smoothly to Repository access.
				form.querySelectorAll(
					'[data-ran-booster-focus-credential]'
				).forEach(function (link) {
					link.addEventListener(
						'click',
						function (event) {
							if (els.credentialInput) {
								event.preventDefault();
								els.credentialInput.focus();
							}
						},
						{ signal: listeners.signal }
					);
				});

				// Bind server-rendered credential return links (from no-JS round-trip) so JS captures state too.
				form.querySelectorAll(
					'[data-ran-booster-credential-return-link]'
				).forEach(function (link) {
					link.addEventListener(
						'click',
						function () {
							const kind = link.getAttribute(
								'data-ran-booster-credential-return-link'
							);
							captureReturnState(
								form,
								kind === 'replace' ? 'credential' : 'repository'
							);
						},
						{ signal: listeners.signal }
					);
				});

				lookupButton.addEventListener(
					'click',
					function (event) {
						event.preventDefault();
						triggerLookupAction(form);
					},
					{ signal: listeners.signal }
				);

				if (els.search) {
					els.search.addEventListener(
						'input',
						function () {
							const state = getLookupState(form);
							const provider = getFormProvider(form);
							if (provider) {
								repositoryPickerProviderState(
									pickerState,
									provider.code
								).filter = els.search.value;
								writeRepositoryPickerState(
									pickerStorage,
									pickerState
								);
							}
							if (state.loadedRepositories !== null) {
								renderRepositories(
									form,
									els,
									state.loadedRepositories,
									els.search.value,
									state.lastMode || 'public',
									provider
								);
							}
						},
						{ signal: listeners.signal }
					);
				}

				if (els.closeButton) {
					els.closeButton.addEventListener(
						'click',
						function () {
							requestSequence += 1;
							hideInlinePanel(form, els);
							els.repositoryInput?.focus?.();
						},
						{ signal: listeners.signal }
					);
				}

				initConnectSelect(form, listeners.signal, {
					lookup: triggerLookupAction,
					validate: validatePackageForm,
				});
				restoreReturnFromCredentialScreen(form);
			});

		initBranchFieldTools(listeners);
		initPackageFormValidation(listeners);
	}

	function initPackageFormValidation(listeners) {
		const nonValidationSubmitterSelector =
			'[data-ran-booster-repository-lookup], [name="ran_booster[select_repository]"], [data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[select_branch]"], [name="ran_booster[cancel_branch_switch]"]';
		const editTriggerSelector =
			'#ran-booster-package-settings-save, [data-ran-booster-package-settings-save], [data-ran-booster-branch-switch-trigger], [name="ran_booster[switch_branch]"]';
		const captureRoot =
			typeof window !== 'undefined' &&
			typeof window.addEventListener === 'function'
				? window
				: document;

		captureRoot.addEventListener(
			'submit',
			function (event) {
				const form = event.target;
				if (
					!form ||
					(form.id !== 'ran-booster-package-create-form' &&
						form.id !== 'ran-booster-package-edit-form')
				) {
					return;
				}
				if (
					event.submitter?.matches?.(nonValidationSubmitterSelector)
				) {
					return;
				}
				if (!validatePackageForm(form)) {
					event.preventDefault();
					event.stopPropagation?.();
					event.stopImmediatePropagation?.();
				}
			},
			{ signal: listeners.signal, capture: true }
		);

		captureRoot.addEventListener(
			'click',
			function (event) {
				const triggerBtn = event.target?.closest?.(editTriggerSelector);
				if (!triggerBtn || triggerBtn.disabled) {
					return;
				}
				const form =
					triggerBtn.form ||
					document.getElementById?.(
						triggerBtn.getAttribute?.('form') ||
							'ran-booster-package-edit-form'
					);
				if (!form || form.id !== 'ran-booster-package-edit-form') {
					return;
				}
				if (!validatePackageForm(form)) {
					event.preventDefault();
					event.stopPropagation?.();
					event.stopImmediatePropagation?.();
				}
			},
			{ signal: listeners.signal, capture: true }
		);

		captureRoot.addEventListener(
			'htmx:beforeRequest',
			function (event) {
				const elt = event.detail?.elt || event.target;
				const isEditSave = Boolean(
					elt?.matches?.(
						editTriggerSelector + ', #ran-booster-package-edit-form'
					)
				);
				if (!isEditSave) {
					return;
				}
				const form =
					elt.id === 'ran-booster-package-edit-form'
						? elt
						: elt.form ||
							document.getElementById?.(
								elt.getAttribute?.('form') ||
									'ran-booster-package-edit-form'
							);
				if (!form || form.id !== 'ran-booster-package-edit-form') {
					return;
				}
				if (!validatePackageForm(form)) {
					event.preventDefault();
					event.stopPropagation?.();
					event.stopImmediatePropagation?.();
				}
			},
			{ signal: listeners.signal, capture: true }
		);

		document.addEventListener(
			'ran-booster:package-source-changed',
			function (event) {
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
				const subdirectoryInput = findFormControl(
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
				if (subdirectoryInput) {
					clearFieldErrorAndSummary(
						subdirectoryInput,
						'ran-booster-repository-subdirectory-error',
						'subdirectory'
					);
				}
			},
			{ signal: listeners.signal }
		);
	}

	// Append a server-generated same-origin http(s) Credentials link using safe DOM APIs.
	function appendCredentialLink(target, credentialLink) {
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
	}

	function formatBranchErrorMessage(data, fallback) {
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
					? ' ' + data.message_suffix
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

	function buildBranchRequestParams(form, field, branchInput, action, nonce) {
		const params = new URLSearchParams();
		params.set('action', action);
		params.set('nonce', nonce);
		params.set(
			'context',
			field.getAttribute?.('data-ran-booster-branch-context') || 'create'
		);
		params.set(
			'package_type',
			field.getAttribute?.('data-ran-booster-branch-package-type') ||
				'plugin'
		);

		const copyField = function (name, selector) {
			const el = findFormControl(form, selector);
			if (el && typeof el.value === 'string') {
				params.set(name, el.value);
			}
		};

		copyField(
			'provider',
			'.ran-booster-provider-input, [name="ran_booster[provider]"]'
		);
		copyField(
			'repository',
			'.ran-booster-repository-input, [name="ran_booster[repository]"]'
		);
		copyField(
			'credential_id',
			'.ran-booster-credential-input, [name="ran_booster[credential_id]"]'
		);
		copyField(
			'expected_credential_id',
			'input[name="ran_booster[expected_credential_id]"]'
		);
		copyField(
			'provider_repository_id',
			'.ran-booster-provider-repository-id-input, input[name="ran_booster[provider_repository_id]"]'
		);
		copyField(
			'provider_repository_identity_source',
			'.ran-booster-provider-repository-identity-source-input, input[name="ran_booster[provider_repository_identity_source]"]'
		);
		copyField(
			'expected_source_revision',
			'input[name="ran_booster[expected_source_revision]"]'
		);
		copyField('file', 'input[name="ran_booster[file]"]');
		copyField('stylesheet', 'input[name="ran_booster[stylesheet]"]');
		copyField(
			'subdirectory',
			'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]'
		);
		copyField(
			'deployment_policy',
			'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
		);
		params.set(
			'branch',
			branchInput && typeof branchInput.value === 'string'
				? branchInput.value.trim()
				: ''
		);

		return params;
	}

	function renderBranchPickerRows(
		listEl,
		statusEl,
		branches,
		defaultBranch,
		filterValue,
		partialMessage,
		formAttr
	) {
		if (!listEl) {
			return;
		}
		listEl.replaceChildren();
		const query = (filterValue || '').trim().toLowerCase();
		const filtered = branches.filter(function (name) {
			return !query || name.toLowerCase().includes(query);
		});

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

		filtered.forEach(function (branchName) {
			const li = document.createElement('li');
			li.className =
				'ran-booster-repository-picker__item-row ran-booster-branch-picker__row';
			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className =
				'ran-booster-repository-picker__item ran-booster-branch-picker__item';
			btn.setAttribute('data-ran-booster-branch-option', branchName);
			if (formAttr) {
				btn.setAttribute('form', formAttr);
			}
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

	function initBranchFieldTools(listeners) {
		const config = window.ranBoosterRepoPicker;
		if (
			!config ||
			!config.ajaxUrl ||
			!config.branchNonce ||
			typeof window.fetch !== 'function'
		) {
			return;
		}

		document
			.querySelectorAll('[data-ran-booster-branch-field]')
			.forEach(function (field) {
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
				const formAttr = branchInput.getAttribute?.('form') || '';

				let loadedBranches = null;
				let loadedDefault = '';
				let loadedPartialMessage = '';
				let listSeq = 0;
				let lookupSeq = 0;
				const lookupDefaultLabel = lookupButton?.textContent || '';
				const listDefaultLabel = listButton?.textContent || '';

				function setLookupStatus(kind, message, credentialLink = null) {
					if (!lookupStatus) {
						return;
					}
					lookupStatus.classList?.remove?.('is-ok', 'is-error');
					if (kind === 'clear' || !message) {
						lookupStatus.textContent = '';
						lookupStatus.hidden = true;
						return;
					}
					const isError = kind === 'error';
					lookupStatus.classList?.add?.(
						isError ? 'is-error' : 'is-ok'
					);
					lookupStatus.textContent = message;
					if (kind === 'error') {
						appendCredentialLink(lookupStatus, credentialLink);
					}
					lookupStatus.hidden = false;
					window.ranBoosterAnnounce?.(
						message,
						isError ? 'assertive' : 'polite',
						lookupStatus
					);
				}

				function selectBranch(branchName) {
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
					if (panel) {
						panel.hidden = true;
					}
					branchInput.focus?.();
				}

				function setBranchTriggerBusy(button, busy, label) {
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
				}

				if (lookupButton && config.branchLookupAction) {
					lookupButton.addEventListener(
						'click',
						async function (event) {
							event.preventDefault();
							if (
								lookupButton.getAttribute?.('aria-disabled') ===
								'true'
							) {
								return;
							}
							const seq = ++lookupSeq;
							const originalLabel = lookupButton.textContent;
							const busyLabel =
								lookupButton.getAttribute?.(
									'data-ran-booster-busy-label'
								) || __('Looking up…', 'ran-booster');
							setBranchTriggerBusy(lookupButton, true, busyLabel);
							setLookupStatus('clear', '');

							try {
								const response = await window.fetch(
									config.ajaxUrl,
									{
										method: 'POST',
										credentials: 'same-origin',
										headers: {
											'Content-Type':
												'application/x-www-form-urlencoded; charset=UTF-8',
										},
										body: buildBranchRequestParams(
											form,
											field,
											branchInput,
											config.branchLookupAction,
											config.branchNonce
										).toString(),
									}
								);
								const payload = await response
									.json()
									.catch(function () {
										return null;
									});
								if (seq !== lookupSeq) {
									return;
								}
								if (
									!response.ok ||
									!payload ||
									payload.success !== true
								) {
									setLookupStatus(
										'error',
										formatBranchErrorMessage(
											payload?.data,
											__(
												'The branch could not be checked. Try again later.',
												'ran-booster'
											)
										),
										payload?.data?.credential_link
									);
									return;
								}
								const data = payload.data || {};
								if (
									typeof data.branch === 'string' &&
									data.branch &&
									!branchInput.value.trim()
								) {
									branchInput.value = data.branch;
									branchInput.dispatchEvent?.(
										new Event('input', { bubbles: true })
									);
									syncBranchChangePreview(branchInput);
								}
								const resolvedBranch =
									typeof data.branch === 'string' &&
									data.branch.trim()
										? data.branch.trim()
										: branchInput.value.trim();
								const shortCommit =
									typeof data.short_commit === 'string' &&
									/^[a-f0-9]{7,64}$/i.test(
										data.short_commit.trim()
									)
										? data.short_commit.trim().slice(0, 7)
										: '';
								if (resolvedBranch && shortCommit) {
									branchInput.setAttribute?.(
										'data-ran-booster-branch-short-commit',
										shortCommit
									);
									branchInput.setAttribute?.(
										'data-ran-booster-branch-commit-ref',
										resolvedBranch
									);
								} else {
									branchInput.removeAttribute?.(
										'data-ran-booster-branch-short-commit'
									);
									branchInput.removeAttribute?.(
										'data-ran-booster-branch-commit-ref'
									);
								}
								setLookupStatus(
									'ok',
									typeof data.message === 'string' &&
										data.message
										? data.message
										: __(
												'Branch verified on the Git provider.',
												'ran-booster'
											)
								);
							} catch {
								if (seq !== lookupSeq) {
									return;
								}
								setLookupStatus(
									'error',
									__(
										'The Git provider could not be reached. Try again later.',
										'ran-booster'
									)
								);
							} finally {
								if (seq === lookupSeq) {
									setBranchTriggerBusy(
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
						async function (event) {
							event.preventDefault();
							if (
								listButton.getAttribute?.('aria-disabled') ===
								'true'
							) {
								return;
							}
							const seq = ++listSeq;
							const originalLabel = listButton.textContent;
							const busyLabel =
								listButton.getAttribute?.(
									'data-ran-booster-busy-label'
								) || __('Listing…', 'ran-booster');
							setBranchTriggerBusy(listButton, true, busyLabel);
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
								const response = await window.fetch(
									config.ajaxUrl,
									{
										method: 'POST',
										credentials: 'same-origin',
										headers: {
											'Content-Type':
												'application/x-www-form-urlencoded; charset=UTF-8',
										},
										body: buildBranchRequestParams(
											form,
											field,
											branchInput,
											config.branchListAction,
											config.branchNonce
										).toString(),
									}
								);
								const payload = await response
									.json()
									.catch(function () {
										return null;
									});
								if (seq !== listSeq) {
									return;
								}
								listEl.classList?.remove?.('is-checking');
								if (
									!response.ok ||
									!payload ||
									payload.success !== true
								) {
									loadedBranches = null;
									listEl.hidden = true;
									if (listStatus) {
										const errorMessage =
											formatBranchErrorMessage(
												payload?.data,
												__(
													'Booster could not list branches. Type a branch name directly or try again later.',
													'ran-booster'
												)
											);
										listStatus.classList?.add?.('is-error');
										listStatus.textContent = errorMessage;
										appendCredentialLink(
											listStatus,
											payload?.data?.credential_link
										);
										listStatus.hidden = false;
										window.ranBoosterAnnounce?.(
											errorMessage,
											'assertive',
											listStatus
										);
									}
									return;
								}
								const data = payload.data || {};
								loadedBranches = Array.isArray(data.branches)
									? data.branches.filter(function (b) {
											return typeof b === 'string' && b;
										})
									: [];
								loadedDefault =
									typeof data.default_branch === 'string'
										? data.default_branch
										: '';
								loadedPartialMessage =
									typeof data.message === 'string'
										? data.message
										: '';
								if (filterInput) {
									filterInput.value = '';
								}
								renderBranchPickerRows(
									listEl,
									listStatus,
									loadedBranches,
									loadedDefault,
									'',
									loadedPartialMessage,
									formAttr
								);
								filterInput?.focus?.();
							} catch {
								if (seq !== listSeq) {
									return;
								}
								listEl.classList?.remove?.('is-checking');
								loadedBranches = null;
								listEl.hidden = true;
								if (listStatus) {
									const errorMessage = __(
										'The Git provider could not be reached. Type a branch name directly or try again later.',
										'ran-booster'
									);
									listStatus.classList?.add?.('is-error');
									listStatus.textContent = errorMessage;
									listStatus.hidden = false;
									window.ranBoosterAnnounce?.(
										errorMessage,
										'assertive',
										listStatus
									);
								}
							} finally {
								if (seq === listSeq) {
									setBranchTriggerBusy(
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

				if (filterInput && listEl) {
					filterInput.addEventListener(
						'input',
						function () {
							if (loadedBranches === null) {
								// Server-rendered no-JS rows present on load: harvest them once for live filtering.
								loadedBranches = Array.from(
									listEl.querySelectorAll(
										'[data-ran-booster-branch-option]'
									)
								).map(function (btn) {
									const name =
										btn.getAttribute(
											'data-ran-booster-branch-option'
										) || '';
									if (
										btn.querySelector?.(
											'.ran-booster-branch-picker__default'
										)
									) {
										loadedDefault = name;
									}
									return name;
								});
							}
							renderBranchPickerRows(
								listEl,
								listStatus,
								loadedBranches,
								loadedDefault,
								filterInput.value,
								loadedPartialMessage,
								formAttr
							);
						},
						{ signal: listeners.signal }
					);
				}

				if (panel) {
					panel.addEventListener(
						'click',
						function (event) {
							const option = event.target?.closest?.(
								'[data-ran-booster-branch-option]'
							);
							if (!option) {
								return;
							}
							event.preventDefault();
							const branchName =
								option.getAttribute?.(
									'data-ran-booster-branch-option'
								) || '';
							if (branchName) {
								selectBranch(branchName);
							}
						},
						{ signal: listeners.signal }
					);
					panel.addEventListener(
						'keydown',
						function (event) {
							if (event.key === 'Escape') {
								event.preventDefault();
								panel.hidden = true;
								branchInput.focus?.();
							}
						},
						{ signal: listeners.signal }
					);
				}

				if (closeButton && panel) {
					closeButton.addEventListener(
						'click',
						function () {
							panel.hidden = true;
							branchInput.focus?.();
						},
						{ signal: listeners.signal }
					);
				}

				form.addEventListener(
					'ran-booster:repository-context-changed',
					function (event) {
						const reason = event.detail?.reason || '';
						if (
							reason === 'provider' ||
							reason === 'repository' ||
							reason === 'credential'
						) {
							branchInput.removeAttribute?.(
								'data-ran-booster-branch-short-commit'
							);
							branchInput.removeAttribute?.(
								'data-ran-booster-branch-commit-ref'
							);
							listSeq += 1;
							lookupSeq += 1;
							loadedBranches = null;
							loadedDefault = '';
							loadedPartialMessage = '';
							if (listEl) {
								listEl.classList?.remove?.('is-checking');
							}
							if (lookupButton && lookupDefaultLabel) {
								setBranchTriggerBusy(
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
								setBranchTriggerBusy(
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
