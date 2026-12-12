/**
 * Block checkout: registers FastSpring as a payment method and opens the popup after
 * the order is placed.
 *
 * The Store API runs the gateway's process_payment(), which returns the session in
 * the payment details. The onCheckoutSuccess observer opens the popup and holds the
 * checkout until it closes: a completed purchase continues to the order-received
 * page, a closed popup returns the shopper to the checkout to try again.
 *
 * Plain ES5 with wp.element.createElement, so there is no build step.
 */
( function ( window ) {
	'use strict';

	var wc = window.wc || {};
	var wp = window.wp || {};
	var registry = wc.wcBlocksRegistry;
	var settingsStore = wc.wcSettings;
	var element = wp.element;

	if ( ! registry || ! settingsStore || ! element ) {
		return;
	}

	// Payment method data sits in wcSettings.paymentMethodData; older WooCommerce
	// versions only offer it through getSetting( '<name>_data' ).
	var settings = typeof settingsStore.getPaymentMethodData === 'function'
		? settingsStore.getPaymentMethodData( 'fastspring', {} )
		: settingsStore.getSetting( 'fastspring_data', {} );
	var decode = wp.htmlEntities && wp.htmlEntities.decodeEntities ? wp.htmlEntities.decodeEntities : String;
	var el = element.createElement;
	var title = decode( settings.title || 'FastSpring' );
	var popupText = ( window.fsgPopupConfig && window.fsgPopupConfig.i18n ) || {};

	function Description() {
		var children = [];
		if ( settings.description ) {
			children.push( el( 'p', { key: 'description' }, decode( settings.description ) ) );
		}
		if ( settings.taxNote ) {
			children.push( el( 'p', { key: 'tax', className: 'fsg-tax-note' }, decode( settings.taxNote ) ) );
		}
		return el( 'div', { className: 'fsg-block-content' }, children );
	}

	function Content( props ) {
		var eventRegistration = props.eventRegistration;
		var emitResponse = props.emitResponse;

		element.useEffect(
			function () {
				return eventRegistration.onCheckoutSuccess( function ( data ) {
					var details = ( data && data.processingResponse && data.processingResponse.paymentDetails ) || {};
					if ( ! details.fsg_checkout || ! window.fsgPopup ) {
						return true;
					}

					var failure = function ( message ) {
						return {
							type: emitResponse.responseTypes.ERROR,
							message: message,
							messageContext: emitResponse.noticeContexts.PAYMENTS,
							retry: true,
						};
					};

					var checkout;
					try {
						checkout = JSON.parse( details.fsg_checkout );
					} catch ( e ) {
						return failure( popupText.failed || '' );
					}

					return window.fsgPopup.run( checkout ).then( function ( outcome ) {
						if ( 'done' === outcome.status ) {
							return { type: emitResponse.responseTypes.SUCCESS, redirectUrl: outcome.redirect };
						}
						return failure( outcome.message );
					} );
				} );
			},
			[ eventRegistration, emitResponse ]
		);

		return el( Description );
	}

	function Label( props ) {
		var PaymentMethodLabel = props.components && props.components.PaymentMethodLabel;
		return PaymentMethodLabel ? el( PaymentMethodLabel, { text: title } ) : el( 'span', null, title );
	}

	registry.registerPaymentMethod( {
		name: 'fastspring',
		label: el( Label ),
		ariaLabel: title,
		content: el( Content ),
		edit: el( Description ),
		// FastSpring sells digital goods; carts that need shipping are paid another way.
		canMakePayment: function ( args ) {
			return ! ( args && args.cartNeedsShipping );
		},
		supports: {
			features: settings.supports || [ 'products' ],
		},
	} );
} )( window );
