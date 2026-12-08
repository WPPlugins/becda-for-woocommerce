/* Becda for WooCommerce: suggestion box on the product edit screen. No build step, jQuery only. */
( function ( $ ) {
	'use strict';
	var cfg = window.becdaWc;
	if ( ! cfg ) {
		return;
	}
	var t = cfg.i18n;
	var lastTitle = null;
	var defaultCat = parseInt( cfg.defaultCat, 10 ); // wp_localize_script passes numbers as strings

	function catInput( termId ) {
		return $( '#product_catchecklist input[value="' + parseInt( termId, 10 ) + '"]' );
	}

	function hasCategory() {
		var any = false;
		$( '#product_catchecklist input:checked' ).each( function () {
			if ( parseInt( this.value, 10 ) !== defaultCat ) {
				any = true;
			}
		} );
		return any;
	}

	function select( termId ) {
		var $in = catInput( termId );
		if ( ! $in.length ) {
			return false;
		}
		catInput( defaultCat ).prop( 'checked', false );
		$in.prop( 'checked', true ).trigger( 'change' );
		$( '#product_catchecklist .becda-wc-picked' ).removeClass( 'becda-wc-picked' ).find( '.becda-wc-tag' ).remove();
		$in.closest( 'label' ).addClass( 'becda-wc-picked' ).append( ' <span class="becda-wc-tag">' + $( '<span>' ).text( t.badge ).html() + '</span>' );
		return true;
	}

	// Hidden fields read on save (Becda_WC_Admin::save_box): a pre-selection is taught only once a person confirms it.
	function markAuto( termId ) {
		$( '#becda-wc-auto' ).val( termId ? String( parseInt( termId, 10 ) ) : '' );
	}

	function markConfirmed() {
		$( '#becda-wc-auto' ).val( '' );
		$( '#becda-wc-confirm' ).val( '1' );
	}

	function confirmButton( $box, termId, $note ) {
		$( '<button type="button" class="button button-small">' ).text( t.use ).on( 'click', function () {
			if ( select( termId ) ) {
				markConfirmed();
				$( this ).remove();
				if ( $note ) {
					$note.remove();
				}
			}
		} ).appendTo( $box );
	}

	function render( d ) {
		var $box = $( '#becda-wc-result' ).empty();
		if ( ! d ) {
			return;
		}
		if ( ! d.code ) {
			$box.append( $( '<p>' ).text( t.none ) );
		} else {
			var $card = $( '<div class="becda-wc-card">' ).addClass( d.sure ? 'becda-wc-sure' : 'becda-wc-check' );
			$card.append( $( '<div class="becda-wc-label">' ).text( t.suggested ) );
			$card.append( $( '<div class="becda-wc-cat">' ).text( d.label || d.code ) );
			var $meter = $( '<div class="becda-wc-meter" role="img">' ).attr( 'aria-label', t.confidence + ' ' + d.percent + '%' );
			$meter.append( $( '<span>' ).css( 'width', d.percent + '%' ) );
			$card.append( $( '<div class="becda-wc-conf">' ).text( t.confidence + ': ' + d.percent + '% · ' + d.route_text ) ).append( $meter );
			if ( d.reason ) {
				$card.append( $( '<p class="becda-wc-reason">' ).text( t.reason + ': ' + d.reason ) );
			}
			$box.append( $card );
		}
		$.each( d.warnings || [], function ( i, w ) {
			$box.append( $( '<p class="becda-wc-warn">' ).text( w ) );
		} );
		if ( d.term_id ) {
			var $note;
			if ( d.preselect && ! hasCategory() && select( d.term_id ) ) {
				markAuto( d.term_id );
				$note = $( '<p class="becda-wc-note">' ).text( t.preselected ).appendTo( $box );
				confirmButton( $box, d.term_id, $note );
			} else if ( parseInt( cfg.unconfirmed, 10 ) === parseInt( d.term_id, 10 ) && catInput( d.term_id ).is( ':checked' ) ) {
				$note = $( '<p class="becda-wc-note">' ).text( t.unconfirmed ).appendTo( $box );
				confirmButton( $box, d.term_id, $note );
			} else if ( ! catInput( d.term_id ).is( ':checked' ) ) {
				confirmButton( $box, d.term_id, null );
			}
		}
	}

	function ask() {
		lastTitle = $( '#title' ).val() || '';
		var $sp = $( '#becda-wc-spinner' ).addClass( 'is-active' );
		$( '#becda-wc-ask' ).prop( 'disabled', true );
		$.post( cfg.ajax, {
			action: 'becda_wc_predict',
			nonce: cfg.nonce,
			post_id: cfg.postId,
			title: $( '#title' ).val() || ''
		} ).done( function ( res ) {
			if ( res && res.success ) {
				render( res.data );
			} else {
				$( '#becda-wc-result' ).empty().append( $( '<p class="becda-wc-warn">' ).text( ( res && res.data && res.data.message ) || t.failed ) );
			}
		} ).fail( function () {
			$( '#becda-wc-result' ).empty().append( $( '<p class="becda-wc-warn">' ).text( t.failed ) );
		} ).always( function () {
			$sp.removeClass( 'is-active' );
			$( '#becda-wc-ask' ).prop( 'disabled', false );
		} );
	}

	$( function () {
		$( '#becda-wc-ask' ).on( 'click', ask );
		// A person who changes the categories by hand has decided.
		$( '#taxonomy-product_cat' ).on( 'click', 'input[type="checkbox"]', function ( e ) {
			if ( e.originalEvent && e.originalEvent.isTrusted ) {
				markConfirmed();
			}
		} );
		var initial = $( '#becda-wc-result' ).data( 'initial' );
		if ( initial ) {
			render( initial );
		}
		// A product without a category gets a fresh suggestion on open (needs a name or chosen fields).
		if ( cfg.askOnOpen && ! hasCategory() && ( $( '#title' ).val() || initial ) ) {
			ask();
		}
		// New products: ask once the name is typed.
		$( '#title' ).on( 'blur', function () {
			if ( cfg.askOnOpen && ! hasCategory() && this.value && this.value !== lastTitle ) {
				ask();
			}
		} );
	} );
}( jQuery ) );
