<?php
/**
 * The plugin's own tags, the fallback chain and the lazy endpoint.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Delivery\Endpoint;
use ChrxDigital\SocialCardStudio\Delivery\EndpointFinished;
use ChrxDigital\SocialCardStudio\Delivery\ImageResolver;
use ChrxDigital\SocialCardStudio\Delivery\MetaTags;
use ChrxDigital\SocialCardStudio\Delivery\ResolvedImage;
use ChrxDigital\SocialCardStudio\Generation\CardGenerator;
use ChrxDigital\SocialCardStudio\Generation\Lock;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;

/**
 * Covers what a social network is given.
 */
final class DeliveryTest extends IntegrationTestCase {

	/**
	 * Each step of the chain is used once the one before it has nothing to offer.
	 *
	 * @return void
	 */
	public function test_the_fallback_chain(): void {
		$resolver = $this->service( ImageResolver::class );
		$post_id  = $this->published();

		$this->assertNull( $resolver->resolve( $post_id ) );

		set_theme_mod( 'custom_logo', $this->image( 700, 700 ) );
		$this->assertSame( ResolvedImage::STEP_LOGO, $resolver->resolve( $post_id )->step );

		$this->assertTrue( $this->service( CardGenerator::class )->ensure_home()['ok'] );
		$this->assertSame( ResolvedImage::STEP_SITE_CARD, $resolver->resolve( $post_id )->step );

		set_post_thumbnail( $post_id, $this->image( 300, 200 ) );
		$this->assertSame( ResolvedImage::STEP_SITE_CARD, $resolver->resolve( $post_id )->step, 'A tiny featured image is no use.' );

		set_post_thumbnail( $post_id, $this->image() );
		$this->assertSame( ResolvedImage::STEP_FEATURED, $resolver->resolve( $post_id )->step );

		$record = $this->draw( $post_id );
		$this->assertSame( ResolvedImage::STEP_FRESH, $resolver->resolve( $post_id )->step );

		update_option( 'blogname', 'Renamed' );
		$this->assertSame( ResolvedImage::STEP_STALE, $resolver->resolve( $post_id )->step );

		wp_delete_file( $record->path( $this->service( CardDirectory::class ) ) );
		$this->assertSame( ResolvedImage::STEP_FEATURED, $resolver->resolve( $post_id )->step, 'A missing file must not be advertised.' );
	}

	/**
	 * Without an SEO plugin the head carries a complete set of tags.
	 *
	 * @return void
	 */
	public function test_own_tags(): void {
		$post_id = $this->published( array( 'post_title' => 'Ben & Jerry' ) );
		$card    = $this->draw( $post_id )->url( $this->service( CardDirectory::class ) );
		$head    = $this->head( $post_id );

		$this->assertStringContainsString( '<meta property="og:image" content="' . $card . '" />', $head );
		$this->assertStringContainsString( '<meta property="og:image:width" content="1200" />', $head );
		$this->assertStringContainsString( '<meta name="twitter:card" content="summary_large_image" />', $head );
		$this->assertStringContainsString( 'content="Ben &amp; Jerry"', $head );
	}

	/**
	 * A post with no card yet advertises the endpoint; one that cannot be served does not.
	 *
	 * @return void
	 */
	public function test_the_endpoint_is_only_offered_when_it_would_answer(): void {
		$url = $this->service( Endpoint::class )->url_for( ... );

		$public = $this->published();
		$this->assertStringContainsString( esc_url( $url( $public ) ), $this->head( $public ) );

		$protected = $this->published( array( 'post_password' => 'secret' ) );
		$this->assertStringNotContainsString( esc_url( $url( $protected ) ), $this->head( $protected ) );

		$page = $this->published( array( 'post_type' => 'page' ) );
		$this->assertStringNotContainsString( esc_url( $url( $page ) ), $this->head( $page ) );

		$undrawable = $this->published( array( 'post_title' => 'ሰላም ለዓለም' ) );
		$this->service( CardRepository::class )->mark_failed( $undrawable, 'No font.' );
		$this->assertStringNotContainsString( esc_url( $url( $undrawable ) ), $this->head( $undrawable ) );
	}

	/**
	 * The pretty URL reaches the endpoint on a site whose rules were never flushed by hand.
	 *
	 * @return void
	 */
	public function test_the_pretty_url_is_routed(): void {
		$endpoint = $this->service( Endpoint::class );
		$post_id  = $this->published();

		$this->assertStringContainsString( 'scstudio_card=' . $post_id, $endpoint->url_for( $post_id ) );

		update_option( 'permalink_structure', '/%postname%/' );
		$GLOBALS['wp_rewrite']->init();
		update_option( 'rewrite_rules', array( 'something-else' => 'index.php' ) );
		delete_option( Endpoint::REWRITE_OPTION );

		$this->assertFalse( $endpoint->has_pretty_route() );
		$this->assertStringContainsString( 'scstudio_card=' . $post_id, $endpoint->url_for( $post_id ), 'Never advertise a route that 404s.' );

		$endpoint->register_rewrite();
		$endpoint->maybe_flush_rewrite();

		$this->assertTrue( $endpoint->has_pretty_route() );

		$url = $endpoint->url_for( $post_id );
		$this->assertMatchesRegularExpression( '#/social-card/' . $post_id . '-[a-f0-9]{8}\.jpg$#', $url );

		$this->go_to( $url );
		$this->assertSame( (string) $post_id, get_query_var( Endpoint::QUERY_VAR ) );
	}

