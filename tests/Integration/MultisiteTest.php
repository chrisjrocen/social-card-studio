<?php
/**
 * Network defaults and locks.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Admin\DesignPage;
use ChrxDigital\SocialCardStudio\Admin\NetworkPage;
use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Settings\NetworkSettings;
use ChrxDigital\SocialCardStudio\Settings\Settings;
use ChrxDigital\SocialCardStudio\Setup\Installer;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;

/**
 * Run with WP_MULTISITE=1.
 *
 * @group ms-required
 */
final class MultisiteTest extends IntegrationTestCase {

	/**
	 * Skips the class on a single site.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'WP_MULTISITE is not set.' );
		}
	}

	/**
	 * A lock wins over the site's value and gives it back when lifted.
	 *
	 * @return void
	 */
	public function test_a_lock_covers_and_then_returns_the_sites_value(): void {
		$settings = $this->service( Settings::class );
		$network  = $this->service( NetworkSettings::class );

		$this->configure( array( 'brand' => array( 'accent' => '#111111' ) ) );
		$post_id = $this->published();
		$this->draw( $post_id );

		$this->lock( array( 'brand.accent' ) );
		$this->assertSame( '#ABCDEF', $settings->get( 'brand.accent' ) );
		$this->assertSame( CardRepository::STATUS_STALE, $this->status( $post_id ), 'The network changed how the card looks.' );

		// What the Design screen posts when the field is disabled: nothing.
		$input           = $settings->all();
		$input['brand']  = array( 'accent' => '' );
		$input['output'] = array( 'quality' => 70 );
		$this->assertSame( array(), $settings->save( $input )['errors'] );
		$this->assertSame( '#ABCDEF', $settings->get( 'brand.accent' ) );
		$this->assertSame( 70, $settings->get( 'output.quality' ), 'Only the locked field is off limits.' );

		$previewed = $settings->preview(
			array( 'brand' => array( 'accent' => '#222222' ) ),
			static fn (): string => (string) $settings->get( 'brand.accent' )
		);
		$this->assertSame( '#ABCDEF', $previewed, 'A preview must not promise what saving will not do.' );

		$network->save( array( 'brand.accent' => '#ABCDEF' ), array() );
		$settings->flush();
		$this->assertSame( '#111111', $settings->get( 'brand.accent' ) );
	}

	/**
	 * New sites start from the network's values and store cards of their own.
	 *
	 * @return void
	 */
	public function test_new_sites_are_seeded_and_separate(): void {
		$this->service( NetworkSettings::class )->save( array( 'default_template' => 'bold-statement' ), array() );

		$main = $this->draw( $this->published() )->path( $this->service( CardDirectory::class ) );
		$blog = (int) self::factory()->blog->create();

		switch_to_blog( $blog );
		Installer::maybe_upgrade();

		$this->assertSame( 'bold-statement', $this->service( Settings::class )->get( 'default_template' ) );

		// A draft, because the queue only creates its tables once the new site is visited.
		$other = $this->draw( $this->published( array( 'post_status' => 'draft' ) ) )->path( $this->service( CardDirectory::class ) );

		$this->assertStringContainsString( "/sites/$blog/", $other );
		$this->assertStringNotContainsString( '/sites/', $main );

		restore_current_blog();

		$this->assertSame( 'editorial-left', $this->service( Settings::class )->get( 'default_template' ) );
	}

	/**
	 * Invalid values are refused as they would be on a single site.
	 *
	 * @return void
	 */
	public function test_the_network_is_validated_too(): void {
		$network = $this->service( NetworkSettings::class );

		$this->assertFalse( $network->save( array( 'brand.accent' => 'red;}' ), array( 'brand.accent' ) )['ok'] );
		$this->assertFalse( $network->is_locked( 'brand.accent' ) );
	}

	/**
	 * Both screens show the lock.
	 *
	 * @return void
	 */
	public function test_screens(): void {
		$admin = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		wp_set_current_user( $admin );

		$this->lock( array( 'brand.accent' ) );

		$this->assertMatchesRegularExpression( '/value="brand\.accent"\s+checked/', get_echo( array( $this->service( NetworkPage::class ), 'render' ) ) );

		$design = get_echo( array( $this->service( DesignPage::class ), 'render' ) );
		$this->assertMatchesRegularExpression( '/id="scstudio-accent"[^>]*disabled/', $design );
		$this->assertSame( 1, substr_count( $design, 'Set by your network administrator.' ) );
	}

	/**
	 * Stores an accent and locks some fields.
	 *
	 * @param string[] $paths Paths to lock.
	 *
	 * @return void
	 */
	private function lock( array $paths ): void {
		$this->assertSame( array(), $this->service( NetworkSettings::class )->save( array( 'brand.accent' => '#ABCDEF' ), $paths )['errors'] );
		$this->service( Settings::class )->flush();
	}
}
