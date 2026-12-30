<?php
/**
 * Builds the Onboarding panel and Overview dashboard payloads from allowlisted admin state.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use DateTimeZone;
use LogicException;
use RAN\Activity\ActivityStore;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;
use RAN\Webhook\WebhookStateStore;
use Throwable;

/**
 * Builds the Onboarding panel, Overview dashboard, and WordPress Dashboard widget payloads from local admin state.
 *
 * @phpstan-import-type ReadinessProjection from WebhookReadiness
 * @phpstan-type UnavailableManagedRecord array{identifier: string, repository: string, provider: string, source: string}
 * @phpstan-type DashboardWidgetAlert array{id: string, severity: 'warning'|'error', message: string, action_label: string, action_context: string, url: string}
 * @phpstan-type DashboardWidgetPayload array{
 *     alerts: list<DashboardWidgetAlert>,
 *     alert_tone: 'warning'|'error'|null,
 *     inventory: array{plugins: ?int, themes: ?int},
 *     activity: array{available: bool, records: list<array{operation: string, operation_label: string, package_name: ?string, package_url: ?string, status: string, sort_at: string, time: string, time_datetime: ?string}>},
 *     overview_url: string,
 *     plugins_url: string,
 *     themes_url: string,
 *     activity_url: string,
 *     version: string
 * }
 */
