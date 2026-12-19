<?php
/**
 * Malvyn Sheet Music Storefront — uninstall cleanup.
 *
 * Removes the plugin's options, cached account transient, throttle
 * transients, scheduled polling event, and all local sales records
 * (including any leftover visitor upload files referenced by those
 * records). Media Library files imported from finished jobs are
 * the site owner's property and are deliberately NOT deleted.
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Options and transients.
delete_option( 'mssm_options' );
delete_transient( 'mssm_account_cache' );

// Scheduled polling event.
$mssm_timestamp = wp_next_scheduled( 'mssm_poll_jobs' );
if ( $mssm_timestamp ) {
	wp_unschedule_event( $mssm_timestamp, 'mssm_poll_jobs' );
}
wp_clear_scheduled_hook( 'mssm_poll_jobs' );

// Sales records (posts + their meta). Leftover pending uploads are
// removed with their records; imported Media Library attachments
// are left untouched on purpose.
$mssm_records = get_posts(
	array(
		'post_type'      => 'mssm_job',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);
foreach ( $mssm_records as $mssm_record_id ) {
	foreach ( array( '_mssm_audio_file' ) as $mssm_file_key ) {
		$mssm_path = (string) get_post_meta( (int) $mssm_record_id, $mssm_file_key, true );
		if ( '' !== $mssm_path && file_exists( $mssm_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			unlink( $mssm_path );
		}
	}
	wp_delete_post( (int) $mssm_record_id, true );
}
