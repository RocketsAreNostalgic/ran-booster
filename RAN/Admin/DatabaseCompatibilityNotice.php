<?php
/**
 * Persistent administrator notice rendered when the site database is unsupported or not ready.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Admin\Component\AdminNotice;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;

/**
 * Persistent warning for an active site outside Booster's database envelope.
 */
final class DatabaseCompatibilityNotice {

	private bool $rendered = false;

	public function __construct(
		private Database $database,
		private ?string $screen_id = null
	) {
	}

	public function should_render(): bool {
		return current_user_can( 'manage_options' )
			&& BoosterNoticeScope::allows( $this->screen_id )
			&& null !== $this->message();
	}

	public function render(): void {
		if ( $this->rendered || ! $this->should_render() ) {
			return;
		}
		$this->rendered = true;
		$description    = '<p>' . esc_html( $this->message() ?? '' ) . ' ' . wp_kses(
			WebhookDisplayModel::link_sentence(
				/* translators: 1: opening link tag to Installation; 2: closing link tag. */
				__( 'Existing Booster data was left unchanged. Review %1$sInstallation%2$s before re-enabling deployments.', 'ran-booster' ),
				( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=ran-booster&tab=troubleshooting&panel=installation',
				true,
				false
			),
			array( 'a' => array( 'href' => true ) )
		) . '</p>';
		AdminNotice::print(
			'error',
			$description,
			array(
				'title'      => __( 'Booster database operations are paused', 'ran-booster' ),
				'inline'     => BoosterNoticeScope::is_booster_screen(),
				'global'     => true,
				'attributes' => array( 'data-ran-booster-database-compatibility-notice' => true ),
			)
		);
	}

	private function message(): ?string {
		if ( ! $this->database->is_supported() ) {
			return DatabaseCompatibilityFailure::translated_requirement();
		}

		// The notice names Installation once, in its own linked sentence, so it omits the exception text's pointer.
		return $this->database->is_ready() ? null : DatabaseLifecycleFailure::translated_summary();
	}
}
