/**
 * DokimiAI SNS for WooCommerce — admin page.
 *
 * Enables the Connect button only after the consent box is ticked, and reloads
 * the page when the administrator returns from the connect tab. Plain
 * JavaScript, no dependencies; nothing is sent from this script.
 */
( function () {
	'use strict';

	var form = document.getElementById( 'dokimiai-sns-connect-form' );
	if ( ! form ) {
		return;
	}
	var consent = document.getElementById( 'dokimiai-sns-consent' );
	var button = document.getElementById( 'dokimiai-sns-connect' );
	var pending = document.getElementById( 'dokimiai-sns-pending' );

	function sync() {
		button.disabled = ! consent.checked;
	}

	consent.addEventListener( 'change', sync );
	sync();

	form.addEventListener( 'submit', function () {
		pending.hidden = false;
		window.addEventListener(
			'focus',
			function () {
				window.location.reload();
			},
			{ once: true }
		);
	} );
} )();
