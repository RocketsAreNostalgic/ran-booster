<?php

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RAN\Provider\ProviderCapability;

interface RepositoryBranchLister extends ProviderCapability {

	public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult;
}
