/* global htmx */
// Core Booster admin shell behaviors: sticky header offset (`--ran-booster-shell-offset`),
// documentation deep links, declarative Activity pagination focus/announcements, provider
// repository filters, receiver setup, and HTMX hardening (`allowEval`/`allowScriptTags` disabled).
// Syncs offset across `resize` and HTMX swap/settle events.
(function () {
	'use strict';

	if (typeof htmx !== 'undefined' && htmx?.config) {
		htmx.config.allowEval = false;
		htmx.config.allowScriptTags = false;
	}

	window.wp.domReady(function () {
		initShellOffset();
		initDocumentationDeepLinks();
		initTroubleshootingCredentialChoices();
		initProviderRepositoryFilter();
		initActivityLoadOlder();
		initAutoSubmitSelects();
		initReceiverSetup();
	});

	// Publish where the sticky Admin Shell ends, however its rows wrap, so
	// sticky sidebars and focused or targeted elements stop below it. In
	// short windows the shell stops sticking, but WordPress keeps its admin
	// bar fixed above 600px wide, so content must still clear the bar.
	function initShellOffset() {
		if (
			typeof window === 'undefined' ||
			typeof document.querySelector !== 'function' ||
			typeof document.documentElement?.style?.setProperty !==
				'function' ||
			typeof window.getComputedStyle !== 'function' ||
			document.ranBoosterShellOffsetBound
		) {
			return;
		}
		document.ranBoosterShellOffsetBound = true;
		let published = '';
		let shell = null;
		let observer = null;
		const fixedBarBottom = function () {
			const bar = document.getElementById?.('wpadminbar');
			return bar && window.getComputedStyle(bar).position === 'fixed'
				? bar.getBoundingClientRect().bottom
				: 0;
		};
		function syncShell() {
			const candidate = document.querySelector('.ran-admin-shell');
			const nextShell =
				candidate && candidate.isConnected !== false ? candidate : null;
			if (nextShell === shell) {
				return;
			}
			if (observer && shell) {
				if (typeof observer.unobserve === 'function') {
					observer.unobserve(shell);
				} else {
					observer.disconnect?.();
				}
			}
			shell = nextShell;
			if (shell && typeof window.ResizeObserver === 'function') {
				if (!observer) {
					observer = new window.ResizeObserver(publish);
				}
				observer.observe(shell, {
					box: 'border-box',
				});
			}
		}
		function publish() {
			syncShell();
			const style = shell ? window.getComputedStyle(shell) : null;
			const offset =
				style?.position === 'sticky'
					? (parseFloat(style.top) || 0) +
						shell.getBoundingClientRect().height
					: fixedBarBottom();
			const value = Math.ceil(offset) + 'px';
			if (value !== published) {
				published = value;
				document.documentElement.style.setProperty(
					'--ran-booster-shell-offset',
					value
				);
			}
		}
		publish();
		// The shell's sticky top changes at the admin bar breakpoints, and
		// HTMX swaps replace the header inside #wpbody-content.
		window.addEventListener?.('resize', publish);
		document.addEventListener?.('htmx:afterSwap', publish);
		document.addEventListener?.('htmx:afterSettle', publish);
	}

	// The webhook receiver card: Automated/Manual setup. Without JavaScript
	// both panels stay visible and the GET form still works. With the overlay
	// runtime, the panels move, never cloned, into public WordPress UI Tabs,
	// which own the tab roles, selection, arrow-key/Home/End movement and the
	// sliding indicator. They move back before htmx removes the region, and
	// a page whose runtime never arrives shows both panels.
	function initReceiverTabs() {
		const bridge = window.ranBoosterUiMount;
		const selector = '[data-ran-booster-receiver-tabs]';
		const parts = ['Root', 'List', 'Tab', 'Panel'];
		const mounted = new Map();

		function panelsOf(container) {
			return Array.from(
				container.querySelectorAll(
					':scope > [data-ran-booster-receiver-panel]'
				)
			);
		}

		function reveal(container) {
			panelsOf(container).forEach((panel) =>
				panel.classList.remove('hide-if-js')
			);
		}

		if (!bridge) {
			if (document.readyState === 'complete') {
				document.querySelectorAll?.(selector)?.forEach(reveal);
			}
			return;
		}

		// Moving a node drops focus to the page; hand it back to the control.
		function refocus(element) {
			if (
				element?.isConnected &&
				element.ownerDocument.activeElement !== element
			) {
				element.focus({ preventScroll: true });
			}
		}

		function focusWithin(node) {
			const active = node.ownerDocument.activeElement;
			return active && active !== node && node.contains(active)
				? active
				: null;
		}

		function teardown(container) {
			const entry = mounted.get(container);
			if (!entry) {
				return;
			}
			mounted.delete(container);
			const focused = focusWithin(entry.host);
			entry.panels.forEach((panel) => {
				container.appendChild(panel);
				if (panel.contains(focused)) {
					panel.hidden = false;
				}
			});
			bridge.unmount(entry.root, true, entry.element);
			entry.hidden.forEach((panel) => {
				if (!panel.contains(focused)) {
					panel.classList.add('hide-if-js');
				}
			});
			entry.host.remove();
			container.hidden = false;
			refocus(focused);
		}

		function mount(container, available) {
			const label = container.getAttribute(
				'data-ran-booster-receiver-tabs-label'
			);
			const panels = panelsOf(container);
			const entries = panels.map((panel) => [
				panel.getAttribute('data-ran-booster-receiver-panel'),
				panel.getAttribute('data-ran-booster-receiver-panel-label'),
			]);
			if (
				!label ||
				panels.length < 2 ||
				entries.some(([value, text]) => !value || !text)
			) {
				return false;
			}
			const { component: tabs, element } = available;
			const h = element.createElement;
			const host = container.ownerDocument.createElement('div');
			host.className = 'ran-booster-provider-receiver__tabs-host';
			// A control focused before enhancement keeps focus, and its panel
			// opens selected so it stays visible.
			const focused = focusWithin(container);
			const selected = Math.max(
				0,
				panels.findIndex((panel) => panel.contains(focused))
			);
			container.before(host);
			let root;
			try {
				root = bridge.mount(
					host,
					h(
						tabs.Root,
						{ defaultValue: entries[selected][0] },
						h(
							tabs.List,
							{
								className:
									'ran-booster-provider-receiver__tablist',
								variant: 'minimal',
								activateOnFocus: true,
								'aria-label': label,
							},
							entries.map(([value, text]) =>
								h(tabs.Tab, { key: value, value }, text)
							)
						),
						entries.map(([value], index) =>
							h(
								tabs.Panel,
								{ key: value, value, keepMounted: true },
								h('div', { ref: bridge.slot(panels[index]) })
							)
						)
					),
					element
				);
			} catch {
				panels.forEach((panel) => {
					container.appendChild(panel);
					if (panel.contains(focused)) {
						panel.classList.remove('hide-if-js');
						panel.hidden = false;
					}
				});
				host.remove();
				refocus(focused);
				return false;
			}
			const hidden = panels.filter((panel) =>
				panel.classList.contains('hide-if-js')
			);
			hidden.forEach((panel) => panel.classList.remove('hide-if-js'));
			container.hidden = true;
			mounted.set(container, { host, root, panels, hidden, element });
			refocus(focused);
			return true;
		}

		function initialize(scope) {
			[...mounted.keys()]
				.filter((container) => !container.isConnected)
				.forEach(teardown);
			const available = bridge.resolve('Tabs', parts);
			const settled = document.readyState === 'complete';
			bridge
				.match(scope, selector)
				.filter(
					(container) =>
						container.isConnected && !mounted.has(container)
				)
				.forEach((container) => {
					const done = available && mount(container, available);
					if (!done && settled) {
						reveal(container);
					}
				});
		}

		function teardownWithin(scope) {
			[...mounted.keys()]
				.filter((container) => scope?.contains?.(container))
				.forEach(teardown);
		}

		// Teardown before HTMX replaces or cleans up this card.
		const onDoc = (ev, fn) => document.addEventListener?.(ev, fn);
		onDoc('htmx:beforeCleanupElement', (e) =>
			teardownWithin(e.detail?.elt)
		);
		onDoc('htmx:load', (e) => initialize(e.detail?.elt || e.target));
		onDoc('ran-booster:ui-ready', () => initialize(document));
		window.addEventListener?.('load', () => initialize(document));
		initialize(document);
	}

	function syncReceiverSubmit(select) {
		const form = select.form;
		const button = form?.querySelector(
			'[data-ran-booster-receiver-submit]'
		);
		if (!button) {
			return;
		}
		button.disabled = !select.value;
	}

	function initReceiverSetup() {
		document
			.querySelectorAll('[data-ran-booster-receiver-repository]')
			.forEach(syncReceiverSubmit);
		if (document.ranBoosterReceiverBound) {
			return;
		}
		document.ranBoosterReceiverBound = true;
		initReceiverTabs();
		document.addEventListener?.('change', function (event) {
			const select = event.target?.closest?.(
				'[data-ran-booster-receiver-repository]'
			);
			if (select) {
				syncReceiverSubmit(select);
			}
		});
		document.addEventListener?.('htmx:afterSwap', function () {
			document
				.querySelectorAll('[data-ran-booster-receiver-repository]')
				.forEach(syncReceiverSubmit);
		});
	}

	// Selects that carry the marker submit their form on change. Without
	// JavaScript the form's own Apply button remains the native fallback.
	function initAutoSubmitSelects() {
		document.addEventListener?.('change', function (event) {
			const select = event.target?.closest?.(
				'select[data-ran-booster-auto-submit]'
			);
			if (select?.form) {
				select.form.requestSubmit();
			}
		});
	}

	function isLoginResponse(markup, responseUrl) {
		let login =
			markup.includes('id="loginform"') ||
			markup.includes("id='loginform'");
		if (!login && responseUrl) {
			try {
				login = new URL(responseUrl).pathname.endsWith('/wp-login.php');
			} catch {}
		}
		return login;
	}

	function isFullHtmlDocument(markup) {
		return (
			/^\s*<(?:!doctype|html)\b/i.test(markup) || /<body\b/i.test(markup)
		);
	}

	// Declarative HTMX Activity "Load older" lifecycle: busy/progress state,
	// login/fragment veto, rate-limit upgrade, accessible announcement, and
	// focus retention on the first newly appended row or exhausted notice.
	function initActivityLoadOlder() {
		if (document.ranBoosterActivityLoadOlderBound) {
			return;
		}
		document.ranBoosterActivityLoadOlderBound = true;

		const TARGET_ID = 'ran-booster-activity-load-older-wrap';
		const isTarget = (event) => event.detail?.target?.id === TARGET_ID;
		const isPrimarySwap = (event) =>
			isTarget(event) &&
			(!event.target ||
				event.target === document ||
				event.target.id === TARGET_ID);
		const els = () => {
			const root = document.querySelector?.(
				'[data-ran-booster-activity]'
			);
			return {
				root,
				list: root?.querySelector?.('[data-ran-booster-activity-list]'),
				progress: root?.querySelector?.(
					'[data-ran-booster-activity-progress]'
				),
				error: root?.querySelector?.(
					'[data-ran-booster-activity-error]'
				),
				announcement: root?.querySelector?.(
					'[data-ran-booster-activity-announcement]'
				),
			};
		};

		let previousLastRow = null;
		let pendingFocusRow = null;
		let restoreFocus = false;

		function setBusy(isBusy) {
			const { root, progress, error, announcement } = els();
			root?.setAttribute?.('aria-busy', isBusy ? 'true' : 'false');
			if (progress) {
				const wasHidden = progress.hidden;
				progress.hidden = !isBusy;
				if (isBusy && wasHidden) {
					window.ranBoosterAnnounce?.(
						progress.textContent,
						'polite',
						progress
					);
				}
			}
			if (isBusy && error) {
				error.hidden = true;
			}
			if (isBusy && announcement) {
				announcement.textContent = '';
			}
		}

		function showError() {
			setBusy(false);
			restoreFocus = false;
			pendingFocusRow = null;
			const { error } = els();
			if (error) {
				error.hidden = false;
				window.ranBoosterAnnounce?.(
					error.textContent,
					'assertive',
					error
				);
				error.focus?.({ preventScroll: true });
				error.scrollIntoView?.({ block: 'nearest' });
			}
		}

		function focusLoadedTarget(root, firstNewRow) {
			const exhausted = root?.querySelector?.(
				'[data-ran-booster-activity-exhausted]'
			);
			const target =
				exhausted ||
				firstNewRow?.querySelector?.(
					'a[href], button, [role="button"], summary'
				) ||
				root?.querySelector?.('[data-ran-booster-activity-load-older]');
			target?.focus?.({ preventScroll: true });
		}

		function findFirstNewRow(list) {
			if (!list) {
				return null;
			}
			if (previousLastRow && previousLastRow.isConnected !== false) {
				let cursor = previousLastRow.nextElementSibling;
				while (cursor) {
					if (
						cursor.hasAttribute?.('data-ran-booster-activity-row')
					) {
						return cursor;
					}
					cursor = cursor.nextElementSibling;
				}
			}
			return null;
		}

		const ownerDoc = (node) => node?.ownerDocument || document;

		// Vendored HTMX only exempts modified clicks on hx-boost, not explicit hx-get links.
		document.addEventListener?.(
			'click',
			(event) => {
				if (
					(event.metaKey ||
						event.ctrlKey ||
						event.shiftKey ||
						event.altKey ||
						(event.button ?? 0) !== 0) &&
					event.target?.closest?.(
						'[data-ran-booster-activity-load-older]'
					)
				) {
					event.stopPropagation?.();
				}
			},
			true
		);

		document.addEventListener?.('htmx:beforeRequest', (event) => {
			if (!isTarget(event)) {
				return;
			}
			const { list } = els();
			const rows = Array.from(
				list?.querySelectorAll?.('[data-ran-booster-activity-row]') ||
					[]
			);
			previousLastRow = rows.length ? rows[rows.length - 1] : null;
			pendingFocusRow = null;
			const wrap = event.detail.target;
			const active = ownerDoc(wrap).activeElement;
			const requestElt =
				event.detail.requestConfig?.elt || event.detail.elt;
			restoreFocus = Boolean(
				active &&
				(active === requestElt ||
					active === wrap ||
					wrap?.contains?.(active))
			);
			setBusy(true);
		});

		function hasMovedFocusAway(wrap) {
			const doc = ownerDoc(wrap);
			const active = doc.activeElement;
			return Boolean(
				active &&
				active !== doc.body &&
				active !== wrap &&
				!wrap?.contains?.(active)
			);
		}

		function guardSwap(event) {
			const detail = event.detail;
			const status = detail?.xhr?.status ?? 200;
			if (
				!detail?.shouldSwap ||
				!isTarget(event) ||
				status < 200 ||
				status >= 300
			) {
				return;
			}
			const markup = String(detail.serverResponse ?? '');
			if (isLoginResponse(markup, detail.xhr?.responseURL)) {
				detail.shouldSwap = false;
				event.preventDefault?.();
				setBusy(false);
				const href = (
					detail.requestConfig?.elt || detail.elt
				)?.getAttribute?.('href');
				window.location.assign(href || window.location.href);
				return;
			}
			if (isFullHtmlDocument(markup) || !markup.includes(TARGET_ID)) {
				detail.shouldSwap = false;
				event.preventDefault?.();
				showError();
				return;
			}
			if (restoreFocus && hasMovedFocusAway(detail.target)) {
				restoreFocus = false;
			}
		}

		document.addEventListener?.('htmx:beforeSwap', guardSwap, true);

		document.addEventListener?.('htmx:afterSwap', (event) => {
			if (!isPrimarySwap(event)) {
				return;
			}
			setBusy(false);
			const { root, list, announcement } = els();
			const firstNewRow = findFirstNewRow(list);
			previousLastRow = null;
			pendingFocusRow = firstNewRow;
			if (list) {
				window.ranBoosterRateLimit?.upgrade?.(list);
			}
			const exhausted = Boolean(
				root?.querySelector?.('[data-ran-booster-activity-exhausted]')
			);
			const { __ } = window.wp?.i18n || { __: (text) => text };
			if (announcement) {
				let message = '';
				if (exhausted) {
					message = __(
						'No older activity is available.',
						'ran-booster'
					);
				} else if (firstNewRow) {
					message = __('Older activity loaded.', 'ran-booster');
				}
				announcement.textContent = message;
			}
			if (restoreFocus) {
				focusLoadedTarget(root, firstNewRow);
			}
		});

		document.addEventListener?.('htmx:afterSettle', (event) => {
			if (!isPrimarySwap(event)) {
				return;
			}
			if (restoreFocus) {
				const { root } = els();
				const doc = ownerDoc(root);
				const active = doc.activeElement;
				const dropped =
					!active ||
					active === doc.body ||
					active.isConnected === false;
				if (dropped) {
					focusLoadedTarget(root, pendingFocusRow);
				}
			}
			restoreFocus = false;
			pendingFocusRow = null;
		});

		document.addEventListener?.('htmx:sendAbort', (event) => {
			if (!isTarget(event)) {
				return;
			}
			setBusy(false);
			previousLastRow = null;
			pendingFocusRow = null;
			restoreFocus = false;
		});

		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:swapError',
			'htmx:targetError',
			'htmx:timeout',
		].forEach((eventName) => {
			document.addEventListener?.(eventName, (event) => {
				if (isTarget(event)) {
					showError();
				}
			});
		});
	}

	function initDocumentationDeepLinks() {
		const root = document.querySelector('.ran-booster-documentation');
		if (!root) {
			return;
		}
		if (root.dataset.ranBoosterDocumentationDeepLinksBound === 'true') {
			return;
		}
		if (root.hasAttribute?.('data-ran-booster-ui-documentation')) {
			root.querySelectorAll(
				'details[data-ran-booster-documentation-section][id]'
			).forEach(function (details) {
				const summary = details.querySelector(':scope > summary');
				const body = details.querySelector(
					':scope > .ran-booster-documentation__content'
				);
				if (!summary || !body) {
					return;
				}
				const wrapper = root.ownerDocument.createElement('div');
				wrapper.className = 'ran-booster-documentation__section';
				wrapper.id = details.id;
				wrapper.setAttribute('tabindex', '-1');
				wrapper.setAttribute(
					'data-ran-booster-ui-disclosure',
					'documentation'
				);
				wrapper.setAttribute(
					'data-ran-booster-ui-disclosure-density',
					'compact'
				);
				details.setAttribute(
					'data-ran-booster-ui-disclosure-fallback',
					''
				);
				body.setAttribute('data-ran-booster-ui-disclosure-content', '');
				details.removeAttribute('id');
				details.removeAttribute('tabindex');
				details.parentNode.insertBefore(wrapper, details);
				wrapper.appendChild(details);
			});
			documentationState(root);
		}
		const sections = Array.from(
			root.querySelectorAll('.ran-booster-documentation__section[id]')
		);
		if (!sections.length) {
			return;
		}
		const links = Array.from(
			root.querySelectorAll(
				'.ran-booster-documentation__index a[href^="#"]'
			)
		);
		root.dataset.ranBoosterDocumentationDeepLinksBound = 'true';

		let hashActivationSeq = 0;

		function shellObstructionBottom() {
			const shell = document.querySelector?.('.ran-admin-shell');
			const bottom = shell?.getBoundingClientRect?.()?.bottom;
			const shellBottom =
				typeof bottom === 'number' && bottom > 0 ? bottom : 0;
			const rootEl = document.documentElement;
			const rawOffset =
				rootEl?.style?.getPropertyValue?.(
					'--ran-booster-shell-offset'
				) ||
				window
					.getComputedStyle?.(rootEl)
					?.getPropertyValue?.('--ran-booster-shell-offset') ||
				'';
			const parsedOffset = parseFloat(rawOffset);
			return Math.max(
				shellBottom,
				Number.isFinite(parsedOffset) && parsedOffset > 0
					? parsedOffset
					: 0
			);
		}

		function scrollHashTarget(target, top, topBoundary) {
			if (typeof window.scrollTo === 'function') {
				const desiredTop = Math.max(
					0,
					(window.scrollY || 0) + top - topBoundary - 16
				);
				try {
					window.scrollTo({ top: desiredTop, behavior: 'instant' });
				} catch {
					window.scrollTo(0, desiredTop);
				}
				return;
			}
			if (typeof target.scrollIntoView === 'function') {
				try {
					target.scrollIntoView({
						block: 'start',
						behavior: 'instant',
					});
				} catch {
					target.scrollIntoView({ block: 'start' });
				}
			}
		}

		function ensureHashTargetVisible(target, seq) {
			if (!target) {
				return;
			}
			const align = function () {
				if (
					seq !== hashActivationSeq ||
					target.isConnected === false ||
					typeof target.getBoundingClientRect !== 'function'
				) {
					return;
				}
				const rect = target.getBoundingClientRect();
				if (typeof rect?.top !== 'number') {
					return;
				}
				const topBoundary = shellObstructionBottom();
				const viewportHeight =
					window.innerHeight ||
					document.documentElement?.clientHeight ||
					0;
				const needsScroll =
					rect.top < topBoundary ||
					(viewportHeight > 0 && rect.top >= viewportHeight - 16);
				if (needsScroll) {
					scrollHashTarget(target, rect.top, topBoundary);
				}
				target.focus?.({ preventScroll: true });
			};
			if (typeof window.requestAnimationFrame === 'function') {
				window.requestAnimationFrame(align);
			} else {
				align();
			}
		}

		function activateHash(hash, useFirstSection) {
			const match = openDetailsForHash(root, hash);
			if (match) {
				const seq = ++hashActivationSeq;
				setDocumentationActiveLink(root, links, match.section);
				match.target?.focus?.({ preventScroll: true });
				ensureHashTargetVisible(match.target, seq);
				return match.section;
			}
			if (useFirstSection) {
				setDocumentationActiveLink(root, links, sections[0]);
			}
			return null;
		}

		const syncHash = () => activateHash(window.location.hash, false);
		const initialHashSection = activateHash(window.location.hash, true);
		window.addEventListener('popstate', syncHash);
		window.addEventListener('hashchange', syncHash);
		links.forEach((link) =>
			link.addEventListener('click', () =>
				activateHash(link.getAttribute('href') || '', false)
			)
		);
		initDocumentationSectionTracking(
			root,
			links,
			sections,
			Boolean(initialHashSection)
		);
		initDocumentationPrintDetails(root);
		// Opening one article collapses another, and a taller one above shifts
		// the page. Before the next paint, bring a heading that ended up under
		// the fixed headers back to the top; a heading still in view stays put.
		root.addEventListener(
			'click',
			function (event) {
				// The mounted toggle in an article header, or the native summary when
				// the runtime is absent. A button inside an article body never matches.
				const trigger = event.target.closest?.(
					'.ran-booster-ui-disclosure__header > [role="button"][aria-expanded="false"], details.ran-booster-documentation__section:not([open]) > summary'
				);
				const section = trigger?.closest(
					'.ran-booster-documentation__section'
				);
				if (!section) {
					return;
				}
				window.requestAnimationFrame(function () {
					const shell = document.querySelector('.ran-admin-shell');
					// A short viewport un-sticks the shell, so its bottom can be negative.
					const line = Math.max(
						0,
						shell ? shell.getBoundingClientRect().bottom : 0
					);
					if (section.getBoundingClientRect().top < line) {
						try {
							section.scrollIntoView({
								block: 'start',
								behavior: 'instant',
							});
						} catch {
							// A browser without the instant behaviour rejects the option.
							section.scrollIntoView({ block: 'start' });
						}
					}
				});
			},
			true
		);
	}

	document.addEventListener?.(
		'htmx:beforeSwap',
		(event) => {
			const detail = event.detail;
			const targetId = 'ran-booster-troubleshooting-diagnostics-region';
			if (!detail?.shouldSwap || detail.target?.id !== targetId) {
				return;
			}
			const requestElement = detail.requestConfig?.elt || detail.elt;
			const diagnosticsForm = requestElement?.closest?.(
				'form[data-ran-booster-enhanced-mutation]'
			);
			if (!diagnosticsForm) {
				return;
			}
			const status = detail.xhr?.status ?? 200;
			if (status < 200 || status >= 300) {
				return;
			}
			const markup = String(detail.serverResponse ?? '');
			if (isLoginResponse(markup, detail.xhr?.responseURL)) {
				detail.shouldSwap = false;
				event.preventDefault?.();
				const page = new URL(window.location.href);
				page.hash = '';
				window.location.assign(page.href);
				return;
			}
			if (
				isFullHtmlDocument(markup) ||
				(!markup.includes(`id="${targetId}"`) &&
					!markup.includes(`id='${targetId}'`))
			) {
				detail.shouldSwap = false;
				event.preventDefault?.();
				if (typeof htmx !== 'undefined') {
					htmx.trigger?.(diagnosticsForm, 'htmx:swapError', detail);
				}
			}
		},
		true
	);

	['htmx:afterSwap', 'htmx:afterSettle'].forEach((ev) => {
		document.addEventListener?.(ev, (event) => {
			if (
				event.detail?.target?.id !==
				'ran-booster-troubleshooting-diagnostics-region'
			) {
				return;
			}
			const region = document.querySelector(
				'#ran-booster-troubleshooting-diagnostics-region'
			);
			if (!region) {
				return;
			}
			const swapped = ev === 'htmx:afterSwap';
			if (swapped) {
				initTroubleshootingCredentialChoices(region);
			}
			focusTroubleshootingValidationError(region, swapped);
		});
	});

	function revealTroubleshootingDisclosure(control) {
		const host =
			control.closest?.('[data-ran-booster-ui-disclosure]') ||
			control.closest?.('details');
		if (host && window.ranBoosterDisclosure?.setOpen?.(host, true)) {
			return;
		}
		const disclosure = control.closest?.('details');
		if (disclosure && !disclosure.open) {
			disclosure.open = true;
		}
	}

	function focusTroubleshootingValidationError(region, announce) {
		const invalid = region.querySelector?.(
			'#ran-booster-troubleshooting-provider[aria-invalid="true"]'
		);
		if (!invalid) {
			return;
		}
		revealTroubleshootingDisclosure(invalid);
		const doc = invalid.ownerDocument || document;
		const active = doc?.activeElement || null;
		const canClaimFocus =
			!active ||
			active === doc.body ||
			region.contains?.(active) ||
			active.isConnected === false;
		if (canClaimFocus && active !== invalid) {
			invalid.focus?.({ preventScroll: true });
			invalid.scrollIntoView?.({ block: 'nearest' });
		}
		if (!announce) {
			return;
		}
		const errorEl = region.querySelector?.(
			'#ran-booster-troubleshooting-provider-error'
		);
		const message = errorEl?.textContent?.trim() || '';
		if (message) {
			window.ranBoosterAnnounce?.(message, 'assertive', errorEl);
		}
	}

	function initTroubleshootingCredentialChoices(root = document) {
		const form = root.querySelector('.ran-booster-troubleshooting__form');
		if (!form) {
			return;
		}

		const provider = form.querySelector(
			'.ran-booster-troubleshooting__provider'
		);
		const credential = form.querySelector(
			'.ran-booster-troubleshooting__credential'
		);
		if (
			!provider ||
			!credential ||
			form.dataset.ranBoosterCredentialChoicesBound === 'true'
		) {
			return;
		}
		form.dataset.ranBoosterCredentialChoicesBound = 'true';

		function updateCredentialChoices() {
			credential
				.querySelectorAll(
					'optgroup[data-provider], option[data-provider]'
				)
				.forEach(function (choice) {
					const available =
						provider.value === '' ||
						choice.dataset.provider === provider.value;
					choice.disabled = !available;
					choice.hidden = !available;
				});

			const selected = credential.options[credential.selectedIndex];
			if (selected && selected.disabled) {
				credential.value = '';
			}
		}

		provider.addEventListener('change', updateCredentialChoices);
		updateCredentialChoices();
	}

	function initProviderRepositoryFilter(root = document) {
		const input = root.querySelector(
			'[data-ran-booster-provider-repository-filter]'
		);
		const count = root.querySelector(
			'[data-ran-booster-provider-repository-count]'
		);
		const rows = Array.from(
			root.querySelectorAll('[data-ran-booster-provider-repository]')
		);

		if (
			!input ||
			!count ||
			!rows.length ||
			input.dataset.ranBoosterRepositoryFilterBound === 'true'
		) {
			return;
		}
		input.dataset.ranBoosterRepositoryFilterBound = 'true';

		function update() {
			const query = input.value.trim().toLowerCase();
			let visible = 0;

			rows.forEach(function (row) {
				const matches = (
					row.getAttribute('data-repository-search') || ''
				).includes(query);
				row.hidden = !matches;
				if (matches) {
					visible += 1;
				}
			});

			count.textContent = wp.i18n.sprintf(
				/* translators: %d is the number of repositories shown. */
				wp.i18n._nx(
					'%d repository shown',
					'%d repositories shown',
					visible,
					'Provider table repository count',
					'ran-booster'
				),
				visible
			);
		}

		input.addEventListener('input', update);
	}

	function documentationState(root, source = '') {
		if (root.hasAttribute?.('data-ran-booster-ui-documentation')) {
			root.dispatchEvent(
				new window.CustomEvent('ran-booster:documentation-state', {
					bubbles: true,
					detail: source ? { source } : undefined,
				})
			);
		}
	}

	function documentationDetails(section) {
		return section.tagName === 'DETAILS'
			? section
			: section.querySelector(
					':scope > details[data-ran-booster-ui-disclosure-fallback]'
				);
	}

	function openDetailsForHash(root, hash) {
		const match = getDocumentationTargetForHash(root, hash);
		if (!match) {
			return null;
		}

		const details = documentationDetails(match.section);
		if (!details) {
			return null;
		}
		details.open = true;
		documentationState(root);

		return match;
	}

	function getDocumentationTargetForHash(root, hash) {
		if (
			typeof hash !== 'string' ||
			hash.length < 2 ||
			hash.length > 513 ||
			hash.charAt(0) !== '#'
		) {
			return null;
		}

		let id;
		try {
			id = decodeURIComponent(hash.slice(1));
		} catch {
			return null;
		}

		if (!id || id.length > 512) {
			return null;
		}

		const documentRoot = root.ownerDocument || root;
		const target = documentRoot.getElementById(id);
		if (!target || typeof target.closest !== 'function') {
			return null;
		}

		const section =
			target.closest(
				'[data-ran-booster-ui-disclosure="documentation"]'
			) || target.closest('.ran-booster-documentation__section');
		if (
			!section ||
			(typeof root.contains === 'function' && !root.contains(section))
		) {
			return null;
		}

		return { section, target };
	}

	function getDocumentationSectionForHash(root, hash) {
		return getDocumentationTargetForHash(root, hash)?.section ?? null;
	}

	function setDocumentationActiveLink(root, links, section) {
		links.forEach(function (link) {
			const isCurrent =
				getDocumentationSectionForHash(
					root,
					link.getAttribute('href') || ''
				) === section;
			if (isCurrent) {
				link.setAttribute('aria-current', 'location');
			} else {
				link.removeAttribute('aria-current');
			}
		});
	}

	function initDocumentationSectionTracking(
		root,
		links,
		sections,
		hasInitialHash = false
	) {
		let queued = false;
		function schedule() {
			if (queued) {
				return;
			}
			queued = true;
			window.requestAnimationFrame(function () {
				queued = false;
				if (!root.isConnected) {
					window.removeEventListener('scroll', schedule);
					window.removeEventListener('resize', schedule);
					return;
				}
				const target = root.querySelector(':target');
				const shell = document.querySelector('.ran-admin-shell');
				const shellBottom = shell
					? shell.getBoundingClientRect().bottom
					: 0;
				const paddingValue = window.getComputedStyle(
					document.scrollingElement
				).scrollPaddingTop;
				const parsedPadding = parseFloat(paddingValue) || 0;
				const padding = paddingValue.trim().endsWith('%')
					? (parsedPadding * document.scrollingElement.clientHeight) /
						100
					: parsedPadding;
				const margin = target
					? parseFloat(
							window.getComputedStyle(target)
								.scrollMarginBlockStart
						) || 0
					: 0;
				const visibleTop = Math.min(
					window.innerHeight,
					Math.max(0, shellBottom, padding)
				);
				const line = Math.min(
					window.innerHeight,
					Math.max(visibleTop, padding + margin)
				);
				const visible = sections
					.map(function (section, index) {
						return {
							section,
							index,
							rect: section.getBoundingClientRect(),
						};
					})
					.filter(function (item) {
						return (
							item.rect.bottom > visibleTop &&
							item.rect.top < window.innerHeight
						);
					});
				visible.sort(function (first, second) {
					const firstSpans =
						first.rect.top <= line && first.rect.bottom > line;
					const secondSpans =
						second.rect.top <= line && second.rect.bottom > line;
					return (
						Number(secondSpans) - Number(firstSpans) ||
						Math.abs(first.rect.top - line) -
							Math.abs(second.rect.top - line) ||
						first.index - second.index
					);
				});
				if (visible.length) {
					setDocumentationActiveLink(root, links, visible[0].section);
				}
			});
		}
		window.addEventListener('scroll', schedule, { passive: true });
		window.addEventListener('resize', schedule);
		root.addEventListener(
			'toggle',
			function (event) {
				documentationState(root, 'toggle');
				const toggled = event?.target;
				if (
					toggled?.tagName === 'DETAILS' &&
					toggled.open &&
					toggled.getAttribute?.('name') ===
						'ran-booster-documentation'
				) {
					const section =
						toggled.closest?.(
							'[data-ran-booster-ui-disclosure="documentation"]'
						) ||
						toggled.closest?.(
							'.ran-booster-documentation__section'
						);
					if (section && root.contains?.(section)) {
						setDocumentationActiveLink(root, links, section);
					}
				}
			},
			true
		);
		root.addEventListener('htmx:beforeCleanupElement', schedule);
		if (!hasInitialHash) {
			schedule();
		}
	}

	function initDocumentationPrintDetails(root) {
		const details = Array.from(root.querySelectorAll('details'));
		if (!details.length) {
			return;
		}

		let openStates = null;
		window.addEventListener('beforeprint', function () {
			if (openStates) {
				return;
			}

			openStates = new Map(
				details.map(function (detail) {
					return [
						detail,
						{
							open: detail.open,
							name: detail.getAttribute('name'),
						},
					];
				})
			);
			details.forEach(function (detail) {
				detail.removeAttribute('name');
				detail.open = true;
			});
			documentationState(root);
		});
		window.addEventListener('afterprint', function () {
			if (!openStates) {
				return;
			}

			openStates.forEach(function (state, detail) {
				detail.open = state.open;
			});
			openStates.forEach(function (state, detail) {
				if (state.name !== null) {
					detail.setAttribute('name', state.name);
				}
			});
			openStates = null;
			documentationState(root);
		});
	}
})();
