(function (root, factory) {
	const api = factory();
	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
	if ( root && root.document ) {
		api.boot( root, root.jQuery );
	}
})( typeof window === 'undefined' ? null : window, function () {
	'use strict';

	function amountInMinorUnits( amount, currency ) {
		const value = Number( amount );
		if ( !Number.isFinite( value ) || typeof currency !== 'string' || !/^[A-Za-z]{3}$/.test( currency ) ) {
			return undefined;
		}

		try {
			const digits = new Intl.NumberFormat( 'en', { style: 'currency', currency: currency.toUpperCase() } )
				.resolvedOptions().maximumFractionDigits;
			const result = Math.round( value * ( 10 ** digits ) );
			return Number.isSafeInteger( result ) ? result : undefined;
		} catch ( error ) {
			return undefined;
		}
	}

	function boot( win, $ ) {
		const settings = win.PF_OAI_ADS_PIXEL;
		if ( ! settings || ! settings.pixelId || !win.document || typeof $ !== 'function' ) {
			return;
		}
		const bootsKey = Symbol.for( 'hostedfeed.openaiAdsPixel.boots' );
		const bootedPixels = win[bootsKey] || ( win[bootsKey] = new Set() );
		if ( bootedPixels.has( settings.pixelId ) ) {
			return;
		}
		bootedPixels.add( settings.pixelId );

		let initialized = false;
		let pageViewed = false;
		let productViewed = false;
		let checkoutStarted = false;
		let orderCreated = false;

		function hasMarketingConsent() {
			try {
				return typeof win.wp_has_consent === 'function' && win.wp_has_consent( 'marketing' ) === true;
			} catch ( error ) {
				return false;
			}
		}

		function initialize() {
			if ( !win.oaiq ) {
				const queue = function () {
					queue.q.push( arguments );
				};
				queue.q = [];
				win.oaiq = queue;
				win.oaiq( 'consent', false );
				const sdk = win.document.createElement( 'script' );
				sdk.async = true;
				sdk.src = 'https://bzrcdn.openai.com/sdk/oaiq.min.js';
				win.document.head.appendChild( sdk );
			}

			if ( !initialized ) {
				win.oaiq( 'init', { pixelId: settings.pixelId } );
				initialized = true;
			}
			win.oaiq( 'consent', true );
		}

		function measure( name, data, options ) {
			if ( !hasMarketingConsent() ) {
				return;
			}
			if ( !initialized ) {
				initialize();
			}
			win.oaiq( 'measure', name, data, options );
		}

		function syncConsent() {
			if ( !hasMarketingConsent() ) {
				if ( initialized && win.oaiq ) {
					win.oaiq( 'consent', false );
				}
				return;
			}

			initialize();
			if ( !pageViewed ) {
				const page = Object.assign( { content_type: 'page' }, settings.page || {} );
				measure( 'page_viewed', { type: 'contents', contents: [ page ] } );
				pageViewed = true;
			}
			if ( settings.product && !productViewed ) {
				measure( 'contents_viewed', { type: 'contents', contents: [ settings.product ] } );
				productViewed = true;
			}
			if ( settings.checkout && !checkoutStarted ) {
				measure( 'checkout_started', { type: 'contents' } );
				checkoutStarted = true;
			}
			if ( win.PF_OAI_ADS_ORDER && !orderCreated ) {
				const orderData = Object.assign( {}, win.PF_OAI_ADS_ORDER.data );
				const amount = amountInMinorUnits( orderData.amount, orderData.currency );
				if ( amount === undefined ) {
					delete orderData.amount;
					delete orderData.currency;
				} else {
					orderData.amount = amount;
				}
				measure(
					'order_created',
					orderData,
					{ event_id: win.PF_OAI_ADS_ORDER.eventId }
				);
				orderCreated = true;
			}
		}

		function addedItem( button ) {
			const element = button && typeof button.get === 'function' ? button.get( 0 ) : button;
			const form = element && element.closest ? element.closest( 'form.cart' ) : null;
			const variation = form && form.querySelector( 'input[name="variation_id"]' );
			const variationId = variation ? Number( variation.value ) : 0;
			const productId = Number( element && element.dataset ? element.dataset.product_id : 0 );
			const quantityInput = form && form.querySelector( 'input.qty' );
			const buttonQuantity = element && element.dataset ? Number( element.dataset.quantity ) : 0;
			const quantity = Number( quantityInput ? quantityInput.value : buttonQuantity || 1 );
			const id = variationId || productId;

			if ( !Number.isSafeInteger( id ) || id <= 0 || !Number.isSafeInteger( quantity ) || quantity <= 0 ) {
				return;
			}

			measure( 'items_added', {
				type: 'contents',
				contents: [ {
					id: ( variationId ? 'wc_variation_' : 'wc_product_' ) + id,
					quantity: quantity,
				} ],
			} );
		}

		$( win.document.body ).on( 'added_to_cart.pfOaiAds', function ( event, fragments, cartHash, button ) {
			addedItem( button );
		} );
		win.document.addEventListener( 'wp_listen_for_consent_change', function ( event ) {
			if ( event.detail && Object.prototype.hasOwnProperty.call( event.detail, 'marketing' ) ) {
				syncConsent();
			}
		} );
		syncConsent();
	}

	return { amountInMinorUnits: amountInMinorUnits, boot: boot };
} );
