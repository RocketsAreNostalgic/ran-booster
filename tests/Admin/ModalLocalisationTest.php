<?php
/**
 * Localisation tests for server-rendered provider modal copy.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ModalLocalisationTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_test_translations'] = array(
			'ran-booster' => array(
				'Add repository credential'           => 'Ajouter un identifiant de depot',
				'Add webhook secret'                  => 'Ajouter un secret webhook',
				'Close'                               => 'Fermer',
				'Label (required)'                    => 'Etiquette (requis)',
				'%s (required)'                       => '%s (requis)',
				'Credential type'                     => 'Type d’identifiant',
				'Credential secret'                   => 'Secret d’identifiant',
				'Scope'                               => 'Portee',
				'Target (required)'                   => 'Cible (requis)',
				'e.g. Deployment access'              => 'p. ex. acces de deploiement',
				'e.g. Organization webhooks'          => 'p. ex. webhooks d’organisation',
				'Save credential'                     => 'Enregistrer l’identifiant',
				'Save webhook secret'                 => 'Enregistrer le secret webhook',
				'Cancel'                              => 'Annuler',
				'Delete repository credential?'       => 'Supprimer l’identifiant de depot ?',
				'Permanently remove %1$s from this site. Revoke it at %2$s to invalidate it elsewhere.' => 'Retirer definitivement %1$s de ce site. Revoquez-le chez %2$s pour l’invalider ailleurs.',
				'About deleting credentials'          => 'A propos de la suppression des identifiants',
				'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.' => 'La suppression retire l’identifiant du stockage chiffre de Booster sur ce site uniquement. Revoquez le jeton chez le fournisseur Git pour l’invalider partout, y compris dans les sauvegardes.',
				'Booster has verified that no managed package currently uses this credential.' => 'Booster a verifie qu’aucun paquet gere n’utilise cet identifiant.',
				'Public lookup reverts to Anonymous.' => 'La recherche publique revient a Anonymous.',
				'About public lookup fallback'        => 'A propos du repli de recherche publique',
				'Deleting this credential returns %1$s public repository lookup to Anonymous and the Git provider’s public API limits.' => 'La suppression rend la recherche publique de %1$s a Anonymous et aux limites de l’API publique du fournisseur.',
				'Connected packages switch before deletion.' => 'Les paquets connectes basculent avant la suppression.',
				'About replacement options'           => 'A propos des options de remplacement',
				'Delete'                              => 'Supprimer',
				'About %s'                            => 'A propos de %s',
				'About expiry and automatic removal'  => 'A propos de l’expiration et de la suppression automatique',
				'%1$s — already configured'           => '%1$s — deja configure',
			),
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_admin_test_translations'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_modal_core_copy_translates_without_changing_provider_data_or_interaction_contracts(): void {
		$html = $this->render_modals();

		self::assertStringContainsString( 'id="ran-booster-access-modal-title" class="ran-booster-dialog__title">Ajouter un identifiant de depot</h2>', $html );
		self::assertStringContainsString( 'id="ran-booster-webhook-modal-title" class="ran-booster-dialog__title">Ajouter un secret webhook</h2>', $html );
		self::assertSame( 0, substr_count( $html, 'role="dialog"' ) );
		self::assertSame( 4, substr_count( $html, 'class="ran-booster-dialog__header"' ) );
		self::assertSame( 4, substr_count( $html, 'class="ran-booster-dialog__description"' ) );
		self::assertStringNotContainsString( 'ran-booster-portability__password-visibility" data-access-secret-visibility', $html );
		self::assertStringContainsString( 'class="wp-hide-pw ran-booster-secret-field__visibility" data-access-secret-visibility', $html );
		self::assertSame( 4, substr_count( $html, 'data-dialog-footer' ) );
		self::assertStringContainsString( '>Etiquette (requis) <input id="ran-booster-access-label" type="text" name="ran_booster[label]"', $html );
		self::assertStringContainsString( 'placeholder="p. ex. acces de deploiement"', $html );
		self::assertStringContainsString( 'placeholder="p. ex. webhooks d’organisation"', $html );
		self::assertStringContainsString( '>Portee <select id="ran-booster-webhook-scope" name="ran_booster[scope]"', $html );
		self::assertStringContainsString( 'class="ran-booster-webhook-target-label">Cible (requis)</span>', $html );
		self::assertStringContainsString( '>Enregistrer l’identifiant</button>', $html );
		self::assertStringContainsString( '>Enregistrer le secret webhook</button>', $html );
		self::assertStringContainsString( '>Supprimer</button>', $html );
		self::assertStringContainsString( 'id="ran-booster-delete-access-modal-description">Retirer definitivement <strong data-delete-credential-label></strong> de ce site. Revoquez-le chez Provider &lt;data&gt; pour l’invalider ailleurs.</p>', $html );
		self::assertStringContainsString( 'A propos de la suppression des identifiants</span>', $html );
		self::assertStringContainsString( 'La suppression retire l’identifiant du stockage chiffre de Booster sur ce site uniquement. Revoquez le jeton chez le fournisseur Git pour l’invalider partout, y compris dans les sauvegardes.</p>', $html );
		self::assertStringContainsString( 'Booster a verifie qu’aucun paquet gere n’utilise cet identifiant.', $html );
		self::assertStringContainsString( 'La recherche publique revient a Anonymous.', $html );
		self::assertStringContainsString( 'A propos du repli de recherche publique</span>', $html );
		self::assertStringContainsString( 'recherche publique de Provider &lt;data&gt; a Anonymous', $html );
		self::assertStringContainsString( 'Les paquets connectes basculent avant la suppression.</span>', $html );
		self::assertStringContainsString( 'A propos des options de remplacement</span>', $html );
		self::assertStringContainsString( 'workspace — deja configure</option>', $html );
		self::assertStringContainsString( 'workspace/example — deja configure</option>', $html );

		self::assertStringContainsString( 'data-provider-label="Provider &lt;data&gt;"', $html );
		self::assertStringContainsString( '>Provider credential kind</option>', $html );
		self::assertStringContainsString( '<label for="ran-booster-access-config-provider-field"><span data-credential-config-label>Provider field (requis)</span></label>', $html );
		self::assertStringContainsString( 'A propos de Provider field</span>', $html );
		self::assertStringContainsString( 'A propos de l’expiration et de la suppression automatique</span>', $html );
		self::assertStringContainsString( '<input id="ran-booster-access-config-provider-field" type="text"', $html );
		self::assertStringContainsString( 'placeholder="provider-field-placeholder" value=""', $html );
		self::assertStringContainsString( '>Provider scope</option>', $html );
		self::assertStringContainsString( 'data-target-label="Provider target"', $html );
		self::assertStringContainsString( 'value="workspace" data-webhook-profile-id="workspace-hook" disabled', $html );
		self::assertStringContainsString( 'value="workspace/example" data-webhook-profile-id="repository-hook" disabled', $html );

		self::assertStringContainsString( 'id="ran-booster-access-modal-title"', $html );
		self::assertStringContainsString( 'data-delete-credential-label', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="save-access-profile"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="swap-access-profile"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="delete-access-profile"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="save-webhook-profile"', $html );
		self::assertStringNotContainsString( 'ran-booster-save-secrets', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-credential|create-access-profile|provider-code"', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-credential|create-webhook-profile|provider-code"', $html );
		self::assertSame( 2, substr_count( $html, 'name="_wpnonce" value=""' ) );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:swap-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertSame( 4, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 4, substr_count( $html, 'hx-sync="this:drop"' ) );
	}

	private function render_modals(): string {
		$has_credential_settings = true;
		$has_webhook_settings    = true;
		$provider                = array(
			'code'             => 'provider-code',
			'label'            => 'Provider <data>',
			'credential_kinds' => array(
				array(
					'code'               => 'provider-kind',
					'label'              => 'Provider credential kind',
					'secret_label'       => 'Provider secret label',
					'secret_placeholder' => 'provider-secret-placeholder',
					'fields'             => array(
						array(
							'key'         => 'provider-field',
							'label'       => 'Provider field',
							'type'        => 'text',
							'placeholder' => 'provider-field-placeholder',
							'description' => 'Provider field description',
							'required'    => true,
						),
					),
				),
			),
			'webhook_scopes'   => array(
				array(
					'code'               => 'owner',
					'label'              => 'Provider scope',
					'requires_target'    => true,
					'target_label'       => 'Provider target',
					'target_placeholder' => 'provider-target-placeholder',
					'description'        => 'Provider scope description',
				),
			),
		);
		$webhook_profiles        = array(
			array(
				'id'     => 'workspace-hook',
				'scope'  => 'owner',
				'target' => 'workspace',
			),
			array(
				'id'     => 'repository-hook',
				'scope'  => 'repository',
				'target' => 'workspace/example',
			),
		);
		$managed_repositories    = array(
			'owners'       => array( 'workspace' ),
			'repositories' => array( array( 'target' => 'workspace/example' ) ),
		);

		$credentials_url = '/wp-admin/admin.php?page=ran-booster&tab=provider-code&view=credentials';
		$credential_form = array(
			'open'          => false,
			'id'            => '',
			'label'         => '',
			'kind'          => 'provider-kind',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';

		return (string) ob_get_clean();
	}
}
