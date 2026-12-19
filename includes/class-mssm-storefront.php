<?php
/**
 * Visitor storefront for Malvyn Sheet Music Storefront.
 *
 * One renderer serves both the [malvyn_sell_ai_sheet_music]
 * shortcode and the Gutenberg block. The storefront is PUBLIC —
 * no login: a visitor uploads a song recording (MP3/WAV), adds
 * optional title / words-by / lyrics fields, sees the OWNER's
 * per-song retail price, and pays the owner through a Stripe
 * Checkout session created with the owner's keys. The song is
 * submitted to the Malvyn service only after the payment is
 * confirmed server-side (see Mssm_Jobs::confirm_and_submit()).
 *
 * Contract v1.3 order: the visitor's recording lands on this
 * site, the plugin forwards it to the service (POST /media)
 * BEFORE payment and holds the media id on the pending sale,
 * and the job is submitted with that media id after payment —
 * the service never fetches from this site. Because that
 * transfer happens before payment, it runs only with the
 * visitor's informed consent: the form explains the transfer in
 * plain language beside an unticked-by-default consent box, and
 * the checkout endpoint refuses to forward — and refuses the
 * sale — without the tick (Guidelines 7 & 9). A service refusal at
 * forward time reaches the visitor before any payment is taken,
 * and the forwarded media is released (DELETE /media) when a
 * checkout is abandoned or a payment fails.
 *
 * The visitor follows their purchase through a private status
 * link carrying an unguessable token — no account, no email,
 * nothing else shared. Finished files also land in the owner's
 * Media Library.
 *
 * When the storefront cannot sell — setup incomplete, or the
 * owner's sheet-music shelf cannot cover a song (the
 * pause-on-empty guardrail) — visitors see the owner's paused
 * message instead of a checkout.
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Storefront renderer and visitor AJAX endpoints.
 */
class Mssm_Storefront {

	/**
	 * Whether assets have been enqueued for this request already.
	 *
	 * @var bool
	 */
	protected static $assets_enqueued = false;

	/**
	 * Number of storefronts rendered in this request (unique ids).
	 *
	 * @var int
	 */
	protected static $instance_count = 0;

	/**
	 * Checkout creations allowed per visitor IP per hour.
	 */
	const THROTTLE_LIMIT = 10;

