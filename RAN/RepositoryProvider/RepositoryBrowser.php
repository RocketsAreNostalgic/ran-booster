<?php
/**
 * Optional provider capability for browsing accessible and public repositories.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RAN\Provider\ProviderCapability;

/**
 * Lists repositories for the package picker and optionally declares credentialed public-browse support.
 */
interface RepositoryBrowser extends ProviderCapability {

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult;

	/**
	 * Return metadata for credentialed public repository browsing, or null when unsupported.
	 *
	 * Implementations returning metadata must keep public-browse results public-only;
	 * the selected profile belongs to the browse/save-verification transaction and is
	 * never stored as a package credential.
	 */
	public function get_public_repository_browse_metadata(): ?PublicRepositoryBrowseMetadata;
}
