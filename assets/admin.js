/* global jQuery, wp, ajaxurl, chompixAdmin */
/**
 * Ajustes de Chompix: selector de logo, porcentajes de los deslizadores y vista previa (E5).
 */
( function ( $ ) {
	'use strict';

	var $table = $( '#chompix-watermark' );
	if ( ! $table.length ) {
		return;
	}

	// Mostrar los campos del tipo elegido (texto o logo).
	function syncType() {
		var type = $table.find( 'input[name$="[watermark][type]"]:checked' ).val();
		$table.find( '.chompix-wm-text' ).toggle( type === 'text' );
		$table.find( '.chompix-wm-image' ).toggle( type === 'image' );
	}
	$table.on( 'change', 'input[name$="[watermark][type]"]', syncType );
	syncType();

	// Porcentaje junto a cada deslizador.
	$table.on( 'input', '.chompix-wm-range', function () {
		$( this ).next( 'output' ).text( Math.round( this.value * 100 ) + ' %' );
	} );

	// Logo desde la biblioteca de medios: solo PNG.
	var frame;
	$( '#chompix-wm-logo-choose' ).on( 'click', function ( event ) {
		event.preventDefault();
		if ( ! frame ) {
			frame = wp.media( {
				title: chompixAdmin.chooseLogo,
				button: { text: chompixAdmin.useLogo },
				library: { type: 'image/png' },
				multiple: false,
			} );
			frame.on( 'select', function () {
				var logo = frame.state().get( 'selection' ).first().toJSON();
				var thumb = logo.sizes && logo.sizes.thumbnail ? logo.sizes.thumbnail.url : logo.url;
				$( '#chompix-wm-logo' ).val( logo.id );
				$( '#chompix-wm-logo-thumb' ).attr( 'src', thumb ).show();
			} );
		}
		frame.open();
	} );

	// Vista previa con los valores del formulario, aunque no se hayan guardado.
	$( '#chompix-wm-preview' ).on( 'click', function ( event ) {
		event.preventDefault();
		var $status = $( '#chompix-wm-preview-status' ).text( chompixAdmin.previewing );
		var data = $table.find( ':input' ).serializeArray().map( function ( field ) {
			return { name: field.name.replace( /^chompix_settings\[watermark\]/, 'watermark' ), value: field.value };
		} );
		data.push( { name: 'action', value: 'chompix_preview' }, { name: '_ajax_nonce', value: chompixAdmin.nonce } );
		$.post( ajaxurl, data )
			.done( function ( response ) {
				if ( response && response.success ) {
					$( '#chompix-wm-preview-img' ).attr( 'src', response.data.image ).show();
					$status.text( '' );
				} else {
					$status.text( ( response && response.data && response.data.message ) || chompixAdmin.previewFail );
				}
			} )
			.fail( function () {
				$status.text( chompixAdmin.previewFail );
			} );
	} );
} )( jQuery );
