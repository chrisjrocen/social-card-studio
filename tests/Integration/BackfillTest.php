<?php
/**
 * Bulk generation.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Generation\Backfill;
use ChrxDigital\SocialCardStudio\Generation\Scheduler;

/**
 * Covers scopes, batches, cancelling and running out of memory.
 */
final class BackfillTest extends IntegrationTestCase {

	/**
	 * Each scope picks the right posts, and a dry run counts them.
	 *
	 * @return void
	 */
	public function test_scopes(): void {
		$backfill = $this->service( Backfill::class );
		$current  = $this->published();
		$stale    = $this->published();
		$missing  = $this->published();
		$disabled = $this->published();

		$this->draw( $current );
		$this->draw( $stale );
		$this->service( CardRepository::class )->mark_stale( $stale );
		update_post_meta( $disabled, CardRepository::META_DISABLED, true );
		$this->published( array( 'post_status' => 'draft' ) );

		$this->assertSame(
			array(
				'total'    => 4,
				'missing'  => 1,
				'stale'    => 1,
				'current'  => 1,
				'disabled' => 1,
			),
			$backfill->dry_run()
		);
		$this->assertSame( array( $missing ), $backfill->find_posts( array(), Backfill::SCOPE_MISSING ) );
		$this->assertSame( array( $stale, $missing ), $backfill->find_posts( array(), Backfill::SCOPE_STALE ) );
		$this->assertSame( array( $current, $stale, $missing, $disabled ), $backfill->find_posts( array(), Backfill::SCOPE_ALL ) );
		$this->assertSame( array(), $backfill->find_posts( array( 'post_types' => array( 'page' ) ), Backfill::SCOPE_ALL ), 'Pages have no cards by default.' );
	}

	/**
	 * A run finishes over several batches and draws every post once.
	 *
	 * @return void
	 */
	public function test_a_run_covers_every_post(): void {
		$backfill = $this->service( Backfill::class );
		$ids      = array_map( fn (): int => $this->published(), range( 1, Backfill::BATCH_SIZE + 3 ) );

		$started = $backfill->start();
		$this->assertTrue( $started['ok'] );
		$this->assertFalse( $backfill->start()['ok'], 'Two runs at once would draw everything twice.' );

		$this->run_batches( $started['run_id'] );

		$run = $backfill->run();

		$this->assertSame( count( $ids ), $run['generated'] );
		$this->assertGreaterThan( 0, $run['finished'] );
		$this->assertSame( 100, $backfill->progress() );

		foreach ( $ids as $post_id ) {
			$this->assertSame( CardRepository::STATUS_CURRENT, $this->status( $post_id ) );
		}
	}

	/**
	 * "Every matching post" redraws cards that are already current.
	 *
	 * @return void
	 */
	public function test_the_all_scope_redraws(): void {
		$backfill = $this->service( Backfill::class );
		$this->draw( $this->published() );

		$this->run_batches( $backfill->start( array( 'scope' => Backfill::SCOPE_ALL ) )['run_id'] );

		$this->assertSame( 1, $backfill->run()['generated'] );
	}

	/**
	 * Running out of memory loses no posts: the run pauses where it stopped.
	 *
	 * @return void
	 */
	public function test_low_memory_pauses_without_skipping(): void {
		$backfill = $this->service( Backfill::class );
		$post_id  = $this->published();
		$run_id   = $backfill->start()['run_id'];
		$limit    = (string) ini_get( 'memory_limit' );

		// Room to run PHP, but not to allocate a canvas.
		ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 3 * MB_IN_BYTES ) ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Simulates a small host.

		try {
			$backfill->run_batch(
				array(
					'run_id' => $run_id,
					'offset' => 0,
				)
			);
		} finally {
			ini_set( 'memory_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restores it.
		}

		$run = $backfill->run();

		$this->assertSame( 0, $run['offset'] );
		$this->assertTrue( $run['cancelled'] );
		$this->assertFalse( $backfill->is_running() );

		$this->assertTrue( $backfill->resume() );
		$this->run_batches( $run_id );
		$this->assertSame( CardRepository::STATUS_CURRENT, $this->status( $post_id ) );
	}

	/**
	 * Cancelling stops the queued batch, and resuming carries on after the last one.
	 *
	 * @return void
	 */
	public function test_cancel_and_resume(): void {
		$backfill = $this->service( Backfill::class );
		array_map( fn (): int => $this->published(), range( 1, Backfill::BATCH_SIZE + 1 ) );
		$this->clear_queue();

		$run_id = $backfill->start()['run_id'];
		$backfill->run_batch(
			array(
				'run_id' => $run_id,
				'offset' => 0,
			)
		);

		$this->assertTrue( $backfill->cancel() );
		$this->assertSame( 0, $this->service( Scheduler::class )->pending_count() );

		$this->assertTrue( $backfill->resume() );
		$this->run_batches( $run_id );
		$this->assertSame( Backfill::BATCH_SIZE + 1, $backfill->run()['generated'] );
	}

	/**
	 * Runs batches until the run ends.
	 *
	 * @param string $run_id Run ID.
	 *
	 * @return void
	 */
	private function run_batches( string $run_id ): void {
		$backfill = $this->service( Backfill::class );

		for ( $i = 0; $i < 20; $i++ ) {
			if ( ! $backfill->is_running() ) {
				break;
			}

			$backfill->run_batch(
				array(
					'run_id' => $run_id,
					'offset' => $backfill->run()['offset'],
				)
			);
		}

		$this->assertFalse( $backfill->is_running() );
	}
}
