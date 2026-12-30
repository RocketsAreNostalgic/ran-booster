/**
 * Dismiss, snooze, and acknowledgement persistence for Booster admin notices.
 * Owns credential expiry, background failure, development safety, and provider trust notice actions,
 * keeping trigger focus via aria-disabled while pending, announcing dismissal politely, and moving focus to the screen heading on removal.
 */
(function () {
	'use strict';

	if (window.ranBoosterNoticePreferenceInitialized) {
		return;
	}
	window.ranBoosterNoticePreferenceInitialized = true;
	const notices = [
		{
			selector: '[data-ran-booster-credential-expiry-notice]',
			config: 'ranBoosterCredentialExpiryNotice',
			mode: 'dismiss',
			modes: ['dismiss', 'snooze'],
		},
		{
			selector: '[data-ran-booster-background-failure-notice]',
			config: 'ranBoosterBackgroundFailureNotice',
			mode: 'acknowledge',
			modes: ['acknowledge'],
		},
		{
			selector: '[data-ran-booster-development-safety]',
			config: 'ranBoosterDevelopmentSafetyNotice',
			mode: 'acknowledge',
			modes: ['acknowledge'],
			rememberState: true,
		},
		{
			selector: '[data-ran-booster-core-development-notice]',
			config: 'ranBoosterCoreDevelopmentNotice',
			mode: 'acknowledge',
			modes: ['acknowledge'],
			rememberState: true,
		},
		{
			selector: '[data-ran-booster-notice-preference="provider-trust"]',
			config: 'ranBoosterProviderTrustNotice',
			mode: 'dismiss',
			modes: ['dismiss'],
			rememberState: true,
		},
	];
	const dismissedStates = new Set();
	function removeNotice(notice) {
		if (notice.contains(notice.ownerDocument?.activeElement)) {
			const heading =
				document.getElementById('ran-booster-onboarding-heading') ||
				document.getElementById('ran-booster-package-create-heading') ||
				document.getElementById('ran-booster-provider-heading') ||
				document.querySelector('#wpbody-content h1');
			if (heading) {
				heading.setAttribute('tabindex', '-1');
				heading.focus();
			}
		}
		notice.remove();
	}
	function initNotices() {
		notices.forEach(function (entry) {
			if (!window[entry.config]) {
				return;
			}
			document
				.querySelectorAll(entry.selector)
				.forEach(function (notice) {
					if (
						entry.rememberState &&
						dismissedStates.has(
							notice.dataset.ranBoosterNoticeState
						)
					) {
						removeNotice(notice);
						return;
					}
					const button = notice.querySelector('.notice-dismiss');
					if (button) {
						button.style.display = '';
						button.hidden = false;
					}
				});
		});
	}
	initNotices();
	document.addEventListener('htmx:load', initNotices);
	document.addEventListener('htmx:historyRestore', initNotices);
	const pending = new WeakSet();
	document.addEventListener(
		'click',
		function (event) {
			const button =
				event.target &&
				event.target.closest(
					'[data-ran-booster-notice-preference-mode], .notice-dismiss'
				);
			if (!button) {
				return;
			}
			const entry = notices.find(function (item) {
				return button.closest(item.selector);
			});
			const notice = entry && button.closest(entry.selector);
			const config = entry && window[entry.config];
			if (!config) {
				return;
			}
			event.preventDefault();
			event.stopImmediatePropagation();
			const mode =
				button.dataset.ranBoosterNoticePreferenceMode || entry.mode;
			if (!entry.modes.includes(mode) || pending.has(notice)) {
				return;
			}
			pending.add(notice);
			notice.setAttribute('aria-busy', 'true');
			const buttons = Array.from(
				notice.querySelectorAll(
					'[data-ran-booster-notice-preference-mode], .notice-dismiss'
				)
			);
			const rememberState = entry.rememberState === true;
			const ariaDisabled = button.getAttribute?.('aria-disabled') ?? null;
			const disabled = buttons.map(function (item) {
				return item.disabled;
			});
			buttons.forEach(function (item) {
				if (item === button) {
					item.setAttribute('aria-disabled', 'true');
				} else {
					item.disabled = true;
				}
			});
			const previousError = notice.querySelector(
				'[data-ran-booster-notice-preference-error]'
			);
			if (previousError) {
				previousError.textContent = '';
			}
			const trackedState = rememberState
				? notice.dataset.ranBoosterNoticeState
				: '';
			const body = new URLSearchParams({
				action: config.action,
				nonce: config.nonce,
				mode,
			});
			if (notice.dataset.ranBoosterNoticeState) {
				body.set('state', notice.dataset.ranBoosterNoticeState);
			}
			if (entry.config === 'ranBoosterCredentialExpiryNotice') {
				body.set('scope', notice.dataset.ranBoosterNoticeScope || '');
			}
			window
				.fetch(config.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type':
							'application/x-www-form-urlencoded; charset=UTF-8',
					},
					body: body.toString(),
				})
				.then(function (response) {
					return response.json().then(function (result) {
						if (
							!response.ok ||
							!result ||
							result.success !== true
						) {
							const message =
								result && result.data && result.data.message;
							const error = new Error();
							error.noticeMessage =
								typeof message === 'string'
									? message
									: config.errorMessage;
							throw error;
						}
						if (
							trackedState &&
							notice.dataset.ranBoosterNoticeState !==
								trackedState
						) {
							return;
						}
						if (trackedState) {
							dismissedStates.add(trackedState);
							removeNotice(notice);
							initNotices();
						} else {
							removeNotice(notice);
						}
						if (config.dismissedMessage) {
							window.ranBoosterAnnounce(
								config.dismissedMessage,
								'polite'
							);
						}
					});
				})
				.catch(function (error) {
					let message = notice.querySelector(
						'[data-ran-booster-notice-preference-error]'
					);
					if (!message) {
						message = document.createElement('p');
						message.dataset.ranBoosterNoticePreferenceError =
							'true';
						(
							notice.querySelector(
								'[data-ran-booster-ui-notice-content]'
							) || notice
						).append(message);
					}
					message.textContent =
						error.noticeMessage || config.errorMessage;
					window.ranBoosterAnnounce(message.textContent, 'assertive');
				})
				.finally(function () {
					pending.delete(notice);
					notice.removeAttribute('aria-busy');
					if (ariaDisabled === null) {
						button.removeAttribute?.('aria-disabled');
					} else {
						button.setAttribute?.('aria-disabled', ariaDisabled);
					}
					buttons.forEach(function (item, index) {
						item.disabled = disabled[index];
					});
				});
		},
		true
	);
})();
