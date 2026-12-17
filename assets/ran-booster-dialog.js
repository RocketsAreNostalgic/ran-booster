(function () {
	'use strict';

	// Present existing server-rendered nodes inside the public WordPress UI
	// Dialog. Nodes are moved, not cloned, and return to their original place
	// when the dialog closes, so the page markup survives every open.
	// ranBoosterOpenDialog returns a handle with close() and teardown(), or
	// null when the overlay is unavailable; callers then keep their native
	// behaviour. Pointer dismissal stays enabled by default for read-only
	// content; a form dialog opts out with disablePointerDismissal. A
	// canClose callback that returns false keeps the dialog open against
	// Escape, the close button and outside presses, for example while a
	// form it holds is submitting.
	//
	// The body is either one content node or a list of sections
	// ({ id, label, content }) shown as public WordPress UI Tabs; a single
	// section is still a tab list with one selected tab. Optional banner,
	// aside and footer nodes fill a banner header behind the title, a column
	// beside the body and a Dialog footer.
	//
	// ranBoosterOpenDialog.confirm opens a two-button AlertDialog;
	// ranBoosterOpenDialog.consent builds a checkbox-gated confirmation
	// dialog inside a hidden host outside the triggering form so Branch and
	// Release Connect confirmations share one modal contract.

	const parts = [
		'Root',
		'Popup',
		'Header',
		'Title',
		'Description',
		'Content',
		'CloseIconButton',
		'Portal',
	];
	const tabParts = ['Root', 'List', 'Tab', 'Panel'];
	let active = null;
	let confirming = false;
	let confirmSequence = 0;

	// Return false when the public confirmation runtime is unavailable.
	function confirmAction(
		trigger,
		title,
		description,
		onConfirm,
		onCancel,
		options = {}
	) {
		const ui = window.ranBoosterUI;
		const alert = ui?.AlertDialog;
		const element = window.wp?.element;
		if (
			ui?.version !== '0.26.0' ||
			!alert?.Root ||
			!alert.Popup ||
			typeof element?.createElement !== 'function' ||
			typeof element.createRoot !== 'function' ||
			typeof element.flushSync !== 'function' ||
			!trigger?.ownerDocument?.body
		) {
			return false;
		}
		if (confirming) {
			onCancel();
			return true;
		}
		confirming = true;
		const doc = trigger.ownerDocument;
		let host;
		let portal;
		let root;
		let inerted = [];
		let accepted = false;
		let finished = false;
		const cleanup = (event) => {
			if (event.detail?.elt?.contains(trigger)) {
				accepted = false;
				finish();
			}
		};
		function finish() {
			if (finished) {
				return;
			}
			finished = true;
			doc.removeEventListener('htmx:beforeCleanupElement', cleanup);
			queueMicrotask(() => {
				root.unmount();
				host.remove();
				portal?.remove();
				inerted.forEach((node) => node.removeAttribute('inert'));
				confirming = false;
				if (accepted) {
					onConfirm();
				} else {
					onCancel();
					if (trigger.isConnected) {
						trigger.focus();
					}
				}
			});
		}
		try {
			host = doc.createElement('div');
			if (alert.Portal) {
				portal = doc.createElement('div');
				portal.className = 'ran-booster-ui-dialog-portal';
				doc.body.append(host, portal);
			} else {
				doc.body.append(host);
			}
			inerted = Array.from(doc.body.children || []).filter(
				function (node) {
					if (
						node === host ||
						node === portal ||
						typeof node.hasAttribute !== 'function' ||
						node.hasAttribute('inert') ||
						node.matches?.(
							'script, style, template, link, [aria-live], .a11y-speak-region, .a11y-speak-intro-text'
						)
					) {
						return false;
					}
					node.setAttribute('inert', '');
					return true;
				}
			);
			root = element.createRoot(host);
			doc.addEventListener('htmx:beforeCleanupElement', cleanup);
			const contextText =
				typeof options?.context === 'string' && options.context !== ''
					? options.context
					: '';
			const detailText =
				typeof description === 'string' ? description : '';
			const extraDetails = Array.isArray(options?.details)
				? options.details.filter(
						(item) => typeof item === 'string' && item !== ''
					)
				: [];
			const popupProps = {
				title,
				className: 'ran-booster-confirm-dialog',
				'aria-modal': true,
			};
			let popupChildren = null;
			if (contextText || extraDetails.length > 0) {
				confirmSequence += 1;
				const describedBy = [];
				popupChildren = [];
				if (contextText) {
					const contextId = `ran-booster-confirm-context-${confirmSequence}`;
					popupChildren.push(
						element.createElement(
							'p',
							{
								key: 'context',
								id: contextId,
								className:
									'ran-booster-confirm-dialog__context',
							},
							contextText
						)
					);
					describedBy.push(contextId);
				}
				if (detailText) {
					const detailId = `ran-booster-confirm-detail-${confirmSequence}`;
					popupChildren.push(
						element.createElement(
							'p',
							{
								key: 'detail',
								id: detailId,
								className: 'ran-booster-confirm-dialog__detail',
							},
							detailText
						)
					);
					describedBy.push(detailId);
				}
				extraDetails.forEach((paragraph, index) => {
					const extraId = `ran-booster-confirm-detail-${confirmSequence}-${index + 1}`;
					popupChildren.push(
						element.createElement(
							'p',
							{
								key: `detail-${index + 1}`,
								id: extraId,
								className: 'ran-booster-confirm-dialog__detail',
							},
							paragraph
						)
					);
					describedBy.push(extraId);
				});
				// AlertDialog.Description only wires aria-describedby to one
				// plain string. Render multiple paragraphs as children and point
				// aria-describedby at every paragraph in visual order.
				popupProps['aria-describedby'] = describedBy.join(' ');
			} else if (detailText) {
				popupProps.description = detailText;
			}
			if (portal && alert.Portal) {
				popupProps.portal = element.createElement(alert.Portal, {
					container: portal,
				});
			}
			if (
				typeof options?.confirmButtonText === 'string' &&
				options.confirmButtonText !== ''
			) {
				popupProps.confirmButtonText = options.confirmButtonText;
			}
			if (
				typeof options?.cancelButtonText === 'string' &&
				options.cancelButtonText !== ''
			) {
				popupProps.cancelButtonText = options.cancelButtonText;
			}
			if (options?.intent === 'irreversible') {
				popupProps.intent = 'irreversible';
			}
			element.flushSync(() => {
				root.render(
					element.createElement(
						alert.Root,
						{
							defaultOpen: true,
							onConfirm: () => {
								accepted = true;
							},
							onOpenChange: (open) => {
								if (!open) {
									finish();
								}
							},
						},
						popupChildren
							? element.createElement(
									alert.Popup,
									popupProps,
									...popupChildren
								)
							: element.createElement(alert.Popup, popupProps)
					)
				);
			});
		} catch {
			doc.removeEventListener('htmx:beforeCleanupElement', cleanup);
			root?.unmount();
			host?.remove();
			portal?.remove();
			inerted.forEach((node) => node.removeAttribute('inert'));
			confirming = false;
			return false;
		}
		return true;
	}

	function components() {
		const ui = window.ranBoosterUI;
		const dialog = ui?.Dialog;
		const element = window.wp?.element;

		if (
			ui?.version !== '0.26.0' ||
			!dialog ||
			!parts.every((part) => dialog[part]) ||
			typeof element?.createElement !== 'function' ||
			typeof element.createRoot !== 'function' ||
			typeof element.flushSync !== 'function'
		) {
			return null;
		}

		return { dialog, element, tabs: ui.Tabs };
	}

	function validSections(sections, tabs) {
		const ids = new Set();

		return (
			sections.length > 0 &&
			tabParts.every((part) => tabs?.[part]) &&
			sections.every(function (section) {
				const fresh =
					typeof section?.id === 'string' &&
					section.id !== '' &&
					!ids.has(section.id);
				ids.add(section?.id);
				return (
					fresh &&
					typeof section.label === 'string' &&
					section.label !== '' &&
					!!section.content
				);
			})
		);
	}

	function openDialog(trigger, content, options = {}) {
		const available = components();
		const sections = Array.isArray(options.sections)
			? options.sections
			: null;
		const { banner, aside, footer } = options;
		const moved = [
			content,
			...(sections || []).map((section) => section?.content),
			banner,
			aside,
			footer,
		].filter(Boolean);
		const doc = moved[0]?.ownerDocument;

		if (
			!available ||
			!doc?.body ||
			typeof options.title !== 'string' ||
			options.title === '' ||
			(sections
				? content || !validSections(sections, available.tabs)
				: !content) ||
			(footer && !available.dialog.Footer) ||
			!moved.every((node) => node.parentNode)
		) {
			return null;
		}

		active?.teardown();

		const { dialog, tabs } = available;
		const { createElement, createRoot, flushSync } = available.element;
		const listeners = new AbortController();
		const markers = moved.map(function (node) {
			const marker = doc.createComment('ran-booster-dialog');
			node.parentNode.insertBefore(marker, node);
			return { node, marker };
		});
		const host = doc.createElement('div');
		const portal = doc.createElement('div');
		let title = options.title;
		let open = true;
		let finished = false;

		portal.className = 'ran-booster-ui-dialog-portal';
		doc.body.append(host, portal);
		let root;
		try {
			root = createRoot(host);
		} catch {
			markers.forEach(({ marker }) => marker.remove());
			host.remove();
			portal.remove();
			listeners.abort();
			return null;
		}
		// Everything else on the page is inert while the dialog is open,
		// including skip links and other siblings of the admin wrapper that
		// the library does not cover. Live regions stay announceable, and only
		// nodes made inert here are restored.
		const inerted = Array.from(doc.body.children).filter(function (node) {
			if (
				node === host ||
				node === portal ||
				node.hasAttribute('inert') ||
				node.matches(
					'script, style, template, link, [aria-live], .a11y-speak-region, .a11y-speak-intro-text'
				)
			) {
				return false;
			}
			node.setAttribute('inert', '');
			return true;
		});

		function tabStops() {
			return Array.from(
				portal.querySelectorAll(
					'a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]'
				)
			).filter(
				(node) =>
					!(
						node.tagName === 'INPUT' &&
						String(node.type || '').toLowerCase() === 'hidden'
					) &&
					!node.disabled &&
					node.getAttribute('tabindex') !== '-1' &&
					node.getAttribute('aria-hidden') !== 'true' &&
					!node.hasAttribute('data-base-ui-focus-guard') &&
					!node.closest('[hidden], [inert]')
			);
		}

		// Tab wraps inside the dialog: the last control goes to the first,
		// Shift+Tab from the first goes to the last, and focus that has
		// reached a focus guard or left the portal comes back in.
		function wrapTab(event) {
			if (
				event.key !== 'Tab' ||
				event.ctrlKey ||
				event.altKey ||
				event.metaKey ||
				!open
			) {
				return;
			}

			const stops = tabStops();
			const current = doc.activeElement;
			const index = stops.indexOf(current);
			const stray =
				index < 0 &&
				(!portal.contains(current) ||
					current.hasAttribute('data-base-ui-focus-guard'));
			const first = stops[0];
			const last = stops[stops.length - 1];

			if (!first) {
				event.preventDefault();
				return;
			}
			if (
				event.shiftKey &&
				(stray ||
					current === first ||
					current?.getAttribute?.('role') === 'dialog')
			) {
				event.preventDefault();
				last.focus();
			} else if (!event.shiftKey && (stray || current === last)) {
				event.preventDefault();
				first.focus();
			}
		}

		// Deprioritize the tooltip-wrapped close icon button so opening a dialog
		// never pops its tooltip (which would consume the first Escape press).
		function defaultInitialFocus() {
			const contentStop = tabStops().find(
				(node) =>
					!node.hasAttribute('data-wp-ui-dialog-close-icon') &&
					!node.hasAttribute('data-wp-ui-overlay-scroll-container')
			);
			if (contentStop) {
				return contentStop;
			}
			return portal.querySelector('[role="dialog"]') || true;
		}

		function finalFocus() {
			const focused = doc.activeElement;

			if (
				open ||
				!trigger?.isConnected ||
				(focused !== doc.body &&
					focused !== trigger &&
					!portal.contains(focused))
			) {
				return false;
			}

			return trigger;
		}

		// React owns each slot; the caller owns the node moved into it.
		function slot(className, node, key) {
			return createElement('div', {
				key,
				className,
				ref(element) {
					if (element && node.parentNode !== element) {
						element.appendChild(node);
					}
				},
			});
		}

		function body() {
			const main = sections
				? createElement(
						'div',
						{ className: 'ran-booster-ui-dialog__panels' },
						sections.map((section) =>
							createElement(
								tabs.Panel,
								{
									key: section.id,
									value: section.id,
									keepMounted: true,
									className: 'ran-booster-ui-dialog__panel',
								},
								slot(
									'ran-booster-ui-dialog__section',
									section.content
								)
							)
						)
					)
				: slot('ran-booster-ui-dialog__body', content);
			const contentElement = createElement(
				dialog.Content,
				null,
				options.description
					? createElement(
							dialog.Description,
							{ className: 'ran-booster-ui-dialog__description' },
							options.description
						)
					: null,
				aside
					? createElement(
							'div',
							{ className: 'ran-booster-ui-dialog__layout' },
							main,
							slot('ran-booster-ui-dialog__aside', aside)
						)
					: main
			);

			if (!sections) {
				return contentElement;
			}

			// The tab row stays above the scrolling content, so Tabs.Root
			// wraps both the list and the Content region holding the panels.
			return createElement(
				tabs.Root,
				{
					className: 'ran-booster-ui-dialog__tabs',
					defaultValue: sections[0].id,
				},
				createElement(
					tabs.List,
					{
						className: 'ran-booster-ui-dialog__tablist',
						activateOnFocus: true,
					},
					sections.map((section) =>
						createElement(
							tabs.Tab,
							{ key: section.id, value: section.id },
							section.label
						)
					)
				),
				contentElement
			);
		}

		function render() {
			flushSync(function () {
				root.render(
					createElement(
						dialog.Root,
						{
							open,
							disablePointerDismissal:
								options.disablePointerDismissal === true,
							onOpenChange(next) {
								if (!next && options.canClose?.() !== false) {
									handle.close();
								}
							},
							onOpenChangeComplete(next) {
								if (!next && !open) {
									handle.teardown();
								}
							},
						},
						createElement(
							dialog.Popup,
							{
								className: options.className,
								size: options.size || 'medium',
								'aria-modal': 'true',
								portal: createElement(dialog.Portal, {
									container: portal,
								}),
								initialFocus:
									options.initialFocus ?? defaultInitialFocus,
								finalFocus,
							},
							createElement(
								dialog.Header,
								banner
									? {
											className:
												'ran-booster-ui-dialog__banner',
										}
									: null,
								banner
									? slot(
											'ran-booster-ui-dialog__banner-media',
											banner
										)
									: null,
								createElement(
									dialog.Title,
									banner
										? {
												className:
													'ran-booster-ui-dialog__banner-title',
											}
										: null,
									title
								),
								createElement(
									dialog.CloseIconButton,
									options.closeLabel
										? { label: options.closeLabel }
										: null
								)
							),
							body(),
							footer
								? createElement(
										dialog.Footer,
										null,
										slot(
											'ran-booster-ui-dialog__actions',
											footer
										)
									)
								: null
						)
					)
				);
			});
		}

		const handle = {
			get isOpen() {
				return open;
			},
			setTitle(nextTitle) {
				if (open && nextTitle && nextTitle !== title) {
					title = nextTitle;
					render();
				}
			},
			close() {
				if (!open || finished) {
					return;
				}
				open = false;
				render();
			},
			teardown() {
				if (finished) {
					return;
				}
				finished = true;
				open = false;
				listeners.abort();
				flushSync(function () {
					root.unmount();
				});
				markers.forEach(function ({ node, marker }) {
					if (marker.parentNode) {
						marker.replaceWith(node);
					} else {
						node.remove();
					}
				});
				host.remove();
				portal.remove();
				inerted.forEach((node) => node.removeAttribute('inert'));
				if (active === handle) {
					active = null;
				}
				options.onClose?.();
			},
		};

		doc.addEventListener('keydown', wrapTab, {
			capture: true,
			signal: listeners.signal,
		});
		window.addEventListener('pagehide', handle.teardown, {
			signal: listeners.signal,
		});
		doc.addEventListener(
			'htmx:beforeCleanupElement',
			function (event) {
				// Wait until removal is committed: a later beforeSwap listener
				// can still refuse a swap. Track origins, including provider regions.
				const removed = event.detail?.elt;
				if (markers.some(({ marker }) => removed?.contains(marker))) {
					handle.teardown();
				}
			},
			{ signal: listeners.signal }
		);

		active = handle;
		try {
			render();
		} catch {
			handle.teardown();
			return null;
		}

		return handle;
	}

	function openConsentDialog(trigger, options = {}) {
		const opener =
			typeof window.ranBoosterOpenDialog === 'function'
				? window.ranBoosterOpenDialog
				: openDialog;
		const form = options.form || trigger?.form || null;
		const doc =
			options.document ||
			form?.ownerDocument ||
			trigger?.ownerDocument ||
			(typeof document !== 'undefined' ? document : null);
		if (typeof opener !== 'function' || !doc) {
			return null;
		}
		const dialogContainer = form?.parentNode || doc.body || form;
		const hostAttribute =
			options.hostAttribute || 'data-ran-booster-consent-dialog-host';
		let dialogHost = dialogContainer?.querySelector?.(`[${hostAttribute}]`);
		if (!dialogHost && dialogContainer?.appendChild) {
			dialogHost = doc.createElement('div');
			dialogHost.hidden = true;
			dialogHost.setAttribute(hostAttribute, '');
			dialogContainer.appendChild(dialogHost);
		}

		const body = doc.createElement('div');
		body.className =
			options.bodyClassName || 'ran-booster-connect-release-dialog';
		if (options.summaryText) {
			const summary = doc.createElement('p');
			summary.textContent = options.summaryText;
			body.appendChild(summary);
		}
		(Array.isArray(options.extraNodes) ? options.extraNodes : []).forEach(
			function (node) {
				if (node) {
					body.appendChild(node);
				}
			}
		);

		const checkboxes = (
			Array.isArray(options.consents) ? options.consents : []
		).map(function (consent) {
			const consentLabel = doc.createElement('label');
			consentLabel.className = 'ran-booster-switch-confirmation__consent';
			const checkbox = doc.createElement('input');
			checkbox.type = 'checkbox';
			checkbox.required = true;
			if (consent.attribute) {
				checkbox.setAttribute(consent.attribute, consent.value ?? '');
			}
			const consentText = doc.createElement('span');
			consentText.textContent = consent.label;
			consentLabel.appendChild(checkbox);
			consentLabel.appendChild(consentText);
			body.appendChild(consentLabel);
			return checkbox;
		});

		const footer = doc.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const cancelButton = doc.createElement('button');
		cancelButton.type = 'button';
		cancelButton.className =
			'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-neutral is-outline';
		cancelButton.textContent = options.cancelLabel || 'Cancel';

		const confirmButton = doc.createElement('button');
		confirmButton.type = 'button';
		confirmButton.className =
			'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-solid';
		confirmButton.disabled = checkboxes.length > 0;
		confirmButton.setAttribute(
			'aria-disabled',
			checkboxes.length > 0 ? 'true' : 'false'
		);
		if (options.confirmAttribute) {
			confirmButton.setAttribute(options.confirmAttribute, '');
		}
		confirmButton.textContent = options.confirmLabel || 'Confirm';

		const allChecked = function () {
			return checkboxes.every(function (box) {
				return box.checked === true;
			});
		};
		const syncConfirmReady = function () {
			const ready = allChecked();
			confirmButton.disabled = !ready;
			confirmButton.setAttribute(
				'aria-disabled',
				ready ? 'false' : 'true'
			);
		};
		checkboxes.forEach(function (checkbox) {
			checkbox.addEventListener('change', syncConfirmReady);
		});

		let handle = null;
		let confirmed = false;
		let cancelled = false;
		const notifyCancel = function () {
			if (cancelled || confirmed) {
				return;
			}
			cancelled = true;
			options.onCancel?.();
		};
		cancelButton.addEventListener('click', function () {
			handle?.close?.();
			notifyCancel();
		});
		confirmButton.addEventListener('click', function () {
			if (confirmed || !allChecked()) {
				return;
			}
			confirmed = true;
			handle?.close?.();
			options.onConfirm?.();
		});

		footer.appendChild(cancelButton);
		footer.appendChild(confirmButton);
		dialogHost?.replaceChildren?.(body, footer);
		const dialogOptions = {
			title: options.title,
			size: options.size || 'medium',
			footer,
			className: options.className,
			disablePointerDismissal: true,
			onClose() {
				dialogHost?.replaceChildren?.();
				notifyCancel();
			},
		};
		if (options.description) {
			dialogOptions.description = options.description;
		}
		handle = opener(trigger || form, body, dialogOptions);
		if (handle) {
			return handle;
		}
		dialogHost?.replaceChildren?.();
		return null;
	}

	openDialog.confirm = confirmAction;
	openDialog.consent = openConsentDialog;
	window.ranBoosterOpenDialog = openDialog;
})();
