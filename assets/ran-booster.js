/* global htmx */
// Core Booster admin shell helper: HTMX eval/inline-script hardening,
// sticky header offset (`--ran-booster-shell-offset`), and `[data-ran-booster-auto-submit]` selects.
// Syncs shell offset across `resize` and HTMX swap/settle events.
(function () {
	'use strict';

	if (typeof htmx !== 'undefined' && htmx?.config) {
		htmx.config.allowEval = false;
		htmx.config.allowScriptTags = false;
	}

	window.wp.domReady(function () {
		initShellOffset();
		initAutoSubmitSelects();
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
})();
