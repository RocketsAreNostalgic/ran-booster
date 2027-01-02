/**
 * Shared pure helpers for RAN Booster release-management screens (Edit/Switch
 * and Create/Connect). Exposes a frozen one-way utility namespace at
 * `window.ranBoosterReleaseShared` with no shared mutable state across callers.
 */
(() => {
	'use strict';

	const { __ = (text) => text } =
		(typeof wp !== 'undefined' && wp?.i18n) || {};

	/**
	 * Map an HTTP status code from a release or branch HTMX fragment request to
	 * user-facing fallback error copy.
	 *
	 * @param {number}  status                 HTTP status code (0 for network/parse failure).
	 * @param {string}  [fallback='']          Custom fallback copy for non-400/403/409 failures.
	 * @param {Object}  [options={}]           Copy selection options.
	 * @param {boolean} [options.branch=false] Whether to use branch-switch phrasing.
	 * @return {string} Localized error message.
	 */
	const htmxFragmentError = (
		status,
		fallback = '',
		{ branch = false } = {}
	) => {
		if (status === 400) {
			return branch
				? __(
						'The branch switch request was invalid. No package was installed and no package settings were changed. Reload and try again.',
						'ran-booster'
					)
				: __(
						'The published release request was invalid. No package was installed or connected. Reload and try again.',
						'ran-booster'
					);
		}
		if (status === 403) {
			return branch
				? __(
						'You are not authorized to perform this branch switch. No package was installed and no package settings were changed.',
						'ran-booster'
					)
				: __(
						'You are not authorized to perform this published release operation. No package was installed or connected.',
						'ran-booster'
					);
		}
		if (status === 409) {
			return __(
				'Package settings changed after this browser page was opened. Refresh the page, review the current settings, then try again.',
				'ran-booster'
			);
		}
		return (
			fallback ||
			__(
				'Published releases could not be checked. No package was installed and no package settings were changed.',
				'ran-booster'
			)
		);
	};

	/**
	 * Resolve a relative or absolute POST URL only when it stays on the current
	 * HTTP(S) origin.
	 *
	 * @param {string} rawUrl Candidate action URL.
	 * @return {string} Resolved same-origin href, or empty string when rejected.
	 */
	const sameOriginPostUrl = (rawUrl) => {
		const trimmed = typeof rawUrl === 'string' ? rawUrl.trim() : '';
		const base = trimmed ? window.location?.href : '';
		if (!base) {
			return '';
		}
		try {
			const parsed = new URL(trimmed, base);
			return (parsed.protocol === 'http:' ||
				parsed.protocol === 'https:') &&
				parsed.origin === window.location?.origin
				? parsed.href
				: '';
		} catch {
			return '';
		}
	};

	const normalizeValues = (body) => {
		if (!body || typeof body !== 'object') {
			return {};
		}
		if (typeof FormData !== 'undefined' && body instanceof FormData) {
			return body;
		}
		if (
			typeof URLSearchParams !== 'undefined' &&
			body instanceof URLSearchParams
		) {
			return Object.fromEntries(body.entries());
		}
		return Object.fromEntries(
			Object.entries(body)
				.filter(([, value]) => value !== undefined && value !== null)
				.map(([key, value]) => [key, String(value)])
		);
	};

	/**
	 * POST form or key/value payload via HTMX into a hidden temporary stage,
	 * validate optional marker text and status, strip any script tags, and return
	 * the detached fragment matching `selector`.
	 *
	 * @param {string}                                     url         Same-origin endpoint URL.
	 * @param {FormData|URLSearchParams|Object<string, *>} body        Request parameters.
	 * @param {string}                                     selector    CSS selector for the expected root fragment.
	 * @param {string}                                     [marker=''] Optional substring that must appear in the response HTML.
	 * @return {Promise<{ok: boolean, status: number, fragment: Element|null}>} Detached fragment outcome.
	 */
	const postHtmxFragment = async (url, body, selector, marker = '') => {
		const targetUrl = sameOriginPostUrl(url);
		if (
			!targetUrl ||
			typeof window.htmx?.ajax !== 'function' ||
			typeof document.createElement !== 'function'
		) {
			return { ok: false, status: 0, fragment: null };
		}
		const values = normalizeValues(body);
		const stage = document.createElement('div');
		stage.hidden = true;
		stage.setAttribute?.('data-ran-booster-htmx-stage', '');
		(document.body || document.documentElement)?.append?.(stage);
		let status = 0;
		let swapped = false;
		const onBeforeSwap = (event) => {
			status = Number(event.detail?.xhr?.status || 0);
			const html = String(event.detail?.serverResponse || '');
			swapped =
				status >= 200 &&
				status < 300 &&
				Boolean(html) &&
				(!marker || html.includes(marker));
			event.detail.shouldSwap = swapped;
			event.detail.isError = false;
		};
		stage.addEventListener?.('htmx:beforeSwap', onBeforeSwap);
		try {
			await window.htmx.ajax('POST', targetUrl, {
				target: stage,
				swap: 'innerHTML',
				values,
				source: stage,
			});
			const fragment = swapped
				? stage.querySelector?.(selector) || null
				: null;
			fragment
				?.querySelectorAll?.('script')
				?.forEach((node) => node.remove?.());
			fragment?.remove?.();
			return {
				ok: status >= 200 && status < 300 && Boolean(fragment),
				status,
				fragment,
			};
		} catch {
			return { ok: false, status, fragment: null };
		} finally {
			stage.removeEventListener?.('htmx:beforeSwap', onBeforeSwap);
			stage.remove?.();
		}
	};

	/**
	 * Replace `target`'s children with the child nodes of a server fragment or a
	 * plain-text fallback string.
	 *
	 * @param {Element|null}        target        Container element to update.
	 * @param {Element|string|null} content       Fragment element or plain-text message.
	 * @param {string}              [fallback=''] Text used when `content` is empty.
	 */
	const replaceWithFragmentChildren = (target, content, fallback = '') => {
		if (!target) {
			return;
		}
		target.replaceChildren();
		if (content && typeof content === 'object' && content.childNodes) {
			target.append(...Array.from(content.childNodes));
			return;
		}
		const text =
			typeof content === 'string' && content.trim()
				? content.trim()
				: fallback;
		if (text) {
			target.appendChild(document.createTextNode(text));
		}
	};

	/**
	 * Stage a server-rendered dialog fragment inside an off-form `host` and open
	 * it with `window.ranBoosterOpenDialog`, clearing `host` fail-closed if the
	 * overlay cannot mount or when the dialog closes.
	 *
	 * @param {Element|null}               trigger                                Control that opened the dialog for focus restoration.
	 * @param {Element|null}               host                                   Staging host element outside forms and `document.body`.
	 * @param {Element|null}               fragment                               Fragment containing `[data-ran-booster-dialog-body]`.
	 * @param {Object}                     [options={}]                           Dialog configuration overrides.
	 * @param {string}                     [options.title]                        Explicit dialog title override.
	 * @param {string}                     [options.description]                  Explicit dialog description override.
	 * @param {string}                     [options.headerTone]                   Header tone override (`mist`, `amber`, `danger`).
	 * @param {string}                     [options.size='medium']                Dialog size preset.
	 * @param {string}                     [options.className]                    Popup CSS class name.
	 * @param {string}                     [options.closeLabel]                   Accessible label for the close button.
	 * @param {boolean}                    [options.disablePointerDismissal=true] Whether backdrop clicks are disabled.
	 * @param {function(Element): boolean} [options.canClose]                     Guard called with dialog body before closing.
	 * @param {function(): void}           [options.onClose]                      Callback invoked after host cleanup on close.
	 * @return {{handle: Object, body: Element, footer: Element|null}|null} Mounted dialog parts, or `null` when unavailable.
	 */
	const openFragmentDialog = (trigger, host, fragment, options = {}) => {
		const body = fragment?.querySelector?.(
			'[data-ran-booster-dialog-body]'
		);
		if (
			!body ||
			!host ||
			host === document.body ||
			host.tagName?.toUpperCase?.() === 'FORM' ||
			typeof host.replaceChildren !== 'function' ||
			typeof window.ranBoosterOpenDialog !== 'function'
		) {
			return null;
		}
		const footer = fragment.querySelector?.(
			'[data-ran-booster-dialog-footer]'
		);
		host.replaceChildren(body, ...(footer ? [footer] : []));
		const canClose =
			typeof options.canClose === 'function'
				? () => options.canClose(body)
				: undefined;
		const readAttr = (name) => fragment.getAttribute?.(name) || '';
		const handle = window.ranBoosterOpenDialog(trigger, body, {
			title: options.title || readAttr('data-ran-booster-dialog-title'),
			description:
				options.description ??
				readAttr('data-ran-booster-dialog-description'),
			headerTone:
				options.headerTone ?? readAttr('data-ran-booster-dialog-tone'),
			footer: footer || undefined,
			size: options.size || 'medium',
			className: options.className || 'ran-booster-switch-dialog',
			closeLabel: options.closeLabel || __('Close', 'ran-booster'),
			disablePointerDismissal: options.disablePointerDismissal ?? true,
			canClose,
			onClose() {
				host.replaceChildren();
				options.onClose?.();
			},
		});
		if (!handle) {
			host.replaceChildren();
			return null;
		}
		footer
			?.querySelectorAll?.(
				'[data-ran-booster-switch-dialog-cancel], [data-ran-booster-branch-switch-dialog-cancel]'
			)
			?.forEach((button) => {
				button.addEventListener('click', () => {
					if (!button.disabled && canClose?.() !== false) {
						handle.close();
					}
				});
			});
		return { handle, body, footer };
	};

	/**
	 * Synchronize the mounted `@wordpress/ui` Switch mirror and status badge pill
	 * for a preview-releases checkbox or radio input.
	 *
	 * @param {HTMLInputElement|null} input          Underlying channel input.
	 * @param {boolean}               checked        Whether preview/prerelease track is active.
	 * @param {boolean}               [saving=false] Whether a channel save is currently in flight.
	 */
	const syncPreviewToggleBadge = (input, checked, saving = false) => {
		const host = input?.closest?.('[data-ran-booster-ui-switch]');
		if (
			host?.hasAttribute?.('data-ran-booster-ui-mounted') &&
			typeof CustomEvent === 'function'
		) {
			const switchButton = host.querySelector?.('button[role="switch"]');
			if (
				!switchButton ||
				switchButton.getAttribute?.('aria-checked') !==
					String(Boolean(input.checked)) ||
				Boolean(switchButton.disabled) !== Boolean(input.disabled)
			) {
				input.dispatchEvent?.(
					new CustomEvent('ran-booster:ui-switch-update', {
						bubbles: true,
					})
				);
			}
		}
		const badge = input
			?.closest?.('.ran-booster-settings__switch-row')
			?.querySelector?.('[data-ran-booster-toggle-status]');
		if (!badge) {
			return;
		}
		let label = checked
			? __('Active', 'ran-booster')
			: __('Inactive', 'ran-booster');
		let intent = checked ? 'stable' : 'draft';
		if (saving) {
			label = __('Saving…', 'ran-booster');
			intent = 'informational';
		}
		if (typeof window.ranBoosterBadge?.update === 'function') {
			window.ranBoosterBadge.update(badge, label, intent);
			return;
		}
		badge.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
		badge.setAttribute?.('data-ran-booster-badge-intent', intent);
		if (badge.textContent !== label) {
			badge.textContent = label;
		}
	};

	/**
	 * Read whether a mounted `@wordpress/ui` disclosure or native `<details>`
	 * fallback is currently expanded.
	 *
	 * @param {Element|null} host Disclosure host element.
	 * @return {boolean} True when open.
	 */
	const isDisclosureOpen = (host) => {
		if (!host) {
			return false;
		}
		if (typeof window.ranBoosterDisclosure?.isOpen === 'function') {
			return window.ranBoosterDisclosure.isOpen(host);
		}
		const trigger = host.querySelector?.('[aria-expanded]');
		if (trigger) {
			return trigger.getAttribute?.('aria-expanded') === 'true';
		}
		const details = host.querySelector?.('details');
		return Boolean(details?.open || details?.hasAttribute?.('open'));
	};

	/**
	 * Expand or collapse a mounted `@wordpress/ui` disclosure or native
	 * `<details>` fallback.
	 *
	 * @param {Element|null} host Disclosure host element.
	 * @param {boolean}      open Desired expanded state.
	 */
	const setDisclosureOpen = (host, open) => {
		if (!host || window.ranBoosterDisclosure?.setOpen?.(host, open)) {
			return;
		}
		const trigger = host.querySelector?.(
			'[role="button"][aria-expanded], button[aria-expanded]'
		);
		if (trigger) {
			if ((trigger.getAttribute?.('aria-expanded') === 'true') !== open) {
				trigger.click?.();
			}
			return;
		}
		const details = host.querySelector?.('details');
		if (details) {
			details.open = Boolean(open);
		}
	};

	/**
	 * Add or remove an ID token in an element's `aria-describedby` attribute.
	 *
	 * @param {Element|null} el              Target element.
	 * @param {string}       id              Described-by element ID token.
	 * @param {boolean}      present         True to include `id`, false to remove it.
	 * @param {boolean}      [prepend=false] True to place `id` ahead of existing tokens.
	 */
	const updateDescribedBy = (el, id, present, prepend = false) => {
		if (!el || !id) {
			return;
		}
		if (typeof window.ranBoosterNotice?.updateDescribedBy === 'function') {
			window.ranBoosterNotice.updateDescribedBy(el, id, present, prepend);
			return;
		}
		const tokens = (el.getAttribute?.('aria-describedby') || '')
			.split(/\s+/)
			.filter((token) => token && token !== id);
		if (present) {
			tokens[prepend ? 'unshift' : 'push'](id);
		}
		if (tokens.length) {
			el.setAttribute?.('aria-describedby', tokens.join(' '));
		} else {
			el.removeAttribute?.('aria-describedby');
		}
	};

	window.ranBoosterReleaseShared = Object.freeze({
		htmxFragmentError,
		sameOriginPostUrl,
		postHtmxFragment,
		replaceWithFragmentChildren,
		openFragmentDialog,
		syncPreviewToggleBadge,
		isDisclosureOpen,
		setDisclosureOpen,
		updateDescribedBy,
	});
})();
