/**
 * Transporter (Portability) Blueprint export, mode chooser, HTMX review coordination, and sequential apply UI.
 * Owns `.ran-booster-portability` flows, `[data-portability-export-form]`, and `[data-portability-preview]`.
 */
(function () {
	'use strict';
	const { __, _nx, sprintf } = wp.i18n;
	const q = (el, sel) => el?.querySelector?.(sel) ?? null;
	const qa = (el, sel) => Array.from(el?.querySelectorAll?.(sel) ?? []);

	window.wp.domReady(function () {
		initPortabilityModeChooser();
		initPortabilityExportDownload();
		initPortabilityExportSelection();
		initPortabilityPreview();
	});

	function initPortabilityExportSelection() {
		const master = q(document, '[data-portability-export-select-all]');
		const choices = qa(document, '[data-portability-export-select]');
		if (!master || !choices.length) {
			return;
		}
		const credRows = qa(
			document,
			'[data-portability-export-credential-row]'
		);
		const credChoices = qa(
			document,
			'[data-portability-export-credential]'
		);
		const form = q(document, '[data-portability-export-form]');
		const summary = q(document, '[data-portability-export-summary]');
		const submit = q(document, '[data-portability-export-submit]');
		const countEl = q(document, '[data-portability-export-selected-count]');

		function updateMaster() {
			const selected = choices.filter((c) => c.checked);
			const indexes = new Set(
				selected.map((c) =>
					c.getAttribute('data-portability-export-package-index')
				)
			);
			let credentialsChanged = false;
			credRows.forEach((row) => {
				const choice = q(row, '[data-portability-export-credential]');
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
			if (countEl) {
				countEl.textContent = sprintf(
					/* translators: %d: number of selected items. */
					__('%d selected', 'ran-booster'),
					selected.length
				);
			}
			const credCount = credChoices.filter(
				(c) => c.checked && !c.disabled
			).length;
			if (summary) {
				const pkgs = sprintf(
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
				const creds = sprintf(
					/* translators: %d: number of selected repository credential profiles. */
					_nx(
						'%d credential',
						'%d credentials',
						credCount,
						'Selected repository credentials',
						'ran-booster'
					),
					credCount
				);
				summary.textContent = credCount
					? sprintf(
							/* translators: 1: selected package count and noun. 2: selected credential-profile count and noun. */
							__(
								'%1$s, %2$s. Credential permissions have not been assessed.',
								'ran-booster'
							),
							pkgs,
							creds
						)
					: sprintf(
							/* translators: %s: selected package count and noun. */
							__('%s, no repository credentials.', 'ran-booster'),
							pkgs
						);
			}
			if (
				credentialsChanged &&
				typeof window.CustomEvent === 'function'
			) {
				form?.dispatchEvent(
					new window.CustomEvent(
						'ran-booster:portability-credentials-changed'
					)
				);
			}
		}

		master.addEventListener('change', () => {
			choices.forEach((c) => {
				c.checked = master.checked;
			});
			updateMaster();
		});
		[...choices, ...credChoices].forEach((c) =>
			c.addEventListener('change', updateMaster)
		);
		updateMaster();
	}

	function initPortabilityExportDownload() {
		const root = document.querySelector('.ran-booster-portability');
		const settings = window.ranBoosterPortability;
		const form = root?.querySelector('[data-portability-export-form]');
		const submit = form?.querySelector('[data-portability-export-submit]');
		const message = root?.querySelector(
			'[data-portability-export-message]'
		);
		const messageText = message?.querySelector(
			'[data-portability-export-message-text]'
		);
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
				const base = new URL(window.location?.href || settings.ajaxUrl);
				const parsed = new URL(trimmed, base.href);
				return HTTP_PROTOCOLS.has(base.protocol) &&
					HTTP_PROTOCOLS.has(parsed.protocol) &&
					parsed.origin === base.origin
					? parsed.href
					: null;
			} catch {
				return null;
			}
		}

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
			if (index > 0) {
				messageText.appendChild(
					document.createTextNode(text.slice(0, index))
				);
			}
			const anchor = document.createElement('a');
			anchor.href = href;
			anchor.textContent = label;
			messageText.appendChild(anchor);
			if (index + label.length < text.length) {
				messageText.appendChild(
					document.createTextNode(text.slice(index + label.length))
				);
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
			if (
				!window.ranBoosterNotice?.setFieldError?.(control, text, {
					scope: form,
				})
			) {
				return false;
			}
			control.focus?.();
			window.ranBoosterAnnounce?.(text, 'assertive');
			return true;
		}

		form.addEventListener('submit', async (event) => {
			if (event.defaultPrevented) {
				return;
			}
			event.preventDefault();
			showMessage('');
			submit.disabled = true;
			submit.setAttribute('aria-busy', 'true');
			const fallbackError = __(
				'Booster could not export this Blueprint. Please try again.',
				'ran-booster'
			);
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
						payload?.data?.message || fallbackError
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
				const filename =
					/^attachment; filename="(\d{8}-\d{6}_[a-z0-9][a-z0-9-]{0,212}_ran_booster_blueprint\.zip)"$/.exec(
						response.headers.get('content-disposition') || ''
					);
				link.href = url;
				link.download = filename
					? filename[1]
					: 'ran-booster-blueprint.zip';
				document.body.appendChild(link);
				link.click();
				link.remove();
				window.URL.revokeObjectURL(url);
				const warnings = response.headers.get(
					'X-RAN-Blueprint-Requirement-Warnings'
				);
				const warning =
					/^[1-9][0-9]{0,2}$/.test(warnings || '') &&
					Number(warnings) <= 128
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
				const text =
					error instanceof Error ? error.message : fallbackError;
				const detail =
					error instanceof Error ? error.portabilityError : null;
				if (!showPasswordFieldError(text, detail)) {
					showMessage(text, 'error', detail?.link ?? null);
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
				(b) => b.getAttribute('data-portability-mode') === mode
			);
		const focusFlowHeading = (mode) =>
			flows
				.find((f) => f.id === 'ran-booster-portability-' + mode)
				?.querySelector('h3')
				?.focus();

		function selectMode(mode, moveFocus = true) {
			activeMode = hasMode(mode) ? mode : null;
			modeButtons.forEach((b) =>
				b.setAttribute(
					'aria-expanded',
					activeMode !== null &&
						b.getAttribute('data-portability-mode') === activeMode
						? 'true'
						: 'false'
				)
			);
			flows.forEach((f) => {
				f.hidden =
					activeMode === null ||
					f.id !== 'ran-booster-portability-' + activeMode;
			});
			if (landing) {
				landing.hidden = activeMode !== null;
			}
			if (activeMode !== null && moveFocus) {
				focusFlowHeading(activeMode);
			}
		}

		modeButtons.forEach((b) =>
			b.addEventListener('click', () => {
				const mode = b.getAttribute('data-portability-mode');
				selectMode(activeMode === mode ? null : mode);
			})
		);

		const requestedMode = window.location.hash.match(
			/^#ran-booster-portability-([a-z0-9][a-z0-9-]{0,63})$/
		)?.[1];
		const initialMode = flows
			.find((f) => !f.hidden)
			?.id?.match(
				/^ran-booster-portability-([a-z0-9][a-z0-9-]{0,63})$/
			)?.[1];
		if (hasMode(requestedMode)) {
			selectMode(requestedMode);
			const doc = root.ownerDocument || document;
			if (doc.readyState !== 'complete') {
				// Browser fragment scrolling can blur the newly unhidden heading after DOMContentLoaded; restore focus on load unless the user moved it.
				window.addEventListener?.(
					'load',
					() => {
						const active = doc.activeElement;
						if (
							root.isConnected !== false &&
							activeMode === requestedMode &&
							(!active || active === doc.body)
						) {
							focusFlowHeading(requestedMode);
						}
					},
					{ once: true }
				);
			}
		} else if (hasMode(initialMode)) {
			selectMode(initialMode, false);
		}
	}

	function initPortabilityPreview() {
		const root = q(document, '.ran-booster-portability');
		const settings = window.ranBoosterPortability;
		const form = q(root, '[data-portability-preview]');
		const review = q(root, '[data-portability-review]');
		if (
			!root ||
			!form ||
			!review ||
			!q(root, '[data-portability-preview-message]') ||
			!settings?.ajaxUrl
		) {
			return;
		}
		const previewSubmit = q(form, '[data-portability-preview-submit]');
		const previewLabel = q(
			previewSubmit,
			'[data-portability-preview-label]'
		);
		const apply = q(root, '[data-portability-apply]');
		const applyLabel = q(apply, '[data-portability-apply-label]');
		const results = q(root, '[data-portability-apply-results]');
		const applySummary = q(root, '[data-portability-apply-summary]');
		const reviewError = q(root, '[data-portability-review-error]');
		const file = q(form, 'input[type="file"]');
		const emptyReview = review.innerHTML;
		const previewIdleLabel = previewLabel?.textContent || '';
		const applyIdleLabel = applyLabel?.textContent || '';
		const PREVIEW_MSG_ID = 'ran-booster-portability-import-preview-message';
		let activeReviewXhr = null;
		let activeReviewKind = 'preview';
		let pendingPostApplyResolve = null;
		let reviewConfirmed = false;
		let reviewEpoch = 0;
		let busyFocusedId = '';
		form.noValidate = true;

		const eltOf = (e) => e.detail?.requestConfig?.elt || e.detail?.elt;
		const isPreviewReq = (e) => eltOf(e) === form;
		const isRefreshReq = (e) =>
			Boolean(
				eltOf(e)?.matches?.('[data-portability-credential-refresh]')
			);
		const isReviewReq = (e) => isPreviewReq(e) || isRefreshReq(e);
		const isRetargeted = (e) =>
			e.detail?.xhr?.getResponseHeader?.('HX-Retarget') ===
			'#' + PREVIEW_MSG_ID;
		const fileErrOpts = () => ({
			scope: form,
			fallbackIndicator: q(form, '[data-portability-file-error]'),
		});

		function importFieldErrorTarget(errorDetail) {
			return errorDetail?.code === 'blueprint_missing'
				? 'blueprint'
				: null;
		}

		function setFileError(text) {
			if (
				!window.ranBoosterNotice?.setFieldError?.(
					file,
					text,
					fileErrOpts()
				)
			) {
				return false;
			}
			file?.focus?.();
			return true;
		}

		function setButtonBusy(button, label, idle, busy) {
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
					? button.dataset.busyLabel || idle
					: idle;
			}
		}

		const setPreviewBusy = (busy) =>
			setButtonBusy(previewSubmit, previewLabel, previewIdleLabel, busy);

		function showMessage(text, type) {
			const message = q(root, '[data-portability-preview-message]');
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

		function swapHtml(target, markup) {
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

		function syncReviewControls() {
			const wrap = q(review, '[data-portability-select-all]')?.closest?.(
				'.ran-booster-portability__toolbar-select'
			);
			if (wrap) {
				wrap.hidden = false;
			}
			[
				['credential-group', 'credential-target', 'credential-action'],
				['lookup', 'lookup-target', 'lookup-action'],
			].forEach(([groupAttr, targetAttr, actionAttr]) =>
				qa(review, `[data-portability-${groupAttr}]`).forEach((g) => {
					const t = q(g, `[data-portability-${targetAttr}]`);
					if (t) {
						t.disabled =
							q(g, `[data-portability-${actionAttr}]:checked`)
								?.value !== 'target';
					}
				})
			);
		}

		function showReviewError(visible) {
			if (!reviewError) {
				return;
			}
			reviewError.hidden = !visible;
			const text = visible ? (reviewError.textContent || '').trim() : '';
			if (text) {
				window.ranBoosterAnnounce?.(text, 'assertive', reviewError);
			}
		}

		const actionableRows = () =>
			qa(
				review,
				'[data-portability-row][data-portability-action]'
			).filter(
				(r) =>
					Boolean(q(r, '[data-portability-select]')) &&
					(['install', 'adopt'].includes(
						r.getAttribute('data-portability-action')
					) ||
						r.getAttribute(
							'data-portability-credential-recovery'
						) === 'true')
			);
		const selectedRows = () =>
			actionableRows().filter(
				(r) => q(r, '[data-portability-select]')?.checked
			);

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

		function readCardDecision(card, kind) {
			const action = q(
				card,
				`[data-portability-${kind}-action]:checked`
			)?.value;
			if (!action) {
				return null;
			}
			const targetId =
				action === 'target'
					? q(card, `[data-portability-${kind}-target]`)?.value || ''
					: '';
			return action === 'target' && !targetId
				? null
				: { action, targetId };
		}

		function pendingLookups() {
			return qa(review, '[data-portability-lookup]')
				.map((card) => {
					const d = readCardDecision(card, 'lookup');
					return !d || d.action === 'leave'
						? null
						: {
								card,
								ordinal: card.getAttribute(
									'data-portability-lookup-ordinal'
								),
								action: d.action,
								targetId: d.targetId,
								expected:
									card.getAttribute(
										'data-portability-lookup-current'
									) || '',
								provider:
									card.getAttribute(
										'data-portability-credential-provider'
									) || '',
							};
				})
				.filter(Boolean);
		}

		function updateSelectionControls() {
			const choices = actionableRows()
				.map((r) => q(r, '[data-portability-select]'))
				.filter(Boolean);
			const selected = choices.filter((c) => c.checked);
			const master = q(review, '[data-portability-select-all]');
			const countEl = q(review, '[data-portability-selected-count]');
			if (countEl) {
				countEl.textContent = sprintf(
					/* translators: %d: number of selected items. */
					__('%d selected', 'ran-booster'),
					selected.length
				);
			}
			if (master) {
				master.checked =
					choices.length > 0 && selected.length === choices.length;
				master.indeterminate =
					selected.length > 0 && selected.length < choices.length;
			}
			const lookups = pendingLookups();
			if (apply) {
				apply.disabled =
					(selected.length === 0 && lookups.length === 0) ||
					!reviewConfirmed;
			}
			if (!applySummary) {
				return;
			}
			if (!selected.length && !lookups.length) {
				applySummary.classList.add('screen-reader-text');
				applySummary.textContent = __(
					'No changes selected.',
					'ran-booster'
				);
				return;
			}
			const imports = new Set();
			const targets = new Set();
			const rows = selected.map((c) =>
				c.closest('[data-portability-row]')
			);
			rows.forEach((row) => {
				const ord = row?.getAttribute(
					'data-portability-credential-ordinal'
				);
				const provider =
					row?.getAttribute('data-portability-credential-provider') ||
					'';
				const dec =
					ord === null
						? null
						: readCardDecision(
								q(
									review,
									`[data-portability-credential-group][data-portability-credential-ordinal="${window.CSS.escape(ord)}"]`
								),
								'credential'
							);
				if (dec?.action === 'import') {
					imports.add(ord);
				} else if (dec?.action === 'target') {
					targets.add(`${provider}:${dec.targetId}`);
				}
				const saved = q(
					row,
					'[data-portability-target-credential]'
				)?.value;
				if (saved) {
					targets.add(`${provider}:${saved}`);
				}
			});
			lookups.forEach((entry) =>
				entry.action === 'import'
					? imports.add(entry.ordinal)
					: targets.add(`${entry.provider}:${entry.targetId}`)
			);
			const pkgCount = rows.filter(
				(r) =>
					r?.getAttribute('data-portability-credential-recovery') !==
					'true'
			).length;
			applySummary.classList.remove('screen-reader-text');
			applySummary.replaceChildren(
				...[
					sprintf(
						/* translators: %d: selected package-change count. */
						__('Package changes: %d', 'ran-booster'),
						pkgCount
					),
					sprintf(
						/* translators: %d: selected repository-credential import count. */
						__('Credentials to import: %d', 'ran-booster'),
						imports.size
					),
					sprintf(
						/* translators: %d: selected saved-credential count. */
						__('Saved credentials to use: %d', 'ran-booster'),
						targets.size
					),
					lookups.length
						? sprintf(
								/* translators: %d: selected public repository lookup change count. */
								__(
									'Public repository lookup changes: %d',
									'ran-booster'
								),
								lookups.length
							)
						: '',
					pkgCount
						? __('Deployment will remain Disabled.', 'ran-booster')
						: __(
								'Managed package settings will remain unchanged.',
								'ran-booster'
							),
					__(
						'Credential permissions have not been assessed.',
						'ran-booster'
					),
				]
					.filter(Boolean)
					.map((line) => {
						const fact = document.createElement('span');
						fact.className = 'ran-booster-portability__apply-fact';
						fact.textContent = line + ' ';
						return fact;
					})
			);
		}

		function focusElement(el) {
			if (!el || typeof el.focus !== 'function') {
				return;
			}
			try {
				el.focus({ preventScroll: true });
			} catch {
				el.focus();
			}
		}

		function settlePostApply() {
			const resolve = pendingPostApplyResolve;
			pendingPostApplyResolve = null;
			resolve?.();
		}

		function cancelActiveReview() {
			reviewEpoch += 1;
			const superseded = activeReviewXhr;
			const wasPreview =
				activeReviewKind === 'preview' && Boolean(superseded);
			activeReviewXhr = null;
			activeReviewKind = 'preview';
			superseded?.abort();
			if (wasPreview) {
				showMessage('', 'info');
			}
			settlePostApply();
		}

		function setReviewBusy(busy) {
			const doc = review.ownerDocument || document;
			review.classList.toggle('is-updating', busy);
			if (busy) {
				const active = doc.activeElement;
				if (active && review.contains?.(active) && active.id) {
					busyFocusedId = active.id;
				}
				review.setAttribute('aria-busy', 'true');
				reviewConfirmed = false;
				qa(
					review,
					'[data-portability-select], [data-portability-lookup-action], [data-portability-lookup-target]'
				).forEach((c) => {
					if (!c.disabled) {
						c.disabled = true;
						c.setAttribute('data-portability-busy-disabled', '');
					}
				});
			} else {
				review.removeAttribute('aria-busy');
				qa(review, '[data-portability-busy-disabled]').forEach((c) => {
					c.removeAttribute('data-portability-busy-disabled');
					c.disabled = false;
				});
				syncReviewControls();
			}
			const master = q(review, '[data-portability-select-all]');
			if (master) {
				master.disabled = busy || actionableRows().length === 0;
			}
			updateSelectionControls();
			if (!busy && busyFocusedId) {
				const restoreId = busyFocusedId;
				busyFocusedId = '';
				const active = doc.activeElement;
				if (!active || active === doc.body) {
					focusElement(doc.getElementById?.(restoreId));
				}
			}
		}

		function finishReview(confirmed) {
			activeReviewXhr = null;
			reviewConfirmed = confirmed;
			setPreviewBusy(false);
			setReviewBusy(false);
			activeReviewKind = 'preview';
			settlePostApply();
		}

		function resetReview() {
			cancelActiveReview();
			busyFocusedId = '';
			swapHtml(review, emptyReview);
			syncReviewControls();
			finishReview(false);
			showReviewError(false);
			if (results && apply?.getAttribute('aria-busy') !== 'true') {
				swapHtml(results, '');
			}
		}

		function buildApplyNotice(intent, text, status = '') {
			const created = window.ranBoosterNotice.create(intent, {
				className: 'ran-booster-portability__apply-result',
			});
			if (status) {
				created.host.setAttribute(
					'data-portability-apply-status',
					status
				);
			}
			const p = document.createElement('p');
			p.textContent = text;
			created.content.replaceChildren(p);
			return created.host;
		}

		async function postApplyItem(rowOrCard, data, lostMessage) {
			let slot = null;
			if (results) {
				slot = document.createElement('div');
				slot.setAttribute('data-portability-apply-slot', '');
				const label = sprintf(
					/* translators: 1: package type, 2: package name. */
					__('%1$s “%2$s”', 'ran-booster'),
					rowOrCard?.getAttribute('data-portability-package-type') ||
						__('Package', 'ran-booster'),
					rowOrCard?.getAttribute('data-portability-package-name') ||
						rowOrCard?.getAttribute(
							'data-portability-package-identifier'
						) ||
						__('Unknown', 'ran-booster')
				);
				const pending = label + ' — ' + __('Applying…', 'ran-booster');
				slot.dataset.portabilityApplyLabel = label;
				slot.appendChild(buildApplyNotice('info', pending));
				results.appendChild(slot);
				window.ranBoosterAnnounce(pending, 'polite');
			}
			try {
				const response = await window.fetch(settings.ajaxUrl, {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
					headers: { 'HX-Request': 'true' },
				});
				const html = await response.text();
				if (slot && html.includes('data-portability-apply-status')) {
					swapHtml(slot, html);
					const status =
						q(
							slot,
							'[data-portability-apply-status]'
						)?.getAttribute('data-portability-apply-status') ||
						'failed';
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
				const label = slot.dataset?.portabilityApplyLabel || '';
				const summary = label
					? label + ' — ' + lostMessage
					: lostMessage;
				slot.replaceChildren(
					buildApplyNotice('warning', summary, 'unconfirmed')
				);
				window.ranBoosterAnnounce(summary, 'polite');
			}
			return 'unconfirmed';
		}

		syncReviewControls();
		if (window.htmx?.process) {
			form.setAttribute('hx-post', settings.ajaxUrl);
			window.htmx.process(form);
		}
		form.addEventListener('htmx:abort', () => {
			activeReviewXhr = null;
			setReviewBusy(false);
		});

		root.addEventListener('htmx:configRequest', (event) => {
			const params = event.detail?.parameters;
			if (!params || !isReviewReq(event)) {
				return;
			}
			// Omit incomplete target decisions (empty target_id) and attach lookup expected current_id for server state reset parity.
			['credential_decisions', 'lookup_decisions'].forEach((prefix) => {
				Object.keys(params).forEach((key) => {
					const match = key.match(
						new RegExp('^' + prefix + '\\[(\\d+)\\]\\[action\\]$')
					);
					if (!match) {
						return;
					}
					const ord = match[1];
					if (
						params[key] === 'target' &&
						!params[`${prefix}[${ord}][target_id]`]
					) {
						delete params[key];
						delete params[`${prefix}[${ord}][target_id]`];
						return;
					}
					if (prefix === 'lookup_decisions') {
						const card = q(
							review,
							`[data-portability-lookup-ordinal="${window.CSS.escape(ord)}"]`
						);
						if (card) {
							params[`lookup_decisions[${ord}][expected]`] =
								card.getAttribute(
									'data-portability-lookup-current'
								) || '';
						}
					}
				});
			});
		});

		root.addEventListener('htmx:beforeRequest', (event) => {
			if (!isReviewReq(event) || !event.detail?.xhr) {
				return;
			}
			if (isPreviewReq(event)) {
				window.ranBoosterNotice?.clearFieldError?.(file, fileErrOpts());
				if (!file?.files?.length) {
					event.preventDefault();
					const missing = __(
						'Choose a valid Blueprint ZIP.',
						'ran-booster'
					);
					showMessage('', 'info');
					if (setFileError(missing)) {
						window.ranBoosterAnnounce(missing, 'assertive');
					} else {
						showMessage(missing, 'error');
					}
					finishReview(false);
					return;
				}
				reviewEpoch += 1;
				activeReviewXhr = event.detail.xhr;
				reviewConfirmed = false;
				showReviewError(false);
				setReviewBusy(true);
				if (activeReviewKind !== 'post-apply') {
					activeReviewKind = 'preview';
					if (
						results &&
						apply?.getAttribute('aria-busy') !== 'true'
					) {
						swapHtml(results, '');
					}
					setPreviewBusy(true);
					showMessage(
						__('Reviewing blueprint…', 'ran-booster'),
						'info'
					);
				}
				return;
			}
			const elt = eltOf(event);
			if (
				(elt?.matches?.('[data-portability-credential-action]') &&
					!elt.checked) ||
				(elt?.matches?.('[data-portability-credential-target]') &&
					(elt.disabled || !elt.value))
			) {
				event.preventDefault();
				return;
			}
			reviewEpoch += 1;
			activeReviewKind = 'credential-refresh';
			activeReviewXhr = event.detail.xhr;
			setPreviewBusy(false);
			showReviewError(false);
			setReviewBusy(true);
		});

		root.addEventListener('htmx:beforeSwap', (event) => {
			if (!isReviewReq(event)) {
				return;
			}
			if (event.detail?.xhr !== activeReviewXhr) {
				event.detail.shouldSwap = false;
			} else if (
				event.detail?.xhr?.status >= 400 &&
				isRetargeted(event)
			) {
				event.detail.shouldSwap = true;
			}
		});

		root.addEventListener('htmx:afterSwap', (event) => {
			if (!isReviewReq(event) || event.detail?.xhr !== activeReviewXhr) {
				return;
			}
			if (event.target?.id === PREVIEW_MSG_ID || isRetargeted(event)) {
				const noticeWrap = document.getElementById(PREVIEW_MSG_ID);
				const errorText = (
					q(root, '[data-portability-preview-message]')
						?.textContent ||
					__('Unable to review this blueprint.', 'ran-booster')
				).trim();
				finishReview(false);
				if (
					importFieldErrorTarget({
						code: noticeWrap?.getAttribute(
							'data-portability-error-code'
						),
					}) === 'blueprint' &&
					setFileError(errorText)
				) {
					showMessage('', 'info');
				}
				window.ranBoosterAnnounce(errorText, 'assertive');
				return;
			}
			syncReviewControls();
			if (
				isRefreshReq(event) &&
				results &&
				apply?.getAttribute('aria-busy') !== 'true'
			) {
				swapHtml(results, '');
			}
			showReviewError(false);
			const wasPreview = activeReviewKind === 'preview';
			finishReview(true);
			showMessage(
				wasPreview ? __('Blueprint reviewed.', 'ran-booster') : '',
				wasPreview ? 'success' : 'info'
			);
		});

		root.addEventListener('htmx:afterRequest', (event) => {
			if (
				!isReviewReq(event) ||
				event.detail?.xhr !== activeReviewXhr ||
				event.detail?.successful ||
				isRetargeted(event)
			) {
				return;
			}
			finishReview(false);
			if (isRefreshReq(event)) {
				showReviewError(true);
			} else {
				showMessage(
					__('Unable to review this blueprint.', 'ran-booster'),
					'error'
				);
			}
		});

		form.addEventListener('change', (event) => {
			if (event.target === file) {
				window.ranBoosterNotice?.clearFieldError?.(file, fileErrOpts());
				resetReview();
				showMessage('', 'info');
			}
		});
		form.addEventListener('input', (event) => {
			if (event.target.matches('input[name="password"]')) {
				resetReview();
				showMessage('', 'info');
			}
		});
		root.addEventListener('change', (event) => {
			const el = event.target;
			if (
				el.matches(
					'[data-portability-lookup-action], [data-portability-lookup-target]'
				)
			) {
				syncReviewControls();
				updateSelectionControls();
			} else if (el.matches('[data-portability-credential-action]')) {
				cancelActiveReview();
				reviewConfirmed = false;
				setPreviewBusy(false);
				setReviewBusy(false);
				if (el.value === 'target') {
					const target = q(
						el.closest('[data-portability-credential-group]'),
						'[data-portability-credential-target]'
					);
					if (!target?.value) {
						focusElement(target);
					} else if (
						window.htmx &&
						target.matches('[data-portability-credential-refresh]')
					) {
						target.dispatchEvent(
							new Event('change', { bubbles: true })
						);
					}
				}
			} else if (
				el.matches(
					'[data-portability-credential-target], [data-portability-target-credential]'
				)
			) {
				cancelActiveReview();
				reviewConfirmed = false;
				setPreviewBusy(false);
				setReviewBusy(false);
			} else if (el.matches('[data-portability-select-all]')) {
				actionableRows().forEach((row) => {
					const c = q(row, '[data-portability-select]');
					if (c) {
						c.checked = el.checked;
					}
				});
				updateSelectionControls();
			} else if (el.matches('[data-portability-select]')) {
				updateSelectionControls();
			}
		});

		apply?.addEventListener('click', async () => {
			const rows = orderRowsForApply(selectedRows());
			const lookupChanges = pendingLookups();
			if (
				apply.getAttribute('aria-busy') === 'true' ||
				(!rows.length && !lookupChanges.length) ||
				!file?.files?.length
			) {
				return;
			}
			const selectedIndexes = rows.map((r) =>
				r.getAttribute('data-portability-row')
			);
			const credentialFields = [];
			qa(review, '[data-portability-credential-group]').forEach((g) => {
				const ord = g.getAttribute(
					'data-portability-credential-ordinal'
				);
				const dec = readCardDecision(g, 'credential');
				if (ord !== null && dec) {
					credentialFields.push([
						`credential_decisions[${ord}][action]`,
						dec.action,
					]);
					if (dec.action === 'target') {
						credentialFields.push([
							`credential_decisions[${ord}][target_id]`,
							dec.targetId,
						]);
					}
				}
			});
			qa(review, '[data-portability-target-credential]').forEach((s) => {
				const rowIdx = s.getAttribute('data-portability-row');
				if (rowIdx !== null && s.value) {
					credentialFields.push([
						`target_credentials[${rowIdx}]`,
						s.value,
					]);
				}
			});
			const startingEpoch = reviewEpoch;
			setButtonBusy(apply, applyLabel, applyIdleLabel, true);
			try {
				let appliedEverySelection = true;
				if (results) {
					swapHtml(results, '');
				}
				const newApplyFormData = () => {
					const data = new FormData(form);
					data.set('action', 'ran_booster_apply_blueprint');
					data.set('nonce', form.dataset.portabilityApplyNonce || '');
					return data;
				};

				for (const row of rows) {
					if (reviewEpoch !== startingEpoch) {
						break;
					}
					const data = newApplyFormData();
					selectedIndexes.forEach((i) =>
						data.append('selected_rows[]', i)
					);
					const rel = row.getAttribute(
						'data-portability-release-review'
					);
					const relNonce = row.getAttribute(
						'data-portability-release-review-nonce'
					);
					const rowNonce = row.getAttribute(
						'data-portability-review-nonce'
					);
					if (rel !== null && relNonce !== null) {
						data.set('release_review', rel);
						data.set('release_review_nonce', relNonce);
					}
					if (rowNonce) {
						data.set('review_nonce', rowNonce);
					}
					const action =
						row.getAttribute('data-portability-action') || '';
					data.set(
						'row',
						row.getAttribute('data-portability-row') || ''
					);
					data.set('review_action', action);
					data.set('adopt', action === 'adopt' ? '1' : '0');
					credentialFields.forEach(([k, v]) => data.append(k, v));
					const status = await postApplyItem(
						row,
						data,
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

				for (const d of lookupChanges) {
					if (reviewEpoch !== startingEpoch) {
						break;
					}
					const data = newApplyFormData();
					data.set('lookup', d.ordinal || '');
					data.set('lookup_action', d.action);
					data.set('lookup_expected', d.expected);
					const nonce = d.card?.getAttribute(
						'data-portability-lookup-review-nonce'
					);
					if (nonce) {
						data.set('lookup_review_nonce', nonce);
					}
					if (d.action === 'target') {
						data.set('lookup_target_id', d.targetId);
					}
					const status = await postApplyItem(
						d.card,
						data,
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

				if (reviewEpoch !== startingEpoch) {
					return;
				}
				if (window.htmx?.trigger) {
					activeReviewKind = 'post-apply';
					await new Promise((resolve) => {
						pendingPostApplyResolve = resolve;
						window.htmx.trigger(form, 'submit');
					});
				}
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
				setButtonBusy(apply, applyLabel, applyIdleLabel, false);
				updateSelectionControls();
			}
		});
	}
})();
