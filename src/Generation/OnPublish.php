<?php
/**
 * On-publish trigger.
 *
 * Implements the "on publish/update" row of SPEC.md §11. Per §9.2, a card whose inputs
 * changed is always regenerated in the background.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Generation;

use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Settings\Settings;
use ChrxDigital\SocialCardStudio\Storage\Lifecycle;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Queues a card when a post is published or updated.
 *
 * Never renders inline. SPEC §4.4 calls that a release blocker, and it is the right
 * call: a render is hundreds of milliseconds and tens of megabytes, and an editor who
 * notices that saving got slower after installing a plugin uninstalls the plugin.
 * Everything this class does is decide whether to enqueue.
 *
 * @since 0.1.0
 */
final class OnPublish {

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 *
	 * @param Scheduler      $scheduler  Background queue.
	 * @param CardRepository $repository Card meta storage.
	 * @param Settings       $settings   Plugin settings.
	 */
	public function __construct(
		private readonly Scheduler $scheduler,
		private readonly CardRepository $repository,
		private readonly Settings $settings
	) {}

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_updated' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'on_meta_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_meta_changed' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_meta_changed' ), 10, 3 );
		add_action( 'set_object_terms', array( $this, 'on_terms_changed' ), 10, 6 );
		add_action( 'scstudio_settings_changed', array( $this, 'on_settings_changed' ) );
		// Covers what saves no plugin setting: a new install, a renamed site, a new logo.
		add_action( Lifecycle::CRON_HOOK, array( $this, 'on_settings_changed' ) );
	}

	/**
	 * Handles a status transition.
	 *
	 * @since 0.1.0
	 *
	 * @param string  $new_status Status being moved to.
	 * @param string  $old_status Status being moved from.
	 * @param WP_Post $post       The post.
	 *
	 * @return void
	 */
	public function on_transition( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' !== $new_status || $new_status === $old_status ) {
			return;
		}

		$this->maybe_enqueue( $post );
	}

	/**
	 * Handles an update to an already-published post.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after the update.
	 * @param WP_Post $before  Post before the update.
	 *
	 * @return void
	 */
	public function on_updated( int $post_id, WP_Post $after, WP_Post $before ): void {
		if ( 'publish' !== $after->post_status ) {
			return;
		}

		/*
		 * A REST request that only touched meta still fires post_updated with an
		 * unchanged post. Comparing the fields that actually feed the input hash is
		 * cheaper and more accurate than trying to detect the request's shape, and it
		 * covers bulk edit for free.
		 */
		if ( $this->is_unchanged( $before, $after ) ) {
			return;
		}

		$this->maybe_enqueue( $after );
	}

	/**
	 * Handles meta that feeds the card.
	 *
	 * A new featured image or a new primary category changes no post field, so
	 * post_updated alone would leave the old picture on the card.
	 *
	 * @since 1.0.0
	 *
	 * @param int|int[] $meta_id Meta row ID, or IDs when deleting.
	 * @param int       $post_id Post ID.
	 * @param string    $key     Meta key.
	 *
	 * @return void
	 */
	public function on_meta_changed( $meta_id, $post_id, $key ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Core's hook signature.
		$key = (string) $key;

		$feeds_card = in_array( $key, array( '_thumbnail_id', CardRepository::META_OVERRIDES, CardRepository::META_DISABLED ), true )
			|| str_starts_with( $key, '_yoast_wpseo_primary_' )
			|| str_starts_with( $key, 'rank_math_primary_' );

		if ( $feeds_card ) {
			$this->enqueue_by_id( (int) $post_id );
		}
	}

	/**
	 * Handles a changed category, which most presets print.
	 *
	 * @since 1.0.0
	 *
	 * @param int               $post_id    Object ID.
	 * @param array<int, mixed> $terms      Terms as passed in.
	 * @param int[]             $tt_ids     New term taxonomy IDs.
	 * @param string            $taxonomy   Taxonomy.
	 * @param bool              $append     Whether terms were appended.
	 * @param int[]             $old_tt_ids Previous term taxonomy IDs.
	 *
	 * @return void
	 */
	public function on_terms_changed( $post_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Core's hook signature.
		$new = array_map( 'intval', (array) $tt_ids );
		$old = array_map( 'intval', (array) $old_tt_ids );

		if ( array() === array_diff( $new, $old ) && ( $append || array() === array_diff( $old, $new ) ) ) {
			return;
		}

		$object = get_taxonomy( (string) $taxonomy );

		if ( false !== $object && $object->public && $object->hierarchical ) {
			$this->enqueue_by_id( (int) $post_id );
		}
	}

	/**
	 * Queues a published post by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	private function enqueue_by_id( int $post_id ): void {
		$post = get_post( $post_id );

		if ( $post instanceof WP_Post ) {
			$this->maybe_enqueue( $post );
		}
	}

	/**
	 * Queues the homepage card after a settings change.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function on_settings_changed(): void {
		$this->scheduler->enqueue_home();
	}

	/**
	 * Decides whether to queue, then queues.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return bool True when a job was queued.
	 */
	public function maybe_enqueue( WP_Post $post ): bool {
		if ( ! $this->should_enqueue( $post ) ) {
			return false;
		}

		return $this->scheduler->enqueue_generate( $post->ID );
	}

	/**
	 * Whether this post should be queued at all.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return bool True when it should.
	 */
	public function should_enqueue( WP_Post $post ): bool {
		if ( ! (bool) $this->settings->get( 'triggers.on_publish', true ) ) {
			return false;
		}

		// Autosaves and revisions are not the post; acting on them would generate a
		// card for a draft snapshot and then again for the real save.
		if ( wp_is_post_autosave( $post ) || wp_is_post_revision( $post ) ) {
			return false;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}

		if ( 'publish' !== $post->post_status ) {
			return false;
		}

		if ( ! in_array( $post->post_type, (array) $this->settings->get( 'enabled_post_types', array() ), true ) ) {
			return false;
		}

		return ! $this->repository->is_disabled( $post->ID );
	}

	/**
	 * Whether an update changed anything a card is drawn from.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $before Post before the update.
	 * @param WP_Post $after  Post after the update.
	 *
	 * @return bool True when nothing card-relevant changed.
	 */
	private function is_unchanged( WP_Post $before, WP_Post $after ): bool {
		foreach ( array( 'post_title', 'post_excerpt', 'post_author', 'post_status', 'post_name' ) as $field ) {
			if ( $before->{$field} !== $after->{$field} ) {
				return false;
			}
		}

		return true;
	}
}
