<?php
/**
 * Stripe client for the site owner's OWN Stripe account.
 *
 * The owner is the merchant of record (design v2.1): visitors pay
 * the owner, through keys the owner pastes into this plugin's
 * settings. This client talks to the Stripe API directly with
 * wp_remote_* — no external SDK — and only ever does three things:
 * test the owner's key, create a Checkout session for one visitor
 * purchase, and read that session back to confirm payment
 * server-side before any generation is submitted.
 *
 * Money from visitors never passes through the Malvyn service; the
 * secret key below belongs to the site owner and is stored in this
 * site's options, visible only to administrators.
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal Stripe API wrapper over the owner's keys.
 */
class Mssm_Stripe {

	/**
	 * Stripe API base URL. Filterable so tests can point the client
	 * at a local stub; production always uses the real API.
	 *
	 * @return string
	 */
	public static function api_base() {
		/**
		 * Filter the Stripe API base URL.
		 *
		 * @param string $base Base URL.
		 */
		$base = apply_filters( 'mssm_stripe_api_base', 'https://api.stripe.com' );
		return untrailingslashit( (string) $base );
	}

	/**
	 * The active key mode: 'test' or 'live'.
	 *
	 * @return string
	 */
	public static function mode() {
		$options = Mssm_Admin::get_options();
		return isset( $options['stripe_mode'] ) && 'live' === $options['stripe_mode'] ? 'live' : 'test';
	}

	/**
	 * The secret key for the active mode (owner's own key).
	 *
	 * @return string
	 */
	public static function secret_key() {
		$options = Mssm_Admin::get_options();
		$key     = 'live' === self::mode() ? 'stripe_live_secret' : 'stripe_test_secret';
		return isset( $options[ $key ] ) ? trim( (string) $options[ $key ] ) : '';
	}

	/**
	 * The publishable key for the active mode.
	 *
	 * @return string
	 */
	public static function publishable_key() {
		$options = Mssm_Admin::get_options();
		$key     = 'live' === self::mode() ? 'stripe_live_publishable' : 'stripe_test_publishable';
		return isset( $options[ $key ] ) ? trim( (string) $options[ $key ] ) : '';
	}

	/**
	 * Whether payments can be taken: the active mode has a secret
	 * key saved. (The guided setup asks for both keys; Checkout is
	 * hosted by Stripe, so the secret key is the one that must work.)
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::secret_key();
	}

	/**
	 * Perform a request against the owner's Stripe account.
	 *
	 * @param string     $method GET or POST.
	 * @param string     $path   e.g. "/v1/checkout/sessions".
	 * @param array|null $params Form parameters for POSTs (nested
	 *                           arrays become Stripe's bracket form).
	 * @return array|WP_Error Decoded Stripe object, or WP_Error with
	 *                        Stripe's own message when it sends one.
	 */
	protected static function request( $method, $path, $params = null ) {
		$secret = self::secret_key();
		if ( '' === $secret ) {
			return new WP_Error(
				'mssm_stripe_not_connected',
				__( 'Stripe is not connected. An administrator can add this site\'s Stripe keys under Malvyn Sheet Music Storefront settings.', 'malvyn-sheet-music-storefront' )
			);
		}

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $secret,
				'Accept'        => 'application/json',
			),
		);
		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
			$args['body']                    = http_build_query( null === $params ? array() : $params );
		}

		$response = wp_remote_request( self::api_base() . $path, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'mssm_stripe_http_error',
				sprintf(
					/* translators: %s: transport error message from WordPress. */
					__( 'Could not reach Stripe: %s', 'malvyn-sheet-music-storefront' ),
					$response->get_error_message()
				)
			);
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		if ( $code >= 200 && $code < 300 ) {
			return $decoded;
		}

		$message = '';
		if ( isset( $decoded['error']['message'] ) && '' !== $decoded['error']['message'] ) {
			$message = (string) $decoded['error']['message'];
		}
		if ( '' === $message ) {
			/* translators: %d: HTTP status code returned by Stripe. */
			$message = sprintf( __( 'Stripe returned an unexpected response (HTTP %d).', 'malvyn-sheet-music-storefront' ), $code );
		}
		return new WP_Error( 'mssm_stripe_error', $message, array( 'status' => $code ) );
	}

	/**
	 * Test the saved secret key by reading the Stripe account.
	 *
	 * @return array|WP_Error Stripe account object on success.
	 */
	public static function test_connection() {
		return self::request( 'GET', '/v1/account' );
	}

	/**
	 * Create a Checkout session for one visitor purchase, on the
	 * owner's account, for exactly one generation.
	 *
	 * @param array $args {
	 *     @type int    $amount_minor Amount in the currency's minor units.
	 *     @type string $currency     Currency code (any case).
	 *     @type string $product_name Line-item name shown at checkout.
	 *     @type string $success_url  Where Stripe sends the visitor after payment.
	 *     @type string $cancel_url   Where Stripe sends the visitor on cancel.
	 *     @type array  $metadata     Metadata stored on the session and the payment.
	 * }
	 * @return array|WP_Error Session object (carries 'id' and 'url').
	 */
	public static function create_checkout_session( array $args ) {
		$metadata = isset( $args['metadata'] ) && is_array( $args['metadata'] ) ? $args['metadata'] : array();
		$params   = array(
			'mode'                 => 'payment',
			'success_url'          => $args['success_url'],
			'cancel_url'           => $args['cancel_url'],
			'line_items'           => array(
				array(
					'quantity'   => 1,
					'price_data' => array(
						'currency'     => strtolower( (string) $args['currency'] ),
						'unit_amount'  => (int) $args['amount_minor'],
						'product_data' => array(
							'name' => (string) $args['product_name'],
						),
					),
				),
			),
			'metadata'             => $metadata,
			'payment_intent_data'  => array(
				'metadata' => $metadata,
			),
		);
		return self::request( 'POST', '/v1/checkout/sessions', $params );
	}

	/**
	 * Read a Checkout session back. Payment is only ever trusted
	 * from this server-side read — never from the visitor's browser
	 * returning to the success URL.
	 *
	 * @param string $session_id Checkout session id (cs_...).
	 * @return array|WP_Error Session object: payment_status is
	 *                        'paid' only when the money is in.
	 */
	public static function retrieve_session( $session_id ) {
		return self::request( 'GET', '/v1/checkout/sessions/' . rawurlencode( (string) $session_id ) );
	}

	/**
	 * Dashboard link for a payment on the owner's Stripe account.
	 *
	 * @param string $payment_intent Payment intent id (pi_...).
	 * @return string
	 */
	public static function dashboard_payment_url( $payment_intent ) {
		$prefix = 'live' === self::mode() ? '' : 'test/';
		return 'https://dashboard.stripe.com/' . $prefix . 'payments/' . rawurlencode( (string) $payment_intent );
	}
}
