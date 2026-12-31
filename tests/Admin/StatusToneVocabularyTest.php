<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\Component\StatusBadge;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use ReflectionMethod;

/**
 * StatusBadge::INTENTS is the one list of status tones. A tone any producer
 * emits, any validator accepts or any renderer draws derives from it, so a tone
 * accepted in one place cannot be rejected, fatally, in another.
 */
final class StatusToneVocabularyTest extends TestCase {

	/** @return array<string,array{string}> */
	public static function tones(): array {
		$cases = array();
		foreach ( array_keys( StatusBadge::INTENTS ) as $tone ) {
			$cases[ $tone ] = array( $tone );
		}

		return $cases;
	}

	#[DataProvider( 'tones' )]
	public function test_every_tone_maps_to_an_intent_the_badge_stylesheet_supports( string $tone ): void {
		self::assertContains( StatusBadge::INTENTS[ $tone ], StatusBadge::SUPPORTED_INTENTS );
		self::assertSame( StatusBadge::INTENTS[ $tone ], StatusBadge::intent_for( $tone ) );
	}

	#[DataProvider( 'tones' )]
	public function test_the_repository_normaliser_accepts_every_tone_in_details_and_badges( string $tone ): void {
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$details    = new ReflectionMethod( $normalizer, 'assert_details' );
		$badges     = new ReflectionMethod( $normalizer, 'badges' );

		$details->invoke(
			$normalizer,
			array(
				array(
					'key'   => 'tone',
					'label' => 'Tone',
					'value' => 'Value',
					'tone'  => $tone,
				),
			)
		);
		$result = $badges->invoke(
			$normalizer,
			array(
				array(
					'label' => 'Badge',
					'tone'  => $tone,
				),
			)
		);
		self::assertIsArray( $result );
		self::assertSame( $tone, $result[0]['tone'] );
	}

	public function test_the_repository_normaliser_still_rejects_a_tone_outside_the_vocabulary(): void {
		$normalizer = new ProviderRepositoryRowsNormalizer();
		$this->expectException( LogicException::class );
		( new ReflectionMethod( $normalizer, 'badges' ) )->invoke(
			$normalizer,
			array(
				array(
					'label' => 'Badge',
					'tone'  => 'future',
				),
			)
		);
	}

	#[DataProvider( 'tones' )]
	public function test_the_package_page_presenter_accepts_every_tone( string $tone ): void {
		$presenter = PackagePagePresenter::plugin();
		$rows      = ( new ReflectionMethod( $presenter, 'normalize_extension_rows' ) )->invoke(
			$presenter,
			array(
				'p' => array(
					'badges' => array(
						array(
							'label' => 'Badge',
							'tone'  => $tone,
						),
					),
				),
			),
			array( 'p' => true ),
			array( 'p' => true )
		);
		self::assertIsArray( $rows );
		self::assertSame( $tone, $rows['p']['badges'][0]['tone'] );
	}

	public function test_the_package_page_presenter_still_rejects_a_tone_outside_the_vocabulary(): void {
		$presenter = PackagePagePresenter::plugin();
		$this->expectException( LogicException::class );
		( new ReflectionMethod( $presenter, 'normalize_extension_rows' ) )->invoke(
			$presenter,
			array(
				'p' => array(
					'badges' => array(
						array(
							'label' => 'Badge',
							'tone'  => 'future',
						),
					),
				),
			),
			array( 'p' => true ),
			array( 'p' => true )
		);
	}

	#[DataProvider( 'tones' )]
	public function test_every_renderer_draws_the_intent_the_vocabulary_names( string $tone ): void {
		$expected = StatusBadge::detail_intent( $tone );
		$marker   = 'data-ran-booster-badge-intent="' . $expected . '"';

		self::assertStringContainsString(
			$marker,
			RepositoryTableRenderer::detail_value_markup(
				array(
					'value' => 'Value',
					'tone'  => $tone,
				)
			)
		);

		ob_start();
		( new RepositoryTableRenderer() )->render(
			'heading',
			array(
				array(
					'repository' => 'owner/repository',
					'historical' => true,
					'details'    => array(
						array(
							'label' => 'Fact',
							'value' => 'Value',
							'tone'  => $tone,
						),
					),
				),
			)
		);
		self::assertStringContainsString( $marker, (string) ob_get_clean() );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="' . StatusBadge::intent_for( $tone ) . '"', StatusBadge::markup( 'Value', $tone ) );
	}

	public function test_badge_omits_data_attribute_names_with_a_trailing_newline(): void {
		$attributes = array( 'data-status' => 'ready' );
		$valid      = StatusBadge::markup( 'Status', 'ok', $attributes );
		self::assertStringContainsString( 'data-status="ready"', $valid );
		self::assertSame( $valid, StatusBadge::markup( 'Status', 'ok', $attributes + array( "data-status\n" => 'other' ) ) );
	}

