<?php
/**
 * Which characters a font file has glyphs for.
 *
 * Implements the coverage check of SPEC.md §6.1 step 5.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Render;

use ChrxDigital\SocialCardStudio\Support\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the character map of a TrueType or OpenType file.
 *
 * GD draws a character the font lacks as an empty box and says nothing, and its
 * measurements cannot tell that box from a real glyph of the same width. The font's
 * own `cmap` table is the only reliable answer.
 *
 * @since 1.0.0
 */
final class FontCoverage {

	/**
	 * Parsed ranges by file, each a list of first and last codepoint.
	 *
	 * @var array<string, array<int, array{0: int, 1: int}>|null>
	 */
	private static array $cache = array();

	/**
	 * Characters of a text that a font cannot draw.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Font file.
	 * @param string $text Text to check.
	 *
	 * @return string[] Missing characters, each once. Empty when the map cannot be read,
	 *                  since refusing every card over an odd font file would be worse.
	 */
	public static function missing( string $path, string $text ): array {
		$characters = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$ranges     = self::ranges( $path );

		if ( null === $ranges || ! is_array( $characters ) ) {
			return array();
		}

		$missing = array();

		foreach ( array_unique( $characters ) as $character ) {
			// Spaces, controls, joiners and variation selectors draw nothing.
			if ( 1 === preg_match( '/^[\p{Z}\p{C}\x{FE00}-\x{FE0F}]$/u', $character ) ) {
				continue;
			}

			if ( ! self::contains( $ranges, Str::codepoint( $character ) ) ) {
				$missing[] = $character;
			}
		}

		return $missing;
	}

	/**
	 * Binary search over sorted ranges.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{0: int, 1: int}> $ranges    Sorted ranges.
	 * @param int                               $codepoint Codepoint.
	 *
	 * @return bool True when covered.
	 */
	private static function contains( array $ranges, int $codepoint ): bool {
		$low  = 0;
		$high = count( $ranges ) - 1;

		while ( $low <= $high ) {
			$middle = intdiv( $low + $high, 2 );

			if ( $codepoint < $ranges[ $middle ][0] ) {
				$high = $middle - 1;
			} elseif ( $codepoint > $ranges[ $middle ][1] ) {
				$low = $middle + 1;
			} else {
				return true;
			}
		}

		return false;
	}

	/**
	 * The ranges a font covers.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Font file.
	 *
	 * @return array<int, array{0: int, 1: int}>|null Sorted ranges, or null when unreadable.
	 */
	private static function ranges( string $path ): ?array {
		if ( ! array_key_exists( $path, self::$cache ) ) {
			$cmap                 = self::cmap( $path );
			self::$cache[ $path ] = null === $cmap ? null : self::parse( $cmap );
		}

		return self::$cache[ $path ];
	}

	/**
	 * Reads the raw `cmap` table.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Font file.
	 *
	 * @return string|null Table bytes, or null.
	 */
	private static function cmap( string $path ): ?string {
		$base = 0;
		$head = self::read( $path, 0, 16 );

		if ( str_starts_with( $head, 'ttcf' ) && 16 === strlen( $head ) ) {
			// A collection: GD uses the first font in it.
			$base = self::u32( $head, 12 );
			$head = self::read( $path, $base, 16 );
		}

		if ( strlen( $head ) < 12 ) {
			return null;
		}

		$count     = self::u16( $head, 4 );
		$directory = self::read( $path, $base + 12, $count * 16 );

		$count = min( $count, intdiv( strlen( $directory ), 16 ) );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( 'cmap' === substr( $directory, $i * 16, 4 ) ) {
				$length = self::u32( $directory, $i * 16 + 12 );
				$table  = $length < 4 * MB_IN_BYTES ? self::read( $path, self::u32( $directory, $i * 16 + 8 ), $length ) : '';

				return strlen( $table ) === $length && $length > 4 ? $table : null;
			}
		}

