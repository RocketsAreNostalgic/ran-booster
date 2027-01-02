/**
 * Shared pure helpers for RAN Booster release-management screens (Edit/Switch
 * and Create/Connect). Exposes a frozen one-way utility namespace at
 * `window.ranBoosterReleaseShared` with no shared mutable state across callers.
 */
(() => {
	'use strict';

	const t = () =>
		(typeof wp !== 'undefined' && wp?.i18n?.__) || ((text) => text);

	const htmxFragmentError = (
		status,
		fallback = '',
		{ branch = false } = {}
	) => {
		const __ = t();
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
				.filter(([, v]) => v !== undefined && v !== null)
				.map(([k, v]) => [k, String(v)])
		);
	};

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
		const attr = (name) => fragment.getAttribute?.(name) || '';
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
			closeLabel: options.closeLabel || t()('Close', 'ran-booster'),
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

	const syncPreviewToggleBadge = (input, checked, saving = false) => {
		const host = input?.closest?.('[data-ran-booster-ui-switch]');
		if (
			host?.hasAttribute?.('data-ran-booster-ui-mounted') &&
			typeof CustomEvent === 'function'
		) {
			const btn = host.querySelector?.('button[role="switch"]');
			if (
				!btn ||
				btn.getAttribute?.('aria-checked') !==
					String(Boolean(input.checked)) ||
				Boolean(btn.disabled) !== Boolean(input.disabled)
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
		const __ = t();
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
