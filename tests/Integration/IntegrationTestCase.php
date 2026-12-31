<?php
/**
 * Shared set-up for the integration suite.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Card\CardRecord;
use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Generation\CardGenerator;
use ChrxDigital\SocialCardStudio\Plugin;
use ChrxDigital\SocialCardStudio\Settings\Settings;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;
use ChrxDigital\SocialCardStudio\Support\EventsTable;
use WP_UnitTestCase;

/**
 * Starts each test with default settings, no cards and no network.
 */
abstract class IntegrationTestCase extends WP_UnitTestCase {

	/**
	 * URLs WordPress tried to fetch during the test.
	 *
	 * @var string[]
	 */
	protected array $requests = array();

	/**
	 * Resets state a database rollback does not cover.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->requests = array();
		$this->service( Settings::class )->flush();
		$this->empty_card_directory();
		$this->service( CardDirectory::class )->provision();

		add_filter( 'pre_http_request', array( $this, 'refuse_request' ), 10, 3 );
	}

	/**
	 * Removes what the test drew.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->empty_card_directory();

		parent::tear_down();

		$this->service( Settings::class )->flush();
	}

	/**
	 * Records a request and refuses it, so no test depends on the network.
	 *
	 * @param mixed                $response Preempted response.
	 * @param array<string, mixed> $args     Request arguments.
	 * @param string               $url      Request URL.
	 *
	 * @return \WP_Error Refusal.
	 */
	public function refuse_request( $response, $args, $url ): \WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Core's hook signature.
		$this->requests[] = (string) $url;

		return new \WP_Error( 'blocked', 'No requests in tests.' );
	}

	/**
	 * Fetches one of the plugin's services.
	 *
	 * @template T of object
	 *
	 * @param string $id Service class.
	 *
	 * @phpstan-param class-string<T> $id
	 *
	 * @return T Service.
	 */
	protected function service( string $id ): object {
		return Plugin::instance()->container()->get( $id );
	}

	/**
	 * Changes settings, leaving the rest as they are.
	 *
	 * @param array<string, mixed> $changes Top-level keys to replace.
	 *
	 * @return void
	 */
	protected function configure( array $changes ): void {
		$result = $this->service( Settings::class )->save( array_merge( $this->service( Settings::class )->all(), $changes ) );

		$this->assertSame( array(), $result['errors'] );
	}

	/**
	 * Creates a published post.
	 *
	 * @param array<string, mixed> $fields Post fields.
	 *
	 * @return int Post ID.
	 */
	protected function published( array $fields = array() ): int {
		return (int) self::factory()->post->create( array_merge( array( 'post_title' => 'A headline worth sharing' ), $fields ) );
	}

	/**
	 * Draws the card of a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return CardRecord Its record.
	 */
	protected function draw( int $post_id ): CardRecord {
		$result = $this->service( CardGenerator::class )->ensure( $post_id );

		$this->assertSame( '', $result['error'] );
		$this->assertInstanceOf( CardRecord::class, $result['record'] );

		return $result['record'];
	}

	/**
	 * Uploads a real image.
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 *
	 * @return int Attachment ID.
	 */
	protected function image( int $width = 1600, int $height = 900 ): int {
		$canvas = imagecreatetruecolor( $width, $height );
		imagefill( $canvas, 0, 0, (int) imagecolorallocate( $canvas, 40, 90, 140 ) );

		$path = trailingslashit( wp_upload_dir()['path'] ) . 'photo-' . wp_generate_password( 8, false ) . '.jpg';
		imagejpeg( $canvas, $path, 80 );

		$id = (int) self::factory()->attachment->create_object(
			array(
				'file'           => $path,
				'post_mime_type' => 'image/jpeg',
			)
		);

		wp_update_attachment_metadata(
			$id,
			array(
				'width'  => $width,
				'height' => $height,
				'file'   => _wp_relative_upload_path( $path ),
			)
		);

		return $id;
	}

	/**
	 * Whether a render of this post is queued.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $force   Whether to look for a forced render.
	 *
	 * @return bool True when queued.
	 */
	protected function is_queued( int $post_id, bool $force = false ): bool {
		return as_has_scheduled_action(
			\ChrxDigital\SocialCardStudio\Generation\Scheduler::HOOK_GENERATE,
			array(
				array(
					'post_id' => $post_id,
					'force'   => $force,
				),
			)
		);
	}

	/**
	 * Drops everything queued so far.
	 *
	 * @return void
	 */
	protected function clear_queue(): void {
		$this->service( \ChrxDigital\SocialCardStudio\Generation\Scheduler::class )->cancel_all();
	}

	/**
	 * What status the plugin gives a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string Status.
	 */
	protected function status( int $post_id ): string {
		return $this->service( CardRepository::class )->status( get_post( $post_id ) );
	}

	/**
	 * Deletes every card file.
	 *
	 * @return void
	 */
	private function empty_card_directory(): void {
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$wp_filesystem->delete( $this->service( CardDirectory::class )->path(), true );
	}

	/**
	 * Asserts that the plugin's table is there, which nothing else would point at.
	 *
	 * @return void
	 */
	protected function assert_events_table(): void {
		$this->assertTrue( EventsTable::exists() );
	}
}
