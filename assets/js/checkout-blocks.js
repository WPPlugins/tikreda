/**
 * Registers "Pay with my credits" in the WooCommerce block checkout.
 * Plain JS on purpose: it only uses globals WooCommerce already loads, so no build step.
 */
( function () {
	const registry = window.wc && window.wc.wcBlocksRegistry;
	const wcSettings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! wcSettings ) {
		return;
	}

	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;
	const settings = wcSettings.getSetting( 'tikreda_data', {} );
	const title = decodeEntities( settings.title || 'Pay with my credits' );

	const Content = function () {
		return createElement(
			'div',
			{ className: 'flxc-checkout-description' },
			createElement( 'p', null, decodeEntities( settings.description || '' ) ),
			settings.summary
				? createElement( 'p', null, createElement( 'strong', null, decodeEntities( settings.summary ) ) )
				: null
		);
	};

	registry.registerPaymentMethod( {
		name: 'tikreda',
		label: createElement( 'span', null, title ),
		ariaLabel: title,
		content: createElement( Content ),
		edit: createElement( Content ),
		// The server only lists this method when the cart is fully payable with credits.
		canMakePayment: function () {
			return true;
		},
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
