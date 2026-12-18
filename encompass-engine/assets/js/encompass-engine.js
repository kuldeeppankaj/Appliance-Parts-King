/**
 * Encompass Engine — front-end helpers.
 *
 * - Client-side pagination for the search/model parts & models tables
 *   (replaces the theme's encompass-search.js).
 * - SKU/title filter for the assembly parts list in the exploded view.
 */
( function () {
	'use strict';

	function paginate( tableId, perPage ) {
		var table = document.getElementById( tableId );
		if ( ! table ) {
			return;
		}
		var rows = Array.prototype.slice.call( table.querySelectorAll( 'tbody > tr' ) );
		if ( rows.length <= perPage ) {
			return;
		}
		var pages = Math.ceil( rows.length / perPage );
		var nav = document.getElementById( 'pagination-' + tableId );

		function show( page ) {
			rows.forEach( function ( row, i ) {
				row.style.display = ( i >= ( page - 1 ) * perPage && i < page * perPage ) ? '' : 'none';
			} );
			if ( ! nav ) {
				return;
			}
			nav.innerHTML = '';
			for ( var p = 1; p <= pages; p++ ) {
				( function ( p ) {
					var btn = document.createElement( 'button' );
					btn.type = 'button';
					btn.className = 'ee-page-btn' + ( p === page ? ' is-active' : '' );
					btn.textContent = p;
					btn.addEventListener( 'click', function () { show( p ); } );
					nav.appendChild( btn );
				} )( p );
			}
		}
		show( 1 );
	}

	function bindAssemblyFilter() {
		document.addEventListener( 'input', function ( e ) {
			if ( ! e.target || e.target.id !== 'product-search' ) {
				return;
			}
			var term = e.target.value.toLowerCase().trim();
			var items = document.querySelectorAll( '.product_list_widget li' );
			items.forEach( function ( li ) {
				var sku = ( li.getAttribute( 'data-sku' ) || '' ).toLowerCase();
				var title = ( li.textContent || '' ).toLowerCase();
				li.style.display = ( '' === term || sku.indexOf( term ) !== -1 || title.indexOf( term ) !== -1 ) ? '' : 'none';
			} );
		} );
	}

	function init() {
		paginate( 'parts-table', 10 );
		paginate( 'models-table', 10 );
		bindAssemblyFilter();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	// Re-paginate parts after the exploded view injects them via REST.
	if ( window.jQuery ) {
		window.jQuery( document ).on( 'partsLoaded', function () {} );
	}
}() );
