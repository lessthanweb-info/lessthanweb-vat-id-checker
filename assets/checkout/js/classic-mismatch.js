( function ( $ ) {
	'use strict';

	let companyDetailsTimer = null;
	let completedValuesKey = '';
	let queuedValuesKey = '';
	let requestedValuesKey = '';

	const normalizeCountry = function ( country ) {
		const normalized = String( country || '' ).toUpperCase();
		return normalized === 'GR' ? 'EL' : normalized;
	};

	const updateMismatchControl = function () {
		const billingCountry = normalizeCountry( $( '#billing_country' ).val() );
		const vatCountry = normalizeCountry( $( '#lessthanweb_vat_country' ).val() );
		const vatNumber = String( $( '#lessthanweb_vat_number' ).val() || '' ).trim();
		const mismatch = vatNumber !== '' && billingCountry !== '' && vatCountry !== '' && billingCountry !== vatCountry;
		const wrapper = $( '#lessthanweb_vat_id_mismatch_confirmed_field' );
		const checkbox = $( '#lessthanweb_vat_id_mismatch_confirmed' );

		wrapper.prop( 'hidden', ! mismatch ).toggle( mismatch );

		if ( ! mismatch ) {
			checkbox.prop( 'checked', false );
		}
	};

	const updateCompanyDetails = function () {
		if ( ! window.lessthanwebVatIdCheckerClassic || ! window.lessthanwebVatIdCheckerClassic.companyDetailsEnabled ) {
			return;
		}

		const numberField = $( '#lessthanweb_vat_number' );
		const countryField = $( '#lessthanweb_vat_country' );
		const fieldForm = numberField.closest( 'form.checkout' );

		if ( ! numberField.length || ! countryField.length || ! fieldForm.length ) {
			return;
		}

		let details = $( '#lessthanweb-vat-id-company-details' );

		if ( ! details.length ) {
			details = $( '<div id="lessthanweb-vat-id-company-details" class="lessthanweb-vat-id-company-details" role="status" aria-live="polite"></div>' );
			numberField.closest( '.form-row' ).after( details );
		}

		let lookupField = fieldForm.find( '[name="lessthanweb_vat_company_lookup"]' );

		if ( ! lookupField.length ) {
			lookupField = $( '<input type="hidden" name="lessthanweb_vat_company_lookup" value="">' );
			fieldForm.append( lookupField );
		}

		const valuesKey = countryField.val() + '\u0000' + numberField.val();

		if ( valuesKey === completedValuesKey || valuesKey === queuedValuesKey ) {
			return;
		}

		if ( ! numberField.val().trim() && ! details.text() ) {
			completedValuesKey = valuesKey;
			return;
		}

		queuedValuesKey = valuesKey;
		details.text( numberField.val().trim() ? window.lessthanwebVatIdCheckerClassic.checking : '' );
		window.clearTimeout( companyDetailsTimer );
		companyDetailsTimer = window.setTimeout( function () {
			requestedValuesKey = countryField.val() + '\u0000' + numberField.val();
			lookupField.val( '1' );
			$( document.body ).trigger( 'update_checkout' );
		}, 600 );
	};

	$( document.body ).on(
		'input change',
		'#billing_country, #lessthanweb_vat_country, #lessthanweb_vat_number',
		updateMismatchControl
	);
	$( document.body ).on( 'input change', '#lessthanweb_vat_country, #lessthanweb_vat_number', updateCompanyDetails );
	$( document.body ).on( 'updated_checkout', updateMismatchControl );
	$( document.body ).on( 'updated_checkout', function () {
		const lookupField = $( 'form.checkout [name="lessthanweb_vat_company_lookup"]' );

		if ( lookupField.length && lookupField.val() === '1' ) {
			lookupField.val( '' );
			completedValuesKey = requestedValuesKey;
			requestedValuesKey = '';
			queuedValuesKey = '';
		}
	} );

	$( updateMismatchControl );
	$( updateCompanyDetails );
} )( jQuery );
