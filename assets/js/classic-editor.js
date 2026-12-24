( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		var cfg = window.wpxaClassic || {};
		var root = document.getElementById( 'wpxa_articles' );
		if ( ! root || ! cfg.restUrl ) {
			return;
		}

		var feedback = root.querySelector( '.wpxa-classic-feedback' );

		root.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '.wpxa-action' );
			if ( ! button ) {
				return;
			}
			event.preventDefault();

			var action = button.getAttribute( 'data-wpxa-action' );
			var postId = button.getAttribute( 'data-post-id' );
			if ( ! action || ! postId ) {
				return;
			}

			var path = action;
			if ( action === 'publish-draft' ) {
				path = 'publish-draft';
			}

			if ( feedback ) {
				feedback.textContent = ( cfg.i18n && cfg.i18n.working ) || 'Working…';
			}

			var buttons = root.querySelectorAll( '.wpxa-action' );
			for ( var i = 0; i < buttons.length; i++ ) {
				buttons[ i ].disabled = true;
			}

			fetch( cfg.restUrl + encodeURIComponent( postId ) + '/' + path, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'X-WP-Nonce': cfg.nonce || '',
					Accept: 'application/json',
					'Content-Type': 'application/json',
				},
				body: '{}',
			} )
				.then( function ( response ) {
					return response.json().then( function ( data ) {
						return { ok: response.ok, status: response.status, data: data };
					} );
				} )
				.then( function ( result ) {
					for ( var j = 0; j < buttons.length; j++ ) {
						buttons[ j ].disabled = false;
					}
					if ( ! result.ok ) {
						var err =
							( result.data && result.data.message ) ||
							( cfg.i18n && cfg.i18n.error ) ||
							'Request failed.';
						if ( feedback ) {
							feedback.textContent = err;
						}
						return;
					}
					if ( feedback ) {
						feedback.textContent =
							( result.data && result.data.message ) || '';
					}
					if ( result.data && result.data.article_url ) {
						window.location.reload();
					}
				} )
				.catch( function () {
					for ( var k = 0; k < buttons.length; k++ ) {
						buttons[ k ].disabled = false;
					}
					if ( feedback ) {
						feedback.textContent = ( cfg.i18n && cfg.i18n.error ) || 'Request failed.';
					}
				} );
		} );
	} );
} )();
