/**
 * AI Site Assistant shared shell helpers.
 *
 * Toast, dismissible banners and the confirm dialog. Loaded on every
 * AI Site Assistant admin screen before the per-screen scripts.
 *
 * @namespace WSAISAShell
 */
( function () {
	'use strict';

	var toastTimer = null;
	var strings = window.WSAISAShellConfig || {};

	function byId( id ) {
		return document.getElementById( id );
	}

	function string( key, fallback ) {
		return typeof strings[ key ] === 'string' && strings[ key ] ? strings[ key ] : fallback;
	}

	/**
	 * Bottom-centre dark toast with a Dismiss button (mockup `toast`).
	 * Auto-clears after 4 seconds, matching the mockup's `say()`.
	 */
	function toast( msg ) {
		var host = byId( 'sp-toast' );
		if ( ! host ) {
			return;
		}
		clearTimeout( toastTimer );
		host.textContent = '';
		var text = document.createElement( 'span' );
		text.textContent = String( msg || '' );
		var dismiss = document.createElement( 'button' );
		dismiss.type = 'button';
		dismiss.className = 'sp-toast__dismiss';
		dismiss.textContent = string( 'dismiss', 'Dismiss' );
		dismiss.addEventListener( 'click', function () {
			host.hidden = true;
		} );
		host.appendChild( text );
		host.appendChild( dismiss );
		host.hidden = false;
		toastTimer = setTimeout( function () {
			host.hidden = true;
		}, 4000 );
	}

	/**
	 * Banner dismissal: hide for this browser session only. The server keeps
	 * deriving the banner from real state, so a fixed condition brings it back
	 * next session — dismissal never silences a real problem permanently.
	 */
	function initBanners() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-sp-banner]' ), function ( banner ) {
			var id = banner.getAttribute( 'data-sp-banner' ) || '';
			var key = 'sp-banner-' + id;
			try {
				if ( id && window.sessionStorage.getItem( key ) === '1' ) {
					banner.hidden = true;
				}
			} catch ( e ) { /* sessionStorage unavailable — banner stays. */ }
			var btn = banner.querySelector( '.sp-banner__dismiss' );
			if ( btn ) {
				btn.addEventListener( 'click', function () {
					banner.hidden = true;
					try {
						if ( id ) {
							window.sessionStorage.setItem( key, '1' );
						}
					} catch ( e ) { /* ignore */ }
				} );
			}
		} );
	}

	/**
	 * Keep Tab inside an open dialog and call onEscape for the Escape key.
	 *
	 * @param {HTMLElement} dialog
	 * @param {Function} onEscape
	 * @return {Function} Call it when the dialog closes.
	 */
	function trapFocus( dialog, onEscape ) {
		function onKey( event ) {
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				onEscape();
				return;
			}
			if ( 'Tab' !== event.key ) {
				return;
			}
			var items = Array.prototype.filter.call( dialog.querySelectorAll( 'a[href], button, input, select, textarea' ), function ( node ) {
				return ! node.disabled && node.getClientRects().length > 0;
			} );
			if ( ! items.length ) {
				event.preventDefault();
				return;
			}
			var edge = event.shiftKey ? items[ 0 ] : items[ items.length - 1 ];
			if ( document.activeElement === edge || -1 === items.indexOf( document.activeElement ) ) {
				event.preventDefault();
				( event.shiftKey ? items[ items.length - 1 ] : items[ 0 ] ).focus();
			}
		}
		document.addEventListener( 'keydown', onKey, true );
		return function () {
			document.removeEventListener( 'keydown', onKey, true );
		};
	}

	/**
	 * Accessible confirm dialog. Resolves true only when the action button is
	 * pressed; Escape, Cancel and a click on the backdrop resolve false. Focus is
	 * kept inside the dialog and returns to the control that opened it.
	 *
	 * @param {{title:string, body?:string, confirmLabel?:string, cancelLabel?:string, danger?:boolean}} options
	 * @return {Promise<boolean>}
	 */
	function confirmDialog( options ) {
		var opts = options || {};
		return new Promise( function ( resolve ) {
			var opener = document.activeElement;
			var stamp = String( Date.now() );
			var root = document.createElement( 'div' );
			root.className = 'sp-modal';
			root.setAttribute( 'data-sp-confirm-dialog', '' );

			var dialog = document.createElement( 'div' );
			dialog.className = 'sp-modal__dialog';
			dialog.setAttribute( 'role', 'alertdialog' );
			dialog.setAttribute( 'aria-modal', 'true' );
			dialog.setAttribute( 'aria-labelledby', 'sp-confirm-title-' + stamp );

			var icon = document.createElement( 'span' );
			icon.className = 'sp-modal__icon' + ( opts.danger ? ' is-danger' : '' );
			icon.setAttribute( 'aria-hidden', 'true' );
			// Static markup only; no caller data reaches innerHTML.
			icon.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8v5M12 17h.01M10.3 3.9 2.5 17.4a2 2 0 0 0 1.7 3h15.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"></path></svg>';
			dialog.appendChild( icon );

			var title = document.createElement( 'h2' );
			title.className = 'sp-modal__title';
			title.id = 'sp-confirm-title-' + stamp;
			title.textContent = String( opts.title || '' );
			dialog.appendChild( title );

			if ( opts.body ) {
				var body = document.createElement( 'p' );
				body.className = 'sp-modal__text';
				body.id = 'sp-confirm-body-' + stamp;
				body.textContent = String( opts.body );
				dialog.setAttribute( 'aria-describedby', body.id );
				dialog.appendChild( body );
			}

			var foot = document.createElement( 'div' );
			foot.className = 'sp-modal__foot';
			var cancel = document.createElement( 'button' );
			cancel.type = 'button';
			cancel.className = 'sp-btn sp-btn--ghost';
			cancel.textContent = opts.cancelLabel || string( 'cancel', 'Cancel' );
			var ok = document.createElement( 'button' );
			ok.type = 'button';
			ok.className = 'sp-btn' + ( opts.danger ? ' sp-btn--danger-solid' : '' );
			ok.textContent = opts.confirmLabel || 'OK';
			foot.appendChild( cancel );
			foot.appendChild( ok );
			dialog.appendChild( foot );
			root.appendChild( dialog );
			( document.querySelector( '.sp-app' ) || document.body ).appendChild( root );

			function close( result ) {
				release();
				root.remove();
				if ( opener && typeof opener.focus === 'function' ) {
					opener.focus();
				}
				resolve( result );
			}

			cancel.addEventListener( 'click', function () { close( false ); } );
			ok.addEventListener( 'click', function () { close( true ); } );
			root.addEventListener( 'click', function ( event ) {
				if ( event.target === root ) {
					close( false );
				}
			} );
			var release = trapFocus( dialog, function () { close( false ); } );
			// The safe choice has focus first, so Enter never destroys anything by accident.
			cancel.focus();
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			initBanners();
		} );
	} else {
		initBanners();
	}

	window.WSAISAShell = {
		toast: toast,
		confirm: confirmDialog,
		trapFocus: trapFocus
	};
}() );
