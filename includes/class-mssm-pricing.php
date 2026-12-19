<?php
/**
 * Pricing, margin and storefront-state logic for Malvyn Sell AI
 * Sheet Music.
 *
 * Two money worlds meet here and are never mixed:
 *  - Wholesale: prepaid credits on the owner's Malvyn account, in
 *    THIS SHELF's own pot (see Mssm_Stock — the only balance read
 *    in the plugin). The per-song rate (contract value 5 credits)
 *    comes from the service through GET /account
 *    (rates.sheetmusic_per_song); the service is the source of
 *    truth — the plugin displays it, never assumes it.
 *  - Retail: the owner's own ONE flat price per song, in the
 *    owner's own currency, collected through the owner's own
 *    Stripe account.
 *
 * The margin machinery shows the owner their wholesale cost next
 * to the retail price: credits x the owner's cost per credit, with
 * a plain below-cost warning before anything goes live.
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure per-song pricing calculations plus the storefront state.
 */
class Mssm_Pricing {

	/**
	 * Contract default rate, used only when the service has not
	 * been reached yet. The live rate always comes from
	 * GET /account (rates.sheetmusic_per_song).
	 *
	 * @return array
	 */
	public static function default_rates() {
		return array(
			'sheetmusic_per_song' => 5,
		);
	}

	/**
	 * Current rates: the service's figures when reachable, the
	 * contract default otherwise.
	 *
	 * @return array
	 */
	public static function rates() {
		$rates   = self::default_rates();
		$account = Mssm_Admin::get_account_cached();
		if ( is_array( $account ) && isset( $account['rates'] ) && is_array( $account['rates'] ) ) {
			foreach ( $rates as $key => $default ) {
				if ( isset( $account['rates'][ $key ] ) ) {
					$rates[ $key ] = (int) $account['rates'][ $key ];
				}
			}
		}
		return $rates;
	}

	/**
	 * Credit cost of one song: the flat per-song rate read from the
	 * service (contract v1.1: sheetmusic_per_song, value 5).
	 *
	 * @return int
	 */
	public static function credit_cost() {
		$rates = self::rates();
		return max( 1, (int) $rates['sheetmusic_per_song'] );
	}

	/**
	 * The owner's retail price for one song, in decimal currency
	 * units, or null when the owner has not priced songs yet (the
	 * shop is not offered for sale).
	 *
	 * @return float|null
	 */
	public static function retail_decimal() {
		$options = Mssm_Admin::get_options();
		$raw     = isset( $options['price_song'] ) ? (string) $options['price_song'] : '';
		return '' === $raw ? null : (float) $raw;
	}

	/**
	 * Retail price in the currency's minor units (what Stripe
	 * charges), or null when songs are not offered.
	 *
	 * @return int|null
	 */
	public static function retail_minor() {
		$decimal = self::retail_decimal();
		if ( null === $decimal ) {
			return null;
		}
		return self::to_minor_units( $decimal, self::currency() );
	}

	/**
	 * The owner's selling currency code.
	 *
	 * @return string
	 */
	public static function currency() {
		$options = Mssm_Admin::get_options();
		$code    = isset( $options['currency'] ) ? strtoupper( (string) $options['currency'] ) : 'USD';
		return isset( self::currencies()[ $code ] ) ? $code : 'USD';
	}

	/**
	 * Currencies the storefront can price and charge in (v1 list:
	 * common two-decimal and zero-decimal Stripe currencies).
	 *
	 * @return array code => label.
	 */
	public static function currencies() {
		return array(
			'USD' => 'US Dollar (USD)',
			'EUR' => 'Euro (EUR)',
			'GBP' => 'British Pound (GBP)',
			'CAD' => 'Canadian Dollar (CAD)',
			'AUD' => 'Australian Dollar (AUD)',
			'NZD' => 'New Zealand Dollar (NZD)',
			'CHF' => 'Swiss Franc (CHF)',
			'SEK' => 'Swedish Krona (SEK)',
			'NOK' => 'Norwegian Krone (NOK)',
			'DKK' => 'Danish Krone (DKK)',
			'PLN' => 'Polish Zloty (PLN)',
			'SGD' => 'Singapore Dollar (SGD)',
			'HKD' => 'Hong Kong Dollar (HKD)',
			'JPY' => 'Japanese Yen (JPY)',
			'KRW' => 'South Korean Won (KRW)',
		);
	}

	/**
	 * Zero-decimal currencies: their minor unit is the currency unit
	 * itself, so Stripe amounts are whole numbers.
	 *
	 * @return array
	 */
	public static function zero_decimal_currencies() {
		return array( 'JPY', 'KRW' );
	}

	/**
	 * Convert a decimal amount to minor units for a currency.
	 *
	 * @param float  $decimal  Amount in currency units.
	 * @param string $currency Currency code.
	 * @return int
	 */
	public static function to_minor_units( $decimal, $currency ) {
		if ( in_array( strtoupper( (string) $currency ), self::zero_decimal_currencies(), true ) ) {
			return (int) round( (float) $decimal );
		}
		return (int) round( (float) $decimal * 100 );
	}

