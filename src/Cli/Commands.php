<?php
/**
 * WP-CLI commands.
 *
 * Implements the command list in SPEC.md §21.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Cli;

use ChrxDigital\SocialCardStudio\Card\CardRepository;
use ChrxDigital\SocialCardStudio\Card\Language;
use ChrxDigital\SocialCardStudio\Card\RenderProfile;
use ChrxDigital\SocialCardStudio\Card\TokenResolver;
use ChrxDigital\SocialCardStudio\Generation\Backfill;
use ChrxDigital\SocialCardStudio\Generation\CardGenerator;
use ChrxDigital\SocialCardStudio\Render\FontResolver;
use ChrxDigital\SocialCardStudio\Render\MemoryGuard;
use ChrxDigital\SocialCardStudio\Render\RenderContext;
use ChrxDigital\SocialCardStudio\Render\RendererFactory;
use ChrxDigital\SocialCardStudio\Settings\Settings;
use ChrxDigital\SocialCardStudio\Storage\CardDirectory;
use ChrxDigital\SocialCardStudio\Storage\CardStore;
use ChrxDigital\SocialCardStudio\Support\EventsTable;
use ChrxDigital\SocialCardStudio\Templates\TemplateRegistry;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Generates and maintains social cards.
 *
 * @since 1.0.0
 */
final class Commands {

	/**
	 * How often to drop the object cache in a long loop.
	 */
	private const CACHE_FLUSH_EVERY = 50;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param CardGenerator    $generator  Card generation.
	 * @param CardRepository   $repository Card meta storage.
	 * @param CardStore        $store      Card files.
	 * @param CardDirectory    $directory  Card storage directory.
	 * @param Backfill         $backfill   Post selection.
	 * @param TemplateRegistry $templates  Templates.
	 * @param RenderProfile    $profile    Template resolution.
	 * @param TokenResolver    $tokens     Token resolution.
	 * @param RendererFactory  $factory    Renderer selection.
	 * @param FontResolver     $fonts      Font chain.
	 * @param MemoryGuard      $memory     Memory guard.
	 * @param Settings         $settings   Plugin settings.
	 */
	public function __construct(
		private readonly CardGenerator $generator,
		private readonly CardRepository $repository,
		private readonly CardStore $store,
		private readonly CardDirectory $directory,
		private readonly Backfill $backfill,
		private readonly TemplateRegistry $templates,
		private readonly RenderProfile $profile,
		private readonly TokenResolver $tokens,
		private readonly RendererFactory $factory,
		private readonly FontResolver $fonts,
		private readonly MemoryGuard $memory,
		private readonly Settings $settings
	) {}

	/**
	 * Generates cards for the given posts.
	 *
	 * A card that is already up to date is left alone.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more post IDs.
	 *
	 * [--force]
	 * : Redraw cards that are already up to date.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scstudio generate 12 15 --force
	 *
	 * @since 1.0.0
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Named arguments.
	 *
	 * @return void
	 */
	public function generate( array $args, array $assoc ): void {
		$this->run( array_map( 'intval', $args ), ! empty( $assoc['force'] ) );
	}

	/**
	 * Regenerates cards in bulk.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Redraw every published post of the enabled post types.
	 *
	 * [--stale]
	 * : Only posts with no card, or whose card is out of date.
	 *
	 * [--post_type=<type>]
	 * : Limit to one enabled post type. On its own it redraws all of that type.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scstudio regenerate --stale
	 *     wp scstudio regenerate --all --post_type=page
	 *
	 * @since 1.0.0
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Named arguments.
	 *
	 * @return void
	 */
	public function regenerate( array $args, array $assoc ): void {
		$stale = ! empty( $assoc['stale'] );
		$type  = (string) ( $assoc['post_type'] ?? '' );

		if ( $stale && ! empty( $assoc['all'] ) ) {
			WP_CLI::error( 'Use either --all or --stale, not both.' );
		}

		if ( ! $stale && empty( $assoc['all'] ) && '' === $type ) {
			WP_CLI::error( 'Say what to regenerate: --all, --stale or --post_type=<type>.' );
		}

		$enabled = (array) $this->settings->get( 'enabled_post_types', array() );

		if ( '' !== $type && ! in_array( $type, $enabled, true ) ) {
			WP_CLI::error( sprintf( 'Cards are not enabled for "%s". Enabled: %s.', $type, implode( ', ', $enabled ) ) );
		}

		$ids = $this->backfill->find_posts(
			'' !== $type ? array( 'post_types' => array( $type ) ) : array(),
			$stale ? Backfill::SCOPE_STALE : Backfill::SCOPE_ALL
		);

		if ( array() === $ids ) {
			WP_CLI::success( 'Nothing to do.' );

			return;
		}

		$this->run( $ids, ! $stale );
	}

