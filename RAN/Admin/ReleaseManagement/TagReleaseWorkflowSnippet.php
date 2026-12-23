<?php
/**
 * Standalone tag-triggered GitHub Actions release workflow snippet builder and dialog renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\AdminPackageProjection;
use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\Component\ExternalLinkMarker;
use RAN\Admin\PackageDisplayProjection;
use RAN\Deployment\CredentialShapedRef;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\UpdaterSupport\V1\PackageDirectory;

/**
 * Renders the standalone tag-triggered `.github/workflows/release.yml` onboarding snippet
 * for GitHub repository-root packages.
 *
 * @internal
 */
final class TagReleaseWorkflowSnippet {
	public const CHECKOUT_ACTION   = 'actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6.1.0';
	public const WORKFLOW_FILENAME = '.github/workflows/release.yml';

	/**
	 * @return array{repository:string,slug:string,branch:string,header_file:string,yaml:string,github_url:string}|null
	 */
	public static function for_package( PackageDisplayProjection $package, ?ReleaseTrackingStatus $status ): ?array {
		if ( null === $status ) {
			return null;
		}
		$eligibility = $status->eligibility();
		if ( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED === $eligibility->code() ) {
			return null;
		}

		$branch       = $package instanceof AdminPackageProjection ? $package->branch() : '';
		$subdirectory = $package instanceof AdminPackageProjection ? $package->subdirectory() : '';

		return self::build(
			$package->type(),
			$package->identifier(),
			$eligibility->expected_update_uri(),
			$eligibility->package_root(),
			$branch,
			$subdirectory
		);
	}

	/**
	 * @return array{repository:string,slug:string,branch:string,header_file:string,yaml:string,github_url:string}|null
	 */
	public static function build(
		string $type,
		string $identifier,
		string $expected_update_uri,
		string $package_root,
		string $branch = '',
		string $subdirectory = ''
	): ?array {
		if ( '' !== trim( $subdirectory ) || ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}

		$repository = self::validated_github_repository( $expected_update_uri );
		if ( null === $repository ) {
			return null;
		}

		$slug = self::validated_slug( $package_root );
		if ( null === $slug ) {
			return null;
		}

		$header_file = self::validated_header_file( $type, $identifier, $slug );
		if ( null === $header_file ) {
			return null;
		}

		$safe_branch = self::validated_branch( $branch );
		if ( null === $safe_branch ) {
			return null;
		}

		$encoded_branch = implode( '/', array_map( 'rawurlencode', explode( '/', $safe_branch ) ) );
		$github_url     = 'https://github.com/' . $repository . '/new/' . $encoded_branch . '?filename=' . self::WORKFLOW_FILENAME;

		return array(
			'repository'  => $repository,
			'slug'        => $slug,
			'branch'      => $safe_branch,
			'header_file' => $header_file,
			'yaml'        => self::yaml( $repository, $slug, $header_file ),
			'github_url'  => $github_url,
		);
	}

	/**
	 * Render the secondary button that opens the Release setup guide dialog when JavaScript is available.
	 */
	public static function render_trigger_button(
		PackageDisplayProjection $package,
		?ReleaseTrackingStatus $status,
		string $surface = 'readiness'
	): void {
		if ( null === self::for_package( $package, $status ) ) {
			return;
		}
		?>
		<button
			type="button"
			class="<?php echo esc_attr( ButtonClasses::secondary() . ' hide-if-no-js' ); ?>"
			data-ran-booster-release-setup-guide-open="<?php echo esc_attr( $surface ); ?>"
			aria-haspopup="dialog"
			aria-controls="ran-booster-release-setup-guide-content"
		><?php esc_html_e( 'Release setup guide', 'ran-booster' ); ?></button>
		<?php
	}

