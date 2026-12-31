<?php
/**
 * Network-wide defaults and locks.
 *
 * Implements SPEC.md §16.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings a network administrator supplies for every site.
 *
 * Each field has a value and a lock. An unlocked value is only the starting point for
 * new sites. A locked value overrides every site, and the site's own value is kept
 * underneath so that unlocking gives it back.
 *
 * @since 1.0.0
 */
final class NetworkSettings {

	public const OPTION = 'scstudio_network_settings';

	/**
	 * Settings the network can control, by dotted path.
	 */
	public const FIELDS = array(
		'brand.accent',
		'default_template',
		'alt_text_pattern',
		'output.quality',
		'fetch_avatars',
	);

	/**
	 * Stored values and locks.
	 *
	 * @since 1.0.0
	 *
	 * @return array{values: array<string, mixed>, locks: string[]} Network settings.
	 */
	public function all(): array {
		$empty = array(
			'values' => array(),
			'locks'  => array(),
		);

		if ( ! is_multisite() ) {
			return $empty;
		}

		$stored = get_site_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			return $empty;
		}

		$values = array_intersect_key( (array) ( $stored['values'] ?? array() ), array_flip( self::FIELDS ) );

		return array(
			'values' => $values,
			// A lock with no value to enforce would mean nothing.
			'locks'  => array_values( array_intersect( (array) ( $stored['locks'] ?? array() ), array_keys( $values ) ) ),
		);
	}

	/**
	 * Whether a setting is locked.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Dotted path.
	 *
	 * @return bool True when locked.
	 */
	public function is_locked( string $path ): bool {
		return in_array( $path, $this->all()['locks'], true );
	}

	/**
	 * Validates and stores.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $values Values by dotted path.
	 * @param string[]             $locks  Dotted paths to lock.
	 *
	 * @return array{ok: bool, errors: string[]} Result.
	 */
	public function save( array $values, array $locks ): array {
		$settings = SettingsSchema::defaults();

		foreach ( self::FIELDS as $path ) {
			if ( array_key_exists( $path, $values ) ) {
				$settings = self::with( $settings, $path, $values[ $path ] );
			}
		}

		// The same validator as a single site, so the network cannot store a value a
		// site would have refused.
		$result = ( new Settings( $this ) )->sanitize( $settings );

		if ( ! $result['ok'] ) {
			return array(
				'ok'     => false,
				'errors' => $result['errors'],
			);
		}

		$clean = array();

		foreach ( self::FIELDS as $path ) {
			$clean[ $path ] = self::read( $result['value'], $path );
		}

		update_site_option(
			self::OPTION,
			array(
				'values' => $clean,
				'locks'  => array_values( array_intersect( self::FIELDS, $locks ) ),
			)
		);

		return array(
			'ok'     => true,
			'errors' => array(),
		);
	}

	/**
	 * Applies the locked values to a site's settings.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Site settings.
	 *
	 * @return array<string, mixed> Settings with every lock applied.
	 */
	public function enforce( array $settings ): array {
		$network = $this->all();

		foreach ( $network['locks'] as $path ) {
			$settings = self::with( $settings, $path, $network['values'][ $path ] );
		}

		return $settings;
	}

	/**
	 * Puts a site's own values back under the locks before saving.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $input  Settings about to be saved.
	 * @param array<string, mixed> $stored What the site has stored.
	 *
	 * @return array<string, mixed> Settings to save.
	 */
	public function restore( array $input, array $stored ): array {
		foreach ( $this->all()['locks'] as $path ) {
			$input = self::with( $input, $path, self::read( $stored, $path ) );
		}

		return $input;
	}

	/**
	 * Starting settings for a new site.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Plugin defaults with the network's values on top.
	 */
	public function seed(): array {
		$settings = SettingsSchema::defaults();

		foreach ( $this->all()['values'] as $path => $value ) {
			$settings = self::with( $settings, (string) $path, $value );
		}

		return $settings;
	}

	/**
	 * Reads a dotted path.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $path     Dotted path.
	 *
	 * @return mixed Value, or null.
	 */
	public static function read( array $settings, string $path ): mixed {
		$value = $settings;

		foreach ( explode( '.', $path ) as $segment ) {
			$value = is_array( $value ) ? ( $value[ $segment ] ?? null ) : null;
		}

		return $value;
	}

	/**
	 * Returns settings with a dotted path replaced.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param string               $path     Dotted path, at most two segments deep.
	 * @param mixed                $value    New value.
	 *
	 * @return array<string, mixed> Changed settings.
	 */
	private static function with( array $settings, string $path, mixed $value ): array {
		$segments = explode( '.', $path );

		if ( 1 === count( $segments ) ) {
			$settings[ $path ] = $value;

			return $settings;
		}

		$group                    = (array) ( $settings[ $segments[0] ] ?? array() );
		$group[ $segments[1] ]    = $value;
		$settings[ $segments[0] ] = $group;

		return $settings;
	}
}
