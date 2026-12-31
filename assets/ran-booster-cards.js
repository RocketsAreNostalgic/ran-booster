// Mounts @wordpress/ui Switch, Disclosure, and Button hosts; exports ranBoosterUiMount, ranBoosterDisclosure, and ranBoosterBadge.
(function () {
	'use strict';

	if (window.ranBoosterCardsInitialized) {
		return;
	}
	window.ranBoosterCardsInitialized = true;
	const badgeIntents = [
		'none',
		'draft',
		'stable',
		'medium',
		'high',
		'informational',
	];
	window.ranBoosterBadge = {
		update(badge, label, intent) {
			if (!badge || !badgeIntents.includes(intent)) {
				return;
			}
			badgeIntents.forEach((name) =>
				badge.classList.toggle(`is-${name}-intent`, name === intent)
			);
			badge.setAttribute('data-ran-booster-badge-intent', intent);
			if (typeof label === 'string' && badge.textContent !== label) {
				badge.textContent = label;
			}
		},
	};
	const disclosureSelector = '[data-ran-booster-ui-disclosure]';
	const buttonSelector = '[data-ran-booster-ui-button]';
	const switchSelector = '[data-ran-booster-ui-switch]';
	const mounted = 'data-ran-booster-ui-mounted';
	const roots = new Map();
	const q = (el, s) => el?.querySelector(s);
	const onDoc = (ev, fn, cap) => document.addEventListener?.(ev, fn, cap);
	const hasEl = (e) =>
		typeof e?.createElement === 'function' &&
		typeof e.createRoot === 'function' &&
		typeof e.flushSync === 'function';
	let boundaryBase, ErrorBoundary;
	let boundaryRecovering = false;
	const navigationOwner =
		'.ran-booster-admin[data-ran-booster-shell-navigation]';
	const providerSelector =
		'nav.ran-booster-provider-task-tabs[data-ran-booster-ui-navigation="thin"]';
	let pointerActive = false;
	let pointerEpoch = 0;
	const activeKeys = new Map();

	function unmountRoot(root, sync = true, el = window.wp?.element) {
		if (!root) {
			return;
		}
		try {
			if (sync && typeof el?.flushSync === 'function') {
				el.flushSync(() => root.unmount());
			} else {
				root.unmount();
			}
		} catch {}
	}

	function mountRoot(container, tree, el = window.wp?.element) {
		const root = el.createRoot(container);
		if (tree !== undefined) {
			try {
				el.flushSync(() => root.render(tree));
			} catch (err) {
				unmountRoot(root, false, el);
				throw err;
			}
		}
		return root;
	}

	const slotRef = (node) => (target) => {
		if (target && node && node.parentNode !== target) {
			target.appendChild(node);
		}
	};

	window.ranBoosterUiMount = {
		resolve(name, parts = [], hooks = false) {
			const ui = window.ranBoosterUI;
			const element = window.wp?.element;
			const component = ui?.[name];
			if (
				ui?.version !== '0.26.0' ||
				!component ||
				parts.some((p) => !component[p]) ||
				!hasEl(element)
			) {
				return null;
			}
			if (!hooks) {
				return { ui, component, element };
			}
			const useState = element.useState || window.React?.useState;
			const useEffect = element.useEffect || window.React?.useEffect;
			return typeof useState === 'function' &&
				typeof useEffect === 'function'
				? { ui, component, element, useState, useEffect }
				: null;
		},
		mount: mountRoot,
		unmount: unmountRoot,
		slot: slotRef,
		observe(cfg) {
			const keys = () => cfg.maps.flatMap((m) => [...m.keys()]);
			const drop = (s) =>
				keys().forEach((el) => s?.contains?.(el) && cfg.teardown(el));
			const scan = (s) => {
				keys().forEach((el) => !el.isConnected && cfg.teardown(el));
				if (!s?.querySelectorAll) {
					return;
				}
				const found = [...s.querySelectorAll(cfg.selector)];
				if (s.matches?.(cfg.selector)) {
					found.unshift(s);
				}
				const avail = cfg.resolve();
				if (!avail && !cfg.onUnmounted) {
					return;
				}
				found.forEach((el) => {
					if (
						el.isConnected &&
						!cfg.maps.some((m) => m.has(el)) &&
						!(avail && cfg.mount(el, avail))
					) {
						cfg.onUnmounted?.(el);
					}
				});
			};
			onDoc('htmx:beforeCleanupElement', (e) => drop(e.detail?.elt));
			onDoc('htmx:load', (e) => scan(e.detail?.elt || e.target));
			onDoc('ran-booster:ui-ready', () => scan(document));
			if (cfg.historySave) {
				onDoc('htmx:beforeHistorySave', () => {
					drop(document.body);
					queueMicrotask(() => scan(document));
				});
				onDoc('htmx:historyRestore', () => scan(document));
			}
			window.addEventListener?.('load', () => scan(document));
			if (cfg.immediate) {
				scan(document);
			} else {
				window.wp?.domReady?.(() => scan(document));
			}
		},
	};

	function disclosureParts(el) {
		const host = el?.matches?.(disclosureSelector)
			? el
			: el?.closest?.(disclosureSelector) ||
				(el?.tagName === 'DETAILS' ? el : null);
		if (!host) {
			return null;
		}
		const entry = roots.get(host);
		if (entry?.disclosure) {
			return { entry };
		}
		const details =
			host.tagName === 'DETAILS'
				? host
				: q(
						host,
						`:scope > details[data-ran-booster-ui-disclosure-fallback]`
					) ||
					[...(host.children || [])].find(
						(c) => c?.tagName === 'DETAILS'
					);
		const trigger = [
			...(host.querySelectorAll?.(
				'[role="button"][aria-expanded], button[aria-expanded]'
			) || []),
		].find((n) => {
			const owner = n.closest?.(disclosureSelector);
			return !owner || owner === host;
		});
		return { details, trigger };
	}

	window.ranBoosterDisclosure = {
		isOpen(el) {
			const p = disclosureParts(el);
			if (!p) {
				return false;
			}
			if (p.entry) {
				return Boolean(p.entry.details.open);
			}
			const openOf = (d) => Boolean(d?.open || d?.hasAttribute?.('open'));
			if (p.details && !p.details.hidden) {
				return openOf(p.details);
			}
			return p.trigger
				? p.trigger.getAttribute?.('aria-expanded') === 'true'
				: openOf(p.details);
		},
		setOpen(el, open) {
			const p = disclosureParts(el);
			if (!p) {
				return false;
			}
			const next = Boolean(open);
			if (p.entry) {
				p.entry.setOpen(next);
				return true;
			}
			if (p.trigger) {
				const cur =
					p.trigger.getAttribute?.('aria-expanded') === 'true';
				if (cur !== next) {
					p.trigger.click?.();
				}
				return true;
			}
			if (!p.details) {
				return false;
			}
			if (Boolean(p.details.open) !== next) {
				p.details.open = next;
			}
			return true;
		},
	};

	function getErrorBoundary(Base) {
		if (boundaryBase !== Base) {
			boundaryBase = Base;
			ErrorBoundary = class extends Base {
				state = { failed: false };
				static getDerivedStateFromError() {
					boundaryRecovering = true;
					return { failed: true };
				}
				getSnapshotBeforeUpdate() {
					this.props.onBeforeUpdate?.();
					return null;
				}
				componentDidUpdate() {}
				componentDidCatch() {
					const { host, mount, onError } = this.props;
					onError?.();
					boundaryRecovering = false;
					const failed = roots.get(host);
					if (failed && (!mount || failed.mount === mount)) {
						queueMicrotask(() => {
							if (roots.get(host) === failed) {
								restore(host);
							}
						});
					}
				}
				render() {
					return this.state.failed ? null : this.props.children;
				}
			};
		}
		return ErrorBoundary;
	}

	function copyAttrs(el, names, props) {
		names.forEach((name) => {
			if (el.hasAttribute(name)) {
				props[name] = el.getAttribute(name);
			}
		});
	}

	function focusAfterMove(host, active, prev) {
		const ae = host.ownerDocument.activeElement;
		if (
			active?.isConnected &&
			host.contains(active) &&
			(ae === document.body || !ae || (prev && ae === prev))
		) {
			active.focus({ preventScroll: true });
		}
	}

	function restore(host) {
		const entry = roots.get(host);
		if (!entry) {
			return;
		}
		if (entry.navigation) {
			entry.sectionNavigation?.destroy();
			roots.delete(host);
			return;
		}
		const doc = host.ownerDocument;
		let active = host.contains(doc.activeElement)
			? doc.activeElement
			: null;
		if (entry.switchInput) {
			active =
				entry.mount.contains(doc.activeElement) ||
				(entry.recoveryPending && entry.recoveryFocus)
					? entry.switchInput
					: null;
			entry.fallback.hidden = false;
			entry.label.htmlFor = entry.switchInput.id;
		} else if (entry.disclosure) {
			const trigger = q(entry.mount, '[role=button]');
			if (trigger && active === trigger) {
				active = entry.summary;
			}
			if (!active && doc.activeElement === doc.body) {
				if (entry.body.contains(entry.lastFocus)) {
					active = entry.lastFocus;
				} else if (entry.lastFocusWasTrigger) {
					active = entry.summary;
				}
			}
			const meta = entry.metaSlot?.current?.firstChild || entry.meta;
			[entry.heading, meta].forEach(
				(part) => part && entry.summary.appendChild(part)
			);
			entry.details.appendChild(entry.body);
			if (entry.documentation) {
				entry.details.hidden = false;
			}
			entry.mount.removeEventListener('focusin', entry.trackFocus);
			entry.mount.removeEventListener('focusout', entry.clearFocus);
			entry.mount.replaceWith(entry.details);
			if (entry.headingId) {
				entry.heading.id = entry.headingId;
			}
		} else if (entry.button) {
			const button = q(entry.mount, 'button');
			if (button) {
				entry.button.disabled = button.disabled;
				if (active === button) {
					active = entry.button;
				}
			}
			entry.mount.replaceWith(entry.button);
		}
		unmountRoot(entry.root, false);
		entry.mount.replaceChildren();
		if (entry.disclosure) {
			entry.mount.remove();
		} else if (entry.button) {
			host.appendChild(entry.mount);
		}
		host.removeAttribute(mounted);
		roots.delete(host);
		focusAfterMove(host, active);
	}

	function restoreAll(hosts) {
		const depth = (el) => {
			let d = 0;
			for (let p = el.parentElement; p; p = p.parentElement) {
				d++;
			}
			return d;
		};
		[...hosts].sort((a, b) => depth(b) - depth(a)).forEach(restore);
	}

	function cleanup(target) {
		restoreAll(
			[...roots.keys()].filter((host) => {
				if (target === host || target.contains(host)) {
					return true;
				}
				const entry = roots.get(host);
				const slot = entry.disclosure
					? [entry.body, entry.metaSlot?.current].find(
							(el) => el && el !== target && el.contains(target)
						)
					: null;
				return !entry.navigation && !slot && host.contains(target);
			})
		);
	}

	function switchParts(host, current) {
		if (
			!host.isConnected ||
			host.tagName !== 'SPAN' ||
			!host.closest('.ran-booster-admin')
		) {
			return null;
		}
		const fallback = q(
			host,
			':scope > [data-ran-booster-ui-switch-fallback]'
		);
		const mount = q(host, ':scope > [data-ran-booster-ui-switch-mount]');
		const input = q(fallback, 'input[role="switch"]');
		const kind = host.getAttribute('data-ran-booster-ui-switch');
		const scope = input?.form?.dataset?.ranBoosterSettingsScope;
		const validKind =
			kind === 'general-preference'
				? [
						'hide_github',
						'self_update_discovery',
						'branch_sources',
						'mutable_release_auto_updates',
						'deployment_failure_emails',
						'security_advisories',
					].includes(scope) &&
					input?.name === `ran_booster[preferences][${scope}]`
				: kind === 'release-channel' &&
					input?.name === 'release_channel' &&
					Boolean(input.form);
		const label = input?.ownerDocument.getElementById(
			input.getAttribute('aria-labelledby')
		);
		if (
			host.children.length !== 2 ||
			fallback?.tagName !== 'SPAN' ||
			mount?.tagName !== 'SPAN' ||
			fallback.children.length !== 2 ||
			input?.parentElement !== fallback ||
			!q(
				fallback,
				':scope > .ran-booster-settings__switch-control[aria-hidden="true"]'
			) ||
			input?.type !== 'checkbox' ||
			!input.id ||
			!validKind ||
			label?.tagName !== 'LABEL' ||
			host.contains(label) ||
			label.closest('form') !== input.form ||
			(!current &&
				input.ownerDocument.getElementById(`${input.id}-ui`)) ||
			label.htmlFor !== (current ? `${input.id}-ui` : input.id)
		) {
			return null;
		}
		return { fallback, mount, input, label };
	}

	function switchEngaged({ fallback, mount, input, label }, current) {
		const active = input.ownerDocument.activeElement;
		return (
			label.matches(':active') ||
			(!fallback.hidden &&
				(fallback.contains(active) ||
					fallback.matches(':active') ||
					input.matches(':active'))) ||
			(current?.switchInput === input &&
				(mount.contains(active) || mount.matches(':active')))
		);
	}

	function mountSwitch(host, update, force = false) {
		const current = roots.get(host);
		if (current?.recoveryPending || (current && update !== true)) {
			return;
		}
		const parts = switchParts(host, current);
		const element = window.wp?.element;
		const Switch = window.ranBoosterUI?.Switch;
		if (!parts || !Switch || !hasEl(element) || !element.Component) {
			restore(host);
			return;
		}
		const { fallback, mount, input, label } = parts;
		if (
			!current &&
			(fallback.hidden ||
				(force !== true && switchEngaged(parts)) ||
				mount.firstChild ||
				pointerActive ||
				activeKeys.size)
		) {
			return;
		}
		const doc = input.ownerDocument;
		const focusedInput = doc.activeElement === input;
		const focusedUI = mount.contains(doc.activeElement);
		let entry = current;
		try {
			const Boundary = getErrorBoundary(element.Component);
			if (!entry) {
				entry = {
					root: element.createRoot(mount),
					host,
					mount,
					fallback,
					switchInput: input,
					label,
				};
				roots.set(host, entry);
			}
			const props = {
				id: `${input.id}-ui`,
				checked: input.checked,
				disabled: input.disabled,
				nativeButton: true,
				render: element.createElement('button', { type: 'button' }),
				onCheckedChange: (checked) => {
					if (!input.disabled) {
						input.checked = checked;
						input.dispatchEvent(
							new Event('change', { bubbles: true })
						);
					}
				},
			};
			copyAttrs(
				input,
				['aria-labelledby', 'aria-describedby', 'aria-invalid'],
				props
			);
			element.flushSync(() =>
				entry.root.render(
					element.createElement(
						Boundary,
						{
							host,
							onBeforeUpdate: () => {
								entry.focusOwned = entry.mount.contains(
									doc.activeElement
								);
							},
							onError: () => {
								entry.recoveryPending = true;
								entry.recoveryFocus = Boolean(entry.focusOwned);
							},
						},
						element.createElement(Switch, props)
					)
				)
			);
			const button = q(mount, 'button[role="switch"]');
			if (
				!button ||
				button.id !== props.id ||
				button.type !== 'button' ||
				button.hasAttribute('name') ||
				button.hasAttribute('form') ||
				q(mount, 'input[name]')
			) {
				throw new Error();
			}
			fallback.hidden = true;
			label.htmlFor = props.id;
			host.setAttribute(mounted, '');
			if (focusedInput) {
				focusAfterMove(host, button, input);
			}
		} catch {
			restore(host);
			if (focusedUI) {
				focusAfterMove(host, input);
			}
		}
	}

	function mountButton(host) {
		if (
			roots.has(host) ||
			!host.isConnected ||
			host.tagName !== 'SPAN' ||
			!host.closest('.ran-booster-admin') ||
			host.getAttribute('data-ran-booster-ui-button') !==
				'overview-presentation'
		) {
			return;
		}
		const button = q(host, '[data-ran-booster-ui-button-fallback]');
		const mount = q(host, '[data-ran-booster-ui-button-mount]');
		const element = window.wp?.element;
		const Button = window.ranBoosterUI?.Button;
		if (
			button?.tagName !== 'BUTTON' ||
			button.getAttribute('type') !== 'submit' ||
			button.parentElement !== host ||
			mount?.tagName !== 'SPAN' ||
			mount.parentElement !== host ||
			mount.firstChild ||
			!Button ||
			!hasEl(element)
		) {
			return;
		}
		const props = {
			type: 'submit',
			tone: 'neutral',
			variant: 'outline',
			disabled: button.disabled,
			focusableWhenDisabled: false,
		};
		copyAttrs(
			button,
			[
				'name',
				'value',
				'form',
				'aria-label',
				'aria-describedby',
				'id',
				'title',
			],
			props
		);
		const focused = host.ownerDocument.activeElement === button;
		mount.remove();
		let root;
		try {
			root = mountRoot(
				mount,
				element.createElement(Button, props, button.textContent),
				element
			);
			const replacement = q(mount, 'button');
			if (!replacement) {
				throw new Error();
			}
			button.replaceWith(mount);
			roots.set(host, { root, mount, button });
			host.setAttribute(mounted, '');
			if (focused) {
				focusAfterMove(host, replacement);
			}
		} catch {
			unmountRoot(root, false);
			mount.replaceChildren();
			host.appendChild(mount);
		}
	}

	function mountNavigation(host, provider) {
		if (!host?.isConnected || roots.has(host)) {
			return;
		}
		const sectionNavigation =
			window.ranBoosterUI?.createSectionNavigation?.(host);
		if (sectionNavigation) {
			roots.set(host, {
				navigation: true,
				provider,
				sectionNavigation,
			});
		}
	}

	function setNavigationCurrent(region, task) {
		const host = [...roots.keys()].find(
			(track) =>
				roots.get(track).navigation &&
				roots.get(track).provider &&
				track.isConnected &&
				region.contains(track)
		);
		if (!host) {
			return undefined;
		}
		const links = [...host.querySelectorAll(':scope > li > a')];
		links.forEach((link) => {
			const selected =
				typeof task === 'string' &&
				task !== '' &&
				link.getAttribute('data-ran-booster-provider-task') === task;
			link.classList.toggle('current', selected);
			if (selected) {
				link.setAttribute('aria-current', 'page');
			} else {
				link.removeAttribute('aria-current');
			}
		});
		roots
			.get(host)
			.sectionNavigation.update({ animate: true, afterPaint: true });
		return (
			links.find(
				(link) =>
					link.getAttribute('data-ran-booster-provider-task') === task
			) || null
		);
	}

	function mountDisclosure(host, restoreFocus = false) {
		if (
			roots.has(host) ||
			!host.isConnected ||
			!host.closest('.ran-booster-admin')
		) {
			return;
		}
		const kind = host.getAttribute('data-ran-booster-ui-disclosure');
		const documentation =
			kind === 'documentation' &&
			host.closest('.ran-booster-documentation');
		const details = q(
			host,
			':scope > details[data-ran-booster-ui-disclosure-fallback]'
		);
		const summary = q(details, ':scope > summary');
		const body = q(
			details,
			':scope > div[data-ran-booster-ui-disclosure-content]'
		);
		const remembered = details?.id
			? window.ranBoosterUI?.rememberedDisclosureStates?.[details.id]
			: undefined;
		if (typeof remembered === 'boolean') {
			details.open = remembered;
		}
		const supportedChildren =
			details &&
			[...details.childNodes].every(
				(node) =>
					node === summary ||
					node === body ||
					(node.nodeType === 3 && !node.textContent.trim())
			) &&
			details.children.length === 2 &&
			details.children[0] === summary &&
			details.children[1] === body;
		const ui = window.ranBoosterUI?.CollapsibleCard;
		const e = window.wp?.element;
		const meta = q(
			summary,
			':scope > [data-ran-booster-ui-disclosure-meta]'
		);
		const text = (n) => {
			if (n === meta || n.getAttribute?.('aria-hidden') === 'true') {
				return '';
			}
			return n.childNodes.length
				? [...n.childNodes].map(text).join('')
				: n.textContent;
		};
		const title = summary ? text(summary).replace(/\s+/g, ' ').trim() : '';
		const label = summary?.getAttribute('aria-label') || title;
		const doc = host.ownerDocument;
		if (
			(kind === 'documentation' && !documentation) ||
			!details ||
			!summary ||
			!body ||
			!supportedChildren ||
			!body.children.length ||
			!label ||
			(details.contains(doc.activeElement) &&
				!(restoreFocus && doc.activeElement === summary)) ||
			!ui?.Root ||
			!ui.Header ||
			!ui.Content ||
			!hasEl(e) ||
			!window.React?.Component
		) {
			return;
		}
		const heading = q(
			summary,
			':scope > [data-ran-booster-ui-disclosure-heading]'
		);
		const headingId = heading?.id || '';
		const mount = document.createElement('div');
		let root;
		try {
			const h = e.createElement;
			const panelRef = window.React.createRef();
			const metaSlot = {};
			let recovering = false;
			const Boundary = getErrorBoundary(window.React.Component);
			const headerProps = {
				className: 'ran-booster-ui-disclosure__header',
			};
			if (heading) {
				headerProps.render = h(
					heading.getAttribute(
						'data-ran-booster-ui-disclosure-heading'
					) || 'h4'
				);
				if (headingId) {
					headerProps.id = headingId;
					heading.removeAttribute('id');
				}
			}
			let updateOpen;
			function Disclosure() {
				const [open, setOpen] = window.React.useState(details.open);
				updateOpen = setOpen;
				return h(
					ui.Root,
					{
						className: 'ran-booster-ui-disclosure',
						open,
						onOpenChange: (next, change) => {
							details.open = next;
							if (documentation) {
								syncDocs(
									documentation,
									change?.reason === 'trigger-press' && host
								);
							} else {
								setOpen(next);
							}
						},
					},
					h(
						ui.Header,
						headerProps,
						h(
							'span',
							{
								'aria-hidden': 'true',
								ref: heading && slotRef(heading),
							},
							heading ? null : title
						),
						h('span', { className: 'screen-reader-text' }, label),
						meta
							? h('span', {
									className:
										'ran-booster-ui-disclosure__meta',
									ref: (node) => {
										metaSlot.current = node;
										if (node && !node.firstChild) {
											node.appendChild(meta);
										}
									},
								})
							: null
					),
					h(ui.Content, {
						ref: panelRef,
						keepMounted: true,
						render: h('div', {
							'data-disclosure-slot': '',
							style: { padding: 0 },
						}),
					})
				);
			}
			root = mountRoot(
				mount,
				h(
					Boundary,
					{
						host,
						mount,
						onError: () => {
							recovering = true;
						},
					},
					h(Disclosure)
				),
				e
			);
			const slots = mount.querySelectorAll('[data-disclosure-slot]');
			const slot = slots[0];
			const triggers = mount.querySelectorAll('[role="button"]');
			const trigger = triggers[0];
			const panel = panelRef.current;
			const controls = trigger?.getAttribute('aria-controls');
			const panelId = panel?.id;
			if (
				slots.length !== 1 ||
				triggers.length !== 1 ||
				trigger.tabIndex !== 0 ||
				trigger.closest(
					'[hidden], [inert], :disabled, [aria-hidden="true"], [aria-disabled="true"]'
				) ||
				trigger.getAttribute('aria-expanded') !==
					String(details.open) ||
				!mount.contains(panel) ||
				!panel?.contains(slot) ||
				panel.contains(trigger) ||
				trigger.contains(panel) ||
				(panelId &&
					(doc.getElementById(panelId) ||
						mount.querySelectorAll('#' + window.CSS.escape(panelId))
							.length !== 1)) ||
				((details.open || controls !== null) &&
					(!controls || /\s/.test(controls) || controls !== panelId))
			) {
				throw new Error();
			}
			slot.appendChild(body);
			if (documentation) {
				panel.dataset.documentationMotion = 'false';
				details.hidden = true;
				host.appendChild(mount);
			} else {
				details.replaceWith(mount);
			}
			const entry = {
				root,
				mount,
				disclosure: true,
				documentation,
				heading,
				headingId,
				meta,
				metaSlot,
				setOpen(next) {
					if (details.open !== next) {
						details.open = next;
						if (documentation) {
							syncDocs(documentation, false);
						} else {
							e.flushSync(() => updateOpen(next));
						}
					}
				},
				synchronize: (pressed, echo) => {
					if (
						!echo ||
						trigger.getAttribute('aria-expanded') !==
							String(details.open)
					) {
						panel.dataset.documentationMotion = String(pressed);
					}
					updateOpen(details.open);
				},
				details,
				summary,
				body,
				lastFocus: null,
			};
			entry.trackFocus = (event) => {
				entry.lastFocus = event.target;
				entry.lastFocusWasTrigger = event.target === trigger;
			};
			entry.clearFocus = (event) => {
				if (
					!(recovering || boundaryRecovering) &&
					(!event.relatedTarget ||
						!mount.contains(event.relatedTarget))
				) {
					entry.lastFocus = null;
					entry.lastFocusWasTrigger = false;
				}
			};
			mount.addEventListener('focusin', entry.trackFocus);
			mount.addEventListener('focusout', entry.clearFocus);
			roots.set(host, entry);
			host.setAttribute(mounted, '');
			if (restoreFocus) {
				trigger.focus({ preventScroll: true });
			}
		} catch {
			if (documentation) {
				details.hidden = false;
			}
			[heading, meta].forEach(
				(n) =>
					n && n.parentElement !== summary && summary.appendChild(n)
			);
			if (body.parentElement !== details) {
				details.appendChild(body);
			}
			unmountRoot(root, false);
			mount.remove();
			if (headingId) {
				heading.id = headingId;
			}
		}
	}

	function initialize(scope, restoredDisclosure = null) {
		queueMicrotask(() => {
			const UI = window.ranBoosterUI;
			if (UI) {
				UI.setNavigationCurrent = setNavigationCurrent;
				UI.disclosureOpenStates = () =>
					Object.fromEntries(
						[...roots.values()]
							.filter((e) => e.disclosure && e.details.id)
							.map((e) => [e.details.id, e.details.open])
					);
				UI.repositoryNavigation ??=
					UI.createRepositoryNavigationBridge?.(roots);
			}
			roots.forEach((_entry, host) => {
				if (!host.isConnected) {
					restore(host);
				}
			});
			const visit = (selector, fn) => {
				const direct = scope.closest?.(selector);
				if (direct) {
					fn(direct);
				}
				scope.querySelectorAll?.(selector).forEach(fn);
			};
			visit(disclosureSelector, (host) =>
				mountDisclosure(host, host === restoredDisclosure)
			);
			visit(switchSelector, mountSwitch);
			visit(buttonSelector, mountButton);
			const repoNav = UI?.repositoryNavigation;
			if (repoNav) {
				scope
					.querySelectorAll?.(repoNav.selector)
					.forEach(repoNav.mount);
			}
			visit(navigationOwner, (item) => {
				const header = item.previousElementSibling;
				if (header?.matches('.ran-admin-shell')) {
					mountNavigation(
						q(
							header,
							':scope > nav.ran-admin-shell__navigation:not(.ran-admin-shell__navigation--breadcrumbs)'
						),
						false
					);
				}
			});
			visit(providerSelector, (nav) => {
				if (nav.closest('.ran-booster-admin')) {
					mountNavigation(q(nav, ':scope > ul.filter-links'), true);
				}
			});
		});
	}

	const retryNavigation = () => setTimeout(() => initialize(document), 0);
	onDoc(
		'pointerdown',
		() => {
			pointerActive = true;
			pointerEpoch++;
		},
		true
	);
	const releasePointer = () => {
		const epoch = pointerEpoch;
		setTimeout(() => {
			if (epoch === pointerEpoch) {
				pointerActive = false;
			}
			initialize(document);
		}, 0);
	};
	['pointerup', 'pointercancel'].forEach((ev) =>
		onDoc(ev, releasePointer, true)
	);
	onDoc(
		'keydown',
		(event) => {
			if (event.key === 'Enter' || event.key === ' ') {
				activeKeys.set(event.key, (activeKeys.get(event.key) || 0) + 1);
			}
		},
		true
	);
	onDoc(
		'keyup',
		(event) => {
			if (event.key === 'Enter' || event.key === ' ') {
				const epoch = activeKeys.get(event.key);
				setTimeout(() => {
					if (activeKeys.get(event.key) === epoch) {
						activeKeys.delete(event.key);
					}
					initialize(document);
				}, 0);
			}
		},
		true
	);
	onDoc('focusout', retryNavigation, true);
	onDoc('htmx:afterRequest', retryNavigation);
	['ran-booster:ui-ready', 'htmx:historyRestore'].forEach((ev) =>
		onDoc(ev, () => initialize(document))
	);
	onDoc('ran-booster:ui-disclosure-update', (event) => {
		const host = event.target.closest?.(disclosureSelector);
		if (host) {
			mountDisclosure(host);
		}
	});
	function syncDocs(scope, target, echo) {
		const apply = () =>
			roots.forEach((entry, host) => {
				if (entry.documentation && scope.contains(host)) {
					entry.synchronize(target === host, echo);
				}
			});
		if (target === false) {
			apply();
		} else {
			window.wp?.element?.flushSync?.(apply);
		}
	}
	onDoc('ran-booster:documentation-state', (event) => {
		const scope = event.target;
		if (!scope.matches?.('.ran-booster-documentation')) {
			return;
		}
		syncDocs(scope, null, event.detail?.source === 'toggle');
		if (scope.dataset.ranBoosterDocumentationDeepLinksBound !== 'true') {
			initialize(scope);
		}
	});
	onDoc('ran-booster:ui-switch-update', (event) => {
		const host = event.target.closest?.(switchSelector);
		if (host) {
			mountSwitch(host, true, Boolean(event.detail?.restoreFocus));
		}
	});
	onDoc('htmx:beforeSwap', (event) => {
		if (event.detail.shouldSwap) {
			cleanup(event.detail.target);
		}
	});
	onDoc('htmx:beforeCleanupElement', (event) => cleanup(event.detail.elt));
	onDoc('htmx:beforeHistorySave', () => {
		const restoredDisclosure =
			[...roots.entries()].find(
				([host, entry]) =>
					entry.disclosure &&
					host.contains(host.ownerDocument.activeElement)
			)?.[0] || null;
		restoreAll([...roots.keys()]);
		initialize(document, restoredDisclosure);
	});
	['htmx:load', 'htmx:afterProcessNode'].forEach((ev) =>
		onDoc(ev, (event) => initialize(event.detail.elt || event.target))
	);
	window.wp?.domReady?.(() => initialize(document));
})();
