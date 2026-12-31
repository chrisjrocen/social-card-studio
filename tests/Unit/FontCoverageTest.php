<?php
/**
 * Font coverage tests.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Tests\Unit;

use ChrxDigital\SocialCardStudio\Render\BundledFonts;
use ChrxDigital\SocialCardStudio\Render\FontCoverage;
use ChrxDigital\SocialCardStudio\Render\FontResolver;
use ChrxDigital\SocialCardStudio\Render\ResolvedFont;
use ChrxDigital\SocialCardStudio\Render\UnsupportedScriptException;
use ChrxDigital\SocialCardStudio\Settings\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Covers SPEC §6.2: correct or fallback, never empty boxes.
 */
final class FontCoverageTest extends TestCase {

	/**
	 * Letters the fonts have are found, and ones they lack are named.
	 *
	 * @return void
	 */
	public function test_missing_characters(): void {
		$path = BundledFonts::default_for( ResolvedFont::ROLE_HEADING, 700 )->path;

		$this->assertSame( array(), FontCoverage::missing( $path, "Ŋŋenda ku nnyanja, n’omwana: “café” — 50% €\u{00A0}\u{200B}" ) );
		$this->assertSame( array( '世', '界' ), FontCoverage::missing( $path, 'Hello 世界 世' ) );
		$this->assertSame( array(), FontCoverage::missing( __FILE__, '世界' ), 'A file that is not a font says nothing about coverage.' );
	}

	/**
	 * A foreign word is refused even when most of the title is Latin.
	 *
	 * @dataProvider undrawable
	 *
	 * @param string $text   Text.
	 * @param string $script Expected script.
	 *
	 * @return void
	 */
	public function test_letters_no_font_has_are_refused( string $text, string $script ): void {
		try {
			$this->cover( $text );
			$this->fail( 'It would have been drawn as boxes.' );
		} catch ( UnsupportedScriptException $e ) {
			$this->assertSame( $script, $e->script );
		}
	}

	/**
	 * Titles outside the bundled fonts.
	 *
	 * @return array<string, array{0: string, 1: string}> Cases.
	 */
	public static function undrawable(): array {
		return array(
			'Amharic'  => array( 'ሰላም ለዓለም', 'ethiopic' ),
			'Chinese'  => array( 'A long English title with 世界 in it', 'han' ),
			'Korean'   => array( '안녕하세요', 'hangul' ),
			'Hebrew'   => array( 'שלום עולם', 'hebrew' ),
			'Georgian' => array( 'გამარჯობა', 'other' ),
		);
	}

	/**
	 * Every role draws the languages the listing promises, borrowing a font if need be.
	 *
	 * @return void
	 */
	public function test_promised_languages_are_drawn(): void {
		$text = 'Ŋŋenda Ọjọ ẹkọ ṣe Ịgbọ ṅ Ɓaƙi ɗan ƴa Żółć Tiếng Việt Привет їґ Ελλάδα ώ';

		foreach ( array( ResolvedFont::ROLE_HEADING, ResolvedFont::ROLE_BODY, ResolvedFont::ROLE_MONO ) as $role ) {
			$this->assertSame( $text, $this->resolver()->cover( BundledFonts::default_for( $role, 700 ), $text )['text'] );
		}

		$serif = BundledFonts::get( 'source-serif-4', ResolvedFont::ROLE_HEADING, 700 );
		$this->assertSame( $text, $this->resolver()->cover( $serif, $text )['text'] );
	}

	/**
	 * Accents are combined with their letter, or left out where that is impossible.
	 *
	 * @return void
	 */
	public function test_loose_accents(): void {
		$this->assertSame( 'Ọjọ ẹkọ', $this->cover( 'Ọjọ́ ẹ̀kọ́' )['text'] );

		if ( class_exists( \Normalizer::class ) ) {
			$this->assertSame( 'Café', $this->cover( "Cafe\u{0301}" )['text'] );
		}
	}

	/**
	 * A symbol is not worth losing the card over.
	 *
	 * @return void
	 */
	public function test_a_missing_symbol_is_dropped(): void {
		$this->assertSame( 'From A B', $this->cover( 'From A ♪ B' )['text'] );
	}

	/**
	 * A theme font without the letters gives way to the bundled one.
	 *
	 * @return void
	 */
	public function test_the_bundled_font_steps_in(): void {
		$bare = new ResolvedFont( ResolvedFont::ROLE_HEADING, 'Bare', $this->font_with_only( 'A' ), 700, ResolvedFont::STEP_THEME );

		$this->assertSame( 'Bare', $this->resolver()->cover( $bare, 'AAA' )['font']->family );
		$this->assertSame( ResolvedFont::STEP_BUNDLED, $this->resolver()->cover( $bare, 'ABC' )['font']->step );
	}

	/**
	 * Covers a text starting from the bundled heading font.
	 *
	 * @param string $text Text.
	 *
	 * @return array{font: ResolvedFont, text: string} Result.
	 */
	private function cover( string $text ): array {
		return $this->resolver()->cover( BundledFonts::default_for( ResolvedFont::ROLE_HEADING, 700 ), $text );
	}

	/**
	 * A resolver with default settings.
	 *
	 * @return FontResolver Resolver.
	 */
	private function resolver(): FontResolver {
		return new FontResolver( new Settings() );
	}

	/**
	 * Writes a file holding nothing but a format 12 character map for one character.
	 *
	 * @param string $character Character.
	 *
	 * @return string Path.
	 */
	private function font_with_only( string $character ): string {
		$codepoint = mb_ord( $character );
		$cmap      = pack( 'nn', 0, 1 ) . pack( 'nnN', 3, 10, 12 ) . pack( 'nnNNN', 12, 0, 28, 0, 1 ) . pack( 'NNN', $codepoint, $codepoint, 1 );
		$path      = tempnam( sys_get_temp_dir(), 'scstudio' ) . '.ttf';

		file_put_contents( $path, "\x00\x01\x00\x00" . pack( 'nnnn', 1, 0, 0, 0 ) . 'cmap' . pack( 'NNN', 0, 28, strlen( $cmap ) ) . $cmap );

		return $path;
	}
}
