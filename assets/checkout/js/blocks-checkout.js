( function () {
	'use strict';

	const integration = window.lessthanwebVatIdCheckerCheckout;

	if ( ! integration ) {
		console.error( '[lessthanweb VAT ID Checker] The Checkout Block integration settings were not loaded.' );
		return;
	}

	if ( ! window.wc || ! window.wc.blocksCheckout || typeof window.wc.blocksCheckout.extensionCartUpdate !== 'function' ) {
		console.error( '[lessthanweb VAT ID Checker] The WooCommerce Blocks cart-update API is unavailable.' );
		return;
	}

	const countryFieldId = 'lessthanweb-vat-id-checker/vat-country';
	const numberFieldId = 'lessthanweb-vat-id-checker/vat-number';
	const mismatchFieldId = 'lessthanweb-vat-id-checker/mismatch-confirmed';
	const strings = integration.strings;
	let debounceTimer = null;
	let requestInProgress = false;
	let latestValues = null;
	let queuedValuesKey = null;
	let completedValuesKey = null;
	let failedValuesKey = null;
	let statusElement = null;
	let companyDetailsElement = null;
	let previousMismatchKey = '';

	const findField = function ( fieldId, preferBilling ) {
		const normalizedId = fieldId.replace( '/', '-' );

		const fields = Array.from( document.querySelectorAll( 'input, select' ) ).filter( function ( field ) {
			return ( field.id || '' ).includes( fieldId ) ||
				( field.name || '' ).includes( fieldId ) ||
				( field.id || '' ).includes( normalizedId ) ||
				( field.name || '' ).includes( normalizedId );
		} );

		if ( preferBilling ) {
			const billingField = fields.find( function ( field ) {
				return /(^|[-_/])billing([-_/]|$)/i.test( ( field.id || '' ) + ' ' + ( field.name || '' ) ) ||
					( field.closest( '[data-address-type="billing"]' ) !== null );
			} );

			if ( billingField ) {
				return billingField;
			}
		}

		return fields[ 0 ] || null;
	};

	const getValues = function () {
		const countryField = findField( countryFieldId, true );
		const numberField = findField( numberFieldId, true );
		const mismatchField = findField( mismatchFieldId );
		const billingCountryField = document.querySelector( '#billing-country, #billing_country' );

		return {
			country: countryField ? countryField.value : '',
			number: numberField ? numberField.value : '',
			billingCountry: billingCountryField ? billingCountryField.value : '',
			mismatchConfirmed: mismatchField ? mismatchField.checked : false,
			numberField: numberField,
			mismatchField: mismatchField,
		};
	};

	const normalizeCountry = function ( country ) {
		const normalized = String( country || '' ).toUpperCase();
		return normalized === 'GR' ? 'EL' : normalized;
	};

	const getValuesKey = function ( values ) {
		return [ values.country, values.number, values.billingCountry, values.mismatchConfirmed ? '1' : '0' ].join( '\u0000' );
	};

	const syncMismatchControl = function ( values ) {
		const billingCountry = normalizeCountry( values.billingCountry );
		const vatCountry = normalizeCountry( values.country );
		const mismatch = values.number.trim() !== '' && billingCountry !== '' && vatCountry !== '' && billingCountry !== vatCountry;
		const wrapper = values.mismatchField ? values.mismatchField.closest( '.wc-block-components-checkbox' ) || values.mismatchField.parentElement : null;
		const mismatchKey = mismatch ? billingCountry + '|' + vatCountry + '|' + values.number.trim() : '';

		if ( mismatch && mismatchKey !== previousMismatchKey && values.mismatchField && values.mismatchField.checked ) {
			values.mismatchField.checked = false;
		}

		previousMismatchKey = mismatchKey;

		if ( wrapper ) {
			wrapper.hidden = ! mismatch;
			wrapper.style.display = mismatch ? '' : 'none';
		}
	};

	const getStatusElement = function ( numberField ) {
		if ( statusElement && document.body.contains( statusElement ) ) {
			return statusElement;
		}

		if ( ! numberField || ! numberField.parentElement ) {
			return null;
		}

		statusElement = document.createElement( 'p' );
		statusElement.className = 'lessthanweb-vat-id-checker-checkout-status';
		statusElement.setAttribute( 'role', 'status' );
		statusElement.setAttribute( 'aria-live', 'polite' );
		numberField.parentElement.appendChild( statusElement );

		return statusElement;
	};

	const showStatus = function ( text, numberField ) {
		const target = getStatusElement( numberField );

		if ( target ) {
			target.textContent = text;
		}
	};

	const showCompanyDetails = function ( name, address, numberField ) {
		if ( ! integration.companyDetailsEnabled || ! numberField || ! numberField.parentElement ) {
			return;
		}

		if ( ! companyDetailsElement || ! document.body.contains( companyDetailsElement ) ) {
			companyDetailsElement = document.createElement( 'p' );
			companyDetailsElement.className = 'lessthanweb-vat-id-checker-company-details';
			companyDetailsElement.setAttribute( 'role', 'status' );
			companyDetailsElement.setAttribute( 'aria-live', 'polite' );
			numberField.parentElement.appendChild( companyDetailsElement );
		}

		companyDetailsElement.textContent = [ name, address ].filter( function ( value ) {
			return typeof value === 'string' && value.trim() !== '';
		} ).join( ' - ' );
	};

	const getUpdateStatusMessage = function ( response ) {
		const extensionData = response && response.extensions ? response.extensions[ integration.namespace ] : null;

		if ( ! extensionData || typeof extensionData !== 'object' ) {
			return integration.detailedMessages
				? strings.updated
				: strings.updatedConcise;
		}

		if ( extensionData.status === 'valid' ) {
			if ( ! integration.detailedMessages ) {
				return strings.verified;
			}

			if ( ! extensionData.exemption_eligible ) {
				return strings.verifiedNotExempt;
			}

			if ( extensionData.tax_remains === true ) {
				return strings.verifiedTaxRemains;
			}

			return extensionData.tax_remains === false ? strings.verifiedNoTax : strings.verifiedTaxUnknown;
		}

		if ( extensionData.status === 'invalid' ) {
			return integration.detailedMessages
				? strings.invalid
				: strings.invalidConcise;
		}

		if ( extensionData.status === 'unverified' ) {
			if ( ! integration.detailedMessages ) {
				return strings.unverifiedConcise;
			}

			if ( ! extensionData.exemption_eligible ) {
				return strings.unverifiedTaxed;
			}

			if ( extensionData.tax_remains === true ) {
				return strings.unverifiedTaxRemains;
			}

			return extensionData.tax_remains === false ? strings.unverifiedNoTax : strings.unverifiedTaxUnknown;
		}

		if ( extensionData.status === 'invalid_input' ) {
			return integration.detailedMessages
				? strings.invalidInput
				: strings.invalidInputConcise;
		}

		return integration.detailedMessages
			? strings.updated
			: strings.updatedConcise;
	};

	const updateCart = function () {
		if ( requestInProgress || ! latestValues ) {
			return;
		}

		const values = latestValues;
		const valuesKey = getValuesKey( values );
		latestValues = null;
		requestInProgress = true;
		showStatus( values.number ? strings.checking : strings.updating, values.numberField );
		showCompanyDetails( null, null, values.numberField );

		window.wc.blocksCheckout.extensionCartUpdate( {
			namespace: integration.namespace,
			data: {
				vat_country: values.country,
				vat_number: values.number,
				billing_country: values.billingCountry,
				mismatch_confirmed: values.mismatchConfirmed,
			},
		} ).then( function ( response ) {
			completedValuesKey = valuesKey;
			failedValuesKey = null;
			queuedValuesKey = latestValues ? getValuesKey( latestValues ) : null;
			const extensionData = response && response.extensions ? response.extensions[ integration.namespace ] : null;
			showStatus( values.number ? getUpdateStatusMessage( response ) : '', values.numberField );
			showCompanyDetails(
				extensionData ? extensionData.company_name : null,
				extensionData ? extensionData.company_address : null,
				values.numberField
			);
		} ).catch( function () {
			failedValuesKey = valuesKey;
			queuedValuesKey = latestValues ? getValuesKey( latestValues ) : null;
			showStatus( strings.updateFailed, values.numberField );
		} ).finally( function () {
			requestInProgress = false;

			if ( latestValues ) {
				updateCart();
			}
		} );
	};

	const scheduleUpdate = function ( forceRetry ) {
		const values = getValues();

		if ( ! values.numberField ) {
			return;
		}

		syncMismatchControl( values );

		if ( values.mismatchField ) {
			values.mismatchConfirmed = values.mismatchField.checked;
		}

		const valuesKey = getValuesKey( values );

		if ( valuesKey === completedValuesKey || valuesKey === queuedValuesKey || ( valuesKey === failedValuesKey && ! forceRetry ) ) {
			return;
		}

		queuedValuesKey = valuesKey;
		latestValues = values;
		showCompanyDetails( null, null, values.numberField );
		window.clearTimeout( debounceTimer );
		debounceTimer = window.setTimeout( updateCart, values.number ? 900 : 0 );
	};

	document.addEventListener( 'input', function ( event ) {
		if ( event.target instanceof HTMLInputElement && ( event.target === findField( numberFieldId ) ) ) {
			scheduleUpdate( true );
		}
	} );

	document.addEventListener( 'change', function ( event ) {
		if ( event.target === findField( countryFieldId ) || event.target === findField( numberFieldId ) || event.target === findField( mismatchFieldId ) || event.target === document.querySelector( '#billing-country, #billing_country' ) ) {
			scheduleUpdate( true );
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		if ( ! event.target || typeof event.target.closest !== 'function' ) {
			return;
		}

		const placeOrderButton = event.target.closest( '.wc-block-components-checkout-place-order-button' );

		if ( ! placeOrderButton ) {
			return;
		}

		const currentValues = getValues();
		const currentValuesKey = getValuesKey( currentValues );

		if ( requestInProgress || latestValues || failedValuesKey === currentValuesKey ) {
			event.preventDefault();
			event.stopPropagation();
			scheduleUpdate( true );
		}
	}, true );

	const observer = new MutationObserver( scheduleUpdate );
	observer.observe( document.body, { childList: true, subtree: true } );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', scheduleUpdate, { once: true } );
	} else {
		scheduleUpdate();
	}
} )();
