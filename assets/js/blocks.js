/**
 * Cryptoinfra — the block checkout's payment method. Plain JS, no build step:
 * it only shows the title and description; the payment itself is the server's
 * process_payment, which redirects the customer to the hosted checkout.
 */
( function () {
	'use strict';
	var wc = window.wc || {};
	var registry = wc.wcBlocksRegistry;
	var element = window.wp && window.wp.element;
	if ( ! registry || ! element || typeof registry.registerPaymentMethod !== 'function' ) {
		return;
	}
	var el = element.createElement;
	var data = wc.wcSettings && typeof wc.wcSettings.getSetting === 'function'
		? wc.wcSettings.getSetting( 'cryptoinfra_data', {} )
		: {};
	var title = data.title || 'Pay with crypto';
	var description = data.description || '';

	function Label( props ) {
		var C = props && props.components && props.components.PaymentMethodLabel;
		return C ? el( C, { text: title } ) : el( 'span', null, title );
	}

	function Content() {
		return description ? el( 'div', { className: 'cryptoinfra-description' }, description ) : null;
	}

	registry.registerPaymentMethod( {
		name: 'cryptoinfra',
		label: el( Label, null ),
		content: el( Content, null ),
		edit: el( Content, null ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: title,
		supports: { features: data.supports || [ 'products' ] }
	} );
} )();
