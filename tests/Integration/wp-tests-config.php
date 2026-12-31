<?php
/**
 * WordPress test configuration, read from the environment.
 *
 * The database is emptied on every run, so it must be one made for the purpose.
 *
 * @package ChrxDigital\SocialCardStudio
 */

$scstudio_env = static function ( string $name, string $fallback ): string {
	$value = getenv( $name );

	return false === $value ? $fallback : $value;
};

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own configuration constants.
define( 'ABSPATH', rtrim( $scstudio_env( 'SCSTUDIO_WP_DIR', '' ), '/' ) . '/core/' );
define( 'DB_NAME', $scstudio_env( 'WP_DB_NAME', 'wptests' ) );
define( 'DB_USER', $scstudio_env( 'WP_DB_USER', 'root' ) );
define( 'DB_PASSWORD', $scstudio_env( 'WP_DB_PASSWORD', 'root' ) );
define( 'DB_HOST', $scstudio_env( 'WP_DB_HOST', '127.0.0.1' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', PHP_BINARY );
define( 'WP_DEBUG', true );
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This file is where it is defined.