	/**
	 * Register the shortcode, the block, and the visitor endpoints.
	 */
	public static function init() {
		add_shortcode( 'malvyn_sell_ai_sheet_music', array( __CLASS__, 'render_shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ) );
		add_action( 'wp_ajax_mssm_create_checkout', array( __CLASS__, 'ajax_create_checkout' ) );
		add_action( 'wp_ajax_nopriv_mssm_create_checkout', array( __CLASS__, 'ajax_create_checkout' ) );
		add_action( 'wp_ajax_mssm_confirm_payment', array( __CLASS__, 'ajax_confirm_payment' ) );
		add_action( 'wp_ajax_nopriv_mssm_confirm_payment', array( __CLASS__, 'ajax_confirm_payment' ) );
		add_action( 'wp_ajax_mssm_job_status', array( __CLASS__, 'ajax_job_status' ) );
		add_action( 'wp_ajax_nopriv_mssm_job_status', array( __CLASS__, 'ajax_job_status' ) );
	}

	/**
	 * Register the Gutenberg block from block.json, rendering on
	 * the server through the same code path as the shortcode.
	 */
	public static function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		register_block_type(
			MSSM_PLUGIN_DIR . 'block',
			array(
				'render_callback' => array( __CLASS__, 'render_block' ),
			)
		);
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array $atts Shortcode attributes (unused in v1).
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		return self::render();
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes (unused in v1).
	 * @return string
	 */
	public static function render_block( $attributes ) {
		return self::render();
	}

	// -----------------------------------------------------------------
	// Rendering
	// -----------------------------------------------------------------

	/**
	 * Render the storefront (plus the tracking panel when the URL
	 * carries a visitor token).
	 *
	 * @return string HTML.
	 */
	public static function render() {
		self::enqueue_assets();
		self::$instance_count++;

		$options = Mssm_Admin::get_options();
		$accent  = sanitize_hex_color( $options['accent_color'] );
		if ( ! $accent ) {
			$accent = Mssm_Admin::default_options()['accent_color'];
		}

		ob_start();
		?>
		<div class="mssm-storefront mssm-layout-<?php echo esc_attr( $options['layout'] ); ?>" style="--mssm-accent: <?php echo esc_attr( $accent ); ?>;">
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_tracking_panel escapes its values.
			echo self::render_tracking_panel();
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_shop escapes its values.
			echo self::render_shop( $options );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_samples escapes its values.
			echo self::render_samples();
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * The tracking panel for ?mssm_track=<token>: live status of
	 * one purchase, the three finished files with download links
	 * (in the contract's order: lead sheet PDF, MusicXML, MIDI)
	 * when ready, and the honest failure note when not.
	 *
	 * @return string HTML (empty when no token is in the URL).
	 */
	protected static function render_tracking_panel() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status view keyed by an unguessable token; no state changes.
		$token = isset( $_GET['mssm_track'] ) ? sanitize_text_field( wp_unslash( $_GET['mssm_track'] ) ) : '';
		if ( '' === $token ) {
			return '';
		}
		$post = Mssm_Jobs::find_by_token( $token );
		ob_start();
		?>
		<div class="mssm-tracking" data-mssm-token="<?php echo esc_attr( $token ); ?>" <?php echo isset( $_GET['mssm_session'] ) ? 'data-mssm-confirm="1"' : ''; ?>>
			<?php if ( ! $post ) : ?>
				<p class="mssm-tracking-note"><?php esc_html_e( 'This tracking link was not recognised. If you just paid, keep the link from your checkout page and try again in a moment.', 'malvyn-sheet-music-storefront' ); ?></p>
			<?php else : ?>
				<?php
				$payload = Mssm_Jobs::job_payload( $post );
				$status  = $payload['status'];
				?>
				<h3 class="mssm-tracking-heading"><?php esc_html_e( 'Your sheet music', 'malvyn-sheet-music-storefront' ); ?></h3>
				<p class="mssm-tracking-status" data-mssm-status="<?php echo esc_attr( $status ); ?>">
					<strong><?php echo esc_html( $payload['title'] ); ?></strong> —
					<span class="mssm-tracking-label"><?php echo esc_html( Mssm_Jobs::status_label( $status ) ); ?></span>
				</p>
				<?php if ( 'imported' === $status ) : ?>
					<ul class="mssm-tracking-files">
						<?php foreach ( $payload['files'] as $file ) : ?>
							<?php if ( $file['url'] ) : ?>
								<li><a class="mssm-download" href="<?php echo esc_url( $file['url'] ); ?>" download><?php echo esc_html( $file['label'] ); ?></a></li>
							<?php endif; ?>
						<?php endforeach; ?>
					</ul>
				<?php elseif ( 'failed' === $status || 'import_failed' === $status ) : ?>
					<p class="mssm-tracking-note"><?php esc_html_e( 'This transcription failed. Your payment is refunded by the site owner — the sale has been flagged for them. If your refund has not arrived within a few days, please contact the site.', 'malvyn-sheet-music-storefront' ); ?></p>
				<?php elseif ( 'paid_unsubmitted' === $status ) : ?>
					<p class="mssm-tracking-note">
						<?php
						echo esc_html( '' !== $payload['error'] ? $payload['error'] : __( 'Your payment was received, but your song could not be started yet. The sale has been flagged for the site owner.', 'malvyn-sheet-music-storefront' ) );
						?>
					</p>
				<?php elseif ( 'expired' === $status ) : ?>
					<p class="mssm-tracking-note"><?php esc_html_e( 'This checkout was not completed, so nothing was charged and no song was started. You can buy again below whenever you are ready.', 'malvyn-sheet-music-storefront' ); ?></p>
				<?php else : ?>
					<p class="mssm-tracking-note"><?php esc_html_e( 'Keep this page link — it is your private window on this purchase. Your finished files will appear right here: the lead sheet (PDF), MusicXML and MIDI.', 'malvyn-sheet-music-storefront' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * The shop itself: the purchase form, or the owner's paused
	 * message when the storefront cannot sell.
	 *
	 * @param array $options Plugin options.
	 * @return string HTML.
	 */
	protected static function render_shop( $options ) {
		$status = Mssm_Pricing::storefront_status();
		if ( ! $status['open'] ) {
			return '<div class="mssm-closed"><p>' . esc_html( $options['closed_message'] ) . '</p></div>';
		}

		$price = Mssm_Pricing::format_money( (float) Mssm_Pricing::retail_decimal() );

		ob_start();
		?>
		<div class="mssm-columns">
			<aside class="mssm-guide" aria-label="<?php esc_attr_e( 'How sheet music transcription works', 'malvyn-sheet-music-storefront' ); ?>">
				<h3 class="mssm-guide-heading"><?php esc_html_e( 'Your song, written down', 'malvyn-sheet-music-storefront' ); ?></h3>
				<p><?php esc_html_e( 'Upload a recording of your song. Our studio notation engine listens and writes down the melody and the chords, and you get three files back:', 'malvyn-sheet-music-storefront' ); ?></p>
				<ul class="mssm-guide-list">
					<li><?php esc_html_e( 'A printable lead sheet (PDF)', 'malvyn-sheet-music-storefront' ); ?></li>
					<li><?php esc_html_e( 'MusicXML, for notation software', 'malvyn-sheet-music-storefront' ); ?></li>
					<li><?php esc_html_e( 'A transcription MIDI file', 'malvyn-sheet-music-storefront' ); ?></li>
				</ul>
				<p><strong><?php esc_html_e( 'What a lead sheet is:', 'malvyn-sheet-music-storefront' ); ?></strong> <?php esc_html_e( 'a working musician\'s sheet — the melody line and chord symbols a player needs to perform the song. It is not a note-perfect full score of every instrument, and dense, loud recordings can fool it.', 'malvyn-sheet-music-storefront' ); ?></p>
				<p>
					<?php
					printf(
						/* translators: %s: the owner's flat per-song price. */
						esc_html__( 'One flat price per song: %s. Recordings up to 6 minutes and 10 MB — no per-minute metering, no subscription.', 'malvyn-sheet-music-storefront' ),
						esc_html( $price )
					);
					?>
				</p>
				<p><?php esc_html_e( 'Your recording must contain music. A silent or spoken-word recording cannot be transcribed: it will fail after processing, and the sale is flagged for a refund.', 'malvyn-sheet-music-storefront' ); ?></p>
			</aside>

			<div class="mssm-main">
				<form class="mssm-form mssm-form-sheetmusic" novalidate enctype="multipart/form-data">
					<label class="mssm-field-label" for="<?php echo esc_attr( self::uid( 'audio' ) ); ?>"><?php esc_html_e( 'Your recording (MP3 or WAV)', 'malvyn-sheet-music-storefront' ); ?></label>
					<input type="file" class="mssm-audio-file" id="<?php echo esc_attr( self::uid( 'audio' ) ); ?>" accept="audio/mpeg,audio/wav,audio/x-wav" />
					<p class="mssm-form-note"><?php esc_html_e( 'Up to 6 minutes and 10 MB per song. Longer or larger recordings are refused before any charge is made.', 'malvyn-sheet-music-storefront' ); ?></p>

					<label class="mssm-field-label" for="<?php echo esc_attr( self::uid( 'title' ) ); ?>"><?php esc_html_e( 'Song title (optional)', 'malvyn-sheet-music-storefront' ); ?></label>
					<input type="text" class="mssm-song-title" id="<?php echo esc_attr( self::uid( 'title' ) ); ?>" maxlength="200" />
					<p class="mssm-form-note"><?php esc_html_e( 'Printed at the top of the lead sheet.', 'malvyn-sheet-music-storefront' ); ?></p>

					<label class="mssm-field-label" for="<?php echo esc_attr( self::uid( 'wordsby' ) ); ?>"><?php esc_html_e( 'Words by (optional)', 'malvyn-sheet-music-storefront' ); ?></label>
					<input type="text" class="mssm-words-by" id="<?php echo esc_attr( self::uid( 'wordsby' ) ); ?>" maxlength="200" />
					<p class="mssm-form-note"><?php esc_html_e( 'Kept with your order record. The printed sheet carries the title and any lyrics you provide — a words-by credit is not printed on it.', 'malvyn-sheet-music-storefront' ); ?></p>

					<label class="mssm-field-label" for="<?php echo esc_attr( self::uid( 'lyrics' ) ); ?>"><?php esc_html_e( 'Lyrics (optional)', 'malvyn-sheet-music-storefront' ); ?></label>
					<textarea class="mssm-lyrics" id="<?php echo esc_attr( self::uid( 'lyrics' ) ); ?>" rows="5" maxlength="<?php echo esc_attr( (string) MSSM_MAX_LYRICS_CHARS ); ?>"></textarea>
					<p class="mssm-form-note"><?php esc_html_e( 'The engine writes down the music only — it does not transcribe sung words — so paste the words here if you want them kept with your order. Up to 10,000 characters.', 'malvyn-sheet-music-storefront' ); ?></p>

					<p class="mssm-price" aria-live="polite">
						<?php
						printf(
							/* translators: %s: the owner's flat per-song price. */
							esc_html__( 'Price: %s', 'malvyn-sheet-music-storefront' ),
							esc_html( $price )
						);
						?>
					</p>
					<div class="mssm-consent">
						<p class="mssm-form-note"><?php esc_html_e( 'How your recording is handled: when you upload your recording, the file is sent to Malvyn\'s processing service before you pay, so it can be checked and your transcription prepared.', 'malvyn-sheet-music-storefront' ); ?></p>
						<label class="mssm-consent-label" for="<?php echo esc_attr( self::uid( 'consent' ) ); ?>">
							<input type="checkbox" class="mssm-media-consent" id="<?php echo esc_attr( self::uid( 'consent' ) ); ?>" name="media_consent" value="1" />
							<?php esc_html_e( 'I agree to my recording being sent to Malvyn\'s processing service before payment, so my sheet music can be prepared.', 'malvyn-sheet-music-storefront' ); ?>
						</label>
					</div>
					<button type="submit" class="mssm-submit"><?php echo esc_html( $options['button_label'] ); ?></button>
					<p class="mssm-form-note"><?php esc_html_e( 'You pay securely through Stripe. Your song is transcribed after payment, and this page becomes your private tracking link.', 'malvyn-sheet-music-storefront' ); ?></p>
				</form>

				<div class="mssm-message" role="status" aria-live="polite"></div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * The samples area: the owner's sample sheets, when they have
	 * added any (Setup step 3). Renders nothing at all until
	 * samples exist — an empty slot makes no promises.
	 *
	 * @return string HTML.
	 */
	protected static function render_samples() {
		$samples = Mssm_Admin::sample_files();
		if ( ! $samples ) {
			return '';
		}
		ob_start();
		?>
		<div class="mssm-samples">
			<h3 class="mssm-samples-heading"><?php esc_html_e( 'Sample sheets', 'malvyn-sheet-music-storefront' ); ?></h3>
			<p><?php esc_html_e( 'Finished lead sheets from this shop, so you can see exactly what a song looks like when it comes back:', 'malvyn-sheet-music-storefront' ); ?></p>
			<ul class="mssm-sample-list">
				<?php foreach ( $samples as $sample ) : ?>
					<li><a href="<?php echo esc_url( $sample['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( '' !== $sample['title'] ? $sample['title'] : __( 'Sample lead sheet', 'malvyn-sheet-music-storefront' ) ); ?></a></li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Unique-ish element id suffix per storefront instance.
	 *
	 * @param string $part Element name.
	 * @return string
	 */
	protected static function uid( $part ) {
		return 'mssm-' . $part . '-' . max( 1, self::$instance_count );
	}

	/**
	 * Enqueue the storefront's CSS/JS once per request, with the
	 * price the UI needs (the owner's retail price, formatted and
	 * in minor units).
	 */
	protected static function enqueue_assets() {
		if ( self::$assets_enqueued ) {
			return;
		}
		self::$assets_enqueued = true;

		wp_enqueue_style(
			'mssm-storefront',
			MSSM_PLUGIN_URL . 'assets/css/storefront.css',
			array(),
			MSSM_VERSION
		);
		wp_enqueue_script(
			'mssm-storefront',
			MSSM_PLUGIN_URL . 'assets/js/storefront.js',
			array(),
			MSSM_VERSION,
			true
		);

		$prices = array();
		$minor  = Mssm_Pricing::retail_minor();
		if ( null !== $minor ) {
			$prices['song'] = array(
				'minor'   => $minor,
				'display' => Mssm_Pricing::format_money( Mssm_Pricing::from_minor_units( $minor, Mssm_Pricing::currency() ) ),
			);
		}

		wp_localize_script(
			'mssm-storefront',
			'mssmStorefront',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'mssm_storefront_nonce' ),
				'prices'       => $prices,
				'pollInterval' => 15000,
				'strings'      => array(
					'working'     => __( 'Working…', 'malvyn-sheet-music-storefront' ),
					'redirecting' => __( 'Taking you to secure checkout…', 'malvyn-sheet-music-storefront' ),
					'needAudio'   => __( 'Please choose a recording file to upload.', 'malvyn-sheet-music-storefront' ),
					'needConsent' => __( 'Please tick the consent box so your recording can be sent to the processing service — it is needed because the file is sent before payment to prepare your sheet music.', 'malvyn-sheet-music-storefront' ),
					'networkError' => __( 'Something went wrong. Please try again.', 'malvyn-sheet-music-storefront' ),
					/* translators: %s: formatted price. */
					'priceLabel'  => __( 'Price: %s', 'malvyn-sheet-music-storefront' ),
					'download'    => __( 'Download', 'malvyn-sheet-music-storefront' ),
				),
			)
		);
	}

	// -----------------------------------------------------------------
	// Visitor AJAX endpoints
	// -----------------------------------------------------------------

	/**
	 * Count this visitor IP's recent checkout creations (simple
	 * anti-abuse throttle for the public endpoint).
	 *
	 * @return bool True when the visitor may create another checkout.
	 */
	protected static function throttle_ok() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key   = 'mssm_throttle_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= self::THROTTLE_LIMIT ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * AJAX: validate a purchase, guard the owner's shelf stock,
	 * store the visitor's recording, create the sale record and
	 * the Stripe Checkout session, and return the checkout URL.
	 * No transcription happens here — payment first.
	 */
	public static function ajax_create_checkout() {
		check_ajax_referer( 'mssm_storefront_nonce', 'nonce' );

		if ( ! self::throttle_ok() ) {
			wp_send_json_error( array( 'message' => __( 'Too many checkout attempts. Please wait a little and try again.', 'malvyn-sheet-music-storefront' ) ), 429 );
		}

		$options = Mssm_Admin::get_options();
		$status  = Mssm_Pricing::storefront_status();
		if ( ! $status['open'] ) {
			wp_send_json_error( array( 'message' => $options['closed_message'] ) );
		}

		$upload = self::handle_audio_upload();
		if ( is_wp_error( $upload ) ) {
			wp_send_json_error( array( 'message' => $upload->get_error_message() ) );
		}

		$data = array(
			'audio_url'  => $upload['audio_url'],
			'audio_file' => $upload['audio_file'],
			'song_title' => isset( $_POST['song_title'] ) ? sanitize_text_field( wp_unslash( $_POST['song_title'] ) ) : '',
			'words_by'   => isset( $_POST['words_by'] ) ? sanitize_text_field( wp_unslash( $_POST['words_by'] ) ) : '',
			'lyrics'     => isset( $_POST['lyrics'] ) ? sanitize_textarea_field( wp_unslash( $_POST['lyrics'] ) ) : '',
			'return_url' => self::validated_return_url( isset( $_POST['return_url'] ) ? esc_url_raw( wp_unslash( $_POST['return_url'] ) ) : '' ),
		);

		$retail_minor = Mssm_Pricing::retail_minor();
		if ( null === $retail_minor || $retail_minor <= 0 ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => __( 'Sheet music is not on sale right now.', 'malvyn-sheet-music-storefront' ) ) );
		}

		// The shelf guardrail, per song: never take a visitor's
		// money for a transcription the owner's shelf stock cannot
		// start.
		if ( ! Mssm_Stock::covers( Mssm_Pricing::credit_cost() ) ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => $options['closed_message'] ) );
		}

		// Informed-consent gate (Guidelines 7 & 9): the visitor's
		// recording is about to be forwarded to the service BEFORE
		// payment. That transfer needs the visitor's explicit
		// opt-in, collected on the form as an unticked-by-default
		// checkbox. No consent: no forwarding, no sale — the local
		// upload is removed and the visitor is told why.
		if ( ! self::media_consent_given() ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => __( 'Please tick the consent box on the form first: your recording is sent to Malvyn\'s processing service before payment so your sheet music can be prepared, and that transfer needs your agreement. Nothing was sent and nothing was charged.', 'malvyn-sheet-music-storefront' ) ) );
		}