	public function test_only_a_pending_detail_differs_from_the_standalone_badge(): void {
		foreach ( array_keys( StatusBadge::INTENTS ) as $tone ) {
			if ( 'pending' === $tone ) {
				self::assertSame( 'none', StatusBadge::detail_intent( $tone ) );
				self::assertSame( 'informational', StatusBadge::intent_for( $tone ) );
				continue;
			}
			self::assertSame( StatusBadge::intent_for( $tone ), StatusBadge::detail_intent( $tone ), 'The tone "' . $tone . '" must not have a detail-specific intent.' );
		}
		self::assertSame( 'none', StatusBadge::intent_for( 'future' ) );
		self::assertSame( 'none', StatusBadge::detail_intent( 'future' ) );
	}

	public function test_the_script_badge_intent_list_matches_the_stylesheet_intents(): void {
		$script = $this->read( 'assets/ran-booster-cards.js' );
		if ( 1 !== preg_match( '/const badgeIntents = \[([^\]]*)\]/', $script, $match ) ) {
			self::fail( 'The script badge intent list was not found.' );
		}
		preg_match_all( "/'([a-z-]+)'/", $match[1], $items );
		self::assertSame( StatusBadge::SUPPORTED_INTENTS, $items[1] );
		self::assertContains( 'draft', StatusBadge::SUPPORTED_INTENTS );
		self::assertSame( 'none', StatusBadge::intent_for( 'neutral' ) );
		self::assertStringContainsString( 'is-draft-intent" data-ran-booster-badge data-ran-booster-badge-intent="draft">Inactive</span>', StatusBadge::for_intent( 'Inactive', 'draft' ) );
	}

	public function test_no_presenter_or_view_carries_the_retired_badge_class_vocabulary(): void {
		$root  = dirname( __DIR__, 2 );
		$files = array();
		foreach ( array( 'RAN/Admin', 'views' ) as $directory ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $directory, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
					$files[] = substr( $file->getPathname(), strlen( $root ) + 1 );
				}
			}
		}
		self::assertContains( 'RAN/Admin/WebhookManagement/Display/WebhookDisplayModel.php', $files );
		foreach ( $files as $file ) {
			self::assertStringNotContainsString( 'ran-booster-badge--', $this->read( $file ), $file );
		}
	}

	public function test_every_literal_tone_in_the_views_and_historical_status_tones_is_in_the_vocabulary(): void {
		$checked = 0;
		foreach ( array( 'views/packages/index.php' ) as $path ) {
			$source       = $this->read( $path );
			$view_checked = 0;
			foreach ( array( 'activity_badge_variants' ) as $name ) {
				if ( 1 !== preg_match( '/\$' . $name . '\s*=\s*array\((.*?)\n\t*\);/s', $source, $block ) ) {
					continue;
				}
				preg_match_all( '/=>\s*\'([a-z]+)\'/', $block[1], $tones );
				foreach ( $tones[1] as $tone ) {
					++$view_checked;
					++$checked;
					self::assertArrayHasKey( $tone, StatusBadge::INTENTS, 'The tone "' . $tone . '" in ' . $path . ' is not in the vocabulary.' );
				}
			}
			preg_match_all( "/StatusBadge::print_tone\(\s*(?:[^(),;]+|\([^()]*\))+\s*,\s*'([a-z]+)'\s*[),]/", $source, $print_tones );
			foreach ( $print_tones[1] as $tone ) {
				++$view_checked;
				++$checked;
				self::assertArrayHasKey( $tone, StatusBadge::INTENTS, 'The tone "' . $tone . '" in ' . $path . ' is not in the vocabulary.' );
			}
			self::assertGreaterThan( 0, $view_checked, 'Expected at least one literal status tone in ' . $path . '.' );
		}
		foreach ( array( DeploymentOutcomeMessage::ACTIVITY_STATE_TONES, DeploymentOutcomeMessage::ACTIVITY_STRIPE_TONES ) as $map ) {
			foreach ( $map as $state => $tone ) {
				++$checked;
				self::assertArrayHasKey( $tone, StatusBadge::INTENTS, 'The activity tone "' . $tone . '" for state "' . $state . '" is not in the vocabulary.' );
			}
		}
		$source          = $this->read( 'RAN/Admin/WebhookManagement/Display/WebhookDisplayModel.php' );
		$history_checked = 0;
		if ( 1 !== preg_match( '/function history_details\(.*?\n\t\}\n/s', $source, $method ) ) {
			self::fail( 'The history details method was not found.' );
		}
		preg_match_all( "/'tone'\s*=>\s*[^,\n]+/", $method[0], $tone_lines );
		foreach ( $tone_lines[0] as $line ) {
			preg_match_all( "/'([a-z]+)'/", substr( $line, (int) strpos( $line, '=>' ) ), $tones );
			foreach ( $tones[1] as $tone ) {
				++$history_checked;
				++$checked;
				self::assertArrayHasKey( $tone, StatusBadge::INTENTS, 'The history detail tone "' . $tone . '" is not in the vocabulary.' );
			}
		}
		self::assertGreaterThan( 0, $history_checked, 'Expected at least one literal status tone in WebhookDisplayModel::history_details().' );
		self::assertGreaterThan( 8, $checked );
	}

	private function read( string $path ): string {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/' . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local source file.
		if ( false === $source ) {
			self::fail( 'The source could not be read: ' . $path );
		}

		return $source;
	}
}
