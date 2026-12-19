<?php
/**
 * Admin for Malvyn Sheet Music Storefront.
 *
 * Three screens under one menu:
 *  - Setup: the guided five-step checklist — connect the Malvyn
 *    account, load credits onto this shop's SHEET-MUSIC SHELF
 *    (its own separate balance; the first shelf load is $40 = 20
 *    credits = 4 songs), dress the shop with sample sheets (the
 *    free sample pack slot), set the per-song price, then connect
 *    Stripe and open the shop. It reads live state and says
 *    plainly what is missing; the storefront cannot open until
 *    the prerequisites are met.
 *  - Settings: the connection, the owner's Stripe keys, the
 *    per-song retail price with the wholesale-cost and margin
 *    display, the sample-sheet slot, and the storefront's design
 *    controls.
 *  - Sales: rendered by Mssm_Jobs.
 *
 * Every stock/balance figure on these screens comes through
 * Mssm_Stock — the shelf pot is never read off the /account
 * payload anywhere else.
 *
 * @package Malvyn_Sell_AI_Sheet_Music
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings, setup checklist, and admin-side helpers.
 */
class Mssm_Admin {

	/**
	 * Transient key for the cached account payload (balance display).
	 */
	const ACCOUNT_TRANSIENT = 'mssm_account_cache';

	/**
	 * Default option values.
	 *
	 * @return array
	 */
	public static function default_options() {
		return array(
			'api_key'               => '',
			'api_base_url'          => MSSM_DEFAULT_API_BASE,
			'stripe_mode'           => 'test',
			'stripe_test_publishable' => '',
			'stripe_test_secret'    => '',
			'stripe_live_publishable' => '',
			'stripe_live_secret'    => '',
			'currency'              => 'USD',
			'cost_per_credit'       => '2.00',
			'price_song'            => '',
			'sample_attachments'    => '',
			'closed_message'        => __( 'Sheet music is temporarily unavailable. Please check back soon.', 'malvyn-sheet-music-storefront' ),
			'accent_color'          => '#3858e9',
			'button_label'          => __( 'Create my sheet music', 'malvyn-sheet-music-storefront' ),
			'layout'                => 'standard',
		);
	}

	/**
	 * Merged settings (stored values over defaults).
	 *
	 * @return array
	 */
	public static function get_options() {
		$stored = get_option( MSSM_OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::default_options(), $stored );
	}