	/**
	 * Convert minor units back to a decimal amount.
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency Currency code.
	 * @return float
	 */
	public static function from_minor_units( $minor, $currency ) {
		if ( in_array( strtoupper( (string) $currency ), self::zero_decimal_currencies(), true ) ) {
			return (float) $minor;
		}
		return (float) $minor / 100;
	}

	/**
	 * Format a decimal amount for display, with the currency symbol
	 * where one is unambiguous, the code otherwise.
	 *
	 * @param float  $decimal  Amount in currency units.
	 * @param string $currency Currency code (defaults to the owner's).
	 * @return string
	 */
	public static function format_money( $decimal, $currency = '' ) {
		$currency = '' !== $currency ? strtoupper( (string) $currency ) : self::currency();
		$symbols  = array(
			'USD' => '$',
			'CAD' => '$',
			'AUD' => '$',
			'NZD' => '$',
			'HKD' => '$',
			'SGD' => '$',
			'EUR' => '€',
			'GBP' => '£',
			'JPY' => '¥',
			'KRW' => '₩',
			'PLN' => 'zł',
		);
		$decimals = in_array( $currency, self::zero_decimal_currencies(), true ) ? 0 : 2;
		$number   = number_format( (float) $decimal, $decimals );
		if ( isset( $symbols[ $currency ] ) ) {
			return $symbols[ $currency ] . $number;
		}
		return $currency . ' ' . $number;
	}

	/**
	 * What one prepaid credit costs the owner, in their selling
	 * currency (owner-entered; credits load at 2.00 per credit —
	 * $40 first load (20 credits), then $10 increments, volume packs
	 * above that). Used only for the margin display — the
	 * service itself only ever sees credits.
	 *
	 * @return float
	 */
	public static function cost_per_credit() {
		$options = Mssm_Admin::get_options();
		$value   = isset( $options['cost_per_credit'] ) ? (float) $options['cost_per_credit'] : 2.0;
		return $value >= 0 ? $value : 2.0;
	}


	/**
	 * Wholesale cost of one song, in the owner's currency:
	 * per-song credits x cost per credit.
	 *
	 * @return float
	 */
	public static function wholesale_cost() {
		return self::credit_cost() * self::cost_per_credit();
	}

	/**
	 * The full margin picture for one song.
	 *
	 * @return array{credits:int, wholesale:float, retail:float|null, margin:float|null, below_cost:bool}
	 */
	public static function margin_row() {
		$credits   = self::credit_cost();
		$wholesale = $credits * self::cost_per_credit();
		$retail    = self::retail_decimal();
		$margin    = null === $retail ? null : $retail - $wholesale;
		return array(
			'credits'    => $credits,
			'wholesale'  => $wholesale,
			'retail'     => $retail,
			'margin'     => $margin,
			'below_cost' => null !== $margin && $margin < 0,
		);
	}

	/**
	 * Items the storefront can currently sell: the one per-song
	 * item, when the owner has priced it.
	 *
	 * @return array List of array( 'service' => 'sheetmusic' ).
	 */
	public static function offered_items() {
		if ( null === self::retail_decimal() ) {
			return array();
		}
		return array(
			array( 'service' => 'sheetmusic' ),
		);
	}

	/**
	 * Storefront open/closed state with plain-language reasons,
	 * shared by the storefront renderer, the setup checklist and
	 * the checkout endpoint so all three always agree.
	 *
	 * Open requires: Malvyn account connected, Stripe connected, a
	 * per-song price set, and this shelf's stock (read ONLY through
	 * Mssm_Stock) covering at least one song — the pause-on-empty
	 * guardrail. When the stock cannot even be read, the
	 * storefront fails closed.
	 *
	 * @return array{open:bool, reasons:string[]}
	 */
	public static function storefront_status() {
		$reasons = array();
		if ( ! Mssm_API::is_connected() ) {
			$reasons[] = __( 'The Malvyn account is not connected yet.', 'malvyn-sheet-music-storefront' );
		}
		if ( ! Mssm_Stripe::is_connected() ) {
			$reasons[] = __( 'Stripe is not connected yet, so visitors cannot pay.', 'malvyn-sheet-music-storefront' );
		}
		if ( ! self::offered_items() ) {
			$reasons[] = __( 'No per-song price is set yet.', 'malvyn-sheet-music-storefront' );
		}
		if ( Mssm_API::is_connected() ) {
			$balance = Mssm_Stock::balance();
			if ( is_wp_error( $balance ) ) {
				$reasons[] = __( 'The sheet-music shelf stock could not be read, so selling is paused.', 'malvyn-sheet-music-storefront' );
			} elseif ( ! Mssm_Stock::covers( self::credit_cost() ) ) {
				$reasons[] = __( 'Your sheet-music shelf is out of stock, so selling is paused until you load credits onto the shelf.', 'malvyn-sheet-music-storefront' );
			}
		}
		return array(
			'open'    => empty( $reasons ),
			'reasons' => $reasons,
		);
	}
}