	/**
	 * Checks the installation and looks for orphaned records and files.
	 *
	 * ## OPTIONS
	 *
	 * [--repair]
	 * : Fix what can be fixed. Records whose file is missing are cleared, so the card is
	 * drawn again when it is next needed. Files no record points at are queued for the
	 * normal purge.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scstudio doctor
	 *     wp scstudio doctor --repair
	 *
	 * @since 1.0.0
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Named arguments.
	 *
	 * @return void
	 */
	public function doctor( array $args, array $assoc ): void {
		$repair   = ! empty( $assoc['repair'] );
		$problems = 0;

		if ( $repair ) {
			$this->directory->provision();

			if ( ! EventsTable::exists() ) {
				EventsTable::install();
			}
		}

		$guards = $this->directory->guards();

		$checks = array(
			'GD with FreeType is available' => $this->factory->available(),
			'Card directory is writable'    => $this->directory->is_writable(),
			'Card directory is guarded'     => $guards['index'] && $guards['htaccess'],
			'Events table exists'           => EventsTable::exists(),
			'All templates are valid'       => array() === $this->templates->errors(),
		);

		foreach ( $checks as $label => $passed ) {
			WP_CLI::log( ( $passed ? '[ok]   ' : '[fail] ' ) . $label );

			$problems += $passed ? 0 : 1;
		}

		$known   = array();
		$missing = array();

		foreach ( $this->repository->ids_with_card() as $post_id ) {
			$record = $this->repository->get( $post_id );

			if ( null === $record || ! $record->exists( $this->directory ) ) {
				$missing[] = $post_id;
				continue;
			}

			$known[ $record->file() ] = true;
		}

		$home = $this->generator->home_record();

		if ( null !== $home ) {
			$known[ $home->file() ] = true;
		}

		foreach ( $this->store->retired() as $entry ) {
			$known[ (string) ( $entry['file'] ?? '' ) ] = true;
		}

		$strays = array_filter( $this->store->files(), static fn ( string $file ): bool => ! isset( $known[ $file ] ) );

		WP_CLI::log( sprintf( '%s Records whose file is missing: %d', array() === $missing ? '[ok]  ' : '[fail]', count( $missing ) ) );
		WP_CLI::log( sprintf( '%s Files no record points at: %d', array() === $strays ? '[ok]  ' : '[fail]', count( $strays ) ) );

		if ( $repair ) {
			foreach ( $missing as $post_id ) {
				$this->repository->delete( $post_id );
			}

			foreach ( $strays as $file ) {
				$this->store->retire( $file, 0 );
			}

			if ( array() !== $missing || array() !== $strays ) {
				WP_CLI::log( sprintf( 'Cleared %d records and queued %d files for the purge.', count( $missing ), count( $strays ) ) );
			}
		} else {
			$problems += count( $missing ) + count( $strays );
		}

		if ( $problems > 0 ) {
			WP_CLI::error( $repair ? 'Some problems need fixing by hand.' : 'Problems found. Run again with --repair to fix orphaned records and files.' );
		}

		WP_CLI::success( 'Everything looks right.' );
	}

