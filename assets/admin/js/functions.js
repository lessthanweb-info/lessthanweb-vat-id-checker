jQuery( document ).ready( function ( $ ) {
	const admin = $( '.lessthanweb-vat-id-checker-admin' );

	function activate_tab( tab, group ) {
		const tablist = $( tab ).closest( '[role="tablist"]' );
		const panel = admin.find( '#' + $( tab ).attr( 'aria-controls' ) );

		tablist.find( '[role="tab"]' ).attr( 'aria-selected', 'false' ).attr( 'tabindex', '-1' ).removeClass( 'is-active' );
		$( tab ).attr( 'aria-selected', 'true' ).attr( 'tabindex', '0' ).addClass( 'is-active' );

		if ( group === 'primary' ) {
			admin.find( '.lessthanweb-vat-id-checker-top-panel' ).prop( 'hidden', true );
			panel.prop( 'hidden', false );
		} else {
			$( tab ).closest( '.lessthanweb-vat-id-checker-layout' ).find( '.lessthanweb-vat-id-checker-content-panel' ).prop( 'hidden', true );
			panel.prop( 'hidden', false );
		}
	}

	function activate_primary_tab_from_hash() {
		const tab_key = window.location.hash.substring( 1 );
		const tab = admin.find( '.lessthanweb-vat-id-checker-top-tab' ).filter( function () {
			return $( this ).data( 'tab-key' ) === tab_key;
		} ).first();

		if ( tab.length ) {
			activate_tab( tab, 'primary' );
		}
	}

	admin.on( 'click', '.lessthanweb-vat-id-checker-top-tab', function () {
		const tab_key = $( this ).data( 'tab-key' );

		window.history.replaceState( null, null, '#' + tab_key );
		activate_tab( this, 'primary' );
	} );

	admin.on( 'click', '.lessthanweb-vat-id-checker-subtab', function () {
		activate_tab( this, 'secondary' );
	} );

	$( window ).on( 'hashchange', activate_primary_tab_from_hash );
	activate_primary_tab_from_hash();

	admin.on( 'keydown', '[role="tab"]', function ( event ) {
		const tabs = $( this ).closest( '[role="tablist"]' ).find( '[role="tab"]' );
		const current_index = tabs.index( this );
		let next_index = current_index;

		if ( event.key === 'ArrowRight' || event.key === 'ArrowDown' ) {
			next_index = ( current_index + 1 ) % tabs.length;
		} else if ( event.key === 'ArrowLeft' || event.key === 'ArrowUp' ) {
			next_index = ( current_index - 1 + tabs.length ) % tabs.length;
		} else if ( event.key === 'Home' ) {
			next_index = 0;
		} else if ( event.key === 'End' ) {
			next_index = tabs.length - 1;
		} else {
			return;
		}

		event.preventDefault();
		tabs.eq( next_index ).trigger( 'focus' ).trigger( 'click' );
	} );

	function show_recheck_message( container, text, notice_class ) {
		container
			.text( text )
			.removeClass( 'notice-success notice-error notice-warning notice-info' )
			.addClass( notice_class )
			.prop( 'hidden', false );
	}

	$( document ).on( 'click', '.lessthanweb-vat-id-checker-recheck-button', function ( event ) {
		event.preventDefault();

		const button = $( this );

		if ( button.prop( 'disabled' ) ) {
			return;
		}

		const container = button.closest( '.lessthanweb-vat-id-checker-recheck' );
		const spinner = container.find( '.spinner' );
		const message = container.find( '.lessthanweb-vat-id-checker-recheck-message' );
		const fallback_message = button.attr( 'data-error-message' );
		const notice_classes = {
			valid: 'notice-success',
			invalid: 'notice-error',
			unverified: 'notice-warning'
		};

		button.prop( 'disabled', true ).attr( 'aria-busy', 'true' );
		spinner.addClass( 'is-active' );
		message.text( '' ).prop( 'hidden', true ).removeClass( 'notice-success notice-error notice-warning notice-info' );

		$.ajax( {
			url: button.attr( 'data-ajax-url' ),
			method: 'POST',
			dataType: 'json',
			data: {
				action: button.attr( 'data-action' ),
				order_id: button.attr( 'data-order-id' ),
				nonce: button.attr( 'data-nonce' )
			}
		} )
			.done( function ( response ) {
				if ( response && response.success && response.data && typeof response.data.message === 'string' ) {
					const notice_class = notice_classes[ response.data.status ] || 'notice-info';
					show_recheck_message( message, response.data.message, notice_class );
					return;
				}

				const response_message = response && response.data && typeof response.data.message === 'string' ? response.data.message : fallback_message;
				show_recheck_message( message, response_message, 'notice-error' );
			} )
			.fail( function ( xhr ) {
				const response = xhr.responseJSON;
				const response_message = response && response.data && typeof response.data.message === 'string' ? response.data.message : fallback_message;
				show_recheck_message( message, response_message, 'notice-error' );
			} )
			.always( function () {
				button.prop( 'disabled', false ).removeAttr( 'aria-busy' );
				spinner.removeClass( 'is-active' );
			} );
	} );
} );
