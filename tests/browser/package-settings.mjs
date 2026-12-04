/**
 * CUA DOM-tab adapter for focused package-settings browser regressions.
 * These assertions inspect rendered geometry and focus, never CSS source.
 */

/* At 390px with a long branch, pass the native height to the mounted check. */
export async function assertCreateNoteFits(tab, fallbackHeight) {
	const height = await tab.playwright.evaluate(() => {
		const host = document.querySelector(
			'.ran-booster-package-settings--create [data-ran-booster-ui-disclosure="package-advanced-settings"]'
		);
		const note = host?.querySelector(
			'[data-ran-booster-ui-disclosure-meta]'
		);
		const trigger = host?.querySelector('[role="button"], summary');
		const clip = note?.closest('.ran-booster-ui-disclosure, summary');
		if (!note || !trigger || !clip) {
			throw new Error('Create disclosure or boundary is missing.');
		}
		const bounds = clip.getBoundingClientRect();
		const rect = note.getBoundingClientRect();
		const inside = rect.left >= bounds.left && rect.right <= bounds.right;
		if (note.scrollWidth > note.clientWidth || !inside) {
			throw new Error('Create disclosure note is clipped.');
		}
		return trigger.getBoundingClientRect().height;
	});
	if (fallbackHeight !== undefined) {
		assertEqual(height, fallbackHeight, 'Create header height shifted.');
	}
	return height;
}

export async function assertNavigationProgress(tab, selector, busy = false) {
	return tab.playwright.evaluate(
		({ progressSelector, isBusy }) => {
			const progress = document.querySelector(progressSelector);
			const spinner = progress?.querySelector('.spinner.is-active');
			if (!progress || !spinner) {
				throw new Error('Progress spinner is missing.');
			}
			const rect = progress.getBoundingClientRect();
			const spinnerStyle = window.getComputedStyle(spinner);
			const progressStyle = window.getComputedStyle(progress);
			if (
				rect.width <= 0 ||
				rect.height <= 0 ||
				progressStyle.display === 'none'
			) {
				throw new Error('Progress slot is not reserved.');
			}
			if ((spinnerStyle.visibility === 'visible') !== isBusy) {
				throw new Error(
					`Spinner visibility is ${spinnerStyle.visibility}; busy is ${isBusy}.`
				);
			}
			return {
				width: rect.width,
				height: rect.height,
				visibility: spinnerStyle.visibility,
			};
		},
		{ progressSelector: selector, isBusy: busy }
	);
}

export async function assertSourceRouteKeyboardRegression(
	tab,
	{
		source = 'release_asset',
		expectedCurrentId = `ran-booster-source-tab-${source}`,
		expectedNextSelector,
		expectedPreviousSelector,
	} = {}
) {
	await tab.playwright.waitForLoadState({ state: 'load' });
	await tab.playwright
		.locator(
			'[data-ran-booster-source-controls][data-ran-booster-source-tabs-bound="true"]'
		)
		.waitFor({ state: 'visible' });
	const sourceControl = tab.playwright.locator(
		`[data-ran-booster-source-choice="${source}"]`
	);
	const currentView = tab.playwright.locator(
		`span#${expectedCurrentId}[aria-current="page"]`
	);

	await sourceControl.press('Enter');
	await currentView.waitFor({ state: 'visible' });

	const afterSwap = await activeElementState(tab);
	assertEqual(afterSwap.id, expectedCurrentId, 'HTMX did not restore focus.');
	assertEqual(
		afterSwap.tagName,
		'SPAN',
		'Current source view is not a span.'
	);

	await tab.pressKey(null, 'Tab');
	const afterTab = await activeElementState(tab, expectedNextSelector);
	assert(
		afterTab.id !== expectedCurrentId &&
			afterTab.inWpBody &&
			(!expectedNextSelector || afterTab.matchesExpectedSelector),
		'Tab left the replaced settings region or reached an unexpected control.'
	);

	// tabindex=-1 supports HTMX restoration but is excluded from Tab order.
	await currentView.press('Shift+Tab');
	const afterShiftTab = await activeElementState(
		tab,
		expectedPreviousSelector
	);
	assert(
		afterShiftTab.inWpBody &&
			(!expectedPreviousSelector ||
				afterShiftTab.matchesExpectedSelector),
		'Shift+Tab did not reach the expected preceding control.'
	);

	return { afterShiftTab, afterSwap, afterTab };
}

