<?php
/**
 * Decides when to advertise the lazy endpoint.
 *
 * Implements the "important subtlety" of SPEC.md §10.3.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Delivery;

use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Offers the endpoint URL for a post that has no card yet.
 *
 * Shared by our own tags and by every SEO integration. When only our own tags did
 * this, installing an SEO plugin silently switched off back-catalogue coverage.
 *
 * @since 1.0.0
 */
final class LazyOffer {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param CardRepository $repository Card meta storage.
	 * @param Priority       $priority   Priority rule.
	 * @param Settings       $settings   Plugin settings.
	 * @param Endpoint       $endpoint   Lazy endpoint.
	 */
	public function __construct(
		private readonly CardRepository $repository,
		private readonly Priority $priority,
		private readonly Settings $settings,
		private readonly Endpoint $endpoint
	) {}

	/**
	 * The endpoint image for a post, when it should be advertised.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $post_id        Post being rendered.
	 * @param bool $seo_has_manual Whether a human set an image in the SEO plugin.
	 *
	 * @return ResolvedImage|null The endpoint image, or null.
	 */
	public function for_post( int $post_id, bool $seo_has_manual = false ): ?ResolvedImage {
		if ( $post_id <= 0 || ! (bool) $this->settings->get( 'triggers.lazy', true ) ) {
			return null;
		}

		if ( $this->repository->is_disabled( $post_id ) || null !== $this->repository->get( $post_id ) ) {
			return null;
		}

		// A card that could not be drawn will not draw on request either. The fallback
		// image is better than a link that answers 404.
		if ( '' !== $this->repository->failure( $post_id ) ) {
			return null;
		}

		if ( ! in_array( (string) get_post_type( $post_id ), (array) $this->settings->get( 'enabled_post_types', array() ), true ) ) {
			return null;
		}

		// The endpoint answers 404 for a draft or protected post, and a preview should not
		// advertise a URL that is known to fail.
		if ( ! $this->endpoint->is_public( $post_id ) ) {
			return null;
		}

		if ( ! $this->priority->should_supply( $post_id, $seo_has_manual ) ) {
			return null;
		}

		return new ResolvedImage(
			$this->endpoint->url_for( $post_id ),
			1200,
			630,
			'image/jpeg',
			'',
			ResolvedImage::STEP_ENDPOINT
		);
	}
}
