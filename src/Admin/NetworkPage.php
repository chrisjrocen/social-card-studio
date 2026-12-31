<?php
/**
 * Network settings screen.
 *
 * Implements SPEC.md §16.
 *
 * @package ChrxDigital\SocialCardStudio
 */

declare( strict_types=1 );

namespace ChrxDigital\SocialCardStudio\Admin;

use ChrxDigital\SocialCardStudio\Settings\NetworkSettings;
use ChrxDigital\SocialCardStudio\Settings\Settings;
use ChrxDigital\SocialCardStudio\Settings\SettingsSchema;
use ChrxDigital\SocialCardStudio\Templates\TemplateRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Network → Social Cards: defaults for every site, each with a lock.
 *
 * @since 1.0.0
 */
final class NetworkPage {

	public const SLUG = 'scstudio-network';

	public const CAPABILITY = 'manage_network_options';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param NetworkSettings  $network   Network defaults and locks.
	 * @param Settings         $settings  Plugin settings.
	 * @param TemplateRegistry $templates Templates.
	 */
	public function __construct(
		private readonly NetworkSettings $network,
		private readonly Settings $settings,
		private readonly TemplateRegistry $templates
	) {}

	/**
	 * Registers the screen and its handler.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'network_admin_menu', array( $this, 'add_menu' ) );
		add_action( 'network_admin_edit_scstudio_network', array( $this, 'handle' ) );
	}

	/**
	 * Adds the menu entry.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_submenu_page(
			'settings.php',
			__( 'Social Card Studio', 'social-card-studio' ),
			__( 'Social Cards', 'social-card-studio' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Saves the form.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'social-card-studio' ), 403 );
		}

		check_admin_referer( 'scstudio_network' );

		$posted = isset( $_POST['scstudio'] ) ? map_deep( (array) wp_unslash( $_POST['scstudio'] ), 'sanitize_text_field' ) : array();
		$locks  = isset( $_POST['scstudio_lock'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['scstudio_lock'] ) ) : array();

		$values = array(
			'brand.accent'     => (string) ( $posted['accent'] ?? '' ),
			'default_template' => (string) ( $posted['template'] ?? '' ),
			'alt_text_pattern' => (string) ( $posted['alt'] ?? '' ),
			'output.quality'   => (int) ( $posted['quality'] ?? 82 ),
			'fetch_avatars'    => ! empty( $posted['avatars'] ),
		);

		if ( ! $this->templates->exists( $values['default_template'] ) ) {
			$values['default_template'] = (string) SettingsSchema::defaults()['default_template'];
		}

		$result = $this->network->save( $values, $locks );

		$this->settings->flush();

		if ( ! $result['ok'] ) {
			set_site_transient( 'scstudio_network_errors', $result['errors'], MINUTE_IN_SECONDS );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => self::SLUG,
					'scstudio_notice' => $result['ok'] ? 'saved' : 'error',
				),
				network_admin_url( 'settings.php' )
			)
		);
		exit;
	}

	/**
	 * Renders the screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'social-card-studio' ), 403 );
		}

		$seed = $this->network->seed();

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Social card defaults', 'social-card-studio' ) . '</h1>';

		$this->render_notice();

		echo '<p>' . esc_html__( 'New sites start with these values. Lock a value to apply it to every site: site administrators can then see it but not change it. Unlocking gives each site back the value it had.', 'social-card-studio' ) . '</p>';
		echo '<form method="post" action="' . esc_url( network_admin_url( 'edit.php?action=scstudio_network' ) ) . '">';

		wp_nonce_field( 'scstudio_network' );

		echo '<table class="form-table" role="presentation"><tbody>';

		$this->open_row( 'scstudio-net-accent', __( 'Accent colour', 'social-card-studio' ) );
		printf(
			'<input type="text" id="scstudio-net-accent" name="scstudio[accent]" class="small-text" style="width:8em" value="%s" pattern="#[0-9A-Fa-f]{3,8}" />',
			esc_attr( (string) NetworkSettings::read( $seed, 'brand.accent' ) )
		);
		$this->close_row( 'brand.accent' );

		$this->open_row( 'scstudio-net-template', __( 'Default design', 'social-card-studio' ) );
		echo '<select id="scstudio-net-template" name="scstudio[template]">';

		foreach ( $this->templates->ids() as $id ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $id ),
				selected( (string) $seed['default_template'], $id, false ),
				esc_html( EditorAssets::label_for( $id ) )
			);
		}

		echo '</select>';
		$this->close_row( 'default_template' );

		$this->open_row( 'scstudio-net-alt', __( 'Alt text', 'social-card-studio' ) );
		printf(
			'<input type="text" id="scstudio-net-alt" name="scstudio[alt]" class="regular-text" maxlength="200" value="%s" />',
			esc_attr( (string) $seed['alt_text_pattern'] )
		);
		$this->close_row( 'alt_text_pattern' );

		$this->open_row( 'scstudio-net-quality', __( 'Image quality', 'social-card-studio' ) );
		printf(
			'<input type="number" id="scstudio-net-quality" name="scstudio[quality]" min="40" max="100" class="small-text" value="%d" />',
			(int) NetworkSettings::read( $seed, 'output.quality' )
		);
		$this->close_row( 'output.quality' );

		$this->open_row( 'scstudio-net-avatars', __( 'Author pictures', 'social-card-studio' ) );
		printf(
			'<label><input type="checkbox" id="scstudio-net-avatars" name="scstudio[avatars]" value="1"%s /> %s</label>',
			checked( (bool) $seed['fetch_avatars'], true, false ),
			esc_html__( 'Download author pictures from Gravatar', 'social-card-studio' )
		);
		$this->close_row( 'fetch_avatars' );

		echo '</tbody></table>';

		submit_button( __( 'Save defaults', 'social-card-studio' ) );

		echo '</form></div>';
	}

	/**
	 * Prints the result of a save.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading a redirect flag; the save itself was nonce-checked.
		$notice = isset( $_GET['scstudio_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['scstudio_notice'] ) ) : '';

		if ( 'saved' === $notice ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__( 'Defaults saved.', 'social-card-studio' ) );
		} elseif ( 'error' === $notice ) {
			$errors = get_site_transient( 'scstudio_network_errors' );
			$errors = is_array( $errors ) && array() !== $errors ? $errors : array( __( 'The defaults could not be saved.', 'social-card-studio' ) );

			echo '<div class="notice notice-error"><ul>';

			foreach ( $errors as $error ) {
				echo '<li>' . esc_html( (string) $error ) . '</li>';
			}

			echo '</ul></div>';
		}
	}

	/**
	 * Opens a form row.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id    Field ID.
	 * @param string $label Field label.
	 *
	 * @return void
	 */
	private function open_row( string $id, string $label ): void {
		printf( '<tr><th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $id ), esc_html( $label ) );
	}

	/**
	 * Prints the lock toggle and closes a form row.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Dotted setting path.
	 *
	 * @return void
	 */
	private function close_row( string $path ): void {
		printf(
			'<p><label><input type="checkbox" name="scstudio_lock[]" value="%s"%s /> %s</label></p></td></tr>',
			esc_attr( $path ),
			checked( $this->network->is_locked( $path ), true, false ),
			esc_html__( 'Lock for every site', 'social-card-studio' )
		);
	}
}
