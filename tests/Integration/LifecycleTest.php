<?php
/**
 * Cards from publication to purge.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Generation\CardGenerator;
use ChrxDigital\SocialCardStudio\Generation\OnPublish;
use ChrxDigital\SocialCardStudio\Generation\Scheduler;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;
use ChrxDigital\SocialCardStudio\Storage\CardStore;
use ChrxDigital\SocialCardStudio\Storage\Lifecycle;
use ChrxDigital\SocialCardStudio\Storage\MediaLibraryBridge;
use ChrxDigital\SocialCardStudio\Support\Log;

/**
 * Covers when cards are drawn, replaced and removed.
 */
final class LifecycleTest extends IntegrationTestCase {

	/**
	 * Publishing must stay fast: the card is queued, never drawn in the request.
	 *
	 * @return void
	 */
	public function test_publishing_queues_and_does_not_draw(): void {
		$this->assert_events_table();

		$post_id = $this->published();

		$this->assertTrue( $this->is_queued( $post_id ) );
		$this->assertSame( CardRepository::STATUS_NONE, $this->status( $post_id ) );
		$this->assertSame( array(), $this->service( CardStore::class )->files() );
	}

	/**
	 * Drafts, disabled post types and the switched-off trigger queue nothing.
	 *
	 * @return void
	 */
	public function test_what_is_not_queued(): void {
		$this->assertFalse( $this->is_queued( $this->published( array( 'post_status' => 'draft' ) ) ) );
		$this->assertFalse( $this->is_queued( $this->published( array( 'post_type' => 'page' ) ) ) );

		$this->configure(
			array(
				'triggers' => array(
					'on_publish' => false,
					'lazy'       => true,
				),
			)
		);

		$this->assertFalse( $this->is_queued( $this->published() ) );
	}

	/**
	 * The queued job draws a real 1200x630 JPEG.
	 *
	 * @return void
	 */
	public function test_the_job_draws_the_card(): void {
		$post_id = $this->published();

		do_action(
			Scheduler::HOOK_GENERATE,
			array(
				'post_id' => $post_id,
				'force'   => false,
			)
		);

		$record = $this->service( CardRepository::class )->get( $post_id );

		$this->assertNotNull( $record );
		$this->assertSame( CardRepository::STATUS_CURRENT, $this->status( $post_id ) );

		$size = getimagesize( $record->path( $this->service( CardDirectory::class ) ) );

		$this->assertSame( array( 1200, 630, IMAGETYPE_JPEG ), array_slice( (array) $size, 0, 3 ) );
	}

