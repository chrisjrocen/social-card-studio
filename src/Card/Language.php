<?php
/**
 * Per-post card language.
 *
 * Implements the multilingual half of SPEC.md §17.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Card;

defined( 'ABSPATH' ) || exit;

/**
 * Works out which language a post's card is drawn in.
 *
 * Polylang and WPML store translations as separate posts, so each language already has
 * its own card. What differs is the text the plugin adds itself, the date and the
 * reading time, which must follow the post rather than whoever triggered the render.
 *
 * @since 1.0.0
 */
final class Language {

	/**
	 * The locale of a post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID, 0 for the site card.
	 *
	 * @return string Locale, e.g. "fr_FR".
	 */
	public static function for_post( int $post_id ): string {
		$locale = '';

		if ( $post_id > 0 && function_exists( 'pll_get_post_language' ) ) {
			$locale = (string) pll_get_post_language( $post_id, 'locale' );
		} elseif ( $post_id > 0 && defined( 'ICL_SITEPRESS_VERSION' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's documented API.
			$details = apply_filters( 'wpml_post_language_details', null, $post_id );
			$locale  = is_array( $details ) ? (string) ( $details['locale'] ?? '' ) : '';
		}

		/**
		 * Filters the language a card is drawn in.
		 *
		 * @since 1.0.0
		 *
		 * @param string $locale  Locale, e.g. "fr_FR".
		 * @param int    $post_id Post ID, 0 for the site card.
		 */
		return (string) apply_filters( 'scstudio_card_language', '' !== $locale ? $locale : get_locale(), $post_id );
	}

	/**
	 * Runs a callback in a post's language.
	 *
	 * @since 1.0.0
	 *
	 * @template T
	 *
	 * @param int      $post_id  Post ID, 0 for the site card.
	 * @param callable $callback Work to do.
	 *
	 * @phpstan-param callable(): T $callback
	 *
	 * @return mixed Whatever the callback returned.
	 *
	 * @phpstan-return T
	 */
	public static function within( int $post_id, callable $callback ): mixed {
		// Also corrects a render started from wp-admin, which otherwise runs in the
		// language of the user's own dashboard.
		$switched = switch_to_locale( self::for_post( $post_id ) );

		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}
}