	/**
	 * Render the Release setup guide dialog body inside a native `<details>` fallback for no-JS environments.
	 */
	public static function render_dialog_source( PackageDisplayProjection $package, ?ReleaseTrackingStatus $status ): void {
		$model = self::for_package( $package, $status );
		if ( null === $model ) {
			return;
		}

		$snippet_value      = $model['yaml'];
		$snippet_label      = __( 'GitHub Actions release workflow YAML', 'ran-booster' );
		$snippet_copy_label = __( 'Copy YAML', 'ran-booster' );
		$snippet_rows       = 16;
		?>
		<div class="ran-booster-release-setup-guide-source hide-if-js" data-ran-booster-release-setup-guide-source>
			<details id="ran-booster-release-setup-guide" class="ran-booster-settings-disclosure ran-booster-disclosure">
				<summary>
					<span class="ran-booster-section__title ran-booster-settings-disclosure__label"><?php esc_html_e( 'Release setup guide', 'ran-booster' ); ?></span>
				</summary>
				<div id="ran-booster-release-setup-guide-content" class="ran-booster-release-setup-guide__content ran-booster-disclosure__body" data-ran-booster-release-setup-guide-content>
					<p>
						<?php
						printf(
							/* translators: 1: workflow file path in the repository, 2: git archive command, 3: zip command. */
							esc_html__( 'Commit this standalone workflow to %1$s to build, verify and publish a release ZIP whenever you push a version tag. %2$s packages committed files only and ignores untracked or generated build output: if you add a Composer or asset build step, replace %2$s by staging and zipping the built directory (for example with %3$s).', 'ran-booster' ),
							'<code>' . esc_html( self::WORKFLOW_FILENAME ) . '</code>',
							'<code>git archive</code>',
							'<code>zip</code>'
						);
						?>
					</p>
					<?php include dirname( __DIR__, 3 ) . '/views/copy-setup-snippet.php'; ?>
					<p class="ran-booster-standalone-link-row">
						<a class="<?php echo esc_attr( ButtonClasses::secondary( false, true ) ); ?>" href="<?php echo esc_url( $model['github_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open in GitHub', 'ran-booster' ); ?> <?php echo ExternalLinkMarker::markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ExternalLinkMarker::markup() returns constant markup around an escaped translation. ?></a>
					</p>
					<p><?php esc_html_e( 'To publish a new release, push a version tag:', 'ran-booster' ); ?></p>
					<?php
					$copy_value = 'git tag vX.Y.Z && git push origin vX.Y.Z';
					$copy_label = __( 'Copy tag command', 'ran-booster' );
					include dirname( __DIR__, 3 ) . '/views/copy-displayed-value.php';
					?>
				</div>
			</details>
		</div>
		<?php
	}

