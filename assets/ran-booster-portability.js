/**
 * Transporter (Portability) Blueprint export, mode chooser, HTMX credential refresh, and import apply UI.
 * Owns `.ran-booster-portability` flows, `[data-portability-export-form]`, and `[data-portability-preview]` state.
 */
(function () {
	'use strict';
	const { __, sprintf } = wp.i18n;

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
				const packages = (
					selected.length === 1
						? summary.dataset.packageSingular
						: summary.dataset.packagePlural
				).replace('%d', selected.length);
				const credentials = (
					credentialCount === 1
						? summary.dataset.credentialSingular
						: summary.dataset.credentialPlural
				).replace('%d', credentialCount);
				summary.textContent = credentialCount
					? summary.dataset.protectedTemplate
							.replace('%1$s', packages)
							.replace('%2$s', credentials)
					: summary.dataset.packageOnlyTemplate.replace(
							'%s',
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
		function announceSuccess(text) {
			window.ranBoosterAnnounce(text);
			if (typeof window.CustomEvent !== 'function') {
				return;
			}

			document.dispatchEvent(
				new window.CustomEvent('ran-booster:admin-mutation-success', {
					detail: { message: text },
				})
			);
		}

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

		function showMessage(text, type = 'error') {
			window.ranBoosterNotice.setIntent(message, type);
			message.hidden = !text;
			messageText.textContent = text || '';
			if (type === 'error') {
				window.ranBoosterAnnounce(text, 'assertive');
			}
		}

		function showPasswordFieldError(text) {
			const mismatchMessage = __(
				'The passwords do not match. Nothing was exported.',
				'ran-booster'
			);
			const requiredMessage = __(
				'Choose a Blueprint password before exporting credentials.',
				'ran-booster'
			);
			const weakMessage = __(
				'Password is too short or too simple.',
				'ran-booster'
			);
			let control = null;
			if (text === mismatchMessage) {
				control = form.querySelector?.(
					'[data-portability-password-confirmation]'
				);
			} else if (text === requiredMessage || text === weakMessage) {
				control = form.querySelector?.('[data-portability-password]');
			}
			const id = control?.getAttribute?.('data-error-target');
			const escapedId =
				id &&
				(typeof window !== 'undefined' &&
				typeof window.CSS?.escape === 'function'
					? window.CSS.escape(id)
					: id
							.replace(/([^\w-])/g, '\\$1')
							.replace(/^(\d)/, '\\3$1 '));
			const indicator =
				(id && document.getElementById?.(id)) ||
				(escapedId && form.querySelector?.('#' + escapedId)) ||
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
					throw new Error(
						payload?.data?.message ||
							__(
								'Booster could not export this Blueprint. Please try again.',
								'ran-booster'
							)
					);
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
				showMessage(completion, warning ? 'warning' : 'success');
				announceSuccess(completion);
			} catch (error) {
				const errorText =
					error instanceof Error
						? error.message
						: __(
								'Booster could not export this Blueprint. Please try again.',
								'ran-booster'
							);
				if (!showPasswordFieldError(errorText)) {
					showMessage(errorText);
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

		const chooserHeading = root.querySelector(
			'#ran-booster-portability-mode-heading'
		);
		const modeButtons = Array.from(
			root.querySelectorAll('[data-portability-mode]')
		);
		const flows = Array.from(
			root.querySelectorAll('.ran-booster-portability__flow')
		);
		const switchButtons = root.querySelectorAll(
			'[data-portability-switch]'
		);

		function selectMode(mode) {
			modeButtons.forEach(function (button) {
				const selected =
					button.getAttribute('data-portability-mode') === mode;
				button.setAttribute(
					'aria-expanded',
					selected ? 'true' : 'false'
				);
			});

			flows.forEach(function (flow) {
				const selected = flow.id === 'ran-booster-portability-' + mode;
				flow.hidden = !selected;

				if (selected) {
					const heading = flow.querySelector('h3');
					if (heading) {
						heading.focus();
					}
				}
			});
		}

		modeButtons.forEach(function (button) {
			button.addEventListener('click', function () {
				selectMode(button.getAttribute('data-portability-mode'));
			});
		});

		switchButtons.forEach(function (button) {
			button.addEventListener('click', function () {
				flows.forEach(function (flow) {
					flow.hidden = true;
				});
				modeButtons.forEach(function (modeButton) {
					modeButton.setAttribute('aria-expanded', 'false');
				});
				if (chooserHeading) {
					chooserHeading.focus();
				}
			});
		});

		const requestedMode = window.location.hash.match(
			/^#ran-booster-portability-([a-z0-9][a-z0-9-]{0,63})$/
		)?.[1];
		if (
			requestedMode &&
			modeButtons.some(
				(button) =>
					button.getAttribute('data-portability-mode') ===
					requestedMode
			)
		) {
			selectMode(requestedMode);
		}
	}

	function initPortabilityPreview() {
		function announceSuccess(text) {
			window.ranBoosterAnnounce(text);
			if (typeof window.CustomEvent !== 'function') {
				return;
			}

			document.dispatchEvent(
				new window.CustomEvent('ran-booster:admin-mutation-success', {
					detail: { message: text },
				})
			);
		}

		const root = document.querySelector('.ran-booster-portability');
		const settings = window.ranBoosterPortability;
		const form = root
			? root.querySelector('[data-portability-preview]')
			: null;
		const review = root
			? root.querySelector('[data-portability-review]')
			: null;
		const message = root
			? root.querySelector('[data-portability-preview-message]')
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

		if (!root || !form || !review || !message || !settings?.ajaxUrl) {
			return;
		}

		const file = form.querySelector('input[type="file"]');
		const emptyReview = review.innerHTML;
		const selections = new Map();
		const decisions = new Map();
		const lookups = new Map();
		let previewGeneration = 0;
		let credentialRefreshXhr = null;
		let reviewConfirmed = false;
		const previewIdleLabel = previewLabel?.textContent || '';
		const applyIdleLabel = applyLabel?.textContent || '';
		form.noValidate = true;

		function escapeSelectorValue(value) {
			const text = String(value);
			if (
				typeof window !== 'undefined' &&
				typeof window.CSS?.escape === 'function'
			) {
				return window.CSS.escape(text);
			}
			return text.replace(/[\\"'\n\r\f\0]/g, (character) => {
				if (character === '\0') {
					return '\uFFFD';
				}
				if (
					character === '\n' ||
					character === '\r' ||
					character === '\f'
				) {
					return '\\' + character.charCodeAt(0).toString(16) + ' ';
				}
				return '\\' + character;
			});
		}

		function findFieldErrorIndicator(control) {
			if (!control) {
				return null;
			}
			const id = control.getAttribute?.('data-error-target');
			if (id) {
				const escapedId =
					typeof window !== 'undefined' &&
					typeof window.CSS?.escape === 'function'
						? window.CSS.escape(id)
						: id
								.replace(/([^\w-])/g, '\\$1')
								.replace(/^(\d)/, '\\3$1 ');
				const byId =
					document.getElementById?.(id) ||
					form.querySelector?.('#' + escapedId) ||
					null;
				if (byId) {
					return byId;
				}
			}
			if (control === file) {
				return form.querySelector?.('[data-portability-file-error]');
			}
			return null;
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
			const master = scope?.querySelector?.(
				'[data-portability-select-all]'
			);
			const control = master?.closest?.(
				'.ran-booster-portability__toolbar-select'
			);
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
					if (!target) {
						return;
					}
					const selected = group.querySelector?.(
						'[data-portability-credential-action]:checked'
					)?.value;
					target.disabled = selected !== 'target';
				});
			scope
				?.querySelectorAll?.('[data-portability-lookup]')
				?.forEach?.(function (card) {
					const target = card.querySelector?.(
						'[data-portability-lookup-target]'
					);
					if (!target) {
						return;
					}
					const selected = card.querySelector?.(
						'[data-portability-lookup-action]:checked'
					)?.value;
					target.disabled = selected !== 'target';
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

		function handlesCredentialRefresh(event) {
			const requestElement =
				event.detail?.requestConfig?.elt || event.detail?.elt;
			return Boolean(
				requestElement?.matches?.(
					'[data-portability-credential-refresh]'
				)
			);
		}

		function isLatestCredentialRefresh(event) {
			return event.detail?.xhr === credentialRefreshXhr;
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
			const notice =
				message.closest('[data-ran-booster-ui-notice]') || message;
			message.hidden = !text;
			notice.hidden = !text;
			message.textContent = text || '';
			if (text && notice !== message) {
				window.ranBoosterNotice.setIntent(notice, type);
			}
			// Success is announced with its completion event.
			if (type !== 'success') {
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

		function resetReview(clearResults = true) {
			++previewGeneration;
			const supersededRefresh = credentialRefreshXhr;
			credentialRefreshXhr = null;
			supersededRefresh?.abort();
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

		function appendCredentialDecisions(data) {
			decisions.forEach(function (decision, ordinal) {
				data.append(
					'credential_decisions[' + ordinal + '][action]',
					decision.action
				);
				if (decision.action === 'target' && decision.targetId) {
					data.append(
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
					data.append(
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
				.map(function (row) {
					return row.querySelector('[data-portability-select]');
				})
				.filter(Boolean);
			const selected = choices.filter(function (choice) {
				return choice.checked;
			}).length;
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
					.filter(function (choice) {
						return choice.checked;
					})
					.map(function (choice) {
						return choice.closest('[data-portability-row]');
					});
				// Imports count once per record ordinal and saved credentials once per provider profile, so a
				// dual-use record or a profile chosen on two cards counts once.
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
					// Empty state: announced to assistive tech, not shown.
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
			return actionableRows().filter(function (row) {
				return row.querySelector('[data-portability-select]')?.checked;
			});
		}

		// Lookup decisions that change the target, applied apart from package rows.
		function pendingLookups() {
			return Array.from(lookups).filter(function ([, decision]) {
				return (
					decision.action !== 'leave' &&
					(decision.action !== 'target' || decision.targetId)
				);
			});
		}

		// A decision survives a new review only while the target's lookup is unchanged.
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
									escapeSelectorValue(decision.action) +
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
						// The rendered default (Leave unset or Keep current) stands.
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

		function renderResult(result, row, rendered = null) {
			if (!results) {
				return null;
			}
			let resultType = 'success';
			if (result.status === 'failed') {
				resultType = 'error';
			} else if (result.status === 'provider_unavailable') {
				resultType = 'error';
			} else if (
				result.status === 'skipped' ||
				result.status === 'changed' ||
				result.status === 'unconfirmed'
			) {
				resultType = 'warning';
			} else if (result.status === 'pending') {
				resultType = 'info';
			}
			const text = rendered?.text || document.createElement('p');
			const created = rendered
				? null
				: window.ranBoosterNotice.create(resultType, {
						className: 'ran-booster-portability__apply-result',
					});
			const item = rendered?.item || created.host;
			const content = rendered ? text.parentNode : created.content;
			const credentialText =
				rendered?.credentialText || document.createElement('p');
			const type =
				row?.getAttribute('data-portability-package-type') ||
				__('Package', 'ran-booster');
			const name =
				row?.getAttribute('data-portability-package-name') ||
				row?.getAttribute('data-portability-package-identifier') ||
				__('Unknown', 'ran-booster');
			const identifier =
				row?.getAttribute('data-portability-package-identifier') || '';
			const shortLabel = sprintf(
				/* translators: 1: package type, 2: package name. */
				__('%1$s “%2$s”', 'ran-booster'),
				type,
				name
			);
			const label = identifier
				? shortLabel + ' (' + identifier + ')'
				: shortLabel;
			const resultMessage =
				result.message ||
				__('Package result unavailable.', 'ran-booster');

			if (rendered) {
				window.ranBoosterNotice.setIntent(item, resultType);
			}
			const credentialMessages = {
				transferred_available: __(
					'Transferred credential is available on this site.',
					'ran-booster'
				),
				target_selected: __(
					'Selected saved credential was verified for this repository.',
					'ran-booster'
				),
				unavailable: __(
					'Repository credential was not made available on this site.',
					'ran-booster'
				),
			};
			const previousCredential = rendered
				? credentialText.textContent
				: '';
			credentialText.textContent =
				credentialMessages[result.credential_state] || '';
			credentialText.hidden = !credentialText.textContent;
			text.textContent = label + ' — ' + resultMessage;
			if (!rendered) {
				content.appendChild(text);
				if (credentialText.textContent) {
					content.appendChild(credentialText);
				}
				results.appendChild(item);
			} else if (
				credentialText.textContent &&
				!credentialText.parentNode
			) {
				content.appendChild(credentialText);
			}
			window.ranBoosterAnnounce(
				[
					text.textContent,
					credentialText.textContent !== previousCredential
						? credentialText.textContent
						: '',
				]
					.filter(Boolean)
					.join(' ')
			);

			return { item, text, credentialText };
		}

		async function preview(
			clearResults = true,
			showButtonBusy = true,
			announceCompletion = false,
			focus = null
		) {
			clearFieldError(file);
			if (!file?.files?.length) {
				if (announceCompletion) {
					const missingFileMessage = __(
						'Choose a valid Blueprint ZIP.',
						'ran-booster'
					);
					showMessage('', 'info');
					if (!setFieldError(file, missingFileMessage)) {
						showMessage(missingFileMessage, 'error');
					}
				}
				return;
			}

			rememberSelections();
			const data = new FormData(form);
			appendCredentialDecisions(data);
			resetReview(clearResults);
			const generation = previewGeneration;
			if (showButtonBusy) {
				setPreviewBusy(true);
			}
			showMessage(__('Reviewing blueprint…', 'ran-booster'), 'info');

			try {
				const response = await window.fetch(settings.ajaxUrl, {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
				});
				const payload = await response.json();
				if (generation !== previewGeneration) {
					return;
				}
				if (
					!payload?.success ||
					typeof payload.data?.html !== 'string'
				) {
					throw new Error(
						payload?.data?.message ||
							__(
								'Unable to review this blueprint.',
								'ran-booster'
							)
					);
				}
				swapRegionHtml(review, payload.data.html);
				prepareCredentialRefresh();
				reviewConfirmed = true;
				restoreSelections();
				if (
					focus &&
					focus.ordinal !== null &&
					focus.ordinal !== undefined &&
					focus.ordinal !== ''
				) {
					const group = review.querySelector(
						'[data-portability-credential-ordinal="' +
							escapeSelectorValue(focus.ordinal) +
							'"]'
					);
					let control = null;
					if (focus.target) {
						control = group?.querySelector(
							'[data-portability-credential-target]'
						);
					} else if (focus.action) {
						control = group?.querySelector(
							'[data-portability-credential-action][value="' +
								escapeSelectorValue(focus.action) +
								'"]'
						);
					}
					try {
						control?.focus({ preventScroll: true });
					} catch {
						control?.focus();
					}
				}
				showReviewError(false);
				if (announceCompletion) {
					const completion = __('Blueprint reviewed.', 'ran-booster');
					showMessage(completion, 'success');
					announceSuccess(completion);
				} else {
					showMessage('', 'info');
				}
			} catch (error) {
				if (generation !== previewGeneration) {
					return;
				}
				reviewConfirmed = false;
				const errorText =
					error instanceof Error
						? error.message
						: __('Unable to review this blueprint.', 'ran-booster');
				if (
					errorText ===
						__('Choose a valid Blueprint ZIP.', 'ran-booster') &&
					setFieldError(file, errorText)
				) {
					showMessage('', 'info');
					return;
				}
				// Archive-read refusals intentionally do not distinguish a bad
				// ZIP from a wrong password, so keep them in the page notice.
				showMessage(errorText, 'error');
			} finally {
				if (showButtonBusy && generation === previewGeneration) {
					setPreviewBusy(false);
				}
			}
		}

		prepareCredentialRefresh();
		root.addEventListener('htmx:beforeRequest', function (event) {
			if (!handlesCredentialRefresh(event) || !event.detail?.xhr) {
				return;
			}
			credentialRefreshXhr = event.detail.xhr;
			++previewGeneration;
			setPreviewBusy(false);
			rememberSelections();
			showReviewError(false);
			setReviewBusy(true);
		});
		root.addEventListener('htmx:beforeSwap', function (event) {
			if (
				handlesCredentialRefresh(event) &&
				!isLatestCredentialRefresh(event)
			) {
				event.detail.shouldSwap = false;
			}
		});
		root.addEventListener('htmx:afterSwap', function (event) {
			if (
				!handlesCredentialRefresh(event) ||
				!isLatestCredentialRefresh(event)
			) {
				return;
			}
			prepareCredentialRefresh();
			reviewConfirmed = true;
			if (results && apply?.getAttribute('aria-busy') !== 'true') {
				clearApplyResults();
			}
			showReviewError(false);
			showMessage('', 'info');
			restoreSelections();
			setReviewBusy(false);
		});
		root.addEventListener('htmx:afterRequest', function (event) {
			if (
				!handlesCredentialRefresh(event) ||
				!isLatestCredentialRefresh(event) ||
				event.detail?.successful
			) {
				return;
			}
			reviewConfirmed = false;
			showReviewError(true);
			setReviewBusy(false);
		});

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			preview(true, true, true);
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
				if (
					window.htmx &&
					event.target.matches(
						'[data-portability-credential-refresh]'
					)
				) {
					return;
				}
				preview(true, true, false, {
					ordinal,
					action: event.target.value,
				});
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
					if (
						!window.htmx ||
						!event.target.matches(
							'[data-portability-credential-refresh]'
						)
					) {
						preview(true, true, false, {
							ordinal,
							target: true,
						});
					}
				}
				return;
			}
			if (event.target.matches('[data-portability-target-credential]')) {
				reviewConfirmed = false;
				updateSelectionControls();
				if (
					!window.htmx ||
					!event.target.matches(
						'[data-portability-credential-refresh]'
					)
				) {
					preview();
				}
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

		// One Apply request; a refusal uses the server's message, a lost response the given result.
		async function postApply(data, refusedMessage, lostResult) {
			try {
				const response = await window.fetch(settings.ajaxUrl, {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
				});
				const payload = await response.json();
				return payload?.success
					? payload.data
					: {
							status: 'failed',
							message: payload?.data?.message || refusedMessage,
						};
			} catch {
				return lostResult;
			}
		}

		apply?.addEventListener('click', async function () {
			const rows = selectedRows();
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
			const generation = previewGeneration;
			setApplyBusy(true);
			try {
				let appliedEverySelection = true;
				if (results) {
					clearApplyResults();
				}

				for (const row of rows) {
					if (generation !== previewGeneration) {
						break;
					}
					const rendered = renderResult(
						{
							status: 'pending',
							message: __('Applying…', 'ran-booster'),
						},
						row
					);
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
					const result = await postApply(
						data,
						__('Package apply failed.', 'ran-booster'),
						{
							status: 'failed',
							message: __(
								'Package apply failed. Review the blueprint again.',
								'ran-booster'
							),
						}
					);
					if (
						!result ||
						![
							'installed',
							'adopted',
							'credential_available',
						].includes(result.status)
					) {
						appliedEverySelection = false;
					}
					renderResult(result, row, rendered);
				}

				// Lookup decisions run after the package rows, or on their own.
				for (const [ordinal, decision] of lookupChanges) {
					if (generation !== previewGeneration) {
						break;
					}
					const card = review.querySelector(
						'[data-portability-lookup-ordinal="' +
							escapeSelectorValue(ordinal) +
							'"]'
					);
					const rendered = renderResult(
						{
							status: 'pending',
							message: __('Applying…', 'ran-booster'),
						},
						card
					);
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
					// A lost or unreadable response does not show the setting was left alone.
					const result = await postApply(
						data,
						__(
							'Public repository lookup was not changed.',
							'ran-booster'
						),
						{
							status: 'unconfirmed',
							message: __(
								'Booster could not confirm whether public repository lookup changed. Review the Blueprint again to see the current setting.',
								'ran-booster'
							),
						}
					);
					if (
						![
							'lookup_set',
							'lookup_replaced',
							'unchanged',
						].includes(result?.status)
					) {
						appliedEverySelection = false;
					}
					renderResult(result, card, rendered);
				}

				if (generation !== previewGeneration) {
					return;
				}
				await preview(false, false);
				if (
					appliedEverySelection &&
					generation + 1 === previewGeneration
				) {
					const completion = __(
						'All selected changes were applied.',
						'ran-booster'
					);
					if (results) {
						const item = document.createElement('p');
						item.textContent = completion;
						results.appendChild(item);
					}
					announceSuccess(completion);
				}
			} finally {
				setApplyBusy(false);
			}
		});
	}
})();
