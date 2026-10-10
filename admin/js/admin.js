/* global jQuery, dragonBrokenLinks */
( function ( $ ) {
	'use strict';

	var cfg  = window.dragonBrokenLinks || {};
	var i18n = cfg.i18n || {};

	function post( data ) {
		data.nonce = cfg.nonce;
		return $.post( cfg.ajaxUrl, data );
	}

	// --- Scan now: drain ticks with a small client-side delay (politeness) ---
	function runScan( $btn, $status ) {
		var first   = true;
		var retried = false;

		function tick() {
			var data = { action: 'dragonbrokenlinks_scan_tick' };
			if ( first ) {
				data.start = 1;
				first      = false;
			}
			post( data )
				.done( function ( res ) {
					if ( ! res || ! res.success ) {
						$status.text( ( res && res.data && res.data.message ) || i18n.genericErr );
						$btn.prop( 'disabled', false );
						return;
					}
					retried = false;
					var p = res.data || {};
					if ( p.locked ) {
						$status.text( i18n.scanBusy );
						window.setTimeout( tick, 3000 );
						return;
					}
					$status.text( p.message || i18n.scanning );
					if ( p.done ) {
						$status.text( i18n.scanDone );
						window.location.reload();
					} else {
						window.setTimeout( tick, 400 );
					}
				} )
				.fail( function () {
					// One transient failure (a gateway hiccup, a slow tick) should not end the scan.
					if ( ! retried ) {
						retried = true;
						$status.text( i18n.retrying );
						window.setTimeout( tick, 2000 );
						return;
					}
					$status.text( i18n.genericErr );
					$btn.prop( 'disabled', false );
				} );
		}
		tick();
	}

	$( function () {
		var $btn    = $( '#dragonbrokenlinks-scan' );
		var $status = $( '#dragonbrokenlinks-scan-status' );

		$btn.on( 'click', function () {
			$btn.prop( 'disabled', true );
			$status.text( i18n.scanning );
			runScan( $btn, $status );
		} );

		// --- Bulk tools ---
		var bulkCfg = window.dragonBrokenLinksBulk || {};

		function bulk( data, $button, $status ) {
			data.nonce = bulkCfg.nonce;
			$button.prop( 'disabled', true );
			$status.text( i18n.working );
			$.post( cfg.ajaxUrl, data )
				.done( function ( res ) {
					$status.text( ( res && res.data && res.data.message ) || i18n.genericErr );
				} )
				.fail( function ( xhr ) {
					var res = xhr && xhr.responseJSON;
					$status.text( ( res && res.data && res.data.message ) || i18n.genericErr );
				} )
				.always( function () {
					$button.prop( 'disabled', false );
				} );
		}

		$( '#dragonbrokenlinks-domain-replace' ).on( 'click', function () {
			var $button = $( this );
			var $status = $( '#dragonbrokenlinks-replace-status' );
			var from    = String( $( '#dragonbrokenlinks-from-domain' ).val() || '' ).trim();
			var to      = String( $( '#dragonbrokenlinks-to-domain' ).val() || '' ).trim();
			if ( ! from || ! to ) {
				$status.text( i18n.needDomains );
				return;
			}
			if ( ! window.confirm( i18n.confirmDomain ) ) { return; }
			bulk( { action: 'dragonbrokenlinks_domain_replace', from_domain: from, to_domain: to }, $button, $status );
		} );

		$( '#dragonbrokenlinks-dismiss-warnings' ).on( 'click', function () {
			if ( ! window.confirm( i18n.confirmBulkDis ) ) { return; }
			bulk( { action: 'dragonbrokenlinks_bulk_dismiss', state: 'warning' }, $( this ), $( '#dragonbrokenlinks-dismiss-status' ) );
		} );

		// --- Row actions ---
		$( document ).on( 'click', '[data-dragonbrokenlinks-action]', function ( e ) {
			e.preventDefault();
			var $el    = $( this );
			var action = $el.data( 'dragonbrokenlinks-action' );
			var data   = { action: 'dragonbrokenlinks_' + action };

			if ( 'edit' === action ) {
				var newUrl = window.prompt( i18n.newUrl, $el.data( 'url' ) || '' );
				if ( ! newUrl || newUrl === $el.data( 'url' ) ) { return; }
				data.occurrence_id = $el.data( 'occurrence-id' );
				data.new_url       = newUrl;
			} else if ( 'remove' === action ) {
				if ( ! window.confirm( i18n.confirmRm ) ) { return; }
				data.occurrence_id = $el.data( 'occurrence-id' );
			} else if ( 'dismiss' === action ) {
				if ( ! window.confirm( i18n.confirmDismiss ) ) { return; }
				data.url_id = $el.data( 'url-id' );
			} else if ( 'create_redirect' === action ) {
				var target = window.prompt( i18n.redirectTo, cfg.homeUrl || '' );
				if ( ! target ) { return; }
				data.url_id = $el.data( 'url-id' );
				data.target = target;
			} else {
				// recheck / restore
				data.url_id = $el.data( 'url-id' );
			}

			$el.text( i18n.working );

			post( data )
				.done( function ( res ) {
					if ( ! res || ! res.success ) {
						var msg = ( res && res.data && res.data.message ) || i18n.genericErr;
						if ( res && res.data && res.data.edit_url ) {
							var ask = 'post' === res.data.open ? i18n.openPost : i18n.openPattern;
							if ( window.confirm( msg + '\n\n' + ask ) ) {
								window.location.href = res.data.edit_url;
								return;
							}
						} else {
							window.alert( msg );
						}
					}
					window.location.reload();
				} )
				.fail( function () {
					window.alert( i18n.genericErr );
					window.location.reload();
				} );
		} );
	} );
} )( jQuery );
