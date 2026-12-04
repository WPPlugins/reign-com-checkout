// A form that opens in a new tab leaves this screen out of date, so reload it once the merchant comes back to this tab.
( function () {
	'use strict';
	var waiting = false;
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( form && form.hasAttribute && form.hasAttribute( 'data-reign-new-tab' ) ) {
			waiting = true;
		}
	} );
	document.addEventListener( 'visibilitychange', function () {
		if ( waiting && 'visible' === document.visibilityState ) {
			waiting = false;
			window.location.reload();
		}
	} );
}() );
