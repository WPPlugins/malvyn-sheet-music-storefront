<?php
/**
 * API client for the Malvyn generation service.
 *
 * Implements the plugin side of API contract v1 + the v1.1 sheet
 * music addendum: Bearer key auth, idempotency keys on every POST,
 * and WP_Error values shaped after the service's error responses
 * (401 / 402 / 422). For 422s the service's machine error code
 * (e.g. audio_too_long) rides along in the WP_Error data so the
 * UI can speak precisely about what was refused.
 *
 * Contract v1.3 (Sell families): the visitor's recording is SENT
 * to the service — upload_media() forwards a file that landed on
 * this site via POST /media (multipart, owner key, server-side
 * only), jobs are submitted with the returned media id instead of
 * a URL, and delete_media() releases an unbound upload early
 * (abandoned checkout / failed payment).
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin client over wp_remote_* for the generation service.
 */
class Mssm_API {

	/**
	 * Get the configured API base URL (no trailing slash).
	 *
	 * @return string
	 */
	public static function base_url() {
		$options = get_option( MSSM_OPTION_KEY, array() );
		$base    = isset( $options['api_base_url'] ) && '' !== $options['api_base_url']
			? $options['api_base_url']
			: MSSM_DEFAULT_API_BASE;
		return untrailingslashit( $base );
	}

	/**
	 * Get the stored API key, or an empty string when not connected.
	 *
	 * @return string
	 */
	public static function api_key() {
		$options = get_option( MSSM_OPTION_KEY, array() );
		return isset( $options['api_key'] ) ? trim( (string) $options['api_key'] ) : '';
	}

	/**
	 * Whether an API key has been saved.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::api_key();
	}

	/**
	 * Perform a request against the service.
	 *
	 * @param string     $method HTTP method (GET, POST or DELETE).
	 * @param string     $path   Path relative to the base URL, e.g. "/account".
	 * @param array|null $body   JSON body for POSTs, or null.
	 * @param array|null $raw    Optional raw request instead of a JSON
	 *                           body: array( 'body' => string,
	 *                           'content_type' => string,
	 *                           'timeout' => int ). Used by the
	 *                           multipart media upload (v1.3); a raw
	 *                           POST still carries an Idempotency-Key.
	 * @return array|WP_Error Decoded response body on success, WP_Error on failure.
	 *                        For 402 responses the WP_Error data carries
	 *                        array( 'balance' => int, 'required' => int );
	 *                        for 422 responses it carries
	 *                        array( 'service_error' => string ).
	 */
	protected static function request( $method, $path, $body = null, $raw = null ) {
		$key = self::api_key();
		if ( '' === $key ) {
			return new WP_Error(
				'mssm_no_api_key',
				__( 'No API key is configured. An administrator can connect one under Malvyn Sheet Music Storefront settings.', 'malvyn-sheet-music-storefront' )
			);
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $key,
			'Accept'        => 'application/json',
		);

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => $headers,
		);

		if ( null !== $raw ) {
			$headers['Content-Type'] = (string) $raw['content_type'];
			if ( 'POST' === $method ) {
				$headers['Idempotency-Key'] = wp_generate_uuid4();
			}
			$args['headers'] = $headers;
			$args['body']    = (string) $raw['body'];
			if ( isset( $raw['timeout'] ) ) {
				$args['timeout'] = (int) $raw['timeout'];
			}
		} elseif ( 'POST' === $method ) {
			$headers['Content-Type']    = 'application/json';
			$headers['Idempotency-Key'] = wp_generate_uuid4();
			$args['headers']            = $headers;
			$args['body']               = wp_json_encode( null === $body ? new stdClass() : $body );
		}

		$response = wp_remote_request( self::base_url() . $path, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'mssm_http_error',
				sprintf(
					/* translators: %s: transport error message from WordPress. */
					__( 'Could not reach the generation service: %s', 'malvyn-sheet-music-storefront' ),
					$response->get_error_message()
				)
			);
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		if ( 200 === $code || 201 === $code || 204 === $code ) {
			return $decoded;
		}

