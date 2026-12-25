<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

/** Builds a minimal real Dashboard with unconfigured package operations for isolated unit tests. */
trait BuildsStubDashboard {

	private function dashboard(): Dashboard {
		$database = new Database();
		$secrets  = new SecretsFile( null, array() );
		$registry = new ProviderRegistry( array() );

		return new Dashboard(
			$database,
			new PluginRepository( $database ),
			new Booster(),
			new ThemeRepository( $database ),
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry )
		);
	}
}
