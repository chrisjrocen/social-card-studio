<?php
/**
 * Note shown beside a setting locked by the network.
 *
 * Implements the site half of SPEC.md §16.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Admin;

use ChrxDigital\SocialCardStudio\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Explains why a field cannot be changed.
 *
 * @since 1.0.0
 */
final class LockNote {

	/**
	 * Prints the note when the field is locked.
	 *
	 * @since 1.0.0
	 *
	 * @param Settings $settings Plugin settings.
	 * @param string   $path     Dotted setting path.
	 *
	 * @return void
	 */
	public static function render( Settings $settings, string $path ): void {
		if ( ! $settings->is_locked( $path ) ) {
			return;
		}

		echo '<p class="description"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' .
			esc_html__( 'Set by your network administrator.', 'social-card-studio' ) .
			'</p>';
	}
}
