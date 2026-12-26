/**
 * X Articles settings admin: submit loading state.
 *
 * Disables the primary submit control after the browser has collected the
 * form payload (setTimeout 0) so name/value fields such as submit=… remain in
 * the POST body. Shows a native WordPress spinner beside the button.
 */
( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function cfgI18n() {
		var cfg = window.wpxaAdminSettings || {};
		return cfg.i18n || {};
	}

	/**
	 * Find the submit control that triggered the form submit, or the first one.
	 *
	 * @param {HTMLFormElement} form
	 * @param {Event|null} event
	 * @return {HTMLElement|null}
	 */
	function resolveSubmitControl( form, event ) {
		var submitter = event && event.submitter ? event.submitter : null;
		if ( submitter && form.contains( submitter ) ) {
			return submitter;
		}

		return form.querySelector(
			'input[type="submit"], button[type="submit"], button:not([type])'
		);
	}

	/**
	 * Apply Saving… label on input[type=submit] or <button>.
	 *
	 * @param {HTMLElement} control
	 * @param {string} label
	 */
	function setControlLabel( control, label ) {
		if ( ! control || ! label ) {
			return;
		}
		if ( control.tagName === 'INPUT' ) {
			control.value = label;
			return;
		}
		control.textContent = label;
	}

	/**
	 * Ensure a .spinner sits next to the submit control and mark it active.
	 *
	 * @param {HTMLElement} control
	 * @return {HTMLElement|null}
	 */
	function activateSpinner( control ) {
		if ( ! control || ! control.parentNode ) {
			return null;
		}

		var spinner = control.parentNode.querySelector( '.spinner' );
		if ( ! spinner ) {
			spinner = document.createElement( 'span' );
			spinner.className = 'spinner';
			spinner.setAttribute( 'aria-hidden', 'true' );
			control.parentNode.insertBefore( spinner, control.nextSibling );
		}

		spinner.classList.add( 'is-active' );
		return spinner;
	}

	/**
	 * Mark a control busy: aria-busy, Saving…, spinner; disable after payload.
	 *
	 * @param {HTMLElement} control
	 * @param {string} savingLabel
	 */
	function markSubmitting( control, savingLabel ) {
		if ( ! control || control.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}

		control.setAttribute( 'aria-busy', 'true' );
		setControlLabel( control, savingLabel );
		activateSpinner( control );

		// Disable after the current turn so the browser includes name/value
		// (e.g. submit) in the POST body before the control becomes disabled.
		window.setTimeout( function () {
			control.disabled = true;
		}, 0 );
	}

	/**
	 * Lightweight busy state for OAuth action links (Test / Disconnect / Connect).
	 * Navigation continues; this only prevents double-clicks and shows feedback.
	 *
	 * @param {HTMLAnchorElement} link
	 * @param {string} busyLabel
	 */
	function markActionLinkBusy( link, busyLabel ) {
		if ( ! link || link.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}

		link.setAttribute( 'aria-busy', 'true' );
		link.classList.add( 'disabled' );
		link.setAttribute( 'aria-disabled', 'true' );
		if ( busyLabel ) {
			link.textContent = busyLabel;
		}
		activateSpinner( link );
	}

	ready( function () {
		var root = document.querySelector( '.wpxa-settings' );
		if ( ! root ) {
			return;
		}

		var i18n = cfgI18n();
		var savingLabel = i18n.saving || 'Saving…';

		root.querySelectorAll( 'form.wpxa-settings-form' ).forEach( function ( form ) {
			form.addEventListener( 'submit', function ( event ) {
				var control = resolveSubmitControl( form, event );
				if ( ! control ) {
					return;
				}
				// Already submitted once this page load — block double POST.
				if ( control.getAttribute( 'aria-busy' ) === 'true' || control.disabled ) {
					event.preventDefault();
					return;
				}
				markSubmitting( control, savingLabel );
			} );
		} );

		// OAuth action links (Connect / Test / Disconnect) are <a>, not submits —
		// reuse spinner + aria-busy for feedback without renaming the control.
		var actions = root.querySelector( '.wpxa-actions' );
		if ( actions ) {
			actions.addEventListener( 'click', function ( event ) {
				var link = event.target.closest( 'a.button' );
				if ( ! link || ! actions.contains( link ) ) {
					return;
				}
				if ( link.getAttribute( 'aria-busy' ) === 'true' ) {
					event.preventDefault();
					return;
				}
				markActionLinkBusy( link, '' );
			} );
		}
	} );
} )();
