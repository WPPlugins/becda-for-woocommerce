/* Becda for WooCommerce: product list.
 * After "suggest category" the confident rows are ticked and "apply suggestion" is picked. Rows the person ticks
 * one by one are sent as becda_picked: only those may get an unsure suggestion ("select all" does not count). */
( function ( $ ) {
	'use strict';
	var cfg = window.becdaWcList || {};
	var picked = {};

	$( function () {
		$.each( cfg.confident || [], function ( i, id ) {
			$( '#cb-select-' + parseInt( id, 10 ) ).prop( 'checked', true ).closest( 'tr' ).addClass( 'becda-wc-row-sure' );
		} );
		if ( cfg.confident && cfg.confident.length ) {
			$( '#bulk-action-selector-top' ).val( 'becda_apply' );
		}

		$( '#the-list' ).on( 'click', 'th.check-column input[type="checkbox"]', function ( e ) {
			if ( ! e.originalEvent || ! e.originalEvent.isTrusted ) {
				return;
			}
			var id = parseInt( this.value, 10 );
			if ( this.checked ) {
				picked[ id ] = true;
			} else {
				delete picked[ id ];
			}
		} );

		$( '#posts-filter' ).on( 'submit', function () {
			var ids = [];
			$( '#the-list th.check-column input[type="checkbox"]:checked' ).each( function () {
				var id = parseInt( this.value, 10 );
				if ( picked[ id ] ) {
					ids.push( id );
				}
			} );
			$( this ).find( 'input[name="becda_picked"]' ).remove();
			$( '<input type="hidden" name="becda_picked">' ).val( ids.join( ',' ) ).appendTo( this );
		} );
	} );
}( jQuery ) );
