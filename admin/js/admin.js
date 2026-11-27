/**
 * Dragon Broken Links Bulk tools tab: domain replace and bulk dismiss.
 * Strings come from dragonBrokenLinks.i18n.
 */
/* global jQuery, dragonBrokenLinks */
( function ( $ ) {
	'use strict';

	var cfg  = window.dragonBrokenLinks || {};
	var i18n = cfg.i18n || {};

	function speak( message, urgent ) {
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak && message ) {
			window.wp.a11y.speak( message, urgent ? 'assertive' : 'polite' );
		}
	}

	function bulk( data, $button, $status ) {
		data.nonce = cfg.bulkNonce;
		$button.prop( 'disabled', true );
		$status.text( i18n.working );
		$.post( cfg.ajaxUrl, data )
			.done( function ( res ) {
				var message = ( res && res.data && res.data.message ) || i18n.genericErr;
				$status.text( message );
				speak( message, ! ( res && res.success ) );
			} )
			.fail( function ( xhr ) {
				var res     = xhr && xhr.responseJSON;
				var message = ( res && res.data && res.data.message ) || i18n.genericErr;
				$status.text( message );
				speak( message, true );
			} )
			.always( function () {
				$button.prop( 'disabled', false );
			} );
	}

	$( function () {
		$( '#dragonbrokenlinks-domain-replace' ).on( 'click', function () {
			var $button = $( this );
			var $status = $( '#dragonbrokenlinks-replace-status' );
			var from    = String( $( '#dragonbrokenlinks-from-domain' ).val() || '' ).trim();
			var to      = String( $( '#dragonbrokenlinks-to-domain' ).val() || '' ).trim();
			if ( ! from || ! to ) {
				$status.text( i18n.needDomains );
				speak( i18n.needDomains, true );
				return;
			}
			if ( ! window.confirm( i18n.confirmDomain ) ) {
				return;
			}
			bulk( { action: 'dragonbrokenlinks_domain_replace', from_domain: from, to_domain: to }, $button, $status );
		} );

		$( '#dragonbrokenlinks-dismiss-warnings' ).on( 'click', function () {
			if ( ! window.confirm( i18n.confirmBulkDis ) ) {
				return;
			}
			bulk( { action: 'dragonbrokenlinks_bulk_dismiss', state: 'warning' }, $( this ), $( '#dragonbrokenlinks-dismiss-status' ) );
		} );
	} );
} )( jQuery );
