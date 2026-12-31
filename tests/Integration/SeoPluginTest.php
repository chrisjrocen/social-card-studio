<?php
/**
 * The page head with a real SEO plugin active.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Delivery\SeoDetector;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;

/**
 * Run with SCSTUDIO_SEO_PLUGIN set to the plugin's main file. With SCSTUDIO_SEO_FRESH=1
 * the plugin is left as installed, when some print no social tags. The card must then
 * reach the page through our own.
 *
 * Each test gets its own process, as each page view does: these plugins load files and
 * keep objects once per request.
 *
 * @group seo-plugin
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class SeoPluginTest extends IntegrationTestCase {

	/**
	 * Skips the class unless a plugin was named, and switches to pretty permalinks.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( '' === (string) getenv( 'SCSTUDIO_SEO_PLUGIN' ) ) {
			$this->markTestSkipped( 'SCSTUDIO_SEO_PLUGIN is not set.' );
		}

		if ( ! $this->is_fresh() ) {
			$this->assertNotNull( $this->service( SeoDetector::class )->active(), 'The plugin was not detected.' );
		}
	}

	/**
	 * A post with no image of its own is shared with its card.
	 *
	 * @return void
	 */
	public function test_the_head_carries_the_card(): void {
		$post_id = $this->published();

		$this->assert_head_uses_card( $post_id );
	}

	/**
	 * A featured image is replaced by the card.
	 *
	 * @return void
	 */
	public function test_the_card_replaces_a_featured_image(): void {
		$post_id = $this->published();
		set_post_thumbnail( $post_id, $this->image() );

		$this->assert_head_uses_card( $post_id );
	}

	/**
	 * Draws the card, loads the page and checks its tags.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	private function assert_head_uses_card( int $post_id ): void {
		$card = $this->draw( $post_id )->url( $this->service( CardDirectory::class ) );
		$head = $this->head( $post_id );

		$this->assertSame( array( $card ), $this->contents( $head, 'og:image' ), $head );
		$this->assertSame( array( '1200' ), $this->contents( $head, 'og:image:width' ), $head );
		$this->assertSame( array( '630' ), $this->contents( $head, 'og:image:height' ), $head );

		// X falls back to og:image, so some plugins print no tag of their own.
		foreach ( $this->contents( $head, 'twitter:image' ) as $image ) {
			$this->assertSame( $card, $image );
		}

		// Nothing but markup belongs in a head.
		$this->assertStringNotContainsString( $card, wp_strip_all_tags( $head ) );

		if ( null !== $this->service( SeoDetector::class )->active() ) {
			$this->assertStringNotContainsString( '<!-- Social Card Studio -->', $head );
		}
	}

	/**
	 * Whether the plugin is left as installed.
	 *
	 * @return bool True when its setup was not finished.
	 */
	private function is_fresh(): bool {
		return '1' === getenv( 'SCSTUDIO_SEO_FRESH' );
	}

	/**
	 * Renders wp_head for a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string Markup.
	 */
	private function head( int $post_id ): string {
		$this->go_to( (string) get_permalink( $post_id ) );

		// Plugins that set themselves up on a front-end request do it here.
		do_action( 'template_redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		ob_start();
		do_action( 'wp_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		return (string) ob_get_clean();
	}

	/**
	 * Every value of a meta tag.
	 *
	 * @param string $html Markup.
	 * @param string $name Property or name.
	 *
	 * @return string[] Contents.
	 */
	private function contents( string $html, string $name ): array {
		$found = array();

		preg_match_all( '/<meta\b[^>]*>/i', $html, $tags );

		foreach ( $tags[0] as $tag ) {
			if ( preg_match( '/(?:property|name)=["\']' . preg_quote( $name, '/' ) . '["\']/', $tag ) && preg_match( '/content=(["\'])(.*?)\1/', $tag, $content ) ) {
				$found[] = html_entity_decode( $content[2] );
			}
		}

		return $found;
	}
}
