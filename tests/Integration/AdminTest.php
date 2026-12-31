<?php
/**
 * Admin screens, notices and uninstall.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Admin\BackfillPage;
use ChrxDigital\SocialCardStudio\Admin\DesignPage;
use ChrxDigital\SocialCardStudio\Admin\DiagnosticsPage;
use ChrxDigital\SocialCardStudio\Admin\Notices;
use ChrxDigital\SocialCardStudio\Admin\PostListColumn;
use ChrxDigital\SocialCardStudio\Admin\SettingsPage;
use ChrxDigital\SocialCardStudio\Admin\UserProfile;
use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Card\TokenResolver;
use ChrxDigital\SocialCardStudio\Generation\CardGenerator;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;
use ChrxDigital\SocialCardStudio\Storage\Lifecycle;
use ChrxDigital\SocialCardStudio\Support\EventsTable;
use ChrxDigital\SocialCardStudio\Support\Log;

/**
 * Covers what administrators see.
 */
final class AdminTest extends IntegrationTestCase {

	/**
	 * Every screen renders for an administrator, with no notices from PHP.
	 *
	 * @dataProvider screens
	 *
	 * @param class-string $page     Page service.
	 * @param string       $expected Text it must contain.
	 *
	 * @return void
	 */
	public function test_screens_render( string $page, string $expected ): void {
		$this->become_admin();
		$this->published();

		$html = get_echo( array( $this->service( $page ), 'render' ) );

		$this->assertStringContainsString( $expected, $html );
	}

	/**
	 * Screens with something each must show.
	 *
	 * @return array<string, array{0: class-string, 1: string}> Cases.
	 */
	public static function screens(): array {
		return array(
			'Design'      => array( DesignPage::class, 'name="accent"' ),
			'Settings'    => array( SettingsPage::class, 'name="fetch_avatars"' ),
			'Bulk'        => array( BackfillPage::class, '1 published post has no card yet.' ),
			'Diagnostics' => array( DiagnosticsPage::class, 'Action Scheduler' ),
		);
	}

	/**
	 * A failure is announced once per problem and stays dismissed.
	 *
	 * @return void
	 */
	public function test_failure_notice(): void {
		$this->become_admin();
		set_current_screen( 'dashboard' );

		$notices = $this->service( Notices::class );
		$log     = $this->service( Log::class );

		$this->assertSame( '', get_echo( array( $notices, 'render' ) ) );

		foreach ( array( 1, 2, 2 ) as $attempt => $post_id ) {
			$log->error(
				"Not enough memory to allocate {$attempt}00 bytes.",
				array(
					'mode'    => 'memory',
					'post_id' => $post_id,
				)
			);
		}

		$this->assertStringContainsString( '2 social cards could not be drawn', get_echo( array( $notices, 'render' ) ) );

		$notices->dismiss( get_current_user_id(), $notices->undismissed()['signature'] );
		$log->error( 'Not enough memory to allocate 777 bytes.', array( 'mode' => 'memory' ) );
		$this->assertSame( '', get_echo( array( $notices, 'render' ) ), 'The same problem must not nag again.' );

		$log->error( 'The card could not be written to disk.', array( 'mode' => 'not_writable' ) );
		$this->assertStringContainsString( 'written to disk', get_echo( array( $notices, 'render' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', get_echo( array( $notices, 'render' ) ) );
	}

	/**
	 * The post list says a card failed and why, until one succeeds.
	 *
	 * @return void
	 */
	public function test_failed_badge(): void {
		$column  = $this->service( PostListColumn::class );
		$post_id = $this->published();

		$this->service( CardRepository::class )->mark_failed( $post_id, 'No room "left"' );
		$html = get_echo( array( $column, 'render_column' ), array( PostListColumn::COLUMN, $post_id ) );

		$this->assertStringContainsString( '>Failed<', $html );
		$this->assertStringContainsString( 'title="No room &quot;left&quot;"', $html );

		$this->draw( $post_id );
		$this->assertStringContainsString( '>Up to date<', get_echo( array( $column, 'render_column' ), array( PostListColumn::COLUMN, $post_id ) ) );
	}

	/**
	 * A role saved on the profile is what the card prints.
	 *
	 * @return void
	 */
	public function test_byline(): void {
		$this->become_admin();

		$author = (int) self::factory()->user->create(
			array(
				'role'        => 'author',
				'description' => 'A long biography.',
			)
		);
		$post   = $this->published( array( 'post_author' => $author ) );
		$tokens = $this->service( TokenResolver::class );

		$this->assertSame( 'A long biography.', $tokens->for_post( $post )['author_role'] );

		$_POST = array(
			'scstudio_byline_nonce' => wp_create_nonce( 'scstudio_byline_nonce' ),
			'scstudio_byline'       => 'Senior <b>editor</b>',
		);
		$this->service( UserProfile::class )->save( $author );
		$_POST = array();

		$this->assertSame( 'Senior editor', $tokens->for_post( $post )['author_role'] );
	}

	/**
	 * Uninstalling removes nothing unless asked, and everything when asked.
	 *
	 * @return void
	 */
	public function test_uninstall(): void {
		global $wpdb;

		if ( is_multisite() ) {
			$this->markTestSkipped( 'Covered by MultisiteTest.' );
		}

		$this->become_admin();
		$this->configure( array( 'media_library_mode' => true ) );

		$post_id = $this->published();
		$photo   = $this->image();
		$this->draw( $post_id );
		$this->service( CardGenerator::class )->ensure_home();
		update_user_meta( get_current_user_id(), UserProfile::META, 'Editor' );

		$this->uninstall();
		$this->assertNotNull( $this->service( CardRepository::class )->get( $post_id ) );

		$this->configure( array( 'delete_data_on_uninstall' => true ) );
		$this->uninstall();
		wp_cache_flush();

		// phpcs:disable WordPress.DB -- Looking for leftovers directly.
		$this->assertSame( array(), $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%scstudio%' AND option_name <> 'cron'" ) );
		$this->assertSame( array(), $wpdb->get_col( "SELECT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE '%scstudio%'" ) );
		$this->assertSame( array(), $wpdb->get_col( "SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE '%scstudio%'" ) );
		$this->assertSame( array(), $wpdb->get_col( "SELECT hook FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE 'scstudio%'" ) );
		// phpcs:enable WordPress.DB

		$this->assertFalse( wp_next_scheduled( Lifecycle::CRON_HOOK ) );
		$this->assertDirectoryDoesNotExist( $this->service( CardDirectory::class )->path() );
		$this->assertNotNull( get_post( $photo ), 'An uploaded image is not ours to delete.' );
		$this->assertNotNull( get_post( $post_id ) );
	}

	/**
	 * Runs uninstall.php, keeping the table: dropping it would end the transaction that
	 * undoes this test.
	 *
	 * @return void
	 */
	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'social-card-studio/social-card-studio.php' );
		}

		add_filter(
			'query',
			static fn ( string $query ): string => str_contains( $query, 'DROP' ) && str_contains( $query, EventsTable::name() ) ? 'SELECT 1' : $query
		);

		if ( function_exists( 'scstudio_uninstall_site' ) ) {
			\scstudio_uninstall_site();
			\scstudio_uninstall_shared();

			return;
		}

		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Signs in as an administrator.
	 *
	 * @return void
	 */
	private function become_admin(): void {
		$admin = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );

		if ( is_multisite() ) {
			// Editing another user takes a network administrator.
			grant_super_admin( $admin );
		}

		wp_set_current_user( $admin );
	}
}
