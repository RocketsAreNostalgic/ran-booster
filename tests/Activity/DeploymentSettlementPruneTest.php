<?php
/**
 * SQLite-backed SQL proof that ActivityStore pruning preserves unresolved deployment rows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Activity;

use PDO;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Tests\Support\InMemoryWpdb;

require_once __DIR__ . '/ActivityWordPressFunctions.php';

final class DeploymentSettlementPruneTest extends TestCase {
	public function test_prune_protects_unresolved_deployments_with_and_without_settlement_fact(): void {
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			self::markTestSkipped( 'SQLite is required for the SQL pruning proof.' );
		}
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new PDO( 'sqlite::memory:' );
		$database->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$database->exec( 'CREATE TABLE activity (id INTEGER PRIMARY KEY, status TEXT, facts TEXT, sort_at TEXT, started_at TEXT, context_key TEXT, purpose TEXT, subject_type TEXT, subject_identity TEXT, adoption_token TEXT, context TEXT, effect TEXT, reason TEXT, completed_at TEXT, deployment_attempt_id INTEGER, deployment_state TEXT, deployment_resolved_at TEXT, provenance TEXT, operation TEXT, stage TEXT)' );
		$insert = $database->prepare( 'INSERT INTO activity VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)' );
		self::assertNotFalse( $insert );
		foreach ( array( 'needs_attention', 'needs_attention', 'failed', 'failed' ) as $index => $state ) {
			$facts = array(
				'deployment_attempt_id'  => $index + 1,
				'deployment_state'       => $state,
				'deployment_resolved_at' => null,
			);
			if ( 1 === $index % 2 ) {
				$facts['deployment_settled_by'] = 'runner_throw';
			}
			$insert->execute( array( $index + 1, 'failed' === $state ? 'failed' : 'incomplete', \RAN\Activity\wp_json_encode( $facts ), '2000-01-01 00:00:00', '2000-01-01 00:00:00', 'key', 'branch.check', 'plugin', 'example', null, '', 'none', '', null, $index + 1, $state, null, 'core', 'update', '' ) );
		}
		$connection                = InMemoryWpdb::from_pdo( $database );
		$connection->handle_insert = static function (): never {
			throw new \LogicException( 'The pruning proof does not insert through this adapter.' );
		};

		$store = new ActivityStore( $connection, 'activity' );
		self::assertSame( 2, $store->prune( array() ) );
		$remaining = $database->query( 'SELECT id FROM activity ORDER BY id' );
		self::assertNotFalse( $remaining );
		self::assertSame( array( 1, 2 ), $remaining->fetchAll( PDO::FETCH_COLUMN ) );
		foreach ( $connection->queries as $sql ) {
			self::assertStringNotContainsString( 'JSON_EXTRACT', $sql );
		}

		// Real SQL proof for native release update decisive outcomes, refusal exclusion, and success clearing.
		$token   = 'gh:repo-rel:44444444-4444-4444-8444-444444444444';
		$key     = hash( 'sha256', "plugin\0rel/rel.php\0{$token}\0" );
		$package = array(
			array(
				'subject_type'     => 'plugin',
				'subject_identity' => 'rel/rel.php',
				'adoption_token'   => $token,
			),
		);
		$insert->execute( array( 10, 'failed', '{}', '2026-12-05 10:00:00', '2026-12-05 10:00:00', $key, null, 'plugin', 'rel/rel.php', $token, '', 'none', 'upgrader_failed', '2026-12-05 10:00:00', null, null, null, 'core', 'package.update', '' ) );
		$insert->execute( array( 11, 'rejected', '{}', '2026-12-05 10:05:00', '2026-12-05 10:05:00', $key, null, 'plugin', 'rel/rel.php', $token, '', 'none', 'working_copy', '2026-12-05 10:05:00', null, null, null, 'core', 'package.update', '' ) );
		$insert->execute( array( 12, 'failed', '{}', '2026-12-05 10:06:00', '2026-12-05 10:06:00', $key, null, 'plugin', 'rel/rel.php', $token, '', 'none', 'policy_blocked', '2026-12-05 10:06:00', null, null, null, 'core', 'package.update', '' ) );
		$failed = $store->decisive_update_outcomes( $package );
		self::assertTrue( $failed['available'] );
		self::assertSame( 'failed', $failed['outcomes'][0]['state'] );
		self::assertSame( '10', (string) ( $failed['outcomes'][0]['record']['id'] ?? '' ) );

		$insert->execute( array( 13, 'incomplete', '{}', '2026-12-05 10:10:00', '2026-12-05 10:10:00', $key, null, 'plugin', 'rel/rel.php', $token, '', 'none', '', '2026-12-05 10:10:00', null, null, null, 'core', 'package.update', 'release_update.unconfirmed' ) );
		$review = $store->decisive_update_outcomes( $package );
		self::assertSame( 'needs_review', $review['outcomes'][0]['state'] );
		self::assertSame( '13', (string) ( $review['outcomes'][0]['record']['id'] ?? '' ) );

		$insert->execute( array( 14, 'succeeded', '{}', '2026-12-05 10:15:00', '2026-12-05 10:15:00', $key, null, 'plugin', 'rel/rel.php', $token, '', 'none', 'release_updated', '2026-12-05 10:15:00', null, null, null, 'core', 'package.update', '' ) );
		$cleared = $store->decisive_update_outcomes( $package );
		self::assertSame( 'clear', $cleared['outcomes'][0]['state'] );
		self::assertSame( '14', (string) ( $cleared['outcomes'][0]['record']['id'] ?? '' ) );

		// Successful in-place Branch <-> Releases switches clear prior failures; failed/rejected switches do not.
		$branch_token = 'gh:repo-sw:55555555-5555-4555-8555-555555555555';
		$branch_key   = hash( 'sha256', "plugin\0sw/sw.php\0{$branch_token}\0" );
		$sw_package   = array(
			array(
				'subject_type'     => 'plugin',
				'subject_identity' => 'sw/sw.php',
				'adoption_token'   => $branch_token,
			),
		);
		$insert->execute( array( 20, 'failed', '{"deployment_attempt_id":20}', '2026-12-05 11:00:00', '2026-12-05 11:00:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'upgrader_failed', '2026-12-05 11:00:00', 20, 'failed', null, 'core', 'update', '' ) );
		$insert->execute( array( 21, 'failed', '{}', '2026-12-05 11:05:00', '2026-12-05 11:05:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'release_switch_failed', '2026-12-05 11:05:00', null, null, null, 'core', 'package.switch', '' ) );
		$insert->execute( array( 22, 'rejected', '{}', '2026-12-05 11:06:00', '2026-12-05 11:06:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'release_switch_refused', '2026-12-05 11:06:00', null, null, null, 'core', 'package.switch', '' ) );
		$still_failed = $store->decisive_update_outcomes( $sw_package );
		self::assertSame( 'failed', $still_failed['outcomes'][0]['state'] );
		self::assertSame( '20', (string) ( $still_failed['outcomes'][0]['record']['id'] ?? '' ) );

		$insert->execute( array( 23, 'succeeded', '{}', '2026-12-05 11:10:00', '2026-12-05 11:10:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'release_enabled', '2026-12-05 11:10:00', null, null, null, 'core', 'package.switch', '' ) );
		$cleared_release = $store->decisive_update_outcomes( $sw_package );
		self::assertSame( 'clear', $cleared_release['outcomes'][0]['state'] );
		self::assertSame( '23', (string) ( $cleared_release['outcomes'][0]['record']['id'] ?? '' ) );

		$insert->execute( array( 24, 'failed', '{}', '2026-12-05 11:15:00', '2026-12-05 11:15:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'upgrader_failed', '2026-12-05 11:15:00', null, null, null, 'core', 'package.update', '' ) );
		$insert->execute( array( 25, 'failed', '{}', '2026-12-05 11:16:00', '2026-12-05 11:16:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'branch_switch_failed', '2026-12-05 11:16:00', null, null, null, 'core', 'package.switch_to_branch', '' ) );
		$insert->execute( array( 26, 'rejected', '{}', '2026-12-05 11:17:00', '2026-12-05 11:17:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'branch_switch_refused', '2026-12-05 11:17:00', null, null, null, 'core', 'package.switch_to_branch', '' ) );
		$still_rel_failed = $store->decisive_update_outcomes( $sw_package );
		self::assertSame( 'failed', $still_rel_failed['outcomes'][0]['state'] );
		self::assertSame( '24', (string) ( $still_rel_failed['outcomes'][0]['record']['id'] ?? '' ) );

		$insert->execute( array( 27, 'succeeded', '{}', '2026-12-05 11:20:00', '2026-12-05 11:20:00', $branch_key, null, 'plugin', 'sw/sw.php', $branch_token, '', 'none', 'branch_restored', '2026-12-05 11:20:00', null, null, null, 'core', 'package.switch_to_branch', '' ) );
		$cleared_branch = $store->decisive_update_outcomes( $sw_package );
		self::assertSame( 'clear', $cleared_branch['outcomes'][0]['state'] );
		self::assertSame( '27', (string) ( $cleared_branch['outcomes'][0]['record']['id'] ?? '' ) );
	}

	public function test_needs_attention_persists_allowlisted_facts_and_latest_release_update_outcome_honors_precedence(): void {
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			self::markTestSkipped( 'SQLite is required for the SQL outcome proof.' );
		}
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new PDO( 'sqlite::memory:' );
		$database->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$database->exec( 'CREATE TABLE activity (id INTEGER PRIMARY KEY AUTOINCREMENT, correlation TEXT, sort_at TEXT, started_at TEXT, completed_at TEXT, provider TEXT, subject_type TEXT, subject_identity TEXT, adoption_token TEXT, context TEXT, context_key TEXT, operation TEXT, purpose TEXT, provenance TEXT, actor INTEGER, status TEXT, stage TEXT DEFAULT "", reason TEXT DEFAULT "", message TEXT, remediation TEXT, facts TEXT, effect TEXT DEFAULT "none", deployment_attempt_id INTEGER, deployment_state TEXT, deployment_resolved_at TEXT)' );
		$connection = InMemoryWpdb::from_pdo( $database );
		$store      = new ActivityStore( $connection, 'activity' );
		$token      = 'gh:repo-rel:66666666-6666-4666-8666-666666666666';
		$other      = 'gh:repo-rel:77777777-7777-4777-8777-777777777777';
		$key        = hash( 'sha256', "plugin\0rel/rel.php\0{$token}\0" );
		$insert     = $database->prepare( 'INSERT INTO activity (id, correlation, sort_at, started_at, completed_at, provider, subject_type, subject_identity, adoption_token, context, context_key, operation, purpose, provenance, actor, status, stage, reason, message, remediation, facts, effect, deployment_attempt_id, deployment_state, deployment_resolved_at) VALUES (?, ?, ?, ?, ?, "gh", "plugin", "rel/rel.php", ?, "", ?, "package.update", NULL, "core", 1, ?, ?, ?, "", "", ?, "none", NULL, NULL, NULL)' );
		self::assertNotFalse( $insert );
		$add = static fn ( int $id, ?string $at, string $status, string $reason, string $stage = '', string $facts = '{}', ?string $tok = null ) => $insert->execute( array( $id, sprintf( '%032x', $id ), $at ?? '2026-12-05 10:07:00', $at ?? '2026-12-05 10:07:00', $at, $tok ?? $token, null === $tok ? $key : hash( 'sha256', "plugin\0rel/rel.php\0{$tok}\0" ), $status, $stage, $reason, $facts ) );

		// 1. Fresh adoption and prior-adoption isolation.
		$add( 1, '2026-12-05 09:00:00', 'failed', 'upgrader_failed', '', '{"offered_version":"1.9.0"}', $other );
		self::assertSame( array( true, null, null ), array_values( $store->latest_release_update_outcome( 'plugin', 'rel/rel.php', $token ) ) );

		// 2. Post-adoption refusal alone shows as refused while decisive_update_outcomes stays clear.
		$add( 2, '2026-12-05 10:00:00', 'rejected', 'install_rejected', '', '{"diagnostic_code":"target_is_working_copy","offered_version":"2.0.0"}' );
		$refused = $store->latest_release_update_outcome( 'plugin', 'rel/rel.php', $token );
		self::assertSame( array( true, 'refused', '2' ), array( $refused['available'], $refused['state'], (string) ( $refused['record']['id'] ?? '' ) ) );
		self::assertSame(
			'clear',
			$store->decisive_update_outcomes(
				array(
					array(
						'subject_type'     => 'plugin',
						'subject_identity' => 'rel/rel.php',
						'adoption_token'   => $token,
					),
				)
			)['outcomes'][0]['state']
		);

		// 3. Active decisive failed outcome outranks a later refusal (Point 3b).
		$add( 3, '2026-12-05 10:05:00', 'failed', 'upgrader_failed', '', '{"offered_version":"2.0.0"}' );
		$add( 4, '2026-12-05 10:06:00', 'rejected', 'install_rejected', '', '{"diagnostic_code":"policy_blocked","offered_version":"2.0.0"}' );
		$failed = $store->latest_release_update_outcome( 'plugin', 'rel/rel.php', $token );
		self::assertSame( array( 'failed', '3' ), array( $failed['state'], (string) ( $failed['record']['id'] ?? '' ) ) );

		// 4. Active needs_review via needs_attention($facts) persists facts and outranks a later refusal; invalid facts fail closed.
		$add( 5, null, 'incomplete', '' );
		self::assertFalse( $store->needs_attention( 5, 'release_update.unconfirmed', 'Uncertain.', array( 'offered_version' => 'ghp_secretcanary12345678901234567890' ) ) );
		self::assertTrue(
			$store->needs_attention(
				5,
				'release_update.unconfirmed',
				'Update to 2.1.0 may not have finished. Check the installed version.',
				array(
					'offered_version' => '2.1.0',
					'diagnostic_code' => 'unverified_install_result',
				)
			)
		);
		$add( 50, '2099-01-01 00:00:00', 'rejected', 'install_rejected', '', '{"diagnostic_code":"maintenance_active","offered_version":"2.1.0"}' );
		$review = $store->latest_release_update_outcome( 'plugin', 'rel/rel.php', $token );
		self::assertSame( array( 'needs_review', '5', '{"diagnostic_code":"unverified_install_result","offered_version":"2.1.0"}' ), array( $review['state'], (string) ( $review['record']['id'] ?? '' ), $review['record']['facts'] ?? null ) );

		// 5. Clearing success clears prior failure, needs_review, and refusals; a later refusal (even same-second) shows again.
		$add( 60, '2099-01-02 00:00:00', 'succeeded', 'release_updated', '', '{"offered_version":"2.1.0"}' );
		self::assertSame( array( true, null, null ), array_values( $store->latest_release_update_outcome( 'plugin', 'rel/rel.php', $token ) ) );
		$add( 61, '2099-01-02 00:00:00', 'rejected', 'install_rejected', '', '{"diagnostic_code":"binding_fence_lost","offered_version":"2.2.0"}' );
		$after = $store->latest_release_update_outcome( 'plugin', 'rel/rel.php', $token );
		self::assertSame( array( 'refused', '61' ), array( $after['state'], (string) ( $after['record']['id'] ?? '' ) ) );

		// 6. Invalid subject type and unavailable storage fail closed.
		self::assertFalse( $store->latest_release_update_outcome( 'site', 'site', $token )['available'] );
		$GLOBALS['ran_booster_activity_options'] = array();
		self::assertFalse( $store->latest_release_update_outcome( 'plugin', 'rel/rel.php', $token )['available'] );
	}
}
