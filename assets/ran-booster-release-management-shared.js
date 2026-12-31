/**
 * Shared pure helpers for RAN Booster release-management screens (Edit/Switch
 * and Create/Connect). Exposes a frozen one-way utility namespace at
 * `window.ranBoosterReleaseShared` with no shared mutable state across callers.
 */
(() => {
	'use strict';

	/**
	 * Parse an HTML fragment string and return the first element matching `selector`
	 * when optional `marker` text is present.
	 *
	 * @param {string} html        Raw HTML response body.
	 * @param {string} selector    CSS selector for the expected root element.
	 * @param {string} [marker=''] Optional substring guard before parsing.
	 * @return {Element|null} Matched fragment element or null.
	 */
	const parseHtmlFragment = (html, selector, marker = '') => {
		if (!html || (marker && !html.includes(marker))) {
			return null;
		}
		if (typeof document.createElement !== 'function') {
			return null;
		}
		const tpl = document.createElement('template');
		if (!('innerHTML' in tpl) || !tpl.content?.querySelector) {
			return null;
		}
		tpl.innerHTML = html;
		return tpl.content.querySelector(selector);
	};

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
		const __ =
			(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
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
		if (!trimmed) {
			return '';
		}
		try {
			const baseHref = window.location?.href;
			if (!baseHref) {
				return '';
			}
			const parsed = new URL(trimmed, baseHref);
			if (
				(parsed.protocol !== 'http:' && parsed.protocol !== 'https:') ||
				parsed.origin !== window.location?.origin
			) {
				return '';
			}
			return parsed.href;
		} catch {
			return '';
		}
	};

	/**
	 * Send a same-origin POST with `HX-Request: true` and extract the matched fragment.
	 *
	 * @param {string}                                           url      Endpoint URL.
	 * @param {FormData|URLSearchParams|Record<string, unknown>} body     Form payload.
	 * @param {string}                                           selector Expected fragment selector.
	 * @param {string}                                           [marker] Optional substring guard.
	 * @return {Promise<{ ok: boolean, status: number, fragment: Element|null }>} Parsed fragment outcome.
	 */
	const postHtmxFragment = async (url, body, selector, marker = '') => {
		const targetUrl = sameOriginPostUrl(url);
		if (!targetUrl || typeof window.fetch !== 'function') {
			return { ok: false, status: 0, fragment: null };
		}
		try {
			const headers = { 'HX-Request': 'true' };
			let requestBody = body;
			if (
				!(body instanceof FormData) &&
				!(body instanceof URLSearchParams) &&
				body &&
				typeof body === 'object'
			) {
				const params = new URLSearchParams();
				Object.entries(body).forEach(([key, value]) => {
					if (value !== undefined && value !== null) {
						params.set(key, String(value));
					}
				});
				headers['Content-Type'] =
					'application/x-www-form-urlencoded; charset=UTF-8';
				requestBody = params.toString();
			} else if (body instanceof URLSearchParams) {
				headers['Content-Type'] =
					'application/x-www-form-urlencoded; charset=UTF-8';
				requestBody = body.toString();
			}
			const response = await window.fetch(targetUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers,
				body: requestBody,
			});
			const html = await response.text().catch(() => '');
			if (!response.ok) {
				return { ok: false, status: response.status, fragment: null };
			}
			const fragment = parseHtmlFragment(html, selector, marker);
			return {
				ok: Boolean(fragment),
				status: response.status,
				fragment,
			};
		} catch {
			return { ok: false, status: 0, fragment: null };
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
	 * @param {Element|null}            fragment  Parsed fragment containing dialog body/footer.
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
		if (!body) {
			return null;
		}
		if (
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
		const __ =
			(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
		const handle = window.ranBoosterOpenDialog(trigger, body, {
			title:
				options.title ||
				fragment.getAttribute?.('data-ran-booster-dialog-title') ||
				'',
			description:
				options.description ??
				(fragment.getAttribute?.(
					'data-ran-booster-dialog-description'
				) ||
					''),
			headerTone:
				options.headerTone ??
				(fragment.getAttribute?.('data-ran-booster-dialog-tone') || ''),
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
	 * Update the Active/Inactive/Saving status badge paired with a preview toggle switch.
	 *
	 * @param {Element|null} input    Switch checkbox input.
	 * @param {boolean}      checked  Whether preview releases are active.
	 * @param {boolean}      [saving] Whether a save request is in flight.
	 */
	const syncPreviewToggleBadge = (input, checked, saving = false) => {
		const badge = input
			?.closest?.('.ran-booster-settings__switch-row')
			?.querySelector?.('[data-ran-booster-toggle-status]');
		if (!badge) {
			return;
		}
		const __ =
			(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);
		let label = __('Inactive', 'ran-booster');
		let intent = 'draft';
		if (saving) {
			label = __('Saving…', 'ran-booster');
			intent = 'informational';
		} else if (checked) {
			label = __('Active', 'ran-booster');
			intent = 'stable';
		}
		if (
			typeof window !== 'undefined' &&
			typeof window.ranBoosterBadge?.update === 'function'
		) {
			window.ranBoosterBadge.update(badge, label, intent);
			return;
		}
		badge.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
		badge.setAttribute?.('data-ran-booster-badge-intent', intent);
		if (badge.textContent !== label) {
			badge.textContent = label;
		}
	};

	window.ranBoosterReleaseShared = Object.freeze({
		parseHtmlFragment,
		htmxFragmentError,
		sameOriginPostUrl,
		postHtmxFragment,
		replaceWithFragmentChildren,
		openFragmentDialog,
		syncPreviewToggleBadge,
	});
})();
