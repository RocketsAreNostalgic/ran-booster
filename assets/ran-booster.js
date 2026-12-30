/* global DOMParser, htmx */
// Core Booster admin shell behaviors: sticky header offset (`--ran-booster-shell-offset`),
// documentation deep links, Troubleshooting/Activity pagination, provider repository
// filters, receiver setup, and HTMX hardening (`allowEval`/`allowScriptTags` disabled).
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
		initProviderTaskNavigation();
		initActivityHistoryAppend();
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
		const selector = '[data-ran-booster-receiver-tabs]';
		const parts = ['Root', 'List', 'Tab', 'Panel'];
		const mounted = new Map();

		function components() {
			const ui = window.ranBoosterUI;
			const element = window.wp?.element;
			return ui?.version === '0.26.0' &&
				parts.every((part) => ui.Tabs?.[part]) &&
				typeof element?.createElement === 'function' &&
				typeof element.createRoot === 'function' &&
				typeof element.flushSync === 'function'
				? { tabs: ui.Tabs, element }
				: null;
		}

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
			try {
				entry.flushSync(() => entry.root.unmount());
			} catch {
				// The panels are already back in the fallback.
			}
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
			const { tabs } = available;
			const { createElement, createRoot, flushSync } = available.element;
			const host = container.ownerDocument.createElement('div');
			host.className = 'ran-booster-provider-receiver__tabs-host';
			let root;
			try {
				root = createRoot(host);
			} catch {
				return false;
			}
			// A control focused before enhancement keeps focus, and its panel
			// opens selected so it stays visible.
			const focused = focusWithin(container);
			const selected = Math.max(
				0,
				panels.findIndex((panel) => panel.contains(focused))
			);
			container.before(host);
			// React owns each slot; this script owns the panel moved into it.
			const slot = (panel) => (node) => {
				if (node && panel.parentNode !== node) {
					node.appendChild(panel);
				}
			};
			try {
				flushSync(() => {
					root.render(
						createElement(
							tabs.Root,
							{ defaultValue: entries[selected][0] },
							createElement(
								tabs.List,
								{
									className:
										'ran-booster-provider-receiver__tablist',
									variant: 'minimal',
									activateOnFocus: true,
									'aria-label': label,
								},
								entries.map(([value, text]) =>
									createElement(
										tabs.Tab,
										{ key: value, value },
										text
									)
								)
							),
							entries.map(([value], index) =>
								createElement(
									tabs.Panel,
									{ key: value, value, keepMounted: true },
									createElement('div', {
										ref: slot(panels[index]),
									})
								)
							)
						)
					);
				});
			} catch {
				panels.forEach((panel) => {
					container.appendChild(panel);
					if (panel.contains(focused)) {
						panel.classList.remove('hide-if-js');
						panel.hidden = false;
					}
				});
				try {
					root.unmount();
				} catch {
					// Nothing was rendered.
				}
				host.remove();
				refocus(focused);
				return false;
			}
			const hidden = panels.filter((panel) =>
				panel.classList.contains('hide-if-js')
			);
			hidden.forEach((panel) => panel.classList.remove('hide-if-js'));
			container.hidden = true;
			mounted.set(container, { host, root, panels, hidden, flushSync });
			refocus(focused);
			return true;
		}

		function initialize(scope) {
			[...mounted.keys()]
				.filter((container) => !container.isConnected)
				.forEach(teardown);
			if (!scope?.querySelectorAll) {
				return;
			}
			const found = Array.from(scope.querySelectorAll(selector));
			if (scope.matches?.(selector)) {
				found.unshift(scope);
			}
			const available = components();
			// Script modules have run by the window load, so a page still
			// without the runtime then shows both panels.
			const settled = document.readyState === 'complete';
			found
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

		// The provider tasks set hx-history="false", so htmx takes no history
		// snapshot of this card; only a swap removes it.
		document.addEventListener?.('htmx:beforeCleanupElement', (event) =>
			teardownWithin(event.detail?.elt)
		);
		document.addEventListener?.('htmx:load', (event) =>
			initialize(event.detail?.elt || event.target)
		);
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

	function initActivityHistoryAppend() {
		const root = document.querySelector('[data-ran-booster-activity]');
		const list = root?.querySelector('[data-ran-booster-activity-list]');
		const loadOlder = root?.querySelector(
			'[data-ran-booster-activity-load-older]'
		);
		if (
			!root ||
			!list ||
			!loadOlder ||
			loadOlder.dataset.ranBoosterActivityAppendBound === 'true' ||
			!root.dataset.ranBoosterActivityFilter ||
			typeof htmx === 'undefined' ||
			typeof htmx.ajax !== 'function'
		) {
			return;
		}

		const progress = root.querySelector(
			'[data-ran-booster-activity-progress]'
		);
		const error = root.querySelector('[data-ran-booster-activity-error]');
		const announcement = root.querySelector(
			'[data-ran-booster-activity-announcement]'
		);
		const { __ } = wp.i18n;
		let inFlight = false;

		function selection() {
			return {
				activityId:
					root.querySelector('[name="activity_id"]')?.value || '',
				filter: root.dataset.ranBoosterActivityFilter || '',
				package:
					root.querySelector('[name="activity_package"]')?.value ||
					'',
				provider:
					root.querySelector('[name="activity_provider"]')?.value ||
					'',
			};
		}

		function showFailure() {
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

		function setBusy(isBusy) {
			root.setAttribute('aria-busy', isBusy ? 'true' : 'false');
			loadOlder.setAttribute('aria-busy', isBusy ? 'true' : 'false');
			loadOlder.setAttribute('aria-disabled', isBusy ? 'true' : 'false');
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

		function activityUrl(value, filter) {
			try {
				const url = new URL(value, window.location.href);
				const cursor = (url.searchParams.get('before') || '').match(
					/^v1\|([a-f0-9]{64})\|\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\|(activity|deployment)\|[1-9][0-9]*$/
				);
				return url.origin === window.location.origin &&
					url.pathname === window.location.pathname &&
					url.searchParams.get('page') === 'ran-booster' &&
					url.searchParams.get('tab') === 'troubleshooting' &&
					url.searchParams.get('panel') === 'activity' &&
					cursor?.[1] === filter
					? url
					: null;
			} catch {
				return null;
			}
		}

		loadOlder.dataset.ranBoosterActivityAppendBound = 'true';
		loadOlder.textContent = __('Load older activity', 'ran-booster');
		loadOlder.addEventListener('click', function (event) {
			if (
				event.button === 1 ||
				event.metaKey ||
				event.ctrlKey ||
				event.shiftKey
			) {
				return;
			}
			if (inFlight) {
				event.preventDefault();
				return;
			}
			const request = activityUrl(
				loadOlder.getAttribute('href'),
				root.dataset.ranBoosterActivityFilter
			);
			if (!request) {
				return;
			}
			event.preventDefault();
			inFlight = true;
			setBusy(true);
			const snapshot = selection();
			const existing = new Set(
				Array.from(
					list.querySelectorAll('[data-ran-booster-activity-row]')
				).map(function (row) {
					return row.getAttribute('data-ran-booster-activity-row');
				})
			);
			htmx.ajax('GET', request.href, {
				source: loadOlder,
				target: root,
				handler(_element, responseInfo) {
					try {
						const response = responseInfo.xhr;
						const responseUrl = activityUrl(
							response.responseURL,
							snapshot.filter
						);
						const responseDocument =
							new DOMParser().parseFromString(
								response.responseText,
								'text/html'
							);
						const responseRoots = responseDocument.querySelectorAll(
							'[data-ran-booster-activity]'
						);
						const responseRoot =
							1 === responseRoots.length
								? responseRoots[0]
								: null;
						const responseList = responseRoot?.querySelector(
							'[data-ran-booster-activity-list]'
						);
						const current = selection();
						const incomingRows = responseList
							? Array.from(
									responseList.querySelectorAll(
										'[data-ran-booster-activity-row]'
									)
								)
							: [];
						const incoming = new Set();
						const next = responseRoot?.querySelector(
							'[data-ran-booster-activity-load-older]'
						);
						const nextUrl = next
							? activityUrl(
									next.getAttribute('href'),
									snapshot.filter
								)
							: null;
						const exhausted = Boolean(
							responseRoot?.querySelector(
								'[data-ran-booster-activity-exhausted]'
							)
						);
						const validRows = exhausted
							? !responseList && !next
							: !exhausted &&
								0 < incomingRows.length &&
								25 >= incomingRows.length &&
								incomingRows.every(function (row) {
									const id = row.getAttribute(
										'data-ran-booster-activity-row'
									);
									if (
										!/^[1-9][0-9]*$/.test(id || '') ||
										existing.has(id)
									) {
										return false;
									}
									incoming.add(id);
									return (
										incoming.size ===
										incomingRows.indexOf(row) + 1
									);
								});
						if (
							200 !== response.status ||
							!root.isConnected ||
							!responseUrl ||
							request.href !== responseUrl.href ||
							!responseRoot ||
							'0' !==
								responseRoot.dataset
									.ranBoosterActivityUnavailable ||
							'1' !==
								responseRoot.dataset
									.ranBoosterActivityHasCursor ||
							responseRoot.dataset.ranBoosterActivityFilter !==
								snapshot.filter ||
							responseRoot.dataset.ranBoosterActivityProvider !==
								snapshot.provider ||
							responseRoot.dataset.ranBoosterActivityPackage !==
								snapshot.package ||
							(responseRoot.dataset.ranBoosterActivityId ||
								'') !== snapshot.activityId ||
							current.filter !== snapshot.filter ||
							current.provider !== snapshot.provider ||
							current.package !== snapshot.package ||
							current.activityId !== snapshot.activityId ||
							!validRows ||
							(next &&
								(!nextUrl ||
									nextUrl.searchParams.get('before') ===
										request.searchParams.get('before') ||
									nextUrl.searchParams.get(
										'activity_provider'
									) !==
										request.searchParams.get(
											'activity_provider'
										) ||
									nextUrl.searchParams.get(
										'activity_package'
									) !==
										request.searchParams.get(
											'activity_package'
										) ||
									nextUrl.searchParams.get('activity_id') !==
										request.searchParams.get(
											'activity_id'
										)))
						) {
							showFailure();
							return;
						}
						const hadFocus =
							loadOlder.ownerDocument?.activeElement ===
							loadOlder;
						const responseRunner = responseRoot.querySelector(
							'[data-ran-booster-activity-runner]'
						);
						if (
							!root.querySelector(
								'[data-ran-booster-activity-runner]'
							) &&
							responseRunner
						) {
							root.querySelector(
								'.ran-booster-attempt-table'
							)?.before(responseRunner);
						}
						if (!exhausted) {
							list.append(...incomingRows);
						}
						incomingRows.forEach(function (row) {
							htmx.process?.(row);
							window.ranBoosterRateLimit?.upgrade?.(row);
						});
						if (next) {
							loadOlder.setAttribute(
								'href',
								next.getAttribute('href')
							);
						} else {
							loadOlder.parentElement?.remove();
						}
						if (exhausted) {
							if (announcement) {
								announcement.setAttribute(
									'class',
									'description ran-booster-activity__exhausted'
								);
								announcement.textContent = __(
									'No older activity is available.',
									'ran-booster'
								);
								if (hadFocus) {
									announcement.setAttribute('tabindex', '-1');
									announcement.focus?.({
										preventScroll: true,
									});
								}
							}
						} else {
							if (announcement) {
								announcement.textContent = __(
									'Older activity loaded.',
									'ran-booster'
								);
							}
							if (!next && hadFocus) {
								incomingRows[0]
									?.querySelector?.(
										'a[href], button, [role="button"], summary'
									)
									?.focus?.({ preventScroll: true });
							}
						}
					} catch {
						showFailure();
					}
				},
			})
				.catch(showFailure)
				.finally(function () {
					inFlight = false;
					setBusy(false);
				});
		});
	}

	function initProviderTaskNavigation() {
		const taskRegion = document.getElementById(
			'ran-booster-provider-tasks'
		);
		const detailRegion = document.getElementById(
			'ran-booster-provider-profile-region'
		);
		if (
			!taskRegion &&
			!detailRegion?.querySelector?.('.ran-booster-repository-detail') &&
			!document
				.getElementById(
					'ran-booster-troubleshooting-diagnostics-region'
				)
				?.querySelector?.('.ran-booster-troubleshooting__tabs')
		) {
			return;
		}
		let renderedUrl = new URL(window.location.href);
		if (typeof htmx !== 'undefined' && htmx.config) {
			htmx.config.refreshOnHistoryMiss = true;
			// WordPress clears HTMX's history marker on a full admin page load.
			window.addEventListener('popstate', function (event) {
				if (event.state?.htmx) {
					return;
				}
				const destination = new URL(window.location.href);
				if (
					destination.pathname === renderedUrl.pathname &&
					destination.search !== renderedUrl.search &&
					destination.searchParams.get('page') === 'ran-booster' &&
					destination.searchParams.get('tab') ===
						renderedUrl.searchParams.get('tab')
				) {
					window.location.reload();
				}
			});
		}

		document.addEventListener(
			'click',
			function (event) {
				if (
					typeof window.htmx?.process === 'function' &&
					(event.ctrlKey || event.metaKey || event.shiftKey) &&
					(event.target?.closest?.(
						'.ran-booster-provider-task-tabs[data-ran-booster-ui-navigation="thin"] a[href][hx-get][data-ran-booster-provider-task]'
					) ||
						event.target?.closest?.(
							'.ran-booster-troubleshooting__tabs a[href][hx-get]'
						))
				) {
					event.stopPropagation();
				}
			},
			true
		);

		function currentTaskRegion() {
			return (
				document.getElementById('ran-booster-provider-tasks') ||
				document.getElementById(
					'ran-booster-provider-profile-region'
				) ||
				document.getElementById(
					'ran-booster-troubleshooting-diagnostics-region'
				)
			);
		}

		function handlesTaskRegion(event) {
			const target = event.detail?.target;
			const requestElement =
				event.detail?.requestConfig?.elt || event.detail?.elt;

			return (
				target?.id === 'ran-booster-provider-task-panel' ||
				target?.id === 'ran-booster-provider-tasks' ||
				(target?.id === 'ran-booster-provider-profile-region' &&
					Boolean(
						requestElement?.closest?.(
							'.ran-booster-repository-detail__tabs'
						)
					)) ||
				(target?.id ===
					'ran-booster-troubleshooting-diagnostics-region' &&
					Boolean(
						requestElement?.closest?.(
							'.ran-booster-troubleshooting__tabs'
						)
					))
			);
		}

		const troubleshootingRegion =
			'ran-booster-troubleshooting-diagnostics-region';
		const taskError = '[data-ran-booster-provider-task-error]';
		const guardedRegions = new WeakSet();
		let activeRequest = null;
		let repositoryNavigation;

		function repositoryTaskError(requestElement) {
			return requestElement
				?.closest?.('.ran-booster-repository-detail')
				?.querySelector?.(taskError);
		}

		function setBusy(isBusy, requestElement) {
			const region = currentTaskRegion();
			if (!region) {
				return;
			}

			const progress = region.querySelector(
				'[data-ran-booster-provider-task-progress]'
			);

			if (isBusy) {
				region.setAttribute('aria-busy', 'true');
			} else {
				region.removeAttribute('aria-busy');
			}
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
			if (isBusy) {
				for (const error of [
					region.querySelector(taskError),
					repositoryTaskError(requestElement),
				]) {
					if (error) {
						error.hidden = true;
					}
				}
			}
		}

		function showFailure(event) {
			if (!handlesTaskRegion(event)) {
				return;
			}

			if (event.detail?.xhr !== activeRequest) {
				return;
			}
			revealFailure(event.detail.requestConfig?.elt || event.detail.elt);
		}

		function revealFailure(requestElement) {
			activeRequest = null;
			setBusy(false);
			const error =
				repositoryTaskError(requestElement) ||
				currentTaskRegion()?.querySelector(taskError);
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

		function isStandaloneRegion(markup, response, region) {
			const body = response.body;
			const nodes = Array.from(body.childNodes);
			if (
				response.head.childElementCount ||
				body.firstElementChild !== region ||
				nodes.some(
					(node) =>
						node !== region &&
						node.nodeName !== '#comment' &&
						(node.nodeName !== '#text' || node.textContent.trim())
				)
			) {
				return false;
			}

			// Match the region's source boundaries. DOMParser normalizes away
			// document wrappers and can retain unclosed comments in the body.
			markup = markup.replace(/\r\n?/g, '\n').replaceAll('\0', '\uFFFD');
			const leadingComment = /\s*<!--(?:-?>|[\s\S]*?--!?>)/y;
			let start = 0;
			while (leadingComment.test(markup)) {
				start = leadingComment.lastIndex;
			}
			const opening = /\s*<([^\s/>]+)(?=[\s/>])/y;
			opening.lastIndex = start;
			const tagName = region.tagName.toLowerCase();
			if (opening.exec(markup)?.[1].toLowerCase() !== tagName) {
				return false;
			}

			let end = markup.length;
			for (let index = nodes.length - 1; ; index--) {
				while (end > 0 && /\s/.test(markup[end - 1])) {
					end--;
				}
				const node = nodes[index];
				if (node === region) {
					break;
				}
				if (node.nodeName === '#comment') {
					const terminator = markup.endsWith('--!>', end)
						? '--!>'
						: '-->';
					let comment = `<!--${node.data}${terminator}`;
					if (!node.data && !markup.endsWith(comment, end)) {
						comment = markup.endsWith('<!--->', end)
							? '<!--->'
							: '<!-->';
					}
					if (!markup.endsWith(comment, end)) {
						return false;
					}
					end -= comment.length;
				}
			}
			const closing = markup.slice(markup.lastIndexOf('<', end - 1), end);
			return (
				/^<\/([^\s/>]+)\s*>$/.exec(closing)?.[1].toLowerCase() ===
				tagName
			);
		}

		// A swap must come back holding the region it replaces. A lapsed session
		// answers 200 with the login page, and a proxy can answer 200 with its own
		// page; hx-select would swap in nothing, and a bare swap the whole page.
		// Returns 'swap' or, after cancelling the swap and its history push,
		// 'login' for a sign-in response or 'failed'.
		function checkRegionResponse(event, standalone) {
			const detail = event.detail;
			const id = detail.target?.id;
			const markup = String(detail.serverResponse ?? '');
			const response = new DOMParser().parseFromString(
				markup,
				'text/html'
			);
			const region = response.getElementById(id);
			// Diagnostics posts swap the response directly, with no hx-select.
			if (
				region &&
				(!standalone || isStandaloneRegion(markup, response, region))
			) {
				return 'swap';
			}
			detail.shouldSwap = false;
			event.preventDefault?.();
			let login = Boolean(response.getElementById('loginform'));
			try {
				login ||= new URL(
					detail.xhr?.responseURL || ''
				).pathname.endsWith('/wp-login.php');
			} catch {}
			return login ? 'login' : 'failed';
		}

		document.addEventListener('htmx:beforeRequest', function (event) {
			const target = event.detail?.target;
			const taskSwap = handlesTaskRegion(event);
			if (
				(target?.id === troubleshootingRegion || taskSwap) &&
				!guardedRegions.has(target)
			) {
				// A response that lands after its target was replaced fires only
				// on the detached node, never on document: the provider and
				// repository tabs sync separately, and the Troubleshooting tabs
				// and Diagnostics form can each outlive the other's swap.
				guardedRegions.add(target);
				target.addEventListener?.('htmx:beforeSwap', function (swap) {
					if (
						!target.isConnected &&
						(target.id === troubleshootingRegion ||
							handlesTaskRegion(swap))
					) {
						swap.detail.shouldSwap = false;
						swap.preventDefault();
					}
				});
			}
			if (taskSwap) {
				activeRequest = event.detail.xhr;
				repositoryNavigation = undefined;
				setBusy(
					true,
					event.detail.requestConfig?.elt || event.detail.elt
				);
			}
		});

		document.addEventListener(
			'htmx:beforeSwap',
			function (event) {
				const detail = event.detail;
				if (!detail?.shouldSwap) {
					return;
				}
				const taskSwap = handlesTaskRegion(event);
				const requestElement = detail.requestConfig?.elt || detail.elt;
				const diagnosticsForm =
					!taskSwap &&
					detail.target?.id === troubleshootingRegion &&
					requestElement?.closest?.(
						'form[data-ran-booster-enhanced-mutation]'
					);
				if (!taskSwap && !diagnosticsForm) {
					return;
				}
				if (taskSwap && detail.xhr !== activeRequest) {
					// Cancel the swap and history push for a superseded request.
					detail.shouldSwap = false;
					event.preventDefault?.();
					return;
				}
				const outcome = checkRegionResponse(
					event,
					Boolean(diagnosticsForm)
				);
				if (outcome === 'login') {
					if (taskSwap) {
						activeRequest = null;
						setBusy(false);
					}
					const page = new URL(window.location.href);
					page.hash = '';
					window.location.assign(
						requestElement?.getAttribute?.('href') || page.href
					);
				} else if (taskSwap) {
					if (outcome === 'swap') {
						repositoryNavigation =
							window.ranBoosterUI?.repositoryNavigation?.snapshot(
								detail.target
							);
					} else {
						revealFailure(requestElement);
					}
				} else if (outcome === 'failed') {
					// Run diagnostics clears busy controls and shows its form alert.
					htmx.trigger(diagnosticsForm, 'htmx:swapError', detail);
				}
			},
			true
		);

		document.addEventListener('htmx:afterSwap', function (event) {
			if (!handlesTaskRegion(event)) {
				return;
			}

			if (event.detail?.xhr !== activeRequest) {
				return;
			}
			activeRequest = null;
			setBusy(false);
			const region = currentTaskRegion();
			if (!region) {
				return;
			}

			window.ranBoosterUI?.repositoryNavigation?.transfer(
				region,
				repositoryNavigation
			);
			repositoryNavigation = undefined;
			renderedUrl = new URL(window.location.href);
			initProviderRepositoryFilter(region);
			const panel = region.querySelector(
				'#ran-booster-provider-task-panel'
			);
			const currentTask = panel?.dataset.ranBoosterProviderTask || '';
			let currentTab = window.ranBoosterUI?.setNavigationCurrent?.(
				region,
				currentTask
			);
			if (currentTab === undefined) {
				currentTab = null;
				region
					.querySelectorAll('.ran-booster-provider-task-tab')
					.forEach(function (tab) {
						if (!tab.dataset.ranBoosterProviderTask) {
							return;
						}
						const isCurrent =
							tab.dataset.ranBoosterProviderTask === currentTask;
						tab.classList.toggle('current', isCurrent);
						if (isCurrent) {
							tab.setAttribute('aria-current', 'page');
							currentTab = tab;
						} else {
							tab.removeAttribute('aria-current');
						}
					});
			}
			const currentRepositoryTab =
				region.querySelector(
					'.ran-booster-repository-detail__tabs [aria-current="page"]'
				) ||
				region.querySelector(
					'.ran-booster-troubleshooting__tabs [aria-current="page"]'
				);
			(currentRepositoryTab || currentTab)?.focus({
				preventScroll: true,
			});

			region.dispatchEvent(
				new CustomEvent('ran-booster:provider-tasks-ready', {
					bubbles: true,
					detail: { panel, root: region },
				})
			);
		});

		document.addEventListener('htmx:afterRequest', function (event) {
			if (
				handlesTaskRegion(event) &&
				event.detail?.xhr === activeRequest
			) {
				setBusy(false);
			}
		});

		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:swapError',
			'htmx:targetError',
			'htmx:timeout',
		].forEach(function (eventName) {
			document.addEventListener(eventName, showFailure);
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

		const initialHashSection = activateHash(window.location.hash, true);
		window.addEventListener('popstate', function () {
			activateHash(window.location.hash, false);
		});
		window.addEventListener('hashchange', function () {
			activateHash(window.location.hash, false);
		});
		links.forEach(function (link) {
			link.addEventListener('click', function () {
				activateHash(link.getAttribute('href') || '', false);
			});
		});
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

	document.addEventListener?.('htmx:afterSwap', function (event) {
		if (
			event.detail?.target?.id ===
			'ran-booster-troubleshooting-diagnostics-region'
		) {
			const region = document.querySelector(
				'#ran-booster-troubleshooting-diagnostics-region'
			);
			if (region) {
				initTroubleshootingCredentialChoices(region);
				focusTroubleshootingValidationError(region, true);
				initActivityHistoryAppend();
			}
		}
	});

	document.addEventListener?.('htmx:afterSettle', function (event) {
		if (
			event.detail?.target?.id ===
			'ran-booster-troubleshooting-diagnostics-region'
		) {
			const region = document.querySelector(
				'#ran-booster-troubleshooting-diagnostics-region'
			);
			if (region) {
				focusTroubleshootingValidationError(region, false);
			}
		}
	});

	function revealTroubleshootingDisclosure(control) {
		const disclosure = control.closest?.('details');
		if (disclosure && !disclosure.open) {
			disclosure.open = true;
		}
		const trigger = control
			.closest?.('[data-ran-booster-ui-disclosure]')
			?.querySelector?.('[role="button"]');
		if (trigger?.getAttribute?.('aria-expanded') === 'false') {
			trigger.click?.();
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
