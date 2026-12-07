<?php

declare(strict_types=1);

namespace RAN\Admin;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use RAN\Activity\ActivityStore;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;
use Throwable;

/**
 * Builds Overview links from the allowlisted admin navigation.
 */
final readonly class OnboardingPresenter {

	public const PRESENTATION_OPTION = 'ran_booster_overview_presentation';

	public function __construct(
		private ?WebhookReadiness $webhook_readiness = null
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
		$plugin_count     = null;
		$theme_count      = null;
		$managed          = array();
		try {
			$managed_plugins = $plugins->all_booster_plugins();
			$plugin_count    = count( $managed_plugins );
			foreach ( $managed_plugins as $package ) {
				$managed[] = array( 'plugin', $package );
			}
		} catch ( Throwable $failure ) {
			$plugin_count = null;
		}
		try {
			$managed_themes = $themes->all_booster_themes();
			$theme_count    = count( $managed_themes );
			foreach ( $managed_themes as $package ) {
				$managed[] = array( 'theme', $package );
			}
		} catch ( Throwable $failure ) {
			$theme_count = null;
		}
		$complete = null !== $plugin_count && null !== $theme_count;
		if ( 'automatic' === $choice && $complete && 0 === $plugin_count && 0 === $theme_count ) {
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
		$readiness_evaluator   = $webhook_readiness ?? $this->webhook_readiness;
		$readiness_by_provider = $this->evaluate_provider_readiness( $overview['provider_summaries'], $readiness_evaluator );
		$overview['inventory'] = array(
			'plugins'    => $plugin_count,
			'themes'     => $theme_count,
			'complete'   => $complete,
			'indicators' => $complete ? $this->package_indicators( $managed, $provider_facts, $readiness_by_provider ) : null,
		);
		$overview['activity']  = array(
			'available' => false,
			'records'   => array(),
		);
		try {
			$history = $activity?->activity_history( array(), null, 5 );
			if ( null !== $history && $history['available'] ) {
				$package_lookup = $this->managed_package_lookup( $managed );
				$records        = array();
				foreach ( $history['records'] as $record ) {
					$operation       = is_string( $record['operation'] ?? null ) ? $record['operation'] : '';
					$sort_at         = is_string( $record['sort_at'] ?? null ) ? $record['sort_at'] : '';
					$formatted_time  = self::format_site_datetime( $sort_at );
					$package_context = self::activity_package_context( $record, $package_lookup );
					$records[]       = array(
						'operation'       => $operation,
						'operation_label' => self::operation_label( $operation ),
						'package_name'    => $package_context['name'],
						'package_url'     => $package_context['url'],
						'status'          => DeploymentOutcomeMessage::display_state( (string) ( $record['status'] ?? '' ), is_string( $record['reason'] ?? null ) ? $record['reason'] : null ),
						'sort_at'         => $sort_at,
						'time'            => $formatted_time['display'] ?? '',
						'time_datetime'   => $formatted_time['datetime'],
					);
				}
				$overview['activity'] = array(
					'available' => true,
					'records'   => $records,
				);
			}
		} catch ( Throwable $failure ) {
			$overview['activity'] = array(
				'available' => false,
				'records'   => array(),
			);
		}
		$overview['storage_summary']   = $storage_summary;
		$overview['overview_url']      = admin_url( 'admin.php?page=ran-booster&tab=overview' );
		$overview['plugins_url']       = admin_url( 'admin.php?page=ran-booster-plugins' );
		$overview['themes_url']        = admin_url( 'admin.php?page=ran-booster-themes' );
		$overview['activity_url']      = admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=activity' );
		$overview['credential_expiry'] = $credential_expiry ?? array(
			'status' => 'unknown',
			'total'  => null,
			'items'  => array(),
		);
		$overview['paused']            = $this->paused_lines( $paused_counts );
		$overview['attention']         = $this->attention( $managed, $activity, $overview['credential_expiry'], $overview['activity_url'], $overview['paused'], $overview['provider_summaries'], $readiness_by_provider );
		return $overview;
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
			'branch_sources'     => __( 'Branch sources', 'ran-booster' ),
			'prerelease_sources' => __( 'Preview tracks', 'ran-booster' ),
		) as $setting => $title ) {
			$parts = array();
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				$count = $counts[ $setting ][ $type ] ?? 0;
				if ( $count > 0 ) {
					$parts[] = array(
						/* translators: %d: number of paused plugins or themes. */
						'label' => sprintf( 'plugin' === $type ? _n( '%d plugin', '%d plugins', $count, 'ran-booster' ) : _n( '%d theme', '%d themes', $count, 'ran-booster' ), $count ),
						'url'   => admin_url( 'admin.php?page=ran-booster-' . $type . 's&attention=paused' ),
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
				'url'     => admin_url( 'admin.php?page=ran-booster-settings#ran-booster-general-' . $setting ),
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
	 * @return array<string, array{site: array{status: string, reason_codes: list<string>, callback_url: string}, repositories: list<array<string, mixed>>}>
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
	 * @param array<string, array{site: array{status: string, reason_codes: list<string>, callback_url: string}, repositories: list<array<string, mixed>>}> $readiness_by_provider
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
						'label' => __( 'Disabled', 'ran-booster' ),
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
	 * @param array<string, array{site: array{status: string, reason_codes: list<string>, callback_url: string}, repositories: list<array<string, mixed>>}> $readiness_by_provider
	 * @return list<array{label:string,url:string,badge:string,critical:bool,type:string,time:?string,time_datetime:?string}>
	 */
	private function webhook_items( array $providers, array $readiness_by_provider ): array {
		if ( array() === $readiness_by_provider ) {
			return array();
		}

		$items                    = array();
		$storage_attention_added  = false;
		$receiver_attention_added = false;
		$settings_storage_url     = admin_url( 'admin.php?page=ran-booster-settings#ran-booster-storage' );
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
	 * lapsed source switches, repository identity items, stateless webhook readiness
	 * items for Automatic Branch repositories, and credential expiry reminders.
	 * Critical tiles sort first; five tiles are shown, and overflow opens the matching list.
	 *
	 * @param list<array{0:'plugin'|'theme',1:Package}> $managed
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>} $credentials
	 * @param list<array{setting:string,title:string,url:string,parts:list<array{label:string,url:string}>,lapsed:bool}> $paused
	 * @param list<array{code:string,label:string,url:string,admitted?:?bool}> $providers
	 * @param array<string, array{site: array{status: string, reason_codes: list<string>, callback_url: string}, repositories: list<array<string, mixed>>}> $readiness_by_provider
	 * @return array{updates_available:bool,items:list<array{label:string,url:string,badge:string,critical:bool,type:string,time:?string,time_datetime:?string}>,total:int,hidden_critical:int,more_url:string}
	 */
	private function attention( array $managed, ?ActivityStore $activity, array $credentials, string $activity_url, array $paused, array $providers = array(), array $readiness_by_provider = array() ): array {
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
			$facts     = json_decode( (string) $record['facts'], true );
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
				'url'  => $review
					? $activity_url . '&attempt=' . rawurlencode( (string) ( is_array( $facts ) ? $facts['deployment_attempt_id'] ?? '' : '' ) ) . '&reference=' . rawurlencode( (string) $record['correlation'] )
					: $activity_url . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( $record['provider'], $record['subject_type'], $record['subject_identity'] ) ) ),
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
		foreach ( array_filter( $paused, static fn ( array $line ): bool => $line['lapsed'] ) as $line ) {
			$items[] = array(
				'label'         => 'branch_sources' === $line['setting']
					? __( 'Branch sources were allowed for another site address', 'ran-booster' )
					: __( 'Preview tracks were allowed for another site address', 'ran-booster' ),
				'url'           => $line['url'],
				'badge'         => __( 'Paused', 'ran-booster' ),
				'critical'      => false,
				'type'          => '',
				'time'          => null,
				'time_datetime' => null,
			);
		}
		array_push( $items, ...$this->identity_items( $managed, $providers ) );
		array_push( $items, ...$this->webhook_items( $providers, $readiness_by_provider ) );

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
		$hidden = array_column( array_reverse( array_slice( $items, 5 ) ), 'url', 'type' );
		return array(
			'updates_available' => $read['available'],
			'items'             => array_slice( $items, 0, 5 ),
			'total'             => count( $items ),
			'hidden_critical'   => count( array_filter( array_slice( $items, 5 ), static fn ( array $item ): bool => $item['critical'] ) ),
			// One list can be opened: plugins, then themes, then a hidden repository row's Repositories panel, then a hidden webhook overview; hidden credential rows alone keep Activity.
			'more_url'          => self::resolve_more_url( $hidden, $activity_url ),
		);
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
			'update',
			'package.update'      => __( 'Update', 'ran-booster' ),
			'deploy',
			'webhook.deploy',
			'branch.deploy'       => __( 'Deploy', 'ran-booster' ),
			'release.check'       => __( 'Check releases', 'ran-booster' ),
			'branch.check'        => __( 'Check branch', 'ran-booster' ),
			'credential.validate' => __( 'Validate credential', 'ran-booster' ),
			'diagnostics.run'     => __( 'Run diagnostics', 'ran-booster' ),
			'blueprint.export'    => __( 'Blueprint export', 'ran-booster' ),
			'workflow.assessment' => __( 'Workflow assessment', 'ran-booster' ),
			'webhook.upsert'      => __( 'Configure webhook', 'ran-booster' ),
			'webhook.check'       => __( 'Check webhook', 'ran-booster' ),
			'webhook.ping'        => __( 'Ping webhook', 'ran-booster' ),
			'webhook.delete'      => __( 'Remove webhook', 'ran-booster' ),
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
		$admin_base  = self::admin_base_url();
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

	/**
	 * Resolve a Recent Activity record's human-readable package name and edit URL, if it targets a package.
	 *
	 * @param array<string, mixed> $record
	 * @param array{by_identity:array<string,array{name:string,url:?string}>,by_slug:array<string,array{name:string,url:?string}|null>} $lookup
	 * @return array{name:?string,url:?string}
	 */
	private static function activity_package_context( array $record, array $lookup ): array {
		$subject_type     = is_string( $record['subject_type'] ?? null ) ? $record['subject_type'] : '';
		$subject_identity = is_string( $record['subject_identity'] ?? null ) ? trim( $record['subject_identity'] ) : '';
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

	/**
	 * Resolve the single overflow destination for Needs attention:
	 * plugins, then themes, then a hidden repository row's Repositories panel,
	 * then a hidden webhook overview, else Activity.
	 *
	 * @param array<string, string> $hidden
	 */
	private static function resolve_more_url( array $hidden, string $activity_url ): string {
		if ( isset( $hidden['plugin'] ) ) {
			return self::admin_url_for( 'page=ran-booster-plugins&attention=failed' );
		}
		if ( isset( $hidden['theme'] ) ) {
			return self::admin_url_for( 'page=ran-booster-themes&attention=failed' );
		}
		if ( isset( $hidden['repository'] ) ) {
			return self::repository_list_url( $hidden['repository'] );
		}

		return $hidden['webhook'] ?? $activity_url;
	}

	private static function admin_base_url(): string {
		return is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
	}

	private static function admin_url_for( string $query ): string {
		return self::admin_base_url() . '?' . ltrim( $query, '?' );
	}

	private static function site_date_format(): string {
		$format = get_option( 'date_format' );

		return is_string( $format ) && '' !== trim( $format ) ? trim( $format ) : 'F j, Y';
	}

	private static function site_datetime_format(): string {
		$date = self::site_date_format();
		$time = get_option( 'time_format' );
		$time = is_string( $time ) && '' !== trim( $time ) ? trim( $time ) : 'g:i a';

		return $date . ' ' . $time;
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
		$utc  = new DateTimeZone( 'UTC' );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $trimmed, $utc );
		if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $trimmed ) {
			if ( 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})\z/', $trimmed ) ) {
				try {
					$date = new DateTimeImmutable( $trimmed, $utc );
				} catch ( Throwable ) {
					$date = false;
				}
			} else {
				$date = false;
			}
		}
		if ( ! $date instanceof DateTimeImmutable ) {
			return array(
				'display'  => $trimmed,
				'datetime' => null,
			);
		}
		$timestamp = $date->getTimestamp();
		$formatted = wp_date( self::site_datetime_format(), $timestamp );

		return array(
			'display'  => is_string( $formatted ) && '' !== $formatted ? $formatted : $trimmed,
			'datetime' => gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ),
		);
	}

	/** @return array{display:?string,datetime:?string} */
	private static function format_site_date( ?string $raw ): array {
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
		$utc  = new DateTimeZone( 'UTC' );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $trimmed, $utc );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $trimmed ) {
			return array(
				'display'  => $trimmed,
				'datetime' => null,
			);
		}
		$formatted = wp_date( self::site_date_format(), $date->getTimestamp(), $utc );

		return array(
			'display'  => is_string( $formatted ) && '' !== $formatted ? $formatted : $trimmed,
			'datetime' => $trimmed,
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

	/**
	 * Convert a single-repository attention link (anchor or detail query args)
	 * back to its Connections Repositories list destination for "N more".
	 */
	private static function repository_list_url( string $url ): string {
		$without_fragment = explode( '#', $url, 2 )[0];
		if ( ! str_contains( $without_fragment, '?' ) ) {
			return $without_fragment;
		}
		[ $base, $query ] = explode( '?', $without_fragment, 2 );
		parse_str( $query, $params );
		unset( $params['repository'], $params['repository_view'] );
		$rebuilt = http_build_query( $params );

		return '' === $rebuilt ? $base : $base . '?' . $rebuilt;
	}
}