	private static function yaml( string $repository, string $slug, string $header_file ): string {
		$update_uri = 'https://github.com/' . $repository;
		$checkout   = self::CHECKOUT_ACTION;

		return implode(
			"\n",
			array(
				'name: Release',
				'',
				'on:',
				'  push:',
				'    tags:',
				"      - 'v*'",
				'',
				'permissions:',
				'  contents: write',
				'',
				'jobs:',
				'  release:',
				'    runs-on: ubuntu-24.04',
				'    steps:',
				'      - uses: ' . $checkout,
				'        with:',
				'          persist-credentials: false',
				'',
				'      - name: Build and verify package ZIP',
				'        run: |',
				'          set -euo pipefail',
				'          VERSION="${GITHUB_REF_NAME#v}"',
				"          SLUG='" . $slug . "'",
				'          ZIP="${SLUG}-${VERSION}.zip"',
				'          # Packages committed files only and ignores untracked/generated build output.',
				'          # If you add Composer or JS/CSS build steps, replace git archive by staging and zipping the built directory (e.g., zip).',
				'          git archive --format=zip --prefix="${SLUG}/" -o "$ZIP" HEAD',
				'          STAGE="$(mktemp -d)"',
				'          unzip -q "$ZIP" -d "$STAGE"',
				'          php -- "${STAGE}/${SLUG}/' . $header_file . '" "$VERSION" \'' . $update_uri . "' <<'PHP'",
				'          <?php',
				'          $h = str_replace("\r", "\n", (string) file_get_contents($argv[1], false, null, 0, 8192));',
				'          $get = static fn (string $k): string => preg_match(\'/^[ \t\/*#@]*\' . preg_quote($k, \'/\') . \':(.*)$/mi\', $h, $m) ? trim((string) preg_replace(\'/\s*(?:\*\/|\?>).*/\', \'\', $m[1])) : \'\';',
				'          if ($get(\'Version\') !== $argv[2]) { echo "::error::Header Version mismatch\n"; exit(1); }',
				'          if ($get(\'Update URI\') !== $argv[3]) { echo "::error::Header Update URI mismatch\n"; exit(1); }',
				'          PHP',
				'          find "$STAGE" -type f -name \'*.php\' -print0 | xargs -0 -r -n 1 php -l >/dev/null',
				'',
				'      - name: Publish GitHub Release',
				'        env:',
				'          GH_TOKEN: ${{ secrets.GITHUB_TOKEN }}',
				'        run: |',
				'          set -euo pipefail',
				'          VERSION="${GITHUB_REF_NAME#v}"',
				'          ZIP="' . $slug . '-${VERSION}.zip"',
				'          CREATE_ARGS=(--draft --verify-tag --generate-notes)',
				'          if [[ "${VERSION%%+*}" == *-* ]]; then',
				'            CREATE_ARGS+=(--prerelease)',
				'          fi',
				'          gh release create "$GITHUB_REF_NAME" "$ZIP" "${CREATE_ARGS[@]}"',
				'          gh release edit "$GITHUB_REF_NAME" --draft=false',
			)
		) . "\n";
	}

	private static function validated_github_repository( string $expected_update_uri ): ?string {
		if ( 1 !== preg_match( '/\Ahttps:\/\/github\.com\/([A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\/[A-Za-z0-9._-]{1,100})\z/D', $expected_update_uri, $matches ) ) {
			return null;
		}
		$repository = $matches[1];
		$parts      = explode( '/', $repository, 2 );
		$repo_name  = $parts[1];
		if ( '.' === $repo_name || '..' === $repo_name || str_ends_with( strtolower( $repo_name ), '.git' ) ) {
			return null;
		}

		return $repository;
	}

	private static function validated_slug( string $slug ): ?string {
		if ( '' === $slug
			|| 1 !== preg_match( '/\A[A-Za-z0-9._-]{1,128}\z/D', $slug )
			|| '.' === $slug
			|| '..' === $slug
			|| ! PackageDirectory::is_valid_name( $slug ) ) {
			return null;
		}

		return $slug;
	}

	private static function validated_header_file( string $type, string $identifier, string $slug ): ?string {
		if ( 'theme' === $type ) {
			return $identifier === $slug ? 'style.css' : null;
		}

		$parts = explode( '/', $identifier );
		if ( 2 !== count( $parts ) || $parts[0] !== $slug ) {
			return null;
		}

		return 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\.php\z/D', $parts[1] ) ? $parts[1] : null;
	}

	private static function validated_branch( string $branch ): ?string {
		$trimmed = trim( $branch );
		if ( '' === $trimmed ) {
			return 'main';
		}
		if ( 1 !== preg_match( '/\A[A-Za-z0-9._\/-]{1,255}\z/D', $trimmed )
			|| str_contains( $trimmed, '..' )
			|| str_starts_with( $trimmed, '/' )
			|| str_ends_with( $trimmed, '/' )
			|| ! GitReferenceSyntax::is_valid_named_reference( $trimmed ) ) {
			return null;
		}
		try {
			CredentialShapedRef::assert_safe( $trimmed );
		} catch ( CredentialShapedRef ) {
			return null;
		}

		return $trimmed;
	}
}
