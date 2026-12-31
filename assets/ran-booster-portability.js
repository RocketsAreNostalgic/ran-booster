/**
 * Transporter (Portability) Blueprint export, mode chooser, HTMX credential refresh, and import apply UI.
 * Owns `.ran-booster-portability` flows, `[data-portability-export-form]`, and `[data-portability-preview]` state.
 */
(function () {
	'use strict';
	const { __, _nx, sprintf } = wp.i18n;

	window.wp.domReady(function () {
		initPortabilityModeChooser();
		initPortabilityExportDownload();
		initPortabilityExportSelection();
		initPortabilityPreview();
	});

	function initPortabilityExportSelection() {
		const master = document.querySelector(
			'[data-portability-export-select-all]'
		);
		const choices = Array.from(
			document.querySelectorAll('[data-portability-export-select]')
		);
		if (!master || !choices.length) {
			return;
		}

		const credentialRows = Array.from(
			document.querySelectorAll(
				'[data-portability-export-credential-row]'
			)
		);
		const credentialChoices = Array.from(
			document.querySelectorAll('[data-portability-export-credential]')
		);
		const form = document.querySelector('[data-portability-export-form]');
		const summary = document.querySelector(
			'[data-portability-export-summary]'
		);
		const submit = document.querySelector(
			'[data-portability-export-submit]'
		);
		const selectedCount = document.querySelector(
			'[data-portability-export-selected-count]'
		);

		function updateMaster() {
			const selected = choices.filter((choice) => choice.checked);
			const indexes = new Set(
				selected.map((choice) =>
					choice.getAttribute('data-portability-export-package-index')
				)
			);
			let credentialsChanged = false;
			credentialRows.forEach(function (row) {
				const choice = row.querySelector(
					'[data-portability-export-credential]'
				);
				if (!choice) {
					row.hidden = false;
					return;
				}
				// The lookup profile travels without a package.
				const relevant =
					'portabilityCredentialLookup' in row.dataset ||
					(row.dataset.portabilityCredentialPackages || '')
						.split(' ')
						.some((index) => indexes.has(index));
				row.hidden = !relevant;
				choice.disabled = !relevant;
				credentialsChanged =
					(!relevant && choice.checked) || credentialsChanged;
				choice.checked = relevant && choice.checked;
			});
			master.checked = selected.length === choices.length;
			master.indeterminate = selected.length > 0 && !master.checked;
			if (submit) {
				submit.disabled = selected.length === 0;
			}
			if (selectedCount) {
				selectedCount.textContent = sprintf(
					/* translators: %d: number of selected items. */ __(
						'%d selected',
						'ran-booster'
					),
					selected.length
				);
			}
			const credentialCount = credentialChoices.filter(
				(choice) => choice.checked && !choice.disabled
			).length;
			if (summary) {
				const packages = sprintf(
					/* translators: %d: number of selected managed packages. */
					_nx(
						'%d package',
						'%d packages',
						selected.length,
						'Selected managed packages',
						'ran-booster'
					),
					selected.length
				);
				const credentials = sprintf(
					/* translators: %d: number of selected repository credential profiles. */
					_nx(
						'%d credential',
						'%d credentials',
						credentialCount,
						'Selected repository credentials',
						'ran-booster'
					),
					credentialCount
				);
				summary.textContent = credentialCount
					? sprintf(
							/* translators: 1: selected package count and noun. 2: selected credential-profile count and noun. */
							__(
								'%1$s, %2$s. Credential permissions have not been assessed.',
								'ran-booster'
							),
							packages,
							credentials
						)
					: sprintf(
							/* translators: %s: selected package count and noun. */
							__('%s, no repository credentials.', 'ran-booster'),
							packages
						);
			}
			if (
				credentialsChanged &&
				form &&
				typeof window.CustomEvent === 'function'
			) {
				form.dispatchEvent(
					new window.CustomEvent(
						'ran-booster:portability-credentials-changed'
					)
				);
			}
		}

		master.addEventListener('change', function () {
			choices.forEach(function (choice) {
				choice.checked = master.checked;
			});
			updateMaster();
		});
		choices.forEach(function (choice) {
			choice.addEventListener('change', updateMaster);
		});
		credentialChoices.forEach(function (choice) {
			choice.addEventListener('change', updateMaster);
		});
		updateMaster();
	}

	function initPortabilityExportDownload() {
		const root = document.querySelector('.ran-booster-portability');
		const settings = window.ranBoosterPortability;
		const form = root
			? root.querySelector('[data-portability-export-form]')
			: null;
		const submit = form
			? form.querySelector('[data-portability-export-submit]')
			: null;
		const message = root
			? root.querySelector('[data-portability-export-message]')
			: null;
		const messageText = message
			? message.querySelector('[data-portability-export-message-text]')
			: null;

		if (
			!form ||
			!submit ||
			!message ||
			!messageText ||
			!settings?.ajaxUrl
		) {
			return;
		}

		const HTTP_PROTOCOLS = new Set(['http:', 'https:']);

		/**
		 * Validate a structured export warning link URL, allowing only same-origin http(s) or relative admin paths.
		 *
		 * @param {unknown} rawUrl Candidate destination URL from the export response.
		 * @return {string | null} Safe href string, or null when invalid or cross-origin.
		 */
		function safeExportLinkUrl(rawUrl) {
			const trimmed = typeof rawUrl === 'string' ? rawUrl.trim() : '';
			if (
				!trimmed ||
				/^(\/\/|\/\\|\\)/.test(trimmed) ||
				[...trimmed].some((ch) => ch < ' ' || ch === '\x7f')
			) {
				return null;
			}
			try {
				const baseUrl = new URL(
					window.location?.href || settings.ajaxUrl
				);
				const parsed = new URL(trimmed, baseUrl.href);
				return HTTP_PROTOCOLS.has(baseUrl.protocol) &&
					HTTP_PROTOCOLS.has(parsed.protocol) &&
					parsed.origin === baseUrl.origin
					? parsed.href
					: null;
			} catch {
				return null;
			}
		}

		/**
		 * Render export notice text into `messageText`, optionally turning one matching phrase into a safe DOM anchor.
		 *
		 * @param {string}                                                text Plain-text notice message.
		 * @param {{ url?: unknown, label?: unknown } | null | undefined} link Optional structured link metadata.
		 */
		function renderMessageText(text, link) {
			messageText.textContent = '';
			const href = safeExportLinkUrl(link?.url);
			const label = typeof link?.label === 'string' ? link.label : '';
			const index = href && label ? text.indexOf(label) : -1;
			if (
				index === -1 ||
				typeof document.createTextNode !== 'function' ||
				typeof document.createElement !== 'function' ||
				typeof messageText.appendChild !== 'function'
			) {
				messageText.textContent = text;
				return;
			}
			const before = text.slice(0, index);
			const after = text.slice(index + label.length);
			if (before) {
				messageText.appendChild(document.createTextNode(before));
			}
			const anchor = document.createElement('a');
			anchor.href = href;
			anchor.textContent = label;
			messageText.appendChild(anchor);
			if (after) {
				messageText.appendChild(document.createTextNode(after));
			}
		}

		function showMessage(text, type = 'error', link = null) {
			window.ranBoosterNotice.setIntent(message, type);
			message.hidden = !text;
			renderMessageText(text || '', link);
			if (type === 'error') {
				window.ranBoosterAnnounce(text, 'assertive');
			}
		}

		/**
		 * Map a structured Export error code to the password control selector, or null for page-level fallback.
		 *
		 * @param {{ code?: unknown } | null | undefined} errorDetail Structured error metadata from the export response.
		 * @return {string | null} Control selector for a field-scoped error, or null for page-level fallback.
		 */
		function exportFieldErrorSelector(errorDetail) {
			const code =
				typeof errorDetail?.code === 'string' ? errorDetail.code : '';
			if (code === 'password_mismatch') {
				return '[data-portability-password-confirmation]';
			}
			if (code === 'password_required' || code === 'password_weak') {
				return '[data-portability-password]';
			}
			return null;
		}

		function showPasswordFieldError(text, errorDetail) {
			const selector = exportFieldErrorSelector(errorDetail);
			const control = selector ? form.querySelector?.(selector) : null;
			const id = control?.getAttribute?.('data-error-target');
			const indicator =
				(id && document.getElementById?.(id)) ||
				(id && form.querySelector?.('#' + window.CSS.escape(id))) ||
				null;
			if (!control || !indicator) {
				return false;
			}
			const span = indicator.querySelector?.('span');
			if (span) {
				span.textContent = text;
			} else {
				indicator.textContent = text;
			}
			indicator.hidden = false;
			control.setAttribute?.('aria-invalid', 'true');
			const existing = (control.getAttribute?.('aria-describedby') || '')
				.split(/\s+/)
				.filter(Boolean);
			if (id && !existing.includes(id)) {
				control.setAttribute?.(
					'aria-describedby',
					[id, ...existing].join(' ')
				);
			}
			control.focus?.();
			window.ranBoosterAnnounce?.(text, 'assertive');
			return true;
		}

		form.addEventListener('submit', async function (event) {
			if (event.defaultPrevented) {
				return;
			}
			event.preventDefault();
			showMessage('');
			submit.disabled = true;
			submit.setAttribute('aria-busy', 'true');

			try {
				const data = new FormData(form);
				data.append('response_format', 'json');
				const response = await window.fetch(settings.ajaxUrl, {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
				});
				const contentType = response.headers.get('content-type') || '';
				if (!response.ok || !contentType.includes('application/zip')) {
					const payload = await response.json().catch(() => null);
					const error = new Error(
						payload?.data?.message ||
							__(
								'Booster could not export this Blueprint. Please try again.',
								'ran-booster'
							)
					);
					error.portabilityError = {
						code:
							typeof payload?.data?.code === 'string'
								? payload.data.code
								: '',
						link:
							payload?.data?.link &&
							typeof payload.data.link === 'object'
								? payload.data.link
								: null,
					};
					throw error;
				}

				const url = window.URL.createObjectURL(await response.blob());
				const link = document.createElement('a');
				link.href = url;
				const disposition =
					response.headers.get('content-disposition') || '';
				const filename =
					/^attachment; filename="(\d{8}-\d{6}_[a-z0-9][a-z0-9-]{0,212}_ran_booster_blueprint\.zip)"$/.exec(
						disposition
					);
				link.download = filename
					? filename[1]
					: 'ran-booster-blueprint.zip';
				document.body.appendChild(link);
				link.click();
				link.remove();
				window.URL.revokeObjectURL(url);
				const warningCount = response.headers.get(
					'X-RAN-Blueprint-Requirement-Warnings'
				);
				const warning =
					/^[1-9][0-9]{0,2}$/.test(warningCount || '') &&
					Number(warningCount) <= 128
						? __(
								'Some installed requirement declarations could not be read or normalized and were omitted. Review requirements on the destination; this export does not prove exact reproduction.',
								'ran-booster'
							)
						: '';
				const completion =
					__('Blueprint download started.', 'ran-booster') +
					(warning ? ' ' + warning : '');
				if (warning) {
					showMessage(completion, 'warning');
					window.ranBoosterAnnounce(completion);
				} else if (
					window.ranBoosterFeedback?.show(completion, {
						intent: 'success',
						returnControl: submit,
					})
				) {
					showMessage('');
				} else {
					showMessage(completion, 'success');
					window.ranBoosterAnnounce(completion);
				}
			} catch (error) {
				const errorText =
					error instanceof Error
						? error.message
						: __(
								'Booster could not export this Blueprint. Please try again.',
								'ran-booster'
							);
				const errorDetail =
					error instanceof Error ? error.portabilityError : null;
				if (!showPasswordFieldError(errorText, errorDetail)) {
					showMessage(errorText, 'error', errorDetail?.link ?? null);
				}
			} finally {
				submit.disabled = false;
				submit.removeAttribute('aria-busy');
			}
		});
	}

	function initPortabilityModeChooser() {
		const root = document.querySelector('.ran-booster-portability');

		if (!root) {
			return;
		}

		const modeButtons = Array.from(
			root.querySelectorAll('[data-portability-mode]')
		);
		const flows = Array.from(
			root.querySelectorAll('.ran-booster-portability__flow')
		);
		const landing = root.querySelector('[data-portability-landing]');
		let activeMode = null;

		const hasMode = (mode) =>
			Boolean(mode) &&
			modeButtons.some(
				(button) =>
					button.getAttribute('data-portability-mode') === mode
			);

		function selectMode(mode, moveFocus = true) {
			activeMode = hasMode(mode) ? mode : null;

			modeButtons.forEach(function (button) {
				const selected =
					activeMode !== null &&
					button.getAttribute('data-portability-mode') === activeMode;
				button.setAttribute(
					'aria-expanded',
					selected ? 'true' : 'false'
				);
			});

			flows.forEach(function (flow) {
				const selected =
					activeMode !== null &&
					flow.id === 'ran-booster-portability-' + activeMode;
				flow.hidden = !selected;

				if (selected && moveFocus) {
					flow.querySelector('h3')?.focus();
				}
			});

			if (landing) {
				landing.hidden = activeMode !== null;
			}
		}

		modeButtons.forEach(function (button) {
			button.addEventListener('click', function () {
				const mode = button.getAttribute('data-portability-mode');
				selectMode(activeMode === mode ? null : mode);
			});
		});

		const requestedMode = window.location.hash.match(
			/^#ran-booster-portability-([a-z0-9][a-z0-9-]{0,63})$/
		)?.[1];
		const initialMode = flows
			.find((flow) => !flow.hidden)
			?.id?.match(
				/^ran-booster-portability-([a-z0-9][a-z0-9-]{0,63})$/
			)?.[1];
		if (hasMode(requestedMode)) {
			selectMode(requestedMode);
		} else if (hasMode(initialMode)) {
			selectMode(initialMode, false);
		}
	}

	function initPortabilityPreview() {
		const root = document.querySelector('.ran-booster-portability');
		const settings = window.ranBoosterPortability;
		const form = root
			? root.querySelector('[data-portability-preview]')
			: null;
		const review = root
			? root.querySelector('[data-portability-review]')
			: null;
		const previewSubmit = form
			? form.querySelector('[data-portability-preview-submit]')
			: null;
		const previewLabel = previewSubmit
			? previewSubmit.querySelector('[data-portability-preview-label]')
			: null;
		const apply = root
			? root.querySelector('[data-portability-apply]')
			: null;
		const applyLabel = apply
			? apply.querySelector('[data-portability-apply-label]')
			: null;
		const results = root
			? root.querySelector('[data-portability-apply-results]')
			: null;
		const applySummary = root
			? root.querySelector('[data-portability-apply-summary]')
			: null;
		const reviewError = root
			? root.querySelector('[data-portability-review-error]')
			: null;

		if (
			!root ||
			!form ||
			!review ||
			!root.querySelector('[data-portability-preview-message]') ||
			!settings?.ajaxUrl
		) {
			return;
		}

		const file = form.querySelector('input[type="file"]');
		const emptyReview = review.innerHTML;
		const selections = new Map();
		const decisions = new Map();
		const lookups = new Map();
		let activeReviewXhr = null;
		let activeReviewKind = 'preview';
		let pendingPostApplyResolve = null;
		let reviewConfirmed = false;
		const previewIdleLabel = previewLabel?.textContent || '';
		const applyIdleLabel = applyLabel?.textContent || '';
		form.noValidate = true;

		function previewMessageEl() {
			return root.querySelector('[data-portability-preview-message]');
		}

		/**
		 * Map a structured Import error code to the target field identifier, or null for page-level fallback.
		 *
		 * @param {{ code?: unknown } | null | undefined} errorDetail Structured error metadata from the preview notice.
		 * @return {'blueprint' | null} Target field identifier, or null for page-level fallback.
		 */
		function importFieldErrorTarget(errorDetail) {
			return errorDetail?.code === 'blueprint_missing'
				? 'blueprint'
				: null;
		}

		function findFieldErrorIndicator(control) {
			if (!control) {
				return null;
			}
			const id = control.getAttribute?.('data-error-target');
			if (id) {
				const byId =
					document.getElementById?.(id) ||
					form.querySelector?.('#' + window.CSS.escape(id)) ||
					null;
				if (byId) {
					return byId;
				}
			}
			return control === file
				? form.querySelector?.('[data-portability-file-error]')
				: null;
		}

		function setFieldError(control, text) {
			const indicator = findFieldErrorIndicator(control);
			if (!control || !indicator) {
				return false;
			}
			const span = indicator.querySelector?.('span');
			if (span) {
				span.textContent = text;
			} else {
				indicator.textContent = text;
			}
			indicator.hidden = false;
			control.setAttribute?.('aria-invalid', 'true');
			const id =
				indicator.id ||
				indicator.getAttribute?.('id') ||
				control.getAttribute?.('data-error-target') ||
				'';
			const existing = (control.getAttribute?.('aria-describedby') || '')
				.split(/\s+/)
				.filter(Boolean);
			if (id && !existing.includes(id)) {
				control.setAttribute?.(
					'aria-describedby',
					[id, ...existing].join(' ')
				);
			}
			control.focus?.();
			return true;
		}

		function clearFieldError(control) {
			if (!control) {
				return;
			}
			control.removeAttribute?.('aria-invalid');
			const indicator = findFieldErrorIndicator(control);
			if (!indicator) {
				return;
			}
			const id =
				indicator.id ||
				indicator.getAttribute?.('id') ||
				control.getAttribute?.('data-error-target') ||
				'';
			const remaining = (control.getAttribute?.('aria-describedby') || '')
				.split(/\s+/)
				.filter((token) => token && token !== id);
			if (remaining.length) {
				control.setAttribute?.('aria-describedby', remaining.join(' '));
			} else {
				control.removeAttribute?.('aria-describedby');
			}
			const span = indicator.querySelector?.('span');
			if (span) {
				span.textContent = '';
			} else {
				indicator.textContent = '';
			}
			indicator.hidden = true;
		}

		function revealSelectAll(scope = review) {
			const control = scope
				?.querySelector?.('[data-portability-select-all]')
				?.closest?.('.ran-booster-portability__toolbar-select');
			if (control) {
				control.hidden = false;
			}
		}

		function syncTargetSelectStates(scope = review) {
			scope
				?.querySelectorAll?.('[data-portability-credential-group]')
				?.forEach?.(function (group) {
					const target = group.querySelector?.(
						'[data-portability-credential-target]'
					);
					if (target) {
						const selected = group.querySelector?.(
							'[data-portability-credential-action]:checked'
						)?.value;
						target.disabled = selected !== 'target';
					}
				});
			scope
				?.querySelectorAll?.('[data-portability-lookup]')
				?.forEach?.(function (card) {
					const target = card.querySelector?.(
						'[data-portability-lookup-target]'
					);
					if (target) {
						const selected = card.querySelector?.(
							'[data-portability-lookup-action]:checked'
						)?.value;
						target.disabled = selected !== 'target';
					}
				});
		}

		function prepareCredentialRefresh(scope = review) {
			revealSelectAll(scope);
			syncTargetSelectStates(scope);
			if (!window.htmx?.process) {
				return;
			}
			scope
				.querySelectorAll('[data-portability-credential-refresh]')
				.forEach(function (control) {
					control.setAttribute('hx-post', settings.ajaxUrl);
				});
			window.htmx.process(scope);
		}

		function showReviewError(visible) {
			if (!reviewError) {
				return;
			}
			reviewError.hidden = !visible;
			if (visible) {
				const text = (reviewError.textContent || '').trim();
				if (text) {
					window.ranBoosterAnnounce?.(text, 'assertive', reviewError);
				}
			}
		}

		const reviewDisabledControls = new Map();

		function setReviewBusy(busy) {
			review.classList.toggle('is-updating', busy);
			if (busy) {
				review.setAttribute('aria-busy', 'true');
				reviewConfirmed = false;
				review
					.querySelectorAll(
						'[data-portability-select], [data-portability-select-all]'
					)
					.forEach(function (control) {
						if (!reviewDisabledControls.has(control)) {
							reviewDisabledControls.set(
								control,
								Boolean(control.disabled)
							);
						}
						control.disabled = true;
					});
			} else {
				review.removeAttribute('aria-busy');
				reviewDisabledControls.forEach(function (wasDisabled, control) {
					control.disabled = wasDisabled;
				});
				reviewDisabledControls.clear();
			}
			updateSelectionControls();
		}

		function requestElementOf(event) {
			return event.detail?.requestConfig?.elt || event.detail?.elt;
		}

		function isPreviewFormRequest(event) {
			return requestElementOf(event) === form;
		}

		function handlesCredentialRefresh(event) {
			return Boolean(
				requestElementOf(event)?.matches?.(
					'[data-portability-credential-refresh]'
				)
			);
		}

		function isPortabilityReviewRequest(event) {
			return (
				isPreviewFormRequest(event) || handlesCredentialRefresh(event)
			);
		}

		function setProgressButtonBusy(button, label, idleLabel, busy) {
			if (!button) {
				return;
			}
			button.disabled = busy;
			button.classList.toggle('ran-booster-update-is-active', busy);
			if (busy) {
				button.setAttribute('aria-busy', 'true');
				button.setAttribute('aria-disabled', 'true');
			} else {
				button.removeAttribute('aria-busy');
				button.removeAttribute('aria-disabled');
			}
			if (label) {
				label.textContent = busy
					? button.dataset.busyLabel || idleLabel
					: idleLabel;
			}
		}

		function setPreviewBusy(busy) {
			setProgressButtonBusy(
				previewSubmit,
				previewLabel,
				previewIdleLabel,
				busy
			);
		}

		function setApplyBusy(busy) {
			setProgressButtonBusy(apply, applyLabel, applyIdleLabel, busy);
			if (!busy) {
				updateSelectionControls();
			}
		}

		function showMessage(text, type) {
			const message = previewMessageEl();
			if (!message) {
				return;
			}
			const notice =
				message.closest('[data-ran-booster-ui-notice]') || message;
			message.hidden = !text;
			notice.hidden = !text;
			message.textContent = text || '';
			if (text && notice !== message) {
				window.ranBoosterNotice.setIntent(notice, type);
			}
			if (text) {
				window.ranBoosterAnnounce(
					text,
					type === 'error' ? 'assertive' : 'polite'
				);
			}
		}

		function swapRegionHtml(target, markup) {
			if (window.htmx?.swap) {
				window.htmx.swap(target, markup, {
					swapStyle: 'innerHTML',
					swapDelay: 0,
					settleDelay: 0,
					transition: false,
					ignoreTitle: true,
				});
			} else if (markup === '') {
				target.replaceChildren();
			} else {
				target.innerHTML = markup;
			}
		}

		function clearApplyResults() {
			swapRegionHtml(results, '');
		}

		function settlePostApplyRefresh() {
			if (pendingPostApplyResolve) {
				const resolve = pendingPostApplyResolve;
				pendingPostApplyResolve = null;
				resolve();
			}
		}

		function resetReview(clearResults = true) {
			const superseded = activeReviewXhr;
			activeReviewXhr = null;
			superseded?.abort();
			settlePostApplyRefresh();
			setPreviewBusy(false);
			reviewConfirmed = false;
			reviewDisabledControls.clear();
			swapRegionHtml(review, emptyReview);
			revealSelectAll();
			review.removeAttribute('aria-busy');
			review.classList.remove('is-updating');
			if (apply) {
				apply.disabled = true;
			}
			showReviewError(false);
			if (
				clearResults &&
				results &&
				apply?.getAttribute('aria-busy') !== 'true'
			) {
				clearApplyResults();
			}
		}

		function appendCredentialDecisions(target) {
			const appendValue =
				typeof target.append === 'function'
					? (key, value) => target.append(key, value)
					: (key, value) => {
							target[key] = value;
						};
			decisions.forEach(function (decision, ordinal) {
				appendValue(
					'credential_decisions[' + ordinal + '][action]',
					decision.action
				);
				if (decision.action === 'target' && decision.targetId) {
					appendValue(
						'credential_decisions[' + ordinal + '][target_id]',
						decision.targetId
					);
				}
			});
			root.querySelectorAll(
				'[data-portability-target-credential]'
			).forEach(function (select) {
				const row = select.getAttribute('data-portability-row');
				if (row !== null && select.value) {
					appendValue(
						'target_credentials[' + row + ']',
						select.value
					);
				}
			});
		}

		function actionableRows() {
			return Array.from(
				review.querySelectorAll(
					'[data-portability-row][data-portability-action]'
				)
			).filter(function (row) {
				return (
					['install', 'adopt'].includes(
						row.getAttribute('data-portability-action')
					) ||
					row.getAttribute('data-portability-credential-recovery') ===
						'true'
				);
			});
		}

		function rememberSelections() {
			actionableRows().forEach(function (row) {
				const choice = row.querySelector('[data-portability-select]');
				const index = row.getAttribute('data-portability-row');
				if (choice && index !== null) {
					selections.set(index, choice.checked);
				}
			});
		}

		function updateSelectionControls() {
			const choices = actionableRows()
				.map((row) => row.querySelector('[data-portability-select]'))
				.filter(Boolean);
			const selected = choices.filter((choice) => choice.checked).length;
			const master = review.querySelector(
				'[data-portability-select-all]'
			);
			const selectedCount = review.querySelector(
				'[data-portability-selected-count]'
			);

			if (selectedCount) {
				selectedCount.textContent = sprintf(
					/* translators: %d: number of selected items. */ __(
						'%d selected',
						'ran-booster'
					),
					selected
				);
			}
			if (master) {
				revealSelectAll();
				master.checked =
					choices.length > 0 && selected === choices.length;
				master.indeterminate =
					selected > 0 && selected < choices.length;
			}
			const lookupDecisions = pendingLookups();
			const lookupChanges = lookupDecisions.length;
			if (apply) {
				apply.disabled =
					(selected === 0 && lookupChanges === 0) || !reviewConfirmed;
			}
			if (applySummary) {
				const selectedRowElements = choices
					.filter((choice) => choice.checked)
					.map((choice) => choice.closest('[data-portability-row]'));
				const imports = new Set();
				const targets = new Set();
				const savedKey = (element, id) =>
					(element?.getAttribute(
						'data-portability-credential-provider'
					) || '') +
					':' +
					id;
				selectedRowElements.forEach(function (row) {
					const ordinal = row?.getAttribute(
						'data-portability-credential-ordinal'
					);
					const decision =
						ordinal === null ? null : decisions.get(ordinal);
					if (decision?.action === 'import') {
						imports.add(ordinal);
					} else if (decision?.action === 'target') {
						targets.add(
							decision.targetId
								? savedKey(row, decision.targetId)
								: 'record:' + ordinal
						);
					}
					const savedCredential = row?.querySelector(
						'[data-portability-target-credential]'
					)?.value;
					if (savedCredential) {
						targets.add(savedKey(row, savedCredential));
					}
				});
				lookupDecisions.forEach(function ([ordinal, decision]) {
					if (decision.action === 'import') {
						imports.add(ordinal);
					} else {
						targets.add(
							decision.provider + ':' + decision.targetId
						);
					}
				});
				const packageChanges = selectedRowElements.filter(
					(row) =>
						row?.getAttribute(
							'data-portability-credential-recovery'
						) !== 'true'
				).length;
				if (!selected && !lookupChanges) {
					applySummary.classList.add('screen-reader-text');
					applySummary.textContent = __(
						'No changes selected.',
						'ran-booster'
					);
					return;
				}
				setApplySummary([
					sprintf(
						/* translators: %d: selected package-change count. */ __(
							'Package changes: %d',
							'ran-booster'
						),
						packageChanges
					),
					sprintf(
						/* translators: %d: selected repository-credential import count. */ __(
							'Credentials to import: %d',
							'ran-booster'
						),
						imports.size
					),
					sprintf(
						/* translators: %d: selected saved-credential count. */ __(
							'Saved credentials to use: %d',
							'ran-booster'
						),
						targets.size
					),
					lookupChanges
						? sprintf(
								/* translators: %d: selected public repository lookup change count. */ __(
									'Public repository lookup changes: %d',
									'ran-booster'
								),
								lookupChanges
							)
						: '',
					packageChanges
						? __('Deployment will remain Disabled.', 'ran-booster')
						: __(
								'Managed package settings will remain unchanged.',
								'ran-booster'
							),
					__(
						'Credential permissions have not been assessed.',
						'ran-booster'
					),
				]);
			}
		}

		function setApplySummary(lines) {
			applySummary.classList.remove('screen-reader-text');
			applySummary.replaceChildren(
				...lines.filter(Boolean).map(function (line) {
					const fact = document.createElement('span');
					fact.className = 'ran-booster-portability__apply-fact';
					fact.textContent = line + ' ';
					return fact;
				})
			);
		}

		function restoreSelections() {
			restoreLookups();
			actionableRows().forEach(function (row) {
				const choice = row.querySelector('[data-portability-select]');
				const index = row.getAttribute('data-portability-row');
				if (choice && index !== null && selections.has(index)) {
					choice.checked = selections.get(index);
				}
			});
			updateSelectionControls();
		}

		function selectedRows() {
			return actionableRows().filter(
				(row) => row.querySelector('[data-portability-select]')?.checked
			);
		}

		/**
		 * Sort selected review rows by server-computed apply order so parent themes apply before children.
		 *
		 * @param {Array<{ getAttribute?: (name: string) => string | null }>} rows Selected review rows.
		 * @return {Array<{ getAttribute?: (name: string) => string | null }>} Rows in sequential apply order.
		 */
		function orderRowsForApply(rows) {
			return rows
				.map((row, position) => {
					const raw = row?.getAttribute?.(
						'data-portability-apply-order'
					);
					const order =
						typeof raw === 'string' && /^\d+$/.test(raw)
							? Number.parseInt(raw, 10)
							: position;
					return { row, position, order };
				})
				.sort((a, b) => a.order - b.order || a.position - b.position)
				.map((entry) => entry.row);
		}

		function pendingLookups() {
			return Array.from(lookups).filter(
				([, decision]) =>
					decision.action !== 'leave' &&
					(decision.action !== 'target' || decision.targetId)
			);
		}

		function restoreLookups() {
			review
				.querySelectorAll('[data-portability-lookup]')
				.forEach(function (card) {
					const ordinal = card.getAttribute(
						'data-portability-lookup-ordinal'
					);
					const decision = lookups.get(ordinal);
					const choice = decision?.action
						? card.querySelector(
								'[data-portability-lookup-action][value="' +
									window.CSS.escape(decision.action) +
									'"]'
							)
						: null;
					const target = card.querySelector(
						'[data-portability-lookup-target]'
					);
					const savedGone =
						decision?.action === 'target' &&
						!Array.from(target?.options || []).some(
							(option) =>
								option.value === decision.targetId &&
								!option.disabled
						);
					if (
						!decision ||
						!choice ||
						choice.disabled ||
						savedGone ||
						decision.expected !==
							card.getAttribute('data-portability-lookup-current')
					) {
						lookups.delete(ordinal);
						return;
					}
					choice.checked = true;
					if (target) {
						target.disabled = decision.action !== 'target';
						target.value = decision.targetId;
					}
				});
		}

		function updateApplyButton() {
			rememberSelections();
			updateSelectionControls();
		}

		function triggerPostApplyReviewRefresh() {
			if (!window.htmx?.trigger) {
				return Promise.resolve();
			}
			activeReviewKind = 'post-apply';
			return new Promise(function (resolve) {
				pendingPostApplyResolve = resolve;
				window.htmx.trigger(form, 'submit');
			});
		}

		function appendPendingApplySlot(row) {
			if (!results) {
				return null;
			}
			const slot = document.createElement('div');
			slot.setAttribute('data-portability-apply-slot', '');
			const type =
				row?.getAttribute('data-portability-package-type') ||
				__('Package', 'ran-booster');
			const name =
				row?.getAttribute('data-portability-package-name') ||
				row?.getAttribute('data-portability-package-identifier') ||
				__('Unknown', 'ran-booster');
			const label = sprintf(
				/* translators: 1: package type, 2: package name. */
				__('%1$s “%2$s”', 'ran-booster'),
				type,
				name
			);
			slot.dataset.portabilityApplyLabel = label;
			const created = window.ranBoosterNotice.create('info', {
				className: 'ran-booster-portability__apply-result',
			});
			const pending = document.createElement('p');
			pending.textContent =
				label + ' — ' + __('Applying…', 'ran-booster');
			created.content.replaceChildren(pending);
			slot.appendChild(created.host);
			results.appendChild(slot);
			window.ranBoosterAnnounce(pending.textContent, 'polite');
			return slot;
		}

		async function postApplyFragment(data, slot, lostStatus, lostMessage) {
			try {
				const response = await window.fetch(settings.ajaxUrl, {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
					headers: { 'HX-Request': 'true' },
				});
				const html = await response.text();
				if (slot && html.includes('data-portability-apply-status')) {
					swapRegionHtml(slot, html);
					const statusNode = slot.querySelector?.(
						'[data-portability-apply-status]'
					);
					const status =
						statusNode?.getAttribute?.(
							'data-portability-apply-status'
						) || 'failed';
					const spoken = (slot.textContent || '').trim();
					if (spoken) {
						window.ranBoosterAnnounce(
							spoken,
							status === 'failed' ? 'assertive' : 'polite'
						);
					}
					return status;
				}
			} catch {
				// Fall through to lost-response inline notice.
			}
			if (slot) {
				const intent =
					lostStatus === 'unconfirmed' ? 'warning' : 'error';
				const label = slot.dataset?.portabilityApplyLabel || '';
				const summary = label
					? label + ' — ' + lostMessage
					: lostMessage;
				const created = window.ranBoosterNotice.create(intent, {
					className: 'ran-booster-portability__apply-result',
				});
				created.host.setAttribute(
					'data-portability-apply-status',
					lostStatus
				);
				const p = document.createElement('p');
				p.textContent = summary;
				created.content.replaceChildren(p);
				slot.replaceChildren(created.host);
				window.ranBoosterAnnounce(
					summary,
					intent === 'error' ? 'assertive' : 'polite'
				);
			}
			return lostStatus;
		}

		prepareCredentialRefresh();
		if (window.htmx?.process) {
			form.setAttribute('hx-post', settings.ajaxUrl);
			window.htmx.process(form);
		}

		/**
		 * Resolve the review_start cursor to send with a preview or credential-refresh request.
		 *
		 * @param {{ querySelector?: (selector: string) => { value?: string } | null } | null} container           Review container element.
		 * @param {boolean}                                                                    isCredentialRefresh Whether the request comes from a credential control.
		 * @return {string | null} Positive row index string, or null to start from row 0.
		 */
		function reviewStartForRequest(container, isCredentialRefresh) {
			const selector = isCredentialRefresh
				? '[data-portability-review-current-start]'
				: '[data-portability-review-start]';
			const value = container?.querySelector?.(selector)?.value;
			return typeof value === 'string' && /^[1-9]\d*$/.test(value)
				? value
				: null;
		}

		root.addEventListener('htmx:configRequest', function (event) {
			const params = event.detail?.parameters;
			if (!params) {
				return;
			}
			const isPreview = isPreviewFormRequest(event);
			const isRefresh = !isPreview && handlesCredentialRefresh(event);
			if (!isPreview && !isRefresh) {
				return;
			}
			if (isPreview) {
				appendCredentialDecisions(params);
			}
			const reviewStart = reviewStartForRequest(review, isRefresh);
			if (reviewStart) {
				params.review_start = reviewStart;
			}
		});
		root.addEventListener('htmx:beforeRequest', function (event) {
			if (!isPortabilityReviewRequest(event) || !event.detail?.xhr) {
				return;
			}
			const isForm = isPreviewFormRequest(event);
			if (isForm) {
				clearFieldError(file);
				if (!file?.files?.length) {
					event.preventDefault();
					const missingFileMessage = __(
						'Choose a valid Blueprint ZIP.',
						'ran-booster'
					);
					showMessage('', 'info');
					if (!setFieldError(file, missingFileMessage)) {
						showMessage(missingFileMessage, 'error');
					} else {
						window.ranBoosterAnnounce(
							missingFileMessage,
							'assertive'
						);
					}
					settlePostApplyRefresh();
					return;
				}
				const isPostApply = activeReviewKind === 'post-apply';
				rememberSelections();
				activeReviewXhr = event.detail.xhr;
				reviewConfirmed = false;
				showReviewError(false);
				if (!isPostApply) {
					if (
						results &&
						apply?.getAttribute('aria-busy') !== 'true'
					) {
						clearApplyResults();
					}
					setPreviewBusy(true);
					showMessage(
						__('Reviewing blueprint…', 'ran-booster'),
						'info'
					);
				}
				return;
			}
			activeReviewKind = 'credential-refresh';
			activeReviewXhr = event.detail.xhr;
			setPreviewBusy(false);
			rememberSelections();
			showReviewError(false);
			setReviewBusy(true);
		});
		root.addEventListener('htmx:beforeSwap', function (event) {
			if (!isPortabilityReviewRequest(event)) {
				return;
			}
			if (event.detail?.xhr !== activeReviewXhr) {
				event.detail.shouldSwap = false;
				return;
			}
			if (
				event.detail?.xhr?.status >= 400 &&
				event.detail?.xhr?.getResponseHeader?.('HX-Retarget') ===
					'#ran-booster-portability-import-preview-message'
			) {
				event.detail.shouldSwap = true;
			}
		});
		root.addEventListener('htmx:afterSwap', function (event) {
			if (
				!isPortabilityReviewRequest(event) ||
				event.detail?.xhr !== activeReviewXhr
			) {
				return;
			}
			const isErrorNoticeSwap =
				event.target?.id ===
					'ran-booster-portability-import-preview-message' ||
				Boolean(
					event.detail?.xhr?.getResponseHeader?.('HX-Retarget') ===
					'#ran-booster-portability-import-preview-message'
				);
			if (isErrorNoticeSwap) {
				reviewConfirmed = false;
				setPreviewBusy(false);
				setReviewBusy(false);
				const noticeWrap = document.getElementById(
					'ran-booster-portability-import-preview-message'
				);
				const errorText = (
					previewMessageEl()?.textContent ||
					__('Unable to review this blueprint.', 'ran-booster')
				).trim();
				const errorTarget = importFieldErrorTarget({
					code: noticeWrap?.getAttribute(
						'data-portability-error-code'
					),
				});
				if (
					errorTarget === 'blueprint' &&
					setFieldError(file, errorText)
				) {
					showMessage('', 'info');
					window.ranBoosterAnnounce(errorText, 'assertive');
				} else {
					window.ranBoosterAnnounce(errorText, 'assertive');
				}
				activeReviewKind = 'preview';
				settlePostApplyRefresh();
				return;
			}
			prepareCredentialRefresh();
			reviewConfirmed = true;
			if (
				handlesCredentialRefresh(event) &&
				results &&
				apply?.getAttribute('aria-busy') !== 'true'
			) {
				clearApplyResults();
			}
			showReviewError(false);
			restoreSelections();
			setPreviewBusy(false);
			setReviewBusy(false);
			if (activeReviewKind === 'preview') {
				showMessage(
					__('Blueprint reviewed.', 'ran-booster'),
					'success'
				);
			} else {
				showMessage('', 'info');
			}
			activeReviewKind = 'preview';
			settlePostApplyRefresh();
		});
		root.addEventListener('htmx:afterRequest', function (event) {
			if (
				!isPortabilityReviewRequest(event) ||
				event.detail?.xhr !== activeReviewXhr ||
				event.detail?.successful
			) {
				return;
			}
			const retargeted =
				event.detail?.xhr?.getResponseHeader?.('HX-Retarget') ===
				'#ran-booster-portability-import-preview-message';
			if (retargeted) {
				return;
			}
			reviewConfirmed = false;
			setPreviewBusy(false);
			setReviewBusy(false);
			if (handlesCredentialRefresh(event)) {
				showReviewError(true);
			} else {
				showMessage(
					__('Unable to review this blueprint.', 'ran-booster'),
					'error'
				);
			}
			activeReviewKind = 'preview';
			settlePostApplyRefresh();
		});

		form.addEventListener('change', function (event) {
			if (event.target === file) {
				clearFieldError(file);
				selections.clear();
				decisions.clear();
				lookups.clear();
				resetReview();
				showMessage('', 'info');
			}
		});
		form.addEventListener('input', function (event) {
			if (event.target.matches('input[name="password"]')) {
				selections.clear();
				decisions.clear();
				lookups.clear();
				resetReview();
				showMessage('', 'info');
			}
		});
		root.addEventListener('change', function (event) {
			if (
				event.target.matches('[data-portability-lookup-action]') ||
				event.target.matches('[data-portability-lookup-target]')
			) {
				const lookupCard = event.target.closest(
					'[data-portability-lookup]'
				);
				const target = lookupCard.querySelector(
					'[data-portability-lookup-target]'
				);
				const action = lookupCard.querySelector(
					'[data-portability-lookup-action]:checked'
				)?.value;
				if (target) {
					target.disabled = action !== 'target';
				}
				lookups.set(
					lookupCard.getAttribute('data-portability-lookup-ordinal'),
					{
						action: action || 'leave',
						targetId:
							action === 'target' ? target?.value || '' : '',
						expected:
							lookupCard.getAttribute(
								'data-portability-lookup-current'
							) || '',
						provider:
							lookupCard.getAttribute(
								'data-portability-credential-provider'
							) || '',
					}
				);
				updateSelectionControls();
				return;
			}
			if (event.target.matches('[data-portability-credential-action]')) {
				reviewConfirmed = false;
				const group = event.target.closest(
					'[data-portability-credential-group]'
				);
				const ordinal = group?.getAttribute(
					'data-portability-credential-ordinal'
				);
				const target = group?.querySelector(
					'[data-portability-credential-target]'
				);
				if (ordinal === null || !group) {
					return;
				}
				if (target) {
					target.disabled = event.target.value !== 'target';
				}
				if (event.target.value === 'target' && !target?.value) {
					decisions.delete(ordinal);
					updateSelectionControls();
					try {
						target?.focus({ preventScroll: true });
					} catch {
						target?.focus();
					}
					return;
				}
				if (
					event.target.value === 'target' &&
					window.htmx &&
					target?.matches('[data-portability-credential-refresh]')
				) {
					target.dispatchEvent(
						new Event('change', { bubbles: true })
					);
					return;
				}
				decisions.set(ordinal, {
					action: event.target.value,
					targetId:
						event.target.value === 'target' ? target.value : '',
				});
				updateSelectionControls();
				return;
			}
			if (event.target.matches('[data-portability-credential-target]')) {
				reviewConfirmed = false;
				const group = event.target.closest(
					'[data-portability-credential-group]'
				);
				const ordinal = group?.getAttribute(
					'data-portability-credential-ordinal'
				);
				if (ordinal !== null && event.target.value) {
					decisions.set(ordinal, {
						action: 'target',
						targetId: event.target.value,
					});
					updateSelectionControls();
				}
				return;
			}
			if (event.target.matches('[data-portability-target-credential]')) {
				reviewConfirmed = false;
				updateSelectionControls();
				return;
			}
			if (event.target.matches('[data-portability-select-all]')) {
				actionableRows().forEach(function (row) {
					const choice = row.querySelector(
						'[data-portability-select]'
					);
					if (choice) {
						choice.checked = event.target.checked;
					}
				});
				updateApplyButton();
			} else if (event.target.matches('[data-portability-select]')) {
				updateApplyButton();
			}
		});

		apply?.addEventListener('click', async function () {
			const rows = orderRowsForApply(selectedRows());
			const lookupChanges = pendingLookups();
			if (
				apply.getAttribute('aria-busy') === 'true' ||
				(!rows.length && !lookupChanges.length) ||
				!file?.files?.length
			) {
				return;
			}
			const selectedIndexes = rows.map((row) =>
				row.getAttribute('data-portability-row')
			);
			const releaseReviews = new Map(
				rows.map((row) => [
					row,
					[
						row.getAttribute('data-portability-release-review'),
						row.getAttribute(
							'data-portability-release-review-nonce'
						),
						row.getAttribute('data-portability-review-nonce'),
					],
				])
			);
			const startingXhr = activeReviewXhr;
			setApplyBusy(true);
			try {
				let appliedEverySelection = true;
				if (results) {
					clearApplyResults();
				}

				for (const row of rows) {
					if (activeReviewXhr !== startingXhr) {
						break;
					}
					const slot = appendPendingApplySlot(row);
					const data = new FormData(form);
					selectedIndexes.forEach((index) =>
						data.append('selected_rows[]', index)
					);
					const [releaseReview, releaseReviewNonce, reviewNonce] =
						releaseReviews.get(row) || [];
					if (releaseReview !== null && releaseReviewNonce !== null) {
						data.set('release_review', releaseReview);
						data.set('release_review_nonce', releaseReviewNonce);
					}
					if (reviewNonce) {
						data.set('review_nonce', reviewNonce);
					}
					data.set('action', 'ran_booster_apply_blueprint');
					data.set('nonce', form.dataset.portabilityApplyNonce || '');
					data.set(
						'row',
						row.getAttribute('data-portability-row') || ''
					);
					data.set(
						'review_action',
						row.getAttribute('data-portability-action') || ''
					);
					data.set(
						'adopt',
						row.getAttribute('data-portability-action') === 'adopt'
							? '1'
							: '0'
					);
					appendCredentialDecisions(data);
					const status = await postApplyFragment(
						data,
						slot,
						'unconfirmed',
						__(
							'Booster could not confirm whether this package was applied. Review the Blueprint again to see the current state.',
							'ran-booster'
						)
					);
					if (
						![
							'installed',
							'adopted',
							'credential_available',
						].includes(status)
					) {
						appliedEverySelection = false;
					}
				}

				for (const [ordinal, decision] of lookupChanges) {
					if (activeReviewXhr !== startingXhr) {
						break;
					}
					const card = review.querySelector(
						'[data-portability-lookup-ordinal="' +
							window.CSS.escape(ordinal) +
							'"]'
					);
					const slot = appendPendingApplySlot(card);
					const data = new FormData(form);
					data.set('action', 'ran_booster_apply_blueprint');
					data.set('nonce', form.dataset.portabilityApplyNonce || '');
					data.set('lookup', ordinal);
					data.set('lookup_action', decision.action);
					data.set('lookup_expected', decision.expected);
					const lookupReviewNonce = card?.getAttribute(
						'data-portability-lookup-review-nonce'
					);
					if (lookupReviewNonce) {
						data.set('lookup_review_nonce', lookupReviewNonce);
					}
					if (decision.action === 'target') {
						data.set('lookup_target_id', decision.targetId);
					}
					const status = await postApplyFragment(
						data,
						slot,
						'unconfirmed',
						__(
							'Booster could not confirm whether public repository lookup changed. Review the Blueprint again to see the current setting.',
							'ran-booster'
						)
					);
					if (
						![
							'lookup_set',
							'lookup_replaced',
							'unchanged',
						].includes(status)
					) {
						appliedEverySelection = false;
					}
				}

				if (activeReviewXhr !== startingXhr) {
					return;
				}
				await triggerPostApplyReviewRefresh();
				if (appliedEverySelection) {
					const completion = __(
						'All selected changes were applied.',
						'ran-booster'
					);
					if (results) {
						const item = document.createElement('p');
						item.textContent = completion;
						results.appendChild(item);
					}
					window.ranBoosterAnnounce(completion);
				}
			} finally {
				setApplyBusy(false);
			}
		});
	}
})();
