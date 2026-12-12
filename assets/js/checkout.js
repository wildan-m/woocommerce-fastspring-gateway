/**
 * Classic checkout: opens the FastSpring popup once WooCommerce has placed the order.
 *
 * WooCommerce triggers checkout_place_order_success on the form before it redirects
 * to result.redirect. Returning false from the handler would make it report an
 * invalid response, so the handler points the redirect at an in-page anchor instead
 * and takes over from there.
 */
( function ( $, window ) {
	'use strict';

	if ( ! $ ) {
		return;
	}

	function escapeHtml( text ) {
		return $( '<div/>' ).text( text || '' ).html();
	}

	$( function () {
		var $form = $( 'form.checkout' );
		if ( ! $form.length ) {
			return;
		}

		// triggerHandler() does not bubble, so the handler sits on the form itself.
		$form.on( 'checkout_place_order_success', function ( event, result, checkoutForm ) {
			if ( ! result || ! result.fsg_checkout || ! window.fsgPopup ) {
				return;
			}

			var checkout;
			try {
				checkout = 'string' === typeof result.fsg_checkout ? JSON.parse( result.fsg_checkout ) : result.fsg_checkout;
			} catch ( e ) {
				// Let WooCommerce follow result.redirect to the order-pay page, which opens the popup too.
				return;
			}

			result.redirect = '#fsg-popup';

			window.fsgPopup.run( checkout ).then( function ( outcome ) {
				if ( 'done' === outcome.status ) {
					window.location.assign( outcome.redirect );
					return;
				}
				var notice = '<div class="woocommerce-error" role="alert">' + escapeHtml( outcome.message ) + '</div>';
				if ( checkoutForm && 'function' === typeof checkoutForm.submit_error ) {
					checkoutForm.submit_error( notice );
				} else {
					$form.removeClass( 'processing' ).unblock();
				}
			} );
		} );
	} );
} )( window.jQuery, window );
