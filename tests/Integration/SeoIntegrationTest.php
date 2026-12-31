<?php
/**
 * Every SEO integration against the contract of its plugin's filters.
 *
 * Each fake below reproduces what the plugin does around its filter, read from the
 * plugin's source: whether the filter runs when there is no image, and what type of
 * value it carries. SeoPluginTest runs the same cases against the real plugins.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Delivery\Endpoint;
use ChrxDigital\SocialCardStudio\Delivery\SeoDetector;
use ChrxDigital\SocialCardStudio\Delivery\SeoIntegration;
use ChrxDigital\SocialCardStudio\Generation\CardGenerator;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;

/**
 * Covers {no image, manual image, featured image, nothing} for all six plugins.
 */
final class SeoIntegrationTest extends IntegrationTestCase {

	/**
	 * Every plugin, with the meta that records a hand-picked image.
	 *
	 * AIOSEO keeps that in its own table, so its manual case only runs against the
	 * real plugin.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>|null}> Cases.
	 */
	public static function plugins(): array {
		$url = 'https://example.org/chosen.jpg';

		return array(
			'Yoast'             => array( 'yoast', array( '_yoast_wpseo_opengraph-image' => $url ) ),
			'Rank Math'         => array( 'rank-math', array( 'rank_math_facebook_image' => $url ) ),
			'SEOPress'          => array( 'seopress', array( '_seopress_social_fb_img' => $url ) ),
			'All in One SEO'    => array( 'aioseo', null ),
			'The SEO Framework' => array( 'seo-framework', array( '_social_image_url' => $url ) ),
			'Slim SEO'          => array(
				'slim-seo',
				array(
					'slim_seo' => array(
						'facebook_image' => '',
						'twitter_image'  => $url,
					),
				),
			),
		);
	}

	/**
	 * A card is used whether or not the plugin found an image by itself.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $id Integration ID.
	 *
	 * @return void
	 */
	public function test_the_card_is_used( string $id ): void {
		$post_id = $this->published();
		$card    = $this->draw( $post_id )->url( $this->service( CardDirectory::class ) );

		$this->integration( $id )->hook();
		$this->go_to( (string) get_permalink( $post_id ) );

		foreach ( array( '', 'https://example.org/found.jpg' ) as $found ) {
			$output = $this->render( $id, $found );

			$this->assertSame( $card, $output['image'], "$id with '$found'" );
			$this->assertSame( $card, $output['twitter'], "$id with '$found'" );
			$this->assertSame( array( 1200, 630 ), $output['size'], "$id with '$found'" );
		}
	}

	/**
	 * With no card yet, the lazy endpoint is offered so that one gets drawn.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $id Integration ID.
	 *
	 * @return void
	 */
	public function test_the_endpoint_is_offered_before_a_card_exists( string $id ): void {
		$post_id = $this->published();

		$this->integration( $id )->hook();
		$this->go_to( (string) get_permalink( $post_id ) );

		$this->assertSame( $this->service( Endpoint::class )->url_for( $post_id ), $this->render( $id, '' )['image'] );
	}

