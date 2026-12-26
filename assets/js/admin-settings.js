( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function findSubmit( form ) {
		return (
			form.querySelector( 'input[type="submit"]' ) ||
			form.querySelector( 'button[type="submit"]' )
		);
	}

	function ensureSubmitPayload( form, submit ) {
		var name = submit.getAttribute( 'name' );
		if ( ! name ) {
			return;
		}

		var hiddens = form.querySelectorAll( 'input[type="hidden"]' );
		for ( var i = 0; i < hiddens.length; i++ ) {
			if ( hiddens[ i ].name === name ) {
				return;
			}
		}

		var hidden = document.createElement( 'input' );
		hidden.type = 'hidden';
		hidden.name = name;
		hidden.value = submit.value || '1';
		form.appendChild( hidden );
	}

	function showSpinner( submit ) {
		var parent = submit.parentNode;
		if ( ! parent ) {
			return;
		}

		var spinner = parent.querySelector( '.spinner.wpxa-save-spinner' );
		if ( ! spinner ) {
			spinner = document.createElement( 'span' );
			spinner.className = 'spinner is-active wpxa-save-spinner';
			spinner.setAttribute( 'aria-hidden', 'true' );
			parent.appendChild( spinner );
		} else {
			spinner.classList.add( 'is-active' );
		}
	}

	function markSaving( submit, label ) {
		submit.setAttribute( 'aria-busy', 'true' );
		if ( submit.tagName === 'INPUT' ) {
			submit.value = label;
		} else {
			submit.textContent = label;
		}
		showSpinner( submit );
	}

	ready( function () {
		var cfg = window.wpxaAdminSettings || {};
		var savingLabel =
			( cfg.i18n && cfg.i18n.saving ) || 'Saving\u2026';
		var forms = document.querySelectorAll( 'form.wpxa-settings-form' );

		for ( var i = 0; i < forms.length; i++ ) {
			( function ( form ) {
				form.addEventListener( 'submit', function () {
					var submit = findSubmit( form );
					if ( ! submit || submit.disabled ) {
						return;
					}

					// Preserve name/value in POST before the control is disabled.
					ensureSubmitPayload( form, submit );
					markSaving( submit, savingLabel );

					window.setTimeout( function () {
						submit.disabled = true;
					}, 0 );
				} );
			} )( forms[ i ] );
		}
	} );
} )();
