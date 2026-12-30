// Read-only measurement of the shared page frame (see "Page frame geometry" in
// docs/admin-composition-contract.md). Private runner helper, not CI.
export async function measurePageFrame(tab) {
	return tab.playwright.evaluate(() => {
		const rect = (element) => element?.getBoundingClientRect();
		const left = (element) =>
			element ? Math.round(rect(element).left) : null;
		const wrap = document.querySelector('.ran-booster-admin');
		const shell = document.querySelector('.ran-admin-shell');
		const title = wrap?.querySelector(
			'.ran-booster-page-heading__title, h1, h2'
		);
		if (!wrap || !shell || !title) {
			return null;
		}
		const identityHeader = title.closest('.ran-booster-identity-header');
		const headerFrame = identityHeader ?? title;
		const mark = identityHeader?.querySelector(
			':scope > .ran-booster-identity-mark'
		);
		const section = identityHeader?.closest(
			'section.ran-booster-page-shell[aria-labelledby]'
		);
		const description = wrap.querySelector(
			'.ran-booster-page-heading__description'
		);
		const notices = [
			...wrap.querySelectorAll(
				':scope > .notice, :scope > [data-ran-booster-ui-notice]'
			),
		]
			.filter((notice) => notice.offsetParent)
			.reduce((sum, notice) => sum + rect(notice).height, 0);
		const frames = [
			...wrap.querySelectorAll(
				'.ran-booster-card__surface, .ran-booster-settings-section, .ran-booster-panel'
			),
		].filter(
			(element) =>
				element.offsetParent &&
				rect(element).top >= rect(headerFrame).bottom - 1
		);
		const first = frames[0];
		let afterElement = title;
		if (identityHeader) {
			afterElement = identityHeader;
		} else if (description) {
			afterElement = description;
		}
		const after = rect(afterElement).bottom;
		const cards = [
			...wrap.querySelectorAll('.ran-booster-card__surface'),
		].filter(
			(card) =>
				card.offsetParent &&
				!card.parentElement.closest('.ran-booster-card__surface')
		);
		return {
			shellToTitle: Math.round(
				rect(headerFrame).top - rect(shell).bottom - notices
			),
			headerLeft: left(headerFrame),
			titleLeft: left(title),
			hasIdentityHeader: Boolean(identityHeader),
			hasScopedSection:
				!identityHeader ||
				section?.getAttribute('aria-labelledby') === title.id,
			markSize: mark ? Math.round(rect(mark).width) : null,
			viewportWidth: window.innerWidth,
			descriptionLeft: left(description),
			firstFrameLeft: left(first),
			tabsLeft: left(
				wrap.querySelector(
					'.ran-booster-troubleshooting__tabs, [role="tablist"]'
				)
			),
			headerToFirstFrame: first
				? Math.round(rect(first).top - after)
				: null,
			cardGaps: cards
				.slice(1)
				.map((card, index) =>
					Math.round(rect(card).top - rect(cards[index]).bottom)
				),
			cardHeadingInsets: cards.map((card) => {
				const heading = card.querySelector('h2, h3, h4');
				return heading
					? Math.round(rect(heading).top - rect(card).top)
					: null;
			}),
		};
	});
}

// Page-level checks that hold on every menu page.
export async function assertPageFrame(tab) {
	const frame = await measurePageFrame(tab);
	if (!frame) {
		throw new Error('The page has no Booster wrap, shell or title.');
	}
	const problems = [];
	if (frame.shellToTitle !== 24) {
		problems.push(`Shell to title is ${frame.shellToTitle}px, not 24px.`);
	}
	if (!frame.hasScopedSection) {
		problems.push('Identity header lacks a labelled page-shell section.');
	}
	const expectedMark = frame.viewportWidth <= 600 ? 40 : 48;
	if (frame.markSize !== null && frame.markSize !== expectedMark) {
		problems.push(`Mark is ${frame.markSize}px, not ${expectedMark}px.`);
	}
	const expectedDescriptionLeft =
		frame.hasIdentityHeader && frame.viewportWidth <= 600
			? frame.headerLeft
			: frame.titleLeft;
	if (
		frame.descriptionLeft !== null &&
		frame.descriptionLeft !== expectedDescriptionLeft
	) {
		problems.push(
			`descriptionLeft is ${frame.descriptionLeft}px but expected ${expectedDescriptionLeft}px.`
		);
	}
	for (const key of ['firstFrameLeft', 'tabsLeft']) {
		if (frame[key] !== null && frame[key] !== frame.headerLeft) {
			problems.push(
				`${key} is ${frame[key]}px but the header is at ${frame.headerLeft}px.`
			);
		}
	}
	if (frame.cardGaps.some((gap) => gap !== 24)) {
		problems.push(
			`Card gaps are ${frame.cardGaps.join(', ')}px, not 24px.`
		);
	}
	if (
		frame.cardHeadingInsets.some((inset) => inset !== null && inset !== 25)
	) {
		problems.push(
			`Card heading insets are ${frame.cardHeadingInsets.join(', ')}px, not 25px.`
		);
	}
	if (problems.length) {
		throw new Error(problems.join(' '));
	}
	return frame;
}
