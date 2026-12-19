<?php
/**
 * Visitor job lifecycle for Malvyn Sheet Music Storefront.
 *
 * A sale moves through two confirmations, in this order, always:
 *  1. The visitor pays the OWNER through Stripe Checkout. A local
 *     record is created first (status `awaiting_payment`) holding
 *     the song request — the uploaded recording's public URL plus
 *     the optional title / words-by / lyrics pass-through fields —
 *     and an unguessable tracking token.
 *  2. Payment is verified SERVER-SIDE by reading the Checkout
 *     session back from Stripe — the browser's return to the
 *     success URL is never trusted on its own. Only a `paid`
 *     session submits the song to the Malvyn service, drawing on
 *     the owner's sheet-music shelf stock.
 *
 * WP-Cron (every two minutes) sweeps records still awaiting
 * payment (visitors who closed the tab after paying), retries paid
 * records whose submission failed, polls submitted jobs, and
 * imports the THREE finished files (lead sheet PDF, MusicXML,
 * MIDI — in that order) into the owner's Media Library.
 *
 * Pre-charge refusals: the service probes the recording before
 * reserving credits. Over 360 seconds, over 10 MB, or unreadable
 * audio is refused with a 422 code — no job is created and nothing
 * is charged; the codes map to plain visitor messages below.
 *
 * Refunds, honestly split: a failed job refunds the OWNER's shelf
 * credits in full, automatically, on the service side. The
 * visitor's money sits in the owner's Stripe account, so the
 * record is flagged "visitor paid — refund due from owner" in the
 * Sales list; refunding the visitor is the owner's to do.
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Visitor job records, payment confirmation, polling, sales list.
 */
class Mssm_Jobs {

	const POST_TYPE = 'mssm_job';

	/**
	 * Maximum times a paid-but-unsubmitted record is retried before
	 * it is left flagged for the owner.
	 */
	const MAX_SUBMIT_ATTEMPTS = 50;

	/**
	 * Deliverable kinds, in the contract's order, with the file
	 * extension and display label each one imports under.
	 *
	 * @return array kind => array( ext, suffix, label )
	 */
	public static function file_kinds() {
		return array(
			'lead_sheet_pdf' => array(
				'ext'    => 'pdf',
				'suffix' => '-lead-sheet',
				'label'  => __( 'Lead sheet (PDF)', 'malvyn-sheet-music-storefront' ),
			),
			'musicxml'       => array(
				'ext'    => 'musicxml',
				'suffix' => '',
				'label'  => __( 'MusicXML', 'malvyn-sheet-music-storefront' ),
			),
			'midi'           => array(
				'ext'    => 'mid',
				'suffix' => '-transcription',
				'label'  => __( 'MIDI', 'malvyn-sheet-music-storefront' ),
			),
		);
	}

	/**
	 * Plain visitor messages for the service's pre-charge refusal
	 * codes (contract v1.1: a 422 refusal creates no job and
	 * charges nothing). Mirrors the Toolbox twin's wording.
	 *
	 * The media_* codes are the contract v1.3 upload refusals:
	 * the same facts, refused at POST /media — before payment —
	 * instead of at job submission. They map to the same plain
	 * messages, plus media_wrong_type, which only an upload can
	 * produce.
	 *
	 * @param string $service_code audio_*|media_* refusal code.
	 * @return string Message, or '' for an unrecognised code.
	 */
	public static function refusal_message( $service_code ) {
		$messages = array(
			'audio_too_long'   => __( 'That recording runs over 6 minutes. One job covers up to 6 minutes per song — trim it or split it, and no charge was made.', 'malvyn-sheet-music-storefront' ),
			'audio_too_large'  => __( 'That recording is over 10 MB. Please use a smaller file (an MP3 export is ideal), and no charge was made.', 'malvyn-sheet-music-storefront' ),
			'audio_unreadable' => __( 'The service could not read that recording. Please check the file plays and is a music recording (MP3 or WAV), and no charge was made.', 'malvyn-sheet-music-storefront' ),
			'media_too_long'   => __( 'That recording runs over 6 minutes. One job covers up to 6 minutes per song — trim it or split it, and no charge was made.', 'malvyn-sheet-music-storefront' ),
			'media_too_large'  => __( 'That recording is over 10 MB. Please use a smaller file (an MP3 export is ideal), and no charge was made.', 'malvyn-sheet-music-storefront' ),
			'media_unreadable' => __( 'The service could not read that recording. Please check the file plays and is a music recording (MP3 or WAV), and no charge was made.', 'malvyn-sheet-music-storefront' ),
			'media_wrong_type' => __( 'That file is not an audio recording. Please choose an MP3 or WAV recording of your song, and no charge was made.', 'malvyn-sheet-music-storefront' ),
		);
		return isset( $messages[ $service_code ] ) ? $messages[ $service_code ] : '';
	}