	/**
	 * Deletes superseded card files.
	 *
	 * Files stay for a grace window, 30 days by default, because social networks keep
	 * linking to an old card after it is replaced. Only files past it are deleted.
	 *
	 * ## OPTIONS
	 *
	 * --retired
	 * : Confirms that superseded files are what should be purged.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scstudio purge --retired
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function purge(): void {
		$deleted = $this->store->purge_retired();

		WP_CLI::success( sprintf( '%d files deleted, %d still inside the grace window.', $deleted, count( $this->store->retired() ) ) );
	}

	/**
	 * Draws one card to a file, without storing it.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : Post to draw. The site card when left out.
	 *
	 * [--template=<id>]
	 * : Template to use instead of the configured one.
	 *
	 * [--output=<path>]
	 * : Where to write the JPEG. Defaults to the current directory.
	 *
	 * ## EXAMPLES
	 *
	 *     wp scstudio test-render --post=12 --template=bold-statement --output=/tmp/card.jpg
	 *
	 * @subcommand test-render
	 *
	 * @since 1.0.0
	 *
	 * @param string[]             $args  Positional arguments.
	 * @param array<string, mixed> $assoc Named arguments.
	 *
	 * @return void
	 */
	public function test_render( array $args, array $assoc ): void {
		$post_id  = (int) ( $assoc['post'] ?? 0 );
		$template = (string) ( $assoc['template'] ?? '' );
		$output   = (string) ( $assoc['output'] ?? 'social-card.jpg' );

		if ( $post_id > 0 && null === get_post( $post_id ) ) {
			WP_CLI::error( sprintf( 'There is no post %d.', $post_id ) );
		}

		if ( '' !== $template && ! $this->templates->exists( $template ) ) {
			WP_CLI::error( sprintf( 'There is no template "%s". Available: %s.', $template, implode( ', ', $this->templates->ids() ) ) );
		}

		$document = $this->templates->get_or_fallback( '' !== $template ? $template : $this->profile->template_for( $post_id ) );

		if ( null === $document ) {
			WP_CLI::error( 'No usable template is available.' );
		}

		try {
			$result = Language::within(
				$post_id,
				fn () => $this->factory->create()->render(
					$this->profile->document( $document, $post_id ),
					new RenderContext(
						$this->tokens->for_post( $post_id ),
						$this->fonts,
						$this->memory,
						$post_id,
						(int) $this->settings->get( 'output.quality', 82 )
					)
				)
			);
		} catch ( \Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A path the person at the terminal chose.
		if ( false === file_put_contents( $output, $result->bytes ) ) {
			WP_CLI::error( sprintf( 'Could not write %s.', $output ) );
		}

		WP_CLI::success(
			sprintf(
				'Wrote %s: %dx%d, %s, drawn in %d ms with %s%s.',
				$output,
				$result->width,
				$result->height,
				size_format( $result->size() ),
				(int) round( $result->duration_ms ),
				$document->id(),
				$result->is_degraded() ? ' (' . implode( ', ', $result->degradations ) . ')' : ''
			)
		);
	}

	/**
	 * Generates a list of posts and reports the outcome.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $ids   Post IDs.
	 * @param bool  $force Whether to redraw current cards.
	 *
	 * @return void
	 */
	private function run( array $ids, bool $force ): void {
		$drawn   = 0;
		$current = 0;
		$failed  = 0;

		foreach ( array_values( $ids ) as $index => $post_id ) {
			$result = $this->generator->ensure( $post_id, $force );

			if ( ! $result['ok'] ) {
				++$failed;
				WP_CLI::warning( sprintf( '#%d: %s', $post_id, $result['error'] ) );
			} elseif ( $result['rendered'] ) {
				++$drawn;
				WP_CLI::log( sprintf( '#%d: %s', $post_id, null !== $result['record'] ? $result['record']->url( $this->directory ) : '' ) );
			} else {
				++$current;
			}

			if ( 0 === ( $index + 1 ) % self::CACHE_FLUSH_EVERY ) {
				WP_CLI\Utils\wp_clear_object_cache();
			}
		}

		$summary = sprintf( '%d drawn, %d already up to date, %d failed.', $drawn, $current, $failed );

		if ( $failed > 0 ) {
			WP_CLI::error( $summary );
		}

		WP_CLI::success( $summary );
	}
}