	/**
	 * The first request draws the card; later ones are redirected to the file.
	 *
	 * @return void
	 */
	public function test_the_endpoint_draws_once(): void {
		$post_id = $this->published();

		$first  = $this->request( $post_id );
		$record = $this->service( CardRepository::class )->get( $post_id );

		$this->assertNotNull( $record );
		$this->assertSame( $record->url( $this->service( CardDirectory::class ) ), $first['location'] );

		$this->assertSame( $first, $this->request( $post_id ) );
		$this->assertSame( $record->get( 'generated_at' ), $this->service( CardRepository::class )->get( $post_id )->get( 'generated_at' ) );
	}

	/**
	 * Nothing private can be told apart from nothing at all.
	 *
	 * @return void
	 */
	public function test_the_endpoint_refuses_what_is_not_public(): void {
		$hidden = array(
			99999999,
			$this->published( array( 'post_status' => 'draft' ) ),
			$this->published( array( 'post_status' => 'private' ) ),
			$this->published( array( 'post_password' => 'secret' ) ),
		);

		foreach ( $hidden as $post_id ) {
			$this->assertSame(
				array(
					'status'   => 404,
					'location' => '',
				),
				$this->request( $post_id )
			);
			$this->assertNull( $this->service( CardRepository::class )->get( $post_id ) );
		}
	}

	/**
	 * While one request draws, another gets the fallback instead of a second render.
	 *
	 * @return void
	 */
	public function test_a_concurrent_request_gets_the_fallback(): void {
		$post_id = $this->published();
		set_post_thumbnail( $post_id, $this->image() );

		$this->assertTrue( $this->service( Lock::class )->acquire( $post_id ) );

		$this->assertSame( wp_get_attachment_url( (int) get_post_thumbnail_id( $post_id ) ), $this->request( $post_id )['location'] );
		$this->assertNull( $this->service( CardRepository::class )->get( $post_id ) );

		$this->service( Lock::class )->release( $post_id );
	}

	/**
	 * One address cannot keep the server drawing.
	 *
	 * @return void
	 */
	public function test_the_endpoint_is_rate_limited(): void {
		add_filter(
			'scstudio_rate_limits',
			static fn (): array => array(
				'limit'  => 2,
				'window' => 60,
			)
		);

		$post_id = $this->published();

		$this->assertSame( 302, $this->request( $post_id )['status'] );
		$this->assertSame( 302, $this->request( $post_id )['status'] );
		$this->assertSame( 429, $this->request( $post_id )['status'] );
	}

	/**
	 * Calls the endpoint and captures its answer.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return array{status: int, location: string} Answer.
	 */
	private function request( int $post_id ): array {
		$answer = array(
			'status'   => 0,
			'location' => '',
		);

		$on_status = static function ( string $header, int $code ) use ( &$answer ): string {
			$answer['status'] = $code;

			return $header;
		};

		$on_redirect = static function ( string $location, int $status ) use ( &$answer ): string {
			$answer = array(
				'status'   => $status,
				'location' => $location,
			);

			// Headers cannot be sent from the test process.
			return '';
		};

		add_filter( 'status_header', $on_status, 10, 2 );
		add_filter( 'wp_redirect', $on_redirect, 10, 2 );

		try {
			// Headers are already out by the time a test runs, which PHP warns about.
			@$this->service( Endpoint::class )->handle_rest( $this->rest_request( $post_id ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->fail( 'The endpoint returned instead of finishing.' );
		} catch ( EndpointFinished $finished ) {
			unset( $finished );
		} finally {
			remove_filter( 'status_header', $on_status );
			remove_filter( 'wp_redirect', $on_redirect );
		}

		return $answer;
	}

	/**
	 * Builds a request for a post's card.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return \WP_REST_Request<array<string, mixed>> Request.
	 */
	private function rest_request( int $post_id ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/scstudio/v1/card/' . $post_id );
		$request->set_param( 'id', $post_id );

		return $request;
	}

	/**
	 * The plugin's own tags for a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string Markup.
	 */
	private function head( int $post_id ): string {
		$this->go_to( (string) get_permalink( $post_id ) );

		ob_start();
		$this->service( MetaTags::class )->render();

		return (string) ob_get_clean();
	}
}