	/**
	 * An image picked by hand is never replaced.
	 *
	 * @dataProvider plugins
	 *
	 * @param string                    $id   Integration ID.
	 * @param array<string, mixed>|null $meta Meta recording a manual image.
	 *
	 * @return void
	 */
	public function test_a_manual_image_wins( string $id, ?array $meta ): void {
		if ( null === $meta ) {
			// Covered by SeoPluginTest.
			$this->assertFalse( $this->integration( $id )->has_manual_image( $this->published() ) );

			return;
		}

		$post_id = $this->published();
		$this->draw( $post_id );

		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, $value );
		}

		$this->integration( $id )->hook();
		$this->go_to( (string) get_permalink( $post_id ) );

		$this->assertSame( 'https://example.org/chosen.jpg', $this->render( $id, 'https://example.org/chosen.jpg' )['image'] );
	}

	/**
	 * Switching cards off for a post hands it back to the SEO plugin.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $id Integration ID.
	 *
	 * @return void
	 */
	public function test_a_switched_off_post_is_left_alone( string $id ): void {
		$post_id = $this->published();
		$this->draw( $post_id );
		update_post_meta( $post_id, CardRepository::META_DISABLED, true );

		$this->integration( $id )->hook();
		$this->go_to( (string) get_permalink( $post_id ) );

		$this->assertSame( 'https://example.org/found.jpg', $this->render( $id, 'https://example.org/found.jpg' )['image'] );
		$this->assertSame( '', $this->render( $id, '' )['image'] );
	}

	/**
	 * A homepage that lists posts gets the site card, but only when it has no image.
	 *
	 * @dataProvider plugins
	 *
	 * @param string $id Integration ID.
	 *
	 * @return void
	 */
	public function test_the_site_card_only_fills_a_gap_on_the_homepage( string $id ): void {
		$record = $this->service( CardGenerator::class )->ensure_home()['record'];

		$this->integration( $id )->hook();
		$this->go_to( home_url( '/' ) );

		$this->assertSame( $record->url( $this->service( CardDirectory::class ) ), $this->render( $id, '' )['image'] );
		$this->assertSame( 'https://example.org/found.jpg', $this->render( $id, 'https://example.org/found.jpg' )['image'] );
	}

	/**
	 * Fetches an integration whatever is active.
	 *
	 * @param string $id Integration ID.
	 *
	 * @return SeoIntegration Integration.
	 */
	private function integration( string $id ): SeoIntegration {
		foreach ( $this->service( SeoDetector::class )->all() as $integration ) {
			if ( $id === $integration->id() ) {
				return $integration;
			}
		}

		$this->fail( "No integration $id." );
	}

	/**
	 * Runs the plugin's filters the way the plugin does.
	 *
	 * @param string $id    Integration ID.
	 * @param string $found Image the plugin found by itself, or empty.
	 *
	 * @return array{image: string, twitter: string, size: int[]} What would be printed.
	 */
	private function render( string $id, string $found ): array {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.NamingConventions.ValidHookName -- The plugins' own hooks.
		switch ( $id ) {
			case 'yoast':
				return $this->render_yoast( $found );

			case 'rank-math':
				$url   = (string) apply_filters( 'rank_math/opengraph/facebook/image', $found );
				$image = (array) apply_filters( 'rank_math/opengraph/facebook/image_array', array( 'url' => $url ) );

				return array(
					'image'   => (string) $image['url'],
					'twitter' => (string) apply_filters( 'rank_math/opengraph/twitter/image', $found ),
					'size'    => array( (int) ( $image['width'] ?? 0 ), (int) ( $image['height'] ?? 0 ) ),
				);

			case 'seopress':
				$og = (string) apply_filters( 'seopress_social_og_thumb', '' === $found ? '' : '<meta property="og:image" content="' . $found . '">' );

				// The result is echoed as it is, so everything in it must be a tag.
				$this->assertSame( '', trim( wp_strip_all_tags( $og ) ) );

				return array(
					'image'   => $this->content( $og, 'og:image' ),
					'twitter' => $this->content( (string) apply_filters( 'seopress_social_twitter_card_thumb', '' === $found ? '' : '<meta name="twitter:image" content="' . $found . '">' ), 'twitter:image' ),
					'size'    => array( (int) $this->content( $og, 'og:image:width' ), (int) $this->content( $og, 'og:image:height' ) ),
				);

			case 'aioseo':
				$facebook = apply_filters( 'aioseo_facebook_tags', array( 'og:image' => $found ) );

				return array(
					'image'   => (string) $facebook['og:image'],
					'twitter' => (string) apply_filters( 'aioseo_twitter_tags', array( 'twitter:image' => $found ) )['twitter:image'],
					'size'    => array( (int) ( $facebook['og:image:width'] ?? 0 ), (int) ( $facebook['og:image:height'] ?? 0 ) ),
				);

			case 'seo-framework':
				$details = apply_filters( 'the_seo_framework_generated_image_details', '' === $found ? array() : array( array( 'url' => $found ) ), null, true, 'social' );

				// Asking about another object must not be answered with this page's card.
				$this->assertSame( array(), apply_filters( 'the_seo_framework_generated_image_details', array(), array( 'id' => 1 ), true, 'social' ) );

				return array(
					'image'   => (string) ( $details[0]['url'] ?? '' ),
					'twitter' => (string) ( $details[0]['url'] ?? '' ),
					'size'    => array( (int) ( $details[0]['width'] ?? 0 ), (int) ( $details[0]['height'] ?? 0 ) ),
				);

			default:
				$tags = array( 'og:image', 'og:image:width' );
				$this->assertSame( $tags, apply_filters( 'slim_seo_open_graph_tags', $tags ) );

				return array(
					'image'   => (string) apply_filters( 'slim_seo_open_graph_image', $found, 'og:image' ),
					'twitter' => (string) apply_filters( 'slim_seo_twitter_card_image', $found ),
					'size'    => array(
						(int) apply_filters( 'slim_seo_open_graph_image_width', '', 'og:image:width' ),
						(int) apply_filters( 'slim_seo_open_graph_image_height', '', 'og:image:height' ),
					),
				);
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals, WordPress.NamingConventions.ValidHookName
	}

	/**
	 * Yoast only filters images its container already holds.
	 *
	 * @param string $found Image Yoast found by itself, or empty.
	 *
	 * @return array{image: string, twitter: string, size: int[]} What would be printed.
	 */
	private function render_yoast( string $found ): array {
		$container = new class() {
			/**
			 * Collected images.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public array $images = array();

			/**
			 * Whether any image was added.
			 *
			 * @return bool True when so.
			 */
			public function has_images(): bool {
				return array() !== $this->images;
			}

			/**
			 * Adds an image.
			 *
			 * @param array<string, mixed> $image Image.
			 *
			 * @return void
			 */
			public function add_image( array $image ): void {
				$this->images[] = $image;
			}
		};

		if ( '' !== $found ) {
			$container->add_image( array( 'url' => $found ) );
		}

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Yoast's own hooks.
		apply_filters( 'wpseo_add_opengraph_additional_images', $container );
		$this->assertLessThanOrEqual( 1, count( $container->images ) );

		$image = $container->images[0] ?? null;

		return array(
			'image'   => null === $image ? '' : (string) apply_filters( 'wpseo_opengraph_image', $image['url'] ),
			'twitter' => (string) apply_filters( 'wpseo_twitter_image', $found ),
			'size'    => array(
				(int) apply_filters( 'wpseo_opengraph_image_width', $image['width'] ?? 0 ),
				(int) apply_filters( 'wpseo_opengraph_image_height', $image['height'] ?? 0 ),
			),
		);
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
	}

	/**
	 * Reads one meta tag.
	 *
	 * @param string $html Markup.
	 * @param string $name Property or name.
	 *
	 * @return string Content, or empty.
	 */
	private function content( string $html, string $name ): string {
		return preg_match( '/"' . preg_quote( $name, '/' ) . '" content="([^"]*)"/', $html, $matches ) ? html_entity_decode( $matches[1] ) : '';
	}
}