	/**
	 * Register admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_mssm_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_mssm_test_stripe', array( __CLASS__, 'ajax_test_stripe' ) );
		add_action( 'updated_option', array( __CLASS__, 'maybe_clear_account_cache' ) );
	}

	/**
	 * Top-level menu (Setup checklist as the landing screen) plus
	 * Settings and Sales submenus. (Sales is rendered by Mssm_Jobs.)
	 */
	public static function register_menu() {
		add_menu_page(
			__( 'Malvyn Sheet Music Storefront', 'malvyn-sheet-music-storefront' ),
			__( 'Sheet Music Storefront', 'malvyn-sheet-music-storefront' ),
			'manage_options',
			'malvyn-sheet-music-storefront',
			array( __CLASS__, 'render_setup_page' ),
			'dashicons-store',
			58
		);
		add_submenu_page(
			'malvyn-sheet-music-storefront',
			__( 'Setup — Malvyn Sheet Music Storefront', 'malvyn-sheet-music-storefront' ),
			__( 'Setup', 'malvyn-sheet-music-storefront' ),
			'manage_options',
			'malvyn-sheet-music-storefront',
			array( __CLASS__, 'render_setup_page' )
		);
		add_submenu_page(
			'malvyn-sheet-music-storefront',
			__( 'Settings — Malvyn Sheet Music Storefront', 'malvyn-sheet-music-storefront' ),
			__( 'Settings', 'malvyn-sheet-music-storefront' ),
			'manage_options',
			'malvyn-sheet-music-storefront-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Register the single options array with the Settings API.
	 */
	public static function register_settings() {
		register_setting(
			'mssm_settings_group',
			MSSM_OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_options' ),
				'default'           => self::default_options(),
			)
		);

		add_settings_section(
			'mssm_connection',
			__( 'Step 1 — Your Malvyn account (the fuel)', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'render_connection_section' ),
			'malvyn-sheet-music-storefront'
		);
		add_settings_field(
			'mssm_api_key',
			__( 'API key', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_api_key' ),
			'malvyn-sheet-music-storefront',
			'mssm_connection'
		);
		add_settings_field(
			'mssm_api_base_url',
			__( 'Service address', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_api_base_url' ),
			'malvyn-sheet-music-storefront',
			'mssm_connection'
		);

		add_settings_section(
			'mssm_samples',
			__( 'Step 3 — Sample sheets for your shop window', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'render_samples_section' ),
			'malvyn-sheet-music-storefront'
		);
		add_settings_field(
			'mssm_sample_attachments',
			__( 'Sample sheet files', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_sample_attachments' ),
			'malvyn-sheet-music-storefront',
			'mssm_samples'
		);

		add_settings_section(
			'mssm_pricing',
			__( 'Step 4 — Your price', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'render_pricing_section' ),
			'malvyn-sheet-music-storefront'
		);
		add_settings_field(
			'mssm_currency',
			__( 'Selling currency', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_currency' ),
			'malvyn-sheet-music-storefront',
			'mssm_pricing'
		);
		add_settings_field(
			'mssm_cost_per_credit',
			__( 'Your cost per credit', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_cost_per_credit' ),
			'malvyn-sheet-music-storefront',
			'mssm_pricing'
		);
		add_settings_field(
			'mssm_price_song',
			__( 'Sheet music — price per song', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_price_song' ),
			'malvyn-sheet-music-storefront',
			'mssm_pricing'
		);

		add_settings_section(
			'mssm_payments',
			__( 'Step 5 — Your Stripe account (the till)', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'render_payments_section' ),
			'malvyn-sheet-music-storefront'
		);
		add_settings_field(
			'mssm_stripe_mode',
			__( 'Key mode', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_stripe_mode' ),
			'malvyn-sheet-music-storefront',
			'mssm_payments'
		);
		add_settings_field(
			'mssm_stripe_test_keys',
			__( 'Test keys', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_stripe_test_keys' ),
			'malvyn-sheet-music-storefront',
			'mssm_payments'
		);
		add_settings_field(
			'mssm_stripe_live_keys',
			__( 'Live keys', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_stripe_live_keys' ),
			'malvyn-sheet-music-storefront',
			'mssm_payments'
		);

		add_settings_section(
			'mssm_storefront',
			__( 'Storefront design', 'malvyn-sheet-music-storefront' ),
			'__return_false',
			'malvyn-sheet-music-storefront'
		);
		add_settings_field(
			'mssm_closed_message',
			__( 'Paused message', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_closed_message' ),
			'malvyn-sheet-music-storefront',
			'mssm_storefront'
		);
		add_settings_field(
			'mssm_accent_color',
			__( 'Accent colour', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_accent_color' ),
			'malvyn-sheet-music-storefront',
			'mssm_storefront'
		);
		add_settings_field(
			'mssm_button_label',
			__( 'Action button label', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_button_label' ),
			'malvyn-sheet-music-storefront',
			'mssm_storefront'
		);
		add_settings_field(
			'mssm_layout',
			__( 'Layout', 'malvyn-sheet-music-storefront' ),
			array( __CLASS__, 'field_layout' ),
			'malvyn-sheet-music-storefront',
			'mssm_storefront'
		);
	}

	/**
	 * Sanitize one money field: empty stays empty (item not offered);
	 * otherwise a non-negative amount with two decimals.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	protected static function sanitize_money( $value ) {
		if ( ! isset( $value ) || '' === trim( (string) $value ) ) {
			return '';
		}
		$amount = (float) $value;
		if ( $amount < 0 ) {
			// A negative price is a typo, not a giveaway: treat the
			// item as not offered rather than priced at zero.
			return '';
		}
		return number_format( $amount, 2, '.', '' );
	}

	/**
	 * Sanitize the whole options array on save.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array
	 */
	public static function sanitize_options( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::default_options();
		$clean    = $defaults;

		$clean['api_key'] = isset( $input['api_key'] ) ? sanitize_text_field( trim( (string) $input['api_key'] ) ) : '';

		$base = isset( $input['api_base_url'] ) ? esc_url_raw( trim( (string) $input['api_base_url'] ) ) : '';
		$clean['api_base_url'] = '' !== $base ? untrailingslashit( $base ) : $defaults['api_base_url'];

		$mode = isset( $input['stripe_mode'] ) ? (string) $input['stripe_mode'] : '';
		$clean['stripe_mode'] = 'live' === $mode ? 'live' : 'test';

		foreach ( array( 'stripe_test_publishable', 'stripe_test_secret', 'stripe_live_publishable', 'stripe_live_secret' ) as $key_field ) {
			$clean[ $key_field ] = isset( $input[ $key_field ] ) ? sanitize_text_field( trim( (string) $input[ $key_field ] ) ) : '';
		}

		$currency = isset( $input['currency'] ) ? strtoupper( (string) $input['currency'] ) : '';
		$clean['currency'] = isset( Mssm_Pricing::currencies()[ $currency ] ) ? $currency : 'USD';

		$cost = isset( $input['cost_per_credit'] ) ? (float) $input['cost_per_credit'] : 2.0;
		$clean['cost_per_credit'] = number_format( max( 0, $cost ), 2, '.', '' );

		$clean['price_song'] = self::sanitize_money( isset( $input['price_song'] ) ? $input['price_song'] : '' );

		// Sample slot: a comma-separated list of Media Library
		// attachment IDs. IDs only — the files themselves stay in
		// the owner's library.
		$sample_ids = array();
		if ( isset( $input['sample_attachments'] ) ) {
			foreach ( explode( ',', (string) $input['sample_attachments'] ) as $piece ) {
				$id = absint( trim( $piece ) );
				if ( $id ) {
					$sample_ids[] = $id;
				}
			}
		}
		$clean['sample_attachments'] = implode( ', ', $sample_ids );

		$closed = isset( $input['closed_message'] ) ? sanitize_textarea_field( (string) $input['closed_message'] ) : '';
		$clean['closed_message'] = '' !== $closed ? $closed : $defaults['closed_message'];

		$color = isset( $input['accent_color'] ) ? sanitize_hex_color( (string) $input['accent_color'] ) : null;
		$clean['accent_color'] = $color ? $color : $defaults['accent_color'];

		$label = isset( $input['button_label'] ) ? sanitize_text_field( (string) $input['button_label'] ) : '';
		$clean['button_label'] = '' !== $label ? $label : $defaults['button_label'];

		$layout = isset( $input['layout'] ) ? (string) $input['layout'] : '';
		$clean['layout'] = in_array( $layout, array( 'standard', 'compact' ), true ) ? $layout : 'standard';

		delete_transient( self::ACCOUNT_TRANSIENT );
		return $clean;
	}

	/**
	 * Clear the cached account when our options change (key edits).
	 *
	 * @param string $option Option name that was updated.
	 */
	public static function maybe_clear_account_cache( $option ) {
		if ( MSSM_OPTION_KEY === $option ) {
			delete_transient( self::ACCOUNT_TRANSIENT );
		}
	}

	/**
	 * Enqueue admin assets on our screens only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_assets( $hook ) {
		$ours = array(
			'toplevel_page_malvyn-sheet-music-storefront',
			'sell-ai-sheet-music_page_malvyn-sheet-music-storefront-settings',
			'sell-ai-sheet-music_page_malvyn-sheet-music-storefront-sales',
		);
		if ( ! in_array( $hook, $ours, true ) ) {
			return;
		}
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_enqueue_style(
			'mssm-admin',
			MSSM_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			MSSM_VERSION
		);
		wp_enqueue_script(
			'mssm-admin',
			MSSM_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery', 'wp-color-picker' ),
			MSSM_VERSION,
			true
		);

		// Live rate for the margin calculator.
		$row               = Mssm_Pricing::margin_row();
		$items             = array(
			'song' => array(
				'credits' => $row['credits'],
			),
		);
		wp_localize_script(
			'mssm-admin',
			'mssmAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'mssm_admin_nonce' ),
				'items'   => $items,
				'strings' => array(
					'testing'    => __( 'Testing…', 'malvyn-sheet-music-storefront' ),
					'failed'     => __( 'Connection test failed.', 'malvyn-sheet-music-storefront' ),
					'belowCost'  => __( 'Below your cost — you would lose money on every sale at this price.', 'malvyn-sheet-music-storefront' ),
				),
			)
		);
	}

	/**
	 * Account payload, cached in a transient for five minutes so the
	 * admin screens and the balance guardrail don't call the service
	 * on every page load.
	 *
	 * @param bool $force_refresh Skip the cache and call the service.
	 * @return array|WP_Error
	 */
	public static function get_account_cached( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_transient( self::ACCOUNT_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$account = Mssm_API::get_account();
		if ( ! is_wp_error( $account ) ) {
			set_transient( self::ACCOUNT_TRANSIENT, $account, 5 * MINUTE_IN_SECONDS );
		}
		return $account;
	}

	/**
	 * AJAX: test the saved Malvyn key and report account + balance.
	 * Administrators only, nonce checked.
	 */
	public static function ajax_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'malvyn-sheet-music-storefront' ) ), 403 );
		}
		check_ajax_referer( 'mssm_admin_nonce', 'nonce' );

		$account = self::get_account_cached( true );
		if ( is_wp_error( $account ) ) {
			wp_send_json_error( array( 'message' => $account->get_error_message() ) );
		}
		$balance = Mssm_Stock::balance();
		wp_send_json_success(
			array(
				'account_name'    => isset( $account['account_name'] ) ? (string) $account['account_name'] : '',
				'balance_credits' => is_wp_error( $balance ) ? 0 : (int) $balance,
				'shelf_key'       => MSSM_SHELF_KEY,
			)
		);
	}

	/**
	 * AJAX: test the saved Stripe secret key (active mode) against
	 * the owner's own Stripe account. Administrators only.
	 */
	public static function ajax_test_stripe() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'malvyn-sheet-music-storefront' ) ), 403 );
		}
		check_ajax_referer( 'mssm_admin_nonce', 'nonce' );

		$account = Mssm_Stripe::test_connection();
		if ( is_wp_error( $account ) ) {
			wp_send_json_error( array( 'message' => $account->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'account_id'   => isset( $account['id'] ) ? (string) $account['id'] : '',
				'display_name' => isset( $account['business_profile']['name'] ) ? (string) $account['business_profile']['name'] : ( isset( $account['email'] ) ? (string) $account['email'] : '' ),
				'mode'         => Mssm_Stripe::mode(),
			)
		);
	}

	/**
	 * Sample attachment IDs from the sample-slot option.
	 *
	 * @return int[]
	 */
	public static function sample_attachment_ids() {
		$options = self::get_options();
		$ids     = array();
		foreach ( explode( ',', (string) $options['sample_attachments'] ) as $piece ) {
			$id = absint( trim( $piece ) );
			if ( $id ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * The sample sheets dressing the shop window: the owner's
	 * sample attachments, resolved to title + URL, in the order
	 * the owner listed them. Empty until the owner adds samples —
	 * the slot renders nothing (and promises nothing) before then.
	 *
	 * @return array List of array( 'attachment_id', 'title', 'url' ).
	 */
	public static function sample_files() {
		$out = array();
		foreach ( self::sample_attachment_ids() as $id ) {
			$url = wp_get_attachment_url( $id );
			if ( ! $url ) {
				continue;
			}
			$post  = get_post( $id );
			$out[] = array(
				'attachment_id' => $id,
				'title'         => $post ? (string) $post->post_title : '',
				'url'           => (string) $url,
			);
		}
		return $out;
	}

	/**
	 * Whether WooCommerce is active on this site. Detected for the
	 * setup checklist: in this version payments run through the
	 * owner's directly connected Stripe account (see the readme
	 * FAQ); the detection is reported honestly, not hidden.
	 *
	 * @return bool
	 */
	public static function woocommerce_active() {
		if ( class_exists( 'WooCommerce' ) ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( 'woocommerce/woocommerce.php' );
	}

	/**
	 * Whether any published content carries the storefront
	 * (shortcode or block), for the setup checklist's last step.
	 *
	 * @return bool
	 */
	public static function storefront_placed() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one cached checklist lookup; content search has no WP_Query equivalent for raw shortcode text.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish','private') AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 1",
				'%[malvyn_sell_ai_sheet_music%',
				'%malvyn-sell-ai-sheet-music/storefront%'
			)
		);
		return null !== $found;
	}

	// -----------------------------------------------------------------
	// Setup checklist
	// -----------------------------------------------------------------

	/**
	 * The Setup screen: storefront status plus the five guided
	 * steps with their live states, in the ruled order: connect,
	 * stock the shelf, dress the shop with sample sheets, set the
	 * price, then Stripe and open.
	 */
	public static function render_setup_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'malvyn-sheet-music-storefront' ) );
		}
		$settings_url = admin_url( 'admin.php?page=malvyn-sheet-music-storefront-settings' );
		$status       = Mssm_Pricing::storefront_status();
		$account      = Mssm_API::is_connected() ? self::get_account_cached() : null;
		$balance      = Mssm_API::is_connected() ? Mssm_Stock::balance() : null;
		$shelf_stock  = is_int( $balance ) ? $balance : null;

		$step1_done = Mssm_API::is_connected() && is_array( $account );
		$step2_done = null !== $shelf_stock && Mssm_Stock::covers( Mssm_Pricing::credit_cost() );
		$step3_done = (bool) self::sample_files();
		$step4_done = (bool) Mssm_Pricing::offered_items();
		$step5_done = Mssm_Stripe::is_connected() && self::storefront_placed();
		?>
		<div class="wrap mssm-setup">
			<h1><?php esc_html_e( 'Malvyn Sheet Music Storefront — Setup', 'malvyn-sheet-music-storefront' ); ?></h1>
			<p class="mssm-intro"><?php esc_html_e( 'This plugin puts a sheet-music shop on your site: your visitors upload a song recording and pay you, our studio notation engine writes the song down against your prepaid sheet-music shelf credits, and the visitor receives a lead sheet (PDF), MusicXML and MIDI on your site. Two prerequisites run the whole thing — the credits on your sheet-music shelf are the fuel, and your own Stripe account is the till. You are the merchant: visitor payments, refunds and customer care are yours; transcription and credit refunds are the service\'s.', 'malvyn-sheet-music-storefront' ); ?></p>

			<div class="mssm-status-panel <?php echo $status['open'] ? 'mssm-open' : 'mssm-paused'; ?>">
				<?php if ( $status['open'] ) : ?>
					<p><strong><?php esc_html_e( 'Your shop is OPEN.', 'malvyn-sheet-music-storefront' ); ?></strong>
					<?php
					printf(
						/* translators: %d: shelf stock in credits. */
						esc_html__( 'Sheet-music shelf stock: %d credits. Selling pauses automatically when the shelf cannot cover a song.', 'malvyn-sheet-music-storefront' ),
						(int) $shelf_stock
					);
					?>
					</p>
				<?php else : ?>
					<p><strong><?php esc_html_e( 'Your shop is PAUSED.', 'malvyn-sheet-music-storefront' ); ?></strong> <?php esc_html_e( 'Visitors see your paused message instead of a checkout. To open:', 'malvyn-sheet-music-storefront' ); ?></p>
					<ul>
						<?php foreach ( $status['reasons'] as $reason ) : ?>
							<li><?php echo esc_html( $reason ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>

			<ol class="mssm-checklist">
				<li class="<?php echo $step1_done ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '1. Connect your Malvyn account', 'malvyn-sheet-music-storefront' ); ?></h2>
					<?php if ( $step1_done ) : ?>
						<p>
							<?php
							printf(
								/* translators: %s: account name. */
								esc_html__( 'Connected: %s.', 'malvyn-sheet-music-storefront' ),
								esc_html( isset( $account['account_name'] ) ? (string) $account['account_name'] : '' )
							);
							?>
						</p>
					<?php else : ?>
						<p><?php esc_html_e( 'Paste your API key in Settings, save, and press Test connection. Use a key issued for this shop: the key is tied to this shop\'s sheet-music shelf, and songs are drawn from that shelf.', 'malvyn-sheet-music-storefront' ); ?></p>
					<?php endif; ?>
					<p><a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'malvyn-sheet-music-storefront' ); ?></a>
					<a class="button" href="https://store.malvyn.ai/?family=sell_sheetmusic" target="_blank" rel="noopener"><?php esc_html_e( 'Your Malvyn account', 'malvyn-sheet-music-storefront' ); ?></a></p>
				</li>
				<li class="<?php echo $step2_done ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '2. Load credits — stock your sheet-music shelf', 'malvyn-sheet-music-storefront' ); ?></h2>
					<?php if ( $step2_done ) : ?>
						<p>
							<?php
							printf(
								/* translators: %d: shelf stock in credits. */
								esc_html__( 'Shelf stock: %d credits. Every song a visitor buys draws 5 credits from this shelf, and selling pauses on its own when the shelf cannot cover a song.', 'malvyn-sheet-music-storefront' ),
								(int) $shelf_stock
							);
							?>
						</p>
					<?php elseif ( $step1_done ) : ?>
						<p><strong><?php esc_html_e( 'Your sheet-music shelf is empty.', 'malvyn-sheet-music-storefront' ); ?></strong> <?php esc_html_e( 'Each Sell shelf carries its own balance, stocked separately: the first load for this shelf is $40 — 20 credits, which is 4 songs of stock. Credits are good for 12 months from purchase.', 'malvyn-sheet-music-storefront' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'Once your account is connected (step 1), stock this shelf: the first load is $40 — 20 credits, which is 4 songs of stock. Each shelf is stocked separately, with its own balance. Credits are good for 12 months from purchase.', 'malvyn-sheet-music-storefront' ); ?></p>
					<?php endif; ?>
					<p><a class="button" href="https://store.malvyn.ai/?family=sell_sheetmusic" target="_blank" rel="noopener"><?php esc_html_e( 'Load credits', 'malvyn-sheet-music-storefront' ); ?></a></p>
				</li>
				<li class="<?php echo $step3_done ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '3. Dress your shop with sample sheets', 'malvyn-sheet-music-storefront' ); ?></h2>
					<p><?php esc_html_e( 'A new shop opens empty — a form with nothing to look at. Dress it with sample finished lead sheets: when the free sample pack for this shelf arrives in your account, add its files to your Media Library and list them in Settings (Step 3 — Sample sheets), and they appear in the samples area of your storefront, showing visitors exactly what a finished song looks like before they buy.', 'malvyn-sheet-music-storefront' ); ?>
					<?php if ( $step3_done ) {
						esc_html_e( 'Your samples are showing in the storefront.', 'malvyn-sheet-music-storefront' );
					} ?>
					</p>
					<p><a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'malvyn-sheet-music-storefront' ); ?></a></p>
				</li>
				<li class="<?php echo $step4_done ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '4. Set your price', 'malvyn-sheet-music-storefront' ); ?></h2>
					<p><?php esc_html_e( 'You set the one retail price per song; the pricing screen shows your wholesale credit cost beside it, with your margin — and warns you before a price goes live below your cost.', 'malvyn-sheet-music-storefront' ); ?>
					<?php if ( $step4_done ) {
						esc_html_e( 'Your per-song price is live.', 'malvyn-sheet-music-storefront' );
					} ?>
					</p>
					<p><a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'malvyn-sheet-music-storefront' ); ?></a></p>
				</li>
				<li class="<?php echo $step5_done ? 'done' : 'todo'; ?>">
					<h2><?php esc_html_e( '5. Connect Stripe and open your shop', 'malvyn-sheet-music-storefront' ); ?></h2>
					<p>
					<?php if ( Mssm_Stripe::is_connected() ) : ?>
						<?php
						printf(
							/* translators: %s: key mode, test or live. */
							esc_html__( 'Stripe keys saved (%s mode). Visitor payments go directly into this account.', 'malvyn-sheet-music-storefront' ),
							esc_html( Mssm_Stripe::mode() )
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'You will need your own Stripe account to sell. Opening a Stripe account is free and takes a few minutes. In Settings, paste your Stripe publishable and secret keys (test keys first, if you like) — you will find them in your Stripe dashboard. Visitors pay you through your own Stripe account — the plugin never touches their money.', 'malvyn-sheet-music-storefront' ); ?>
					<?php endif; ?>
					</p>
					<?php if ( self::woocommerce_active() ) : ?>
						<p class="mssm-note"><?php esc_html_e( 'WooCommerce is active on this site — noted. In this version of the plugin, storefront payments run through the Stripe account you connect here, not through WooCommerce checkout. WooCommerce checkout integration is planned for a later version.', 'malvyn-sheet-music-storefront' ); ?></p>
					<?php endif; ?>
					<p><?php esc_html_e( 'Then place the storefront: add the Malvyn Sheet Music Storefront block to any page, or use the [malvyn_sell_ai_sheet_music] shortcode. That page is your shopfront — it is also where visitors land to download their finished sheet music.', 'malvyn-sheet-music-storefront' ); ?>
					<?php if ( self::storefront_placed() ) {
						esc_html_e( 'The storefront was found on a published page.', 'malvyn-sheet-music-storefront' );
					} ?>
					</p>
					<p><a class="button" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Open Settings', 'malvyn-sheet-music-storefront' ); ?></a></p>
				</li>
			</ol>
		</div>
		<?php
	}

