<?php
/**
 * Failure notice.
 *
 * Implements SPEC.md §12.3.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Admin;

use ChrxDigital\SocialCardStudio\Support\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Tells administrators when cards have been failing.
 *
 * A notice is identified by what went wrong, not by when. Dismissing "the uploads
 * folder is not writable" silences that problem for good, and a different problem
 * still gets through.
 *
 * @since 1.0.0
 */
final class Notices {

	public const CAPABILITY = 'manage_options';

	public const USER_META = 'scstudio_dismissed';

	public const ACTION = 'scstudio_dismiss_failure';

	/**
	 * How many dismissals to remember per user.
	 */
	private const MAX_REMEMBERED = 50;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Log $log Event log.
	 */
	public function __construct( private readonly Log $log ) {}

	/**
	 * Registers the hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Prints the notice when there is something new to say.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! $this->is_relevant_screen() ) {
			return;
		}

		$failure = $this->undismissed();

		if ( null === $failure ) {
			return;
		}

		$dismiss = wp_nonce_url(
			add_query_arg(
				array(
					'action'    => self::ACTION,
					'signature' => $failure['signature'],
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p><p><a href="%3$s">%4$s</a> &nbsp; <a href="%5$s">%6$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of failures. */
					_n( '%s social card could not be drawn in the last day.', '%s social cards could not be drawn in the last day.', $failure['count'], 'social-card-studio' ),
					number_format_i18n( $failure['count'] )
				)
			),
			esc_html( $failure['message'] ),
			esc_url( admin_url( 'admin.php?page=' . DiagnosticsPage::SLUG ) ),
			esc_html__( 'Open Diagnostics', 'social-card-studio' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss this problem', 'social-card-studio' )
		);
	}

	/**
	 * Remembers a dismissal.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_dismiss(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'social-card-studio' ), 403 );
		}

		check_admin_referer( self::ACTION );

		$signature = isset( $_GET['signature'] ) ? sanitize_key( wp_unslash( (string) $_GET['signature'] ) ) : '';

		if ( '' !== $signature ) {
			$this->dismiss( get_current_user_id(), $signature );
		}

		$back = wp_get_referer();

		wp_safe_redirect( false !== $back ? $back : admin_url() );
		exit;
	}

	/**
	 * Stores a dismissal for a user.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $user_id   User ID.
	 * @param string $signature Failure signature.
	 *
	 * @return void
	 */
	public function dismiss( int $user_id, string $signature ): void {
		$dismissed   = $this->dismissed( $user_id );
		$dismissed[] = $signature;

		update_user_meta( $user_id, self::USER_META, array_slice( array_values( array_unique( $dismissed ) ), -self::MAX_REMEMBERED ) );
	}

	/**
	 * The most common failure the current user has not dismissed.
	 *
	 * @since 1.0.0
	 *
	 * @return array{signature: string, message: string, count: int}|null Failure, or null.
	 */
	public function undismissed(): ?array {
		$dismissed = $this->dismissed( get_current_user_id() );

		foreach ( $this->log->failures_since( time() - DAY_IN_SECONDS ) as $failure ) {
			if ( ! in_array( $failure['signature'], $dismissed, true ) ) {
				return $failure;
			}
		}

		return null;
	}

	/**
	 * Signatures a user has dismissed.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string[] Signatures.
	 */
	private function dismissed( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::USER_META, true );

		return is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	}

	/**
	 * Whether this screen is one where the notice is useful.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True on the dashboard, the post lists and the plugin's own screens.
	 */
	private function is_relevant_screen(): bool {
		$screen = get_current_screen();

		if ( null === $screen ) {
			return false;
		}

		return in_array( $screen->base, array( 'dashboard', 'edit' ), true ) || str_contains( $screen->id, 'scstudio-' );
	}
}
