<?php
/**
 * Card byline on the user profile.
 *
 * Implements the author tokens of SPEC.md §8.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Admin;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an author set the line shown under their name.
 *
 * Without one the first line of the biography is used, which is often a sentence too
 * long for a card.
 *
 * @since 1.0.0
 */
final class UserProfile {

	public const META = 'scstudio_byline';

	private const NONCE = 'scstudio_byline_nonce';

	private const MAX_LENGTH = 100;

	/**
	 * Registers the hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ) );
		add_action( 'edit_user_profile', array( $this, 'render' ) );
		add_action( 'personal_options_update', array( $this, 'save' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
	}

	/**
	 * Prints the field.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User $user User being edited.
	 *
	 * @return void
	 */
	public function render( WP_User $user ): void {
		if ( ! user_can( $user, 'edit_posts' ) ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Social cards', 'social-card-studio' ) . '</h2>';
		wp_nonce_field( self::NONCE, self::NONCE );
		echo '<table class="form-table" role="presentation"><tbody><tr>';
		echo '<th><label for="scstudio_byline">' . esc_html__( 'Role shown on cards', 'social-card-studio' ) . '</label></th><td>';
		printf(
			'<input type="text" name="scstudio_byline" id="scstudio_byline" class="regular-text" maxlength="%d" value="%s" />',
			(int) self::MAX_LENGTH,
			esc_attr( (string) get_user_meta( $user->ID, self::META, true ) )
		);
		echo '<p class="description">' . esc_html__( 'For example "Senior editor". Leave empty to use the first line of the biography.', 'social-card-studio' ) . '</p>';
		echo '</td></tr></tbody></table>';
	}

	/**
	 * Saves the field.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User being saved.
	 *
	 * @return void
	 */
	public function save( int $user_id ): void {
		if ( ! isset( $_POST[ self::NONCE ], $_POST['scstudio_byline'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE ] ) ), self::NONCE )
			|| ! current_user_can( 'edit_user', $user_id )
		) {
			return;
		}

		$byline = mb_substr( sanitize_text_field( wp_unslash( (string) $_POST['scstudio_byline'] ) ), 0, self::MAX_LENGTH );

		if ( '' === $byline ) {
			delete_user_meta( $user_id, self::META );

			return;
		}

		update_user_meta( $user_id, self::META, wp_slash( $byline ) );
	}
}
