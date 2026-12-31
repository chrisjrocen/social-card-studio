<?php
/**
 * Suggested privacy policy text.
 *
 * Implements the privacy half of SPEC.md §18.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Offers wording for the site's privacy policy.
 *
 * @since 1.0.0
 */
final class Privacy {

	/**
	 * Registers the hook.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add_content' ) );
	}

	/**
	 * Adds the suggested text under Settings, Privacy.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function add_content(): void {
		wp_add_privacy_policy_content(
			'Social Card Studio',
			'<p>' . esc_html__( 'Share images for posts are drawn on this server and stored in the uploads folder. They can contain the author\'s display name, role and picture, which are already public on the post.', 'social-card-studio' ) . '</p>' .
			'<p>' . esc_html__( 'If downloading author pictures is turned on, this server requests them from Gravatar (gravatar.com). Gravatar receives a hash of the author\'s email address and this server\'s IP address. No visitor data is sent.', 'social-card-studio' ) . '</p>' .
			'<p>' . esc_html__( 'To limit abuse, a one-way hash of the IP address that requests a share image is kept for up to one hour.', 'social-card-studio' ) . '</p>'
		);
	}
}
