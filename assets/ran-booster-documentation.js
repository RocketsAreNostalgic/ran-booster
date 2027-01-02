// Documentation screen helper: disclosure wrapping, deep-link hash opening,
// scroll-tracked index `aria-current="location"`, and print open/restore state.
// Owns `.ran-booster-documentation` on `?page=ran-booster&tab=documentation`.
(function () {
	'use strict';

	function docSectionOf(node) {
		return (
			node?.closest?.(
				'[data-ran-booster-ui-disclosure="documentation"]'
			) ||
			node?.closest?.('.ran-booster-documentation__section') ||
			null
		);
	}

	function scrollStart(target) {
		if (typeof target?.scrollIntoView !== 'function') {
			return;
		}
		try {
			target.scrollIntoView({ block: 'start', behavior: 'instant' });
		} catch {
			// A browser without the instant behaviour rejects the option.
			target.scrollIntoView({ block: 'start' });
		}
	}

	function shellBottom() {
		const bottom = document
			.querySelector?.('.ran-admin-shell')
			?.getBoundingClientRect?.()?.bottom;
		return typeof bottom === 'number' && bottom > 0 ? bottom : 0;
	}

	function shellObstructionBottom() {
		const rootEl = document.documentElement;
		const rawOffset =
			rootEl?.style?.getPropertyValue?.('--ran-booster-shell-offset') ||
			window
				.getComputedStyle?.(rootEl)
				?.getPropertyValue?.('--ran-booster-shell-offset') ||
			'';
		const parsed = parseFloat(rawOffset);
		return Math.max(
			shellBottom(),
			Number.isFinite(parsed) && parsed > 0 ? parsed : 0
		);
	}

	function initDocumentationDeepLinks() {
		const root = document.querySelector('.ran-booster-documentation');
		if (
			!root ||
			root.dataset.ranBoosterDocumentationDeepLinksBound === 'true'
		) {
			return;
		}
		if (root.hasAttribute?.('data-ran-booster-ui-documentation')) {
			root.querySelectorAll(
				'details[data-ran-booster-documentation-section][id]'
			).forEach((details) => {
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
			scrollStart(target);
		}

		function ensureHashTargetVisible(target, seq) {
			if (!target) {
				return;
			}
			const align = () => {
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
				if (
					rect.top < topBoundary ||
					(viewportHeight > 0 && rect.top >= viewportHeight - 16)
				) {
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
			(event) => {
				const trigger = event.target.closest?.(
					'.ran-booster-ui-disclosure__header > [role="button"][aria-expanded="false"], details.ran-booster-documentation__section:not([open]) > summary'
				);
				const section = trigger?.closest(
					'.ran-booster-documentation__section'
				);
				if (!section) {
					return;
				}
				window.requestAnimationFrame(() => {
					if (section.getBoundingClientRect().top < shellBottom()) {
						scrollStart(section);
					}
				});
			},
			true
		);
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

	function openDetailsForHash(root, hash) {
		const match = getDocumentationTargetForHash(root, hash);
		const details =
			match &&
			(match.section.tagName === 'DETAILS'
				? match.section
				: match.section.querySelector(
						':scope > details[data-ran-booster-ui-disclosure-fallback]'
					));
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
		const target = (root.ownerDocument || root).getElementById(id);
		const section = docSectionOf(target);
		if (
			!section ||
			(typeof root.contains === 'function' && !root.contains(section))
		) {
			return null;
		}
		return { section, target };
	}

	function setDocumentationActiveLink(root, links, section) {
		links.forEach((link) => {
			const isCurrent =
				getDocumentationTargetForHash(
					root,
					link.getAttribute('href') || ''
				)?.section === section;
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
			window.requestAnimationFrame(() => {
				queued = false;
				if (!root.isConnected) {
					window.removeEventListener('scroll', schedule);
					window.removeEventListener('resize', schedule);
					return;
				}
				const target = root.querySelector(':target');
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
					Math.max(shellBottom(), padding)
				);
				const line = Math.min(
					window.innerHeight,
					Math.max(visibleTop, padding + margin)
				);
				const visible = sections
					.map((section, index) => ({
						section,
						index,
						rect: section.getBoundingClientRect(),
					}))
					.filter(
						(item) =>
							item.rect.bottom > visibleTop &&
							item.rect.top < window.innerHeight
					)
					.sort((a, b) => {
						const aSpans =
							a.rect.top <= line && a.rect.bottom > line;
						const bSpans =
							b.rect.top <= line && b.rect.bottom > line;
						return (
							Number(bSpans) - Number(aSpans) ||
							Math.abs(a.rect.top - line) -
								Math.abs(b.rect.top - line) ||
							a.index - b.index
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
			(event) => {
				documentationState(root, 'toggle');
				const toggled = event?.target;
				if (
					toggled?.tagName === 'DETAILS' &&
					toggled.open &&
					toggled.getAttribute?.('name') ===
						'ran-booster-documentation'
				) {
					const section = docSectionOf(toggled);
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
		window.addEventListener('beforeprint', () => {
			if (openStates) {
				return;
			}
			openStates = new Map(
				details.map((detail) => [
					detail,
					{ open: detail.open, name: detail.getAttribute('name') },
				])
			);
			details.forEach((detail) => {
				detail.removeAttribute('name');
				detail.open = true;
			});
			documentationState(root);
		});
		window.addEventListener('afterprint', () => {
			if (!openStates) {
				return;
			}
			openStates.forEach((state, detail) => {
				detail.open = state.open;
				if (state.name !== null) {
					detail.setAttribute('name', state.name);
				}
			});
			openStates = null;
			documentationState(root);
		});
	}
	window.wp.domReady(initDocumentationDeepLinks);
})();
