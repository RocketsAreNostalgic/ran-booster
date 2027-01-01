/**
 * Shared pure helpers for RAN Booster release-management screens (Edit/Switch
 * and Create/Connect). Exposes a frozen one-way utility namespace at
 * `window.ranBoosterReleaseShared` with no shared mutable state across callers.
 */
(() => {
	'use strict';

	const getTranslator = () =>
		(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);

	/**
	 * Map an HTMX fragment HTTP status to a localized release/branch error message.
	 *
	 * @param {number}               status     HTTP status code.
	 * @param {string}               [fallback] Fallback message for non-400/403/409 statuses.
	 * @param {{ branch?: boolean }} [options]  Whether to use branch-switch wording.
	 * @return {string} Localized error message.
	 */
	const htmxFragmentError = (
		status,
		fallback = '',
		{ branch = false } = {}
	) => {
		const __ = getTranslator();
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
	 * Normalize a same-origin HTTP(S) POST target URL; returns empty string otherwise.
	 *
	 * @param {string} rawUrl Candidate relative or absolute URL.
	 * @return {string} Normalized same-origin URL or empty string.
	 */
	const sameOriginPostUrl = (rawUrl) => {
		const trimmed = typeof rawUrl === 'string' ? rawUrl.trim() : '';
		const baseHref = trimmed ? window.location?.href : '';
		if (!baseHref) {
			return '';
		}
		try {
			const parsed = new URL(trimmed, baseHref);
			return (parsed.protocol === 'http:' ||
				parsed.protocol === 'https:') &&
				parsed.origin === window.location?.origin
				? parsed.href
				: '';
		} catch {
			return '';
		}
	};

	const normalizeHtmxValues = (body) => {
		if (!body) {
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
		if (typeof body === 'object') {
			const values = {};
			for (const [key, value] of Object.entries(body)) {
				if (value !== undefined && value !== null) {
					values[key] = String(value);
				}
			}
			return values;
		}
		return {};
	};

	/**
	 * Send a same-origin HTMX POST via `window.htmx.ajax`, validating the expected
	 * fragment marker inside `htmx:beforeSwap` before swapping into a staging host.
	 *
	 * @param {string}                                           url      Endpoint URL.
	 * @param {FormData|URLSearchParams|Record<string, unknown>} body     Form payload.
	 * @param {string}                                           selector Expected fragment selector.
	 * @param {string}                                           [marker] Optional substring guard.
	 * @return {Promise<{ ok: boolean, status: number, fragment: Element|null }>} Swapped fragment outcome.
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
		const stage = document.createElement('div');
		stage.hidden = true;
		stage.setAttribute?.('data-ran-booster-htmx-stage', '');
		(document.body || document.documentElement)?.append?.(stage);
		let status = 0;
		let swapped = false;
		const onBeforeSwap = (event) => {
			status = Number(event.detail?.xhr?.status || 0);
			const html = String(event.detail?.serverResponse || '');
			const allow =
				status >= 200 &&
				status < 300 &&
				Boolean(html) &&
				(!marker || html.includes(marker));
			event.detail.shouldSwap = allow;
			event.detail.isError = false;
			swapped = allow;
		};
		stage.addEventListener?.('htmx:beforeSwap', onBeforeSwap);
		try {
			await window.htmx.ajax('POST', targetUrl, {
				target: stage,
				swap: 'innerHTML',
				values: normalizeHtmxValues(body),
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
	 * Replace `target` children with nodes from `content`, or a fallback text node.
	 *
	 * @param {Element|null}               target     Host element to update.
	 * @param {Node|string|null|undefined} content    Source node or text.
	 * @param {string}                     [fallback] Fallback text when content is empty.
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
	 * Mount a server-rendered dialog fragment inside `host` via `window.ranBoosterOpenDialog`.
	 *
	 * @param {Element|null}            trigger   Trigger element receiving focus on close.
	 * @param {Element|null}            host      Dedicated dialog staging host.
	 * @param {Element|null}            fragment  Swapped fragment containing dialog body/footer.
	 * @param {Record<string, unknown>} [options] Dialog overrides passed to `ranBoosterOpenDialog`.
	 * @return {{ handle: object, body: Element, footer: Element|null }|null} Mounted dialog handle and slots, or null.
	 */
	const openFragmentDialog = (trigger, host, fragment, options = {}) => {
		if (!fragment || typeof window.ranBoosterOpenDialog !== 'function') {
			return null;
		}
		const body = fragment.querySelector?.('[data-ran-booster-dialog-body]');
		const footer = fragment.querySelector?.(
			'[data-ran-booster-dialog-footer]'
		);
		if (
			!body ||
			!host ||
			host === document.body ||
			host.tagName?.toUpperCase?.() === 'FORM' ||
			typeof host.replaceChildren !== 'function'
		) {
			return null;
		}
		host.replaceChildren(body, ...(footer ? [footer] : []));
		const canClose =
			typeof options.canClose === 'function'
				? () => options.canClose(body)
				: undefined;
		const attr = (name) => fragment.getAttribute?.(name) || '';
		const __ = getTranslator();
		const handle = window.ranBoosterOpenDialog(trigger, body, {
			title: options.title || attr('data-ran-booster-dialog-title'),
			description:
				options.description ??
				attr('data-ran-booster-dialog-description'),
			headerTone:
				options.headerTone ?? attr('data-ran-booster-dialog-tone'),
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

	const syncMountedPreviewSwitch = (input) => {
		const host = input?.closest?.('[data-ran-booster-ui-switch]');
		if (
			!host?.hasAttribute?.('data-ran-booster-ui-mounted') ||
			typeof CustomEvent !== 'function'
		) {
			return;
		}
		const button = host.querySelector?.('button[role="switch"]');
		if (
			!button ||
			button.getAttribute?.('aria-checked') !==
				String(Boolean(input.checked)) ||
			Boolean(button.disabled) !== Boolean(input.disabled)
		) {
			input.dispatchEvent?.(
				new CustomEvent('ran-booster:ui-switch-update', {
					bubbles: true,
				})
			);
		}
	};

	/**
	 * Update the Active/Inactive/Saving status badge paired with a preview toggle
	 * switch and synchronize any mounted `@wordpress/ui` Switch that drifted.
	 *
	 * @param {Element|null} input    Switch checkbox input.
	 * @param {boolean}      checked  Whether preview releases are active.
	 * @param {boolean}      [saving] Whether a save request is in flight.
	 */
	const syncPreviewToggleBadge = (input, checked, saving = false) => {
		syncMountedPreviewSwitch(input);
		const badge = input
			?.closest?.('.ran-booster-settings__switch-row')
			?.querySelector?.('[data-ran-booster-toggle-status]');
		if (!badge) {
			return;
		}
		const __ = getTranslator();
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
	 * Read or update a Booster disclosure host via `window.ranBoosterDisclosure` with native fallback.
	 *
	 * @param {Element|null} host Disclosure host element.
	 * @return {boolean} Whether the disclosure is currently open.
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
	 * Open or close a Booster disclosure host via `window.ranBoosterDisclosure` with native fallback.
	 *
	 * @param {Element|null} host Disclosure host element.
	 * @param {boolean}      open Desired open state.
	 */
	const setDisclosureOpen = (host, open) => {
		if (!host) {
			return;
		}
		if (window.ranBoosterDisclosure?.setOpen?.(host, open)) {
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
	 * Add or remove an ID token on an element's `aria-describedby` attribute.
	 *
	 * @param {Element|null} el              Target element.
	 * @param {string}       id              Token ID.
	 * @param {boolean}      present         Whether the token should be present.
	 * @param {boolean}      [prepend=false] Insert at start when adding.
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