	/**
	 * Changes that show on the card queue a new one, and a changed body does not.
	 *
	 * @return void
	 */
	public function test_edits_that_show_on_the_card_are_queued(): void {
		$post_id  = $this->published();
		$category = (int) self::factory()->category->create();
		$image    = $this->image();

		$edits = array(
			'title'          => static fn () => wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => 'Another headline',
				)
			),
			'featured image' => static fn () => set_post_thumbnail( $post_id, $image ),
			'removed image'  => static fn () => delete_post_thumbnail( $post_id ),
			'category'       => static fn () => wp_set_post_categories( $post_id, array( $category ) ),
			'headline'       => static fn () => update_post_meta( $post_id, CardRepository::META_OVERRIDES, array( 'headline' => 'Short' ) ),
		);

		foreach ( $edits as $label => $edit ) {
			$this->draw( $post_id );
			$this->clear_queue();
			$this->assertFalse( $this->is_queued( $post_id ), $label );

			$edit();

			$this->assertTrue( $this->is_queued( $post_id ), $label );
			$this->assertSame( CardRepository::STATUS_STALE, $this->status( $post_id ), $label );
		}

		$this->draw( $post_id );
		$this->clear_queue();
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Only the body changed.',
			)
		);
		wp_set_post_categories( $post_id, array( $category ) );

		$this->assertFalse( $this->is_queued( $post_id ) );
		$this->assertSame( CardRepository::STATUS_CURRENT, $this->status( $post_id ) );
	}

	/**
	 * A replaced card stays online for the grace window and is purged after it.
	 *
	 * @return void
	 */
	public function test_a_replaced_card_outlives_its_successor_by_the_grace_window(): void {
		$store   = $this->service( CardStore::class );
		$post_id = $this->published();
		$old     = $this->draw( $post_id );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Rewritten',
			)
		);

		$new = $this->draw( $post_id );

		$this->assertNotSame( $old->file(), $new->file() );
		$this->assertSame( 0, $store->purge_retired() );
		$this->assertContains( $old->file(), $store->files() );

		$this->age_retired_files();

		$this->assertSame( 1, $store->purge_retired() );
		$this->assertSame( array( $new->file() ), $store->files() );
	}

	/**
	 * Redrawing an unchanged card lands on the same file, which must not be purged.
	 *
	 * @return void
	 */
	public function test_a_forced_redraw_does_not_condemn_the_live_file(): void {
		$post_id = $this->published();
		$record  = $this->draw( $post_id );

		$this->assertTrue( $this->service( CardGenerator::class )->ensure( $post_id, true )['rendered'] );

		$this->age_retired_files();
		$this->service( Lifecycle::class )->run_daily_cleanup();

		$this->assertTrue( $record->exists( $this->service( CardDirectory::class ) ) );
		$this->assertSame( CardRepository::STATUS_CURRENT, $this->status( $post_id ) );
	}

	/**
	 * Going back to an earlier title brings a retired file back into use.
	 *
	 * @return void
	 */
	public function test_a_reverted_edit_rescues_the_retired_file(): void {
		$post_id = $this->published( array( 'post_title' => 'First' ) );
		$first   = $this->draw( $post_id );

		foreach ( array( 'Second', 'First' ) as $title ) {
			wp_update_post(
				array(
					'ID'         => $post_id,
					'post_title' => $title,
				)
			);
			$this->draw( $post_id );
		}

		$this->age_retired_files();
		$this->service( CardStore::class )->purge_retired();

		$this->assertSame( array( $first->file() ), $this->service( CardStore::class )->files() );
	}

	/**
	 * A card flagged stale is redrawn even though its inputs hash the same.
	 *
	 * @return void
	 */
	public function test_a_flagged_card_is_redrawn(): void {
		$post_id = $this->published();
		$this->draw( $post_id );
		$this->service( CardRepository::class )->mark_stale( $post_id );

		$this->assertTrue( $this->service( CardGenerator::class )->ensure( $post_id )['rendered'] );
		$this->assertFalse( $this->service( CardGenerator::class )->ensure( $post_id )['rendered'] );
	}

	/**
	 * A renamed site or a new logo makes every card out of date.
	 *
	 * @return void
	 */
	public function test_site_identity_dates_the_cards(): void {
		$post_id = $this->published();
		$this->draw( $post_id );

		update_option( 'blogname', 'Renamed' );
		$this->assertSame( CardRepository::STATUS_STALE, $this->status( $post_id ) );

		$this->draw( $post_id );
		set_theme_mod( 'custom_logo', $this->image( 400, 400 ) );
		$this->assertSame( CardRepository::STATUS_STALE, $this->status( $post_id ) );
	}

	/**
	 * Deleting a post removes its files, its record and its events.
	 *
	 * @return void
	 */
	public function test_deleting_a_post_leaves_nothing_behind(): void {
		global $wpdb;

		$post_id = $this->published();
		$this->draw( $post_id );

		wp_delete_post( $post_id, true );

		$this->assertSame( array(), $this->service( CardStore::class )->files() );
		$this->assertSame( array(), $this->service( CardRepository::class )->ids_with_card() );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->base_prefix}scstudio_events WHERE post_id = %d", $post_id ) ) ); // phpcs:ignore WordPress.DB -- Reading the plugin's own table.
	}

	/**
	 * A title the renderer cannot draw is recorded as a failure and cleared by a fix.
	 *
	 * @return void
	 */
	public function test_a_failure_is_recorded_and_cleared(): void {
		$repository = $this->service( CardRepository::class );
		$post_id    = $this->published( array( 'post_title' => 'مرحبا بالعالم' ) );
		$result     = $this->service( CardGenerator::class )->ensure( $post_id );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( $result['error'], $repository->failure( $post_id ) );
		$this->assertCount( 1, $this->service( Log::class )->failures_since( time() - 60 ) );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Hello world',
			)
		);
		$this->draw( $post_id );

		$this->assertSame( '', $repository->failure( $post_id ) );
	}

	/**
	 * Media library mode keeps one hidden attachment per file.
	 *
	 * @return void
	 */
	public function test_media_library_mode_does_not_pile_up_attachments(): void {
		$this->configure( array( 'media_library_mode' => true ) );

		$post_id = $this->published();
		$this->draw( $post_id );
		$this->service( CardGenerator::class )->ensure( $post_id, true );

		$this->assertCount( 1, $this->card_attachments() );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Rewritten',
			)
		);
		$this->draw( $post_id );
		$this->assertCount( 2, $this->card_attachments() );

		$this->age_retired_files();
		$this->service( CardStore::class )->purge_retired();
		$this->assertCount( 1, $this->card_attachments() );

		$bridge = $this->service( MediaLibraryBridge::class );
		$card   = get_post( $this->card_attachments()[0] );

		$this->assertFalse( $bridge->exclude_sitemap_entry( array( 'loc' => 'x' ), 'post', $card ) );
		$this->assertSame( array( 'loc' => 'x' ), $bridge->exclude_sitemap_entry( array( 'loc' => 'x' ), 'post', get_post( $post_id ) ) );
		$this->assertSame( array( 'loc' => 'x' ), $bridge->exclude_sitemap_entry( array( 'loc' => 'x' ), 'post', get_post( $this->image() ) ) );
	}

	/**
	 * Out of the box nothing contacts another server.
	 *
	 * @return void
	 */
	public function test_nothing_is_requested_by_default(): void {
		$this->configure( array( 'default_template' => 'author-feature' ) );

		$post_id = $this->published( array( 'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ) ) );
		$this->draw( $post_id );
		$this->assertSame( array(), $this->requests );

		$this->configure( array( 'fetch_avatars' => true ) );
		$this->draw( $post_id );
		$this->assertCount( 1, $this->requests );
		$this->assertStringContainsString( 'gravatar.com', $this->requests[0] );
	}

	/**
	 * Cards are drawn in the language of the post, not of the person editing it.
	 *
	 * @return void
	 */
	public function test_the_language_filter_dates_and_draws_the_card(): void {
		$post_id = $this->published();
		$this->draw( $post_id );

		add_filter( 'scstudio_card_language', static fn (): string => 'fr_FR' );

		$seen = '';
		add_filter(
			'scstudio_card_document',
			static function ( array $document, int $id, string $language ) use ( &$seen ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
				$seen = $language;

				return $document;
			},
			10,
			3
		);

		$this->assertSame( CardRepository::STATUS_STALE, $this->status( $post_id ) );
		$this->draw( $post_id );
		$this->assertSame( 'fr_FR', $seen );
	}

	/**
	 * A valid document change is drawn; an invalid one is reported and ignored.
	 *
	 * @return void
	 */
	public function test_the_document_filter(): void {
		$post_id   = $this->published();
		$directory = $this->service( CardDirectory::class );
		$generator = $this->service( CardGenerator::class );
		$plain     = md5_file( $this->draw( $post_id )->path( $directory ) );

		$recolour = static function ( array $document ): array {
			$document['layers'] = array_values( array_filter( $document['layers'], static fn ( array $layer ): bool => 'text' === $layer['type'] ) );

			$document['canvas']['bg'] = '#ff0000';

			return $document;
		};

		add_filter( 'scstudio_card_document', $recolour );
		$this->assertNotSame( $plain, md5_file( $generator->ensure( $post_id, true )['record']->path( $directory ) ) );
		remove_filter( 'scstudio_card_document', $recolour );

		add_filter( 'scstudio_card_document', static fn (): array => array( 'nonsense' => true ) );
		$this->setExpectedIncorrectUsage( 'scstudio_card_document' );
		$this->assertSame( $plain, md5_file( $generator->ensure( $post_id, true )['record']->path( $directory ) ) );
	}

	/**
	 * Cancelling removes jobs whatever arguments they carry.
	 *
	 * @return void
	 */
	public function test_cancelling_clears_the_queue(): void {
		$scheduler = $this->service( Scheduler::class );

		$scheduler->schedule_batch( 'run', 0 );
		$scheduler->schedule_batch( 'run', 10 );
		$scheduler->enqueue_generate( 123 );
		$scheduler->cancel_backfill();
		$this->assertSame( 1, $scheduler->pending_count() );

		$scheduler->cancel_all();
		$this->assertSame( 0, $scheduler->pending_count() );
	}

	/**
	 * The hooks survive without the bundled queue library's hint of a post.
	 *
	 * @return void
	 */
	public function test_meta_on_something_that_is_not_a_post_is_ignored(): void {
		$this->service( OnPublish::class )->on_meta_changed( 1, 99999999, '_thumbnail_id' );
		$this->assertFalse( $this->is_queued( 99999999 ) );
	}

	/**
	 * Makes every retired file look older than the grace window.
	 *
	 * @return void
	 */
	private function age_retired_files(): void {
		$aged = array_map(
			static function ( array $entry ): array {
				$entry['retired_at'] = time() - 40 * DAY_IN_SECONDS;

				return $entry;
			},
			$this->service( CardStore::class )->retired()
		);

		update_option( CardStore::RETIRED_OPTION, $aged );
	}

	/**
	 * Hidden attachments registered for cards.
	 *
	 * @return int[] Attachment IDs.
	 */
	private function card_attachments(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'fields'      => 'ids',
					'numberposts' => -1,
					'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Test data.
						array(
							'key'     => MediaLibraryBridge::MARKER,
							'compare' => 'EXISTS',
						),
					),
				)
			)
		);
	}
}
