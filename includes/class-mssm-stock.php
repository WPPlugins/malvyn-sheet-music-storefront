<?php
/**
 * Shelf stock for Malvyn Sheet Music Storefront.
 *
 * Every Sell shelf carries its OWN balance — its own "pot" — with
 * its own $40 first load (Henry's ruling, 2026-12-04/05: every
 * shelf gets stocked; the universal balance serves the free /
 * creator plugins only). This class is the ONLY place in the
 * plugin that reads a stock balance: the pricing guardrail, the
 * pause-on-empty storefront status, and every admin stock display
 * go through here, never at the /account payload directly.
 *
 * Job submission and charging are server-side: POST /jobs draws
 * from the pot tied to the API key's shelf by the store. What this
 * class governs is everything the plugin itself decides — what it
 * displays as the shelf's stock, and every pause / allow decision.
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The single shelf-pot balance integration point for this plugin.
 */
class Mssm_Stock {

	/**
	 * This shelf's key in the account payload's shelf section. The
	 * store's shelf rails are a general mechanism keyed by shelf;
	 * this plugin's shelf is "sheetmusic".
	 */
	const SHELF_KEY = MSSM_SHELF_KEY;

	/**
	 * The shelf's current credit balance.
	 *
	 * @return int|WP_Error Balance in credits, or WP_Error when the
	 *                      account cannot be read at all. A readable
	 *                      account whose payload carries NO shelf
	 *                      section for this shelf reports 0 — see
	 *                      the no-fallback rule at the switch below.
	 */
	public static function balance() {
		$account = Mssm_Admin::get_account_cached();
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		if ( ! is_array( $account ) ) {
			return 0;
		}

		// ============================================================
		// SHELF-POT BALANCE — THE ONE SWITCH
		// ============================================================
		// (a) This is the single integration point for this shelf's
		//     pot. Every balance read in the plugin flows through
		//     Mssm_Stock::balance(); the extraction below is the
		//     ONLY line-set that knows the payload's shape.
		// (b) The store rails for shelf pots are being built as a
		//     general mechanism and will land as an addendum in
		//     API-CONTRACT.md. When that addendum lands, alignment
		//     means changing the extraction at the marked line(s)
		//     below ONLY — no other file in this plugin changes.
		// (c) Job submission / charging itself is server-side:
		//     POST /jobs draws from the pot tied to the key / shelf
		//     by the store. This plugin-side switch governs what
		//     the plugin DISPLAYS as shelf stock and every pause /
		//     allow decision it makes.
		// (d) NO FALLBACK: if the shelf section is absent from the
		//     payload, balance() reports 0 (unavailable — the shop
		//     stays paused) rather than falling back to the
		//     account's universal balance_credits. That rule is
		//     deliberate: a shelf must never quietly spend or
		//     display the universal pot as its own stock.
		//
		// Assumed shelf-pot payload shape (until the addendum):
		//   $account['shelves']['sheetmusic']['balance_credits']
		// ALIGNED to API-CONTRACT.md Addendum v1.2 (landed
		// 2026-12-05): registry shelf id "sheetmusic", family
		// "sell_sheetmusic"; the payload shape matched this
		// extraction as assumed. The sheetmusic shelf is DISABLED
		// in the current rails build, so until it is enabled the
		// payload carries no entry for it and this method reports
		// 0 — the shop stays paused, by design.
		// >>> THE SWITCH — shelf balance extraction <<<
		$balance = isset( $account['shelves'][ self::SHELF_KEY ]['balance_credits'] )
			? (int) $account['shelves'][ self::SHELF_KEY ]['balance_credits']
			: 0;
		// >>> END OF THE SWITCH <<<
		// ============================================================

		return $balance;
	}

	/**
	 * Whether this shelf's stock covers a credit amount (one song,
	 * normally). Fails closed: when the balance cannot be read, the
	 * shelf covers nothing and the storefront pauses rather than
	 * selling blind.
	 *
	 * @param int $credits Credit cost to cover.
	 * @return bool
	 */
	public static function covers( $credits ) {
		$balance = self::balance();
		if ( is_wp_error( $balance ) ) {
			return false;
		}
		return $balance >= (int) $credits;
	}

	/**
	 * Whether the account payload carries a shelf section for this
	 * shelf at all. Admin copy uses this to tell the owner plainly
	 * that their shelf is not stocked yet (as opposed to stocked
	 * and empty) — the balance is 0 either way, and the shop stays
	 * paused either way.
	 *
	 * @return bool|null True/false when the account was read, null
	 *                   when it could not be read.
	 */
	public static function shelf_present() {
		$account = Mssm_Admin::get_account_cached();
		if ( is_wp_error( $account ) || ! is_array( $account ) ) {
			return null;
		}
		return isset( $account['shelves'][ self::SHELF_KEY ] ) && is_array( $account['shelves'][ self::SHELF_KEY ] );
	}
}
