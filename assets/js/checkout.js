/**
 * FluentCart keeps "Place order" disabled until the selected method's script enables it.
 * Cryptonly needs no form: the server answers with a redirect to the hosted payment page.
 */
( function () {
	window.addEventListener( 'fluent_cart_load_payments_cryptonly', function ( event ) {
		var loader = event.detail && event.detail.paymentLoader;
		var vars = window.fluentcart_checkout_vars || {};
		var button = vars.submit_button || {};

		window.dispatchEvent(
			new CustomEvent( 'fluent_cart_payment_method_loading_success', {
				detail: { payment_method: 'cryptonly' },
			} )
		);

		if ( loader && typeof loader.enableCheckoutButton === 'function' ) {
			loader.enableCheckoutButton( button.text );
		}
	} );
} )();
