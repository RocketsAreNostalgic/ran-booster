<?php
/**
 * Verify standalone beta.8 stays inert on either side of Core bootstrap.
 */

declare(strict_types=1);

namespace RAN\Tests\Runtime;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Tests\Runtime\Support\ReleaseManagementCutoverHookBus;
use RAN\Tests\Runtime\Support\StaleReleaseDeploymentsBeta8Fixture;

final class ReleaseManagementStaleStandaloneTest extends TestCase {
	/** Core's API constant can only be published once per process. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_stale_beta_eight_gets_no_actionable_authority_in_either_load_order(): void {
		self::assertFalse( defined( 'RAN_BOOSTER_ADDON_API_VERSION' ) );
		$this->assert_stale_standalone_is_inert( stale_first: true );

		$api = defined( 'RAN_BOOSTER_ADDON_API_VERSION' ) ? constant( 'RAN_BOOSTER_ADDON_API_VERSION' ) : null;
		self::assertSame( 18, $api );
		$this->assert_stale_standalone_is_inert( stale_first: false );
	}

	/** Start each load order with fresh hooks, counters and option records. */
	private function assert_stale_standalone_is_inert( bool $stale_first ): void {
		$hooks   = new ReleaseManagementCutoverHookBus();
		$stale   = new StaleReleaseDeploymentsBeta8Fixture( $hooks );
		$records = array(
			'123456789' => array(
				'schema_version' => 2,
				'opaque'         => "preserve\0exact\xffbytes",
			),
		);
		$GLOBALS['ran_booster_release_deployments_test_options']        = array(
			'ran_booster_release_deployments_setup_records' => $records,
		);
		$GLOBALS['ran_booster_release_deployments_test_option_updates'] = array();
		$before = $this->serialize_option( $records );

		$stale->boot();
		if ( $stale_first ) {
			$this->publish_core_add_on_api();
		}
		$hooks->fire( 'plugins_loaded' );

		self::assertSame( 18, constant( 'RAN_BOOSTER_ADDON_API_VERSION' ) );
		self::assertSame( array( 'plugins_loaded', 'admin_notices' ), $hooks->action_hooks() );
		self::assertSame( array(), $hooks->filter_hooks() );
		foreach ( array(
			'ran_booster_release_tracking_ready',
			'ran_booster_prospective_release_ready',
			'admin_post_ran_booster_release_deployments_enable',
			'admin_post_ran_booster_release_deployments_refresh',
			'admin_post_ran_booster_release_deployments_return_to_branch',
			'admin_post_ran_booster_release_deployments_change_channel',
			'admin_post_ran_booster_release_deployments_install',
			'admin_post_ran_booster_release_deployments_workflow_inspect',
			'admin_post_ran_booster_release_deployments_workflow_setup',
			'admin_post_ran_booster_release_deployments_workflow_outcome',
			'admin_post_ran_booster_release_deployments_workflow_update_inspect',
			'admin_post_ran_booster_release_deployments_workflow_update_setup',
			'wp_ajax_ran_booster_release_deployments_list_candidates',
			'wp_ajax_ran_booster_release_deployments_inspect',
		) as $legacy_hook ) {
			$hooks->fire( $legacy_hook, new \stdClass() );
		}

		self::assertSame( 0, $stale->facades );
		self::assertSame( 0, $stale->targets );
		self::assertSame( 0, $stale->credential_reads );
		self::assertSame( 0, $stale->remote_calls );
		self::assertSame( 0, $stale->mutations );
		self::assertSame( array(), $GLOBALS['ran_booster_release_deployments_test_option_updates'] );
		self::assertSame( $before, $this->serialize_option( $GLOBALS['ran_booster_release_deployments_test_options']['ran_booster_release_deployments_setup_records'] ) );
	}

	private function serialize_option( mixed $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Raw option bytes are the cutover invariant.
		return serialize( $value );
	}

	/** Read the API version from Core without loading the rest of WordPress. */
	private function publish_core_add_on_api(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local bootstrap contract read.
		$bootstrap = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );
		self::assertIsString( $bootstrap );
		self::assertSame(
			1,
			preg_match( "/define\\(\\s*'RAN_BOOSTER_ADDON_API_VERSION'\\s*,\\s*([0-9]+)\\s*\\)/", $bootstrap, $match )
		);
		if ( ! isset( $match[1] ) ) {
			self::fail( 'Expected the Core add-on API version.' );
		}

		define( 'RAN_BOOSTER_ADDON_API_VERSION', (int) $match[1] );
	}
}