		return null;
	}

	/**
	 * Extracts the Unicode ranges of a `cmap` table.
	 *
	 * @since 1.0.0
	 *
	 * @param string $cmap Table bytes.
	 *
	 * @return array<int, array{0: int, 1: int}>|null Sorted ranges, or null when it has no
	 *                                                Unicode map in a format handled here.
	 */
	private static function parse( string $cmap ): ?array {
		$best   = 0;
		$offset = 0;
		$count  = self::u16( $cmap, 2 );

		for ( $i = 0; $i < $count; $i++ ) {
			$platform = self::u16( $cmap, 4 + $i * 8 );
			$encoding = self::u16( $cmap, 6 + $i * 8 );

			if ( 0 !== $platform && ! ( 3 === $platform && in_array( $encoding, array( 1, 10 ), true ) ) ) {
				continue;
			}

			$start  = self::u32( $cmap, 8 + $i * 8 );
			$format = self::u16( $cmap, $start );

			// Format 12 covers all of Unicode, format 4 the first 65,536 characters.
			if ( in_array( $format, array( 4, 12 ), true ) && $format > $best ) {
				$best   = $format;
				$offset = $start;
			}
		}

		if ( 0 === $best ) {
			return null;
		}

		return 12 === $best ? self::parse_format_12( $cmap, $offset ) : self::parse_format_4( $cmap, $offset );
	}

	/**
	 * Segmented coverage: a plain list of ranges.
	 *
	 * @since 1.0.0
	 *
	 * @param string $cmap   Table bytes.
	 * @param int    $offset Start of the subtable.
	 *
	 * @return array<int, array{0: int, 1: int}> Sorted ranges.
	 */
	private static function parse_format_12( string $cmap, int $offset ): array {
		$ranges = array();
		$groups = min( self::u32( $cmap, $offset + 12 ), intdiv( strlen( $cmap ), 12 ) );

		for ( $i = 0; $i < $groups; $i++ ) {
			$at    = $offset + 16 + $i * 12;
			$first = self::u32( $cmap, $at );

			// Glyph zero is the "missing character" box itself.
			$ranges[] = array( 0 === self::u32( $cmap, $at + 8 ) ? $first + 1 : $first, self::u32( $cmap, $at + 4 ) );
		}

		return $ranges;
	}

	/**
	 * Segment mapping: ranges that may still point single characters at glyph zero.
	 *
	 * @since 1.0.0
	 *
	 * @param string $cmap   Table bytes.
	 * @param int    $offset Start of the subtable.
	 *
	 * @return array<int, array{0: int, 1: int}> Sorted ranges.
	 */
	private static function parse_format_4( string $cmap, int $offset ): array {
		$ranges = array();
		$double = self::u16( $cmap, $offset + 6 );
		$ends   = $offset + 14;
		$starts = $ends + $double + 2;
		$deltas = $starts + $double;
		$jumps  = $deltas + $double;

		for ( $i = 0; $i < $double; $i += 2 ) {
			$end   = self::u16( $cmap, $ends + $i );
			$start = self::u16( $cmap, $starts + $i );
			$delta = self::u16( $cmap, $deltas + $i );
			$jump  = self::u16( $cmap, $jumps + $i );

			for ( $codepoint = $start; $codepoint <= $end && $codepoint < 0xFFFF; $codepoint++ ) {
				$glyph = $codepoint;

				if ( 0 !== $jump ) {
					$glyph = self::u16( $cmap, $jumps + $i + $jump + 2 * ( $codepoint - $start ) );

					if ( 0 === $glyph ) {
						continue;
					}
				}

				if ( 0 === ( ( $glyph + $delta ) & 0xFFFF ) ) {
					continue;
				}

				$last = count( $ranges ) - 1;

				if ( $last >= 0 && $ranges[ $last ][1] === $codepoint - 1 ) {
					$ranges[ $last ][1] = $codepoint;
				} else {
					$ranges[] = array( $codepoint, $codepoint );
				}
			}
		}

		return $ranges;
	}

	/**
	 * Reads part of a file.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path   File.
	 * @param int    $offset Where to start.
	 * @param int    $length How much to read.
	 *
	 * @return string Bytes, possibly fewer than asked for.
	 */
	private static function read( string $path, int $offset, int $length ): string {
		if ( $length < 1 || ! is_readable( $path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Part of a local font file; WP_Filesystem cannot read a range.
		return (string) file_get_contents( $path, false, null, $offset, $length );
	}

	/**
	 * Big-endian unsigned 16-bit integer.
	 *
	 * @since 1.0.0
	 *
	 * @param string $bytes  Data.
	 * @param int    $offset Position.
	 *
	 * @return int Value, 0 past the end.
	 */
	private static function u16( string $bytes, int $offset ): int {
		return isset( $bytes[ $offset + 1 ] ) ? ( ord( $bytes[ $offset ] ) << 8 ) | ord( $bytes[ $offset + 1 ] ) : 0;
	}

	/**
	 * Big-endian unsigned 32-bit integer.
	 *
	 * @since 1.0.0
	 *
	 * @param string $bytes  Data.
	 * @param int    $offset Position.
	 *
	 * @return int Value, 0 past the end.
	 */
	private static function u32( string $bytes, int $offset ): int {
		return ( self::u16( $bytes, $offset ) << 16 ) | self::u16( $bytes, $offset + 2 );
	}
}
