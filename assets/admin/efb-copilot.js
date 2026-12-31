/* global WSAISAEFB, valj_efb, editFormEfb, efb_var */
( function () {
	'use strict';

	var cfg = window.WSAISAEFB || {};
	var WIDTH = { full: '100', half: '50', third: '33', quarter: '25' };
	var FIELD_PROPERTIES = cfg.fieldProperties || {};
	var FORM_PROPERTIES = cfg.formProperties || {};
	// What the installed Easy Form Builder edition accepts (EfbEdition.php); 0 and empty lists mean no limit.
	var LIMITS = Object.assign( { max_steps: 0, types: [], properties: [] }, cfg.limits );
	var history = [];
	var busy = false;
	// Raised by every message and by New chat, so a late answer never lands in the next conversation.
	var chatTurn = 0;
	var greeted = false;
	var recorder = null;
	var recorderStream = null;
	var recorderChunks = [];
	var recorderStartedAt = 0;
	var recorderTimer = null;
	var voiceInputPrefix = '';
	var selectedField = null;
	// The id whose selection message is already the newest thing in the transcript, so a
	// Clear and reselect of the same field does not repeat an identical line. The banner
	// stays the standing indicator of the context.
	var lastIntroFieldId = '';
	function t( key, fallback, replacement ) {
		var value = cfg.i18n && cfg.i18n[ key ] ? cfg.i18n[ key ] : fallback;
		if ( replacement === undefined ) { return value; }
		// Accepts one value or a list for numbered placeholders (%1$s, %2$s). A replacer
		// function keeps `$&`-style sequences in field labels literal.
		var args = Array.isArray( replacement ) ? replacement : [ replacement ];
		var next = 0;
		return value.replace( /%(?:(\d+)\$)?s/g, function ( match, position ) {
			var i = position ? Number( position ) - 1 : next++;
			return i < args.length ? String( args[ i ] ) : match;
		} );
	}
	function responseLanguage( text ) { if ( /[\u0600-\u06ff]/.test( text ) ) { return /[\u067e\u0686\u0698\u06af]/.test( text ) ? 'fa' : 'ar'; } if ( /[\u0400-\u04ff]/.test( text ) ) { return 'ru'; } return cfg.language || 'en'; }
	function speakReply( text ) { if ( ! cfg.voiceResponses || ! text || ! window.speechSynthesis || ! window.SpeechSynthesisUtterance ) { return; } window.speechSynthesis.cancel(); var utterance = new SpeechSynthesisUtterance( text ); utterance.lang = responseLanguage( text ); utterance.rate = 1; window.speechSynthesis.speak( utterance ); }

	function el( tag, attrs, children ) {
		var n = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			if ( k === 'class' ) { n.className = attrs[ k ]; }
			else if ( k === 'text' ) { n.textContent = attrs[ k ]; }
			else { n.setAttribute( k, attrs[ k ] ); }
		} );
		( children || [] ).forEach( function ( c ) { if ( c ) { n.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c ); } } );
		return n;
	}
	function $( id ) { return document.getElementById( id ); }
	function api( path, body ) {
		return fetch( cfg.restUrl + path, {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify( body )
		} ).then( function ( r ) {
			return r.text().then( function ( text ) {
				var data = {};
				try { data = text ? JSON.parse( text ) : {}; } catch ( e ) { data = { ok: false, message: t( 'invalidResponse', 'Invalid server response.' ) }; }
				return { status: r.status, data: window.WSAISAShell.session( data ) };
			} );
		} );
	}
	function uploadAudio( blob, duration ) {
		var data = new FormData();
		data.append( 'audio', blob, 'wsaisa-voice.webm' );
		data.append( 'duration_ms', String( duration ) );
		data.append( 'language', cfg.language || 'en' );
		return fetch( cfg.restUrl + 'efb/voice/transcribe', { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce }, body: data } ).then( function ( r ) {
			return r.json().catch( function () { return { ok: false, message: t( 'invalidResponse', 'Invalid server response.' ) }; } ).then( window.WSAISAShell.session );
		} );
	}
	function makeTraceId() {
		if ( window.crypto && window.crypto.getRandomValues ) { var values = new Uint32Array( 2 ); window.crypto.getRandomValues( values ); return 'efb-' + values[ 0 ].toString( 36 ) + values[ 1 ].toString( 36 ); }
		return 'efb-' + Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 8 );
	}
	function clientLog( traceId, event, message, context ) {
		if ( ! cfg.restUrl || ! cfg.nonce ) { return; }
		api( 'efb/log', { trace_id: traceId, event: event, message: message, context: context || {} } ).catch( function () {} );
	}

	/* ---------- message rendering ---------- */
	function messages() { return $( 'wsaisa-efb-messages' ); }
	function scrollDown() { var m = messages(); if ( m ) { m.scrollTop = m.scrollHeight; } }
	// Free text takes its direction from its own first strong character (T17): an English reply in a
	// Persian editor, or a Persian question in an English one, reads in its own direction.
	function addUser( text ) {
		messages().appendChild( el( 'div', { class: 'wsaisa-efb-msg wsaisa-efb-msg--user' }, [ el( 'div', { class: 'wsaisa-efb-bubble', dir: 'auto', text: text } ) ] ) );
		scrollDown();
	}
	function addAi( content, wide ) {
		var bubble = el( 'div', { class: 'wsaisa-efb-bubble' } );
		if ( typeof content === 'string' ) { bubble.setAttribute( 'dir', 'auto' ); bubble.textContent = content; } else { bubble.appendChild( content ); }
		var row = el( 'div', { class: 'wsaisa-efb-msg wsaisa-efb-msg--ai' + ( wide ? ' wsaisa-efb-msg--wide' : '' ) }, [ bubble ] );
		messages().appendChild( row );
		scrollDown();
		return bubble;
	}
	function addTyping() {
		var t = el( 'div', { class: 'wsaisa-efb-msg wsaisa-efb-msg--ai', id: 'wsaisa-efb-typing' }, [
			el( 'div', { class: 'wsaisa-efb-bubble' }, [ el( 'span', { class: 'wsaisa-efb-typing' }, [ el( 'span' ), el( 'span' ), el( 'span' ) ] ) ] )
		] );
		messages().appendChild( t );
		scrollDown();
	}
	function removeTyping() { var t = $( 'wsaisa-efb-typing' ); if ( t ) { t.remove(); } }
	// Chips never send. They fill and focus the composer so the admin reads and edits
	// the command before anything leaves the browser (same contract as Form Studio
	// and the chat console). The mockup runs its chips at once; that is a deliberate
	// difference recorded in the S3.2 report.
	function prefill( text ) {
		var input = $( 'wsaisa-efb-input' );
		if ( ! input ) { return; }
		input.value = String( text === undefined || text === null ? '' : text );
		autoGrow();
		input.focus();
		try { input.setSelectionRange( input.value.length, input.value.length ); } catch ( e ) {}
	}
	function chips( items, kind ) {
		var box = el( 'div', { class: 'wsaisa-efb-chips', 'data-sp-efb-chips': kind } );
		items.forEach( function ( it ) {
			var label = typeof it === 'string' ? it : it.title;
			var c = el( 'button', { type: 'button', class: 'wsaisa-efb-chip', 'data-sp-efb-chip': kind, dir: 'auto', text: label } );
			c.addEventListener( 'click', function () { prefill( label ); } );
			box.appendChild( c );
		} );
		return box;
	}

	/* ---------- EFB live structure helpers ---------- */
	function hasLiveForm() { return typeof valj_efb !== 'undefined' && Array.isArray( valj_efb ) && valj_efb.length > 2; }
	function getFormId() { var m = /[?&]id=(\d+)/.exec( window.location.search ); return m ? Number( m[ 1 ] ) : 0; }
	function isFieldItem( it ) { return it && it.type && [ 'form', 'step', 'option', 'r_matrix' ].indexOf( it.type ) === -1; }
	// EFB's Save turns every \" of the form JSON back into ", so one straight double
	// quote (or a backslash that ends a text) destroys the whole form. EFB's editor
	// refuses " < and >. EfbText.php makes the same replacements on the server.
	function efbText( value ) {
		var parts = String( value ).replace( /&(?:quot|#0*34|#x0*22);/gi, '"' ).replace( /&(?:lt|#0*60|#x0*3c);/gi, '<' ).replace( /&(?:gt|#0*62|#x0*3e);/gi, '>' )
			.replace( /<=/g, '≤' ).replace( />=/g, '≥' ).replace( /->/g, '→' ).replace( /</g, '‹' ).replace( />/g, '›' ).split( '"' );
		var left = parts.length - 1;
		var open = false;
		return parts.reduce( function ( out, part ) {
			left--;
			var mark = '”';
			if ( ( ! open || left % 2 === 1 ) && /\p{Nd}$/u.test( out ) ) { mark = '″'; }
			else if ( ! open && ! /[\p{L}\p{M}\p{N}]$/u.test( out ) ) { mark = '“'; open = true; }
			else { open = false; }
			return out + mark + part;
		} ).replace( /\\+$/, '' );
	}
	function efbSafe( value ) {
		if ( typeof value === 'string' ) { return efbText( value ); }
		if ( Array.isArray( value ) ) { return value.map( efbSafe ); }
		if ( value && typeof value === 'object' ) { var out = {}; Object.keys( value ).forEach( function ( key ) { out[ key ] = efbSafe( value[ key ] ); } ); return out; }
		return value;
	}
	// EFB keeps the visible text of a heading or a link in `value`, not in `name`.
	function labelKey( it ) { return it.type === 'heading' || it.type === 'link' ? 'value' : 'name'; }
	function liveFields() {
		if ( ! hasLiveForm() ) { return []; }
		return valj_efb.filter( isFieldItem ).map( function ( it ) { return { id: it.id_, label: it[ labelKey( it ) ] || it.name || it.value || it.id_, type: it.type }; } );
	}
	function liveSteps() {
		if ( typeof valj_efb === 'undefined' || ! Array.isArray( valj_efb ) ) { return []; }
		return valj_efb.filter( function ( it ) { return it && it.type === 'step'; } ).map( function ( it ) {
			return { id: String( it.id_ || it.step || '' ), label: String( it.name || '' ) };
		} ).filter( function ( it ) { return !! it.id; } );
	}
	function findField( target, except ) {
		var t = efbText( target || '' ).toLowerCase();
		return valj_efb.find( function ( it ) { return isFieldItem( it ) && ! ( except && except.indexOf( it ) !== -1 ) && ( String( it.id_ ).toLowerCase() === t || [ it.name, it[ labelKey( it ) ] ].some( function ( label ) { return efbText( label || '' ).trim().toLowerCase() === t; } ) ); } ) || null;
	}
	function selectedLiveField() {
		return selectedField ? findField( selectedField.id ) : null;
	}
	function markSelectedField() {
		document.querySelectorAll( '.wsaisa-efb-field-selected' ).forEach( function ( node ) { node.classList.remove( 'wsaisa-efb-field-selected' ); } );
		var selected = selectedLiveField();
		if ( ! selected ) { return; }
		document.querySelectorAll( '.efbField[data-id]' ).forEach( function ( node ) {
			if ( node.getAttribute( 'data-id' ) === String( selected.id_ ) + '-id' ) { node.classList.add( 'wsaisa-efb-field-selected' ); }
		} );
	}
	function updateSelection() {
		var selected = selectedLiveField();
		if ( selectedField && ! selected ) { selectedField = null; }
		if ( selected ) { selectedField = { id: String( selected.id_ ), label: String( selected.name || selected.value || selected.id_ ), type: String( selected.type ) }; }
		var banner = $( 'wsaisa-efb-selection' );
		var label = $( 'wsaisa-efb-selection-label' );
		var context = $( 'wsaisa-efb-context' );
		if ( banner ) { banner.hidden = ! selectedField; }
		if ( label ) { label.textContent = selectedField ? t( 'workingOn', 'Working on %s', selectedField.label ) : ''; }
		if ( context ) { context.textContent = hasLiveForm() ? t( 'editingForm', 'Editing the current form' ) : t( 'designingForm', 'Designing a new form' ); }
		markSelectedField();
	}
	function selectFieldFromTarget( target ) {
		if ( ! target || ! target.closest || target.closest( '#wsaisa-efb-chat, #wsaisa-efb-launch' ) ) { return; }
		var fieldNode = target.closest( '.efbField[data-id]' );
		if ( ! fieldNode ) { return; }
		var dataId = String( fieldNode.getAttribute( 'data-id' ) || '' );
		if ( dataId.slice( -3 ) !== '-id' ) { return; }
		var field = findField( dataId.slice( 0, -3 ) );
		if ( ! field ) { return; }
		var changed = ! selectedField || selectedField.id !== String( field.id_ );
		selectedField = { id: String( field.id_ ), label: String( field.name || field.value || field.id_ ), type: String( field.type ) };
		updateSelection();
		open( false );
		if ( changed && greeted && lastIntroFieldId !== selectedField.id ) {
			addAi( el( 'div', { 'data-sp-efb-intro': 'field', text: t( 'fieldIntro', 'You selected “%s”. Tell me what to change — make it required, rename it, or add help text.', selectedField.label ) } ) );
			lastIntroFieldId = selectedField.id;
		}
	}
	function clearSelection() { selectedField = null; updateSelection(); }
	function maxAmount() { var m = 0; valj_efb.forEach( function ( it ) { var a = Number( it.amount ); if ( a > m ) { m = a; } } ); return m; }
	function propertyApplies( definition, field ) {
		var types = definition && definition.applies_to;
		return ! Array.isArray( types ) || ! types.length || types.indexOf( '*' ) !== -1 || types.indexOf( field.type ) !== -1;
	}
	function enumValue( definition, value ) {
		var values = definition ? definition.values : null;
		if ( ! values ) { return value; }
		if ( Array.isArray( values ) ) {
			// EFB compares style names case-sensitively, so store the catalog's spelling.
			for ( var j = 0; j < values.length; j++ ) { if ( String( values[ j ] ).toLowerCase() === String( value ).toLowerCase() ) { return values[ j ]; } }
			return value;
		}
		var wanted = String( value ).toLowerCase();
		var keys = Object.keys( values );
		for ( var i = 0; i < keys.length; i++ ) {
			if ( keys[ i ].toLowerCase() === wanted || String( values[ keys[ i ] ] ).toLowerCase() === wanted ) { return values[ keys[ i ] ]; }
		}
		return value;
	}
	function catalogValue( definition, value, isForm ) {
		if ( definition.value_type === 'boolean_flag' ) { return isForm ? !! value : ( value ? '1' : '0' ); }
		if ( definition.value_type === 'enum' ) { return enumValue( definition, value ); }
		if ( definition.value_type === 'integer' || definition.value_type === 'number_or_date' ) { return String( value ); }
		return value;
	}
	function setPath( target, path, value ) {
		var parts = String( path ).split( '.' );
		var object = target;
		for ( var i = 0; i < parts.length - 1; i++ ) {
			if ( ! object[ parts[ i ] ] || typeof object[ parts[ i ] ] !== 'object' ) { object[ parts[ i ] ] = {}; }
			object = object[ parts[ i ] ];
		}
		object[ parts[ parts.length - 1 ] ] = value;
	}
	function propertyLabel( key ) { return String( key || '' ).replace( /_/g, ' ' ); }
	function enumAllows( definition, value ) {
		var values = definition && definition.values ? definition.values : {};
		var wanted = String( value ).toLowerCase();
		if ( Array.isArray( values ) ) { return values.some( function ( item ) { return String( item ).toLowerCase() === wanted; } ); }
		return Object.keys( values ).some( function ( key ) { return key.toLowerCase() === wanted || String( values[ key ] ).toLowerCase() === wanted; } );
	}
	var STEP_STYLE_PROPERTIES = [ 'steps_style', 'progress_style', 'hide_steps_row', 'hide_progress_bar' ];
	// EFB already translates its style names for the settings picker; reuse them so
	// the chat names a style exactly as the picker beside it does.
	var STYLE_LABEL_KEYS = { classic: 'styleClassic', circles: 'stepStyleCircles', pills: 'stepStylePills', chevrons: 'stepStyleChevrons', bar: 'progStyleBar', segments: 'progStyleSegments', ring: 'progStyleRing' };
	function styleName( style ) {
		var key = STYLE_LABEL_KEYS[ style ];
		var text = typeof efb_var !== 'undefined' && efb_var && efb_var.text ? efb_var.text : {};
		return key && text[ key ] ? String( text[ key ] ) : String( style );
	}
	function formPropertyApplied( property, value ) {
		if ( property === 'steps_style' ) { return t( 'stepsStyleSet', 'Steps style set to %s', styleName( value ) ); }
		if ( property === 'progress_style' ) { return t( 'progressStyleSet', 'Progress bar style set to %s', styleName( value ) ); }
		if ( property === 'hide_steps_row' ) { return value ? t( 'stepsRowHidden', 'Steps row hidden' ) : t( 'stepsRowShown', 'Steps row shown' ); }
		if ( property === 'hide_progress_bar' ) { return value ? t( 'progressBarHidden', 'Progress bar hidden' ) : t( 'progressBarShown', 'Progress bar shown' ); }
		return t( 'formPropertyUpdated', 'Updated the form setting “%s”', propertyLabel( property ) );
	}
	// EFB draws its form settings panel once. When it is open, keep its hide toggles
	// and style pickers in step with what the chat just changed on valj_efb[0].
	function syncStepStyleControls() {
		var form = valj_efb[ 0 ];
		if ( ! form ) { return; }
		[ [ 'showSIconsEl', 'show_icon', 'steps_style' ], [ 'showSprosiEl', 'show_pro_bar', 'progress_style' ] ].forEach( function ( row ) {
			var hidden = form[ row[ 1 ] ] === true || Number( form[ row[ 1 ] ] ) === 1;
			var toggle = document.getElementById( row[ 0 ] );
			if ( toggle ) { toggle.classList.toggle( 'active', hidden ); }
			var picker = document.getElementById( 'efb-picker-' + row[ 2 ] );
			if ( ! picker ) { return; }
			picker.classList.toggle( 'd-none', hidden );
			var current = String( form[ row[ 2 ] ] || 'classic' );
			Array.prototype.forEach.call( picker.querySelectorAll( '.efb-sp-picker__opt' ), function ( option ) {
				var on = option.getAttribute( 'data-style' ) === current;
				option.classList.toggle( 'active', on );
				option.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			} );
		} );
	}
	function failure( report, index, op, reason ) {
		report.failed.push( { index: index, operation: String( op.op || 'unknown' ), target: String( op.target || '' ), reason: reason } );
	}
	// Reason codes stay in the client log; people read a translated sentence.
	var REASONS = {
		invalid_operation: [ 'reasonInvalidOperation', 'the operation was malformed' ],
		field_not_found: [ 'reasonFieldNotFound', 'the field was not found in this form' ],
		unsupported_field_property: [ 'reasonUnsupportedFieldProperty', 'that field setting cannot be changed here' ],
		property_not_available: [ 'reasonPropertyNotAvailable', 'that setting is not available for this field type' ],
		invalid_colour_or_storage: [ 'reasonInvalidColour', 'the colour or setting value is not valid' ],
		form_property_not_available: [ 'reasonFormPropertyNotAvailable', 'that form setting is not available' ],
		invalid_form_property_value: [ 'reasonInvalidFormPropertyValue', 'Easy Form Builder does not accept that value' ],
		step_template_missing: [ 'reasonStepTemplateMissing', 'the step template was missing from the reply' ],
		field_template_missing: [ 'reasonFieldTemplateMissing', 'the field template was missing from the reply' ],
		invalid_or_duplicate_field_template: [ 'reasonInvalidFieldTemplate', 'the new field was invalid or its ID already exists' ],
		target_is_not_a_choice_field: [ 'reasonNotChoiceField', 'options can only be added to a choice field' ],
		edition_steps: [ 'reasonEditionSteps', 'the free edition of Easy Form Builder allows no further step' ],
		edition_type: [ 'reasonEditionType', 'the free edition of Easy Form Builder does not include this field type' ],
		edition_property: [ 'reasonEditionProperty', 'the free edition of Easy Form Builder does not include this setting' ],
		option_not_found: [ 'reasonOptionNotFound', 'the option was not found' ],
		unsupported_operation: [ 'reasonUnsupportedOperation', 'this change is not supported' ],
		no_operation: [ 'reasonNoOperation', 'the reply contained no change to apply' ],
		exception: [ 'reasonException', 'an unexpected error stopped this change' ],
		render: [ 'reasonRender', 'the Easy Form Builder canvas could not redraw' ]
	};
	function reasonCode( failed ) {
		var code = String( failed && failed.reason ? failed.reason : 'unknown' );
		if ( code.indexOf( 'exception:' ) === 0 ) { return 'exception'; }
		if ( failed && failed.operation === 'render' ) { return 'render'; }
		return code;
	}
	function reasonText( code ) {
		var entry = REASONS[ code ];
		return entry ? t( entry[ 0 ], entry[ 1 ] ) : t( 'reasonUnknown', 'this change could not be applied' );
	}
	function note( text, kind, reason ) {
		var attrs = { class: 'wsaisa-efb-inline-note', text: text, 'data-sp-efb-note': kind };
		if ( reason ) { attrs[ 'data-sp-efb-reason' ] = reason; }
		return el( 'div', attrs );
	}
	var WIDTH_LABELS = { full: [ 'widthFull', 'full width' ], half: [ 'widthHalf', 'half width' ], third: [ 'widthThird', 'one third' ], quarter: [ 'widthQuarter', 'one quarter' ] };
	function widthLabel( value ) { var entry = WIDTH_LABELS[ value ]; return entry ? t( entry[ 0 ], entry[ 1 ] ) : String( value ); }
	function colorToken( value ) {
		var hex = String( value || '' ).toLowerCase();
		var colors = { '#0d6efd': 'primary', '#198754': 'success', '#6c757d': 'secondary', '#ff455f': 'danger', '#e9c31a': 'warning', '#31d2f2': 'info', '#fbfbfb': 'light', '#202a8d': 'darkb', '#898aa9': 'labelEfb', '#83859f': 'd', '#ff4b93': 'pinkEfb', '#ffffff': 'white', '#212529': 'dark', '#777777': 'muted' };
		return colors[ hex ] || ( /^#[a-f0-9]{6}$/.test( hex ) ? 'colorDEfb-' + hex.slice( 1 ) : null );
	}
	function applyEfbColor( target, definition, value ) {
		var token = colorToken( value );
		var key = definition.storage_key || definition.storage_path;
		if ( ! token || ! key ) { return false; }
		if ( key === 'button_color' ) { setPath( target, key, 'btn-' + token ); }
		else if ( key === 'el_border_color' ) { setPath( target, key, 'border-' + token ); }
		else { setPath( target, key, 'text-' + token ); }
		if ( token.indexOf( 'colorDEfb-' ) === 0 && definition.style_path ) { setPath( target, definition.style_path, value ); }
		return true;
	}
	function isChoiceField( field ) { return field && [ 'select', 'radio', 'checkbox', 'multiselect' ].indexOf( field.type ) !== -1; }
	function stepOf( item ) { return String( item.step || '1' ); }
	function isChildItem( item ) { return item.type === 'option' || item.type === 'r_matrix'; }
	function removeField( field, report, target ) {
		valj_efb = valj_efb.filter( function ( it ) { return it !== field && it.parent !== field.id_; } );
		window.valj_efb = valj_efb;
		report.applied.push( t( 'fieldRemoved', 'Removed “%s”', target ) );
		report.changed = true;
	}
	function stepHasField( step, except ) { return valj_efb.some( function ( it, i ) { return i > 0 && isFieldItem( it ) && except.indexOf( it ) === -1 && stepOf( it ) === step; } ); }
	// EFB does not save a form with an empty step, so a field without a place of its own goes into the first
	// empty step, or into the last one.
	function defaultStep() {
		var count = Number( valj_efb[ 0 ] && valj_efb[ 0 ].steps ) || 1;
		var step = 1;
		while ( step < count && stepHasField( String( step ), [] ) ) { step++; }
		return String( step );
	}
	// EFB draws the fields in the order of the array: the first index behind everything of this step.
	function endOfStep( step ) {
		for ( var i = valj_efb.length - 1; i >= 0; i-- ) {
			if ( ! isChildItem( valj_efb[ i ] ) && i > 0 && stepOf( valj_efb[ i ] ) === step ) {
				do { i++; } while ( i < valj_efb.length && isChildItem( valj_efb[ i ] ) );
				return i;
			}
		}
		return valj_efb.length;
	}
	// The place of a replaced field. Of several, the one that would leave its step empty comes first.
	function freedPlace( fields ) {
		return fields.filter( function ( field ) { return ! stepHasField( stepOf( field ), fields ); } )[ 0 ] || fields[ 0 ];
	}
	// Returns the added field when it stands in the place of a replaced one. `before` is the last field such a call
	// returned; the server marks the other new fields of a split with `beside`, so they follow it: "First name" and
	// "Last name" instead of "Name" stay together.
	function addFieldItems( op, report, index, requestedStep, before ) {
		var items = Array.isArray( op.items ) ? op.items : [];
		if ( ! items.length ) { failure( report, index, op, 'field_template_missing' ); return null; }
		if ( items.some( function ( item ) { return item && LIMITS.types.indexOf( item.type ) !== -1; } ) ) { failure( report, index, op, 'edition_type' ); return null; }
		var used = {};
		valj_efb.forEach( function ( item ) { if ( item && item.id_ ) { used[ String( item.id_ ) ] = true; } } );
		for ( var i = 0; i < items.length; i++ ) {
			if ( ! items[ i ] || ! items[ i ].id_ || ! items[ i ].type || used[ String( items[ i ].id_ ) ] ) { failure( report, index, op, 'invalid_or_duplicate_field_template' ); return null; }
			used[ String( items[ i ].id_ ) ] = true;
		}
		// The replaced fields leave only now, when nothing can refuse the new one any more.
		var old = [];
		var names = [];
		( Array.isArray( op.replaces ) ? op.replaces : [] ).forEach( function ( target ) {
			var field = findField( target, old );
			if ( ! field ) { failure( report, index, { op: 'remove_field', target: target }, 'field_not_found' ); return; }
			old.push( field );
			names.push( target );
		} );
		var place = ! requestedStep && old.length ? freedPlace( old ) : null;
		var step = requestedStep ? String( requestedStep ) : ( place ? stepOf( place ) : defaultStep() );
		var beside = ! requestedStep && ! place && op.beside && before ? valj_efb.indexOf( before ) : -1;
		var at = place ? valj_efb.indexOf( place ) : endOfStep( step );
		if ( beside !== -1 ) {
			step = stepOf( before );
			do { beside++; } while ( beside < valj_efb.length && isChildItem( valj_efb[ beside ] ) );
			at = beside;
		}
		var fieldLabel = op.field && op.field.label ? op.field.label : t( 'newFieldLabel', 'New field' );
		var amount = 0;
		valj_efb.slice( 0, at ).forEach( function ( it ) { amount = Math.max( amount, Number( it.amount ) || 0 ); } );
		valj_efb.splice.apply( valj_efb, [ at, 0 ].concat( items.map( function ( source ) { return Object.assign( {}, source, { step: step } ); } ) ) );
		valj_efb.slice( at ).forEach( function ( it ) { amount += 1; it.amount = String( amount ); } );
		old.forEach( function ( field, i ) { removeField( field, report, names[ i ] ); } );
		report.applied.push( t( 'fieldAdded', 'Added “%s”', fieldLabel ) );
		report.changed = true;
		return place || beside !== -1 ? valj_efb.filter( function ( it ) { return it.id_ === items[ 0 ].id_; } )[ 0 ] : null;
	}
	function addStepItem( op, report, index ) {
		var source = op && op.item && typeof op.item === 'object' ? op.item : null;
		if ( ! source || source.type !== 'step' ) { failure( report, index, op || {}, 'step_template_missing' ); return ''; }
		if ( LIMITS.max_steps && liveSteps().length >= LIMITS.max_steps ) { failure( report, index, op, 'edition_steps' ); return ''; }
		var used = {};
		valj_efb.forEach( function ( item ) { if ( item && item.id_ !== undefined ) { used[ String( item.id_ ) ] = true; } } );
		var highest = 0;
		liveSteps().forEach( function ( step ) { var n = Number( step.id ); if ( n > highest ) { highest = n; } } );
		var next = Math.max( 1, highest + 1 );
		while ( used[ String( next ) ] ) { next++; }
		var item = Object.assign( {}, source );
		item.id_ = String( next );
		item.dataId = String( next );
		item.id = String( next );
		item.type = 'step';
		item.classes = item.classes || 'stepNavEfb';
		item.name = String( op.label || item.name || t( 'stepDefaultName', 'Step %s', next ) );
		item.step = String( next );
		item.amount = String( maxAmount() + 1 );
		valj_efb.push( item );
		if ( valj_efb[ 0 ] ) {
			valj_efb[ 0 ].steps = String( next );
			valj_efb[ 0 ].button_state = 'multi';
		}
		report.applied.push( t( 'stepAdded', 'Added the step “%s”', item.name ) );
		report.changed = true;
		return String( next );
	}
	function optionsOf( field ) { return valj_efb.filter( function ( it ) { return it && it.type === 'option' && it.parent === field.id_; } ); }
	// EFB refuses every pick beyond maxSelect. A limit that allowed all options keeps
	// allowing all of them, unless this reply sets the limit itself.
	function keepSelectionCap( field, before, caps ) {
		var after = optionsOf( field ).length;
		if ( after && field.maxSelect !== undefined && Number( field.maxSelect ) === before && caps.indexOf( field.id_ ) === -1 ) { field.maxSelect = String( after ); }
	}
	function applyOps( ops ) {
		var report = { applied: [], failed: [], changed: false };
		var stepRefs = {};
		var caps = [];
		var replacing = null;
		if ( ! Array.isArray( ops ) ) { return report; }
		efbSafe( ops ).forEach( function ( op, index ) {
			try {
				if ( ! op || ! op.op ) { failure( report, index, op || {}, 'invalid_operation' ); return; }
				if ( op.op === 'set_form_name' ) { valj_efb[ 0 ].formName = op.value; report.applied.push( t( 'formRenamed', 'Renamed the form to “%s”', op.value ) ); report.changed = true; }
				else if ( op.op === 'set_confirmation' ) { if ( ! valj_efb[ 0 ].thank_you_message || typeof valj_efb[ 0 ].thank_you_message !== 'object' ) { valj_efb[ 0 ].thank_you_message = {}; } valj_efb[ 0 ].thank_you_message.thankYou = op.value; report.applied.push( t( 'confirmationSet', 'Updated the confirmation message' ) ); report.changed = true; }
				else if ( op.op === 'set_field' ) {
					var f = findField( op.target ); if ( ! f ) { failure( report, index, op, 'field_not_found' ); return; }
					if ( op.prop === 'label' ) { f[ labelKey( f ) ] = op.value; report.applied.push( t( 'fieldRenamed', 'Renamed “%1$s” to “%2$s”', [ op.target, op.value ] ) ); }
					else if ( op.prop === 'required' ) { f.required = op.value ? '1' : '0'; report.applied.push( op.value ? t( 'fieldRequired', 'Made “%s” required', op.target ) : t( 'fieldOptional', 'Made “%s” optional', op.target ) ); }
					else if ( op.prop === 'placeholder' ) { f.placeholder = op.value; report.applied.push( t( 'placeholderSet', 'Set the placeholder of “%s”', op.target ) ); }
					else if ( op.prop === 'width' ) { f.size = WIDTH[ op.value ] || '100'; report.applied.push( t( 'widthSet', 'Set the width of “%1$s” to %2$s', [ op.target, widthLabel( op.value ) ] ) ); }
					else if ( op.prop === 'help' ) { f.message = op.value; report.applied.push( t( 'helpTextSet', 'Set the help text of “%s”', op.target ) ); }
					else { failure( report, index, op, 'unsupported_field_property' ); return; }
					report.changed = true;
				}
				else if ( op.op === 'set_field_property' ) {
					var pf = findField( op.target ); var pd = FIELD_PROPERTIES[ op.property ];
					if ( ! pf ) { failure( report, index, op, 'field_not_found' ); return; }
					if ( LIMITS.properties.indexOf( op.property ) !== -1 ) { failure( report, index, op, 'edition_property' ); return; }
					if ( ! pd || ! pd.storage_key || ! propertyApplies( pd, pf ) ) { failure( report, index, op, 'property_not_available' ); return; }
					if ( pd.value_type === 'efb_color' ? ! applyEfbColor( pf, pd, op.value ) : ! pd.storage_key ) { failure( report, index, op, 'invalid_colour_or_storage' ); return; }
					if ( pd.value_type !== 'efb_color' ) {
						var stored = catalogValue( pd, op.value, false );
						pf[ pd.storage_key ] = stored;
						if ( pd.storage_key === 'maxSelect' ) { caps.push( pf.id_ ); }
						// Some settings live under two keys that EFB keeps identical
						// (a file field's category is both `file` and `value`); its own
						// panel writes both, so leaving one behind desyncs the field.
						if ( pd.mirror_keys && pd.mirror_keys.length ) {
							for ( var m = 0; m < pd.mirror_keys.length; m++ ) { pf[ pd.mirror_keys[ m ] ] = stored; }
						}
					}
					report.applied.push( t( 'fieldSettingSet', 'Updated %1$s for “%2$s”', [ propertyLabel( op.property ), op.target ] ) ); report.changed = true;
				}
				else if ( op.op === 'set_form_property' ) {
					var fd = FORM_PROPERTIES[ op.property ];
					if ( LIMITS.properties.indexOf( op.property ) !== -1 ) { failure( report, index, op, 'edition_property' ); return; }
					if ( ! fd || ! fd.storage_path || ! valj_efb[ 0 ] ) { failure( report, index, op, 'form_property_not_available' ); return; }
					// The server already validated the value. Check enums again so a stale or
					// tampered response never stores a style EFB would quietly draw as classic.
					if ( fd.value_type === 'enum' && ! enumAllows( fd, op.value ) ) { failure( report, index, op, 'invalid_form_property_value' ); return; }
					if ( fd.value_type === 'efb_color' ? ! applyEfbColor( valj_efb[ 0 ], fd, op.value ) : ! fd.storage_path ) { failure( report, index, op, 'invalid_colour_or_storage' ); return; }
					if ( fd.value_type !== 'efb_color' ) { setPath( valj_efb[ 0 ], fd.storage_path, catalogValue( fd, op.value, true ) ); }
					if ( STEP_STYLE_PROPERTIES.indexOf( op.property ) !== -1 ) { report.stepStyles = true; }
					report.applied.push( formPropertyApplied( op.property, catalogValue( fd, op.value, true ) ) ); report.changed = true;
				}
				else if ( op.op === 'add_step' ) { var newStep = addStepItem( op, report, index ); if ( newStep && op.step_ref ) { stepRefs[ op.step_ref ] = newStep; } }
				else if ( op.op === 'add_field' ) {
					// Other operations may stand between the fields of a split, so the place is kept until the next replacement.
					var added = addFieldItems( op, report, index, op.step_ref ? stepRefs[ op.step_ref ] : '', replacing );
					if ( added || op.replaces ) { replacing = added; }
				}
				else if ( op.op === 'remove_field' ) { var rf = findField( op.target ); if ( ! rf ) { failure( report, index, op, 'field_not_found' ); return; } removeField( rf, report, op.target ); }
				else if ( op.op === 'add_option' ) {
					var af = findField( op.target ); if ( ! af ) { failure( report, index, op, 'field_not_found' ); return; }
					if ( ! isChoiceField( af ) ) { failure( report, index, op, 'target_is_not_a_choice_field' ); return; }
					var oid = ( af.id_ + '_o' + ( maxAmount() + 1 ) ).replace( /[^a-z0-9_]/gi, '' );
					var opt = { id_: oid, dataId: oid + '-id', parent: af.id_, type: 'option', value: op.value, id_op: oid, step: af.step || '1', amount: String( maxAmount() + 1 ) };
					var optionsBefore = optionsOf( af ).length;
					var lastIdx = valj_efb.length - 1;
					for ( var i = valj_efb.length - 1; i >= 0; i-- ) { if ( valj_efb[ i ].parent === af.id_ || valj_efb[ i ] === af ) { lastIdx = i; break; } }
					valj_efb.splice( lastIdx + 1, 0, opt ); keepSelectionCap( af, optionsBefore, caps ); report.applied.push( t( 'optionAdded', 'Added the option “%1$s” to “%2$s”', [ op.value, op.target ] ) ); report.changed = true;
				}
				else if ( op.op === 'remove_option' ) {
					var of = findField( op.target ); if ( ! of ) { failure( report, index, op, 'field_not_found' ); return; }
					var options = optionsOf( of );
					var gone = options.filter( function ( it ) { return efbText( it.value ).trim().toLowerCase() === String( op.value ).toLowerCase(); } );
					if ( ! gone.length ) { failure( report, index, op, 'option_not_found' ); return; }
					valj_efb = valj_efb.filter( function ( it ) { return gone.indexOf( it ) === -1; } ); window.valj_efb = valj_efb; keepSelectionCap( of, options.length, caps );
					report.applied.push( t( 'optionRemoved', 'Removed the option “%1$s” from “%2$s”', [ op.value, op.target ] ) ); report.changed = true;
				}
				else { failure( report, index, op, 'unsupported_operation' ); }
			} catch ( e ) { failure( report, index, op || {}, 'exception:' + String( e && e.message ? e.message : 'unknown' ).slice( 0, 120 ) ); }
		} );
		if ( report.changed ) { window.valj_efb = valj_efb; }
		return report;
	}
	function refreshDropzone() {
		try {
			sessionStorage.setItem( 'valj_efb', JSON.stringify( valj_efb ) );
			if ( typeof editFormEfb === 'function' ) { editFormEfb(); return { ok: true }; }
			return { ok: false, reason: 'efb_renderer_not_available' };
		} catch ( e ) { return { ok: false, reason: String( e && e.message ? e.message : 'refresh_failed' ).slice( 0, 160 ) }; }
	}

	/* ---------- response renderers ---------- */
	function renderMessage( data ) {
		var bubble = el( 'div', {} );
		bubble.appendChild( el( 'div', { dir: 'auto', text: data.reply || '' } ) );
		( data.errors || [] ).forEach( function ( error ) { bubble.appendChild( el( 'div', { class: 'wsaisa-efb-inline-note', text: error } ) ); } );
		addAi( bubble );
		history.push( { role: 'assistant', text: data.reply || '' } );
	}
	function renderPreview( data ) {
		var box = el( 'div', {} );
		if ( data.reply ) { box.appendChild( el( 'div', { dir: 'auto', text: data.reply } ) ); }
		var p = data.preview;
		var card = el( 'div', { class: 'wsaisa-efb-card' } );
		card.appendChild( el( 'h3', { dir: 'auto', text: p.title } ) );
		card.appendChild( el( 'div', { class: 'wsaisa-efb-meta' }, [
			el( 'span', { class: 'wsaisa-efb-pill', text: p.connector } ),
			el( 'span', { class: 'wsaisa-efb-pill wsaisa-efb-pill--muted', text: t( 'fieldsCount', '%s fields', p.field_count ) } )
		] ) );
		var table = el( 'table', { class: 'wsaisa-efb-fields' } );
		table.appendChild( el( 'thead', {}, [ el( 'tr', {}, [ el( 'th', { text: t( 'label', 'Label' ) } ), el( 'th', { text: t( 'type', 'Type' ) } ), el( 'th', { text: t( 'requiredShort', 'Req.' ) } ), el( 'th', { text: t( 'widthShort', 'W' ) } ) ] ) ] ) );
		var tb = el( 'tbody' );
		p.fields.forEach( function ( f ) {
			tb.appendChild( el( 'tr', {}, [ el( 'td', {}, [ el( 'bdi', { text: f.label } ) ] ), el( 'td', {}, [ el( 'code', { text: f.type } ) ] ), el( 'td', { text: f.required ? '✓' : '' } ), el( 'td', { text: ( WIDTH[ f.width ] || '100' ) + '%' } ) ] ) );
		} );
		table.appendChild( tb );
		card.appendChild( table );
		var approve = el( 'button', { type: 'button', class: 'wsaisa-efb-btn wsaisa-efb-btn--primary', text: t( 'approveCreate', 'Approve & create' ) } );
		var discard = el( 'button', { type: 'button', class: 'wsaisa-efb-btn wsaisa-efb-btn--ghost', text: t( 'discard', 'Discard' ) } );
		var note = el( 'span', { class: 'wsaisa-efb-inline-note' } );
		approve.addEventListener( 'click', function () {
			approve.disabled = true; note.textContent = t( 'creating', 'Creating…' );
			api( 'efb/create', { action_id: data.action_id } ).then( function ( res ) {
				if ( ! res.data.ok ) { note.textContent = res.data.message || t( 'createFailed', 'The form could not be created. Please try again.' ); approve.disabled = false; return; }
				var warnings = res.data.result && res.data.result.warnings ? res.data.result.warnings : [];
				note.textContent = [ t( 'createdOpening', 'Created! Opening the editor…' ) ].concat( warnings ).join( ' ' );
				if ( res.data.result && res.data.result.edit_url ) { setTimeout( function () { window.location.href = res.data.result.edit_url; }, warnings.length ? 6000 : 600 ); }
			} ).catch( function () { note.textContent = t( 'networkError', 'Network error. Please try again.' ); approve.disabled = false; } );
		} );
		discard.addEventListener( 'click', function () { card.remove(); } );
		card.appendChild( el( 'div', { class: 'wsaisa-efb-actions' }, [ approve, discard, note ] ) );
		if ( data.errors && data.errors.length ) {
			card.appendChild( el( 'div', { class: 'wsaisa-efb-inline-note', text: data.errors.join( ' ' ) } ) );
		}
		box.appendChild( card );
		addAi( box, true );
		history.push( { role: 'assistant', text: 'Proposed a form: ' + p.title } );
	}
	function renderOps( data, traceId ) {
		if ( ! hasLiveForm() ) {
			clientLog( traceId, 'apply_unavailable', 'Browser did not expose a live EFB form.', { operation_count: ( data.operations || [] ).length, failed: [ { reason: 'live_form_not_available' } ] } );
			addAi( t( 'openFormFirst', 'Open a form in the editor first (create one here, or open Easy Form Builder → Forms and edit a form), then ask me to change it.' ) );
			history.push( { role: 'assistant', text: 'Asked user to open a form first.' } );
			return;
		}
		var report = applyOps( data.operations || [] );
		var box = el( 'div', {} );
		box.appendChild( el( 'div', { dir: 'auto', text: data.reply || t( 'done', 'Done.' ) } ) );
		// Server-side notes (e.g. a batch truncated at the op limit) must show here
		// too, otherwise a partly-applied change still reads as a clean success.
		( data.errors || [] ).forEach( function ( error ) { box.appendChild( note( error, 'server' ) ); } );
		if ( ! report.applied.length ) {
			var code = report.failed.length ? reasonCode( report.failed[ 0 ] ) : 'no_operation';
			var reason = report.failed.length ? report.failed[ 0 ].reason : 'no_operation';
			box.appendChild( note( t( 'noChangeApplied', 'No change was applied: %s.', reasonText( code ) ), 'no-change', code ) );
			clientLog( traceId, 'apply_failed', 'No requested operation was applied.', { operation_count: ( data.operations || [] ).length, failed: report.failed } );
			addAi( box ); history.push( { role: 'assistant', text: 'No operation applied: ' + reason } ); return;
		}
		var refreshed = refreshDropzone();
		updateSelection();
		if ( report.stepStyles ) { syncStepStyleControls(); }
		if ( ! refreshed.ok ) { report.failed.push( { operation: 'render', reason: refreshed.reason || 'renderer_refresh_failed' } ); }
		clientLog( traceId, refreshed.ok ? 'apply_completed' : 'apply_render_failed', refreshed.ok ? 'Operations applied in the live EFB canvas.' : 'Operations changed the structure but the EFB renderer failed.', { operation_count: ( data.operations || [] ).length, applied: report.applied, failed: report.failed, renderer: refreshed } );
		var ul = el( 'div', {} );
		report.applied.forEach( function ( a ) { ul.appendChild( note( '✓ ' + a, 'applied' ) ); } );
		report.failed.forEach( function ( f ) { var failedCode = reasonCode( f ); ul.appendChild( note( t( 'notApplied', 'Not applied: %s', reasonText( failedCode ) ), 'failed', failedCode ) ); } );
		valj_efb.forEach( function ( it ) {
			if ( it && it.type === 'step' && ! stepHasField( stepOf( it ), [] ) ) { ul.appendChild( note( t( 'stepEmpty', 'The step “%s” has no field now. Easy Form Builder does not save a form with an empty step: add a field to it or delete the step.', String( it.name || it.id_ ) ), 'empty-step' ) ); }
		} );
		box.appendChild( ul );
		if ( ! refreshed.ok ) { box.appendChild( note( t( 'canvasRefreshFail', 'The Easy Form Builder canvas could not redraw, so the editor reloads now. Check the form before you save it; trace %s is in WhiteStudio AI Site Assistant → Activity Log.', traceId ), 'render-failed' ) ); }
		else { box.appendChild( note( t( 'appliedSaveNote', 'Applied to the canvas. Review it, then click Save at the top of the Easy Form Builder editor to keep the changes.' ), 'save-ownership' ) ); }
		addAi( box );
		history.push( { role: 'assistant', text: 'Applied: ' + report.applied.join( '; ' ) } );
		if ( ! refreshed.ok ) { setTimeout( function () { window.location.reload(); }, 800 ); }
	}
	function renderHelp( data ) {
		var box = el( 'div', {} );
		if ( data.reply ) { box.appendChild( el( 'div', { dir: 'auto', text: data.reply } ) ); }
		if ( data.suggestions && data.suggestions.length ) {
			box.appendChild( chips( data.suggestions, 'suggestion' ) );
			addAi( box ); history.push( { role: 'assistant', text: data.reply || 'Suggested topics.' } ); return;
		}
		var card = el( 'div', { class: 'wsaisa-efb-card' } );
		if ( data.title ) { card.appendChild( el( 'h3', { dir: 'auto', text: data.title } ) ); }
		( data.answer || '' ).split( '\n\n' ).forEach( function ( para ) { if ( para.trim() ) { card.appendChild( el( 'p', { dir: 'auto', text: para.trim() } ) ); } } );
		box.appendChild( card );
		addAi( box, true );
		history.push( { role: 'assistant', text: ( data.title || 'How-to' ) + ' answered.' } );
	}
	function renderResponse( data, traceId ) {
		if ( data.reply ) { speakReply( data.reply ); }
		if ( data.type === 'preview' ) { return renderPreview( data ); }
		if ( data.type === 'ops' ) { return renderOps( data, traceId ); }
		if ( data.type === 'help' ) { return renderHelp( data ); }
		return renderMessage( data );
	}

	/* ---------- send ---------- */
	// A message without an answer goes back into the composer, unless the admin already
	// typed the next one, and does not count as part of the conversation.
	function restoreMessage( text, prior ) {
		history = prior;
		var input = $( 'wsaisa-efb-input' );
		if ( input && ! input.value.trim() ) { input.value = text; autoGrow(); }
	}
	function submit( text ) {
		text = ( text || '' ).trim();
		if ( ! text || busy ) { return; }
		addUser( text );
		lastIntroFieldId = '';
		var prior = history.slice();
		history.push( { role: 'user', text: text } );
		var input = $( 'wsaisa-efb-input' );
		input.value = ''; autoGrow();
		busy = true; $( 'wsaisa-efb-send' ).disabled = true;
		addTyping();
		var turn = ++chatTurn;
		var traceId = makeTraceId();
		var fields = liveFields();
		var steps = liveSteps();
		var selected = selectedLiveField();
		var selectedId = selected ? String( selected.id_ ) : '';
		clientLog( traceId, 'chat_submitted', 'Chat request sent from the EFB editor.', { message: Array.from( text ).slice( 0, 200 ).join( '' ), has_form: hasLiveForm(), field_count: fields.length, step_count: steps.length, selected_field: selectedId, field_ids: fields.map( function ( field ) { return field.id; } ) } );
		api( 'efb/chat', { trace_id: traceId, message: text, history: prior, has_form: hasLiveForm(), fields: fields, steps: steps, selected_field: selectedId } )
			.then( function ( res ) {
				if ( turn !== chatTurn ) { return; }
				removeTyping(); busy = false; $( 'wsaisa-efb-send' ).disabled = false;
				var data = res.data && typeof res.data === 'object' ? res.data : {};
				// A WordPress error (an expired session, for example) carries neither `ok` nor a reply.
				if ( res.status < 200 || res.status > 299 || data.ok !== true ) {
					data.ok = false;
					data.type = 'message';
					data.reply = data.reply || data.message || t( 'requestFailed', 'The request could not be completed.' );
				}
				var context = { status: res.status, response_type: data.type || 'message', code: data.code || '', operation_count: Array.isArray( data.operations ) ? data.operations.length : 0 };
				clientLog( traceId, data.ok === false ? 'chat_response_error' : 'chat_response', data.ok === false ? ( data.message || 'Chat endpoint returned an error.' ) : 'Chat response received.', context );
				renderResponse( data, traceId );
				if ( data.ok === false ) { restoreMessage( text, prior ); }
			} )
			.catch( function ( error ) { if ( turn !== chatTurn ) { return; } removeTyping(); busy = false; $( 'wsaisa-efb-send' ).disabled = false; restoreMessage( text, prior ); clientLog( traceId, 'chat_network_error', 'The browser could not reach the chat endpoint.', { failed: [ { reason: String( error && error.message ? error.message : 'network_error' ).slice( 0, 160 ) } ] } ); addAi( t( 'networkError', 'Network error. Please try again.' ) ); } );
	}

	/* Voice never sends a command by itself: the transcript is placed in the composer for review. */
	function voiceStatus( message ) { var status = $( 'wsaisa-efb-voice-status' ); if ( status ) { status.textContent = message; status.classList.toggle( 'is-visible', !! message ); } }
	function setVoiceButton( recording ) { [ $( 'wsaisa-efb-voice' ), $( 'wsaisa-efb-live-voice' ) ].forEach( function ( button ) { if ( button ) { button.classList.toggle( 'is-recording', recording ); button.setAttribute( 'aria-pressed', recording ? 'true' : 'false' ); } } ); }
	// Audio goes only to the AI provider configured in this plugin (via /efb/voice/transcribe);
	// the browser's own speech service is never used.
	function stopVoice() { if ( recorder && recorder.state !== 'inactive' ) { recorder.stop(); } }
	function startVoice() {
		if ( busy ) { return; }
		if ( recorder && recorder.state === 'recording' ) { stopVoice(); return; }
		if ( ! navigator.mediaDevices || ! navigator.mediaDevices.getUserMedia || ! window.MediaRecorder ) { addAi( t( 'voiceUnsupported', 'Voice recording is not supported by this browser. Please type your message.' ) ); return; }
		navigator.mediaDevices.getUserMedia( { audio: true } ).then( function ( stream ) {
			voiceInputPrefix = $( 'wsaisa-efb-input' ).value.trim(); if ( voiceInputPrefix ) { voiceInputPrefix += ' '; }
			recorderStream = stream; recorderChunks = []; recorderStartedAt = Date.now(); recorder = new MediaRecorder( stream );
			recorder.ondataavailable = function ( event ) { if ( event.data && event.data.size ) { recorderChunks.push( event.data ); } };
			recorder.onstop = function () {
				if ( recorderTimer ) { clearTimeout( recorderTimer ); recorderTimer = null; }
				if ( recorderStream ) { recorderStream.getTracks().forEach( function ( track ) { track.stop(); } ); recorderStream = null; }
				setVoiceButton( false );
				var duration = Date.now() - recorderStartedAt;
				var blob = new Blob( recorderChunks, { type: recorder.mimeType || 'audio/webm' } );
				if ( ! blob.size ) { voiceStatus( t( 'noAudio', 'No audio was captured.' ) ); return; }
				if ( blob.size > 5000000 ) { voiceStatus( '' ); addAi( t( 'audioLarge', 'That recording is too large. Please record a shorter message.' ) ); return; }
				voiceStatus( t( 'transcribing', 'Transcribing…' ) );
				uploadAudio( blob, duration ).then( function ( result ) {
					if ( ! result.ok ) { voiceStatus( '' ); addAi( result.message || t( 'transcriptionFail', 'Voice transcription failed. Please try again.' ) ); return; }
					var input = $( 'wsaisa-efb-input' ); input.value = voiceInputPrefix + String( result.transcript || '' ).trim(); autoGrow(); input.focus(); voiceStatus( t( 'transcriptReady', 'Transcript ready. Review it, then send.' ) );
				} ).catch( function () { voiceStatus( '' ); addAi( t( 'transcriptionFail', 'Voice transcription failed. Please try again.' ) ); } );
			};
			recorder.start(); setVoiceButton( true ); voiceStatus( t( 'recording', 'Recording — the transcript appears in the message box when you stop. Stops after 45 seconds.' ) ); recorderTimer = setTimeout( stopVoice, 45000 );
		} ).catch( function () { var message = t( 'micDenied', 'Microphone permission was denied. You can type your message instead.' ); voiceStatus( message ); addAi( message ); } );
	}

	function greet() {
		if ( greeted ) { return; }
		greeted = true;
		var intro = selectedField
			? t( 'fieldIntro', 'You selected “%s”. Tell me what to change — make it required, rename it, or add help text.', selectedField.label )
			: ( hasLiveForm() ? t( 'formIntro', 'Hi! I can change this form, design a new one, or explain how to do something in Easy Form Builder.' ) : t( 'newFormIntro', 'Hi! Tell me what form you need and I will design a complete one, or ask me an Easy Form Builder question.' ) );
		var box = el( 'div', {} );
		box.appendChild( el( 'div', { 'data-sp-efb-intro': selectedField ? 'field' : ( hasLiveForm() ? 'form' : 'new-form' ), text: intro } ) );
		lastIntroFieldId = selectedField ? selectedField.id : '';
		var starters = hasLiveForm()
			? [ t( 'makeRequired', 'Make Email required' ), t( 'renameForm', 'Rename the form to Contact us' ), t( 'addOptionsHelp', 'How do I add options to a dropdown?' ) ]
			: [ t( 'buildContact', 'Build a contact form' ), t( 'buildBooking', 'A booking form for a dental clinic' ), t( 'buildJob', 'Job application form' ), t( 'notificationHelp', 'How do I turn on email notifications?' ) ];
		box.appendChild( chips( starters, 'starter' ) );
		addAi( box );
	}

	/* ---------- window controls ---------- */
	function open( focusInput ) { var c = $( 'wsaisa-efb-chat' ); if ( ! c ) { return; } c.hidden = false; c.setAttribute( 'aria-hidden', 'false' ); $( 'wsaisa-efb-launch' ).setAttribute( 'aria-expanded', 'true' ); updateSelection(); greet(); if ( focusInput !== false ) { setTimeout( function () { $( 'wsaisa-efb-input' ).focus(); }, 50 ); } }
	function close() { var c = $( 'wsaisa-efb-chat' ); if ( ! c || c.hidden ) { return; } if ( recorder && recorder.state === 'recording' ) { stopVoice(); } c.hidden = true; c.setAttribute( 'aria-hidden', 'true' ); var launch = $( 'wsaisa-efb-launch' ); launch.setAttribute( 'aria-expanded', 'false' ); launch.focus(); }
	function toggle() { var c = $( 'wsaisa-efb-chat' ); if ( c && c.hidden ) { open(); } else { close(); } }
	// New chat also drops the voice status line: a microphone error from the previous
	// conversation is stale once the transcript is gone.
	function reset() { chatTurn++; busy = false; $( 'wsaisa-efb-send' ).disabled = false; history = []; greeted = false; messages().textContent = ''; voiceStatus( '' ); greet(); }

	function autoGrow() { var t = $( 'wsaisa-efb-input' ); if ( ! t ) { return; } t.style.height = 'auto'; t.style.height = Math.min( t.scrollHeight, 140 ) + 'px'; }

	function init() {
		var launch = $( 'wsaisa-efb-launch' ); if ( launch ) { launch.addEventListener( 'click', toggle ); }
		var min = $( 'wsaisa-efb-min' ); if ( min ) { min.addEventListener( 'click', close ); }
		var rst = $( 'wsaisa-efb-reset' ); if ( rst ) { rst.addEventListener( 'click', reset ); }
		var form = $( 'wsaisa-efb-form' ); if ( form ) { form.addEventListener( 'submit', function ( e ) { e.preventDefault(); submit( $( 'wsaisa-efb-input' ).value ); } ); }
		var voice = $( 'wsaisa-efb-voice' ); if ( voice ) { voice.addEventListener( 'click', startVoice ); }
		var liveVoice = $( 'wsaisa-efb-live-voice' ); if ( liveVoice ) { liveVoice.addEventListener( 'click', startVoice ); }
		var clear = $( 'wsaisa-efb-selection-clear' ); if ( clear ) { clear.addEventListener( 'click', clearSelection ); }
		var input = $( 'wsaisa-efb-input' );
		if ( input ) {
			input.addEventListener( 'input', autoGrow );
			input.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' && ! e.shiftKey ) { e.preventDefault(); submit( input.value ); } } );
		}
		document.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Escape' ) { close(); } } );
		document.addEventListener( 'click', function ( e ) { selectFieldFromTarget( e.target ); } );
		updateSelection();
	}
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', init ); } else { init(); }
} )();
