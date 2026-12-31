<?php
/**
 * Uninstall handler.
 *
 * Implements SPEC.md §18.1: options, meta, table and files are removed only when
 * delete_data_on_uninstall is on. It defaults to off, because a plugin that destroys
 * a site's cards when it is briefly removed for debugging is a plugin nobody trusts
 * twice.
 *
 * @package ChrxDigital\SocialCardStudio
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes every trace of the plugin from the current site.
 *
 * @return void
 */
function scstudio_uninstall_site() {
	$settings = get_option( 'scstudio_settings', array() );

	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	global $wpdb;

	/*
	 * Attachments first: they are found through a meta key that is deleted below. Only
	 * the hidden records of cards carry it, never an image someone uploaded.
	 */
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup.
	$attachments = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_scstudio_card_marker'" );

	foreach ( $attachments as $attachment_id ) {
		wp_delete_attachment( (int) $attachment_id, true );
	}

	wp_unschedule_hook( 'scstudio_daily_cleanup' );

	foreach ( array( 'scstudio_generate_card', 'scstudio_backfill_batch', 'scstudio_generate_home_card' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	scstudio_uninstall_actions();

	// Every option, lock and transient the plugin writes starts with its prefix.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup; no core API for delete-by-prefix.
	$options = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'scstudio\\_%' OR option_name LIKE '\\_transient\\_scstudio\\_%' OR option_name LIKE '\\_transient\\_timeout\\_scstudio\\_%'" );

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	delete_option( 'rewrite_rules' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk meta cleanup; no core API for delete-by-key-prefix.
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_scstudio\\_%'" );

	scstudio_uninstall_rmdir( scstudio_uninstall_card_dir() );
}

/**
 * Deletes this plugin's queued and finished Action Scheduler jobs.
 *
 * The library is not loaded during uninstall, so its tables are read directly. They
 * may belong to another plugin such as WooCommerce, hence only our own rows go.
 *
 * @since 1.0.0
 *
 * @return void
 */
function scstudio_uninstall_actions() {
	global $wpdb;

	$actions = $wpdb->prefix . 'actionscheduler_actions';
	$logs    = $wpdb->prefix . 'actionscheduler_logs';

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall cleanup; table names derived from $wpdb->prefix.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $actions ) ) ) !== $actions ) {
		return;
	}

	$hooks = "( 'scstudio_generate_card', 'scstudio_backfill_batch', 'scstudio_generate_home_card' )";

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $logs ) ) ) === $logs ) {
		$wpdb->query( "DELETE l FROM {$logs} l INNER JOIN {$actions} a ON a.action_id = l.action_id WHERE a.hook IN {$hooks}" );
	}

	$wpdb->query( "DELETE FROM {$actions} WHERE hook IN {$hooks}" );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Drops the events table.
 *
 * @since 1.0.0
 *
 * @return void
 */
function scstudio_uninstall_table() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall cleanup.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->base_prefix}scstudio_events" );
}

/**
 * Deletes user preferences and network settings.
 *
 * @since 1.0.0
 *
 * @return void
 */
function scstudio_uninstall_shared() {
	delete_metadata( 'user', 0, 'scstudio_byline', '', true );
	delete_metadata( 'user', 0, 'scstudio_dismissed', '', true );
	delete_site_option( 'scstudio_network_settings' );
}

/**
 * Resolves this site's card directory.
 *
 * @return string Absolute path.
 */
function scstudio_uninstall_card_dir() {
	$uploads = wp_upload_dir( null, false );

	return trailingslashit( $uploads['basedir'] ) . 'social-card-studio';
}

/**
 * Recursively removes a directory.
 *
 * @param string $dir Absolute path.
 *
 * @return void
 */
function scstudio_uninstall_rmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$items = scandir( $dir );

	if ( false === $items ) {
		return;
	}

	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}

		$path = $dir . '/' . $item;

		if ( is_dir( $path ) ) {
			scstudio_uninstall_rmdir( $path );
		} else {
			wp_delete_file( $path );
		}
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem is not initialised during uninstall; a non-empty directory is left in place rather than fataling.
	@rmdir( $dir );
}

if ( is_multisite() ) {
	$scstudio_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	/*
	 * The events table is network-wide, so it is dropped once, and only if at least
	 * one site opted in to data deletion. Each site's opt-in is read before that
	 * site is cleaned, because cleaning deletes the setting that records it.
	 */
	$scstudio_drop_table  = false;
	$scstudio_drop_shared = false;

	foreach ( $scstudio_sites as $scstudio_site_id ) {
		switch_to_blog( (int) $scstudio_site_id );
		$scstudio_settings = get_option( 'scstudio_settings', array() );

		if ( is_array( $scstudio_settings ) && ! empty( $scstudio_settings['delete_data_on_uninstall'] ) ) {
			$scstudio_drop_table = true;

			// The network's own settings belong to the network, so only its main site
			// decides about those.
			$scstudio_drop_shared = $scstudio_drop_shared || is_main_site( (int) $scstudio_site_id );
		}

		scstudio_uninstall_site();
		restore_current_blog();
	}

	if ( $scstudio_drop_table ) {
		scstudio_uninstall_table();
	}

	if ( $scstudio_drop_shared ) {
		scstudio_uninstall_shared();
	}
} else {
	$scstudio_settings = get_option( 'scstudio_settings', array() );

	scstudio_uninstall_site();

	if ( is_array( $scstudio_settings ) && ! empty( $scstudio_settings['delete_data_on_uninstall'] ) ) {
		scstudio_uninstall_table();
		scstudio_uninstall_shared();
	}
}