		// Contract v1.3, normative order step 1: forward the
		// recording to the service NOW, before payment, and hold
		// the media id on the pending sale. The service probes the
		// actual bytes at upload, so a refusal (too long / too
		// large / unreadable / not audio) reaches the visitor
		// here — before any money moves — in plain words.
		$uploaded = Mssm_API::upload_media( (string) $data['audio_file'], 'sheetmusic', 'audio' );
		if ( is_wp_error( $uploaded ) ) {
			self::delete_upload_files( $data );
			$message = $uploaded->get_error_message();
			if ( 'mssm_invalid_request' === $uploaded->get_error_code() ) {
				$err_data     = $uploaded->get_error_data();
				$service_code = is_array( $err_data ) && isset( $err_data['service_error'] ) ? (string) $err_data['service_error'] : '';
				$plain        = Mssm_Jobs::refusal_message( $service_code );
				if ( '' !== $plain ) {
					$message = $plain;
				}
			}
			wp_send_json_error( array( 'message' => $message ) );
		}
		$data['audio_media_id'] = isset( $uploaded['media_id'] ) ? (string) $uploaded['media_id'] : '';
		if ( '' === $data['audio_media_id'] ) {
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => __( 'The generation service did not accept the upload. Please try again.', 'malvyn-sheet-music-storefront' ) ) );
		}

		$post_id = Mssm_Jobs::create_pending_record( $data );
		if ( is_wp_error( $post_id ) ) {
			Mssm_API::delete_media( $data['audio_media_id'] );
			self::delete_upload_files( $data );
			wp_send_json_error( array( 'message' => __( 'Something went wrong. Please try again.', 'malvyn-sheet-music-storefront' ) ) );
		}
		$post  = get_post( $post_id );
		$token = (string) get_post_meta( $post_id, '_mssm_token', true );

		$success_url = add_query_arg(
			array(
				'mssm_track'   => $token,
				'mssm_session' => '{CHECKOUT_SESSION_ID}',
			),
			$data['return_url']
		);
		$cancel_url  = add_query_arg( array( 'mssm_track' => $token ), $data['return_url'] );

		$item_label = '' !== $data['song_title'] ? $data['song_title'] : __( 'Sheet music for one song', 'malvyn-sheet-music-storefront' );

		$session = Mssm_Stripe::create_checkout_session(
			array(
				'amount_minor' => $retail_minor,
				'currency'     => Mssm_Pricing::currency(),
				'product_name' => sprintf( '%s — %s', get_bloginfo( 'name' ), $item_label ),
				'success_url'  => $success_url,
				'cancel_url'   => $cancel_url,
				'metadata'     => array( 'mssm_record' => (string) $post_id ),
			)
		);
		if ( is_wp_error( $session ) || ! isset( $session['id'] ) || ! isset( $session['url'] ) ) {
			// No checkout, no sale: retire the record, release the
			// forwarded media, and remove the upload.
			update_post_meta( $post_id, '_mssm_status', 'expired' );
			Mssm_Jobs::release_media( $post );
			Mssm_Jobs::cleanup_uploads( $post );
			wp_send_json_error( array( 'message' => is_wp_error( $session ) ? $session->get_error_message() : __( 'Checkout could not be started. Please try again.', 'malvyn-sheet-music-storefront' ) ) );
		}

		update_post_meta( $post_id, '_mssm_stripe_session', sanitize_text_field( (string) $session['id'] ) );

		wp_send_json_success(
			array(
				'checkout_url' => (string) $session['url'],
				'track_url'    => Mssm_Jobs::track_url( $post ),
			)
		);
	}

	/**
	 * AJAX: confirm a purchase's payment (server-side, via Stripe)
	 * and start its transcription. Keyed by the visitor token; the
	 * session id the browser carries is never trusted — the
	 * record's stored session is the one read back.
	 */
	public static function ajax_confirm_payment() {
		check_ajax_referer( 'mssm_storefront_nonce', 'nonce' );
		$post = self::record_from_request();
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'This tracking link was not recognised.', 'malvyn-sheet-music-storefront' ) ), 404 );
		}
		$payload          = Mssm_Jobs::confirm_and_submit( $post );
		$payload['label'] = Mssm_Jobs::status_label( $payload['status'] );
		wp_send_json_success( $payload );
	}

	/**
	 * AJAX: live status for one purchase, by token. A record still
	 * awaiting payment gets a fresh server-side confirmation check
	 * here too, so the tracking page settles even when the visitor
	 * never lands on the success URL.
	 */
	public static function ajax_job_status() {
		check_ajax_referer( 'mssm_storefront_nonce', 'nonce' );
		$post = self::record_from_request();
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'This tracking link was not recognised.', 'malvyn-sheet-music-storefront' ) ), 404 );
		}
		if ( 'awaiting_payment' === (string) get_post_meta( $post->ID, '_mssm_status', true ) ) {
			$payload          = Mssm_Jobs::confirm_and_submit( $post );
			$payload['label'] = Mssm_Jobs::status_label( $payload['status'] );
			wp_send_json_success( $payload );
		}
		$payload          = Mssm_Jobs::job_payload( $post );
		$payload['label'] = Mssm_Jobs::status_label( $payload['status'] );
		wp_send_json_success( $payload );
	}

	/**
	 * Resolve the job record for a visitor AJAX call from its token.
	 *
	 * @return WP_Post|null
	 */
	protected static function record_from_request() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		return Mssm_Jobs::find_by_token( $token );
	}

	/**
	 * Validate the page URL the visitor is buying from: same site,
	 * query stripped (the plugin adds its own parameters).
	 *
	 * @param string $url Candidate URL from the browser.
	 * @return string
	 */
	protected static function validated_return_url( $url ) {
		$fallback = home_url( '/' );
		if ( '' === $url ) {
			return $fallback;
		}
		$host       = wp_parse_url( $url, PHP_URL_HOST );
		$home_host  = wp_parse_url( $fallback, PHP_URL_HOST );
		if ( ! $host || $host !== $home_host ) {
			return $fallback;
		}
		$parts = wp_parse_url( $url );
		$clean = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $host;
		if ( isset( $parts['port'] ) ) {
			$clean .= ':' . $parts['port'];
		}
		$clean .= isset( $parts['path'] ) ? $parts['path'] : '/';
		return $clean;
	}

	// -----------------------------------------------------------------
	// Visitor recording upload
	// -----------------------------------------------------------------

	/**
	 * Send uploads into a dedicated pending folder.
	 *
	 * @param array $dirs Upload directory data.
	 * @return array
	 */
	public static function pending_upload_dir( $dirs ) {
		$dirs['subdir'] = '/mssm-pending';
		$dirs['path']   = $dirs['basedir'] . '/mssm-pending';
		$dirs['url']    = $dirs['baseurl'] . '/mssm-pending';
		return $dirs;
	}

	/**
	 * Validate and store the visitor's recording. The file lands
	 * in uploads/mssm-pending/ first; the checkout handler then
	 * forwards it to the service (POST /media, contract v1.3)
	 * before payment, and the local file is deleted when the job
	 * settles. The size cap is enforced here (the service probes
	 * the forwarded bytes for duration and readability itself,
	 * before anything is charged).
	 *
	 * @return array|WP_Error {audio_url, audio_file}
	 */
	protected static function handle_audio_upload() {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the file array is validated by wp_handle_upload plus the checks below.
		$file = isset( $_FILES['audio_file'] ) && is_array( $_FILES['audio_file'] ) ? $_FILES['audio_file'] : null;
		if ( ! $file || ! isset( $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] || empty( $file['tmp_name'] ) ) {
			return new WP_Error(
				'mssm_upload_missing',
				__( 'Please choose a recording file to upload.', 'malvyn-sheet-music-storefront' )
			);
		}
		if ( (int) $file['size'] > MSSM_MAX_BYTES ) {
			return new WP_Error(
				'mssm_upload_too_big',
				Mssm_Jobs::refusal_message( 'audio_too_large' )
			);
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'mp3', 'wav' ), true ) ) {
			return new WP_Error(
				'mssm_upload_type',
				__( 'That file type is not supported (use MP3 or WAV).', 'malvyn-sheet-music-storefront' )
			);
		}
		add_filter( 'upload_dir', array( __CLASS__, 'pending_upload_dir' ) );
		$handled = wp_handle_upload( $file, array( 'test_form' => false ) );
		remove_filter( 'upload_dir', array( __CLASS__, 'pending_upload_dir' ) );
		if ( ! is_array( $handled ) || isset( $handled['error'] ) || empty( $handled['url'] ) ) {
			return new WP_Error(
				'mssm_upload_failed',
				isset( $handled['error'] ) ? (string) $handled['error'] : __( 'The upload failed. Please try again.', 'malvyn-sheet-music-storefront' )
			);
		}
		return array(
			'audio_url'  => (string) $handled['url'],
			'audio_file' => isset( $handled['file'] ) ? (string) $handled['file'] : '',
		);
	}

	/**
	 * Whether the visitor ticked the media-transfer consent box
	 * on the storefront form. The box is rendered unticked by
	 * default; only an explicit '1' counts as consent.
	 *
	 * @return bool
	 */
	protected static function media_consent_given() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the storefront nonce is verified by the AJAX caller (check_ajax_referer) before this runs.
		$raw = isset( $_POST['media_consent'] ) ? sanitize_text_field( wp_unslash( $_POST['media_consent'] ) ) : '';
		return '1' === $raw;
	}

	/**
	 * Delete an already-stored upload file from a partial data
	 * array (used when a later step of checkout creation fails).
	 *
	 * @param array $data Data possibly carrying audio_file.
	 */
	protected static function delete_upload_files( array $data ) {
		if ( ! empty( $data['audio_file'] ) && file_exists( (string) $data['audio_file'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			unlink( (string) $data['audio_file'] );
		}
	}
}
