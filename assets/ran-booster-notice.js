// Owns static Notice creation/intent updates and stateless field-error / summary DOM helpers.
// Pure DOM updates only: announcements stay with ranBoosterAnnounce and focus stays with callers.
(function () {
	'use strict';

	const intents = ['info', 'warning', 'success', 'error', 'neutral'];
	const errAttr = 'data-error-target';
	const descAttr = 'aria-describedby';
	const sumAttr = 'data-ran-booster-field-error-summary';
	const esc = (id) =>
		typeof window.CSS?.escape === 'function' ? window.CSS.escape(id) : id;
	const targetId = (el, ind) =>
		ind?.id ||
		ind?.getAttribute?.('id') ||
		el.getAttribute?.(errAttr) ||
		'';
	const findError = (el, opts = {}) => {
		if (opts.indicator || !el) {
			return opts.indicator || null;
		}
		const id = el.getAttribute?.(errAttr) || '';
		const doc = el.ownerDocument || window.document;
		return (
			(id &&
				(doc?.getElementById?.(id) ||
					opts.scope?.querySelector?.('#' + esc(id)))) ||
			opts.fallbackIndicator ||
			null
		);
	};
	const writeText = (el, text) => {
		(el.querySelector?.('span') || el).textContent = text;
	};

	const notice = {
		create(intent, { className = '', scope = '' } = {}) {
			const doc = window.document;
			const host = doc.createElement('div');
			host.setAttribute(
				'class',
				'notice inline ran-wp-ui-notice ran-wp-ui-box-sizing' +
					(className ? ' ' + className : '')
			);
			host.setAttribute('data-ran-booster-ui-notice', '');
			if (scope) {
				host.setAttribute('data-ran-booster-ui-notice-scope', scope);
			}
			const content = doc.createElement('div');
			content.setAttribute(
				'class',
				'ran-wp-ui-text is-body-md ran-wp-ui-notice__description'
			);
			content.setAttribute('data-ran-booster-ui-notice-content', '');
			host.append(content);
			notice.setIntent(host, intent);
			return { host, content };
		},
		setIntent(host, intent) {
			if (!host || !intents.includes(intent)) {
				return false;
			}
			intents.forEach((name) =>
				host.classList.remove('is-' + name, 'notice-' + name)
			);
			host.classList.add('is-' + intent);
			if (intent !== 'neutral') {
				host.classList.add('notice-' + intent);
			}
			host.setAttribute('data-ran-booster-ui-notice-intent', intent);
			host.querySelector(':scope > .ran-wp-ui-notice__icon')?.remove();
			const source = host.ownerDocument
				.getElementById('ran-booster-notice-icons')
				?.content.querySelector(
					'[data-ran-booster-notice-icon="' + intent + '"]'
				);
			if (source) {
				const icon = source.cloneNode(true);
				icon.removeAttribute('data-ran-booster-notice-icon');
				const description = host.querySelector(
					':scope > .ran-wp-ui-notice__description'
				);
				if (description) {
					description.after(icon);
				} else {
					host.append(icon);
				}
			}
			return true;
		},
		updateDescribedBy(el, id, present, prepend = false) {
			if (!el || !id) {
				return;
			}
			const tokens = (el.getAttribute?.(descAttr) || '')
				.split(/\s+/)
				.filter((t) => t && t !== id);
			if (present) {
				tokens[prepend ? 'unshift' : 'push'](id);
			}
			if (tokens.length) {
				el.setAttribute?.(descAttr, tokens.join(' '));
			} else {
				el.removeAttribute?.(descAttr);
			}
		},
		setFieldError(el, message, opts = {}) {
			const ind = findError(el, opts);
			if (!el || !ind) {
				return false;
			}
			writeText(ind, message);
			ind.hidden = false;
			el.setAttribute?.('aria-invalid', 'true');
			notice.updateDescribedBy(el, targetId(el, ind), true, true);
			return true;
		},
		clearFieldError(el, opts = {}) {
			if (
				!el ||
				(opts.onlyIfInvalid &&
					el.getAttribute?.('aria-invalid') !== 'true')
			) {
				return false;
			}
			el.removeAttribute?.('aria-invalid');
			const ind = findError(el, opts);
			notice.updateDescribedBy(el, targetId(el, ind), false);
			if (ind) {
				writeText(ind, '');
				ind.hidden = true;
			}
			return true;
		},
		clearFieldErrors(scope) {
			scope
				?.querySelectorAll?.(`[${errAttr}]`)
				?.forEach((el) => notice.clearFieldError(el, { scope }));
		},
		clearFieldErrorSummary(container) {
			container
				?.querySelectorAll?.(`[${sumAttr}]`)
				?.forEach((node) => node.remove?.());
		},
		renderFieldErrorSummary(container, errors, opts = {}) {
			notice.clearFieldErrorSummary(container);
			const content =
				container?.querySelector?.(
					'[data-ran-booster-ui-notice-content]'
				) || container;
			const doc = content?.ownerDocument || window.document;
			if (!content || !errors?.length || !doc?.createElement) {
				return null;
			}
			const list = doc.createElement('ul');
			list.setAttribute(sumAttr, '');
			if (opts.requestField) {
				list.setAttribute(
					'data-ran-booster-ui-notice-request-field',
					''
				);
			}
			errors.forEach((entry) => {
				const item = doc.createElement('li');
				const fieldId = entry.id || entry.control?.id || '';
				const text = entry.label
					? `${entry.label}: ${entry.message}`
					: entry.message;
				if (fieldId) {
					item.setAttribute('data-field-id', fieldId);
					const link = doc.createElement('a');
					link.setAttribute('href', '#' + fieldId);
					link.textContent = text;
					if (opts.onSelect) {
						link.addEventListener('click', (e) =>
							opts.onSelect(entry, e)
						);
					}
					item.appendChild(link);
				} else {
					item.textContent = text;
				}
				list.appendChild(item);
			});
			content.appendChild(list);
			return list;
		},
		pruneFieldErrorSummary(container, fieldId) {
			let remaining = 0;
			container?.querySelectorAll?.(`[${sumAttr}]`)?.forEach((sum) => {
				[...(sum.children || [])].forEach((item) => {
					const id =
						item.getAttribute?.('data-field-id') ||
						(
							item.querySelector?.('a')?.getAttribute?.('href') ||
							''
						).replace(/^#/, '');
					if (fieldId && id === fieldId) {
						item.remove?.();
					}
				});
				remaining += (sum.children || []).length;
			});
			return remaining;
		},
	};
	window.ranBoosterNotice = notice;
})();