final readonly class OnboardingPresenter {

	public const PRESENTATION_OPTION = GeneralPreferenceStore::OVERVIEW_PRESENTATION_OPTION;

	public function __construct(
		private ?WebhookReadiness $webhook_readiness = null,
		private ?ProviderTabLinks $provider_tab_links = null
	) {
	}

	/**
	 * @param list<array{key: string, label: string, url: string, active: bool, provider: bool}> $tabs Allowlisted admin navigation.
	 *
	 * @return array{
	 *     provider_links: list<array{label: string, url: string}>,
	 *     install_plugin_url: string,
	 *     install_theme_url: string,
	 *     portability_url: string,
	 *     documentation_url: string,
	 *     troubleshooting_url: string
	 * }
	 */
	public function build( array $tabs, string $install_plugin_url, string $install_theme_url ): array {
		$provider_links = array();
		$page_links     = array();

		foreach ( $tabs as $tab ) {
			if ( $tab['provider'] ) {
				$provider_links[] = array(
					'label' => $tab['label'],
					'url'   => $tab['url'],
				);
				continue;
			}

			$page_links[ $tab['key'] ] = $tab['url'];
		}

		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $required_page ) {
			if ( ! isset( $page_links[ $required_page ] ) ) {
				throw new LogicException( 'The onboarding panel requires every fixed admin destination.' );
			}
		}

		return array(
			'provider_links'      => $provider_links,
			'install_plugin_url'  => $install_plugin_url,
			'install_theme_url'   => $install_theme_url,
			'portability_url'     => $page_links['portability'],
			'documentation_url'   => $page_links['documentation'],
			'troubleshooting_url' => $page_links['troubleshooting'],
		);
	}

	/**
	 * @param list<array{key: string, label: string, url: string, active: bool, provider: bool}> $tabs Allowlisted admin navigation.
	 * @param array<string, mixed>|null $storage_summary Previously inspected storage state.
	 * @param array<string, array{admitted:bool,message?:?string,source_kind?:?string,source_name?:?string}> $provider_facts Local admission and selection facts.
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>}|null $credential_expiry This request's captured expiry reminders.
	 * @param array<string,array{plugin:int,theme:int}> $paused_counts Managed packages each source setting pauses.
	 * @param WebhookReadiness|null $webhook_readiness Shared stateless webhook readiness evaluator.
	 * @return array<string, mixed>
	 */
	public function build_overview( array $tabs, string $install_plugin_url, string $install_theme_url, PluginRepository $plugins, ThemeRepository $themes, ?ActivityStore $activity, ?array $storage_summary = null, array $provider_facts = array(), ?array $credential_expiry = null, array $paused_counts = array(), ?WebhookReadiness $webhook_readiness = null ): array {
		$overview         = $this->build( $tabs, $install_plugin_url, $install_theme_url );
		$choice           = get_option( self::PRESENTATION_OPTION );
		$overview['view'] = 'onboarding' === $choice ? 'onboarding' : 'dashboard';
		$inventory        = $this->load_managed_inventory( $plugins, $themes );
		$plugin_count     = $inventory['plugins'];
		$theme_count      = $inventory['themes'];
		$managed          = $inventory['managed'];
		$unavailable      = $inventory['unavailable'];
		$complete         = null !== $plugin_count && null !== $theme_count;
		if ( 'automatic' === $choice && $complete && 0 === $plugin_count && 0 === $theme_count && array() === $unavailable ) {
			$overview['view'] = 'onboarding';
		}
		$overview['provider_summaries'] = array();
		foreach ( $tabs as $tab ) {
			if ( ! $tab['provider'] ) {
				continue;
			}
			$fact                             = $provider_facts[ $tab['key'] ] ?? null;
			$overview['provider_summaries'][] = array(
				'code'        => $tab['key'],
				'label'       => $tab['label'],
				'url'         => $tab['url'],
				'admitted'    => $fact['admitted'] ?? null,
				'message'     => $fact['message'] ?? null,
				'source_kind' => $fact['source_kind'] ?? null,
				'source_name' => $fact['source_name'] ?? null,
			);
		}
		$readiness_evaluator           = $webhook_readiness ?? $this->webhook_readiness;
		$readiness_by_provider         = $this->evaluate_provider_readiness( $overview['provider_summaries'], $readiness_evaluator );
		$overview['inventory']         = array(
			'plugins'    => $plugin_count,
			'themes'     => $theme_count,
			'complete'   => $complete,
			'indicators' => $complete ? $this->package_indicators( $managed, $provider_facts, $readiness_by_provider ) : null,
		);
		$overview['activity']          = $this->load_recent_activity( $activity, $managed, 5 );
		$overview['storage_summary']   = $storage_summary;
		$overview['overview_url']      = self::admin_url_for( 'page=ran-booster&tab=overview' );
		$overview['plugins_url']       = self::admin_url_for( 'page=ran-booster-plugins' );
		$overview['themes_url']        = self::admin_url_for( 'page=ran-booster-themes' );
		$overview['activity_url']      = self::admin_url_for( 'page=ran-booster&tab=troubleshooting&panel=activity' );
		$overview['credential_expiry'] = $credential_expiry ?? array(
			'status' => 'unknown',
			'total'  => null,
			'items'  => array(),
		);
		$overview['paused']            = $this->paused_lines( $paused_counts );
		$overview['attention']         = $this->attention( $managed, $activity, $overview['credential_expiry'], $overview['activity_url'], $overview['paused'], $overview['provider_summaries'], $readiness_by_provider, $provider_facts, $overview['troubleshooting_url'], $unavailable );
		return $overview;
	}

	/**
	 * Build the strictly read-only WordPress Dashboard status widget summary from local state only.
	 *
	 * Performs zero network calls, zero cron loopbacks, and zero filesystem writes; surfaces
	 * exception-only alerts (omitted when healthy), managed inventory counts, last 3 activity rows,
	 * quick navigation links, and the tabular Booster version string.
	 *
	 * @param array{status?:string,reason_code?:string}|null $storage_summary Local storage status code only.
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>}|null $credential_expiry Local credential expiry summary.
	 * @return DashboardWidgetPayload
	 */
	public function build_dashboard_widget(
		?PluginRepository $plugins,
		?ThemeRepository $themes,
		?ActivityStore $activity = null,
		?array $storage_summary = null,
		?array $credential_expiry = null,
		?WebhookStateStore $webhook_state = null,
		string $version = ''
	): array {
		$inventory    = $this->load_managed_inventory( $plugins, $themes );
		$overview_url = self::admin_url_for( 'page=ran-booster&tab=overview' );
		$alerts       = $this->dashboard_widget_alerts( $storage_summary, $credential_expiry, $webhook_state, $overview_url, $inventory['unavailable'] );
		$alert_tone   = array() === $alerts
			? null
			: ( in_array( 'error', array_column( $alerts, 'severity' ), true ) ? 'error' : 'warning' );

		return array(
			'alerts'       => $alerts,
			'alert_tone'   => $alert_tone,
			'inventory'    => array(
				'plugins' => $inventory['plugins'],
				'themes'  => $inventory['themes'],
			),
			'activity'     => $this->load_recent_activity( $activity, $inventory['managed'], 3 ),
			'overview_url' => $overview_url,
			'plugins_url'  => self::admin_url_for( 'page=ran-booster-plugins' ),
			'themes_url'   => self::admin_url_for( 'page=ran-booster-themes' ),
			'activity_url' => self::admin_url_for( 'page=ran-booster&tab=troubleshooting&panel=activity' ),
			'version'      => trim( $version ),
		);
	}

	/**
	 * Render the WordPress Dashboard status widget partial with the prepared read-only summary.
	 *
	 * @param DashboardWidgetPayload $widget
	 */
	public function render_dashboard_widget( array $widget ): void {
		$dashboard_widget = $widget;
		require dirname( __DIR__, 2 ) . '/views/dashboard-widget.php';
	}

	/**
	 * Read local managed plugin/theme counts and unavailable managed records without failing closed on a single store.
	 *
	 * @return array{plugins: ?int, themes: ?int, managed: list<array{0:'plugin'|'theme',1:Package}>, unavailable: array<'plugin'|'theme', non-empty-list<UnavailableManagedRecord>>}
	 */
	private function load_managed_inventory( ?PluginRepository $plugins, ?ThemeRepository $themes ): array {
		$plugin_count = null;
		$theme_count  = null;
		$managed      = array();
		$unavailable  = array();
		if ( null !== $plugins ) {
			try {
				$managed_plugins = $plugins->all_booster_plugins();
				$plugin_count    = count( $managed_plugins );
				foreach ( $managed_plugins as $package ) {
					$managed[] = array( 'plugin', $package );
				}
			} catch ( Throwable ) {
				$plugin_count = null;
			}
		}
		if ( null !== $themes ) {
			try {
				$managed_themes = $themes->all_booster_themes();
				$theme_count    = count( $managed_themes );
				foreach ( $managed_themes as $package ) {
					$managed[] = array( 'theme', $package );
				}
			} catch ( Throwable ) {
				$theme_count = null;
			}
		}
		foreach ( array( array( 'plugin', $plugins ), array( 'theme', $themes ) ) as list( $type, $repository ) ) {
			if ( null === $repository ) {
				continue;
			}
			try {
				$records = $repository->unavailable_managed_records();
				if ( array() !== $records ) {
					$unavailable[ $type ] = $records;
				}
			} catch ( Throwable ) {
				continue;
			}
		}

		return array(
			'plugins'     => $plugin_count,
			'themes'      => $theme_count,
			'managed'     => $managed,
			'unavailable' => $unavailable,
		);
	}

	/**
	 * Read the newest local activity records formatted for Overview and Dashboard widget display.
	 *
	 * @param list<array{0:'plugin'|'theme',1:Package}> $managed
	 * @return array{available: bool, records: list<array{operation: string, operation_label: string, package_name: ?string, package_url: ?string, status: string, sort_at: string, time: string, time_datetime: ?string}>}
	 */
	private function load_recent_activity( ?ActivityStore $activity, array $managed, int $limit ): array {
		try {
			$history = $activity?->activity_history( array(), null, $limit );
			if ( null === $history || ! $history['available'] ) {
				return array(
					'available' => false,
					'records'   => array(),
				);
			}
			$package_lookup = $this->managed_package_lookup( $managed );
			$records        = array();
			foreach ( array_slice( $history['records'], 0, $limit ) as $record ) {
				$operation       = is_string( $record['operation'] ?? null ) ? $record['operation'] : '';
				$reason          = is_string( $record['reason'] ?? null ) ? $record['reason'] : null;
				$status          = DeploymentOutcome::display_state( (string) ( $record['status'] ?? '' ), $reason );
				$sort_at         = is_string( $record['sort_at'] ?? null ) ? $record['sort_at'] : '';
				$formatted_time  = self::format_site_datetime( $sort_at );
				$package_context = self::activity_package_context( $record, $package_lookup );
				$records[]       = array(
					'operation'       => $operation,
					'operation_label' => self::activity_operation_label( $operation, $status, $reason ),
					'package_name'    => $package_context['name'],
					'package_url'     => $package_context['url'],
					'status'          => $status,
					'sort_at'         => $sort_at,
					'time'            => $formatted_time['display'] ?? '',
					'time_datetime'   => $formatted_time['datetime'],
				);
			}

			return array(
				'available' => true,
				'records'   => $records,
			);
		} catch ( Throwable ) {
			return array(
				'available' => false,
				'records'   => array(),
			);
		}
	}

	/**
	 * Assemble exception-only alerts for the WordPress Dashboard widget using closed codes only.
	 *
	 * @param array{status?:string,reason_code?:string}|null $storage_summary
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>}|null $credential_expiry
	 * @param array<'plugin'|'theme', non-empty-list<UnavailableManagedRecord>> $unavailable
	 * @return list<DashboardWidgetAlert>
	 */
	private function dashboard_widget_alerts(
		?array $storage_summary,
		?array $credential_expiry,
		?WebhookStateStore $webhook_state,
		string $overview_url,
		array $unavailable
	): array {
		$alerts         = array();
		$storage_status = is_string( $storage_summary['status'] ?? null ) ? $storage_summary['status'] : '';
		$storage_reason = is_string( $storage_summary['reason_code'] ?? null ) ? $storage_summary['reason_code'] : '';
		$storage_broken = in_array( $storage_status, array( 'storage_needs_attention', 'unsupported', 'unavailable' ), true )
			|| ( 'manual_required' === $storage_status && in_array( $storage_reason, array( 'configured_path_invalid', 'storage_key_present_without_path', 'storage_key_unavailable' ), true ) )
			|| ( null === $storage_summary && 'unavailable' === ( $credential_expiry['status'] ?? null ) );

		if ( $storage_broken ) {
			$alerts[] = array(
				'id'             => 'storage_unavailable',
				'severity'       => 'error',
				'message'        => __( 'Secure credential storage is unavailable.', 'ran-booster' ),
				'action_label'   => __( 'Review', 'ran-booster' ),
				'action_context' => __( 'secure credential storage', 'ran-booster' ),
				'url'            => self::admin_url_for( 'page=ran-booster-settings' ) . '#ran-booster-storage',
			);
		}

		if ( is_array( $credential_expiry ) && 'captured' === $credential_expiry['status'] && array() !== $credential_expiry['items'] ) {
			$expired_items  = array();
			$expiring_items = array();
			foreach ( $credential_expiry['items'] as $item ) {
				if ( 'expired' === $item['stage'] ) {
					$expired_items[] = $item;
				} else {
					$expiring_items[] = $item;
				}
			}
			if ( array() !== $expired_items ) {
				$count    = count( $expired_items );
				$alerts[] = array(
					'id'             => 'credential_expired',
					'severity'       => 'error',
					/* translators: %d: number of expired credentials. */
					'message'        => sprintf( _n( '%d credential expired.', '%d credentials expired.', $count, 'ran-booster' ), $count ),
					'action_label'   => __( 'Review', 'ran-booster' ),
					'action_context' => __( 'expired credentials', 'ran-booster' ),
					'url'            => self::dashboard_credential_alert_url( $expired_items, $overview_url ),
				);
			}
			if ( array() !== $expiring_items ) {
				$count    = count( $expiring_items );
				$alerts[] = array(
					'id'             => 'credential_expiring',
					'severity'       => 'warning',
					/* translators: %d: number of expiring credentials. */
					'message'        => sprintf( _n( '%d credential expiring soon.', '%d credentials expiring soon.', $count, 'ran-booster' ), $count ),
					'action_label'   => __( 'Review', 'ran-booster' ),
					'action_context' => __( 'expiring credentials', 'ran-booster' ),
					'url'            => self::dashboard_credential_alert_url( $expiring_items, $overview_url ),
				);
			}
		}

		$webhook_alert = $this->dashboard_webhook_rejection_alert( $webhook_state );
		if ( null !== $webhook_alert ) {
			$alerts[] = $webhook_alert;
		}
		foreach ( $unavailable as $type => $records ) {
			$count    = count( $records );
			$alerts[] = array(
				'id'             => 'unavailable_' . $type . 's',
				'severity'       => 'warning',
				/* translators: %d: number of missing or unreadable managed plugins or themes. */
				'message'        => sprintf( 'plugin' === $type ? _n( '%d managed plugin is missing or unreadable.', '%d managed plugins are missing or unreadable.', $count, 'ran-booster' ) : _n( '%d managed theme is missing or unreadable.', '%d managed themes are missing or unreadable.', $count, 'ran-booster' ), $count ),
				'action_label'   => __( 'Review', 'ran-booster' ),
				'action_context' => 'plugin' === $type ? __( 'unavailable managed plugins', 'ran-booster' ) : __( 'unavailable managed themes', 'ran-booster' ),
				'url'            => self::unavailable_package_url( $type, $records ),
			);
		}

		return $alerts;
	}

	/**
	 * Build one safe review destination for grouped dashboard credential expiry alerts.
	 *
	 * @param list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}> $items
	 */
	private static function dashboard_credential_alert_url( array $items, string $fallback_url ): string {
		$first_url = trim( $items[0]['url'] ?? '' );
		if ( 1 === count( $items ) ) {
			return '' !== $first_url ? $first_url : $fallback_url;
		}
		$providers = array();
		foreach ( $items as $item ) {
			$provider_key               = is_string( $item['provider'] ?? null ) && '' !== trim( $item['provider'] )
				? trim( $item['provider'] )
				: $item['provider_label'];
			$providers[ $provider_key ] = true;
		}
		if ( 1 === count( $providers ) && '' !== $first_url ) {
			return self::credential_list_url( $first_url );
		}

		return $fallback_url;
	}

	/**
	 * Project any active (non-superseded) retained webhook rejection into one closed-code warning item.
	 *
	 * @return array{id: string, severity: 'warning', message: string, action_label: string, action_context: string, url: string}|null
	 */
	private function dashboard_webhook_rejection_alert( ?WebhookStateStore $webhook_state ): ?array {
		if ( null === $webhook_state ) {
			return null;
		}
		try {
			$rejections = $webhook_state->all_rejections();
			if ( array() === $rejections ) {
				return null;
			}
			$records = $webhook_state->all();
		} catch ( Throwable ) {
			return null;
		}

		$active = array();
		foreach ( $rejections as $provider_code => $rejection ) {
			if ( ! in_array( $rejection['reason'], WebhookRejected::REASONS, true ) ) {
				continue;
			}
			if ( WebhookStateStore::rejection_superseded( $records, $provider_code, $rejection['rejected_at'] ) ) {
				continue;
			}
			$active[ $provider_code ] = $rejection;
		}
		if ( array() === $active ) {
			return null;
		}

		$providers = array_keys( $active );
		usort(
			$providers,
			static function ( string $left, string $right ) use ( $active ): int {
				$time_order = WebhookStateStore::compare_timestamps( $active[ $right ]['rejected_at'], $active[ $left ]['rejected_at'] );

				return 0 !== $time_order ? $time_order : strcmp( $left, $right );
			}
		);
		$latest_provider = $providers[0];
		$latest_reason   = $active[ $latest_provider ]['reason'];
		$count           = count( $providers );
		$message         = 1 === $count
			/* translators: %s: closed webhook rejection reason code. */
			? sprintf( __( 'Webhook rejected (%s).', 'ran-booster' ), $latest_reason )
			/* translators: 1: number of providers with rejected webhooks, 2: latest closed webhook rejection reason code. */
			: sprintf( __( '%1$d providers rejected webhooks (%2$s).', 'ran-booster' ), $count, $latest_reason );
		try {
			$normalized_provider = ProviderCode::parse( $latest_provider )->value;
			$provider_available  = null === $this->provider_tab_links || $this->provider_tab_links->available( $normalized_provider );
		} catch ( InvalidProviderCode ) {
			$normalized_provider = '';
			$provider_available  = false;
		}
		$action_label   = __( 'Review', 'ran-booster' );
		$action_context = __( 'rejected webhooks', 'ran-booster' );
		if ( $provider_available ) {
			$review_url = self::admin_url_for( 'page=ran-booster&tab=' . rawurlencode( $normalized_provider ) . '&panel=push-to-deploy' );
		} else {
			$target = PackageStatusProjection::unavailable_provider_restore_target(
				$latest_provider,
				null,
				AdminRoutes::admin_url(),
				current_user_can( 'manage_options' )
			);
			if ( 'plugins' === $target['kind'] && '' !== $target['url'] ) {
				$action_label   = __( 'Open Plugins', 'ran-booster' );
				$action_context = '';
				$review_url     = $target['url'];
			} elseif ( '' !== $target['url'] ) {
				$review_url = $target['url'];
			} else {
				$review_url = self::admin_url_for(
					in_array( $latest_reason, DeploymentCoordinator::REJECTED_DELIVERY_REASONS, true )
						? 'page=ran-booster&tab=troubleshooting&panel=activity'
						: 'page=ran-booster&tab=troubleshooting&panel=installation'
				);
			}
		}

		return array(
			'id'             => 'webhook_rejected',
			'severity'       => 'warning',
			'message'        => $message,
			'action_label'   => $action_label,
			'action_context' => $action_context,
			'url'            => $review_url,
		);
	}

	/**
	 * One line per source setting that pauses a managed package. A saved "on" bound to another site
	 * address is marked lapsed: that site setting was not turned off here.
	 *
	 * @param array<string,array{plugin:int,theme:int}> $counts
	 * @return list<array{setting:string,title:string,url:string,parts:list<array{label:string,url:string}>,lapsed:bool}>
	 */
	private function paused_lines( array $counts ): array {
		$lines = array();
		foreach ( array(
			'branch_sources' => __( 'Branch sources', 'ran-booster' ),
		) as $setting => $title ) {
			$parts = array();
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				$count = $counts[ $setting ][ $type ] ?? 0;
				if ( $count > 0 ) {
					$parts[] = array(
						/* translators: %d: number of paused plugins or themes. */
						'label' => sprintf( 'plugin' === $type ? _n( '%d plugin', '%d plugins', $count, 'ran-booster' ) : _n( '%d theme', '%d themes', $count, 'ran-booster' ), $count ),
						'url'   => self::admin_url_for( 'page=ran-booster-' . $type . 's&attention=paused' ),
					);
				}
			}
			if ( array() === $parts ) {
				continue;
			}
			try {
				$lapsed = 'address_changed' === ( ( new GeneralPreferenceStore() )->projection()[ $setting ]['error'] ?? null );
			} catch ( \RuntimeException $failure ) {
				$lapsed = false; // PackageSourceGate already logged this request's unreadable setting.
			}
			$lines[] = array(
				'setting' => $setting,
				'title'   => $title,
				'url'     => self::admin_url_for( 'page=ran-booster-settings#ran-booster-general-' . $setting ),
				'parts'   => $parts,
				'lapsed'  => $lapsed,
			);
		}
		return $lines;
	}

	/**
	 * Evaluate each admitted provider's stateless webhook readiness at most once per request.
	 *
	 * @param list<array{code:string,label:string,url:string,admitted?:?bool}> $providers
	 * @return array<string, ReadinessProjection>
	 */
	private function evaluate_provider_readiness( array $providers, ?WebhookReadiness $webhook_readiness ): array {
		if ( null === $webhook_readiness ) {
			return array();
		}

		$results = array();
		foreach ( $providers as $provider ) {
			if ( false === ( $provider['admitted'] ?? null ) || '' === $provider['code'] || isset( $results[ $provider['code'] ] ) ) {
				continue;
			}
			try {
				$results[ $provider['code'] ] = $webhook_readiness->evaluate( $provider['code'] );
			} catch ( Throwable ) {
				continue;
			}
		}

		return $results;
	}

	/**
	 * Build the three Managed packages breakdown indicators (Update source, Updates, WordPress)
	 * in fixed order, omitting any state with a zero count (#966).
	 *
	 * @param list<array{0:'plugin'|'theme',1:Package}> $managed
	 * @param array<string, array{admitted:bool,message?:?string,source_kind?:?string,source_name?:?string}> $provider_facts
	 * @param array<string, ReadinessProjection> $readiness_by_provider
	 * @return list<array{key:string,label:string,segments:list<array{key:string,label:string,tone:string,count:int}>}>
	 */
	private function package_indicators( array $managed, array $provider_facts, array $readiness_by_provider ): array {
		$releases              = 0;
		$branch                = 0;
		$working_copy          = 0;
		$automatic             = 0;
		$automatic_unavailable = 0;
		$manual                = 0;
		$disabled              = 0;
		$active                = 0;
		$inactive              = 0;
		$active_theme          = PackagePagePresenter::active_theme_state();

		foreach ( $managed as list( $type, $package ) ) {
			if ( self::is_working_copy( $type, $package ) ) {
				++$working_copy;
			} elseif ( PackageSource::RELEASE_ASSET === $package->get_source() ) {
				++$releases;
			} else {
				++$branch;
			}

			$policy = $package->get_deployment_policy();
			if ( DeploymentPolicy::AUTOMATIC === $policy ) {
				$provider_code       = (string) ( $package->get_provider_code() ?? '' );
				$provider_unadmitted = false === ( $provider_facts[ $provider_code ]['admitted'] ?? null );
				$provider_readiness  = $readiness_by_provider[ $provider_code ] ?? null;
				$site_ready          = null !== $provider_readiness && WebhookReadiness::READY === $provider_readiness['site']['status'];
				if ( PackageSource::BRANCH === $package->get_source() && ( $provider_unadmitted || ! $site_ready ) ) {
					++$automatic_unavailable;
				} else {
					++$automatic;
				}
			} elseif ( DeploymentPolicy::DISABLED === $policy ) {
				++$disabled;
			} else {
				++$manual;
			}

			$wordpress_state = PackagePagePresenter::wordpress_state( $type, (string) $package->get_identifier(), $active_theme );
			if ( $wordpress_state['active'] ) {
				++$active;
			} else {
				++$inactive;
			}
		}

		$definitions = array(
			array(
				'key'      => 'source',
				'label'    => __( 'Update source', 'ran-booster' ),
				'segments' => array(
					array(
						'key'   => 'releases',
						'label' => __( 'Releases', 'ran-booster' ),
						'tone'  => 'source-releases',
						'count' => $releases,
					),
					array(
						'key'   => 'branch',
						'label' => __( 'Branch', 'ran-booster' ),
						'tone'  => 'source-branch',
						'count' => $branch,
					),
					array(
						'key'   => 'working_copy',
						'label' => __( 'Working copy', 'ran-booster' ),
						'tone'  => 'warning',
						'count' => $working_copy,
					),
				),
			),
			array(
				'key'      => 'updates',
				'label'    => __( 'Updates', 'ran-booster' ),
				'segments' => array(
					array(
						'key'   => 'automatic',
						'label' => __( 'Automatic', 'ran-booster' ),
						'tone'  => 'ok',
						'count' => $automatic,
					),
					array(
						'key'   => 'automatic_unavailable',
						'label' => __( 'Automatic, unavailable', 'ran-booster' ),
						'tone'  => 'neutral',
						'count' => $automatic_unavailable,
					),
					array(
						'key'   => 'manual',
						'label' => __( 'Manual', 'ran-booster' ),
						'tone'  => 'pending',
						'count' => $manual,
					),
					array(
						'key'   => 'disabled',
						'label' => _x( 'Disabled', 'updates policy', 'ran-booster' ),
						'tone'  => 'muted',
						'count' => $disabled,
					),
				),
			),
			array(
				'key'      => 'wordpress',
				'label'    => __( 'WordPress', 'ran-booster' ),
				'segments' => array(
					array(
						'key'   => 'active',
						'label' => __( 'Active', 'ran-booster' ),
						'tone'  => 'ok',
						'count' => $active,
					),
					array(
						'key'   => 'inactive',
						'label' => __( 'Inactive', 'ran-booster' ),
						'tone'  => 'muted',
						'count' => $inactive,
					),
				),
			),
		);

		$indicators = array();
		foreach ( $definitions as $definition ) {
			$indicators[] = array(
				'key'      => $definition['key'],
				'label'    => $definition['label'],
				'segments' => array_values( array_filter( $definition['segments'], static fn ( array $segment ): bool => $segment['count'] > 0 ) ),
			);
		}

		return $indicators;
	}

	/**
	 * Shared working-copy probe (#889): checks up to four local VCS markers directly inside the package folder.
	 */
	private static function is_working_copy( string $type, Package $package ): bool {
		$identifier = (string) $package->get_identifier();
		$folder     = explode( '/', $identifier, 2 )[0];
		if ( substr_count( $identifier, '/' ) !== ( 'plugin' === $type ? 1 : 0 ) || ! PackageDirectory::is_valid_name( $folder ) ) {
			return false;
		}
		$root = 'plugin' === $type
			? ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' )
			: ( function_exists( __NAMESPACE__ . '\\get_theme_root' ) || function_exists( 'get_theme_root' ) ? get_theme_root( $identifier ) : '' );

		return '' !== $root && TargetWorkingCopy::is_working_copy( rtrim( $root, '/\\' ) . '/' . $folder );
	}

	/**
	 * One row per repository whose packages lack one stable ID, by the Repositories list's rule, linking
	 * to its row there. Critical when an Automatic Branch package uses it, since its pushes are refused.
	 *
	 * @param list<array{0:'plugin'|'theme',1:Package}> $managed
	 * @param list<array{code:string,label:string,url:string}> $providers
	 * @return list<array{label:string,url:string,badge:string,critical:bool,type:string,time:?string,time_datetime:?string}>
	 */
	private function identity_items( array $managed, array $providers ): array {
		$items = array();
		foreach ( $providers as $provider ) {
			$packages  = array_values( array_filter( array_column( $managed, 1 ), static fn ( Package $package ): bool => $package->get_provider_code() === $provider['code'] ) );
			$conflicts = WebhookReadiness::identity_conflicts( $packages );
			$entries   = array();
			foreach ( $packages as $index => $package ) {
				$id = AdminRoutes::repository_id( $package->get_provider_repository_id() );
				if ( '' !== $id && ! isset( $conflicts[ $index ] ) ) {
					continue;
				}
				$key                         = WebhookReadiness::repository_key( (string) $package->get_repository() );
				$entries[ $key ]           ??= array(
					'repository' => trim( (string) $package->get_repository() ),
					'id'         => '',
					'critical'   => false,
				);
				$entries[ $key ]['id']       = '' === $entries[ $key ]['id'] ? $id : $entries[ $key ]['id'];
				$entries[ $key ]['critical'] = $entries[ $key ]['critical']
					|| ( PackageSource::BRANCH === $package->get_source() && DeploymentPolicy::AUTOMATIC === $package->get_deployment_policy() );
			}
			foreach ( $entries as $entry ) {
				$items[] = array(
					'label'         => $provider['label'] . ': ' . $entry['repository'],
					'url'           => add_query_arg( 'panel', 'repositories', $provider['url'] ) . ( '' === $entry['id'] ? '' : '#' . RepositoryTableRenderer::anchor( $entry['id'] ) ),
					'badge'         => '' === $entry['id'] ? __( 'No repository ID', 'ran-booster' ) : __( 'Repository ID conflict', 'ran-booster' ),
					'critical'      => $entry['critical'],
					'type'          => 'repository',
					'time'          => null,
					'time_datetime' => null,
				);
			}
		}

		return $items;
	}

	/**
	 * Shared stateless webhook attention rows, scoped strictly to repositories
	 * with a Branch package set to Automatic. Multiple repositories missing a
	 * signing secret on one provider group into one repository-count tile (#966).
	 *
	 * @param list<array{code:string,label:string,url:string,admitted?:?bool}> $providers
	 * @param array<string, ReadinessProjection> $readiness_by_provider
	 * @return list<array{label:string,url:string,badge:string,critical:bool,type:string,time:?string,time_datetime:?string}>
	 */
	private function webhook_items( array $providers, array $readiness_by_provider ): array {
		if ( array() === $readiness_by_provider ) {
			return array();
		}

		$items                    = array();
		$storage_attention_added  = false;
		$receiver_attention_added = false;
		$settings_storage_url     = self::admin_url_for( 'page=ran-booster-settings' ) . '#ran-booster-storage';
		foreach ( $providers as $provider ) {
			$readiness = $readiness_by_provider[ $provider['code'] ] ?? null;
			if ( null === $readiness ) {
				continue;
			}
			$raw_items      = WebhookReadiness::overview_attention_items(
				$readiness,
				$provider['label'],
				$provider['url'],
				$settings_storage_url,
				$storage_attention_added,
				$receiver_attention_added
			);
			$missing_secret = array();
			$other_items    = array();
			foreach ( $raw_items as $raw_item ) {
				if ( 'repository' === $raw_item['type'] ) {
					$missing_secret[] = $raw_item + array(
						'time'          => null,
						'time_datetime' => null,
					);
				} elseif ( 'webhook' === $raw_item['type'] && ! $raw_item['critical'] && __( 'Not ready', 'ran-booster' ) === $raw_item['badge'] ) {
					$other_items[] = array(
						'label'         => __( 'Webhook receiver', 'ran-booster' ),
						'url'           => $raw_item['url'],
						'badge'         => __( 'Not ready to receive webhooks', 'ran-booster' ),
						'critical'      => false,
						'type'          => 'webhook',
						'time'          => null,
						'time_datetime' => null,
					);
				} else {
					$other_items[] = $raw_item + array(
						'time'          => null,
						'time_datetime' => null,
					);
				}
			}
			if ( 1 === count( $missing_secret ) ) {
				$items[] = $missing_secret[0];
			} elseif ( count( $missing_secret ) > 1 ) {
				$repo_count = count( $missing_secret );
				$items[]    = array(
					/* translators: %d is the number of repositories. */
					'label'         => $provider['label'] . ': ' . sprintf( _n( '%d repository', '%d repositories', $repo_count, 'ran-booster' ), $repo_count ),
					'url'           => add_query_arg( 'panel', 'repositories', $provider['url'] ),
					'badge'         => __( 'No webhook secret', 'ran-booster' ),
					'critical'      => true,
					'type'          => 'repository',
					'time'          => null,
					'time_datetime' => null,
				);
			}
			array_push( $items, ...$other_items );
		}

		return $items;
	}

	/**
	 * Needs attention: grouped failed or uncertain Core updates per package type,
	 * missing or unreadable managed packages, lapsed source switches, repository identity items,
	 * stateless webhook readiness items for Automatic Branch repositories, and credential expiry reminders.
	 * Critical tiles sort first; all tiles are returned so the scrollable Needs attention
	 * list keeps every item directly actionable.
	 *
	 * @param list<array{0:'plugin'|'theme',1:Package}> $managed
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>} $credentials
	 * @param list<array{setting:string,title:string,url:string,parts:list<array{label:string,url:string}>,lapsed:bool}> $paused
	 * @param list<array{code:string,label:string,url:string,admitted?:?bool}> $providers
	 * @param array<string, ReadinessProjection> $readiness_by_provider
	 * @param array<string, array{admitted:bool,message?:?string,source_kind?:?string,source_name?:?string}> $provider_facts
	 * @param array<'plugin'|'theme', non-empty-list<UnavailableManagedRecord>> $unavailable
	 * @return array{updates_available:bool,items:list<array{label:string,url:string,badge:string,critical:bool,type:string,time:?string,time_datetime:?string}>,total:int}
	 */
	private function attention( array $managed, ?ActivityStore $activity, array $credentials, string $activity_url, array $paused, array $providers = array(), array $readiness_by_provider = array(), array $provider_facts = array(), string $troubleshooting_url = '', array $unavailable = array() ): array {
		$packages = array();
		$names    = array();
		$types    = array();
		foreach ( $managed as list( $type, $package ) ) {
			$token      = AdoptionIdentity::of( $package );
			$identifier = $package->get_identifier();
			if ( null !== $token && is_string( $identifier ) ) {
				$packages[] = array(
					'subject_type'     => $type,
					'subject_identity' => $identifier,
					'adoption_token'   => $token,
				);
				$names[]    = $package->get_display_name();
				$types[]    = $type;
			}
		}
		$read = array(
			'available' => array() === $packages,
			'outcomes'  => array(),
		);
		try {
			$read = array() === $packages || null === $activity ? $read : $activity->decisive_update_outcomes( $packages );
		} catch ( Throwable $failure ) {
			$read['available'] = false;
		}
		$items          = array();
		$update_buckets = array();
		foreach ( $read['outcomes'] as $index => $outcome ) {
			$record = $outcome['record'];
			if ( 'clear' === $outcome['state'] || null === $record ) {
				continue;
			}
			$review    = 'needs_review' === $outcome['state'];
			$bucket_id = $outcome['state'] . ':' . $types[ $index ];
			if ( ! isset( $update_buckets[ $bucket_id ] ) ) {
				$update_buckets[ $bucket_id ] = array(
					'state'   => $outcome['state'],
					'type'    => $types[ $index ],
					'entries' => array(),
				);
			}
			$update_buckets[ $bucket_id ]['entries'][] = array(
				'name' => $names[ $index ],
				'url'  => self::attention_update_url( $types[ $index ], $packages[ $index ]['subject_identity'], $record, $review, $activity_url ),
				'time' => is_string( $record['sort_at'] ?? null ) && '' !== trim( $record['sort_at'] ) ? trim( $record['sort_at'] ) : null,
			);
		}
		foreach ( $update_buckets as $bucket ) {
			$count          = count( $bucket['entries'] );
			$is_review      = 'needs_review' === $bucket['state'];
			$condition      = $is_review ? __( 'Needs review', 'ran-booster' ) : __( 'Update failed', 'ran-booster' );
			$formatted_time = self::format_site_datetime( self::newest_time( array_column( $bucket['entries'], 'time' ) ) );
			if ( 1 === $count ) {
				$items[] = array(
					'label'         => $bucket['entries'][0]['name'],
					'url'           => $bucket['entries'][0]['url'],
					'badge'         => $condition,
					'critical'      => true,
					'type'          => $bucket['type'],
					'time'          => $formatted_time['display'],
					'time_datetime' => $formatted_time['datetime'],
				);
			} else {
				/* translators: %d: number of plugins or themes with failed updates. */
				$label   = sprintf( 'plugin' === $bucket['type'] ? _nx( '%d plugin', '%d plugins', $count, 'overview attention count', 'ran-booster' ) : _nx( '%d theme', '%d themes', $count, 'overview attention count', 'ran-booster' ), $count );
				$items[] = array(
					'label'         => $label,
					'url'           => self::admin_url_for( 'page=ran-booster-' . $bucket['type'] . 's&attention=failed' ),
					'badge'         => $condition,
					'critical'      => true,
					'type'          => $bucket['type'],
					'time'          => $formatted_time['display'],
					'time_datetime' => $formatted_time['datetime'],
				);
			}
		}
		foreach ( $unavailable as $type => $records ) {
			$count = count( $records );
			if ( 'plugin' === $type ) {
				/* translators: %d: number of recorded managed plugins. */
				$label = sprintf( _n( '%d managed plugin', '%d managed plugins', $count, 'ran-booster' ), $count );
			} else {
				/* translators: %d: number of recorded managed themes. */
				$label = sprintf( _n( '%d managed theme', '%d managed themes', $count, 'ran-booster' ), $count );
			}
			$items[] = array(
				'label'         => $label,
				'url'           => self::unavailable_package_url( $type, $records ),
				'badge'         => __( 'Missing or unreadable', 'ran-booster' ),
				'critical'      => false,
				'type'          => $type,
				'time'          => null,
				'time_datetime' => null,
			);
		}
		foreach ( array_filter( $paused, static fn ( array $line ): bool => $line['lapsed'] ) as $line ) {
			$items[] = array(
				'label'         => __( 'Branch sources were allowed for another site address', 'ran-booster' ),
				'url'           => $line['url'],
				'badge'         => __( 'Paused', 'ran-booster' ),
				'critical'      => false,
				'type'          => 'paused',
				'time'          => null,
				'time_datetime' => null,
			);
		}
		array_push( $items, ...$this->identity_items( $managed, $providers ) );
		array_push( $items, ...$this->webhook_items( $providers, $readiness_by_provider ) );

		$tabbed_provider_codes = array_fill_keys( array_column( $providers, 'code' ), true );
		$installation_url      = '' !== trim( $troubleshooting_url )
			? add_query_arg( 'panel', 'installation', $troubleshooting_url )
			: self::admin_url_for( 'page=ran-booster&tab=troubleshooting&panel=installation' );
		foreach ( $provider_facts as $provider_code => $fact ) {
			if ( false !== ( $fact['admitted'] ?? null ) || isset( $tabbed_provider_codes[ $provider_code ] ) ) {
				continue;
			}
			$items[] = array(
				'label'         => 'gh' === $provider_code
					? __( 'GitHub', 'ran-booster' )
					: sprintf(
						/* translators: %s: Git provider code. */
						__( 'Provider "%s"', 'ran-booster' ),
						$provider_code
					),
				'url'           => $installation_url,
				'badge'         => is_string( $fact['message'] ?? null ) && '' !== trim( $fact['message'] )
					? trim( $fact['message'] )
					: __( 'Provider unavailable', 'ran-booster' ),
				'critical'      => true,
				'type'          => 'provider',
				'time'          => null,
				'time_datetime' => null,
			);
		}

		$credential_buckets = array();
		foreach ( 'captured' === $credentials['status'] ? $credentials['items'] : array() as $item ) {
			$provider_key = is_string( $item['provider'] ?? null ) && '' !== trim( $item['provider'] )
				? trim( $item['provider'] )
				: $item['provider_label'];
			$bucket_id    = $provider_key . "\0" . $item['stage'];
			if ( ! isset( $credential_buckets[ $bucket_id ] ) ) {
				$credential_buckets[ $bucket_id ] = array(
					'provider_label' => $item['provider_label'],
					'stage'          => $item['stage'],
					'entries'        => array(),
				);
			}
			$credential_buckets[ $bucket_id ]['entries'][] = array(
				'label'       => $item['label'],
				'badge_label' => is_string( $item['badge_label'] ?? null ) ? trim( $item['badge_label'] ) : '',
				'url'         => $item['url'],
				'expires_at'  => self::extract_expiry_date( $item['effective_expires_at'] ?? null ),
			);
		}
		foreach ( $credential_buckets as $bucket ) {
			$count          = count( $bucket['entries'] );
			$is_expired     = 'expired' === $bucket['stage'];
			$condition      = $is_expired ? __( 'Credential expired', 'ran-booster' ) : __( 'Credential expiring', 'ran-booster' );
			$critical       = in_array( $bucket['stage'], array( 'expired', 'urgent' ), true );
			$formatted_date = self::format_site_date( self::earliest_expiry_date( array_column( $bucket['entries'], 'expires_at' ) ) );
			if ( 1 === $count ) {
				$detail = $bucket['entries'][0]['badge_label'];
				if ( ! $is_expired && '' !== $detail && 0 !== strcasecmp( $detail, $condition ) ) {
					/* translators: 1: short expiry condition label, 2: expiry countdown detail. */
					$row_condition = sprintf( _x( '%1$s · %2$s', 'credential expiry status and countdown', 'ran-booster' ), $condition, $detail );
				} else {
					$row_condition = $condition;
				}
				$items[] = array(
					'label'         => $bucket['provider_label'] . ': ' . $bucket['entries'][0]['label'],
					'url'           => $bucket['entries'][0]['url'],
					'badge'         => $row_condition,
					'critical'      => $critical,
					'type'          => 'credential',
					'time'          => $formatted_date['display'],
					'time_datetime' => $formatted_date['datetime'],
				);
			} else {
				/* translators: %d: number of credentials expiring or expired. */
				$count_label = sprintf( _n( '%d credential', '%d credentials', $count, 'ran-booster' ), $count );
				$items[]     = array(
					'label'         => $bucket['provider_label'] . ': ' . $count_label,
					'url'           => self::credential_list_url( $bucket['entries'][0]['url'] ),
					'badge'         => $condition,
					'critical'      => $critical,
					'type'          => 'credential',
					'time'          => $formatted_date['display'],
					'time_datetime' => $formatted_date['datetime'],
				);
			}
		}

		usort( $items, static fn ( array $a, array $b ): int => $b['critical'] <=> $a['critical'] );
		return array(
			'updates_available' => $read['available'],
			'items'             => $items,
			'total'             => count( $items ),
		);
	}

	/**
	 * Resolve the Needs attention Review destination for a decisive package update outcome.
	 *
	 * Native release updates link to the package page; branch deployments link to the deployment
	 * attempt (when needing review) or package-filtered Activity history.
	 *
	 * @param array<string, int|string|null> $record
	 */
	private static function attention_update_url( string $type, string $identifier, array $record, bool $review, string $activity_url ): string {
		$facts      = json_decode( (string) ( $record['facts'] ?? '' ), true );
		$attempt_id = is_array( $facts ) && isset( $facts['deployment_attempt_id'] ) && is_scalar( $facts['deployment_attempt_id'] )
			? trim( (string) $facts['deployment_attempt_id'] )
			: '';
		if ( '' === $attempt_id && null === ( $record['deployment_attempt_id'] ?? null ) && 'package.update' === ( $record['operation'] ?? null ) ) {
			$page_slug = 'theme' === $type
				? PackagePagePresenter::theme()->get_page_slug()
				: PackagePagePresenter::plugin()->get_page_slug();

			return add_query_arg(
				array(
					'page'    => $page_slug,
					'package' => $identifier,
				),
				AdminRoutes::admin_url()
			);
		}
		if ( $review ) {
			return $activity_url . '&attempt=' . rawurlencode( $attempt_id ) . '&reference=' . rawurlencode( (string) ( $record['correlation'] ?? '' ) );
		}

		return $activity_url . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( $record['provider'] ?? '', $record['subject_type'] ?? '', $record['subject_identity'] ?? '' ) ) );
	}

	/**
	 * Resolve the recovery screen URL for a single unavailable package when the operator can update that package type,
	 * falling back to the matching managed packages list otherwise.
	 *
	 * @param 'plugin'|'theme'             $type
	 * @param list<UnavailableManagedRecord> $records
	 */
	private static function unavailable_package_url( string $type, array $records ): string {
		$args = array( 'page' => 'ran-booster-' . $type . 's' );
		if ( 1 === count( $records ) && current_user_can( 'update_' . $type . 's' ) ) {
			$identifier = trim( $records[0]['identifier'] );
			if ( '' !== $identifier ) {
				$args['package'] = rawurlencode( $identifier );
			}
		}

		return add_query_arg( $args, AdminRoutes::admin_url() );
	}

	/**
	 * Map a recorded ActivityStore operation code to a translated human-readable label.
	 */
	public static function operation_label( string $operation ): string {
		$trimmed = trim( $operation );
		if ( '' === $trimmed ) {
			return '';
		}

		return match ( $trimmed ) {
			'install'             => __( 'Install', 'ran-booster' ),
			'package.install'     => __( 'Install release', 'ran-booster' ),
			'package.adopt'       => __( 'Connect package', 'ran-booster' ),
			'update',
			'package.update'      => __( 'Update', 'ran-booster' ),
			'package.switch'           => __( 'Switch to releases', 'ran-booster' ),
			'package.switch_to_branch' => __( 'Switch to branch', 'ran-booster' ),
			'package.unlink'      => __( 'Untrack package', 'ran-booster' ),
			'package.delete'      => __( 'Delete package', 'ran-booster' ),
			'deploy',
			'webhook.deploy',
			'branch.deploy'       => __( 'Deploy', 'ran-booster' ),
			'release.check'       => __( 'Check releases', 'ran-booster' ),
			'branch.check'        => __( 'Check branch', 'ran-booster' ),
			'credential.validate' => __( 'Validate credential', 'ran-booster' ),
			'credential.delete'   => __( 'Delete credential', 'ran-booster' ),
			'storage.provision'   => __( 'Create secure storage', 'ran-booster' ),
			'storage.adopt'       => __( 'Recover secure storage', 'ran-booster' ),
			'storage.reset'          => __( 'Reset secure storage', 'ran-booster' ),
			'storage.confirm_origin' => __( 'Confirm storage site address', 'ran-booster' ),
			'diagnostics.run'     => __( 'Run diagnostics', 'ran-booster' ),
			'addon.report'        => __( 'Add-on report', 'ran-booster' ),
			'blueprint.export'    => __( 'Blueprint export', 'ran-booster' ),
			'blueprint.apply'     => __( 'Blueprint apply', 'ran-booster' ),
			'workflow.assessment' => __( 'Workflow assessment', 'ran-booster' ),
			'webhook.upsert'      => __( 'Configure webhook', 'ran-booster' ),
			'webhook.check'       => __( 'Check webhook', 'ran-booster' ),
			'webhook.ping'        => __( 'Ping webhook', 'ran-booster' ),
			'webhook.remove'      => __( 'Remove webhook', 'ran-booster' ),
			'webhook.push'        => __( 'Webhook push', 'ran-booster' ),
			'webhook.delivery'    => __( 'Webhook delivery', 'ran-booster' ),
			default               => ucfirst( str_replace( array( '.', '_' ), ' ', $trimmed ) ),
		};
	}

	/**
	 * Build a managed-package lookup map for Recent Activity display names and edit links.
	 *
	 * @param list<array{0:'plugin'|'theme',1:Package}> $managed
	 * @return array{by_identity:array<string,array{name:string,url:?string}>,by_slug:array<string,array{name:string,url:?string}|null>}
	 */
	private function managed_package_lookup( array $managed ): array {
		$by_identity = array();
		$by_slug     = array();
		$admin_base  = AdminRoutes::admin_url();
		$page_slugs  = array(
			'plugin' => PackagePagePresenter::plugin()->get_page_slug(),
			'theme'  => PackagePagePresenter::theme()->get_page_slug(),
		);
		foreach ( $managed as list( $type, $package ) ) {
			$identifier = $package->get_identifier();
			$name       = trim( $package->get_display_name() );
			if ( '' === $name && is_string( $identifier ) ) {
				$name = $identifier;
			}
			$url = is_string( $identifier ) && '' !== $identifier
				? add_query_arg(
					array(
						'page'    => $page_slugs[ $type ],
						'package' => $identifier,
					),
					$admin_base
				)
				: null;
			if ( is_string( $identifier ) && '' !== $identifier ) {
				$by_identity[ $type . "\0" . $identifier ] = array(
					'name' => $name,
					'url'  => $url,
				);
			}
			$slug = trim( (string) $package->get_slug() );
			if ( '' !== $slug ) {
				$slug_key = $type . "\0" . $slug;
				if ( array_key_exists( $slug_key, $by_slug ) ) {
					$by_slug[ $slug_key ] = null;
				} else {
					$by_slug[ $slug_key ] = array(
						'name' => $name,
						'url'  => $url,
					);
				}
			}
		}

		return array(
			'by_identity' => $by_identity,
			'by_slug'     => $by_slug,
		);
	}

	/** Build a human-readable Recent Activity operation label, appending translated closed add-on failure reasons. */
	private static function activity_operation_label( string $operation, string $status, ?string $reason ): string {
		$label = self::operation_label( $operation );
		if ( ActivityStore::ADDON_REPORT_PURPOSE === $operation && null !== $reason && in_array( $reason, ActivityStore::ADDON_REPORT_REASONS, true ) ) {
			return sprintf(
				/* translators: 1: activity name, 2: translated add-on failure reason. */
				_x( '%1$s: %2$s', 'activity name and add-on failure reason', 'ran-booster' ),
				$label,
				DeploymentOutcomeMessage::for_activity( $status, $reason )
			);
		}

		return $label;
	}

	/** Extract a validated add-on slug from bounded Activity facts JSON, failing closed to null. */
	private static function validated_addon_slug( mixed $encoded_facts ): ?string {
		$facts = is_string( $encoded_facts ) && strlen( $encoded_facts ) <= 4096 ? json_decode( $encoded_facts, true ) : null;

		return is_array( $facts ) && is_string( $facts['addon_slug'] ?? null ) && ActivityStore::valid_addon_slug( $facts['addon_slug'] )
			? $facts['addon_slug']
			: null;
	}

	/**
	 * Resolve a Recent Activity record's human-readable package or add-on name and edit URL.
	 *
	 * @param array<string, mixed> $record
	 * @param array{by_identity:array<string,array{name:string,url:?string}>,by_slug:array<string,array{name:string,url:?string}|null>} $lookup
	 * @return array{name:?string,url:?string}
	 */
	private static function activity_package_context( array $record, array $lookup ): array {
		$subject_type     = is_string( $record['subject_type'] ?? null ) ? $record['subject_type'] : '';
		$subject_identity = is_string( $record['subject_identity'] ?? null ) ? trim( $record['subject_identity'] ) : '';
		if ( 'site' === $subject_type && ActivityStore::ADDON_REPORT_PURPOSE === ( $record['operation'] ?? null ) ) {
			return array(
				'name' => self::validated_addon_slug( $record['facts'] ?? null ),
				'url'  => null,
			);
		}
		if ( ! in_array( $subject_type, array( 'plugin', 'theme' ), true ) || '' === $subject_identity ) {
			return array(
				'name' => null,
				'url'  => null,
			);
		}
		$exact = $lookup['by_identity'][ $subject_type . "\0" . $subject_identity ] ?? null;
		if ( null !== $exact ) {
			return $exact;
		}
		$by_slug = $lookup['by_slug'][ $subject_type . "\0" . $subject_identity ] ?? null;
		if ( null !== $by_slug ) {
			return $by_slug;
		}
		$facts = is_string( $record['facts'] ?? null ) && strlen( $record['facts'] ) <= 4096 ? json_decode( $record['facts'], true ) : null;
		$slug  = is_array( $facts ) && is_string( $facts['deployment_package_slug'] ?? null ) ? trim( $facts['deployment_package_slug'] ) : '';
		if ( '' !== $slug ) {
			$slug_match = $lookup['by_slug'][ $subject_type . "\0" . $slug ] ?? null;
			if ( null !== $slug_match ) {
				return $slug_match;
			}
		}

		return array(
			'name' => $subject_identity,
			'url'  => null,
		);
	}

	private static function admin_url_for( string $query ): string {
		return AdminRoutes::admin_url() . '?' . ltrim( $query, '?' );
	}

	/** @return array{display:?string,datetime:?string} */
	private static function format_site_datetime( ?string $raw ): array {
		if ( null === $raw ) {
			return array(
				'display'  => null,
				'datetime' => null,
			);
		}
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return array(
				'display'  => null,
				'datetime' => null,
			);
		}
		$timestamp = RepositoryBranchCheckEvidenceStore::parse_utc_timestamp( $trimmed );
		if ( null === $timestamp ) {
			return array(
				'display'  => $trimmed,
				'datetime' => null,
			);
		}

		return array(
			'display'  => PackageStatusProjection::format_site_datetime(
				$timestamp,
				static fn ( string $format, int $time ): string|false => wp_date( $format, $time ),
				static fn ( string $option ): mixed => get_option( $option )
			),
			'datetime' => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
		);
	}

	/** @return array{display:?string,datetime:?string} */
	private static function format_site_date( ?string $raw ): array {
		$trimmed = null !== $raw ? trim( $raw ) : '';
		if ( '' === $trimmed ) {
			return array(
				'display'  => null,
				'datetime' => null,
			);
		}
		$formatted = 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $trimmed )
			? PackageStatusProjection::format_site_date(
				$trimmed,
				false,
				static fn ( string $format, int $timestamp, ?DateTimeZone $timezone = null ): string|false => wp_date( $format, $timestamp, $timezone ),
				static fn ( string $option ): mixed => get_option( $option )
			)
			: '';

		return '' !== $formatted
			? array(
				'display'  => $formatted,
				'datetime' => $trimmed,
			)
			: array(
				'display'  => $trimmed,
				'datetime' => null,
			);
	}

	/** @param list<?string> $times */
	private static function newest_time( array $times ): ?string {
		$newest = null;
		foreach ( $times as $time ) {
			if ( ! is_string( $time ) ) {
				continue;
			}
			$trimmed = trim( $time );
			if ( '' === $trimmed ) {
				continue;
			}
			if ( null === $newest || strcmp( $trimmed, $newest ) > 0 ) {
				$newest = $trimmed;
			}
		}

		return $newest;
	}

	private static function extract_expiry_date( mixed $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return null;
		}
		if ( 1 === preg_match( '/\A(\d{4}-\d{2}-\d{2})(?:T|\s|\z)/', $trimmed, $match ) ) {
			return $match[1];
		}

		return $trimmed;
	}

	/** @param list<?string> $dates */
	private static function earliest_expiry_date( array $dates ): ?string {
		$earliest = null;
		foreach ( $dates as $date ) {
			if ( ! is_string( $date ) || '' === $date ) {
				continue;
			}
			if ( null === $earliest || strcmp( $date, $earliest ) < 0 ) {
				$earliest = $date;
			}
		}

		return $earliest;
	}

	/**
	 * Convert a single-credential replace link back to its provider credentials list for grouped tiles.
	 */
	private static function credential_list_url( string $url ): string {
		$parts = explode( '#', $url, 2 );
		if ( ! str_contains( $parts[0], '?' ) ) {
			return $url;
		}
		[ $base, $query ] = explode( '?', $parts[0], 2 );
		parse_str( $query, $params );
		unset( $params['replace_credential'] );
		$rebuilt  = http_build_query( $params );
		$fragment = isset( $parts[1] ) ? '#' . $parts[1] : '';

		return ( '' === $rebuilt ? $base : $base . '?' . $rebuilt ) . $fragment;
	}
}
