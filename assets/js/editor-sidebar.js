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
	var Button = wp.components.Button;
	var Spinner = wp.components.Spinner;
	var Notice = wp.components.Notice;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var apiFetch = wp.apiFetch;
	var select = wp.data.select;

	var i18n = ( window.wpxaEditor && window.wpxaEditor.i18n ) || {};
	var restNamespace = ( window.wpxaEditor && window.wpxaEditor.restNamespace ) || 'wpxa/v1';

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

	function Panel() {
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
		 *
		 * @param {Object} patch Meta keys to merge.
		 */
		function updateMetaBatch( patch ) {
			var current =
				( select( 'core/editor' ).getEditedPostAttribute( 'meta' ) ) || meta || {};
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
				title: i18n.panelTitle || 'X Articles',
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
			articleUrl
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

	registerPlugin( 'wpxa-articles', {
		render: function () {
			return el( Fragment, null, el( Panel, null ) );
		},
		icon: 'share',
	} );
} )( window.wp );