	// -----------------------------------------------------------------
	// Settings page rendering
	// -----------------------------------------------------------------

	/**
	 * The settings page.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'malvyn-sheet-music-storefront' ) );
		}
		$options = self::get_options();
		?>
		<div class="wrap mssm-settings">
			<h1><?php esc_html_e( 'Malvyn Sheet Music Storefront — Settings', 'malvyn-sheet-music-storefront' ); ?></h1>
			<?php self::render_balance_panel( $options ); ?>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'mssm_settings_group' );
				do_settings_sections( 'malvyn-sheet-music-storefront' );
				submit_button();
				?>
			</form>
			<p class="mssm-privacy-note">
				<?php esc_html_e( 'How it works: a visitor pays you through your own Stripe account. Only after Stripe confirms the payment does this plugin send the song to the Malvyn service, spending credits from your sheet-music shelf. The finished lead sheet (PDF), MusicXML and MIDI files are downloaded into this site\'s Media Library and the visitor downloads them through a private link. If a transcription fails, its credits return to your shelf in full, automatically — and the sale is flagged in your Sales list, because refunding the visitor is yours to do, from your Stripe dashboard.', 'malvyn-sheet-music-storefront' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Connection status + live balance panel above the form.
	 *
	 * @param array $options Current options.
	 */
	protected static function render_balance_panel( $options ) {
		?>
		<div class="mssm-balance-panel">
			<?php if ( ! Mssm_API::is_connected() ) : ?>
				<p><strong><?php esc_html_e( 'Malvyn account not connected yet.', 'malvyn-sheet-music-storefront' ); ?></strong>
				<?php esc_html_e( 'Paste your API key below and save, then test the connection.', 'malvyn-sheet-music-storefront' ); ?></p>
			<?php else : ?>
				<?php
				$account = self::get_account_cached();
				if ( is_wp_error( $account ) ) :
					?>
					<p><strong><?php esc_html_e( 'Connected key saved, but the service could not be reached:', 'malvyn-sheet-music-storefront' ); ?></strong>
					<?php echo esc_html( $account->get_error_message() ); ?></p>
				<?php else : ?>
					<?php $shelf_balance = Mssm_Stock::balance(); ?>
					<p>
						<strong><?php esc_html_e( 'Account:', 'malvyn-sheet-music-storefront' ); ?></strong>
						<?php echo esc_html( isset( $account['account_name'] ) ? (string) $account['account_name'] : '' ); ?>
						&nbsp;·&nbsp;
						<strong><?php esc_html_e( 'Sheet-music shelf stock:', 'malvyn-sheet-music-storefront' ); ?></strong>
						<?php
						printf(
							/* translators: %d: shelf stock in credits. */
							esc_html__( '%d credits', 'malvyn-sheet-music-storefront' ),
							is_wp_error( $shelf_balance ) ? 0 : (int) $shelf_balance
						);
						?>
					</p>
					<?php if ( false === Mssm_Stock::shelf_present() ) : ?>
						<p class="mssm-rates"><?php esc_html_e( 'This account has no sheet-music shelf yet — stock the shelf (Setup step 2) before the shop can open. Shelf stock is separate from any other balance on the account.', 'malvyn-sheet-music-storefront' ); ?></p>
					<?php endif; ?>
					<p class="mssm-rates">
						<?php
						printf(
							/* translators: %d: Sheet Music rate in credits per song. */
							esc_html__( 'Sheet Music rate: %d credits per song, flat — one price for any recording up to 6 minutes (10 MB). A failed job is refunded in full, automatically.', 'malvyn-sheet-music-storefront' ),
							(int) Mssm_Pricing::credit_cost()
						);
						?>
					</p>
				<?php endif; ?>
				<p>
					<button type="button" class="button" id="mssm-test-connection"><?php esc_html_e( 'Test connection', 'malvyn-sheet-music-storefront' ); ?></button>
					<span id="mssm-test-result" role="status" aria-live="polite"></span>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Intro text for the samples section: the free sample pack
	 * slot that dresses the shop window.
	 */
	public static function render_samples_section() {
		echo '<p>' . esc_html__( 'The sample sheets that dress your shop window. Add finished sample lead sheets to your Media Library — the free sample pack for this shelf is the place to start — then list their attachment IDs here, separated by commas. The storefront shows them in its samples area, so visitors can see a finished song before they buy. Leave empty and the samples area simply does not appear.', 'malvyn-sheet-music-storefront' ) . '</p>';
		$samples = self::sample_files();
		if ( $samples ) {
			echo '<ul class="mssm-sample-list">';
			foreach ( $samples as $sample ) {
				printf(
					'<li><a href="%1$s" target="_blank" rel="noopener">%2$s</a> (#%3$d)</li>',
					esc_url( $sample['url'] ),
					esc_html( '' !== $sample['title'] ? $sample['title'] : $sample['url'] ),
					(int) $sample['attachment_id']
				);
			}
			echo '</ul>';
		}
	}

	/**
	 * Sample attachment IDs field.
	 */
	public static function field_sample_attachments() {
		$options = self::get_options();
		printf(
			'<input type="text" class="regular-text" name="%1$s[sample_attachments]" value="%2$s" placeholder="123, 124, 125" />',
			esc_attr( MSSM_OPTION_KEY ),
			esc_attr( $options['sample_attachments'] )
		);
		echo '<p class="description">' . esc_html__( 'Media Library attachment IDs of your sample sheet files (PDFs work best), separated by commas. You can see an attachment\'s ID in its Media Library details.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Intro text for the connection section.
	 */
	public static function render_connection_section() {
		echo '<p>' . esc_html__( 'Connect this site to your Malvyn account with an API key. Keys are created and revoked in your account on the service; keep this key private — it spends your credits. This shop sells from its own sheet-music shelf: stock the shelf first, and your storefront draws against that shelf\'s balance.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * API key field.
	 */
	public static function field_api_key() {
		$options = self::get_options();
		printf(
			'<input type="password" class="regular-text" name="%1$s[api_key]" value="%2$s" autocomplete="off" spellcheck="false" />',
			esc_attr( MSSM_OPTION_KEY ),
			esc_attr( $options['api_key'] )
		);
		echo '<p class="description">' . esc_html__( 'Stored in this site\'s options, visible only to administrators.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Service address field (advanced; rarely changed).
	 */
	public static function field_api_base_url() {
		$options = self::get_options();
		printf(
			'<input type="url" class="regular-text" name="%1$s[api_base_url]" value="%2$s" spellcheck="false" />',
			esc_attr( MSSM_OPTION_KEY ),
			esc_attr( $options['api_base_url'] )
		);
		echo '<p class="description">' . esc_html__( 'Leave this at the default unless you have been given a different service address.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Intro text for the payments section, including the Stripe
	 * test button and the WooCommerce note.
	 */
	public static function render_payments_section() {
		echo '<p>' . esc_html__( 'Your visitors pay YOU. Connect your own Stripe account here — the plugin creates a Stripe Checkout for each purchase with these keys and confirms the payment with Stripe before any generation starts. This plugin never sees or holds visitor money. Start with test keys, run a test purchase, then switch to live keys when you are ready to sell.', 'malvyn-sheet-music-storefront' ) . '</p>';
		if ( self::woocommerce_active() ) {
			echo '<p class="mssm-note">' . esc_html__( 'WooCommerce is active on this site — noted for the checklist. In this version, storefront payments run through the Stripe keys below, not through WooCommerce checkout; WooCommerce checkout integration is planned for a later version.', 'malvyn-sheet-music-storefront' ) . '</p>';
		}
		?>
		<p>
			<button type="button" class="button" id="mssm-test-stripe"><?php esc_html_e( 'Test Stripe connection', 'malvyn-sheet-music-storefront' ); ?></button>
			<span id="mssm-stripe-test-result" role="status" aria-live="polite"></span>
		</p>
		<?php
	}

	/**
	 * Stripe key mode select.
	 */
	public static function field_stripe_mode() {
		$options = self::get_options();
		printf( '<select name="%s[stripe_mode]">', esc_attr( MSSM_OPTION_KEY ) );
		foreach ( array(
			'test' => __( 'Test keys', 'malvyn-sheet-music-storefront' ),
			'live' => __( 'Live keys', 'malvyn-sheet-music-storefront' ),
		) as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $options['stripe_mode'], $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Which key pair the storefront charges with. Test mode never moves real money.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * One publishable + secret key pair.
	 *
	 * @param string $mode 'test' or 'live'.
	 */
	protected static function field_stripe_keys( $mode ) {
		$options = self::get_options();
		foreach ( array(
			'publishable' => __( 'Publishable key', 'malvyn-sheet-music-storefront' ),
			'secret'      => __( 'Secret key', 'malvyn-sheet-music-storefront' ),
		) as $kind => $label ) {
			$name = 'stripe_' . $mode . '_' . $kind;
			printf(
				'<label class="mssm-key-label">%1$s<br /><input type="%2$s" class="regular-text" name="%3$s[%4$s]" value="%5$s" autocomplete="off" spellcheck="false" /></label><br />',
				esc_html( $label ),
				'secret' === $kind ? 'password' : 'text',
				esc_attr( MSSM_OPTION_KEY ),
				esc_attr( $name ),
				esc_attr( $options[ $name ] )
			);
		}
	}

	/**
	 * Test key pair fields.
	 */
	public static function field_stripe_test_keys() {
		self::field_stripe_keys( 'test' );
		echo '<p class="description">' . esc_html__( 'From your Stripe dashboard (Developers → API keys), test mode. Test card: 4242 4242 4242 4242, any future date and CVC.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Live key pair fields.
	 */
	public static function field_stripe_live_keys() {
		self::field_stripe_keys( 'live' );
		echo '<p class="description">' . esc_html__( 'From your Stripe dashboard (Developers → API keys), live mode. Secret keys are stored in this site\'s options and shown only to administrators.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Intro for the pricing section: the wholesale cost and margin
	 * table (design v2.5 cost transparency). The fields below set
	 * the prices; this table shows what each sale costs and earns.
	 */
	public static function render_pricing_section() {
		echo '<p>' . esc_html__( 'Your visitors pay your price. This table keeps the maths honest: what one song costs you in prepaid shelf credits, what that costs in money at your cost per credit, and what you keep per sale. A price under your cost is flagged before it can do damage. Leave the price empty to not open the shop yet.', 'malvyn-sheet-music-storefront' ) . '</p>';
		$margin = Mssm_Pricing::margin_row();
		?>
		<table class="widefat striped mssm-margin-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Item', 'malvyn-sheet-music-storefront' ); ?></th>
					<th><?php esc_html_e( 'Wholesale credits', 'malvyn-sheet-music-storefront' ); ?></th>
					<th><?php esc_html_e( 'Your cost', 'malvyn-sheet-music-storefront' ); ?></th>
					<th><?php esc_html_e( 'Your price', 'malvyn-sheet-music-storefront' ); ?></th>
					<th><?php esc_html_e( 'You keep', 'malvyn-sheet-music-storefront' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr data-mssm-item="song" class="<?php echo $margin['below_cost'] ? 'mssm-below-cost' : ''; ?>">
					<td><?php esc_html_e( 'Sheet music — one song', 'malvyn-sheet-music-storefront' ); ?></td>
					<td class="mssm-cell-credits"><?php echo esc_html( (string) $margin['credits'] ); ?></td>
					<td class="mssm-cell-cost"><?php echo esc_html( Mssm_Pricing::format_money( $margin['wholesale'] ) ); ?></td>
					<td class="mssm-cell-price"><?php echo null === $margin['retail'] ? esc_html__( 'not offered', 'malvyn-sheet-music-storefront' ) : esc_html( Mssm_Pricing::format_money( $margin['retail'] ) ); ?></td>
					<td class="mssm-cell-margin">
						<?php
						if ( null === $margin['margin'] ) {
							echo '—';
						} else {
							echo esc_html( Mssm_Pricing::format_money( $margin['margin'] ) );
							if ( $margin['below_cost'] ) {
								echo ' <strong class="mssm-below-cost-note">' . esc_html__( 'Below your cost — you would lose money on every sale at this price.', 'malvyn-sheet-music-storefront' ) . '</strong>';
							}
						}
						?>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Selling currency select.
	 */
	public static function field_currency() {
		$options = self::get_options();
		printf( '<select name="%s[currency]">', esc_attr( MSSM_OPTION_KEY ) );
		foreach ( Mssm_Pricing::currencies() as $code => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $code ),
				selected( $options['currency'], $code, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'The currency your prices are in and your Stripe account charges in.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Cost per credit field.
	 */
	public static function field_cost_per_credit() {
		$options = self::get_options();
		printf(
			'<input type="text" inputmode="decimal" class="small-text mssm-cost-per-credit" name="%1$s[cost_per_credit]" value="%2$s" />',
			esc_attr( MSSM_OPTION_KEY ),
			esc_attr( $options['cost_per_credit'] )
		);
		echo '<p class="description">' . esc_html__( 'What one prepaid credit costs you, in your selling currency. Credits load at 2.00 per credit — this shelf\'s $40 first load is 20 credits (4 songs). Used only for the margin table above — the service itself only ever counts credits.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * The per-song retail price field.
	 */
	public static function field_price_song() {
		$options = self::get_options();
		printf(
			'<input type="text" inputmode="decimal" class="small-text mssm-price-input" data-mssm-item="song" name="%1$s[price_song]" value="%2$s" placeholder="—" /> %3$s',
			esc_attr( MSSM_OPTION_KEY ),
			esc_attr( $options['price_song'] ),
			esc_html( Mssm_Pricing::currency() )
		);
		echo '<p class="description">' . esc_html__( 'Flat price per song, whatever its length up to the 6-minute cap. The service charges 5 credits per song from your sheet-music shelf.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Paused message field: what visitors see instead of a checkout
	 * whenever the storefront cannot sell (setup incomplete, or the
	 * credit balance is empty).
	 */
	public static function field_closed_message() {
		$options = self::get_options();
		printf(
			'<textarea class="large-text" rows="2" name="%1$s[closed_message]">%2$s</textarea>',
			esc_attr( MSSM_OPTION_KEY ),
			esc_textarea( $options['closed_message'] )
		);
		echo '<p class="description">' . esc_html__( 'Shown to visitors when the shop is paused — including automatically when your sheet-music shelf cannot cover a song.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Accent colour field (WordPress colour picker).
	 */
	public static function field_accent_color() {
		$options = self::get_options();
		printf(
			'<input type="text" class="mssm-color-picker" name="%1$s[accent_color]" value="%2$s" data-default-color="%3$s" />',
			esc_attr( MSSM_OPTION_KEY ),
			esc_attr( $options['accent_color'] ),
			esc_attr( self::default_options()['accent_color'] )
		);
	}

	/**
	 * Action button label field.
	 */
	public static function field_button_label() {
		$options = self::get_options();
		printf(
			'<input type="text" class="regular-text" name="%1$s[button_label]" value="%2$s" />',
			esc_attr( MSSM_OPTION_KEY ),
			esc_attr( $options['button_label'] )
		);
		echo '<p class="description">' . esc_html__( 'The label on the storefront\'s action button. "Create" is the default.', 'malvyn-sheet-music-storefront' ) . '</p>';
	}

	/**
	 * Layout select.
	 */
	public static function field_layout() {
		$options = self::get_options();
		$choices = array(
			'standard' => __( 'Standard', 'malvyn-sheet-music-storefront' ),
			'compact'  => __( 'Compact', 'malvyn-sheet-music-storefront' ),
		);
		printf( '<select name="%s[layout]">', esc_attr( MSSM_OPTION_KEY ) );
		foreach ( $choices as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $options['layout'], $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}


}
