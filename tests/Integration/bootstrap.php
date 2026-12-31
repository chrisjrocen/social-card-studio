<?php
/**
 * PHPUnit bootstrap for the integration suite.
 *
 * Runs the plugin inside a real WordPress with a real database. Set SCSTUDIO_WP_DIR to
 * a directory prepared by bin/install-wp-tests.sh.
 *
 * SCSTUDIO_SEO_PLUGIN may name an installed SEO plugin by its main file, for example
 * "slim-seo/slim-seo.php". It is then active for the whole run, and only the tests
 * written for that situation make sense: use --group seo-plugin.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

$scstudio_wp_dir  = rtrim( (string) getenv( 'SCSTUDIO_WP_DIR' ), '/' );
$scstudio_library = $scstudio_wp_dir . '/lib/vendor/wp-phpunit/wp-phpunit';

if ( ! is_readable( $scstudio_library . '/includes/functions.php' ) ) {
	fwrite( STDERR, "Set SCSTUDIO_WP_DIR to a directory prepared by bin/install-wp-tests.sh.\n" );
	exit( 1 );
}

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );

define( 'SCSTUDIO_TESTING', true );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once $scstudio_library . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		$seo_plugin = (string) getenv( 'SCSTUDIO_SEO_PLUGIN' );

		if ( '' !== $seo_plugin ) {
			// Some plugins find their own files through this list.
			tests_add_filter(
				'pre_option_active_plugins',
				static fn (): array => array( $seo_plugin )
			);

			// What finishing the plugin's setup wizard saves. Without it, Rank Math and
			// SEOPress print no social tags.
			if ( '1' !== getenv( 'SCSTUDIO_SEO_FRESH' ) ) {
				tests_add_filter( 'pre_option_rank_math_registration_skip', static fn (): bool => true );
				tests_add_filter( 'pre_option_seopress_toggle', static fn (): array => array( 'toggle-social' => '1' ) );
				tests_add_filter(
					'pre_option_seopress_social_option_name',
					static fn (): array => array(
						'seopress_social_facebook_og'  => '1',
						'seopress_social_twitter_card' => '1',
					)
				);
			}

			require WP_PLUGIN_DIR . '/' . $seo_plugin;
		}

		require dirname( __DIR__, 2 ) . '/social-card-studio.php';
	}
);

require_once $scstudio_library . '/includes/bootstrap.php';