	/**
	 * The POST /jobs body for a record: service "sheetmusic", the
	 * recording (its media id when the storefront forwarded the
	 * upload under contract v1.3, otherwise its public URL), and
	 * the optional pass-through fields (title / words_by / lyrics,
	 * lyrics capped at the contract's 10,000 characters). Empty
	 * pass-through fields are omitted. The media-id form and the
	 * URL form are never mixed.
	 *
	 * @param WP_Post $post Sale record.
	 * @return array
	 */
	public static function job_body( $post ) {
		$media_id = (string) get_post_meta( $post->ID, '_mssm_audio_media_id', true );
		if ( '' !== $media_id ) {
			$body = array(
				'service'        => 'sheetmusic',
				'audio_media_id' => $media_id,
			);
		} else {
			$body = array(
				'service'   => 'sheetmusic',
				'audio_url' => (string) get_post_meta( $post->ID, '_mssm_audio_url', true ),
			);
		}
		$title = (string) get_post_meta( $post->ID, '_mssm_song_title', true );
		if ( '' !== $title ) {
			$body['title'] = $title;
		}
		$words_by = (string) get_post_meta( $post->ID, '_mssm_words_by', true );
		if ( '' !== $words_by ) {
			$body['words_by'] = $words_by;
		}
		$lyrics = (string) get_post_meta( $post->ID, '_mssm_lyrics', true );
		if ( '' !== $lyrics ) {
			if ( function_exists( 'mb_strlen' ) && mb_strlen( $lyrics ) > MSSM_MAX_LYRICS_CHARS ) {
				$lyrics = mb_substr( $lyrics, 0, MSSM_MAX_LYRICS_CHARS );
			} elseif ( strlen( $lyrics ) > MSSM_MAX_LYRICS_CHARS ) {
				$lyrics = substr( $lyrics, 0, MSSM_MAX_LYRICS_CHARS );
			}
			$body['lyrics'] = $lyrics;
		}
		return $body;
	}

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_sales_menu' ), 11 );
		add_action( MSSM_CRON_HOOK, array( __CLASS__, 'run_cron' ) );
	}

	/**
	 * The private sales-record post type. Not public, no rewrite,
	 * no own UI — the Sales list under the plugin menu renders it.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Malvyn Sheet Music Storefront Sales', 'malvyn-sheet-music-storefront' ),
					'singular_name' => __( 'Malvyn Sheet Music Storefront Sale', 'malvyn-sheet-music-storefront' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_menu'        => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'supports'            => array( 'title' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Sales submenu under the plugin's top-level menu.
	 */
	public static function register_sales_menu() {
		add_submenu_page(
			'malvyn-sheet-music-storefront',
			__( 'Sales — Malvyn Sheet Music Storefront', 'malvyn-sheet-music-storefront' ),
			__( 'Sales', 'malvyn-sheet-music-storefront' ),
			'manage_options',
			'malvyn-sheet-music-storefront-sales',
			array( __CLASS__, 'render_sales_page' )
		);
	}

	// -----------------------------------------------------------------
	// Records
	// -----------------------------------------------------------------

	/**
	 * Create the local record for a visitor purchase BEFORE the
	 * Stripe Checkout session exists. The generation request rides
	 * on the record; nothing is submitted to the service until the
	 * payment is confirmed.
	 *
	 * @param array $data Validated storefront input: service, tier,
	 *                    prompt, duration_s, aspect_ratio,
	 *                    source_url, audio_url, source_file,
	 *                    audio_file, return_url.
	 * @return int|WP_Error Post id, or WP_Error.
	 */
	public static function create_pending_record( array $data ) {
		$title = isset( $data['song_title'] ) && '' !== (string) $data['song_title']
			? (string) $data['song_title']
			: __( 'Sheet music for one song', 'malvyn-sheet-music-storefront' );

		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_author' => 0,
				'post_title'  => wp_trim_words( $title, 12, '…' ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$token = wp_generate_password( 40, false );
		update_post_meta( $post_id, '_mssm_token', $token );
		update_post_meta( $post_id, '_mssm_status', 'awaiting_payment' );
		update_post_meta( $post_id, '_mssm_service', 'sheetmusic' );
		update_post_meta( $post_id, '_mssm_audio_url', isset( $data['audio_url'] ) ? (string) $data['audio_url'] : '' );
		update_post_meta( $post_id, '_mssm_audio_file', isset( $data['audio_file'] ) ? (string) $data['audio_file'] : '' );
		// Contract v1.3: the storefront forwarded the recording to
		// the service BEFORE payment; the returned media id rides
		// on the record and submission uses it instead of the URL.
		update_post_meta( $post_id, '_mssm_audio_media_id', isset( $data['audio_media_id'] ) ? (string) $data['audio_media_id'] : '' );
		update_post_meta( $post_id, '_mssm_song_title', isset( $data['song_title'] ) ? (string) $data['song_title'] : '' );
		update_post_meta( $post_id, '_mssm_words_by', isset( $data['words_by'] ) ? (string) $data['words_by'] : '' );
		// The lyrics text is kept on the record because submission
		// happens after payment (and may be retried by cron); it is
		// sent to the service with the job, capped at 10,000 chars
		// in job_body().
		update_post_meta( $post_id, '_mssm_lyrics', isset( $data['lyrics'] ) ? (string) $data['lyrics'] : '' );
		update_post_meta( $post_id, '_mssm_has_lyrics', ! empty( $data['lyrics'] ) ? 1 : 0 );
		update_post_meta( $post_id, '_mssm_return_url', isset( $data['return_url'] ) ? (string) $data['return_url'] : '' );
		update_post_meta( $post_id, '_mssm_retail_minor', Mssm_Pricing::retail_minor() );
		update_post_meta( $post_id, '_mssm_currency', Mssm_Pricing::currency() );
		update_post_meta( $post_id, '_mssm_paid', 0 );
		update_post_meta( $post_id, '_mssm_credits_charged', 0 );
		update_post_meta( $post_id, '_mssm_credits_refunded', 0 );
		update_post_meta( $post_id, '_mssm_refund_due_minor', 0 );
		update_post_meta( $post_id, '_mssm_files', array() );
		update_post_meta( $post_id, '_mssm_result_files', '' );
		update_post_meta( $post_id, '_mssm_import_attempts', 0 );
		update_post_meta( $post_id, '_mssm_submit_attempts', 0 );
		update_post_meta( $post_id, '_mssm_error', '' );
		return $post_id;
	}

	/**
	 * Find a record by its visitor tracking token.
	 *
	 * @param string $token Token from the visitor's status link.
	 * @return WP_Post|null
	 */
	public static function find_by_token( $token ) {
		$token = trim( (string) $token );
		if ( '' === $token ) {
			return null;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'meta_query'     => array(
					array(
						'key'   => '_mssm_token',
						'value' => $token,
					),
				),
				'no_found_rows'  => true,
			)
		);
		return $query->posts ? $query->posts[0] : null;
	}

	/**
	 * The visitor's private status link: the storefront page they
	 * bought from, carrying only the unguessable token.
	 *
	 * @param WP_Post $post Job record.
	 * @return string
	 */
	public static function track_url( $post ) {
		$base = (string) get_post_meta( $post->ID, '_mssm_return_url', true );
		if ( '' === $base ) {
			$base = home_url( '/' );
		}
		return add_query_arg( 'mssm_track', (string) get_post_meta( $post->ID, '_mssm_token', true ), $base );
	}

	/**
	 * Visitor-facing payload for one record (status page + AJAX).
	 *
	 * @param WP_Post $post Job record.
	 * @return array
	 */
	public static function job_payload( $post ) {
		$imported = get_post_meta( $post->ID, '_mssm_files', true );
		if ( ! is_array( $imported ) ) {
			$imported = array();
		}
		$files = array();
		foreach ( self::file_kinds() as $kind => $info ) {
			$attachment_id   = isset( $imported[ $kind ] ) ? (int) $imported[ $kind ] : 0;
			$files[]         = array(
				'kind'          => $kind,
				'label'         => $info['label'],
				'attachment_id' => $attachment_id,
				'url'           => $attachment_id ? (string) wp_get_attachment_url( $attachment_id ) : '',
			);
		}
		$status = (string) get_post_meta( $post->ID, '_mssm_status', true );
		return array(
			'local_id'   => $post->ID,
			'title'      => $post->post_title,
			'service'    => 'sheetmusic',
			'status'     => $status,
			'paid'       => 1 === (int) get_post_meta( $post->ID, '_mssm_paid', true ),
			'files'      => $files,
			'error'      => (string) get_post_meta( $post->ID, '_mssm_error', true ),
			// First deliverable's URL, for callers that want one link.
			'media_url'  => isset( $files[0]['url'] ) ? $files[0]['url'] : '',
			'track_url'  => self::track_url( $post ),
			'date'       => get_the_date( '', $post ),
		);
	}

	/**
	 * Human label for an internal status, visitor wording.
	 *
	 * @param string $status Internal status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'awaiting_payment'  => __( 'Waiting for payment', 'malvyn-sheet-music-storefront' ),
			'paid_unsubmitted'  => __( 'Payment received — preparing your sheet music', 'malvyn-sheet-music-storefront' ),
			'submitting'        => __( 'Payment received — preparing your sheet music', 'malvyn-sheet-music-storefront' ),
			'queued'            => __( 'Queued', 'malvyn-sheet-music-storefront' ),
			'running'           => __( 'Transcribing…', 'malvyn-sheet-music-storefront' ),
			'completed'         => __( 'Finishing…', 'malvyn-sheet-music-storefront' ),
			'imported'          => __( 'Ready', 'malvyn-sheet-music-storefront' ),
			'failed'            => __( 'Failed', 'malvyn-sheet-music-storefront' ),
			'import_failed'     => __( 'Import failed', 'malvyn-sheet-music-storefront' ),
			'expired'           => __( 'Payment not completed', 'malvyn-sheet-music-storefront' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	// -----------------------------------------------------------------
	// Payment confirmation + generation submission
	// -----------------------------------------------------------------

	/**
	 * Verify the record's Stripe payment server-side and, when (and
	 * only when) Stripe says the session is paid, submit the
	 * generation to the Malvyn service. Safe to call repeatedly:
	 * records that already moved past payment return as-is.
	 *
	 * @param WP_Post $post Job record.
	 * @return array Visitor payload, with an 'error' key added when
	 *               the payment could not be checked.
	 */
	public static function confirm_and_submit( $post ) {
		$status = (string) get_post_meta( $post->ID, '_mssm_status', true );
		if ( 'awaiting_payment' !== $status ) {
			return self::job_payload( $post );
		}

		$session_id = (string) get_post_meta( $post->ID, '_mssm_stripe_session', true );
		if ( '' === $session_id ) {
			$payload          = self::job_payload( $post );
			$payload['error'] = __( 'This purchase has no payment session yet.', 'malvyn-sheet-music-storefront' );
			return $payload;
		}

		$session = Mssm_Stripe::retrieve_session( $session_id );
		if ( is_wp_error( $session ) ) {
			$payload          = self::job_payload( $post );
			$payload['error'] = $session->get_error_message();
			return $payload;
		}

		$session_state = isset( $session['status'] ) ? (string) $session['status'] : '';
		if ( 'expired' === $session_state ) {
			update_post_meta( $post->ID, '_mssm_status', 'expired' );
			self::release_media( $post );
			self::cleanup_uploads( $post );
			return self::job_payload( $post );
		}

		if ( ! isset( $session['payment_status'] ) || 'paid' !== $session['payment_status'] ) {
			// Not paid (yet). Nothing is submitted; the cron sweep
			// will look again, and an unpaid session simply expires.
			return self::job_payload( $post );
		}

		// Paid. Record the money facts from Stripe's own response —
		// the amount actually paid, not what the browser claimed.
		update_post_meta( $post->ID, '_mssm_paid', 1 );
		if ( isset( $session['payment_intent'] ) && $session['payment_intent'] ) {
			update_post_meta( $post->ID, '_mssm_payment_intent', sanitize_text_field( (string) $session['payment_intent'] ) );
		}
		if ( isset( $session['amount_total'] ) ) {
			update_post_meta( $post->ID, '_mssm_retail_minor', (int) $session['amount_total'] );
		}
		if ( isset( $session['currency'] ) && $session['currency'] ) {
			update_post_meta( $post->ID, '_mssm_currency', strtoupper( sanitize_text_field( (string) $session['currency'] ) ) );
		}

		self::submit_generation( $post );
		return self::job_payload( $post );
	}

	/**
	 * Submit the record's generation request to the Malvyn service.
	 * Callers: confirm_and_submit() right after payment, and the
	 * cron retry sweep for records whose first attempt failed.
	 *
	 * @param WP_Post $post Job record (payment already verified).
	 */
	protected static function submit_generation( $post ) {
		// Flip to 'submitting' before the API call so a concurrent
		// confirm (visitor return + cron sweep) cannot double-submit.
		update_post_meta( $post->ID, '_mssm_status', 'submitting' );
		update_post_meta( $post->ID, '_mssm_submit_started', time() );
		$attempts = (int) get_post_meta( $post->ID, '_mssm_submit_attempts', true ) + 1;
		update_post_meta( $post->ID, '_mssm_submit_attempts', $attempts );

		$body = self::job_body( $post );

		$result = Mssm_API::submit_job( $body );

		if ( is_wp_error( $result ) ) {
			// A record that already carries a job id HAS a job on
			// the service: this call was a duplicate submit (the
			// visitor-return and cron-sweep confirms are only
			// partly guarded, so two submits can race). The
			// service rightly refuses the already-bound media —
			// and that refusal must never overwrite the success
			// state. Hand the record to the poller instead, which
			// tracks the real job through to delivery.
			if ( '' !== (string) get_post_meta( $post->ID, '_mssm_job_id', true ) ) {
				update_post_meta( $post->ID, '_mssm_status', 'running' );
				update_post_meta( $post->ID, '_mssm_error', '' );
				update_post_meta( $post->ID, '_mssm_refund_due_minor', 0 );
				return;
			}
			// The visitor has paid but no job is running and no
			// credits were charged. Flag it for the owner (their
			// refund to give) and let cron retry — the usual cause
			// is an empty shelf the owner can stock. A 422 refusal
			// (too long / too large / unreadable) carries the
			// service's code: store the plain visitor message for
			// it, so the tracking page speaks plainly.
			$message = $result->get_error_message();
			if ( 'mssm_invalid_request' === $result->get_error_code() ) {
				$data         = $result->get_error_data();
				$service_code = is_array( $data ) && isset( $data['service_error'] ) ? (string) $data['service_error'] : '';
				$plain        = self::refusal_message( $service_code );
				if ( '' !== $plain ) {
					$message = $plain;
				}
			}
			update_post_meta( $post->ID, '_mssm_status', 'paid_unsubmitted' );
			update_post_meta( $post->ID, '_mssm_error', $message );
			update_post_meta( $post->ID, '_mssm_refund_due_minor', (int) get_post_meta( $post->ID, '_mssm_retail_minor', true ) );
			return;
		}

		update_post_meta( $post->ID, '_mssm_job_id', isset( $result['job_id'] ) ? sanitize_text_field( (string) $result['job_id'] ) : '' );
		update_post_meta( $post->ID, '_mssm_credits_charged', isset( $result['credits_charged'] ) ? (int) $result['credits_charged'] : 0 );
		update_post_meta( $post->ID, '_mssm_status', isset( $result['status'] ) ? sanitize_key( (string) $result['status'] ) : 'queued' );
		update_post_meta( $post->ID, '_mssm_error', '' );
		update_post_meta( $post->ID, '_mssm_refund_due_minor', 0 );
		delete_transient( Mssm_Admin::ACCOUNT_TRANSIENT );
	}

	// -----------------------------------------------------------------
	// Cron: payment sweep, submit retries, job polling + import
	// -----------------------------------------------------------------

	/**
	 * WP-Cron entry point (every two minutes).
	 */
	public static function run_cron() {
		self::sweep_pending_payments();
		self::retry_unsubmitted();
		self::poll_pending_jobs();
	}

	/**
	 * Confirm payments for records whose visitors never came back
	 * to the success URL (tab closed after paying), and expire
	 * abandoned checkouts.
	 */
	protected static function sweep_pending_payments() {
		if ( ! Mssm_Stripe::is_connected() ) {
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'   => '_mssm_status',
						'value' => 'awaiting_payment',
					),
				),
				'no_found_rows'  => true,
			)
		);
		foreach ( $query->posts as $post ) {
			try {
				self::confirm_and_submit( $post );
			} catch ( Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'Malvyn Sheet Music Storefront: payment sweep failed for record %d: %s', $post->ID, $e->getMessage() ) );
			}
		}
		wp_reset_postdata();
	}

	/**
	 * Retry paid records whose generation submission failed (up to
	 * the attempt cap), and unstick records left in 'submitting' by
	 * a request that died mid-call. A record that already carries
	 * a job id is never resubmitted — it is handed to the poller.
	 */
	protected static function retry_unsubmitted() {
		if ( ! Mssm_API::is_connected() ) {
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'     => '_mssm_status',
						'value'   => array( 'paid_unsubmitted', 'submitting' ),
						'compare' => 'IN',
					),
				),
				'no_found_rows'  => true,
			)
		);
		foreach ( $query->posts as $post ) {
			// A record carrying a job id already has its job on
			// the service (a duplicate submit raced the real
			// one). Never resubmit it — the service refuses the
			// already-bound media, and that refusal is what
			// wedged such records in paid_unsubmitted. Hand it
			// to the poller instead: restore the status the
			// poller tracks, clear the stale error and refund
			// flag, and let this same cron run's poll finish
			// the sale.
			if ( '' !== (string) get_post_meta( $post->ID, '_mssm_job_id', true ) ) {
				update_post_meta( $post->ID, '_mssm_status', 'running' );
				update_post_meta( $post->ID, '_mssm_error', '' );
				update_post_meta( $post->ID, '_mssm_refund_due_minor', 0 );
				continue;
			}
			$status = (string) get_post_meta( $post->ID, '_mssm_status', true );
			if ( 'submitting' === $status ) {
				$started = (int) get_post_meta( $post->ID, '_mssm_submit_started', true );
				if ( $started && ( time() - $started ) < 600 ) {
					continue; // A submission may genuinely be in flight.
				}
			}
			if ( (int) get_post_meta( $post->ID, '_mssm_submit_attempts', true ) >= self::MAX_SUBMIT_ATTEMPTS ) {
				continue; // Left flagged for the owner.
			}
			try {
				self::submit_generation( $post );
			} catch ( Throwable $e ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'Malvyn Sheet Music Storefront: submit retry failed for record %d: %s', $post->ID, $e->getMessage() ) );
			}
		}
		wp_reset_postdata();
	}

	/**
	 * Poll every submitted job once against the service.
	 */
	public static function poll_pending_jobs() {
		if ( ! Mssm_API::is_connected() ) {
			return;
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'     => '_mssm_status',
						'value'   => array( 'queued', 'running', 'completed' ),
						'compare' => 'IN',
					),
				),
				'no_found_rows'  => true,
			)
		);
		foreach ( $query->posts as $post ) {
			try {
				self::poll_one_job( $post );
			} catch ( Throwable $e ) {
				// One job's failure must never abort the whole run.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( sprintf( 'Malvyn Sheet Music Storefront: poll failed for job %d: %s', $post->ID, $e->getMessage() ) );
			}
		}
		wp_reset_postdata();
	}

	/**
	 * Poll one job against the service and apply the result locally.
	 *
	 * @param WP_Post $post Job record.
	 */
	protected static function poll_one_job( $post ) {
		$job_id = (string) get_post_meta( $post->ID, '_mssm_job_id', true );
		if ( '' === $job_id ) {
			update_post_meta( $post->ID, '_mssm_status', 'failed' );
			update_post_meta( $post->ID, '_mssm_error', __( 'Missing service job reference.', 'malvyn-sheet-music-storefront' ) );
			self::flag_visitor_refund( $post );
			return;
		}

		$local_status = (string) get_post_meta( $post->ID, '_mssm_status', true );

		// Locally "completed" means the files are ready but the
		// Media Library import has not finished yet — retry the
		// import from the stored file list without asking the
		// service again.
		if ( 'completed' === $local_status ) {
			$files = json_decode( (string) get_post_meta( $post->ID, '_mssm_result_files', true ), true );
			if ( is_array( $files ) && $files ) {
				self::import_files( $post, $files );
			}
			return;
		}

		$remote = Mssm_API::get_job( $job_id );
		if ( is_wp_error( $remote ) ) {
			// Transient service problem: leave the job pending and
			// let the next cron run try again.
			return;
		}

		$status = isset( $remote['status'] ) ? sanitize_key( (string) $remote['status'] ) : $local_status;
		update_post_meta( $post->ID, '_mssm_credits_charged', isset( $remote['credits_charged'] ) ? (int) $remote['credits_charged'] : (int) get_post_meta( $post->ID, '_mssm_credits_charged', true ) );
		update_post_meta( $post->ID, '_mssm_credits_refunded', isset( $remote['credits_refunded'] ) ? (int) $remote['credits_refunded'] : 0 );

		if ( 'failed' === $status ) {
			update_post_meta( $post->ID, '_mssm_status', 'failed' );
			update_post_meta(
				$post->ID,
				'_mssm_error',
				isset( $remote['error'] ) && $remote['error'] ? sanitize_text_field( (string) $remote['error'] ) : __( 'The transcription failed.', 'malvyn-sheet-music-storefront' )
			);
			// The service has refunded the owner's credits in full.
			// The visitor's payment is the owner's money to return.
			self::flag_visitor_refund( $post );
			self::cleanup_uploads( $post );
			delete_transient( Mssm_Admin::ACCOUNT_TRANSIENT );
			return;
		}

		if ( 'completed' === $status ) {
			// Sheet-music jobs carry a `files` list (contract v1.1),
			// never a result_url: lead_sheet_pdf, musicxml, midi.
			$files = isset( $remote['files'] ) && is_array( $remote['files'] ) ? $remote['files'] : array();
			if ( ! $files ) {
				update_post_meta( $post->ID, '_mssm_status', 'failed' );
				update_post_meta( $post->ID, '_mssm_error', __( 'The transcription completed but no files were returned.', 'malvyn-sheet-music-storefront' ) );
				self::flag_visitor_refund( $post );
				return;
			}
			update_post_meta( $post->ID, '_mssm_result_files', wp_json_encode( $files ) );
			update_post_meta( $post->ID, '_mssm_status', 'completed' );
			self::import_files( $post, $files );
			return;
		}

		// queued / running — record progress and wait for the next run.
		update_post_meta( $post->ID, '_mssm_status', $status );
	}

	/**
	 * Flag a paid record whose visitor is owed their money back by
	 * the owner: the generation failed (credits already refunded to
	 * the owner by the service) or could not be started at all.
	 *
	 * @param WP_Post $post Job record.
	 */
	protected static function flag_visitor_refund( $post ) {
		if ( 1 === (int) get_post_meta( $post->ID, '_mssm_paid', true ) ) {
			update_post_meta( $post->ID, '_mssm_refund_due_minor', (int) get_post_meta( $post->ID, '_mssm_retail_minor', true ) );
		}
	}

	/**
	 * Release a record's forwarded media on the service
	 * (DELETE /media, contract v1.3).
	 *
	 * THE RELEASE RULE: media is released ONLY when a sale is
	 * abandoned before payment completes — the checkout session
	 * could not be created, or the session expired unpaid (the
	 * confirm path above, which the cron sweep also runs). Media
	 * is NEVER released for a paid sale: not when submission fails
	 * (paid_unsubmitted retries resubmit the SAME media id), not
	 * when retries reach the attempt cap (the record stays flagged
	 * for the owner, the media id stays on it), and not at a job's
	 * terminal state (bound media is deleted by the service under
	 * its own retention rule). The paid check below is the guard:
	 * a paid record's media is never touched here. Release is
	 * best-effort — a failed DELETE leaves the media to its
	 * 24-hour expiry on the service, and the id stays on the
	 * record in that case.
	 *
	 * @param WP_Post $post Job record.
	 */
	public static function release_media( $post ) {
		if ( 1 === (int) get_post_meta( $post->ID, '_mssm_paid', true ) ) {
			return;
		}
		$media_id = (string) get_post_meta( $post->ID, '_mssm_audio_media_id', true );
		if ( '' === $media_id ) {
			return;
		}
		$result = Mssm_API::delete_media( $media_id );
		if ( ! is_wp_error( $result ) ) {
			update_post_meta( $post->ID, '_mssm_audio_media_id', '' );
		}
	}

	/**
	 * Delete a record's uploaded visitor recording (it lives
	 * under uploads/mssm-pending/). Called when a record reaches a
	 * terminal state — the service has finished with them by then.
	 *
	 * @param WP_Post $post Job record.
	 */
	public static function cleanup_uploads( $post ) {
		foreach ( array( '_mssm_audio_file' ) as $key ) {
			$path = (string) get_post_meta( $post->ID, $key, true );
			if ( '' !== $path && file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $path );
			}
			if ( '' !== $path ) {
				update_post_meta( $post->ID, $key, '' );
			}
		}
	}

	/**
	 * Download a finished clip and sideload it into the Media
	 * Library. Bounded retries: after five failed attempts the job
	 * is marked import_failed so it stops consuming cron runs.
	 *
	 * @param WP_Post $post       Job record.
	 * @param string  $result_url Download URL from the service.
	 */
	protected static function import_files( $post, $files ) {
		$imported = get_post_meta( $post->ID, '_mssm_files', true );
		if ( ! is_array( $imported ) ) {
			$imported = array();
		}
		$kinds = self::file_kinds();

		$remote_by_kind = array();
		foreach ( $files as $file ) {
			if ( isset( $file['kind'], $file['url'] ) && isset( $kinds[ $file['kind'] ] ) ) {
				$remote_by_kind[ $file['kind'] ] = (string) $file['url'];
			}
		}
		// Import in the contract's list order (PDF, MusicXML, MIDI),
		// regardless of the order the payload happened to use.
		$ordered = array();
		foreach ( $kinds as $kind => $info ) {
			if ( isset( $remote_by_kind[ $kind ] ) ) {
				$ordered[ $kind ] = $remote_by_kind[ $kind ];
			}
		}
		$missing = array_diff_key( $ordered, $imported );
		if ( ! $missing ) {
			update_post_meta( $post->ID, '_mssm_status', 'imported' );
			update_post_meta( $post->ID, '_mssm_error', '' );
			self::cleanup_uploads( $post );
			return;
		}

		$attempts = (int) get_post_meta( $post->ID, '_mssm_import_attempts', true );
		if ( $attempts >= 5 ) {
			update_post_meta( $post->ID, '_mssm_status', 'import_failed' );
			update_post_meta( $post->ID, '_mssm_error', __( 'The finished files could not be imported into the Media Library after several attempts.', 'malvyn-sheet-music-storefront' ) );
			return;
		}
		update_post_meta( $post->ID, '_mssm_import_attempts', $attempts + 1 );

		// wp_tempnam() and media_handle_sideload() live in wp-admin
		// includes, which WP-Cron never loads — require them up
		// front, before anything uses them.
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$song_title = (string) get_post_meta( $post->ID, '_mssm_song_title', true );
		$base       = '' !== $song_title
			? sanitize_file_name( strtolower( $song_title ) )
			: 'malvyn-sheet-music-' . $post->ID;

		foreach ( $missing as $kind => $url ) {
			$info = $kinds[ $kind ];
			$name = $base . $info['suffix'] . '.' . $info['ext'];

			$response = wp_remote_get(
				$url,
				array(
					'timeout'  => 120,
					'stream'   => true,
					'filename' => wp_tempnam( $url ),
				)
			);
			if ( is_wp_error( $response ) ) {
				/* translators: %s: download error message from WordPress. */
				self::record_import_error( $post, sprintf( __( 'Download failed: %s', 'malvyn-sheet-music-storefront' ), $response->get_error_message() ) );
				continue; // The remaining kinds still get their attempt.
			}
			$tmp = isset( $response['filename'] ) ? $response['filename'] : '';
			if ( ! $tmp || ! file_exists( $tmp ) ) {
				self::record_import_error( $post, __( 'A downloaded file could not be found on disk.', 'malvyn-sheet-music-storefront' ) );
				continue;
			}

			$file = array(
				'name'     => sanitize_file_name( $name ),
				'tmp_name' => $tmp,
			);

			$attachment_id = media_handle_sideload( $file, $post->ID, $post->post_title . ' — ' . $info['label'] );
			if ( is_wp_error( $attachment_id ) ) {
				if ( file_exists( $tmp ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					unlink( $tmp );
				}
				/* translators: %s: import error message from WordPress. */
				self::record_import_error( $post, sprintf( __( 'Media Library import failed: %s', 'malvyn-sheet-music-storefront' ), $attachment_id->get_error_message() ) );
				continue;
			}

			$imported[ $kind ] = (int) $attachment_id;
			update_post_meta( $post->ID, '_mssm_files', $imported );
		}

		if ( ! array_diff_key( $ordered, $imported ) ) {
			update_post_meta( $post->ID, '_mssm_status', 'imported' );
			update_post_meta( $post->ID, '_mssm_error', '' );
			self::cleanup_uploads( $post );
		}
	}

	/**
	 * Record why an import attempt failed — in the record, so the
	 * failure is diagnosable from the Sales list, and in the PHP
	 * error log.
	 *
	 * @param WP_Post $post    Job record.
	 * @param string  $message Failure reason.
	 */
	protected static function record_import_error( $post, $message ) {
		update_post_meta( $post->ID, '_mssm_error', $message );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( sprintf( 'Malvyn Sheet Music Storefront: import failed for job %d: %s', $post->ID, $message ) );
	}

	// -----------------------------------------------------------------
	// Admin sales list
	// -----------------------------------------------------------------

	/**
	 * The Sales list: every visitor purchase with what the visitor
	 * paid, what it cost in shelf credits, the job status, links to
	 * the three delivered files, and the refund-due flag where the
	 * owner owes a visitor their money back.
	 */
	public static function render_sales_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'malvyn-sheet-music-storefront' ) );
		}
		$query = new WP_Query(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		?>
		<div class="wrap mssm-sales-page">
			<h1><?php esc_html_e( 'Malvyn Sheet Music Storefront — Sales', 'malvyn-sheet-music-storefront' ); ?></h1>
			<p><?php esc_html_e( 'Every visitor purchase. "Credits back" is the service refunding YOUR shelf credits when a transcription fails — automatic and in full. A "Refund due" flag means the visitor paid and is owed their money back by you: refund them from your Stripe dashboard (the payment link is in the row).', 'malvyn-sheet-music-storefront' ); ?></p>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Song', 'malvyn-sheet-music-storefront' ); ?></th>
						<th><?php esc_html_e( 'Visitor paid', 'malvyn-sheet-music-storefront' ); ?></th>
						<th><?php esc_html_e( 'Credits charged', 'malvyn-sheet-music-storefront' ); ?></th>
						<th><?php esc_html_e( 'Credits back', 'malvyn-sheet-music-storefront' ); ?></th>
						<th><?php esc_html_e( 'Files', 'malvyn-sheet-music-storefront' ); ?></th>
						<th><?php esc_html_e( 'Status', 'malvyn-sheet-music-storefront' ); ?></th>
						<th><?php esc_html_e( 'Flags', 'malvyn-sheet-music-storefront' ); ?></th>
						<th><?php esc_html_e( 'Date', 'malvyn-sheet-music-storefront' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $query->have_posts() ) : ?>
					<tr><td colspan="8"><?php esc_html_e( 'No sales yet.', 'malvyn-sheet-music-storefront' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $query->posts as $post ) :
					$payload     = self::job_payload( $post );
					$status      = $payload['status'];
					$paid        = $payload['paid'];
					$retail      = (int) get_post_meta( $post->ID, '_mssm_retail_minor', true );
					$currency    = (string) get_post_meta( $post->ID, '_mssm_currency', true );
					$refund_due  = (int) get_post_meta( $post->ID, '_mssm_refund_due_minor', true );
					$intent      = (string) get_post_meta( $post->ID, '_mssm_payment_intent', true );
					$error       = (string) get_post_meta( $post->ID, '_mssm_error', true );
					?>
					<tr>
						<td>
							<strong><?php echo esc_html( $post->post_title ); ?></strong><br />
							<?php esc_html_e( 'Sheet Music', 'malvyn-sheet-music-storefront' ); ?>
							<br /><a href="<?php echo esc_url( self::track_url( $post ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Visitor status link', 'malvyn-sheet-music-storefront' ); ?></a>
						</td>
						<td>
							<?php
							if ( $paid ) {
								echo esc_html( Mssm_Pricing::format_money( Mssm_Pricing::from_minor_units( $retail, $currency ), $currency ) );
								if ( $intent ) {
									printf(
										'<br /><a href="%s" target="_blank" rel="noopener">%s</a>',
										esc_url( Mssm_Stripe::dashboard_payment_url( $intent ) ),
										esc_html__( 'View in Stripe', 'malvyn-sheet-music-storefront' )
									);
								}
							} else {
								esc_html_e( 'Not paid', 'malvyn-sheet-music-storefront' );
							}
							?>
						</td>
						<td><?php echo esc_html( (string) (int) get_post_meta( $post->ID, '_mssm_credits_charged', true ) ); ?></td>
						<td><?php echo esc_html( (string) (int) get_post_meta( $post->ID, '_mssm_credits_refunded', true ) ); ?></td>
						<td>
							<?php
							$links = array();
							foreach ( $payload['files'] as $file ) {
								if ( $file['url'] ) {
									$links[] = '<a href="' . esc_url( $file['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $file['label'] ) . '</a>';
								}
							}
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links are escaped above.
							echo $links ? implode( '<br />', $links ) : '—';
							?>
						</td>
						<td><?php echo esc_html( self::status_label( $status ) ); ?></td>
						<td>
							<?php if ( $refund_due > 0 && $paid ) : ?>
								<strong class="mssm-refund-due">
									<?php
									printf(
										/* translators: %s: formatted refund amount. */
										esc_html__( 'Visitor paid — refund due from you: %s', 'malvyn-sheet-music-storefront' ),
										esc_html( Mssm_Pricing::format_money( Mssm_Pricing::from_minor_units( $refund_due, $currency ), $currency ) )
									);
									?>
								</strong>
							<?php endif; ?>
							<?php if ( $error ) : ?>
								<br /><span class="mssm-job-error"><?php echo esc_html( $error ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( get_the_date( '', $post ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		wp_reset_postdata();
	}
}
