/* global WSAISAAI */
/**
 * Channel-scoped controls for the mockup-aligned Answer Desk Human handoff tab.
 * Provider connection checks only run after an explicit administrator confirm.
 */
( function () {
	'use strict';

	var root = document.querySelector( '[data-sp-handoff-settings]' );
	if ( ! root ) { return; }

	var config = window.WSAISAAI || {};

	function strings() { return config.i18n || {}; }

	// Labels come translated from PHP; the English fallbacks only cover a missing string.
	function text( key, fallback ) { return strings()[ key ] || fallback; }

	// A lost connection rejects with the browser's own English text; an empty message shows ours instead.
	function offline() { throw new Error( '' ); }

	function state( enabled, configured ) {
		if ( enabled && configured ) { return { key: 'ready', label: text( 'handoffReady', 'Ready' ) }; }
		if ( enabled ) { return { key: 'needs-setup', label: text( 'handoffNeedsSetup', 'Needs setup' ) }; }
		if ( configured ) { return { key: 'paused', label: text( 'handoffPaused', 'Paused' ) }; }
		return { key: 'off', label: text( 'handoffNotConfigured', 'Not configured' ) };
	}

	function cardEnabled( card ) { return card.getAttribute( 'data-sp-handoff-enabled' ) === '1'; }
	function cardConfigured( card ) { return card.getAttribute( 'data-sp-handoff-configured' ) === '1'; }

	function statusElement( card ) { return card.querySelector( '[data-sp-handoff-status]' ); }
	function setStatus( card, message, kind ) {
		var node = statusElement( card );
		if ( ! node ) { return; }
		node.textContent = message || '';
		node.setAttribute( 'data-state', kind || '' );
	}

	function editButton( card ) { return card.querySelector( '[data-sp-handoff-edit]' ); }
	function defaultEditLabel( card ) { return cardEnabled( card ) || cardConfigured( card ) ? text( 'handoffEdit', 'Edit' ) : text( 'handoffConnect', 'Connect' ); }

	function openCard( card, enableWhenSaved ) {
		var form = card.querySelector( '[data-sp-handoff-form]' );
		if ( ! form ) { return; }
		form.hidden = false;
		card.classList.add( 'is-open' );
		if ( enableWhenSaved ) { card.setAttribute( 'data-sp-handoff-pending-enable', '1' ); }
		var edit = editButton( card );
		if ( edit ) { edit.textContent = text( 'handoffClose', 'Close' ); }
	}

	function closeCard( card, reset, keepStatus ) {
		var form = card.querySelector( '[data-sp-handoff-form]' );
		if ( ! form ) { return; }
		if ( reset ) { form.reset(); }
		form.hidden = true;
		card.classList.remove( 'is-open' );
		card.removeAttribute( 'data-sp-handoff-pending-enable' );
		var edit = editButton( card );
		if ( edit ) { edit.textContent = defaultEditLabel( card ); }
		if ( ! keepStatus ) { setStatus( card, '', '' ); }
	}

	function setBusy( card, busy ) {
		var elements = card.querySelectorAll( 'button, input' );
		Array.prototype.forEach.call( elements, function ( element ) {
			if ( element.hasAttribute( 'data-sp-handoff-test' ) && ! cardConfigured( card ) ) { return; }
			element.disabled = busy;
		} );
	}

	function payload( card, enabled ) {
		var form = card.querySelector( '[data-sp-handoff-form]' );
		var values = {
			channel: card.getAttribute( 'data-sp-handoff-channel' ),
			enabled: enabled
		};
		if ( ! form ) { return values; }

		new FormData( form ).forEach( function ( value, key ) {
			values[ key ] = value;
		} );
		return values;
	}

	// Keeps a phone number or chat ID readable inside a right-to-left sentence, as AnswerDeskHandoffPage::ltr() does.
	function ltr( input ) { return '\u2066' + ( input ? input.value.trim() : '' ) + '\u2069'; }

	function summary( card, channel ) {
		var form = card.querySelector( '[data-sp-handoff-form]' );
		if ( ! form || ! channel.configured ) { return text( 'handoffNotSetUp', 'Not set up yet' ); }
		if ( channel.id === 'email' ) {
			var recipient = form.elements.email_to ? form.elements.email_to.value.trim() : '';
			return recipient || text( 'handoffEmailAdmin', 'Uses the WordPress administration email' );
		}
		if ( channel.id === 'telegram' ) {
			return text( 'handoffTelegramSummary', 'Credential stored securely; chat %s' ).replace( '%s', ltr( form.elements.telegram_chat ) );
		}
		return text( 'handoffTwilioSummary', 'Credentials stored securely; sends to %s' ).replace( '%s', ltr( form.elements.twilio_to ) );
	}

	// The inbox strip is rendered by the server; when availability changes in place, swap its state and text
	// so the page never says visitors are not offered a person while a channel is ready, or the reverse.
	function syncInboxStrip( available ) {
		var strip = document.querySelector( '[data-sp-handoff-inbox-strip]' );
		if ( ! strip ) { return; }
		var next = available ? ( strip.getAttribute( 'data-count-state' ) || 'quiet' ) : 'unavailable';
		strip.setAttribute( 'data-sp-handoff-inbox-strip', next );
		[ 'is-waiting', 'is-quiet', 'is-unavailable' ].forEach( function ( className ) { strip.classList.remove( className ); } );
		strip.classList.add( 'is-' + next );
		var bodyNode = strip.querySelector( '.sp-answer-handoff-inbox__text' );
		var body = strip.getAttribute( available ? 'data-body-ready' : 'data-body-unavailable' );
		if ( bodyNode && body ) { bodyNode.textContent = body; }
	}

	function apply( card, result ) {
		var channel = result.channel || {};
		var enabled = !!channel.enabled;
		var configured = !!channel.configured;
		var visual = state( enabled, configured );
		card.setAttribute( 'data-sp-handoff-enabled', enabled ? '1' : '0' );
		card.setAttribute( 'data-sp-handoff-configured', configured ? '1' : '0' );
		root.setAttribute( 'data-sp-handoff-available', result.handoff_available ? '1' : '0' );
		syncInboxStrip( !! result.handoff_available );
		[ 'is-ready', 'is-needs-setup', 'is-paused', 'is-off' ].forEach( function ( className ) { card.classList.remove( className ); } );
		card.classList.add( 'is-' + visual.key );

		var switcher = card.querySelector( '[data-sp-handoff-toggle]' );
		if ( switcher ) {
			switcher.classList.toggle( 'is-on', enabled );
			switcher.setAttribute( 'aria-checked', enabled ? 'true' : 'false' );
		}
		var badge = card.querySelector( '[data-sp-handoff-state]' );
		if ( badge ) {
			badge.textContent = visual.label;
			badge.className = 'sp-answer-handoff-state is-' + visual.key;
		}
		var test = card.querySelector( '[data-sp-handoff-test]' );
		if ( test ) { test.disabled = ! configured; }
		var form = card.querySelector( '[data-sp-handoff-form]' );
		if ( form ) {
			// The fields hold what was stored, also as their default: Close resets the form, and the switch sends it.
			Object.keys( channel.values || {} ).forEach( function ( name ) {
				form.elements[ name ].defaultValue = channel.values[ name ];
				form.elements[ name ].value = channel.values[ name ];
			} );
			Array.prototype.forEach.call( form.querySelectorAll( '[data-sp-handoff-secret]' ), function ( input ) {
				var stored = !!channel[ input.getAttribute( 'data-sp-handoff-secret' ) ];
				var clear = form.elements[ 'clear_' + input.name ];
				input.value = '';
				input.placeholder = input.getAttribute( stored ? 'data-placeholder-saved' : 'data-placeholder-empty' );
				// "Remove saved …" is a one-time request: left ticked, the next save would remove the new credential.
				clear.checked = false;
				clear.closest( 'label' ).hidden = ! stored;
			} );
		}
		var summaryNode = card.querySelector( '[data-sp-handoff-summary]' );
		if ( summaryNode ) { summaryNode.textContent = summary( card, channel ); }
	}

	function save( card, enabled ) {
		if ( ! config.restUrl || ! config.nonce ) {
			setStatus( card, strings().handoffSaveFailed || 'Could not save the handoff channel. Please try again.', 'error' );
			return Promise.reject( new Error( 'missing_rest_configuration' ) );
		}

		// FormData intentionally omits disabled controls, so read the scoped
		// payload before marking the card busy.
		var values = payload( card, enabled );
		var refused = '';
		setBusy( card, true );
		setStatus( card, strings().handoffSaving || 'Saving...', 'busy' );
		return window.fetch( config.restUrl + 'handoff/admin-settings', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			},
			body: JSON.stringify( values )
		} ).catch( offline ).then( function ( response ) {
			return response.json().catch( function () { return {}; } ).then( window.WSAISAShell.session ).then( function ( data ) {
				if ( ! response.ok || ! data.ok ) {
					refused = data.field || '';
					throw new Error( data.message || '' );
				}
				return data;
			} );
		} ).then( function ( data ) {
			apply( card, data );
			card.removeAttribute( 'data-sp-handoff-pending-enable' );
			setStatus( card, strings().handoffSaved || 'Saved.', 'saved' );
			return data;
		} ).catch( function ( error ) {
			setStatus( card, error.message || strings().handoffSaveFailed || 'Could not save the handoff channel. Please try again.', 'error' );
			throw error;
		} ).finally( function () {
			setBusy( card, false );
			// A value the server refused: put the cursor in its field, below which the reason shows.
			var field = refused ? card.querySelector( '[data-sp-handoff-form] [name="' + refused + '"]' ) : null;
			if ( field ) { field.focus(); }
		} );
	}

	function testConnection( button ) {
		var card = button.closest( '[data-sp-handoff-card]' );
		var url = button.getAttribute( 'data-sp-handoff-test-url' );
		if ( ! card || ! url || ! config.nonce || ! window.confirm( strings().handoffConnectionPrompt || 'This contacts the provider to validate the saved credential. Continue?' ) ) { return; }
		setBusy( card, true );
		setStatus( card, text( 'handoffChecking', 'Checking connection...' ), 'busy' );
		window.fetch( url, {
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': config.nonce }
		} ).catch( offline ).then( function ( response ) {
			return response.json().catch( function () { return {}; } ).then( window.WSAISAShell.session ).then( function ( data ) {
				if ( ! response.ok || ! data.ok ) { throw new Error( data.message || '' ); }
				return data;
			} );
		} ).then( function ( data ) {
			setStatus( card, data.message || text( 'handoffVerified', 'Connection verified.' ), 'saved' );
		} ).catch( function ( error ) {
			setStatus( card, error.message || strings().handoffConnectionFailed || 'Could not check the connection. Please try again.', 'error' );
		} ).finally( function () {
			setBusy( card, false );
		} );
	}

	root.addEventListener( 'click', function ( event ) {
		var toggle = event.target.closest( '[data-sp-handoff-toggle]' );
		if ( toggle ) {
			var toggleCard = toggle.closest( '[data-sp-handoff-card]' );
			if ( ! toggleCard ) { return; }
			if ( ! cardConfigured( toggleCard ) && ! cardEnabled( toggleCard ) ) {
				openCard( toggleCard, true );
				return;
			}
			// A closed form holds the stored values, not what the browser put back into it on the way Back.
			if ( ! toggleCard.classList.contains( 'is-open' ) ) { toggleCard.querySelector( '[data-sp-handoff-form]' ).reset(); }
			save( toggleCard, ! cardEnabled( toggleCard ) ).catch( function () {
				// The reason stands in the form, so a closed card opens to show it.
				openCard( toggleCard, false );
				statusElement( toggleCard ).scrollIntoView( { block: 'nearest' } );
			} );
			return;
		}

		var edit = event.target.closest( '[data-sp-handoff-edit]' );
		if ( edit ) {
			var editCard = edit.closest( '[data-sp-handoff-card]' );
			if ( ! editCard ) { return; }
			if ( editCard.classList.contains( 'is-open' ) ) {
				closeCard( editCard, true );
			} else {
				openCard( editCard, ! cardConfigured( editCard ) && ! cardEnabled( editCard ) );
			}
			return;
		}

		var cancel = event.target.closest( '[data-sp-handoff-cancel]' );
		if ( cancel ) {
			var cancelCard = cancel.closest( '[data-sp-handoff-card]' );
			if ( cancelCard ) { closeCard( cancelCard, true ); }
			return;
		}

		var add = event.target.closest( '[data-sp-handoff-add="twilio"]' );
		if ( add ) {
			var twilio = root.querySelector( '[data-sp-handoff-card][data-sp-handoff-channel="twilio"]' );
			if ( twilio ) {
				twilio.hidden = false;
				// SMS (Twilio) is the only channel to add, so the whole section goes once it is added.
				var addSection = add.closest( '[data-sp-handoff-add-section]' );
				if ( addSection ) {
					addSection.hidden = true;
				} else {
					add.hidden = true;
				}
				openCard( twilio, true );
			}
			return;
		}

		var test = event.target.closest( '[data-sp-handoff-test]' );
		if ( test && ! test.disabled ) { testConnection( test ); }
	} );

	// Which contact details the visitor's handoff card asks for. All four are sent together.
	function saveDetails( form ) {
		var status = form.querySelector( '[data-sp-handoff-details-status]' );
		var button = form.querySelector( '[data-sp-handoff-details-save]' );
		var fields = {};
		[ 'name', 'email', 'phone', 'website' ].forEach( function ( key ) {
			var checked = form.querySelector( 'input[name="' + key + '"]:checked' );
			fields[ key ] = checked ? checked.value : 'off';
		} );
		function show( message, kind ) {
			if ( ! status ) { return; }
			status.textContent = message;
			status.setAttribute( 'data-state', kind );
		}
		if ( ! config.restUrl || ! config.nonce ) {
			show( strings().handoffDetailsFailed || 'Could not save the details. Please try again.', 'error' );
			return;
		}
		if ( button ) { button.disabled = true; }
		show( strings().handoffSaving || 'Saving...', 'busy' );
		// With plain permalinks the REST root already carries '?rest_route=', so
		// the locale is joined with '&' there.
		window.fetch( config.restUrl + 'handoff/visitor-fields' + ( -1 !== config.restUrl.indexOf( '?' ) ? '&' : '?' ) + '_locale=user', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce },
			body: JSON.stringify( { fields: fields } )
		} ).catch( offline ).then( function ( response ) {
			return response.json().catch( function () { return {}; } ).then( window.WSAISAShell.session ).then( function ( data ) {
				if ( ! response.ok || ! data.ok ) { throw new Error( data.message || '' ); }
				return data;
			} );
		} ).then( function () {
			show( strings().handoffDetailsSaved || 'Saved.', 'saved' );
		} ).catch( function ( error ) {
			show( error.message || strings().handoffDetailsFailed || 'Could not save the details. Please try again.', 'error' );
		} ).finally( function () {
			if ( button ) { button.disabled = false; }
		} );
	}

	root.addEventListener( 'submit', function ( event ) {
		var details = event.target.closest( '[data-sp-handoff-details-form]' );
		if ( details ) {
			event.preventDefault();
			saveDetails( details );
			return;
		}
		var form = event.target.closest( '[data-sp-handoff-form]' );
		if ( ! form ) { return; }
		event.preventDefault();
		var card = form.closest( '[data-sp-handoff-card]' );
		if ( ! card ) { return; }
		var enabled = cardEnabled( card ) || card.getAttribute( 'data-sp-handoff-pending-enable' ) === '1';
		save( card, enabled ).catch( function () {} );
	} );
}() );
