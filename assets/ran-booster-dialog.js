/**
 * Shared WordPress UI Dialog and AlertDialog confirmation host.
 * Owns window.ranBoosterOpenDialog, moving server-rendered nodes in and restoring them on close.
 */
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
	// ranBoosterOpenDialog.confirm opens a two-button AlertDialog.
	function __(text, domain) {
		const translate = window.wp?.i18n?.__;
		return typeof translate === 'function' ? translate(text, domain) : text;
	}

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

	// Everything else on the page is inert while a modal is open, including
	// skip links and siblings outside the admin wrapper. Live regions stay
	// announceable, and only nodes made inert here are restored.
	function inertSiblings(doc, skip) {
		const inerted = Array.from(doc.body.children || []).filter((node) => {
			if (
				skip.includes(node) ||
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
		});
		return () => inerted.forEach((node) => node.removeAttribute('inert'));
	}

	function createPortalHost(doc, withPortal) {
		const host = doc.createElement('div');
		if (!withPortal) {
			doc.body.append(host);
			return { host, portal: null };
		}
		const portal = doc.createElement('div');
		portal.className = 'ran-booster-ui-dialog-portal';
		doc.body.append(host, portal);
		return { host, portal };
	}

	// Return false when the public confirmation runtime is unavailable.
	function confirmAction(
		trigger,
		title,
		description,
		onConfirm,
		onCancel,
		options = {}
	) {
		const bridge = window.ranBoosterUiMount;
		const runtime = bridge?.resolve('AlertDialog', ['Root', 'Popup']);
		if (!runtime || !trigger?.ownerDocument?.body) {
			return false;
		}
		if (confirming) {
			onCancel();
			return true;
		}
		confirming = true;
		const { component: alert, element } = runtime;
		const doc = trigger.ownerDocument;
		let host;
		let portal;
		let root;
		let restoreInert = () => {};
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
				bridge.unmount(root, false, element);
				host.remove();
				portal?.remove();
				restoreInert();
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
			({ host, portal } = createPortalHost(doc, Boolean(alert.Portal)));
			restoreInert = inertSiblings(doc, [host, portal]);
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
				const addParagraph = (key, id, className, text) => {
					popupChildren.push(
						element.createElement('p', { key, id, className }, text)
					);
					describedBy.push(id);
				};
				if (contextText) {
					addParagraph(
						'context',
						`ran-booster-confirm-context-${confirmSequence}`,
						'ran-booster-confirm-dialog__context',
						contextText
					);
				}
				if (detailText) {
					addParagraph(
						'detail',
						`ran-booster-confirm-detail-${confirmSequence}`,
						'ran-booster-confirm-dialog__detail',
						detailText
					);
				}
				extraDetails.forEach((paragraph, index) =>
					addParagraph(
						`detail-${index + 1}`,
						`ran-booster-confirm-detail-${confirmSequence}-${index + 1}`,
						'ran-booster-confirm-dialog__detail',
						paragraph
					)
				);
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
			popupProps.confirmButtonText =
				typeof options?.confirmButtonText === 'string' &&
				options.confirmButtonText !== ''
					? options.confirmButtonText
					: __('Confirm', 'ran-booster');
			popupProps.cancelButtonText =
				typeof options?.cancelButtonText === 'string' &&
				options.cancelButtonText !== ''
					? options.cancelButtonText
					: __('Cancel', 'ran-booster');
			if (
				options?.intent === 'irreversible' ||
				options?.intent === 'warning'
			) {
				popupProps.intent = options.intent;
				if (options.intent === 'warning') {
					popupProps.className = `${popupProps.className} is-warning`;
					popupProps['data-ran-booster-confirm-intent'] = 'warning';
					// @wordpress/ui AlertDialog.Popup has no confirmButtonClassName prop;
					// mark the rendered confirm button explicitly instead of matching its
					// footer DOM position from CSS.
					popupProps.ref = (node) => {
						const buttons = node?.querySelectorAll?.('button');
						buttons?.[buttons.length - 1]?.classList?.add?.(
							'ran-booster-button--caution'
						);
					};
				}
			}
			root = bridge.mount(
				host,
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
				),
				element
			);
		} catch {
			doc.removeEventListener('htmx:beforeCleanupElement', cleanup);
			bridge.unmount(root, false, element);
			host?.remove();
			portal?.remove();
			restoreInert();
			confirming = false;
			return false;
		}
		return true;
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
		const bridge = window.ranBoosterUiMount;
		const available = bridge?.resolve('Dialog', parts);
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
				? content || !validSections(sections, available.ui.Tabs)
				: !content) ||
			(footer && !available.component.Footer) ||
			!moved.every((node) => node.parentNode)
		) {
			return null;
		}

		active?.teardown();

		const dialog = available.component;
		const tabs = available.ui.Tabs;
		const { createElement, flushSync } = available.element;
		const listeners = new AbortController();
		const markers = moved.map(function (node) {
			const marker = doc.createComment('ran-booster-dialog');
			node.parentNode.insertBefore(marker, node);
			return { node, marker };
		});
		const { host, portal } = createPortalHost(doc, true);
		let title = options.title;
		let open = true;
		let finished = false;
		let root;
		try {
			root = bridge.mount(host, undefined, available.element);
		} catch {
			markers.forEach(({ marker }) => marker.remove());
			host.remove();
			portal.remove();
			listeners.abort();
			return null;
		}
		const normalizeTone = (value) =>
			value === 'mist' ||
			value === 'sage' ||
			value === 'amber' ||
			value === 'danger'
				? value
				: '';
		let tone = normalizeTone(options.headerTone);
		const restoreInert = inertSiblings(doc, [host, portal]);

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

			const current = doc.activeElement;
			if (current?.closest?.('.ran-booster-popover__popup')) {
				return;
			}

			const stops = tabStops();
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
				ref: bridge.slot(node),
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
			const popupClassName = [
				options.className,
				tone ? `ran-booster-transition-dialog is-tone-${tone}` : '',
			]
				.filter(Boolean)
				.join(' ');
			let headerProps = null;
			if (banner) {
				headerProps = { className: 'ran-booster-ui-dialog__banner' };
			} else if (tone) {
				headerProps = {
					className: `ran-booster-transition-dialog__header is-tone-${tone}`,
				};
			}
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
								className: popupClassName || undefined,
								size: options.size || 'medium',
								'aria-modal': 'true',
								'data-ran-booster-dialog-tone':
									tone || undefined,
								portal: createElement(dialog.Portal, {
									container: portal,
								}),
								initialFocus:
									options.initialFocus ?? defaultInitialFocus,
								finalFocus,
							},
							createElement(
								dialog.Header,
								headerProps,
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
								createElement(dialog.CloseIconButton, {
									label:
										options.closeLabel ||
										__('Close', 'ran-booster'),
								})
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
			setTone(nextTone) {
				const normalized = normalizeTone(nextTone);
				if (open && normalized !== tone) {
					tone = normalized;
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
				bridge.unmount(root, true, available.element);
				markers.forEach(function ({ node, marker }) {
					if (marker.parentNode) {
						marker.replaceWith(node);
					} else {
						node.remove();
					}
				});
				host.remove();
				portal.remove();
				restoreInert();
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

	openDialog.confirm = confirmAction;
	window.ranBoosterOpenDialog = openDialog;
})();
