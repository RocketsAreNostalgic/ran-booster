<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderProfileListPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Webhook\WebhookStateStore;


final class ProviderSettingsExpiryProjectionTest extends TestCase {

	/** @return iterable<string, array{int}> */
	public static function profile_counts(): iterable {
		yield 'empty' => array( 0 );
		yield 'single' => array( 1 );
		yield 'many' => array( 128 );
	}

	#[DataProvider( 'profile_counts' )]
	public function test_package_choices_skip_discarded_expiry_work_and_remain_fresh( int $count ): void {
		$profiles = array();
		for ( $index = 0; $index < $count; ++$index ) {
			$profiles[] = array(
				'id'            => 'saved_' . $index,
				'label'         => 'Saved ' . $index,
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'Example' ),
				'source'        => 0 === $index % 2 ? 'file' : 'constant',
				'configured'    => true,
			);
		}
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::exactly( 4 ) )->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$profiles ): array {
				return $profiles;
			}
		);
		$secrets->expects( self::never() )->method( 'credential_material' );
		$observations = new InMemoryCredentialExpiryObservationStore();
		$database     = new CredentialUsageDatabase();
		$presenter    = $this->presenter( $secrets, $observations, $database );
		$choices      = $presenter->build_package_list();
		self::assertSame( 0, $observations->read_count );
		self::assertSame( array(), $database->prepared );
		foreach ( $choices as $provider ) {
			self::assertCount( $count, $provider['credential_profiles'] );
			foreach ( $provider['credential_profiles'] as $index => $profile ) {
				self::assertSame(
					array(
						'id'         => 'saved_' . $index,
						'label'      => 'Saved ' . $index,
						'kind'       => 'api-key',
						'kind_label' => 'Fixture API key',
						'detail'     => 'Tenant: Example',
						'source'     => $profiles[ $index ]['source'],
						'configured' => true,
					),
					$profile
				);
			}
		}
		$profiles = array();
		foreach ( $presenter->build_package_list() as $provider ) {
			self::assertSame( array(), $provider['credential_profiles'] );
		}
		self::assertSame( 0, $observations->read_count );
	}

	public function test_settings_keep_expiry_details_and_refresh_observations(): void {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				array(
					'id'         => 'saved',
					'kind'       => 'api-key',
					'label'      => 'Saved',
					'configured' => true,
				),
			)
		);
		$observations           = new InMemoryCredentialExpiryObservationStore();
		$observations->document = array(
			'version'  => 1,
			'profiles' => array( 'fixture' => array( 'saved' => array( 'manual_expires_on' => '2020-01-01' ) ) ),
		);
		$presenter              = $this->presenter( $secrets, $observations, new CredentialUsageDatabase() );
		$first                  = $presenter->build( 'fixture' )['credential_profiles'][0];
		self::assertSame( 2, $observations->read_count );
		self::assertSame( '2020-01-01', $first['expiry']['manual_expires_on'] );
		self::assertSame( 'expired', $first['expiry_status']['stage'] );
		$observations->document = array();
		$second                 = $presenter->build( 'fixture' )['credential_profiles'][0];
		self::assertSame( 4, $observations->read_count );
		self::assertSame( array(), $second['expiry'] );
		self::assertSame( 'unknown', $second['expiry_status']['stage'] );
	}

	public function test_the_package_forms_without_any_provider_are_empty_and_hold_a_stored_provider_as_unavailable(): void {
		$presenter = new ProviderSettingsPresenter(
			new ProviderRegistry(),
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		);

		self::assertSame(
			array(
				'default_provider' => '',
				'providers'        => array(),
				'restore_args'     => array( 'page' => 'ran-booster-extensions' ),
			),
			$presenter->build_package_form()
		);
		// With no GitHub selection to review, every provider is restored from Extensions.
		self::assertSame( array( 'page' => 'ran-booster-extensions' ), $presenter->provider_restore_args( 'gh' ) );
		self::assertSame( array( 'page' => 'ran-booster-extensions' ), $presenter->provider_restore_args( 'bb' ) );
		$existing = $presenter->build_existing_package_form( 'gh' );
		self::assertSame( 'gh', $existing['default_provider'] );
		self::assertFalse( $existing['providers'][0]['available'] );
		self::assertSame( array(), $presenter->build_package_list() );
	}

	public function test_profile_summaries_use_the_approved_copy(): void {
		$presenter   = new \RAN\Admin\ProviderProfileListPresenter();
		$healthy_row = array(
			'configured'    => true,
			'expiry_status' => array( 'stage' => 'future' ),
		);
		$one         = $presenter->profile_summaries( false, array( $healthy_row ), false, 1, 1, 0 );
		$many        = $presenter->profile_summaries( false, array( $healthy_row ), false, 2, 2, 0 );
		self::assertSame( 'No expiry alerts', $one['credential']['status'] );
		self::assertSame( 'No saved credentials are expired or expiring within 30 days.', $one['credential']['description'] );
		self::assertSame( '1 local secret can verify signed deliveries. It does not prove a remote webhook exists.', $one['webhook']['description'] );
		self::assertSame( '2 local secrets can verify signed deliveries. They do not prove a remote webhook exists.', $many['webhook']['description'] );
	}

	/** @return iterable<string, array{string, array<string, bool>, bool, string, bool}> */
	public static function webhook_rejection_link_cases(): iterable {
		yield 'signature_mismatch authorized' => array(
			'signature_mismatch',
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
			),
			false,
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">signing secret</a>',
			true,
		);
		yield 'profiles_missing multisite' => array(
			'profiles_missing',
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
			),
			true,
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=gh&amp;view=signing-secrets">signing secret</a>',
			true,
		);
		yield 'profile_invalid without activate_plugins' => array(
			'profile_invalid',
			array(
				'manage_options'   => true,
				'activate_plugins' => false,
			),
			false,
			'Review and re-save the secret.',
			false,
		);
		yield 'secret_store_unavailable authorized' => array( 'secret_store_unavailable', array( 'manage_options' => true ), false, 'Review <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>.', true );
		yield 'secret_store_unavailable unauthorized' => array( 'secret_store_unavailable', array( 'manage_options' => false ), false, 'Review Secure credential storage.', false );
		yield 'request_too_large authorized' => array( 'request_too_large', array( 'manage_options' => true ), false, 'Use Reinstall on the <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;panel=repositories">affected package</a>', true );
		yield 'unknown reason logging link' => array( 'processing_failure', array( 'manage_options' => true ), false, 'Enable temporary capture in <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">Logging</a>', true );
		yield 'unknown reason unauthorized' => array( 'processing_failure', array( 'manage_options' => false ), false, 'Enable temporary capture in Logging if you need to trace a fresh delivery.', false );
	}

	/** @param array<string, bool> $caps */
	#[DataProvider( 'webhook_rejection_link_cases' )]
	public function test_storage_summaries_and_webhook_rejections_gate_action_links( string $reason, array $caps, bool $multisite, string $expected, bool $expects_link ): void {
		$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
		$GLOBALS['ran_booster_test_capabilities']      = $caps;
		try {
			$stored    = array(
				'@rejected:gh' => array(
					'schema_version' => WebhookStateStore::SCHEMA_VERSION,
					'reason'         => $reason,
					'rejected_at'    => '2026-12-20T10:00:00Z',
				),
			);
			$store     = new WebhookStateStore(
				static fn (): bool => true,
				static fn (): array => array(
					'exists' => true,
					'value'  => $stored,
				)
			);
			$presenter = new ProviderProfileListPresenter( null, $store );
			$summaries = $presenter->profile_summaries( true, array(), false, 0, 0, 0 );
			$prefix    = $multisite ? 'https://example.test/wp-admin/network/' : 'https://example.test/wp-admin/';
			if ( true === ( $caps['manage_options'] ?? true ) ) {
				$storage_link = '<a href="' . $prefix . 'admin.php?page=ran-booster-settings#ran-booster-storage">encrypted credential storage</a>';
				self::assertStringContainsString( $storage_link, (string) ( $summaries['credential']['description_html'] ?? '' ) );
				self::assertStringContainsString( $storage_link, (string) ( $summaries['webhook']['description_html'] ?? '' ) );
			} else {
				self::assertStringNotContainsString( '<a ', (string) ( $summaries['credential']['description_html'] ?? '' ) );
				self::assertStringNotContainsString( '<a ', (string) ( $summaries['webhook']['description_html'] ?? '' ) );
			}

			$projected     = $presenter->project(
				array(
					'provider'            => array(
						'code'         => 'gh',
						'label'        => 'GitHub',
						'capabilities' => array( 'webhooks' => true ),
					),
					'provider_list_state' => array_fill_keys( array( 'search', 'kind', 'scope', 'status', 'orderby', 'order' ), '' ) + array(
						'paged'    => 1,
						'per_page' => 20,
					),
				)
			);
			$rejected_html = (string) ( $projected['webhook_last_rejected']['description_html'] ?? '' );
			self::assertStringContainsString( $expected, $rejected_html );
			self::assertSame( $expects_link, str_contains( $rejected_html, '<a ' ) );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	private function presenter( SecretsFile $secrets, InMemoryCredentialExpiryObservationStore $observations, CredentialUsageDatabase $database ): ProviderSettingsPresenter {
		return new ProviderSettingsPresenter(
			new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ), new ExternalFixtureProvider( 'second' ) ) ),
			$secrets,
			new CredentialUsageReader( $database, 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			$observations
		);
	}
}
