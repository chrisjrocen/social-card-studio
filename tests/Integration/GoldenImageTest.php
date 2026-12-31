<?php
/**
 * Visual regression.
 *
 * Implements SPEC.md §19.2: ten titles across the six presets, compared with stored
 * images. After a deliberate change to a design, run with SCSTUDIO_UPDATE_GOLDENS=1 and
 * review the changed files like any other diff.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Integration;

use ChrxDigital\SocialCardStudio\Render\FontResolver;
use ChrxDigital\SocialCardStudio\Render\MemoryGuard;
use ChrxDigital\SocialCardStudio\Render\RenderContext;
use ChrxDigital\SocialCardStudio\Render\RendererFactory;
use ChrxDigital\SocialCardStudio\Render\UnsupportedScriptException;
use ChrxDigital\SocialCardStudio\Settings\Settings;
use ChrxDigital\SocialCardStudio\Support\Str;
use ChrxDigital\SocialCardStudio\Templates\TemplateRegistry;

/**
 * Compares downscaled renders, so font antialiasing differences between GD builds do
 * not count while a moved line or a changed colour does.
 */
final class GoldenImageTest extends IntegrationTestCase {

	private const WIDTH = 300;

	private const HEIGHT = 158;

	/**
	 * Largest share of pixels that may differ visibly.
	 */
	private const TOLERANCE = 0.015;

	/**
	 * How far a channel must move, out of 255, for a pixel to count as different.
	 */
	private const VISIBLE = 32;

	/**
	 * Titles the renderer must draw.
	 */
	private const TITLES = array(
		'one-word'      => 'Welcome',
		'twelve-words'  => 'How a small newsroom in Kampala rebuilt its website in one weekend',
		'forty-words'   => 'Everything we learned from publishing one long article every single week for an entire year, including what readers opened, what they ignored, which headlines travelled the furthest, and why the pieces we nearly threw away turned out to matter most of all',
		'all-caps'      => 'BREAKING: PARLIAMENT PASSES THE NEW BUDGET',
		'emoji'         => 'Launch day 🚀 is finally here 🎉',
		'luganda'       => 'Ŋŋenda ku nnyanja n’omwana wange: ebyafaayo by’e Buganda',
		'unbroken'      => 'Donaudampfschifffahrtskapitäns',
		'html-entities' => 'Fish &amp; Chips &#8211; &ldquo;the best&rdquo; caf&eacute; &lt;ever&gt;',
	);

	/**
	 * Titles that must be refused rather than drawn as broken text.
	 */
	private const REFUSED = array(
		'arabic'  => 'كيف تبني موقعا إخباريا في عطلة نهاية الأسبوع',
		'amharic' => 'ሰላም ለዓለም እንኳን ደህና መጡ',
	);

	/**
	 * Every preset draws every title as it did before.
	 *
	 * @dataProvider presets
	 *
	 * @param string $preset Preset ID.
	 *
	 * @return void
	 */
	public function test_preset( string $preset ): void {
		$differences = array();

		foreach ( self::TITLES as $name => $title ) {
			$actual = $this->downscale( $this->render( $preset, $title ) );
			$golden = dirname( __DIR__ ) . "/fixtures/golden/$preset-$name.png";

			if ( '1' === getenv( 'SCSTUDIO_UPDATE_GOLDENS' ) ) {
				wp_mkdir_p( dirname( $golden ) );
				imagepng( $actual, $golden, 9 );
			}

			$this->assertFileExists( $golden );

			$share = $this->difference( imagecreatefrompng( $golden ), $actual );

			if ( $share > self::TOLERANCE ) {
				$differences[] = sprintf( '%s: %.1f%% of pixels differ', $name, $share * 100 );
			}
		}

		$this->assertSame( array(), $differences );
	}

	/**
	 * Scripts GD cannot shape are refused by every preset.
	 *
	 * @dataProvider presets
	 *
	 * @param string $preset Preset ID.
	 *
	 * @return void
	 */
	public function test_unsupported_scripts_are_refused( string $preset ): void {
		foreach ( self::REFUSED as $name => $title ) {
			try {
				$this->render( $preset, $title );
				$this->fail( "$name was drawn." );
			} catch ( UnsupportedScriptException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	/**
	 * The shipped presets.
	 *
	 * @return array<string, array{0: string}> Cases.
	 */
	public static function presets(): array {
		$cases = array();

		foreach ( TemplateRegistry::PRESETS as $id ) {
			$cases[ $id ] = array( $id );
		}

		return $cases;
	}

	/**
	 * Draws a preset with fixed content.
	 *
	 * @param string $preset Preset ID.
	 * @param string $title  Raw title.
	 *
	 * @return string JPEG bytes.
	 */
	private function render( string $preset, string $title ): string {
		$headline = Str::normalize( $title );

		$this->configure( array( 'typography' => array( 'source' => 'bundled' ) ) );

		$tokens = array(
			'title'           => $headline,
			'headline'        => $headline,
			'share_headline'  => $headline,
			'subhead'         => '',
			'excerpt'         => 'A short summary of the article, as an editor would write it.',
			'site_name'       => 'The Example Post',
			'site_tagline'    => 'News worth sharing',
			'site_logo'       => '',
			'domain'          => 'example.org',
			'brand_accent'    => '#2563EB',
			'primary_term'    => 'Technology',
			'date'            => '14 March 2026',
			'reading_time'    => '4 min read',
			'author_name'     => 'Amina Nakato',
			'author_role'     => 'Senior editor',
			'author_avatar'   => '',
			'featured_image'  => (string) $this->photo(),
			'post_type_label' => 'Post',
			'permalink'       => 'https://example.org/post',
		);

		return $this->service( RendererFactory::class )->create()->render(
			$this->service( TemplateRegistry::class )->get( $preset ),
			new RenderContext(
				$tokens,
				new FontResolver( $this->service( Settings::class ) ),
				$this->service( MemoryGuard::class ),
				0,
				90
			)
		)->bytes;
	}

	/**
	 * One featured image per test.
	 *
	 * @return int Attachment ID.
	 */
	private function photo(): int {
		static $photos = array();

		$key = $this->getName();

		return $photos[ $key ] ??= $this->image();
	}

	/**
	 * Shrinks a render to the stored size.
	 *
	 * @param string $bytes JPEG bytes.
	 *
	 * @return \GdImage Small image.
	 */
	private function downscale( string $bytes ): \GdImage {
		$source = imagecreatefromstring( $bytes );
		$small  = imagecreatetruecolor( self::WIDTH, self::HEIGHT );

		imagecopyresampled( $small, $source, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, imagesx( $source ), imagesy( $source ) );

		return $small;
	}

	/**
	 * Share of pixels that differ visibly.
	 *
	 * @param \GdImage $expected Stored image.
	 * @param \GdImage $actual   Fresh image.
	 *
	 * @return float 0 to 1.
	 */
	private function difference( \GdImage $expected, \GdImage $actual ): float {
		$different = 0;

		for ( $y = 0; $y < self::HEIGHT; $y++ ) {
			for ( $x = 0; $x < self::WIDTH; $x++ ) {
				$a = imagecolorat( $expected, $x, $y );
				$b = imagecolorat( $actual, $x, $y );

				$delta = max(
					abs( ( $a >> 16 & 255 ) - ( $b >> 16 & 255 ) ),
					abs( ( $a >> 8 & 255 ) - ( $b >> 8 & 255 ) ),
					abs( ( $a & 255 ) - ( $b & 255 ) )
				);

				$different += $delta > self::VISIBLE ? 1 : 0;
			}
		}

		return $different / ( self::WIDTH * self::HEIGHT );
	}
}
