<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Secrets\CredentialAuthority;

/**
 * @phpstan-import-type PackageProviderSettings from \RAN\Admin\ProviderSettingsPresenter
 */
final class CredentialAuthorityTest extends TestCase {

	#[After]
	public function forget_capabilities(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
	}

	public function test_secret_authority_needs_both_capabilities(): void {
		foreach ( array( array( true, true, true ), array( true, false, false ), array( false, true, false ) ) as list( $manage, $activate, $held ) ) {
			$this->capabilities( $manage, $activate );

			self::assertSame( $held, CredentialAuthority::held() );
		}
	}

	public function test_a_user_with_authority_gets_the_package_choices_back_byte_for_byte(): void {
		$this->capabilities( true, true );
		$settings = $this->settings();

		// Strict sameness compares every key, value, type and order.
		self::assertSame( $settings, ProviderSettingsPresenter::package_choices( $settings, 'gh', 'credential_1' ) );
		self::assertSame( $settings, ProviderSettingsPresenter::package_choices( $settings ) );
	}

	public function test_a_package_only_user_keeps_only_the_exact_own_credential_on_its_stored_provider(): void {
		$this->capabilities( true, false );
		$settings = $this->settings();

		$create = ProviderSettingsPresenter::package_choices( $settings );
		$edit   = ProviderSettingsPresenter::package_choices( $settings, 'gh', 'credential_2' );
		$gap    = ProviderSettingsPresenter::package_choices( $settings, 'gh', 'credential_2 ' );

		foreach ( array( $create, $edit, $gap ) as $choices ) {
			self::assertSame( array( 'default_provider', 'providers', 'restore_args' ), array_keys( $choices ) );
			self::assertSame( 'gh', $choices['default_provider'] );
			self::assertSame( array( 'page' => 'ran-booster' ), $choices['restore_args'] ?? null );
			foreach ( $choices['providers'] as $index => $provider ) {
				self::assertSame( '', $provider['default_credential_id'] );
				self::assertNull( $provider['public_lookup'] );
				self::assertSame( '', $provider['credentials_url'] );
				self::assertSame( $settings['providers'][ $index ]['label'], $provider['label'] );
				self::assertSame( array_keys( $settings['providers'][ $index ] ), array_keys( $provider ) );
			}
		}
		self::assertSame( array( array(), array() ), array_column( $create['providers'], 'credential_profiles' ) );
		self::assertSame( array( array(), array() ), array_column( $gap['providers'], 'credential_profiles' ) );
		self::assertSame( array( array( 'credential_2' ), array() ), array_map( static fn ( array $provider ): array => array_column( $provider['credential_profiles'], 'id' ), $edit['providers'] ) );
	}

