/* WhiteStudio AI Site Assistant — asks for one box of a required checkbox group before the form is sent; HTML can only require a single box. */
( function () {
	'use strict';

	function check( group ) {
		var boxes = group.querySelectorAll( 'input[type="checkbox"]' );
		if ( boxes.length ) {
			boxes[ 0 ].setCustomValidity( group.querySelector( 'input:checked' ) ? '' : group.getAttribute( 'data-wsaisa-required' ) );
		}
	}

	// The Enter key also clicks the submit button, so this always runs right before the browser validates.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.wsaisa-form__submit' );
		if ( button && button.form ) {
			Array.prototype.forEach.call( button.form.querySelectorAll( '[data-wsaisa-required]' ), check );
		}
	} );
	document.addEventListener( 'change', function ( event ) {
		var group = event.target.closest( '[data-wsaisa-required]' );
		if ( group ) { check( group ); }
	} );
}() );
