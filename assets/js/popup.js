/**
 * Opens the FastSpring popup for a checkout session and follows the order up.
 *
 * Shared by the classic checkout, the block checkout and the order-pay page:
 * window.fsgPopup.run( checkout ) resolves with { status: 'done', redirect },
 * { status: 'cancelled', message } or { status: 'error', message }.
 *
 * Plain ES5 with no build step, so the file is served as written.
 */
( function ( window, document ) {
	'use strict';

	var config = window.fsgPopupConfig || {};
	var i18n = config.i18n || {};
	var loading = null;
	var pending = null;

	/**
	 * Loads the Store Builder Library once. It reads its settings from the attributes
	 * of the script element with the id "fsc-api" when it starts, so the attributes are
	 * set before the element is added.
	 */
	function loadBuilder() {
		if ( window.fastspring && window.fastspring.builder ) {
			return Promise.resolve( window.fastspring.builder );
		}
		if ( loading ) {
			return loading;
		}
		loading = new Promise( function ( resolve, reject ) {
			var script = document.createElement( 'script' );
			script.id = 'fsc-api';
			script.type = 'text/javascript';
			script.src = config.sbl;
			script.setAttribute( 'data-storefront', config.storefront || '' );
			script.setAttribute( 'data-popup-closed', 'fsgPopupClosed' );
			script.setAttribute( 'data-error-callback', 'fsgPopupError' );
			if ( config.debug ) {
				script.setAttribute( 'data-debug', 'true' );
			}
			script.onload = function () {
				if ( window.fastspring && window.fastspring.builder ) {
					resolve( window.fastspring.builder );
					return;
				}
				loading = null;
				reject( new Error( 'Store Builder Library did not start.' ) );
			};
			script.onerror = function () {
				loading = null;
				if ( script.parentNode ) {
					script.parentNode.removeChild( script );
				}
				reject( new Error( 'Store Builder Library could not be loaded.' ) );
			};
			document.head.appendChild( script );
		} );
		return loading;
	}

	/**
	 * Called by the library when the popup closes: with { id, reference } after a
	 * completed purchase, with null when the shopper closed it without paying.
	 */
	window.fsgPopupClosed = function ( orderReference ) {
		if ( ! pending ) {
			return;
		}
		var settle = pending;
		pending = null;
		settle.resolve( orderReference && orderReference.id ? orderReference : null );
	};

	/**
	 * Called by the library when it cannot do what was asked, such as opening an
	 * unknown or expired session. The popup does not open in that case.
	 */
	window.fsgPopupError = function ( code, message ) {
		if ( config.debug && window.console ) {
			window.console.warn( 'FastSpring:', code, message );
		}
		if ( ! pending ) {
			return;
		}
		var settle = pending;
		pending = null;
		settle.reject( new Error( String( message || code ) ) );
	};

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	/**
	 * Asks the shop whether the webhook has paid the order. Passing the FastSpring
	 * order id lets the shop look the order up in FastSpring if the webhook is late.
	 * Resolves with the URL to go to: the order-received page, also when the time
	 * runs out, because the webhook will still complete the order and email the
	 * download links.
	 */
	function follow( checkout, fsOrderId ) {
		var deadline = Date.now() + ( config.pollTimeout || 90000 );
		var interval = config.pollInterval || 2500;

		function ask() {
			return window
				.fetch( checkout.status, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { key: checkout.key, fs_order: fsOrderId || '' } ),
				} )
				.then( function ( response ) {
					return response.ok ? response.json() : null;
				} )
				.catch( function () {
					return null;
				} )
				.then( function ( data ) {
					if ( data && ( 'paid' === data.state || 'held' === data.state ) ) {
						return data.redirect || checkout.received;
					}
					if ( Date.now() >= deadline ) {
						return checkout.received;
					}
					return wait( interval ).then( ask );
				} );
		}

		return ask();
	}

	function report( onStatus, text ) {
		if ( 'function' === typeof onStatus && text ) {
			onStatus( text );
		}
	}

	/**
	 * Opens the popup for a session.
	 *
	 * @param {{session: string, key: string, status: string, received: string}} checkout From the server.
	 * @param {Function} [onStatus] Receives progress messages for a status line.
	 * @return {Promise<Object>} Outcome.
	 */
	function run( checkout, onStatus ) {
		report( onStatus, i18n.loading );
		return loadBuilder()
			.then( function ( builder ) {
				return new Promise( function ( resolve, reject ) {
					if ( pending ) {
						pending.resolve( null );
					}
					pending = { resolve: resolve, reject: reject };
					builder.checkout( checkout.session );
				} );
			} )
			.then( function ( orderReference ) {
				if ( ! orderReference ) {
					return { status: 'cancelled', message: i18n.cancelled };
				}
				report( onStatus, i18n.confirming );
				return follow( checkout, orderReference.id ).then( function ( redirect ) {
					return { status: 'done', redirect: redirect };
				} );
			} )
			.catch( function ( error ) {
				if ( config.debug && window.console ) {
					window.console.error( error );
				}
				return { status: 'error', message: i18n.failed };
			} );
	}

	/**
	 * Order-pay page: opens the popup straight away, with a button to reopen it.
	 */
	function initReceipt( container ) {
		var checkout;
		try {
			checkout = JSON.parse( container.getAttribute( 'data-fsg-checkout' ) || '' );
		} catch ( e ) {
			return;
		}
		var button = container.querySelector( '.fsg-receipt-open' );
		var status = container.querySelector( '.fsg-receipt-status' );

		function setStatus( text ) {
			if ( status ) {
				status.textContent = text;
			}
		}

		function open() {
			if ( button ) {
				button.disabled = true;
			}
			run( checkout, setStatus ).then( function ( outcome ) {
				if ( 'done' === outcome.status ) {
					window.location.assign( outcome.redirect );
					return;
				}
				setStatus( outcome.message );
				if ( button ) {
					button.disabled = false;
				}
			} );
		}

		if ( button ) {
			button.addEventListener( 'click', open );
		}
		open();
	}

	function init() {
		var containers = document.querySelectorAll( '.fsg-receipt[data-fsg-checkout]' );
		for ( var i = 0; i < containers.length; i++ ) {
			initReceipt( containers[ i ] );
		}
	}

	window.fsgPopup = { run: run };

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )( window, document );
