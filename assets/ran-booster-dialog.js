/**
 * Shared WordPress UI Dialog, AlertDialog confirmation, and checkbox-gated consent modal host.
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
	// ranBoosterOpenDialog.confirm opens a two-button AlertDialog;
	// ranBoosterOpenDialog.consent builds a checkbox-gated confirmation
	// dialog inside a hidden host outside the triggering form so Branch and
	// Release Connect confirmations share one modal contract.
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
		const buildSvgIcon = function (name, size = 18) {
			if (typeof doc.createElementNS !== 'function') {
				return null;
			}
			const ns = 'http://www.w3.org/2000/svg';
			const filled16 = {
				repo: 'M5.45 5.154A4.25 4.25 0 0 0 9.25 7.5h1.378a2.251 2.251 0 1 1 0 1.5H9.25A5.734 5.734 0 0 1 5 7.123v3.505a2.25 2.25 0 1 1-1.5 0V5.372a2.25 2.25 0 1 1 1.95-.218ZM4.25 13.5a.75.75 0 1 0 0-1.5.75.75 0 0 0 0 1.5Zm8.5-4.5a.75.75 0 1 0 0-1.5.75.75 0 0 0 0 1.5ZM5 3.25a.75.75 0 1 0 0 .005V3.25Z',
				lock: 'M4 4a4 4 0 0 1 8 0v2h.25c.966 0 1.75.784 1.75 1.75v5.5A1.75 1.75 0 0 1 12.25 15h-8.5A1.75 1.75 0 0 1 2 13.25v-5.5C2 6.784 2.784 6 3.75 6H4Zm8.25 3.5h-8.5a.25.25 0 0 0-.25.25v5.5c0 .138.112.25.25.25h8.5a.25.25 0 0 0 .25-.25v-5.5a.25.25 0 0 0-.25-.25ZM10.5 6V4a2.5 2.5 0 1 0-5 0v2Z',
				arrow: 'M8.22 2.97a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042l2.97-2.97H3.75a.75.75 0 0 1 0-1.5h7.44L8.22 4.03a.75.75 0 0 1 0-1.06Z',
			};
			const svg = doc.createElementNS(ns, 'svg');
			const setAttrs = (el, attrs) =>
				Object.entries(attrs).forEach(([k, v]) =>
					el.setAttribute(k, v)
				);
			setAttrs(svg, {
				class: 'ran-booster-icon',
				width: String(size),
				height: String(size),
				'aria-hidden': 'true',
				focusable: 'false',
			});
			if (filled16[name]) {
				setAttrs(svg, { viewBox: '0 0 16 16', fill: 'currentColor' });
				const path = doc.createElementNS(ns, 'path');
				path.setAttribute('d', filled16[name]);
				svg.appendChild(path);
				return svg;
			}
			setAttrs(svg, {
				viewBox: '0 0 24 24',
				fill: 'none',
				stroke: 'currentColor',
				'stroke-width': '1.8',
			});
			const shapes =
				name === 'site-frame'
					? [
							[
								'rect',
								{
									x: '3',
									y: '4',
									width: '18',
									height: '16',
									rx: '2',
								},
							],
							['line', { x1: '3', y1: '9', x2: '21', y2: '9' }],
							[
								'line',
								{ x1: '9.5', y1: '9', x2: '9.5', y2: '20' },
							],
						]
					: [
							[3.5, 13.5],
							[13.5, 13.5],
							[3.5, 3.5],
							[14.5, 2.5],
						].map(([x, y]) => [
							'rect',
							{
								x: String(x),
								y: String(y),
								width: '7',
								height: '7',
								rx: '1.2',
							},
						]);
			shapes.forEach(([tag, attrs]) => {
				const shape = doc.createElementNS(ns, tag);
				setAttrs(shape, attrs);
				svg.appendChild(shape);
			});
			return svg;
		};
		if (options.transition && typeof options.transition === 'object') {
			const spec = options.transition;
			const tone =
				spec.tone === 'sage' ||
				spec.tone === 'amber' ||
				spec.tone === 'danger'
					? spec.tone
					: 'mist';
			const connectorKind = spec.connector === 'lock' ? 'lock' : 'arrow';
			const card = doc.createElement('div');
			card.className = `ran-booster-transition-card is-tone-${tone}`;
			card.setAttribute('data-ran-booster-transition-card', '');
			card.setAttribute('data-ran-booster-transition-tone', tone);
			const buildSide = function (kind, iconName, label, title, meta) {
				const side = doc.createElement('div');
				side.className = `ran-booster-transition-card__side ran-booster-transition-card__side--${kind}`;
				const header = doc.createElement('div');
				header.className = 'ran-booster-transition-card__side-head';
				const iconBox = doc.createElement('div');
				iconBox.className =
					kind === 'after'
						? 'ran-booster-transition-card__icon ran-booster-transition-card__icon--target'
						: 'ran-booster-transition-card__icon';
				iconBox.setAttribute('aria-hidden', 'true');
				const svg = buildSvgIcon(iconName, 18);
				if (svg) {
					iconBox.appendChild(svg);
				}
				const kicker = doc.createElement('div');
				kicker.className = 'ran-booster-transition-card__label';
				kicker.textContent = label || '';
				header.appendChild(iconBox);
				header.appendChild(kicker);
				side.appendChild(header);
				if (title) {
					const primaryLine = doc.createElement('div');
					primaryLine.className =
						'ran-booster-transition-card__value';
					primaryLine.textContent = title;
					side.appendChild(primaryLine);
				}
				if (meta) {
					const metaLine = doc.createElement('div');
					metaLine.className = 'ran-booster-transition-card__meta';
					metaLine.textContent = meta;
					side.appendChild(metaLine);
				}
				return side;
			};
			card.appendChild(
				buildSide(
					'current',
					spec.currentIcon || 'blocks',
					spec.currentLabel || __('Current', 'ran-booster'),
					spec.currentTitle || '',
					spec.currentMeta || ''
				)
			);
			const connector = doc.createElement('div');
			connector.className = `ran-booster-transition-card__connector ran-booster-transition-card__connector--${connectorKind}`;
			connector.setAttribute('aria-hidden', 'true');
			const connectorIcon = buildSvgIcon(connectorKind, 16);
			if (connectorIcon) {
				connector.appendChild(connectorIcon);
			}
			card.appendChild(connector);
			card.appendChild(
				buildSide(
					'after',
					spec.targetIcon || 'repo',
					spec.targetLabel || __('After', 'ran-booster'),
					spec.targetTitle || '',
					spec.targetMeta || ''
				)
			);
			body.appendChild(card);
		}
		if (options.summaryText) {
			const summary = doc.createElement('p');
			summary.textContent = options.summaryText;
			body.appendChild(summary);
		}
		(options.extraNodes || []).forEach(
			(node) => node && body.appendChild(node)
		);

		const checkboxes = (options.consents || []).map((consent) => {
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
			consentLabel.append(checkbox, consentText);
			body.appendChild(consentLabel);
			return checkbox;
		});

		const footer = doc.createElement('div');
		footer.className = 'ran-booster-switch-dialog__actions';
		const buttonBase =
			'ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button ';
		const cancelButton = doc.createElement('button');
		cancelButton.type = 'button';
		cancelButton.className = buttonBase + 'is-neutral is-outline';
		cancelButton.textContent =
			options.cancelLabel || __('Cancel', 'ran-booster');

		const confirmButton = doc.createElement('button');
		confirmButton.type = 'button';
		confirmButton.className =
			buttonBase +
			'is-brand is-solid' +
			(options.confirmTone === 'warning'
				? ' ran-booster-button--caution'
				: '');
		if (options.confirmAttribute) {
			confirmButton.setAttribute(options.confirmAttribute, '');
		}
		confirmButton.textContent =
			options.confirmLabel || __('Confirm', 'ran-booster');

		const allChecked = () =>
			checkboxes.every((box) => box.checked === true);
		const syncConfirmReady = () => {
			const ready = allChecked();
			confirmButton.disabled = !ready;
			confirmButton.setAttribute(
				'aria-disabled',
				ready ? 'false' : 'true'
			);
		};
		syncConfirmReady();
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
			headerTone: options.headerTone || '',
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