		switch ( $code ) {
			case 401:
				return new WP_Error(
					'mssm_unauthorized',
					__( 'The API key was not accepted. Check the key in Malvyn Sheet Music Storefront settings and try again.', 'malvyn-sheet-music-storefront' )
				);
			case 402:
				return new WP_Error(
					'mssm_insufficient_credits',
					__( 'Not enough credits on your account for this song.', 'malvyn-sheet-music-storefront' ),
					array(
						'balance'  => isset( $decoded['balance'] ) ? (int) $decoded['balance'] : 0,
						'required' => isset( $decoded['required'] ) ? (int) $decoded['required'] : 0,
					)
				);
			case 422:
				$message = isset( $decoded['message'] ) && '' !== $decoded['message']
					? (string) $decoded['message']
					: __( 'The generation service rejected the request.', 'malvyn-sheet-music-storefront' );
				return new WP_Error(
					'mssm_invalid_request',
					$message,
					array(
						'service_error' => isset( $decoded['error'] ) ? (string) $decoded['error'] : '',
					)
				);
			case 409:
				// Deleting media that is bound to a live job is
				// refused (contract v1.3); the service's retention
				// rule governs bound media instead.
				$message = isset( $decoded['message'] ) && '' !== $decoded['message']
					? (string) $decoded['message']
					: __( 'That media is in use by a running job and cannot be released yet.', 'malvyn-sheet-music-storefront' );
				return new WP_Error(
					'mssm_media_bound',
					$message,
					array(
						'service_error' => isset( $decoded['error'] ) ? (string) $decoded['error'] : '',
					)
				);
			default:
				return new WP_Error(
					'mssm_service_error',
					sprintf(
						/* translators: %d: HTTP status code returned by the service. */
						__( 'The generation service returned an unexpected response (HTTP %d). Please try again shortly.', 'malvyn-sheet-music-storefront' ),
						$code
					)
				);
		}
	}

	/**
	 * GET /account — account name, credit balance, enabled services, rates.
	 *
	 * @return array|WP_Error
	 */
	public static function get_account() {
		return self::request( 'GET', '/account' );
	}

	/**
	 * POST /jobs — submit a sheet music job.
	 *
	 * Sheet Music body (contract v1.1): service "sheetmusic", the
	 * recording's public audio_url, and optional title / words_by /
	 * lyrics pass-through strings. The service probes the recording
	 * before reserving anything and charges a flat 5 credits per
	 * song; the response reports the exact credits_charged.
	 * Contract v1.3: a Sell sale submits "audio_media_id" (from
	 * upload_media()) INSTEAD of audio_url — never both.
	 *
	 * @param array $body Job body per the contract.
	 * @return array|WP_Error 201 body: job_id, status, credits_charged.
	 */
	public static function submit_job( array $body ) {
		return self::request( 'POST', '/jobs', $body );
	}

	/**
	 * POST /media — forward the visitor's recording to the service
	 * (contract v1.3). The file must already live on THIS site (the
	 * visitor uploaded it to WordPress first); the plugin sends the
	 * bytes server-side with the owner's key — the key never reaches
	 * a browser. The service probes the actual bytes and refuses
	 * before storing or charging anything: a 422 here means the
	 * visitor's recording was rejected BEFORE any payment is taken.
	 *
	 * @param string $file_path Path to the local file to forward.
	 * @param string $service   "sheetmusic".
	 * @param string $kind      "audio".
	 * @return array|WP_Error 201 body: media_id, service, kind,
	 *                        size_bytes, duration_s, expires_at.
	 */
	public static function upload_media( $file_path, $service, $kind ) {
		if ( ! is_string( $file_path ) || '' === $file_path || ! file_exists( $file_path ) ) {
			return new WP_Error(
				'mssm_media_file_missing',
				__( 'The uploaded file could not be found on this site. Please try the upload again.', 'malvyn-sheet-music-storefront' )
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local pending upload, forwarded once.
		$contents = file_get_contents( $file_path );
		if ( false === $contents ) {
			return new WP_Error(
				'mssm_media_file_missing',
				__( 'The uploaded file could not be read on this site. Please try the upload again.', 'malvyn-sheet-music-storefront' )
			);
		}

		$boundary = 'mssm-media-' . wp_generate_uuid4();
		$filename = str_replace( array( '"', "\r", "\n" ), '', basename( $file_path ) );
		$eol      = "\r\n";
		$body     = '--' . $boundary . $eol
			. 'Content-Disposition: form-data; name="service"' . $eol . $eol
			. (string) $service . $eol
			. '--' . $boundary . $eol
			. 'Content-Disposition: form-data; name="kind"' . $eol . $eol
			. (string) $kind . $eol
			. '--' . $boundary . $eol
			. 'Content-Disposition: form-data; name="file"; filename="' . $filename . '"' . $eol
			. 'Content-Type: application/octet-stream' . $eol . $eol
			. $contents . $eol
			. '--' . $boundary . '--' . $eol;

		return self::request(
			'POST',
			'/media',
			null,
			array(
				'body'         => $body,
				'content_type' => 'multipart/form-data; boundary=' . $boundary,
				'timeout'      => 300,
			)
		);
	}

	/**
	 * DELETE /media/{id} — release an unbound upload early
	 * (contract v1.3), e.g. when a checkout is abandoned or a
	 * payment fails, so a dead sale leaves nothing behind. Bound
	 * media is refused (409) while its job is live.
	 *
	 * @param string $media_id Media identifier from upload_media().
	 * @return true|WP_Error True when released.
	 */
	public static function delete_media( $media_id ) {
		$result = self::request( 'DELETE', '/media/' . rawurlencode( (string) $media_id ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return true;
	}

	/**
	 * GET /jobs/{id} — job status, deliverable files, charge and
	 * refund amounts. Sheet-music jobs carry a `files` list
	 * (lead_sheet_pdf, musicxml, midi) and never a result_url.
	 *
	 * @param string $job_id Service-side job identifier.
	 * @return array|WP_Error
	 */
	public static function get_job( $job_id ) {
		return self::request( 'GET', '/jobs/' . rawurlencode( $job_id ) );
	}

	/**
	 * Test the stored key by reading the account. Used by the settings
	 * screen's "Test connection" button.
	 *
	 * @return array|WP_Error Account payload on success.
	 */
	public static function test_connection() {
		return self::get_account();
	}
}
