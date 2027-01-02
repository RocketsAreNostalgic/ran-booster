/* global htmx */
// Provider & Troubleshooting screen helper: declarative HTMX sub-tab swaps
// with hover/focus/pointerdown prefetch, Activity "Load older" pagination,
// Diagnostics swap validation & credential choices, Provider repository filter,
// and webhook receiver setup Tabs mount.
(function () {
	'use strict';

	const HTMX_TERM =
		'htmx:sendAbort htmx:responseError htmx:sendError htmx:swapError htmx:targetError htmx:timeout';

	window.wp.domReady(function () {
		initTroubleshootingCredentialChoices();
		initProviderRepositoryFilter();
		initSectionTabSwaps();
		initActivityLoadOlder();
		initReceiverSetup();
	});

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

	function onDocEvents(names, fn, cap = false) {
		names
			.split(' ')
			.forEach((e) =>
				document.addEventListener?.(e, (ev) => fn(ev, e), cap)
			);
	}

	function isLoginResponse(html, url) {
		if (
			html.includes('id="loginform"') ||
			html.includes("id='loginform'")
		) {
			return true;
		}
		try {
			return (
				Boolean(url) && new URL(url).pathname.endsWith('/wp-login.php')
			);
		} catch {
			return false;
		}
	}

	function hasExpectedFragment(html, id, rejectFull) {
		if (
			rejectFull &&
			(/^\s*<(?:!doctype|html)\b/i.test(html) || /<body\b/i.test(html))
		) {
			return false;
		}
		return html.includes(`id="${id}"`) || html.includes(`id='${id}'`);
	}

	function redirectToLogin(d, useHref) {
		const elt = d.requestConfig?.elt || d.elt;
		const href = useHref === false ? '' : elt?.getAttribute?.('href');
		window.location.assign(href || window.location.href.split('#')[0]);
	}

	function failSwap(ev, cb) {
		ev.detail.shouldSwap = false;
		ev.preventDefault?.();
		cb?.();
		return false;
	}

	function validateHtmxSwap(ev, opts) {
		const d = ev.detail;
		const code = d?.xhr?.status ?? 200;
		if (!d?.shouldSwap || code < 200 || code >= 300) {
			return false;
		}
		const html = String(d.serverResponse ?? '');
		if (isLoginResponse(html, d.xhr?.responseURL)) {
			return failSwap(ev, () => {
				opts.onLogin?.();
				redirectToLogin(d, opts.useHref);
			});
		}
		const id = d.target ? d.target.id : '';
		return hasExpectedFragment(html, id, opts.rejectFullDoc)
			? true
			: failSwap(ev, opts.onInvalid);
	}

	function isFocusInside(box, detail) {
		const el = (box?.ownerDocument || document).activeElement;
		const elt = detail.requestConfig?.elt || detail.elt;
		return Boolean(el && (el === elt || el === box || box?.contains?.(el)));
	}

	function hasMovedFocusAway(box) {
		const doc = box?.ownerDocument || document;
		const el = doc.activeElement;
		return Boolean(
			el && el !== doc.body && el !== box && !box?.contains?.(el)
		);
	}

	function setRegionBusy(root, busy, sel) {
		if (!root) {
			return;
		}
		if (busy || sel.falseBusy) {
			root.setAttribute?.('aria-busy', String(busy));
		} else {
			root.removeAttribute?.('aria-busy');
		}
		const prog = root.querySelector?.(sel.progressSel);
		if (prog) {
			const show = busy && prog.hidden;
			prog.hidden = !busy;
			if (show) {
				window.ranBoosterAnnounce?.(prog.textContent, 'polite', prog);
			}
		}
		const err = busy && root.querySelector?.(sel.errorSel);
		if (err) {
			err.hidden = true;
		}
	}

	function revealAlert(err) {
		if (!err) {
			return;
		}
		err.hidden = false;
		window.ranBoosterAnnounce?.(err.textContent, 'assertive', err);
		err.focus?.({ preventScroll: true });
		err.scrollIntoView?.({ block: 'nearest' });
	}

	function isModifiedClick(ev) {
		return Boolean(
			ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey || ev.button
		);
	}

	function bindModifiedClickBypass() {
		if (document.ranBoosterModifiedClickBypassBound) {
			return;
		}
		document.ranBoosterModifiedClickBypassBound = true;
		// Vendored HTMX only exempts modified clicks on hx-boost, not explicit hx-get links.
		onDocEvents(
			'click',
			(ev) => {
				if (
					isModifiedClick(ev) &&
					ev.target?.closest?.('a[href][hx-get]')
				) {
					ev.stopPropagation?.();
				}
			},
			true
		);
	}

	function tabPrefetchInfo(node, targets) {
		const link = node?.closest?.(
			'.ran-booster-provider-task-tabs a[href][hx-get]:not([aria-current="page"])'
		);
		const targetId = link?.getAttribute?.('aria-controls');
		const raw = link?.getAttribute?.('hx-get');
		if (!raw || !targets.includes(targetId)) {
			return null;
		}
		try {
			const base = new URL(window.location.href);
			const u = new URL(raw, base);
			return u.origin === base.origin
				? { link, targetId, key: u.href, raw }
				: null;
		} catch {
			return null;
		}
	}

	async function loadPrefetchEntry(info, entry, cache) {
		try {
			const res = await window.fetch(info.key, {
				credentials: 'same-origin',
				headers: { 'HX-Request': 'true' },
				signal: entry.ctrl?.signal,
			});
			const html = res?.ok ? await res.text() : '';
			if (!html || cache.get(info.key) !== entry) {
				throw 0;
			}
			Object.assign(entry, {
				html,
				responseUrl: res.url || info.key,
				exp: Date.now() + 15000,
				promise: null,
			});
			return entry;
		} catch {
			if (cache.get(info.key) === entry) {
				cache.delete(info.key);
			}
			return null;
		}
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

	function finishProviderSwap(reg, panelId, shouldFocus) {
		initProviderRepositoryFilter(reg);
		const panel = reg.querySelector?.(`#${panelId}`);
		const tab = syncProviderCurrent(
			reg,
			panel?.dataset?.ranBoosterProviderTask || ''
		);
		if (shouldFocus) {
			tab?.focus?.({ preventScroll: true });
		}
		reg.dispatchEvent?.(
			new window.CustomEvent('ran-booster:provider-tasks-ready', {
				bubbles: true,
				detail: { panel, root: reg },
			})
		);
	}

	// Minimal declarative HTMX glue + hover/focus prefetch for Provider and Troubleshooting sub-tabs.
	function initSectionTabSwaps() {
		const PROV_PANEL = 'ran-booster-provider-task-panel';
		const PROV_REGION = 'ran-booster-provider-tasks';
		const TRBL_PANEL = 'ran-booster-troubleshooting-panel-region';
		const DIAG_REGION = 'ran-booster-troubleshooting-diagnostics-region';
		const TARGETS = [PROV_PANEL, TRBL_PANEL];
		const SEL = {
			progressSel: '[data-ran-booster-provider-task-progress]',
			errorSel: '[data-ran-booster-provider-task-error]',
		};
		const idEl = (id) => document.getElementById?.(id);
		if (
			document.ranBoosterSectionTabsBound ||
			(!idEl(PROV_REGION) && !idEl(TRBL_PANEL))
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
				const d = new URL(window.location.href);
				const same =
					d.pathname === renderedUrl.pathname &&
					d.search !== renderedUrl.search &&
					d.searchParams.get('page') === 'ran-booster' &&
					d.searchParams.get('tab') ===
						renderedUrl.searchParams.get('tab');
				if (!ev.state?.htmx && same) {
					window.location.reload();
				}
			});
		}

		const isTab = (ev) => TARGETS.includes(ev.detail?.target?.id);
		const regionOf = (id) =>
			idEl(id === PROV_PANEL ? PROV_REGION : TRBL_PANEL);
		const navOf = (reg) =>
			reg?.querySelector?.('.ran-booster-provider-task-tabs') || reg;
		const cache = new Map();
		let activeXhr = null;
		let navSnapshot;
		let restoreFocus = false;
		let swapSeq = 0;
		let timer = null;
		let pending = '';

		const cancelIntent = () => {
			window.clearTimeout?.(timer);
			timer = null;
			pending = '';
		};
		const clearCache = () => {
			cancelIntent();
			cache.forEach((e) => e.ctrl?.abort?.());
			cache.clear();
		};
		const cached = (key) => {
			const e = cache.get(key);
			if (e && e.html !== undefined && e.exp <= Date.now()) {
				cache.delete(key);
				return null;
			}
			return e || null;
		};
		const startPrefetch = (info) => {
			if (
				!info ||
				typeof window.fetch !== 'function' ||
				cached(info.key)
			) {
				return;
			}
			cancelIntent();
			if (cache.size >= 8) {
				cache.delete(cache.keys().next().value);
			}
			const AC = window.AbortController;
			const entry = {
				ctrl: typeof AC === 'function' ? new AC() : null,
				exp: 0,
			};
			entry.promise = loadPrefetchEntry(info, entry, cache);
			cache.set(info.key, entry);
		};

		function clearTab(targetId, showErr = false) {
			const reg = regionOf(targetId);
			activeXhr = null;
			navSnapshot = undefined;
			restoreFocus = false;
			setRegionBusy(reg, false, SEL);
			if (showErr) {
				revealAlert(reg?.querySelector?.(SEL.errorSel));
			}
			return reg;
		}

		function applyPrefetch(info, data, seq) {
			if (seq !== swapSeq) {
				return;
			}
			const href = info.link.getAttribute?.('href') || info.key;
			const html = data?.html;
			const target = html && idEl(info.targetId);
			const bad =
				!target ||
				isLoginResponse(html, data.responseUrl) ||
				!hasExpectedFragment(html, info.targetId, false);
			if (bad) {
				cache.delete(info.key);
				clearTab(info.targetId);
				window.location.assign(href);
				return;
			}
			if (info.targetId === TRBL_PANEL) {
				navSnapshot =
					window.ranBoosterUI?.repositoryNavigation?.snapshot?.(
						target
					);
			}
			window.history?.pushState?.({ ranBoosterPrefetch: true }, '', href);
			activeXhr = { status: 200, responseURL: data.responseUrl };
			const spec = {
				swapStyle: 'outerHTML',
				transition: false,
				ignoreTitle: true,
			};
			htmx.swap(target, html, spec, {
				select: `#${info.targetId}`,
				contextElement: info.link,
				eventInfo: { target, elt: info.link, xhr: activeXhr },
			});
		}

		onDocEvents(
			'pointerenter focusin pointerdown',
			(ev, type) => {
				if (type === 'pointerenter' && ev.pointerType === 'touch') {
					return;
				}
				const info = tabPrefetchInfo(ev.target, TARGETS);
				if (!info || cached(info.key)) {
					return;
				}
				if (type === 'pointerdown') {
					if (!isModifiedClick(ev)) {
						startPrefetch(info);
					}
					return;
				}
				if (pending !== info.key) {
					cancelIntent();
					pending = info.key;
					timer = window.setTimeout?.(() => startPrefetch(info), 65);
				}
			},
			true
		);

		onDocEvents(
			'pointerleave focusout',
			(ev, type) => {
				const info = tabPrefetchInfo(ev.target, TARGETS);
				if (
					info?.key === pending &&
					(type === 'focusout' || info.link === ev.target)
				) {
					cancelIntent();
				}
			},
			true
		);

		onDocEvents(
			'ran-booster:admin-mutation-success htmx:afterRequest',
			(ev, type) => {
				const verb = (
					ev.detail?.requestConfig?.verb || 'get'
				).toLowerCase();
				if (type !== 'htmx:afterRequest' || verb !== 'get') {
					clearCache();
				}
			}
		);
		window.addEventListener?.('pagehide', clearCache);

		onDocEvents(
			'click',
			(ev) => {
				const info =
					isModifiedClick(ev) || typeof htmx?.swap !== 'function'
						? null
						: tabPrefetchInfo(ev.target, TARGETS);
				let entry = info ? cached(info.key) : null;
				if (!entry) {
					return;
				}
				cancelIntent();
				ev.preventDefault?.();
				ev.stopPropagation?.();
				ev.stopImmediatePropagation?.();
				const seq = ++swapSeq;
				activeXhr?.abort?.();
				const syncEl = idEl(
					info.targetId === TRBL_PANEL ? DIAG_REGION : PROV_REGION
				);
				if (syncEl) {
					htmx.trigger?.(syncEl, 'htmx:abort');
				}
				const reg = regionOf(info.targetId);
				const nav = navOf(reg);
				restoreFocus = isFocusInside(nav, { elt: info.link });
				if (entry.html !== undefined) {
					applyPrefetch(info, entry, seq);
					return;
				}
				if (cache.get(info.key) !== entry) {
					startPrefetch(info);
					entry = cached(info.key);
				}
				setRegionBusy(reg, true, SEL);
				(entry?.promise || Promise.resolve(null)).then((res) => {
					if (seq === swapSeq) {
						restoreFocus = restoreFocus && !hasMovedFocusAway(nav);
						applyPrefetch(info, res, seq);
					}
				});
			},
			true
		);

		onDocEvents('htmx:beforeRequest', (ev) => {
			if (!isTab(ev)) {
				return;
			}
			swapSeq += 1;
			const reg = regionOf(ev.detail.target.id);
			activeXhr = ev.detail.xhr;
			navSnapshot = undefined;
			restoreFocus = isFocusInside(navOf(reg), ev.detail);
			setRegionBusy(reg, true, SEL);
		});

		onDocEvents(
			'htmx:beforeSwap',
			(ev) => {
				if (!isTab(ev)) {
					return;
				}
				const id = ev.detail.target.id;
				if (ev.detail.xhr !== activeXhr) {
					failSwap(ev);
					return;
				}
				if (
					!validateHtmxSwap(ev, {
						onLogin: () => clearTab(id),
						onInvalid: () => clearTab(id, true),
					})
				) {
					return;
				}
				restoreFocus =
					restoreFocus && !hasMovedFocusAway(navOf(regionOf(id)));
				if (id === TRBL_PANEL) {
					navSnapshot =
						window.ranBoosterUI?.repositoryNavigation?.snapshot?.(
							ev.detail.target
						);
				}
			},
			true
		);

		onDocEvents('htmx:afterSwap', (ev) => {
			if (!isTab(ev) || ev.detail?.xhr !== activeXhr) {
				return;
			}
			const id = ev.detail.target.id;
			const shouldFocus = restoreFocus;
			const snap = navSnapshot;
			const reg = clearTab(id);
			renderedUrl = new URL(window.location.href);
			if (!reg) {
				return;
			}
			if (id === PROV_PANEL) {
				finishProviderSwap(reg, PROV_PANEL, shouldFocus);
				return;
			}
			window.ranBoosterUI?.repositoryNavigation?.transfer?.(reg, snap);
			initTroubleshootingCredentialChoices(reg);
			if (shouldFocus) {
				reg.querySelector?.(
					'.ran-booster-troubleshooting__tabs [aria-current="page"]'
				)?.focus?.({ preventScroll: true });
			}
		});

		onDocEvents(HTMX_TERM, (ev, type) => {
			if (isTab(ev) && ev.detail?.xhr === activeXhr) {
				clearTab(ev.detail.target.id, type !== 'htmx:sendAbort');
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

		let prevLast = null;
		let pendingRow = null;
		let restoreFocus = false;

		const setBusy = (busy) => {
			const root = getRoot();
			setRegionBusy(root, busy, SEL);
			const note = busy ? part(root, 'announcement') : null;
			if (note) {
				note.textContent = '';
			}
		};
		const resetActivity = (showErr = false) => {
			setBusy(false);
			prevLast = pendingRow = null;
			restoreFocus = false;
			if (showErr) {
				revealAlert(part(getRoot(), 'error'));
			}
		};
		const focusLoaded = (root, row) => {
			const el =
				part(root, 'exhausted') ||
				row?.querySelector?.(
					'a[href], button, [role="button"], summary'
				) ||
				part(root, 'load-older');
			el?.focus?.({ preventScroll: true });
		};

		onDocEvents('htmx:beforeRequest', (ev) => {
			if (!isTarget(ev)) {
				return;
			}
			const rows = Array.from(
				part(getRoot(), 'list')?.querySelectorAll?.(
					'[data-ran-booster-activity-row]'
				) || []
			);
			prevLast = rows.length ? rows[rows.length - 1] : null;
			pendingRow = null;
			restoreFocus = isFocusInside(ev.detail.target, ev.detail);
			setBusy(true);
		});

		onDocEvents(
			'htmx:beforeSwap',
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

		const nextNewRow = (from) => {
			let cur =
				from?.isConnected === false ? null : from?.nextElementSibling;
			while (
				cur &&
				!cur.hasAttribute?.('data-ran-booster-activity-row')
			) {
				cur = cur.nextElementSibling;
			}
			return cur || null;
		};

		onDocEvents('htmx:afterSwap', (ev) => {
			if (!isPrimary(ev)) {
				return;
			}
			setBusy(false);
			const root = getRoot();
			pendingRow = nextNewRow(prevLast);
			prevLast = null;
			const list = part(root, 'list');
			if (list) {
				window.ranBoosterRateLimit?.upgrade?.(list);
			}
			const note = part(root, 'announcement');
			if (note) {
				const t = window.wp?.i18n?.__ || ((s) => s);
				let msg = '';
				if (part(root, 'exhausted')) {
					msg = t('No older activity is available.', 'ran-booster');
				} else if (pendingRow) {
					msg = t('Older activity loaded.', 'ran-booster');
				}
				note.textContent = msg;
			}
			if (restoreFocus) {
				focusLoaded(root, pendingRow);
			}
		});

		onDocEvents('htmx:afterSettle', (ev) => {
			if (!isPrimary(ev)) {
				return;
			}
			if (restoreFocus) {
				const root = getRoot();
				const doc = root?.ownerDocument || document;
				const active = doc.activeElement;
				if (
					!active ||
					active === doc.body ||
					active.isConnected === false
				) {
					focusLoaded(root, pendingRow);
				}
			}
			restoreFocus = false;
			pendingRow = null;
		});

		onDocEvents(
			HTMX_TERM,
			(ev, type) =>
				isTarget(ev) && resetActivity(type !== 'htmx:sendAbort')
		);
	}

	onDocEvents(
		'htmx:beforeSwap',
		(ev) => {
			if (
				ev.detail?.target?.id !==
				'ran-booster-troubleshooting-diagnostics-region'
			) {
				return;
			}
			const d = ev.detail;
			const form = (d.requestConfig?.elt || d.elt)?.closest?.(
				'form[data-ran-booster-enhanced-mutation]'
			);
			if (form) {
				validateHtmxSwap(ev, {
					rejectFullDoc: true,
					useHref: false,
					onInvalid: () =>
						typeof htmx !== 'undefined' &&
						htmx.trigger?.(form, 'htmx:swapError', d),
				});
			}
		},
		true
	);

	onDocEvents('htmx:afterSwap htmx:afterSettle', (ev, type) => {
		const id = 'ran-booster-troubleshooting-diagnostics-region';
		if (ev.detail?.target?.id !== id) {
			return;
		}
		const reg = document.querySelector(`#${id}`);
		if (!reg) {
			return;
		}
		const swapped = type === 'htmx:afterSwap';
		if (swapped) {
			initTroubleshootingCredentialChoices(reg);
		}
		focusTroubleshootingValidationError(reg, swapped);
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
})();
