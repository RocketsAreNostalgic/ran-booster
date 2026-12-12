/**
 * Shared section-navigation controller for `.ran-section-navigation` tracks.
 *
 * Maintains one active controller per host via a module-scoped `WeakMap`;
 * reinitializing an already enhanced host disposes the previous controller
 * before attaching replacement listeners and indicator state.
 */

const activeControllers = new WeakMap();

/**
 * Optional geometry and focus behavior for the shared native-link navigation.
 * The consumer owns destination/current state and calls update after it commits.
 *
 * @param {HTMLElement} host Opted-in native-link track.
 * @return {{update: Function, snapshot: Function, transfer: Function, destroy: Function}|null} Controller handle, or null when host is ineligible.
 */
export function createSectionNavigation(host) {
	if (!host?.matches('.ran-section-navigation')) {
		return null;
	}
	const view = host.ownerDocument?.defaultView;
	if (!view) {
		return null;
	}
	activeControllers.get(host)?.destroy();
	let indicator;
	let owned = false;
	const reconcileIndicator = () => {
		const direct = host.querySelector(
			':scope > .ran-section-navigation__indicator'
		);
		if (direct === indicator && direct) {
			return;
		}
		indicator = direct;
		owned = !indicator;
		if (owned) {
			indicator = host.ownerDocument.createElement(
				host.matches('ul, ol') ? 'li' : 'span'
			);
			indicator.className = 'ran-section-navigation__indicator';
			indicator.setAttribute('aria-hidden', 'true');
			host.appendChild(indicator);
		}
	};
	const links = () =>
		Array.from(host.querySelectorAll(':scope > a, :scope > li > a'));
	let frame;
	let disposed = false;
	const position = (left, top, width, animate) => {
		host.classList.toggle('ran-section-navigation--moving', animate);
		host.style.setProperty('--ran-section-indicator-x', `${left}px`);
		host.style.setProperty('--ran-section-indicator-top', `${top}px`);
		host.style.setProperty('--ran-section-indicator-width', `${width}px`);
		host.classList.add('ran-section-navigation--ready');
	};
	const measure = (animate = false) => {
		if (disposed || !host.isConnected) {
			return;
		}
		const current = links().find(
			(link) => link.getAttribute('aria-current') === 'page'
		);
		if (
			!current ||
			!host.querySelector(':scope > .ran-section-navigation__indicator')
		) {
			host.classList.remove('ran-section-navigation--ready');
			return;
		}
		const track = host.getBoundingClientRect();
		const link = current.getBoundingClientRect();
		const size =
			parseFloat(
				view
					.getComputedStyle(host)
					.getPropertyValue('--ran-section-indicator-size')
			) || 2;
		position(
			link.left - track.left + host.scrollLeft - host.clientLeft,
			link.bottom - track.top + host.scrollTop - host.clientTop - size,
			link.width,
			animate
		);
	};
	const cancel = () => {
		if (frame !== undefined) {
			view.cancelAnimationFrame(frame);
			frame = undefined;
		}
	};
	const update = ({ animate = false, afterPaint = false } = {}) => {
		cancel();
		if (disposed) {
			return;
		}
		reconcileIndicator();
		const nextLinks = links();
		observedLinks
			.filter((link) => !nextLinks.includes(link))
			.forEach((link) => observer?.unobserve(link));
		nextLinks
			.filter((link) => !observedLinks.includes(link))
			.forEach((link) => observer?.observe(link));
		observedLinks = nextLinks;
		if (afterPaint) {
			// Retain the previous endpoint through a consumer's layout move.
			frame = view.requestAnimationFrame(() => {
				frame = view.requestAnimationFrame(() => {
					frame = undefined;
					measure(animate);
				});
			});
		} else {
			measure(animate);
		}
	};
	const focus = (event) => {
		if (links().includes(event.target)) {
			event.target.scrollIntoView({
				block: 'nearest',
				inline: 'nearest',
			});
		}
	};
	let observedLinks = [];
	const observer = view.ResizeObserver
		? new view.ResizeObserver(() => {
				if (frame === undefined) {
					measure();
				}
			})
		: null;
	observer?.observe(host);
	host.addEventListener('focusin', focus);
	update();
	const controller = {
		update,
		snapshot() {
			if (
				disposed ||
				!host.isConnected ||
				!indicator ||
				indicator.isConnected === false ||
				host.querySelector(
					':scope > .ran-section-navigation__indicator'
				) !== indicator
			) {
				return null;
			}
			const { left, top, width } = indicator.getBoundingClientRect();
			return { left, top, width };
		},
		transfer(previous) {
			if (
				disposed ||
				!host.isConnected ||
				!previous ||
				!Number.isFinite(previous.left) ||
				!Number.isFinite(previous.top) ||
				!Number.isFinite(previous.width)
			) {
				return;
			}
			update({ animate: true, afterPaint: true });
			const track = host.getBoundingClientRect();
			position(
				previous.left - track.left + host.scrollLeft - host.clientLeft,
				previous.top - track.top + host.scrollTop - host.clientTop,
				previous.width,
				false
			);
		},
		destroy() {
			if (disposed) {
				return;
			}
			disposed = true;
			if (activeControllers.get(host) === controller) {
				activeControllers.delete(host);
			}
			cancel();
			observer?.disconnect();
			observedLinks = [];
			host.removeEventListener('focusin', focus);
			host.classList.remove(
				'ran-section-navigation--ready',
				'ran-section-navigation--moving'
			);
			for (const property of ['x', 'top', 'width']) {
				host.style.removeProperty(
					`--ran-section-indicator-${property}`
				);
			}
			if (
				owned &&
				indicator &&
				host.querySelector(
					':scope > .ran-section-navigation__indicator'
				) === indicator
			) {
				indicator.remove();
			}
		},
	};
	activeControllers.set(host, controller);
	return controller;
}
