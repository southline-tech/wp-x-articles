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
	var PanelBody = wp.components.PanelBody;
	var Slot = wp.components.Slot;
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
		{ id: 'articles', title: i18n.panelTitle || 'X Articles', enabled: true },
		{ id: 'teaser', title: i18n.companionTeaser || 'Companion Teaser', enabled: true },
	];
	var bootAccounts = ( window.wpxaEditor && window.wpxaEditor.accounts ) || [];
	var bootConnected =
		!! ( window.wpxaEditor && window.wpxaEditor.connected ) ||
		( Array.isArray( bootAccounts ) && bootAccounts.length > 0 );
	var defaultMode = ( window.wpxaEditor && window.wpxaEditor.defaultMode ) || 'manual';
	var isProActive = !! ( window.wpxaEditor && window.wpxaEditor.isProActive );
	var canPublishPosts = !! ( window.wpxaEditor && window.wpxaEditor.canPublishPosts );
	var bootCanEditPost = !! ( window.wpxaEditor && window.wpxaEditor.canEditPost );
	var pricingUrl =
		( window.wpxaEditor && window.wpxaEditor.pricingUrl ) || 'https://xarticles.pub/#pricing';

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

	function isNotConnectedMessage( message ) {
		return typeof message === 'string' && /not connected to x/i.test( message );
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

	function parseNoticesMeta( raw ) {
		if ( Array.isArray( raw ) ) {
			return raw.filter( function ( n ) {
				return typeof n === 'string' && n !== '';
			} );
		}
		if ( typeof raw !== 'string' || raw === '' ) {
			return [];
		}
		try {
			var parsed = JSON.parse( raw );
			if ( Array.isArray( parsed ) ) {
				return parsed.filter( function ( n ) {
					return typeof n === 'string' && n !== '';
				} );
			}
		} catch ( e ) {
			// Ignore invalid JSON from meta.
		}
		return [];
	}

	function CompanionTeaserSection( props ) {
		var postId = props.postId;
		var featuredMedia = props.featuredMedia;
		var canPublish = !! props.canPublish;

		var meta = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {};
		}, [] );

		var metaTeaserPostId = typeof meta._wpxa_teaser_post_id === 'string' ? meta._wpxa_teaser_post_id : '';
		var metaTeaserUrl = typeof meta._wpxa_teaser_url === 'string' ? meta._wpxa_teaser_url : '';

		var teaserPostIdState = useState( metaTeaserPostId );
		var teaserPostId = teaserPostIdState[ 0 ];
		var setTeaserPostId = teaserPostIdState[ 1 ];
		var teaserUrlState = useState( metaTeaserUrl );
		var teaserUrl = teaserUrlState[ 0 ];
		var setTeaserUrl = teaserUrlState[ 1 ];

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
				setTeaserPostId( metaTeaserPostId );
				setTeaserUrl( metaTeaserUrl );
			},
			[ metaTeaserPostId, metaTeaserUrl ]
		);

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
							setTeaserPostId( result.teaser_post_id );
							setTeaserUrl( result.teaser_url || '' );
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
					setTeaserPostId( ( result && result.teaser_post_id ) || '' );
					setTeaserUrl( ( result && result.teaser_url ) || '' );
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

		function renderFreeTeaser() {
			var actions = [
				el(
					Button,
					{
						key: 'intent',
						isSecondary: true,
						href: webIntentUrl( text ),
						target: '_blank',
						rel: 'noopener noreferrer',
					},
					i18n.openInX || 'Open in X'
				),
			];
			if ( canPublish ) {
				actions.unshift(
					el(
						Button,
						{
							key: 'post',
							isPrimary: true,
							isBusy: busy,
							disabled: busy || over,
							onClick: function () {
								postTeaser( false );
							},
						},
						i18n.postTeaser || 'Post teaser to X'
					)
				);
			}
			if ( busy ) {
				actions.push( el( Spinner, { key: 'spinner' } ) );
			}

			return el(
				Fragment,
				null,
				el( 'p', { className: 'description' }, i18n.teaserDraftFirst || '' ),
				el( TextareaControl, {
					label: i18n.teaserText || 'Teaser text',
					value: text,
					onChange: setText,
					rows: 6,
					disabled: ! canPublish,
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
				featuredMedia && canPublish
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
				teaserPostId && canPublish
					? el( 'p', { className: 'description' }, i18n.teaserRepostNote || '' )
					: null,
				error ? el( Notice, { status: 'error', isDismissible: false }, error ) : null,
				message && ! error
					? el( Notice, { status: 'success', isDismissible: false }, message )
					: null,
				el( 'div', { className: 'wpxa-editor-actions' }, actions )
			);
		}

		return el(
			PanelBody,
			{
				title: panelTitle( 'teaser', i18n.companionTeaser || 'Companion Teaser' ),
				initialOpen: false,
				className: 'wpxa-companion-teaser',
			},
			Slot
				? el( Slot, { name: 'wpxa.editor.teaser' }, function ( fills ) {
						if ( fills && fills.length ) {
							return fills;
						}
						return renderFreeTeaser();
				  } )
				: renderFreeTeaser()
		);
	}

	function ArticlesPanel() {
		var postId = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getCurrentPostId();
		}, [] );

		var meta = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {};
		}, [] );

		var featuredMedia = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getEditedPostAttribute( 'featured_media' ) || 0;
		}, [] );

		var postStatus = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getEditedPostAttribute( 'status' ) || '';
		}, [] );

		var postType = useSelect( function ( selectStore ) {
			return selectStore( 'core/editor' ).getCurrentPostType() || '';
		}, [] );

		var canEditPost = useSelect(
			function ( selectStore ) {
				if ( ! postId ) {
					return bootCanEditPost;
				}
				var core = selectStore( 'core' );
				if ( postType && core && typeof core.canUserEditEntityRecord === 'function' ) {
					var fromEntity = core.canUserEditEntityRecord( 'postType', postType, postId );
					if ( typeof fromEntity === 'boolean' ) {
						return fromEntity;
					}
				}
				if ( postType && core && typeof core.canUser === 'function' ) {
					var allowed = core.canUser( 'update', {
						kind: 'postType',
						name: postType,
						id: postId,
					} );
					if ( typeof allowed === 'boolean' ) {
						return allowed;
					}
				}
				// Unresolved OPTIONS check: use the PHP flag for this post.
				return bootCanEditPost;
			},
			[ postId, postType ]
		);

		var canPublish = canEditPost && canPublishPosts;
		var canDraft = canEditPost && ( canPublishPosts || postStatus === 'publish' );

		var editPost = useDispatch( 'core/editor' ).editPost;

		var mode = typeof meta._wpxa_mode === 'string' ? meta._wpxa_mode : '';
		var title = typeof meta._wpxa_title === 'string' ? meta._wpxa_title : '';
		var metaStatus = typeof meta._wpxa_status === 'string' ? meta._wpxa_status : '';
		var metaArticleUrl = typeof meta._wpxa_article_url === 'string' ? meta._wpxa_article_url : '';
		var metaLastError = typeof meta._wpxa_last_error === 'string' ? meta._wpxa_last_error : '';
		var metaArticleId = typeof meta._wpxa_article_id === 'string' ? meta._wpxa_article_id : '';
		var metaCoverId = typeof meta._wpxa_cover_media_id === 'string' ? meta._wpxa_cover_media_id : '';
		var metaNotices = parseNoticesMeta( meta._wpxa_last_notices );

		// Server-written status lives in React state so Create X Draft / Publish
		// do not call editPost({ meta }) and dirty the post / enable Undo.
		var statusState = useState( metaStatus );
		var status = statusState[ 0 ];
		var setStatus = statusState[ 1 ];
		var articleUrlState = useState( metaArticleUrl );
		var articleUrl = articleUrlState[ 0 ];
		var setArticleUrl = articleUrlState[ 1 ];
		var articleIdState = useState( metaArticleId );
		var articleId = articleIdState[ 0 ];
		var setArticleId = articleIdState[ 1 ];
		var noticesState = useState( metaNotices );
		var notices = noticesState[ 0 ];
		var setNotices = noticesState[ 1 ];
		var coverExpectedState = useState( !! featuredMedia );
		var coverExpected = coverExpectedState[ 0 ];
		var setCoverExpected = coverExpectedState[ 1 ];
		var coverAttachedState = useState( !! metaCoverId );
		var coverAttached = coverAttachedState[ 0 ];
		var setCoverAttached = coverAttachedState[ 1 ];

		var busyState = useState( false );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];
		var messageState = useState( '' );
		var message = messageState[ 0 ];
		var setMessage = messageState[ 1 ];
		var errorState = useState( '' );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];
		var warningState = useState( '' );
		var warning = warningState[ 0 ];
		var setWarning = warningState[ 1 ];
		useEffect(
			function () {
				setStatus( metaStatus );
				setArticleUrl( metaArticleUrl );
				setArticleId( metaArticleId );
				setNotices( metaNotices );
				setCoverAttached( !! metaCoverId );
			},
			[ metaStatus, metaArticleUrl, metaArticleId, metaCoverId, meta._wpxa_last_notices ]
		);

		useEffect(
			function () {
				setCoverExpected( !! featuredMedia );
			},
			[ featuredMedia ]
		);

		useEffect(
			function () {
				if ( bootConnected && isNotConnectedMessage( metaLastError ) ) {
					setError( '' );
					return;
				}
				setError( metaLastError || '' );
			},
			[ metaLastError ]
		);

		useEffect(
			function () {
				var missingCover =
					coverExpected && ! coverAttached && status === 'draft_created';
				if ( missingCover || ( notices.length && status === 'draft_created' ) ) {
					var parts = [];
					if ( missingCover ) {
						parts.push(
							i18n.coverMissing ||
								'X draft created (without cover image). The featured image could not be uploaded to X.'
						);
					} else if ( notices.length ) {
						parts.push(
							i18n.draftWithNotices || 'X draft created (with notices).'
						);
					}
					for ( var i = 0; i < notices.length; i++ ) {
						if ( parts.indexOf( notices[ i ] ) === -1 ) {
							parts.push( notices[ i ] );
						}
					}
					setWarning( parts.join( ' ' ) );
				} else {
					setWarning( '' );
				}
			},
			[ coverExpected, coverAttached, status, notices ]
		);

		/**
		 * Atomically merge editable meta keys so sequential updates cannot clobber each other.
		 * Skips editPost when every patched value already matches current meta (avoids
		 * dirtying published posts on Mode SelectControl mount / no-op toggles).
		 * Only for user-editable fields (_wpxa_mode, _wpxa_title) — never server status.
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

		/**
		 * Apply server action result into local display state only (no editPost / Undo).
		 *
		 * @param {Object} result REST result.
		 */
		function applyActionResult( result ) {
			if ( ! result ) {
				return;
			}
			if ( result.status ) {
				setStatus( result.status );
			}
			if ( typeof result.article_url === 'string' ) {
				setArticleUrl( result.article_url );
			}
			if ( typeof result.article_id === 'string' ) {
				setArticleId( result.article_id );
			}
			if ( Array.isArray( result.notices ) ) {
				setNotices( result.notices );
			} else {
				setNotices( [] );
			}
			if ( typeof result.cover_expected === 'boolean' ) {
				setCoverExpected( result.cover_expected );
			}
			if ( typeof result.cover_attached === 'boolean' ) {
				setCoverAttached( result.cover_attached );
			}
			setError( '' );
		}

		function runAction( action, options ) {
			if ( ! postId || busy ) {
				return;
			}
			options = options || {};
			var force = !! options.force;

			if ( force ) {
				var confirmMsg =
					i18n.resetDraftConfirm ||
					'Reset the saved X draft link and immediately create a new draft? This does not delete the existing draft on X.';
				if ( ! window.confirm( confirmMsg ) ) {
					return;
				}
			}

			setBusy( true );
			setMessage( i18n.working || 'Working…' );
			setError( '' );
			setWarning( '' );

			var fetchOpts = {
				path: '/' + restNamespace + '/posts/' + postId + '/' + action,
				method: 'POST',
			};
			if ( force && action === 'draft' ) {
				fetchOpts.data = { force: true };
			}

			apiFetch( fetchOpts )
				.then( function ( result ) {
					setBusy( false );
					applyActionResult( result );
					// Cover / notice warnings own the UI — skip the REST message so
					// "X draft created (without cover image)." is not a second notice.
					var missingCover =
						!! ( result && result.cover_expected ) &&
						! ( result && result.cover_attached );
					var hasNotices =
						!! ( result && Array.isArray( result.notices ) && result.notices.length );
					if (
						( missingCover || hasNotices ) &&
						result &&
						result.status === 'draft_created'
					) {
						setMessage( '' );
					} else {
						setMessage( ( result && result.message ) || '' );
					}
					// Intentionally do not call editPost / updateMetaBatch for
					// server-written status meta (_wpxa_status, _wpxa_article_id, …).
				} )
				.catch( function ( err ) {
					setBusy( false );
					setMessage( '' );
					var msg =
						( err && err.message ) ||
						( err && err.data && err.data.detail ) ||
						i18n.error ||
						'Request failed.';
					if ( bootConnected && isNotConnectedMessage( msg ) ) {
						setError( '' );
						setMessage( msg );
						return;
					}
					setError( msg );
					setStatus( 'failed' );
				} );
		}

		var showCoverWarning =
			( coverExpected && ! coverAttached && status === 'draft_created' ) ||
			( notices && notices.length > 0 );

		var effectiveMode = mode || defaultMode || 'manual';
		var primaryIsPublish = effectiveMode === 'publish';
		var hasDraft = !! articleId && status === 'draft_created';

		var children = [];

		if ( Slot ) {
			children.push(
				el( Slot, { name: 'wpxa.editor.accountPicker', key: 'account-slot' } )
			);
		}

		children.push(
			el( SelectControl, {
				key: 'mode',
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
				key: 'title',
				label: i18n.customTitle || 'Custom X title',
				value: title,
				onChange: function ( value ) {
					updateMeta( '_wpxa_title', value );
				},
			} ),
			el(
				'p',
				{ key: 'status', className: 'wpxa-status-line' },
				el( 'strong', null, ( i18n.status || 'Status' ) + ': ' ),
				el(
					'span',
					{ className: 'wpxa-status-badge wpxa-status-badge--' + ( status || 'none' ) },
					statusLabel( status )
				)
			)
		);

		if ( status === 'published' ) {
			children.push(
				el( 'p', { key: 'nosync', className: 'description' }, i18n.noSync || '' )
			);
		}

		if ( articleUrl && isSafeXUrl( articleUrl ) ) {
			children.push(
				el(
					'p',
					{ key: 'open-x' },
					el(
						'a',
						{ href: articleUrl, target: '_blank', rel: 'noopener noreferrer' },
						i18n.openOnX || i18n.viewOnX || 'Open on X'
					)
				)
			);
		}

		if ( error ) {
			children.push(
				el( Notice, { key: 'error', status: 'error', isDismissible: false }, error )
			);
		}

		// Single warning notice: coverMissing/draftWithNotices + stored notices.
		// Do not also render the REST success message (e.g. "without cover image")
		// — that duplicated the same warning in the sidebar.
		if ( showCoverWarning || warning ) {
			children.push(
				el(
					Notice,
					{
						key: 'warning',
						status: 'warning',
						isDismissible: false,
						className: 'wpxa-cover-warning',
					},
					warning ||
						i18n.coverMissing ||
						'X draft created (without cover image). The featured image could not be uploaded to X.'
				)
			);
		}

		if ( message && ! error && ! showCoverWarning && ! warning ) {
			children.push(
				el( Notice, { key: 'message', status: 'success', isDismissible: false }, message )
			);
		}

		if ( canPublish || canDraft ) {
			var primaryAction = primaryIsPublish
				? canPublish
					? 'publish'
					: 'draft'
				: canDraft
					? 'draft'
					: 'publish';
			var primaryLabel =
				primaryAction === 'publish'
					? i18n.publishNow || 'Publish to X Articles'
					: i18n.createDraft || 'Create X Draft';
			var secondaryAction = null;
			if ( primaryAction === 'publish' && canDraft ) {
				secondaryAction = 'draft';
			} else if ( primaryAction === 'draft' && canPublish ) {
				secondaryAction = 'publish';
			}
			var secondaryLabel =
				secondaryAction === 'publish'
					? i18n.publishNow || 'Publish to X Articles'
					: i18n.createDraft || 'Create X Draft';

			children.push(
				el(
					'div',
					{ key: 'primary', className: 'wpxa-editor-actions wpxa-editor-actions--primary' },
					el(
						Button,
						{
							isPrimary: true,
							isBusy: busy,
							disabled: busy,
							onClick: function () {
								runAction( primaryAction );
							},
						},
						primaryLabel
					),
					busy ? el( Spinner, null ) : null
				),
				el(
					'div',
					{
						key: 'secondary',
						className: 'wpxa-editor-actions wpxa-editor-actions--secondary',
					},
					secondaryAction
						? el(
								Button,
								{
									isSecondary: true,
									disabled: busy,
									onClick: function () {
										runAction( secondaryAction );
									},
								},
								secondaryLabel
						  )
						: null,
					canPublish && hasDraft
						? el(
								Button,
								{
									isSecondary: true,
									disabled: busy,
									onClick: function () {
										runAction( 'publish-draft' );
									},
								},
								i18n.publishDraft || 'Publish draft'
						  )
						: null,
					articleUrl && isSafeXUrl( articleUrl )
						? el(
								Button,
								{
									isTertiary: true,
									href: articleUrl,
									target: '_blank',
									rel: 'noopener noreferrer',
								},
								i18n.openOnX || 'Open on X'
						  )
						: null,
					canDraft && hasDraft
						? el(
								Button,
								{
									isSecondary: true,
									isSmall: true,
									disabled: busy,
									onClick: function () {
										runAction( 'draft', { force: true } );
									},
								},
								i18n.resetDraft || 'Reset & create new X draft'
						  )
						: null
				)
			);
		} else if ( articleUrl && isSafeXUrl( articleUrl ) ) {
			children.push(
				el(
					'div',
					{
						key: 'secondary',
						className: 'wpxa-editor-actions wpxa-editor-actions--secondary',
					},
					el(
						Button,
						{
							isTertiary: true,
							href: articleUrl,
							target: '_blank',
							rel: 'noopener noreferrer',
						},
						i18n.openOnX || 'Open on X'
					)
				)
			);
		}

		if ( panelEnabled( 'teaser' ) ) {
			children.push(
				el( CompanionTeaserSection, {
					key: 'teaser',
					postId: postId,
					featuredMedia: featuredMedia,
					canPublish: canPublish,
				} )
			);
		}

		if ( ! isProActive ) {
			children.push(
				el(
					'p',
					{ key: 'upsell', className: 'wpxa-editor-upsell description' },
					el(
						'a',
						{
							href: pricingUrl,
							target: '_blank',
							rel: 'noopener noreferrer',
						},
						i18n.proUpsell ||
							'Want auto-publish, multi-account routing, or bulk backfill? See Pro'
					)
				)
			);
		}

		return el(
			PluginDocumentSettingPanel,
			{
				name: 'wpxa-articles',
				title: panelTitle( 'articles', i18n.panelTitle || 'X Articles' ),
				className: 'wpxa-editor-panel',
			},
			children
		);
	}

	registerPlugin( 'wpxa-articles', {
		render: function () {
			if ( ! panelEnabled( 'articles' ) ) {
				return null;
			}
			return el( ArticlesPanel, null );
		},
		icon: 'share',
	} );
} )( window.wp );
