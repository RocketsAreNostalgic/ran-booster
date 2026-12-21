<?php
/**
 * Escaping, URL-encoding, and disable-guard view tests for package form field templates and branch readiness.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderSetupMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;

final class PackageFieldsViewTest extends TestCase {
	/** @return array<string, array{string, bool, bool, string, bool, bool, bool}> */
	public static function deployment_policy_cases(): array {
		return array(
			'branch webhook active dev' => array( 'automatic', true, true, 'branch', false, false, true ),
			'branch disabled hides dev' => array( 'disabled', true, true, 'branch', false, true, true ),
			'branch without webhooks'   => array( 'automatic', true, false, 'branch', true, false, false ),
			'release without webhooks'  => array( 'automatic', true, false, 'release_asset', false, false, false ),
			'no dev environment'        => array( 'manual', false, true, 'branch', false, false, false ),
		);
	}

	#[DataProvider( 'deployment_policy_cases' )]
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- Caller-bound variables read by deployment-policy.php.
	public function test_deployment_policy_enforces_disable_and_dev_warning_conditions(
		string $deployment_policy,
		bool $development_environment_detected,
		bool $provider_webhook_available,
		string $package_automation_source,
		bool $automatic_disabled,
		bool $warning_hidden,
		bool $warning_has_links
	): void {
		$provider_code            = 'gh&x=1';
		$package_operation_layout = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/deployment-policy.php';
		$html = (string) ob_get_clean();

		$is_automatic_disabled = 1 === preg_match( '/value="automatic"[^>]*disabled="disabled"/', $html );
		self::assertSame( $automatic_disabled, $is_automatic_disabled );
		if ( ! $development_environment_detected ) {
			self::assertStringNotContainsString( 'data-ran-booster-local-development-warning', $html );
			self::assertStringContainsString( 'tab=gh%26x%3D1&amp;panel=push-to-deploy', $html );
			return;
		}
		self::assertStringContainsString( $warning_hidden ? 'data-ran-booster-local-development-warning hidden' : 'data-ran-booster-local-development-warning ', $html );
		self::assertSame( $warning_has_links, str_contains( $html, 'tab=gh%26x%3D1&amp;panel=push-to-deploy' ) );
	}

	public function test_credential_repository_and_branch_readiness_fields_escape_and_encode_values(): void {
		$provider_code          = 'fixture';
		$selected_credential_id = 'profile"selected';
		$provider_options       = array(
			array(
				'code'                => 'fixture',
				'credential_profiles' => array(
					array(
						'id'         => $selected_credential_id,
						'label'      => '<script>label</script>',
						'kind'       => 'api-key',
						'kind_label' => 'API "key"',
						'detail'     => 'tenant: <img src=x>',
						'source'     => 'file',
						'configured' => true,
					),
				),
			),
			array(
				'code'                => 'other"provider',
				'credential_profiles' => array(
					array(
						'id'         => 'other-profile',
						'label'      => 'Other',
						'kind'       => 'api-key',
						'kind_label' => 'API key',
						'detail'     => '',
						'source'     => 'file',
						'configured' => true,
					),
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/credential.php';
		$cred_html = (string) ob_get_clean();
		self::assertStringContainsString( '&lt;script&gt;label&lt;/script&gt; — API &quot;key&quot; · tenant: &lt;img src=x&gt;', $cred_html );
		self::assertStringNotContainsString( '<script>', $cred_html );
		self::assertMatchesRegularExpression( '/value="profile&quot;selected"[^>]*selected="selected"/', $cred_html );
		self::assertMatchesRegularExpression( '/value="other-profile"[^>]*data-provider="other&quot;provider"[^>]*disabled="disabled"[^>]*hidden/', $cred_html );

		foreach ( array( false, true ) as $provider_browse_available ) {
			$package_view     = PackagePagePresenter::plugin();
			$repository_value = 'owner/"repo"';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/fields/repository.php';
			$repo_html = (string) ob_get_clean();
			self::assertStringContainsString( 'value="owner/&quot;repo&quot;"', $repo_html );
			self::assertStringContainsString( 'data-ran-booster-browse-available="' . ( $provider_browse_available ? '1' : '0' ) . '"', $repo_html );
		}

		foreach ( array( 'repo-id ', 'repo+id%20&view#part' ) as $saved_id ) {
			$provider_code              = 'gh';
			$provider_repository_id     = $saved_id;
			$provider_webhook_available = true;
			$repository_value           = 'owner/repo';
			$branch_value               = 'main';
			$saved_subdirectory_value   = '';
			$deployment_policy          = DeploymentPolicy::AUTOMATIC->value;
			$package_branch_readiness   = array( 'repository' => array( 'repository_id' => $saved_id ) );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/branch-readiness.php';
			$readiness_html = (string) ob_get_clean();
			if ( 1 !== preg_match( '~href="([^"]+)">Manage webhooks</a>~', $readiness_html, $matches ) ) {
				self::fail( 'Branch readiness must link to repository webhook settings.' );
			}
			$parts = wp_parse_url( html_entity_decode( $matches[1] ) );
			self::assertIsArray( $parts );
			$query = array();
			wp_parse_str( $parts['query'] ?? '', $query );
			self::assertSame( $saved_id, $query['repository'] ?? null );
			self::assertArrayNotHasKey( 'repository_view', $query );
		}
	}

	public function test_package_form_uses_neutral_credential_example_and_provider_setup_summary_verbatim(): void {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( array() );
		$build = static function ( string $code, ?string $example, ?string $hint ) use ( $secrets ): array {
			$provider = new class( $code, $example, $hint ) implements RepositoryProvider {
				use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

				public function __construct( private readonly string $code, private readonly ?string $example, private readonly ?string $hint ) {}
				public function get_metadata(): ProviderMetadata {
					$links = array(
						array(
							'label' => 'Docs',
							'url'   => 'https://example.test/tokens',
						),
					);
					$setup = null === $this->example
						? new ProviderSetupMetadata( 'Summary.', $links, 'Settings', 'Push', 'https://example.test/h', 'https://example.test/d' )
						: new ProviderSetupMetadata( 'Summary.', $links, 'Settings', 'Push', 'https://example.test/h', 'https://example.test/d', $this->example, (string) $this->hint );
					return new ProviderMetadata( ProviderCode::parse( $this->code ), 'Provider', 'https://example.test/', 'Owner', new ProviderAdminMetadata( array(), array(), $setup ) );
				}
			};
			return ( new ProviderSettingsPresenter( new ProviderRegistry( array( $provider ) ), $secrets, new CredentialUsageReader( new \RAN\Tests\Support\CredentialUsageDatabase(), 'wp_ran_booster_packages' ), new \RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore(), new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore() ) )->build_package_form( $code )['providers'][0];
		};

		self::assertSame( 'an access token', $build( 'fixture', null, null )['credential_example'] ?? null );
		self::assertSame( '', $build( 'fixture', null, null )['credential_permission_hint'] ?? null );
		self::assertSame( 'a personal access token', $build( 'supplied', 'a personal access token', 'Reads the repository. Needs Contents: read.' )['credential_example'] ?? null );
		self::assertSame( 'Reads the repository. Needs Contents: read.', $build( 'supplied', 'a personal access token', 'Reads the repository. Needs Contents: read.' )['credential_permission_hint'] ?? null );
	}
}
