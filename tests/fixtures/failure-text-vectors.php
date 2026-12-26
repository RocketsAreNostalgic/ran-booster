<?php
/**
 * Compact representative failure-text delegation vectors for Core sink tests.
 *
 * The exhaustive 600-line corpus lives in rocketsarenostalgic/updater-support and runs in its own CI;
 * Core tests use these representative vectors to prove BoosterLogger and Provider sinks delegate cleanly
 * to RAN\UpdaterSupport\V1\FailureText::strict(), display(), and identifier().
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

return array(
	'hostile'         => array(
		'empty'            => '',
		'control char'     => "Bad\nline",
		'markup tag'       => '<script>alert(1)</script>',
		'github token'     => sprintf( 'Token %s%s rejected.', 'ghp_', str_repeat( 'a', 20 ) ),
		'bitbucket token'  => sprintf( 'Token %s%s rejected.', 'ATBB', str_repeat( 'a', 22 ) ),
		'auth header'      => sprintf( '%s: %s %s', 'Authorization', 'Bearer', str_repeat( 'x', 20 ) ),
		'url query secret' => 'See https://example.test/help?token=abc for details.',
		'unix path'        => 'Failed to read /var/www/html/wp-config.php.',
		'over limit'       => str_repeat( 'a', 513 ),
	),
	'strict_only'     => array(
		'password prose' => 'The password may have expired; update it.',
		'secret prose'   => 'Check the client_secret value and retry.',
		'token prose'    => 'Check the token permissions and organisation approval.',
	),
	'display_only'    => array(
		'accented'        => 'café',
		'slash separator' => 'Plugin / theme',
	),
	'benign'          => array(
		'short prose'      => 'Settings saved; cached update offers could not be cleared.',
		'config name'      => 'Check RAN_BOOSTER_HISTORY_ROWS in wp-config.php, then run diagnostics again.',
		'webhook guidance' => 'Inspect the remote hook; its callback does not match this site.',
		'over sink limit'  => str_repeat( 'Plain prose. ', 40 ) . 'Ok.',
	),
	'identifiers'     => array(
		'fixed code'       => 'package_asset_missing',
		'http code'        => 'http_404',
		'dotted code'      => 'gh.credential.valid',
		'credential event' => 'credential_rejected',
	),
	'not_identifiers' => array(
		'empty'          => '',
		'github prefix'  => 'ghp_abc',
		'payment prefix' => 'sk_live_abc',
		'commit hex'     => 'da39a3ee5e6b4b0d3255bfef95601890afd80709',
		'uppercase'      => 'My-Step',
	),
);
