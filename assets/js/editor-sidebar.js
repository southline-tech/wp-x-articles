( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.components || ! wp.data || ! wp.apiFetch ) {
		return;
	}

	var registerPlugin = wp.plugins.registerPlugin;
	// Prefer wp.editor (WP 6.6+); fall back to deprecated wp.editPost export.
	var PluginDocumentSettingPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( ! PluginDocumentSettingPanel ) {
		return;
	}

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var Fragment = wp.element.Fragment;
	var SelectControl = wp.components.SelectControl;
	var TextControl = wp.components.TextControl;
	var TextareaControl = wp.components.TextareaControl;
	var CheckboxControl = wp.components.CheckboxControl;
	var Button = wp.components.Button;
	var Spinner = wp.components.Spinner;
	var Notice = wp.components.Notice;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var apiFetch = wp.apiFetch;
	var select = wp.data.select;

	var i18n = ( window.wpxaEditor && window.wpxaEditor.i18n ) || {};
	var restNamespace = ( window.wpxaEditor && window.wpxaEditor.restNamespace ) || 'wpxa/v1';
	var teaserCfg = ( window.wpxaEditor && window.wpxaEditor.teaser ) || {};
	var maxLength = teaserCfg.maxLength || 280;
	var urlWeight = teaserCfg.urlWeight || 23;
	var panelsCfg = ( window.wpxaEditor && window.wpxaEditor.panels ) || [
		{ id: 'articles', title: i18n.panelTitle || 'X Articles Publisher', enabled: true },
		{ id: 'teaser', title: i18n.teaserPanelTitle || 'X Teaser', enabled: true },
	];

	function statusLabel( status ) {
		switch ( status ) {
			case 'draft_created':
				return i18n.statusDraft || 'Draft created';
			case 'published':
				return i18n.statusPublished || 'Published';
			case 'failed':
				return i18n.statusFailed || 'Failed';
			case 'skipped':
				return i18n.statusSkipped || 'Skipped';
			default:
				return i18n.statusNone || 'Not sent';
		}
	}

	function weightedLength( text ) {
		var replaced = String( text || '' ).replace( /https?:\/\/[^\s<>"']+/gi, function () {
			return new Array( urlWeight + 1 ).join( 'x' );
		} );
		return Array.from( replaced ).length;
	}

	function webIntentUrl( text ) {
		return 'https://x.com/intent/post?text=' + encodeURIComponent( text || '' );
	}

	function isSafeXUrl( url ) {
		return (
			typeof url === 'string' &&
			( url.indexOf( 'https://x.com/' ) === 0 || url.indexOf( 'https://twitter.com/' ) === 0 )
		);
	}

	function panelEnabled( id ) {
		for ( var i = 0; i < panelsCfg.length; i++ ) {
			if ( panelsCfg[ i ].id === id ) {
				return panelsCfg[ i ].enabled !== false;
			}
		}
		return true;
	}

	function panelTitle( id, fallback ) {
		for ( var i = 0; i < panelsCfg.length; i++ ) {
			if ( panelsCfg[ i ].id === id && panelsCfg[ i ].title ) {
				return panelsCfg[ i ].title;
			}
		}
		return fallback;
	}

	function ArticlesPanel() {
		var postId = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getCurrentPostId();
		}, [] );

		var meta = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {};
		}, [] );

		var editPost = useDispatch( 'core/editor' ).editPost;

		var mode = typeof meta._wpxa_mode === 'string' ? meta._wpxa_mode : '';
		var title = typeof meta._wpxa_title === 'string' ? meta._wpxa_title : '';
		var status = typeof meta._wpxa_status === 'string' ? meta._wpxa_status : '';
		var articleUrl = typeof meta._wpxa_article_url === 'string' ? meta._wpxa_article_url : '';
		var lastError = typeof meta._wpxa_last_error === 'string' ? meta._wpxa_last_error : '';
		var articleId = typeof meta._wpxa_article_id === 'string' ? meta._wpxa_article_id : '';

		var busyState = useState( false );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];
		var messageState = useState( '' );
		var message = messageState[ 0 ];
		var setMessage = messageState[ 1 ];
		var errorState = useState( '' );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];

		useEffect(
			function () {
				setError( lastError || '' );
			},
			[ lastError ]
		);

		/**
		 * Atomically merge meta keys so sequential updates cannot clobber each other.
		 * Skips editPost when every patched value already matches current meta (avoids
		 * dirtying published posts on Mode SelectControl mount / no-op toggles).
		 *
		 * @param {Object} patch Meta keys to merge.
		 */
		function updateMetaBatch( patch ) {
			var current =
				( select( 'core/editor' ).getEditedPostAttribute( 'meta' ) ) || meta || {};
			var changed = false;
			var keys = Object.keys( patch );
			for ( var i = 0; i < keys.length; i++ ) {
				if ( current[ keys[ i ] ] !== patch[ keys[ i ] ] ) {
					changed = true;
					break;
				}
			}
			if ( ! changed ) {
				return;
			}
			editPost( { meta: Object.assign( {}, current, patch ) } );
		}

		function updateMeta( key, value ) {
			var next = {};
			next[ key ] = value;
			updateMetaBatch( next );
		}

		function runAction( action ) {
			if ( ! postId || busy ) {
				return;
			}
			setBusy( true );
			setMessage( i18n.working || 'Working…' );
			setError( '' );

			apiFetch( {
				path: '/' + restNamespace + '/posts/' + postId + '/' + action,
				method: 'POST',
			} )
				.then( function ( result ) {
					setBusy( false );
					setMessage( ( result && result.message ) || '' );
					var patch = { _wpxa_last_error: '' };
					if ( result && result.article_url ) {
						patch._wpxa_article_url = result.article_url;
					}
					if ( result && result.article_id ) {
						patch._wpxa_article_id = result.article_id;
					}
					if ( result && result.status ) {
						patch._wpxa_status = result.status;
					}
					if ( result && result.post_id ) {
						patch._wpxa_post_id = result.post_id;
					}
					updateMetaBatch( patch );
				} )
				.catch( function ( err ) {
					setBusy( false );
					setMessage( '' );
					var msg =
						( err && err.message ) ||
						( err && err.data && err.data.detail ) ||
						i18n.error ||
						'Request failed.';
					setError( msg );
					updateMetaBatch( {
						_wpxa_last_error: msg,
						_wpxa_status: 'failed',
					} );
				} );
		}

		return el(
			PluginDocumentSettingPanel,
			{
				name: 'wpxa-articles',
				title: panelTitle( 'articles', i18n.panelTitle || 'X Articles Publisher' ),
				className: 'wpxa-editor-panel',
			},
			el( SelectControl, {
				label: i18n.mode || 'Mode',
				value: mode,
				options: [
					{ label: i18n.inherit || 'Inherit default', value: '' },
					{ label: i18n.publish || 'Publish', value: 'publish' },
					{ label: i18n.draft || 'Draft', value: 'draft' },
					{ label: i18n.skip || 'Skip', value: 'skip' },
				],
				onChange: function ( value ) {
					if ( value === mode ) {
						return;
					}
					updateMeta( '_wpxa_mode', value );
				},
			} ),
			el( TextControl, {
				label: i18n.customTitle || 'Custom X title',
				value: title,
				onChange: function ( value ) {
					updateMeta( '_wpxa_title', value );
				},
			} ),
			el(
				'p',
				{ className: 'wpxa-status-line' },
				el( 'strong', null, ( i18n.status || 'Status' ) + ': ' ),
				el(
					'span',
					{ className: 'wpxa-status-badge wpxa-status-badge--' + ( status || 'none' ) },
					statusLabel( status )
				)
			),
			status === 'published'
				? el( 'p', { className: 'description' }, i18n.noSync || '' )
				: null,
			articleUrl && isSafeXUrl( articleUrl )
				? el(
						'p',
						null,
						el(
							'a',
							{ href: articleUrl, target: '_blank', rel: 'noopener noreferrer' },
							i18n.viewOnX || 'View on X'
						)
				  )
				: null,
			error ? el( Notice, { status: 'error', isDismissible: false }, error ) : null,
			message && ! error ? el( Notice, { status: 'success', isDismissible: false }, message ) : null,
			el(
				'div',
				{ className: 'wpxa-editor-actions' },
				el(
					Button,
					{
						isPrimary: true,
						isBusy: busy,
						disabled: busy,
						onClick: function () {
							runAction( 'publish' );
						},
					},
					i18n.publishNow || 'Publish to X Articles now'
				),
				el(
					Button,
					{
						isSecondary: true,
						disabled: busy,
						onClick: function () {
							runAction( 'draft' );
						},
					},
					i18n.createDraft || 'Create X Draft'
				),
				articleId && status === 'draft_created'
					? el(
							Button,
							{
								isSecondary: true,
								disabled: busy,
								onClick: function () {
									runAction( 'publish-draft' );
								},
							},
							i18n.publishDraft || 'Publish existing X draft'
					  )
					: null,
				busy ? el( Spinner, null ) : null
			)
		);
	}

	function TeaserPanel() {
		var postId = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getCurrentPostId();
		}, [] );

		var meta = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {};
		}, [] );

		var featuredMedia = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getEditedPostAttribute( 'featured_media' ) || 0;
		}, [] );

		var editPost = useDispatch( 'core/editor' ).editPost;

		var teaserPostId = typeof meta._wpxa_teaser_post_id === 'string' ? meta._wpxa_teaser_post_id : '';
		var teaserUrl = typeof meta._wpxa_teaser_url === 'string' ? meta._wpxa_teaser_url : '';

		var textState = useState( '' );
		var text = textState[ 0 ];
		var setText = textState[ 1 ];
		var loadedState = useState( false );
		var loaded = loadedState[ 0 ];
		var setLoaded = loadedState[ 1 ];
		var attachState = useState( false );
		var attachImage = attachState[ 0 ];
		var setAttachImage = attachState[ 1 ];
		var busyState = useState( false );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];
		var messageState = useState( '' );
		var message = messageState[ 0 ];
		var setMessage = messageState[ 1 ];
		var errorState = useState( '' );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];

		useEffect(
			function () {
				if ( ! postId || loaded ) {
					return;
				}
				apiFetch( {
					path: '/' + restNamespace + '/posts/' + postId + '/teaser',
					method: 'GET',
				} )
					.then( function ( result ) {
						setLoaded( true );
						if ( result && typeof result.text === 'string' ) {
							setText( result.text );
						}
						if ( result && result.teaser_post_id ) {
							editPost( {
								meta: Object.assign(
									{},
									select( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {},
									{
										_wpxa_teaser_post_id: result.teaser_post_id,
										_wpxa_teaser_url: result.teaser_url || '',
									}
								),
							} );
						}
					} )
					.catch( function () {
						setLoaded( true );
					} );
			},
			[ postId, loaded ]
		);

		var count = weightedLength( text );
		var over = count > maxLength;

		function updateMetaBatch( patch ) {
			var current =
				( select( 'core/editor' ).getEditedPostAttribute( 'meta' ) ) || meta || {};
			editPost( { meta: Object.assign( {}, current, patch ) } );
		}

		function postTeaser( confirm ) {
			if ( ! postId || busy ) {
				return;
			}
			if ( over ) {
				setError( i18n.teaserTooLong || 'Teaser exceeds the 280 character weighted limit.' );
				return;
			}
			if ( teaserPostId && ! confirm ) {
				if (
					! window.confirm(
						i18n.teaserConfirm ||
							'A teaser was already posted for this post. Post another teaser?'
					)
				) {
					return;
				}
				confirm = true;
			}

			setBusy( true );
			setMessage( i18n.working || 'Working…' );
			setError( '' );

			apiFetch( {
				path: '/' + restNamespace + '/posts/' + postId + '/teaser',
				method: 'POST',
				data: {
					text: text,
					attach_image: !! attachImage,
					confirm: !! confirm,
				},
			} )
				.then( function ( result ) {
					setBusy( false );
					setMessage( ( result && result.message ) || '' );
					updateMetaBatch( {
						_wpxa_teaser_post_id: ( result && result.teaser_post_id ) || '',
						_wpxa_teaser_url: ( result && result.teaser_url ) || '',
					} );
				} )
				.catch( function ( err ) {
					setBusy( false );
					setMessage( '' );
					if ( err && err.code === 'wpxa_teaser_already_posted' ) {
						if (
							window.confirm(
								i18n.teaserConfirm ||
									'A teaser was already posted for this post. Post another teaser?'
							)
						) {
							postTeaser( true );
							return;
						}
					}
					var msg =
						( err && err.message ) ||
						( err && err.data && err.data.detail ) ||
						i18n.error ||
						'Request failed.';
					setError( msg );
				} );
		}

		return el(
			PluginDocumentSettingPanel,
			{
				name: 'wpxa-teaser',
				title: panelTitle( 'teaser', i18n.teaserPanelTitle || 'X Teaser' ),
				className: 'wpxa-editor-panel wpxa-teaser-panel',
			},
			el( 'p', { className: 'description' }, i18n.teaserDraftFirst || '' ),
			el( TextareaControl, {
				label: i18n.teaserText || 'Teaser text',
				value: text,
				onChange: setText,
				rows: 6,
			} ),
			el(
				'p',
				{
					className: 'wpxa-teaser-counter' + ( over ? ' is-over' : '' ),
					'aria-live': 'polite',
				},
				el( 'span', { className: 'wpxa-teaser-count' }, String( count ) ),
				' / ' + maxLength + ' ',
				i18n.teaserCounter || 'characters (URLs count as 23)'
			),
			featuredMedia
				? el( CheckboxControl, {
						label: i18n.attachImage || 'Attach featured image',
						checked: attachImage,
						onChange: setAttachImage,
				  } )
				: null,
			el(
				'p',
				{ className: 'wpxa-status-line' },
				el( 'strong', null, ( i18n.teaserStatus || 'Teaser status' ) + ': ' ),
				teaserPostId
					? i18n.teaserPosted || 'Posted'
					: i18n.teaserNotPosted || 'Not posted'
			),
			teaserUrl && isSafeXUrl( teaserUrl )
				? el(
						'p',
						null,
						el(
							'a',
							{ href: teaserUrl, target: '_blank', rel: 'noopener noreferrer' },
							i18n.viewTeaser || 'View teaser on X'
						)
				  )
				: null,
			teaserPostId
				? el( 'p', { className: 'description' }, i18n.teaserRepostNote || '' )
				: null,
			error ? el( Notice, { status: 'error', isDismissible: false }, error ) : null,
			message && ! error ? el( Notice, { status: 'success', isDismissible: false }, message ) : null,
			el(
				'div',
				{ className: 'wpxa-editor-actions' },
				el(
					Button,
					{
						isPrimary: true,
						isBusy: busy,
						disabled: busy || over,
						onClick: function () {
							postTeaser( false );
						},
					},
					i18n.postTeaser || 'Post teaser to X'
				),
				el(
					Button,
					{
						isSecondary: true,
						href: webIntentUrl( text ),
						target: '_blank',
						rel: 'noopener noreferrer',
					},
					i18n.openInX || 'Open in X'
				),
				busy ? el( Spinner, null ) : null
			)
		);
	}

	registerPlugin( 'wpxa-articles', {
		render: function () {
			var children = [];
			if ( panelEnabled( 'articles' ) ) {
				children.push( el( ArticlesPanel, { key: 'articles' } ) );
			}
			if ( panelEnabled( 'teaser' ) ) {
				children.push( el( TeaserPanel, { key: 'teaser' } ) );
			}
			return el( Fragment, null, children );
		},
		icon: 'share',
	} );
} )( window.wp );
