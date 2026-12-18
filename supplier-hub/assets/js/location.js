/**
 * Supplier Hub — customer location capture (Module 5B).
 *
 * - On first visit (no stored location), shows a small consent prompt and, if
 *   accepted, requests browser geolocation and stores the coordinates.
 * - Exposes window.ShubLocationApi.setZip(zip) for the PDP ZIP input.
 * - Broadcasts a "shub:location-updated" event so other scripts (PDP availability
 *   in 5C) can refresh.
 *
 * No external dependencies. All requests are nonce-protected form posts to
 * admin-ajax; the Google key never reaches the browser.
 */
( function () {
	'use strict';

	var cfg = window.ShubLocation || {};
	if ( ! cfg.ajaxUrl || ! cfg.nonce ) {
		return;
	}

	function post( action, data, done ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', cfg.nonce );
		Object.keys( data || {} ).forEach( function ( k ) {
			body.set( k, data[ k ] );
		} );

		fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) { done( null, json ); } )
			.catch( function ( err ) { done( err ); } );
	}

	function announce( state ) {
		try {
			document.dispatchEvent( new CustomEvent( 'shub:location-updated', { detail: state } ) );
		} catch ( e ) { /* older browsers: no-op */ }
		updateLabels( state );
	}

	function updateLabels( state ) {
		var label = ( state && ( state.label || state.zip ) ) || '';
		var nodes = document.querySelectorAll( '.shub-location-label' );
		Array.prototype.forEach.call( nodes, function ( n ) {
			n.textContent = label ? label : 'Set location';
		} );
	}

	// Collect PDP part identifiers (if a delivery box is on the page) so the
	// server can return the fresh availability in the SAME response. Reads from
	// the delivery box (carries the ids + supplier); works for both Encompass
	// and mSupply PDPs.
	function partContext() {
		var box = document.querySelector( '[data-shub-delivery]' ) || document.querySelector( '[data-shub-nearest]' );
		if ( ! box ) { return {}; }
		return {
			basePN: box.getAttribute( 'data-base-pn' ) || '',
			mfgCode: box.getAttribute( 'data-mfg-code' ) || '',
			partNumber: box.getAttribute( 'data-part-number' ) || '',
			supplier: box.getAttribute( 'data-supplier' ) || ''
		};
	}

	// --- Public API (used by the PDP ZIP input) ----------------------------
	window.ShubLocationApi = {
		setZip: function ( zip, done ) {
			var data = partContext();
			data.zip = zip;
			post( cfg.actions.setZip, data, function ( err, json ) {
				if ( ! err && json && json.success ) {
					announce( json.data );
				}
				if ( typeof done === 'function' ) { done( err, json ); }
			} );
		},
		// Trigger the browser's native geolocation prompt.
		useMyLocation: function ( done ) {
			requestGeolocation( done );
		},
		// Address autocomplete predictions for a typed query.
		autocomplete: function ( input, session, done ) {
			post( cfg.actions.autocomplete, { input: input, session: session || '' }, function ( err, json ) {
				var list = ( ! err && json && json.success && json.data ) ? ( json.data.predictions || [] ) : [];
				if ( typeof done === 'function' ) { done( err, list ); }
			} );
		},
		// Resolve a place_id to full address components (for checkout autofill).
		placeAddress: function ( placeId, session, done ) {
			post( cfg.actions.address, { place_id: placeId, session: session || '' }, function ( err, json ) {
				var addr = ( ! err && json && json.success && json.data ) ? ( json.data.address || null ) : null;
				if ( typeof done === 'function' ) { done( err, addr ); }
			} );
		},
		// Resolve a chosen place_id to a location and store it.
		setPlace: function ( placeId, session, done ) {
			var data = partContext();
			data.place_id = placeId;
			data.session  = session || '';
			post( cfg.actions.setPlace, data, function ( err, json ) {
				console.log( '[ShubLocation] setPlace response:', err || json );
				if ( ! err && json && json.success ) { announce( json.data ); }
				if ( typeof done === 'function' ) { done( err, json ); }
			} );
		},
		refresh: function ( done ) {
			post( cfg.actions.get, partContext(), function ( err, json ) {
				if ( ! err && json && json.success ) { announce( json.data ); }
				if ( typeof done === 'function' ) { done( err, json ); }
			} );
		}
	};

	// --- Browser geolocation ------------------------------------------------
	function requestGeolocation( done ) {
		if ( ! navigator.geolocation ) {
			console.warn( '[ShubLocation] navigator.geolocation is unavailable.' );
			if ( typeof done === 'function' ) { done( new Error( 'unsupported' ) ); }
			return;
		}
		navigator.geolocation.getCurrentPosition(
			function ( pos ) {
				console.log( '[ShubLocation] coords:', pos.coords.latitude, pos.coords.longitude );
				var data = partContext();
				data.lat = pos.coords.latitude;
				data.lng = pos.coords.longitude;
				post( cfg.actions.setCoords, data, function ( err, json ) {
					if ( err ) {
						console.warn( '[ShubLocation] server store failed:', err );
					} else if ( json && ! json.success ) {
						console.warn( '[ShubLocation] server rejected coords:', json );
					}
					if ( ! err && json && json.success ) { announce( json.data ); }
					if ( typeof done === 'function' ) { done( err, json ); }
				} );
			},
			function ( geoErr ) {
				// 1 = PERMISSION_DENIED, 2 = POSITION_UNAVAILABLE, 3 = TIMEOUT.
				var codes = { 1: 'PERMISSION_DENIED', 2: 'POSITION_UNAVAILABLE', 3: 'TIMEOUT' };
				console.warn(
					'[ShubLocation] geolocation error',
					( geoErr && codes[ geoErr.code ] ) || geoErr,
					geoErr && geoErr.message
				);
				if ( typeof done === 'function' ) { done( geoErr ); }
			},
			{ enableHighAccuracy: true, timeout: 20000, maximumAge: 0 }
		);
	}

	function init() {
		updateLabels( { label: cfg.label, zip: cfg.zip } );

		// Ask the BROWSER's native permission prompt ("Allow this site to know
		// your location?") on the customer's FIRST visit — on WHATEVER page they
		// land on (home, category, PDP, anywhere). This runs site-wide because
		// the script is enqueued on every front-end page.
		//
		// cfg.promptOnLoad is true only when no location is stored yet, so once a
		// location is captured we never prompt again.
		if ( ! cfg.promptOnLoad ) { return; }

		// Ask once per browsing session. IMPORTANT: only mark "asked" AFTER the
		// prompt actually resolves (allow or deny) — so if the first page's
		// prompt is missed/deferred, the next page still offers it.
		var asked = false;
		try { asked = sessionStorage.getItem( 'shubGeoAsked' ) === '1'; } catch ( e ) {}
		if ( asked ) { return; }

		requestGeolocation( function ( err, json ) {
			// Fired on both success and failure — the user has now decided (or the
			// browser resolved it), so don't re-prompt this session.
			try { sessionStorage.setItem( 'shubGeoAsked', '1' ); } catch ( e ) {}

			// On a SUCCESSFUL first capture, reload so every product's stock/price
			// server-renders for the nearest warehouse. Guard with a one-shot flag
			// so we never reload-loop.
			if ( ! err && json && json.success && json.data && json.data.hasLocation ) {
				var reloaded = false;
				try { reloaded = sessionStorage.getItem( 'shubGeoReloaded' ) === '1'; } catch ( e ) {}
				if ( ! reloaded ) {
					try { sessionStorage.setItem( 'shubGeoReloaded', '1' ); } catch ( e ) {}
					window.location.reload();
				}
			}
		} );
	}

	// ---- Delivery-box UI driver (shared partial [data-shub-delivery]) -------
	function escapeHtml( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"]/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ c ];
		} );
	}

	function renderNearest( root, n ) {
		var box = root.querySelector( '[data-shub-nearest]' );
		if ( ! box ) { return; }
		var inner = box.querySelector( '.shub-nearest-inner' );
		if ( ! inner ) { return; }

		if ( ! n || typeof n.in_stock === 'undefined' ) { box.style.display = 'none'; return; }
		box.style.display = '';

		var cust = n.customer_label ? ' for <strong>' + escapeHtml( n.customer_label ) + '</strong>' : ' in your area';
		if ( n.in_stock ) {
			var del = n.delivery ? '<span class="shub-nearest-delivery">Estimated delivery: ' + escapeHtml( n.delivery ) + '</span>' : '';
			inner.innerHTML = '<span class="shub-nearest-stock in">✓ Item available' + cust + '</span>' + del;
		} else {
			inner.innerHTML = '<span class="shub-nearest-stock out">Not available' + ( n.customer_label ? ' for ' + escapeHtml( n.customer_label ) : ' in your area' ) + '</span>';
		}
	}

	function initDeliveryBox( root ) {
		if ( root.__shubBound ) { return; }
		root.__shubBound = true;

		var openBtn  = root.querySelector( '.shub-deliver-open' );
		var closeBtn = root.querySelector( '.shub-deliver-close' );
		var panel    = root.querySelector( '.shub-deliver-panel' );
		var input    = root.querySelector( '.shub-place-input' );
		var results  = root.querySelector( '.shub-place-results' );
		var spinner  = root.querySelector( '.shub-place-spinner' );
		var geoLink  = root.querySelector( '.shub-geo-link' );
		var msg      = root.querySelector( '.shub-place-msg' );
		var labelEl  = root.querySelector( '.shub-deliver-label' );

		function setMsg( t, isErr ) { if ( msg ) { msg.textContent = t || ''; msg.classList.toggle( 'is-error', !! isErr ); } }
		function busy( on ) { if ( spinner ) { spinner.hidden = ! on; } }
		function open() { panel.removeAttribute( 'hidden' ); input && input.focus(); }
		function close() { panel.setAttribute( 'hidden', '' ); }

		if ( openBtn ) { openBtn.addEventListener( 'click', function () { panel.hasAttribute( 'hidden' ) ? open() : close(); } ); }
		if ( closeBtn ) { closeBtn.addEventListener( 'click', close ); }

		var session = 's' + Math.random().toString( 36 ).slice( 2 ) + Date.now();
		function newSession() { session = 's' + Math.random().toString( 36 ).slice( 2 ) + Date.now(); }

		function finish( data ) {
			setMsg( '' );
			if ( data && data.label && labelEl ) { labelEl.textContent = data.label; }
			if ( data && typeof data.nearest !== 'undefined' ) { renderNearest( root, data.nearest ); }
			close();
		}

		// Autocomplete (debounced).
		var timer = null;
		if ( input ) {
			input.addEventListener( 'input', function () {
				var q = ( input.value || '' ).trim();
				clearTimeout( timer );
				if ( q.length < 3 ) { results.innerHTML = ''; busy( false ); return; }
				busy( true );
				timer = setTimeout( function () {
					window.ShubLocationApi.autocomplete( q, session, function ( err, list ) {
						busy( false );
						results.innerHTML = '';
						if ( err || ! list || ! list.length ) { setMsg( ! err ? 'No matching places. Try a ZIP or city.' : '', false ); return; }
						setMsg( '' );
						list.forEach( function ( p ) {
							var li = document.createElement( 'li' );
							li.className = 'shub-place-item';
							li.setAttribute( 'role', 'option' );
							li.tabIndex = 0;
							li.innerHTML = '<span class="shub-place-pin" aria-hidden="true">📍</span>' +
								'<span class="shub-place-txt"><span class="shub-place-main">' + escapeHtml( p.main || p.description ) + '</span>' +
								( p.secondary ? '<span class="shub-place-sub">' + escapeHtml( p.secondary ) + '</span>' : '' ) + '</span>';
							function pick() {
								results.innerHTML = '';
								input.value = p.main || p.description || '';
								setMsg( 'Updating availability…' );
								window.ShubLocationApi.setPlace( p.place_id, session, function ( e2, j2 ) {
									newSession();
									if ( e2 || ! j2 || ! j2.success ) { setMsg( ( j2 && j2.data && j2.data.message ) || 'Could not set that location.', true ); return; }
									finish( j2.data );
								} );
							}
							li.addEventListener( 'click', pick );
							li.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { pick(); } } );
							results.appendChild( li );
						} );
					} );
				}, 250 );
			} );
		}

		// Use my current location.
		if ( geoLink ) {
			geoLink.addEventListener( 'click', function () {
				setMsg( 'Detecting your location…' );
				window.ShubLocationApi.useMyLocation( function ( err, json ) {
					if ( err || ! json || ! json.success ) { setMsg( 'Could not get your location. Try searching above.', true ); return; }
					finish( json.data );
				} );
			} );
		}

		// Also refresh this box's panel on any global location change.
		document.addEventListener( 'shub:location-updated', function ( e ) {
			var d = e && e.detail;
			if ( ! d ) { return; }
			if ( d.label && labelEl ) { labelEl.textContent = d.label; }
			if ( typeof d.nearest !== 'undefined' ) { renderNearest( root, d.nearest ); }
		} );
	}

	function initDeliveryBoxes() {
		var boxes = document.querySelectorAll( '[data-shub-delivery]' );
		Array.prototype.forEach.call( boxes, initDeliveryBox );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () { init(); initDeliveryBoxes(); } );
	} else {
		init();
		initDeliveryBoxes();
	}
} )();