	public function test_public_lookup_and_validate_controls_require_credential_authority(): void {
		$provider            = array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'capabilities'     => array( 'credentials' => true ),
			'credential_kinds' => array(),
		);
		$credential_profiles = array(
			array(
				'id'         => 'cred_1',
				'label'      => 'Lookup',
				'configured' => true,
			),
		);
		$render_lookup       = static function () use ( $provider, $credential_profiles ): string {
			$public_lookup_profile = array(
				'configured_id' => 'cred_1',
				'stale'         => false,
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-public-lookup-profile.php';

			return (string) ob_get_clean();
		};

		$this->capabilities( true, false );
		$without = $render_lookup();
		self::assertStringNotContainsString( 'save-public-lookup-profile', $without );
		self::assertStringNotContainsString( '_wpnonce', $without );
		self::assertStringContainsString( 'disabled', $without );

		$this->capabilities( true, true );
		$with = $render_lookup();
		self::assertStringContainsString( 'save-public-lookup-profile', $with );
		self::assertStringContainsString( '_wpnonce', $with );

		$render_credentials = static function ( bool $authority ) use ( $provider ): string {
			$credential_authority_held          = $authority;
			$has_credential_settings            = true;
			$credentials_read_only              = false;
			$credentials_url                    = 'admin.php?page=ran-booster&tab=gh&view=credentials';
			$credential_return_url              = null;
			$credential_replacement_options     = array();
			$credential_scopes                  = array();
			$credential_sort_urls               = array();
			$credential_validation_feedback     = null;
			$file_mods_notice_id                = 'ran-booster-provider-file-mods-notice';
			$package_type_labels                = array( 'plugin' => 'Plugin' );
			$provider_list_action_url           = 'admin.php';
			$provider_list_state                = array(
				'orderby'  => 'name',
				'order'    => 'asc',
				'per_page' => 20,
				'kind'     => '',
				'scope'    => '',
				'search'   => '',
			);
			$credential_pagination              = array(
				'item_count_label' => '1 item',
				'page_label'       => 'Page 1 of 1',
				'current'          => 1,
				'pages'            => 1,
				'per_page'         => 20,
				'action_url'       => 'admin.php',
				'hidden_fields'    => array(),
				'previous_url'     => '',
				'next_url'         => '',
			);
			$credential_list                    = array(
				'rows'    => array(
					array(
						'id'                  => 'cred_1',
						'label'               => 'Deploy',
						'configuration_label' => '',
						'kind'                => 'classic',
						'kind_label'          => 'PAT',
						'scope_label'         => 'All',
						'usage_label'         => 'Unused',
						'usage_listed'        => 0,
						'health_label'        => 'OK',
						'configured'          => true,
						'editable'            => true,
						'source'              => 'file',
						'profile_index'       => 0,
						'configuration_json'  => '{}',
						'expiry'              => array(),
						'expiry_status'       => array(),
						'provider_expires_on' => '',
						'usage'               => array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						),
					),
				),
				'total'   => 1,
				'pages'   => 1,
				'current' => 1,
			);
			$provider_management_table_renderer = new \RAN\Admin\Component\ProviderManagementTableRenderer();
			$render_credential_package_item     = static function (): void {};
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/credentials.php';

			return (string) ob_get_clean();
		};

		self::assertStringNotContainsString( 'validate-access-profile', $render_credentials( false ) );
		self::assertStringContainsString( 'validate-access-profile', $render_credentials( true ) );
	}

	public function test_package_credential_field_renders_selected_missing_profile_and_warning(): void {
		$provider_code          = 'gh';
		$selected_credential_id = 'cred_deleted_1';
		$provider_options       = array(
			array(
				'code'                => 'gh',
				'credential_profiles' => array(),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/credential.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Missing profile (cred_deleted_1)', $html );
		self::assertStringContainsString( 'data-ran-booster-missing-credential', $html );
		self::assertStringContainsString( 'ran-booster-credential-id-missing', $html );
	}

	private function capabilities( bool $manage, bool $activate ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => $manage,
			'activate_plugins' => $activate,
		);
	}

	/** @return PackageProviderSettings */
	private function settings(): array {
		$profile  = static fn ( string $id ): array => array(
			'id'         => $id,
			'label'      => $id,
			'kind'       => 'pat',
			'kind_label' => 'Token',
			'detail'     => '',
			'source'     => 'sidecar',
			'configured' => true,
		);
		$provider = static fn ( string $code, string $label ): array => array(
			'code'                                   => $code,
			'label'                                  => $label,
			'owner_label'                            => 'Owner',
			'repository_url_base'                    => 'https://example.test/',
			'credentials_url'                        => 'admin.php?page=ran-booster&tab=' . $code . '&view=credentials',
			'available'                              => true,
			'browse'                                 => true,
			'credentialed_public_browse'             => true,
			'provider_default_public_lookup_profile' => true,
			'deploy'                                 => true,
			'webhooks'                               => true,
			'default_credential_id'                  => 'credential_1',
			'credential_profiles'                    => array( $profile( 'credential_1' ), $profile( 'credential_2' ) ),
			'public_lookup'                          => array(
				'supports_default' => true,
				'configured_id'    => 'credential_1',
				'configured_label' => 'Lookup',
				'stale'            => false,
			),
		);

		return array(
			'default_provider' => 'gh',
			'providers'        => array( $provider( 'gh', 'GitHub' ), $provider( 'bb', 'Bitbucket' ) ),
			'restore_args'     => array( 'page' => 'ran-booster' ),
		);
	}
}
