/*
 * OpenAI Ads Pixel for WooCommerce: measures through OpenAI's official SDK after marketing
 * consent from the WordPress Consent API. When the SDK cannot load, the same events go through
 * this store's own REST API, which forwards them to OpenAI. Settings and the data of the page
 * come from window.PF_OAI_ADS_PIXEL and window.PF_OAI_ADS_ORDER, both written by the plugin.
 */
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

	const SDK_URL = 'https://bzrcdn.openai.com/sdk/oaiq.min.js';
	const SDK_LOAD_TIMEOUT = 8000;
	const CHECKOUT_LIFETIME = 1800000;
	const REFERENCE = /^[A-Za-z0-9_-]{1,256}$/;
	// Events the store's relay accepts; the rest exist only on the SDK path.
	const RELAY_EVENTS = [ 'page_viewed', 'contents_viewed', 'checkout_started', 'items_added', 'order_created' ];

	function randomId( win ) {
		if ( win.crypto && typeof win.crypto.randomUUID === 'function' ) {
			return win.crypto.randomUUID();
		}
		const bytes = new Uint8Array( 16 );
		win.crypto.getRandomValues( bytes );
		bytes[6] = ( bytes[6] & 0x0f ) | 0x40;
		bytes[8] = ( bytes[8] & 0x3f ) | 0x80;
		const hex = Array.from( bytes, ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		return `${hex.slice( 0, 8 )}-${hex.slice( 8, 12 )}-${hex.slice( 12, 16 )}-${hex.slice( 16, 20 )}-${hex.slice( 20 )}`;
	}

	function readCookie( win, name ) {
		try {
			const entry = ( win.document.cookie || '' ).split( ';' ).map( ( part ) => part.trim() )
				.find( ( part ) => part.startsWith( `${name}=` ) );
			const value = entry ? decodeURIComponent( entry.slice( name.length + 1 ) ) : '';
			return REFERENCE.test( value ) ? value : undefined;
		} catch ( error ) {
			return undefined;
		}
	}

	function urlClickReference( win ) {
		try {
			const value = new URL( win.location.href ).searchParams.get( 'oppref' );
			return typeof value === 'string' && REFERENCE.test( value ) ? value : undefined;
		} catch ( error ) {
			return undefined;
		}
	}

	// The SDK keeps the ad click in its cookie. When it cannot run, the tab remembers the
	// landing click so later events on the relay still carry it.
	function clickReference( win, pixelId ) {
		const fromUrl = urlClickReference( win );
		if ( fromUrl ) {
			return fromUrl;
		}
		const cookie = readCookie( win, '__oppref' );
		if ( cookie ) {
			return cookie;
		}
		try {
			const stored = win.sessionStorage.getItem( `openaiAds.oppref.${pixelId}` );
			return typeof stored === 'string' && REFERENCE.test( stored ) ? stored : undefined;
		} catch ( error ) {
			return undefined;
		}
	}

	// Where the visit came from, read where it begins: the referring host, the campaign tags and
	// which ad-click parameters the address carried, never their values, plus the public catalog
	// page it landed on. The tab keeps it for the rest of the visit; a return from a payment or
	// sign-in page continues the visit. It goes only to this store, with the purchase.
	const CAMPAIGN_PARAMS = [ 'utm_source', 'utm_medium', 'utm_campaign' ];
	const CLICK_PARAMS = [ 'oppref', 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid', 'ttclid', 'srsltid' ];
	const CONTINUING_HOSTS = /(?:^|\.)(?:przelewy24\.pl|payu\.(?:com|pl)|tpay\.com|paypal\.com|dotpay\.pl|bluemedia\.pl|autopay\.(?:pl|eu)|imoje\.pl|paynow\.pl|stripe\.com|klarna\.com|twisto\.pl|blik\.com|mollie\.com|adyen\.com|checkout\.com|accounts\.google\.com|appleid\.apple\.com)$/;
	const SAFE_PAGE = /^(?:\/[A-Za-z0-9%._~+,-]{1,200}){1,6}\/?$|^\/$/;

	function referringHost( win ) {
		try {
			const referrer = win.document.referrer;
			if ( ! referrer ) {
				return { none: true };
			}
			const host = new URL( referrer ).hostname.toLowerCase().replace( /^www\./, '' );
			const own = new URL( win.location.href ).hostname.toLowerCase().replace( /^www\./, '' );
			return host === own ? {} : { host };
		} catch ( error ) {
			return {};
		}
	}

	function visitSource( win, pixelId, place ) {
		const key = `openaiAds.source.${pixelId}`;
		let stored = null;
		try {
			stored = JSON.parse( win.sessionStorage.getItem( key ) || 'null' );
		} catch ( error ) {
			stored = null;
		}
		if ( ! stored || typeof stored !== 'object' || Array.isArray( stored ) ) {
			stored = null;
		}
		let url;
		try {
			url = new URL( win.location.href );
		} catch ( error ) {
			return stored || { unknown: true };
		}
		const entry = {};
		for ( const name of CAMPAIGN_PARAMS ) {
			const value = ( url.searchParams.get( name ) || '' ).trim().toLowerCase();
			if ( /^[a-z0-9 ._:/+-]{1,100}$/.test( value ) ) {
				entry[ name ] = value;
			}
		}
		const clicks = CLICK_PARAMS.filter( ( name ) => url.searchParams.get( name ) );
		if ( clicks.length ) {
			entry.clicks = clicks;
		}
		const referrer = referringHost( win );
		if ( referrer.host && referrer.host.length <= 253 ) {
			entry.referrer = referrer.host;
		}
		let next;
		if ( ( place && place.continuing ) || ( referrer.host && CONTINUING_HOSTS.test( referrer.host ) ) ) {
			next = undefined;
		} else if ( clicks.length || CAMPAIGN_PARAMS.some( ( name ) => entry[ name ] ) ) {
			next = entry;
		} else if ( entry.referrer && ( ! stored || stored.referrer !== entry.referrer ) ) {
			next = entry;
		} else if ( ! stored && referrer.none ) {
			next = { direct: true };
		}
		if ( next ) {
			const path = url.pathname;
			if ( place && place.publicPage && path.length <= 256 && SAFE_PAGE.test( path ) ) {
				next.page = path;
			}
			const current = Object.assign( {}, stored );
			delete current.page;
			const compared = Object.assign( {}, next );
			delete compared.page;
			if ( JSON.stringify( compared ) !== JSON.stringify( current ) ) {
				try {
					win.sessionStorage.setItem( key, JSON.stringify( next ) );
				} catch ( error ) {
					// Storage can be disabled; this page still reports the entry.
				}
				return next;
			}
		}
		return stored || { unknown: true };
	}

	function takeDiagnosticToken( win ) {
		try {
			const url = new URL( win.location.href );
			const fragment = new URLSearchParams( url.hash.slice( 1 ) );
			const token = fragment.get( '_oai_pixel_diagnostic' );
			if ( typeof token !== 'string' || ! /^[A-Za-z0-9_-]{43}$/.test( token ) ) {
				return undefined;
			}
			fragment.delete( '_oai_pixel_diagnostic' );
			url.hash = fragment.toString() ? `#${fragment}` : '';
			win.history.replaceState( win.history.state, '', url.href );
			return token;
		} catch ( error ) {
			return undefined;
		}
	}

	// Another integration may already run OpenAI's SDK for the same Pixel ID; then this
	// adapter stands down so the store's events are not measured twice.
	function foreignInit( win, pixelId ) {
		const existing = win.oaiq;
		if ( typeof existing !== 'function' ) {
			return false;
		}
		if ( existing.config && existing.config.pixelId === pixelId ) {
			return true;
		}
		const queue = existing.q || existing.queue;
		return Array.isArray( queue ) && queue.some( ( call ) => call && ( call[0] === 'init' || call[0] === 'initialize' ) &&
			call[1] && typeof call[1] === 'object' && call[1].pixelId === pixelId );
	}

	function sdkController( win, pixelId, report, onChange ) {
		let state = 'idle';
		let timer;
		const change = ( next ) => {
			if ( state === 'failed' || state === 'loaded' ) {
				return;
			}
			if ( timer && typeof win.clearTimeout === 'function' ) {
				win.clearTimeout( timer );
			}
			timer = undefined;
			state = next;
			onChange( state );
		};
		const failed = () => {
			report( 'sdk_script_failed' );
			change( 'failed' );
		};
		const loaded = () => {
			if ( win.oaiq && win.oaiq.loaded === true ) {
				report( 'sdk_script_loaded' );
				change( 'loaded' );
			}
		};
		const waitForSdk = () => {
			change( 'pending' );
			if ( typeof win.setTimeout === 'function' ) {
				timer = win.setTimeout( () => {
					if ( state === 'pending' ) {
						failed();
					}
				}, SDK_LOAD_TIMEOUT );
			}
		};
		const load = () => {
			const scripts = win.document.querySelectorAll ? win.document.querySelectorAll( 'script[src]' ) : [];
			const present = Array.from( scripts ).find( ( script ) => /^https:\/\/bzrcdn\.openai\.com\/sdk\//.test( script.src ) );
			if ( present ) {
				if ( win.oaiq && win.oaiq.loaded === true ) {
					report( 'sdk_script_loaded' );
					change( 'loaded' );
					return;
				}
				waitForSdk();
				present.addEventListener( 'load', loaded );
				present.addEventListener( 'error', failed );
				return;
			}
			const script = win.document.createElement( 'script' );
			script.async = true;
			script.src = SDK_URL;
			script.onload = loaded;
			script.onerror = failed;
			waitForSdk();
			report( 'sdk_script_started' );
			( win.document.head || win.document.documentElement ).appendChild( script );
		};
		return {
			get state() {
				return state;
			},
			get active() {
				return state === 'pending' || state === 'loaded' || state === 'failed';
			},
			enable( user ) {
				if ( state === 'foreign' ) {
					return false;
				}
				if ( state === 'idle' ) {
					if ( foreignInit( win, pixelId ) ) {
						report( 'sdk_already_present' );
						change( 'foreign' );
						return false;
					}
					if ( typeof win.oaiq !== 'function' ) {
						const stub = function () {
							stub.q.push( arguments );
						};
						stub.q = [];
						stub.queue = stub.q;
						win.oaiq = stub;
					}
					win.oaiq( 'consent', true );
					win.oaiq( 'init', user ? { pixelId, user } : { pixelId } );
					load();
					return true;
				}
				win.oaiq( 'consent', true );
				if ( user ) {
					win.oaiq( 'init', { pixelId, user } );
				}
				return true;
			},
			disable() {
				if ( this.active && typeof win.oaiq === 'function' ) {
					win.oaiq( 'consent', false );
				}
			},
			identify( user ) {
				if ( this.active && state !== 'failed' && user && typeof win.oaiq === 'function' ) {
					win.oaiq( 'init', { pixelId, user } );
				}
			},
			measure( name, data, options ) {
				win.oaiq( 'measureSingle', pixelId, name, data, options );
				report( 'sdk_call_invoked' );
			},
		};
	}

	function post( win, url, body, contentType ) {
		try {
			if ( typeof win.fetch !== 'function' || ! url ) {
				return false;
			}
			const request = {
				method: 'POST',
				credentials: 'omit',
				cache: 'no-store',
				keepalive: true,
				headers: { 'Content-Type': contentType },
				body,
			};
			void Promise.resolve( win.fetch( url, request ) ).catch( () => {} );
			return true;
		} catch ( error ) {
			return false;
		}
	}

	function clearPixelCookies( win ) {
		for ( const name of [ '__oppref', '__obref' ] ) {
			win.document.cookie = `${name}=; Max-Age=0; path=/; SameSite=Lax`;
		}
	}

	// The store writes the amount in the currency's minor units (ISO 4217), the same number its
	// server sends, so the browser never recounts it.
	function mapOrder( order ) {
		const data = Object.assign( { type: 'contents' }, order && order.data );
		if ( ! Number.isSafeInteger( data.amount ) || data.amount < 0 || typeof data.currency !== 'string' || ! /^[A-Z]{3}$/.test( data.currency ) ) {
			delete data.amount;
			delete data.currency;
		}
		if ( ! Array.isArray( data.contents ) || ! data.contents.length ) {
			delete data.contents;
		}
		return data;
	}

	// A consent plugin tells the WordPress Consent API whether the store asks before measuring
	// (opt-in) or not (opt-out). Without it the API answers "yes" to every question, so the
	// Pixel measures only once a consent type is set.
	function consentType( win ) {
		const type = typeof win.wp_consent_type !== 'undefined' ? win.wp_consent_type : win.wp_fallback_consent_type;
		return typeof type === 'string' ? type : '';
	}

	// A consent plugin that decides the type in the browser asks scripts to wait for its event.
	function consentTypePending( win ) {
		return Boolean( win.waitfor_consent_hook ) && typeof win.wp_consent_type === 'undefined';
	}

	function boot( win, $ ) {
		const settings = win.PF_OAI_ADS_PIXEL;
		if ( ! settings || ! settings.pixelId || ! win.document || ! win.crypto ) {
			return;
		}
		const pixelId = settings.pixelId;
		const diagnosticToken = takeDiagnosticToken( win );
		const reported = new Set();
		// Another integration running the same Pixel ID is worth a warning to the owner, once a tab.
		const tellStore = ( signal ) => {
			if ( ! settings.signalUrl ) {
				return;
			}
			const key = `hostedfeed.signal.${ signal }`;
			try {
				if ( win.sessionStorage.getItem( key ) ) {
					return;
				}
				win.sessionStorage.setItem( key, '1' );
			} catch ( error ) {
				// Without storage the store still limits the signal.
			}
			post( win, settings.signalUrl, new URLSearchParams( { signal } ).toString(), 'application/x-www-form-urlencoded' );
		};
		const report = ( signal ) => {
			if ( signal === 'sdk_already_present' ) {
				tellStore( signal );
			}
			if ( ! diagnosticToken || ! settings.diagnosticUrl || reported.has( signal ) ) {
				return;
			}
			reported.add( signal );
			post( win, settings.diagnosticUrl, new URLSearchParams( { token: diagnosticToken, signal } ).toString(),
				'application/x-www-form-urlencoded' );
		};
		report( 'adapter_loaded' );

		const bootsKey = Symbol.for( 'hostedfeed.openaiAdsPixel.boots' );
		const bootedPixels = win[ bootsKey ] || ( win[ bootsKey ] = new Set() );
		if ( bootedPixels.has( pixelId ) ) {
			return;
		}
		bootedPixels.add( pixelId );

		if ( typeof win.wp_has_consent !== 'function' ) {
			// Without the WordPress Consent API marketing consent cannot be read: nothing is measured.
			report( 'consent_api_unavailable' );
			return;
		}

		let consent = false;
		let pageViewSent = false;
		let productViewed = false;
		let searchViewed = false;
		let registrationSent = false;
		let addedSent = false;
		let checkoutSeen = false;
		let orderSent = false;
		let visit;
		// Measures made while the SDK script is still loading; replayed over the relay if it fails.
		let awaitingSdk = [];

		const keepClickCookie = () => {
			const fromUrl = urlClickReference( win );
			if ( fromUrl ) {
				win.document.cookie = `__oppref=${fromUrl}; Max-Age=2592000; path=/; SameSite=Lax; Secure`;
			}
		};
		const relayEvent = ( name, data, eventId, replay ) => {
			if ( ! settings.relayUrl || ! RELAY_EVENTS.includes( name ) ) {
				return;
			}
			// With a Conversions API key the server sends the purchase with the customer's data.
			if ( name === 'order_created' && settings.serverOrders ) {
				return;
			}
			const event = { name, data, event_id: eventId };
			const oppref = clickReference( win, pixelId );
			if ( oppref ) {
				event.oppref = oppref;
			}
			if ( replay ) {
				event.replay = true;
			}
			if ( post( win, settings.relayUrl, JSON.stringify( event ), 'application/json' ) && name === 'page_viewed' ) {
				report( 'relay_sent' );
			}
		};

		const sdk = sdkController( win, pixelId, report, ( state ) => {
			if ( state === 'loaded' ) {
				awaitingSdk = [];
			}
			if ( state === 'failed' ) {
				const replay = awaitingSdk;
				awaitingSdk = [];
				// Consent withdrawn while the script was loading is honoured before any fallback.
				updateConsent();
				if ( ! consent ) {
					return;
				}
				keepClickCookie();
				for ( const event of replay ) {
					relayEvent( event.name, event.data, event.eventId, true );
				}
			}
		} );

		const send = ( name, data, options ) => {
			if ( ! consent || ! sdk.active ) {
				return;
			}
			const eventId = ( options && options.eventId ) || randomId( win );
			if ( sdk.state === 'failed' ) {
				relayEvent( name, data, eventId, false );
				return;
			}
			const measureOptions = { event_id: eventId };
			if ( options && options.custom ) {
				measureOptions.custom_event_name = options.custom;
			}
			sdk.measure( name, data, measureOptions );
			if ( sdk.state === 'pending' ) {
				awaitingSdk.push( { name, data, eventId } );
			}
		};

		const checkoutKey = `openaiAds.checkout.${pixelId}`;
		const checkoutStarted = () => {
			let markedAt = 0;
			try {
				markedAt = Number( win.sessionStorage.getItem( checkoutKey ) ) || 0;
			} catch ( error ) {
				markedAt = 0;
			}
			const age = Date.now() - markedAt;
			if ( markedAt && age >= 0 && age < CHECKOUT_LIFETIME ) {
				return;
			}
			try {
				win.sessionStorage.setItem( checkoutKey, String( Date.now() ) );
			} catch ( error ) {
				// Storage can be disabled; the page view still counts once.
			}
			send( 'checkout_started', { type: 'contents' } );
		};

		// A reloaded order confirmation measures the purchase again; the tab remembers it.
		const orderKey = `openaiAds.order.${pixelId}`;
		const orderSeen = ( eventId ) => {
			try {
				return win.sessionStorage.getItem( orderKey ) === eventId;
			} catch ( error ) {
				return false;
			}
		};
		const purchased = () => {
			const order = win.PF_OAI_ADS_ORDER;
			if ( orderSent || ! order ) {
				return;
			}
			orderSent = true;
			// A failed or cancelled order is only reported to the store, never measured.
			if ( typeof order.eventId === 'string' && ! orderSeen( order.eventId ) ) {
				try {
					win.sessionStorage.setItem( orderKey, order.eventId );
					win.sessionStorage.removeItem( checkoutKey );
				} catch ( error ) {
					// Storage can be disabled; the shared event id still deduplicates.
				}
				if ( order.user ) {
					sdk.identify( order.user );
				}
				send( 'order_created', mapOrder( order ), { eventId: order.eventId } );
			}
			reportOrder( order );
		};

		// The consenting browser tells the store it measured this order, with the ad click
		// references; only then does the server copy of the purchase carry customer data.
		const reportOrder = ( order ) => {
			if ( ! settings.reportUrl || ! order.ref || ! order.ref.order || typeof order.ref.key !== 'string' ) {
				return;
			}
			const report = { order: order.ref.order, key: order.ref.key, source: visit || { unknown: true } };
			const oppref = clickReference( win, pixelId );
			if ( oppref ) {
				report.oppref = oppref;
			}
			const obref = readCookie( win, '__obref' );
			if ( obref ) {
				report.obref = obref;
			}
			post( win, settings.reportUrl, JSON.stringify( report ), 'application/json' );
		};

		const added = ( items ) => {
			const contents = ( Array.isArray( items ) ? items : [] ).filter( ( item ) => item && typeof item.id === 'string' &&
				Number.isSafeInteger( item.quantity ) && item.quantity > 0 );
			if ( contents.length ) {
				send( 'items_added', { type: 'contents', contents } );
			}
		};

		function updateConsent() {
			const wasGranted = consent;
			const typed = ! consentTypePending( win ) && consentType( win ) !== '';
			try {
				consent = typed && win.wp_has_consent( 'marketing' ) === true;
			} catch ( error ) {
				consent = false;
			}
			if ( ! consent ) {
				if ( ! typed && ! wasGranted ) {
					if ( ! consentTypePending( win ) ) {
						report( 'consent_type_missing' );
					}
					return;
				}
				report( wasGranted ? 'marketing_consent_withdrawn' : 'marketing_consent_not_granted' );
				if ( wasGranted ) {
					sdk.disable();
					awaitingSdk = [];
					if ( sdk.state === 'failed' ) {
						clearPixelCookies( win );
					}
					try {
						win.sessionStorage.removeItem( `openaiAds.oppref.${pixelId}` );
						win.sessionStorage.removeItem( `openaiAds.source.${pixelId}` );
					} catch ( error ) {
						// Storage can be disabled.
					}
				}
				return;
			}
			report( 'marketing_consent_granted' );
			if ( ! wasGranted ) {
				if ( ! sdk.enable( settings.user ) ) {
					consent = false;
					return;
				}
			}
			const fromUrl = urlClickReference( win );
			if ( fromUrl ) {
				try {
					win.sessionStorage.setItem( `openaiAds.oppref.${pixelId}`, fromUrl );
				} catch ( error ) {
					// Storage can be disabled.
				}
			}
			if ( sdk.state === 'failed' ) {
				keepClickCookie();
			}
			if ( ! visit ) {
				visit = visitSource( win, pixelId, settings );
			}
			if ( ! pageViewSent ) {
				pageViewSent = true;
				const page = Object.assign( { content_type: 'page' }, settings.page || {} );
				send( 'page_viewed', { type: 'contents', contents: [ page ] } );
			}
			if ( settings.product && ! productViewed ) {
				productViewed = true;
				send( 'contents_viewed', { type: 'contents', contents: [ settings.product ] } );
			}
			if ( settings.search && ! searchViewed ) {
				searchViewed = true;
				send( 'custom', { type: 'custom' }, { custom: 'search_results_viewed' } );
			}
			if ( settings.registered && ! registrationSent ) {
				registrationSent = true;
				send( 'registration_completed', { type: 'customer_action' } );
			}
			if ( settings.added && ! addedSent ) {
				addedSent = true;
				added( settings.added );
			}
			if ( settings.checkout && ! checkoutSeen ) {
				checkoutSeen = true;
				checkoutStarted();
			}
			purchased();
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
			if ( ! Number.isSafeInteger( id ) || id <= 0 || ! Number.isSafeInteger( quantity ) || quantity <= 0 ) {
				return;
			}
			added( [ { id: ( variationId ? 'wc_variation_' : 'wc_product_' ) + id, quantity } ] );
		}

		if ( typeof $ === 'function' && win.document.body ) {
			$( win.document.body ).on( 'added_to_cart.pfOaiAds', function ( event, fragments, cartHash, button ) {
				addedItem( button );
			} );
		}
		win.document.addEventListener( 'wp_listen_for_consent_change', function ( event ) {
			if ( event.detail && Object.prototype.hasOwnProperty.call( event.detail, 'marketing' ) ) {
				updateConsent();
			}
		} );
		win.document.addEventListener( 'wp_consent_type_defined', function () {
			updateConsent();
		} );
		if ( ! consentTypePending( win ) ) {
			updateConsent();
		}
	}

	return { boot, foreignInit, mapOrder, visitSource };
} );
