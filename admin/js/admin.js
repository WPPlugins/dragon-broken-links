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

		// --- Result notices (instead of browser alerts) ---
		var $notices    = $( '#dragonbrokenlinks-notices' );
		var STORAGE_KEY = 'dragonbrokenlinks-notice';

		function speak( message, type ) {
			if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
				window.wp.a11y.speak( message, 'error' === type ? 'assertive' : 'polite' );
			}
		}

		// The page reloads after a successful action, so its message is
		// carried over the reload. Storage can be unavailable; the reload
		// then simply shows the updated report.
		function stashNotice( message ) {
			try {
				window.sessionStorage.setItem( STORAGE_KEY, String( message || '' ) );
			} catch ( err ) {
				// Nothing to carry over.
			}
		}

		function takeStashedNotice() {
			var message = '';
			try {
				message = window.sessionStorage.getItem( STORAGE_KEY ) || '';
				window.sessionStorage.removeItem( STORAGE_KEY );
			} catch ( err ) {
				message = '';
			}
			return message;
		}

		function openLabel( open ) {
			if ( 'menu' === open ) {
				return i18n.openMenu;
			}
			return 'post' === open ? i18n.openPost : i18n.openPattern;
		}

		function showNotice( type, message, action ) {
			if ( ! $notices.length ) {
				return;
			}
			var $p      = $( '<p>' ).text( message );
			var $notice = $( '<div class="notice is-dismissible" data-dbl-notice></div>' )
				.addClass( 'error' === type ? 'notice-error' : 'notice-success' )
				.attr( 'data-dbl-notice', type )
				.append( $p );
			if ( action && action.url ) {
				$p.append( ' ', $( '<a class="button button-small" data-dbl-notice-action></a>' ).attr( 'href', action.url ).text( action.label ) );
			}
			var $dismiss = $( '<button type="button" class="notice-dismiss"></button>' )
				.append( $( '<span class="screen-reader-text"></span>' ).text( i18n.dismissNotice ) );
			$dismiss.on( 'click', function () {
				$notice.remove();
			} );
			$notice.append( $dismiss );
			$notices.empty().append( $notice );
			speak( message, type );
		}

		function errorFrom( res ) {
			return ( res && res.data && res.data.message ) || i18n.genericErr;
		}

		function actionFrom( res ) {
			if ( res && res.data && res.data.edit_url ) {
				return { url: res.data.edit_url, label: openLabel( res.data.open ) };
			}
			return null;
		}

		var stashed = takeStashedNotice();
		if ( stashed ) {
			showNotice( 'success', stashed );
		}

		// --- Inline URL editing (Edit URL, Create redirect) ---
		var editorCount = 0;

		function closeEditor( $editor, $trigger ) {
			$editor.remove();
			if ( $trigger && $trigger.length ) {
				$trigger.trigger( 'focus' );
			}
		}

		function openEditor( $el, kind, initial, buildData ) {
			var $cell = $el.closest( 'td, th' );
			$cell.find( '[data-dbl-inline-edit]' ).remove();

			editorCount += 1;
			var id      = 'dragonbrokenlinks-inline-' + editorCount;
			var errorId = id + '-error';
			var $editor = $( '<div class="dragonbrokenlinks-inline-edit"></div>' ).attr( 'data-dbl-inline-edit', kind );
			var $label  = $( '<label class="screen-reader-text"></label>' ).attr( 'for', id ).text( 'redirect' === kind ? i18n.redirectTo : i18n.newUrl );
			var $input  = $( '<input type="url" class="regular-text" data-dbl-inline-input>' ).attr( { id: id, 'aria-describedby': errorId } ).val( initial );
			var $save   = $( '<button type="button" class="button button-primary button-small" data-dbl-inline-save></button>' ).text( i18n.save );
			var $cancel = $( '<button type="button" class="button button-small" data-dbl-inline-cancel></button>' ).text( i18n.cancel );
			var $error  = $( '<p class="dragonbrokenlinks-inline-error" data-dbl-inline-error></p>' ).attr( 'id', errorId ).hide();

			function fail( res ) {
				$error.empty().text( errorFrom( res ) );
				var action = actionFrom( res );
				if ( action ) {
					$error.append( ' ', $( '<a class="button button-small" data-dbl-inline-error-action></a>' ).attr( 'href', action.url ).text( action.label ) );
				}
				$error.show();
				speak( errorFrom( res ), 'error' );
				$save.prop( 'disabled', false ).text( i18n.save );
				$cancel.prop( 'disabled', false );
				$input.prop( 'disabled', false ).trigger( 'focus' );
			}

			function save() {
				var value = String( $input.val() || '' ).trim();
				// An empty address changes nothing, and neither does an unchanged
				// one when editing a link (a redirect to the prefilled home page
				// is a real choice).
				if ( ! value || ( 'edit-url' === kind && value === initial ) ) {
					closeEditor( $editor, $el );
					return;
				}
				$save.prop( 'disabled', true ).text( i18n.working );
				$cancel.prop( 'disabled', true );
				$input.prop( 'disabled', true );
				post( buildData( value ) )
					.done( function ( res ) {
						if ( res && res.success ) {
							stashNotice( ( res.data && res.data.message ) || i18n.done );
							window.location.reload();
							return;
						}
						fail( res );
					} )
					.fail( function ( xhr ) {
						fail( xhr && xhr.responseJSON );
					} );
			}

			$input.on( 'keydown', function ( e ) {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					save();
				} else if ( 'Escape' === e.key ) {
					e.preventDefault();
					closeEditor( $editor, $el );
				}
			} );
			$save.on( 'click', save );
			$cancel.on( 'click', function () {
				closeEditor( $editor, $el );
			} );
			$editor.on( 'keydown', function ( e ) {
				if ( 'Escape' === e.key ) {
					e.preventDefault();
					closeEditor( $editor, $el );
				}
			} );

			$editor.append( $label, $input, ' ', $save, ' ', $cancel, $error );
			$cell.append( $editor );
			$input.trigger( 'focus' );
			if ( $input[0] && $input[0].select ) {
				$input[0].select();
			}
		}

		// --- Row actions ---
		$( document ).on( 'click', '[data-dragonbrokenlinks-action]', function ( e ) {
			e.preventDefault();
			var $el    = $( this );
			var action = $el.data( 'dragonbrokenlinks-action' );
			var data   = { action: 'dragonbrokenlinks_' + action };

			if ( 'edit' === action ) {
				openEditor( $el, 'edit-url', String( $el.data( 'url' ) || '' ), function ( value ) {
					return { action: 'dragonbrokenlinks_edit', occurrence_id: $el.data( 'occurrence-id' ), new_url: value };
				} );
				return;
			}
			if ( 'create_redirect' === action ) {
				openEditor( $el, 'redirect', String( cfg.homeUrl || '' ), function ( value ) {
					return { action: 'dragonbrokenlinks_create_redirect', url_id: $el.data( 'url-id' ), target: value };
				} );
				return;
			}

			if ( 'remove' === action ) {
				if ( ! window.confirm( i18n.confirmRm ) ) { return; }
				data.occurrence_id = $el.data( 'occurrence-id' );
			} else if ( 'use_final_url' === action ) {
				if ( ! window.confirm( i18n.confirmFinal ) ) { return; }
				data.occurrence_id = $el.data( 'occurrence-id' );
			} else if ( 'dismiss' === action ) {
				if ( ! window.confirm( i18n.confirmDismiss ) ) { return; }
				data.url_id = $el.data( 'url-id' );
			} else {
				// recheck / restore
				data.url_id = $el.data( 'url-id' );
			}

			var label = $el.text();
			$el.text( i18n.working );

			post( data )
				.done( function ( res ) {
					if ( res && res.success ) {
						stashNotice( ( res.data && res.data.message ) || i18n.done );
						window.location.reload();
						return;
					}
					$el.text( label );
					showNotice( 'error', errorFrom( res ), actionFrom( res ) );
				} )
				.fail( function ( xhr ) {
					$el.text( label );
					showNotice( 'error', errorFrom( xhr && xhr.responseJSON ), actionFrom( xhr && xhr.responseJSON ) );
				} );
		} );
	} );
} )( jQuery );
