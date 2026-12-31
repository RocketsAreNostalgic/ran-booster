<?php

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Shared underline tab strip constants used by the provider overview and troubleshooting screens.
 */
final class SectionTabs {

	/** The tab strip wrapper; carries the bottom rule and the loading indicator slot. */
	public const STRIP_CLASS = 'ran-booster-provider-task-tabs';

	/** The list that carries the shared section navigation track. */
	public const LIST_CLASS = 'filter-links ran-section-navigation ran-section-navigation--thin';

	/** One tab: link, current-view span or disabled button. */
	public const TAB_CLASS = 'ran-wp-ui-box-sizing ran-wp-ui-reset-a ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-link is-unstyled ran-booster-provider-task-tab ran-section-navigation__link';
}