export async function assertPackageSettingsContainment(tab) {
	await tab.playwright.waitForLoadState({ state: 'load' });
	return tab.playwright.evaluate(() => {
		const assertCondition = (condition, message) => {
			if (!condition) {
				throw new Error(message);
			}
		};
		const main = document.querySelector(
			'.ran-booster-package-settings__main'
		);
		assertCondition(main, 'Package settings main region is missing.');
		assertCondition(
			document.documentElement.scrollWidth <= window.innerWidth + 1,
			'Package page causes horizontal viewport overflow.'
		);

		const mainRect = main.getBoundingClientRect();
		const visible = (element) => {
			const style = window.getComputedStyle(element);
			const rect = element.getBoundingClientRect();
			return (
				style.display !== 'none' &&
				style.visibility !== 'hidden' &&
				rect.width > 0 &&
				rect.height > 0
			);
		};
		const boxedParent = (element) => {
			let parent = element.parentElement;
			while (
				parent &&
				window.getComputedStyle(parent).display === 'contents'
			) {
				parent = parent.parentElement;
			}
			return parent;
		};
		const assertInside = (element, label) => {
			const rect = element.getBoundingClientRect();
			const parentRect =
				boxedParent(element)?.getBoundingClientRect() || mainRect;
			assertCondition(
				rect.left >= parentRect.left - 1 &&
					rect.right <= parentRect.right + 1,
				`${label} escapes its parent region.`
			);
			assertCondition(
				element.scrollWidth <= element.clientWidth + 2,
				`${label} has horizontal overflow.`
			);
		};

		main.querySelectorAll('button, .button').forEach((button) => {
			if (visible(button)) {
				assertInside(button, `Button ${button.textContent.trim()}`);
			}
		});
		main.querySelectorAll(
			'.ran-booster-package-danger-zone__actions label'
		).forEach((label) => {
			if (visible(label)) {
				assertInside(label, `Danger label ${label.textContent.trim()}`);
			}
		});

		const reinstall = main.querySelector(
			'[data-ran-booster-settings-reinstall]'
		);
		if (reinstall && reinstall.getAttribute('aria-disabled') === 'true') {
			const reason = document.getElementById(
				reinstall.getAttribute('aria-describedby') || ''
			);
			assertCondition(
				reason?.getAttribute('role') === 'tooltip',
				'A disabled Reinstall must describe itself with a reason tooltip.'
			);
		}
		assertCondition(
			!main.querySelector('[data-ran-booster-reinstall-guidance]'),
			'The inline Reinstall guidance line is removed.'
		);

		return { mainWidth: mainRect.width, viewportWidth: window.innerWidth };
	});
}

async function activeElementState(tab, expectedSelector = '') {
	return tab.playwright.evaluate((selector) => {
		const active = document.documentElement?.ownerDocument?.activeElement;
		return {
			id: active?.id || '',
			inWpBody: Boolean(active?.closest?.('#wpbody-content')),
			matchesExpectedSelector: Boolean(
				selector && active?.matches?.(selector)
			),
			tagName: active?.tagName || '',
		};
	}, expectedSelector);
}

function assert(condition, message) {
	if (!condition) {
		throw new Error(message);
	}
}

function assertEqual(actual, expected, message) {
	assert(
		actual === expected,
		`${message} Expected ${expected}; received ${actual}.`
	);
}
