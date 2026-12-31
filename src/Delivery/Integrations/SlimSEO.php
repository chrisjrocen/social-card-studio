<?php
/**
 * Slim SEO integration.
 *
 * Implements the Slim SEO half of SPEC.md §10.2.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Delivery\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies cards to Slim SEO.
 *
 * @since 0.1.0
 */
final class SlimSEO extends AbstractIntegration {

	/**
	 * Slim SEO keeps every post field in one serialised meta value.
	 */
	private const META = 'slim_seo';

	/**
	 * Identifier.
	 *
	 * @since 0.1.0
	 *
	 * @return string Identifier.
	 */
	public function id(): string {
		return 'slim-seo';
	}

	/**
	 * Plugin name.
	 *
	 * @since 0.1.0
	 *
	 * @return string Name.
	 */
	public function name(): string {
		return 'Slim SEO';
	}

	/**
	 * Whether Slim SEO is present.
	 *
	 * @since 0.1.0
	 *
	 * @return bool True when active.
	 */
	public function is_active(): bool {
		return defined( 'SLIM_SEO_VER' ) || class_exists( '\SlimSEO\Plugin' );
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
		return '' !== $this->manual_image_url( $post_id );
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
		$data = get_post_meta( $post_id, self::META, true );

		if ( ! is_array( $data ) ) {
			return '';
		}

		// Not a null check: Slim SEO stores an empty string for a field left blank.
		$facebook = trim( (string) ( $data['facebook_image'] ?? '' ) );

		return '' !== $facebook ? $facebook : trim( (string) ( $data['twitter_image'] ?? '' ) );
	}

	/**
	 * Registers Slim SEO's filters.
	 *
	 * `slim_seo_open_graph_tags` lists property names, not values. Values go through
	 * one filter per property.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function hook(): void {
		add_filter( 'slim_seo_open_graph_image', array( $this, 'filter_image' ), 20, 1 );
		add_filter( 'slim_seo_open_graph_image_width', array( $this, 'filter_width' ), 20, 1 );
		add_filter( 'slim_seo_open_graph_image_height', array( $this, 'filter_height' ), 20, 1 );
		add_filter( 'slim_seo_open_graph_image_alt', array( $this, 'filter_alt' ), 20, 1 );
		add_filter( 'slim_seo_twitter_card_image', array( $this, 'filter_image' ), 20, 1 );
	}

	/**
	 * Replaces the image URL.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $image Incoming URL.
	 *
	 * @return mixed Our card URL, or the incoming value.
	 */
	public function filter_image( $image ) {
		$card = $this->card_for_current( ! empty( $image ) );

		return null === $card ? $image : $card->url;
	}

	/**
	 * Reports our card's width.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $width Incoming width.
	 *
	 * @return mixed Our width, or the incoming value.
	 */
	public function filter_width( $width ) {
		$card = $this->card_for_current( ! empty( $width ) );

		return null === $card || ! $card->has_dimensions() ? $width : $card->width;
	}

	/**
	 * Reports our card's height.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $height Incoming height.
	 *
	 * @return mixed Our height, or the incoming value.
	 */
	public function filter_height( $height ) {
		$card = $this->card_for_current( ! empty( $height ) );

		return null === $card || ! $card->has_dimensions() ? $height : $card->height;
	}

	/**
	 * Reports our card's alt text.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $alt Incoming alt text.
	 *
	 * @return mixed Our alt text, or the incoming value.
	 */
	public function filter_alt( $alt ) {
		$card = $this->card_for_current( ! empty( $alt ) );

		return null === $card ? $alt : $card->alt;
	}
}
