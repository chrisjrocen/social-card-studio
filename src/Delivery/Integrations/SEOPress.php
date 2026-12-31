<?php
/**
 * SEOPress integration.
 *
 * Implements the SEOPress half of SPEC.md §10.2.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Delivery\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies cards to SEOPress.
 *
 * @since 0.1.0
 */
final class SEOPress extends AbstractIntegration {

	private const META_URL         = '_seopress_social_fb_img';
	private const META_ID          = '_seopress_social_fb_img_attachment_id';
	private const TWITTER_META_URL = '_seopress_social_twitter_img';
	private const TWITTER_META_ID  = '_seopress_social_twitter_img_attachment_id';

	/**
	 * Identifier.
	 *
	 * @since 0.1.0
	 *
	 * @return string Identifier.
	 */
	public function id(): string {
		return 'seopress';
	}

	/**
	 * Plugin name.
	 *
	 * @since 0.1.0
	 *
	 * @return string Name.
	 */
	public function name(): string {
		return 'SEOPress';
	}

	/**
	 * Whether SEOPress is present and prints social tags.
	 *
	 * Its Open Graph tags are off until its setup wizard, or someone, turns them on.
	 *
	 * @since 0.1.0
	 *
	 * @return bool True when active.
	 */
	public function is_active(): bool {
		if ( ! defined( 'SEOPRESS_VERSION' ) && ! function_exists( 'seopress_get_service' ) ) {
			return false;
		}

		$features = (array) get_option( 'seopress_toggle', array() );
		$social   = (array) get_option( 'seopress_social_option_name', array() );

		return '1' === (string) ( $features['toggle-social'] ?? '' ) && '1' === (string) ( $social['seopress_social_facebook_og'] ?? '' );
	}

	/**
	 * Whether a human chose an image on this post.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return bool True when set.
	 */
	public function has_manual_image( int $post_id ): bool {
		return $this->manual_image_id( $post_id ) > 0 || '' !== $this->manual_image_url( $post_id );
	}

	/**
	 * The chosen attachment.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return int Attachment ID, or 0.
	 */
	public function manual_image_id( int $post_id ): int {
		$id = $this->meta_id( $post_id, self::META_ID );

		return $id > 0 ? $id : $this->meta_id( $post_id, self::TWITTER_META_ID );
	}

	/**
	 * The chosen URL.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string URL, or empty.
	 */
	public function manual_image_url( int $post_id ): string {
		$url = $this->meta_url( $post_id, self::META_URL );

		return '' !== $url ? $url : $this->meta_url( $post_id, self::TWITTER_META_URL );
	}

	/**
	 * Registers SEOPress's filters.
	 *
	 * Both filters carry finished markup, not a URL: SEOPress echoes whatever comes
	 * back straight into the head.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function hook(): void {
		add_filter( 'seopress_social_og_thumb', array( $this, 'filter_og' ), 20, 1 );
		add_filter( 'seopress_social_twitter_card_thumb', array( $this, 'filter_twitter' ), 20, 1 );
	}

	/**
	 * Replaces the og:image block.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $html Incoming markup.
	 *
	 * @return mixed Our markup, or the incoming value.
	 */
	public function filter_og( $html ) {
		$card = $this->card_for_current( is_string( $html ) && '' !== trim( $html ) );

		if ( null === $card ) {
			return $html;
		}

		$tags = array( 'og:image' => esc_url( $card->url ) );

		if ( str_starts_with( $card->url, 'https://' ) ) {
			$tags['og:image:secure_url'] = esc_url( $card->url );
		}

		if ( $card->has_dimensions() ) {
			$tags['og:image:width']  = (string) $card->width;
			$tags['og:image:height'] = (string) $card->height;
		}

		if ( '' !== $card->alt ) {
			$tags['og:image:alt'] = $card->alt;
		}

		$markup = '';

		foreach ( $tags as $property => $content ) {
			$markup .= sprintf( '<meta property="%s" content="%s">' . "\n", esc_attr( $property ), esc_attr( $content ) );
		}

		return $markup;
	}

	/**
	 * Replaces the twitter:image tag.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $html Incoming markup.
	 *
	 * @return mixed Our markup, or the incoming value.
	 */
	public function filter_twitter( $html ) {
		$card = $this->card_for_current( is_string( $html ) && '' !== trim( $html ) );

		return null === $card ? $html : sprintf( '<meta name="twitter:image" content="%s">', esc_url( $card->url ) );
	}
}
