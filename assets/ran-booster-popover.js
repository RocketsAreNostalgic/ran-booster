(function () {
	'use strict';

	// Enhance server-rendered background hints (RAN\Admin\Component\Popover)
	// into the public WordPress UI Popover. The native <details> stays in the
	// page, hidden, as the no-JavaScript fallback. Its content node moves, never
	// cloned, into the popup while it is open and back on teardown, so the text
	// is shown once. The library owns opening on click, tap, Enter and Space,
	// Escape and outside-click dismissal, focus return to the trigger, the
	// dialog role and its title, RTL and the layer above the admin chrome.

	const selector = 'details[data-ran-booster-popover]';
	const parts = ['Root', 'Trigger', 'Popup', 'Title', 'Close'];
	const mounted = new Map();
	// Hints a reader opened before enhancement, each with its toggle listener.
	const waiting = new Map();

	function components() {
		const ui = window.ranBoosterUI;
		const popover = ui?.Popover;
		const element = window.wp?.element;

		if (
			ui?.version !== '0.26.0' ||
			!popover ||
			!parts.every((part) => popover[part]) ||
			typeof element?.createElement !== 'function' ||
			typeof element.createRoot !== 'function' ||
			typeof element.flushSync !== 'function'
		) {
			return null;
		}

		return { popover, element };
	}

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
		try {
			entry.flushSync(() => entry.root.unmount());
		} catch {
			// The content still returns to the fallback below.
		}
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

	function mountIcon(source) {
		return function (node) {
			if (!node) {
				return;
			}
			if (source && typeof source.cloneNode === 'function') {
				const clone = source.cloneNode(true);
				clone.removeAttribute?.('data-ran-booster-admin-icon');
				node.replaceChildren?.(clone);
			}
		};
	}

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
					mount(details, components() || available);
				}
			};
			waiting.set(details, resume);
			details.addEventListener('toggle', resume);
			return;
		}
		const hadFocus = summary === details.ownerDocument.activeElement;

		const { popover } = available;
		const { createElement, createRoot, flushSync } = available.element;
		const host = details.ownerDocument.createElement('span');
		host.className = 'ran-booster-popover__host';
		let root;
		try {
			root = createRoot(host);
		} catch {
			return;
		}
		details.after(host);

		// React owns the slot; this script owns the content node moved into it.
		function slot(node) {
			if (node && content.parentNode !== node) {
				node.appendChild(content);
			}
		}

		const triggerIconSource = summary.querySelector?.('svg');
		const closeIconSource = findAdminIcon(details.ownerDocument, 'close');

		try {
			flushSync(() => {
				root.render(
					createElement(
						popover.Root,
						null,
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
										className:
											'ran-booster-popover__close-icon',
										'aria-hidden': 'true',
										ref: mountIcon(closeIconSource),
									})
								)
							),
							createElement('div', {
								className: 'ran-booster-popover__body',
								ref: slot,
							})
						)
					)
				);
			});
		} catch {
			try {
				root.unmount();
			} catch {
				// Nothing was rendered.
			}
			host.remove();
			return;
		}

		details.open = false;
		details.hidden = true;
		// The closed popup holds no content, so it leaves the page until opened.
		content.remove();
		mounted.set(details, { content, host, root, flushSync });
		// Hiding the focused summary would drop focus to the page.
		if (hadFocus) {
			host.querySelector('.ran-booster-popover__trigger')?.focus({
				preventScroll: true,
			});
		}
	}

	function initialize(scope) {
		[...mounted.keys(), ...waiting.keys()]
			.filter((details) => !details.isConnected)
			.forEach(teardown);

		const available = components();
		if (!available || !scope?.querySelectorAll) {
			return;
		}
		const found = Array.from(scope.querySelectorAll(selector));
		if (scope.matches?.(selector)) {
			found.unshift(scope);
		}
		found.forEach((details) => mount(details, available));
	}

	function teardownWithin(scope) {
		[...mounted.keys(), ...waiting.keys()]
			.filter((details) => scope?.contains?.(details))
			.forEach(teardown);
	}

	// Restore the fallback before htmx removes or snapshots a region, so its
	// content goes with it and a restored page enhances again.
	document.addEventListener('htmx:beforeCleanupElement', (event) =>
		teardownWithin(event.detail?.elt)
	);
	document.addEventListener('htmx:beforeHistorySave', () => {
		teardownWithin(document.body);
		queueMicrotask(() => initialize(document));
	});
	document.addEventListener('htmx:load', (event) =>
		initialize(event.detail?.elt || event.target)
	);
	document.addEventListener('htmx:historyRestore', () =>
		initialize(document)
	);
	window.addEventListener('load', () => initialize(document));
	window.wp.domReady(() => initialize(document));
})();
