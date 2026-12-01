/**
 * Dragon Broken Links report screen: views rail, list of problem addresses and
 * the reading pane, driven by the report AJAX actions. Every visible string comes
 * from dragonBrokenLinksReport.i18n; counts arrive formatted from the server.
 */
/* global dragonBrokenLinksReport */
( function () {
	'use strict';

	var cfg = window.dragonBrokenLinksReport || {};
	var T = cfg.i18n || {};
	var app = document.getElementById( 'dbl-app' );
	if ( ! app ) {
		return;
	}

	var VIEWS = [ 'attention', 'broken', 'review', 'suspected', 'redirected', 'dismissed', 'excluded' ];
	var VIEW_KEY = { attention: 'viewAttention', broken: 'viewBroken', review: 'viewReview', suspected: 'viewSuspected', redirected: 'viewRedirected', dismissed: 'viewDismissed', excluded: 'viewExcluded' };
	var EMPTY_KEY = { attention: [ 'emptyAttention', 'emptyAttentionT' ], broken: [ 'emptyBroken', 'emptyBrokenT' ], review: [ 'emptyReview', 'emptyReviewT' ], suspected: [ 'emptySuspected', 'emptySuspectedT' ], redirected: [ 'emptyRedirected', 'emptyRedirectT' ], dismissed: [ 'emptyDismissed', 'emptyDismissedT' ], excluded: [ 'emptyExcluded', 'emptyExcludedT' ] };
	var DEFAULT_DIR = { used: 'desc', newest: 'desc', az: 'asc', checked: 'desc', problem: 'asc' };
	// Wide-list header cells that sort: column key, label key, sort key.
	var SORT_COLUMNS = [ [ 'colAddress', 'az' ], [ 'colProblem', 'problem' ], [ 'colFound', 'used' ], [ 'colChecked', 'checked' ] ];
	var LOCKED_LIMIT = 40; // About two minutes of a background scan holding the lock.

	var el = {
		frame: document.getElementById( 'dbl-frame' ),
		report: document.getElementById( 'dbl-report' ),
		onboard: document.getElementById( 'dbl-onboard' ),
		rail: document.getElementById( 'dbl-rail' ),
		key: document.getElementById( 'dbl-key' ),
		keyBtn: document.getElementById( 'dbl-keybtn' ),
		keyPop: document.getElementById( 'dbl-keypop' ),
		viewSelect: document.getElementById( 'dbl-viewselect' ),
		title: document.getElementById( 'dbl-list-title' ),
		count: document.getElementById( 'dbl-count' ),
		tools: document.getElementById( 'dbl-tools' ),
		q: document.getElementById( 'dbl-q' ),
		type: document.getElementById( 'dbl-type' ),
		sort: document.getElementById( 'dbl-sort' ),
		note: document.getElementById( 'dbl-note' ),
		colhead: document.getElementById( 'dbl-colhead' ),
		list: document.getElementById( 'dbl-list' ),
		listcol: document.querySelector( '#dbl-report .dui-listcol' ),
		pager: document.getElementById( 'dbl-pager' ),
		detail: document.getElementById( 'dbl-detail' ),
		status: document.getElementById( 'dbl-status' ),
		headRight: document.getElementById( 'dbl-headright' ),
		scan: document.getElementById( 'dbl-scan' ),
		toast: document.getElementById( 'dbl-toast' )
	};

	var boot = window.dragonBrokenLinksReportBoot || {};
	var args = boot.args || {};
	var S = {
		view: VIEWS.indexOf( args.view ) >= 0 ? args.view : 'attention',
		q: args.q || '',
		type: args.type || 'all',
		sort: DEFAULT_DIR[ args.sort ] ? args.sort : 'used',
		dir: 'asc' === args.dir || 'desc' === args.dir ? args.dir : '',
		page: args.page || 1,
		data: null,
		rows: [],
		sel: null,
		detail: null,
		detailFor: null,
		detailErr: '',
		listErr: '',
		draft: {},
		fixOpen: false,
		removeOpen: false,
		redirOpen: false,
		showAll: false,
		busy: '', // The action in flight; kept across navigation until its response arrives.
		placeErr: {},
		scan: null,
		listSeq: 0,
		detailSeq: 0,
		loading: false,
		pageLoading: false
	};

	/* ---------- helpers ---------- */
	function esc( value ) {
		return String( null === value || undefined === value ? '' : value ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	// One pass over %s and %1$s placeholders; replacements are never re-read,
	// so a "%2$s" or "$&" inside a post title stays as typed.
	function fill( str, values ) {
		var i = 0;
		return String( str || '' ).replace( /%(?:(\d+)\$)?s/g, function ( m, n ) {
			var v = n ? values[ parseInt( n, 10 ) - 1 ] : values[ i++ ];
			return undefined === v ? '' : String( v );
		} );
	}

	function fmt( str ) {
		return fill( str, Array.prototype.slice.call( arguments, 1 ) );
	}

	// Escapes the translated template, then drops in HTML that is already safe.
	function fmtHtml( str ) {
		return fill( esc( str ), Array.prototype.slice.call( arguments, 1 ) );
	}

	var numberFormat = null;
	try {
		numberFormat = new Intl.NumberFormat( cfg.locale || undefined );
	} catch ( e ) {
		numberFormat = null;
	}
	function num( n ) {
		n = Number( n ) || 0;
		return numberFormat ? numberFormat.format( n ) : String( n );
	}

	function speak( message, urgent ) {
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak && message ) {
			window.wp.a11y.speak( message, urgent ? 'assertive' : 'polite' );
		}
	}

	function svg( d, size, stroke, cls ) {
		return '<svg' + ( cls ? ' class="' + cls + '"' : '' ) + ' width="' + ( size || 16 ) + '" height="' + ( size || 16 ) + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' + ( stroke || 2 ) + '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + d + '</svg>';
	}
	var ICON = {
		open: svg( '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>', 15, 2, 'dui-flip' ),
		up: svg( '<path d="m18 15-6-6-6 6"/>', 16, 2.2 ),
		down: svg( '<path d="m6 9 6 6 6-6"/>', 16, 2.2 ),
		close: svg( '<path d="M18 6 6 18M6 6l12 12"/>', 16, 2.2 ),
		back: svg( '<path d="M19 12H5"/><path d="m12 19-7-7 7-7"/>', 16, 2.2, 'dui-flip' ),
		scan: svg( '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>', 15, 2.4 ),
		recheck: svg( '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>', 15 ),
		hide: svg( '<path d="M9.9 4.2A9.6 9.6 0 0 1 12 4c7 0 10 8 10 8a17 17 0 0 1-2.2 3.4"/><path d="M6.6 6.6A16.6 16.6 0 0 0 2 12s3 8 10 8a9.7 9.7 0 0 0 5.4-1.6"/><path d="m2 2 20 20"/>', 15 ),
		restore: svg( '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>', 15 ),
		info: svg( '<circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><path d="M12 8h.01"/>', 18 ),
		lock: svg( '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>', 18 ),
		clock: svg( '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>', 18 ),
		link: svg( '<path d="M10 14a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 10a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/>', 14 ),
		image: svg( '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/>', 14 ),
		embed: svg( '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="m10 9 5 3-5 3z"/>', 14 )
	};

	// The pane replaces the list (narrow screens): decided by the layout itself.
	function singlePane() {
		return !! el.listcol && el.report.classList.contains( 'is-open' ) && 'none' === window.getComputedStyle( el.listcol ).display;
	}

	function viewHas( view, state ) {
		if ( 'attention' === view ) {
			return 'broken' === state || 'review' === state;
		}
		return view === state;
	}

	function rowIndex( id ) {
		for ( var i = 0; i < S.rows.length; i++ ) {
			if ( S.rows[ i ].id === id ) {
				return i;
			}
		}
		return -1;
	}

	/* ---------- AJAX ---------- */
	function post( action, data ) {
		var body = new window.URLSearchParams();
		body.append( 'action', 'dragonbrokenlinks_' + action );
		body.append( 'nonce', cfg.nonce || '' );
		Object.keys( data || {} ).forEach( function ( k ) {
			body.append( k, null === data[ k ] || undefined === data[ k ] ? '' : String( data[ k ] ) );
		} );
		return window.fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json().catch( function () {
					return { success: false, data: {} };
				} );
			} )
			.then( function ( json ) {
				return { ok: !! ( json && json.success ), data: ( json && json.data ) || {} };
			} )
			.catch( function () {
				return { ok: false, data: {} };
			} );
	}

	function errorOf( res ) {
		return ( res && res.data && res.data.message ) || T.genericErr;
	}

	/* ---------- toast: shown, and spoken once through wp.a11y ---------- */
	var toastTimer = null;
	var toastUndo = null;
	var toastMs = 4500;
	var isMac = /Mac|iPhone|iPad/.test( window.navigator.platform || window.navigator.userAgent || '' );
	var undoKey = isMac ? T.keyCmdZ : T.keyCtrlZ;
	// A keyboard is likely only with a fine pointer that can hover.
	var keyboardLikely = !! ( window.matchMedia && window.matchMedia( '(hover: hover) and (pointer: fine)' ).matches );

	function hideToast() {
		window.clearTimeout( toastTimer );
		el.toast.hidden = true;
		toastUndo = null;
	}

	function armToast() {
		window.clearTimeout( toastTimer );
		toastTimer = window.setTimeout( hideToast, toastMs );
	}

	// While another action runs, the undo waits for it (the toast stays) and
	// runs as soon as that action finishes.
	var pendingUndo = null;
	function runUndo() {
		var undo = toastUndo;
		if ( ! undo ) {
			return;
		}
		if ( S.busy ) {
			pendingUndo = undo;
			window.clearTimeout( toastTimer );
			return;
		}
		hideToast();
		undo();
	}

	// Every action ends here: the open pane is drawn again so its buttons
	// come back, then a queued undo runs.
	function clearBusy() {
		S.busy = '';
		if ( null !== S.sel ) {
			renderDetail();
		}
		if ( pendingUndo ) {
			var undo = pendingUndo;
			pendingUndo = null;
			if ( toastUndo === undo ) {
				hideToast();
			}
			undo();
		}
	}

	// Shown, and spoken once through wp.a11y. While hovered or focused the
	// toast stays; Undo also answers Ctrl+Z (Command+Z on a Mac).
	var toastSeq = 0; // Counts toasts, so a late result only replaces its own.

	function toast( message, undo, urgent ) {
		var t = el.toast;
		if ( ! t || ! message ) {
			return;
		}
		toastSeq += 1;
		toastUndo = undo || null;
		t.innerHTML = '<span>' + esc( message ) + '</span>' + ( undo ? '<button type="button" data-dbl-undo' + ( keyboardLikely ? ' aria-keyshortcuts="' + ( isMac ? 'Meta+Z' : 'Control+Z' ) + '"' : '' ) + '>' + esc( T.undo ) + '</button>' + ( keyboardLikely ? '<span class="dbl-toast-key" aria-hidden="true">' + esc( undoKey ) + '</span>' : '' ) : '' );
		t.hidden = false;
		if ( undo ) {
			t.querySelector( 'button' ).addEventListener( 'click', runUndo );
		}
		speak( undo && keyboardLikely ? message + ' ' + fmt( T.undoPress, undoKey ) : message, urgent );
		// On touch screens the toast sits over the content: it leaves sooner.
		toastMs = undo ? ( keyboardLikely ? 8000 : 5000 ) : ( keyboardLikely ? 4500 : 3500 );
		if ( ! t.matches( ':hover' ) && ! t.contains( document.activeElement ) ) {
			armToast();
		} else {
			window.clearTimeout( toastTimer );
		}
	}

	if ( el.toast ) {
		el.toast.addEventListener( 'mouseenter', function () {
			window.clearTimeout( toastTimer );
		} );
		el.toast.addEventListener( 'focusin', function () {
			window.clearTimeout( toastTimer );
		} );
		el.toast.addEventListener( 'mouseleave', function () {
			if ( ! el.toast.hidden && ! el.toast.contains( document.activeElement ) ) {
				armToast();
			}
		} );
		el.toast.addEventListener( 'focusout', function ( e ) {
			if ( ! el.toast.hidden && ! el.toast.contains( e.relatedTarget ) && ! el.toast.matches( ':hover' ) ) {
				armToast();
			}
		} );
	}

	function fail( res ) {
		toast( errorOf( res ), null, true );
	}

	/* ---------- frame size: fills the window below its real top ---------- */
	function sizeFrame() {
		if ( ! el.frame ) {
			return;
		}
		var top = Math.round( el.frame.getBoundingClientRect().top + ( window.scrollY || window.pageYOffset || 0 ) ) + 'px';
		app.style.setProperty( '--dui-top', top );
	}

	/* ---------- address bar ---------- */
	function syncUrl() {
		if ( ! window.history || ! window.history.replaceState ) {
			return;
		}
		try {
			var url = new window.URL( window.location.href );
			[ 'view', 's', 'type', 'sort', 'dir', 'paged', 'state' ].forEach( function ( k ) {
				url.searchParams.delete( k );
			} );
			if ( 'attention' !== S.view ) {
				url.searchParams.set( 'view', S.view );
			}
			if ( S.q ) {
				url.searchParams.set( 's', S.q );
			}
			if ( 'all' !== S.type ) {
				url.searchParams.set( 'type', S.type );
			}
			if ( 'used' !== S.sort ) {
				url.searchParams.set( 'sort', S.sort );
			}
			if ( sortDir() !== DEFAULT_DIR[ S.sort ] ) {
				url.searchParams.set( 'dir', sortDir() );
			}
			if ( S.page > 1 ) {
				url.searchParams.set( 'paged', String( S.page ) );
			}
			window.history.replaceState( null, '', url.toString() );
		} catch ( e ) {
			// Nothing to keep in the address bar.
		}
	}

	/* ---------- list ---------- */
	// Resolves to true when this load was the latest and applied.
	// opts.stable: keep the rows already shown in their order (work in
	// progress), refresh their data, append rows that moved onto this page.
	// opts.page: the page to load (S.page changes only when it applies).
	var quietPending = false;
	function loadList( opts ) {
		opts = opts || {};
		if ( opts.quiet && ( S.pageLoading || S.loading ) ) {
			quietPending = true; // Runs after the load in progress.
			return window.Promise.resolve( null );
		}
		var seq = ++S.listSeq;
		var page = opts.page || S.page;
		if ( ! opts.quiet ) {
			el.list.setAttribute( 'aria-busy', 'true' );
			S.loading = true;
			S.listErr = '';
			if ( ! S.rows.length ) {
				renderList();
			}
		}
		return post( 'report_list', { view: S.view, q: S.q, type: S.type, sort: S.sort, dir: sortDir(), page: page } ).then( function ( res ) {
			if ( seq !== S.listSeq ) {
				return null; // Superseded by a newer load.
			}
			S.loading = false;
			el.list.removeAttribute( 'aria-busy' );
			if ( quietPending && ! opts.quiet && ! S.pageLoading ) {
				quietPending = false;
				window.setTimeout( function () {
					loadList( { stable: true, quiet: true } );
				}, 0 );
			}
			if ( ! res.ok ) {
				if ( ! opts.quiet && ! S.rows.length ) {
					S.listErr = errorOf( res ); // Shown in place of the rows, as an alert.
					renderList();
				} else {
					fail( res ); // Rows stay on screen: the toast says it failed.
				}
				return false;
			}
			S.listErr = '';
			applyList( res.data, !! opts.stable, !! opts.quiet, !! opts.keepSel );
			return true;
		} );
	}

	function applyList( data, stable, quiet, keepSel ) {
		var fresh = Array.isArray( data.rows ) ? data.rows : [];
		if ( stable && S.rows.length ) {
			var byId = {};
			fresh.forEach( function ( r ) {
				byId[ r.id ] = r;
			} );
			// Rows already on screen stay (a fix can sort one onto a later
			// page, or a title search stop matching it); they leave only when
			// an action says so.
			var kept = S.rows.map( function ( r ) {
				var newer = byId[ r.id ];
				delete byId[ r.id ];
				return newer || r;
			} );
			fresh.forEach( function ( r ) {
				if ( byId[ r.id ] ) {
					kept.push( r );
				}
			} );
			fresh = kept;
		}
		S.data = data;
		S.rows = fresh;
		if ( DEFAULT_DIR[ data.sort ] ) {
			S.sort = data.sort;
		}
		if ( 'asc' === data.dir || 'desc' === data.dir ) {
			S.dir = data.dir;
		}
		if ( data.page ) {
			S.page = data.page;
		}
		if ( ! stable && ! keepSel && null !== S.sel && rowIndex( S.sel ) < 0 ) {
			S.sel = null;
			S.detail = null;
			S.detailFor = null;
			S.detailErr = '';
		}
		syncUrl();
		if ( keepSel || ( quiet && ( null === S.sel || rowIndex( S.sel ) >= 0 ) ) ) {
			// A background refresh: rows and counts only. The reading pane is
			// left alone (only its position line follows) so focus stays put.
			renderStatus();
			renderRail();
			renderList();
			updatePos();
			return;
		}
		renderAll();
	}

	// The element that has focus inside a container, as a selector that finds
	// its replacement after the container is drawn again.
	function focusKey( container ) {
		var a = document.activeElement;
		if ( ! a || ! container.contains( a ) ) {
			return '';
		}
		var attrs = [ 'data-dbl-row', 'data-dbl-pager', 'data-dbl-view', 'data-dbl-show-suspected', 'data-dbl-colsort' ];
		for ( var i = 0; i < attrs.length; i++ ) {
			if ( a.hasAttribute( attrs[ i ] ) ) {
				return '[' + attrs[ i ] + '="' + a.getAttribute( attrs[ i ] ) + '"]';
			}
		}
		return a.hasAttribute( 'data-act' ) ? '[data-act="' + a.getAttribute( 'data-act' ) + '"]' : '';
	}

	function refocusIn( container, key ) {
		if ( ! key ) {
			return;
		}
		var n = container.querySelector( key );
		if ( n && ! n.disabled ) {
			n.focus( { preventScroll: true } );
		}
	}

	// Position and previous/next in the pane's toolbar, without redrawing it.
	// The open link can be off the rows shown (a re-sort keeps it open): then
	// there is no position, Next opens the first row shown and Previous needs
	// an earlier page.
	function navState() {
		var idx = rowIndex( S.sel );
		var total = S.data && S.data.total ? S.data.total : S.rows.length;
		var offset = ( ( S.data && S.data.per_page ) || 25 ) * ( S.page - 1 );
		var morePages = !! S.data && S.page < S.data.pages;
		return {
			pos: idx >= 0 ? fmt( T.posOf, num( offset + idx + 1 ), num( total ) ) : '',
			prevOff: ( idx <= 0 && S.page <= 1 ) || S.pageLoading,
			nextOff: ( idx >= 0 ? idx >= S.rows.length - 1 && ! morePages : ! S.rows.length && ! morePages ) || S.pageLoading
		};
	}

	function updatePos() {
		var n = navState();
		var posEl = el.detail.querySelector( '.dui-pos' );
		if ( posEl ) {
			posEl.textContent = n.pos;
			posEl.hidden = ! n.pos;
		}
		var prev = el.detail.querySelector( '[data-dbl-tool="prev"]' );
		var next = el.detail.querySelector( '[data-dbl-tool="next"]' );
		if ( prev ) {
			prev.disabled = n.prevOff;
		}
		if ( next ) {
			next.disabled = n.nextOff;
		}
	}

	function renderAll() {
		renderStatus();
		renderOnboard();
		renderRail();
		renderList();
		renderDetail();
		sizeFrame();
		markKeySeen();
	}

	function renderStatus() {
		if ( ! el.status ) {
			return;
		}
		if ( S.scan ) {
			el.status.textContent = S.scan.message || T.scanning;
		} else if ( S.data && S.data.status ) {
			el.status.textContent = S.data.status;
		}
		if ( el.headRight ) {
			el.headRight.hidden = ! S.scan && !! S.data && ! S.data.has_scanned;
		}
		if ( el.scan ) {
			// aria-disabled, not disabled: a keyboard user keeps focus on it.
			el.scan.setAttribute( 'aria-disabled', S.scan ? 'true' : 'false' );
			el.scan.innerHTML = S.scan ? '<span class="dui-spin" aria-hidden="true"></span><span>' + esc( T.scanningButton ) + '</span>' : ICON.scan + '<span>' + esc( T.scanNow ) + '</span>';
		}
	}

	function renderOnboard() {
		var fresh = S.data && ! S.data.has_scanned;
		el.onboard.hidden = ! fresh;
		el.report.hidden = !! fresh;
		if ( ! fresh ) {
			el.onboard.innerHTML = '';
			return;
		}
		var scanning = !! S.scan;
		var html = '<div><h2>' + esc( scanning ? T.firstScanTitle : T.onboardTitle ) + '</h2><p style="margin-top:10px">' + esc( scanning ? T.firstScanText : T.onboardText ) + '</p></div>';
		if ( scanning ) {
			var total = S.scan.total || 0;
			var done = S.scan.done || 0;
			var pct = total > 0 ? Math.min( 100, Math.round( ( done / total ) * 100 ) ) : 0;
			html += '<div style="display:flex;flex-direction:column;gap:10px"><div style="font-size:13.5px;font-weight:600">' + esc( S.scan.message || T.scanning ) + '</div>' +
				'<div class="dui-progress" role="progressbar" aria-label="' + esc( T.scanProgress ) + '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + pct + '"><span style="width:' + pct + '%"></span></div></div>';
		} else {
			html += '<div><button type="button" class="dui-btn dbl-btn-scan" data-act="scan" data-dbl-first-scan>' + ICON.scan + '<span>' + esc( T.onboardButton ) + '</span></button></div>';
		}
		html += '<ul class="dbl-points"><li>' + ICON.clock + '<span>' + esc( T.pointLeave ) + '</span></li><li>' + ICON.lock + '<span>' + esc( T.pointLocal ) + '</span></li><li>' + ICON.info + '<span>' + esc( T.pointThree ) + '</span></li></ul>';
		el.onboard.innerHTML = html;
	}

	function counts() {
		return ( S.data && S.data.counts ) || {};
	}

	function sortDir() {
		return S.dir || DEFAULT_DIR[ S.sort ] || 'desc';
	}

	function sortLabel( sort, dir ) {
		var key = 'sort' + sort.charAt( 0 ).toUpperCase() + sort.slice( 1 ) + ( 'asc' === dir ? 'Asc' : 'Desc' );
		return T[ key ] || '';
	}

	// The dropdown lists each sort in its usual direction, plus the current
	// one when a column header reversed it, so it never shows another order.
	function renderSortSelect() {
		var dir = sortDir();
		var opts = Object.keys( DEFAULT_DIR ).map( function ( k ) {
			return [ k + ':' + DEFAULT_DIR[ k ], sortLabel( k, DEFAULT_DIR[ k ] ) ];
		} );
		var current = S.sort + ':' + dir;
		if ( dir !== DEFAULT_DIR[ S.sort ] ) {
			opts.push( [ current, sortLabel( S.sort, dir ) ] );
		}
		el.sort.innerHTML = opts.map( function ( o ) {
			return '<option value="' + o[ 0 ] + '">' + esc( o[ 1 ] ) + '</option>';
		} ).join( '' );
		el.sort.value = current;
	}

	function colheadHtml() {
		var dir = sortDir();
		var cells = SORT_COLUMNS.map( function ( c ) {
			var on = c[ 1 ] === S.sort;
			var chev = on ? ( 'asc' === dir ? ICON.up : ICON.down ) : '';
			return '<div><button type="button" class="dui-colbtn' + ( on ? ' is-on' : '' ) + '" data-act="colsort" data-v="' + c[ 1 ] + '" data-dbl-colsort="' + c[ 1 ] + '" aria-pressed="' + ( on ? 'true' : 'false' ) + '" aria-label="' + esc( colName( c, on, dir ) ) + '">' + esc( T[ c[ 0 ] ] ) + chev + '</button></div>';
		} ).join( '' );
		return '<div class="dui-colhead" role="group" aria-label="' + esc( T.sortTable ) + '"><div class="dui-colrow"><div class="dbl-colnone" aria-hidden="true"></div>' + cells + '</div></div>';
	}

	function renderColhead() {
		var wide = null === S.sel;
		var colKey = focusKey( el.colhead );
		el.colhead.innerHTML = wide && S.rows.length ? colheadHtml() : '';
		refocusIn( el.colhead, colKey );
		el.report.classList.toggle( 'has-colhead', wide && S.rows.length > 0 );
	}

	// The name a header button reads out: what it does, or how the list is
	// sorted when it is the active column.
	function colName( c, active, dir ) {
		if ( ! active ) {
			return fmt( T.sortByCol, T[ c[ 0 ] ] );
		}
		var key = 'dir' + c[ 1 ].charAt( 0 ).toUpperCase() + c[ 1 ].slice( 1 ) + ( 'asc' === dir ? 'Asc' : 'Desc' );
		return fmt( T.colSortedAs, T[ c[ 0 ] ], T[ key ] || '' );
	}

	// A new order: page 1 again, the rows stay on screen until it arrives
	// (so the header row and focus stay put) and an open link stays open.
	function setSort( sort, dir, fromHeader ) {
		var before = { sort: S.sort, dir: S.dir, page: S.page };
		S.sort = sort;
		S.dir = dir;
		S.page = 1;
		renderSortSelect();
		if ( fromHeader ) {
			renderColhead();
		}
		loadList( { keepSel: true } ).then( function ( applied ) {
			if ( false === applied ) {
				// The new order did not load: the controls go back to the order
				// still on screen (the toast has said why).
				S.sort = before.sort;
				S.dir = before.dir;
				S.page = before.page;
				syncUrl();
				renderSortSelect();
				renderList();
				return;
			}
			if ( ! applied || ! fromHeader ) {
				return;
			}
			var col = SORT_COLUMNS.filter( function ( c ) {
				return c[ 1 ] === S.sort;
			} )[ 0 ];
			if ( col ) {
				speak( colName( col, true, sortDir() ) );
			}
			var b = el.colhead.querySelector( '[data-dbl-colsort="' + S.sort + '"]' );
			if ( b && ( document.activeElement === document.body || ! document.activeElement ) ) {
				b.focus();
			}
		} );
	}

	function renderRail() {
		var c = counts();
		function item( v, cls, dot ) {
			var on = S.view === v;
			return '<button type="button" class="dui-view ' + cls + ( on ? ' is-on' : '' ) + ( dot ? ' is-' + v : '' ) + '" data-act="view" data-v="' + v + '" data-dbl-view="' + v + '"' + ( on ? ' aria-current="true"' : '' ) + '>' +
				( dot ? '<span class="dui-dot dbl-sdot" aria-hidden="true"></span>' : '' ) + esc( T[ VIEW_KEY[ v ] ] ) + '<span class="dui-n">' + esc( num( c[ v ] ) ) + '</span></button>';
		}
		var railKey = focusKey( el.rail );
		el.rail.innerHTML = item( 'attention', '', false ) + item( 'broken', 'is-child', true ) + item( 'review', 'is-child', true ) +
			'<div class="dui-sep" role="separator"></div>' + item( 'suspected', '', true ) + item( 'redirected', '', true ) +
			'<div class="dui-sep" role="separator"></div>' + item( 'dismissed', 'is-quiet', false ) + item( 'excluded', 'is-quiet', false );
		el.viewSelect.innerHTML = VIEWS.map( function ( v ) {
			var indent = 'broken' === v || 'review' === v ? ' ' : '';
			return '<option value="' + v + '" data-dbl-view="' + v + '">' + esc( indent + T[ VIEW_KEY[ v ] ] + ' (' + num( c[ v ] ) + ')' ) + '</option>';
		} ).join( '' );
		el.viewSelect.value = S.view;
		refocusIn( el.rail, railKey );
	}

	function typeIcon( type ) {
		return ICON[ type ] || ICON.link;
	}

	function renderList() {
		var listKey = focusKey( el.list );
		var pagerKey = focusKey( el.pager );
		var d = S.data || {};
		var wide = null === S.sel;
		var mixed = 'attention' === S.view;
		el.report.classList.toggle( 'is-open', ! wide );
		el.title.textContent = T[ VIEW_KEY[ S.view ] ] || '';
		el.count.textContent = d.summary || '';
		var filtered = '' !== S.q || 'all' !== S.type;
		el.tools.hidden = ! ( d.view_total > 0 || filtered );
		if ( document.activeElement !== el.q ) {
			el.q.value = S.q;
		}
		el.type.value = S.type;
		renderSortSelect();
		el.note.hidden = ! d.note;
		el.note.textContent = d.note || '';

		renderColhead();

		if ( ! S.rows.length && S.listErr ) {
			el.list.innerHTML = '<li><div class="dui-blank" role="alert"><h3>' + esc( T.listErrTitle ) + '</h3><p>' + esc( S.listErr ) + '</p><div><button type="button" class="dui-btn dbl-btn-sm" data-act="retry">' + esc( T.tryAgain ) + '</button></div></div></li>';
		} else if ( ! S.rows.length && S.loading ) {
			el.list.innerHTML = '<li><div class="dbl-loading"><span class="dui-spin" aria-hidden="true"></span>' + esc( T.loading ) + '</div></li>';
		} else if ( ! S.rows.length ) {
			el.list.innerHTML = '<li>' + emptyHtml( filtered ) + '</li>';
		} else {
			el.list.innerHTML = S.rows.map( function ( r ) {
				var prob = ( mixed ? '<span class="dui-sword">' + esc( r.state_label ) + '</span> · ' : '' ) + esc( r.reason );
				var on = r.id === S.sel;
				if ( wide ) {
					return '<li class="is-' + esc( r.state ) + '"><button type="button" class="dui-item is-wide" data-act="sel" data-v="' + r.id + '" data-dbl-row="' + r.id + '">' +
						'<span class="dui-dot dbl-sdot" aria-hidden="true"></span>' +
						'<span class="dbl-addrcell"><span class="dbl-ticon" title="' + esc( r.type_label ) + '">' + typeIcon( r.type ) + '</span><span class="dui-addr dui-line" dir="ltr" title="' + esc( r.display ) + '">' + esc( r.display ) + '</span></span>' +
						'<span class="dui-prob dui-line" title="' + esc( ( mixed ? r.state_label + ' · ' : '' ) + r.reason ) + '">' + prob + '</span>' +
						'<span class="dui-meta dui-line" title="' + esc( r.where ) + '">' + esc( r.where ) + '</span>' +
						'<span class="dui-meta dui-line">' + esc( r.checked ) + '</span></button></li>';
				}
				return '<li class="is-' + esc( r.state ) + '"><button type="button" class="dui-item' + ( on ? ' is-on' : '' ) + '" data-act="sel" data-v="' + r.id + '" data-dbl-row="' + r.id + '"' + ( on ? ' aria-current="true"' : '' ) + '>' +
					'<span class="dui-dot dbl-sdot" aria-hidden="true"></span>' +
					'<span class="dui-stack"><span class="dui-addr dui-line" dir="ltr">' + esc( r.display ) + '</span><span class="dui-prob dui-line">' + prob + '</span><span class="dui-meta dui-line">' + esc( r.type_label ) + ' · ' + esc( r.where ) + '</span></span></button></li>';
			} ).join( '' );
		}

		if ( d.pages > 1 ) {
			el.pager.innerHTML = '<div class="dui-pager"><span class="dui-muted" style="font-size:13px;font-variant-numeric:tabular-nums">' + esc( d.range ) + '</span><span style="display:flex;gap:6px">' +
				'<button type="button" class="dui-btn dbl-btn-sm" data-act="page" data-v="-1" data-dbl-pager="prev"' + ( S.page <= 1 || S.pageLoading ? ' disabled' : '' ) + '>' + esc( T.previous ) + '</button>' +
				'<button type="button" class="dui-btn dbl-btn-sm" data-act="page" data-v="1" data-dbl-pager="next"' + ( S.page >= d.pages || S.pageLoading ? ' disabled' : '' ) + '>' + esc( T.next ) + '</button></span></div>';
		} else {
			el.pager.innerHTML = '';
		}
		refocusIn( el.list, listKey );
		refocusIn( el.pager, pagerKey );
	}

	function emptyHtml( filtered ) {
		var c = counts();
		if ( filtered ) {
			return '<div class="dui-blank"><h3>' + esc( T.noMatchTitle ) + '</h3><p>' + esc( T.noMatchText ) + '</p><div><button type="button" class="dui-btn dbl-btn-sm" data-act="clearq">' + esc( T.clearSearch ) + '</button></div></div>';
		}
		if ( ( 'attention' === S.view || 'broken' === S.view ) && c.suspected > 0 ) {
			return '<div class="dui-blank" data-dbl-waiting><h3>' + esc( T.waitTitle ) + '</h3><p>' + esc( T.waitText ) + '</p>' + stepsHtml( null ) +
				'<div><button type="button" class="dui-btn" data-act="view" data-v="suspected" data-dbl-show-suspected>' + esc( fmt( T.waitButton, num( c.suspected ) ) ) + '</button></div></div>';
		}
		var k = EMPTY_KEY[ S.view ] || EMPTY_KEY.attention;
		return '<div class="dui-blank"><h3>' + esc( T[ k[ 0 ] ] ) + '</h3><p>' + esc( T[ k[ 1 ] ] ) + '</p></div>';
	}

	function stepsHtml( s ) {
		return '<ol class="dui-steps">' +
			'<li><span class="dui-stepdot is-done" aria-hidden="true">1</span><div><strong>' + esc( T.stepFirst ) + '</strong><span class="dui-muted">' + esc( s && s.first ? s.first : T.stepDuringScan ) + '</span></div></li>' +
			'<li><span class="dui-stepdot" aria-hidden="true">2</span><div><strong>' + esc( T.stepSecond ) + '</strong><span class="dui-muted">' + esc( s && s.next ? s.next : T.stepLater ) + '</span></div></li>' +
			'<li><span class="dui-stepdot" aria-hidden="true">3</span><div><strong>' + esc( T.stepThird ) + '</strong><span class="dui-muted">' + esc( s && s.after ? s.after : T.stepAfter ) + '</span></div></li>' +
			'<li><span class="dui-stepdot is-warn" aria-hidden="true">!</span><div><strong>' + esc( T.stepStill ) + '</strong><span class="dui-muted">' + esc( T.stepStillText ) + '</span></div></li></ol>';
	}

	/* ---------- reading pane ---------- */
	function headHtml( d ) {
		var busy = !! S.busy;
		var tools = '';
		if ( d && 'dismissed' !== d.state && 'excluded' !== d.state ) {
			tools = '<button type="button" class="dui-btn dui-tool" data-act="recheck" data-dbl-tool="recheck" aria-label="' + esc( T.recheck ) + '" title="' + esc( T.recheckTitle ) + '"' + ( busy ? ' disabled' : '' ) + '>' + ( 'recheck' === S.busy ? '<span class="dui-spin" aria-hidden="true"></span>' : ICON.recheck ) + '<span class="dui-tlabel">' + esc( T.recheck ) + '</span></button>' +
				'<button type="button" class="dui-btn dui-tool" data-act="dismiss" data-dbl-tool="dismiss" aria-label="' + esc( T.dismiss ) + '" title="' + esc( T.dismissTitle ) + '"' + ( busy ? ' disabled' : '' ) + '>' + ICON.hide + '<span class="dui-tlabel">' + esc( T.dismiss ) + '</span></button>';
		} else if ( d && 'dismissed' === d.state ) {
			tools = '<button type="button" class="dui-btn dui-tool" data-act="restore" data-dbl-tool="restore" aria-label="' + esc( T.restore ) + '" title="' + esc( T.restoreTitle ) + '"' + ( busy ? ' disabled' : '' ) + '>' + ICON.restore + '<span class="dui-tlabel">' + esc( T.restore ) + '</span></button>';
		}
		var nav = navState();
		return '<div class="dui-dhead"><div class="dui-measure">' +
			'<button type="button" class="dui-btn dui-tool" data-act="close" data-dbl-tool="close" aria-label="' + esc( T.close ) + '" title="' + esc( T.closeTitle ) + '"><span class="dui-closeicon">' + ICON.close + '</span><span class="dui-backlabel">' + ICON.back + '<span class="dbl-keep">' + esc( T.allLinks ) + '</span></span></button>' +
			( tools ? '<span class="dui-vsep" aria-hidden="true"></span>' + tools : '' ) +
			'<span class="dui-nav"><span class="dui-pos"' + ( nav.pos ? '' : ' hidden' ) + '>' + esc( nav.pos ) + '</span>' +
			'<button type="button" class="dui-btn dui-tool dbl-btn-icon" data-act="step" data-v="-1" data-dbl-tool="prev" aria-label="' + esc( T.prevLink ) + '" title="' + esc( T.prevLink ) + '"' + ( nav.prevOff ? ' disabled' : '' ) + '>' + ICON.up + '</button>' +
			'<button type="button" class="dui-btn dui-tool dbl-btn-icon" data-act="step" data-v="1" data-dbl-tool="next" aria-label="' + esc( T.nextLink ) + '" title="' + esc( T.nextLink ) + '"' + ( nav.nextOff ? ' disabled' : '' ) + '>' + ICON.down + '</button></span>' +
			'</div></div>';
	}

	// Draws the pane, keeping focus (and the caret in a field) on the same
	// control when it is drawn again; explicit focus moves happen after this.
	function renderDetail() {
		var a = document.activeElement;
		var key = '';
		var caret = null;
		if ( a && el.detail.contains( a ) ) {
			var attrs = [ 'data-dbl-save', 'data-dbl-tool', 'data-dbl-remove', 'data-dbl-fix-field', 'data-dbl-redirect-field', 'data-dbl-redirect-save', 'data-dbl-remove-open', 'data-dbl-media', 'data-dbl-suggest' ];
			for ( var i = 0; i < attrs.length && ! key; i++ ) {
				if ( a.hasAttribute( attrs[ i ] ) ) {
					key = '[' + attrs[ i ] + ( a.getAttribute( attrs[ i ] ) ? '="' + a.getAttribute( attrs[ i ] ) + '"' : '' ) + ']';
				}
			}
			if ( 'INPUT' === a.tagName ) {
				caret = [ a.selectionStart, a.selectionEnd ];
			}
		}
		drawDetail();
		if ( key ) {
			var n = el.detail.querySelector( key );
			if ( n && ! n.disabled ) {
				n.focus( { preventScroll: true } );
				if ( caret && n.setSelectionRange ) {
					try {
						n.setSelectionRange( caret[ 0 ], caret[ 1 ] );
					} catch ( e ) {
						// Not a text field.
					}
				}
			}
		}
	}

	function drawDetail() {
		var pane = el.detail;
		if ( null === S.sel ) {
			pane.innerHTML = '';
			return;
		}
		var d = S.detailFor === S.sel ? S.detail : null;
		var head = headHtml( d );

		if ( ! d ) {
			pane.innerHTML = head + ( S.detailErr ?
				'<div class="dui-blank" role="alert"><h3>' + esc( T.detailErrTitle ) + '</h3><p>' + esc( S.detailErr ) + '</p><div><button type="button" class="dui-btn dbl-btn-sm" data-act="retrydetail">' + esc( T.tryAgain ) + '</button></div></div>' :
				'<div class="dbl-loading"><span class="dui-spin" aria-hidden="true"></span>' + esc( T.loading ) + '</div>' );
			return;
		}

		var html = head + summarySec( d );
		if ( 'review' === d.state ) {
			html += sec( '<div><h2>' + esc( T.checkTitle ) + '</h2><p class="dui-help">' + esc( T.checkHelp ) + '</p></div>' +
				'<div style="display:flex;gap:8px;flex-wrap:wrap"><a class="dui-btn" href="' + esc( d.url ) + '" target="_blank" rel="noopener noreferrer nofollow" data-dbl-check-open>' + ICON.open + '<span>' + esc( T.openLink ) + '</span></a>' +
				'<button type="button" class="dui-btn" data-act="dismiss" data-dbl-check-dismiss' + ( S.busy ? ' disabled' : '' ) + '>' + esc( T.itOpens ) + '</button></div>' );
		}
		if ( 'suspected' === d.state ) {
			html += sec( '<h2>' + esc( T.beingChecked ) + '</h2>' + stepsHtml( d.suspected || null ) + '<p class="dui-help" style="margin:0">' + esc( T.recheckHint ) + '</p>' );
		}
		if ( 'dismissed' === d.state ) {
			html += sec( '<div><h2>' + esc( T.dismissedTitle ) + '</h2><p class="dui-help">' + esc( T.dismissedHelp ) + '</p></div>' );
		}
		if ( 'excluded' === d.state ) {
			html += sec( '<div><h2>' + esc( T.excludedTitle ) + '</h2><p class="dui-help">' + esc( d.rule ? fmt( T.excludedRule, d.rule ) : T.excludedNoRule ) + '</p></div>' +
				( cfg.settingsUrl ? '<div><a class="dui-btn" href="' + esc( cfg.settingsUrl ) + '">' + esc( T.editExcluded ) + '</a></div>' : '' ) );
		}
		html += placesSec( d );
		html += moreSec( d );
		pane.innerHTML = html;
	}

	function sec( inner ) {
		return '<section class="dui-sec"><div class="dui-measure">' + inner + '</div></section>';
	}

	function urlHtml( d ) {
		var scheme = 'http://' === d.scheme ? '<span class="dui-host">' + esc( d.scheme ) + '</span>' : '';
		var host = d.host ? '<span class="dui-host">' + esc( d.host ) + '</span>' : '';
		var path = esc( d.host ? d.path : d.url ).replace( /\//g, '/<wbr>' );
		return scheme + host + path;
	}

	function summarySec( d ) {
		return sec(
			'<div class="dui-metarow is-' + esc( d.state ) + '"><span class="dui-chip dbl-schip"><span class="dui-dot" aria-hidden="true"></span>' + esc( d.state_label ) + '</span><span>' + esc( d.type_label ) + '</span>' + ( d.checked ? '<span aria-hidden="true">·</span><span>' + esc( d.checked ) + '</span>' : '' ) + '</div>' +
			'<h2 id="dbl-dtitle" tabindex="-1" class="dbl-bigurl"><span dir="ltr">' + urlHtml( d ) + '</span><a class="dui-linkbtn" href="' + esc( d.url ) + '" target="_blank" rel="noopener noreferrer nofollow" aria-label="' + esc( T.openNewTab ) + '" title="' + esc( T.openNewTab ) + '" data-dbl-open-link>' + ICON.open + '</a></h2>' +
			( 'redirected' === d.state && d.final_url ? '<div class="dui-metarow" style="font-size:13.5px"><span>' + esc( T.forwardsTo ) + '</span><span class="dui-mono" dir="ltr" style="color:var(--dui-ink);overflow-wrap:anywhere">' + esc( d.final_url ) + '</span></div>' : '' ) +
			( d.why ? '<p class="dui-why">' + esc( d.why ) + '</p>' : '' )
		);
	}

	function draftOf( d ) {
		if ( Object.prototype.hasOwnProperty.call( S.draft, d.id ) ) {
			return S.draft[ d.id ];
		}
		return 'redirected' === d.state && d.final_url ? d.final_url : d.url;
	}

	function origin() {
		try {
			return new window.URL( cfg.homeUrl ).origin;
		} catch ( e ) {
			return '';
		}
	}

	function norm( v ) {
		v = String( v || '' ).trim();
		return '/' === v.charAt( 0 ) && '/' !== v.charAt( 1 ) ? origin() + v : v;
	}

	function draftProblem( d ) {
		var v = String( draftOf( d ) || '' ).trim();
		if ( ! v ) {
			return T.errEmpty;
		}
		if ( /\s/.test( v ) ) {
			return T.errSpace;
		}
		if ( ! /^(https?:\/\/[^\s/]+(\/.*)?|\/(?!\/).*)$/i.test( v ) ) {
			return v.indexOf( '.' ) > 0 ? fmt( T.errScheme, 'https://' + v.replace( /^\/+/, '' ) ) : T.errStart;
		}
		if ( norm( v ) === norm( d.url ) ) {
			return T.errSame;
		}
		return '';
	}

	function fixTitle( d ) {
		if ( 'redirected' === d.state ) {
			return T.updateLink;
		}
		return 'image' === d.type ? T.fixImage : ( 'embed' === d.type ? T.fixEmbed : T.fixLink );
	}

	function placeErrHtml( p ) {
		var e = S.placeErr[ p.id ];
		if ( ! e ) {
			return '';
		}
		return '<p class="dbl-place-err" role="alert">' + esc( e.message ) + ( e.url ? '<a class="dui-inl" href="' + esc( e.url ) + '">' + esc( e.label || T.edit ) + '</a>' : '' ) + '</p>';
	}

	function placesSec( d ) {
		var places = Array.isArray( d.places ) ? d.places : [];
		var ed = places.filter( function ( p ) {
			return p.editable;
		} );
		var not = places.filter( function ( p ) {
			return ! p.editable;
		} );
		var fixable = [ 'broken', 'review', 'redirected' ].indexOf( d.state ) >= 0;
		var redirect = 'redirected' === d.state;
		var showFix = fixable && ed.length > 0 && ( 'review' !== d.state || S.fixOpen );
		var problem = draftProblem( d );
		var ok = ! problem;
		var untouched = ! Object.prototype.hasOwnProperty.call( S.draft, d.id );
		var verb = redirect ? T.updateHere : T.saveHere;
		var totalPlaces = d.places_total || places.length;

		function row( p ) {
			var acts;
			if ( ! p.editable ) {
				acts = p.open_url ? '<a class="dui-btn dbl-btn-sm" href="' + esc( p.open_url ) + '" data-dbl-open-place="' + p.id + '">' + esc( p.open_label || T.edit ) + '</a>' : '';
			} else {
				acts = ( showFix ? '<button type="button" class="dui-btn dbl-btn-sm' + ( ok ? ' dbl-btn-primary' : '' ) + '" data-act="save" data-v="' + p.id + '" data-dbl-save="' + p.id + '" aria-label="' + esc( fmt( T.saveHereIn, p.title ) ) + '"' + ( ok && ! S.busy ? '' : ' disabled' ) + '>' + ( 'save-' + p.id === S.busy ? '<span class="dui-spin" aria-hidden="true"></span>' : esc( verb ) ) + '</button>' : '' ) +
					( p.edit_url ? '<a class="dui-btn dbl-btn-sm dbl-btn-text" href="' + esc( p.edit_url ) + '" aria-label="' + esc( fmt( T.editIn, p.title ) ) + '">' + esc( T.edit ) + '</a>' : '' ) +
					( p.view_url ? '<a class="dui-btn dbl-btn-sm dbl-btn-text" href="' + esc( p.view_url ) + '" target="_blank" rel="noopener noreferrer" aria-label="' + esc( fmt( T.viewIn, p.title ) ) + '">' + esc( T.view ) + '</a>' : '' );
			}
			return '<div class="dbl-place" data-dbl-place="' + p.id + '"><div class="dui-grow"><div class="dbl-ptitle">' + esc( p.title ) + '</div><div class="dbl-psub">' + esc( p.kind_label ) + ( p.how ? ' · ' + esc( p.how ) : '' ) + '</div></div><div class="dbl-acts">' + acts + '</div>' + placeErrHtml( p ) + '</div>';
		}

		function cap( arr, n ) {
			return S.showAll ? arr : arr.slice( 0, n );
		}

		var html = '';
		var shown = 0;
		if ( showFix ) {
			var media = d.media && ! redirect ? '<button type="button" class="dui-btn dbl-btn-sm" data-act="media" data-dbl-media>' + esc( T.media ) + '</button>' : '';
			var reset = untouched ? '' : '<button type="button" class="dui-btn dbl-btn-sm dbl-btn-text" data-act="resetfix" style="min-height:24px;font-weight:500">' + esc( T.reset ) + '</button>';
			var showErr = ! untouched && problem;
			var field = '<div class="dui-fieldrow"><label for="dbl-fix-' + d.id + '"><span>' + esc( T.newAddress ) + '</span>' + reset + '</label>' +
				'<input id="dbl-fix-' + d.id + '" type="text" dir="ltr" inputmode="url" spellcheck="false" autocomplete="off" class="dui-input dui-mono' + ( showErr ? ' is-bad' : '' ) + '" value="' + esc( draftOf( d ) ) + '" data-fix="' + d.id + '" data-dbl-fix-field aria-describedby="dbl-fixhint"' + ( showErr ? ' aria-invalid="true"' : '' ) + '>' +
				'<span id="dbl-fixhint" class="' + ( showErr ? 'dui-err' : 'dui-hint' ) + '">' + esc( showErr ? problem : T.hint ) + '</span></div>';
			if ( d.suggestion && d.suggestion.url && ! redirect ) {
				field += '<div class="dui-suggest" data-dbl-suggestion><span>' + esc( fmt( T.didYouMean, d.suggestion.label ) ) + '</span><button type="button" class="dui-btn dbl-btn-sm" data-act="suggest" data-dbl-suggest>' + esc( T.useThis ) + '</button></div>';
			}
			var headRow = '<div style="display:flex;justify-content:space-between;align-items:center;gap:8px 12px;flex-wrap:wrap"><h2>' + esc( fixTitle( d ) ) + '</h2>' + media + '</div>';

			if ( 1 === ed.length && 0 === not.length && totalPlaces <= 1 ) {
				var p0 = ed[ 0 ];
				var links = ( p0.edit_url ? '<a class="dui-inl" href="' + esc( p0.edit_url ) + '">' + esc( T.edit ) + '</a>' : '' ) +
					( p0.edit_url && p0.view_url ? ' · ' : '' ) +
					( p0.view_url ? '<a class="dui-inl" href="' + esc( p0.view_url ) + '" target="_blank" rel="noopener noreferrer">' + esc( T.view ) + '</a>' : '' );
				var replaces = fmtHtml( T.replacesIn, '<b style="color:var(--dui-ink);font-weight:600">' + esc( p0.title ) + '</b>', esc( p0.kind_label ) );
				html = headRow + field + '<div class="dui-saverow" data-dbl-place="' + p0.id + '"><span class="dbl-psub" style="flex:1 1 260px">' + replaces + ( links ? ' ' + links : '' ) + '</span>' +
					'<button type="button" class="dui-btn' + ( ok ? ' dbl-btn-primary' : '' ) + '" style="padding:0 20px" data-act="save" data-v="' + p0.id + '" data-dbl-save="' + p0.id + '"' + ( ok && ! S.busy ? '' : ' disabled' ) + '>' + ( 'save-' + p0.id === S.busy ? '<span class="dui-spin" aria-hidden="true"></span>' : esc( redirect ? T.useNew : T.save ) ) + '</button>' + placeErrHtml( p0 ) + '</div>';
				return sec( html );
			}

			html = headRow + '<p class="dui-help" style="margin-top:-6px">' + esc( redirect ? T.multiHelpMoved : T.multiHelp ) + '</p>' + field;
			var edShown = cap( ed, 5 );
			var notShown = cap( not, Math.max( 2, 5 - edShown.length ) );
			shown = edShown.length + notShown.length;
			if ( not.length ) {
				html += '<div class="dbl-subhead">' + esc( T.canFixHere ) + ' · ' + esc( num( ed.length ) ) + '</div><div class="dbl-places">' + edShown.map( row ).join( '' ) + '</div>';
				html += '<div class="dbl-subhead">' + esc( T.changeWhere ) + ' · ' + esc( num( not.length ) ) + '</div><div class="dbl-places">' + notShown.map( row ).join( '' ) + '</div>';
			} else {
				html += '<div class="dbl-subhead">' + esc( T.whereAppears ) + ' · ' + esc( num( totalPlaces ) ) + '</div><div class="dbl-places">' + edShown.map( row ).join( '' ) + '</div>';
			}
		} else {
			var opener = fixable && ed.length && 'review' === d.state ? '<button type="button" class="dui-btn dbl-btn-sm" data-act="openfix" data-dbl-replace-open>' + esc( T.replaceOpen ) + '</button>' : '';
			html = '<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap"><h2>' + esc( T.whereAppears ) + ' <span class="dui-muted" style="font-weight:400;font-size:13px">· ' + esc( num( totalPlaces ) ) + '</span></h2>' + opener + '</div>';
			if ( fixable && ! ed.length && places.length ) {
				html += '<p class="dui-help" style="margin:0">' + esc( T.noEdit ) + '</p>';
			}
			var arr = cap( places, 5 );
			shown = arr.length;
			html += '<div class="dbl-places">' + arr.map( row ).join( '' ) + '</div>';
		}
		if ( places.length > shown ) {
			html += '<div style="padding-top:12px"><button type="button" class="dui-btn dbl-btn-sm" data-act="showall" data-dbl-show-all>' + esc( fmt( T.showAll, num( totalPlaces ) ) ) + '</button></div>';
		} else if ( totalPlaces > places.length ) {
			html += '<p class="dui-help" style="margin:0">' + esc( fmt( T.capped, num( places.length ), num( totalPlaces ) ) ) + '</p>';
		}
		return sec( html );
	}

	function moreSec( d ) {
		var places = Array.isArray( d.places ) ? d.places : [];
		var ed = places.filter( function ( p ) {
			return p.editable;
		} );
		var rows = [];
		var busy = !! S.busy;
		if ( d.can_redirect ) {
			var redirBtn = '<button type="button" class="dui-btn" data-act="rediropen" data-dbl-redirect aria-expanded="' + ( S.redirOpen ? 'true' : 'false' ) + '">' + esc( T.createRedirect ) + '</button>';
			var redirExtra = '';
			if ( S.redirOpen ) {
				redirBtn = '';
				redirExtra = '<div class="dbl-actextra"><div class="dui-fieldrow"><label for="dbl-redir-' + d.id + '">' + esc( T.redirectTo ) + '</label><input id="dbl-redir-' + d.id + '" type="text" dir="ltr" inputmode="url" spellcheck="false" class="dui-input dui-mono" value="' + esc( S.redirValue || d.redirect_default || cfg.homeUrl || '' ) + '" data-dbl-redirect-field></div>' +
					'<div class="dui-btnrow"><button type="button" class="dui-btn dbl-btn-primary" data-act="redirsave" data-dbl-redirect-save' + ( busy ? ' disabled' : '' ) + '>' + ( 'redirect' === S.busy ? '<span class="dui-spin" aria-hidden="true"></span>' : esc( T.createRedirect ) ) + '</button><button type="button" class="dui-btn" data-act="rediropen">' + esc( T.cancel ) + '</button></div>' +
					( S.placeErr.redirect ? '<p class="dbl-place-err" role="alert">' + esc( S.placeErr.redirect.message ) + '</p>' : '' ) + '</div>';
			}
			rows.push( [ T.redirTitle, T.redirHelp, redirBtn, redirExtra ] );
		}
		if ( ed.length && ( 'broken' === d.state || 'review' === d.state ) ) {
			// Per place: an address can be an embed in one post and a plain link
			// in another, and removing them does different things.
			var base = 'image' === d.type ? 'Image' : 'Link';
			var kindOf = function ( p ) {
				if ( undefined === p.embed ) {
					return 'embed' === d.type ? 'Embed' : base;
				}
				return p.embed ? 'Embed' : base;
			};
			var kinds = ed.map( kindOf ).filter( function ( v, i, arr ) {
				return arr.indexOf( v ) === i;
			} );
			var k = 1 === kinds.length ? kinds[ 0 ] : 'Mixed';
			var btn;
			var extra = '';
			if ( 1 === ed.length ) {
				btn = '<button type="button" class="dui-btn" data-act="remove" data-v="' + ed[ 0 ].id + '" data-dbl-remove="' + ed[ 0 ].id + '"' + ( busy ? ' disabled' : '' ) + '>' + esc( T[ 'remove' + k ] ) + '</button>';
			} else {
				btn = '<button type="button" class="dui-btn" data-act="removeopen" data-dbl-remove-open aria-expanded="' + ( S.removeOpen ? 'true' : 'false' ) + '">' + esc( S.removeOpen ? T.done : T.choosePlaces ) + '</button>';
				if ( S.removeOpen ) {
					extra = '<div class="dbl-places">' + ed.map( function ( p ) {
						return '<div class="dbl-place" data-dbl-place="' + p.id + '"><div class="dui-grow"><div class="dbl-ptitle" style="font-weight:500">' + esc( p.title ) + '</div>' + ( 'Mixed' === k ? '<div class="dbl-psub">' + esc( T[ 'remove' + kindOf( p ) + 'H' ] ) + '</div>' : '' ) + '</div><div class="dbl-acts"><button type="button" class="dui-btn dbl-btn-sm" data-act="remove" data-v="' + p.id + '" data-dbl-remove="' + p.id + '" aria-label="' + esc( fmt( T.removeFrom, p.title ) ) + '"' + ( busy ? ' disabled' : '' ) + '>' + esc( T.removeHere ) + '</button></div>' + placeErrHtml( p ) + '</div>';
					} ).join( '' ) + '</div>';
				}
			}
			rows.push( [ T[ 'remove' + k + 'T' ], T[ 'remove' + k + 'H' ], btn, extra ] );
		}
		if ( ! rows.length ) {
			return '';
		}
		return sec( '<h2>' + esc( T.more ) + '</h2><div>' + rows.map( function ( r, i ) {
			return '<div class="dui-actrow' + ( 0 === i ? ' is-first' : '' ) + '"><div class="dui-grow"><div class="dbl-ptitle">' + esc( r[ 0 ] ) + '</div><div class="dbl-psub">' + esc( r[ 1 ] ) + '</div></div>' + r[ 2 ] + '</div>' + r[ 3 ];
		} ).join( '' ) + '</div>' );
	}

	/* ---------- selection ---------- */
	function resetDetailState() {
		S.fixOpen = false;
		S.removeOpen = false;
		S.redirOpen = false;
		S.redirValue = '';
		S.showAll = false;
		S.placeErr = {};
		S.detailErr = '';
	}

	function focusTitle() {
		var t = document.getElementById( 'dbl-dtitle' );
		if ( t ) {
			el.detail.scrollTop = 0;
			t.focus( { preventScroll: true } );
		} else {
			var c = el.detail.querySelector( '[data-dbl-tool="close"]' );
			if ( c ) {
				c.focus();
			}
		}
	}

	function loadDetail( id, opts ) {
		opts = opts || {};
		var seq = ++S.detailSeq;
		return post( 'report_detail', { url_id: id } ).then( function ( res ) {
			if ( seq !== S.detailSeq || S.sel !== id ) {
				return;
			}
			if ( ! res.ok ) {
				if ( S.detailFor !== id ) {
					S.detail = null;
					S.detailFor = null;
					S.detailErr = errorOf( res );
					renderDetail();
					focusTitle();
					return; // Announced by the role=alert block.
				}
				fail( res );
				return;
			}
			S.detail = res.data;
			S.detailFor = id;
			S.detailErr = '';
			renderDetail();
			if ( opts.focus ) {
				focusTitle();
			} else if ( opts.refocus ) {
				var target = el.detail.querySelector( opts.refocus );
				if ( target && ! target.disabled ) {
					target.focus();
				} else {
					focusTitle();
				}
			}
		} );
	}

	function openLink( id ) {
		S.sel = id;
		S.detail = null;
		S.detailFor = null;
		resetDetailState();
		renderList();
		renderDetail();
		var on = el.list.querySelector( '.dui-item.is-on' );
		if ( on && on.scrollIntoView ) {
			on.scrollIntoView( { block: 'nearest' } );
		}
		if ( singlePane() ) {
			window.scrollTo( 0, 0 );
		}
		loadDetail( id, { focus: true } );
	}

	function closeLink() {
		var id = S.sel;
		S.sel = null;
		S.detail = null;
		S.detailFor = null;
		resetDetailState();
		renderList();
		renderDetail();
		var row = el.list.querySelector( '[data-dbl-row="' + id + '"]' );
		if ( row ) {
			row.focus();
		}
	}

	function goPage( page, then ) {
		if ( S.pageLoading ) {
			return;
		}
		S.pageLoading = true;
		renderList();
		renderDetail();
		loadList( { page: page } ).then( function ( applied ) {
			S.pageLoading = false;
			renderList();
			renderDetail();
			if ( applied && then ) {
				then();
			}
			if ( quietPending ) {
				quietPending = false;
				loadList( { stable: true, quiet: true } );
			}
		} );
	}

	function step( dir ) {
		if ( S.pageLoading ) {
			return;
		}
		var idx = rowIndex( S.sel );
		var next = idx + dir;
		if ( next >= 0 && next < S.rows.length ) {
			openLink( S.rows[ next ].id );
			return;
		}
		if ( ! S.data ) {
			return;
		}
		if ( dir > 0 && S.page < S.data.pages ) {
			goPage( S.page + 1, function () {
				if ( S.rows.length ) {
					openLink( S.rows[ 0 ].id );
				}
			} );
		} else if ( dir < 0 && S.page > 1 ) {
			goPage( S.page - 1, function () {
				if ( S.rows.length ) {
					openLink( S.rows[ S.rows.length - 1 ].id );
				}
			} );
		}
	}

	/* ---------- after an action ---------- */
	// ctx: { urlId, view, idx, refocus } captured when the action started. The
	// user may have opened another link since: then only rows and counts change.
	function settle( data, ctx ) {
		if ( data && data.counts && S.data ) {
			S.data.counts = data.counts;
			renderRail();
		}
		var here = S.sel === ctx.urlId;
		if ( S.view !== ctx.view ) {
			return; // The list on screen is another view, loaded fresh.
		}
		if ( ! data || ! Object.prototype.hasOwnProperty.call( data, 'after' ) ) {
			loadList( { stable: true, quiet: true } );
			if ( here ) {
				loadDetail( ctx.urlId, { refocus: ctx.refocus || '' } );
			}
			return;
		}
		var after = data.after || {};
		var stays = after.exists && after.row && viewHas( ctx.view, after.row.state );
		var i = rowIndex( ctx.urlId );
		if ( ! stays ) {
			if ( i >= 0 ) {
				S.rows.splice( i, 1 );
				if ( S.data ) {
					S.data.total = Math.max( 0, ( S.data.total || 1 ) - 1 );
				}
			}
			if ( ! here ) {
				renderList();
				renderDetail();
				loadList( { stable: true, quiet: true } );
				return;
			}
			var nextRow = S.rows.length ? S.rows[ Math.min( i >= 0 ? i : ctx.idx, S.rows.length - 1 ) ] : null;
			if ( nextRow ) {
				openLink( nextRow.id );
				loadList( { stable: true, quiet: true } );
				return;
			}
			S.sel = null;
			S.detail = null;
			S.detailFor = null;
			resetDetailState();
			renderList();
			renderDetail();
			loadList( { quiet: true } ).then( function ( applied ) {
				if ( ! applied ) {
					renderList();
					renderDetail();
					return;
				}
				if ( null !== S.sel ) {
					return;
				}
				if ( S.rows.length ) {
					openLink( S.rows[ 0 ].id );
				} else {
					renderList();
					var first = el.list.querySelector( 'button' );
					if ( first ) {
						first.focus();
					}
				}
			} );
			return;
		}
		if ( i >= 0 ) {
			S.rows[ i ] = after.row;
		}
		renderList();
		if ( here ) {
			loadDetail( ctx.urlId, { refocus: ctx.refocus || '' } );
		} else {
			renderDetail();
		}
		loadList( { stable: true, quiet: true } );
	}

	function context( refocus ) {
		return { urlId: S.sel, view: S.view, idx: Math.max( 0, rowIndex( S.sel ) ), refocus: refocus || '' };
	}

	// An action's error: on the place it was about when that link is still
	// open, otherwise only in the toast.
	function failAction( ctx, res, place ) {
		var data = ( res && res.data ) || {};
		if ( S.sel === ctx.urlId && S.detailFor === ctx.urlId && place ) {
			var label = 'menu' === data.open ? T.openMenu : ( 'post' === data.open ? T.openPost : T.openPattern );
			S.placeErr[ place ] = { message: errorOf( res ), url: data.edit_url || '', label: label };
			renderDetail();
			var a = el.detail.querySelector( '[data-dbl-place="' + place + '"] .dbl-place-err a, [data-dbl-place="' + place + '"] [data-dbl-save]:not([disabled])' );
			if ( a ) {
				a.focus();
			}
			return; // The error is a role=alert block: announced once.
		}
		fail( res );
	}

	function placeTitle( occId ) {
		var d = S.detail || {};
		var found = ( d.places || [] ).filter( function ( p ) {
			return String( p.id ) === String( occId );
		} )[ 0 ];
		return found ? found.title : '';
	}

	function undoToken( token, urlId ) {
		return function () {
			if ( S.busy ) {
				return;
			}
			S.busy = 'undo';
			post( 'undo', { token: token } ).then( function ( res ) {
				clearBusy();
				if ( ! res.ok ) {
					fail( res );
					return;
				}
				toast( res.data.message || '' );
				reopen( res.data.after && res.data.after.url_id ? res.data.after.url_id : urlId );
			} );
		};
	}

	function undoRestore( urlId ) {
		return function () {
			if ( S.busy ) {
				return;
			}
			S.busy = 'undo';
			post( 'restore', { url_id: urlId } ).then( function ( res ) {
				clearBusy();
				if ( ! res.ok ) {
					fail( res );
					return;
				}
				toast( res.data.message || '' );
				reopen( urlId );
			} );
		};
	}

	// After an undo the post was rewritten, so place ids in an open pane may
	// have changed: the open link is read again wherever it is (focus and a
	// typed address are kept). With no link open, the restored one opens.
	function reopen( urlId ) {
		var openId = S.sel;
		loadList( { keepSel: true } ).then( function ( applied ) {
			if ( null !== openId && S.sel === openId ) {
				loadDetail( openId );
			} else if ( applied && null === S.sel && rowIndex( urlId ) >= 0 ) {
				openLink( urlId );
			}
		} );
	}

	function startBusy( kind ) {
		S.busy = kind;
		renderDetail();
		// The pressed button is disabled while the action runs: keep focus in
		// the pane so the result can move it on.
		if ( ! document.activeElement || document.body === document.activeElement ) {
			el.detail.focus( { preventScroll: true } );
		}
	}

	function doSave( occId ) {
		var d = S.detail;
		if ( S.busy || ! d || S.detailFor !== S.sel ) {
			return;
		}
		var problem = draftProblem( d );
		if ( problem ) {
			S.draft[ d.id ] = draftOf( d );
			renderDetail();
			var f = document.getElementById( 'dbl-fix-' + d.id );
			if ( f ) {
				f.focus();
			}
			speak( problem, true );
			return;
		}
		var value = String( draftOf( d ) ).trim();
		var useFinal = 'redirected' === d.state && d.final_url && value === d.final_url;
		var title = placeTitle( occId );
		var ctx = context( '[data-dbl-save]:not([disabled])' );
		delete S.placeErr[ occId ];
		startBusy( 'save-' + occId );
		var payload = { occurrence_id: occId };
		if ( ! useFinal ) {
			payload.new_url = value;
		}
		post( useFinal ? 'use_final_url' : 'edit', payload ).then( function ( res ) {
			clearBusy();
			if ( ! res.ok ) {
				failAction( ctx, res, occId );
				return;
			}
			var after = res.data.after || {};
			var msg = fmt( T.savedIn, title );
			if ( after.exists && after.places_left_label ) {
				msg += ' ' + fmt( T.leftSentence, after.places_left_label );
			}
			// How the new address fared: checked with the save when it is on
			// this site, re-checked straight after it when it is elsewhere.
			var check = res.data.new_check || {};
			var undoUsed = false;
			var undoRun = res.data.undo ? undoToken( res.data.undo, ctx.urlId ) : null;
			var undo = undoRun ? function () {
				undoUsed = true;
				undoRun();
			} : null;
			toast( msg + ( check.note ? ' ' + check.note : '' ), undo, !! check.note && ! check.works );
			var mine = toastSeq;
			settle( res.data, ctx );
			if ( check.note && ! check.works ) {
				loadList( { stable: true, quiet: true } );
			}
			if ( check.pending && check.url_id ) {
				post( 'recheck', { url_id: check.url_id } ).then( function ( r ) {
					if ( undoUsed || ! r.ok || ! r.data || ! r.data.note ) {
						return;
					}
					var works = 'ok' === r.data.state;
					// Another action's message (and its Undo) is showing: say
					// the result without replacing it.
					if ( mine !== toastSeq ) {
						speak( r.data.note, ! works );
					} else {
						toast( msg + ' ' + r.data.note, undo, ! works );
					}
					if ( r.data.counts && S.data ) {
						S.data.counts = r.data.counts;
						renderRail();
					}
					if ( ! works ) {
						loadList( { stable: true, quiet: true } );
					}
				} );
			}
		} );
	}

	function doRemove( occId ) {
		var d = S.detail;
		if ( S.busy || ! d || S.detailFor !== S.sel ) {
			return;
		}
		var title = placeTitle( occId );
		var ctx = context( S.removeOpen ? '[data-dbl-remove]' : '' );
		delete S.placeErr[ occId ];
		startBusy( 'remove' );
		post( 'remove', { occurrence_id: occId } ).then( function ( res ) {
			clearBusy();
			if ( ! res.ok ) {
				failAction( ctx, res, occId );
				return;
			}
			toast( fmt( T.removedFrom, title ), res.data.undo ? undoToken( res.data.undo, ctx.urlId ) : null );
			settle( res.data, ctx );
		} );
	}

	function doDismiss() {
		var d = S.detail;
		if ( S.busy || ! d || S.detailFor !== S.sel ) {
			return;
		}
		var ctx = context();
		startBusy( 'dismiss' );
		post( 'dismiss', { url_id: ctx.urlId } ).then( function ( res ) {
			clearBusy();
			if ( ! res.ok ) {
				failAction( ctx, res, null );
				return;
			}
			toast( T.dismissed, res.data.undo ? undoToken( res.data.undo, ctx.urlId ) : undoRestore( ctx.urlId ) );
			settle( res.data, ctx );
		} );
	}

	function doRestore() {
		var d = S.detail;
		if ( S.busy || ! d || S.detailFor !== S.sel ) {
			return;
		}
		var ctx = context();
		startBusy( 'restore' );
		post( 'restore', { url_id: ctx.urlId } ).then( function ( res ) {
			clearBusy();
			if ( ! res.ok ) {
				failAction( ctx, res, null );
				return;
			}
			toast( res.data.message || '' );
			settle( res.data, ctx );
		} );
	}

	function doRecheck() {
		var d = S.detail;
		if ( S.busy || ! d || S.detailFor !== S.sel ) {
			return;
		}
		var ctx = context( '[data-dbl-tool="recheck"]' );
		startBusy( 'recheck' );
		post( 'recheck', { url_id: ctx.urlId } ).then( function ( res ) {
			clearBusy();
			if ( ! res.ok ) {
				failAction( ctx, res, null );
				return;
			}
			toast( res.data.message || '' );
			settle( res.data, ctx );
		} );
	}

	function doRedirect() {
		var d = S.detail;
		var field = d ? document.getElementById( 'dbl-redir-' + d.id ) : null;
		if ( S.busy || ! d || ! field || S.detailFor !== S.sel ) {
			return;
		}
		var target = String( field.value || '' ).trim();
		var ctx = context();
		S.redirValue = target;
		delete S.placeErr.redirect;
		startBusy( 'redirect' );
		post( 'create_redirect', { url_id: ctx.urlId, target: target } ).then( function ( res ) {
			clearBusy();
			if ( ! res.ok ) {
				if ( S.sel === ctx.urlId ) {
					S.placeErr.redirect = { message: errorOf( res ) };
					renderDetail();
					var f3 = document.getElementById( 'dbl-redir-' + ctx.urlId );
					if ( f3 ) {
						f3.focus();
					}
				} else {
					fail( res );
				}
				return;
			}
			if ( S.sel === ctx.urlId ) {
				S.redirOpen = false;
			}
			toast( res.data.message || '' );
			settle( res.data, ctx );
		} );
	}

	function openMedia() {
		var d = S.detail;
		if ( ! d || ! window.wp || ! window.wp.media ) {
			return;
		}
		var frame = window.wp.media( {
			title: T.mediaTitle,
			button: { text: T.mediaButton },
			library: { type: 'image' },
			multiple: false
		} );
		frame.on( 'select', function () {
			var chosen = frame.state().get( 'selection' ).first();
			var json = chosen ? chosen.toJSON() : null;
			if ( json && json.url ) {
				S.draft[ d.id ] = json.url;
				if ( S.detail && S.detail.id === d.id ) {
					renderDetail();
					var save = el.detail.querySelector( '[data-dbl-save]:not([disabled])' );
					if ( save ) {
						save.focus();
					}
				}
			}
		} );
		frame.open();
	}

	/* ---------- scan ---------- */
	function runScan() {
		if ( S.scan ) {
			return;
		}
		var fromHeader = document.activeElement === el.scan;
		S.scan = { done: 0, total: 0, message: T.scanning };
		renderStatus();
		renderOnboard();
		var started = false; // Set once a tick that began the scan has succeeded.
		var retried = false;
		var locked = 0;
		var checked = 0;
		function stop( message ) {
			S.scan = null;
			renderStatus();
			renderOnboard();
			toast( message, null, true );
		}
		function tick() {
			var data = started ? {} : { start: 1 };
			post( 'scan_tick', data ).then( function ( res ) {
				if ( ! res.ok ) {
					if ( ! retried ) {
						retried = true;
						S.scan.message = T.retrying;
						renderStatus();
						window.setTimeout( tick, 2000 );
						return;
					}
					stop( errorOf( res ) );
					return;
				}
				retried = false;
				var p = res.data || {};
				if ( p.locked ) {
					locked += 1;
					if ( locked > LOCKED_LIMIT ) {
						stop( T.scanStillBusy );
						return;
					}
					S.scan.message = T.scanBusy;
					renderStatus();
					window.setTimeout( tick, 3000 );
					return;
				}
				started = true;
				locked = 0;
				checked += Number( p.checked ) || 0;
				S.scanChecked = checked;
				S.scanPosts = Number( p.posts_total ) || 0;
				S.scan.done = Number( p.posts_scanned ) || 0;
				S.scan.total = Number( p.posts_total ) || 0;
				S.scan.message = p.message || T.scanning;
				renderStatus();
				if ( S.data && ! S.data.has_scanned ) {
					renderOnboard();
				}
				if ( p.done ) {
					S.scan = null;
					renderStatus();
					var openId = S.sel;
					// A fresh list: links the scan settled or removed leave it, and
					// the open link stays open only if it is still listed.
					loadList().then( function ( applied ) {
						toast( fmt( T.scanDone, num( S.scanPosts ), num( S.scanChecked ) ) );
						if ( fromHeader && el.scan && ( document.activeElement === document.body || document.activeElement === el.scan ) ) {
							el.scan.focus();
						}
						if ( applied && null !== openId && S.sel === openId ) {
							loadDetail( openId );
						}
					} );
				} else {
					window.setTimeout( tick, 400 );
				}
			} );
		}
		tick();
	}

	/* ---------- key ---------- */
	// The status key opens on the first visit only. After that it stays folded
	// unless the admin opened it themselves ('open'), so it never takes the
	// rail by default. 1.4.0 and 1.4.1 saved their own automatic opening as
	// 'open' under `dblkey`, so the choice lives under a new name and only an
	// old 'folded', which the admin did choose, carries over.
	function keyPref() {
		try {
			if ( ! window.getUserSetting ) {
				return 'open';
			}
			var pref = String( window.getUserSetting( 'dblkeyv', '' ) );
			if ( '' === pref && 'folded' === String( window.getUserSetting( 'dblkey', '' ) ) ) {
				pref = 'folded';
			}
			return pref;
		} catch ( e ) {
			return 'open';
		}
	}

	// The first visit counts as seen only once the key is actually on screen:
	// a narrow frame hides the rail, and a fresh install hides the report
	// behind the first-scan card.
	var keySeenPending = false;

	function markKeySeen() {
		if ( keySeenPending && S.data && S.data.has_scanned && el.key && el.key.getClientRects().length > 0 ) {
			keySeenPending = false;
			saveKeyPref( 'seen' );
		}
	}

	function saveKeyPref( value ) {
		try {
			if ( window.setUserSetting ) {
				window.setUserSetting( 'dblkeyv', value );
			}
		} catch ( err ) {
			// The setting cookie could not be written; the panel still works.
		}
	}

	function setKeyPop( open ) {
		if ( ! el.keyPop || ! el.keyBtn ) {
			return;
		}
		if ( open ) {
			var r = el.keyBtn.getBoundingClientRect();
			var rtl = 'rtl' === document.documentElement.dir;
			var left = rtl ? r.right - 290 + 8 : r.left - 8;
			el.keyPop.style.top = Math.round( r.bottom + 6 ) + 'px';
			el.keyPop.style.left = Math.round( Math.max( 12, Math.min( left, window.innerWidth - 302 ) ) ) + 'px';
		}
		el.keyPop.hidden = ! open;
		el.keyBtn.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
	}

	/* ---------- events ---------- */
	function newList() {
		S.page = 1;
		S.sel = null;
		S.detail = null;
		S.detailFor = null;
		resetDetailState();
		S.rows = [];
		renderList();
		renderDetail();
		return loadList();
	}

	function setView( v ) {
		S.view = v;
		setKeyPop( false );
		return newList();
	}

	app.addEventListener( 'click', function ( e ) {
		var t = e.target.closest ? e.target.closest( '[data-act]' ) : null;
		if ( ! t || ! app.contains( t ) ) {
			if ( el.keyPop && ! el.keyPop.hidden && ! ( e.target.closest && e.target.closest( '#dbl-keypop, #dbl-keybtn' ) ) ) {
				setKeyPop( false );
			}
			return;
		}
		var act = t.getAttribute( 'data-act' );
		var v = t.getAttribute( 'data-v' );
		if ( 'A' === t.tagName ) {
			e.preventDefault();
		}
		switch ( act ) {
			case 'view':
				setView( v );
				break;
			case 'sel':
				openLink( parseInt( v, 10 ) );
				break;
			case 'close':
				closeLink();
				break;
			case 'step':
				step( parseInt( v, 10 ) );
				break;
			case 'page':
				S.sel = null;
				S.detail = null;
				S.detailFor = null;
				goPage( Math.max( 1, S.page + parseInt( v, 10 ) ), function () {
					el.list.scrollTop = 0;
					var first = el.list.querySelector( 'button' );
					if ( first ) {
						first.focus();
					}
				} );
				break;
			case 'retry':
				loadList();
				break;
			case 'colsort':
				if ( v === S.sort ) {
					setSort( v, 'asc' === sortDir() ? 'desc' : 'asc', true );
				} else {
					setSort( v, DEFAULT_DIR[ v ] || 'asc', true );
				}
				break;
			case 'retrydetail':
				if ( null !== S.sel ) {
					S.detailErr = '';
					renderDetail();
					loadDetail( S.sel, { focus: true } );
				}
				break;
			case 'clearq':
				S.q = '';
				S.type = 'all';
				el.q.value = '';
				newList().then( function () {
					el.q.focus();
				} );
				break;
			case 'scan':
				runScan();
				break;
			case 'recheck':
				doRecheck();
				break;
			case 'dismiss':
				doDismiss();
				break;
			case 'restore':
				doRestore();
				break;
			case 'save':
				doSave( v );
				break;
			case 'remove':
				doRemove( v );
				break;
			case 'removeopen':
				S.removeOpen = ! S.removeOpen;
				renderDetail();
				var ro = el.detail.querySelector( S.removeOpen ? '[data-dbl-remove]' : '[data-dbl-remove-open]' );
				if ( ro ) {
					ro.focus();
				}
				break;
			case 'rediropen':
				S.redirOpen = ! S.redirOpen;
				S.redirValue = '';
				delete S.placeErr.redirect;
				renderDetail();
				var rf = el.detail.querySelector( S.redirOpen ? '[data-dbl-redirect-field]' : '[data-dbl-redirect]' );
				if ( rf ) {
					rf.focus();
				}
				break;
			case 'redirsave':
				doRedirect();
				break;
			case 'showall':
				S.showAll = true;
				renderDetail();
				var sixth = el.detail.querySelectorAll( '.dbl-place' )[ 5 ];
				var target = sixth ? Array.prototype.filter.call( sixth.querySelectorAll( 'a, button' ), function ( b ) {
					return ! b.disabled;
				} )[ 0 ] : null;
				if ( target ) {
					target.focus();
				} else {
					focusTitle();
				}
				break;
			case 'openfix':
				S.fixOpen = true;
				renderDetail();
				var ff = el.detail.querySelector( '[data-dbl-fix-field]' );
				if ( ff ) {
					ff.focus();
				}
				break;
			case 'resetfix':
				if ( S.detail ) {
					delete S.draft[ S.detail.id ];
				}
				renderDetail();
				var rr = el.detail.querySelector( '[data-dbl-fix-field]' );
				if ( rr ) {
					rr.focus();
				}
				break;
			case 'suggest':
				if ( S.detail && S.detail.suggestion ) {
					S.draft[ S.detail.id ] = S.detail.suggestion.url;
					renderDetail();
					var sv = el.detail.querySelector( '[data-dbl-save]:not([disabled])' );
					if ( sv ) {
						sv.focus();
					}
				}
				break;
			case 'media':
				openMedia();
				break;
		}
	} );

	// Keep save buttons and the hint in step with the address as it is typed,
	// without re-rendering the field (so the caret stays put).
	var searchTimer = null;
	app.addEventListener( 'input', function ( e ) {
		var t = e.target;
		if ( t === el.q ) {
			window.clearTimeout( searchTimer );
			searchTimer = window.setTimeout( function () {
				S.q = String( el.q.value || '' ).trim();
				newList();
			}, 300 );
			return;
		}
		if ( t.hasAttribute && t.hasAttribute( 'data-dbl-redirect-field' ) ) {
			S.redirValue = t.value;
			return;
		}
		if ( ! t.hasAttribute || ! t.hasAttribute( 'data-fix' ) || ! S.detail ) {
			return;
		}
		var d = S.detail;
		if ( String( d.id ) !== t.getAttribute( 'data-fix' ) ) {
			return;
		}
		S.draft[ d.id ] = t.value;
		var problem = draftProblem( d );
		var ok = ! problem;
		Array.prototype.forEach.call( el.detail.querySelectorAll( '[data-dbl-save]' ), function ( b ) {
			b.disabled = ! ok || !! S.busy;
			b.classList.toggle( 'dbl-btn-primary', ok );
		} );
		var label = t.closest( '.dui-fieldrow' ).querySelector( 'label' );
		if ( label && ! label.querySelector( '[data-act="resetfix"]' ) ) {
			label.insertAdjacentHTML( 'beforeend', '<button type="button" class="dui-btn dbl-btn-sm dbl-btn-text" data-act="resetfix" style="min-height:24px;font-weight:500">' + esc( T.reset ) + '</button>' );
		}
		window.clearTimeout( t.dblTimer );
		t.dblTimer = window.setTimeout( function () {
			// The pane may have moved to another link since the keystroke.
			if ( ! t.isConnected || ! S.detail || String( S.detail.id ) !== t.getAttribute( 'data-fix' ) ) {
				return;
			}
			var hint = t.parentNode ? t.parentNode.querySelector( '#dbl-fixhint' ) : null;
			if ( ! hint ) {
				return;
			}
			t.classList.toggle( 'is-bad', !! problem );
			t.setAttribute( 'aria-invalid', problem ? 'true' : 'false' );
			hint.className = problem ? 'dui-err' : 'dui-hint';
			hint.textContent = problem || T.hint;
		}, 350 );
	} );

	app.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( t === el.type ) {
			S.type = t.value;
			newList();
		} else if ( t === el.sort ) {
			var parts = String( t.value ).split( ':' );
			if ( DEFAULT_DIR[ parts[ 0 ] ] ) {
				setSort( parts[ 0 ], 'asc' === parts[ 1 ] ? 'asc' : 'desc', false );
			}
		} else if ( t === el.viewSelect ) {
			setView( t.value );
		}
	} );

	app.addEventListener( 'keydown', function ( e ) {
		var t = e.target;
		if ( t && t.hasAttribute && t.hasAttribute( 'data-fix' ) && 'Enter' === e.key ) {
			e.preventDefault();
			var saves = el.detail.querySelectorAll( '[data-dbl-save]' );
			if ( 1 === saves.length && ! saves[ 0 ].disabled && ! S.busy ) {
				saves[ 0 ].click();
			}
			return;
		}
		if ( t && t.hasAttribute && t.hasAttribute( 'data-dbl-redirect-field' ) && 'Enter' === e.key ) {
			e.preventDefault();
			if ( ! e.repeat ) {
				doRedirect();
			}
			return;
		}
		var item = t.closest ? t.closest( '#dbl-list .dui-item' ) : null;
		if ( item && ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) ) {
			e.preventDefault();
			var items = Array.prototype.slice.call( el.list.querySelectorAll( '.dui-item' ) );
			var next = items[ items.indexOf( item ) + ( 'ArrowDown' === e.key ? 1 : -1 ) ];
			if ( next ) {
				next.focus();
			}
		}
	} );

	document.addEventListener( 'keydown', function ( e ) {
		var t = e.target;
		var typing = t && t.closest && t.closest( 'input, select, textarea, [contenteditable="true"]' );
		var modal = document.querySelector( '.media-modal' );
		if ( modal && modal.offsetParent ) {
			return;
		}
		if ( 'Escape' === e.key ) {
			if ( el.keyPop && ! el.keyPop.hidden ) {
				setKeyPop( false );
				el.keyBtn.focus();
				return;
			}
			if ( null !== S.sel && ( ! typing || ( t && t.hasAttribute( 'data-fix' ) ) ) ) {
				e.preventDefault();
				closeLink();
			}
			return;
		}
		if ( ( e.ctrlKey || e.metaKey ) && ! e.shiftKey && ! e.altKey && ( 'z' === e.key || 'Z' === e.key ) && ! typing && toastUndo && ! el.toast.hidden ) {
			e.preventDefault();
			runUndo();
			return;
		}
		if ( typing || e.altKey || e.ctrlKey || e.metaKey ) {
			return;
		}
		if ( null !== S.sel && ( 'j' === e.key || 'k' === e.key ) ) {
			var b = el.detail.querySelector( '[data-dbl-tool="' + ( 'j' === e.key ? 'next' : 'prev' ) + '"]' );
			if ( b && ! b.disabled ) {
				e.preventDefault();
				b.click();
			}
		}
	} );

	if ( el.scan ) {
		el.scan.addEventListener( 'click', runScan );
	}

	if ( el.keyBtn ) {
		el.keyBtn.addEventListener( 'click', function () {
			setKeyPop( el.keyPop.hidden );
		} );
	}

	if ( el.key ) {
		var pref = keyPref();
		var want = '' === pref || 'open' === pref;
		// Setting `open` from here fires a toggle event too; that one is ours,
		// not the admin's choice, so it must not be saved as one.
		var ours = el.key.open !== want;
		el.key.open = want;
		keySeenPending = '' === pref;
		el.key.addEventListener( 'toggle', function () {
			if ( ours ) {
				ours = false;
				return;
			}
			keySeenPending = false;
			saveKeyPref( el.key.open ? 'open' : 'folded' );
		} );
	}

	window.addEventListener( 'resize', function () {
		sizeFrame();
		markKeySeen();
		if ( el.keyPop && ! el.keyPop.hidden ) {
			setKeyPop( true );
		}
	} );
	window.addEventListener( 'load', sizeFrame );
	if ( window.MutationObserver ) {
		var wpbody = document.getElementById( 'wpbody-content' ) || document.body;
		new window.MutationObserver( function () {
			window.requestAnimationFrame( sizeFrame );
		} ).observe( wpbody, { childList: true } );
		new window.MutationObserver( function () {
			window.requestAnimationFrame( sizeFrame );
		} ).observe( app, { childList: true } );
	}

	/* ---------- start ---------- */
	var initial = boot.initial;
	if ( initial && 'object' === typeof initial ) {
		applyList( initial, false );
	} else {
		renderAll();
		loadList();
	}
	sizeFrame();
}() );
