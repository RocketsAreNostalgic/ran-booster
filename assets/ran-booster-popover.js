(function () {
	'use strict';

	// Enhance server-rendered background hints (RAN\Admin\Component\Popover)
	// into the public WordPress UI Popover. The native <details> stays in the
	// page, hidden, as the no-JavaScript fallback. Its content node moves, never
	// cloned, into the popup while it is open and back on teardown, so the text
	// is shown once. The library owns opening on click, tap, Enter and Space,
	// outside-click dismissal, focus return to the trigger, the dialog role and
	// its title, RTL and the layer above the admin chrome. When opened from an
	// active Dialog portal (.ran-booster-ui-dialog-portal), the overlay slot is
	// un-inerted while open and Escape is handled first so dismissing the hint
	// leaves the Dialog open.

	const bridge = window.ranBoosterUiMount;
	if (!bridge) {
		return;
	}
	const selector = 'details[data-ran-booster-popover]';
	const parts = ['Root', 'Trigger', 'Popup', 'Title', 'Close'];
	const mounted = new Map();
	// Hints a reader opened before enhancement, each with its toggle listener.
	const waiting = new Map();

	const resolvePopover = () => bridge.resolve('Popover', parts, true);

	function stopWaiting(details) {
		const resume = waiting.get(details);
		if (resume) {
			waiting.delete(details);
			details.removeEventListener('toggle', resume);
		}
	}

	function teardown(details) {
		stopWaiting(details);
		const entry = mounted.get(details);
		if (!entry) {
			return;
		}
		mounted.delete(details);
		const focused = entry.host.contains(
			details.ownerDocument.activeElement
		);
		bridge.unmount(entry.root, true, entry.element);
		details.append(entry.content);
		entry.host.remove();
		details.hidden = false;
		if (focused) {
			details
				.querySelector(':scope > summary')
				?.focus({ preventScroll: true });
		}
	}

	function findAdminIcon(doc, name) {
		return (
			doc
				?.getElementById?.('ran-booster-admin-icons')
				?.content?.querySelector?.(
					`[data-ran-booster-admin-icon="${name}"]`
				) || null
		);
	}

	const mountIcon = (source) => (node) => {
		if (node && typeof source?.cloneNode === 'function') {
			const clone = source.cloneNode(true);
			clone.removeAttribute?.('data-ran-booster-admin-icon');
			node.replaceChildren?.(clone);
		}
	};

	function mount(details, available) {
		const summary = details.querySelector(':scope > summary');
		const content = details.querySelector(
			':scope > [data-ran-booster-popover-content]'
		);
		const label = summary?.textContent.trim();
		const closeLabel = details.getAttribute(
			'data-ran-booster-popover-close-label'
		);

		if (
			mounted.has(details) ||
			waiting.has(details) ||
			!details.isConnected ||
			!content ||
			!label ||
			!closeLabel
		) {
			return;
		}

		// The script can arrive after a reader has opened the native hint. Leave
		// it open and enhance once they close it.
		if (details.open) {
			const resume = () => {
				if (!details.open) {
					stopWaiting(details);
					mount(details, resolvePopover() || available);
				}
			};
			waiting.set(details, resume);
			details.addEventListener('toggle', resume);
			return;
		}
		const hadFocus = summary === details.ownerDocument.activeElement;

		const { component: popover, element, useState, useEffect } = available;
		const { createElement } = element;
		const host = details.ownerDocument.createElement('span');
		host.className = 'ran-booster-popover__host';
		details.after(host);

		const triggerIconSource = summary.querySelector?.('svg');
		const closeIconSource = findAdminIcon(details.ownerDocument, 'close');
		const inDialog = () =>
			Boolean(host.closest?.('.ran-booster-ui-dialog-portal'));
		let uninertedCompatSlot = null;

		function restoreCompatSlotInert() {
			if (!uninertedCompatSlot) {
				return;
			}
			const compatSlot = uninertedCompatSlot;
			uninertedCompatSlot = null;
			if (compatSlot.isConnected && inDialog()) {
				compatSlot.setAttribute('inert', '');
			}
		}

		function ManagedPopover() {
			const [open, setOpen] = useState(false);

			function handleOpenChange(nextOpen) {
				if (nextOpen && inDialog()) {
					const compatSlot = details.ownerDocument.querySelector?.(
						'[data-wp-compat-overlay-slot][inert]'
					);
					if (compatSlot) {
						compatSlot.removeAttribute('inert');
						uninertedCompatSlot = compatSlot;
					}
				} else if (!nextOpen) {
					restoreCompatSlotInert();
				}
				setOpen(nextOpen);
			}

			useEffect(() => {
				if (!open || !inDialog()) {
					return undefined;
				}
				const doc = details.ownerDocument;
				const form = host.closest?.('form');
				const close = () => handleOpenChange(false);
				const handleEscape = (event) => {
					if (
						event.key !== 'Escape' ||
						event.isComposing ||
						event.defaultPrevented
					) {
						return;
					}
					event.preventDefault();
					event.stopImmediatePropagation();
					close();
					host.querySelector('.ran-booster-popover__trigger')?.focus({
						preventScroll: true,
					});
				};
				doc.addEventListener('keydown', handleEscape, true);
				form?.addEventListener('reset', close);
				return () => {
					doc.removeEventListener('keydown', handleEscape, true);
					form?.removeEventListener?.('reset', close);
					restoreCompatSlotInert();
				};
			}, [open]);

			return createElement(
				popover.Root,
				{ open, onOpenChange: handleOpenChange },
				createElement(
					popover.Trigger,
					{
						type: 'button',
						className: 'ran-booster-popover__trigger',
					},
					createElement('span', {
						className: 'ran-booster-popover__icon-slot',
						'aria-hidden': 'true',
						ref: mountIcon(triggerIconSource),
					}),
					createElement(
						'span',
						{ className: 'screen-reader-text' },
						label
					)
				),
				createElement(
					popover.Popup,
					{ className: 'ran-booster-popover__popup' },
					createElement(
						'div',
						{ className: 'ran-booster-popover__header' },
						createElement(
							popover.Title,
							{ className: 'ran-booster-popover__title' },
							label
						),
						createElement(
							popover.Close,
							{
								type: 'button',
								className: 'ran-booster-popover__close',
								'aria-label': closeLabel,
							},
							createElement('span', {
								className: 'ran-booster-popover__close-icon',
								'aria-hidden': 'true',
								ref: mountIcon(closeIconSource),
							})
						)
					),
					createElement('div', {
						className: 'ran-booster-popover__body',
						ref: bridge.slot(content),
					})
				)
			);
		}

		let root;
		try {
			root = bridge.mount(host, createElement(ManagedPopover), element);
		} catch {
			host.remove();
			return;
		}

		details.open = false;
		details.hidden = true;
		// The closed popup holds no content, so it leaves the page until opened.
		content.remove();
		mounted.set(details, { content, host, root, element });
		// Hiding the focused summary would drop focus to the page.
		if (hadFocus) {
			host.querySelector('.ran-booster-popover__trigger')?.focus({
				preventScroll: true,
			});
		}
	}

	const tracked = () => [...mounted.keys(), ...waiting.keys()];

	function initialize(scope) {
		tracked()
			.filter((details) => !details.isConnected)
			.forEach(teardown);
		const available = resolvePopover();
		if (available) {
			bridge
				.match(scope, selector)
				.forEach((details) => mount(details, available));
		}
	}

	function teardownWithin(scope) {
		tracked()
			.filter((details) => scope?.contains?.(details))
			.forEach(teardown);
	}

	// Restore the fallback before htmx removes or snapshots a region, so its
	// content goes with it and a restored page enhances again.
	const onDoc = (ev, fn) => document.addEventListener(ev, fn);
	onDoc('htmx:beforeCleanupElement', (e) => teardownWithin(e.detail?.elt));
	onDoc('htmx:beforeHistorySave', () => {
		teardownWithin(document.body);
		queueMicrotask(() => initialize(document));
	});
	['htmx:load', 'htmx:afterProcessNode'].forEach((ev) =>
		onDoc(ev, (e) => initialize(e.detail?.elt || e.target))
	);
	['htmx:historyRestore', 'ran-booster:ui-ready'].forEach((ev) =>
		onDoc(ev, () => initialize(document))
	);
	window.addEventListener('load', () => initialize(document));
	window.wp.domReady(() => initialize(document));
})();
