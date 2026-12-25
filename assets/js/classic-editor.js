( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function weightedLength( text, urlWeight ) {
		var weight = urlWeight || 23;
		var replaced = String( text || '' ).replace( /https?:\/\/[^\s<>"']+/gi, function () {
			return new Array( weight + 1 ).join( 'x' );
		} );
		if ( typeof Array.from === 'function' ) {
			return Array.from( replaced ).length;
		}
		return replaced.length;
	}

	function webIntentUrl( text ) {
		return 'https://x.com/intent/post?text=' + encodeURIComponent( text || '' );
	}

	ready( function () {
		var cfg = window.wpxaClassic || {};
		var root = document.getElementById( 'wpxa_articles' );
		var teaserRoot = document.getElementById( 'wpxa_teaser' );
		var maxLength = ( cfg.teaser && cfg.teaser.maxLength ) || 280;
		var urlWeight = ( cfg.teaser && cfg.teaser.urlWeight ) || 23;

		if ( root && cfg.restUrl ) {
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

				var force = button.getAttribute( 'data-wpxa-force' ) === '1';
				if ( force ) {
					var confirmMsg =
						( cfg.i18n && cfg.i18n.resetDraftConfirm ) ||
						'Reset the saved X draft link and immediately create a new draft? This does not delete the existing draft on X.';
					if ( ! window.confirm( confirmMsg ) ) {
						return;
					}
				}

				if ( feedback ) {
					feedback.textContent = ( cfg.i18n && cfg.i18n.working ) || 'Working…';
				}

				var buttons = root.querySelectorAll( '.wpxa-action' );
				for ( var i = 0; i < buttons.length; i++ ) {
					buttons[ i ].disabled = true;
				}

				var body = force ? JSON.stringify( { force: true } ) : '{}';

				fetch( cfg.restUrl + encodeURIComponent( postId ) + '/' + path, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'X-WP-Nonce': cfg.nonce || '',
						Accept: 'application/json',
						'Content-Type': 'application/json',
					},
					body: body,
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
						var msg = ( result.data && result.data.message ) || '';
						var notices =
							result.data && Array.isArray( result.data.notices )
								? result.data.notices
								: [];
						var coverExpected = !!( result.data && result.data.cover_expected );
						var coverAttached = !!( result.data && result.data.cover_attached );
						var missingCover = coverExpected && ! coverAttached;
						// One combined warning: do not prepend the REST message when it
						// duplicates coverMissing / draftWithNotices (e.g. "without cover image").
						if ( missingCover || notices.length ) {
							var warnParts = [];
							if ( missingCover ) {
								warnParts.push(
									( cfg.i18n && cfg.i18n.coverMissing ) ||
										'X draft created (without cover image). The featured image could not be uploaded to X.'
								);
							} else {
								warnParts.push(
									( cfg.i18n && cfg.i18n.draftWithNotices ) ||
										'X draft created (with notices).'
								);
							}
							for ( var n = 0; n < notices.length; n++ ) {
								if ( warnParts.indexOf( notices[ n ] ) === -1 ) {
									warnParts.push( notices[ n ] );
								}
							}
							msg = warnParts.filter( Boolean ).join( ' — ' );
						}
						if ( feedback ) {
							feedback.textContent = msg;
							if (
								( coverExpected && ! coverAttached ) ||
								notices.length
							) {
								feedback.style.color = '#996800';
							} else {
								feedback.style.color = '';
							}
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
		}

		if ( teaserRoot && cfg.restUrl ) {
			var textarea = teaserRoot.querySelector( '.wpxa-teaser-text' );
			var counter = teaserRoot.querySelector( '.wpxa-teaser-count' );
			var intent = teaserRoot.querySelector( '.wpxa-teaser-intent' );
			var attach = teaserRoot.querySelector( '.wpxa-teaser-attach-image' );
			var postBtn = teaserRoot.querySelector( '.wpxa-teaser-post' );
			var teaserFeedback = teaserRoot.querySelector( '.wpxa-teaser-feedback' );

			function refreshCounter() {
				if ( ! textarea || ! counter ) {
					return;
				}
				var count = weightedLength( textarea.value, urlWeight );
				counter.textContent = String( count );
				if ( counter.parentElement ) {
					if ( count > maxLength ) {
						counter.parentElement.classList.add( 'is-over' );
					} else {
						counter.parentElement.classList.remove( 'is-over' );
					}
				}
				if ( intent ) {
					intent.setAttribute( 'href', webIntentUrl( textarea.value ) );
				}
				if ( postBtn ) {
					postBtn.disabled = count > maxLength;
				}
			}

			if ( textarea ) {
				textarea.addEventListener( 'input', refreshCounter );
				refreshCounter();
			}

			function sendTeaser( confirm ) {
				if ( ! postBtn || ! textarea ) {
					return;
				}
				var postId = postBtn.getAttribute( 'data-post-id' );
				if ( ! postId ) {
					return;
				}
				var already = postBtn.getAttribute( 'data-already-posted' ) === '1';
				if ( already && ! confirm ) {
					var ok = window.confirm(
						( cfg.i18n && cfg.i18n.teaserConfirm ) ||
							'A teaser was already posted for this post. Post another teaser?'
					);
					if ( ! ok ) {
						return;
					}
					confirm = true;
				}

				if ( teaserFeedback ) {
					teaserFeedback.textContent = ( cfg.i18n && cfg.i18n.working ) || 'Working…';
				}
				postBtn.disabled = true;

				fetch( cfg.restUrl + encodeURIComponent( postId ) + '/teaser', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'X-WP-Nonce': cfg.nonce || '',
						Accept: 'application/json',
						'Content-Type': 'application/json',
					},
					body: JSON.stringify( {
						text: textarea.value,
						attach_image: !!( attach && attach.checked ),
						confirm: !! confirm,
					} ),
				} )
					.then( function ( response ) {
						return response.json().then( function ( data ) {
							return { ok: response.ok, status: response.status, data: data };
						} );
					} )
					.then( function ( result ) {
						postBtn.disabled = false;
						if ( ! result.ok ) {
							if (
								result.data &&
								result.data.code === 'wpxa_teaser_already_posted'
							) {
								var again = window.confirm(
									( cfg.i18n && cfg.i18n.teaserConfirm ) ||
										'A teaser was already posted for this post. Post another teaser?'
								);
								if ( again ) {
									sendTeaser( true );
									return;
								}
							}
							if ( teaserFeedback ) {
								teaserFeedback.textContent =
									( result.data && result.data.message ) ||
									( cfg.i18n && cfg.i18n.error ) ||
									'Request failed.';
							}
							return;
						}
						if ( teaserFeedback ) {
							teaserFeedback.textContent =
								( result.data && result.data.message ) || '';
						}
						postBtn.setAttribute( 'data-already-posted', '1' );
						window.location.reload();
					} )
					.catch( function () {
						postBtn.disabled = false;
						if ( teaserFeedback ) {
							teaserFeedback.textContent =
								( cfg.i18n && cfg.i18n.error ) || 'Request failed.';
						}
					} );
			}

			if ( postBtn ) {
				postBtn.addEventListener( 'click', function ( event ) {
					event.preventDefault();
					sendTeaser( false );
				} );
			}
		}
	} );
} )();
