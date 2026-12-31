<?php
/**
 * Rank Math integration.
 *
 * Implements the Rank Math half of SPEC.md §10.2.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Delivery\Integrations;

use ChrxDigital\SocialCardStudio\Delivery\ResolvedImage;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies cards to Rank Math.
 *
 * @since 0.1.0
 */
final class RankMath extends AbstractIntegration {

	private const META_URL         = 'rank_math_facebook_image';
	private const META_ID          = 'rank_math_facebook_image_id';
	private const TWITTER_META_URL = 'rank_math_twitter_image';
	private const TWITTER_META_ID  = 'rank_math_twitter_image_id';

	/**
	 * The card last handed to Rank Math.
	 *
	 * @var ResolvedImage|null
	 */
	private ?ResolvedImage $supplied = null;

	/**
	 * Identifier.
	 *
	 * @since 0.1.0
	 *
	 * @return string Identifier.
	 */
	public function id(): string {
		return 'rank-math';
	}

	/**
	 * Plugin name.
	 *
	 * @since 0.1.0
	 *
	 * @return string Name.
	 */
	public function name(): string {
		return 'Rank Math SEO';
	}

	/**
	 * Whether Rank Math is present and working.
	 *
	 * Until someone connects an account or skips that step, Rank Math prints nothing on
	 * the front end. Leaving the tags to it would then leave the page without any.
	 *
	 * @since 0.1.0
	 *
	 * @return bool True when active.
	 */
	public function is_active(): bool {
		if ( ! defined( 'RANK_MATH_VERSION' ) && ! class_exists( '\RankMath' ) ) {
			return false;
		}

		$unregistered = array( '\RankMath\Helper', 'is_invalid_registration' );

		return ! is_callable( $unregistered ) || ! $unregistered();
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
	 * Registers Rank Math's filters.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function hook(): void {
		add_filter( 'rank_math/opengraph/facebook/image', array( $this, 'filter_image' ), 20, 1 );
		add_filter( 'rank_math/opengraph/twitter/image', array( $this, 'filter_image' ), 20, 1 );
		add_filter( 'rank_math/opengraph/facebook/image_array', array( $this, 'filter_image_array' ), 20, 1 );
	}

	/**
	 * Replaces the image URL.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $image Incoming image URL.
	 *
	 * @return mixed Our card URL, or the incoming value.
	 */
	public function filter_image( $image ) {
		$card = $this->card_for_current( ! empty( $image ) );

		$this->supplied = $card;

		return null === $card ? $image : $card->url;
	}

	/**
	 * Describes our card.
	 *
	 * Rank Math keeps only the URL of a replaced image, and prints no size for an image
	 * it knows nothing about.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $image Incoming image: url, and optionally width, height, alt and type.
	 *
	 * @return mixed The image with our card's details, or the incoming value.
	 */
	public function filter_image_array( $image ) {
		$card = $this->supplied;

		if ( null === $card || ! is_array( $image ) || ( $image['url'] ?? '' ) !== $card->url ) {
			return $image;
		}

		$image['type'] = $card->mime;

		if ( $card->has_dimensions() ) {
			$image['width']  = $card->width;
			$image['height'] = $card->height;
		}

		if ( '' !== $card->alt ) {
			$image['alt'] = $card->alt;
		}

		return $image;
	}
}
