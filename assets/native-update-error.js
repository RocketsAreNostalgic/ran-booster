/*
 * Native WordPress Plugins-table update-error handler.
 * Replaces only the default `wp.updates.updatePluginError` callback on Plugins
 * screens to render Booster's failure message, update the matching `tr[data-plugin]`
 * or `tr[data-slug]` row safely, and announce the failure via `wp.a11y.speak`.
 */
(function ($, window, document) {
	'use strict';

	function escapeSelectorValue(value) {
		const text = String(value);
		if ('function' === typeof window.CSS?.escape) {
			return window.CSS.escape(text);
		}
		return text.replace(/[\\"'\n\r\f\0]/g, function (character) {
			if ('\0' === character) {
				return '\uFFFD';
			}
			if (
				'\n' === character ||
				'\r' === character ||
				'\f' === character
			) {
				return '\\' + character.charCodeAt(0).toString(16) + ' ';
			}
			return '\\' + character;
		});
	}

	$(document).on('wp-plugin-updating', function (event, args) {
		const nativeError = window.wp?.updates?.updatePluginError;
		if (
			('plugins' !== window.pagenow &&
				'plugins-network' !== window.pagenow) ||
			!args ||
			'function' !== typeof nativeError ||
			args.error !== nativeError
		) {
			return;
		}

		args.error = function (response) {
			const updates = window.wp.updates;
			if (
				!updates.isValidResponse(response, 'update') ||
				updates.maybeHandleCredentialError(response, 'update-plugin')
			) {
				return;
			}

			const { __, _x, sprintf } = window.wp.i18n;
			const message = sprintf(
				/* translators: %s: Error string for a failed update. */
				__('Update failed: %s', 'ran-booster'),
				response.errorMessage
			);
			let rowSelector = '';
			if (response.plugin) {
				rowSelector =
					'tr[data-plugin="' +
					escapeSelectorValue(response.plugin) +
					'"]';
			} else if (response.slug) {
				rowSelector =
					'tr[data-slug="' +
					escapeSelectorValue(response.slug) +
					'"]';
			}
			if (rowSelector) {
				const $row = $(rowSelector);
				$row.removeClass('is-enqueued');
				const $message = $row
					.find('.update-message')
					.removeClass('updating-message notice-warning')
					.addClass('notice-error')
					.find('p')
					.html(message);

				if (response.pluginName) {
					const ariaLabel = sprintf(
						/* translators: %s: Plugin name and version. */
						_x('%s update failed.', 'plugin', 'ran-booster'),
						response.pluginName
					);
					$message.attr('aria-label', ariaLabel);
				} else {
					$message.removeAttr('aria-label');
				}
			}

			$('#wp-admin-bar-updates').removeClass('spin');
			window.wp.a11y.speak(message, 'assertive');
			$(document).trigger('wp-plugin-update-error', response);
		};
	});
})(jQuery, window, document);
