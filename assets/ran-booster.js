/* global htmx */
// Core Booster admin shell behaviors: sticky header offset (`--ran-booster-shell-offset`),
// documentation deep links, declarative HTMX sub-tab and Activity pagination hooks,
// provider repository filters, receiver setup, and HTMX hardening (`allowEval`/`allowScriptTags` disabled).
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
		initSectionTabSwaps();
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

	function bindDocEvents(events, handler, capture = false) {
		events.forEach((ev) =>
			document.addEventListener?.(ev, handler, capture)
		);
	}

	function onHtmxErrors(handler) {
		bindDocEvents(
			[
				'htmx:responseError',
				'htmx:sendError',
				'htmx:swapError',
				'htmx:targetError',
				'htmx:timeout',
			],
			handler
		);
	}

	function isLoginResponse(markup, responseUrl) {
		if (
			markup.includes('id="loginform"') ||
			markup.includes("id='loginform'")
		) {
			return true;
		}
		try {
			return Boolean(
				responseUrl &&
				new URL(responseUrl).pathname.endsWith('/wp-login.php')
			);
		} catch {
			return false;
		}
	}

	function hasExpectedFragment(markup, id, rejectFullDoc) {
		if (
			rejectFullDoc &&
			(/^\s*<(?:!doctype|html)\b/i.test(markup) ||
				/<body\b/i.test(markup))
		) {
			return false;
		}
		return markup.includes(`id="${id}"`) || markup.includes(`id='${id}'`);
	}

	function redirectToLogin(detail, useHref) {
		const elt = detail.requestConfig?.elt || detail.elt;
		const href = useHref === false ? '' : elt?.getAttribute?.('href');
		const page = new URL(window.location.href);
		page.hash = '';
		window.location.assign(href || page.href);
	}

	function vetoSwap(event) {
		event.detail.shouldSwap = false;
		event.preventDefault?.();
	}

	function validateHtmxSwap(event, opts) {
		const { detail } = event;
		const status = detail?.xhr?.status ?? 200;
		if (!detail?.shouldSwap || status < 200 || status >= 300) {
			return false;
		}
		const markup = String(detail.serverResponse ?? '');
		if (isLoginResponse(markup, detail.xhr?.responseURL)) {
			vetoSwap(event);
			opts.onLogin?.();
			redirectToLogin(detail, opts.useHref);
			return false;
		}
		const id = detail.target ? detail.target.id : '';
		if (!hasExpectedFragment(markup, id, opts.rejectFullDoc)) {
			vetoSwap(event);
			opts.onInvalid?.();
			return false;
		}
		return true;
	}

	function activeDoc(node) {
		return node?.ownerDocument || document;
	}

	function isFocusInside(container, detail) {
		const active = activeDoc(container).activeElement;
		const elt = detail.requestConfig?.elt || detail.elt;
		return Boolean(
			active &&
			(active === elt ||
				active === container ||
				container?.contains?.(active))
		);
	}

	function hasMovedFocusAway(container) {
		const doc = activeDoc(container);
		const el = doc.activeElement;
		return Boolean(
			el &&
			el !== doc.body &&
			el !== container &&
			!container?.contains?.(el)
		);
	}

	function setRegionBusy(root, busy, { progressSel, errorSel, falseBusy }) {
		if (!root) {
			return;
		}
		if (busy || falseBusy) {
			root.setAttribute?.('aria-busy', busy ? 'true' : 'false');
		} else {
			root.removeAttribute?.('aria-busy');
		}
		const progress = root.querySelector?.(progressSel);
		if (progress) {
			const wasHidden = progress.hidden;
			progress.hidden = !busy;
			if (busy && wasHidden) {
				window.ranBoosterAnnounce?.(
					progress.textContent,
					'polite',
					progress
				);
			}
		}
		const error = busy ? root.querySelector?.(errorSel) : null;
		if (error) {
			error.hidden = true;
		}
	}

	function revealAlert(error) {
		if (!error) {
			return;
		}
		error.hidden = false;
		window.ranBoosterAnnounce?.(error.textContent, 'assertive', error);
		error.focus?.({ preventScroll: true });
		error.scrollIntoView?.({ block: 'nearest' });
	}

	function bindModifiedClickBypass() {
		if (document.ranBoosterModifiedClickBypassBound) {
			return;
		}
		document.ranBoosterModifiedClickBypassBound = true;
		// Vendored HTMX only exempts modified clicks on hx-boost, not explicit hx-get links.
		document.addEventListener?.(
			'click',
			(ev) => {
				const mod =
					ev.metaKey ||
					ev.ctrlKey ||
					ev.shiftKey ||
					ev.altKey ||
					(ev.button ?? 0) !== 0;
				if (mod && ev.target?.closest?.('a[href][hx-get]')) {
					ev.stopPropagation?.();
				}
			},
			true
		);
	}

	// Minimal declarative HTMX glue for Provider and Troubleshooting sub-tabs.
	function initSectionTabSwaps() {
		const PROV_PANEL = 'ran-booster-provider-task-panel';
		const PROV_REGION = 'ran-booster-provider-tasks';
		const TRBL_PANEL = 'ran-booster-troubleshooting-panel-region';
		const SEL = {
			progressSel: '[data-ran-booster-provider-task-progress]',
			errorSel: '[data-ran-booster-provider-task-error]',
		};
		if (
			document.ranBoosterSectionTabsBound ||
			(!document.getElementById?.(PROV_REGION) &&
				!document.getElementById?.(TRBL_PANEL))
		) {
			return;
		}
		document.ranBoosterSectionTabsBound = true;
		bindModifiedClickBypass();

		let renderedUrl = new URL(window.location.href);
		if (typeof htmx !== 'undefined' && htmx.config) {
			htmx.config.refreshOnHistoryMiss = true;
			// WordPress clears HTMX's history marker on a full admin page load.
			window.addEventListener?.('popstate', (ev) => {
				const dest = new URL(window.location.href);
				if (
					!ev.state?.htmx &&
					dest.pathname === renderedUrl.pathname &&
					dest.search !== renderedUrl.search &&
					dest.searchParams.get('page') === 'ran-booster' &&
					dest.searchParams.get('tab') ===
						renderedUrl.searchParams.get('tab')
				) {
					window.location.reload();
				}
			});
		}

		const isTab = (ev) =>
			ev.detail?.target?.id === PROV_PANEL ||
			ev.detail?.target?.id === TRBL_PANEL;
		const regionOf = (id) =>
			document.getElementById?.(
				id === PROV_PANEL ? PROV_REGION : TRBL_PANEL
			);
		let activeXhr = null;
		let navSnapshot;
		let restoreFocus = false;

		function clearTab(targetId, showErr = false) {
			const region = regionOf(targetId);
			activeXhr = null;
			navSnapshot = undefined;
			restoreFocus = false;
			setRegionBusy(region, false, SEL);
			if (showErr) {
				revealAlert(region?.querySelector?.(SEL.errorSel));
			}
			return region;
		}

		function syncProviderCurrent(region, task) {
			const managed = window.ranBoosterUI?.setNavigationCurrent?.(
				region,
				task
			);
			if (managed !== undefined) {
				return managed;
			}
			let current = null;
			region
				.querySelectorAll?.('.ran-booster-provider-task-tab')
				?.forEach((tab) => {
					const key = tab.dataset?.ranBoosterProviderTask;
					if (!key) {
						return;
					}
					const match = key === task;
					tab.classList?.toggle?.('current', match);
					if (match) {
						tab.setAttribute?.('aria-current', 'page');
						current = tab;
					} else {
						tab.removeAttribute?.('aria-current');
					}
				});
			return current;
		}

		bindDocEvents(['htmx:beforeRequest'], (ev) => {
			if (!isTab(ev)) {
				return;
			}
			const region = regionOf(ev.detail.target.id);
			activeXhr = ev.detail.xhr;
			navSnapshot = undefined;
			const nav = region?.querySelector?.(
				'.ran-booster-provider-task-tabs'
			);
			restoreFocus = isFocusInside(nav || region, ev.detail);
			setRegionBusy(region, true, SEL);
		});

		bindDocEvents(
			['htmx:beforeSwap'],
			(ev) => {
				if (!isTab(ev)) {
					return;
				}
				const targetId = ev.detail.target.id;
				if (ev.detail.xhr !== activeXhr) {
					ev.detail.shouldSwap = false;
					ev.preventDefault?.();
					return;
				}
				const ok = validateHtmxSwap(ev, {
					onLogin: () => clearTab(targetId),
					onInvalid: () => clearTab(targetId, true),
				});
				if (!ok) {
					return;
				}
				const region = regionOf(targetId);
				const nav = region?.querySelector?.(
					'.ran-booster-provider-task-tabs'
				);
				restoreFocus =
					restoreFocus && !hasMovedFocusAway(nav || region);
				if (targetId === TRBL_PANEL) {
					navSnapshot =
						window.ranBoosterUI?.repositoryNavigation?.snapshot?.(
							ev.detail.target
						);
				}
			},
			true
		);

		function finalizeProviderSwap(region, shouldFocus) {
			initProviderRepositoryFilter(region);
			const panel = region.querySelector?.(`#${PROV_PANEL}`);
			const tab = syncProviderCurrent(
				region,
				panel?.dataset?.ranBoosterProviderTask || ''
			);
			if (shouldFocus) {
				tab?.focus?.({ preventScroll: true });
			}
			region.dispatchEvent?.(
				new window.CustomEvent('ran-booster:provider-tasks-ready', {
					bubbles: true,
					detail: { panel, root: region },
				})
			);
		}

		bindDocEvents(['htmx:afterSwap'], (ev) => {
			if (!isTab(ev) || ev.detail?.xhr !== activeXhr) {
				return;
			}
			const targetId = ev.detail.target.id;
			const shouldFocus = restoreFocus;
			const snapshot = navSnapshot;
			const region = clearTab(targetId);
			renderedUrl = new URL(window.location.href);
			if (!region) {
				return;
			}
			if (targetId === PROV_PANEL) {
				finalizeProviderSwap(region, shouldFocus);
				return;
			}
			window.ranBoosterUI?.repositoryNavigation?.transfer?.(
				region,
				snapshot
			);
			initTroubleshootingCredentialChoices(region);
			if (shouldFocus) {
				region
					.querySelector?.(
						'.ran-booster-troubleshooting__tabs [aria-current="page"]'
					)
					?.focus?.({ preventScroll: true });
			}
		});

		bindDocEvents(['htmx:sendAbort'], (ev) => {
			if (isTab(ev) && ev.detail?.xhr === activeXhr) {
				clearTab(ev.detail.target.id);
			}
		});

		onHtmxErrors((ev) => {
			if (isTab(ev) && ev.detail?.xhr === activeXhr) {
				clearTab(ev.detail.target.id, true);
			}
		});
	}

	// Declarative HTMX Activity "Load older" lifecycle.
	function initActivityLoadOlder() {
		if (document.ranBoosterActivityLoadOlderBound) {
			return;
		}
		document.ranBoosterActivityLoadOlderBound = true;
		bindModifiedClickBypass();

		const TARGET_ID = 'ran-booster-activity-load-older-wrap';
		const SEL = {
			progressSel: '[data-ran-booster-activity-progress]',
			errorSel: '[data-ran-booster-activity-error]',
			falseBusy: true,
		};
		const isTarget = (ev) => ev.detail?.target?.id === TARGET_ID;
		const isPrimary = (ev) =>
			isTarget(ev) &&
			(!ev.target ||
				ev.target === document ||
				ev.target.id === TARGET_ID);
		const getRoot = () =>
			document.querySelector?.('[data-ran-booster-activity]');
		const part = (root, name) =>
			root?.querySelector?.(`[data-ran-booster-activity-${name}]`);

		let previousLastRow = null;
		let pendingFocusRow = null;
		let restoreFocus = false;

		function setBusy(busy) {
			const root = getRoot();
			setRegionBusy(root, busy, SEL);
			const note = busy ? part(root, 'announcement') : null;
			if (note) {
				note.textContent = '';
			}
		}

		function resetActivity(showErr = false) {
			setBusy(false);
			previousLastRow = null;
			pendingFocusRow = null;
			restoreFocus = false;
			if (showErr) {
				revealAlert(part(getRoot(), 'error'));
			}
		}

		function focusLoaded(root, row) {
			const target =
				part(root, 'exhausted') ||
				row?.querySelector?.(
					'a[href], button, [role="button"], summary'
				) ||
				part(root, 'load-older');
			target?.focus?.({ preventScroll: true });
		}

		function findFirstNewRow() {
			let cur =
				previousLastRow?.isConnected === false
					? null
					: previousLastRow?.nextElementSibling;
			while (cur) {
				if (cur.hasAttribute?.('data-ran-booster-activity-row')) {
					return cur;
				}
				cur = cur.nextElementSibling;
			}
			return null;
		}

		bindDocEvents(['htmx:beforeRequest'], (ev) => {
			if (!isTarget(ev)) {
				return;
			}
			const rows = Array.from(
				part(getRoot(), 'list')?.querySelectorAll?.(
					'[data-ran-booster-activity-row]'
				) || []
			);
			previousLastRow = rows.length ? rows[rows.length - 1] : null;
			pendingFocusRow = null;
			restoreFocus = isFocusInside(ev.detail.target, ev.detail);
			setBusy(true);
		});

		bindDocEvents(
			['htmx:beforeSwap'],
			(ev) => {
				if (!isTarget(ev)) {
					return;
				}
				const ok = validateHtmxSwap(ev, {
					rejectFullDoc: true,
					onLogin: () => setBusy(false),
					onInvalid: () => resetActivity(true),
				});
				if (ok) {
					restoreFocus =
						restoreFocus && !hasMovedFocusAway(ev.detail.target);
				}
			},
			true
		);

		function announceLoaded(root, firstNewRow) {
			const note = part(root, 'announcement');
			if (!note) {
				return;
			}
			const t = window.wp?.i18n?.__ || ((s) => s);
			let msg = '';
			if (part(root, 'exhausted')) {
				msg = t('No older activity is available.', 'ran-booster');
			} else if (firstNewRow) {
				msg = t('Older activity loaded.', 'ran-booster');
			}
			note.textContent = msg;
		}

		bindDocEvents(['htmx:afterSwap'], (ev) => {
			if (!isPrimary(ev)) {
				return;
			}
			setBusy(false);
			const root = getRoot();
			const firstNewRow = findFirstNewRow();
			previousLastRow = null;
			pendingFocusRow = firstNewRow;
			const list = part(root, 'list');
			if (list) {
				window.ranBoosterRateLimit?.upgrade?.(list);
			}
			announceLoaded(root, firstNewRow);
			if (restoreFocus) {
				focusLoaded(root, firstNewRow);
			}
		});

		bindDocEvents(['htmx:afterSettle'], (ev) => {
			if (!isPrimary(ev)) {
				return;
			}
			if (restoreFocus) {
				const root = getRoot();
				const active = activeDoc(root).activeElement;
				if (
					!active ||
					active === activeDoc(root).body ||
					active.isConnected === false
				) {
					focusLoaded(root, pendingFocusRow);
				}
			}
			restoreFocus = false;
			pendingFocusRow = null;
		});

		bindDocEvents(['htmx:sendAbort'], (ev) => {
			if (isTarget(ev)) {
				resetActivity();
			}
		});

		onHtmxErrors((ev) => {
			if (isTarget(ev)) {
				resetActivity(true);
			}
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
			if (
				event.detail?.target?.id !==
				'ran-booster-troubleshooting-diagnostics-region'
			) {
				return;
			}
			const { detail } = event;
			const form = (detail.requestConfig?.elt || detail.elt)?.closest?.(
				'form[data-ran-booster-enhanced-mutation]'
			);
			if (!form) {
				return;
			}
			validateHtmxSwap(event, {
				rejectFullDoc: true,
				useHref: false,
				onInvalid: () =>
					typeof htmx !== 'undefined' &&
					htmx.trigger?.(form, 'htmx:swapError', detail),
			});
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
