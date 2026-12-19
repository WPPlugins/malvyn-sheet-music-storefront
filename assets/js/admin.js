/**
 * Malvyn Sheet Music Storefront — settings page behaviour: colour picker
 * init, the "Test connection" (Malvyn account) and "Test Stripe
 * connection" buttons, and the live margin calculator on the
 * pricing table (recomputes as prices or the cost per credit are
 * edited, flagging below-cost prices before they are saved).
 */
( function ( $ ) {
	'use strict';

	$( function () {
		if ( $.fn.wpColorPicker ) {
			$( '.mssm-color-picker' ).wpColorPicker();
		}

		if ( ! window.mssmAdmin ) {
			return;
		}

		function wireTest( buttonId, resultId, action, describe ) {
			var $button = $( buttonId );
			var $result = $( resultId );
			if ( ! $button.length ) {
				return;
			}
			$button.on( 'click', function () {
				$result
					.removeClass( 'mssm-test-ok mssm-test-error' )
					.text( window.mssmAdmin.strings.testing );
				$button.prop( 'disabled', true );

				$.post( window.mssmAdmin.ajaxUrl, {
					action: action,
					nonce: window.mssmAdmin.nonce
				} )
					.done( function ( payload ) {
						if ( payload && payload.success ) {
							$result.addClass( 'mssm-test-ok' ).text( describe( payload.data ) );
						} else {
							$result
								.addClass( 'mssm-test-error' )
								.text(
									( payload && payload.data && payload.data.message ) ||
										window.mssmAdmin.strings.failed
								);
						}
					} )
					.fail( function () {
						$result.addClass( 'mssm-test-error' ).text( window.mssmAdmin.strings.failed );
					} )
					.always( function () {
						$button.prop( 'disabled', false );
					} );
			} );
		}

		wireTest( '#mssm-test-connection', '#mssm-test-result', 'mssm_test_connection', function ( data ) {
			return 'Connected: ' + data.account_name + ' — sheet-music shelf: ' + data.balance_credits + ' credits';
		} );

		wireTest( '#mssm-test-stripe', '#mssm-stripe-test-result', 'mssm_test_stripe', function ( data ) {
			var who = data.display_name || data.account_id || 'Stripe account';
			return 'Connected: ' + who + ' (' + data.mode + ' keys)';
		} );

		// -- Live margin calculator --------------------------------
		var $table = $( '.mssm-margin-table' );
		if ( ! $table.length ) {
			return;
		}
		var $costPerCredit = $( '.mssm-cost-per-credit' );

		function parseAmount( value ) {
			if ( value === null || value === undefined || String( value ).trim() === '' ) {
				return null;
			}
			var n = parseFloat( value );
			return isNaN( n ) ? null : n;
		}

		function recalc() {
			var costPerCredit = parseAmount( $costPerCredit.val() );
			if ( costPerCredit === null || costPerCredit < 0 ) {
				costPerCredit = 2;
			}
			$table.find( 'tr[data-mssm-item]' ).each( function () {
				var $row = $( this );
				var item = $row.attr( 'data-mssm-item' );
				var info = window.mssmAdmin.items[ item ];
				if ( ! info ) {
					return;
				}
				var wholesale = info.credits * costPerCredit;
				var $input = $( '.mssm-price-input[data-mssm-item="' + item + '"]' );
				var retail = $input.length ? parseAmount( $input.val() ) : null;

				$row.find( '.mssm-cell-cost' ).text( wholesale.toFixed( 2 ) );
				if ( retail === null ) {
					$row.removeClass( 'mssm-below-cost' );
					$row.find( '.mssm-cell-price' ).text( 'not offered' );
					$row.find( '.mssm-cell-margin' ).text( '—' );
					return;
				}
				var margin = retail - wholesale;
				$row.find( '.mssm-cell-price' ).text( retail.toFixed( 2 ) );
				var $margin = $row.find( '.mssm-cell-margin' );
				$margin.text( margin.toFixed( 2 ) );
				if ( margin < 0 ) {
					$row.addClass( 'mssm-below-cost' );
					$margin.append(
						$( '<strong class="mssm-below-cost-note"></strong>' ).text(
							' ' + window.mssmAdmin.strings.belowCost
						)
					);
				} else {
					$row.removeClass( 'mssm-below-cost' );
				}
			} );
		}

		$( document ).on( 'input change', '.mssm-price-input, .mssm-cost-per-credit', recalc );
		recalc();
	} );
} )( jQuery );
