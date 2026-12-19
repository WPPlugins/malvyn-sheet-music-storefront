<?php
/**
 * Plugin Name:       Malvyn Sheet Music Storefront
 * Plugin URI:        https://malvyn.ai/sell-ai-sheet-music
 * Description:       Sell AI sheet music on your own WordPress site. Visitors upload a song recording, pay you through your own Stripe account, and receive a lead sheet (PDF), MusicXML and MIDI made by our studio notation engine against your prepaid sheet-music shelf credits. Failed jobs refund your credits in full.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Malvyn
 * Author URI:        https://malvyn.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       malvyn-sheet-music-storefront
 * Domain Path:       /languages
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MSSM_VERSION', '1.0.0' );
define( 'MSSM_PLUGIN_FILE', __FILE__ );
define( 'MSSM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MSSM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MSSM_OPTION_KEY', 'mssm_options' );
define( 'MSSM_DEFAULT_API_BASE', 'https://store.malvyn.ai/api/v1' );
define( 'MSSM_CRON_HOOK', 'mssm_poll_jobs' );
define( 'MSSM_CRON_SCHEDULE', 'mssm_every_two_minutes' );

/**
 * Product caps for one sheet music job (contract v1.1 addendum):
 * the flat per-song rate covers a recording of up to 6 minutes and
 * 10 MB, and lyrics are capped at 10,000 characters. The service
 * probes the recording before reserving any credits and refuses
 * over-max input with 422 codes (audio_too_long / audio_too_large
 * / audio_unreadable) — a refusal creates no job and charges
 * nothing.
 */
define( 'MSSM_MAX_DURATION_S', 360 );
define( 'MSSM_MAX_BYTES', 10 * 1024 * 1024 );
define( 'MSSM_MAX_LYRICS_CHARS', 10000 );

/**
 * This plugin's shelf key. Every Sell shelf carries its own
 * separate balance ("pot") with its own $40 first load; the store
 * keys each pot by shelf. This is the shelf this plugin stocks and
 * sells from — see Mssm_Stock, the plugin's single balance
 * integration point.
 */
define( 'MSSM_SHELF_KEY', 'sheetmusic' );

require_once MSSM_PLUGIN_DIR . 'includes/class-mssm-api.php';
require_once MSSM_PLUGIN_DIR . 'includes/class-mssm-stock.php';
require_once MSSM_PLUGIN_DIR . 'includes/class-mssm-pricing.php';
require_once MSSM_PLUGIN_DIR . 'includes/class-mssm-stripe.php';
require_once MSSM_PLUGIN_DIR . 'includes/class-mssm-admin.php';
require_once MSSM_PLUGIN_DIR . 'includes/class-mssm-jobs.php';
require_once MSSM_PLUGIN_DIR . 'includes/class-mssm-storefront.php';

/**
 * Add the two-minute cron schedule used for payment confirmation and
 * job polling.
 *
 * @param array $schedules Existing schedules.
 * @return array
 */
function mssm_add_cron_schedule( $schedules ) {
	if ( ! isset( $schedules[ MSSM_CRON_SCHEDULE ] ) ) {
		$schedules[ MSSM_CRON_SCHEDULE ] = array(
			'interval' => 120,
			'display'  => __( 'Every Two Minutes (Malvyn Sheet Music Storefront)', 'malvyn-sheet-music-storefront' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'mssm_add_cron_schedule' );

/**
 * Allow the deliverable file types through WordPress's upload
 * checks while this plugin is active: MusicXML scores and MIDI
 * files are two of the three files a finished job delivers into
 * the Media Library, and MusicXML is not in WordPress's default
 * allowed list. (Carried over from the Toolbox twin, where the rig
 * test proved this machinery is required.)
 *
 * @param array $mimes Allowed mime types, extension => mime.
 * @return array
 */
function mssm_upload_mimes( $mimes ) {
	if ( ! isset( $mimes['musicxml'] ) ) {
		$mimes['musicxml'] = 'application/vnd.recordare.musicxml+xml';
	}
	if ( ! isset( $mimes['mid'] ) ) {
		$mimes['mid'] = 'audio/midi';
	}
	if ( ! isset( $mimes['midi'] ) ) {
		$mimes['midi'] = 'audio/midi';
	}
	return $mimes;
}
add_filter( 'upload_mimes', 'mssm_upload_mimes' );

/**
 * Make the MusicXML check deterministic. WordPress sniffs the
 * uploaded file's real mime type and rejects the sideload when it
 * does not match the registered one — and a MusicXML score sniffs
 * as a generic XML type (application/xml / text/xml), never as the
 * registered MusicXML type, so without this the deliverable the
 * service produced would always be refused by the import. For
 * .musicxml file names the extension/type pair is asserted
 * directly; every other file passes through untouched.
 *
 * @param array  $data     Current ext/type verdict.
 * @param string $file     Path to the uploaded file.
 * @param string $filename The file's name.
 * @param array  $mimes    Allowed mime types.
 * @return array
 */
function mssm_check_filetype_and_ext( $data, $file, $filename, $mimes ) {
	if ( 'musicxml' === strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) ) ) {
		$data['ext']  = 'musicxml';
		$data['type'] = 'application/vnd.recordare.musicxml+xml';
	}
	return $data;
}
add_filter( 'wp_check_filetype_and_ext', 'mssm_check_filetype_and_ext', 10, 4 );

/**
 * Activation: seed default options and schedule the polling event.
 */
function mssm_activate() {
	if ( false === get_option( MSSM_OPTION_KEY ) ) {
		add_option( MSSM_OPTION_KEY, Mssm_Admin::default_options() );
	}
	// Make sure the custom post type exists before any flush.
	Mssm_Jobs::register_post_type();
	flush_rewrite_rules();
	if ( ! wp_next_scheduled( MSSM_CRON_HOOK ) ) {
		wp_schedule_event( time(), MSSM_CRON_SCHEDULE, MSSM_CRON_HOOK );
	}
}
register_activation_hook( __FILE__, 'mssm_activate' );

/**
 * Deactivation: stop the polling event. Options, sales records and
 * imported media are kept (uninstall.php handles full cleanup).
 */
function mssm_deactivate() {
	$timestamp = wp_next_scheduled( MSSM_CRON_HOOK );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, MSSM_CRON_HOOK );
	}
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'mssm_deactivate' );

/**
 * Wire up the plugin's components.
 */
function mssm_init() {
	Mssm_Jobs::init();
	Mssm_Storefront::init();
	if ( is_admin() ) {
		Mssm_Admin::init();
	}
}
add_action( 'plugins_loaded', 'mssm_init' );
